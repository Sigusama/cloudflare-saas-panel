<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{Database, Validator, AppException};

final class DomainService
{
    public function __construct(private Database $db) {}

    // A stopped switch keeps the previous configuration active and its change
    // resumable. Derive the UI marker without rewriting either state on reads.
    public const LATEST_JOB = ' LEFT JOIN jobs j ON j.id=(SELECT MAX(jj.id) FROM jobs jj WHERE jj.domain_id=d.id) ';
    public const PENDING_CHANGE_ID = "CASE WHEN d.status='active' AND d.deleted_at IS NULL
        AND j.kind='change' AND j.stage<>'change_restore' AND j.status IN ('needs_attention','failed')
        THEN (SELECT c.id FROM domain_changes c WHERE c.domain_id=d.id AND c.job_id=j.id
            AND c.status='applying' ORDER BY c.id DESC LIMIT 1) END";
    public const LIST_QUERY = 'SELECT d.*,p.name AS profile_name,e.name AS entry_name,o.name AS origin_name,
        j.id AS job_id,j.stage AS job_stage,j.status AS job_status,'.self::PENDING_CHANGE_ID.' AS pending_change_id
        FROM domains d JOIN profiles p ON p.id=d.profile_id JOIN entries e ON e.id=d.entry_id
        JOIN origins o ON o.id=d.origin_id'.self::LATEST_JOB;

    /** Called only after the full withdrawal succeeded. Retained Cloudflare objects keep their identity. */
    public function finishWithdrawal(array $domain,bool $archive,bool $releaseHostname):void
    {
        $status=$archive?'unmanaged':'rolled_back';
        $deleted=$archive?'UTC_TIMESTAMP()':'NULL';
        $clear=$releaseHostname||!$domain['cf_hostname_id']?',cf_hostname_id=NULL,hostname_created=0,remote_json=NULL':'';
        $this->db->run("UPDATE domains SET status=?,deleted_at=$deleted,hostname_status='not_required',
            ssl_status='not_required',cleanup_status='completed',diagnostic_json=NULL,next_check_at=NULL,
            last_error=NULL$clear WHERE id=?",[$status,$domain['id']]);
    }

    /** Older versions kept active status and stale snapshots on withdrawn rows. Never write on GET. */
    public static function normalizeWithdrawal(array $domain):array
    {
        if($domain['status']==='rolled_back'||($domain['status']==='unmanaged'&&!$domain['cf_hostname_id'])){
            $domain['hostname_status']=$domain['ssl_status']='not_required';
            $domain['diagnostic_json']=null;
            if(!$domain['cf_hostname_id']){$domain['remote_json']=null;}
        }
        return $domain;
    }
    public static function canRebuild(Database $db,array $row):bool
    {
        if((!$row['deleted_at']&&$row['status']!=='rolled_back')||$row['cf_hostname_id']||$row['adopted']){return false;}
        $last=$db->one('SELECT id,kind,status,context_json FROM jobs WHERE domain_id=? ORDER BY id DESC LIMIT 1',[$row['id']]);
        return $last&&(($last['status']==='completed'&&in_array($last['kind'],['remove','rollback'],true))
            ||DirectWithdrawal::confirmed($row,$last))
            &&!$db->value("SELECT id FROM managed_sources WHERE domain_id=? AND state<>'deleted'",[$row['id']])
            &&!$db->value("SELECT id FROM dns_changes WHERE domain_id=? AND state='planned'",[$row['id']]);
    }
    private function rebuild(array $old,array $snapshot,array $zone,bool $replace,string $actor):int
    {
        $id=(int)$old['id'];
        $job=$this->queue($id,'onboard','precheck');
        // Preserve the history for diagnosis, but never replay a previous installation's changes.
        $this->db->run("UPDATE dns_changes SET state='archived' WHERE domain_id=? AND state='applied'",[$id]);
        $this->db->run("UPDATE domain_changes SET status='archived' WHERE domain_id=? AND status IN ('queued','applying','failed','applied','restoring','rollback_failed')",[$id]);
        $this->db->run("UPDATE verification_records SET status='retained' WHERE domain_id=? AND status='present'",[$id]);
        $this->db->run("UPDATE domains SET profile_id=?,entry_id=?,origin_id=?,dns_account_id=?,dns_zone_id=?,deleted_at=NULL,
            status='queued',hostname_status='pending',ssl_status='pending',cleanup_status='pending',hostname_created=0,remote_json=NULL,
            last_error=NULL,diagnostic_json=NULL,next_check_at=NULL,replace_existing=?,applied_config=?,config_version=config_version+1 WHERE id=?",
            [$snapshot['profile']['id'],$snapshot['entry']['id'],$snapshot['origin']['id'],$zone['account_id'],$zone['cf_id'],$replace?1:0,Validator::json($snapshot),$id]);
        (new Audit($this->db))->write($actor,'domain.requeued','回滚后重新接入：'.$old['hostname'],$id,$job);
        return $job;
    }
    public function create(array $input, string $actor): array
    {
        return $this->db->transaction(function()use($input,$actor){
            // A single explicit source is allocated before the per-hostname savepoint.
            // Do not leave a reservation behind if that hostname was rejected.
            $this->db->pdo->exec('SAVEPOINT domain_batch');
            $result=$this->createBatch($input,$actor);
            if(!array_filter($result['items'],static fn($row)=>isset($row['domain_id']))){
                $this->db->pdo->exec('ROLLBACK TO SAVEPOINT domain_batch');
            }
            $this->db->pdo->exec('RELEASE SAVEPOINT domain_batch');
            return $result;
        });
    }
    private function createBatch(array $input,string $actor):array
    {
        $defaults=(new Settings($this->db))->read();
        $input=array_replace($defaults,$input);
        $names = $input['hostnames'] ?? [];
        if (is_string($names)) { $names = preg_split('/[\s,]+/', trim($names), -1, PREG_SPLIT_NO_EMPTY); }
        if (!is_array($names) || count($names) < 1 || count($names) > 50) { throw new AppException('每次提交 1 至 50 个域名'); }
        if (array_filter($names,static fn($name):bool=>!is_string($name))) { throw new AppException('域名列表必须只包含字符串'); }
        $replace=Validator::boolean($input['replace_existing']??false);
        $dnsMode=DnsMode::validate($input['dns_mode']??'preferred');
        $check=DomainConfig::checkOptions($input['check']??[],$defaults['check']);
        $profile = $this->db->one('SELECT * FROM profiles WHERE id=? AND active=1 AND deleted_at IS NULL', [(int)($input['profile_id'] ?? 0)]);
        $prefix=ManagedOrigin::prefix($input['source_prefix']??'');
        if($prefix!==''&&!isset($input['source_ip'])&&!isset($input['source_hostname'])){throw new AppException('请先填写回源 IP 或 CNAME 再指定前缀');}
        if($profile&&$dnsMode==='preferred'&&empty($profile['cname_target'])&&
            (empty($profile['fallback_origin'])||(!isset($input['source_ip'])&&!isset($input['source_hostname'])))){
            throw new AppException('未设置标准 CNAME，请选择优选目标并填写独立回源 IP 或 CNAME');
        }
        if(array_key_exists('source_ip',$input)&&array_key_exists('source_hostname',$input)){throw new AppException('回源 IP 和 CNAME 域名请选择一种');}
        if(array_key_exists('source_hostname',$input)){
            if(!$profile||count(array_unique($names))!==1){throw new AppException('指定 CNAME 回源时，每次提交一个域名并选择有效 CF 接入账号设置');}
            $input['origin_id']=(new ManagedOrigin($this->db))->selectHostname($profile,Validator::hostname(reset($names)),$input['source_hostname'],$prefix);
        }
        if (array_key_exists('source_ip',$input)) {
            if (!$profile||count(array_unique($names))!==1) { throw new AppException('指定源站 IP 时，每次提交一个域名并选择有效 SaaS 配置'); }
            $input['origin_id']=(new ManagedOrigin($this->db))->select($profile,Validator::hostname(reset($names)),$input['source_ip'],$prefix);
        }
        $origin = $this->db->one('SELECT * FROM origins WHERE id=? AND active=1 AND deleted_at IS NULL', [(int)($input['origin_id'] ?? 0)]);
        $entry = $this->db->one('SELECT * FROM entries WHERE id=? AND active=1 AND deleted_at IS NULL', [(int)($input['entry_id'] ?? 0)]);
        $account = $this->db->one('SELECT * FROM accounts WHERE id=? AND active=1 AND deleted_at IS NULL', [(int)($input['dns_account_id'] ?? 0)]);
        if (!$profile || !$origin || !$entry || !$account || (int)$origin['profile_id'] !== (int)$profile['id']) { throw new AppException('请选择可用且相互匹配的 SaaS、DNS 账号、入口及回源'); }
        $selection=(new DomainConfig($this->db))->capture(['profile_id'=>$profile['id'],'entry_id'=>$entry['id'],'origin_id'=>$origin['id']],null,null,$check);
        $selection['dns_mode']=$dnsMode;
        (new DomainConfig($this->db))->assertAvailable($selection,(int)$account['id']);
        $items = [];
        foreach (array_unique($names) as $raw) {
            $savepoint='domain_item_'.bin2hex(random_bytes(6));$this->db->pdo->exec('SAVEPOINT '.$savepoint);
            try {
                $hostname = Validator::hostname((string)$raw);
                (new EntryAlias($this->db))->assertBusiness($hostname,$selection);
                if ($dnsMode==='preferred'&&$hostname === $profile['zone_name']) { throw new AppException('接入域名不能等于 SaaS Zone 根域名'); }
                $zones = $this->db->all("SELECT * FROM zones WHERE account_id=? AND status='active' ORDER BY CHAR_LENGTH(name) DESC", [$account['id']]);
                $zone = null;
                foreach ($zones as $candidate) { if (Validator::zoneMatches($hostname, $candidate['name'])) { $zone = $candidate; break; } }
                if (!$zone) { throw new AppException('该 DNS 账号中没有匹配的 Zone，请先同步或更换账号'); }
                if (isset($input['dns_zone_id'])&&$input['dns_zone_id']!==$zone['cf_id']) { throw new AppException('该记录属于另一个更具体的 Zone，请进入对应主域名操作'); }
                $old = $this->db->one('SELECT * FROM domains WHERE hostname=?', [$hostname]);
                if ($old) {
                    $old=$this->db->one('SELECT * FROM domains WHERE id=? FOR UPDATE',[$old['id']]);
                    if($old['adopted']&&($old['deleted_at']||$old['status']==='rolled_back')){
                        throw new AppException('该域名使用已有 SaaS 配置，请在已有 SaaS 域名中重新核对并纳管',409);
                    }
                    if(self::canRebuild($this->db,$old)){
                        $newJob=$this->rebuild($old,$selection,$zone,$replace,$actor);
                        $items[]=['hostname'=>$hostname,'domain_id'=>(int)$old['id'],'job_id'=>$newJob,'reused'=>false];
                        $this->db->pdo->exec('RELEASE SAVEPOINT '.$savepoint);
                        continue;
                    }
                    foreach (['profile_id','dns_account_id','origin_id','entry_id'] as $key) { if ((int)$old[$key] !== (int)$input[$key]) { throw new AppException('域名已使用其他配置接入，请先查看已有配置', 409); } }
                    if (DnsMode::of((new DomainConfig($this->db))->applied($old))!==$dnsMode) { throw new AppException('该记录已有其他 DNS 模式，请编辑现有记录',409); }
                    if ($old['deleted_at']) {
                        // An explicitly retained remote resource can only be rejoined with matching settings.
                        $this->db->run("UPDATE domains SET deleted_at=NULL,status='rolled_back' WHERE id=?",[$old['id']]);
                        $old['status']='rolled_back';
                    }
                    if ($old['status']==='rolled_back') {
                        $newJob=$this->queue((int)$old['id'],'onboard','precheck');
                        $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json(['rejoined'=>true]),$newJob]);
                        $snapshot=(new DomainConfig($this->db))->capture($old,null,null,$check);
                        $snapshot['dns_mode']=$dnsMode;
                        $this->db->run("UPDATE domains SET status='queued',hostname_status='pending',ssl_status='pending',cleanup_status='pending',last_error=NULL,replace_existing=?,applied_config=? WHERE id=?",[$replace?1:0,Validator::json($snapshot),$old['id']]);
                        $items[]=['hostname'=>$hostname,'domain_id'=>(int)$old['id'],'job_id'=>$newJob,'reused'=>false];
                        (new Audit($this->db))->write($actor,'domain.requeued','回滚后重新接入：'.$hostname,(int)$old['id'],$newJob);
                        $this->db->pdo->exec('RELEASE SAVEPOINT '.$savepoint);
                        continue;
                    }
                    $job = $this->db->one('SELECT * FROM jobs WHERE domain_id=? ORDER BY id DESC LIMIT 1', [$old['id']]);
                    if($job&&in_array($job['status'],['failed','needs_attention','cancelled','paused'],true)){
                        throw new AppException('已有任务未完成，请在记录详情中查看日志、重试或清理 #'.$job['id'],409);
                    }
                    $items[] = ['hostname'=>$hostname,'domain_id'=>(int)$old['id'],'job_id'=>(int)($job['id'] ?? 0),'reused'=>true];
                    $this->db->pdo->exec('RELEASE SAVEPOINT '.$savepoint);
                    continue;
                }
                $id = $this->db->insert('INSERT INTO domains(hostname,profile_id,dns_account_id,dns_zone_id,entry_id,origin_id,replace_existing) VALUES(?,?,?,?,?,?,?)', [$hostname,$profile['id'],$account['id'],$zone['cf_id'],$entry['id'],$origin['id'],$replace?1:0]);
                $snapshot=(new DomainConfig($this->db))->capture(['profile_id'=>$profile['id'],'entry_id'=>$entry['id'],'origin_id'=>$origin['id']],null,null,$check);
                $snapshot['dns_mode']=$dnsMode;
                $this->db->run('UPDATE domains SET applied_config=? WHERE id=?',[Validator::json($snapshot),$id]);
                $job = $this->queue($id, 'onboard', 'precheck');
                (new Audit($this->db))->write($actor, 'domain.queued', '已提交接入：' . $hostname, $id, $job);
                $items[] = ['hostname'=>$hostname,'domain_id'=>$id,'job_id'=>$job,'reused'=>false];
                $this->db->pdo->exec('RELEASE SAVEPOINT '.$savepoint);
            } catch (AppException $e) {
                $this->db->pdo->exec('ROLLBACK TO SAVEPOINT '.$savepoint);$this->db->pdo->exec('RELEASE SAVEPOINT '.$savepoint);
                $items[] = ['hostname'=>(string)$raw,'error'=>$e->getMessage()];
            } catch (\PDOException $e) {
                if (in_array($e->errorInfo[1]??0,[1205,1213],true)) { throw new AppException('并发请求发生锁冲突，请使用相同幂等键稍后重试',503,'concurrent_request'); }
                if (!$this->db->duplicateKey($e)) { throw $e; }
                $this->db->pdo->exec('ROLLBACK TO SAVEPOINT '.$savepoint);$this->db->pdo->exec('RELEASE SAVEPOINT '.$savepoint);
                $existing=$this->db->one('SELECT * FROM domains WHERE hostname=? FOR UPDATE',[$hostname]);
                $same=$existing&&!(bool)$existing['deleted_at'];
                foreach(['profile_id','dns_account_id','entry_id','origin_id'] as $field){if($existing&&(int)$existing[$field]!==(int)$input[$field]){$same=false;}}
                if ($existing&&DnsMode::of((new DomainConfig($this->db))->applied($existing))!==$dnsMode) { $same=false; }
                if (!$same) { $items[]=['hostname'=>$hostname,'error'=>'域名由并发请求以其他配置创建，请检查'];continue; }
                $job=$this->db->one('SELECT id,status FROM jobs WHERE domain_id=? ORDER BY id DESC LIMIT 1',[$existing['id']]);
                if($job&&in_array($job['status'],['failed','needs_attention','cancelled','paused'],true)){
                    $items[]=['hostname'=>$hostname,'error'=>'已有任务未完成，请在记录详情中查看日志、重试或清理 #'.$job['id']];
                    continue;
                }
                $items[]=['hostname'=>$hostname,'domain_id'=>(int)$existing['id'],'job_id'=>(int)($job['id']??0),'reused'=>true];
            }
        }
        return ['items'=>$items];
    }
    public function queue(int $domain, string $kind, string $stage): int
    {
        $existing = $this->db->one("SELECT id FROM jobs WHERE domain_id=? AND status IN ('queued','waiting','paused','needs_attention','failed') ORDER BY id DESC LIMIT 1", [$domain]);
        if ($existing) { throw new AppException('该域名已有未完成任务，请先重试、恢复或回滚', 409); }
        return $this->db->insert('INSERT INTO jobs(domain_id,kind,stage) VALUES(?,?,?)', [$domain,$kind,$stage]);
    }
    /** Publish the accepted job in the caller's transaction. Prior jobs and their audits keep their errors. */
    private function markQueued(int $id,string $kind,array $context=[]):void
    {
        if($kind==='rollback'&&isset($context['cleanup_job_id'])){
            $this->db->run("UPDATE domains SET status='removing',next_check_at=NULL,last_error=NULL WHERE id=?",[$id]);
            return;
        }
        $status=match($kind){
            'onboard','inspect','revalidate','rollback'=>'queued',
            'change','change_rollback'=>'changing',
            'remove'=>'removing',
            // A diagnostic or renewal must not change the current serving state.
            'diagnose','renew'=>null,
        };
        $this->db->run('UPDATE domains SET status=COALESCE(?,status),last_error=NULL WHERE id=?',[$status,$id]);
    }
    /** Session-only log polling. Keep task metadata out of the public logs:read response. */
    public function logUpdates(int $id,array $filters):array
    {
        $scope=['domain_id'=>$id,'count_only'=>'1']+array_intersect_key($filters,array_flip(['job_id','errors_only','after_id']));
        $count=(new Audit($this->db))->page($scope,1,1);
        $sql='SELECT id,stage,status FROM jobs WHERE domain_id=?';
        $jobs=$this->db->all($sql.' ORDER BY id DESC LIMIT 30',[$id]);
        // A manually selected job may predate the latest 30.
        $selected=(int)($scope['job_id']??0);
        if($selected && !in_array($selected,array_column($jobs,'id'),true)){
            $older=$this->db->one($sql.' AND id=?',[$id,$selected]);
            if($older){$jobs[]=$older;}
        }
        return ['total'=>$count['total'],'latest_id'=>$count['latest_id'],'jobs'=>$jobs];
    }

    public function detail(int $id): array
    {
        $domain = $this->db->one('SELECT d.*,'.self::PENDING_CHANGE_ID.' AS pending_change_id
            FROM domains d'.self::LATEST_JOB.'WHERE d.id=?', [$id]);
        if (!$domain) { throw new AppException('域名不存在', 404); }
        $domain=self::normalizeWithdrawal($domain);
        $domain['jobs'] = $this->db->all('SELECT * FROM jobs WHERE domain_id=? ORDER BY id DESC LIMIT 30', [$id]);
        $domain['jobs']=array_map(JobPolicy::present(...),$domain['jobs']);
        $domain['verification_records'] = $this->db->all('SELECT * FROM verification_records WHERE domain_id=?', [$id]);
        $domain['changes'] = $this->db->all('SELECT * FROM dns_changes WHERE domain_id=? ORDER BY id DESC LIMIT 100', [$id]);
        $domain['applied_config']=(new DomainConfig($this->db))->applied($domain);
        $domain['dns_mode']=DnsMode::of($domain['applied_config']);
        $domain['configuration_changes']=$this->db->all('SELECT * FROM domain_changes WHERE domain_id=? ORDER BY id DESC LIMIT 30',[$id]);
        // Successful changes from older versions can still carry their previous error.
        // Preserve stored history on upgrade, including failures on rolled-back changes.
        foreach($domain['configuration_changes'] as &$change){
            if($change['status']==='applied'){$change['last_error']=null;}
        }
        unset($change);
        $domain['managed_sources']=$this->db->all('SELECT hostname,source_ip,source_hostname,state,created_at FROM managed_sources WHERE domain_id=? ORDER BY id',[$id]);
        $latest=$domain['jobs'][0]??null;
        $domain['moved_recovery']=$latest?(JobPolicy::context($latest)['moved_recovery']['phase']??null):null;
        $watch=$latest&&in_array($latest['status'],JobPolicy::FAILED,true)?JobPolicy::context($latest)['moved_watch']??null:null;
        $domain['moved_watch']=$watch?array_intersect_key($watch,array_flip(['status','polls','next_at','expires'])):null;
        $source=$latest?$this->failedSource($domain,$latest):null;
        $domain['recovery']=[
            'cleanup_job_id'=>$source,
            'can_rebuild'=>self::canRebuild($this->db,$domain),
            'writes'=>$source?$this->db->all("SELECT purpose,action,state,COUNT(*) AS total FROM dns_changes WHERE domain_id=? AND job_id=? GROUP BY purpose,action,state",[$id,$source]):[],
            'owned_hostname'=>$source&&!empty($domain['hostname_created'])&&!empty($domain['cf_hostname_id'])&&empty(JobPolicy::context($this->db->one('SELECT context_json FROM jobs WHERE id=?',[$source]))['rejoined']),
        ];
        return $domain;
    }
    /** Only a newly previewed plan may replace an unstarted, expired switch. */
    private function supersedeExpiredSwitch(int $id,string $actor):void
    {
        $job=$this->db->one("SELECT j.id,j.context_json,c.to_config FROM jobs j JOIN domain_changes c ON c.job_id=j.id AND c.domain_id=j.domain_id
            WHERE j.domain_id=? AND j.kind='change' AND j.stage='change_precheck' AND j.status IN ('needs_attention','failed')
            AND c.status='failed' AND c.remote_write_planned=0
            AND NOT EXISTS(SELECT 1 FROM dns_changes w WHERE w.job_id=j.id)
            ORDER BY j.id DESC LIMIT 1 FOR UPDATE",[$id]);
        if(!$job){return;}
        $ctx=JobPolicy::context($job);
        $target=json_decode($job['to_config'],true,512,JSON_THROW_ON_ERROR);
        if(!DnsMode::preferred($target)||isset($ctx['had_hostname'])||!empty($ctx['creation_pending'])){return;}
        // A target can also expire while a failed read is waiting for manual retry.
        $version=$this->db->value('SELECT routing_version FROM entries WHERE id=?',[$target['entry']['id']]);
        if($version&&(int)$version===($ctx['entry_version']??null)){return;}
        $this->db->run("UPDATE jobs SET status='cancelled' WHERE id=?",[$job['id']]);
        $this->db->run("UPDATE domain_changes SET status='abandoned' WHERE job_id=?",[$job['id']]);
        (new Audit($this->db))->write($actor,'change.superseded','优选目标已变更，已重新确认切换方案',$id,(int)$job['id']);
    }
    public function configure(int $id,array $input,string $actor,bool $preview=false):array
    {
        return $this->db->transaction(function()use($id,$input,$actor,$preview):array {
            $domain=$this->db->one('SELECT * FROM domains WHERE id=? AND deleted_at IS NULL FOR UPDATE',[$id]);
            if (!$domain) { throw new AppException('域名不存在',404); }
            if ($domain['status']!=='active') { throw new AppException('只有已接入的域名可以切换配置',409); }
            if (isset($input['expected_version'])&&(int)$input['expected_version']!==(int)$domain['config_version']) { throw new AppException('域名配置已更新，请刷新后重试',409,'version_conflict'); }
            $configs=new DomainConfig($this->db);$before=$configs->applied($domain);
            if (isset($input['type'])) {
                if (!in_array($input['type'],['A','AAAA','CNAME','preset'],true)) { throw new AppException('回源类型不正确'); }
                if ($input['type']==='preset') {
                    if (isset($input['source_ip'])||isset($input['source_hostname'])||empty($input['origin_id'])) { throw new AppException('预设模式请选择回源预设'); }
                } elseif($input['type']==='CNAME') {
                    if(!isset($input['source_hostname'])){throw new AppException('请填写 CNAME 回源域名');}
                } else {
                    $ip=Validator::publicIp($input['source_ip']??'');
                    if (($input['type']==='AAAA')!==str_contains($ip,':')) { throw new AppException('回源类型与源站 IP 不匹配'); }
                }
            }
            if(array_key_exists('source_ip',$input)&&array_key_exists('source_hostname',$input)){throw new AppException('回源 IP 和 CNAME 域名请选择一种');}
            $prefix=ManagedOrigin::prefix($input['source_prefix']??'');
            $origin=$before['origin'];
            if($prefix!==''&&!isset($input['source_hostname'])&&!isset($input['source_ip'])){
                if(isset($input['origin_id'])||!empty($origin['external_dns'])||empty($origin['source_ip'])&&empty($origin['source_hostname'])){
                    throw new AppException('请先填写回源 IP 或 CNAME 再指定前缀');
                }
                $field=!empty($origin['source_ip'])?'source_ip':'source_hostname';
                $input[$field]=$origin[$field];
            }
            $sameAlias=$prefix===''||$prefix.'.'.$before['profile']['zone_name']===$origin['hostname'];
            $managed=new ManagedOrigin($this->db);
            if(array_key_exists('source_hostname',$input)){
                $input['origin_id']=$sameAlias&&Validator::hostname($input['source_hostname'])===($origin['source_hostname']??null)
                    ?(int)$origin['id']:$managed->selectHostname($before['profile'],$domain['hostname'],$input['source_hostname'],$prefix);
            }
            if(array_key_exists('source_ip',$input)){
                $input['origin_id']=$sameAlias&&Validator::publicIp($input['source_ip'])===($origin['source_ip']??null)
                    ?(int)$origin['id']:$managed->select($before['profile'],$domain['hostname'],$input['source_ip'],$prefix);
            }
            $target=$configs->capture($domain,(int)($input['entry_id']??$domain['entry_id']),(int)($input['origin_id']??$domain['origin_id']),DomainConfig::checkOptions($input['check']??[],$before['check']));
            if (array_key_exists('dns_mode',$input)&&!array_intersect(['entry_id','origin_id','source_ip','source_hostname','check'],array_keys($input))) { $target=$before; }
            $target['dns_mode']=DnsMode::validate($input['dns_mode']??DnsMode::of($before));
            (new EntryAlias($this->db))->assertBusiness($domain['hostname'],$target);
            if (DnsMode::preferred($target)&&$domain['hostname']===$target['profile']['zone_name']) { throw new AppException('SaaS Zone 根域名不能使用优选接入'); }
            $configs->assertAvailable($target,(int)$domain['dns_account_id']);
            if (DomainConfig::equivalent($before,$target)) { return ['changed'=>false,'domain_id'=>$id,'config_version'=>(int)$domain['config_version']]; }
            $routing=(new RemovalDns($this->db))->baseline($domain);
            $entryVersion=(int)$this->db->value('SELECT routing_version FROM entries WHERE id=?',[$target['entry']['id']]);
            $signature=hash('sha256',Validator::json([$routing,$target['profile'],$target['entry'],$entryVersion,$target['dns_mode'],$prefix]));
            if(isset($input['expected_rrset'])&&$signature!==$input['expected_rrset']){
                throw new AppException('域名配置已更新，请刷新后重试',409,'version_conflict');
            }
            // BulkRecords rolls back the entire per-item transaction during preview.
            if($preview||isset($input['expected_rrset'])){$this->supersedeExpiredSwitch($id,$actor);}
            $job=$this->queue($id,'change','change_precheck');
            $change=$this->db->insert('INSERT INTO domain_changes(domain_id,job_id,from_config,to_config) VALUES(?,?,?,?)',[$id,$job,Validator::json($before),Validator::json($target)]);
            $context=['change_id'=>$change,'approved_routing'=>$routing,'source_config_version'=>(int)$domain['config_version'],'replace_existing'=>Validator::boolean($input['replace_existing']??false),'preserve_dns_until_ready'=>Validator::boolean($input['preserve_dns_until_ready']??false)];
            if(DnsMode::preferred($target)){$context['entry_version']=$entryVersion;}
            if(isset($input['approved_dns'])){if(!is_array($input['approved_dns'])){throw new AppException('DNS 确认基线格式不正确');}$context['approved_dns']=$input['approved_dns'];}
            $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($context),$job]);
            $this->markQueued($id,'change');
            (new Audit($this->db))->write($actor,'domain.change_queued','切换 DNS 模式/入口/回源：'.$target['dns_mode'].'，变更 #'.$change,$id,$job);
            return ['changed'=>true,'domain_id'=>$id,'job_id'=>$job,'change_id'=>$change,'expected_rrset'=>$signature];
        });
    }
    /** A failed first installation must never run normal active-record deletion. */
    private function failedSource(array $domain,array $latest):?int
    {
        if(!in_array($latest['status'],['failed','needs_attention','cancelled'],true)){return null;}
        $context=JobPolicy::context($latest);
        if($latest['kind']==='rollback'&&isset($context['cleanup_job_id'])){return (int)$context['cleanup_job_id'];}
        if($latest['kind']==='onboard'||($domain['adopted']&&!empty($context['inventory_run_id'])&&in_array($latest['kind'],['inspect','revalidate'],true))){
            return (int)$latest['id'];
        }
        return null;
    }
    private function cleanupPending(array $job):bool
    {
        return $job['kind']==='rollback'&&isset(JobPolicy::context($job)['cleanup_job_id'])
            &&in_array($job['status'],['queued','waiting','paused'],true);
    }
    private function queueCleanup(int $id,int $source,bool $delete,string $actor):array
    {
        $this->db->run("UPDATE jobs SET status='cancelled' WHERE domain_id=? AND status IN ('failed','needs_attention')",[$id]);
        $job=$this->queue($id,'rollback','rollback');
        $context=['cleanup_job_id'=>$source,'delete_after_cleanup'=>$delete];
        $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($context),$job]);
        $this->markQueued($id,'rollback',$context);
        (new Audit($this->db))->write($actor,'domain.cleanup_queued',($delete?'清理后删除记录':'撤销并清理').' #'.$source,$id,$job);
        return ['domain_id'=>$id,'job_id'=>$job,'cleanup_job_id'=>$source];
    }
    private function retryRestored(array $domain,array $job,string $actor):array
    {
        $context=JobPolicy::manualRetry(JobPolicy::context($job));
        $change=$this->db->one("SELECT * FROM domain_changes WHERE job_id=? AND domain_id=? AND status='rolled_back'",[$job['id'],$domain['id']]);
        if(!$change||empty($context['automatic'])||!DomainConfig::equivalent(json_decode($change['from_config'],true),(new DomainConfig($this->db))->applied($domain))){
            throw new AppException('当前配置已变化，请重新预览切换方案',409);
        }
        $to=json_decode($change['to_config'],true);
        if(DnsMode::preferred($to)){
            (new EntryAlias($this->db))->assertRoutingVersion((int)$to['entry']['id'],$context['entry_version']??null);
        }
        $plan=['entry_id'=>$to['entry']['id'],'origin_id'=>$to['origin']['id'],'dns_mode'=>DnsMode::of($to),'check'=>$to['check']];
        if(isset($context['approved_dns'])){$plan['approved_dns']=$context['approved_dns'];}
        $next=$this->configure((int)$domain['id'],$plan,$actor);
        $created=$this->db->one('SELECT to_config FROM domain_changes WHERE id=?',[$next['change_id']??0]);
        if(!$created||!DomainConfig::equivalent(json_decode($created['to_config'],true),$to)){
            throw new AppException('当前配置已变化，请重新预览切换方案',409);
        }
        $newContext=JobPolicy::context($this->db->one('SELECT context_json FROM jobs WHERE id=?',[$next['job_id']]));
        $newContext['manual_retry_at']=$context['manual_retry_at'];
        $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($newContext),$next['job_id']]);
        return ['job_id'=>$next['job_id']];
    }
    public function action(int $id, string $action, string $actor,?int $expectedJob=null,?string $expectedStatus=null,bool $fromDns=false,?string $restoreProof=null): array
    {
        return $this->db->transaction(function () use ($id,$action,$actor,$expectedJob,$expectedStatus,$fromDns,$restoreProof): array {
            $domain = $this->db->one('SELECT * FROM domains WHERE id=? FOR UPDATE', [$id]);
            if (!$domain||$domain['deleted_at']) { throw new AppException('域名不存在或已移除管理', 404); }
            $job = $this->db->one('SELECT * FROM jobs WHERE domain_id=? ORDER BY id DESC LIMIT 1', [$id]);
            if (!$job) { throw new AppException('任务不存在', 404); }
            if($restoreProof!==null&&($action!=='retry'||$expectedJob===null||$expectedStatus!=='needs_attention')){
                throw new AppException('关联任务已变化，请在域名详情中核对',409);
            }
            $stopMoved=$action==='cancel'&&MovedRecovery::pending($job)&&in_array($job['status'],JobPolicy::FAILED,true);
            if(MovedRecovery::pending($job)&&!$stopMoved&&!in_array($action,['retry','resume'],true)){
                throw new AppException('请先完成主机名恢复并核对临时解析',409,'moved_pending');
            }
            if(($expectedJob!==null&&$expectedJob!==(int)$job['id'])||($expectedStatus!==null&&$expectedStatus!==$job['status'])){throw new AppException('关联任务已变化，请在域名详情中核对',409);}
            if(($this->cleanupPending($job)&&$action==='rollback')||
                ($action==='diagnose'&&($domain['status']==='rolled_back'||$this->failedSource($domain,$job)!==null))){
                throw new AppException('当前记录处于撤销流程，请在详情中核对任务状态',409,'cleanup_required');
            }
            if($action==='cancel'&&$job['stage']==='change_origin'&&!(JobPolicy::context($job)['origin_readback']['confirmed']??true)){
                throw new AppException('回源仍待核验，请在域名详情核对后放弃本次变更',409,'origin_unconfirmed');
            }
            if ($action === 'pause') {
                if (!in_array($job['status'], ['queued','waiting'], true)) { throw new AppException('当前任务不能暂停', 409); }
                $this->db->run("UPDATE jobs SET status='paused' WHERE id=?", [$job['id']]);
            } elseif ($action==='cancel') {
                if (in_array($job['status'],['completed','cancelled'],true)) { throw new AppException('任务已经结束',409); }
                if($stopMoved){
                    $context=JobPolicy::context($job);
                    $context['moved_abandoned']=$context['moved_recovery'];
                    unset($context['moved_recovery']);
                    $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($context),$job['id']]);
                    (new Audit($this->db))->write($actor,'saas.recovery_abandoned','已停止主机名恢复，保留云端现状，请核对当前 CNAME',$id,(int)$job['id']);
                }
                $this->db->run("UPDATE jobs SET status='cancelled',last_error='管理员取消；已执行变更保留，可回滚' WHERE id=?",[$job['id']]);
                $this->db->run("UPDATE domains SET status='needs_attention',last_error='任务已取消，已执行变更保留，可回滚' WHERE id=?",[$id]);
                $this->db->run("UPDATE domain_changes SET status='failed',last_error='任务已取消' WHERE job_id=? AND status NOT IN ('applied','rolled_back')",[$job['id']]);
            } elseif (in_array($action, ['retry','resume'], true)) {
                if($action==='retry'&&$job['kind']==='change'&&$job['stage']==='change_restore'&&$job['status']==='completed'&&$job['last_error']){
                    $next=$this->retryRestored($domain,$job,$actor);
                    if(!$fromDns){DnsOperations::followDomain($this->db,$id,(int)$job['id'],$actor,(int)$next['job_id']);}
                    return $next;
                }
                if($action==='retry'&&self::canRebuild($this->db,$domain)){
                    $zone=['cf_id'=>$domain['dns_zone_id'],'account_id'=>$domain['dns_account_id']];
                    return ['job_id'=>$this->rebuild($domain,(new DomainConfig($this->db))->applied($domain),$zone,false,$actor)];
                }
                if (!in_array($job['status'], ['paused','needs_attention','failed'], true)) { throw new AppException('当前任务不需要恢复', 409); }
                // Explicit retries can also repair imports that failed on versions with inspect-only jobs.
                $context=json_decode($job['context_json']??'{}',true);
                if($restoreProof!==null){
                    if(!isset($context['restore_review']['fingerprint'])||!hash_equals($context['restore_review']['fingerprint'],$restoreProof)){
                        throw new AppException('DNS 快照已更新，请重新选择后预览',409,'dns_version_conflict');
                    }
                    $context['restore_approval']=$restoreProof;
                    (new Audit($this->db))->write($actor,'dns.restore_approved','确认恢复记录 #'.$context['restore_review']['change_id'],$id,(int)$job['id']);
                }elseif($job['status']!=='paused'){
                    unset($context['restore_approval']);
                }
                MovedRecovery::prepareRetry($context,$domain,$job);
                $restart=$job['status']!=='paused';
                // Ordinary retry never revives an unused authorization.
                if($restart||$action==='retry'){unset($context['origin_readback']['rewrite']);}
                if($restart&&$job['kind']==='change'&&$job['stage']!=='change_restore'){
                    $to=$this->db->value('SELECT to_config FROM domain_changes WHERE job_id=? AND domain_id=?',[$job['id'],$id]);
                    if($to){
                        $target=json_decode($to,true,512,JSON_THROW_ON_ERROR);
                        if(DnsMode::preferred($target)){
                            (new EntryAlias($this->db))->assertRoutingVersion((int)$target['entry']['id'],$context['entry_version']??null);
                        }
                    }
                }
                if($restart){$context=JobPolicy::manualRetry($context);}
                if($restart&&!empty($domain['adopted'])&&!empty($context['inventory_run_id'])
                    &&in_array($job['kind'],['inspect','revalidate'],true)){
                    $remote=json_decode($domain['remote_json']??'{}',true);
                    $reason=$remote['ssl']['retry_reason']??SaasProvision::retryReason($remote);
                    if($reason||$job['kind']==='revalidate'){
                        $this->db->run("UPDATE jobs SET kind='revalidate',stage=?,checks=0 WHERE id=?",[$reason?'refresh_ssl':'verify_ssl',$job['id']]);
                    }
                }
                $this->db->run("UPDATE jobs SET status='queued',attempts=?,checks=?,context_json=?,last_error=NULL,run_at=UTC_TIMESTAMP() WHERE id=?",
                    [$restart?0:$job['attempts'],$restart?0:$job['checks'],Validator::json($context),$job['id']]);
                if($job['kind']==='change'&&$job['stage']!=='change_restore'){
                    $this->db->run("UPDATE domain_changes SET last_error=NULL WHERE domain_id=? AND job_id=? AND status='applying'",[$id,$job['id']]);
                }
                $this->markQueued($id,$job['kind'],$context);
                if(!$fromDns){DnsOperations::followDomain($this->db,$id,(int)$job['id'],$actor);}
            } elseif ($action === 'rollback') {
                $readback=JobPolicy::context($job)['origin_readback']??null;
                if($readback&&(!$readback['confirmed']||($readback['stage']==='change_restore'&&$job['status']!=='completed'))){
                    throw new AppException('请先重试原任务核对回源，不能重复提交回滚',409,'origin_unconfirmed');
                }
                $source=$this->failedSource($domain,$job);
                if($source!==null){return $this->queueCleanup($id,$source,false,$actor);}
                if(!empty($domain['adopted'])&&!$this->db->value('SELECT id FROM domain_changes WHERE domain_id=?',[$id])){throw new AppException('纳管尚未改动云端，无接入前解析可回滚；可选择仅移除面板管理',409);}
                if ($job['kind'] === 'rollback' && $job['status'] === 'completed') { throw new AppException('任务已经回滚', 409); }
                $this->db->run("UPDATE jobs SET status='cancelled' WHERE domain_id=? AND status NOT IN ('completed','cancelled')", [$id]);
                $change=$this->db->one("SELECT * FROM domain_changes WHERE domain_id=? AND status IN ('queued','applying','failed','applied','restoring','rollback_failed') ORDER BY id DESC LIMIT 1",[$id]);
                if ($change) {
                    $before=(new DomainConfig($this->db))->applied($domain);
                    if ($change['status']==='applied'&&!DomainConfig::equivalent($before,json_decode($change['to_config'],true))) { throw new AppException('该变更不是当前生效配置，不能跨版本回滚',409); }
                    (new DomainConfig($this->db))->assertAvailable(json_decode($change['from_config'],true,512,JSON_THROW_ON_ERROR),(int)$domain['dns_account_id']);
                    $job['id']=$this->queue($id,'change_rollback','change_restore');
                    $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json(['change_id'=>(int)$change['id'],'restore_source_job'=>(int)$change['job_id'],'automatic'=>false]),$job['id']]);
                    $this->db->run("UPDATE domain_changes SET status='restoring' WHERE id=?",[$change['id']]);
                    $this->markQueued($id,'change_rollback');
                } else {
                    $job['id']=$this->queue($id,'rollback','rollback');
                    $this->markQueued($id,'rollback');
                }
            } elseif ($action === 'diagnose') {
                $job['id'] = $this->queue($id,'diagnose','diagnose');
                $this->markQueued($id,'diagnose');
            } else { throw new AppException('不支持的操作', 404); }
            (new Audit($this->db))->write($actor, 'domain.' . $action, '提交操作：' . $action, $id, (int)$job['id']);
            return ['job_id'=>(int)$job['id']];
        });
    }
    public function remove(int $id,array $input,string $actor,?DnsReferences $reviewer=null):array
    {
        return $this->db->transaction(function()use($id,$input,$actor,$reviewer):array {
            $domain=$this->db->one('SELECT * FROM domains WHERE id=? AND deleted_at IS NULL FOR UPDATE',[$id]);
            if (!$domain) { throw new AppException('域名不存在或已移除管理',404); }
            if (isset($input['expected_version'])&&(int)$input['expected_version']!==(int)$domain['config_version']) { throw new AppException('记录版本已更新，请刷新后再删除',409,'version_conflict'); }
            $mode=(string)($input['mode']??'');
            if (!in_array($mode,['delete_records','forget','restore','delete_remote'],true)) { throw new AppException('移除方式必须是 delete_records、forget、restore 或 delete_remote'); }
            $last=$this->db->one('SELECT * FROM jobs WHERE domain_id=? ORDER BY id DESC LIMIT 1',[$id]);
            if($last&&MovedRecovery::pending($last)){throw new AppException('请先完成主机名恢复并核对临时解析',409,'moved_pending');}
            if($last&&$this->cleanupPending($last)){
                throw new AppException('当前记录处于撤销流程，请在详情中核对任务状态',409,'cleanup_required');
            }
            $source=$last?$this->failedSource($domain,$last):null;
            if(($input['remove_entry_ids']??[])!==[]&&($mode!=='delete_records'||$source!==null||$domain['status']==='rolled_back')){
                throw new AppException('仅确认删除当前解析时可同时移除入口');
            }
            if(isset($input['expected_job_id'])&&(!$last||(int)$input['expected_job_id']!==(int)$last['id']||(!$source&&$domain['status']!=='rolled_back'))){
                throw new AppException('关联任务已变化，请在域名详情中核对',409);
            }
            if($domain['status']==='rolled_back'&&$last&&$last['kind']==='rollback'&&$last['status']==='completed'){
                // The original records may already be live again. Never delete them on dismissal.
                $this->db->run("UPDATE domains SET deleted_at=UTC_TIMESTAMP(),status='unmanaged',next_check_at=NULL WHERE id=?",[$id]);
                (new UnusedResources($this->db))->afterWithdrawal($id);
                (new Audit($this->db))->write($actor,'domain.removed','移除已撤销的本地记录，保留已恢复的解析',$id,(int)$last['id']);
                return ['domain_id'=>$id,'removed'=>true];
            }
            if($source!==null){
                if(in_array($mode,['delete_records','delete_remote'],true)){
                    return $this->queueCleanup($id,$source,true,$actor);
                }
                if($mode==='restore'||($mode==='forget'&&($domain['hostname_created']||!empty(JobPolicy::context($last)['creation_pending'])
                    ||$this->db->value("SELECT id FROM dns_changes WHERE job_id=? AND state IN ('planned','applied')",[$source])
                    ||$this->db->value("SELECT id FROM managed_sources WHERE domain_id=? AND state<>'deleted' AND after_json IS NOT NULL",[$id])))){
                    throw new AppException('失败任务仍有待清理的资源，请先撤销并清理或删除记录',409,'cleanup_required');
                }
            }
            if ($mode==='forget') {
                if($last){(new DirectWithdrawal($this->db))->rememberForget($last);}
                $this->db->run("UPDATE jobs SET status='cancelled' WHERE domain_id=? AND status NOT IN ('completed','cancelled')",[$id]);
                $this->db->run("UPDATE domain_changes SET status='abandoned',last_error='已移除面板管理，云端变更保留' WHERE domain_id=? AND status IN ('queued','applying','failed','restoring','rollback_failed')",[$id]);
                $this->db->run("UPDATE domains SET deleted_at=UTC_TIMESTAMP(),status='unmanaged',next_check_at=NULL WHERE id=?",[$id]);
                (new Audit($this->db))->write($actor,'domain.unmanaged','仅移除面板管理，DNS 和云端主机名保留',$id);
                return ['domain_id'=>$id,'removed'=>true,'mode'=>$mode];
            }
            $context=['mode'=>$mode];
            $result=['domain_id'=>$id,'mode'=>$mode];
            if($mode==='delete_records'){
                if(!$reviewer){
                    $zone=$this->db->one('SELECT id,account_id,cf_id,name FROM zones WHERE account_id=? AND cf_id=?',[$domain['dns_account_id'],$domain['dns_zone_id']]);
                    if(!$zone){throw new AppException('主域名不存在或已移除',404);}
                    $reviewer=new DnsReferences($this->db,$zone);
                }
                $context+=DnsReferences::confirm($reviewer->review($domain['hostname']),$input,$actor);
                $context['remove_dns']=(new RemovalDns($this->db))->baseline($domain);
                $result['expected_rrset']=RemovalDns::signature($context['remove_dns']);
                if(!empty($context['entry_cleanup'])){
                    if(!$context['remove_dns']||!isset($input['expected_rrset'])){throw new AppException('请重新预览并确认 DNS 引用后再删除',409,'dns_references_changed');}
                }
                if(isset($input['expected_rrset'])&&(!is_string($input['expected_rrset'])||!hash_equals($result['expected_rrset'],$input['expected_rrset']))){
                    throw new AppException('DNS 快照已更新，请重新选择后预览',409,'dns_version_conflict');
                }
            }
            $job=$this->queue($id,'remove','remove');
            $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($context),$job]);
            $this->markQueued($id,'remove');
            (new Audit($this->db))->write($actor,'domain.remove_queued','提交移除任务：'.$mode,$id,$job);
            return $result+['job_id'=>$job];
        });
    }
}
