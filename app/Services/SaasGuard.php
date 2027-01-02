<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{AppException,Database};

/** Observations are never permission to replace an existing origin. */
final class SaasGuard
{
    public static function fields(array $remote):array
    {
        return ['custom_origin_server'=>(string)($remote['custom_origin_server']??''),
            'custom_origin_sni'=>(string)($remote['custom_origin_sni']??'')];
    }

    private static function conflict():never
    {
        throw new AppException('已有 SaaS 主机名或回源被外部修改，请重新核对',409,'dns_external_change');
    }

    public static function expected(Database $db,array $domain,array $config):array
    {
        if(!DnsMode::preferred($config)){
            if(isset($config['retained_saas'])){
                $proof=$config['retained_saas'];
                MovedRecovery::assertIdentity($domain,$proof);
                return self::fields($proof);
            }
            // A pre-upgrade direct record may already have a polluted remote_json.
            // Only an applied switch away from preferred can prove its old origin.
            foreach($db->all("SELECT from_config FROM domain_changes WHERE domain_id=? AND status='applied' ORDER BY id DESC",[$domain['id']]) as $row){
                $previous=json_decode($row['from_config'],true,512,JSON_THROW_ON_ERROR);
                if(DnsMode::preferred($previous)){return self::expected($db,$domain,$previous);}
            }
            self::conflict();
        }
        $server=$config['origin']['mode']==='custom'?$config['origin']['hostname']:'';
        // Imported custom SNI is explicit; panel-created hostnames start with none.
        $sni=$config['origin_sni']??'';
        if(!isset($config['origin_sni'])&&!empty($domain['adopted'])&&empty($domain['hostname_created'])){
            $trusted=json_decode($domain['remote_json']??'{}',true);
            MovedRecovery::assertIdentity($domain,$trusted);
            $sni=$trusted['custom_origin_sni']??'';
        }
        return ['custom_origin_server'=>$server,'custom_origin_sni'=>$sni];
    }

    public static function proof(array $domain,array $fields):array
    {
        return ['id'=>$domain['cf_hostname_id'],'hostname'=>$domain['hostname']]+self::fields($fields);
    }

    public static function verify(array $domain,array $remote,array ...$allowed):void
    {
        MovedRecovery::assertIdentity($domain,$remote);
        foreach($allowed as $fields){
            if(self::fields($remote)===self::fields($fields)){return;}
        }
        self::conflict();
    }

    /** Recheck the same resource before touching DNS and again before DELETE.
     * An absent ID is safe only if no same-name replacement is using the origin. */
    public static function inspect(Cloud $cloud,array $domain,array $profile,array $expected):?array
    {
        if(empty($domain['cf_hostname_id'])){return null;}
        $client=$cloud->client((int)$profile['account_id']);
        $path='/zones/'.$profile['zone_id'].'/custom_hostnames';
        try{$remote=$client->request('GET',$path.'/'.$domain['cf_hostname_id'])['result'];}
        catch(AppException $e){
            if($e->status!==404||$e->errorCode!=='cloudflare_not_found'){throw $e;}
            foreach($client->pages($path,['hostname'=>$domain['hostname']]) as $row){
                if(strtolower(rtrim($row['hostname']??'','.'))===$domain['hostname']){self::conflict();}
            }
            return null;
        }
        self::verify($domain,$remote,$expected);
        return $remote;
    }

    public static function remove(Cloud $cloud,array $domain,array $profile,array $expected):void
    {
        if(empty($domain['hostname_created'])){self::conflict();}
        if(self::inspect($cloud,$domain,$profile,$expected)){
            $cloud->client((int)$profile['account_id'])->request('DELETE','/zones/'.$profile['zone_id'].'/custom_hostnames/'.$domain['cf_hostname_id']);
        }
    }
}
