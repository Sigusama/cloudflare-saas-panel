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
requestHttp('/api/admin/tokens/'.$zoneAccountToken['id'].'/revoke','POST',[],$headers);
