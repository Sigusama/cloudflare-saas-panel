<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{Database,AppException};

/** A local, per-request view. No DNS probes or provider calls on list or cleanup. */
final class EntryHealth
{
    private array $zones=[];
    private array $snapshots=[];
    private ?array $protected=null;

    public function __construct(private Database $db)
    {
        foreach($db->run("SELECT z.*,a.active FROM zones z JOIN accounts a ON a.id=z.account_id
            WHERE a.deleted_at IS NULL AND z.status<>'archived'") as $z){
            $this->zones[self::name($z['name'])][]=$z;
        }
    }

    private static function name(string $name):string { return strtolower(rtrim($name,'.')); }

    public static function target(array $entry):?string
    {
        if($entry['kind']!=='cname'){return null;}
        $targets=is_array($entry['targets'])?$entry['targets']:json_decode($entry['targets'],true);
        return is_array($targets)&&count($targets)===1&&is_string($targets[0]??null)?self::name($targets[0]):null;
    }

    /** Prefer the most specific zone. A disabled or ambiguous child never falls through to its parent. */
    private function owner(string $name):?array
    {
        for($suffix=$name;$suffix!=='';$suffix=explode('.',$suffix,2)[1]??''){
            $zones=$this->zones[$suffix]??[];
            if(!$zones){continue;}
            return count($zones)===1&&$zones[0]['status']==='active'&&$zones[0]['active']?$zones[0]:null;
        }
        return null;
    }

    private function snapshot(int $zone):array
    {
        if(!isset($this->snapshots[$zone])){
            $state=(new ZoneDns($this->db))->snapshot($zone);
            $types=$routes=[];
            $deployed=array_flip(array_column($this->db->all("SELECT r.hostname FROM entry_routes r
                JOIN entries e ON e.id=r.entry_id WHERE e.zone_ref=? AND r.state='applied' AND e.deleted_at IS NULL",[$zone]),'hostname'));
            foreach($state['records'] as $row){
                $name=self::name($row['name']);
                $types[$name][$row['type']]=true;
                if(isset($deployed[$name])){$routes[$name][]=$row;}
            }
            $this->snapshots[$zone]=['loaded'=>$state['loaded']&&!$state['cleanup_paused'],'time'=>$state['synced_at'],'types'=>$types,'routes'=>$routes];
        }
        return $this->snapshots[$zone];
    }

    /** A wildcard, a delegation or an unsynchronized zone cannot prove absence. */
    private function address(string $name,?int $expected=null):array
    {
        $zone=$this->owner($name);
        $unknown=['status'=>'unknown'];
        if(!$zone||($expected!==null&&(int)$zone['id']!==$expected)){return $unknown;}
        $s=$this->snapshot((int)$zone['id']);
        if(!$s['loaded']||strtotime($s['time'].' UTC')<time()-86400){return $unknown;}
        $types=$s['types'][$name]??[];
        $wildcard=false;
        for($suffix=$name;$suffix!==self::name($zone['name']);){
            if(isset($s['types'][$suffix]['NS'])){return $unknown;}
            $suffix=explode('.',$suffix,2)[1];
            if(isset($s['types']['*.'.$suffix])){$wildcard=true;}
        }
        $present=array_intersect(['A','AAAA','CNAME'],array_keys($types));
        $status=$present?'present':($wildcard?'unknown':'missing');
        return compact('status','zone','types','wildcard')+['synced_at'=>$s['time']];
    }

    public function status(array $entry):?string
    {
        $target=self::target($entry);
        return $target?$this->address($target)['status']:null;
    }

    /** Compare a deployed CNAME or address pool with its last verified provider receipt. */
    public function routeStatus(array $entry,?array $route):?string
    {
        if(($route['state']??null)!=='applied'){return null;}
        $name=$entry['hostname'];$zone=(int)$entry['zone_ref'];
        if(!$name||!$zone||$route['hostname']!==$name){return 'unknown';}
        $a=$this->address($name,$zone);
        if($a['status']==='unknown'||$a['zone']['cf_id']!==$route['zone_id']
            ||(int)$a['zone']['account_id']!==(int)$route['account_id']){return 'unknown';}
        $saved=json_decode($route['records_json']??'null',true);
        if(!$saved||!is_array($saved)||!array_is_list($saved)){return 'unknown';}
        $now=$this->snapshot($zone)['routes'][$name]??[];
        if(!$now){return 'missing';}
        return ObservedDns::fingerprint($saved)===ObservedDns::fingerprint($now)?'matched':'changed';
    }

    /** Include frozen plans and pending writes, not just the current domains.entry_id. */
    private function dependencies():array
    {
        if($this->protected!==null){return $this->protected;}
        $ids=[(int)((new Settings($this->db))->read()['entry_id']??0)=>true];
        $names=[];
        $mark=static function(?string $name)use(&$names):void{if($name){$names[self::name($name)]=true;}};
        foreach($this->db->run("SELECT entry_id,hostname FROM entry_routes") as $r){
            $ids[(int)$r['entry_id']]=true;$mark($r['hostname']);
        }
        foreach($this->db->run("SELECT id,kind,targets FROM entries WHERE kind='cname' AND deleted_at IS NULL") as $r){$mark(self::target($r));}
        foreach($this->db->run("SELECT hostname,source_hostname FROM origins WHERE deleted_at IS NULL") as $r){
            $mark($r['hostname']);$mark($r['source_hostname']);
        }
        foreach($this->db->run("SELECT cname_target,fallback_origin FROM profiles WHERE deleted_at IS NULL") as $r){
            $mark($r['cname_target']);$mark($r['fallback_origin']);
        }
        foreach($this->db->run("SELECT entry_id,hostname,applied_config AS cfg FROM domains
            WHERE deleted_at IS NULL OR cf_hostname_id IS NOT NULL OR adopted=1
            OR EXISTS(SELECT 1 FROM jobs WHERE domain_id=domains.id AND status NOT IN ('completed','cancelled'))
            UNION ALL SELECT NULL,NULL,from_config FROM domain_changes WHERE status IN ('queued','applying','restoring','rollback_failed')
            UNION ALL SELECT NULL,NULL,to_config FROM domain_changes WHERE status IN ('queued','applying','restoring','rollback_failed')") as $r){
            $ids[(int)$r['entry_id']]=true;$mark($r['hostname']);
            $cfg=json_decode($r['cfg']??'{}',true,512,JSON_THROW_ON_ERROR);
            $ids[(int)($cfg['entry']['id']??0)]=true;
            $mark($cfg['entry']['hostname']??null);
            if(($cfg['entry']['kind']??null)==='cname'){$mark(self::target($cfg['entry']));}
            $mark($cfg['origin']['source_hostname']??null);
            foreach($cfg['observed_dns']??[] as $hop){
                if(!is_array($hop)){continue;}
                foreach(ObservedDns::dependencyNames($hop) as $name){$mark($name);}
            }
        }
        foreach($this->db->run("SELECT hostname,options_json,after_json FROM dns_operations WHERE status<>'completed'") as $op){
            $opts=json_decode($op['options_json'],true,512,JSON_THROW_ON_ERROR);
            $ids[(int)($opts['entry_id']??0)]=true;
            $mark($op['hostname']);
            foreach(json_decode($op['after_json']??'[]',true)??[] as $r){
                $mark($r['name']??null);
                if(($r['type']??null)==='CNAME'){$mark($r['content']??null);}
            }
        }
        // Avoid buffering all zone snapshots together on installations with many accounts.
        foreach($this->zones as $group){
            foreach($group as $zone){
                $json=$this->db->value('SELECT records_json FROM zone_dns_snapshots WHERE zone_ref=?',[$zone['id']]);
                if(!$json){continue;}
                foreach(json_decode($json,true,512,JSON_THROW_ON_ERROR) as $r){
                    if($r['type']==='CNAME'){$mark($r['content']);}
                }
            }
        }
        return $this->protected=compact('ids','names');
    }

    public function unused(array $entry):bool
    {
        $id=(int)$entry['id'];$name=$entry['hostname'];
        if(!$entry['active']||$entry['deleted_at']||!self::target($entry)){return false;}
        $deps=$this->dependencies();
        if(isset($deps['ids'][$id])){return false;}
        if(!$name){return !$entry['zone_ref'];}
        $own=$this->address($name,(int)$entry['zone_ref']);
        if($own['status']!=='missing'||$own['types']||isset($deps['names'][$name])){return false;}
        // Reuse the same archived-history guard as manual prefix release.
        $entry['active']=0;$entry['deleted_at']='pending';
        return (new UnusedResources($this->db))->entryPlan($entry)===[];
    }

    public function selectable(array $entry,int $zoneId):bool
    {
        $target=self::target($entry);
        if(!$target){return false;}
        $a=$this->address($target,$zoneId);
        return $a['status']==='present'&&!$a['wildcard']&&$this->unused($entry);
    }

    /** Once an address has reappeared, a later absence cannot be attributed
     * to a previous panel deletion. Keep the receipts and their audit trail. */
    public static function observed(Database $db,int $zone,array $records):void
    {
        $present=[];
        foreach($records as $r){
            if(in_array($r['type'],['A','AAAA','CNAME'],true)){$present[self::name($r['name'])]=true;}
        }
        if(!$present){return;}
        $targets=[];
        foreach($db->run("SELECT kind,targets FROM entries WHERE kind='cname' AND deleted_at IS NULL") as $entry){
            $name=self::target($entry);
            if(isset($present[$name])){$targets[$name]=true;}
        }
        self::revoke($db,$zone,array_chunk(array_keys($targets),200));
    }

    public static function invalidateUnverified(Database $db,int $zone):void
    {
        self::revoke($db,$zone,[[]]);
    }

    private static function revoke(Database $db,int $zone,array $batches):void
    {
        $count=0;
        foreach($batches as $names){
            $params=[$zone,...$names];$slots=implode(',',array_fill(0,count($names),'?'));
            $count+=$db->run("UPDATE dns_operations SET options_json=JSON_SET(options_json,'$.entry_receipt_revoked',1)
                WHERE zone_ref=? ".($names?"AND hostname IN ($slots)":"")." AND action='delete' AND status='completed'
                AND domain_id IS NULL AND write_planned=1 AND after_json IS NULL
                AND JSON_EXTRACT(options_json,'$.entry_versions') IS NOT NULL
                AND JSON_EXTRACT(options_json,'$.entry_receipt_revoked') IS NULL",$params)->rowCount();
            $count+=$db->run("UPDATE jobs SET context_json=JSON_SET(context_json,'$.entry_receipt_revoked',1)
                WHERE kind='remove' AND status='completed' AND domain_id IN (
                    SELECT d.id FROM domains d JOIN zones z ON z.account_id=d.dns_account_id AND z.cf_id=d.dns_zone_id
                    WHERE z.id=? ".($names?"AND d.hostname IN ($slots)":"").")
                AND JSON_EXTRACT(context_json,'$.entry_versions') IS NOT NULL
                AND JSON_EXTRACT(context_json,'$.entry_receipt_revoked') IS NULL",$params)->rowCount();
        }
        if($count){(new Audit($db))->write('worker','entry.receipt_revoked','主域名 #'.$zone.' 已作废 '.$count.' 份旧清理凭据');}
    }

    /** Never infer entry ownership from a matching name. Older tasks have no binding. */
    private function receipt(string $name,array $zone,string $time,array $entry):?string
    {
        $id=(int)$entry['id'];$version=(int)$entry['target_version'];
        foreach($this->db->run("SELECT record_id,before_json,id,options_json FROM dns_operations WHERE zone_ref=? AND hostname=?
            AND action='delete' AND write_planned=1 AND status='completed' AND after_json IS NULL AND created_at<=?
            AND domain_id IS NULL ORDER BY id DESC",[$zone['id'],$name,$time]) as $op){
            $options=json_decode($op['options_json'],true);
            if(!empty($options['entry_receipt_revoked'])||($options['entry_versions'][$id]??null)!==$version){continue;}
            $record=json_decode($op['before_json'],true)[0]??null;
            if(($record['name']??null)===$name&&($record['id']??null)===$op['record_id']
                &&in_array($record['type']??null,['A','AAAA','CNAME'],true)){return 'dns:'.$op['id'];}
        }
        foreach($this->db->run("SELECT c.id,c.before_json,c.record_id,j.context_json FROM dns_changes c JOIN jobs j ON j.id=c.job_id
            JOIN domains d ON d.id=c.domain_id AND d.id=j.domain_id WHERE c.account_id=? AND c.zone_id=? AND d.hostname=?
            AND d.dns_account_id=c.account_id AND d.dns_zone_id=c.zone_id AND d.deleted_at IS NOT NULL
            AND c.action='delete' AND c.purpose='routing' AND c.state='applied' AND j.kind='remove'
            AND j.status='completed' AND j.created_at<=? ORDER BY c.id DESC",[$zone['account_id'],$zone['cf_id'],$name,$time]) as $change){
            $before=json_decode($change['before_json'],true);
            $ctx=JobPolicy::context($change);
            if(!empty($ctx['entry_receipt_revoked'])||($ctx['entry_versions'][$id]??null)!==$version){continue;}
            if(($ctx['mode']??'')==='delete_records'&&($before['name']??null)===$name&&($before['id']??null)===$change['record_id']
                &&($ctx['remove_dns'][$change['record_id']]??null)===ObservedDns::fingerprint([$before])){return 'change:'.$change['id'];}
        }
        return null;
    }

    public function missing(array $entry):?array
    {
        $name=self::target($entry);
        if(!$name){return null;}
        $a=$this->address($name);
        if($a['status']!=='missing'){return null;}
        if(!$this->unused($entry)){return ['reason'=>'in_use'];}
        $zone=$a['zone'];
        if($this->db->value("SELECT 1 FROM dns_operations WHERE zone_ref=? AND hostname=? AND status<>'completed' LIMIT 1",[$zone['id'],$name])
            ||$this->db->value("SELECT 1 FROM domains WHERE hostname=? AND deleted_at IS NULL LIMIT 1",[$name])){
            return ['reason'=>'in_use'];
        }
        $proof=$this->receipt($name,$zone,$a['synced_at'],$entry);
        if(!$proof){return ['reason'=>'no_receipt'];}
        return ['target'=>$name,'zone_id'=>(int)$zone['id'],'synced_at'=>$a['synced_at'],'receipt'=>$proof];
    }

    /** An executed DNS delete must never be retried because optional local cleanup failed. */
    public static function finish(Database $db,Cloud $cloud,array $zone,string $name,array $plan,string $source,?array $remaining,string $guard):void
    {
        try{
            $clear=$remaining!==null;
            foreach($remaining??[] as $record){
                if(($record['name']??null)!==$name||in_array($record['type']??null,['A','AAAA','CNAME','NS'],true)){
                    $clear=false;
                }
            }
            // Recheck the alias itself without holding database locks across network I/O.
            $check=new self($db);
            $occupied=$invalid=[];
            foreach($plan as $item){
                if(!$item['hostname']){continue;}
                $alias=$check->owner($item['hostname']);
                if(!$alias||(int)$alias['id']!==$item['zone_ref']){$occupied[$item['entry_id']]=true;continue;}
                try{$rows=$cloud->dns((int)$alias['account_id'])->records($alias['cf_id'],$item['hostname']);}
                catch(\Throwable){$rows=null;}
                if($rows!==[]){
                    $occupied[$item['entry_id']]=true;
                    // Do not let a later local cleanup trust a contradicted or unverifiable alias snapshot.
                    $invalid[(int)$alias['id']]=true;
                }
            }
            $db->writeWithRetry(function()use($db,$zone,$name,$plan,$source,$occupied,$invalid,$clear,$guard,$remaining){
                (new DnsGuard($db))->finish($guard,$remaining===null);
                foreach(array_keys($invalid) as $id){(new ZoneDns($db))->markStale($id);}
                if(!$clear){
                    (new Audit($db))->write('worker','entry.cleanup_skipped',$source.' 同名解析未清空或核验未完成，请同步 DNS 后重新检查入口');
                    return;
                }
                $health=new self($db);
                $owner=$health->owner($name);
                if(!$owner||(int)$owner['account_id']!==(int)$zone['account_id']||$owner['cf_id']!==$zone['cf_id']){throw new AppException('主域名归属已变化');}
                foreach($plan as $item){
                    $id=$item['entry_id'];
                    $entry=$db->one('SELECT * FROM entries WHERE id=? AND deleted_at IS NULL FOR UPDATE',[$id]);
                    $proof=$entry?$health->missing($entry):null;
                    if(($proof['target']??null)!==$name||($item['target_version']??null)!==(int)$entry['target_version']
                        ||$entry['name']!==$item['name']||$entry['hostname']!==$item['hostname']
                        ||(int)$entry['zone_ref']!==$item['zone_ref']){
                        (new Audit($db))->write('worker','entry.cleanup_skipped',$source.' 保留入口 #'.$id.'，配置或引用已变化，或缺少删除凭据');
                        continue;
                    }
                    if(isset($occupied[$id])){
                        (new Audit($db))->write('worker','entry.cleanup_skipped',$source.' 入口 #'.$id.' 存在解析，保留配置');
                        continue;
                    }
                    $health->archive($entry,'worker',$source);
                }
            });
        }catch(\Throwable $e){
            // Rollback leaves the durable guard intact. The next worker tick
            // invalidates the snapshots and records a single skip, without DNS I/O.
            error_log('Entry cleanup deferred for '.$source.' '.get_class($e));
        }
    }

    public function archive(array $entry,string $actor,string $reason):void
    {
        $id=(int)$entry['id'];
        $changed=$this->db->run("UPDATE entries SET active=0,deleted_at=UTC_TIMESTAMP(),hostname=NULL,zone_ref=NULL
            WHERE id=? AND target_version=? AND deleted_at IS NULL AND active=1",[$id,(int)$entry['target_version']]);
        if(!$changed->rowCount()){throw new AppException('待清理的数据已变化，请重新预览',409,'cleanup_preview_changed');}
        (new Audit($this->db))->write($actor,'entry.invalid_archived','归档失效优选入口 #'.$id.' '.$entry['name'].' → '.self::target($entry).' · '.$reason);
    }
}
