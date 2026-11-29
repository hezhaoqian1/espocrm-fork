# EspoCRM QA 回归测试与环境工程指南

本文档面向 `ai-lab/qa` 分支，说明如何在 Windows（PowerShell `>= 7.3`，所有脚本顶部均声明 `#Requires -Version 7.3`）下完成环境自检、独立数据库与端口隔离、无 Grunt 纯 PowerShell 构建、一键回归流水线、未修复版本对比证明及可见报告生成。

> Windows 平台兼容性阻塞证据与绕法（`npm ci` / `Gruntfile.js` / `tests/integration/Core/Tester.php`）详见 **[`docs/WINDOWS.md`](WINDOWS.md)**。

---

## 1. 隔离约定与工具链自动发现

QA 流水线与 `crm-core`（端口 `8080` / `3306`）完全隔离，全部临时文件与数据目录默认落在 `D:\learn-data\.tmp\`（绝不写入 C 盘；如宿主机无 `D:` 盘，支持通过环境变量 `ESPO_QA_TMP_ROOT` / `ESPO_QA_TOOLS_ROOT` / `ESPO_QA_CACHE_ROOT` / `COMPOSER_CACHE_DIR` / `COMPOSER_HOME` 覆写，未设置且无 `D:` 时自动回落至 `<repo>\build\.qa-local\`）：

| 项目 | QA 默认值 | 说明 |
| --- | --- | --- |
| HTTP 冒烟服务 | `127.0.0.1:8081` | 仅在安装冒烟期间短暂启动，探测完成后立即停机 |
| MariaDB 实例 | `127.0.0.1:3307` | 独立 `mariadbd` 进程（首参显式 `--defaults-file=D:\learn-data\.tmp\espocrm-qa-mariadb-3307.ini`，客户端首参 `--no-defaults`，完全隔离 3306 配置；启用一次性测试库专用 InnoDB 调优），`finally` 可靠回收 |
| 测试数据库 Schema | `espocrm_qa_test`（单 Worker）<br>`espocrm_qa_test_w1` / `espocrm_qa_test_w2`（`-Workers 2`） | 每次集成测试前 `DROP/CREATE`（`utf8mb4_unicode_ci`）；双 Worker 各自独占独立 Schema、独立目录 `build/test-w{1,2}` 与独立临时配置 `TEST_CONFIG_PATH` |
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
| `scripts/qa/common.ps1` | 共享函数库：工具链发现、TCP 端口检测、独立 MariaDB 启停、SQL/库重置、纯 PowerShell 打包 `build/EspoCRM-<version>`、失败现场归档（支持 `ESPO_QA_TMP_ROOT` 等路径覆写） |
| `scripts/qa/check-env.ps1` + `check-env.php` | 环境自检（PowerShell `>= 7.3`、PHP 8.4–8.5 版本、15 项必选扩展含 `ext-sodium` 与 `ext-fileinfo`、`proc_open` 可用性、`robocopy.exe`、3 项推荐扩展、`php.ini` 参数、`date.timezone`、Composer、`vendor/`、MariaDB、目录写权限、端口 8081/3307、可选实时 DB 探活） |
| `scripts/qa/install-app.php` | 独立 CLI 安装器：调用真实 `install/core/Installer.php` 完成 `saveData -> saveConfig -> rebuild -> createUser -> setSuccess` 并输出结构化 JSON |
| `scripts/qa/router.php` | `php -S 127.0.0.1:8081 -t public` 轻量路由脚本，模拟 `public/web.config` 规则以支持 `/api/v1/*` 与 `/client/*` 探活 |
| `scripts/qa/http-smoke.ps1` | 24 项真实 HTTP `127.0.0.1:8081` API 端到端冒烟脚本（含鉴权、CRUD、ACL、导入导出、附件、设置与清理校验，自动启停隔离 MariaDB 3307 与 PHP 内置服务） |
| `scripts/qa/run-live-repros.ps1` + `repros/verify-live-bugs.php` | 当前 `HEAD` / 任意指定提交（`-TargetRef`）活 Bug 真实 MariaDB 复现验证套件（14 项实测：`BUG-01..05` 业务逻辑/时区/WorkingTime/2FA/邮件/Hook + `BUG-06..08` Import/Export × ACL + `BUG-09` 删公司悬空 FK + `BUG-10..12` 定时/后台作业 + `BUG-13..14` Team/User 软删恢复，独立安装至 `build/repro-live` + `espocrm_qa_repro`，零 DB Mock，逐条输出 `REPRODUCED` / `FIXED` / `ERROR` 证据，支持 `-ExpectAllReproduced` 与 `-ExpectAllFixed`） |
| `scripts/qa/verify-change.ps1` | 核心组“改完之后跑这个”一键变更验证脚本：输入 `-BaseRef` + `-TargetRef`（支持远端分支提交，零修改当前工作树），一次性输出三段结果并出 Markdown/JSON 报告——① 受影响集成测试类（`-Workers 2` LPT 并行，真实 MariaDB）、② 新增/改动测试与复现证明（含 `-ProveNewTestsFailOnBase` / `-ReproTestPath` / `BUG-01..14` 活 Bug 前后状态对比）、③ 现有全量单元测试（`tests/unit`，~2s），将单次修复验证从 14 分钟压缩至 2–3 分钟内 |
| `scripts/qa/run-regression.ps1` | 一键回归流水线：自检 → 依赖检查 → 启动 MariaDB 3307 → 纯 PS 组装构建包 → 真实安装 + HTTP 8081 冒烟（含响应体与 JSON 校验、绕过代理）→ PHPUnit（支持 `-Module`、`-Workers 1..2`、`-Repeat` 反 flaky 校验）→ 生成报告 + 失败留证 |
| `scripts/qa/generate-report.ps1` | 解析 PHPUnit JUnit XML（及可选 `verify-repro.ps1` Proof JSON），生成 `docs/qa-report-<YYYY-MM-DD>.md` |
| `scripts/qa/verify-repro.ps1` + `repro-bootstrap.php` | 提交门禁自动化证明：在不修改仓库 `application/` 的前提下构造 `<FixCommit>~1` 未修复构建，并通过 `repro-bootstrap.php` 重定向 Composer PSR-4 `Espo\` 自动加载至切换后的 `build/EspoCRM-<version>/application/Espo`，默认严格要求未修复版本产生**纯断言失败**（`failed > 0 && errors == 0` 且与修复后用例数一致；若缺陷本身表现为未捕获异常，需显式传入 `-AllowUnfixedError -ExpectedErrorPattern <regex>`），再恢复 `HEAD` 连跑 3 次验证**确定性全绿** |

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
- **PowerShell**：`>= 7.3`（脚本使用 `$PSNativeCommandUseErrorActionPreference` 并通过 `#Requires -Version 7.3` 显式声明）
- **PHP**：`>=8.4.0 <8.6.0`
- **必选扩展（15 项）**：`json`, `openssl`, `mbstring`, `zip`, `gd`, `iconv`, `xml`, `dom`, `curl`, `exif`, `pdo`, `pdo_mysql`, `ctype`, `sodium`, `fileinfo`（注：Windows PHP zip 默认注释了 `sodium` 与 `fileinfo`——前者为 `lcobucci/jwt` 强依赖，后者为附件真实 MIME 嗅探与 QA 安全回归套件强依赖，`check-env.php` 均会主动拦截并提示补齐）
- **推荐扩展（3 项）**：`xmlwriter`, `bcmath`, `intl`
- **必选运行时能力**：PHP `proc_open` 未被 `disable_functions` 禁用（用于双进程并发回归套件及 Windows `Tester.php` 快速复制）；Windows `robocopy.exe` 在 `PATH` 中可用（`C:\Windows\System32`）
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

# 快速研发反馈闭环（unit + qa-regression，亚分钟级）
pwsh -File scripts/qa/run-regression.ps1 -Suite fast -SkipInstallSmoke

# 仅跑重型 DDL / Upgrade / Fulltext / FieldManager 慢用例集合（可配 -Workers 2）
pwsh -File scripts/qa/run-regression.ps1 -Suite slow -Workers 2 -SkipInstallSmoke

# 按模块分组并行验证单个或多个模块（例如修改 Core 或 Tools/Record 后快速回归）
pwsh -File scripts/qa/run-regression.ps1 -Suite integration -Module Core -Workers 2 -SkipInstallSmoke
pwsh -File scripts/qa/run-regression.ps1 -Suite integration -Module Tools,Record -Workers 2 -SkipInstallSmoke

# 全量回归（unit + 双 Worker LPT 均衡并行 integration，严格并发上限 <= 2）
pwsh -File scripts/qa/run-regression.ps1 -Suite all -Workers 2 -ReportPath docs/qa-report-2026-11-29.md
```

**主要参数：**
- `-Suite`: `all` | `qa-regression` | `unit` | `integration` | `fast` | `slow`（默认 `all`）
  - `fast`: `unit` + `qa-regression`，用于快速验证核心单测与高频缺陷回归
  - `slow`: 集中运行最耗时的 DDL / Upgrade / FulltextIndex / Fields / FieldManager / GlobalSearch / Account / Acl / Formula / FieldValidation / Link 集成测试
  - `integration`: 全量集成测试（已包含 `tests/integration/Espo/QaRegression`）
- `-Module <name[,name...]>`: 可选（仅与 `-Suite integration` 或 `-Suite all` 搭配），按 `tests/integration/Espo/<Module>` 目录名（不区分大小写，支持逗号分隔或数组，如 `-Module Core`、`-Module Tools,Record`、`-Module Currency,Export`）定向运行单个或多个模块，并与 `-Workers 2` 自动 LPT 双分片并行执行。
- `-Workers <1..2>`: 集成测试并行 Worker 数（默认 `1`，严格限制 `<= 2`）。当 `-Workers 2` 且未传 `-Filter` 时，对 `integration` / `all`（集成阶段）/ `slow` / `qa-regression` 自动执行 **LPT（Longest Processing Time first）负载均衡双分片**：
  - 自动读取最近一次 `D:\learn-data\.tmp\espocrm-qa-runs\*\junit-integration*.xml` 历史耗时（亦可通过 `-TimingBaselineJunit <path>` 显式指定），冷启动无基线时回退至文件方法数/体积与重型目录权重估算。
  - 每个 Worker 通过 `TEST_DATABASE_NAME=espocrm_qa_test_w{1,2}`、`TEST_INSTALL_PATH=build/test-w{1,2}` 与 `TEST_CONFIG_PATH=<runDir>\integration-config-*-w{1,2}.php` 完全隔离运行，互不争抢库、目录或 `tests/integration/config.php`；`finally` 中无条件终止残留子进程树并清理 `build/test-w{1,2}`。
- `-TimingBaselineJunit <path>`: 可选，显式指定用于 `-Workers 2` LPT 分片估算的基线 JUnit XML 文件或目录
- `-Filter <pattern>`: 透传给 PHPUnit `--filter`（启用 `-Filter` 时自动保持单 Worker 执行以避免空分片）
- `-Repeat <1..20>`: 连续运行次数，>1 时自动校验跨轮次确定性
- `-SkipInstallSmoke`: 跳过 `espocrm_qa_install` 全新安装与 HTTP 8081 冒烟
- `-UseExistingDb`: 复用已在 `-DbHost:-DbPort` 运行的 MariaDB（不自动启停）
- `-SkipBuild`: 复用已存在的 `build/EspoCRM-<version>`
- `-ReportPath <path>`: 自定义 Markdown 报告输出路径（默认 `docs/qa-report-<YYYY-MM-DD>.md`）
- `-DbHost`, `-DbPort`, `-DbUser`, `-DbPassword`, `-TestDbName`, `-InstallDbName`, `-HttpPort`
- `-PhpBin`, `-ComposerBin`, `-MariaDbBinDir`

### 2.2.1 隔离 MariaDB 3307 测试实例 InnoDB 调优说明

`Start-QaMariaDb` 为独立的 3307 QA 实例生成 `D:\learn-data\.tmp\espocrm-qa-mariadb-3307.ini` 时，在保持 **100% 真实 MariaDB InnoDB SQL/DDL/事务/锁/约束语义** 的前提下，仅为每次都会重建的临时 QA 测试库关闭断电落盘 `fsync` 与 binlog，大幅降低 Windows NTFS 下高频 `Installer::rebuild()` DDL 的 I/O 开销：

```ini
innodb-flush-log-at-trx-commit=0
innodb-doublewrite=0
innodb-flush-neighbors=0
skip-log-bin
innodb-buffer-pool-size=256M
innodb-log-file-size=128M
table-open-cache=1024
table-definition-cache=1024
```

> 兼容性回退：若不同版本数据库二进制不识别其中某项参数或遇到日志尺寸不兼容，`Start-QaMariaDb` 会自动降级关闭调优项并重试启动，绝不阻塞测试执行；且该配置文件仅作用于 3307 临时 QA 实例，严禁用于生产库或 3306 开发库。

### 2.2.2 集成测试加速机制与同机实测基准

除 3307 临时库 InnoDB 调优与 `-Workers 2` LPT 负载均衡分片外，QA 测试基座在 `tests/integration/Core/` 中实现了两项**零损真实库隔离**的提速优化（绝不 mock 数据库或跳过真实事务）：
1. **洁净事务内存快照复用**（`Registry::$cleanSnapshot` + `Tester::install()` + `BaseTestCase::tearDown()`）：当上一个用例为洁净事务型用例、回滚成功且未在 `EntityManager` 连接上触发隐式提交 DDL 时，下一个用例直接清空 `data/`、`custom/Espo/Custom`、`client/custom` 并按字节还原洁净安装后的配置快照（自动校验清理与写入结果并失效 OPcache），跳过重复的 75 表 `INFORMATION_SCHEMA` 全量检查与 `Installer::rebuild()`；若任一用例在 `EntityManager` 连接触发隐式提交 DDL（嵌套回滚异常或事务提前结束）、调用 `reCreateApplication(reuse: false)`、带 `dataFile`/`pathToFiles`/`initData`（含约定路径 fixture）/`#[NoTransaction]` 或 `fullReset()`，自动令 `Registry::$isCleanAndReady = false` 触发完整删表重建（注：`DataManager::rebuild()` 使用独立数据库连接，因此直接调用 `DataManager::rebuild()` 的新用例仍应显式标注 `#[NoTransaction]`）。可通过环境变量 `TEST_DISABLE_CLEAN_SNAPSHOT=1` 强制关闭用于排查。
2. **Windows 原生 `robocopy /MIR /MT:8`**（`Tester::reset()`）：`$fullReset` 场景在 Windows 下优先使用原生多线程 `robocopy /MIR` 替代 MSYS2 `rm -rf` + `cp -r`（失败自动回退原有路径）。

**同机真实 MariaDB 11.4.14 实测前后对比（Windows 11 / PHP 8.4.28）：**

| 范围 | 优化前（`Workers=1`） | 优化后（`Workers=2`） | 并行度 | 结果 |
| --- | ---: | ---: | ---: | --- |
| 最重单模块 `Core`（42 文件 / 178 用例） | 297.39s（4m 57s） | **146.28s（2m 26s）** | 2 | 178/178 PASS |
| 第 2+3 重模块 `Tools,Record`（40 文件 / 114 用例） | 224.40s（3m 44s） | **114.26s（1m 54s）** | 2 | 114/114 PASS |
| 全部 25 个上游模块（132 文件 / 455 用例） | 768.44s（12m 48s） | **350.46s（5m 50s）** | 2 | 455/455 PASS |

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

### 2.4 一键变更验证（`verify-change.ps1`，核心组“改完之后跑这个”）

针对核心组每次修复提交，只需传入“上一个提交 + 当前提交”，一条命令即可在 **2–3 分钟内**（对比顺序全量 826s）完成三段验证并生成 Markdown/JSON 报告（支持验证远端 `github/ai-lab/hardening` 任意提交且**零改动当前工作树**）：

```powershell
# 示例 1：验证一次修复提交（含自动影响映射 + 双 Worker 集成 + 新用例 Base 失败证明 + 全量单测）
pwsh -NoProfile -File scripts/qa/verify-change.ps1 `
    -BaseRef b3c895a663~1 `
    -TargetRef b3c895a663 `
    -Workers 2 `
    -ProveNewTestsFailOnBase `
    -ReproBugIds BUG-06-import-acl-bypass `
    -ReportPath D:\learn-data\.tmp\espocrm-qa-artifacts\verify-change-b3c895a663.md

# 示例 2：本地开发验证当前 HEAD 相对上一提交的改动
pwsh -NoProfile -File scripts/qa/verify-change.ps1 -BaseRef HEAD~1 -TargetRef HEAD -Workers 2
```

**三段输出内容：**
1. **受影响的集成测试类**：根据 `git diff BaseRef..TargetRef` 精准映射至对应上游模块测试与 QA 回归套件（自动排除阶段 2 已跑的新增/改动用例，避免重复运行），在真实 MariaDB 3307 上以 `-Workers 2` LPT 均衡并行执行。
2. **新增/改动测试与复现证明**：运行本提交新增/修改的单元与集成测试；加 `-ProveNewTestsFailOnBase` 可在 `BaseRef` 上自动反向证明新用例修复前必败；传 `-ReproBugIds`（或文件命中 `BUG-01..14` 自动触发）可在真实 MariaDB 对比 `BaseRef -> TargetRef` 状态跃迁（`REPRODUCED -> FIXED` 即 `FIXED_VERIFIED`，`FIXED -> REPRODUCED` 即 `REGRESSED`）。
3. **现有全量单元测试（`tests/unit`）**：在隔离目录中运行全部 1,878 个现有单元测试（~2s），确保无回归。

**同机实测验证基准（Windows 11 / PHP 8.4.28 / MariaDB 11.4.14，含 `-ProveNewTestsFailOnBase`）：**
- `403951e5b8`（CSV 导入截断修复）：**`109.33s`（1.8 分钟）**，三段全绿（Affected 8/8 + `ImportTest` 23/23 且 Base 失败 15 fail/1 err + Full Unit 1,878/1,878）。
- `b3c895a663`（CSV 导入 ACL-01 修复）：**`141.62s`（2.4 分钟）**，三段全绿（Affected 8/8 + `ImportTest` 36/36 且 Base 失败 13 fail + `BUG-06` `REPRODUCED -> FIXED` + Full Unit 1,878/1,878）。

### 2.5 单独生成可见报告

```powershell
pwsh -File scripts/qa/generate-report.ps1 `
    -JunitFiles D:\learn-data\.tmp\espocrm-qa-runs\<runId>\junit-qa-regression.xml `
    -ProofJson D:\learn-data\.tmp\espocrm-qa-artifacts\proof-f209248efd.json `
    -OutputPath docs/qa-report-2026-11-29.md
```

---

## 3. 报告与失败现场结构

### Markdown 报告（`docs/qa-report-<YYYY-MM-DD>.md`）
- **Run Metadata**：时间、总状态、分支、Git SHA、PHP/MariaDB 版本、并行 `Workers` 数、端到端墙钟耗时（`Wall-Clock Duration`）、执行命令、失败现场路径
- **Install & HTTP Smoke Verification**：真实安装耗时与 `adminUserId`、`/`（200）及 `/api/v1/App/user`（未认证 401 / 管理员认证 200）探活结果
- **Suite Summary**：按套件统计 Passed / Failed / Errors / Skipped / Total / Time(s)
- **Slowest 10 Test Cases**：耗时最慢 Top-10 用例
- **Detailed Test Cases**：逐用例状态与耗时
- **Failure Details**：精确断言/异常栈 + `$ArtifactDir` 中失败 Worker 的 `failed-logs-*/`（或回退 `build/test/data/logs/*.log`）尾部摘录 + 现场目录路径
- **Commit-Gate Proof**（提供 `-ProofJson` 时）：未修复版本真实失败输出 vs 修复版本连续 3 次通过明细表

### 失败现场目录（`D:\learn-data\.tmp\espocrm-qa-artifacts\<runId>\`）
- `manifest.json`：运行元数据与采集文件清单
- `console.log`：完整控制台 stdout/stderr
- `junit/*.xml`：原始 PHPUnit JUnit XML
- `espo-test-logs/`、`failed-logs-*/`、`worker-*-{stdout,stderr}.log`：单/双 Worker 测试日志与失败快照
- `espo-install-logs/`：安装冒烟目录 `data/logs/*`
- `mariadb-error.log`：独立 MariaDB 错误日志
- `schema-<db>.sql`：测试库（含 `w1`/`w2` 及冒烟库）`--no-data` 结构快照

---

## 4. 常见问题排查

| 现象 | 原因 | 处理方式 |
| --- | --- | --- |
| `composer install` 报错缺 `ext-sodium` | `composer.lock` 中 `lcobucci/jwt` 要求 `ext-sodium`，Windows PHP zip 默认未开启 | 在 `D:\learn-data\tools\php\php.ini` 取消注释 `extension=sodium`，重跑 `check-env.ps1` |
| `Port 3307 is already in use` | 已有进程占用 3307 端口 | 运行 `Get-NetTCPConnection -LocalPort 3307` 排查；若复用已有 QA 实例可传 `-UseExistingDb`，否则换 `-DbPort` |
| `Port 8081 is already in use` | 已有进程占用 8081 端口 | 停止占用进程或传 `-HttpPort <port>`，或使用 `-SkipInstallSmoke` |
| 集成测试报 `Could not read bootstrap.php` | 上游 Windows 下 `Tester.php` 误走 `rm -rf`/`cp -r` 分支（详见 [`docs/WINDOWS.md`](WINDOWS.md)） | `ai-lab/qa` 的 `Tester.php` 在 Windows 下优先调用原生 `robocopy.exe /MIR /MT:8`；同时 QA 脚本仍会追加 Git `usr\bin`（或降级 `-d disable_functions=shell_exec`）作为双保险 |
| 集成测试连接到了旧库/错误端口 | 仓库中残留 `tests/integration/config.php` 优先级高于 `TEST_DATABASE_*` 环境变量 | `run-regression.ps1`、`verify-repro.ps1` 与 `verify-change.ps1` 会自动备份/清理并在 `finally` 还原 |
| `MariaDB exited prematurely` | 数据目录损坏或参数不兼容 | 查看 `D:\learn-data\.tmp\espocrm-qa-mariadb-3307-error.log`；可删除 `D:\learn-data\.tmp\espocrm-qa-mariadb-data` 后重跑自动重建 |

---

## 5. QA 工程红线

1. **真实数据库铁律**：所有集成与回归测试必须在真实 MariaDB 上执行，禁止 mock 数据库或弱化断言凑绿。
2. **严禁修改业务代码**：QA 分支只修改 `tests/`、`scripts/qa/`、`docs/QA.md` 及报告文件，绝不改动 `application/`、`client/`、`composer.json`、`package.json`、`Gruntfile.js`、`.gitignore`。若在 `HEAD` 中发现新缺陷，提交最小复现单交由 `crm-core` 修复。
3. **提交前双门禁**：每个历史缺陷回归测试必须经 `verify-repro.ps1` 证明“未修复版本失败 + 修复版本连跑 3 次稳定通过”，并经只读 Diff 审查通过后方可提交；仅推送到 `github ai-lab/qa`，严禁推送上游 `origin`。
4. **进程与环境洁癖**：禁止留存孤儿 `mariadbd` 或 `php -S` 进程；所有临时数据与产物必须留在 `D:\learn-data\.tmp\`。
