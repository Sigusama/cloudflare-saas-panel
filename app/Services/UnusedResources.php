<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\Database;

/** Local only. Never infer permission to remove provider records from a missing reference. */
final class UnusedResources
{
    public function __construct(private Database $db) {}

    public function releasableEntry(array $entry):bool
    {
        $id=(int)$entry['id'];
        if(!$entry['hostname']||!$entry['deleted_at']||$entry['active']){return false;}
        if($this->db->value('SELECT 1 FROM entry_routes WHERE entry_id=? OR hostname=? LIMIT 1',[$id,$entry['hostname']])
            ||$this->db->value("SELECT 1 FROM dns_operations WHERE action='preferred' AND status<>'completed'
                AND CAST(JSON_UNQUOTE(JSON_EXTRACT(options_json,'$.entry_id')) AS UNSIGNED)=? LIMIT 1",[$id])){return false;}

        // A DNS-only or proxied record can select an entry without ever deploying it.
        // Retain its historical ID and config, but let a retired selection free the name.
        foreach($this->db->run('SELECT * FROM domains WHERE entry_id=?',[$id]) as $domain){
            if(!$this->archivedDirect($domain,$domain['applied_config'])){return false;}
        }
        foreach($this->db->run("SELECT d.*,c.status AS change_state,c.from_config,c.to_config
            FROM domain_changes c JOIN domains d ON d.id=c.domain_id WHERE
            CAST(JSON_UNQUOTE(JSON_EXTRACT(c.from_config,'$.entry.id')) AS UNSIGNED)=?
            OR CAST(JSON_UNQUOTE(JSON_EXTRACT(c.to_config,'$.entry.id')) AS UNSIGNED)=?",[$id,$id]) as $change){
            if(in_array($change['change_state'],['queued','applying','restoring','rollback_failed'],true)){return false;}
            foreach(['from_config','to_config'] as $field){
                $config=json_decode($change[$field],true,512,JSON_THROW_ON_ERROR);
                if((int)($config['entry']['id']??0)===$id&&!$this->archivedDirect($change,$change[$field])){return false;}
            }
        }
        return true;
    }

    private function archivedDirect(array $domain,?string $json):bool
    {
        $config=json_decode($json??'{}',true,512,JSON_THROW_ON_ERROR);
        return $domain['deleted_at']!==null&&$domain['status']==='unmanaged'
            &&!$domain['adopted']&&!$domain['cf_hostname_id']&&!$domain['hostname_created']
            &&in_array($config['dns_mode']??null,['dns_only','proxied'],true)
            &&empty($config['observed_dns'])&&empty($config['origin']['external_dns'])
            &&!$this->db->value("SELECT 1 FROM jobs WHERE domain_id=? AND status NOT IN ('completed','cancelled') LIMIT 1",[$domain['id']]);
    }

    public function releaseEntry(int $id):void
    {
        $entry=$this->db->one('SELECT * FROM entries WHERE id=? FOR UPDATE',[$id]);
        if($entry&&$this->releasableEntry($entry)){
            $this->db->run('UPDATE entries SET hostname=NULL,zone_ref=NULL WHERE id=? AND deleted_at IS NOT NULL',[$id]);
        }
    }

    /** Only fully withdrawn installations. Forget alone never relinquishes the origin. */
    public function origins(?int $domainId=null,bool $lock=false):array
    {
        $candidates=$proofs=$blocked=[];
        $withdrawals=new DirectWithdrawal($this->db);
        $where=$domainId===null?'':' AND d.id=?';
        $history=$this->db->all("SELECT d.*,j.kind AS last_kind,j.status AS last_status FROM domains d
            JOIN jobs j ON j.id=(SELECT MAX(jj.id) FROM jobs jj WHERE jj.domain_id=d.id)
            WHERE d.deleted_at IS NOT NULL AND d.status='unmanaged' AND d.cf_hostname_id IS NULL AND d.adopted=0
            $where ORDER BY d.id".($lock?' FOR UPDATE':''),$domainId===null?[]:[$domainId]);
        foreach($history as $d){
            $origin=(int)$d['origin_id'];
            if($d['last_status']!=='completed'||!in_array($d['last_kind'],['remove','rollback'],true)){
                $proof=$withdrawals->proof($d,$lock);
                if(!$proof){$blocked[$origin]=true;continue;}
                $proofs[$origin][]=$proof;
            }
            $candidates[$origin]=true;
            foreach($this->db->all('SELECT from_config,to_config FROM domain_changes WHERE domain_id=?',[$d['id']]) as $pair){
                foreach($pair as $json){$candidates[(int)(json_decode($json,true)['origin']['id']??0)]=true;}
            }
        }
        if(!$candidates){return [];}
        foreach($this->db->run("SELECT c.from_config,c.to_config FROM domain_changes c JOIN domains d ON d.id=c.domain_id
            WHERE d.deleted_at IS NULL OR d.cf_hostname_id IS NOT NULL OR c.status IN ('queued','applying','restoring','rollback_failed')") as $pair){
            foreach($pair as $json){$blocked[(int)(json_decode($json,true,512,JSON_THROW_ON_ERROR)['origin']['id']??0)]=true;}
        }
        ksort($candidates);
        $rows=[];
        foreach(array_diff_key($candidates,$blocked) as $id=>$_){
            // A second forgotten installation needs its own evidence. Only a
            // full preview evaluates all installations together.
            if($domainId!==null&&$this->db->value('SELECT 1 FROM domains WHERE origin_id=? AND id<>? LIMIT 1',[$id,$domainId])){continue;}
            $o=$this->db->one("SELECT o.* FROM origins o JOIN profiles p ON p.id=o.profile_id JOIN accounts a ON a.id=p.account_id
                WHERE o.id=? AND o.active=1 AND o.deleted_at IS NULL AND o.external_dns_json IS NULL
                AND (o.source_ip IS NOT NULL OR o.source_hostname IS NOT NULL)
                AND a.active=1 AND a.deleted_at IS NULL
                AND NOT EXISTS(SELECT 1 FROM managed_sources s WHERE s.hostname=o.hostname AND s.state<>'deleted')
                AND NOT EXISTS(SELECT 1 FROM domains d WHERE d.origin_id=o.id AND (d.deleted_at IS NULL OR d.cf_hostname_id IS NOT NULL OR d.adopted=1))
                AND NOT EXISTS(SELECT 1 FROM jobs j JOIN domains d ON d.id=j.domain_id WHERE d.origin_id=o.id AND j.status NOT IN ('cancelled','completed'))".($lock?' FOR UPDATE':''),[$id]);
            if($o){$rows[]=$o+['withdrawals'=>$proofs[$id]??[]];}
        }
        return $rows;
    }

    public function archiveOrigin(int $id,array $proofs=[]):void
    {
        foreach($proofs as $proof){(new DirectWithdrawal($this->db))->mark($proof);}
        $this->db->run('UPDATE origins SET active=0,deleted_at=UTC_TIMESTAMP() WHERE id=? AND deleted_at IS NULL',[$id]);
    }

    public function afterWithdrawal(int $domainId):void
    {
        foreach($this->origins($domainId,true) as $origin){
            $this->archiveOrigin((int)$origin['id'],$origin['withdrawals']);
            (new Audit($this->db))->write('system','origin.archived','归档已解除引用的自动回源 #'.$origin['id'],$domainId);
        }
    }
}
