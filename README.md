<div align="center">

<h1>Cloudflare SaaS 自动接入面板</h1>

<p>自定义主机名 · DNS 解析 · TXT 验证 · 优选入口 · 回源管理</p>

[![Docker 安装验收](https://github.com/Sigusama/cloudflare-saas-panel/actions/workflows/ci.yml/badge.svg?branch=main&style=flat-square)](https://github.com/Sigusama/cloudflare-saas-panel/actions/workflows/ci.yml)
[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4?style=flat-square&logo=php&logoColor=white)](docs/DEPLOYMENT.md)
[![MySQL 8.0+](https://img.shields.io/badge/MySQL-8.0%2B-4479A1?style=flat-square&logo=mysql&logoColor=white)](docs/DEPLOYMENT.md)
[![SQLite 3.38+](https://img.shields.io/badge/SQLite-3.38%2B-003B57?style=flat-square&logo=sqlite&logoColor=white)](docs/DEPLOYMENT.md)
[![License: AGPL-3.0-only](https://img.shields.io/badge/License-AGPL--3.0--only-2f6f54?style=flat-square)](LICENSE)

**简体中文** · [English](README.en.md)

[界面预览](#preview) · [功能概览](#features) · [快速部署](#quick-start) · [升级](#upgrade) · [使用流程](#usage) · [项目文档](#docs) · [许可证](#license)

</div>

基于 PHP 的 Cloudflare for SaaS 域名自动接入面板。集中管理自定义主机名、DNS 解析、TXT 验证、访问入口和回源配置。新安装可选择 MySQL 或 SQLite。

> [!IMPORTANT]
> **[0.1.0-beta.69](CHANGELOG.md)** 回源切换停在「待核验」时，打开域名详情核对云端回源和 SNI。仍是原值时，可选择「重新确认并写入」或「放弃本次变更」。已经是目标值时，使用「只读重试」。放弃会保留原配置、预检创建的回源和全部审计记录。[操作与限制](docs/API.md#origin-review)

<a id="preview"></a>

## 界面预览

按主域名集中管理 DNS 记录，编辑、删除与模式切换均先预览再提交。

![中英文界面与原有 DNS 管理](docs/images/multilingual-dns.jpg)

<details>
<summary>查看更多界面：创建记录、域名总览与已有 SaaS</summary>

#### 原有 DNS 编辑与模式切换

![原有 DNS 的编辑、删除、选择与模式切换，隔离测试数据](docs/images/original-dns-actions.jpg)

#### 账号来源与主域名选择

![全部账号或指定账号的主域名选择，隔离测试数据](docs/images/account-source-filter.jpg)

#### 创建 DNS 记录

![创建 DNS 记录：回源 IP 与优选 IP 组，本地测试数据](docs/images/entry-alias-record.jpg)

#### 主域名与记录总览

![按主域名管理记录，本地 Demo 数据](docs/images/clean-overview.jpg)

#### 读取已有 SaaS

![已有 SaaS 关联结果，本地模拟数据](docs/images/saas-inventory.jpg)

</details>

<a id="features"></a>

## 功能概览

OpenAPI 3.1.1 覆盖全部 21 个公开操作，安装后访问 `/openapi.json`，也可下载[规范文件](public/openapi.json)导入 Swagger / Postman。导入后将服务器地址改为自己的面板地址，在 Authorize 填写面板 API Key。


| 能力 | 说明 |
| --- | --- |
| **主域名创建** | 通过 Cloudflare API 添加 Zone，读取目标账号与分配的 NS，支持重复提交核对及状态刷新。 |
| **DNS 集中管理** | 按主域名加载全部 DNS 类型，支持原有记录编辑、删除和批量操作。 |
| **三种接入模式** | 关云 · 仅 DNS、开小黄云、优选；切换前预览差异，确认后提交任务。 |
| **SaaS 自动接入** | 创建自定义主机名、配置解析与回源、处理 TXT 验证，并清理本轮临时验证记录。 |
| **优选入口与独立回源** | 支持优选 CNAME 或 1 至 10 个 IPv4 / IPv6，每条业务记录可配置回源 IP 或 CNAME。 |
| **已有资源纳管** | 读取已有 SaaS、证书状态与入口链路，预览确认后按现状纳管。 |
| **批量与配置迁移** | 每批最多 50 条记录；支持全部配置或单个主域名的 JSON 导入导出。 |
| **任务与变更追踪** | 后台执行、失败重试、状态诊断、变更快照、回滚与审计日志。 |
| **部署与程序接入** | Docker Compose、Web 安装向导、管理员登录及 API Key 鉴权的公开 API。 |
| **中英文界面** | 安装、登录和控制台支持语言切换；翻译系统标签与错误，保留用户数据原值。 |

<details>
<summary>查看完整功能清单</summary>

- 按主域名载入 Cloudflare 全部 DNS 类型（含 A / AAAA / CNAME / TXT / MX / CAA / SRV 等），原有记录可编辑、删除及批量操作。A / AAAA / CNAME 可切换关云、开小黄云和优选；先预览差异，再确认提交，未提交前保留原解析。
- 域名管理与 DNS 记录页共用账号来源和主域名选择，可查看全部账号或指定账号；全部账号下按账号分组显示各自主域名，搜索只匹配当前范围内的主域名，忽略大小写和首尾空格。切换账号会清空旧记录的批量选择。
- 同一浏览器按面板和登录用户记住账号筛选，只保存账号编号。选择“全部账号”可清除偏好。禁用本地存储时，选择仅在当前页面有效。
- Cloudflare 账号与首次 SaaS 服务设置，SaaS 与 DNS 可使用不同账号。
- 停用账号可以保留本地数据。删除前需要先解除引用并等候 DNS 任务结束。删除会清除该账号已结束的 DNS 任务详情，包括可手动重试的失败任务。其他账号的主域名和 DNS 缓存保留，已选账号被删除时筛选回到“全部账号”。
- 在「Cloudflare 账号 → 清理历史残留」选择范围。默认处理已删除账号。也可单独清理闲置自动回源、从未部署的入口前缀和能核实已删除的 DNS 快照条目，或隐藏无引用的不可用主域名并清除其快照。重新获得授权后同步即可恢复主域名。
- 「仅移除管理」会保留解析和回源。若之后通过面板删除对应的原生 DNS，确认没有同名路由和其他引用后，自动归档闲置回源。仅 DNS 或开云记录曾选过的入口，若从未部署且不再使用，删除入口时会释放名称。之后可用原业务域名、入口名和回源前缀重新创建记录，也可更换源站 IP。
- 已部署的共享入口在删除业务或入口配置后仍保留 DNS。确认不再使用时，先删除入口配置，再到入口所在主域名的 DNS 列表删除对应记录。面板核实所有记录的删除凭据后自动释放前缀，可重新创建同名入口或业务记录。IP 组要核对所有 A 和 AAAA 记录。
- 在「优选目标」查看 CNAME 目标的解析状态。已部署的入口还会比对解析内容和记录 ID，IP 组少一条也会提示。外部域名、未同步、超过 24 小时或归属不明的快照显示待核实。此检查只反映 DNS 记录，HTTPS 可用性请看业务域名的诊断。
- 在「优选目标 → 预览闲置资源」可检查以前删除 DNS 遗留的入口。先同步目标和入口所在的主域名，检查清单里的入口名称、目标和其他闲置资源。只有已确认删除、没有同名地址且无人使用的未部署入口才可清理。同名新建或重新保存的入口不会继承旧凭据。即使目标改回原值，旧凭据也不会重新生效。beta.37 及更早的删除记录缺少版本信息，面板会跳过对应入口。确认不再需要后，可在「优选目标」中手动删除。 同步时若再次读到同名 A、AAAA 或 CNAME，旧清理凭据也会作废。
- 如果看到「DNS 同步未完成」，请到提示的主域名点击「同步全部 DNS」。面板在首次失败后分别等待 1 秒和 2 秒再试，仍失败时会停止。成功后请重新预览清理。其他主域名可独立清理。
- 在访问检查选项中设置每个地址的 HTTPS 超时，范围为 3 至 30 秒，默认 12 秒。切换时若一直没有收到响应，短重试后通常等 20 秒再核对 DNS、回源和 HTTPS。详情中可查看最近 32 次尝试和可用的 CF-Ray。
- 旧版本升级后，先同步入口所在主域名的 DNS，再到「Cloudflare 账号 → 清理历史残留 → 闲置入口与回源、失效快照和核验凭据」预览并确认。外部复用的解析、删除凭据不全、快照待同步、仍有引用或同名新解析时，入口名称继续保留。清理仅影响本地数据，保留审计日志。
- 「旧扫描和已完成任务详情」可保留最近 7、30（默认）或 90 天。保留各主域名的最新有效扫描、失败任务、审计日志、回滚依据和写请求防重凭据。所有范围均只操作本地数据。预览 5 分钟内有效，变更范围或数据后需重新核对。点击「确认清理」才会执行，无法撤销。
- 自动读取已有 SaaS 域名、证书 / 验证状态、回源与 DNS 入口链路；明确项自动填好，推断项待确认，选择预览后纳入管理。
- 「导入已有 SaaS」用于首次接管历史配置；日常直接在域名管理操作。业务主域名不必配置 SaaS 默认回源，缺少时显示未配置，普通 DNS 管理继续可用。
- 读取与关联自动完成，纳管由管理员选择并确认；不自动接管未确认的域名，不改写其原解析。
- 按主域名创建 DNS 记录，默认填写回源 IP，也可手动填写 CNAME 源站。
- 优选目标选择入口主域名、自定义前缀，再填写优选 CNAME 或 1 至 10 个 IP；业务域名统一 CNAME 到此入口。
- 每条记录可切换「关云 · 仅 DNS」「开小黄云」「优选」；前两种直接使用源站 IP / CNAME，优选使用 SaaS 和所选入口。
- 当前主域名下多选记录、全选本页、跨页选择；每批最多 50 条，先预览，再批量切换模式或删除。
- 批量处理逐条校验版本、任务和归属，部分失败不影响其余记录，支持幂等提交及批次审计。
- 全部配置或单个主域名的 JSON 导出，账号绑定、导入预览及事务提交。
- 单个或批量接入域名，自动配置 CNAME / A / AAAA 和 TXT 验证。
- 公共优选域名或自定义 IPv4 / IPv6 入口。
- 多个自定义回源预设，例如 `dns.xxx.com`、`cn.xxx.com`，按域名选择。
- 验证完成后自动删除本轮新建临时 TXT，记录创建、验证和清理日志。
- 后台任务、失败重试、状态诊断、变更快照和手动回滚。
- 配置编辑、停用、引用保护删除；编辑预设不会自动改动已有域名。
- 已接入域名切换入口 / 回源，访问检查失败自动恢复本次变更。
- 自定义检查路径、HTTP 状态和响应关键字，持久化新任务默认值。
- 任务取消、单次变更回滚、按明确模式移除域名管理，日志筛选及分页。
- Docker Compose 部署、Web 安装向导、管理员登录。
- API Key 鉴权的公开 API，支持外部程序接入。

</details>

DNSPod 和其他 DNS 服务商属于后续规划；首版只实现 Cloudflare DNS。入口和真实回源是独立配置，公共优选域名不由本项目提供。

<a id="quick-start"></a>

## 快速部署

以下拉取命令适用于已经发布的版本。若当前标签尚未发布，请用[源码构建方式](docs/DEPLOYMENT.md#local-build)启动。可用版本见 [GitHub Releases](https://github.com/Sigusama/cloudflare-saas-panel/releases)。

使用支持 Linux amd64 容器的 Docker 和 Compose 2.20.0+。已有安装请先看[升级说明](#upgrade)。新安装只需下载 [compose.yaml](https://raw.githubusercontent.com/Sigusama/cloudflare-saas-panel/v0.1.0-beta.69/compose.yaml)，再选下面一种数据库启动。首次运行会拉取公开的 GHCR 镜像并生成 `.env`，已有文件会保留。

```sh
mkdir cloudflare-saas-panel && cd cloudflare-saas-panel
curl -fsSLO https://raw.githubusercontent.com/Sigusama/cloudflare-saas-panel/v0.1.0-beta.69/compose.yaml
```

### SQLite（默认）

```sh
docker compose up -d --wait
docker compose logs web
```

Web 和 Worker 共用本机 `./data`，其中包含数据库、应用密钥和安装配置。无需运行 MySQL。

### MySQL

首次启动前先执行第一条命令，自动启用 MySQL 并生成两个独立的随机密码。以后直接执行 `docker compose up -d --wait`。

```sh
docker compose run --rm init mysql
docker compose up -d --wait
docker compose logs web
```

### 完成安装

从 Web 日志复制一次性口令，打开 `http://localhost:8080/install`，填写站点地址和管理员信息。远程部署请将 `localhost` 换成服务器地址。MySQL 的数据库地址为 `db`，应用密码使用 `.env` 中的 `MYSQL_PASSWORD`。请妥善保存 `.env`，避免公开安装日志。

<a id="upgrade"></a>

## 保留数据升级

从 beta.58 至 beta.65 升级无需新增数据库迁移。从 beta.57 升级会新增审计关联表和索引（SQLite 004，MySQL 013）。历史日志较多时，首次启动可能更久。请等正在执行的任务完成，运行 `docker compose stop worker web`，完整备份后同时升级 Web 与 Worker。保留原项目名、数据挂载和 `.env`。Docker 在 Web 启动时自动迁移。手动安装请依次执行 `php bin/console.php upgrade:check`、`php bin/console.php migrate`、`php bin/console.php check`。权限和旧版本升级方法见[部署说明](docs/DEPLOYMENT.md)。

如果旧任务因 9207 停在自动回滚阶段，升级后在原任务上重试。回滚完成代表已恢复原解析，切换仍未成功。请查看详情中的切换失败原因。

发现旧版 DNS 删除失败时，先打开原任务重试。面板会保留失败审计，按原 ID 核对结果。如果提示原记录仍存在，请同步全部 DNS，核对当前记录后重新预览。升级后先同步优选入口和目标所在主域名的全部 DNS，再重新预览清理。

先备份 `.env`、Compose 文件和数据。保持原目录、项目名和挂载路径。**从旧版双文件部署迁入时**，请先按[部署说明](docs/DEPLOYMENT.md#legacy-compose)处理原配置，特别是 MySQL 的服务和卷设置。

- **SQLite** 先停止 Web 和 Worker，备份整个 `./data` 或自定义的 `PANEL_DATA_DIR`。[备份与恢复](docs/DEPLOYMENT.md#sqlite-backup)
- **MySQL** 备份 `mysql_data` 中的数据库及 `panel_storage` 中的私有配置，保留原密码。请勿执行 `docker compose down -v`。

使用新版 `compose.yaml`，在原 `.env` 设置 `PANEL_IMAGE=ghcr.io/sigusama/cloudflare-saas-panel:0.1.0-beta.69` 和 `PANEL_REQUIRE_INSTALLED=1`。后者只用于已安装实例，防止升级时误挂载空目录。

```sh
docker compose pull
docker compose up -d --wait
docker compose ps
```

用原管理员账号登录。若出现安装页，先核对挂载路径和项目名。切换数据库类型不会迁移数据。

<a id="source-build"></a>

<details>
<summary>从源码构建修改版</summary>

在项目根目录执行以下命令，首次运行默认使用 SQLite。

```sh
docker build -t cf-saas-panel:local .
PANEL_IMAGE=cf-saas-panel:local docker compose up -d --wait
docker compose logs web
```

已有 `.env` 时请将其中的 `PANEL_IMAGE` 也改为本地镜像名。[更多部署选项](docs/DEPLOYMENT.md)

</details>

普通服务器使用 PHP 8.3+，MySQL 需 8.0+ 与 `pdo_mysql`，SQLite 需 3.38+ 与 `pdo_sqlite`。Web 根目录设为 `public/`，并单独启动 PHP CLI Worker。应用无需 Redis 或 Node.js 运行服务。

安装命令、环境变量与运行状态以[部署说明](docs/DEPLOYMENT.md)为准。发布前请核对[验证状态](docs/IMPLEMENTATION_STATUS.md)中的测试结果。

<a id="usage"></a>

## 使用流程

后台「系统设置 → 面板访问地址」可修改面板自身的完整 URL（支持 HTTP / HTTPS 和自定义端口）。先配置新域名解析、Web 服务及 HTTPS；保存保留当前页面，换域名后从新地址重新登录。面板地址设置与业务域名的 SaaS 接入相互独立。


安装、登录和控制台右上角均可切换 **简体中文 / English**，浏览器记住所选语言；首次访问按浏览器支持的语言选择。域名、账号名、DNS 内容及原始诊断数据保留原值。

### 添加主域名

在「域名管理」概览点击「添加主域名」，选择已保存的 Cloudflare 凭据与目标账号，填写已注册的域名。面板通过 Cloudflare API 创建完整托管 Zone，显示分配的 NS 和待生效状态；同账号已有域名会复用，不改写其 DNS。账号列表无法读取时可手动填写 Cloudflare Account ID。

先在 Cloudflare 核对网站、邮箱等 DNS，再到注册商修改 NS。可在域名记录页「主域名 / NS」刷新状态；NS 生效后才能提交面板接入记录。凭据需有创建目标 Zone 的权限，仅授权已有指定 Zone 的 Token 可能无法创建新域名。面板不购买域名、不替换注册商设置。

### 首次绑定 Cloudflare 服务

在「账号管理 → Cloudflare 账号 → SaaS 服务设置」首次绑定负责证书与验证的 CF 站点。面板从 CF 读取已有默认回源与标准 CNAME；唯一时自动填好，多个时选择一次。DNSPod 为后续规划，当前只支持 CF。历史回源预设保留在服务设置中。

API Token 需具备 Zone Read、DNS Edit，SaaS 账号另需 SSL and Certificates Edit，并将授权范围限定为需要的 Zone。也支持邮箱 + Global API Key。凭据加密保存，不包含在配置导出、公开源码或镜像中；具体权限与回源要求见[部署说明](docs/DEPLOYMENT.md)。

### 创建业务记录

日常只使用「优选目标」和「域名管理」：

1. 在「优选目标」选择已同步的主域名（如 `aaa.com`），填写入口前缀（如 `cn`），再填一个优选 CNAME，或一组优选 IP。一行一个 IP，最多 10 个，支持混合 IPv4 / IPv6。
2. 保存后得到 `cn.aaa.com`，可设为默认目标。在「域名管理」创建业务记录，填记录名、回源 IP，再选择这个优选目标。回源也可手动切换为 CNAME。
3. 后台任务首次使用入口时自动配置入口 DNS，完成 SaaS / TXT 验证，再应用业务 CNAME。保存配置只保存本地计划，界面区分待创建与已配置。

```text
业务域名 dns.xxx.com
  CNAME → 自定义入口 cn.aaa.com
             CNAME → 别人的优选域名
             或 A / AAAA → 自己的多个优选 IP
  经 Cloudflare → 该业务记录填写的回源 IP / CNAME
```

`aaa.com` 从当前已授权 Zone 中选择，`cn` 可以自定义。多个业务域名可共用一个入口，业务侧始终是一条 CNAME；多个 IP 发布在入口下。当前不自动测速或故障切换。

<details>
<summary>入口、独立回源与兼容性说明</summary>

共享入口被记录引用或开始部署后，主域名、前缀和目标受保护。需要换目标时，新建入口并在业务记录中切换，使用已有验证及回滚流程。移除业务记录或本地入口配置均保留共享入口 DNS，避免影响其他使用者；需要彻底清理时由管理员在 CF 核对后处理。历史未绑定入口域名的配置继续沿用原有直接目标规则，升级不自动改写已有 DNS。

回源 IP 和手动 CNAME 都由面板在 SaaS Zone 创建独立橙云别名，绑定到该条业务记录；修改不会改动其他记录的源站。关云 / 开小黄云则直接写回源 IP 或 CNAME，不调用 SaaS 接入流程。

新建记录时直接选「优选」，填写源站 IP 或 CNAME，再选优选目标。可在「回源前缀」填 `web01`，例如生成 `web01.example.com`，也可点「生成」或留空。后缀取自 SaaS 站点。批量切换会为各记录分别确定回源名称。

如果没有专用标准 CNAME，面板核对已生效的默认回源后，可用它进行接入验证。已有正常运行的 SaaS 仍可按现状纳管，保留原解析。公共优选域名和自定义 IP 需验证实际兼容性。

从关云或开小黄云切到优选时，无需手动删除原 CNAME。预览不会修改 DNS。确认后，如果申请 SaaS 主机名需要替换冲突的 CNAME，后台会先保存并移除这条记录，申请后立即写入验证解析。期间可能短暂中断。申请失败会尝试恢复原记录，发现外部改动时停止覆盖并记录原因。

例如填写 `aaa.aaa.com → 源站 IP`，客户 DNS 实际为 `aaa.aaa.com CNAME cn.aaa.com`，入口再指向所选优选域名或 IP 组，面板在 SaaS Zone 创建独立的橙云回源记录并绑定该源站 IP。使用独立回源前，核对源站 TLS / SNI 的配置条件，见[部署说明](docs/DEPLOYMENT.md)。

</details>

<details>
<summary>导入导出、批量删除与变更回滚</summary>

导出文件包含配置与接入计划，不包含 Cloudflare Token、密码、API Key、应用密钥或运行中的云端资源 ID。跨服务器导入前需添加账号、同步 Zone，再绑定文件中的账号。单主域名导出只包含记录依赖，不携带全局默认配置。完整灾备仍需备份数据库与私有数据目录。

单条或批量删除 A / AAAA / CNAME 时，先查看每条记录下的引用。比如一个未部署的优选入口把 `edge.example.com` 设为目标，删除这个域名的 A 记录时会提示入口名称和「未部署」。请先改好引用，或确认能接受影响后勾选提醒。受保护的记录始终跳过。面板仅检查本地配置和当前主域名的 DNS 快照，建议先同步 DNS。

若要一并移除配置，在删除预览里逐个勾选「同时移除未使用的优选入口」，再核对引用并确认。重新预览会清空勾选。默认保留所有入口。后台在成功删除并读回核实后才归档勾选项。如果仍有同名地址、删除失败、目标被改动或入口变为默认项，配置会保留。已部署、停用、被业务或任务引用的入口不参与自动移除。

批量删除默认删除当前匹配的 A / AAAA / CNAME 接入解析，不恢复旧解析，并清理面板创建的 SaaS 主机名和自有验证记录；无关 TXT / MX、复用的云端主机名及历史记录保留。也可以在确认窗口选择恢复原 DNS 或仅移除面板管理。显示「已排队」表示提交后台任务，云端结果见记录详情。

域名保存独立生效快照。编辑入口或回源预设后，在域名详情提交“切换入口与回源”才应用新值。失败恢复和手动回滚只处理对应变更；发现执行期间的外部修改时停止覆盖并记录原因。

</details>

### 接入失败时怎么处理

在域名详情点 **查看日志**，每页显示 30 条。可从下拉框选择最近 30 个任务，点击日志里的任务号，或选 **输入任务编号…** 查询更早的任务。勾选 **仅查看错误** 可查看任务失败、DNS 操作失败及切换失败后自动恢复的记录。翻页时新日志不会改变当前顺序，点 **刷新** 返回第一页查看最新记录。

HTTPS 检查未收到响应时，记录详情会显示最近失败的原因、cURL 错误码和用时。临时连接故障每轮最多额外探测一次，恢复后仍保留该任务的最近失败信息。证书不可信、状态码或关键字不符合预期时不会追加这次探测。

打开记录详情，先看失败阶段和最近日志。首次失败显示“失败次数 1、自动重试 0 / 8”。已排队的重试显示“等待重试”，执行时才计入次数。验证轮询单独统计。排查权限、DNS 冲突或证书问题后点 **重试任务**。临时错误最多自动重试 8 次，验证最长等待 30 分钟。手动重试会重新计时，连续重试需间隔 10 秒。需要反馈问题时可点 **复制脱敏诊断**，复制内容不含域名、IP、密钥和原始错误信息。

- **撤销并清理** 会恢复本次接入前的解析，并清理本次创建且可确认归属的临时 TXT、SaaS 主机名和专属回源。保留本地记录，主机名和证书显示“未接入”，重新接入后从待验证开始。
- **删除记录** 对失败的新建或首次纳管先执行相同清理，成功后再移除本地记录。清理失败时保留详情，可核对后重试。已撤销的记录只做本地移除。
- 正常接入的记录仍按原删除方式处理。切换失败且已自动恢复时，原配置继续生效，需手动重试切换。

### 接管已有 SaaS

1. 添加账号并同步，面板会自动读取全部已启用 CF 账号；也可进入「账号管理 → 已有 SaaS → 重新读取全部」。Web 开始前先同步各账号的授权 Zone，关联时允许业务 DNS、SaaS 和入口使用不同账号。
2. 表格展示业务域名、CF 主机名 / 证书状态、CNAME 链路和真实回源。唯一标准 CNAME、显式回源、已知入口自动填好；第三方优选用途、多个账号或服务入口标为「待确认」。CF 没有优选标志，读取解析不代表测速通过。
3. 点击「全选本页」勾选本页可纳管的域名，自动跳过已纳管和不可选项。可跨页选择，每批最多 20 条。更换搜索条件会清空选择。
4. 在「核对并纳入管理」中检查每条解析的用途，再点「全选优选确认项」。遇到多个 DNS 关联方案时需手动选择。全选不会提交，修改勾选后需重新检查计划。
5. 点击「检查纳管计划」，核对通过的条目后再点「确认纳入管理」。预览回滚本地写入，确认时重新读取云端配置。部分失败时可重试，已成功项会跳过。
6. 纳管保留原 SaaS 主机名、优选解析和回源。一般只做只读检查。若显示「证书已过期」或「TXT 验证超时」，确认后后台会自动重试验证，按需添加临时 TXT。若替换证书已生效，跳过重试。
7. 主机名、证书、解析、回源和 HTTPS 检查通过后才显示接入完成。后台只清理本轮创建的临时 TXT。旧版本导入时卡在这两种状态的记录，可在域名详情点「重试证书验证」，无需删除或重新导入。

读取按页推进，可暂停及恢复；权限不足、分页失败、循环或不支持的记录会显示原因。读取范围以 Token 授权为准，外部 DNS 作为链路边界。泛域名、开启代理的业务解析、缺少可核验回源等条目当前只读展示，不能强行纳管。多地址源站保留完整预设，不自动挑选一个 IP。

导入导出仍表示可移植的配置与接入计划，不保存纳管运行基线和资源归属。跨服务器接管已有资源时，使用本页读取和纳管；完整灾备需备份数据库及应用密钥。

### 在 Cloudflare 删除 SaaS 后解除入口保护

1. 同步业务域名和入口所在主域名的 DNS。完整读取「已有 SaaS 域名」后，面板会提示本次未找到的历史主机名。也可以直接打开「优选目标 → 重新核验云端资源」。
2. 选择已解除纳管的域名，点击「核验并预览」。核对原 SaaS 站点、主机名 ID、业务域名和优选目标。预览有效期为 5 分钟。
3. 点击「确认解除保护」。面板再次只读查询 Cloudflare。发现同名重建、原解析仍在、权限不足或查询超时，都会保留保护。
4. 如需删除本地入口，再单独删除或使用「预览闲置资源」。清理仍需匹配入口版本和 DNS 删除凭据。涉及已解除保护的引用时，提交前会再次核验云端，删除 DNS 时不会自动联动移除这个入口。

### 清理旧版留下的核验凭据

如果曾在 beta.51 解除云端保护并删除入口，打开「优选目标 → 预览闲置资源」。核对标为「已归档入口的核验凭据」的域名和编号，也请检查同一预览中的其他资源。确认会处理清单中的全部可清理项。取消不会更改数据。

仍有其他入口或别名依赖的凭据会保留。核验凭据的清理只影响本地数据，不修改 Cloudflare，不会重写历史快照或旧审计日志。

<a id="docs"></a>

### SaaS 主机名显示 moved 时怎么办

看到「切换待处理」时，本次切换已暂停。请先在详情中核对主机名、当前解析和失败原因。证书可能仍然有效，面板会单独显示证书状态。重新提交后，域名显示「配置切换中」，确认完成后对应变更才显示「已生效」。

如果已在 Cloudflare 恢复接入，面板仍显示 `moved`，可在域名详情点击「重试任务」，也可重试对应的 DNS 父任务。只需提交一次。Worker 会保留当前 CNAME，核对云端的主机名、证书和解析。主机名和证书均为 `active` 后开始计时，至少 120 秒后再检查一次。期间重启 Worker 不会重新计时。

打开域名详情，核对当前解析和回源，点击「预览主机名恢复」。面板会显示业务名称、原目标和临时标准入口。确认后访问流量可能短暂经过标准入口。定时复查或普通重试不会授权这次临时切换。

如果预览后主机名已变成 `pending` 或 `active`，旧确认会失效。面板同步核验后的状态，保持当前 CNAME。等待验证时，Worker 每隔至少 30 秒只读复查一次，最多 8 次，5 分钟后停止发起新检查。关闭页面不影响复查。达到上限时可点「重新核对云端状态」。主机名和证书均为 `active` 后，点「继续原任务」并确认，面板再等 120 秒核验稳定性，随后继续原任务。

回到原目标后，面板会等 120 秒再只读核验。此时即使主机名和证书均显示正常，也要等任务完成。若再次出现 `moved`，请先检查优选目标是否仍指向正确的接入区。若预览后修改了解析，确认会被拦截，可在「仅看错误」中查找 `saas.recovery_blocked`。

仅支持面板创建并能核实归属的 SaaS 主机名和单条仅 DNS CNAME。外部纳管、复用资源、IP 组和证据不全的记录请先在 Cloudflare 核对。验证过程中发现外部改动会停止写入，解析可能仍指向临时入口。请检查实际目标和任务日志再处理。详见[恢复说明](docs/DEPLOYMENT.md#恢复-moved-主机名)。

## 项目文档

| 文档 | 内容 |
| --- | --- |
| [技术方案](docs/TECHNICAL_DESIGN.md) | 源码目录、服务职责、数据与任务设计 |
| [部署说明](docs/DEPLOYMENT.md) | Docker 和普通 PHP 环境安装 |
| [公开 API](docs/API.md) / [OpenAPI 规范](public/openapi.json) | 鉴权、权限、接口约定与调用示例 |
| [验证状态](docs/IMPLEMENTATION_STATUS.md) | 当前版本、Docker / 真实 CF 验收与后续规划 |
| [版本记录](CHANGELOG.md) | 版本号和新增功能 |
| [参与开发](CONTRIBUTING.md) | 本地测试、提交要求、源码打包与版本发布 |
| [安全反馈](SECURITY.md) | 私密报告和敏感信息处理 |

## 验证与开发

本地集成测试见[贡献指南](CONTRIBUTING.md)。具备 Docker Engine、Compose 和 curl 的 Linux 环境可执行 `sh tests/docker-smoke.sh`，验证安装、API、重启 / 容器重建持久化和 Worker；GitHub Actions 使用同一脚本并支持手动运行。已完成隔离 Linux Docker 实测，环境与检查结果见[Docker 验收记录](docs/IMPLEMENTATION_STATUS.md#docker)，每次提交的实际 CI 状态见 [GitHub Actions](https://github.com/Sigusama/cloudflare-saas-panel/actions/workflows/ci.yml)。

用 `PANEL_SMOKE_DB=sqlite sh tests/docker-smoke.sh` 验证 SQLite 安装和持久化。Docker 验收结果见[验证状态](docs/IMPLEMENTATION_STATUS.md)。按[整页回归说明](CONTRIBUTING.md#浏览器整页回归)运行 `node tests/browser-init.js`。可执行 `node tests/i18n.js` 单独检查浏览器翻译、语言切换和未知文本回退。测试发布镜像时，任选一种数据库并设置 `PANEL_SMOKE_IMAGE=ghcr.io/sigusama/cloudflare-saas-panel:0.1.0-beta.69`。

<details>
<summary>查看当前版本的功能与验收记录</summary>

当前支持主域名分组、全部账号 / 指定账号筛选、主域名直接切换、源站 IP 自动回源、导入导出、三种 DNS 模式，以及记录多选、批量切换和批量删除。账号可用 API Token 或邮箱 + Global API Key 接入，凭据加密保存。beta.18 Linux Docker 通过 436 项 MySQL / 模拟 CF 集成和 182 / 180 / 180 项安装、重启及容器重建 HTTP 检查，含多语言。beta.17 已通过实际 Docker 与远程 CI；另以两个全新测试子域名验证真实 CF 新增、编辑、删除、模式互切、批量操作和 SaaS / TXT 验证，清理后原有记录保持不变。详见[验证状态](docs/IMPLEMENTATION_STATUS.md)。

</details>

<a id="license"></a>

## 许可证与署名

这是独立项目，与 Cloudflare 官方无隶属或背书关系。仓库不包含可用 API Token、公共优选入口或生产配置。请勿将真实凭据提交到代码、Issue 或截图。

Copyright © 2026 [Sigusama](https://github.com/Sigusama) and contributors。

本项目源码、文档及原创视觉资源采用 **GNU Affero General Public License v3.0 only（SPDX: AGPL-3.0-only）**，全文见 [LICENSE](LICENSE)，署名信息见 [NOTICE](NOTICE)。保留版权和许可声明；分发与修改遵守 AGPLv3 的源码和相同许可要求。修改后通过网络提供服务时，应向远程用户提供对应版本源码的获取方式。

发布或部署时请提供当前运行版本的完整对应源码及构建 / 安装说明，源码获取入口应方便用户发现。外部运行时、容器镜像及商标遵循其各自许可或权利规则。本软件不提供担保，具体权利义务以 LICENSE 为准。
