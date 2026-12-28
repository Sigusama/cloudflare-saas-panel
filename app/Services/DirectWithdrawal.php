<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{Database,Validator};

/** Evidence for "forget" followed by a separate, successful raw DNS delete.
 * Never infer a withdrawal from an empty cache or allocate a replacement job.
 */
final class DirectWithdrawal
{
    public function __construct(private Database $db) {}

    public function rememberForget(array $job):void
    {
        // IDs are monotonic even when forget, delete and recreate share a second.
        $context=JobPolicy::context($job);
        $context['forget_after_operation']=(int)$this->db->value('SELECT MAX(id) FROM dns_operations');
        unset($context['raw_withdrawal']);
        $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($context),$job['id']]);
    }

    private function followsForget(array $domain,array $op,array $context):bool
    {
        if($op['created_at']<$domain['deleted_at']){return false;}
        if(isset($context['forget_after_operation'])){
            return (int)$op['id']>(int)$context['forget_after_operation'];
        }
        // Pre-beta.34 jobs have no operation watermark. Use the last forget
        // event and, for same-second submissions, their audit insertion order.
        $event=$this->db->one("SELECT id,created_at FROM audit_logs WHERE domain_id=? AND event='domain.unmanaged' ORDER BY id DESC LIMIT 1",[$domain['id']]);
        if(!$event||$event['created_at']<$domain['deleted_at']){return false;}
        if($op['created_at']>$event['created_at']){return true;}
        if($op['created_at']<$event['created_at']){return false;}
        // The operation INSERT and its audit INSERT can straddle a second.
        // Require this operation's number and an audit after the forget event.
        return (bool)$this->db->value("SELECT 1 FROM audit_logs WHERE id>? AND event='dns.submitted' AND created_at>=? AND message LIKE ? LIMIT 1",
            [$event['id'],$op['created_at'],'%任务 #'.$op['id'].'；%']);
    }

    public function proof(array $domain,bool $lock=false):?array
    {
        $config=json_decode($domain['applied_config']??'{}',true,512,JSON_THROW_ON_ERROR);
        if(!$domain['deleted_at']||$domain['status']!=='unmanaged'||$domain['cf_hostname_id']||$domain['adopted']||$domain['hostname_created']
            ||!in_array($config['dns_mode']??null,['dns_only','proxied'],true)
            ||(int)($config['origin']['id']??0)!==(int)$domain['origin_id']
            ||!empty($config['origin']['external_dns'])||!empty($config['observed_dns'])){return null;}
        $id=(int)$domain['id'];
        $suffix=$lock?' FOR UPDATE':'';
        $job=$this->db->one('SELECT * FROM jobs WHERE domain_id=? ORDER BY id DESC LIMIT 1'.$suffix,[$id]);
        if(!$job||!in_array($job['status'],['completed','cancelled'],true)
            ||$this->db->value("SELECT 1 FROM jobs WHERE domain_id=? AND status NOT IN ('completed','cancelled') LIMIT 1",[$id])
            ||$this->db->value("SELECT 1 FROM domain_changes WHERE domain_id=? AND status IN ('queued','applying','restoring','rollback_failed') LIMIT 1",[$id])
            ||$this->db->value("SELECT 1 FROM managed_sources WHERE domain_id=? AND state<>'deleted' LIMIT 1",[$id])
            ||$this->db->value("SELECT 1 FROM dns_changes WHERE domain_id=? AND state='planned' LIMIT 1",[$id])
            ||$this->db->value("SELECT 1 FROM verification_records WHERE domain_id=? AND status='present' LIMIT 1",[$id])){return null;}
        $ctx=JobPolicy::context($job);
        if(isset($ctx['raw_withdrawal'])||!empty($ctx['creation_pending'])){return null;}
        $zone=$this->db->one("SELECT z.id,s.records_json,s.synced_at FROM zones z JOIN accounts a ON a.id=z.account_id
            JOIN zone_dns_snapshots s ON s.zone_ref=z.id WHERE z.account_id=? AND z.cf_id=?
            AND z.status='active' AND a.active=1 AND a.deleted_at IS NULL".$suffix,[$domain['dns_account_id'],$domain['dns_zone_id']]);
        if(!$zone||(new ZoneDns($this->db))->paused((int)$zone['id'])||$this->db->value('SELECT value FROM settings WHERE name=?',['dns_stale_'.$zone['id']])){return null;}
        $name=$domain['hostname'];
        foreach(json_decode($zone['records_json'],true,512,JSON_THROW_ON_ERROR) as $record){
            if($record['name']===$name&&in_array($record['type'],['A','AAAA','CNAME','NS'],true)){return null;}
        }
        $args=[$zone['id'],$name];
        if($this->db->value("SELECT 1 FROM dns_operations WHERE zone_ref=? AND hostname=? AND status<>'completed' LIMIT 1",$args)){return null;}
        $op=$this->db->one("SELECT * FROM dns_operations WHERE zone_ref=? AND hostname=? AND action='delete'
            AND status='completed' AND write_planned=1 AND domain_id IS NULL ORDER BY id DESC LIMIT 1".$suffix,$args);
        if(!$op||$op['after_json']!==null||$zone['synced_at']<$op['created_at']||!$this->followsForget($domain,$op,$ctx)){return null;}
        $before=json_decode($op['before_json'],true,512,JSON_THROW_ON_ERROR);
        if(count($before)!==1||empty($before[0]['id'])||$before[0]['id']!==$op['record_id']
            ||($before[0]['name']??null)!==$name||!in_array($before[0]['type']??null,['A','AAAA','CNAME'],true)){return null;}
        if(!array_filter(DnsMode::desired($domain,$config),fn($desired)=>DnsChanges::same($before[0],$desired))){return null;}
        return ['domain_id'=>$id,'job_id'=>(int)$job['id'],'operation_id'=>(int)$op['id'],
            'origin_id'=>(int)$domain['origin_id'],'version'=>(int)$domain['config_version'],
            'signature'=>hash('sha256',serialize([$op,$domain,$job,$zone]))];
    }

    public function mark(array $proof):void
    {
        $job=$this->db->one('SELECT * FROM jobs WHERE id=? AND domain_id=? FOR UPDATE',[$proof['job_id'],$proof['domain_id']]);
        $ctx=JobPolicy::context($job);
        // Keep a small receipt after the user prunes the old task payload.
        unset($proof['signature']);
        $ctx['raw_withdrawal']=$proof;
        $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($ctx),$job['id']]);
    }

    public static function confirmed(array $domain,array $job):bool
    {
        $proof=JobPolicy::context($job)['raw_withdrawal']??null;
        return $domain['deleted_at']!==null&&$domain['status']==='unmanaged'&&is_array($proof)
            &&in_array($job['status'],['completed','cancelled'],true)
            &&($proof['domain_id']??null)===(int)$domain['id']&&($proof['version']??null)===(int)$domain['config_version']
            &&($proof['origin_id']??null)===(int)$domain['origin_id']&&($proof['job_id']??null)===(int)$job['id'];
    }
}
