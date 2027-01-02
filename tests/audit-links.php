<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Services\{Audit,AuditLinks,BulkRecords,DnsOperations,ObservedDns,ZoneDns};

(function()use($db,$cloud,$configs,&$clients){
    $actor='audit-links-58';
    $cf=new FakeCloudflare('audit58','audit58.test');
    $cf->fallbackOrigin=['origin'=>'origin.audit58.test','status'=>'active'];
    $account=$configs->save('accounts',['name'=>'Audit 58','token'=>str_repeat('w',40)],$actor);
    $clients[$account]=$cf;$configs->sync($account);
    $zone=(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$account]);
    $profile=$configs->save('profiles',['name'=>'Profile 58','account_id'=>$account,'zone_id'=>$cf->zone,'fallback_origin'=>'origin.audit58.test'],$actor);
    $entry=$configs->save('entries',['name'=>'Audit target','kind'=>'cname','targets'=>['edge.audit58.test']],$actor);
    $audit=new Audit($db);$bulk=new BulkRecords($db,$cloud);$ops=new DnsOperations($db,$cloud);
    $rows=fn()=>$db->all('SELECT * FROM audit_logs ORDER BY id');
    $find=fn($event,$filters=[],$page=1,$per=50)=>$audit->page($filters+['actor'=>$actor,'event'=>$event],$page,$per);
    $names=['audit-a.audit58.test',str_repeat('x',40).'.audit58.test'];
    $refs=[];
    foreach($names as $i=>$name){
        $rid=str_repeat($i?'a':'b',32);
        $r=['id'=>$rid,'name'=>$name,'type'=>'A','content'=>'192.0.2.'.($i+1),'ttl'=>60,'proxied'=>false];
        $cf->records[$rid]=$r;
        $refs[]=['id'=>'cf:'.$rid,'expected_fingerprint'=>ObservedDns::fingerprint([$r])];
    }
    (new ZoneDns($db))->store($zone,array_values($cf->records));
    $request=['action'=>'set_mode','dns_mode'=>'preferred','entry_id'=>$entry,'profile_id'=>$profile,'records'=>$refs];
    $history=$rows();$linksBefore=$db->value('SELECT COUNT(*) FROM audit_links');
    $preview=$bulk->execute($zone,$request,$actor);
    check($preview['summary']['ready']===2&&$history===$rows()&&$linksBefore===$db->value('SELECT COUNT(*) FROM audit_links'),'native batch preview stores neither events nor links');
    $input=['preview'=>false,'records'=>$preview['items']]+$request;
    $opsBefore=$db->value('SELECT COUNT(*) FROM dns_operations');
    try{
        $db->transaction(function()use($bulk,$zone,$input,$actor){
            $bulk->execute($zone,$input,$actor);
            throw new RuntimeException('abort audit batch');
        });
    }catch(RuntimeException $error){if($error->getMessage()!=='abort audit batch'){throw $error;}}
    check($rows()===$history&&$linksBefore===$db->value('SELECT COUNT(*) FROM audit_links')
        &&$opsBefore===$db->value('SELECT COUNT(*) FROM dns_operations'),'transaction rollback leaves no parent, summary or index rows');
    $submitted=$bulk->execute($zone,$input,$actor);
    $ids=array_column($submitted['items'],'operation_id');
    check(count($ids)===2&&$find('bulk.submitted')['total']===1,'two raw operations share one summary');
    foreach($names as $i=>$name){
        $first=$find('dns.submitted',['hostname'=>$name]);
        check($first['total']===1&&!$first['items'][0]['domain_id']&&!$first['items'][0]['job_id']
            &&$find('bulk.submitted',['hostname'=>$name])['total']===1,'native name is searchable before delegation '.$i);
        if($i){check(!str_contains($first['items'][0]['message'],$name),'redacted hostname can be searched without returning it');}
    }
    check($find('bulk.submitted',['hostname'=>'audit58.test'])['total']===1,'matching two names counts one batch');
    $notice=$find('bulk.submitted',['hostname'=>'audit58.test','count_only'=>'1','after_id'=>'0']);
    check($notice['total']===1&&$notice['items']===[]&&$notice['latest_id']===$find('bulk.submitted')['items'][0]['id'],
        'new log count includes each batch once even if multiple members match');
    check(!$find('dns.submitted',['hostname'=>'audit_a.audit58.test'])['total']&&!$find('bulk.submitted',['hostname'=>'%'])['total']
        &&!$find('dns.submitted',['hostname'=>'[redacted]'])['total'],'wildcards and redaction markers do not match unrelated hostnames');
    $before=$rows();$members=[];
    foreach($ids as $i=>$oid){
        for($step=0;$step<2;$step++){
            // Select the intended operation regardless of the pending parent poll.
            $db->run("UPDATE dns_operations SET run_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 60 SECOND) WHERE status IN ('queued','waiting_domain','waiting')");
            $db->run('UPDATE dns_operations SET run_at=UTC_TIMESTAMP() WHERE id=?',[$oid]);
            $ops->once();
            $op=$ops->detail($oid);
            $domain=(int)$op['domain_id'];
            if(!$step){check($domain>0&&!$op['job_id']&&$find('dns.submitted',['domain_id'=>$domain])['total']===1,'domain filter works before child exists '.$i);}
        }
        $job=(int)$op['job_id'];
        $members[$i]=['domain_id'=>$domain,'job_id'=>$job];
        foreach(['dns.submitted','bulk.submitted'] as $event){
            $p=$find($event,$members[$i]+['hostname'=>$names[$i]]);
            check($job>0&&$p['total']===1&&(int)$p['items'][0]['domain_id']===$domain&&(int)$p['items'][0]['job_id']===$job,
                'resolved '.$event.' points only to the selected child '.$i);
        }
    }
    check($before===array_slice($rows(),0,count($before)),'late assignment never changes old audit fields');
    $cross=['domain_id'=>$members[0]['domain_id'],'job_id'=>$members[1]['job_id']];
    check(!$find('bulk.submitted',$cross)['total']&&!$find('bulk.submitted',['hostname'=>$names[1],'job_id'=>$members[0]['job_id']])['total'],
        'mixed filters cannot borrow a different member of the same batch');
    check(!$find('bulk.submitted',['errors_only'=>'1'])['total']&&!$find('bulk.submitted')['items'][0]['job_id'],'summary has no arbitrary global job and is not an error');
    $member=$members[1];$oid=$ids[1];
    $db->run("UPDATE jobs SET status='needs_attention' WHERE id=?",[$member['job_id']]);
    $db->run("UPDATE dns_operations SET status='needs_attention' WHERE id=?",[$oid]);
    $ops->retry($oid,$actor);
    $retry=$find('dns.retry',$member);
    check($retry['total']===1&&$find('domain.retry',$member)['total']===1&&$find('dns.retry',['hostname'=>$names[1]])['total']===1
        &&!$find('dns.retry',$members[0])['total'],'parent and child retries visible under exactly the correct task');
    $direct=$db->one('SELECT domain_id,job_id FROM audit_logs WHERE id=?',[$retry['items'][0]['id']]);
    check($direct==$member,'retry stores both known foreign IDs on the original event');
    rejects(fn()=>$ops->retry($oid,$actor),409,'duplicate parent retry refused');
    $all=$find('',$member)['items'];$max=$all[0]['id'];
    $audit->write($actor,'job.error','later',$member['domain_id'],$member['job_id']);
    $pinned=[];
    for($page=1;$page<=count($all);$page++){
        $p=$find('',$member+['max_id'=>$max],$page,1);
        check($p['total']===count($all)&&count($p['items'])===1,'one row per anchored page '.$page);
        $pinned[]=$p['items'][0];
    }
    check($pinned===$all,'anchored linked events never duplicate or shift');
    $id=$member['domain_id'];$otherJob=$db->insert("INSERT INTO jobs(domain_id,status) VALUES(?,'completed')",[$id]);
    $links=new AuditLinks($db);$links->assign($oid,$id,$otherJob);$links->assign($oid,$id,$otherJob);
    check($find('dns.submitted',['job_id'=>$otherJob])['total']===1&&$find('dns.submitted',$member)['total']===1
        &&$find('bulk.submitted',['domain_id'=>$id])['total']===1&&!$find('dns.retry',['job_id'=>$otherJob])['total'],
        'subsequent delegation preserves the first child and never moves the retry');
    foreach($members as $m){$db->run("UPDATE jobs SET status='cancelled' WHERE id=?",[$m['job_id']]);}
    foreach($ids as $o){$db->run("UPDATE dns_operations SET status='failed' WHERE id=?",[$o]);}

    // Restore a pre-upgrade fixture with a raw batch, a managed item, an
    // ambiguous summary, and an unrelated same-name operation.
    $actorOld='historical-58';
    $addOp=function($n,$m)use($actorOld,$zone,$db){
        return $db->insert("INSERT INTO dns_operations(zone_ref,record_id,hostname,action,actor,before_json,options_json,status,domain_id,job_id)
            VALUES(?,?,?,'preferred',?,'[]','{}','failed',?,?)",[$zone,'legacy58',$n,$actorOld,$m['domain_id'],$m['job_id']]);
    };
    $submit=function($old,$n)use($audit,$actorOld){
        $audit->write($actorOld,'dns.submitted','提交原 DNS preferred：'.$n.' / legacy58，任务 #'.$old.'；后台执行前再次核对原记录');
    };
    $old=$addOp($names[1],$member);$submit($old,$names[1]);
    $batch='batch-1234567890abcdef';
    $audit->write($actorOld,'bulk.item',$batch.' set_mode preferred queued',$members[0]['domain_id'],$members[0]['job_id']);
    $audit->write($actorOld,'bulk.submitted',$batch.' Zone #'.$zone.' set_mode preferred：排队 2、移除管理 0、无变化 0、失败 0');
    $audit->write($actorOld,'dns.retry','重试 DNS 修改任务 #'.$old.'，仍核对原始基线');
    $audit->write($actorOld,'dns.retry','重试 DNS 修改任务 #'.$old.'0000，仍核对原始基线');
    $addOp($names[1],$members[0]);
    $audit->write($actorOld,'bulk.submitted','batch-abcdef1234567890 Zone #'.$zone.' set_mode preferred：排队 1、移除管理 0、无变化 0、失败 0');
    $submit($old+99999,$names[0]);
    $submit($old+99998,$names[1]);
    $allOld=$rows();$ledger=$db->driver==='sqlite'?'004_audit_links.sql':'013_audit_links.sql';
    $migrate=function()use($db,$ledger){
        $db->run('DELETE FROM migrations WHERE name=?',[$ledger]);$db->migrate();
    };
    $migrate();
    $oldFind=fn($event,$scope)=>$find($event,['actor'=>$actorOld]+$scope)['total'];
    foreach(['dns.submitted','dns.retry','bulk.submitted'] as $event){
        check($oldFind($event,$member)===1&&$oldFind($event,['hostname'=>$names[1]])===1,'exact historical association '.$event);
    }
    check($oldFind('bulk.submitted',$members[0])===1&&$oldFind('bulk.submitted',$cross)===0&&$oldFind('bulk.submitted',[])===2,
        'legacy managed member linked, ambiguous native batch global only');
    check(!$oldFind('dns.submitted',$members[0])&&!$oldFind('dns.retry',$members[0])&&$oldFind('dns.retry',[])===2,
        'same name and ID prefixes cannot misattribute historical events');
    check($oldFind('dns.submitted',['hostname'=>$names[0]])===1&&$oldFind('dns.submitted',['hostname'=>'[redacted]'])===0
        &&$oldFind('dns.submitted',[])===3,'removed operations retain literal name searches without inheriting a replacement domain or indexing redacted text');
    $count=$db->value('SELECT COUNT(*) FROM audit_links');$migrate();
    check($count===$db->value('SELECT COUNT(*) FROM audit_links')&&$allOld===$rows(),'repeated migration is idempotent and preserves every raw audit row');
})();
