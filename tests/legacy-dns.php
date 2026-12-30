<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Core\{AppException,Database,Validator};
use Panel\Services\{AdoptedDomain,Cloud,Diagnostics,DnsProtection,EntryHealth,LocalCleanup,ObservedDns,RemovalDns,ZoneDns};

(static function(Database $db,Cloud $cloud):void {
    $account=$db->insert("INSERT INTO accounts(name,token_encrypted) VALUES('Legacy DNS','unused')");
    $zone=['account_id'=>$account,'cf_id'=>'legacy-zone','name'=>'legacy.test'];
    $zone['id']=$db->insert("INSERT INTO zones(account_id,cf_id,name,status) VALUES(?,?,?,'active')",array_values($zone));
    $scope=['account_id'=>$account,'zone_id'=>'legacy-zone'];
    $record=['id'=>'current','type'=>'CNAME','name'=>'edge.legacy.test','content'=>'external.example.test'];
    $legacy=$scope+['records'=>[['name'=>'Edge.Legacy.Test.','type'=>'CNAME','content'=>'external.example.test']]];
    $partial=['observed_dns'=>[$scope,$legacy,$scope+['hostname'=>null],['hostname'=>'other.legacy.test'],
        $scope+['hostname'=>'','records'=>[['name'=>'Blank.Legacy.Test.'],[]]]]];
    $config=$partial;
    $config['observed_dns'][]=$scope+['hostname'=>'Live.Legacy.Test.','records'=>[]];
    $domain=$db->insert("INSERT INTO domains(hostname,profile_id,dns_account_id,dns_zone_id,entry_id,origin_id,status,applied_config)
        SELECT 'app.legacy.test',profile_id,?,'legacy-zone',entry_id,origin_id,'active',? FROM domains ORDER BY id LIMIT 1",
        [$account,Validator::json($config)]);
    $pending=fn($name)=>Validator::json(['observed_dns'=>[$scope,$scope+['records'=>[['name'=>$name]]]]]);
    $db->run("INSERT INTO domain_changes(domain_id,from_config,to_config,status) VALUES(?,?,?,'applying')",
        [$domain,$pending('before.legacy.test'),$pending('after.legacy.test')]);
    (new ZoneDns($db))->store($zone['id'],[array_replace($record,['name'=>'app.legacy.test'])]);
    $audit=fn()=>$db->all('SELECT * FROM audit_logs ORDER BY id');
    $original=$audit();
    $guard=new DnsProtection($db);
    foreach(['live','edge','before','after','blank'] as $label){
        try{
            $guard->check($zone,array_replace($record,['name'=>$label.'.legacy.test']));
            throw new RuntimeException('Missing dependency protection: '.$label);
        }catch(AppException $e){
            check($e->status===409&&$e->errorCode==='dns_in_use','legacy snapshot protects the exact DNS dependency: '.$label);
        }
    }
    $unrelated=array_replace($record,['name'=>'other.legacy.test']);
    $guard->check($zone,$unrelated);
    $guard->check(array_replace($zone,['cf_id'=>'different']),$record);
    $guard->check(array_replace($zone,['account_id'=>$account+1]),$record);
    $guard->check($zone,array_replace($record,['name'=>$record['content']]));
    check(true,'a zone-only observation is not a wildcard and the CNAME target is not its owner');
    rejects(fn()=>$guard->mutation($zone,$unrelated,[$record]),409,'rename cannot bypass a saved record name');
    $row=$db->one('SELECT * FROM domains WHERE id=?',[$domain]);
    $originalConfig=$row['applied_config'];
    $removal=new RemovalDns($db);
    rejects(fn()=>$removal->baseline($row),409,'incomplete observation does not authorize deleting a replacement from a later snapshot');
    $route=array_replace($record,['id'=>'old','name'=>$row['hostname']]);
    $config['observed_dns'][]=$scope+['hostname'=>$row['hostname'],'records'=>[$route]];
    $row['applied_config']=Validator::json($config);
    check($removal->baseline($row)===['old'=>ObservedDns::fingerprint([$route])],'a complete matching receipt after a partial hop still protects the original ID');
    rejects(fn()=>(new AdoptedDomain($db,$cloud,new Diagnostics()))->inspect($row,[],$partial),409,
        'incomplete inspection stops before contacting a provider');

    $insert=fn($host,$ref,$deleted)=>$db->insert("INSERT INTO entries(name,kind,targets,hostname,zone_ref,active,deleted_at)
        VALUES(?,'cname',?,?,?,?,?)",[$host??'External',Validator::json(['outside.example.test']),$host,$ref,$deleted?0:1,$deleted?'2025-01-01 00:00:00':null]);
    $external=$insert(null,null,false);
    $retired=$insert('retired.legacy.test',null,true);
    $held=$insert('held.legacy.test',$zone['id'],true);
    $alias=$insert('before.legacy.test',$zone['id'],false);
    check(!(new EntryHealth($db))->unused($db->one('SELECT * FROM entries WHERE id=?',[$alias])),
        'cleanup preserves an entry referenced through an old snapshot record name');
    $hold='dns_cleanup_hold_'.$zone['id'];
    $db->run("INSERT INTO settings(name,value) VALUES(?,?)",[$hold,'1']);
    $preview=fn()=>(new LocalCleanup($db))->build('resources','');
    $entryIds=fn($plan)=>array_column(array_filter($plan['items'],fn($item)=>$item['kind']==='entries'),'id');
    $ids=$entryIds($preview());
    check(in_array($retired,$ids,true)&&!in_array($held,$ids,true)&&!in_array($external,$ids,true),
        'null zone references tolerate an unrelated cleanup hold and paused entries stay protected');
    $db->run('DELETE FROM settings WHERE name=?',[$hold]);
    check(in_array($held,$entryIds($preview()),true),'the entry can be reviewed after its own hold clears');
    check($audit()===$original&&$db->value('SELECT applied_config FROM domains WHERE id=?',[$domain])===$originalConfig,
        'legacy DNS checks and previews leave audits and original configurations unchanged');
})($db,$cloud);
