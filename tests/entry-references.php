<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Core\{AppException,Config,Database,Validator};
use Panel\Services\{AccountCleanup,DomainConfig,EntryHealth,ZoneDns};

(function()use($db,$configs,$service,&$clients){
    $cf=new FakeCloudflare('former-zone','former.test');
    $account=$configs->save('accounts',['name'=>'Past adoption','token'=>str_repeat('k',40)],'test');
    $clients[$account]=$cf;
    $configs->sync($account);
    $zone=(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$account]);
    $profile=$configs->save('profiles',['name'=>'History','account_id'=>$account,'zone_id'=>$cf->zone,'fallback_origin'=>'fallback.former.test'],'test');
    $origin=(int)$db->value('SELECT id FROM origins WHERE profile_id=?',[$profile]);
    $target='target.former.test';
    $create=fn($label,$alias=false)=>$configs->save('entries',['name'=>$label,'kind'=>'cname','targets'=>[$target]]
        +($alias?['zone_id'=>$zone,'record_name'=>$label]:[]),'test');
    $record=fn($id)=>$db->one('SELECT * FROM entries WHERE id=?',[$id]);
    $usage=fn($id)=>array_column($configs->list()['entries'],null,'id')[$id];
    $cache=new ZoneDns($db);
    $cleanup=new AccountCleanup($db);
    $preview=function()use($cleanup,&$session){
        $session=[];return $cleanup->previewHistory('user:1',$session,['scope'=>'resources']);
    };
    $eligible=fn($plan,$id)=>in_array($id,array_column(array_filter($plan['items'],fn($item)=>$item['kind']==='invalid_entries'),'id'),true);
    $reason=fn($plan,$id)=>array_column($plan['skipped'],'reason','id')[$id]??null;
    $audit=fn()=>$db->all('SELECT * FROM audit_logs ORDER BY id');
    $adopt=function($entry,$label)use($db,$account,$cf,$origin,$profile){
        $config=(new DomainConfig($db))->capture(['profile_id'=>$profile,'origin_id'=>$origin,'entry_id'=>$entry]);
        $config['dns_mode']='preferred';
        // An old observed name has no hostname field and is not a live receipt.
        $config['observed_dns']=[['zone_id'=>$cf->zone,'account_id'=>$account,'records'=>[['name'=>$label.'.former.test','type'=>'CNAME']]]];
        return $db->insert("INSERT INTO domains(hostname,profile_id,dns_account_id,dns_zone_id,entry_id,origin_id,status,adopted,applied_config)
            VALUES(?,?,?,?,?,?,'active',1,?)",[$label.'.former.test',$profile,$account,$cf->zone,$entry,$origin,Validator::json($config)]);
    };
    $entry=$create('Old entry');
    $domain=$adopt($entry,'app');
    $snapshot=$db->value('SELECT applied_config FROM domains WHERE id=?',[$domain]);
    $beforeCalls=count($cf->requests);
    $address=['type'=>'A','id'=>'old','name'=>$target,'content'=>'192.0.2.50','ttl'=>60,'proxied'=>false];
    $cache->store($zone,[$address]);
    check($usage($entry)['active_references']===1,'live entry and frozen configuration count once');
    $service->remove($domain,['mode'=>'forget'],'test');
    $original=$audit();
    $assert=function($active,$protected,$history,$label)use($configs,$entry,$usage,$db,$record){
        $row=$usage($entry);
        check([$row['active_references'],$row['protected_references'],$row['history_references']]==[$active,$protected,$history]
            &&$row['references']===$active+$protected&&$configs->references('entries',$entry)===$row['references']
            &&(new EntryHealth($db))->unused($record($entry))===!($active+$protected),$label);
    };
    $assert(0,0,1,'forgotten adoption with no remaining resources is historical only');
    check((new EntryHealth($db))->selectable($record($entry),$zone),'history alone allows optional cleanup on DNS deletion');
    $cache->store($zone,[]);
    check(!$eligible($preview(),$entry)&&$reason($preview(),$entry)==='no_receipt','history alone cannot authorize automatic cleanup');
    $db->insert("INSERT INTO dns_operations(zone_ref,record_id,hostname,action,actor,before_json,options_json,status,write_planned)
        VALUES(?,?,?,'delete','test',?,?,'completed',1)",[$zone,'old',$target,Validator::json([$address]),Validator::json(['entry_versions'=>[$entry=>1]])]);
    $cache->store($zone,[]);
    $ready=$preview();$savedSession=$session;
    check($eligible($ready,$entry),'matching current deletion receipt allows cleanup');
    $peer=new Database(Config::read()['db']);
    $peer->run("UPDATE domains SET cf_hostname_id='retained' WHERE id=?",[$domain]);
    $assert(0,1,0,'retained provider hostname protects the same historical row');
    check($reason($preview(),$entry)==='cloud_resources','cleanup explains cloud retention separately from current use');
    rejects(fn()=>$configs->delete('entries',$entry,'test'),409,'manual deletion also rejects retained hostname');
    try{
        $cleanup->confirmHistory('user:1',['confirm'=>true,'preview_token'=>$ready['preview_token']],$savedSession);
        throw new RuntimeException('stale cleanup confirmation accepted');
    }catch(AppException $e){
        check($e->errorCode==='cleanup_preview_changed'&&$record($entry)['deleted_at']===null,'new cloud resource invalidates previous confirmation');
    }
    $db->run("UPDATE domains SET adopted=0 WHERE id=?",[$domain]);
    $assert(0,1,0,'provider identity protects even a non-adopted archived domain');
    $db->run("UPDATE domains SET adopted=1,cf_hostname_id=NULL,hostname_created=1 WHERE id=?",[$domain]);
    $assert(0,1,0,'creation flag without provider ID remains protected');
    $db->run("UPDATE domains SET hostname_created=0,remote_json=? WHERE id=?",[Validator::json(['id'=>'retained']),$domain]);
    $assert(0,1,0,'stored remote hostname ID remains protected');
    $db->run('UPDATE domains SET remote_json=NULL WHERE id=?',[$domain]);
    $job=$db->insert("INSERT INTO jobs(domain_id,status) VALUES(?,'needs_attention')",[$domain]);
    $assert(1,0,0,'unfinished work on an archived domain counts as a current dependency');
    $db->run("UPDATE jobs SET status='cancelled',context_json=? WHERE id=?",[Validator::json(['creation_pending'=>true]),$job]);
    $assert(0,1,0,'unreconciled create does not become a historical reference on cancellation');
    $db->run('UPDATE jobs SET context_json=NULL WHERE id=?',[$job]);
    $source=$db->insert("INSERT INTO managed_sources(domain_id,account_id,zone_id,hostname,state) VALUES(?,?,?,?,'applied')",[$domain,$account,$cf->zone,'src.former.test']);
    $assert(0,1,0,'remaining managed origin protects entry');
    $db->run("UPDATE managed_sources SET state='deleted' WHERE id=?",[$source]);
    $txt=$db->insert("INSERT INTO verification_records(domain_id,purpose,name,value,fingerprint,zone_id,record_id,owned)
        VALUES(?,'ownership','_verify.former.test','test',?,?,?,1)",[$domain,hash('sha256','former'),$cf->zone,'txt']);
    $assert(0,1,0,'remaining verification TXT protects entry');
    $db->run("UPDATE verification_records SET status='deleted' WHERE id=?",[$txt]);
    $planned=$db->insert("INSERT INTO dns_changes(domain_id,job_id,account_id,zone_id,action,purpose) VALUES(?,?,?,?,'create','routing')",[$domain,$job,$account,$cf->zone]);
    $assert(0,1,0,'unresolved provider write protects entry');
    $db->run("UPDATE dns_changes SET state='cancelled' WHERE id=?",[$planned]);
    $cache->store($zone,[['name'=>'app.former.test','type'=>'CNAME','content'=>$target,'id'=>'app']]);
    $assert(0,1,0,'business DNS still visible in its own zone is protected');
    $cache->store($zone,[]);
    $other=$adopt($entry,'also');
    $assert(1,0,1,'active and historical domains on a shared entry counted separately');
    rejects(fn()=>$configs->delete('entries',$entry,'test'),409,'history cannot weaken the remaining active dependency');
    check($audit()===$original,'previews, conflicts and reference reads do not write extra audits');
    $service->remove($other,['mode'=>'forget'],'test');
    $change=$db->insert("INSERT INTO domain_changes(domain_id,from_config,to_config,status) VALUES(?,?,?,'applying')",[$other,$snapshot,$snapshot]);
    $assert(1,0,2,'both sides of one pending switch count once');
    $db->run("UPDATE domain_changes SET status='abandoned' WHERE id=?",[$change]);
    $assert(0,0,2,'finished dependencies no longer block historical cleanup');
    $calls=count($cf->requests);
    check($calls===$beforeCalls&&$db->value('SELECT applied_config FROM domains WHERE id=?',[$domain])===$snapshot,'no provider calls or rewrites of historical snapshots');
    $manual=$create('legacy-prefix',true);
    $id=$adopt($manual,'manual');
    $service->remove($id,['mode'=>'forget'],'test');
    $cache->store($zone,[['id'=>'alias-only','type'=>'CNAME','name'=>'legacy-prefix.former.test','content'=>$target]]);
    check($usage($manual)['protected_references']===1&&$reason($preview(),$manual)==='cloud_resources',
        'a live adopted alias is protected without a local deployment receipt');
    rejects(fn()=>$configs->delete('entries',$manual,'test'),409,'manual removal preserves a live historical alias');
    $cache->store($zone,[]);
    $configs->delete('entries',$manual,'test');
    check($record($manual)['deleted_at']&&$record($manual)['hostname']===null,'history alone releases an undeployed prefix on explicit deletion');
    $reserved=$create('reserved',true);
    $id=$adopt($reserved,'reserved-app');
    $service->remove($id,['mode'=>'forget'],'test');
    $db->run("INSERT INTO entry_routes(entry_id,account_id,zone_id,hostname,desired_json,state) VALUES(?,?,?,?,?,'applied')",
        [$reserved,$account,$cf->zone,'reserved.former.test','[]']);
    rejects(fn()=>$configs->delete('entries',$reserved,'test'),409,'an adopted deployment remains protected even with an empty DNS snapshot');
    check($usage($reserved)['protected_references']===1&&!$eligible($preview(),$reserved),'retained deployment cannot be archived by cleanup');
    $db->run("UPDATE entries SET active=0,deleted_at=UTC_TIMESTAMP() WHERE id=?",[$reserved]);
    check((new Panel\Services\UnusedResources($db))->entryPlan($record($reserved))===null,'legacy reserved deployment never loses its route');
    check($db->value('SELECT COUNT(*) FROM entry_routes WHERE entry_id=?',[$reserved])==1,'deployment proof retained');
})();
