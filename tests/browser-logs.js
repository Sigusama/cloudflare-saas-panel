// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
const assert=require('node:assert/strict');

module.exports=async function checkDomainLogs({page,url,locale,expectMoved,expectOrigin}) {
    const one=s=>page.locator(s), en=locale==='en';
    const open=async id=>{
        await one('#domain-rows [data-detail="'+id+'"]').click();
        await one('#detail-dialog[open] #detail-log-job').waitFor();
    };
    const close=async()=>one('[data-close="detail-dialog"]').click();
    const job=one('#detail-log-job'), errors=one('#detail-log-errors');
    const rows=one('#detail-log-rows'), prev=one('#detail-log-prev'), next=one('#detail-log-next');
    const pattern=u=>u.origin===url && u.pathname==='/api/v1/logs' && !u.searchParams.has('count_only');
    const history=async()=>{
        const response=await page.request.get(url+'/api/v1/logs?domain_id=2&per_page=100');
        assert.equal(response.status(),200);
        return (await response.json()).data.items;
    };
    const all=await history();
    assert.equal(all.length,65);
    const check=async (pageNo,list)=>{
        const pages=Math.max(1,Math.ceil(list.length/30));
        const label=en?'Page '+pageNo+' of '+pages+' · '+list.length+' total'
            :'第 '+pageNo+' / '+pages+' 页 · 共 '+list.length+' 条';
        await page.waitForFunction(value=>document.querySelector('#detail-log-page')?.textContent===value,label);
        const ids=await rows.locator('[data-log-id]').evaluateAll(lines=>lines.map(line=>Number(line.dataset.logId)));
        assert.deepEqual(ids,list.slice((pageNo-1)*30,pageNo*30).map(r=>r.id));
        assert.equal(await prev.isDisabled(),pageNo===1);
        assert.equal(await next.isDisabled(),pageNo===pages);
    };
    const old=all.filter(item=>item.job_id===2);
    const failed=all.filter(item=>['job.error','dns.error','change.auto_restore'].includes(item.event));
    assert.equal(old.length,31);
    assert.equal(failed.length,32);
    await open(2);
    await check(1,all);
    assert.equal(await job.locator('[value="2"]').count(),0);
    assert.equal(await job.inputValue(),'');
    assert.ok(!(await errors.isChecked()));
    assert.equal(await errors.locator('..').textContent(),en?'Errors only':'仅查看错误');
    await one('#detail-content .actions button').filter({hasText:en?'View logs':'查看日志'}).click();
    assert.ok(await one('#detail-logs').evaluate(el=>el.clientWidth>=el.scrollWidth-1));
    // The timestamp, event and task link can wrap with different system fonts.
    // Check their actual bounds, including the timestamp's anonymous flex item.
    const layout=await rows.locator('.log-meta').first().evaluate(meta=>{
        const box=meta.getBoundingClientRect(), style=getComputedStyle(meta);
        const parts=Array.from(meta.childNodes,node=>{
            const range=document.createRange();
            range.selectNodeContents(node);
            return node.nodeType===Node.TEXT_NODE ? range.getBoundingClientRect() : node.getBoundingClientRect();
        });
        return {
            compact:parseFloat(style.paddingInlineStart)===0 && parseFloat(style.borderBottomWidth)===0,
            visible:parts.length===3 && parts.every(r=>r.width>0 && r.height>0 &&
                r.left>=box.left-1 && r.right<=box.right+1 && r.top>=box.top-1 && r.bottom<=box.bottom+1),
            separated:parts.every((r,i)=>parts.slice(i+1).every(s=>r.right<=s.left+1 || r.bottom<=s.top+1)) &&
                box.bottom<=meta.nextElementSibling.getBoundingClientRect().top+1
        };
    });
    assert.deepEqual(layout,{compact:true,visible:true,separated:true},'log metadata must fit without page-header spacing, clipping or overlap');
    assert.match(await rows.textContent(),/<img src=x onerror=alert\(1\)>/);
    assert.equal(await rows.locator('img').count(),0);
    const second=page.waitForRequest(request=>pattern(new URL(request.url())));
    await next.click();await check(2,all);
    assert.equal(new URL((await second).url()).searchParams.get('max_id'),String(all[0].id));
    await next.click();await check(3,all);
    await prev.click();await check(2,all);
    await errors.check();await check(1,failed);
    assert.match(await rows.textContent(),/No associated job/);
    await next.click();await check(2,failed);
    await rows.locator('button').last().click();
    await check(1,old);
    assert.equal(await job.inputValue(),'2');
    assert.ok(await errors.isChecked());
    await next.click();await check(2,old);
    assert.match(await rows.textContent(),/change\.auto_restore/);

    const latest=String(all[0].job_id);
    await job.selectOption(latest);await check(1,[]);
    assert.equal(await rows.textContent(),en?'No matching logs':'没有符合条件的日志');
    await errors.uncheck();await check(1,all.filter(item=>String(item.job_id)===latest));
    for(const event of ['dns.submitted','dns.retry','bulk.submitted']){
        const entry=rows.locator('[data-log-id]').filter({has:page.locator('[data-event="'+event+'"]')});
        assert.equal(await entry.count(),1);
        assert.equal(await entry.locator('button').textContent(),'#'+latest);
    }
    const enter=async id=>{
        await job.selectOption('other');
        const input=one('#detail-log-search input');
        await input.fill(id);
        await input.press('Enter');
    };
    await enter('1');await check(1,[]); // Real job, different domain.
    await enter('2');await check(1,old);
    if(!en&&page.viewportSize().width===1280){
        await page.waitForFunction(()=>document.querySelector('#detail-log-job').selectedOptions[0].textContent.startsWith('#2 · 已完成 · '),
            null,{timeout:12000});
        assert.equal(await job.inputValue(),'2');
        assert.equal(await job.locator('[value="1"]').textContent(),'#1','foreign task stays unlabelled');
        await check(1,old);
        console.log('PASS manual task outside latest 30 gets a scoped label without changing the selection');
    }
    await job.selectOption('');await check(1,all);
    await next.click();await check(2,all);
    const refreshed=page.waitForRequest(request=>pattern(new URL(request.url())));
    await one('#detail-log-refresh').click();await check(1,all);
    assert.ok(!new URL((await refreshed).url()).searchParams.has('max_id'));

    if(!en&&page.viewportSize().width===1280){
        // A transient error must retry the same page with the same filters.
        await errors.check();await check(1,failed);
        await page.route(pattern,route=>route.abort(),{times:1});
        await next.click();await one('#detail-log-retry').waitFor();
        assert.equal(await rows.locator('[data-log-id]').count(),0);
        await one('#detail-log-retry').click();await check(2,failed);

        // Pause after the browser has read the body, when aborting fetch alone is too late.
        await page.evaluate(()=>{
            const original=Response.prototype.json;
            Response.prototype.json=async function(){
                if(new URL(this.url).pathname!=='/api/v1/logs'||new URL(this.url).searchParams.has('count_only'))return original.call(this);
                Response.prototype.json=original;
                const body=await original.call(this);
                await new Promise(resolve=>{window.releaseOldLogResponse=resolve;});
                return body;
            };
        });
        await errors.uncheck();
        await page.waitForFunction(()=>typeof window.releaseOldLogResponse==='function');
        await job.selectOption(latest);
        await check(1,all.filter(item=>String(item.job_id)===latest));
        await page.evaluate(()=>{window.releaseOldLogResponse();delete window.releaseOldLogResponse;});
        await check(1,all.filter(item=>String(item.job_id)===latest));
    }
    await job.selectOption('2');await errors.check();
    await check(1,old);await close();
    await open(1);
    await rows.getByText('Other domain failure',{exact:true}).waitFor();
    assert.equal(await job.inputValue(),'');
    assert.ok(!(await errors.isChecked()));
    assert.equal(await rows.locator('[data-log-id]').count(),2);
    assert.equal(await rows.locator('[data-event="bulk.submitted"]').count(),1);
    assert.equal(await rows.locator('[data-event="dns.retry"],[data-event="dns.submitted"]').count(),0);
    await close();
    assert.deepEqual(await history(),all,'browsing logs modified the original audit history');
    const detailUrl=url+'/api/v1/domains/2', movedUrl=url+'/api/admin/domains/moved/*';
    let preview=0,confirm=0,owned=true,stabilizing=false,watch=null,retrying=false;
    const mockDetail=async route=>{
        const response=await route.fetch(),payload=await response.json(),d=payload.data;
        Object.assign(d,{hostname_status:'moved',ssl_status:'active',hostname_created:owned?1:0,adopted:owned?0:1});
        Object.assign(d.jobs[0],{stage:'change_diagnose',kind:'change',status:'needs_attention'});
        if(retrying){
            Object.assign(d,{moved_recovery:'resuming',status:'changing',last_error:null});
            Object.assign(d.jobs[0],{status:'queued',last_error:null,progress:{failure:{code:'saas_moved',message:'Previous error'}}});
        }
        if(watch){
            Object.assign(d,{hostname_status:watch==='ready'?'active':'pending',moved_watch:{status:watch},last_error:null});
            Object.assign(d.jobs[0],{last_error:null,progress:{failure:{code:'saas_moved',message:'Historical moved error'}}});
        }
        if(stabilizing){
            Object.assign(d,{hostname_status:'active',moved_recovery:'stabilizing'});
            d.jobs[0].status='waiting';
        }
        await route.fulfill({response,json:payload});
    };
    const mockReview=async route=>{
        const body=route.request().postDataJSON();
        if(route.request().url().endsWith('/preview')){
            assert.deepEqual(body,{domain_id:2,job_id:Number(latest)});
            preview++;
            if(watch==='waiting'){
                await route.fulfill({json:{success:true,data:{...body,mode:'wait'}}});
                return;
            }
            await route.fulfill({json:{success:true,data:{...body,preview_token:'grant-'+preview,hostname:'linked.first.test',
                current:'edge.example.test',temporary:'standard.example.test',mode:watch==='ready'?'continue':'recover'}}});
        }else{
            assert.deepEqual(body,{confirm:true,preview_token:'grant-'+preview});confirm++;
            if(confirm===2){
                watch='waiting';
                await route.fulfill({status:409,json:{success:false,error:{code:'moved_status_changed',message:'Cloudflare status changed'}}});
                return;
            }
            await route.fulfill({json:{success:true,data:{job_id:Number(latest)}}});
        }
    };
    await page.route(detailUrl,mockDetail);
    await page.route(movedUrl,mockReview);
    const retryUrl=detailUrl+'/retry';
    const mockRetry=async route=>{
        assert.equal(route.request().method(),'POST');
        assert.deepEqual(route.request().postDataJSON(),{expected_job_id:Number(latest),expected_job_status:'needs_attention'});
        assert.equal(retrying,false);
        retrying=true;
        await route.fulfill({status:202,json:{success:true,data:{job_id:Number(latest)}}});
    };
    await page.route(retryUrl,mockRetry);
    try{
        await open(2);
        const review=one('[data-moved-preview="2"]');
        assert.match(await one('.moved-retry-hint').innerText(),/120/);
        await one('#detail-content [data-domain-action="retry"]').click();
        await one('#detail-dialog[open]').waitFor({state:'hidden'});
        assert.ok(retrying);assert.equal(preview+confirm,0);
        await open(2);
        assert.match(await one('#detail-dialog .job-progress').innerText(),en?/Checking the hostname.*120 seconds/:/正在核验主机名.*120 秒/);
        assert.equal(await review.count(),0);
        assert.equal(await one('#detail-dialog [data-domain-action]:visible, #detail-dialog .job-progress .record-error:visible').count(),0);
        assert.match(await one('#detail-dialog .previous-failures').textContent(),/Previous error/);
        await close();retrying=false;
        console.log('PASS ordinary moved retry, stable wait notice and preserved failure history',locale,page.viewportSize().width);
        await open(2);
        assert.equal(await review.textContent(),en?'Preview hostname recovery':'预览主机名恢复');
        for(const accept of [false,true]){
            const dialog=page.waitForEvent('dialog');
            const click=review.click(),box=await dialog;
            assert.match(box.message(),/edge\.example\.test → standard\.example\.test → edge\.example\.test/);
            if(accept)await box.accept();else await box.dismiss();
            await click;
            if(!accept){await page.waitForFunction(()=>!document.querySelector('[data-moved-preview]').disabled);assert.equal(confirm,0);}
        }
        await one('#detail-dialog[open]').waitFor({state:'hidden'});
        assert.equal(confirm,1);
        stabilizing=true;await open(2);
        assert.match(await one('#detail-dialog .job-progress').innerText(),en?/Waiting 120 seconds for a read-only/:/等待 120 秒后只读复查/);
        assert.equal(await review.count(),0);
        assert.equal(await one('#detail-dialog [data-domain-action]:visible').count(),0);
        await close();stabilizing=false;
        console.log('PASS read-only moved recovery delay without premature resubmission',locale,page.viewportSize().width);
        await open(2);expectMoved(true);
        page.once('dialog',box=>box.accept());
        await review.click();
        const notice=one('#detail-dialog .moved-status');
        await notice.waitFor();expectMoved(false);
        assert.match(await notice.innerText(),en?/automatically/:/自动复查/);
        assert.equal(await one('#detail-dialog .job-progress .record-error').count(),0);
        const historical=one('#detail-dialog .previous-failures');
        assert.equal(await historical.getAttribute('open'),null);
        assert.match(await historical.textContent(),/Historical moved error/);
        assert.equal(await one('#detail-dialog [data-domain-action="retry"]:visible').count(),0);
        const updated=page.waitForResponse(r=>r.url()===detailUrl);
        await review.click();await updated;
        assert.equal(confirm,2,'pending status never submits a second approval');
        watch='ready';
        await page.waitForFunction(text=>document.querySelector('[data-moved-preview]')?.textContent===text,
            en?'Continue original task':'继续原任务',{timeout:11000});
        const dialog=page.waitForEvent('dialog'),click=review.click(),box=await dialog;
        assert.match(box.message(),/120/);assert.doesNotMatch(box.message(),/standard\.example\.test/);
        await box.accept();await click;await one('#detail-dialog[open]').waitFor({state:'hidden'});
        assert.equal(confirm,3);watch=null;
        console.log('PASS stale moved confirmation, waiting, automatic refresh and verified continuation',locale,page.viewportSize().width);
        owned=false;await open(2);
        assert.equal(await review.count(),0);
        await close();
        console.log('PASS moved preview, cancel, confirm and external hostname protection',locale,page.viewportSize().width);
    }finally{
        expectMoved(false);
        await page.unroute(detailUrl,mockDetail);await page.unroute(movedUrl,mockReview);await page.unroute(retryUrl,mockRetry);
    }
    const fingerprint='b'.repeat(64);
    let submission=null,reviewJob;
    const restoreDetail=async route=>{
        const response=await route.fetch(),payload=await response.json(),d=payload.data;
        d.status='rollback_failed';d.hostname_status='not_required';
        const current=d.jobs[0];reviewJob=current.id;
        Object.assign(current,{kind:'change_rollback',stage:'change_restore',status:'needs_attention'});
        current.progress.restore_review={change_id:66,fingerprint,record_id:'restored-66',
            record:{name:d.hostname,type:'A',content:'192.0.2.66',ttl:300,proxied:false}};
        await route.fulfill({response,json:payload});
    };
    const approveRestore=async route=>{
        submission=route.request().postDataJSON();
        await route.fulfill({status:202,json:{success:true,data:{job_id:reviewJob}}});
    };
    await page.route(detailUrl,restoreDetail);await page.route(retryUrl,approveRestore);
    try{
        await open(2);
        const button=one('#detail-dialog [data-restore-proof]');
        assert.equal(await button.textContent(),en?'Confirm restoration and continue':'确认恢复结果并继续');
        for(const accept of [false,true]){
            const prompt=page.waitForEvent('dialog'),click=button.click(),box=await prompt;
            assert.match(box.message(),/restored-66/);assert.match(box.message(),/192\.0\.2\.66/);
            if(accept)await box.accept();else await box.dismiss();
            await click;
            if(!accept)assert.equal(submission,null);
        }
        await one('#detail-dialog[open]').waitFor({state:'hidden'});
        assert.deepEqual(submission,{expected_job_id:reviewJob,expected_job_status:'needs_attention',restore_fingerprint:fingerprint});
        console.log('PASS DNS restore review, cancel and explicit bound confirmation',locale,page.viewportSize().width);
    }finally{
        await page.unroute(detailUrl,restoreDetail);await page.unroute(retryUrl,approveRestore);
    }
    // A second delayed check can leave the stage and job status unchanged.
    let scheduled=1,recoveries=0;
    const originDetail=async route=>{
        const response=await route.fetch(),payload=await response.json(),d=payload.data;
        d.status='changing';d.hostname_status='active';d.moved_recovery=null;d.moved_watch=null;
        const current=d.jobs[0];
        Object.assign(current,{kind:'change',stage:'change_origin',status:'waiting',last_error:null});
        current.progress.origin_readback={stage:'change_origin',scheduled,limit:3,confirmed:false,status:'pending_verification',
            intent_at:'2027-01-01T00:00:00Z',receipt_at:recoveries?'2027-01-01T00:00:01Z':null,
            recovery_count:recoveries,last_recovery_stage:'change_origin',last_recovery_reason:'receipt_unverified',
            last_recovery_at:recoveries?'2027-01-01T00:00:02Z':null,
            next_check:new Date(Date.now()+5000).toISOString()};
        await route.fulfill({response,json:payload});
    };
    const updatesUrl=url+'/api/admin/domains/2/log-updates?*';
    const originUpdates=async route=>{
        const response=await route.fetch(),payload=await response.json();
        Object.assign(payload.data.jobs[0],{stage:'change_origin',status:'waiting'});
        await route.fulfill({response,json:payload});
    };
    await page.route(detailUrl,originDetail);await page.route(updatesUrl,originUpdates);
    try{
        await open(2);await check(1,all);
        const label=en?'Scheduled origin checks':'回源只读复核';
        const meta=one('#detail-dialog .job-progress .job-meta');
        assert.ok((await meta.textContent()).includes(label+' 1 / 3'));
        assert.ok((await meta.textContent()).includes(en?'Origin pending verification':'回源待核验'));
        assert.ok((await one('#detail-dialog .origin-write').textContent()).includes(en?'No success receipt recorded':'未保存成功回执'));
        assert.equal(await one('#detail-dialog [data-domain-action="rollback"]:visible').count(),0);
        await next.click();await check(2,all);
        scheduled=2;recoveries=1;
        await page.waitForFunction(s=>document.querySelector('#detail-dialog .job-progress .job-meta')?.textContent.includes(s),
            label+' 2 / 3',{timeout:13000});
        assert.ok((await one('#detail-dialog .origin-write').textContent()).includes(en?'Success receipt received':'收到成功回执'));
        assert.ok((await one('#detail-dialog .origin-recovery').textContent()).includes(en?'Initial verification':'收到回执后首次核验未完成'));
        assert.ok((await meta.textContent()).includes((en?'Interruption recoveries':'中断恢复次数')+' 1'));
        assert.ok((await meta.textContent()).includes(en?'Origin pending verification':'回源待核验'));
        await check(2,all);await close();
        console.log('PASS origin receipt and interruption recovery preserve pending state and audit page',locale,page.viewportSize().width);
        console.log('PASS origin verification updates while waiting and keeps the audit page',locale,page.viewportSize().width);
    }finally{
        await page.unroute(detailUrl,originDetail);await page.unroute(updatesUrl,originUpdates);
    }
    const reviewPath=url+'/api/admin/domains/origin/*';
    let decision='pending',domainName,taskId;
    const submitted=[];
    const reviewDetail=async route=>{
        const response=await route.fetch(),payload=await response.json(),d=payload.data;
        const j=d.jobs[0],abandoned=decision==='abandon',queued=decision==='rewrite';
        domainName=d.hostname;taskId=Number(j.id);
        Object.assign(d,{status:queued?'changing':'active',hostname_status:'active',moved_watch:null,moved_recovery:null});
        Object.assign(j,{kind:'change',stage:'change_origin',status:queued?'queued':abandoned?'cancelled':'needs_attention',
            last_error:queued||abandoned?null:'origin_unconfirmed'});
        j.progress.origin_readback={stage:'change_origin',scheduled:3,limit:3,confirmed:false,
            status:abandoned?'abandoned':'pending_verification',can_review:!abandoned&&!queued,rewrite_queued:queued,
            intent_at:'2027-01-01T00:00:00Z',recovery_count:1,last_recovery_stage:'change_origin',
            last_recovery_reason:'write_unconfirmed',last_recovery_at:'2027-01-01T00:00:01Z'};
        await route.fulfill({response,json:payload});
    };
    let issue=0;
    const reviewApi=async route=>{
        const request=route.request(),body=request.postDataJSON();
        assert.equal(request.method(),'POST');
        if(request.url().endsWith('/preview')){
            assert.deepEqual(body,{action:body.action,domain_id:2,job_id:taskId});
            await route.fulfill({json:{success:true,data:{...body,hostname:domainName,preview_token:'origin-'+(++issue),
                current:{custom_origin_server:'old.test',custom_origin_sni:'before.test'},
                target:{custom_origin_server:'new.test',custom_origin_sni:''}}}});
        }else{
            assert.deepEqual(body,{confirm:true,action:body.action,preview_token:'origin-'+issue});
            submitted.push(body.action);
            if(submitted.length===1){
                await route.fulfill({status:409,json:{success:false,error:{code:'dns_external_change',message:'SNI changed'}}});
            }else{
                decision=body.action;
                await route.fulfill({json:{success:true,data:{action:decision,job_id:taskId,domain_id:2}}});
            }
        }
    };
    await page.route(detailUrl,reviewDetail);await page.route(reviewPath,reviewApi);
    try{
        const box=one('.origin-review');
        await open(2);await check(1,all);await next.click();await check(2,all);
        const write=one('[data-origin-review="rewrite"]'), abandon=one('[data-origin-review="abandon"]');
        assert.equal(await write.textContent(),en?'Review and write again':'重新确认并写入');
        assert.equal(await abandon.textContent(),en?'Abandon change':'放弃本次变更');
        await write.click();
        const ok=one('[data-origin-confirm="rewrite"]');
        await ok.waitFor();
        for(const value of ['old.test','before.test','new.test',en?'Not set':'未设置'])assert.ok((await box.textContent()).includes(value));
        await box.getByRole('button',{name:en?'Cancel':'取消',exact:true}).click();
        assert.equal(submitted.length,0);
        expectOrigin(true);
        try{
            await write.click();await ok.click();await write.waitFor();
            await one('#toast.error:visible').waitFor();
            assert.equal(await one('#toast').textContent(),'SNI changed');
            assert.deepEqual(submitted,['rewrite']);await check(2,all);
            await one('#toast').evaluate(el=>{el.hidden=true;});
        }finally{expectOrigin(false);}
        await write.click();await ok.click();
        await one('.job-progress').getByText(en?/One write approved/:/已授权一次写入/).waitFor();
        await check(2,all);await close();
        decision='pending';
        await open(2);await check(1,all);
        await abandon.click();await one('[data-origin-confirm="abandon"]').click();
        await one('.job-progress').getByText(en?/Change abandoned\./:/已放弃本次变更，/).waitFor();
        assert.equal(await box.count(),0);
        assert.equal(await one('[data-domain-action="retry"]:visible').count(),0);
        assert.deepEqual(submitted,['rewrite','rewrite','abandon']);
        await close();
        console.log('PASS origin review, cancellation, drift, single write and abandonment',locale,page.viewportSize().width);
    }finally{
        await page.unroute(detailUrl,reviewDetail);await page.unroute(reviewPath,reviewApi);
    }
    console.log('PASS domain audit pages, task/error filters, archived history and domain isolation',locale,page.viewportSize().width);
};
