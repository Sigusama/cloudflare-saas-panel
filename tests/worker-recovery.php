<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Core\Database;
use Panel\Services\{Audit,Cloud};
use Panel\Jobs\Worker;

// Uses the isolated lock-target zone from dns-timeout.php. Only the child
// owns the simulated remote DELETE; mirror its effect in the parent's fake.
(function()use($db,$cfg,$seed,$cf,$cache,$ops,$zone,$alias,$factory,$crypto,$record,$events,$deleteCount,$worker,$busy,$conn){
    $history=$db->all('SELECT * FROM audit_logs ORDER BY id');
    $audit=new Audit($db);
    $restart=static function()use($cfg,$crypto,$factory){
        $conn=new Database($cfg);
        return new Worker($conn,new Cloud($conn,$crypto,$factory));
    };
    foreach(['stop-delete','stop-twice','stop-manual'] as $key){
        [$entry,$id,$name]=$seed($key,true);
        $reads=fn()=>$audit->page(['hostname'=>$name,'errors_only'=>'1','event'=>'dns.recovery'],1,10);
        $initial=$ops->detail($id);
        $errors=$events('dns.error');$done=$events('dns.completed');$calls=$deleteCount();
        $recoveries=$events('dns.recovery');
        check($initial['progress']['recovery_count']===0&&$initial['progress']['last_recovery_at']===null
            &&$initial['progress']['last_recovery_reason']===null,'no invented recovery on a new task');
        $stop=holdDnsTestLock($db,'interrupt-delete',$id);
        try{
            unset($cf->records[$key]);
            check(!$worker->once()&&$cache->paused($zone)&&$cache->paused($alias)&&!$reads()['total'],
                'a competing Worker cannot take over a live delete');
        }finally{$stop();}
        check($ops->detail($id)['status']==='queued'&&$events('dns.completed')===$done&&$events('dns.error')===$errors,
            'terminating the Worker after DELETE leaves the durable intent without a false result');
        $cf->records['rebuilt']=$record('rebuilt',$name);
        $twice=$key==='stop-twice';
        $manual=$key==='stop-manual';
        if($key==='stop-delete'){
            $before=count($cf->requests);
            $release=holdDnsTestLock($conn,'delete',$id);
            try{$busy(fn()=>$worker->once());}finally{$release();}
            check($events('dns.recovery')===$recoveries&&$ops->detail($id)['progress']['recovery_count']===0
                &&$cache->paused($zone)&&count($cf->requests)===$before,
                'a failed takeover commit leaves no partial audit, counter change or cloud request');
        }
        if($manual){
            $cf->readFailures['/zones/'.$cf->zone.'/dns_records/'.$key]=['status'=>403,'times'=>1];
            $restart()->once();
            $pending=$ops->detail($id);
            check($pending['status']==='needs_attention'&&$pending['progress']['recovery_count']===1,
                'a read permission failure retains the recorded takeover');
            $ops->retry($id,'user:1');
            $manualProgress=$ops->detail($id)['progress'];
            check($manualProgress['failure_count']===0&&$manualProgress['recovery_count']===1
                &&$manualProgress['last_recovery_at']===$pending['progress']['last_recovery_at'],
                'manual retry resets failures only and keeps the recovery timestamp');
        }
        if($twice){
            $stop=holdDnsTestLock($db,'interrupt-check',$id);
            try{
                check($reads()['total']===1&&$ops->detail($id)['progress']['recovery_count']===1&&!$worker->once(),
                    'the first recovery audit and count commit together before readback');
            }finally{$stop();}
            $cf->readFailures['/zones/'.$cf->zone.'/dns_records/'.$key]=['status'=>503,'times'=>1];
            $restart()->once();
            $waiting=$ops->detail($id);
            check($waiting['status']==='waiting'&&$waiting['progress']['recovery_count']===2
                &&$waiting['progress']['failure_count']===1&&$waiting['progress']['retry_count']===0,
                'a second interrupted readback and a handled failure have independent counts');
            $db->run("UPDATE dns_operations SET run_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY) WHERE id=?",[$id]);
            $restart()->once();
            check($reads()['total']===2,'early polls never add a recovery');
            $db->run("UPDATE dns_operations SET run_at=UTC_TIMESTAMP() WHERE id=?",[$id]);
        }
        check($restart()->once(),'a fresh Worker picks up the interrupted operation');
        $final=$ops->detail($id);$p=$final['progress'];$count=$twice?2:1;
        $restart()->once();$worker->once();
        $page=$reads();
        check($final['status']==='completed'&&$final['last_error']===null&&$final['before']===$initial['before']
            &&$p['failure_count']===(int)$twice&&$p['retry_count']===(int)$twice&&$p['recovery_count']===$count
            &&$p['last_recovery_reason']===($twice?'readback_unfinished':'delete_unconfirmed')
            &&gmdate('Y-m-d\TH:i:s\Z',strtotime($p['last_recovery_at']))===$p['last_recovery_at'],
            'completed deletion keeps its original snapshot, UTC takeover time, reason and independent counters');
        check($page['total']===$count&&$events('dns.recovery')===$recoveries+$count
            &&str_contains($page['items'][0]['message'],'DNS #'.$id.' '.$name)
            &&str_contains($page['items'][0]['message'],$p['last_recovery_at'])
            &&$events('dns.error')===$errors+(int)($twice||$manual)&&$events('dns.completed')===$done+1,
            'each interruption is searchable exactly once, without duplicate errors or completion');
        check($deleteCount()===$calls&&isset($cf->records['rebuilt'])&&$db->value('SELECT active FROM entries WHERE id=?',[$entry])
            &&!empty($final['options']['entry_receipt_revoked'])&&!$cache->paused($zone)&&!$cache->paused($alias),
            'recovery never replays DELETE or removes the same-name replacement or its entry');
        unset($cf->records['rebuilt']);
    }
    check($history===array_slice($db->all('SELECT * FROM audit_logs ORDER BY id'),0,count($history)),
        'all preexisting audit rows survive Worker interruptions unchanged');
})();
