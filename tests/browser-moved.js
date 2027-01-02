// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
const assert=require('node:assert/strict');

// Use the real router, including its latest-job joins and audit filters. Only
// the final viewport submits a retry, so all four see the same stopped change.
module.exports=async function checkMoved({browser,url,password}){
    for(const locale of ['zh-CN','en'])for(const width of [1280,390]){
        const context=await browser.newContext({viewport:{width,height:920},serviceWorkers:'block'});
        try{
            await context.addCookies([{url,name:'panel_locale',value:locale}]);
            const page=await context.newPage(),errors=[];
            page.setDefaultTimeout(8000);
            page.on('pageerror',error=>errors.push(error.message));
            const get=async path=>{
                const res=await context.request.get(url+'/api/v1/'+path);
                assert.equal(res.status(),200);
                return (await res.json()).data;
            };
            const audit=async()=>(await get('logs?domain_id=1&job_id=2')).items;
            const en=locale==='en',label=en?'Switch needs attention':'切换待处理';
            const one=selector=>page.locator(selector);
            const row=id=>one('#domain-rows tr').filter({has:one('[data-detail="'+id+'"]')});
            const detail=one('#detail-dialog[open] #detail-content');
            await page.goto(url+'/login');
            await page.fill('[name="username"]','browser-test');
            await page.fill('[name="password"]',password);
            await page.click('[data-auth="/login"] button.primary');
            await page.waitForURL(url+'/');
            await page.click('[data-zone="1"]');
            await row(1).waitFor();
            const before=await audit();
            assert.deepEqual(before.map(r=>r.event),['job.error','saas.moved','saas.recheck_scheduled','domain.retry','saas.moved']);
            const overview=await get('domains');
            assert.equal(overview.stats.change_pending,1);
            assert.equal(overview.items.find(d=>d.id===1).pending_change_id,2);
            assert.equal(await one('#stat-active').textContent(),'1');
            assert.equal(await one('#stat-attention').textContent(),'1');
            assert.equal(await row(1).locator('.badge.change_pending').innerText(),label);
            assert.equal(await row(1).locator('.badge.active').count(),0);
            assert.match(await row(1).textContent(),en?/Last applied mode/:/上次生效模式/);
            assert.equal(await row(2).locator('.badge.active').innerText(),en?'DNS saved':'DNS 已保存');
            await row(1).locator('[data-detail]').click();
            await detail.locator('[data-moved-preview="1"]').waitFor();
            const state=detail.locator('.stats .stat').first().locator('.badge');
            assert.equal(await state.innerText(),label);
            assert.match(await detail.locator('.stats').innerText(),/moved/);
            assert.ok((await detail.locator('.job-progress header').innerText()).includes(label));
            const history=await detail.locator('.change-history').innerText();
            const config=detail.locator('.change-history').locator('..');
            assert.match(await config.locator('h3').first().innerText(),en?/Last applied configuration/:/上次生效配置/);
            assert.equal((await config.locator('p').innerText()).split('1.1.1.1').length,2);
            assert.ok(history.startsWith('#2 '+label+' '));
            assert.ok(history.includes('#1 '+(en?'Active':'已生效')+' '));
            assert.equal(history.split(label).length,2);
            const current=await get('domains/1');
            assert.equal(current.pending_change_id,2);
            assert.equal(current.status,'active');
            assert.equal(current.configuration_changes[0].status,'applying');
            assert.deepEqual(await audit(),before);
            console.log('PASS stopped switch list, counts, detail and matching history',locale,width);
            if(!en&&width===1280){
                await page.click('[data-close="detail-dialog"]');
                // Only the first detail response is held at the previous phase.
                // The automatic refresh must use the real stopped job from SQLite/MySQL.
                await page.route(url+'/api/v1/domains/1',async route=>{
                    const response=await route.fetch(),payload=await response.json(),d=payload.data;
                    Object.assign(d,{status:'changing',pending_change_id:null,moved_recovery:'stabilizing',
                        hostname_status:'active',last_error:null});
                    Object.assign(d.jobs[0],{status:'waiting',last_error:null});
                    d.configuration_changes[0].last_error=null;
                    await route.fulfill({response,json:payload});
                },{times:1});
                await row(1).locator('[data-detail]').click();
                await detail.locator('.stats .changing').waitFor();
                await one('#detail-log-job').selectOption('2');
                await one('#detail-log-errors').check();
                await one('#detail-log-rows [data-event="job.error"]').waitFor();
                await detail.locator('.stats .change_pending').waitFor({timeout:12000});
                assert.ok((await detail.locator('.change-history').innerText()).startsWith('#2 '+label+' '));
                assert.equal(await one('#detail-log-job').inputValue(),'2');
                assert.ok(await one('#detail-log-errors').isChecked());
                assert.equal(await one('#detail-log-rows [data-log-id]').count(),1);
                assert.deepEqual(await audit(),before);
                console.log('PASS moved during open detail refreshes stopped change without losing log filters');
            }
            if(en&&width===390){
                const retry=page.waitForResponse(url+'/api/v1/domains/1/retry');
                await detail.locator('[data-domain-action="retry"]').click();
                const response=await retry;
                assert.equal(response.status(),202,(await response.json()).error?.code);
                await row(1).locator('.badge.changing').waitFor();
                assert.equal(await row(1).locator('.change_pending').count(),0);
                assert.equal(await one('#stat-attention').textContent(),'0');
                await row(1).locator('[data-detail]').click();
                assert.equal(await state.innerText(),'Switching configuration');
                assert.match(await detail.locator('.change-history').innerText(),/^#2 Applying /);
                assert.equal(await detail.locator('.record-error:visible').count(),0);
                assert.match(await detail.locator('.previous-failures').textContent(),/saas_moved/);
                const after=await audit();
                assert.deepEqual(after.slice(1),before);
                assert.equal(after[0].event,'domain.retry');
                console.log('PASS real retry clears pending marker, preserves audit history and adds one retry');
            }
            assert.deepEqual(errors,[]);
        }finally{await context.close();}
    }
};
