<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Services\{Audit,JobPolicy,MovedRecovery};

// Exercise the same delegated DNS tasks through both entry points. Only the test
// context clock moves forward. Each tick constructs a fresh Worker.
(function()use($db,$fake,$service,$ops,$start,$tick,$poll,$job,$phase,$events,$logs,$actor,$preview,$confirm,$due,$writes){
    $watch=fn(int $jid)=>JobPolicy::context($job($jid))['moved_watch']??null;
    $wake=function(int $jid,bool $expire=false)use($db,$job,$tick){
        $ctx=JobPolicy::context($job($jid));
        $ctx['moved_watch']['next_at']=time()-1;
        if($expire){$ctx['moved_watch']['expires']=time()-1;}
        $db->run('UPDATE jobs SET context_json=? WHERE id=?',[json_encode($ctx,JSON_THROW_ON_ERROR),$jid]);
        $tick($jid);
    };
    $complete=function($id,$jid,$oid)use($tick,$poll,$job,$ops,$events,$service,$db){
        $tick($jid);$poll($oid);
        $detail=$service->detail($id);$op=$ops->detail($oid);
        check($job($jid)['status']==='completed'&&$op['status']==='completed'&&!$op['last_error']
            &&!$detail['last_error']&&!$detail['moved_recovery']&&!$detail['moved_watch']
            &&$events($jid,'change.completed')===1&&$events($jid,'dns.preferred_completed')===1,
            'original child and DNS parent complete once without stale errors '.$jid);
        $db->run('UPDATE domains SET next_check_at=NULL WHERE id=?',[$id]);
    };
    foreach(['pending','active'] as $status){
        [$id,$jid,$oid,$hid,$rid]=$start('transition-'.$status);
        $history=$logs();$baseline=$fake->records[$rid];$count=$writes();
        $old=$preview($id,$jid);
        $fake->hostnames[$hid]['status']=$status;
        rejects(fn()=>$confirm($old),409,'changed hostname status rejects original approval '.$status);
        rejects(fn()=>$confirm($old),409,'consumed old confirmation cannot be replayed '.$status);
        $detail=$service->detail($id);
        check($detail['hostname_status']===$status&&$detail['ssl_status']==='active'&&$detail['moved_recovery']===null
            &&$job($jid)['status']==='needs_attention'&&$ops->detail($oid)['status']==='needs_attention'
            &&!$events($jid,'saas.recovery_queued')&&$events($jid,'saas.recovery_blocked')===1
            &&$detail['moved_watch']['status']===($status==='pending'?'waiting':'ready'),
            'verified status sync has no authority to execute a stale grant '.$status);
        if($status==='pending'){
            $initial=$watch($jid);$before=$logs();
            $again=$preview($id,$jid);
            check($again['mode']==='wait'&&!isset($again['preview_token'])&&$initial===$watch($jid)&&$logs()===$before,
                'pending preview has no grant and preserves the persisted clock');
            rejects(fn()=>$service->action($id,'retry',$actor),409,'domain retry cannot bypass a pending watch');
            rejects(fn()=>$ops->retry($oid,$actor),409,'DNS retry cannot bypass a pending watch');
            $reads=count($fake->requests);$tick($jid,3);
            check(count($fake->requests)===$reads&&$initial===$watch($jid)&&$before===$logs(),'early rebooted workers do not poll, reset or log');
            $fake->hostnames[$hid]['status']='active';$fake->hostnames[$hid]['ssl']['status']='pending_validation';
            $wake($jid);
            check($watch($jid)['polls']===1&&$watch($jid)['status']==='waiting'
                &&$service->detail($id)['ssl_status']==='pending_validation'&&$events($jid,'saas.status_waiting')===1,
                'hostname alone is insufficient and unchanged watch events are deduplicated');
            $fake->hostnames[$hid]['ssl']['status']='active';$wake($jid);
        }
        $before=$logs();$new=$preview($id,$jid);
        check($watch($jid)['status']==='ready'&&$watch($jid)['polls']===($status==='pending'?2:0)
            &&$events($jid,'saas.continue_ready')===1&&$new['mode']==='continue'
            &&$new['current']===$new['temporary']&&$new['preview_token']!==$old['preview_token']&&$before===$logs(),
            'ready review offers a fresh continuation without switching CNAME '.$status);
        $result=$confirm($new);rejects(fn()=>$confirm($new),409,'continuation grant is single use');
        check($result['job_id']===$jid&&$phase($jid)==='resuming'&&$ops->detail($oid)['status']==='waiting_domain'
            &&!$job($jid)['last_error']&&!$ops->detail($oid)['last_error']&&$events($jid,'saas.recovery_queued')===1,
            'fresh continuation keeps original task and parent '.$status);
        $tick($jid);$tick($jid);
        check($phase($jid)==='stabilizing'&&$writes()===$count&&$events($jid,'saas.recheck_scheduled')===1,
            'continuation checks live provider and waits before success '.$status);
        $due($jid);$tick($jid);
        check($events($jid,'saas.recovered')===1&&$writes()===$count&&$baseline===$fake->records[$rid],
            'status-only continuation never patches DNS or SaaS '.$status);
        $complete($id,$jid,$oid);
        $found=(new Audit($db))->page(['job_id'=>$jid,'domain_id'=>$id,'hostname'=>$old['hostname'],
            'errors_only'=>'1','event'=>'saas.recovery_blocked'],1,1);
        check($history===array_slice($logs(),0,count($history))&&$found['total']===1&&$found['items'][0]['actor']===$actor,
            'old audit bytes and exactly one searchable rejection survive completion '.$status);
    }

    foreach(['domain','dns'] as $path){
        [$id,$jid,$oid,$hid]=$start('follow-'.$path);
        $history=$logs();$fake->hostnames[$hid]['status']='active';
        if($path==='domain'){
            $parent=$db->value('SELECT options_json FROM dns_operations WHERE id=?',[$oid]);
            $options=json_decode($parent,true);$options['manual_retry_at']=time();
            $db->run('UPDATE dns_operations SET options_json=? WHERE id=?',[json_encode($options),$oid]);
            $oldJob=$job($jid);$oldDomain=$service->detail($id);
            rejects(fn()=>$service->action($id,'retry',$actor,$jid,'needs_attention'),429,'parent retry cooldown prevents partial requeue');
            check($oldJob===$job($jid)&&$oldDomain===$service->detail($id)&&$history===$logs(),
                'failed parent follow-up rolls back job, domain, change and audit together');
            $db->run('UPDATE dns_operations SET options_json=? WHERE id=?',[$parent,$oid]);
            $service->action($id,'retry',$actor,$jid,'needs_attention');
        }
        else{$ops->retry($oid,$actor);}
        $op=$ops->detail($oid);$d=$service->detail($id);
        check($op['status']==='waiting_domain'&&$op['job_id']===$jid&&$op['attempts']===0&&$op['last_error']===null
            &&$d['last_error']===null&&$d['configuration_changes'][0]['last_error']===null&&$job($jid)['last_error']===null
            &&$job($jid)['status']==='queued'&&$events($jid,'domain.retry')===1&&$events($jid,'dns.retry')===1,
            'retry atomically resets job, change, domain and matching DNS operation via '.$path);
        rejects(fn()=>$ops->retry($oid,$actor),409,'parent cannot restart an already queued child');
        rejects(fn()=>$service->action($id,'retry',$actor,$jid,'needs_attention'),409,'stale detail retry refused');
        $complete($id,$jid,$oid);
        check(array_slice($logs(),0,count($history))===$history&&$events($jid,'dns.retry')===1,
            'one parent retry audit with original history via '.$path);
    }
    [$id,$jid,$oid,$hid,$rid]=$start('before-parent');
    $db->run("UPDATE dns_operations SET status='waiting_domain',last_error='old' WHERE id=?",[$oid]);
    $fake->hostnames[$hid]['status']='pending';
    $count=$writes();$before=microtime(true);$p=$preview($id,$jid);$poll($oid);
    check($watch($jid)['next_at']>=$before+30&&$ops->detail($oid)['status']==='needs_attention'
        &&$ops->detail($oid)['last_error']===null&&$events($jid,'dns.error')===1,
        'early recheck holds the parent without synthesizing another failure');
    $fake->readFailures["/zones/{$fake->zone}/custom_hostnames/$hid"]=['times'=>1,'status'=>503];
    $fake->hostnames[$hid]['status']='active';$wake($jid);
    check($watch($jid)['status']==='waiting'&&$watch($jid)['polls']===1&&!$events($jid,'saas.continue_ready'),
        'transient read error consumes a bounded check and cannot promote a pending task');
    $wake($jid);$approval=$preview($id,$jid);
    $fake->hostnames[$hid]['ssl']['status']='pending_validation';
    rejects(fn()=>$confirm($approval),409,'certificate downgrade consumes an active continuation grant');
    check($watch($jid)['status']==='waiting'&&$events($jid,'saas.recovery_blocked')===1&&$count===$writes(),
        'certificate downgrade returns to read-only observation');
    $service->action($id,'cancel',$actor);$reads=count($fake->requests);$wake($jid);
    check($job($jid)['status']==='cancelled'&&!$service->detail($id)['moved_watch']&&count($fake->requests)===$reads,
        'cancelled tasks cannot be revived by a due watch');

    foreach(['pending','edited'] as $after){
        [$id,$jid,$oid,$hid,$rid]=$start('after-approval-'.$after);
        $count=$writes();$fake->records[$rid]['modified_on']='2026-01-01T00:00:01Z';
        $confirm($preview($id,$jid));
        if($after==='pending'){$fake->hostnames[$hid]['status']='pending';}
        else{$fake->records[$rid]['modified_on']='2026-01-01T00:00:02Z';}
        $tick($jid);$poll($oid);
        $d=$service->detail($id);
        check($d['status']==='active'&&$job($jid)['status']==='needs_attention'&&$ops->detail($oid)['status']==='needs_attention'
            &&!$phase($jid)&&!$events($jid,'change.auto_restore')&&$count===$writes()
            &&($after==='pending'?($watch($jid)['status']==='waiting'&&$d['hostname_status']==='pending'&&!$d['last_error']):
                $events($jid,'saas.recovery_blocked')===1),'worker rechecks status and DNS revision after approval '.$after);
        if($after==='pending'){$service->action($id,'cancel',$actor);}
    }

    foreach(['timeout','expired','external','again','direct']as $path){
        [$id,$jid,$oid,$hid,$rid]=$start('watch-'.$path);
        $count=$writes();$fake->hostnames[$hid]['status']='pending_validation';
        $p=$preview($id,$jid);
        check($p['mode']==='wait'&&!isset($p['preview_token'])&&$watch($jid)['status']==='waiting','fresh pending review starts observation '.$path);
        if($path==='timeout'){
            for($i=0;$i<8;$i++){$wake($jid);}
            $reads=count($fake->requests);$tick($jid,2);
            check($watch($jid)['status']==='timeout'&&$watch($jid)['polls']===8&&$events($jid,'saas.recheck_error')===1
                &&count($fake->requests)===$reads,'eight unsuccessful polls stop once, no endless automatic checks');
        }elseif($path==='expired'){
            $reads=count($fake->requests);$wake($jid,true);
            check($watch($jid)['status']==='timeout'&&count($fake->requests)===$reads,'expired persisted clock stops without network');
        }elseif($path==='external'){
            $fake->hostnames[$hid]['status']='active';$fake->records[$rid]['ttl']=3600;
            $wake($jid);$tick($jid);
            check($watch($jid)['status']==='blocked'&&$events($jid,'saas.recovery_blocked')===1
                &&!$events($jid,'saas.recovered')&&$fake->records[$rid]['ttl']===3600,'external DNS change stops automatic continuation');
        }elseif($path==='again'){
            $fake->hostnames[$hid]['status']='moved';$wake($jid);$tick($jid);
            check(!$watch($jid)&&$events($jid,'saas.moved')===2&&$preview($id,$jid)['mode']==='recover','moved again requires positive reapproval');
        }else{
            $fake->hostnames[$hid]['status']='active';$wake($jid);
            $service->action($id,'retry',$actor);$fake->records[$rid]['comment']='external edit';
            $tick($jid);$poll($oid);
            check($job($jid)['status']==='needs_attention'&&$ops->detail($oid)['status']==='needs_attention'
                &&!$events($jid,'change.auto_restore')&&$events($jid,'saas.recovery_blocked')===1,'ordinary retry also checks ready snapshot before resuming');
            rejects(fn()=>$service->action($id,'retry',$actor),409,'blocked continuation cannot be bypassed by retry');
            check($watch($jid)['status']==='blocked','blocked readback remains visible in details');
        }
        check($count===$writes(),'read-only pending watch '.$path);
    }
})();
