<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Core\{Config,Database};

if(PHP_SAPI!=='cli'){exit(1);}
require dirname(__DIR__).'/app/bootstrap.php';
require __DIR__.'/strict-diagnostics.php';
$dir=realpath((string)getenv('PANEL_STORAGE'));
if(!$dir||!preg_match('/^(test-storage-[a-f0-9]{10}|cf-panel-browser-[A-Za-z0-9_-]+)$/D',basename($dir))){
    throw new RuntimeException('Isolated fixture required');
}
$config=Config::read()['db'];
if(($config['driver']??'mysql')==='mysql'&&!str_ends_with($config['name'],'_test')){
    throw new RuntimeException('Test database required');
}
$db=new Database($config);
[, $mode,$id,$milliseconds]=$argv;
if(!ctype_digit($id)||!ctype_digit($milliseconds)||(int)$milliseconds>10000){exit(2);}
$hold=static function()use($milliseconds){
    echo "locked\n";fflush(STDOUT);
    if((int)$milliseconds){usleep((int)$milliseconds*1000);}
    else{fgets(STDIN);} // Explicit release or EOF on parent shutdown.
};
if($mode==='browser-guard'&&str_starts_with(basename($dir),'cf-panel-browser-')
    &&$db->value("SELECT id FROM users WHERE username='browser-test'")){
    (new \Panel\Services\DnsGuard($db))->protect('op1',(int)$id,[]);
    exit;
}
if($mode==='manual'){
    require __DIR__.'/FakeCloudflare.php';
    $fake=new FakeCloudflare('lock-target','lock-target.test');
    $fake->dnsPage=static function()use($hold){
        $hold();
        return ['result'=>[],'result_info'=>['page'=>1,'total_count'=>0]];
    };
    $cloud=new \Panel\Services\Cloud($db,new \Panel\Core\Crypto(Config::read()['key']),static fn()=>$fake);
    try{(new \Panel\Services\ZoneDns($db))->sync((int)$id,$cloud,'test');}
    catch(\Panel\Core\AppException $error){if($error->errorCode==='dns_snapshot_changed'){exit(0);}throw $error;}
    throw new RuntimeException('Older manual synchronization overwrote a newer observation');
}
$db->transaction(function()use($db,$mode,$id,$hold){
    $locked=match($mode){
        'cursor'=>$db->value('SELECT id FROM discovery_runs WHERE id=? FOR UPDATE',[$id]),
        'entry'=>$db->value('SELECT id FROM entries WHERE id=? FOR UPDATE',[$id]),
        'zone'=>$db->value('SELECT id FROM zones WHERE id=? FOR UPDATE',[$id]),
        'worker'=>$db->value("SELECT name FROM settings WHERE name LIKE 'dns_guard_%' AND value=? FOR UPDATE",['op'.$id]),
        'delete'=>$db->value("SELECT id FROM dns_operations WHERE id=? AND action='delete' AND write_planned=1 FOR UPDATE",[$id]),
        default=>false,
    };
    if(!$locked){throw new RuntimeException('Missing lock target');}
    $hold();
});
