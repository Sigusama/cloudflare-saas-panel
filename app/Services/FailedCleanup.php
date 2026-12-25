<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{AppException,Database};

/** Undo only the writes of a failed initial onboarding or certificate import. */
final class FailedCleanup
{
    public function __construct(private Database $db,private Cloud $cloud,private DnsChanges $changes,private Audit $audit) {}

    public function run(array $domain,array $job,array $config):void
    {
        $context=JobPolicy::context($job);
        $sourceId=(int)$context['cleanup_job_id'];
        $id=(int)$domain['id'];
        $source=$this->db->one('SELECT * FROM jobs WHERE id=? AND domain_id=?',[$sourceId,$id]);
        if(!$source||$source['status']!=='cancelled'||!in_array($source['kind'],['onboard','inspect','revalidate'],true)){
            throw new AppException('找不到本次接入的操作记录，已停止清理',409);
        }
        $initial=$source['kind']==='onboard'&&!$domain['adopted']&&empty(JobPolicy::context($source)['rejoined']);
        $profile=$config['profile'];
        $origin=$config['origin']['mode']==='custom'?$config['origin']['hostname']:'';
        $path='/zones/'.$profile['zone_id'].'/custom_hostnames';
        $remote=null;
        if($initial&&$domain['cf_hostname_id']&&$domain['hostname_created']){
            $client=$this->cloud->client((int)$profile['account_id']);
            try{$remote=$client->request('GET',$path.'/'.$domain['cf_hostname_id'])['result'];}
            catch(AppException $error){if($error->status!==404){throw $error;}}
            if($remote&&(($remote['id']??null)!==$domain['cf_hostname_id']||($remote['hostname']??null)!==$domain['hostname']
                ||($remote['custom_origin_server']??'')!==$origin||!empty($remote['custom_origin_sni']))){
                throw new AppException('已有 SaaS 主机名或回源被外部修改，请重新核对',409);
            }
        }
        if($initial&&!$domain['cf_hostname_id']&&!empty(JobPolicy::context($source)['creation_pending'])){
            $matches=$this->cloud->client((int)$profile['account_id'])->pages($path,['hostname'=>$domain['hostname']]);
            foreach($matches as $row){
                if(strtolower($row['hostname'])===$domain['hostname']&&($row['custom_origin_server']??'')===$origin){
                    throw new AppException('云端主机名归属未确认，已保留主机名和回源，请先核对',409,'ownership_uncertain');
                }
            }
        }
        $dns=$this->cloud->dns((int)$domain['dns_account_id']);
        $this->changes->rollback($domain,$job,$dns,$sourceId);
        if($remote){
            try{$client->request('DELETE',$path.'/'.$domain['cf_hostname_id']);}
            catch(AppException $error){if($error->status!==404){throw $error;}}
            $this->audit->write('worker','cleanup.hostname','已清理本次接入创建的主机名',$id,(int)$job['id']);
        }
        if($initial&&(!$domain['cf_hostname_id']||$domain['hostname_created'])){
            (new ManagedOrigin($this->db))->cleanup($domain,$job,$this->cloud);
        }
        $this->db->transaction(function()use($domain,$context,$id,$job,$initial,$sourceId){
            $delete=!empty($context['delete_after_cleanup']);
            if($initial&&$domain['hostname_created']){
                $this->db->run('UPDATE domains SET cf_hostname_id=NULL,hostname_created=0,remote_json=NULL WHERE id=?',[$id]);
            }
            $this->db->run("UPDATE verification_records SET status=CASE WHEN owned=1 THEN 'deleted' ELSE 'retained' END WHERE domain_id=? AND status='present'",[$id]);
            $this->db->run("UPDATE domains SET status=?,deleted_at=".($delete?'UTC_TIMESTAMP()':'NULL').",cleanup_status='completed',next_check_at=NULL,last_error=NULL WHERE id=?",[$delete?'unmanaged':'rolled_back',$id]);
            $this->db->run("UPDATE jobs SET status='completed',last_error=NULL WHERE id=?",[$job['id']]);
            $this->audit->write('worker','cleanup.completed',($delete?'已清理并删除记录':'已撤销并清理').' #'.$sourceId,$id,(int)$job['id']);
        });
    }
}
