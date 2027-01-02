<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use Panel\Core\{Config, Database, Crypto};
use Panel\Services\{Installer, Cloud};
use Panel\Jobs\Worker;

$command=$argv[1]??'help';
try {
    if ($command==='version'||$command==='--version') { echo 'Cloudflare SaaS自动接入面板 '.\Panel\Core\Version::current()."\n";exit(0); }
    if($command==='upgrade:check'||getenv('PANEL_REQUIRE_INSTALLED')==='1'){
        if(!Config::installed()){throw new RuntimeException('Missing config.php or installed.lock. Check the original storage mount.');}
        if($command==='upgrade:check'){
            $config=Config::read();
            if(getenv('DB_DRIVER')&&getenv('DB_DRIVER')!==($config['db']['driver']??'mysql')){
                throw new RuntimeException('DB_DRIVER does not match the installed database.');
            }
            $installed=new Database($config['db']);
            Installer::verifyInstallation($installed,$config['key']);
            // Older versions still need to run their pending migrations.
            if(!$installed->pendingMigrations()){$installed->verifyOperationalSchema();}
            echo "OK installed storage\n";
            exit(0);
        }
    }
    if ($command==='install:token') {
        if (Config::installed()) { echo "站点已安装，安装入口已锁定。\n";exit(0); }
        echo '一次性安装口令：'.(new Installer())->token()."\n请访问 /install 完成初始化。\n";exit(0);
    }
    if ($command==='check') {
        $installer=new Installer();
        $driver=Config::installed()?(Config::read()['db']['driver']??'mysql'):$installer->defaultDriver();
        $checks=$installer->checks($driver);
        foreach ($checks as $name=>$ok) { echo ($ok?'OK ':'FAIL ').$name."\n"; }
        if(Config::installed()){
            (new Database(Config::read()['db']))->requireCurrentSchema();
            echo "OK 数据库迁移\n";
        }
        exit(in_array(false,$checks,true)?1:0);
    }
    if ($command==='health:worker') {
        if (!Config::installed()) { echo "等待安装。\n";exit(0); }
        $db=new Database(Config::read()['db']);$db->requireCurrentSchema();
        $heartbeat=$db->value("SELECT value FROM settings WHERE name='worker_heartbeat'");
        exit($heartbeat&&time()-(strtotime($heartbeat)?:0)<90?0:1);
    }
    if($command==='worker:supervise'){
        $timeout=filter_var(getenv('PANEL_WORKER_TIMEOUT')?:600,FILTER_VALIDATE_INT,['options'=>['min_range'=>120,'max_range'=>86400]]);
        if(!$timeout){throw new RuntimeException('PANEL_WORKER_TIMEOUT must be 120..86400 seconds');}
        exit(\Panel\Jobs\WorkerSupervisor::run([PHP_BINARY,__FILE__,'worker','--supervised'],$timeout));
    }
    if ($command==='worker') {
        $pulse=in_array('--supervised',$argv,true)?fopen('php://fd/3','w'):null;
        $once=in_array('--once',$argv,true);
        do {
            if (!Config::installed()) { if ($once) { break; }if($pulse){fwrite($pulse,'.');}sleep(3);continue; }
            $config=Config::read();$db=new Database($config['db']);$worker=new Worker($db,new Cloud($db,new Crypto($config['key'])));
            do {
                if($pulse&&fwrite($pulse,'.')!==1){exit(1);}
                try { $worked=$worker->once(); }
                catch (\PDOException $e) {
                    if (!$db->lockConflict($e)||$once) { throw $e; }
                    $worked=false;
                }
                if (!$once) { sleep($worked?1:3); }
            } while (!$once);
        } while (!$once);
        exit(0);
    }
    if ($command==='migrate') {
        $config=Config::read();
        $db=new Database($config['db']);
        $db->operationalLock(function()use($db,$config){
            Installer::verifyInstallation($db,$config['key']);
            $db->migrate();
            $db->run("INSERT IGNORE INTO settings(name,value) VALUES('installation_key_id',?)",[hash('sha256',$config['key'])]);
        },30);
        echo "数据库迁移完成。\n";exit(0);
    }
    echo "命令：version | install:token | check | upgrade:check | migrate | worker [--once] | worker:supervise | health:worker\n";
} catch (\Throwable $e) { fwrite(STDERR,$e->getMessage()."\n");exit(1); }
