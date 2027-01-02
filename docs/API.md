# 公开 API

本文说明当前接口契约，已验证范围见[验证状态](IMPLEMENTATION_STATUS.md)。基础路径为 `/api/v1`，响应使用 JSON。

对应应用版本 `0.1.0-beta.69`。MySQL 和 SQLite 共用同一份公开 API 契约。隔离 HTTP 测试覆盖鉴权、权限、限流、幂等、配置生命周期、域名切换、批量处理及导入导出。真实账号测试另见[验证状态](IMPLEMENTATION_STATUS.md)。

## 如何判断切换是否需要处理

从 beta.63 起，`GET /domains`、`GET /domains/{id}` 和 `GET /zones/{id}/records` 中的受管域名提供 `pending_change_id`。有值时显示「切换待处理」，并仅对详情中 `configuration_changes[].id` 与它相等的变更使用相同提示。没有待处理切换时该字段为 `null`。Cloudflare 原有未纳管记录不使用该字段。

原有的 `status` 和变更状态仍然保留。上一次配置可为 `active`，未完成的变更可为 `applying`。重试排队后标记清除，此时仍要等任务完成。不要根据历史错误或证书状态判断切换是否成功。

`GET /domains` 新增的 `stats.change_pending` 是 `stats.active` 的子集。面板的「接入完成」为 `active - change_pending`，「需要处理」为 `attention + change_pending`。兼容旧版时可以将缺失的计数视为 0。

## OpenAPI 规范与导入

已安装实例的 `/health`、Web 和 API 共享迁移检查。缺少迁移记录时返回 HTTP 503 和 `migration_required`，消息列出缺少的文件。入口版本字段与已执行记录不符时返回 HTTP 503 和 `schema_mismatch`。迁移或恢复备份后重新检查健康状态。

[OpenAPI 3.1.1 JSON](../public/openapi.json) 随版本提供，安装后的 `/openapi.json` 无需登录即可下载，仅包含接口结构和示例，不包含账号、凭据或运行数据。覆盖 `/health` 及全部 `/api/v1` 的 21 个公开操作，管理员接口仍见本文单独说明。

Swagger Editor 选择导入本地文件；Postman 选择 Import → File 或安装地址的规范 URL。导入后将 server 改为自己的面板地址，Authorize / Bearer Token 填写在面板生成的 API Key。首次绑定 CF、创建 Key 与预设由管理员在 Web 完成。浏览器跨站调用仍受同源策略限制，规范导入不自动放开 CORS。

规范包含权限范围、分页、语言、幂等键、异步任务、错误响应、批量预览和确认。接口成功接收不代表 DNS 或证书已经生效；批量与多域名创建还需逐条检查 items 的失败结果。

CI 使用固定版本校验器验证规范，并将隔离安装实际的 HTTP 请求 / 响应逐条对照；全部 21 个操作必须有成功用例，含 DNS 任务详情及重试。实际通过计数见[验证状态](IMPLEMENTATION_STATUS.md)。

## 变更确认与管理员会话

批量切换模式或删除时，请将每条预览返回的 `expected_rrset` 原样带回。该值可能同时绑定记录指纹、入口版本和优选配置，请勿自行计算。入口变更、DNS 被替换时重新读取并预览。关联域名任务暂停期间，外层 DNS 任务维持 `waiting_domain`。改密后其他管理员会话需要重新登录，已签发的 API Key 独立撤销。

## 面板自身的访问地址

「系统设置 → 面板访问地址」使用管理员专用接口，公开 API Key 即使具有全部权限也不能调用：

- `GET /api/admin/panel-settings` 只返回 `app_url`，不返回数据库配置或应用密钥。
- `PATCH /api/admin/panel-settings` 要求管理员会话与 `X-CSRF-Token`，正文示例：`{"app_url":"https://panel.example.com","expected_app_url":"http://localhost:8080"}`。`expected_app_url` 必须与读取值一致，旧值冲突返回 409。

地址支持 HTTP / HTTPS、域名、IP 与端口，统一大小写、根路径斜线和默认端口；拒绝账号信息、非根路径、查询参数和片段。保存只更新私有配置中的 app_url，保留数据库、应用密钥、安装锁及 CF 凭据；变更记录 `panel.url_changed` 审计。保存不强制跳转，换域名后重新登录。新域名解析、Web 服务与 HTTPS 应先配置完成。

此设置针对面板本身，与业务域名、优选入口及 SaaS 回源分开维护。公开 OpenAPI 仍描述 `/health` 与 `/api/v1` 的 21 个操作。

## 管理员 Cloudflare 账号认证

仅管理员 Web 会话可调用以下接口，写操作要求 CSRF，公开 API Key 返回 403：

- `POST /api/admin/accounts`：`name` 与 `auth_type`。api_token（默认）填写 `token`；global_key 填写 `email` 与 `global_key`，两种凭据不能混填。
- `PATCH /api/admin/accounts/{id}`：同方式编辑时密钥留空保留现有值；切换方式必须重新填写凭据，Global Key 邮箱必填或保留已有邮箱。返回账号 ID，不返回凭据。
- `GET /api/admin/accounts/{id}/auth`：返回 `auth_type` 和 `email`（Token 为 null），仅供编辑，不返回密钥，已删除账号返回 404。
- `POST /api/admin/accounts/{id}/sync`：只读同步可访问 Zone。Web 保存后自动调用，并启动已有 SaaS 读取；API 直接添加账号后应自行调用同步与读取接口。
- `DELETE /api/admin/accounts/{id}` 仅删除面板中的账号及关联缓存。保留审计日志，无 Cloudflare 请求。未找到或重复删除返回 404。有依赖时返回 409 `config_in_use`，与后台操作或扫描步骤冲突时返回 409 `operation_busy`。

删除成功返回 `data.deleted=true` 和 `data.cleanup`。统计只计本次清理的本地数据。

| 字段 | 含义 |
|---|---|
| `zones`、`dns_snapshots`、`dns_records` | 移除的主域名、快照及快照内 DNS 记录数 |
| `dns_operations` | 清除的已结束原 DNS 任务数，含失败和待人工处理的任务 |
| `inventory_zones`、`inventory_items`、`inventory_runs` | 各批次移除的主域名条目、SaaS 主机名条目及清空后移除的批次数 |
| `relinked` | 其他账号因跨账号关联失效而重新分析的主机名条目数 |

关联读取批次的创建响应会失效。已删除账号的主域名创建和 DNS 批量写入请求保留幂等键与指纹，重放原请求返回 409 `account_removed`，不会再次提交操作。

`/api/v1/config` 的账号仅增加 `auth_type` 元数据，不返回邮箱和密钥；导出格式和公开 API Key 的 Bearer 认证保持不变。账号 API Token 与面板公开 API Key 是不同凭据。

界面和接口错误提示支持简体中文 / English。通过 `Accept-Language: en` 请求英文；已保存的 `panel_locale` Cookie 优先。响应 `Content-Language` 标识本次语言。HTTP 状态、error.code、字段名与枚举值保持稳定，持久化日志及原始诊断仍保留来源文本。

## 预览和清理本地历史数据

以下两个接口仅供管理员 Web 会话使用。两步均要求 `X-CSRF-Token`，公开 API Key 返回 403。服务端确定待清理范围，不接受客户端指定待删除的账号或 Zone。

1. 调用 `POST /api/admin/accounts/cleanup/preview`，提交 `{}`。预览只查询本地数据库。响应 `data.items` 包含可清理账号的编号、显示名称、原删除时间、各类数量和 `keep_placeholder`。归档外键需要保留匿名编号时该值为 true。`data.skipped` 列出跳过的账号及原因，`active` 表示状态异常，`in_use` 表示仍有引用或任务，`ambiguous` 表示归属不明确。
2. 核对 `data.totals` 和账号列表。若 `data.preview_token` 为 null，表示没有可清理项。否则，在同一会话中于 5 分钟内调用 `POST /api/admin/accounts/cleanup/confirm`，提交 `{"preview_token":"<上一步返回值>","confirm":true}`。成功返回 `data.cleaned=true`、`totals` 和 `skipped`。每个清理成功的账号都会追加一条 `account.history_cleaned` 审计事件。

汇总包括 `accounts`、`placeholders`、`zones`、`dns_snapshots`、`dns_records`、`dns_operations`、`inventory_zones`、`inventory_items` 和 `cached_responses`。多个账号共享的批次响应只统计一次。预览不返回凭据、DNS 内容或旧请求体。

新预览会使上一次预览失效。缺少明确确认或提交额外参数返回 422。令牌无效或重复使用返回 409 `cleanup_preview_expired`，目标变化返回 409 `cleanup_preview_changed`，后台或扫描锁冲突返回 409 `operation_busy`。确认期间数据库锁等待超时返回 503 `cleanup_busy`，事务回滚，预览令牌已消耗。请重新预览，勿自动确认。

预览时可用 `scope` 选择一个范围，省略时为 `accounts`。确认时只传上面的令牌和确认值。每次成功处理其他范围会追加一条 `local.history_cleaned` 审计事件。

| scope | 内容 |
| --- | --- |
| `accounts` | 原有已删除账号清理 |
| `resources` | 经核实的失效优选入口、已解除引用的自动回源、可释放的旧入口名称、有删除凭据的过期 DNS 缓存、已无入口依赖的历史核验凭据 |
| `zones` | 无业务引用的不可用主域名，移除快照并隐藏，保留同步标识 |
| `history` | 提交 `{"scope":"history","days":30}`，可选 7、30 或 90 天。保留每个主域名的最新有效扫描和未完成任务。旧写请求的幂等键继续防止重复提交，已清理详情返回 409 `history_expired` |

在后三个范围，`items` 返回 `kind`、`id`、`name`、`count`，`totals` 按类型计数。计划与时间截止点绑定，不能提交任意行号。

`resources` 也会识别解除纳管后通过面板删除原生 DNS 遗留的自动回源，以及仅被归档的关云或开云记录选过、从未部署的已删除入口。仅解除纳管、删除凭据不符、仍有同名路由或快照待同步时不会释放回源。确认时会重新计算计划，数据变化返回 409。归档前，`history` 会保留这些回源的删除凭据。已部署入口的删除凭据也会保留至释放前缀。预览沿用 `kind=entries`，不会向客户端返回部署快照或原 DNS 内容。

在 `scope=resources` 的预览中，`kind=recheck_receipts` 表示已归档入口遗留的核验凭据。`id` 是历史域名编号，`name` 是域名，`totals.recheck_receipts` 是待清理的凭据数。预览不返回凭据内容。若没有这类项目，汇总中省略该字段。

确认时只提交本轮预览令牌和 `confirm=true`，无需提交域名 ID。凭据被替换、出现新依赖或同步暂停后，旧计划失效。单独清理历史核验凭据不访问 Cloudflare。确认成功会在 `local.history_cleaned` 中记录清理数量，保留原始域名快照和历史日志。

## 重新核验已解除纳管的主机名

以下操作仅限已登录的管理员。POST 需要 `X-CSRF-Token`，公开 API Key 无权操作。

1. `GET /api/admin/entries/recheck` 列出可核验的历史引用。传入 `?scan_id=123` 可限定到该批次未发现原 ID 和同名主机名的候选。扫描状态中的 `run.recheck_count` 仅作提示。
2. `POST /api/admin/entries/recheck/preview` 提交 `{"domain_id":123}`。服务端根据原始快照查询 Cloudflare。核验通过时返回域名、入口编号和名称、原主机名 ID、SaaS 与 DNS 主域名、演示标识和 `preview_token`。
3. 同一会话在 5 分钟内向 `POST /api/admin/entries/recheck/confirm` 提交 `{"confirm":true,"preview_token":"上一步的令牌"}`。再次核验后返回 `released=true`，并追加 `entry.protection_released` 审计。该操作不删除入口。

令牌失效返回 409 `recheck_expired`。配置、引用或快照变化返回 409 `recheck_changed`。原 ID 仍存在、同名资源或列表不完整返回 409 `recheck_occupied`。权限、限流和连接错误保留原错误信息，需重新预览。入口删除与闲置资源确认会对依赖该核验结果的入口再次发起只读检查。重新发现资源或最终云端检查失败时，原凭据作废。仅当未归档入口实际恢复保护时才追加 `entry.protection_restored`，同一凭据只记录一次。

## 优选入口检查与清理

`GET /api/v1/config` 的 `entries[]` 返回入口版本、引用统计和两个可空的状态字段。状态来自本地快照，不发起外部网络请求。

| 字段 | 含义 |
|---|---|
| `references` | 阻止删除的引用总数，等于 `active_references` 与 `protected_references` 之和 |
| `active_references` | 在用域名、配置、DNS 引用及未完成操作，同一来源重复命中只计一次 |
| `protected_references` | 解除纳管后仍有关联云端资源或未核实变更的数量 |
| `history_references` | 仅保留纳管历史的数量，不计入阻止删除的引用 |

引用数为零并不授权自动清理。历史清理仍需核对最新 DNS 快照、入口编号、目标版本与删除凭据。预览中 `cloud_resources` 表示仍有云端保护，`in_use` 表示其他在用依赖。确认前若状态变化，应重新预览。

- `target_version` 是从 1 开始的只读整数，每次成功保存入口后递增。删除预览中的 `entry_target` 引用也包含该字段，服务端将入口 ID 与版本纳入 `expected_references`。请原样传回指纹，无需自行提交版本号。
- `routing_version` 是优选切换使用的只读目标版本。类型、CNAME、IP 组、入口主域名或主机名变化时递增。改回原值仍会递增。遇到 `version_conflict` 时，重新获取当前记录并预览，使用新的确认值和幂等键提交。已转为纳管的记录使用域名 ID 和当前 `expected_version`。
- `activation_version` 是只读启停版本。停用后再启用会递增两次。若目标未变，可继续暂停的任务。两次确认之间的编辑记录保留在审计中。
- `target_status` 对 CNAME 的直接目标返回 `present`（存在 A、AAAA 或 CNAME）、`missing`（没有对应地址）或 `unknown`（无法可靠判断）。标准入口与 IP 组返回 null。
- `route_status` 将已部署的入口与其部署回执比对，返回 `matched`、`missing`、`changed` 或 `unknown`。未部署时为 null。解析匹配不保证业务 HTTPS 正常。
- 用管理员会话预览 `scope=resources`。可归档的入口以 `kind=invalid_entries` 列出。每项都有入口名称和目标，`totals.invalid_entries` 是可归档数量。确认会处理同一预览内的全部资源，请核对完整清单。
- `skipped` 中的 `no_receipt` 表示没有匹配当前入口 ID 和版本的删除凭据，例如同名重建、编辑后改回原目标或仅有 beta.37 及更早的记录。`in_use` 表示配置被引用或受保护。`deployed` 表示已部署入口的解析缺失或变化。 同步时观察到目标地址重新出现也会作废旧凭据，之后再次缺失不能沿用旧的删除记录。
- `GET /api/v1/zones/{id}/records` 返回的 `dns_snapshot.cleanup_paused` 表示相关清理已暂停，包括同步未完成或删除结果待核对。`loaded` 为真时仍可展示其他记录。清理预览中 `dns_sync_pending` 对应被暂停的主域名。原清理范围改变时，提交旧预览返回 `409 cleanup_preview_changed`。
- `dns_snapshot.pending_deletes` 列出待核对任务的 `id`、`record_id`、`hostname` 和 `status`。只隐藏对应旧记录 ID，同名新 ID 仍可显示。用 `GET /api/v1/dns-operations/{id}` 查看进度。自动重试最多 8 次。待核对任务失败后，可通过 `POST /api/v1/dns-operations/{id}/retry` 继续只读核验。若详情中 `options.delete_conflict` 为 1，须同步后重新预览，旧任务重试返回 409。
- 管理员在面板发起 `POST /api/admin/zones/{id}/dns-sync` 时，分页不一致最多额外重读两轮，每次从第一页开始。成功时 `retries` 为 0 至 2，耗尽后返回 `503 dns_page_inconsistent`，需要重新同步。此接口仍需管理员会话及 CSRF 校验。
- 预览只查询本地数据。清理前请同步相关主域名。已标记待同步、快照超过 24 小时、无权限或目标归属不明确时，不会自动归档。历史清理不修改云端记录，保留已存在的审计日志。

## DNS 删除保护

删除当前解析前，使用 `POST /api/v1/zones/{zone_id}/records/bulk` 预览。单条记录也使用这个接口，在 `records` 中只放一项。传入 `action=delete`、`mode=delete_records` 和 `preview=true`。原生记录需要 `id` 和 `expected_fingerprint`，纳管记录需要 `id` 和 `expected_version`。

- 逐项检查 `status` 和 `reference_details`。每个引用带 `name` 和 `kind`。类型包括入口域名 `entry`、入口指向的 CNAME 目标 `entry_target`、业务域名 `domain`、SaaS 接入配置 `profile` 和同主域名下的 `cname`。入口额外带 `deployed` 和可空的 `hostname`。尚未部署、没有前缀的入口也会列出。检查依据是面板配置和本地 DNS 快照，无法覆盖其他系统的引用。
- 确认影响后，将每个 `ready` 项返回的 `expected_references` 放回原记录，设置 `preview=false` 再提交。单条纳管删除也可将该字段放入 `DELETE /api/v1/domains/{id}` 请求体。有引用时必须提供。无引用也建议原样传回，以识别预览后新增的引用。
- 有引用但未确认、或提交的指纹已经过期时，单条 DELETE 返回 409 和 `dns_references_changed`。批量提交返回 202，受影响的项标为 `failed`，其他有效项可独立排队。重新预览后再决定是否提交。确认引用不能绕过 `dns_in_use` 保护，引用方不会被连带删除。

### 同时移除入口（管理员可选）

`reference_details` 的 `entry_target` 项还会返回 `entry_id`、`zone_ref`（未绑定时为 0）及 `removable`。仅管理员会话在确认 `delete_records` 时可按记录提交 `remove_entry_ids`，值为该记录预览中选中的、`removable=true` 的入口编号数组。默认空数组，保留入口。单条纳管 DELETE 将数组放在请求体中，批量接口放在对应的 `records[]` 内。预览或其他操作不要提交此选项。

同时原样传回该记录的 `expected_references`、版本号或指纹，纳管记录还须传回 `expected_rrset`。跨记录、无效或重复编号将被拒绝。Bearer 密钥不能移除入口配置，尝试提交该选项会收到 `admin_required`，批量操作在对应项内报告错误。

后台先核对解析删除结果，再检查入口和依赖。只有全部同名地址已删除且配置仍满足条件才归档。可查 `entry.invalid_archived` 和 `entry.cleanup_skipped` 审计事件。任务排队成功不能作为入口已移除的依据。

批量预览纳管记录的 `delete_records` 时，随 `id` 和 `expected_version` 一并保留返回的 `expected_rrset`。确认时原样传回，单条删除也可带上此字段。任务执行前再次核对记录 ID、TTL、备注、代理状态、标签及内容。记录在外部发生变化时停止删除并记录原因。未使用预览字段的旧客户端也受后台核对保护。

入口、回源及验证 TXT 有引用时，原生 DNS 操作可按项返回 `dns_in_use`。停用账号的原生 DNS 任务重试返回 422。手动回滚要求旧配置有效，失效时保留当前入口。

## 添加 Cloudflare 主域名

以下接口仅限管理员会话；公开 API Key 即使具有全部权限也返回 403，写操作要求 CSRF。它们不属于公开 OpenAPI 的 21 个操作。

- `GET /api/admin/accounts/{id}/cloudflare-accounts`：使用已保存凭据读取可访问的 Cloudflare 账号，返回 items（id / name）。账号列表无权限时尝试从授权 Zone 读取账号 ID；仍无结果可手动填写 Account ID，网络错误保留。演示模式返回空 items 和 demo=true，不访问云端。
- `POST /api/admin/zones`：正文 account_id 为面板本地凭据编号，cf_account_id 为 32 位十六进制 Cloudflare Account ID，name 为已注册域名。创建 type=full 的 Zone，新建返回 201，复用 / 核对返回 200；支持 Idempotency-Key。
- `GET /api/admin/zones/{id}/details`：id 为本地 Zone 编号；只读查询云端详情，刷新本地状态，返回分配的 name_servers。

返回字段包含 id、cf_id、account_id、cf_account_id、name、status、type、name_servers；创建另含 created、reconciled。创建前按目标 Cloudflare 账号和域名精确查询已有 Zone，响应丢失后先查询对账；仍无法确认返回 503 / zone_creation_unknown，调用方可用原请求重试。不会删除既有 Zone、修改 DNS / SaaS / 套餐或自动修改注册商 NS。演示模式拒绝创建和云端详情查询（409 / demo_read_only）。

创建权限和资源范围由 Cloudflare 验证。完整托管 Zone 创建后通常为 pending，用户核对 Cloudflare DNS 并修改注册商 NS 后刷新至 active，才可提交面板接入记录。API 依据见 [Create Zone](https://developers.cloudflare.com/api/resources/zones/methods/create/)。

## 主域名记录快速接入

### 载入全部原有 DNS

`GET /api/v1/zones` 默认返回全部账号的主域名，支持 `?account_id=2` 只读筛选指定的本地账号 ID；需要 domains:read。每个主域名返回其所属的本地账号 account_id / account_name；前台可先选择账号，再选择它的主域名。未知或已删除账号返回空 items，停用账号保留 account_active=0；非法参数（含 0、非整数或数组）返回 422。此参数是列表筛选，不改变 Key 权限。Web 在概览和 DNS 页共用账号 / 主域名选择，切换时清空旧批量选择。

`GET /api/v1/zones/{id}/records?include_existing=1&page=1&per_page=50&search=TXT`，需要 domains:read。Web 默认使用此模式；未传 include_existing 时继续返回面板接入记录，保持旧客户端兼容。

返回 `dns_snapshot.loaded / synced_at / record_count`。`managed=true` 为本地纳管记录，整数 id 沿用原接口，`observed_dns_records` 为真实读取的 A / AAAA / CNAME；`managed=false` 为原有 DNS，id 为 `cf:<CF_RECORD_ID>`，`record` 保存 type、content、ttl、proxied、priority、data 等字段，并返回 expected_fingerprint 与未完成的 operation。cf: 标识提交至下述批量入口，不能用于整数域名详情路径。列表保留同名无关 TXT / MX 等，搜索原记录支持名称、类型和内容。

管理员会话调用 `POST /api/admin/zones/{id}/dns-sync`，带 CSRF，只读同步该 Zone 全部 DNS，返回 count、synced_at 和 message；公开 API Key 返回 403。页面首次打开未加载的主域名会自动调用。成功覆盖本地完整快照；读取失败、重复记录或超限保留上次结果，不修改 CF。原有 DNS 可编辑、删除及批量处理，下面的确认与任务接口负责执行。

### 原有 DNS 编辑、删除与三种模式

共用 `POST /api/v1/zones/{zone_id}/records/bulk`，需要 domains:write，Web 会话带 CSRF，每次 1 至 50 条。preview 默认 true。原有记录使用字符串 id 和列表返回的 expected_fingerprint，已纳管记录仍使用整数 id / expected_version，可混合请求。示例为预览一条 MX 的修改：

```json
{"action":"update","preview":true,"records":[{"id":"cf:CF_RECORD_ID","expected_fingerprint":"64_HEX_FROM_LIST","changes":{"content":"mail.example.com","priority":10,"ttl":600}}]}
```

action=update 的 changes 允许 name、type、content、ttl、proxied、priority、comment、tags、data、settings，只修改提交字段；也可在顶层传公共 changes。原有记录的删除使用 action=delete、mode=delete_records；不适用恢复原解析或仅移除面板管理。切换使用 action=set_mode、dns_mode=dns_only / proxied / preferred，仅 A / AAAA / CNAME 可用。开云设置 ttl=1，普通切换保留现有内容。

原生记录进入优选可指定 entry_id、profile_id，默认使用全局设置；可显式覆盖 source_ip 或 source_hostname，也可传 check 设置路径、预期状态码及关键字。已纳管记录的批量优选可切换 entry_id，其余沿用自身配置；修改回源与检查条件使用域名编辑接口。已有 SaaS 优先按原配置纳管再切换。单一原记录默认取当前源站；同名多地址必须明确回源并传 include_same_name=true，完整地址范围在 before 中展示，同名选择合并为一项任务。优选预览返回 expected_rrset，确认必须带回，防止同名范围在确认间变化。

预览只有 GET 核对和本地校验，不写 CF、不创建执行任务。确认传 preview=false 和 Idempotency-Key，返回 202，逐项 status 为 queued / unchanged / failed；queued 项返回 operation_id（原记录）或 job_id（已有纳管域名）。原记录返回 before、after、references 与 message，after=null 表示删除。确认后仍由 Worker 再次核对原始基线，发现外部变化返回需处理，不覆盖。选择或预览不授权后续自动提交。

`GET /api/v1/dns-operations/{id}` 需要 domains:read，返回 queued / waiting / waiting_domain / completed / needs_attention / failed、before / after、last_error 和委托的 domain_id / job_id。`POST /api/v1/dns-operations/{id}/retry` 需要 domains:write，Web 带 CSRF，仅失败任务可重试。提交、执行、冲突和重试记录审计；修改或删除响应丢失时读回对账，不盲目重复写入。

先配置全局默认 SaaS、访问入口和回源，调用 `GET /api/v1/zones` 获取本地 Zone ID（不是 Cloudflare Zone ID），然后提交：

```http
POST /api/v1/zones/12/records
Authorization: Bearer <API_KEY>
Content-Type: application/json
Idempotency-Key: <UNIQUE_KEY>

{"name":"aaa","type":"A","source_ip":"<PUBLIC_ORIGIN_IPV4>"}
```

如果 Zone 为 `aaa.com`，业务域名即为 `aaa.aaa.com`。`name` 可为相对名称、完整域名或 `@`；也可使用明确的 `hostname` 字段，但必须属于该 Zone。`type` 为 `A` / `AAAA` 时 `source_ip` 必填；选择 `preset` 时使用 `origin_id` 或默认回源预设。`profile_id`、`entry_id`、`check` 可覆盖全局默认值，DNS 账号始终取自所选 Zone。

源站 IP 绑定到 SaaS 账号的自动代理回源，访客侧 DNS 按默认优选入口生成。该接口返回 202 和 `items[].domain_id / job_id`。默认不授权替换已有 DNS；明确需要时传布尔 `replace_existing: true`。查询记录支持 `page`、`per_page`、`search`，返回 `source`、`record_type`、`dns_records` 和 `applied_config`。

修改已接入源站可向 `PATCH /api/v1/domains/{id}` 传 `source_ip` 和 `expected_version`，也可传 `type` 验证地址族。改回预设传 `origin_id`，不要同时传 `source_ip`。完成后从详情读取新生效快照。

**独立回源前缀**。创建单条记录时可传 `{"name":"www","type":"CNAME","source_hostname":"origin.example.net","source_prefix":"web01","dns_mode":"preferred","entry_id":12}`。如果所选 SaaS 站点是 `example.com`，面板将使用 `web01.example.com` 作为代理回源。业务 CNAME 仍指向入口 12。

`source_prefix` 只填一个 DNS 标签，限 1 至 63 位英文字母、数字或连字符，首尾不能为连字符。新建时留空或省略会自动生成。编辑时若源站不变，省略前缀保留原别名。可单独 PATCH `{"expected_version":2,"source_prefix":"web02"}` 更换面板管理的回源别名。更换源站时请留空自动生成或选择未占用的前缀。导出和导入保留自定义前缀。

`records/bulk` 在 `action=set_mode`、`dns_mode=preferred` 且只有一条记录时支持该字段。预览和确认需传相同参数。预览只读。确认后如需创建 SaaS 主机名，后台会先核对并移除冲突的业务 CNAME，再写入验证解析，期间可能短暂中断。申请失败时尝试恢复原记录。已有 SaaS 按原配置纳管，不接受在纳管时重命名回源。

回源默认使用 IP：`{"name":"dns","type":"A","source_ip":"<PUBLIC_IP>","entry_id":12}`。手动选择 CNAME 回源时传 `{"name":"dns","type":"CNAME","source_hostname":"origin.example.com","entry_id":12}`；source_ip 与 source_hostname 互斥，CNAME 不接受 IP 或业务域名自身。PATCH 同样支持 type=CNAME、source_hostname 和 expected_version。面板为 CNAME 源站创建独立代理别名，原有 type=preset / origin_id 只作历史配置兼容。

entry_id 只表示优选目标，与回源地址分开。kind=cname 的目标只有一个域名，kind=ip 可保存 1 至 10 个不同 IP（支持混合 IPv4 / IPv6）。绑定自定义入口后，业务域名只生成一条 CNAME 指向入口，多个 A / AAAA 发布在入口主机名下；旧的未绑定入口配置保留直接解析行为。这不包含自动测速或故障切换。CNAME 回源需要迁移 004，自定义入口需要迁移 005。

`dns_mode`：`dns_only`（关云，A / AAAA 或 CNAME 直连源站）、`proxied`（开启小黄云并使用自动 TTL）、`preferred`（优选，默认）。创建与 PATCH 均可传入；普通 DNS 要求明确的 source_ip 或 source_hostname，不能直接把历史回源预设当源站。普通 DNS 保存以 CF DNS 内容和代理状态核对为准，不标记为 HTTPS 检查通过。

一键模式切换示例：`PATCH /api/v1/domains/123`，`{"dns_mode":"proxied","expected_version":2}`。只传模式时保留当前生效入口和回源快照。待任务完成后读取 `dns_mode`，处理中从 `configuration_changes[].to_config` 查看目标，不能把排队中的目标当作已经生效。普通 DNS 首次进入优选会自动补齐 SaaS 主机名及验证；离开优选保留 SaaS 资源以供恢复，明确移除时按归属处理。

## 批量切换与删除

`POST /api/v1/zones/{zone_id}/records/bulk`，需要 `domains:write`；Web 会话调用还需 CSRF。每批 1 至 50 条显式记录，同一主域名，重复 ID、缺失版本、非整数 ID / 版本拒绝整个请求。

```json
{
  "action": "set_mode",
  "dns_mode": "proxied",
  "preview": true,
  "records": [
    {"id": 12, "expected_version": 3},
    {"id": 15, "expected_version": 1}
  ]
}
```

`dns_mode` 可选 `dns_only` / `proxied` / `preferred`。`preview` 默认 true，返回 200；逐条校验并回滚临时本地写入，不创建持久任务或调用云端。API 请求审计正常记录。确认时传 `preview:false` 和新的 `Idempotency-Key`，返回 202。界面只提交预览结果为 ready 的条目，服务端再次验证版本。部分条目失败不会阻断其他有效记录，已是目标模式的条目不创建新任务。

返回 `batch_id`（预览为 null）、`summary` 与 `items`。summary 包含 total / ready / queued / removed / unchanged / failed；items 含 id、hostname、expected_version、status，以及已排队项的 job_id 或失败项的 error.code / error.message / error.status。不同 Zone 或已移除的 ID 不返回域名。queued 只表示已提交后台任务，不能解释为 DNS 已切换或已删除；后续通过记录详情、任务接口和日志查看执行结果。

批量删除将 action 改为 `delete`，通过 `mode` 明确处理方式。下表适用于普通记录。失败的新建、首次纳管和已撤销记录按[失败恢复规则](#recovery)处理。

| mode | 行为 |
| --- | --- |
| `delete_records`（批量默认） | 删除当前匹配的 A / AAAA / CNAME，不恢复原解析，清理自有 SaaS 与验证资源，归档管理记录 |
| `restore` | 恢复原 DNS，保留云端主机名 |
| `delete_remote` | 恢复原 DNS，删除面板确认创建的主机名 |
| `forget` | 仅移除面板管理，保留云端资源并取消未结束任务 |

其他删除方式与模式切换均要求先处理未完成任务。实际删除会检查 DNS 外部变化，保留无关 TXT / MX、复用或归属不明的云端主机名以及审计历史。失败条目可处理原因后重新读取版本、预览和提交。网络重试必须复用原请求体和幂等键，避免重复排队。

## 管理员导入导出与版本

以下接口仅支持管理员 Web 会话；写入还需 CSRF。公开 API Key 无法调用：

| 方法与路径 | 内容 |
| --- | --- |
| `GET /api/admin/export` | 全部配置与记录计划；不含凭据 |
| `GET /api/admin/export?zone_id=12` | 单 Zone 及其记录依赖，不含全局默认配置 |
| `POST /api/admin/import` | `document`、`account_bindings`、`preview`、`apply_defaults` |

`account_bindings` 示例：`{"exported-account-ref": 3}`。未显式绑定时，仅在本地同名、同服务商且启用的账号恰好一个时自动匹配。导入前必须同步 Zone。`preview` 默认为 true，预览与正式提交采用相同校验，预览不持久化任务或配置；确认时传 false。`apply_defaults` 默认为 false，只有全量文件包含默认配置时可启用。确认提交支持 `Idempotency-Key`。所有条目在同一事务中导入，记录冲突会拒绝整批提交。

导出 JSON 使用 format="cf-saas-panel"。无自定义入口时，基础优选为格式 1，普通 DNS 为格式 2，含 source_hostname 时为格式 3；自定义入口一般使用格式 4，保存入口域名与账号 / Zone 依赖。含标准 CNAME 为空的已有 SaaS 配置时使用格式 5：本地已纳管可复用，新安装必须先读取并纳管，不能从此文件重新创建接入。新版导入兼容 1 / 2 / 3 / 4 / 5，低版本拒绝未支持的字段。文件只包含配置和已纳管接入计划，不导出只读载入的其他 DNS。优选 IP 组完整保留，应用版本在 app_version 中，不含凭据或云端运行标识。请求最多 1 MiB、界面文件限 950 KB；每次最多 1000 条记录，各配置分组最多 2000 项。

应用版本还在 `GET /health` 的 `data.version`、`GET /api/v1/config` 的 `data.version` 和 CLI `version` 命令中提供。全量数据库及密钥备份另见部署说明。

## 管理员自动读取 CF 配置

`GET /api/admin/accounts/{account_id}/saas-discovery?zone_id=<CF_ZONE_ID>`，仅管理员 Web 会话可用，API Key 返回 403。Zone 必须属于该已同步且启用的账号。与记录接口的本地 Zone ID 不同，此处传账号下实际 CF Zone ID。

返回 `name`、`zone_id`、`zone_name`、`fallback_origin`、`fallback_status`、`cname_candidates`、`cname_target` 和 `source`。读取 CF 默认回源后，从该站点 DNS 筛选直接指向它的橙云 CNAME，排除通配符和其他站点。仅一个候选时自动返回 cname_target；多于一个或没有候选时为 null，交由用户选择或补充。权限 / 网络错误和未配置默认回源不会被当作成功。

发现过程只读，不创建配置或修改 CF。确认保存仍使用既有 profiles 管理接口；Web 表单会复用同账号 / Zone 的现有配置，避免重复创建。Web 保存首次 SaaS接入配置和默认优选入口后另行调用 defaults 接口；直接使用管理 API 时仍应显式保存默认值。Demo 的 source 为 demo，只读本地已有预设，不调用真实 CF。

## 鉴权与权限

管理员在面板创建 API Key，明文仅显示一次。调用时发送 `Authorization: Bearer <API_KEY>`。Key 可指定有效期并随时撤销，不在 URL 中传递。

| 权限 | 允许的操作 |
| --- | --- |
| `config:read` | 读取可供接入选择的 SaaS、入口、回源和 DNS 账号标识，不含凭据 |
| `domains:read` | 查询域名、任务和诊断结果 |
| `domains:write` | 创建接入、切换配置、诊断、任务控制、回滚及移除管理 |
| `logs:read` | 读取脱敏审计日志 |

凭据管理、安装和 API Key 管理使用管理员 Web 会话，不通过上述 Key 开放。

## 接口列表

| 方法与路径 | 作用 | 权限 |
| --- | --- | --- |
| `GET /api/v1/config` | 查询配置选项和状态 | config:read |
| `GET /api/v1/zones` | 主域名列表、所属账号和记录数，可选 account_id 筛选 | domains:read |
| `GET /api/v1/zones/{zone_id}/records` | Zone 下的接入记录，含源站与实际 DNS 目标 | domains:read |
| `POST /api/v1/zones/{zone_id}/records` | 使用记录名及源站 IP 创建接入任务 | domains:write |
| `POST /api/v1/zones/{zone_id}/records/bulk` | 预览 / 提交批量模式切换或删除 | domains:write |
| `GET /api/v1/domains` | 分页查询域名 | domains:read |
| `GET /api/v1/domains/{id}` | 域名、验证和变更详情 | domains:read |
| `POST /api/v1/domains` | 单个或批量创建接入任务 | domains:write |
| `PATCH /api/v1/domains/{id}` | 为已接入域名提交入口 / 回源 / 检查配置变更 | domains:write |
| `DELETE /api/v1/domains/{id}` | 按指定模式移除管理或恢复 DNS | domains:write |
| `GET /api/v1/dns-operations/{id}` | 原 DNS 修改任务及修改前后内容 | domains:read |
| `POST /api/v1/dns-operations/{id}/retry` | 重试失败或待处理的 DNS 修改，保留原基线 | domains:write |
| `GET /api/v1/jobs/{id}` | 查看任务状态 | domains:read |
| `POST /api/v1/domains/{id}/retry` | 从可恢复阶段重试。旧版首次纳管任务因证书过期或 TXT 验证超时而停滞时，会重新核对并尝试验证原主机名 | domains:write |
| `POST /api/v1/domains/{id}/pause` | 暂停后续步骤 | domains:write |
| `POST /api/v1/domains/{id}/resume` | 恢复执行 | domains:write |
| `POST /api/v1/domains/{id}/cancel` | 取消后续步骤，保留已执行变更 | domains:write |
| `POST /api/v1/domains/{id}/diagnose` | 提交诊断任务 | domains:write |
| `POST /api/v1/domains/{id}/rollback` | 优先恢复最近一次配置变更；无变更时撤销原始接入 | domains:write |
| `GET /api/v1/logs` | 分页读取或统计日志，支持 domain_id、job_id、errors_only、after_id、max_id、count_only、hostname、event、actor、since、until | logs:read |

## 查询域名审计日志

用 `logs:read` 权限查询。以下请求读取域名 42 下任务 123 的历史错误，每页 30 条。

```http
GET /api/v1/logs?domain_id=42&job_id=123&errors_only=1&page=1&per_page=30
Authorization: Bearer <API_KEY>
```

- `errors_only=1` 返回 `job.error`、`dns.error`、`dns.recovery`（接手中断的 DNS 删除）、`worker.timeout`、`saas.recheck_error`、`saas.recovery_blocked`、`change.auto_restore`、`change.origin_unconfirmed` 和 `change.origin_recovery`。传 `0` 或省略时返回所有匹配事件。任务成功后仍可查历史事件。可用 `GET /api/v1/logs?errors_only=1&event=saas.recovery_blocked&hostname=app.example.com` 查找恢复冲突。
- 按 `hostname` 可查原 DNS 首次提交（`dns.submitted`）、父任务重试（`dns.retry`）和批次汇总（`bulk.submitted`）。Worker 创建域名或子任务后，同一条日志也能按 `domain_id` 或 `job_id` 查到。`job_id` 指域名任务编号，DNS 父任务的 `operation_id` 属于另一套编号。这三类事件不计入仅错误筛选。
- 筛选条件取交集。一次批量操作只返回一条汇总，域名、任务和名称必须匹配同一成员。结果中的 `domain_id`、`job_id` 仅在匹配范围内可唯一确定时补全。多域名批次在全局查询时可为 `null`。日志原文、ID、时间不变。
- 升级会为能核实归属的旧事件建立关联。原任务已清理且只剩明文域名时，首次提交仍可按名称查找。无法核实的旧记录保留在全局日志中，不按同名新记录推断归属。
- 结果按日志 ID 降序排列，`data.total` 是筛选后的总数。翻页时把第一页 `data.items[0].id` 作为 `max_id`，其余筛选条件保持不变。例如首条日志编号为 920，第二页追加 `&max_id=920` 并改为 `page=2`。上限包含 920，后来追加的更大编号不会挤动旧页。刷新时去掉上限并从第一页开始。
- 从 beta.64 起，`after_id` 指定不包含自身的下限，首次结果为空时用 `0`。`count_only=1` 只统计符合当前筛选的日志，返回空数组 `data.items`、总数 `data.total` 和最大匹配编号 `data.latest_id`。没有匹配项时最大编号为 `null`。省略 `count_only` 或传 `0` 时按原格式返回日志正文。
- 例如先请求 `GET /api/v1/logs?domain_id=42&job_id=123&errors_only=1&after_id=920&count_only=1`。若返回 3 条且最大编号是 935，点击提示后请求 `GET /api/v1/logs?domain_id=42&job_id=123&errors_only=1&after_id=920&max_id=935`。翻页保持上下限不变。读取成功后从 `after_id=935` 继续统计，期间写入的更大编号留给下一次提示。
- `domain_id`、`job_id` 和 `max_id` 使用正整数，`after_id` 使用非负整数。无效编号或无效的 `errors_only`、`count_only` 值返回 HTTP 422。
- beta.65 的面板任务标签更新使用管理员会话。公开日志接口的响应保持不变。通过 API 查询任务状态时，使用带有 `domains:read` 权限的密钥请求 `GET /api/v1/jobs/{id}`。
- 主机名状态 `moved` 与证书状态独立。用 `event=saas.` 查找检测、恢复授权、验证与结果。域名详情的 `moved_recovery` 在恢复中返回当前阶段，否则为 `null`。预览与确认需要面板管理员会话和 CSRF，公开 API Key 无权发起。
- beta.61 增加域名详情字段 `moved_watch`。无观察任务时为 `null`。有任务时，`status` 为 `waiting`（只读复查）、`ready`（可继续）、`timeout`（已达上限）或 `blocked`（需重新核对）。`polls` 为本轮后台检查次数，`next_at` 和 `expires` 为 Unix 秒，无对应时间时为 `null`。读取详情不会发起云端检查。
- 预览后的主机名或证书变化导致恢复方式改变时，旧确认返回 409 `moved_status_changed`。重新读取详情即可看到核验后的状态。等待与就绪分别记录 `saas.status_waiting`、`saas.continue_ready`，冲突记录 `saas.recovery_blocked`，超时记录 `saas.recheck_error`。重复读取不会重复写审计。
- `ready` 后确认继续或显式重试原任务，进入 `moved_recovery=resuming`。此阶段保持当前 CNAME。其余观察状态下直接重试会返回 409 `moved_pending`。从域名详情重试时，对应 DNS 父操作同步转为 `waiting_domain`，重置本轮计数并清空当前错误。原有审计和历史失败仍可查询。
- 从 beta.62 起，面板创建并可核验的主机名仍显示 `moved`、尚无 `moved_watch` 时，重试域名任务或关联 DNS 操作也会进入 `resuming`。HTTP 202 仅表示已排队。首次只读核验主机名和证书均为 `active` 后才进入 `stabilizing` 并开始 120 秒计时。普通重试保留原有的重试审计，不授予切换 CNAME 或请求重新验证的权限。
- `moved_recovery=stabilizing` 表示已核对原目标，等待 120 秒再只读核验。此时记录 `saas.recheck_scheduled`。通过后记录 `saas.recovered` 并继续原任务。若再次出现 `moved`，任务回到 `needs_attention`，记录新的 `saas.moved`。确认阶段的冲突不会创建新任务或写入 DNS，重放失效预览不会重复记账。

## 创建接入

```http
POST /api/v1/domains
Authorization: Bearer <API_KEY>
Content-Type: application/json
Idempotency-Key: onboarding-batch-001
```

```json
{
  "hostnames": ["app.example.com", "www.example.com"],
  "profile_id": 1,
  "dns_account_id": 2,
  "entry_id": 1,
  "origin_id": 3,
  "replace_existing": false
}
```

ID 均来自配置查询。`origin_id` 对应已保存的回源，例如管理员自定义的 `dns.xxx.com` 或 `cn.xxx.com`；这里不把入口地址和源站主机名混成一个字段。

返回 202，结果包含各域名的 domain_id、job_id 或独立错误。调用方再查询任务，不需要保持创建请求一直连接。

省略配置 ID 时使用面板保存的默认值。新建请求可传入 `check`，结构与下面的切换示例相同。布尔参数必须使用 JSON 的 true / false，不能用字符串 `"false"` 代替。

## 切换已接入域名的配置

```http
PATCH /api/v1/domains/12
Authorization: Bearer <API_KEY>
Content-Type: application/json
Idempotency-Key: switch-domain-12-001
```

```json
{
  "entry_id": 5,
  "origin_id": 7,
  "expected_version": 2,
  "check": {
    "path": "/health",
    "statuses": [200],
    "keyword": "healthy",
    "timeout_seconds": 15
  },
  "replace_existing": false
}
```

仅支持同一 SaaS 配置内切换入口、回源和检查选项。`expected_version` 来自域名详情中的 `config_version`，版本不符返回 409。若所选预设 ID 未变但预设内容已经更新，仍会创建明确的变更任务；目标内容完全未变时返回 `changed: false`。

接入详情中的 `applied_config` 是当前生效快照，`configuration_changes` 是独立的变更历史。变更通过检查后才更新快照和版本。切换入口时若遇到暂时性无响应，面板在首次退避后复查一次。复查发现 DNS、回源或生效配置已变化时，任务进入 `needs_attention`，保留现场供人工核对。确认访问检查失败后，面板会尝试恢复本次 DNS 和回源。恢复过程中发现外部变动而无法继续时，显示 `rollback_failed`，保留外部值。

`replace_existing: true` 表示预检允许以当前 DNS 为基线接管偏离面板配置的记录，不表示允许覆盖任务执行期间发生的外部修改。

<a id="recovery"></a>

## 失败恢复与日志

域名详情的 `jobs[]`、`GET /api/v1/jobs/{id}` 和 `GET /api/v1/dns-operations/{id}` 都在 `progress` 内提供以下字段。客户端请直接使用这些字段。旧字段 `attempts` 供调度器跟踪连续错误，在切换阶段时可能归零。

| 本轮情况 | `failure_count` 失败次数 | `retry_count` 已启动的自动重试 | `retry_pending` 等待自动重试 |
| --- | ---: | ---: | --- |
| 首次冲突，需处理 | 1 | 0 | false |
| 首次临时失败，等待重试 | 1 | 0 | true |
| 首次自动重试成功 | 1 | 1 | false |
| 已用尽 8 次重试 | 9 | 8 | false |
| 手动重试刚提交 | 0 | 0 | false |

`retry_limit` 为 8。计数对应最近一轮连续失败，成功恢复后保留该轮结果。手动重试清零本轮计数，历史失败仍可查日志。验证轮询使用 `checks`，暂停再继续不会增加重试次数。

### 原生 DNS 删除中断恢复

`GET /api/v1/dns-operations/{id}` 的 `progress` 还包含三个字段，分别记录该任务累计恢复次数和最近一次接手信息。

| 字段 | 含义 | 无恢复记录时 |
| --- | --- | --- |
| `recovery_count` | Worker 接手未完成步骤的累计次数，手动重试保留 | `0` |
| `last_recovery_reason` | `delete_unconfirmed` 表示删除结果未提交，`readback_unfinished` 表示上次只读核验未完成 | `null` |
| `last_recovery_at` | 最近一次接手的 UTC 时间，如 `2026-12-30T14:56:41Z` | `null` |

每次接手写一条 `dns.recovery`。是否完成以任务的 `status` 和 `dns.completed` 为准。进程被强制结束时可能没有 `dns.error`，此时失败和自动重试计数均可为 0。已记录的普通失败、等待重试和手动重试本身不会增加恢复次数。旧版本已完成任务不补写历史事件。

完整撤销后，`hostname_status` 与 `ssl_status` 返回 `not_required`。这是面板的接入状态。保留或复用的外部主机名可继续存在。再次接入会回到 `pending`。旧版已撤销记录在读取时也适用这一规则。

接入失败后，首次提交 `DELETE /api/v1/domains/{id}`（`mode=delete_records`）或 `POST /api/v1/domains/{id}/rollback`，受理后即可查询清理进度。域名列表和详情返回 `status=removing`，新任务返回 `status=queued`，两者的 `last_error` 均为 `null`。`GET /api/v1/domains` 的 `stats.running` 包含移除中的域名。原接入任务仍可查询失败原因。仅预览或提交被拒绝时，当前错误不变。

清理或普通删除失败后，`POST /api/v1/domains/{id}/retry` 重新排队原任务，立即清除域名和当前任务的错误，保留任务 ID、批次 ID、`progress.failure` 和历史审计。清理任务的 `progress.delete_after_cleanup` 标明完成后是否移除本地记录。若再次失败，`last_error` 返回本次失败原因。

- `GET /api/v1/jobs/{id}` 和域名详情的 `jobs[]` 返回 `progress`。`next_run` 为 UTC 时间，`validation_deadline`、`retry_available_at` 为带时区的时间。无排期或截止时间时为 null。`failure` 保留最近的失败阶段、尝试次数、错误码、时间和经过脱敏的消息，能够识别时附带 `provider_code`。
- `progress.change_failure` 保留触发自动回滚的切换失败，`progress.restore_failure` 保留最近一次回滚失败。没有对应失败时为 null。旧任务只能从审计找回消息时，`change_failure` 仅含 `message`。重试回滚期间可用 `last_error` 查看当前错误。回滚已完成但切换未成功时，子任务为 `completed`、`stage=change_restore`，父任务仍需处理，并提示原始切换原因。
- `progress.last_https_failure` 记录本任务最近一次 HTTPS 失败，任务恢复后仍可查看。包含 `failure_code`、`error`、`checked_at`。已尝试连接时还包含 `curl_errno`、`http_status`、`retry` 及从开始到连接、TLS 握手、首字节、结束的累计毫秒数 `connect_ms`、`tls_ms`、`ttfb_ms`、`total_ms`。未到达的阶段可为 0。DNS 尚未就绪时没有 cURL 数据。一次探测内的额外尝试不会增加任务重试计数。
- `check.timeout_seconds` 为每个地址的请求总时限，整数 3 至 30，默认 12。短重试最多 6 秒，且不超过该设置。`progress.https_attempts` 按时间顺序保留最近 32 次尝试，含 `stage`、本轮序号 `attempt`、`phase`、累计毫秒数、超时预算、是否为短重试和可用的 `cf_ray`。`response_timeout` 表示 TLS 连接后未收到首字节，`header_timeout` 和 `body_timeout` 分别表示响应头或正文未读完。
- `headers_received` 表示 cURL 已触发响应头回调。未收到响应头且 HTTP 状态为 0 时，`ttfb_ms` 记为 0。连接尚未建立、正在 TLS 握手、TLS 完成后等待响应分别记录为 `connect_timeout`、`tls_timeout`、`response_timeout`。`retryable` 表示该次传输能否短重试，每轮最多额外尝试一次。收到状态码或部分响应头后不再短重试。只有收到格式有效的 CF-Ray 响应头才会提供 `cf_ray`。单次超时无法独立定位是哪一段网络或服务出现延迟。
- `change_https_retry` 表示切换碰到暂时性无响应，延迟复查一次。`dns_external_change` 表示发现外部改动，请同步并核对。重试复查任务不会恢复或覆盖业务解析。
- 临时故障最多自动重试 8 次，验证最多等 30 分钟。显式重试失败任务会重置验证窗口和计数。10 秒内再次重试同一失败任务可返回 `429 retry_cooldown`。暂停后继续沿用原验证窗口。配置切换自动恢复后，重试会新建任务，请跟踪返回的 `job_id`。
- `GET /api/v1/domains/{id}` 的 `recovery` 含原任务编号 `cleanup_job_id`、是否可重建 `can_rebuild`、变更统计 `writes` 和主机名归属 `owned_hostname`。用 `GET /api/v1/logs?job_id=123` 查任务日志，或按 `domain_id`、`hostname`、事件前缀 `job.error`、`dns.error` 查询。
- 重试、撤销等动作可在请求体传入 `{"expected_job_id":123,"expected_job_status":"needs_attention"}`。任务已变化返回 409。对已取消的新建任务，请先处理原任务，直接发起诊断会返回 409。
- 失败的新建或首次纳管可调用 `POST /api/v1/domains/{id}/rollback` 撤销并保留本地记录。要在清理后删除，可调用 `DELETE /api/v1/domains/{id}`，请求体如 `{"mode":"delete_records","expected_job_id":123,"expected_version":2}`。其中 `expected_job_id` 专用于失败清理和已撤销记录的删除保护。已恢复正常的记录会拒绝此请求。
- 此时 `delete_records` 和 `delete_remote` 都只撤销原任务的写入，保护原解析和复用资源。清理成功后才归档，已撤销再删除只归档本地记录。清理失败可重试。清理进行中或仍有未清理的变更时，`forget` 不能绕过清理。返回 202 后请跟踪任务，或检查 `removed` 是否为 true。

## 回滚与移除

`POST /domains/{id}/rollback` 恢复最近一个未完成或已生效的配置变更，只影响该变更；没有配置变更时撤销原始接入。暂停、取消及重试不自动撤销已有云端修改。

普通记录的 `DELETE /domains/{id}` 必须明确传入以下模式之一。失败的首次接入和已撤销记录适用上面的恢复规则。

| mode | 处理方式 |
| --- | --- |
| `forget` | 停止管理并归档，保留云端 DNS 和主机名 |
| `delete_records` | 删除当前匹配的接入解析，不恢复原 DNS，清理自有 SaaS 资源并保留历史 |
| `restore` | 后台恢复原 DNS，再归档，保留云端主机名 |
| `delete_remote` | 恢复原 DNS，并删除本面板确认创建的主机名；复用或创建归属不明的主机名保留 |

归档保留历史记录；用相同配置重新提交该域名可重新加入管理。已有未结束任务时，恢复类移除会返回 409，应先处理、取消或回滚原任务。

## 管理员配置接口

面板使用以下接口维护配置，只有管理员会话可调用，写入必须带 `X-CSRF-Token`。普通 API Key 即使拥有域名写权限也不能管理凭据。

| 接口 | 作用 |
| --- | --- |
| `POST /api/admin/{accounts|profiles|entries|origins}` | 新建配置 |
| `PATCH /api/admin/{accounts|profiles|entries|origins}/{id}` | 编辑或传入 active 布尔值启用 / 停用 |
| `DELETE /api/admin/{accounts|profiles|entries|origins}/{id}` | 删除无引用配置，保留审计历史 |
| `PATCH /api/admin/defaults` | 保存新任务默认配置与 check |

账号编辑时省略 token 或传空字符串保留原凭据，提供新 token 时加密轮换。入口与回源编辑不改变已接入域名的快照。已被使用的 SaaS 账号 / Zone / 共享回源映射禁止直接重写，防止影响其他域名；同一账号和 Zone 使用一份 SaaS 配置，多个回源通过回源预设管理。

### 自定义优选入口

`POST /api/admin/entries`，示例（管理员会话 + CSRF）：

```json
{"name":"国内入口","kind":"ip","targets":["1.1.1.1","2606:4700:4700::1111"],"zone_id":12,"record_name":"cn"}
```

zone_id 是本地 Zone ID，record_name 是自定义前缀，也可填写该 Zone 内的完整名称；或使用明确的 hostname 完整域名。假设 Zone 为 aaa.com，入口为 cn.aaa.com。kind=cname 时 targets 为单个优选域名。创建业务记录传 entry_id，业务侧始终 CNAME 到 cn.aaa.com；source_ip / source_hostname 仍独立表示网站源站。

配置列表返回 zone_ref、hostname、route_state；生效快照 entry 保存 hostname、zone_name、dns_account_id、dns_zone_id。保存配置不执行云端写入，后台首次接入时创建并核对共享入口，route_state=applied 才表示该计划部署过。已有入口遭外部修改或删除时停止覆盖，需要管理员检查后恢复，再重试任务。

入口必须是授权主域名的子域名，不能使用根域名、重复入口、业务记录、标准接入或回源名称；拒绝已知的本地 CNAME 循环。入口 DNS 有冲突时不覆盖，即使业务记录传 replace_existing=true。外部完整匹配的 RRset 可只读复用，外部部分 IP 组不接管；自有未完成写入可对账重试。

入口有引用或 entry_routes 部署计划后，禁止改主域名、前缀、类型或目标，返回 409；名称和启用状态仍可改。换目标请新建入口，再 PATCH 业务记录的 entry_id。删除业务或入口本地配置保留共享入口 DNS。需要释放名称时，先移除入口配置，再通过原生 DNS 删除操作逐条删除该入口的部署记录。后台核对所有记录的 ID、归属和指纹，并读回同名解析。确认没有新路由和活动依赖后，自动释放名称并记录 `entry.released` 审计。无法确认时保留前缀，同步后可用 `resources` 预览历史占用。省略 zone_id / record_name 的旧接口调用仍支持历史直接目标行为，Web 新建默认绑定入口域名。

含自定义入口的导出使用 format_version=4，entries[].alias 包含 hostname、zone_name、account_ref。单 Zone 文件包含入口所需的其他账号依赖；导入先同步入口 Zone，再绑定账号，支持预览、复用和事务导入。仍兼容格式 1 / 2 / 3；旧格式不接受 alias 字段，避免静默丢失解析链路。

## 已有 SaaS 自动读取与纳管

Web 菜单为「导入已有 SaaS」，用于接管历史配置；日常操作在域名管理。扫描中的 fallback_status=not_configured 表示此 Zone 没有 SaaS 默认回源（404 / CF 1551），不是读取失败，DNS 与主机名继续读取。真实权限错误仍在 errors 返回。单站点服务发现遇到该情形返回 422 / saas_not_configured，提示选择已经配置 SaaS 的站点。

以下为管理员接口，要求登录会话；POST 还需 X-CSRF-Token。公开 API Key 不能读取库存或纳管，已纳管域名仍使用原 /api/v1 域名接口查询和管理。

| 接口 | 作用 |
| --- | --- |
| GET /api/admin/saas-inventory | 最近批次，无记录时 run=null |
| POST /api/admin/saas-inventory | 新建读取计划，返回 201；支持幂等键 |
| GET /api/admin/saas-inventory/{id} | 状态、游标、读取来源、各 Zone 进度和错误 |
| POST /api/admin/saas-inventory/{id}/step | 一步读取，至多一条 CF 请求，或关联 100 条本地结果 |
| GET /api/admin/saas-inventory/{id}/items | page、per_page、search；域名与关联候选 |
| POST /api/admin/saas-inventory/{id}/adopt | 单条纳管预览 / 确认；支持幂等键，返回 200 |

开始前使用已有 POST /api/admin/accounts/{id}/sync 同步 Zone；Web 自动对所有启用账号执行此步骤。begin 请求 `{ "account_ids": [] }` 表示读取全部 SaaS；指定本地账号 ID 数组时仅在这些账号读取 SaaS，但 DNS 关联仍覆盖所有已同步的启用账号。begin 只保存本地计划，API 调用方负责持续调用 step 至 run.state=completed。

`run.source` 为 `cloudflare` 或 `demo`，`state` 为 `reading`、`linking` 或 `completed`。状态和单步响应中的 `run.retry_after_ms` 表示剩余等待毫秒数，0 表示可以继续。`run.retry_after` 保留为向上取整的秒数。请优先使用毫秒值。提前调用 `step` 只返回当前状态，不请求 Cloudflare，不推进步数或消耗重试次数。

管理端恢复扫描时，用原批次 ID 查询 `GET /api/admin/saas-inventory/{id}`，再按 `run.retry_after_ms` 等待。调用 `step` 可带 `{"expected_steps": 3}`，值取自上次响应的 `run.steps`。只接受非负整数。若锁内实际步数已改变，返回当前进度，不再推进或重复记审计。不传该字段时兼容旧版。批次正在执行另一步时返回 `409 inventory_busy`，可稍后重查。不要因响应丢失而新建批次。

DNS 分页不一致时从第一页重读，依次至少等待 1 秒和 2 秒。默认回源和主机名的临时错误在当前页重试。若 Cloudflare 给出更长的 `Retry-After`，按更长时间等待。最多重试两次，持续失败标明不完整并继续后续阶段。同步 Zone 的失败信息保存在 cursor.sync_errors（Web 提供的最多 100 条、每条最多 512 字符文本）。批次模式变化或超过 24 小时不能纳管，需重新读取。

items[].confidence：confirmed（关系已确定）、pending（需确认）、blocked（需处理）。profile 包含默认回源、标准 CNAME 候选与可自动确定的值；origin 为显式 / 默认回源及源站目标；routes 提供 id、DNS 所属账号 / Zone、自定义入口、目标和 chain；reasons / blockers 说明歧义或不能纳管的原因，managed 指示本地已有记录。已知配置按 IP 集合匹配，CF 返回顺序不会产生新目标；同一 CF Zone 被多个凭据读取且记录相同会合并。

纳管示例：

```json
{
  "key": "<items[].key>",
  "route_id": "<selected routes[].id>",
  "cname_target": "saas.example.com",
  "confirm_preferred": true,
  "preview": true
}
```

唯一有效关联、已确定标准 CNAME 可省略相应字段。没有标准 CNAME 候选时，cname_target 省略或为空字符串；按已读取的优选入口纳管，不猜测标准目标、不补建橙云记录。非已知优选用途必须 confirm_preferred=true，不能以确认绕过 blocked 或不属于快照的选择。preview 默认 true；预览使用读取快照并回滚本地配置 / 域名 / 任务，不调用云端写接口。确认传 preview=false 及新的幂等键，重新 GET 核对主机名、回源 / SNI、默认回源、已有标准候选及关联 DNS；变化返回 409。接口只接受快照中的方案，不能注入其他记录或覆盖本地不同的配置 / 归档历史。

确认保存 `domain.adopted=1`、`hostname_created=0` 和 DNS 快照。默认排队 `inspect` 只读任务。主机名、证书、DNS、回源及 HTTPS 检查通过后，域名才会进入 `active`。任务上下文和日志记录批次、关联方案和确认来源。

发现证书过期或 TXT 验证超时时，列表的 `remote.ssl.retry_reason` 和纳管计划的 `validation_retry` 返回 `expired` 或 `validation_timed_out`。确认时以最新查询为准。符合条件的首次纳管会排队 `revalidate`，无需单独提交验证请求。阶段 `refresh_ssl` 按原配置刷新证书，`verify_ssl` 轮询最新验证要求。保留原有业务解析、入口、回源和外部 TXT。只有本轮新增的 TXT 会被清理。重复纳管相同域名复用现有记录，不重复排队。

未修改纳管记录的定期 / 手动诊断为只读，外部 DNS 增删改会停止检查并提示核对。明确 PATCH 切换成功后 adopted=0，进入原变更及续期流程；共享原源站保持外部归属，改源站时创建独立的新回源。首次纳管失败并完成清理后，可重新读取并确认纳管同一主机名。面板会核对云端 ID、账号、入口和回源，普通新建接口不能覆盖该归档。已成功纳管且无配置变更的记录不能执行“撤销原始接入”，可选择 forget；显式变更仍支持按次回滚。delete_records 仅按明确请求删除业务 DNS，原有 SaaS 主机名、外部回源、共享入口和原 TXT 不自动删除。

Web 每次最多选择 20 条，逐条预览并仅确认通过项；每条确认独立幂等，部分失败可修正后重试。读取最多 1000 个已同步 Zone、每批 DNS 50000 / SaaS 10000 条、单 Zone JSON 8 MB；超过上限显示不完整，不将部分数据当作完整清单。当前泛域名、开启代理的业务 DNS、缺少回源 / 标准入口或授权范围外的必要记录只读显示为需处理。

## 响应与错误

成功响应：

```json
{"success":true,"data":{"items":[]},"request_id":"request-identifier"}
```

错误响应：

```json
{"success":false,"error":{"code":"validation_error","message":"请检查域名或配置"},"request_id":"request-identifier"}
```

查询列表接受 `page`、`per_page`，每页最多 100 条，返回分页信息。日志不含完整凭据。

| 状态码 | 含义 |
| --- | --- |
| 200 / 201 | 查询或短操作成功 |
| 202 | 后台任务已受理 |
| 400 / 422 | 请求格式或字段错误 |
| 401 | Key 无效、过期或已撤销 |
| 403 | 权限不足 |
| 404 | 对象不存在 |
| 409 | 域名任务或幂等请求冲突 |
| 429 | 超过限制，按 Retry-After 重试 |
| 500 / 503 | 服务错误或未安装，不返回敏感内部配置 |

幂等键在同一 API Key 范围内生效，并绑定 HTTP 方法和路径。相同键、相同路径与内容返回原结果；跨路径或内容不同返回 409。新键区分大小写。早期 MySQL 的旧键继续按原规则阻止重复执行。原生 DNS 任务的 retry 接口不支持幂等键，重复排队会返回 409。API Key 默认每分钟限制 60 次，可用 `API_RATE_LIMIT` 调整（10 至 1000）；响应包含 X-RateLimit-Limit、X-RateLimit-Remaining、X-RateLimit-Reset，超限返回 Retry-After。GET 不修改云端业务资源，但会记录 API 调用审计。

## TXT 清理状态

域名详情返回 `cleanup_status` 与每条验证记录的归属、验证用途和清理结果。业务访问成功但删除失败时保留 `cleanup_pending`，后台继续重试；不会因删除失败重新创建业务 DNS。

<a id="origin-review"></a>
## beta.69 回源待核验时的操作

当正向切换在 `change_origin` 停止时，先查看域名详情。界面会显示本次写入意图、回执和恢复记录。自动复核达到上限后不会继续循环。

| 核对结果 | 处理方式 |
| --- | --- |
| 已是预期回源和 SNI | 选择「只读重试」。读取结果一致后继续原任务。 |
| 仍为原值，想继续切换 | 选择「重新确认并写入」，比对当前值和目标值，再点「确认写入一次」。Worker 复核通过后最多发送一次 PATCH。 |
| 仍为原值，想终止切换 | 选择「放弃本次变更」，再点「确认放弃」。域名保持上次生效配置，不删除预检创建的回源、入口和 DNS。关联 DNS 父任务及本次子任务转为 `cancelled`，配置变更记为 `abandoned`。 |
| 出现第三种值、SNI 改动、主机名替换或解析变化 | 停止操作，核对 Cloudflare 和本地配置。不得将外部值当作原基线。 |

管理员会话通过 `POST /api/admin/domains/origin/preview` 提交整数 `domain_id`、`job_id` 与 `action`（`rewrite` 或 `abandon`）。返回 `current`、`target` 的 `custom_origin_server` 和 `custom_origin_sni`，以及一次性 `preview_token`。确认时向 `POST /api/admin/domains/origin/confirm` 提交相同的 `action`、`confirm: true` 和该令牌。预览有效期 5 分钟。确认失败或过期后需重新预览。写入排队返回 202，放弃成功返回 200。两者都要求管理员会话和 CSRF 校验，公开 API 令牌不能调用。

公开任务和域名详情的 `progress.origin_readback` 新增 `can_review` 和 `rewrite_queued`。前者表示可请求管理员预览，后者表示一次写入授权尚待 Worker 处理。放弃后 `status` 为 `abandoned`，`confirmed` 保持 false。普通重试和原回滚复核不会获得新写入权限。旧任务缺少可验证的意图时仍只读。

授权、放弃、确认拦截分别记录 `change.origin_reauthorized`、`change.origin_abandoned`、`change.origin_blocked`。最后一项也会出现在仅错误筛选中。执行阶段的拦截保留 `job.error`。一次新写入使用独立的延迟复核次数，历史事件和任务累计恢复次数保留。

## beta.68 回源写入与接管审计

`GET /api/v1/jobs/{id}` 和 `GET /api/v1/domains/{id}` 的任务对象共享 `progress.origin_readback`。没有回源复核时为 null。原有字段继续可用，新增字段如下。

| 字段 | 含义 |
| --- | --- |
| `status` | `pending_verification` 表示回源待核验，`confirmed` 表示已经核对云端回源与 SNI。任务是否成功仍按顶层 `status` 判断。 |
| `intent_at` | 当前方向登记写入意图的 UTC 时间。登记后进程可能尚未发出请求。 |
| `receipt_at` | 当前方向保存有效 PATCH 成功回执的 UTC 时间。响应丢失或未保存时为 null。后续读回目标值也不会补写回执。 |
| `recovery_count` | 该任务中断后接管未完成写入或核验的累计次数，初始为 0。与失败次数、自动重试次数和延迟复核次数独立。 |
| `last_recovery_at`、`last_recovery_stage` | 最近接管的 UTC 时间和方向。方向为 `change_origin` 或 `change_restore`。 |
| `last_recovery_reason` | `write_unconfirmed` 表示没有持久化回执，`receipt_unverified` 表示收到成功回执但首次核验未完成，`readback_unfinished` 表示上次只读核验中断。 |

时间采用 ISO 8601。没有接管记录时最近接管字段均为 null。旧任务缺失的时间和回执保持 null。返回值不包含内部绑定摘要、执行标记或 Cloudflare 原始回执。

用 `GET /api/v1/logs?job_id=123&event=change.origin` 查看该任务的回源事件。写入意图为 `change.origin_intent`，成功回执为 `change.origin_receipt`。未取得可核实回执时记录 `change.origin_unconfirmed`，接管未完成步骤时记录 `change.origin_recovery`，两者均计入 `errors_only=1`。进程在保存回执前退出，可能只有意图和后续接管记录。以 `change.origin_confirmed` 或 `change.origin_restored` 判定对应方向已核验。

## beta.67 回源复核

`GET /api/v1/jobs/{id}` 的 `data.progress.origin_readback` 在没有回源写入时为 null。存在时，`stage` 区分切换和回滚，`scheduled` 为已安排的延迟检查次数，`limit` 为 3，`confirmed` 表示回源与 SNI 已复核，`next_check` 是下次检查时间或 null。回源核对成功后仍需等待整个任务完成。

首次读到旧值后依次等待 2、5、10 秒，限流时尊重更长的 Retry-After。复核不计入普通自动重试。超过上限时任务为 `needs_attention`，错误码为 `origin_unconfirmed`。请先核对主机名、回源和 SNI，再重试同一任务。手动重试不会重置这次写入的复核额度。其他配置变化会触发 `dns_external_change`。请勿自动循环调用重试或重复提交回滚。

## beta.66 回滚核验

若恢复原 DNS 后未收到创建回执，Worker 会重新读取同名记录。候选与原始内容一致时，任务以 `dns_restore_unconfirmed` 暂停。通过 `GET /api/v1/jobs/{id}` 查看 `data.progress.restore_review` 中的记录 ID、内容和指纹。先核对云端归属。确认后才向 `POST /api/v1/domains/{id}/retry` 发送 `expected_job_id`、`expected_job_status`（`needs_attention`）及 `restore_fingerprint`（所见的 `fingerprint`）。只重试但不传指纹不会确认候选。Worker 会再次核对记录和同名集合。若候选改变，请重新查看任务。不要自动确认同名重建记录。

日志接口按字面匹配事件名前缀，`%`、`_` 不作通配符。`hostname=0` 和 `actor=0` 均为有效筛选。
