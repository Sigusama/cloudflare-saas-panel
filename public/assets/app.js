// SPDX-License-Identifier: AGPL-3.0-only
'use strict';
const $ = (selector, root = document) => root.querySelector(selector);
const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];
const escapeHtml = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const csrf = $('meta[name="csrf-token"]')?.content;
let toastTimer;
function toast(message, error = false) {
    const element = $('#toast'); element.textContent = message; element.classList.toggle('error', error); element.hidden = false;
    clearTimeout(toastTimer); toastTimer = setTimeout(() => { element.hidden = true; }, error ? 15000 : 6000);
}
async function api(path, method = 'GET', data, extraHeaders = {}, signal) {
    let response, body;
    try {
        response = await fetch(path, {method, signal, credentials: 'same-origin', headers: {'X-CSRF-Token': csrf, 'Accept': 'application/json', ...(data === undefined ? {} : {'Content-Type': 'application/json'}), ...extraHeaders}, ...(data === undefined ? {} : {body: JSON.stringify(data)})});
        body = await response.json();
    } catch (cause) {
        const message=response ? L('服务器未返回 JSON，请检查运行日志') : L('无法连接面板，请检查网络或稍后重试。');
        throw Object.assign(new Error(message, {cause}), {status:response?.ok ? 0 : (response?.status ?? 0)});
    }
    if (!response.ok || !body.success) throw Object.assign(new Error(body.error?.message ?? L('请求失败')), {status:response.status,code:body.error?.code});
    return body.data;
}
function fields(form) {
    const data = Object.fromEntries(new FormData(form));
    if ($('[name="replace_existing"]', form)) data.replace_existing = $('[name="replace_existing"]', form).checked;
    if ($('[name="check_path"]', form)) {
        data.check = {path: data.check_path, statuses: data.check_statuses, keyword: data.check_keyword, timeout_seconds: Number(data.check_timeout ?? 12)};
        delete data.check_path; delete data.check_statuses; delete data.check_keyword; delete data.check_timeout;
    }
    return data;
}
async function busy(button, operation) {
    if (button) button.disabled = true;
    try { return await operation(); } catch (error) { toast(error.message, true); }
    finally { if (button) button.disabled = false; }
}
const installDriver = $('form[data-auth="/install"] select[name="db_driver"]');
if (installDriver) {
    const mysqlFields = $('[data-mysql-fields]');
    const sqliteHint = $('[data-sqlite-hint]');
    const updateDatabaseFields = () => {
        const sqlite = installDriver.value === 'sqlite';
        mysqlFields.hidden = sqlite;
        mysqlFields.disabled = sqlite;
        sqliteHint.hidden = !sqlite;
    };
    installDriver.addEventListener('change', updateDatabaseFields);
    updateDatabaseFields();
}
$$('form[data-auth]').forEach(form => form.addEventListener('submit', event => {
    event.preventDefault(); busy($('button[type="submit"],button.primary', form), async () => {
        const result = await api(form.dataset.auth, 'POST', fields(form)); window.location.assign(result.redirect);
    });
}));
if (document.body.hasAttribute('data-panel')) {
    let config = {accounts: [], profiles: [], zones: [], entries: [], origins: []};
    let currentPage = 'domains'; let domainPage = 1; let domainTotal = 0;let logPage=1;let logTotal=0;let logFilters={};
    let zoneItems=[], zoneAccountFilter=0, selectedZoneId=Number(location.hash.match(/^#zones\/(\d+)$/)?.[1]??0), recordSearch='', domainLoad=0;
    let configReady=false, loadingDomains=false;
    const zoneAccountKey='cf-panel:zone-account:'+document.body.dataset.accountScope;
    function rememberZoneAccount(id) {
        try {
            if(id) localStorage.setItem(zoneAccountKey,String(id));
            else localStorage.removeItem(zoneAccountKey);
        } catch { /* The current page still works when browser storage is blocked. */ }
    }
    function reconcileZoneAccount() {
        // A valid account can have no zones. Only the account list establishes deletion.
        const ids=new Set(config.accounts.map(account=>String(account.id)));
        try {
            const saved=localStorage.getItem(zoneAccountKey);
            if(saved!==null&&!ids.has(saved)) localStorage.removeItem(zoneAccountKey);
            else if(!configReady&&saved!==null) zoneAccountFilter=Number(saved);
        } catch { /* Storage is optional. */ }
        if(zoneAccountFilter&&!ids.has(String(zoneAccountFilter))) zoneAccountFilter=0;
        zoneItems=zoneItems.filter(zone=>ids.has(String(zone.account_id)));
    }
    let importDocument=null, importRequest=null, changeSourceOrigin=null, importRevision=0;
    let panelSettingsExpected=null,panelSettingsLoad=0,panelSettingsSaving=false;
    const selectedRecords=new Map();let visibleRecords=new Map(), bulkContext=null, bulkBusy=false;
    let observedRecords=new Map();const pendingDnsSyncs=new Map(),dnsSyncTimes=new Map();
    let rawEditor=null;
    let inventoryState=null,inventoryItems=[],inventoryPage=1,inventoryTotal=0,inventorySearch='',inventoryBusy=false,inventoryPause=false,adoptionBusy=false,adoptionContext=null,inventoryRevision=0,inventoryItemsSeq=0;
    const inventorySelection=new Map();
    const titles = {domains: [L('域名管理'), L('集中管理接入状态、优选目标和回源预设。')], logs: [L('任务与日志'), L('每次解析变更、验证和 TXT 清理都有记录。')], accounts: [L('Cloudflare 账号'), L('管理云端凭据，同步可操作的 DNS Zone。')], profiles: [L('CF SaaS服务设置'), L('优选接入使用的 Cloudflare 站点，保存标准 CNAME 目标和默认回源。')], entries: [L('优选目标'), L('选择入口主域名和自定义前缀，再填写优选 CNAME 或多个 IP。')], origins: [L('回源预设'), L('网站内容从哪里获取：保存可复用的回源域名，如 dns.xxx.com、cn.xxx.com。')], tokens: [L('公开 API'), L('使用有权限范围的 API Key 集成外部程序。')], settings: [L('系统设置'), L('管理面板访问地址、默认配置与登录密码。')]};
    function renderBreadcrumb(name, zone = null) {
        const inZone = name === 'domains' && Boolean(zone);
        $('#breadcrumb-domains').hidden = !inZone;
        $('#breadcrumb-zone-separator').hidden = !inZone;
        $('#breadcrumb-title').textContent = inZone ? zone.name : titles[name][0];
    }
    const labels = {queued: L('排队中'), waiting: L('等待验证 / 重试'), active: L('接入完成'), completed: L('已完成'), failed: L('执行失败'), needs_attention: L('待处理'), paused: L('已暂停'), rolled_back: L('已回滚'), rollback_failed: L('回滚失败'), cleanup_pending: L('清理待完成'), pending: L('等待中'), precheck: L('预检'), hostname: L('创建主机名'), routing: L('配置入口'), diagnose: L('访问检查'), cleanup: L('清理 TXT'), rollback: L('回滚'), cancelled: L('已取消'),changing:L('配置切换中'),change_precheck:L('切换预检'),change_origin:L('切换回源'),change_routing:L('切换入口'),change_diagnose:L('检查新配置'),change_restore:L('恢复本次变更'),applying:L('应用中'),applied:L('已生效'),restoring:L('恢复中'),removing:L('移除中'),remove:L('恢复解析并移除'),unmanaged:L('已移除管理')};
    labels.moved=L('已移出接入区（moved）');
    labels.change_pending=L('切换待处理');
    labels.abandoned=L('已放弃');
    const badge = state => `<span class="badge ${escapeHtml(state)}">${escapeHtml(labels[state] ?? state)}</span>`;
    const domainBadge=(domain,zoneRow=false)=>{
        if(domain.pending_change_id)return badge('change_pending');
        if(zoneRow&&domain.status==='active'&&domain.dns_mode!=='preferred')return L('<span class="badge active">DNS 已保存</span>');
        return badge(domain.status);
    };
    titles.inventory=[L('导入已有 SaaS'),L('首次读取、纳管已有配置时使用；日常新增、编辑和模式切换在域名管理中完成。')];
    Object.assign(labels,{inspect:L('只读检查已有配置'),not_managed:L('原有验证记录保留')});
    const inventoryPhase={pending:L('待读取'),reading:L('读取中'),completed:L('已读取'),failed:L('读取失败'),retry:L('等待重试'),not_configured:L('未配置（普通 DNS 不受影响）')};
    const inventoryCloudStatus={moved:labels.moved,active:L('正常'),pending:L('待验证'),pending_validation:L('待验证'),initializing:L('初始化中'),pending_issuance:L('签发中'),pending_deployment:L('部署中'),active_redeploying:L('重新部署中')};
    Object.assign(inventoryCloudStatus,{expired:L('证书已过期'),validation_timed_out:L('验证已超时')});
    Object.assign(labels,{expired:inventoryCloudStatus.expired,validation_timed_out:inventoryCloudStatus.validation_timed_out,
        refresh_ssl:L('重新发起证书验证'),verify_ssl:L('等待证书验证')});
    function validationReason(reason){
        return reason==='validation_timed_out'?L('TXT 验证超时'):L('证书已过期');
    }
    function renderInventoryState(data){
        inventoryState=data;const run=data.run,reading=run&&run.state!=='completed';
        $('#inventory-recheck').hidden=!run?.recheck_count;
        if(run?.recheck_count)$('#inventory-recheck').textContent=L.tpl`本次未找到 ${run.recheck_count} 条历史主机名，重新核验云端资源`;
        const issues=(run?.cursor?.sync_errors?.length??0)+(data.zones??[]).reduce((count,zone)=>count+Object.keys(zone.errors).length,0);
        $('#inventory-start').disabled=inventoryBusy;$('#inventory-resume').hidden=!reading||inventoryBusy;$('#inventory-pause').hidden=!inventoryBusy;
        $('#inventory-source').textContent=run?L.tpl`${run.source==='demo'?L('本地演示数据（未连接 Cloudflare）'):'Cloudflare API'} · 批次 #${run.id} · ${run.created_at} UTC`:'';
        $('#inventory-progress').textContent=!run?L('尚未读取。添加账号并同步主域名后，会自动读取已有 SaaS。'):(run.state==='completed'?(issues?L.tpl`读取结束，已关联 ${run.total} 条；有 ${issues} 处读取问题，结果可能不完整，请展开查看。`:L.tpl`读取完成，已关联 ${run.total} 条 SaaS 主机名。`):(run.state==='linking'?L.tpl`正在关联 DNS 与回源，已处理 ${run.cursor.link} 条。`:L.tpl`${inventoryBusy?L('正在读取'):L('读取已暂停')}：主域名 ${Math.min(run.cursor.zone+1,data.zones.length)} / ${data.zones.length}，${{dns:L('DNS 记录'),fallback:L('默认回源'),hosts:L('SaaS 域名')}[run.cursor.phase]}，第 ${run.cursor.page} 页。`));
        $('#inventory-zones').innerHTML=(run?.cursor?.sync_errors??[]).map(error=>`<p class="inventory-warning">${escapeHtml(L.message(error))}</p>`).join('')+(data.zones??[]).map(zone=>`<div class="inventory-zone"><strong>${escapeHtml(zone.zone_name)}</strong><span>${escapeHtml(zone.account_name)} · DNS ${escapeHtml(inventoryPhase[zone.dns_status]??zone.dns_status)}（${zone.dns_count}）${Number(zone.read_saas)?L.tpl` · SaaS ${escapeHtml(inventoryPhase[zone.hostnames_status]??zone.hostnames_status)}（${zone.hostname_count}） · 默认回源 ${escapeHtml(inventoryPhase[zone.fallback_status]??zone.fallback_status)}`:L(' · 仅关联 DNS')}</span>${Object.values(zone.errors).map(error=>`<small class="inventory-warning">${escapeHtml(L.message(error))}</small>`).join('')}</div>`).join('');
    }
    async function loadInventoryItems(){
        if(!inventoryState?.run){inventoryItems=[];inventoryTotal=0;renderInventoryItems();return;}
        const sequence=++inventoryItemsSeq,run=inventoryState.run.id;
        // Old rows must not be selectable while another page or filter loads.
        inventoryItems=[];$('#inventory-rows').replaceChildren();updateInventorySelection();
        const data=await api(`/api/admin/saas-inventory/${run}/items?page=${inventoryPage}&per_page=20&search=${encodeURIComponent(inventorySearch)}`);
        if(sequence!==inventoryItemsSeq||run!==inventoryState?.run?.id)return;
        inventoryItems=data.items;inventoryTotal=data.total;renderInventoryItems();
    }
    function renderInventoryItems(){
        const names={confirmed:L('已关联'),pending:L('待确认'),blocked:L('需处理')};
        $('#inventory-rows').innerHTML=inventoryItems.map(item=>{
            const selectable=!item.managed&&item.confidence!=='blocked'&&inventoryState?.run?.state==='completed';
            if(!selectable)inventorySelection.delete(item.key);
            else if(inventorySelection.has(item.key))inventorySelection.set(item.key,item);
            const reasons=item.managed?[]:[...item.blockers,...item.reasons,...item.routes.flatMap(route=>[...route.reasons,...route.blockers])];
            const chains=[...new Set(item.routes.map(route=>route.chain.join(' → ')))],routes=item.routes.filter(route=>!route.blockers.length);
            const choices=!item.managed&&routes.length>1?L.tpl`<small>候选：${routes.map(route=>escapeHtml(route.account_name)+(route.entry_account_name?' / '+escapeHtml(route.entry_account_name):'')).join('；')}</small>`:'';
            return L.tpl`<tr><td><input type="checkbox" aria-label="选择纳管 ${escapeHtml(item.hostname)}" data-inventory-key="${item.key}" ${inventorySelection.has(item.key)?'checked':''} ${selectable?'':'disabled'}></td><td><strong>${escapeHtml(item.hostname)}</strong><small>${escapeHtml(item.account_name)} · ${escapeHtml(item.zone_name)}</small><small>CF 主机名：${escapeHtml(inventoryCloudStatus[item.remote.status]??item.remote.status)} · 证书：${escapeHtml(item.remote.ssl.retry_reason?validationReason(item.remote.ssl.retry_reason):item.remote.ssl.status==='active'?L('有效'):(inventoryCloudStatus[item.remote.ssl.status]??item.remote.ssl.status))}</small></td><td>${chains.map(chain=>`<span class="inventory-chain">${escapeHtml(chain)}</span>`).join('')||L('DNS 未关联')}${choices}</td><td>${item.origin?`<strong>${escapeHtml(item.origin.hostname)}</strong><small>${item.origin.targets.map(escapeHtml).join(' / ')}</small>`:L('回源未确认')}</td><td><span class="badge ${item.managed?'active':item.confidence==='confirmed'?'completed':'needs_attention'}">${item.managed?L('已纳管'):names[item.confidence]}</span>${[...new Set(reasons)].map(reason=>`<small>${escapeHtml(L.message(reason))}</small>`).join('')}</td></tr>`;
        }).join('');
        $('#inventory-empty').hidden=inventoryItems.length>0;$('#inventory-empty').textContent=inventoryState?.run?.state==='completed'?L('没有匹配的已有 SaaS 域名，可展开读取结果查看权限或服务配置问题。'):L('读取完成后显示已有 SaaS；每次最多选择 20 条纳管。');
        $('#inventory-page').textContent=L.tpl`第 ${inventoryPage} 页 · 共 ${inventoryTotal} 条`;$('#inventory-prev').disabled=inventoryPage<=1;$('#inventory-next').disabled=inventoryPage*20>=inventoryTotal;
        updateInventorySelection();
    }
    function updateInventorySelection(){
        $('#inventory-adopt').disabled=!inventorySelection.size||inventoryBusy;$('#inventory-adopt').textContent=L.tpl`预览纳管选中项（${inventorySelection.size} / 20）`;
        const page=$('#inventory-select-page'),toggle=$('#inventory-toggle-page');
        const enabled=$$('[data-inventory-key]:enabled');
        const count=enabled.filter(input=>input.checked).length;
        page.checked=count>0&&count===enabled.length;
        page.indeterminate=count>0&&!page.checked;
        page.disabled=toggle.disabled=inventoryBusy||!enabled.length;
        toggle.textContent=page.checked?L('取消本页全选'):L('全选本页');
        $('#inventory-clear').hidden=inventorySelection.size<=count;
    }
    function selectInventoryItems(inputs,checked){
        if(inventoryBusy)return;
        let limited=false;
        for(const input of inputs){
            const key=input.dataset.inventoryKey;
            const item=inventoryItems.find(row=>row.key===key);
            if(!item||input.disabled)continue;
            if(checked&&!inventorySelection.has(key)&&inventorySelection.size>=20){
                limited=true;input.checked=false;continue;
            }
            input.checked=checked;
            if(checked)inventorySelection.set(key,item);
            else inventorySelection.delete(key);
        }
        updateInventorySelection();
        if(limited)toast(L('每次最多选择 20 条纳管'),true);
    }
    const inventoryPath='/api/admin/saas-inventory';
    const reconnectDelays=[1000,2000,4000];
    const inventoryScope=document.body.dataset.accountScope;
    let inventoryWake=null, inventoryRunId=null;

    // Store only a pointer in this tab's history entry. The server owns the cursor and deadline.
    function rememberInventory(id=null,active=false,attempts=0){
        inventoryRunId=id;
        const state={...history.state};
        if(id&&currentPage==='inventory')state.inventory={scope:inventoryScope,id,active,attempts};
        else if(state.inventory)delete state.inventory;
        else return;
        try{history.replaceState(state,'');}catch{ /* Reload recovery is optional. */ }
    }
    function savedInventory(){
        const saved=history.state?.inventory;
        if(!saved||location.hash||saved.scope!==inventoryScope||!Number.isSafeInteger(saved.id)||saved.id<1||
            typeof saved.active!=='boolean'||!Number.isInteger(saved.attempts)||saved.attempts<0||saved.attempts>reconnectDelays.length)return null;
        return saved;
    }
    function pauseInventory(){
        inventoryPause=true;
        inventoryWake?.();
        if(inventoryBusy)$('#inventory-progress').textContent=L('正在保存本页读取结果，随后暂停…');
    }
    async function inventoryWait(ms,attempt=0){
        const until=performance.now()+ms;
        while(!inventoryPause&&currentPage==='inventory'){
            const remaining=until-performance.now();
            if(remaining<=0)return;
            const seconds=Math.ceil(remaining/1000);
            $('#inventory-progress').textContent=attempt
                ? L.tpl`连接中断，${seconds} 秒后重连（${attempt} / ${reconnectDelays.length}）。`
                : L.tpl`Cloudflare 读取需等待 ${seconds} 秒，随后自动重试。`;
            await new Promise(resolve=>{
                const timer=setTimeout(resolve,Math.min(1000,Math.ceil(remaining)));
                inventoryWake=()=>{clearTimeout(timer);resolve();};
            });
            inventoryWake=null;
        }
    }
    async function loadInventory(){
        if(inventoryBusy)return;
        const revision=++inventoryRevision,data=await api(inventoryPath);
        if(revision!==inventoryRevision||currentPage!=='inventory')return;
        if(data.run?.id!==inventoryState?.run?.id)inventorySelection.clear();
        rememberInventory(data.run&&data.run.state!=='completed'?data.run.id:null);
        renderInventoryState(data);
        await loadInventoryItems();
    }
    async function resumeInventory(id=inventoryRunId,active=true,attempts=0){
        if(!id||inventoryBusy||currentPage!=='inventory')return;
        inventoryRevision++;
        inventoryBusy=true;
        inventoryPause=false;
        rememberInventory(id,active,attempts);
        renderInventoryState(inventoryState??{run:null});
        updateInventorySelection();
        const path=inventoryPath+'/'+id;
        let readStatus=true,notice='',finished=false;
        try{
            while(!inventoryPause&&currentPage==='inventory'){
                try{
                    // Always recheck this exact batch on resume and after an uncertain POST.
                    const signal=globalThis.AbortSignal?.timeout?.(35000);
                    const data=readStatus
                        ? await api(path,'GET',undefined,{},signal)
                        : await api(path+'/step','POST',{expected_steps:inventoryState.run.steps},{},signal);
                    if(data.run?.id!==id)throw new Error(L('扫描批次不匹配，请重新读取。'));
                    if(!readStatus&&attempts){
                        attempts=0;
                        if(!inventoryPause)rememberInventory(id,active);
                    }
                    renderInventoryState(data);
                    if(data.run.state==='completed'){
                        await loadInventoryItems();
                        finished=true;
                        break;
                    }
                    if(!active||inventoryPause)break;
                    readStatus=false;
                    await inventoryWait(data.run.retry_after_ms??(data.run.retry_after??0)*1000);
                }catch(error){
                    if(inventoryPause||currentPage!=='inventory')break;
                    const temporary=[0,408,500,502,503,504].includes(error.status)||error.code==='inventory_busy';
                    if(!temporary){
                        if(error.status===404){finished=true;clearInventoryView();}
                        throw error;
                    }
                    if(!active||attempts===reconnectDelays.length){
                        notice=active?L('自动重连已达上限。请检查连接后点击「继续读取」。'):L('暂时无法获取进度，请稍后点击「继续读取」。');
                        break;
                    }
                    // A successful status GET alone must not reset a failing step's budget.
                    readStatus=true;
                    attempts++;
                    rememberInventory(id,true,attempts);
                    await inventoryWait(reconnectDelays[attempts-1],attempts);
                }
            }
        }finally{
            inventoryBusy=false;
            rememberInventory(finished||currentPage!=='inventory'?null:id);
            renderInventoryState(inventoryState??{run:null});
            updateInventorySelection();
            if(inventoryRunId){
                $('#inventory-resume').hidden=false;
                if(!inventoryState?.run||inventoryState.run.state==='linking')$('#inventory-progress').textContent=L('读取已暂停');
            }
            if(notice)$('#inventory-progress').textContent=notice;
        }
    }
    async function startInventory(accountIds=[]){
        if(inventoryBusy)throw new Error(L('已有批次正在读取，请等待或暂停后重新读取。'));
        inventoryBusy=true;page('inventory');rememberInventory();inventoryRevision++;inventoryItemsSeq++;inventoryPause=false;inventorySelection.clear();inventoryItems=[];inventoryTotal=0;inventoryPage=1;inventorySearch='';renderInventoryItems();$('#inventory-search').reset();$('#inventory-start').disabled=true;$('#inventory-resume').hidden=true;$('#inventory-pause').hidden=false;
        try{
            const syncErrors=[],accounts=config.accounts.filter(account=>Number(account.active));
            for(const account of accounts){if(inventoryPause)break;$('#inventory-progress').textContent=L.tpl`正在同步授权主域名：${account.name}`;try{await api(`/api/admin/accounts/${account.id}/sync`,'POST',{});}catch(error){syncErrors.push(Array.from(account.name+'：'+error.message).slice(0,512).join(''));}}
            await loadConfig();const state=await api('/api/admin/saas-inventory','POST',{account_ids:accountIds,sync_errors:syncErrors},{'Idempotency-Key':crypto.randomUUID()});rememberInventory(state.run.id,!inventoryPause);renderInventoryState(state);inventoryItems=[];inventoryTotal=0;renderInventoryItems();
        }finally{inventoryBusy=false;if(inventoryState)renderInventoryState(inventoryState);else{$('#inventory-start').disabled=false;$('#inventory-pause').hidden=true;}}
        if(!inventoryPause&&currentPage==='inventory')await resumeInventory();
    }
    $('#inventory-start').addEventListener('click',()=>busy(null,()=>startInventory()));$('#inventory-resume').addEventListener('click',()=>busy(null,resumeInventory));
    $('#inventory-pause').addEventListener('click',()=>{
        pauseInventory();
        rememberInventory(inventoryRunId);
    });
    $('#inventory-search').addEventListener('submit',event=>{event.preventDefault();inventorySearch=fields(event.currentTarget).search;inventoryPage=1;inventorySelection.clear();busy(null,loadInventoryItems);});
    $('#inventory-prev').addEventListener('click',()=>{if(inventoryPage>1){inventoryPage--;busy(null,loadInventoryItems);}});$('#inventory-next').addEventListener('click',()=>{if(inventoryPage*20<inventoryTotal){inventoryPage++;busy(null,loadInventoryItems);}});
    $('#inventory-rows').addEventListener('change',event=>{
        if(event.target.matches('[data-inventory-key]'))selectInventoryItems([event.target],event.target.checked);
    });
    $('#inventory-select-page').addEventListener('change',event=>selectInventoryItems($$('[data-inventory-key]:enabled'),event.currentTarget.checked));
    $('#inventory-toggle-page').addEventListener('click',()=>selectInventoryItems($$('[data-inventory-key]:enabled'),!$('#inventory-select-page').checked));
    $('#inventory-clear').addEventListener('click',()=>{
        inventorySelection.clear();selectInventoryItems($$('[data-inventory-key]:enabled'),false);
    });

    function updateAdoptionSelection(){
        const inputs=$$('[data-adoption-confirm]:enabled'),count=inputs.filter(input=>input.checked).length;
        const toggle=$('#inventory-toggle-confirm');
        toggle.disabled=adoptionBusy||!inputs.length;
        toggle.textContent=inputs.length&&count===inputs.length?L('取消全选'):L('全选优选确认项');
        $('#inventory-confirm-count').textContent=inputs.length?L.tpl`已确认 ${count} / ${inputs.length} 项`:L('当前没有需要手动确认的优选项');
    }
    function adoptionInvalidate(){
        if(adoptionBusy)return;
        if(adoptionContext)adoptionContext.ready=[];
        for(const text of $$('[data-adoption-key]:not([data-adopted]) [data-adoption-status]'))text.textContent='';
        $('#inventory-commit').disabled=true;
        $('#inventory-adopt-result').textContent=L('核对信息后，先检查纳管计划。');
        updateAdoptionSelection();
    }
    $('#inventory-toggle-confirm').addEventListener('click',()=>{
        const inputs=$$('[data-adoption-confirm]:enabled');
        const checked=inputs.some(input=>!input.checked);
        for(const input of inputs)input.checked=checked;
        adoptionInvalidate();
    });
    function adoptionRoute(card){
        const item=inventorySelection.get(card.dataset.adoptionKey),route=item.routes.find(route=>route.id===$('[data-adoption-route]',card).value);
        $('[data-adoption-chain]',card).textContent=route?route.chain.join(' → '):L('请选择 DNS 关联方案');
        const confirm=$('[data-adoption-confirm]',card);confirm.required=Boolean(route&&!route.known);confirm.disabled=!route||route.known;confirm.checked=Boolean(route?.known);confirm.closest('label').hidden=Boolean(route?.known);
    }
    $('#inventory-adopt').addEventListener('click',()=>{
        adoptionContext={run:inventoryState.run.id,ready:[]};$('#inventory-adopt-plans').innerHTML=[...inventorySelection.values()].map(item=>{
            const routes=item.routes.filter(route=>!route.blockers.length);
            return L.tpl`<section class="inventory-plan" data-adoption-key="${item.key}"><h3>${escapeHtml(item.hostname)}</h3><p class="hint">回源：${escapeHtml(item.origin.hostname)} → ${item.origin.targets.map(escapeHtml).join(' / ')}</p><div class="form-grid"><label>DNS 关联方案<select data-adoption-route required>${routes.length>1?L('<option value="">请选择所属账号</option>'):''}${routes.map(route=>`<option value="${escapeHtml(route.id)}">${escapeHtml(route.account_name)} · ${escapeHtml(route.zone_name)}${route.entry_zone_ref?' · '+escapeHtml(route.entry_account_name)+' / '+escapeHtml(route.entry.hostname):''}</option>`).join('')}</select></label><label ${item.profile.cname_candidates.length?'':'hidden'}>标准 SaaS CNAME<select data-adoption-standard ${item.profile.cname_candidates.length?'required':'disabled'}>${item.profile.cname_target?'':L('<option value="">请选择服务入口</option>')}${item.profile.cname_candidates.map(name=>`<option value="${escapeHtml(name)}" ${name===item.profile.cname_target?'selected':''}>${escapeHtml(name)}</option>`).join('')}</select></label></div><p class="inventory-chain" data-adoption-chain></p><label class="checkbox"><input type="checkbox" data-adoption-confirm>确认当前解析用于优选（此项不代表测速结果）</label><p class="hint" data-adoption-status></p></section>`;
        }).join('');
        for(const card of $$('[data-adoption-key]'))adoptionRoute(card);
        $('#inventory-preview').disabled=false;adoptionInvalidate();$('#inventory-adopt-dialog').showModal();
    });
    $('#inventory-adopt-fields').addEventListener('change',event=>{if(event.target.matches('[data-adoption-route]'))adoptionRoute(event.target.closest('[data-adoption-key]'));adoptionInvalidate();});
    function setAdoptionBusy(value){
        adoptionBusy=value;$('#inventory-adopt-fields').disabled=value;
        for(const button of $$('button',$('#inventory-adopt-dialog')))button.disabled=value;
        $('#inventory-commit').disabled=value||!adoptionContext?.ready.length;
        if(!value){
            $('#inventory-preview').disabled=!$('[data-adoption-key]:not([data-adopted])');
            updateAdoptionSelection();
        }
    }
    $('#inventory-adopt-dialog').addEventListener('cancel',event=>{if(adoptionBusy)event.preventDefault();});
    $('#inventory-preview').addEventListener('click',async()=>{
        if(adoptionBusy||!adoptionContext)return;adoptionContext.ready=[];setAdoptionBusy(true);let failed=0;
        try{for(const card of $$('[data-adoption-key]:not([data-adopted])')){
            const request={key:card.dataset.adoptionKey,route_id:$('[data-adoption-route]',card).value,cname_target:$('[data-adoption-standard]',card).value,confirm_preferred:$('[data-adoption-confirm]',card).checked};
            try{
                const result=await api(`/api/admin/saas-inventory/${adoptionContext.run}/adopt`,'POST',{...request,preview:true});
                adoptionContext.ready.push({request,key:crypto.randomUUID(),card});
                $('[data-adoption-status]',card).textContent=result.validation_retry
                    ?L.tpl`${validationReason(result.validation_retry)}。确认后复用原主机名重试验证，按需写入临时 TXT。保留 ${result.chain.join(' → ')}。`
                    :result.reused?L('检查通过，复用已有相同配置。'):L.tpl`检查通过：${result.chain.join(' → ')}；纳管后只读检查。`;
            }
            catch(error){failed++;$('[data-adoption-status]',card).textContent=error.message;}
        }$('#inventory-adopt-result').textContent=L.tpl`检查完成：${adoptionContext.ready.length} 条可纳管，${failed} 条需处理。确认仅提交检查通过的条目。`;}
        finally{setAdoptionBusy(false);}
    });
    $('#inventory-commit').addEventListener('click',async()=>{
        if(adoptionBusy||!adoptionContext?.ready.length)return;setAdoptionBusy(true);const retry=[];let saved=0;
        try{for(const item of adoptionContext.ready){
            try{
                const result=await api(`/api/admin/saas-inventory/${adoptionContext.run}/adopt`,'POST',{...item.request,preview:false},{'Idempotency-Key':item.key});
                $('[data-adoption-status]',item.card).textContent=result.validation_retry
                    ?L.tpl`已纳管，任务 #${result.job_id} 将重新验证原证书并检查 HTTPS。`
                    :result.reused?L('已复用原有管理记录。'):L.tpl`已纳管，任务 #${result.job_id} 将只读检查现有配置与 HTTPS。`;
                item.card.dataset.adopted='true';
                for(const field of $$('input,select',item.card))field.disabled=true;
                inventorySelection.delete(item.request.key);saved++;
            }catch(error){$('[data-adoption-status]',item.card).textContent=error.message;retry.push(item);}
        }
            adoptionContext.ready=retry;$('#inventory-adopt-result').textContent=L.tpl`已完成 ${saved} 条，${retry.length} 条待处理。重试提交沿用原请求编号。`;await loadConfig();await loadInventoryItems();
        }finally{setAdoptionBusy(false);}
    });
    Object.assign(labels,{not_required:L('不需要'),withdrawn:L('未接入'),change_provision:L('准备 SaaS 主机名'),change_validation:L('验证 SaaS 主机名与证书')});
    const dnsModeNames={dns_only:L('关云 · 仅 DNS'),proxied:L('开小黄云'),preferred:L('优选')};
    const modeIcon=mode=>mode==='preferred'?'<svg class="mode-icon" viewBox="0 0 20 20" aria-hidden="true"><path d="m11 2-7 9h5l-1 7 8-10h-5l1-6Z"/></svg>':'<svg class="mode-icon" viewBox="0 0 20 20" aria-hidden="true"><path d="M5 15a4 4 0 0 1-.5-8 5.5 5.5 0 0 1 10.4-1.2A4.6 4.6 0 0 1 15 15H5Z"/></svg>';
    function recordModeLabel(item){
        if(item.pending_change_id)return L.tpl`上次生效模式 · ${dnsModeNames[item.dns_mode]}`;
        if(item.dns_mode==='preferred')return item.entry_name;
        return item.dns_mode==='proxied'?L('Cloudflare 代理 · TTL 自动'):L('直连源站 · 仅 DNS');
    }
    function modeButtons(item){return L.tpl`<div class="dns-mode-switch compact" role="group" aria-label="${escapeHtml(item.hostname)} DNS 模式">${Object.entries(dnsModeNames).map(([mode,name])=>`<button type="button" class="${mode===item.dns_mode?'selected':''}" aria-label="${name}" aria-pressed="${mode===item.dns_mode}" data-record-mode="${mode}" data-record-id="${item.id}" data-record-version="${item.config_version}" ${item.status!=='active'||mode===item.dns_mode||mode!=='preferred'&&!item.applied_config.origin.source_ip&&!item.applied_config.origin.source_hostname?'disabled':''} title="${mode!=='preferred'&&!item.applied_config.origin.source_ip&&!item.applied_config.origin.source_hostname?L('请编辑记录，填写回源 IP 或 CNAME'):name}">${modeIcon(mode)}<span>${{dns_only:L('关云'),proxied:L('开云'),preferred:L('优选')}[mode]}</span></button>`).join('')}</div>`;}
    $$('[data-dns-mode]').forEach(button=>{const mode=button.dataset.dnsMode;button.innerHTML=modeIcon(mode)+`<span>${dnsModeNames[mode]}</span>`;button.setAttribute('aria-label',dnsModeNames[mode]);});
    const empty = L('<p class="muted">暂无配置，添加后可在接入时选择。</p>');
    function options(select, items, value = 'id', text = 'name') {
        const previous = select.value;
        select.innerHTML = L('<option value="">请选择</option>') + items.map(item => `<option value="${escapeHtml(item[value])}">${escapeHtml(item[text])}</option>`).join('');
        if (items.some(item => String(item[value]) === previous)) select.value = previous;
        else if (items.length) select.value = items[0][value];
    }
    function linkedOptions() {
        options($('#profile-zone'), config.zones.filter(zone => String(zone.account_id) === $('#profile-account').value), 'cf_id');
        options($('#domain-origin'), config.origins.filter(origin => String(origin.profile_id) === $('#domain-profile').value));
    }
    function entryHostname(){
        const zone=config.zones.find(item=>String(item.id)===$('#entry-zone').value),name=$('#entry-record').value.trim().toLowerCase().replace(/\.$/,'');
        if(!zone||!name)return '';
        return name===zone.name||name.endsWith('.'+zone.name)?name:name+'.'+zone.name;
    }
    function entryPreview(){
        const enabled=$('#entry-use-alias').checked;
        $('#entry-kind option[value="standard"]').disabled=enabled;
        if(enabled&&$('#entry-kind').value==='standard')$('#entry-kind').value='auto';
        $('#entry-alias-fields').hidden=!enabled;
        for(const input of [$('#entry-zone'),$('#entry-record')]){input.disabled=!enabled;input.required=enabled;}
        const target=$('[name="targets"]',$('form[data-resource="entries"]')).value.trim().split(/[\s,]+/).filter(Boolean).join(' / ');
        $('#entry-alias-preview').textContent=`${entryHostname()||L('自定义入口 xxx.aaa.com')} → ${target||L('优选 CNAME 或 IP 组')}`;
    }
    $('#entry-zone').addEventListener('change',entryPreview);$('#entry-record').addEventListener('input',entryPreview);
    $('#entry-use-alias').addEventListener('change',entryPreview);
    $('[name="targets"]',$('form[data-resource="entries"]')).addEventListener('input',entryPreview);
    let discoveryRevision = 0;
    async function readSaas() {
        const form=$('form[data-resource="profiles"]'),account=$('#profile-account').value,zone=$('#profile-zone').value;
        const revision=++discoveryRevision;
        $('#profile-candidate-label').hidden=true;$('#profile-candidates').required=false;
        if(!form.dataset.editId){for(const name of ['cname_target','fallback_origin'])$(`[name="${name}"]`,form).value='';const selected=config.zones.find(item=>String(item.account_id)===account&&item.cf_id===zone);$('[name="name"]',form).value=selected?selected.name+' SaaS':'';}
        if(!account||!zone)return;
        $('#profile-discover').disabled=true;$('#profile-discovery-status').textContent=L('正在从 CF 读取…');
        try {
            const data=await api(`/api/admin/accounts/${account}/saas-discovery?zone_id=${encodeURIComponent(zone)}`);
            if(revision!==discoveryRevision)return;
            if(!form.dataset.editId){const existing=config.profiles.find(profile=>String(profile.account_id)===account&&profile.zone_id===zone);$('[name="name"]',form).value=existing?.name??data.name;}
            $('[name="fallback_origin"]',form).value=data.fallback_origin;
            $('[name="cname_target"]',form).value=data.cname_target??'';
            const choices=$('#profile-candidates');choices.innerHTML=L('<option value="">请选择一个接入域名</option>')+data.cname_candidates.map(name=>`<option value="${escapeHtml(name)}">${escapeHtml(name)}</option>`).join('');
            choices.value=data.cname_target??'';choices.required=data.cname_candidates.length>1;
            $('#profile-candidate-label').hidden=data.cname_candidates.length<2;
            $('#profile-manual').open=data.cname_candidates.length===0;
            $('#profile-discovery-status').textContent=(data.source==='demo'?L('已读取本地演示配置（未连接 CF）。'):L.tpl`已读取 CF 默认回源：${data.fallback_origin}（${data.fallback_status}）。`)+(data.cname_target?L('接入域名已自动填好，直接保存即可。'):(data.cname_candidates.length?L('找到多个接入域名，请选一个后保存。'):L('未找到标准 CNAME。默认回源生效后，可直接选择优选目标接入。')));
        }catch(error){if(revision===discoveryRevision){$('#profile-discovery-status').textContent=error.message;$('#profile-manual').open=true;}}
        finally{if(revision===discoveryRevision)$('#profile-discover').disabled=false;}
    }
    function fillCheck(form, check) {
        $('[name="check_path"]', form).value = check?.path ?? '/';
        $('[name="check_statuses"]', form).value = (check?.statuses ?? [200,201,202,204,301,302,303,307,308]).join(',');
        const keyword = $('[name="check_keyword"]', form);
        keyword.value = check?.keyword ?? '';
        let timeout = $('[name="check_timeout"]',form);
        if(!timeout){
            const label = document.createElement('label');
            label.textContent = L('HTTPS 超时（秒）');
            timeout = document.createElement('input');
            Object.assign(timeout,{name:'check_timeout',type:'number',min:'3',max:'30',required:true,defaultValue:'12'});
            label.append(timeout);
            keyword.closest('label').after(label);
        }
        timeout.value = check?.timeout_seconds ?? 12;
    }
    function loadDefaultsForm() {
        options($('#default-profile'),config.profiles.filter(r=>Number(r.active)));
        options($('#default-account'),config.accounts.filter(r=>Number(r.active)));
        options($('#default-entry'),config.entries.filter(r=>Number(r.active)));
        $('#default-profile').value = config.defaults.profile_id ?? '';
        options($('#default-origin'),config.origins.filter(r=>Number(r.active)&&String(r.profile_id)===$('#default-profile').value));
        $('#default-account').value=config.defaults.dns_account_id ?? '';
        $('#default-entry').value=config.defaults.entry_id ?? '';
        $('#default-origin').value=config.defaults.origin_id ?? '';
        fillCheck($('#defaults-form'),config.defaults.check);
    }
    function accountAuthFields() {
        const form=$('form[data-resource="accounts"]');const global=$('#account-auth-type').value==='global_key';
        const keep=Boolean(form.dataset.editId)&&form.dataset.previousAuth===$('#account-auth-type').value;
        $('#account-token-label').hidden=global;$('#account-token-help').hidden=global;
        $('#account-email-label').hidden=!global;$('#account-key-label').hidden=!global;$('#account-key-help').hidden=!global;
        const token=$('[name="token"]',form),email=$('[name="email"]',form),key=$('[name="global_key"]',form);
        token.disabled=global;token.required=!global&&!keep;email.disabled=!global;email.required=global;key.disabled=!global;key.required=global&&!keep;
        token.placeholder=keep?L('留空保留现有 Token，填写后轮换'):'';key.placeholder=keep?L('留空保留现有密钥，填写后轮换'):'';
        $('button.primary',form).textContent=form.dataset.editId?L('保存修改'):(global?L('保存并连接账号'):L('保存并同步 Zone'));
    }
    $('#account-auth-type').addEventListener('change',()=>{const form=$('form[data-resource="accounts"]');$('[name="token"]',form).value='';$('[name="global_key"]',form).value='';accountAuthFields();});
    function clearInventoryView(){
        rememberInventory();
        inventoryRevision++;inventoryItemsSeq++;inventorySelection.clear();adoptionContext=null;
        inventoryItems=[];inventoryTotal=0;inventoryPage=1;inventorySearch='';
        $('#inventory-search').reset();renderInventoryState({run:null});renderInventoryItems();
    }
    const cleanupDialog=$('#account-cleanup-dialog');
    const cleanupStatus=$('#account-cleanup-status'),cleanupSummary=$('#account-cleanup-summary');
    const cleanupList=$('#account-cleanup-list'),cleanupConfirm=$('#confirm-account-cleanup');
    const cleanupRetry=$('#retry-account-cleanup'),cleanupCancel=$('#cancel-account-cleanup'),cleanupWarning=$('#account-cleanup-warning');
    let cleanupToken=null,cleanupSaving=false,cleanupRevision=0;
    const cleanupScope=$('#cleanup-scope'),cleanupDays=$('#cleanup-days');
    const cleanupNames={invalid_entries:L('失效优选入口'),recheck_receipts:L('已归档入口的核验凭据'),origins:L('闲置自动回源'),entries:L('闲置入口前缀'),zones:L('不可用主域名'),dns_records:L('DNS 记录'),
        runs:L('旧扫描批次'),operations:L('已完成任务详情'),responses:L('请求缓存')};
    const cleanupNotes={accounts:L('只清理已删除账号的本地数据。保留正常账号、停用账号和审计日志，不修改 Cloudflare 解析。'),
        resources:L('归档有删除凭据的闲置入口，清理闲置回源、入口前缀、失效快照和已无引用的核验凭据。保留历史快照和审计日志，不修改云端 DNS。'),
        zones:L('只隐藏无引用的不可用主域名并移除其 DNS 快照。恢复授权后可重新同步。'),
        history:L('保留各主域名最新扫描、失败任务和防重复执行凭据。只移除过期详情。')};
    function resetCleanupPreview(message){
        cleanupToken=null;
        cleanupStatus.textContent=message;
        cleanupSummary.hidden=true;
        cleanupWarning.hidden=true;
        cleanupConfirm.hidden=true;
        cleanupConfirm.disabled=true;
        cleanupList.replaceChildren();
    }
    function renderCleanup(plan,done=false){
        const t=plan.totals,canClean=!done&&Boolean(plan.preview_token);
        const local=plan.scope&&plan.scope!=='accounts';
        cleanupStatus.textContent=done?L('清理完成，操作已记入审计日志。')
            :canClean?L('请核对以下清理范围'):L('没有可清理的历史残留。');
        cleanupSummary.replaceChildren();
        cleanupSummary.hidden=!done&&!canClean;
        const stats=local?Object.entries(t).map(([key,value])=>[cleanupNames[key],value]):[[L('已删除账号'),t.accounts],[L('主域名'),t.zones],[L('DNS 记录'),t.dns_records],
            [L('已结束的 DNS 任务'),t.dns_operations],[L('SaaS 读取条目'),t.inventory_items],[L('请求缓存'),t.cached_responses]];
        for(const [label,value] of stats){
            const stat=document.createElement('div'),number=document.createElement('strong'),name=document.createElement('span');
            number.textContent=value;name.textContent=label;stat.append(number,name);cleanupSummary.append(stat);
        }
        cleanupList.replaceChildren();
        const reasons={dns_sync_pending:L('DNS 同步未完成，相关清理已暂停，请重新同步全部 DNS'),deployed:L('已部署入口的解析缺失或变化，请手动核实'),cloud_resources:L('解除纳管后仍有云端资源或未核实的变更，已保留该入口'),no_receipt:L('没有匹配当前入口和版本的删除凭据，已保留'),active:L('账号状态异常'),in_use:L('仍被配置、域名或未结束的任务引用'),ambiguous:L('数据归属不明确')};
        for(const item of [...(plan.items??[]),...plan.skipped]){
            const row=document.createElement('div'),title=document.createElement('strong'),info=document.createElement('small');
            row.className='cleanup-account';
            title.textContent=item.name+(item.id?' · #'+item.id:'');
            row.append(title,info);
            if(item.reason){
                info.className='cleanup-skip';
                info.textContent=L.tpl`已跳过 · ${reasons[item.reason]}`;
            }else if(local){
                info.textContent=cleanupNames[item.kind]+' × '+item.count;
            }else{
                info.textContent=L.tpl`${item.zones} 个主域名 · ${item.dns_snapshots} 份快照 · ${item.dns_records} 条 DNS · ${item.dns_operations} 个任务 · ${item.inventory_items} 条 SaaS`;
                const detail=document.createElement('small');
                detail.textContent=L.tpl`删除时间 ${item.deleted_at} UTC`+(item.keep_placeholder?L(' · 归档记录仍需保留匿名账号编号'):'');
                row.append(detail);
            }
            cleanupList.append(row);
        }
        cleanupCancel.textContent=canClean?L('取消'):L('关闭');
        cleanupToken=canClean?plan.preview_token:null;
        cleanupConfirm.hidden=cleanupConfirm.disabled=!canClean;
        cleanupWarning.hidden=!canClean;
    }
    function cleanupError(error){
        resetCleanupPreview(error.message);
        cleanupRetry.hidden=false;cleanupCancel.textContent=L('关闭');
    }
    async function previewCleanup(){
        if(cleanupSaving)return;
        if(inventoryBusy||adoptionBusy){resetCleanupPreview(L('请等待当前读取或纳管结束后再预览。'));toast(L('请等待当前读取或纳管结束后再预览。'),true);return;}
        const scope=cleanupScope.value;
        $('#cleanup-days-label').hidden=scope!=='history';
        $('#cleanup-scope-note').textContent=cleanupNotes[scope];
        cleanupWarning.textContent=scope==='accounts'?L('清理后无法恢复，失败任务也将无法重试。预览 5 分钟内有效。'):L('清理后无法恢复。预览 5 分钟内有效。');
        const revision=++cleanupRevision;
        resetCleanupPreview(L('正在检查本地数据…'));
        cleanupScope.disabled=cleanupDays.disabled=true;
        cleanupRetry.hidden=true;
        cleanupCancel.textContent=L('取消');
        if(!cleanupDialog.open)cleanupDialog.showModal();
        try{
            const plan=await api('/api/admin/accounts/cleanup/preview','POST',{scope,days:Number(cleanupDays.value)});
            if(cleanupDialog.open&&revision===cleanupRevision)renderCleanup(plan);
        }catch(error){if(cleanupDialog.open&&revision===cleanupRevision)cleanupError(error);}
        finally{if(revision===cleanupRevision)cleanupScope.disabled=cleanupDays.disabled=false;}
    }
    const recheckPath='/api/admin/entries/recheck',recheckDialog=$('#recheck-dialog'),recheckDomain=$('#recheck-domain');
    const recheckPreview=$('#recheck-preview'),recheckConfirm=$('#recheck-confirm'),recheckStatus=$('#recheck-status');
    let recheckToken=null,recheckRevision=0,recheckSaving=false;
    function resetRecheck(){
        recheckToken=null;recheckConfirm.disabled=true;recheckStatus.textContent='';
        recheckPreview.disabled=!recheckDomain.value;
        return ++recheckRevision;
    }
    async function openRecheck(scan){
        recheckDomain.replaceChildren();recheckDomain.disabled=true;
        const revision=resetRecheck();
        recheckStatus.textContent=L('正在读取');
        recheckDialog.showModal();
        try{
            const {items}=await api(recheckPath+(scan?'?scan_id='+scan:''));
            if(revision!==recheckRevision)return;
            for(const row of items)recheckDomain.add(new Option(`${row.hostname} → ${row.entry_name} (#${row.entry_id}) · ${row.saas_zone}`,row.domain_id));
            recheckDomain.disabled=recheckPreview.disabled=!items.length;
            recheckStatus.textContent=items.length?L('请先同步业务域名的 DNS，再核验原主机名和同名资源。'):L('暂无可核验的历史引用。仍有解析、部署或未完成任务时会保留保护。');
        }catch(error){if(revision===recheckRevision)recheckStatus.textContent=L.message(error.message);}
    }
    $('#entry-recheck').addEventListener('click',()=>openRecheck());
    $('#inventory-recheck').addEventListener('click',()=>openRecheck(inventoryState?.run?.id));
    recheckDomain.addEventListener('change',resetRecheck);
    recheckDialog.addEventListener('close',resetRecheck);
    recheckDialog.addEventListener('cancel',event=>{if(recheckSaving)event.preventDefault();});
    recheckPreview.addEventListener('click',async()=>{
        if(!recheckDomain.value||recheckSaving)return;
        const revision=resetRecheck();
        recheckPreview.disabled=recheckDomain.disabled=true;
        recheckStatus.textContent=L('正在核验云端资源…');
        try{
            const p=await api(recheckPath+'/preview','POST',{domain_id:Number(recheckDomain.value)});
            if(revision!==recheckRevision)return;
            recheckStatus.textContent=(p.demo?L('本地演示数据（未连接 Cloudflare）')+' · ':'')+
                L.tpl`${p.hostname} 的原主机名（${p.saas_zone} / ${p.hostname_id}）、同名 SaaS 和业务 DNS（${p.dns_zone}）均未找到。确认时会再次核验，预览 5 分钟内有效。`;
            recheckToken=p.preview_token;recheckConfirm.disabled=!recheckToken;
        }catch(error){if(revision===recheckRevision)recheckStatus.textContent=L.message(error.message);}
        finally{if(revision===recheckRevision)recheckPreview.disabled=recheckDomain.disabled=false;}
    });
    recheckConfirm.addEventListener('click',async()=>{
        if(!recheckToken||recheckSaving)return;
        const token=recheckToken;
        resetRecheck();
        recheckSaving=recheckPreview.disabled=recheckDomain.disabled=true;
        for(const b of $$('[data-close]',recheckDialog))b.disabled=true;
        recheckStatus.textContent=L('正在核验云端资源…');
        try{
            await api(recheckPath+'/confirm','POST',{confirm:true,preview_token:token});
            recheckDialog.close();
            toast(L('已解除这条历史引用的保护。入口仍保留，可另行预览闲置资源。'));
            await loadConfig();
            if(currentPage==='inventory')await loadInventory();
        }catch(error){
            if(recheckDialog.open)recheckStatus.textContent=L.message(error.message);
            else toast(error.message,true);
        }finally{
            recheckSaving=recheckPreview.disabled=recheckDomain.disabled=false;
            for(const b of $$('[data-close]',recheckDialog))b.disabled=false;
        }
    });
    $('#preview-account-cleanup').addEventListener('click',()=>{cleanupScope.value='accounts';cleanupDays.value='30';previewCleanup();});
    $('#preview-entry-cleanup').addEventListener('click',()=>{cleanupScope.value='resources';cleanupDays.value='30';previewCleanup();});
    cleanupScope.addEventListener('change',previewCleanup);
    cleanupDays.addEventListener('change',previewCleanup);
    cleanupRetry.addEventListener('click',previewCleanup);
    cleanupDialog.addEventListener('close',()=>{cleanupToken=null;cleanupRevision++;cleanupList.replaceChildren();});
    cleanupDialog.addEventListener('cancel',event=>{if(cleanupSaving)event.preventDefault();});
    cleanupConfirm.addEventListener('click',async()=>{
        if(!cleanupToken||cleanupSaving)return;
        const token=cleanupToken;
        cleanupToken=null;cleanupSaving=true;cleanupConfirm.disabled=true;
        cleanupScope.disabled=cleanupDays.disabled=true;
        for(const button of $$('[data-close]',cleanupDialog))button.disabled=true;
        cleanupStatus.textContent=L('正在清理本地数据…');
        try{
            const result=await api('/api/admin/accounts/cleanup/confirm','POST',{preview_token:token,confirm:true});
            renderCleanup(result,true);
            clearInventoryView();
            // Refresh local configuration only. Opening DNS later will read the current snapshots.
            if(result.scope==='zones'||result.scope==='resources'){
                try{await loadConfig();}catch(error){toast(error.message,true);}
            }
        }catch(error){cleanupError(error);}
        finally{
            cleanupSaving=false;cleanupScope.disabled=cleanupDays.disabled=false;
            for(const button of $$('[data-close]',cleanupDialog))button.disabled=false;
            cleanupCancel.focus();
        }
    });
    function resetEditor(form) {
        const resource=form.dataset.resource; delete form.dataset.editId; form.reset();
        $('h2',form).textContent={accounts:L('添加 Cloudflare 账号'),profiles:L('添加 CF SaaS服务设置'),entries:L('添加优选目标'),origins:L('添加回源预设')}[resource];
        $('button.primary',form).textContent={accounts:L('保存并同步 Zone'),profiles:L('保存接入配置'),entries:L('保存优选目标'),origins:L('保存回源预设')}[resource];
        $('[data-cancel-edit]',form).hidden=true;
        if(resource==='accounts') {delete form.dataset.previousAuth;accountAuthFields();}
        if(resource==='entries'){$('#entry-legacy-option').hidden=true;$('#entry-shared-help').hidden=true;entryPreview();}
        if(resource==='profiles'){discoveryRevision++;$('#profile-discover').disabled=false;$('#profile-candidate-label').hidden=true;$('#profile-candidates').required=false;$('[name="cname_target"]',form).required=false;$('#profile-manual').open=false;$('#profile-discovery-status').textContent=L('选择主域名后自动读取默认回源与标准接入域名。');}
    }
    function configActions(resource, row) {
        const retained=Number(row.protected_references||0),history=Number(row.history_references||0);
        const current=Number(row.active_references??row.references);
        const usage=resource==='entries'
            ? L.tpl`<span class="badge entry-current">${Number(row.active)?L('启用'):L('停用')} · 当前引用 ${current}</span>`
            : L.tpl`<span class="badge">${Number(row.active)?L('启用'):L('停用')} · ${current} 处引用</span>`;
        const protection=retained?L.tpl`<span class="badge entry-protected" title="解除纳管后仍有云端资源或未核实的变更，已保留该入口">云端保护 ${retained}</span>`:'';
        const past=history?L.tpl`<span class="badge entry-history" title="仅保留历史纳管记录，不占用入口">仅历史纳管 ${history}</span>`:'';
        return L.tpl`<div class="actions config-actions">${usage}${protection}${past}<button class="secondary small" data-config-edit="${resource}" data-config-id="${row.id}">编辑</button><button class="secondary small" data-config-toggle="${resource}" data-config-id="${row.id}">${Number(row.active)?L('停用'):L('启用')}</button><button class="secondary small" data-config-delete="${resource}" data-config-id="${row.id}" ${Number(row.references)?L('disabled title="先处理引用关系"'):''}>删除</button></div>`;
    }
    function entryHealth(item){
        const labels={present:L('目标有解析'),missing:L('目标缺少解析'),unknown:L('目标待核实')};
        const routes={missing:L('入口解析缺失'),changed:L('入口解析已变化'),unknown:L('入口待核实')};
        const badgeFor=(texts,status)=>Object.hasOwn(texts,status)?'<span class="badge entry-health '+status+'">'+escapeHtml(texts[status])+'</span>':'';
        return badgeFor(routes,item.route_status)+badgeFor(labels,item.target_status);
    }
    async function loadConfig() {
        config = await api('/api/v1/config');
        options($('#entry-zone'),config.zones.filter(zone=>zone.status==='active'&&config.accounts.some(account=>Number(account.id)===Number(zone.account_id)&&Number(account.active))).map(zone=>({...zone,name:zone.name+' · '+(config.accounts.find(account=>Number(account.id)===Number(zone.account_id))?.name??'')})));
        entryPreview();
        $('#demo-banner').hidden=!config.demo;
        $$('.account-select').forEach(select => options(select, config.accounts.filter(a => Number(a.active))));
        $$('.profile-select').forEach(select => options(select, config.profiles.filter(a => Number(a.active))));
        options($('#domain-entry'), config.entries.filter(a => Number(a.active))); linkedOptions();
        const heartbeat = config.worker_heartbeat ? new Date(config.worker_heartbeat).getTime() : 0;
        $('#worker-state').textContent = heartbeat && Date.now() - heartbeat < 120000 ? L('后台执行器运行中') : L('后台尚未运行或已离线');
        $('#accounts-list').innerHTML = config.accounts.map(item => L.tpl`<div class="list-item"><strong>${escapeHtml(item.name)}</strong> <span class="badge">${item.auth_type==='global_key'?'Global API Key':'API Token'}</span><p>${config.zones.filter(z => z.account_id === item.id).map(z => escapeHtml(z.name)).join(' · ') || L('尚未同步 Zone')}</p><button class="secondary small" data-sync="${item.id}" ${Number(item.active)?'':'disabled'}>同步 Zone</button></div>`).join('') || empty;
        $('#profiles-list').innerHTML = config.profiles.map(item => L.tpl`<div class="list-item"><strong>${escapeHtml(item.name)}</strong><p>${escapeHtml(item.zone_name)}<br>标准入口：${escapeHtml(item.cname_target||L('未配置，验证时使用默认回源'))}<br>默认回源：${escapeHtml(item.fallback_origin)}</p><div class="actions"><button class="secondary small" data-profile-check="${item.id}">检查状态</button><button class="secondary small" data-profile-setup="${item.id}" ${item.cname_target?'':'hidden'}>设置入口与默认回源</button></div></div>`).join('') || empty;
        $('#entries-list').innerHTML = config.entries.map(item => `<div class="list-item"><strong>${escapeHtml(item.name)}</strong><p>${escapeHtml((item.hostname?item.hostname+' → ':'')+(item.kind === 'standard' ? L('使用所属 SaaS 标准 CNAME') : item.targets.join(' · ')))}</p><span class="badge">${escapeHtml(item.hostname?(item.route_state==="applied"?L("入口已配置"):L("待首次接入创建")):item.kind)}</span>${entryHealth(item)}</div>`).join('') || empty;
        $('#origins-list').innerHTML = config.origins.map(item => `<div class="list-item"><strong>${escapeHtml(item.name)}</strong><p>${escapeHtml(item.hostname)}<br>${escapeHtml(config.profiles.find(p => p.id === item.profile_id)?.name ?? '')} · ${item.mode === 'custom' ? L('独立回源') : L('SaaS 默认回源')}</p></div>`).join('') || empty;
        ['accounts','profiles','entries','origins'].forEach(resource=>$$(`#${resource}-list .list-item`).forEach((node,index)=>node.insertAdjacentHTML('beforeend',configActions(resource,config[resource][index]))));
        loadDefaultsForm();
        reconcileZoneAccount();
        configReady=true;
    }
    function observedRecordRow(item,zone){
        const record=item.record,name=item.hostname===zone.name?'@':(item.hostname.endsWith('.'+zone.name)?item.hostname.slice(0,-zone.name.length-1):item.hostname);
        const content=record.content||(record.data?JSON.stringify(record.data):'—');
        const pending=item.operation&&['queued','waiting','waiting_domain'].includes(item.operation.status);
        const modes=['A','AAAA','CNAME'].includes(record.type)?L.tpl`<div class="dns-mode-switch compact" role="group" aria-label="${escapeHtml(item.hostname)} DNS 模式">${Object.keys(dnsModeNames).map(mode=>`<button type="button" class="${mode===item.dns_mode?'selected':''}" aria-label="${dnsModeNames[mode]}" aria-pressed="${mode===item.dns_mode}" data-raw-mode="${mode}" data-raw-id="${escapeHtml(item.id)}" ${pending||mode===item.dns_mode?'disabled':''}>${modeIcon(mode)}<span>${{dns_only:L('关云'),proxied:L('开云'),preferred:L('优选')}[mode]}</span></button>`).join('')}</div>`:L.tpl`<span class="dns-mode-switch compact"><span class="dns-mode-static">${modeIcon('dns_only')}<span>仅 DNS</span></span></span>`;
        return L.tpl`<tr><td><span class="badge">${escapeHtml(record.type)}</span></td><td><strong>${escapeHtml(name)}</strong><small>${escapeHtml(item.hostname)}</small></td><td><span class="muted">CF 原有记录</span></td><td>${modes}</td><td><span class="dns-target">${escapeHtml(content)}</span>${record.priority!==undefined?L.tpl`<small>优先级 ${escapeHtml(record.priority)}</small>`:''}</td><td><span class="badge">${item.operation?escapeHtml({queued:L('修改已排队'),waiting:L('等待重试'),waiting_domain:L('优选切换中'),needs_attention:L('需处理'),failed:L('执行失败')}[item.operation.status]??item.operation.status):L('已载入')}</span><small>TTL ${Number(record.ttl)===1?L('自动'):escapeHtml(record.ttl)}</small>${item.operation?.last_error?`<small class="record-error">${escapeHtml(L.message(item.operation.last_error))}</small>`:''}</td><td><div class="actions"><button class="secondary small" data-raw-edit="${escapeHtml(item.id)}" ${pending?'disabled':''}>编辑</button><button class="text-button small danger-button" data-raw-delete="${escapeHtml(item.id)}" ${pending?'disabled':''}>删除</button><button class="text-button small" data-observed-detail="${escapeHtml(item.id)}">详情</button>${item.operation?L.tpl`<button class="text-button small" data-dns-operation="${item.operation.id}">查看任务</button>`:''}</div></td></tr>`;
    }
    function resetZone(id) {
        selectedZoneId=id;domainPage=1;domainTotal=0;recordSearch='';
        if(!id){
            // Render the selected account's cached zones before the list request returns.
            $('#zone-search').value='';
            if(configReady){renderZoneSources();renderZones();}
        }
        $('#record-search-form').reset();
        $('#domain-rows').replaceChildren();visibleRecords.clear();observedRecords.clear();clearSelection();
        $('#domain-page').textContent='';$('#domain-prev').disabled=$('#domain-next').disabled=true;
        $('#empty-domains').hidden=true;$('#zone-dns-sync-state').textContent=L('读取中');
        $('#zone-overview').hidden=false;$('#zone-records').hidden=true;
        $('#new-domain').disabled=Boolean(id);$('#new-domain').textContent=L('＋ 添加主域名');
    }
    async function refreshPanel() {
        $('#toast').hidden=true;
        try { await loadConfig(); }
        catch (error) {
            $('#dns-source-count').textContent=L('加载失败，请点击刷新重试。');
            throw error;
        }
        await loadDomains();
    }
    async function loadDomains() {
        if(!configReady)return;
        const sequence=++domainLoad;
        loadingDomains=true;
        try { await renderDomains(sequence); }
        catch (error) {
            if(sequence!==domainLoad)return;
            if($('#zone-records').hidden)$('#dns-source-count').textContent=L('加载失败，请点击刷新重试。');
            else $('#zone-dns-sync-state').textContent=L('读取失败');
            throw error;
        } finally {
            if(sequence===domainLoad)loadingDomains=false;
        }
    }
    async function renderDomains(sequence) {
        const [all,zones]=await Promise.all([api('/api/v1/domains?per_page=1'),api('/api/v1/zones')]);
        if(sequence!==domainLoad)return; zoneItems=zones.items;
        const pending=Number(all.stats.change_pending??0);
        $('#stat-total').textContent=all.total;
        $('#stat-active').textContent=Number(all.stats.active??0)-pending;
        $('#stat-running').textContent=all.stats.running??0;
        $('#stat-attention').textContent=Number(all.stats.attention??0)+pending;
        const zone=zoneItems.find(z=>Number(z.id)===selectedZoneId);
        if(selectedZoneId&&!zone){
            resetZone(0);
            history.replaceState(null,'',location.pathname+location.search);
        }
        $('#zone-overview').hidden=Boolean(zone);$('#zone-records').hidden=!zone;
        $('#new-domain').disabled=false;
        $('#new-domain').textContent=zone?L('＋ 添加记录'):L('＋ 添加主域名');
        if(currentPage==='domains'){$('#page-title').textContent=zone?zone.name:L('域名管理');$('#page-description').textContent=zone?L('管理 DNS 记录、代理模式和优选目标。'):L('管理主域名及其 DNS 接入记录。');renderBreadcrumb('domains',zone);}
        if(zone&&zoneAccountFilter&&Number(zone.account_id)!==zoneAccountFilter)zoneAccountFilter=Number(zone.account_id);
        renderZoneSources();renderZones(); if(!zone)return;
        $('#zone-title').textContent=L('DNS 记录');$('#zone-account').textContent=`${sourceAccountLabel(zone.account_id,zone.account_name)} · ${zone.status==='active'?L('Zone 正常'):L('Zone 待同步')}`;
        const defaultEntry=config.entries.find(e=>Number(e.id)===Number(config.defaults.entry_id));
        $('#zone-defaults').textContent=L.tpl`默认优选目标：${defaultEntry?.name??L('尚未设置')}。源站与优选目标独立配置。`;
        const recordUrl=`/api/v1/zones/${zone.id}/records?`+new URLSearchParams({page:domainPage,per_page:50,search:recordSearch,include_existing:1});
        let data=await api(recordUrl),syncError='';
        if(sequence!==domainLoad)return;
        const newerManaged=data.dns_snapshot.loaded&&data.items.some(item=>item.managed!==false&&item.status==='active'&&(!item.observed_dns_records.length||item.updated_at>data.dns_snapshot.synced_at));
        if(!data.dns_snapshot.cleanup_paused&&(!data.dns_snapshot.loaded||newerManaged)&&Number(zone.account_active)&&zone.status==='active'&&Date.now()-(dnsSyncTimes.get(zone.id)??0)>30000){
            if(!pendingDnsSyncs.has(zone.id)){dnsSyncTimes.set(zone.id,Date.now());pendingDnsSyncs.set(zone.id,api(`/api/admin/zones/${zone.id}/dns-sync`,'POST',{}).finally(()=>pendingDnsSyncs.delete(zone.id)));}
            try{await pendingDnsSyncs.get(zone.id);data=await api(recordUrl);}catch(error){syncError=error.message;data=await api(recordUrl);}
        }
        if(sequence!==domainLoad)return;domainTotal=data.total;
        const syncState=$('#zone-dns-sync-state');
        syncState.textContent=data.dns_snapshot.cleanup_paused
            ? L('DNS 同步未完成，相关清理已暂停，请重新同步全部 DNS')+(data.dns_snapshot.loaded?' · '+L('显示上次完整列表')+' '+data.dns_snapshot.synced_at+' UTC':'')
            : data.dns_snapshot.loaded?L.tpl`已载入 ${data.dns_snapshot.record_count} 条 Cloudflare DNS · ${data.dns_snapshot.synced_at} UTC · 同步只读取，保留原解析`:L.tpl`DNS 尚未载入${syncError?'：'+syncError:L('，请点击同步全部 DNS')}`;
        $('#domain-rows').innerHTML = data.items.map(item => item.managed===false?observedRecordRow(item,zone): L.tpl`<tr><td><span class="badge">${escapeHtml(item.observed_dns_records?.length?[...new Set(item.observed_dns_records.map(record=>record.type))].join(' / '):(item.record_type==='预设'?L('预设'):item.record_type))}</span></td><td><strong>${escapeHtml(item.hostname===zone.name?'@':item.hostname.slice(0,-zone.name.length-1))}</strong><small>${escapeHtml(item.hostname)}</small></td><td><code>${escapeHtml(item.source)}</code><small>${escapeHtml((item.applied_config.origin.source_ip||item.applied_config.origin.source_hostname)?L('独立源站'):item.origin_name)}</small></td><td>${modeButtons(item)}</td><td>${(item.observed_dns_records??item.dns_records).map(r=>`<span class="dns-target">${escapeHtml(r.type)} → ${escapeHtml(r.content)}</span>`).join('')}<small>${escapeHtml(recordModeLabel(item))}</small></td><td>${domainBadge(item,true)}<small>${escapeHtml(labels[item.job_stage]??item.job_stage)} · TXT ${escapeHtml(labels[item.cleanup_status]??item.cleanup_status)}</small>${item.last_error?`<small class="record-error">${escapeHtml(L.message(item.last_error))}</small>`:''}</td><td><div class="actions"><button class="secondary small" data-edit-record="${item.id}" ${item.status!=='active'?L('disabled title="接入完成后可编辑；未完成任务请在详情中处理"'):''}>编辑</button><button class="text-button small" data-detail="${item.id}">详情</button>${item.status==='active'?L.tpl`<button class="text-button small danger-button" data-record-delete="${item.id}">删除</button>`:''}</div></td></tr>`).join('');
        if(data.dns_snapshot.pending_deletes?.length){
            syncState.textContent=L('正在核对 DNS 删除结果，旧记录已隐藏，相关清理已暂停');
            for(const task of data.dns_snapshot.pending_deletes){
                const button=document.createElement('button');
                button.className='text-button small';
                button.dataset.dnsOperation=String(task.id);
                button.textContent=L('查看任务')+' #'+task.id+' · '+task.hostname;
                syncState.append(' ',button);
            }
        }
        $('#empty-domains').hidden = data.items.length > 0;
        $('#domain-page').textContent = L.tpl`第 ${domainPage} 页 · 共 ${data.total} 项记录`;
        $('#domain-prev').disabled = domainPage <= 1; $('#domain-next').disabled = domainPage * 50 >= domainTotal;
        visibleRecords=new Map(data.items.map(item=>[String(item.id),item]));observedRecords=new Map(data.items.filter(item=>item.managed===false).map(item=>[String(item.id),item]));
        $$('#domain-rows tr').forEach((row,index)=>{const item=data.items[index];row.insertAdjacentHTML('afterbegin',L.tpl`<td class="record-select-cell"><input type="checkbox" data-record-select="${escapeHtml(item.id)}" aria-label="选择 ${escapeHtml(item.hostname)}" ${selectedRecords.has(String(item.id))?'checked':''}></td>`);});
        for(const button of $$('#domain-rows [data-detail]')){
            const row=visibleRecords.get(button.dataset.detail);
            if(row?.last_error||['failed','needs_attention','rollback_failed'].includes(row?.status)){
                button.textContent=row.pending_change_id?L('详情'):L('处理失败');button.className='secondary small';
            }
        }
        updateSelection();
    }
    function updateSelection(){
        const count=selectedRecords.size;$('#selection-count').textContent=L.tpl`已选 ${count} / 50 条`;
        $('.bulk-toolbar').classList.toggle('has-selection',count>0);
        $$('[data-bulk-mode],#bulk-delete,#clear-selection').forEach(button=>button.disabled=count===0);
        const checkboxes=$$('[data-record-select]');checkboxes.forEach(input=>{input.checked=selectedRecords.has(input.dataset.recordSelect);input.closest('tr').classList.toggle('is-selected',input.checked);});
        const selected=checkboxes.filter(input=>input.checked).length;$('#select-page').checked=checkboxes.length>0&&selected===checkboxes.length;$('#select-page').indeterminate=selected>0&&selected<checkboxes.length;$('#select-page').disabled=checkboxes.length===0;
    }
    function clearSelection(){selectedRecords.clear();updateSelection();}
    function selectRecord(id,checked){
        if(!checked){selectedRecords.delete(id);return;}
        if(selectedRecords.has(id))return;
        if(selectedRecords.size>=50)throw new Error(L('每批最多选择 50 条记录'));
        const item=visibleRecords.get(id);if(item)selectedRecords.set(id,recordReference(item));
    }
    function recordReference(item){return {id:item.managed===false?item.id:Number(item.id),hostname:item.hostname,...(item.managed===false?{expected_fingerprint:item.expected_fingerprint}:{expected_version:Number(item.config_version)})};}
    function requestReference(item){return {id:item.id,...(item.expected_references?{expected_references:item.expected_references}:{}),...(typeof item.id==='string'?{expected_fingerprint:item.expected_fingerprint,...(item.expected_rrset?{expected_rrset:item.expected_rrset}:{}),...(item.changes?{changes:item.changes}:{})}:{expected_version:item.expected_version,...(item.expected_rrset?{expected_rrset:item.expected_rrset}:{})})};}
    const bulkDeleteNames={delete_records:L('删除当前接入解析及面板创建的 SaaS 资源'),restore:L('恢复原 DNS，保留主机名'),delete_remote:L('恢复原 DNS 并删除自有主机名'),forget:L('仅移除面板管理')};
    function availableEntries(select,profile,preferred){
        const standard=new Set(config.entries.filter(entry=>entry.kind==='standard').map(entry=>String(entry.id)));
        const unavailable=preferred&&profile&&!profile.cname_target;
        for(const option of select.options)option.disabled=Boolean(unavailable&&standard.has(option.value));
        if(select.selectedOptions[0]?.disabled){
            const choices=Array.from(select.options).filter(option=>option.value&&!option.disabled);
            select.value=choices.length===1?choices[0].value:'';
        }
    }
    function sourcePrefix(scope,zone,visible){
        const input=$('#'+scope+'-prefix');
        $('#'+scope+'-prefix-wrap').hidden=!visible;
        input.disabled=!visible;
        $('#'+scope+'-suffix').textContent=zone?'.'+zone:'';
    }
    for(const generate of $$('[data-generate-prefix]')){
        generate.addEventListener('click',()=>{
            const input=$('#'+generate.dataset.generatePrefix+'-prefix');
            input.value='src-'+Array.from(crypto.getRandomValues(new Uint8Array(6)),n=>n.toString(16).padStart(2,'0')).join('');
            input.dispatchEvent(new Event('input',{bubbles:true}));
        });
    }
    function bulkPrefix(){
        const row=visibleRecords.get(String(bulkContext.records[0].id));
        const managed=row?.applied_config,origin=managed?.origin;
        const profile=managed?.profile??config.profiles.find(p=>String(p.id)===$('#bulk-profile').value);
        const editable=bulkContext.hasRaw||Boolean(origin&&!origin.external_dns&&(origin.source_ip||origin.source_hostname));
        availableEntries($('#bulk-entry'),bulkContext.records.length===1?profile:null,bulkContext.mode==='preferred');
        sourcePrefix('bulk',profile?.zone_name,bulkContext.mode==='preferred'&&bulkContext.records.length===1&&editable);
        $('#bulk-profile').closest('label').hidden=!bulkContext.hasRaw;
        $('#bulk-source').closest('details').hidden=!bulkContext.hasRaw;
    }
    $('#bulk-profile').addEventListener('change',bulkPrefix);
    function renderReferences(item){
        if(!item.reference_details) return item.references?.length?'<small class="record-error">'+escapeHtml(L('关联纳管域名'))+' · '+item.references.map(escapeHtml).join(', ')+'</small>':'';
        const labels={entry:L('入口域名'),entry_target:L('优选入口目标'),profile:L('SaaS 接入配置'),domain:L('业务域名'),cname:L('CNAME 引用')};
        return item.reference_details.map(ref=>{
            const status=typeof ref.deployed==='boolean'?' · '+(ref.deployed?L('已部署'):L('未部署')):'';
            const alias=ref.hostname&&ref.hostname!==item.hostname?' ('+ref.hostname+')':'';
            return '<small class="dns-reference"><b>'+escapeHtml((labels[ref.kind]??L('引用'))+status)+'</b> · '+escapeHtml(ref.name+alias)+'</small>';
        }).join('');
    }
    function entryChoices(items){
        const choices=new Map();
        for(const item of items)for(const ref of item.reference_details){
            if(ref.removable)choices.set(ref.entry_id,{...ref,target:item.hostname});
        }
        const container=$('#entry-cleanup-choices');
        for(const ref of choices.values()){
            const label=document.createElement('label'),input=document.createElement('input');
            label.className='checkbox';input.type='checkbox';input.dataset.removeEntry=String(ref.entry_id);
            label.append(input,document.createTextNode(ref.name+' · '+(ref.hostname?ref.hostname+' → ':'')+ref.target));
            container.append(label);
        }
        $('#entry-cleanup-options').hidden=choices.size===0;
    }
    function confirmedRows(context){
        const originals=new Map(context.records.map(row=>[row.id,row]));
        const selected=new Set($$('[data-remove-entry]:checked').map(box=>Number(box.dataset.removeEntry)));
        return context.ready.map(row=>{
            const record=requestReference({...originals.get(row.id),...row});
            const ids=(row.reference_details??[]).filter(ref=>ref.removable&&selected.has(ref.entry_id)).map(ref=>ref.entry_id);
            if(ids.length)record.remove_entry_ids=ids;
            return record;
        });
    }
    function resetDeleteWarning(){
        $('#entry-cleanup-choices').replaceChildren();
        $('#entry-cleanup-options').hidden=true;
        $('#delete-ack').checked=false;
        $('#delete-warning').hidden=true;
    }
    function needsAcknowledgement(){
        return !$('#delete-warning').hidden&&!$('#delete-ack').checked;
    }
    $('#delete-ack').addEventListener('change',()=>setBulkBusy(bulkBusy));
    function setBulkBusy(value){
        bulkBusy=value;$$('#bulk-dialog button,#bulk-delete-mode').forEach(element=>element.disabled=value);
        $$('#delete-ack,[data-remove-entry]').forEach(input=>input.disabled=value||Boolean(bulkContext?.submitted));
        if(!value){$('#bulk-confirm').disabled=!bulkContext?.ready?.length||bulkContext.submitted||needsAcknowledgement();$('#bulk-preview').disabled=Boolean(bulkContext?.submitted);$('#bulk-delete-mode').disabled=Boolean(bulkContext?.submitted);}
        for(const input of $$('#bulk-preferred-options input,#bulk-preferred-options select'))input.disabled=value||Boolean(bulkContext?.submitted)||Boolean(input.closest('[hidden]'));
        $('#raw-back-edit').disabled=value||Boolean(bulkContext?.submitted);
    }
    function renderBulk(items,submitted=false){
        const names={checking:L('检查中'),ready:L('可执行'),unchanged:L('无需变更'),queued:L('任务已排队'),removed:L('已移除管理'),failed:L('未提交')};
        const original=new Map(bulkContext.records.map(r=>[r.id,r]));
        resetDeleteWarning();
        if(!submitted&&bulkContext.action==='delete'){
            const affected=items.filter(item=>item.status==='ready'&&item.reference_details?.length);
            if(affected.length){
                $('#delete-warning-title').textContent=L.tpl`有 ${affected.length} 条待删除的 DNS 记录被引用`;
                entryChoices(affected);
                $('#delete-warning').hidden=false;
            }
        }
        $('#bulk-result-rows').innerHTML=items.map(item=>`<tr><td><strong>${escapeHtml(item.hostname??original.get(item.id)?.hostname??'#'+item.id)}</strong>${renderReferences(item)}</td><td>${item.expected_version?'v'+item.expected_version:L('当前记录')}</td><td><span class="badge ${item.status==='failed'?'failed':(item.status==='removed'?'completed':item.status)}">${names[item.status]??item.status}</span></td><td>${item.operation_id?L.tpl`<button class="text-button small" data-dns-operation="${item.operation_id}">查看任务 #${item.operation_id}</button>`:item.job_id?L.tpl`<button class="text-button small" data-detail="${item.id}">查看任务 #${item.job_id}</button>`:escapeHtml(L.message(item.error?.message??item.message??'—'))}${item.before?L.tpl`<details><summary>核对修改前后</summary><pre>${escapeHtml(JSON.stringify({[L("修改前")]:item.before,[L("修改后")]:item.after??L('删除所选记录')},null,2))}</pre></details>`:''}</td></tr>`).join('');
        const count=status=>items.filter(item=>item.status===status).length;
        $('#bulk-summary').textContent=submitted?L.tpl`提交结果：${count('queued')} 条已排队，${count('removed')} 条已移除管理，${count('unchanged')} 条无变化，${count('failed')} 条失败。云端执行结果请查看任务详情。`:L.tpl`检查结果：${count('ready')} 条可执行，${count('unchanged')} 条无需变更，${count('failed')} 条需处理。确认后只提交可执行记录。`;
    }
    async function previewBulk(){
        if(!bulkContext||bulkBusy)return;setBulkBusy(true);bulkContext.ready=[];bulkContext.key=null;
        const context=bulkContext;
        resetDeleteWarning();$('#bulk-result-rows').replaceChildren();
        context.payload={action:context.action,records:context.records.map(requestReference),...(context.action==='set_mode'?{dns_mode:context.mode}:context.action==='delete'?{mode:context.hasRaw?'delete_records':$('#bulk-delete-mode').value}:{})};
        if(context.action==='set_mode'&&context.mode==='preferred'){
            if($('#bulk-entry').value)context.payload.entry_id=Number($('#bulk-entry').value);if($('#bulk-profile').value)context.payload.profile_id=Number($('#bulk-profile').value);
            const prefix=$('#bulk-prefix').value.trim();
            if(prefix&&!$('#bulk-prefix-wrap').hidden)context.payload.source_prefix=prefix;
            const source=$('#bulk-source').value.trim();if(source)context.payload[source.includes(':')||/^[\d.]+$/.test(source)?'source_ip':'source_hostname']=source;context.payload.include_same_name=$('#bulk-same-name').checked;
        }
        $('#bulk-title').textContent=context.action==='update'?L('确认 DNS 修改'):context.action==='set_mode'?`${context.records.length===1?'':L('批量')}${dnsModeNames[context.mode]}`:L('删除所选记录');
        $('#bulk-description').textContent=L.tpl`已选择 ${context.records.length} 条记录。确认前逐条检查版本和任务状态；失败记录会跳过。`;
        $('#bulk-mode-help').textContent=context.action==='update'?L('请核对字段差异，确认后才执行修改。'):context.action==='set_mode'?(context.mode==='preferred'?L('确认后会先移除冲突的业务 CNAME，再申请 SaaS 并写入验证解析，期间可能短暂中断。预览不会修改解析。'):L('原有记录仅调整代理状态；已纳管记录使用其当前源站配置。确认后执行。')):(context.hasRaw?L('仅删除所选原记录 ID；已纳管记录按既有归属规则清理，无关 DNS 保留。'):bulkDeleteNames[context.payload.mode]);
        $('#bulk-summary').textContent=L('正在检查选中的记录…');
        try{
            const result=await api(`/api/v1/zones/${context.zoneId}/records/bulk`,'POST',{...context.payload,preview:true});
            if(context!==bulkContext)return;context.previewItems=result.items;context.ready=result.items.filter(item=>item.status==='ready');context.key=crypto.randomUUID();renderBulk(result.items);
            $('#bulk-confirm').textContent=context.action==='update'?L('确认提交修改'):context.action==='delete'?L.tpl`确认删除 ${context.ready.length} 条记录`:L.tpl`确认切换 ${context.ready.length} 条记录`;
        }catch(error){$('#bulk-summary').textContent=L.tpl`检查失败：${error.message}`;toast(error.message,true);}
        finally{setBulkBusy(false);}
    }
    async function openBulk(action,mode,records=null){
        records=records??[...selectedRecords.values()];if(!records.length)return;
        bulkContext={zoneId:selectedZoneId,action,mode,records,hasRaw:records.some(row=>typeof row.id==='string'),ready:[],submitted:false};$('#bulk-delete-mode').value='delete_records';$('#bulk-delete-options').hidden=action!=='delete'||bulkContext.hasRaw;
        $('#bulk-preferred-options').hidden=action!=='set_mode'||mode!=='preferred';$('#raw-back-edit').hidden=action!=='update';
        options($('#bulk-entry'),config.entries.filter(row=>Number(row.active)));options($('#bulk-profile'),config.profiles.filter(row=>Number(row.active)));$('#bulk-entry').value=config.defaults.entry_id??'';$('#bulk-profile').value=config.defaults.profile_id??'';$('#bulk-source').value='';$('#bulk-same-name').checked=false;
        if(bulkContext.hasRaw){
            for(const select of [$('#bulk-profile'),$('#bulk-entry')]){
                if(!select.value&&select.options.length===2)select.selectedIndex=1;
            }
        }
        $('#bulk-prefix').value='';bulkPrefix();
        $('#bulk-result-rows').replaceChildren();$('#bulk-dialog').showModal();await previewBulk();
    }
    function rawEditFields(){const form=$('#raw-dns-form'),type=$('[name="type"]',form).value.trim().toUpperCase();$('#raw-priority-label').hidden=!['MX','URI'].includes(type);$('#raw-proxy-label').hidden=!['A','AAAA','CNAME'].includes(type);if($('#raw-proxy-label').hidden)$('[name="proxied"]',form).checked=false;}
    function openRawEditor(id){const item=observedRecords.get(id);if(!item)return;const form=$('#raw-dns-form'),r=item.record;form.reset();rawEditor={item,initial:{}};$('#raw-dns-title').textContent=L('编辑 ')+item.hostname;
        const values={type:r.type,name:r.name,content:r.content,ttl:r.ttl,priority:r.priority??0,comment:r.comment??'',data:JSON.stringify(r.data??{},null,2),tags:JSON.stringify(r.tags??[],null,2),settings:JSON.stringify(r.settings??{},null,2)};
        for(const [key,value]of Object.entries(values)){$(`[name="${key}"]`,form).value=value;rawEditor.initial[key]=String(value);}$('[name="proxied"]',form).checked=Boolean(r.proxied);rawEditor.initial.proxied=Boolean(r.proxied);rawEditFields();$('#raw-dns-dialog').showModal();}
    $('#raw-dns-form').addEventListener('input',rawEditFields);
    $('#raw-dns-form').addEventListener('submit',event=>{event.preventDefault();busy($('button.primary',event.currentTarget),async()=>{const changes={},form=event.currentTarget;
        for(const name of ['name','type','content','ttl','priority','comment','data','tags','settings']){if(name==='priority'&&$('#raw-priority-label').hidden)continue;let value=$(`[name="${name}"]`,form).value;if(value===rawEditor.initial[name])continue;if(['ttl','priority'].includes(name))value=Number(value);if(['data','tags','settings'].includes(name))value=JSON.parse(value);if(name==='type')value=value.trim().toUpperCase();changes[name]=value;}
        const proxied=$('[name="proxied"]',form).checked;if(proxied!==rawEditor.initial.proxied)changes.proxied=proxied;
        const ref={...recordReference(rawEditor.item),changes};$('#raw-dns-dialog').close();await openBulk('update',null,[ref]);});});
    $('#raw-back-edit').addEventListener('click',()=>{$('#bulk-dialog').close();$('#raw-dns-dialog').showModal();});
    for(const input of $$('#bulk-preferred-options input,#bulk-preferred-options select'))input.addEventListener('input',()=>{if(bulkBusy||!bulkContext)return;bulkContext.ready=[];bulkContext.key=null;$('#bulk-confirm').disabled=true;$('#bulk-summary').textContent=L('设置已改变，请重新检查后确认提交。');});
    function scopedZones(){return zoneItems.filter(zone=>!zoneAccountFilter||Number(zone.account_id)===zoneAccountFilter);}
    function sourceAccountLabel(id,name){return name;}
    function renderZoneSources(){
        const accountName=account=>sourceAccountLabel(account.id,account.name);
        const fill=(select,html,value)=>{if(select.dataset.sourceOptions!==html){select.innerHTML=html;select.dataset.sourceOptions=html;}const next=String(value||'');if(select.value!==next)select.value=next;};
        fill($('#dns-account-filter'),L('<option value="">全部账号</option>')+config.accounts.map(account=>`<option value="${Number(account.id)}">${escapeHtml(accountName(account))}${Number(account.active)?'':L('（已停用）')}</option>`).join(''),zoneAccountFilter);
        $('#dns-account-filter').disabled=false;
        const zones=scopedZones();
        const zoneOptions=items=>items.map(zone=>`<option value="${Number(zone.id)}">${escapeHtml(zone.name)}</option>`).join('');
        const grouped=zoneAccountFilter?zoneOptions(zones):config.accounts.map(account=>{const items=zones.filter(zone=>Number(zone.account_id)===Number(account.id));return items.length?`<optgroup label="${escapeHtml(accountName(account))}">${zoneOptions(items)}</optgroup>`:'';}).join('');
        fill($('#dns-zone-switch'),L('<option value="">所有主域名</option>')+grouped,selectedZoneId);
        $('#dns-zone-switch').disabled=!zones.length;
        $('#dns-source-count').textContent=L.tpl`${zoneAccountFilter?L('此账号'):L('全部账号')} · ${zones.length} 个主域名`;
    }
    function renderZones(){
        const search=$('#zone-search').value.trim().toLowerCase();
        const items=scopedZones().filter(zone=>zone.name.toLowerCase().includes(search));
        $('#zone-list').innerHTML=items.map(z=>L.tpl`<button class="zone-card" data-zone="${z.id}"><span class="zone-icon">◎</span><span><strong>${escapeHtml(z.name)}</strong><small>${escapeHtml(sourceAccountLabel(z.account_id,z.account_name))}</small></span><span class="zone-count">${z.record_count} 条记录<small>${z.status==='active'&&Number(z.account_active)?L('可管理'):L('待同步 / 账号停用')}</small></span><span class="zone-arrow">→</span></button>`).join('')||(zoneItems.length?`<p class="muted">${zoneAccountFilter&&!scopedZones().length?L('此账号尚未同步主域名，请到账号管理同步 Zone。'):L('没有匹配的主域名。')}</p>`:'');
        $('#empty-zones').hidden=zoneItems.length>0;
    }
    function recordOrigins(){
        const origins=config.origins.filter(r=>Number(r.active)&&String(r.profile_id)===$('#record-profile').value);
        $('#record-origin-suggestions').innerHTML=origins.map(origin=>`<option value="${escapeHtml(origin.hostname)}"></option>`).join('');
        options($('#record-origin'),origins.map(origin=>({...origin,name:origin.hostname+(origin.mode==='fallback'?L('（CF 默认回源）'):'')})));
        const preferred=config.origins.find(origin=>Number(origin.id)===Number(config.defaults.origin_id)&&String(origin.profile_id)===$('#record-profile').value&&Number(origin.active));
        if(!$('#record-origin').value&&preferred)$('#record-origin').value=preferred.id;
    }
    function recordPreview(){
        const form=$('#record-form'),type=$('#record-type').value,ip=type==='auto',cname=type==='CNAME';
        const mode=$('[name="dns_mode"]',form).value;
        $$('[data-dns-mode]',form).forEach(button=>{button.classList.toggle('selected',button.dataset.dnsMode===mode);button.setAttribute('aria-pressed',String(button.dataset.dnsMode===mode));});
        $('#record-source-label').hidden=!ip;$('#record-hostname-label').hidden=!cname;$('#record-preset-label').hidden=type!=='preset';
        $('[name="source_ip"]',form).disabled=!ip;$('[name="source_ip"]',form).required=ip;
        $('[name="source_hostname"]',form).disabled=!cname;$('[name="source_hostname"]',form).required=cname;
        $('#record-origin').disabled=type!=='preset';$('#record-origin').required=type==='preset';
        $('#record-entry-label').hidden=mode!=='preferred';
        $('[value="preset"]',$('#record-type')).disabled=mode!=='preferred';
        const profile=config.profiles.find(p=>String(p.id)===$('#record-profile').value);
        availableEntries($('#record-entry'),profile,mode==='preferred');
        const entry=config.entries.find(e=>String(e.id)===$('#record-entry').value);
        sourcePrefix('record',profile?.zone_name,mode==='preferred'&&type!=='preset'&&form.dataset.externalSource!=='1');
        const destinations=entry?.kind==='standard'?profile?.cname_target:(entry?.targets??[]).join(' / ');
        const targets=entry?.hostname?`${entry.hostname} → ${destinations}`:destinations;
        const origin=config.origins.find(item=>String(item.id)===$('#record-origin').value);
        const source=ip?($('[name="source_ip"]',form).value||L('回源 IP')):(cname?($('[name="source_hostname"]',form).value||L('回源 CNAME 域名')):origin?.hostname);
        const prefix=$('#record-prefix').disabled?'':$('#record-prefix').value.trim().toLowerCase();
        const destination=prefix&&profile?prefix+'.'+profile.zone_name+' → '+source:source;
        $('#record-preview').textContent=mode==='preferred'?L.tpl`业务 CNAME → ${targets||L('请选择优选目标')}；网站回源 → ${destination||L('请选择回源地址')}。`:L.tpl`${mode==='proxied'?L('开云'):L('关云')}：${cname?'CNAME':'A / AAAA'} 指向 ${source}。`;
        if(mode==='preferred'&&($('[name="replace_existing"]',form).checked||form.dataset.oldMode&&form.dataset.oldMode!=='preferred')){
            $('#record-preview').textContent+=' '+L('替换冲突的业务 CNAME 时可能短暂中断。');
        }
        $('button.primary',form).textContent=$('[name="domain_id"]',form).value?L('保存修改'):(mode==='preferred'?L('保存并自动接入'):L('保存 DNS 记录'));
    }
    async function openRecord(id){
        const zone=zoneItems.find(z=>Number(z.id)===selectedZoneId);if(!zone)return;
        if(!id&&!config.profiles.some(profile=>Number(profile.active))){page('profiles');toast(L('首次接入：选择已开通 SaaS 的主域名，从 CF 读取并保存一次接入配置。'));return;}
        const form=$('#record-form');form.reset();const detail=id?await api(`/api/v1/domains/${id}`):null;
        $('[name="dns_mode"]',form).value=detail?.applied_config.dns_mode??'preferred';
        $('#record-zone-label').textContent=zone.name;$('#record-form-title').textContent=detail?L('编辑 DNS 记录'):L('添加 DNS 记录');
        $('[name="domain_id"]',form).value=detail?.id??'';$('[name="expected_version"]',form).value=detail?.config_version??'';
        options($('#record-profile'),config.profiles.filter(r=>Number(r.active)));options($('#record-entry'),config.entries.filter(r=>Number(r.active)).map(entry=>({...entry,name:entry.name+(entry.kind==='ip'?L.tpl` · ${entry.targets.length} 个 IP`:'')})));
        if(detail||config.defaults.profile_id)$('#record-profile').value=detail?.profile_id??config.defaults.profile_id;
        if(detail||config.defaults.entry_id)$('#record-entry').value=detail?.entry_id??config.defaults.entry_id;
        $('#record-profile').disabled=Boolean(detail);recordOrigins();
        if(!detail&&config.defaults.origin_id)$('#record-origin').value=config.defaults.origin_id;
        const source=detail?.applied_config.origin;
        form.dataset.externalSource=source?.external_dns?'1':'';
        form.dataset.oldMode=detail?.applied_config.dns_mode??'';
        $('#record-prefix').placeholder=source&&!source.external_dns&&detail.applied_config.dns_mode==='preferred'
            ?source.hostname.split('.')[0]:L('留空自动生成');
        $('[value="preset"]',$('#record-type')).hidden=!source||Boolean(source.source_ip||source.source_hostname);
        if(source){$('#record-type').value=source.source_ip?'auto':(source.source_hostname?'CNAME':'preset');$('[name="source_ip"]',form).value=source.source_ip??'';$('[name="source_hostname"]',form).value=source.source_hostname??'';if(!source.source_ip&&!source.source_hostname)$('#record-origin').value=detail.origin_id;}
        else{$('#record-type').value='auto';}
        $('[name="name"]',form).value=detail?(detail.hostname===zone.name?'@':detail.hostname.slice(0,-zone.name.length-1)):'';
        $('[name="name"]',form).disabled=Boolean(detail);$('#record-name-hint').textContent=L.tpl`主域名：${zone.name}`;
        fillCheck(form,detail?.applied_config.check??config.defaults.check);
        $('#record-advanced').open=config.profiles.filter(p=>Number(p.active)).length>1&&!config.defaults.profile_id;
        $('button.primary',form).textContent=detail?L('保存修改'):L('保存并自动接入');recordPreview();$('#record-dialog').showModal();
    }
    async function openDnsOperation(id) {
        if($('#bulk-dialog').open)$('#bulk-dialog').close();
        const op=await api(`/api/v1/dns-operations/${id}`);
        const root=$('#detail-content'),progress=op.progress;
        const status={queued:L('已排队'),waiting:L('等待重试'),waiting_domain:L('优选处理中'),completed:L('已完成'),needs_attention:L('需处理'),failed:L('执行失败'),cancelled:L('已取消')};
        $('#detail-title').textContent=L('DNS 修改任务 #')+op.id;
        root.replaceChildren();
        const paragraph=(content,style='')=>{
            const p=document.createElement('p');
            p.className=style;p.textContent=content;root.append(p);
        };
        paragraph(op.hostname+' · '+(status[op.status]??op.status));
        if(progress) {
            const counts=attemptSummary(progress);
            if(op.action==='delete')counts.push(L('中断恢复次数')+' '+(progress.recovery_count??0));
            paragraph(counts.join(' · '),'hint');
            if(progress.recovery_count) {
                const reason=progress.last_recovery_reason==='readback_unfinished'?L('上次只读核验未完成'):L('删除结果尚未提交');
                paragraph(L('最近恢复')+' · '+progress.last_recovery_at+' · '+reason,'hint dns-recovery');
            }
        }
        if(op.last_error)paragraph(L.message(op.last_error),'record-error');
        const actions=document.createElement('div');actions.className='actions';
        const action=(key,id,label)=>{
            const button=document.createElement('button');
            button.type='button';button.className='secondary';button.dataset[key]=id;button.textContent=label;
            actions.append(button);
        };
        if(!op.options?.delete_conflict&&['failed','needs_attention'].includes(op.status))action('dnsRetry',op.id,L('重试任务'));
        if(op.domain_id)action('detail',op.domain_id,L('查看纳管域名'));
        const pre=document.createElement('pre');
        pre.textContent=JSON.stringify({[L('修改前')]:op.before,[L('修改后')]:op.after??L('删除所选记录')},null,2);
        root.append(actions,pre);
        $('#detail-dialog').showModal();
    }
    function attemptSummary(progress) {
        const parts=[
            L('失败次数')+' '+progress.failure_count,
            L('自动重试')+' '+progress.retry_count+' / '+progress.retry_limit
        ];
        if(progress.retry_pending)parts.push(L('等待重试'));
        const origin=progress.origin_readback;
        if(origin&&origin.scheduled)parts.push(L('回源只读复核')+' '+origin.scheduled+' / '+origin.limit);
        if(origin){
            parts.push(origin.status==='abandoned'?L('已放弃'):origin.confirmed?L('回源已核验'):L('回源待核验'));
            parts.push(L('中断恢复次数')+' '+(origin.recovery_count??0));
        }
        return parts;
    }
    const logDetails=new WeakMap();
    function showDomainDetail(detail,keepLogs=false) {
        const logs=keepLogs?$('#detail-logs'):null;
        $('#detail-title').textContent = detail.hostname;
        const actions = ['diagnose','retry','pause','resume','cancel','rollback'];
        const actionNames = {diagnose:L('重新诊断'),retry:L('重试任务'),pause:L('暂停'),resume:L('继续'),cancel:L('取消任务'),rollback:L('回滚最近变更')};
        if(Number(detail.adopted)&&['inspect','revalidate'].includes(detail.jobs[0]?.kind)&&['expired','validation_timed_out'].includes(detail.ssl_status)&&['needs_attention','failed'].includes(detail.jobs[0]?.status)&&JSON.parse(detail.jobs[0].context_json||'{}').inventory_run_id){
            actionNames.retry=L('重试证书验证');
        }
        const verificationLabels = {present:L('待清理'),deleted:L('已删除'),retained:L('保留原有记录'),external_change:L('发现外部修改')};
        const verificationRows = detail.verification_records.map(record => `<tr><td>${record.purpose === 'ownership' ? L('域名所有权') : L('证书验证')}</td><td>${escapeHtml(record.name)}</td><td>${Number(record.owned) ? L('面板创建') : L('原有记录')}</td><td>${escapeHtml(verificationLabels[record.status] ?? record.status)}</td></tr>`).join('');
        const validationBadge=state=>state==='active'?badge('applied'):badge(detail.status==='rolled_back'&&state==='not_required'?'withdrawn':state);
        const pending=detail.configuration_changes.find(c=>c.id===detail.pending_change_id);
        const jobRows = detail.jobs.map(job => `<tr><td>#${job.id}</td><td>${escapeHtml(labels[job.stage] ?? job.stage)}</td><td>${badge(pending?.job_id===job.id?'change_pending':job.status)}</td><td>${escapeHtml(job.progress?.failure_count??"—")}</td><td>${escapeHtml(job.progress?.retry_count??"—")}</td><td>${escapeHtml(L.message(job.last_error ?? '—'))}</td></tr>`).join('');
        const aboveLogs=L.tpl`<div class="actions">${actions.map(a => `<button class="secondary small" data-domain-action="${a}" data-domain-id="${detail.id}">${actionNames[a]}</button>`).join('')}</div><p class="hint">回滚将恢复本面板对该域名的接入变更，并移除本面板创建的云端主机名。</p><div class="stats"><div class="stat"><span>域名</span>${domainBadge(detail)}</div><div class="stat"><span>主机名验证</span>${validationBadge(detail.hostname_status)}</div><div class="stat"><span>证书</span>${validationBadge(detail.ssl_status)}</div><div class="stat"><span>TXT 清理</span>${badge(detail.cleanup_status)}</div></div>${detail.last_error ? `<p class="hint">${escapeHtml(L.message(detail.last_error))}</p>` : ''}<h3>验证记录</h3><div class="table-wrap"><table><thead><tr><th>用途</th><th>记录名称</th><th>归属</th><th>处理结果</th></tr></thead><tbody>${verificationRows || L('<tr><td colspan="4">暂无验证记录</td></tr>')}</tbody></table></div><h3>任务历史</h3><div class="table-wrap"><table><thead><tr><th>任务</th><th>步骤</th><th>状态</th><th>失败次数</th><th>自动重试</th><th>原因</th></tr></thead><tbody>${jobRows}</tbody></table></div><h3>域名日志</h3>`;
        // Leave the log nodes in place during automatic updates, including selection and focus.
        const dialog=$('#detail-dialog'), before=logs?.getBoundingClientRect();
        if(logs){
            while(logs.previousSibling)logs.previousSibling.remove();
        }else $('#detail-content').innerHTML=L.tpl`<div id="detail-logs"></div><details><summary>原始诊断与变更数据</summary><div id="detail-json"></div></details>`;
        $('#detail-logs').insertAdjacentHTML('beforebegin',aboveLogs);
        const pre = document.createElement('pre'); pre.textContent = JSON.stringify({diagnostic: detail.diagnostic_json ? JSON.parse(detail.diagnostic_json) : null, changes: detail.changes}, null, 2); $('#detail-json').replaceChildren(pre);
        const applied=detail.applied_config;
        $('.actions',$('#detail-content')).insertAdjacentHTML('afterbegin',L.tpl`<button class="primary small" data-open-change="${detail.id}" ${detail.status!=='active'?'disabled':''}>切换入口与回源</button><button class="secondary small" data-open-remove="${detail.id}">移除管理</button>`);
        $('.hint',$('#detail-content')).textContent=Number(detail.adopted)?L('此记录从 CF 原有配置纳管，后台定期只读检查；原有主机名、回源及验证记录保留外部归属。明确提交配置切换后进入常规管理流程。'):L('回滚优先恢复最近一次入口/回源变更；没有配置变更时撤销原始接入，并移除本面板创建的主机名。');
        const mode=applied.dns_mode??'preferred';
        const origin=applied.origin.source_ip??applied.origin.source_hostname??applied.origin.hostname;
        const route=[];
        if(mode==='preferred'){
            const entry=applied.entry;
            if(entry.hostname)route.push(entry.hostname);
            route.push(entry.kind==='standard'?applied.profile.cname_target:JSON.parse(entry.targets).join(' / '));
        }
        route.push(origin);
        const configTitle=pending?L.tpl`上次生效配置 · 版本 ${detail.config_version}`:L.tpl`当前生效配置 · 版本 ${detail.config_version}`;
        const changeHistory=document.createElement('section');
        changeHistory.innerHTML=L.tpl`<h3>${escapeHtml(configTitle)}</h3><p>${escapeHtml(dnsModeNames[mode])} · ${escapeHtml(route.join(' → '))}</p><h3>配置变更历史</h3>`;
        const history=document.createElement('pre');
        history.className='change-history';
        history.textContent=detail.configuration_changes.map(change=>{
            const status=change===pending?'change_pending':change.status;
            return `#${change.id} ${labels[status]??status}  ${change.created_at}\n${L.message(change.last_error??'')}`;
        }).join('\n')||L('暂无配置变更');
        changeHistory.append(history);$('#detail-content').insertBefore(changeHistory,$('#detail-logs').previousElementSibling);
        renderTaskProgress(detail);
        if(!$('#detail-dialog').open)$('#detail-dialog').showModal();
        if(logs){
            const bounds=dialog.getBoundingClientRect();
            if(before.top<bounds.bottom && before.bottom>bounds.top){
                dialog.scrollTop+=logs.getBoundingClientRect().top-before.top;
            }
            syncLogJobLabels(logs,detail.jobs);
        }else initDomainLogs(detail);
        logDetails.set($('#detail-logs'),detail);
    }
    function renderTaskProgress(detail) {
        const job=detail.jobs[0],root=$('#detail-content');
        if(!job)return;
        const progress=job.progress??{},failure=progress.failure,scope=detail.recovery??{};
        const failed=['failed','needs_attention'].includes(job.status),running=['waiting','queued'].includes(job.status);
        const recover=Boolean(scope.cleanup_job_id),rolled=detail.status==='rolled_back';
        const restored=job.stage==='change_restore'&&job.status==='completed'&&Boolean(job.last_error);
        const actions=$('.actions',root),action=name=>$('[data-domain-action="'+name+'"]',actions);
        const panel=document.createElement('section');
        panel.className='job-progress'+(failed||recover||restored?' is-failed':'');
        const add=(parent,tag,label,cls='')=>{
            const el=document.createElement(tag);
            el.textContent=label;
            if(cls)el.className=cls;
            parent.append(el);return el;
        };
        const header=add(panel,'header','');
        const stage=key=>labels[key]??key;
        add(header,'strong','#'+job.id+' · '+stage(job.stage)+' · '+stage(detail.pending_change_id?'change_pending':job.status));
        const meta=add(panel,'div','','job-meta');
        if(job.progress)for(const part of attemptSummary(progress))add(meta,'span',part);
        if(job.checks||progress.validation_deadline)add(meta,'span',L('验证检查次数')+' '+job.checks);
        if(progress.next_run)add(meta,'span',L('下次执行')+' '+progress.next_run+' UTC');
        if(progress.validation_deadline)add(meta,'span',L('验证截止')+' '+new Date(progress.validation_deadline).toLocaleString());
        // Keep past diagnostics accessible without presenting them as current errors.
        const previous=!job.last_error&&(detail.moved_watch||detail.moved_recovery||running||job.status==='completed'||progress.origin_readback?.status==='abandoned');
        let diagnostics=panel;
        if(previous&&detail.status!=='removing'&&(failure||progress.change_failure||progress.restore_failure||progress.last_https_failure)){
            diagnostics=add(panel,'details','','previous-failures');
            add(diagnostics,'summary',L('历史失败记录'));
        }
        if(detail.status!=='removing'){
            const showFailure=(label,item)=>{
                if(!item)return;
                const parts=[label,item.stage&&stage(item.stage),item.code,L.message(item.message)];
                add(diagnostics,'p',parts.filter(Boolean).join(' · '),previous?'':'record-error');
            };
            if(progress.change_failure||progress.restore_failure){
                showFailure(L('切换失败原因'),progress.change_failure);
                showFailure(L('最近一次回滚失败'),progress.restore_failure);
            }else showFailure(L('最近失败'),failure);
        }
        const lastHttps=progress.last_https_failure;
        if(lastHttps){
            const parts=[L('最近一次 HTTPS 检查失败'),L.message(lastHttps.error)];
            if(lastHttps.curl_errno)parts.push('cURL '+lastHttps.curl_errno);
            if(lastHttps.http_status)parts.push('HTTP '+lastHttps.http_status);
            if(lastHttps.total_ms!=null)parts.push(lastHttps.total_ms+' ms');
            if(lastHttps.checked_at)parts.push(new Date(lastHttps.checked_at).toLocaleString());
            add(diagnostics,'p',parts.join(' · '),'https-failure');
        }
        const attempts=progress.https_attempts??[];
        if(attempts.length){
            const history=add(panel,'details','');
            add(history,'summary',L('HTTPS 检查明细')+' ('+attempts.length+')');
            for(const row of attempts){
                const parts=[stage(row.stage),row.retry?L('短重试'):L('检查'),row.phase];
                if(row.checked_at)parts.unshift(new Date(row.checked_at).toLocaleString());
                if(row.error)parts.push(L.message(row.error));
                if(row.http_status)parts.push('HTTP '+row.http_status);
                if(row.curl_errno)parts.push('cURL '+row.curl_errno);
                for(const [label,key] of [['TCP','connect_ms'],['TLS','tls_ms'],['TTFB','ttfb_ms'],[L('总耗时'),'total_ms']]){
                    if(row[key]!=null)parts.push(label+' '+row[key]+' ms');
                }
                if(row.timeout_seconds)parts.push(L('超时上限')+' '+row.timeout_seconds+' s');
                if(row.cf_ray)parts.push('CF-Ray '+row.cf_ray);
                add(history,'p',parts.filter(Boolean).join(' · '));
            }
        }
        if(recover||rolled){
            for(const el of Array.from(actions.children))el.hidden=true;
            if((failed||scope.can_rebuild)&&action('retry')){
                action('retry').hidden=false;
                action('retry').className='primary small';
                if(rolled)action('retry').textContent=L('重新接入');
                if(job.kind==='rollback')action('retry').textContent=rolled?L('重新接入'):L('重试清理');
            }
            if(recover&&job.kind!=='rollback'){
                action('rollback').hidden=false;
                action('rollback').textContent=L('撤销并清理');
                action('rollback').dataset.cleanup='true';
            }
            const del=add(actions,'button',L('删除记录'),'secondary small delete-failed');
            del.addEventListener('click',()=>busy(del,async()=>{
                if(!window.confirm(rolled?L('移除这条已撤销的本地记录？已恢复的 DNS 不会被删除。'):L('仅撤销本次任务写入的资源，恢复原解析，清理成功后删除本地记录。确认继续？')))return;
                const result=await api('/api/v1/domains/'+detail.id,'DELETE',{mode:'delete_records',expected_version:Number(detail.config_version),expected_job_id:Number(job.id)},{'Idempotency-Key':crypto.randomUUID()});
                $('#detail-dialog').close();toast(result.removed?L('已移除管理'):L('已提交清理，成功后删除记录'));await loadDomains();
            }));
            $('.hint',root).textContent=rolled?L('本次接入已撤销，删除只移除本地记录。'):L('撤销保留本地记录。删除会先完成相同的清理，再移除记录。发现外部改动时会停止。');
            if(recover){
                const counts=(scope.writes??[]).reduce((n,row)=>n+Number(row.total),0);
                const sources=detail.managed_sources.filter(row=>row.state!=='deleted').map(row=>row.hostname);
                add(panel,'p',L('清理范围')+' · '+L('本次 DNS 操作')+' '+counts+' · '+(scope.owned_hostname?L('本次创建的 SaaS 主机名'):L('保留已有主机名'))+(sources.length?' · '+L('回源')+' '+sources.join(', '):''));
            }
        }else{
            for(const [name,enabled] of Object.entries({retry:failed||restored,resume:job.status==='paused',pause:running,cancel:running||job.status==='paused',diagnose:job.status==='completed'&&!restored,rollback:!restored&&job.stage!=='change_restore'&&job.kind!=='remove'})){
                if(action(name))action(name).hidden=!enabled;
            }
            if(job.kind==='rollback'&&(running||job.status==='paused')){
                action('rollback').hidden=true;
                $('[data-open-remove]',actions).hidden=true;
            }
        }
        for(const el of $$('[data-domain-action]',actions)){
            el.dataset.jobId=job.id;el.dataset.jobStatus=job.status;
        }
        const readback=progress.origin_readback;
        if(readback){
            const info=[];
            if(readback.intent_at)info.push(L('记录写入意图')+' '+new Date(readback.intent_at).toLocaleString());
            if(readback.receipt_at)info.push(L('收到成功回执')+' '+new Date(readback.receipt_at).toLocaleString());
            else if(readback.intent_at)info.push(L('未保存成功回执'));
            if(info.length)add(panel,'p',info.join(' · '),'hint origin-write');
            if(readback.recovery_count){
                const why=readback.last_recovery_reason==='write_unconfirmed'?L('写入结果不明确')
                    :readback.last_recovery_reason==='receipt_unverified'?L('收到回执后首次核验未完成'):L('上次只读核验未完成');
                const direction=readback.last_recovery_stage==='change_restore'?L('恢复旧回源'):L('切换回源');
                add(panel,'p',[L('最近恢复'),direction,new Date(readback.last_recovery_at).toLocaleString(),why].join(' · '),'hint origin-recovery');
            }
        }
        if(readback&&!readback.confirmed){
            if(action('rollback'))action('rollback').hidden=true;
            if(job.stage==='change_origin'&&action('cancel'))action('cancel').hidden=true;
            if(readback.status==='abandoned'){
                add(panel,'p',L('已放弃本次变更，继续使用原配置。云端资源已保留。'));
            }else if(readback.rewrite_queued){
                add(panel,'p',L('已授权一次写入，执行前将再次核对云端回源和 SNI。'));
            }else{
                add(panel,'p',L('仅复核回源和 SNI，不会重复写入。')+(readback.next_check?' '+new Date(readback.next_check).toLocaleString():''));
            }
            if(readback.can_review&&failed&&detail.hostname_status!=='moved'&&!detail.moved_recovery&&!detail.moved_watch){
                if(action('retry'))action('retry').textContent=L('只读重试');
                $('[data-open-change]',actions).hidden=true;
                $('.hint',root).textContent=L('只读重试不会补发请求。重新写入或放弃前，请先核对当前值。');
                const box=add(panel,'div','','origin-review');
                const visible=()=>box.isConnected&&$('#detail-dialog').open;
                const options=()=>{
                    box.replaceChildren();
                    const group=add(box,'div','','actions');
                    for(const [key,label] of [['rewrite',L('重新确认并写入')],['abandon',L('放弃本次变更')]]){
                        const button=add(group,'button',label,key==='rewrite'?'primary small':'secondary small');
                        button.dataset.originReview=key;
                        button.addEventListener('click',()=>busy(button,async()=>{
                            for(const el of group.children)el.disabled=true;
                            const note=add(box,'p',L('正在核对云端回源和 SNI…'),'hint');
                            try{
                                const plan=await api('/api/admin/domains/origin/preview','POST',{
                                    domain_id:Number(detail.id),job_id:Number(job.id),action:key
                                });
                                if(!visible()||plan.domain_id!==Number(detail.id)||plan.job_id!==Number(job.id)
                                    ||plan.hostname!==detail.hostname||plan.action!==key)return;
                                box.replaceChildren();
                                add(box,'strong',label+' · '+plan.hostname);
                                const pair=fields=>(fields.custom_origin_server||L('默认回源'))+' · SNI '+(fields.custom_origin_sni||L('未设置'));
                                add(box,'p',L('云端当前值')+'　'+pair(plan.current));
                                add(box,'p',L('本次目标值')+'　'+pair(plan.target));
                                add(box,'p',key==='rewrite'?L('仅授权一次写入。若云端发生变化，将停止执行。'):
                                    L('仅结束本次切换，保留原配置、预检创建的回源和所有云端记录。'),'hint');
                                const buttons=add(box,'div','','actions');
                                const ok=add(buttons,'button',key==='rewrite'?L('确认写入一次'):L('确认放弃'),'primary small');
                                ok.dataset.originConfirm=key;
                                const cancel=add(buttons,'button',L('取消'),'secondary small');
                                cancel.addEventListener('click',options);
                                ok.addEventListener('click',()=>busy(ok,async()=>{
                                    cancel.disabled=true;
                                    try{
                                        await api('/api/admin/domains/origin/confirm','POST',{
                                            action:key,confirm:true,preview_token:plan.preview_token
                                        });
                                    }finally{if(visible())options();}
                                    toast(key==='rewrite'?L('已提交一次回源写入'):L('已放弃本次变更'));
                                    if(visible()){
                                        const fresh=await api('/api/v1/domains/'+detail.id);
                                        if(visible())showDomainDetail(fresh,true);
                                    }
                                    await loadDomains();
                                }));
                            }finally{
                                note.remove();
                                for(const el of group.children)el.disabled=false;
                            }
                        }));
                    }
                };
                options();
            }
        }
        const restore=progress.restore_review;
        if(restore&&failed&&action('retry')){
            const title=L('核对 DNS 恢复结果');
            const description=restore.record_id+'\n'+JSON.stringify(restore.record,null,2);
            add(panel,'strong',title);
            add(panel,'pre',description);
            add(panel,'p',L('回滚请求的响应丢失。请在 Cloudflare 核对记录编号和内容。同名重建的记录请勿确认。'));
            const confirm=add(actions,'button',L('确认恢复结果并继续'),'primary small');
            confirm.dataset.domainId=detail.id;
            confirm.dataset.domainAction='retry';
            confirm.dataset.jobId=job.id;
            confirm.dataset.jobStatus=job.status;
            confirm.dataset.restoreProof=restore.fingerprint;
            confirm.dataset.restorePrompt=title+'\n'+description+'\n'+L('确认这是本次恢复的原解析？');
            action('retry').textContent=L('重新核对');
            const delay=Date.parse(progress.retry_available_at)-Date.now();
            if(delay>0){
                confirm.disabled=true;
                setTimeout(()=>{confirm.disabled=false;},Math.min(delay,10000));
            }
        }
        if(progress.retry_available_at&&action('retry')&&!action('retry').hidden){
            const ms=Date.parse(progress.retry_available_at)-Date.now();
            if(ms>0){
                const retry=action('retry');retry.disabled=true;retry.title=L('刚刚已重试，请在 10 秒后再试');
                setTimeout(()=>{retry.disabled=false;retry.title='';},Math.min(10000,ms));
            }
        }
        if(detail.moved_recovery){
            for(const el of Array.from(actions.children))el.hidden=!(failed&&(el===action('retry')||el===action('cancel')));
            if(failed&&action('cancel'))action('cancel').dataset.stopMoved='1';
            const phases={approved:L('等待核对当前解析'),resuming:L('正在核验主机名和证书，均生效后将等待 120 秒再复查'),switching:L('核对临时解析'),refresh:L('重新验证主机名'),verify:L('等待主机名和证书就绪'),returning:L('核对原 CNAME 的恢复结果'),stabilizing:L('等待 120 秒后只读复查主机名和证书')};
            add(panel,'p',L('主机名恢复')+' · '+(phases[detail.moved_recovery]??L('请核对任务日志')));
            // The normal page refresh is suspended while a dialog is open.
            // Only read local state. A closed or replaced dialog must never be reopened.
            if(running&&job.kind==='change'){
                const visible=()=>panel.isConnected&&$('#detail-dialog').open;
                const check=async()=>{
                    if(!visible())return;
                    if(document.hidden)return schedule();
                    const fresh=await api('/api/v1/domains/'+detail.id);
                    if(!visible()||fresh.id!==detail.id)return;
                    const latest=fresh.jobs[0],same=latest?.id===job.id;
                    if(same&&['waiting','queued'].includes(latest.status)
                        &&(!fresh.moved_recovery||fresh.moved_recovery===detail.moved_recovery)){
                        schedule();
                        return;
                    }
                    showDomainDetail(fresh,true);
                    await loadDomains();
                };
                const schedule=()=>setTimeout(()=>check().catch(error=>{if(visible())toast(error.message,true);}),5000);
                schedule();
            }
        }else if(detail.hostname_status==='moved'||detail.moved_watch){
            if(!Number(detail.hostname_created)||Number(detail.adopted)){
                add(panel,'p',L('SaaS 主机名已移出接入区（moved），外部资源仅可在 Cloudflare 核对'));
            }else if(failed&&['change_diagnose','change_validation','change_origin','change_routing','waiting','routing','diagnose','cleanup'].includes(job.stage)){
                const watch=detail.moved_watch;
                if(!watch&&action('retry')&&!action('retry').hidden){
                    add(panel,'p',L('普通重试会保留当前解析。主机名和证书均生效后，等待 120 秒再复查，通过后才继续原任务。'),'moved-retry-hint');
                }
                const review=add(actions,'button',watch?.status==='ready'?L('继续原任务'):
                    watch?L('重新核对云端状态'):L('预览主机名恢复'),'primary small');
                review.dataset.movedPreview=detail.id;
                const visible=()=>review.isConnected&&$('#detail-dialog').open;
                const refresh=async(poll=false)=>{
                    if(!visible())return;
                    const fresh=await api(`/api/v1/domains/${detail.id}`);
                    if(!visible()||Number(fresh.id)!==Number(detail.id))return;
                    if(poll&&review.disabled){scheduleRefresh();return;}
                    if(poll&&fresh.moved_watch?.status==='waiting'&&fresh.hostname_status===detail.hostname_status
                        &&fresh.ssl_status===detail.ssl_status&&Number(fresh.jobs[0]?.id)===Number(job.id)){
                        scheduleRefresh();
                        return;
                    }
                    showDomainDetail(fresh,true);
                    await loadDomains();
                };
                const scheduleRefresh=()=>setTimeout(()=>{
                    if(!visible())return;
                    if(review.disabled){scheduleRefresh();return;}
                    refresh(true).catch(error=>toast(error.message,true));
                },5000);
                if(watch){
                    if(action('retry'))action('retry').hidden=true;
                    const notices={waiting:L('等待 Cloudflare 验证，后台将自动复查'),ready:L('主机名和证书已生效，可继续原任务'),
                        timeout:L('自动复查已达上限，请重新核对主机名和证书'),blocked:L('自动复查发现配置或资源变化，请重新核对')};
                    add(panel,'p',notices[watch.status]??L('请核对任务日志'),'moved-status');
                    if(watch.status==='waiting')scheduleRefresh();
                }
                review.addEventListener('click',()=>busy(review,async()=>{
                    const plan=await api('/api/admin/domains/moved/preview','POST',{domain_id:Number(detail.id),job_id:Number(job.id)});
                    if(!visible()||Number(plan.job_id)!==Number(job.id)||Number(plan.domain_id)!==Number(detail.id))return;
                    if(plan.mode==='wait'){await refresh();return;}
                    const resume=plan.mode==='continue';
                    const message=resume?[L('主机名和证书已生效，可继续原任务'),plan.hostname,
                        L('保持当前 CNAME')+' '+plan.current,L('确认只读复查 120 秒后继续原任务？')].join('\n\n'):
                        [L('确认重新验证 SaaS 主机名？'),plan.hostname,
                        plan.current===plan.temporary?L('保持当前 CNAME')+' '+plan.current:
                            L('临时切换 CNAME 会影响访问，验证后恢复原目标')+'\n'+plan.current+' → '+plan.temporary+' → '+plan.current,
                        L('检测到外部变更时停止写入，请核对实际解析。')].join('\n\n');
                    if(!window.confirm(message)){if(resume||watch)await refresh();return;}
                    try{
                        await api('/api/admin/domains/moved/confirm','POST',{confirm:true,preview_token:plan.preview_token});
                    }catch(error){
                        if(error.code==='moved_status_changed'){
                            await refresh();
                            toast(error.message);
                            return;
                        }
                        throw error;
                    }
                    if(visible())$('#detail-dialog').close();
                    toast(resume?L('已提交只读复查'):L('主机名恢复已排队'));await loadDomains();
                }));
            }
        }
        const jump=add(actions,'button',L('查看日志'),'secondary small');
        jump.addEventListener('click',()=>{
            const log=$('#detail-logs');log.tabIndex=-1;log.focus();log.scrollIntoView({block:'center'});
        });
        const copy=add(header,'button',L('复制脱敏诊断'),'secondary small');
        copy.addEventListener('click',async()=>{
            // Only fixed metadata. Do not serialize the raw response, DNS, errors, tokens or account.
            const diagnostic=JSON.stringify({version:document.body.dataset.version,domain_id:detail.id,job_id:job.id,
                kind:job.kind,stage:job.stage,status:job.status,mode:detail.dns_mode,checks:job.checks,
                failure_count:progress.failure_count,retries:progress.retry_count,retry_limit:progress.retry_limit,
                retry_pending:progress.retry_pending,next_run_utc:progress.next_run,
                deadline:progress.validation_deadline,failed_stage:failure?.stage,error_code:failure?.code,
                provider_code:failure?.provider_code,failed_at:failure?.at,attempt:failure?.attempt,
                change_error_code:progress.change_failure?.code,restore_error_code:progress.restore_failure?.code,
                restore_provider_code:progress.restore_failure?.provider_code,
                last_https_failure:lastHttps,https_attempts:attempts,
                hostname_status:detail.hostname_status,ssl_status:detail.ssl_status,cleanup:detail.cleanup_status},null,2);
            try{await navigator.clipboard.writeText(diagnostic);copy.textContent=L('已复制');}
            catch{
                const area=$('textarea',panel)??add(panel,'textarea','');area.readOnly=true;area.value=diagnostic;
                area.setAttribute('aria-label',L('脱敏诊断'));area.focus();area.select();
            }
        });
        actions.insertAdjacentElement('afterend',panel);
    }
    function logJobLabel(task){
        // Keep status visible when a narrow native select clips the end of a long stage.
        return '#'+task.id+' · '+(labels[task.status]??task.status)+' · '+(labels[task.stage]??task.stage);
    }
    function syncLogJobLabels(root,tasks){
        const select=$('#detail-log-job',root);
        for(const task of tasks){
            const option=$('option[value="'+task.id+'"]',select),label=logJobLabel(task);
            if(option){
                if(option.textContent!==label)option.textContent=label;
            }else{
                const before=Array.from(select.options).find(o=>o.value==='other'||(o.value&&Number(o.value)<task.id));
                select.add(new Option(label,task.id),before);
            }
        }
        select.title=select.selectedOptions[0].textContent;
    }
    // The original pager never advances its upper bound. New entries have their
    // own pager, bounded at the latest ID the reader explicitly chose to load.
    function watchNewLogs(root,filters,render,perPage,baseline) {
        const button=$('#detail-log-new',root), updates=$('#detail-log-updates',root);
        const rows=$('#detail-log-new-rows',root), summary=$('#detail-log-new-page',root);
        const prev=$('#detail-log-new-prev',root), next=$('#detail-log-new-next',root);
        const errorLine=$('#detail-log-new-error',root), dialog=$('#detail-dialog');
        const history=$('#detail-log-history',root);
        let loaded=baseline, offered=baseline, page=1, pages=1, timer, request;
        const active=()=>root.isConnected && dialog.open && !request?.signal.aborted;
        function schedule() {
            timer=setTimeout(poll,5000);
        }
        async function poll() {
            if(!active())return;
            if(document.hidden)return schedule();
            const current=request=new AbortController();
            try {
                const detail=logDetails.get(root);
                const {domain_id,...scope}=filters;
                const query=new URLSearchParams({...scope,after_id:loaded});
                const count=await api('/api/admin/domains/'+domain_id+'/log-updates?'+query,'GET',undefined,{},current.signal);
                if(current.signal.aborted || !active())return;
                if(count.total){
                    offered=count.latest_id;
                    const label=count.total===1?L('有 1 条新日志'):L.tpl`有 ${count.total} 条新日志`;
                    if(button.textContent!==label)button.textContent=label;
                    button.hidden=false;
                }
                // A task can finish without producing an event matching the current filter.
                // Discard labels from a poll started before a newer detail rendering.
                if(logDetails.get(root)!==detail)return;
                syncLogJobLabels(root,count.jobs);
                const previous=detail.jobs[0], latest=count.jobs[0];
                if(!latest || detail.moved_recovery || detail.moved_watch)return;
                const origin=previous?.progress?.origin_readback;
                const rechecking=!origin?.confirmed&&['change_origin','change_restore'].includes(previous?.stage)
                    &&['waiting','queued'].includes(previous?.status);
                if(!rechecking&&previous?.id===latest.id && previous.stage===latest.stage && previous.status===latest.status)return;
                const fresh=await api('/api/v1/domains/'+domain_id,'GET',undefined,{},current.signal);
                if(!current.signal.aborted && active() && logDetails.get(root)===detail && fresh.id===domain_id){
                    showDomainDetail(fresh,true);
                }
            } catch {
                // A missed count can wait for the next poll. Keep the last offer and the reader's place.
            } finally {
                if(!current.signal.aborted && active())schedule();
            }
        }
        async function load(target,upper) {
            clearTimeout(timer);
            request?.abort();
            const current=request=new AbortController();
            const query=new URLSearchParams({...filters,after_id:baseline,max_id:upper,page:target,per_page:perPage});
            button.disabled=prev.disabled=next.disabled=true;
            errorLine.hidden=true;
            rows.setAttribute('aria-busy','true');
            try {
                const result=await api('/api/v1/logs?'+query,'GET',undefined,{},current.signal);
                if(current.signal.aborted || !active())return;
                rows.replaceChildren(...result.items.map(render));
                page=target;
                pages=Math.max(1,Math.ceil(result.total/perPage));
                summary.textContent=L.tpl`第 ${page} / ${pages} 页 · 共 ${result.total} 条`;
                loaded=upper;
                button.hidden=loaded===offered;
                updates.hidden=false;
                updates.open=true;
                // Only retire an empty baseline after the first successful load.
                history.hidden=baseline===0 && result.items.length>0;
                rows.scrollTop=0;
            } catch (error) {
                if(current.signal.aborted || !active())return;
                errorLine.textContent=L('日志加载失败')+' · '+error.message;
                errorLine.hidden=false;
            } finally {
                if(!current.signal.aborted && active()){
                    rows.removeAttribute('aria-busy');
                    button.disabled=false;
                    prev.disabled=page<=1;
                    next.disabled=page>=pages;
                    schedule();
                }
            }
        }
        button.onclick=()=>load(1,offered);
        prev.onclick=()=>load(page-1,loaded);
        next.onclick=()=>load(page+1,loaded);
        schedule();
        return ()=>{
            clearTimeout(timer);
            request?.abort();
            button.onclick=prev.onclick=next.onclick=null;
            button.disabled=updates.open=false;
            history.hidden=false;
            updates.hidden=button.hidden=errorLine.hidden=true;
            button.textContent=summary.textContent=errorLine.textContent='';
            rows.removeAttribute('aria-busy');
            rows.replaceChildren();
        };
    }
    function initDomainLogs(detail) {
        const dialog=$('#detail-dialog'), root=$('#detail-logs');
        root.append($('#domain-log-template').content.cloneNode(true));
        const job=$('#detail-log-job',root), errors=$('#detail-log-errors',root);
        const search=$('#detail-log-search',root), number=$('input',search);
        const rows=$('#detail-log-rows',root), summary=$('#detail-log-page',root);
        const prev=$('#detail-log-prev',root), next=$('#detail-log-next',root);
        const refresh=$('#detail-log-refresh',root), retry=$('#detail-log-retry',root);
        const perPage=30;
        let page=1, maxId, request, stopWatching;

        // Details include the latest 30 jobs. Older IDs can also come from the log or manual input.
        syncLogJobLabels(root,detail.jobs);
        function selectTask(id) {
            if (!Array.from(job.options).some(option=>option.value===String(id))) {
                job.add(new Option('#'+id,id),job.options.length-1);
            }
            job.value=String(id);
            reset();
            job.focus();
        }
        function render(item) {
            const row=document.createElement('div'), head=document.createElement('div');
            const event=document.createElement('code'), message=document.createElement('p');
            row.dataset.logId=item.id;
            head.className='log-meta';
            event.textContent=item.event;
            event.dataset.event=item.event;
            head.append(item.created_at+' UTC',event);
            if (item.job_id) {
                const link=document.createElement('button');
                link.type='button';link.className='text-button';
                link.textContent='#'+item.job_id;
                link.title=L('按任务筛选');
                link.addEventListener('click',()=>selectTask(item.job_id));
                head.append(link);
            }
            message.textContent=L.message(item.message);
            row.append(head,message);
            return row;
        }
        function notice(message) {
            const line=document.createElement('div');
            line.className='muted';line.textContent=message;
            rows.replaceChildren(line);
        }
        async function load(target) {
            request?.abort();
            const current=new AbortController();
            request=current;
            const filters={domain_id:detail.id};
            if (job.value) filters.job_id=job.value;
            if (errors.checked) filters.errors_only='1';
            const query=new URLSearchParams({...filters,page:target,per_page:perPage});
            if (maxId) query.set('max_id',maxId);
            prev.disabled=next.disabled=true;
            retry.hidden=true;
            rows.setAttribute('aria-busy','true');
            summary.textContent=L('读取中');
            try {
                const result=await api('/api/v1/logs?'+query,'GET',undefined,{},current.signal);
                if (current.signal.aborted || !root.isConnected || !dialog.open) return;
                // Anchor navigation to the first result until refresh or a filter change.
                maxId??=result.items[0]?.id??0;
                stopWatching??=watchNewLogs(root,filters,render,perPage,maxId);
                page=target;
                if (result.items.length) rows.replaceChildren(...result.items.map(render));
                else notice(job.value || errors.checked ? L('没有符合条件的日志') : L('暂无日志'));
                rows.scrollTop=0;
                const pages=Math.max(1,Math.ceil(result.total/perPage));
                summary.textContent=L.tpl`第 ${page} / ${pages} 页 · 共 ${result.total} 条`;
                prev.disabled=page<=1;
                next.disabled=page>=pages;
            } catch (error) {
                if (current.signal.aborted || !root.isConnected || !dialog.open) return;
                notice(error.message);
                summary.textContent=L('日志加载失败');
                retry.hidden=false;
                retry.onclick=()=>load(target);
            } finally {
                if (request===current) rows.removeAttribute('aria-busy');
            }
        }
        function reset() {
            stopWatching?.();
            stopWatching=undefined;
            maxId=undefined;
            job.title=job.selectedOptions[0].textContent;
            search.hidden=job.value!=='other';
            refresh.disabled=!search.hidden;
            rows.replaceChildren();
            if (!search.hidden) {
                request?.abort();
                prev.disabled=next.disabled=true;
                retry.hidden=true;
                summary.textContent='';
                number.focus();
                return;
            }
            load(1);
        }
        job.addEventListener('change',reset);
        errors.addEventListener('change',reset);
        refresh.addEventListener('click',reset);
        search.addEventListener('submit',event=>{
            event.preventDefault();
            selectTask(number.value);
            number.value='';
        });
        prev.addEventListener('click',()=>load(page-1));
        next.addEventListener('click',()=>load(page+1));
        dialog.addEventListener('close',()=>{
            request?.abort();
            stopWatching?.();
        },{once:true});
        load(1);
    }
    async function loadLogs() {
        const data = await api('/api/v1/logs?'+new URLSearchParams({per_page:100,page:logPage,...logFilters}));logTotal=data.total;
        $('#logs-rows').innerHTML = data.items.map(item => {
            const operation=item.event==='dns.recovery'&&/^DNS #([0-9]+) /.exec(item.message);
            const task=operation?`<button type="button" class="secondary small" data-dns-operation="${operation[1]}">${escapeHtml(L('查看任务'))} #${operation[1]}</button>`
                :`${escapeHtml(item.domain_id ?? '—')} / ${escapeHtml(item.job_id ?? '—')}`;
            return `<tr><td>${escapeHtml(item.created_at)}</td><td>${escapeHtml(item.actor)}</td><td><code>${escapeHtml(item.event)}</code></td><td>${escapeHtml(L.message(item.message))}</td><td>${task}</td></tr>`;
        }).join('') || L('<tr><td colspan="5" class="muted">还没有操作记录。</td></tr>');
        $('#logs-page').textContent=L.tpl`第 ${logPage} 页 · 共 ${data.total} 条`;$('#logs-prev').disabled=logPage<=1;$('#logs-next').disabled=logPage*100>=data.total;
    }
    async function loadTokens() {
        const data = await api('/api/admin/tokens');
        $('#tokens-list').innerHTML = data.items.map(item => L.tpl`<div class="list-item"><strong>${escapeHtml(item.name)}</strong><p>${escapeHtml(JSON.parse(item.scopes).join(' · '))}<br>有效期：${escapeHtml(item.expires_at ?? L('未设定'))} · 最近使用：${escapeHtml(item.last_used_at ?? L('尚未使用'))}</p>${item.revoked_at ? L('<span class="badge">已撤销</span>') : L.tpl`<button class="secondary small" data-revoke="${item.id}">撤销 Key</button>`}</div>`).join('') || empty;
    }
    function page(name, preserveZone = false, restore = null) {
        if (!titles[name]) return;
        // A stale #zones/... fragment would take precedence over the scan on reload.
        if(name==='inventory'&&location.hash)history.pushState(null,'',location.pathname+location.search);
        if(name==='domains'&&!preserveZone){
            resetZone(0);
            if(location.hash)history.pushState(null,'',location.pathname+location.search);
        }
        if(name!=='domains')clearSelection();
        if(name!=='inventory'&&currentPage==='inventory'){
            pauseInventory();
            rememberInventory();
            inventoryRevision++;
        }
        currentPage = name;
        $$('.page-section').forEach(element => element.hidden = element.id !== `page-${name}`);
        $$('[data-page]').forEach(button => button.classList.toggle('selected', button.dataset.page === name||(['profiles','origins'].includes(name)&&button.dataset.page==='accounts')));
        $('#page-title').textContent = titles[name][0]; renderBreadcrumb(name); $('#page-description').textContent = titles[name][1];
        $('#new-domain').hidden = name !== 'domains';
        busy(null, async () => {
            if(name==='domains')await loadDomains();
            if(name==='entries')await loadConfig();
            if(name==='logs')await loadLogs();
            if(name==='tokens')await loadTokens();
            if(name==='inventory'){
                if(restore)await resumeInventory(restore.id,restore.active,restore.attempts);
                else await loadInventory();
            }
            if(name==='settings')await loadPanelSettings();
        });
    }
    function panelUrlLink(){
        const link=$('#panel-url-open');link.hidden=true;link.removeAttribute('href');
        try{const url=new URL($('#panel-app-url').value.trim());if(['http:','https:'].includes(url.protocol)&&!url.username&&!url.password&&!url.search&&!url.hash&&url.pathname==='/'){link.href=url.href;link.hidden=false;}}catch{}
    }
    async function loadPanelSettings(){
        if(panelSettingsSaving)return;
        const sequence=++panelSettingsLoad,input=$('#panel-app-url'),button=$('button.primary',$('#panel-settings-form'));
        input.disabled=true;button.disabled=true;$('#panel-settings-status').textContent=L('正在读取面板访问地址…');
        try{const result=await api('/api/admin/panel-settings');if(sequence!==panelSettingsLoad)return;panelSettingsExpected=result.app_url;input.value=result.app_url;button.disabled=false;$('#panel-settings-status').textContent='';panelUrlLink();}
        catch(error){if(sequence===panelSettingsLoad)$('#panel-settings-status').textContent=L('读取失败');throw error;}
        finally{if(sequence===panelSettingsLoad)input.disabled=false;}
    }
    $('#panel-app-url').addEventListener('input',panelUrlLink);
    $('#panel-settings-refresh').addEventListener('click',()=>busy($('#panel-settings-refresh'),loadPanelSettings));
    $('#panel-settings-form').addEventListener('submit',async event=>{
        event.preventDefault();if(panelSettingsExpected===null||panelSettingsSaving||$('#panel-app-url').disabled)return;
        const form=event.currentTarget,input=$('#panel-app-url'),requested=input.value;
        panelSettingsSaving=true;input.disabled=true;$('#panel-settings-refresh').disabled=true;$('#panel-settings-status').textContent='';
        try{await busy($('button.primary',form),async()=>{
            const result=await api('/api/admin/panel-settings','PATCH',{app_url:requested,expected_app_url:panelSettingsExpected});
            panelSettingsExpected=result.app_url;if(input.value===requested)input.value=result.app_url;panelUrlLink();
            $('#panel-settings-status').textContent=result.changed?L('面板访问地址已保存。请从新地址访问并重新登录。'):L('面板访问地址没有变化');
            toast(result.changed?L('面板访问地址已保存'):L('面板访问地址没有变化'));
        });}finally{panelSettingsSaving=false;input.disabled=false;$('#panel-settings-refresh').disabled=false;}
    });
    $('#profile-account').addEventListener('change',()=>{linkedOptions();readSaas();}); $('#domain-profile').addEventListener('change', linkedOptions);
    $('#profile-zone').addEventListener('change',readSaas);
    $('#profile-discover').addEventListener('click',readSaas);
    $('#profile-candidates').addEventListener('change',()=>{$('[name="cname_target"]',$('form[data-resource="profiles"]')).value=$('#profile-candidates').value;});
    $('[name="cname_target"]',$('form[data-resource="profiles"]')).addEventListener('input',()=>{$('#profile-candidates').required=false;});
    $('#log-filter-form').addEventListener('submit',event=>{event.preventDefault();logFilters=fields(event.currentTarget);for(const key of ['since','until'])if(logFilters[key])logFilters[key]=new Date(logFilters[key]).toISOString();logPage=1;busy(null,loadLogs);});
    $('#logs-prev').addEventListener('click',()=>{if(logPage>1){logPage--;busy(null,loadLogs);}});$('#logs-next').addEventListener('click',()=>{if(logPage*100<logTotal){logPage++;busy(null,loadLogs);}});
    $('#domain-prev').addEventListener('click', () => { if (domainPage > 1) { domainPage--; busy(null, loadDomains); } });
    $('#domain-next').addEventListener('click', () => { if (domainPage * 50 < domainTotal) { domainPage++; busy(null, loadDomains); } });

    let zoneAccountRevision=0,zoneInfoId=0,zoneCreateRequest=null;
    function selectZoneAccount(){
        const manual=$('#zone-cloud-account').value==='manual';
        $('#zone-account-id-label').hidden=!manual;
        $('#zone-account-id').readOnly=!manual;
        if(!manual)$('#zone-account-id').value=$('#zone-cloud-account').value;
    }
    async function loadZoneAccounts(){
        const revision=++zoneAccountRevision,credential=$('#zone-credential').value;
        $('#zone-account-id').value='';$('#zone-cloud-account').innerHTML=L('<option value="manual">手动填写 Account ID</option>');selectZoneAccount();
        if(!credential){$('#zone-create-submit').disabled=true;$('#zone-create-status').textContent=L('请选择有效的 Cloudflare 账号');return;}
        $('#zone-create-submit').disabled=true;$('#zone-create-status').textContent=L('正在读取 Cloudflare 账号…');
        try{
            const result=await api(`/api/admin/accounts/${credential}/cloudflare-accounts`);
            if(revision!==zoneAccountRevision)return;
            $('#zone-cloud-account').innerHTML=result.items.map(item=>`<option value="${escapeHtml(item.id)}">${escapeHtml(item.name)} · ${escapeHtml(item.id)}</option>`).join('')+L('<option value="manual">手动填写 Account ID</option>');
            selectZoneAccount();
            $('#zone-create-status').textContent=result.demo?L('演示模式不能在 Cloudflare 创建主域名'):(result.items.length?L('请选择目标账号并填写主域名。'):L('未读取到目标账号，可手动填写 Cloudflare Account ID。'));
        }catch(error){if(revision===zoneAccountRevision)$('#zone-create-status').textContent=error.message;}
        finally{if(revision===zoneAccountRevision)$('#zone-create-submit').disabled=Boolean(config.demo);}
    }
    async function openZoneCreate(){
        await loadConfig();
        const accounts=config.accounts.filter(account=>Number(account.active));
        if(!accounts.length){page('accounts');toast(L('请先添加 Cloudflare 账号'));return;}
        const form=$('#zone-create-form');form.reset();zoneCreateRequest=null;
        options($('#zone-credential'),accounts);
        if(accounts.some(account=>Number(account.id)===zoneAccountFilter))$('#zone-credential').value=String(zoneAccountFilter);
        $('#zone-create-dialog').showModal();await loadZoneAccounts();
    }
    function renderZoneInfo(result){
        zoneInfoId=Number(result.id);$('#zone-info-name').textContent=result.name;
        const state={active:L('Zone 正常'),pending:L('等待 NS 生效'),initializing:L('初始化中'),moved:L('NS 已移出 Cloudflare'),deactivated:L('已停用')};
        $('#zone-info-status').textContent=(result.created===true?L('主域名已创建。'):result.created===false?L('已复用 Cloudflare 现有主域名。'):'')+(state[result.status]??result.status);
        $('#zone-name-servers').textContent=result.name_servers.join('\n')||L('当前没有分配的 NS，请在 Cloudflare 核对 Zone 类型和状态。');
    }
    $('#zone-credential').addEventListener('change',()=>busy(null,loadZoneAccounts));
    $('#zone-cloud-account').addEventListener('change',selectZoneAccount);
    $('#zone-create-form').addEventListener('submit',event=>{
        event.preventDefault();const form=event.currentTarget;
        busy($('#zone-create-submit'),async()=>{
            const payload={account_id:$('#zone-credential').value,cf_account_id:$('#zone-account-id').value.trim(),name:$('[name="name"]',form).value.trim()};
            const fingerprint=JSON.stringify(payload);
            if(zoneCreateRequest?.fingerprint!==fingerprint)zoneCreateRequest={fingerprint,key:crypto.randomUUID()};
            $('#zone-create-fields').disabled=true;
            try{
                const result=await api('/api/admin/zones','POST',payload,{'Idempotency-Key':zoneCreateRequest.key});
                await loadConfig();await loadDomains();
                $('#zone-create-dialog').close();renderZoneInfo(result);$('#zone-info-dialog').showModal();
            }finally{$('#zone-create-fields').disabled=false;}
        });
    });
    $('#zone-info-refresh').addEventListener('click',event=>busy(event.currentTarget,async()=>{
        const id=zoneInfoId,result=await api(`/api/admin/zones/${id}/details`);
        if(id!==zoneInfoId)return;
        renderZoneInfo(result);await loadConfig();await loadDomains();
    }));
    $('#zone-info-open').addEventListener('click',()=>{$('#zone-info-dialog').close();location.hash=`zones/${zoneInfoId}`;});
    $('#zone-info').addEventListener('click',event=>busy(event.currentTarget,async()=>{
        const result=await api(`/api/admin/zones/${selectedZoneId}/details`);renderZoneInfo(result);$('#zone-info-dialog').showModal();
    }));
    $$('[data-create-zone]').forEach(button=>button.addEventListener('click',()=>busy(null,openZoneCreate)));

    $('#new-domain').addEventListener('click', () => {
        if(selectedZoneId){busy(null,()=>openRecord());return;}busy(null,openZoneCreate);
    });
    $('#bulk-domain').addEventListener('click', () => {
        const form=$('#domain-form');
        for(const field of ['profile_id','dns_account_id','entry_id']) if(config.defaults[field]) $(`[name="${field}"]`,form).value=config.defaults[field];
        linkedOptions(); if(config.defaults.origin_id) $('[name="origin_id"]',form).value=config.defaults.origin_id;
        const zone=zoneItems.find(z=>Number(z.id)===selectedZoneId);if(zone)$('[name="dns_account_id"]',form).value=zone.account_id;
        fillCheck(form,config.defaults.check);
        $('#domain-dialog').showModal();
    });
    $('#back-zones').addEventListener('click',()=>page('domains'));
    $('#sync-zone-dns').addEventListener('click',event=>busy(event.currentTarget,async()=>{
        const zone=selectedZoneId;
        dnsSyncTimes.set(Number(zone),Date.now());
        $('#zone-dns-sync-state').textContent=L('读取中');
        let result;
        try{result=await api(`/api/admin/zones/${zone}/dns-sync`,'POST',{});}
        finally{if(zone===selectedZoneId)await loadDomains();}
        if(zone===selectedZoneId)toast(L.message(result.message)+L.tpl`（${result.count} 条）`+
            (result.retries?' · '+L.tpl`自动重试 ${result.retries} 次`:''));
    }));
    $$('#breadcrumb-home, #breadcrumb-domains').forEach(link => link.addEventListener('click', event => {
        if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        page('domains');
    }));
    window.addEventListener('hashchange',()=>{
        resetZone(Number(location.hash.match(/^#zones\/(\d+)$/)?.[1]??0));
        page('domains',true);
    });
    $('#zone-search').addEventListener('input',renderZones);
    $('#dns-account-filter').addEventListener('change',()=>{
        zoneAccountFilter=Number($('#dns-account-filter').value)||0;
        rememberZoneAccount(zoneAccountFilter);
        clearSelection();
        const zone=zoneItems.find(item=>Number(item.id)===selectedZoneId);
        if(zone&&zoneAccountFilter&&Number(zone.account_id)!==zoneAccountFilter){page('domains');return;}
        renderZoneSources();renderZones();
    });
    $('#dns-zone-switch').addEventListener('change',()=>{
        const id=Number($('#dns-zone-switch').value)||0;if(id===selectedZoneId)return;
        if(id){location.hash=`zones/${id}`;}else{page('domains');}
    });
    $('#record-search-form').addEventListener('submit',event=>{event.preventDefault();clearSelection();recordSearch=$('[name="search"]',event.currentTarget).value;domainPage=1;busy(null,loadDomains);});
    $('#clear-selection').addEventListener('click',clearSelection);
    $('#select-page').addEventListener('change',event=>{try{for(const id of visibleRecords.keys())selectRecord(id,event.currentTarget.checked);}catch(error){toast(error.message,true);}updateSelection();});
    document.addEventListener('change',event=>{const input=event.target;if(!input.matches('[data-record-select]'))return;try{selectRecord(input.dataset.recordSelect,input.checked);}catch(error){toast(error.message,true);}updateSelection();});
    $$('[data-bulk-mode]').forEach(button=>button.addEventListener('click',()=>busy(null,()=>openBulk('set_mode',button.dataset.bulkMode))));
    $('#bulk-delete').addEventListener('click',()=>busy(null,()=>openBulk('delete')));
    $('#bulk-delete-mode').addEventListener('change',previewBulk);$('#bulk-preview').addEventListener('click',previewBulk);
    $('#bulk-dialog').addEventListener('cancel',event=>{if(bulkBusy)event.preventDefault();});
    $('#bulk-confirm').addEventListener('click',async()=>{
        const context=bulkContext;if(bulkBusy||!context?.ready.length||context.submitted||needsAcknowledgement())return;setBulkBusy(true);
        try{
            const payload={...context.payload,records:confirmedRows(context),preview:false};
            const result=await api(`/api/v1/zones/${context.zoneId}/records/bulk`,'POST',payload,{'Idempotency-Key':context.key});
            const submitted=new Map(result.items.map(item=>[item.id,item]));const items=context.previewItems.map(item=>submitted.get(item.id)??item);context.submitted=true;renderBulk(items,true);
            for(const item of items)if(item.status!=='failed')selectedRecords.delete(String(item.id));
            $('#bulk-title').textContent=L('批量操作提交结果');$('#bulk-description').textContent=L.tpl`批次 ${result.batch_id}。排队表示已提交后台任务，实际执行结果可在记录详情和日志中查看。`;
            toast(L.tpl`批量操作已提交：${result.summary.queued} 个任务，${items.filter(item=>item.status==='failed').length} 条待处理`);await loadDomains();
        }catch(error){toast(context.submitted?L('操作已提交，但刷新列表失败：')+error.message:error.message+L('；可重试提交，同一批次不会重复创建任务'),true);}
        finally{setBulkBusy(false);}
    });
    $('#record-profile').addEventListener('change',()=>{recordOrigins();recordPreview();});
    $('#record-type').addEventListener('change',recordPreview);$('#record-entry').addEventListener('change',recordPreview);
    $('#record-origin').addEventListener('change',recordPreview);
    $('[name="source_ip"]',$('#record-form')).addEventListener('input',recordPreview);
    $('[name="source_hostname"]',$('#record-form')).addEventListener('input',recordPreview);
    $('#record-prefix').addEventListener('input',recordPreview);
    $('[name="replace_existing"]',$('#record-form')).addEventListener('change',recordPreview);
    $('#record-form').addEventListener('submit',event=>{event.preventDefault();const form=event.currentTarget;busy($('button.primary',form),async()=>{const data=fields(form),id=data.domain_id;delete data.domain_id;
        if(!data.source_prefix?.trim())delete data.source_prefix;
        if(data.type==='auto')data.type=data.source_ip.includes(':')?'AAAA':'A';
        if(data.type==='preset'){delete data.source_ip;delete data.source_hostname;}
        if(data.source_ip&&(data.type==='AAAA')!==data.source_ip.includes(':'))throw new Error(L('回源类型与源站 IP 不匹配'));
        let changed=true;
        if(id){delete data.name;delete data.profile_id;const result=await api(`/api/v1/domains/${id}`,'PATCH',data,{'Idempotency-Key':crypto.randomUUID()});changed=result.changed;}
        else{
            delete data.expected_version;
            const created=await api(`/api/v1/zones/${selectedZoneId}/records`,'POST',data,{'Idempotency-Key':crypto.randomUUID()});
            if(created?.items?.[0]?.reused){$('#record-dialog').close();toast(L('该记录已有相同配置，未重复提交任务'));await loadDomains();return;}
        }
        $('#record-dialog').close();toast(id?(changed?L('记录修改已提交，后台将检查并切换回源'):L('配置没有变化')):L('记录已保存，后台将自动完成接入'));await loadConfig();await loadDomains();});});
    async function exportFile(zone){const doc=await api('/api/admin/export'+(zone?`?zone_id=${zone}`:''));const url=URL.createObjectURL(new Blob([JSON.stringify(doc,null,2)],{type:'application/json'}));const link=document.createElement('a');link.href=url;link.download=`cf-saas-panel-${zone?'zone-'+zone:'all'}-${new Date().toISOString().slice(0,10)}.json`;document.body.append(link);link.click();link.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);toast(L('导出完成，文件不含 Token、密码与 API Key'));}
    $('#export-zone').addEventListener('click',e=>busy(e.currentTarget,()=>exportFile(selectedZoneId)));
    function invalidateImport(){importRevision++;importRequest=null;$('#commit-import').disabled=true;$('#import-preview').hidden=true;}
    $('#import-form').addEventListener('change',invalidateImport);
    $('#import-file').addEventListener('change',event=>busy(null,async()=>{invalidateImport();importDocument=null;$('#import-bindings').replaceChildren();const file=event.currentTarget.files[0];if(!file)return;if(file.size>950000)throw new Error(L('导入文件不超过 950 KB，请按主域名分批导出'));const doc=JSON.parse(await file.text());if(doc.format!=='cf-saas-panel'||![1,2,3,4,5].includes(doc.format_version)||!Array.isArray(doc.accounts))throw new Error(L('请选择面板导出的格式版本 1 / 2 / 3 / 4 / 5 JSON 文件'));importDocument=doc;
        $('#import-defaults').disabled=!doc.defaults;$('#import-defaults').checked=false;
        $('#import-bindings').innerHTML=doc.accounts.map((a,index)=>L.tpl`<label>导入账号 ${escapeHtml(a.name)} → 本地账号<select data-import-account="${escapeHtml(a.ref)}" id="import-account-${index}" required><option value="">请选择绑定账号</option>${config.accounts.filter(r=>Number(r.active)).map(r=>`<option value="${r.id}">${escapeHtml(r.name)}</option>`).join('')}</select></label>`).join('');
        doc.accounts.forEach((a,index)=>{const matched=config.accounts.filter(r=>r.name===a.name&&Number(r.active));if(matched.length===1)$(`#import-account-${index}`).value=matched[0].id;});
    }));
    $('#import-form').addEventListener('submit',event=>{event.preventDefault();busy($('#preview-import'),async()=>{invalidateImport();const revision=importRevision;if(!importDocument)throw new Error(L('请先选择导入文件'));const bindings=Object.fromEntries($$('[data-import-account]').map(s=>[s.dataset.importAccount,Number(s.value)]));const request={document:importDocument,account_bindings:bindings,apply_defaults:$('#import-defaults').checked};const result=await api('/api/admin/import','POST',{...request,preview:true});if(revision!==importRevision)return;importRequest=request;$('#import-preview').textContent=L.tpl`检查通过\n新增 CF SaaS服务设置 ${result.created.profiles} · 入口 ${result.created.entries} · 回源 ${result.created.origins}\n新建接入任务 ${result.new_tasks} · 复用已有记录 ${result.reused}\n默认配置：${request.apply_defaults?L('导入'):L('保留本地')}\n\n${result.records.slice(0,30).map(r=>`${r.hostname} · ${r.reused?L('复用'):L('待接入')}`).join('\n')}${result.records.length>30?'\n…':''}\n\n确认导入后，后台将自动执行新建的接入任务。`;$('#import-preview').hidden=false;$('#commit-import').disabled=false;});});
    $('#commit-import').addEventListener('click',event=>busy(event.currentTarget,async()=>{if(!importRequest)throw new Error(L('请先检查并预览'));const result=await api('/api/admin/import','POST',{...importRequest,preview:false},{'Idempotency-Key':crypto.randomUUID()});invalidateImport();$('#import-dialog').close();toast(L.tpl`导入完成，新建 ${result.new_tasks} 个接入任务`);await loadConfig();await loadDomains();}));
    $('#refresh').addEventListener('click', event => busy(event.currentTarget, refreshPanel));
    $('#logout').addEventListener('click', () => busy(null, async () => { pauseInventory();rememberInventory();await api('/logout', 'POST', {}); location.assign('/login'); }));
    $$('form[data-resource]').forEach(form => form.addEventListener('submit', event => {
        event.preventDefault(); busy($('button.primary', form), async () => {
            const resource = form.dataset.resource; const data=fields(form);
            const editing=form.dataset.editId||(resource==='profiles'?config.profiles.find(profile=>String(profile.account_id)===String(data.account_id)&&profile.zone_id===data.zone_id)?.id:null);
            if(resource==='profiles'){
                if(!data.name||!data.fallback_origin)$('#profile-manual').open=true;
                if(!form.reportValidity())return;
            }
            const makeDefault=resource==='entries'&&$('[name="make_default"]',form).checked;delete data.make_default;
            if(resource==='entries'){
                const first=data.targets.trim().split(/[\s,]+/)[0]??'';
                if(data.kind==='auto')data.kind=first.includes(':')||/^\d{1,3}(\.\d{1,3}){3}$/.test(first)?'ip':'cname';
                if(data.kind!=='standard'&&!first)throw new Error(L('请填写一个优选域名，或至少一个优选 IP。'));
                const count=data.targets.trim().split(/[\s,]+/).filter(Boolean).length;
                if(!data.name.trim())data.name=($('#entry-use-alias').checked?entryHostname():(data.kind==='standard'?L('CF标准接入'):(data.kind==='ip'&&count>1?L.tpl`IP组（${count} 个） · ${first}`:first))).slice(0,100);
            }
            const result = await api(`/api/admin/${resource}${editing?'/'+editing:''}`,editing?'PATCH':'POST',data);
            resetEditor(form); await loadConfig();
            if (resource === 'accounts'&&Number(config.accounts.find(row=>Number(row.id)===Number(result.id))?.active)) {
                await api(`/api/admin/accounts/${result.id}/sync`, 'POST', {}); await loadConfig();
                await startInventory();
            }
            if(resource==='profiles'&&!config.defaults.profile_id){
                const fallback=config.origins.find(origin=>Number(origin.profile_id)===Number(result.id)&&origin.mode==='fallback');
                const defaults={profile_id:result.id,origin_id:fallback?.id??null};
                if(!config.defaults.dns_account_id)defaults.dns_account_id=Number(data.account_id);
                await api('/api/admin/defaults','PATCH',defaults);await loadConfig();
            }
            if(makeDefault){await api('/api/admin/defaults','PATCH',{entry_id:result.id});await loadConfig();}
            toast(L('配置已保存'));
        });
    }));
    $$('form[data-resource]').forEach(form=>form.insertAdjacentHTML('beforeend',L(' <button type="button" class="secondary" data-cancel-edit hidden>取消编辑</button>')));
    $('#default-profile').addEventListener('change',()=>options($('#default-origin'),config.origins.filter(r=>Number(r.active)&&String(r.profile_id)===$('#default-profile').value)));
    $('#defaults-form').addEventListener('submit',event=>{event.preventDefault();busy($('button.primary',event.currentTarget),async()=>{await api('/api/admin/defaults','PATCH',fields(event.currentTarget));await loadConfig();toast(L('默认配置已保存，仅用于新任务'));});});
    $('#change-form').addEventListener('submit',event=>{event.preventDefault();const form=event.currentTarget;busy($('button.primary',form),async()=>{const data=fields(form);const id=data.domain_id;delete data.domain_id;await api(`/api/v1/domains/${id}`,'PATCH',data,{'Idempotency-Key':crypto.randomUUID()});$('#change-dialog').close();toast(L('切换任务已提交'));await loadDomains();});});
    $('#remove-form').addEventListener('submit',event=>{event.preventDefault();const form=event.currentTarget;busy($('button.primary',form),async()=>{if(!window.confirm(L('按所选方式移除域名？请确认是否包含恢复 DNS 和删除云端主机名。')))return;const data=fields(form);const id=data.domain_id;delete data.domain_id;await api(`/api/v1/domains/${id}`,'DELETE',data,{'Idempotency-Key':crypto.randomUUID()});$('#remove-dialog').close();toast(L('移除操作已受理'));await loadDomains();});});
    $('#domain-form .dialog-actions').insertAdjacentHTML('beforebegin',L('<details><summary>访问检查选项</summary><div class="form-grid"><label>检查路径<input name="check_path" required value="/"></label><label>预期状态码<input name="check_statuses" required value="200,201,202,204,301,302,303,307,308"></label></div><label>响应关键字（可选）<input name="check_keyword" maxlength="512"></label></details>'));
    function showChangeTarget() {
        const entry=config.entries.find(r=>String(r.id)===$('#change-entry').value);const origin=config.origins.find(r=>String(r.id)===$('#change-origin').value)??(String(changeSourceOrigin?.id)===$('#change-origin').value?changeSourceOrigin:null);
        $('#change-target').textContent=L.tpl`目标入口：${entry?.kind==='standard'?L('SaaS 标准目标'):(entry?.targets??[]).join(' / ')}；目标回源：${origin?.source_ip??origin?.source_hostname??origin?.hostname??L('请选择')}`;
    }
    $('#change-entry').addEventListener('change',showChangeTarget);$('#change-origin').addEventListener('change',showChangeTarget);
    $('#domain-form').addEventListener('submit', event => {
        event.preventDefault(); const form = event.currentTarget;
        busy($('button.primary', form), async () => {
            const result = await api('/api/v1/domains', 'POST', fields(form), {'Idempotency-Key': crypto.randomUUID()});
            const failures = result.items.filter(item => item.error);
            if (failures.length) toast(failures.map(i => `${i.hostname}：${i.error}`).join('\n'), true);
            else { toast(L('接入任务已提交，后台将自动处理')); $('#domain-dialog').close(); form.reset(); }
            await loadDomains();
        });
    });
    $('[data-token-form]').addEventListener('submit', event => {
        event.preventDefault(); const form = event.currentTarget;
        busy($('button.primary', form), async () => {
            const input = fields(form); input.scopes = new FormData(form).getAll('scopes[]');
            if(input.expires_at) input.expires_at=new Date(input.expires_at).toISOString();
            const result = await api('/api/admin/tokens', 'POST', input); $('#new-key').textContent = result.key; $('#key-dialog').showModal(); form.reset(); await loadTokens();
        });
    });
    $('#key-dialog').addEventListener('close', () => { $('#new-key').textContent = ''; });
    $('#copy-key').addEventListener('click', () => busy(null, async () => { await navigator.clipboard.writeText($('#new-key').textContent); toast(L('Key 已复制')); }));
    $$('form[data-endpoint]').forEach(form => form.addEventListener('submit', event => { event.preventDefault(); busy($('button', form), async () => { await api(form.dataset.endpoint, 'POST', fields(form)); form.reset(); toast(L('已保存')); }); }));
    document.addEventListener('click', event => {
        const button = event.target.closest('button'); if (!button) return;
        if (button.dataset.page) page(button.dataset.page);
        if (button.dataset.goto) page(button.dataset.goto);
        if (button.dataset.close) $(`#${button.dataset.close}`).close();
        if(button.dataset.zone){location.hash=`zones/${button.dataset.zone}`;}
        if(button.dataset.editRecord)busy(button,()=>openRecord(button.dataset.editRecord));
        if(button.dataset.rawEdit)openRawEditor(button.dataset.rawEdit);
        if(button.dataset.recordDelete){const item=visibleRecords.get(button.dataset.recordDelete);if(item)busy(button,()=>openBulk('delete',null,[recordReference(item)]));}
        if(button.dataset.rawDelete){const item=observedRecords.get(button.dataset.rawDelete);if(item)busy(button,()=>openBulk('delete',null,[recordReference(item)]));}
        if(button.dataset.rawMode){const item=observedRecords.get(button.dataset.rawId);if(item)busy(button,()=>openBulk('set_mode',button.dataset.rawMode,[recordReference(item)]));}
        if(button.dataset.dnsOperation)busy(button,()=>openDnsOperation(button.dataset.dnsOperation));
        if(button.dataset.dnsRetry)busy(button,async()=>{await api(`/api/v1/dns-operations/${button.dataset.dnsRetry}/retry`,'POST',{});$('#detail-dialog').close();toast(L('重试已提交，执行前仍会核对原记录'));await loadDomains();});
        if(button.dataset.observedDetail){const item=observedRecords.get(button.dataset.observedDetail);if(item){$('#detail-title').textContent=item.hostname;$('#detail-content').replaceChildren();const hint=document.createElement('p');hint.className='hint';hint.textContent=L('从 Cloudflare 只读载入的原有 DNS 记录，解析与归属保持不变。已有 SaaS 可在「已有 SaaS」按当前配置纳管。');const pre=document.createElement('pre');pre.textContent=JSON.stringify(item.record,null,2);$('#detail-content').append(hint,pre);$('#detail-dialog').showModal();}}
        if(button.dataset.dnsMode){$('[name="dns_mode"]',$('#record-form')).value=button.dataset.dnsMode;if(button.dataset.dnsMode!=='preferred'&&$('#record-type').value==='preset')$('#record-type').value='auto';recordPreview();}
        if(button.dataset.recordMode){const item=visibleRecords.get(button.dataset.recordId);if(item)busy(button,()=>openBulk('set_mode',button.dataset.recordMode,[recordReference(item)]));}
        if(button.hasAttribute('data-export'))busy(button,()=>exportFile());
        if(button.hasAttribute('data-open-import')){$('#import-form').reset();importDocument=null;$('#import-bindings').replaceChildren();invalidateImport();$('#import-dialog').showModal();}
        if(button.hasAttribute('data-cancel-edit')) resetEditor(button.closest('form'));
        if(button.dataset.configEdit) {
            const resource=button.dataset.configEdit;const row=config[resource].find(r=>String(r.id)===button.dataset.configId);const form=$(`form[data-resource="${resource}"]`);page(resource);resetEditor(form);form.dataset.editId=row.id;$('h2',form).textContent=L('编辑 ')+row.name;$('button.primary',form).textContent=L('保存修改');$('[data-cancel-edit]',form).hidden=false;
            if(resource==='profiles'){discoveryRevision++;$('#profile-discover').disabled=false;$('#profile-candidate-label').hidden=true;$('#profile-candidates').required=false;$('#profile-manual').open=true;options($('[name="account_id"]',form),config.accounts);$('[name="account_id"]',form).value=row.account_id;linkedOptions();}
            if(resource==='entries')$('[name="make_default"]',form).checked=Number(config.defaults.entry_id)===Number(row.id);
            if(resource==='origins') options($('[name="profile_id"]',form),config.profiles);
            for(const [key,value] of Object.entries(row)){const input=$(`[name="${key}"]`,form);if(input) input.value=Array.isArray(value)?value.join('\n'):(value??'');}
            if(resource==='profiles')$('[name="cname_target"]',form).required=Boolean(row.cname_target);
            if(resource==='entries'){
                $('#entry-legacy-option').hidden=Boolean(row.hostname);$('#entry-use-alias').checked=Boolean(row.hostname);
                if(row.hostname){const zone=config.zones.find(item=>Number(item.id)===Number(row.zone_ref));$('#entry-zone').value=row.zone_ref;$('#entry-record').value=zone?row.hostname.slice(0,-zone.name.length-1):row.hostname;}
                $('#entry-shared-help').hidden=!(row.hostname&&(Number(row.references)||row.route_state));entryPreview();
            }
            if(resource==='accounts'){
                form.dataset.previousAuth=row.auth_type;accountAuthFields();
                if(row.auth_type==='global_key')busy(null,async()=>{const metadata=await api(`/api/admin/accounts/${row.id}/auth`);const email=$('[name="email"]',form);if(String(form.dataset.editId)===String(row.id)&&$('#account-auth-type').value==='global_key'&&!email.value)email.value=metadata.email??'';});
            }
            form.scrollIntoView({behavior:'smooth',block:'start'});
        }
        if(button.dataset.configToggle) busy(button,async()=>{const resource=button.dataset.configToggle;const row=config[resource].find(r=>String(r.id)===button.dataset.configId);await api(`/api/admin/${resource}/${row.id}`,'PATCH',{active:!Number(row.active)});await loadConfig();toast(L('状态已更新；停用会暂停相关待执行任务'));});
        if(button.dataset.configDelete) busy(button,async()=>{
            const resource=button.dataset.configDelete;
            const row=config[resource].find(r=>String(r.id)===button.dataset.configId);
            const account=resource==='accounts';
            if(account&&(inventoryBusy||adoptionBusy))throw new Error(L('请等本次读取或纳管结束后再删除账号。'));
            const message=account
                ?L.tpl`从面板删除账号“${row.name}”？将清除本地凭据、主域名、DNS 缓存、已结束的 DNS 任务和 SaaS 读取结果。审计日志保留，Cloudflare 上的解析不会改变。`
                :L.tpl`删除配置“${row.name}”？云端资源保持不变，历史记录保留。`;
            if(!window.confirm(message))return;
            const result=await api(`/api/admin/${resource}/${row.id}`,'DELETE',{});
            if(account){
                const form=$('form[data-resource="accounts"]');
                if(form.dataset.editId===String(row.id))resetEditor(form);
                clearInventoryView();
                domainLoad++;loadingDomains=false;
                for(const zone of config.zones.filter(z=>Number(z.account_id)===Number(row.id))){
                    dnsSyncTimes.delete(Number(zone.id));
                    if(selectedZoneId===Number(zone.id)){
                        resetZone(0);
                        history.replaceState(null,'',location.pathname+location.search);
                    }
                }
            }
            await loadConfig();
            if(account){
                renderZoneSources();renderZones();
                toast(L.tpl`账号已删除，已清理 ${result.cleanup.zones} 个主域名和 ${result.cleanup.dns_records} 条 DNS 的本地缓存。`);
            }else toast(L('配置已删除'));
        });
        if (button.dataset.sync) busy(button, async () => { const result = await api(`/api/admin/accounts/${button.dataset.sync}/sync`, 'POST', {}); await loadConfig(); toast(result.message); await startInventory(); });
        if (button.dataset.profileCheck || button.dataset.profileSetup) busy(button, async () => { const id = button.dataset.profileCheck ?? button.dataset.profileSetup; const result = await api(`/api/admin/profiles/${id}/${button.dataset.profileSetup ? 'setup' : 'check'}`, 'POST', {}); toast(`${result.message}\n${result.fallback.origin}：${result.fallback.status}`); });
        if (button.dataset.revoke) busy(button, async () => { await api(`/api/admin/tokens/${button.dataset.revoke}/revoke`, 'POST', {}); await loadTokens(); toast(L('Key 已撤销')); });
        if (button.dataset.detail) busy(button, async () => {
            if($('#bulk-dialog').open)$('#bulk-dialog').close();
            showDomainDetail(await api(`/api/v1/domains/${button.dataset.detail}`));
        });
        if (button.dataset.domainAction) busy(button, async () => {
            if(button.dataset.stopMoved&&!window.confirm(L('仅停止恢复，不会修改云端记录。当前解析可能仍指向临时入口，确认停止？')))return;
            if (button.dataset.domainAction === 'rollback' && !window.confirm(button.dataset.cleanup?L('确认撤销本次任务并清理它创建的资源？原解析将恢复，本地记录保留。'):L('恢复最近一次配置变更？如果没有配置变更，将撤销原始接入。'))) return;
            if(button.dataset.restoreProof&&!window.confirm(button.dataset.restorePrompt))return;
            const review=button.dataset.restoreProof?{restore_fingerprint:button.dataset.restoreProof}:{};
            await api(`/api/v1/domains/${button.dataset.domainId}/${button.dataset.domainAction}`, 'POST', {...review,expected_job_id:Number(button.dataset.jobId),expected_job_status:button.dataset.jobStatus},{'Idempotency-Key':crypto.randomUUID()}); toast(L('操作已受理')); $('#detail-dialog').close(); await loadDomains();
        });
        if(button.dataset.openChange) busy(button,async()=>{const detail=await api(`/api/v1/domains/${button.dataset.openChange}`);const form=$('#change-form');form.reset();$('[name="domain_id"]',form).value=detail.id;$('[name="expected_version"]',form).value=detail.config_version;options($('#change-entry'),config.entries.filter(r=>Number(r.active)));const origins=config.origins.filter(r=>Number(r.active)&&r.profile_id===detail.profile_id);changeSourceOrigin=detail.applied_config.origin;if(changeSourceOrigin.source_ip||changeSourceOrigin.source_hostname)origins.push(changeSourceOrigin);options($('#change-origin'),origins);$('#change-entry').value=detail.entry_id;$('#change-origin').value=detail.origin_id;fillCheck(form,detail.applied_config.check);$('#change-current').textContent=L.tpl`${detail.hostname} · 当前入口：${detail.applied_config.entry.name}；当前回源：${detail.applied_config.origin.source_ip??detail.applied_config.origin.source_hostname??detail.applied_config.origin.hostname}`;showChangeTarget();$('#detail-dialog').close();$('#change-dialog').showModal();});
        if(button.dataset.openRemove){$('[name="domain_id"]',$('#remove-form')).value=button.dataset.openRemove;$('#detail-dialog').close();$('#remove-dialog').showModal();}
    });
    const restore=savedInventory();
    if(restore)page('inventory',false,restore);
    busy($('#refresh'), refreshPanel);
    setInterval(() => {
        if (configReady && !loadingDomains && !$('#refresh').disabled && !document.hidden && currentPage === 'domains' && !$$('dialog[open]').length) busy(null, loadDomains);
    }, 5000);
}
