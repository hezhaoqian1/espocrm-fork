# EspoCRM QA 回归测试与环境工程指南

本文档面向 `ai-lab/qa` 分支，说明如何在 Windows（PowerShell 7）下完成环境自检、独立数据库与端口隔离、无 Grunt 纯 PowerShell 构建、一键回归流水线、未修复版本对比证明及可见报告生成。

> Windows 平台兼容性阻塞证据与绕法（`npm ci` / `Gruntfile.js` / `tests/integration/Core/Tester.php`）详见 **[`docs/WINDOWS.md`](WINDOWS.md)**。

---

## 1. 隔离约定与工具链自动发现

QA 流水线与 `crm-core`（端口 `8080` / `3306`）完全隔离，全部临时文件与数据目录严格落在 `D:\learn-data\.tmp\`（绝不写入 C 盘）：

| 项目 | QA 默认值 | 说明 |
| --- | --- | --- |
| HTTP 冒烟服务 | `127.0.0.1:8081` | 仅在安装冒烟期间短暂启动，探测完成后立即停机 |
| MariaDB 实例 | `127.0.0.1:3307` | 独立 `mariadbd` 进程（首参显式 `--defaults-file=D:\learn-data\.tmp\espocrm-qa-mariadb-3307.ini`，客户端首参 `--no-defaults`，完全隔离 3306 配置），`finally` 可靠回收 |
| 测试数据库 Schema | `espocrm_qa_test` | 每次集成测试前 `DROP/CREATE`（`utf8mb4_unicode_ci`） |
| 安装冒烟 Schema | `espocrm_qa_install` | 独立于测试库，用于验证真实 `Installer` 全流程 |
| MariaDB 数据目录 | `D:\learn-data\.tmp\espocrm-qa-mariadb-data` | 首次启动自动初始化，不共享 `crm-core` 数据目录 |
| 安装冒烟目录 | `D:\learn-data\.tmp\espocrm-qa-install-smoke` | 从干净构建包复制后执行真实 CLI 安装 |
| 失败现场目录 | `D:\learn-data\.tmp\espocrm-qa-artifacts\<runId>\` | 保存 EspoCRM 日志、MariaDB 错误日志、JUnit XML、schema dump |
| Composer 缓存 | `D:\learn-data\.cache\composer` / `composer-home` | 避免写入 C 盘用户目录 |
| 本地凭据 | `127.0.0.1` / `root` / 空密码 | 仅限本地回环测试，严禁写入任何真实密钥 |

### 工具链自动发现优先级（`Resolve-QaToolchain`）

所有脚本均按以下优先级自动定位 `php`、`composer` 与 `mariadb` 可执行文件：

1. **命令行参数**：`-PhpBin` / `-ComposerBin` / `-MariaDbBinDir`
2. **环境变量**：`ESPO_PHP_BIN` / `ESPO_COMPOSER_BIN` / `ESPO_MARIADB_BIN_DIR`
3. **环境文档**：`docs/DEV_ENV.md`（若存在则自动解析其中的绝对路径）
4. **共享便携工具目录**：`D:\learn-data\tools\php`、`D:\learn-data\tools\composer`、`D:\learn-data\tools\mariadb`（兼容直接可执行文件与子目录/`bin`）
5. **系统 `PATH`**

---

## 2. 脚本总览与常用命令

所有 QA 脚本位于 `scripts/qa/`：

| 文件 | 职责 |
| --- | --- |
| `scripts/qa/common.ps1` | 共享函数库：工具链发现、TCP 端口检测、独立 MariaDB 启停、SQL/库重置、纯 PowerShell 打包 `build/EspoCRM-<version>`、失败现场归档 |
| `scripts/qa/check-env.ps1` + `check-env.php` | 环境自检（PHP 8.4–8.5 版本、必选/推荐扩展含 `ext-sodium`、`php.ini` 参数、`date.timezone`、Composer、`vendor/`、MariaDB、目录写权限、端口 8081/3307、可选实时 DB 探活） |
| `scripts/qa/install-app.php` | 独立 CLI 安装器：调用真实 `install/core/Installer.php` 完成 `saveData -> saveConfig -> rebuild -> createUser -> setSuccess` 并输出结构化 JSON |
| `scripts/qa/router.php` | `php -S 127.0.0.1:8081 -t public` 轻量路由脚本，模拟 `public/web.config` 规则以支持 `/api/v1/*` 与 `/client/*` 探活 |
| `scripts/qa/run-regression.ps1` | 一键回归流水线：自检 → 依赖检查 → 启动 MariaDB 3307 → 纯 PS 组装构建包 → 真实安装 + HTTP 冒烟 → PHPUnit（支持 `-Repeat` 反 flaky 校验）→ 生成报告 + 失败留证 |
| `scripts/qa/generate-report.ps1` | 解析 PHPUnit JUnit XML（及可选 `verify-repro.ps1` Proof JSON），生成 `docs/qa-report-<YYYY-MM-DD>.md` |
| `scripts/qa/verify-repro.ps1` + `repro-bootstrap.php` | 提交门禁自动化证明：在不修改仓库 `application/` 的前提下构造 `<FixCommit>~1` 未修复构建，并通过 `repro-bootstrap.php` 重定向 Composer PSR-4 `Espo\` 自动加载至切换后的 `build/EspoCRM-<version>/application/Espo`，验证未修复版本**真实失败**后再恢复 `HEAD` 连跑 3 次验证**确定性全绿** |

### 2.1 环境自检

```powershell
# 人类可读表格 + 缺失项精确修复指令
pwsh -File scripts/qa/check-env.ps1

# JSON 输出（供流水线消费）
pwsh -File scripts/qa/check-env.ps1 -Json

# 若已有运行中的 QA MariaDB 实例，附加实时版本/字符集/时区探测
pwsh -File scripts/qa/check-env.ps1 -CheckLiveDb -DbPort 3307
```

**已校验的 EspoCRM 10.1.4 运行要求：**
- **PHP**：`>=8.4.0 <8.6.0`
- **必选扩展**：`json`, `openssl`, `mbstring`, `zip`, `gd`, `iconv`, `xml`, `dom`, `curl`, `exif`, `pdo`, `pdo_mysql`, `ctype`, `sodium`（注：`composer.lock` 中 `league/oauth2-server` → `lcobucci/jwt` 强依赖 `ext-sodium`，Windows PHP zip 默认注释该项，`check-env.php` 会主动拦截并提示补齐）
- **推荐扩展**：`xmlwriter`, `bcmath`, `fileinfo`, `intl`
- **`php.ini`**：`memory_limit >= 256M`（测试套件建议 `1024M`）、`post_max_size >= 20M`、`upload_max_filesize >= 20M`、`date.timezone` 显式配置有效 IANA 时区（建议 `UTC`）
- **数据库**：MariaDB `>=10.6.0`（或 MySQL `>=8.0.0`），`utf8mb4`

### 2.2 一键回归流水线

```powershell
# 运行 QA 高频缺陷回归套件（完整流程：含安装 + HTTP 8081 冒烟 + 报告生成）
pwsh -File scripts/qa/run-regression.ps1 -Suite qa-regression

# 连跑 3 次检验零 Flaky（校验每次通过/失败计数与逐用例结果完全一致）
pwsh -File scripts/qa/run-regression.ps1 -Suite qa-regression -Repeat 3 -SkipInstallSmoke

# 按用例名过滤单跑某一组测试
pwsh -File scripts/qa/run-regression.ps1 -Suite qa-regression -Filter "ImportExport" -SkipInstallSmoke

# 仅跑单元测试（无需启动 MariaDB）
pwsh -File scripts/qa/run-regression.ps1 -Suite unit -SkipInstallSmoke

# 全量回归（unit + integration，含 QaRegression）
pwsh -File scripts/qa/run-regression.ps1 -Suite all -ReportPath docs/qa-report-2026-11-29.md
```

**主要参数：**
- `-Suite`: `all` | `qa-regression` | `unit` | `integration`（默认 `all`；其中 `integration` 已包含 `tests/integration/Espo/QaRegression`）
- `-Filter <pattern>`: 透传给 PHPUnit `--filter`
- `-Repeat <1..20>`: 连续运行次数，>1 时自动校验跨轮次确定性
- `-SkipInstallSmoke`: 跳过 `espocrm_qa_install` 全新安装与 HTTP 8081 冒烟
- `-UseExistingDb`: 复用已在 `-DbHost:-DbPort` 运行的 MariaDB（不自动启停）
- `-SkipBuild`: 复用已存在的 `build/EspoCRM-<version>`
- `-ReportPath <path>`: 自定义 Markdown 报告输出路径（默认 `docs/qa-report-<YYYY-MM-DD>.md`）
- `-DbHost`, `-DbPort`, `-DbUser`, `-DbPassword`, `-TestDbName`, `-InstallDbName`, `-HttpPort`
- `-PhpBin`, `-ComposerBin`, `-MariaDbBinDir`

### 2.3 未修复版本失败 + 修复版本 3x 通过证明（提交门禁）

```powershell
pwsh -File scripts/qa/verify-repro.ps1 `
    -FixCommit f209248efd `
    -TestPath tests/integration/Espo/QaRegression/ImportExportRegressionTest.php `
    -Filter testCsvExportSanitizesLeadingWhitespaceFormulaPayloads `
    -RepeatFixed 3 `
    -OutputJson D:\learn-data\.tmp\espocrm-qa-artifacts\proof-f209248efd.json `
    -ReportPath docs/qa-report-2026-11-29.md
```

工作原理（**零侵入仓库 `application/`**）：
1. 通过 `git diff --name-status --no-renames <FixCommit>~1 <FixCommit> -- application/` 精确提取该提交修改/新增/删除的业务文件（兼容普通提交与合并提交）。
2. 在 `D:\learn-data\.tmp\espocrm-qa-unfixed-<shortSha>` 组装未修复构建包（从 `<FixCommit>~1` 按原始字节恢复 `M`/`D` 文件并删除 `A` 文件）。
3. 仅替换 `build/EspoCRM-<version>`（同卷原子重命名，跨卷自动回退 `robocopy`），清理 `build/test` 与 `tests/integration/config.php`，并通过 `--bootstrap scripts/qa/repro-bootstrap.php`（配合 `ESPO_QA_OVERRIDE_APP_DIR`）将 Composer 的 `Espo\` PSR-4 映射指向切换后的 `build/EspoCRM-<version>/application/Espo`，在真实 MariaDB 上运行指定集成测试并验证其**真实失败**。
4. 在 `finally` 中无条件恢复 `HEAD` 构建包，再对 `HEAD` 连续运行 `-RepeatFixed`（默认 3）次，验证全部通过且结果完全一致，输出 JSON 证据并可选渲染到 Markdown 报告。

> 说明：`verify-repro.ps1` 通过替换 `build/EspoCRM-<version>` 实现零侵入验证，因此仅适用于集成测试（`tests/integration/...`）；若传入 `tests/unit/...` 会立即报错防止误判。

### 2.4 单独生成可见报告

```powershell
pwsh -File scripts/qa/generate-report.ps1 `
    -JunitFiles D:\learn-data\.tmp\espocrm-qa-runs\<runId>\junit-qa-regression.xml `
    -ProofJson D:\learn-data\.tmp\espocrm-qa-artifacts\proof-f209248efd.json `
    -OutputPath docs/qa-report-2026-11-29.md
```

---

## 3. 报告与失败现场结构

### Markdown 报告（`docs/qa-report-<YYYY-MM-DD>.md`）
- **Run Metadata**：时间、总状态、分支、Git SHA、PHP/MariaDB 版本、执行命令、失败现场路径
- **Install & HTTP Smoke Verification**：真实安装耗时与 `adminUserId`、`/`（200）及 `/api/v1/App/user`（未认证 401 / 管理员认证 200）探活结果
- **Suite Summary**：按套件统计 Passed / Failed / Errors / Skipped / Total / Time(s)
- **Slowest 10 Test Cases**：耗时最慢 Top-10 用例
- **Detailed Test Cases**：逐用例状态与耗时
- **Failure Details**：精确断言/异常栈 + `build/test/data/logs/*.log` 尾部摘录 + 现场目录路径
- **Commit-Gate Proof**（提供 `-ProofJson` 时）：未修复版本真实失败输出 vs 修复版本连续 3 次通过明细表

### 失败现场目录（`D:\learn-data\.tmp\espocrm-qa-artifacts\<runId>\`）
- `manifest.json`：运行元数据与采集文件清单
- `console.log`：完整控制台 stdout/stderr
- `junit/*.xml`：原始 PHPUnit JUnit XML
- `espo-test-logs/`：`build/test/data/logs/*`
- `espo-install-logs/`：安装冒烟目录 `data/logs/*`
- `mariadb-error.log`：独立 MariaDB 错误日志
- `schema-<db>.sql`：测试库（及冒烟库）`--no-data` 结构快照

---

## 4. 常见问题排查

| 现象 | 原因 | 处理方式 |
| --- | --- | --- |
| `composer install` 报错缺 `ext-sodium` | `composer.lock` 中 `lcobucci/jwt` 要求 `ext-sodium`，Windows PHP zip 默认未开启 | 在 `D:\learn-data\tools\php\php.ini` 取消注释 `extension=sodium`，重跑 `check-env.ps1` |
| `Port 3307 is already in use` | 已有进程占用 3307 端口 | 运行 `Get-NetTCPConnection -LocalPort 3307` 排查；若复用已有 QA 实例可传 `-UseExistingDb`，否则换 `-DbPort` |
| `Port 8081 is already in use` | 已有进程占用 8081 端口 | 停止占用进程或传 `-HttpPort <port>`，或使用 `-SkipInstallSmoke` |
| 集成测试报 `Could not read bootstrap.php` | Windows 下 `Tester.php` 误走 `rm -rf`/`cp -r` 分支（详见 [`docs/WINDOWS.md`](WINDOWS.md)） | QA 脚本会自动将 Git `usr\bin` 加入子进程 `PATH`（缺失时自动降级 `-d disable_functions=shell_exec`） |
| 集成测试连接到了旧库/错误端口 | 仓库中残留 `tests/integration/config.php` 优先级高于 `TEST_DATABASE_*` 环境变量 | `run-regression.ps1` 与 `verify-repro.ps1` 会自动备份/清理并在 `finally` 还原 |
| `MariaDB exited prematurely` | 数据目录损坏或参数不兼容 | 查看 `D:\learn-data\.tmp\espocrm-qa-mariadb-3307-error.log`；可删除 `D:\learn-data\.tmp\espocrm-qa-mariadb-data` 后重跑自动重建 |

---

## 5. QA 工程红线

1. **真实数据库铁律**：所有集成与回归测试必须在真实 MariaDB 上执行，禁止 mock 数据库或弱化断言凑绿。
2. **严禁修改业务代码**：QA 分支只修改 `tests/`、`scripts/qa/`、`docs/QA.md` 及报告文件，绝不改动 `application/`、`client/`、`composer.json`、`package.json`、`Gruntfile.js`、`.gitignore`。若在 `HEAD` 中发现新缺陷，提交最小复现单交由 `crm-core` 修复。
3. **提交前双门禁**：每个历史缺陷回归测试必须经 `verify-repro.ps1` 证明“未修复版本失败 + 修复版本连跑 3 次稳定通过”，并经只读 Diff 审查通过后方可提交；仅推送到 `github ai-lab/qa`，严禁推送上游 `origin`。
4. **进程与环境洁癖**：禁止留存孤儿 `mariadbd` 或 `php -S` 进程；所有临时数据与产物必须留在 `D:\learn-data\.tmp\`。
