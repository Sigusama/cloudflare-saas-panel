<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{Database,Validator,AppException};

/** Shared activation for new hostnames and mode changes. */
final class SaasProvision
{
    public function __construct(private Database $db,private Cloud $cloud) {}

    /** Only current certificate failures qualify. Old pack notices can outlive a successful replacement. */
    public static function retryReason(array $remote):?string
    {
        $ssl=$remote['ssl']??[];
        $status=strtolower(trim((string)($ssl['status']??'')));
        if($status==='active'){return null;}
        if($status==='expired'){return 'expired';}
        $txt=empty($ssl['method'])||$ssl['method']==='txt';
        if($status==='validation_timed_out'){return $txt?'validation_timed_out':null;}
        $messages=[$status,$ssl['status_message']??'',$ssl['message']??''];
        foreach([$ssl['validation_errors']??[],$remote['verification_errors']??[]] as $errors){
            foreach((array)$errors as $error){$messages[]=is_array($error)?($error['message']??''):$error;}
        }
        foreach($messages as $message){
            if(!is_string($message)){continue;}
            if(str_contains(strtolower($message),'this certificate pack has reached expiration and has been removed from the cloudflare network')){
                return 'expired';
            }
            if($txt&&preg_match('/验证已超时\s*[(（]\s*TXT\s*[)）]/iu',$message)){return 'validation_timed_out';}
        }
        return null;
    }

    /** Recheck the existing DV order, keeping the original validation method and TLS settings. */
    public function refreshValidation(array $profile,array $remote):void
    {
        $ssl=$remote['ssl']??[];
        if(($ssl['type']??null)!=='dv'||!in_array($ssl['method']??null,['txt','http','email'],true)){
            throw new AppException('无法确认原证书的验证方式或类型，已停止重试，请在 Cloudflare 核对',409);
        }
        $body=['method'=>$ssl['method'],'type'=>$ssl['type']];
        if(isset($ssl['settings'])){
            if(!is_array($ssl['settings'])){throw new AppException('云端 SSL 设置格式异常，已停止重试',409);}
            // json_decode(..., true) represents an empty settings object as an empty array.
            $body['settings']=(object)$ssl['settings'];
        }
        $this->cloud->client((int)$profile['account_id'])->request('PATCH','/zones/'.$profile['zone_id'].'/custom_hostnames/'.$remote['id'],['ssl'=>$body]);
    }
    public static function bootstrap(array $domain,array $profile):array
    {
        // A dedicated CNAME target is optional. Both callers verify the active fallback first.
        $target=Validator::hostname($profile['cname_target']?:$profile['fallback_origin']);
        if($target===$domain['hostname']){throw new AppException('业务域名不能指向自身作为接入目标');}
        return ['name'=>$domain['hostname'],'type'=>'CNAME','content'=>$target,'proxied'=>false,'ttl'=>60];
    }
    public function hostname(array $domain,array $job,array $config,array $approved):array
    {
        $profile=$config['profile'];$origin=$config['origin'];$client=$this->cloud->client((int)$profile['account_id']);
        if (!$domain['cf_hostname_id']) {
            $matches=$client->pages('/zones/'.$profile['zone_id'].'/custom_hostnames',['hostname'=>$domain['hostname']]);
            $matches=array_values(array_filter($matches,static fn($r):bool=>strtolower($r['hostname'])===$domain['hostname']));
            if(count($matches)>1){throw new AppException('SaaS 主机名或资源编号不匹配，已停止',409,'dns_external_change');}
            $remote=$matches[0]??null;$created=false;
            if(($remote['status']??null)==='moved'){
                // Do not bind a same-name external host or switch the business CNAME to claim it.
                MovedRecovery::detect($this->db,['cf_hostname_id'=>$remote['id']??null,'hostname_created'=>0]+$domain,$job,$remote);
            }
            if (!$remote) {
                $context=json_decode($job['context_json']??'{}',true);$context['creation_pending']=true;
                $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($context),$job['id']]);
                $body=['hostname'=>$domain['hostname'],'ssl'=>['method'=>'txt','type'=>'dv','settings'=>['min_tls_version'=>'1.2']]];
                if ($origin['mode']==='custom') { $body['custom_origin_server']=$origin['hostname']; }
                $dns=$this->cloud->dns((int)$domain['dns_account_id']);
                $changes=new DnsChanges($this->db,new Audit($this->db));
                $bootstrap=self::bootstrap($domain,$profile);
                try {
                    $released=$changes->releaseCname($domain,$job,$dns,$approved,$bootstrap);
                    $remote=$client->request('POST','/zones/'.$profile['zone_id'].'/custom_hostnames',$body)['result'];
                    if(empty($remote['id'])){throw new AppException('未收到 SaaS 主机名编号，请重试',503);}
                    $created=true;
                    // Persist ownership before the DNS write so a failed response cannot orphan the hostname.
                    $this->db->run('UPDATE domains SET cf_hostname_id=?,hostname_created=1 WHERE id=?',[$remote['id'],$domain['id']]);
                    if($released){
                        // Do not leave the business name empty while waiting for another worker tick.
                        $copy=$domain;$copy['replace_existing']=0;
                        $changes->route($copy,$job,$dns,[$bootstrap],$approved);
                    }
                } catch (\Throwable $failure) {
                    // Restore the exact original record even on a transient POST failure.
                    $changes->rollback($domain,$job,$dns,(int)$job['id']);
                    throw $failure;
                }
            } elseif (($remote['custom_origin_server']??'')!==($origin['mode']==='custom'?$origin['hostname']:'')) { throw new AppException('已有 Custom Hostname 的回源不同，停止接管',409); }
            if(!$created){$this->db->run('UPDATE domains SET cf_hostname_id=?,hostname_created=0 WHERE id=?',[$remote['id'],$domain['id']]);}
            $domain['cf_hostname_id']=$remote['id'];$domain['hostname_created']=$created?1:0;
            (new Audit($this->db))->write('worker','mode.hostname_ready',$created?'为优选模式创建 SaaS 主机名':'复用匹配的 SaaS 主机名',(int)$domain['id'],(int)$job['id']);
        }
        return $domain;
    }
    public function verification(array $domain,array $job,array $remote):void
    {
        $records=[];
        if (($remote['status']??'')!=='active'&&!empty($remote['ownership_verification']['name'])) {
            $r=$remote['ownership_verification'];$records[]=['name'=>$r['name'],'value'=>$r['value'],'purpose'=>'ownership'];
        }
        if (($remote['ssl']['status']??'')!=='active') {
            foreach ($remote['ssl']['validation_records']??[] as $r) { if (!empty($r['txt_name'])&&!empty($r['txt_value'])) { $records[]=['name'=>$r['txt_name'],'value'=>$r['txt_value'],'purpose'=>'certificate']; } }
        }
        $dns=$this->cloud->dns((int)$domain['dns_account_id']);$changes=new DnsChanges($this->db,new Audit($this->db));
        $zones=$this->db->all('SELECT * FROM zones WHERE account_id=? ORDER BY CHAR_LENGTH(name) DESC',[$domain['dns_account_id']]);
        foreach ($records as $r) {
            $zone=null;
            if(in_array($job['kind'],['renew','revalidate'],true)&&!str_ends_with(strtolower(rtrim($r['name'],'.')),'.'.$domain['hostname'])){
                throw new AppException('验证 TXT 不属于当前业务域名，已停止写入',409);
            }
            foreach ($zones as $candidate) { if (Validator::zoneMatches(strtolower(rtrim($r['name'],'.')),$candidate['name'])) { $zone=$candidate;break; } }
            if (!$zone) { throw new AppException('没有权限管理验证名称：'.$r['name']); }
            $changes->ensureTxt($domain,$job,$dns,$zone['cf_id'],strtolower(rtrim($r['name'],'.')),$r['value'],$r['purpose']);
        }
    }
}
