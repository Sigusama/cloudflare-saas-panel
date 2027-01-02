<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require __DIR__.'/strict-diagnostics.php';
require __DIR__.'/FakeCloudflare.php';

use Panel\Core\{Config, Crypto, Database, Validator, AppException};
use Panel\Services\{Installer, Cloud, Configuration, DomainService, Audit, DnsChanges, Diagnostics,DomainConfig,Settings};
use Panel\Auth\Auth;
use Panel\Jobs\Worker;

$passed=0;
function check(bool $condition,string $name):void { global $passed;if (!$condition) { throw new RuntimeException('FAIL '.$name); }$passed++;echo "PASS $name\n"; }
function rejects(callable $operation,int $status,string $name):void { try { $operation(); }catch(AppException $e) { check($e->status===$status,$name);return; }throw new RuntimeException('FAIL '.$name.' did not reject'); }
function tick(Worker $worker,Database $db,int $count=1):void { for($i=0;$i<$count;$i++) { $db->run('UPDATE jobs SET run_at=UTC_TIMESTAMP()');$worker->once(); } }

try {
    require __DIR__.'/i18n.php';
    check(Validator::hostname(' APP.Example.COM. ')==='app.example.com','hostname normalization');
    check(Validator::hostname('测试.example')==='xn--0zwm56d.example','IDN normalization');
    rejects(fn()=>Validator::hostname('*.example.com'),422,'wildcard rejected');
    rejects(fn()=>Validator::publicIp('127.0.0.1'),422,'loopback rejected');
    rejects(fn()=>Validator::publicIp('::ffff:127.0.0.1'),422,'mapped private IPv6 rejected');
    check(!Validator::zoneMatches('badexample.com','example.com'),'zone label boundary');
    $key=base64_encode(random_bytes(32));$crypto=new Crypto($key);$encrypted=$crypto->encrypt('private-token');
    check($encrypted!=='private-token'&&$crypto->decrypt($encrypted)==='private-token','credential roundtrip');
    $raw=base64_decode($encrypted);$raw[20]=chr(ord($raw[20])^1);
    rejects(fn()=>$crypto->decrypt(base64_encode($raw)),500,'ciphertext tampering rejected');
    $storage=BASE_PATH.'/work/test-storage-'.bin2hex(random_bytes(5));mkdir($storage,0700,true);putenv('PANEL_STORAGE='.$storage);
    $installer=new Installer();$installToken=$installer->token();
    $driver=getenv('TEST_DB_DRIVER')?:'mysql';
    check(!in_array(false,$installer->checks($driver),true),'runtime requirements');
    $input=['db_driver'=>$driver,'app_url'=>'http://127.0.0.1:18080'];
    if ($driver==='mysql') {
        $dbConfig=['host'=>getenv('TEST_DB_HOST')?:'127.0.0.1','port'=>(int)(getenv('TEST_DB_PORT')?:13316),'name'=>getenv('TEST_DB_NAME')?:'cf_panel_test','user'=>getenv('TEST_DB_USER')?:'root','password'=>getenv('TEST_DB_PASSWORD')?:''];
        if (!str_ends_with($dbConfig['name'],'_test')) { throw new RuntimeException('Use a dedicated database whose name ends with _test'); }
        $initial=new Database($dbConfig);
        if ((int)$initial->value('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=?',[$dbConfig['name']])>0) { throw new RuntimeException('Test database must be empty; tests never drop existing tables'); }
        foreach ($dbConfig as $field=>$value) { $input['db_'.$field]=$value; }
    }
    if ($driver==='sqlite') {
        rejects(fn()=>new Database(['driver'=>'sqlite']),503,'SQLite runtime refuses to create a missing database');
        check(!is_file(Config::storage('panel.sqlite3')),'runtime leaves a missing SQLite database absent');
    }
    $installer->install($input+['install_token'=>$installToken,'username'=>'test-admin','password'=>'test-only-password-2026']);
    check(Config::installed(),'installer completes with lock');
    rejects(fn()=>$installer->install([]),409,'reinstallation refused');
    $originalKey=Config::read()['key'];unlink(Config::storage('installed.lock'));$recoveryToken=$installer->token();
    $recovery=$input+['install_token'=>$recoveryToken,'username'=>'must-not-replace-admin','password'=>'must-not-replace-password'];
    $otherDriver=$driver==='sqlite'?'mysql':'sqlite';
    if ($installer->drivers()[$otherDriver]) {
        rejects(fn()=>$installer->install(['db_driver'=>$otherDriver]+$recovery),409,'recovery cannot replace an existing configuration with another database engine');
    }
    if ($driver==='sqlite') {
        $sqliteFile=Config::storage('panel.sqlite3');
        rename($sqliteFile,$sqliteFile.'.saved');
        try {
            rejects(fn()=>$installer->install($recovery),503,'recovery refuses to recreate a missing SQLite database');
            check(!is_file($sqliteFile)&&Config::read()['key']===$originalKey,'missing database recovery preserves the original key and leaves the database absent');
        } finally { rename($sqliteFile.'.saved',$sqliteFile); }
    } else {
        $original=Config::read();
        rejects(fn()=>$installer->install(['db_name'=>'wrong_empty_test']+$recovery),409,'missing installation lock never authorizes switching MySQL databases');
        check(Config::read()===$original&&!Config::installed(),'wrong database leaves config, encryption key and missing lock untouched');
    }
    $original=file_get_contents(Config::storage('config.php'));
    $wrong=Config::read();$wrong['key']=base64_encode(random_bytes(32));
    try{
        Config::atomicWrite(Config::storage('config.php'),"<?php return ".var_export($wrong,true).";");
        rejects(fn()=>$installer->install($recovery),409,'wrong key cannot restore an installation lock');
    }finally{Config::atomicWrite(Config::storage('config.php'),$original);}
    $installer->install($recovery);
    check(Config::installed()&&Config::read()['key']===$originalKey,'interrupted installer recovers without rotating key');
    $db=new Database(Config::read()['db']);$crypto=new Crypto(Config::read()['key']);
    $db->migrate();check((int)$db->value('SELECT COUNT(*) FROM migrations')===count($db->migrationFiles()),'migrations are repeatable');
    require __DIR__.'/schema-readiness.php';
    if ($driver==='sqlite') {
        $other=new Database(Config::read()['db']);
        check(is_file(Config::storage('panel.sqlite3'))&&(int)$db->value('PRAGMA foreign_keys')===1,'SQLite stores data privately and enforces foreign keys');
        check($db->acquireLock('test')&&$db->acquireLock('test')&&!$other->acquireLock('test'),'SQLite locks exclude other connections and allow re-entry');
        $db->releaseLock('test');
        check(!$other->acquireLock('test'),'SQLite lock remains held until final release');
        $db->releaseLock('test');
        check($other->acquireLock('test'),'another SQLite connection can take the released lock');
        $other->releaseLock('test');
        $other->run('PRAGMA busy_timeout=0');
        $db->transaction(function () use ($other): void {
            try { $other->transaction(fn() => null); }
            catch (PDOException $e) { check($other->isBusy($e),'SQLite detects a competing writer before reading transactional state'); return; }
            throw new RuntimeException('Competing SQLite writer unexpectedly acquired the transaction');
        });
        check($other->transaction(fn() => true),'SQLite releases the writer lock on commit');
    }
    check(password_verify('test-only-password-2026',$db->value('SELECT password_hash FROM users LIMIT 1')),'admin password hashed');
    $saas=new FakeCloudflare('zone-saas','saas.test');$dns=new FakeCloudflare('zone-customer','customer.test');
    $clients=[];$cloud=new Cloud($db,$crypto,function(int $id)use(&$clients){return $clients[$id];});$configs=new Configuration($db,$crypto,$cloud);
    $account1=$configs->save('accounts',['name'=>'SaaS','token'=>str_repeat('a',40)],'test');$account2=$configs->save('accounts',['name'=>'DNS','token'=>str_repeat('b',40)],'test');$clients[$account1]=$saas;$clients[$account2]=$dns;
    require __DIR__.'/cloudflare-credentials.php';
    $configs->sync($account1);$configs->sync($account2);
    check(count($configs->list()['zones'])===2,'cross-account zones synchronized');
    check(!str_contains(Validator::json($configs->list()),str_repeat('a',40)),'config never returns token');
    $profile=$configs->save('profiles',['name'=>'SaaS config','account_id'=>$account1,'zone_id'=>'zone-saas','cname_target'=>'saas.saas.test','fallback_origin'=>'origin.saas.test'],'test');
    $entry=$configs->save('entries',['name'=>'Public entry','kind'=>'cname','targets'=>['edge.public.test']],'test');
    $origin=$configs->save('origins',['name'=>'Default origin','profile_id'=>$profile,'mode'=>'fallback'],'test');
    $custom=$configs->save('origins',['name'=>'Custom','profile_id'=>$profile,'mode'=>'custom','hostname'=>'cn.saas.test'],'test');
    check($db->value('SELECT hostname FROM origins WHERE id=?',[$custom])==='cn.saas.test','custom origin hostname saved');
    $input=['hostnames'=>['app.customer.test'],'profile_id'=>$profile,'dns_account_id'=>$account2,'entry_id'=>$entry,'origin_id'=>$origin,'replace_existing'=>true];
    $auth=new Auth($db);$service=new DomainService($db);
    $result=$auth->idempotent('api:1','test-batch',$input,fn()=>$service->create($input,'test'));
    $repeat=$auth->idempotent('api:1','test-batch',array_reverse($input,true),fn()=>throw new RuntimeException('must not run'));
    check($result===$repeat&&(int)$db->value('SELECT COUNT(*) FROM domains')===1,'API idempotency returns original task');
    rejects(fn()=>$auth->idempotent('api:1','test-batch',$input+['other'=>true],fn()=>[]),409,'idempotency mismatch refused');
    if($driver==='mysql'){
        $db->run("UPDATE idempotency_requests SET legacy_ci=1 WHERE owner='api:1' AND request_key='test-batch'");
        check($auth->idempotent('api:1','TEST-BATCH',$input,fn()=>throw new RuntimeException('legacy replay'))===$result,
            'a pre-upgrade MySQL key still protects case-variant retries');
        rejects(fn()=>$auth->idempotent('api:1','TEST-BATCH',['other'=>true],fn()=>[]),409,'legacy case variant cannot apply new payload');
    }
    $id=$result['items'][0]['domain_id'];
    $dns->records['original-a']=['id'=>'original-a','name'=>'app.customer.test','type'=>'A','content'=>'8.8.8.8','ttl'=>300,'proxied'=>true,'comment'=>'existing service'];
    $dns->records['original-txt']=['id'=>'original-txt','name'=>'_acme-challenge.app.customer.test','type'=>'TXT','content'=>'other-certificate-value','ttl'=>300];
    $fakeDiagnostics=new class extends Diagnostics { public function check(string $hostname,array $options=[]):array { return ['success'=>true,'hostname'=>$hostname,'http_status'=>200,'source'=>'test double']; } };
    $worker=new Worker($db,$cloud,$fakeDiagnostics);
    tick($worker,$db,3);
    check((int)$db->value("SELECT COUNT(*) FROM verification_records WHERE owned=1 AND status='present'")===2,'ownership and certificate TXT created separately');
    $saas->ready=true;tick($worker,$db,4);
    check($db->value('SELECT status FROM domains WHERE id=?',[$id])==='active','onboarding completes');
    check((int)$db->value("SELECT COUNT(*) FROM verification_records WHERE status='deleted'")===2,'temporary TXT automatically deleted');
    check(isset($dns->records['original-txt']),'unrelated TXT preserved');
    check(count(array_filter($dns->records,fn($r)=>$r['name']==='app.customer.test'&&$r['content']==='edge.public.test'))===1,'public CNAME applied');
    check((int)$db->value("SELECT COUNT(*) FROM audit_logs WHERE event='txt.deleted'")===2,'TXT cleanup audit recorded');
    $saas->ready=false;$saas->order=2;$db->run('UPDATE domains SET next_check_at=UTC_TIMESTAMP() WHERE id=?',[$id]);tick($worker,$db);
    check((int)$db->value("SELECT COUNT(*) FROM verification_records WHERE value='certificate-token-2' AND status='present'")===1,'renewal TXT recreated');
    $saas->ready=true;tick($worker,$db,4);
    check((int)$db->value("SELECT COUNT(*) FROM verification_records WHERE value='certificate-token-2' AND status='deleted'")===1,'renewal TXT cleaned');
    $service->action($id,'rollback','test');tick($worker,$db);
    check($db->value('SELECT status FROM domains WHERE id=?',[$id])==='rolled_back','rollback completes across intermediate CNAME changes');
    check(count(array_filter($dns->records,fn($r)=>$r['name']==='app.customer.test'&&$r['type']==='A'&&$r['content']==='8.8.8.8'&&$r['ttl']===300&&$r['proxied']))===1,'original DNS attributes restored');
    check(isset($dns->records['original-txt']),'rollback preserves unrelated TXT');
    check($saas->hostnames===[],'only panel-created hostname removed');
    $requeued=$service->create($input,'test');check($requeued['items'][0]['job_id']>$result['items'][0]['job_id'],'rolled-back domain can be onboarded again');
    $db->run("UPDATE jobs SET status='cancelled' WHERE id=?",[$requeued['items'][0]['job_id']]);
    $db->run("UPDATE domains SET status='rolled_back' WHERE id=?",[$id]);
    $reuseInput=$input;$reuseInput['hostnames']=['reuse.customer.test'];$saas->ready=false;
    $dns->records['reuse-txt']=['id'=>'reuse-txt','name'=>'_cf-custom-hostname.reuse.customer.test','type'=>'TXT','content'=>'ownership-token','ttl'=>60];
    $reuse=$service->create($reuseInput,'test');tick($worker,$db,3);$saas->ready=true;tick($worker,$db,4);
    check(isset($dns->records['reuse-txt']),'preexisting matching TXT not deleted');
    $lostInput=$input;$lostInput['hostnames']=['lost.customer.test'];$saas->ready=false;
    $lost=$service->create($lostInput,'test');tick($worker,$db);$dns->loseCreateResponse=true;tick($worker,$db);tick($worker,$db,2);
    check(count(array_filter($dns->records,fn($r)=>$r['name']==='lost.customer.test'))===1,'unknown API result reconciled without duplicate DNS');
    $saas->ready=true;tick($worker,$db,3);$dns->failDelete=true;tick($worker,$db);
    check($db->value('SELECT cleanup_status FROM domains WHERE id=?',[$lost['items'][0]['domain_id']])==='cleanup_pending','cleanup failure remains pending');
    $dns->failDelete=false;tick($worker,$db);
    check($db->value('SELECT cleanup_status FROM domains WHERE id=?',[$lost['items'][0]['domain_id']])==='completed','cleanup resumes after transient failure');
    $customInput=$input;$customInput['hostnames']=['custom.customer.test'];$customInput['origin_id']=$custom;
    $saas->records['custom-origin']=['id'=>'custom-origin','name'=>'cn.saas.test','type'=>'A','content'=>'8.8.4.4','ttl'=>1,'proxied'=>true];
    $saas->ready=false;$saas->includeOwnership=false;
    $customResult=$service->create($customInput,'test');tick($worker,$db,3);
    $customId=$customResult['items'][0]['domain_id'];$remoteId=$db->value('SELECT cf_hostname_id FROM domains WHERE id=?',[$customId]);
    check($saas->hostnames[$remoteId]['custom_origin_server']==='cn.saas.test','selected independent origin sent to SaaS');
    check((int)$db->value('SELECT COUNT(*) FROM verification_records WHERE domain_id=?',[$customId])===1,'O2O without ownership TXT continues certificate verification');
    $customTxt=$db->one('SELECT * FROM verification_records WHERE domain_id=?',[$customId]);
    $dns->records[$customTxt['record_id']]['content']='externally-edited-token';
    $saas->ready=true;tick($worker,$db,4);
    check(isset($dns->records[$customTxt['record_id']])&&$db->value('SELECT status FROM verification_records WHERE id=?',[$customTxt['id']])==='external_change','cleanup protects externally changed TXT');
    $service->action($customId,'rollback','test');
    foreach($dns->records as &$record){if($record['name']==='custom.customer.test'){$record['content']='external.public.test';}}unset($record);
    tick($worker,$db);
    check($db->value('SELECT status FROM domains WHERE id=?',[$customId])==='rollback_failed','rollback detects external DNS change');
    check(count(array_filter($dns->records,fn($r)=>$r['name']==='custom.customer.test'&&$r['content']==='external.public.test'))===1,'external DNS change preserved');
    $plannedInput=$input;$plannedInput['hostnames']=['planned.customer.test'];$planned=$service->create($plannedInput,'test');$plannedId=$planned['items'][0]['domain_id'];$plannedJob=$planned['items'][0]['job_id'];
    $plannedChange=$db->insert("INSERT INTO dns_changes(domain_id,job_id,account_id,zone_id,action,purpose,after_json) VALUES(?,?,?,?,'create','routing',?)",[$plannedId,$plannedJob,$account2,'zone-customer',Validator::json(['name'=>'planned.customer.test','type'=>'CNAME','content'=>'not-executed.test','ttl'=>60,'proxied'=>false,'comment'=>'test-intent'])]);
    $service->action($plannedId,'rollback','test');tick($worker,$db);
    check($db->value('SELECT state FROM dns_changes WHERE id=?',[$plannedChange])==='cancelled'&&!array_filter($dns->records,fn($r)=>$r['name']==='planned.customer.test'),'rollback cancels unexecuted intent without creating DNS');
    $token=$auth->createToken(['name'=>'Read only','scopes'=>['domains:read']],'user:1');
    check(!str_contains((string)$db->value('SELECT token_hash FROM api_tokens WHERE id=?',[$token['id']]),$token['key']),'API key only stored as digest');
    $_SERVER['HTTP_AUTHORIZATION']='Bearer '.$token['key'];check($auth->identity('domains:read')==='api:'.$token['id'],'valid API scope accepted');
    rejects(fn()=>$auth->identity('domains:write',true),403,'read-only key cannot mutate');
    $db->run('UPDATE api_tokens SET revoked_at=UTC_TIMESTAMP() WHERE id=?',[$token['id']]);
    rejects(fn()=>$auth->identity('domains:read'),401,'revoked API key refused');
    unset($_SERVER['HTTP_AUTHORIZATION']);
    for($i=0;$i<2;$i++){$auth->limit('rate-test',2);}rejects(fn()=>$auth->limit('rate-test',2),429,'rate limiting enforced');
    $switchId=$reuse['items'][0]['domain_id'];
    $beforeSnapshot=$service->detail($switchId)['applied_config'];
    $configs->update('entries',$entry,['name'=>'Updated public entry','targets'=>['updated.public.test']],'test');
    check($service->detail($switchId)['applied_config']===$beforeSnapshot,'editing used preset preserves applied domain snapshot');
    $ipEntry=$configs->save('entries',['name'=>'Dual stack','kind'=>'ip','targets'=>['104.16.0.1','2606:4700::1111']],'test');
    $switch=$service->configure($switchId,['entry_id'=>$ipEntry,'origin_id'=>$custom,'expected_version'=>$service->detail($switchId)['config_version']],'test');
    check($db->value('SELECT status FROM domains WHERE id=?',[$switchId])==='changing','switch has an explicit pending state');
    $saas->losePatchResponse=true;tick($worker,$db,2);tick($worker,$db,3);
    $switched=$service->detail($switchId);
    check($switched['status']==='active'&&(int)$switched['entry_id']===$ipEntry&&(int)$switched['origin_id']===$custom,'entry and origin switch completes after unknown PATCH result');
    check(count(array_filter($dns->records,fn($r)=>$r['name']==='reuse.customer.test'&&in_array($r['type'],['A','AAAA'],true)))===2,'CNAME switched to dual-stack IP records');
    $switchRemote=$saas->hostnames[$switched['cf_hostname_id']];
    check($switchRemote['custom_origin_server']==='cn.saas.test','new independent origin is applied');
    rejects(fn()=>$service->configure($switchId,['entry_id'=>$entry,'expected_version'=>1],'test'),409,'stale domain revision rejected');
    $db->run("UPDATE domains SET last_error='Earlier warning' WHERE id=?",[$switchId]);
    $hostCount=count($saas->hostnames);$service->action($switchId,'rollback','test');
    $restoring=$service->detail($switchId);
    check($restoring['status']==='changing'&&$restoring['last_error']===null&&$restoring['jobs'][0]['kind']==='change_rollback',
        'manual configuration rollback clears the previous error when queued');
    tick($worker,$db);
    check($service->detail($switchId)['applied_config']===$beforeSnapshot,'single-change rollback restores old preset values');
    check(count($saas->hostnames)===$hostCount&&empty($saas->hostnames[$switched['cf_hostname_id']]['custom_origin_server']),'single-change rollback keeps hostname and restores fallback origin');
    check(count(array_filter($dns->records,fn($r)=>$r['name']==='reuse.customer.test'&&$r['content']==='edge.public.test'))===1,'rollback restores original CNAME instead of edited preset');
    $applyEdited=$service->configure($switchId,['entry_id'=>$entry,'origin_id'=>$origin],'test');tick($worker,$db,4);
    check($service->detail($switchId)['applied_config']['entry']['targets']===json_encode(['updated.public.test'],JSON_UNESCAPED_SLASHES),'same preset ID can explicitly apply revised targets');
    $failureDiagnostics=new class extends Diagnostics { public function check(string $hostname,array $options=[]):array { return ['success'=>($options['keyword']??'')!=='force-fail','error'=>'模拟新配置内容检查失败','http_status'=>200]; } };
    $failureWorker=new Worker($db,$cloud,$failureDiagnostics);
    $oldApplied=$service->detail($switchId)['applied_config'];
    $failedSwitch=$service->configure($switchId,['entry_id'=>$ipEntry,'origin_id'=>$custom,'check'=>['keyword'=>'force-fail']],'test');tick($failureWorker,$db,5);
    check($service->detail($switchId)['status']==='active'&&$service->detail($switchId)['applied_config']===$oldApplied,'failed switch automatically restores prior active config');
    check($db->value('SELECT status FROM domain_changes WHERE id=?',[$failedSwitch['change_id']])==='rolled_back','automatic restoration is recorded per change');
    check((int)$db->value("SELECT COUNT(*) FROM audit_logs WHERE event='change.auto_restore'")===1,'failed switch restoration is audited');
    $unused=$configs->save('entries',['name'=>'Unused','kind'=>'standard'],'test');
    $configs->update('entries',$unused,['active'=>false],'test');
    check(!(bool)$db->value('SELECT active FROM entries WHERE id=?',[$unused]),'preset can be disabled');
    $configs->delete('entries',$unused,'test');
    check(!array_filter($configs->list()['entries'],fn($r)=>(int)$r['id']===$unused),'deleted preset hidden while history retained');
    rejects(fn()=>$configs->delete('entries',$entry,'test'),409,'referenced preset deletion rejected');
    $pausedSwitch=$service->configure($switchId,['entry_id'=>$ipEntry,'origin_id'=>$origin],'test');
    $configs->update('entries',$ipEntry,['active'=>false],'test');
    check($db->value('SELECT status FROM jobs WHERE id=?',[$pausedSwitch['job_id']])==='paused','disabling pending target pauses switch');
    $configs->update('entries',$ipEntry,['active'=>true],'test');$service->action($switchId,'resume','test');tick($worker,$db,4);
    check((int)$service->detail($switchId)['entry_id']===$ipEntry,'re-enabled preset resumes pending switch');
    $configs->update('accounts',$account2,['token'=>str_repeat('c',40)],'test');
    check($crypto->decrypt($db->value('SELECT token_encrypted FROM accounts WHERE id=?',[$account2]))===str_repeat('c',40),'credential rotation updates encrypted token');
    rejects(fn()=>$configs->update('profiles',$profile,['fallback_origin'=>'other.saas.test'],'test'),409,'shared SaaS routing cannot silently change used domains');
    $settings=new Settings($db);$settings->save(['profile_id'=>$profile,'dns_account_id'=>$account2,'entry_id'=>$entry,'origin_id'=>$origin,'check'=>['path'=>'/health','statuses'=>[200],'keyword'=>'ok']],'test');
    $defaultsDomain=$service->create(['hostnames'=>['defaults.customer.test']],'test');$defaultsId=$defaultsDomain['items'][0]['domain_id'];
    check($service->detail($defaultsId)['applied_config']['check']['path']==='/health','new domain inherits persisted defaults and diagnostics');
    $settings->save(['entry_id'=>$ipEntry],'test');check((int)$service->detail($defaultsId)['entry_id']===$entry,'default update does not mutate existing domains');
    rejects(fn()=>DomainConfig::checkOptions(['path'=>'//127.0.0.1/private']),422,'diagnostic path cannot change origin');
    check(Diagnostics::matchesResponse(200,'health: ok',['statuses'=>[200],'keyword'=>'ok']),'diagnostic keyword assertion succeeds');
    check(!Diagnostics::matchesResponse(200,'unexpected',['statuses'=>[200],'keyword'=>'ok']),'diagnostic keyword mismatch fails');
    rejects(fn()=>Validator::boolean('false'),422,'string boolean cannot authorize DNS replacement');
    rejects(fn()=>$auth->idempotent('api:1','test-batch',$input,fn()=>[],'PATCH /api/v1/domains/1'),409,'idempotency key is bound to method and route');
    $service->action($defaultsId,'cancel','test');
    $removalInput=$input;$removalInput['hostnames']=['remove.customer.test'];$removalInput['check']=['path'=>'/','statuses'=>[200],'keyword'=>''];
    $removal=$service->create($removalInput,'test');$removalId=$removal['items'][0]['domain_id'];tick($worker,$db,6);
    $removalHost=$service->detail($removalId)['cf_hostname_id'];
    $service->remove($removalId,['mode'=>'restore'],'test');tick($worker,$db);
    check($service->detail($removalId)['deleted_at']!==null&&isset($saas->hostnames[$removalHost]),'restore removal archives management while retaining cloud hostname');
    check(!array_filter($dns->records,fn($r)=>$r['name']==='remove.customer.test'),'restore removal returns DNS to pre-onboarding baseline');
    $reimport=$service->create($removalInput,'test');tick($worker,$db,6);
    check($service->detail($removalId)['deleted_at']===null&&$service->detail($removalId)['status']==='active','archived domain can rejoin management with matching config');
    $reimportHost=$service->detail($removalId)['cf_hostname_id'];$service->remove($removalId,['mode'=>'delete_remote'],'test');tick($worker,$db);
    check(!isset($saas->hostnames[$reimportHost]),'explicit removal can delete a previously retained panel-owned hostname');
    $saas->hostnames['external-host']=['id'=>'external-host','hostname'=>'reused-remove.customer.test'];
    $externalInput=$removalInput;$externalInput['hostnames']=['reused-remove.customer.test'];$external=$service->create($externalInput,'test');$externalId=$external['items'][0]['domain_id'];tick($worker,$db,6);
    $service->remove($externalId,['mode'=>'delete_remote'],'test');tick($worker,$db);
    check(isset($saas->hostnames['external-host']),'remove never deletes a reused cloud hostname');
    $ownInput=$input;$ownInput['hostnames']=['own-remove.customer.test'];$ownInput['check']=['path'=>'/','statuses'=>[200],'keyword'=>''];
    $own=$service->create($ownInput,'test');$ownId=$own['items'][0]['domain_id'];tick($worker,$db,6);$ownHost=$service->detail($ownId)['cf_hostname_id'];
    $service->remove($ownId,['mode'=>'delete_remote'],'test');tick($worker,$db);
    check(!isset($saas->hostnames[$ownHost])&&$service->detail($ownId)['deleted_at']!==null,'explicit remote removal deletes only panel-created hostname');
    $oldToken=$crypto->decrypt($db->value('SELECT token_encrypted FROM accounts WHERE id=?',[$account1]));
    $configs->update('accounts',$account1,['active'=>false],'test');
    check((new Settings($db))->read()['profile_id']===null,'disabled SaaS account clears dependent defaults');
    rejects(fn()=>$service->create($input,'test'),422,'disabled SaaS credential blocks new onboarding');
    $configs->update('accounts',$account1,['active'=>true],'test');
    $configs->update('accounts',$account1,['name'=>'Renamed account','token'=>''],'test');
    check($crypto->decrypt($db->value('SELECT token_encrypted FROM accounts WHERE id=?',[$account1]))===$oldToken,'empty token edit preserves encrypted credential');
    rejects(fn()=>DomainConfig::checkOptions('invalid'),422,'malformed diagnostic options rejected as validation error');
    $probeOptions=Diagnostics::forConfig($switched['applied_config']);
    check(!empty($probeOptions['_require_all'])&&count($probeOptions['_connect_ips'])===2,'explicit IP entry diagnostics check every selected address');
    $cnameProbe=Diagnostics::forConfig($beforeSnapshot);
    check($cnameProbe['_connect_hostname']==='edge.public.test','CNAME diagnostics test the selected target instead of stale domain resolution');
    $uncertainInput=$removalInput;$uncertainInput['hostnames']=['unknown-create.customer.test'];$uncertain=$service->create($uncertainInput,'test');$uncertainId=$uncertain['items'][0]['domain_id'];
    $saas->loseHostnameResponse=true;tick($worker,$db,7);
    check($service->detail($uncertainId)['status']==='active'&&!(bool)$service->detail($uncertainId)['hostname_created'],'unknown hostname creation response is reconciled without claiming ownership');
    $uncertainHost=$service->detail($uncertainId)['cf_hostname_id'];$service->remove($uncertainId,['mode'=>'delete_remote'],'test');tick($worker,$db);
    check(isset($saas->hostnames[$uncertainHost]),'uncertain cloud ownership prevents automatic hostname deletion');
    $batch=$removalInput;$batch['hostnames']=['bad?domain','batch-valid.customer.test'];$batchResult=$service->create($batch,'test');
    check(isset($batchResult['items'][0]['error'])&&!empty($batchResult['items'][1]['job_id']),'batch validation isolates invalid hostname from valid tasks');
    $repeatedBatch=$service->create($batch,'test');check(!empty($repeatedBatch['items'][1]['reused'])&&$repeatedBatch['items'][1]['job_id']===$batchResult['items'][1]['job_id'],'duplicate submission reuses existing queued domain');
    $unusedAccount=$configs->save('accounts',['name'=>'Disposable credential','token'=>str_repeat('z',40)],'test');$configs->delete('accounts',$unusedAccount,'test');
    check(!$db->one('SELECT * FROM accounts WHERE id=?',[$unusedAccount]),'deleting an unused account removes the credential row');
    check(!array_filter($configs->list()['accounts'],fn($row)=>(int)$row['id']===$unusedAccount),'deleted account hidden while audit identity is retained');
    require __DIR__.'/zone-transfer.php';
    require __DIR__.'/dns-modes.php';
    require __DIR__.'/bulk-records.php';
    require __DIR__.'/saas-discovery.php';
    require __DIR__.'/targets-origins.php';
    require __DIR__.'/entry-aliases.php';
    require __DIR__.'/saas-inventory.php';
    require __DIR__.'/adoption-validation.php';
    require __DIR__.'/existing-dns.php';
    require __DIR__.'/dns-actions.php';
    require __DIR__.'/preferred-onboarding.php';
    require __DIR__.'/saas-availability.php';
    require __DIR__.'/zone-accounts.php';
    require __DIR__.'/panel-settings.php';
    require __DIR__.'/zone-management.php';
    require __DIR__.'/failure-recovery.php';
    require __DIR__.'/account-cleanup.php';
    require __DIR__.'/account-history.php';
    require __DIR__.'/deletion-lifecycle.php';
    require __DIR__.'/deletion-recreate.php';
    require __DIR__.'/entry-withdrawal.php';
    require __DIR__.'/delete-references.php';
    require __DIR__.'/https-diagnostics.php';
    require __DIR__.'/entry-health.php';
    require __DIR__.'/maintenance.php';
    require __DIR__.'/dns-pagination.php';
    require __DIR__.'/inventory-retry.php';
    require __DIR__.'/dns-concurrency.php';
    require __DIR__.'/dns-timeout.php';
    require __DIR__.'/audit-pages.php';
    require __DIR__.'/legacy-dns.php';
    require __DIR__.'/entry-references.php';
    require __DIR__.'/hostname-recheck.php';
    require __DIR__.'/review-55.php';
    require __DIR__.'/entry-revisions.php';
    require __DIR__.'/change-recovery.php';
    require __DIR__.'/audit-links.php';
    require __DIR__.'/review-66.php';
    require __DIR__.'/origin-readback.php';
    require __DIR__.'/moved-recovery.php';
    require __DIR__.'/worker-watchdog.php';
    echo "\n$passed checks passed with $driver and simulated Cloudflare.\n";
} catch (\Throwable $e) { fwrite(STDERR,$e->getMessage()."\n".$e->getTraceAsString()."\n");exit(1); }
