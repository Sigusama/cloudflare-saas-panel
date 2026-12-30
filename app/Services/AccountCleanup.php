<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{AppException, Database, Validator};

/** Local removal only. Released hostname protections require fresh read-only checks. */
final class AccountCleanup
{
    public function __construct(private Database $db,private ?Cloud $cloud=null) {}

    public function delete(int $account,string $actor,callable $prepare): array
    {
        return $this->withInventoryLocks([$account],function()use($account,$actor,$prepare):array{
            $prepare();
            $counts=$this->remove($account);
            (new Audit($this->db))->write($actor,'config.deleted','移除本地账号 accounts #'.$account.'，云端资源不变。清理统计 '.Validator::json($counts));
            return ['deleted'=>true,'cleanup'=>$counts];
        });
    }

    public function previewHistory(string $actor,array &$session,array $input=[]): array
    {
        unset($session['account_cleanup']);
        $scope=$input['scope']??'accounts';
        $days=$input['days']??30;
        if(!in_array($scope,['accounts','resources','zones','history'],true)||!in_array($days,[7,30,90],true)
            ||array_diff(array_keys($input),['scope','days'])){
            throw new AppException('请选择有效的清理范围',422);
        }
        $cutoff=$scope==='history'?gmdate('Y-m-d H:i:s',time()-86400*$days):'';
        $plan=$this->db->transaction(fn()=>$scope==='accounts'?(new AccountCleanupPlan($this->db))->build()
            :(new LocalCleanup($this->db))->build($scope,$cutoff));
        $token=null;
        if ($plan['items']) {
            $token=bin2hex(random_bytes(24));
            $session['account_cleanup']=['actor'=>$actor,'token'=>$token,'expires'=>time()+300,
                'entries'=>$scope==='resources'?array_column(array_filter($plan['items'],fn($item)=>in_array($item['kind'],['entries','invalid_entries'],true)),'id'):[],
                'ids'=>$scope==='accounts'?array_column($plan['items'],'id'):[],
                'scope'=>$scope,'cutoff'=>$cutoff,'signature'=>$plan['signature']];
        }
        unset($plan['signature']);
        return $plan+['preview_token'=>$token];
    }

    public function confirmHistory(string $actor,array $input,array &$session): array
    {
        $plan=$session['account_cleanup']??null;
        if (($input['confirm']??null)!==true || !is_string($input['preview_token']??null)
            || $input['preview_token']===''
            || array_diff(array_keys($input),['preview_token','confirm'])) {
            throw new AppException('请先预览并明确确认清理',422,'cleanup_confirmation_required');
        }
        if (!$plan || $plan['actor']!==$actor || $plan['expires']<=time() || !hash_equals($plan['token'],$input['preview_token'])) {
            throw new AppException('预览已失效，请重新预览',409,'cleanup_preview_expired');
        }
        unset($session['account_cleanup']);
        if(($plan['scope']??'accounts')!=='accounts'){
            try{
                $guard=(new HostnameRecheck($this->db,$this->cloud))->guard($plan['entries']??[],true);
            }catch(AppException $e){
                if($e->errorCode!=='recheck_changed'){throw $e;}
                throw new AppException('待清理的数据已变化，请重新预览',409,'cleanup_preview_changed');
            }
            return $this->db->operationalLock(fn()=>$this->db->transaction(function()use($actor,$plan,$guard):array{
                $guard();
                if($plan['expires']<=time()){throw new AppException('预览已失效，请重新预览',409,'cleanup_preview_expired');}
                $cleanup=new LocalCleanup($this->db);
                $current=$cleanup->build($plan['scope'],$plan['cutoff'],true);
                if(!$current['items']||!hash_equals($plan['signature'],$current['signature'])){
                    throw new AppException('待清理的数据已变化，请重新预览',409,'cleanup_preview_changed');
                }
                $cleanup->apply($actor,$current);
                unset($current['signature']);
                return ['cleaned'=>true]+$current;
            }));
        }
        return $this->db->operationalLock(fn()=>$this->withInventoryLocks($plan['ids'],function()use($actor,$plan):array{
            $current=(new AccountCleanupPlan($this->db))->build(true);
            if (array_column($current['items'],'id')!==$plan['ids'] || !hash_equals($plan['signature'],$current['signature'])) {
                throw new AppException('待清理的数据已变化，请重新预览',409,'cleanup_preview_changed');
            }
            $audit=new Audit($this->db);
            foreach ($current['items'] as $item) {
                $id=$item['id'];
                $counts=$this->remove($id);
                foreach (['zones','dns_snapshots','dns_records','dns_operations','inventory_zones','inventory_items'] as $key) {
                    if ($counts[$key]!==$item[$key]) {
                        throw new AppException('待清理的数据已变化，请重新预览',409,'cleanup_preview_changed');
                    }
                }
                $audit->write($actor,'account.history_cleaned','清理已删除账号 #'.$id.' 的本地残留数据 '.Validator::json($counts));
            }
            return ['cleaned'=>true,'totals'=>$current['totals'],'skipped'=>$current['skipped']];
        }));
    }

    // The caller holds the worker lock. Inventory steps use their own locks and
    // may be between fetching a page and writing its result. Hold through commit.
    private function withInventoryLocks(array $accounts,callable $operation): array
    {
        $locks=[];
        try {
            $ids=implode(',',array_map('intval',$accounts));
            $runs=$this->db->all("SELECT DISTINCT z.run_id FROM discovery_zones z JOIN discovery_runs r ON r.id=z.run_id
                WHERE z.account_id IN ($ids) AND r.state<>'completed' ORDER BY z.run_id");
            foreach ($runs as $run) {
                $key='cf_panel_inventory_'.$run['run_id'];
                if (!$this->db->acquireLock($key)) {
                    throw new AppException('该批次正在读取，请稍后继续',409,'operation_busy');
                }
                $locks[]=$key;
            }
            return $this->db->transaction($operation);
        } finally {
            foreach ($locks as $key) { $this->db->releaseLock($key); }
        }
    }

    private function remove(int $account): array
    {
        $zoneSql='SELECT id FROM zones WHERE account_id=?';
        $totals=['zones'=>0,'dns_snapshots'=>0,'dns_records'=>0,'dns_operations'=>0,'inventory_zones'=>0,'inventory_items'=>0,'inventory_runs'=>0,'relinked'=>0];
        $totals['dns_records']=(int)$this->db->value("SELECT SUM(JSON_LENGTH(records_json)) FROM zone_dns_snapshots WHERE zone_ref IN ($zoneSql)",[$account]);
        foreach($this->db->all('SELECT id FROM zones WHERE account_id=?',[$account]) as $zone){
            (new ZoneDns($this->db))->clearMarkers((int)$zone['id']);
        }
        $this->clearResponses($account);
        $this->clearInventory($account,$totals);
        $totals['dns_snapshots']=$this->db->run("DELETE FROM zone_dns_snapshots WHERE zone_ref IN ($zoneSql)",[$account])->rowCount();
        // Never drop an in-flight write. The FK also prevents deleting its zone.
        $totals['dns_operations']=$this->db->run("DELETE FROM dns_operations WHERE zone_ref IN ($zoneSql) AND status IN ".AccountCleanupPlan::FINISHED,[$account])->rowCount();
        $this->db->run("UPDATE entries SET zone_ref=NULL WHERE deleted_at IS NOT NULL AND zone_ref IN ($zoneSql)",[$account]);
        $totals['zones']=$this->db->run('DELETE FROM zones WHERE account_id=?',[$account])->rowCount();

        // Archived domains and their ownership history can still have foreign keys.
        // Never cascade into that history, or into another account's business data.
        if ((new AccountCleanupPlan($this->db))->hasHistory($account)) {
            $this->db->run("UPDATE accounts SET name=?,active=0,token_encrypted='',checked_at=NULL,deleted_at=COALESCE(deleted_at,UTC_TIMESTAMP()) WHERE id=?",['#'.$account,$account]);
        } else {
            $this->db->run('DELETE FROM accounts WHERE id=?',[$account]);
        }
        return $totals;
    }

    private function clearResponses(int $account): void
    {
        // Inventory starts are read-only. Their cached responses include every
        // account name in that batch. A fresh read must not replay stale zones.
        $this->db->run('DELETE FROM idempotency_requests WHERE '.AccountCleanupPlan::READ_RESPONSE,[$account]);

        // Keep the key and fingerprint of writes to prevent accidental replays,
        // but discard the DNS payload of bulk actions and zone creation.
        $this->db->run('UPDATE idempotency_requests SET response_json=? WHERE '.AccountCleanupPlan::WRITE_RESPONSE,
            [Validator::json(['account_removed'=>true]),$account,$account]);
    }

    private function clearInventory(int $account,array &$totals): void
    {
        $runs=$this->db->all('SELECT * FROM discovery_runs WHERE id IN (SELECT run_id FROM discovery_zones WHERE account_id=?)',[$account]);
        foreach ($runs as $run) {
            $id=(int)$run['id'];
            $zones=$this->db->all('SELECT position,account_id,account_name,zone_ref FROM discovery_zones WHERE run_id=? ORDER BY position',[$id]);
            $totals['inventory_items']+=$this->db->run('DELETE FROM discovery_items WHERE run_id=? AND account_id=?',[$id,$account])->rowCount();
            $removed=$this->db->run('DELETE FROM discovery_zones WHERE run_id=? AND account_id=?',[$id,$account])->rowCount();
            $totals['inventory_zones']+=$removed;
            if ($removed===count($zones)) {
                $this->db->run('DELETE FROM discovery_runs WHERE id=?',[$id]);
                $totals['inventory_runs']++;
                continue;
            }

            // A paused scan uses zero-based positions. Compact in ascending order
            // to avoid key collisions, keeping the page of a surviving zone.
            $cursor=json_decode($run['cursor_json'],true,512,JSON_THROW_ON_ERROR);
            $current=(int)$cursor['zone'];
            $position=0;
            $removedRefs=[];
            $names=[];
            foreach ($zones as $zone) {
                $old=(int)$zone['position'];
                if ((int)$zone['account_id']===$account) {
                    $removedRefs[(int)$zone['zone_ref']]=true;
                    $names[$zone['account_name']]=true;
                    if ($old<$current) { $cursor['zone']--; }
                    if ($old===$current) {
                        unset($cursor['retry_at_ms'],$cursor['retry_at'],$cursor['dns_restarts'],$cursor['dns_revision'],$cursor['dns_meta']);
                        $cursor=array_replace($cursor,['phase'=>'dns','page'=>1,'retries'=>0]);
                    }
                    continue;
                }
                if ($old!==$position) {
                    $this->db->run('UPDATE discovery_zones SET position=? WHERE run_id=? AND position=?',[$position,$id,$old]);
                }
                $position++;
            }
            // A shared display name is not sufficient evidence to drop another account's warning.
            foreach ($zones as $zone) {
                if ((int)$zone['account_id']!==$account) { unset($names[$zone['account_name']]); }
            }
            $cursor['sync_errors']=array_values(array_filter($cursor['sync_errors']??[],static fn($error)=>!isset($names[explode('：',$error,2)[0]])));
            $totals['relinked']+=$this->relink($id,$removedRefs);
            $cursor['link']=$run['state']==='completed'
                ? (int)$this->db->value('SELECT COUNT(*) FROM discovery_items WHERE run_id=?',[$id]) : 0;
            $this->db->run('UPDATE discovery_runs SET cursor_json=? WHERE id=?',[Validator::json($cursor),$id]);
        }
    }

    // A surviving SaaS host can use business DNS, an entry or another CNAME
    // hop from the removed account. Reanalyse only those hosts from local data.
    private function relink(int $run,array $removed): int
    {
        $links=null;
        $count=0;
        $rows=$this->db->run('SELECT item_key,payload_json FROM discovery_items WHERE run_id=?',[$run]);
        foreach ($rows as $row) {
            $item=json_decode($row['payload_json'],true,512,JSON_THROW_ON_ERROR);
            foreach ($item['routes'] as $route) {
                // The route ID contains both refs even when the entry lookup failed.
                $refs=[...explode(':',$route['id']),...array_column($route['baselines'],'zone_ref')];
                if (!array_intersect_key($removed,array_fill_keys($refs,true))) { continue; }
                $links??=new InventoryLinks($this->db,$run);
                $updated=$links->analyse(['zone_ref'=>$item['zone_ref'],'remote'=>$item['remote']]);
                $this->db->run('UPDATE discovery_items SET payload_json=? WHERE run_id=? AND item_key=?',[Validator::json($updated),$run,$row['item_key']]);
                $count++;
                break;
            }
        }
        return $count;
    }
}
