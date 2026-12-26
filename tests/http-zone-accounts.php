<?php
// SPDX-License-Identifier: AGPL-3.0-only
$zoneAccountToken=requestHttp('/api/admin/tokens','POST',['name'=>'DNS account filter checks','scopes'=>['domains:read']],$headers)['json']['data'];
$issuedKeys[]=$zoneAccountToken['id'];$zoneAccountReadAuth=['Authorization: Bearer '.$zoneAccountToken['key']];
$accountFixture=requestHttp('/api/admin/accounts','POST',['name'=>'DNS account selection fixture','token'=>bin2hex(random_bytes(20))],$headers);
$accountFixtureId=(int)$accountFixture['json']['data']['id'];
$otherZone=$database->insert("INSERT INTO zones(account_id,cf_id,name,status) VALUES(?,?,?,'active')",[$accountFixtureId,'http-other-account-'.bin2hex(random_bytes(6)),'other-account.test']);
$allAccountDomains=requestHttp('/api/v1/zones','GET',null,$zoneAccountReadAuth,false);
expectHttp($allAccountDomains['status']===200&&(bool)array_filter($allAccountDomains['json']['data']['items'],fn($zone)=>(int)$zone['id']===$otherZone)&&(bool)array_filter($allAccountDomains['json']['data']['items'],fn($zone)=>(int)$zone['id']===$zoneId),'HTTP default domain chooser includes domains from all account sources');
$filteredDomains=requestHttp('/api/v1/zones?account_id='.$accountFixtureId,'GET',null,$zoneAccountReadAuth,false);
expectHttp($filteredDomains['status']===200&&count($filteredDomains['json']['data']['items'])===1&&(int)$filteredDomains['json']['data']['items'][0]['id']===$otherZone,'HTTP API filters main domains by the requested account');
$originalAccountDomains=requestHttp('/api/v1/zones?account_id='.$accountId,'GET',null,$zoneAccountReadAuth,false);
expectHttp($originalAccountDomains['status']===200&&!array_filter($originalAccountDomains['json']['data']['items'],fn($zone)=>(int)$zone['account_id']!==$accountId),'HTTP account selection does not leak the other account into results');
expectHttp(requestHttp('/api/v1/zones?account_id=999999999','GET',null,$zoneAccountReadAuth,false)['json']['data']['items']===[],'HTTP unknown account filter stays empty');
foreach(['0','abc','1.5','%5B1%5D'] as $badAccount){expectHttp(requestHttp('/api/v1/zones?account_id='.$badAccount,'GET',null,$zoneAccountReadAuth,false)['status']===422,'HTTP invalid account filter rejected: '.$badAccount);}
expectHttp(requestHttp('/api/v1/zones?account_id%5B%5D=1','GET',null,$zoneAccountReadAuth,false)['status']===422,'HTTP account filter rejects array-shaped query input');
$removeAccountPath='/api/admin/accounts/'.$accountFixtureId;
$database->run("INSERT INTO zone_dns_snapshots(zone_ref,records_json) VALUES(?,?)",[$otherZone,'[{"id":"fixture"}]']);
$beforeOriginal=$database->one('SELECT * FROM zones WHERE id=?',[$zoneId]);
expectHttp(requestHttp($removeAccountPath,'DELETE',[],$zoneAccountReadAuth,false)['status']===403,'public API cannot remove local accounts');
$deleteResult=requestHttp($removeAccountPath,'DELETE',[],$headers);
$cleared=$deleteResult['json']['data']['cleanup']??[];
expectHttp($deleteResult['status']===200&&$cleared['zones']===1&&$cleared['dns_snapshots']===1&&$cleared['dns_records']===1,'HTTP account removal reports actual local DNS cleanup');
expectHttp(!$database->one('SELECT * FROM zones WHERE id=?',[$otherZone])&&!$database->one('SELECT * FROM zone_dns_snapshots WHERE zone_ref=?',[$otherZone])&&$beforeOriginal===$database->one('SELECT * FROM zones WHERE id=?',[$zoneId]),'HTTP removal cleans only the selected account');
expectHttp(requestHttp($removeAccountPath,'DELETE',[],$headers)['status']===404,'repeated HTTP deletion returns 404');
expectHttp(requestHttp('/api/v1/zones?account_id='.$accountFixtureId,'GET',null,$zoneAccountReadAuth,false)['json']['data']['items']===[],'HTTP deleted account has no selectable domains');
$history='/api/admin/accounts/cleanup/';
$former=$database->insert("INSERT INTO accounts(name,active,token_encrypted,deleted_at) VALUES('Legacy HTTP',0,'',UTC_TIMESTAMP())");
$formerZone=$database->insert("INSERT INTO zones(account_id,cf_id,name,status) VALUES(?,?,?,'active')",[$former,'http-zone-fixture','customer.test']);
$database->run('INSERT INTO zone_dns_snapshots(zone_ref,records_json) VALUES(?,?)',[$formerZone,'[{"id":"hidden-snapshot"}]']);
$auditStart=(int)$database->value('SELECT COUNT(*) FROM audit_logs');
foreach(['preview','confirm'] as $action){
    expectHttp(requestHttp($history.$action,'POST',[],$writeAuth,false)['status']===403,'API keys cannot run administrator cleanup '.$action);
    expectHttp(requestHttp($history.$action,'POST',[])['status']===403,'historical cleanup requires CSRF for '.$action);
}
$direct=requestHttp($history.'confirm','POST',['confirm'=>true,'preview_token'=>str_repeat('0',48)],$headers);
expectHttp($direct['status']===409&&$direct['json']['error']['code']==='cleanup_preview_expired','confirmation without a session preview is rejected');
$preview=requestHttp($history.'preview','POST',[],$headers);
$plan=$preview['json']['data'];
expectHttp($preview['status']===200&&array_column($plan['items'],'id')===[$former]&&$plan['totals']['dns_records']===1&&!str_contains($preview['text'],'hidden-snapshot')&&!str_contains($preview['text'],'token_encrypted'),'administrator sees safe, scoped preview counts');
expectHttp($auditStart===(int)$database->value('SELECT COUNT(*) FROM audit_logs')&&$database->value('SELECT zone_ref FROM zone_dns_snapshots WHERE zone_ref=?',[$formerZone]),'preview does not modify stored data or write audit events');
$confirm=['confirm'=>true,'preview_token'=>$plan['preview_token']];
expectHttp(requestHttp($history.'confirm','POST',$confirm+['account_ids'=>[$accountId]],$headers)['status']===422,'history endpoint refuses client-selected account IDs');
$database->run('UPDATE zone_dns_snapshots SET records_json=? WHERE zone_ref=?',['[{"id":"changed-snapshot"}]',$formerZone]);
expectHttp(requestHttp($history.'confirm','POST',$confirm,$headers)['status']===409&&$database->value('SELECT id FROM zones WHERE id=?',[$formerZone]),'changed history requires fresh confirmation');
$confirm['preview_token']=requestHttp($history.'preview','POST',[],$headers)['json']['data']['preview_token'];
$done=requestHttp($history.'confirm','POST',$confirm,$headers);
expectHttp($done['status']===200&&$done['json']['data']['cleaned']&&!$database->value('SELECT id FROM zones WHERE id=?',[$formerZone])&&$beforeOriginal===$database->one('SELECT * FROM zones WHERE id=?',[$zoneId]),'historical cleanup keeps the current account even with an identical Cloudflare zone ID');
expectHttp(requestHttp($history.'confirm','POST',$confirm,$headers)['status']===409,'cleanup cannot be replayed');
expectHttp(requestHttp($history.'preview','POST',[],$headers)['json']['data']['preview_token']===null,'empty preview has no confirmation capability');
expectHttp((int)$database->value('SELECT COUNT(*) FROM audit_logs')===$auditStart+1&&$database->value("SELECT event FROM audit_logs ORDER BY id DESC LIMIT 1")==='account.history_cleaned','confirmed history cleanup appends a single audit event');
requestHttp('/api/admin/tokens/'.$zoneAccountToken['id'].'/revoke','POST',[],$headers);
