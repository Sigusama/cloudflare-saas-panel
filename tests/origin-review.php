<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Core\{AppException,Validator};
use Panel\Services\{OriginReview,JobPolicy,DnsOperations};

// Shared isolated origin fixture. Each case starts with a real interrupted child
// process, before the fake provider has received a PATCH.
$review=new OriginReview($db,$cloud);
$session=[];
$preview=function(int $id,int $jid,string $action='rewrite')use($review,&$session){
    return $review->preview('admin',['domain_id'=>$id,'job_id'=>$jid,'action'=>$action],$session);
};
$confirm=function(array $plan,string $actor='admin')use($review,&$session){
    return $review->confirm($actor,['preview_token'=>$plan['preview_token'],'action'=>$plan['action'],'confirm'=>true],$session);
};
$pendingOrigin=function(string $name)use($start,$interrupt,$due,$db,$worker,$job,$wire,$count,$fake){
    [$id,$hid,$jid,$cid]=$start('decision-'.$name);
    $original=$fake->hostnames[$hid];
    $interrupt($jid,'intent');
    tick($worker,$db);
    foreach([0,1,2] as $n){$due($jid,$n);tick($worker,$db);}
    $p=JobPolicy::describe($job($jid));
    check($job($jid)['status']==='needs_attention'&&$p['origin_readback']['can_review']
        &&$p['failure']['code']==='origin_unconfirmed'&&$wire->patches===0&&$count($jid,'change.origin_recovery')===1,
        'before-send interruption reaches review without writing '.$name);
    return [$id,$hid,$jid,$cid,$original];
};
$attachParent=function($id,$jid)use($db,$zone){
    $name=$db->value('SELECT hostname FROM domains WHERE id=?',[$id]);
    return $db->insert("INSERT INTO dns_operations(zone_ref,record_id,hostname,action,actor,before_json,options_json,status,domain_id,job_id,last_error)
        VALUES(?,'original',?,'preferred','test','[]','{}','needs_attention',?,?,'old error')",[$zone,$name,$id,$jid]);
};
[$id,$hid,$jid,$cid,$original]=$pendingOrigin('rewrite');
$oldAudit=$audit();$sent=$writes();
$plan=$preview($id,$jid);
check($plan['current']['custom_origin_server']===$original['custom_origin_server']
    &&$plan['target']['custom_origin_server']!==$plan['current']['custom_origin_server']
    &&$plan['current']['custom_origin_sni']===''&&$plan['target']['custom_origin_sni']===''&&$writes()===$sent&&$audit()===$oldAudit,
    'preview is read-only and returns both origin and SNI pairs');
rejects(fn()=>$confirm($plan,'other'),409,'origin approval belongs to the administrator');
rejects(fn()=>$confirm($plan),409,'invalid confirmation consumes the preview');
$plan=$preview($id,$jid);
rejects(fn()=>$confirm(array_replace($plan,['action'=>'abandon'])),409,'cannot swap action');
$plan=$preview($id,$jid);$session['origin_review']['expires']=time()-1;
rejects(fn()=>$confirm($plan),409,'expired preview');
foreach(['rewrite','abandon'] as $action){
    foreach(['custom_origin_sni','custom_origin_server','id','updated_at'] as $field){
        $plan=$preview($id,$jid,$action);
        $fake->hostnames[$hid][$field]='changed.example.test';
        rejects(fn()=>$confirm($plan),409,$action.' rejects changed '.$field);
        check($fake->hostnames[$hid][$field]==='changed.example.test'&&$writes()===$sent&&$job($jid)['status']==='needs_attention',
            'external value protected '.$field);
        $fake->hostnames[$hid]=$original;
    }
}
check($count($jid,'change.origin_blocked')===8&&count(array_keys($errEvents($jid),'change.origin_blocked'))===8,
    'blocked confirmations retained in errors only');
$fake->hostnames[$hid]['custom_origin_server']=$plan['target']['custom_origin_server'];
rejects(fn()=>$preview($id,$jid),409,'target already applied only allows normal verification');
rejects(fn()=>$preview($id,$jid,'abandon'),409,'cannot abandon an already applied target');
$fake->hostnames[$hid]=$original;
$plan=$preview($id,$jid);
$service->action($id,'retry','test');
tick($worker,$db);
rejects(fn()=>$confirm($plan),409,'intervening retry invalidates an old decision even within one second');
$plan=$preview($id,$jid);
$confirm($plan);
rejects(fn()=>$confirm($plan),409,'cannot replay a rewrite confirmation');
$public=JobPolicy::present($job($jid));
check($public['progress']['origin_readback']['rewrite_queued']&&!str_contains($public['context_json'],'rewrite')
    &&$public['status']==='queued'&&!$public['last_error']&&$writes()===$sent,'explicit authorization queues without sending');
tick($worker,$db,4);
$p=$progressOf($jid);
check($job($jid)['status']==='completed'&&$wire->patches===1&&$p['confirmed']&&$p['receipt_at']&&$p['recovery_count']===1
    &&!$p['can_review']&&!$p['rewrite_queued']&&$count($jid,'change.origin_reauthorized')===1
    &&$count($jid,'change.origin_intent')===2&&$count($jid,'change.origin_receipt')===1&&$count($jid,'change.origin_confirmed')===1
    &&array_slice($audit(),0,count($oldAudit))===$oldAudit,'approved rewrite sent exactly once, prior recovery and audits preserved');
rejects(fn()=>$preview($id,$jid),409,'completed switch cannot be reopened');

[$id,$hid,$jid,$cid,$original]=$pendingOrigin('abandon');
$parent=$attachParent($id,$jid);
$applied=$service->detail($id)['applied_config'];
$before=$audit();$sent=$writes();$records=$fake->records;
rejects(fn()=>$service->action($id,'cancel','test'),409,'generic cancel cannot bypass origin review');
$plan=$preview($id,$jid,'abandon');$confirm($plan);
rejects(fn()=>$confirm($plan),409,'abandon confirmation is single use');
rejects(fn()=>$service->action($id,'retry','test'),409,'abandoned task cannot resume');
rejects(fn()=>(new DnsOperations($db,$cloud))->retry($parent,'test'),409,'abandoned DNS parent cannot resume');
$d=$service->detail($id);
check($d['status']==='active'&&!$d['last_error']&&!$d['pending_change_id']&&$d['applied_config']===$applied
    &&$d['configuration_changes'][0]['status']==='abandoned'&&!$d['configuration_changes'][0]['last_error']
    &&$job($jid)['status']==='cancelled'&&!$job($jid)['last_error']&&$progressOf($jid)['status']==='abandoned'
    &&$db->value('SELECT status FROM dns_operations WHERE id=?',[$parent])==='cancelled'
    &&$count($jid,'change.origin_abandoned')===1&&$count($jid,'change.origin_receipt')===0
    &&array_slice($audit(),0,count($before))===$before&&$fake->records===$records&&$fake->hostnames[$hid]===$original&&$writes()===$sent,
    'abandon is local, keeps serving configuration and releases task and parent');
$new=$service->configure($id,['source_ip'=>'192.0.2.68'],'test');
tick($worker,$db,4);
check($new['job_id']!==$jid&&$job($new['job_id'])['status']==='completed'&&$wire->patches===1,'same target may be submitted again as a new change');

[$id,$hid,$jid]=$pendingOrigin('drift');
$plan=$preview($id,$jid);$confirm($plan);
$fake->hostnames[$hid]['custom_origin_sni']='external.test';
tick($worker,$db);
check($job($jid)['status']==='needs_attention'&&$wire->patches===0&&!$progressOf($jid)['rewrite_queued']
    &&$fake->hostnames[$hid]['custom_origin_sni']==='external.test'&&!$count($jid,'change.auto_restore'),
    'queued rewrite checks SNI again before writing');
unset($fake->hostnames[$hid]['custom_origin_sni']);
$service->action($id,'retry','test');tick($worker,$db);
check($job($jid)['status']==='needs_attention'&&$wire->patches===0&&$progressOf($jid)['scheduled']===3,
    'ordinary retry cannot spend a previous approval or reset the check budget');
$confirm($preview($id,$jid));
$wire->onOriginGet=function($remoteId)use($fake,$jid,$count){
    if($count($jid,'change.origin_intent')===2){$fake->hostnames[$remoteId]['custom_origin_server']='new.external.test';}
};
tick($worker,$db);$wire->onOriginGet=null;
check($wire->patches===0&&$job($jid)['status']==='needs_attention'&&$fake->hostnames[$hid]['custom_origin_server']==='new.external.test'
    &&!$count($jid,'change.origin_receipt'),'external change during intent commit blocks final PATCH');
$fake->hostnames[$hid]['custom_origin_server']=$plan['target']['custom_origin_server'];
$available=JobPolicy::describe($job($jid))['retry_available_at'];
if($available!==null){sleep(max(0,strtotime($available)-time()));}
$service->action($id,'retry','test');tick($worker,$db,3);
check($job($jid)['status']==='completed'&&$wire->patches===0&&!$count($jid,'change.origin_receipt'),'read-only reconciliation still works');

[$id,$hid,$jid,$cid,$original]=$pendingOrigin('parent');
$parent=$attachParent($id,$jid);
$confirm($preview($id,$jid));
check($db->value('SELECT status FROM dns_operations WHERE id=?',[$parent])==='waiting_domain'
    &&!$db->value('SELECT last_error FROM dns_operations WHERE id=?',[$parent]),'reapproved child reattaches its preferred parent');
// Simulate an approval expiring while the Worker was offline.
$ctx=JobPolicy::context($job($jid));$ctx['origin_readback']['rewrite']['expires']=time()-1;
$db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($ctx),$jid]);
$db->run("UPDATE dns_operations SET run_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 SECOND) WHERE id=?",[$parent]);
tick($worker,$db);
check($job($jid)['status']==='needs_attention'&&!$progressOf($jid)['rewrite_queued']&&$wire->patches===0,
    'expired queued authorization is spent without a PATCH');
$confirm($preview($id,$jid,'abandon'));

[$id,$hid,$jid]=$pendingOrigin('interrupt');
$confirm($preview($id,$jid));
$interrupt($jid,'intent');
tick($worker,$db);
check($progressOf($jid)['recovery_count']===2&&$count($jid,'change.origin_recovery')===2&&$wire->patches===0
    &&$progressOf($jid)['scheduled']===1&&!$progressOf($jid)['rewrite_queued'],'second interrupted intent is not replayed');
foreach([0,1,2] as $n){$due($jid,$n);tick($worker,$db);}
$confirm($preview($id,$jid,'abandon'));
