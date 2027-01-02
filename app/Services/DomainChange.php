<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{Database,Validator,AppException};

final class DomainChange
{
    private Audit $audit;
    private DnsChanges $dnsChanges;
    public function __construct(private Database $db,private Cloud $cloud,private Diagnostics $diagnostics)
    {
        $this->audit=new Audit($db);$this->dnsChanges=new DnsChanges($db,$this->audit);
    }
    public static function desired(array $domain,array $config):array
    {
        return DnsMode::desired($domain,$config);
    }
    public static function desiredOrigin(array $to,array $before):array
    {
        $server=$to['origin']['mode']==='custom'?$to['origin']['hostname']:'';
        return $server===$before['custom_origin_server']?$before:['custom_origin_server'=>$server,'custom_origin_sni'=>''];
    }

    private function remote(array $domain,array $config,?array $job=null,array ...$allowed):array
    {
        try{
            $remote=$this->cloud->client((int)$config['profile']['account_id'])->request('GET','/zones/'.$config['profile']['zone_id'].'/custom_hostnames/'.$domain['cf_hostname_id'])['result'];
        }catch(AppException $e){
            if($e->status!==404){throw $e;}
            throw new AppException('SaaS 主机名或资源编号不匹配，已停止',409,'dns_external_change');
        }
        if($job){MovedRecovery::detect($this->db,$domain,$job,$remote);}
        if(!$allowed){$allowed[]=SaasGuard::expected($this->db,$domain,$config);}
        SaasGuard::verify($domain,$remote,...$allowed);
        $this->db->run('UPDATE domains SET remote_json=?,hostname_status=?,ssl_status=? WHERE id=?',[Validator::json($remote),$remote['status']??'pending',$remote['ssl']['status']??'pending',$domain['id']]);
        return $remote;
    }
    private function advance(array $domain,array $job,string $stage,string $message):void
    {
        $this->db->transaction(function()use($domain,$job,$stage,$message){
            $this->db->run("UPDATE jobs SET stage=?,status='queued',attempts=0,last_error=NULL,run_at=UTC_TIMESTAMP() WHERE id=?",[$stage,$job['id']]);
            $this->audit->write('worker','change.'.$stage,$message,(int)$domain['id'],(int)$job['id']);
        });
    }
    private function assertDnsBaseline(array $domain,array $job,array $change):array
    {
        $current=$this->cloud->dns((int)$domain['dns_account_id'])->records($domain['dns_zone_id'],$domain['hostname']);
        $this->dnsChanges->assertRoutingBaseline($job,json_decode($change['baseline_dns_json'],true),$current);
        return $current;
    }
    public function step(array $domain,array $job):void
    {
        $context=json_decode($job['context_json']??'{}',true);
        $change=$this->db->one('SELECT * FROM domain_changes WHERE id=? AND domain_id=?',[$context['change_id']??0,$domain['id']]);
        if (!$change) { throw new AppException('配置变更记录不存在',404); }
        $from=json_decode($change['from_config'],true);$to=json_decode($change['to_config'],true);
        $readback=new OriginReadback($this->db,$this->cloud);
        if($readback->early($job)){return;}
        $rewrite=$context['origin_readback']['rewrite']??null;
        $job=$readback->beginCheck($job);
        if($rewrite!==null){
            if(($rewrite['plan']??null)!==OriginReview::planKey($domain,$job,$change)
                ||$job['stage']!=='change_origin'||$job['kind']!=='change'||$change['status']!=='applying'
                ||(int)$change['job_id']!==(int)$job['id']||($context['source_config_version']??null)!==(int)$domain['config_version']
                ||!DomainConfig::equivalent($from,(new DomainConfig($this->db))->applied($domain))
                ||$this->db->value("SELECT id FROM dns_changes WHERE domain_id=? AND state='planned'",[$domain['id']])){
                throw new AppException('回源变更依据已失效，请刷新详情后重新核对',409,'origin_review_changed');
            }
            OriginReview::checkTarget($this->db,$domain,$job,$to);
        }
        $context=JobPolicy::context($job);
        // Check every forward step before even reconciling a planned DNS write.
        // Restoration uses the previous applied snapshot and must stay available.
        if($job['stage']!=='change_restore'&&DnsMode::preferred($to)){
            (new EntryAlias($this->db))->assertRoutingVersion((int)$to['entry']['id'],$context['entry_version']??null);
        }
        $dns=$this->cloud->dns((int)$domain['dns_account_id']);
        if ($job['stage']==='change_restore') { $this->restore($domain,$job,$change,$from,$to,$context);return; }
        if($job['stage']==='change_diagnose'&&(
            (isset($context['source_config_version'])&&(int)$domain['config_version']!==$context['source_config_version'])
            ||!DomainConfig::equivalent($from,(new DomainConfig($this->db))->applied($domain)))){
            throw new AppException('检查期间生效配置已变化，请重新核对',409,'version_conflict');
        }
        (new DomainConfig($this->db))->assertAvailable($to,(int)$domain['dns_account_id']);
        if($domain['cf_hostname_id']&&DnsMode::preferred($to)&&
            $this->db->value("SELECT id FROM dns_changes WHERE job_id=? AND state='planned'",[$job['id']])){
            $confirmed=$change['remote_after_json']?json_decode($change['remote_after_json'],true):SaasGuard::expected($this->db,$domain,$to);
            $this->remote($domain,$to,$job,$confirmed);
        }
        $this->dnsChanges->reconcile($domain,$job,$dns,true,(int)$job['id']);
        switch ($job['stage']) {
            case 'change_precheck':
                $records=$dns->records($domain['dns_zone_id'],$domain['hostname']);
                $known=(new RemovalDns($this->db))->baseline($domain);
                RemovalDns::assertCurrent($context['approved_routing']??$known,$records,$domain['hostname']);
                if(isset($context['approved_dns'])){ObservedDns::assertSame($context['approved_dns'],$records,$domain['hostname']);}
                if(array_filter($records,fn($r)=>$r['type']==='NS')){throw new AppException('此名称已有 NS 委派，不能直接替换其他记录');}
                $baseline=self::desired($domain,$from);
                if (empty($context['replace_existing'])) {
                    $addressRecords=array_values(array_filter($records,static fn($r):bool=>in_array($r['type'],['A','AAAA','CNAME'],true)));
                    if (count($addressRecords)!==count($baseline)) { throw new AppException('当前 DNS 与生效配置不一致，不能直接切换',409); }
                    foreach ($addressRecords as $record) { if (!array_filter($baseline,static fn($want):bool=>DnsChanges::same($record,$want))) { throw new AppException('当前 DNS 与生效配置不一致，不能直接切换',409); } }
                }
                $remote=null;
                if (DnsMode::preferred($to)) {
                    if ($domain['cf_hostname_id']) {
                        $remote=$this->remote($domain,$from,$job);
                    }
                    OriginCheck::fallback($this->cloud,$to['profile']);
                    $managed=new ManagedOrigin($this->db);
                    $managed->preflight($domain,$to,$this->cloud);
                    if(!isset($context['had_hostname'])){
                        $context['had_hostname']=!empty($domain['cf_hostname_id']);
                        $alias=$to['origin']['hostname'];
                        if(empty($to['origin']['external_dns'])&&(!empty($to['origin']['source_ip'])||!empty($to['origin']['source_hostname']))
                            &&!$this->db->value("SELECT id FROM managed_sources WHERE domain_id=? AND hostname=? AND state<>'deleted'",[$domain['id'],$alias])){
                            $context['new_alias']=$alias;
                        }
                        $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($context),$job['id']]);
                    }
                    (new EntryAlias($this->db))->ensure($domain,$job,$to,$this->cloud);
                    $managed->ensure($domain,$job,$to,$this->cloud);
                    OriginCheck::validate($this->db,$this->cloud,$to['profile'],$to['origin'],false);
                }
                $this->db->run("UPDATE domain_changes SET status='applying',remote_before_json=?,baseline_dns_json=? WHERE id=?",[$remote?Validator::json(SaasGuard::fields($remote)):null,Validator::json($records),$change['id']]);
                $stage=!DnsMode::preferred($to)?'change_routing':($remote?'change_origin':'change_provision');
                $this->advance($domain,$job,$stage,'切换预检通过，已保存 DNS 基线');break;
            case 'change_provision':
                $this->assertDnsBaseline($domain,$job,$change);
                $copy=$domain;$copy['replace_existing']=1;
                $domain=(new SaasProvision($this->db,$this->cloud))->hostname($copy,$job,$to,json_decode($change['baseline_dns_json'],true));
                $remote=$this->remote($domain,$to,$job);
                $this->db->run('UPDATE domain_changes SET remote_before_json=?,remote_after_json=?,remote_write_planned=1 WHERE id=?',[Validator::json(SaasGuard::fields($remote)),Validator::json(SaasGuard::fields($remote)),$change['id']]);
                $this->advance($domain,$job,'change_validation','SaaS 主机名已准备，开始标准入口和 TXT 验证');break;
            case 'change_validation':
                $this->assertDnsBaseline($domain,$job,$change);
                $remote=$this->remote($domain,$to,$job);
                if (($remote['status']??'')!=='active'||($remote['ssl']['status']??'')!=='active') {
                    $delay=JobPolicy::pollDelay($job,30);
                    // Existing DNS can use TXT first, but Cloudflare-hosted names may require live routing.
                    if(empty($context['preserve_dns_until_ready'])||!empty($remote['verification_errors'])||(int)$job['checks']>=2){
                        $copy=$domain;$copy['replace_existing']=1;
                        $this->dnsChanges->route($copy,$job,$dns,[SaasProvision::bootstrap($domain,$to['profile'])],json_decode($change['baseline_dns_json'],true));
                    }
                    (new SaasProvision($this->db,$this->cloud))->verification($domain,$job,$remote);
                    $this->db->run("UPDATE jobs SET status='waiting',checks=checks+1,attempts=0,last_error=NULL,run_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND) WHERE id=?",[$delay,$job['id']]);return;
                }
                $this->advance($domain,$job,'change_origin','主机名和证书验证通过，继续应用优选入口');break;
            case 'change_origin':
                $before=json_decode($change['remote_before_json'],true);
                $desired=self::desiredOrigin($to,$before);
                if($before===$desired){
                    $this->remote($domain,$to,$job,$desired);
                    $this->db->run('UPDATE domain_changes SET remote_after_json=? WHERE id=?',[Validator::json($desired),$change['id']]);
                }else{
                    $this->assertDnsBaseline($domain,$job,$change);
                    (new EntryAlias($this->db))->verify($to,$this->cloud);
                    (new ManagedOrigin($this->db))->verify($domain,$to,$this->cloud);
                    if(!$readback->apply($domain,$job,$change,$to['profile'],$before,$desired,$rewrite)){return;}
                }
                $this->advance($domain,$job,'change_routing','回源已确认，继续切换访问入口');break;
            case 'change_routing':
                $this->assertDnsBaseline($domain,$job,$change);
                if(DnsMode::preferred($to)){
                    $this->remote($domain,$to,$job,json_decode($change['remote_after_json'],true));
                }
                (new EntryAlias($this->db))->ensure($domain,$job,$to,$this->cloud);
                $copy=$domain;$copy['replace_existing']=1;
                $this->dnsChanges->route($copy,$job,$dns,self::desired($domain,$to),json_decode($change['baseline_dns_json'],true));
                $this->advance($domain,$job,'change_diagnose','入口已写入，验证新配置的业务访问');break;
            case 'change_diagnose':
                $this->assertDnsBaseline($domain,$job,$change);
                if (DnsMode::preferred($to)) {
                    (new EntryAlias($this->db))->verify($to,$this->cloud);
                    (new ManagedOrigin($this->db))->verify($domain,$to,$this->cloud);
                    $remote=$this->remote($domain,$to,$job,json_decode($change['remote_after_json'],true));
                    if (($remote['status']??'')!=='active'||($remote['ssl']['status']??'')!=='active') { throw new AppException('切换后主机名或证书尚未就绪',503); }
                    try{
                        $result=$this->diagnostics->checkForJob($this->db,$domain,$job,$to);
                    }catch(AppException $e){
                        if($e->errorCode!=='dns_pending'){throw $e;}
                        $result=['success'=>false,'transient'=>true,'failure_code'=>'dns_pending','error'=>$e->getMessage(),'phase'=>'dns'];
                    }finally{
                        // A slow probe can outlive a hostname transition. Neither its success nor
                        // its failure authorizes a commit or rollback against a stale cloud snapshot.
                        $verified=$this->verifyAfterProbe($domain,$job,$change,$to);
                    }
                    if (!empty($result['success'])) { $fresh=$this->db->one('SELECT * FROM domains WHERE id=?',[$domain['id']]);$this->dnsChanges->cleanup($fresh,$job,$dns); }
                } else {
                    $result=DnsMode::verify($domain,$to,$dns,$verified);
                    $this->dnsChanges->assertRoutingBaseline($job,json_decode($change['baseline_dns_json'],true),$verified);
                }
                $this->db->run('UPDATE domains SET diagnostic_json=? WHERE id=?',[Validator::json($result),$domain['id']]);
                if(empty($result['success'])){
                    if(!empty($result['transient'])&&empty($context['https_recheck'])){
                        throw new AppException('暂未收到响应，稍后复查一次 HTTPS',503,'change_https_retry');
                    }
                    throw new AppException($result['error']??'新配置访问检查失败',422,'change_diagnostic_failed');
                }
                if(!DnsMode::preferred($to)&&$domain['cf_hostname_id']){
                    $to['retained_saas']=SaasGuard::proof($domain,SaasGuard::expected($this->db,$domain,$from));
                }elseif(DnsMode::preferred($to)){
                    unset($to['retained_saas']);
                    $to['origin_sni']=json_decode($change['remote_after_json'],true)['custom_origin_sni']??'';
                }
                $this->db->transaction(function()use($domain,$job,$change,$to,$verified):void {
                    (new RemovalDns($this->db))->remember((int)$job['id'],$verified,$domain['hostname']);
                    $this->db->run("UPDATE domains SET entry_id=?,origin_id=?,applied_config=?,config_version=config_version+1,adopted=0,status='active',last_error=NULL,next_check_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND) WHERE id=?",
                        [$to['entry']['id'],$to['origin']['id'],Validator::json($to),MovedRecovery::nextCheckSeconds($job),$domain['id']]);
                    if (!DnsMode::preferred($to)) { $this->db->run("UPDATE domains SET hostname_status='not_required',ssl_status='not_required',cleanup_status='not_required',next_check_at=NULL WHERE id=?",[$domain['id']]); }
                    $this->db->run("UPDATE domain_changes SET status='applied',last_error=NULL WHERE id=?",[$change['id']]);
                    $this->db->run("UPDATE jobs SET status='completed' WHERE id=?",[$job['id']]);
                    $this->audit->write('worker','change.completed','入口与回源切换成功，版本已更新',(int)$domain['id'],(int)$job['id']);
                });break;
            default:throw new AppException('未知变更步骤',500);
        }
    }
    private function verifyAfterProbe(array $domain,array $job,array $change,array $config):array
    {
        try{
            $remote=$this->remote($domain,$config,$job,json_decode($change['remote_after_json'],true));
            if(($remote['status']??'')!=='active'||($remote['ssl']['status']??'')!=='active'){
                throw new AppException('访问检查后主机名或证书未就绪，已保留当前解析',409,'postcheck_unconfirmed');
            }
            (new EntryAlias($this->db))->verify($config,$this->cloud);
            (new ManagedOrigin($this->db))->verify($domain,$config,$this->cloud);
            return $this->assertDnsBaseline($domain,$job,$change);
        }catch(AppException $e){
            if(in_array($e->errorCode,['saas_moved','dns_external_change','postcheck_unconfirmed'],true)){throw $e;}
            throw new AppException($e->getMessage(),$e->status,'postcheck_unconfirmed',$e->retryAfter);
        }
    }
    public function onFailure(array $domain,array $job,string $message):bool
    {
        if ($job['kind']!=='change'||$job['stage']==='change_restore') { return false; }
        $context=json_decode($job['context_json']??'{}',true);
        $change=$this->db->one('SELECT * FROM domain_changes WHERE id=?',[$context['change_id']??0]);
        if (!$change) { return false; }
        $code=$context['last_failure']['code']??'';
        if(($context['origin_readback']['confirmed']??true)===false||MovedRecovery::pending($job)||$code==='saas_moved'||str_starts_with($code,'moved_')
            ||in_array($code,['dns_external_change','postcheck_unconfirmed'],true)||($job['stage']==='change_diagnose'&&$code==='version_conflict')){
            // Keep the pending change resumable. An automatic restore would also be a write.
            $this->db->run('UPDATE domain_changes SET last_error=? WHERE id=?',[$message,$change['id']]);
            return false;
        }
        $mutated=$change['remote_write_planned']||!empty($context['creation_pending'])
            ||(isset($context['new_alias'])&&$this->db->value("SELECT id FROM managed_sources WHERE domain_id=? AND hostname=? AND state<>'deleted'",[$domain['id'],$context['new_alias']]))
            ||$this->db->value("SELECT id FROM dns_changes WHERE job_id=? AND state IN ('planned','applied')",[$job['id']]);
        if (!$mutated) { $this->db->run("UPDATE domain_changes SET status='failed',last_error=? WHERE id=?",[$message,$change['id']]);return false; }
        $context['restore_source_job']=(int)$job['id'];$context['automatic']=true;
        $context['change_failure']=$context['last_failure'];
        $this->db->run("UPDATE jobs SET stage='change_restore',status='queued',attempts=0,last_error=?,context_json=?,run_at=UTC_TIMESTAMP() WHERE id=?",[$message,Validator::json($context),$job['id']]);
        $this->db->run("UPDATE domain_changes SET status='restoring',last_error=? WHERE id=?",[$message,$change['id']]);
        $this->audit->write('worker','change.auto_restore','切换失败，自动恢复本次变更：'.$message,(int)$domain['id'],(int)$job['id']);
        return true;
    }
    private function restore(array $domain,array $job,array $change,array $from,array $to,array $context):void
    {
        if(empty($context['automatic'])){
            (new DomainConfig($this->db))->assertAvailable($from,(int)$domain['dns_account_id']);
        }
        $before=$change['remote_before_json']?json_decode($change['remote_before_json'],true):null;
        $after=$change['remote_after_json']?json_decode($change['remote_after_json'],true):$before;
        $createdHere=!empty($context['automatic'])&&($context['had_hostname']??true)===false&&!empty($context['creation_pending']);
        $restoreOrigin=$before&&!$createdHere&&!empty($change['remote_write_planned'])&&$before!==$after;
        if($restoreOrigin){
            if(!$domain['cf_hostname_id']){throw new AppException('SaaS 主机名或资源编号不匹配，已停止',409,'dns_external_change');}
            if(DnsMode::preferred($from)){
                (new EntryAlias($this->db))->verify($from,$this->cloud);
                (new ManagedOrigin($this->db))->verify($domain,$from,$this->cloud);
            }
            // Once the origin is confirmed, DNS restoration may have partially
            // succeeded. Its per-record receipts must resolve any lost CREATE.
            $state=$context['origin_readback']??null;
            if(!$state||$state['stage']!=='change_restore'||!$state['confirmed']){
                $this->assertDnsBaseline($domain,['id'=>$change['job_id']],$change);
            }
            if(!(new OriginReadback($this->db,$this->cloud))->apply($domain,$job,$change,$from['profile'],$after,$before)){return;}
            if(!DnsMode::preferred($from)){$from['retained_saas']=SaasGuard::proof($domain,$before);}
        }elseif($domain['cf_hostname_id']){
            if($createdHere&&$domain['hostname_created']){
                $expected=SaasGuard::expected($this->db,$domain,$to);
                SaasGuard::inspect($this->cloud,$domain,$to['profile'],$expected);
            }elseif($before){
                $this->remote($domain,$from,null,$before);
                if(!DnsMode::preferred($from)){$from['retained_saas']=SaasGuard::proof($domain,$before);}
            }else{
                $this->remote($domain,$from);
            }
        }elseif($before&&!$createdHere){
            throw new AppException('SaaS 主机名或资源编号不匹配，已停止',409,'dns_external_change');
        }
        if (DnsMode::preferred($from)) { (new EntryAlias($this->db))->ensure($domain,$job,$from,$this->cloud);(new ManagedOrigin($this->db))->ensure($domain,$job,$from,$this->cloud); }
        $this->dnsChanges->rollback($domain,$job,$this->cloud->dns((int)$domain['dns_account_id']),(int)($context['restore_source_job']??$change['job_id']));
        if (DnsMode::preferred($from)) {
            $remote=$this->remote($domain,$from);
            if (($remote['status']??'')!=='active'||($remote['ssl']['status']??'')!=='active') { throw new AppException('恢复优选后主机名或证书尚未就绪，稍后重试',503); }
            if (($remote['custom_origin_server']??'')!==($from['origin']['mode']==='custom'?$from['origin']['hostname']:'')) { throw new AppException('恢复优选发现回源已被外部修改，停止覆盖',409); }
        }
        $result=DnsMode::preferred($from)?$this->diagnostics->checkForJob($this->db,$domain,$job,$from):DnsMode::verify($domain,$from,$this->cloud->dns((int)$domain['dns_account_id']));
        if (empty($result['success'])) { throw new AppException('旧配置已写回，但访问检查未通过，将重试',503); }
        if(!empty($context['automatic'])){
            $canClean=true;
            if($createdHere){
                $client=$this->cloud->client((int)$to['profile']['account_id']);
                $path='/zones/'.$to['profile']['zone_id'].'/custom_hostnames';
                if($domain['cf_hostname_id']&&$domain['hostname_created']){
                    SaasGuard::remove($this->cloud,$domain,$to['profile'],$expected);
                    $this->db->run('UPDATE domains SET cf_hostname_id=NULL,hostname_created=0,remote_json=NULL WHERE id=?',[$domain['id']]);
                }else{
                    $canClean=!array_filter($client->pages($path,['hostname'=>$domain['hostname']]),fn($r)=>$r['hostname']===$domain['hostname']);
                }
            }
            if($canClean&&isset($context['new_alias'])&&($createdHere||$context['new_alias']!==($before['custom_origin_server']??null))){
                (new ManagedOrigin($this->db))->cleanup($domain,$job,$this->cloud,$context['new_alias']);
            }
        }
        $verified=$this->cloud->dns((int)$domain['dns_account_id'])->records($domain['dns_zone_id'],$domain['hostname']);
        $source=['id'=>(int)($context['restore_source_job']??$change['job_id'])];
        $this->dnsChanges->assertRoutingBaseline($source,json_decode($change['baseline_dns_json']??'[]',true),$verified);
        $this->db->transaction(function()use($domain,$job,$change,$from,$context,$result,$verified):void {
            (new RemovalDns($this->db))->remember((int)$job['id'],$verified,$domain['hostname']);
            $cause=$context['change_failure']['message']??null;
            $message=!empty($context['automatic'])?'切换失败，已自动恢复：'.($cause??'原始切换失败原因不可用，请查看历史审计'):null;
            $this->db->run("UPDATE domains SET entry_id=?,origin_id=?,applied_config=?,config_version=config_version+1,status='active',diagnostic_json=?,last_error=?,next_check_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 MINUTE) WHERE id=?",[$from['entry']['id'],$from['origin']['id'],Validator::json($from),Validator::json($result),$message,$domain['id']]);
            if (!DnsMode::preferred($from)) { $this->db->run("UPDATE domains SET hostname_status='not_required',ssl_status='not_required',cleanup_status='not_required',next_check_at=NULL WHERE id=?",[$domain['id']]); }
            $this->db->run("UPDATE domain_changes SET status='rolled_back',last_error=? WHERE id=?",
                [!empty($context['automatic'])?$cause:$change['last_error'],$change['id']]);
            $this->db->run("UPDATE jobs SET status='completed',last_error=? WHERE id=?",[$message,$job['id']]);
            $this->audit->write('worker','change.restored','本次变更已恢复；原接入和其他变更保留',(int)$domain['id'],(int)$job['id']);
        });
    }
}
