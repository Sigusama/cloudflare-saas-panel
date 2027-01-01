<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{AppException,Database,Validator};

/** A moved hostname is not an expired certificate. No repair is implied by a routine check. */
final class MovedRecovery
{
    public const NOTICE='SaaS 主机名已移出接入区（moved），请核对解析后在域名详情预览恢复';
    public const EXTERNAL='SaaS 主机名已移出接入区（moved），外部资源仅可在 Cloudflare 核对';
    private const LIMIT=8;
    private const POLL_SECONDS=30;
    private const WATCH_SECONDS=300;
    private const STABILITY_SECONDS=120;
    private Audit $audit;
    public function __construct(private Database $db,private Cloud $cloud)
    {
        $this->audit=new Audit($db);
    }

    public static function assertIdentity(array $domain,array $remote):void
    {
        if(empty($domain['cf_hostname_id'])||($remote['id']??null)!==$domain['cf_hostname_id']
            ||($remote['hostname']??null)!==$domain['hostname']){
            throw new AppException('SaaS 主机名或资源编号不匹配，已停止',409,'dns_external_change');
        }
    }

    public static function detect(Database $db,array $domain,array $job,array $remote):void
    {
        self::assertIdentity($domain,$remote);
        if(($remote['status']??'')!=='moved'){return;}
        $notice=!empty($domain['adopted'])||empty($domain['hostname_created'])?self::EXTERNAL:self::NOTICE;
        $db->writeWithRetry(function()use($db,$domain,$job,$remote,$notice){
            // Preserve the last trusted origin/SNI snapshot. An external edit is never a new baseline.
            $changed=$db->run("UPDATE domains SET hostname_status='moved',ssl_status=? WHERE id=? AND hostname_status<>'moved'",
                [$remote['ssl']['status']??'pending',$domain['id']]);
            if($changed->rowCount()){
                (new Audit($db))->write('worker','saas.moved',$notice,(int)$domain['id'],(int)$job['id']);
            }
        });
        throw new AppException($notice,409,'saas_moved');
    }

    public static function pending(array $job):bool
    {
        return isset(JobPolicy::context($job)['moved_recovery']);
    }

    public static function nextCheckSeconds(array $job):int
    {
        // Recovery can finish on the bootstrap CNAME before onboarding switches to the final target.
        return !empty(JobPolicy::context($job)['recovered_before_routing'])?self::STABILITY_SECONDS:1800;
    }

    private static function conflict():never
    {
        throw new AppException('恢复依据已变化或缺少归属凭据，已停止写入，请核对当前 CNAME、主机名和回源',409,'moved_conflict');
    }

    private static function supportsContinuation(array $domain,array $job):bool
    {
        if(!$domain['hostname_created']||$domain['adopted']||!$domain['cf_hostname_id']){return false;}
        return match($job['kind']){
            'change'=>in_array($job['stage'],['change_validation','change_origin','change_routing','change_diagnose'],true),
            'onboard'=>in_array($job['stage'],['waiting','routing','diagnose','cleanup'],true),
            'renew','diagnose'=>true,
            default=>false,
        };
    }

    private function local(int $id,int $jid):array
    {
        $d=$this->db->one('SELECT * FROM domains WHERE id=? AND deleted_at IS NULL',[$id]);
        $j=$this->db->one('SELECT * FROM jobs WHERE domain_id=? ORDER BY id DESC LIMIT 1',[$id]);
        if(!$d||!$j||(int)$j['id']!==$jid||!self::supportsContinuation($d,$j)){self::conflict();}
        if($this->db->value("SELECT id FROM dns_changes WHERE domain_id=? AND state='planned' LIMIT 1",[$id])){self::conflict();}
        $ctx=JobPolicy::context($j);
        $configs=new DomainConfig($this->db);
        $config=$configs->applied($d);
        $baseline=null;
        if($j['kind']==='change'){
            $change=$this->db->one("SELECT * FROM domain_changes WHERE id=? AND job_id=? AND domain_id=? AND status='applying'",
                [$ctx['change_id']??0,$jid,$id]);
            if(!$change||!isset($change['baseline_dns_json'])||($ctx['source_config_version']??null)!==(int)$d['config_version']
                ||!DomainConfig::equivalent(json_decode($change['from_config'],true),$config)){self::conflict();}
            $config=json_decode($change['to_config'],true);
            $baseline=json_decode($change['baseline_dns_json'],true);
            (new EntryAlias($this->db))->assertRoutingVersion((int)$config['entry']['id'],$ctx['entry_version']??null);
        }elseif($j['kind']==='onboard'){
            $baseline=$ctx['onboard_dns']??null;
            if(!is_array($baseline)){self::conflict();}
        }
        if(!DnsMode::preferred($config)){self::conflict();}
        $configs->assertAvailable($config,(int)$d['dns_account_id']);
        $live=$configs->capture($d,(int)$config['entry']['id'],(int)$config['origin']['id'],$config['check']);
        if(!DomainConfig::equivalent($config,$live)){self::conflict();}
        $revision=$this->db->value('SELECT routing_version FROM entries WHERE id=?',[$config['entry']['id']]);
        $profile=$config['profile'];
        foreach([[$d['dns_account_id'],$d['dns_zone_id'],$d['hostname']],[$profile['account_id'],$profile['zone_id'],$profile['zone_name']]] as [$account,$zone,$host]){
            $owner=$this->db->one("SELECT cf_id FROM zones WHERE account_id=? AND status='active' AND (?=name OR ? LIKE CONCAT('%.',name)) ORDER BY CHAR_LENGTH(name) DESC LIMIT 1",[$account,$host,$host]);
            if(($owner['cf_id']??null)!==$zone){self::conflict();}
        }
        $binding=hash('sha256',Validator::json([$id,$jid,$j['kind'],$j['stage'],$d['hostname'],$d['cf_hostname_id'],
            $d['config_version'],$d['dns_account_id'],$d['dns_zone_id'],$config,$revision,$baseline]));
        return compact('d','j','config','baseline','binding');
    }

    /** Check the original write receipt, not just a name, the comment, or the latest zone cache. */
    private function inspect(int $id,int $jid,?array $state=null):array
    {
        $plan=$this->local($id,$jid);
        ['d'=>$d,'j'=>$j,'config'=>$config,'baseline'=>$baseline,'binding'=>$binding]=$plan;
        if($state&&$binding!==$state['binding']){self::conflict();}
        $profile=$config['profile'];$origin=$config['origin'];
        $bootstrap=SaasProvision::bootstrap($d,$profile)['content'];
        (new EntryAlias($this->db))->verify($config,$this->cloud);
        (new ManagedOrigin($this->db))->verify($d,$config,$this->cloud);
        $originDns=$this->cloud->dns((int)$profile['account_id']);
        $standard=$originDns->records($profile['zone_id'],$bootstrap);
        if(!$standard){self::conflict();}
        foreach($standard as $item){
            if(empty($item['id'])||empty($item['proxied'])||$item['name']!==$bootstrap||!in_array($item['type'],['A','AAAA','CNAME'],true)
                ||($bootstrap!==$profile['fallback_origin']&&($item['type']!=='CNAME'||rtrim($item['content'],'.')!==$profile['fallback_origin']))){self::conflict();}
        }
        if((!empty($origin['source_ip'])||!empty($origin['source_hostname']))&&empty($origin['external_dns'])){
            $source=$this->db->value("SELECT after_json FROM managed_sources WHERE domain_id=? AND hostname=? AND state='applied'",[$id,$origin['hostname']]);
            if(!$source||ObservedDns::fingerprint([json_decode($source,true)])!==ObservedDns::fingerprint(
                $originDns->records($profile['zone_id'],$origin['hostname']))){self::conflict();}
        }
        $saas=$this->cloud->client((int)$profile['account_id']);
        $path='/zones/'.$profile['zone_id'].'/custom_hostnames';
        $matches=$saas->pages($path,['hostname'=>$d['hostname']]);
        if(count($matches)!==1){self::conflict();}
        self::assertIdentity($d,$matches[0]);
        $path.='/'.$d['cf_hostname_id'];
        $host=$saas->request('GET',$path)['result'];
        self::assertIdentity($d,$host);
        $server=$origin['mode']==='custom'?$origin['hostname']:'';
        if(($host['custom_origin_server']??'')!==$server||!empty($host['custom_origin_sni'])
            ||!in_array($host['status']??'',['moved','pending','active','pending_validation'],true)){self::conflict();}
        $dns=$this->cloud->dns((int)$d['dns_account_id']);
        $records=$dns->records($d['dns_zone_id'],$d['hostname']);
        if(count($records)!==1||$records[0]['type']!=='CNAME'||!empty($records[0]['proxied'])||empty($records[0]['id'])){
            throw new AppException('仅支持面板创建且可核验的单条仅 DNS CNAME，请核对当前记录',409,'moved_conflict');
        }
        $record=$records[0];
        $proof=$this->db->one("SELECT id,after_json FROM dns_changes WHERE domain_id=? AND account_id=? AND zone_id=? AND record_id=? AND purpose='routing' AND action='create' AND state='applied' ORDER BY id DESC LIMIT 1",
            [$id,$d['dns_account_id'],$d['dns_zone_id'],$record['id']]);
        $original=json_decode($proof['after_json']??'null',true);
        if(!$original||($original['id']??null)!==$record['id']||$original['name']!==$d['hostname']||$original['type']!=='CNAME'
            ||($original['comment']??'')!=='cf-saas-panel:domain:'.$id.':change:'.$proof['id']){self::conflict();}
        $target=$original['content'];
        $allowed=[$target];
        if($state&&in_array($state['phase'],['switching','refresh','verify','returning'],true)){$allowed[]=$bootstrap;}
        if(!in_array($record['content'],$allowed,true)){self::conflict();}
        $normalized=array_replace($record,['content'=>$target]);
        if(ObservedDns::fingerprint([$normalized])!==ObservedDns::fingerprint([$original])){self::conflict();}
        if($baseline!==null){
            (new DnsChanges($this->db,$this->audit))->assertRoutingBaseline($j,$baseline,[$normalized]);
        }else{
            $known=(new RemovalDns($this->db))->baseline($d);
            if(!$known||$known!==RemovalDns::fingerprints([$normalized],$d['hostname'])){self::conflict();}
        }
        $wanted=DnsMode::desired($d,$config);
        if(!($target===$bootstrap&&in_array($j['stage'],['waiting','routing','change_validation','change_origin','change_routing'],true))
            &&(count($wanted)!==1||!DnsChanges::same($original,$wanted[0]))){self::conflict();}
        $signature=hash('sha256',Validator::json([$binding,$proof['id'],ObservedDns::fingerprint([$original]),$bootstrap,ObservedDns::fingerprint($standard)]));
        if($state&&$state['signature']!==$signature){self::conflict();}
        if($state&&in_array($state['phase'],['refresh','verify'],true)&&isset($state['temporary_modified'])
            &&($record['modified_on']??null)!==$state['temporary_modified']){self::conflict();}
        if($state&&array_key_exists('returned_modified',$state)&&($record['modified_on']??null)!==$state['returned_modified']){self::conflict();}
        if(($state['phase']??null)==='approved'&&array_key_exists('approved_modified',$state)
            &&($record['modified_on']??null)!==$state['approved_modified']){self::conflict();}
        $dnsPath='/zones/'.$d['dns_zone_id'].'/dns_records/'.$record['id'];
        return $plan+compact('signature','record','target','bootstrap','host','path','dnsPath','server');
    }

    private static function mode(array $host):string
    {
        if($host['status']==='moved'){return 'recover';}
        return $host['status']==='active'&&($host['ssl']['status']??null)==='active'?'continue':'wait';
    }

    private function review(int $domain,int $job):array
    {
        if($this->db->value("SELECT value FROM settings WHERE name='preview_mode'")==='1'){self::conflict();}
        $plan=$this->inspect($domain,$job);
        if(($plan['d']['hostname_status']!=='moved'&&!isset(JobPolicy::context($plan['j'])['moved_watch']))
            ||!in_array($plan['j']['status'],JobPolicy::FAILED,true)||self::pending($plan['j'])){self::conflict();}
        $plan['mode']=self::mode($plan['host']);
        return $plan;
    }

    /** A status observation is not permission to run the failed job or change DNS. */
    private function observe(array $plan,string $actor,?array $previous=null):void
    {
        $job=$plan['j'];$domain=$plan['d'];$host=$plan['host'];
        $ctx=JobPolicy::context($job);
        $prior=$ctx['moved_watch']??null;
        $mode=self::mode($host);
        if($mode==='recover'&&!$prior){return;}
        $status=match($mode){'recover'=>'moved','continue'=>'ready',default=>'waiting'};
        $watch=$previous??$prior;
        if($previous===null&&$prior&&$prior['status']===$status&&$prior['signature']===$plan['signature']
            &&$prior['returned_modified']===($plan['record']['modified_on']??null)
            &&$domain['hostname_status']===$host['status']&&$domain['ssl_status']===($host['ssl']['status']??'pending')){return;}
        if($status==='moved'){
            unset($ctx['moved_watch']);
        }else{
            $keep=($watch['status']??null)==='waiting';
            $ctx['moved_watch']=[
                'status'=>$status,'binding'=>$plan['binding'],'signature'=>$plan['signature'],
                'returned_modified'=>$plan['record']['modified_on']??null,
                'polls'=>$keep||$status==='ready'?($watch['polls']??0):0,
                'next_at'=>$status==='waiting'?($keep?$watch['next_at']:(int)ceil(microtime(true))+self::POLL_SECONDS):null,
                'expires'=>$status==='waiting'?($keep?$watch['expires']:time()+self::WATCH_SECONDS):null,
            ];
        }
        $message=match($status){
            'moved'=>self::NOTICE,
            'ready'=>'主机名和证书已生效，可继续原任务',
            default=>'等待 Cloudflare 验证，后台将自动复查',
        };
        $this->storeObservation($job,$ctx,$host,$status==='moved'?$message:null);
        if(($prior['status']??null)!==$status){
            $event=match($status){'ready'=>'saas.continue_ready','waiting'=>'saas.status_waiting',default=>'saas.moved'};
            $this->audit->write($actor,$event,$message,(int)$domain['id'],(int)$job['id']);
        }
    }

    private function storeObservation(array $job,array $ctx,?array $host,?string $error):void
    {
        $id=$job['domain_id'];$jid=$job['id'];
        if($host){
            // Keep the original origin receipt until the stability check succeeds.
            $this->db->run('UPDATE domains SET hostname_status=?,ssl_status=? WHERE id=?',[$host['status'],$host['ssl']['status']??'pending',$id]);
        }
        $this->db->run('UPDATE domains SET last_error=? WHERE id=?',[$error,$id]);
        $this->db->run('UPDATE jobs SET context_json=?,last_error=? WHERE id=? AND domain_id=?',[Validator::json($ctx),$error,$jid,$id]);
        $this->db->run("UPDATE domain_changes SET last_error=? WHERE job_id=? AND domain_id=? AND status='applying'",[$error,$jid,$id]);
        // A preview can arrive before the DNS parent has seen the child's failure.
        $this->db->run("UPDATE dns_operations SET last_error=?,status=CASE WHEN status='waiting_domain' THEN 'needs_attention' ELSE status END
            WHERE job_id=? AND domain_id=? AND action='preferred' AND status IN ('failed','needs_attention','waiting_domain')",[$error,$jid,$id]);
    }

    /** Called under the worker lock. Persist the clock on the failed job, not in the browser. */
    public function pollOne():bool
    {
        $job=$this->db->one("SELECT j.* FROM jobs j JOIN domains d ON d.id=j.domain_id
            WHERE j.status IN ('failed','needs_attention') AND d.deleted_at IS NULL
            AND JSON_UNQUOTE(JSON_EXTRACT(j.context_json,'$.moved_watch.status'))='waiting'
            AND CAST(JSON_EXTRACT(j.context_json,'$.moved_watch.next_at') AS UNSIGNED)<=?
            AND NOT EXISTS(SELECT 1 FROM jobs n WHERE n.domain_id=j.domain_id AND n.id>j.id)
            ORDER BY j.id LIMIT 1",[time()]);
        if(!$job){return false;}
        $ctx=JobPolicy::context($job);$watch=$ctx['moved_watch'];
        $plan=null;$conflict=false;$delay=self::POLL_SECONDS;
        if(time()<$watch['expires']&&$watch['polls']<self::LIMIT){
            ++$watch['polls'];
            try{
                $plan=$this->inspect((int)$job['domain_id'],(int)$job['id'],$watch+['phase'=>'observing']);
            }catch(AppException $e){
                $conflict=$e->status<500&&$e->status!==429;
                $delay=max($delay,$e->retryAfter??0);
            }
        }
        $watch['next_at']=min($watch['expires'],(int)ceil(microtime(true))+$delay);
        $this->db->writeWithRetry(function()use($job,$ctx,$watch,$plan,$conflict){
            if($plan&&self::mode($plan['host'])!=='wait'){
                $this->observe($plan,'worker',$watch);
                return;
            }
            if($conflict||$watch['polls']>=self::LIMIT||time()>=$watch['expires']){
                $watch['status']=$conflict?'blocked':'timeout';
                $watch['next_at']=null;
                $message=$conflict?'自动复查发现配置或资源变化，请重新核对':'自动复查已达上限，请重新核对主机名和证书';
                $ctx['moved_watch']=$watch;
                $this->storeObservation($job,$ctx,$plan['host']??null,$message);
                $this->audit->write('worker',$conflict?'saas.recovery_blocked':'saas.recheck_error',$message,(int)$job['domain_id'],(int)$job['id']);
                return;
            }
            if($plan){$this->observe($plan,'worker',$watch);return;}
            $ctx['moved_watch']=$watch;
            $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($ctx),$job['id']]);
        });
        return true;
    }

    /** A manual retry authorizes a readback, never a temporary DNS switch. */
    public static function prepareRetry(array &$context,array $domain,array $job):void
    {
        // Preserve an in-flight phase, including its original deadline and receipts.
        if(isset($context['moved_recovery'])){return;}
        if(isset($context['moved_watch'])){
            self::prepareContinuation($context);
            return;
        }
        if($domain['hostname_status']!=='moved'||!self::supportsContinuation($domain,$job)){return;}
        // No preview yet. The worker must verify the original receipts before
        // taking a live snapshot for the same stability check as a ready watch.
        unset($context['https_recheck']);
        $context['moved_recovery']=['phase'=>'resuming','initial_read'=>true];
    }

    private static function prepareContinuation(array &$context):void
    {
        $watch=$context['moved_watch'];
        if($watch['status']!=='ready'){throw new AppException('请先重新核对主机名和证书',409,'moved_pending');}
        unset($context['moved_watch'],$context['https_recheck']);
        $context['moved_recovery']=['phase'=>'resuming','binding'=>$watch['binding'],'signature'=>$watch['signature'],
            'returned_modified'=>$watch['returned_modified'],'polls'=>0,'expires'=>time()+300];
    }

    /** A failed readback must not turn the next retry into an unchecked continuation. */
    public static function stopReadback(array &$context,string $code):void
    {
        $state=$context['moved_recovery'];
        unset($context['moved_recovery']);
        if($code!=='saas_moved'&&in_array($state['phase'],['resuming','stabilizing'],true)){
            $context['moved_watch']=['status'=>'blocked','polls'=>0,'next_at'=>null,'expires'=>null];
        }
    }

    public function preview(string $actor,array $input,array &$session):array
    {
        unset($session['moved_preview']);
        $id=$input['domain_id']??null;$jid=$input['job_id']??null;
        if(!is_int($id)||!is_int($jid)||$id<1||$jid<1||count($input)!==2){throw new AppException('请选择域名和任务');}
        return $this->db->operationalLock(function()use($id,$jid,$actor,&$session){
            $plan=$this->review($id,$jid);
            $this->db->writeWithRetry(fn()=>$this->observe($plan,$actor));
            $mode=$plan['mode'];
            $result=['mode'=>$mode,'hostname'=>$plan['d']['hostname'],'current'=>$plan['target'],
                'temporary'=>$mode==='recover'?$plan['bootstrap']:$plan['target'],'job_id'=>$jid,'domain_id'=>$id,
                'hostname_status'=>$plan['host']['status'],'ssl_status'=>$plan['host']['ssl']['status']??'pending'];
            if($mode==='wait'){return $result;}
            $token=bin2hex(random_bytes(24));
            $session['moved_preview']=compact('id','jid','actor','token','mode')+['expires'=>time()+300,
                'signature'=>$plan['signature'],'modified'=>$plan['record']['modified_on']??null];
            return ['preview_token'=>$token]+$result;
        });
    }

    public function confirm(string $actor,array $input,array &$session):array
    {
        $grant=$session['moved_preview']??null;
        unset($session['moved_preview']);
        if(!$grant||$grant['actor']!==$actor||$grant['expires']<=time()||($input['confirm']??null)!==true
            ||count($input)!==2||!is_string($input['preview_token']??null)||!hash_equals($grant['token'],$input['preview_token'])){
            throw new AppException('恢复预览已失效，请重新核对',409,'moved_expired');
        }
        return $this->db->operationalLock(function()use($grant,$actor){
            $id=$grant['id'];$jid=$grant['jid'];$plan=null;
            try{
                $plan=$this->review($id,$jid);
                if($plan['signature']!==$grant['signature']||!isset($grant['mode'])
                    ||($plan['record']['modified_on']??null)!==$grant['modified']){self::conflict();}
                if($plan['mode']!==$grant['mode']){
                    throw new AppException('云端状态已变化，旧确认已取消，请查看最新状态',409,'moved_status_changed');
                }
            }catch(AppException $e){
                // Only a consumed, authenticated grant can produce a rejection. Never log its token or provider data.
                if($e->status===409){
                    $this->db->writeWithRetry(function()use($actor,$id,$jid,$e,$plan){
                        if($e->errorCode==='moved_status_changed'){$this->observe($plan,$actor);}
                        $this->audit->write($actor,'saas.recovery_blocked',$e->errorCode==='moved_status_changed'
                            ?$e->getMessage():'确认恢复时核验未通过，未提交恢复，请重新核对解析和资源归属',$id,$jid);
                    });
                }
                throw $e;
            }
            if($grant['expires']<=time()){throw new AppException('恢复预览已失效，请重新核对',409,'moved_expired');}
            return $this->db->transaction(function()use($id,$jid,$plan,$actor){
                $context=JobPolicy::manualRetry(JobPolicy::context($plan['j']));
                unset($context['https_recheck']);
                if($plan['mode']==='continue'){
                    self::prepareContinuation($context);
                }else{
                    unset($context['moved_watch']);
                    $context['moved_recovery']=['phase'=>'approved','binding'=>$plan['binding'],'signature'=>$plan['signature'],
                        'approved_modified'=>$plan['record']['modified_on']??null,
                        'expires'=>time()+300,'polls'=>0];
                }
                if(!$this->db->run("UPDATE jobs SET status='queued',last_error=NULL,attempts=0,checks=0,run_at=UTC_TIMESTAMP(),context_json=?
                    WHERE id=? AND domain_id=? AND status IN ('failed','needs_attention')",[Validator::json($context),$jid,$id])->rowCount()){self::conflict();}
                $this->db->run("UPDATE domains SET last_error=NULL,status=? WHERE id=?",
                    [match($plan['j']['kind']){'change'=>'changing','onboard'=>'queued',default=>'active'},$id]);
                $this->db->run("UPDATE domain_changes SET last_error=NULL WHERE domain_id=? AND job_id=? AND status='applying'",[$id,$jid]);
                $this->db->run("UPDATE dns_operations SET status='waiting_domain',attempts=0,last_error=NULL,run_at=UTC_TIMESTAMP()
                    WHERE domain_id=? AND job_id=? AND action='preferred' AND status IN ('failed','needs_attention')",[$id,$jid]);
                $this->audit->write($actor,'saas.recovery_queued',$plan['mode']==='continue'?'已确认只读复查后继续原任务':
                    '已确认恢复 SaaS 主机名 '.$plan['d']['hostname'].'，标准入口 '.$plan['bootstrap'].'，恢复目标 '.$plan['target'],$id,$jid);
                return ['domain_id'=>$id,'job_id'=>$jid];
            });
        });
    }

    /** Commit the intent and its audit together before any network write. */
    private function save(array $job,array $state,string $phase,?string $event=null,string $message='',int $delay=0):void
    {
        $this->db->writeWithRetry(function()use($job,$state,$phase,$event,$message,$delay){
            $context=JobPolicy::context($job);
            if($phase==='done'){
                unset($context['moved_recovery']);
                if($event==='recovered'&&in_array($job['kind'],['onboard','change'],true)
                    &&in_array($job['stage'],['waiting','routing','change_validation','change_origin','change_routing'],true)){
                    $context['recovered_before_routing']=true;
                }
            }else{
                $state['phase']=$phase;
                $context['moved_recovery']=$state;
            }
            $this->db->run("UPDATE jobs SET context_json=?,status=?,last_error=NULL,run_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND) WHERE id=?",
                [Validator::json($context),$delay?'waiting':'queued',$delay,$job['id']]);
            if($event){$this->audit->write('worker','saas.'.$event,$message,(int)$job['domain_id'],(int)$job['id']);}
        });
    }

    private function patch(array $plan,string $target):array
    {
        // PATCH only the content of the original ID. Never recreate a missing record.
        $client=$this->cloud->client((int)$plan['d']['dns_account_id']);
        $before=$plan['record'];
        $current=$client->request('GET',$plan['dnsPath'])['result'];
        if(ObservedDns::fingerprint([$current])!==ObservedDns::fingerprint([$before])
            ||($current['modified_on']??null)!==($before['modified_on']??null)){self::conflict();}
        $updated=$client->request('PATCH',$plan['dnsPath'],['content'=>$target])['result'];
        if(ObservedDns::fingerprint([$updated])!==ObservedDns::fingerprint([array_replace($before,['content'=>$target])])){self::conflict();}
        return $updated;
    }

    public function step(array $job):void
    {
        $state=JobPolicy::context($job)['moved_recovery'];
        $id=(int)$job['domain_id'];$jid=(int)$job['id'];
        $phase=$state['phase'];
        if($phase==='stabilizing'){
            // A resume or an early poll can reset run_at. Keep the original deadline across restarts.
            $remaining=$state['check_at']-time();
            if($remaining>0){$this->save($job,$state,$phase,delay:$remaining);return;}
        }
        $initial=$phase==='resuming'&&($state['initial_read']??false)===true;
        $plan=$this->inspect($id,$jid,$initial?null:$state);
        if($initial){
            if($plan['d']['hostname_status']!=='moved'){self::conflict();}
            $state=['binding'=>$plan['binding'],'signature'=>$plan['signature'],'polls'=>0];
        }
        ['host'=>$host,'record'=>$record,'bootstrap'=>$bootstrap,'target'=>$target]=$plan;
        $mode=self::mode($host);
        $ready=$mode==='continue';
        if(in_array($phase,['approved','resuming','stabilizing'],true)&&$mode==='wait'){
            // The original target is still in place. Never switch it to recover a pending hostname.
            $this->db->writeWithRetry(function()use($plan,$id,$jid){
                $context=JobPolicy::context($plan['j']);
                unset($context['moved_recovery']);
                $plan['j']['context_json']=Validator::json($context);
                $this->db->run("UPDATE jobs SET status='needs_attention' WHERE id=?",[$jid]);
                if(in_array($plan['j']['kind'],['change','onboard'],true)){
                    $this->db->run("UPDATE domains SET status=? WHERE id=?",[$plan['j']['kind']==='change'?'active':'needs_attention',$id]);
                }
                $this->observe($plan,'worker');
            });
            return;
        }
        if($phase==='resuming'){
            self::detect($this->db,$plan['d'],$job,$host);
            $this->scheduleCheck($job,$state,$host,$record);
            return;
        }
        if($phase==='stabilizing'){
            self::detect($this->db,$plan['d'],$job,$host);
            $this->finish($job,$state,$host);
            return;
        }
        if($phase==='verify'){++$state['polls'];}
        $expired=$state['expires']<=time()||$state['polls']>=self::LIMIT;
        if($phase==='approved'){
            if($expired){throw new AppException('恢复预览已失效，请重新核对',409,'moved_expired');}
            if($ready){$this->scheduleCheck($job,$state,$host,$record);return;}
            if($host['status']!=='moved'){self::conflict();}
            if($bootstrap!==$target){
                $this->save($job,$state,'switching','bootstrap_planned','临时指向已核对的标准入口 '.$bootstrap);
                $temporary=$this->patch($plan,$bootstrap);
                $state['temporary_modified']=$temporary['modified_on']??null;
            }
            $this->save($job,$state,'refresh','bootstrap_ready','已核对标准入口，准备重新验证主机名',$bootstrap===$target?0:30);
            return;
        }
        if($phase==='switching'){
            // A crash or lost response makes the previous write ambiguous. Reconcile by ID, never repeat it.
            if($record['content']!==$bootstrap){
                $this->save($job,$state,'done','recovery_stopped','未确认临时切换，已保留原解析');
                throw new AppException('未确认临时切换，请重新预览',409,'moved_unconfirmed');
            }
            $state['temporary_modified']=$record['modified_on']??null;
            $this->save($job,$state,'refresh','bootstrap_ready','已读回确认临时标准入口',30);
            return;
        }
        if($phase==='returning'){
            if($record['content']!==$target){
                // One bounded recovery of a lost return intent, only while the exact temporary record remains.
                if(!empty($state['return_retried'])){self::conflict();}
                $state['return_retried']=true;
                $this->save($job,$state,'returning','return_retry','已核对临时记录，再次请求恢复原目标');
                $this->patch($plan,$target);
                return;
            }
            if(!empty($state['timeout'])||!$ready){
                $this->save($job,$state,'done','recovery_timeout','已核对原 CNAME，主机名或证书未就绪');
                throw new AppException('已恢复原 CNAME，SaaS 验证未通过，请在 Cloudflare 核对',409,'moved_timeout');
            }
            $this->scheduleCheck($job,$state,$host,$record);
            return;
        }
        if(!in_array($phase,['refresh','verify'],true)||$record['content']!==$bootstrap){self::conflict();}
        if($ready||$expired){
            $state['timeout']=!$ready;
            $this->save($job,$state,'returning','return_planned','重新核对并恢复原 CNAME 目标 '.$target);
            if($bootstrap!==$target){$this->patch($plan,$target);}
            return;
        }
        if($phase==='refresh'&&$host['status']!=='active'){
            $client=$this->cloud->client((int)$plan['config']['profile']['account_id']);
            $current=$client->request('GET',$plan['path'])['result'];
            self::assertIdentity($plan['d'],$current);
            if(($current['status']??'')==='active'){return;}
            if(($current['custom_origin_server']??'')!==$plan['server']||!empty($current['custom_origin_sni'])
                ||!in_array($current['status']??'',['pending','moved','pending_validation'],true)){self::conflict();}
            // Persist first. Even a lost response must not cause another validation PATCH.
            $this->save($job,$state,'verify','recheck_requested','已登记一次主机名重新验证请求，后续只读复查',15);
            try{
                $client->request('PATCH',$plan['path'],['custom_origin_server'=>$plan['server']]);
            }catch(AppException $e){
                // Even on a rejected or ambiguous PATCH, keep the bounded readback and return path.
                $this->audit->write('worker','saas.recheck_error','重新验证请求未确认，保留只读复查：'.$e->errorCode,$id,$jid);
            }
            return;
        }
        $this->save($job,$state,'verify',delay:30);
    }

    private function recordActive(array $job,array $host):void
    {
        // A previous read may have timed out. Its audit and last_failure remain available.
        $this->db->run("UPDATE domains SET remote_json=?,hostname_status='active',ssl_status='active',last_error=NULL WHERE id=?",
            [Validator::json($host),$job['domain_id']]);
    }

    private function scheduleCheck(array $job,array $state,array $host,array $record):void
    {
        // The first active response can precede Cloudflare's check of the restored CNAME.
        $state['check_at']=(int)ceil(microtime(true))+self::STABILITY_SECONDS;
        $state['returned_modified']=$record['modified_on']??null;
        $this->db->writeWithRetry(function()use($job,$state,$host){
            $this->recordActive($job,$host);
            $this->save($job,$state,'stabilizing','recheck_scheduled','原解析已核对，等待 120 秒后只读复查主机名和证书',$state['check_at']-time());
        });
    }

    private function finish(array $job,array $state,array $remote):void
    {
        $this->db->writeWithRetry(function()use($job,$state,$remote){
            $this->recordActive($job,$remote);
            $this->save($job,$state,'done','recovered','主机名和证书已恢复，原解析已核对，继续原任务');
        });
    }
}
