<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\Database;

/** A local, SELECT-only inventory. Never include record contents or credentials in the response. */
final class AccountCleanupPlan
{
    public const FINISHED="('completed','failed','needs_attention')";
    public const READ_RESPONSE="CAST(JSON_UNQUOTE(JSON_EXTRACT(response_json,'$.run.id')) AS UNSIGNED)
        IN (SELECT run_id FROM discovery_zones WHERE account_id=?) AND JSON_EXTRACT(response_json,'$.zones') IS NOT NULL";
    public const WRITE_RESPONSE="(JSON_EXTRACT(response_json,'$.cf_account_id') IS NOT NULL
        AND CAST(JSON_UNQUOTE(JSON_EXTRACT(response_json,'$.account_id')) AS UNSIGNED)=?)
        OR (JSON_EXTRACT(response_json,'$.action') IS NOT NULL
        AND CAST(JSON_UNQUOTE(JSON_EXTRACT(response_json,'$.zone_id')) AS UNSIGNED)
        IN (SELECT id FROM zones WHERE account_id=?))";

    public function __construct(private Database $db) {}

    public function references(int $id): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM domains WHERE dns_account_id=? AND deleted_at IS NULL',[$id])
            + (int)$this->db->value('SELECT COUNT(*) FROM profiles WHERE account_id=? AND deleted_at IS NULL',[$id])
            + (int)$this->db->value('SELECT COUNT(*) FROM entries e JOIN zones z ON z.id=e.zone_ref WHERE z.account_id=? AND e.deleted_at IS NULL',[$id])
            + (int)$this->db->value('SELECT COUNT(*) FROM dns_operations o JOIN zones z ON z.id=o.zone_ref WHERE z.account_id=? AND o.status NOT IN '.self::FINISHED,[$id]);
    }

    public function hasHistory(int $id): bool
    {
        return $this->db->value('SELECT 1 FROM profiles WHERE account_id=? LIMIT 1',[$id])
            || $this->db->value('SELECT 1 FROM domains WHERE dns_account_id=? LIMIT 1',[$id])
            || $this->db->value('SELECT 1 FROM managed_sources WHERE account_id=? LIMIT 1',[$id])
            || $this->db->value('SELECT 1 FROM entry_routes WHERE account_id=? LIMIT 1',[$id]);
    }

    // A CNAME hop can be present only in an adopted domain's DNS baseline.
    // Pending changes also need both configurations for apply and rollback.
    private function protectedAccounts(): array
    {
        $protected=[];
        $default=(int)((new Settings($this->db))->read()['dns_account_id']??0);
        if ($default>0) { $protected[$default]=true; }
        $pending="status IN ('queued','applying','restoring','rollback_failed')";
        $rows=$this->db->run("SELECT applied_config AS config FROM domains WHERE deleted_at IS NULL AND applied_config IS NOT NULL
            UNION ALL SELECT from_config FROM domain_changes WHERE $pending
            UNION ALL SELECT to_config FROM domain_changes WHERE $pending");
        foreach ($rows as $row) {
            $config=json_decode($row['config'],true,512,JSON_THROW_ON_ERROR);
            $ids=[$config['profile']['account_id']??0,$config['entry']['dns_account_id']??0,
                $config['origin']['external_dns']['account_id']??0,...array_column($config['observed_dns']??[],'account_id')];
            foreach ($ids as $id) {
                if ((int)$id>0) { $protected[(int)$id]=true; }
            }
        }
        return $protected;
    }

    private function blocked(array $account,array $protected): ?string
    {
        $id=(int)$account['id'];
        if ((int)$account['active']!==0) { return 'active'; }
        if (isset($protected[$id]) || $this->references($id)
            || $this->db->value('SELECT 1 FROM managed_sources s JOIN domains d ON d.id=s.domain_id WHERE s.account_id=? AND d.deleted_at IS NULL LIMIT 1',[$id])
            || $this->db->value('SELECT 1 FROM entry_routes r JOIN entries e ON e.id=r.entry_id WHERE r.account_id=? AND e.deleted_at IS NULL LIMIT 1',[$id])) {
            return 'in_use';
        }
        // Never infer ownership from hostnames, display names or Cloudflare zone IDs.
        if ($this->db->value('SELECT 1 FROM discovery_zones d LEFT JOIN zones z ON z.id=d.zone_ref
                WHERE d.account_id=? AND (z.id IS NULL OR z.account_id<>?) LIMIT 1',[$id,$id])
            || $this->db->value('SELECT 1 FROM discovery_items i LEFT JOIN discovery_zones d ON d.run_id=i.run_id AND d.zone_ref=i.zone_ref
                WHERE (i.account_id=? OR i.run_id IN (SELECT run_id FROM discovery_zones WHERE account_id=?))
                AND (d.account_id IS NULL OR d.account_id<>i.account_id) LIMIT 1',[$id,$id])
            || $this->db->value('SELECT 1 FROM discovery_zones d JOIN zones z ON z.id=d.zone_ref WHERE z.account_id=? AND d.account_id<>? LIMIT 1',[$id,$id])) {
            return 'ambiguous';
        }
        return null;
    }

    public function build(bool $lock=false): array
    {
        $rows=$this->db->all('SELECT * FROM accounts WHERE deleted_at IS NOT NULL ORDER BY id'.($lock?' FOR UPDATE':''));
        $protected=$rows?$this->protectedAccounts():[];
        $items=$skipped=$responses=$runs=[];
        $totals=['accounts'=>0,'placeholders'=>0,'zones'=>0,'dns_snapshots'=>0,'dns_records'=>0,
            'dns_operations'=>0,'inventory_zones'=>0,'inventory_items'=>0,'cached_responses'=>0];
        $digest=hash_init('sha256');
        foreach ($rows as $account) {
            $id=(int)$account['id'];
            $label=['id'=>$id,'name'=>$account['name'],'deleted_at'=>$account['deleted_at']];
            $reason=$this->blocked($account,$protected);
            if ($reason!==null) {
                $skipped[]=$label+['reason'=>$reason];
                continue;
            }
            $keep=$this->hasHistory($id);
            $counts=['zones'=>0,'dns_snapshots'=>0,'dns_records'=>0,'dns_operations'=>0,'inventory_zones'=>0,'inventory_items'=>0];
            $zones=$this->db->run('SELECT z.*,s.records_json,s.synced_at,JSON_LENGTH(s.records_json) AS records
                FROM zones z LEFT JOIN zone_dns_snapshots s ON s.zone_ref=z.id WHERE z.account_id=? ORDER BY z.id',[$id]);
            foreach ($zones as $zone) {
                $counts['zones']++;
                $counts['dns_snapshots']+=(int)($zone['records_json']!==null);
                $counts['dns_records']+=(int)$zone['records'];
                hash_update($digest,serialize($zone));
            }
            foreach ($this->db->run('SELECT * FROM dns_operations WHERE zone_ref IN (SELECT id FROM zones WHERE account_id=?) ORDER BY id',[$id]) as $op) {
                $counts['dns_operations']++;
                hash_update($digest,serialize($op));
            }
            foreach ($this->db->run('SELECT run_id FROM discovery_zones WHERE account_id=? ORDER BY run_id,position',[$id]) as $zone) {
                $runs[(int)$zone['run_id']]=true;
                $counts['inventory_zones']++;
            }
            $counts['inventory_items']=(int)$this->db->value('SELECT COUNT(*) FROM discovery_items WHERE account_id=?',[$id]);
            $hasResponse=false;
            $sql='SELECT * FROM idempotency_requests WHERE ('.self::READ_RESPONSE.') OR ('.self::WRITE_RESPONSE.') ORDER BY owner,request_key';
            foreach ($this->db->run($sql,[$id,$id,$id]) as $row) {
                $hasResponse=true;
                $responses[hash('sha256',serialize($row))]=true;
            }
            // A minimal, anonymized FK target left by a previous cleanup is intentional.
            if ($keep && !$hasResponse && !array_sum($counts) && $account['name']==='#'.$id
                && $account['token_encrypted']==='' && $account['checked_at']===null) { continue; }

            hash_update($digest,serialize([$account,$keep,$counts]));
            $items[]=$label+['keep_placeholder'=>$keep]+$counts;
            $totals['accounts']++;
            $totals['placeholders']+=(int)$keep;
            foreach ($counts as $key=>$count) { $totals[$key]+=$count; }
        }
        $totals['cached_responses']=count($responses);
        hash_update($digest,serialize(array_keys($responses)));
        // Bind the review to the contents of affected batches, including mixed
        // routes. A changed page with identical counts must invalidate the plan.
        foreach (array_keys($runs) as $run) {
            foreach (['discovery_runs'=>'id=?','discovery_zones'=>'run_id=? ORDER BY position','discovery_items'=>'run_id=? ORDER BY item_key'] as $table=>$where) {
                foreach ($this->db->run("SELECT * FROM $table WHERE $where",[$run]) as $row) {
                    hash_update($digest,serialize($row));
                }
            }
        }
        return ['items'=>$items,'skipped'=>$skipped,'totals'=>$totals,'signature'=>hash_final($digest)];
    }
}
