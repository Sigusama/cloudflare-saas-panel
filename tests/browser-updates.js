// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
const assert=require('node:assert/strict');
const {execFileSync}=require('node:child_process');

module.exports=async function checkLogUpdates({browser,url,password,php,flags,options}){
    const write=action=>JSON.parse(execFileSync(php,[...flags,'tests/browser-log-writer.php',action],options));
    write('seed');
    for(const [locale,width] of [['zh-CN',1280],['en',390]]){
        const context=await browser.newContext({viewport:{width,height:920},serviceWorkers:'block'});
        try{
            await context.addCookies([{url,name:'panel_locale',value:locale}]);
            const page=await context.newPage(), errors=[], requests=[];
            const one=s=>page.locator(s), en=locale==='en';
            page.setDefaultTimeout(12000);
            page.on('pageerror',e=>errors.push(e.message));
            page.on('request',request=>{
                const target=new URL(request.url());
                if(target.pathname==='/api/v1/logs')requests.push(target.searchParams);
            });
            await page.clock.install();
            await page.route('**/*',r=>new URL(r.request().url()).origin===url?r.continue():r.abort());
            await page.goto(url+'/login');
            await page.fill('[name="username"]','browser-test');
            await page.fill('[name="password"]',password);
            await page.click('[data-auth="/login"] button.primary');
            await page.waitForURL(url+'/');
            await page.click('[data-zone="1"]');
            // Force a phase transition on the first status poll. The new-log
            // poll must survive the concurrent detail update without losing focus.
            await page.route(url+'/api/v1/domains/1',async route=>{
                const response=await route.fetch(),payload=await response.json(),d=payload.data;
                Object.assign(d,{moved_recovery:'stabilizing',hostname_status:'active'});
                d.jobs[0].status='waiting';
                await route.fulfill({response,json:payload});
            },{times:1});
            await page.click('#domain-rows [data-detail="1"]');
            const job=one('#detail-log-job'), errorsOnly=one('#detail-log-errors'), rows=one('#detail-log-rows');
            const prompt=one('#detail-log-new'), updates=one('#detail-log-updates'), fresh=one('#detail-log-new-rows');
            const ids=area=>area.locator('[data-log-id]').evaluateAll(nodes=>nodes.map(n=>Number(n.dataset.logId)));
            const ready=()=>one('#detail-log-rows:not([aria-busy])').waitFor();
            const isCount=u=>u.pathname==='/api/v1/logs'&&u.searchParams.has('count_only');
            const isNew=u=>u.pathname==='/api/v1/logs'&&u.searchParams.has('after_id')&&!isCount(u);
            const poll=async n=>{
                const response=page.waitForResponse(r=>isCount(new URL(r.url())));
                await page.clock.fastForward(5100);
                const data=(await (await response).json()).data;
                assert.deepEqual(data.items,[]);
                assert.equal(data.total,n);
                const text=en?(n===1?'1 new log':n+' new logs'):'有 '+n+' 条新日志';
                await prompt.filter({hasText:text}).waitFor();
                assert.equal(await prompt.innerText(),text);
                return data.latest_id;
            };
            await job.selectOption('2');
            await errorsOnly.check();
            await ready();
            const baseline=(await ids(rows))[0];
            await one('#detail-log-next').click();
            await ready();
            const history=await ids(rows), label=await one('#detail-log-page').innerText();
            assert.equal(history.length,30);
            assert.match(label,en?/Page 2 of/:/第 2 \//);
            await rows.evaluate(area=>{
                area.scrollIntoView({block:'center'});
                area.focus({preventScroll:true});
                area.scrollTop=133;
                const selection=window.getSelection();
                selection.selectAllChildren(area.querySelectorAll('p')[3]);
            });
            const reading=()=>rows.evaluate(area=>({
                selected:window.getSelection().toString(),focused:area===document.activeElement,
                scroll:area.scrollTop,top:area.getBoundingClientRect().top
            }));
            const position=await reading();
            assert.ok(position.scroll>0&&position.focused&&position.selected);
            const previousStats=await one('#detail-content .stats').elementHandle();
            const before=write('snapshot'),countBefore=requests.length;
            const batch=write('batch');
            assert.deepEqual(batch.slice(0,-34),before);
            const upper=await poll(31);
            await previousStats.waitForElementState('hidden');
            const checkHistory=async()=>{
                assert.equal(await job.inputValue(),'2');
                assert.equal(await errorsOnly.isChecked(),true);
                assert.equal(await one('#detail-log-page').innerText(),label);
                assert.deepEqual(await ids(rows),history);
                assert.equal((await reading()).scroll,position.scroll);
            };
            await checkHistory();
            const after=await reading();
            assert.equal(after.selected,position.selected);
            assert.equal(after.focused,position.focused);
            // Dialog scrollTop rounds to device pixels, while text layout uses subpixels.
            assert.ok(Math.abs(after.top-position.top)<1,'status refresh shifted the log viewport');
            assert.ok(await one('#detail-logs').evaluate(el=>el.clientWidth>=el.scrollWidth-1));
            assert.ok(requests.slice(countBefore).every(q=>q.get('count_only')==='1' && q.get('after_id')===String(baseline)
                && q.get('job_id')==='2' && q.get('errors_only')==='1' && q.get('domain_id')==='1'));
            assert.equal(await updates.isVisible(),false);
            assert.equal(await fresh.textContent(),'');
            assert.deepEqual(write('snapshot'),batch);
            console.log('PASS new log count only, no automatic bodies, selection and page 2 preserved',locale,width);

            // A failed click must not acknowledge anything. A writer racing the next click
            // must not enter the displayed batch or move the original page.
            await page.route(isNew,r=>r.abort(),{times:1});
            await prompt.click();
            await one('#detail-log-new-error').waitFor();
            assert.ok(await prompt.isEnabled());
            await checkHistory();
            let during;
            await page.route(isNew,r=>{during=write('during');return r.continue();},{times:1});
            await prompt.click();
            await updates.locator('summary').waitFor();
            assert.deepEqual(during.slice(0,-1),batch);
            assert.ok(await prompt.isHidden());
            assert.ok(await one('#detail-log-new-error').isHidden());
            const first=await ids(fresh);
            assert.equal(first.length,30);
            assert.equal(first[0],upper);
            await one('#detail-log-new-next').click();
            await fresh.getByText('batch error 1',{exact:true}).waitFor();
            const combined=[...first,...await ids(fresh)];
            assert.equal(new Set(combined).size,31);
            assert.ok(combined.every(id=>id>baseline && id<=upper));
            await checkHistory();
            const later=await poll(1);
            assert.ok(later>upper);
            assert.deepEqual(await ids(fresh),combined.slice(30));
            await one('#detail-log-new-prev').click();
            await fresh.getByText('batch error 31',{exact:true}).waitFor();
            assert.ok(await prompt.isVisible());
            await prompt.click();
            await fresh.getByText('during error 1',{exact:true}).waitFor();
            assert.deepEqual(await ids(fresh),[later,...first.slice(0,29)]);
            await updates.locator('summary').click();
            await checkHistory();
            assert.deepEqual(write('snapshot'),during);
            console.log('PASS click failure, racing append, independent new pages and unchanged audit history',locale,width);

            if(!en){
                await job.selectOption('1');
                await ready();
                assert.equal(await updates.isVisible(),false);
                assert.equal(await fresh.textContent(),'');
                assert.deepEqual(await ids(rows),[]);
                const last=write('empty');
                await poll(1);
                assert.equal(requests.at(-1).get('after_id'),'0');
                await prompt.click();
                await fresh.getByText('empty error 1',{exact:true}).waitFor();
                assert.deepEqual(await ids(rows),[]);
                await one('#detail-log-refresh').click();
                await ready();
                assert.ok(await updates.isHidden());
                assert.equal((await ids(rows)).length,1);
                assert.deepEqual(write('snapshot'),last);
                console.log('PASS first matching log after an empty result and explicit refresh');
            }

            // Delay a response past a filter switch, even past fetch completion.
            await page.evaluate(()=>{
                const original=Response.prototype.json;
                Response.prototype.json=async function(){
                    if(!new URL(this.url).searchParams.has('count_only'))return original.call(this);
                    Response.prototype.json=original;
                    const body=await original.call(this);
                    await new Promise(resolve=>{window.releaseCount=resolve;});
                    return body;
                };
            });
            write(en?'during':'empty');
            await page.clock.fastForward(5100);
            await page.waitForFunction(()=>!!window.releaseCount);
            await job.selectOption('other');
            await page.evaluate(()=>window.releaseCount());
            const paused=requests.length;
            await page.clock.fastForward(5500);
            assert.equal(requests.length,paused);
            assert.ok(await prompt.isHidden());
            assert.ok(await updates.isHidden());
            await job.selectOption('2');
            await ready();
            await page.click('[data-close="detail-dialog"]');
            const closed=requests.length;
            await page.clock.fastForward(11000);
            assert.equal(requests.length,closed);
            assert.deepEqual(errors,[]);
            console.log('PASS stale counts ignored and polling stopped for custom input and closed dialog',locale,width);
        }finally{await context.close();}
    }
};
