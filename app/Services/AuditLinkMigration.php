<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\Database;

/** Backfill a separate search index once, inside the migration transaction. */
final class AuditLinkMigration
{
    public function __construct(private Database $db) {}

    public function run():void
    {
        $links=new AuditLinks($this->db);
        $cursor=0;$members=[];
        do{
            $rows=$this->db->all("SELECT a.id,a.actor,a.event,a.message,a.domain_id,a.job_id,
                EXISTS(SELECT 1 FROM audit_links l WHERE l.audit_id=a.id) AS indexed_already
                FROM audit_logs a WHERE a.id>? AND a.event IN ('dns.submitted','dns.retry','bulk.item','bulk.submitted')
                ORDER BY a.id LIMIT 500",[$cursor]);
            foreach($rows as $row){
                $cursor=(int)$row['id'];
                if($row['event']==='bulk.submitted'){
                    if(!$row['indexed_already']){$links->add($cursor,$this->batch($row,$members));}
                    $members=[];
                    continue;
                }
                if($row['event']==='bulk.item'){
                    $members[]=$row;
                }else{
                    $op=$this->operation($row);
                    if($op&&!$row['indexed_already']){$links->add($cursor,[$op]);}
                    if($row['event']==='dns.retry'){$members=[];continue;}
                    $members[]=$row+['operation'=>$op];
                }
                // The endpoint never accepted more than 50 members.
                if(count($members)>50){array_shift($members);}
            }
        }while(count($rows)===500);
    }

    private function operation(array $row):?array
    {
        $retry=$row['event']==='dns.retry';
        $pattern=$retry?'/^重试 DNS 修改任务 #([1-9][0-9]*)，仍核对原始基线$/uD'
            :'/^提交原 DNS [a-z_]+：.+，任务 #([1-9][0-9]*)；后台执行前再次核对原记录$/uD';
        if(!preg_match($pattern,$row['message'],$m)||(string)(int)$m[1]!==$m[1]){return null;}
        $op=$this->db->one('SELECT id AS operation_id,actor,zone_ref,action,record_id,hostname,domain_id,job_id,options_json
            FROM dns_operations WHERE id=?',[(int)$m[1]]);
        if(!$op){
            // Account cleanup can remove an operation. Only the literal DNS name
            // survives here. Never look up the current owner of the same name.
            if(!$retry&&preg_match('/^提交原 DNS [a-z_]+：([a-z0-9_.*-]{1,253}) \/ (?:[a-z0-9_-]{1,64}|\[redacted\])，/iu',$row['message'],$name)){
                return ['hostname'=>$name[1]];
            }
            return null;
        }
        $options=json_decode($op['options_json'],true);
        unset($op['options_json']);
        $op['batch_id']=$options['batch_id']??null;
        $op['proxied']=$options['changes']['proxied']??null;
        if(!$retry){
            $expected='提交原 DNS '.$op['action'].'：'.$op['hostname'].' / '.$op['record_id'].'，任务 #'.$m[1].'；后台执行前再次核对原记录';
            if($op['actor']!==$row['actor']||Audit::redact($expected)!==$row['message']){return null;}
        }
        return $op;
    }

    private function batch(array $row,array $candidates):array
    {
        if(!preg_match('/^(batch-[0-9a-f]{16}) Zone #([1-9][0-9]*) (delete|set_mode|update) ([a-z_]+)：排队 ([0-9]+)、移除管理 ([0-9]+)、无变化 ([0-9]+)、失败 ([0-9]+)$/uD',$row['message'],$m)){return [];}
        [, $batch,$zone,$action,$mode,$queued,$removed,$unchanged]=$m;
        $managed=[];$native=[];$valid=true;$counts=['queued'=>0,'removed'=>0,'unchanged'=>0];
        // The old bulk endpoint serialized submissions in one transaction. A
        // native item did not store a batch ID. Accept it only when the entire
        // group since the previous summary agrees with the operation records.
        foreach($candidates as $item){
            if($item['actor']!==$row['actor']){$valid=false;continue;}
            if($item['event']==='bulk.item'){
                $prefix="$batch $action $mode ";
                $status=substr($item['message'],strlen($prefix));
                if(!$item['domain_id']||!str_starts_with($item['message'],$prefix)||!isset($counts[$status])){$valid=false;continue;}
                $managed[]=$item;
                $counts[$status]++;
                continue;
            }
            $op=$item['operation'];
            $expected=$action==='set_mode'?($mode==='preferred'?'preferred':'set_mode'):$action;
            if(!isset($op['zone_ref'])||(string)$op['zone_ref']!==$zone||$op['action']!==$expected
                ||($op['batch_id']!==null&&$op['batch_id']!==$batch)
                ||($expected==='set_mode'&&$op['proxied']!==($mode==='proxied'))){$valid=false;continue;}
            $native[]=$op;
            $counts['queued']++;
        }
        if(!$valid||$counts['queued']!==(int)$queued||$counts['removed']!==(int)$removed||$counts['unchanged']>(int)$unchanged){
            return $managed;
        }
        return [...$managed,...$native];
    }
}
