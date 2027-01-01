<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Jobs\Worker;
use Panel\Services\{BulkRecords,DnsOperations,JobPolicy,MovedRecovery,ObservedDns,ZoneDns};

(function()use($db,$cloud,$service,$configs,&$clients,$fakeDiagnostics){
    $db->run('UPDATE domains SET next_check_at=NULL');
    $fake=new FakeCloudflare('z59','move59.test');
    $fake->fallbackOrigin=['origin'=>'origin.move59.test','status'=>'active'];
    $fake->ready=true;
    $standard='saas.move59.test';$target='edge59.example.net';
    $fake->records['standard']=['id'=>'standard','name'=>$standard,'type'=>'CNAME','content'=>'origin.move59.test','ttl'=>1,'proxied'=>true];
    $actor='user:1';$acct=$configs->save('accounts',['name'=>'moved59','token'=>str_repeat('m',40)],$actor);
    $clients[$acct]=$fake;$configs->sync($acct);
    $zone=(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$acct]);
    $profile=$configs->save('profiles',['name'=>'move59','account_id'=>$acct,'zone_id'=>$fake->zone,
        'cname_target'=>$standard,'fallback_origin'=>'origin.move59.test'],$actor);
    $entry=$configs->save('entries',['name'=>'entry59','kind'=>'cname','targets'=>[$target]],$actor);
    $bulk=new BulkRecords($db,$cloud);$ops=new DnsOperations($db,$cloud);
    $recovery=new MovedRecovery($db,$cloud);
    $session=[];
    $preview=function($id,$jid)use($recovery,$actor,&$session){
        return $recovery->preview($actor,['domain_id'=>$id,'job_id'=>$jid],$session);
    };
    $confirm=function($preview,$who='user:1')use($recovery,&$session){
        return $recovery->confirm($who,['confirm'=>true,'preview_token'=>$preview['preview_token']],$session);
    };
    $job=fn($jid)=>$db->one('SELECT * FROM jobs WHERE id=?',[$jid]);
    $phase=fn($jid)=>JobPolicy::context($job($jid))['moved_recovery']['phase']??null;
    $tick=function($jid,$n=1,$probe=null)use($db,$cloud,$fakeDiagnostics){
        // Reconstruct the worker for every step. Keep the DNS parent separate until the child settles.
        for($i=0;$i<$n;$i++){
            $db->run("UPDATE dns_operations SET run_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 60 SECOND) WHERE job_id=?",[$jid]);
            $db->run('UPDATE jobs SET run_at=UTC_TIMESTAMP() WHERE id=?',[$jid]);
            (new Worker($db,$cloud,$probe??$fakeDiagnostics))->once();
        }
    };
    $poll=function($oid)use($db,$ops){$db->run('UPDATE dns_operations SET run_at=UTC_TIMESTAMP() WHERE id=?',[$oid]);$ops->once();};
    $writes=fn()=>count(array_filter($fake->requests,fn($r)=>$r['method']!=='GET'));
    $logs=fn()=>$db->all('SELECT * FROM audit_logs ORDER BY id');
    // Advance only this fixture's persisted clock. A second test below forces run_at early.
    $due=function($jid)use($db,$job){
        $ctx=JobPolicy::context($job($jid));
        check(($ctx['moved_recovery']['phase']??null)==='stabilizing','delayed check is armed');
        $ctx['moved_recovery']['check_at']=time()-1;
        $db->run('UPDATE jobs SET context_json=? WHERE id=?',[json_encode($ctx,JSON_THROW_ON_ERROR),$jid]);
    };
    $events=fn($jid,$event)=>(int)$db->value('SELECT COUNT(*) FROM audit_logs WHERE job_id=? AND event=?',[$jid,$event]);
    $start=function($label)use($fake,$db,$zone,$profile,$entry,$bulk,$actor,$ops,$tick,$job,$poll,$writes,$events,$target){
        $fake->preserveHostStatus=false;
        $host=$label.'.move59.test';
        $r=['name'=>$host,'type'=>'A','content'=>'192.0.2.59','id'=>$label,'ttl'=>120,'proxied'=>false,'comment'=>'baseline'];
        $fake->records[$label]=$r;
        (new ZoneDns($db))->store($zone,array_values($fake->records));
        $input=['action'=>'set_mode','dns_mode'=>'preferred','profile_id'=>$profile,'entry_id'=>$entry,
            'records'=>[['id'=>'cf:'.$label,'expected_fingerprint'=>ObservedDns::fingerprint([$r])]]];
        $plan=$bulk->execute($zone,$input,$actor);
        $result=$bulk->execute($zone,['preview'=>false,'records'=>$plan['items']]+$input,$actor);
        $oid=$result['items'][0]['operation_id'];
        $poll($oid);$poll($oid);
        $op=$ops->detail($oid);$id=(int)$op['domain_id'];$jid=(int)$op['job_id'];
        $tick($jid,5);
        $hid=$db->value('SELECT cf_hostname_id FROM domains WHERE id=?',[$id]);
        $route=array_values(array_filter($fake->records,fn($row)=>$row['name']===$host))[0];
        $rid=$route['id'];
        check($job($jid)['stage']==='change_diagnose'&&$route['content']===$target&&$hid,"$label switched to preferred");
        $fake->preserveHostStatus=true;
        $fake->hostnames[$hid]['status']='moved';
        $fake->hostnames[$hid]['ssl']['status']='active';
        $count=$writes();$tick($jid);$poll($oid);
        check($job($jid)['status']==='needs_attention'&&$job($jid)['stage']==='change_diagnose'
            &&$ops->detail($oid)['status']==='needs_attention'&&$writes()===$count&&$events($jid,'saas.moved')===1
            &&!$events($jid,'change.auto_restore'),"$label moved with active SSL stops without rollback");
        return [$id,$jid,$oid,$hid,$rid];
    };

    require __DIR__.'/moved-status.php';
    if(getenv('PANEL_TEST_MOVED_CLOCK')==='1'){require __DIR__.'/moved-clock.php';}
    [$id,$jid,$oid,$hid,$rid]=$start('recover');
    $original=$fake->records[$rid];$prior=$logs();$count=$writes();
    $p=$preview($id,$jid);
    check($p['temporary']===$standard&&$p['current']===$target&&$p['job_id']===$jid,'explicit preview names the temporary and final targets');
    rejects(fn()=>$confirm($p,'user:2'),409,'cross-actor moved confirmation refused');
    $p=$preview($id,$jid);$session['moved_preview']['expires']=time()-1;
    rejects(fn()=>$confirm($p),409,'expired moved preview refused');
    check($prior===$logs(),'wrong actor and expired grants cannot generate a conflict audit');
    $p=$preview($id,$jid);$fake->records[$rid]['ttl']=3600;
    rejects(fn()=>$confirm($p),409,'TTL change after preview protected');
    $fake->records[$rid]=$original;
    rejects(fn()=>$confirm($p),409,'failed preview cannot be replayed');
    $blocked=(new \Panel\Services\Audit($db))->page(['domain_id'=>$id,'job_id'=>$jid,'hostname'=>$p['hostname'],
        'event'=>'saas.recovery_blocked','errors_only'=>'1'],1,10);
    check($blocked['total']===1&&$blocked['items'][0]['actor']===$actor
        &&!str_contains($blocked['items'][0]['message'],$p['preview_token'])&&!$events($jid,'saas.recovery_queued'),
        'consumed preview conflict is searchable by task, domain and errors once without the token');
    $p=$preview($id,$jid);
    $outside=array_replace($original,['content'=>'external.invalid','ttl'=>120,'comment'=>'external edit']);
    $fake->records[$rid]=$outside;
    rejects(fn()=>$confirm($p),409,'CNAME, TTL and comment changed after preview');
    rejects(fn()=>$confirm($p),409,'a consumed external edit preview is single-use');
    check($events($jid,'saas.recovery_blocked')===2&&$fake->records[$rid]===$outside
        &&$job($jid)['status']==='needs_attention'&&$ops->detail($oid)['status']==='needs_attention',
        'external edit kept intact, one rejection per valid preview, neither job restarted');
    $fake->records[$rid]=$original;
    $p=$preview($id,$jid);$fake->hostnames[$hid]['custom_origin_sni']='elsewhere.example';
    rejects(fn()=>$confirm($p),409,'external SNI edit protected');unset($fake->hostnames[$hid]['custom_origin_sni']);
    $p=$preview($id,$jid);$fake->listOverride=['result'=>[array_replace($fake->hostnames[$hid],['id'=>'replacement'])]];
    rejects(fn()=>$confirm($p),409,'same name new SaaS identity refused');$fake->listOverride=null;
    $fake->records['duplicate']=$original;$fake->records['duplicate']['id']='other';
    rejects(fn()=>$preview($id,$jid),409,'additional record refused');unset($fake->records['duplicate']);
    $db->run('UPDATE domains SET hostname_created=0 WHERE id=?',[$id]);
    rejects(fn()=>$preview($id,$jid),409,'no auth for reused hostname');$db->run('UPDATE domains SET hostname_created=1 WHERE id=?',[$id]);
    $db->run('UPDATE domains SET adopted=1 WHERE id=?',[$id]);
    rejects(fn()=>$preview($id,$jid),409,'external adoption remains read-only even with inconsistent ownership flags');
    $db->run('UPDATE domains SET adopted=0 WHERE id=?',[$id]);
    $p=$preview($id,$jid);$fake->records['standard']['ttl']=120;
    rejects(fn()=>$confirm($p),409,'standard target snapshot is bound to preview');
    $fake->records['standard']['ttl']=1;
    $sourceId=array_values(array_filter($fake->records,fn($r)=>$r['name']===$fake->hostnames[$hid]['custom_origin_server']))[0]['id'];
    $prev=$fake->records[$sourceId];$fake->records[$sourceId]['ttl']=360;
    rejects(fn()=>$preview($id,$jid),409,'managed source receipt must match all DNS fields');
    $fake->records[$sourceId]=$prev;
    $oldOrigin=$fake->hostnames[$hid]['custom_origin_server'];$fake->hostnames[$hid]['custom_origin_server']='external.example';
    rejects(fn()=>$preview($id,$jid),409,'changed cloud origin never patched');
    $fake->hostnames[$hid]['custom_origin_server']=$oldOrigin;
    $rejections=array_slice($logs(),count($prior));
    check($count===$writes()&&$prior===array_slice($logs(),0,count($prior))&&count($rejections)===5
        &&array_unique(array_column($rejections,'event'))===['saas.recovery_blocked'],
        'only authenticated confirmation conflicts append events, no edits to resources or existing audit');
    $prior=$logs();
    $p=$preview($id,$jid);$confirm($p);
    rejects(fn()=>$confirm($p),409,'confirmation is single-use');
    check($writes()===$count&&$phase($jid)==='approved'&&$ops->detail($oid)['status']==='waiting_domain','confirmation queues same job and DNS parent without an inline write');
    check($db->value('SELECT last_error FROM domain_changes WHERE job_id=?',[$jid])===null,'recovery clears current change error on confirmation');
    $fake->loseDnsPatchResponse=true;$tick($jid);
    check($phase($jid)==='switching'&&$fake->records[$rid]['content']===$standard,'lost temporary route acknowledgement recorded');
    $tick($jid);
    check($phase($jid)==='refresh'&&$writes()===$count+1,'readback after restart does not repeat route write');
    rejects(fn()=>$service->action($id,'cancel',$actor),409,'cannot silently abandon a temporary route');
    $fake->losePatchResponse=true;$tick($jid);
    check($phase($jid)==='verify'&&$events($jid,'saas.recheck_error')===1,'ambiguous PATCH is read back, never replayed');
    $fake->hostnames[$hid]['status']='pending';$tick($jid,2);
    check($writes()===$count+2&&$events($jid,'saas.recheck_requested')===1,'bounded read-only wait through worker restarts');
    $fake->hostnames[$hid]['status']='active';$fake->loseDnsPatchResponse=true;$tick($jid);
    check($phase($jid)==='returning'&&$fake->records[$rid]===$original,'return lost response preserves ID, target, TTL and comment');
    $now=time();$tick($jid);
    $state=JobPolicy::context($job($jid))['moved_recovery'];
    check($phase($jid)==='stabilizing'&&$state['check_at']>=$now+120&&strtotime($job($jid)['run_at'].' UTC')>=$now+120
        &&$job($jid)['status']==='waiting'&&$service->detail($id)['moved_recovery']==='stabilizing'
        &&$events($jid,'saas.recheck_scheduled')===1&&!$events($jid,'saas.recovered'),'original target requires two minutes of stability before reporting success');
    $beforePoll=$logs();$reads=count($fake->requests);
    $tick($jid,3);
    check($beforePoll===$logs()&&$reads===count($fake->requests)&&JobPolicy::context($job($jid))['moved_recovery']===$state,
        'early polls across worker restarts keep the deadline and consume no reads, writes, retries or events');
    $due($jid);$tick($jid);
    $db->run("UPDATE domain_changes SET last_error='pre-upgrade moved' WHERE job_id=?",[$jid]);
    $tick($jid);$poll($oid);
    $change=$db->one('SELECT status,last_error FROM domain_changes WHERE job_id=?',[$jid]);
    check($change['status']==='applied'&&$change['last_error']===null&&$job($jid)['last_error']===null
        &&$events($jid,'job.error')>0,'applied change has no stale error, original job errors remain');
    $db->run("UPDATE domain_changes SET last_error='legacy moved' WHERE job_id=?",[$jid]);
    check($service->detail($id)['configuration_changes'][0]['last_error']===null
        &&$db->value('SELECT last_error FROM domain_changes WHERE job_id=?',[$jid])==='legacy moved',
        'legacy applied errors are hidden in details without rewriting historical rows');
    check($job($jid)['status']==='completed'&&$ops->detail($oid)['status']==='completed'&&$events($jid,'saas.recovered')===1
        &&$events($jid,'change.completed')===1&&$writes()===$count+3&&$prior===array_slice($logs(),0,count($prior)),'recovery resumes original job once and retains raw history');
    $db->run("UPDATE domains SET next_check_at=UTC_TIMESTAMP() WHERE id=?",[$id]);
    $fake->hostnames[$hid]['status']='moved';$count=$writes();
    (new Worker($db,$cloud,$fakeDiagnostics))->once();
    $renew=$service->detail($id)['jobs'][0];
    check($renew['kind']==='renew'&&$renew['status']==='needs_attention'&&$count===$writes(),'scheduled check detects moved without mutation');
    $p=$preview($id,(int)$renew['id']);$confirm($p);
    $tick((int)$renew['id'],2);
    $tick((int)$renew['id'],10);
    check($job($renew['id'])['status']==='needs_attention'&&$events($renew['id'],'saas.recovery_timeout')===1
        &&$fake->records[$rid]===$original&&$writes()===$count+3,'eight polling attempts end with original CNAME and no repeated validation');
    $db->run('UPDATE domains SET next_check_at=NULL');
    [$id,$jid,$oid,$hid,$rid]=$start('before-write');
    $confirm($preview($id,$jid));$count=$writes();$fake->records[$rid]['comment']='user edit';
    $tick($jid);$poll($oid);
    check($count===$writes()&&$fake->records[$rid]['comment']==='user edit'&&$job($jid)['status']==='needs_attention'
        &&!$events($jid,'change.auto_restore')&&$events($jid,'saas.recovery_blocked')===1,'edit after confirmation blocks worker and automatic rollback');
    [$id,$jid,$oid,$hid,$rid]=$start('replaced');
    $confirm($preview($id,$jid));$tick($jid,2);$count=$writes();
    $replacement=array_replace($fake->records[$rid],['id'=>'external-copy']);
    unset($fake->records[$rid]);$fake->records['external-copy']=$replacement;
    $fake->hostnames[$hid]['status']='active';$tick($jid);$poll($oid);
    check($count===$writes()&&$fake->records['external-copy']===$replacement&&$job($jid)['status']==='needs_attention'
        &&!$events($jid,'change.auto_restore'),'replacement with copied ownership marker never overwritten on return');
    $service->action($id,'cancel',$actor);
    check($phase($jid)===null&&$count===$writes()&&$events($jid,'saas.recovery_abandoned')===1,'operator can close an unresolved conflict without writing DNS');
    [$id,$jid,$oid,$hid,$rid]=$start('gone');
    $confirm($preview($id,$jid));$tick($jid);$count=$writes();
    unset($fake->records[$rid]);$tick($jid);$poll($oid);
    check(!isset($fake->records[$rid])&&$writes()===$count&&$job($jid)['status']==='needs_attention','deleted temporary CNAME is never recreated');
    [$id,$jid,$oid,$hid,$rid]=$start('changed-origin');
    $confirm($preview($id,$jid));$tick($jid);$count=$writes();
    $fake->hostnames[$hid]['custom_origin_server']='elsewhere.example';
    $tick($jid);$poll($oid);
    check($writes()===$count&&$job($jid)['status']==='needs_attention'&&!$events($jid,'saas.recheck_requested'),'origin edited during temporary route blocks PATCH and rollback');
    [$id,$jid,$oid,$hid,$rid]=$start('external-edit');
    $confirm($preview($id,$jid));$tick($jid,2);$count=$writes();
    $fake->records[$rid]['content']='external.example';$fake->hostnames[$hid]['status']='active';
    $tick($jid);$poll($oid);
    check($writes()===$count&&$fake->records[$rid]['content']==='external.example'&&$job($jid)['status']==='needs_attention','do not overwrite an external target on the original ID');
    [$id,$jid,$oid,$hid,$rid]=$start('changed-back');
    $p=$preview($id,$jid);$count=$writes();
    $configs->update('entries',$entry,['targets'=>['changed.example.net']],$actor);
    $configs->update('entries',$entry,['targets'=>[$target]],$actor);
    rejects(fn()=>$confirm($p),409,'entry edited away and back requires fresh approval');
    check($count===$writes()&&!$events($jid,'saas.recovery_queued'),'old entry revision cannot enqueue moved recovery');

    $stabilize=function($label)use($start,$confirm,$preview,$tick,$fake,$phase,$events){
        [$id,$jid,$oid,$hid,$rid]=$start($label);
        $confirm($preview($id,$jid));$tick($jid,2);
        $fake->hostnames[$hid]['status']='active';$tick($jid,2);
        check($phase($jid)==='stabilizing'&&!$events($jid,'saas.recovered'),$label.' waiting without premature success');
        return [$id,$jid,$oid,$hid,$rid];
    };
    [$id,$jid,$oid,$hid,$rid]=$stabilize('recurrence');
    $count=$writes();$prior=$logs();$original=$fake->records[$rid];
    $fake->hostnames[$hid]['status']='moved';
    $due($jid);$tick($jid);$poll($oid);
    check($service->detail($id)['hostname_status']==='moved'&&$phase($jid)===null
        &&$job($jid)['status']==='needs_attention'&&$ops->detail($oid)['status']==='needs_attention'
        &&$events($jid,'saas.moved')===2&&!$events($jid,'saas.recovered')&&!$events($jid,'change.auto_restore')
        &&$count===$writes()&&$fake->records[$rid]===$original&&$prior===array_slice($logs(),0,count($prior)),
        'moved recurs with active SSL, holds both jobs read-only and preserves the first detection');
    $prior=$logs();$tick($jid,3);$poll($oid);
    check($prior===$logs()&&$count===$writes()&&$preview($id,$jid)['current']===$target,
        'no duplicate actions on repeated polls, fresh review available');

    [$id,$jid,$oid,$hid,$rid]=$stabilize('edited-during-wait');
    $count=$writes();$fake->records[$rid]['content']=$standard;
    $due($jid);$tick($jid);$poll($oid);
    check($job($jid)['status']==='needs_attention'&&$events($jid,'saas.recovery_blocked')===1
        &&!$events($jid,'saas.recovered')&&!$events($jid,'change.auto_restore')&&$count===$writes()
        &&$fake->records[$rid]['content']===$standard,'even an external switch to the temporary target is protected during the delay');

    [$id,$jid,$oid,$hid,$rid]=$stabilize('ssl-pending');
    $count=$writes();$fake->hostnames[$hid]['ssl']['status']='pending_validation';
    $due($jid);$tick($jid);$poll($oid);
    check($job($jid)['status']==='needs_attention'&&$service->detail($id)['ssl_status']==='pending_validation'
        &&!$events($jid,'saas.recovered')&&!$events($jid,'change.auto_restore')&&$count===$writes(),
        'the delayed check also requires a live certificate and reports its actual status');
    check($service->detail($id)['moved_watch']['status']==='waiting','pending certificate re-enters bounded read-only checks');
    $service->action($id,'cancel',$actor);

    foreach([true,false] as $success){
        [$id,$jid,$oid,$hid,$rid]=$stabilize($success?'probe-success':'probe-timeout');
        $due($jid);$tick($jid);$count=$writes();$original=$fake->records[$rid];
        $probe=new class($fake,$hid,$success) extends \Panel\Services\Diagnostics {
            public function __construct(private FakeCloudflare $cf,private string $hid,private bool $success){}
            public function check(string $hostname,array $options=[]):array{
                $this->cf->hostnames[$this->hid]['status']='moved';
                return $this->success?['success'=>true,'http_status'=>200]
                    :['success'=>false,'transient'=>true,'failure_code'=>'connect_timeout','error'=>'timeout'];
            }
        };
        $tick($jid,1,$probe);$poll($oid);
        $ctx=JobPolicy::context($job($jid));
        check($ctx['last_failure']['code']==='saas_moved'&&$ctx['https_attempts'][0]['success']===$success
            &&$phase($jid)===null&&$service->detail($id)['hostname_status']==='moved'
            &&$events($jid,'saas.moved')===2&&!$events($jid,'change.completed')&&!$events($jid,'change.auto_restore')
            &&$count===$writes()&&$fake->records[$rid]===$original&&$ops->detail($oid)['status']==='needs_attention',
            'transition during HTTPS '.($success?'success':'timeout').' overrides probe outcome without losing diagnostic history');
    }

    $fallback=(int)$db->value("SELECT id FROM origins WHERE profile_id=? AND mode='fallback'",[$profile]);
    $input=['profile_id'=>$profile,'dns_account_id'=>$acct,'entry_id'=>$entry,'origin_id'=>$fallback,'dns_mode'=>'preferred'];
    $external='existing59.move59.test';
    $fake->hostnames['external59']=['hostname'=>$external,'id'=>'external59','status'=>'moved','ssl'=>['status'=>'active']];
    $created=$service->create($input+['hostnames'=>[$external]],$actor)['items'][0];
    $jid=$created['job_id'];$count=$writes();$tick($jid,2);
    $detail=$service->detail($created['domain_id']);
    check($count===$writes()&&$detail['hostname_status']==='moved'&&!$detail['cf_hostname_id']&&!$detail['hostname_created']
        &&$job($jid)['status']==='needs_attention'&&$events($jid,'saas.moved')===1,'first onboarding refuses moved external host before binding or DNS writes');
    $fake->preserveHostStatus=false;
    $created=$service->create($input+['hostnames'=>['new59.move59.test']],$actor)['items'][0];
    $jid=$created['job_id'];$id=$created['domain_id'];$tick($jid,2);
    $hid=$service->detail($id)['cf_hostname_id'];$fake->preserveHostStatus=true;
    $fake->hostnames[$hid]['status']='moved';$fake->hostnames[$hid]['ssl']['status']='active';
    $count=$writes();$tick($jid);
    check($job($jid)['stage']==='waiting'&&$job($jid)['status']==='needs_attention'&&$writes()===$count,'onboarding stops at moved before TXT');
    $p=$preview($id,$jid);
    check($p['current']===$standard&&$p['temporary']===$standard,'already on standard CNAME needs no DNS change');
    $confirm($p);$tick($jid,2);
    $fake->hostnames[$hid]['status']='active';$tick($jid,2);
    $due($jid);$tick($jid);
    check($writes()===$count+1&&$events($jid,'saas.recovered')===1,'standard routing recovery uses one hostname PATCH only');
    $tick($jid,4);
    check($job($jid)['status']==='completed'&&$service->detail($id)['hostname_status']==='active','same onboarding job proceeds through validation and checks');
    $delay=strtotime($service->detail($id)['next_check_at'].' UTC')-time();
    check($delay>110&&$delay<=120,'recovery before final routing schedules an early check on the actual chosen target');
    $count=$writes();$fake->hostnames[$hid]['status']='moved';
    $db->run('UPDATE domains SET next_check_at=UTC_TIMESTAMP() WHERE id=?',[$id]);
    (new Worker($db,$cloud,$fakeDiagnostics))->once();
    $renew=$service->detail($id)['jobs'][0];
    check($renew['kind']==='renew'&&$renew['status']==='needs_attention'&&$count===$writes()
        &&$events($renew['id'],'saas.moved')===1,'early post-routing check records recurrence without DNS changes');
    $renewId=(int)$renew['id'];$history=$logs();
    $fake->hostnames[$hid]['status']='active';
    $service->action($id,'retry',$actor,$renewId,'needs_attention');
    $tick($renewId,2);
    check($phase($renewId)==='stabilizing'&&$events($renewId,'saas.recheck_scheduled')===1
        &&!$events($renewId,'saas.recovered')&&$count===$writes(),'retry of a moved renewal also waits for stability');
    $due($renewId);$tick($renewId);
    check($phase($renewId)===null&&$events($renewId,'saas.recovered')===1&&$count===$writes()
        &&$history===array_slice($logs(),0,count($history)),'renewal readback keeps original failures and DNS intact');
    $tick($renewId,4);
    check($job($renewId)['status']==='completed'&&$events($renewId,'saas.recheck_scheduled')===1,
        'historical moved failure does not rearm the completed renewal');
    $db->run('UPDATE domains SET next_check_at=NULL');
})();
