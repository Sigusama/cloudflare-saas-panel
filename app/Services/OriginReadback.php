<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{AppException,Database,Validator};

/** One PATCH per authorized intent. A stale GET is never permission to repeat it. */
final class OriginReadback
{
    public const DELAYS=[2,5,10];

    public function __construct(private Database $db,private Cloud $cloud) {}

    public static function binding(array $domain,array $change,array $profile,array $from,array $to):string
    {
        $path='/zones/'.$profile['zone_id'].'/custom_hostnames/'.$domain['cf_hostname_id'];
        return hash('sha256',Validator::json([(int)$change['id'],$domain['hostname'],(int)$profile['account_id'],$path,$from,$to]));
    }

    private static function conflict():never
    {
        throw new AppException('回源或 SNI 与确认内容不符，已停止写入，请核对云端配置',409,'dns_external_change');
    }

    private function save(array $job,array $state,?array $expected):void
    {
        $row=$this->db->one('SELECT stage,status,context_json FROM jobs WHERE id=? FOR UPDATE',[$job['id']]);
        if(!$row||$row['stage']!==$job['stage']||!in_array($row['status'],['queued','waiting'],true)){
            self::conflict();
        }
        $context=JobPolicy::context($row);
        // Never advance a stale copy of the journal or repeat its audit event.
        if(($context['origin_readback']??null)!==$expected){self::conflict();}
        $context['origin_readback']=$state;
        $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($context),$job['id']]);
    }

    private function log(array $job,string $event,string $message):void
    {
        $direction=$job['stage']==='change_restore'?'恢复旧回源':'切换回源';
        (new Audit($this->db))->write('worker',$event,$direction.' · '.$message,(int)$job['domain_id'],(int)$job['id']);
    }

    /** Called with the Worker lock held, after the deadline and before any provider checks. */
    public function beginCheck(array $job):array
    {
        $context=JobPolicy::context($job);
        $previous=$context['origin_readback']??null;
        if(!$previous||$previous['stage']!==$job['stage']||$previous['confirmed']){return $job;}
        $state=$previous;
        $phase=$previous['in_flight']??null;
        // The caller holds the approval in memory for this step only. Consume it
        // before network I/O. A replacement Worker can only resume readback.
        unset($state['rewrite']);
        $state['in_flight']='readback_unfinished';
        if($phase!==null){
            $state['recovery']=['count'=>($previous['recovery']['count']??0)+1,'at'=>gmdate('c'),'reason'=>$phase,
                'stage'=>$job['stage']];
        }
        $this->db->writeWithRetry(function()use($job,$state,$previous,$phase){
            $this->save($job,$state,$previous);
            if($phase===null){return;}
            $why=match($phase){
                'write_unconfirmed'=>'未保存成功回执，写入结果待核验',
                'receipt_unverified'=>'已收到成功回执，首次核验未完成',
                default=>'上次只读核验未完成',
            };
            $r=$state['recovery'];
            $this->log($job,'change.origin_recovery','Worker 第 '.$r['count'].' 次中断恢复 · '.$why.' · '.$r['at'].' · 仅只读核验');
        });
        $context['origin_readback']=$state;
        $job['context_json']=Validator::json($context);
        return $job;
    }

    private function receipt(array $job,array $previous,bool $acknowledged):array
    {
        $state=$previous;
        $state['in_flight']=$acknowledged?'receipt_unverified':'readback_unfinished';
        if($acknowledged){$state['receipt_at']=gmdate('c');}
        $this->db->writeWithRetry(function()use($job,$state,$previous,$acknowledged){
            $this->save($job,$state,$previous);
            if($acknowledged){
                $this->log($job,'change.origin_receipt','已收到 Cloudflare 写入成功回执，待核验回源和 SNI');
            }else{
                $this->log($job,'change.origin_unconfirmed','未取得可核实的回执，写入结果待核验');
            }
        });
        return $state;
    }

    private function defer(array $job,int $due):void
    {
        $this->db->run("UPDATE jobs SET status='waiting',run_at=? WHERE id=? AND stage=? AND status IN ('queued','waiting')",
            [gmdate('Y-m-d H:i:s',(int)ceil($due/1000)),$job['id'],$job['stage']]);
    }

    /** A resume can bring run_at forward. Never shorten an already scheduled delay. */
    public function early(array $job):bool
    {
        $state=JobPolicy::context($job)['origin_readback']??null;
        if(!$state||$state['stage']!==$job['stage']||$state['due_ms']<=microtime(true)*1000){return false;}
        $this->defer($job,$state['due_ms']);
        return true;
    }

    private function wait(array $job,array $state,?AppException $error=null):bool
    {
        $index=$state['scheduled'];
        if(!isset(self::DELAYS[$index])){
            throw new AppException('回源只读复核已达上限，请核对 Cloudflare 后手动重试，不会再次写入回源',409,'origin_unconfirmed');
        }
        $delay=max(self::DELAYS[$index],$error?->retryAfter??0);
        $previous=$state;
        unset($state['in_flight']);
        $state['scheduled']++;
        $state['due_ms']=(int)ceil(microtime(true)*1000)+1000*$delay;
        $this->db->writeWithRetry(function()use($job,$state,$delay,$error,$previous){
            $this->save($job,$state,$previous);
            $this->defer($job,$state['due_ms']);
            $reason=$error?'读取暂时失败':'仍为写入前的值';
            (new Audit($this->db))->write('worker','change.origin_recheck',
                $job['stage'].' · '.$reason.'，'.$delay.' 秒后只读复核回源和 SNI（'.$state['scheduled'].'/'.count(self::DELAYS).'）',
                (int)$job['domain_id'],(int)$job['id']);
        });
        return false;
    }

    /** Only called for an actual change of origin. A true result authorizes the next step. */
    public function apply(array $domain,array $job,array $change,array $profile,array $from,array $to,?array $rewrite=null):bool
    {
        $restore=$job['stage']==='change_restore';
        $client=$this->cloud->client((int)$profile['account_id']);
        $path='/zones/'.$profile['zone_id'].'/custom_hostnames/'.$domain['cf_hostname_id'];
        $binding=self::binding($domain,$change,$profile,$from,$to);
        $previous=JobPolicy::context($job)['origin_readback']??null;
        $state=$previous;
        if($state&&$state['stage']!==$job['stage']){
            // Automatic rollback continues in the forward job, with a separate budget.
            if(!$restore||!$state['confirmed']){self::conflict();}
            $state=null;
        }
        if($state&&$state['binding']!==$binding){self::conflict();}
        $read=function()use($client,$path,$domain,$job,$restore,$from,$to){
            try{$remote=$client->request('GET',$path)['result'];}
            catch(AppException $e){if($e->status===404){self::conflict();}throw $e;}
            SaasGuard::verify($domain,$remote,$from,$to);
            if(!$restore){MovedRecovery::detect($this->db,$domain,$job,$remote);}
            return $remote;
        };
        if($rewrite!==null){
            if($restore||!$state||$state['confirmed']||empty($state['intent_at'])||empty($rewrite['remote'])){self::conflict();}
            $verify=function()use($rewrite,$domain,$read,$from,$to){
                $version=OriginReview::remoteVersion($domain,$read(),$from,$to);
                if($version!==$rewrite['remote']||($rewrite['expires']??0)<=time()){
                    throw new AppException('回源写入授权已失效，请重新核对',409,'origin_review_changed');
                }
            };
            $verify();
        }
        if(!$state||$rewrite!==null){
            // Jobs from before beta.67 have no marker. Treat ambiguous writes as sent.
            $failure=JobPolicy::context($job)['restore_failure']??[];
            $legacy=$rewrite===null&&($restore
                ? (($failure['message']??'')==='旧回源尚未恢复，稍后重试'||($failure['code']??'')==='cloudflare_network')
                : !empty($change['remote_write_planned']));
            $state=['stage'=>$job['stage'],'binding'=>$binding,'scheduled'=>0,'due_ms'=>0,'confirmed'=>false];
            // An automatic rollback is a new write, but recovery totals belong to the job.
            if(isset($previous['recovery'])){$state['recovery']=$previous['recovery'];}
            if(!$legacy&&$rewrite===null){
                $remote=$read();
                if(SaasGuard::fields($remote)===$to){
                    if(!$restore){self::conflict();}
                    // Already restored externally. Never issue an inverse PATCH if
                    // another step fails and the origin changes again before retry.
                    $state['confirmed']=true;
                    $this->db->writeWithRetry(fn()=>$this->save($job,$state,$previous));
                    return true;
                }
            }
            $state['in_flight']=$legacy?'readback_unfinished':'write_unconfirmed';
            if(!$legacy){$state['intent_at']=gmdate('c');}
            $this->db->writeWithRetry(function()use($job,$state,$restore,$change,$to,$previous,$legacy){
                $this->save($job,$state,$previous);
                if(!$restore){
                    $this->db->run('UPDATE domain_changes SET remote_after_json=?,remote_write_planned=1 WHERE id=?',
                        [Validator::json($to),$change['id']]);
                }
                if(!$legacy){$this->log($job,'change.origin_intent','已记录写入意图，等待 Cloudflare 回执');}
            });
            if(!$legacy){
                $body=['custom_origin_server'=>$to['custom_origin_server']];
                if($from['custom_origin_sni']!==$to['custom_origin_sni']){$body['custom_origin_sni']=$to['custom_origin_sni'];}
                // An external edit during the local intent commit must also stop the PATCH.
                if($rewrite!==null){$verify();}
                $response=null;
                try{$response=$client->request('PATCH',$path,$body);}
                catch(AppException $e){
                    // The response can be lost after Cloudflare accepted the request.
                    $state=$this->receipt($job,$state,false);
                    if($e->status<500){throw $e;}
                    if($e->retryAfter){return $this->wait($job,$state,$e);}
                }
                if($response!==null){
                    $result=$response['result']??null;
                    $ack=($response['success']??false)===true&&is_array($result)
                        &&($result['id']??null)===$domain['cf_hostname_id']&&($result['hostname']??null)===$domain['hostname']
                        &&is_string($result['custom_origin_server']??'')&&is_string($result['custom_origin_sni']??'')
                        &&SaasGuard::fields($result)===$to;
                    $state=$this->receipt($job,$state,$ack);
                }
            }
        }
        try{$remote=$read();}
        catch(AppException $e){
            if($e->status<500||$state['confirmed']){throw $e;}
            return $this->wait($job,$state,$e);
        }
        if(SaasGuard::fields($remote)!==$to){
            if($state['confirmed']){self::conflict();}
            return $this->wait($job,$state);
        }
        if(!$state['confirmed']){
            $previous=$state;
            unset($state['in_flight']);
            $state['confirmed']=true;$state['due_ms']=0;
            $this->db->writeWithRetry(function()use($domain,$job,$state,$remote,$restore,$previous){
                $this->save($job,$state,$previous);
                $this->db->run('UPDATE domains SET remote_json=?,hostname_status=?,ssl_status=? WHERE id=?',
                    [Validator::json($remote),$remote['status']??'pending',$remote['ssl']['status']??'pending',$domain['id']]);
                (new Audit($this->db))->write('worker',$restore?'change.origin_restored':'change.origin_confirmed',
                    $restore?'旧回源已恢复':'新回源及 SNI 已核对',(int)$domain['id'],(int)$job['id']);
            });
        }
        return true;
    }
}
