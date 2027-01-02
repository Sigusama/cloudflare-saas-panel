<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Core\{Config,Crypto};
use Panel\Cloudflare\CloudflareClient;
use Panel\Jobs\Worker;
use Panel\Services\Cloud;

// Loaded only by the isolated lock peer. No real credentials or network transport.
if(PHP_SAPI!=='cli'||!isset($hold,$db,$id,$mode)){exit(1);}
require __DIR__.'/FakeCloudflare.php';
$row=$db->one("SELECT d.hostname,d.cf_hostname_id FROM domains d JOIN jobs j ON d.id=j.domain_id
    WHERE j.id=? AND j.stage IN ('change_origin','change_restore') AND j.status IN ('queued','waiting')",[$id]);
if(!$row||!str_ends_with($row['hostname'],'.readback67.test')){throw new RuntimeException('Missing test origin job');}
$file=Config::storage('origin-'.$id.'.json');
$fixture=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
$fake=new FakeCloudflare('readback67','readback67.test');
$fake->ready=true;
$fake->fallbackOrigin=['origin'=>'default.readback67.test','status'=>'active'];
$fake->records=$fixture['records'];
$fake->hostnames=$fixture['hostnames'];
$wire=new class($fake,$mode,$row['cf_hostname_id'],$file,$hold) extends CloudflareClient {
    private bool $written=false;
    public function __construct(private FakeCloudflare $fake,private string $mode,private string $host,
        private string $file,private Closure $hold){parent::__construct('simulated');}
    public function request(string $method,string $path,?array $body=null,array $query=[]):array
    {
        $origin=str_ends_with($path,'/custom_hostnames/'.$this->host);
        if($method==='GET'){
            if($origin&&($this->written||$this->mode==='interrupt-origin-read')){($this->hold)();}
            return $this->fake->request($method,$path,$body,$query);
        }
        if(!$origin||$method!=='PATCH'||$this->written||$this->mode==='interrupt-origin-read'){
            throw new RuntimeException('Unexpected write');
        }
        if($this->mode==='interrupt-origin-intent'){($this->hold)();}
        $result=$this->fake->request($method,$path,$body,$query);
        $this->written=true;
        Config::atomicWrite($this->file,json_encode(['records'=>$this->fake->records,'hostnames'=>$this->fake->hostnames,
            'patches'=>1],JSON_THROW_ON_ERROR));
        if($this->mode==='interrupt-origin-lost'){($this->hold)();}
        return $result;
    }
};
$cloud=new Cloud($db,new Crypto(Config::read()['key']),static fn()=>$wire);
(new Worker($db,$cloud))->once();
throw new RuntimeException('Origin Worker missed its interruption point');
