<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Auth\Auth;
use Panel\Core\{Config,Database,Validator};
use Panel\Services\{Cloud,Configuration,SaasInventory,Settings,ZoneDns};

(function(Database $db):void {
    $crypto=new Panel\Core\Crypto(Config::read()['key']);
    $calls=0;
    $cloud=new Cloud($db,$crypto,static function()use(&$calls):never{
        $calls++;
        throw new RuntimeException('Local removal must never contact Cloudflare');
    });
    $config=new Configuration($db,$crypto,$cloud);
    $inventory=new SaasInventory($db,$cloud);
    $auth=new Auth($db);
    $cache=new ZoneDns($db);
    $settings=new Settings($db);
    $create=fn($name)=>$config->save('accounts',['name'=>$name,'token'=>bin2hex(random_bytes(20))],'test');
    $keep=$create('Keep');
    $remove=$create('Temporary');
    $addZone=fn($account,$name)=>$db->insert("INSERT INTO zones(account_id,cf_id,name,status) VALUES(?,?,?,'active')",[$account,'cf-'.$name,$name]);
    $first=$addZone($keep,'preserved.test');
    $last=$addZone($keep,'second-preserved.test');
    $business=$addZone($remove,'temporary.test');
    $record=['id'=>'record-one','name'=>'app.temporary.test','type'=>'A','content'=>'1.1.1.1','proxied'=>false,'ttl'=>120];
    $cache->store($first,[['name'=>'app.preserved.test']+$record]);
    $cache->store($business,[$record]);
    for($n=1;$n<=40;$n++){
        $zone=$addZone($remove,'extra-'.$n.'.test');
        $rows=[];
        for($i=0;$i<($n<=13?10:9);$i++){
            $rows[]=['id'=>'rec-'.$i,'name'=>'record-'.$i.'.extra-'.$n.'.test']+$record;
        }
        $cache->store($zone,$rows);
    }
    $db->run("UPDATE zones SET status='unavailable' WHERE id=?",[$zone]);
    $settings->save(['dns_account_id'=>$remove],'test');
    $createRun=function(array $ids,int $at,string $phase='dns')use($db,$cache,$first,$business):int{
        $cursor=['zone'=>$at,'phase'=>$phase,'page'=>$phase==='dns'?1:3,'retries'=>0,'link'=>0,'sync_errors'=>['Temporary：timeout','Keep：ignored']];
        if($phase==='hosts'){$cursor+=['retry_at'=>2_000_000_001,'retry_at_ms'=>2_000_000_000_789];}
        $run=$db->insert('INSERT INTO discovery_runs(cursor_json) VALUES(?)',[Validator::json($cursor)]);
        foreach($ids as $pos=>$id){
            $z=$db->one('SELECT z.*,a.name AS account_name FROM zones z JOIN accounts a ON a.id=z.account_id WHERE z.id=?',[$id]);
            $hosts=$id===$first||$id===$business?[SaasInventory::hostname(['id'=>'host-'.$id,'hostname'=>'app.temporary.test','status'=>'active','ssl'=>['status'=>'active']])]:[];
            $db->run("INSERT INTO discovery_zones(run_id,position,zone_ref,account_id,account_name,zone_id,zone_name,dns_status,dns_json,hostnames_status,hostnames_json,errors_json)
                VALUES(?,?,?,?,?,?,?,'completed',?,'completed',?,'{}')",
                [$run,$pos,$id,$z['account_id'],$z['account_name'],$z['cf_id'],$z['name'],Validator::json($cache->snapshot($id)['records']),Validator::json($hosts)]);
        }
        return $run;
    };
    $mixed=$createRun([$first,$business,$last],3);
    $only=$createRun([$business],1);
    $paused=$createRun([$first,$business,$last],1,'hosts');
    $inPage=$createRun([$first,$business,$last],2,'hosts');
    $other=$createRun([$first],1);
    $inventory->step($mixed,'test');
    $inventory->step($only,'test');
    $unrelated=$inventory->status($other);
    $firstItem=fn()=>$db->value('SELECT payload_json FROM discovery_items WHERE run_id=? AND account_id=?',[$mixed,$keep]);
    check(str_contains($firstItem(),'Temporary'),'fixture links a surviving SaaS hostname to another account’s DNS');
    $auth->idempotent('user:1','mixed-read',[],fn()=>$inventory->status($mixed));
    $auth->idempotent('user:1','unrelated-read',[],fn()=>$unrelated);
    $auth->idempotent('user:1','zone-write',[],fn()=>['account_id'=>$remove,'cf_account_id'=>'mock','name'=>'temporary.test']);
    $auth->idempotent('user:1','bulk-write',[],fn()=>['zone_id'=>$business,'action'=>'update','items'=>[$record]]);
    $before=$db->one('SELECT * FROM accounts WHERE id=?',[$keep]);
    $beforeSnapshot=$cache->snapshot($first);
    $beforeAudit=$db->all('SELECT * FROM audit_logs ORDER BY id');
    $op=$db->insert("INSERT INTO dns_operations(zone_ref,record_id,hostname,action,actor,before_json,options_json) VALUES(?,'record-one','app.temporary.test','update','test','[]','{}')",[$business]);
    foreach(['queued','waiting','waiting_domain','running'] as $state){
        $db->run('UPDATE dns_operations SET status=? WHERE id=?',[$state,$op]);
        rejects(fn()=>$config->delete('accounts',$remove,'test'),409,'account removal blocked during '.$state.' DNS operation');
    }
    $db->run("UPDATE dns_operations SET status='completed' WHERE id=?",[$op]);
    $otherDb=new Database(Config::read()['db']);
    $lock='cf_panel_inventory_'.$inPage;
    check($otherDb->acquireLock($lock),'independent reader holds affected inventory lock');
    try{rejects(fn()=>$config->delete('accounts',$remove,'test'),409,'account removal cannot race an inventory step');}
    finally{$otherDb->releaseLock($lock);}
    $cursor=$db->value('SELECT cursor_json FROM discovery_runs WHERE id=?',[$mixed]);
    $db->run("UPDATE discovery_runs SET cursor_json='invalid' WHERE id=?",[$mixed]);
    try{
        $config->delete('accounts',$remove,'test');
        throw new RuntimeException('corrupted mixed scan should abort deletion');
    }catch(JsonException){
        check((int)$settings->read()['dns_account_id']===$remove&&$cache->snapshot($business)['loaded']
            &&$db->value('SELECT token_encrypted FROM accounts WHERE id=?',[$remove])
            &&$db->value("SELECT response_json FROM idempotency_requests WHERE request_key='mixed-read'")
            &&(int)$db->value('SELECT COUNT(*) FROM discovery_zones WHERE run_id=?',[$mixed])===3,'failed cleanup rolls back credentials, defaults, mixed results, snapshots and cached responses');
    }
    $db->run('UPDATE discovery_runs SET cursor_json=? WHERE id=?',[$cursor,$mixed]);
    $result=$config->delete('accounts',$remove,'test')['cleanup'];
    check($result['zones']===41&&$result['dns_snapshots']===41&&$result['dns_records']===374&&$result['dns_operations']===1,'account deletion clears all 41 zones and 374 cached DNS records, including unavailable zones');
    check(!$db->one('SELECT * FROM accounts WHERE id=?',[$remove])&&!$db->one('SELECT * FROM zones WHERE account_id=?',[$remove])&&!$cache->snapshot($business)['loaded']&&!$db->value('SELECT id FROM dns_operations WHERE id=?',[$op]),'no unused account, zone, snapshot or finished DNS task survives');
    check(!$db->value('SELECT run_id FROM discovery_zones WHERE account_id=?',[$remove])&&!$db->value('SELECT run_id FROM discovery_items WHERE account_id=?',[$remove])&&!$db->value('SELECT id FROM discovery_runs WHERE id=?',[$only]),'only empty discovery batches are removed');
    check(!$db->value('SELECT value FROM settings WHERE name=?',[ZoneDns::revisionKey($business)])
        &&$db->value('SELECT value FROM settings WHERE name=?',[ZoneDns::revisionKey($first)]),
        'account cleanup discards only its own snapshot revisions');
    $kept=$inventory->status($mixed);
    check($result['relinked']===1&&$kept['run']['total']===1&&$kept['run']['cursor']['sync_errors']===['Keep：ignored']&&!str_contains($firstItem(),'Temporary')&&json_decode($firstItem(),true)['routes']===[],'mixed scan keeps surviving host but no stale cross-account route');
    $resumed=$inventory->status($paused);
    $mid=$inventory->status($inPage)['run']['cursor'];
    check((int)$resumed['zones'][1]['zone_ref']===$last&&(int)$resumed['zones'][1]['position']===1&&$resumed['run']['cursor']['zone']===1&&$resumed['run']['cursor']['phase']==='dns'&&$resumed['run']['cursor']['page']===1,'scan paused on deleted zone resumes at next remaining zone');
    check($resumed['run']['retry_after_ms']===0&&!isset($resumed['run']['cursor']['retry_at_ms'])
        &&$mid['retry_at_ms']===2_000_000_000_789,'only the removed zone loses its retry deadline');
    check($mid['zone']===1&&$mid['phase']==='hosts'&&$mid['page']===3,'scan paused on another account keeps its exact phase and page');
    check($unrelated===$inventory->status($other)&&$cache->snapshot($first)===$beforeSnapshot&&$before===$db->one('SELECT * FROM accounts WHERE id=?',[$keep])&&$settings->read()['dns_account_id']===null,'other account, credentials, DNS and unrelated inventory intact, deleted default cleared');
    check(!$db->value("SELECT response_json FROM idempotency_requests WHERE request_key='mixed-read'")&&$auth->idempotent('user:1','unrelated-read',[],fn()=>[])===$unrelated,'only affected inventory read responses cleared');
    foreach(['zone-write','bulk-write'] as $key){
        rejects(fn()=>$auth->idempotent('user:1',$key,[],fn()=>throw new RuntimeException('write replayed')),409,'removed account cannot replay '.$key);
    }
    $afterAudit=$db->all('SELECT * FROM audit_logs ORDER BY id');
    $event=array_pop($afterAudit);
    check($beforeAudit===$afterAudit&&$event['event']==='config.deleted'&&str_contains($event['message'],'374')&&!str_contains($event['message'],'temporary.test'),'all audit rows preserved and only aggregate cleanup counts logged');
    rejects(fn()=>$config->delete('accounts',$remove,'test'),404,'deleting the same account twice is safe');
    $archived=$create('Archived owner');
    $zone=$addZone($archived,'former.test');
    $profile=$db->insert("INSERT INTO profiles(name,account_id,zone_id,zone_name,cname_target,fallback_origin) VALUES('former',?,'former','former.test','','origin.former.test')",[$archived]);
    rejects(fn()=>$config->delete('accounts',$archived,'test'),409,'live profile blocks account removal');
    $config->delete('profiles',$profile,'test');
    $config->delete('accounts',$archived,'test');
    $stub=$db->one('SELECT * FROM accounts WHERE id=?',[$archived]);
    check($stub['deleted_at']&&!$stub['active']&&$stub['token_encrypted']===''&&$stub['name']==='#'.$archived&&!$db->value('SELECT id FROM zones WHERE id=?',[$zone]),'historical foreign keys keep only a disabled credential-free account identity');
    $oldMode=$db->value("SELECT value FROM settings WHERE name='preview_mode'");
    $db->run("INSERT INTO settings(name,value) VALUES('preview_mode','1') ON DUPLICATE KEY UPDATE value='1'");
    $db->run('UPDATE discovery_runs SET demo=1 WHERE id=?',[$paused]);
    try{
        for($i=0;$i<5&&$resumed['run']['state']!=='completed';$i++){$resumed=$inventory->step($paused,'test');}
        check($resumed['run']['state']==='completed'&&$cache->snapshot($last)['loaded']&&!$cache->snapshot($business)['loaded'],'resuming a mixed scan reaches the surviving zone without reviving removed DNS');
    }finally{
        if($oldMode===false){$db->run("DELETE FROM settings WHERE name='preview_mode'");}
        else{$db->run("UPDATE settings SET value=? WHERE name='preview_mode'",[$oldMode]);}
    }
    check($calls===0,'no remote client created during cleanup');
})($db);
