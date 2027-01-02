<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Auth\Auth;
use Panel\Core\{Database,Config};
use Panel\Jobs\{Worker,WorkerSupervisor};
use Panel\Services\{Audit,BulkRecords,DnsOperations,ObservedDns,RemovalDns,ZoneDns,ZoneRecords};

// Only run inside the disposable integration suite. MySQL's temporary table
// shadows the audit table on this connection, without modifying prior events.
(function()use($db,$cloud,$service,$configs,&$clients,$fakeDiagnostics){
    $db->run("DELETE FROM settings WHERE name='preview_mode'");
    $db->run("UPDATE jobs SET status='cancelled' WHERE status IN ('queued','waiting')");
    $db->run("UPDATE dns_operations SET status='failed' WHERE status IN ('queued','waiting','waiting_domain')");
    $db->run('UPDATE domains SET next_check_at=NULL');
    $history=$db->all('SELECT * FROM audit_logs ORDER BY id');
    $actor='user:1';
    $fake=new FakeCloudflare('zone55','review55.test');
    $acct=$configs->save('accounts',['name'=>'test55','token'=>str_repeat('z',40)],$actor);
    $clients[$acct]=$fake;
    $configs->sync($acct);
    $zone=(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$acct]);
    $profile=$configs->save('profiles',['name'=>'service55','account_id'=>$acct,'zone_id'=>$fake->zone,
        'cname_target'=>'saas.review55.test','fallback_origin'=>'origin.review55.test'],$actor);
    $entry=$configs->save('entries',['name'=>'target55','kind'=>'cname','targets'=>['prior.edge.test']],$actor);
    $worker=new Worker($db,$cloud,$fakeDiagnostics);
    $records=new ZoneRecords($db);
    $bulk=new BulkRecords($db,$cloud);
    $ops=new DnsOperations($db,$cloud);
    $new=fn($name,$replace=false)=>$records->create($zone,['name'=>$name,'type'=>'A','source_ip'=>'9.9.9.10',
        'dns_mode'=>'dns_only','profile_id'=>$profile,'entry_id'=>$entry,'replace_existing'=>$replace],$actor)['items'][0];
    $job=fn($id)=>$db->one('SELECT * FROM jobs WHERE id=?',[$id]);
    $domain=fn($id)=>$db->one('SELECT * FROM domains WHERE id=?',[$id]);
    $writes=fn()=>count(array_filter($fake->requests,fn($r)=>$r['method']!=='GET'));
    $add=function($name,$id,$ip='9.9.9.10')use($fake){
        return $fake->records[$id]=['id'=>$id,'name'=>$name.'.review55.test','type'=>'A','content'=>$ip,'ttl'=>120,'comment'=>'external','proxied'=>false];
    };
    $swap=function($name)use($fake,$add){
        foreach($fake->records as $id=>$record){if($record['name']===$name.'.review55.test'){unset($fake->records[$id]);}}
        $add($name,'new-'.$name);
    };

    $test=$new('afterverify');
    tick($worker,$db,2);
    $reads=0;
    $fake->beforeRead=function($path,$query)use(&$reads,$swap){
        if(($query['name']??'')==='afterverify.review55.test'&&++$reads===2){$swap('afterverify');}
    };
    tick($worker,$db);
    $fake->beforeRead=null;
    $baseline=(new RemovalDns($db))->baseline($domain($test['domain_id']));
    check($reads===2&&count($baseline)===1&&!isset($baseline['new-afterverify']),'post-verification refresh cannot grant deletion authority to a replacement');
    $prior=$job($test['job_id'])['context_json'];
    $legacy=['verified_routing'=>RemovalDns::fingerprints(array_values($fake->records),'afterverify.review55.test')];
    $db->run('UPDATE jobs SET context_json=? WHERE id=?',[json_encode($legacy),$test['job_id']]);
    rejects(fn()=>(new RemovalDns($db))->baseline($domain($test['domain_id'])),409,'old refreshed baseline cannot supersede the original create receipt');
    $db->run('UPDATE jobs SET context_json=? WHERE id=?',[$prior,$test['job_id']]);
    $before=$writes();
    $rm=$service->remove($test['domain_id'],['mode'=>'delete_records'],$actor);
    tick($worker,$db);
    check($job($rm['job_id'])['status']==='needs_attention'&&isset($fake->records['new-afterverify'])&&$writes()===$before,'managed deletion preserves same-value external replacement');

    $test=$new('firstwrite',true);
    $add('firstwrite','prior','9.9.9.12');
    tick($worker,$db);
    $swap('firstwrite');$fake->records['new-firstwrite']['content']='9.9.9.13';
    $before=$writes();
    tick($worker,$db);
    check($job($test['job_id'])['status']==='needs_attention'&&$writes()===$before,'direct replace authorization expires if preflight DNS changes');

    foreach(['identity','ttl','comment'] as $field){
        $test=$new($field);tick($worker,$db,3);
        $input=['action'=>'set_mode','dns_mode'=>'proxied','records'=>[['id'=>$test['domain_id'],'expected_version'=>1]]];
        $preview=$bulk->execute($zone,$input,$actor)['items'][0];
        $queued=$bulk->execute($zone,['records'=>[$preview],'preview'=>false]+$input,$actor)['items'][0];
        if($field==='identity'){$swap($field);}
        else{foreach($fake->records as $k=>$r){if($r['name']===$field.'.review55.test'){$fake->records[$k][$field]=$field==='ttl'?300:'external';}}}
        $before=$writes();tick($worker,$db,2);
        check($job($queued['job_id'])['status']==='needs_attention'&&$writes()===$before,"cloud toggle rejects changed $field before routing");
    }

    $failAudit=function(string $event,callable $operation)use($db){
        $mysql=$db->driver==='mysql';
        if($mysql){
            $db->pdo->exec("CREATE TEMPORARY TABLE audit_logs (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,actor VARCHAR(100),event VARCHAR(100),
                message TEXT,domain_id BIGINT,job_id BIGINT,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,CHECK(event <> '$event')) ENGINE=InnoDB");
        }else{
            $db->pdo->exec("CREATE TEMP TRIGGER audit_fault BEFORE INSERT ON main.audit_logs WHEN NEW.event='$event' BEGIN SELECT RAISE(ABORT,'test abort'); END");
        }
        try{$operation();}
        finally{$db->pdo->exec($mysql?'DROP TEMPORARY TABLE audit_logs':'DROP TRIGGER temp.audit_fault');}
    };
    $expectAbort=function(callable $fn){
        try{$fn();}catch(PDOException){return;}
        throw new RuntimeException('Missing audit failure');
    };
    $auth=new Auth($db);
    $keys=fn()=>$db->value('SELECT COUNT(*) FROM api_tokens');
    $initial=$keys();
    $failAudit('api_key.created',fn()=>$expectAbort(fn()=>$auth->createToken(['name'=>'atomic','scopes'=>['domains:read']],$actor)));
    check($keys()===$initial,'API key issuance rolls back if the audit cannot commit');
    $key=$auth->createToken(['name'=>'revoke','scopes'=>['domains:read']],$actor);
    $failAudit('api_key.revoked',fn()=>$expectAbort(fn()=>$auth->revokeToken($key['id'],$actor)));
    check(!$db->value('SELECT revoked_at FROM api_tokens WHERE id=?',[$key['id']]),'audit failure leaves token revocation retryable');
    $auth->revokeToken($key['id'],$actor);
    $auth->revokeToken($key['id'],$actor);
    check($db->value("SELECT COUNT(*) FROM audit_logs WHERE event='api_key.revoked' AND message=?",['撤销 API Key #'.$key['id']])==1,'token revocation writes one final audit');

    foreach(['dns.create','dns.mode_applied'] as $event){
        $test=$new($event==='dns.create'?'writeaudit':'doneaudit');
        $before=$writes();
        tick($worker,$db,$event==='dns.create'?1:2);
        $failAudit($event,fn()=>tick($worker,$db));
        check($job($test['job_id'])['status']==='needs_attention',"failed $event audit does not leave a completed job");
        if($event==='dns.create'){
            check($db->value('SELECT state FROM dns_changes WHERE job_id=?',[$test['job_id']])==='planned','failed audit rolls receipt back to planned');
        }
        $service->action($test['domain_id'],'retry',$actor);
        tick($worker,$db,2);
        check($job($test['job_id'])['status']==='completed'&&$writes()===$before+1
            &&$db->value('SELECT COUNT(*) FROM audit_logs WHERE job_id=? AND event=?',[$test['job_id'],$event])==1,"$event recovery does not repeat DNS or omit its audit");
    }

    $prepare=function($name)use($add,$fake,$db,$zone,$profile,$entry,$actor,$bulk){
        $r=$add($name,$name);
        (new ZoneDns($db))->store($zone,array_values($fake->records));
        $req=['action'=>'set_mode','dns_mode'=>'preferred','profile_id'=>$profile,'entry_id'=>$entry,
            'records'=>[['id'=>'cf:'.$name,'expected_fingerprint'=>ObservedDns::fingerprint([$r])]]];
        $item=$bulk->execute($zone,$req,$actor)['items'][0];
        check($item['status']==='ready'&&isset($item['expected_rrset']),'preferred preview binds target and DNS');
        return fn()=>$bulk->execute($zone,['records'=>[$item],'preview'=>false]+$req,$actor)['items'][0];
    };
    $setTarget=fn($target)=>$configs->update('entries',$entry,['targets'=>[$target]],$actor);
    $confirm=$prepare('stale');$before=$writes();
    $setTarget('other.edge.test');$setTarget('prior.edge.test');
    check($confirm()['status']==='failed'&&$writes()===$before,'target round trip invalidates preferred preview');
    $id=$prepare('prepared')()['operation_id'];
    tick($worker,$db);
    $setTarget('changed.edge.test');tick($worker,$db);
    $row=$ops->detail($id);
    check($row['status']==='needs_attention'&&!$row['job_id']&&$writes()===$before,'edited destination cannot enter delegated task after local preparation');
    $id=$prepare('paused')()['operation_id'];tick($worker,$db,2);
    $op=$ops->detail($id);$child=$op['job_id'];$did=$op['domain_id'];
    $service->action($did,'pause',$actor);
    $due=fn()=>$db->run("UPDATE dns_operations SET run_at=UTC_TIMESTAMP() WHERE id=?",[$id]);
    $due();tick($worker,$db);
    check($ops->detail($id)['status']==='waiting_domain'&&!$ops->detail($id)['attempts'],'paused child remains linked without consuming failures');
    $service->action($did,'resume',$actor);
    $setTarget('newer.edge.test');$due();tick($worker,$db);$due();tick($worker,$db);
    check($job($child)['status']==='needs_attention'&&$ops->detail($id)['status']==='needs_attention'&&$writes()===$before,'resumed child rechecks target revision before any write');
    rejects(fn()=>$ops->retry($id,$actor),409,'retry does not approve an edited target');

    // Exercise atomic retry with an unchanged target and a retryable operator action.
    $id=$prepare('read-failure')()['operation_id'];tick($worker,$db,2);
    $child=$ops->detail($id)['job_id'];
    $fake->failFallbackRead=true;
    tick($worker,$db);
    $fake->failFallbackRead=false;
    $db->run("UPDATE dns_operations SET run_at=UTC_TIMESTAMP() WHERE id=?",[$id]);
    tick($worker,$db);
    $failAudit('dns.retry',fn()=>$expectAbort(fn()=>$ops->retry($id,$actor)));
    check($job($child)['status']==='needs_attention'&&$ops->detail($id)['status']==='needs_attention','parent retry failure does not enqueue a child');
    $ops->retry($id,$actor);
    check($job($child)['status']==='queued'&&$ops->detail($id)['status']==='waiting_domain','parent and child retry commit together');
    $long='src-'.str_repeat('q',32).'.review55.test';
    $db->run("UPDATE dns_operations SET hostname=? WHERE id=?",[$long,$id]);
    $audit=new Audit($db);
    $audit->write('worker','dns.recovery','DNS #'.$id.' '.$long.' recover');
    $hits=$audit->page(['event'=>'dns.recovery','hostname'=>$long],1,5);
    check($hits['total']===1&&!str_contains($hits['items'][0]['message'],$long),'long DNS names remain searchable without unredacting log text');
    check($history===array_slice($db->all('SELECT * FROM audit_logs ORDER BY id'),0,count($history)),'beta.55 validation preserves all prior audit rows');
})();
