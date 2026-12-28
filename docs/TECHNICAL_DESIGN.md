# 技术方案

对应应用版本 `0.1.0-beta.44`。本页说明当前代码的模块职责、数据与任务设计。功能概览见 [README](../README.md)，接口约定见 [API](API.md)，实际验证范围见 [验证状态](IMPLEMENTATION_STATUS.md)。

## 源码目录

| 路径 | 职责 |
| --- | --- |
| `app/Core`、`app/Auth` | 配置、数据库、加密、会话、API Key、权限与幂等 |
| `app/Cloudflare`、`app/Dns` | Cloudflare 客户端与 DNS 适配接口 |
| `app/Services` | 配置生命周期、域名接入、DNS 操作、纳管与导入导出 |
| `app/Jobs`、`app/Http` | Worker 状态推进、路由与请求处理 |
| `bin/console.php` | 安装口令、迁移、Worker 与环境检查 |
| `database/migrations`、`database/sqlite` | MySQL 与 SQLite 的编号 SQL 迁移，升级按序应用 |
| `public`、`resources/views` | 唯一 Web 根目录、静态资源与 PHP 模板 |
| `docker`、`compose.yaml` | Web / Worker 与 MySQL 或 SQLite 的部署配置 |
| `tests` | MySQL / SQLite 集成、HTTP、账号筛选与模拟 Cloudflare 检查 |
| `scripts/package.ps1` | 白名单源码打包与摘要 |
| `storage` | 私有持久配置、密钥与日志，内容不提交 |
| `work`、`release` | 本地工具、测试数据与源码包，不进入 Git |

API 与页面调用同一服务层。Cloudflare for SaaS 与客户 DNS 操作分离；新增 DNS 服务商应扩展适配器，保留现有接入状态机。

## DNS 账号来源与主域名切换

### 从面板删除账号

管理员确认后，`Configuration::delete` 在操作锁内校验依赖。未删除的业务域名、SaaS 配置、优选入口和未结束的原 DNS 任务都会阻止删除。`AccountCleanup` 与尚未结束的读取批次共用步骤锁。锁冲突返回 409。账号同步、Zone 详情和 DNS 同步在写回前重新核对本地归属，避免迟到的响应重新写入已移除的账号。

清理与 `config.deleted` 审计事件在同一事务内提交。删除按本地账号 ID 和 Zone ID 限定范围，覆盖不可用的 Zone、DNS 快照、已结束的原 DNS 任务和相关请求缓存。移除默认账号引用，保留原有审计、归档域名和所有权历史。无历史依赖时删除账号行。历史外键仍引用账号时，仅保留已停用的匿名占位行，清空凭据和检查时间。清理服务只依赖本地数据库。

SaaS 批次可同时包含多个账号。先删除目标账号的批次条目，空批次随之移除。混合批次压紧剩余 Zone 的位置，保留当前 Zone 的分页进度。若当前 Zone 已移除，从下一个 Zone 的 DNS 首页继续。仅对失去业务 DNS、入口或中间 CNAME 的其他账号主机名，使用剩余本地数据重新分析关联。尚未完成关联的批次从头计算关联进度。

### DNS 分页重试与清理保护

`DnsPages` 对三个完整列表读取路径统一检查分页元数据、记录 ID 和总数。手动同步和优选切换后的刷新先等 1 秒，再等 2 秒，最多从第一页重试两次。SaaS 读取沿用每步一次请求，按主域名持久化重读次数和下次允许读取的时间，成功读到中间页不会重置次数。

每次保存 DNS 快照时，`ZoneDns` 在同一事务内更新该主域名的 `dns_snapshot_revision_<id>`。分步扫描在首页记录快照版本，同时核对记录内容、同步时间、清理暂停和失效标记。即使记录内容和整秒时间戳完全相同，旧扫描也不能覆盖新快照。每次标记失效都会更换标记值，只有当前版本的完整读取可以恢复。账号移除或不可用主域名归档时清除相应标记。旧库在首次写入前仍兼容已有的正常扫描游标。

手动同步与后台完整刷新在每轮请求第一页前保存版本，重试时重新取值。数据库事务只覆盖本地写入。发布时锁定主域名与快照行，核对起始版本，并保存本次核对的失效标记。跨主域名的 Worker 可独立更新入口的失效标记，因此在提交前还要通过锁定读取得最新标记。标记不一致时回滚该次快照、凭据作废及相关审计写入，保留其他连接已提交的失效标记、清理暂停状态和审计日志。只有匹配的旧标记可以清除。SQLite 通过 `BEGIN IMMEDIATE` 串行写入。

手动同步发生冲突时返回 HTTP 409 和 `dns_snapshot_changed`。已有 SaaS 扫描仍保存批次历史，放弃发布过期结果。重新同步完成前，失效的入口快照不能证明解析已消失。

已有 SaaS 扫描把 Unix 毫秒截止时间 `retry_at_ms` 存在 `discovery_runs.cursor_json` 中。失败后向上取整截止时间，每次 `step` 获取批次锁后按当前毫秒重新判断，跨 PHP 请求和进程仍然生效。旧批次只有 `retry_at` 时按秒换算。等待期间只返回状态，原有步数、重试预算、清理暂停标记和审计记录保持不变。读取成功、切换阶段或移除当前主域名时清除等待时间。浏览器优先用 `retry_after_ms` 倒计时，兼容旧版 `retry_after`。

浏览器在当前历史条目中保存管理员与安装实例的作用域、批次 ID、运行状态和重连次数。刷新或继续时按 ID 读取原批次，避免切换到其他标签页新建的批次。退出、切换页面和完成扫描时清除恢复信息。暂停取消本地计时器，已发出的单步请求允许正常结束。

面板网络中断、短时服务错误或扫描锁忙时，浏览器按 1、2、4 秒最多重连 3 次。先查询状态，确认未完成且等待期已过，才带 `expected_steps` 请求下一步。仅查询成功不会重置连续失败计数。达到上限后停止自动请求，用户可以手动继续。鉴权和权限错误直接停止。该机制独立于 Cloudflare 的 DNS 分页重试，无需写入额外的扫描审计。

发现不一致后，`ZoneDns` 在等待前写入该主域名的清理暂停标记，保留上次完整列表。失败批次中的有效地址只能使旧删除凭据失效，不能据此确认地址缺失。局部刷新与旧扫描都无法解除暂停。完整同步时，在同一事务内保存快照、核对凭据并解除暂停。清理预览和确认均重新检查暂停状态，保留既有审计，并记录重试、暂停与恢复。

### DNS 删除预览与 HTTPS 检查

`BulkRecords` 在单次删除预览或提交中复用 `DnsReferences`，按完整域名查找本地入口、SaaS 配置、业务配置和同 Zone 的 CNAME。入口目标独立于部署状态，`entry_routes.state=applied` 才标记为已部署。记录类型限 A、AAAA、CNAME，避免同名 TXT 引起误报。预览按引用类型和 ID 排序并生成指纹，提交时再计算。单条纳管删除和原 DNS 使用同一确认规则。保护性拒绝仍由 `DnsProtection` 等独立执行。

定时复查跳过路由写入，逐步核对业务记录 ID、指纹、共享入口和回源。队列中未完成的旧路由写入转人工核对。续期仍允许管理验证 TXT。处理旧版续期重建的记录时，只按已完成任务的可追溯写入回执修正删除基线。DNS 快照写入与同名清理凭据失效在同一事务中完成，审计记录保留。

`Diagnostics` 保留 TLS 验证、公网地址校验和 1 MiB 正文上限。普通入口最多尝试 4 个地址，指定 IP 组要求全部通过。每个地址的总超时默认 12 秒，允许 3 至 30 秒。未收到响应的临时连接错误最多追加一次短探测，连接最多 3 秒、总时限最多 6 秒，均受总预算限制。切换时若剩余失败均为暂时性无响应，任务在首次退避后复查一次。复查前核对 DNS 和回源，发现外部变更时停止自动恢复。每个任务保留最近 32 次尝试及最后一次失败摘要，过滤查询参数、关键字、响应正文及原始响应头。

### 入口健康与可选归档

`EntryHealth` 优先匹配最长的主域名后缀。CNAME 只检查直接目标的地址记录，不递归访问外部站点。缺少完整快照、已标为待同步、最近更新时间超过 24 小时、存在子域委派、存在可能覆盖缺失名称的泛解析、主域名归属有冲突或账号不可用时，保留配置。已部署入口按部署回执核对记录 ID 和内容指纹，包括 IP 组，发现变化只提示人工处理。

`entries.target_version` 初始为 1。每次成功保存入口时，在行锁内递增版本。即使同一秒内改回原值，也能区分两次保存。

`DnsReferences` 把入口 ID、版本、域名、部署状态和可选性纳入预览指纹。提交时从服务端复核的目标引用生成 `entry_versions`，按入口 ID 保存版本。原生 DNS 写入 `dns_operations.options_json`，纳管记录写入 `jobs.context_json`。未勾选的入口也记录版本，便于以后核对历史删除。只有管理员勾选的入口会写入 `entry_cleanup`。旧任务没有版本映射时，保留对应入口。未选择则不追加归档。删除失败不会提前移除入口。原生删除除按 ID 检查外，还会重新读取存在关联入口的同名记录。读回失败将快照标记待同步。核验及归档失败不会重试已经成功的云端删除。

历史清理和任务收尾都检查默认项、部署、业务配置、进行中的变更、DNS 任务、其他入口及回源、已同步的 CNAME 依赖。目标必须存在与主域名、入口 ID 和当前版本匹配的成功删除回执，且最新可用快照中没有同名地址。只有可确认无人使用的未部署入口能被软删除并释放前缀。旧任务详情清理会保留相关删除凭据。旧版解除纳管与 DNS 删除创建于同一秒时，核对匹配任务编号、审计插入顺序和时间下界，以处理审计跨秒落库。

### 清理旧版本残留

`LocalCleanup` 在确认时重建同一范围、同一截止时间的计划，并在事务内比较数据指纹。仅以删除凭据中的账号、Zone、记录 ID 和内容指纹匹配历史缓存。不可用主域名无引用时清空本地快照并隐藏，重新同步可恢复。扫描历史按主域名保留最新有效批次，清理已完成操作详情时保留操作编号、状态和写入幂等键。

`DnsProtection` 在原生 DNS 的预览、提交、重试及执行阶段检查活动配置和切换中的依赖。`RemovalDns` 将纳管删除绑定到实际记录 ID 与指纹。成功执行后按涉及的账号、主域名和记录名称更新快照，读取失败时标记待同步。后台重试不会临时采纳新记录作为删除依据。已部署的共享入口仍保留，其余自动回源和入口名称由 `UnusedResources` 检查引用后归档或释放。关云或开云记录仅选过入口且已归档时，保留配置快照和历史外键。删除从未部署且无活动引用的入口时，只释放名称和所属 Zone。

`DirectWithdrawal` 识别先解除管理、再通过面板删除原生解析的情况。解除管理时记录原生操作编号上界，旧版用解除管理审计和操作时间核对先后，同秒时核对提交审计的顺序。删除任务必须已执行并完成，账号、Zone、原记录 ID、名称、类型、值和代理模式需与相应凭据匹配。读回同名记录后，若还存在 A、AAAA、CNAME 或 NS，或快照失效、存在未完成任务，回源继续保留。

确认归档时将域名、配置版本、回源、任务与删除操作编号记入原任务上下文。原任务状态和旧审计行保持不变。重建只接受本轮的有效凭据。清理旧任务详情时先保留未归档回源所需的删除凭据，归档后可按保留天数清理。清理过程不请求 Cloudflare。

`AccountCleanupPlan` 只从有删除时间的本地账号开始查找。仅停用的账号不参与扫描。保留有域名、SaaS 配置、入口、未结束任务或默认项引用的账号，也检查生效快照、待切换配置和纳管的 CNAME 中间节点。归属发生冲突时跳过对应账号。已经清理过的匿名历史占位不会重复出现。

预览使用只读查询，服务端会话保存一次性预览令牌、管理员、账号编号、失效时间和数据指纹。确认时取得操作锁和相关读取批次的锁，在事务内重新生成计划。比较账号集合、快照内容、任务、共享读取批次和缓存响应的指纹，避免条数相同但内容变化时误删。清理复用普通删除的本地处理流程，使用本地 ID 隔离同名账号和同名 Zone。保留历史占位时沿用原删除时间。任何账号清理失败时，整批操作及本轮新增的审计事件一起回滚，之前的审计不受影响。

### 筛选与切换

浏览器使用 `localStorage` 保存手动选择的本地账号 ID。键按当前站点、面板安装实例和登录用户区分，值中不含账号名称或凭据。选择“全部账号”时删除偏好。首次成功读取配置后才恢复选择，之后按有效账号列表核对。已删除的账号或无效值会被清除，仍存在但没有主域名的账号保留选中状态。账号列表请求失败不会清除偏好。浏览器禁止存储时仍可在当前页面切换账号。

ZoneRecords.zones 接受可选 accountId，在原有账号未删除条件后追加参数化账号筛选。未传参数继续读取全部账号；HTTP 的 account_id 必须是正整数，未知或已删除账号返回空列表。停用账号的域名仍可读取，写入继续由既有 Zone / 账号状态校验保护。筛选不改变 API Key 原有权限。

Web 缓存已授权的主域名，按本地 `account_id` 筛选卡片和下拉选项。搜索框在这个范围内按主域名做子串匹配，忽略大小写和首尾空格。账号名称只用于显示。选择“全部账号”时，下拉选项按账号分组。页面顶部的接入状态统计覆盖所有账号，不随主域名筛选变化。

返回列表时立即重置主域名选择，清空搜索和批量勾选，保留当前账号筛选。跨账号切换时，先用缓存显示新账号的列表和选项，再用接口响应刷新。空账号不会显示其他账号的域名。浏览器历史导航进入某个主域名时会同步账号选择。

## 原有 DNS 修改与优选转换

迁移 009 增加 dns_operations。列表为原有记录返回 cf: 标识和指纹，BulkRecords 支持与整数纳管 ID 混合提交，逐项校验。DnsRecordInput 验证字段，DnsOperations 预览只 GET 核对，不写 CF、不创建可执行任务；确认后持久化原值、目标和执行选项，由 Worker 在操作锁与 Zone 锁下执行。执行前再次核对原值，先记录 write_planned，再按记录 ID PATCH 或 DELETE，读回确认并更新快照。响应丢失时检查目标是否已生效，保留其他字段，不盲目重复请求。参见 CF 官方 [PATCH 记录](https://developers.cloudflare.com/api/resources/dns/subresources/records/methods/edit/) 与 [删除记录](https://developers.cloudflare.com/api/resources/dns/subresources/records/methods/delete/)。

DnsPreference 为普通 A / AAAA / CNAME 准备优选计划。已有 SaaS 复用纳管流程。新记录在确认后保存本地原 DNS 配置，再交给 DomainChange。任务保存同名记录快照，在预检、申请和写入前核对。多地址必须明确源站并确认完整替换范围。NS 委派会阻止替换。

SaasProvision 统一处理新建和模式切换。申请前先精确查询现有主机名，匹配则复用。需要创建时，只移除已确认且冲突的业务 CNAME，立即提交主机名并写入临时验证解析。默认使用标准 CNAME，缺省时使用已核对的 active 默认回源。DNS 变更按任务写入日志，申请失败时尝试恢复原解析，记录恢复后返回的新 ID 供重试核对。非冲突的原有地址可先等待 TXT 验证，Cloudflare 返回验证错误或两轮检查仍未就绪时使用实时路由。验证完成后切到选定的优选入口。

原有记录操作状态在列表、任务详情和审计中提供；确认只是排队，不标记云端已经修改。普通失败可重试，外部变化始终要求重新核对。预览、表单修改、模式选择和取消都不会产生云端写入。Demo 的 Worker 在执行队列前退出，不得将真实凭据填入 Demo。

TXT 预验证期间保留路由的依据见 CF 官方[主机名验证](https://developers.cloudflare.com/cloudflare-for-platforms/cloudflare-for-saas/domain-support/hostname-validation/)：主机名所有权和证书使用不同验证字段，原 SaaS 流量在 DNS 目标切换前保持原路由。

## 全部 DNS 与已有优选配置

迁移 008 增加 zone_dns_snapshots。ZoneDns 只发起 GET，分页完整读取全部 DNS 类型后原子替换本地快照；保留 MX priority、CAA / SRV / HTTPS data、TTL、代理、注释等字段。失败、重复 ID 或超出 50000 条 / 8 MB 上限不替换最后完整快照。已有 SaaS 扫描完成 DNS 分页时也写入此快照。

ZoneRecords 的 include_existing=1 返回原有记录和已纳管域名。原有记录使用 cf: 前缀 ID，与本地整数域名 ID 区分；纳管域名聚合所属 A / AAAA / CNAME，其他同名类型仍独立显示。原有字段和 observed_dns_records 来自读取快照，旧公开 API 默认继续返回接入计划，避免改变已有客户端。Web 首次打开未加载的主域名自动读取，支持手动同步；已完成本地变更比快照更新时重新读取，并限制自动重试频率。

已有优选纳管不依赖标准橙云 CNAME。没有候选时 profile.cname_target 为空，仍保存真实优选入口和回源基线，不虚构域名。SaasAdoption 只为存在的标准候选做额外校验；业务、入口、回源、远端主机名和 SNI 的变化保护保持。仅明确新建接入时要求可用标准入口；旧域名的只读检查不触发创建或切流。导出格式 5 表示含此类配置，同安装复用；新安装须先读取并纳管原域名，文件不能绕过确认创建云端资源。

## Cloudflare 账号认证

迁移 007 增加 accounts.auth_type，旧账号默认为 api_token，不改写已有密文。CloudflareCredential 校验并封装凭据：API Token 保留原明文结构后加密；global_key 将邮箱与密钥封装在同一个 JSON 后加密至 token_encrypted。Cloud 将其转换为客户端参数，Token 发送 Authorization: Bearer，Global Key 发送 X-Auth-Email 与 X-Auth-Key，禁止混用。网络、HTTPS 和超时策略保持一致，云端错误同时脱敏邮箱和密钥。

账号列表只返回认证方式；管理员会话专用 auth 接口为编辑返回邮箱，不返回密钥，公开 API Key 无法访问。编辑同一方式时空密钥保留旧值，变更认证方式必须填写新凭据；改变邮箱或密钥会重置 checked_at，未改变则保留原密文与检查时间。导入导出不携带认证凭据，删除未引用账号时清空密文。

## 已有 SaaS 读取与纳管

迁移 006 增加 discovery_runs / discovery_zones / discovery_items，以及 origins.external_dns_json、domains.adopted。SaasInventory 保存可恢复游标，每个 step 最多一次 CF GET，分页读取授权 DNS、fallback_origin、custom_hostnames，最后每步关联 100 条。扫描锁独立于 Worker 操作锁，失败与退避时间持久化，局部错误不会冒充空的成功清单。输出仅保留所需的 CF 状态字段，忽略原始 SSL 和自定义元数据。

默认回源查询返回 404 / CF 1551 时表示该 Zone 未配置 SaaS，fallback_status 为 not_configured，继续读取 DNS / 主机名且不产生账号错误。403 等权限错误继续保留；有关联主机名却缺少必需回源时仍由关联分析标记需处理。手动读取单个 SaaS 服务返回明确的 saas_not_configured，普通 DNS 管理不受影响。该页面仅负责历史配置导入，日常操作使用域名管理。

DNS 表格在 720px 以下改为带字段说明的记录卡片，三个模式及编辑删除完整展示。原有记录与纳管记录共用模式颜色。PHP 模板给 CSS / JS 附加 VERSION 查询参数，升级后重新获取资源。

InventoryLinks 按最具体的授权 Zone 建索引，关联业务记录、标准 CNAME、自定义入口、后续 CNAME 链及显式 / 默认回源。相同 CF Zone 和 DNS 通过重复凭据读取时合并，不同 Zone 的同名记录保持歧义。IP 集合比较忽略排列，IPv6 使用规范化 / 二进制等价比较。外部目标作为边界，不把解析当作速度证据；循环、缺权限和不支持的结构明确列出。

SaasAdoption 接受快照 key 和候选选择，预览事务回滚所有本地写入。确认先重新 GET 校验配置未变化，再在全局操作锁内创建配置、域名和 inspect 或 revalidate 任务。新入口以 applied 只读 DNS 基线保存，原源站通过 external_dns 保存观察身份，不创建 owned managed_sources。已有相同记录可复用，旧生效快照不同则拒绝覆盖。标准 CNAME 存在多个合法别名时复用本地已确定的服务配置，并保留业务原有别名。

确认导入时，仅对已过期的证书包或 TXT 验证超时的订单自动重试。Worker 每次核对原主机名 ID、回源、SNI 与 DNS 快照。替换证书已生效则跳过 PATCH。否则按 [Cloudflare 证书验证故障排查](https://developers.cloudflare.com/cloudflare-for-platforms/cloudflare-for-saas/security/certificate-management/issue-and-validate/validate-certificates/troubleshooting/) 的说明，从详情读取原有 method、type 和 settings 并原样提交 SSL 设置，再从后续 GET 读取验证值。缺少必要参数、主机名被阻止或解析变化时停止写入。

重试复用优选接入的 TXT 创建、复用和清理逻辑。面板只在当前业务域名下按需添加验证 TXT。验证通过且 HTTPS 正常后，依据记录 ID、内容和面板标记清理本轮新增记录。若 DNS 创建响应丢失，先核对变更日志和云端记录，不重放旧令牌。状态持续不变时停止自动重试，保留人工重试入口。

AdoptedDomain 只读检查远端主机名、回源 / SNI、DNS 基线及 HTTPS；云端 active 与应用 active 分开。原记录的定期检查排队 inspect，不创建或清理历史 TXT。ManagedOrigin 对 external_dns 执行只读比对，独立源站修改才创建新的自有别名。首次纳管只补齐空的全局默认值，默认回源使用共享 fallback 预设，原有默认选择保持。

明确配置切换通过后 adopted=0，沿用原 DomainChange 失败恢复及回滚；原有 CF 主机名的 hostname_created 始终为 0，外部源站不进入自有资源清理。纳管本身无“接入前改写”，所以无变更历史时不能撤销原始接入。导出是接入计划，排除观察基线与归属；同值本地回导保留原源站，跨安装接管使用重新读取 / 纳管。

## 简化接入与配置发现

beta.11 优选链路为业务域名 CNAME → 自定义入口 → 优选 CNAME / IP 组。Web 从已授权 Zone 选择入口主域名，填写前缀及目标，默认自动命名。账号管理包含 CF 账号与 SaaS 服务设置，DNSPod 接口尚未实现。

迁移 005 为 entries 增加 zone_ref / 唯一 hostname，并增加 entry_routes 保存 DNS 部署意图及读回快照。EntryAlias 统一校验名称归属、冲突与本地 CNAME 循环；入口 DNS 使用自身 Zone 的账号，可与业务 DNS / SaaS 账号不同。生效快照保存 DNS 账号和 Zone，导出转换为可绑定的账号引用与 Zone 名称。

Worker 首次预检和应用业务入口前核对共享入口；域名切换与恢复也复查目标入口。先持久化计划，再读现有 DNS，写入带 entry 归属标记的记录，读回完成后提交 applied。自有部分写入可恢复，完整匹配的外部 RRset 只读复用，外部冲突或部分组停止处理。部署后对比记录 ID、内容、代理、TTL 与 comment；发现外部增删改停止覆盖。共享入口不随业务域名或本地配置删除。

`EntryWithdrawal` 为已删除的入口配置逐条核对部署快照和原生 DNS 删除任务。要求账号和 Zone 匹配、部署状态为 `applied`、记录带有该入口的归属标记，且每条记录 ID 和内容指纹都能与已完成的删除凭据对应。后台在删除后重新读取同名记录。部分删除、外部复用、同名替换、未结束任务、未同步快照及活动依赖都会阻止释放。

核实后，在本地事务中移除占用唯一名称的部署行，清空已删除入口的 hostname 和 zone_ref，保留配置 ID、归档引用、历史快照和审计，追加 `entry.released` 日志。已完成的业务切换以当前生效配置为准。清理历史残留使用同一套检查，将部署记录、快照与凭据纳入预览签名，确认时重新核验。清理任务详情会跳过仍需核验的删除凭据。

有引用或部署计划的共享入口禁止修改解析身份 / 目标，改用新入口和单记录变更，防止共享 DNS 绕过生效快照和回滚。历史未绑定域名的直接目标保留兼容。IP 组最多 10 个，混合 IPv4 / IPv6 发布在入口名下，业务侧只生成一条 CNAME。

回源默认 IP，手动 CNAME 使用 source_hostname；ManagedOrigin 为两者生成独立代理别名。迁移 004 保留旧 IP 哈希与快照，普通 DNS 直接使用源站，优选才创建 SaaS 回源别名。导出格式按依赖升级为 1 / 2 / 3 / 4 / 5，格式 4 保存共享入口及单 Zone 跨账号依赖，格式 5 补充标准目标为空的已有 SaaS 配置。

`SaasDiscovery` 先验证本地账号 / Zone 归属，再只读 CF fallback_origin 和该 Zone 的代理 CNAME。只接受直接指向默认回源且属于该 Zone 的普通主机名。没有结果时不凭空生成 DNS，有多个时不猜选；不在发现请求中写 CF 或本地配置。异步读取使用修订号，切换站点或退出编辑后的旧响应不回填表单。Demo 只读本地预设。既有回源预设仍可供高级用户手动选择。

登录 Cookie 名称由安装密钥派生的摘要区分，首次安装前使用私有目录作为命名空间，同时核对会话内的安装标记，拒绝仅改 Cookie 名称重放其他安装的会话文件。演示 Worker 在操作锁之外更新心跳并退出；正常 Worker 取得锁后再次核对 preview_mode，再执行任务。

## 批量操作

`BulkRecords` 接受同一 Zone 下 1 至 50 个显式记录 ID 和 expected_version，拒绝重复、缺失版本及非整数标识。预览与提交使用同一服务校验，每条记录独立保存点，应用层错误转为逐项结果，不吞掉数据库等意外故障。预览通过回滚保存点移除任务、配置、审计与本地删除写入；不调用云端 API。

API 外层沿用操作互斥锁、权限、CSRF、限流和幂等事务。确认后只提交预览可执行项，后台仍逐项重查版本与未完成任务。返回 summary / items 区分 ready、unchanged、queued、removed、failed；queued 只表示任务受理。每个新任务的 context_json 加入 batch_id，审计包含批次汇总与逐项记录。

`delete_records` 与旧的 restore / delete_remote 分开处理。Worker 校验当前 A / AAAA / CNAME 仍匹配生效目标，再通过 DNS 意图日志删除；不回放旧解析。删除后读回确认，发现新记录或外部改动则保留并停止归档。删除自身验证记录仍按归属和共享使用检查，不删除无关 TXT / MX；只清理明确由面板创建的 SaaS 主机名，复用资源保留。

域名管理先读取账号与配置，再加载统计和主域名列表。主域名不存在时清除失效链接并返回列表。切换时立即清空旧记录和勾选项，迟到的响应不能覆盖当前页。每 5 秒的定时刷新会跳过仍在加载的页面。初始化失败时用户可点击刷新，重新加载配置和列表。

选择信息由前端按主域名保存在内存，跨页保留原始版本，不随后台刷新悄悄更新确认基线。切换主域名、提交搜索或离开域名页面清空选择。网络重试保留原幂等键，成功提交后只保留失败选项。无需新增数据库迁移。

## DNS 模式

DNS 模式保存在 `applied_config.dns_mode` 及变更快照中，不额外增加数据库列；历史缺省值为 `preferred`。`DnsMode` 统一校验、生成 DNS 目标并读回验证：`dns_only` 写源站 A / AAAA、关闭代理；`proxied` 写源站 A / AAAA、开启代理和自动 TTL；`preferred` 使用已有优选入口生成规则。

普通 DNS 的 Worker 跳过 SaaS 接口，保存后验证记录内容与代理状态，不强制 HTTPS 访问或 SaaS 证书。已有记录通过 DomainChange 记录基线和回滚；目标为普通 DNS 时跳过 SaaS 回源修改，保留原主机名与代理回源。只切换模式使用旧的生效入口、回源和检查快照，避免同时应用预设的新修订。

普通记录首次进入优选由 `SaasProvision` 补齐主机名与 TXT 处理，经过 `change_provision`、`change_validation` 后再进入回源、入口和访问验证。失败恢复普通 DNS，保留已创建的 SaaS 资源以供重试或明确移除；无法确认创建归属的主机名不自动删除。优选续期任务排除普通 DNS 记录。

基础优选导出为格式 1；普通 DNS 升级为 2，CNAME 源站升级为 3，自定义入口升级为 4，含无标准入口的已有 SaaS 配置升级为 5；导入支持 1 至 5，按字段拒绝低版本，避免丢失语义。

## 主域名记录与可移植配置

`ZoneRecords` 使用本地 Zone ID 展示分组，以 `account_id + cf_id` 限定记录查询。记录写入仍由 `DomainService` 完成，并复查最具体的 Zone，避免父 Zone 接管已委托子 Zone。A / AAAA 是表单中的源站类型；实际访问 DNS 由入口配置生成。

迁移 `003_zone_records.sql` 为 origins 增加 `source_ip`，并创建 `managed_sources` 意图与归属表。`ManagedOrigin` 默认根据业务域名、站点和源站生成稳定的 `src-<hash>.<saas-zone>`。单条记录传 `source_prefix` 可自定义一个 DNS 标签，后缀固定为 SaaS Zone。确认无命名冲突后，在 SaaS 账号中创建橙云 A / AAAA / CNAME 作为独立回源。访问 DNS、验证 TXT 与回源 DNS 使用各自账号，不混用 DNS 撤销日志。自动回源不出现在共享预设列表。

源站 IP 与自动主机名进入不可变生效快照。修改源站生成新的回源，旧记录保留以供恢复；未知创建响应通过唯一归属 comment 对账。外部创建、修改、删除的回源记录触发人工处理，不接管。移除云端主机名后，才清理本域名的自动回源；保留主机名时保留回源。

`Transfer` 导出格式为 `cf-saas-panel`，按配置依赖使用 `format_version=1` 至 `5`。文件通过 ref 表达本地配置依赖，导入绑定本地账号并按 Zone 名匹配已同步的云端 Zone，不复用文件中的远端 ID 或凭据。单 Zone 导出裁剪依赖，全量导出允许恢复默认值；各记录使用其 applied_config 中的入口与回源值。

导入由全局操作锁与数据库事务保护。预览执行同样的本地校验与写入逻辑后整体回滚，配置、任务与日志不留存；确认提交后才由 Worker 异步调用云端 API。自动递增 ID 在预览后可能跳号，这是 MySQL 的正常行为。任何记录错误导致整批回滚；已有记录按实际配置比较，冲突不会被覆盖。导入不授权替换远端 DNS，冲突任务需另行处理。

`VERSION` 为应用版本唯一来源，`Version::current()` 供页面、API、CLI、导出读取。导出格式版本独立于应用版本。预览库可通过私有 setting `preview_mode=1` 禁止 Worker 执行云端步骤，并在页面显示 Demo 标识；演示 Worker 不获取操作锁，仍更新心跳，正常安装不设置此值。HTTP 测试在生成模拟任务前显式设置该隔离标志。

## 1. 技术选型

| 层次 | 方案 | 理由 |
| --- | --- | --- |
| 应用 | PHP 8.3+，模块化 PHP 服务 | 同时支持 Docker、常见虚拟主机与 Web 安装，无框架发布包依赖 |
| 数据库 | MySQL 8.0+，PDO，utf8mb4 | 配置、任务、审计和快照统一持久化 |
| 界面 | PHP 模板、原生 JavaScript、CSS | 无前端构建步骤，安装后可直接运行 |
| 云端访问 | cURL、HTTPS、固定 Cloudflare API 基址 | 支持超时、错误分类及测试替身 |
| 凭据加密 | OpenSSL AES-256-GCM | 应用密钥与数据库分离，认证加密防止密文被静默篡改 |
| 后台任务 | 数据库任务表 + PHP CLI Worker | 免 Redis，任务可恢复，支持常驻与单次运行 |
| 部署 | PHP 8.4 Apache 镜像 + Worker + SQLite 或 MySQL 8.4 | Web 根目录固定 public，后台与 Web 使用相同产物 |
| 测试 | PHP 测试脚本 + SQLite 和 MySQL 集成测试 | 覆盖真实状态流转，模拟云端 API，避免改动真实 DNS |

不把“无框架”理解为页面混写业务：路由、控制器、服务、云端适配和数据访问分别承担职责。后续如迁移框架，应保留服务与适配器边界。

## 2. 部署拓扑

```mermaid
flowchart LR
    U[浏览器] --> W[Apache / PHP Web]
    A[外部程序 API Key] --> W
    W --> M[(SQLite / MySQL)]
    J[PHP CLI Worker] --> M
    W --> S[私有 storage 配置与密钥]
    J --> S
    J --> CF[Cloudflare SaaS / DNS API]
    J --> H[DNS / HTTPS 诊断]
```

Web 处理交互和短时配置查询，长任务放入队列。Worker 等待 Web 健康，安装完成后开始处理任务。两个服务共享私有 storage。SQLite 把数据库存放在宿主机的 `./data` 内。内置 MySQL 使用独立的 `mysql_data` 卷，Web 等待其健康检查通过。

单个 `compose.yaml` 默认启动 SQLite。仅一次性运行的 `init` 服务需要挂载部署目录，它关闭网络，以独占方式发布新 `.env`，保留已有文件。Compose 在启动容器前解析环境变量，内置 MySQL 因此先执行 `docker compose run --rm init mysql` 写入服务配置、存储卷名和随机密码。后续启动时 `init` 会核对服务配置，避免旧 MySQL 部署误用新的 SQLite 目录。

## 3. 核心模块

- Core：配置、数据库、路由、会话、加密、输入规范化与异常处理。
- Install：环境检测、一次性口令、数据库迁移、管理员创建和安装锁。
- Auth：会话认证、CSRF、密码、API Key 摘要、权限范围、限流和幂等。
- Cloudflare：固定 API 基址、响应解析、错误分类和分页。
- DNS：统一适配接口，首版实现 Cloudflare，未来实现 DNSPod。
- Onboarding：预检、接入任务、验证同步、入口切换、清理和恢复。
- Diagnostics：安全解析、TLS / HTTP 与内容断言。
- Audit：云端变更意图、记录快照、操作日志和 TXT 生命周期。

## 4. 安装与配置

1. CLI 或 Docker 入口在 storage 中生成一次性安装口令摘要；明文只输出到管理员终端或容器启动日志。
2. `/install` 显示运行条件，并验证口令与 CSRF。
3. 验证数据库连接，使用数据库安装锁防止并发初始化。
4. 以可重复执行的迁移创建表，检查数据库不是已有站点后创建管理员。
5. 原子写入私有配置文件与随机应用密钥，写入安装锁，撤销安装口令。
6. 后续安装提交一律拒绝。数据库迁移与重装分离，不通过安装页重置管理员。

Docker 中 DB 参数来自环境，Web 向导仍可检测并填写；共享私有配置保存实际安装结果。配置文件不位于 public，也不通过 API 返回。

## 5. 数据设计

使用专用表保存 users、accounts、zones、profiles、entries、origins、domains、jobs、verification_records、dns_changes、entry_routes、managed_sources、domain_changes、audit_logs、settings、api_tokens、api_rate_limits 和 idempotency_requests。表结构由编号 SQL 迁移维护。

002 迁移增加配置删除标识、domains.applied_config / config_version，以及 domain_changes。旧域名在迁移时保存已有配置快照；预设编辑只改变预设，域名继续使用生效快照。引用中的配置不能删除，停用会暂停相关待执行任务；恢复步骤使用历史快照，不依赖被停用的新目标。

关键约束：规范化域名唯一；记录托管归属明确；API Key 只保存摘要；云端凭据加密；配置对象被引用时不得直接删除。任务保存持久化阶段和上下文 JSON；日志和状态分别保存，避免解析日志来恢复任务。

主机名状态与证书状态分别保存。域名另有诊断和清理状态，“业务可用、清理失败”可以同时表达。

## 6. 接入状态机

```text
precheck → hostname → verification → waiting → routing → diagnose → cleanup → completed
                          ↑             │
                          └─ 轮询 / 续期 ┘
```

预检确定标准接入或兼容性入口策略。CF DNS 首版检测 O2O：所有权依赖 CNAME 指向时先配置所需标准路由，证书 TXT 单独写入；支持所有权预验证的场景再采用先验证后切流。对于优选入口，必要时先完成标准路径，再应用目标入口并复检，不能把“改成优选 IP”当作独立的所有权证明。

Cloudflare 官方明确 O2O 不支持所有权预验证，证书验证仍是另一项能力。[所有权预验证说明](https://developers.cloudflare.com/cloudflare-for-platforms/cloudflare-for-saas/domain-support/hostname-validation/pre-validation/)

Worker 每次推进一个可持久化步骤。相同域名保持串行，外部调用前写变更意图，调用后写结果；重启时查询远端并对账。多个 Worker 通过互斥锁避免重复执行。MySQL 使用数据库命名锁，SQLite 使用私有数据目录中的文件锁，Web 和 Worker 共用同一个本地目录。

SQLite 写事务以 `BEGIN IMMEDIATE` 开始，保证先读取再写入的状态检查与更新在同一写锁下完成，嵌套事务继续使用保存点。两种数据库共用服务逻辑，`SqliteDialect` 转换固定 SQL 中的日期、JSON 和 upsert 语法。

DomainChange 独立处理已接入域名变更：保存 DNS / 远端回源基线，应用回源和入口，验证新配置，最后提交快照及版本。检查失败转入恢复阶段，只恢复该变更 job_id 对应的 DNS 与回源；外部修改导致无法安全恢复时显示 rollback_failed。

未知 API 结果先对账。云端主机名创建响应丢失后，若只能查询到匹配对象，按归属不明的复用对象处理，不擅自声明为面板创建，避免后续误删除。

### 重试与恢复

`attempts` 表示调度器当前阶段的连续失败数。Worker 在首次出错时记录一次失败，只有取出下一次重试时才增加执行计数。`jobs.context_json.retry_series` 保留最近一轮的失败次数和已执行自动重试次数，供后续阶段、任务历史和诊断读取。手动重试重置本轮计数，保留错误日志。没有该字段的旧任务与原有 DNS 操作依据现有状态和失败数计算，不需要迁移。

普通撤销与失败后清理成功时调用 `DomainService::finishWithdrawal`，将本地验证状态重置为 `not_required`，清除旧访问诊断。外部持有的主机名保留标识和快照。列表和详情对旧版已撤销行进行只读兼容处理。恢复仍生效的配置变更走独立流程。

`JobPolicy` 对单个阶段的连续临时故障最多安排 8 次退避重试，首次执行计入总尝试次数。权限或资源冲突进入 `needs_attention`。验证首次执行时将 30 分钟截止时间写入 `jobs.context_json`。新建、切换和已有证书验证共用规则，轮询不会延长期限。已有 SaaS 重试后持续返回原失效状态时最多等待 8 轮。暂停、恢复和 Worker 重启保留截止时间，手动重试重置本轮检查计数和时限，间隔至少 10 秒。

优选写入前先读取业务 DNS、默认回源和回源前缀。失败后，`FailedCleanup` 通过 `cleanup_job_id` 找到原始接入任务，按该任务的变更日志倒序恢复 DNS。任务内创建后又删除的临时路由不恢复。清理验证 TXT 时检查共享引用，清理主机名和专属回源时核对归属、记录 ID 和云端配置。发现外部修改或创建响应不明确时保留相关资源并记录原因。共享优选入口和复用的主机名保留。

取消只停止排队。撤销完成后保留本地记录，删除请求通过 `delete_after_cleanup` 标明成功后归档，未完成时保留日志和重试入口。完整清理后重建会更新配置版本并隔离历史变更。已自动恢复的切换必须显式重试，并重新核对配置。

## 7. 多回源与入口

入口和真实回源分表保存。公共优选 CNAME 和自定义 IP 属于入口；`dns.xxx.com`、`cn.xxx.com` 等合法主机名可作为管理员自定义的回源预设。

默认回源是 Zone 共享配置，单域名接入不能反复改写它。独立回源使用 Custom Origin，检查主机名、代理记录、Host / SNI 和账号能力；不满足时提示并停止该配置，不自动放宽 TLS 校验。

## 8. TXT 清理与续期

验证记录保存用途、云端 ID、名称、值、创建归属和本轮验证标识。`created` 与 `reused` 明确区分。

清理前重新读取 Custom Hostname，确认所有权和证书状态；只删除自己创建、当前内容未改变、没有其他等待任务引用的 TXT。无关值和委托 CNAME 保留。每条创建、复用、删除、跳过与失败动作写入审计。

清理出错单独重试，不能把清理失败解释为证书失败。续期同步器定期读取已接入主机名，获取新 TXT 后重新写入，完成本轮验证后清理；不能只删除首轮记录而不处理后续订单。[Cloudflare TXT 与续期说明](https://developers.cloudflare.com/cloudflare-for-platforms/cloudflare-for-saas/security/certificate-management/issue-and-validate/validate-certificates/txt/)

## 9. API 设计

`/api/v1` 为公开集成接口，Bearer Key 鉴权；Web 会话走同一服务层，写操作校验 CSRF。API Key 具有 `domains:read`、`domains:write`、`config:read`、`logs:read` 权限，不默认允许管理账号密钥。

限流以 Key 和时间窗口计数，返回 429 与 Retry-After。写入接入请求可携带 Idempotency-Key，存储请求指纹与响应；相同键不同内容返回 409。幂等请求与本地创建任务在同一数据库事务完成。

幂等指纹包含方法、路径与规范化 JSON，适用于创建、切换、控制及移除。嵌套事务使用保存点，批量提交逐项隔离错误，域名唯一约束对并发重复进行对账；锁冲突返回可重试错误。

详细路径、响应与示例见 [API 说明](API.md)。

## 10. 运行保护

配置与日志私有；禁止公网直接下载 storage、.env 和数据库备份。会话登录有限流，使用密码哈希、CSRF、输出转义及参数化 SQL。服务端 HTTPS 检查保持实际业务域名的 TLS 验证，限制公网解析目标且不自动跟随重定向进入内网。

日志不输出 Cloudflare Token、API Key、数据库密码及认证头。应用密钥丢失无法解密旧凭据，备份说明须同时涵盖配置与数据库。

## 11. 交付验证

按安装、API 权限、DNS 冲突、幂等、状态恢复、TXT 归属清理与回滚编写可执行测试。迁移与事务使用 MySQL 和 SQLite 实测，Cloudflare 请求使用可注入测试替身。

Docker 需要在具备 Docker Engine 的环境验证 `docker compose config`、构建、空库安装、容器重启和持久化。

容器启动前自动迁移，Web 与 Worker 均有健康检查。CI 在 SQLite 任务中用 `tests/browser-init.js` 启动临时 PHP 站点，以 Chrome 执行登录、完整页面初始化、域名切换和错误恢复测试。两种数据库的任务均调用 `tests/docker-smoke.sh`，分别用 MySQL 和 SQLite 验证安装、公开 API、重启和容器重建。

## 12. 多语言与镜像交付

`I18n` 依据受支持的 Cookie 或浏览器语言选择 zh-CN / en，PHP 模板只翻译系统文本。浏览器 `L.tpl` 将插值作为不透明参数，在翻译字面文本后原样还原；域名、账号名和 DNS 内容不参与词条匹配，已有 HTML 转义保留。后端错误按来源消息及占位符翻译，状态码与 error.code 不变；持久化消息在展示时翻译，数据库内容不改写。

Compose 默认使用固定版本的 GHCR 镜像。开发者可通过 `docker build` 构建，再用 `PANEL_IMAGE` 指定本地镜像。标签发布任务在源码验收后获得本仓库 packages:write，通过 GITHUB_TOKEN 推送，然后拉取发布版本再次运行隔离安装验收。镜像通过 OCI source / license / revision 关联公开源码与 AGPLv3。

## 13. Cloudflare Zone 创建与 NS 查询

ZoneManagement 管理目标账号发现、完整 Zone 创建与云端详情读取。CloudflareClient 仅额外允许 GET /accounts，不开放账号写接口；分页兼容 total_pages 与 total_count。账号列表缺权限时从授权 Zone 提取账号，仍可手动输入；服务端校验 Account ID 和域名，由 Cloudflare 校验远端资源权限。

创建处于管理员会话、CSRF、操作锁及幂等事务内。先精确查询账号与域名；创建响应不确定时查询对账，不盲目重复 POST。验证返回名称、账号、Zone ID、状态和 NS 后仅写入该本地 Zone，不重置其他 Zone，不修改 DNS、SaaS 或套餐。NS 查询只读远端并刷新本地状态；演示模式拒绝云端创建与详情请求。现有接入写入仍要求 active，无新增数据库迁移。
