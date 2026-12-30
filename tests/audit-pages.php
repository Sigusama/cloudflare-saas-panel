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
    check($snapshot===$db->all('SELECT * FROM audit_logs WHERE actor=? AND id<=? ORDER BY id DESC',[$actor,$pinned['max_id']]),
        'audit reads preserve every original row');
})($db);
