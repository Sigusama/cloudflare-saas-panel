<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
use Panel\Core\Validator;

// Add one real row to the isolated provider fixture. No live worker runs in preview mode.
(function()use($rawZoneName,$rawZone,$rawFixture,$database,$headers,$rawSyncPath,$rawListPath,$actionAuth,$actionPath){
    $name='unused.'.$rawZoneName;
    $record=['id'=>'cleanup-edge','name'=>$name,'type'=>'CNAME','content'=>'edge.other.test','ttl'=>60,'proxied'=>false];
    $sync=function($rows)use($database,$rawSyncPath,$headers){
        $database->run("UPDATE settings SET value=? WHERE name='demo_inventory_json'",[Validator::json($rows)]);
        expectHttp(requestHttp($rawSyncPath,'POST',[],$headers)['status']===200,'HTTP health fixture synchronized');
    };
    $live=$rawFixture;$live[(string)$rawZone]['dns'][]=$record;$sync($live);
    $id=(int)requestHttp('/api/admin/entries','POST',['name'=>'Health '.$rawZoneName,'kind'=>'cname','targets'=>[$name]],$headers)['json']['data']['id'];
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
    // Simulate a pre-upgrade completed operation to exercise historical recovery.
    $database->run("UPDATE dns_operations SET write_planned=1,status='completed',options_json='{}' WHERE id=?",[$operation]);
    $sync($rawFixture);
    expectHttp($status()==='missing','HTTP config detects the missing destination');
    $cleanup='/api/admin/accounts/cleanup/';
    $plan=requestHttp($cleanup.'preview','POST',['scope'=>'resources'],$headers)['json']['data'];
    expectHttp((bool)array_filter($plan['items'],fn($r)=>$r['kind']==='invalid_entries'&&$r['id']===$id)&&$status()==='missing','HTTP cleanup previews the invalid entry without removing it');
    $confirm=['preview_token'=>$plan['preview_token'],'confirm'=>true];
    $sync($live);
    expectHttp(requestHttp($cleanup.'confirm','POST',$confirm,$headers)['status']===409&&$status()==='present','HTTP restored DNS invalidates the cleanup token');
    $sync($rawFixture);
    $confirm['preview_token']=requestHttp($cleanup.'preview','POST',['scope'=>'resources'],$headers)['json']['data']['preview_token'];
    $before=(int)$database->value('SELECT COUNT(*) FROM audit_logs');
    $result=requestHttp($cleanup.'confirm','POST',$confirm,$headers);
    expectHttp($result['status']===200&&$status()===null&&(int)$database->value('SELECT COUNT(*) FROM audit_logs')>=$before+2,'HTTP confirmation archives the local entry and appends audit events');
})();
