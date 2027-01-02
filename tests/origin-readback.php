<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
use Panel\Cloudflare\CloudflareClient;
use Panel\Core\{AppException,Validator};
use Panel\Jobs\Worker;
use Panel\Services\{Diagnostics,JobPolicy,OriginReadback,ZoneRecords};

(function()use($db,$service,$cloud,$configs,&$clients,$fakeDiagnostics){
    $db->run('UPDATE domains SET next_check_at=NULL');
    $fake=new FakeCloudflare('readback67','readback67.test');
    $fake->ready=true;
    $fake->fallbackOrigin=['origin'=>'default.readback67.test','status'=>'active'];
    // Apply each PATCH immediately. A replica may still answer with the previous fields.
    $wire=new class($fake) extends CloudflareClient {
        public int $stale=0,$fail=0,$patches=0,$reads=0;
        public ?array $prior=null;
        public ?Closure $onOriginGet=null;
        public function __construct(private FakeCloudflare $fake){parent::__construct('test-only');}
        public function request(string $method,string $path,?array $body=null,array $query=[]):array
        {
            if(preg_match('~/custom_hostnames/(host-\d+)$~D',$path,$m)){
                if($method==='GET'&&$this->onOriginGet){($this->onOriginGet)($m[1]);}
                if($method==='PATCH'){
                    $this->prior=$this->fake->hostnames[$m[1]];
                    ++$this->patches;
                }
                if($method==='GET'&&$this->prior&&$this->prior['id']===$m[1]){
                    ++$this->reads;
                    if($this->fail>0){--$this->fail;throw new AppException('read timeout',503,'cloudflare_network');}
                    if($this->stale>0){
                        --$this->stale;
                        return ['result'=>$this->prior+['ssl'=>['status'=>'active']],'success'=>true];
                    }
                }
            }
            return $this->fake->request($method,$path,$body,$query);
        }
    };
    $acct=$configs->save('accounts',['name'=>'readback','token'=>str_repeat('v',40)],'test');
    $clients[$acct]=$wire;$configs->sync($acct);
    $zone=(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$acct]);
    $profile=$configs->save('profiles',['name'=>'readback','account_id'=>$acct,'zone_id'=>$fake->zone,
        'fallback_origin'=>'default.readback67.test'],'test');
    $entry=$configs->save('entries',['name'=>'readback','kind'=>'cname','targets'=>['edge.example.test']],'test');
    $worker=new Worker($db,$cloud,$fakeDiagnostics);
    $job=fn($jid)=>$db->one('SELECT * FROM jobs WHERE id=?',[$jid]);
    $count=fn($jid,$event)=>(int)$db->value('SELECT COUNT(*) FROM audit_logs WHERE job_id=? AND event=?',[$jid,$event]);
    $writes=fn()=>count(array_filter($fake->requests,fn($r)=>$r['method']!=='GET'));
    $audit=fn()=>$db->all('SELECT * FROM audit_logs ORDER BY id');
    $history=$audit();
    $start=function($name,$extra=[])use($db,$zone,$entry,$profile,$worker,$wire,$service,$job){
        $wire->prior=null;$wire->stale=$wire->fail=$wire->reads=$wire->patches=0;
        $new=(new ZoneRecords($db))->create($zone,['name'=>$name,'type'=>'A','source_ip'=>'192.0.2.67',
            'profile_id'=>$profile,'entry_id'=>$entry,'dns_mode'=>'preferred'],'test');
        $id=$new['items'][0]['domain_id'];tick($worker,$db,7);
        $hid=$service->detail($id)['cf_hostname_id'];
        $r=$service->configure($id,['source_ip'=>'192.0.2.68']+$extra,'test');tick($worker,$db);
        check($job($r['job_id'])['stage']==='change_origin','origin preflight '.$name);
        return [$id,$hid,$r['job_id'],$r['change_id']];
    };
    // Only fast-forward a test deadline after asserting the requested interval.
    $due=function($jid,$index)use($db,$job){
        $j=$job($jid);$ctx=JobPolicy::context($j);$state=$ctx['origin_readback'];
        $delay=OriginReadback::DELAYS[$index];
        check($j['status']==='waiting'&&$state['scheduled']===$index+1&&!$state['confirmed']
            &&strtotime($j['run_at'].' UTC')===(int)ceil($state['due_ms']/1000)
            &&$state['due_ms']<=ceil(microtime(true)*1000)+$delay*1000,'persisted read-only delay '.$delay);
        $ctx['origin_readback']['due_ms']=1;
        $db->run('UPDATE jobs SET context_json=?,run_at=UTC_TIMESTAMP() WHERE id=?',[Validator::json($ctx),$jid]);
    };
    [$id,$hid,$jid]=$start('lag');
    $fake->losePatchResponse=true;$wire->stale=2;$t=microtime(true);tick($worker,$db);
    $next=JobPolicy::context($job($jid))['origin_readback']['due_ms'];
    $pending=JobPolicy::describe($job($jid))['origin_readback'];
    check($pending['status']==='pending_verification'&&$pending['intent_at']&&!$pending['receipt_at']
        &&$count($jid,'change.origin_intent')===1&&$count($jid,'change.origin_unconfirmed')===1
        &&!$count($jid,'change.origin_receipt'),'lost response is pending without a fabricated receipt');
    check($next>=($t+2)*1000&&$wire->patches===1&&$wire->reads===1&&(int)$job($jid)['attempts']===0,
        'lost response followed by stale GET schedules a full delay without a failure');
    $service->action($id,'pause','test');$service->action($id,'resume','test');
    $restarted=new Worker($db,$cloud,$fakeDiagnostics);
    $before=$audit();tick($restarted,$db,2);
    check($wire->reads===1&&$audit()===$before&&JobPolicy::context($job($jid))['origin_readback']['due_ms']===$next,
        'pause, restart and early polls do not consume a check or audit it twice');
    if(getenv('PANEL_TEST_MOVED_CLOCK')==='1'){
        while(microtime(true)*1000<$next){usleep(20000);}
    }else{$due($jid,0);}
    $t=microtime(true);tick($restarted,$db);
    check(JobPolicy::context($job($jid))['origin_readback']['due_ms']>=($t+5)*1000,'second stale read schedules five seconds');
    $due($jid,1);tick($restarted,$db,3);
    check(!$count($jid,'change.origin_recovery')&&!$count($jid,'change.origin_receipt')
        &&JobPolicy::describe($job($jid))['origin_readback']['recovery_count']===0,'pause and scheduled checks are not takeovers');
    check($job($jid)['status']==='completed'&&$wire->patches===1&&$count($jid,'change.origin_confirmed')===1
        &&$count($jid,'change.origin_recheck')===2&&!$count($jid,'job.error'),'new origin confirmed once after two stale reads');

    $wire->prior=null;$wire->stale=1;$rollback=$service->action($id,'rollback','test')['job_id'];tick($worker,$db);
    check($wire->patches===2&&!$count($rollback,'change.origin_restored'),'rollback waits before logging success');
    rejects(fn()=>$service->action($id,'rollback','test'),409,'second rollback cannot reset pending verification');
    $due($rollback,0);tick($restarted,$db);
    check($wire->patches===2&&$job($rollback)['status']==='completed'&&$count($rollback,'change.origin_restored')===1
        &&$count($rollback,'change.restored')===1,'delayed rollback confirmation is committed once');

    foreach(['limit','transport','rollback','still-stale'] as $case){
        [$id,$hid,$jid]=$start($case);
        if($case==='rollback'){
            tick($worker,$db,3);$wire->prior=null;$jid=$service->action($id,'rollback','test')['job_id'];
        }
        $base=$wire->patches;
        if($case==='transport'){$wire->fail=4;}else{$wire->stale=$case==='still-stale'?5:4;}
        $last=microtime(true);tick($worker,$db);$sent=$writes();
        foreach([2,5,10] as $i=>$delay){
            $timed=$case==='limit'&&getenv('PANEL_TEST_MOVED_CLOCK')==='1';
            if($timed){
                $deadline=JobPolicy::context($job($jid))['origin_readback']['due_ms'];
                while(microtime(true)*1000<$deadline){usleep(20000);}
            }else{$due($jid,$i);}
            $t=microtime(true);tick($worker,$db);
            if($timed){
                check($t-$last>=$delay,'origin real clock delay '.$delay.' seconds, elapsed '.number_format($t-$last,3));
                $last=$t;
            }
            if($i===1){check(JobPolicy::context($job($jid))['origin_readback']['due_ms']>=($t+10)*1000,'last delay is at least ten seconds');}
        }
        $progress=JobPolicy::describe($job($jid));
        check($job($jid)['status']==='needs_attention'&&$progress['failure']['code']==='origin_unconfirmed'
            &&$progress['origin_readback']['scheduled']===3&&!$progress['origin_readback']['next_check']
            &&$writes()===$sent&&$wire->patches===$base+1&&$count($jid,'change.origin_recheck')===3
            &&$count($jid,'job.error')===1&&!$count($jid,'change.auto_restore'),'bounded GET only, no blind rollback '.$case);
        $before=$audit();tick($worker,$db,2);check($before===$audit(),'idle after cap '.$case);
        $service->action($id,'retry','test');tick($restarted,$db,3);
        if($case==='still-stale'){
            check($job($jid)['status']==='needs_attention'&&$writes()===$sent&&$count($jid,'job.error')===2
                &&$count($jid,'change.origin_recheck')===3,'manual retry at cap cannot restart the automatic budget');
            continue;
        }
        check($job($jid)['status']==='completed'&&$wire->patches===$base+1&&$count($jid,'job.error')===1
            &&$count($jid,'change.origin_recheck')===3,'manual retry reconciles without another PATCH '.$case);
    }

    [$id,$hid,$jid,$cid]=$start('legacy');
    $to=json_decode($db->value('SELECT to_config FROM domain_changes WHERE id=?',[$cid]),true);
    $target=['custom_origin_server'=>$to['origin']['hostname'],'custom_origin_sni'=>''];
    $db->run('UPDATE domain_changes SET remote_after_json=?,remote_write_planned=1 WHERE id=?',[Validator::json($target),$cid]);
    tick($worker,$db);$due($jid,0);
    $fake->hostnames[$hid]['custom_origin_server']=$target['custom_origin_server'];
    tick($restarted,$db,3);
    check($wire->patches===0&&$job($jid)['status']==='completed','in-flight legacy change is reconciled without a second write');
    check(!$count($jid,'change.origin_intent')&&!$count($jid,'change.origin_receipt')&&!$count($jid,'change.origin_recovery'),
        'legacy reconciliation never invents a write or recovery');

    $legacy=$service->action($id,'rollback','test')['job_id'];
    $ctx=JobPolicy::context($job($legacy));
    $ctx['restore_failure']=['message'=>'旧回源尚未恢复，稍后重试'];
    $db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($ctx),$legacy]);
    tick($worker,$db);$due($legacy,0);
    $old=json_decode($db->value('SELECT remote_before_json FROM domain_changes WHERE id=?',[$cid]),true);
    $fake->hostnames[$hid]['custom_origin_server']=$old['custom_origin_server'];
    tick($restarted,$db);
    check($wire->patches===0&&$job($legacy)['status']==='completed'&&$count($legacy,'change.origin_restored')===1,
        'legacy rollback confirms the previous write without repeating it');

    [$id,$hid,$jid]=$start('automatic');
    $failure=new class extends Diagnostics {
        public function check(string $hostname,array $options=[]):array{return ['success'=>false,'error'=>'failed after switch'];}
    };
    tick(new Worker($db,$cloud,$failure),$db,3);
    check($job($jid)['stage']==='change_restore'&&$wire->patches===1,'failed diagnostic triggered automatic rollback');
    $wire->prior=null;$wire->stale=1;tick($worker,$db);
    $due($jid,0);tick($restarted,$db);
    $progress=JobPolicy::describe($job($jid));
    check($job($jid)['status']==='completed'&&$progress['change_failure']['message']==='failed after switch'
        &&$progress['origin_readback']['stage']==='change_restore'&&$progress['origin_readback']['confirmed']
        &&$wire->patches===2&&$count($jid,'change.origin_confirmed')===1&&$count($jid,'change.origin_restored')===1
        &&$count($jid,'change.auto_restore')===1,'automatic rollback has an independent readback and keeps the original failure');
    check($count($jid,'change.origin_intent')===2&&$count($jid,'change.origin_receipt')===2&&!$count($jid,'change.origin_recovery'),
        'forward and automatic restore keep separate write receipts');

    foreach(['server','sni','replaced','deleted','rollback-sni','dns','rollback-dns'] as $case){
        [$id,$hid,$jid]=$start('external-'.$case);
        if(str_starts_with($case,'rollback-')){
            tick($worker,$db,3);$wire->prior=null;$jid=$service->action($id,'rollback','test')['job_id'];
        }
        $wire->stale=1;tick($worker,$db);
        $snapshot=$db->value('SELECT remote_json FROM domains WHERE id=?',[$id]);
        if($case==='deleted'){unset($fake->hostnames[$hid]);}
        elseif($case==='replaced'){$fake->hostnames[$hid]['id']='different';}
        elseif(str_ends_with($case,'dns')){
            foreach($fake->records as $key=>$record){
                if($record['name']==='external-'.$case.'.readback67.test'){$fake->records[$key]['comment']='external';}
            }
        }else{$fake->hostnames[$hid][$case==='server'?'custom_origin_server':'custom_origin_sni']='unrelated.example.test';}
        $sent=$writes();$due($jid,0);tick($restarted,$db);
        check($job($jid)['status']==='needs_attention'&&JobPolicy::describe($job($jid))['failure']['code']==='dns_external_change'
            &&$count($jid,'change.origin_recheck')===1&&!$count($jid,'change.auto_restore')&&$writes()===$sent,
            'unexpected value stops immediately '.$case);
        $service->action($id,'retry','test');tick($restarted,$db,2);
        check($writes()===$sent&&$count($jid,'job.error')===2&&$count($jid,'domain.retry')===1&&!$count($jid,'change.origin_recovery')
            &&$snapshot===$db->value('SELECT remote_json FROM domains WHERE id=?',[$id]),'external state and trusted snapshot preserved '.$case);
    }
    require __DIR__.'/origin-audit.php';
    require __DIR__.'/origin-review.php';
    $other=$configs->save('entries',['name'=>'different target','kind'=>'cname','targets'=>['other.example.test']],'test');
    [$id,$hid,$jid]=$start('mixed',['entry_id'=>$other]);tick($worker,$db,3);
    $restore=$service->action($id,'rollback','test')['job_id'];
    $wire->prior=null;$wire->stale=1;tick($worker,$db);
    $due($restore,0);$fake->loseCreateResponse=true;tick($worker,$db,2);
    $review=JobPolicy::describe($job($restore))['restore_review'];
    check($review&&$count($restore,'change.origin_restored')===1&&$wire->patches===2,
        'delayed origin confirmation still allows review of a lost DNS restore response');
    $service->action($id,'retry','test',$restore,'needs_attention',restoreProof:$review['fingerprint']);
    tick($restarted,$db);
    check($job($restore)['status']==='completed'&&$count($restore,'dns.restore_confirmed')===1
        &&$wire->patches===2&&$count($restore,'change.origin_restored')===1,
        'approved DNS restore never replays the origin write or its audit');
    check(array_slice($audit(),0,count($history))===$history,'origin verification keeps all historical audit rows');
})();
