# 参与开发

先阅读 [README](README.md) 和 [技术方案](docs/TECHNICAL_DESIGN.md)。接口约定见 [API 文档](docs/API.md)，提交功能时同步更新 [验证状态](docs/IMPLEMENTATION_STATUS.md)。

## 本地环境

PHP 8.3+，启用 PDO、curl、openssl、mbstring 和 intl。数据库使用 MySQL 8.0+ 与 `pdo_mysql`，或 SQLite 3.38+ 与 `pdo_sqlite`。项目运行不依赖 Composer 安装包或前端打包。

Web 根目录使用 public，私有运行文件位于 storage。开发工具、临时数据库和测试输出放入 work，均不提交仓库。

## 测试

### 浏览器整页回归

准备 Node.js 20+、Chrome 或 Chromium，以及启用 `pdo_sqlite` 的上述 PHP 环境。在项目根目录运行以下命令。Playwright 只用于测试。

```sh
npm install --no-save --no-package-lock --ignore-scripts --no-audit --no-fund playwright-core@1.66.1
node tests/browser-init.js
```

可用 `TEST_PHP` 和 `CHROME_BIN` 指定可执行文件路径。脚本在本机随机端口启动 PHP，默认使用临时 SQLite、模拟账号和已有 DNS 快照。它会登录面板并执行完整脚本，检查空安装、无 SaaS 配置、单配置及多配置的初始化，模拟慢响应和请求失败，验证中英文桌面与窄屏页面。测试期间不启动 Worker，禁止 PHP 发出 Cloudflare 请求，结束后清理临时目录。

如需在 MySQL 上运行相同的浏览器测试，请使用独立的本机测试实例，锁等待时间 `innodb_lock_wait_timeout` 不超过 8 秒。设置 `TEST_BROWSER_MYSQL_PREFIX`（如 `qa45`）及 `TEST_DB_PORT`、`TEST_DB_USER`、`TEST_DB_PASSWORD`，提前创建六个空库，分别以 `_moved_test`、`_inventory_test`、`_empty_test`、`_zones_test`、`_single_test`、`_multiple_test` 结尾。脚本只连接 127.0.0.1，拒绝已有表的库，结束后不会自行删除 MySQL 库。

`tests/run.php` 会启动独立的 PHP CLI 进程制造真实锁竞争，需启用 `proc_open`。测试通过进程管道控制锁的获取和释放，核对超时后的入口保护、扫描进度及审计次数。MySQL 可另设 `TEST_DB_PEER_NAME`，指定同实例下另一个以 `_test` 结尾的测试库，校验不同库的命名锁相互独立。

多配置场景还使用三个模拟账号，分别拥有两个、一个和零个主域名。其中一个账号名称包含另一个账号的域名关键词。测试会暂停主域名列表响应，检查返回时的下拉框、卡片和批量选择，再放行请求核对刷新结果。

筛选记忆测试使用临时 Chrome 用户目录，真实关闭并重启浏览器。它用两个模拟管理员验证各自的选择，并在一次性 SQLite 站点中测试取消删除、确认删除、清理统计、编辑表单清空和筛选回退。脚本还检查无效偏好和浏览器禁用本地存储的情况。

`tests/browser-inventory.js` 随整页回归执行。它在独立 SQLite 站点制造重复 DNS ID，实际停止并重启临时 PHP 服务，模拟提交后丢失响应，核对原批次、倒计时和审计记录。浏览器受控时钟还会验证重连上限、取消等待和权限错误。

清理预览的 `multiple` 场景仅在临时 SQLite 连接上控制时间。旧快照、删除凭据和新快照分别在相邻三秒产生。回归先验证旧快照不能授权清理，再直接检查预览接口的候选 ID、令牌和确认按钮。不要用延长等待或放宽删除凭据校验来处理此类失败。

`tests/dns-concurrency.php` 随 `tests/run.php` 执行。用两个模拟账号分别承载入口和目标，通过不同数据库连接执行 DNS 读取与 Worker 删除。测试在返回旧响应和写入快照两个位置安排并发，核对已占用的入口不会进入清理候选，并检查清理暂停、删除凭据、审计和旧预览确认。SQLite 还需验证提交期间的写锁。请分别使用 MySQL 与 SQLite 的独立空库运行。

`tests/browser-moved.js` 在独立的 `moved` 站点核对列表、首页计数、详情、变更历史和真实的重试提交。打开详情等待复查的用例只替换第一次详情响应，其余状态和审计均通过本机 PHP 接口查询。

`tests/browser-logs.js` 随整页测试运行。在 `multiple` 站点验证 65 条日志、超过 30 个任务、同一任务的多页错误、没有任务编号的 DNS 错误、空结果、重试与切换域名。慢响应测试在浏览器已读取响应后暂停旧请求，确保更换筛选后不会被覆盖。

`tests/browser-updates.js` 在临时 `moved` 站点调用 `tests/browser-log-writer.php` 生成日志。在第一条域名上检查自动刷新、提示条数、点击加载、独立分页、加载失败重试与过期响应。在第二条域名上检查普通诊断任务暂停、继续和重试，验证原列表为空、筛选后没有新错误以及阅读第 2 页时的状态更新。写入脚本仅接受浏览器测试的临时目录与模拟站点。

`tests/audit-pages.php` 随 PHP 集成测试运行，使用另一数据库连接追加事件，核对同一秒写入的日志可无遗漏、无重复地翻页。`tests/http-api-review.php` 检查公开接口的组合筛选、增量计数、只读密钥权限、日志脱敏及无效参数。

`tests/legacy-dns.php` 覆盖旧版 DNS 快照缺少字段、挂起的变更、跨账号与 Zone 隔离、同名替换保护、无 Zone 入口和审计保留。测试与清理预览都不得回填或更改旧快照。

PHP 集成、HTTP、浏览器建库及锁竞争子进程均加载 `tests/strict-diagnostics.php`。出现未预期的 PHP 警告、通知或弃用提示会让测试进程返回非零状态。建议用 PHP 8.5 开启 `E_ALL` 执行双数据库回归，并用 PHP 8.3 和 8.4 检查 SQLite 时钟。Windows 子进程会自行探测是否需要加载 `pdo_sqlite`。

### 数据库与 HTTP

设置 `PANEL_TEST_MOVED_CLOCK=1` 后运行 `tests/run.php` 可追加约两分钟的真实计时回归。测试同时运行五条模拟任务，反复创建 Worker，在第 60 秒让普通重试和 DNS 父任务重试各有一个主机名再次变成 `moved`，按两次实际读取的时间差验证最短 120 秒间隔。默认回归通过推进隔离任务的截止时间覆盖相同状态转换。

在同一个 MySQL 实例上，请依次运行 PHP 集成测试和 HTTP 测试。即使库名不同，两个进程也会竞争实例级命名锁 `cf_panel_worker`，并行运行时管理接口可能返回 `409 operation_busy`。需要并行时可使用独立的 MySQL 实例。

历史清理回归使用 `tests/account-history.php` 模拟旧版软删除、同名账号、混合读取批次、CNAME 间接依赖、历史外键和故障回滚。`tests/http-zone-accounts.php` 检查会话、CSRF、过期预览和重复确认。Chrome 回归覆盖中英文、窄屏、取消、确认及清理后再次预览。测试只能使用一次性站点和模拟数据。

账号删除回归位于 `tests/account-cleanup.php`，由 `tests/run.php` 调用。两个数据库均使用模拟账号，测试期间一旦尝试创建 Cloudflare 客户端就会失败。HTTP 用例通过管理员接口删除独立的账号，检查公开 API Key 无权删除账号及其他账号的数据保持不变。

`tests/run.php` 使用真实数据库和模拟 Cloudflare 客户端。用 `TEST_DB_DRIVER=sqlite php tests/run.php` 可直接运行 SQLite 集成测试。测试 MySQL 时先创建专用空数据库，名称须以 `_test` 结尾：

```sh
export TEST_DB_HOST=127.0.0.1
export TEST_DB_PORT=3306
export TEST_DB_NAME=cf_panel_test
export TEST_DB_USER=your_test_user
export TEST_DB_PASSWORD=your_test_password
php tests/run.php
```

PowerShell 使用 `$env:TEST_DB_NAME='cf_panel_test'` 等形式设置相同变量。测试不会删除已有表，重复运行请另建空测试库。每次安装测试的私有配置写入 work/test-storage-*。

集成测试会在刚安装的空表上模拟旧版缺失入口版本字段，再执行迁移。MySQL 默认将两个空表调整为不同排序规则，覆盖旧版跨表查询。另建空库并设置 `TEST_MYSQL_UNIFORM=1` 可验证默认排序规则。删除恢复测试会主动制造一次本地事务失败，并把预期诊断写入测试专用目录。

`tests/worker-recovery.php` 通过 `tests/dns-timeout.php` 随整套测试运行。需要 PHP 允许 `proc_terminate` 终止测试创建的子进程。子进程只使用模拟 Cloudflare，SQLite 使用连接级临时触发器定位提交前的中断点。回归测试同时检查第二次中断、并发抢占、审计事务回滚和重试计数隔离。

`tests/http.php` 只用于一次性的隔离安装。它会创建配置、任务、日志和 API Key，不能对日常 Demo 或生产库运行。脚本要求显式设置 `TEST_HTTP_ISOLATED=1`，数据库名以 `_test` 或 `_preview` 结尾；已安装站点的 URL 必须与 `TEST_HTTP_URL` 一致。测试前会在私有 settings 写入 `preview_mode=1`，阻止 Worker 执行模拟凭据产生的任务，同时保留健康心跳。

先建立专用空数据库，再在两个终端使用相同的 `PANEL_STORAGE` 启动 Web 和测试；示例：

```sh
mkdir -p work/http-test/storage
export PANEL_STORAGE="$PWD/work/http-test/storage"
# 终端一（同一项目目录）：
php -S 127.0.0.1:18081 -t public public/router.php
# 终端二，设置相同的 PANEL_STORAGE 后：
export PANEL_TEST_WORK="$PWD/work/http-test"
export TEST_HTTP_ISOLATED=1
export TEST_HTTP_URL=http://127.0.0.1:18081
export TEST_INSTALL_DB_HOST=127.0.0.1
export TEST_INSTALL_DB_PORT=3306
export TEST_INSTALL_DB_NAME=cf_panel_http_test
export TEST_INSTALL_DB_USER=your_test_user
export TEST_INSTALL_DB_PASSWORD=your_test_password
php tests/http.php
```

保留该测试目录可重跑已安装检查；要重测安装，请使用另一套空库与私有目录。脚本退出时会尝试撤销本轮创建的测试 Key，但不删除审计与任务记录；结束后自行清理本轮测试库和目录。该隔离配置不应用于真实 DNS 联调。

有 Docker Engine、Compose 和 curl 的 Linux 环境执行 `sh tests/docker-smoke.sh` 测试 MySQL，或执行 `PANEL_SMOKE_DB=sqlite sh tests/docker-smoke.sh` 测试 SQLite。脚本将 `compose.yaml` 单独复制到临时目录，使用独立项目和随机端口，验证首次生成 `.env` 及重建后配置保持不变。测试覆盖空库安装、公开 API、Worker 健康、服务重启和全容器替换。测试使用临时存储并核对管理员、凭据密文、应用密钥和安装锁。CI 对两种数据库运行同一脚本。

语法检查可使用 `php -l`；前端脚本使用 `node --check public/assets/app.js`、`node --check public/assets/i18n.js` 、`node tests/i18n.js` 和 `node tests/zone-management.js`。语言目录为 `public/assets/locales/en.json`，PHP `I18n` 与浏览器 `L / L.tpl` 只翻译系统字面文本，插值前保持原有输出转义。修改任务逻辑时重点检查 API 超时后的对账、TXT 归属、外部改动保护和回滚。

## OpenAPI 契约校验

`public/openapi.json` 是随版本发布的公开 API 描述，覆盖 `/health` 与全部 `/api/v1` 操作。变更接口时同时维护规范、API.md、版本与请求 / 响应验证。`tests/http.php` 仅在隔离测试中设置 `PANEL_API_CAPTURE=1` 时输出契约样本，不记录认证头。

```sh
python3 -m venv work/openapi-venv
work/openapi-venv/bin/pip install -r tests/openapi-requirements.txt
work/openapi-venv/bin/python tests/openapi_validate.py
# 可选：验证 Docker 隔离安装产生的实际 HTTP 样本
PANEL_CONTRACT_DIR="$PWD/work/api-contract" sh tests/docker-smoke.sh
work/openapi-venv/bin/python tests/openapi_validate.py work/api-contract/http.ndjson
```

校验器是开发 / CI 依赖，应用运行无需 Python。来源参考 [OpenAPI 官方规范](https://spec.openapis.org/oas/v3.1.1.html)及[校验器官方说明](https://openapi-spec-validator.readthedocs.io/en/latest/)。

## 提交要求

- 新 DNS 服务商实现统一接口，不复制整套接入流程。
- 新增或修改数据库结构时，同步维护 `database/migrations/` 与 `database/sqlite/`，用两个数据库跑集成测试。
- 将云端对象状态与本地任务状态分开处理。
- 给有副作用的变更保留快照及审计日志。
- 不在配置示例、日志、截图或 Issue 中包含真实凭据。
- README 的功能状态与实际代码一致，未完成内容写入规划。
- 提交自己有权提供的代码；贡献按项目 AGPL-3.0-only 许可发布，保留版权和许可声明并注明修改，详见 [LICENSE](LICENSE) 和 [NOTICE](NOTICE)。

## 源码打包与发布

在项目根目录使用 PowerShell 7 执行：

```powershell
./scripts/package.ps1
```

脚本按白名单生成 `release/cloudflare-saas-panel-<VERSION>.zip`、ZIP 的 SHA-256 和逐文件摘要，文本统一为 UTF-8 / LF。源码包包含代码、文档、测试、Docker 文件、LICENSE 和 NOTICE；排除私有 storage 内容、.env、数据库、备份、运行时与缓存。不要直接压缩整个开发目录。

发布前完成以下检查：

1. 使用实际待发布源码运行 `sh tests/docker-smoke.sh`，确认对应提交的 [GitHub Actions](https://github.com/Sigusama/cloudflare-saas-panel/actions/workflows/ci.yml) 成功；本地与真实 Cloudflare 测试范围记录在 [验证状态](docs/IMPLEMENTATION_STATUS.md)。
2. 核对 VERSION、CHANGELOG、README、API 和截图一致，检查 ZIP 与摘要，确认不含私有数据。
3. 在 [GitHub Releases](https://github.com/Sigusama/cloudflare-saas-panel/releases) 创建与版本对应的标签，附上源码包、摘要及实际验证环境。Beta 版本标记为 **Pre-release**。
4. 保留 AGPL-3.0-only 的 LICENSE 和 NOTICE；发布或部署时提供对应版本的完整源码及安装 / 构建说明。修改后通过网络提供服务时，界面的源码入口应对应实际运行代码。

源码打包只生成本地产物；上传 main、创建 Release 和发布容器镜像是独立操作。main / PR 工作流仅验收；版本标签或手动触发在源码测试成功后发布 GHCR 镜像，并以镜像运行完整安装验收。首次发布需在包设置将可见性设为 Public，并从未登录的 Docker 环境确认匿名拉取。发布前核对标签与 VERSION 一致。
