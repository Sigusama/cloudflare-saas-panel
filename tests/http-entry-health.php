<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
use Panel\Core\Validator;

// Add one real row to the isolated provider fixture. No live worker runs in preview mode.
(function()use($rawZoneName,$rawZone,$rawFixture,$database,$headers,$rawSyncPath,$rawListPath,$actionAuth,$actionPath,$rawDomainId){
    $name='unused.'.$rawZoneName;
    $record=['id'=>'cleanup-edge','name'=>$name,'type'=>'CNAME','content'=>'edge.other.test','ttl'=>60,'proxied'=>false];
    $sync=function($rows)use($database,$rawSyncPath,$headers){
        $database->run("UPDATE settings SET value=? WHERE name='demo_inventory_json'",[Validator::json($rows)]);
        expectHttp(requestHttp($rawSyncPath,'POST',[],$headers)['status']===200,'HTTP health fixture synchronized');
    };
    $live=$rawFixture;$live[(string)$rawZone]['dns'][]=$record;$sync($live);
    $id=(int)requestHttp('/api/admin/entries','POST',['name'=>'Health '.$rawZoneName,'kind'=>'cname','targets'=>[$name]],$headers)['json']['data']['id'];
    $entries=fn()=>array_column(requestHttp('/api/v1/config','GET',null,$actionAuth,false)['json']['data']['entries'],null,'id');
    $adopted=$database->one('SELECT * FROM domains WHERE id=?',[$rawDomainId]);
    $held=$entries()[$adopted['entry_id']];
    expectHttp($adopted['deleted_at']&&$adopted['cf_hostname_id']&&$held['protected_references']>0
        &&$held['references']===$held['active_references']+$held['protected_references'],'HTTP forgotten cloud hostname is protected separately from current references');
    $conflict=requestHttp('/api/admin/entries/'.$held['id'],'DELETE',[],$headers);
    expectHttp($conflict['status']===409&&$conflict['json']['error']['code']==='config_in_use','HTTP manual entry removal cannot bypass retained cloud resources');
    $archive=$database->insert("INSERT INTO domains(hostname,profile_id,dns_account_id,dns_zone_id,entry_id,origin_id,status,adopted,deleted_at)
        VALUES(?,?,?,?,?,?,'unmanaged',1,UTC_TIMESTAMP())",['former.'.$rawZoneName,$adopted['profile_id'],$adopted['dns_account_id'],$adopted['dns_zone_id'],$id,$adopted['origin_id']]);
    $past=$entries()[$id];
    expectHttp($past['references']===0&&$past['history_references']===1&&$past['protected_references']===0,'HTTP adoption marker alone does not reserve a target');
    $status=fn()=>array_column(requestHttp('/api/v1/config','GET',null,$actionAuth,false)['json']['data']['entries'],'target_status','id')[$id]??null;
    expectHttp($status()==='present','HTTP config labels a synchronized CNAME target');
    $row=requestHttp($rawListPath.'&search='.$name)['json']['data']['items'][0];
    $body=['action'=>'delete','preview'=>true,'records'=>[['id'=>$row['id'],'expected_fingerprint'=>$row['expected_fingerprint']]]];
    $preview=requestHttp($actionPath,'POST',$body,$headers)['json']['data']['items'][0];
    $ref=$preview['reference_details'][0];
    expectHttp($ref['entry_id']===$id&&$ref['removable']&&$preview['status']==='ready','HTTP preview offers the right undeployed entry');
    $body['preview']=false;
    $body['records'][0]+=['expected_references'=>$preview['expected_references'],'remove_entry_ids'=>[$id]];
    $denied=requestHttp($actionPath,'POST',$body,$actionAuth,false);
    expectHttp($denied['json']['data']['items'][0]['error']['code']==='admin_required','domain write token cannot archive configurations');
    $result=requestHttp($actionPath,'POST',$body,$headers);
    $operation=(int)$result['json']['data']['items'][0]['operation_id'];
    $options=json_decode($database->value('SELECT options_json FROM dns_operations WHERE id=?',[$operation]),true);
    expectHttp($result['status']===202&&$options['entry_cleanup'][0]['entry_id']===$id&&$status()==='present','HTTP administrator consent is queued without early archival');
    // Complete the DNS deletion without immediate archival to exercise historical recovery.
    expectHttp(($options['entry_versions'][$id]??null)===$ref['target_version'],'HTTP deletion stores the reviewed target version');
    $database->run("UPDATE dns_operations SET write_planned=1,status='completed' WHERE id=?",[$operation]);
    $sync($rawFixture);
    expectHttp($status()==='missing','HTTP config detects the missing destination');
    $cleanup='/api/admin/accounts/cleanup/';
    $plan=requestHttp($cleanup.'preview','POST',['scope'=>'resources'],$headers)['json']['data'];
    expectHttp((bool)array_filter($plan['items'],fn($r)=>$r['kind']==='invalid_entries'&&$r['id']===$id)&&$status()==='missing','HTTP cleanup previews the invalid entry without removing it');
    $confirm=['preview_token'=>$plan['preview_token'],'confirm'=>true];
    $partial=$rawFixture;
    $partial[(string)$rawZone]['dns'][]=$partial[(string)$rawZone]['dns'][0];
    $database->run("UPDATE settings SET value=? WHERE name='demo_inventory_json'",[Validator::json($partial)]);
    $failed=requestHttp($rawSyncPath,'POST',[],$headers);
    expectHttp($failed['status']===503&&$failed['json']['error']['code']==='dns_page_inconsistent','HTTP rejects inconsistent pages after bounded retries');
    $snapshot=requestHttp($rawListPath,'GET',null,$actionAuth,false)['json']['data']['dns_snapshot'];
    expectHttp($snapshot['loaded']&&$snapshot['cleanup_paused']&&$snapshot['record_count']===count($rawFixture[(string)$rawZone]['dns']),'API exposes hold and keeps the last complete DNS list');
    $blocked=requestHttp($cleanup.'preview','POST',['scope'=>'resources'],$headers)['json']['data'];
    expectHttp(in_array('dns_sync_pending',array_column($blocked['skipped'],'reason'),true)
        &&requestHttp($cleanup.'confirm','POST',$confirm,$headers)['status']===409,'HTTP paused zone invalidates previous confirmation');
    $sync($rawFixture);
    $snapshot=requestHttp($rawListPath,'GET',null,$actionAuth,false)['json']['data']['dns_snapshot'];
    expectHttp(!$snapshot['cleanup_paused']&&$status()==='missing','complete DNS sync restores eligibility');
    $confirm['preview_token']=requestHttp($cleanup.'preview','POST',['scope'=>'resources'],$headers)['json']['data']['preview_token'];
    $sync($live);
    expectHttp(requestHttp($cleanup.'confirm','POST',$confirm,$headers)['status']===409&&$status()==='present','HTTP restored DNS invalidates the cleanup token');
    $sync($rawFixture);
    $p=requestHttp($cleanup.'preview','POST',['scope'=>'resources'],$headers)['json']['data'];
    expectHttp(!in_array($id,array_column(array_filter($p['items'],fn($r)=>$r['kind']==='invalid_entries'),'id'),true)
        &&$status()==='missing','HTTP externally removed DNS cannot reactivate an old receipt');
    $live[(string)$rawZone]['dns'][array_key_last($live[(string)$rawZone]['dns'])]['id']='cleanup-edge-new';
    $sync($live);
    $row=requestHttp($rawListPath.'&search='.$name)['json']['data']['items'][0];
    $body=['action'=>'delete','preview'=>true,'records'=>[['id'=>$row['id'],'expected_fingerprint'=>$row['expected_fingerprint']]]];
    $next=requestHttp($actionPath,'POST',$body,$headers)['json']['data']['items'][0];
    $body['preview']=false;
    $body['records'][0]['expected_references']=$next['expected_references'];
    $newOperation=requestHttp($actionPath,'POST',$body,$headers)['json']['data']['items'][0]['operation_id'];
    expectHttp($newOperation>$operation,'HTTP new deletion produces a fresh receipt');
    $database->run("UPDATE dns_operations SET write_planned=1,status='completed' WHERE id=?",[$newOperation]);
    $sync($rawFixture);
    $confirm['preview_token']=requestHttp($cleanup.'preview','POST',['scope'=>'resources'],$headers)['json']['data']['preview_token'];
    $before=(int)$database->value('SELECT COUNT(*) FROM audit_logs');
    $result=requestHttp($cleanup.'confirm','POST',$confirm,$headers);
    expectHttp($result['status']===200&&$status()===null&&(int)$database->value('SELECT COUNT(*) FROM audit_logs')>=$before+2,'HTTP confirmation archives the local entry and appends audit events');
    expectHttp((int)$database->value("SELECT COUNT(*) FROM domains WHERE id=? AND entry_id=? AND adopted=1 AND deleted_at IS NOT NULL",[$archive,$id])===1
        &&$entries()[$held['id']]['protected_references']>0,'HTTP confirmation preserves historical adoption and unrelated retained hostname');
    $replacement=(int)requestHttp('/api/admin/entries','POST',['name'=>'Health '.$rawZoneName,'kind'=>'cname','targets'=>[$name]],$headers)['json']['data']['id'];
    $entries=requestHttp('/api/v1/config','GET',null,$actionAuth,false)['json']['data']['entries'];
    $current=array_column($entries,null,'id')[$replacement];
    expectHttp($replacement!==$id&&$current['target_status']==='missing'&&$current['target_version']===1,'HTTP new draft has an independent identity at the same target');
    $p=requestHttp($cleanup.'preview','POST',['scope'=>'resources'],$headers)['json']['data'];
    expectHttp(!in_array($replacement,array_column($p['items'],'id'),true)&&
        in_array($replacement,array_column(array_filter($p['skipped'],fn($r)=>$r['reason']==='no_receipt'),'id'),true),
        'HTTP same-name replacement is skipped without matching evidence');
    $path='/api/admin/entries/recheck';
    $hostname='remote-gone.'.$rawZoneName;
    $config=(new \Panel\Services\DomainConfig($database))->capture(['profile_id'=>$adopted['profile_id'],
        'origin_id'=>$adopted['origin_id'],'entry_id'=>$replacement]);
    $cfg=Validator::json($config);
    $domain=$database->insert("INSERT INTO domains(hostname,profile_id,dns_account_id,dns_zone_id,entry_id,origin_id,status,adopted,remote_json,applied_config,deleted_at)
        VALUES(?,?,?,?,?,?,'unmanaged',1,?,?,UTC_TIMESTAMP())",[$hostname,$adopted['profile_id'],$adopted['dns_account_id'],$adopted['dns_zone_id'],
        $replacement,$adopted['origin_id'],Validator::json(['id'=>'http-gone','hostname'=>$hostname]),$cfg]);
    $input=['domain_id'=>$domain];
    expectHttp(requestHttp($path,'GET',null,[],false)['status']===401
        &&requestHttp($path,'GET',null,$actionAuth,false)['status']===403,'recheck discovery requires admin session');
    expectHttp(requestHttp($path.'/preview','POST',$input)['status']===403
        &&requestHttp($path.'/confirm','POST',[],$actionAuth,false)['status']===403,'recheck writes require CSRF and reject API keys');
    $candidates=requestHttp($path)['json']['data']['items'];
    expectHttp(in_array($domain,array_column($candidates,'domain_id'),true)&&!str_contains(Validator::json($candidates),'http-gone'),
        'admin recheck list includes the remote-snapshot-only archive without exposing its payload');
    $read=fn()=>requestHttp($path.'/preview','POST',$input,$headers)['json']['data'];
    $confirm=fn($p)=>requestHttp($path.'/confirm','POST',['preview_token'=>$p['preview_token'],'confirm'=>true],$headers);
    $p=$read();
    $entryState=fn()=>array_column(requestHttp('/api/v1/config')['json']['data']['entries'],null,'id')[$replacement];
    expectHttp($p['demo']&&$p['hostname_id']==='http-gone'&&$entryState()['protected_references']===1,
        'demo preview does not release or contact a provider');
    $swapped=$rawFixture;
    $swapped[$rawZone]['hosts'][]=['id'=>'different-id','hostname'=>$hostname];
    $database->run("UPDATE settings SET value=? WHERE name='demo_inventory_json'",[Validator::json($swapped)]);
    expectHttp($confirm($p)['status']===409&&$entryState()['protected_references']===1,'HTTP same-name replacement blocks confirmation');
    $database->run("UPDATE settings SET value=? WHERE name='demo_inventory_json'",[Validator::json($rawFixture)]);
    $p=$read();
    expectHttp($confirm($p)['status']===200&&$entryState()['history_references']===1&&$entryState()['references']===0,
        'HTTP confirmation downgrades just the past adoption and keeps the entry');
    expectHttp($confirm($p)['status']===409&&$database->value('SELECT applied_config FROM domains WHERE id=?',[$domain])===$cfg
        &&(int)$database->value("SELECT COUNT(*) FROM audit_logs WHERE event='entry.protection_released' AND domain_id=?",[$domain])===1,
        'HTTP recheck preserves snapshots and replay does not duplicate audit events');
    $key='saas_absent_'.$domain;
    $receipt=fn()=>$database->value('SELECT value FROM settings WHERE name=?',[$key]);
    $legacy=$receipt();
    expectHttp($legacy&&requestHttp('/api/admin/entries/'.$replacement,'DELETE',[],$headers)['status']===200
        &&$receipt()===false,'HTTP manual removal makes a final read-only check and retires its receipt');
    // Restore only the old release marker to model a beta.51 installation.
    $database->run('INSERT INTO settings(name,value) VALUES(?,?)',[$key,$legacy]);
    $getSnapshot=fn()=>$database->one('SELECT * FROM domains WHERE id=?',[$domain]);
    $before=$getSnapshot();
    $audits=fn()=>$database->all('SELECT * FROM audit_logs ORDER BY id');
    $original=$audits();
    $inspect=fn()=>requestHttp($cleanup.'preview','POST',['scope'=>'resources'],$headers)['json']['data'];
    $receipts=fn($result)=>array_values(array_filter($result['items'],fn($row)=>$row['kind']==='recheck_receipts'&&$row['id']===$domain));
    $p=$inspect();
    expectHttp(count($receipts($p))===1&&$receipts($p)[0]['name']===$hostname&&$receipt()===$legacy&&$original===$audits()
        &&!str_contains(Validator::json($p),json_decode($legacy,true)['nonce'])&&!str_contains(Validator::json($p),'http-gone'),
        'HTTP retired receipt preview is redacted, local and read-only');
    $grant=['preview_token'=>$p['preview_token'],'confirm'=>true];
    expectHttp(requestHttp($cleanup.'confirm','POST',$grant+['domain_id'=>$domain],$headers)['status']===422
        &&requestHttp($cleanup.'confirm','POST',$grant,$actionAuth,false)['status']===403&&$receipt()===$legacy,
        'HTTP legacy cleanup rejects ID injection and public API credentials');
    $result=requestHttp($cleanup.'confirm','POST',$grant,$headers);
    expectHttp($result['status']===200&&$result['json']['data']['totals']['recheck_receipts']===1
        &&$receipt()===false&&!$receipts($inspect()),'HTTP confirmed legacy cleanup removes only an obsolete receipt');
    $after=$audits();
    expectHttp(requestHttp($cleanup.'confirm','POST',$grant,$headers)['status']===409&&$getSnapshot()===$before
        &&$after===$audits()&&array_slice($after,0,count($original))===$original
        &&array_column(array_slice($after,count($original)),'event')===['local.history_cleaned'],
        'HTTP replay preserves the domain snapshot and adds no duplicate or restoration audit');
})();
