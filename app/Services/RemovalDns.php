<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{Database,AppException,Validator};

/** Bind a withdrawal to the last observed record IDs and complete DNS payloads.
 * Never adopt a new baseline on a retry or from the worker's pre-delete GET.
 */
final class RemovalDns
{
    public function __construct(private Database $db) {}

    public static function fingerprints(array $records,string $hostname):array
    {
        $map=[];
        foreach($records as $r){
            if(($r['name']??null)===$hostname&&in_array($r['type'],['A','AAAA','CNAME'],true)&&!empty($r['id'])){
                $map[$r['id']]=ObservedDns::fingerprint([$r]);
            }
        }
        ksort($map);
        return $map;
    }

    public function baseline(array $domain):array
    {
        $name=$domain['hostname'];
        $last=$this->db->one("SELECT id,context_json FROM jobs WHERE domain_id=? AND status='completed'
            AND kind IN ('onboard','change','change_rollback') ORDER BY id DESC LIMIT 1",[$domain['id']]);
        $context=$last?JobPolicy::context($last):[];
        $verified=$context['verified_routing']??null;
        if(is_array($verified)){
            // Before beta.55 a later refresh could silently replace the job's
            // evidence. A conflicting refresh cannot supersede write receipts.
            if(empty($context['routing_verified_at_commit'])){
                $created=[];
                foreach($this->db->run("SELECT action,record_id,after_json FROM dns_changes
                    WHERE domain_id=? AND job_id=? AND account_id=? AND zone_id=?
                    AND purpose='routing' AND state='applied' ORDER BY id",
                    [$domain['id'],$last['id'],$domain['dns_account_id'],$domain['dns_zone_id']]) as $row){
                    if($row['action']==='delete'){unset($created[$row['record_id']]);continue;}
                    $created+=self::fingerprints([json_decode($row['after_json'],true,512,JSON_THROW_ON_ERROR)],$name);
                }
                if(array_diff_assoc($created,$verified)){
                    throw new AppException('业务 DNS 缺失或已被外部修改，已保留现状，请同步 DNS 后核对',409,'dns_external_change');
                }
            }
            return $this->withRenewalReceipts($domain,(int)$last['id'],$verified);
        }
        $config=json_decode($domain['applied_config']??'{}',true,512,JSON_THROW_ON_ERROR);
        if(isset($config['observed_address_records'])){
            return self::fingerprints($config['observed_address_records'],$name);
        }
        $incomplete=false;
        foreach($config['observed_dns']??[] as $hop){
            if(!ObservedDns::completeHop($hop)){$incomplete=true;continue;}
            if($hop['hostname']===$name&&(int)$hop['account_id']===(int)$domain['dns_account_id']&&$hop['zone_id']===$domain['dns_zone_id']){
                return self::fingerprints($hop['records'],$name);
            }
        }
        // A newer zone cache might contain an unrelated replacement at the same name.
        if($incomplete){throw new AppException('已有 DNS 快照不完整，请重新读取后核对',409,'dns_version_conflict');}
        // Pre-upgrade rows have no verified_routing. Prefer panel write receipts
        // over a later scan which might already contain a replacement record.
        $known=[];
        foreach($this->db->run("SELECT action,record_id,after_json FROM dns_changes WHERE domain_id=?
            AND account_id=? AND zone_id=? AND purpose='routing' AND state='applied' ORDER BY id",
            [$domain['id'],$domain['dns_account_id'],$domain['dns_zone_id']]) as $change){
            if($change['action']==='delete'){unset($known[$change['record_id']]);continue;}
            $known+=self::fingerprints([json_decode($change['after_json'],true)],$name);
        }
        // A cache populated by a later sync cannot prove ownership.
        ksort($known);
        return $known;
    }

    /** Older workers could recreate business records during renewal. Replay only
     * completed, attributable writes after the last committed configuration.
     * A subsequent sync or a new provider ID alone never grants ownership. */
    private function withRenewalReceipts(array $domain,int $since,array $known):array
    {
        $config=json_decode($domain['applied_config']??'{}',true);
        if(!$config||!DnsMode::preferred($config)||!empty($domain['adopted'])){return $known;}
        $desired=DnsMode::desired($domain,$config);
        $new=$known;$sources=[];
        $writes=$this->db->run("SELECT c.* FROM dns_changes c JOIN jobs j ON j.id=c.job_id AND j.domain_id=c.domain_id
            WHERE c.domain_id=? AND c.account_id=? AND c.zone_id=? AND c.job_id>? AND j.kind='renew' AND j.status='completed'
            AND c.purpose='routing' AND c.state='applied' ORDER BY c.id",
            [$domain['id'],$domain['dns_account_id'],$domain['dns_zone_id'],$since]);
        foreach($writes as $change){
            $id=$change['record_id'];
            if($change['action']==='delete'){unset($new[$id]);continue;}
            $after=json_decode($change['after_json']??'null',true);
            if($change['action']!=='create'||!$id||!isset($after['content'],$after['type'])||($after['id']??null)!==$id||($after['name']??null)!==$domain['hostname']
                ||($after['comment']??'')!=='cf-saas-panel:domain:'.$domain['id'].':change:'.$change['id']
                ||!array_filter($desired,fn($want)=>DnsChanges::same($after,$want))){return $known;}
            // A deletion outside the panel leaves no delete row. For each
            // recreated address retire only the prior ID for that same target.
            foreach($new as $prior=>$fingerprint){
                if(!array_key_exists($prior,$sources)){
                    $saved=$this->db->value("SELECT after_json FROM dns_changes WHERE domain_id=? AND record_id=? AND purpose='routing'
                        AND action='create' AND state='applied' AND job_id<=? ORDER BY id DESC LIMIT 1",[$domain['id'],$prior,$since]);
                    $sources[$prior]=json_decode($saved?:'null',true);
                }
                $record=$sources[$prior];
                if($record&&ObservedDns::fingerprint([$record])===$fingerprint&&DnsChanges::same($record,$after)){unset($new[$prior]);}
            }
            $sources[$id]=$after;
            $new[$id]=ObservedDns::fingerprint([$after]);
        }
        ksort($new);
        return count($new)===count($desired)?$new:$known;
    }

    public static function assertCurrent(array $expected,array $records,string $hostname):void
    {
        $actual=self::fingerprints($records,$hostname);
        ksort($expected);
        if($actual!==$expected||array_filter($records,static fn($r)=>in_array($r['type'],['A','AAAA','CNAME'],true)
            &&(empty($r['id'])||!empty($r['locked'])||!empty($r['meta']['managed_by_apps'])||!empty($r['meta']['managed_by_argo_tunnel'])))){
            throw new AppException('业务 DNS 缺失或已被外部修改，已保留现状，请同步 DNS 后核对',409,'dns_external_change');
        }
    }

    /** Persist the verified read in the same transaction as job completion. */
    public function remember(int $jobId,array $records,string $hostname):void
    {
        $row=$this->db->one('SELECT context_json FROM jobs WHERE id=? FOR UPDATE',[$jobId]);
        $context=JobPolicy::context($row);
        $context['verified_routing']=self::fingerprints($records,$hostname);
        $context['routing_verified_at_commit']=true;
        $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($context),$jobId]);
    }

    public static function signature(array $baseline):string
    {
        ksort($baseline);
        return hash('sha256',Validator::json($baseline));
    }

    public function verify(array $domain,array $job,array $records):void
    {
        $baseline=JobPolicy::context($job)['remove_dns']??null;
        if(!is_array($baseline)){throw new AppException('缺少删除前的 DNS 快照，请取消任务并重新预览',409,'dns_version_conflict');}
        $seen=array_fill_keys(array_column($records,'id'),true);
        $missing=array_diff_key($baseline,$seen);
        if($missing){
            foreach($this->db->run("SELECT record_id FROM dns_changes WHERE domain_id=? AND job_id=? AND purpose='routing' AND action='delete' AND state='applied'",[$domain['id'],$job['id']]) as $receipt){
                unset($missing[$receipt['record_id']]);
            }
            if($missing){throw new AppException('删除发现 DNS 记录 ID 或内容已变化，已停止：'.$domain['hostname'],409,'dns_external_change');}
        }
        foreach($records as $row){
            if(!isset($baseline[$row['id']])||!hash_equals($baseline[$row['id']],ObservedDns::fingerprint([$row]))
                ||!empty($row['locked'])||!empty($row['meta']['managed_by_apps'])||!empty($row['meta']['managed_by_argo_tunnel'])){
                throw new AppException('删除发现 DNS 记录 ID 或内容已变化，已停止：'.$domain['hostname'],409,'dns_external_change');
            }
        }
    }
}
