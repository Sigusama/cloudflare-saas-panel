<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\Database;

/** Request-local reverse index. Build afresh inside every destructive transaction.
 * A domain can name its entry by ID, by an old snapshot and by alias at once. */
final class EntryReferences
{
    private array $aliases=[];
    private array $sources=[];
    private array $routes=[];
    private array $historyOnly=[];
    private array $reviewable=[];
    private array $released=[];
    private array $entryStates=[];
    private array $consumers=[];

    public function __construct(private Database $db)
    {
        foreach($db->run('SELECT id,hostname,zone_ref,active,deleted_at FROM entries') as $entry){
            if($entry['hostname']!==null){$this->aliases[self::name($entry['hostname'])]=$entry;}
            $this->entryStates[(int)$entry['id']]=$entry['deleted_at']===null?'current':
                ($entry['active']||$entry['hostname']!==null||$entry['zone_ref']!==null?'reserved':'retired');
        }
        foreach($db->run('SELECT entry_id FROM entry_routes') as $r){$this->routes[(int)$r['entry_id']]=true;}
        $this->add((int)((new Settings($db))->read()['entry_id']??0),'default');
        $this->domains();
        foreach($db->run("SELECT id,from_config,to_config FROM domain_changes WHERE status IN ('queued','applying','restoring','rollback_failed')") as $change){
            foreach(['from_config','to_config'] as $field){
                $this->configuration(json_decode($change[$field],true,512,JSON_THROW_ON_ERROR),'change:'.$change['id'],'active');
            }
        }
        foreach($db->run("SELECT id,hostname,options_json,after_json FROM dns_operations WHERE status<>'completed'") as $op){
            $source='operation:'.$op['id'];
            $opts=json_decode($op['options_json'],true,512,JSON_THROW_ON_ERROR);
            $this->add((int)($opts['entry_id']??0),$source);
            $this->alias($op['hostname'],$source);
            foreach(json_decode($op['after_json']??'[]',true)??[] as $r){
                $this->alias($r['name']??null,$source);
                if(($r['type']??null)==='CNAME'){$this->alias($r['content']??null,$source);}
            }
        }
        if(!$this->aliases){return;}
        foreach($db->run("SELECT id,kind,targets FROM entries WHERE kind='cname' AND deleted_at IS NULL") as $e){
            $this->alias(EntryHealth::target($e),'entry:'.$e['id']);
        }
        foreach(['origins'=>['hostname','source_hostname'],'profiles'=>['cname_target','fallback_origin']] as $table=>$fields){
            foreach($db->run('SELECT id,'.implode(',',$fields).' FROM '.$table.' WHERE deleted_at IS NULL') as $r){
                foreach($fields as $field){$this->alias($r[$field],$table.':'.$r['id']);}
            }
        }
    }

    private static function name(string $name):string{return strtolower(rtrim(trim($name),'.'));}

    private function add(int $id,string $source,string $kind='active'):void
    {
        if($id<=0){return;}
        $this->sources[$id][$source]=$kind;
        if($kind==='history'&&isset($this->released[$source])){
            $this->consumers[$this->released[$source]][$id]=true;
        }
    }

    private function alias(?string $name,string $source,string $kind='active'):void
    {
        if($name){$this->add((int)($this->aliases[self::name($name)]['id']??0),$source,$kind);}
    }

    private function configuration(array $cfg,string $source,string $kind):void
    {
        $entry=$cfg['entry']??[];
        $this->add((int)($entry['id']??0),$source,$kind);
        $this->alias($entry['hostname']??null,$source,$kind);
        if(($entry['kind']??null)==='cname'){$this->alias(EntryHealth::target($entry),$source,$kind);}
        $this->alias($cfg['origin']['source_hostname']??null,$source,$kind);
        foreach($cfg['observed_dns']??[] as $hop){
            if(!is_array($hop)){continue;}
            foreach(ObservedDns::dependencyNames($hop) as $name){$this->alias($name,$source,$kind);}
        }
    }

    private function domains():void
    {
        $db=$this->db;
        $busy=[];
        foreach($db->run("SELECT DISTINCT domain_id FROM jobs WHERE status NOT IN ('completed','cancelled')
            UNION SELECT domain_id FROM dns_operations WHERE domain_id IS NOT NULL AND status<>'completed'") as $r){
            $busy[(int)$r['domain_id']]=true;
        }
        $resources=[];
        foreach($db->run("SELECT domain_id FROM managed_sources WHERE state<>'deleted'
            UNION SELECT domain_id FROM verification_records WHERE status='present'
            UNION SELECT domain_id FROM dns_changes WHERE state='planned'") as $r){
            $resources[(int)$r['domain_id']]=true;
        }
        // An interrupted provider create may not have returned a hostname ID.
        foreach($db->run("SELECT d.id,j.context_json FROM domains d JOIN jobs j ON j.id=(
                SELECT MAX(last_job.id) FROM jobs last_job WHERE last_job.domain_id=d.id)
            WHERE d.deleted_at IS NOT NULL AND j.status='cancelled'") as $job){
            if(!empty(JobPolicy::context($job)['creation_pending'])){$resources[(int)$job['id']]=true;}
        }
        // Do not count a cached CNAME and its owning domain twice. Old
        // observations alone do not establish a live deployment.
        $owners=[];
        foreach($db->run("SELECT id,hostname,dns_account_id,dns_zone_id,deleted_at FROM domains
            WHERE deleted_at IS NULL OR adopted=1") as $d){
            $owners[$d['dns_account_id']][$d['dns_zone_id']][self::name($d['hostname'])]=$d;
        }
        if($owners||$this->aliases){
            foreach($db->run("SELECT z.id,z.account_id,z.cf_id FROM zones z JOIN accounts a ON a.id=z.account_id
                WHERE z.status<>'archived' AND a.deleted_at IS NULL") as $z){
                $business=$owners[$z['account_id']][$z['cf_id']]??[];
                if(!$business&&!$this->aliases){continue;}
                $json=$db->value('SELECT records_json FROM zone_dns_snapshots WHERE zone_ref=?',[$z['id']]);
                if(!$json){continue;}
                foreach(json_decode($json,true,512,JSON_THROW_ON_ERROR) as $r){
                    if(!in_array($r['type'],['A','AAAA','CNAME','NS'],true)){continue;}
                    $name=self::name($r['name']);
                    // Old imports may have an alias without an entry_routes row.
                    $alias=$this->aliases[$name]??null;
                    if($alias&&(int)$alias['zone_ref']===(int)$z['id']){$this->routes[(int)$alias['id']]=true;}
                    $owner=$business[$name]??null;
                    $retained=$owner&&$owner['deleted_at']!==null;
                    if($retained){$resources[(int)$owner['id']]=true;}
                    if($r['type']==='CNAME'){
                        $source=$owner?'domain:'.$owner['id']:'dns:'.$z['id'].':'.$name;
                        $this->alias($r['content']??null,$source,$retained?'protected':'active');
                    }
                }
            }
        }
        $receipts=HostnameRecheck::receipts($db);
        foreach($db->run("SELECT d.id,d.entry_id,d.hostname,d.status,d.deleted_at,d.adopted,d.cf_hostname_id,d.hostname_created,
            d.remote_json,d.applied_config,d.profile_id,d.dns_account_id,d.dns_zone_id,e.target_version
            FROM domains d LEFT JOIN entries e ON e.id=d.entry_id") as $d){
            $id=(int)$d['id'];
            $source='domain:'.$id;
            $kind='active';
            if($d['deleted_at']!==null&&!isset($busy[$id])){
                $remote=json_decode($d['remote_json']??'{}',true);
                $host=$d['cf_hostname_id']||!empty($remote['id']);
                $other=$d['hostname_created']||isset($resources[$id])||$d['status']!=='unmanaged';
                if($host&&!$other&&$d['adopted']&&!isset($this->routes[(int)$d['entry_id']])){
                    $this->reviewable[$id]=true;
                    if(isset($receipts[$id])&&$receipts[$id]['binding']===HostnameRecheck::binding($d)
                        &&$receipts[$id]['name']===self::name($d['hostname'])
                        &&$receipts[$id]['host']===($d['cf_hostname_id']?:($remote['id']??null))){
                        $this->released[$source]=$id;
                        $host=false;
                    }
                }
                if($host||$other){
                    $kind='protected';
                }elseif($d['adopted']){
                    $kind='history';
                    $this->historyOnly[$id]=true;
                }else{continue;}
            }
            $this->add((int)$d['entry_id'],$source,$kind);
            $this->alias($d['hostname'],$source,$kind);
            $this->configuration(json_decode($d['applied_config']??'{}',true,512,JSON_THROW_ON_ERROR),$source,$kind);
        }
    }

    public function reviewable(int $domain):bool
    {
        return isset($this->reviewable[$domain]);
    }

    /** Include indirect alias dependencies as well as the original entry. */
    public function releasedFor(int $entry):array
    {
        return array_values(array_intersect_key($this->released,$this->sources[$entry]??[]));
    }

    /** A receipt may also release an alias found in a frozen DNS chain.
     * Disabled entries and reserved prefixes still need their evidence. */
    public function retiredRelease(int $domain):bool
    {
        if(empty($this->consumers[$domain])){return false;}
        foreach($this->consumers[$domain] as $entry=>$_){
            if(($this->entryStates[$entry]??null)!=='retired'||isset($this->routes[$entry])){return false;}
        }
        return true;
    }

    public function wouldRestoreProtection(int $domain):bool
    {
        foreach($this->consumers[$domain]??[] as $entry=>$_){
            if(($this->entryStates[$entry]??null)==='current'&&!isset($this->routes[$entry])){return true;}
        }
        return false;
    }

    public function historicalAdoption(int $domain):bool
    {
        return isset($this->historyOnly[$domain]);
    }

    /** references remains the total number of blockers for older clients. */
    public function usage(int $id):array
    {
        $counts=array_count_values($this->sources[$id]??[]);
        $active=$counts['active']??0;
        $protected=$counts['protected']??0;
        $history=$counts['history']??0;
        // An adopted deployment can be an externally owned route. Its presence
        // bars even local archival. A panel deployment still uses EntryWithdrawal.
        if(isset($this->routes[$id])){$protected+=$history;$history=0;}
        return ['references'=>$active+$protected,'active_references'=>$active,
            'protected_references'=>$protected,'history_references'=>$history];
    }
}
