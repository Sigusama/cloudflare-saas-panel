<?php
// SPDX-License-Identifier: AGPL-3.0-only
use Panel\Services\{SaasInventory,SaasProvision};

$db->run('UPDATE domains SET next_check_at=NULL');
$notice='This certificate pack has reached expiration and has been removed from the Cloudflare network. It has been replaced with one or more certificate packs which cover some or all of the SANs on the original pack.';
$tls=['min_tls_version'=>'1.2','early_hints'=>'on','http2'=>'off','ciphers'=>['TLS_AES_128_GCM_SHA256']];
$certNames=['old-order','timed-out','replaced-live','changed-entry','no-method','old-import','stuck-order','recovered-before-import','lost-txt','wrong-txt','undo-import'];
foreach($certNames as $name){
    $putHost($name,'custom.existing-saas.test');
    $putRecord($inventoryBusiness,'business-'.$name,$name.'.existing-business.test','CNAME','cn.existing-entry.test');
    $inventorySaas->hostnames['existing-'.$name]['ssl']=[
        'status'=>$name==='old-order'?'expired':'validation_timed_out','method'=>'txt','type'=>'dv',
        'settings'=>$tls,'private_key'=>'never-show','validation_records'=>[['txt_name'=>'_acme-challenge.'.$name.'.existing-business.test','txt_value'=>'expired-token']]
    ];
}
$inventorySaas->hostnames['existing-old-order']['ssl']['validation_errors']=[['message'=>$notice]];
unset($inventorySaas->hostnames['existing-no-method']['ssl']['method']);
$inventorySaas->hostnames['existing-timed-out']['ssl']['settings']=[];
$inventorySaas->hostnames['existing-timed-out']['status']='pending';
$inventorySaas->hostnames['existing-old-order']['custom_origin_sni']='backend.source.test';
$putRecord($inventoryBusiness,'unrelated-challenge','_acme-challenge.old-order.existing-business.test','TXT','other-validation');
$putRecord($inventoryBusiness,'existing-challenge','_acme-challenge.timed-out.existing-business.test','TXT','reuse-this');
$originalBusiness=$inventoryBusiness->records;$originalAliases=$inventoryEntry->records;$originalSources=$inventorySaas->records;
$previousWrites=$writeCount();
$certRun=$completeInventory($inventory,$inventory->begin(['account_ids'=>[$inventorySaasId]],'test'))['run']['id'];
$adoptCertificate=function(string $name,bool $preview=false)use($certRun,$getItem,$adopter):array{
    $item=$getItem($name,$certRun);
    $route=array_values(array_filter($item['routes'],fn($r)=>($r['entry']['hostname']??'')==='cn.existing-entry.test'))[0];
    return $adopter->adopt($certRun,['key'=>$item['key'],'route_id'=>$route['id'],'confirm_preferred'=>true,'preview'=>$preview],'test');
};
check(SaasProvision::retryReason(['ssl'=>['status'=>'pending_validation','validation_errors'=>[['message'=>$notice]]]])==='expired','expiration notice identifies a replaced pack without relying on one status code');
check(SaasProvision::retryReason(['ssl'=>['status'=>'验证已超时(TXT)']])==='validation_timed_out','localized validation timeout is recognized');
check(SaasProvision::retryReason(['ssl'=>['status'=>'active','validation_errors'=>[['message'=>$notice]]]])===null,'old expiration notice cannot refresh an active certificate');
check(SaasProvision::retryReason(['ssl'=>['status'=>'validation_timed_out','method'=>'http']])===null,'unrelated HTTP timeout is not treated as a TXT timeout');
foreach(['old-order'=>'expired','timed-out'=>'validation_timed_out'] as $name=>$reason){
    $item=$getItem($name,$certRun);
    check($item['remote']['ssl']['retry_reason']===$reason&&!str_contains(json_encode($item),'never-show')&&!str_contains(json_encode($item),'expired-token'),'inventory exposes only the retry reason for '.$name);
    $preview=$adoptCertificate($name,true);
    check($preview['validation_retry']===$reason&&!$db->value('SELECT id FROM domains WHERE hostname=?',[$item['hostname']])&&$previousWrites===$writeCount(),'preview describes validation without committing or writing DNS for '.$name);
    $adoption=$adoptCertificate($name);$domainId=$adoption['domain_id'];$remoteId='existing-'.$name;
    check($adoption['validation_retry']===$reason&&$service->detail($domainId)['jobs'][0]['stage']==='refresh_ssl'&&$previousWrites===$writeCount(),'confirmation queues a separate recheck for '.$name);
    if($name==='timed-out'){$inventorySaas->losePatchResponse=true;}
    tick($inventoryWorker,$db);
    $refresh=end($inventorySaas->validationRefreshes);
    $sslBody=$refresh['body']['ssl'];
    check($refresh['id']===$remoteId&&array_keys($refresh['body'])===['ssl']&&array_keys($sslBody)===['method','type','settings']&&$sslBody['type']==='dv'&&$sslBody['method']==='txt'
        &&is_object($sslBody['settings'])&&(array)$sslBody['settings']===($name==='old-order'?$tls:[]),'PATCH preserves SSL settings and never sends origin, metadata or secrets for '.$name);
    check($writeCount()===$previousWrites+1&&$inventoryBusiness->records===$originalBusiness,'the expired TXT value is never published');
    $host=&$inventorySaas->hostnames[$remoteId];
    $host['ssl']['validation_records']=[['txt_name'=>'_acme-challenge.'.$host['hostname'],'txt_value'=>$name==='old-order'?'new-token':'reuse-this']];
    if($name==='timed-out'){$host['ownership_verification']=['name'=>'_cf-custom-hostname.'.$host['hostname'],'type'=>'txt','value'=>'owner-token'];}
    tick($inventoryWorker,$db,2);
    $pending=$service->detail($domainId);
    check($pending['status']==='waiting'&&count($pending['verification_records'])===($name==='old-order'?1:2)&&$writeCount()===$previousWrites+2,'polling writes only the missing current TXT and never repeats an accepted PATCH for '.$name);
    $host['status']='active';$host['ssl']['status']='active';
    tick($inventoryWorker,$db);
    $done=$service->detail($domainId);
    check($done['status']==='active'&&$done['jobs'][0]['status']==='completed'&&$done['cleanup_status']==='completed'&&(int)$done['adopted']===1&&!(int)$done['hostname_created']&&$done['cf_hostname_id']===$remoteId,'revalidation keeps external hostname ownership for '.$name);
    check($inventoryBusiness->records===$originalBusiness&&$inventoryEntry->records===$originalAliases&&$inventorySaas->records===$originalSources&&$writeCount()===$previousWrites+3,'only the panel-created token is removed; original preferred route, source and TXT remain identical for '.$name);
    check(!str_contains($done['remote_json'],'never-show')&&!str_contains($done['remote_json'],'new-token'),'fresh SSL response stays out of the imported hostname snapshot');
    $previousWrites=$writeCount();$again=$adoptCertificate($name);
    check($again['reused']&&!$again['job_id']&&$writeCount()===$previousWrites,'repeated import does not restart a healthy certificate');
    unset($host);
}
$inventorySaas->hostnames['existing-recovered-before-import']['ssl']['status']='active';
$restoredBefore=$adoptCertificate('recovered-before-import');tick($inventoryWorker,$db);
check(!isset($restoredBefore['validation_retry'])&&$writeCount()===$previousWrites,'confirmation uses the current active certificate instead of the old scan');
$nowActive=$adoptCertificate('replaced-live');
$inventorySaas->hostnames['existing-replaced-live']['ssl']['status']='active';tick($inventoryWorker,$db);
check($service->detail($nowActive['domain_id'])['status']==='active'&&$writeCount()===$previousWrites,'a replacement that went live before execution skips PATCH and TXT');
$drift=$adoptCertificate('changed-entry');
$inventoryEntry->records['pool-a']['ttl']=600;tick($inventoryWorker,$db);$inventoryEntry->records=$originalAliases;
check($service->detail($drift['domain_id'])['status']==='needs_attention'&&$writeCount()===$previousWrites,'entry drift before the worker prevents all automatic validation writes');
$unsupported=$adoptCertificate('no-method');tick($inventoryWorker,$db);
check($service->detail($unsupported['domain_id'])['status']==='needs_attention'&&$writeCount()===$previousWrites,'missing original SSL method is never guessed');
$oldImport=$adoptCertificate('old-import');
$db->run("UPDATE jobs SET kind='inspect',stage='inspect',status='needs_attention' WHERE id=?",[$oldImport['job_id']]);
$service->action($oldImport['domain_id'],'retry','test');tick($inventoryWorker,$db);
check($writeCount()===$previousWrites+1&&$service->detail($oldImport['domain_id'])['jobs'][0]['stage']==='verify_ssl','manual retry can resume an older blocked import');
$inventorySaas->hostnames['existing-old-import']['ssl']['status']='active';tick($inventoryWorker,$db);
$db->run('UPDATE domains SET next_check_at=UTC_TIMESTAMP() WHERE id=?',[$oldImport['domain_id']]);
$inventorySaas->hostnames['existing-old-import']['ssl']['status']='expired';tick($inventoryWorker,$db);
check($writeCount()===$previousWrites+1&&$service->detail($oldImport['domain_id'])['jobs'][0]['kind']==='inspect','periodic inspection after successful recovery remains read-only');
$stuck=$adoptCertificate('stuck-order');tick($inventoryWorker,$db);
$inventorySaas->hostnames['existing-stuck-order']['ssl']['status']='validation_timed_out';
tick($inventoryWorker,$db,10);
check($writeCount()===$previousWrites+2&&$service->detail($stuck['domain_id'])['status']==='needs_attention','persistent expired orders have bounded polling and no repeated refresh loop');
$lostToken=$adoptCertificate('lost-txt');tick($inventoryWorker,$db);
$inventorySaas->hostnames['existing-lost-txt']['ssl']['validation_records']=[['txt_name'=>'_acme-challenge.lost-txt.existing-business.test','txt_value'=>'last-token']];
$inventoryBusiness->loseCreateResponse=true;tick($inventoryWorker,$db);
check(count($inventoryBusiness->records)===count($originalBusiness)+1,'simulated DNS network failure occurs after the TXT record was actually created');
$inventorySaas->hostnames['existing-lost-txt']['ssl']['status']='active';tick($inventoryWorker,$db);
check($inventoryBusiness->records===$originalBusiness&&$service->detail($lostToken['domain_id'])['status']==='active','lost TXT response followed by active status still cleans up the panel-created token');
$wrongToken=$adoptCertificate('wrong-txt');tick($inventoryWorker,$db);
$inventorySaas->hostnames['existing-wrong-txt']['ssl']['validation_records']=[['txt_name'=>'_acme-challenge.unrelated.existing-business.test','txt_value'=>'unexpected-token']];
tick($inventoryWorker,$db);
check($inventoryBusiness->records===$originalBusiness&&$service->detail($wrongToken['domain_id'])['status']==='needs_attention','a validation token for another hostname cannot change its DNS');
$undoImport=$adoptCertificate('undo-import');tick($inventoryWorker,$db);
$undoId=(int)$undoImport['domain_id'];
$inventorySaas->hostnames['existing-undo-import']['ssl']['validation_records']=[['txt_name'=>'_acme-challenge.undo-import.existing-business.test','txt_value'=>'fresh-txt']];
tick($inventoryWorker,$db);
check(count($inventoryBusiness->records)===count($originalBusiness)+1,'failed adoption fixture has a temporary verification TXT');
$ctx=\Panel\Services\JobPolicy::context($service->detail($undoId)['jobs'][0]);
$ctx['validation_deadline']=time()-1;
$db->run('UPDATE jobs SET context_json=? WHERE id=?',[json_encode($ctx),$undoImport['job_id']]);
tick($inventoryWorker,$db);
check((int)$service->detail($undoId)['recovery']['cleanup_job_id']===(int)$undoImport['job_id'],'expired import exposes scoped cleanup');
rejects(fn()=>$adoptCertificate('undo-import'),409,'a failed import cannot report a successful duplicate adoption');
$hosts=$inventorySaas->hostnames;$writesBeforeCleanup=$writeCount();
$service->remove($undoId,['mode'=>'delete_records'],'test');tick($inventoryWorker,$db);
check($service->detail($undoId)['deleted_at']&&$writeCount()===$writesBeforeCleanup+1&&$inventoryBusiness->records===$originalBusiness&&$inventorySaas->hostnames===$hosts&&$inventoryEntry->records===$originalAliases&&$inventorySaas->records===$originalSources,'failed adoption deletion only removes its new TXT and leaves all existing cloud resources untouched');
$inventorySaas->hostnames['existing-undo-import']['ssl']['status']='active';
$archived=$service->detail($undoId);
$ordinaryCreate=$service->create(['hostnames'=>[$archived['hostname']],'profile_id'=>$archived['profile_id'],'entry_id'=>$archived['entry_id'],'origin_id'=>$archived['origin_id'],'dns_account_id'=>$archived['dns_account_id']],'test');
check(isset($ordinaryCreate['items'][0]['error'])&&$service->detail($undoId)['deleted_at'],'regular create cannot replace an archived external hostname');
$adoptCertificate('undo-import',true);
check($service->detail($undoId)['deleted_at']&&$writeCount()===$writesBeforeCleanup+1,'previewing a cleaned import leaves it archived');
$againImport=$adoptCertificate('undo-import');tick($inventoryWorker,$db);
check((int)$againImport['domain_id']===$undoId&&$againImport['job_id']>$undoImport['job_id']&&$service->detail($undoId)['status']==='active'&&$writeCount()===$writesBeforeCleanup+1,'confirmed re-adoption of the same cleaned external hostname is read-only when active');
