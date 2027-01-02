<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

if(PHP_SAPI!=='cli'){exit(1);}

// The previous suite passed even when PHP printed warnings. Keep native reporting
// and fail at shutdown so application exception handlers cannot hide a diagnostic.
(static function():void {
    error_reporting(E_ALL);
    $count=0;
    set_error_handler(static function(int $level,string $message,string $file,int $line)use(&$count):bool{
        // Surface the failing code location even with display_errors disabled.
        // Avoid logging raw diagnostic text, which may contain fixture credentials.
        if(error_reporting()&$level){
            static $seen=[];
            $count++;
            $site=basename($file).':'.$line.' (level '.$level.')';
            if(!isset($seen[$site])){fwrite(STDERR,"PHP diagnostic at $site\n");$seen[$site]=true;}
        }
        return false;
    },E_WARNING|E_NOTICE|E_DEPRECATED|E_USER_WARNING|E_USER_NOTICE|E_USER_DEPRECATED);
    register_shutdown_function(static function()use(&$count):void{
        if($count){
            fwrite(STDERR,"FAIL PHP emitted $count unexpected diagnostics\n");
            exit(1);
        }
    });
})();
