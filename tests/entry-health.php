<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
use Panel\Services\{AccountCleanup,BulkRecords,EntryHealth,ObservedDns,Settings,ZoneDns,ZoneRecords};
use Panel\Jobs\Worker;

(function()use($db,$cloud,$configs,$service,&$clients,$fakeDiagnostics){
    $db->run("DELETE FROM settings WHERE name='preview_mode'");
    $db->run('UPDATE domains SET next_check_at=NULL');
    $cf=new FakeCloudflare('target-zone','targets.test');$cf->ready=true;
    $cf->fallbackOrigin=['origin'=>'default.targets.test','status'=>'active'];
    $account=$configs->save('accounts',['name'=>'Targets','token'=>str_repeat('i',40)],'test');
    $clients[$account]=$cf;$configs->sync($account);
    $zone=(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$account]);
    $profile=$configs->save('profiles',['name'=>'Targets','account_id'=>$account,'zone_id'=>$cf->zone,'fallback_origin'=>'default.targets.test'],'test');
    $worker=new Worker($db,$cloud,$fakeDiagnostics);
    $cache=new ZoneDns($db);$bulk=new BulkRecords($db,$cloud);$cleanup=new AccountCleanup($db);
    $sync=fn()=>$cache->sync($zone,$cloud,'test');
    $alias=fn($name,$target,$prefix='')=>$configs->save('entries',['name'=>$name,'kind'=>'cname','targets'=>[$target]]
        +($prefix?['zone_id'=>$zone,'record_name'=>$prefix]:[]),'test');
    $get=fn($id)=>$db->one('SELECT * FROM entries WHERE id=?',[$id]);
    $state=fn($id)=>(new EntryHealth($db))->status($get($id));
    $alive=fn($id)=>$get($id)['deleted_at']===null;
    $ref=fn($id)=>['id'=>'cf:'.$id,'expected_fingerprint'=>ObservedDns::fingerprint([$cf->records[$id]])];
    $plan=fn($rows,$preview=true,$actor='user:1')=>$bulk->execute($zone,['action'=>'delete','preview'=>$preview,'records'=>$rows],$actor);
    $submit=fn($item,$ids)=>array_intersect_key($item,array_flip(['id','expected_version','expected_fingerprint','expected_rrset','expected_references']))+['remove_entry_ids'=>$ids];
    $offered=fn($item)=>array_column(array_filter($item['reference_details'],fn($r)=>!empty($r['removable'])),'entry_id');
    $preview=function($scope='resources')use(&$session,$cleanup){$session=[];return $cleanup->previewHistory('user:1',$session,['scope'=>$scope,'days'=>7]);};
    $confirm=function($p)use(&$session,$cleanup){return $cleanup->confirmHistory('user:1',['confirm'=>true,'preview_token'=>$p['preview_token']],$session);};
    $includes=fn($p,$id)=>(bool)array_filter($p['items'],fn($r)=>$r['kind']==='invalid_entries'&&$r['id']===$id);
    $audit=fn()=>$db->all('SELECT * FROM audit_logs ORDER BY id');
    foreach(['edge','sibling','v6','keep','failed','late','read','change','default','occupied','chain','dual','normal'] as $key){
        $cf->records[$key]=['name'=>($key==='v6'?'sibling':$key).'.targets.test','type'=>$key==='edge'?'CNAME':($key==='v6'?'AAAA':'A'),
            'content'=>$key==='edge'?'outside.test':($key==='v6'?'2001:db8::37':'192.0.2.37'),'id'=>$key,'ttl'=>60,'proxied'=>false];
    }
    $original=$cf->records['normal'];
    $draft=$alias('Unbound','EDGE.targets.test.');
    $named=$alias('Named','edge.targets.test','alias');
    $other=$alias('Separate','keep.targets.test');
    $planned=$alias('Never configured','never.targets.test');
    $external=$alias('Outside','external.other.test');
    check($state($draft)==='unknown','unsynced target needs verification');
    $sync();
    check($state($draft)==='present'&&$state($external)==='unknown','local address present, external target unknown');
    check($state($planned)==='missing'&&!$includes($preview(),$planned),'a never-configured name is not eligible for cleanup');
    $db->run("INSERT INTO settings(name,value) VALUES(?,'1')",['dns_stale_'.$zone]);
    check($state($draft)==='unknown','stale snapshot cannot prove availability or absence');
    $db->run('DELETE FROM settings WHERE name=?',['dns_stale_'.$zone]);
    $db->run("UPDATE zone_dns_snapshots SET synced_at='2020-01-01 00:00:00' WHERE zone_ref=?",[$zone]);
    check($state($planned)==='unknown','old DNS snapshots are inconclusive');
    $db->run('UPDATE accounts SET active=0 WHERE id=?',[$account]);
    check($state($draft)==='unknown','disabled owner cannot authorize cleanup');
    $db->run('UPDATE accounts SET active=1 WHERE id=?',[$account]);
    $cache->store($zone,[...array_values($cf->records),['name'=>'*.targets.test','type'=>'A','content'=>'192.0.2.9','id'=>'wild']]);
    check($state($planned)==='unknown','wildcard does not count as confirmed missing');
    $sync();
    $prior=$audit();$both=$plan([$ref('edge'),$ref('keep')])['items'];
    [$one,$two]=$both;
    check(count($offered($one))===2&&in_array($draft,$offered($one),true)&&in_array($named,$offered($one),true),'named and unbound undeployed entries can be selected');
    check($offered($two)===[$other]&&$audit()===$prior,'batch preview is isolated by hostname and read-only');
    foreach([[$other],[$draft,$draft],[(string)$draft]] as $bad){
        check($plan([$submit($one,$bad)],false)['summary']['failed']===1,'invalid entry selection rejected');
    }
    check($plan([$submit($one,[$draft])],false,'api:1')['items'][0]['error']['status']===403,'domain API key cannot modify entry settings');
    $sent=$plan([$submit($one,[$named]),$submit($two,[])],false);
    check($sent['summary']['queued']===2&&$alive($named)&&$alive($other),'submission alone cannot archive an entry');
    tick($worker,$db,2);
    check(!$alive($named)&&!$get($named)['hostname']&&!$get($named)['zone_ref']&&$alive($draft),'only explicitly selected draft archived and prefix released');
    check($alive($other)&&$state($other)==='missing'&&$state($draft)==='missing','unchecked entries retained and flagged');
    check(!$db->value('SELECT COUNT(*) FROM entry_routes WHERE entry_id=?',[$named]),'optional removal creates no route');
    $calls=count($cf->requests);$before=$audit();$p=$preview();
    check($includes($p,$draft)&&$includes($p,$other)&&!$includes($p,$planned)&&$before===$audit(),'history preview includes only proven, unused invalid entries');
    $cache->store($zone,[...array_values($cf->records),['id'=>'replacement','name'=>'edge.targets.test','type'=>'A','content'=>'192.0.2.55']]);
    rejects(fn()=>$confirm($p),409,'same name recreated invalidates cleanup confirmation');
    check($alive($draft)&&$alive($other),'stale confirmation leaves every entry unchanged');
    $cache->store($zone,array_values($cf->records));$p=$preview();
    check(!$includes($p,$draft)&&$includes($p,$other),'external recreation then disappearance revokes only the affected native receipt');
    $db->run("UPDATE entries SET name='Renamed' WHERE id=?",[$other]);
    rejects(fn()=>$confirm($p),409,'draft edit requires a new cleanup preview');
    $p=$preview();$confirm($p);
    check(!$alive($other)&&$alive($draft)&&$alive($planned)&&!$includes($preview(),$draft),'confirmed history cleanup removes only previewed invalid targets');
    check(count($cf->requests)===$calls&&array_slice($audit(),0,count($before))===$before,'history cleanup retains old audit rows without provider calls');
    check((int)$db->value("SELECT count(*) FROM audit_logs WHERE event='entry.invalid_archived'")>=2,'entry archiving appends individual audit events');
    rejects(fn()=>$confirm($p),409,'cleanup token cannot be replayed');

    // A prior deletion is not authority over a new draft, even at the same prefix.
    $rebuilt=$alias('Named','edge.targets.test','alias');
    $newPrefix=$alias('New prefix','edge.targets.test','next-alias');
    $newDraft=$alias('Unbound','edge.targets.test');
    $reused=$preview();
    foreach([$rebuilt,$newPrefix,$newDraft] as $newId){
        check($state($newId)==='missing'&&!$includes($reused,$newId),'same-name recreation cannot inherit a deleted entry receipt #'.$newId);
    }
    check($rebuilt!==$named&&$get($rebuilt)['hostname']==='alias.targets.test','a released prefix belongs only to its new entry');
    $cf->records['again']=['name'=>'edge.targets.test','id'=>'again','type'=>'CNAME','content'=>'other.test','proxied'=>false,'ttl'=>60];
    $sync();
    $beforeEdit=$plan([$ref('again')])['items'][0];
    $roundTrip=function(int $id,string $target)use($configs):void{
        foreach(['temporary.other.test',$target] as $value){
            $configs->update('entries',$id,['targets'=>[$value]],'user:1');
        }
    };
    $roundTrip($rebuilt,'edge.targets.test');
    $stale=$plan([$submit($beforeEdit,[$rebuilt])],false);
    check($stale['items'][0]['error']['code']==='dns_references_changed','edit and revert invalidates deletion preview even with identical fields');
    $fresh=$plan([$ref('again')])['items'][0];
    $submitAgain=$plan([$submit($fresh,[$rebuilt])],false)['items'][0];
    $opId=$submitAgain['operation_id'];
    $options=json_decode($db->value('SELECT options_json FROM dns_operations WHERE id=?',[$opId]),true);
    check($options['entry_versions'][$rebuilt]===3&&$options['entry_versions'][$newDraft]===1&&$options['entry_versions'][$newPrefix]===1,'fresh deletion binds only the reviewed versions including unchecked entries');
    $roundTrip($rebuilt,'edge.targets.test');
    $lateDraft=$alias('After submission','edge.targets.test');
    tick($worker,$db);
    $p=$preview();
    check(!isset($cf->records['again'])&&$alive($rebuilt)&&!$includes($p,$rebuilt)&&!$includes($p,$lateDraft),'queued removal skips edited and newly added entries');
    check($includes($p,$newDraft)&&$includes($p,$newPrefix),'a new DNS lifecycle issues its own receipts for unedited entries');
    $roundTrip($newDraft,'edge.targets.test');
    rejects(fn()=>$confirm($p),409,'cleanup confirmation expires after a target round trip');
    $p=$preview();
    check(!$includes($p,$newDraft)&&$includes($p,$newPrefix),'fresh preview excludes the revised target while retaining eligible peers');
    $db->run("UPDATE dns_operations SET options_json='{}' WHERE id=?",[$opId]);
    check(!$includes($preview(),$newPrefix),'legacy DNS receipts without a binding cannot authorize cleanup');
    $db->run('UPDATE dns_operations SET options_json=? WHERE id=?',[json_encode($options),$opId]);
    $confirm($preview());
    check(!$alive($newPrefix)&&$alive($rebuilt)&&$alive($newDraft)&&$alive($lateDraft),'confirmation retires only an unchanged entry of this generation');
    $sibling=$alias('Multi-address','sibling.targets.test');
    $queue=function($key,$id)use($ref,$plan,$submit){
        $item=$plan([$ref($key)])['items'][0];
        check($plan([$submit($item,[$id])],false)['summary']['queued']===1,'opt-in queued for '.$key);
    };
    $queue('sibling',$sibling);tick($worker,$db);
    check($alive($sibling)&&$state($sibling)==='present'&&isset($cf->records['v6']),'surviving AAAA protects the draft');
    $queue('v6',$sibling);tick($worker,$db);
    check(!$alive($sibling),'last remaining address removal retires selected entry');
    $failed=$alias('Retry','failed.targets.test');$queue('failed',$failed);$cf->failDelete=true;tick($worker,$db);
    check($alive($failed)&&isset($cf->records['failed']),'failed cloud deletion never removes the entry');
    $cf->failDelete=false;
    $db->run("UPDATE dns_operations SET run_at=UTC_TIMESTAMP() WHERE zone_ref=? AND record_id='failed'",[$zone]);
    tick($worker,$db);
    check(!$alive($failed),'successful retry applies original opt-in once');
    $late=$alias('Late','late.targets.test');$queue('late',$late);
    $settings=new Settings($db);$settings->save(['entry_id'=>$late],'test');tick($worker,$db);
    check($alive($late)&&!$includes($preview(),$late),'new default dependency protects an already queued entry');
    $settings->save(['entry_id'=>null],'test');
    $change=$alias('Change','change.targets.test');$queue('change',$change);
    $configs->update('entries',$change,['targets'=>['normal.targets.test']],'test');tick($worker,$db);
    check($alive($change)&&$state($change)==='present','changed target remains untouched by worker');
    $unread=$alias('No proof','read.targets.test');$queue('read',$unread);
    $cf->readFailures['/zones/target-zone/dns_records']=['times'=>1,'status'=>503];tick($worker,$db);
    check($alive($unread)&&!isset($cf->records['read'])&&$db->value("SELECT status FROM dns_operations WHERE zone_ref=? AND record_id='read'",[$zone])==='completed','failed final lookup preserves entry without retrying successful DNS deletion');
    check($state($unread)==='unknown'&&!$includes($preview(),$unread),'readback failure also blocks historical cleanup until a successful sync');
    $sync();
    check($state($unread)==='missing'&&$includes($preview(),$unread),'fresh sync restores confirmed cleanup eligibility');
    $blocked=$alias('Used','normal.targets.test','occupied');
    $chained=$alias('Chained','normal.targets.test','linked');$alias('Next','linked.targets.test');
    $normal=$plan([$ref('normal')])['items'][0];
    check($offered($normal)===[$change],'an alias with existing DNS or another configured reference cannot be selected');
    $deployed=$alias('Deployed','normal.targets.test','deploy');
    $db->run("INSERT INTO entry_routes(entry_id,account_id,zone_id,hostname,desired_json,state) VALUES(?,?,?,?,?,'applied')",
        [$deployed,$account,$cf->zone,'deploy.targets.test','[]']);
    $reserved=$alias('Pending deployment','normal.targets.test','pending');
    $db->run("INSERT INTO entry_routes(entry_id,account_id,zone_id,hostname,desired_json) VALUES(?,?,?,?,?)",
        [$reserved,$account,$cf->zone,'pending.targets.test','[]']);
    check($offered($plan([$ref('normal')])['items'][0])===[$change],'deployed and planned routes are never automatic cleanup candidates');
    $busy=$db->insert("INSERT INTO dns_operations(zone_ref,record_id,hostname,action,actor,before_json,options_json,status)
        VALUES(?,?,?,'preferred','qa','[]',?,'needs_attention')",[$zone,'busy','other.targets.test',json_encode(['entry_id'=>$change])]);
    check(!$offered($plan([$ref('normal')])['items'][0]),'unfinished DNS conversion protects a selected entry');
    $db->run("UPDATE dns_operations SET status='completed' WHERE id=?",[$busy]);
    $collision=$alias('Collision','chain.targets.test','unpublished');
    $queue('chain',$collision);
    $cf->records['unexpected']=['id'=>'unexpected','type'=>'A','name'=>'unpublished.targets.test','content'=>'192.0.2.44','proxied'=>false,'ttl'=>60];
    tick($worker,$db);
    check($alive($collision)&&isset($cf->records['unexpected'])&&!$includes($preview(),$collision),'late external alias DNS invalidates the snapshot and blocks subsequent cleanup');
    $sync();
    check(!$includes($preview(),$collision),'occupied prefix remains protected after sync');
    check($plan([$ref('default')])['items'][0]['error']['code']==='dns_in_use','fallback DNS remains blocked');
    $ghost=$alias('Late sibling','dual.targets.test');
    $queue('dual',$ghost);
    $cf->records['sibling-new']=['id'=>'sibling-new','type'=>'AAAA','name'=>'dual.targets.test','content'=>'2001:db8::40','proxied'=>false,'ttl'=>60];
    tick($worker,$db);
    check($alive($ghost)&&$state($ghost)==='present'&&!$includes($preview(),$ghost),'a sibling added in Cloudflare after the preview is retained in the local snapshot');
    $records=new ZoneRecords($db);
    $managed=$records->create($zone,['name'=>'managed','profile_id'=>$profile,'entry_id'=>$external,
        'source_ip'=>'192.0.2.37','dns_mode'=>'preferred','source_prefix'=>'src-managed'],'test')['items'][0]['domain_id'];
    tick($worker,$db,7);
    check($service->detail($managed)['status']==='active','managed preferred business active');
    $linked=$alias('Managed link','managed.targets.test','spare');
    $kept=$alias('Managed retained','managed.targets.test');
    $edited=$alias('Managed edited','managed.targets.test');
    $sync();
    $item=$plan([['id'=>$managed,'expected_version'=>1]])['items'][0];
    check(in_array($linked,$offered($item),true),'managed removal offers eligible target');
    $payload=$submit($item,[$linked,$edited])+['mode'=>'delete_records'];
    rejects(fn()=>$service->remove($managed,$payload,'api:1'),403,'direct DELETE cannot bypass entry admin restrictions');
    rejects(fn()=>$service->remove($managed,array_diff_key($payload,['expected_rrset'=>1]),'user:1'),409,'managed opt-in needs the DNS baseline');
    $removal=$service->remove($managed,$payload,'user:1');
    $roundTrip($edited,'managed.targets.test');
    check($alive($linked),'managed opt-in waits for actual removal');
    tick($worker,$db);
    check(!$alive($linked)&&$alive($kept)&&$includes($preview(),$kept),'verified managed removal archives selected entry and leaves evidence for history cleanup');
    $same=$alias('Managed link','managed.targets.test','spare');
    $p=$preview();
    check($alive($edited)&&!$includes($p,$edited)&&!$includes($p,$same),'managed receipt cannot transfer to a revised entry or a replacement at the same prefix');
    $ctx=json_decode($db->value('SELECT context_json FROM jobs WHERE id=?',[$removal['job_id']]),true);
    $legacy=$ctx;unset($legacy['entry_versions']);
    $db->run('UPDATE jobs SET context_json=? WHERE id=?',[json_encode($legacy),$removal['job_id']]);
    check(!$includes($preview(),$kept),'unbound legacy managed deletion stays in history without authorizing cleanup');
    $db->run('UPDATE jobs SET context_json=? WHERE id=?',[json_encode($ctx),$removal['job_id']]);
    check($includes($preview(),$kept),'managed receipt is still valid until the target reappears');
    $cache->store($zone,[...array_values($cf->records),['id'=>'restored','name'=>'managed.targets.test','type'=>'AAAA','content'=>'2001:db8::39']]);
    $cache->store($zone,array_values($cf->records));
    check(!$includes($preview(),$kept),'external recreation then disappearance revokes managed receipts too');
    $confirm($preview());
    check($alive($kept)&&$alive($same)&&$alive($edited),'managed cleanup preserves new and edited drafts after confirmation');
    check($cf->records['normal']===$original&&array_slice($audit(),0,count($prior))===$prior,'unrelated DNS and audit unchanged');
})();
