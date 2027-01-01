<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Cloudflare\CloudflareClient;
use Panel\Jobs\Worker;
use Panel\Services\{BulkRecords,Diagnostics,DnsOperations,JobPolicy,ObservedDns,ZoneDns};

(function()use($db,$cloud,$configs,$service,&$clients){
    $db->run('UPDATE domains SET next_check_at=NULL');
    $fake=new FakeCloudflare('restore57','restore57.test');
    $fake->ready=true;
    $fake->fallbackOrigin=['origin'=>'origin.restore57.test','status'=>'active'];
    // Use the real client up to the HTTP boundary. FakeCloudflare alone would
    // accept an empty array where the provider requires a JSON object.
    $client=new class($fake) extends CloudflareClient {
        public bool $rejectRestore=false;
        public array $wire=[];
        public function __construct(private FakeCloudflare $fake){parent::__construct('test-only');}
        protected function send(string $method,string $url,array $headers,?array $body):array
        {
            $path=substr(parse_url($url,PHP_URL_PATH),strlen('/client/v4'));
            parse_str(parse_url($url,PHP_URL_QUERY)??'',$query);
            $json=json_encode($body,JSON_THROW_ON_ERROR);
            if($body!==null){
                $record=json_decode($json);
                $this->wire[]=$record;
                if(str_contains($path,'/dns_records')&&isset($record->settings)&&
                    (!is_object($record->settings)||($this->rejectRestore&&$method==='POST'&&($record->type??'')==='A'))){
                    return ['{"success":false,"errors":[{"code":9207,"message":"Request body is invalid."}]}',422,0,null];
                }
            }
            $result=$this->fake->request($method,$path,json_decode($json,true),$query);
            return [json_encode($result,JSON_THROW_ON_ERROR),200,0,null];
        }
    };
    $path='/zones/'.$fake->zone.'/dns_records';
    $payload=['type'=>'A','name'=>'wire.restore57.test','content'=>'192.0.2.57','settings'=>[],'tags'=>[]];
    $wireId=$client->request('POST',$path,$payload)['result']['id'];
    $client->request('PUT',$path.'/'.$wireId,['settings'=>['ipv4_only'=>false]]+$payload);
    $client->request('PATCH',$path.'/'.$wireId,['settings'=>[],'tags'=>[],'data'=>[]]);
    [$create,$put,$patch]=$client->wire;
    check($create->settings==(object)[]&&$create->tags===[]&&$payload['settings']===[]
        &&$put->settings->ipv4_only===false&&$patch->data==(object)[]&&$patch->settings==(object)[]&&$patch->tags===[],
        'DNS writes encode empty objects without changing arrays, snapshots or populated settings');
    unset($fake->records[$wireId]);

    $account=$configs->save('accounts',['name'=>'Restore 57','token'=>str_repeat('r',40)],'test');
    $clients[$account]=$client;$configs->sync($account);
    $zone=(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$account]);
    $profile=$configs->save('profiles',['name'=>'Restore','account_id'=>$account,'zone_id'=>$fake->zone,
        'fallback_origin'=>'origin.restore57.test'],'test');
    $entry=$configs->save('entries',['name'=>'Restore target','kind'=>'cname','targets'=>['edge.restore57.test']],'test');
    $probe=new class extends Diagnostics {
        protected function resolve(string $target):array{return ['192.0.2.57'];}
        protected function transfer(string $hostname,string $ip,array $options,bool $retry):array{
            return ['ok'=>false,'http_status'=>0,'curl_errno'=>28,'connect_ms'=>0,'tls_ms'=>0,
                'headers_complete'=>false,'ttfb_ms'=>6014.64,'total_ms'=>6014.64,'too_large'=>false,'keyword_matched'=>null];
        }
    };
    $worker=new Worker($db,$cloud,$probe);
    $bulk=new BulkRecords($db,$cloud);$ops=new DnsOperations($db,$cloud);
    $audit=fn()=>$db->all('SELECT * FROM audit_logs ORDER BY id');
    $job=fn($id)=>$db->one('SELECT * FROM jobs WHERE id=?',[$id]);
    $parentTick=function($id)use($db,$worker){
        $db->run('UPDATE dns_operations SET run_at=UTC_TIMESTAMP() WHERE id=?',[$id]);
        $worker->once();
    };
    foreach(['normal','retry','legacy'] as $scenario){
        $name=$scenario.'.restore57.test';
        $record=['name'=>$name,'id'=>'old-'.$scenario,'comment'=>'preserve','ttl'=>60,'proxied'=>false]+$payload;
        $fake->records[$record['id']]=$record;
        (new ZoneDns($db))->store($zone,array_values($fake->records));
        $in=['action'=>'set_mode','dns_mode'=>'preferred','entry_id'=>$entry,'profile_id'=>$profile,
            'records'=>[['id'=>'cf:'.$record['id'],'expected_fingerprint'=>ObservedDns::fingerprint([$record])]]];
        $item=$bulk->execute($zone,$in,'test')['items'][0];
        $submitted=$bulk->execute($zone,['preview'=>false,'records'=>[$item]]+$in,'test')['items'][0];
        $oid=$submitted['operation_id'];
        $parentTick($oid);$parentTick($oid);
        $op=$ops->detail($oid);$id=(int)$op['domain_id'];$jid=(int)$op['job_id'];
        $db->run('UPDATE dns_operations SET run_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 60 SECOND) WHERE id=?',[$oid]);
        $events=fn($event)=>(int)$db->value('SELECT COUNT(*) FROM audit_logs WHERE job_id=? AND event=?',[$jid,$event]);
        for($i=0;$i<8&&$job($jid)['status']==='queued';$i++){tick($worker,$db);}
        $j=$job($jid);$ctx=JobPolicy::context($j);
        check($j['stage']==='change_diagnose'&&$j['status']==='waiting'&&$ctx['https_recheck']
            &&$ctx['last_failure']['code']==='change_https_retry'&&count($ctx['https_attempts'])===2,
            'connection timeout schedules one later recheck '.$scenario);
        tick($worker,$db);
        $j=$job($jid);$ctx=JobPolicy::context($j);
        $cause=$ctx['change_failure'];
        check($j['stage']==='change_restore'&&$cause['code']==='change_diagnostic_failed'
            &&$cause['message']==='连接入口超时'&&count($ctx['https_attempts'])===4
            &&$ctx['last_https_failure']['phase']==='connect'&&$events('change.auto_restore')===1,
            'second unsuccessful probe captures original cause once '.$scenario);
        $history=$audit();
        if($scenario!=='normal'){
            $client->rejectRestore=true;
            tick($worker,$db);$parentTick($oid);
            $progress=$service->detail($id)['jobs'][0]['progress'];
            check($job($jid)['status']==='needs_attention'&&$progress['change_failure']===$cause
                &&$progress['restore_failure']['provider_code']==='9207'&&$progress['failure']===$progress['restore_failure']
                &&str_contains($ops->detail($oid)['last_error'],'9207')
                &&$db->value('SELECT last_error FROM domain_changes WHERE job_id=?',[$jid])===$cause['message'],
                'rollback failure stays separate while the parent reports the pending problem '.$scenario);
            if($scenario==='legacy'){
                $old=JobPolicy::context($job($jid));
                unset($old['change_failure'],$old['restore_failure']);
                $db->run('UPDATE jobs SET context_json=? WHERE id=?',[json_encode($old),$jid]);
                $db->run('UPDATE domain_changes SET last_error=? WHERE job_id=?',[$old['last_failure']['message'],$jid]);
            }
            $history=$audit();$client->rejectRestore=false;
            $ops->retry($oid,'test');
            check($job($jid)['last_error']===null,'retry clears the current rollback error '.$scenario);
        }
        tick($worker,$db);$parentTick($oid);
        $j=$job($jid);$op=$ops->detail($oid);$detail=$service->detail($id);$progress=$detail['jobs'][0]['progress'];
        $expected='切换失败，已自动恢复：'.$cause['message'];
        check($j['status']==='completed'&&$j['last_error']===$expected&&$detail['last_error']===$expected
            &&$op['status']==='needs_attention'&&$op['last_error']===$expected&&$progress['change_failure']['message']===$cause['message']
            &&($progress['restore_failure']['provider_code']??null)===($scenario==='normal'?null:'9207'),
            'restored job, domain and DNS parent report the switch cause '.$scenario);
        $matches=array_values(array_filter($fake->records,fn($row)=>$row['name']===$name));
        check(count($matches)===1&&$matches[0]['id']!==$record['id']
            &&ObservedDns::fingerprint($matches)===ObservedDns::fingerprint([['id'=>$matches[0]['id']]+$record]),
            'real serialization restores all approved A record fields '.$scenario);
        $done=$audit();tick($worker,$db,3);
        check(array_slice($done,0,count($history))===$history,'restore keeps all previous audit rows '.$scenario);
        check($events('change.restored')===1
            &&$events('job.error')===($scenario==='normal'?2:3)&&$events('dns.error')===($scenario==='normal'?1:2)
            &&!$events('change.completed')&&!$events('dns.preferred_completed'),'each failure and restoration recorded once '.$scenario);
        check($audit()===$done,'three extra polls produce no duplicate audit events '.$scenario);
        if($scenario==='normal'){
            $next=$service->action($id,'retry','test',$jid,'completed')['job_id'];
            $parent=$ops->detail($oid);
            check($next!==$jid&&$job($next)['status']==='queued'&&(int)$parent['job_id']===$next
                &&$parent['status']==='waiting_domain'&&$parent['last_error']===null&&$service->detail($id)['last_error']===null
                &&$job($jid)['last_error']===$expected&&array_slice($audit(),0,count($done))===$done,
                'domain retry after restoration rebinds the original parent and preserves the old child failure');
            check(!$events('dns.retry')&&(int)$db->value("SELECT COUNT(*) FROM audit_logs WHERE domain_id=? AND job_id=? AND event='dns.retry'",[$id,$next])===1,
                'replacement retry audit belongs only to the new child');
            $service->action($id,'cancel','test',$next,'queued');
            $parentTick($oid);
        }
    }
})();
