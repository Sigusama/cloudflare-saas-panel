<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{Database,Validator,AppException};

final class AdoptedDomain
{
    public function __construct(private Database $db,private Cloud $cloud,private Diagnostics $diagnostics) {}
    public function inspect(array $domain,array $job,array $config):void
    {
        foreach($config['observed_dns']??[] as $hop){
            if(!ObservedDns::completeHop($hop)){
                throw new AppException('已有 DNS 快照不完整，请重新读取后核对',409,'inventory_stale');
            }
        }
        $profile=$config['profile'];$remote=$this->cloud->client((int)$profile['account_id'])->request('GET','/zones/'.$profile['zone_id'].'/custom_hostnames/'.$domain['cf_hostname_id'])['result'];
        $normalized=SaasInventory::hostname($remote);$previous=json_decode($domain['remote_json']??'[]',true);
        if($normalized['status']==='moved'){MovedRecovery::detect($this->db,$domain,$job,$remote);}
        if(in_array($normalized['status'],SaasInventory::BLOCKED_HOST_STATUSES,true)){throw new AppException('云端主机名已删除、迁移或被阻止，先在 CF 核对状态',409);}
        if($normalized['hostname']!==$domain['hostname']||$normalized['id']!==$domain['cf_hostname_id']||$normalized['custom_origin_server']!==($config['origin']['mode']==='custom'?$config['origin']['hostname']:'')||$normalized['custom_origin_sni']!==($previous['custom_origin_sni']??'')){throw new AppException('已有 SaaS 主机名或回源被外部修改，请重新核对',409);}
        $this->db->run('UPDATE domains SET remote_json=?,hostname_status=?,ssl_status=? WHERE id=?',[Validator::json($normalized),$normalized['status'],$normalized['ssl']['status'],$domain['id']]);
        $fallback=$this->cloud->client((int)$profile['account_id'])->request('GET','/zones/'.$profile['zone_id'].'/custom_hostnames/fallback_origin')['result'];
        if(($fallback['origin']??'')!==$profile['fallback_origin']||($fallback['status']??'')!=='active'){throw new AppException('已有 SaaS 默认回源尚未就绪或已变化',409);}
        foreach($config['observed_dns']??[] as $baseline){ObservedDns::assertSame($baseline['records'],$this->cloud->dns((int)$baseline['account_id'])->records($baseline['zone_id'],$baseline['hostname']),$baseline['hostname']);}
        ObservedDns::verifySource($config['origin'],$this->cloud);
        $dns=$this->cloud->dns((int)$domain['dns_account_id']);
        DnsMode::verify($domain,$config,$dns);
        $retry=$job['kind']==='revalidate';
        if($retry){
            if(empty($domain['adopted'])||empty($config['observed_dns'])||!DnsMode::preferred($config)){
                throw new AppException('缺少原优选解析快照，已停止证书重试',409);
            }
            $changes=new DnsChanges($this->db,new Audit($this->db));
            // Resolve lost responses without replaying a stale validation token.
            $changes->recoverValidation($domain,$job,$dns);
        }
        if($normalized['status']!=='active'||$normalized['ssl']['status']!=='active'){
            if(!$retry){throw new AppException('已纳管，CF 主机名或证书仍在等待验证；保留原有解析，请在验证就绪后重试检查',422);}
            $this->revalidate($domain,$job,$profile,$remote,$normalized['ssl']['retry_reason']??null);
            return;
        }
        $result=$this->diagnostics->checkForJob($this->db,$domain,$job,$config);$this->db->run('UPDATE domains SET diagnostic_json=? WHERE id=?',[Validator::json($result),$domain['id']]);
        if(empty($result['success'])){throw new AppException($result['error']??'已有域名的 HTTPS 检查未通过',503);}
        if($retry){
            $domain['hostname_status']=$normalized['status'];$domain['ssl_status']=$normalized['ssl']['status'];
            $changes->cleanup($domain,$job,$dns);
            $this->db->run("UPDATE domains SET cleanup_status='completed' WHERE id=?",[$domain['id']]);
            (new Audit($this->db))->write('worker','inventory.validation_complete','已有 SaaS 验证通过，已完成本轮临时 TXT 清理',(int)$domain['id'],(int)$job['id']);
        }
        $this->db->run("UPDATE domains SET status='active',last_error=NULL,next_check_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 MINUTE) WHERE id=?",[$domain['id']]);
        $this->db->run("UPDATE jobs SET status='completed',last_error=NULL WHERE id=?",[$job['id']]);
        (new Audit($this->db))->write('worker','inventory.inspected','已有 SaaS / DNS / 回源与实际 HTTPS 检查通过，云端资源归属保持为外部',(int)$domain['id'],(int)$job['id']);
    }

    private function revalidate(array $domain,array $job,array $profile,array $remote,?string $reason):void
    {
        $provision=new SaasProvision($this->db,$this->cloud);
        $checks=(int)$job['checks'];
        $delay=JobPolicy::pollDelay($job,min(300,15+15*$checks));
        if($job['stage']==='refresh_ssl'&&$reason){
            try{
                $provision->refreshValidation($profile,$remote);
            }catch(AppException $error){
                if($error->status>=500&&$error->errorCode!=='cloudflare_rate_limit'){
                    // An indeterminate response might already have restarted the order.
                    $this->db->run("UPDATE jobs SET stage='verify_ssl',checks=0 WHERE id=?",[$job['id']]);
                }
                throw $error;
            }
            // Poll a new GET on the next tick. Neither the old order nor the PATCH response is a token source.
            $this->db->run("UPDATE jobs SET stage='verify_ssl',status='waiting',checks=0,attempts=0,last_error=NULL,run_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 5 SECOND) WHERE id=?",[$job['id']]);
            (new Audit($this->db))->write('worker','inventory.validation_refresh','已请求 Cloudflare 重新验证原 SaaS 证书：'.$reason,(int)$domain['id'],(int)$job['id']);
        }else{
            $stale=$reason!==null&&($remote['ssl']['status']??'')!=='pending_validation';
            if($stale&&$checks>=JobPolicy::MAX_RETRIES){
                throw new AppException('Cloudflare 证书重试仍未就绪，请核对验证状态后重试',422);
            }
            if(!$stale){$provision->verification($domain,$job,$remote);}
            $this->db->run("UPDATE jobs SET stage='verify_ssl',status='waiting',checks=checks+1,attempts=0,last_error=NULL,run_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND) WHERE id=?",[$delay,$job['id']]);
        }
        $this->db->run("UPDATE domains SET status='waiting',last_error=NULL,cleanup_status='cleanup_pending' WHERE id=?",[$domain['id']]);
    }
}
