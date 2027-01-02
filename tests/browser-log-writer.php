<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Core\{Config, Database};
use Panel\Services\Audit;

if(PHP_SAPI!=='cli'){exit(1);}
require dirname(__DIR__).'/app/bootstrap.php';
require __DIR__.'/strict-diagnostics.php';

// Only append to the disposable moved fixture created by browser-init.js.
$dir=realpath(Config::storage());
if(!$dir || dirname($dir)!==realpath(sys_get_temp_dir()) || !str_starts_with(basename($dir),'cf-panel-browser-')){
    throw new RuntimeException('Temporary browser storage required');
}
$config=Config::read()['db'];
$prefix=getenv('TEST_BROWSER_MYSQL_PREFIX');
if(($config['driver']??'mysql')!=='sqlite' && (!$prefix || $config['host']!=='127.0.0.1' || $config['name']!==$prefix.'_moved_test')){
    throw new RuntimeException('Unexpected browser database');
}
$db=new Database($config);
if((int)$db->value("SELECT value FROM settings WHERE name='preview_mode'")!==1
    ||$db->value('SELECT hostname FROM domains WHERE id=1')!=='again.first.test'){
    throw new RuntimeException('Unexpected fixture');
}
$audit=new Audit($db);
$action=$argv[1]??'';
$db->transaction(static function()use($action,$audit){
    $count=match($action){'seed'=>60,'batch'=>31,'during','empty'=>1,'snapshot'=>0};
    for($i=1;$i<=$count;$i++){
        $audit->write('log-reader','job.error',$action.' error '.$i,1,$action==='empty'?1:2);
    }
    if($action==='batch'){
        $audit->write('log-reader','domain.retry','Other event',1,2);
        $audit->write('log-reader','job.error','No task',1);
        $audit->write('log-reader','job.error','Other domain',2);
    }
});
// Compare the entire raw history, not just its first page or a total.
echo json_encode(array_map(static fn($row)=>hash('sha256',serialize($row)),
    $db->all('SELECT * FROM audit_logs ORDER BY id')),JSON_THROW_ON_ERROR);
