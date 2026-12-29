<?php
// SPDX-License-Identifier: AGPL-3.0-only
use Panel\Services\{ZoneRecords,JobPolicy,BulkRecords,Audit};
use Panel\Jobs\Worker;

(function()use($db,$cloud,$configs,$service,&$clients,$fakeDiagnostics){
    $db->run("DELETE FROM settings WHERE name='preview_mode'");
    $db->run("UPDATE jobs SET status='cancelled' WHERE status NOT IN ('completed','cancelled')");
    $db->run("UPDATE dns_operations SET status='failed' WHERE status IN ('queued','waiting','waiting_domain')");
    $db->run('UPDATE domains SET next_check_at=NULL');
    $cf=new FakeCloudflare('failure-zone','failures.test');
    $cf->fallbackOrigin=['origin'=>'origin.failures.test','status'=>'active'];
    $account=$configs->save('accounts',['name'=>'Isolated failures','token'=>str_repeat('f',40)],'test');
    $clients[$account]=$cf;$configs->sync($account);
    $zone=(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$account]);
    $profile=$configs->save('profiles',['name'=>'Failure checks','account_id'=>$account,'zone_id'=>'failure-zone','fallback_origin'=>'origin.failures.test'],'test');
    $entry=$configs->save('entries',['name'=>'Isolated preferred target','kind'=>'cname','targets'=>['preferred.edge.test']],'test');
    $zones=new ZoneRecords($db);
    $worker=new Worker($db,$cloud,$fakeDiagnostics);
    $make=fn($name,$extra=[])=>$zones->create($zone,$extra+['name'=>$name,'profile_id'=>$profile,'entry_id'=>$entry,'source_ip'=>'9.9.9.7','source_prefix'=>'src-'.$name,'dns_mode'=>'preferred'],'test')['items'][0]['domain_id'];
    $last=fn($id)=>$service->detail($id)['jobs'][0];
    $at=fn($label)=>array_values(array_filter($cf->records,fn($r)=>$r['name']===$label.'.failures.test'));
    $finish=function($id)use($worker,$db,$last){tick($worker,$db,9);check($last($id)['status']==='completed','task completed for recovery domain #'.$id);};
    $expire=function($id)use($db,$last){
        $job=$last($id);$ctx=JobPolicy::context($job);
        $ctx['validation_deadline']=time()-1;
        $db->run('UPDATE jobs SET context_json=? WHERE id=?',[json_encode($ctx),$job['id']]);
    };
    $writes=fn()=>count(array_filter($cf->requests,fn($r)=>$r['method']!=='GET'));
    $history=fn($id)=>$db->all('SELECT * FROM audit_logs WHERE domain_id=? ORDER BY id',[$id]);
    $checkCleanup=function($id,$before,$audit,$delete)use($service,$zones,$zone,$history){
        $pending=$service->detail($id);
        [$cleanup,$source]=$pending['jobs'];
        check($before['last_error']&&$pending['status']==='removing'&&$pending['last_error']===null
            &&$cleanup['kind']==='rollback'&&$cleanup['status']==='queued'&&$cleanup['last_error']===null
            &&$cleanup['progress']['delete_after_cleanup']===$delete,'first cleanup clears current errors before worker execution');
        check($source['id']===$before['jobs'][0]['id']&&$source['status']==='cancelled'
            &&$source['last_error']===$before['jobs'][0]['last_error']
            &&$source['progress']['failure']===$before['jobs'][0]['progress']['failure'],'cleanup preserves the original failure');
        foreach([false,true] as $existing){
            $row=$zones->records($zone,1,50,$pending['hostname'],$existing)['items'][0];
            check($row['status']==='removing'&&$row['last_error']===null,'first cleanup clears the DNS list error');
        }
        $after=$history($id);
        $queued=array_filter(array_slice($after,count($audit)),fn($r)=>$r['event']==='domain.cleanup_queued'&&$r['job_id']==$cleanup['id']);
        check(array_slice($after,0,count($audit))===$audit&&count($queued)===1,'cleanup preserves prior audit rows and queues once');
    };

    $original=['id'=>'external','name'=>'conflict.failures.test','type'=>'CNAME','content'=>'original.example.test','proxied'=>true,'ttl'=>1,'comment'=>'do not touch','tags'=>['scope:existing']];
    $cf->records['external']=$original;
    $id=$make('conflict');tick($worker,$db);
    $progress=$last($id)['progress'];
    check(($progress['failure_count']??null)===1&&$progress['retry_count']===0&&!$progress['retry_pending'],'a first permanent failure has no automatic retry');
    check($writes()===0&&$last($id)['status']==='needs_attention'&&!$at('src-conflict'),'DNS conflict is detected before creating source or entry');
    rejects(fn()=>$make('conflict'),409,'failed record cannot be silently reused as a successful creation');
    $failed=$service->detail($id);$audit=$history($id);
    $service->remove($id,['mode'=>'delete_records'],'test');
    $checkCleanup($id,$failed,$audit,true);$finish($id);
    check($service->detail($id)['deleted_at']&&$writes()===0&&$cf->records['external']===$original,'direct deletion after failure preserves every original DNS field');

    $cf->records['taken']=['id'=>'taken','type'=>'A','name'=>'src-taken.failures.test','content'=>'9.9.9.111','ttl'=>60,'proxied'=>false];
    $id=$make('taken');tick($worker,$db);
    // Simulate a beta.25 source row reserved before an external collision, with no write intent.
    $db->run("INSERT INTO managed_sources(domain_id,account_id,zone_id,hostname,source_ip) VALUES(?,?,'failure-zone','src-taken.failures.test','9.9.9.7')",[$id,$account]);
    $service->action($id,'rollback','test');$finish($id);
    check($service->detail($id)['status']==='rolled_back'&&$writes()===0&&isset($cf->records['taken']),'never-created legacy source can be withdrawn without claiming external DNS');
    $service->remove($id,['mode'=>'delete_records'],'test');
    check($writes()===0&&isset($cf->records['taken']),'dismissing an already rolled back record is local only');

    $cf->readFailures['/zones/failure-zone/custom_hostnames/fallback_origin']=['times'=>12,'status'=>503];
    $id=$make('transient');tick($worker,$db);
    $progress=$last($id)['progress'];
    check($progress['failure_count']===1&&$progress['retry_count']===0&&$progress['retry_pending'],'first backoff is scheduled and has not executed');
    $service->action($id,'pause','test');$service->action($id,'resume','test');
    check($last($id)['progress']['retry_count']===0,'resuming a pause does not count as an automatic retry');
    tick($worker,$db,7);
    check($last($id)['progress']['failure_count']===8&&$last($id)['progress']['retry_count']===7,'eighth retry is still pending after the eighth failure');
    check($last($id)['status']==='waiting'&&(int)$last($id)['attempts']===8,'transient failures allow eight automatic retries');
    tick($worker,$db,3);$job=$last($id);
    check($job['status']==='failed'&&(int)$job['attempts']===9&&$writes()===0,'ninth failure stops automatically and fallback is read before writing');
    check($job['progress']['failure_count']===9&&$job['progress']['retry_count']===8&&!$job['progress']['retry_pending'],'nine failures exhaust exactly eight retries');
    check($job['progress']['failure']['stage']==='precheck'&&$job['progress']['retry_limit']===8&&(int)$db->value("SELECT COUNT(*) FROM audit_logs WHERE job_id=? AND event='job.error'",[$job['id']])===9,'failure stage, count and audit log remain available');
    $cf->readFailures=[];$cf->rejectHostname=true;
    $service->action($id,'retry','test');
    check($last($id)['progress']['failure_count']===0&&$last($id)['progress']['retry_count']===0,'manual retry starts a fresh attempt series');
    tick($worker,$db,3);
    check($last($id)['status']==='needs_attention'&&count($at('src-transient'))===1,'permanent Cloudflare errors stop without a retry loop');
    rejects(fn()=>$service->action($id,'retry','test'),429,'manual cooldown survives a rapid second failure');
    rejects(fn()=>$service->remove($id,['mode'=>'forget'],'test'),409,'cannot hide an unclean failed record and orphan a source');
    $bulk=new BulkRecords($db,$cloud);
    $batch=['action'=>'delete','mode'=>'delete_records','records'=>[['id'=>(int)$id,'expected_version'=>1]]];
    $failed=$service->detail($id);$audit=$history($id);
    $before=$writes();$plan=$bulk->execute($zone,$batch+['preview'=>true],'test');
    check($plan['summary']['ready']===1&&$last($id)['status']==='needs_attention'&&$writes()===$before
        &&$service->detail($id)['last_error']===$failed['last_error']&&$history($id)===$audit,'failed deletion preview is read-only');
    $bulk->execute($zone,$batch+['preview'=>false],'test');
    $checkCleanup($id,$failed,$audit,true);$finish($id);
    check(!$at('src-transient')&&$service->detail($id)['deleted_at'],'bulk deletion cleans a failed source');
    $cf->rejectHostname=false;$cf->ready=true;
    $again=$make('transient',['source_ip'=>'9.9.9.8']);$finish($again);
    check($at('src-transient')[0]['content']==='9.9.9.8'&&$service->detail($again)['status']==='active','rebuild with a new IP can reuse a fully cleaned prefix');
    $service->remove($again,['mode'=>'delete_records'],'test');$finish($again);
    $again=$make('transient',['source_prefix'=>'other-prefix','source_ip'=>'9.9.9.12','dns_mode'=>'proxied']);$finish($again);
    check($at('transient')[0]['content']==='9.9.9.12'&&$at('transient')[0]['proxied'],'changing source and mode after normal deletion uses the new snapshot');
    $service->action($again,'rollback','test');$finish($again);
    check(!$at('transient')&&!$at('src-transient'),'rollback after recreation cannot replay previous DNS history');

    $cf->readFailures['/zones/failure-zone/custom_hostnames/fallback_origin']=['times'=>1,'status'=>503];
    $id=$make('retry-success');$finish($id);
    check($last($id)['progress']['failure_count']===1&&$last($id)['progress']['retry_count']===1,'successful automatic retry is counted once after later steps complete');
    $db->run("UPDATE domains SET last_error='Prior issue' WHERE id=?",[$id]);
    $service->action($id,'diagnose','test');
    $diagnosing=$service->detail($id);
    check($diagnosing['status']==='active'&&$diagnosing['last_error']===null&&$diagnosing['jobs'][0]['status']==='queued',
        'diagnosis clears a stale error without changing the active state');
    $finish($id);
    $db->run("UPDATE domains SET last_error='Prior issue' WHERE id=?",[$id]);
    $service->action($id,'rollback','test');
    $rolling=$service->detail($id);
    check($rolling['status']==='queued'&&$rolling['last_error']===null&&$rolling['jobs'][0]['kind']==='rollback',
        'ordinary rollback enters the queue without the old error');
    $finish($id);
    $reset=$db->one('SELECT * FROM domains WHERE id=?',[$id]);
    check($reset['hostname_status']==='not_required'&&$reset['ssl_status']==='not_required'&&!$reset['remote_json']&&!$reset['diagnostic_json'],'ordinary rollback clears old validation and diagnostic state');

    // Reproduce the beta.26 live case: SSL was already active when HTTPS failed.
    $unhealthy=new class extends \Panel\Services\Diagnostics {
        public function check(string $hostname,array $options=[]):array{return ['success'=>false,'http_status'=>200,'keyword_matched'=>false];}
    };
    $badWorker=new Worker($db,$cloud,$unhealthy);
    $id=$make('bad-keyword');tick($badWorker,$db,15);
    $failed=$service->detail($id);
    check($failed['status']==='failed'&&$failed['ssl_status']==='active'&&$failed['jobs'][0]['progress']['retry_count']===8,'failed HTTPS checks after valid SSL retain the actual pre-rollback state');
    $audit=$history($id);$service->action($id,'rollback','test');
    $checkCleanup($id,$failed,$audit,false);$finish($id);
    $reset=$db->one('SELECT * FROM domains WHERE id=?',[$id]);
    check($reset['status']==='rolled_back'&&$reset['hostname_status']==='not_required'&&$reset['ssl_status']==='not_required'&&!$reset['cf_hostname_id']&&!$reset['remote_json']&&!$reset['diagnostic_json'],'failure cleanup clears both statuses after confirmed withdrawal');
    $db->run("UPDATE domains SET hostname_status='active',ssl_status='active' WHERE id=?",[$id]);
    $legacy=$service->detail($id);$legacyRow=$zones->records($zone,1,10,'bad-keyword')['items'][0];
    check($legacy['hostname_status']==='not_required'&&$legacy['ssl_status']==='not_required'&&$legacyRow['ssl_status']==='not_required','legacy withdrawn rows display inactive verification on detail and zone reads');
    $service->action($id,'retry','test');
    check($service->detail($id)['hostname_status']==='pending'&&$service->detail($id)['ssl_status']==='pending','onboarding again starts pending');
    $finish($id);
    check($service->detail($id)['ssl_status']==='active','fresh validation can become active after rollback');
    $service->remove($id,['mode'=>'delete_records'],'test');$finish($id);
    check($service->detail($id)['ssl_status']==='not_required'&&!$service->detail($id)['remote_json'],'deletion of an owned hostname clears its old certificate state');

    $cf->ready=false;
    $id=$make('deadline');tick($worker,$db,3);$job=$last($id);
    $deadline=JobPolicy::context($job)['validation_deadline'];
    check(abs($deadline-time()-1800)<10&&$job['status']==='waiting','first verification starts a 30 minute deadline');
    $service->action($id,'pause','test');$service->action($id,'resume','test');
    check(JobPolicy::context($last($id))['validation_deadline']===$deadline&&$last($id)['checks']===$job['checks'],'pause and resume cannot reset validation limits');
    $expire($id);tick($worker,$db);
    check($last($id)['status']==='needs_attention'&&$last($id)['progress']['failure']['code']==='validation_timeout','elapsed deadline stops pending verification');
    $db->run('UPDATE jobs SET checks=2881 WHERE id=?',[$job['id']]);
    $service->action($id,'retry','test');
    check((int)$last($id)['checks']===0&&$last($id)['progress']['validation_deadline']===null,'manual retry resets exhausted legacy check count and deadline');
    tick($worker,$db);
    check($last($id)['status']==='waiting'&&(int)$last($id)['checks']===1&&JobPolicy::context($last($id))['validation_deadline']>time(),'manual retry obtains a fresh validation window');
    check(!$last($id)['progress']['retry_pending']&&$last($id)['progress']['failure_count']===0,'validation polling is independent of automatic retries');
    $expire($id);tick($worker,$db);
    $service->action($id,'cancel','test');
    rejects(fn()=>$service->action($id,'diagnose','test'),409,'diagnostics cannot detach the cleanup journal after cancellation');
    $service->remove($id,['mode'=>'delete_records'],'test');
    rejects(fn()=>$service->remove($id,['mode'=>'forget'],'test'),409,'cannot hide a pending cleanup');
    rejects(fn()=>$service->action($id,'rollback','test'),409,'cannot replace scoped cleanup with a full rollback');
    $txt=$db->one("SELECT * FROM verification_records WHERE domain_id=? AND owned=1 AND status='present' LIMIT 1",[$id]);
    $db->run("INSERT INTO verification_records(domain_id,purpose,name,value,fingerprint,zone_id,record_id,owned,status) VALUES(?,?,?,?,?,?,?,0,'present')",
        [$again,$txt['purpose'],$txt['name'],$txt['value'],$txt['fingerprint'],$txt['zone_id'],$txt['record_id']]);
    tick($worker,$db);
    check($last($id)['status']==='waiting'&&isset($cf->records[$txt['record_id']]),'rollback leaves verification TXT in use by another pending domain');
    $db->run("UPDATE verification_records SET status='retained' WHERE domain_id=? AND record_id=?",[$again,$txt['record_id']]);
    $finish($id);
    check(!$at('deadline')&&!$at('src-deadline')&&!$at('_acme-challenge.deadline')&&!$cf->hostnames,'cancel followed by delete unwinds temporary validation routing, hostname, source and TXT');

    $cf->records['external']=$original;
    $id=$make('conflict',['replace_existing'=>true]);tick($worker,$db,3);
    $expire($id);tick($worker,$db);$service->action($id,'rollback','test');$finish($id);
    $restored=$at('conflict')[0];
    check(array_diff_key($restored,['id'=>0])===array_diff_key($original,['id'=>0])&&$service->detail($id)['status']==='rolled_back','undo restores the original DNS, proxy flag, TTL, comment and tags');
    $service->remove($id,['mode'=>'delete_records'],'test');
    check($at('conflict')===[$restored],'deleting a rolled back row never deletes the restored record');

    $id=$make('drift');tick($worker,$db,3);$expire($id);tick($worker,$db);
    $route=$at('drift')[0];$cf->records[$route['id']]['tags']=['external:yes'];
    $failed=$service->detail($id);$audit=$history($id);
    $service->remove($id,['mode'=>'delete_records'],'test');
    $checkCleanup($id,$failed,$audit,true);
    tick($worker,$db);
    $stopped=$service->detail($id);$cleanup=$stopped['jobs'][0];
    check(!$stopped['deleted_at']&&$stopped['status']==='rollback_failed'&&$cleanup['status']==='needs_attention'
        &&$cleanup['progress']['failure']['code']==='inventory_stale'&&$stopped['last_error']===$cleanup['last_error']
        &&$stopped['last_error']!==$failed['last_error']&&$at('drift')[0]['tags']===['external:yes'],
        'interrupted cleanup shows its own error and protects the edited record');
    $interrupted=$history($id);
    $events=fn($rows,$event)=>array_values(array_filter($rows,fn($r)=>$r['event']===$event));
    check(count($events($interrupted,'job.error'))===2&&count($events($interrupted,'dns.rollback'))>0,
        'partial cleanup records both failures and the completed DNS steps');
    $cf->records[$route['id']]=$route;$service->action($id,'retry','test');
    $queued=$service->detail($id);
    check($queued['status']==='removing'&&$queued['last_error']===null&&$queued['jobs'][0]['status']==='queued'
        &&$queued['jobs'][0]['last_error']===null&&$queued['jobs'][0]['id']===$cleanup['id']
        &&$queued['jobs'][0]['progress']['failure']===$cleanup['progress']['failure']
        &&$queued['jobs'][1]['progress']['failure']===$failed['jobs'][0]['progress']['failure']
        &&$queued['jobs'][0]['progress']['delete_after_cleanup'],'retrying failed onboarding deletion immediately shows removing');
    $finish($id);
    check($service->detail($id)['deleted_at']&&!$at('drift'),'interrupted cleanup is safely retryable');
    $done=$history($id);$rollbacks=$events($done,'dns.rollback');
    check(array_slice($done,0,count($interrupted))===$interrupted&&count($events($done,'domain.retry'))===1
        &&count($events($done,'cleanup.completed'))===1&&count($events($done,'job.error'))===2
        &&count($rollbacks)===count(array_unique(array_column($rollbacks,'message'))),
        'cleanup retry retains audit history and never repeats a completed DNS step');
    $id=$make('switch-failure',['dns_mode'=>'dns_only']);$finish($id);
    $ordinary=$at('switch-failure')[0];
    $switch=$service->configure($id,['dns_mode'=>'preferred'],'test');tick($worker,$db,3);
    $expire($id);tick($worker,$db,2);
    check($last($id)['status']==='completed'&&$last($id)['stage']==='change_restore'&&$last($id)['last_error']
        &&$service->detail($id)['dns_mode']==='dns_only'&&count($at('switch-failure'))===1
        &&array_diff_key($at('switch-failure')[0],['id'=>0])===array_diff_key($ordinary,['id'=>0])
        &&!$at('src-switch-failure')&&!$cf->hostnames,'timed-out switch restores the previous mode and removes only its new source and hostname');
    $cf->ready=true;
    $retried=$service->action($id,'retry','test');$finish($id);
    check($retried['job_id']>$switch['job_id']&&$service->detail($id)['dns_mode']==='preferred','explicit retry after automatic restoration runs a new guarded change');
    rejects(fn()=>$service->action($id,'rollback','test',(int)$switch['job_id']),409,'stale task cannot undo a later successful change');
    rejects(fn()=>$service->remove($id,['mode'=>'delete_records','expected_job_id'=>$switch['job_id']],'test'),409,'stale failure dialog cannot delete a healthy record');
    check(!str_contains(Audit::redact('Authorization: Bearer example-private token=private-value user@example.test'),'private'),'diagnostics mask credentials');
})();
