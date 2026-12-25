<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{AppException, Database, Validator};

/** Local account removal only. No Cloudflare client, task dispatch or DNS provider. */
final class AccountCleanup
{
    public function __construct(private Database $db) {}

    // The caller holds the worker lock. Inventory steps use their own locks and
    // may be between fetching a page and writing its result. Hold through commit.
    public function delete(int $account,string $actor,callable $prepare): array
    {
        $locks=[];
        try {
            $runs=$this->db->all("SELECT DISTINCT z.run_id FROM discovery_zones z JOIN discovery_runs r ON r.id=z.run_id
                WHERE z.account_id=? AND r.state<>'completed' ORDER BY z.run_id",[$account]);
            foreach ($runs as $run) {
                $key='cf_panel_inventory_'.$run['run_id'];
                if (!$this->db->acquireLock($key)) {
                    throw new AppException('该批次正在读取，请稍后继续',409,'operation_busy');
                }
                $locks[]=$key;
            }
            return $this->db->transaction(function()use($account,$actor,$prepare):array{
                $prepare();
                $counts=$this->remove($account);
                (new Audit($this->db))->write($actor,'config.deleted','移除本地账号 accounts #'.$account.'，云端资源不变。清理统计 '.Validator::json($counts));
                return ['deleted'=>true,'cleanup'=>$counts];
            });
        } finally {
            foreach ($locks as $key) { $this->db->releaseLock($key); }
        }
    }

    private function remove(int $account): array
    {
        $zoneSql='SELECT id FROM zones WHERE account_id=?';
        $totals=['zones'=>0,'dns_snapshots'=>0,'dns_records'=>0,'dns_operations'=>0,'inventory_zones'=>0,'inventory_items'=>0,'inventory_runs'=>0,'relinked'=>0];
        $totals['dns_records']=(int)$this->db->value("SELECT SUM(JSON_LENGTH(records_json)) FROM zone_dns_snapshots WHERE zone_ref IN ($zoneSql)",[$account]);
        $this->clearResponses($account);
        $this->clearInventory($account,$totals);
        $totals['dns_snapshots']=$this->db->run("DELETE FROM zone_dns_snapshots WHERE zone_ref IN ($zoneSql)",[$account])->rowCount();
        // Never drop an in-flight write. The FK also prevents deleting its zone.
        $totals['dns_operations']=$this->db->run("DELETE FROM dns_operations WHERE zone_ref IN ($zoneSql) AND status IN ('completed','failed','needs_attention')",[$account])->rowCount();
        $this->db->run("UPDATE entries SET zone_ref=NULL WHERE deleted_at IS NOT NULL AND zone_ref IN ($zoneSql)",[$account]);
        $totals['zones']=$this->db->run('DELETE FROM zones WHERE account_id=?',[$account])->rowCount();

        // Archived domains and their ownership history can still have foreign keys.
        // Never cascade into that history, or into another account's business data.
        $history=$this->db->value('SELECT 1 FROM profiles WHERE account_id=? LIMIT 1',[$account])
            || $this->db->value('SELECT 1 FROM domains WHERE dns_account_id=? LIMIT 1',[$account])
            || $this->db->value('SELECT 1 FROM managed_sources WHERE account_id=? LIMIT 1',[$account])
            || $this->db->value('SELECT 1 FROM entry_routes WHERE account_id=? LIMIT 1',[$account]);
        if ($history) {
            $this->db->run("UPDATE accounts SET name=?,active=0,token_encrypted='',checked_at=NULL,deleted_at=UTC_TIMESTAMP() WHERE id=?",['#'.$account,$account]);
        } else {
            $this->db->run('DELETE FROM accounts WHERE id=?',[$account]);
        }
        return $totals;
    }

    private function clearResponses(int $account): void
    {
        // Inventory starts are read-only. Their cached responses include every
        // account name in that batch. A fresh read must not replay stale zones.
        $this->db->run("DELETE FROM idempotency_requests
            WHERE CAST(JSON_UNQUOTE(JSON_EXTRACT(response_json,'$.run.id')) AS UNSIGNED)
                IN (SELECT run_id FROM discovery_zones WHERE account_id=?)
            AND JSON_EXTRACT(response_json,'$.zones') IS NOT NULL",[$account]);

        // Keep the key and fingerprint of writes to prevent accidental replays,
        // but discard the DNS payload of bulk actions and zone creation.
        $this->db->run("UPDATE idempotency_requests SET response_json=?
            WHERE (JSON_EXTRACT(response_json,'$.cf_account_id') IS NOT NULL
                AND CAST(JSON_UNQUOTE(JSON_EXTRACT(response_json,'$.account_id')) AS UNSIGNED)=?)
            OR (JSON_EXTRACT(response_json,'$.action') IS NOT NULL
                AND CAST(JSON_UNQUOTE(JSON_EXTRACT(response_json,'$.zone_id')) AS UNSIGNED)
                    IN (SELECT id FROM zones WHERE account_id=?))",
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
                        $cursor=array_replace($cursor,['phase'=>'dns','page'=>1,'retries'=>0,'retry_at'=>0]);
                    }
                    continue;
                }
                if ($old!==$position) {
                    $this->db->run('UPDATE discovery_zones SET position=? WHERE run_id=? AND position=?',[$position,$id,$old]);
                }
                $position++;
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
