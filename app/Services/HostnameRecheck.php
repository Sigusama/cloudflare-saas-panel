<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{AppException,Database,Validator};

/** A receipt discounts only the archived provider ID. It never authorizes DNS writes. */
final class HostnameRecheck
{
    private const PREFIX='saas_absent_';

    public function __construct(private Database $db,private ?Cloud $cloud=null) {}

    public static function binding(array $d):string
    {
        return hash('sha256',serialize([(int)$d['id'],$d['hostname'],$d['deleted_at'],(int)$d['profile_id'],
            (int)$d['dns_account_id'],$d['dns_zone_id'],(int)$d['entry_id'],(int)$d['target_version'],
            $d['cf_hostname_id'],$d['remote_json'],$d['applied_config']]));
    }

    public static function receipts(Database $db,bool $lock=false):array
    {
        $items=[];
        $rows=$db->all("SELECT name,value FROM settings WHERE name LIKE 'saas!_absent!_%' ESCAPE '!' ORDER BY name".($lock?' FOR UPDATE':''));
        if(!$rows){return [];}
        $demo=$db->value("SELECT value FROM settings WHERE name='preview_mode'")==='1';
        foreach($rows as $row){
            $r=json_decode($row['value'],true);
            if(($r['demo']??null)===$demo&&is_int($r['domain']??null)&&$r['domain']>0
                &&is_string($r['name']??null)&&is_string($r['host']??null)&&is_int($r['dns']??null)
                &&is_string($r['binding']??null)&&is_string($r['nonce']??null)&&$r['nonce']!==''
                &&self::PREFIX.$r['domain']===$row['name']){$items[$r['domain']]=$r;}
        }
        return $items;
    }

    /** Positive observations, including partial pages, disprove old receipts.
     * Conditional removal makes a repeated observation idempotent. */
    public static function observed(Database $db,array $rows,?int $dnsZone=null):void
    {
        if(!$rows||!($receipts=self::receipts($db))){return;}
        $names=$ids=[];
        foreach($rows as $row){
            $names[strtolower(rtrim($row[$dnsZone===null?'hostname':'name']??'','.'))]=true;
            if($dnsZone===null){$ids[$row['id']??'']=true;}
        }
        foreach($receipts as $r){
            if(($dnsZone===null||$dnsZone===$r['dns'])&&(isset($names[$r['name']])||isset($ids[$r['host']]))){
                $refs??=new EntryReferences($db);
                self::revoke($db,$r,$refs);
            }
        }
    }

    /** Check the full receipt, including the issuance nonce, without relying
     * on a potentially case-insensitive database collation. */
    private static function removeExact(Database $db,array $r):bool
    {
        $key=self::PREFIX.$r['domain'];
        $raw=$db->value('SELECT value FROM settings WHERE name=? FOR UPDATE',[$key]);
        if(!is_string($raw)||json_decode($raw,true)!==$r){return false;}
        return $db->run('DELETE FROM settings WHERE name=? AND value=?',[$key,$raw])->rowCount()===1;
    }

    private static function revoke(Database $db,array $r,?EntryReferences $refs=null):void
    {
        $restores=($refs??new EntryReferences($db))->wouldRestoreProtection($r['domain']);
        if(self::removeExact($db,$r)&&$restores){
            (new Audit($db))->write('system','entry.protection_restored','云端资源重新出现或核验未通过，恢复入口保护 '.$r['name'],$r['domain']);
        }
    }

    /** Scope the change to this entry's previous references, then check
     * for other users after the entry and its alias have been archived. */
    public static function afterArchive(Database $db,array $domains):void
    {
        if(!$domains){return;}
        $receipts=self::receipts($db);
        $refs=new EntryReferences($db);
        foreach($domains as $domain){
            if(isset($receipts[$domain])&&$refs->retiredRelease($domain)){
                self::discardRetired($db,$receipts[$domain],$refs);
            }
        }
    }

    public static function discardRetired(Database $db,array $receipt,EntryReferences $refs):void
    {
        if(!$refs->retiredRelease($receipt['domain'])||!self::removeExact($db,$receipt)){
            throw new AppException('待清理的数据已变化，请重新预览',409,'cleanup_preview_changed');
        }
    }

    /** Scans provide suggestions only. Require the original accounts and both
     * successfully read zones, and reject another ID for the same name. */
    public function candidates(?int $scan=null):array
    {
        $rows=$this->db->all("SELECT d.id,d.hostname,d.entry_id,d.cf_hostname_id,d.remote_json,d.dns_account_id,d.dns_zone_id,
            e.name AS entry_name,p.account_id,p.zone_id,p.zone_name FROM domains d JOIN entries e ON e.id=d.entry_id
            JOIN profiles p ON p.id=d.profile_id WHERE d.adopted=1 AND d.deleted_at IS NOT NULL AND d.status='unmanaged'
            AND d.hostname_created=0 AND e.deleted_at IS NULL AND (d.cf_hostname_id IS NOT NULL OR d.remote_json IS NOT NULL)
            ORDER BY d.id DESC");
        if(!$rows){return [];}
        $hosts=$dns=$seen=[];
        if($scan!==null){
            $run=$this->db->one("SELECT demo,cursor_json FROM discovery_runs WHERE id=? AND state='completed'",[$scan]);
            if(!$run||!empty(json_decode($run['cursor_json'],true)['sync_errors'])
                ||(bool)$run['demo']!==($this->db->value("SELECT value FROM settings WHERE name='preview_mode'")==='1')){return [];}
            foreach($this->db->run('SELECT account_id,zone_id,read_saas,hostnames_status,hostnames_json,dns_status FROM discovery_zones WHERE run_id=?',[$scan]) as $z){
                $key=$z['account_id'].'/'.$z['zone_id'];
                if($z['dns_status']==='completed'){$dns[$key]=true;}
                if(!$z['read_saas']){continue;}
                foreach(json_decode($z['hostnames_json'],true,512,JSON_THROW_ON_ERROR) as $h){
                    $seen['name:'.$h['hostname']]=true;
                    $seen['id:'.$h['id']]=true;
                }
                if($z['hostnames_status']==='completed'){$hosts[$key]=true;}
            }
        }
        $refs=new EntryReferences($this->db);
        $items=[];
        foreach($rows as $row){
            $id=(int)$row['id'];
            $host=$row['cf_hostname_id']?:(json_decode($row['remote_json']??'{}',true)['id']??'');
            if(!$host||!$refs->reviewable($id)||$refs->historicalAdoption($id)){continue;}
            if($scan!==null&&(!isset($hosts[$row['account_id'].'/'.$row['zone_id']],$dns[$row['dns_account_id'].'/'.$row['dns_zone_id']])
                ||isset($seen['name:'.$row['hostname']])||isset($seen['id:'.$host]))){continue;}
            $items[]=['domain_id'=>$id,'hostname'=>$row['hostname'],'entry_id'=>(int)$row['entry_id'],
                'entry_name'=>$row['entry_name'],'saas_zone'=>$row['zone_name']];
        }
        return $items;
    }

    private static function changed():never
    {
        throw new AppException('原账号、主域名、入口或引用已变化，请同步 DNS 并重新核验',409,'recheck_changed');
    }

    private function zone(int $account,string $zone):array
    {
        $row=$this->db->one("SELECT z.id AS zone_ref,z.account_id,z.cf_id AS zone_id,z.name,a.token_encrypted,a.auth_type
            FROM zones z JOIN accounts a ON a.id=z.account_id WHERE z.account_id=? AND z.cf_id=? AND z.status='active'
            AND a.active=1 AND a.deleted_at IS NULL",[$account,$zone]);
        if(!$row||$row['zone_id']!==$zone||!preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',$zone)){self::changed();}
        $row['credential']=hash('sha256',$row['token_encrypted']);
        unset($row['token_encrypted']);
        return $row;
    }

    /** Read from the immutable adoption snapshot. Never take an account, zone,
     * hostname or provider path from the confirmation payload. */
    private function local(int $id,bool $released=false,bool $lock=false,bool $cleanup=false):array
    {
        $suffix=$lock?' FOR UPDATE':'';
        $previous=$this->db->value('SELECT value FROM settings WHERE name=?'.$suffix,[self::PREFIX.$id]);
        $d=$this->db->one("SELECT d.*,e.target_version,e.hostname AS alias_name,e.zone_ref,e.name AS entry_name,e.kind,e.targets,
            e.deleted_at AS entry_deleted,p.account_id,p.zone_id,p.zone_name
            FROM domains d JOIN entries e ON e.id=d.entry_id JOIN profiles p ON p.id=d.profile_id
            WHERE d.id=? AND d.adopted=1 AND d.deleted_at IS NOT NULL AND d.status='unmanaged' AND d.hostname_created=0".$suffix,[$id]);
        if(!$d||(!$released&&$d['entry_deleted'])){self::changed();}
        $cfg=json_decode($d['applied_config']??'{}',true);
        $remote=json_decode($d['remote_json']??'{}',true);
        $name=Validator::hostname($d['hostname']);
        $host=$d['cf_hostname_id']?:($remote['id']??null);
        $profile=$cfg['profile']??[];
        if(!is_string($host)||!preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',$host)||!is_array($remote)
            ||(!empty($remote['id'])&&$remote['id']!==$host)
            ||(isset($remote['hostname'])&&strtolower(rtrim($remote['hostname'],'.'))!==$name)
            ||(int)($cfg['entry']['id']??0)!==(int)$d['entry_id']
            ||(int)($profile['id']??0)!==(int)$d['profile_id']||(int)($profile['account_id']??0)!==(int)$d['account_id']
            ||($profile['zone_id']??null)!==$d['zone_id']||($profile['zone_name']??null)!==$d['zone_name']){self::changed();}
        $service=$this->zone((int)$d['account_id'],$d['zone_id']);
        $dns=$this->zone((int)$d['dns_account_id'],$d['dns_zone_id']);
        $health=new EntryHealth($this->db);
        $refs=$health->references();
        $demo=$this->db->value("SELECT value FROM settings WHERE name='preview_mode'")==='1';
        if(!$refs->reviewable($id)||$refs->historicalAdoption($id)!==$released||$service['name']!==$d['zone_name']
            ||!$health->vacant($name,(int)$dns['zone_ref'])
            ||$this->db->value("SELECT 1 FROM domains WHERE hostname=? AND deleted_at IS NULL",[$name])
            ||$this->db->value("SELECT 1 FROM dns_operations WHERE zone_ref=? AND hostname=? AND status<>'completed'",[$dns['zone_ref'],$name])
            ||$this->db->value("SELECT 1 FROM domain_changes WHERE domain_id=? AND status IN ('queued','applying','restoring','rollback_failed')",[$id])){
            self::changed();
        }
        // An exact lookup in the original zone cannot disprove a move to
        // another zone. Keep the newest completed observation for each source.
        if($this->db->value("SELECT 1 FROM discovery_items i JOIN discovery_zones z ON z.run_id=i.run_id AND z.zone_ref=i.zone_ref
            WHERE i.hostname=? AND z.zone_id<>? AND i.run_id=(
                SELECT MAX(other.run_id) FROM discovery_zones other JOIN discovery_runs r ON r.id=other.run_id
                WHERE other.zone_ref=i.zone_ref AND other.read_saas=1 AND other.hostnames_status='completed'
                AND r.state='completed' AND r.demo=?) LIMIT 1",[$name,$service['zone_id'],(int)$demo])){self::changed();}
        $checks=[[$dns,$name]];
        if($d['alias_name']){
            $alias=(new ZoneRecords($this->db))->zone((int)$d['zone_ref'],true);
            if(!$health->vacant($d['alias_name'],(int)$alias['id'])){self::changed();}
            $checks[]=[$this->zone((int)$alias['account_id'],$alias['cf_id']),$d['alias_name']];
        }
        $target=null;
        if($cleanup&&!$d['entry_deleted']&&($target=EntryHealth::target($d))){
            $owner=$health->owner($target);
            if(!$owner||!$health->vacant($target,(int)$owner['id'])){self::changed();}
            $checks[]=[$this->zone((int)$owner['account_id'],$owner['cf_id']),$target];
        }
        $cache=new ZoneDns($this->db);
        $revisions=[];
        foreach($checks as [$z]){$revisions[]=$cache->revision((int)$z['zone_ref']);}
        $binding=self::binding($d);
        $scan=$this->db->one('SELECT id,steps FROM discovery_runs WHERE demo=? ORDER BY id DESC LIMIT 1',[(int)$demo]);
        $signature=hash('sha256',serialize([$binding,$previous,$demo,$service,$checks,$revisions,$scan,$d['entry_name'],$d['entry_deleted']]));
        $view=['domain_id'=>$id,'hostname'=>$name,'entry_id'=>(int)$d['entry_id'],'entry_name'=>$d['entry_name'],
            'saas_zone'=>$service['name'],'dns_zone'=>$dns['name'],'hostname_id'=>$host,'demo'=>$demo];
        return compact('binding','signature','service','checks','target','name','host','demo','view');
    }

    private static function emptyList(array $result):void
    {
        $info=$result['result_info']??[];
        if(($result['success']??false)!==true||($result['result']??null)!==[]||!empty($result['errors'])
            ||($info['total_count']??null)!==0||!in_array($info['total_pages']??null,[0,1],true)
            ||($info['page']??1)!==1||($info['count']??0)!==0){
            throw new AppException('存在同名 SaaS 或 DNS，或云端结果不完整，已保留入口',409,'recheck_occupied');
        }
    }

    private function verify(array $plan):void
    {
        if(!$this->cloud){self::changed();}
        $z=$plan['service'];
        if($plan['demo']){
            $fixture=json_decode($this->db->value("SELECT value FROM settings WHERE name='demo_inventory_json'")?:'{}',true);
            $hosts=$fixture[$z['zone_ref']]['hosts']??null;
            if(!is_array($hosts)||!array_is_list($hosts)){self::changed();}
            foreach($hosts as $h){
                if(!isset($h['id'],$h['hostname'])||$h['id']===$plan['host']||strtolower(rtrim($h['hostname'],'.'))===$plan['name']){self::changed();}
            }
            foreach($plan['checks'] as [$zone,$name]){
                $records=$fixture[$zone['zone_ref']]['dns']??null;
                if(!is_array($records)||!array_is_list($records)){self::changed();}
                foreach($records as $r){
                    if(!isset($r['name'])||strtolower(rtrim($r['name'],'.'))===$name){self::changed();}
                }
            }
            return;
        }
        $client=$this->cloud->client((int)$z['account_id']);
        $path='/zones/'.$z['zone_id'].'/custom_hostnames';
        try{
            $client->request('GET',$path.'/'.$plan['host']);
            throw new AppException('原 SaaS 主机名仍存在，已保留入口',409,'recheck_occupied');
        }catch(AppException $e){
            if($e->status!==404||$e->errorCode!=='cloudflare_not_found'){throw $e;}
        }
        $page=['page'=>1,'per_page'=>50];
        self::emptyList($client->request('GET',$path,null,['hostname'=>$plan['name']]+$page));
        foreach($plan['checks'] as [$zone,$name]){
            $result=$this->cloud->client((int)$zone['account_id'])->request('GET','/zones/'.$zone['zone_id'].'/dns_records',null,['name'=>$name]+$page);
            if($name===$plan['target']&&($result['success']??false)===true&&is_array($result['result']??null)){
                // A positive address sighting also voids the old DNS deletion
                // receipt, even if the replacement vanishes before the next sync.
                $found=array_filter($result['result'],static fn($r)=>isset($r['name'],$r['type'])&&is_string($r['name'])
                    &&strtolower(rtrim($r['name'],'.'))===$name);
                if($found){
                    $this->db->writeWithRetry(fn()=>EntryHealth::observed($this->db,(int)$zone['zone_ref'],$found));
                }
            }
            self::emptyList($result);
        }
    }

    public function preview(string $actor,array $input,array &$session):array
    {
        unset($session['hostname_recheck']);
        $id=$input['domain_id']??null;
        if(!is_int($id)||$id<1||count($input)!==1){throw new AppException('请选择解除纳管的域名');}
        $plan=$this->local($id);
        $this->verify($plan);
        $token=bin2hex(random_bytes(24));
        $session['hostname_recheck']=compact('id','actor','token')+['signature'=>$plan['signature'],'expires'=>time()+300];
        return $plan['view']+['preview_token'=>$token];
    }

    public function confirm(string $actor,array $input,array &$session):array
    {
        $grant=$session['hostname_recheck']??null;
        if(($input['confirm']??null)!==true||!is_string($input['preview_token']??null)||count($input)!==2){
            throw new AppException('请先预览并确认解除保护',422);
        }
        if(!$grant||$grant['actor']!==$actor||$grant['expires']<=time()||!hash_equals($grant['token'],$input['preview_token'])){
            throw new AppException('预览已失效，请重新预览',409,'recheck_expired');
        }
        unset($session['hostname_recheck']);
        $id=$grant['id'];
        $plan=$this->local($id);
        if($plan['signature']!==$grant['signature']){self::changed();}
        $this->verify($plan);
        return $this->db->operationalLock(fn()=>$this->db->transaction(function()use($actor,$id,$grant){
            $p=$this->local($id,false,true);
            if($grant['expires']<=time()||$p['signature']!==$grant['signature']){self::changed();}
            $receipt=['domain'=>$id,'binding'=>$p['binding'],'demo'=>$p['demo'],'name'=>$p['name'],'host'=>$p['host'],
                'dns'=>(int)$p['checks'][0][0]['zone_ref'],'nonce'=>bin2hex(random_bytes(16))];
            $this->db->run('INSERT INTO settings(name,value) VALUES(?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)',
                [self::PREFIX.$id,Validator::json($receipt)]);
            (new Audit($this->db))->write($actor,'entry.protection_released','已核验原 SaaS、同名主机名与 DNS 均不存在，解除历史引用保护 '.$p['name'].' → #'.$p['view']['entry_id'],$id);
            return ['released'=>true]+$p['view'];
        }));
    }

    /** Revalidate only entries that rely on receipts. Network I/O precedes
     * the transaction. The returned check runs under its locks before archival. */
    public function guard(array $entries,bool $cleanup=false):\Closure
    {
        $proofs=[];
        if($entries&&($receipts=self::receipts($this->db))){
            $refs=new EntryReferences($this->db);
            foreach($entries as $entry){
                foreach($refs->releasedFor($entry) as $id){
                    if(isset($proofs[$id])){continue;}
                    $p=$this->local($id,true,false,$cleanup);
                    $receipt=$receipts[$id]??null;
                    try{$this->verify($p);}
                    catch(AppException $e){
                        if($receipt){$this->db->writeWithRetry(fn()=>self::revoke($this->db,$receipt));}
                        throw $e;
                    }
                    $proofs[$id]=$p['signature'];
                }
            }
        }
        return function()use($entries,$proofs,$cleanup){
            if(!$entries||(!$proofs&&!self::receipts($this->db))){return;}
            $refs=new EntryReferences($this->db);
            foreach($entries as $entry){
                foreach($refs->releasedFor($entry) as $id){
                    if(!isset($proofs[$id])||$proofs[$id]!==$this->local($id,true,true,$cleanup)['signature']){self::changed();}
                }
            }
        };
    }
}
