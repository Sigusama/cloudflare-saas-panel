<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Core\{Config,Database,Validator};
use Panel\Services\{AccountCleanup,ZoneDns};

(function(Database $db):void {
    $service=new AccountCleanup($db);
    $session=[];
    $preview=function()use(&$session,$service){return $service->previewHistory('user:1',$session);};
    $confirm=function(array $body)use(&$session,$service){return $service->confirmHistory('user:1',$body,$session);};
    $body=fn($plan)=>['confirm'=>true,'preview_token'=>$plan['preview_token']];
    $add=function(string $label,bool $deleted=true,int $active=0)use($db):int{
        $id=$db->insert('INSERT INTO accounts(name,active,token_encrypted) VALUES(?,?,?)',[$label,$active,'fixture-credential']);
        if($deleted){$db->run("UPDATE accounts SET deleted_at='2026-01-10 00:00:00',token_encrypted='' WHERE id=?",[$id]);}
        return $id;
    };
    $zone=fn($account,$name)=>$db->insert("INSERT INTO zones(account_id,cf_id,name,status) VALUES(?,?,?,'active')",[$account,'cf-'.$name,$name]);
    $cache=new ZoneDns($db);
    $record=['id'=>'legacy-id','name'=>'app.history.test','type'=>'A','content'=>'1.1.1.1','proxied'=>false,'ttl'=>120];
    $original=$add('Same label',false,1);
    $disabled=$add('Paused',false);
    $originalZone=$zone($original,'history.test');
    $disabledZone=$zone($disabled,'disabled.test');
    $cache->store($originalZone,[$record]);
    $cache->store($disabledZone,[$record]);
    $legacy=$add('Same label');
    $oldZone=$zone($legacy,'history.test');
    $cache->store($oldZone,[$record]);
    $history=$add('Old profile');
    $historicZone=$zone($history,'historic.test');
    $cache->store($historicZone,[$record]);
    $blocked=$add('Unfinished task');
    $pendingZone=$zone($blocked,'pending.test');
    $cache->store($pendingZone,[$record]);
    $invalid=$add('Active flag',true,1);
    $profileOwner=$add('Referenced');
    $hop=$add('CNAME hop');
    $hopZone=$zone($hop,'hop.test');
    $cache->store($hopZone,[$record]);
    $db->run("INSERT INTO domains(hostname,profile_id,dns_account_id,dns_zone_id,entry_id,origin_id,status,applied_config)
        SELECT 'protected.history.test',profile_id,dns_account_id,dns_zone_id,entry_id,origin_id,'active',?
        FROM domains WHERE deleted_at IS NULL ORDER BY id LIMIT 1",[Validator::json(['observed_dns'=>[['account_id'=>$hop,'zone_id'=>'cf-hop.test']]])]);
    $ambiguous=$add('Inconsistent legacy scan');
    $badRun=$db->insert("INSERT INTO discovery_runs(state,cursor_json) VALUES('completed','{}')");
    $db->run("INSERT INTO discovery_zones(run_id,position,zone_ref,account_id,account_name,zone_id,zone_name,dns_json,hostnames_json,errors_json)
        VALUES(?,0,?,?,'inconsistent','cf-history.test','history.test','[]','[]','{}')",[$badRun,$originalZone,$ambiguous]);
    $db->run("INSERT INTO profiles(name,account_id,zone_id,zone_name,cname_target,fallback_origin,active,deleted_at)
        VALUES('Archived',?,'old','historic.test','','origin.historic.test',0,UTC_TIMESTAMP()),('Active',?,'current','live.test','','origin.live.test',1,NULL)",[$history,$profileOwner]);
    $db->run("INSERT INTO dns_operations(zone_ref,record_id,hostname,action,actor,before_json,options_json,status)
        VALUES(?,'old','app.history.test','update','test','[]','{}','completed'),(?,'pending','app.pending.test','update','test','[]','{}','waiting')",[$oldZone,$pendingZone]);
    $cursor=Validator::json(['zone'=>3,'phase'=>'dns','page'=>1,'link'=>2,'sync_errors'=>['Same label：preserve this warning']]);
    $run=$db->insert("INSERT INTO discovery_runs(state,cursor_json) VALUES('completed',?)",[$cursor]);
    foreach([$oldZone,$originalZone,$historicZone] as $pos=>$ref){
        $db->run("INSERT INTO discovery_zones(run_id,position,zone_ref,account_id,account_name,zone_id,zone_name,dns_json,hostnames_json,errors_json)
            SELECT ?,?,z.id,a.id,a.name,z.cf_id,z.name,'[]','[]','{}' FROM zones z JOIN accounts a ON a.id=z.account_id WHERE z.id=?",[$run,$pos,$ref]);
    }
    foreach([[$legacy,$oldZone],[$original,$originalZone]] as [$id,$ref]){
        $db->run("INSERT INTO discovery_items(run_id,item_key,hostname,account_id,zone_ref,payload_json)
            VALUES(?,?,'app.history.test',?,?,?)",[$run,hash('sha256',(string)$id),$id,$ref,Validator::json(['account_id'=>$id,'routes'=>[]])]);
    }
    foreach(['scan'=>['run'=>['id'=>$run],'zones'=>[]],'write'=>['zone_id'=>$oldZone,'action'=>'update','items'=>[$record]],'other'=>['zone_id'=>$originalZone,'action'=>'update','items'=>[$record]]] as $k=>$data){
        $db->run("INSERT INTO idempotency_requests(owner,request_key,fingerprint,response_json) VALUES('history-test',?,?,?)",[$k,hash('sha256',$k),Validator::json($data)]);
    }
    $digest=function()use($db):array{
        $out=[];
        foreach(['accounts','zones','profiles','domains','entries','origins','dns_operations','zone_dns_snapshots','discovery_runs','discovery_items','discovery_zones','idempotency_requests','audit_logs','settings'] as $table){
            $rows=array_map(static fn($r)=>hash('sha256',serialize($r)),$db->all("SELECT * FROM $table"));
            sort($rows);
            $out[$table]=$rows;
        }
        return $out;
    };
    $safe=function()use($db,$original,$disabled,$blocked,$invalid,$profileOwner,$hop,$ambiguous):array{
        $ids=implode(',',[$original,$disabled,$blocked,$invalid,$profileOwner,$hop,$ambiguous]);
        return [
            $db->all("SELECT * FROM accounts WHERE id IN ($ids) ORDER BY id"),
            $db->all("SELECT * FROM zones WHERE account_id IN ($ids) ORDER BY id"),
            $db->all("SELECT * FROM zone_dns_snapshots WHERE zone_ref IN (SELECT id FROM zones WHERE account_id IN ($ids)) ORDER BY zone_ref"),
            $db->all("SELECT * FROM dns_operations WHERE zone_ref IN (SELECT id FROM zones WHERE account_id IN ($ids)) ORDER BY id"),
            $db->all("SELECT * FROM profiles ORDER BY id"),
            $db->all("SELECT * FROM domains ORDER BY id"),
            'settings'=>array_column($db->all("SELECT name,value FROM settings ORDER BY name"),'value','name'),
            $db->all("SELECT * FROM discovery_items WHERE account_id=? ORDER BY item_key",[$original]),
            $db->one("SELECT * FROM idempotency_requests WHERE owner='history-test' AND request_key='other'")
        ];
    };
    $before=$digest();
    $kept=$safe();
    // Both removed accounts own a snapshot. Only these two revision keys may disappear.
    foreach([$oldZone,$historicZone] as $deletedZone){
        $key=ZoneDns::revisionKey($deletedZone);
        check(isset($kept['settings'][$key]),'historical snapshot starts with its own revision');
        unset($kept['settings'][$key]);
    }
    $plan=$preview();
    check($before===$digest(),'historical preview changes no database rows, including audit and request caches');
    check(array_column($plan['items'],'id')===[$legacy,$history]&&$plan['totals']===['accounts'=>2,'placeholders'=>1,'zones'=>2,'dns_snapshots'=>2,'dns_records'=>2,'dns_operations'=>1,'inventory_zones'=>2,'inventory_items'=>1,'cached_responses'=>2],'exact plan counts include one shared response only once');
    check(array_column($plan['skipped'],'id')===[$blocked,$invalid,$profileOwner,$hop,$ambiguous],'live references, inconsistent active flag and pending writes are skipped');
    check(array_column($plan['skipped'],'reason','id')===[$blocked=>'in_use',$invalid=>'active',$profileOwner=>'in_use',$hop=>'in_use',$ambiguous=>'ambiguous'],'protected CNAME hops and ambiguous zone ownership are identified separately');
    check(!str_contains(Validator::json($plan),'credential')&&!str_contains(Validator::json($plan),'1.1.1.1')&&!isset($plan['signature']),'preview never exposes credentials, record values or internal fingerprint');
    $input=$body($plan);
    rejects(fn()=>$confirm(['confirm'=>true]),422,'confirmation requires a preview token');
    rejects(fn()=>$confirm(['confirm'=>'true','preview_token'=>$input['preview_token']]),422,'confirmation requires explicit boolean true');
    rejects(fn()=>$confirm($input+['account_ids'=>[$original]]),422,'caller cannot supply alternate account IDs');
    rejects(fn()=>$service->confirmHistory('user:2',$input,$session),409,'preview bound to issuing administrator');
    $unused=[];
    rejects(fn()=>$service->confirmHistory('user:1',$input,$unused),409,'preview bound to browser session');
    $session['account_cleanup']['expires']=time()-1;
    rejects(fn()=>$confirm($input),409,'expired cleanup confirmation rejected');
    $input=$body($preview());
    $preview();
    rejects(fn()=>$confirm($input),409,'new preview replaces previous confirmation');
    check($before===$digest(),'invalid confirmations cannot mutate any data');
    $input=$body($preview());
    $cache->store($oldZone,[['content'=>'9.9.9.9']+$record]);
    rejects(fn()=>$confirm($input),409,'same-count DNS replacement invalidates the preview');
    $input=$body($preview());
    $db->run('UPDATE accounts SET deleted_at=NULL WHERE id=?',[$legacy]);
    rejects(fn()=>$confirm($input),409,'restored account invalidates an old cleanup plan');
    check($cache->snapshot($oldZone)['loaded'],'restored account and its DNS survive');
    $db->run("UPDATE accounts SET deleted_at='2026-01-10 00:00:00' WHERE id=?",[$legacy]);
    $other=new Database(Config::read()['db']);
    $db->run("UPDATE discovery_runs SET state='reading' WHERE id=?",[$run]);
    $input=$body($preview());
    $lock='cf_panel_inventory_'.$run;
    check($other->acquireLock($lock),'another connection can hold a scan lock');
    try{rejects(fn()=>$confirm($input),409,'historical cleanup respects concurrent inventory steps');}
    finally{$other->releaseLock($lock);}
    $db->run("UPDATE discovery_runs SET state='completed',cursor_json=? WHERE id=?",[$cursor,$run]);

    // A malformed second batch must roll back prior account cleanup and its audit.
    $bad=$db->insert("INSERT INTO discovery_runs(state,cursor_json) VALUES('completed','broken')");
    $db->run("INSERT INTO discovery_zones(run_id,position,zone_ref,account_id,account_name,zone_id,zone_name,dns_json,hostnames_json,errors_json)
        SELECT ?,position,zone_ref,account_id,account_name,zone_id,zone_name,dns_json,hostnames_json,errors_json FROM discovery_zones WHERE run_id=? AND account_id<>?",[$bad,$run,$legacy]);
    $input=$body($preview());
    $rollback=$digest();
    try{$confirm($input);throw new RuntimeException('Expected invalid batch to fail cleanup');}
    catch(JsonException){check($rollback===$digest(),'multi-account cleanup rolls back all changes and audit inserts on failure');}
    $db->run('DELETE FROM discovery_runs WHERE id=?',[$bad]);
    $audit=$db->all('SELECT * FROM audit_logs ORDER BY id');
    $result=$confirm($body($preview()));
    check($result['cleaned']&&$result['totals']===$plan['totals'],'confirmed counts match preview');
    check($kept===$safe(),'active and disabled accounts, DNS, credentials, pending tasks, business records and defaults are unchanged');
    check(!$db->one('SELECT id FROM accounts WHERE id=?',[$legacy])&&!$cache->snapshot($oldZone)['loaded']&&!$db->value('SELECT id FROM zones WHERE account_id IN (?,?)',[$legacy,$history]),'legacy account, zones and cached DNS removed');
    $stub=$db->one('SELECT * FROM accounts WHERE id=?',[$history]);
    check($stub['name']==='#'.$history&&$stub['deleted_at']==='2026-01-10 00:00:00'&&$stub['token_encrypted']==='','historical foreign keys retain an anonymous ID and original deletion time');
    check((int)$db->value('SELECT COUNT(*) FROM discovery_zones WHERE run_id=?',[$run])===1&&(int)$db->value('SELECT account_id FROM discovery_items WHERE run_id=?',[$run])===$original&&str_contains($db->value('SELECT cursor_json FROM discovery_runs WHERE id=?',[$run]),'preserve this warning'),'mixed scan keeps the other account and shared display-name warning');
    check(!$db->value("SELECT response_json FROM idempotency_requests WHERE owner='history-test' AND request_key='scan'")&&$db->value("SELECT response_json FROM idempotency_requests WHERE owner='history-test' AND request_key='write'")==='{"account_removed":true}','cached read cleared and old mutation replay blocked');
    $now=$db->all('SELECT * FROM audit_logs ORDER BY id');
    check(array_slice($now,0,count($audit))===$audit&&array_column(array_slice($now,count($audit)),'event')===['account.history_cleaned','account.history_cleaned'],'all audits preserved and each successful cleanup recorded');
    $again=$preview();
    check(!$again['items']&&$again['preview_token']===null&&count($again['skipped'])===5,'repeat preview ignores clean historical placeholders');
})($db);
