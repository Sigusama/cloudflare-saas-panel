<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{Database,Validator,AppException};

/** Immutable, per-business-hostname source aliases. Visitor DNS is handled separately. */
final class ManagedOrigin
{
    public function __construct(private Database $db) {}

    public static function prefix(mixed $value):string
    {
        if(!is_string($value)){throw new AppException('回源前缀必须是字符串');}
        $prefix=strtolower(trim($value));
        if($prefix!==''&&!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',$prefix)){
            throw new AppException('回源前缀只能填写 1 至 63 位字母、数字或连字符，不能以连字符开头或结尾');
        }
        return $prefix;
    }
    public static function generatedPrefix(array $profile,string $hostname,?string $ip,?string $source):string
    {
        return 'src-'.substr(hash('sha256',$profile['id'].'|'.$hostname.'|'.($ip??('cname|'.$source))),0,24);
    }
    public function select(array $profile,string $hostname,mixed $input,mixed $prefix=''): int
    {
        $ip=Validator::publicIp($input);
        return $this->selectSource($profile,$hostname,$ip,null,self::prefix($prefix));
    }
    public function selectHostname(array $profile,string $hostname,mixed $input,mixed $prefix=''):int
    {
        if(!is_string($input)){throw new AppException('CNAME 回源必须是域名');}
        $source=Validator::hostname($input);
        if(filter_var($source,FILTER_VALIDATE_IP)||$source===$hostname){throw new AppException('CNAME 回源需填写其他源站域名，不能填 IP 或业务域名自身');}
        return $this->selectSource($profile,$hostname,null,$source,self::prefix($prefix));
    }
    private function selectSource(array $profile,string $hostname,?string $ip,?string $source,string $prefix):int
    {
        $selection=$this->checkSource($profile,$hostname,$ip,$source,$prefix);
        [$alias,$existing]=$selection;
        if($existing!==null){return $existing;}
        if(isset($selection[2])){
            $this->db->run('UPDATE origins SET deleted_at=UTC_TIMESTAMP(),active=0 WHERE id=?',[$selection[2]]);
        }
        return $this->db->insert("INSERT INTO origins(name,profile_id,mode,hostname,source_ip,source_hostname) VALUES(?,?,'custom',?,?,?)",[mb_substr($hostname.' → '.($ip??$source),0,100),$profile['id'],$alias,$ip,$source]);
    }

    /** Check a normalized source without allocating an origin during a DNS preview. */
    public function checkSource(array $profile,string $hostname,?string $ip,?string $source,string $prefix):array
    {
        if($prefix===''){$prefix=self::generatedPrefix($profile,$hostname,$ip,$source);}
        $alias=Validator::hostname($prefix.'.'.$profile['zone_name']);
        if(in_array($alias,[$hostname,$profile['fallback_origin'],$profile['cname_target']],true)
            ||$this->db->value('SELECT id FROM entries WHERE hostname=? AND deleted_at IS NULL',[$alias])
            ||$this->db->value('SELECT id FROM domains WHERE hostname=? AND deleted_at IS NULL',[$alias])){
            throw new AppException('回源前缀与业务域名、入口或默认回源冲突，请换一个前缀',409);
        }
        if($source===$alias){throw new AppException('CNAME 回源不能指向自身代理别名');}
        $old=$this->db->one('SELECT id,source_ip,source_hostname,external_dns_json FROM origins WHERE profile_id=? AND hostname=? AND deleted_at IS NULL',[$profile['id'],$alias]);
        if ($old) {
            if(!$old['external_dns_json']&&($old['source_ip']||$old['source_hostname'])&&($old['source_ip']!==$ip||$old['source_hostname']!==$source)){
                $previous=$this->db->one('SELECT * FROM domains WHERE hostname=? AND origin_id=?',[$hostname,$old['id']]);
                if($previous&&DomainService::canRebuild($this->db,$previous)
                    &&!$this->db->value('SELECT id FROM domains WHERE origin_id=? AND id<>? AND deleted_at IS NULL',[$old['id'],$previous['id']])
                    &&!$this->db->value("SELECT id FROM managed_sources WHERE hostname=? AND state<>'deleted'",[$alias])){
                    return [$alias,null,(int)$old['id']];
                }
            }
            if ($old['source_ip']!==$ip||$old['source_hostname']!==$source
                ||$this->db->value('SELECT id FROM domains WHERE origin_id=? AND hostname<>? AND deleted_at IS NULL',[$old['id'],$hostname])
                ||$this->db->value("SELECT s.id FROM managed_sources s JOIN domains d ON d.id=s.domain_id WHERE s.hostname=? AND s.state<>'deleted' AND d.hostname<>?",[$alias,$hostname])) {
                throw new AppException('回源前缀已被占用，请更换或重新生成',409);
            }
            return [$alias,(int)$old['id']];
        }
        return [$alias,null];
    }

    public function verify(array $domain,array $config,Cloud $cloud):void
    {
        try{
            OriginCheck::fallback($cloud,$config['profile']);
            $this->preflight($domain,$config,$cloud,true);
        }catch(AppException $e){
            if(!in_array($e->status,[409,422],true)){throw $e;}
            throw new AppException($e->getMessage(),409,'dns_external_change');
        }
    }
    public function preflight(array $domain,array $config,Cloud $cloud,bool $requireApplied=false):void
    {
        $origin=$config['origin'];$profile=$config['profile'];
        if(!empty($origin['external_dns'])){ObservedDns::verifySource($origin,$cloud);return;}
        if(empty($origin['source_ip'])&&empty($origin['source_hostname'])){
            OriginCheck::validate($this->db,$cloud,$profile,$origin,false);
            return;
        }
        $prior=$this->db->one("SELECT * FROM managed_sources WHERE domain_id=? AND hostname=? AND state<>'deleted'",[$domain['id'],$origin['hostname']]);
        $expected=$prior?json_decode($prior['after_json']??'null',true):null;
        $records=$cloud->dns((int)$profile['account_id'])->records($profile['zone_id'],$origin['hostname']);
        if($requireApplied&&(!$records||empty($prior['record_id'])||$prior['state']!=='applied')){
            throw new AppException('自动回源记录缺失或无法核对，请同步 DNS 后检查',409);
        }
        foreach($records as $record){
            if(!$expected||!DnsChanges::same($record,$expected)||($record['comment']??'')!==($expected['comment']??'')||(!empty($prior['record_id'])&&$record['id']!==$prior['record_id'])){
                throw new AppException('自动回源记录已存在或被外部修改，停止覆盖：'.$origin['hostname'],409);
            }
        }
    }
    public function ensure(array $domain,array $job,array $config,Cloud $cloud): void
    {
        $origin=$config['origin'];
        if(!empty($origin['external_dns'])){ObservedDns::verifySource($origin,$cloud);return;}
        if (empty($origin['source_ip'])&&empty($origin['source_hostname'])) { return; }
        $profile=$config['profile'];
        $ip=empty($origin['source_ip'])?null:Validator::publicIp($origin['source_ip']);
        $source=$ip===null?Validator::hostname($origin['source_hostname']):null;
        $dns=$cloud->dns((int)$profile['account_id']);
        $row=$this->db->one('SELECT * FROM managed_sources WHERE domain_id=? AND hostname=?',[$domain['id'],$origin['hostname']]);
        if($row&&$row['state']==='deleted'){
            $this->db->run("DELETE FROM managed_sources WHERE id=? AND state='deleted'",[$row['id']]);
            $row=null;
        }
        if (!$row) {
            $id=$this->db->insert('INSERT INTO managed_sources(domain_id,account_id,zone_id,hostname,source_ip,source_hostname) VALUES(?,?,?,?,?,?)',[$domain['id'],$profile['account_id'],$profile['zone_id'],$origin['hostname'],$ip,$source]);
            $row=$this->db->one('SELECT * FROM managed_sources WHERE id=?',[$id]);
        }
        $marker='cf-saas-panel:source:'.$domain['id'].':'.$row['id'];
        $desired=['name'=>$origin['hostname'],'type'=>$ip===null?'CNAME':(str_contains($ip,':')?'AAAA':'A'),'content'=>$ip??$source,'proxied'=>true,'ttl'=>1,'comment'=>$marker];
        $records=$dns->records($profile['zone_id'],$origin['hostname']);
        $found=null;
        foreach ($records as $record) {
            if (!DnsChanges::same($record,$desired)||($record['comment']??'')!==$marker||(!empty($row['record_id'])&&$record['id']!==$row['record_id'])) { throw new AppException('自动回源记录已存在或被外部修改，停止覆盖：'.$origin['hostname'],409); }
            $found=$record;
        }
        // Persist intent before the request; a lost response can be reconciled by the unique marker.
        if (!$found) {
            if ($row['state']==='applied') { throw new AppException('自动回源记录被外部删除，请检查后重试',409); }
            $this->db->run("UPDATE managed_sources SET state='planned',after_json=? WHERE id=?",[Validator::json($desired),$row['id']]);
            $found=$dns->create($profile['zone_id'],$desired);
        }
        $this->db->writeWithRetry(function()use($found,$row,$domain,$job,$origin,$ip,$source){
            $saved=$this->db->run("UPDATE managed_sources SET state='applied',record_id=?,after_json=? WHERE id=? AND state='planned'",
                [$found['id'],Validator::json($found),$row['id']]);
            if($saved->rowCount()){
                (new Audit($this->db))->write('worker','source.created','自动创建代理回源：'.$origin['hostname'].' → '.($ip??$source),(int)$domain['id'],(int)$job['id']);
            }
        });
    }

    /** Only call after the remote custom hostname has been deleted (or confirmed absent). */
    public function cleanup(array $domain,array $job,Cloud $cloud,?string $onlyAlias=null): void
    {
        foreach ($this->db->all("SELECT * FROM managed_sources WHERE domain_id=? AND state<>'deleted'",[$domain['id']]) as $row) {
            if($onlyAlias!==null&&$row['hostname']!==$onlyAlias){continue;}
            $expected=json_decode($row['after_json']??'null',true);
            if(!$expected&&$row['state']==='planned'&&!$row['record_id']){
                // No intent was ever written. An external collision is not ours to undo.
                $this->db->run("UPDATE managed_sources SET state='deleted' WHERE id=?",[$row['id']]);
                continue;
            }
            $dns=$cloud->dns((int)$row['account_id']);
            $records=$dns->records($row['zone_id'],$row['hostname']);
            $marker='cf-saas-panel:source:'.$domain['id'].':'.$row['id'];
            foreach ($records as $record) {
                if (!$expected||!DnsChanges::same($record,$expected)||($record['comment']??'')!==$marker
                    ||($row['record_id']&&($record['id']!==$row['record_id']||ObservedDns::fingerprint([$record])!==ObservedDns::fingerprint([$expected])))) { throw new AppException('清理回源发现外部修改，停止删除：'.$row['hostname'],409); }
            }
            foreach($records as $record){
                $dns->delete($row['zone_id'],$record['id']);
            }
            $this->db->writeWithRetry(function()use($row,$domain,$job){
                $saved=$this->db->run("UPDATE managed_sources SET state='deleted' WHERE id=? AND state<>'deleted'",[$row['id']]);
                if($saved->rowCount()){
                    (new Audit($this->db))->write('worker','source.deleted','清理自动回源：'.$row['hostname'],(int)$domain['id'],(int)$job['id']);
                }
            });
        }
    }
}
