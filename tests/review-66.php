<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
use Panel\Jobs\Worker;
use Panel\Services\{ZoneRecords,Audit};

(function()use($db,$cloud,$service,$configs,&$clients,$fakeDiagnostics){
    $db->run('UPDATE domains SET next_check_at=NULL');
    $cf=new FakeCloudflare('review66','review66.test');
    $cf->ready=true;
    $cf->fallbackOrigin=['origin'=>'origin.review66.test','status'=>'active'];
    $actor='review66';
    $acct=$configs->save('accounts',['name'=>$actor,'token'=>str_repeat('q',40)],$actor);
    $clients[$acct]=$cf;
    $configs->sync($acct);
    $zone=(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$acct]);
    $profile=$configs->save('profiles',['name'=>$actor,'account_id'=>$acct,'zone_id'=>$cf->zone,
        'cname_target'=>'start.review66.test','fallback_origin'=>'origin.review66.test'],$actor);
    $entry=$configs->save('entries',['name'=>$actor,'kind'=>'cname','targets'=>['edge66.example.test']],$actor);
    $worker=new Worker($db,$cloud,$fakeDiagnostics);
    $record=new ZoneRecords($db);
    $make=function($name,$mode='preferred',$ticks=7)use($record,$zone,$actor,$profile,$entry,$worker,$db){
        $r=$record->create($zone,['name'=>$name,'type'=>'A','dns_mode'=>$mode,'source_ip'=>'192.0.2.66',
            'profile_id'=>$profile,'entry_id'=>$entry],$actor);
        tick($worker,$db,$ticks);
        return $r['items'][0]['domain_id'];
    };
    $state=fn($id)=>$db->one('SELECT * FROM domains WHERE id=?',[$id]);
    $job=fn($id)=>$service->detail($id)['jobs'][0];
    $writes=fn()=>count(array_filter($cf->requests,fn($r)=>$r['method']!=='GET'));
    $events=fn($id,$event)=>(int)$db->value('SELECT COUNT(*) FROM audit_logs WHERE domain_id=? AND event=?',[$id,$event]);
    $logs=fn()=>$db->all('SELECT * FROM audit_logs ORDER BY id');
    $before=$logs();

    foreach(['switch','remove','rollback','sni','missing'] as $action){
        $id=$make($action);
        $host=$state($id)['cf_hostname_id'];
        check($host&&$job($id)['status']==='completed','guard fixture ready '.$action);
        if(in_array($action,['switch','remove'],true)){
            $service->configure($id,['dns_mode'=>'dns_only'],$actor);tick($worker,$db,3);
            $service->configure($id,['source_ip'=>'192.0.2.67'],$actor);tick($worker,$db,3);
            check($service->detail($id)['dns_mode']==='dns_only','retained hostname after direct edit '.$action);
        }
        if($action==='switch'){$service->configure($id,['dns_mode'=>'preferred'],$actor);}
        elseif($action==='rollback'){$service->action($id,'rollback',$actor);}
        else{$service->remove($id,['mode'=>'delete_remote'],$actor);}
        if($action==='missing'){
            $cf->hostnames['replacement']=['id'=>'replacement']+$cf->hostnames[$host];
            unset($cf->hostnames[$host]);
        }else{
            $cf->hostnames[$host][$action==='sni'?'custom_origin_sni':'custom_origin_server']='external.review66.test';
        }
        $start=$writes();$trusted=$state($id)['remote_json'];
        tick($worker,$db);
        check($job($id)['status']==='needs_attention'&&$writes()===$start,'guard blocks before first mutation '.$action);
        $service->action($id,'retry',$actor);
        tick(new Worker($db,$cloud,$fakeDiagnostics),$db,2);
        check($job($id)['status']==='needs_attention'&&$writes()===$start&&$state($id)['remote_json']===$trusted
            &&!$state($id)['deleted_at'],'restart and retry never authorize external changes '.$action);
    }
    foreach(['waiting'=>3,'routing'=>3,'diagnose'=>4,'cleanup'=>5] as $stage=>$steps){
        $cf->ready=$stage!=='waiting';
        $id=$make('drift-'.$stage,'preferred',$steps);$host=$state($id)['cf_hostname_id'];
        check($job($id)['stage']===$stage,'onboarding reached '.$stage);
        $cf->ready=true;$start=$writes();$original=$cf->hostnames[$host];
        $cf->hostnames[$host]['custom_origin_server']='external.review66.test';
        tick($worker,$db,2);
        check($writes()===$start&&$job($id)['status']==='needs_attention'&&!$events($id,'onboard.completed'),'onboarding origin conflict '.$stage);
        $cf->hostnames[$host]=$original;
        $service->action($id,'retry',$actor);tick($worker,$db,6);
        check($job($id)['status']==='completed'&&$events($id,'onboard.completed')===1,'original confirmed origin resumes '.$stage);
    }
    $cf->loseCreateResponse=true;$id=$make('source-lost','preferred',9);
    check($job($id)['status']==='completed'&&$events($id,'source.created')===1,'lost origin response reconciles one audit');

    foreach(['accept','edited','recreated','removed','unconfirmed'] as $mode){
        $id=$make('restore-'.$mode,'dns_only',3);
        $change=$service->configure($id,['dns_mode'=>'proxied'],$actor);tick($worker,$db,3);
        $service->action($id,'rollback',$actor);$cf->loseCreateResponse=true;tick($worker,$db,2);
        $last=$job($id);$review=$last['progress']['restore_review']??null;
        check($last['status']==='needs_attention'&&$review&&$last['progress']['failure']['code']==='dns_restore_unconfirmed','lost inverse response offers read-only review '.$mode);
        $rid=$review['record_id'];$original=$cf->records[$rid];$start=$writes();
        rejects(fn()=>$service->action($id,'retry',$actor,$last['id'],'needs_attention',restoreProof:str_repeat('0',64)),409,'reject stale fingerprint '.$mode);
        $service->action($id,'retry',$actor,$last['id'],'needs_attention',restoreProof:$mode==='unconfirmed'?null:$review['fingerprint']);
        if($mode==='removed'){unset($cf->records[$rid]);}
        if($mode==='edited'){$cf->records[$rid]['comment']='external';}
        if($mode==='recreated'){
            unset($cf->records[$rid]);$cf->records['new-id']=['id'=>'new-id']+$original;
        }
        tick($worker,$db,2);
        check($writes()===$start,'restore review does not repeat DNS writes '.$mode);
        if($mode==='accept'){
            check($job($id)['status']==='completed'&&$service->detail($id)['dns_mode']==='dns_only'
                &&$events($id,'dns.restore_confirmed')===1&&$events($id,'dns.rollback')===2&&!$job($id)['progress']['restore_review'],
                'confirmed inverse receipt commits once');
        }else{
            check($job($id)['status']==='needs_attention'&&!$events($id,'dns.restore_confirmed'),'unapproved or changed candidate remains protected '.$mode);
        }
    }
    $id=$make('recheck-delete');
    $host=$state($id)['cf_hostname_id'];
    $service->remove($id,['mode'=>'delete_remote'],$actor);
    $reads=0;
    $cf->beforeRead=function($path)use($cf,$host,&$reads){
        if(str_ends_with($path,'/custom_hostnames/'.$host)&&++$reads===2){
            $cf->hostnames[$host]['custom_origin_sni']='external.review66.test';
        }
    };
    try{tick($worker,$db);}finally{$cf->beforeRead=null;}
    check($reads===2&&isset($cf->hostnames[$host])&&$job($id)['status']==='needs_attention','recheck SNI immediately before deleting the hostname');

    $id=$make('audit-failure','dns_only',3);
    $service->action($id,'rollback',$actor);
    $db->pdo->exec($db->driver==='sqlite'
        ?"CREATE TRIGGER reject_rollback BEFORE INSERT ON audit_logs WHEN NEW.event='dns.rollback' BEGIN SELECT RAISE(ABORT,'review66'); END"
        :"CREATE TEMPORARY TABLE audit_logs (id BIGINT AUTO_INCREMENT PRIMARY KEY,actor VARCHAR(100),event VARCHAR(100),
          message TEXT,domain_id BIGINT,job_id BIGINT,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          CHECK(event <> 'dns.rollback')) ENGINE=InnoDB");
    try{tick($worker,$db);}finally{$db->pdo->exec($db->driver==='sqlite'?'DROP TRIGGER reject_rollback':'DROP TEMPORARY TABLE audit_logs');}
    check(!$events($id,'dns.rollback')&&!$db->value("SELECT COUNT(*) FROM dns_changes WHERE domain_id=? AND state='rolled_back'",[$id]),'failed audit also rolls back local receipt');
    $service->action($id,'retry',$actor);tick($worker,$db,3);
    check($job($id)['status']==='completed'&&$events($id,'dns.rollback')===1,'retry after audit error records one restored step');
    $a=new Audit($db);
    $a->write('0','test66.one','literal zero actor');
    $a->write('review66','test66xone','unrelated');
    check($a->page(['actor'=>'0','event'=>'test66'],1,5)['total']===1,'actor zero remains an exact filter');
    foreach(['test66%one','test66_one'] as $name){
        check(!$a->page(['event'=>$name],1,5)['total'],'literal event prefix '.$name);
    }
    check(array_slice($logs(),0,count($before))===$before,'beta.66 never rewrites earlier audit history');
})();
