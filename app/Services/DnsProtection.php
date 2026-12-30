<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{Database,AppException};

/** Shared by the raw DNS preview, submission, retry and executor. */
final class DnsProtection
{
    public function __construct(private Database $db) {}

    public function check(array $zone,array $record):void
    {
        $name=strtolower(rtrim($record['name'],'.'));
        $account=(int)$zone['account_id'];
        $cf=$zone['cf_id'];
        if($record['type']==='TXT'&&$this->db->value("SELECT v.id FROM verification_records v JOIN domains d ON d.id=v.domain_id
                WHERE d.dns_account_id=? AND v.zone_id=? AND v.record_id=? AND v.status='present' AND d.deleted_at IS NULL",
                [$account,$cf,$record['id']??''])){
            throw new AppException('验证 TXT 正在使用，请先处理关联任务',409,'dns_in_use');
        }
        if(!in_array($record['type'],['A','AAAA','CNAME'],true)){return;}
        if($this->db->value('SELECT id FROM domains WHERE hostname=? AND dns_account_id=? AND dns_zone_id=? AND deleted_at IS NULL',[$name,$account,$cf])){
            throw new AppException('此名称已纳管，请使用列表中的纳管记录编辑或切换',409,'dns_in_use');
        }
        if($this->db->value("SELECT id FROM managed_sources WHERE account_id=? AND zone_id=? AND hostname=? AND state<>'deleted'",[$account,$cf,$name])
            ||$this->db->value("SELECT id FROM entries WHERE zone_ref=? AND hostname=? AND deleted_at IS NULL",[$zone['id'],$name])
            ||$this->db->value("SELECT id FROM profiles WHERE account_id=? AND zone_id=? AND deleted_at IS NULL AND (cname_target=? OR fallback_origin=?)",[$account,$cf,$name,$name])
            ||$this->db->value("SELECT o.id FROM origins o JOIN profiles p ON p.id=o.profile_id WHERE p.account_id=? AND p.zone_id=? AND o.deleted_at IS NULL AND p.deleted_at IS NULL AND o.hostname=?",[$account,$cf,$name])){
            throw new AppException('该解析用于优选入口或回源，请先解除关联',409,'dns_in_use');
        }
        // Frozen domain configurations may differ from today's editable presets.
        $pending="status IN ('queued','applying','restoring','rollback_failed')";
        foreach($this->db->run("SELECT applied_config AS config FROM domains WHERE deleted_at IS NULL AND applied_config IS NOT NULL
            UNION ALL SELECT from_config FROM domain_changes WHERE $pending
            UNION ALL SELECT to_config FROM domain_changes WHERE $pending") as $row){
            $c=json_decode($row['config'],true,512,JSON_THROW_ON_ERROR);
            $entry=$c['entry']??[];$profile=$c['profile']??[];$source=$c['origin']??[];
            $owner=$source['external_dns']??$profile;
            $dependencies=[
                [$entry['dns_account_id']??0,$entry['dns_zone_id']??'',$entry['hostname']??''],
                [$owner['account_id']??0,$owner['zone_id']??'',$source['hostname']??''],
                [$profile['account_id']??0,$profile['zone_id']??'',$profile['fallback_origin']??''],
                [$profile['account_id']??0,$profile['zone_id']??'',$profile['cname_target']??'']
            ];
            foreach($c['observed_dns']??[] as $hop){
                if(!is_array($hop)||($hop['zone_id']??null)!==$cf){continue;}
                if(filter_var($hop['account_id']??null,FILTER_VALIDATE_INT)!==$account){continue;}
                foreach(ObservedDns::dependencyNames($hop) as $observed){$dependencies[]=[$account,$cf,$observed];}
            }
            foreach($dependencies as [$id,$zoneId,$host]){
                if((int)$id===$account&&$zoneId===$cf&&$host===$name){
                    throw new AppException('该解析仍被业务域名或变更任务引用',409,'dns_in_use');
                }
            }
        }
    }

    public function mutation(array $zone,array $before,?array $after):void
    {
        $this->check($zone,$before);
        foreach($after??[] as $row){
            if(($row['name']??'')!==$before['name']||($row['type']??'')!==$before['type']){
                $this->check($zone,$row);
            }
        }
    }
}
