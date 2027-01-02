<!-- SPDX-License-Identifier: AGPL-3.0-only -->
<!doctype html>
<html lang="<?= e(\Panel\Core\I18n::current()) ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="<?= e($_SESSION['csrf']) ?>"><title><?= e(tr('Cloudflare SaaS自动接入面板')) ?></title><link rel="stylesheet" href="/assets/app.css?v=<?= e(\Panel\Core\Version::current()) ?>"><script src="/assets/i18n.js?v=<?= e(\Panel\Core\Version::current()) ?>" defer></script><script src="/assets/app.js?v=<?= e(\Panel\Core\Version::current()) ?>" defer></script></head>
<body data-panel data-version="<?= e(\Panel\Core\Version::current()) ?>"
      data-account-scope="<?= e(hash('sha256', ($_SESSION['panel_installation'] ?? '').':'.(int)($_SESSION['user_id'] ?? 0))) ?>">
<aside class="sidebar">
  <div class="brand">Cloudflare <strong>SaaS</strong><span><?= e(tr('自动接入面板')) ?></span></div>
  <div class="nav-label"><?= e(tr('域名接入')) ?></div>
  <nav aria-label="<?= e(tr('控制台导航')) ?>">
    <button data-page="domains" class="selected"><svg viewBox="0 0 20 20" aria-hidden="true"><circle cx="10" cy="10" r="7"/><path d="M3 10h14M10 3c-4 4-4 10 0 14 4-4 4-10 0-14Z"/></svg><span><?= e(tr('域名管理')) ?></span></button>
    <button data-page="logs"><svg viewBox="0 0 20 20" aria-hidden="true"><rect x="4" y="3" width="12" height="14" rx="1"/><path d="M7 7h6M7 10h6M7 13h4"/></svg><span><?= e(tr('任务与日志')) ?></span></button>
        <button data-page="entries"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 10h13m-5-5 5 5-5 5M3 5v10"/></svg><span><?= e(tr('优选目标')) ?></span></button>
    <div class="nav-label"><?= e(tr('账号管理')) ?></div>
    <button data-page="accounts"><svg viewBox="0 0 20 20" aria-hidden="true"><circle cx="10" cy="7" r="3"/><path d="M4 17v-2a6 6 0 0 1 12 0v2"/></svg><span><?= e(tr('Cloudflare 账号')) ?></span></button>
    <button data-page="inventory"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M3 4h14v12H3zM3 8h14M8 8v8"/></svg><span><?= e(tr('导入已有 SaaS')) ?></span></button>
    <div class="nav-label"><?= e(tr('系统')) ?></div>
    <button data-page="tokens"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="m7 5-5 5 5 5m6-10 5 5-5 5M11 3 9 17"/></svg><span><?= e(tr('公开 API')) ?></span></button>
    <button data-page="settings"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M10 2 3 5v5c0 4 7 8 7 8s7-4 7-8V5l-7-3Z"/><path d="m7 10 2 2 4-4"/></svg><span><?= e(tr('系统设置')) ?></span></button>
  </nav>
  <div class="sidebar-foot"><span class="status-dot"></span><span id="worker-state"><?= e(tr('读取后台状态…')) ?></span></div>
</aside>
<div class="workspace"><header><nav class="breadcrumb" aria-label="<?= e(tr('面包屑')) ?>"><a id="breadcrumb-home" href="/"><?= e(tr('控制台')) ?></a><span aria-hidden="true">/</span><a id="breadcrumb-domains" href="/" hidden><?= e(tr('域名管理')) ?></a><span id="breadcrumb-zone-separator" aria-hidden="true" hidden>/</span><strong id="breadcrumb-title" aria-current="page"><?= e(tr('域名管理')) ?></strong></nav><div class="user-menu"><?php require __DIR__.'/locale.php'; ?><span class="user-avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($_SESSION['username']??tr('管理员'),0,1))) ?></span><span><?= e($_SESSION['username']??tr('管理员')) ?></span><button id="logout" class="text-button"><?= e(tr('退出')) ?></button></div></header><main class="main-content"><div class="page-heading"><div><h1 id="page-title"><?= e(tr('域名管理')) ?></h1><p class="muted" id="page-description"><?= e(tr('管理域名、DNS 记录和接入状态。')) ?></p></div><button id="new-domain" class="primary"><?= e(tr('＋ 添加主域名')) ?></button></div>
<section id="page-domains" class="page-section">
  <p id="demo-banner" class="card hint" hidden><strong><?= e(tr('演示模式')) ?></strong> <?= e(tr('本地示例数据，操作只提交到演示任务队列。')) ?></p>
  <div class="stats"><div class="stat"><span><?= e(tr('接入域名')) ?></span><strong id="stat-total">—</strong></div><div class="stat"><span><?= e(tr('接入完成')) ?></span><strong id="stat-active">—</strong></div><div class="stat"><span><?= e(tr('等待与执行')) ?></span><strong id="stat-running">—</strong></div><div class="stat"><span><?= e(tr('需要处理')) ?></span><strong id="stat-attention">—</strong></div></div>
  <div class="card dns-source-controls"><label><?= e(tr('账号来源')) ?><select id="dns-account-filter" disabled><option value=""><?= e(tr('全部账号')) ?></option></select></label><label><?= e(tr('主域名')) ?><select id="dns-zone-switch" disabled><option value=""><?= e(tr('所有主域名')) ?></option></select></label><p id="dns-source-count" class="hint" role="status"><?= e(tr('正在读取账号与主域名…')) ?></p></div>
  <div id="zone-overview" class="card table-card">
    <div class="card-heading"><div><h2><?= e(tr('主域名')) ?></h2><p class="hint"><?= e(tr('选择一个主域名，管理它的子域名接入记录。')) ?></p></div><div class="actions"><button class="secondary" data-open-import><?= e(tr('导入')) ?></button><button class="secondary" data-export><?= e(tr('导出全部')) ?></button><button id="refresh" class="secondary"><?= e(tr('刷新')) ?></button></div></div>
    <div class="zone-search"><label><?= e(tr('搜索主域名')) ?><input id="zone-search" type="search" placeholder="<?= e(tr('搜索 aaa.com、bbb.com…')) ?>"></label></div><div id="zone-list" class="zone-grid"></div><div id="empty-zones" class="empty" hidden><h3><?= e(tr('添加或同步第一个主域名')) ?></h3><p><?= e(tr('可直接在 Cloudflare 添加主域名，也可添加账号并同步已有 Zone。')) ?></p><button class="primary" data-create-zone><?= e(tr('＋ 添加主域名')) ?></button><button class="secondary" data-goto="accounts"><?= e(tr('添加账号')) ?></button></div>
  </div>
  <section id="zone-records" hidden>
    <div class="zone-toolbar"><button id="back-zones" class="text-button"><?= e(tr('← 所有主域名')) ?></button><span class="muted" id="zone-account"></span></div>
    <div class="card table-card"><div class="card-heading"><div><h2 id="zone-title"><?= e(tr('DNS 记录')) ?></h2><p class="hint" id="zone-defaults"></p><p class="hint" id="zone-dns-sync-state" role="status"></p></div><div class="actions"><button class="secondary" id="zone-info"><?= e(tr('主域名 / NS')) ?></button><button class="secondary" id="sync-zone-dns"><?= e(tr('同步全部 DNS')) ?></button><button class="secondary" id="export-zone"><?= e(tr('导出接入计划')) ?></button><button class="secondary" id="bulk-domain"><?= e(tr('批量接入')) ?></button></div></div>
      <form id="record-search-form" class="record-search"><label><?= e(tr('搜索记录')) ?><input name="search" type="search" placeholder="<?= e(tr('记录名称或完整域名')) ?>"></label><button class="secondary"><?= e(tr('搜索')) ?></button></form>
      <div class="bulk-toolbar"><div><strong id="selection-count" aria-live="polite"><?= e(tr('已选 0 / 50 条')) ?></strong><small><?= e(tr('可跨页选择；更换主域名或搜索条件会清空选择。')) ?></small></div><div class="actions"><button class="secondary small" data-bulk-mode="dns_only" disabled><?= e(tr('批量关云')) ?></button><button class="secondary small" data-bulk-mode="proxied" disabled><?= e(tr('批量开小黄云')) ?></button><button class="secondary small" data-bulk-mode="preferred" disabled><?= e(tr('批量优选')) ?></button><button class="secondary small danger-button" id="bulk-delete" disabled><?= e(tr('批量删除')) ?></button><button class="text-button small" id="clear-selection" disabled><?= e(tr('清空选择')) ?></button></div></div>
      <div class="table-wrap"><table class="dns-records-table"><thead><tr><th class="record-select-cell"><label class="record-check"><input type="checkbox" id="select-page" aria-label="<?= e(tr('全选当前页记录')) ?>"><?= e(tr('本页')) ?></label></th><th><?= e(tr('类型')) ?></th><th><?= e(tr('名称')) ?></th><th><?= e(tr('源站地址 / 回源')) ?></th><th><?= e(tr('DNS 模式')) ?></th><th><?= e(tr('实际 DNS / 优选目标')) ?></th><th><?= e(tr('状态')) ?></th><th><?= e(tr('操作')) ?></th></tr></thead><tbody id="domain-rows"></tbody></table></div>
      <div id="empty-domains" class="empty" hidden><h3><?= e(tr('添加第一条接入记录')) ?></h3><p><?= e(tr('像编辑 DNS 一样填写名称和源站 IP，面板自动配置优选目标及验证。')) ?></p></div>
      <div class="pagination"><button id="domain-prev" class="secondary small"><?= e(tr('上一页')) ?></button><span id="domain-page"><?= e(tr('第 1 页')) ?></span><button id="domain-next" class="secondary small"><?= e(tr('下一页')) ?></button></div>
    </div>
  </section>
</section>
<section id="page-accounts" class="page-section" hidden><div class="split"><form class="card" data-resource="accounts"><h2><?= e(tr('添加 Cloudflare 账号')) ?></h2>
<label><?= e(tr('名称')) ?><input name="name" required placeholder="<?= e(tr('例如：SaaS 主账号')) ?>"></label>
<label><?= e(tr('认证方式')) ?><select name="auth_type" id="account-auth-type"><option value="api_token">API Token</option><option value="global_key"><?= e(tr('Global API Key（全局密钥）')) ?></option></select></label>
<label id="account-token-label">API Token<input name="token" type="password" required autocomplete="new-password"></label>
<label id="account-email-label" hidden><?= e(tr('Cloudflare 账号邮箱')) ?><input name="email" type="email" autocomplete="off" disabled></label>
<label id="account-key-label" hidden>Global API Key<input name="global_key" type="password" autocomplete="new-password" disabled></label>
<p class="hint" id="account-token-help"><?= e(tr('Token 权限：Zone → Zone → Read、Zone → DNS → Edit；SaaS 账号另加 Zone → SSL and Certificates → Edit。资源仅包含 SaaS 与测试主域名。')) ?></p>
<p class="hint" id="account-key-help" hidden><?= e(tr('填写 Cloudflare 个人资料 → API Tokens 中的 Global API Key 和账号邮箱。保存后自动读取主域名与已有 SaaS；密钥和邮箱加密保存，密钥不会回显。')) ?></p>
<button class="primary"><?= e(tr('保存并同步 Zone')) ?></button></form><div class="card">
  <div class="account-heading">
    <h2><?= e(tr('已添加账号')) ?></h2>
    <button type="button" class="secondary small" id="preview-account-cleanup"><?= e(tr('清理历史残留')) ?></button>
  </div>
  <div id="accounts-list"></div></div></div><details class="card"><summary><?= e(tr('SaaS 服务设置')) ?></summary><p class="hint"><?= e(tr('首次绑定负责证书和验证的 CF 站点，已有默认回源会自动读取。日常只在域名管理里填写回源地址、选择优选目标。')) ?></p><div class="actions"><button class="secondary" data-goto="profiles"><?= e(tr('配置 CF SaaS 服务')) ?></button><button class="secondary" data-goto="origins"><?= e(tr('维护历史回源预设')) ?></button></div></details></section>
<section id="page-profiles" class="page-section" hidden><div class="split"><form class="card" data-resource="profiles" novalidate>
<h2><?= e(tr('添加 CF SaaS服务设置')) ?></h2><p class="hint"><?= e(tr('首次接入时设置一次，以后添加记录不用重复填写。')) ?></p>
<label><?= e(tr('Cloudflare 账号')) ?><select name="account_id" class="account-select" id="profile-account" required></select></label>
<label><?= e(tr('已开通 SaaS 的主域名')) ?><select name="zone_id" id="profile-zone" required></select></label>
<button type="button" class="secondary" id="profile-discover"><?= e(tr('从 CF 自动读取')) ?></button><p class="hint" id="profile-discovery-status" role="status"><?= e(tr('选择主域名后自动读取默认回源与标准接入域名。')) ?></p>
<label id="profile-candidate-label" hidden><?= e(tr('选择标准接入域名')) ?><select id="profile-candidates"></select></label>
<details id="profile-manual"><summary><?= e(tr('高级：手动填写或修改')) ?></summary><label><?= e(tr('配置名称')) ?><input name="name" required></label><label><?= e(tr('标准 CNAME 目标（选填）')) ?><input name="cname_target" placeholder="saas.example.com"></label><label><?= e(tr('默认回源主机名')) ?><input name="fallback_origin" required placeholder="origin.example.com"></label></details>
<button class="primary"><?= e(tr('保存接入配置')) ?></button></form><div class="card"><h2><?= e(tr('已保存 CF SaaS服务设置')) ?></h2><div id="profiles-list"></div></div></div></section>
<section id="page-entries" class="page-section" hidden><div class="split"><form class="card" data-resource="entries">
<h2><?= e(tr('添加优选目标')) ?></h2><label id="entry-legacy-option" class="checkbox" hidden><input type="checkbox" id="entry-use-alias" checked><?= e(tr('绑定自定义入口域名')) ?></label>
<div id="entry-alias-fields"><div class="form-grid"><label><?= e(tr('入口主域名')) ?><select name="zone_id" id="entry-zone" required></select></label><label><?= e(tr('自定义前缀')) ?><input name="record_name" id="entry-record" required value="saas" placeholder="<?= e(tr('例如 saas、cn、edge')) ?>"></label></div><p class="hint" id="entry-alias-preview"><?= e(tr('选择主域名并填写前缀，例如 saas.aaa.com。')) ?></p></div>
<label><?= e(tr('指向的优选域名或 IP')) ?><textarea name="targets" rows="3" placeholder="<?= e(tr('例如 edge.example.com，或每行一个 IP')) ?>"></textarea></label><p class="hint"><?= e(tr('业务域名统一 CNAME 到自定义入口；入口再指向这个 CNAME 或 IP 组。IP 每行一个，最多 10 个。')) ?></p><p class="hint" id="entry-shared-help" hidden><?= e(tr('已引用或部署的共享入口解析受保护。需要改前缀、主域名或目标时，新建入口后切换业务记录。')) ?></p>
<label class="checkbox"><input type="checkbox" name="make_default" checked><?= e(tr('设为新记录的默认优选目标')) ?></label>
<details><summary><?= e(tr('高级选项')) ?></summary><label><?= e(tr('备注名称（可选）')) ?><input name="name" placeholder="<?= e(tr('留空使用自定义入口域名')) ?>"></label><label><?= e(tr('入口类型')) ?><select name="kind" id="entry-kind"><option value="auto"><?= e(tr('自动识别')) ?></option><option value="cname"><?= e(tr('CNAME 域名')) ?></option><option value="ip">IPv4 / IPv6</option><option value="standard"><?= e(tr('使用 CF 标准接入')) ?></option></select></label></details>
<button class="primary"><?= e(tr('保存优选目标')) ?></button></form><div class="card"><div class="actions"><h2><?= e(tr('可选优选目标')) ?></h2><button type="button" class="secondary small" id="entry-recheck"><?= e(tr('重新核验云端资源')) ?></button><button type="button" class="secondary small" id="preview-entry-cleanup"><?= e(tr('预览闲置资源')) ?></button></div>
    <p class="hint"><?= e(tr('根据已同步的 DNS 判断 CNAME 目标是否有解析。外部域名或数据过期时请手动核实。')) ?></p>
    <div id="entries-list"></div></div></div></section>
<section id="page-origins" class="page-section" hidden><div class="split"><form class="card" data-resource="origins"><h2><?= e(tr('添加回源预设')) ?></h2><label><?= e(tr('名称')) ?><input name="name" required placeholder="<?= e(tr('例如：国内源站')) ?>"></label><label><?= e(tr('所属 CF SaaS服务设置')) ?><select name="profile_id" class="profile-select" required></select></label><label><?= e(tr('回源模式')) ?><select name="mode"><option value="fallback"><?= e(tr('使用 SaaS 默认回源')) ?></option><option value="custom"><?= e(tr('为域名指定独立回源')) ?></option></select></label><label><?= e(tr('独立回源域名')) ?><input name="hostname" placeholder="<?= e(tr('dns.xxx.com 或 cn.xxx.com')) ?>"></label><p class="hint"><?= e(tr('可把 dns.xxx.com、cn.xxx.com 保存为共享回源。记录填写源站 IP 时会自动生成独立回源。手动独立回源需为 SaaS 账号中有效的代理主机名。')) ?></p><button class="primary"><?= e(tr('保存回源')) ?></button></form><div class="card"><h2><?= e(tr('可选回源')) ?></h2><div id="origins-list"></div></div></div></section>
<section id="page-inventory" class="page-section" hidden>
  <div class="card inventory-intro"><div><h2><?= e(tr('读取已有 SaaS 与解析')) ?></h2><p class="hint"><?= e(tr('从已授权账号读取 SaaS 域名、入口链路和回源。已确定的信息自动填好，优选用途或多个匹配项需要确认。')) ?></p></div><div class="actions"><button class="primary" id="inventory-start"><?= e(tr('重新读取全部')) ?></button><button class="secondary" data-goto="profiles"><?= e(tr('配置 SaaS 服务')) ?></button><button class="secondary" id="inventory-resume" hidden><?= e(tr('继续读取')) ?></button><button class="secondary" id="inventory-pause" hidden><?= e(tr('暂停读取')) ?></button></div></div>
  <div class="card"><p id="inventory-progress" role="status"><?= e(tr('尚未读取。添加账号并同步主域名后，会自动读取已有 SaaS。')) ?></p><p class="hint" id="inventory-source"></p><button type="button" class="secondary small" id="inventory-recheck" hidden></button><details><summary><?= e(tr('各主域名的读取结果')) ?></summary><div id="inventory-zones"></div></details></div>
  <div class="card table-card"><div class="card-heading"><div><h2><?= e(tr('已有 SaaS 域名')) ?></h2><p class="hint"><?= e(tr('解析关系来自 CF 配置；“优选”用途的确认不代表测速结果。')) ?></p></div>
    <div class="actions">
      <button type="button" class="text-button" id="inventory-clear" hidden><?= e(tr('清空选择')) ?></button>
      <button type="button" class="secondary" id="inventory-toggle-page" aria-controls="inventory-rows" disabled><?= e(tr('全选本页')) ?></button>
      <button type="button" class="primary" id="inventory-adopt" disabled><?= e(tr('预览纳管选中项（0）')) ?></button>
    </div>
  </div>
    <form id="inventory-search" class="record-search"><label><?= e(tr('搜索已有域名')) ?><input name="search" type="search" placeholder="<?= e(tr('完整域名或关键字')) ?>"></label><button class="secondary"><?= e(tr('搜索')) ?></button></form>
    <div class="table-wrap"><table><thead><tr><th><label class="record-check"><input type="checkbox" id="inventory-select-page" aria-label="<?= e(tr('全选本页可纳管域名')) ?>"><?= e(tr('本页')) ?></label></th><th><?= e(tr('业务域名 / SaaS 站点')) ?></th><th><?= e(tr('当前 DNS / 入口链路')) ?></th><th><?= e(tr('真实回源')) ?></th><th><?= e(tr('关联判断')) ?></th></tr></thead><tbody id="inventory-rows"></tbody></table></div>
    <p class="hint inventory-empty" id="inventory-empty"><?= e(tr('读取后显示已有 SaaS 域名；每次可选择最多 20 条纳管。')) ?></p><div class="pagination"><button class="secondary small" id="inventory-prev"><?= e(tr('上一页')) ?></button><span id="inventory-page"><?= e(tr('第 1 页')) ?></span><button class="secondary small" id="inventory-next"><?= e(tr('下一页')) ?></button></div>
  </div>
</section>
<section id="page-logs" class="page-section" hidden><form id="log-filter-form" class="card"><div class="form-grid"><label><?= e(tr('域名包含')) ?><input name="hostname" placeholder="example.com"></label><label><?= e(tr('事件前缀')) ?><input name="event" placeholder="<?= e(tr('txt. 或 change.')) ?>"></label><label><?= e(tr('起始时间')) ?><input name="since" type="datetime-local"></label><label><?= e(tr('结束时间')) ?><input name="until" type="datetime-local"></label></div><label class="checkbox"><input type="checkbox" name="errors_only" value="1"> <?= e(tr('仅查看错误和中断恢复')) ?></label><button class="secondary"><?= e(tr('筛选日志')) ?></button></form><div class="card table-card"><div class="card-heading"><h2><?= e(tr('操作日志')) ?></h2><span class="muted"><?= e(tr('记录验证、DNS、TXT 清理与恢复过程')) ?></span></div><div class="table-wrap"><table><thead><tr><th><?= e(tr('时间 UTC')) ?></th><th><?= e(tr('操作来源')) ?></th><th><?= e(tr('事件')) ?></th><th><?= e(tr('内容')) ?></th><th><?= e(tr('域名 / 任务')) ?></th></tr></thead><tbody id="logs-rows"></tbody></table></div><div class="pagination"><button id="logs-prev" class="secondary small"><?= e(tr('上一页')) ?></button><span id="logs-page"></span><button id="logs-next" class="secondary small"><?= e(tr('下一页')) ?></button></div></div></section>
<section id="page-tokens" class="page-section" hidden><div class="split"><form class="card" data-token-form><h2><?= e(tr('创建 API Key')) ?></h2><label><?= e(tr('用途名称')) ?><input name="name" required placeholder="<?= e(tr('例如：自动部署脚本')) ?>"></label><label><?= e(tr('有效期（可留空）')) ?><input name="expires_at" type="datetime-local"></label><fieldset><legend><?= e(tr('权限范围')) ?></legend><?php foreach (['config:read'=>tr('读取配置选项'),'domains:read'=>tr('读取域名与任务'),'domains:write'=>tr('创建与控制接入任务'),'logs:read'=>tr('读取脱敏日志')] as $scope=>$label): ?><label class="checkbox"><input type="checkbox" name="scopes[]" value="<?= e($scope) ?>"> <?= e($label) ?><code><?= e($scope) ?></code></label><?php endforeach ?></fieldset><button class="primary"><?= e(tr('创建 Key')) ?></button><p class="hint"><?= e(tr('明文只展示一次。外部调用使用 Authorization: Bearer，不要将 Key 放入 URL。')) ?></p></form><div><div class="card"><h2><?= e(tr('已创建 API Key')) ?></h2><div id="tokens-list"></div></div><div class="card api-guide"><h2><?= e(tr('接入调用')) ?></h2><p><?= e(tr('基础路径')) ?> <code>/api/v1</code><?= e(tr('，每个 Key 每分钟最多 60 次请求。接入请求返回任务编号。')) ?></p><pre>GET  /api/v1/config
POST /api/v1/domains
GET  /api/v1/jobs/{id}
GET  /api/v1/logs</pre><p class="hint"><?= e(tr('完整参数与示例见仓库 docs/API.md。')) ?></p></div></div></div></section>
<section id="page-settings" class="page-section" hidden><div class="split"><?php require __DIR__.'/panel-settings.php'; ?><form class="card" id="defaults-form"><h2><?= e(tr('新任务默认配置')) ?></h2><label><?= e(tr('CF SaaS服务设置')) ?><select name="profile_id" id="default-profile"></select></label><label><?= e(tr('DNS 账号')) ?><select name="dns_account_id" id="default-account"></select></label><label><?= e(tr('优选目标')) ?><select name="entry_id" id="default-entry"></select></label><label><?= e(tr('回源预设')) ?><select name="origin_id" id="default-origin"></select></label><label><?= e(tr('默认检查路径')) ?><input name="check_path" value="/" placeholder="/health"></label><label><?= e(tr('预期状态码')) ?><input name="check_statuses" placeholder="200,204"></label><label><?= e(tr('响应关键字（可选）')) ?><input name="check_keyword" maxlength="512"></label><p class="hint"><?= e(tr('默认值用于新任务，已有域名保持当前生效配置。')) ?></p><button class="primary"><?= e(tr('保存默认配置')) ?></button></form><form class="card" data-endpoint="/api/admin/password"><h2><?= e(tr('修改管理员密码')) ?></h2><label><?= e(tr('当前密码')) ?><input type="password" name="current_password" required autocomplete="current-password"></label><label><?= e(tr('新密码')) ?><input type="password" name="password" required minlength="12" maxlength="72" autocomplete="new-password"></label><button class="primary"><?= e(tr('保存新密码')) ?></button></form></div></section>
</main><footer><?= e(tr('Cloudflare SaaS自动接入面板 · v')) ?><?= e(\Panel\Core\Version::current()) ?> <a href="https://github.com/Sigusama/cloudflare-saas-panel/tree/v<?= e(rawurlencode(\Panel\Core\Version::current())) ?>"><?= e(tr('源码')) ?> · AGPLv3</a><span><?= e(tr('所有检测以实际执行结果为准')) ?></span></footer></div>
<dialog id="recheck-dialog" aria-labelledby="recheck-title">
  <div class="dialog-head"><h2 id="recheck-title"><?= e(tr('重新核验云端资源')) ?></h2>
    <button type="button" class="text-button" data-close="recheck-dialog" aria-label="<?= e(tr('关闭')) ?>">×</button>
  </div>
  <p class="hint"><?= e(tr('仅检查已解除纳管的域名。确认后只解除这条历史引用的保护，保留入口、快照和审计日志，不修改 Cloudflare。')) ?></p>
  <label><?= e(tr('域名与优选目标')) ?><select id="recheck-domain"></select></label>
  <p id="recheck-status" role="status"></p>
  <div class="dialog-actions">
    <button type="button" class="secondary" data-close="recheck-dialog"><?= e(tr('取消')) ?></button>
    <button type="button" class="secondary" id="recheck-preview" disabled><?= e(tr('核验并预览')) ?></button>
    <button type="button" class="primary" id="recheck-confirm" disabled><?= e(tr('确认解除保护')) ?></button>
  </div>
</dialog>
<dialog id="account-cleanup-dialog" aria-labelledby="account-cleanup-title" aria-describedby="account-cleanup-note">
  <div class="dialog-head">
    <h2 id="account-cleanup-title"><?= e(tr('清理历史残留')) ?></h2>
    <button type="button" class="text-button" data-close="account-cleanup-dialog" aria-label="<?= e(tr('关闭')) ?>">×</button>
  </div>
  <p class="hint" id="account-cleanup-note"><?= e(tr('仅处理本地数据。保留正常账号、停用账号和审计日志，不修改 Cloudflare 解析。')) ?></p>
  <div class="cleanup-filters">
    <label><?= e(tr('清理范围')) ?>
      <select id="cleanup-scope">
        <option value="accounts"><?= e(tr('已删除账号')) ?></option>
        <option value="resources"><?= e(tr('闲置入口与回源、失效快照和核验凭据')) ?></option>
        <option value="zones"><?= e(tr('不可用主域名的缓存')) ?></option>
        <option value="history"><?= e(tr('旧扫描和已完成任务详情')) ?></option>
      </select>
    </label>
    <label id="cleanup-days-label" hidden><?= e(tr('保留最近')) ?>
      <select id="cleanup-days">
        <option value="7"><?= e(tr('7 天')) ?></option>
        <option value="30" selected><?= e(tr('30 天')) ?></option>
        <option value="90"><?= e(tr('90 天')) ?></option>
      </select>
    </label>
  </div>
  <p id="cleanup-scope-note" class="hint"></p>
  <div id="account-cleanup-status" role="status"></div>
  <div id="account-cleanup-summary" hidden></div>
  <div id="account-cleanup-list"></div>
  <p class="hint" id="account-cleanup-warning" hidden><?= e(tr('清理后无法恢复，失败任务也将无法重试。预览 5 分钟内有效。')) ?></p>
  <div class="dialog-actions">
    <button type="button" class="secondary" data-close="account-cleanup-dialog" id="cancel-account-cleanup" autofocus><?= e(tr('取消')) ?></button>
    <button type="button" class="secondary" id="retry-account-cleanup" hidden><?= e(tr('重新预览')) ?></button>
    <button type="button" class="secondary danger-button" id="confirm-account-cleanup" hidden disabled><?= e(tr('确认清理')) ?></button>
  </div>
</dialog>
<dialog id="inventory-adopt-dialog" class="wide-dialog">
  <div class="dialog-head"><h2><?= e(tr('核对并纳入管理')) ?></h2><button class="text-button" data-close="inventory-adopt-dialog" aria-label="<?= e(tr('关闭')) ?>">×</button></div>
  <p class="hint"><?= e(tr('预览不会改动 Cloudflare。确认纳管时，证书已过期或 TXT 验证超时的域名将自动重试验证，按需添加临时 TXT。原有主机名、解析和回源保持不变。')) ?></p>
  <fieldset id="inventory-adopt-fields">
    <div class="actions inventory-confirm-actions">
      <button type="button" class="secondary small" id="inventory-toggle-confirm" aria-controls="inventory-adopt-plans" disabled><?= e(tr('全选优选确认项')) ?></button>
      <span class="hint" id="inventory-confirm-count" role="status"></span>
    </div>
    <div id="inventory-adopt-plans"></div>
  </fieldset>
  <p id="inventory-adopt-result" role="status"></p>
  <div class="dialog-actions"><button type="button" class="secondary" data-close="inventory-adopt-dialog"><?= e(tr('关闭')) ?></button><button type="button" class="secondary" id="inventory-preview"><?= e(tr('检查纳管计划')) ?></button><button type="button" class="primary" id="inventory-commit" disabled><?= e(tr('确认纳入管理')) ?></button></div>
</dialog>
<dialog id="bulk-dialog" class="wide-dialog"><div class="dialog-head"><h2 id="bulk-title"><?= e(tr('批量操作')) ?></h2><button class="text-button" data-close="bulk-dialog" aria-label="<?= e(tr('关闭')) ?>">×</button></div>
  <div id="bulk-preferred-options" hidden>
    <div class="form-grid"><label><?= e(tr('优选目标')) ?><select id="bulk-entry"></select></label><label><?= e(tr('原有记录接入使用的 SaaS')) ?><select id="bulk-profile"></select></label></div>
    <?php $prefixScope='bulk';require __DIR__.'/source-prefix.php'; ?>
    <details><summary><?= e(tr('回源与同名多地址设置')) ?></summary><p class="hint"><?= e(tr('单条原有记录默认使用当前 IP / CNAME 回源；已有 SaaS 保留原回源。多个同名地址需明确回源。')) ?></p><label><?= e(tr('回源 IP 或 CNAME（选填）')) ?><input id="bulk-source" placeholder="<?= e(tr('不填则保留各记录当前源站')) ?>"></label><label class="checkbox"><input type="checkbox" id="bulk-same-name"><?= e(tr('允许将同名全部 A / AAAA / CNAME 合并切换为优选')) ?></label></details>
  </div>
  <p id="bulk-description" class="hint"></p><label id="bulk-delete-options" hidden><?= e(tr('删除处理方式')) ?><select id="bulk-delete-mode"><option value="delete_records"><?= e(tr('删除当前接入解析，并清理面板创建的 SaaS 资源')) ?></option><option value="restore"><?= e(tr('恢复原 DNS，保留云端主机名')) ?></option><option value="delete_remote"><?= e(tr('恢复原 DNS，并删除面板创建的主机名')) ?></option><option value="forget"><?= e(tr('仅移除面板管理，保留云端资源')) ?></option></select></label>
  <p id="bulk-mode-help" class="hint"></p><div id="bulk-summary" class="bulk-summary" role="status"></div>
  <div id="delete-warning" class="delete-warning" hidden>
    <strong id="delete-warning-title" role="alert"></strong>
    <p><?= e(tr('删除解析可能导致相关入口或业务无法访问。请先核对下方每条记录的引用。')) ?></p>
    <div id="entry-cleanup-options" hidden>
      <strong><?= e(tr('同时移除未使用的优选入口（可选）')) ?></strong>
      <p><?= e(tr('仅在同名解析全部删除、入口仍未部署且无人使用时移除本地配置。不勾选则保留。')) ?></p>
      <div id="entry-cleanup-choices"></div>
    </div>
    <label class="checkbox"><input type="checkbox" id="delete-ack"> <?= e(tr('我已核对引用，仍要删除可执行的记录')) ?></label>
  </div>
  <div class="table-wrap"><table><thead><tr><th><?= e(tr('选中记录')) ?></th><th><?= e(tr('版本')) ?></th><th><?= e(tr('检查 / 提交结果')) ?></th><th><?= e(tr('详情')) ?></th></tr></thead><tbody id="bulk-result-rows"></tbody></table></div>
  <div class="dialog-actions"><button type="button" class="secondary" data-close="bulk-dialog"><?= e(tr('关闭')) ?></button><button type="button" class="secondary" id="raw-back-edit" hidden><?= e(tr('返回编辑')) ?></button><button type="button" class="secondary" id="bulk-preview"><?= e(tr('重新检查')) ?></button><button type="button" class="primary" id="bulk-confirm" disabled><?= e(tr('确认执行')) ?></button></div>
</dialog>
<dialog id="raw-dns-dialog"><div class="dialog-head"><h2 id="raw-dns-title"><?= e(tr('编辑 DNS 记录')) ?></h2><button class="text-button" data-close="raw-dns-dialog" aria-label="<?= e(tr('关闭')) ?>">×</button></div><form id="raw-dns-form">
<div class="form-grid"><label><?= e(tr('类型')) ?><input name="type" required list="raw-dns-types"><datalist id="raw-dns-types"><option>A</option><option>AAAA</option><option>CNAME</option><option>TXT</option><option>MX</option><option>NS</option><option>CAA</option><option>SRV</option><option>HTTPS</option><option>SVCB</option><option>TLSA</option><option>SSHFP</option><option>URI</option></datalist></label><label><?= e(tr('名称')) ?><input name="name" required placeholder="<?= e(tr('@ 或子域名')) ?>"></label></div>
<label><?= e(tr('内容')) ?><textarea name="content" rows="3" required></textarea></label><div class="form-grid"><label><?= e(tr('TTL（秒，1 为自动）')) ?><input name="ttl" type="number" min="1" max="86400" required></label><label id="raw-priority-label"><?= e(tr('优先级')) ?><input name="priority" type="number" min="0" max="65535"></label></div>
<label id="raw-proxy-label" class="checkbox"><input name="proxied" type="checkbox"><?= e(tr('开启小黄云')) ?></label><label><?= e(tr('注释')) ?><input name="comment" maxlength="500"></label>
<details><summary><?= e(tr('高级记录字段')) ?></summary><label><?= e(tr('类型数据（JSON 对象）')) ?><textarea name="data" rows="5" spellcheck="false"></textarea></label><label><?= e(tr('标签（JSON 数组）')) ?><textarea name="tags" rows="2" spellcheck="false"></textarea></label><label><?= e(tr('记录设置（JSON 对象）')) ?><textarea name="settings" rows="3" spellcheck="false"></textarea></label></details>
<p class="hint"><?= e(tr('下一步核对修改前后的差异，确认提交后执行。')) ?></p><div class="dialog-actions"><button type="button" class="secondary" data-close="raw-dns-dialog"><?= e(tr('取消')) ?></button><button class="primary"><?= e(tr('预览修改')) ?></button></div></form></dialog>
<dialog id="record-dialog"><div class="dialog-head"><div><div class="eyebrow" id="record-zone-label">DNS RECORD</div><h2 id="record-form-title"><?= e(tr('添加 DNS 记录')) ?></h2></div><button class="text-button" data-close="record-dialog" aria-label="<?= e(tr('关闭')) ?>">×</button></div>
  <form id="record-form"><input type="hidden" name="domain_id"><input type="hidden" name="expected_version">
    <fieldset class="dns-mode-field"><legend><?= e(tr('DNS 模式')) ?></legend><input type="hidden" name="dns_mode" value="preferred"><div class="dns-mode-switch" role="group" aria-label="<?= e(tr('DNS 模式')) ?>"><button type="button" data-dns-mode="dns_only" aria-pressed="false"><?= e(tr('☁ 关云 · 仅 DNS')) ?></button><button type="button" data-dns-mode="proxied" aria-pressed="false"><?= e(tr('☁ 开小黄云')) ?></button><button type="button" data-dns-mode="preferred" aria-pressed="true" class="selected"><?= e(tr('✦ 优选')) ?></button></div></fieldset>
    <label><?= e(tr('名称')) ?><input name="name" required placeholder="<?= e(tr('www 或 @')) ?>"><small id="record-name-hint"></small></label>
    <label><?= e(tr('回源类型')) ?><select name="type" id="record-type"><option value="auto" selected><?= e(tr('IP（默认，IPv4 / IPv6 自动识别）')) ?></option><option value="CNAME"><?= e(tr('CNAME 域名')) ?></option><option value="preset" hidden><?= e(tr('保留已有回源配置')) ?></option></select></label>
    <label id="record-source-label"><?= e(tr('回源 IP')) ?><input name="source_ip" required placeholder="<?= e(tr('填写网站源站的公网 IP')) ?>"></label>
    <label id="record-hostname-label" hidden><?= e(tr('回源 CNAME 域名')) ?><input name="source_hostname" placeholder="origin.example.com" list="record-origin-suggestions"><datalist id="record-origin-suggestions"></datalist></label>
    <label id="record-entry-label"><?= e(tr('优选目标')) ?><select name="entry_id" id="record-entry" required></select><small><?= e(tr('选择已配置的自定义入口，业务记录 CNAME 到该入口。')) ?></small></label>
    <?php $prefixScope='record';require __DIR__.'/source-prefix.php'; ?>
    <label id="record-preset-label" hidden><?= e(tr('当前回源配置')) ?><select name="origin_id" id="record-origin"></select></label>
    <details id="record-advanced"><summary><?= e(tr('高级设置（通常无需修改）')) ?></summary><label><?= e(tr('CF SaaS服务设置')) ?><select name="profile_id" id="record-profile" required></select></label><div class="form-grid"><label><?= e(tr('检查路径')) ?><input name="check_path" required value="/"></label><label><?= e(tr('预期状态码')) ?><input name="check_statuses" required></label></div><label><?= e(tr('响应关键字（可选）')) ?><input name="check_keyword" maxlength="512"></label></details>
    <p class="hint" id="record-preview"></p><label class="checkbox"><input type="checkbox" name="replace_existing"><?= e(tr('授权替换该记录已有的 A / AAAA / CNAME 解析')) ?></label>
    <div class="dialog-actions"><button class="secondary" type="button" data-close="record-dialog"><?= e(tr('取消')) ?></button><button class="primary"><?= e(tr('保存并自动接入')) ?></button></div>
  </form>
</dialog>
<dialog id="import-dialog"><div class="dialog-head"><h2><?= e(tr('导入配置与记录')) ?></h2><button class="text-button" data-close="import-dialog" aria-label="<?= e(tr('关闭')) ?>">×</button></div>
  <form id="import-form"><label><?= e(tr('选择面板导出的 JSON 文件')) ?><input id="import-file" type="file" accept=".json,application/json" required></label><p class="hint"><?= e(tr('文件不含凭据。先将文件中的账号绑定到已添加并同步 Zone 的本地账号。导入不会替换已有域名的生效配置。')) ?></p><div id="import-bindings"></div><label class="checkbox"><input id="import-defaults" type="checkbox"><?= e(tr('同时导入新任务默认配置')) ?></label><button class="secondary" id="preview-import"><?= e(tr('检查并预览')) ?></button><pre id="import-preview" hidden></pre><div class="dialog-actions"><button class="secondary" type="button" data-close="import-dialog"><?= e(tr('取消')) ?></button><button class="primary" id="commit-import" type="button" disabled><?= e(tr('确认导入并创建接入任务')) ?></button></div></form>
</dialog>
<dialog id="domain-dialog"><div class="dialog-head"><div><div class="eyebrow">ONBOARDING</div><h2><?= e(tr('添加接入域名')) ?></h2></div><button class="text-button" data-close="domain-dialog" aria-label="<?= e(tr('关闭')) ?>">×</button></div><form id="domain-form"><label><?= e(tr('域名')) ?><textarea name="hostnames" required rows="4" placeholder="app.example.com&#10;www.example.com"></textarea><small><?= e(tr('一行一个，最多 50 个。每个域名单独执行。')) ?></small></label><div class="form-grid"><label><?= e(tr('CF SaaS服务设置')) ?><select name="profile_id" class="profile-select" id="domain-profile" required></select></label><label><?= e(tr('DNS 账号')) ?><select name="dns_account_id" class="account-select" required></select></label><label><?= e(tr('优选目标')) ?><select name="entry_id" id="domain-entry" required></select></label><label><?= e(tr('回源预设')) ?><select name="origin_id" id="domain-origin" required></select></label></div><label class="checkbox"><input type="checkbox" name="replace_existing"><?= e(tr('授权替换这些域名已有的 A / AAAA / CNAME 记录')) ?></label><p class="hint"><?= e(tr('Cloudflare 接入可能先配置标准 CNAME，再切换所选入口。验证成功后清理本轮新建临时 TXT，无关记录保留。')) ?></p><div class="dialog-actions"><button type="button" class="secondary" data-close="domain-dialog"><?= e(tr('取消')) ?></button><button class="primary"><?= e(tr('提交接入任务')) ?></button></div></form></dialog>
<dialog id="detail-dialog" class="wide-dialog"><div class="dialog-head"><h2 id="detail-title"><?= e(tr('任务详情')) ?></h2><button class="text-button" data-close="detail-dialog" aria-label="<?= e(tr('关闭')) ?>">×</button></div><div id="detail-content"></div></dialog>
<template id="domain-log-template">
    <div class="domain-log-tools">
        <select id="detail-log-job" aria-label="<?= e(tr('按任务筛选')) ?>">
            <option value=""><?= e(tr('全部任务')) ?></option>
            <option value="other"><?= e(tr('输入任务编号…')) ?></option>
        </select>
        <label class="checkbox"><input type="checkbox" id="detail-log-errors"><?= e(tr('仅查看错误')) ?></label>
        <span class="domain-log-notice" role="status"><button type="button" id="detail-log-new" class="text-button" aria-controls="detail-log-updates" hidden></button></span>
        <button class="secondary small" type="button" id="detail-log-refresh"><?= e(tr('刷新')) ?></button>
    </div>
    <form id="detail-log-search" hidden>
        <input inputmode="numeric" pattern="[1-9][0-9]*" maxlength="19" required aria-label="<?= e(tr('任务编号')) ?>" placeholder="<?= e(tr('任务编号')) ?>">
        <button class="secondary small"><?= e(tr('筛选日志')) ?></button>
    </form>
    <div id="detail-log-new-error" class="hint" role="alert" hidden></div>
    <details id="detail-log-updates" hidden>
        <summary><?= e(tr('已加载的新日志')) ?></summary>
        <div id="detail-log-new-rows" class="domain-log-rows" tabindex="0" aria-label="<?= e(tr('已加载的新日志')) ?>"></div>
        <div class="pagination">
            <span id="detail-log-new-page" role="status"></span>
            <button class="secondary small" type="button" id="detail-log-new-prev" disabled><?= e(tr('上一页')) ?></button>
            <button class="secondary small" type="button" id="detail-log-new-next" disabled><?= e(tr('下一页')) ?></button>
        </div>
    </details>
    <div id="detail-log-history">
        <div id="detail-log-rows" class="domain-log-rows" tabindex="0" aria-label="<?= e(tr('域名日志')) ?>"></div>
        <div class="pagination">
            <span id="detail-log-page" role="status"></span>
            <button class="secondary small" type="button" id="detail-log-retry" hidden><?= e(tr('重试')) ?></button>
            <button class="secondary small" type="button" id="detail-log-prev" disabled><?= e(tr('上一页')) ?></button>
            <button class="secondary small" type="button" id="detail-log-next" disabled><?= e(tr('下一页')) ?></button>
        </div>
    </div>
</template>
<dialog id="change-dialog"><div class="dialog-head"><div><div class="eyebrow">CONFIGURATION CHANGE</div><h2><?= e(tr('切换入口与回源')) ?></h2></div><button class="text-button" data-close="change-dialog" aria-label="<?= e(tr('关闭')) ?>">×</button></div><p id="change-current" class="hint"></p><form id="change-form"><input name="domain_id" type="hidden"><input name="expected_version" type="hidden"><label><?= e(tr('优选目标')) ?><select name="entry_id" id="change-entry" required></select></label><label><?= e(tr('回源预设')) ?><select name="origin_id" id="change-origin" required></select></label><p id="change-target" class="hint"></p><div class="form-grid"><label><?= e(tr('检查路径')) ?><input name="check_path" required placeholder="/health"></label><label><?= e(tr('预期状态码')) ?><input name="check_statuses" required placeholder="200,204"></label></div><label><?= e(tr('响应关键字（可选）')) ?><input name="check_keyword" maxlength="512"></label><label class="checkbox"><input type="checkbox" name="replace_existing"><?= e(tr('允许以当前 DNS 为基线接管已偏离面板配置的入口记录')) ?></label><p class="hint"><?= e(tr('保存后由后台切换并检查访问；检查失败会恢复本次入口和回源变更。不会修改同一预设下的其他域名。')) ?></p><div class="dialog-actions"><button type="button" class="secondary" data-close="change-dialog"><?= e(tr('取消')) ?></button><button class="primary"><?= e(tr('提交切换任务')) ?></button></div></form></dialog>
<dialog id="remove-dialog"><div class="dialog-head"><h2><?= e(tr('移除域名管理')) ?></h2><button class="text-button" data-close="remove-dialog" aria-label="<?= e(tr('关闭')) ?>">×</button></div><form id="remove-form"><input name="domain_id" type="hidden"><label><?= e(tr('处理方式')) ?><select name="mode"><option value="forget"><?= e(tr('仅移除面板管理，保留云端 DNS 与主机名')) ?></option><option value="restore"><?= e(tr('恢复原 DNS，保留云端主机名')) ?></option><option value="delete_remote"><?= e(tr('恢复原 DNS，并删除本面板创建的主机名')) ?></option></select></label><p class="hint"><?= e(tr('历史与日志保留。复用的云端主机名不会自动删除。恢复任务需要先处理该域名未结束的其他任务。')) ?></p><button class="primary"><?= e(tr('执行所选操作')) ?></button></form></dialog>
<?php require __DIR__.'/zone-dialog.php'; ?>
<dialog id="key-dialog"><div class="dialog-head"><h2><?= e(tr('保存 API Key')) ?></h2><button class="text-button" data-close="key-dialog" aria-label="<?= e(tr('关闭')) ?>">×</button></div><p><?= e(tr('此明文只展示一次，关闭后无法再次读取。')) ?></p><pre id="new-key"></pre><button class="primary" id="copy-key"><?= e(tr('复制 Key')) ?></button></dialog><div class="toast" id="toast" role="status" hidden></div></body></html>
