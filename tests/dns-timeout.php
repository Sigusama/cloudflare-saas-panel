<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
use Panel\Core\{AppException,Config,Database,Validator};
use Panel\Services\{AccountCleanup,BulkRecords,Cloud,ObservedDns,SaasInventory,ZoneDns};
use Panel\Jobs\Worker;

// A separate PHP process acquires the actual SQLite writer / InnoDB row lock.
// Zero duration means hold until the caller observes all bounded attempts fail.
function holdDnsTestLock(Database $db,string $kind,int $id,int $ms=0):Closure
{
    $args=[PHP_BINARY,'-d','zend.exception_ignore_args=1','-d','display_errors=stderr'];
    if($db->driver==='sqlite'){
        // A child inherits php.ini, not the parent's command-line -d options.
        static $needsExtension=null;
        if($needsExtension===null){
            $probe=proc_open([PHP_BINARY,'-r','exit(extension_loaded("pdo_sqlite") ? 0 : 2);'],
                [],$unused,BASE_PATH,null,['bypass_shell'=>true,'create_no_window'=>true]);
            if(!is_resource($probe)){throw new RuntimeException('Could not check SQLite peer configuration');}
            $needsExtension=match(proc_close($probe)){
                0=>false,2=>true,default=>throw new RuntimeException('SQLite peer configuration check failed')
            };
        }
        if($needsExtension){$args[]='-d';$args[]='extension=pdo_sqlite';}
    }
    $process=proc_open([...$args,__DIR__.'/dns-lock-peer.php',$kind,(string)$id,(string)$ms],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,BASE_PATH,null,['bypass_shell'=>true,'create_no_window'=>true]);
    if(!is_resource($process)){throw new RuntimeException('Could not start lock peer');}
    while(($line=fgets($pipes[1]))!==false&&trim($line)!=='locked'){}
    if($line===false){throw new RuntimeException('Lock peer failed: '.stream_get_contents($pipes[2]));}
    return static function()use($pipes,$process,$kind){
        if(in_array($kind,['interrupt-delete','interrupt-check'],true)){
            if(!proc_terminate($process,9)){throw new RuntimeException('Could not terminate the isolated Worker');}
            // Keep stdin open until the child has exited so EOF cannot resume it.
            $error=stream_get_contents($pipes[2]);
            foreach($pipes as $pipe){fclose($pipe);}
            if(proc_close($process)===0||trim($error)!==''){throw new RuntimeException('Worker exit: '.$error);}
            return;
        }
        fclose($pipes[0]);fclose($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[2]);
        if(proc_close($process)!==0||trim($error)!==''){throw new RuntimeException('Lock peer exit: '.$error);}
    };
}

(function()use($db,$configs,$crypto,&$clients){
    $cfg=Config::read()['db'];
    $conn=new Database($cfg);
    $sqlite=$conn->driver==='sqlite';
    $conn->run($sqlite?'PRAGMA busy_timeout=100':'SET SESSION innodb_lock_wait_timeout=1');
    if(!$sqlite){
        $peerName=getenv('TEST_DB_PEER_NAME');
        if($peerName&&(!preg_match('/^[A-Za-z0-9_]+_test$/D',$peerName)||$peerName===$cfg['name'])){
            throw new RuntimeException('Use a separate test schema for the advisory-lock peer');
        }
        $other=$peerName?new Database(array_replace($cfg,['name'=>$peerName])):null;
        foreach(['cf_panel_worker','cf_panel_dns_1','cf_panel_inventory_1'] as $key){
            check($db->acquireLock($key)&&!$conn->acquireLock($key),'same schema excludes a second owner of '.$key);
            if($other){
                check($other->acquireLock($key),'another test schema independently owns '.$key);
                $other->releaseLock($key);
            }
            $db->releaseLock($key);
            check($conn->acquireLock($key),'release unlocks '.$key.' for the same schema');
            $conn->releaseLock($key);
        }
    }
    $factory=static function(int $id)use(&$clients){return $clients[$id];};
    $source=new Cloud($conn,$crypto,$factory);
    $cache=new ZoneDns($conn);
    $scan=new SaasInventory($conn,$source);
    $prior=$db->all('SELECT * FROM audit_logs ORDER BY id');
    $events=fn(string $name)=>(int)$db->value('SELECT COUNT(*) FROM audit_logs WHERE event=?',[$name]);
    $setup=function(string $name)use($db,$configs,&$clients){
        $account=$configs->save('accounts',['name'=>$name,'token'=>str_repeat('v',40)],'test');
        $cf=$clients[$account]=new FakeCloudflare($name,$name.'.test');
        $configs->sync($account);
        return [$account,(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$account]),$cf];
    };
    [$account,$zone,$cf]=$setup('lock-target');
    [,$alias,$edge]=$setup('lock-alias');
    $record=static fn($key,$name)=>['id'=>$key,'type'=>'A','content'=>'192.0.2.45','name'=>$name,'ttl'=>60,'proxied'=>false];
    $bulk=new BulkRecords($conn,$source);
    $worker=new Worker($conn,$source);
    $clean=new AccountCleanup($db);
    $preview=function($id)use($clean){
        $session=[];$plan=$clean->previewHistory('user:1',$session,['scope'=>'resources']);
        return [(bool)array_filter($plan['items'],fn($r)=>$r['kind']==='invalid_entries'&&$r['id']===$id),$plan,$session];
    };
    $seed=function(string $key,bool $selected)use($cf,$record,$alias,$zone,$cache,$source,$configs,$bulk){
        $name=$key.'.lock-target.test';$row=$cf->records[$key]=$record($key,$name);
        $cache->sync($zone,$source,'test');$cache->sync($alias,$source,'test');
        $entry=$configs->save('entries',['name'=>$key,'kind'=>'cname','targets'=>[$name],'record_name'=>$key,'zone_id'=>$alias],'test');
        $req=['action'=>'delete','records'=>[['id'=>'cf:'.$key,'expected_fingerprint'=>ObservedDns::fingerprint([$row])]]];
        $review=$bulk->execute($zone,$req,'user:1')['items'][0];
        $req['preview']=false;
        $req['records'][0]+=['expected_references'=>$review['expected_references'],'remove_entry_ids'=>$selected?[$entry]:[]];
        return [$entry,$bulk->execute($zone,$req,'user:1')['items'][0]['operation_id'],$name];
    };
    $start=function($phase='dns')use($scan,$account,$zone,$db){
        $run=$scan->begin(['account_ids'=>[$account]],'test')['run'];
        $cursor=$run['cursor'];$cursor['phase']=$phase;
        $cursor['zone']=(int)$db->value('SELECT position FROM discovery_zones WHERE run_id=? AND zone_ref=?',[$run['id'],$zone]);
        $db->run('UPDATE discovery_runs SET cursor_json=? WHERE id=?',[Validator::json($cursor),$run['id']]);
        return $run['id'];
    };
    $busy=function(Closure $work)use($conn){
        try{$work();throw new RuntimeException('Expected lock timeout');}
        catch(PDOException $e){check($conn->lockConflict($e),'real database lock timeout after bounded retries');}
    };
    $deleteCount=fn()=>count(array_filter($cf->requests,fn($q)=>$q['method']==='DELETE'));
    $short=$sqlite?230:1250;
    $peer=null;
    // Force a real SQL error after provider success, inside the local transaction
    // that transfers the delete guard to the optional entry check.
    [$draft,$pending,$deletedName]=$seed('commit-failure',true);
    $collision='dns_guard_'.$zone.'_op'.$pending;
    $db->run("INSERT INTO settings(name,value) VALUES(?,'fixture')",[$collision]);
    $calls=$deleteCount();$completed=$events('dns.completed');$errors=$events('dns.error');
    $oldAudit=$db->all('SELECT * FROM audit_logs ORDER BY id');
    $log=Config::storage('expected-dns-failure.log');
    $oldLog=ini_set('error_log',$log);
    try{check($worker->once(),'failed local commit is recorded for read-only recovery');}
    finally{
        ini_set('error_log',$oldLog);
        $db->run("DELETE FROM settings WHERE name=? AND value='fixture'",[$collision]);
    }
    $ops=new \Panel\Services\DnsOperations($conn,$source);
    $recoveries=$events('dns.recovery');
    $pendingRow=$ops->detail($pending);
    $snapshot=$cache->snapshot($zone);
    check($pendingRow['status']==='waiting'&&$pendingRow['attempts']===1&&str_contains($pendingRow['last_error'],'只读取')
        &&str_contains(file_get_contents($log),'DNS operation '.$pending.' PDOException'),'post-delete database failure has a distinct diagnostic and retry');
    check(!isset($cf->records['commit-failure'])&&$calls+1===$deleteCount()&&$events('dns.completed')===$completed
        &&$events('dns.error')===$errors+1,'remote deletion occurred once without a partial completion audit');
    check($snapshot['cleanup_paused']&&$cache->paused($alias)&&!$preview($draft)[0]
        &&array_column($snapshot['pending_deletes'],'id')===[$pending]&&!in_array('commit-failure',array_column($snapshot['records'],'id'),true),
        'target and alias remain guarded and pending task replaces obsolete record');
    $cf->records['replacement']=$record('replacement',$deletedName);
    $db->run('UPDATE dns_operations SET run_at=UTC_TIMESTAMP() WHERE id=?',[$pending]);
    $fresh=new Database($cfg);
    $restarted=new Worker($fresh,new Cloud($fresh,$crypto,$factory));
    check($restarted->once(),'restarted worker resumes the guarded operation');
    $pendingRow=$ops->detail($pending);
    check($pendingRow['status']==='completed'&&$pendingRow['last_error']===null&&$calls+1===$deleteCount()
        &&!$cache->paused($zone)&&!$cache->paused($alias)&&isset($cf->records['replacement'])
        &&in_array('replacement',array_column($cache->snapshot($zone)['records'],'id'),true)
        &&$db->value('SELECT active FROM entries WHERE id=?',[$draft])&&!$preview($draft)[0],
        'read-only recovery keeps a same-name replacement and protects the associated entry');
    $restarted->once();
    check($events('dns.completed')===$completed+1&&$events('dns.error')===$errors+1
        &&$oldAudit===array_slice($db->all('SELECT * FROM audit_logs ORDER BY id'),0,count($oldAudit)),
        'one recovered completion and one retained failure with the old audit prefix intact');
    unset($cf->records['replacement']);

    // Readback failure exhausts a bounded budget. Manual retry must still be GET-only.
    [$draft,$pending,$deletedName]=$seed('readback-budget',false);
    $calls=$deleteCount();$errors=$events('dns.error');
    $path='/zones/'.$cf->zone.'/dns_records/readback-budget';
    $limit=\Panel\Services\JobPolicy::MAX_RETRIES;
    $cf->beforeRead=function($url)use($cf,$path,$limit){
        if($url===$path&&!isset($cf->records['readback-budget'])){
            $cf->beforeRead=null;
            $cf->readFailures[$path]=['status'=>503,'times'=>$limit+1];
        }
    };
    for($i=0;$i<=$limit;$i++){
        $db->run('UPDATE dns_operations SET run_at=UTC_TIMESTAMP() WHERE id=?',[$pending]);
        $worker->once();
    }
    $worker->once();$pendingRow=$ops->detail($pending);
    check($pendingRow['status']==='failed'&&$pendingRow['progress']['retry_count']===$limit
        &&$events('dns.error')===$errors+$limit+1&&$cache->paused($zone)&&$deleteCount()===$calls+1,'readback retries stop at the configured limit without a second DELETE');
    $ops->retry($pending,'user:1');
    check($ops->detail($pending)['last_error']===null&&$cache->paused($zone),'manual retry clears current error but retains the guard');
    $worker->once();
    check($ops->detail($pending)['status']==='completed'&&!$cache->paused($zone)&&$deleteCount()===$calls+1
        &&$events('dns.error')===$errors+$limit+1,'manual reconciliation preserves every failure and consumes only its guard');
    check($events('dns.recovery')===$recoveries&&$ops->detail($pending)['progress']['recovery_count']===0,
        'caught commit failures, readback backoff and manual retries are not interrupted Worker takeovers');

    // A beta.52 failure has intent and a stale cached ID, but no guard yet.
    [$draft,$legacy,$oldName]=$seed('pre-upgrade',false);
    $db->run("UPDATE dns_operations SET write_planned=1,status='failed',last_error='legacy failure' WHERE id=?",[$legacy]);
    unset($cf->records['pre-upgrade']);
    $cf->records['new-id']=$record('new-id',$oldName);
    $calls=$deleteCount();$ops->retry($legacy,'user:1');
    check($cache->paused($zone)&&!in_array('pre-upgrade',array_column($cache->snapshot($zone)['records'],'id'),true),
        'a legacy failed delete acquires read-only protection at manual retry');
    $worker->once();
    check($ops->detail($legacy)['status']==='completed'&&$deleteCount()===$calls&&isset($cf->records['new-id'])
        &&in_array('new-id',array_column($cache->snapshot($zone)['records'],'id'),true)&&!$preview($draft)[0],
        'upgrade recovers stale cache without deleting a replacement or its entry');
    unset($cf->records['new-id']);
    check($events('dns.recovery')===$recoveries,'legacy manual retries are not inferred as crashes');

    require __DIR__.'/worker-recovery.php';

    [$draft,$interrupted]=$seed('interrupted',false);
    $db->run("UPDATE dns_operations SET write_planned=1 WHERE id=?",[$interrupted]);
    $cf->records['interrupted']['content']='192.0.2.99';
    $worker->once();
    check($ops->detail($interrupted)['status']==='needs_attention'&&!$cache->paused($zone)&&!$cache->snapshot($zone)['loaded']
        &&$cf->records['interrupted']['content']==='192.0.2.99'&&$deleteCount()===$calls,
        'interrupted intent and changed provider record invalidate stale cache without a zone-wide permanent hold');
    check($ops->detail($interrupted)['progress']['recovery_count']===1,'legacy interrupted initial intent is counted even when readback finds a conflict');
    rejects(fn()=>$ops->retry($interrupted,'user:1'),409,'a changed ID requires a new preview rather than replay');

    // The other connection blocks both completion and writing an error. Only
    // the intent committed before the HTTP request can survive this window.
    [$draft,$locked]=$seed('blocked-commit',true);
    $calls=$deleteCount();$completed=$events('dns.completed');$errors=$events('dns.error');
    $cf->beforeRead=function($url)use($cf,$conn,$locked,&$peer){
        if(str_ends_with($url,'/dns_records/blocked-commit')&&!isset($cf->records['blocked-commit'])){
            $cf->beforeRead=null;
            $peer=holdDnsTestLock($conn,'delete',$locked);
        }
    };
    $oldLog=ini_set('error_log',$log);
    try{$busy(fn()=>$worker->once());}
    finally{ini_set('error_log',$oldLog);if($peer){$peer();$peer=null;}$cf->beforeRead=null;}
    check($cache->paused($zone)&&$cache->paused($alias)&&!$preview($draft)[0]&&!isset($cf->records['blocked-commit'])
        &&$events('dns.completed')===$completed&&$events('dns.error')===$errors,'write timeout preserves both guards without partial audit commits');
    $beforeRecovery=$events('dns.recovery');
    $restartDb=new Database($cfg);
    $next=new Worker($restartDb,new Cloud($restartDb,$crypto,$factory));
    $next->once();$next->once();
    check($events('dns.recovery')===$beforeRecovery+1&&$ops->detail($locked)['progress']['recovery_count']===1,
        'losing both completion and failure commits leaves exactly one unconfirmed result to reconcile');
    check($deleteCount()===$calls+1&&$events('dns.completed')===$completed+1&&$ops->detail($locked)['status']==='completed'
        &&!$cache->paused($zone)&&!$cache->paused($alias)&&$db->value('SELECT deleted_at FROM entries WHERE id=?',[$draft]),
        'worker restart completes confirmed deletion and selected cleanup exactly once after a real lock timeout');

    foreach(['recover','exhaust'] as $kind){
        [$id,$op]=$seed($kind,true);
        $skips=$events('entry.cleanup_skipped');$completed=$events('dns.completed');$calls=$deleteCount();
        $edge->records[$kind]=$record('external-'.$kind,$kind.'.lock-alias.test');
        $edge->beforeRead=function($path,$query)use($conn,$kind,$op,&$peer,$short){
            if(isset($query['name'])){$peer=holdDnsTestLock($conn,'worker',$op,$kind==='recover'?$short:0);}
        };
        try{check($worker->once(),'worker acknowledged provider deletion while alias recheck contended');}
        finally{$edge->beforeRead=null;$peer();$peer=null;}
        if($kind==='exhaust'){
            check($cache->paused($alias)&&$cache->paused($zone)&&!$preview($id)[0],'durable guard prevents cleanup after all local retries fail');
            $fresh=new Database($cfg);
            check((new Worker($fresh,new Cloud($fresh,$crypto,$factory)))->once(),'worker restart consumes stranded local verification only');
        }
        $worker->once();
        check(!$cache->paused($alias)&&!$cache->snapshot($alias)['loaded']&&!$preview($id)[0]
            &&$db->value('SELECT active FROM entries WHERE id=?',[$id]),$kind.' retains occupied alias and invalidates its snapshot');
        check($deleteCount()===$calls+1&&$events('dns.completed')===$completed+1&&$events('entry.cleanup_skipped')===$skips+1,
            $kind.' one provider deletion, one completion, one skip');
    }

    foreach(['lost-read','overlap','manual-first'] as $kind){
        [$entry,$op,$name]=$seed($kind,false);$worker->once();
        [$offered,$plan,$session]=$preview($entry);
        check($offered,'verified pending draft before concurrent read');
        $cf->records['replacement']=$record('replacement',$name);
        if($kind==='lost-read'){
            $cf->dnsPage=function()use(&$peer,$conn,$zone,$cf){
                $peer=holdDnsTestLock($conn,'zone',$zone);
                return ['result'=>array_values($cf->records),'result_info'=>['total_count'=>0]];
            };
            try{$busy(fn()=>$cache->sync($zone,$source,'test'));}
            finally{$peer();$peer=null;$cf->dnsPage=null;}
        }else{
            $run=$start();
            $peer=holdDnsTestLock($conn,'manual',$zone);
            if($kind==='manual-first'){
                $cf->beforeRead=function()use(&$peer){$peer();$peer=null;};
            }
            try{$scan->step($run,'test',0);}
            finally{$cf->beforeRead=null;if($peer){$peer();$peer=null;}}
        }
        check(($kind==='manual-first'||$cache->paused($zone))&&!$preview($entry)[0],$kind.' blocks a new cleanup plan');
        rejects(fn()=>$clean->confirmHistory('user:1',['confirm'=>true,'preview_token'=>$plan['preview_token']],$session),
            409,$kind.' cancels the old confirmation');
        unset($cf->records['replacement']);
        $cache->sync($zone,$source,'test');
        check(!$cache->paused($zone)&&!$preview($entry)[0]&&$db->value('SELECT active FROM entries WHERE id=?',[$entry])
            &&!empty(json_decode($db->value('SELECT options_json FROM dns_operations WHERE id=?',[$op]),true)['entry_receipt_revoked']),
            $kind.' cannot revive evidence after a transient replacement disappears');
    }

    $run=$start();$reads=0;$retries=$events('dns.sync_retry');
    $cf->dnsPage=function()use(&$reads,&$peer,$run,$conn,$short){
        if(++$reads===1){$peer=holdDnsTestLock($conn,'cursor',$run,$short);}
        return ['result'=>[],'result_info'=>['page'=>2]];
    };
    try{$state=$scan->step($run,'test',0)['run'];}finally{$peer();$peer=null;}
    $scan->step($run,'test',0);
    check($state['steps']===1&&$state['cursor']['retries']===1&&$reads===1&&$events('dns.sync_retry')===$retries+1,
        'retry audit, page, hold and progress commit once under real lock contention');
    for($i=1;$i<=2;$i++){
        $db->run("UPDATE discovery_runs SET cursor_json=JSON_SET(cursor_json,'$.retry_at_ms',0) WHERE id=?",[$run]);
        $state=$scan->step($run,'test',$i)['run'];
    }
    check($reads===3&&$events('dns.sync_retry')===$retries+2&&$state['cursor']['phase']==='fallback','read budget remains bounded at three calls');
    $cf->dnsPage=null;$cache->sync($zone,$source,'test');

    $run=$start();$calls=0;
    $cf->dnsPage=function()use(&$calls,&$peer,$run,$conn){
        $calls++;$peer=holdDnsTestLock($conn,'cursor',$run);
        return ['result'=>[],'result_info'=>['page'=>2]];
    };
    $retries=$events('dns.sync_retry');
    try{$busy(fn()=>$scan->step($run,'test',0));}finally{$peer();$peer=null;$cf->dnsPage=null;}
    check($cache->paused($zone)&&$events('dns.sync_retry')===$retries&&$scan->status($run)['run']['steps']===0,
        'uncommitted page has no partial retry log and leaves cleanup protected');
    $resume=$scan->step($run,'test',0)['run'];
    check($calls===1&&$resume['steps']===1&&$resume['cursor']['retries']===1&&$events('dns.sync_retry')===$retries+1,
        'interrupted read consumes one attempt and writes one audit on recovery');
    $cache->sync($zone,$source,'test');

    $run=$start('hosts');$cf->hostnames=['old'=>['id'=>'old','hostname'=>'old.lock-target.test']];
    $cf->beforeRead=function()use(&$peer,$conn,$run){$peer=holdDnsTestLock($conn,'cursor',$run);};
    try{$busy(fn()=>$scan->step($run,'test',0));}finally{$peer();$peer=null;$cf->beforeRead=null;}
    $saved=fn()=>json_decode($db->value('SELECT hostnames_json FROM discovery_zones WHERE run_id=? AND zone_ref=?',[$run,$zone]),true);
    check($saved()===[],'failed hostname commit rolls back the entire page');
    $cf->hostnames=['new'=>['id'=>'new','hostname'=>'new.lock-target.test']];
    $scan->step($run,'test',0);$scan->step($run,'test',0);
    check(array_column($saved(),'id')===['new'],'replayed hostname page neither duplicates nor keeps the old record');
    $cursor=$scan->status($run)['run']['cursor'];$cursor['zone']=99999;
    $db->run('UPDATE discovery_runs SET cursor_json=? WHERE id=?',[Validator::json($cursor),$run]);
    $completions=$events('inventory.completed');
    $peer=holdDnsTestLock($conn,'cursor',$run);
    try{$busy(fn()=>$scan->step($run,'test',1));}finally{$peer();}
    check($scan->status($run)['run']['total']===0&&$events('inventory.completed')===$completions,'interrupted finalization rolls back links and audit');
    $scan->step($run,'test',1);$final=$scan->step($run,'test',1)['run'];
    check($final['total']===1&&$final['state']==='completed'&&$events('inventory.completed')===$completions+1,'exactly one completion audit on recovery and replay');
    check(!array_filter($edge->requests,fn($q)=>$q['method']!=='GET')&&array_slice($db->all('SELECT * FROM audit_logs ORDER BY id'),0,count($prior))===$prior,
        'multi-process tests preserve the original audit history and never touch alias DNS');
})();
