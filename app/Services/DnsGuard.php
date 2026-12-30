<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{Database,AppException};

/**
 * Persist intent before remote I/O. Each owner already holds its own advisory
 * lock. A successful local commit consumes only that owner's guards.
 */
final class DnsGuard
{
    public function __construct(private Database $db) {}

    private function arm(int $zone,string $owner):void
    {
        $this->db->run("INSERT INTO settings(name,value) VALUES(?,?)",["dns_guard_{$zone}_".$owner,$owner]);
    }

    public function release(int $zone,string $owner):void
    {
        $this->db->run('DELETE FROM settings WHERE name=?',["dns_guard_{$zone}_".$owner]);
    }

    // Unlike an optional post-delete entry check, this guard survives worker
    // restart and can only be consumed by reconciliation of the same operation.
    public function deleting(array $op):bool
    {
        return $op['action']==='delete'&&$op['write_planned']&&(bool)$this->db->value(
            'SELECT 1 FROM settings WHERE name=? AND value=?',
            ['dns_guard_'.$op['zone_ref'].'_del'.$op['id'],'del'.$op['id']]);
    }

    public function pendingDeletes(int $zone):array
    {
        $ids=[];
        foreach($this->db->run("SELECT value FROM settings WHERE name LIKE ? ESCAPE '!'",["dns!_guard!_{$zone}!_del%"]) as $row){
            if(preg_match('/^del([0-9]+)$/D',$row['value'],$m)){$ids[]=(int)$m[1];}
        }
        if(!$ids){return [];}
        $slots=implode(',',array_fill(0,count($ids),'?'));
        return $this->db->all("SELECT id,record_id,hostname,status FROM dns_operations
            WHERE zone_ref=? AND id IN ($slots) AND action='delete' AND status<>'completed' ORDER BY id",[$zone,...$ids]);
    }

    public function beginRead(int $zone,string $owner):string
    {
        return $this->db->transaction(function()use($zone,$owner):string{
            if(!$this->db->value("SELECT id FROM zones WHERE id=? AND status='active' FOR UPDATE",[$zone])){
                throw new AppException('主域名不存在，请先同步账号 Zone',404);
            }
            // A crashed reader may have seen a replacement without recording it.
            // Do not let a later empty read validate receipts from before the gap.
            $abandoned=$overlap=false;
            foreach($this->db->all("SELECT value FROM settings WHERE name LIKE ? ESCAPE '!'",["dns_guard_{$zone}!_%"]) as $row){
                $old=$row['value'];
                if(!preg_match('/^(sync|scan([0-9]+))$/D',$old,$m)){continue;}
                $lock=$old==='sync'?'cf_panel_dns_'.$zone:'cf_panel_inventory_'.$m[2];
                if($old!==$owner&&!$this->db->acquireLock($lock)){$overlap=true;continue;}
                try{$this->release($zone,$old);$abandoned=true;}
                finally{if($old!==$owner){$this->db->releaseLock($lock);}}
            }
            if($abandoned){
                EntryHealth::invalidateUnverified($this->db,$zone);
                (new Audit($this->db))->write('system','dns.read_interrupted','主域名 #'.$zone.' 上次读取未提交，旧清理凭据已停用');
            }
            // Make the earlier read obsolete before fetching a newer page,
            // even if the earlier HTTP response commits first.
            $cache=new ZoneDns($this->db);
            if($overlap||$abandoned){$cache->markStale($zone);}
            $this->arm($zone,$owner);
            return $cache->revision($zone);
        });
    }

    /** Called inside the same transaction as the deletion and its audit. */
    public function protect(string $owner,int $target,array $plan):void
    {
        $zones=[$target=>true];
        foreach($plan as $item){
            if(!empty($item['zone_ref'])){$zones[(int)$item['zone_ref']]=true;}
        }
        foreach(array_keys($zones) as $zone){if($zone){$this->arm($zone,$owner);}}
    }

    public function finish(string $owner,bool $invalidate=false):void
    {
        $cache=new ZoneDns($this->db);
        foreach($this->db->all("SELECT name FROM settings WHERE name LIKE 'dns_guard_%' AND value=? FOR UPDATE",[$owner]) as $row){
            if(!preg_match('/^dns_guard_([0-9]+)_'.preg_quote($owner,'/').'$/D',$row['name'],$m)){continue;}
            $zone=(int)$m[1];
            if($invalidate){$cache->markStale($zone);}
            $this->release($zone,$owner);
        }
    }

    /** Only the Worker holding cf_panel_worker can consume a stranded check. */
    public function recoverWorker():bool
    {
        $row=$this->db->one("SELECT value FROM settings WHERE name LIKE 'dns_guard_%'
            AND (value LIKE 'op%' OR value LIKE 'job%') ORDER BY name LIMIT 1");
        if(!$row||!preg_match('/^(op|job)([0-9]+)$/D',$row['value'],$m)){return false;}
        $this->db->writeWithRetry(function()use($row,$m){
            $this->finish($row['value'],true);
            $source=($m[1]==='op'?'DNS #':'任务 #').$m[2];
            (new Audit($this->db))->write('worker','entry.cleanup_skipped',$source.' 核验中断，已保留入口，请重新同步全部 DNS');
        });
        return true;
    }
}
