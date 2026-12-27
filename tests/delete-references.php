<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
use Panel\Services\{BulkRecords,ZoneRecords,ZoneDns,ObservedDns};
use Panel\Jobs\Worker;

(function()use($db,$cloud,$configs,$service,&$clients,$fakeDiagnostics){
    $db->run("DELETE FROM settings WHERE name='preview_mode'");
    $db->run('UPDATE domains SET next_check_at=NULL');
    $cf=new FakeCloudflare('ref-zone','warning.test');
    $account=$configs->save('accounts',['name'=>'References','token'=>str_repeat('m',40)],'test');
    $clients[$account]=$cf;$configs->sync($account);
    $zone=(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$account]);
    $profile=$configs->save('profiles',['name'=>'Review','account_id'=>$account,'zone_id'=>$cf->zone,'fallback_origin'=>'fallback.warning.test'],'test');
    $worker=new Worker($db,$cloud,$fakeDiagnostics);
    $cache=new ZoneDns($db);$bulk=new BulkRecords($db,$cloud);
    $target='edge.warning.test';
    foreach(['edge'=>'A','v6'=>'AAAA','alias'=>'CNAME','other'=>'A','txt'=>'TXT','fallback'=>'A'] as $id=>$type){
        $cf->records[$id]=['type'=>$type,'id'=>$id,'name'=>$id==='txt'?$target:$id.'.warning.test',
            'content'=>match($type){'AAAA'=>'2001:db8::4','CNAME'=>$target.'.','TXT'=>'test',default=>'192.0.2.36'},'ttl'=>60,'proxied'=>false];
    }
    $cache->sync($zone,$cloud,'test');
    $ref=fn($id)=>['id'=>'cf:'.$id,'expected_fingerprint'=>ObservedDns::fingerprint([$cf->records[$id]])];
    $plan=fn($records,$preview=true)=>$bulk->execute($zone,['action'=>'delete','preview'=>$preview,'records'=>$records],'test');
    $alias=fn($name,$host,$extra=[])=>$configs->save('entries',$extra+['name'=>$name,'kind'=>'cname','targets'=>[$host]],'test');
    $unbound=$alias('未绑定 / <one>','EDGE.warning.test.');
    $named=$alias('Draft',$target,['zone_id'=>$zone,'record_name'=>'planned']);
    $alias('IPv6','v6.warning.test');
    $alias('Alias','alias.warning.test');
    $old=$alias('Old',$target);$configs->delete('entries',$old,'test');
    $before=$cf->records;$audit=$db->value('SELECT COUNT(*) FROM audit_logs');
    $single=$plan([$ref('edge')])['items'][0];
    $details=$single['reference_details']??[];
    check($single['status']==='ready'&&in_array('未绑定 / <one>',array_column($details,'name'),true),'single delete warns about an unbound preferred CNAME target');
    check(in_array('Draft',array_column($details,'name'),true)&&!in_array('Old',array_column($details,'name'),true),'named undeployed entry included, deleted entry omitted');
    check(count(array_filter($details,fn($r)=>$r['kind']==='entry_target'&&!$r['deployed']))===2,'undeployed entries labelled explicitly');
    check(in_array('alias.warning.test',array_column($details,'name'),true),'same-zone CNAME pointing at selected DNS is listed');
    $mix=$plan(array_map($ref,['edge','v6','alias','txt','other','fallback']));
    [$edge,$ipv6,$cname,$txt,$other,$protected]=$mix['items'];
    check($mix['summary']['ready']===5&&$mix['summary']['failed']===1&&$edge['reference_details']===$details,'mixed batch mirrors single preview');
    check($ipv6['references']===['IPv6']&&$cname['references']===['Alias'],'AAAA and CNAME each get their own matching warning');
    check(!$txt['reference_details']&&!$other['reference_details'],'same-name TXT and unrelated record stay clear');
    check($protected['error']['code']==='dns_in_use'&&$protected['reference_details'],'in-use block still carries reference information');
    check($cf->records===$before&&$db->value('SELECT COUNT(*) FROM audit_logs')===$audit,'preview does not mutate DNS or audit');
    $alias('New dependency',$target);
    $stale=$plan([$ref('edge')+['expected_references'=>$edge['expected_references']],$ref('other')],false);
    check($stale['items'][0]['error']['code']==='dns_references_changed'&&$stale['summary']['queued']===1,'changed references cannot silently pass; independent selection can proceed');
    tick($worker,$db);
    check(!isset($cf->records['other'])&&isset($cf->records['edge']),'only eligible item removed');
    $accepted=$plan([$ref('edge')])['items'][0];
    check($plan([$ref('edge')+['expected_references'=>$accepted['expected_references']]],false)['summary']['queued']===1,'explicit acknowledgement accepts indirect references');
    tick($worker,$db);
    check(!isset($cf->records['edge'])&&isset($cf->records['txt'],$cf->records['alias']),'confirmed deletion retains sibling and referring records');

    $records=new ZoneRecords($db);
    $id=$records->create($zone,['name'=>'managed','entry_id'=>$unbound,'profile_id'=>$profile,'source_ip'=>'192.0.2.123','dns_mode'=>'dns_only'],'test')['items'][0]['domain_id'];
    tick($worker,$db,3);
    $alias('Managed target','managed.warning.test');
    $managed=['id'=>$id,'expected_version'=>1];
    $item=$plan([$managed])['items'][0];
    check($item['status']==='ready'&&$item['references']===['Managed target'],'managed preview shows incoming entry reference');
    check($service->detail($id)['status']==='active','managed preview did not queue removal');
    $submitted=$plan([$managed+['expected_rrset'=>$item['expected_rrset'],'expected_references'=>$item['expected_references']]],false);
    check($submitted['summary']['queued']===1,'managed delete confirmation accepts current references');
    tick($worker,$db);
    check($service->detail($id)['deleted_at']!==null,'managed removal completed');
})();
