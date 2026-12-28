<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
use Panel\Services\{AccountCleanup,BulkRecords,EntryAlias,ObservedDns,ZoneDns,ZoneRecords};
use Panel\Jobs\Worker;

(function()use($db,$cloud,$configs,$service,&$clients,$fakeDiagnostics){
    $db->run("DELETE FROM settings WHERE name='preview_mode'");
    $db->run('UPDATE domains SET next_check_at=NULL');
    $dns=new FakeCloudflare('edge-dns','visitor.test');
    $cf=new FakeCloudflare('edge-saas','edges.test');
    $cf->ready=true;
    $cf->fallbackOrigin=['origin'=>'default.edges.test','status'=>'active'];
    foreach([$dns,$cf] as $provider){
        $account=$configs->save('accounts',['name'=>$provider->zone,'token'=>str_repeat('w',40)],'test');
        $clients[$account]=$provider;
        $configs->sync($account);
        $zones[]=(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$account]);
    }
    [$visitor,$zone]=$zones;
    $profile=$configs->save('profiles',['name'=>'Entry withdrawal','account_id'=>$account,'zone_id'=>$cf->zone,'fallback_origin'=>'default.edges.test'],'test');
    $worker=new Worker($db,$cloud,$fakeDiagnostics);
    $records=new ZoneRecords($db);
    $cache=new ZoneDns($db);
    $bulk=new BulkRecords($db,$cloud);
    $cleanup=new AccountCleanup($db);
    $cf->records['live']=$live=['id'=>'live','name'=>'normal.edges.test','type'=>'A','content'=>'192.0.2.1','ttl'=>300,'proxied'=>true];
    $cache->sync($zone,$cloud,'test');$cache->sync($visitor,$cloud,'test');
    $alias=fn($label,$ips=[])=>$configs->save('entries',['name'=>$label,'zone_id'=>$zone,'record_name'=>$label,
        'kind'=>$ips?'ip':'cname','targets'=>$ips?:['target.example.test']],'test');
    $at=fn($label)=>array_values(array_filter($cf->records,fn($r)=>$r['name']===$label.'.edges.test'));
    $deploy=function($entry,$label)use($db,$service,$visitor,$profile,$records,$worker){
        $id=$records->create($visitor,['name'=>$label,'profile_id'=>$profile,'entry_id'=>$entry,'dns_mode'=>'preferred',
            'source_ip'=>'192.0.2.35','source_prefix'=>'src-'.$label],'test')['items'][0]['domain_id'];
        tick($worker,$db,7);
        check($service->detail($id)['status']==='active','preferred entry in use by '.$label);
        return $id;
    };
    $remove=function($id)use($worker,$db,$service){
        $service->remove($id,['mode'=>'delete_records'],'test');tick($worker,$db);
        check((bool)$service->detail($id)['deleted_at'],'preferred domain archived #'.$id);
    };
    $raw=function($r)use($worker,$db,$bulk,$zone){
        $ref=['id'=>'cf:'.$r['id'],'expected_fingerprint'=>ObservedDns::fingerprint([$r])];
        $result=$bulk->execute($zone,['action'=>'delete','records'=>[$ref],'preview'=>false],'test');
        check($result['summary']['queued']===1,'queued explicit entry DNS delete');
        $op=$result['items'][0]['operation_id'];tick($worker,$db);
        check($db->value('SELECT status FROM dns_operations WHERE id=?',[$op])==='completed','entry DNS deletion read back');
        return $op;
    };
    $preview=function($scope='resources')use(&$session,$cleanup){$session=[];return $cleanup->previewHistory('user:1',$session,['scope'=>$scope,'days'=>7]);};
    $confirm=function($plan)use(&$session,$cleanup){return $cleanup->confirmHistory('user:1',['confirm'=>true,'preview_token'=>$plan['preview_token']],$session);};
    $has=fn($plan,$kind,$id)=>(bool)array_filter($plan['items'],fn($r)=>$r['kind']===$kind&&$r['id']===$id);
    $name=fn($id)=>$db->value('SELECT hostname FROM entries WHERE id=?',[$id]);
    $route=fn($id)=>$db->one('SELECT * FROM entry_routes WHERE entry_id=?',[$id]);
    $audit=fn()=>$db->all('SELECT * FROM audit_logs ORDER BY id');

    // The deployed entry survives both business records. Only an explicit
    // withdrawal of the configuration AND the matching DNS can free its name.
    $first=$alias('shared');
    $a=$deploy($first,'first');$b=$deploy($first,'second');
    $original=$at('shared')[0];
    $routeHealth=fn($id)=>array_column($configs->list()['entries'],'route_status','id')[$id];
    check($routeHealth($first)==='matched','deployed CNAME matches the verified deployment');
    $cached=$cache->snapshot($zone)['records'];
    $cache->store($zone,array_values(array_filter($cached,fn($r)=>$r['id']!==$original['id'])));
    check($routeHealth($first)==='missing'&&in_array($first,array_column(array_filter($preview()['skipped'],fn($r)=>$r['reason']==='deployed'),'id'),true),
        'missing deployed CNAME reported without offering to remove it');
    $cache->store($zone,$cached);
    $remove($a);
    rejects(fn()=>$configs->delete('entries',$first,'test'),409,'second domain protects the shared entry');
    check($at('shared')===[$original]&&$service->detail($b)['status']==='active','shared route and second business unchanged');
    $remove($b);
    $configs->delete('entries',$first,'test');
    rejects(fn()=>$alias('shared'),409,'configuration deletion alone keeps deployed DNS reserved');
    check(!$has($preview(),'entries',$first)&&$at('shared')===[$original],'no cleanup while provider route remains');
    $prior=$audit();
    $raw($original);
    check(!$name($first)&&!$route($first)&&!$at('shared'),'confirmed deployed CNAME releases name and unique route');
    check(!$db->value('SELECT zone_ref FROM entries WHERE id=?',[$first])&&$db->value('SELECT COUNT(*) FROM domains WHERE entry_id=? AND deleted_at IS NOT NULL',[$first])==2,'release retains both archived relationships');
    check(array_slice($audit(),0,count($prior))===$prior&&$db->value("SELECT id FROM audit_logs WHERE event='entry.released'"),'automatic release appends audit without modifying prior events');
    (new EntryAlias($db))->assertBusiness('shared.edges.test',['dns_mode'=>'dns_only']);
    $second=$alias('shared',['192.0.2.35','2001:db8::35']);
    check($second!==$first&&$deploy($second,'first')===$a,'same preferred entry and business names redeploy');
    $pool=$at('shared');check(count($pool)===2,'new deployment owns two addresses');
    $cached=$cache->snapshot($zone)['records'];
    check($routeHealth($second)==='matched','deployed dual stack pool matches its receipt');
    $cache->store($zone,array_values(array_filter($cached,fn($r)=>$r['id']!==$pool[0]['id'])));
    check($routeHealth($second)==='changed'&&!$has($preview(),'invalid_entries',$second),'partially missing pool triggers a warning, never an automatic removal');
    $cache->store($zone,$cached);
    $remove($a);$configs->delete('entries',$second,'test');
    $raw($pool[0]);
    check($name($second)&&$route($second)&&!$has($preview(),'entries',$second)&&count($at('shared'))===1,'one deletion cannot free a multi-address entry');
    $raw($pool[1]);
    check(!$name($second)&&!$route($second),'last confirmed address frees the whole entry');
    // The deployed name is also available as a normal business hostname.
    $plain=$configs->save('entries',['name'=>'Plain','kind'=>'ip','targets'=>['192.0.2.12']],'test');
    $direct=$records->create($zone,['name'=>'shared','profile_id'=>$profile,'entry_id'=>$plain,
        'source_ip'=>'192.0.2.99','dns_mode'=>'dns_only'],'test')['items'][0]['domain_id'];
    tick($worker,$db,3);
    check($service->detail($direct)['status']==='active'&&$at('shared')[0]['content']==='192.0.2.99','former preferred alias works as a business record');
    $remove($direct);

    // A failed name readback leaves the same reservation as beta.34. Even a
    // confirmed deletion by ID must wait for a new complete snapshot.
    $legacy=$alias('legacy');$old=$deploy($legacy,'legacy-business');$remove($old);
    $configs->delete('entries',$legacy,'test');
    $rr=$at('legacy')[0];
    $cf->readFailures['/zones/'.$cf->zone.'/dns_records']=['times'=>1,'status'=>503];
    $op=$raw($rr);
    check(!$cache->snapshot($zone)['loaded']&&$name($legacy)&&!$has($preview(),'entries',$legacy),'failed readback keeps deployment and invalidates snapshot');
    $cache->sync($zone,$cloud,'test');
    $beforeCalls=count($cf->requests)+count($dns->requests);
    $synced=$cache->snapshot($zone)['synced_at'];
    $stamp=strtotime($db->value('SELECT created_at FROM dns_operations WHERE id=?',[$op]).' UTC');
    $db->run('UPDATE zone_dns_snapshots SET synced_at=? WHERE zone_ref=?',[gmdate('Y-m-d H:i:s',$stamp-1),$zone]);
    check(!$has($preview(),'entries',$legacy)&&$name($legacy),'an older snapshot cannot release a deployed prefix');
    $db->run('UPDATE zone_dns_snapshots SET synced_at=? WHERE zone_ref=?',[gmdate('Y-m-d H:i:s',$stamp+1),$zone]);
    check($has($preview(),'entries',$legacy),'a later snapshot confirms the deployed prefix receipt');
    $db->run('UPDATE zone_dns_snapshots SET synced_at=? WHERE zone_ref=?',[$synced,$zone]);
    $db->run("UPDATE dns_operations SET updated_at='2020-01-01 00:00:00' WHERE id=?",[$op]);
    check(!$has($preview('history'),'operations',$op),'history pruning waits for unresolved deployed deletion receipt');
    $prior=$audit();
    $plan=$preview();
    check($has($plan,'entries',$legacy)&&$name($legacy)&&$route($legacy)&&$prior===$audit()
        &&!str_contains(json_encode($plan),$rr['comment']),'resource preview is read only and does not expose receipts');
    $original=$db->value('SELECT before_json FROM dns_operations WHERE id=?',[$op]);
    $mismatch=json_decode($original,true);$mismatch[0]['ttl']=300;
    $db->run('UPDATE dns_operations SET before_json=? WHERE id=?',[json_encode($mismatch),$op]);
    rejects(fn()=>$confirm($plan),409,'changed deletion evidence cancels confirmation');
    check(!$has($preview(),'entries',$legacy)&&$name($legacy),'fingerprint mismatch keeps prefix');
    $db->run('UPDATE dns_operations SET before_json=?,zone_ref=? WHERE id=?',[$original,$visitor,$op]);
    check(!$has($preview(),'entries',$legacy),'receipt from another zone cannot free the same name');
    $db->run("UPDATE dns_operations SET zone_ref=?,updated_at='2020-01-01 00:00:00' WHERE id=?",[$zone,$op]);
    $plan=$preview();
    $saved=$cache->snapshot($zone)['records'];
    $cache->store($zone,[...$saved,array_replace($rr,['id'=>'different-id'])]);
    rejects(fn()=>$confirm($plan),409,'replacement at same hostname invalidates preview');
    check(!$has($preview(),'entries',$legacy)&&$route($legacy),'replacement preserved');
    $cache->store($zone,$saved);
    $db->run("UPDATE domains SET cf_hostname_id='retained-id' WHERE id=?",[$old]);
    check(!$has($preview(),'entries',$legacy),'retained SaaS identity protects archived references');
    $db->run('UPDATE domains SET cf_hostname_id=NULL WHERE id=?',[$old]);
    $db->run('UPDATE accounts SET active=0 WHERE id=?',[$account]);
    check(!$has($preview(),'entries',$legacy),'inactive account excluded');
    $db->run('UPDATE accounts SET active=1 WHERE id=?',[$account]);
    $dependency=$configs->save('entries',['name'=>'Chained','kind'=>'cname','targets'=>['legacy.edges.test']],'test');
    check(!$has($preview(),'entries',$legacy),'another configured entry still targets this name');
    $configs->delete('entries',$dependency,'test');
    $db->run("UPDATE dns_operations SET status='waiting' WHERE id=?",[$op]);
    check(!$has($preview(),'entries',$legacy),'incomplete provider operation never authorizes release');
    $db->run("UPDATE dns_operations SET status='completed',updated_at='2020-01-01 00:00:00' WHERE id=?",[$op]);
    $plan=$preview();$confirm($plan);
    rejects(fn()=>$confirm($plan),409,'confirmation cannot be replayed');
    check(!$route($legacy)&&!$name($legacy)&&!$has($preview(),'entries',$legacy),'legacy reservation released exactly once');
    check($beforeCalls===count($cf->requests)+count($dns->requests)&&$prior===array_slice($audit(),0,count($prior))
        &&$saved===$cache->snapshot($zone)['records'],'cleanup touches neither provider nor previous audit or unrelated snapshots');
    $prune=$preview('history');
    check($has($prune,'operations',$op),'resolved DNS evidence can age out');
    $confirm($prune);
    check($db->value('SELECT before_json FROM dns_operations WHERE id=?',[$op])==='[]'&&$alias('legacy')!==$legacy,'name survives history pruning and is reusable');

    // Simulate an external address added after the last DNS sync. Deleting
    // only the old ID must not release the prefix or hide the new record.
    $changed=$alias('changed',['192.0.2.48']);$remove($deploy($changed,'changed-business'));
    $configs->delete('entries',$changed,'test');
    $oldRecord=$at('changed')[0];
    $cf->records['sibling']=['id'=>'sibling','name'=>$oldRecord['name'],'type'=>'AAAA','content'=>'2001:db8::2','ttl'=>300,'proxied'=>false];
    $raw($oldRecord);
    check($name($changed)&&$route($changed)&&!$has($preview(),'entries',$changed)
        &&in_array('sibling',array_column($cache->snapshot($zone)['records'],'id'),true),'fresh same-name sibling prevents automatic and manual release');

    $from=$alias('prior');$to=$alias('current');
    $moved=$deploy($from,'switch');
    $service->configure($moved,['entry_id'=>$to],'test');tick($worker,$db,8);
    $configs->delete('entries',$from,'test');
    $raw($at('prior')[0]);
    check(!$route($from)&&!$name($from)&&$route($to)&&$service->detail($moved)['status']==='active'
        &&$at('current'),'an applied switch keeps history without reserving the deleted previous deployment');
    $remove($moved);

    // Reused external routes have no panel ownership marker.
    $external=$alias('external');
    $cf->records['external']=['id'=>'external','name'=>'external.edges.test','type'=>'CNAME','content'=>'target.example.test','ttl'=>60,'proxied'=>false];
    $remove($deploy($external,'external-business'));
    $configs->delete('entries',$external,'test');
    $raw($at('external')[0]);
    check($name($external)&&$route($external)&&!$has($preview(),'entries',$external),'external deployment is not recycled by owner name');
    check($cf->records['live']===$live,'unrelated provider record unchanged');
})();
