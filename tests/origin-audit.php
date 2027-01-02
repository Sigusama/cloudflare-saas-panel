<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Core\Config;
use Panel\Services\{Audit,JobPolicy,OriginReadback};

// Reuse the isolated domain factory. The subprocess and parent share only fake
// provider snapshots, so a PATCH accepted just before a kill survives the child.
$interrupt=function(int $jid,string $point)use($db,$fake,$job,$worker,$audit){
    $file=Config::storage('origin-'.$jid.'.json');
    Config::atomicWrite($file,json_encode(['records'=>$fake->records,'hostnames'=>$fake->hostnames,'patches'=>0],JSON_THROW_ON_ERROR));
    $stop=holdDnsTestLock($db,'interrupt-origin-'.$point,$jid);
    try{
        $before=$audit();
        check(!$worker->once()&&$before===$audit(),'competing Worker cannot duplicate an active origin step '.$point);
        $beforeKill=$job($jid);
    }finally{$stop();}
    $fixture=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
    unlink($file);
    $fake->hostnames=$fixture['hostnames'];
    check($fixture['patches']===(int)in_array($point,['ack','lost'],true)&&$before===$audit()&&$beforeKill===$job($jid),
        'forced exit preserves committed state before GET '.$point);
};
$progressOf=fn($jid)=>JobPolicy::describe($job($jid))['origin_readback'];
$eventsOf=fn($jid)=>array_column($db->all('SELECT event FROM audit_logs WHERE job_id=? ORDER BY id',[$jid]),'event');
$errEvents=fn($jid)=>array_column((new Audit($db))->page(['job_id'=>$jid,'errors_only'=>'1'],1,30)['items'],'event');
foreach(['ack','lost','intent','twice','external','rollback'] as $case){
    [$id,$hid,$jid]=$start('crash-'.$case);
    if($case==='rollback'){
        tick($worker,$db,3);
        $jid=$service->action($id,'rollback','test')['job_id'];
    }
    $ack=!in_array($case,['lost','intent'],true);
    $interrupt($jid,$ack?'ack':$case);
    $pending=$progressOf($jid);
    check($pending['status']==='pending_verification'&&$pending['intent_at']&&($pending['receipt_at']!==null)===$ack
        &&$pending['scheduled']===0&&$pending['next_check']===null&&$pending['recovery_count']===0
        &&$count($jid,'change.origin_intent')===1&&$count($jid,'change.origin_receipt')===(int)$ack
        &&!$count($jid,'change.origin_confirmed')&&!$count($jid,'change.origin_restored'),
        'intent and receipt committed exactly once before first GET '.$case);
    $patches=$wire->patches;
    if($case==='ack'){
        // Reject only the audit INSERT. The takeover count must roll back too.
        $beforeFault=$job($jid);
        $db->pdo->exec($db->driver==='sqlite'
            ?"CREATE TEMP TRIGGER reject_origin BEFORE INSERT ON main.audit_logs WHEN NEW.event='change.origin_recovery'
              BEGIN SELECT RAISE(ABORT,'origin audit fault'); END"
            :"CREATE TEMPORARY TABLE audit_logs (actor VARCHAR(100),event VARCHAR(100),message TEXT,domain_id BIGINT,job_id BIGINT,
              CHECK(event <> 'change.origin_recovery')) ENGINE=InnoDB");
        try{
            (new OriginReadback($db,$cloud))->beginCheck($beforeFault);
            throw new RuntimeException('Expected origin audit failure');
        }catch(PDOException $e){
            check((int)$e->errorInfo[1]===($db->driver==='sqlite'?19:3819),'injected takeover audit failure');
        }finally{$db->pdo->exec($db->driver==='sqlite'?'DROP TRIGGER reject_origin':'DROP TEMPORARY TABLE audit_logs');}
        check($beforeFault===$job($jid)&&!$count($jid,'change.origin_recovery'),'failed audit leaves takeover available');
    }
    if($case==='twice'){
        $interrupt($jid,'read');
        check($progressOf($jid)['recovery_count']===1&&$progressOf($jid)['last_recovery_reason']==='receipt_unverified',
            'first takeover committed before another forced exit');
    }
    $target=$fake->hostnames[$hid];
    if($case==='external'){$fake->hostnames[$hid]['custom_origin_server']='outside.example.test';}
    $historyAtKill=$audit();
    tick($restarted,$db);
    $p=$progressOf($jid);
    $recoveries=$case==='twice'?2:1;
    $reason=$case==='twice'?'readback_unfinished':($ack?'receipt_unverified':'write_unconfirmed');
    check($p['recovery_count']===$recoveries&&$count($jid,'change.origin_recovery')===$recoveries
        &&$p['last_recovery_reason']===$reason&&$p['last_recovery_stage']===$pending['stage']
        &&strtotime($p['last_recovery_at'])>=strtotime($pending['intent_at'])
        &&$p['receipt_at']===$pending['receipt_at']&&$wire->patches===$patches
        &&array_slice($audit(),0,count($historyAtKill))===$historyAtKill,'takeover count, reason, time and unchanged history '.$case);
    if($case==='external'){
        check($job($jid)['status']==='needs_attention'&&$p['status']==='pending_verification'
            &&$fake->hostnames[$hid]['custom_origin_server']==='outside.example.test'
            &&!$count($jid,'change.auto_restore')&&!$count($jid,'change.origin_confirmed')
            &&$errEvents($jid)===['job.error','change.origin_recovery'],'external origin protected and recovery linked to error filter');
        $fake->hostnames[$hid]=$target;
        $service->action($id,'retry','test');tick($worker,$db);
    }elseif($case==='intent'){
        check($p['scheduled']===1&&!$p['confirmed']&&$p['receipt_at']===null,'crash before send stays unconfirmed without replay');
        $ctx=JobPolicy::context($job($jid));
        $to=json_decode($db->value('SELECT remote_after_json FROM domain_changes WHERE id=?',[$ctx['change_id']]),true);
        $fake->hostnames[$hid]['custom_origin_server']=$to['custom_origin_server'];
        $due($jid,0);tick($worker,$db);
    }
    tick($worker,$db,3);
    $p=$progressOf($jid);
    $events=$eventsOf($jid);
    $success=$case==='rollback'?'change.origin_restored':'change.origin_confirmed';
    check($job($jid)['status']==='completed'&&$p['status']==='confirmed'&&$p['recovery_count']===$recoveries
        &&$p['last_recovery_reason']===$reason&&$p['receipt_at']===$pending['receipt_at']
        &&$wire->patches===$patches&&$count($jid,$success)===1&&$count($jid,'change.origin_recovery')===$recoveries
        &&$count($jid,'change.origin_receipt')===(int)$ack&&$count($jid,'change.origin_intent')===1
        &&array_search('change.origin_recovery',$events,true)<array_search($success,$events,true)
        &&JobPolicy::describe($job($jid))['retry_count']===0,'recovered once without replay or synthetic receipts '.$case);
}
