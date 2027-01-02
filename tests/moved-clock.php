<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Jobs\Worker;

// Optional real-time run. No changes to run_at or recovery deadlines after submission.
(function()use($db,$cloud,$fakeDiagnostics,$fake,$start,$ops,$service,$preview,$confirm,$actor,$writes,$events,$job,$logs){
    $cases=[];
    foreach(['domain','parent','continue','recurrence','parent-recurrence'] as $path){
        $cases[$path]=$start('clock-'.$path);
    }
    $history=$logs();$count=$writes();$times=[];
    foreach($cases as $path=>[$id,$jid,$oid,$hid]){
        $fake->hostnames[$hid]['status']='active';
        if($path==='continue'){$confirm($preview($id,$jid));}
        elseif(str_starts_with($path,'parent')){$ops->retry($oid,$actor);}
        else{$service->action($id,'retry',$actor,$jid,'needs_attention');}
    }
    $fake->beforeRead=static function(string $path)use(&$times){
        if(str_contains($path,'/custom_hostnames/')){$times[basename($path)][]=hrtime(true);}
    };
    $started=hrtime(true);$changed=false;
    try{
        do{
            $elapsed=(hrtime(true)-$started)/1e9;
            if(!$changed&&$elapsed>=60){
                foreach($cases as $name=>[$id,$jid,$oid,$hid]){
                    check(count($times[$hid]??[])===1&&$events($jid,'saas.recheck_scheduled')===1
                        &&!$events($jid,'saas.recovered')&&$job($jid)['status']==='waiting'
                        &&$ops->detail($oid)['status']==='waiting_domain','real clock halfway, still waiting '.$name);
                }
                foreach(['recurrence','parent-recurrence'] as $path){
                    $fake->hostnames[$cases[$path][3]]['status']='moved';
                }
                $changed=true;
            }
            // Recreate the worker on every tick, including the period before the deadline.
            if(!(new Worker($db,$cloud,$fakeDiagnostics))->once()){usleep(300000);}
            $pending=(int)$db->value("SELECT COUNT(*) FROM dns_operations WHERE id IN (?,?,?,?,?) AND status='waiting_domain'",
                array_column($cases,2));
        }while($pending>0&&$elapsed<175);
    }finally{$fake->beforeRead=null;}
    foreach($cases as $name=>[$id,$jid,$oid,$hid]){
        $gap=(($times[$hid][1]??0)-($times[$hid][0]??0))/1e9;
        $recurs=str_ends_with($name,'recurrence');
        $view=$service->detail($id);
        check($view['pending_change_id']===($recurs?$view['configuration_changes'][0]['id']:null),
            'real clock switch marker '.$name);
        $status=$recurs?'needs_attention':'completed';
        check($changed&&$gap>=120&&$job($jid)['status']===$status&&$ops->detail($oid)['status']===$status
            &&$events($jid,'saas.recheck_scheduled')===1&&$events($jid,'saas.moved')===($recurs?2:1)
            &&$events($jid,'saas.recovered')===(int)!$recurs&&$events($jid,'dns.preferred_completed')===(int)!$recurs
            &&!$events($jid,'change.auto_restore'),'real clock '.$name.' read gap '.number_format($gap,3).' s, '.$status);
        $db->run('UPDATE domains SET next_check_at=NULL WHERE id=?',[$id]);
    }
    check($writes()===$count&&$history===array_slice($logs(),0,count($history)),'real clock kept DNS, SaaS and historical audit intact');
})();
