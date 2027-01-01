<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Jobs\Worker;
use Panel\Services\{BulkRecords,DnsOperations,JobPolicy,MovedRecovery,ObservedDns,ZoneDns};

(function()use($db,$cloud,$service,$configs,&$clients,$fakeDiagnostics){
    $db->run('UPDATE domains SET next_check_at=NULL');
    $fake=new FakeCloudflare('z59','move59.test');
    $fake->fallbackOrigin=['origin'=>'origin.move59.test','status'=>'active'];
    $fake->ready=true;
    $standard='saas.move59.test';$target='edge59.example.net';
    $fake->records['standard']=['id'=>'standard','name'=>$standard,'type'=>'CNAME','content'=>'origin.move59.test','ttl'=>1,'proxied'=>true];
    $actor='user:1';$acct=$configs->save('accounts',['name'=>'moved59','token'=>str_repeat('m',40)],$actor);
    $clients[$acct]=$fake;$configs->sync($acct);
    $zone=(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$acct]);
    $profile=$configs->save('profiles',['name'=>'move59','account_id'=>$acct,'zone_id'=>$fake->zone,
        'cname_target'=>$standard,'fallback_origin'=>'origin.move59.test'],$actor);
    $entry=$configs->save('entries',['name'=>'entry59','kind'=>'cname','targets'=>[$target]],$actor);
    $bulk=new BulkRecords($db,$cloud);$ops=new DnsOperations($db,$cloud);
    $recovery=new MovedRecovery($db,$cloud);
    $session=[];
    $preview=function($id,$jid)use($recovery,$actor,&$session){
        return $recovery->preview($actor,['domain_id'=>$id,'job_id'=>$jid],$session);
    };
    $confirm=function($preview,$who='user:1')use($recovery,&$session){
        return $recovery->confirm($who,['confirm'=>true,'preview_token'=>$preview['preview_token']],$session);
    };
    $job=fn($jid)=>$db->one('SELECT * FROM jobs WHERE id=?',[$jid]);
    $phase=fn($jid)=>JobPolicy::context($job($jid))['moved_recovery']['phase']??null;
    $tick=function($jid,$n=1)use($db,$cloud,$fakeDiagnostics){
        // Reconstruct the worker for every step. Keep the DNS parent separate until the child settles.
        for($i=0;$i<$n;$i++){
            $db->run("UPDATE dns_operations SET run_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 60 SECOND) WHERE job_id=?",[$jid]);
            $db->run('UPDATE jobs SET run_at=UTC_TIMESTAMP() WHERE id=?',[$jid]);
            (new Worker($db,$cloud,$fakeDiagnostics))->once();
        }
    };
    $poll=function($oid)use($db,$ops){$db->run('UPDATE dns_operations SET run_at=UTC_TIMESTAMP() WHERE id=?',[$oid]);$ops->once();};
    $writes=fn()=>count(array_filter($fake->requests,fn($r)=>$r['method']!=='GET'));
    $logs=fn()=>$db->all('SELECT * FROM audit_logs ORDER BY id');
    $events=fn($jid,$event)=>(int)$db->value('SELECT COUNT(*) FROM audit_logs WHERE job_id=? AND event=?',[$jid,$event]);
    $start=function($label)use($fake,$db,$zone,$profile,$entry,$bulk,$actor,$ops,$tick,$job,$poll,$writes,$events,$target){
        $fake->preserveHostStatus=false;
        $host=$label.'.move59.test';
        $r=['name'=>$host,'type'=>'A','content'=>'192.0.2.59','id'=>$label,'ttl'=>120,'proxied'=>false,'comment'=>'baseline'];
        $fake->records[$label]=$r;
        (new ZoneDns($db))->store($zone,array_values($fake->records));
        $input=['action'=>'set_mode','dns_mode'=>'preferred','profile_id'=>$profile,'entry_id'=>$entry,
            'records'=>[['id'=>'cf:'.$label,'expected_fingerprint'=>ObservedDns::fingerprint([$r])]]];
        $plan=$bulk->execute($zone,$input,$actor);
        $result=$bulk->execute($zone,['preview'=>false,'records'=>$plan['items']]+$input,$actor);
        $oid=$result['items'][0]['operation_id'];
        $poll($oid);$poll($oid);
        $op=$ops->detail($oid);$id=(int)$op['domain_id'];$jid=(int)$op['job_id'];
        $tick($jid,5);
        $hid=$db->value('SELECT cf_hostname_id FROM domains WHERE id=?',[$id]);
        $route=array_values(array_filter($fake->records,fn($row)=>$row['name']===$host))[0];
        $rid=$route['id'];
        check($job($jid)['stage']==='change_diagnose'&&$route['content']===$target&&$hid,"$label switched to preferred");
        $fake->preserveHostStatus=true;
        $fake->hostnames[$hid]['status']='moved';
        $fake->hostnames[$hid]['ssl']['status']='active';
        $count=$writes();$tick($jid);$poll($oid);
        check($job($jid)['status']==='needs_attention'&&$job($jid)['stage']==='change_diagnose'
            &&$ops->detail($oid)['status']==='needs_attention'&&$writes()===$count&&$events($jid,'saas.moved')===1
            &&!$events($jid,'change.auto_restore'),"$label moved with active SSL stops without rollback");
        return [$id,$jid,$oid,$hid,$rid];
    };

    [$id,$jid,$oid,$hid,$rid]=$start('recover');
    $original=$fake->records[$rid];$prior=$logs();$count=$writes();
    $p=$preview($id,$jid);
    check($p['temporary']===$standard&&$p['current']===$target&&$p['job_id']===$jid,'explicit preview names the temporary and final targets');
    rejects(fn()=>$confirm($p,'user:2'),409,'cross-actor moved confirmation refused');
    $p=$preview($id,$jid);$session['moved_preview']['expires']=time()-1;
    rejects(fn()=>$confirm($p),409,'expired moved preview refused');
    $p=$preview($id,$jid);$fake->records[$rid]['ttl']=3600;
    rejects(fn()=>$confirm($p),409,'TTL change after preview protected');
    $fake->records[$rid]=$original;
    rejects(fn()=>$confirm($p),409,'failed preview cannot be replayed');
    $p=$preview($id,$jid);$fake->hostnames[$hid]['custom_origin_sni']='elsewhere.example';
    rejects(fn()=>$confirm($p),409,'external SNI edit protected');unset($fake->hostnames[$hid]['custom_origin_sni']);
    $p=$preview($id,$jid);$fake->listOverride=['result'=>[array_replace($fake->hostnames[$hid],['id'=>'replacement'])]];
    rejects(fn()=>$confirm($p),409,'same name new SaaS identity refused');$fake->listOverride=null;
    $fake->records['duplicate']=$original;$fake->records['duplicate']['id']='other';
    rejects(fn()=>$preview($id,$jid),409,'additional record refused');unset($fake->records['duplicate']);
    $db->run('UPDATE domains SET hostname_created=0 WHERE id=?',[$id]);
    rejects(fn()=>$preview($id,$jid),409,'no auth for reused hostname');$db->run('UPDATE domains SET hostname_created=1 WHERE id=?',[$id]);
    $db->run('UPDATE domains SET adopted=1 WHERE id=?',[$id]);
    rejects(fn()=>$preview($id,$jid),409,'external adoption remains read-only even with inconsistent ownership flags');
    $db->run('UPDATE domains SET adopted=0 WHERE id=?',[$id]);
    $p=$preview($id,$jid);$fake->records['standard']['ttl']=120;
    rejects(fn()=>$confirm($p),409,'standard target snapshot is bound to preview');
    $fake->records['standard']['ttl']=1;
    $sourceId=array_values(array_filter($fake->records,fn($r)=>$r['name']===$fake->hostnames[$hid]['custom_origin_server']))[0]['id'];
    $prev=$fake->records[$sourceId];$fake->records[$sourceId]['ttl']=360;
    rejects(fn()=>$preview($id,$jid),409,'managed source receipt must match all DNS fields');
    $fake->records[$sourceId]=$prev;
    $oldOrigin=$fake->hostnames[$hid]['custom_origin_server'];$fake->hostnames[$hid]['custom_origin_server']='external.example';
    rejects(fn()=>$preview($id,$jid),409,'changed cloud origin never patched');
    $fake->hostnames[$hid]['custom_origin_server']=$oldOrigin;
    check($count===$writes()&&$prior===$logs(),'rejected reviews cannot mutate resources or history');
    $p=$preview($id,$jid);$confirm($p);
    rejects(fn()=>$confirm($p),409,'confirmation is single-use');
    check($writes()===$count&&$phase($jid)==='approved'&&$ops->detail($oid)['status']==='waiting_domain','confirmation queues same job and DNS parent without an inline write');
    $fake->loseDnsPatchResponse=true;$tick($jid);
    check($phase($jid)==='switching'&&$fake->records[$rid]['content']===$standard,'lost temporary route acknowledgement recorded');
    $tick($jid);
    check($phase($jid)==='refresh'&&$writes()===$count+1,'readback after restart does not repeat route write');
    rejects(fn()=>$service->action($id,'cancel',$actor),409,'cannot silently abandon a temporary route');
    $fake->losePatchResponse=true;$tick($jid);
    check($phase($jid)==='verify'&&$events($jid,'saas.recheck_error')===1,'ambiguous PATCH is read back, never replayed');
    $fake->hostnames[$hid]['status']='pending';$tick($jid,2);
    check($writes()===$count+2&&$events($jid,'saas.recheck_requested')===1,'bounded read-only wait through worker restarts');
    $fake->hostnames[$hid]['status']='active';$fake->loseDnsPatchResponse=true;$tick($jid);
    check($phase($jid)==='returning'&&$fake->records[$rid]===$original,'return lost response preserves ID, target, TTL and comment');
    $tick($jid);$tick($jid);$poll($oid);
    check($job($jid)['status']==='completed'&&$ops->detail($oid)['status']==='completed'&&$events($jid,'saas.recovered')===1
        &&$events($jid,'change.completed')===1&&$writes()===$count+3&&$prior===array_slice($logs(),0,count($prior)),'recovery resumes original job once and retains raw history');
    $db->run("UPDATE domains SET next_check_at=UTC_TIMESTAMP() WHERE id=?",[$id]);
    $fake->hostnames[$hid]['status']='moved';$count=$writes();
    (new Worker($db,$cloud,$fakeDiagnostics))->once();
    $renew=$service->detail($id)['jobs'][0];
    check($renew['kind']==='renew'&&$renew['status']==='needs_attention'&&$count===$writes(),'scheduled check detects moved without mutation');
    $p=$preview($id,(int)$renew['id']);$confirm($p);
    $tick((int)$renew['id'],2);
    $tick((int)$renew['id'],10);
    check($job($renew['id'])['status']==='needs_attention'&&$events($renew['id'],'saas.recovery_timeout')===1
        &&$fake->records[$rid]===$original&&$writes()===$count+3,'eight polling attempts end with original CNAME and no repeated validation');
    $db->run('UPDATE domains SET next_check_at=NULL');
    [$id,$jid,$oid,$hid,$rid]=$start('before-write');
    $confirm($preview($id,$jid));$count=$writes();$fake->records[$rid]['comment']='user edit';
    $tick($jid);$poll($oid);
    check($count===$writes()&&$fake->records[$rid]['comment']==='user edit'&&$job($jid)['status']==='needs_attention'
        &&!$events($jid,'change.auto_restore'),'edit after confirmation blocks worker and automatic rollback');
    [$id,$jid,$oid,$hid,$rid]=$start('replaced');
    $confirm($preview($id,$jid));$tick($jid,2);$count=$writes();
    $replacement=array_replace($fake->records[$rid],['id'=>'external-copy']);
    unset($fake->records[$rid]);$fake->records['external-copy']=$replacement;
    $fake->hostnames[$hid]['status']='active';$tick($jid);$poll($oid);
    check($count===$writes()&&$fake->records['external-copy']===$replacement&&$job($jid)['status']==='needs_attention'
        &&!$events($jid,'change.auto_restore'),'replacement with copied ownership marker never overwritten on return');
    $service->action($id,'cancel',$actor);
    check($phase($jid)===null&&$count===$writes()&&$events($jid,'saas.recovery_abandoned')===1,'operator can close an unresolved conflict without writing DNS');
    [$id,$jid,$oid,$hid,$rid]=$start('gone');
    $confirm($preview($id,$jid));$tick($jid);$count=$writes();
    unset($fake->records[$rid]);$tick($jid);$poll($oid);
    check(!isset($fake->records[$rid])&&$writes()===$count&&$job($jid)['status']==='needs_attention','deleted temporary CNAME is never recreated');
    [$id,$jid,$oid,$hid,$rid]=$start('changed-origin');
    $confirm($preview($id,$jid));$tick($jid);$count=$writes();
    $fake->hostnames[$hid]['custom_origin_server']='elsewhere.example';
    $tick($jid);$poll($oid);
    check($writes()===$count&&$job($jid)['status']==='needs_attention'&&!$events($jid,'saas.recheck_requested'),'origin edited during temporary route blocks PATCH and rollback');
    [$id,$jid,$oid,$hid,$rid]=$start('external-edit');
    $confirm($preview($id,$jid));$tick($jid,2);$count=$writes();
    $fake->records[$rid]['content']='external.example';$fake->hostnames[$hid]['status']='active';
    $tick($jid);$poll($oid);
    check($writes()===$count&&$fake->records[$rid]['content']==='external.example'&&$job($jid)['status']==='needs_attention','do not overwrite an external target on the original ID');
    [$id,$jid,$oid,$hid,$rid]=$start('changed-back');
    $p=$preview($id,$jid);$count=$writes();
    $configs->update('entries',$entry,['targets'=>['changed.example.net']],$actor);
    $configs->update('entries',$entry,['targets'=>[$target]],$actor);
    rejects(fn()=>$confirm($p),409,'entry edited away and back requires fresh approval');
    check($count===$writes()&&!$events($jid,'saas.recovery_queued'),'old entry revision cannot enqueue moved recovery');

    $fallback=(int)$db->value("SELECT id FROM origins WHERE profile_id=? AND mode='fallback'",[$profile]);
    $input=['profile_id'=>$profile,'dns_account_id'=>$acct,'entry_id'=>$entry,'origin_id'=>$fallback,'dns_mode'=>'preferred'];
    $external='existing59.move59.test';
    $fake->hostnames['external59']=['hostname'=>$external,'id'=>'external59','status'=>'moved','ssl'=>['status'=>'active']];
    $created=$service->create($input+['hostnames'=>[$external]],$actor)['items'][0];
    $jid=$created['job_id'];$count=$writes();$tick($jid,2);
    $detail=$service->detail($created['domain_id']);
    check($count===$writes()&&$detail['hostname_status']==='moved'&&!$detail['cf_hostname_id']&&!$detail['hostname_created']
        &&$job($jid)['status']==='needs_attention'&&$events($jid,'saas.moved')===1,'first onboarding refuses moved external host before binding or DNS writes');
    $fake->preserveHostStatus=false;
    $created=$service->create($input+['hostnames'=>['new59.move59.test']],$actor)['items'][0];
    $jid=$created['job_id'];$id=$created['domain_id'];$tick($jid,2);
    $hid=$service->detail($id)['cf_hostname_id'];$fake->preserveHostStatus=true;
    $fake->hostnames[$hid]['status']='moved';$fake->hostnames[$hid]['ssl']['status']='active';
    $count=$writes();$tick($jid);
    check($job($jid)['stage']==='waiting'&&$job($jid)['status']==='needs_attention'&&$writes()===$count,'onboarding stops at moved before TXT');
    $p=$preview($id,$jid);
    check($p['current']===$standard&&$p['temporary']===$standard,'already on standard CNAME needs no DNS change');
    $confirm($p);$tick($jid,2);
    $fake->hostnames[$hid]['status']='active';$tick($jid,2);
    check($writes()===$count+1&&$events($jid,'saas.recovered')===1,'standard routing recovery uses one hostname PATCH only');
    $tick($jid,4);
    check($job($jid)['status']==='completed'&&$service->detail($id)['hostname_status']==='active','same onboarding job proceeds through validation and checks');
    $db->run('UPDATE domains SET next_check_at=NULL');
})();
