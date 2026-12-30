<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{AppException,Database};

/** Local only. Never infer permission to remove provider records from a missing reference. */
final class UnusedResources
{
    public function __construct(private Database $db,private ?EntryReferences $references=null) {}

    /** Null means protected, an empty array means no deployment ever existed. */
    public function entryPlan(array $entry,bool $lock=false):?array
    {
        $id=(int)$entry['id'];
        if(!$entry['hostname']||!$entry['deleted_at']||$entry['active']){return null;}
        $references=$this->references??new EntryReferences($this->db);
        if($references->usage($id)['references']){return null;}
        $routes=$this->db->all('SELECT * FROM entry_routes WHERE entry_id=? OR hostname=?'.($lock?' FOR UPDATE':''),
            [$id,$entry['hostname']]);
        $proof=[];
        if($routes){
            if(count($routes)!==1){return null;}
            $proof=(new EntryWithdrawal($this->db))->proof($entry,$routes[0],$lock);
            if(!$proof){return null;}
        }

        // Keep archived foreign keys and immutable snapshots. A preferred
        // reference needs both a completed withdrawal and deployment receipts.
        foreach($this->db->run('SELECT * FROM domains WHERE entry_id=?',[$id]) as $domain){
            if(!$this->retiredReference($domain,$domain['applied_config'],(bool)$proof,$references)){return null;}
        }
        foreach($this->db->run("SELECT d.*,c.status AS change_state,c.from_config,c.to_config
            FROM domain_changes c JOIN domains d ON d.id=c.domain_id WHERE
            CAST(JSON_UNQUOTE(JSON_EXTRACT(c.from_config,'$.entry.id')) AS UNSIGNED)=?
            OR CAST(JSON_UNQUOTE(JSON_EXTRACT(c.to_config,'$.entry.id')) AS UNSIGNED)=?",[$id,$id]) as $change){
            if(in_array($change['change_state'],['queued','applying','restoring','rollback_failed'],true)){return null;}
            // A completed switch leaves the old entry in the change history.
            // Its active configuration and pending changes were checked in the proof.
            if($proof&&$change['status']==='active'&&!$change['adopted']&&(int)$change['entry_id']!==$id
                &&in_array($change['change_state'],['applied','archived','rolled_back'],true)
                &&!$this->db->value("SELECT 1 FROM jobs WHERE domain_id=? AND status NOT IN ('completed','cancelled') LIMIT 1",[$change['id']])){continue;}
            foreach(['from_config','to_config'] as $field){
                $config=json_decode($change[$field],true,512,JSON_THROW_ON_ERROR);
                if((int)($config['entry']['id']??0)===$id&&!$this->retiredReference($change,$change[$field],(bool)$proof,$references)){return null;}
            }
        }
        return $proof;
    }

    private function retiredReference(array $domain,?string $json,bool $withdrawn,EntryReferences $references):bool
    {
        // The shared reference index already excluded retained resources and
        // unfinished work. History alone can release only an undeployed alias.
        if($domain['adopted']){
            return !$withdrawn&&$references->historicalAdoption((int)$domain['id']);
        }
        $config=json_decode($json??'{}',true,512,JSON_THROW_ON_ERROR);
        $mode=$config['dns_mode']??null;
        return $domain['deleted_at']!==null&&$domain['status']==='unmanaged'
            &&!$domain['cf_hostname_id']&&!$domain['hostname_created']
            &&empty($config['observed_dns'])&&empty($config['origin']['external_dns'])
            &&(in_array($mode,['dns_only','proxied'],true)
                ||($withdrawn&&$mode==='preferred'&&DomainService::canRebuild($this->db,$domain)))
            &&!$this->db->value("SELECT 1 FROM jobs WHERE domain_id=? AND status NOT IN ('completed','cancelled') LIMIT 1",[$domain['id']]);
    }

    public function releaseEntry(int $id,?array $expected=null,string $actor='worker'):void
    {
        $entry=$this->db->one('SELECT * FROM entries WHERE id=? FOR UPDATE',[$id]);
        $proof=$entry?$this->entryPlan($entry,true):null;
        if($expected!==null&&$proof!==$expected){
            throw new AppException('待清理的数据已变化，请重新预览',409,'cleanup_preview_changed');
        }
        // Manual deletion also reaches here for entries without a prefix.
        // A reserved prefix must keep its evidence until withdrawal finishes.
        if(!$entry||!$entry['deleted_at']||$entry['active']||($proof===null&&$entry['hostname']!==null)){return;}
        $domains=($this->references??new EntryReferences($this->db))->releasedFor($id);
        if($proof){
            $this->db->run("DELETE FROM entry_routes WHERE entry_id=? AND hostname=? AND state='applied'",[$id,$entry['hostname']]);
            (new Audit($this->db))->write($actor,'entry.released','释放已删除的优选入口 #'.$id.' '.$entry['hostname'].' DNS #'.implode(',',$proof['operations']));
        }
        if($proof!==null){
            $this->db->run('UPDATE entries SET hostname=NULL,zone_ref=NULL WHERE id=? AND deleted_at IS NOT NULL',[$id]);
        }
        HostnameRecheck::afterArchive($this->db,$domains);
    }

    /** Only fully withdrawn installations. Forget alone never relinquishes the origin. */
    public function origins(?int $domainId=null,bool $lock=false,array $paused=[]):array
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
            if(isset($paused[$d['dns_account_id']][$d['dns_zone_id']])){
                $blocked[$origin]=true;
                foreach($this->db->all('SELECT from_config,to_config FROM domain_changes WHERE domain_id=?',[$d['id']]) as $pair){
                    foreach($pair as $json){$blocked[(int)(json_decode($json,true)['origin']['id']??0)]=true;}
                }
                continue;
            }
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
            if($paused){
                $profile=$this->db->one('SELECT p.account_id,p.zone_id FROM origins o JOIN profiles p ON p.id=o.profile_id WHERE o.id=?',[$id]);
                if($profile&&isset($paused[$profile['account_id']][$profile['zone_id']])){continue;}
            }
            $o=$this->db->one("SELECT o.* FROM origins o JOIN profiles p ON p.id=o.profile_id JOIN accounts a ON a.id=p.account_id
                WHERE o.id=? AND o.active=1 AND o.deleted_at IS NULL AND o.external_dns_json IS NULL
                AND (o.source_ip IS NOT NULL OR o.source_hostname IS NOT NULL)
                AND a.active=1 AND a.deleted_at IS NULL
                AND NOT EXISTS(SELECT 1 FROM managed_sources s WHERE s.hostname=CAST(o.hostname AS BINARY) AND s.state<>'deleted')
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
