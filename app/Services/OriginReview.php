<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{AppException,Database,Validator};

/** A stopped forward switch can be closed locally or authorized for one more attempt. */
final class OriginReview
{
    private const TTL=300;
    private Audit $audit;

    public function __construct(private Database $db,private Cloud $cloud)
    {
        $this->audit=new Audit($db);
    }

    public static function eligible(array $job):bool
    {
        $ctx=JobPolicy::context($job);
        $state=$ctx['origin_readback']??null;
        return ($job['kind']??null)==='change'&&($job['stage']??null)==='change_origin'&&in_array($job['status']??null,JobPolicy::FAILED,true)
            &&($state['stage']??null)==='change_origin'&&($state['confirmed']??true)===false
            &&!empty($state['intent_at'])&&!empty($state['binding'])&&empty($state['in_flight'])
            &&empty($state['rewrite'])&&empty($state['abandoned_at'])&&empty($ctx['moved_recovery'])&&empty($ctx['moved_watch']);
    }

    private static function changed():never
    {
        throw new AppException('回源变更依据已失效，请刷新详情后重新核对',409,'origin_review_changed');
    }

    /** Do not derive the trusted before image from a new observation. */
    public static function remoteVersion(array $domain,array $remote,array $before,array $after):string
    {
        SaasGuard::verify($domain,$remote,$before,$after);
        if(SaasGuard::fields($remote)===$after){
            throw new AppException('云端已是目标回源和 SNI，请普通重试以只读核验',409,'origin_already_applied');
        }
        if(($remote['status']??null)!=='active'){self::changed();}
        return hash('sha256',Validator::json([$remote['id'],$remote['hostname'],$before,
            $remote['created_at']??null,$remote['modified_on']??null,$remote['updated_at']??null]));
    }

    public static function checkTarget(Database $db,array $domain,array $job,array $target):void
    {
        $ctx=JobPolicy::context($job);
        $config=new DomainConfig($db);
        $config->assertAvailable($target,(int)$domain['dns_account_id']);
        (new EntryAlias($db))->assertRoutingVersion((int)$target['entry']['id'],$ctx['entry_version']??null);
        $live=$config->capture($domain,(int)$target['entry']['id'],(int)$target['origin']['id'],$target['check']);
        if(!DomainConfig::equivalent($target,$live)){self::changed();}
    }

    /** Only fields that must remain invariant while queuing the same task. */
    public static function planKey(array $domain,array $job,array $change):string
    {
        return hash('sha256',Validator::json([(int)$domain['id'],$domain['hostname'],$domain['cf_hostname_id'],
            $domain['config_version'],$domain['dns_account_id'],$domain['dns_zone_id'],$domain['applied_config'],
            (int)$job['id'],$job['kind'],$job['stage'],(int)$change['id'],$change['from_config'],$change['to_config'],
            $change['remote_before_json'],$change['remote_after_json'],$change['baseline_dns_json']]));
    }

    private function local(int $id,int $jid,string $action):array
    {
        $d=$this->db->one('SELECT * FROM domains WHERE id=? AND deleted_at IS NULL',[$id]);
        $j=$this->db->one('SELECT * FROM jobs WHERE domain_id=? ORDER BY id DESC LIMIT 1',[$id]);
        if(!$d||!$j||(int)$j['id']!==$jid||!self::eligible($j)||$d['status']!=='active'||!$d['cf_hostname_id']
            ||$d['hostname_status']==='moved'||!$d['applied_config']){self::changed();}
        $ctx=JobPolicy::context($j);
        $change=$this->db->one("SELECT * FROM domain_changes WHERE domain_id=? AND job_id=? AND id=? AND status='applying' AND remote_write_planned=1",
            [$id,$jid,$ctx['change_id']??0]);
        if(!$change||($ctx['source_config_version']??null)!==(int)$d['config_version']
            ||$this->db->value("SELECT id FROM dns_changes WHERE domain_id=? AND state='planned' LIMIT 1",[$id])){self::changed();}
        $from=json_decode($change['from_config'],true);
        $to=json_decode($change['to_config'],true);
        $before=json_decode($change['remote_before_json']??'null',true);
        $after=json_decode($change['remote_after_json']??'null',true);
        $baseline=json_decode($change['baseline_dns_json']??'null',true);
        if(!is_array($before)||!is_array($after)||!is_array($baseline)||!DnsMode::preferred($to)
            ||!DomainConfig::equivalent($from,json_decode($d['applied_config'],true))
            ||$before!==SaasGuard::expected($this->db,$d,$from)||$after!==DomainChange::desiredOrigin($to,$before)
            ||$before===$after||$ctx['origin_readback']['binding']!==OriginReadback::binding($d,$change,$to['profile'],$before,$after)){
            self::changed();
        }
        if($action==='rewrite'){self::checkTarget($this->db,$d,$j,$to);}
        $last=$this->db->value('SELECT MAX(id) FROM audit_logs WHERE job_id=?',[$jid]);
        $signature=hash('sha256',Validator::json([$action,$d['hostname'],$d['cf_hostname_id'],$d['config_version'],
            $d['dns_account_id'],$d['dns_zone_id'],$d['applied_config'],$change,$j,$last]));
        return compact('d','j','change','to','before','after','baseline','signature');
    }

    private function review(int $id,int $jid,string $action):array
    {
        $plan=$this->local($id,$jid,$action);
        ['d'=>$d,'j'=>$job,'to'=>$to,'before'=>$before,'after'=>$after]=$plan;
        $records=$this->cloud->dns((int)$d['dns_account_id'])->records($d['dns_zone_id'],$d['hostname']);
        (new DnsChanges($this->db,$this->audit))->assertRoutingBaseline($job,$plan['baseline'],$records);
        if($action==='rewrite'){
            (new EntryAlias($this->db))->verify($to,$this->cloud);
            (new ManagedOrigin($this->db))->verify($d,$to,$this->cloud);
        }
        $profile=$to['profile'];
        $client=$this->cloud->client((int)$profile['account_id']);
        $path='/zones/'.$profile['zone_id'].'/custom_hostnames';
        $matches=$client->pages($path,['hostname'=>$d['hostname']]);
        if(count($matches)!==1){self::changed();}
        SaasGuard::verify($d,$matches[0],$before,$after);
        $remote=$client->request('GET',$path.'/'.$d['cf_hostname_id'])['result'];
        $plan['remote']=self::remoteVersion($d,$remote,$before,$after);
        if(SaasGuard::fields($matches[0])!==$before){self::changed();}
        return $plan;
    }

    public function preview(string $actor,array $input,array &$session):array
    {
        unset($session['origin_review']);
        $id=$input['domain_id']??null;$jid=$input['job_id']??null;$action=$input['action']??null;
        if(!is_int($id)||!is_int($jid)||$id<1||$jid<1||count($input)!==3||!in_array($action,['rewrite','abandon'],true)){
            throw new AppException('请选择域名、任务和回源操作');
        }
        return $this->db->operationalLock(function()use($actor,$id,$jid,$action,&$session){
            $p=$this->review($id,$jid,$action);
            $token=bin2hex(random_bytes(24));
            $session['origin_review']=compact('actor','id','jid','action','token')+[
                'signature'=>$p['signature'],'remote'=>$p['remote'],'expires'=>time()+self::TTL];
            return ['domain_id'=>$id,'job_id'=>$jid,'action'=>$action,'hostname'=>$p['d']['hostname'],
                'current'=>$p['before'],'target'=>$p['after'],'preview_token'=>$token];
        });
    }

    public function confirm(string $actor,array $input,array &$session):array
    {
        $grant=$session['origin_review']??null;
        unset($session['origin_review']);
        if(!$grant||$grant['actor']!==$actor||$grant['expires']<=time()||count($input)!==3
            ||($input['action']??null)!==$grant['action']||($input['confirm']??null)!==true
            ||!is_string($input['preview_token']??null)||!hash_equals($grant['token'],$input['preview_token'])){
            throw new AppException('回源预览已失效，请重新核对',409,'origin_review_expired');
        }
        return $this->db->operationalLock(function()use($actor,$grant){
            ['id'=>$id,'jid'=>$jid,'action'=>$action]=$grant;
            try{
                $p=$this->review($id,$jid,$action);
                if($grant['signature']!==$p['signature']||$grant['remote']!==$p['remote']){self::changed();}
                return $this->db->transaction(function()use($actor,$grant,$id,$jid,$action){
                    $this->db->one('SELECT id FROM domains WHERE id=? FOR UPDATE',[$id]);
                    $p=$this->local($id,$jid,$action);
                    if($grant['expires']<=time()||$grant['signature']!==$p['signature']){self::changed();}
                    $ctx=JobPolicy::context($p['j']);
                    if($action==='abandon'){
                        $ctx['origin_readback']['abandoned_at']=gmdate('c');
                        $this->db->run("UPDATE jobs SET status='cancelled',last_error=NULL,context_json=? WHERE id=?",[Validator::json($ctx),$jid]);
                        $this->db->run("UPDATE domain_changes SET status='abandoned',last_error=NULL WHERE id=?",[$p['change']['id']]);
                        $this->db->run("UPDATE domains SET last_error=NULL WHERE id=?",[$id]);
                        $this->db->run("UPDATE dns_operations SET status='cancelled',last_error=NULL WHERE domain_id=? AND job_id=? AND action='preferred'
                            AND status IN ('waiting_domain','failed','needs_attention')",[$id,$jid]);
                        $this->audit->write($actor,'change.origin_abandoned','已核对原回源和 SNI，放弃本次变更，保留现有云端资源',$id,$jid);
                    }else{
                        unset($ctx['retry_series'],$ctx['validation_deadline']);
                        $ctx['origin_readback']['rewrite']=['remote'=>$grant['remote'],'expires'=>$grant['expires'],
                            'plan'=>self::planKey($p['d'],$p['j'],$p['change'])];
                        $this->db->run("UPDATE jobs SET status='queued',attempts=0,checks=0,run_at=UTC_TIMESTAMP(),last_error=NULL,context_json=? WHERE id=?",[Validator::json($ctx),$jid]);
                        $this->db->run('UPDATE domain_changes SET last_error=NULL WHERE id=?',[$p['change']['id']]);
                        $this->db->run("UPDATE domains SET status='changing',last_error=NULL WHERE id=?",[$id]);
                        DnsOperations::followDomain($this->db,$id,$jid,$actor);
                        $this->audit->write($actor,'change.origin_reauthorized','已核对原回源和 SNI，授权 Worker 再写入一次',$id,$jid);
                    }
                    return ['domain_id'=>$id,'job_id'=>$jid,'action'=>$action];
                });
            }catch(AppException $e){
                if($e->status===409){
                    $this->audit->write($actor,'change.origin_blocked','回源操作核对未通过，未提交变更',$id,$jid);
                }
                throw $e;
            }
        });
    }
}
