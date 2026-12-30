<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{Database,Validator,AppException};

/** An administrator reviews one scope at a time. No provider or queue access. */
final class LocalCleanup
{
    private array $items=[];
    private array $skipped=[];
    private array $actions=[];
    private array $totals=[];
    private \HashContext $digest;
    private string $lock;
    private array $paused=[];

    public function __construct(private Database $db) {}

    private function add(string $kind,int $id,string $label,array $row,int $count=1,array $args=[]):void
    {
        $this->totals[$kind]=($this->totals[$kind]??0)+$count;
        $this->items[]=compact('kind','id','count')+['name'=>$label];
        $this->actions[]=[$kind,$id,$args];
        hash_update($this->digest,serialize([$kind,$row,$args]));
    }

    public function build(string $scope,string $cutoff,bool $lock=false):array
    {
        $this->lock=$lock?' FOR UPDATE':'';
        $this->digest=hash_init('sha256');
        $this->items=$this->skipped=$this->actions=$this->totals=[];
        hash_update($this->digest,serialize([$scope,$cutoff]));
        // Lock the hold range during confirmation, including when the original
        // preview preceded a failed refresh. Other zones remain independently eligible.
        $this->paused=[];
        foreach($this->db->all("SELECT name FROM settings WHERE name LIKE 'dns_cleanup_hold_%' OR name LIKE 'dns_guard_%' ORDER BY name".$this->lock) as $row){
            if(!preg_match('/^dns_(?:cleanup_hold|guard)_([0-9]+)(?:_[a-z0-9]+)?$/D',$row['name'],$m)||isset($this->paused[(int)$m[1]])){continue;}
            $zone=$this->db->one('SELECT id,name,account_id,cf_id FROM zones WHERE id=?',[(int)$m[1]]);
            if(!$zone){continue;}
            $this->paused[(int)$zone['id']]=$zone;
            $this->skipped[]=['id'=>(int)$zone['id'],'name'=>$zone['name'],'reason'=>'dns_sync_pending'];
        }
        switch($scope){
            case 'resources':$this->resources();break;
            case 'zones':$this->zones();break;
            case 'history':$this->history($cutoff);break;
            default:throw new AppException('请选择有效的清理范围',422);
        }
        return ['scope'=>$scope,'cutoff'=>$cutoff,'items'=>$this->items,'skipped'=>$this->skipped,
            'totals'=>$this->totals,'signature'=>hash_final($this->digest)];
    }

    private function resources():void
    {
        $releases=HostnameRecheck::receipts($this->db,$this->lock!=='');
        $health=new EntryHealth($this->db);
        $unused=new UnusedResources($this->db,$health->references());
        foreach($releases as $domain=>$receipt){
            if(isset($this->paused[$receipt['dns']])||!$health->references()->retiredRelease($domain)){continue;}
            // Bind consent to the exact receipt. Only the domain ID and name
            // are sent to the browser, never the provider ID or nonce.
            $this->add('recheck_receipts',$domain,$receipt['name'],$receipt,1,$receipt);
        }
        $blocked=[];
        foreach($this->paused as $z){$blocked[$z['account_id']][$z['cf_id']]=true;}
        foreach($unused->origins(null,$this->lock!=='',$blocked) as $row){
            $this->add('origins',(int)$row['id'],$row['hostname'],$row,1,$row['withdrawals']);
        }
        foreach($this->db->all("SELECT e.* FROM entries e LEFT JOIN zones z ON z.id=e.zone_ref LEFT JOIN accounts a ON a.id=z.account_id
            WHERE e.deleted_at IS NOT NULL AND e.hostname IS NOT NULL AND (e.zone_ref IS NULL OR (a.active=1 AND a.deleted_at IS NULL)) ORDER BY e.id".$this->lock) as $entry){
            if($entry['zone_ref']!==null&&isset($this->paused[$entry['zone_ref']])){continue;}
            $plan=$unused->entryPlan($entry,$this->lock!=='');
            if($plan!==null){$this->add('entries',(int)$entry['id'],$entry['hostname'],$entry,1,$plan);}
        }
        foreach($this->db->all("SELECT * FROM entries WHERE deleted_at IS NULL AND (kind='cname' OR hostname IS NOT NULL) ORDER BY id".$this->lock) as $entry){
            if($entry['zone_ref']!==null&&isset($this->paused[$entry['zone_ref']])){continue;}
            if($entry['hostname']){
                $route=$this->db->one('SELECT * FROM entry_routes WHERE entry_id=?',[$entry['id']]);
                if(in_array($health->routeStatus($entry,$route),['missing','changed'],true)){
                    $this->skipped[]=['name'=>$entry['name'].' · '.$entry['hostname'],'id'=>(int)$entry['id'],'reason'=>'deployed'];
                    continue;
                }
            }
            $proof=$health->missing($entry);
            if(!$proof){continue;}
            $name=$entry['name'].' · '.($entry['hostname']?$entry['hostname'].' → ':'').EntryHealth::target($entry);
            if(isset($proof['reason'])){
                $this->skipped[]=['name'=>$name,'id'=>(int)$entry['id'],'reason'=>$proof['reason']];
                continue;
            }
            $this->add('invalid_entries',(int)$entry['id'],$name,$entry,1,$proof);
            foreach($health->references()->releasedFor((int)$entry['id']) as $domain){
                hash_update($this->digest,serialize([$domain,$releases[$domain]['nonce']??null]));
            }
        }
        // Old successful deletes could leave the exact former record in the
        // current snapshot. Never match by hostname alone or remove a different ID.
        $targets=[];
        // Older managed_sources tables inherited the database collation.
        // Merge the two evidence streams in PHP, without coercing JSON or IDs.
        $receipts=["SELECT c.account_id,c.zone_id,c.record_id,c.before_json AS receipt FROM dns_changes c
            JOIN domains d ON d.id=c.domain_id JOIN jobs j ON j.id=c.job_id
            WHERE c.action='delete' AND c.state='applied' AND j.kind='remove' AND j.status='completed' AND d.deleted_at IS NOT NULL",
            "SELECT s.account_id,s.zone_id,s.record_id,s.after_json AS receipt FROM managed_sources s
            JOIN domains d ON d.id=s.domain_id WHERE s.state='deleted' AND d.deleted_at IS NOT NULL AND s.record_id IS NOT NULL"];
        foreach($receipts as $sql){
            foreach($this->db->run($sql) as $receipt){
                $r=json_decode($receipt['receipt']??'null',true);
                if(!$r||empty($r['id'])||$r['id']!==$receipt['record_id']){continue;}
                $targets[$receipt['account_id']][$receipt['zone_id']][$r['id']]=ObservedDns::fingerprint([$r]);
            }
        }
        ksort($targets);
        foreach($targets as $account=>$byZone){
            ksort($byZone);
            foreach($byZone as $zone=>$ids){
                $row=$this->db->one("SELECT z.id,z.name,s.records_json,s.synced_at FROM zones z JOIN accounts a ON a.id=z.account_id
                    JOIN zone_dns_snapshots s ON s.zone_ref=z.id
                    WHERE a.id=? AND z.cf_id=? AND z.status='active' AND a.active=1 AND a.deleted_at IS NULL
                    AND NOT EXISTS (SELECT 1 FROM dns_operations o WHERE o.zone_ref=z.id AND o.status<>'completed')".$this->lock,[$account,$zone]);
                if(!$row||isset($this->paused[$row['id']])){continue;}
                $remove=[];
                foreach(json_decode($row['records_json'],true,512,JSON_THROW_ON_ERROR) as $r){
                    if(!isset($ids[$r['id']])||$ids[$r['id']]!==ObservedDns::fingerprint([$r])){continue;}
                    if($this->db->value('SELECT id FROM domains WHERE hostname=? AND deleted_at IS NULL',[$r['name']])
                        ||$this->db->value("SELECT id FROM managed_sources WHERE hostname=? AND state<>'deleted'",[$r['name']])){continue;}
                    $remove[]=$r['id'];
                }
                if($remove){$this->add('dns_records',(int)$row['id'],$row['name'],$row,count($remove),$remove);}
            }
        }
    }

    private function zones():void
    {
        $protected=[];
        foreach($this->db->run("SELECT applied_config AS cfg FROM domains WHERE deleted_at IS NULL AND applied_config IS NOT NULL
            UNION ALL SELECT from_config FROM domain_changes WHERE status IN ('queued','applying','restoring','rollback_failed')
            UNION ALL SELECT to_config FROM domain_changes WHERE status IN ('queued','applying','restoring','rollback_failed')") as $row){
            $cfg=json_decode($row['cfg'],true,512,JSON_THROW_ON_ERROR);
            $e=$cfg['entry']??[];
            $protected[$e['dns_account_id']??0][$e['dns_zone_id']??'']=true;
            foreach([$cfg['profile']??[],$cfg['origin']['external_dns']??[],...($cfg['observed_dns']??[])] as $hop){
                $protected[$hop['account_id']??0][$hop['zone_id']??'']=true;
            }
        }
        foreach($this->db->run("SELECT z.*,s.records_json,s.synced_at FROM zones z JOIN accounts a ON a.id=z.account_id
            LEFT JOIN zone_dns_snapshots s ON s.zone_ref=z.id
            WHERE z.status='unavailable' AND a.active=1 AND a.deleted_at IS NULL ORDER BY z.id".$this->lock) as $row){
            $id=(int)$row['id'];$account=(int)$row['account_id'];$cf=$row['cf_id'];
            if(isset($this->paused[$id])){continue;}
            if(isset($protected[$account][$cf])
                ||$this->db->value('SELECT id FROM domains WHERE dns_account_id=? AND dns_zone_id=? AND deleted_at IS NULL LIMIT 1',[$account,$cf])
                ||$this->db->value('SELECT id FROM profiles WHERE account_id=? AND zone_id=? AND deleted_at IS NULL LIMIT 1',[$account,$cf])
                ||$this->db->value('SELECT id FROM entries WHERE zone_ref=? AND deleted_at IS NULL LIMIT 1',[$id])
                ||$this->db->value("SELECT id FROM managed_sources WHERE account_id=? AND zone_id=? AND state<>'deleted' LIMIT 1",[$account,$cf])
                ||$this->db->value("SELECT id FROM dns_operations WHERE zone_ref=? AND status<>'completed' LIMIT 1",[$id])
                ||$this->db->value("SELECT r.id FROM discovery_runs r JOIN discovery_zones z ON z.run_id=r.id WHERE z.zone_ref=? AND r.state<>'completed' LIMIT 1",[$id])){
                $this->skipped[]=['name'=>$row['name'],'id'=>$id,'reason'=>'in_use'];continue;
            }
            $this->add('zones',$id,$row['name'],$row);
            $this->totals['dns_records']=($this->totals['dns_records']??0)+count(json_decode($row['records_json']??'[]',true));
        }
    }

    private function history(string $cutoff):void
    {
        // Keep the newest complete scan per zone, including when a new scan
        // is only partially complete. Never prune a mixed disabled-account run.
        $protected=[];
        foreach($this->db->run("SELECT context_json FROM jobs WHERE status NOT IN ('completed','cancelled')") as $job){
            $protected[(int)(JobPolicy::context($job)['inventory_run_id']??0)]=true;
        }
        if($this->paused){
            foreach($this->db->run('SELECT run_id,zone_ref FROM discovery_zones') as $z){
                if(isset($this->paused[$z['zone_ref']])){$protected[(int)$z['run_id']]=true;}
            }
        }
        $runs=[];
        $sql="SELECT r.* FROM discovery_runs r WHERE r.state='completed' AND r.updated_at<?
            AND EXISTS(SELECT 1 FROM discovery_zones dz WHERE dz.run_id=r.id)
            AND NOT EXISTS(SELECT 1 FROM discovery_zones dz LEFT JOIN accounts a ON a.id=dz.account_id
                WHERE dz.run_id=r.id AND (a.id IS NULL OR a.active=0 OR a.deleted_at IS NOT NULL OR NOT EXISTS(
                    SELECT 1 FROM discovery_zones newer JOIN discovery_runs nr ON nr.id=newer.run_id
                    WHERE newer.zone_ref=dz.zone_ref AND newer.account_id=dz.account_id AND nr.state='completed'
                    AND newer.run_id>r.id AND newer.dns_status='completed' AND newer.read_saas>=dz.read_saas
                    AND (dz.read_saas=0 OR newer.hostnames_status='completed')))) ORDER BY r.id";
        foreach($this->db->all($sql.$this->lock,[$cutoff]) as $row){
            $id=(int)$row['id'];if(isset($protected[$id])){continue;}
            foreach(['discovery_zones'=>'position','discovery_items'=>'item_key'] as $table=>$key){
                foreach($this->db->run("SELECT * FROM $table WHERE run_id=? ORDER BY $key".$this->lock,[$id]) as $data){
                    hash_update($this->digest,serialize($data));
                }
            }
            $this->add('runs',$id,$row['updated_at'].' UTC',$row);
            $runs[$id]=true;
        }
        // Retain the evidence for unresolved origins and entry deployments even
        // when the administrator prunes operation history before resources.
        $eligible=[];
        foreach($this->db->run("SELECT o.*,z.name AS zone_name FROM dns_operations o JOIN zones z ON o.zone_ref=z.id JOIN accounts a ON z.account_id=a.id
            WHERE o.status='completed' AND o.updated_at<? AND o.before_json<>'[]' AND a.active=1 AND a.deleted_at IS NULL
            AND NOT EXISTS (
                SELECT 1 FROM entries e WHERE e.deleted_at IS NULL AND e.kind='cname'
                    AND o.action='delete' AND o.write_planned=1 AND JSON_UNQUOTE(JSON_EXTRACT(e.targets,'$[0]'))=o.hostname
            )
            AND NOT EXISTS (
                SELECT 1 FROM entries e JOIN entry_routes r ON r.entry_id=e.id
                WHERE o.action='delete' AND o.domain_id IS NULL AND o.write_planned=1
                AND e.zone_ref=o.zone_ref AND e.hostname=CAST(o.hostname AS BINARY) AND e.deleted_at<=o.created_at
                AND CAST(r.hostname AS BINARY)=e.hostname AND r.account_id=z.account_id AND CAST(r.zone_id AS BINARY)=z.cf_id AND r.state='applied'
            )
            AND NOT EXISTS (
                SELECT 1 FROM domains d JOIN origins r ON r.id=d.origin_id
                WHERE o.action='delete' AND o.domain_id IS NULL AND o.write_planned=1
                AND d.dns_account_id=z.account_id AND d.dns_zone_id=z.cf_id AND d.hostname=CAST(o.hostname AS BINARY)
                AND d.deleted_at<=o.created_at AND d.status='unmanaged' AND d.cf_hostname_id IS NULL AND d.adopted=0
                AND r.active=1 AND r.deleted_at IS NULL AND r.external_dns_json IS NULL
                AND (r.source_ip IS NOT NULL OR r.source_hostname IS NOT NULL)
            ) ORDER BY o.id".$this->lock,[$cutoff]) as $op){
            if(isset($this->paused[$op['zone_ref']])){continue;}
            $id=(int)$op['id'];$eligible[$id]=true;
            $recovery=json_decode($op['options_json'],true)['worker_recovery']??null;
            $this->add('operations',$id,$op['zone_name'].' · '.$op['updated_at'].' UTC',$op,1,
                $recovery?['worker_recovery'=>$recovery]:[]);
        }
        foreach($this->db->run('SELECT * FROM idempotency_requests WHERE created_at<? AND response_json IS NOT NULL ORDER BY owner,request_key'.$this->lock,[$cutoff]) as $row){
            $response=json_decode($row['response_json'],true,512,JSON_THROW_ON_ERROR);
            $run=(int)($response['run']['id']??0);
            if(isset($this->paused[$response['zone_id']??0])){continue;}
            $operations=array_column($response['items']??[],'operation_id');
            if($run&&isset($runs[$run])&&isset($response['zones'])){
                $read=true;
            }elseif(isset($response['zone_id'],$response['action'])&&$operations){
                foreach($operations as $id){
                    if(!isset($eligible[(int)$id])&&!$this->db->value("SELECT id FROM dns_operations WHERE id=? AND zone_ref=? AND status='completed' AND before_json='[]'",[$id,$response['zone_id']])){continue 2;}
                }
                $read=false;
            }else{continue;}
            $this->add('responses',0,$row['created_at'].' UTC',$row,1,[$row['owner'],$row['request_key'],$read]);
        }
    }

    public function apply(string $actor,array $plan):void
    {
        $unused=new UnusedResources($this->db);
        $health=null;
        foreach($this->actions as [$kind,$id,$args]){
            switch($kind){
                case 'recheck_receipts':
                    // Receipt-only actions run first and have disjoint domain IDs.
                    $receiptRefs??=new EntryReferences($this->db);
                    HostnameRecheck::discardRetired($this->db,$args,$receiptRefs);
                    break;
                case 'origins':$unused->archiveOrigin($id,$args);break;
                case 'entries':$unused->releaseEntry($id,$args,$actor);break;
                case 'invalid_entries':
                    $row=$this->db->one('SELECT * FROM entries WHERE id=? AND deleted_at IS NULL FOR UPDATE',[$id]);
                    $health??=new EntryHealth($this->db);
                    if(!$row||$health->missing($row)!==$args){throw new AppException('待清理的数据已变化，请重新预览',409,'cleanup_preview_changed');}
                    $health->archive($row,$actor,'历史清理');
                    break;
                case 'dns_records':
                    $rows=json_decode($this->db->value('SELECT records_json FROM zone_dns_snapshots WHERE zone_ref=? FOR UPDATE',[$id]),true,512,JSON_THROW_ON_ERROR);
                    $keep=array_values(array_filter($rows,fn($r)=>!in_array($r['id'],$args,true)));
                    if(count($rows)-count($keep)!==count($args)){throw new AppException('待清理的数据已变化，请重新预览',409,'cleanup_preview_changed');}
                    $this->db->run('UPDATE zone_dns_snapshots SET records_json=? WHERE zone_ref=?',[Validator::json($keep),$id]);
                    break;
                case 'zones':
                    $this->db->run('DELETE FROM zone_dns_snapshots WHERE zone_ref=?',[$id]);
                    (new ZoneDns($this->db))->clearMarkers((int)$id);
                    $this->db->run("UPDATE zones SET status='archived' WHERE id=? AND status='unavailable'",[$id]);
                    break;
                case 'runs':
                    $this->db->run("DELETE FROM discovery_runs WHERE id=? AND state='completed'",[$id]);
                    break;
                case 'operations':
                    // Remove record payloads and receipts, retain only the small recovery summary.
                    $this->db->run("UPDATE dns_operations SET before_json='[]',after_json=NULL,options_json=? WHERE id=? AND status='completed'",
                        [$args?Validator::json($args):'{}',$id]);
                    break;
                case 'responses':
                    [$owner,$key,$read]=$args;
                    if($read){$this->db->run('DELETE FROM idempotency_requests WHERE owner=? AND request_key=?',[$owner,$key]);}
                    else{$this->db->run('UPDATE idempotency_requests SET response_json=? WHERE owner=? AND request_key=?',[Validator::json(['history_expired'=>true]),$owner,$key]);}
                    break;
            }
        }
        (new Audit($this->db))->write($actor,'local.history_cleaned','清理本地历史数据 '.Validator::json([$plan['scope'],$plan['cutoff'],$plan['totals']]));
    }
}
