<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\Database;

/** One audit event can refer to several independent records. Never rewrite its message. */
final class AuditLinks
{
    public function __construct(private Database $db) {}

    public function add(int $auditId,array $members):void
    {
        $values=[];$params=[];
        foreach(array_values($members) as $i=>$member){
            $domain=(int)($member['domain_id']??0);
            $job=(int)($member['job_id']??0);
            $op=(int)($member['operation_id']??0);
            $name=(string)($member['hostname']??'');
            if(Audit::redact($name)!==$name){$name='';}
            if(!$domain&&!$job&&!$op&&$name===''){continue;}
            $values[]='(?,?,?,?,?,?)';
            array_push($params,$auditId,$i,$op,$domain,$job,$name);
        }
        if($values){
            $this->db->run('INSERT INTO audit_links(audit_id,member_no,operation_id,domain_id,job_id,hostname) VALUES '.implode(',',$values),$params);
        }
    }

    /** Called inside the transaction that assigns the domain or delegates the job. */
    public function assign(int $operation,int $domain,?int $job):void
    {
        $this->db->run('UPDATE audit_links SET domain_id=?,job_id=? WHERE operation_id=? AND job_id=0 AND domain_id IN (0,?)',
            [$domain,$job??0,$operation,$domain]);
        if(!$job){return;}
        // An adoption can inspect first and switch later. Keep the old task
        // searchable as well. A retry event belongs only to its own attempt.
        $missing=$this->db->all("SELECT DISTINCT l.audit_id,l.member_no,l.hostname
            FROM audit_links l JOIN audit_logs a ON a.id=l.audit_id
            WHERE l.operation_id=? AND l.domain_id=? AND a.event IN ('dns.submitted','bulk.submitted')
            AND NOT EXISTS (SELECT 1 FROM audit_links x WHERE x.audit_id=l.audit_id AND x.member_no=l.member_no AND x.job_id=?)",
            [$operation,$domain,$job]);
        foreach($missing as $row){
            $this->db->run('INSERT INTO audit_links(audit_id,member_no,operation_id,domain_id,job_id,hostname) VALUES(?,?,?,?,?,?)',
                [$row['audit_id'],$row['member_no'],$operation,$domain,$job,$row['hostname']]);
        }
    }

    /** All requested filters must match the same member, even within a mixed batch. */
    public static function scope(array $ids,?string $name):array
    {
        $parts=[];$params=[];$joins='';
        foreach($ids as $field=>$id){
            if(!in_array($field,['domain_id','job_id'],true)){continue;}
            $parts[]="l.$field=?";$params[]=$id;
        }
        if($name!==null){
            $joins=' LEFT JOIN dns_operations o ON o.id=l.operation_id LEFT JOIN domains d ON d.id=l.domain_id';
            $parts[]="(l.hostname LIKE ? ESCAPE '!' OR o.hostname LIKE ? ESCAPE '!' OR d.hostname LIKE ? ESCAPE '!')";
            array_push($params,$name,$name,$name);
        }
        return [' FROM audit_links l'.$joins.' WHERE '.($parts?implode(' AND ',$parts):'1=1'),$params];
    }

    // Only enrich the page being returned. A multi-domain summary has no
    // single domain globally, but does have one in a domain's own history.
    public function resolve(array &$items,string $scope,array $params):void
    {
        $ids=[];
        foreach($items as $item){
            if(in_array($item['event'],['dns.submitted','dns.retry','bulk.submitted'],true)){$ids[]=(int)$item['id'];}
        }
        if(!$ids){return;}
        $rows=$this->db->all('SELECT l.audit_id,MIN(l.domain_id) lo_domain,MAX(l.domain_id) hi_domain,
            MIN(l.job_id) lo_job,MAX(l.job_id) hi_job'.$scope.' AND l.audit_id IN ('.implode(',',$ids).') GROUP BY l.audit_id',$params);
        $matches=array_column($rows,null,'audit_id');
        foreach($items as &$item){
            $row=$matches[$item['id']]??null;
            if(!$row){continue;}
            foreach(['domain','job'] as $kind){
                $id=(int)$row['lo_'.$kind];
                if($id>0&&$id===(int)$row['hi_'.$kind]){$item[$kind.'_id']??=$id;}
            }
        }
    }
}
