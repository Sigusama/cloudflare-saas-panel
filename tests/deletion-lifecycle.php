<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
use Panel\Services\{AccountCleanup,ZoneDns,ZoneRecords,BulkRecords,ObservedDns,DnsOperations};
use Panel\Jobs\Worker;
use Panel\Auth\Auth;

(function()use($db,$cloud,$configs,$service,&$clients,$fakeDiagnostics){
    $db->run("DELETE FROM settings WHERE name='preview_mode'");
    $db->run("UPDATE jobs SET status='cancelled' WHERE status NOT IN ('completed','cancelled')");
    $db->run("UPDATE dns_operations SET status='failed' WHERE status IN ('queued','waiting','waiting_domain')");
    $db->run('UPDATE domains SET next_check_at=NULL');
    $saas=new FakeCloudflare('svc-check','svc-check.test');
    $dns=new FakeCloudflare('dns-check','dns-check.test');
    $saas->ready=true;$saas->fallbackOrigin=['origin'=>'origin.svc-check.test','status'=>'active'];
    foreach([$saas,$dns] as $cf){
        $aid=$configs->save('accounts',['name'=>$cf->zone,'token'=>str_repeat('a',40)],'test');
        $clients[$aid]=$cf;$configs->sync($aid);
        $zones[$cf->zone]=(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$aid]);
        $accounts[$cf->zone]=$aid;
    }
    $worker=new Worker($db,$cloud,$fakeDiagnostics);
    $z=$zones['dns-check'];$s=$zones['svc-check'];
    $profile=$configs->save('profiles',['name'=>'Lifecycle','account_id'=>$accounts['svc-check'],'zone_id'=>'svc-check','fallback_origin'=>'origin.svc-check.test'],'test');
    $recordService=new ZoneRecords($db);$cache=new ZoneDns($db);$bulk=new BulkRecords($db,$cloud);
    $alias=fn($name)=>$configs->save('entries',['name'=>$name,'zone_id'=>$s,'record_name'=>$name,'kind'=>'ip','targets'=>['1.1.1.1']],'test');
    $unused=$alias('unused');$configs->delete('entries',$unused,'test');
    check($alias('unused')!==$unused,'never deployed entry deletion frees its hostname');
    $entry=$alias('edge');
    $create=function($name,$mode='dns_only',$extra=[])use($recordService,$z,$profile,$entry,$worker,$db,$service){
        $id=$recordService->create($z,$extra+['name'=>$name,'type'=>'A','source_ip'=>'9.9.9.9','source_prefix'=>'src-'.$name,
            'profile_id'=>$profile,'entry_id'=>$entry,'dns_mode'=>$mode],'test')['items'][0]['domain_id'];
        tick($worker,$db,8);
        check($service->detail($id)['status']==='active','lifecycle setup '.$name);
        return $id;
    };
    $at=fn($cf,$name)=>array_values(array_filter($cf->records,fn($r)=>$r['name']===$name.'.'.$cf->zoneName));
    $raw=fn($r)=>['id'=>'cf:'.$r['id'],'expected_fingerprint'=>ObservedDns::fingerprint([$r])];
    $id=$create('preferred','preferred');
    $oid=(int)$service->detail($id)['origin_id'];
    $cache->sync($z,$cloud,'test');$cache->sync($s,$cloud,'test');
    $route=$at($saas,'edge')[0];$source=$at($saas,'src-preferred')[0];
    $records=[$raw($source),$raw($route)];
    foreach([true,false] as $preview){
        $plan=$bulk->execute($s,compact('records','preview')+['action'=>'delete'],'test');
        check($plan['summary']['failed']===2&&$plan['items'][0]['error']['code']==='dns_in_use','raw entry and automatic source protected during '.($preview?'preview':'submit'));
    }
    $guarded=$bulk->execute($s,['action'=>'set_mode','records'=>[$raw($route)],'dns_mode'=>'proxied','preview'=>false],'test');
    check($guarded['summary']['failed']===1,'live alias proxy change blocked');
    $saas->records['same-name']=['id'=>'same-name','type'=>'TXT','name'=>$route['name'],'content'=>'unrelated','ttl'=>120];
    $cache->sync($s,$cloud,'test');
    $unrelated=$bulk->execute($s,['action'=>'delete','records'=>[$raw($saas->records['same-name'])],'preview'=>true],'test');
    check($unrelated['summary']['ready']===1,'same-name unrelated TXT not falsely blocked');
    $beforeScan=$cache->revision($z);$oldRecords=$cache->snapshot($z)['records'];
    $visitor=$at($dns,'preferred')[0];
    $removal=['action'=>'delete','records'=>[['id'=>$id,'expected_version'=>1]]];
    $planned=$bulk->execute($z,$removal+['preview'=>true],'test')['items'][0];
    check(strlen($planned['expected_rrset'])===64,'managed delete preview binds exact DNS');
    $bad=$bulk->execute($z,['action'=>'delete','preview'=>false,'records'=>[array_replace($planned,['expected_rrset'=>str_repeat('0',64)])]],'test');
    check($bad['summary']['failed']===1,'edited baseline cannot authorize deletion');
    $bulk->execute($z,['action'=>'delete','records'=>[$planned],'preview'=>false],'test');tick($worker,$db);
    check($service->detail($id)['deleted_at']&&!$at($dns,'preferred')&&!$at($saas,'src-preferred')&&$at($saas,'edge'),'remove deletes only owned visitor and source');
    check(!$recordService->records($z,1,50,'preferred.dns-check.test',true)['total']&&!$recordService->records($s,1,50,'src-preferred',true)['total'],'both affected zone caches refreshed');
    $cache->publishScan($z,$oldRecords,$beforeScan);
    check(!$recordService->records($z,1,50,'preferred.dns-check.test',true)['total'],'slow scan cannot republish pre-deletion DNS');
    check((bool)$db->value('SELECT deleted_at FROM origins WHERE id=?',[$oid]),'removed automatic origin archived');

    // Both jobs share a batch and an entry. Only the first DNS fingerprint changes.
    $shared=['entry_id'=>$alias('retry-edge')];
    $first=$create('retry-first','preferred',$shared);$second=$create('retry-second','preferred',$shared);
    $original=$at($dns,'retry-first')[0];
    $request=['action'=>'delete','records'=>[['id'=>$first,'expected_version'=>1],['id'=>$second,'expected_version'=>1]]];
    $plannedPair=$bulk->execute($z,$request,'test');
    $batch=$bulk->execute($z,['action'=>'delete','records'=>$plannedPair['items'],'preview'=>false],'test');
    check($batch['summary']['queued']===2,'queue two preferred removals together');
    $jobId=$batch['items'][0]['job_id'];
    $dns->records[$original['id']]['comment']='external edit';
    tick($worker,$db,2);
    $failed=$service->detail($first);
    check($failed['status']==='needs_attention'&&$failed['last_error']&&$failed['jobs'][0]['progress']['failure']['code']==='dns_external_change'
        &&$service->detail($second)['deleted_at']&&!$at($dns,'retry-second')&&$at($saas,'retry-edge'),'second removal succeeds without deleting the shared entry');
    $history=fn()=>$db->all('SELECT * FROM audit_logs WHERE domain_id=? ORDER BY id',[$first]);
    $before=$history();
    check(end($before)['event']==='job.error','failed removal has an audit record');
    $dns->records[$original['id']]=$original;
    $retry=fn()=>$service->action($first,'retry','test',$jobId,'needs_attention');
    check($retry()['job_id']===$jobId,'retry keeps the original removal job');
    $pending=$service->detail($first);$job=$pending['jobs'][0];
    check($pending['status']==='removing'&&$pending['last_error']===null&&$job['status']==='queued'&&$job['last_error']===null,
        'removal retry immediately clears current errors and shows removing in detail');
    foreach([false,true] as $includeExisting){
        $row=$recordService->records($z,1,50,$pending['hostname'],$includeExisting)['items'][0];
        check($row['status']==='removing'&&$row['last_error']===null,'removal retry is visible before worker execution in DNS list');
    }
    check(json_decode($job['context_json'],true)['batch_id']===$batch['batch_id']
        &&$job['progress']['failure']===$failed['jobs'][0]['progress']['failure'],'retry preserves the batch and historical failure');
    rejects($retry,409,'a stale retry cannot queue another removal');
    $after=$history();
    check(array_slice($after,0,count($before))===$before&&count($after)===count($before)+1&&end($after)['event']==='domain.retry',
        'removal retry preserves audit history and appends one retry');
    tick($worker,$db);
    check($service->detail($first)['deleted_at']&&!$at($dns,'retry-first')&&$at($saas,'retry-edge')
        &&count(array_filter($history(),fn($row)=>$row['event']==='domain.removed'))===1,'retried removal completes once and leaves the shared entry');
    foreach($configs->list()['origins'] as $o){if((int)$o['profile_id']===$profile){$configs->delete('origins',(int)$o['id'],'test');}}
    check($configs->references('profiles',$profile)===0,'no invisible profile blocker after withdrawal');
    $configs->delete('entries',$entry,'test');
    rejects(fn()=>$alias('edge'),409,'deployed shared alias remains reserved');
    $entry2=$alias('alternate');
    $a=$create('reuse','preferred',['entry_id'=>$entry2,'source_prefix'=>'src-preferred','source_ip'=>'9.9.9.10']);
    $entry3=$alias('third');
    $service->configure($a,['entry_id'=>$entry3],'test');tick($worker,$db,8);
    $configs->delete('entries',$entry2,'test');$live=$dns->records;
    rejects(fn()=>$service->action($a,'rollback','test'),422,'rollback to deleted target rejected before queueing');
    check($live===$dns->records&&$service->detail($a)['status']==='active'&&(int)$service->detail($a)['entry_id']===$entry3,'rejected rollback preserves current target');
    $direct=fn($name,$extra=[])=>$create($name,'dns_only',$extra+['entry_id'=>$entry3]);
    foreach(['id','ttl','tags','comment'] as $field){
        $d=$direct('drift-'.$field);
        $rr=$at($dns,'drift-'.$field)[0];$service->remove($d,['mode'=>'delete_records'],'test');
        unset($dns->records[$rr['id']]);
        $rr[$field]=match($field){'id'=>'outside','ttl'=>600,'tags'=>['external:changed'],default=>'external'};
        $dns->records[$rr['id']]=$rr;
        tick($worker,$db);
        check(isset($dns->records[$rr['id']])&&$service->detail($d)['status']==='needs_attention','queued managed deletion protects changed '.$field);
    }
    $guardRestore=$direct('restore-recreated');
    $replacement=$at($dns,'restore-recreated')[0];
    $service->remove($guardRestore,['mode'=>'restore'],'test');
    unset($dns->records[$replacement['id']]);$replacement['id']='changed-despite-same-comment';
    $dns->records[$replacement['id']]=$replacement;tick($worker,$db);
    check(isset($dns->records[$replacement['id']])&&$service->detail($guardRestore)['status']==='needs_attention','restore protects replacement even with copied panel comment');
    $dns->records['old']=['id'=>'old','name'=>'restore.dns-check.test','type'=>'A','content'=>'8.8.8.8','ttl'=>90,'proxied'=>false];
    $d=$direct('restore',['replace_existing'=>true]);$cache->sync($z,$cloud,'test');
    $service->remove($d,['mode'=>'restore'],'test');tick($worker,$db);
    $visible=$recordService->records($z,1,20,'restore.dns-check.test',true)['items'];
    check(count($visible)===1&&$visible[0]['record']['content']==='8.8.8.8','restored record visible without manual sync');
    $saas->records['future']=['id'=>'future','name'=>'future.svc-check.test','type'=>'A','content'=>'1.1.1.1','ttl'=>60,'proxied'=>false];
    $cache->sync($s,$cloud,'test');
    $queued=$bulk->execute($s,['records'=>[$raw($saas->records['future'])],'action'=>'delete','preview'=>false],'test')['items'][0]['operation_id'];
    $alias('future');tick($worker,$db);
    $ops=new DnsOperations($db,$cloud);
    check($ops->detail($queued)['status']==='needs_attention'&&isset($saas->records['future']),'executor rechecks new dependencies');
    rejects(fn()=>$ops->retry($queued,'test'),409,'manual DNS retry rechecks new dependencies');

    $cleanup=new AccountCleanup($db);$session=[];
    $preview=function($scope,$days=30)use($cleanup,&$session){return $cleanup->previewHistory('test',$session,compact('scope','days'));};
    $confirm=function($plan)use($cleanup,&$session){return $cleanup->confirmHistory('test',['confirm'=>true,'preview_token'=>$plan['preview_token']],$session);};
    $audit=$db->all('SELECT * FROM audit_logs ORDER BY id');
    $calls=count($saas->requests)+count($dns->requests);
    // Recreate an older cached delete, preserving an unrelated record at the same owner.
    $cached=$cache->snapshot($z)['records'];
    $sameOwner=['id'=>'mx-receipt','type'=>'MX','name'=>$visitor['name'],'content'=>'elsewhere.test','priority'=>20,'ttl'=>60];
    $cache->store($z,[...$cached,$visitor,$sameOwner]);
    $priorCount=count($cached);
    $ghost=$alias('old-unused');
    $db->run('UPDATE entries SET active=0,deleted_at=UTC_TIMESTAMP() WHERE id=?',[$ghost]);
    $db->run('UPDATE origins SET active=1,deleted_at=NULL WHERE id=?',[$oid]);
    $old=$preview('resources');
    check(in_array($ghost,array_column(array_filter($old['items'],fn($r)=>$r['kind']==='entries'),'id')),'legacy undeployed prefix preview');
    $db->run("UPDATE entries SET hostname='renamed-old.svc-check.test' WHERE id=?",[$ghost]);
    rejects(fn()=>$confirm($old),409,'same-count resource change invalidates preview');
    $confirmed=$confirm($preview('resources'));
    $left=$cache->snapshot($z)['records'];
    check(($confirmed['totals']['dns_records']??0)>=1&&count($left)===$priorCount+1
        &&!in_array($visitor['id'],array_column($left,'id'))&&in_array('mx-receipt',array_column($left,'id')),'legacy cleanup matches exact receipt only, preserving MX');
    check(!$db->value('SELECT hostname FROM entries WHERE id=?',[$ghost])&&$db->value('SELECT hostname FROM entries WHERE id=?',[$entry])==='edge.svc-check.test','release only unused prefix with no deployment');
    check($db->value('SELECT deleted_at FROM origins WHERE id=?',[$oid])===null,'active source with same name blocks historical archive');
    $unusedZone=$db->insert("INSERT INTO zones(account_id,cf_id,name,status) VALUES(?, 'lost-id','lost.test','unavailable')",[$accounts['dns-check']]);
    $cache->store($unusedZone,[['id'=>'lost','type'=>'TXT','name'=>'lost.test','content'=>'old-value']]);
    $db->run("UPDATE zones SET status='unavailable' WHERE id=?",[$z]);
    $stale=$preview('zones');
    check(in_array($unusedZone,array_column($stale['items'],'id'))&&in_array($z,array_column($stale['skipped'],'id'))&&!str_contains(json_encode($stale),'old-value'),'preview excludes protected zones and record contents');
    $db->run("UPDATE zones SET status='active' WHERE id=?",[$unusedZone]);
    rejects(fn()=>$confirm($stale),409,'reactivation aborts zone cleanup');
    $db->run("UPDATE zones SET status='unavailable' WHERE id=?",[$unusedZone]);
    $confirm($preview('zones'));
    check(!$db->value('SELECT value FROM settings WHERE name=?',[ZoneDns::revisionKey($unusedZone)])
        &&$db->value('SELECT value FROM settings WHERE name=?',[ZoneDns::revisionKey($z)]),
        'zone cleanup removes only the archived snapshot revision');
    check(!$cache->snapshot($unusedZone)['loaded']&&$cache->snapshot($z)['loaded']&&!in_array($unusedZone,array_column($recordService->zones()['items'],'id')),'hide only eligible unavailable zone and clear stale cache');
    $db->run("UPDATE zones SET status='active' WHERE id=?",[$z]);
    $retiredId=(int)$service->detail($d)['origin_id'];
    $db->run('UPDATE origins SET deleted_at=NULL,active=1 WHERE id=?',[$retiredId]);
    $legacy=$preview('resources');
    check(in_array($retiredId,array_column(array_filter($legacy['items'],fn($item)=>$item['kind']==='origins'),'id')),'old orphan automatic origin included');
    $confirm($legacy);
    check($db->value('SELECT deleted_at FROM origins WHERE id=?',[$retiredId])!==null,'confirmed historical orphan retired');
    $past='2020-01-01 00:00:00';
    foreach([1,2] as $n){
        $run=$db->insert("INSERT INTO discovery_runs(state,cursor_json,updated_at) VALUES('completed','{}',?)",[$past]);
        $db->run("INSERT INTO discovery_zones(run_id,position,zone_ref,account_id,account_name,zone_id,zone_name,read_saas,dns_status,hostnames_status,dns_json,hostnames_json,errors_json)
            VALUES(?,0,?,?,'Test','dns-check','dns-check.test',1,'completed','completed','[]','[]','{}')",[$run,$z,$accounts['dns-check']]);
        $scans[]=$run;
    }
    $op=$db->insert("INSERT INTO dns_operations(zone_ref,record_id,hostname,action,actor,before_json,options_json,status,updated_at) VALUES(?,'old','expired.test','delete','test','[{}]','{}','completed',?)",[$z,$past]);
    $request=new Auth($db);$reply=['zone_id'=>$z,'action'=>'delete','items'=>[['operation_id'=>$op,'before'=>'private-test-data']]];
    $request->idempotent('user:99','delete-historical',[],fn()=>$reply);
    $db->run("UPDATE idempotency_requests SET created_at=? WHERE owner='user:99' AND request_key='delete-historical'",[$past]);
    rejects(fn()=>$preview('history',0),422,'unsupported retention rejected');
    $plan=$preview('history');
    check(!str_contains(json_encode($plan),'private-test-data')&&isset($plan['totals']['operations'],$plan['totals']['responses'],$plan['totals']['runs']),'history preview redacts response details');
    $confirm($plan);
    rejects(fn()=>$request->idempotent('user:99','delete-historical',[],fn()=>throw new RuntimeException('write replayed')),409,'history purge preserves idempotency protection');
    check(!$db->value('SELECT id FROM discovery_runs WHERE id=?',[$scans[0]])&&$db->value('SELECT id FROM discovery_runs WHERE id=?',[$scans[1]]),'most recent scan retained');
    check($ops->detail($op)['before']===[]&&$ops->detail($queued)['before']!==[],'old completed details cleared but failed task still inspectable');
    check(!$preview('history')['preview_token'],'second history preview empty');
    check(count($dns->requests)+count($saas->requests)===$calls&&$audit===$db->all('SELECT * FROM audit_logs ORDER BY id LIMIT '.count($audit)),'cleanup is local and preserves every audit row');
})();
