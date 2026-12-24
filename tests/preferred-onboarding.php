<?php
// SPDX-License-Identifier: AGPL-3.0-only
use Panel\Services\{ManagedOrigin,ZoneRecords};

$existingOnly->rejectBusinessCname=true;
$existingOnly->ready=true;
$zoneApi=new ZoneRecords($db);
$preferredInput=['profile_id'=>$existingAdopted['profile_id'],'entry_id'=>$existingAdopted['entry_id'],'dns_mode'=>'preferred'];
$recordsFor=static fn(string $name):array=>array_values(array_filter($existingOnly->records,fn($row)=>$row['name']===$name));
foreach(['-end','a.elsewhere','@','a-',str_repeat('x',64)] as $bad){
    rejects(fn()=>ManagedOrigin::prefix($bad),422,'invalid source label rejected: '.$bad);
}
$directHost='fresh-direct.existing-only.test';
$directInput=$preferredInput+['name'=>'fresh-direct','type'=>'A','source_ip'=>'9.9.9.87','source_prefix'=>'Backend-24'];
$directId=$zoneApi->create($existingOnlyZone,$directInput,'test')['items'][0]['domain_id'];
$stepActions(12);
$freshDomain=$service->detail($directId);
check($freshDomain['status']==='active'&&$freshDomain['dns_mode']==='preferred','new preferred IP works with verified fallback and no dedicated bootstrap CNAME');
check($freshDomain['applied_config']['origin']['hostname']==='backend-24.existing-only.test'&&$recordsFor('backend-24.existing-only.test')[0]['proxied'],'custom origin label uses the SaaS zone and creates a proxied source');
check($recordsFor($directHost)[0]['content']==='dns.existing-only.test','final DNS points to the selected preferred entry');
$customDoc=$transfer->export($existingOnlyZone);
$customDoc['records']=array_values(array_filter($customDoc['records'],fn($r)=>$r['hostname']===$directHost));
check($customDoc['records'][0]['source_prefix']==='backend-24','export retains the custom source name');
check($transfer->import(['document'=>$customDoc,'account_bindings'=>$existingBindings,'preview'=>true],'test')['reused']===1,'reimport matches a custom alias to the existing domain');
$cnameId=$zoneApi->create($existingOnlyZone,$preferredInput+['name'=>'new-alias','type'=>'CNAME','source_hostname'=>'edge.external.test'],'test')['items'][0]['domain_id'];
$stepActions(12);
$cnameDirect=$service->detail($cnameId);
check($cnameDirect['status']==='active'&&str_starts_with($cnameDirect['applied_config']['origin']['hostname'],'src-')&&$recordsFor('new-alias.existing-only.test')[0]['content']==='dns.existing-only.test','direct CNAME origin gets an automatic alias and preferred routing');
check(!$service->configure($directId,['source_ip'=>'9.9.9.87'],'test')['changed'],'editing a source without a prefix preserves the existing custom alias');
rejects(fn()=>$zoneApi->create($existingOnlyZone,[...$directInput,'name'=>'duplicate-alias'],'test'),409,'another domain cannot share a private origin alias');
rejects(fn()=>$zoneApi->create($existingOnlyZone,[...$directInput,'name'=>'recursive','source_prefix'=>'recursive'],'test'),409,'business hostname cannot be its own source');
foreach(['dns_only','proxied'] as $ordinaryMode){
    $label='from-'.str_replace('_','-',$ordinaryMode);
    $name=$label.'.existing-only.test';
    $ordinaryInput=[...$preferredInput,'dns_mode'=>$ordinaryMode,'name'=>$label,'type'=>'CNAME','source_hostname'=>'original.external.test'];
    $ordinaryId=$zoneApi->create($existingOnlyZone,$ordinaryInput,'test')['items'][0]['domain_id'];
    $stepActions(4);
    $original=$recordsFor($name)[0];
    check($original['type']==='CNAME'&&(bool)$original['proxied']===($ordinaryMode==='proxied'),'ordinary CNAME starts in the requested mode');
    $options=['action'=>'set_mode','dns_mode'=>'preferred','source_prefix'=>'origin-'.$label,'records'=>[['id'=>$ordinaryId,'expected_version'=>(int)$service->detail($ordinaryId)['config_version']]]];
    $plan=$actions->execute($existingOnlyZone,$options+['preview'=>true],'test');
    check($plan['summary']['ready']===1&&$recordsFor($name)===[$original],'preview preserves the ordinary CNAME');
    $actions->execute($existingOnlyZone,$options+['preview'=>false],'test');
    check($recordsFor($name)===[$original],'queueing a preferred conversion leaves DNS untouched');
    $stepActions(12);
    $done=$service->detail($ordinaryId);
    check($done['status']==='active'&&$done['dns_mode']==='preferred'&&$recordsFor($name)[0]['content']==='dns.existing-only.test','conflicting '.$ordinaryMode.' CNAME is released before the SaaS POST');
    check($done['applied_config']['origin']['hostname']==='origin-'.$name&&$recordsFor('origin-'.$name)[0]['content']==='original.external.test','mode change uses the selected prefix and retains the real origin');
}
$name='reject-host.existing-only.test';
$existingOnly->records['reject-host']=['id'=>'reject-host','name'=>$name,'type'=>'CNAME','content'=>'preserve.external.test','proxied'=>true,'ttl'=>1,'comment'=>'retain metadata','tags'=>['env:demo']];
$existingOnly->records['unrelated-txt']=['id'=>'unrelated-txt','name'=>$name,'type'=>'TXT','content'=>'keep','ttl'=>600];
$actionCache->sync($existingOnlyZone,$cloud,'test');
$collision=$actions->execute($existingOnlyZone,[...$preferredOptions,'source_prefix'=>'backend-24','records'=>[$rawRef('reject-host')]],'test');
check($collision['summary']['ready']===0&&isset($existingOnly->records['reject-host']),'raw DNS preview detects a reserved source name');
$rawPlan=$actions->execute($existingOnlyZone,[...$preferredOptions,'source_prefix'=>'rejection-origin','records'=>[$rawRef('reject-host')]],'test');
check($rawPlan['summary']['ready']===1&&isset($existingOnly->records['reject-host']),'raw CNAME conversion preview preserves original record');
$existingOnly->rejectHostname=true;
$actions->execute($existingOnlyZone,[...$preferredOptions,'source_prefix'=>'rejection-origin','preview'=>false,'records'=>[$rawPlan['items'][0]]],'test');
$stepActions(12);
$existingOnly->rejectHostname=false;
$restored=array_values(array_filter($recordsFor($name),fn($r)=>$r['type']==='CNAME'));
check(count($restored)===1&&$restored[0]['id']!=='reject-host'&&$restored[0]['content']==='preserve.external.test'&&$restored[0]['proxied']&&$restored[0]['comment']==='retain metadata'&&$restored[0]['tags']===['env:demo'],'rejected hostname restores the released CNAME, proxy flag and metadata');
check($existingOnly->records['unrelated-txt']['content']==='keep','unrelated TXT survives a rejected CNAME conversion');
$retryHost='retry-origin.existing-only.test';
$existingOnly->records['retry-original']=['id'=>'retry-original','name'=>$retryHost,'type'=>'CNAME','content'=>'retry.external.test','proxied'=>false,'ttl'=>600];
$actionCache->sync($existingOnlyZone,$cloud,'test');
$retryPlan=$actions->execute($existingOnlyZone,[...$preferredOptions,'source_prefix'=>'retry-alias','records'=>[$rawRef('retry-original')]],'test');
$retryJob=$actions->execute($existingOnlyZone,[...$preferredOptions,'source_prefix'=>'retry-alias','preview'=>false,'records'=>[$retryPlan['items'][0]]],'test')['items'][0];
$existingOnly->failNextHostname=true;
for($n=0;$n<16&&$existingOnly->failNextHostname;$n++){$stepActions();}
check(!$existingOnly->failNextHostname&&$recordsFor($retryHost)[0]['content']==='retry.external.test'&&$recordsFor($retryHost)[0]['ttl']===600,'temporary error restores a DNS-only CNAME before retrying');
$finishAction($retryJob['operation_id']);
check($recordsFor($retryHost)[0]['content']==='dns.existing-only.test'&&$recordsFor('retry-alias.existing-only.test')[0]['content']==='retry.external.test','retry accepts the restored record ID and completes the raw CNAME conversion');
$beforeRename=$recordsFor($directHost);
$rename=$service->configure($directId,['source_prefix'=>'renamed-origin','expected_version'=>(int)$freshDomain['config_version']],'test');
$stepActions(12);
check($rename['changed']&&$service->detail($directId)['applied_config']['origin']['hostname']==='renamed-origin.existing-only.test'
    &&$recordsFor('renamed-origin.existing-only.test')[0]['content']==='9.9.9.87'&&$recordsFor($directHost)===$beforeRename,'prefix-only edit retains the origin IP and the live visitor CNAME');
rejects(fn()=>$actions->execute($existingOnlyZone,[...$preferredOptions,'source_prefix'=>'shared','records'=>[['id'=>$directId,'expected_version'=>2],['id'=>$cnameId,'expected_version'=>1]]],'test'),422,'bulk requests cannot reuse one origin label across different hosts');
$replaceHost='new-replacement.existing-only.test';
$existingOnly->records['replace-original']=['id'=>'replace-original','name'=>$replaceHost,'type'=>'CNAME','content'=>'previous.external.test','proxied'=>true,'ttl'=>1];
$replaceId=$zoneApi->create($existingOnlyZone,[...$directInput,'name'=>'new-replacement','source_prefix'=>'replacement-alias','replace_existing'=>true],'test')['items'][0]['domain_id'];
$stepActions(12);
check($service->detail($replaceId)['status']==='active'&&$recordsFor($replaceHost)[0]['content']==='dns.existing-only.test'&&!isset($existingOnly->records['replace-original']),'explicit replacement on direct onboarding removes the conflicting proxied alias before creating the hostname');
$staleHost='stale-source.existing-only.test';
$existingOnly->records['stale-original']=['id'=>'stale-original','name'=>$staleHost,'type'=>'CNAME','content'=>'first.external.test','proxied'=>false,'ttl'=>600];
$staleId=$zoneApi->create($existingOnlyZone,[...$directInput,'name'=>'stale-source','source_prefix'=>'stale-alias','replace_existing'=>true],'test')['items'][0]['domain_id'];
$stepActions();
check($db->value("SELECT stage FROM jobs WHERE domain_id=?",[$staleId])==='hostname','fresh preferred replacement saves its DNS snapshot before release');
$existingOnly->records['stale-original']['tags']=['env:changed'];
$stepActions(3);
check($existingOnly->records['stale-original']['tags']===['env:changed']&&!$service->detail($staleId)['cf_hostname_id'],'external DNS changes stop release and SaaS creation');
$existingOnly->rejectBusinessCname=false;
