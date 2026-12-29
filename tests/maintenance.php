<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
use Panel\Jobs\Worker;
use Panel\Services\{Diagnostics,ZoneRecords,RemovalDns,ObservedDns};

(function()use($db,$cloud,$configs,$service,&$clients){
    $db->run('UPDATE domains SET next_check_at=NULL');
    $cf=new FakeCloudflare('maintenance-zone','maintenance.test');$cf->ready=true;
    $cf->fallbackOrigin=['origin'=>'default.maintenance.test','status'=>'active'];
    $account=$configs->save('accounts',['name'=>'Maintenance','token'=>str_repeat('z',40)],'test');
    $clients[$account]=$cf;$configs->sync($account);
    $zone=(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$account]);
    $profile=$configs->save('profiles',['name'=>'Maintenance','account_id'=>$account,'zone_id'=>$cf->zone,'fallback_origin'=>'default.maintenance.test'],'test');
    $entry=$configs->save('entries',['name'=>'Preferred','kind'=>'cname','targets'=>['first.outside.test']],'test');
    $other=$configs->save('entries',['name'=>'New','kind'=>'cname','targets'=>['second.outside.test']],'test');
    $probe=new class extends Diagnostics {
        public int $fail=0;
        public bool $permanent=false;
        protected function resolve(string $target):array{return ['192.0.2.39'];}
        protected function transfer(string $hostname,string $ip,array $options,bool $retry):array{
            $timeout=$this->fail>0;if($timeout)$this->fail--;
            return ['ok'=>!$timeout,'http_status'=>$timeout?0:200,'curl_errno'=>$this->permanent?60:($timeout?28:0),'connect_ms'=>5,
                'tls_ms'=>10,'ttfb_ms'=>$timeout?0:12,'total_ms'=>$timeout?6000:18,'too_large'=>false,'keyword_matched'=>null];
        }
    };
    $worker=new Worker($db,$cloud,$probe);$records=new ZoneRecords($db);
    $job=fn($id)=>$db->one('SELECT * FROM jobs WHERE domain_id=? ORDER BY id DESC LIMIT 1',[$id]);
    $domain=fn($id)=>$db->one('SELECT * FROM domains WHERE id=?',[$id]);
    $current=fn($name)=>array_values(array_filter($cf->records,fn($r)=>$r['name']===$name));
    $create=function($label,$replace=false,$custom=null)use($db,$cf,$records,$profile,$entry,$zone,$worker,$domain,$current){
        $db->run('UPDATE domains SET next_check_at=NULL');
        $id=$records->create($zone,['name'=>$label,'profile_id'=>$profile,'entry_id'=>$custom??$entry,'replace_existing'=>$replace,
            'source_ip'=>'192.0.2.39','source_prefix'=>'src-'.$label,'dns_mode'=>'preferred'],'test')['items'][0]['domain_id'];
        tick($worker,$db,6);$row=$domain($id);
        check($row['status']==='active','maintenance setup '.$label);
        $cf->requests=[];
        return [$id,$row['hostname'],$current($row['hostname'])[0]];
    };
    $schedule=function($id)use($db){$db->run('UPDATE domains SET next_check_at=UTC_TIMESTAMP() WHERE id=?',[$id]);};
    $writes=fn()=>array_filter($cf->requests,fn($r)=>$r['method']!=='GET');
    [$id]=$create('scheduled-error');
    $db->run("UPDATE domains SET last_error='Old warning' WHERE id=?",[$id]);
    $schedule($id);tick($worker,$db);
    check($job($id)['kind']==='renew'&&$job($id)['status']==='queued'&&$domain($id)['status']==='active'
        &&$domain($id)['last_error']===null&&!$writes(),'scheduled check clears an old error without changing active DNS');
    tick($worker,$db,3);
    foreach(['modified','removed','recreated','same-value-new-id','after-scheduling','old-consent','unchanged'] as $case){
        [$id,$name,$original]=$create($case,$case==='old-consent');
        $key=$original['id'];$schedule($id);
        if($case==='after-scheduling'){tick($worker,$db);}
        if($case==='modified'||$case==='after-scheduling')$cf->records[$key]['content']='external.test';
        elseif($case!=='unchanged'){
            unset($cf->records[$key]);
            if($case!=='removed'){
                $cf->records[$case]=array_replace($original,['id'=>$case,'content'=>$case==='same-value-new-id'?$original['content']:'external.test']);
            }
        }
        $before=$cf->records;tick($worker,$db,4);
        check($cf->records===$before&&!$writes(),'scheduled renewal never writes business DNS: '.$case);
        $j=$job($id);check($j['kind']==='renew'&&$j['status']===($case==='unchanged'?'completed':'needs_attention'),'scheduled renewal reports drift: '.$case);
        if($case!=='unchanged'){
            check(json_decode($j['context_json'],true)['last_failure']['code']==='dns_external_change','drift has a stable error code');
            $service->action($id,'retry','test');
            check($domain($id)['last_error']===null&&$domain($id)['status']==='active','renewal retry clears the current error: '.$case);
            tick($worker,$db,4);
            check(!$writes()&&$job($id)['status']==='needs_attention','retry does not override external DNS: '.$case);
        }
    }
    foreach(['missing','edited','ttl'] as $case){
        [$id,$name]=$create('txt-'.$case);
        $cf->ready=false;$cf->order++;$schedule($id);tick($worker,$db);
        $txt=$current('_acme-challenge.'.$name)[0]['id'];
        if($case==='missing'){unset($cf->records[$txt]);}
        elseif($case==='ttl'){$cf->records[$txt]['ttl']=300;$cf->ready=true;}
        else{$cf->records[$txt]['content']='externally-edited';}
        $before=$current('_acme-challenge.'.$name);$cf->requests=[];
        tick($worker,$db,3);
        check($current('_acme-challenge.'.$name)===$before,'renewal respects external verification TXT changes: '.$case);
        if($case!=='ttl'){
            check(!$writes()&&$job($id)['status']==='needs_attention','renewal never recreates a changed challenge: '.$case);
        }else{
            check($db->value('SELECT status FROM verification_records WHERE domain_id=? AND record_id=?',[$id,$txt])==='external_change','cleanup preserves a changed TXT fingerprint');
        }
        $cf->ready=true;
    }
    // Jobs persisted before the upgrade must not resume a routing write.
    [$id,$name,$r]=$create('legacy-planned');
    $old=$service->queue($id,'renew','routing');
    $db->run("INSERT INTO dns_changes(domain_id,job_id,account_id,zone_id,action,purpose,after_json)
        VALUES(?,?,?,?,'create','routing',?)",[$id,$old,$account,$cf->zone,json_encode($r)]);
    tick($worker,$db,2);
    check(!$writes()&&$job($id)['status']==='needs_attention','queued legacy routing write is blocked');
    $alias=$configs->save('entries',['name'=>'Shared','zone_id'=>$zone,'record_name'=>'shared','kind'=>'cname','targets'=>['alias.outside.test']],'test');
    [$id]=$create('alias-missing',false,$alias);
    unset($cf->records[$current('shared.maintenance.test')[0]['id']]);
    $schedule($id);tick($worker,$db,3);
    check(!$writes()&&$job($id)['status']==='needs_attention','missing shared entry cannot be redeployed by maintenance');
    [$id]=$create('source-missing');
    unset($cf->records[$current('src-source-missing.maintenance.test')[0]['id']]);
    $schedule($id);tick($worker,$db,3);
    check(!$writes()&&$job($id)['status']==='needs_attention','missing origin cannot be recreated by maintenance');

    // Emulate beta.38 recreating a deleted CNAME twice. Only our own receipts
    // can advance the deletion baseline, never a fresh provider snapshot.
    [$id,$name,$r]=$create('legacy-receipt');
    $baseline=new RemovalDns($db);
    foreach(['r1','r2'] as $next){
        unset($cf->records[$r['id']]);
        $old=$service->queue($id,'renew','routing');
        $change=$db->insert("INSERT INTO dns_changes(domain_id,job_id,account_id,zone_id,record_id,action,purpose,state)
            VALUES(?,?,?,?,?,'create','routing','applied')",[$id,$old,$account,$cf->zone,$next]);
        $r['id']=$next;
        $db->run("UPDATE dns_changes SET after_json=? WHERE id=?",[json_encode($r),$change]);
        $db->run("UPDATE jobs SET status='completed' WHERE id=?",[$old]);
        check(!isset($baseline->baseline($domain($id))[$next]),'wrong renewal marker cannot authorize a new record ID');
        $r['comment']='cf-saas-panel:domain:'.$id.':change:'.$change;
        $cf->records[$next]=$r;
        $db->run("UPDATE dns_changes SET after_json=? WHERE id=?",[json_encode($r),$change]);
        check($baseline->baseline($domain($id))===[$next=>ObservedDns::fingerprint([$r])],'attributable old renewal restores the deletion baseline');
    }
    $service->remove($id,['mode'=>'delete_records','expected_version'=>1],'user:1');tick($worker,$db,2);
    check($job($id)['status']==='completed'&&!$current($name),'explicit removal works after legacy renewals');
    $audit=$db->all('SELECT * FROM audit_logs ORDER BY id');
    foreach(['recovers','persists','external','version','fatal'] as $scenario){
        [$id,$name]=$create('probe-'.$scenario);
        $probe->fail=$scenario==='persists'?4:2;
        $probe->permanent=$scenario==='fatal';
        $service->configure($id,['entry_id'=>$other,'check'=>['timeout_seconds'=>15,'path'=>'/ping?token=private']],'test');
        tick($worker,$db,4);
        $j=$job($id);$ctx=json_decode($j['context_json'],true);
        if($scenario==='fatal'){
            check($j['stage']==='change_restore'&&empty($ctx['https_recheck']),'invalid certificate immediately triggers recovery');
            $probe->permanent=false;$probe->fail=0;tick($worker,$db);continue;
        }
        check($j['stage']==='change_diagnose'&&$j['status']==='waiting'&&$ctx['https_recheck']
            &&strtotime($j['run_at'].' UTC')>time()&&count($ctx['https_attempts'])===2,'transient switch waits before recovery: '.$scenario);
        check($ctx['https_attempts'][0]['timeout_seconds']===15&&$ctx['https_attempts'][1]['timeout_seconds']===6
            &&!str_contains(json_encode($ctx['https_attempts']),'private'),'timeout budgets and sanitized probe log');
        $cf->requests=[];
        if($scenario==='version'){
            $db->run('UPDATE domains SET config_version=config_version+1 WHERE id=?',[$id]);tick($worker,$db,2);
            check(!$writes()&&$job($id)['status']==='needs_attention'
                &&json_decode($job($id)['context_json'],true)['last_failure']['code']==='version_conflict','delayed probe stops on a newer local config version');
            continue;
        }
        if($scenario==='external'){
            $changed=$current($name)[0]['id'];$cf->records[$changed]['content']='external.test';
            tick($worker,$db,3);
            check(!$writes()&&$job($id)['status']==='needs_attention'&&$cf->records[$changed]['content']==='external.test','delayed recheck stops on external changes without restore');
            continue;
        }
        tick($worker,$db,2);$j=$job($id);$ctx=json_decode($j['context_json'],true);
        $ok=$scenario==='recovers';
        check($j['status']==='completed'&&(int)$domain($id)['entry_id']===($ok?$other:$entry)
            &&(int)$domain($id)['config_version']===2,'switch completes or restores the correct entry once: '.$scenario);
        check(count($ctx['https_attempts'])===($ok?3:5)&&$ctx['last_https_failure']['phase']==='first_byte'
            &&end($ctx['https_attempts'])['success'],'probe history survives success and automatic recovery: '.$scenario);
        if($ok){check(!$writes(),'recovered HTTPS does not rewrite DNS');}
        if(!$ok){
            $warning=$domain($id)['last_error'];
            check($warning&&$j['last_error']===$warning,'automatic restore keeps its failure until another task is accepted');
            $service->remove($id,['mode'=>'delete_records'],'test');
            check($domain($id)['status']==='removing'&&$domain($id)['last_error']===null
                &&$db->value('SELECT last_error FROM jobs WHERE id=?',[$j['id']])===$warning,
                'ordinary removal clears the restored warning and preserves the previous job');
            tick($worker,$db);
        }
    }
    check(array_slice($db->all('SELECT * FROM audit_logs ORDER BY id'),0,count($audit))===$audit,'maintenance and recovery retain previous audit data');
})();
