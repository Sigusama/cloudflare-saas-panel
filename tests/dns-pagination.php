<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
use Panel\Core\{AppException,Validator};
use Panel\Jobs\Worker;
use Panel\Services\{AccountCleanup,BulkRecords,EntryHealth,ObservedDns,SaasInventory,ZoneDns,ZoneRecords};

(function()use($db,$cloud,$configs,&$clients,$fakeDiagnostics){
    $db->run("DELETE FROM settings WHERE name='preview_mode'");
    $db->run('UPDATE domains SET next_check_at=NULL');
    $worker=new Worker($db,$cloud,$fakeDiagnostics);
    $cache=new ZoneDns($db);$cleanup=new AccountCleanup($db);$bulk=new BulkRecords($db,$cloud);
    $preview=function()use($cleanup){
        $s=[];$p=$cleanup->previewHistory('user:1',$s,['scope'=>'resources']);
        return [$p,$s];
    };
    $confirm=fn($p,$s)=>$cleanup->confirmHistory('user:1',['confirm'=>true,'preview_token'=>$p['preview_token']],$s);
    $includes=fn($p,$id)=>(bool)array_filter($p['items'],fn($r)=>$r['kind']==='invalid_entries'&&$r['id']===$id);
    $audit=fn()=>$db->all('SELECT * FROM audit_logs ORDER BY id');
    $setup=function($label)use($db,$cloud,&$clients,$configs,$worker,$bulk,$cache){
        $name=$label.'.test';$cf=new FakeCloudflare($label.'-zone',$name);
        $account=$configs->save('accounts',['name'=>$label,'token'=>str_repeat('k',40)],'test');
        $clients[$account]=$cf;$configs->sync($account);
        $zone=(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$account]);
        $edge='edge.'.$name;
        $id=$configs->save('entries',['name'=>$label,'kind'=>'cname','targets'=>[$edge]],'test');
        $record=['id'=>'retired','name'=>$edge,'type'=>'A','content'=>'192.0.2.40','ttl'=>60,'proxied'=>false];
        $cf->records['retired']=$record;$cache->sync($zone,$cloud,'test');
        $request=['action'=>'delete','records'=>[['id'=>'cf:retired','expected_fingerprint'=>ObservedDns::fingerprint([$record])]]];
        $view=$bulk->execute($zone,$request,'user:1')['items'][0];
        $request['records'][0]['expected_references']=$view['expected_references'];$request['preview']=false;
        $op=$bulk->execute($zone,$request,'user:1')['items'][0]['operation_id'];
        tick($worker,$db);$cf->requests=[];
        check(!$cf->records,'created real deletion evidence on fixture '.$label);
        return [$cf,$zone,$id,$account,$op];
    };
    [$cf,$zone,$draft,$account,$op]=$setup('pagination');
    [$other,$otherZone,$otherDraft]=$setup('pagination-other');
    $new=fn($id)=>['id'=>'r-'.$id,'name'=>'n-'.$id.'.pagination.test','type'=>'A','content'=>'192.0.2.40','ttl'=>60];
    $page=fn($rows,$total,$n=1,$pages=1)=>['result'=>$rows,'result_info'=>['page'=>$n,'count'=>count($rows),'total_pages'=>$pages,'total_count'=>$total]];
    $rows=array_map($new,range(1,13));
    $sync=fn()=>$cache->sync($zone,$cloud,'test');
    $before=$audit();$calls=[];
    // Force the snapshot to straddle the receipt on both databases, independent of wall time.
    $clock=time()-5;
    $stamp=static fn(int $offset)=>gmdate('Y-m-d H:i:s',$clock+$offset);
    $setSnapshotTime=fn(int $offset)=>$db->run('UPDATE zone_dns_snapshots SET synced_at=? WHERE zone_ref=?',[$stamp($offset),$zone]);
    $db->run('UPDATE dns_operations SET created_at=? WHERE id=?',[$stamp(0),$op]);
    $setSnapshotTime(-1);
    check(!$includes($preview()[0],$draft),'snapshot one second before deletion cannot authorize entry cleanup');
    $setSnapshotTime(0);
    check($includes($preview()[0],$draft),'matching same-second deletion receipt remains eligible');
    $setSnapshotTime(1);
    [$later,$laterSession]=$preview();
    check($includes($later,$draft),'complete snapshot one second after deletion enables cleanup');
    $setSnapshotTime(-1);
    rejects(fn()=>$confirm($later,$laterSession),409,'older snapshot invalidates an outstanding cleanup preview');
    check(!$db->value('SELECT deleted_at FROM entries WHERE id=?',[$draft])&&$audit()===$before,'rejected cross-second cleanup leaves entries and audits intact');

    // Without a marker, the previous release's cursor remains valid until a new write.
    $db->run('DELETE FROM settings WHERE name=?',[ZoneDns::revisionKey($zone)]);
    $legacySnapshot=$db->one('SELECT records_json,synced_at FROM zone_dns_snapshots WHERE zone_ref=?',[$zone]);
    $legacyRevision=hash('sha256',serialize([$legacySnapshot,false]));
    check($cache->revision($zone)===$legacyRevision,'existing pre-upgrade scan recognizes its unchanged snapshot');

    // Publish identical content twice in a single second. A delayed earlier read
    // must neither overwrite the newer snapshot nor pause it on an old failure.
    $cache->store($zone,$rows);$setSnapshotTime(1);
    check($cache->revision($zone)!==$legacyRevision,'the next snapshot retires the legacy revision');
    $previous=$cache->snapshot($zone);
    $oldRead=$cache->revision($zone);
    $unrelatedRead=$cache->revision($otherZone);
    $cache->store($zone,$rows);$setSnapshotTime(1);
    check($cache->snapshot($zone)===$previous&&$cache->revision($zone)!==$oldRead,
        'identical same-second refresh gets an independent snapshot revision');
    $cache->publishScan($zone,[],$oldRead);
    $cache->pause($zone,'test',$oldRead,1);
    check($cache->snapshot($zone)===$previous&&$cache->revision($otherZone)===$unrelatedRead&&$audit()===$before,
        'late success and failure cannot overwrite or pause a newer identical refresh');
    foreach(['fresh','already stale'] as $state){
        $read=$cache->revision($zone);
        $cache->markStale($zone);
        $cache->publishScan($zone,[],$read);
        check(!$cache->snapshot($zone)['loaded']&&!$includes($preview()[0],$draft),
            'invalidation blocks old scan results and cleanup when the snapshot was '.$state);
    }
    $cache->publishScan($zone,$rows,$cache->revision($zone));
    check($cache->snapshot($zone)['loaded']&&$includes($preview()[0],$draft)&&$audit()===$before,
        'a current full scan restores cleanup without rewriting audit history');

    $cf->dnsPage=function($query)use(&$calls,$page,$rows){
        $calls[]=$query['page'];return $page($rows,count($calls)===1?12:13);
    };
    $result=$sync();
    check($calls===[1,1]&&$result['count']===13&&$result['retries']===1,'13 rows vs total_count 12 retries once from page one');
    $snapshot=$cache->snapshot($zone);
    check(count($snapshot['records'])===13&&!$snapshot['cleanup_paused'],'only the complete retry publishes and resumes cleanup');
    [$old,$session]=$preview();
    check($includes($old,$draft)&&$includes($old,$otherDraft),'both original deletion receipts are eligible before failure');
    $revision=$cache->revision($zone);$calls=[];
    $cf->dnsPage=function($query)use(&$calls,$page,$new,$cache,$zone,$snapshot,$preview,$draft,$includes,$otherDraft){
        $n=$query['page'];$calls[]=$n;
        if(count($calls)===3){
            $now=$cache->snapshot($zone);[$p]=$preview();
            check($now['cleanup_paused']&&$now['records']===$snapshot['records']&&!$includes($p,$draft)&&$includes($p,$otherDraft),'cleanup is already paused during backoff for the affected zone only');
        }
        return $page([$new($n)],$n===1?2:3,$n,2);
    };
    rejects($sync,503,'permanent page drift returns a bounded error');
    check($calls===[1,2,1,2,1,2],'a good first page cannot reset the restart budget');
    check($cache->snapshot($zone)['records']===$snapshot['records']&&$cache->snapshot($zone)['synced_at']===$snapshot['synced_at'],'failed attempts leave snapshot and timestamp unchanged');
    check((new ZoneRecords($db))->records($zone,1,100,'',true)['dns_snapshot']['cleanup_paused'],'zone list exposes persistent cleanup hold');
    $cache->publishScan($zone,[],$revision);
    $cache->store($zone,$snapshot['records']);
    check((new ZoneDns($db))->snapshot($zone)['cleanup_paused'],'an older scan and a targeted refresh cannot lift a hold');
    rejects(fn()=>$confirm($old,$session),409,'old cleanup confirmation is rejected during a hold');
    [$safe,$session]=$preview();
    check(!$includes($safe,$draft)&&$includes($safe,$otherDraft)&&in_array('dns_sync_pending',array_column($safe['skipped'],'reason'),true),'preview explains the hold while preserving unrelated cleanup');
    $confirm($safe,$session);
    $alive=fn($id)=>!$db->value('SELECT deleted_at FROM entries WHERE id=?',[$id]);
    check($alive($draft)&&!$alive($otherDraft),'only the unrelated entry can be archived');
    $cf->dnsPage=null;$sync();
    check(!$cache->snapshot($zone)['cleanup_paused']&&$includes($preview()[0],$draft),'complete refresh restores eligibility with an unchanged receipt');
    $calls=[];$cf->dnsPage=function($q)use(&$calls,$new,$page){
        $n=$q['page'];$calls[]=$n;return $page([$new(count($calls)<=2?'dup':$n)],2,$n,2);
    };
    $sync();
    check($calls===[1,2,1,2]&&array_column($cache->snapshot($zone)['records'],'id')===['r-1','r-2'],'duplicate IDs spanning pages discard the entire old attempt');
    // Discovery spans separate requests. Each call must read at most one page
    // and the counter must survive a fresh SaasInventory instance and a good first page.
    $begin=function()use($db,$cloud,$zone,$account){
        $run=(new SaasInventory($db,$cloud))->begin(['account_ids'=>[$account]],'test')['run'];
        $cursor=$run['cursor'];
        $cursor['zone']=(int)$db->value('SELECT position FROM discovery_zones WHERE run_id=? AND zone_ref=?',[$run['id'],$zone]);
        $db->run('UPDATE discovery_runs SET cursor_json=? WHERE id=?',[Validator::json($cursor),$run['id']]);
        return $run['id'];
    };
    $step=function($id,$advance=false)use($db,$cf,$cloud){
        if($advance){$db->run("UPDATE discovery_runs SET cursor_json=JSON_SET(cursor_json,'$.retry_at',0,'$.retry_at_ms',0) WHERE id=?",[$id]);}
        $calls=count($cf->requests);
        $s=(new SaasInventory($db,$cloud))->step($id,'test');
        check(count($cf->requests)-$calls<=1,'discovery uses at most one request per step');
        return $s['run'];
    };
    $scan=fn($id)=>$db->one('SELECT dns_json,dns_status FROM discovery_zones WHERE run_id=? AND zone_ref=?',[$id,$zone]);
    $id=$begin();$calls=[];$beforeScan=$cache->snapshot($zone);
    $cf->dnsPage=function($q)use(&$calls,$new,$page){
        $n=$q['page'];$calls[]=$n;
        return $page([$new('scan-'.$n)],2,$n===2?1:$n,2);
    };
    for($i=0;$i<3;$i++){
        $step($id,true);$run=$step($id);
        $row=$scan($id);
        check($row['dns_status']===($i===2?'failed':'retry')&&json_decode($row['dns_json'],true)===[],'bad page index clears partial discovery data');
        if($i===0){
            $db->run("UPDATE discovery_runs SET cursor_json=JSON_SET(cursor_json,'$.retry_at_ms',?) WHERE id=?",[(time()+10)*1000,$id]);
            $step($id);
            check($calls===[1,2],'polling before retry_at_ms does not send another request');
        }
    }
    check($run['cursor']['phase']==='fallback'&&$calls===[1,2,1,2,1,2]&&$cache->snapshot($zone)['cleanup_paused']
        &&$beforeScan['records']===$cache->snapshot($zone)['records'],'inventory stops after three passes, retains the prior snapshot and pauses cleanup');
    $id=$begin();$calls=[];
    $cf->dnsPage=function($q)use(&$calls,$new,$page){
        $n=$q['page'];$calls[]=$n;
        return $page([$new('pass-'.count($calls))],2,$n,2);
    };
    $step($id);$step($id);
    check($scan($id)['dns_status']==='completed'&&!$cache->snapshot($zone)['cleanup_paused'],'a successful new inventory unlocks only the fully read zone');
    $id=$begin();$calls=[];
    $cf->dnsPage=function($q)use(&$calls,$new,$page){
        $n=$q['page'];$calls[]=$n;
        $data=$page([$new('generation-'.count($calls))],2,$n,2);
        if(count($calls)===2){$data['result_info']['count']=0;}
        return $data;
    };
    $step($id);$retry=$step($id);$step($id,true);$step($id);
    check($retry['cursor']['page']===1&&$calls===[1,2,1,2]&&array_column($cache->snapshot($zone)['records'],'id')===['r-generation-3','r-generation-4']
        &&!$cache->snapshot($zone)['cleanup_paused'],'successful inventory retry resets page data and releases its hold');
    $rolled=$cache->revision($zone);$cache->pause($zone,'test',$rolled,1);
    $newer=$cache->revision($zone);
    $cache->publishScan($zone,[],$rolled);
    check($newer===$cache->revision($zone)&&$cache->paused($zone),'outdated scans cannot bypass a newer hold');
    $legacy=function($z)use($db){
        return $db->insert("INSERT INTO dns_operations(zone_ref,record_id,hostname,action,actor,before_json,options_json,status,updated_at)
            VALUES(?, 'old-record','old.pagination.test','update','test','[{}]','{}','completed','2024-01-01 00:00:00')",[$z]);
    };
    $sameZone=$legacy($zone);$unrelated=$legacy($otherZone);
    $history=function()use($cleanup){
        $s=[];$plan=$cleanup->previewHistory('user:1',$s,['scope'=>'history','days'=>7]);
        return array_column(array_filter($plan['items'],fn($r)=>$r['kind']==='operations'),'id');
    };
    $ops=$history();
    check(!in_array($sameZone,$ops,true)&&in_array($unrelated,$ops,true),'paused history keeps operation receipts for the affected zone only');
    $cf->dnsPage=null;$sync();
    check(in_array($sameZone,$history(),true),'operation history resumes after complete synchronization');
    $cf->readFailures['/zones/pagination-zone/dns_records']=['times'=>5,'status'=>403];
    rejects($sync,403,'permission failures are never automatically retried');
    check($cf->readFailures['/zones/pagination-zone/dns_records']['times']===4&&$cache->paused($zone),'access failures leave a hold without repeated requests');
    $cf->readFailures=[];
    // A target seen in an inconsistent response could vanish again before the next full pass.
    $calls=[];$cf->dnsPage=function($q)use(&$calls,$page,$new){
        $calls[]=$q['page'];
        return count($calls)===1?$page([array_replace($new('reappears'),['name'=>'edge.pagination.test'])],0):$page([],0,1,0);
    };
    $sync();[$again]=$preview();
    check(!$cache->paused($zone)&&!$includes($again,$draft)&&$alive($draft)
        &&!empty(json_decode($db->value('SELECT options_json FROM dns_operations WHERE id=?',[$op]),true)['entry_receipt_revoked']),
        'a conflicting positive observation cannot revive a receipt when the replacement disappears before recovery');
    foreach(['dns.sync_retry','dns.sync_paused','dns.sync_resumed','entry.receipt_revoked'] as $event){
        check((int)$db->value('SELECT COUNT(*) FROM audit_logs WHERE event=?',[$event])>0,'audit includes '.$event);
    }
    $cf->dnsPage=null;
    $meta=[];
    [$partial]=\Panel\Services\DnsPages::append([],$page([$new('first')],2,1,2),1,$meta);
    foreach([$page([],2,2,2),$page([$new('second')],2,2,3),$page([$new('second')],3,2,2)] as $bad){
        rejects(fn()=>\Panel\Services\DnsPages::append($partial,$bad,2,$meta),503,'reject inconsistent final page metadata');
    }
    check(!array_filter($cf->requests,fn($r)=>$r['method']!=='GET')&&array_slice($audit(),0,count($before))===$before,'retries are read only and prior audit rows are unchanged');
})();
