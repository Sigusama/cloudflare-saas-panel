<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
use Panel\Core\{AppException,Config,Database};
use Panel\Jobs\Worker;
use Panel\Services\{AccountCleanup,BulkRecords,Cloud,ObservedDns,SaasInventory,ZoneDns};

// Only the publishing connection gets this statement class. Run the second
// connection after the upsert, while the first transaction can still roll back.
final class SnapshotWriteStatement extends PDOStatement
{
    protected function __construct(private Closure $onWrite) {}
    public function execute(?array $params=null):bool
    {
        $ok=parent::execute($params);
        if($ok&&str_starts_with($this->queryString,'INSERT INTO zone_dns_snapshots(')){
            ($this->onWrite)();
        }
        return $ok;
    }
}

(function()use($db,$cloud,$configs,$crypto,&$clients){
    $config=Config::read()['db'];
    $workerDb=new Database($config);
    $factory=static function(int $account)use(&$clients){return $clients[$account];};
    $worker=new Worker($workerDb,new Cloud($workerDb,$crypto,$factory));
    $cache=new ZoneDns($db);
    $other=new ZoneDns($workerDb);
    $cleanup=new AccountCleanup($db);
    $bulk=new BulkRecords($db,$cloud);
    $audit=fn()=>$db->all('SELECT * FROM audit_logs ORDER BY id');
    $original=$audit();
    $zone=function(string $name)use($db,$configs,&$clients){
        $client=new FakeCloudflare($name.'-zone',$name.'.test');
        $id=$configs->save('accounts',['name'=>$name,'token'=>str_repeat('q',40)],'test');
        $clients[$id]=$client;
        $configs->sync($id);
        return [$client,(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$id]),$id];
    };
    [$aliases,$aliasZone,$account]=$zone('concurrent-alias');
    [$targets,$targetZone]=$zone('concurrent-target');
    $preview=function(int $entry)use($cleanup){
        $session=[];$plan=$cleanup->previewHistory('user:1',$session,['scope'=>'resources']);
        $found=array_filter($plan['items'],fn($i)=>$i['kind']==='invalid_entries'&&$i['id']===$entry);
        return [(bool)$found,$plan,$session];
    };
    $snapshot=fn()=>$db->one('SELECT records_json,synced_at FROM zone_dns_snapshots WHERE zone_ref=?',[$aliasZone]);
    $marker=fn()=>$workerDb->value('SELECT value FROM settings WHERE name=?',['dns_stale_'.$aliasZone]);
    $events=fn(string $event)=>(int)$db->value('SELECT COUNT(*) FROM audit_logs WHERE event=?',[$event]);

    foreach(['manual-read','scan-read','scan-write','manual-write'] as $case){
        $scan=str_starts_with($case,'scan');
        $atWrite=str_ends_with($case,'write');
        $name=$case.'.'.$aliases->zoneName;
        $target=$case.'.'.$targets->zoneName;
        $row=['id'=>$case,'name'=>$target,'type'=>'A','content'=>'192.0.2.44','proxied'=>false,'ttl'=>60];
        $targets->records[$case]=$row;
        $cache->sync($targetZone,$cloud,'test');
        $cache->sync($aliasZone,$cloud,'test');
        $id=$configs->save('entries',['name'=>$case,'kind'=>'cname','targets'=>[$target],
            'zone_id'=>$aliasZone,'record_name'=>$case],'test');
        $request=['action'=>'delete','records'=>[['id'=>'cf:'.$case,'expected_fingerprint'=>ObservedDns::fingerprint([$row])]]];
        $item=$bulk->execute($targetZone,$request,'user:1')['items'][0];
        $request['records'][0]+=['expected_references'=>$item['expected_references'],'remove_entry_ids'=>[$id]];
        $request['preview']=false;
        $op=$bulk->execute($targetZone,$request,'user:1')['items'][0]['operation_id'];
        $before=$snapshot();
        $version=fn()=>$db->value('SELECT value FROM settings WHERE name=?',[ZoneDns::revisionKey($aliasZone)]);
        $priorVersion=$version();
        $synchronized=$events('dns.synchronized');$skipped=$events('entry.cleanup_skipped');
        $resumed=$events('dns.sync_resumed');
        $held=$case==='manual-write';
        if($held){
            $cache->pause($aliasZone,'test',$cache->revision($aliasZone),null);
            $cache->markStale($aliasZone);
        }
        $previous=$marker();$newMarker=null;
        $invalidate=function()use($worker,$workerDb,$aliases,$case,$name,$op,$marker,$previous,&$newMarker){
            $aliases->records[$case]=['id'=>'external-'.$case,'name'=>$name,'type'=>'A','content'=>'192.0.2.45','ttl'=>60,'proxied'=>false];
            check($worker->once()&&$workerDb->value('SELECT status FROM dns_operations WHERE id=?',[$op])==='completed',
                $case.' completes the target deletion on a separate connection');
            $newMarker=$marker();
            check($newMarker&&$newMarker!==$previous,$case.' worker invalidates the independently occupied alias zone');
        };
        $writer=new Database($config);
        $source=new Cloud($writer,$crypto,$factory);
        $delayed=$atWrite&&$db->driver==='sqlite';
        $hits=0;
        if($atWrite){
            $hook=function()use(&$hits,$delayed,$workerDb,$other,$aliasZone,$invalidate){
                $hits++;
                if(!$delayed){$invalidate();return;}
                // SQLite serializes writers. Verify exclusion, then let the worker run after commit.
                $workerDb->run('PRAGMA busy_timeout=0');
                try{$other->markStale($aliasZone);throw new RuntimeException('SQLite admitted a concurrent writer');}
                catch(PDOException $e){check($workerDb->isBusy($e),'SQLite excludes invalidation during snapshot publication');}
                finally{$workerDb->run('PRAGMA busy_timeout=5000');}
            };
            $writer->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[SnapshotWriteStatement::class,[$hook]]);
        }else{
            $aliases->dnsPage=function()use($invalidate,$aliases,&$hits){
                $hits++;
                $old=array_values($aliases->records);
                $invalidate();
                return ['result'=>$old,'result_info'=>['total_pages'=>1,'total_count'=>count($old)]];
            };
        }
        $conflict=false;
        try{
            if($scan){
                $reader=new SaasInventory($writer,$source);
                $run=$reader->begin(['account_ids'=>[$account]],'test')['run']['id'];
                $position=(int)$db->value('SELECT position FROM discovery_zones WHERE run_id=? AND zone_ref=?',[$run,$aliasZone]);
                $db->run("UPDATE discovery_runs SET cursor_json=JSON_SET(cursor_json,'$.zone',?) WHERE id=?",[$position,$run]);
                $result=$reader->step($run,'test',0);
                check($result['zones'][$position]['dns_status']==='completed',$case.' retains the historical inventory response');
            }else{
                (new ZoneDns($writer))->sync($aliasZone,$source,'test');
            }
        }catch(AppException $error){
            if($scan||$error->errorCode!=='dns_snapshot_changed'||$error->status!==409){throw $error;}
            $conflict=true;
        }finally{$aliases->dnsPage=null;}
        if($delayed){$invalidate();}
        check($hits===1&&$newMarker&&$newMarker===$marker()&&!$cache->snapshot($aliasZone)['loaded'],
            $case.' never clears a newer invalidation');
        check($conflict===(!$scan&&!$delayed)&&($delayed||($snapshot()===$before&&$version()===$priorVersion)),
            $case.' discards outdated writes without reporting a successful manual sync');
        check($events('dns.synchronized')===$synchronized+(int)($delayed&&!$scan)
            &&$events('entry.cleanup_skipped')===$skipped+1&&$events('dns.sync_resumed')===$resumed+(int)($held&&$delayed)
            &&$cache->paused($aliasZone)===($held&&!$delayed),$case.' preserves worker audit and existing cleanup holds');
        check(!$preview($id)[0]&&$db->value('SELECT active FROM entries WHERE id=?',[$id]),
            $case.' never offers the occupied entry for cleanup');
        $cache->sync($aliasZone,$cloud,'test');
        check(!$marker()&&!$cache->paused($aliasZone)&&!$preview($id)[0]&&$events('dns.sync_resumed')===$resumed+(int)$held
            &&in_array($name,array_column($cache->snapshot($aliasZone)['records'],'name'),true),
            $case.' a fresh complete read recovers without archiving the entry');
    }
    // A stale positive response must not revoke a valid deletion receipt either.
    if($db->driver==='mysql'){
        $receipt=fn()=>$db->value('SELECT options_json FROM dns_operations WHERE id=?',[$op]);
        $options=$receipt();$prior=$audit();
        $writer=new Database($config);
        $writer->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[SnapshotWriteStatement::class,[
            fn()=>$other->markStale($targetZone)
        ]]);
        (new ZoneDns($writer))->publishScan($targetZone,[$row],$cache->revision($targetZone));
        check(!$cache->snapshot($targetZone)['loaded']&&$receipt()===$options&&$audit()===$prior,
            'conflicting publication rolls back receipt revocation and its audit together');
        $cache->sync($targetZone,$cloud,'test');
    }
    // A plan obtained before invalidation must not authorize cleanup afterwards.
    unset($aliases->records[$case]);
    $cache->sync($aliasZone,$cloud,'test');
    [$offered,$plan,$session]=$preview($id);
    check($offered,'current empty alias and matching deletion receipt allow a preview');
    $other->markStale($aliasZone);$prior=$audit();
    rejects(fn()=>$cleanup->confirmHistory('user:1',['confirm'=>true,'preview_token'=>$plan['preview_token']],$session),
        409,'a concurrent alias invalidation cancels outstanding cleanup confirmation');
    check($db->value('SELECT active FROM entries WHERE id=?',[$id])&&$audit()===$prior
        &&array_slice($prior,0,count($original))===$original,'no rejected cleanup changes an entry or audit history');
    check(!array_filter($aliases->requests,fn($r)=>$r['method']!=='GET'),'cross-zone checks leave external alias DNS untouched');
    $aliases->dnsPage=function()use($other,$aliasZone){
        $other->markStale($aliasZone);
        throw new AppException('superseded failure',403);
    };
    rejects(fn()=>$cache->sync($aliasZone,$cloud,'test'),403,'manual sync still reports the original read error');
    check(!$cache->paused($aliasZone)&&$audit()===$prior,'superseded failure cannot place a new hold or log it');
    $aliases->dnsPage=null;
})();
