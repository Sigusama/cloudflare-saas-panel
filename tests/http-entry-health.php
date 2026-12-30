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
})();
