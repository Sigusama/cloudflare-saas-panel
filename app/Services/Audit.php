<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{AppException,Database};

final class Audit
{
    public function __construct(private Database $db) {}
    public function write(string $actor, string $event, string $message, ?int $domain = null, ?int $job = null, array $members=[]): void
    {
        $message=self::redact($message);
        $sql='INSERT INTO audit_logs(actor,event,message,domain_id,job_id) VALUES(?,?,?,?,?)';
        $args=[$actor,$event,mb_substr($message,0,3000),$domain,$job];
        if(!$members){$this->db->run($sql,$args);return;}
        $this->db->transaction(function()use($sql,$args,$members){
            $id=$this->db->insert($sql,$args);
            (new AuditLinks($this->db))->add($id,$members);
        });
    }
    public function page(array $filters,int $page,int $per):array
    {
        $where=[];$params=[];$direct=[];$directParams=[];$ids=[];$search=null;
        foreach (['domain_id','job_id','max_id','after_id'] as $field) {
            if (!isset($filters[$field])||$filters[$field]==='') { continue; }
            $id=filter_var($filters[$field],FILTER_VALIDATE_INT,['options'=>['min_range'=>$field==='after_id'?0:1]]);
            if ($field==='after_id') {
                if ($id===false) { throw new AppException('日志起始编号必须是非负整数'); }
                $where[]='id>?';$params[]=$id;continue;
            }
            if ($id===false) { throw new AppException('日志筛选编号必须是正整数'); }
            if($field==='max_id'){$where[]='id<=?';$params[]=$id;continue;}
            $ids[$field]=$id;$direct[]=$field.'=?';$directParams[]=$id;
        }
        $errorsOnly=$filters['errors_only']??'0';
        if (!in_array($errorsOnly,['0','1'],true)) { throw new AppException('仅查看错误参数必须是 0 或 1'); }
        // Read the original event even if the job has subsequently succeeded.
        if ($errorsOnly==='1') { $where[]="event IN ('job.error','dns.error','dns.recovery','change.auto_restore','change.origin_recovery','change.origin_unconfirmed','change.origin_blocked','worker.timeout','saas.recheck_error','saas.recovery_blocked')"; }
        if (isset($filters['hostname'])&&$filters['hostname']!=='') {
            // Long labels are redacted in message text. Resolve the stable DNS #id
            // prefix against the operation without exposing its hostname in the log.
            $operationId=$this->db->driver==='sqlite'
                ? "CAST(substr(message,6,instr(substr(message,6),' ')-1) AS INTEGER)"
                : "CAST(SUBSTRING_INDEX(SUBSTRING(message,6),' ',1) AS UNSIGNED)";
            $direct[]="(domain_id IN (SELECT id FROM domains WHERE hostname LIKE ? ESCAPE '!')
                OR (event IN ('dns.error','dns.recovery') AND (message LIKE ? ESCAPE '!'
                    OR (message LIKE 'DNS #% %' AND EXISTS (SELECT 1 FROM dns_operations op
                        WHERE op.id=$operationId AND op.hostname LIKE ? ESCAPE '!')))))";
            $search='%'.strtr(mb_substr((string)$filters['hostname'],0,253),['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
            array_push($directParams,$search,$search,$search);
        }
        [$scope,$linkParams]=AuditLinks::scope($ids,$search);
        if($direct){
            $where[]='(('.implode(' AND ',$direct).') OR id IN (SELECT l.audit_id'.$scope.'))';
            array_push($params,...$directParams,...$linkParams);
        }
        if (isset($filters['event'])&&$filters['event']!=='') {
            $where[]="event LIKE ? ESCAPE '!'";
            $params[]=strtr(mb_substr((string)$filters['event'],0,100),['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        }
        if (isset($filters['actor'])&&$filters['actor']!=='') { $where[]='actor=?';$params[]=mb_substr((string)$filters['actor'],0,100); }
        foreach (['since'=>'>=','until'=>'<='] as $field=>$operator) {
            if (!isset($filters[$field])||$filters[$field]==='') { continue; }
            $time=strtotime((string)$filters[$field]);
            if ($time===false) { throw new AppException('日志时间格式不正确'); }
            $where[]='created_at'.$operator.'?';$params[]=gmdate('Y-m-d H:i:s',$time);
        }
        $condition=$where?' WHERE '.implode(' AND ',$where):'';
        $countOnly=$filters['count_only']??'0';
        if (!in_array($countOnly,['0','1'],true)) { throw new AppException('仅统计数量参数必须是 0 或 1'); }
        if ($countOnly==='1') {
            // Count and upper bound share a single read. Do not fetch messages while polling.
            $row=$this->db->one('SELECT COUNT(*) AS total,MAX(id) AS latest_id FROM audit_logs'.$condition,$params);
            return ['items'=>[],'page'=>$page,'per_page'=>$per,'total'=>(int)$row['total'],
                'latest_id'=>$row['latest_id']===null?null:(int)$row['latest_id']];
        }
        $offset=($page-1)*$per;
        $items=$this->db->all('SELECT * FROM audit_logs'.$condition.' ORDER BY id DESC LIMIT '.$per.' OFFSET '.$offset,$params);
        // Keep the first count consistent with the first row even if a Worker appends an event.
        if ($page===1 && $items) {
            $condition.=($where?' AND ':' WHERE ').'id<=?';
            $params[]=$items[0]['id'];
        }
        $total=$page===1 && count($items)<$per ? count($items)
            : (int)$this->db->value('SELECT COUNT(*) FROM audit_logs'.$condition,$params);
        (new AuditLinks($this->db))->resolve($items,$scope,$linkParams);
        return ['items'=>$items,'page'=>$page,'per_page'=>$per,'total'=>$total];
    }
    public static function redact(string $text):string
    {
        $text=preg_replace('/\bBearer\s+\S+|(?:X-Auth-Key|api[_ -]?key|access_token|token|password|secret|txt_value)["\x27]*\s*[:=]\s*["\x27]?[^\s,;"\x27]+/i','[redacted]',$text);
        return mb_substr(preg_replace('/[\w.+-]+@[\w.-]+\.[a-z]{2,}|[A-Za-z0-9_-]{32,}/i','[redacted]',$text),0,1500);
    }
}
