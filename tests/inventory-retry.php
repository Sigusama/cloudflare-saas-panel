<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
use Panel\Core\{AppException,Validator};
use Panel\Services\{SaasInventory,ZoneDns};

(function()use($db,$cloud,$configs,&$clients){
    $db->run("DELETE FROM settings WHERE name='preview_mode'");
    $cf=new FakeCloudflare('timer-zone','timer.test');
    $account=$configs->save('accounts',['name'=>'Inventory timer','token'=>str_repeat('t',40)],'test');
    $clients[$account]=$cf;
    $configs->sync($account);
    $zone=(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$account]);
    $cache=new ZoneDns($db);
    $begin=function()use($db,$cloud,$zone,$account){
        $run=(new SaasInventory($db,$cloud))->begin(['account_ids'=>[$account]],'test')['run'];
        $cursor=$run['cursor'];
        $cursor['zone']=(int)$db->value('SELECT position FROM discovery_zones WHERE run_id=? AND zone_ref=?',[$run['id'],$zone]);
        $db->run('UPDATE discovery_runs SET cursor_json=? WHERE id=?',[Validator::json($cursor),$run['id']]);
        return $run['id'];
    };
    $bad=['result'=>[],'result_info'=>['page'=>2]];
    $good=['result'=>[],'result_info'=>['page'=>1]];
    // Poll step directly, ignoring all delay hints. Measure actual provider call times.
    $times=[];
    $cf->dnsPage=function()use(&$times,$bad,$good){
        $times[]=hrtime(true);
        return count($times)<3?$bad:$good;
    };
    $id=$begin();
    $stop=hrtime(true)+15_000_000_000;
    do{
        $run=(new SaasInventory($db,$cloud))->step($id,'test')['run'];
        if($run['cursor']['phase']!=='dns'){break;}
        usleep(25_000);
    }while(hrtime(true)<$stop);
    check(count($times)===3&&$run['steps']===3&&$run['cursor']['phase']==='fallback'&&!$cache->paused($zone),
        'direct polling makes exactly three requests and restores cleanup after a complete scan');
    $first=$times[1]-$times[0];$second=$times[2]-$times[1];
    check($first>=1_000_000_000&&$second>=2_000_000_000,
        sprintf('direct inventory polling waits the full retry intervals (%.3f ms, %.3f ms)',$first/1e6,$second/1e6));

    // Start just before a whole-second boundary. Each poll reopens the persisted cursor.
    $now=1_800_000_000_987;
    $clock=static function()use(&$now){return $now;};
    $reader=fn()=>new SaasInventory($db,$cloud,$clock);
    $step=fn($id)=>$reader()->step($id,'test')['run'];
    $audit=fn()=>$db->all('SELECT * FROM audit_logs ORDER BY id');
    $cf->dnsPage=fn()=>$bad;
    $id=$begin();
    $prior=$audit();
    $expectedCalls=count($cf->requests);
    foreach([1000,2000] as $index=>$delay){
        $waiting=$step($id);
        $expectedCalls++;
        $deadline=$now+$delay;
        check($waiting['cursor']['retry_at_ms']===$deadline&&$waiting['retry_after_ms']===$delay
            &&$waiting['retry_after']===$index+1&&$waiting['cursor']['dns_restarts']===$index+1,
            'failed scan persists the full '.$delay.' ms delay');
        $logs=$audit();
        $snapshot=$cache->revision($zone);
        foreach([13,$delay-1,$delay-0.001] as $offset){
            $now=$deadline-$delay+$offset;
            $status=$reader()->status($id)['run'];
            $early=$step($id);
            check($early===$status&&$early['retry_after_ms']===(int)ceil($delay-$offset)
                &&$early['retry_after']===(int)ceil(($delay-$offset)/1000)
                &&$early['steps']===$waiting['steps']&&$early['cursor']===$waiting['cursor']
                &&count($cf->requests)===$expectedCalls,'early step only reports remaining time at +'.$offset.' ms');
        }
        check($cache->paused($zone)&&$cache->revision($zone)===$snapshot&&$audit()===$logs,
            'polling preserves the cleanup hold, snapshot and audit trail');
        $now=$deadline;
    }
    $failed=$step($id);
    check($failed['steps']===3&&count($cf->requests)===$expectedCalls+1&&$failed['cursor']['phase']==='fallback'
        &&$failed['retry_after_ms']===0&&$failed['retry_after']===0&&$cache->paused($zone),
        'exact deadlines allow one attempt each, exhaustion leaves cleanup paused without delaying fallback');
    $after=$audit();
    check(array_slice($after,0,count($prior))===$prior
        &&array_column(array_slice($after,count($prior)),'event')===['dns.sync_retry','dns.sync_retry','dns.sync_paused'],
        'existing audit rows stay intact and retries and exhaustion are logged once each');

    // Older batches have only a seconds deadline. A subsequent error switches to milliseconds.
    $id=$begin();
    $old=intdiv($now,1000)+1;
    $db->run("UPDATE discovery_runs SET cursor_json=JSON_SET(cursor_json,'$.retry_at',?) WHERE id=?",[$old,$id]);
    $before=count($cf->requests);
    $legacy=$step($id);
    check($legacy['retry_after_ms']===$old*1000-$now&&$legacy['retry_after']===1&&count($cf->requests)===$before,
        'a pre-beta.41 cursor keeps its seconds deadline');
    $now=$old*1000+0.25;
    $cf->dnsPage=fn()=>throw new AppException('rate limited',503,'temporary',5);
    $retry=$step($id);
    $deadline=$retry['cursor']['retry_at_ms'];
    $now+=5000;
    check($deadline===(int)ceil($now)&&$step($id)['retry_after_ms']===1&&count($cf->requests)===$before+1,
        'Retry-After overrides the default and fractional milliseconds cannot shorten it');
    $now=$deadline;
    $cf->dnsPage=fn()=>$good;
    $ready=$step($id);
    check($ready['retry_after_ms']===0&&!isset($ready['cursor']['retry_at_ms'])&&!isset($ready['cursor']['retry_at'])
        &&!$cache->paused($zone)&&count($cf->requests)===$before+2,
        'millisecond deadline takes precedence over rounded seconds, then success clears both');
    foreach(['fallback'=>'custom_hostnames/fallback_origin','hosts'=>'custom_hostnames'] as $phase=>$path){
        $cf->readFailures['/zones/'.$cf->zone.'/'.$path]=['times'=>1,'status'=>503];
        $now+=789;
        $retry=$step($id);
        $calls=count($cf->requests);
        $now+=1999;
        check($retry['cursor']['phase']===$phase&&$retry['retry_after_ms']===2000&&$step($id)['retry_after_ms']===1
            &&count($cf->requests)===$calls,$phase.' also honors millisecond timing across requests');
        $now++;
        check($step($id)['retry_after_ms']===0&&count($cf->requests)===$calls+1,$phase.' resumes at its deadline');
    }
    check(array_unique(array_column($cf->requests,'method'))===['GET'],'inventory polling uses only read requests');
})();
