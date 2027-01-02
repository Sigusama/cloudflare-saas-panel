<?php
// SPDX-License-Identifier: AGPL-3.0-only
$reviewKey=requestHttp('/api/admin/tokens','POST',['name'=>'Public API contract review','scopes'=>['config:read','domains:read','domains:write','logs:read']],$headers)['json']['data'];
$issuedKeys[]=$reviewKey['id'];$reviewAuth=['Authorization: Bearer '.$reviewKey['key']];
$reviewConfig=requestHttp('/api/v1/config','GET',null,$reviewAuth,false);
expectHttp($reviewConfig['status']===200&&$reviewConfig['json']['data']['version']===\Panel\Core\Version::current(),'public config version matches release and excludes authentication material');
expectHttp(!str_contains($reviewConfig['text'],'token_encrypted')&&!str_contains($reviewConfig['text'],$reviewKey['key']),'public config excludes stored credentials and caller API key');
$spec=requestHttp('/openapi.json','GET',null,[],false);
expectHttp($spec['status']===200&&($spec['json']['openapi']??'')==='3.1.1'&&($spec['json']['info']['version']??'')===\Panel\Core\Version::current(),'anonymous OpenAPI document is downloadable and versioned');
$reviewCreate=requestHttp('/api/v1/domains','POST',[...$payload,'hostnames'=>['contract-'.bin2hex(random_bytes(5)).'.customer.test']],$reviewAuth,false);
expectHttp($reviewCreate['status']===202&&!empty($reviewCreate['json']['data']['items'][0]['job_id']),'API review creates an isolated onboarding task');
$reviewDomain=(int)$reviewCreate['json']['data']['items'][0]['domain_id'];$reviewJob=(int)$reviewCreate['json']['data']['items'][0]['job_id'];
$movedPath='/api/admin/domains/moved/';
$movedInput=['domain_id'=>$reviewDomain,'job_id'=>$reviewJob];
$originPath='/api/admin/domains/origin/';
foreach(['rewrite','abandon'] as $decision){
    $originInput=$movedInput+['action'=>$decision];
    $originConfirm=['action'=>$decision,'confirm'=>true,'preview_token'=>'absent'];
    expectHttp(requestHttp($originPath.'preview','POST',$originInput,$reviewAuth,false)['status']===403,'public token denied origin preview '.$decision);
    expectHttp(requestHttp($originPath.'confirm','POST',$originConfirm,$reviewAuth,false)['status']===403,'public token denied origin decision '.$decision);
    expectHttp(requestHttp($originPath.'preview','POST',$originInput,$headers)['status']===409,'unrelated onboarding cannot be reviewed '.$decision);
    expectHttp(requestHttp($originPath.'confirm','POST',$originConfirm,$headers)['status']===409,'session preview required '.$decision);
}
expectHttp(requestHttp($movedPath.'preview','POST',$movedInput,$reviewAuth,false)['status']===403,'public API token cannot preview administrator recovery');
expectHttp(requestHttp($movedPath.'confirm','POST',['confirm'=>true,'preview_token'=>'absent'],$reviewAuth,false)['status']===403,'public API token cannot confirm administrator recovery');
expectHttp(requestHttp($movedPath.'preview','POST',$movedInput,$headers)['status']===409,'administrator cannot recover unrelated or unowned resources');
expectHttp(requestHttp($movedPath.'confirm','POST',['confirm'=>true,'preview_token'=>'absent'],$headers)['status']===409,'administrator recovery requires an unexpired session preview');
$reviewJobResponse=requestHttp('/api/v1/jobs/'.$reviewJob,'GET',null,$reviewAuth,false);
expectHttp($reviewJobResponse['status']===200&&(int)$reviewJobResponse['json']['data']['domain_id']===$reviewDomain,'public job endpoint returns the exact queued task');
expectHttp($reviewJobResponse['json']['data']['progress']['retry_limit']===8,'job endpoint documents the automatic retry ceiling');
$savedContext=$database->value('SELECT context_json FROM jobs WHERE id=?',[$reviewJob]);
$reviewContext=json_decode($savedContext??'{}',true);
$reviewContext['origin_readback']=['binding'=>'internal-only','stage'=>'change_origin','scheduled'=>2,'due_ms'=>(time()+5)*1000,'confirmed'=>false];
$database->run('UPDATE jobs SET context_json=? WHERE id=?',[json_encode($reviewContext),$reviewJob]);
$checking=requestHttp('/api/v1/jobs/'.$reviewJob,'GET',null,$reviewAuth,false);
$originProgress=$checking['json']['data']['progress']['origin_readback'];
expectHttp($originProgress['status']==='pending_verification'&&$originProgress['recovery_count']===0
    &&$originProgress['intent_at']===null&&$originProgress['receipt_at']===null&&$originProgress['last_recovery_at']===null,
    'beta.67 readback exposes no invented receipt or recovery');
expectHttp($originProgress['scheduled']===2&&$originProgress['limit']===3&&!$originProgress['confirmed']
    &&$originProgress['next_check']&&!str_contains($checking['text'],'internal-only')
    &&$checking['json']['data']['progress']['retry_count']===0,'origin readback progress is independent of retries and excludes the private binding');
$detailChecking=requestHttp('/api/v1/domains/'.$reviewDomain,'GET',null,$reviewAuth,false);
expectHttp($detailChecking['json']['data']['jobs'][0]['progress']['origin_readback']===$originProgress
    &&!str_contains($detailChecking['text'],'internal-only'),'domain and job responses share the sanitized origin check');
$stamp=gmdate('c');
$reviewContext['origin_readback']+=['intent_at'=>$stamp,'receipt_at'=>$stamp,'in_flight'=>'readback_unfinished',
    'recovery'=>['count'=>2,'reason'=>'receipt_unverified','stage'=>'change_origin','at'=>$stamp]];
$database->run('UPDATE jobs SET context_json=? WHERE id=?',[json_encode($reviewContext),$reviewJob]);
foreach(['/api/v1/jobs/'.$reviewJob,'/api/v1/domains/'.$reviewDomain] as $path){
    $view=requestHttp($path,'GET',null,$reviewAuth,false);
    $data=$view['json']['data'];$seen=($data['jobs'][0]??$data)['progress']['origin_readback'];
    expectHttp($seen['recovery_count']===2&&$seen['last_recovery_reason']==='receipt_unverified'&&$seen['last_recovery_at']===$stamp
        &&$seen['last_recovery_stage']==='change_origin'&&$seen['intent_at']===$stamp&&$seen['receipt_at']===$stamp
        &&$seen['status']==='pending_verification'&&!$seen['confirmed']&&!str_contains($view['text'],'in_flight')
        &&!str_contains($view['text'],'internal-only'),'receipt and takeover are separate from confirmation in '.$path);
}
$database->run('UPDATE jobs SET context_json=? WHERE id=?',[$savedContext,$reviewJob]);
foreach(['pause','resume','pause','retry','cancel'] as $reviewAction){expectHttp(requestHttp('/api/v1/domains/'.$reviewDomain.'/'.$reviewAction,'POST',[],$reviewAuth,false)['status']===202,'public task control accepts supported transition: '.$reviewAction);}
expectHttp(requestHttp('/api/v1/domains/'.$reviewDomain.'/diagnose','POST',[],$reviewAuth,false)['status']===409,'diagnosis cannot obscure a cancelled onboarding job');
// Preview mode has no worker. Model a completed installation for active-only actions.
$database->run("UPDATE jobs SET status='completed' WHERE id=?",[$reviewJob]);
$database->run("UPDATE domains SET status='active' WHERE id=?",[$reviewDomain]);
foreach(['diagnose','cancel','rollback'] as $reviewAction){expectHttp(requestHttp('/api/v1/domains/'.$reviewDomain.'/'.$reviewAction,'POST',[],$reviewAuth,false)['status']===202,'public task control accepts supported transition: '.$reviewAction);}
foreach(['event=auth.login&hostname=0','event=auth.login&actor=0','event=auth%25login','event=auth_login'] as $literal){
    $filtered=requestHttp('/api/v1/logs?'.$literal,'GET',null,$reviewAuth,false);
    expectHttp($filtered['status']===200&&$filtered['json']['data']['total']===0,'literal public log filter '.$literal);
}
$filteredLogs=requestHttp('/api/v1/logs?domain_id='.$reviewDomain.'&event=domain.&page=1&per_page=2','GET',null,$reviewAuth,false);
expectHttp($filteredLogs['status']===200&&count($filteredLogs['json']['data']['items'])<=2&&!array_filter($filteredLogs['json']['data']['items'],fn($row)=>(int)$row['domain_id']!==$reviewDomain||!str_starts_with($row['event'],'domain.')),'public log filters and pagination return only the requested domain events');
expectHttp(requestHttp('/api/v1/logs?since=invalid-date','GET',null,$reviewAuth,false)['status']===422,'public logs reject invalid date filters');
foreach(['/api/v1/jobs/999999999','/api/v1/domains/999999999','/api/v1/dns-operations/999999999'] as $missingPath){expectHttp(requestHttp($missingPath,'GET',null,$reviewAuth,false)['status']===404,'public missing resource returns 404: '.$missingPath);}
expectHttp(requestHttp('/api/v1/config','POST',[],$reviewAuth,false)['status']===404,'unsupported public method returns the documented error');
$database->run("UPDATE dns_operations SET status='failed',attempts=1 WHERE id=?",[$operationId]);
$dnsProgress=requestHttp('/api/v1/dns-operations/'.$operationId,'GET',null,$reviewAuth,false)['json']['data']['progress'];
expectHttp($dnsProgress['failure_count']===1&&$dnsProgress['retry_count']===0&&!$dnsProgress['retry_pending'],'DNS operation exposes first failure without claiming a retry');
$disabledRetry=requestHttp('/api/v1/dns-operations/'.$operationId.'/retry','POST',[],$reviewAuth,false);
expectHttp($disabledRetry['status']===422&&$database->value('SELECT status FROM dns_operations WHERE id=?',[$operationId])==='failed','retry leaves a disabled DNS account and its task untouched');
expectHttp(requestHttp('/api/admin/accounts/'.$rawAccount,'PATCH',['active'=>true],$headers)['status']===200,'restore fixture DNS access before the authorized retry');
$retryDns=requestHttp('/api/v1/dns-operations/'.$operationId.'/retry','POST',[],$reviewAuth,false);
expectHttp($retryDns['status']===202&&(int)$retryDns['json']['data']['operation_id']===$operationId,'public API retries failed DNS operations using the original baseline');
$dnsHost=$database->value('SELECT hostname FROM dns_operations WHERE id=?',[$operationId]);
$submittedBatch=$updateQueued['json']['data']['batch_id'];
foreach(['dns.submitted'=>'任务 #'.$operationId.'；','dns.retry'=>'任务 #'.$operationId.'，','bulk.submitted'=>$submittedBatch] as $event=>$needle){
    $read=requestHttp('/api/v1/logs?hostname='.rawurlencode($dnsHost).'&event='.$event.'&per_page=100','GET',null,$reviewAuth,false);
    expectHttp($read['status']===200&&count(array_filter($read['json']['data']['items'],
        fn($item)=>$item['event']===$event&&str_contains($item['message'],$needle)))===1,'hostname filter includes one original '.$event);
}
expectHttp(requestHttp('/api/v1/dns-operations/'.$operationId.'/retry','POST',[],$reviewAuth,false)['status']===409,'DNS retry rejects a second transition while already queued');
requestHttp('/api/admin/accounts/'.$rawAccount,'PATCH',['active'=>false],$headers);
requestHttp('/api/v1/domains/'.$reviewDomain,'DELETE',['mode'=>'forget'],$reviewAuth,false);
$fixtureName='cleanup-'.bin2hex(random_bytes(5)).'.customer.test';
$fixture=requestHttp('/api/v1/domains','POST',[...$payload,'hostnames'=>[$fixtureName]],$reviewAuth,false)['json']['data']['items'][0];
$fid=(int)$fixture['domain_id'];$jid=(int)$fixture['job_id'];
$database->run("UPDATE jobs SET status='needs_attention',attempts=1,last_error='fixture failure' WHERE id=?",[$jid]);
$initial=requestHttp('/api/v1/jobs/'.$jid,'GET',null,$reviewAuth,false)['json']['data']['progress'];
expectHttp(requestHttp('/api/v1/domains/'.$fid.'/retry','POST',[
    'expected_job_id'=>$jid,'expected_job_status'=>'needs_attention','restore_fingerprint'=>str_repeat('a',64)
],$reviewAuth,false)['status']===409,'a normal retry cannot approve a nonexistent DNS restoration');
expectHttp($initial['failure_count']===1&&$initial['retry_count']===0&&!$initial['retry_pending'],'first failure counts zero automatic retries on the job endpoint');
$database->run("UPDATE jobs SET status='waiting' WHERE id=?",[$jid]);
$backoff=requestHttp('/api/v1/jobs/'.$jid,'GET',null,$reviewAuth,false)['json']['data']['progress'];
expectHttp($backoff['failure_count']===1&&$backoff['retry_count']===0&&$backoff['retry_pending'],'queued retry is distinct from an executed retry');
$database->run("UPDATE jobs SET status='failed',attempts=9,checks=2881,last_error='fixture failure' WHERE id=?",[$jid]);
$database->run("UPDATE domains SET status='rolled_back',hostname_status='active',ssl_status='active' WHERE id=?",[$fid]);
$withdrawn=requestHttp('/api/v1/domains/'.$fid,'GET',null,$reviewAuth,false)['json']['data'];
$overview=requestHttp('/api/v1/domains?per_page=100','GET',null,$reviewAuth,false)['json']['data']['items'];
$overviewRow=array_column($overview,null,'id')[$fid];
expectHttp($withdrawn['hostname_status']==='not_required'&&$withdrawn['ssl_status']==='not_required'&&$overviewRow['hostname_status']==='not_required'&&$overviewRow['ssl_status']==='not_required','HTTP detail and list reset stale beta.26 verification state');
expectHttp($database->value('SELECT ssl_status FROM domains WHERE id=?',[$fid])==='active','legacy status normalization on GET does not write to storage');
$database->run("UPDATE domains SET status='failed' WHERE id=?",[$fid]);
$url='/api/v1/domains/'.$fid;
$failedDetail=requestHttp($url,'GET',null,$reviewAuth,false)['json']['data'];
expectHttp($failedDetail['recovery']['cleanup_job_id']===$jid&&$failedDetail['jobs'][0]['progress']['failure_count']===9&&$failedDetail['jobs'][0]['progress']['retry_count']===8,'HTTP domain recovery exposes nine failures and eight retries');
expectHttp(requestHttp($url.'/rollback','POST',['expected_job_id'=>$jid+1],$reviewAuth,false)['status']===409,'stale rollback is refused by the HTTP API');
expectHttp(requestHttp($url.'/retry','POST',['expected_job_id'=>$jid,'expected_job_status'=>'failed'],$reviewAuth,false)['status']===202,'HTTP retry restarts a failed onboarding job');
expectHttp((int)$database->value('SELECT checks FROM jobs WHERE id=?',[$jid])===0,'HTTP retry clears the exhausted validation counter');
$manual=requestHttp('/api/v1/jobs/'.$jid,'GET',null,$reviewAuth,false)['json']['data']['progress'];
expectHttp($manual['failure_count']===0&&$manual['retry_count']===0&&!$manual['retry_pending'],'HTTP manual retry starts fresh counters');
$database->run("UPDATE jobs SET status='needs_attention',last_error='Onboarding failed' WHERE id=?",[$jid]);
$database->run("UPDATE domains SET status='needs_attention',last_error='Onboarding failed' WHERE id=?",[$fid]);
expectHttp(requestHttp($url.'/retry','POST',[],$reviewAuth,false)['status']===429,'HTTP retry cooldown is enforced');
$deleteInput=['mode'=>'delete_records','expected_job_id'=>$jid];
$deleteHeaders=[...$reviewAuth,'Idempotency-Key: first-cleanup-'.bin2hex(random_bytes(8))];
expectHttp(requestHttp($url,'DELETE',['expected_job_id'=>$jid+1]+$deleteInput,$reviewAuth,false)['status']===409
    &&$database->value('SELECT last_error FROM domains WHERE id=?',[$fid])==='Onboarding failed',
    'HTTP rejected cleanup keeps the current error');
$deleted=requestHttp($url,'DELETE',$deleteInput,$deleteHeaders,false);
expectHttp($deleted['status']===202&&$deleted['json']['data']['cleanup_job_id']===$jid,'failed-record deletion queues scoped cleanup over HTTP');
$cleanupId=(int)$deleted['json']['data']['job_id'];
$replayed=requestHttp($url,'DELETE',$deleteInput,$deleteHeaders,false);
expectHttp($replayed['status']===202&&$replayed['json']['data']===$deleted['json']['data']
    &&(int)$database->value("SELECT COUNT(*) FROM audit_logs WHERE domain_id=? AND event='domain.cleanup_queued'",[$fid])===1,
    'HTTP first cleanup replay adds no duplicate task or audit');
$queuedDetail=requestHttp($url,'GET',null,$reviewAuth,false)['json']['data'];
$queuedList=requestHttp('/api/v1/domains','GET',null,$reviewAuth,false)['json']['data'];
$queuedRow=array_column($queuedList['items'],null,'id')[$fid];
expectHttp($queuedRow['status']==='removing'&&$queuedRow['last_error']===null&&$queuedRow['job_status']==='queued'
    &&$queuedDetail['status']==='removing'&&$queuedDetail['last_error']===null&&$queuedDetail['jobs'][0]['last_error']===null
    &&$queuedDetail['jobs'][0]['progress']['delete_after_cleanup']&&$queuedDetail['jobs'][1]['last_error']==='Onboarding failed',
    'HTTP first cleanup clears current list and detail errors and retains the failed job');
expectHttp(requestHttp($url,'DELETE',['mode'=>'delete_records','expected_job_id'=>$jid],$reviewAuth,false)['status']===409,'a second cleanup request cannot act on a newer job');
expectHttp(requestHttp($url,'DELETE',['mode'=>'forget'],$reviewAuth,false)['status']===409,'cannot bypass a pending cleanup over HTTP');
// Simulate exhausted retries while the preview Worker is disabled.
$database->run("UPDATE jobs SET status='failed',attempts=9,last_error='Cleanup failed' WHERE id=?",[$cleanupId]);
$database->run("UPDATE domains SET status='rollback_failed',last_error='Cleanup failed' WHERE id=?",[$fid]);
$retryHeaders=[...$reviewAuth,'Idempotency-Key: cleanup-'.bin2hex(random_bytes(8))];
$retryInput=['expected_job_id'=>$cleanupId,'expected_job_status'=>'failed'];
$retryCleanup=requestHttp($url.'/retry','POST',$retryInput,$retryHeaders,false);
expectHttp($retryCleanup['status']===202&&(int)$retryCleanup['json']['data']['job_id']===$cleanupId,'HTTP removal retry reuses the failed cleanup job');
$retryReplay=requestHttp($url.'/retry','POST',$retryInput,$retryHeaders,false);
expectHttp($retryReplay['status']===202&&(int)$database->value("SELECT COUNT(*) FROM audit_logs WHERE job_id=? AND event='domain.retry'",[$cleanupId])===1,'HTTP cleanup retry replay writes only one audit event');
$retryDetail=requestHttp($url,'GET',null,$reviewAuth,false)['json']['data'];
$retryList=requestHttp('/api/v1/domains','GET',null,$reviewAuth,false)['json']['data'];
$retryRow=array_column($retryList['items'],null,'id')[$fid];
expectHttp($retryRow['status']==='removing'&&$retryRow['last_error']===null&&$retryRow['job_status']==='queued'
    &&$retryDetail['status']==='removing'&&$retryDetail['last_error']===null&&$retryDetail['jobs'][0]['last_error']===null,
    'HTTP domain list and detail agree before the removal Worker runs');
requestHttp($url.'/cancel','POST',[],$reviewAuth,false);
expectHttp(requestHttp($url,'DELETE',['mode'=>'forget'],$reviewAuth,false)['status']===202,'cancelled fixture with no writes can be archived');
$logOnly=requestHttp('/api/admin/tokens','POST',['name'=>'Public logs scope review','scopes'=>['logs:read']],$headers)['json']['data'];$issuedKeys[]=$logOnly['id'];
expectHttp(requestHttp('/api/v1/logs','GET',null,['Authorization: Bearer '.$logOnly['key']],false)['status']===200&&requestHttp('/api/v1/domains','GET',null,['Authorization: Bearer '.$logOnly['key']],false)['status']===403,'logs-only API key reads logs but cannot read domains');
// Query historical failures with a logs-only key. A later success must not hide an earlier error.
$logAuth=['Authorization: Bearer '.$logOnly['key']];
$auditReview=new \Panel\Services\Audit($database);
// The same installation runs this suite again after restart and replacement.
// Each run needs its own hostname because earlier audits must remain searchable.
$recoveryHost='recovery-'.bin2hex(random_bytes(8)).'.test';
$recoveredId=$database->insert("INSERT INTO dns_operations(zone_ref,record_id,hostname,action,actor,before_json,options_json,status,write_planned)
    VALUES(?,'recovered-54',?,'delete','test','[]',?,'completed',1)",[$rawZone,$recoveryHost,
        json_encode(['worker_recovery'=>['count'=>1,'reason'=>'delete_unconfirmed','at'=>'2026-12-30T14:56:41Z']])]);
$auditReview->write('worker','dns.recovery','DNS #'.$recoveredId.' '.$recoveryHost.' · Worker 第 1 次中断恢复 · 删除结果尚未提交 · 2026-12-30T14:56:41Z · 仅核验原记录');
$recoverLog=requestHttp('/api/v1/logs?errors_only=1&hostname='.$recoveryHost.'&event=dns.recovery','GET',null,$logAuth,false)['json']['data'];
expectHttp($recoverLog['total']===1&&$recoverLog['items'][0]['event']==='dns.recovery'
    &&str_starts_with($recoverLog['items'][0]['message'],'DNS #'.$recoveredId.' '.$recoveryHost.' '),
    'logs-only API finds interrupted DNS operations by hostname and error filter');
$stats=requestHttp('/api/v1/dns-operations/'.$recoveredId,'GET',null,$reviewAuth,false)['json']['data']['progress'];
expectHttp($stats['recovery_count']===1&&$stats['last_recovery_reason']==='delete_unconfirmed'&&$stats['last_recovery_at']==='2026-12-30T14:56:41Z'
    &&$stats['failure_count']===0&&$stats['retry_count']===0,'public DNS detail distinguishes recovery from failure and retry');
$actor='audit-review-'.$reviewDomain;
$auditReview->write($actor,'job.error','First failure token=private-test-value',$reviewDomain,$reviewJob);
$auditReview->write($actor,'change.auto_restore','Switch failed',$reviewDomain,$reviewJob);
$auditReview->write($actor,'dns.error','DNS failure',$reviewDomain);
$auditReview->write($actor,'onboard.completed','Completed with 0 errors',$reviewDomain,$reviewJob);
$auditReview->write($actor,'job.error','Another domain',$fid,$jid);
$logPath='/api/v1/logs?domain_id='.$reviewDomain.'&actor='.$actor;
$readAudit=static fn(string $query)=>requestHttp($logPath.$query,'GET',null,$logAuth,false)['json']['data'];
$errorsPage=$readAudit('&errors_only=1&per_page=2');
expectHttp($errorsPage['total']===3&&array_column($errorsPage['items'],'event')===['dns.error','change.auto_restore'],
    'error filter runs before pagination, includes unassigned DNS errors and excludes successes');
$anchor=$errorsPage['items'][0]['id'];
$auditReview->write($actor,'job.error','Concurrent append',$reviewDomain,$reviewJob);
$older=$readAudit('&errors_only=1&per_page=2&page=2&max_id='.$anchor);
expectHttp($older['page']===2&&$older['total']===3&&count($older['items'])===1
    &&$older['items'][0]['event']==='job.error'&&str_contains($older['items'][0]['message'],'[redacted]'),
    'appending an audit does not shift anchored pages or reveal private data');
$taskErrors=$readAudit('&job_id='.$reviewJob.'&errors_only=1&max_id='.$anchor);
expectHttp($taskErrors['total']===2&&array_column($taskErrors['items'],'event')===['change.auto_restore','job.error'],
    'task and error filters intersect and preserve historical failures');
expectHttp($readAudit('&errors_only=1&event=job.')['total']===2&&$readAudit('&errors_only=0')['total']===5
    &&$readAudit('&job_id='.$jid)['total']===0,'fresh reads include appends and a foreign job cannot escape domain scope');
$watch='&job_id='.$reviewJob.'&errors_only=1&after_id='.$anchor;
$count=$readAudit($watch.'&count_only=1');
$added=$readAudit($watch.'&max_id='.$count['latest_id']);
expectHttp($count['total']===1&&$count['items']===[]&&$count['latest_id']>$anchor
    &&array_column($added['items'],'message')===['Concurrent append'],'filtered log count and bounded new page agree');
$updates='/api/admin/domains/'.$reviewDomain.'/log-updates?after_id='.$count['latest_id'].'&errors_only=1';
expectHttp(requestHttp($updates,'GET',null,$reviewAuth,false)['status']===403
    &&requestHttp($updates,'GET',null,$logAuth,false)['status']===403
    &&requestHttp($updates,'GET',null,[],false)['status']===401,'task label polling requires an administrator session');
$summary=requestHttp($updates)['json']['data'];
expectHttp($summary['total']===0&&$summary['latest_id']===null&&!isset($summary['items'])
    &&$summary['jobs']===$database->all('SELECT id,stage,status FROM jobs WHERE domain_id=? ORDER BY id DESC LIMIT 30',[$reviewDomain])
    &&!isset($count['jobs']),'empty update returns only local task labels without changing the public log response');
$foreign=requestHttp($updates.'&job_id='.$jid.'&domain_id='.$fid)['json']['data'];
expectHttp($foreign['jobs']===$summary['jobs']&&$foreign['total']===0&&!in_array($jid,array_column($foreign['jobs'],'id'))
    &&requestHttp($updates.'&job_id=invalid')['status']===422,'job label lookup stays within the domain and validates supplied IDs');
$none=$readAudit('&count_only=1&after_id='.$count['latest_id']);
expectHttp($none['total']===0&&$none['latest_id']===null&&$readAudit('&count_only=1&after_id=0')['total']===5,
    'new log count accepts an empty baseline and reports no matching ID for an empty range');
foreach(['errors_only=2','max_id=-1','job_id=invalid','domain_id=0','after_id=-1','after_id=bad','count_only=2'] as $invalid){
    expectHttp(requestHttp('/api/v1/logs?'.$invalid)['status']===422,'invalid audit filters fail closed: '.$invalid);
}
$limit=max(10,min(1000,(int)(getenv('API_RATE_LIMIT')?:60)));$window=intdiv(time(),60);
foreach([$window,$window+1] as $bucketWindow){$database->run('INSERT INTO api_rate_limits(bucket,hits,expires_at) VALUES(?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 2 MINUTE)) ON DUPLICATE KEY UPDATE hits=VALUES(hits)',['api:'.$logOnly['id'].':'.$bucketWindow,$limit]);}
$limited=requestHttp('/api/v1/logs','GET',null,['Authorization: Bearer '.$logOnly['key']],false);
expectHttp($limited['status']===429&&($limited['json']['error']['code']??'')==='rate_limited'&&(bool)array_filter($limited['headers'],fn($line)=>preg_match('/^Retry-After: (?:[1-9]|[1-5]\d|60)\s*$/i',$line)),'API rate limiting returns 429, stable code and bounded Retry-After');
requestHttp('/api/admin/tokens/'.$reviewKey['id'].'/revoke','POST',[],$headers);
requestHttp('/api/admin/tokens/'.$logOnly['id'].'/revoke','POST',[],$headers);
