<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Core\{Config, Crypto, Database};
use Panel\Services\{AccountCleanup, Audit, DomainConfig, HostnameRecheck, Installer, Settings, ZoneDns};

if (PHP_SAPI !== 'cli') { exit(1); }
require dirname(__DIR__).'/app/bootstrap.php';
require __DIR__.'/strict-diagnostics.php';

// The browser runner supplies an empty temporary directory and starts no Worker.
$dir=realpath((string)getenv('PANEL_STORAGE'));
$mode=$argv[1]??'';
$url=$argv[2]??'';
if (!$dir || !str_starts_with(basename($dir),'cf-panel-browser-') || scandir($dir)!==['.','..']
    || !in_array($mode,['empty','zones','single','multiple','inventory','moved'],true)
    || !preg_match('#^http://127\.0\.0\.1:[0-9]+$#D',$url)) {
    throw new RuntimeException('A new isolated browser fixture is required.');
}
// MySQL runs opt in explicitly and require one empty loopback database per fixture.
$prefix=getenv('TEST_BROWSER_MYSQL_PREFIX');
$input=['db_driver'=>'sqlite'];
if($prefix){
    if(!preg_match('/^[a-z0-9_]{1,36}$/D',$prefix)){throw new RuntimeException('Invalid fixture prefix');}
    $mysql=['driver'=>'mysql','host'=>'127.0.0.1','port'=>(int)getenv('TEST_DB_PORT'),
        'name'=>$prefix.'_'.$mode.'_test','user'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')];
    $initial=new Database($mysql);
    if($initial->value('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=?',[$mysql['name']])
        ||(int)$initial->value('SELECT @@innodb_lock_wait_timeout')>8){
        throw new RuntimeException('Use empty test databases with a short lock timeout');
    }
    foreach($mysql as $key=>$value){$input['db_'.$key]=$value;}
}
$installer=new Installer();
$installer->install($input+[
    'app_url'=>$url,'install_token'=>$installer->token(),
    'username'=>'browser-test','password'=>trim((string)fgets(STDIN)),
]);
$config=Config::read();
$db=new Database($config['db']);
$db->run("INSERT INTO settings(name,value) VALUES('preview_mode','1')");
if ($mode==='empty') { exit; }
if ($mode==='inventory') {
    // Duplicate IDs exercise the real retry cursor, hold and audit path without a provider.
    $db->run("INSERT INTO accounts(name,token_encrypted) VALUES('Isolated','unused')");
    $db->run("INSERT INTO zones(account_id,cf_id,name,status) VALUES(1,'fixture','inventory.test','active')");
    $record=['id'=>'dup','type'=>'A','name'=>'app.inventory.test','content'=>'192.0.2.42','ttl'=>60];
    // Enter the zone through a loaded snapshot so its initial DNS sync does not
    // consume the discovery fixture or produce its own, unrelated retry logs.
    (new ZoneDns($db))->store(1,[$record]);
    $db->run("INSERT INTO settings(name,value) VALUES('demo_inventory_json',?)",[json_encode([1=>['dns'=>[$record,$record]]])]);
    exit;
}

// Drive only this fixture connection's clock. Entries, deletion and the next
// snapshot must fall in distinct UTC seconds even on a fast CI runner.
if ($mode==='multiple') {
    $now=time()-2;
    if($db->driver==='sqlite'){
        $clock=static function()use(&$now):string{return gmdate('Y-m-d H:i:s',$now);};
        $registered=$db->pdo instanceof \Pdo\Sqlite
            ? $db->pdo->createFunction('current_timestamp',$clock,0)
            : $db->pdo->sqliteCreateFunction('current_timestamp',$clock,0); // PHP 8.3
        if(!$registered||$db->value('SELECT CURRENT_TIMESTAMP')!==$clock()){
            throw new RuntimeException('The SQLite fixture clock was not installed');
        }
    }else{$db->run('SET TIMESTAMP = '.$now);}
}
$cache=new ZoneDns($db);
$crypto=new Crypto($config['key']);
$accounts=[1=>'Account 1',2=>'Account 2'];
$zones=[1=>[1,'first.test'],2=>[2,'second.test']];
if ($mode==='multiple') {
    // The first account name matches a zone belonging to the second account.
    $accounts[1]='Second team';
    $accounts[3]='Empty team';
    $zones[3]=[1,'third.test'];
}
foreach ($accounts as $id=>$name) {
    $db->run('INSERT INTO accounts(id,name,token_encrypted) VALUES(?,?,?)',[$id,$name,$crypto->encrypt('browser-fixture-unused-'.$id)]);
}
foreach ($zones as $id=>[$account,$name]) {
    $db->run("INSERT INTO zones(id,account_id,cf_id,name,status) VALUES(?,?,?,?,'active')",[$id,$account,'zone-'.$id,$name]);
    $cache->store($id,[['id'=>'record-'.$id,'name'=>'www.'.$name,'type'=>'CNAME','content'=>'edge.example.test','proxied'=>false,'ttl'=>120]]);
    if ($mode==='zones'||($mode==='single'&&$id===2)||$id===3) { continue; }
    $db->run('INSERT INTO profiles(id,name,account_id,zone_id,zone_name,cname_target,fallback_origin) VALUES(?,?,?,?,?,?,?)',
        [$id,'Profile '.$id,$account,'zone-'.$id,$name,$id===1?'':'connect.'.$name,'origin.'.$name]);
}
if (in_array($mode,['zones','multiple'],true)) {
    $db->run("INSERT INTO accounts(id,name,active,token_encrypted,deleted_at)
        VALUES(11,'Legacy <b>example</b>',0,'',UTC_TIMESTAMP()),(12,'Busy account',0,'',UTC_TIMESTAMP())");
    $db->run("INSERT INTO zones(id,account_id,cf_id,name,status)
        VALUES(11,11,'zone-1','first.test','active'),(12,12,'zone-busy','busy.test','active')");
    $cache->store(11,[['id'=>'old-record','name'=>'old.first.test','type'=>'A','content'=>'1.1.1.1','proxied'=>false,'ttl'=>60]]);
    $db->run("INSERT INTO dns_operations(zone_ref,record_id,hostname,action,actor,before_json,options_json)
        VALUES(12,'pending','busy.test','update','test','[]','{}')");
}
if ($mode==='zones') {
    $db->run("INSERT INTO users(username,password_hash) SELECT 'other-admin',password_hash FROM users WHERE username='browser-test'");
    exit;
}
$db->run("INSERT INTO entries(id,name,kind,targets,routing_version) VALUES(1,'Preferred','cname',?,1)",[json_encode(['edge.example.test'])]);
$db->run("INSERT INTO origins(id,name,profile_id,mode,hostname) VALUES(1,'Fallback',1,'fallback','origin.first.test')");
(new Settings($db))->save(['profile_id'=>1,'dns_account_id'=>1,'entry_id'=>1,'origin_id'=>1],'browser-test');
if($mode==='moved'){
    // Reproduce the persisted beta.62 state after a second moved observation.
    // The last applied mode is DNS only, even though the observed record is a CNAME.
    $target=(new DomainConfig($db))->capture(['profile_id'=>1,'origin_id'=>1,'entry_id'=>1]);
    $previous=$target;
    $previous['dns_mode']='dns_only';
    $previous['origin']['source_ip']='1.1.1.1';
    $old=json_encode($previous);$new=json_encode($target);
    $db->run("INSERT INTO domains(hostname,profile_id,dns_account_id,dns_zone_id,entry_id,origin_id,
            status,hostname_status,ssl_status,cf_hostname_id,hostname_created,applied_config,last_error)
        VALUES ('again.first.test',1,1,'zone-1',1,1,'active','moved','active','owned',1,?,'Moved again'),
               ('stable.first.test',1,1,'zone-1',1,1,'active','not_required','not_required',NULL,0,?,NULL)",[$old,$old]);
    $version=(int)$db->value('SELECT routing_version FROM entries WHERE id=1');
    $db->run("INSERT INTO jobs(domain_id,kind,stage,status,last_error,context_json) VALUES
        (1,'change','change_diagnose','completed',NULL,'{}'),
        (1,'change','change_diagnose','needs_attention','Moved again',?)",[
        json_encode(['change_id'=>2,'entry_version'=>$version,'last_failure'=>['stage'=>'change_diagnose','code'=>'saas_moved','message'=>'Moved again']])]);
    $db->run("INSERT INTO domain_changes(domain_id,job_id,status,from_config,to_config,last_error)
        VALUES (1,1,'applied',?,?,NULL),(1,2,'applying',?,?,'Moved again')",[$new,$old,$old,$new]);
    $audit=new Audit($db);
    foreach(['saas.moved','domain.retry','saas.recheck_scheduled','saas.moved','job.error'] as $event){
        $audit->write('fixture',$event,'Historical '.$event,1,2);
    }
    $cache->store(1,[
        ['id'=>'again','type'=>'CNAME','name'=>'again.first.test','content'=>'edge.example.test','ttl'=>120,'proxied'=>false],
        ['id'=>'stable','type'=>'A','name'=>'stable.first.test','content'=>'1.1.1.1','ttl'=>120,'proxied'=>false],
    ]);
    exit;
}
$db->run("INSERT INTO domains(hostname,profile_id,dns_account_id,dns_zone_id,entry_id,origin_id,status,last_error)
    VALUES('app.first.test',1,1,'zone-1',1,1,'needs_attention','Fixture failure')");
$db->run("INSERT INTO jobs(domain_id,status,attempts,last_error,context_json) VALUES(1,'needs_attention',1,'Fixture failure',?)",[
    json_encode(['change_failure'=>['stage'=>'change_diagnose','code'=>'change_diagnostic_failed','message'=>'TLS 握手超时'],
        'restore_failure'=>['stage'=>'change_restore','code'=>'cloudflare_error','message'=>'Cloudflare 9207'],
        'https_attempts'=>[['stage'=>'diagnose','phase'=>'body','success'=>false,'failure_code'=>'body_timeout',
        'error'=>'已收到 HTTP 响应，读取正文超时','cf_ray'=>'abcdefab12345678-TST','http_status'=>200,'ttfb_ms'=>40,'total_ms'=>12000,'timeout_seconds'=>12]],
        'last_https_failure'=>['failure_code'=>'tls_timeout','error'=>'TLS 握手超时','curl_errno'=>28,'http_status'=>0,'total_ms'=>6000]])]);
if($mode==='single'){
    $pending=['id'=>'gone-53','name'=>'gone.first.test','type'=>'A','content'=>'192.0.2.53','ttl'=>60,'proxied'=>false];
    $cache->store(1,[...$cache->snapshot(1)['records'],$pending]);
    $operation=$db->insert("INSERT INTO dns_operations(zone_ref,record_id,hostname,action,actor,before_json,options_json,status,write_planned,last_error)
        VALUES(1,'gone-53','gone.first.test','delete','test',?,?,'failed',1,'Readback pending')",
        [json_encode([$pending]),json_encode(['selected_record'=>$pending])]);
    (new \Panel\Services\DnsGuard($db))->protect('del'.$operation,1,[]);
    (new Audit($db))->write('worker','job.error','Fixture failure',1,1);
    $message='Removal stopped after a DNS edit';
    $id=$db->insert("INSERT INTO domains(hostname,profile_id,dns_account_id,dns_zone_id,entry_id,origin_id,status,last_error)
        VALUES('retry.first.test',1,1,'zone-1',1,1,'needs_attention',?)",[$message]);
    $job=$db->insert("INSERT INTO jobs(domain_id,kind,stage,status,attempts,last_error,context_json)
        VALUES(?,'remove','remove','needs_attention',1,?,?)",[$id,$message,json_encode([
            'mode'=>'delete_records','last_failure'=>['stage'=>'remove','code'=>'dns_external_change','message'=>$message],
        ])]);
    (new Audit($db))->write('worker','job.error',$message,$id,$job);
}
if($mode==='multiple'){
    $db->run("INSERT INTO domains(hostname,profile_id,dns_account_id,dns_zone_id,entry_id,origin_id,status)
        VALUES('linked.first.test',1,1,'zone-1',1,1,'active')");
    $db->run("INSERT INTO jobs(domain_id,status) VALUES(2,'completed')");
    // Task 2 has fallen out of the latest 30 jobs. Its failure history is still queryable.
    $audit=new Audit($db);
    $audit->write('worker','job.error','Other domain failure',1,1);
    for($i=0;$i<31;$i++){
        $latest=$db->insert("INSERT INTO jobs(domain_id,status) VALUES(2,'completed')");
    }
    for($i=1;$i<=31;$i++){
        $audit->write('worker',$i===1?'change.auto_restore':'job.error','Old failure '.$i,2,2);
    }
    $audit->write('worker','dns.error','No associated job',2);
    for($i=33;$i<=65;$i++){
        $message=$i===65?'0 errors <img src=x onerror=alert(1)>':'Completed '.$i;
        if($i>=62&&$i<=64){
            $event=[62=>'dns.submitted',63=>'bulk.submitted',64=>'dns.retry'][$i];
            $members=[['domain_id'=>2,'job_id'=>$latest,'hostname'=>'linked.first.test']];
            if($i===63){$members[]=['domain_id'=>1,'job_id'=>1,'hostname'=>'app.first.test'];}
            $audit->write('browser-test',$event,$message,null,null,$members);
        }else{$audit->write('worker','diagnose.success',$message,2,$latest);}
    }
    // Capture the active configuration before syncing DNS. Lazy capture on the first
    // page load could otherwise bump updated_at past synced_at on slower runners.
    (new DomainConfig($db))->applied($db->one('SELECT * FROM domains WHERE id=2'));
    $db->run("INSERT INTO entries(name,kind,targets) VALUES('Other draft','cname',?)",[json_encode(['linked.first.test'])]);
    $db->run("INSERT INTO entries(name,kind,targets) VALUES('Draft <b>edge</b>','cname',?)",[json_encode(['www.first.test'])]);
    $db->run("INSERT INTO entries(name,kind,targets) VALUES('Removed <i>draft</i>','cname',?)",[json_encode(['removed.first.test'])]);
    $db->run("INSERT INTO entries(name,kind,targets) VALUES('Replacement draft','cname',?)",[json_encode(['removed.first.test'])]);
    $db->run("INSERT INTO entries(name,kind,targets) VALUES('Protected draft','cname',?)",[json_encode(['removed.first.test'])]);
    foreach([4=>null,6=>'external-host'] as $entry=>$remote){
        $db->run("INSERT INTO domains(hostname,profile_id,dns_account_id,dns_zone_id,entry_id,origin_id,status,adopted,cf_hostname_id,deleted_at)
            VALUES(?,1,1,'zone-1',?,1,'unmanaged',1,?,UTC_TIMESTAMP())",["archive-$entry.first.test",$entry,$remote]);
        if($remote){
            $cfg=(new DomainConfig($db))->capture(['profile_id'=>1,'origin_id'=>1,'entry_id'=>$entry]);
            $db->run('UPDATE domains SET applied_config=?,remote_json=? WHERE entry_id=?',
                [json_encode($cfg),json_encode(['id'=>$remote,'hostname'=>"archive-$entry.first.test"]),$entry]);
        }
    }
    $now++;
    if($db->driver==='mysql'){$db->run('SET TIMESTAMP = '.$now);}
    $recovered=$db->insert("INSERT INTO dns_operations(zone_ref,record_id,hostname,action,actor,before_json,options_json,status,write_planned)
        VALUES(1,'gone','removed.first.test','delete','test',?,?,'completed',1)",[
        json_encode([['id'=>'gone','name'=>'removed.first.test','type'=>'A','content'=>'192.0.2.37']]),json_encode(['entry_versions'=>[4=>1,6=>1],
            'worker_recovery'=>['count'=>2,'reason'=>'readback_unfinished','at'=>'2026-12-30T14:57:03Z']])]);
    $audit->write('worker','dns.recovery','DNS #'.$recovered.' removed.first.test · Worker 第 2 次中断恢复 · 上次只读核验未完成 · 2026-12-30T14:57:03Z · 仅核验原记录');
    $receipt=$db->value("SELECT created_at FROM dns_operations WHERE record_id='gone'");
    $previous=$cache->snapshot(1)['synced_at'];
    $session=[];
    $preview=(new AccountCleanup($db))->previewHistory('user:1',$session,['scope'=>'resources']);
    if($previous>=$receipt||$preview['preview_token']!==null){
        throw new RuntimeException('An older snapshot must not authorize cleanup of a later deletion');
    }
    // Publish the complete snapshot only after the simulated deletion receipt.
    $now++;
    if($db->driver==='mysql'){$db->run('SET TIMESTAMP = '.$now);}
    $cache->store(1,[...$cache->snapshot(1)['records'],['id'=>'linked','name'=>'linked.first.test','type'=>'CNAME',
        'content'=>'edge.example.test','proxied'=>false,'ttl'=>120]]);
    if($cache->snapshot(1)['synced_at']<=$receipt){
        throw new RuntimeException('The browser must exercise a snapshot from a later second than the deletion');
    }
    $db->run("INSERT INTO settings(name,value) VALUES('demo_inventory_json',?)",[json_encode([
        '1'=>['dns'=>$cache->snapshot(1)['records'],'hosts'=>[]]])]);
    // A beta.51 receipt in another zone survives a hold on the first zone.
    $entry=$db->insert("INSERT INTO entries(name,kind,targets,active,deleted_at)
        VALUES('Archived','cname',?,0,UTC_TIMESTAMP())",[json_encode(['gone.second.test'])]);
    $cfg=(new DomainConfig($db))->capture(['profile_id'=>1,'origin_id'=>1,'entry_id'=>$entry]);
    $domain=$db->insert("INSERT INTO domains(hostname,profile_id,dns_account_id,dns_zone_id,entry_id,origin_id,status,adopted,cf_hostname_id,deleted_at,applied_config)
        VALUES('legacy.second.test',1,2,'zone-2',?,1,'unmanaged',1,'legacy-provider-id',UTC_TIMESTAMP(),?)",[$entry,json_encode($cfg)]);
    $d=$db->one('SELECT d.*,e.target_version FROM domains d JOIN entries e ON e.id=d.entry_id WHERE d.id=?',[$domain]);
    $db->run('INSERT INTO settings(name,value) VALUES(?,?)',['saas_absent_'.$domain,json_encode([
        'domain'=>$domain,'binding'=>HostnameRecheck::binding($d),'demo'=>true,'name'=>$d['hostname'],
        'host'=>$d['cf_hostname_id'],'dns'=>2,'nonce'=>bin2hex(random_bytes(16))])]);
}
