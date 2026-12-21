# Windows 原生构建与测试排障指南（EspoCRM QA）

> 本文记录在 Windows 原生环境下构建与运行 EspoCRM 回归测试时已复现的真实阻塞点、源码定位、根因分析、零侵入绕法以及可独立复现的验证命令，供后续维护者与 QA 工程师直接复用。

---

## 1. 概述与适用环境

| 项目 | 基线说明 |
|---|---|
| 操作系统与 Shell | Windows + PowerShell `>= 7.3`（`pwsh`，所有 `scripts/qa/*.ps1` 均通过 `#Requires -Version 7.3` 显式声明） |
| 仓库版本与基线 | EspoCRM `10.1.4`（分支 `ai-lab/qa`，基线提交 `059978f78c` / `059978f78c0e30ca4a3be65a4e2fcca7144ba781`） |
| 本机已验证后端工具链 | PHP `8.4.28` NTS Visual C++ 2022 x64（`D:\learn-data\tools\php\php.exe`）、Composer `2.11.3`（`D:\learn-data\tools\composer\composer.phar`）、MariaDB `11.4.14 LTS`（`D:\learn-data\tools\mariadb\bin\mariadbd.exe`）、**Git for Windows `git.exe`（必选，须在 `PATH` 中）** |
| 非依赖/仅上游复现工具 | **Git `usr\bin`（`rm.exe`/`cp.exe`）、`Node.js` / `npm` / `Grunt` / `tar` 均非 `ai-lab/qa` QA 脚本依赖**（`ai-lab/qa` 的 `Tester.php` 在 Windows 下优先使用原生 `robocopy.exe /MIR /MT:8` 并直接回退纯 PHP `FileManager`，绝不调用 POSIX `rm -rf`/`cp -r` 或注入 `-d disable_functions=shell_exec`；本机 Node `v26.13.1` / npm `11.20.0` 与 `Git\usr\bin` 仅用于复现第 2–4 节上游基线陷阱） |
| 核心原则 | **业务零侵入原则**：不修改 `Gruntfile.js`、`package.json`、`composer.json`、`application/`、`client/` 与 `.gitignore`；Windows QA 组装、环境自检、并行调度收口至 `scripts/qa/`，测试基座的 Windows 适配与隔离收口至 `tests/integration/Core/` |

EspoCRM 上游构建与集成测试体系默认假设 Linux/macOS POSIX 环境。在 Windows 原生执行会先后遇到三个主要阻塞点：

1. `npm ci` 因 git 依赖传递拉起已废弃的 `phantomjs-prebuilt@2.1.16` 并解压失败；改用 `--ignore-scripts` 又会跳过 `bullbone` 构建，破坏 `tsc` 类型检查。
2. `Gruntfile.js` 构建测试包强依赖 POSIX `find` / `chmod`，与 Windows `System32\find.exe` 冲突且无原生 `chmod`。
3. `tests/integration/Core/Tester.php` 误判 Windows `cmd.exe` 支持 POSIX Shell，进而静默执行 `rm -rf` / `cp -r` 导致 `build/test` 重置与复制失败。

---

## 2. 问题 1：`npm ci` 因传递依赖 `phantomjs-prebuilt@2.1.16` 解压失败（且 `--ignore-scripts` 破坏 `bullbone` 类型生成）

### 2.1 复现证据与代码定位

#### (1) `npm ci` 触发 `phantomjs-prebuilt@2.1.16` 失败

复现命令（本机 Node `v26.13.1` / npm `11.20.0` 基线实测：`exit=1`，耗时 `41.41s`）：

```pwsh
npm ci --no-audit --no-fund
```

上游传递依赖链路（注意：根仓库 `package-lock.json` 中**没有** `phantomjs-prebuilt` 条目，它是在 npm 准备 git 依赖时动态拉取其 `devDependencies` 引入的）：

```text
package.json (L96): "selectize": "github:yurikuzn/selectize-for-espo#0.1.1"
  └─ package-lock.json (L7642-7644 / L13977-13978):
       git+ssh://git@github.com/yurikuzn/selectize-for-espo.git#ae05d4ee13278a303490191e307fd21109f88677
       └─ node_modules/selectize/package.json:
            L74: "build": "make"
            L58: devDependencies["karma-phantomjs-launcher"]: "^1.0.4"
       └─ npm pacote/lib/git.js #prepareDir() (L160-199) 检测到 scripts.build
            └─ 在临时克隆目录执行 npm install（包含 devDependencies）：
                 └─ karma-phantomjs-launcher@1.0.4 (dependencies["phantomjs-prebuilt"]: "^2.1.7")
                      └─ phantomjs-prebuilt@2.1.16 (deprecated, scripts.install: "node install.js")
                           └─ install.js L277-285 (extract-zip@^1.6.5) -> L34-41 (process.on('exit'))
```

真实报错摘录（在同一 Windows + Node `v26.13.1` / npm `11.20.0` 宿主机对 `phantomjs-prebuilt@2.1.16` 独立复现同一 `node install.js` 生命周期脚本的实测输出）：

```text
npm warn deprecated phantomjs-prebuilt@2.1.16: this package is now deprecated
npm error code 1
npm error path ...\node_modules\phantomjs-prebuilt
npm error command failed
npm error command C:\Windows\system32\cmd.exe /d /s /c node install.js
npm error PhantomJS not found on PATH
npm error Download already available at D:\learn-data\.tmp\phantomjs\phantomjs-2.1.1-windows.zip
npm error Verified checksum of previously downloaded file
npm error Extracting zip contents
npm error Install exited unexpectedly
```

#### (2) `--ignore-scripts` 导致 `bullbone` 类型缺失与 `tsc` 失败

```pwsh
npm ci --ignore-scripts --no-audit --no-fund
npx tsc --noEmit
```

- `npm ci --ignore-scripts --no-audit --no-fund`：`exit=0`，耗时 `8.49s`，共安装 `661` 个包，但 `node_modules/bullbone/dist/` 未生成。
- `npx tsc --noEmit`：`exit=2`（基线耗时 `2.07s`），共输出 `1159` 条 `error TS`，其中 `10` 条为直接缺少 `bullbone` 模块声明：

```text
client/src/collection.ts(32,40): error TS2307: Cannot find module 'bullbone' or its corresponding type declarations.
client/src/components/controls.ts(31,33): error TS2307: Cannot find module 'bullbone' or its corresponding type declarations.
client/src/model.ts(31,40): error TS2307: Cannot find module 'bullbone' or its corresponding type declarations.
client/src/ui/dialog.ts(29,31): error TS2307: Cannot find module 'bullbone' or its corresponding type declarations.
client/src/view-record-helper.ts(31,22): error TS2307: Cannot find module 'bullbone' or its corresponding type declarations.
client/src/view.ts(29,32): error TS2307: Cannot find module 'bullbone' or its corresponding type declarations.
client/src/views/main/header-buttons.ts(31,24): error TS2307: Cannot find module 'bullbone' or its corresponding type declarations.
client/src/views/record/bar/progress-bar.ts(31,34): error TS2307: Cannot find module 'bullbone' or its corresponding type declarations.
client/src/views/record/detail/buttons.ts(32,34): error TS2307: Cannot find module 'bullbone' or its corresponding type declarations.
client/src/views/record/search.ts(41,34): error TS2307: Cannot find module 'bullbone' or its corresponding type declarations.
```

关键源码定位：

- 根 `package.json` L73：`"bullbone": "github:espocrm/bullbone#1.5.5"`
- 根 `package.json` L10：`"postinstall": "node js/scripts/postinstall-cleanup && node js/scripts/prepare-lib-original.js"`
- 根 `package.json` L13：`"build-test": "grunt test"`（对应 `Gruntfile.js` L606–610 先执行 `npm-install` L515–517 调用 `npm ci`）
- `node_modules/bullbone/package.json` L5–17：`"main": "dist/bullbone.js"`、`"types": "dist/bullbone.d.ts"`、`"prepare": "npm run build-umd && npm run build-esm && npm run build-types"`

### 2.2 根因分析

1. **git 依赖触发 `devDependencies` 安装**：npm 内置 `pacote/lib/git.js` `#prepareDir()`（L164–172、L191–197）只要检测到 git 依赖的 `package.json` 含 `postinstall`/`build`/`preinstall`/`install`/`prepack`/`prepare` 任一脚本，就会对其克隆目录执行 `npm install`（包含 `devDependencies`）。`selectize-for-espo@0.1.1` 定义了 `"build": "make"` 且保留旧测试依赖 `karma-phantomjs-launcher@^1.0.4`，因此把早已废弃的 `phantomjs-prebuilt@2.1.16` 拖入安装链路。
2. **`phantomjs-prebuilt` 解压异常与 POSIX `make` 缺失**：`phantomjs-prebuilt@2.1.16` 的 `install.js`（L277–285）使用旧版 `extract-zip@^1.6.5` 解压 `phantomjs-2.1.1-windows.zip`。在 Windows + Node `v26.13.1` 下，打印 `Extracting zip contents` 后安装未走到 `exit(0)`（L99 将 `validExit` 置为 `true`），进程退出时触发 `process.on('exit')`（L34–41）输出 `Install exited unexpectedly` 并以 `exit(1)` 中止整个 `npm ci`。此外，即便绕过 `phantomjs-prebuilt`，`selectize-for-espo` 的 `build` 脚本调用的也是原生 Windows 缺失的 POSIX `make`。
3. **`--ignore-scripts` 破坏 `bullbone` 构建产物**：`bullbone` 的 `dist/` 不提交在 git 仓库中，完全依赖 `prepare` 脚本构建；`--ignore-scripts` 跳过该脚本及根 `postinstall`，导致 `node_modules/bullbone/dist/bullbone.d.ts` 缺失，进而触发 10 条 `TS2307` 及大量级联类型错误。

### 2.3 零侵入绕法

- **PHP 后端回归测试（Unit / Integration / PHPStan）完全绕过 `npm ci` 与 `grunt test`**：
  - 使用 `scripts/qa/run-regression.ps1`（内部调用 `scripts/qa/common.ps1` 中的 `Build-QaEspoPackage`）以纯 PowerShell 干净组装 `build/EspoCRM-<version>`，零依赖 Node/npm/Grunt：
    ```pwsh
    # 仅跑 PHPUnit 单元测试（无需 MariaDB / npm / Grunt）
    pwsh -File scripts/qa/run-regression.ps1 -Suite unit -SkipInstallSmoke

    # 跑 QA 集成回归套件（纯 PowerShell 组装 build/EspoCRM-10.1.4 + 独立 MariaDB 3307）
    pwsh -File scripts/qa/run-regression.ps1 -Suite qa-regression
    ```
- **若确需验证前端构建或 `tsc` 类型检查**：
  - 将完整前端构建与 `npx tsc --noEmit` 放在 Linux / WSL / CI 容器中执行；若必须在 Windows 上本地检查，可在 `npm ci --ignore-scripts` 后单独构建 `node_modules/bullbone` 的 `dist/`（注意不修改仓库 `package.json`）。

### 2.4 验证方式

#### 验证陷阱存在（Before）

```pwsh
# 前置条件：先执行 npm ci --ignore-scripts --no-audit --no-fund 使 node_modules/ 就绪
# 1) 确认根 package-lock.json 不含 phantomjs，但 selectize 依赖触发 build + karma-phantomjs-launcher
@(Select-String -Path package-lock.json -Pattern 'phantomjs').Count
Select-String -Path node_modules/selectize/package.json -Pattern '"build"|karma-phantomjs-launcher'

# 2) 确认 --ignore-scripts 后 bullbone/dist 缺失且 tsc 报 TS2307
Test-Path node_modules/bullbone/dist/bullbone.d.ts
$tscOut = npx tsc --noEmit 2>&1; $tscExit = $LASTEXITCODE
"tsc exit=$tscExit, totalErrors=$(@($tscOut -match 'error TS').Count), bullboneTS2307=$(@($tscOut -match "TS2307: Cannot find module 'bullbone'").Count)"
```

- **期望输出（Before）**：
  - `package-lock.json` 命中数：`0`；`node_modules/selectize/package.json` 命中 `"karma-phantomjs-launcher": "^1.0.4"`（L58）与 `"build": "make"`（L74）
  - `Test-Path node_modules/bullbone/dist/bullbone.d.ts`：`False`
  - `tsc exit=2, totalErrors=1159, bullboneTS2307=10`

#### 验证零侵入绕法生效（After）

```pwsh
# 1) 验证纯 PowerShell 打包完全不依赖 npm ci / grunt（在子作用域执行避免污染当前 Shell 状态，并自动清理临时目录）
& {
    . .\scripts\qa\common.ps1
    $probePkg = 'D:\learn-data\.tmp\verify-trap1-pkg'
    try {
        $built = Build-QaEspoPackage -DestinationDir $probePkg -Force
        "bootstrap=$(Test-Path (Join-Path $built 'bootstrap.php')) | $((Select-String (Join-Path $built 'application\Espo\Resources\defaults\config.php') -Pattern "'version'\s*=>").Line.Trim())"
    } finally {
        Remove-Item -LiteralPath $probePkg -Recurse -Force -ErrorAction SilentlyContinue
    }
}

# 2) 验证 PHP 后端单元回归原生直跑通过
D:\learn-data\tools\php\php.exe vendor/bin/phpunit tests/unit | Select-Object -Last 4
"phpunit exit=$LASTEXITCODE"
```

- **期望输出（After）**：
  - `bootstrap=True | 'version' => '10.1.4',`（退出码 `0`，无任何 `npm`/`grunt`/`tar` 调用）
  - `OK (1848 tests, 4406 assertions)`，`phpunit exit=0`（注：`1,848` 为 `ai-lab/qa` 基线 `059978f78c` `HEAD` 的单元测试总数；其他分支/提交随新增单测变动，如 `hardening` 提交为 `1,878` 个用例，与 [`docs/QA.md`](./QA.md) 一致）

---

## 3. 问题 2：`Gruntfile.js` 在构建测试包时强依赖 POSIX `find` 与 `chmod`

### 3.1 复现证据与代码定位

`Gruntfile.js` 的测试打包链路为 `test`（L606–610）→ `offline-test`（L555–564）→ `offline`（L541–553），在拷贝完 `build/EspoCRM-<version>` 后无条件执行 `chmod-folders`（L550）与 `chmod-multiple`（L551）：

- **`Gruntfile.js` L358–363（`chmod-folders`）**：
  ```js
  grunt.registerTask('chmod-folders', () => {
      cp.execSync(
          "find . -type d -exec chmod 755 {} +",
          {cwd: 'build/EspoCRM-' + version}
      );
  });
  ```
- **`Gruntfile.js` L365–456（`chmod-multiple`）**：
  - L424–429：按文件扩展名循环执行 ``find ${path} -type f -iname "${name}" -exec chmod 644 {} +``
  - L432–448：逐项执行 ``chmod 755 ${item}``（只读目录列表）与 ``chmod 775 ${item}``（可写目录列表）
  - L450–455：执行 ``find bin -type f -exec chmod 755 {} +``
- **关联定位**：`Gruntfile.js` L470–476 的 `unit-tests-run` / `integration-tests-run` 直接调用 `cp.execSync("vendor/bin/phpunit ./tests/...")`（未加 `php ` 前缀）。

本机默认 `PATH` 下 `where.exe` 与 `cmd.exe` 实测报错：

```text
> where.exe find
C:\Windows\System32\find.exe
(exit code = 0)

> where.exe chmod
INFO: Could not find files for the given pattern(s).
(exit code = 1)

> cmd.exe /c "find . -type d -exec chmod 755 {} +"
FIND: Parameter format not correct
(exit code = 2)

> cmd.exe /c "chmod 755 ."
'chmod' is not recognized as an internal or external command,
operable program or batch file.
(exit code = 1)

> cmd.exe /c "vendor/bin/phpunit --version"
'vendor' is not recognized as an internal or external command,
operable program or batch file.
(exit code = 1)
```

### 3.2 根因分析

1. Node.js `cp.execSync()` 在 Windows 上默认通过 `cmd.exe /c` 执行命令。
2. Windows 默认 `PATH` 中的 `find` 解析为 `C:\Windows\System32\find.exe`（Windows 文本搜索工具），无法解析 GNU `find` 的 `-type d -exec ...` 参数（返回 `exit=2`）。
3. Windows 原生不提供 `chmod` 命令（返回 `exit=1`）。
4. `cmd.exe` 将正斜杠路径 `vendor/bin/phpunit` 解析为命令名 `vendor` 加参数 `/bin/phpunit`，因此 `Gruntfile.js` L470–476 在 Windows 下同样无法直接执行；回归脚本应始终显式使用 `php vendor/bin/phpunit ...`。

### 3.3 零侵入绕法

1. **方案 ①（推荐，零依赖、零侵入）**：使用 `scripts/qa/common.ps1` 中的 `Build-QaEspoPackage`（由 `scripts/qa/run-regression.ps1` 自动调用），通过纯 PowerShell + Windows 原生 `robocopy.exe` 精确复刻 `Gruntfile.js` 构建规则并跳过 POSIX `chmod`：
   - 对照 `copy:backend`（L232–260）与 `copy:frontend`（L214–228）复制后端目录、根 PHP 脚本、`data/.data` 与前端静态目录；
   - 对照 `clean:beforeFinalTest`（L136–145、L174）清理 `custom/Espo/Custom`（保留 `.htaccess`）、`install/config.php` 与 `client/custom` 非 `modules` 内容；
   - 对照 `replace:version`（L270–286）将 `application/Espo/Resources/defaults/config.php`（L57）中的 `'version' => '@@version'` 替换为 `package.json`（L3）的版本号 `10.1.4`，并对照 `replace:dev`（L287–302）剥离 `.htaccess` 中的 `# {#dev}...{/dev}` 块；
   - 刷新 `application/` 目录时间戳以便 `Tester.php` 识别全新构建，写入 `build/EspoCRM-<version>/.qa-build-meta.json` 清单（记录 `headSha`、`treeHash`、`dirtyAppInstall`、`dirtySignature`、`composerLockHash`、`vendorInstalledHash`、`isOverlay`、`builtAtUtc`，供 `run-regression.ps1`、`http-smoke.ps1`、`run-live-repros.ps1` 与 `verify-change.ps1` 精准判定是否过期、闭失败拦截覆盖包并配合 `build/EspoCRM-<version>.qa-head-backup-*` 中断自恢复），完全跳过 `chmod-folders` / `chmod-multiple`，且全程不依赖 `Node.js`、`npm`、`Grunt` 或 `tar`。
2. **方案 ②（仅当必须执行 `grunt` 时）**：在 Git Bash 中运行，或仅在当前临时 PowerShell 会话将 `C:\Program Files\Git\usr\bin`（本机已确认含 GNU `find.exe` 与 `chmod.exe`）**前置**到 `C:\Windows\System32` 之前：
   ```pwsh
   $env:PATH = "C:\Program Files\Git\usr\bin;$env:PATH"
   ```
   > 注意：**切勿永久修改 Windows 全局 `PATH`**，否则会破坏依赖 `System32\find.exe` 的系统批处理脚本；且需规避 `grunt test` 中的 `npm-install`（见问题 1）。

### 3.4 验证方式

#### 验证陷阱存在（Before）

```pwsh
where.exe find
cmd.exe /c "find . -type d -exec chmod 755 {} +"; "find-chmod exit=$LASTEXITCODE"
cmd.exe /c "chmod 755 ."; "chmod exit=$LASTEXITCODE"
```

- **期望输出（Before）**：
  - `C:\Windows\System32\find.exe`
  - `FIND: Parameter format not correct` → `find-chmod exit=2`
  - `'chmod' is not recognized as an internal or external command...` → `chmod exit=1`

#### 验证零侵入绕法生效（After）

```pwsh
# 方案 ① 验证：纯 PowerShell 组装干净包（子作用域执行、无需 GNU find/chmod，测试完自动清理）
& {
    . .\scripts\qa\common.ps1
    $probeDir = 'D:\learn-data\.tmp\verify-trap2-pkg'
    try {
        $pkg = Build-QaEspoPackage -DestinationDir $probeDir -Force
        $cfg = Join-Path $pkg 'application\Espo\Resources\defaults\config.php'
        "pkg=$pkg | hasBootstrap=$(Test-Path (Join-Path $pkg 'bootstrap.php')) | hasPlaceholder=$([bool](Select-String $cfg -Pattern '@@version')) | $((Select-String $cfg -Pattern "'version'\s*=>").Line.Trim())"
    } finally {
        Remove-Item -LiteralPath $probeDir -Recurse -Force -ErrorAction SilentlyContinue
    }
}

# 方案 ② 验证：临时前置 Git\usr\bin 后 GNU find/chmod 在独立空目录执行成功（自动恢复 PATH）
$savedPath = $env:PATH
$chmodProbe = 'D:\learn-data\.tmp\verify-trap2-chmod'
New-Item -ItemType Directory -Path $chmodProbe -Force | Out-Null
try {
    $env:PATH = "C:\Program Files\Git\usr\bin;$env:PATH"
    "first-find=$((where.exe find | Select-Object -First 1)) | first-chmod=$((where.exe chmod | Select-Object -First 1))"
    Push-Location $chmodProbe
    cmd.exe /c "find . -type d -exec chmod 755 {} +"; "gnu-find-chmod exit=$LASTEXITCODE"
} finally {
    Pop-Location
    $env:PATH = $savedPath
    Remove-Item -LiteralPath $chmodProbe -Recurse -Force -ErrorAction SilentlyContinue
}
```

- **期望输出（After）**：
  - 方案 ①：`hasBootstrap=True | hasPlaceholder=False | 'version' => '10.1.4',`（本机实测约 `1.8s` 完成，`exit=0`）
  - 方案 ②：`first-find=C:\Program Files\Git\usr\bin\find.exe | first-chmod=C:\Program Files\Git\usr\bin\chmod.exe`，`gnu-find-chmod exit=0`

---

## 4. 问题 3：`tests/integration/Core/Tester.php` 在 Windows 下误判 Shell 能力并静默执行 POSIX `rm -rf` / `cp -r`

### 4.1 复现证据与代码定位

集成测试引导器 `tests/integration/Core/Tester.php` 关键执行链路如下（含上游基线问题分支与本分支 `ai-lab/qa` 的原生 Windows 增强）：

- **默认目录属性**（L72–73）：`private string $buildPath = 'build'`、`private string $installPath = 'build/test'`（本分支另支持通过 `TEST_INSTALL_PATH` / `TEST_CONFIG_PATH` 隔离双 Worker 目录与配置）。
- **`changeDirToBase()`**（L435–458）：通过 `DIRECTORY_SEPARATOR` 规范化路径并兼容 Windows 盘符根目录与大小写不敏感匹配。
- **`install()`**（L474–582）：
  - L480–484：调用 `Utils::getLatestBuiltPath($this->buildPath)`（`tests/integration/Core/Utils.php` L42–71）查找 `build/EspoCRM-<version>`，找不到则抛 ``Espo build is not found. Run `grunt test`.``。
  - L526–528：若目标测试安装目录不存在则先创建空目录。
  - L534：调用 `$this->reset($fileManager, $latestEspoDir)`。
  - L538–543：`chdir($this->installPath)` 后检查 `file_exists('bootstrap.php')`，不存在则抛 `RuntimeException("Could not read bootstrap.php.")`。
- **`reset()`**（`tests/integration/Core/Tester.php` L826–859）：
  ```php
  if ($fullReset) {
      $this->clearInstallState();

      $copySucceeded = false;

      if ($this->mirrorWithWindowsRobocopy($latestEspoDir, $this->installPath)) {
          $copySucceeded = true;
      } elseif (DIRECTORY_SEPARATOR !== '\\' && $this->isShellEnabled()) {
          // POSIX-only: exec rm -rf + cp -r with exit-code checks
          ...
      } else {
          $removed = $fileManager->removeInDir($this->installPath);
          $copySucceeded = $removed && $fileManager->copy($latestEspoDir, $this->installPath, true);
      }

      if (!$copySucceeded) {
          throw new RuntimeException(
              "Failed to reset install directory '$this->installPath' from '$latestEspoDir'."
          );
      }
      ...
  }
  ```
  > 注：上游基线（`059978f78c`）既不含 `mirrorWithWindowsRobocopy()` 也不含 `DIRECTORY_SEPARATOR !== '\\'` 保护，会直接进入 `isShellEnabled()` 分支并触发下方所述故障；本分支 `ai-lab/qa` 在 Windows 下优先通过 `robocopy.exe /MIR /MT:8` 完成镜像重置，若 `proc_open` 或 `robocopy.exe` 不可用则**直接回落到纯 PHP `FileManager`**（绝不走 POSIX `rm -rf`/`cp -r` 分支，也无需 `Git\usr\bin` 或 `-d disable_functions=shell_exec`）。
- **`isShellEnabled()`**（`tests/integration/Core/Tester.php` **L1083–1096**）：
  ```php
  private function isShellEnabled(): bool
  {
      if (!function_exists('exec') || !is_callable('shell_exec')) {
          return false;
      }

      $result = shell_exec("echo test");

      if (empty($result)) {
          return false;
      }

      return true;
  }
  ```

上游基线在本机 PHP `8.4.28` 默认 Windows `PATH`（未包含 `Git\usr\bin` 且未走 `robocopy` 快速路径）下的实测输出：

```text
isShellEnabled=true (echo bytes=5, hex=746573740a)
'rm' is not recognized as an internal or external command,
operable program or batch file.
'cp' is not recognized as an internal or external command,
operable program or batch file.
bootstrap_exists=false
```

### 4.2 根因分析

1. **Shell 能力误判**：Windows 下 PHP `shell_exec()` 通过 `cmd.exe /c` 执行命令并以文本模式管道读取 stdout。`cmd.exe /c "echo test"` 合法执行，PHP 收到非空字符串 `"test\n"`（5 字节，`0x746573740a`），致使 `isShellEnabled()`（L1083–1096）误判当前系统支持 POSIX Shell 并返回 `true`。
2. **上游基线 POSIX 命令静默失败**：在未修改的上游基线（`059978f78c`，无 `mirrorWithWindowsRobocopy()` 与 `DIRECTORY_SEPARATOR !== '\\'` 保护）中，`reset()` 会进入 `isShellEnabled()` 分支并向 `cmd.exe` 下发 POSIX 命令 `rm -rf "build/test"` 与 `cp -r "build/EspoCRM-10.1.4" "build/test"`。默认 Windows `PATH` 不含 `rm`/`cp`，且 PHP `shell_exec()` 只返回 stdout、不检查退出码也不抛异常，因此这两步操作**完全静默失败**（返回值均为 `NULL`）。（在 `ai-lab/qa` 中，即使 `proc_open` 或 `robocopy.exe` 不可用，因 `DIRECTORY_SEPARATOR !== '\\'` 守卫也会直接落入纯 PHP `FileManager`，绝不触发该分支。）
3. **直接后果与边界风险**：
   - **首次运行**：`build/test` 在 L527 被建为空目录，`cp -r` 未复制任何文件，L541–543 立刻抛出 `RuntimeException("Could not read bootstrap.php.")`。
   - **后续 `fullReset`**：旧 `build/test` 既未删除也未更新，后续用例静默运行在脏状态之上。
   - **文件锁嵌套复制风险**：即便 `PATH` 含 `rm`/`cp`，若 Windows 文件句柄锁导致 `rm -rf "build/test"` 删除失败但随后 `cp -r` 执行成功，因目标目录仍存在，`cp -r` 会把构建树错误嵌套复制到 `build/test/EspoCRM-10.1.4/`。

### 4.3 绕法与本分支基建修复

#### ① 已在 `ai-lab/qa` 落地的 Windows 原生修复（`tests/integration/Core/Tester.php` L826–859）

`Tester::reset()` 在 Windows 下优先调用 `mirrorWithWindowsRobocopy()`，通过 `proc_open` 数组参数（零 Shell 转义风险，stdout/stderr 重定向至 `NUL`）执行原生多线程 `robocopy.exe /MIR /MT:8 /R:2 /W:1`（退出码 `0..7` 视为成功），既彻底规避了 `rm -rf`/`cp -r` 误判与嵌套目录风险，又将 `fullReset` 复制耗时从 MSYS2 `cp -r` 的 ~5.8s 降至 ~2.7s；同时 POSIX `rm -rf`/`cp -r` 分支已通过 `DIRECTORY_SEPARATOR !== '\\'` 严格隔离为非 Windows 专用，Windows 上 `robocopy` 不可用时**自动直接回退纯 PHP `FileManager`**（无需 `Git\usr\bin` 或 `-d disable_functions=shell_exec`，QA 脚本亦不再注入该选项或对缺少 `rm.exe`/`cp.exe` 告警）。

#### ② 仅面向未修改上游基线（`059978f78c`）的手工绕法（`ai-lab/qa` 无需使用）

- **绕法 A（仅未修改上游：追加 `Git\usr\bin` 到当前会话 `PATH` 末尾）**：
  ```pwsh
  $env:PATH = "$env:PATH;C:\Program Files\Git\usr\bin"
  ```
  - 说明：与问题 2 需要“前置”以覆盖 `System32\find.exe` 不同，Windows 原生不含 `rm.exe`/`cp.exe`，此处**追加到末尾**既可让未修改上游的 `Tester.php` 正常执行 `rm -rf`/`cp -r`，又避免遮蔽 `C:\Windows\System32\find.exe`。
- **绕法 B（仅未修改上游：零 Git 依赖，CLI 禁用 `shell_exec` 触发纯 PHP 回退）**：
  ```pwsh
  # 仅针对未修改上游 Tester.php 手工直跑集成测试；ai-lab/qa 无需此参数
  D:\learn-data\tools\php\php.exe -d disable_functions=shell_exec vendor/bin/phpunit tests/integration
  ```
  - 说明：实测 PHP `8.4.28` 支持在 CLI 参数中传入 `-d disable_functions=shell_exec`，令未修改上游 `is_callable('shell_exec')` 返回 `false`，从而走 EspoCRM 自带的跨平台纯 PHP 实现 `FileManager::removeInDir()` 与 `FileManager::copy()`。
- **辅助清理**：`run-regression.ps1` 在每轮集成测试前会先用 PowerShell 清理端口/PID 隔离目录 `build/test-<DbPort>-p<PID>`（或 `build/test-<DbPort>-p<PID>-w{1,2}`）并始终通过每轮独立 `TEST_CONFIG_PATH` 驱动 `Tester.php`（完全隔离且绝不改写仓库根目录 `tests/integration/config.php`）。若手工预置 `build/test` 并同步 `lastModifiedTime` 仅能走增量清理，但声明 `fullReset` 的用例仍会强制进入全量重置分支，故在 `ai-lab/qa` 中由原生 `robocopy` + `FileManager` 自动保障。

### 4.4 验证方式

以下脚本在 `D:\learn-data\.tmp` 的隔离临时目录中一次性对比 **Before（触发陷阱）**、**After 绕法 A（追加 `Git\usr\bin`）** 与 **After 绕法 B（`-d disable_functions=shell_exec` 纯 PHP 回退）**，零改动仓库文件并自动清理：

```pwsh
$php = 'D:\learn-data\tools\php\php.exe'
$tmp = 'D:\learn-data\.tmp\verify-trap3-' + [Guid]::NewGuid().ToString('N').Substring(0,8)
$src = Join-Path $tmp 'src-build'; $dstA = Join-Path $tmp 'test-a'; $dstB = Join-Path $tmp 'test-b'
New-Item -ItemType Directory -Path $src, $dstA, $dstB -Force | Out-Null
Set-Content -Path (Join-Path $src 'bootstrap.php') -Value '<?php // probe'
Set-Content -Path (Join-Path $dstB 'stale.txt') -Value 'stale'
$srcP = $src.Replace('\','/'); $dstAP = $dstA.Replace('\','/'); $dstBP = $dstB.Replace('\','/')

$probeShell = @'
$r = shell_exec("echo test");
$en = function_exists('exec') && is_callable('shell_exec') && !empty($r);
echo 'isShellEnabled=' . ($en ? 'true' : 'false') . ' (bytes=' . strlen((string)$r) . ', hex=' . bin2hex((string)$r) . ')' . PHP_EOL;
shell_exec('rm -rf "' . $argv[2] . '"');
shell_exec('cp -r "' . $argv[1] . '" "' . $argv[2] . '"');
echo 'bootstrap_exists=' . (file_exists($argv[2] . '/bootstrap.php') ? 'true' : 'false') . PHP_EOL;
'@

$probePhpFallback = @'
require 'vendor/autoload.php';
$en = function_exists('exec') && is_callable('shell_exec');
echo 'isShellEnabled=' . ($en ? 'true' : 'false') . PHP_EOL;
$fm = new Espo\Core\Utils\File\Manager();
$fm->removeInDir($argv[2]);
$fm->copy($argv[1], $argv[2], true);
echo 'stale_exists=' . (file_exists($argv[2] . '/stale.txt') ? 'true' : 'false') . PHP_EOL;
echo 'bootstrap_exists=' . (file_exists($argv[2] . '/bootstrap.php') ? 'true' : 'false') . PHP_EOL;
'@

$savedPath = $env:PATH
try {
    Write-Output '--- [BEFORE] Default Windows PATH ---'
    & $php -r $probeShell -- $srcP $dstAP

    Write-Output '--- [AFTER A] Append Git\usr\bin to session PATH ---'
    $env:PATH = "$env:PATH;C:\Program Files\Git\usr\bin"
    "where-find=$((where.exe find | Select-Object -First 1)) | where-rm=$((where.exe rm | Select-Object -First 1))"
    & $php -r $probeShell -- $srcP $dstAP

    Write-Output '--- [AFTER B] -d disable_functions=shell_exec (pure PHP FileManager) ---'
    $env:PATH = $savedPath
    & $php -d disable_functions=shell_exec -r $probePhpFallback -- $srcP $dstBP
} finally {
    $env:PATH = $savedPath
    Remove-Item -LiteralPath $tmp -Recurse -Force -ErrorAction SilentlyContinue
}
```

- **期望输出（Before vs After，全部命令均以 `exit=0` 结束）**：
  - **`[BEFORE]`**：`isShellEnabled=true (bytes=5, hex=746573740a)`，stderr 报 `'rm'`/`'cp' is not recognized...`，**`bootstrap_exists=false`**（等价复现 `Tester.php` L541–543 抛出 `Could not read bootstrap.php.`）。
  - **`[AFTER A]`**：`where-find=C:\Windows\System32\find.exe | where-rm=C:\Program Files\Git\usr\bin\rm.exe`，`isShellEnabled=true`，**`bootstrap_exists=true`**。
  - **`[AFTER B]`**：`isShellEnabled=false`，**`stale_exists=false`**，**`bootstrap_exists=true`**。

---

## 5. Windows 下本地 PHP + MariaDB 独立跑回归的推荐约定

### 5.1 端口、数据库与目录隔离表

为避免与主开发工作区（`8080` / `3306`）或系统服务冲突，QA 回归固定使用以下隔离参数（与 `scripts/qa/common.ps1` 及 [`docs/QA.md`](./QA.md) 保持一致）。默认根目录优先级为：环境变量覆写（`ESPO_QA_TMP_ROOT` / `ESPO_QA_TOOLS_ROOT` / `ESPO_QA_CACHE_ROOT` / `COMPOSER_CACHE_DIR` / `COMPOSER_HOME`）→ 仅当 `D:\learn-data` 目录存在时采用 `D:\learn-data`（绝不只检查裸 `D:\`，避免光驱/恢复/媒体分区误劫持）→ 否则回落至 `<repo>\build\.qa-local`：

| 资源项 | QA 推荐值 | 说明 |
|---|---|---|
| QA HTTP 冒烟服务 | `127.0.0.1:8081` | 独立于主开发 `8080`，仅在安装冒烟期间短暂启动并回收 |
| QA 独立 MariaDB | `127.0.0.1:3307` | 独立于默认 `3306`，首参显式 `--defaults-file=<TmpRoot>\espocrm-qa-mariadb-3307.ini` 并强制设置 `default-time-zone=+00:00`；MariaDB 11.4+ 客户端自动传入 `--no-defaults --skip-ssl`，完全隔离 3306 配置并避免误清开发库 |
| 集成测试 Schema | `espocrm_qa_test`（单 Worker）<br>`espocrm_qa_test_w1` / `espocrm_qa_test_w2`（`-Workers 2`） | 由 `tests/integration/config-env.php`（L30–40）`TEST_DATABASE_*` 环境变量注入；单/双 Worker 另通过 `TEST_INSTALL_PATH=build/test-<DbPort>-p<PID>[-w{1,2}]` 与每轮 `TEST_CONFIG_PATH` 完全隔离 |
| 安装冒烟 Schema | `espocrm_qa_install` | 独立于集成测试库，用于验证真实 `Installer` 全流程 |
| MariaDB 数据目录 | `D:\learn-data\.tmp\espocrm-qa-mariadb-data[-<DbPort>]` | 落在默认临时区（无 `D:\learn-data` 时为 `<repo>\build\.qa-local\.tmp\...`，非默认端口自动追加 `-<DbPort>`），便于一键重建与销毁 |
| 安装冒烟目录 | `D:\learn-data\.tmp\espocrm-qa-install-smoke[-<HttpPort>]-p<PID>-<runId>`（HTTP 冒烟：`espocrm-qa-http-smoke[-<HttpPort>]-p<PID>-<runId>`） | 从干净构建包镜像复制后执行独立安装与 HTTP 探活（按端口、PID 与运行 ID 隔离，防并发安装目录碰撞，并在 `finally` 清理） |
| 失败现场目录 | `D:\learn-data\.tmp\espocrm-qa-artifacts\<runId>\` | 留存日志、JUnit XML、MariaDB 错误日志与 schema dump |
| 本地工具链目录 | `D:\learn-data\tools\php` / `composer` / `mariadb` | 绿色便携部署，由 `Resolve-QaToolchain` 自动发现；`node` / `npm` / `grunt` / `tar` **非 QA 脚本依赖** |

> **Windows 平台 MariaDB 关键约束：**
> 1. **MariaDB 11.4+ 必选 `--skip-ssl`**：MariaDB 11.4+ 的 `mariadb.exe` / `mariadb-admin.exe` / `mariadb-dump.exe` 默认启用 `--ssl-verify-server-cert=ON`，直连未配证书的 `127.0.0.1:3307` 会因自签名/无 TLS 报错；`common.ps1` 的 `Get-QaMariaDbSslArgs` 已自动追加 `--skip-ssl`，手工用 `mariadb.exe` 调试时同样必须传 `--no-defaults --skip-ssl`。
> 2. **`Assert-QaDbRequirements` 8 项数据库硬校验与仅客户端 `-UseExistingDb` / `-CheckLiveDb` 支持**：`Start-QaMariaDb` 强制写入 `default-time-zone=+00:00`、`character-set-server=utf8mb4`、`max_allowed_packet=64M`、`default-storage-engine=InnoDB`、`transaction-isolation=REPEATABLE-READ` 与 `sql-mode=STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION` 并启动后立即调用 `Assert-QaDbRequirements`（本地托管 MariaDB 初始化须存在 `mariadb-install-db.exe` / `mysql_install_db.exe`，因 `mariadbd.exe` 不支持 `--initialize-insecure`）；若通过 `-UseExistingDb` 复用外部 DB，全部 5 个数据库脚本均调用 `Assert-QaDbRequirements -RequiredSchemas <activeSchemas>`（`run-regression.ps1` 同步通过 `check-env.ps1 -CheckLiveDb -RequiredDbNames <activeSchemas>` → `check-env.php --db-names=<csv>`）仅对本次实际使用的目标 Schema 强制校验版本（MariaDB `>=10.6.0` / MySQL `>=8.0.0`）、UTC（`default-time-zone=+00:00`）、`utf8mb4`、`max_allowed_packet >= 16M`、`InnoDB` 为**默认存储引擎**（`InnoDB=DEFAULT` 且 `default_storage_engine=InnoDB`，因 EspoCRM `Schema\Builder` 建表不带 `ENGINE=InnoDB`）、`transaction_isolation`（通过 `SHOW SESSION VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation')` 兼容 MariaDB 10.6–11.0 `tx_isolation` 与 MariaDB 11.1+ / MySQL 8.0+ `transaction_isolation`，须为 `REPEATABLE-READ` 或 `READ-COMMITTED`，拒绝 `SERIALIZABLE`/`READ-UNCOMMITTED`）、严格且兼容的 `sql_mode`（须含 `STRICT_TRANS_TABLES`/`STRICT_ALL_TABLES`/`TRADITIONAL` 且不含 `ANSI_QUOTES` / `NO_BACKSLASH_ESCAPES`）以及完整 DML/DDL 权限（`ALL PRIVILEGES` 或显式 `SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX`，并按序解析 MySQL 8.0 `partial_revokes` 输出的 `REVOKE ... FROM` 行，未传自定义 Schema 时默认校验 5 个 QA Schema）。在仅安装了 `mariadb.exe`/`mysql.exe` 客户端而无本地 `mariadbd.exe`（或本机旧版 `mysqld.exe`/`mariadbd.exe` 不满足版本要求）的 CI/远程主机上使用 `-CheckLiveDb`/`-UseExistingDb` 时，`check-env.ps1` 会将本地服务端二进制记为非阻塞 `WARN`，同时保持客户端二进制与全部 8 项实时 DB 校验为 `FAIL` 硬门禁。
> 3. **Windows Job Object / 单会话生命周期约束**：在自动化执行器、CI Runner 或 Agent Shell 中，每次命令调用通常受 Windows Job Object（`KILL_ON_JOB_CLOSE`）管控，前一条命令后台启动的 `mariadbd.exe` 会在命令退出时被自动终止。因此**必须在同一次 Shell 调用内完成 MariaDB 启动、测试执行与停止**（直接交由 QA 脚本托管即可），勿拆成跨会话后台启动再传 `-UseExistingDb`（除非外部库是独立的 Windows 系统服务）。

当 `tests/integration/config.php` 不存在且 `TEST_DATABASE_NAME` 非空时，`Tester::getTestConfigData()`（L242–261，环境变量回退分支 L246–250）会自动加载 `tests/integration/config-env.php`（L30–40）：

```pwsh
$env:TEST_DATABASE_PLATFORM = 'Mysql'
$env:TEST_DATABASE_CHARSET  = 'utf8mb4'
$env:TEST_DATABASE_HOST     = '127.0.0.1'
$env:TEST_DATABASE_PORT     = '3307'
$env:TEST_DATABASE_NAME     = 'espocrm_qa_test'
$env:TEST_DATABASE_USER     = 'root'
$env:TEST_DATABASE_PASSWORD = ''
```

### 5.2 缓存与临时目录重定向（避免写满 C 盘）

Composer 依赖包、npm 缓存、MariaDB 临时表及 PHPUnit/构建中间文件体量较大，手工运行会话务必重定向至 D 盘（`scripts/qa/common.ps1` 的 `Invoke-QaComposer` 已自动设置 Composer 缓存变量）：

```pwsh
$env:TEMP               = 'D:\learn-data\.tmp'
$env:TMP                = 'D:\learn-data\.tmp'
$env:TMPDIR             = 'D:\learn-data\.tmp'
$env:COMPOSER_CACHE_DIR = 'D:\learn-data\.cache\composer'
$env:COMPOSER_HOME      = 'D:\learn-data\.cache\composer-home'
$env:npm_config_cache   = 'D:\learn-data\.cache\npm'
```

> 实测提示：本机默认 Shell 中 `TEMP`/`TMP` 与 `npm_config_cache` 已指向 D 盘，但 `COMPOSER_CACHE_DIR` 与 `COMPOSER_HOME` 默认为空；手工执行 `composer install` 前务必先导出这两个变量，防止回落写入 `%LOCALAPPDATA%\Composer`。QA 执行器也会在运行期为子进程同步注入每轮隔离的 `TEMP`/`TMP`/`TMPDIR`。

#### 5.2.1 环境变量与 `--db-host` / `-DbHost` 主机护栏契约

| 变量 / 参数 | 消费位置 | 说明与安全约束 |
|---|---|---|
| `ESPO_PHP_BIN`、`ESPO_COMPOSER_BIN`、`ESPO_MARIADB_BIN_DIR` | `scripts/qa/common.ps1`（`Resolve-QaToolchain`） | 显式覆写 PHP、Composer 与 MariaDB 二进制路径（优先级仅次于命令行参数 `-PhpBin`/`-ComposerBin`/`-MariaDbBinDir`） |
| `ESPO_QA_DB_PASSWORD` | PHP CLI：`check-env.php`、`install-app.php`、`verify-live-bugs.php`；PowerShell 包装：`check-env.ps1`、`common.ps1` | PHP CLI 直调未显式传 `--db-password` / `--no-db-password` 时回退读取该环境变量（`--db-password=` 覆盖为空密码）；PowerShell 包装脚本（`check-env.ps1`、`common.ps1` 等）按 `-DbPassword` 注入并在省略 `-DbPassword` 时主动清除 `ESPO_QA_DB_PASSWORD` / 传 `--no-db-password`，防止宿主机凭据串库 |
| `ESPO_QA_ADMIN_PASSWORD` | `install-app.php`、`verify-live-bugs.php` | 安装与活复现管理员密码环境变量回退（未显式传 `--admin-password` 时生效）；为空或纯空白时闭失败抛 `InvalidArgumentException` |
| `MYSQL_PWD` | `check-env.php`、`common.ps1` 与全部 MariaDB QA 执行器 | 仅在调用 MariaDB 客户端进程期间局部注入凭据（避免命令行暴露 `-p...`），`finally` 内严格恢复或清除；`check-env.php` 亦支持在未传 `--db-password` 且未设 `ESPO_QA_DB_PASSWORD` 时回退读取 |
| `TEST_DISABLE_CLEAN_SNAPSHOT` | `tests/integration/Core/Tester.php` | 设为 `'1'`/`'true'`/`'yes'`/`'on'` 时禁用干净库快照缓存，用于排查集成测试 Schema 状态问题 |
| `ESPO_QA_OVERRIDE_APP_DIR`、`ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR`、`ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS` | `scripts/qa/repro-bootstrap.php`（由 `verify-change.ps1` / `verify-repro.ps1` 隔离管理） | 通过 `-d auto_prepend_file=scripts/qa/repro-bootstrap.php` 在 `class-aliases.php` 之前重写 `Espo\`、`Espo\Custom\`、`Espo\Modules\` 与 `tests\integration\` 自动加载（预加载仓库 `Espo\*` 类时闭失败抛 `RuntimeException`）；`ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS` 接收 JSON 字符串数组（以 `[` 开头时按严格 JSON list 解析，拒绝 `{...}` JSON 对象、非字符串元素、空串/仅前缀项与 `..` 穿越路径，畸形直接闭失败抛 `RuntimeException`）或 `;`/换行分隔路径列表（同样拒绝空/仅前缀/穿越项）并在跨分支验证中按大小写无关拦截已删/未追踪集成测试支持类（`verify-repro.ps1` 亦在 `try/finally` 中显式清除并恢复） |
| `QA_CHECK_ENV_LIB_ONLY` | `scripts/qa/check-env.php`（PHP 常量 `define('QA_CHECK_ENV_LIB_ONLY', true)`） | 纯库模式加载守卫：导入辅助函数（如 `qaIsSafeDbHost()`、`qaValidatePemCaBundleDir()`）而不执行 CLI 自检，且在 `defined`/`constant`/`get_included_files` 被禁用且 `SCRIPT_FILENAME` 未设置时仍可靠生效 |
| `HTTP_PROXY`、`http_proxy`、`HTTPS_PROXY`、`https_proxy`、`ALL_PROXY`、`all_proxy`、`NO_PROXY`、`no_proxy` | `scripts/qa/http-smoke.ps1`、`scripts/qa/run-regression.ps1`、`scripts/qa/check-env.php`、`scripts/qa/repros/verify-live-bugs.php`、`tests/integration/Espo/QaRegression/AttachmentAndSettingsSecurityRegressionTest.php` | 宿主机存在代理环境变量时，PowerShell 回环探针（`http-smoke.ps1`、`run-regression.ps1`）经 `HttpClientHandler` `UseProxy = $false` 绕过代理；PHP 侧回环测试（`AttachmentAndSettingsSecurityRegressionTest.php` 与 `verify-live-bugs.php` `BUG-60 V2`）同时在 `putenv()`、`$_SERVER` 与 `$_ENV` 三层按大小写无关扫描并保留原键名大小写清除 `HTTP_PROXY`/`http_proxy`/`HTTPS_PROXY`/`https_proxy`/`ALL_PROXY`/`all_proxy`（防止 Guzzle 优先读取 `$_SERVER` 或 Windows 混合大小写键名如 `Http_Proxy`/`Https_Proxy`），注入 `NO_PROXY`/`no_proxy=127.0.0.1,localhost`，并在 `finally` 完整按原大小写恢复原值；`check-env.php` 强检 `putenv` 可用性并用原始 TCP 回环探针验证 |
| `--db-host` / `-DbHost` | `check-env.php`、`check-env.ps1`、`common.ps1`、`install-app.php`、`verify-live-bugs.php` | 全 5 处严格对齐：仅接受合法 **RFC 1123** ASCII 主机名（总长 `<= 253`、每段 `1..63`、末段非纯数字）、严格四段 IPv4（`0..255`，拒前导零/八进制 `0177.0.0.1`、简写 `127.1`、整数 `2130706433` 与越界段）或 **RFC 4291** IPv6（裸值或 `[...]`，拒 `%zone` 与 `:port`） |

### 5.3 PHP 8.4 运行时、扩展与 `php.ini` 清单

依据 `composer.json`（L8–19、L62、L68–77）、`composer.lock`（`lcobucci/jwt`、`php-amqplib/php-amqplib`、`phpoffice/phpspreadsheet`、`maennchen/zipstream-php`、`phpunit/phpunit`）、`application/Espo/Resources/defaults/systemConfig.php`（L279–305）及 `scripts/qa/check-env.php`，Windows QA 环境要求如下：

- **版本与架构基线**：
  - PHP：`>=8.4.0 <8.6.0` 且必须为 **64 位（x64，`PHP_INT_SIZE === 8`）**（`composer.json` L8；`systemConfig.php` L279 `'requiredPhpVersion' => '8.4.0'`；`composer.lock` 中 `maennchen/zipstream-php` 强要求 `php-64bit`；本机实测 `PHP 8.4.28 NTS VS17 x64`；`check-env.php` 对 32 位 PHP 直接报 `FAIL`）
  - 数据库：MariaDB `>=10.6.0`（`systemConfig.php` L304；本机实测 `MariaDB 11.4.14 LTS`，本地托管模式须同时具备服务端 `mariadbd.exe`/`mysqld.exe`、客户端 `mariadb.exe` 与 `mariadb-install-db.exe`——其中 MariaDB 10.6–10.11 以 `mysqld.exe` 命名时同样不支持 MySQL 的 `--initialize-insecure`，`check-env.ps1` 与 `Start-QaMariaDb` 均经共享 `Test-QaDaemonRequiresMariaDbInstallDb` 探测 `--version` 强制要求 `mariadb-install-db.exe`）或 MySQL `>=8.0.0`（L302）；若传 `-UseExistingDb` 连接外部实例，必须满足 8 项硬条件：固定无夏令时 UTC 时区（`default-time-zone=+00:00`，显式 `+00:00`/`UTC`/`Etc/UTC`/`Z` 或 `SYSTEM` 配 UTC `@@system_time_zone` 且偏移为 `0`，即使冬季偏移为 `0` 仍拒绝 `Europe/London`/`GMT Standard Time` 等含 DST 时区）、`character-set-server=utf8mb4`、`max_allowed_packet >= 16M`、`InnoDB` 为默认存储引擎（`InnoDB=DEFAULT` 且 `default_storage_engine=InnoDB`，因 EspoCRM 建表省略 `ENGINE=InnoDB`）、`transaction_isolation` 为 `REPEATABLE-READ` 或 `READ-COMMITTED`（拒绝 `SERIALIZABLE`/`READ-UNCOMMITTED`）、严格且兼容的 `sql_mode`（须包含 `STRICT_TRANS_TABLES`/`STRICT_ALL_TABLES`/`TRADITIONAL` 且不包含 `ANSI_QUOTES`/`NO_BACKSLASH_ESCAPES`）且当前账号具备覆盖本次实际目标 Schema 的完整 DML/DDL 权限（`ALL PRIVILEGES` 或显式 `SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX`，`check-env.ps1 -CheckLiveDb -RequiredDbNames` → `check-env.php --db-names` 与 `Assert-QaDbRequirements -RequiredSchemas` 对上述 8 项均报 `FAIL` / 抛错拦截，仅客户端主机缺失或旧版/不兼容本地 `mariadbd.exe`/`mysqld.exe` 在 `-CheckLiveDb` 下降为非阻塞 `WARN`；省略 `-UseExistingDb` 时由 `Start-QaMariaDb` 自动配齐 `64M` / `utf8mb4` / UTC / `default-storage-engine=InnoDB` / `transaction-isolation=REPEATABLE-READ` / 严格 `sql-mode` 并经 `Assert-QaDbRequirements` 复验）
- **必选 PHP 扩展（27 项，与 `scripts/qa/check-env.php` `$requiredExtensions` 及 `composer.lock` 全量非 `provide` 硬依赖一致）**：
  - `composer.json`（L9–19）声明：`openssl`（`openssl_encrypt`/`openssl_decrypt`/`openssl_random_pseudo_bytes`/`openssl_pkey_get_private`/`openssl_pkey_get_public`/`openssl_pkey_get_details`/`openssl_sign`/`openssl_verify` 均不可被 `disable_functions` 禁用）、`json`、`zip`（**需具备 `\ZipArchive` 且未被 `disable_classes` 禁用**，供 `Pdf\MassService` ZIP 校验与 `AttachmentAndSettingsSecurityRegressionTest` 使用；`check-env.php` 主动校验）、`gd`（**需支持 FreeType / `imagettftext` 与 PNG/JPG/GIF/WEBP（`imagepng`/`imagecreatetruecolor`/`IMG_PNG`/`IMG_JPG`/`IMG_GIF`/`IMG_WEBP` 及全部 17 项 `imagecreatefrom*`/`imagejpeg`/`imagegif`/`imagewebp`/`imagesavealpha`/`imagecolorallocatealpha`/`imagefill`/`imagecolordeallocate`/`imagedestroy`/`imagealphablending`/`imagettfbbox`/`imagecopyresampled`/`imagerotate`/`imagefilledrectangle` 编解码与绘图函数）**，供 `EntryPoints\Avatar`、`EntryPoints\Image` 及 `BUG-40` 活雷达使用；`check-env.php` 会逐项主动校验）、`mbstring`、`xml`、`dom`（**`\Dom\HTMLDocument::createFromString()`、`\DOMDocument`、`\DOMXPath`、`\DOMElement`、`\DOMNode`、`\DOMNodeList`、`\DOMException` 不可禁用**）、`curl`（**`curl_init`/`curl_setopt`/`curl_setopt_array`/`curl_exec`/`curl_errno`/`curl_error`/`curl_getinfo`/`curl_reset`/`curl_close`/`curl_version` 不可被 `disable_functions` 禁用**，供 `ApiClient.php` 及 HTTP 集成测试使用；`check-env.php` 主动校验）、`exif`（**`exif_read_data` 不可被 `disable_functions` 禁用**）、`pdo`（**`\PDO` 不可禁用**）、`ctype`
  - `systemConfig.php`（L280–287）补充：`iconv`
  - MariaDB / MySQL 集成测试必选：`pdo_mysql`
  - `composer.lock` 传递依赖强要求：`sodium`（`league/oauth2-server` → `lcobucci/jwt`）、`sockets`（`php-amqplib/php-amqplib`，Windows PHP zip 默认注释 `;extension=sockets`）、`xmlwriter`、`xmlreader`、`simplexml`、`libxml`、`zlib`、`filter`、`phar`、`tokenizer`、`hash`（`phpoffice/phpspreadsheet`、`openspout/openspout`、`maennchen/zipstream-php`、`async-aws/core`、`phpunit/phpunit`、`nikic/php-parser` 等）
  - 附件 MIME 嗅探与 QA 安全回归套件必选：`fileinfo`（Windows 官方 PHP zip 同样默认注释 `;extension=fileinfo`；未启用时 `Attachment\Checker` 会静默跳过真实 MIME 嗅探且 `AttachmentAndSettingsSecurityRegressionTest` 硬失败；另与 Linux/Docker `php:8.4-cli` 默认 `--enable-fileinfo` 静态编入不同，Windows 动态加载的 `php_fileinfo.dll` 在 `php -n` 下会被卸载，`test-qa-harness.ps1` `T49`/`T51` 已兼容动/静态两种编译形态）
  - 高精度货币运算与 `BUG-43` 活雷达必选：`bcmath`（Windows 官方 PHP zip 默认内置启用；若未启用或 `bcadd`/`bcsub`/`bcmul`/`bcdiv`/`bccomp` 任一函数被禁用，`CalculatorUtil` 会静默退化为浮点运算导致精度丢失或 `BUG-43` B1 无法测出 `4.0E-5` `ValueError`，`check-env.php` 与 `BUG-43` 运行时均主动强检拦截）
  - HTTP 会话与 OAuth 授权流必选：`session`（`Espo\Core\Session\DefaultSession::__construct()` 及 `clearAll()` 无条件依赖 `session_status()`/`session_cache_limiter()`/`session_cache_expire()`/`session_start()`/`session_unset()`/`session_destroy()`/`session_id()`/`session_write_close()`；`check-env.php` 同时校验扩展已加载、上述 8 项函数未被 `disable_functions` 禁用，并通过隔离 `PHP Session Runtime` 探针完成真实写入、关闭、重开回读与销毁，并清理 `session.auto_start=1` 预启会话零残留）
- **推荐扩展（1 项，与 `scripts/qa/check-env.php` `$recommendedExtensions` 对齐）**：
  - `intl`
  - 注：`pcntl` / `posix` 仅支持类 Unix 系统，Windows 未启用属正常现象。
- **必选运行时工具与函数**：
  - `proc_open`、`proc_close`、`proc_get_status`、`proc_terminate`、`getmypid`、`escapeshellarg`、`putenv` 均未在 `disable_functions` 中禁用（`check-env.php` 逐项主动校验；用于 `Symfony\Component\Process` / `MultiProcessConcurrentWriteRegressionTest` 双进程测试、`Tester.php` 及 `NO_PROXY` 环境变量隔离）
  - `stream_socket_server`、`stream_socket_accept`、`stream_socket_get_name`、`fsockopen`、`stream_set_timeout`、`stream_get_contents` 与 `tempnam` 均未在 `disable_functions` 中禁用且本机防火墙/沙箱允许绑定并连接 `tcp://127.0.0.1:0` 临时回环端口（`check-env.php` 逐项校验并实测临时回环绑定/连接及 `tempnam()` 真写；供 `AttachmentAndSettingsSecurityRegressionTest` 真实回环 `HttpClient::send()` SSRF/重定向/超时测试及 `T53`/`T55` 探针使用，用例自动在 `try/finally` 中注入并恢复 `NO_PROXY=127.0.0.1,localhost` / `no_proxy=127.0.0.1,localhost` 绕过代理）
  - 附加 PHP 扩展运行能力：`bcadd`/`bcsub`/`bcmul`/`bcdiv`/`bccomp`、`gd` FreeType（`imagettftext`）+ PNG/JPEG/GIF/WebP（`imagepng`/`imagecreatetruecolor`/`IMG_PNG`/`IMG_JPG`/`IMG_GIF`/`IMG_WEBP` 及 17 项 `imagecreatefrom*`/`imagejpeg`/`imagegif`/`imagewebp`/`imagesavealpha`/`imagecolorallocatealpha`/`imagefill`/`imagecolordeallocate`/`imagedestroy`/`imagealphablending`/`imagettfbbox`/`imagecopyresampled`/`imagerotate`/`imagefilledrectangle` 编解码与绘图函数）、`exif`（`exif_read_data`）、核心运行类 `\ZipArchive` / `\finfo`（含 `FILEINFO_MIME_TYPE`）/ PHP 8.4 HTML5 Lexbor `\Dom\HTMLDocument::createFromString()` / `\Dom\HTMLElement` / `\Dom\NodeList` / `\Dom\Attr` / `\Dom\NamedNodeMap` / `\Dom\HTMLCollection` / `\Dom\Text` / `\Dom\Comment` / `\Dom\DocumentFragment` / `\PDO` / `\PDOStatement` / `\DOMDocument` / `\DOMXPath` / `\DOMElement` / `\DOMAttr` / `\DOMCharacterData` / `\DOMText` / `\DOMDocumentFragment` / `\DOMNode` / `\DOMNodeList` / `\DOMException` / `\SimpleXMLElement` / `\Phar` / `\XMLWriter` / `\XMLReader` / `\DateTimeZone` / `\DateTimeImmutable` / `\DateTime` / `\DateInterval` / `\DatePeriod` / `\DateInvalidTimeZoneException` / `\DateMalformedStringException` / `\DateMalformedIntervalStringException` / `\Random\RandomException` / `\ReflectionClass` / `\ReflectionMethod` / `\ReflectionProperty` / `\ReflectionObject` / `\ReflectionFunction` / `\ReflectionParameter` / `\ReflectionNamedType` / `\ReflectionUnionType` / `\ReflectionIntersectionType` / `\ReflectionClassConstant` / `\ReflectionAttribute` / `\ReflectionException` / `\ReflectionEnum` / `\ReflectionEnumUnitCase` / `\ReflectionEnumBackedCase` / `\RecursiveDirectoryIterator` / `\RecursiveIteratorIterator` / `\FilesystemIterator` / `\FilterIterator` / `\RecursiveFilterIterator` / `\IteratorIterator` / `\AppendIterator` / `\RegexIterator` / `\RecursiveRegexIterator` / `\SplFileInfo` / `\SplTempFileObject` / `\Closure` / `\Generator` / `\OpenSSLCertificate` / `\OpenSSLAsymmetricKey` / `\PDOException` / `\RuntimeException` / `\GdImage` / `\CurlHandle` / `\Socket` / `\InflateContext` / `\DeflateContext` / `\InvalidArgumentException` / `\LogicException` / `\ValueError` / `\DivisionByZeroError` / `\TypeError` / `\ErrorException` / `\UnexpectedValueException` / `\DomainException` / `\RangeException` / `\OutOfBoundsException` / `\SplFileObject` / `\DirectoryIterator` / `\JsonException` / `\stdClass` / `\Exception` / `\Error` / `\AssertionError` / `\Attribute` / `\Directory` / `\BadMethodCallException` / `\ArrayIterator` / `\ArrayObject` / `\EmptyIterator` / `\SplFixedArray` / `\SplObjectStorage` / `\WeakMap` / `\WeakReference`（全部 100 项均不可被 `php.ini` `disable_classes` 禁用，因 PHP 8.4 `class_exists()` 对 `disable_classes` 仍可能返回 `true`，`check-env.php` 会显式解析 `ini_get('disable_classes')` 拦检上述全部核心类，且在 `Closure`、`DateTimeZone`、`OpenSSLCertificate` 或 `--check-live-db` 下 `PDO`/`PDOStatement`/`PDOException`/`RuntimeException` 被禁用时优雅降级输出洁净 `FAIL` JSON 避免崩溃）与 10 项核心接口（`\ArrayAccess`/`\Iterator`/`\IteratorAggregate`/`\Countable`/`\Traversable`/`\JsonSerializable`/`\BackedEnum`/`\UnitEnum`/`\Stringable`/`\SessionHandlerInterface`，不可被 `disable_classes` 禁用）、`curl_*`（含 `curl_setopt_array`/`curl_version`）、`dns_get_record`、`openssl_*`（含 `openssl_encrypt`/`openssl_decrypt`/`openssl_random_pseudo_bytes`/`openssl_pkey_get_private`/`openssl_pkey_get_public`/`openssl_pkey_get_details`/`openssl_sign`/`openssl_verify`/`openssl_x509_read`/`openssl_x509_parse`/`openssl_get_cert_locations`/`openssl_error_string`，X.509 校验函数禁用时闭失败拦截）、`inet_pton`/`inet_ntop`、`password_hash`/`password_verify`、`random_bytes`/`random_int`、263 项核心运行期文件/环境/正则/多字节/字符校验/哈希/自动加载/错误处理/输出缓冲/计时/URL/编解码/CSV/序列化/流与进程辅助函数（`getopt`/`php_ini_loaded_file`/`get_cfg_var`/`json_encode`/`json_decode`/`preg_replace_callback`/`flock`/`ini_set`/`ini_get`/`class_exists`/`extension_loaded`/`array_map`/`array_merge`/`array_filter`/`array_keys`/`array_values`/`array_slice`/`array_unique`/`array_diff`/`array_reverse`/`array_shift`/`array_pop`/`is_subclass_of`/`str_repeat`/`sort`/`array_key_exists`/`array_fill_keys`/`array_search`/`array_unshift`/`array_intersect`/`array_walk`/`spl_object_id`/`get_object_vars`/`is_callable`/`array_flip`/`array_replace_recursive`/`array_push`/`spl_autoload_functions`/`ucfirst`/`krsort`/`func_num_args`/`lcfirst`/`htmlspecialchars`/`array_splice`/`array_intersect_key`/`constant`/`date_default_timezone_set`/`spl_object_hash`/`max`/`get_loaded_extensions`/`gettype`/`stream_get_wrappers`/`abs`/`chmod`/`floor`/`ceil`/`min`/`php_sapi_name`/`strtotime`/`is_resource`/`is_int`/`is_numeric`/`is_float`/`is_bool`/`is_object`/`is_null`/`feof`/`range`/`end`/`date`/`ucwords`/`func_get_args`/`intval`/`strval`/`floatval`/`array_merge_recursive`/`mt_rand`/`str_pad`/`pow`/`hexdec`/`octdec`/`str_split`/`array_reduce`/`rawurlencode`/`base_convert`/`array_diff_key`/`number_format`/`nl2br`/`asort`/`fgets`/`touch`/`uksort`/`stat`/`phpversion`/`dechex`/`get_debug_type`/`array_find`/`array_find_key`/`iterator_count`/`is_countable`/`getimagesize`/`ob_get_contents`/`ob_clean`/`long2ip`/`crypt`/`strcmp`/`sscanf`/`get_class_methods`/`mt_getrandmax`/`addslashes`/`trigger_error`/`print_r`/`filter_input`/`gethostname`/`mb_convert_encoding`/`hash_hmac`/`get_included_files`/`realpath`/`is_dir`/`preg_match`/`fclose`/`filter_var`/`is_file`/`is_readable`/`filesize`/`file_get_contents`/`is_writable`/`file_put_contents`/`unlink`/`sys_get_temp_dir`/`preg_replace`/`set_error_handler`/`getenv`/`fopen`/`fread`/`fwrite`/`mkdir`/`rmdir`/`rename`/`copy`/`scandir`/`getcwd`/`preg_match_all`/`stream_context_create`/`spl_autoload_register`/`spl_autoload_unregister`/`php_uname`/`date_default_timezone_get`/`version_compare`/`defined`/`method_exists`/`dirname`/`array_is_list`/`chr`/`mb_strlen`/`mb_check_encoding`/`mb_strtolower`/`mb_substr`/`preg_split`/`preg_quote`/`restore_error_handler`/`ctype_digit`/`ctype_alpha`/`hash_equals`/`hash_file`/`mb_strpos`/`mb_strtoupper`/`mb_stripos`/`mb_trim`/`mb_str_split`/`mb_str_pad`/`mb_ereg_replace`/`intdiv`/`chdir`/`set_include_path`/`hrtime`/`ob_start`/`ob_get_level`/`ob_end_clean`/`ob_get_clean`/`hash`/`bin2hex`/`clearstatcache`/`file_exists`/`filemtime`/`parse_url`/`http_response_code`/`ord`/`sprintf`/`base64_encode`/`base64_decode`/`parse_str`/`http_build_query`/`header`/`readfile`/`pathinfo`/`basename`/`fputcsv`/`fgetcsv`/`serialize`/`unserialize`/`tmpfile`/`stream_get_meta_data`/`var_export`/`gmdate`/`md5`/`uniqid`/`strtr`/`time`/`microtime`/`set_exception_handler`/`restore_exception_handler`/`rawurldecode`/`round`/`php_ini_scanned_files`/`usleep`/`libxml_use_internal_errors`/`json_last_error`/`urlencode`/`urldecode`/`glob`/`memory_get_usage`/`memory_get_peak_usage`/`class_alias`/`class_implements`/`property_exists`/`call_user_func`/`error_reporting`/`libxml_clear_errors`/`libxml_get_errors`/`stream_select`/`stream_set_blocking`/`fseek`/`fflush`/`ftruncate`/`register_shutdown_function`/`error_get_last`/`vsprintf`/`file`/`iterator_to_array`/`rewind`/`sleep`/`dir`/`usort`/`ksort`/`str_ends_with`/`filter_has_var`/`str_starts_with`/`str_contains`/`interface_exists`/`trait_exists`/`enum_exists`/`define`/`strpos`/`strrpos`/`stripos`/`strcasecmp`/`get_class`/`is_scalar`/`substr_count`/`get_declared_classes`/`get_declared_interfaces`/`get_declared_traits`）与 `session_*`，以及 CLI / `cli-server` OPcache 检查（建议保持 `opcache.enable_cli=0` 且 `opcache.restrict_api=''`，全部 QA CLI 执行器已显式注入 `-d opcache.enable_cli=0 -d opcache.restrict_api=`、`Get-QaPhpServerArgs` 启动 `php -S` 显式注入 `-d opcache.enable=0 -d opcache.restrict_api=`；只要 `opcache.restrict_api` 非空无论 `enable`/`enable_cli` 开关均直接报 `FAIL`（PHP 8.4 `opcache_invalidate()` 仍触发未静默 `PHP Warning`），`opcache.enable_cli=1` 且 `opcache.validate_timestamps=0` 或 `opcache.file_cache_only=1` 报 `FAIL`，`opcache.enable_cli=1` 配 `validate_timestamps=1` 或 `opcache.enable=1` + `enable_cli=0` 带不安全参数均报 `WARN`）
  - `robocopy.exe` 在系统 `PATH`（`C:\Windows\System32`）中可用（`check-env.ps1` 主动校验）
  - `git.exe` 在系统 `PATH` 中可用（`check-env.ps1` 强制校验并通过 `git --version` 报告版本；为 `verify-change.ps1`、`verify-repro.ps1`、`run-live-repros.ps1 -TargetRef`、`.qa-build-meta.json` 构建清单及 `generate-report.ps1` 必选依赖）
  - `mariadb-admin.exe` / `mysqladmin.exe` 与 `mariadb-dump.exe` / `mysqldump.exe`（推荐辅助工具，`check-env.ps1` 分别以 `MariaDB Admin Tool` 与 `MariaDB Dump Tool` 校验；缺失时仅报 `WARN` 不阻断主流程：`mariadb-admin` 缺失时 `Stop-QaMariaDb` 跳过优雅 InnoDB `shutdown` 降级走 `Stop-Process`，`mariadb-dump` 缺失时失败现场归档跳过 DB Schema dump）
  - **非依赖项**：`Node.js`、`npm`、`Grunt` 与 `tar` 均**不**被任何 `scripts/qa/*.ps1` 脚本需要
- **关键 `php.ini` 参数**：
  - `disable_classes` 不得禁用 `PDO`、`PDOStatement`、`DOMDocument`、`DOMXPath`、`DOMElement`、`DOMAttr`、`DOMCharacterData`、`DOMText`、`DOMDocumentFragment`、`DOMNode`、`DOMNodeList`、`DOMException`、`Dom\HTMLDocument`、`Dom\HTMLElement`、`Dom\NodeList`、`Dom\Attr`、`Dom\NamedNodeMap`、`Dom\HTMLCollection`、`Dom\Text`、`Dom\Comment`、`Dom\DocumentFragment`、`SimpleXMLElement`、`Phar`、`XMLWriter`、`XMLReader`、`DateTimeZone`、`DateTimeImmutable`、`DateTime`、`DateInterval`、`DatePeriod`、`DateInvalidTimeZoneException`、`DateMalformedStringException`、`DateMalformedIntervalStringException`、`Random\RandomException`、`ReflectionClass`、`ReflectionMethod`、`ReflectionProperty`、`ReflectionObject`、`ReflectionFunction`、`ReflectionParameter`、`ReflectionNamedType`、`ReflectionUnionType`、`ReflectionIntersectionType`、`ReflectionClassConstant`、`ReflectionAttribute`、`ReflectionException`、`ReflectionEnum`、`ReflectionEnumUnitCase`、`ReflectionEnumBackedCase`、`RecursiveDirectoryIterator`、`RecursiveIteratorIterator`、`FilesystemIterator`、`FilterIterator`、`RecursiveFilterIterator`、`IteratorIterator`、`AppendIterator`、`RegexIterator`、`RecursiveRegexIterator`、`SplFileInfo`、`SplTempFileObject`、`Closure`、`Generator`、`ZipArchive`、`finfo`、`OpenSSLCertificate`、`OpenSSLAsymmetricKey`、`PDOException`、`RuntimeException`、`GdImage`、`CurlHandle`、`Socket`、`InflateContext`、`DeflateContext`、`InvalidArgumentException`、`LogicException`、`ValueError`、`DivisionByZeroError`、`TypeError`、`ErrorException`、`UnexpectedValueException`、`DomainException`、`RangeException`、`OutOfBoundsException`、`SplFileObject`、`DirectoryIterator`、`JsonException`、`stdClass`、`Exception`、`Error`、`AssertionError`、`Attribute`、`Directory`、`BadMethodCallException`、`ArrayIterator`、`ArrayObject`、`EmptyIterator`、`SplFixedArray`、`SplObjectStorage`、`WeakMap` 或 `WeakReference`（全部 100 项）及 10 项核心接口 `ArrayAccess`、`Iterator`、`IteratorAggregate`、`Countable`、`Traversable`、`JsonSerializable`、`BackedEnum`、`UnitEnum`、`Stringable`、`SessionHandlerInterface`（`check-env.php` 显式解析 `ini_get('disable_classes')` 逐项强检，并在 `Closure`、`DateTimeZone`、`OpenSSLCertificate` 或 `--check-live-db` 下 `PDO`/`PDOStatement`/`PDOException`/`RuntimeException` 被禁用时优雅降级而非致命崩溃，避免加固环境静默触发运行期实例化失败）
  - `variables_order = "GPCS"`（或 `"EGPCS"`，必须含 `G`/`P`/`C`/`S`）、`register_argc_argv = On`、`default_charset = "UTF-8"`、`arg_separator.output = "&"`、`arg_separator.input = "&"`（须含 `&`）、`filter.default = "unsafe_raw"`（或留空）、`zlib.output_compression = Off`、`short_open_tag = Off`、`unserialize_max_depth = 4096`（`0` 或 `>= 1024`）、`max_input_vars >= 1000`、`max_input_nesting_level >= 16`（默认 `64`）、`pcre.recursion_limit >= 10000`、`pcre.backtrack_limit >= 100000`、`precision = -1`（或 `>= 14`）与 `serialize_precision = -1`（或 `>= 14`）（实测缺失 `S` 或关闭 `register_argc_argv` 会直接导致 PHPUnit `exit=255` 崩溃，非 `UTF-8`/`&`/`unsafe_raw`/低精度/低嵌套上限会直接破坏 HTTP 请求参数、查询解析与 EspoCRM 核心单测，`check-env.php` 均主动强检 `FAIL` 拦截）
  - `date.timezone = UTC`（与 `application/Espo/Resources/defaults/config.php` L58 `'timeZone' => 'UTC'` 对齐，避免时区敏感用例受宿主机本地时区影响）
  - `display_errors = Off` 与 `display_startup_errors = Off`（防止 `php.ini-development` 将 PHP Warning/Notice/Startup 噪声混入 CLI JSON 或 HTTP API 响应；`check-env.php` 的 `PHP display_errors / display_startup_errors` 项会在任一开启时输出 `WARN`，同时 QA 内置服务器、安装器与活虫执行器均会在命令行显式注入 `-d display_errors=0 -d display_startup_errors=0` 且 PHP 入口调用 `ini_set('display_errors', '0')` 防污染）
  - `allow_url_fopen = On`（Composer 拉取与平台自检的强依赖，`check-env.php` 的 `PHP allow_url_fopen` 项在关闭时直接报 `FAIL`）
  - `file_uploads = On`、`max_file_uploads >= 20` 且 `enable_post_data_reading = On`（HTTP 附件上传、分片上传与 Slim 表单 POST 解析的强依赖，`check-env.php` 的 `PHP file_uploads` 项关闭、`< 20` 或禁用 POST 读取时直接报 `FAIL`；`Get-QaPhpServerArgs` 同步显式注入 `max_file_uploads=20` 与 `enable_post_data_reading=1`）
  - `memory_limit = 1024M`（`systemConfig.php` L298 应用推荐为 `256M`，但 PHPStan Level 8 扫描 `application/` 及批量 PHPUnit 集成测试易触及 256M 上限，QA 环境建议 `1024M`）
  - `post_max_size >= 20M`、`upload_max_filesize >= 20M`（`systemConfig.php` L299–300；本机配置为 `50M`），`max_execution_time = 180`（或 `0`，`-1` 为非法值会报 `WARN`）、`max_input_time = 180`（或 `0`/`-1`，`-1`/未设继承 `max_execution_time`，L296–297；`check-env.php` 经 `get_cfg_var()` 核验 `php.ini` 原始值，且 `http-smoke.ps1` / `run-regression.ps1` 通过共享 `Get-QaPhpServerArgs` 启动 `php -S` 时显式注入上述全部 INI 参数与 `opcache.enable=0`、`opcache.restrict_api=`、`date.timezone=UTC`、`file_uploads=1`）
  - **Windows TLS CA 根证书包（必选）**：官方 Windows PHP 8.4 zip 默认不附带 `C:\Program Files\Common Files\SSL\cert.pem`（`is_file(openssl_get_cert_locations()['default_cert_file']) === false`），未配置时 `composer install` 访问 Packagist 及任何 HTTPS `curl_exec()` 均会因 TLS 校验失败报错。请下载 Mozilla CA 证书包 `cacert.pem`（`https://curl.se/ca/cacert.pem`）至 `<php-dir>/extras/ssl/cacert.pem`，并在 `php.ini` 中显式配置（`scripts/qa/check-env.php` 的 `PHP TLS CA Bundle` 检查会校验文件存在、非空且包含可被 `openssl_x509_read()` 解析的有效 PEM X.509 证书，主动拦截缺失、0 字节、HTML 错误页或损坏 PEM）：
    ```ini
    curl.cainfo = "D:/learn-data/tools/php/extras/ssl/cacert.pem"
    openssl.cafile = "D:/learn-data/tools/php/extras/ssl/cacert.pem"
    ```
    （也可通过环境变量 `SSL_CERT_FILE` 提供可读 CA 证书文件路径，或配置含有效 OpenSSL 哈希 `<8位哈希>.0` 证书的 `SSL_CERT_DIR` / `openssl.capath`——**注意：Windows 下 `php_curl.dll` 忽略 `openssl.capath`（仅读 `curl.cainfo` / `openssl.cafile`），因此仅设 `openssl.capath` 不满足 Windows cURL TLS 校验，`check-env.php` 会主动报 `FAIL`**；同样建议将 PHP 运行时临时与会话目录重定向至 D 盘，避免落盘 C 盘：`sys_temp_dir = "D:/learn-data/.tmp"`、`upload_tmp_dir = "D:/learn-data/.tmp"`、`session.save_path = "D:/learn-data/.tmp"`，且建议保持 `session.auto_start = 0` 与 `session.save_handler = files`。QA 全套 `php -S`、安装器、Composer（`Invoke-QaComposer` / `check-env.ps1`）与 PHPUnit/子进程执行器均会在运行期显式注入 `-d date.timezone=UTC -d session.auto_start=0 -d session.save_handler=files -d session.save_path=<每轮独立临时目录>`，避免受宿主机非 `files` 会话处理器或 `session.auto_start = 1` 干扰；同时宿主机 `php.ini` 须保持 `open_basedir` 为空（否则可能拦截外部 CA 证书包或工具路径，`check-env.php` 报 `WARN`/`FAIL`）、`auto_prepend_file` 与 `auto_append_file` 为空（非空报 `FAIL`），且 `disable_classes` 不可禁用上述全部 100 项核心类（含 `FilterIterator`/`RecursiveFilterIterator`/`AppendIterator`/`RecursiveRegexIterator`/`Generator`/`Dom\HTMLElement`/`DOMElement`/`DOMAttr`/`XMLReader`/`ReflectionParameter`/`ReflectionNamedType`/`ReflectionClassConstant`/`ReflectionIntersectionType`/`DateMalformedIntervalStringException`/`AssertionError`/`Directory`/`EmptyIterator`/`SplFixedArray`/`JsonException`/`stdClass`/`Exception`/`Error`/`WeakMap`/`WeakReference` 等），`disable_functions` 不可禁用 `dns_get_record`/`inet_pton`/`inet_ntop`/`password_hash`/`password_verify`/`random_bytes`/`random_int`/`openssl_*`（含 `openssl_x509_read`/`openssl_x509_parse`/`openssl_get_cert_locations`/`openssl_error_string`）/`curl_setopt_array`/`curl_version`、`exif_read_data`、17 项 GD 编解码与绘图函数及 263 项核心运行期文件/环境/正则/多字节/字符校验/哈希/自动加载/错误处理/输出缓冲/计时/URL/编解码/CSV/序列化/流与进程辅助函数（含 `ini_get`/`class_exists`/`extension_loaded`/`array_map`/`array_merge`/`array_filter`/`array_keys`/`array_values`/`array_slice`/`array_unique`/`array_diff`/`array_reverse`/`array_shift`/`array_pop`/`is_subclass_of`/`str_repeat`/`sort`/`array_key_exists`/`array_fill_keys`/`array_search`/`array_unshift`/`array_intersect`/`array_walk`/`spl_object_id`/`get_object_vars`/`is_callable`/`array_flip`/`array_replace_recursive`/`array_push`/`spl_autoload_functions`/`ucfirst`/`krsort`/`func_num_args`/`lcfirst`/`htmlspecialchars`/`array_splice`/`array_intersect_key`/`constant`/`date_default_timezone_set`/`spl_object_hash`/`max`/`get_loaded_extensions`/`gettype`/`stream_get_wrappers`/`abs`/`chmod`/`floor`/`ceil`/`min`/`php_sapi_name`/`strtotime`/`is_resource`/`is_int`/`is_numeric`/`is_float`/`is_bool`/`is_object`/`is_null`/`feof`/`range`/`end`/`date`/`ucwords`/`func_get_args`/`intval`/`strval`/`floatval`/`array_merge_recursive`/`mt_rand`/`str_pad`/`pow`/`hexdec`/`octdec`/`str_split`/`array_reduce`/`rawurlencode`/`base_convert`/`array_diff_key`/`number_format`/`nl2br`/`asort`/`fgets`/`touch`/`uksort`/`stat`/`phpversion`/`dechex`/`get_debug_type`/`array_find`/`array_find_key`/`iterator_count`/`is_countable`/`getimagesize`/`ob_get_contents`/`ob_clean`/`long2ip`/`crypt`/`strcmp`/`sscanf`/`get_class_methods`/`mt_getrandmax`/`addslashes`/`trigger_error`/`print_r`/`filter_input`/`gethostname`/`preg_split`/`preg_quote`/`restore_error_handler`/`ctype_digit`/`ctype_alpha`/`hash_equals`/`hash_file`/`mb_strpos`/`mb_strtoupper`/`mb_stripos`/`mb_trim`/`mb_str_split`/`mb_str_pad`/`mb_ereg_replace`/`intdiv`/`chdir`/`set_include_path`/`hrtime`/`ob_start`/`ob_get_level`/`ob_end_clean`/`ob_get_clean`/`hash`/`bin2hex`/`clearstatcache`/`file_exists`/`filemtime`/`parse_url`/`http_response_code`/`ord`/`sprintf`/`base64_encode`/`base64_decode`/`parse_str`/`http_build_query`/`header`/`readfile`/`pathinfo`/`basename`/`fputcsv`/`fgetcsv`/`serialize`/`unserialize`/`tmpfile`/`stream_get_meta_data`/`var_export`/`gmdate`/`md5`/`uniqid`/`strtr`/`time`/`microtime`/`set_exception_handler`/`restore_exception_handler`/`rawurldecode`/`round`/`php_ini_scanned_files`/`usleep`/`libxml_use_internal_errors`/`json_last_error`/`urlencode`/`urldecode`/`glob`/`memory_get_usage`/`memory_get_peak_usage`/`class_alias`/`class_implements`/`property_exists`/`call_user_func`/`error_reporting`/`libxml_clear_errors`/`libxml_get_errors`/`stream_select`/`stream_set_blocking`/`fseek`/`fflush`/`ftruncate`/`register_shutdown_function`/`error_get_last`/`vsprintf`/`file`/`iterator_to_array`/`rewind`/`sleep`/`dir`/`usort`/`ksort`/`str_ends_with`/`filter_has_var`/`str_starts_with`/`str_contains`/`interface_exists`/`trait_exists`/`enum_exists`/`define`/`strpos`/`strrpos`/`stripos`/`strcasecmp`/`get_class`/`is_scalar`/`substr_count`/`get_declared_classes`/`get_declared_interfaces`/`get_declared_traits`）。**注意：PHP 不会自动创建已配置的 `sys_temp_dir`、`upload_tmp_dir` 或 `session.save_path`**，且 `session.save_handler` 须为已安装处理器（默认 `files`），若在 `session.save_path` 使用 `N;path`（`N > 0`）多级哈希目录须预先创建对应子目录，否则 `session_start()` 会在运行期失败；`scripts/qa/check-env.php` 的 `PHP Temp Directory` 与 `PHP Session Runtime` 项已对此执行真写与隔离会话启动强检。）

#### Windows PHP 8.4 实测踩坑：`ext-sodium` / `ext-sockets` / `ext-fileinfo` / `ext-xmlwriter` 与 64 位 PHP 依赖

- **复现现象**：在官方 Windows PHP `8.4.28 NTS VS17 x64` 压缩包（`D:\learn-data\tools\php`）默认 `php.ini` 下执行 `composer install` 会直接失败（`exit=2`），因为默认配置注释了 `sodium`、`sockets` 与 `fileinfo`：
  ```text
  Problem 1
    - lcobucci/jwt 5.6.0 requires ext-sodium * -> it is missing from your system. Install or enable PHP's sodium extension.
  Problem 2
    - league/oauth2-server 9.4.1 requires lcobucci/jwt ^5.6 -> satisfiable by lcobucci/jwt[5.6.0].
  ```
  同理，若未启用 `sockets`（`php-amqplib/php-amqplib`）、`xmlwriter`（`phpoffice/phpspreadsheet`、`phpunit/phpunit`）或误用了 32 位 PHP（`maennchen/zipstream-php` 要求 `php-64bit`），`composer install` 均会报错阻塞。
- **原因**：虽然 `composer.json`（L8–19）与 `systemConfig.php`（L280–287）未完整列出所有传递依赖扩展，但 `composer.lock` 硬锁定了 `ext-sodium`（`lcobucci/jwt`）、`ext-sockets`（`php-amqplib`）、`ext-xmlwriter`（`phpspreadsheet` / `phpunit`）与 `php-64bit`（`zipstream-php`）。Windows 官方 PHP 8.4 x64 zip 已内置 `ext\php_sodium.dll`、`ext\php_sockets.dll`、`ext\php_fileinfo.dll`（`xmlwriter` 通常为内置扩展），但 `php.ini` 默认将 `sodium`、`sockets`、`fileinfo` 注释。
- **修复与绕法**：确认使用 64 位（x64）PHP，并在 `php.ini` 中启用：
  ```ini
  extension=curl
  extension=exif
  extension=fileinfo
  extension=gd
  extension=mbstring
  extension=openssl
  extension=pdo_mysql
  extension=sockets
  extension=sodium
  extension=zip
  ; 若所用发行包中 xmlwriter 为独立动态扩展，同样取消注释：
  ; extension=xmlwriter
  ```
  （若在未改 `php.ini` 的临时环境执行单次 CLI 命令，可传 `-d extension=sodium -d extension=sockets`；注意若 `php.ini` 已启用某扩展，切勿重复传 `-d extension=...`，否则会输出 `PHP Warning: Module "..." is already loaded`。）

上述全部版本、64 位架构、27 项必选扩展（含 `sodium`、`fileinfo`、`sockets`、`xmlwriter`、`xmlreader`、`simplexml`、`libxml`、`zlib`、`filter`、`phar`、`tokenizer`、`hash`、`bcmath`、`session`）、`bcadd`/`bcsub`/`bcmul`/`bcdiv`/`bccomp` + `gd` FreeType/PNG/JPG/GIF/WEBP（含全部 17 项编解码与绘图函数）+ `exif_read_data` + 100 项核心类（`\ZipArchive`/`\finfo`/`\Dom\HTMLDocument`/`\Dom\HTMLElement`/`\Dom\NodeList`/`\Dom\Attr`/`\Dom\NamedNodeMap`/`\Dom\HTMLCollection`/`\Dom\Text`/`\Dom\Comment`/`\Dom\DocumentFragment`/`\PDO`/`\PDOStatement`/`\PDOException`/`\RuntimeException`/`\DOMDocument`/`\DOMXPath`/`\DOMElement`/`\DOMAttr`/`\DOMCharacterData`/`\DOMText`/`\DOMDocumentFragment`/`\DOMNode`/`\DOMNodeList`/`\DOMException`/`\SimpleXMLElement`/`\Phar`/`\XMLWriter`/`\XMLReader`/`\DateTimeZone`/`\DateTimeImmutable`/`\DateTime`/`\DateInterval`/`\DatePeriod`/`\DateInvalidTimeZoneException`/`\DateMalformedStringException`/`\DateMalformedIntervalStringException`/`\Random\RandomException`/`\ReflectionClass`/`\ReflectionMethod`/`\ReflectionProperty`/`\ReflectionObject`/`\ReflectionFunction`/`\ReflectionParameter`/`\ReflectionNamedType`/`\ReflectionUnionType`/`\ReflectionIntersectionType`/`\ReflectionClassConstant`/`\ReflectionAttribute`/`\ReflectionException`/`\ReflectionEnum`/`\ReflectionEnumUnitCase`/`\ReflectionEnumBackedCase`/`\RecursiveDirectoryIterator`/`\RecursiveIteratorIterator`/`\FilesystemIterator`/`\FilterIterator`/`\RecursiveFilterIterator`/`\IteratorIterator`/`\AppendIterator`/`\RegexIterator`/`\RecursiveRegexIterator`/`\SplFileInfo`/`\SplTempFileObject`/`\Closure`/`\Generator`/`\OpenSSLCertificate`/`\OpenSSLAsymmetricKey`/`\GdImage`/`\CurlHandle`/`\Socket`/`\InflateContext`/`\DeflateContext`/`\InvalidArgumentException`/`\LogicException`/`\ValueError`/`\DivisionByZeroError`/`\TypeError`/`\ErrorException`/`\UnexpectedValueException`/`\DomainException`/`\RangeException`/`\OutOfBoundsException`/`\SplFileObject`/`\DirectoryIterator`/`\JsonException`/`\stdClass`/`\Exception`/`\Error`/`\AssertionError`/`\Attribute`/`\Directory`/`\BadMethodCallException`/`\ArrayIterator`/`\ArrayObject`/`\EmptyIterator`/`\SplFixedArray`/`\SplObjectStorage`/`\WeakMap`/`\WeakReference`）+ 10 项核心接口（`\ArrayAccess`/`\Iterator`/`\IteratorAggregate`/`\Countable`/`\Traversable`/`\JsonSerializable`/`\BackedEnum`/`\UnitEnum`/`\Stringable`/`\SessionHandlerInterface`）+ `curl_*`（含 `curl_setopt_array`/`curl_version`）+ `dns_get_record` + `openssl_*`（含 `pkey`/`sign`/`verify`/`openssl_x509_read`/`openssl_x509_parse`/`openssl_get_cert_locations`/`openssl_error_string`）+ `inet_pton`/`inet_ntop` + `password_hash`/`password_verify` + `random_bytes`/`random_int` + 263 项核心运行期文件/环境/正则/多字节/字符校验/哈希/自动加载/错误处理/输出缓冲/计时/URL/编解码/CSV/序列化/流与进程辅助函数（含 `getopt`/`php_ini_loaded_file`/`get_cfg_var`/`json_encode`/`json_decode`/`preg_replace_callback`/`flock`/`ini_set`/`ini_get`/`class_exists`/`extension_loaded`/`array_map`/`array_merge`/`is_subclass_of`/`array_key_exists`/`array_fill_keys`/`is_callable`/`spl_object_id`/`array_flip`/`spl_autoload_functions`/`func_num_args`/`lcfirst`/`htmlspecialchars`/`array_splice`/`array_intersect_key`/`constant`/`date_default_timezone_set`/`spl_object_hash`/`max`/`get_loaded_extensions`/`gettype`/`stream_get_wrappers`/`abs`/`chmod`/`floor`/`ceil`/`min`/`php_sapi_name`/`strtotime`/`is_resource`/`is_int`/`is_numeric`/`is_float`/`is_bool`/`is_object`/`is_null`/`feof`/`range`/`end`/`date`/`ucwords`/`func_get_args`/`intval`/`strval`/`floatval`/`array_merge_recursive`/`mt_rand`/`str_pad`/`pow`/`hexdec`/`octdec`/`str_split`/`array_reduce`/`rawurlencode`/`base_convert`/`array_diff_key`/`number_format`/`nl2br`/`asort`/`fgets`/`touch`/`uksort`/`stat`/`phpversion`/`dechex`/`get_debug_type`/`array_find`/`array_find_key`/`iterator_count`/`is_countable`/`getimagesize`/`ob_get_contents`/`ob_clean`/`long2ip`/`crypt`/`strcmp`/`sscanf`/`get_class_methods`/`mt_getrandmax`/`addslashes`/`trigger_error`/`print_r`/`filter_input`/`gethostname`/`mb_convert_encoding`/`hash_hmac` 等）+ `session_*` 能力、1 项推荐扩展、`proc_open`/`proc_close`/`proc_get_status`/`proc_terminate`/`getmypid`/`escapeshellarg`/`putenv`、`stream_socket_server`/`stream_socket_accept`/`stream_socket_get_name`/`fsockopen`/`stream_set_timeout`/`stream_get_contents` + `tcp://127.0.0.1:0` 回环绑定/连接探针（配合 `NO_PROXY`）与 `tempnam`、`robocopy.exe`、`git.exe`、`php.ini`（含 `open_basedir`、`auto_prepend_file`/`auto_append_file`、`filter.default`、`allow_url_fopen = On`、`file_uploads = On`、`max_file_uploads >= 20`、`enable_post_data_reading = On`、`max_input_nesting_level >= 16`、`arg_separator.input`、`PHP CLI OPcache`、`sys_temp_dir`/`upload_tmp_dir`/`session.save_path` 真写与会话读写回读销毁及含 `openssl.capath` 的 TLS CA 校验）、目录写权限及端口占用状态均可通过 `scripts/qa/check-env.ps1` 一键核验（全部 `PASS`、`exit=0`）。

#### Windows 集成测试与 MariaDB CLI 常见坑点（与 `docs/DEV_ENV.md` 对齐，含 `1b276bf584`、`bd6c86cd4c`、`284e95c818`、`277f201abd`、`f897dbf6d9`、`2bdf763099`、`a43f0c220b`、`533afb2bbd`、`dd12c8ac10`、`34602222fa`、`941b1c58a5`、`c8ea41dfe0`、`ac3ee9612f`、`de8b3ff620`、`4fac5cd8f7`、`437fde4779`、`9228e62cf2`、`54f4f9d597`、`bd5acc02bb`、`82ec6ca09a`、`0bb38a7822`、`06ae0cde6a`、`08111f8361`、`72c934225f`、`532a6b862f`、`1971ec9064`、`63a72b0653`、`63f7abdbb2`、`cad7657bba`、`4002ab0acc`、`e5ef77e7df`、`2ee2b60ffb`、`596a4c624f`、`713d6d4ebf`、`fda22b7e51`、`2f78449989`、`fadce056bf`、`4e16a72ae9`（`#220` `23d9179698` 干净重建 `390.39s`）及 **`1ac2082186`（`#222` `2e705cf573` 干净重建 `452.39s` 与 `#222`–`#223` 踩坑）** 与 **`b21c9bca02`（`#224` `f163006b45` 干净重建 `168.03s` + `208.25s` 与 `#224` 踩坑）**、**`858d15d62e`（`#225` `28b6c9b316` 干净重建 `161.43s` + `269.11s` 与 `#225`–`#226a` 踩坑）**、**`578fe4a3a2`（`#226c` `a97004b201` 干净重建 `175.13s` + `314.91s` 与 `#226c` 踩坑）**、**`9088cca2f4`（`#226d` `30fa8f0201` 干净重建 `225.51s` + `242.95s` 与 `#226d` 踩坑）**、**`b526e59084`（`#226b`+`#226e` `06578e5884` 干净重建 `156.56s` + `224.93s` 与 `#226b`/`#226e`/`#227` 踩坑）**、**`6cf6e2ef50`（`#227` `00e6d6d14e` 干净重建 `170.55s` + `266.83s` 与 `#227`–`#227b` 踩坑）** 及 **`8e9a05e399`（`#227b` `e9a6683df4` 干净重建 `211.26s` + `323.20s` 与 `#227b`–`#227c` 踩坑）**、**`3cc8f29ff8`（`#227c` `b74bfb400f` 干净重建 `241.17s` + `273.94s` 与 `#227c` ORM/Select 踩坑）** 及 **`27f066c442`（`#228` `8a1c0812b4` 干净重建 `155.11s` + `284.22s` 与 `#227d`–`#228` 踩坑）**最新同步）

- **`#228`（`8a1c0812b4`，QA `BUG-65`/`66`/`67` + `W227B-04..07` & `#227d` 收口）干净目录重建（`install-tools.ps1` `2.77s` + `setup-app.ps1 -WithTestBuild` `155.11s` + `run-checks.ps1 -IncludeIntegration` 5/5 `284.22s`：`php -l` `3,817` 文件 `0`、PHPStan Level 8 `0`、Unit `3,666/3,666` / `24,839` assertions、`Bug45ForeignJoinAclTest(9/9) + Wave228Bug65To67HardeningTest(3/3) + ComposeEmailAddressListTest(1/1) + CreateUserTest(4/4)` MariaDB 集成 `17/17` / `150` assertions、`tsc` `0` + HTTP `200`/`401` `12.02s`，总计 `466.74s`，双临时库清零，`LISTENING_3306=0 LISTENING_8080=0`）与 3 条踩坑（`27f066c442` 同步）**：
  - **PHP `array_keys()` 将纯数字字符串键（`"123"`、`"0"`）强转为 `int` → PostgreSQL `SQLSTATE 42883` & MariaDB 主键索引失效**：向 `->where(['id' => ...])` 传关联数组 `array_keys($map)` 须显式 `array_map(static fn (int|string $id): string => (string) $id, array_keys($map))`；
  - **`RDBRelation::where()` 不可变 & `Repositories\Attachment` 全局主键查重拆分**：调用 `$relation->where(...)` 须接住返回值（并同时兼容历史 `status IS NULL`）；全局主键 `id` `FOR SHARE` 存在性检查须与存储域 `sourceId`/`storageFilePath` 查询拆分执行，避免顶层 `OR` 破坏索引；
  - **`10.1.4` `CreateResult` / `AttachmentContainer::$attachment` / `BaseEntity` `'attributes'` 与 `InjectableFactory` 集成 Mock 陷阱**：`Record\Service::create()` 返回 `CreateResult`（须调 `->getEntity()`）；`AttachmentContainer::$attachment` 为 `public readonly` 属性；`new Attachment('Attachment', ['attributes' => ...])` 须用 `'attributes'` 而非 `'fields'`；集成测试 Mock `InjectableFactory` 须对未命中类转发至真实工厂。

- **`#227c`（`b74bfb400f`）干净目录重建（`install-tools.ps1` `2.66s` + `setup-app.ps1 -WithTestBuild` `241.17s` + `run-checks.ps1 -IncludeIntegration` 5/5 `273.94s`：`php -l` `3,812` 文件 `0`、PHPStan Level 8 `0`、Unit `3,656/3,656` / `24,638` assertions、`Bug45ForeignJoinAclTest(8/8) + RestoreDeletedTest + Bug62To64HardeningTest` MariaDB 集成 `13/13` / `110` assertions、`tsc` `0` + HTTP `200`/`401` `8.63s`，双临时库清零，`LISTENING_3306=0 LISTENING_8080=0`）与 2 条踩坑（`3cc8f29ff8` 同步）**：
  - **`BaseQueryComposer::getJoinItemPart()` 用 `array_merge()` 合并 join `$conditions` 与 `$relationConditions`**：返回顶层字符串键 `'OR'`/`'AND'` 的 ACL join 条件会被元数据含 `'OR'` 的关系（如 `LinkConverters\Attachments`）静默覆盖；ACL join 条件须输出整型索引列表（`list<array<string|int, mixed>>`），合并 `$relationDefs->getConditions()` 时按 `is_int($k) ? $v : [$k => $v]` 追加防覆盖索引 `0`；
  - **`10.1.4` `SelectBuilder`、`Call`/`Meeting` Hook 与 `ORM\Defs` 精确签名**：`Core\Select\SelectBuilder` 无 `withSelect()`，须经 `withSearchParams(SearchParams::fromRaw([...]))` 传 `select`/`orderBy`/`where`；`Meeting`/`Call` 创建 Hook 自动将 `assignedUser` 以 `Accepted` 挂入 `users`（测仅 `leads` 的 `acceptanceStatus` 须先 `unrelate` `users`）；`ATTENDEE_STATUS_ACCEPTED` 定义于 `Meeting`（非 `Call`）；`Espo\ORM\Defs::__construct()` 接收 `Espo\ORM\Defs\DefsData`，`EntityHelper::__construct()` 接收 `Espo\ORM\Defs`（非 `Metadata`）。

- **`#227b`（`e9a6683df4`）干净目录重建（`install-tools.ps1` `2.45s` + `setup-app.ps1 -WithTestBuild` `211.26s` + `run-checks.ps1 -IncludeIntegration` 5/5 `323.20s`：`php -l` `3,811` 文件 `0`、PHPStan Level 8 `0`、Unit `3,648/3,648` / `24,524` assertions、`Bug45ForeignJoinAclTest + RestoreDeletedTest + Bug62To64HardeningTest + ReminderTest` MariaDB 集成 `13/13` / `75` assertions、`tsc` `0` + HTTP `200`/`401` `7.80s`，双临时库清零，`LISTENING_3306=0 LISTENING_8080=0`）与 3 条踩坑（`8e9a05e399` 同步）**：
  - **Windows `bsdtar`（`tar.exe`）必须显式传 `-f <file>`（或 `-f -`）**：管道 `git archive <ref> | tar -x -C <dir>` 缺少 `-f -` 会在 Windows 报 `Failed to open '\\.\tape0'`；应写临时归档文件再 `tar -xf $tar -C $dir`；
  - **`dev/win/env.ps1` 导出 `Get-EspoPaths`（脚本位于 `dev/win/`，无 `scripts/dev/` 目录）**：点源 `dev/win/env.ps1` 可得 `Get-EspoPaths`（含 `$paths.MariaDbBinDir`）与 `Get-EspoDevCredentials -RequireRoot`；
  - **detached `git worktree` 零安装 PSR-4 覆盖引导**：经 `vendor/bin/phpunit --bootstrap <tmp-boot.php>` 加载主仓库 `vendor/autoload.php` 后调用 `$loader->setPsr4('Espo\\', ["$wt/application/Espo/"])` 与 `$loader->setPsr4('tests\\unit\\Espo\\', ["$wt/tests/unit/Espo/"])`，免重复安装 `vendor/` 即可严格执行目标提交代码。

- **`#227`（`00e6d6d14e` / `BUG-45`）干净目录重建（`install-tools.ps1` `2.64s` + `setup-app.ps1 -WithTestBuild` `170.55s` + `run-checks.ps1 -IncludeIntegration` 5/5 `266.83s`：`php -l` `3,810` 文件 `0`、PHPStan Level 8 `0`、Unit `3,641/3,641` / `24,451` assertions、`Bug45ForeignJoinAclTest + RestoreDeletedTest + Bug62To64HardeningTest` MariaDB 集成 `11/11` / `73` assertions、`tsc` `0` + HTTP `200`/`401` `6.61s`，`LISTENING_3306=0 LISTENING_8080=0`）与 3 条踩坑（`6cf6e2ef50` 同步）**：
  - **`InjectableFactory` 对可空非容器构造参数（`?Foo = null`）返回 `null`**：`InjectableFactory::getMethodParamInjection()` 在自动实例化之前即因 `$param->allowsNull()` 返回 `null`；给 DI 类（如 `Where\Converter`/`ItemGeneralConverter`/`InCategory`）追加可选 BC 依赖时，应实现 `Di\InjectableFactoryAware`（`InjectableFactorySetter`）懒加载；
  - **`ScopeData::fromRaw(true)->get(ACTION_READ)` 返回 `Table::LEVEL_NO`，且 `DocumentFolder` 无 `assignedUser` 字段**：对布尔作用域（如 Portal `Pipeline`/`PipelineStage`）须显式检查 `$acl->getMapData()->table->$scope === true` 防止误闭失败；`DocumentFolder` 归属权由 `createdById`（`SaveOption::CREATED_BY_ID`）决定而非 `assignedUserId`；
  - **PHPStan L8 `Expression implements WhereItem` 检查顺序与 Reminder 精确路径**：必须先判 `instanceof Expression` 再判 `instanceof WhereItem` 防 `instanceof.alwaysFalse`；`ReminderTest.php` 位于 `tests/integration/Espo/Core/FieldProcessing/`、`ReminderAndNotificationAclTest.php` 位于 `tests/integration/Espo/Tools/EmailNotification/`（均不在 `Modules/Crm/`）；`BaseEntity` 元数据用 `'attributes'`（多联用 `'isLinkMultipleIdList' => true`），`JoinType::left` 替代 `Join::LEFT`。

- **`#226b`+`#226e`（`06578e5884`）干净目录重建（`install-tools.ps1` `2.58s` + `setup-app.ps1 -WithTestBuild` `156.56s` + `run-checks.ps1 -IncludeIntegration` 5/5 `224.93s`：`php -l` `3,807` 文件 `0`、PHPStan Level 8 `0`、Unit `3,634/3,634` / `24,377` assertions、`RestoreDeletedTest + AttachmentSecurityHardeningTest + Bug62To64HardeningTest` MariaDB 集成 `6/6` / `95` assertions、`tsc` `0` + HTTP `200`/`401` `5.36s`，双临时库清零，`LISTENING_3306=0 LISTENING_8080=0`）与 3 条踩坑（`b526e59084` 同步）**：
  - **CRM 集成测试位于 `tests/integration/Espo/Modules/Crm/` 且 `phpunit.xml` 已加载根 `bootstrap.php`**：传 `tests/integration/Espo/Core/Bug62To64HardeningTest.php` 会报文件不存在（`exit=2`）；detached `git worktree` 抽查无需找 `tests/unit/bootstrap.php`，`require 'vendor/autoload.php'` 后即可直调 `PHPUnit\TextUI\Application::run()`；
  - **`Espo\ORM\Metadata` 读 `'attributes'` 而 `BaseEntity` 读 `'fields'`，且 `PostgresqlQueryComposer` 发小写 `false`**：单测合成 `OrmMetadata` 驱动真实 `MysqlQueryComposer`/`PostgresqlQueryComposer` 时须同时填充 `'attributes'` 与 `'fields'`；`PostgresqlQueryComposer::quote(false)` 输出小写 `'false'`；另 `NotAvailable` 位于 `Espo\Core\Acl\Exceptions\NotAvailable`；
  - **`Where\ConverterTest` 强断言 `applyAccessControl=false` 下严格 2 参 `Scanner::apply($queryBuilder, $item)`**：扩展 `Scanner::apply()` 第 3 参 `?callable $joinConditionResolver = null` 时须仅在 `$applyAccessControl === true` 传入第 3 参；另 `Select::getSelect()` 返回 `Selection[]`（字符串数组需读 `$select->getRaw()['select']`）。

- **`#226d`（`30fa8f0201`）干净目录重建（`install-tools.ps1` `2.14s` + `setup-app.ps1 -WithTestBuild` `225.51s` + `run-checks.ps1 -IncludeIntegration` 5/5 `242.95s`：`php -l` `3,805` 文件 `0`、PHPStan Level 8 `0`、Unit `3,624/3,624` / `24,188` assertions、`RestoreDeletedTest + ImportEmlAclHardeningTest + NoteListAccessTest` MariaDB 集成 `7/7` / `92` assertions、`tsc` `0` + HTTP `200`/`401` `5.24s`，`LISTENING_3306=0 LISTENING_8080=0`）与 3 条踩坑（`9088cca2f4` 同步）**：
  - **`BaseMapper::selectRelatedInternal()` 的驼峰默认 `fromAlias` vs `BaseQueryComposer` 蛇形 `toDb()` 别名**：ORM `RDBRelationSelectBuilder` 默认将驼峰 `foreignEntityType` 传作 `fromAlias`，而 `Order\Applier` 内置表达式使用蛇形表名（`toDbName($foreignEntityType)`）；MariaDB 11.4 区分大小写表别名，调用 `SelectBuilder::from($foreignEntityType, $this->toDbName($foreignEntityType))` 务必显式传蛇形别名；
  - **`Core\Select\Select\Applier` 精确 `['*']` 通配与 `selectAttributesDependencyMap` 传递剥离**：仅当 `array_values($select) === ['*']` 才视作全选（防止 `select=*,post` 跳过 ACL 属性注入），并对因 ACL 注入的属性连同 `selectAttributesDependencyMap` 传递依赖（未请求 `data` 时含 `createdByName`/`createdByGender`/`modifiedById`/`modifiedByName`）一并剥离；
  - **干净重建 `-Database` 与 `-TestDatabase` 隔离及 `#226d` 构造签名**：干净目录重建脚本务必为应用库与测试库使用不同名称（避免 `-Database` 与 `-TestDatabase` 冲突），另 `Hooks\Attachment\RemoveFile` 接收 `(EntityManager, FileStorageManager)`、移除选项用 `RemoveOptions::fromAssoc([])`，`OnlyMy` 为 `Espo\Core\Select\Bool\Filters\OnlyMy`（无额外必填构造参）。

- **`#226c`（`a97004b201`）干净目录重建（`setup-app.ps1 -WithTestBuild` `175.13s` + `run-checks.ps1 -IncludeIntegration` 5/5 `314.91s`：`php -l` `3,804` 文件 `0`、PHPStan Level 8 `0`、Unit `3,617/3,617` / `23,998` assertions、`ImportEmlAclHardeningTest + NoteListAccessTest` MariaDB 集成 `5/5` / `88` assertions、`tsc` `0` + HTTP `200`/`401` `11.32s`，`LISTENING_3306=0 LISTENING_8080=0`）与 3 条踩坑（`578fe4a3a2` 同步）**：
  - **提交的 PHPUnit 用例禁止硬编码 `D:/learn-data/.tmp/`**：脚本与临时工作区放 `D:\learn-data\.tmp`，但 PHPUnit 测试代码内一律使用 `sys_get_temp_dir() . DIRECTORY_SEPARATOR . ...`，避免 POSIX CI 下在仓库根目录创建字面 `./D:/...` 目录；
  - **`BaseMapper::aggregate()` 会剥离 `FOR SHARE` 且 `Database::ATTR_ID` 为 `private`**：在 InnoDB `REPEATABLE READ` / PostgreSQL 下做当前读存在性检测勿调用 `->forShare()->count()`，应改为 `->select([Attribute::ID])->limit(0, 1)->forShare()->findOne()`，仓储子类须引用 `Espo\ORM\Name\Attribute::ID`；
  - **`10.1.4` 精确单测夹具签名**：`ScopeData::fromRaw()` 接收 `bool|stdClass`（非 `array`）、`QueryExecutor` 位于 `Espo\ORM\Executor\`、`Core\Repositories\Database::__construct()` 需要 `Espo\Core\ORM\EntityFactory`、`AclPortal\Attachment\AccessChecker::__construct()` 为 4 参，实例化真实 `Attachment` 须注入第 4 参 `ValueAccessorFactory` mock 以免 `getParent()`/`getRelated()` 抛 `No ValueAccessor`。

- **`#225`–`#226a`（`28b6c9b316`）干净目录重建（`setup-app.ps1 -WithTestBuild` `161.43s` + `run-checks.ps1 -IncludeIntegration` 5/5 `269.11s`：`php -l` `3,802` 文件 `0`、PHPStan Level 8 `0`、Unit `3,605/3,605` / `23,784` assertions、`ExportTest + NoteListAccessTest` MariaDB 集成 `9/9` / `97` assertions、`tsc` `0` + HTTP `200`/`401` `11.83s`，`LISTENING_3306=0 LISTENING_8080=0`）与 4 条踩坑（`858d15d62e` 同步）**：
  - **detached `git worktree` 内执行 `composer install` 须将 `D:\learn-data\tools\php` 前置入 `$env:PATH`**：`post-install-cmd` 调用裸 `php dev/vendor-cleanup.php`，未把 PHP 目录加入 `PATH` 会直接退出 `1`；
  - **`entityDefs/Email.json` 与 `entityAcl/Email.json` 将 `Email.users` 标为 `readOnly: true` + `nonAdminReadOnly: true`**：真库下 `$userAcl->checkField('Email', 'users', Table::ACTION_EDIT)` 即使对 Admin 亦返回 `false`，`ImportEmlService` 导入后 `relateById($userId)` 应以归属权或 `checkEntityEdit($email)` 门控；
  - **`BaseEntity` 部分加载 API 为 `isPartiallyLoaded()`（非 `isPartial()`）且重载 `User` 须保留 `scopes` 与 `isImpersonated()`**：对部分加载实体双检 `hasLoadedAttribute()` 与 `hasLoadedFetchedAttribute()`，并对 `hasId() === true` 但 ID 为空串时防护 `getId()` 的 `RuntimeException`；
  - **`DefaultRestorer` 货币 `IF:` 嵌套深度上限 `128`、复合字段 `orderDisabled` 元数据与集成目录位置**：`FieldConverters\Currency::applyNoJoinMode()` 为 `N` 种货币构造 `N+3` 层右嵌套 `IF:`（上限 10 会在 8 种货币静默截断）；真实 ORM `AttributeDefs` 不带 `'field'`，需由 `entityDefs.<Entity>.fields` + `fields.<type>` 结合 `actualFields`/`notActualFields`/`naming` 解析并双查 `orderDisabled`；Record 集成测试位于 `tests/integration/Espo/Record/`。

- **`#224`（`f163006b45`）干净目录重建（`setup-app.ps1 -WithTestBuild` `168.03s` + `run-checks.ps1 -IncludeIntegration` 5/5 `208.25s`：`php -l` `3,801` 文件 `0`、PHPStan Level 8 `0`、Unit `3,597/3,597` / `23,756` assertions、`NoteListAccessTest` MariaDB 集成 `4/4` / `59` assertions、`tsc` `0` + HTTP `200`/`401` `9.31s`，`LISTENING_3306=0 LISTENING_8080=0`）与 4 条踩坑（`b21c9bca02` 同步）**：
  - **`AclManager::tryCheck($user, $entity, ACTION_READ)` 在 `NotImplemented` 时直接返回 `false`（布尔作用域导出静默 0 行）**：`Export\Collection` 不可直接用 `tryCheck()` 吞掉 `NotImplemented`，应显式捕获 `NotImplemented` 按 `checkEntityRead($entity)` → `checkScope($entityType, ACTION_READ)` → `tryCheck($entityType)` 顺序校验，确保动作级 `false` 绝不回落至 `tryCheck`；
  - **`scopes/Note.json` 置 `"acl": false`、`note.number` 为 `AUTO_INCREMENT NOT NULL`，且 `withStrictAccessControl()` 拦截普通 Admin 点号 `where`**：`Note` 的 `Role::FIELD_FIELD_DATA['Note']` 在真库会被 `DefaultTable` 忽略（测试 `skipOwn` 邮件神谕需走 `Email.from read=no` + `User read=own`），`UPDATE note SET number = NULL` 触发 MariaDB `1048`，点号 `attachments.*` 在 `Services\Note::find()` 抛 `BadRequest`、在 `Espo\Tools\Stream\RecordService::find()` 抛 `Forbidden`；
  - **`LinkConverters\Attachments` 生成 `OR: [field IS NULL, field = <name>]`（无 `role` 过滤）与 `Attachment\AccessChecker` 空过单测陷阱**：`field = null` 的附件归属宿主全部 `attachmentMultiple` 关系（含 `Note`/`Email` 自定义字段且无视 `Inline Attachment`）；单测必须桩 `DefaultAccessChecker::checkEntityEdit()`/`checkEntityDelete()` 返回 `true` 并为每条 `assertFalse` 配同夹具正向 `assertTrue` 对照；
  - **核心组本地 DB 启停脚本名**：始终用 `dev/win/db.ps1 -Action start|stop`（无 `start-db.ps1`/`stop-db.ps1`）。

- **`#222`–`#223`（`2e705cf573`）干净目录重建（`452.39s`，5/5 PASS：`php -l` `3,799` 文件 `0`、PHPStan Level 8 `0`、Unit `3,582/3,582` / `23,581` assertions、`Bug62To64HardeningTest+ReminderTest` MariaDB 集成 `5/5` / `36` assertions、`tsc` `0` + HTTP `200`/`401` + `DROP DATABASE`/`REVOKE ALL PRIVILEGES`/`FLUSH PRIVILEGES` 清零）与 4 条踩坑（`1ac2082186` 同步）**：
  - **干净目录全量单测切勿并行跑 CPU 负载（`InlineAttachmentUtilTest::testNeutralizeEncodedPerformance` 2.0s 墙钟上限）**：在冷启动临时目录跑 `run-checks.ps1` 时并行跑其他 PHP/CPU 任务会令 `testNeutralizeEncodedPerformance` 越过 `2.0s` 墙钟上限（实测 `2.185s -> FAIL`）；独占跑时全量单测由 `91.30s` 降至 `64.43s`（`3,582/3,582 PASS`）；
  - **`Reminder\Loader` 必须调 `setFetched('reminders', $list)`，且 `Meeting` API 夹具须带 `assignedUserId` + `assignmentPermission: 'all'`**：`notStorable` 字段未写 `setFetched()` 会在 `Record\Service::update()` 中恒报 `isAttributeChanged() === true`，导致反复删插提醒重置 `isSubmitted`；集成测试调 `Record\Service::create()` 建 `Meeting` 时须提供必填 `assignedUserId`，指派多 `usersIds` 须给角色开 `assignmentPermission: 'all'`；
  - **`RelationDefs::getMidKey()`/`getForeignMidKey()` 抛 `RuntimeException`（非 `null`）且 `Default{,Portal}FilterResolver` 将布尔作用域判作 `LEVEL_NO`**：务必先用 `$relationDefs->hasMidKey()`/`hasForeignMidKey()` 守卫，多对多中间表 `UPDATE` 须合并 `$relationDefs->getConditions()`；对无自定义 `accessControlFilterResolverClassName` 的布尔 ACL 作用域（`ScopeData::fromRaw(true)`），`Default{,Portal}FilterResolver::resolve()` 会误发 `Filters\No`（`WHERE id IS NULL`），应绕过它直接应用 `mandatory`/`all`/`portalAll` 过滤器；
  - **PHPStan L8 `list<T>` 索引写（`$stack[count($stack) - 1] = ...`）与无 `sqlite::memory:`**：按计算下标修改 `list<T>` 顶部元素会报 `assign.propertyType`，可变栈应标注 `@var array<int, T>`；另本机 `php.ini` 仅启用 `pdo_mysql`（无 `pdo_sqlite`），`TransactionManager` 单测使用 mock `PDO` + mock `QueryComposer`。

- **`#220`–`#221`（`23d9179698`）干净目录重建（`390.39s`，5/5 PASS：`php -l` `0`、PHPStan Level 8 `0`、Unit `3,569/3,569` / `23,381` assertions、`NoteListAccessTest+ImportEmlAclHardeningTest+NoteAttachmentAccessTest` MariaDB 集成 `10/10` / `158` assertions、`tsc` `0` + HTTP `200`/`401` + `DROP DATABASE`/`REVOKE ALL PRIVILEGES`/`FLUSH PRIVILEGES` 清零）与 3 条踩坑（`4e16a72ae9` 同步）**：
  - **PHPStan L8 `TransactionManager::run()` 要求 `Closure`（非 `callable`）且循环游标需标注 `@var`**：向 `TransactionManager::run()` 传 `callable` 形参会报 `argument.type`（`expects Closure`），辅助方法参数须声明为 `Closure`；在 `while (true)` 外初始化为 `null` 的游标变量（如 `Services\Note` 中 `$cursorId = null`）需标注 `/** @var ?string $cursorId */`，防止 PHPStan L8 将 `$cursorId !== null` 收窄为 `alwaysFalse`；
  - **`Espo\Entities\Note` 无 `setTargetType()` 方法且 `Where\Scanner::__construct()` 须传 `EntityManager`**：集成测试夹具须调用 `$note->set('targetType', Note::TARGET_SELF)`（调用 `setTargetType()` 会抛 `Error: Call to undefined method`）；单测构造 `Espo\Core\Select\Where\Scanner` 须传入 `$entityManager`（`new Scanner($em)`），经反射调用 `DefaultRestorer::restoreRelatedLink()` 时须传入带合法外键定义的 `Espo\ORM\Defs\RelationDefs`；
  - **`DefaultImporter::__construct()` 精确 11 参签名、`MailMimeParser` 2 参构造及 `'in-Reply-To'` 小写 `'i'`**：`DefaultImporter::__construct()` 接收 `(EntityManager, Config, AssignmentNotificatorFactory, ParserFactory, LinkMultipleSaver, DuplicateFinder, JobSchedulerFactory, ParentFinder, AutoReplyDetector, EmailSaver, GroupFolderApplier)` 并要求 `Espo\Core\Mail\Message`（非 `Account\Storage\Message`）；`MailMimeParser::__construct()` 需传 `(EntityManager, MimeType)`；另 `DefaultImporter::processInReplyTo()` 按小写 `'i'` 键名 `'in-Reply-To'` 先查 `hasHeader()` 再查 `getHeader()`，单测须双双打桩防空过。

- **`#217`–`#219`（`f07d51e513`）干净目录重建（`483.75s`，5/5 PASS：`php -l` `0`、PHPStan Level 8 `0`、Unit `3,557/3,557`、`ImportEmlAclHardeningTest+PipelineTest+PartiallyLoadedEntityTest` MariaDB 集成 `20/20`、`tsc` `0` + HTTP `200`/`401` + `DROP DATABASE`/`REVOKE ALL PRIVILEGES`/`FLUSH PRIVILEGES` 清零）与 4 条踩坑（`fadce056bf` 同步）**：
  - **PHPStan L8 `WeakMap` 泛型赋值与类型化子类 `instanceof BaseEntity`**：对 `WeakMap<BaseEntity, array{...}>` 静态属性直接写 `self::$map ??= new WeakMap()` 会触发泛型不变性报错，须经带 `@var` 标注的局部变量初始化；形参已标注 `Note $entity` 时勿冗余写 `$entity instanceof BaseEntity`（触发 `instanceof.alwaysTrue`）；
  - **集成测试撤销 `Case` 权限须同步清空 `collaboratorsIds`（`NoteListAccessTest`）**：因 `scopes/Case.json` 开启 `"collaborators": true`，创建 `Case` 时 `Hooks\Common\Collaborators` 会自动把 `assignedUserId` 追加进 `Case.collaborators`，仅改派 `assignedUserId` 仍保留原属主协作只读/流权限，必须同步清空 `collaboratorsIds` 并断言 `!$acl->checkEntityRead($revokedCase)`；
  - **`BaseTestCase` 无内置 `authenticatePortal()` 且 `Acl::getPermissionLevel()` 返回非空 `string`**：Portal 集成测试须调 `$this->auth(userName: ..., portalId: ...)` + `$this->setApplication($this->createApplication(portalId: ..., reuse: true))`；单测 mock `Acl::getPermissionLevel()` 须返回 `''` 而非 `null`，经 `ReflectionClass::newInstanceWithoutConstructor()` 构造 `Services\Note` 与 mock `Note` 时须通过 `ReflectionProperty(BaseEntity::class, 'entityType')` 补齐 `entityType`；
  - **集成测试目录定位**：`NoteAttachmentAccessTest.php` 与 `NoteListAccessTest.php` 位于 `tests/integration/Espo/Stream/`（非 `Core/Acl/`），`Attachment` 套件位于 `tests/integration/Espo/Attachment/`。

- **`#215`–`#216`（`cd8b8e6bbf`）干净目录重建（`494.65s`，5/5 PASS：`php -l` `0`、PHPStan Level 8 `0`、Unit `3,546/3,546`、`PipelineTest+Email+Attachment` MariaDB 集成 `20/20`、`tsc` `0` + HTTP `200`/`401` + `DROP DATABASE`/`REVOKE ALL PRIVILEGES`/`FLUSH PRIVILEGES` 清零）与 4 条踩坑（`2f78449989` 同步）**：
  - **`Pipeline` 0-based `CreateStages`（`[0..N-1]`）vs 1-based `MoveService::reOrder()`（`[1..N]`）及无序级联恢复**：`Hooks\Pipeline\CreateStages` 写入 `0..5`，而 `MoveService::reOrderInternal()` 重写为 `1..6`；若 `DefaultRestorer::restoreRelatedLink()` 缺少 `ORDER BY` 且 `Pipeline\DeletedRestorer` 未延后批内校验，软删恢复会按随机主键序逐条触发 `reOrder()` 永久打乱阶段顺序；
  - **`Modules/Crm/Resources/metadata/entityDefs/Email.json` 声明 `Email.account` 为 `readOnly: true`**：`GlobalRestriction` 将 `readOnly` 归入 `TYPE_READ_ONLY`，令 `$acl->checkField('Email', 'account', Table::ACTION_EDIT)` **对管理员亦返回 `false`**；派生的 `Email.account` 填充须以 `ACTION_READ`（连同 `$parent.account` READ 与 `Account` 作用域 READ）门控；
  - **PHPStan 2.x 对象形状（`object{failed: bool}`）只读与闭包引用布尔收窄**：在传给 `TransactionManager::run()` 的闭包内修改 `bool &$flag` 会触发 `booleanNot.alwaysTrue` / `deadCode.unreachable`，而标注 `object{failed: bool}` 会触发 `assign.propertyReadOnly`；应传递普通 `stdClass` 状态容器并经私有 helper 读取标记；
  - **在 `User` 子类单测中 Mock `BaseEntity::$loader`**：`BaseEntity::$loader` 为 `readonly` 且 `Person::__construct()` 未透传 `$loader`；需构造带 mock `Loader` 的真实 `User` 实例时使用轻量匿名子类（`extends User`）直接调用 `BaseEntity::__construct(..., $loader)`。

- **`#210`–`#214`（`387801247b`）干净目录重建（`405.28s`，5/5 PASS：`php -l` `3,789` 文件 `0`、PHPStan Level 8 `0`、Unit `3,538/3,538`、`Email` 含 `ImportEmlAclHardeningTest` + `Attachment` + `Notification` MariaDB 集成 `24/24`、`tsc` `0` + HTTP `200`/`401` + `DROP DATABASE`/`REVOKE ALL PRIVILEGES`/`FLUSH PRIVILEGES` 清零）与 5 条高危踩坑（`fda22b7e51` 同步）**：
  - **MariaDB `LOCK TABLES`（`Locker::lockExclusive`）会破坏 `BaseTestCase` 事务保存点（`SQLSTATE[42000]: 1305 SAVEPOINT POINT_1 does not exist`）**：任意调用 `EntityManager::getLocker()->lockExclusive(...)` 的路径（如 `Mail\Importer\DefaultImporter::import()`）在 MariaDB/MySQL 上都会隐式提交当前事务并销毁 `BaseTestCase` 外层保存点；覆盖此类路径的真实 MariaDB 集成测试（如 `ImportEmlAclHardeningTest`）必须标注 `#[NoTransaction]`（`use integration\Core\NoTransaction;`）；
  - **`Container::get('fileStorageManager')` vs `getByClass()` 及 `BaseTestCase` 管理员夹具**：`Espo\Core\FileStorage\Manager` 按服务名 `'fileStorageManager'` 注册（未绑定至 `BindingContainer`，调 `getByClass()` 会抛 `LogicException`）；且勿在 `BaseTestCase` 集成测试中假设 `User` ID `'1'` 存在，应通过 `$this->createUser(['userName' => ..., 'type' => User::TYPE_ADMIN], [])` 显式建管理员；
  - **`AccessCheckerFactory` 绑定 `AclManager` 与 `ImporterTest` 严格 1 参 `EmailSaver::save()` Mock**：`AccessCheckerFactory` 在 `BindingContainer` 中显式绑定 `AclManager::class`，`Classes\Acl\*\AccessChecker` 声明 `public function __construct(private ?AclManager $aclManager = null) {}` 即可按内部/Portal 精确注入同时保持 0 参向后兼容；`DefaultImporter` 在 `$importingUser === null` 时须保持单参调用 `$this->emailSaver->save($email)` 以兼容上游 `ImporterTest::testImport1()`；
  - **LIFO 回滚幂等性、`noJoin: true` `VARCHAR` `HAS_ONE` 与 `User.userData` `foreignName: "id"`**：`RDBRepository::saveInternal()` 注册的内层回滚回调会在 LIFO 顺序中先于 Hook 回调执行，Hook `catch` + `addAfterRollbackCallback()` 不可用一次性 `$restored` 标志，须保证回滚闭包幂等；`HAS_ONE` 的 `noJoin: true` 生成 `VARCHAR`（`notStorable: true`）外键属性，且 `User.userData` 声明 `"foreignName": "id"` 使 `userDataName` 也带 `foreign: 'id'`，存在 `userDataId` 时切勿将 `userDataName` 误判为关系外键 ID；
  - **`dev/win/run-checks.ps1` 精确跳过参数**：该脚本无 `-SkipFrontend` 开关，跑定向真实 MariaDB 集成需传 `-SkipLint -SkipPhpstan -SkipUnit -SkipTsc -IncludeIntegration -RebuildTestBuild -IntegrationPaths @(...)`。

- **`#207`–`#209`（`84916d5226`）干净目录重建（`669.2s`，5/5 PASS：`php -l` 3,782 文件 `0`、PHPStan Level 8 `0`、Unit `3,505/3,505`、`Account+Stream+ImportTest` MariaDB 集成 `91/91`、`tsc` `0` + HTTP `200` `9,584` 字节）与 4 条高危踩坑（`713d6d4ebf` 同步）**：
  - **`run-checks.ps1 -TestDatabase <db>` vs `$env:ESPO_DB_TEST_NAME`（`SQLSTATE[HY000] [1044] Access denied`）**：仅设 `$env:ESPO_DB_TEST_NAME` 而不显式传 `-TestDatabase` 时，`dev/win/run-checks.ps1:230` 跳过 `db.ps1 -Action reset-db` 授权建库，导致自定义测试库全部报 `1044 Access denied`；务必直接传 `-TestDatabase <custom_db>` 或预先执行 `db.ps1 -Action reset-db -Database <custom_db>`；
  - **PowerShell `git show <ref>:<path> | Set-Content -NoNewline` 会吞掉全部换行符**：管道把 `git show` 标准输出按 `string[]` 逐行传入，`Set-Content -NoNewline` 将元素无分隔拼接，直接把提取的 PHP 文件压扁成一行；在独立抽检 worktree 中须改用二进制精确的 `git checkout <ref> -- <path>`；
  - **`Import::parseUpdateByLookupValue()` `JSON_OBJECT`/`JSON_ARRAY` 须与 `ORM\Mapper\Util::prepareValue()` 同口径序列化**：直接把 `\stdClass` 或 PHP `array` 塞进 `->where(...)` 会在 `BaseQueryComposer::quote()` 抛 PHP 8.4 `TypeError` 或被误编为 `SQL IN (...)` / `FALSE`（`[]`）；须统一以 `json_encode($parsed, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)` 序列化为字符串并在 `JsonException` 时转抛 `ValidationError`；
  - **`#207`–`#209` 精确构造签名与 PDO Mock 坑点**：`BaseQueryComposer::__construct()`（`MysqlQueryComposer`/`PostgresqlQueryComposer`）需传 `($pdo, $entityFactory, $metadata)`（3 参；PostgreSQL 以双引号包裹 `"table"."col"`）；`Import::__construct()` 第 5 参为 `Espo\Core\FileStorage\Manager`（非 `Utils\File\Manager`）、第 7 参为 `JobSchedulerFactory`（共 16 参）；未执行的 `new \PDOStatement()` 默认 `rowCount() === 0`，单测条件 `UPDATE` Hook 时务必显式 Mock `PDOStatement::rowCount()`。

- **`#204`–`#206`（`a5c8aca815`）干净目录重建（`726.8s`，5/5 PASS：`php -l` 3,779 文件 `0`、PHPStan Level 8 `0`、Unit `3,488/3,488`、`Account+Stream+ImportTest` MariaDB 集成 `90/90`、`tsc` `0` + HTTP `200` `9,584` 字节）与 5 条高危踩坑（`596a4c624f` 同步）**：
  - **`phpstan.neon` 固定目标 `phpVersion: 80200`（PHP 8.2）导致 `__clone()` 重赋 `readonly` 属性在 L8 报错**：尽管本机运行期 PHP 为 `8.4.28`（PHP 8.3+ 允许在 `__clone()` 重初始化 `readonly`），PHPStan L8 按 `80200` 校验并报 `property.readOnlyAssignNotInConstructor`（如 `BaseEntity::$relations`）；需克隆重绑的属性须声明为可变（`protected Relations $relations`）；
  - **`BaseEntity::set()` 会静默丢弃 `entityDefs` 未声明的属性**：在真实 `User` 实体上调用 `$user->set('customRuntimeFlag', true)` 若键不在 `entityDefs/User.json` 中会被静默忽略（PHPUnit mock 会掩盖此行为）；运行期内部会话标记（如 `User::isImpersonated()`）须使用私有 PHP 属性（`private bool $isImpersonated = false;`）及 getter/setter，同时避免经 `getValueMap()`/`toArray()` 泄漏；
  - **`RDBRelation::relateById()`/`unrelateById()` 传入仅含 `id` 的桩实体且跳过软删目标**：`AfterRelate`/`AfterUnrelate` Hook 收到不含 `type`/`accountId`/`defaultTeamId` 的桩实体，且 `relateById()` 对已软删目标静默 no-op（`getEntityById()` 过滤 `deleted = 0`）；Hook 须校验 `$entity->has(...)` 并重载实体，集成测试需先活跃关联再软删目标；此外 `afterUnrelate()` 保存已加载 `accountsIds` 的 `Contact` 时须传入 `skipAccountUnrelate` 并同步清理内存 `accountsIds`/`accountsNames`/`accountsColumns` 以防 `Contact\Accounts::setPrimary()` 复活已解绑 `Account`；
  - **`DateTime::createFromFormat()` 不带前导 `'!'` 会注入当前墙钟字段**：未加 `'!'` 时省略分量（如 `HH:mm` 的秒、`YYYY-MM` 的日）会用当前时间填充，导致 `DATETIME` `updateBy` 匹配 59/60 概率失败；务必使用 `'!' . $dateFormat` / `'!' . $dateFormat . ' ' . $timeFormat` 将未提供分量归零；
  - **Windows `git worktree` BEFORE/AFTER 抽检与 `dev/win/env.ps1` 客户端路径**：在独立 `git worktree` 内对 `vendor/` 或 `vendor/bin/` 建目录联接（junction）会导致 PHP `realpath()` 将 `vendor/composer/autoload_psr4.php` 映射回主工作区 `application/`（或重声明 `ComposerAutoloaderInit*`）；应使用 `--bootstrap` 动态重绑 PSR-4 或复制 `vendor/autoload.php` + `vendor/composer/` 且仅联接第三方包目录；另 `dev/win/env.ps1` 返回的 `$paths` 无 `.MysqlExe` 属性，定位客户端须用 `Join-Path $paths.MariaDbDir 'bin\mariadb.exe'` 且将 `db.ps1 -Action stop` 放进独立 `finally` 块。

- **`#202`–`#203`（`1887baec86`）干净目录重建（`624.4s`，5/5 PASS：`php -l` 0、PHPStan Level 8 `0`、Unit `3,466/3,466`、`Stream+ImportTest` MariaDB 集成 `84/84`、`tsc` `0` + HTTP `200`）与 4 条高危踩坑（`2ee2b60ffb` 同步）**：
  - **`RDBRelations::getPartiallyLoadedForeignEntity()` 在 `<link>Name === null` 时隐藏软删外键**：因 `Contact.account` 声明 `"deferredLoad": true`，当 `account_id` 指向软删 `Account` 且 `accountName === null` 时，调用 `$contact->getAccount()` 会回落 `SELECT ... WHERE deleted = 0` 并返回 `null`，绕过依赖 `$entity->getAccount()` 的 Hook；保存 Hook 中务必直接读取原始外键属性 `$entity->get(Contact::ATTR_ACCOUNT_ID)` 并经 `$entityManager->getEntityById()` 校验活跃记录；
  - **`Note\AccessChecker::checkEntityRead()` 普通管理员 vs `super-admin` 契约（`StreamApiAccessTest`）**：收窄顶部快路径至 `super-admin` 后，普通 `User::TYPE_ADMIN` 不再跳过 `isValidRdbParentType()` 或 `super-admin` `User` 父记录 READ 校验（`PostNotePin`/`DeleteNotePin` 对非法/非 RDB/`super-admin` 父记录返回 `Forbidden('No read access.')`，而 `User::TYPE_SUPER_ADMIN` 落到 `checkParent()` 返回 `Forbidden('No parent stream.')`），需同时保留 `pin-super-admin` 与 `pin-admin` 两组测试；
  - **`BaseEntity::get()` 对 `Entity::JSON_OBJECT` 自动深拷贝（`BaseEntity.php:334-336`）**：`EmailNotification\Processor` 中的浅拷贝 `clone $note` 对 `NoteAccessControl::apply()` 修改 `Note::data` 安全，因每次读 `get('data')` 均经 `$this->cloneObject($value)` 返回独立副本（注意 `relations` 与 `valueAccessor` 仍指向原实例）；
  - **EspoCRM `10.1.4` `#202`–`#203` 精确 FQCN 与构造签名**：`RDBRepository`/`RDBRelation`/`RDBSelectBuilder`/`RDBRelationSelectBuilder` 位于 `Espo\ORM\Repository\`（非 `Espo\Core\ORM\Repository\`）；`SystemRestriction` 为 `Espo\Core\Acl\SystemRestriction`；`Sanitizer` 为 `Espo\Core\PhoneNumber\Sanitizer`；`AssignmentCheckerManager`/`Helper` 位于 `Espo\Core\Acl\AssignmentChecker\`；`LanguageProxy` 为 `Espo\Core\Utils\Language\LanguageProxy`；`UserRepository`/`AuthLogRecordRepository` 位于 `Espo\Core\Authentication\Repository\`；`Api\Util` 为 `Espo\Core\Api\Util`；`Import::__construct()` 为 `(AclManager, EntityManager, Metadata, User, ...)`（无 `Config` 参数）。

- **`#199`–`#201`（`8267ef5940`）干净目录重建（`615.5s`，5/5 PASS：`php -l` 3,766 文件 `0`、PHPStan Level 8 `0`、Unit `3,455/3,455`、MariaDB 集成 `90/90` 含 `ImportTest`/`User`/`Role`、`tsc` `0` + HTTP `200`）与 3 条高危踩坑（`e5ef77e7df` 同步）**：
  - **切勿通过 `pwsh -File dev/win/run-checks.ps1 -IntegrationPaths @(...)` 传数组字面量**：`pwsh -File` 会把 `@(...)` 数组元素拆分绑定到位置参数 `-DbPort`（报 `Cannot convert value ... to type System.Int32`）；须在 PowerShell 会话内用 `& .\dev\win\run-checks.ps1 -IncludeIntegration -IntegrationPaths @(...)` 或经 `pwsh -Command` 调用（另注意集成目录路径为 `tests/integration/Espo/Core/Authentication`、`tests/integration/Espo/Core/Acl` 与目录 `tests/integration/Espo/User`，无 `UserTest.php`）；
  - **跨区域千分位正则 `[1-9]\d{0,2}` 与 PostgreSQL `NULLS FIRST` 语义差异**：`Import::transformIntString()` 与 `transformFloatString()` 的千分位首组正则须强约束 `[1-9]\d{0,2}`（不可用 `\d{1,3}`），否则 `'0.250'` 等 3 位小数会被静默放大 `1,000x` 为 `250`；另 PostgreSQL 下 `ORDER BY bool_col DESC` 会将 `NULL` 排在最前（`NULL > true > false`），恢复 `UserData` 优先取 2FA 行时应显式先查 `WHERE auth2FA = true` 再回落；
  - **EspoCRM `10.1.4` `#199`–`#201` 精确常量、ORM Mock 与 `PDOException` 形态**：`Email::GROUP_STATUS_FOLDER_TRASH` 值为 `'Trash'`（大写 `T`）；`Core\ORM\Entity::loadLinkMultipleField('teams')` 查 `'attributes'` 内的 `'isLinkMultipleIdList' => true` 并经 `$em->getRDBRepository($type)->getRelation(...)` 查询（非 `$em->getRelation(...)`）；`Authentication\Repository\UserRepository` 用 `findOneById()`；`MethodProvider` 位于 `Espo\Core\Authentication\Util\MethodProvider`；`Contact::getAccount()` 返回 `?Account` 而 `setAccount(?Link)` 返回 `Contact`；`RemoveOptions::fromAssoc([])` / `SaveOptions::fromAssoc([])` 无 `::create()`/`::default()`；`ValidationError` 暴露单数 `getFailure()`；单测合成 `PDOException` 的 `$e->errorInfo === null` 且 `$e->getCode() === 0`（须先判非空 `$e->errorInfo[0]` 并立即返回，再回落 `getCode()` / SQLSTATE 正则）。

- **`#197`–`#198`（`0ca6f3652f`）干净目录重建（`512.2s`，5/5 PASS：`php -l` 3,756 文件 `0`、PHPStan Level 8 `0`、Unit `3,439/3,439`、MariaDB 集成 `57/57` 含 `OAuthServer/RevokeServiceTest`/`ImportTest`/`Stream/RecordTest`、`tsc` `0` + HTTP `200`）与 4 条高危踩坑（`4002ab0acc` 同步）**：
  - **PHP 8.4 箭头函数禁止声明 `: void` 返回类型**：写 `fn (): void => $this->foo()` 会直接触发编译期致命错误（`A void method must not return a value`）；向 `TransactionManager::run($fn, $beforeStartCallback)` 等传入无返回回调时须使用标准闭包 `function (): void { ... }`；
  - **`InjectableFactory` 按 `implements` 声明顺序调用 `Di\*Aware` setter**：当 `setUser()` 依赖 `$this->aclManager` 刷新 `$this->acl`（如 `Core\Duplicate\Finder`）时，`implements` 顺序直接影响依赖装配（且需防范后续 `Di\AclAware::setAcl()` 用容器宿主 ACL 覆写用户绑定 ACL）；
  - **PHP `filter_var($str, FILTER_VALIDATE_INT)` 拒绝前导零十进制串（`'007'`）**：未在符号后剥离前导零时，`FILTER_VALIDATE_INT` 会将合法 CSV 补零整数（`'007'`、`'-007'`）判为 `false`；须先按严格格式校验并剥离前导零再作范围检查；
  - **EspoCRM `10.1.4` `#197`–`#198` 精确服务属性与构造签名**：`Notification\RecordService::setUser()` 存入 `$this->currentUser`（非 `$this->user`）；`Import::parseValue(CoreEntity, string, string)` 为 3 参且参数通过 `setParams()` 配置；`AuthorizationService::authorizeComplete()` 签名为 `($clientId, $response, $approved, $scopes)`；`DuplicateWhereBuilders\General` 构造为 `(Metadata, Defs, Config)`；`Acl{,Portal}\Note\AccessChecker` 构造为 `(DefaultAccessChecker, AclManager, EntityManager, Config)`；`CurrencyType` 构造为 `(Config)`；跑单测务必加 `--display-warnings` 及早暴露未定义属性告警。

- **`#194`–`#196`（`cbf433a857`）干净目录重建（`397.8s`，5/5 PASS：`php -l` 3,754 文件 `0`、PHPStan Level 8 `0`、Unit `3,428/3,428`、MariaDB 集成 `55/55` 含 `LeadConvertAtomicityTest`/`ImportTest`/`Stream/RecordTest`、`tsc` `0` + HTTP `200`）与 4 条高危踩坑（`cad7657bba` 同步）**：
  - **`Di\EntityManagerAware::setEntityManager()` 形参须为 `Espo\ORM\EntityManager`（PHP 8.4 逆变致命错误）**：将形参收窄为 `Espo\Core\ORM\EntityManager`（如 `Hooks\Notification\WebSocketSubmit`）会直接触发 PHP 8.4 接口兼容性致命错；须声明 `setEntityManager(\Espo\ORM\EntityManager $entityManager): void` 对齐接口；
  - **`InboxService::collectProvisionalGroupFolderIds()` 须统一使用 `checkReadAll()`**：以 `getLevel($user, GroupEmailFolder, ACTION_READ) !== Table::LEVEL_ALL` 替代 `!$this->aclManager->checkReadAll($user, GroupEmailFolder::ENTITY_TYPE)` 会与管理员/自定义 ACL mock 行为分叉；锁前与锁内组目录预检均须统一调用 `checkReadAll()`；
  - **PCRE `$` 允许匹配末尾 `\n` 与 `Get-EspoDevCredentials` 根账号属性名**：PHP PCRE `/^...$/u` 会放行末尾换行（如引号 CSV 浮点 `"12\n,34"` 截断为 `12.0`），必须用 `\A...\z` 严格锚定并校验 `$decimalMark === ''` 防 PHP 8 `ValueError`；另核心组 `dev/win/env.ps1` 的 `Get-EspoDevCredentials -RequireRoot` 暴露的是 **`$creds.DbRootPassword`**（无 `.RootPassword`/`.RootUser` 属性，须传 `--user=root`）；
  - **EspoCRM `10.1.4` `#194`–`#196` 精确构造/工厂 API**：`EmailNotification\Processor` 第 13 参为 `Espo\Core\Utils\Language\LanguageFactory`（`create(string $language)`），`OAuthServer\Login\LoginData` 须用 `new LoginData(null, null)`（无 `::create()`），`RemoveOptions` 用 `RemoveOptions::fromAssoc([])`，`Duplicate\Finder::__construct()` 第 2/3 参分别为 `SelectBuilderFactory` 与 `WhereBuilderFactory`。

- **`#190`–`#193`（`a2dd5c7906`）干净目录重建（`408s`，5/5 PASS：`php -l` 3,751 文件 `0`、PHPStan Level 8 `0`、Unit `3,408/3,408`、MariaDB 集成 `17/17` 含 `LeadConvertAtomicityTest`/`MergeTest`/`Stream/RecordTest`、`tsc` `0` + HTTP `200`）与 3 条高危踩坑（`63f7abdbb2` 同步）**：
  - **`Import::setUser()` 与 DI 注入 `RecordServiceContainer` 单例绑定陷阱**：调用 `$import->setUser($user)` 仅替换 `Import::$user`，DI 容器中的 `RecordServiceContainer` 仍绑定 `system` 用户，使 `checkIsDuplicate()` 成为跨用户 ACL 绕过神谕；须经 `InjectableFactory::createWithBinding()` 按用户构造 `Duplicate\Finder`（在 `setUser()` 时重置），在 `Finder` 中强制 `forUser($this->user)->withStrictAccessControl()` + 命中后 `acl->tryCheck(..., ACTION_READ)`，并保证 `read=own` 测试夹具的种子重复记录归属目标用户；
  - **`RDBSelectBuilder::forUpdate()` 启用非缓冲 `sth()` 引发 `PDO 2014` 及无 `select()` `LEFT JOIN` 陷阱**：`forUpdate()` 内部调用 `$this->sth()`，在 `foreach ($builder->forUpdate()->find() as $row)` 循环内直接执行 `$em->saveEntity()` 会在真实 MariaDB 抛 `PDO 2014 (Cannot execute queries while there are pending result sets)`，须先将有界批次收集进 PHP 数组以排空关闭游标；且须搭配显式本表标量 `->select([...])`（不含 `FOREIGN` 列）避免外联表锁放大及 PostgreSQL `FOR UPDATE` 外连接报错；
  - **EspoCRM `10.1.4` 精确实体/参数与输出过滤 API**：`Espo\ORM\Entity` 无 `isDeleted()`（须用 `(bool) $entity->get(Attribute::DELETED)`）；`ActionRenderer\Params` 暴露 `getData()`（非 `getOptions()`）；`Lead\Convert\Params` 通过 `new Params(bool $skipDuplicateCheck)` 构造（无 `::create()`）；`Record\Service::getEntity()` 会执行 `prepareEntityForOutput()` 清空 `read=no` 字段（如 `Lead.status`），事务不变量须在 `FOR UPDATE` 仓储行上复核。

- **`#187`–`#189`（`8b631409a3`）干净目录重建（`467s`，5/5 PASS：`php -l` 3,745 文件 `0`、PHPStan Level 8 `0`、Unit `3,384/3,384`、MariaDB 集成 `15/15`、`tsc` `0` + HTTP `200`）与 3 条高危踩坑（`63a72b0653` 同步）**：
  - **`GroupEmailFolder` 元数据不含 `skipNotifications` 等部分 `EmailFolder` 列（`SQLSTATE[42S22]`）**：对不同实体类型复用同一 `SELECT` 列表会触发 `Unknown column 'group_email_folder.skip_notifications' in 'SELECT'`；须通过 `Espo\ORM\Defs::tryGetEntity($entityType)->getAttributeList()` 动态筛选各实体真实可存储自有表列，避免硬编码跨实体字段；
  - **共享 `127.0.0.1:3306` 多 Agent 并发重启导致 `MySQL server has gone away`**：开发组共享 3306 实例在多任务并行重启/重置数据库时可能中断集成测试长连接（QA 流水线则始终使用独占隔离的 `127.0.0.1:3307` + 每 Worker 独立 Schema 避免干扰）；
  - **`TransactionManager::run()` PHPUnit Mock 静默空操作陷阱与 `-SkipTsc` / `$inspectedInBatch`**：对 `TransactionManager` 使用默认 `createMock()` 而不配置 `run()` 回调执行时，`run(Closure)` 会静默返回 `null` 导致事务体完全未执行却绿灯；单测必须为 `run()` 显式绑定 `willReturnCallback(fn ($cb) => $cb())`（另：`dev/win/run-checks.ps1` 支持 `-SkipTsc` 跳过前端类型检查；`UpcomingService` 有界回填分页使用 `$inspectedInBatch` 追踪每批实际检视条数）。

- **`#183`–`#186`（`0b10d88557`）干净目录重建（`405.3s`，5/5 PASS：Unit `2,889/2,889`、MariaDB 集成 `15/15` + HTTP `200`）与 4 条高危踩坑（`1971ec9064` 同步）**：
  - **`dev/win/env.ps1` 精确函数名与路径属性名**：`dev/win/env.ps1` 导出的是 `Get-EspoDevCredentials -RequireRoot`（非 `Get-EspoDbCredentials`），`Get-EspoPaths` 暴露的是 `$paths.MariaDbDir`（非 `$paths.MariaDbBin`——定位客户端须用 `Join-Path $paths.MariaDbDir 'bin\mariadb.exe'`）；
  - **保持 10.1.4 构造向后兼容的前提下为任意目标用户创建 `SelectBuilder`**：切勿新增可空构造参数（`InjectableFactory` 会解析为 `null`）；应实现 `Di\InjectableFactoryAware` + `Di\AclManagerAware` 并调用 `$this->injectableFactory->createWithBinding(SelectBuilder::class, BindingContainerBuilder::create()->bindInstance(User::class, $user)->build())`；
  - **`afterSave` 钩子中 `Note::getFetched('data')` vs `getData()` 与 PHPStan `method.unused`**：在 `afterSave`（如 `NoteMentionHookProcessor`）对比变更前后的 `Note` 元数据时，`$note->getData()` 已含内存新值，须从 `$note->getFetched('data')` 读取旧提及并按 `mb_strtolower` 大小写无关去重；重构后及时删除废弃私有辅助方法保持 PHPStan Level 8 `0 errors`；
  - **ORM / Record / Notification 精确单测类型**：`RDBRelation::where()` 返回 `Espo\ORM\Repository\RDBRelationSelectBuilder`（非 `RDBSelectBuilder`）；`SearchParamsFetcher` 位于 `Espo\Core\Record\SearchParamsFetcher`（非 `Core\Select\SearchParamsFetcher`）；`Notification\AccessChecker::__construct(EntityManager, Metadata, UserAclManagerProvider)` 第 2 参为 `Metadata`；`MassAction\Params` 须经 `Params::createWithIds($entityType, $ids)` 构造（无 `Params::create()`）。

- **`#179`–`#182`（`7af8e21541` 含 `dev-sec1`/`dev-sec2` 合并）干净目录重建（`607.0s`，5/5 PASS：Unit `2,864/2,864`、MariaDB 集成 `15/15`）与 4 条高危踩坑（`532a6b862f` 同步）**：
  - **PowerShell 裸写 `--flag=$obj.Prop` 串化整对象并向 stderr 泄凭据**：直接调用 `& $mariadbExe --port=$creds.DbPort` 会将整张凭据哈希表串化为 `@{...; DbRootPassword=...}.DbPort`（退出码 `9` 且报错打印密码）；务必用双引号与子表达式包裹：`"--host=$($creds.DbHost)" "--port=$($creds.DbPort)"`；
  - **Composer `register(true)` 会抢先于 `auto_prepend_file` 内的普通 `spl_autoload_register`**：临时跨提交抽查若在 `-d auto_prepend_file` 中仅调用 `spl_autoload_register(..., prepend: true)`，会在 Composer `register(true)` 之前执行而静默加载工作区类；须改用 `--bootstrap` 在 `require bootstrap.php` 之后前置注册并打印 `(new ReflectionClass(...))->getFileName()` 核验（QA 的 `scripts/qa/repro-bootstrap.php` 则直接改写 Composer `ClassLoader` 类图与 PSR-4 映射，不依赖注册顺序）；
  - **PHP 8.4 `mb_scrub()` 默认替代字符为 `'?'`（`0x3F`）而非 `"\u{FFFD}"`**：清理 URL 非法 UTF-8 字节时（如 `UploadUrlService`）若用 `str_replace("\u{FFFD}", '', mb_scrub(...))` 会残留字面量 `'?'`；须在 `try/finally` 内保存并恢复 `mb_substitute_character()`，临时设为 `mb_substitute_character('none')` 再调用 `mb_scrub($str, 'UTF-8')`；
  - **`dev/win/run-checks.ps1` 精确参数、Notification 集成路径与 `BaseEntity::getEntityType()` Mock 陷阱**：跳过检查参数为 `-SkipLint`/`-SkipPhpstan`（非 `-SkipPhpLint`/`-SkipPhpStan`），通知集成测试位于 `tests/integration/Espo/Tools/Notification`（非 `Espo/Notification`）；`createMock(User::class)`/`createMock(Note::class)` 跳过构造导致私有 `$entityType` 为 `null`（调 `final getEntityType()` 抛 `TypeError`），须用 `(new ReflectionProperty(BaseEntity::class, 'entityType'))->setValue($mock, User::ENTITY_TYPE)` 或实例化真实实体。

- **`#172`–`#176`（`e237e1e882` 含 `dev-sec2` 合并 `9a6e3304de`）干净目录重建（`852.8s`，5/5 PASS：Unit `2,377/2,377`、MariaDB 集成 `18/18`）与 5 条高危踩坑（`72c934225f` 同步）**：
  - **`CoreEntity::hasLinkMultipleField()` 仅查元数据不代表已加载内存**：`hasLinkMultipleField($field)` 检查的是 Schema 定义而非实体的内存水合状态；在读取 `$entity->get($field . 'Ids')` 前须先判 `$entity->has($field . 'Ids')`，否则回落 `$entityManager->getRelation($entity, $field)->find()`（避免部分加载实体返回 `null` 静默漏关系）；
  - **Merge 元数据与 Hook 夹具陷阱**：`Contact.portalUser` 为 `readOnly: true`（`entityDefs/User.json` 标 `User.contact` `"duplicateIgnore": true`，`entityAcl/User.json` 标 `User.contact` `"nonAdminReadOnly": true`），`Hooks/Common/Collaborators.php` 保存时自动将 `assignedUser` 加入 `Case.collaborators`，`File\Saver` 保存 `Document` 时会自动重写 `Attachment.relatedId`（构造文件劫持集成测试须以 SQL `UPDATE` 改 `fileId`）；
  - **PHPUnit `final BaseEntity::getEntityType()` 与 `ValueAccessor`**：`createMock(Email/Note/Attachment)` 跳过构造使 `final getEntityType()` 返回 `''`，须用真实实体或 `getMockBuilder()->setConstructorArgs([ENTITY_TYPE, ...])`；无 `ValueAccessorFactory` 的 `Notification` mock 须 `onlyMethods(['getRelated','getRelatedParent','getCreatedBy'])`；精确命名空间为 `Espo\Core\Utils\Acl\UserAclManagerProvider`、`Espo\Tools\User\PreferencesProvider`、`Espo\Modules\Crm\Entities\Document`、`Espo\Tools\Stream\RecordService\Helper`；
  - **原始 `SelectBuilder` 子查询、`getRaw()` 序列化与 `createUser()`/`SaveOption::CREATED_BY_ID`**：裸 `SelectBuilder::create()->from(...)` 子查询须显式加 `->where(['deleted' => false])`；单测 `json_encode()` 断言嵌套 `Select`/`WhereItem` 前须递归调用 `->getRaw()`；注意 `Stream/RecordTest::createUser(['userName'=>...], ['data'=>...])` 与 `Notification/RecordServiceTest::createUser('name', [Role::FIELD_DATA=>...])` 形参不同，且 `em->createEntity(..., [SaveOption::SILENT => true])` 设非系统创建人须传 `$options[SaveOption::CREATED_BY_ID]`；
  - **离线 Composer 缓存与脚本参数**：Packagist 偶发 TLS EOF（`curl error 35`）时 `composer install` 会自动命中 `D:\learn-data\.cache\composer` 完成重建；`dev/win/run-checks.ps1` 接受 `-IntegrationPaths @(...)`（非 `-IntegrationTarget`），新 Shell 调 `php` 须先 dot-source `dev/win/env.ps1` 并执行 `$null = Initialize-EspoToolEnv`。

- **`#154`–`#170` 干净目录重建、Puppeteer、MariaDB 11.4 强转、`dev/win/*` 与流/通知/Portal 16 条高危踩坑（`82ec6ca09a` / `0bb38a7822` / `06ae0cde6a` / `08111f8361` 同步）**：
  - **Puppeteer 跳过 Chromium 下载与 `npm ci` `>= 1,500s` 尾延迟（`82ec6ca09a` / `0bb38a7822`）**：执行 `setup-app.ps1` / `npm ci` 前设置 `PUPPETEER_SKIP_DOWNLOAD=true` 与 `PUPPETEER_SKIP_CHROMIUM_DOWNLOAD=true`，避免无头浏览器二进制下载卡死；干净目录重建 `npm ci` 尾延迟受上游 git 依赖波动影响，建议预留 `>= 1,500s` 超时预算；
  - **`dev/win/db.ps1` / `dev/win/env.ps1` 与 `run-checks.ps1` 约定（`0bb38a7822` / `06ae0cde6a` / `08111f8361`）**：核心组数据库托管脚本为 `dev/win/db.ps1 -Action start|stop|status`；获取凭据与路径（`Get-EspoDevCredentials` 含 PascalCase `DbRootPassword`、`Get-EspoPaths`）须 dot-source `dev/win/env.ps1`（非 `lib.ps1`）；`run-checks.ps1` 支持 `-SkipTsc`/`-SkipPhpstan`/`-IntegrationPaths`（独立校验 TypeScript 可直跑 `node_modules\.bin\tsc.cmd`）；
  - **ORM `WhereItem`、`withDeleted()`、MariaDB 11.4 `VARCHAR` 隐式强转与 `BINARY(REPLACE(...))` 分区（`82ec6ca09a` / `0bb38a7822` / `08111f8361`）**：`WhereItem` 放进裸 `$where[]` 时须按对象语义组合；查软删行须用 `SelectBuilder::withDeleted()`；MariaDB 11.4 中 `VARCHAR` 与数字 `0`/`1`/`[0]` 比较会触发隐式强转（须坚持正白名单 `Where\Item\Type`）；避免用有损 SQL 丢弃过滤代替精确的 `BINARY(REPLACE(...))` 分区与 `static` 边界校验（如 `RecordService::isValidBeforeNumber()`）；
  - **Stream / Notification / Portal / OAuth / PHPStan L8 陷阱（`82ec6ca09a` / `0bb38a7822` / `06ae0cde6a` / `08111f8361`）**：`Preferences.json` 默认 `notificationGrouping: true`（测非分组通知须显式设 `false`；另 `Database::processCreatedAndModifiedFieldsSave()` 以 `isset($options[SaveOption::CREATED_BY_ID])` 判断，传 `SaveOption::CREATED_BY_ID => null` **不会**写入 SQL `NULL`，而是静默回落当前用户 `'1'`，构造真实 `created_by_id IS NULL` 须显式执行 `UPDATE ... SET createdById = NULL`）；流入口须区分 `checkEntityStream()` 与 `ACTION_READ`，并注意 `'textFilter'`、`Note::DATA_ATTR_PERSON_*`、受限作用域 OAuth `SuperAdmin`、`Order\Applier` 裸关联排序、布尔作用域 `LEVEL_NO` 与 `READ=all` 下的 `Mandatory` 过滤、`Portal\Acl\Table::LEVEL_ACCOUNT`/`LEVEL_CONTACT`；在集成/单测中构造服务请用 `$this->getInjectableFactory()->create(...)`（而非 `$container->getByClass(...)`），单测 `User` 传 `new User(..., $ormCoreHelperMock)`，集成测 Portal 须用 `isPortal: true` / `Acl::class` 且先 CRM 鉴权再切 Portal 鉴权（`BaseTestCase::createUser($u, [Role::FIELD_DATA => ...])`、`Espo\ORM\Executor\QueryExecutor`）；PHPStan L8 下实现 `Di\AclManagerAware`/`Di\InjectableFactoryAware` 须声明显式可空属性，保留 BC 构造参数可用 `unset($streamService)` 并遵循 `: OrGroup` 等 LSP 返回类型。

- **`#148`–`#152`（`4c113efbf8`）Windows PowerShell 5.1 vs `pwsh` 7+、`Webhook\Manager` 内存缓存、前端 `innerText`/`$(el).text(undefined)` 与 `QueryHelper` `Email LEVEL_ALL` 4 条高危踩坑（`bd5acc02bb` 同步，干净目录重建全程 `518.62s` 5/5 PASS：`php -l` 3,639/0、PHPStan L8 0、Unit 2,155/2,155、MariaDB 5 套件 26/26、`tsc` 0 + HTTP 冒烟 `200/401/401/403`）**：
  - **Windows PowerShell 5.1（`powershell.exe`）vs `pwsh` 7+**：`dev/win/run-checks.ps1` 使用 `ForEach-Object -Parallel`（仅 PowerShell 7+ 支持），直接用 `powershell.exe -File` 会立即报 `Parameter set cannot be resolved`，且 `-File` 绑定数组会拍平逗号分隔的 `-IntegrationPaths`；务必使用 `pwsh -NoProfile -Command "& 'dev/win/run-checks.ps1' ... -IntegrationPaths @('A.php','B.php')"`（QA 脚本同样通过 `#Requires -Version 7.3` 强约束 `pwsh` 7+）；
  - **`Webhook\Manager` 容器解析与内存 `DataCacheAccess`（`#151`）**：`Espo\Core\Webhook\Manager` 通过 `containerServices.json` 注册为 `'webhookManager'`（未进 `BindingContainer`，调 `getByClass()` 会抛 `Binding does not exist`）；集成测试中须用 `$this->getContainer()->get('webhookManager')` 并直接调 `$webhookManager->addEvent(...)`——仅调 `clearCache()` 不会刷新已实例化单例的 `DataCacheAccess`；`finally` 须先删 `Webhook` 实体再调 `$webhookManager->removeEvent(...)`；
  - **原生 `innerText = undefined` vs jQuery `.text(undefined)` 与 `Portal\AclManager` 委派（`#150`/`#152`）**：前端通知视图 `el.innerText = undefined` 会渲染字面 `"undefined"`，而 `$(el).text(undefined)` 会落入 jQuery getter 返回空串 `""` 丢弃 `<a>` 链接，须统一用 `id ? <a> : <span>` + `?? ''`；PHP 侧 `Portal\AclManager` 会将非 Portal 用户经 `checkUserIsNotPortal()` 委派至 `$internalAclManager`，通知器显式拒绝 `$user->isPortal()` 可保证 CRM 与 Portal 一致；
  - **`QueryHelper` `Email` 记录级 READ 盲注神谕（`#152`）**：仅查 `Email` 字段级 ACL（`Email.from`/`Email.attachments`）而未核验 `getLevel(Email, ACTION_READ) === Table::LEVEL_ALL` 时，在 `Email: read=own/team` 下仍会留下挂在可读父流上的邮件笔记盲注神谕。

- **`#145`–`#146`（`cd78d8d997`）部分加载 `afterSave`/`afterRemove` 与 `RDBRelations::$setData` 保护、`Stream::handleAudited()` 与 ORM 单测接口陷阱及 `SelectBuilder`/`Acl::checkField()`/`dependeeAttributeList` 3 条高危踩坑（`54f4f9d597` 同步，干净目录重建全程 `643.04s` 5/5 PASS + HTTP 冒烟 `200/401/401/403`）**：
  - **部分加载 `UPDATE`/`DELETE` 与 `afterSave`/`afterRemove` 钩子（`#146`）**：仅在 `BaseMapper` 跳过 `RDBLoader::load()` 会使实体跨 SQL 保持 `isPartiallyLoaded === true`，导致 `afterSave` 调用 `isAttributeChanged()`/`getFetched()` 读回更新后新行、以及 `afterRemove`/`afterCommit`（如 `Hooks\Attachment\RemoveFile`）命中 `WHERE deleted = 0` 返回 `null`；须在 `RDBRepository::saveInternal()`/`removeInternal()` 针对需要变更前快照的路径提前 `ensureFullyLoaded()`（保留 `FOR UPDATE` 热路径零加载），并在 `BaseEntity::loadPartiallyLoaded()` 的 `finally` 恢复暂存 `RDBRelations::$setData` 避免外键水合清空关联写入；
  - **`Stream\Service::handleAudited()` 与 ORM 单测接口特性**：`handleAudited()` 创建的是 `Note::TYPE_UPDATE`（非 `Note::TYPE_STATUS`），状态字段值存于 `data->value`、非状态审计字段存于 `data->attributes->was`/`became`；`Database::__construct()` 接受 9 参数（第 9 参 `?RelationsMap`）；`RDBRelations::getRelationType()` 调用 `EntityDefs::tryGetRelation()`；`ORM\Query\Select` 经 `$q->getRaw()['withDeleted']` 暴露软删标志；PHP 数组解构 `[$a, $b] = $fn()` 按值拷贝会断开 `&$ref` 绑定（应改用状态对象）；
  - **`SelectBuilder` 默认排序回落、`Acl::checkField()` 独立性及 `Lead`/`User` `dependeeAttributeList`（`#145`）**：`SelectBuilder::applyFromSearchParams()` 仅在 `orderBy` 与 `order` 均为空时应用默认降序（仅传 `orderBy=number` 不传 `order` 会执行 `ASC`）；`Acl::checkField()`/`getScopeForbiddenFieldList()` 不检验作用域级 `read=no`（必须配对 `checkScope(..., ACTION_READ)`）；`Lead`/`User` `name` 依赖 `dependeeAttributeList`（`accountName`/`emailAddress`/`phoneNumber`/`userName`）；detached worktree 切回 AFTER 抽查前须先删掉拷贝的未追踪测试文件。

- **`#143`（`Round-40`）部分加载 `hasLoadedFetchedAttribute()` 配对、嵌套事务 `FOR SHARE -> FOR UPDATE` 锁升级死锁与 `npm ci` `>=1,200s` 超时预算 3 条高危踩坑（`9228e62cf2` 同步）**：
  - **部分加载 `BaseEntity` 写入未选中列（`modifiedAt`/`modifiedById` 等）经 `hasFetched()` 触发 `RDBLoader::load()`**：`SthCollection::fromQuery()` 会将所有非 `*` `select(...)` 行标记为 `isPartiallyLoaded = true`，仅查 `hasLoadedAttribute()`（`valuesContainer`）不足以防住 `isAttributeChanged() -> hasFetched() -> checkAttributeFetchedToFullyLoad()` 触发 `RDBLoader::load()`；须配对 `hasLoadedFetchedAttribute()`（`fetchedValuesContainer`），同时注意在启用 `afterSave`/`afterRemove` 钩子的普通保存/删除路径中，跳过预加载可能导致钩子读回更新后新行或已删 `null`（QA 已就 `203c4d6ed7` 发出 2 处 HIGH 预警）；
  - **嵌套事务下 `FOR SHARE` → `FOR UPDATE` 锁升级 AB-BA 死锁**：`RELEASE SAVEPOINT` 在 InnoDB/PostgreSQL 上均不释放行锁，外层事务内（`TransactionManager::isStarted() === true`）两阶段先 `forShare()` 后 `forUpdate()` 在并发刷新下必触发死锁，须在 `TransactionManager::isStarted() === true` 时 upfront 直接 `forUpdate()`（顶层保留 `forShare()`）；
  - **干净目录重建 `npm ci` 尾延迟预算**：`setup-app.ps1 -WithTestBuild` 实测区间 `156.85s`–`837.62s`（`203c4d6ed7` 全程 `982.60s`），自动化干净重建须预留 `>= 1,200s` 命令超时上限。

- **`#140`–`#141`（`Round-37`–`Round-39`，`19fefdabb9`）NTFS `mklink /J` 陷阱、LIFO 回滚回调、`Email` 持久抑制锁存与 JS 脱敏空值守卫 4 条高危踩坑（`437fde4779` 同步）**：
  - **Windows NTFS `mklink /J vendor` 污染 detached `git worktree` BEFORE-FIX 抽查**：将主仓 `vendor/` 软链/联接进 detached `git worktree` 时，PHP 解析 `vendor/composer/autoload_psr4.php` 内的 `__DIR__` realpath 会回指主仓 `application/`，产生假绿 `BEFORE_EXIT=0`；须经 `-d auto_prepend_file=scripts/qa/repro-bootstrap.php`（重写优化类图 + PSR-4）或自定义 `--bootstrap` 显式指向 worktree 并用 `ReflectionClass::getFileName()` 核实加载路径；
  - **`TransactionManager::addAfterRollbackCallback()` 按 LIFO（`array_reverse`）逆序执行**：在事务内 `saveEntity()`/`refreshEntity()` 之前注册 `WeakReference` 包装的回滚回调，才能在回滚时**最后**恢复初始快照 `S0`；同时同步锁内字段时必须同时调用 `set()` 与 `setFetched()`，避免 `BaseMapper::getValueMapForUpdate()` 因 `isAttributeChanged()` 静默跳过 `UPDATE`；
  - **部分加载 `Email` 跨 `updateFetchedValues()` 的持久 `bodyPlain` 抑制锁存**：不得以易失 `isAttributeWritten('body')` 兼任 ACL 清理抑制，应使用独立布尔锁存并纳入 `captureSaveState()`/`restoreSaveState()`，同时在 `getPartialLoadClearedMap()` 传播 `name->subject`、`fromString->fromName/fromAddress`、`replyToString->replyToName/replyToAddress`、`body->bodyPlain`；
  - **前端流/通知视图脱敏空值守卫与 `Config::get('personNameFormat')`**：脱敏后的 `data.*` 须使用 `?? ''`/`?? null` 并先判 `data.personEntityType && data.personEntityId` 防 `undefined === undefined` 误判与字面量 `"undefined"`；PHP 侧 `Espo\Core\Utils\Config` 为 `$config->get('personNameFormat')`（非 `getPersonNameFormat()`）。

- **`#138`（`Round-36`，`6f87f1601c`）惰性 `FOR UPDATE` 游标与部分加载 `clearedMap` 2 条高危踩坑（`4fac5cd8f7` 同步）**：
  - **`RDBSelectBuilder::forUpdate()->find()` 返回惰性 `SthCollection` 且 `EntityCollection` 实现 `Iterator`（非 `IteratorAggregate`）**：`RDBSelectBuilder::forUpdate()` 内部开启 `$this->sth()`，直接丢弃 `->forUpdate()->find()` 返回值会在 MariaDB/PostgreSQL 上执行 **0 条 SQL**（无任何行锁！）。预锁查询务必通过 `foreach ($col as $_) {}` 完整迭代排空（`O(1)` 内存并关闭游标）。在单元测试中若需对 `EntityCollection` 子类断言迭代发生，务必覆写 `rewind()`（而非 `getIterator()`），因 `EntityCollection` 实现 `Iterator`；
  - **部分加载 `BaseEntity`（`RDBLoader::load()`）与 `clearedMap` 及 `Email::getBodyPlain()`**：`RDBLoader::load()` 通过 `$entity->set()` 回填未加载列，会触发子类 `setInContainer()` 钩子；凡子类在写回底字段时解除依赖计算属性的 `clearedMap`，`BaseEntity::loadPartiallyLoaded()` 必须在 `finally` 中快照并恢复 `$clearedMap`（且 `Email::getPartialLoadClearedMap()` 在写入 `body` 时跳过 `bodyPlain` 回填），防止懒加载逆转 ACL `clear()` 或复活陈旧库内 `bodyPlain`。

- **`#134`–`#136` 事务快照钉死 / 纯数字 `WHERE IN` / `Notification` 加载顺序与 PowerShell `-File` 数组溢出 4 条高危踩坑（`de8b3ff620` 同步）**：
  - **InnoDB `REPEATABLE READ` 在 `FOR UPDATE` 之前的非锁读会钉死事务快照**：在 `TransactionManager::run()` 内于首个 `FOR UPDATE` 之前执行任意普通 `SELECT`，都会把整笔事务的 MVCC ReadView 钉死在 `T0`；务必将试探性发现查询全部移到 `TransactionManager::run()` **外部**，确保事务内第一条 SQL 即为 `SELECT ... ORDER BY id FOR UPDATE`，并在加锁后的闭包读取（如 `CategoryTree::afterRemove()`）使用 `->order(Attribute::ID)->forUpdate()` 执行当前读；
  - **PHP 纯数字字符串数组键在 ORM 批量 `WHERE IN` 中的隐式转 `int`**：直接用 `$entity->getId()` 作为批量映射表数组键会把全数字字符串 ID（如 `'12345'`）静默强转为 `int`；随后将 `array_keys($map)` 传入 `->where(['id' => ...])` 会生成未加引号的 `IN (12345)`（PostgreSQL 报 `42883` 类型错 / MariaDB 触发全表扫描）。映射表键务必加前缀 `"\0" . $id`，并单独维护 `list<string>` 供 `WHERE IN` 查询使用；
  - **`Notification\RecordService` 先加载后脱敏顺序与 `Note`/`Notification` 单测陷阱**：若在 `NoteAccessControl::apply()` **之后**才调用 `loadNoteFields()` 回填 `relatedName` 或 `attachments`，会把已脱敏清除的字段重新加载回来，务必先加载字段再执行 ACL 脱敏；另在编写 `Note`/`Notification` 单元测试时，注意 `Note` 使用 `Note::DATA_ATTR_PERSON_NAME`（`'personEntityName'`）、`Note::DATA_ATTR_FROM_STRING`（`'fromString'`）与字面量 `'statusStyle'`（无 `DATA_ATTR_*` 常量），而 `Notification::prepareSetFields()` 会调用 `$entity->getRelated()`（无 `ValueAccessorFactory` 时需 mock `getRelated()`/`getCreatedBy()`），且 `getNoteId()` 从 `data->noteId` 读取；
  - **PowerShell `-File` 数组变量参数溢出到位置参数 `-DbPort` 及干净重建 `npm ci` 超时**：通过 `pwsh -NoProfile -File dev/win/run-checks.ps1 -IntegrationPaths $paths` 传数组变量时，PowerShell `-File` 模式会把多余元素按位置参数溢出到 `-DbPort`（报 `Cannot convert value "tests/integration/..." to type "System.Int32"`）；务必在同会话用 `& 'dev/win/run-checks.ps1' ... -IntegrationPaths $paths` 或经 `pwsh -NoProfile -Command` 调用。同时完整干净目录重建因 `npm ci` 拉取 git 依赖耗时受网络/镜像波动（实测 ~200s–450s，`806b5b7551` 全程 `621.75s`），建议预留 `>= 720s` 超时预算。

- **`#128`–`#132` 事务锁 / 半取实体 / 关系恢复与 PHP 闭包 4 条高危踩坑（`ac3ee9612f` 同步）**：
  - **Savepoint 永不释放 `FOR UPDATE` 行锁（InnoDB & PostgreSQL）**：`RELEASE SAVEPOINT` 与 `ROLLBACK TO SAVEPOINT` 都**不会**释放已开启外层事务中持有的行锁；任何需要重新对新发现祖先/后代/键值加锁的重试循环（`CategoryTree::save()`/`remove()`、`MoveService`、`Merger::process()`）必须在循环前捕获 `$isNestedTx = $transactionManager->isStarted()`，嵌套事务下遇到并发变更立即以 HTTP `409 Conflict` 快速失败，切勿在持锁状态下二次发起 `FOR UPDATE` 引发死锁；
  - **半取实体上 `BaseEntity::isAttributeChanged($attr)` 在 `!hasFetched($attr)` 时恒返回 `true`**：对于未拉取全列的半取实体，`getFetched($attr)` 即使数据库列非空也返回 `null`；编写规范化或无变化短路（如将半取分类节点脱挂至根 `parentId = null`）时务必先用 `$entity->hasFetched($attr)` 守卫，确保旧闭包路径仍被加锁并删除；
  - **须在 `collectWrittenStagedBelongsToFkAttributes()` 之前还原 `RDBRelations::$setData`**：在延迟 1:1 `BELONGS_TO` UPDATE 期间，还原 `$entity->set($idAttr, $fetched)` 会触发 `BaseEntity::populateFromArrayItem()` → `$relations->reset(substr($idAttr, 0, -2))`；若自定义外键名与同级暂存关系名碰撞，仅在 `finally` 还原 `setData` 会导致该同级关系从 `$writtenFkAttributes` 遗漏；务必在延迟循环结束后立刻恢复 `setData` 并在 `finally` 中保留兜底恢复；
  - **PHP 箭头函数 `fn () => ...` 按值捕获与 EspoCRM 测试辅助陷阱**：在 PHPUnit `willReturnCallback` 中若闭包引用的变量后续才赋值，切勿使用 `fn () => $var`（应改用 `static function () use (&$var)`）；另注意 `Record\Service::read()` 返回 `ReadResult`（须先调 `->getEntity()` 再调 `->has()`/`->get()`）、`Select::getRaw()` 将连接存于 `'joins'`（非 `'leftJoins'`）、`BaseMapper` 单行 `FOR UPDATE` 的 `fetch()` 后应调 `closeCursor()`、`RDBSelectBuilder::select()`/`order()`/`forUpdate()` 原地修改 `$this->builder`（避免破坏部分单测 mock 链），且对应集成测试路径为 `tests/integration/Espo/Actions/ActionTest.php` 与 `tests/integration/Espo/ORM/RepositoryTest.php`（而非 `Espo/Core/Action/` 或 `RDBRepositoryTest.php`）。

- **ORM / InnoDB / EspoCRM 元数据 6 条高危踩坑（`c8ea41dfe0` 同步）**：
  - **`BaseEntity::set()` 写入 `FOREIGN_ID` 会重置 `RDBRelations::$setData`**：`BaseEntity::populateFromArrayItem()`（`BaseEntity.php:449-456`）对每个 `FOREIGN_ID` 的 `set()` 都会调用 `$this->relations->reset(substr($attribute, 0, -2))`；由于真实实体与 `$relationsMap` 共享同一 `RDBRelations` 实例，延迟外键保存临时清空/还原 `FOREIGN_ID` 时，必须在 `finally` 中成对使用 `$relations->captureSetData()` / `restoreSetData()`；单测直接构造 `BaseEntity` 时务必通过第 5 参数 `new BaseEntity(..., relations: $rel)` 传入共享实例，否则会掩盖此重置；
  - **InnoDB `REPEATABLE READ` 陈旧快照（ReadView）与 MariaDB `LEFT JOIN FOR UPDATE` 锁放大**：普通 `SELECT` 即使发生在 `SELECT id ... FOR UPDATE` 之后仍读取事务的陈旧 MVCC ReadView；而全实体 `FOR UPDATE` 回填又会在 MariaDB 下沿外键 `LEFT JOIN` 对 `Account`/`User` 等无关表触发排他锁放大。正确做法是用 `getOwnStorableAttributeList()`（仅本表可存非 `FOREIGN` 且无 `'select'` 参数列）配合可重入 `->forUpdate()` 完成无外键锁放大的新鲜当前读；
  - **Mock `FieldUtil::getAttributeList()` 会掩盖 `currency` 与 `currencyConverted` 真实元数据差异**：`fields/currency.json` 仅声明 `"actualFields": ["currency", ""]`（绝不包含单独的 `currencyConverted` 兄弟字段 `"converted"`），因此 `FieldUtil::getAttributeList($scope, $field)` 永远不会返回 `"{$field}Converted"`；务必改为校验 `FieldUtil::getFieldType($scope, $field) === FieldType::CURRENCY && FieldUtil::getFieldType($scope, $convertedField) === FieldType::CURRENCY_CONVERTED`，并针对加载真实 `fields/*.json` 的 `FieldUtil` 编写测试；
  - **`EmailAddressRepository::getEntityByAddressId($id, null, $onlyName=true)` 会破坏 `read = own`/`account` ACL**：传 `$onlyName = true` 仅拉取不含 `assignedUserId`/`createdById`/`accountId` 的残缺实体，导致 `Acl::checkEntityRead($person)` 对 `read = own`/`account` 用户误拒绝；调用 `checkEntityRead()` 前务必传 `$onlyName = false`；
  - **`Expression` 实现 `WhereItem` 接口与辅助连接表元数据陷阱**：判断查询项类型时务必先判 `$item instanceof Expression` 再判 `$item instanceof WhereItem`（`Expression::getRaw()` 返回 `string` 而非 `array`）；另 `Contact` 元数据排序定义使用小写自别名（`'contact.id:'`、`'contact.accountId:'`）并连接 `AccountContact`（无 `scopes/AccountContact.json`，会导致 `checkScopeRead('AccountContact')` 即使对超级管理员也返回 `false`），而 `Currency`/`EmailAddress`/`PhoneNumber` 连接需按归属字段做窄白名单放行；
  - **PHP `??` 面对显式 `null` 数组值与合并集成套件路径**：`['k' => null]['k'] ?? 'fallback'` 会误落入 `'fallback'`，测试断言键存在且值为 `null` 时务必同时使用 `assertArrayHasKey` + `assertNull`；另合并集成套件位于 `tests/integration/Espo/Tools/Merge/MergeTest.php`（而非 `Espo/Record/MergeTest.php`）。

- **切勿跳过 QA 封装脚本直接执行 `php vendor/bin/phpunit --testsuite integration`**：QA 全部三个集成执行器（`run-regression.ps1`、`verify-change.ps1`、`verify-repro.ps1`）均严格通过每轮隔离的 `TEST_CONFIG_PATH` 与 `TEST_DATABASE_*` 环境变量驱动 `Tester.php`，绝不依赖或修改仓库根目录的 `tests/integration/config.php`；若直接裸跑 `phpunit --testsuite integration`，会因缺少动态配置报 `Config tests/integration/config.php not found`。请始终通过 `scripts/qa/run-regression.ps1` 或 `scripts/qa/verify-change.ps1` 执行（全部 5 套独立 QA 入口脚本均在启动阶段统一调用 `Assert-QaEnvironmentPreflight` 闭失败预检；注意在干净新检出仓库中，`run-regression.ps1` 会自动执行 `composer install`，而 `http-smoke.ps1`、`verify-change.ps1`、`verify-repro.ps1` 与 `run-live-repros.ps1` 要求仓库已先完成 `composer install` 具备 `vendor/`，缺失时会在启库前通过 `-RequireVendor $true` 闭失败拦截）。
- **切勿跨 Git Worktree 用 NTFS Junction（`mklink /J`）或主仓库 `--bootstrap vendor/autoload.php` 共享 `vendor/`**：Composer 生成的 `vendor/composer/autoload_psr4.php` 通过 `__DIR__` 反推 `$baseDir`，经过 NTFS Junction 或在 detached `git worktree` 中直接传 `--bootstrap <main-repo>/vendor/autoload.php` 会静默回指主仓库 `application/Espo/`，导致改前验证误加载主工作区已修复代码而假绿。跨 worktree 务必独立执行 `composer install`（命中 `D:\learn-data\.cache\composer` 约 15s），或使用自定义 wrapper bootstrap 显式调用 `$loader->setPsr4('Espo\\', [$wt . '/application/Espo/']); $loader->setPsr4('tests\\', [$wt . '/tests/']);`（QA 侧的 `scripts/qa/repro-bootstrap.php` 与 `verify-change.ps1` 隔离 `$unitWorkDir` 已自动处理此问题）。
- **PHPStan L8 `Di\*Setter` trait 与 `GlobalRestriction` `entityDefs.readOnly` 陷阱（`941b1c58a5` 同步）**：
  - EspoCRM `Di\*Setter` trait（`ConfigSetter`、`MetadataSetter`、`InjectableFactorySetter`、`UserSetter`）声明了无原生类型属性（`protected $config;`）却标注非空 `@var`，直接写 `$this->config?->get(...)`（`nullsafe.neverNull`）或 `isset($this->config)`（`isset.property`）会被 PHPStan Level 8 拒绝，但单测直接实例化时运行期仍可能为 `null`；请通过局部变量 `/** @var ?Config $config */ $config = $this->config; $config?->get(...);` 或 `instanceof` 判空；
  - `GlobalRestriction` 会将 `entityDefs.<Scope>.fields.<field>.readOnly: true` 与 `links.<link>.readOnly: true` 折入 `TYPE_READ_ONLY`，导致 `Acl::checkField/checkLink(..., ACTION_EDIT)` **即使对 Admin 也返回 `false`**（如 `Meeting.account`、`Call.account`、`Task.account`、`Task.contact`、`Email.account`、`KnowledgeBaseCategory.order`、`Case.collaborators`）；切勿全局豁免 `entityDefs.readOnly`（否则会连带绕过 Entity Manager 管理员配置的只读字段），只能对核实过的内置派生/系统字段精确白名单放行。
- **`BaseTestCase` 外层事务会抑制 `addAfterCommitCallback()` 与 InnoDB `FULLTEXT` 索引可见性**：集成测试默认运行在 `BaseTestCase` 外层 `TransactionManager`（`tmLevel = 1`）未提交事务内，因此：① 注册在最外层提交后的回调（如 `Hooks\Attachment\RemoveFile` 物理删盘或 `Hooks\Integration\GoogleMaps` 提交后写 `config.php`）在测试方法体内不会触发；② **InnoDB `FULLTEXT` 索引不会对未提交事务中新建的行建索引**，导致真实 `MATCH(...)` 查询即使对 `admin` 也返回 0 行。涉及外层提交回调、真实 InnoDB `FULLTEXT`（`GlobalSearch`/全文检索）或 `$metadata->save()` + `reCreateApplication()` 元数据重建的测试方法，务必标注 `#[NoTransaction]`（导入 **`use integration\Core\NoTransaction;`**，注意无 `tests\` 前缀），并在 `finally` 中自行清理 DB/磁盘/自定义元数据残留。
- **`TransactionManager::rollback()` 嵌套 savepoint `$startLevel` 守卫与 `PDO::FETCH_ASSOC` 整数外键比较**：
  - `TransactionManager::rollback()` 会在调用 `rollbackToSavepoint()` 之前先递减 `$this->level`；开启嵌套 savepoint 时务必先捕获 `$startLevel = $tm->getLevel()` 并在 `catch` 中用 `while ($tm->getLevel() > $startLevel)` 守卫，避免异常重试时误回滚外层事务；
  - `PDO::FETCH_ASSOC` 对整数外键列可能返回原生 PHP `int` 而 `Entity::getId()` 返回 `string`，比较时请使用 `(is_string($v) || is_int($v)) && (string) $v === $id`，避免松散 `==` 或裸 `===` 误判。
- **EspoCRM 10.1.4 集成测试常见 API 坑点（`auth()` vs `authenticate()` / `SaveOptions` / `Integration` 仓库 / 符号链接 `data/` 权限 / 内联附件与 WYSIWYG 夹具）**：
  - 在 `BaseTestCase` 测试中途切换用户时，仅调用 `$this->auth($username)` 只记录凭据而不登录、也不重置容器中的 `user`/`acl` 服务（测试仍静默以原用户身份执行）；中途切用户务必调用 `$this->authenticate($username)`（或搭配 `$this->reCreateApplication(reuse: false)` 重建全新容器与 `EntityManager`）；
  - 构造 `Espo\ORM\Repository\Option\SaveOptions` 必须用 `SaveOptions::fromAssoc([])`（10.1.4 无 `::default()`/`::create()`，注意命名空间为 `Espo\ORM\Repository\Option\` 而非 `Espo\Core\ORM\...`）；
  - `Espo\Repositories\Integration::getById()` 在行缺失或软删时**不会**返回 `null`，而是合成未保存实体（`isNew() === true`），因此检查真实已提交行必须用 `$repo->where([Attribute::ID => $id])->findOne()`，而在 `#[\integration\Core\NoTransaction]` 清理软删行时需经 `$em->getQueryBuilder()->select()->from(Integration::ENTITY_TYPE)->where([Attribute::ID => $id])->withDeleted()->build()` 配合 `$repo->clone($query)->findOne()`（`RDBSelectBuilder` 自身无 `withDeleted()` 方法）；
  - `Permission::getRequiredPermissions()` 使用 `Util::toAbsolutePath()` 而非 `realpath()` 匹配 `writableMap['data']`，在符号链接 `data/` 目录下传入 `realpath()` 路径会丢失组写权限（退化为 `0644`），务必传未展开的 `data/...` 路径；
  - 创建正文含 `?entryPoint=attachment&id=<id>` 的 `Template` / `EmailTemplate` / `KnowledgeBaseArticle` 夹具时会触发 `Hooks\Common\InlineAttachment`，自动将该 `Attachment` 的 `related` 关联改挂到夹具实体（测跨属主访问时须在创建后显式解绑或重设）；且 `KnowledgeBaseArticle.isHtml` 默认为 `false`（`hasPlain: true`），针对 `WysiwygCheck::extractAttributeIds()` 构造夹具时须显式传 `'isHtml' => true`。
- **PHP 纯数字字符串数组键强转陷阱**：在 PHP 中，`get_object_vars((object) ['123' => 1.5])` 及以纯数字字符串（如电话号码 `'15557708822'` 或数字货币键）为键的关联数组会将键静默强转为 `int`（即使 PHPStan 标注为 `string`）；遍历键时务必显式校验/规范化（如 `is_string($k)` 或 `(string) $k === $expected`）。
- **PHP 8.4 `clearstatcache(true, $path)` 相对路径陷阱、`bootstrap.php` 覆写 `include_path` 与 CLI OPcache 测试开关**：
  - 对相对路径（如 `'data/config.php'`）或混用斜杠路径调用 `clearstatcache(true, $path)` 在 PHP 8.4 下会清除 **0** 条 `realpath_cache` 项；涉及相对路径或符号链接（如 `data/`）的配置文件刷新务必调用无参 `clearstatcache(true)`，并搭配 `opcache_invalidate($path, true)`（若 `realpath($path)` 与 `$path` 不同需一并失效）；
  - `bootstrap.php:31` 执行 `set_include_path(dirname(__FILE__))` 会**直接替换**（而非前置拼接）原有 `include_path`；子进程测试若先 `require bootstrap.php` 再 `chdir($tempDir)` 后执行相对 `include('data/config.php')`，会静默命中主仓库的 `data/config.php`，务必在 `chdir($tempDir)` 后显式调用 `set_include_path($tempDir . PATH_SEPARATOR . get_include_path())`；
  - 编写 PHP 8.4 真实 CLI OPcache 回归测试时：`opcache.file_update_protection=2`（默认值）会跳过 2 秒内刚修改的文件，`php.ini` 中 `opcache.enable=0` 会覆盖 `-d opcache.enable_cli=1`，且对已加载扩展重复传 `-d zend_extension=opcache` 会触发重复加载告警；应先检测 `!extension_loaded('Zend OPcache')` 决定是否追加 `-d zend_extension=opcache`，并传 `-d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.restrict_api= -d opcache.file_update_protection=0`，随后断言 `opcache_is_script_cached()` 生效。
- **Windows CP1252 `ctype_alpha()` 区域陷阱、PCRE 回溯失败开放、Lexbor HTML5 复杂度护栏与瞬时 `npm ci` 404 / 自定义测试库清理**：
  - 在 Windows PHP 8.4 默认 `English_United States.1252` 区域下，`ctype_alpha("\xE9")` 返回 `true`，会破坏仅接受 ASCII 的词法/HTML5 标签解析器；编写 ASCII 解析逻辑务必改用显式字节范围比较 `($ch >= 'a' && $ch <= 'z') || ($ch >= 'A' && $ch <= 'Z')`；
  - 针对 `>1 MB` 输入的懒惰正则（如 `/<!--.*?-->/s`）易触及 `pcre.backtrack_limit`（默认 `1,000,000`）并返回 `null`，配合 `?? $content` 会形成**失败开放**；同时 PHP 8.4 内置 Lexbor `\Dom\HTMLDocument` 在独立文档模式下不会剥离前导 UTF-8 BOM（`\xEF\xBB\xBF`），且在深度嵌套标签、单元素 4 万唯一属性、Adoption Agency 格式元素与 Active Formatting Element（AFE）重构克隆下存在 `O(N^2)` CPU / OOM 放大，必须在进入 `\Dom\HTMLDocument` 前置严格单调 `O(N)` 复杂度护栏；
  - 执行 `npm ci` 时，EspoCRM 的 `git+ssh://` 依赖（`bullbone`、`frontend-build-tools`、`selectize-for-espo` 等）会针对未锁定的传递构建 devDeps 向实时 `registry.npmjs.org` 触发嵌套 `npm install --force`；上游刚发布时可能出现瞬时 CDN 404（伴随无害的 Windows `EPERM rmdir` 清理告警），等待传播后重跑即可恢复；另注意临时 `phantomjs.exe` shim 编译于 `D:\learn-data\.tmp\npm-shims\phantomjs.exe`（非 `tools\bin` 下）；
  - 执行独立目录端到端重建验证脚本时，应将 `DROP DATABASE` + `REVOKE ALL PRIVILEGES` + `FLUSH PRIVILEGES` 放入外层 `finally` 块（而不仅放在检查通过之后），防止前置参数拼写错误或中途失败遗留临时测试库；使用核心组 `dev/win/run-checks.ps1 -IncludeIntegration -TestDatabase <custom>` 时已支持自定义测试库自动建库授权与受保护库校验（另注意 `Get-EspoDevCredentials` 返回 PascalCase 属性名 `DbRootPassword` 而非 `rootPassword`）。
- **PHPUnit `class-aliases.php` 抢先加载陷阱（`auto_prepend_file`）**：`vendor/bin/phpunit` 会在解析 `--bootstrap` 之前先 `require vendor/autoload.php`，从而触发 `vendor/composer/autoload_files.php` 里的 `application/Espo/Resources/defaults/class-aliases.php` 抢先从主仓库加载 `Espo\ORM\Repository\Option\SaveContext`；QA 侧 `verify-change.ps1` 与 `verify-repro.ps1` 在启用 `ESPO_QA_OVERRIDE_APP_DIR` / `ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR` / `ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS` 时已自动通过 `-d auto_prepend_file=scripts/qa/repro-bootstrap.php`（带延迟 `ESPO_QA_REPRO_BOOTSTRAPPED` 守卫与预加载仓库 `Espo\*` 类闭失败 `RuntimeException`）在 `vendor/bin/phpunit` 首行之前完成 `Espo\`/`Espo\Custom\`/`Espo\Modules\`/`tests\integration\` 优化类图重写与支持类隔离。
- **PowerShell `git archive | tar` 二进制管道陷阱与导出补丁/`git show`/双引号 SQL 坑点**：在 Windows PowerShell 中直接执行 `git archive <ref> ... | tar -x -C <dir>` 会报 `tar.exe: Error opening archive: Failed to open '\\.\tape0'`（因 PowerShell 管道按文本序列化而非原始字节流，且 BSD `tar.exe` 未传 `-f -` 时默认打开磁带设备）；如需手工归档解包，必须先落临时文件 `git archive --format=tar -o <file>.tar <ref> ...` 再 `tar -xf <file>.tar -C <dir>` 并在 `finally` 删除 `.tar`（QA 脚本本身不依赖 `tar`，完全采用纯 PowerShell + `git show`/`robocopy`）。另切勿把 `git diff` 或 `git show <ref>:<path>` 管道传给 `Set-Content -NoNewline`（PowerShell 按行流式传递会把整份补丁/文件拼成单行破坏 `//` 注释与 PHP 词法），导出 patch 务必使用 `git diff --output=<path> -- <files>`，跨提交导出文件内容务必使用 `(git show <ref>:<path>) -join "`n"`（或 `Copy-Item` / `git checkout <ref> -- <path>`）；在 PowerShell 双引号字符串中执行 `mariadb.exe --execute "..."` 时，SQL 标识符反引号需写成 ``` `` ```（否则 PowerShell 将单个 `` ` `` 视为转义符）；连接 `127.0.0.1` 免密回环时，`mariadb.exe` 会在 stderr 输出良性提示 `WARNING: option --ssl-verify-server-cert is disabled, because of an insecure passwordless login.` 且退出码仍为 `0`（属预期行为）。
- **方法级过滤快跑与元数据重建注意**：QA 侧通过 `scripts/qa/run-regression.ps1 -Suite qa-regression -Filter <methodName> -SkipInstallSmoke`（核心组对应 `dev/win/run-checks.ps1 -IncludeIntegration -IntegrationPaths @('--filter','<methodName>','<suite>')`）可在 ~15s 内定向复验单条用例；若改动涉及 `Resources/metadata/*.json`、Hook 或新增 PHP 类，务必不要传 `-SkipBuild`（核心侧须传 `-RebuildTestBuild`），让构建包重新同步后再跑。

### 5.4 一键验证入口

```pwsh
# 1. 环境预检（确认 PowerShell >=7.3、64 位 PHP 8.4、27 项必选扩展含全部 composer.lock 硬依赖与 bcmath/session、GD FreeType/PNG/JPG/GIF/WEBP（imagettftext/imagepng/imagecreatetruecolor 及全部 17 项编解码与绘图函数）、exif_read_data、100 项核心类 ZipArchive/finfo/Dom\HTMLDocument/Dom\HTMLElement..DocumentFragment/PDO/PDOStatement/PDOException/RuntimeException/DOMDocument/DOMXPath/DOMElement/DOMAttr/DOMCharacterData/DOMText/DOMDocumentFragment/DOMNode/DOMNodeList/DOMException/SimpleXMLElement/Phar/XMLWriter/XMLReader/DateTimeZone/DateTimeImmutable/DateTime/DateInterval/DatePeriod/DateInvalidTimeZoneException/DateMalformedStringException/DateMalformedIntervalStringException/Random\RandomException/Reflection*/Recursive*/FilesystemIterator/FilterIterator/RecursiveFilterIterator/IteratorIterator/AppendIterator/RegexIterator/RecursiveRegexIterator/SplFileInfo/SplTempFileObject/Closure/Generator/OpenSSLCertificate/OpenSSLAsymmetricKey/GdImage/CurlHandle/Socket/InflateContext/DeflateContext/InvalidArgumentException/LogicException/ValueError/DivisionByZeroError/TypeError/ErrorException/UnexpectedValueException/DomainException/RangeException/OutOfBoundsException/SplFileObject/DirectoryIterator/JsonException/stdClass/Exception/Error/AssertionError/Attribute/Directory/BadMethodCallException/ArrayIterator/ArrayObject/EmptyIterator/SplFixedArray/SplObjectStorage/WeakMap/WeakReference、10 项核心接口 ArrayAccess/Iterator/IteratorAggregate/Countable/Traversable/JsonSerializable/BackedEnum/UnitEnum/Stringable/SessionHandlerInterface、curl_init/curl_setopt/curl_setopt_array/curl_exec/curl_errno/curl_error/curl_getinfo/curl_reset/curl_close/curl_version、dns_get_record/openssl_*/inet_pton/inet_ntop/password_hash/password_verify/random_bytes/random_int/session_*、263 项核心运行期函数（含 class_exists/extension_loaded/array_map/array_merge/is_subclass_of/array_key_exists/array_fill_keys/is_callable/spl_object_id/array_flip/spl_autoload_functions/func_num_args/lcfirst/htmlspecialchars/array_splice/array_intersect_key/constant/date_default_timezone_set/spl_object_hash/max/get_loaded_extensions/gettype/stream_get_wrappers/abs/chmod/floor/ceil/min/php_sapi_name/strtotime/is_resource/is_int/is_numeric/is_float/is_bool/is_object/is_null/feof/range/end/date/ucwords/func_get_args/intval/strval/floatval/array_merge_recursive/mt_rand/str_pad/pow/hexdec/octdec/str_split/array_reduce/rawurlencode/base_convert/array_diff_key/number_format/nl2br/asort/fgets/touch/uksort/stat/phpversion/dechex/get_debug_type/array_find/array_find_key/iterator_count/is_countable/getimagesize/ob_get_contents/ob_clean/long2ip/crypt/strcmp/sscanf/get_class_methods/mt_getrandmax/addslashes/trigger_error/print_r/filter_input/gethostname 等）、open_basedir/auto_prepend_file/auto_append_file/filter.default/max_input_nesting_level>=16、file_uploads=On/max_file_uploads>=20/enable_post_data_reading=On、PHP CLI OPcache、openssl.capath、session.save_path、proc_*/getmypid/escapeshellarg/putenv、stream_socket_server/stream_socket_accept/stream_socket_get_name/fsockopen/stream_set_timeout/stream_get_contents 临时回环绑定与连接、tempnam、robocopy、git、Composer、MariaDB 11.4、端口 8081/3307）
pwsh -File scripts/qa/check-env.ps1

# 2. 仅跑单元测试（无需启动 MariaDB）
pwsh -File scripts/qa/run-regression.ps1 -Suite unit -SkipInstallSmoke

# 3. 跑 QA 高频缺陷回归（自动起停独立 MariaDB 3307 + 纯 PS 组装 + 安装与 HTTP 8081 冒烟）
pwsh -File scripts/qa/run-regression.ps1 -Suite qa-regression

# 4. 活 Bug 真实复现验证（支持 -TargetRef / -Only / -ExpectAllReproduced / -ExpectAllFixed）
pwsh -File scripts/qa/run-live-repros.ps1 -Only BUG-06-import-acl-bypass

# 5. 全量回归（unit + integration）
pwsh -File scripts/qa/run-regression.ps1 -Suite all
```

完整 QA 回归流水线参数、活 Bug 复现（`run-live-repros.ps1`）、一键变更验证（`verify-change.ps1`）、未修复对比证明（`verify-repro.ps1`）与报告规范，详见 **[`docs/QA.md`](./QA.md)**。
