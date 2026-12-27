// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
const assert=require('node:assert/strict');
const {setTimeout:delay}=require('node:timers/promises');

module.exports=async function checkInventory({browser,url,password,startServer,stopServer}){
    const context=await browser.newContext({serviceWorkers:'block'});
    await context.addCookies([{url,name:'panel_locale',value:'zh-CN'}]);
    const page=await context.newPage();
    page.setDefaultTimeout(12000);
    const errors=[];
    page.on('pageerror',e=>errors.push(e.message));
    const base=url+'/api/admin/saas-inventory';
    const click=selector=>page.locator(selector).click();
    const visible=selector=>page.locator(selector).waitFor({state:'visible'});
    const progress=text=>page.locator('#inventory-progress').filter({hasText:text}).waitFor({state:'visible'});
    const get=async path=>{
        const r=await context.request.get(path);
        assert.equal(r.status(),200);
        return (await r.json()).data;
    };
    const audit=async()=>(await get(url+'/api/v1/logs?per_page=100')).items;
    try{
        await page.goto(url+'/login');
        await page.fill('[name="username"]','browser-test');
        await page.fill('[name="password"]',password);
        await click('[data-auth="/login"] button.primary');
        await page.waitForURL(url+'/');
        await visible('#refresh:enabled');
        const create=async()=>{
            const csrf=await page.locator('meta[name="csrf-token"]').getAttribute('content');
            const r=await context.request.post(base,{headers:{'X-CSRF-Token':csrf},data:{account_ids:[1]}});
            assert.equal(r.status(),201);
            return (await r.json()).data.run.id;
        };
        const id=await create(), path=base+'/'+id;
        await click('[data-zone="1"]');
        await visible('#domain-rows [data-raw-edit]');
        assert.equal((await audit()).filter(row=>row.event==='dns.sync_retry').length,0);
        assert.equal(new URL(page.url()).hash,'#zones/1');
        const steps=[];
        page.on('request',r=>{if(r.url()===path+'/step')steps.push(r.postDataJSON().expected_steps);});
        await click('[data-page="inventory"]');
        await click('#inventory-resume');
        assert.equal(new URL(page.url()).hash,'');
        await progress('Cloudflare');
        await click('#inventory-pause');
        await visible('#inventory-resume');
        const paused=(await get(path)).run;
        assert.equal(paused.cursor.retries,1);
        // A different latest batch must never be substituted for the one in this history entry.
        const other=await create();
        const before=await audit();
        await page.reload();
        await visible('#page-inventory');
        await visible('#inventory-resume');
        await delay(paused.retry_after_ms+50);
        assert.deepEqual(steps,[0]);
        assert.deepEqual(await audit(),before);
        assert.deepEqual((await get(path)).run.cursor,paused.cursor);
        const retry=page.waitForResponse(path+'/step');
        await click('#inventory-resume');
        const waiting=(await (await retry).json()).data.run;
        assert.equal(waiting.cursor.retries,2);
        assert.equal(waiting.id,id);
        const beforeRestart=await audit();
        const restored=page.waitForResponse(path);
        await page.reload();
        const snapshot=(await (await restored).json()).data.run;
        assert.deepEqual(snapshot.cursor,waiting.cursor);
        assert.ok(snapshot.retry_after_ms>0&&snapshot.retry_after_ms<=waiting.retry_after_ms);
        await progress('Cloudflare');
        assert.deepEqual(await audit(),beforeRestart);
        console.log('PASS reload preserves the exact paused or running batch, timer and audits');

        // Stop the actual PHP process across the next deadline. Then lose a response
        // after PHP commits the retried step. Recovery must check status before advancing.
        const disconnected=page.waitForEvent('requestfailed',r=>r.url()===path+'/step');
        await stopServer();
        await disconnected;
        await progress('1 / 3');
        let dropped=false,readBack=false;
        await page.route(path+'/step',async route=>{
            const response=await route.fetch();
            assert.equal(response.status(),200);
            dropped=true;
            await route.abort('connectionreset');
        },{times:1});
        page.on('response',r=>{if(dropped&&r.url()===path&&r.ok())readBack=true;});
        await startServer();
        await progress('读取结束');
        await visible('#inventory-start:enabled');
        assert.ok(dropped&&readBack);
        assert.deepEqual(steps,[0,1,2,2,3,4,5]);
        assert.equal((await get(path)).run.state,'completed');
        assert.equal((await get(base+'/'+other)).run.steps,0);
        const after=await audit();
        assert.deepEqual(after.slice(-beforeRestart.length),beforeRestart);
        assert.deepEqual(after.slice(0,-beforeRestart.length).map(row=>row.event).reverse(),['dns.sync_paused','inventory.completed']);
        assert.equal(after.filter(row=>row.event==='dns.sync_retry').length,2);
        console.log('PASS PHP restart and lost response recover without advancing another batch or repeating audits');

        // Freeze browser timers for deterministic reconnect limits, cancellation and redirects.
        await click('[data-page="domains"]');
        const fake=base+'/4200';
        const run={id:4200,state:'reading',source:'demo',created_at:'2026-01-01',cursor:{zone:0,page:1,phase:'dns'},total:0,steps:0};
        const reply=route=>route.fulfill({json:{success:true,data:{run,zones:[]}}});
        let reads=0,posts=0,terminal=0;
        await page.route(base,reply);
        await page.route(fake+'/items?*',route=>route.fulfill({json:{success:true,data:{items:[],total:0}}}));
        await page.route(fake,route=>{
            reads++;
            if(terminal)return route.fulfill({status:terminal,json:{success:false,error:{message:'Stop'}}});
            return reply(route);
        });
        await page.route(fake+'/step',route=>{
            posts++;
            if(posts===1)return route.fulfill({status:409,json:{success:false,error:{code:'inventory_busy',message:'Busy'}}});
            return route.fulfill({status:503,contentType:'text/html',body:'Unavailable'});
        });
        const time=new Date('2026-01-01T00:00:00Z');
        await page.clock.install({time});
        await page.clock.pauseAt(new Date(time.getTime()+3000));
        await click('[data-page="inventory"]');
        await click('#inventory-resume');
        for(const [index,ms] of [1000,2000,4000].entries()){
            await progress((index+1)+' / 3');
            await page.clock.runFor(ms-1);
            assert.equal(posts,index+1);
            await page.clock.runFor(1);
        }
        await progress('自动重连已达上限');
        await visible('#inventory-resume');
        await page.clock.runFor(30000);
        assert.equal(posts,4);
        assert.equal(reads,4,'successful GETs must not reset the failing step budget');
        await click('#inventory-resume');
        await progress('1 / 3');
        await click('#inventory-pause');
        await visible('#inventory-resume');
        await page.clock.runFor(8000);
        assert.equal(posts,5);
        terminal=403;
        await click('#inventory-resume');
        await visible('#toast.error');
        await page.clock.runFor(8000);
        assert.equal(reads,6,'authorization errors stop immediately');
        terminal=0;
        await click('#inventory-resume');
        await progress('1 / 3');
        await click('[data-page="domains"]');
        await page.clock.runFor(8000);
        assert.equal(posts,6);
        assert.equal(await page.evaluate(()=>history.state?.inventory),undefined);
        terminal=503;
        await click('[data-page="inventory"]');
        await click('#inventory-resume');
        for(const [index,ms] of [1000,2000,4000].entries()){
            await progress((index+1)+' / 3');
            await page.clock.runFor(ms);
        }
        await progress('自动重连已达上限');
        assert.equal(reads,11,'an offline status endpoint also stops after three reconnects');
        assert.equal(posts,6,'an unavailable status must never lead to a blind step');
        terminal=404;
        await click('#inventory-resume');
        await page.locator('#inventory-resume').waitFor({state:'hidden'});
        await visible('#inventory-start:enabled');
        assert.equal(await page.evaluate(()=>history.state?.inventory),undefined);
        await page.clock.resume();
        await page.evaluate(()=>history.replaceState({inventory:{id:4200,scope:'different-admin',active:true,attempts:0}},''));
        await page.reload();
        await visible('#refresh:enabled');
        await visible('#page-domains');
        assert.equal(reads,12,'a different administrator cannot resume this tab’s batch');
        assert.deepEqual(errors,[]);
        console.log('PASS bounded reconnects, manual retry, pause, permanent errors and navigation cancellation');
    }finally{await context.close();}
};
