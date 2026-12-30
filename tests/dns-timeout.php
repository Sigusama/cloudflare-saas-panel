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
    return static function()use($pipes,$process){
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
