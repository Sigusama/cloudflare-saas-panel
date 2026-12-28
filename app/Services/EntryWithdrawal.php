<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{AppException,Database};

/** A deployed name can be retired only with a complete set of local DNS
 * deletion receipts. This check is shared by the worker and cleanup preview. */
final class EntryWithdrawal
{
    public function __construct(private Database $db) {}

    public function proof(array $entry,array $route,bool $lock):?array
    {
        $name=$entry['hostname'];
        $id=(int)$entry['id'];
        if($route['state']!=='applied'||(int)$route['entry_id']!==$id||$route['hostname']!==$name
            ||!$entry['zone_ref']||!in_array($entry['kind'],['cname','ip'],true)){return null;}
        $suffix=$lock?' FOR UPDATE':'';
        $zone=$this->db->one("SELECT z.id,z.account_id,z.cf_id,s.records_json,s.synced_at
            FROM zones z JOIN accounts a ON a.id=z.account_id JOIN zone_dns_snapshots s ON s.zone_ref=z.id
            WHERE z.id=? AND z.account_id=? AND z.cf_id=? AND z.status='active'
            AND a.active=1 AND a.deleted_at IS NULL".$suffix,[$entry['zone_ref'],$route['account_id'],$route['zone_id']]);
        if(!$zone||(new ZoneDns($this->db))->paused((int)$zone['id'])||$this->db->value('SELECT value FROM settings WHERE name=?',['dns_stale_'.$zone['id']])){return null;}
        // An alias used as another entry's target or a custom origin still has a dependency.
        if($this->db->value("SELECT 1 FROM entries WHERE kind='cname' AND deleted_at IS NULL
                AND JSON_UNQUOTE(JSON_EXTRACT(targets,'$[0]'))=? LIMIT 1",[$name])
            ||$this->db->value('SELECT 1 FROM origins WHERE source_hostname=? AND deleted_at IS NULL LIMIT 1',[$name])){return null;}
        $snapshot=json_decode($zone['records_json'],true);
        if(!is_array($snapshot)||!array_is_list($snapshot)){return null;}
        foreach($snapshot as $record){
            if(!isset($record['name'],$record['type'])){return null;}
            if($record['name']===$name&&in_array($record['type'],['A','AAAA','CNAME','NS'],true)){return null;}
            if($record['type']==='CNAME'&&strtolower(rtrim($record['content']??'','.'))===$name){return null;}
        }
        if($this->db->value("SELECT 1 FROM dns_operations WHERE zone_ref=? AND hostname=? AND status<>'completed' LIMIT 1",
            [$zone['id'],$name])){return null;}

        $saved=json_decode($route['records_json']??'null',true);
        $desired=json_decode($route['desired_json'],true);
        $entry['targets']=json_decode($entry['targets'],true);
        if(!$saved||!is_array($saved)||!array_is_list($saved)||!is_array($desired)
            ||!is_array($entry['targets'])||!array_is_list($entry['targets'])||count($desired)!==count($saved)
            ||$desired!==EntryAlias::desired($entry)){return null;}
        $receipts=[];
        foreach($saved as $r){
            // A matching external route can be reused on deployment. Its records
            // lack our entry-specific ownership marker and cannot be released here.
            if(empty($r['id'])||isset($receipts[$r['id']])||($r['name']??null)!==$name
                ||($r['comment']??null)!=='cf-saas-panel:entry:'.$id||!isset($r['content'],$r['type'])){return null;}
            foreach($desired as $key=>$want){
                if(DnsChanges::same($r,$want)){unset($desired[$key]);break;}
            }
            $op=$this->db->one("SELECT * FROM dns_operations WHERE zone_ref=? AND record_id=? AND hostname=?
                AND action='delete' AND status='completed' AND write_planned=1 AND domain_id IS NULL
                AND after_json IS NULL ORDER BY id DESC LIMIT 1".$suffix,[$zone['id'],$r['id'],$name]);
            if(!$op||$op['created_at']<$entry['deleted_at']||$op['created_at']<$route['created_at']
                ||$zone['synced_at']<$op['created_at']){return null;}
            $before=json_decode($op['before_json'],true);
            if(!is_array($before)||count($before)!==1||!is_array($before[0]??null)
                ||ObservedDns::fingerprint($before)!==ObservedDns::fingerprint([$r])){return null;}
            $receipts[$r['id']]=$op;
        }
        if($desired){return null;}
        // Also cover dependencies in frozen configurations and in-flight changes.
        try{(new DnsProtection($this->db))->check($zone,$saved[0]);}
        catch(AppException){return null;}
        return ['operations'=>array_column($receipts,'id'),'signature'=>hash('sha256',serialize([$route,$zone,$receipts]))];
    }
}
