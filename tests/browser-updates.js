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
            const isCount=u=>u.pathname.endsWith('/log-updates');
            page.setDefaultTimeout(12000);
            page.on('pageerror',e=>errors.push(e.message));
            page.on('request',request=>{
                const target=new URL(request.url());
                if(target.pathname==='/api/v1/logs'||isCount(target))requests.push(target);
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
            const isNew=u=>u.pathname==='/api/v1/logs'&&u.searchParams.has('after_id');
            const poll=async n=>{
                const response=page.waitForResponse(r=>isCount(new URL(r.url())));
                await page.clock.fastForward(5100);
                const data=(await (await response).json()).data;
                assert.deepEqual(Object.keys(data).sort(),['jobs','latest_id','total']);
                assert.ok(data.jobs.every(j=>Object.keys(j).sort().join(',')==='id,stage,status'));
                assert.equal(data.total,n);
                if(!n){
                    assert.equal(data.latest_id,null);
                    assert.ok(await prompt.isHidden());
                    return;
                }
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
            assert.ok(requests.slice(countBefore).every(u=>u.pathname==='/api/admin/domains/1/log-updates'
                && u.searchParams.get('after_id')===String(baseline) && u.searchParams.get('job_id')==='2'
                && u.searchParams.get('errors_only')==='1'));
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
                assert.equal(requests.at(-1).searchParams.get('after_id'),'0');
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
                    if(!new URL(this.url).pathname.endsWith('/log-updates'))return original.call(this);
                    Response.prototype.json=original;
                    const body=await original.call(this);
                    body.data.jobs[0].status='stale_status';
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
            assert.doesNotMatch(await job.textContent(),/stale_status/);
            assert.ok(await prompt.isHidden());
            assert.ok(await updates.isHidden());
            await job.selectOption('2');
            await ready();
            const previousRow=await one('#domain-rows [data-detail="2"]').elementHandle();
            await page.click('[data-close="detail-dialog"]');
            const closed=requests.length;
            await page.clock.fastForward(11000);
            // Closing the dialog resumes list refreshes. Let the in-flight Zone
            // read finish before mutating domain 2 or taking the next audit baseline.
            await page.waitForFunction(row=>!row.isConnected,previousRow);
            assert.equal(requests.length,closed);
            assert.deepEqual(errors,[]);
            console.log('PASS stale counts ignored and polling stopped for custom input and closed dialog',locale,width);

            // A normal diagnosis (no moved recovery) must stay current even on an
            // empty error filter, with no refresh or reconstruction of the reading pane.
            const start=write('start');
            await page.click('#domain-rows [data-detail="2"]');
            await ready();
            const task=await job.locator('option').nth(1).getAttribute('value');
            await job.selectOption(task);
            await ready();
            const labelIs=async status=>{
                const stage=en?'Access check':'访问检查';
                const title='#'+task+' · '+status+' · '+stage;
                await page.waitForFunction(({option,header})=>
                    document.querySelector('#detail-log-job').selectedOptions[0]?.textContent===option &&
                    document.querySelector('#detail-content .job-progress header strong')?.textContent===header,
                    {option:title,header:'#'+task+' · '+stage+' · '+status});
                assert.equal(await job.inputValue(),task);
                assert.equal(await job.getAttribute('title'),title);
                assert.ok(await job.evaluate((el,prefix)=>{
                    const style=getComputedStyle(el),ctx=document.createElement('canvas').getContext('2d');
                    ctx.font=style.fontSize+' '+style.fontFamily;
                    return ctx.measureText(prefix).width+parseFloat(style.paddingInlineStart)+24<el.clientWidth;
                },'#'+task+' · '+status),'task status clipped by native select');
                assert.equal(await job.locator('[value="'+task+'"]').count(),1);
            };
            await labelIs(en?'Queued':'排队中');
            await one('#detail-log-next').click();
            await ready();
            const oldPage=await ids(rows),oldLabel=await one('#detail-log-page').innerText();
            assert.equal(oldPage.length,17);
            await rows.evaluate(area=>{
                area.scrollIntoView({block:'center'});
                area.focus({preventScroll:true});
                area.scrollTop=151;
                window.getSelection().selectAllChildren(area.querySelectorAll('p')[4]);
                window.originalLogs=Array.from(area.children);
            });
            const saved=await reading();
            assert.ok(saved.selected && saved.focused && saved.scroll>0);
            let previous=start;
            for(const [action,status,n] of [['pause',en?'Paused':'已暂停',1],['resume',en?'Queued':'排队中',2]]){
                const snapshot=write(action);
                assert.deepEqual(snapshot.slice(0,-1),previous);
                await poll(n);
                await labelIs(status);
                assert.equal(await one('#detail-log-page').innerText(),oldLabel);
                assert.deepEqual(await ids(rows),oldPage);
                const current=await reading();
                assert.ok(current.focused && Math.abs(current.top-saved.top)<1);
                assert.equal(current.scroll,saved.scroll);
                assert.equal(current.selected,saved.selected);
                assert.ok(await rows.evaluate(area=>window.originalLogs.every((node,i)=>node===area.children[i])));
                assert.deepEqual(write('snapshot'),snapshot);
                previous=snapshot;
            }
            console.log('PASS ordinary task labels update without moving, replacing or deselecting page 2',locale,width);

            await errorsOnly.check();
            await ready();
            const empty=one('#detail-log-history');
            assert.deepEqual(await ids(rows),[]);
            assert.ok(await empty.isVisible());
            assert.ok(await prompt.isHidden());
            const waiting=write('wait');
            assert.deepEqual(waiting.slice(0,-1),previous);
            await poll(1);
            await labelIs(en?'Awaiting verification / retry':'等待验证 / 重试');
            assert.ok(await empty.isVisible());
            await page.route(isNew,r=>r.abort(),{times:1});
            await prompt.click();
            await one('#detail-log-new-error').waitFor();
            assert.ok(await empty.isVisible() && await prompt.isEnabled());
            await prompt.click();
            await fresh.getByText('Transient diagnostic error',{exact:true}).waitFor();
            assert.ok(await rows.isHidden() && await one('#detail-log-page').isHidden());
            assert.ok(await one('#detail-log-prev').isHidden() && await one('#detail-log-next').isHidden());
            assert.doesNotMatch(await one('#detail-logs').innerText(),/没有符合条件的日志|No matching logs|共 0 条|0 total/);
            const errorIds=await ids(fresh);
            assert.equal(errorIds.length,1);
            await updates.locator('summary').click();
            assert.ok(await empty.isHidden());
            await updates.locator('summary').click();
            console.log('PASS empty history and zero pager retire together only after a successful click',locale,width);

            await fresh.evaluate(area=>{
                area.focus({preventScroll:true});
                window.getSelection().selectAllChildren(area.querySelector('p'));
            });
            const completed=write('finish');
            assert.deepEqual(completed.slice(0,-1),waiting);
            await poll(0);
            await labelIs(en?'Completed':'已完成');
            assert.ok(await errorsOnly.isChecked() && await prompt.isHidden() && await empty.isHidden());
            assert.deepEqual(await ids(fresh),errorIds);
            assert.ok(await fresh.evaluate(area=>area===document.activeElement && window.getSelection().toString()==='Transient diagnostic error'));
            await one('#detail-log-refresh').click();
            await ready();
            assert.ok(await updates.isHidden() && await empty.isVisible());
            assert.deepEqual(await ids(rows),errorIds);
            assert.deepEqual(write('snapshot'),completed);
            assert.deepEqual(errors,[]);
            console.log('PASS completion with zero matching logs updates status, retains error and restores merged history',locale,width);
        }finally{await context.close();}
    }
};
