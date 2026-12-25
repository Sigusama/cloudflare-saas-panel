// SPDX-License-Identifier: AGPL-3.0-only
'use strict';

// Start the real PHP router with a fresh SQLite fixture. No production URL,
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
const flags = execFileSync(php, ['-m'], {encoding:'utf8', windowsHide:true}).includes('pdo_sqlite')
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
    await accounts.selectOption('1');
    await expectOverview('1',first);
    await accounts.selectOption('');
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
        if (response.status() >= 400) errors.push(response.status()+' '+pathname);
    });
    // busy() turns script errors into toasts. Catch those even if a refresh later hides them.
    await page.exposeFunction('recordPanelError', message => {
        if (message!=='Fixture unavailable') errors.push(message);
    });
    await page.addInitScript(() => {
        new MutationObserver(() => {
            const toast = document.querySelector('#toast.error:not([hidden])');
            if (toast) window.recordPanelError(toast.textContent);
        }).observe(document, {subtree:true,childList:true,attributes:true,attributeFilter:['class','hidden']});
    });
    await page.route('**/*', route => {
        const request = route.request(), target = new URL(request.url());
        if (target.origin === url && (request.method()==='GET' ||
            (request.method()==='POST' && ['/login','/logout'].includes(target.pathname)))) return route.continue();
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
        assert.equal(await one('#stat-total').textContent(),['empty','zones'].includes(mode)?'0':'1');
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
            if (count) {
                await click('#domain-rows [data-detail="1"]');
                await visible('#detail-content .job-meta');
                assert.match(await one('.job-meta').textContent(),locale==='en'?/Failures 1.*Automatic retries 0 \/ 8/:/失败次数 1.*自动重试 0 \/ 8/);
                await close('detail-dialog');
                await click('#new-domain');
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
            await go('entries');
            await visible('#entries-list .list-item');
            await go('accounts');
            await click('#page-accounts details summary');
            await click('#page-accounts [data-goto="origins"]');
            await visible('#origins-list .list-item');
            for (const [name,endpoint] of Object.entries({inventory:'/api/admin/saas-inventory',tokens:'/api/admin/tokens',logs:'/api/v1/logs',settings:'/api/admin/panel-settings'})) {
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

async function fixture(browser,mode) {
    const port = await freePort(), url='http://127.0.0.1:'+port;
    const temp = fs.realpathSync(os.tmpdir());
    const dir = fs.mkdtempSync(path.join(temp,'cf-panel-browser-'));
    const options = {cwd:root,windowsHide:true,env:{...process.env,PANEL_STORAGE:dir}};
    const password = randomBytes(20).toString('hex');
    let server;
    try {
        execFileSync(php,[...flags,'tests/browser-fixture.php',mode,url],{...options,input:password});
        server = spawn(php,[...flags,'-d','disable_functions=curl_exec,curl_multi_exec','-d','session.save_path='+dir,'-S','127.0.0.1:'+port,'-t','public','public/router.php'],{...options,stdio:'ignore'});
        for (let i=0;i<80;i++) {
            assert.equal(server.exitCode,null,'PHP test server exited');
            const response=await fetch(url+'/health').catch(()=>null);
            if (response?.ok && (await response.json()).data.version===version) break;
            if(i===79) throw Error('Isolated server not ready');
            await delay(100);
        }
        await checkPanel(browser,mode,'zh-CN',1280,url,password);
        if (mode==='multiple') {
            await checkPanel(browser,mode,'zh-CN',390,url,password);
            await checkPanel(browser,mode,'en',1280,url,password);
            await checkPanel(browser,mode,'en',390,url,password);
        }
    } finally {
        if (server && server.exitCode===null) {
            const closed=once(server,'close');
            server.kill();
            await closed;
        }
        assert.equal(path.dirname(fs.realpathSync(dir)),temp);
        assert.equal(fs.realpathSync(dir),dir);
        assert.ok(path.basename(dir).startsWith('cf-panel-browser-'));
        fs.rmSync(dir,{recursive:true,force:true,maxRetries:3});
    }
}

(async()=>{
    const browser = await chromium.launch({headless:true,...(process.env.CHROME_BIN?{executablePath:process.env.CHROME_BIN}:{channel:'chrome'})});
    try {
        for (const mode of ['empty','zones','single','multiple']) await fixture(browser,mode);
    } finally {
        await browser.close();
    }
})().catch(error=>{console.error(error);process.exitCode=1;});
