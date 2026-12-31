<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Jobs;

use Panel\Core\{Config,Database};
use Panel\Services\Audit;

/** Watch only the child we started. Never infer lock ownership from a shared heartbeat. */
final class WorkerSupervisor
{
    public static function run(array $command,int $timeout):int
    {
        $child=proc_open($command,[0=>STDIN,1=>STDOUT,2=>STDERR,3=>['pipe','w']],$pipes,
            BASE_PATH,null,['bypass_shell'=>true,'create_no_window'=>true]);
        if(!is_resource($child)){throw new \RuntimeException('Cannot start worker');}
        $pulse=$pipes[3];
        stream_set_blocking($pulse,false);
        $last=hrtime(true);
        $expired=false;
        try{
            while(($state=proc_get_status($child))['running']){
                $data=fread($pulse,4096);
                if($data!==false&&$data!==''){$last=hrtime(true);}
                if(hrtime(true)-$last>=$timeout*1_000_000_000){
                    $expired=true;
                    proc_terminate($child);
                    for($i=0;$i<50&&proc_get_status($child)['running'];$i++){usleep(100000);}
                    if(proc_get_status($child)['running']){proc_terminate($child,9);}
                    break;
                }
                usleep(250000);
            }
        }finally{
            fclose($pulse);
            // Wait for OS-level lock release before exiting to the restart manager.
            $exit=proc_close($child);
        }
        if(!$expired){return $state['exitcode']>=0?$state['exitcode']:$exit;}
        $message='Worker timeout after '.$timeout.'s (PID '.$state['pid'].')';
        error_log($message);
        if(Config::installed()){
            $db=new Database(Config::read()['db']);
            (new Audit($db))->write('system','worker.timeout',$message);
        }
        return 124;
    }
}
