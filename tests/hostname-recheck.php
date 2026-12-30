<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
use Panel\Core\{Config,Database,Validator};
use Panel\Services\{AccountCleanup,DomainConfig,EntryHealth,EntryReferences,HostnameRecheck,SaasInventory,ZoneDns};

(function()use($db,$cloud,$configs,$service,&$clients){
    $saas=new FakeCloudflare('recheck-cloud','service51.test');
    $dns=new FakeCloudflare('recheck-dns','business51.test');
    foreach([$saas,$dns] as $cf){
        $account=$configs->save('accounts',['name'=>$cf->zone,'token'=>str_repeat('q',40)],'test');
        $clients[$account]=$cf;
        $configs->sync($account);
        $zones[$cf->zone]=[(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$account]),$account];
    }
    [$serviceZone,$owner]=$zones[$saas->zone];
    [$zone,$account]=$zones[$dns->zone];
    $profile=$configs->save('profiles',['name'=>'Recheck','account_id'=>$owner,'zone_id'=>$saas->zone,'fallback_origin'=>'fallback.service51.test'],'test');
    $origin=(int)$db->value('SELECT id FROM origins WHERE profile_id=?',[$profile]);
    $name='forgotten.business51.test';$target='target.business51.test';
    $entry=$configs->save('entries',['name'=>'Historical target','kind'=>'cname','targets'=>[$target]],'test');
    $config=(new DomainConfig($db))->capture(['profile_id'=>$profile,'entry_id'=>$entry,'origin_id'=>$origin]);
    $config['dns_mode']='preferred';
    $host=['id'=>'external-51','hostname'=>$name,'status'=>'active','ssl'=>['status'=>'active']];
    $saas->hostnames[$host['id']]=$host;
    $id=$db->insert("INSERT INTO domains(hostname,profile_id,dns_account_id,dns_zone_id,entry_id,origin_id,status,adopted,cf_hostname_id,remote_json,applied_config)
        VALUES(?,?,?,?,?,?,'active',1,?,?,?)",[$name,$profile,$account,$dns->zone,$entry,$origin,$host['id'],Validator::json($host),Validator::json($config)]);
    $cache=new ZoneDns($db);
    $business=['id'=>'business','name'=>$name,'type'=>'CNAME','content'=>$target,'proxied'=>false,'ttl'=>60];
    $address=['id'=>'target','name'=>$target,'type'=>'A','content'=>'192.0.2.51','proxied'=>true,'ttl'=>60];
    $cache->store($zone,[$business,$address]);
    $recheck=new HostnameRecheck($db,$cloud);
    $args=['domain_id'=>$id];$actor='user:1';$session=[];
    $preview=function()use($recheck,$args,$actor,&$session){return $recheck->preview($actor,$args,$session);};
    $grant=fn($p)=>['confirm'=>true,'preview_token'=>$p['preview_token']];
    $confirm=function($p)use($grant,$recheck,$actor,&$session){return $recheck->confirm($actor,$grant($p),$session);};
    $usage=fn()=>(new EntryReferences($db))->usage($entry);
    $snapshot=fn()=>$db->one('SELECT * FROM domains WHERE id=?',[$id]);
    $audit=fn()=>$db->all('SELECT * FROM audit_logs WHERE domain_id=? ORDER BY id',[$id]);
    $count=fn($event)=>count(array_filter($audit(),fn($r)=>$r['event']===$event));
    $cleanup=new AccountCleanup($db,$cloud);
    $plan=function()use($cleanup,$actor,&$cs){$cs=[];return $cleanup->previewHistory($actor,$cs,['scope'=>'resources']);};
    $apply=function($p)use($grant,$cleanup,$actor,&$cs){return $cleanup->confirmHistory($actor,$grant($p),$cs);};
    $eligible=fn($p)=>in_array($entry,array_column(array_filter($p['items'],fn($r)=>$r['kind']==='invalid_entries'),'id'),true);
    rejects($preview,409,'recheck cannot downgrade a live domain');
    $service->remove($id,['mode'=>'forget'],'test');
    rejects($preview,409,'a retained business CNAME prevents release');
    $old=$snapshot();$before=$audit();
    $db->insert("INSERT INTO dns_operations(zone_ref,record_id,hostname,action,actor,before_json,options_json,status,write_planned)
        VALUES(?,?,?,'delete','test',?,?,'completed',1)",[$zone,'target',$target,Validator::json([$address]),Validator::json(['entry_versions'=>[$entry=>1]])]);
    $cache->store($zone,[]);
    $saas->requests=$dns->requests=[];
    rejects($preview,409,'old SaaS hostname still exists');
    $saas->hostnames=[];
    $scan=function()use($db,$zones,$cloud,$actor,$saas,$dns){
        $inventory=new SaasInventory($db,$cloud);
        $run=$db->insert('INSERT INTO discovery_runs(demo,cursor_json) VALUES(0,?)',[Validator::json(['zone'=>0,'phase'=>'dns','page'=>1,'link'=>0,'retries'=>0,'sync_errors'=>[]])]);
        foreach([$saas,$dns] as $i=>$cf){
            [$ref,$a]=$zones[$cf->zone];
            $db->run("INSERT INTO discovery_zones(run_id,position,zone_ref,account_id,account_name,zone_id,zone_name,read_saas,dns_json,hostnames_json,errors_json)
                VALUES(?,?,?,?,?,?,?,1,'[]','[]','{}')",[$run,$i,$ref,$a,$cf->zone,$cf->zone,$cf->zoneName]);
        }
        for($i=0;$i<10;$i++){
            $state=$inventory->step($run,$actor)['run'];
            if($state['state']==='completed'){return $state;}
            check(!$state['recheck_count'],'incomplete discovery cannot suggest release');
        }
        throw new RuntimeException('discovery stalled');
    };
    $run=$scan();
    check($run['recheck_count']===1&&$usage()['protected_references']===1&&!$eligible($plan()),'completed cross-account scan suggests missing host without releasing it');
    $db->run("UPDATE discovery_zones SET hostnames_status='failed' WHERE run_id=? AND zone_ref=?",[$run['id'],$serviceZone]);
    check(!$recheck->candidates($run['id']),'incomplete service zone cannot suggest a missing host');
    $db->run("UPDATE discovery_zones SET hostnames_status='completed' WHERE run_id=? AND zone_ref=?",[$run['id'],$serviceZone]);
    $dns->hostnames=['moved'=>['id'=>'moved']+$host];
    check($scan()['recheck_count']===0,'moved SaaS hostname in another zone blocks discovery suggestion');
    rejects($preview,409,'a known same-name host in another zone cannot be bypassed manually');
    $dns->hostnames=[];
    check($scan()['recheck_count']===1,'later full scan clears the cross-zone observation');
    $db->run("UPDATE domains SET cf_hostname_id='other-id' WHERE id=?",[$id]);
    rejects($preview,409,'stored and snapshotted host IDs must agree');
    $db->run('UPDATE domains SET cf_hostname_id=?,updated_at=? WHERE id=?',[$host['id'],$old['updated_at'],$id]);
    $db->run('UPDATE accounts SET active=0 WHERE id=?',[$owner]);
    rejects($preview,409,'a disabled provider account cannot authorize release');
    $db->run('UPDATE accounts SET active=1 WHERE id=?',[$owner]);
    $path='/zones/'.$saas->zone.'/custom_hostnames';
    foreach([[$saas,$path.'/'.$host['id'],403],[$saas,$path,404],[$dns,'/zones/'.$dns->zone.'/dns_records',503]] as [$client,$url,$status]){
        $client->readFailures[$url]=['times'=>1,'status'=>$status];
        rejects($preview,$status,'permission, list errors and DNS timeouts keep the entry protected');
        check(empty($session['hostname_recheck']),'no confirmation on failed check');
    }
    $saas->listOverride=['success'=>true,'result'=>[],'result_info'=>['total_count'=>1,'total_pages'=>2]];
    rejects($preview,409,'empty page with an inconsistent total is inconclusive');
    $saas->listOverride=null;
    $first=$preview();
    check($first['hostname_id']===$host['id']&&$first['saas_zone']===$saas->zoneName&&$first['dns_zone']===$dns->zoneName
        &&$usage()['references']===1&&$before===$audit()&&$old===$snapshot(),'preview only and original accounts, snapshots and audit intact');
    rejects(fn()=>$recheck->confirm('user:2',$grant($first),$session),409,'actor cannot reuse another preview');
    rejects(fn()=>$recheck->confirm($actor,['confirm'=>false]+$grant($first),$session),422,'explicit confirmation required');
    $session['hostname_recheck']['expires']=time();
    rejects(fn()=>$confirm($first),409,'expired recheck preview');
    $replacement=['id'=>'same-name-new-id']+$host;
    $p=$preview();$saas->hostnames=[$replacement['id']=>$replacement];
    rejects(fn()=>$confirm($p),409,'new SaaS ID at the same name after preview');
    $saas->hostnames=[];
    rejects(fn()=>$confirm($p),409,'failed confirmation cannot be replayed');
    $p=$preview();$dns->records=[$business];
    rejects(fn()=>$confirm($p),409,'unsynchronized business CNAME rebuilt after preview');
    $dns->records=[];
    $p=$preview();$cache->store($zone,[]);
    rejects(fn()=>$confirm($p),409,'equal DNS snapshot with new revision invalidates preview');
    $p=$preview();
    $peer=new Database(Config::read()['db']);
    $dns->beforeRead=function()use($peer,$entry){$peer->run('UPDATE entries SET target_version=target_version+1 WHERE id=?',[$entry]);};
    rejects(fn()=>$confirm($p),409,'peer changed entry during final provider read');
    $dns->beforeRead=null;
    check($usage()['references']===1&&$before===$audit(),'rejected releases leave no duplicate audit events');
    $db->run("UPDATE dns_operations SET options_json=? WHERE zone_ref=? AND record_id='target'",[Validator::json(['entry_versions'=>[$entry=>2]]),$zone]);
    $p=$preview();$duplicate=$session;
    check($confirm($p)['released']&&$usage()['history_references']===1&&$usage()['references']===0&&$eligible($plan()),'explicit release agrees with config and receipt-bound cleanup');
    rejects(fn()=>$recheck->confirm($actor,$grant($p),$duplicate),409,'concurrent duplicate preview cannot release twice');
    check($count('entry.protection_released')===1&&$old===$snapshot(),'exactly one release audit and unchanged historical domain');
    $p=$plan();$dns->records=[$address];
    rejects(fn()=>$apply($p),409,'unsynced target DNS recreated before cleanup is protected');
    $dns->records=[];$confirm($preview());
    check(!$eligible($plan()),'the observed target invalidates its old DNS deletion receipt permanently');
    $address['id']='target-next';
    $db->insert("INSERT INTO dns_operations(zone_ref,record_id,hostname,action,actor,before_json,options_json,status,write_planned)
        VALUES(?,?,?,'delete','test',?,?,'completed',1)",[$zone,$address['id'],$target,Validator::json([$address]),Validator::json(['entry_versions'=>[$entry=>2]])]);
    $cache->store($zone,[]);
    $stale=$plan();$saved=$cs;
    $saas->hostnames=[$replacement['id']=>$replacement];
    $p=$plan();
    rejects(fn()=>$apply($p),409,'one-click cleanup rechecks even after release');
    check($usage()['protected_references']===1&&$count('entry.protection_restored')===2,'new resources restore protection once per release');
    $saas->hostnames=[];$confirm($preview());
    $cs=$saved;
    rejects(fn()=>$apply($stale),409,'a new release cannot authorize an older cleanup plan');
    $dns->records=[$business];
    rejects(fn()=>$configs->delete('entries',$entry,$actor),409,'manual removal cannot race external DNS recreation');
    $dns->records=[];$confirm($preview());
    $saas->hostnames=[$replacement['id']=>$replacement];
    check($scan()['recheck_count']===0&&$usage()['references']===1,'inventory sees replacement and revokes old proof');
    $saas->hostnames=[];$confirm($preview());
    $cache->store($zone,[$business]);$cache->store($zone,[]);
    check($usage()['references']===1&&$count('entry.protection_restored')===5,'DNS disappearance cannot revive a contradicted proof');
    $confirm($preview());$p=$plan();
    $key='saas_absent_'.$id;
    $receipt=fn()=>$db->value('SELECT value FROM settings WHERE name=?',[$key]);
    $retired=fn($preview)=>array_values(array_filter($preview['items'],fn($i)=>$i['kind']==='recheck_receipts'&&$i['id']===$id));
    $legacy=$receipt();
    check($legacy&&!$retired($p),'current entry needs its recheck receipt even when eligible for archival');
    $auditBeforeRollback=$db->all('SELECT * FROM audit_logs ORDER BY id');
    try{
        $db->transaction(function()use($db,$entry,$receipt){
            $row=$db->one('SELECT * FROM entries WHERE id=? FOR UPDATE',[$entry]);
            (new EntryHealth($db))->archive($row,'worker','rollback test');
            check($receipt()===false,'worker archive retires the receipt before commit');
            throw new LogicException('simulate rollback');
        });
    }catch(LogicException $e){if($e->getMessage()!=='simulate rollback'){throw $e;}}
    check($receipt()===$legacy&&$auditBeforeRollback===$db->all('SELECT * FROM audit_logs ORDER BY id')
        &&$db->value('SELECT deleted_at FROM entries WHERE id=?',[$entry])===null,'failed archive restores the entry, receipt and audit together');
    check($eligible($p)&&$apply($p)['cleaned']&&$db->value('SELECT deleted_at FROM entries WHERE id=?',[$entry]),'ordinary cleanup archives only after separate confirmation');
    check($receipt()===false&&!$retired($plan()),'archival retires its receipt in the same cleanup');
    check($old===$snapshot()&&array_slice($audit(),0,count($before))===$before&&$count('entry.protection_released')===6,'original SaaS ID, remote JSON, applied snapshot and audit rows preserved');
    $originalAudit=$audit();
    $saas->hostnames=[$replacement['id']=>$replacement];
    $scan();
    check($audit()===$originalAudit&&$snapshot()===$old,'scanning a same-name replacement after archive never restores an archived entry');
    $saas->hostnames=[];

    // Replay the exact beta.51 leftover. Discovery may invalidate a receipt
    // before manual cleanup, but cannot audit a non-existent protection.
    $restoreLegacy=fn()=>$db->run('INSERT INTO settings(name,value) VALUES(?,?)',[$key,$legacy]);
    $restoreLegacy();
    $saas->hostnames=[$replacement['id']=>$replacement];
    $scan();
    check($receipt()===false&&$audit()===$originalAudit,'legacy receipt contradicted by SaaS discovery expires without a false audit');
    $saas->hostnames=[];
    $restoreLegacy();
    $cache->store($zone,[$business]);
    $cache->store($zone,[]);
    check($receipt()===false&&$audit()===$originalAudit,'same-name DNS after legacy archive never restores protection');
    $restoreLegacy();
    $new=$configs->save('entries',['name'=>'Historical target','kind'=>'cname','targets'=>[$target]],$actor);
    $all=fn()=>$db->all('SELECT * FROM audit_logs ORDER BY id');
    $savedLogs=$all();
    $reads=count($saas->requests)+count($dns->requests);
    $p=$plan();
    check(count($retired($p))===1&&$retired($p)[0]['name']===$name&&$receipt()===$legacy&&$all()===$savedLogs,
        'read-only preview finds the archived receipt and leaves the original evidence and log intact');
    check(!str_contains(Validator::json($p),json_decode($legacy,true)['nonce'])&&!str_contains(Validator::json($p),$host['id']),
        'cleanup never returns private receipt fields');
    $edited=json_decode($legacy,true);$edited['nonce']=bin2hex(random_bytes(16));
    $peer->run('UPDATE settings SET value=? WHERE name=?',[Validator::json($edited),$key]);
    rejects(fn()=>$apply($p),409,'another connection replaced the receipt and invalidated the old cleanup preview');
    check($receipt()===Validator::json($edited)&&$all()===$savedLogs,'stale consent cannot remove a replacement receipt');
    $p=$plan();
    $peer->run('UPDATE entries SET deleted_at=NULL,active=1 WHERE id=?',[$entry]);
    rejects(fn()=>$apply($p),409,'an entry restored by another connection is protected before cleanup commits');
    check(!$retired($plan())&&$receipt()!==false,'live receipt is never included in historical cleanup');
    $peer->run('UPDATE entries SET active=0 WHERE id=?',[$entry]);
    check(!$retired($plan()),'disabling an entry is not archival');
    $peer->run('UPDATE entries SET deleted_at=UTC_TIMESTAMP(),hostname=?,zone_ref=? WHERE id=?',['reserved.business51.test',$zone,$entry]);
    check(!$retired($plan()),'reserved prefix still needs its historical release');
    $peer->run('UPDATE entries SET hostname=NULL,zone_ref=NULL WHERE id=?',[$entry]);
    $peer->run('INSERT INTO settings(name,value) VALUES(?,?)',[ZoneDns::holdKey($zone),'held']);
    check(!$retired($plan()),'an unfinished DNS sync pauses matching historical receipt cleanup');
    $peer->run('DELETE FROM settings WHERE name=?',[ZoneDns::holdKey($zone)]);
    $p=$plan();
    $replay=$cs;
    check($apply($p)['totals']['recheck_receipts']===1&&$receipt()===false&&!$retired($plan()),'confirm discards the exact legacy receipt once');
    rejects(fn()=>$cleanup->confirmHistory($actor,$grant($p),$replay),409,'duplicate cleanup from a second preview cannot delete twice');
    $after=$all();
    check(array_slice($after,0,count($savedLogs))===$savedLogs&&array_column(array_slice($after,count($savedLogs)),'event')===['local.history_cleaned']
        &&$snapshot()===$old&&$audit()===$originalAudit,'one cleanup audit, no restored audit and no change to domain history');
    check((new EntryReferences($db))->usage($new)['references']===0&&$db->value('SELECT active FROM entries WHERE id=?',[$new])
        &&count($saas->requests)+count($dns->requests)===$reads,'receipt cleanup is local and leaves the new same-name entry untouched');

    // The same historical adoption can also reference an independent alias.
    $alias=$configs->save('entries',['name'=>'indirect','kind'=>'cname','targets'=>['edge.external.test'],'zone_id'=>$zone,'record_name'=>'indirect'],$actor);
    $primary=$configs->save('entries',['name'=>'primary','kind'=>'cname','targets'=>['indirect.business51.test']],$actor);
    $cfg=(new DomainConfig($db))->capture(['profile_id'=>$profile,'origin_id'=>$origin,'entry_id'=>$primary]);
    $shared=$db->insert("INSERT INTO domains(hostname,profile_id,dns_account_id,dns_zone_id,entry_id,origin_id,status,adopted,cf_hostname_id,applied_config,deleted_at)
        VALUES('shared.business51.test',?,?,?,?,?,'unmanaged',1,'shared-external',?,UTC_TIMESTAMP())",[$profile,$account,$dns->zone,$primary,$origin,Validator::json($cfg)]);
    $s=[];
    $view=$recheck->preview($actor,['domain_id'=>$shared],$s);
    $recheck->confirm($actor,$grant($view),$s);
    $sharedKey='saas_absent_'.$shared;
    $sharedReceipt=$db->value('SELECT value FROM settings WHERE name=?',[$sharedKey]);
    $configs->delete('entries',$primary,$actor);
    check($sharedReceipt&&$db->value('SELECT value FROM settings WHERE name=?',[$sharedKey])===$sharedReceipt
        &&(new EntryReferences($db))->releasedFor($alias)===[$shared],'manual removal retains the proof while another alias depends on it');
    check(!array_filter($plan()['items'],fn($i)=>$i['kind']==='recheck_receipts'&&$i['id']===$shared),'indirect alias prevents premature historical cleanup');
    $restorations=fn()=>(int)$db->value("SELECT COUNT(*) FROM audit_logs WHERE domain_id=? AND event='entry.protection_restored'",[$shared]);
    $seen=[['id'=>'replacement','hostname'=>'shared.business51.test']];
    $db->transaction(fn()=>HostnameRecheck::observed($db,$seen));
    $db->transaction(fn()=>HostnameRecheck::observed($db,$seen));
    check($restorations()===1&&(new EntryReferences($db))->usage($alias)['protected_references']===1,
        'discovery restores actual protection on the live alias exactly once even though the primary was removed');
    $db->run('INSERT INTO settings(name,value) VALUES(?,?)',[$sharedKey,$sharedReceipt]);
    $configs->delete('entries',$alias,$actor);
    check(!$db->value('SELECT value FROM settings WHERE name=?',[$sharedKey])&&$db->value('SELECT hostname FROM entries WHERE id=?',[$alias])===null,
        'retiring the last indirect alias also expires the receipt');
    check(array_unique(array_column([...$saas->requests,...$dns->requests],'method'))===['GET'],'rechecks, discovery and cleanup issue no provider writes');
})();
