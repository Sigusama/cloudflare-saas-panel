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

    // Start the clock on the first validation step, never on a poll or worker restart.
    public static function startWindow(Database $db,array $job):array
    {
        if(!in_array($job['stage'],self::VERIFY,true)){return $job;}
        $context=self::context($job);
        if(!isset($context['validation_deadline'])){
            $context['validation_deadline']=time()+self::VALIDATION_SECONDS;
            $job['context_json']=Validator::json($context);
            $db->run('UPDATE jobs SET context_json=? WHERE id=?',[$job['context_json'],$job['id']]);
        }
        return $job;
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
        unset($context['validation_deadline']);
        $context['manual_retry_at']=time();
        return $context;
    }

    public static function describe(array $job):array
    {
        $context=self::context($job);
        $running=in_array($job['status'],['queued','waiting'],true);
        return [
            'retry_limit'=>self::MAX_RETRIES,
            'retry_count'=>min(self::MAX_RETRIES,(int)$job['attempts']),
            'retry_available_at'=>isset($context['manual_retry_at'])?gmdate('c',$context['manual_retry_at']+self::RETRY_COOLDOWN):null,
            'next_run'=>$running?$job['run_at']:null,
            'validation_deadline'=>isset($context['validation_deadline'])&&in_array($job['stage'],self::VERIFY,true)?gmdate('c',$context['validation_deadline']):null,
            'failure'=>$context['last_failure']??null,
            'delete_after_cleanup'=>!empty($context['delete_after_cleanup']),
        ];
    }
}
