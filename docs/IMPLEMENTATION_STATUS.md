# 验证状态与后续规划

当前应用版本为 `0.1.0-beta.28`。发行包、镜像摘要和对应提交的验收结果见 [GitHub Releases](https://github.com/Sigusama/cloudflare-saas-panel/releases)。

## beta.28 域名列表与页面初始化

- 在 beta.27 上复现配置渲染异常。整页测试捕获了页面错误提示，即使没有任何 SaaS 配置也会触发。改为按配置直接渲染按钮后，7 组 Chrome 测试均通过。
- 临时 PHP 站点覆盖空安装、只同步主域名、单配置和多配置。多配置分别测试简体中文、英文和 1280、390 像素宽度。验证登录、默认选项、账号筛选、搜索、DNS 页面、刷新、页面返回、后台导航与退出。
- 模拟 DNS 响应超过 5 秒的刷新周期，验证切换时立即清除旧行和批量选择，加载中不会重复请求。测试失效链接返回列表后可打开添加主域名窗口。分别模拟配置和主域名列表请求返回 503，点击刷新后均可恢复。
- 复查前端选择器和模板，另通过 44 项翻译及 22 项主域名创建界面检查。中英文桌面与窄屏分别复测 29 项失败恢复、40 项证书重试和 20 项回源前缀交互。
- 本地 Docker 构建通过 SQLite 653 项、MySQL 643 项集成检查，覆盖首次生成 `.env`、Web 安装、Worker、重启和容器重建。每种数据库验证 438 组 HTTP 请求与响应，覆盖 OpenAPI 3.1.1 的全部 21 个公开操作。
- 从 beta.27 镜像分别升级到本地 beta.28，管理员、应用密钥、加密凭据、数据和安装锁均保留。每种数据库升级后另通过 146 组 HTTP 请求与响应，并核对登录后加载的脚本版本和内容。
- 全程使用隔离测试数据和模拟 Cloudflare，未连接原面板数据库或真实 Cloudflare 账号。浏览器测试已加入 CI，以上结果来自本地验收。

## beta.27 失败计数与撤销后的验证状态

- 本地构建的 Docker 镜像通过 SQLite 653 项、MySQL 643 项集成检查。两种数据库都验证了 Web 安装、初始化、Worker、重启和容器重建。每种数据库核对 438 组 HTTP 请求与响应，覆盖全部 21 个公开操作及 OpenAPI 3.1.1 规范文件。
- 使用 beta.26 公开镜像分别安装，再升级到 beta.27 本地镜像。两套部署的管理员、数据、加密凭据、应用密钥和安装锁均保留。升级后每套另验证 146 组 HTTP 请求与响应，21 个公开操作全部通过。
- 验证首次失败、等待重试、暂停与恢复、重试成功、重试耗尽、手动重试清零、常规撤销、证书生效后诊断失败再撤销、同名重新接入、旧版已撤销记录和正常记录的状态。用上轮实测的脱敏日志复核 13 条失败事件的计数。
- 使用隔离 Chrome 测试简体中文和英文的桌面与 390 像素窄屏页面。每种组合验证 29 项失败恢复和计数显示、40 项证书重试以及 20 项回源前缀操作。
- 本轮 Cloudflare 操作使用模拟客户端，未连接真实 Cloudflare 账号或原面板数据库。

## beta.26 失败恢复与重试上限

- 使用模拟 Cloudflare 客户端覆盖直接优选、关云和开云转优选、自定义回源前缀、已有 SaaS 证书过期和 TXT 超时的恢复。验证临时故障第 9 次失败后停止，验证超时后手动重试获得新窗口，暂停再继续保留原截止时间。
- 覆盖新建失败后撤销、单条和批量删除、清理失败后重试、共享 TXT、外部修改、旧任务请求、同名重建以及已清理外部主机名的重新纳管。核对切换失败后的原 DNS 内容、代理状态、TTL、备注和标签。恢复时云平台可能重新分配记录 ID。
- 使用隔离 Chrome 检查中文和英文的桌面与 390 像素窄屏页面。覆盖失败详情、取消确认、日志定位、复制脱敏诊断、重试、撤销清理、删除和正常记录入口。
- 全新安装、自动生成 `.env`、Web 安装向导、Worker、重启和容器重建均通过。SQLite 通过 632 项集成检查，MySQL 通过 622 项。两套安装各校验 420 组实际 HTTP 请求与响应，覆盖全部 21 个公开操作，符合 OpenAPI 3.1.1 规范文件。
- 从 beta.25 镜像分别安装 SQLite 和 MySQL，再切换到 beta.26 本地镜像。两套安装的数据、管理员、加密凭据、应用密钥与安装锁保持一致，Worker 心跳、健康接口和登录检查正常。升级后两套安装各校验 140 组 HTTP 请求与响应，均覆盖 21 个公开操作。
- 本轮使用隔离 Linux Docker、本地构建镜像和测试数据。未使用真实 Cloudflare 凭据，未操作线上业务记录。

## beta.25 优选接入与证书重试

- 使用模拟 Cloudflare 客户端验证 CNAME 关云和开云切换优选、直接接入、自定义回源前缀与导入导出。覆盖申请被拒后的恢复、重试时记录 ID 变化，以及检测到外部修改后停止覆盖。
- 验证已有 SaaS 证书过期及 TXT 超时后的重试、替换证书已生效时跳过刷新、临时 TXT 归属和响应丢失后的清理。未在真实业务域名上执行这些写操作。
- 使用隔离浏览器检查中英文桌面与手机宽度的表单、预览和提交反馈。源码与镜像的双数据库及公开 API 验收结果见 [beta.25 预发布](https://github.com/Sigusama/cloudflare-saas-panel/releases/tag/v0.1.0-beta.25) 和 [GitHub Actions](https://github.com/Sigusama/cloudflare-saas-panel/actions)。

## beta.24 已有 SaaS 域名全选

- 在隔离的 Chrome 中使用模拟数据验证中英文界面。桌面和 390 像素窄屏各运行 34 项检查，覆盖跳过不可选记录、跨页上限、清空选择、关联方案切换、重新预览和失败重试。
- 公开 API 保持兼容。两种数据库的源码和镜像验收结果见 [beta.24 预发布](https://github.com/Sigusama/cloudflare-saas-panel/releases/tag/v0.1.0-beta.24) 与 [GitHub Actions](https://github.com/Sigusama/cloudflare-saas-panel/actions/workflows/ci.yml)。

## beta.23 单文件部署

- beta.23 的源码和 GHCR 镜像分别运行 SQLite、MySQL 安装及公开 API 验收。对应提交、镜像摘要和结果见 [beta.23 预发布](https://github.com/Sigusama/cloudflare-saas-panel/releases/tag/v0.1.0-beta.23) 与 [GitHub Actions](https://github.com/Sigusama/cloudflare-saas-panel/actions/workflows/ci.yml)。
- 通过 Linux Docker 和 beta.22 公开镜像验证 SQLite、MySQL 两条路径。首次生成 `.env`，重复初始化保留密码，重建容器后配置、应用密钥和安装锁保持一致。两种数据库各通过 387 组 HTTP 契约校验，覆盖全部 21 个公开操作。Cloudflare 使用模拟客户端。
- 使用 beta.22 标签中的旧 Compose 文件分别安装，再切换到单文件配置。SQLite 沿用自定义目录，MySQL 在原 `.env` 补充服务和卷设置后复用两个旧卷。两种安装的数据摘要均保持一致，旧管理员可登录。

## beta.22 可选 SQLite

- 安装向导可选 MySQL 或 SQLite。SQLite 使用 `compose.sqlite.yaml`，Web 和 Worker 共用宿主机数据目录。已有 MySQL 安装可沿用原配置和卷。
- 隔离 Linux Docker 验证了两种数据库的首次安装、Worker 心跳、重启、容器重建及公开 API。SQLite 首次安装、重启和重建分别通过 233、230、230 项 HTTP 检查。MySQL 通过 231、229、229 项对应 HTTP 检查。集成测试还覆盖安装中断后的恢复、数据库类型冲突和 SQLite 文件缺失。各版本的完整结果见 [GitHub Actions](https://github.com/Sigusama/cloudflare-saas-panel/actions/workflows/ci.yml)。
- 两种数据库各通过 387 组实际 HTTP 请求与响应的契约校验，覆盖全部 21 个公开操作。Cloudflare 使用模拟客户端。

## beta.21 Cloudflare 主域名创建

- 管理员可通过 Cloudflare API 添加完整托管 Zone，发现或手填目标账号；创建后展示 NS / pending 状态，可只读刷新生效状态。已有同账号同名 Zone 原样复用，响应丢失查询核对；演示模式不访问云端。
- 本地独立 MySQL / 模拟 Cloudflare 通过 497 项集成、231 / 229 项安装 / 重启 HTTP 检查；22 项界面检查覆盖账号选择、旧响应丢弃、手动填写、NS 展示与幂等键，44 项翻译检查通过。
- 没有使用真实 Cloudflare 账号创建 Zone。新功能的真实验收仍需管理员自有已注册域名和相应权限；源码与发布镜像分别执行完整 Docker / 契约验收，精确提交与镜像摘要见对应 GitHub Release。

## 验证范围

beta.20 已在隔离 Linux Docker 完成「系统设置 → 面板访问地址」验证：管理员读取和保存 URL、CSRF / Key 权限、原地址冲突、配置持久化、HTTP / HTTPS 会话与日志失败回退。465 项集成、218 / 216 / 216 项首次安装 / 重启 / 重建 HTTP、44 项翻译及 387 组公开 API 契约检查通过。中英文页面和原地址保存已完成浏览器验证。真实面板只读展示，访问地址仍保留原值；源码和发布镜像通过同一工作流验收，精确提交的远程结果见 GitHub Actions；匿名拉取与升级结果随 Release 记录。

| 版本与环境 | 已记录的结果 | 范围 |
| --- | --- | --- |
| beta.20 Linux Docker | 465 项集成、218 / 216 / 216 项 HTTP、44 项翻译及 387 组契约检查通过 | 面板地址保存、权限、会话、日志回退及 21 个公开操作 |
| beta.19 Linux Docker | 440 项集成、205 / 203 / 203 项 HTTP、44 项翻译及 387 组契约检查通过 | 21 个公开操作均有成功用例；13 次真实面板只读 API 检查通过 |
| beta.18 Linux Docker | 436 项集成、182 / 180 / 180 项首次安装 / 重启 / 重建 HTTP 检查通过 | 真实 MySQL、模拟 Cloudflare，含账号筛选、多语言与参数校验 |
| beta.17 Linux Docker / GitHub Actions | 413 项集成、169 / 167 / 167 项安装 / 重启 / 重建 HTTP 检查通过 | 隔离 Compose 项目，含数据持久化与 Worker 心跳 |
| beta.16 真实 Cloudflare | 两个独立测试子域名完成新增、编辑、删除、三模式互切、批量操作与 SaaS / TXT 验证 | 仅覆盖指定账号、CNAME 优选目标及 IP / CNAME 回源组合 |

以上为各版本已记录的结果。当前提交的远程检查以 [GitHub Actions](https://github.com/Sigusama/cloudflare-saas-panel/actions/workflows/ci.yml) 为准；模拟集成通过不代表任意真实账号和源站都已验收。

## beta.19 样式、多语言与 OpenAPI

- 修复浏览器翻译字典的未知文本回退，内置对象属性名保持原文；字典使用无原型对象，避免误读继承属性。
- 44 项浏览器翻译检查通过，覆盖中英文、切换记忆、未知文本、HTML 与插值；20 项 PHP 语言检查覆盖 Cookie 优先、语言权重、同权顺序和默认回退。
- 隔离 Linux Docker 通过 440 项集成、205 项首次安装、203 项重启和 203 项重建 HTTP 检查，模拟安装的 Worker 心跳正常。云端操作仅使用模拟客户端。
- 中英文 README 补齐统一导航、截图、功能、接入流程、部署与许可说明；源码与默认安装镜像统一为 beta.19。
- 仅 DNS 改用与关云相同的静态灰云标签，样式预览通过。
- OpenAPI 3.1.1 覆盖 21 个公开操作，新增结构校验及隔离 HTTP 请求 / 响应对照，安装后 `/openapi.json` 可匿名下载。最终 Docker、镜像及 CI 结果随发布记录。

## beta.18 账号来源与主域名选择

- 概览和记录页共用全部账号 / 指定账号筛选、主域名快捷切换；全部账号时按账号分组展示各自主域名，空账号不显示其他账号的域名。
- 切换账号清空批量选择；切换主域名重置记录搜索与分页，前进 / 后退自动对齐来源账号。轮询保留未变化的选项与选择。
- `GET /api/v1/zones` 支持 `account_id` 正整数筛选；省略时读取全部账号，未知或已删除账号返回空列表，错误输入返回 422。停用账号仍显示状态，原有写入权限与归属校验保持有效。
- 新增集成和 HTTP 检查覆盖不同账号的独立主域名、未知 / 停用 / 删除账号与非法参数；HTTP 检查使用独立只读测试 Key，保留原限流行为。
- 已记录浏览器验证：不同账号的主域名选择、账号切换、清空选择、空账号与返回导航；控制台无 error / warn，478px 页面无整体横向溢出。示例见 [账号来源筛选](images/account-source-filter.jpg)，仅含隔离测试数据。
- 无新增数据库迁移；Docker 默认直接拉取 GHCR 版本镜像，源码构建通过独立覆盖配置启用。
- 新增简体中文 / English，包含浏览器偏好、Cookie 记忆、动态错误和用户值保留；16 项 PHP 语言检查及 12 项浏览器翻译检查通过。安装、登录、DNS 编辑弹窗和语言恢复已完成浏览器验证。

<a id="docker"></a>

## Docker 验收

beta.17 在隔离 Linux amd64 环境完成实际 Docker Engine 构建与安装。历史远程验收为 [Actions #42764378119](https://github.com/Sigusama/cloudflare-saas-panel/actions/runs/42764378119)，提交 `5da8656`；后续提交查看各自工作流结果。

| 组件 | 当次实测版本 / 配置 |
| --- | --- |
| 系统 | Alpine Linux 3.24.4，Linux amd64 |
| Docker Engine / Compose | 29.9.3 / 5.6.1 |
| PHP / MySQL | 8.4.27 / 8.4.13 |
| 服务 | Web、MySQL、www-data 身份的 Worker |

验收包括从源码构建镜像与扩展、健康依赖与首次安装、随机映射端口、API、Web / Worker 重启及全部容器重建。普通 `compose down` 后保留两个卷，数据库、管理员、凭据密文、应用密钥、安装锁与设置摘要一致，Worker 心跳恢复。

`tests/docker-state.php` 只读生成私有配置及业务数据摘要，排除正常变化的 Worker 心跳，不输出凭据。测试安装在生成模拟任务前设置 `preview_mode=1`，集成套件驱动自己的模拟 Worker。测试结束只清理本次 Compose 项目、网络和卷。

## 真实 Cloudflare 验证

- beta.16 使用两个独立测试子域名，验证原有 A / CNAME 编辑与精确删除、混合批量开关云、优选转换及回滚、批量删除。
- 两个 SaaS 主机名与证书达到 active，IP / CNAME 独立回源通过 HTTPS 检查。验证期间保留原解析，本轮创建的临时 TXT 按自有 ID 清理，无关 TXT 保留。
- 测试结束移除本轮自有业务 DNS、SaaS 和回源别名；重新读取确认原有 DNS 与主机名保持不变。
- 测试源站显式接受部分 403 / 404 状态，TLS 校验和 Cloudflare 5xx 检查保持开启；该结果不代表所有源站的 TLS / SNI 配置均兼容。

## 复现与限制

具备 Linux Docker Engine、Compose 和 curl 的环境执行：

```sh
sh tests/docker-smoke.sh
```

脚本在一次性项目中覆盖构建、安装、API、重启 / 重建持久化、Worker 与 MySQL 集成检查。不要将测试脚本的卷清理步骤用于日常部署。本地隔离数据库与 HTTP 测试方法见 [贡献指南](../CONTRIBUTING.md)，安装和备份见 [部署说明](DEPLOYMENT.md)。

尚未覆盖全部账号权限、优选 IP 组、源站 TLS / SNI 组合及 ARM 等其他架构。实际部署应使用自己的测试域名确认兼容性；配置保存、任务排队与真实业务接入成功分别显示。

## 后续规划

DNSPod、委托 DCV、多地区测速、自动线路切换、通知与日志长期归档仍为后续范围。当前 Worker 采用互斥的单步骤执行，尚未提供并发调度、自动测速或故障切换。
