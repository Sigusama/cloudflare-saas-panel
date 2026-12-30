<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Services\{AccountCleanup,BulkRecords,ObservedDns,ZoneDns,ZoneRecords};
use Panel\Jobs\Worker;

(function()use($db,$cloud,$configs,$service,&$clients,$fakeDiagnostics){
    $db->run("DELETE FROM settings WHERE name='preview_mode'");
    $db->run("UPDATE jobs SET status='cancelled' WHERE status NOT IN ('completed','cancelled')");
    $db->run("UPDATE dns_operations SET status='failed' WHERE status IN ('queued','waiting','waiting_domain')");
    $db->run('UPDATE domains SET next_check_at=NULL');
    $cf=new FakeCloudflare('recreate-zone','recreate.test');
    $account=$configs->save('accounts',['name'=>'Recreation','token'=>str_repeat('q',40)],'test');
    $clients[$account]=$cf;
    $configs->sync($account);
    $zone=(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$account]);
    $profile=$configs->save('profiles',['name'=>'Recreation','account_id'=>$account,'zone_id'=>$cf->zone,'fallback_origin'=>'default.recreate.test'],'test');
    $entry=$configs->save('entries',['name'=>'Default','kind'=>'ip','targets'=>['192.0.2.90']],'test');
    $records=new ZoneRecords($db);
    $cache=new ZoneDns($db);
    $bulk=new BulkRecords($db,$cloud);
    $worker=new Worker($db,$cloud,$fakeDiagnostics);
    $cleanup=new AccountCleanup($db);
    $cf->records['untouched']=$sentinel=['id'=>'untouched','name'=>'unrelated.recreate.test','type'=>'A','content'=>'192.0.2.77','ttl'=>300,'proxied'=>false];
    $cache->sync($zone,$cloud,'test');
    $at=fn($label)=>array_values(array_filter($cf->records,fn($r)=>$r['name']===$label.'.recreate.test'));
    $alias=fn($label)=>$configs->save('entries',['name'=>$label,'zone_id'=>$zone,'record_name'=>$label,'kind'=>'ip','targets'=>['192.0.2.33']],'test');
    $input=fn($name,$ip='192.0.2.33')=>['name'=>$name,'profile_id'=>$profile,'entry_id'=>$entry,'dns_mode'=>'dns_only','source_ip'=>$ip,'source_prefix'=>'src-'.$name];
    $create=function(array $payload)use($zone,$records,$worker,$db,$service){
        $id=$records->create($zone,$payload,'test')['items'][0]['domain_id'];
        tick($worker,$db,3);
        check($service->detail($id)['status']==='active','recreation setup '.$payload['name']);
        return $id;
    };
    $remove=function($id)use($service,$db,$worker){
        $service->remove($id,['mode'=>'delete_records'],'test');tick($worker,$db);
        check((bool)$service->detail($id)['deleted_at'],'managed removal completed #'.$id);
    };
    $rawDelete=function($r)use($bulk,$zone,$db,$worker){
        $ref=['id'=>'cf:'.$r['id'],'expected_fingerprint'=>ObservedDns::fingerprint([$r])];
        $out=$bulk->execute($zone,['action'=>'delete','records'=>[$ref],'preview'=>false],'test');
        check($out['summary']['queued']===1,'raw delete accepted with the current identity');
        $op=$out['items'][0]['operation_id'];tick($worker,$db);
        check($db->value('SELECT status FROM dns_operations WHERE id=?',[$op])==='completed','raw delete read back');
        return $op;
    };
    $preview=function($scope='resources')use(&$session,$cleanup){$session=[];return $cleanup->previewHistory('user:1',$session,['scope'=>$scope,'days'=>7]);};
    $confirm=function($plan)use(&$session,$cleanup){return $cleanup->confirmHistory('user:1',['confirm'=>true,'preview_token'=>$plan['preview_token']],$session);};
    $audit=$db->all('SELECT * FROM audit_logs ORDER BY id');

    // Reproduce beta.33: the cloud owner replaced A between submit and execution.
    $a=$create($input('a'));
    $oldOrigin=(int)$service->detail($a)['origin_id'];
    $old=$at('a')[0];
    $service->remove($a,['mode'=>'delete_records'],'test');
    unset($cf->records[$old['id']]);
    $cf->records['recreated']=array_replace($old,['id'=>'recreated']);
    tick($worker,$db);
    check($service->detail($a)['status']==='needs_attention'&&isset($cf->records['recreated']),'stale managed removal never deletes a replacement');
    $cache->sync($zone,$cloud,'test');
    $service->remove($a,['mode'=>'forget'],'test');
    $stillActive=fn($id)=>(bool)$db->value('SELECT 1 FROM origins WHERE id=? AND active=1 AND deleted_at IS NULL',[$id]);
    check($stillActive($oldOrigin)&&!$preview()['items'],'forget alone preserves DNS and does not release the origin');
    $shared=$alias('a');
    $cname=$input('b');
    unset($cname['source_ip']);
    $b=$create(array_replace($cname,['entry_id'=>$shared,'type'=>'CNAME','source_hostname'=>'a.recreate.test']));
    rejects(fn()=>$configs->delete('entries',$shared,'test'),409,'active DNS-only dependency still blocks deletion');
    $remove($b);$configs->delete('entries',$shared,'test');
    $entryName=fn($id)=>$db->value('SELECT hostname FROM entries WHERE id=?',[$id]);
    check($entryName($shared)===null&&isset($cf->records['recreated']),'archived DNS-only reference frees the undeployed prefix, never touching live DNS');
    $rawDelete($cf->records['recreated']);
    check(!$stillActive($oldOrigin)&&!$at('a'),'confirmed raw deletion retires the hidden origin after cancelled removal');
    check($configs->references('profiles',$profile)===1,'only the visible fallback still references the profile');
    $next=$alias('a');$configs->delete('entries',$next,'test');
    check($next!==$shared&&$entryName($next)===null,'same entry name reusable after archival');
    $again=$create($input('a','192.0.2.44'));
    check($again===$a&&$at('a')[0]['content']==='192.0.2.44'&&$service->detail($a)['config_version']>1,'same business name rebuilt with a new IP and same prefix');
    $remove($a);
    $a=$create($input('a','192.0.2.44'));
    $remove($a);
    check(!$at('a')&&count($at('unrelated'))===1,'repeated rebuild never replays a previous installation');

    // Restore the two beta.33 local states while keeping the actual simulated DNS receipts.
    $legacy=$create($input('legacy'));
    $oid=(int)$service->detail($legacy)['origin_id'];
    $service->remove($legacy,['mode'=>'delete_records'],'test');
    $service->remove($legacy,['mode'=>'forget'],'test');
    $legacyOp=$rawDelete($at('legacy')[0]);
    $db->run('UPDATE origins SET active=1,deleted_at=NULL WHERE id=?',[$oid]);
    $db->run("UPDATE jobs SET context_json='{}' WHERE domain_id=?",[$legacy]);
    $db->run('UPDATE entries SET hostname=?,zone_ref=? WHERE id=?',['a.recreate.test',$zone,$shared]);
    $noCalls=count($cf->requests);
    $contains=fn($plan,$kind,$id)=>count(array_filter($plan['items'],fn($row)=>$row['kind']===$kind&&$row['id']===$id))===1;
    $options=json_decode($db->value('SELECT options_json FROM dns_operations WHERE id=?',[$legacyOp]),true);
    $summary=['count'=>2,'reason'=>'readback_unfinished','at'=>'2020-01-01T00:00:00Z'];
    $options['worker_recovery']=$summary;
    $db->run("UPDATE dns_operations SET options_json=?,updated_at='2020-01-01 00:00:00' WHERE id=?",[json_encode($options),$legacyOp]);
    check(!$contains($preview('history'),'operations',$legacyOp),'history cleanup preserves unresolved deletion receipts');
    // Force the operation and its audit into consecutive seconds in a disposable transaction.
    $db->transaction(function()use($db,$legacy,$legacyOp,$zone){
        $db->pdo->exec('SAVEPOINT test_audit_boundary');
        try{
            $domain=$db->one('SELECT * FROM domains WHERE id=?',[$legacy]);
            $time=$db->value('SELECT created_at FROM dns_operations WHERE id=?',[$legacyOp]);
            $later=gmdate('Y-m-d H:i:s',strtotime($time.' UTC')+1);
            $withdrawal=new \Panel\Services\DirectWithdrawal($db);
            $db->run("INSERT INTO audit_logs(actor,event,message,domain_id,created_at) VALUES('test','domain.unmanaged','Boundary',?,?)",[$legacy,$time]);
            check(!$withdrawal->proof($domain),'earlier DNS audit cannot authorize a later forget');
            $db->run("INSERT INTO audit_logs(actor,event,message,created_at) VALUES('test','dns.submitted',?,?)",['任务 #'.$legacyOp.'0；',$later]);
            check(!$withdrawal->proof($domain),'a different task number cannot validate this receipt');
            $db->run("INSERT INTO audit_logs(actor,event,message,created_at) VALUES('test','dns.submitted',?,?)",['任务 #'.$legacyOp.'；',$later]);
            check((bool)$withdrawal->proof($domain),'same-second forget and delete permit a next-second submission audit');
            $earlier=gmdate('Y-m-d H:i:s',strtotime($time.' UTC')-1);
            $db->run('UPDATE zone_dns_snapshots SET synced_at=? WHERE zone_ref=?',[$earlier,$zone]);
            check(!$withdrawal->proof($domain),'a pre-delete snapshot cannot release the original source');
            $db->run('UPDATE zone_dns_snapshots SET synced_at=? WHERE zone_ref=?',[$later,$zone]);
            check((bool)$withdrawal->proof($domain),'a post-delete snapshot confirms the same source receipt');
        }finally{
            $db->pdo->exec('ROLLBACK TO SAVEPOINT test_audit_boundary');
            $db->pdo->exec('RELEASE SAVEPOINT test_audit_boundary');
        }
    });
    $first=$preview();
    check($contains($first,'origins',$oid)&&$contains($first,'entries',$shared)&&$stillActive($oid)&&$entryName($shared),'legacy resource preview covers both blockers and makes no changes');
    $original=$cache->snapshot($zone)['records'];
    $cache->store($zone,[...$original,['id'=>'later','type'=>'AAAA','name'=>'legacy.recreate.test','content'=>'2001:db8::1']]);
    rejects(fn()=>$confirm($first),409,'new routing after preview rejects the entire plan');
    check($stillActive($oid)&&$entryName($shared),'failed confirmation preserves both resources');
    $cache->store($zone,$original);
    $plan=$preview();$before=$db->all('SELECT * FROM audit_logs ORDER BY id');
    $confirm($plan);
    $after=$db->all('SELECT * FROM audit_logs ORDER BY id');
    check(!$stillActive($oid)&&$entryName($shared)===null&&!$preview()['preview_token'],'confirmed cleanup releases historical references exactly once');
    check(count($cf->requests)===$noCalls&&array_slice($after,0,count($before))===$before&&end($after)['event']==='local.history_cleaned','cleanup stays local and retains the full audit trail');
    rejects(fn()=>$confirm($plan),409,'cleanup token cannot be replayed');
    $history=$preview('history');
    check($contains($history,'operations',$legacyOp),'archived origin permits normal history retention');
    $confirm($history);
    check($db->value('SELECT before_json FROM dns_operations WHERE id=?',[$legacyOp])==='[]','original task payload pruned');
    check(json_decode($db->value('SELECT options_json FROM dns_operations WHERE id=?',[$legacyOp]),true)===['worker_recovery'=>$summary],
        'history cleanup retains only recovery metadata after removing old task payloads');
    $rejoined=$create($input('legacy','192.0.2.45'));
    check($rejoined===$legacy&&$at('legacy')[0]['content']==='192.0.2.45','rebuild proof survives pruning completed raw task payloads');
    $remove($legacy);

    $mixed=$create(array_replace($input('mixed'),['dns_mode'=>'proxied']));
    $service->remove($mixed,['mode'=>'forget'],'test');
    $mixedOrigin=(int)$service->detail($mixed)['origin_id'];
    $cf->records['sibling']=['id'=>'sibling','name'=>'mixed.recreate.test','type'=>'AAAA','content'=>'2001:db8::1','ttl'=>1,'proxied'=>true];
    $rawDelete($at('mixed')[0]);
    check($stillActive($mixedOrigin)&&!$contains($preview(),'origins',$mixedOrigin)
        &&in_array('sibling',array_column($cache->snapshot($zone)['records'],'id'),true),'fresh same-name sibling prevents release even if absent from the prior snapshot');

    $failedRead=$create($input('readback'));
    $service->remove($failedRead,['mode'=>'forget'],'test');
    $readOrigin=(int)$service->detail($failedRead)['origin_id'];
    $cf->readFailures['/zones/'.$cf->zone.'/dns_records']=['times'=>1,'status'=>503];
    $rawDelete($at('readback')[0]);
    check(!$cache->snapshot($zone)['loaded']&&$stillActive($readOrigin)&&!$contains($preview(),'origins',$readOrigin),'failed name readback keeps the origin and invalidates the cache');
    $cache->sync($zone,$cloud,'test');
    $resynced=$preview();
    check($contains($resynced,'origins',$readOrigin),'successful full sync restores eligibility for local cleanup');
    $confirm($resynced);

    $prior=$create($input('fence'));
    $service->remove($prior,['mode'=>'forget'],'test');
    $rawDelete($at('fence')[0]);
    $reused=$create($input('fence'));
    $service->remove($reused,['mode'=>'forget'],'test');
    $currentId=(int)$service->detail($reused)['origin_id'];
    $currentRows=$cache->snapshot($zone)['records'];
    $cache->store($zone,[]);
    check(!$contains($preview(),'origins',$currentId)&&$stillActive($currentId),'old deletion cannot authorize a new forget cycle with empty cache');
    $cache->store($zone,$currentRows);
    $rawDelete($at('fence')[0]);
    check($cf->records['untouched']===$sentinel&&$audit===$db->all('SELECT * FROM audit_logs ORDER BY id LIMIT '.count($audit)),'unrelated DNS and all prior audit records unchanged');
})();
