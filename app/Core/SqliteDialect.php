<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Core;

final class SqliteDialect
{
    // Convert the fixed SQL statements shared with MySQL. Parameter values are bound separately.
    public static function query(string $sql): string
    {
        // MySQL needs a byte comparison for identifiers from differently
        // collated tables. SQLite text columns already use BINARY comparison.
        $sql = preg_replace('/CAST\(([a-z_]+\.[a-z_]+) AS BINARY\)/i', '$1', $sql);
        $sql = preg_replace_callback(
            '/DATE_(ADD|SUB)\(UTC_TIMESTAMP\(\),\s*INTERVAL\s+(\?|\d+)\s+(SECOND|MINUTE|HOUR|DAY)\)/i',
            static fn(array $m): string => "datetime('now', '".($m[1] === 'ADD' ? '+' : '-')."' || {$m[2]} || ' ".strtolower($m[3])."')",
            $sql
        );
        $sql = preg_replace(
            [
                '/TIMESTAMPDIFF\(SECOND,\s*([\w.]+),\s*UTC_TIMESTAMP\(\)\)/i',
                '/JSON_UNQUOTE\((JSON_EXTRACT\([^()]+\))\)/i',
                "/CONCAT\('%\.',\s*name\)/i",
                '/\bAS UNSIGNED\b/i',
                '/\bIF\(/i',
                '/\s+FOR UPDATE\s*$/i',
            ],
            [
                "(unixepoch('now') - unixepoch(\$1))",
                '$1',
                "('%.' || name)",
                'AS INTEGER',
                'IIF(',
                '',
            ],
            $sql
        );
        $sql = str_ireplace(
            ['UTC_TIMESTAMP()', 'CHAR_LENGTH(', 'JSON_LENGTH('],
            ['CURRENT_TIMESTAMP', 'LENGTH(', 'JSON_ARRAY_LENGTH('],
            $sql
        );
        if (preg_match('/^INSERT IGNORE INTO /i', $sql)) {
            return preg_replace('/^INSERT IGNORE INTO /i', 'INSERT INTO ', $sql).' ON CONFLICT DO NOTHING';
        }
        if (preg_match('/\sON DUPLICATE KEY UPDATE\s/i', $sql, $match, PREG_OFFSET_CAPTURE)) {
            [$clause, $offset] = $match[0];
            $updates = substr($sql, $offset + strlen($clause));
            return substr($sql, 0, $offset).' ON CONFLICT DO UPDATE SET '
                .preg_replace('/\bVALUES\((\w+)\)/i', 'excluded.$1', $updates);
        }
        return $sql;
    }
}
