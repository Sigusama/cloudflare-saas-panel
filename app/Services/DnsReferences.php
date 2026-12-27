<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{AppException,Database,Validator};

/** Local reverse references for a single deletion preview or submission.
 * DNS protection is separate: acknowledging an indirect dependency never
 * authorizes deletion of a protected record.
 */
final class DnsReferences
{
    private ?array $index=null;
    public function __construct(private Database $db,private array $zone) {}

    private function add(?string $target,string $kind,string $key,string $name,array $extra=[]):void
    {
        if(!$target){return;}
        $this->index[strtolower(rtrim($target,'.'))][$kind.':'.$key]=compact('kind','name')+$extra;
    }

    private function load():void
    {
        $this->index=[];
        $zone=$this->zone;
        $health=new EntryHealth($this->db);
        // A target may be configured before it has a zone, route or business.
        foreach($this->db->run("SELECT e.id,e.name,e.hostname,e.zone_ref,e.kind,e.targets,e.target_version,e.active,e.deleted_at,r.state
            FROM entries e LEFT JOIN entry_routes r ON r.entry_id=e.id WHERE e.deleted_at IS NULL") as $e){
            $info=['hostname'=>$e['hostname'],'deployed'=>$e['state']==='applied'];
            if((int)$e['zone_ref']===(int)$zone['id']){
                $this->add($e['hostname'],'entry',(string)$e['id'],$e['name'],$info);
            }
            if($e['kind']==='cname'){
                $target=EntryHealth::target($e);
                if($target&&Validator::zoneMatches($target,$zone['name'])){
                    $this->add($target,'entry_target',(string)$e['id'],$e['name'],$info+[
                        'entry_id'=>(int)$e['id'],'target_version'=>(int)$e['target_version'],'zone_ref'=>(int)$e['zone_ref'],
                        'removable'=>$health->selectable($e,(int)$zone['id']),
                    ]);
                }
            }
        }
        foreach($this->db->run('SELECT id,name,cname_target,fallback_origin FROM profiles WHERE account_id=? AND zone_id=? AND deleted_at IS NULL',
            [$zone['account_id'],$zone['cf_id']]) as $p){
            foreach(['cname_target','fallback_origin'] as $field){
                $this->add($p[$field],'profile',(string)$p['id'],$p['name']);
            }
        }
        foreach($this->db->run('SELECT id,hostname,applied_config FROM domains WHERE deleted_at IS NULL AND applied_config IS NOT NULL') as $d){
            $c=json_decode($d['applied_config'],true);
            $entry=$c['entry']??[];$origin=$c['origin']??[];$owner=$origin['external_dns']??$c['profile']??[];
            $this->add($origin['source_hostname']??null,'domain',(string)$d['id'],$d['hostname']);
            foreach([[$entry['dns_account_id']??0,$entry['dns_zone_id']??'',$entry['hostname']??null],
                [$owner['account_id']??0,$owner['zone_id']??'',$origin['hostname']??null]] as [$account,$cf,$target]){
                if((int)$account===(int)$zone['account_id']&&$cf===$zone['cf_id']){
                    $this->add($target,'domain',(string)$d['id'],$d['hostname']);
                }
            }
        }
        foreach((new ZoneDns($this->db))->snapshot((int)$zone['id'])['records'] as $r){
            if($r['type']==='CNAME'){$this->add($r['content'],'cname',$r['id'],$r['name']);}
        }
    }

    public function review(string $hostname,string $type='CNAME'):array
    {
        $refs=[];
        if(in_array($type,['A','AAAA','CNAME'],true)){
            if($this->index===null){$this->load();}
            $refs=$this->index[strtolower(rtrim($hostname,'.'))]??[];
            ksort($refs);
        }
        return ['references'=>array_values(array_unique(array_column($refs,'name'))),
            'reference_details'=>array_values($refs),
            'expected_references'=>hash('sha256',Validator::json([(int)$this->zone['id'],$hostname,$refs]))];
    }

    public static function confirm(array $review,array $input,string $actor):array
    {
        $expected=$input['expected_references']??null;
        $selected=$input['remove_entry_ids']??[];
        if($expected===null&&!$review['reference_details']&&$selected===[]){return [];}
        if(!is_string($expected)||!hash_equals($review['expected_references'],$expected)){
            throw new AppException('请重新预览并确认 DNS 引用后再删除',409,'dns_references_changed');
        }
        // Bind all reviewed targets for history. Only admin selection grants immediate cleanup.
        $versions=[];
        foreach($review['reference_details'] as $ref){
            if($ref['kind']==='entry_target'){$versions[$ref['entry_id']]=$ref['target_version'];}
        }
        $context=$versions?['entry_versions'=>$versions]:[];
        if($selected===[]){return $context;}
        if(!str_starts_with($actor,'user:')){throw new AppException('此操作仅限管理员会话',403,'admin_required');}
        if(!is_array($selected)||!array_is_list($selected)){throw new AppException('请选择预览中可移除的优选入口');}
        $allowed=[];
        foreach($review['reference_details'] as $ref){
            if(!empty($ref['removable'])){$allowed[$ref['entry_id']]=$ref;}
        }
        $plan=[];
        foreach($selected as $id){
            if(!is_int($id)||!isset($allowed[$id])){throw new AppException('请选择预览中可移除的优选入口',409,'invalid_entry_selection');}
            $plan[]=$allowed[$id];unset($allowed[$id]);
        }
        return $context+['entry_cleanup'=>$plan];
    }
}
