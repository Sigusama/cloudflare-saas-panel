<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Core\{Config,Database};
use Panel\Jobs\Worker;
use Panel\Services\{BulkRecords,DnsOperations,JobPolicy,ObservedDns,ZoneDns};

(function()use($db,$cloud,$service,$configs,&$clients,$fakeDiagnostics){
    $db->run("UPDATE jobs SET status='cancelled' WHERE status IN ('queued','waiting')");
    $db->run("UPDATE dns_operations SET status='failed' WHERE status IN ('queued','waiting','waiting_domain')");
    $db->run('UPDATE domains SET next_check_at=NULL');
    $actor='user:1';
    $fake=new FakeCloudflare('z56','switch56.test');
    $fake->fallbackOrigin=['origin'=>'origin.switch56.test','status'=>'active'];
    $fake->ready=true;
    $acct=$configs->save('accounts',['name'=>'revision56','token'=>str_repeat('v',40)],$actor);
    $clients[$acct]=$fake;
    $configs->sync($acct);
    $zone=(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$acct]);
    $profile=$configs->save('profiles',['name'=>'profile56','account_id'=>$acct,'zone_id'=>$fake->zone,
        'cname_target'=>'saas.switch56.test','fallback_origin'=>'origin.switch56.test'],$actor);
    $a='a.edge56.test';$b='b.edge56.test';
    $entry=$configs->save('entries',['name'=>'target56','kind'=>'cname','targets'=>[$a]],$actor);
    $versions=fn($id)=>array_map('intval',array_values($db->one('SELECT target_version,routing_version,activation_version FROM entries WHERE id=?',[$id])));
    $edit=fn($input)=>$configs->update('entries',$entry,$input,$actor);
    $roundTrip=function()use($edit,$a,$b){$edit(['targets'=>[$b]]);$edit(['targets'=>[$a]]);};
    $toggle=function()use($edit){$edit(['active'=>false]);$edit(['active'=>true]);};
    $audit=fn()=>$db->all('SELECT * FROM audit_logs ORDER BY id');
    $initial=$audit();
    $edit(['name'=>'renamed','targets'=>['A.EDGE56.TEST.',$a]]);
    check($versions($entry)===[2,1,1],'renaming or saving the same normalized target expires only old deletion consent');
    $toggle();
    check($versions($entry)===[4,1,3],'two activation changes leave the routing approval intact');
    $edit(['targets'=>[$b],'active'=>false]);
    $edit(['targets'=>[$a],'active'=>true]);
    check($versions($entry)===[6,3,5],'edits that also toggle activation advance both revisions');
    $pool=$configs->save('entries',['name'=>'pool56','kind'=>'ip','targets'=>['8.8.8.8','9.9.9.9'],'zone_ref'=>$zone,'record_name'=>'pool'],$actor);
    $configs->update('entries',$pool,['record_name'=>'pool-new'],$actor);
    $configs->update('entries',$pool,['targets'=>['8.8.8.8','1.1.1.1']],$actor);
    $configs->update('entries',$pool,['kind'=>'cname','targets'=>[$b]],$actor);
    check($versions($pool)===[4,4,1],'alias, IP set and type changes are routing edits');
    rejects(fn()=>$configs->update('entries',$pool,['targets'=>['pool-new.switch56.test']],$actor),422,'invalid alias edit rejected');
    check($versions($pool)===[4,4,1],'failed edits cannot consume a revision');

    $ops=new DnsOperations($db,$cloud);
    $bulk=new BulkRecords($db,$cloud);
    $worker=new Worker($db,$cloud,$fakeDiagnostics);
    $run=fn($input)=>$bulk->execute($zone,$input,$actor)['items'][0];
    $preview=function($name)use($fake,$db,$zone,$profile,$entry,$run){
        $record=['id'=>$name,'name'=>$name.'.switch56.test','type'=>'A','content'=>'9.9.9.10','ttl'=>120,'proxied'=>false,'comment'=>'source'];
        $fake->records[$name]=$record;
        (new ZoneDns($db))->store($zone,array_values($fake->records));
        $input=['action'=>'set_mode','dns_mode'=>'preferred','entry_id'=>$entry,'profile_id'=>$profile,
            'records'=>[['id'=>'cf:'.$name,'expected_fingerprint'=>ObservedDns::fingerprint([$record])]]];
        $item=$run($input);
        check($item['status']==='ready'&&isset($item['expected_rrset']),"preferred preview for $name");
        return fn()=>$run(['preview'=>false,'records'=>[$item]]+$input);
    };
    $job=fn($id)=>$db->one('SELECT * FROM jobs WHERE id=?',[$id]);
    $errors=fn($id)=>(int)$db->value("SELECT COUNT(*) FROM audit_logs WHERE event='job.error' AND job_id=?",[$id]);
    $due=fn($id)=>$db->run('UPDATE dns_operations SET run_at=UTC_TIMESTAMP() WHERE id=?',[$id]);
    $writes=fn()=>count(array_filter($fake->requests,fn($r)=>$r['method']!=='GET'));
    $old=$preview('before-confirm');
    $roundTrip();
    check(($old()['error']['code']??'')==='version_conflict'&&!$writes(),'A to B to A invalidates a raw preview');
    $parent=$preview('before-child')()['operation_id'];
    tick($worker,$db);$roundTrip();tick($worker,$db);
    $op=$ops->detail($parent);
    check($op['status']==='needs_attention'&&!$op['job_id']&&!$writes(),'A to B to A after preparation blocks child creation');
    rejects(fn()=>$ops->retry($parent,$actor),409,'retry before delegation cannot silently renew consent');

    $parent=$preview('after-child')()['operation_id'];
    tick($worker,$db,2);
    $op=$ops->detail($parent);$child=$op['job_id'];$did=(int)$op['domain_id'];
    $approval=JobPolicy::context($job($child))['entry_version'];
    check($approval===$versions($entry)[1]&&$job($child)['stage']==='change_precheck','delegated child stores the approved routing revision');
    $history=$audit();$calls=count($fake->requests);
    $roundTrip();
    $worker=new Worker(new Database(Config::read()['db']),$cloud,$fakeDiagnostics);
    $worker->once();
    $failed=$job($child);
    check($failed['status']==='needs_attention'&&JobPolicy::context($failed)['last_failure']['code']==='version_conflict'
        &&$approval+2===$versions($entry)[1]&&count($fake->requests)===$calls,'restarted worker rejects restored target before any provider access');
    $due($parent);$worker->once();
    $stopped=$audit();
    for($i=0;$i<3;$i++){$worker->once();}
    check($ops->detail($parent)['status']==='needs_attention'&&$errors($child)===1&&$stopped===$audit()&&!$writes()
        &&$history===array_slice($stopped,0,count($history)),'idle polls keep both failed tasks and the original audit rows unchanged');
    rejects(fn()=>$service->action($did,'retry',$actor),409,'manual child retry cannot renew an expired target');
    rejects(fn()=>$ops->retry($parent,$actor),409,'manual parent retry cannot renew an expired target');
    $managed=['action'=>'set_mode','dns_mode'=>'preferred','entry_id'=>$entry,'records'=>[['id'=>$did,'expected_version'=>1]]];
    $confirm=fn($item)=>$run(['preview'=>false,'records'=>[$item]]+$managed);
    $item=$run($managed);
    check($item['status']==='ready'&&$audit()===$stopped&&$job($child)['status']==='needs_attention','a fresh managed preview leaves the failed job untouched');
    $roundTrip();
    check(($confirm($item)['error']['code']??'')==='version_conflict'&&$job($child)['status']==='needs_attention','stale reconfirmation cannot supersede prior history');
    $fresh=$confirm($run($managed));
    check($fresh['status']==='queued'&&$job($child)['status']==='cancelled'&&$errors($child)===1
        &&JobPolicy::context($job($fresh['job_id']))['entry_version']===$versions($entry)[1],'fresh confirmation replaces only the untouched job and keeps its error');
    tick($worker,$db,8);
    check($job($fresh['job_id'])['status']==='completed'&&$service->detail($did)['dns_mode']==='preferred','newly approved target can complete normally');

    $parent=$preview('toggle-only')()['operation_id'];
    $toggle();tick($worker,$db);$toggle();tick($worker,$db);
    $op=$ops->detail($parent);$id=$op['job_id'];$did=(int)$op['domain_id'];
    $approved=JobPolicy::context($job($id))['entry_version'];
    $edit(['active'=>false]);$due($parent);$worker->once();
    check($job($id)['status']==='paused'&&$ops->detail($parent)['status']==='waiting_domain'&&!$errors($id),'disabled child stays paused without consuming retries');
    $edit(['active'=>true]);$service->action($did,'resume',$actor);
    tick($worker,$db,8);$due($parent);$worker->once();
    check($approved===$versions($entry)[1]&&$job($id)['status']==='completed'&&$ops->detail($parent)['status']==='completed'
        &&!$errors($id),'toggle alone before and after delegation permits completion with the original approval');

    $parent=$preview('while-paused')()['operation_id'];tick($worker,$db,2);
    $op=$ops->detail($parent);$id=$op['job_id'];$did=(int)$op['domain_id'];
    $edit(['active'=>false]);$roundTrip();$edit(['active'=>true]);
    $service->action($did,'resume',$actor);
    $before=$writes();$worker->once();$due($parent);$worker->once();
    check($job($id)['status']==='needs_attention'&&$errors($id)===1&&$before===$writes(),'editing a paused target twice cannot be hidden by reactivation');

    $parent=$preview('after-precheck')()['operation_id'];tick($worker,$db,3);
    $op=$ops->detail($parent);$id=$op['job_id'];$did=(int)$op['domain_id'];
    check($job($id)['stage']==='change_provision','control passed initial preflight');
    $before=$writes();$roundTrip();$worker->once();
    check($before===$writes()&&JobPolicy::context($job($id))['last_failure']['code']==='version_conflict','target version checked again before provisioning');
    check($job($id)['stage']==='change_restore','existing writes schedule restoration rather than provisioning');
    tick($worker,$db);
    check($job($id)['status']==='completed','restoration of existing side effects remains available');
    rejects(fn()=>$service->action($did,'retry',$actor),409,'retry after restoration cannot capture a new revision silently');
    $due($parent);$worker->once();

    $parent=$preview('legacy')()['operation_id'];tick($worker,$db,2);
    $id=$ops->detail($parent)['job_id'];
    $context=JobPolicy::context($job($id));unset($context['entry_version']);
    $db->run('UPDATE jobs SET context_json=? WHERE id=?',[json_encode($context,JSON_THROW_ON_ERROR),$id]);
    $before=$writes();$worker->once();
    check($job($id)['status']==='needs_attention'&&JobPolicy::context($job($id))['last_failure']['code']==='version_conflict'
        &&$before===$writes(),'legacy child missing approval cannot infer it from identical contents');
    // Finish the parent's delayed poll here. Otherwise its legitimate error
    // can arrive during another suite's idle-worker audit comparison.
    $due($parent);$worker->once();
    check($ops->detail($parent)['status']==='needs_attention'&&$errors($id)===1
        &&(int)$db->value("SELECT COUNT(*) FROM audit_logs WHERE event='dns.error' AND job_id=?",[$id])===1
        &&$before===$writes(),'legacy parent records the same refusal once before the next scenario');
    check($initial===array_slice($audit(),0,count($initial)),'all historical audit entries survive routing and activation changes');
})();
