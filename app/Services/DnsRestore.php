<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{AppException,Database,Validator};
use Panel\Dns\DnsProvider;

/** Inverse CREATE has no provider idempotency key. A same-value record
 * discovered after a lost response is a candidate, not a write receipt. */
final class DnsRestore
{
    public function __construct(private Database $db) {}

    private static function conflict():never
    {
        throw new AppException('回滚发现外部改动，已停止，请核对当前解析',409,'dns_external_change');
    }

    private function context(int $id):array
    {
        return JobPolicy::context($this->db->one('SELECT context_json FROM jobs WHERE id=?',[$id]));
    }

    private function save(int $id,array $ctx):void
    {
        $this->db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($ctx),$id]);
    }

    public function review(array $job,array $change,array $before,array $records,array $candidate):array
    {
        $id=(int)$job['id'];
        $marker=json_decode($change['after_json']??'{}',true);
        $others=array_values(array_filter($records,fn($r)=>$r['id']!==$candidate['id']));
        if(empty($candidate['id'])||!empty($candidate['locked'])||!empty($candidate['meta']['managed_by_apps'])
            ||!empty($candidate['meta']['managed_by_argo_tunnel'])
            ||ObservedDns::fingerprint([DnsChanges::payload($candidate)])!==ObservedDns::fingerprint([DnsChanges::payload($before)])){
            self::conflict();
        }
        if(isset($marker['id'])){
            ObservedDns::assertSame([$marker],[$candidate],$before['name']);
            return $candidate;
        }
        if($change['state']!=='rolled_back'&&($marker['restore_pending']??null)!==ObservedDns::fingerprint($others)){
            self::conflict();
        }
        $fingerprint=hash('sha256',Validator::json([$id,$change['domain_id'],$change['id'],$change['zone_id'],
            $change['record_id'],ObservedDns::fingerprint($records),$candidate['modified_on']??null,
            $candidate['comment_modified_on']??null,$candidate['tags_modified_on']??null]));
        $ctx=$this->context($id);
        if(hash_equals($fingerprint,$ctx['restore_approval']??'')
            &&hash_equals($fingerprint,$ctx['restore_review']['fingerprint']??'')){
            return $candidate;
        }
        unset($ctx['restore_approval']);
        $ctx['restore_review']=['change_id'=>(int)$change['id'],'fingerprint'=>$fingerprint,
            'record_id'=>$candidate['id'],'record'=>DnsChanges::payload($candidate)];
        $this->save($id,$ctx);
        throw new AppException('回滚创建结果待核验，请在域名详情核对记录 ID 和内容后确认',409,'dns_restore_unconfirmed');
    }

    public function create(array $job,array $change,array $before,array $records,DnsProvider $dns):array
    {
        $ctx=$this->context((int)$job['id']);
        if(($ctx['restore_review']['change_id']??null)===(int)$change['id']){
            // A previously observed candidate disappeared. Confirmation never
            // authorizes recreating it, even if the remaining set is identical.
            self::conflict();
        }
        $stored=json_decode($change['after_json']??'{}',true);
        $siblings=ObservedDns::fingerprint($records);
        if(isset($stored['id'])||isset($stored['restore_pending'])){
            self::conflict();
        }
        $this->db->run("UPDATE dns_changes SET after_json=? WHERE id=? AND state='applied'",
            [Validator::json(['restore_pending'=>$siblings]),$change['id']]);
        try{
            $restored=$dns->create($change['zone_id'],DnsChanges::payload($before));
        }catch(AppException $error){
            // Explicit provider rejection (e.g. invalid settings) is retryable.
            // Keep the intent if we cannot tell whether the POST succeeded.
            if($error->status>=400&&$error->status<500&&$error->status!==408){
                $this->db->run("UPDATE dns_changes SET after_json=NULL WHERE id=? AND state='applied'",[$change['id']]);
            }
            throw $error;
        }
        if(empty($restored['id'])){throw new AppException('未收到记录编号，请重新核对',503);}
        return $restored;
    }

    public function finish(array $domain,array $job,array $change,?array $restored):void
    {
        $this->db->writeWithRetry(function()use($domain,$job,$change,$restored){
            $id=(int)$job['id'];$domainId=(int)$domain['id'];
            $ctx=$this->context($id);
            $approved=($ctx['restore_review']['change_id']??null)===(int)$change['id']&&isset($ctx['restore_approval']);
            $updated=$this->db->run("UPDATE dns_changes SET state='rolled_back',after_json=COALESCE(?,after_json)
                WHERE id=? AND (state='applied' OR (state='rolled_back' AND after_json IS NULL))",
                [$restored?Validator::json($restored):null,$change['id']]);
            if(!$updated->rowCount()){return;}
            if($change['purpose']==='verification'&&$change['action']==='create'){
                $this->db->run("UPDATE verification_records SET status='deleted' WHERE domain_id=? AND zone_id=? AND record_id=? AND owned=1",[$domainId,$change['zone_id'],$change['record_id']]);
            }
            $audit=new Audit($this->db);
            if($approved){
                unset($ctx['restore_review'],$ctx['restore_approval']);
                $this->save($id,$ctx);
                $audit->write('worker','dns.restore_confirmed','已核验恢复记录 #'.$change['id'],$domainId,$id);
            }
            if($change['state']==='applied'){
                $audit->write('worker','dns.rollback','已恢复 DNS 变更 #'.$change['id'],$domainId,$id);
            }
        });
    }
}
