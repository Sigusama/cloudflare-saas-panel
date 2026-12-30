<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{Database, Validator, AppException};

/** Complete read-only DNS snapshots; synchronization never mutates remote records. */
final class ZoneDns
{
    public function __construct(private Database $db) {}
    public static function holdKey(int $zone):string{return 'dns_cleanup_hold_'.$zone;}

    public static function revisionKey(int $zone):string{return 'dns_snapshot_revision_'.$zone;}

    private function rotate(string $key):void
    {
        $this->db->run('INSERT INTO settings(name,value) VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
            [$key,bin2hex(random_bytes(16))]);
    }

    public function markStale(int $zone):void
    {
        // Even another failed read of an already-stale zone invalidates older scans.
        $this->rotate('dns_stale_'.$zone);
    }

    public function clearMarkers(int $zone):void
    {
        $this->db->run("DELETE FROM settings WHERE name LIKE ? ESCAPE '!'",["dns_guard_{$zone}!_%"]);
        $this->db->run('DELETE FROM settings WHERE name IN (?,?,?)',
            ['dns_stale_'.$zone,self::holdKey($zone),self::revisionKey($zone)]);
    }

    public function paused(int $zone):bool
    {
        return (bool)$this->db->value("SELECT 1 FROM settings WHERE name=? OR name LIKE ? ESCAPE '!' LIMIT 1",
            [self::holdKey($zone),"dns_guard_{$zone}!_%"]);
    }

    public function snapshot(int $zone):array
    {
        $row=$this->db->one('SELECT * FROM zone_dns_snapshots WHERE zone_ref=?',[$zone]);
        $stale=$row&&$this->db->value("SELECT value FROM settings WHERE name=?",['dns_stale_'.$zone]);
        $paused=$this->paused($zone);
        $pending=$paused?(new DnsGuard($this->db))->pendingDeletes($zone):[];
        $records=$row&&!$stale?json_decode($row['records_json'],true,512,JSON_THROW_ON_ERROR):[];
        if($pending){
            $hidden=array_column($pending,null,'record_id');
            $records=array_values(array_filter($records,static fn($r)=>!isset($hidden[$r['id']])));
        }
        return ['loaded'=>$row!==null&&!$stale,'cleanup_paused'=>$paused,'pending_deletes'=>$pending,'synced_at'=>$row['synced_at']??null,'records'=>$records];
    }
    public function revision(int $zone):string
    {
        return $this->readRevision($zone)['revision'];
    }

    /** Keep the exact invalidation token that contributed to the version check. */
    private function readRevision(int $zone,bool $lockSnapshot=false):array
    {
        $row=$this->db->one('SELECT records_json,synced_at FROM zone_dns_snapshots WHERE zone_ref=?'
            .($lockSnapshot?' FOR UPDATE':''),[$zone]);
        $hold=self::holdKey($zone);
        $revision=self::revisionKey($zone);
        $stale='dns_stale_'.$zone;
        $markers=array_column($this->db->all('SELECT name,value FROM settings WHERE name IN (?,?,?)',
            [$hold,$revision,$stale]),'value','name');
        // Preserve a pre-upgrade cursor until a new snapshot or invalidation is recorded.
        $parts=[$row,$markers[$hold]??false];
        if(isset($markers[$revision])||isset($markers[$stale])){
            $parts[]=$markers[$revision]??null;
            $parts[]=$markers[$stale]??null;
        }
        return ['revision'=>hash('sha256',serialize($parts)),'stale'=>$markers[$stale]??false];
    }

    /** Commit the hold before any backoff. Never publish a failed read or let
     * an older inventory pass override a newer synchronization. */
    public function pause(int $zone,string $actor,?string $revision,?int $delay,array $seen=[],bool $mismatch=true):void
    {
        $this->db->writeWithRetry(function()use($zone,$actor,$revision,$delay,$seen,$mismatch){
            $status=$this->db->value('SELECT status FROM zones WHERE id=? FOR UPDATE',[$zone]);
            if($status!=='active'||($revision!==null&&!hash_equals($revision,$this->revision($zone)))){return;}
            $this->rotate(self::holdKey($zone));
            // Even a partial response can contradict a deletion. It must never
            // prove absence or authorize cleanup if the name disappears again.
            if($seen){
                $present=array_filter($seen,static fn($r)=>is_array($r)&&is_string($r['id']??null)&&$r['id']!==''
                    &&is_string($r['name']??null)&&is_string($r['type']??null));
                EntryHealth::observed($this->db,$zone,$present);
            }
            $detail=$mismatch?'DNS 分页数据不一致':'DNS 同步未完成';
            $detail.='，相关历史清理已暂停';
            if($delay!==null){$detail.='，'.$delay.' 秒后从第一页重读';}
            (new Audit($this->db))->write($actor,$delay===null?'dns.sync_paused':'dns.sync_retry','主域名 #'.$zone.' '.$detail);
        });
    }

    private static function conflict():never
    {
        throw new AppException('读取期间 DNS 快照已变化，请重新同步全部 DNS',409,'dns_snapshot_changed');
    }

    /** Called inside the transaction holding the zone row. */
    private function publish(int $zone,array $records,string $actor,string $revision):void
    {
        $checked=$this->readRevision($zone,true);
        if(!hash_equals($revision,$checked['revision'])){self::conflict();}
        $this->store($zone,$records);

        // A worker on a different zone can invalidate this alias even while we
        // hold its DNS lock. Use a current read under MySQL REPEATABLE READ.
        // A mismatch rolls back the snapshot, receipt changes and their audits.
        $key='dns_stale_'.$zone;
        $current=$this->db->value('SELECT value FROM settings WHERE name=? FOR UPDATE',[$key]);
        if($current!==$checked['stale']){self::conflict();}
        if($current!==false){
            $this->db->run('DELETE FROM settings WHERE name=? AND value=?',[$key,$current]);
        }
        if($this->db->run('DELETE FROM settings WHERE name=?',[self::holdKey($zone)])->rowCount()){
            (new Audit($this->db))->write($actor,'dns.sync_resumed','主域名 #'.$zone.' 已完整同步，恢复相关历史清理');
        }
    }

    /** A scan may span several pages and overlap a removal or manual refresh. */
    public function publishScan(int $zone,array $rows,?string $revision):void
    {
        $lock='cf_panel_dns_'.$zone;
        if(!$revision){return;}
        if(!$this->db->acquireLock($lock)){
            // A simultaneous manual read may already be obsolete. Preserve
            // positive evidence even when this scan cannot replace the snapshot.
            $this->pause($zone,'inventory',$revision,null,$rows,false);
            return;
        }
        try{
            $this->db->transaction(function()use($zone,$rows,$revision){
                $state=$this->db->value('SELECT status FROM zones WHERE id=? FOR UPDATE',[$zone]);
                if($state!=='active'){return;}
                $this->publish($zone,$rows,'inventory',$revision);
            });
        }catch(AppException $error){
            // Keep the batch's historical response without changing the active snapshot.
            if($error->errorCode!=='dns_snapshot_changed'){throw $error;}
        }finally{$this->db->releaseLock($lock);}
    }

    public function store(int $zone,array $records):void
    {
        $records=ObservedDns::records($records);$ids=[];
        foreach($records as $record){if(empty($record['id'])||isset($ids[$record['id']])||$record['type']===''||$record['name']===''){throw new AppException('Cloudflare DNS 列表不完整或包含重复标识，保留上次读取结果',503);}$ids[$record['id']]=true;}
        $json=Validator::json($records);
        if(count($records)>50000||strlen($json)>8000000){throw new AppException('DNS 列表超过 50000 条或 8 MB，保留上次完整结果');}
        $this->db->transaction(function()use($zone,$json,$records){
            // Determine which references regain protection before the new
            // DNS records themselves start blocking them. Commit together.
            EntryHealth::observed($this->db,$zone,$records);
            $this->db->run('INSERT INTO zone_dns_snapshots(zone_ref,records_json) VALUES(?,?) ON DUPLICATE KEY UPDATE records_json=VALUES(records_json),synced_at=UTC_TIMESTAMP()',[$zone,$json]);
            // Identical records written in the same second still represent a newer read.
            $this->rotate(self::revisionKey($zone));
        });
    }
    /** Run only after a successful worker transition. A failed cache GET must
     * never turn an already committed remote operation into a retry. */
    public function afterJob(array $domain,array $job,Cloud $cloud):?array
    {
        if(!in_array($job['kind'],['onboard','change','change_rollback','remove','rollback','revalidate'],true)){return null;}
        $done=$this->db->one("SELECT context_json FROM jobs WHERE id=? AND status='completed'",[$job['id']]);
        if(!$done){return null;}
        $businessRecords=null;
        $id=(int)$domain['id'];
        $current=$this->db->one('SELECT * FROM domains WHERE id=?',[$id]);
        $config=json_decode($current['applied_config']??'{}',true);
        $targets=[];
        $add=static function($account,$zone,$name)use(&$targets){
            if($account&&$zone&&$name){$targets[(int)$account][$zone][$name]=true;}
        };
        $add($domain['dns_account_id'],$domain['dns_zone_id'],$domain['hostname']);
        foreach($this->db->all('SELECT DISTINCT name FROM verification_records WHERE domain_id=?',[$id]) as $txt){
            $add($domain['dns_account_id'],$domain['dns_zone_id'],$txt['name']);
        }
        foreach($this->db->all('SELECT account_id,zone_id,hostname FROM managed_sources WHERE domain_id=?',[$id]) as $source){
            $add($source['account_id'],$source['zone_id'],$source['hostname']);
        }
        $entry=$config['entry']??[];
        if(!empty($entry['hostname'])){$add($entry['dns_account_id'],$entry['dns_zone_id'],$entry['hostname']);}
        foreach($targets as $account=>$zones){
            foreach($zones as $cf=>$names){
                $zone=(int)$this->db->value('SELECT id FROM zones WHERE account_id=? AND cf_id=?',[$account,$cf]);
                if(!$zone){continue;}
                $business=isset($names[$domain['hostname']])&&$account===(int)$domain['dns_account_id']&&$cf===$domain['dns_zone_id'];
                $verify=$business&&$current['status']==='active'&&!$current['deleted_at'];
                $cached=$this->snapshot($zone);
                if(!$cached['loaded']&&!$verify){continue;}
                $lock='cf_panel_dns_'.$zone;
                $held=$this->db->acquireLock($lock,2);
                try{
                    if(!$held){throw new AppException('该主域名正在同步，请稍后刷新',409);}
                    $provider=$cloud->dns($account);
                    $fresh=[];
                    foreach($names as $name=>$_){
                        if(!$cached['loaded']&&$name!==$domain['hostname']){continue;}
                        $records=$provider->records((string)$cf,$name);
                        foreach($records as $row){
                            if(strtolower(rtrim($row['name'],'.'))!==$name){throw new AppException('Cloudflare DNS 列表响应不正确',503);}
                            $fresh[]=$row;
                        }
                        if($business&&$name===$domain['hostname']){$businessRecords=$records;}
                        if($verify&&$name===$domain['hostname']){
                            $context=JobPolicy::context($done);
                            $context['verified_routing']=RemovalDns::fingerprints($records,$name);
                            $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($context),$job['id']]);
                        }
                    }
                    if($cached['loaded']){
                        $this->db->transaction(function()use($zone,$names,$fresh){
                            $json=$this->db->value('SELECT records_json FROM zone_dns_snapshots WHERE zone_ref=? FOR UPDATE',[$zone]);
                            if($json===null){return;}
                            $keep=array_filter(json_decode($json,true),static fn($r)=>!isset($names[$r['name']]));
                            $this->store($zone,array_merge($keep,$fresh));
                        });
                    }
                }catch(\Throwable $error){
                    if($cached['loaded']){
                        $this->markStale($zone);
                    }
                    (new Audit($this->db))->write('worker','dns.refresh_pending','DNS 快照需要重新同步，主域名 #'.$zone,$id,(int)$job['id']);
                }finally{
                    if($held){$this->db->releaseLock($lock);}
                }
            }
        }
        return $businessRecords;
    }

    public function sync(int $zoneId,Cloud $cloud,string $actor):array
    {
        $zone=(new ZoneRecords($this->db))->zone($zoneId,true);$lock='cf_panel_dns_'.$zoneId;
        if(!$this->db->acquireLock($lock)){throw new AppException('该主域名正在同步，请稍后刷新',409);}
        try{return $this->refreshLocked($zone,$cloud,$actor);}
        finally{$this->db->releaseLock($lock);}
    }

    /** Caller holds cf_panel_dns_<zone>. Do not hold a DB transaction across HTTP or backoff. */
    public function refreshLocked(array $zone,Cloud $cloud,string $actor):array
    {
        $zoneId=(int)$zone['id'];
        $reader=new SaasInventory($this->db,$cloud);
        $source=['zone_ref'=>$zoneId,'zone_id'=>$zone['cf_id'],'account_id'=>$zone['account_id']];
        for($retry=0;;$retry++){
            // Commit a guard before HTTP, even if the later pause/publish times out.
            $guard=new DnsGuard($this->db);
            $revision=$guard->beginRead($zoneId,'sync');
            $records=$metadata=[];$response=null;
            try{
                for($page=1;;$page++){
                    $response=$reader->readPage($source,'dns',$page);
                    [$records,$done]=DnsPages::append($records,$response,$page,$metadata);
                    if($done){break;}
                }
                break;
            }catch(AppException $e){
                $mismatch=$e->errorCode===DnsPages::INCONSISTENT;
                $delay=$mismatch?(DnsPages::RETRY_DELAYS[$retry]??null):null;
                $pageRows=$response['result']??null;
                $this->db->writeWithRetry(function()use($guard,$zoneId,$actor,$revision,$delay,$records,$pageRows,$mismatch){
                    $this->pause($zoneId,$actor,$revision,$delay,array_merge($records,is_array($pageRows)?$pageRows:[]),$mismatch);
                    $guard->release($zoneId,'sync');
                });
                if(!$mismatch){throw $e;}
                if($delay===null){
                    throw new AppException('DNS 分页数据多次不一致，已暂停该主域名的相关清理，请重新同步全部 DNS',503,DnsPages::INCONSISTENT);
                }
                sleep($delay);
            }
        }
        try{
            return $this->db->writeWithRetry(function()use($zoneId,$zone,$records,$actor,$retry,$revision,$guard):array{
                if(!$this->db->value("SELECT id FROM zones WHERE id=? AND account_id=? AND cf_id=? AND status='active' FOR UPDATE",[$zoneId,$zone['account_id'],$zone['cf_id']])){throw new AppException('主域名不存在，请先同步账号 Zone',404);}
                $this->publish($zoneId,$records,$actor,$revision);
                $guard->release($zoneId,'sync');
                (new Audit($this->db))->write($actor,'dns.synchronized','只读同步 '.$zone['name'].'：'.count($records).' 条 DNS，云端解析未修改');
                return ['count'=>count($records),'retries'=>$retry,'message'=>'已载入全部 DNS 记录，原解析保持不变','synced_at'=>$this->snapshot($zoneId)['synced_at']];
            });
        }catch(AppException $error){
            if($error->errorCode==='dns_snapshot_changed'){$guard->release($zoneId,'sync');}
            throw $error;
        }
    }
}
