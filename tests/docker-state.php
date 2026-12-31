<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

use Panel\Core\{Config,Database};

// Read-only digest for checking that container replacement retains state.
try {
    if(getenv('TEST_HTTP_ISOLATED')!=='1'||!Config::installed()) { throw new RuntimeException('Requires the installed disposable Docker test site'); }
    $config=Config::read();
    $db=new Database($config['db']);
    $driver=getenv('TEST_INSTALL_DB_DRIVER')?:'mysql';
    if($db->driver!==$driver||($driver==='mysql'&&$config['db']['name']!=='cf_panel_docker_preview')) { throw new RuntimeException('Unexpected Docker test database'); }
    if($db->value("SELECT value FROM settings WHERE name='preview_mode'")!=='1') { throw new RuntimeException('Cloud execution must be disabled for this fixture'); }
    $state=['config'=>hash_file('sha256',Config::storage('config.php')),'lock'=>hash_file('sha256',Config::storage('installed.lock'))];
    $from55=getenv('COMPARE_BETA55')==='1';
    foreach(['users','accounts','zones','profiles','entries','origins','domains','jobs','verification_records','dns_changes','domain_changes','dns_operations','managed_sources','entry_routes','api_tokens','migrations',
        'audit_logs','zone_dns_snapshots','discovery_runs','discovery_zones','discovery_items','idempotency_requests'] as $table) {
        $data=$db->all('SELECT * FROM `'.$table.'`');
        if($from55&&$table==='migrations'){
            $data=array_filter($data,fn($row)=>!in_array($row['name'],['012_entry_routing_version.sql','003_entry_routing_version.sql'],true));
        }
        if($from55&&$table==='entries'){
            foreach($data as &$row){
                if(isset($row['routing_version'])&&((int)$row['routing_version']!==(int)$row['target_version']||(int)$row['activation_version']!==1)){
                    throw new RuntimeException('Existing entry approval was not preserved');
                }
                unset($row['routing_version'],$row['activation_version']);
            }
            unset($row);
        }
        if($from55&&$table==='audit_logs'){file_put_contents('php://stderr',count($data)." historical audit rows\n");}
        $rows=array_map(static fn(array $row):string=>json_encode($row,JSON_THROW_ON_ERROR),$data);
        sort($rows,SORT_STRING);
        $state[$table]=hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));
    }
    $ignore="'worker_heartbeat'";
    $state['settings']=hash('sha256',json_encode($db->all("SELECT * FROM settings WHERE name NOT IN ($ignore) ORDER BY name"),JSON_THROW_ON_ERROR));
    if(!(int)$db->value('SELECT COUNT(*) FROM users')||is_file(Config::storage('install-token'))) { throw new RuntimeException('Administrator or one-time installation lock is invalid'); }
    echo hash('sha256',json_encode($state,JSON_THROW_ON_ERROR)).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
