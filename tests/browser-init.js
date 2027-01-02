// SPDX-License-Identifier: AGPL-3.0-only
'use strict';

// Start the real PHP router with a fresh isolated fixture. No production URL,
// existing storage, Cloudflare credentials or Worker are used.
const assert = require('node:assert/strict');
const {spawn, execFileSync} = require('node:child_process');
const {once} = require('node:events');
const {randomBytes} = require('node:crypto');
const fs = require('node:fs');
const net = require('node:net');
const os = require('node:os');
const path = require('node:path');
const {setTimeout: delay} = require('node:timers/promises');
const {chromium} = require('playwright-core');

const root = path.resolve(__dirname, '..');
const version = fs.readFileSync(path.join(root, 'VERSION'), 'utf8').trim();
const php = process.env.TEST_PHP || 'php';
const launchOptions={headless:true,...(process.env.CHROME_BIN?{executablePath:process.env.CHROME_BIN}:{channel:'chrome'})};
const flags = process.env.TEST_BROWSER_MYSQL_PREFIX || execFileSync(php, ['-m'], {encoding:'utf8', windowsHide:true}).includes('pdo_sqlite')
    ? [] : ['-d', 'extension=pdo_sqlite'];

async function freePort() {
    const socket = net.createServer();
    socket.listen(0, '127.0.0.1');
    await once(socket, 'listening');
    const {port} = socket.address();
    await new Promise(resolve => socket.close(resolve));
    return port;
}

async function checkZoneFilters(page) {
    const accounts=page.locator('#dns-account-filter');
    const zones=page.locator('#dns-zone-switch');
    const search=page.locator('#zone-search');
    const cards=page.locator('#zone-list strong');
    const first=['first.test','third.test'], second=['second.test'];
    const expectOverview=async (account,names)=>{
        assert.equal(await accounts.inputValue(),account);
        assert.equal(await zones.inputValue(),'','zone picker still shows the previous zone');
        assert.equal(await zones.isDisabled(),!names.length);
        assert.deepEqual(await zones.locator('option:not([value=""])').allTextContents(),names);
        assert.deepEqual(await cards.allTextContents(),names);
        assert.equal(await page.locator('#domain-rows tr').count(),0);
        assert.ok(await page.locator('#bulk-delete').isDisabled());
        assert.equal(new URL(page.url()).hash,'');
    };
    const open=async id=>{
        await page.locator('[data-zone="'+id+'"]').click();
        await page.locator('#domain-rows [data-raw-edit]').waitFor({state:'visible'});
        assert.equal(await zones.inputValue(),String(id));
    };
    // Observe the return path while the network cannot repair stale UI state.
    const checkReturn=async (action,account,names)=>{
        let release;
        const gate=new Promise(resolve=>{release=resolve;});
        const pattern='**/api/v1/zones';
        const hold=async route=>{await gate;await route.continue();};
        await page.route(pattern,hold);
        let request;
        try {
            [request]=await Promise.all([page.waitForRequest(pattern),action()]);
            await expectOverview(account,names);
        } finally {
            release();
            await page.unroute(pattern,hold);
        }
        assert.ok((await request.response()).ok());
        await expectOverview(account,names);
    };

    assert.deepEqual(await zones.locator('optgroup').evaluateAll(groups=>
        groups.map(group=>[...group.children].map(option=>option.textContent))),[first,second]);
    await search.fill('  SeCoNd  ');
    assert.deepEqual(await cards.allTextContents(),second,'the account name also matched');
    await accounts.selectOption('1');
    assert.deepEqual(await cards.allTextContents(),[]);
    await search.fill('team');
    assert.deepEqual(await cards.allTextContents(),[],'account-only search should be empty');
    await search.fill('THIRD');
    assert.deepEqual(await cards.allTextContents(),['third.test']);
    await open(3);
    await page.reload();
    await page.locator('#domain-rows [data-raw-edit]').waitFor();
    assert.equal(await accounts.inputValue(),'1','reloading the DNS page lost the account filter');
    assert.equal(await zones.inputValue(),'3');
    await checkReturn(()=>page.locator('#breadcrumb-domains').click(),'1',first);
    assert.equal(await search.inputValue(),'');
    for(const button of ['[data-page="domains"]','#back-zones','#breadcrumb-home']){
        await open(1);
        await checkReturn(()=>page.locator(button).click(),'1',first);
    }
    await open(3);
    await checkReturn(()=>zones.selectOption(''),'1',first);
    await open(1);
    await checkReturn(()=>page.goBack(),'1',first);
    await open(3);
    await page.locator('#domain-rows [data-record-select]').check();
    assert.ok(await page.locator('#bulk-delete').isEnabled());
    await checkReturn(()=>accounts.selectOption('2'),'2',second);
    await open(2);
    const records=await page.locator('#domain-rows').textContent();
    assert.match(records,/www\.second\.test/);
    assert.doesNotMatch(records,/first\.test|third\.test/);
    await checkReturn(()=>accounts.selectOption('3'),'3',[]);
    await page.reload();
    await page.waitForSelector('#dns-account-filter:enabled');
    await expectOverview('3',[]);
    await accounts.selectOption('1');
    await page.reload();
    await page.waitForSelector('#dns-account-filter:enabled');
    await expectOverview('1',first);
    await accounts.selectOption('');
    await page.reload();
    await page.waitForSelector('#dns-account-filter:enabled');
    assert.equal(await accounts.inputValue(),'');
    assert.deepEqual(await cards.allTextContents(),['first.test','second.test','third.test']);
}

async function checkPanel(browser, mode, locale, width, url, password) {
    const context = await browser.newContext({viewport:{width,height:920}, serviceWorkers:'block'});
    await context.addCookies([{url, name:'panel_locale', value:locale}]);
    const page = await context.newPage();
    page.setDefaultTimeout(6000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    let expectedFailure = '';
    page.on('response', response => {
        const pathname = new URL(response.url()).pathname;
        if (response.status()===503 && pathname===expectedFailure) return;
        if (response.status()===409 && expectedFailure==='moved' && pathname==='/api/admin/domains/moved/confirm') return;
        if(response.status()===409 && expectedFailure==='origin' && pathname==='/api/admin/domains/origin/confirm') return;
        if (response.status() >= 400) errors.push(response.status()+' '+pathname);
    });
    // busy() turns script errors into toasts. Catch those even if a refresh later hides them.
    await page.exposeFunction('recordPanelError', message => {
        if(expectedFailure==='origin'&&message==='SNI changed')return;
        if (message!=='Fixture unavailable') errors.push(message);
    });
    await page.addInitScript(() => {
        new MutationObserver(() => {
            const toast = document.querySelector('#toast.error:not([hidden])');
            if (toast) window.recordPanelError(toast.textContent);
        }).observe(document, {subtree:true,childList:true,attributes:true,attributeFilter:['class','hidden']});
    });
    let captureSelection=false;
    await page.route('**/*', route => {
        const request = route.request(), target = new URL(request.url());
        if(mode==='single' && target.origin===url && ['/api/v1/domains/2/retry','/api/v1/dns-operations/1/retry'].includes(target.pathname) && request.method()==='POST'){
            return route.continue();
        }
        if(mode==='single' && target.origin===url && target.pathname==='/api/v1/domains/1' && request.method()==='DELETE'){
            const body=request.postDataJSON();
            if(body.mode==='delete_records' && body.expected_job_id===1)return route.continue();
        }
        if(target.origin===url&&target.pathname==='/api/v1/zones/1/records/bulk'&&request.method()==='POST'){
            const body=request.postDataJSON();
            if(body.action==='delete'&&body.preview===true)return route.continue();
            if(body.action==='delete'&&body.preview===false&&captureSelection){
                // Capture the final UI payload without mutating the shared browser fixture.
                captureSelection=false;
                return route.fulfill({status:202,json:{success:true,data:{batch_id:'fixture',summary:{queued:body.records.length},
                    items:body.records.map(row=>({...row,status:'queued'}))}}});
            }
        }
        if (target.origin === url && (request.method()==='GET' ||
            (request.method()==='POST' && ['/login','/logout','/api/admin/accounts/cleanup/preview','/api/admin/entries/recheck/preview'].includes(target.pathname)))) return route.continue();
        errors.push('Unexpected request '+request.method()+' '+target.pathname);
        return route.abort();
    });
    const one = selector => page.locator(selector);
    const click = selector => one(selector).click();
    const visible = selector => one(selector).waitFor({state:'visible'});
    const go = async name => {
        await click('[data-page="'+name+'"]');
        await visible('#page-'+name);
    };
    const close = async id => {
        await visible('#'+id);
        await one('[data-close="'+id+'"]').first().click();
        await one('#'+id).waitFor({state:'hidden'});
    };
    const ready = async () => {
        await page.waitForSelector('#toast.error:not([hidden]), #dns-account-filter:enabled');
        assert.deepEqual(errors, []);
        assert.equal(await one('#toast.error:visible').count(),0,await one('#toast').textContent());
        assert.equal(await one('body').getAttribute('data-version'),version);
        assert.equal(await one('html').getAttribute('lang'),locale);
        assert.equal(await one('#stat-total').textContent(),{empty:'0',zones:'0',single:'2',multiple:'2'}[mode]);
        assert.equal(await one('#zone-list [data-zone]').count(),{empty:0,zones:2,single:2,multiple:3}[mode]);
        assert.equal(await one('#empty-zones').isVisible(),mode==='empty');
    };
    try {
        await page.goto(url+'/login');
        await one('[name="username"]').fill('browser-test');
        await one('[name="password"]').fill(password);
        await click('[data-auth="/login"] button.primary');
        await page.waitForURL(url+'/');
        await ready();
        const count = {empty:0,zones:0,single:1,multiple:2}[mode];
        assert.equal(await one('[data-profile-setup]').count(),count);
        if (count) {
            assert.equal(await one('[data-profile-setup="1"]').getAttribute('hidden'),'');
            assert.equal(await one('#default-profile').inputValue(),'1');
            assert.equal(await one('#default-origin').inputValue(),'1');
            assert.equal(await one('#default-entry').inputValue(),'1');
            await go('accounts');
            await click('#page-accounts details summary');
            await click('#page-accounts [data-goto="profiles"]');
            await visible('#page-profiles');
            if (count===2) await visible('[data-profile-setup="2"]');
            await go('domains');
        }
        const refresh = page.waitForResponse(r=>new URL(r.url()).pathname==='/api/v1/zones');
        await click('#refresh');
        await refresh;
        await visible('#refresh:enabled');
        await ready();
        if (mode==='multiple') await checkZoneFilters(page);
        if (mode!=='empty') {
            await one('#dns-account-filter').selectOption('1');
            assert.deepEqual(await one('#zone-list strong').allTextContents(),mode==='multiple'?['first.test','third.test']:['first.test']);
            await one('#dns-account-filter').selectOption('');
            await one('#zone-search').fill('second');
            assert.deepEqual(await one('#zone-list strong').allTextContents(),['second.test']);
            await one('#zone-search').fill('');
            await click('[data-zone="1"]');
            await visible('#domain-rows [data-raw-edit]');
            assert.equal(await one('#breadcrumb-title').textContent(),'first.test');
            await click('#domain-rows [data-raw-edit]');
            await close('raw-dns-dialog');
            if(mode==='multiple') await require('./browser-logs.js')({page,url,locale,expectMoved:value=>{expectedFailure=value?'moved':'';},expectOrigin:value=>{expectedFailure=value?'origin':'';}});
            if(mode==='single'){
                // No Worker runs here. Both views must reflect the accepted retry immediately.
                const pending=one('#zone-dns-sync-state [data-dns-operation]');
                assert.match(await pending.textContent(),/gone\.first\.test/);
                assert.doesNotMatch(await one('#domain-rows').textContent(),/gone\.first\.test/);
                await pending.click();
                await visible('#detail-content [data-dns-retry]');
                assert.match(await one('#detail-content .record-error').textContent(),/Readback pending/);
                const reloaded=page.waitForResponse(r=>new URL(r.url()).pathname==='/api/v1/zones/1/records');
                await click('#detail-content [data-dns-retry]');
                await reloaded;
                await one('#detail-dialog').waitFor({state:'hidden'});
                await pending.click();
                await visible('#detail-content pre');
                assert.equal(await one('#detail-content .record-error').count(),0);
                assert.match(await one('#detail-content').textContent(),/已排队/);
                await close('detail-dialog');
                console.log('PASS pending DNS deletion hides stale ID and keeps manual recovery accessible');
                const row=one('#domain-rows tr').filter({has:one('[data-detail="2"]')});
                const detail=one('#detail-content');
                assert.match(await row.locator('.record-error').textContent(),/Removal stopped/);
                await row.locator('[data-detail]').click();
                await visible('#detail-content .job-progress.is-failed');
                await click('#detail-content [data-domain-action="retry"]');
                await one('#detail-dialog').waitFor({state:'hidden'});
                await row.locator('.removing').waitFor();
                assert.equal(await row.locator('.removing').textContent(),'移除中');
                assert.equal(await row.locator('.record-error').count(),0);
                assert.equal(await one('#stat-running').textContent(),'1');
                assert.equal(await one('#stat-attention').textContent(),'1');
                await row.locator('[data-detail]').click();
                await visible('#detail-content .stats .removing');
                assert.equal(await detail.locator('.stats .removing').textContent(),'移除中');
                assert.match(await detail.locator('.job-progress header').textContent(),/排队中/);
                assert.equal(await detail.locator('.job-progress .record-error').count(),0);
                await page.waitForFunction(()=>document.querySelector('#detail-logs')?.textContent.includes('domain.retry'));
                const log=await one('#detail-logs').textContent();
                assert.match(log,/job\.error/);
                assert.match(log,/Removal stopped/);
                await close('detail-dialog');
                console.log('PASS removal retry updates list and detail before worker and preserves history');
            }
            if(mode==='multiple'){
                const confirm=one('#bulk-confirm'),ack=one('#delete-ack');
                for(const action of ['raw','managed','batch']){
                    const batch=action==='batch';
                    if(batch){
                        if(await one('#select-page').isVisible())await one('#select-page').check();
                        else for(const box of await one('[data-record-select]').all())await box.check();
                        await click('#bulk-delete');
                    }
                    else await click(action==='raw'?'#domain-rows [data-raw-delete]':'#domain-rows [data-record-delete]');
                    await visible('#delete-warning');
                    await visible('#delete-ack:enabled');
                    assert.equal(await one('#bulk-result-rows tr').count(),batch?3:1);
                    assert.match(await one('#delete-warning-title').textContent(),batch?/2/:/1/);
                    assert.match(await one('.dns-reference').first().textContent(),locale==='en'?/Not deployed/:/未部署/);
                    const reviewText=await one('#bulk-result-rows').textContent();
                    assert.equal(reviewText.includes('Draft <b>edge</b>'),action!=='managed');
                    assert.equal(reviewText.includes('Other draft'),action!=='raw');
                    assert.ok(await confirm.isDisabled());assert.ok(!await ack.isChecked());
                    const choices=one('[data-remove-entry]');
                    assert.equal(await choices.count(),batch?2:1);
                    assert.equal(await one('[data-remove-entry]:checked').count(),0);
                    assert.equal(await one('#entry-cleanup-choices b').count(),0);
                    await choices.first().check();assert.ok(await confirm.isDisabled());
                    await ack.check();assert.ok(await confirm.isEnabled());
                    const reload=page.waitForResponse(r=>new URL(r.url()).pathname.endsWith('/records/bulk'));
                    await click('#bulk-preview');await reload;
                    await visible('#delete-ack:enabled');
                    assert.ok(!await ack.isChecked());assert.ok(await confirm.isDisabled());
                    assert.equal(await one('[data-remove-entry]:checked').count(),0);
                    const chosen=action==='managed'?2:3;
                    await one('[data-remove-entry="'+chosen+'"]').check();
                    await ack.check();
                    captureSelection=true;
                    const outgoing=page.waitForRequest(r=>r.url().endsWith('/records/bulk')&&r.postDataJSON().preview===false);
                    await click('#bulk-confirm');
                    const payload=(await outgoing).postDataJSON();
                    const selected=payload.records.filter(row=>row.remove_entry_ids);
                    assert.equal(selected.length,1);
                    assert.deepEqual(selected[0].remove_entry_ids,[chosen]);
                    assert.equal(selected[0].id,chosen===2?2:'cf:record-1');
                    assert.match(selected[0].expected_references,/^[a-f0-9]{64}$/);
                    await one('#bulk-dialog [data-close]:enabled').first().waitFor({state:'visible'});
                    await close('bulk-dialog');
                    if(batch&&await one('#clear-selection').isEnabled())await click('#clear-selection');
                }
                console.log('PASS single and batch DNS warnings and recheck '+locale+' '+page.viewportSize().width);
            }
            if(mode==='multiple'){
                // Retain the last snapshot while the zone is paused. Only a manual sync should restart it.
                const list='**/api/v1/zones/1/records?*',sync=url+'/api/admin/zones/1/dns-sync';
                let paused=true,syncCalls=0;
                await page.route(list,async route=>{
                    const response=await route.fetch(),payload=await response.json();
                    payload.data.dns_snapshot.cleanup_paused=paused;
                    await route.fulfill({response,json:payload});
                });
                await page.route(sync,route=>{
                    syncCalls++;paused=false;
                    return route.fulfill({json:{success:true,data:{count:2,retries:2,message:'已载入全部 DNS 记录，原解析保持不变'}}});
                });
                await page.reload();
                await visible('#domain-rows [data-raw-edit]');
                const status=one('#zone-dns-sync-state');
                assert.match(await status.textContent(),locale==='en'?/cleanup is paused.*last complete list/i:/清理已暂停.*上次完整列表/);
                assert.equal(syncCalls,0);
                await click('#sync-zone-dns');
                await visible('#sync-zone-dns:enabled');
                assert.equal(syncCalls,1);
                assert.doesNotMatch(await status.textContent(),/cleanup is paused|清理已暂停/i);
                assert.match(await one('#toast').textContent(),locale==='en'?/Automatic retries: 2/:/自动重试 2 次/);
                await page.unroute(sync);
                await page.unroute(list);
                console.log('PASS paused DNS and explicit recovery '+locale+' '+page.viewportSize().width);
            }
            if (count) {
                await click('#domain-rows [data-detail="1"]');
                await visible('#detail-content .job-meta');
                assert.match(await one('.job-meta').textContent(),locale==='en'?/Failures 1.*Automatic retries 0 \/ 8/:/失败次数 1.*自动重试 0 \/ 8/);
                assert.match(await one('#detail-content').textContent(),/TTFB 40 ms.*CF-Ray abcdefab12345678-TST/);
                assert.match(await one('#detail-content').textContent(),locale==='en'?/Timed out reading the response body/:/读取正文超时/);
                assert.match(await one('.https-failure').textContent(),locale==='en'?/TLS handshake timed out.*cURL 28/:/TLS 握手超时.*cURL 28/);
                const failures=await one('.job-progress').locator('.record-error').allTextContents();
                assert.equal(failures.length,2);
                assert.match(failures[0],locale==='en'?/Original switch failure.*change_diagnostic_failed.*TLS handshake timed out/:/切换失败原因.*change_diagnostic_failed.*TLS 握手超时/);
                assert.match(failures[1],locale==='en'?/Last rollback failure.*cloudflare_error.*9207/:/最近一次回滚失败.*cloudflare_error.*9207/);
                if(mode==='single'){
                    // Confirm the very first cleanup request, before any retry or Worker run.
                    const row=one('#domain-rows tr').filter({has:one('[data-detail="1"]')});
                    const detail=one('#detail-content');
                    assert.match(await row.locator('.record-error').textContent(),/Fixture failure/);
                    const response=page.waitForResponse(r=>r.url()===url+'/api/v1/domains/1'&&r.request().method()==='DELETE');
                    page.once('dialog',dialog=>dialog.accept());
                    await click('#detail-content .delete-failed');
                    const accepted=await response;
                    assert.equal(accepted.status(),202);
                    assert.equal((await accepted.json()).data.cleanup_job_id,1);
                    await one('#detail-dialog').waitFor({state:'hidden'});
                    await row.locator('.removing').waitFor();
                    assert.equal(await row.locator('.record-error').count(),0,'first cleanup still displays the onboarding error');
                    assert.equal(await one('#stat-running').textContent(),'2');
                    assert.equal(await one('#stat-attention').textContent(),'0');
                    await row.locator('[data-detail]').click();
                    await visible('#detail-content .stats .removing');
                    assert.match(await detail.locator('.job-progress header').textContent(),/排队中/);
                    assert.equal(await detail.locator('.job-progress .record-error, .stats + p.hint').count(),0);
                    await page.waitForFunction(()=>document.querySelector('#detail-logs')?.textContent.includes('domain.cleanup_queued'));
                    const logs=await one('#detail-logs').textContent();
                    assert.match(logs,/job\.error/);
                    assert.match(logs,/Fixture failure/);
                    console.log('PASS first cleanup clears list and detail errors before worker and keeps the failure log');
                }
                await close('detail-dialog');
                await click('#new-domain');
                const timeout=one('#record-dialog [name="check_timeout"]');
                assert.equal(await timeout.inputValue(),'12');
                assert.equal(await timeout.getAttribute('min'),'3');
                assert.equal(await timeout.getAttribute('max'),'30');
                await close('record-dialog');
            }
            if (mode==='zones') await page.clock.install();
            await page.reload();
            await visible('#domain-rows [data-raw-edit]');
            assert.equal(await one('#dns-zone-switch').inputValue(),'1');
            if (mode==='zones') {
                // Delay the new zone beyond one poll. The old zone must stop being editable immediately.
                let release, requests=0;
                const gate=new Promise(resolve=>{release=resolve;});
                const pattern='**/api/v1/zones/2/records?*';
                await page.route(pattern,async route=>{requests++;await gate;await route.continue();});
                try {
                    await one('#select-page').check();
                    const loading=page.waitForRequest(pattern);
                    await one('#dns-zone-switch').selectOption('2');
                    await loading;
                    assert.equal(await one('#domain-rows tr').count(),0,'previous zone still visible');
                    assert.ok(await one('#bulk-delete').isDisabled());
                    await page.clock.fastForward(5100);
                } finally { release(); }
                await visible('#domain-rows [data-raw-edit]');
                assert.match(await one('#domain-rows').textContent(),/www\.second\.test/);
                assert.equal(requests,1,'poll interrupted a pending zone request');
                await page.unroute(pattern);
            }
            await click('#breadcrumb-domains');
            await visible('[data-zone="2"]');
            assert.equal(new URL(page.url()).hash,'');
            await one('#dns-zone-switch').selectOption('2');
            await visible('#zone-records');
            await page.waitForFunction(()=>document.querySelector('#domain-rows').textContent.includes('www.second.test'));
            await go('domains');
            await visible('[data-zone="1"]');
            if (mode==='single') {
                const response=page.waitForResponse(r=>new URL(r.url()).pathname==='/api/v1/zones');
                await page.goto(url+'/#zones/999999');
                await response;
                await page.waitForFunction(()=>location.hash==='');
                await visible('#zone-overview');
                assert.equal(await one('#dns-zone-switch').inputValue(),'');
                await click('#new-domain');
                await visible('#zone-create-submit:disabled');
                await close('zone-create-dialog');
            }
        }
        if (mode==='multiple') {
            for (const endpoint of ['/api/v1/config','/api/v1/zones']) {
                expectedFailure=endpoint;
                await page.route(url+endpoint,route=>route.fulfill({status:503,json:{success:false,error:{message:'Fixture unavailable'}}}),{times:1});
                await page.reload();
                await visible('#toast.error');
                assert.equal(await one('#toast').textContent(),'Fixture unavailable');
                assert.match(await one('#dns-source-count').textContent(),locale==='en'?/Refresh/:/刷新/);
                expectedFailure='';
                await click('#refresh');
                await visible('#refresh:enabled');
                await ready();
            }
            await go('logs');
            await visible('#logs-rows [data-dns-operation]');
            await one('#log-filter-form [name="hostname"]').fill('removed.first.test');
            await one('#log-filter-form [name="errors_only"]').check();
            const filtered=page.waitForResponse(r=>new URL(r.url()).pathname==='/api/v1/logs'&&new URL(r.url()).searchParams.get('errors_only')==='1');
            await click('#log-filter-form button');
            await filtered;
            await page.waitForFunction(()=>document.querySelectorAll('#logs-rows tr').length===1);
            assert.match(await one('#logs-rows').textContent(),locale==='en'?/Worker recovery #2/:/第 2 次中断恢复/);
            await click('#logs-rows [data-dns-operation]');
            await visible('#detail-content .dns-recovery');
            const recovery=await one('#detail-content').textContent();
            assert.match(recovery,locale==='en'?/Interruption recoveries 2/:/中断恢复次数 2/);
            assert.match(recovery,locale==='en'?/previous read-only check did not finish/:/上次只读核验未完成/);
            assert.match(recovery,/2026-12-30T14:57:03Z/);
            assert.equal(await one('#detail-content [data-dns-retry]').count(),0);
            await close('detail-dialog');
            console.log('PASS recovered DNS operation accessible from filtered audit log',locale,width);
            await go('entries');
            await one('#entries-list .list-item').first().waitFor({state:'visible'});
            assert.equal(await one('#entries-list .list-item').count(),6);
            assert.equal(await one('.entry-health.present').count(),2);
            assert.equal(await one('.entry-health.unknown').count(),1);
            assert.equal(await one('.entry-health.missing').count(),3);
            const entryRow=id=>one('#entries-list .list-item').filter({has:one('[data-config-delete="entries"][data-config-id="'+id+'"]')});
            assert.ok(await entryRow(1).locator('[data-config-delete]').isDisabled());
            assert.match(await entryRow(4).locator('.entry-current').textContent(),locale==='en'?/Current references 0/:/当前引用 0/);
            assert.match(await entryRow(4).locator('.entry-history').textContent(),locale==='en'?/Past adoptions 1/:/仅历史纳管 1/);
            assert.ok(await entryRow(4).locator('[data-config-delete]').isEnabled());
            assert.match(await entryRow(6).locator('.entry-protected').textContent(),locale==='en'?/Cloud protection 1/:/云端保护 1/);
            assert.ok(await entryRow(6).locator('[data-config-delete]').isDisabled());
            await click('#entry-recheck');
            await visible('#recheck-preview:enabled');
            assert.ok(await one('#recheck-confirm').isDisabled());
            assert.match(await one('#recheck-domain').textContent(),/archive-6\.first\.test.*Protected draft/);
            await click('#recheck-preview');
            await visible('#recheck-confirm:enabled');
            assert.match(await one('#recheck-status').textContent(),locale==='en'?/external-host.*5 minutes/:/external-host.*5 分钟/);
            assert.ok(await one('#recheck-dialog').evaluate(el=>el.scrollWidth<=el.clientWidth+1));
            await click('#recheck-dialog .dialog-actions [data-close]');
            assert.ok(await entryRow(6).locator('[data-config-delete]').isDisabled());
            console.log('PASS preview and cancel hostname recheck '+locale+' '+page.viewportSize().width);
            assert.match(await one('.entry-health.missing').first().textContent(),locale==='en'?/Target record missing/:/目标缺少解析/);
            const cleanupResponse=page.waitForResponse(url+'/api/admin/accounts/cleanup/preview');
            await click('#preview-entry-cleanup');
            const preview=await (await cleanupResponse).json();
            assert.equal(preview.success,true);
            assert.deepEqual(preview.data.items.filter(row=>row.kind==='invalid_entries').map(row=>Number(row.id)),[4],
                'only the original draft has a matching receipt before the next snapshot');
            assert.ok(preview.data.preview_token,'cross-second preview must be confirmable');
            await visible('#confirm-account-cleanup:enabled');
            assert.equal(await one('#cleanup-scope').inputValue(),'resources');
            assert.equal(preview.data.totals.recheck_receipts,1);
            const receipt=one('#account-cleanup-list .cleanup-account').filter({hasText:'legacy.second.test'});
            assert.match(await receipt.locator('small').textContent(),locale==='en'?/Recheck receipts for archived entries × 1/:/已归档入口的核验凭据 × 1/);
            assert.doesNotMatch(JSON.stringify(preview.data),/legacy-provider-id|nonce|binding/);
            console.log('PASS legacy recheck receipt listed without provider data '+locale+' '+page.viewportSize().width);
            assert.match(await one('#account-cleanup-list').textContent(),/Removed <i>draft<\/i>.*removed\.first\.test/);
            const skippedDraft=one('#account-cleanup-list .cleanup-account').filter({hasText:'Replacement draft'});
            assert.match(await skippedDraft.locator('.cleanup-skip').textContent(),locale==='en'?/matches this entry and revision/:/当前入口和版本/);
            const held=one('#account-cleanup-list .cleanup-account').filter({hasText:'Protected draft'});
            assert.match(await held.locator('.cleanup-skip').textContent(),locale==='en'?/Cloud resources or unresolved changes/:/解除纳管后仍有云端资源/);
            console.log('PASS current, historical and cloud-protected entry references agree with cleanup '+locale+' '+page.viewportSize().width);
            assert.equal(await one('#account-cleanup-list i').count(),0);
            await click('#cancel-account-cleanup');
            console.log('PASS cross-second entry cleanup preview and scoped consent '+locale+' '+page.viewportSize().width);
            await go('accounts');
            await click('#preview-account-cleanup');
            await visible('#confirm-account-cleanup:enabled');
            assert.match(await one('#account-cleanup-note').textContent(),locale==='en'?/audit logs/:/审计日志/);
            assert.match(await one('#account-cleanup-list').textContent(),/Legacy <b>example<\/b>/);
            assert.equal(await one('#account-cleanup-list b').count(),0);
            assert.match(await one('.cleanup-skip').textContent(),locale==='en'?/Skipped/:/已跳过/);
            assert.equal(await one('#account-cleanup-dialog').evaluate(el=>el.scrollWidth<=el.clientWidth+1),true);
            await click('#cancel-account-cleanup');
            assert.equal(await one('#account-cleanup-dialog').isVisible(),false);
            await click('#page-accounts details summary');
            await click('#page-accounts [data-goto="origins"]');
            await visible('#origins-list .list-item');
            // Use a controlled clock to verify the exact millisecond hint and the old seconds fallback.
            const scan=url+'/api/admin/saas-inventory';
            const run={id:4100,state:'reading',source:'demo',created_at:'2026-01-01',cursor:{zone:0,page:1,phase:'dns'},total:0};
            const reply=(route,data)=>route.fulfill({json:{success:true,data}});
            let steps=0;
            let hint=250,reads=0;
            await page.route(scan,route=>reply(route,{run:{...run,retry_after_ms:2000,retry_after:2},zones:[]}));
            await page.route(scan+'/4100',route=>{
                reads++;
                return reply(route,{run:{...run,retry_after_ms:hint,retry_after:1},zones:[]});
            });
            await page.route(scan+'/4100/items?*',route=>reply(route,{total:0,items:[]}));
            await page.route(scan+'/4100/step',route=>{
                steps++;
                const next=steps===1?{...run,retry_after:2}:steps===2?{...run,retry_after_ms:3000}:{...run,state:'completed'};
                return reply(route,{run:next,zones:[]});
            });
            const start=new Date('2026-01-01T00:00:00Z');
            await page.clock.install({time:start});
            await page.clock.pauseAt(new Date(start.getTime()+3000));
            await go('inventory');
            await click('#inventory-resume');
            const countdown=n=>page.waitForFunction(n=>new RegExp(' '+n+' (秒|seconds)').test(document.querySelector('#inventory-progress').textContent),n);
            await countdown(1);
            await page.clock.runFor(249);
            assert.equal(steps,0);
            await page.clock.runFor(1);
            await countdown(2);
            await page.clock.runFor(1999);
            assert.equal(steps,1);
            await page.clock.runFor(1);
            await countdown(3);
            assert.equal(steps,2);
            await page.clock.runFor(400);
            await click('#inventory-pause');
            await visible('#inventory-resume');
            // Pausing must cancel the old timer even with the page clock frozen.
            hint=0;
            await page.clock.runFor(3200);
            assert.equal(steps,2);
            await click('#inventory-resume');
            await visible('#inventory-start:enabled');
            assert.equal(steps,3);
            assert.equal(reads,2,'each resume fetches the remaining time by original batch ID');
            await page.clock.resume();
            console.log('PASS inventory milliseconds and legacy seconds',locale,width);
            for (const [name,endpoint] of Object.entries({tokens:'/api/admin/tokens',logs:'/api/v1/logs',settings:'/api/admin/panel-settings'})) {
                const loaded=page.waitForResponse(r=>new URL(r.url()).pathname===endpoint);
                await go(name);
                await loaded;
            }
            await visible('#panel-app-url:enabled');
            assert.equal(await one('#panel-app-url').inputValue(), url);
        }
        await click('#logout');
        await page.waitForURL(url+'/login');
        await visible('[data-auth="/login"]');
        assert.deepEqual(errors,[]);
        console.log('PASS browser',mode,locale,width);
    } catch (error) {
        console.error('FAIL browser',mode,locale,width,[...new Set(errors)]);
        throw error;
    } finally {
        await context.close();
    }
}

// Use a disposable on-disk browser profile to exercise an actual Chrome restart.
// Only the zones fixture has a second administrator and an unreferenced account.
async function checkAccountMemory(dir,url,password) {
    const profile=path.join(dir,'browser-profile');
    const errors=[];
    const accountPath='/api/admin/accounts/2';
    let allowDelete=false;
    let allowCleanup=false;
    const launch=async()=>{
        const context=await chromium.launchPersistentContext(profile,{...launchOptions,serviceWorkers:'block'});
        await context.route('**/*',route=>{
            const req=route.request(),target=new URL(req.url());
            if(target.origin===url){
                if(req.method()==='GET'||(req.method()==='POST'&&['/login','/logout'].includes(target.pathname)))return route.continue();
                if(req.method()==='POST'&&target.pathname==='/api/admin/accounts/cleanup/preview')return route.continue();
                if(allowCleanup&&req.method()==='POST'&&target.pathname==='/api/admin/accounts/cleanup/confirm'){
                    allowCleanup=false;
                    return route.continue();
                }
                if(allowDelete&&req.method()==='DELETE'&&target.pathname===accountPath){
                    allowDelete=false;
                    return route.continue();
                }
            }
            errors.push('Unexpected request '+req.method()+' '+target.pathname);
            return route.abort();
        });
        return context;
    };
    let context=await launch();
    try {
        let page;
        const start=async()=>{
            page=await context.newPage();
            page.setDefaultTimeout(6000);
            page.on('pageerror',error=>errors.push(error.message));
            page.on('response',res=>{if(res.status()>=400)errors.push(res.status()+' '+new URL(res.url()).pathname);});
            await page.goto(url+'/');
        };
        const login=async username=>{
            await page.locator('[name="username"]').fill(username);
            await page.locator('[name="password"]').fill(password);
            await page.locator('[data-auth="/login"] button.primary').click();
            await page.waitForURL(url+'/');
        };
        const logout=async()=>{
            await page.locator('#logout').click();
            await page.waitForURL(url+'/login');
        };
        const select=id=>page.locator('#dns-account-filter').selectOption(id);
        const expectFilter=async(id,names)=>{
            await page.waitForSelector('#dns-account-filter:enabled');
            assert.equal(await page.locator('#dns-account-filter').inputValue(),id);
            assert.deepEqual(await page.locator('#zone-list strong').allTextContents(),names);
            assert.deepEqual(await page.locator('#dns-zone-switch option:not([value=""])').allTextContents(),names);
            assert.equal(await page.locator('#toast.error:visible').count(),0);
        };
        const both=['first.test','second.test'],first=['first.test'],second=['second.test'];
        await start();
        await login('browser-test');
        await expectFilter('',both);
        await select('2');
        const key=await page.evaluate(()=>Object.keys(localStorage).find(k=>k.startsWith('cf-panel:zone-account:')));
        assert.ok(key);
        assert.equal(await page.evaluate(k=>localStorage.getItem(k),key),'2');
        await page.close();
        await start();
        await expectFilter('2',second);
        await logout();
        await context.close();
        context=await launch();
        await start();
        await login('other-admin');
        await expectFilter('',both);
        await select('1');
        await logout();
        await login('browser-test');
        await expectFilter('2',second);
        await logout();
        await login('other-admin');
        await expectFilter('1',first);
        await select('2');
        await page.locator('[data-page="accounts"]').click();
        const preview=page.locator('#preview-account-cleanup');
        const confirm=page.locator('#confirm-account-cleanup');
        const cancel=page.locator('#cancel-account-cleanup');
        await preview.click();
        await confirm.waitFor({state:'visible'});
        assert.equal(await page.locator('#account-cleanup-list .cleanup-account').count(),2);
        const scope=page.locator('#cleanup-scope'),days=page.locator('#cleanup-days');
        for(const selected of ['resources','zones','history']){
            const response=page.waitForResponse(url+'/api/admin/accounts/cleanup/preview');
            await scope.selectOption(selected);
            const body=await (await response).json();
            assert.equal(body.data.scope,selected);
            await page.locator('#cleanup-scope:enabled').waitFor();
            assert.equal(await confirm.isVisible(),Boolean(body.data.preview_token));
            assert.equal(await days.isVisible(),selected==='history');
        }
        const shorter=page.waitForResponse(url+'/api/admin/accounts/cleanup/preview');
        await days.selectOption('7');
        const latest=await (await shorter).json();
        assert.equal(latest.data.scope,'history');
        assert.ok(Math.abs(Date.now()-Date.parse(latest.data.cutoff.replace(' ','T')+'Z')-7*86400000)<60000);
        console.log('PASS cleanup scopes and retention invalidate old confirmation');
        await cancel.click();
        await preview.click();
        await confirm.waitFor({state:'visible'});
        allowCleanup=true;
        const cleaned=page.waitForResponse(url+'/api/admin/accounts/cleanup/confirm');
        await confirm.click();
        assert.equal((await (await cleaned).json()).data.totals.dns_records,1);
        await confirm.waitFor({state:'hidden'});
        assert.match(await page.locator('#account-cleanup-status').textContent(),/审计日志|audit log/i);
        await cancel.click();
        await preview.click();
        await page.locator('#account-cleanup-list .cleanup-skip').waitFor();
        assert.equal(await confirm.isVisible(),false);
        assert.equal(await page.locator('#account-cleanup-list .cleanup-account').count(),1);
        await cancel.click();
        await page.locator('[data-page="domains"]').click();
        await expectFilter('2',second);
        await page.locator('[data-page="accounts"]').click();
        console.log('PASS browser account history preview, cancellation, confirmation, protected account and empty result');
        const remove=page.locator('[data-config-delete="accounts"][data-config-id="2"]');
        await page.locator('[data-config-edit="accounts"][data-config-id="2"]').click();
        const editor=page.locator('form[data-resource="accounts"] [name="name"]');
        assert.equal(await editor.inputValue(),'Account 2');
        page.once('dialog',dialog=>dialog.dismiss());
        await remove.click();
        await remove.waitFor({state:'visible'});
        assert.equal(await editor.inputValue(),'Account 2');
        let deletionPrompt='';
        page.once('dialog',dialog=>{deletionPrompt=dialog.message();return dialog.accept();});
        allowDelete=true;
        const removed=page.waitForResponse(url+accountPath);
        await remove.click();
        const deletion=await removed;
        assert.ok(deletion.ok());
        assert.match(deletionPrompt,/Account 2/);
        assert.match(deletionPrompt,/审计日志|Audit logs/);
        assert.match(deletionPrompt,/Cloudflare/);
        const {cleanup}=(await deletion.json()).data;
        assert.equal(cleanup.zones,1);
        assert.equal(cleanup.dns_records,1);
        await remove.waitFor({state:'detached'});
        assert.equal(await editor.inputValue(),'');
        assert.equal(await page.locator('#dns-account-filter option[value="2"]').count(),0);
        await page.locator('[data-page="domains"]').click();
        await expectFilter('',first);
        assert.equal(await page.locator('#dns-account-filter option[value="2"]').count(),0);
        await page.reload();
        await expectFilter('',first);
        await logout();
        // The first admin also remembered the now-deleted account.
        await login('browser-test');
        await expectFilter('',first);
        assert.deepEqual(await page.evaluate(()=>Object.keys(localStorage).filter(k=>k.startsWith('cf-panel:zone-account:'))),[]);
        // A malformed value must not be coerced to the valid account ID 1.
        await page.evaluate(k=>localStorage.setItem(k,'1e0'),key);
        await page.reload();
        await expectFilter('',first);
        assert.equal(await page.evaluate(k=>localStorage.getItem(k),key),null);
        await page.addInitScript(()=>{
            Object.defineProperty(window,'localStorage',{get(){throw new DOMException('Storage blocked','SecurityError');}});
        });
        await page.reload();
        await expectFilter('',first);
        await select('1');
        await expectFilter('1',first);
        await select('');
        await logout();
        assert.deepEqual(errors,[]);
        console.log('PASS browser account filter: reopen, restart, admin isolation, deletion, invalidated selection and blocked storage');
    } finally {
        await context.close();
    }
}

async function fixture(browser,mode) {
    const port = await freePort(), url='http://127.0.0.1:'+port;
    const temp = fs.realpathSync(os.tmpdir());
    const dir = fs.mkdtempSync(path.join(temp,'cf-panel-browser-'));
    const options = {cwd:root,windowsHide:true,env:{...process.env,PANEL_STORAGE:dir}};
    const password = randomBytes(20).toString('hex');
    let server;
    async function stopServer(){
        if (server && server.exitCode===null) {
            const closed=once(server,'close');
            server.kill();
            await closed;
        }
        server=null;
    }
    async function startServer(){
        server = spawn(php,[...flags,'-d','disable_functions=curl_exec,curl_multi_exec','-d','session.save_path='+dir,'-S','127.0.0.1:'+port,'-t','public','public/router.php'],{...options,stdio:'ignore'});
        for (let i=0;i<80;i++) {
            assert.equal(server.exitCode,null,'PHP test server exited');
            const response=await fetch(url+'/health').catch(()=>null);
            if (response?.ok && (await response.json()).data.version===version) break;
            if(i===79) throw Error('Isolated server not ready');
            await delay(100);
        }
        return server.pid;
    }
    try {
        execFileSync(php,[...flags,'tests/browser-fixture.php',mode,url],{...options,input:password});
        await startServer();
        if(mode==='inventory'){
            await require('./browser-inventory.js')({browser,url,password,startServer,stopServer});
            return;
        }
        if(mode==='moved'){
            await require('./browser-moved.js')({browser,url,password});
            await require('./browser-updates.js')({browser,url,password,php,flags,options});
            return;
        }
        await checkPanel(browser,mode,'zh-CN',1280,url,password);
        if (mode==='zones') await checkAccountMemory(dir,url,password);
        if (mode==='multiple') {
            await checkPanel(browser,mode,'zh-CN',390,url,password);
            await checkPanel(browser,mode,'en',1280,url,password);
            await checkPanel(browser,mode,'en',390,url,password);
            await require('./browser-cleanup.js')({browser,url,password,php,flags,options});
        }
    } finally {
        await stopServer();
        assert.equal(path.dirname(fs.realpathSync(dir)),temp);
        assert.equal(fs.realpathSync(dir),dir);
        assert.ok(path.basename(dir).startsWith('cf-panel-browser-'));
        fs.rmSync(dir,{recursive:true,force:true,maxRetries:3});
    }
}

(async()=>{
    const browser = await chromium.launch(launchOptions);
    try {
        for (const mode of ['moved','inventory','empty','zones','single','multiple']) await fixture(browser,mode);
    } finally {
        await browser.close();
    }
})().catch(error=>{console.error(error);process.exitCode=1;});
