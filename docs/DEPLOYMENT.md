# 部署与安装

本文随实现同步维护。当前实际验证范围见[验证状态](IMPLEMENTATION_STATUS.md)。

<a id="local-build"></a>

## 从源码包验证未发布版本

先在解压后的源码目录构建本地镜像。以下命令适用于全新 SQLite 测试安装，使用源码包中的 `compose.yaml` 和独立空数据目录。

```sh
docker build -t cloudflare-saas-panel:0.1.0-beta.69 .
PANEL_IMAGE=cloudflare-saas-panel:0.1.0-beta.69 docker compose up -d --wait --pull never
```

验证升级时先备份，在原部署目录保留 `.env`、数据挂载和 Compose 项目名。将 `PANEL_IMAGE` 更新为上面构建的本地标签，再执行 `docker compose up -d --wait --pull never`。原 MySQL 容器镜像也须在本机。以下下载和拉取命令仅用于 [已发布版本](https://github.com/Sigusama/cloudflare-saas-panel/releases)。

从 beta.58 至 beta.64 升级无需新增数据库迁移。从 beta.57 升级时，SQLite 执行 `004_audit_links.sql`，MySQL 执行 `013_audit_links.sql`。MySQL 账号需能创建表并引用 `audit_logs`（CREATE、REFERENCES）。从 beta.55 升级还需执行 SQLite 003 或 MySQL 012（需要 ALTER 权限）。请使用面板迁移命令或 Docker 的自动迁移，单独导入 SQL 文件会漏掉历史审计关联。首次启动会分批读取旧日志并建立索引，保留原始日志。请等 Web 就绪后再启动 Worker。

Docker 会在 Web 启动时自动迁移。升级前请停止旧 Web 和 Worker，完整备份数据库、storage、原 `.env` 与项目名。替换为新版 compose.yaml 并在原 `.env` 加入 `PANEL_REQUIRE_INSTALLED=1`，这样目录为空、数据库类型错误、缺少安装锁或密钥不匹配时会停止启动。首次安装请保持默认值 0。

旧版因 9207 停在自动回滚时，先核对原记录和当前云端解析，再重试原任务。若发现外部修改，请先同步核对，避免覆盖新记录。升级不会重写旧日志或自动重放已完成的任务。恢复后的任务详情分别列出触发回滚的原因和最近一次回滚失败。

升级保留历史审计、快照和删除凭据。已有入口的目标版本从原保存版本开始。旧任务缺少版本或版本不匹配时，请重新预览并确认。升级前已发生的启停和目标编辑共用旧计数，无法区分时也会要求重新确认。升级后仅停用再启用可恢复原任务。

如果任务提示「SaaS 服务或优选目标已改变，请重新预览」，在「域名管理」重新选择当前记录和优选入口，核对预览后再提交。原生记录已完成本地准备时，使用列表里的纳管记录。未产生云端写入的过期预检任务会在新方案确认后保留为已取消，原错误和历史审计可查。已有云端写入时，先查看任务日志并核对回滚结果，再提交新方案。

原生 DNS 删除中断后，打开「操作日志」，勾选「仅查看错误和中断恢复」或按事件前缀 `dns.recovery` 筛选。点击「查看任务」核对当前状态。恢复时间指 Worker 接手的时间，具体中断原因可结合当时的容器退出状态和数据库日志排查。

手动升级时，先停止旧进程并备份，运行 `php bin/console.php upgrade:check` 核对原安装，再运行 `php bin/console.php migrate` 和 `php bin/console.php check`。Docker 的 Web 启动脚本自动执行迁移。检查会核对每一条迁移记录，缺少文件对应的记录时返回 `migration_required`。如果迁移记录完整却缺少 `entries` 的 `target_version`、`routing_version`、`activation_version` 之一 或 MySQL 的 `idempotency_requests.legacy_ci`，或缺少 `dns_operations` 等任务、回滚和审计所需的表或字段，返回 `schema_mismatch`。此时请核对安装包、数据库与备份版本，保留已有入口版本，避免手动清空迁移表。

原生 DNS 删除后如遇本地失败，打开域名页的待核对任务。确认云端已删除后，Worker 会按原 ID 和同名记录恢复快照与任务状态。达到自动重试上限后可从任务详情手动重试。若原 ID 对应记录仍在且已变化，请先同步全部 DNS 并重新预览。历史审计不受影响。

升级不会自动批量删除旧凭据。曾在 beta.51 解除保护并归档入口的用户，可从「优选目标 → 预览闲置资源」检查「已归档入口的核验凭据」。确认前请核对同一清单中的所有项目。已有历史快照和审计记录保留，旧版产生的误报也不会被改写。

若已在 Cloudflare 手动删除解除纳管的主机名，升级后先同步业务主域名和入口的 DNS，再到「优选目标 → 重新核验云端资源」预览并确认。升级本身不会解除保护。保留原账号的 SaaS 主机名和 DNS 读取权限，以便实际清理时再次核验。

从 beta.44 或更早版本升级时，请先停止旧版 Web 和 Worker，避免新旧版本并行处理同一库。beta.45 起 MySQL 命名锁按数据库隔离。若优选入口和目标分属两个主域名，升级后分别执行「同步全部 DNS」，再重新预览清理。手动同步因快照变化返回 409 时，请等并行任务结束后重新同步。

从 beta.42 升级到 beta.43 无需新增数据库迁移。保留原数据库、挂载目录、应用密钥、安装锁与 `.env`，同时升级 Web 和 Worker。已有 DNS 快照在下次保存时自动获得版本标记。原有审计日志和删除凭据保留。快照失效时，请在对应主域名完成「同步全部 DNS」后重新预览清理。

从 beta.41 升级到 beta.42 无需新增数据库迁移。保留原数据库、安装锁、应用密钥及 `.env`，同时升级 Web 和 Worker。首次加载新版后，可在「导入已有 SaaS」中继续旧批次。新版页面记住当前标签页中的扫描状态，刷新后正在读取的批次自动继续。原标签页已关闭或手动暂停时，进入该页面并点击「继续读取」。

从 beta.40 升级到 beta.41 无需新增数据库迁移。保留 `.env`、数据卷、应用密钥和安装锁，同时更新 Web 与 Worker。重新打开「已有 SaaS」，可继续未完成的批次。旧批次沿用已保存的秒级截止时间，下次发生重试时自动切换为毫秒计时。审计记录会保留。

从 beta.39 升级到 beta.40 无需新增数据库迁移。请同时更新 Web 和 Worker，保留原数据卷、应用密钥、安装锁与 `.env`。如升级前有同步失败的主域名，请先完成一次「同步全部 DNS」，再重新预览历史清理。

从 beta.38 升级到 beta.39 无新增数据库迁移。请同时升级 Web 和 Worker，旧 Worker 仍会执行原来的定时写入逻辑。已排队的旧版复查若含未完成的路由写入，新 Worker 会停止并提示核对。

从 beta.37 升级到 beta.38 时，Docker 会为现有入口增加版本字段，初始值为 1。缺少入口版本的历史删除凭据无法授权归档。保留原有数据卷、安装锁、应用密钥和 `.env`。升级不会自动移除入口。使用公开 API 删除有引用的记录时，先预览并传回每条记录的 `expected_references`，详见 [DNS 删除保护](API.md#dns-删除保护)。请在切换前等已提交的删除任务执行完毕，旧任务缺少 DNS 指纹时会停止删除，需要重新核对。不要混用不同版本的 Web 和 Worker。

升级后可在「Cloudflare 账号 → 清理历史残留」按范围预览并确认。已删除账号清理会移除其失败任务详情，其余范围保留失败任务。旧扫描和已完成任务的详情默认保留最近 30 天。取消、关闭或仅升级均不会触发清理。已确认的清理不可撤销。

如果旧版本删除后无法复用名称，先同步受影响的主域名，再选「闲置入口与回源、失效快照和核验凭据」核对预览。此范围可处理先解除管理、再通过面板删除原生解析遗留的自动回源，以及只被已归档的关云或开云记录选过、从未部署的已删除入口。对于已部署入口，需先删除入口配置并通过面板删除对应的全部 DNS 记录。升级后先同步入口所在主域名，预览并确认即可释放符合条件的旧入口名。整个历史清理过程不调用 Cloudflare，不会删除共享解析。若旧版本已清掉核验所需的任务详情，面板会保留无法确认归属的回源或入口名称。

## Docker 单文件部署

使用支持 Linux amd64 容器的 Docker Engine 和 Compose 2.20.0+。将当前版本的 [compose.yaml](../compose.yaml) 单独保存到一个可写的专用空目录，在该目录中操作。无需下载 `.env.example`、克隆源码或登录 GHCR。此处的单文件命令适用于含 `init` 服务的新版配置。beta.22 发行包里的旧文件请看[迁入说明](#legacy-compose)。

在空目录中下载一次配置文件，再根据数据库类型选择一组启动命令。

```sh
curl -fsSLO https://raw.githubusercontent.com/Sigusama/cloudflare-saas-panel/v0.1.0-beta.69/compose.yaml
```

### 默认使用 SQLite

```sh
docker compose up -d --wait
docker compose logs web
```

第一次启动会拉取 `ghcr.io/sigusama/cloudflare-saas-panel:0.1.0-beta.69`，在 `compose.yaml` 旁生成 `.env`，并创建 `./data`。Web 和 Worker 共用该目录，无需数据库容器。两者应在同一主机上使用本地文件系统。

如需在首次启动前更改端口或目录，可先执行 `docker compose run --rm init sqlite`，编辑生成的 `.env`，再执行上面的启动命令。请使用面板专用数据目录，Web 启动时会调整其中的文件属主。

### 使用内置 MySQL

在新目录中直接执行以下命令。首条命令只需执行一次，Compose 会在下一条命令启动前读取生成的数据库设置。

```sh
docker compose run --rm init mysql
docker compose up -d --wait
docker compose logs web
```

初始化会生成两组独立的随机密码，并在 `.env` 中启用 MySQL 服务。数据库只在容器网络内提供服务。默认的 `mysql_data` 卷保存数据库，`panel_storage` 卷保存应用配置、密钥、安装锁及运行日志。重启和升级时保留这两个卷。

### 完成安装

从 Web 日志中取得一次性安装口令，打开 `http://localhost:8080/install`，填写口令、站点地址和管理员信息。远程安装请使用服务器地址，公开访问请配置 HTTPS。向导已预选相应数据库。MySQL 连接地址是 `db:3306`，使用 `.env` 中的 `MYSQL_DATABASE`、`MYSQL_USER` 和 `MYSQL_PASSWORD`，管理员密码 `MYSQL_ROOT_PASSWORD` 仅用于管理数据库。

安装完成后口令失效，Worker 自动开始处理任务。`docker compose ps -a` 中的 `init` 执行成功后会显示 `Exited (0)`。Web 和 Worker 在安装前也可以通过健康检查。

### 配置和重复启动

启动时已有的 `.env` 会原样保留。`.env.example` 仅作字段参考。首次生成的文件在 Linux 上权限为 `0600`，归部署目录的所有者。请用能读取它的账号执行 Compose，妥善保管备份，避免公开日志或完整的 `docker compose config` 输出。

| 设置 | 用途 |
| --- | --- |
| `PANEL_PORT` | 宿主机 Web 端口，默认为 `8080` |
| `PANEL_IMAGE` | 固定 init、Web 和 Worker 的镜像版本或摘要 |
| `PANEL_DATA_DIR` | SQLite 默认为 `./data`，内置 MySQL 默认为 `panel_storage` 卷 |
| `API_RATE_LIMIT` | 每个 API Key 每分钟的请求上限，默认 60 |
| `COMPOSE_PROFILES` | 默认留空，内置 MySQL 初始化时写入 `mysql` |

修改端口或镜像后执行 `docker compose up -d --wait`。已有部署应恢复原始 `.env` 和存储，重新生成密码不会更新已初始化的 MySQL。不要用初始化命令切换已安装站点的数据库类型。

<a id="legacy-compose"></a>

### 从旧版 Compose 迁入

先保留旧配置，备份数据库与私有目录。使用同一部署目录和 Compose 项目名。原来用过 `-p` 的部署应继续使用相同的 `-p` 参数。将新版 `compose.yaml` 放在原目录中。

- **旧版 SQLite** 沿用原来的 `./data` 或 `PANEL_DATA_DIR`，保留原 `.env`。未设置 `PANEL_IMAGE` 时仍识别 `PANEL_SQLITE_IMAGE`。此前没有 `.env` 时会自动生成。今后直接运行 `docker compose`，省去 `-f compose.sqlite.yaml`。如果曾复制旧版 MySQL 模板，先核对原目录中有 `panel.sqlite3` 并备份配置，再去掉闲置的 `MYSQL_PASSWORD` 和 `MYSQL_ROOT_PASSWORD`，避免被识别为 MySQL 部署。
- **旧版 MySQL** 保留原 `.env` 里的密码、库名和用户名。使用原默认卷时，在该文件中补上下面两行。自定义挂载的部署应沿用原挂载路径。请勿运行新的 MySQL 初始化或删除原卷。

```dotenv
COMPOSE_PROFILES=mysql
PANEL_DATA_DIR=panel_storage
```

将原 `.env` 中的镜像设置更新为 `PANEL_IMAGE=ghcr.io/sigusama/cloudflare-saas-panel:0.1.0-beta.69`。核对后执行 `docker compose pull` 和 `docker compose up -d --wait`，用原账号登录。若出现安装页，请先检查项目名和数据挂载，避免重新安装。旧 MySQL 配置有密码却缺少服务或存储设置时，初始化会停止并给出提示，可用 `docker compose logs init` 查看。

<a id="sqlite-backup"></a>

### SQLite 备份、升级与恢复

`panel.sqlite3` 保存管理员、加密凭据、接入配置、任务和日志。`config.php` 保存解密凭据所需的应用密钥及面板地址，`installed.lock` 标识安装已完成。升级时保留整个数据目录。首次部署用到的 `PANEL_DATA_DIR` 应指向面板专用目录，容器会调整其中的文件属主。

在原部署目录操作。以下示例从正在运行的 Web 容器读取实际挂载路径，适用于默认目录和自定义路径。请使用有权读取数据目录的账号。

```sh
set -eu
web_id=$(docker compose ps -q web)
data_dir=$(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/var/www/panel/storage"}}{{.Source}}{{end}}{{end}}' "$web_id")
test -n "$data_dir"
test -s "$data_dir/panel.sqlite3"
test -s "$data_dir/config.php"
test -f "$data_dir/installed.lock"
umask 077
backup=$(mktemp -d ../panel-backup.XXXXXX)
echo "$backup"
cp compose.yaml "$backup/"
if [ -f .env ]; then cp .env "$backup/"; fi
docker compose stop worker web
tar -C "$data_dir" -czf "$backup/storage.tar.gz" .
tar -tzf "$backup/storage.tar.gz" >/dev/null
```

在原目录的 `.env` 中新增或更新 `PANEL_IMAGE=ghcr.io/sigusama/cloudflare-saas-panel:0.1.0-beta.69`。以后升级时改为目标标签，保留原挂载路径和端口。使用本地构建版的 SQLite 安装也可通过设置这个变量切到发布镜像。

```sh
docker compose pull
docker compose up -d --wait
docker compose ps
docker compose exec -T web php bin/console.php version
```

用原账号登录并检查域名及任务。若重新出现安装页，先检查挂载路径。恢复备份时停止两个服务，将 `storage.tar.gz` 解压到空的专用目录，恢复配套的 Compose 文件和 `.env`，将 `PANEL_DATA_DIR` 指向该目录，使用备份对应的镜像版本启动。已有 MySQL 部署请沿用原数据库和卷。切换 Compose 文件不会将 MySQL 数据转入 SQLite。

## 镜像与源码构建

镜像发布到 [Sigusama 的 GHCR](https://github.com/Sigusama/cloudflare-saas-panel/pkgs/container/cloudflare-saas-panel)，公开版本可匿名拉取。数据库和私有配置保存在 Docker 卷或宿主机挂载目录内。

需要修改源码时，在项目根目录构建，并指定本地镜像名。新安装默认使用 SQLite。

```sh
docker build -t cf-saas-panel:local .
PANEL_IMAGE=cf-saas-panel:local docker compose up -d --wait
```

若要新装内置 MySQL，在首次启动前执行 `PANEL_IMAGE=cf-saas-panel:local docker compose run --rm init mysql`。已有 `.env` 的部署直接更新其中的 `PANEL_IMAGE`，以便后续启动继续使用本地镜像。

源码及 AGPLv3 许可随版本提供，运行版本的源码入口在页脚。当前发行镜像为 Linux amd64，其他架构尚未验收。

## 公开 API 与 OpenAPI

安装后 `/openapi.json` 提供同版本 OpenAPI 3.1.1 规范，可下载导入 Swagger / Postman。在 Web 生成限定权限的 API Key，通过 `Authorization: Bearer <API_KEY>` 调用 `/api/v1`。规范及[API 文档](API.md)说明字段、权限、幂等、分页和异步结果；CF 凭据只由管理员在自己的面板保存。

## 修改面板域名

beta.20 起，在「系统设置 → 面板访问地址」可修改完整 URL，例如 `https://panel.example.com` 或 `http://192.168.1.10:8080`。先将新域名解析、反向代理 / Web 站点与 HTTPS 配好，再保存。保存保留当前页面，可点击「打开填写的地址」自行验证；换域名后使用原管理员账号重新登录。

该设置保存在私有目录的 `config.php`。MySQL 部署通过 `panel_storage` 卷保留修改，SQLite 部署通过宿主机数据目录保留修改。CF 业务解析与 SaaS 回源使用各自的管理页面。

## 界面语言

安装页、登录页及控制台右上角提供简体中文和 English。首次按浏览器 `Accept-Language` 选择支持的语言，否则默认中文；主动选择通过 `panel_locale` Cookie 保存一年。切换会刷新页面，请先保存正在编辑的表单。不会修改数据库配置或 Cloudflare 解析。

## 普通 PHP 环境

需要 PHP 8.3+，扩展 PDO、curl、openssl、mbstring、intl。选择 MySQL 需 `pdo_mysql` 与 MySQL 8.0+，选择 SQLite 需 `pdo_sqlite` 与 SQLite 3.38+。Web 根目录设为 `public/`，允许 PHP 用户写入私有 `storage`；可用 `PANEL_STORAGE` 指定同一主机上 Web 和 Worker 共用的私有目录。

```sh
php bin/console.php install:token
php -S 127.0.0.1:8080 -t public public/router.php
```

访问 `/install`，选择数据库并用一次性口令完成安装。SQLite 会自动创建 `storage/panel.sqlite3`，MySQL 需事先创建空库。PHP 内置服务器只供本地开发；生产环境使用 Apache / Nginx 与相应 PHP 配置。

PHP cURL 必须能验证 Cloudflare 的 HTTPS 证书。Windows 独立 PHP 如出现 cURL 60 / unable to get local issuer certificate，从 [curl 官方 CA 页面](https://curl.se/docs/caextract.html)下载证书包并核对官方 SHA-256，在实际加载的 php.ini 中配置 `curl.cainfo="D:/php/cacert.pem"`，必要时同时设置 `openssl.cafile`，再重启 Web / Worker。路径必须是实际证书文件的绝对路径，见 [PHP curl.cainfo 说明](https://www.php.net/manual/en/curl.configuration.php)。不要通过关闭 TLS 校验解决连接问题。

单独启动后台进程：

```sh
php bin/console.php worker
```

也可以通过 Cron 周期调用 `php bin/console.php worker --once`。必须保证与 Web 使用同一个 storage 配置；只启动 Web 不会自动完成验证和 TXT 清理。

正式服务器应使用 Supervisor、systemd 或容器重启策略维持常驻 Worker。`php bin/console.php health:worker` 可检查心跳，安装后 90 秒没有心跳会失败。

### beta.55 升级检查与 Worker 超时

1. 在原部署目录停止旧 Worker 和 Web，保留数据库、应用密钥、安装锁、挂载和 Compose 项目名。备份后换用新版 Compose。已安装站点在原 `.env` 中设置 `PANEL_REQUIRE_INSTALLED=1`。全新安装保持为 0，完成安装后再启用。
2. 升级时先运行 `php bin/console.php upgrade:check`。Docker Web 入口在严格模式下自动执行。核验失败时恢复匹配的数据库和 storage 备份。不要创建空库或重新生成密钥。只缺安装锁且原配置和库可用时，先核实挂载，临时关闭严格模式，使用安装口令和原数据库参数恢复安装锁，之后重新开启严格模式。原管理员和应用密钥保持不变。
3. 查看 `/health` 的 data.installed、data.status 和 data.version，分别应为 true、ready 和目标版本，再检查 Worker 心跳。未开启严格模式的新安装可返回 install_required。

新版 Compose 默认运行 `php bin/console.php worker:supervise`。Linux 需要允许 proc_open 并提供外部重启策略。每个监督进程只监控自己启动的子进程。连续 `PANEL_WORKER_TIMEOUT` 秒未完成一步轮询时，先终止并等待该进程退出，再记录 `worker.timeout`，以 124 退出，由容器重启策略拉起。默认 600 秒，可设为 120–86400 秒。按最长正常步骤留余量。其他进程不会抢走仍由活进程持有的锁。手动运行普通 `worker` 命令仍为无监督模式。

## 备份与升级

页面页脚、`/health` 与 CLI version 可查询版本。已有 MySQL 安装升级前备份数据库和私有配置，再运行 migrate；beta.38 新增 MySQL `010_entry_target_version.sql` 和 SQLite `002_entry_target_version.sql`。两者仅给入口表增加版本字段，保留历史任务和审计记录。从 beta.13 或更早升级会先应用 008，beta.12 或更早会先应用 007；更旧版本按编号继续补齐。Docker Web 启动时自动迁移。保留原安装锁和应用密钥；早于 beta.7 的会话升级需要重新登录。CSS / JS 带版本参数，部署时同时替换模板与静态资源。

原有 DNS 的编辑、删除和模式切换采用「预览 → 确认提交 → 后台执行」。确认前不改解析，确认后需要 Worker 运行，Docker Compose 已包含该服务；普通安装需保持 `php bin/console.php worker` 运行。看见 queued / waiting 仅表示未完成，任务详情可查看原值、目标、冲突和重试。只读同步、页面轮询和演示 Worker 不会自动执行未提交的方案。

面板 JSON 导出只保存配置及接入计划，排除所有凭据和云端运行状态，不能替代下面的数据库与 storage 备份。跨安装导入前先添加 Cloudflare 账号并同步 Zone，再绑定文件中的账号；确认导入会提交真实接入任务。

格式 5 包含按现有优选配置纳管、未设置新建标准 CNAME 的站点。这类记录应在目标安装先读取和纳管，再导入复用；导入不会虚构标准入口或把原解析切换后重新接入。域名管理载入的其他原有 DNS 不包含在接入计划导出中，完整灾备仍使用数据库和私有配置。

同时备份数据库及 storage 中的应用配置和密钥，不上传公开仓库。丢失加密密钥会导致云端凭据无法解密。升级前备份，使用迁移命令更新数据库，保留安装锁和管理员。

MySQL Docker 升级：先备份数据库和 storage，将 `.env` 的 `PANEL_IMAGE` 更新为 `ghcr.io/sigusama/cloudflare-saas-panel:0.1.0-beta.69`，检查对应版本 Compose 变更后执行：

```sh
docker compose pull
docker compose up -d --wait
docker compose ps
docker compose logs --tail=100 web worker
```

Web 容器在已安装状态下会先运行数据库迁移，再启动 Apache；Worker 等待健康检查通过。普通 PHP 环境在更新文件后执行 `php bin/console.php migrate`，然后重新启动 Worker。迁移保留原管理员和加密密钥，不通过 Web 安装页重装。

已有 HTTPS 反向代理时，安装地址填写实际 HTTPS 站点地址。PHP 与代理之间可以是内部 HTTP；会话安全属性依据安装时保存的站点地址。私有配置不可放到 public 目录中。

## Docker 验收与 CI

```sh
sh tests/docker-smoke.sh
PANEL_SMOKE_DB=sqlite sh tests/docker-smoke.sh
```

需要 Linux Docker 主机及 curl。脚本在隔离 Compose 项目中使用随机 Web 端口，验证构建、首次生成并保留 `.env`、安装、公开 API、Worker 健康、重启和容器重建，并执行所选数据库的集成测试。GitHub Actions 对两种数据库运行相同检查。版本标签 `v<VERSION>` 或手动触发的发布任务还会用发布的 GHCR 镜像重复验收。

测试实际镜像可使用 `PANEL_SMOKE_IMAGE=ghcr.io/sigusama/cloudflare-saas-panel:0.1.0-beta.69 sh tests/docker-smoke.sh`，该模式直接测试已发布镜像。

HTTP 测试显式启用 `TEST_HTTP_ISOLATED=1` 并在生成模拟任务前写入私有 `preview_mode=1`，禁止测试 Worker 使用模拟 Token 调用真实 Cloudflare；Worker 仍更新心跳，演示心跳不获取域名操作锁。这只用于测试库，正常安装不设置该值。脚本完成重启与心跳检查后停止该测试 Worker，再运行自己驱动的模拟云端集成测试；使用同一 MySQL 的集成 / HTTP 套件应顺序执行，避免操作锁竞争。

beta.17 已在隔离 Linux Docker Engine 内通过镜像构建、169 项首次安装、167 项重启、167 项容器重建 HTTP 检查及 413 项集成检查，实测环境与复现方式见[Docker 验收记录](IMPLEMENTATION_STATUS.md#docker)。真实 Cloudflare 联调另行记录在[验证状态](IMPLEMENTATION_STATUS.md)，Docker 测试不连接真实 CF 凭据。

Cloudflare for SaaS、客户 DNS 操作权限和公共入口兼容性在应用内分别检查。仅有可读取 Zone 的 Token 不代表有写 DNS 或管理证书的权限。

## Cloudflare Token 权限与真实联调

在 CF 创建自定义 API Token，完整联调使用以下 **Zone（区域）** 权限：

| 权限 | 级别 | 用途 |
| --- | --- | --- |
| Zone | Read | 同步授权的主域名 / Zone |
| DNS | Edit / Write | 读取和修改 CNAME、A / AAAA、TXT，以及 SaaS Zone 的自动回源记录 |
| SSL and Certificates | Edit / Write | 管理 SaaS Custom Hostnames、证书和 fallback origin |

依据 CF 官方 [Zone 列表权限](https://developers.cloudflare.com/api/resources/zones/methods/list/)、[DNS 写权限](https://developers.cloudflare.com/api/resources/dns/subresources/records/methods/create/) 和 [Custom Hostnames 写权限](https://developers.cloudflare.com/api/resources/custom_hostnames/methods/create/)。以上为使用 API Token 时所需权限。

也可在账号管理选择 Global API Key，填写所属 Cloudflare 账号邮箱与全局密钥。Global Key 继承用户权限，不单独选择上述 Token 权限，实际访问范围取决于该用户在 CF 的权限与已开通功能。客户端使用 X-Auth-Email / X-Auth-Key，密钥与邮箱一起加密保存。参见 CF 官方 [Global API Key](https://developers.cloudflare.com/fundamentals/api/get-started/keys/) 和 [新旧凭据格式](https://developers.cloudflare.com/fundamentals/api/get-started/token-formats/)。

资源选择 Include → Specific zone，仅包含 SaaS 主域名及测试记录所在主域名；两者不同账号时分别添加 Token。仅管理业务域名 DNS 的账号只需 Zone Read 和 DNS Edit；SaaS 账号另需 SSL and Certificates Edit，自动源站 IP 功能还需该账号的 DNS Edit。额外回源或验证记录位于另一 Zone 时，也需包含对应 Zone。

先在 CF 开通 SaaS 并准备可用默认回源，再在面板添加账号、同步域名、自动读取 SaaS接入配置。真实联调使用独立安装和空数据库，不关闭带有模拟凭据 / 任务的 Demo 库的 preview_mode。Token / Global Key 只填入面板，不写入仓库、聊天或截图。

先做只读检查，确认 SaaS 站点、业务测试主域名、源站 IP / 回源预设和独立测试子域名后，再启动对应安装的 Worker。接入验证、临时 TXT 清理、入口 / 模式变更以及移除均记录云端对象归属；不把真实业务记录当作测试对象。验收结果另行记录，不能用模拟测试通过代替。

## 源站 IP 自动回源的条件

记录提供「关云 · 仅 DNS」「开小黄云」「优选」。前两种直接写客户 Zone 的源站 A / AAAA，分别关闭或开启代理；只有优选模式执行下面的 SaaS 回源接入。普通 DNS 记录保存后核对云端 DNS 内容和代理状态，不代表已验证网站 HTTPS 可用。Cloudflare 的代理语义参见[代理状态文档](https://developers.cloudflare.com/dns/proxy-status/)。

填写源站 IP 或 CNAME 时，SaaS Token 还需能编辑 SaaS Zone 的 DNS。面板创建独立的橙云主机名作为 Custom Origin。可填写回源前缀、点「生成」或留空。客户侧 CNAME 指向自定义优选入口，入口再指向优选 CNAME 或 IP 组。

新建优选记录可直接填写独立源站并选择优选目标。没有单独的标准 CNAME 时，面板会先核对已生效的默认回源，再用它作为临时验证目标。请确认该回源已在 Cloudflare 启用代理且状态为 active。参见 [Cloudflare SaaS 初始设置](https://developers.cloudflare.com/cloudflare-for-platforms/cloudflare-for-saas/start/getting-started/)和[实时验证](https://developers.cloudflare.com/cloudflare-for-platforms/cloudflare-for-saas/domain-support/hostname-validation/realtime-validation/)。

切换已有 CNAME 时请保留原记录供面板核对和恢复。确认后后台会在申请主机名前移除冲突的记录，随后写入验证 CNAME。两次写入之间可能短暂中断，建议在低流量时操作。申请失败后检查任务日志和恢复结果。

Cloudflare 的独立回源要求有效的代理主机名。独立回源默认使用该回源主机名作为 SNI，Host 为业务域名；SNI 重写受账号能力限制。因此需核对源站的虚拟主机、证书及 TLS / SNI 配置，不能假定只填 IP 后任意源站都兼容。本项目不会关闭 TLS 验证或自动降低云端 SSL 安全等级；实际业务访问检查通过后才标记接入完成。相关条件见 [Cloudflare 独立回源说明](https://developers.cloudflare.com/cloudflare-for-platforms/cloudflare-for-saas/start/advanced-settings/custom-origin/)。

共享入口也需要其 Zone 的 DNS Edit 权限；如果入口使用第三个账号，在该账号同步 Zone 后选择。移除业务记录保留入口 DNS；在 CF 中手工清理前请核对其他使用者。

## 读取已有 SaaS

Web 添加 / 同步账号后，自动同步所有启用 CF 账号的 Zone 并开始读取；在「导入已有 SaaS」可重新读取或继续未完成批次。此页用于首次接管历史配置，日常在域名管理创建或编辑记录。业务 DNS Zone 可以与 SaaS 服务 Zone 不同，未配置 SaaS 默认回源时会显示「未配置（普通 DNS 不受影响）」，不需要为每个主域名都配置 SaaS。仅用于读取的 Token 可使用 Zone Read、DNS Read、SSL and Certificates Read；现有 DNS Edit / SSL Edit 权限也覆盖相应读取。Token 资源须包含 SaaS、业务 DNS、入口与回源涉及的 Zone。读取成功不代表已验证写权限，后续编辑仍需对应 Edit 权限。

读取和预览只读。确认后，面板重新核对快照并排队，默认由 Worker 执行只读检查。若原证书已过期或 TXT 验证超时，Worker 会自动刷新原 SaaS 主机名的证书验证，按需添加临时 TXT。此时 SaaS 站点需要 SSL and Certificates Edit，验证记录所在 Zone 需要 DNS Edit。主机名、优选解析和回源保持不变。检查通过后仅清理本次创建的 TXT。若替换证书已生效，则跳过刷新。

遇到缺少写权限或验证委托冲突，请先核对账号权限和验证名称，再从域名详情重试任务。定期检查仍为只读。Demo 禁止 Worker 执行。从其他服务器接管现有资源请使用「导入已有 SaaS」。JSON 导入用于创建接入计划，完整灾备请备份数据库和私有配置。

## 恢复 moved 主机名

Cloudflare 可能把主机名标为 `moved`，即便证书仍为 `active`。主机名与证书分别核验。可参考 [Cloudflare 对 moved 的说明](https://developers.cloudflare.com/cloudflare-for-platforms/cloudflare-for-saas/reference/troubleshooting/)。

1. 在域名详情检查最近一次任务及实际 DNS。先确认业务仍应由这个 SaaS 服务接入。外部迁移是有意操作时，请保留新的解析。
2. 管理员点击「预览主机名恢复」。面板只读访问云端，核对账号、Zone、原记录 ID、字段指纹、面板写入凭据、主机名归属、回源和入口，再同步本地状态。预览只对当前会话有效，5 分钟内可确认一次。
3. 若仍是 `moved`，确认后 Worker 再次核验，临时修改同一 CNAME 的目标。流量可能短暂经过标准入口。只发送一次主机名验证请求，之后只读复查。常规等待上限为 8 次或 5 分钟，网络故障、Worker 停机等可能延后实际执行。若验证未通过且凭据仍匹配，面板也会尝试恢复原目标并提示核对。
4. 回切前后核对记录及归属。读回原目标且主机名和证书均激活后，另等 120 秒只读复查。等待期间可重启 Worker，重启不会重置截止时间。复查通过后才继续原任务，最终接入结果仍取决于后续检查。
5. 若重新出现 `moved`，任务暂停，保留当前解析。检查优选目标是否仍接入该 SaaS 区。若外部改动导致确认被拒，查看 `saas.recovery_blocked`，核对当前记录后重新预览。若变更发生在临时切换期间，可能保留临时解析，选择停止恢复会保留云端现状。

若主机名在预览时或确认前已经转为 `pending`、`pending_validation` 或 `active`，面板会保留当前 CNAME，并拒绝原来的临时切换确认。若主机名或证书仍在等待验证，保持 Worker 在线。后台每隔至少 30 秒核验一次，最多 8 次，5 分钟后停止发起新检查。关闭页面或重启 Worker 不会重置计时。若超时或发现外部变化，请核对实际配置，再点「重新核对云端状态」。

主机名和证书都激活后，点击「继续原任务」并确认。如果云端已经恢复但本地仍显示 `moved`，也可在域名详情点击「重试任务」或重试对应 DNS 父任务。只需提交一次。三个入口共用稳定性检查，Worker 首次核验主机名和证书都为 `active` 后至少等待 120 秒，再核对当前解析、归属和云端状态。检查通过后继续原任务。重启和提前轮询都不会缩短等待。

普通重试不会临时切换 CNAME。云端仍为 `moved` 时任务暂停，需要管理员核对后再决定是否预览恢复。若发现外部改动，请检查 `saas.recovery_blocked` 日志和实际 DNS。父子任务均完成后再确认接入结果。

恢复只处理可核验的单条仅 DNS CNAME，不会删除、重建业务记录或重建主机名。请避免并发编辑同一条记录，云端读回与 PATCH 是两个独立请求。外部纳管、同名重建、缺少回执及 IP 组需要人工核对。

## 在隔离环境复测 beta.68 升级

从 beta.68 升级到 beta.69 时，保留原数据库和挂载目录。回源复核沿用原任务上下文，无需新增迁移或重建审计。请让 Web 和 Worker 使用同一版本，升级后刷新浏览器。旧任务缺失的回执、恢复时间保持为空。遇到「回源待核验」时，先在域名详情使用只读重试。若任务仍待处理，按[回源操作说明](API.md#origin-review)核对当前值和目标值，选择重新授权一次写入或放弃本次切换。

在 Linux 测试机的源码目录执行。脚本在临时目录创建独立 Compose 项目，安装 beta.68、填充模拟数据、替换镜像并比较升级前后的数据摘要，结束后清理测试项目和卷。脚本默认读取本地 Git 标签 `v0.1.0-beta.68`，没有该标签时请把 `PANEL_PREVIOUS_COMPOSE` 设为原版 beta.68 的 `compose.yaml` 绝对路径。MySQL 测试需预先拉取 Compose 文件中指定的数据库镜像。

```sh
docker pull ghcr.io/sigusama/cloudflare-saas-panel:0.1.0-beta.68
docker build -t cloudflare-saas-panel:0.1.0-beta.69 .
PANEL_SMOKE_IMAGE=cloudflare-saas-panel:0.1.0-beta.69 PANEL_SMOKE_DB=sqlite sh tests/docker-upgrade.sh
PANEL_SMOKE_IMAGE=cloudflare-saas-panel:0.1.0-beta.69 PANEL_SMOKE_DB=mysql sh tests/docker-upgrade.sh
```

## 通过面板添加 Cloudflare 主域名

「域名管理 → 添加主域名」调用 Cloudflare POST /zones，创建完整托管 Zone。选择已保存凭据及目标 Cloudflare 账号；无法读取账号列表时，在账号概览复制 Account ID 后手动填写。该 ID 与面板的本地账号编号不同。

凭据需保留 Zone Read 用于查询核对，并具备 Cloudflare 接受的 Zone Zone Edit 或 Zone DNS Edit 权限，且资源范围允许创建目标域名；仅授权已有指定 Zone 的 Token 可能无法新增 Zone。详情见 [Create Zone](https://developers.cloudflare.com/api/resources/zones/methods/create/)。创建不包含购买域名、套餐升级或 DNS / SaaS 自动迁移。

面板显示分配的 NS 与 pending 状态。先核对并补齐网站、邮箱等 DNS，再按 [Cloudflare 完整托管说明](https://developers.cloudflare.com/dns/zone-setups/full-setup/setup/) 在注册商修改 NS。之后在记录页「主域名 / NS」刷新至 active；待生效 Zone 仍受现有接入写入限制。
