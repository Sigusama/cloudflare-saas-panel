<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Core\{Config,Database};
use Panel\Jobs\WorkerSupervisor;

if(PHP_SAPI!=='cli'||PHP_OS_FAMILY!=='Linux'){return;}
if(realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__){
    require dirname(__DIR__).'/app/bootstrap.php';
    if(!preg_match('~/work/test-storage-[0-9a-f]+$~D',Config::storage())){exit(2);}
    $db=new Database(Config::read()['db']);
    if(!$db->acquireLock('cf_panel_worker')){exit(3);}
    $pulse=fopen('php://fd/3','w');
    for($i=0;$i<6;$i++){fwrite($pulse,'.');usleep(500000);}
    file_put_contents(Config::storage('watchdog-held'),'1');
    sleep(30);
    exit(4);
}
(function()use($db){
    $logs=fn()=>(int)$db->value("SELECT COUNT(*) FROM audit_logs WHERE event='worker.timeout'");
    $before=$logs();
    $exit=WorkerSupervisor::run([PHP_BINARY,__FILE__],2);
    check($exit===124&&is_file(Config::storage('watchdog-held')),'supervisor keeps a live child and terminates only after missing progress');
    check($logs()===$before+1&&$db->acquireLock('cf_panel_worker',5),'timed-out process releases its real lock and emits a single audit');
    $db->releaseLock('cf_panel_worker');
})();
