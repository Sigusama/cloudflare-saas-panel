<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Jobs;

use Panel\Core\{Database, Validator, AppException};
use Panel\Services\{MovedRecovery,SaasGuard};
use Panel\Services\{Cloud, Audit, DnsGuard, DnsChanges, DomainService, Diagnostics,DomainConfig,DomainChange,ManagedOrigin,DnsMode,SaasProvision,OriginCheck,ObservedDns,JobPolicy,RemovalDns};

final class Worker
{
    private Audit $audit;
    private DnsChanges $changes;
    public function __construct(private Database $db,private Cloud $cloud,private Diagnostics $diagnostics=new Diagnostics())
    {
        $this->audit=new Audit($db);
        $this->changes=new DnsChanges($db,$this->audit);
    }
    public function once(): bool
    {
        $this->db->requireCurrentSchema();
        if($this->db->value("SELECT value FROM settings WHERE name='preview_mode'")==='1'){$this->heartbeat();return false;}
        if (!$this->db->acquireLock('cf_panel_worker')) { return false; }
        try {
            $this->heartbeat();
            if ($this->db->value("SELECT value FROM settings WHERE name='preview_mode'")==='1') { return false; }
            $this->db->run('DELETE FROM api_rate_limits WHERE expires_at<UTC_TIMESTAMP()');
            if((new DnsGuard($this->db))->recoverWorker()){return true;}
            if((new \Panel\Services\DnsOperations($this->db,$this->cloud))->once()){return true;}
            if((new MovedRecovery($this->db,$this->cloud))->pollOne()){return true;}
            $this->scheduleRenewal();
            $job=$this->db->one("SELECT * FROM jobs WHERE status IN ('queued','waiting') AND run_at<=UTC_TIMESTAMP() ORDER BY run_at,id LIMIT 1");
            if (!$job) { return false; }
            $domain=$this->db->one('SELECT * FROM domains WHERE id=?',[$job['domain_id']]);
            try {
                $job=JobPolicy::beginStep($this->db,$job,$domain);
                $this->step($domain,$job);
                try{
                    if(in_array($job['kind'],['remove','rollback'],true)){
                        $this->db->transaction(fn()=>(new \Panel\Services\UnusedResources($this->db))->afterWithdrawal((int)$domain['id']));
                    }
                    $remaining=(new \Panel\Services\ZoneDns($this->db))->afterJob($domain,$job,$this->cloud);
                    if($job['kind']==='remove'&&$job['stage']==='remove'){
                        $selected=JobPolicy::context($job)['entry_cleanup']??[];
                        if($selected||!empty(JobPolicy::context($job)['entry_versions'])){
                            $zone=['account_id'=>$domain['dns_account_id'],'cf_id'=>$domain['dns_zone_id']];
                            \Panel\Services\EntryHealth::finish($this->db,$this->cloud,$zone,$domain['hostname'],$selected,'任务 #'.$job['id'],$remaining,'job'.$job['id']);
                        }
                    }
                }catch(\Throwable $error){
                    error_log('Post-job DNS refresh failed for job #'.$job['id'].' '.get_class($error));
                }
            } catch (\Throwable $exception) {
                if ($this->db->lockConflict($exception)) { throw $exception; }
                $recoverable=$exception instanceof AppException && $exception->status>=500;
                $attempts=(int)$job['attempts']+1;
                $inWindow=in_array($job['stage'],JobPolicy::VERIFY,true);
                $delay=JobPolicy::backoff($attempts,$exception instanceof AppException?$exception->retryAfter:null);
                $status=$recoverable&&$attempts<=JobPolicy::MAX_RETRIES&&(!$inWindow||$delay<=JobPolicy::remaining($job))?'waiting':($recoverable?'failed':'needs_attention');
                $message=$exception instanceof AppException?Audit::redact($exception->getMessage()):'执行异常，请查看服务器日志并重试';
                if (!$exception instanceof AppException) { error_log('Panel worker job '.$job['id'].' '.get_class($exception).' '.Audit::redact($exception->getMessage())); }
                $code=$exception instanceof AppException?$exception->errorCode:'internal_error';
                $localFailure=$exception instanceof \PDOException;
                $this->db->writeWithRetry(function()use($job,$domain,$status,$attempts,$message,$code,$delay,$localFailure):void{
                    $context=JobPolicy::context($this->db->one('SELECT context_json FROM jobs WHERE id=?',[$job['id']]));
                    // A handled provider failure ends the attempt. Preserve the marker
                    // if the local receipt or recovery transaction itself failed.
                    if(!$localFailure){unset($context['origin_readback']['in_flight']);}
                    $phase=$context['moved_recovery']['phase']??null;
                    if($phase!==null&&$status!=='waiting'&&in_array($code,['moved_conflict','dns_external_change','version_conflict','inventory_stale'],true)){
                        $this->audit->write('worker','saas.recovery_blocked','恢复期间核验发现变化，已停止写入，阶段 '.$phase,(int)$domain['id'],(int)$job['id']);
                    }
                    if(in_array($phase,['approved','resuming','stabilizing'],true)&&$status!=='waiting'){
                        MovedRecovery::stopReadback($context,$code);
                        if($code!=='saas_moved'&&!str_starts_with($code,'moved_')){$code='moved_conflict';}
                    }
                    if($code==='change_https_retry'&&$status==='waiting'){$context['https_recheck']=true;}
                    $context['retry_series']=JobPolicy::series($attempts);
                    $context['last_failure']=['stage'=>$job['stage'],'attempt'=>$attempts,'code'=>$code,'message'=>$message,'at'=>gmdate('c')];
                    if(preg_match('/Cloudflare[：:]\s*([0-9]{3,10})\b/u',$message,$match)){$context['last_failure']['provider_code']=$match[1];}
                    if($job['stage']==='change_restore'){$context['restore_failure']=$context['last_failure'];}
                    $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($context),$job['id']]);
                    $job['context_json']=Validator::json($context);
                    $this->audit->write('worker','job.error',$job['stage'].' #'.$attempts.' ['.$code.'] '.$message,(int)$domain['id'],(int)$job['id']);
                    if ($status!=='waiting'&&(new DomainChange($this->db,$this->cloud,$this->diagnostics))->onFailure($domain,$job,$message)) { return; }
                    $this->db->run('UPDATE jobs SET status=?,attempts=?,last_error=?,run_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND) WHERE id=?',[$status,$attempts,$message,$delay,$job['id']]);
                    $domainStatus=in_array($job['kind'],['diagnose','change','renew'],true)&&$job['stage']!=='change_restore'?($job['kind']==='change'?'active':$domain['status']):($job['stage']==='cleanup'?'active':(in_array($job['kind'],['rollback','change_rollback'],true)||$job['stage']==='change_restore'?'rollback_failed':$status));
                    if ($job['stage']==='change_restore') {
                        // The job and domain show the current error. The change keeps the trigger.
                        $this->db->run('UPDATE domain_changes SET status=? WHERE id=?',
                            [$status==='waiting'?'restoring':'rollback_failed',$context['change_id']??0]);
                    }
                    $this->db->run('UPDATE domains SET status=?,last_error=?,cleanup_status=IF(?=\'cleanup\',\'cleanup_pending\',cleanup_status) WHERE id=?',[$domainStatus,$message,$job['stage'],$domain['id']]);
                });
            }
            return true;
        } finally { $this->db->releaseLock('cf_panel_worker'); }
    }
    private function heartbeat():void
    {
        $this->db->run("INSERT INTO settings(name,value) VALUES('worker_heartbeat',?) ON DUPLICATE KEY UPDATE value=VALUES(value)",[gmdate('c')]);
    }
    private function scheduleRenewal(): void
    {
        $domain=$this->db->one("SELECT d.id,d.adopted FROM domains d WHERE d.deleted_at IS NULL AND d.status='active' AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(d.applied_config,'$.dns_mode')),'preferred')='preferred' AND d.next_check_at<=UTC_TIMESTAMP() AND NOT EXISTS(SELECT 1 FROM jobs j WHERE j.domain_id=d.id AND j.status NOT IN ('completed','cancelled')) ORDER BY d.next_check_at LIMIT 1");
        if (!$domain) { return; }
        $this->db->transaction(function()use($domain){
            // A manual action may have taken ownership since the scheduler's initial read.
            $claimed=$this->db->run("UPDATE domains SET next_check_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 MINUTE),last_error=NULL
                WHERE id=? AND deleted_at IS NULL AND status='active' AND next_check_at<=UTC_TIMESTAMP()
                AND NOT EXISTS(SELECT 1 FROM jobs WHERE domain_id=? AND status NOT IN ('completed','cancelled'))",
                [$domain['id'],$domain['id']]);
            if(!$claimed->rowCount()){return;}
            (new DomainService($this->db))->queue((int)$domain['id'],$domain['adopted']?'inspect':'renew',$domain['adopted']?'inspect':'waiting');
        });
    }
    private function advance(array $domain,array $job,string $stage,string $message): void
    {
        $this->db->transaction(function()use($domain,$job,$stage,$message){
            $this->db->run("UPDATE jobs SET stage=?,status='queued',attempts=0,last_error=NULL,run_at=UTC_TIMESTAMP() WHERE id=?",[$stage,$job['id']]);
            $this->audit->write('worker','job.'.$stage,$message,(int)$domain['id'],(int)$job['id']);
        });
    }
    private function remote(array $domain,array $profile,?array $job=null): array
    {
        $remote=$this->cloud->client((int)$profile['account_id'])->request('GET','/zones/'.$profile['zone_id'].'/custom_hostnames/'.$domain['cf_hostname_id'])['result'];
        if($job){MovedRecovery::detect($this->db,$domain,$job,$remote);}
        $config=(new DomainConfig($this->db))->applied($domain);
        SaasGuard::verify($domain,$remote,SaasGuard::expected($this->db,$domain,$config));
        $this->db->run('UPDATE domains SET hostname_status=?,ssl_status=?,remote_json=? WHERE id=?',[$remote['status']??'pending',$remote['ssl']['status']??'pending',Validator::json($remote),$domain['id']]);
        return $remote;
    }
    private function direct(array $domain,array $job,array $config):void
    {
        $dns=$this->cloud->dns((int)$domain['dns_account_id']);
        $this->changes->reconcile($domain,$job,$dns);
        $context=JobPolicy::context($job);
        $baseline=$context['onboard_dns']??null;
        if($job['kind']==='onboard'){
            if($job['stage']==='precheck'){
                $records=$dns->records($domain['dns_zone_id'],$domain['hostname']);
                if($baseline!==null){$this->changes->assertRoutingBaseline($job,$baseline,$records);}
                $context['onboard_dns']=ObservedDns::records($records);
                $this->db->transaction(function()use($domain,$job,$config,$context){
                    $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($context),$job['id']]);
                    $this->advance($domain,$job,'routing','DNS 模式预检完成：'.DnsMode::of($config));
                });
                return;
            }
            if(!is_array($baseline)){
                throw new AppException('缺少删除前的 DNS 快照，请取消任务并重新预览',409,'dns_version_conflict');
            }
            if($job['stage']==='routing'){
                $this->changes->route($domain,$job,$dns,DnsMode::desired($domain,$config),$baseline);
                $this->advance($domain,$job,'diagnose','已写入源站解析和代理状态，继续读回核对');
                return;
            }
        }
        $result=DnsMode::verify($domain,$config,$dns,$records);
        if($job['kind']==='onboard'){$this->changes->assertRoutingBaseline($job,$baseline,$records);}
        $this->db->writeWithRetry(function()use($domain,$job,$config,$result,$records){
            if($job['kind']==='onboard'){
                (new RemovalDns($this->db))->remember((int)$job['id'],$records,$domain['hostname']);
            }
            $this->db->run("UPDATE domains SET status='active',hostname_status='not_required',ssl_status='not_required',cleanup_status='not_required',next_check_at=NULL,last_error=NULL,diagnostic_json=? WHERE id=?",[Validator::json($result),$domain['id']]);
            $this->db->run("UPDATE jobs SET status='completed',last_error=NULL WHERE id=?",[$job['id']]);
            $this->audit->write('worker','dns.mode_applied','DNS 模式已保存：'.DnsMode::of($config).'；已核对云端记录和代理状态',(int)$domain['id'],(int)$job['id']);
        });
    }
    private function verifyBusiness(array $domain,array $config):void
    {
        $dns=$this->cloud->dns((int)$domain['dns_account_id']);
        $current=$dns->records($domain['dns_zone_id'],$domain['hostname']);
        $expected=(new \Panel\Services\RemovalDns($this->db))->baseline($domain);
        $actual=\Panel\Services\RemovalDns::fingerprints($current,$domain['hostname']);
        $desired=DnsMode::desired($domain,$config);
        if(!$expected||$expected!==$actual||count($actual)!==count($desired)
            ||array_filter($desired,fn($want)=>!array_filter($current,fn($r)=>DnsChanges::same($r,$want)))
            ||array_filter($current,fn($r)=>$r['type']==='NS')){
            throw new AppException('业务 DNS 缺失或已被外部修改，已保留现状，请同步 DNS 后核对',409,'dns_external_change');
        }
        (new \Panel\Services\EntryAlias($this->db))->verify($config,$this->cloud);
        (new ManagedOrigin($this->db))->verify($domain,$config,$this->cloud);
    }

    private function step(array $domain,array $job): void
    {
        if(MovedRecovery::pending($job)){
            (new MovedRecovery($this->db,$this->cloud))->step($job);
            return;
        }
        if (in_array($job['kind'],['change','change_rollback'],true)) { (new DomainChange($this->db,$this->cloud,$this->diagnostics))->step($domain,$job);return; }
        $configs=new DomainConfig($this->db);$applied=$configs->applied($domain);
        if($job['kind']==='rollback'&&isset(JobPolicy::context($job)['cleanup_job_id'])){
            (new \Panel\Services\FailedCleanup($this->db,$this->cloud,$this->changes,$this->audit))->run($domain,$job,$applied);
            return;
        }
        if (!in_array($job['kind'],['rollback','remove'],true)) { $configs->assertAvailable($applied,(int)$domain['dns_account_id']); }
        if(in_array($job['kind'],['inspect','revalidate'],true)||(!empty($domain['adopted'])&&in_array($job['kind'],['diagnose','renew'],true))){(new \Panel\Services\AdoptedDomain($this->db,$this->cloud,$this->diagnostics))->inspect($domain,$job,$applied);return;}
        if (!DnsMode::preferred($applied)&&!in_array($job['kind'],['rollback','remove'],true)) { $this->direct($domain,$job,$applied);return; }
        $profile=$applied['profile'];$origin=$applied['origin'];
        $dns=$this->cloud->dns((int)$domain['dns_account_id']);
        $maintenance=in_array($job['kind'],['renew','diagnose'],true);
        if($maintenance){
            if(!in_array($job['stage'],['waiting','routing','diagnose','cleanup'],true)){
                throw new AppException('复查任务禁止写入业务 DNS',409,'dns_external_change');
            }
            $this->verifyBusiness($domain,$applied);
        }
        if($maintenance||($job['kind']==='onboard'&&in_array($job['stage'],['waiting','routing','diagnose','cleanup'],true))){
            $checked=$this->remote($domain,$profile,$job);
        }
        if(in_array($job['kind'],['rollback','remove'],true)&&$domain['cf_hostname_id']){
            $expected=SaasGuard::expected($this->db,$domain,$applied);
            $remote=SaasGuard::inspect($this->cloud,$domain,$profile,$expected);
        }else{$remote=null;}
        $this->changes->reconcile($domain,$job,$dns,!in_array($job['kind'],['rollback','remove'],true));
        switch ($job['stage']) {
            case 'remove':
                $context=json_decode($job['context_json']??'{}',true);
                $deleteRecords=($context['mode']??'')==='delete_records';
                if ($deleteRecords) {
                    $this->changes->deleteRouting($domain,$job,$dns,DnsMode::desired($domain,$applied));
                    $this->changes->cleanup($domain,$job,$dns,true);
                } else { $this->changes->rollback($domain,$job,$dns); }
                $removeRemote=in_array($context['mode']??'',['delete_remote','delete_records'],true);
                if ($removeRemote&&$domain['hostname_created']&&$domain['cf_hostname_id']) {
                    SaasGuard::remove($this->cloud,$domain,$profile,$expected);
                }
                $deletedRemote=$removeRemote&&(bool)$domain['hostname_created'];
                if ($deletedRemote||!$remote) { (new ManagedOrigin($this->db))->cleanup($domain,$job,$this->cloud); }
                $this->db->writeWithRetry(function()use($domain,$job,$deletedRemote,$deleteRecords,$context){
                    if(!empty($context['entry_versions'])){
                        $zone=(int)$this->db->value('SELECT id FROM zones WHERE account_id=? AND cf_id=?',[$domain['dns_account_id'],$domain['dns_zone_id']]);
                        (new DnsGuard($this->db))->protect('job'.$job['id'],$zone,$context['entry_cleanup']??[]);
                    }
                    (new DomainService($this->db))->finishWithdrawal($domain,true,$deletedRemote);
                    $this->db->run("UPDATE jobs SET status='completed',last_error=NULL WHERE id=?",[$job['id']]);
                    $message=$deleteRecords?'已删除当前接入解析，保留无关 DNS 与历史记录':'已恢复原 DNS';
                    $this->audit->write('worker','domain.removed',$message.($deletedRemote?'；已清理面板创建的主机名':'；云端主机名保留（复用的主机名不自动删除）'),(int)$domain['id'],(int)$job['id']);
                });
                break;
            case 'precheck':
                $bootstrap=SaasProvision::bootstrap($domain,$profile);
                $current=$dns->records($domain['dns_zone_id'],$domain['hostname']);
                $context=JobPolicy::context($job);
                if(isset($context['onboard_dns'])){
                    $this->changes->assertRoutingBaseline($job,$context['onboard_dns'],$current);
                }
                foreach ($current as $r) {
                    if (in_array($r['type'],['A','AAAA','CNAME'],true)&&!$domain['replace_existing']&&
                        (!DnsChanges::same($r,$bootstrap)||!array_filter(DnsMode::desired($domain,$applied),fn($want)=>DnsChanges::same($r,$want)))) {
                        throw new AppException('接入需先配置 SaaS 标准 CNAME，已有记录需授权替换后继续');
                    }
                    if ($r['type']==='NS') { throw new AppException('此名称已有 NS 委派，不能直接替换其他记录'); }
                }
                OriginCheck::fallback($this->cloud,$profile);
                $managed=new ManagedOrigin($this->db);
                $managed->preflight($domain,$applied,$this->cloud);
                (new \Panel\Services\EntryAlias($this->db))->ensure($domain,$job,$applied,$this->cloud);
                $managed->ensure($domain,$job,$applied,$this->cloud);
                OriginCheck::validate($this->db,$this->cloud,$profile,$origin,false);
                $context['onboard_dns']=ObservedDns::records($current);
                $this->db->transaction(function()use($domain,$job,$context){
                    $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($context),$job['id']]);
                    $this->advance($domain,$job,'hostname','预检完成，使用接入 CNAME 完成实时验证');
                });
                break;
            case 'hostname':
                $context=json_decode($job['context_json']??'{}',true);
                $domain=(new SaasProvision($this->db,$this->cloud))->hostname($domain,$job,$applied,$context['onboard_dns']??[]);
                $this->remote($domain,$profile,$job);
                $this->changes->route($domain,$job,$dns,[SaasProvision::bootstrap($domain,$profile)],$context['onboard_dns']??null);
                $this->advance($domain,$job,'waiting','标准接入解析已配置，继续同步 TXT 与证书');
                break;
            case 'waiting':
                $remote=$checked??$this->remote($domain,$profile,$job);
                if (($remote['status']??'')==='active'&&($remote['ssl']['status']??'')==='active') {
                    $this->advance($domain,$job,$maintenance?'diagnose':'routing','域名与证书均已就绪');
                } else {
                    $delay=JobPolicy::pollDelay($job,min(300,15+15*(int)$job['checks']));
                    (new SaasProvision($this->db,$this->cloud))->verification($domain,$job,$remote);
                    $this->db->run("UPDATE jobs SET status='waiting',checks=checks+1,attempts=0,last_error=NULL,run_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND) WHERE id=?",[$delay,$job['id']]);
                    $this->db->run("UPDATE domains SET status='waiting',last_error=NULL WHERE id=?",[$domain['id']]);
                }
                break;
            case 'routing':
                // A queued pre-upgrade renewal may already be at routing.
                if($maintenance){$this->advance($domain,$job,'diagnose','复查已核对业务 DNS，保留当前解析');break;}
                if(($checked['status']??'')!=='active'||($checked['ssl']['status']??'')!=='active'){
                    throw new AppException('访问检查后主机名或证书未就绪，已保留当前解析',503,'postcheck_unconfirmed');
                }
                (new ManagedOrigin($this->db))->verify($domain,$applied,$this->cloud);
                (new \Panel\Services\EntryAlias($this->db))->ensure($domain,$job,$applied,$this->cloud);
                $this->changes->route($domain,$job,$dns,DnsMode::desired($domain,$applied),json_decode($job['context_json']??'{}',true)['onboard_dns']??null);
                $this->advance($domain,$job,'diagnose','已应用目标入口，检查实际 HTTPS');
                break;
            case 'diagnose':
                if(!$maintenance){(new \Panel\Services\EntryAlias($this->db))->verify($applied,$this->cloud);}
                try{
                    $result=$this->diagnostics->checkForJob($this->db,$domain,$job,$applied);
                }finally{
                    $latest=$this->remote($domain,$profile,$job);
                    if(($latest['custom_origin_server']??'')!==($checked['custom_origin_server']??'')
                        ||($latest['custom_origin_sni']??'')!==($checked['custom_origin_sni']??'')){
                        throw new AppException('SaaS 主机名或回源已改变，已停止复查',409,'dns_external_change');
                    }
                    if(($latest['status']??'')!=='active'||($latest['ssl']['status']??'')!=='active'){
                        throw new AppException('访问检查后主机名或证书未就绪，已保留当前解析',409,'postcheck_unconfirmed');
                    }
                    if($maintenance){$this->verifyBusiness($domain,$applied);}
                    elseif(isset(JobPolicy::context($job)['onboard_dns'])){
                        $this->changes->assertRoutingBaseline($job,JobPolicy::context($job)['onboard_dns'],
                            $dns->records($domain['dns_zone_id'],$domain['hostname']));
                    }
                }
                $this->db->run('UPDATE domains SET diagnostic_json=? WHERE id=?',[Validator::json($result),$domain['id']]);
                if (empty($result['success'])) { throw new AppException($result['error']??'HTTPS 检查未通过',503,'diagnostic_failed'); }
                if ($job['kind']==='diagnose') {
                    $this->db->run("UPDATE jobs SET status='completed',last_error=NULL WHERE id=?",[$job['id']]);
                    $this->audit->write('worker','diagnose.success',!empty($applied['check']['keyword'])?'HTTPS 与响应内容检查通过':'HTTPS 检查通过',(int)$domain['id'],(int)$job['id']);
                } else {
                    $this->db->run("UPDATE domains SET status='active',cleanup_status='cleanup_pending',last_error=NULL WHERE id=?",[$domain['id']]);
                    $this->advance($domain,$job,'cleanup','HTTPS 基础检查通过，开始清理本轮临时 TXT');
                }
                break;
            case 'cleanup':
                if(!isset($checked)){$this->remote($domain,$profile,$job);}
                $fresh=$this->db->one('SELECT * FROM domains WHERE id=?',[$domain['id']]);
                $this->changes->cleanup($fresh,$job,$dns);
                $confirmed=$this->remote($domain,$profile,$job);
                if(($confirmed['status']??'')!=='active'||($confirmed['ssl']['status']??'')!=='active'){
                    throw new AppException('访问检查后主机名或证书未就绪，已保留当前解析',409,'postcheck_unconfirmed');
                }
                $verified=null;
                if(!$maintenance){
                    $verified=$dns->records($domain['dns_zone_id'],$domain['hostname']);
                    $this->changes->assertRoutingBaseline($job,JobPolicy::context($job)['onboard_dns']??[],$verified);
                }
                $this->db->writeWithRetry(function()use($domain,$job,$verified){
                    if($verified!==null){(new RemovalDns($this->db))->remember((int)$job['id'],$verified,$domain['hostname']);}
                    $this->db->run("UPDATE domains SET status='active',cleanup_status='completed',last_error=NULL,next_check_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND) WHERE id=?",
                        [MovedRecovery::nextCheckSeconds($job),$domain['id']]);
                    $this->db->run("UPDATE jobs SET status='completed',last_error=NULL WHERE id=?",[$job['id']]);
                    $this->audit->write('worker','onboard.completed','接入与本轮 TXT 清理完成',(int)$domain['id'],(int)$job['id']);
                });
                break;
            case 'rollback':
                $this->changes->rollback($domain,$job,$dns);
                if ($domain['hostname_created']&&$domain['cf_hostname_id']) {
                    SaasGuard::remove($this->cloud,$domain,$profile,$expected);
                }
                if (!$domain['cf_hostname_id']||$domain['hostname_created']) { (new ManagedOrigin($this->db))->cleanup($domain,$job,$this->cloud); }
                $this->db->writeWithRetry(function()use($domain,$job){
                    (new DomainService($this->db))->finishWithdrawal($domain,false,(bool)$domain['hostname_created']);
                    $this->db->run("UPDATE jobs SET status='completed',last_error=NULL WHERE id=?",[$job['id']]);
                    $this->audit->write('worker','rollback.completed','已恢复本面板创建的变更',(int)$domain['id'],(int)$job['id']);
                });
                break;
            default: throw new AppException('未知任务阶段',500);
        }
    }
}
