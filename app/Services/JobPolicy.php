<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{AppException,Database,Validator};

final class JobPolicy
{
    public const MAX_RETRIES=8;
    public const VALIDATION_SECONDS=1800;
    public const RETRY_COOLDOWN=10;
    public const FAILED=['failed','needs_attention'];
    public const VERIFY=['waiting','change_validation','verify_ssl','refresh_ssl'];

    public static function context(array $job):array
    {
        return json_decode($job['context_json']??'{}',true)?:[];
    }

    public static function beginStep(Database $db,array $job,array $domain):array
    {
        $context=self::context($job);
        $before=$context;
        // A retry already queued by beta.61 may have no recovery state yet.
        if(isset($context['manual_retry_at'])&&$domain['hostname_status']==='moved'){
            MovedRecovery::prepareRetry($context,$domain,$job);
        }
        if($job['stage']==='change_restore'&&!empty($context['automatic'])&&!isset($context['change_failure'])){
            self::recoverChangeFailure($db,$job,$context);
        }
        // Only a worker actually picking up the retry consumes it. A pause or timer does not.
        if((int)$job['attempts']>0){
            $context['retry_series']=self::series((int)$job['attempts'],true);
        }
        if(in_array($job['stage'],self::VERIFY,true)&&!isset($context['validation_deadline'])){
            $context['validation_deadline']=time()+self::VALIDATION_SECONDS;
        }
        if($context!==$before){
            $job['context_json']=Validator::json($context);
            $db->run('UPDATE jobs SET context_json=? WHERE id=?',[$job['context_json'],$job['id']]);
        }
        return $job;
    }

    // A pre-beta.57 restore may already have replaced domain_changes.last_error.
    // Recover only from this job's original failure or its own automatic-restore event.
    private static function recoverChangeFailure(Database $db,array $job,array &$context):void
    {
        $last=$context['last_failure']??null;
        if(isset($last['stage'],$last['message'])&&$last['stage']!=='change_restore'){
            $context['change_failure']=$last;
            return;
        }
        if(($last['stage']??null)==='change_restore'){$context['restore_failure']=$last;}
        $notice=$db->value("SELECT message FROM audit_logs WHERE domain_id=? AND job_id=? AND event='change.auto_restore' ORDER BY id DESC LIMIT 1",
            [$job['domain_id'],$job['id']]);
        $prefix='切换失败，自动恢复本次变更：';
        if(is_string($notice)&&str_starts_with($notice,$prefix)&&strlen($notice)>strlen($prefix)){
            $context['change_failure']=['message'=>substr($notice,strlen($prefix))];
        }
    }

    public static function remaining(array $job):int
    {
        $deadline=self::context($job)['validation_deadline']??null;
        return $deadline===null?self::VALIDATION_SECONDS:max(0,$deadline-time());
    }

    public static function pollDelay(array $job,int $seconds):int
    {
        $left=self::remaining($job);
        if(!$left||(int)$job['checks']>=2880){
            throw new AppException('验证等待已达上限，请核对 DNS 和证书后重试',422,'validation_timeout');
        }
        return min($left,$seconds);
    }

    public static function backoff(int $attempt,?int $retryAfter):int
    {
        return max(min(300,10*(2**min($attempt,5))),$retryAfter??0);
    }

    public static function manualRetry(array $context):array
    {
        if(($context['manual_retry_at']??0)+self::RETRY_COOLDOWN>time()){
            throw new AppException('刚刚已重试，请在 10 秒后再试',429,'retry_cooldown');
        }
        unset($context['validation_deadline'],$context['retry_series']);
        $context['manual_retry_at']=time();
        return $context;
    }

    // The first execution is not a retry. Keep the last series when a step succeeds
    // and advances, because the scheduler resets attempts for the new step.
    public static function series(int $failures,bool $retryStarted=false):array
    {
        return [
            'failure_count'=>$failures,
            'retry_count'=>max(0,min(self::MAX_RETRIES,$failures-($retryStarted?0:1))),
        ];
    }

    public static function counts(array $row,array $context=[]):array
    {
        $attempts=(int)$row['attempts'];
        // DNS operations and older jobs do not have a saved series.
        $counts=$context['retry_series']??self::series($attempts,in_array($row['status'],['completed','waiting_domain'],true));
        return $counts+[
            'retry_limit'=>self::MAX_RETRIES,
            'retry_pending'=>in_array($row['status'],['queued','waiting'],true)
                &&$attempts>$counts['retry_count']&&$counts['retry_count']<self::MAX_RETRIES,
        ];
    }

    public static function present(array $job):array
    {
        $job['progress']=self::describe($job);
        // Keep legacy context fields available to existing clients.
        if($job['progress']['origin_readback']!==null){
            $context=self::context($job);
            unset($context['origin_readback']);
            $job['context_json']=Validator::json($context);
        }
        return $job;
    }

    public static function describe(array $job):array
    {
        $context=self::context($job);
        $running=in_array($job['status'],['queued','waiting'],true);
        $origin=$context['origin_readback']??null;
        return self::counts($job,$context)+[
            'origin_readback'=>$origin?[
                'stage'=>$origin['stage'],'scheduled'=>$origin['scheduled'],'limit'=>count(OriginReadback::DELAYS),
                'confirmed'=>$origin['confirmed'],
                'status'=>isset($origin['abandoned_at'])?'abandoned':($origin['confirmed']?'confirmed':'pending_verification'),
                'can_review'=>OriginReview::eligible($job),
                'rewrite_queued'=>isset($origin['rewrite']),
                'intent_at'=>$origin['intent_at']??null,
                'receipt_at'=>$origin['receipt_at']??null,
                'recovery_count'=>(int)($origin['recovery']['count']??0),
                'last_recovery_reason'=>$origin['recovery']['reason']??null,
                'last_recovery_at'=>$origin['recovery']['at']??null,
                'last_recovery_stage'=>$origin['recovery']['stage']??null,
                'next_check'=>$running&&!$origin['confirmed']&&$origin['due_ms']>0?gmdate('c',(int)ceil($origin['due_ms']/1000)):null,
            ]:null,
            'retry_available_at'=>isset($context['manual_retry_at'])?gmdate('c',$context['manual_retry_at']+self::RETRY_COOLDOWN):null,
            'next_run'=>$running?$job['run_at']:null,
            'validation_deadline'=>isset($context['validation_deadline'])&&in_array($job['stage'],self::VERIFY,true)?gmdate('c',$context['validation_deadline']):null,
            'failure'=>$context['last_failure']??null,
            'change_failure'=>$context['change_failure']??null,
            'restore_review'=>$context['restore_review']??null,
            'restore_failure'=>$context['restore_failure']??null,
            'https_attempts'=>$context['https_attempts']??[],
            'last_https_failure'=>$context['last_https_failure']??null,
            'delete_after_cleanup'=>!empty($context['delete_after_cleanup']),
        ];
    }
}
