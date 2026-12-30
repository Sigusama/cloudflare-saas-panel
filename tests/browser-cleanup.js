// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
const assert=require('node:assert/strict');
const {spawn,execFileSync}=require('node:child_process');
const {once}=require('node:events');

module.exports=async function checkCleanup({browser,url,password,php,flags,options}){
    const ctx=await browser.newContext({locale:'zh-CN',serviceWorkers:'block'});
    const page=await ctx.newPage();
    page.setDefaultTimeout(15000);
    const api=url+'/api/admin/accounts/cleanup/';
    const click=selector=>page.locator(selector).click();
    const action=async(selector,path)=>{
        const response=page.waitForResponse(api+path);
        await click(selector);
        const r=await response;
        return [r.status(),await r.json()];
    };
    const confirm='#confirm-account-cleanup',retry='#retry-account-cleanup';
    const peer=[...flags,'tests/dns-lock-peer.php'];
    try{
        await page.route('**/*',r=>new URL(r.request().url()).origin===url?r.continue():r.abort());
        await page.goto(url+'/login');
        await page.fill('[name="username"]','browser-test');
        await page.fill('[name="password"]',password);
        await click('[data-auth="/login"] button.primary');
        await page.waitForURL(url+'/');
        await page.locator('#refresh:enabled').waitFor();
        await click('[data-page="entries"]');
        await click('#entry-recheck');
        await page.locator('#recheck-preview:enabled').waitFor();
        await click('#recheck-preview');
        await page.locator('#recheck-confirm:enabled').waitFor();
        const response=page.waitForResponse(url+'/api/admin/entries/recheck/confirm');
        await click('#recheck-confirm');
        assert.equal((await response).status(),200);
        await page.locator('#entries-list [data-config-delete="entries"][data-config-id="6"]:enabled').waitFor();
        assert.equal(await page.locator('#entries-list .entry-history').count(),2);
        console.log('PASS fresh confirmation releases just the historical reference and refreshes configuration');
        const [status,first]=await action('#preview-entry-cleanup','preview');
        assert.equal(status,200);
        assert.equal(first.data.totals.invalid_entries,2);
        await page.locator(confirm+':enabled').waitFor();
        const writer=spawn(php,[...peer,'entry','4','0'],options);
        const closed=once(writer,'close');
        try{
            let ready='';
            for await(const chunk of writer.stdout){ready+=chunk;if(ready.includes('locked'))break;}
            assert.match(ready,/locked/);
            const [busy,error]=await action(confirm,'confirm');
            assert.equal(busy,503);
            assert.equal(error.error.code,'cleanup_busy');
            await page.locator(retry).waitFor();
            assert.match(await page.locator('#account-cleanup-status').textContent(),/重新预览/);
            assert.ok(await page.locator(confirm).isHidden());
        }finally{
            writer.stdin.end();
            assert.equal((await closed)[0],0);
        }
        const csrf=await page.locator('meta[name="csrf-token"]').getAttribute('content');
        const replay=await ctx.request.post(api+'confirm',{headers:{'X-CSRF-Token':csrf},data:{confirm:true,preview_token:first.data.preview_token}});
        assert.equal(replay.status(),409);
        const [,second]=await action(retry,'preview');
        assert.equal(second.data.totals.invalid_entries,2);
        assert.notEqual(second.data.preview_token,first.data.preview_token);
        await page.locator(confirm+':enabled').waitFor();
        execFileSync(php,[...peer,'browser-guard','1','0'],options);
        const [changed,result]=await action(confirm,'confirm');
        assert.equal(changed,409);
        assert.equal(result.error.code,'cleanup_preview_changed');
        const [,blocked]=await action(retry,'preview');
        assert.deepEqual(blocked.data.totals,{recheck_receipts:1});
        assert.deepEqual(blocked.data.items.map(item=>item.name),['legacy.second.test']);
        assert.ok(blocked.data.skipped.some(item=>item.reason==='dns_sync_pending'));
        const logs=(await (await ctx.request.get(url+'/api/v1/logs?per_page=100')).json()).data.items;
        assert.ok(!logs.some(x=>['entry.invalid_archived','local.history_cleaned'].includes(x.event)));
        console.log('PASS database write timeout requires a new cleanup preview, rejects replay and protects pending entries');
        await page.locator(confirm+':enabled').waitFor();
        const [ok,cleaned]=await action(confirm,'confirm');
        assert.equal(ok,200);
        assert.deepEqual(cleaned.data.totals,{recheck_receipts:1});
        await click('#cancel-account-cleanup');
        const [,empty]=await action('#preview-entry-cleanup','preview');
        assert.equal(empty.data.preview_token,null);
        assert.ok(await page.locator(confirm).isHidden());
        const after=(await (await ctx.request.get(url+'/api/v1/logs?per_page=100')).json()).data.items;
        assert.equal(after.filter(x=>x.event==='local.history_cleaned').length,1);
        assert.ok(!after.some(x=>['entry.invalid_archived','entry.protection_restored'].includes(x.event)));
        console.log('PASS confirm only the unused receipt, preserve held entries, and preview an empty list');
    }finally{await ctx.close();}
};
