<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
use Panel\Core\{AppException,Config,Crypto,Database};
use Panel\Jobs\Worker;
use Panel\Services\{AccountCleanup,Cloud};

// run.php has just installed a new, dedicated database. Never change a user schema.
(function(Database $db,Crypto $crypto){
    $files=array_map('basename',$db->migrationFiles());
    $first=$files[0];$last=$db->driver==='sqlite'?'002_entry_target_version.sql':'010_entry_target_version.sql';
    $fresh=new Database(Config::read()['db']);
    $worker=new Worker($fresh,new Cloud($fresh,$crypto));
    $history=$db->all('SELECT * FROM audit_logs ORDER BY id');
    $blocked=static function(callable $run,string $code,string $text=''):bool{
        try{$run();}catch(AppException $e){
            return $e->status===503&&$e->errorCode===$code&&str_contains($e->getMessage(),$text);
        }
        return false;
    };
    $db->run('DELETE FROM migrations WHERE name=?',[$first]);
    try{
        check($fresh->pendingMigrations()===[$first]&&$blocked(fn()=>$worker->once(),'migration_required',$first),
            'worker refuses a missing earlier migration even when the latest is recorded');
        check(!$db->value("SELECT 1 FROM settings WHERE name='worker_heartbeat'"),'no heartbeat before schema readiness');
    }finally{$db->run('INSERT INTO migrations(name) VALUES(?)',[$first]);}
    $db->run('DELETE FROM migrations WHERE name=?',[$last]);
    check($blocked(fn()=>$fresh->requireCurrentSchema(),'migration_required',$last),'missing migration names are actionable');
    $db->migrate();
    check(!$fresh->pendingMigrations(),'a missing version ledger row is restored without duplicating the column');
    $db->run('ALTER TABLE entries RENAME COLUMN target_version TO fixture_target_version');
    try{
        check($blocked(fn()=>$worker->once(),'schema_mismatch'),'a mismatched ledger cannot silently reset historical target versions');
    }finally{$db->run('ALTER TABLE entries RENAME COLUMN fixture_target_version TO target_version');}
    $fresh->requireCurrentSchema();
    // Exercise the actual pre-beta.38 shape on the newly installed empty table.
    check(!(int)$db->value('SELECT COUNT(*) FROM entries'),'migration fixture has no business entries');
    $db->run('DELETE FROM migrations WHERE name=?',[$last]);
    $db->run('ALTER TABLE entries DROP COLUMN target_version');
    check($blocked(fn()=>$worker->once(),'migration_required',$last),'legacy schema is stopped before the missing field can be read');
    $db->migrate();
    $fresh->requireCurrentSchema();
    check($history===$db->all('SELECT * FROM audit_logs ORDER BY id'),'readiness checks and migration preserve audit history');

    if($db->driver==='mysql'&&getenv('TEST_MYSQL_UNIFORM')!=='1'){
        // Reproduce a pre-beta.53 installation, even on CI with uniform server defaults.
        $collation=$db->value("SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='entries' AND COLUMN_NAME='hostname'");
        $other=$collation==='utf8mb4_unicode_ci'?'utf8mb4_bin':'utf8mb4_unicode_ci';
        foreach(['entry_routes','managed_sources'] as $table){
            $db->run("ALTER TABLE $table CONVERT TO CHARACTER SET utf8mb4 COLLATE $other");
        }
        check((int)$db->value("SELECT COUNT(DISTINCT TABLE_COLLATION) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ('entries','entry_routes')")===2,'entire MySQL integration suite runs against mixed legacy collations');
    }
    foreach(['resources','history','accounts','zones'] as $scope){
        $session=[];
        $preview=(new AccountCleanup($db))->previewHistory('user:1',$session,['scope'=>$scope]);
        check(!$preview['items']&&!$preview['preview_token'],'fresh cleanup preview succeeds for '.$scope);
    }
})($db,$crypto);
