<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;
use Panel\Core\{Database,Validator,AppException};

/** Explicitly submitted DNS mutations, with durable intent and before-write reconciliation. */
final class DnsOperations
{
    public function __construct(private Database $db,private Cloud $cloud) {}
    public function plan(int $zoneId,array $reference,string $action,array $input,string $actor,bool $preview,?DnsReferences $reviewer=null,?string $batchId=null):array
    {
        $zone=(new ZoneRecords($this->db))->zone($zoneId,true);
        $id=substr($reference['id'],3);$records=(new ZoneDns($this->db))->snapshot($zoneId)['records'];$matches=array_values(array_filter($records,fn($r)=>$r['id']===$id));
        if(count($matches)!==1){throw new AppException('原记录不在该主域名的最新快照内，请先同步',404);}$before=$matches[0];
        if(!hash_equals(ObservedDns::fingerprint([$before]),$reference['expected_fingerprint']??'')){throw new AppException('DNS 快照已更新，请重新选择后预览',409,'dns_version_conflict');}
        if(in_array($before['type'],['A','AAAA','CNAME'],true)&&$this->db->value('SELECT id FROM domains WHERE hostname=? AND dns_account_id=? AND dns_zone_id=? AND deleted_at IS NULL',[$before['name'],$zone['account_id'],$zone['cf_id']])){throw new AppException('此名称已纳管，请使用列表中的纳管记录编辑或切换',409);}
        if($this->db->value("SELECT id FROM dns_operations WHERE zone_ref=? AND status IN ('queued','waiting','waiting_domain') AND (record_id=? OR hostname=? AND action='preferred')",[$zoneId,$id,$before['name']])){throw new AppException('该记录已有待执行修改，请等待任务完成后再操作',409);}
        $fresh=$this->current($zone,$before);
        if(!$fresh){throw new AppException('原记录已在 Cloudflare 删除，请重新同步',409,'dns_external_change');}
        ObservedDns::assertSame([$before],[$fresh],$before['name']);
        if(!empty($fresh['locked'])||!empty($fresh['meta']['managed_by_apps'])||!empty($fresh['meta']['managed_by_argo_tunnel'])){throw new AppException('该记录由 Cloudflare 其他服务管理，不能直接修改');}
        $options=[];$beforeSet=[$before];$after=null;$message='';
        if($action==='update'){$options['changes']=DnsRecordInput::changes($before,$reference['changes']??$input['changes']??[],$zone['name']);$after=[array_replace($before,$options['changes'])];}
        elseif($action==='delete'){$message='确认后仅删除选中的 CF 记录 ID，无关记录保留';}
        elseif($action==='set_mode'){
            if(!in_array($before['type'],['A','AAAA','CNAME'],true)){throw new AppException('只有 A / AAAA / CNAME 支持关云、开小黄云和优选');}
            $mode=DnsMode::validate($input['dns_mode']??null);
            if($mode==='preferred'){
                $action='preferred';$beforeSet=$this->currentSet($zone,$before['name']);
                if(!$preview&&!isset($reference['expected_rrset'])){throw new AppException('请先预览优选计划，确认完整同名记录范围');}
                $plan=(new DnsPreference($this->db,$this->cloud))->plan($zone,$before,$beforeSet,$input);$options=$plan['options'];$after=$plan['after'];$message=$plan['message'];
                // An opaque preview signature covers both the original RRset and the chosen destination.
                $signature=hash('sha256',Validator::json([ObservedDns::fingerprint($beforeSet),$options]));
                if(isset($reference['expected_rrset'])&&$signature!==$reference['expected_rrset']){
                    throw new AppException('SaaS 服务或优选目标已改变，请重新预览',409,'version_conflict');
                }
            }else{$options['changes']=['proxied'=>$mode==='proxied'];if($mode==='proxied'){$options['changes']['ttl']=1;}$after=[array_replace($before,$options['changes'])];}
        }else{throw new AppException('不支持的原 DNS 操作');}
        (new DnsProtection($this->db))->mutation($zone,$before,$after);
        $review=$action==='delete'?($reviewer??new DnsReferences($this->db,$zone))->review($before['name'],$before['type']):[];
        if($review&&!$preview){
            $options+=DnsReferences::confirm($review,$reference,$actor);
        }
        $references=$review['references']??$this->references($zone,$before['name']);
        $unchanged=$after!==null&&ObservedDns::fingerprint($beforeSet)===ObservedDns::fingerprint($after);
        // Preferred mode can still need SaaS adoption even when the DNS targets match.
        if($action==='preferred'){$unchanged=false;}
        $result=$review+['id'=>$reference['id'],'hostname'=>$before['name'],'expected_fingerprint'=>$reference['expected_fingerprint'],'expected_rrset'=>$signature??ObservedDns::fingerprint($beforeSet),'before'=>$beforeSet,'after'=>$after,'references'=>$references,'message'=>$message,'status'=>$unchanged?'unchanged':($preview?'ready':'queued')];
        if(isset($options['changes'])){$result['changes']=$options['changes'];}
        if(!$preview&&!$unchanged){
            if($action==='preferred'){$options['approved_dns']=$beforeSet;}
            $options['selected_record']=$before;
            if($batchId!==null){$options['batch_id']=$batchId;}
            $result['operation_id']=$this->db->transaction(function()use($zoneId,$id,$before,$action,$actor,$beforeSet,$after,$options){
                $operation=$this->db->insert('INSERT INTO dns_operations(zone_ref,record_id,hostname,action,actor,before_json,after_json,options_json) VALUES(?,?,?,?,?,?,?,?)',[$zoneId,$id,$before['name'],$action,$actor,Validator::json($beforeSet),$after===null?null:Validator::json($after),Validator::json($options)]);
                (new Audit($this->db))->write($actor,'dns.submitted','提交原 DNS '.$action.'：'.$before['name'].' / '.$id.'，任务 #'.$operation.'；后台执行前再次核对原记录',
                    null,null,[['operation_id'=>$operation,'hostname'=>$before['name']]]);
                return $operation;
            });
        }
        return $result;
    }
    private function current(array $zone,array $record):?array
    {
        if((new SaasInventory($this->db,$this->cloud))->demo()){foreach($this->currentSet($zone,$record['name']) as $row){if($row['id']===$record['id']){return $row;}}return null;}
        return $this->cloud->dns((int)$zone['account_id'])->get($zone['cf_id'],$record['id']);
    }
    private function currentSet(array $zone,string $name):array
    {
        return (new SaasInventory($this->db,$this->cloud))->currentRecords(['zone_ref'=>$zone['id'],'zone_id'=>$zone['cf_id'],'account_id'=>$zone['account_id']],$name);
    }
    private function references(array $zone,string $name):array
    {
        $refs=[];
        foreach($this->db->all('SELECT hostname,applied_config FROM domains WHERE deleted_at IS NULL') as $domain){$config=json_decode($domain['applied_config']??'{}',true);$source=$config['origin']??[];$entry=$config['entry']??[];
            if(($source['hostname']??null)===$name&&(int)($source['external_dns']['account_id']??0)===(int)$zone['account_id']||($entry['hostname']??null)===$name&&(int)($entry['dns_account_id']??0)===(int)$zone['account_id']){$refs[]=$domain['hostname'];}}
        return array_values(array_unique($refs));
    }
    public function detail(int $id):array
    {
        $row=$this->db->one('SELECT * FROM dns_operations WHERE id=?',[$id]);if(!$row){throw new AppException('DNS 修改任务不存在',404);}
        foreach(['before_json','after_json','options_json'] as $field){$row[substr($field,0,-5)]=$row[$field]===null?null:json_decode($row[$field],true);unset($row[$field]);}
        $recovery=$row['options']['worker_recovery']??[];
        $row['progress']=JobPolicy::counts($row)+[
            'recovery_count'=>(int)($recovery['count']??0),
            'last_recovery_reason'=>$recovery['reason']??null,
            'last_recovery_at'=>$recovery['at']??null,
        ];
        unset($row['options']['worker_step']);
        return $row;
    }
    /** Reattach only the operation that delegated this job, in the child's transaction. */
    public static function followDomain(Database $db,int $domain,int $job,string $actor,?int $replacement=null):void
    {
        $rows=$db->all("SELECT id,hostname,options_json,status FROM dns_operations
            WHERE domain_id=? AND job_id=? AND action='preferred' AND status IN ('failed','needs_attention','waiting_domain') FOR UPDATE",
            [$domain,$job]);
        if(!$rows){return;}
        if(count($rows)!==1){throw new AppException('关联任务已变化，请在域名详情中核对',409);}
        $row=$rows[0];$id=(int)$row['id'];$next=$replacement??$job;
        $options=json_decode($row['options_json'],true,512,JSON_THROW_ON_ERROR);
        $retry=$row['status']!=='waiting_domain';
        if($retry){$options=JobPolicy::manualRetry($options);}
        $db->run("UPDATE dns_operations SET status='waiting_domain',job_id=?,options_json=?,attempts=0,last_error=NULL,run_at=UTC_TIMESTAMP()
            WHERE id=? AND domain_id=? AND job_id=?",[$next,Validator::json($options),$id,$domain,$job]);
        if($retry){self::logRetry($db,$id,$row['hostname'],$domain,$next,$actor);}
    }

    private static function logRetry(Database $db,int $id,string $name,?int $domain,?int $job,string $actor):void
    {
        if($domain){(new AuditLinks($db))->assign($id,$domain,$job);}
        (new Audit($db))->write($actor,'dns.retry','重试 DNS 修改任务 #'.$id.'，仍核对原始基线',
            $domain,$job,[['operation_id'=>$id,'hostname'=>$name,'domain_id'=>$domain,'job_id'=>$job]]);
    }

    public function retry(int $id,string $actor):array
    {
        $row=$this->detail($id);if(!in_array($row['status'],['failed','needs_attention'],true)){throw new AppException('只有失败或待处理的 DNS 任务可以重试',409);}
        $options=JobPolicy::manualRetry($row['options']??[]);
        if(!empty($options['delete_conflict'])){throw new AppException('原记录仍存在，请同步 DNS 后重新预览删除',409,'dns_external_change');}
        if($row['action']==='preferred'&&!$row['job_id']){
            (new EntryAlias($this->db))->assertRoutingVersion((int)$options['entry_id'],$options['entry_version']??null);
        }
        // beta.52 wrote the intent but had no durable readback guard. Do not
        // let a retry of an ambiguous local failure issue a fresh DELETE.
        $readback=$row['action']==='delete'&&$row['write_planned'];
        if(!$row['domain_id']&&!$readback){
            $zone=(new ZoneRecords($this->db))->zone((int)$row['zone_ref'],true);
            (new DnsProtection($this->db))->mutation($zone,$options['selected_record']??$row['before'][0],$row['after']);
        }
        return $this->db->transaction(function()use($row,$options,$actor,$id,$readback){
            if($row['domain_id']&&$row['job_id']){
                $latest=$this->db->one('SELECT id,status,stage FROM jobs WHERE domain_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE',[$row['domain_id']]);
                if(!$latest||(int)$latest['id']!==(int)$row['job_id']){throw new AppException('关联任务已变化，请在域名详情中核对',409);}
                // Older parents may have stopped following a paused or independently retried job.
                $follow=in_array($latest['status'],['queued','waiting'],true)
                    ||($latest['status']==='completed'&&$latest['stage']!=='change_restore');
                if(!$follow){
                    $result=(new DomainService($this->db))->action((int)$row['domain_id'],'retry',$actor,(int)$row['job_id'],fromDns:true);
                    $row['job_id']=$result['job_id'];
                }
            }
            $changed=$this->db->run("UPDATE dns_operations SET status=?,job_id=?,options_json=?,attempts=0,last_error=NULL,run_at=UTC_TIMESTAMP()
                WHERE id=? AND status IN ('failed','needs_attention')",[$row['domain_id']?'waiting_domain':'queued',$row['job_id'],Validator::json($options),$id]);
            if(!$changed->rowCount()){throw new AppException('只有失败或待处理的 DNS 任务可以重试',409);}
            $guard=new DnsGuard($this->db);
            if($readback&&!$guard->deleting($row)){
                $guard->protect('del'.$id,(int)$row['zone_ref'],$options['entry_cleanup']??[]);
            }
            $domain=$row['domain_id']?(int)$row['domain_id']:null;
            $job=$row['job_id']?(int)$row['job_id']:null;
            self::logRetry($this->db,$id,$row['hostname'],$domain,$job,$actor);
            return ['operation_id'=>$id];
        });
    }
    public function once():bool
    {
        $op=$this->db->one("SELECT id,zone_ref FROM dns_operations WHERE status IN ('queued','waiting','waiting_domain') AND run_at<=UTC_TIMESTAMP() ORDER BY (status='queued') DESC,run_at,id LIMIT 1");
        if(!$op){return false;}
        $lock='cf_panel_dns_'.$op['zone_ref'];if(!$this->db->acquireLock($lock)){return false;}
        try{
            // Re-read under the zone lock. A different owner may have finished
            // the selected operation while we were acquiring the lock.
            $op=$this->db->one("SELECT * FROM dns_operations WHERE id=? AND status IN ('queued','waiting','waiting_domain') AND run_at<=UTC_TIMESTAMP()",[$op['id']]);
            if(!$op){return false;}
            $guard=new DnsGuard($this->db);
            $readOnly=$op['action']==='delete'&&(bool)$op['write_planned'];
            // If recording the takeover fails, leave the prior intent intact.
            // No provider I/O or failure/retry accounting until it commits.
            if($readOnly){$this->beginReadback($op,$guard);}
            return $this->execute($op,$guard,$readOnly);
        }finally{$this->db->releaseLock($lock);}
    }
    private function execute(array $op,DnsGuard $guard,bool $readOnly):bool
    {
        $declined=false;
        try{
            $zone=(new ZoneRecords($this->db))->zone((int)$op['zone_ref'],true);$options=json_decode($op['options_json'],true);$before=json_decode($op['before_json'],true);$after=$op['after_json']===null?null:json_decode($op['after_json'],true);
            if(!$op['domain_id']&&!$readOnly){
                (new DnsProtection($this->db))->mutation($zone,$options['selected_record']??$before[0],$after);
            }
            if($op['action']==='preferred'){return $this->preferred($op,$zone,$options,$before);}
            $dns=$this->cloud->dns((int)$zone['account_id']);$current=$dns->get($zone['cf_id'],$op['record_id']);
            if($readOnly&&$current!==null){
                // A crash may precede the DELETE itself. Never loop forever or
                // reissue it against a record that still exists.
                if((int)$op['attempts']>=JobPolicy::MAX_RETRIES||ObservedDns::fingerprint([$current])!==ObservedDns::fingerprint($before)){
                    throw new AppException('原记录仍存在，请同步 DNS 后重新预览删除',409,'delete_conflict');
                }
                throw new AppException('DNS 删除尚未确认，等待重新核对',503,'delete_unconfirmed');
            }
            if($readOnly){$this->complete($op,null,$zone,true);return true;}
            if($op['write_planned']&&$after!==null&&$current!==null&&$this->matchesIntent($current,$before[0],$options['changes'])){$this->complete($op,$current,$zone);return true;}
            if(!$current){throw new AppException('执行前原记录已被删除，停止覆盖',409,'dns_external_change');}
            ObservedDns::assertSame($before,[$current],$op['hostname']);
            if(!empty($current['locked'])||!empty($current['meta']['managed_by_apps'])||!empty($current['meta']['managed_by_argo_tunnel'])){
                throw new AppException('该记录由 Cloudflare 其他服务管理，不能直接修改',409);
            }
            if($after===null){
                $this->beginDelete($op,$options);
                $readOnly=true;
                try{$dns->delete($zone['cf_id'],$op['record_id']);}
                catch(AppException $failure){
                    // A rejected write can follow the normal retry policy. A lost
                    // response must first be resolved without a second DELETE.
                    if($failure->errorCode==='cloudflare_rate_limit'||($failure->status<500&&$failure->status!==404)){
                        $readOnly=false;$declined=true;
                    }
                    throw $failure;
                }
                $result=$dns->get($zone['cf_id'],$op['record_id']);
                if($result!==null){throw new AppException('DNS 删除尚未确认，等待重新核对',503,'delete_unconfirmed');}
            }else{
                $this->db->run('UPDATE dns_operations SET write_planned=1 WHERE id=?',[$op['id']]);
                $this->cloud->client((int)$zone['account_id'])->request('PATCH','/zones/'.$zone['cf_id'].'/dns_records/'.$op['record_id'],$options['changes']);
                $result=$dns->get($zone['cf_id'],$op['record_id']);
                if(!$result||!$this->matchesChanges($result,$options['changes'])){throw new AppException('DNS 修改尚未读回确认，稍后重新核对',503);}
            }
            $this->complete($op,$result,$zone);return true;
        }catch(\Throwable $e){
            if(!$readOnly&&$this->db->lockConflict($e)){throw $e;}
            $attempt=(int)$op['attempts']+1;
            $retry=($e instanceof AppException?$e->status>=500:$readOnly)&&$attempt<=JobPolicy::MAX_RETRIES;
            $message=$e instanceof AppException?Audit::redact($e->getMessage()):($readOnly?'DNS 删除结果待核对，重试只读取云端状态，请查看服务器日志':'DNS 执行异常，请查看服务器日志');
            if(!$e instanceof AppException){error_log('DNS operation '.$op['id'].' '.get_class($e).' '.Audit::redact($e->getMessage()));}
            $this->db->writeWithRetry(function()use($op,$e,$retry,$attempt,$message,$guard,$declined){
                $status=$retry?'waiting':($e instanceof AppException&&$e->status<500?'needs_attention':'failed');
                $changed=$this->db->run("UPDATE dns_operations SET status=?,attempts=?,last_error=?,run_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND)
                    WHERE id=? AND status IN ('queued','waiting','waiting_domain')",[$status,$attempt,$message,JobPolicy::backoff($attempt,$e instanceof AppException?$e->retryAfter:null),$op['id']]);
                if(!$changed->rowCount()){return;}
                if($op['action']==='delete'){
                    $this->db->run("UPDATE dns_operations SET options_json=JSON_REMOVE(options_json,'$.worker_step') WHERE id=?",[$op['id']]);
                }
                if($declined){
                    $guard->finish('del'.$op['id']);
                    $this->db->run('UPDATE dns_operations SET write_planned=0 WHERE id=?',[$op['id']]);
                }
                if($e instanceof AppException&&$e->errorCode==='delete_conflict'){
                    $this->db->run("UPDATE dns_operations SET options_json=JSON_SET(options_json,'$.delete_conflict',1) WHERE id=?",[$op['id']]);
                    $guard->finish('del'.$op['id'],true);
                }
                (new Audit($this->db))->write('worker','dns.error','DNS #'.$op['id'].' '.$op['hostname'].' '.$op['action'].' #'.$attempt.'：'.$message,$op['domain_id']?(int)$op['domain_id']:null,$op['job_id']?(int)$op['job_id']:null);
            });
            return true;
        }
    }
    private function beginDelete(array $op,array $options):void
    {
        $this->db->writeWithRetry(function()use($op,$options){
            $options['worker_step']='delete';
            $this->db->run('UPDATE dns_operations SET write_planned=1,options_json=? WHERE id=?',[Validator::json($options),$op['id']]);
            (new DnsGuard($this->db))->protect('del'.$op['id'],(int)$op['zone_ref'],$options['entry_cleanup']??[]);
        });
    }
    /** A handled failure closes its step in the same transaction as dns.error.
     * An open step therefore means its result was never durably recorded.
     * We cannot infer whether a process exit or a database failure caused it. */
    private function beginReadback(array $op,DnsGuard $guard):void
    {
        $this->db->writeWithRetry(function()use($op,$guard){
            $options=json_decode($op['options_json'],true,512,JSON_THROW_ON_ERROR);
            if(!$guard->deleting($op)){
                $guard->protect('del'.$op['id'],(int)$op['zone_ref'],$options['entry_cleanup']??[]);
            }
            $step=$options['worker_step']??null;
            // An unfinished initial delete from beta.53 has no explicit step.
            if($step===null&&$op['status']==='queued'&&!(int)$op['attempts']&&!$op['last_error']&&!isset($options['manual_retry_at'])){
                $step='delete';
            }
            if($step==='delete'||$step==='readback'){
                $count=(int)($options['worker_recovery']['count']??0)+1;
                $reason=$step==='delete'?'delete_unconfirmed':'readback_unfinished';
                $at=gmdate('Y-m-d\TH:i:s\Z');
                $options['worker_recovery']=['count'=>$count,'reason'=>$reason,'at'=>$at];
                $why=$step==='delete'?'删除结果尚未提交':'上次只读核验未完成';
                (new Audit($this->db))->write('worker','dns.recovery',
                    'DNS #'.$op['id'].' '.$op['hostname'].' · Worker 第 '.$count.' 次中断恢复 · '.$why.' · '.$at.' · 仅核验原记录',
                    $op['domain_id']?(int)$op['domain_id']:null,$op['job_id']?(int)$op['job_id']:null);
            }
            $options['worker_step']='readback';
            $this->db->run('UPDATE dns_operations SET options_json=? WHERE id=?',[Validator::json($options),$op['id']]);
        });
    }
    private function matchesChanges(array $record,array $changes):bool
    {
        foreach($changes as $key=>$value){if($key==='content'&&in_array($record['type'],['A','AAAA'],true)){if(@inet_pton($record[$key])!==@inet_pton($value)){return false;}}
            elseif(($record[$key]??null)!=$value){return false;}}return true;
    }
    private function matchesIntent(array $record,array $before,array $changes):bool
    {
        $expected=array_replace($before,$changes);
        if(isset($changes['data'])){$expected['content']='';$record['content']='';}
        if(isset($changes['type'])&&$changes['type']!==$before['type']){foreach(['priority','data'] as $field){if(!array_key_exists($field,$changes)){unset($expected[$field],$record[$field]);}}}
        foreach([&$expected,&$record] as &$row){if(array_key_exists('comment',$row)&&$row['comment']===''){$row['comment']=null;}}unset($row);
        return ObservedDns::fingerprint([$record])===ObservedDns::fingerprint([$expected]);
    }
    private function complete(array $op,?array $record,array $zone,bool $recovered=false):void
    {
        $archived=null;$entry=null;$fresh=null;$refresh=false;
        $selected=json_decode($op['options_json'],true)['entry_cleanup']??[];
        if($op['action']==='delete'&&$record===null
            &&($recovered||in_array(json_decode($op['before_json'],true)[0]['type']??null,['A','AAAA','CNAME'],true))){
            $archived=$this->db->value("SELECT id FROM domains WHERE dns_account_id=? AND dns_zone_id=? AND hostname=?
                AND deleted_at IS NOT NULL AND status='unmanaged' AND adopted=0 AND cf_hostname_id IS NULL",
                [$zone['account_id'],$zone['cf_id'],$op['hostname']]);
            $entry=$this->db->value("SELECT e.id FROM entries e JOIN entry_routes r ON r.entry_id=e.id
                WHERE e.zone_ref=? AND e.hostname=? AND e.deleted_at IS NOT NULL AND e.active=0
                AND CAST(r.hostname AS BINARY)=e.hostname AND r.account_id=? AND r.zone_id=? AND r.state='applied'",
                [$op['zone_ref'],$op['hostname'],$zone['account_id'],$zone['cf_id']]);
            $refresh=$recovered||$archived||$entry||$selected||$this->db->value("SELECT 1 FROM entries
                WHERE kind='cname' AND deleted_at IS NULL AND JSON_UNQUOTE(JSON_EXTRACT(targets,'$[0]'))=? LIMIT 1",[$op['hostname']]);
            if($refresh){
                // A 404 on the deleted ID says nothing about its siblings or a replacement.
                try{
                    $fresh=ObservedDns::records($this->currentSet($zone,$op['hostname']));
                    foreach($fresh as $row){
                        if($row['name']!==$op['hostname']||$row['id']===$op['record_id']){$fresh=null;break;}
                    }
                }catch(\Throwable){$fresh=null;}
            }
        }
        $this->db->writeWithRetry(function()use($op,$record,$archived,$refresh,$fresh,$selected,$recovered):void{
            if($op['action']==='delete'){(new DnsGuard($this->db))->finish('del'.$op['id']);}
            if($selected){(new DnsGuard($this->db))->protect('op'.$op['id'],(int)$op['zone_ref'],$selected);}
            $this->db->run("UPDATE dns_operations SET status='completed',last_error=NULL,
                options_json=CASE WHEN action='delete' THEN JSON_REMOVE(options_json,'$.worker_step') ELSE options_json END WHERE id=?",[$op['id']]);
            $cache=$this->db->one('SELECT records_json FROM zone_dns_snapshots WHERE zone_ref=? FOR UPDATE',[$op['zone_ref']]);
            if($cache){
                $rows=array_values(array_filter(json_decode($cache['records_json'],true),fn($r)=>$r['id']!==$op['record_id']
                    &&($fresh===null||$r['name']!==$op['hostname'])));
                if($record){$rows[]=$record;}
                $stale=$refresh&&$fresh===null;
                try{(new ZoneDns($this->db))->store((int)$op['zone_ref'],array_merge($rows,$fresh??[]));}
                catch(AppException $e){
                    if(!$refresh){throw $e;}
                    $stale=true;
                }
                if($stale){
                    (new ZoneDns($this->db))->markStale((int)$op['zone_ref']);
                    (new Audit($this->db))->write('worker','dns.refresh_pending','DNS 快照需要重新同步，主域名 #'.$op['zone_ref'],$archived?(int)$archived:null);
                }
            }
            (new Audit($this->db))->write('worker','dns.completed','原 DNS '.$op['action'].' 已读回确认：'.$op['hostname'].'，任务 #'.$op['id'].($recovered?'（只读恢复）':''));
        });
        if($selected&&$op['action']==='delete'&&$record===null){
            EntryHealth::finish($this->db,$this->cloud,$zone,$op['hostname'],$selected,'DNS #'.$op['id'],$fresh,'op'.$op['id']);
        }
        // A housekeeping failure must never retry a confirmed provider deletion.
        if($fresh!==null&&($archived||$entry)){
            try{
                $this->db->transaction(function()use($archived,$entry):void{
                    $unused=new UnusedResources($this->db);
                    if($archived){$unused->afterWithdrawal((int)$archived);}
                    if($entry){$unused->releaseEntry((int)$entry);}
                });
            }catch(\Throwable $error){
                error_log('Post-delete resource cleanup failed for DNS operation #'.$op['id'].' '.get_class($error));
            }
        }
    }
    private function preferred(array $op,array $zone,array $options,array $before):bool
    {
        $preference=new DnsPreference($this->db,$this->cloud);
        if(!$op['domain_id']){
            ObservedDns::assertSame($before,$this->currentSet($zone,$op['hostname']),$op['hostname']);
            $this->db->transaction(function()use($preference,$zone,$options,$op){
                $result=$preference->start($zone,$options['selected_record'],$options,$op['actor']);
                $options['prepared_version']=(int)$this->db->value('SELECT config_version FROM domains WHERE id=?',[$result['domain_id']]);
                $this->db->run("UPDATE dns_operations SET domain_id=?,job_id=?,options_json=?,status='waiting_domain',run_at=UTC_TIMESTAMP() WHERE id=?",
                    [$result['domain_id'],$result['job_id'],Validator::json($options),$op['id']]);
                (new AuditLinks($this->db))->assign((int)$op['id'],(int)$result['domain_id'],$result['job_id']?(int)$result['job_id']:null);
            });
            return true;
        }
        $domain=$this->db->one('SELECT * FROM domains WHERE id=? AND deleted_at IS NULL',[$op['domain_id']]);if(!$domain){throw new AppException('优选转换的本地记录不存在',409);}
        if($op['job_id']){
            $job=$this->db->one('SELECT * FROM jobs WHERE id=?',[$op['job_id']]);
            if(!$job||(int)$job['domain_id']!==(int)$domain['id']){
                throw new AppException('关联任务已变化，请在域名详情中核对',409);
            }
            if($job['stage']==='change_restore'&&$job['status']==='completed'){
                throw new AppException($job['last_error']?:'优选切换已撤销，请重新核对',409,'change_restored');
            }
            if(in_array($job['status'],['failed','needs_attention','cancelled'],true)){throw new AppException('优选任务需处理：'.($job['last_error']??$job['status']),409);}
            if($job['status']!=='completed'){$this->db->run("UPDATE dns_operations SET run_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 3 SECOND) WHERE id=?",[$op['id']]);return false;}
        }
        if($domain['status']!=='active'){throw new AppException('原有 SaaS 检查未就绪，原解析保持，需先处理检查结果',409);}
        // Once delegated, a completed change must never be submitted a second time.
        if(($job['kind']??null)!=='change'){
            $delegated=$this->db->transaction(function()use($preference,$domain,$options,$op){
                $changed=$preference->configure((int)$domain['id'],$options,$op['actor']);
                if(empty($changed['job_id'])){return false;}
                $this->db->run("UPDATE dns_operations SET job_id=?,run_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 3 SECOND) WHERE id=?",[$changed['job_id'],$op['id']]);
                (new AuditLinks($this->db))->assign((int)$op['id'],(int)$op['domain_id'],(int)$changed['job_id']);
                return true;
            });
            if($delegated){return true;}
        }
        // Refresh after the delegated domain task, while already holding this zone's DNS lock.
        try{(new ZoneDns($this->db))->refreshLocked($zone,$this->cloud,'worker');}
        catch(AppException $e){
            // The switch has already succeeded. A read failure must not requeue a cloud mutation.
            (new Audit($this->db))->write('worker','dns.refresh_pending','优选已切换，完整同步未完成，请重新同步全部 DNS',(int)$domain['id'],$op['job_id']?(int)$op['job_id']:null);
        }
        $this->db->writeWithRetry(function()use($op,$domain){
            $this->db->run("UPDATE dns_operations SET status='completed',last_error=NULL WHERE id=?",[$op['id']]);
            (new Audit($this->db))->write('worker','dns.preferred_completed','原有 DNS 已切换优选并验证：'.$op['hostname'],(int)$domain['id'],$op['job_id']?(int)$op['job_id']:null);
        });
        return true;
    }
}
