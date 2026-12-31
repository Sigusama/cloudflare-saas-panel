<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

(function()use(&$jar,$credentials,$headers,$writeAuth,$database,$zoneId,$profileId,$entryId){
    $key='review55-'.bin2hex(random_bytes(5));
    $name='case-'.bin2hex(random_bytes(4));
    $url='/api/v1/zones/'.$zoneId.'/records';
    $post=fn($suffix,$letter)=>requestHttp($url,'POST',[
        'name'=>$name.$suffix,'type'=>'A','source_ip'=>'9.9.9.10','dns_mode'=>'dns_only',
        'profile_id'=>$profileId,'entry_id'=>$entryId
    ],[...$writeAuth,'Idempotency-Key: '.$key.$letter],false);
    $one=$post('one','A');$two=$post('two','a');
    expectHttp($one['status']===202&&$two['status']===202
        &&$one['json']['data']['items'][0]['domain_id']!==$two['json']['data']['items'][0]['domain_id'],
        'case-distinct new idempotency keys create separate operations');
    expectHttp($post('one','A')['json']['data']===$one['json']['data']&&$post('two','A')['status']===409,
        'exact key still replays the same payload and refuses conflicts');

    $primary=$jar;
    $peer=$primary.'.other';
    try{
        $jar=$peer;
        $csrf=csrfHttp(requestHttp('/login')['text']);
        expectHttp(requestHttp('/login','POST',$credentials,['X-CSRF-Token: '.$csrf])['status']===200,'second administrator session signs in');
        $jar=$primary;
        $ep='/api/admin/password';
        $next=bin2hex(random_bytes(18));
        $count=fn()=>(int)$database->value("SELECT COUNT(*) FROM audit_logs WHERE event='auth.password_changed'");
        $before=$count();
        expectHttp(requestHttp($ep,'POST',['current_password'=>$credentials['password'],'password'=>$next],$headers)['status']===200,
            'administrator password rotation succeeds');
        try{
            expectHttp(requestHttp('/api/admin/tokens')['status']===200,'rotating session retains access');
            $jar=$peer;
            expectHttp(requestHttp('/api/admin/tokens')['status']===401&&requestHttp('/')['status']===302,
                'other sessions require a new login for dashboard and admin API');
            expectHttp(requestHttp('/api/v1/zones','GET',null,$writeAuth,false)['status']===200,'independent API key is unaffected by administrator password rotation');
        }finally{
            $jar=$primary;
            expectHttp(requestHttp($ep,'POST',['current_password'=>$next,'password'=>$credentials['password']],$headers)['status']===200,
                'isolated fixture password restored');
        }
        expectHttp($count()===$before+2,'password changes each have exactly one audit');
    }finally{$jar=$primary;if(is_file($peer)){unlink($peer);}}
})();
