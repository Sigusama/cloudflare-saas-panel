<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
use Panel\Jobs\Worker;
use Panel\Services\{Diagnostics,ZoneRecords};

(function()use($db,$cloud,$configs,$service,&$clients){
    // Exercise both real cURL handles without DNS or network access. An invalid
    // loopback port fails inside cURL before any connection can be attempted.
    $client=new class('fixture-only') extends \Panel\Cloudflare\CloudflareClient {
        public function invalidRequest():array{return $this->send('GET','https://127.0.0.1:invalid/',[],null);}
    };
    [$body,$status,$errno]=$client->invalidRequest();
    check($body===false&&$status===0&&$errno===CURLE_URL_MALFORMAT,'Cloudflare transport retains cURL error details without a provider request');
    $local=new class extends Diagnostics {
        public function invalidRequest():array{
            return $this->transfer('127.0.0.1:invalid','127.0.0.1',['path'=>'/','timeout_seconds'=>3,'keyword'=>''],false);
        }
    };
    $result=$local->invalidRequest();
    check(!$result['ok']&&$result['http_status']===0&&$result['curl_errno']!==0,'HTTPS diagnostics preserve transport errors without a network connection');

    $probe=new class extends Diagnostics {
        public array $responses=[];
        public array $addresses=['192.0.2.36'];
        protected function resolve(string $target):array{return $this->addresses;}
        protected function transfer(string $hostname,string $ip,array $options,bool $retry):array
        {
            if(!$this->responses){throw new RuntimeException('Unexpected extra HTTPS attempt');}
            return array_shift($this->responses)+['ok'=>true,'http_status'=>200,'curl_errno'=>0,'connect_ms'=>1,
                'tls_ms'=>2,'ttfb_ms'=>3,'total_ms'=>4,'too_large'=>false,'keyword_matched'=>null];
        }
    };
    $options=['path'=>'/test?token=hidden','keyword'=>'private-value'];
    $test=function($rows,$extra=[])use($probe,$options){
        $probe->responses=$rows;
        return $probe->check('probe.tls.test',$extra+$options);
    };
    $transport=fn($errno)=>['curl_errno'=>$errno,'http_status'=>0,'ok'=>false,'ttfb_ms'=>0];
    // Some cURL builds report a nonzero start-transfer time even though
    // neither the TCP connection nor the TLS handshake completed.
    $timeout=['ok'=>false,'http_status'=>0,'curl_errno'=>28,'connect_ms'=>0,'tls_ms'=>0,
        'ttfb_ms'=>6014.64,'total_ms'=>6014.64,'headers_complete'=>false];
    foreach(['connect_timeout'=>[0,0],'tls_timeout'=>[8,0],'response_timeout'=>[8,17]] as $code=>[$tcp,$tls]){
        $failure=['connect_ms'=>$tcp,'tls_ms'=>$tls]+$timeout;
        $result=$test([$failure,[]]);
        $first=$result['results'][0];
        check($first['failure_code']===$code&&$first['retryable']&&$first['ttfb_ms']==0&&$result['success']
            &&$result['retry']&&count($result['results'])===2,'no HTTP response despite nonzero cURL timer: '.$code);
    }
    $four=['_connect_ips'=>['192.0.2.1','192.0.2.2','192.0.2.3','192.0.2.4'],'timeout_seconds'=>16];
    $result=$test(array_fill(0,5,$timeout),$four);
    check($result['transient']&&array_column($result['results'],'timeout_seconds')===[16,16,16,16,6]
        &&array_column($result['results'],'retry')===[false,false,false,false,true],
        'four unreachable addresses get one bounded short retry in total');
    $partial=$test([['headers_received'=>true]+$timeout]);
    check($partial['failure_code']==='header_timeout'&&!$partial['retryable']&&!$partial['transient'],
        'actual partial headers prevent retries even before a status code is available');
    foreach([
        'connect_timeout'=>$transport(28)+['connect_ms'=>0,'tls_ms'=>0],
        'tls_timeout'=>$transport(28)+['tls_ms'=>0],
        'response_timeout'=>$transport(28),
        'empty_response'=>$transport(52),
        'receive_failed'=>$transport(56),
        'send_failed'=>$transport(55),
        'connect_failed'=>$transport(7),
        'tls_failed'=>$transport(35),
    ] as $code=>$failure){
        $result=$test([$failure,$failure]);
        check(!$result['success']&&$result['failure_code']===$code&&$result['retry']&&count($result['results'])===2,'HTTPS distinguishes and bounds '.$code);
    }
    foreach([
        'body_timeout'=>['curl_errno'=>28,'http_status'=>200],
        'header_timeout'=>['curl_errno'=>28,'http_status'=>200,'headers_complete'=>false],
        'certificate_failed'=>$transport(60),
        'http_status'=>['http_status'=>503],
        'keyword_mismatch'=>['keyword_matched'=>false],
        'response_too_large'=>['too_large'=>true,'curl_errno'=>23],
        'receive_failed'=>['curl_errno'=>56],
        'transfer_failed'=>['curl_errno'=>18],
    ] as $code=>$failure){
        $result=$test([$failure]);
        check(!$result['success']&&$result['failure_code']===$code&&!$result['retryable'],'no extra HTTPS retry for '.$code);
    }
    foreach([2,31,null,'6',true,3.5] as $invalid){
        rejects(fn()=>$test([],['timeout_seconds'=>$invalid]),422,'reject invalid HTTPS timeout');
    }
    $result=$test([$transport(28),[]],['timeout_seconds'=>3]);
    check(array_column($result['results'],'timeout_seconds')===[3,3],'retry never exceeds a shorter custom timeout');
    $result=$test([$transport(52),['keyword_matched'=>true]]);
    check($result['success']&&$result['retry']&&$result['results'][0]['curl_errno']===52,'one transient disconnect recovers with error details');
    check(!preg_match('/hidden|private-value/',json_encode($result)),'probe never logs the query or expected keyword');
    $ips=['_connect_ips'=>['192.0.2.36','192.0.2.37']];
    $result=$test([$transport(7),[]],$ips);
    check($result['success']&&$result['ip']==='192.0.2.37'&&!$result['retry'],'fallback address takes priority');
    $result=$test([$transport(60),[]],$ips+['_require_all'=>true]);
    check(!$result['success']&&$result['ip']==='192.0.2.36'&&$result['curl_errno']===60,'IP group failure points to failed address, not final success');
    rejects(fn()=>$test([],['_connect_ips'=>['127.0.0.1']]),422,'loopback still blocked before transfer');
    $probe->addresses=[];
    rejects(fn()=>$test([]),503,'DNS pending remains recoverable');

    $db->run('UPDATE domains SET next_check_at=NULL');
    $cf=new FakeCloudflare('tls-zone','tls.test');$cf->ready=true;
    $cf->fallbackOrigin=['origin'=>'default.tls.test','status'=>'active'];
    $account=$configs->save('accounts',['name'=>'HTTPS','token'=>str_repeat('u',40)],'test');
    $clients[$account]=$cf;$configs->sync($account);
    $zone=(int)$db->value('SELECT id FROM zones WHERE account_id=?',[$account]);
    $profile=$configs->save('profiles',['name'=>'TLS','account_id'=>$account,'zone_id'=>$cf->zone,'fallback_origin'=>'default.tls.test'],'test');
    $entry=$configs->save('entries',['name'=>'TLS probe','kind'=>'cname','targets'=>['edge.tls.test']],'test');
    $id=(new ZoneRecords($db))->create($zone,['name'=>'www','dns_mode'=>'preferred','entry_id'=>$entry,'profile_id'=>$profile,
        'source_ip'=>'192.0.2.36','source_prefix'=>'src-test'],'test')['items'][0]['domain_id'];
    $worker=new Worker($db,$cloud,$probe);
    tick($worker,$db,6);
    $latest=fn()=>$service->detail($id)['jobs'][0];
    check($latest()['progress']['last_https_failure']['failure_code']==='dns_pending','job records DNS pending before transport');
    $probe->addresses=['192.0.2.36'];$probe->responses=[$transport(52),$transport(52)];
    tick($worker,$db);
    $last=$latest()['progress']['last_https_failure'];
    check($last['curl_errno']===52&&$last['retry']&&$last['tls_ms']===2&&!isset($last['ip'],$last['path']),'job retains limited timing and curl data');
    $probe->responses=[[]];
    tick($worker,$db,2);
    check($latest()['status']==='completed'&&$service->detail($id)['status']==='active'&&$latest()['progress']['last_https_failure']===$last,'last HTTPS failure survives retry and cleanup');
})();
