<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{AppException,Database,Validator};

/** One origin PATCH per direction. A stale GET is not permission to repeat it. */
final class OriginReadback
{
    public const DELAYS=[2,5,10];

    public function __construct(private Database $db,private Cloud $cloud) {}

    private static function conflict():never
    {
        throw new AppException('回源或 SNI 与确认内容不符，已停止写入，请核对云端配置',409,'dns_external_change');
    }

    private function save(array $job,array $state):void
    {
        $row=$this->db->one('SELECT stage,status,context_json FROM jobs WHERE id=? FOR UPDATE',[$job['id']]);
        if(!$row||$row['stage']!==$job['stage']||!in_array($row['status'],['queued','waiting'],true)){
            self::conflict();
        }
        $context=JobPolicy::context($row);
        $context['origin_readback']=$state;
        $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($context),$job['id']]);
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
        $state['scheduled']++;
        $state['due_ms']=(int)ceil(microtime(true)*1000)+1000*$delay;
        $this->db->writeWithRetry(function()use($job,$state,$delay,$error){
            $this->save($job,$state);
            $this->defer($job,$state['due_ms']);
            $reason=$error?'读取暂时失败':'仍为写入前的值';
            (new Audit($this->db))->write('worker','change.origin_recheck',
                $job['stage'].' · '.$reason.'，'.$delay.' 秒后只读复核回源和 SNI（'.$state['scheduled'].'/'.count(self::DELAYS).'）',
                (int)$job['domain_id'],(int)$job['id']);
        });
        return false;
    }

    /** Only called for an actual change of origin. A true result authorizes the next step. */
    public function apply(array $domain,array $job,array $change,array $profile,array $from,array $to):bool
    {
        $restore=$job['stage']==='change_restore';
        $client=$this->cloud->client((int)$profile['account_id']);
        $path='/zones/'.$profile['zone_id'].'/custom_hostnames/'.$domain['cf_hostname_id'];
        $binding=hash('sha256',Validator::json([(int)$change['id'],$domain['hostname'],(int)$profile['account_id'],$path,$from,$to]));
        $state=JobPolicy::context($job)['origin_readback']??null;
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
        if(!$state){
            // Jobs from before beta.67 have no marker. Treat ambiguous writes as sent.
            $failure=JobPolicy::context($job)['restore_failure']??[];
            $legacy=$restore
                ? (($failure['message']??'')==='旧回源尚未恢复，稍后重试'||($failure['code']??'')==='cloudflare_network')
                : !empty($change['remote_write_planned']);
            $state=['stage'=>$job['stage'],'binding'=>$binding,'scheduled'=>0,'due_ms'=>0,'confirmed'=>false];
            if(!$legacy){
                $remote=$read();
                if(SaasGuard::fields($remote)===$to){
                    if(!$restore){self::conflict();}
                    // Already restored externally. Never issue an inverse PATCH if
                    // another step fails and the origin changes again before retry.
                    $state['confirmed']=true;
                    $this->db->writeWithRetry(fn()=>$this->save($job,$state));
                    return true;
                }
            }
            $this->db->writeWithRetry(function()use($job,$state,$restore,$change,$to){
                $this->save($job,$state);
                if(!$restore){
                    $this->db->run('UPDATE domain_changes SET remote_after_json=?,remote_write_planned=1 WHERE id=?',
                        [Validator::json($to),$change['id']]);
                }
            });
            if(!$legacy){
                $body=['custom_origin_server'=>$to['custom_origin_server']];
                if($from['custom_origin_sni']!==$to['custom_origin_sni']){$body['custom_origin_sni']=$to['custom_origin_sni'];}
                try{$client->request('PATCH',$path,$body);}
                catch(AppException $e){
                    // The response can be lost after Cloudflare accepted the request.
                    if($e->status<500){throw $e;}
                    if($e->retryAfter){return $this->wait($job,$state,$e);}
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
            $state['confirmed']=true;$state['due_ms']=0;
            $this->db->writeWithRetry(function()use($domain,$job,$state,$remote,$restore){
                $this->save($job,$state);
                $this->db->run('UPDATE domains SET remote_json=?,hostname_status=?,ssl_status=? WHERE id=?',
                    [Validator::json($remote),$remote['status']??'pending',$remote['ssl']['status']??'pending',$domain['id']]);
                (new Audit($this->db))->write('worker',$restore?'change.origin_restored':'change.origin_confirmed',
                    $restore?'旧回源已恢复':'新回源及 SNI 已核对',(int)$domain['id'],(int)$job['id']);
            });
        }
        return true;
    }
}
