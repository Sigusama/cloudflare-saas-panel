<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);

use Panel\Core\Database;
use Panel\Services\Audit;

// Exercise the actual local audit tables with identical timestamps and a second writer.
(static function(Database $db):void {
    $job=$db->one('SELECT id,domain_id FROM jobs ORDER BY id LIMIT 1');
    $audit=new Audit($db);
    $actor='history-page-test';
    $filter=['domain_id'=>(string)$job['domain_id'],'actor'=>$actor];
    $empty=$audit->page($filter+['after_id'=>'0','count_only'=>'1'],1,30);
    check($empty['total']===0&&$empty['items']===[]&&$empty['latest_id']===null,'empty log watch starts at zero');
    $db->transaction(static function()use($db,$actor,$job){
        for($i=1;$i<=64;$i++){
            $db->run("INSERT INTO audit_logs(actor,event,message,domain_id,job_id,created_at) VALUES(?,?,?,?,?,?)",
                [$actor,$i%2?'job.error':'domain.retry','History '.$i,$job['domain_id'],$job['id'],'2026-01-01 00:00:00']);
        }
    });
    $snapshot=$db->all('SELECT * FROM audit_logs WHERE actor=? ORDER BY id DESC',[$actor]);
    $page=$audit->page($filter,1,30);
    check($page['total']===64&&$page['items']===array_slice($snapshot,0,30),'audit pagination orders identical timestamps by ID');
    $peer=new Audit(new Database(\Panel\Core\Config::read()['db']));
    $peer->write($actor,'dns.error','New log',$job['domain_id']);
    $pinned=$filter+['max_id'=>(string)$page['items'][0]['id']];
    $middle=$audit->page($pinned,2,30);$end=$audit->page($pinned,3,30);
    check($middle['total']===64&&$end['total']===64&&array_merge($page['items'],$middle['items'],$end['items'])===$snapshot,
        'anchored audit traversal is complete with no gaps or duplicates after another connection writes');
    $failure=$audit->page($filter+['job_id'=>(string)$job['id'],'errors_only'=>'1'],2,30);
    check($failure['total']===32&&array_column($failure['items'],'message')===['History 3','History 1'],
        'historical task errors paginate independently of other events');
    check($audit->page($filter+['errors_only'=>'1'],1,30)['total']===33&&$audit->page($pinned,4,30)['items']===[],
        'a fresh read includes the new unassigned error and an out-of-range page is empty');
    $new=$filter+['after_id'=>$pinned['max_id'],'errors_only'=>'1'];
    $count=$audit->page($new+['count_only'=>'1'],1,30);
    check($count['total']===1&&$count['items']===[]&&$count['latest_id']>$pinned['max_id']
        &&$audit->page($new+['job_id'=>$job['id'],'count_only'=>'1'],1,30)['total']===0,'count returns only matching IDs without loading bodies');
    $peer->write($actor,'job.error','More during click',$job['domain_id'],$job['id']);
    $peer->write($actor,'domain.retry','Not an error',$job['domain_id'],$job['id']);
    $domains=new \Panel\Services\DomainService($db);
    $updates=$domains->logUpdates((int)$job['domain_id'],['job_id'=>$job['id'],'after_id'=>$count['latest_id'],'errors_only'=>'1']);
    $task=array_column($updates['jobs'],null,'id')[$job['id']];
    check($updates['total']===1&&$task===$db->one('SELECT id,stage,status FROM jobs WHERE id=?',[$job['id']])
        &&!array_key_exists('items',$updates),'polling returns a matching error count and task label without log bodies');
    $quiet=$domains->logUpdates((int)$job['domain_id'],['job_id'=>$job['id'],'after_id'=>$updates['latest_id'],'errors_only'=>'1']);
    check($quiet['total']===0&&$quiet['latest_id']===null&&$quiet['jobs']===$updates['jobs'],
        'task labels are independent of new matching errors');
    $shown=$audit->page($new+['max_id'=>$count['latest_id']],1,30);
    $later=$audit->page(['after_id'=>$count['latest_id']]+$new,1,30);
    check($shown['total']===1&&$later['total']===1&&$shown['items'][0]['message']==='New log'
        &&$later['items'][0]['message']==='More during click','events arriving during the load are reserved for the next prompt');
    check($snapshot===$db->all('SELECT * FROM audit_logs WHERE actor=? AND id<=? ORDER BY id DESC',[$actor,$pinned['max_id']]),
        'audit reads preserve every original row');
})($db);
