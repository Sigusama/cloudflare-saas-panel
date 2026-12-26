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
            ||$this->db->value('SELECT 1 FROM domains WHERE entry_id=? LIMIT 1',[$id])){return false;}
        // A previously adopted alias may have no entry_routes row.
        return !$this->db->value("SELECT 1 FROM domain_changes WHERE
            CAST(JSON_UNQUOTE(JSON_EXTRACT(from_config,'$.entry.id')) AS UNSIGNED)=?
            OR CAST(JSON_UNQUOTE(JSON_EXTRACT(to_config,'$.entry.id')) AS UNSIGNED)=? LIMIT 1",[$id,$id]);
    }

    public function releaseEntry(int $id):void
    {
        $entry=$this->db->one('SELECT * FROM entries WHERE id=? FOR UPDATE',[$id]);
        if($entry&&$this->releasableEntry($entry)){
            $this->db->run('UPDATE entries SET hostname=NULL,zone_ref=NULL WHERE id=? AND deleted_at IS NOT NULL',[$id]);
        }
    }

    /** Consider only origins tied to a fully withdrawn installation. Never
     * recycle adopted aliases, retained SaaS hosts, or a "forget" operation. */
    public function origins(?int $domainId=null):array
    {
        $candidates=[];
        $where=$domainId===null?'':' AND d.id=?';
        $history=$this->db->all("SELECT d.id,d.origin_id,d.applied_config FROM domains d
            JOIN jobs j ON j.id=(SELECT MAX(jj.id) FROM jobs jj WHERE jj.domain_id=d.id)
            WHERE d.deleted_at IS NOT NULL AND d.status='unmanaged' AND d.cf_hostname_id IS NULL AND d.adopted=0
            AND j.status='completed' AND j.kind IN ('remove','rollback') $where",$domainId===null?[]:[$domainId]);
        foreach($history as $d){
            $candidates[(int)$d['origin_id']]=true;
            foreach($this->db->all('SELECT from_config,to_config FROM domain_changes WHERE domain_id=?',[$d['id']]) as $pair){
                foreach($pair as $json){$candidates[(int)(json_decode($json,true)['origin']['id']??0)]=true;}
            }
        }
        if(!$candidates){return [];}
        $blocked=[];
        foreach($this->db->run("SELECT c.from_config,c.to_config FROM domain_changes c JOIN domains d ON d.id=c.domain_id
            WHERE d.deleted_at IS NULL OR d.cf_hostname_id IS NOT NULL OR c.status IN ('queued','applying','restoring','rollback_failed')") as $pair){
            foreach($pair as $json){$blocked[(int)(json_decode($json,true,512,JSON_THROW_ON_ERROR)['origin']['id']??0)]=true;}
        }
        ksort($candidates);
        $rows=[];
        foreach(array_diff_key($candidates,$blocked) as $id=>$_){
            $o=$this->db->one("SELECT o.* FROM origins o JOIN profiles p ON p.id=o.profile_id JOIN accounts a ON a.id=p.account_id
                WHERE o.id=? AND o.active=1 AND o.deleted_at IS NULL AND o.external_dns_json IS NULL
                AND (o.source_ip IS NOT NULL OR o.source_hostname IS NOT NULL)
                AND a.active=1 AND a.deleted_at IS NULL
                AND NOT EXISTS(SELECT 1 FROM managed_sources s WHERE s.hostname=o.hostname AND s.state<>'deleted')
                AND NOT EXISTS(SELECT 1 FROM domains d WHERE d.origin_id=o.id AND (d.deleted_at IS NULL OR d.cf_hostname_id IS NOT NULL OR d.adopted=1))
                AND NOT EXISTS(SELECT 1 FROM jobs j JOIN domains d ON d.id=j.domain_id WHERE d.origin_id=o.id AND j.status NOT IN ('cancelled','completed'))",[$id]);
            if($o){$rows[]=$o;}
        }
        return $rows;
    }

    public function archiveOrigin(int $id):void
    {
        $this->db->run('UPDATE origins SET active=0,deleted_at=UTC_TIMESTAMP() WHERE id=? AND deleted_at IS NULL',[$id]);
    }

    public function afterWithdrawal(int $domainId):void
    {
        foreach($this->origins($domainId) as $origin){
            $this->archiveOrigin((int)$origin['id']);
            (new Audit($this->db))->write('system','origin.archived','归档已解除引用的自动回源 #'.$origin['id'],$domainId);
        }
    }
}
