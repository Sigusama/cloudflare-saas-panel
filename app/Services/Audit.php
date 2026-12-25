<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\Database;

final class Audit
{
    public function __construct(private Database $db) {}
    public function write(string $actor, string $event, string $message, ?int $domain = null, ?int $job = null): void
    {
        $message=self::redact($message);
        $this->db->run('INSERT INTO audit_logs(actor,event,message,domain_id,job_id) VALUES(?,?,?,?,?)', [$actor, $event, mb_substr($message, 0, 3000), $domain, $job]);
    }
    public static function redact(string $text):string
    {
        $text=preg_replace('/\bBearer\s+\S+|(?:X-Auth-Key|api[_ -]?key|access_token|token|password|secret|txt_value)["\x27]*\s*[:=]\s*["\x27]?[^\s,;"\x27]+/i','[redacted]',$text);
        return mb_substr(preg_replace('/[\w.+-]+@[\w.-]+\.[a-z]{2,}|[A-Za-z0-9_-]{32,}/i','[redacted]',$text),0,1500);
    }
}
