# EspoCRM 10.1.4 Local Windows Development & Test Environment

Portable, reproducible, admin-free Windows development and test environment for EspoCRM `10.1.4` (`php >= 8.4.0 < 8.6.0`, MariaDB `>= 10.6.0`).

## 1. Installed Portable Toolchain

All tools are installed as portable zip archives under `D:\learn-data\tools` (no MSI/admin installers, no system registry modifications, no large writes to `C:`).

| Component | Version | Path | Notes |
|---|---|---|---|
| **PHP** | `8.4.28` (NTS VS17 x64) | `D:\learn-data\tools\php\php.exe` | Configured via `D:\learn-data\tools\php\php.ini` (`memory_limit=1024M`, `max_execution_time=180`, `post_max_size=50M`, `upload_max_filesize=50M`, `date.timezone=UTC`) |
| **Mozilla CA Bundle** | Current (`curl.se/ca/cacert.pem`) | `D:\learn-data\tools\php\extras\ssl\cacert.pem` | Wired to `curl.cainfo` and `openssl.cafile` in `php.ini` |
| **Composer** | `2.11.3` | `D:\learn-data\tools\composer\composer.bat` (`composer.phar`) | Wrapper invokes `D:\learn-data\tools\php\php.exe` |
| **MariaDB** | `11.4.14` LTS (Win64) | `D:\learn-data\tools\mariadb\bin\mariadbd.exe` | Portable zip; includes `mariadb.exe`, `mariadb-admin.exe`, `mariadb-install-db.exe` |
| **Node.js / npm** | `v26.13.1` / `11.20.0` | `D:\learn-data\tools\node\` | Pre-installed portable Node toolchain |
| **GitHub CLI** | Installed | `D:\learn-data\tools\gh\` | Pre-installed |

### Enabled PHP Extensions
All EspoCRM required and recommended extensions are enabled and verified:
- **Required**: `json`, `openssl`, `mbstring`, `zip`, `gd`, `iconv`
- **Recommended / DB / Crypto / Dev**: `bcmath`, `ctype`, `curl`, `dom`, `exif`, `fileinfo`, `gmp`, `intl`, `mysqli`, `PDO`, `pdo_mysql`, `sockets`, `sodium`, `xml`, `xmlwriter`

### Temp & Cache Isolation (Keep `C:` Clean)
All scripts configure these environment variables automatically (`dev/win/env.ps1`):
- `TEMP` / `TMP` = `D:\learn-data\.tmp`
- `COMPOSER_CACHE_DIR` = `D:\learn-data\.cache\composer`
- `COMPOSER_HOME` = `D:\learn-data\.cache\composer-home`
- `npm_config_cache` = `D:\learn-data\.cache\npm`

---

## 2. Network, Port Split & Security Architecture

- **Loopback-only binding**: Both MariaDB (`--bind-address=127.0.0.1`) and PHP built-in dev server (`127.0.0.1:<port>`) bind **strictly** to `127.0.0.1`. Never bind `0.0.0.0`.
- **Zero secrets in Git**: No passwords or secrets are hardcoded in any tracked repository file.
  - On first `dev/win/db.ps1 -Action init`, cryptographically random local dev credentials are generated and written **outside** the repository to `D:\learn-data\tools\mariadb\dev-credentials.json` (with current-user ACLs).
  - All credentials can also be overridden via environment variables:
    - `ESPO_DB_HOST` (default `127.0.0.1`), `ESPO_DB_PORT` (default `3306`), `ESPO_DB_NAME` (default `espocrm_core`), `ESPO_DB_TEST_NAME` (default `espocrm_core_test`)
    - `ESPO_DB_USER`, `ESPO_DB_PASSWORD`, `ESPO_DB_ROOT_PASSWORD`
    - `ESPO_ADMIN_USER`, `ESPO_ADMIN_PASSWORD`
    - `ESPO_CREDENTIALS_FILE` (override path to credentials JSON)

### Team Isolation Matrix

| Team | Workspace | HTTP Server | MariaDB Port | MariaDB Data Dir | Schemas |
|---|---|---|---|---|---|
| **crm-core** | `D:\learn-data\espocrm` (`ai-lab/hardening`) | `127.0.0.1:8080` | `127.0.0.1:3306` | `D:\learn-data\tools\mariadb\data` | `espocrm_core`, `espocrm_core_test` |
| **crm-qa** | `D:\learn-data\espocrm-qa` (`ai-lab/qa`) | `127.0.0.1:8081` | `127.0.0.1:3307` | `D:\learn-data\.tmp\espocrm-qa-mariadb-data` | `espocrm_qa`, `espocrm_qa_test` |

`crm-core` scripts **never** bind or touch ports `3307` or `8081` (`crm-qa`'s MariaDB/HTTP ports) or `crm-qa`'s data directory. All `crm-core` DB scripts (`db.ps1`, `setup-app.ps1`, `run-checks.ps1`) resolve the MariaDB port identically via `Resolve-EspoDbPort` in `dev/win/env.ps1`: explicit `-Port`/`-DbPort` > `ESPO_DB_PORT` > `dbPort` in `dev-credentials.json` > `3306`.

---

## 3. Quick Start (`crm-core`)

Run all commands from `D:\learn-data\espocrm` in PowerShell (`pwsh`):

```powershell
# 1. Install or verify portable PHP 8.4, Composer, and MariaDB 11.4 (idempotent)
pwsh -NoProfile -File dev/win/install-tools.ps1

# 2. Initialize MariaDB data dir, my.ini (127.0.0.1:3306), local credentials & core schemas
pwsh -NoProfile -File dev/win/db.ps1 -Action init

# 3. Install Composer/npm deps, build frontend, reset & cleanly install EspoCRM into espocrm_core
#    (Automatically stops MariaDB on exit if it started MariaDB; pass -KeepDbRunning to leave it up)
pwsh -NoProfile -File dev/win/setup-app.ps1
# Include integration test build (build/EspoCRM-10.1.4):
# pwsh -NoProfile -File dev/win/setup-app.ps1 -WithTestBuild
# Fast DB/app reinstall without re-running composer/npm/grunt:
# pwsh -NoProfile -File dev/win/setup-app.ps1 -SkipDeps

# 4. Start / inspect / stop local PHP dev server on 127.0.0.1:8080
pwsh -NoProfile -File dev/win/server.ps1 -Action start -Port 8080
pwsh -NoProfile -File dev/win/server.ps1 -Action status -Port 8080
pwsh -NoProfile -File dev/win/server.ps1 -Action stop -Port 8080

# 5. Manage MariaDB on 127.0.0.1:3306
pwsh -NoProfile -File dev/win/db.ps1 -Action status
pwsh -NoProfile -File dev/win/db.ps1 -Action stop
pwsh -NoProfile -File dev/win/db.ps1 -Action start
pwsh -NoProfile -File dev/win/db.ps1 -Action reset-db -Database espocrm_core

# 6. Run baseline verification sequentially (php -l, PHPStan, PHPUnit unit, tsc)
pwsh -NoProfile -File dev/win/run-checks.ps1
# Include integration tests against real MariaDB (checks build/EspoCRM-* freshness automatically):
pwsh -NoProfile -File dev/win/run-checks.ps1 -IncludeIntegration -RebuildTestBuild
# Targeted integration test run (reuse existing build if only autoloaded PHP classes changed):
pwsh -NoProfile -File dev/win/run-checks.ps1 -IncludeIntegration -AllowStaleBuild -SkipLint -SkipPhpstan -SkipUnit -SkipTsc -IntegrationPaths tests/integration/Espo/Currency/CurrencyTest.php
```

### Stopping Services Before Finishing
Always stop background dev servers when done:
```powershell
pwsh -NoProfile -File dev/win/server.ps1 -Action stop -Port 8080
pwsh -NoProfile -File dev/win/db.ps1 -Action stop
```

---

## 4. Guide for `crm-qa` (Shared Binaries, Isolated Instance on 3307 / 8081)

`crm-qa` should **not** reinstall PHP, Composer, or MariaDB — reuse the portable binaries directly:

```powershell
# Add portable toolchain & cache isolation to current shell
$env:TEMP = 'D:\learn-data\.tmp'
$env:TMP = 'D:\learn-data\.tmp'
$env:COMPOSER_CACHE_DIR = 'D:\learn-data\.cache\composer'
$env:COMPOSER_HOME = 'D:\learn-data\.cache\composer-home'
$env:npm_config_cache = 'D:\learn-data\.cache\npm'
$env:PATH = "D:\learn-data\tools\php;D:\learn-data\tools\composer;D:\learn-data\tools\mariadb\bin;D:\learn-data\tools\node;$env:PATH"
```

### Initializing & Running `crm-qa`'s Isolated MariaDB on `127.0.0.1:3307`
Use a separate `--datadir`, `--port=3307`, and `--bind-address=127.0.0.1`, and **always pass `--no-defaults` as the first flag** (or pass your own `--defaults-file=...`) so `mariadbd.exe` does NOT read `crm-core`'s `D:\learn-data\tools\mariadb\my.ini` (which would otherwise overwrite `crm-core`'s `mariadb.pid` and `mariadb-error.log`):

```powershell
$qaDataDir = 'D:\learn-data\.tmp\espocrm-qa-mariadb-data'
$qaTmpDir  = 'D:\learn-data\.tmp\espocrm-qa-mariadb-tmp'
New-Item -ItemType Directory -Force -Path $qaTmpDir | Out-Null

# 1. Initialize clean data directory (do NOT pass --service; portable mode only)
& 'D:\learn-data\tools\mariadb\bin\mariadb-install-db.exe' `
    "--datadir=$qaDataDir" `
    --port=3307 `
    --default-user

# 2. Start isolated MariaDB strictly bound to 127.0.0.1:3307
#    (--no-defaults MUST be first so D:\learn-data\tools\mariadb\my.ini is NOT loaded)
& 'D:\learn-data\tools\mariadb\bin\mariadbd.exe' `
    --no-defaults `
    --basedir='D:/learn-data/tools/mariadb' `
    "--datadir=$qaDataDir" `
    "--tmpdir=$qaTmpDir" `
    "--pid-file=$qaTmpDir/mariadb-3307.pid" `
    "--log-error=$qaTmpDir/mariadb-3307-error.log" `
    --bind-address=127.0.0.1 `
    --port=3307 `
    --character-set-server=utf8mb4 `
    --collation-server=utf8mb4_unicode_ci `
    --max-allowed-packet=64M `
    --innodb-buffer-pool-size=256M `
    --skip-name-resolve

# 3. Clean shutdown on port 3307
& 'D:\learn-data\tools\mariadb\bin\mariadb-admin.exe' --no-defaults --protocol=TCP -h 127.0.0.1 -P 3307 -u root shutdown
```

### Running PHPUnit Integration Tests on Windows
EspoCRM's `Gruntfile.js` (`grunt test`) and `tests/integration/Core/Tester.php` invoke Unix utilities (`find`, `chmod`, `rm`, `cp`). On Windows, prepend Git for Windows' `usr\bin` (`C:\Program Files\Git\usr\bin`) to `PATH` when running `npx grunt test` or `php vendor/bin/phpunit tests/integration`, and set `TEST_DATABASE_*`:

```powershell
$env:PATH = "C:\Program Files\Git\usr\bin;$env:PATH"
$env:TEST_DATABASE_PLATFORM = 'Mysql'
$env:TEST_DATABASE_HOST = '127.0.0.1'
$env:TEST_DATABASE_PORT = '3307'
$env:TEST_DATABASE_NAME = 'espocrm_qa_test'
$env:TEST_DATABASE_USER = '<your-qa-db-user>'
$env:TEST_DATABASE_PASSWORD = '<your-qa-db-password>'
```

### Running PHP Built-in Server on `127.0.0.1:8081`
Start PHP built-in server bound strictly to `127.0.0.1:8081` using a router script that emulates `.htaccess` (routing `/api/v1/*` -> `public/api/v1/index.php`, `/` -> `public/index.php`, `/client/*` static assets, and blocking `data/`, `application/`, `custom/`, `vendor/`). See `dev/win/router.php` for the reference implementation.

---

## 5. Verified Baseline Results (`10.1.4`, `059978f78c`)

All checks were executed sequentially on Windows 10 x64 with PHP `8.4.28`, Composer `2.11.3`, MariaDB `11.4.14`, and Node `v26.13.1`:

| Check | Command | Result | Duration |
|---|---|---|---|
| **Full Setup + Test Build** | `dev/win/setup-app.ps1 -WithTestBuild` | `composer install`, `npm ci` (fresh `phantomjs.exe` shim), `grunt offline-test` (19,775 files), `espocrm_core` install (148 tables + active `admin`), `rebuild.php` OK | 86.84s |
| **PHP Syntax (`php -l`)** | `dev/win/run-checks.ps1 -SkipPhpstan -SkipUnit -SkipTsc` | **3,563 source PHP files, 0 errors** (excludes `vendor/`, `build/`, `node_modules/`, `data/`, and gitignored `tests/unit/testData/cache/`, `install/config.php`, `tests/integration/config.php`) | 54.51s |
| **PHPStan (Level 8)** | `php -d memory_limit=1G vendor/bin/phpstan analyse --no-progress` | **[OK] 0 errors** | 18.50s |
| **PHPUnit Unit Suite** | `php vendor/bin/phpunit tests/unit` | **1,848 tests, 4,406 assertions, 0 failures/errors/skipped/risky** (Memory 118.00 MB) | 1.87s (step 2.04s) |
| **PHPUnit Integration Suite** | `dev/win/run-checks.ps1 -IncludeIntegration -SkipLint -SkipPhpstan -SkipUnit -SkipTsc` (`espocrm_core_test` on `127.0.0.1:3306`) | **455 tests, 2,046 assertions, 0 failures/errors/skipped/risky, 5 upstream PHP 8.4 deprecations** (Memory 150.00 MB) | 12m 52.28s (step 775.59s) |
| **TypeScript Check** | `npx tsc --noEmit` | **0 errors** | 1.79s |
| **Live App, SPA Assets & CRUD** | `http://127.0.0.1:8080` (`dev/win/router.php`) | `GET /` 200 HTML, all 11 local SPA assets 200, `/api/v1/Account` (unauth) 401, SPA token login (`Espo-Authorization` + `auth-token-secret` cookie) + `POST/GET/PUT/DELETE /api/v1/Account` 200, `/.well-known/*` 200, `/data/config.php` & `/web.config` 403, backslash/dotfile bypasses 400 | < 3s |

> **Note on the 5 upstream PHP 8.4 deprecations in `tests/integration`** (none are environment issues):
> - 1 deprecation (3 tests in `ExportTest`): `application/Espo/Tools/Export/Format/Csv/Processor.php:72` — `fputcsv()` missing explicit `$escape` parameter.
> - 4 deprecations (`AuthorizationServerTest::testAuthorizeWithTwoFactorEnabled`): `vendor/robthree/twofactorauth/lib/TwoFactorAuth.php` lines 63 & 217 — PHP 8.4 implicitly nullable parameters.

---

## 6. Clean-Directory Rebuild Verification & Troubleshooting Pitfalls

### Clean-Directory Rebuild Verification
Verified from completely clean `git clone` workspaces (`D:\learn-data\.tmp\clean-env-check`, `0189a33a64` through `4c113efbf8`, and most recently **`89abaadcf5`** incl. `#153`–`#159` Stream/Notification/QueryHelper/GlobalRecordService/NoteAccessControl hardening plus the `PUPPETEER_SKIP_DOWNLOAD` fix in `dev/win/setup-app.ps1`, in `D:\learn-data\.tmp\espocrm-clean-rebuild-159` with no `vendor/`, `node_modules/`, `build/`, or `data/config*.php`):
- `pwsh -NoProfile -File dev/win/install-tools.ps1` verified portable toolchain idempotently (`0.73s`).
- Single-pass `pwsh -NoProfile -File dev/win/setup-app.ps1 -WithTestBuild -Database espocrm_core_clean159` (`composer install` 152 packages + `npm ci` with `PUPPETEER_SKIP_DOWNLOAD=true` & `PUPPETEER_SKIP_CHROMIUM_DOWNLOAD=true` + `npx grunt offline-test` + clean EspoCRM installation + `rebuild.php` + automatic MariaDB stop) completed cleanly in `573.63s` with exit code `0`. (Default two-step `setup-app.ps1` + `setup-app.ps1 -SkipDeps -WithTestBuild` also verified on `ee65006c62`.)
- Full `pwsh -NoProfile -Command "& 'dev/win/run-checks.ps1' -IncludeIntegration -TestDatabase espocrm_core_clean159_test -IntegrationPaths @('tests/integration/Espo/Tools/Notification/RecordServiceTest.php','tests/integration/Espo/Stream')"` (**without `-AllowStaleBuild`**) auto-provisioned `espocrm_core_clean159_test` and passed 5/5 checks in `164.38s`: `php -l` full repo (`70.56s`, `0` errors), PHPStan Level 8 (`34.44s`, `0` errors), PHPUnit Unit (`2,180/2,180`, `8,601` assertions, `13.66s`), real-MariaDB integration across Notification + Stream suites (`16/16`, `112` assertions, `43.37s`), and `tsc --noEmit` (`2.32s`, `0` errors).
- Live HTTP smoke (`127.0.0.1:8080`, `dev/win/router.php`) verified `GET /` (`200`), `/api/v1/App/user` (`401`), `/api/v1/Account` (`401`), and `/api/v1/Admin/settings` (`401`) in `2.24s`, followed by guaranteed `finally` teardown (`DROP DATABASE` + `REVOKE ALL PRIVILEGES` + `FLUSH PRIVILEGES` via `Get-EspoDevCredentials -RequireRoot` + `$env:MYSQL_PWD` for both `espocrm_core_clean159` and `espocrm_core_clean159_test`, MariaDB stop, and clone directory removal: `754.81s` end-to-end, `TEMP_DB_CLEANUP_EXIT=0`, `LISTENING_3306=0`, `LISTENING_8080=0`, `DIR_EXISTS=False`).

### Pitfalls & Operational Notes
- **Hardening & environment pitfalls uncovered during `#154`–`#160`**:
  - **`npm ci` legacy `puppeteer@5.5.0` Chromium download failure (`PUPPETEER_SKIP_DOWNLOAD`)**: One of EspoCRM's `git+ssh://` transitive devDeps pulls legacy `puppeteer@5.5.0`, whose `install.js` attempts to download ~170 MB Chromium r818858 from `storage.googleapis.com` and fails `npm ci` on TLS reset (`ECONNRESET`) if only `CHROMEDRIVER_SKIP_DOWNLOAD=true` is set. `dev/win/setup-app.ps1` now sets and restores `PUPPETEER_SKIP_DOWNLOAD=true` and `PUPPETEER_SKIP_CHROMIUM_DOWNLOAD=true` alongside `CHROMEDRIVER_SKIP_DOWNLOAD=true`.
  - **ORM `WhereItem` objects nested inside raw `$where[]` arrays throw `TypeError` in `BaseQueryComposer`**: `SelectingBuilderTrait::applyWhereClause()` unwraps `WhereItem::getRaw()` **only** when the top-level argument to `$builder->where($item)` is a `WhereItem`. Appending an `OrGroup`/`AndGroup` object into a raw array `$where[] = $orGroup` and passing `$builder->where($where)` fails at SQL composition time (`BaseQueryComposer::getWherePart(): Argument #2 must be of type ?array, OrGroup given`). Always pass `WhereItem` instances directly to `$builder->where($item)`.
  - **Integration fixture traps: `Preferences.json` `notificationGrouping: true` default & `SaveOption::CREATED_BY_ID => null`**: In EspoCRM `10.1.4`, `Preferences.json` defaults `notificationGrouping` to `true`, so integration tests expecting individual ungrouped `TYPE_NOTE` items from `Notification\RecordService::get()` must explicitly set `notificationGrouping => false` on the test user's `Preferences`. Also, `Database::processCreatedAndModifiedFieldsSave()` checks `isset($options[SaveOption::CREATED_BY_ID])`, so passing `null` silently falls back to the current session user (`'1'`); to test a genuine SQL `created_by_id IS NULL` row, run an explicit `UPDATE ... SET createdById = NULL`.
  - **ACL pitfalls: `checkEntityStream()` vs `ACTION_READ`, scoped OAuth `SuperAdmin`, and `Order\Applier` link sorting**: `DefaultAccessChecker::checkEntityStream()` does **not** check `ACTION_READ`, so stream endpoints must enforce both `ACTION_READ` and `ACTION_STREAM`. For `User` ACL fast-paths, checking bare `$user->isSuperAdmin()` is unsafe under scoped OAuth/API tokens where `DefaultTable::stripScopes()` removes `User`/`Admin` — require `$user->isSuperAdmin() && $user->isEffectiveAdmin() && $acl->checkAdmin()` (plus `User READ=all` / field checks where applicable). Finally, `Select\Order\Applier` sorts a bare `link` attribute (e.g., `orderBy=createdBy`) by the linked `User`'s `firstName`/`lastName`, not by `createdById`, so `orderBy` guards must enforce `User.name` READ ACL on bare link names too.
  - **`RDBRepository::withDeleted()` lives on `SelectBuilder`, not `RDBSelectBuilder`**: To query soft-deleted records (such as soft-deleted `super-admin`/`portal`/`api` `User` rows for ACL checks), build via `$repo->clone(SelectBuilder::create()->from(User::ENTITY_TYPE)->where([Attribute::ID => $id])->withDeleted()->build())->findOne()`.
- **Hardening & environment pitfalls uncovered during `#148`–`#152`**:
  - **Windows PowerShell 5.1 (`powershell.exe`) vs PowerShell 7+ (`pwsh`)**: `dev/win/run-checks.ps1` uses `ForEach-Object -Parallel` (PowerShell 7+ only). Running `powershell.exe -File dev/win/run-checks.ps1 ...` fails immediately with `Parameter set cannot be resolved using the specified named parameters`, and `-File` array binding flattens comma-separated `-IntegrationPaths`. Always invoke `pwsh -NoProfile -Command "& 'dev/win/run-checks.ps1' ... -IntegrationPaths @('A.php','B.php')"`.
  - **`Webhook\Manager` container resolution & in-memory `DataCacheAccess` in integration tests (`#151`)**: `Espo\Core\Webhook\Manager` is registered in `containerServices.json` under `'webhookManager'` (not bound in `BindingContainer` for `getByClass()`, which throws `Binding does not exist`). Retrieve it via `$this->getContainer()->get('webhookManager')` and call `$webhookManager->addEvent(...)` directly — calling `$this->getDataManager()->clearCache()` does **not** invalidate the in-memory `DataCacheAccess` inside an already-instantiated `Webhook\Manager` singleton. In `finally`, remove the `Webhook` entity before calling `$webhookManager->removeEvent(...)`.
  - **Native DOM `innerText = undefined` vs jQuery `.text(undefined)` & `Portal\AclManager` delegation (`#150`, `#152`)**: In client notification item views, `el.innerText = undefined` renders literal `"undefined"`, whereas `$(el).text(undefined)` enters jQuery's getter branch and returns `""` instead of the jQuery element (dropping clickable links) — always render `id ? <a> : <span>` and guard with `?? ''`. On PHP, `Portal\AclManager` delegates non-portal users via `checkUserIsNotPortal()` to `$internalAclManager`; rejecting `$user->isPortal()` in CRM assignment notificators ensures consistent enforcement across both CRM and Portal contexts.
  - **`QueryHelper` `Email` record-level READ oracle (`#152`)**: Checking `Email` field ACL (`Email.from` / `Email.attachments`) without also verifying `getLevel(Email, ACTION_READ) === Table::LEVEL_ALL` leaves a blind SQL filter oracle whenever `Email` READ is `own`/`team` and `NoteAccessControl` scrubs `EmailSent`/`EmailReceived` notes on readable parent streams.
- **Hardening & testing pitfalls uncovered during `#145`–`#146`**:
  - **Partial-load `UPDATE`/`DELETE` vs `afterSave`/`afterRemove` (`#146`)**: Skipping `RDBLoader::load()` inside `BaseMapper` leaves `isPartiallyLoaded === true` across SQL `UPDATE`/`DELETE`. Any `afterSave` hook calling `isAttributeChanged()`/`getFetched()` then triggers `RDBLoader::load()` against the **post-`UPDATE`** row (polluting `fetchedValuesContainer`), and any `afterRemove`/`afterCommit` hook (e.g., `Hooks\Attachment\RemoveFile`) triggers `RDBLoader::load()` against `WHERE deleted = 0` (returning `null`). Pre-load inside `RDBRepository::saveInternal()`/`removeInternal()` when hooks/observers/unfetched writes/hard-delete/audited-FKs need pre-mutation state while preserving `0` `RDBLoader` calls on own-table-complete / `SKIP_HOOKS` / `hooksDisabled` `FOR UPDATE` hot paths; also capture/restore `RDBRelations::$setData` in `BaseEntity::loadPartiallyLoaded()`'s `finally` so FK hydration never wipes staged relations.
  - **`Stream\Service::handleAudited()` & ORM unit-test API quirks**: `handleAudited()` emits `Note::TYPE_UPDATE` (not `Note::TYPE_STATUS`), storing the `statusField` value in `data->value` and non-status audited fields in `data->attributes->was`/`became`; `Database::__construct()` takes 9 arguments (9th is `?RelationsMap`, creating `HookMediator` internally when `!$this->hooksDisabled`); `RDBRelations::getRelationType()` invokes `EntityDefs::tryGetRelation()` (not `getRelation()`); `ORM\Query\Select` exposes `withDeleted` via `$q->getRaw()['withDeleted']`; and PHP array destructuring `[$a, $b] = $fn()` copies by value (breaking `&$ref` bindings — use an object state container instead).
  - **`SelectBuilder` default order, `Acl::checkField()` vs scope READ, and `Lead`/`User` `dependeeAttributeList` (`#145`)**: `SelectBuilder::applyFromSearchParams()` applies `withDefaultOrder()` (`number DESC`) ONLY when both `orderBy` and `order` are falsy — passing `orderBy=number` with `order=null` executes `ORDER BY number ASC`; `Acl::checkField()`/`getScopeForbiddenFieldList()` do not check scope-level `read = no` (always pair with `checkScope(..., ACTION_READ)`); and `Lead::get('name')`/`User::get('name')` fall back to `dependeeAttributeList` (`accountName`, `emailAddress`, `phoneNumber`, `userName`). Also remove copied untracked test files inside a detached `git worktree` before running `git checkout --detach <commit>` for AFTER spot-checks.
- **Hardening & rebuild pitfalls uncovered during `#143` (`Round-40`)**:
  - **Partially loaded `BaseEntity` writes (`modifiedAt`, `modifiedById`, unselected columns) trigger `RDBLoader::load()` via `hasFetched()`**: `SthCollection::fromQuery()` marks every non-`*` `select(...)` row `isPartiallyLoaded = true`. Checking only `hasLoadedAttribute()` (`valuesContainer`) is insufficient because `Database::processCreatedAndModifiedFieldsSave()` / `beforeRemove()` write unselected columns (`modifiedAt`/`modifiedById`), causing `isAttributeChanged()` -> `hasFetched()` -> `checkAttributeFetchedToFullyLoad()` to fire `RDBLoader::load()` inside `FOR UPDATE` lock windows. Pair `hasLoadedAttribute()` with `hasLoadedFetchedAttribute()` (`fetchedValuesContainer`), treat loaded-but-unfetched attributes as changed directly in `BaseMapper::getValueMapForUpdate()` / `Database::processCreatedAndModifiedFieldsSave()`, guard `BaseMapper::delete()` on `hasLoadedFetchedAttribute('deleted')`, and skip `notStorable` non-`FOREIGN` no-`'select'` attributes symmetrically in both `checkAttributeToFullyLoad()` and `checkAttributeFetchedToFullyLoad()`.
  - **Nested-transaction `FOR SHARE` -> `FOR UPDATE` lock-upgrade AB-BA deadlock**: Because `RELEASE SAVEPOINT` never releases row locks on InnoDB or PostgreSQL, a two-phase `fetch()` (`forShare()`) followed by `refresh()` (`forUpdate()`) inside an outer transaction (`TransactionManager::isStarted() === true`) deterministically deadlocks when two concurrent nested callers hold S locks and both attempt S -> X upgrades. Acquire `forUpdate()` upfront in `fetch()` whenever `$transactionManager->isStarted()` is `true` (retaining `forShare()` for top-level callers).
  - **Clean-directory rebuild `npm ci` git-dependency tail latency**: Observed `setup-app.ps1 -WithTestBuild` ranging from `156.85s` to `837.62s` depending on `npm ci` git-dependency fetch latency; allow `>= 1,200s` command timeout when automating full clean-directory rebuilds.
- **Hardening & verification pitfalls uncovered during `#140`–`#141` (`Round-37`–`Round-39`)**:
  - **Windows NTFS `mklink /J vendor` poisons detached `git worktree` BEFORE-FIX spot-checks**: Symlinking/junctioning `vendor/` from the main workspace into a detached `git worktree` causes PHP's `__DIR__` realpath resolution inside `vendor/composer/autoload_psr4.php` to compute `$baseDir` pointing back at the **main repo's `application/`** rather than the worktree's `application/`, silently producing false-green `BEFORE_EXIT=0` runs. For fast worktree BEFORE/AFTER verification without reinstalling `vendor/`, pass a custom `--bootstrap` script that requires the shared `vendor/autoload.php`, calls `$loader->setPsr4('Espo\\', [$wt . '/application/Espo'])` and `$loader->setPsr4('tests\\unit\\', [$wt . '/tests/unit'])`, and prints `(new ReflectionClass(...))->getFileName()` to prove classes loaded from the worktree.
  - **`TransactionManager::addAfterRollbackCallback()` executes in LIFO order (`array_reverse`)**: When a service mutates an entity inside `TransactionManager::run()` before calling `saveEntity()` / `refreshEntity()`, restoring `$savedState` only inside `catch (Throwable $e)` is **overwritten** afterward by `RDBRepository::saveInternal()` / `EntityManager::refreshEntity()`'s own rollback callbacks (restoring dirty mid-swap state) and never runs on outer nested-tx rollbacks or `pdo->commit()` failures. Register a `WeakReference`-backed `$transactionManager->addAfterRollbackCallback()` immediately after `$entity->captureSaveState()` (before any `saveEntity()`/`refreshEntity()`) so LIFO runs it **last**; also sync BOTH `set()` and `setFetched()` when refreshing a live locked column onto a caller-supplied entity so `BaseMapper::getValueMapForUpdate()` (`isAttributeChanged()`) never silently skips an `UPDATE` back to the pre-lock fetched value.
  - **Partially loaded `Email` `updateFetchedValues()` & `clear('body')` vs `writtenMap`**: Tracking `bodyPlain` partial-load suppression via `$this->isAttributeWritten('body')` breaks after `updateFetchedValues()` clears `$writtenMap` (resurrecting ACL-cleared DB `bodyPlain`) AND drops custom DB `bodyPlain` on normal un-cleared partial loads. Use a dedicated boolean latch set ONLY when `setInContainer('body', ...)` runs on a partially loaded `Email` while `bodyPlain` or `body` is cleared (persisted in `captureSaveState()`/`restoreSaveState()`), and propagate `name->subject`, `fromString->fromName/fromAddress`, `replyToString->replyToName/replyToAddress`, and `body->bodyPlain` in `getPartialLoadClearedMap()`.
  - **Client JS scrubbed-field nullish guards & `Config::get('personNameFormat')`**: Guard scrubbed stream/notification `data.*` fields with `?? ''` / `?? null` and check `data.personEntityType && data.personEntityId` before constructing `#type/view/id` links or comparing `===` (avoiding `undefined === undefined` false positives and literal `"undefined"` DOM text). On PHP, `Espo\Core\Utils\Config` exposes `$config->get('personNameFormat')` (not `getPersonNameFormat()`, which exists only on `ApplicationConfig`).
- **Hardening pitfalls uncovered during `#138` (`Round-36`)**:
  - **`RDBSelectBuilder::forUpdate()->find()` returns a lazy `SthCollection` & `EntityCollection` implements `Iterator` (not `IteratorAggregate`)**: `RDBSelectBuilder::forUpdate()` calls `$this->sth()`, so discarding the return value of `->forUpdate()->find()` executes **zero SQL statements** on MariaDB/PostgreSQL. Always drain pre-lock `SthCollection` results via `foreach ($col as $_) {}` (closing cursors in O(1) memory). In unit tests asserting iteration on an `EntityCollection` subclass, override `rewind()` (not `getIterator()`), because `EntityCollection` implements `Iterator`.
  - **Partially loaded `BaseEntity` (`RDBLoader::load()`) vs `clearedMap` & `Email::getBodyPlain()`**: `RDBLoader::load()` hydrates unloaded columns via `$entity->set()`, invoking subclass `setInContainer()` hooks. Whenever a subclass un-clears dependent computed attributes on backing writes, `BaseEntity::loadPartiallyLoaded()` MUST snapshot and restore `$clearedMap` in `finally` (and `Email::getPartialLoadClearedMap()` must skip `bodyPlain` once `body` is written) so lazy loading neither reverses ACL `clear()` calls nor resurrects stale DB `bodyPlain`.
- **Hardening & rebuild pitfalls uncovered during `#134`–`#136` (`Round-34`–`Round-35`)**:
  - **InnoDB `REPEATABLE READ` snapshot pinning before `FOR UPDATE`**: Any non-locking `SELECT` executed inside `TransactionManager::run()` before the first `FOR UPDATE` pins a `T0` MVCC ReadView for the transaction. Move all provisional discovery reads outside `TransactionManager::run()` so the first SQL inside the transaction is `SELECT ... ORDER BY id FOR UPDATE`, and apply `->order(Attribute::ID)->forUpdate()` to post-lock closure reads (`CategoryTree::afterRemove()`).
  - **PHP numeric-string array keys in ORM batch `WHERE IN` queries**: Indexing a batch map by raw `$entity->getId()` silently coerces all-digit string IDs (e.g., `'12345'`) to `int` keys; passing `array_keys($map)` to `->where(['id' => ...])` emits unquoted `IN (12345)` (PostgreSQL `42883` error / MariaDB full table scan). Prefix lookup keys with `"\0" . $id` and maintain a separate `list<string>` for `WHERE IN`.
  - **`Notification\RecordService` load-before-scrub order & `Note`/`Notification` unit-test quirks**: Hydrating `relatedName` or `attachments` (`loadNoteFields()`) **after** `NoteAccessControl::apply()` re-populates scrubbed fields; always load fields before applying ACL scrubbers. In unit tests, `Note` uses `Note::DATA_ATTR_PERSON_NAME` (`'personEntityName'`), `Note::DATA_ATTR_FROM_STRING` (`'fromString'`), and literal `'statusStyle'` (no `DATA_ATTR_*` constant), while `Notification::prepareSetFields()` calls `$entity->getRelated()` (requiring mocked `getRelated()`/`getCreatedBy()` when no `ValueAccessorFactory` is attached) and `getNoteId()` reads `data->noteId`.
  - **PowerShell `-File` array spill into `-DbPort` & clean-rebuild `npm ci` duration**: Passing an array variable (`-IntegrationPaths $paths`) to `pwsh -NoProfile -File dev/win/run-checks.ps1` spills extra paths into positional `-DbPort` (`Cannot convert value "tests/integration/..." to type "System.Int32"`); invoke `& 'dev/win/run-checks.ps1' ... -IntegrationPaths $paths` in-session or via `-Command`. Also allow `>= 720s` timeout for full clean-directory rebuilds since `npm ci` git-dependency fetches can vary from ~200s to ~450s depending on registry/Git latency.
- **Hardening pitfalls uncovered during `#128`–`#132` (`Round-31`–`Round-33`)**:
  - **Savepoints NEVER release `FOR UPDATE` row locks (InnoDB & PostgreSQL)**: Neither `RELEASE SAVEPOINT` nor `ROLLBACK TO SAVEPOINT` releases row locks acquired in an already-started outer transaction. Any retry loop that re-locks discovered ancestors/descendants/keys (`CategoryTree::save()`/`remove()`, `MoveService`, `Merger::process()`) MUST capture `$isNestedTx = $transactionManager->isStarted()` before the loop and fail fast with HTTP 409 `Conflict` instead of issuing a second `FOR UPDATE` while holding earlier locks.
  - **`BaseEntity::isAttributeChanged($attr)` returns `true` when `!hasFetched($attr)`**: On partially-fetched entities, `getFetched($attr)` returns `null` even when the DB column is non-null. Always guard normalization/no-op short-circuits with `$entity->hasFetched($attr)` (e.g., detaching a partially-fetched category to root `parentId = null` MUST still lock and delete old closure paths).
  - **Restore `RDBRelations::$setData` BEFORE `collectWrittenStagedBelongsToFkAttributes()`**: During deferred 1:1 `BELONGS_TO` UPDATEs, restoring `$entity->set($idAttr, $fetched)` triggers `BaseEntity::populateFromArrayItem()` -> `$relations->reset(substr($idAttr, 0, -2))`; if a custom FK name collides with a sibling staged relation name, deferring `restoreSetData()` until `finally` drops that sibling from `$writtenFkAttributes`. Restore `setData` right after the deferral loop AND keep it in `finally`.
  - **PHP arrow function `fn () => ...` captures by value & EspoCRM test-helper traps**: Never use `fn () => $var` in PHPUnit `willReturnCallback` when `$var` is assigned later — use `static function () use (&$var)`. Also note `Record\Service::read()` returns `ReadResult` (call `->getEntity()` before `->has()`/`->get()`), `Select::getRaw()` stores joins under `'joins'` (not `'leftJoins'`), `BaseMapper` single-row `FOR UPDATE` `fetch()` should call `closeCursor()`, `RDBSelectBuilder::select()`/`order()`/`forUpdate()` mutate `$this->builder` in place (avoiding chain breaks on partial unit mocks), and integration suite paths are `tests/integration/Espo/Actions/ActionTest.php` and `tests/integration/Espo/ORM/RepositoryTest.php` (not `Espo/Core/Action/` or `RDBRepositoryTest.php`).
- **ORM / InnoDB / EspoCRM metadata pitfalls uncovered during hardening (`#121`–`#126` & `Round-31`)**:
  - **`BaseEntity::set()` on `FOREIGN_ID` resets `RDBRelations::$setData`**: `BaseEntity::populateFromArrayItem()` (`BaseEntity.php:449-456`) calls `$this->relations->reset(substr($attribute, 0, -2))` on every `FOREIGN_ID` `set()`. Because real entities share the `RDBRelations` object registered in `$relationsMap`, temporarily clearing/restoring a `FOREIGN_ID` attribute during deferred FK saves MUST capture and restore `$relations->captureSetData()`/`restoreSetData()` in `finally`. Unit tests constructing `BaseEntity` must pass the shared `RDBRelations` via `new BaseEntity(..., relations: $rel)` (5th argument) or they will mask this reset.
  - **InnoDB `REPEATABLE READ` stale ReadView vs MariaDB `LEFT JOIN` `FOR UPDATE` lock amplification**: A plain `SELECT` reads from the transaction's stale MVCC ReadView **even for rows locked afterward by `SELECT id ... FOR UPDATE`**. Conversely, full-entity `FOR UPDATE` hydration triggers MariaDB `LEFT JOIN` lock amplification on foreign tables (`Account`, `User`, etc.). Hydrate locked records using `getOwnStorableAttributeList()` (own-table storable non-`FOREIGN` attributes without `'select'` params) **with re-entrant `->forUpdate()`** for fresh current reads without foreign table locking.
  - **Mocking `FieldUtil::getAttributeList()` masks `currency` vs `currencyConverted` metadata**: In `fields/currency.json`, `currency` fields declare only `"actualFields": ["currency", ""]` (never `"converted"`, which is a separate `currencyConverted` sibling field). `FieldUtil::getAttributeList($scope, $field)` therefore NEVER contains `"{$field}Converted"`; check `FieldUtil::getFieldType($scope, $field) === FieldType::CURRENCY && FieldUtil::getFieldType($scope, $convertedField) === FieldType::CURRENCY_CONVERTED` and test against a real `FieldUtil` backed by real `fields/*.json` metadata.
  - **`EmailAddressRepository::getEntityByAddressId($id, null, $onlyName=true)` breaks `read = own`/`account` ACL**: Passing `$onlyName = true` loads a partial entity without `assignedUserId`/`createdById`/`accountId`, causing `Acl::checkEntityRead($person)` to falsely deny users with `read = own`/`account`. Always pass `$onlyName = false` before invoking `checkEntityRead()`.
  - **`Expression` implements `WhereItem` & helper-table metadata joins**: Always check `$item instanceof Expression` before `$item instanceof WhereItem` (`Expression::getRaw()` returns `string`, not `array`). Metadata order definitions on `Contact` use lowercase `lcfirst` self-aliases (`'contact.id:'`, `'contact.accountId:'`) and join `AccountContact` (which has no `scopes/AccountContact.json`, causing `checkScopeRead('AccountContact')` to return `false` even for Super-Admins), while `Currency`/`EmailAddress`/`PhoneNumber` joins need narrow owning-field-gated allowlists.
  - **PHP `??` on explicit `null` array values & integration suite path**: `['k' => null]['k'] ?? 'fallback'` returns `'fallback'`; in tests, assert `assertArrayHasKey` + `assertNull`. Also note `MergeTest.php` lives at `tests/integration/Espo/Tools/Merge/MergeTest.php` (not `Espo/Record/MergeTest.php`).
- **Detached `git worktree` PSR-4 autoload trap, PHPStan L8 `Di\*Setter` traits, and `GlobalRestriction` `entityDefs.readOnly`**:
  - Running `phpunit --bootstrap <main-repo>/vendor/autoload.php` inside a detached `git worktree` resolves `Espo\` PSR-4 paths relative to `<main-repo>/application/Espo/` (causing BEFORE-FIX spot-checks to silently load the main workspace's fixed classes and pass falsely). Always use a wrapper bootstrap calling `$loader = require '<main-repo>/vendor/autoload.php'; $loader->setPsr4('Espo\\', [$wt . '/application/Espo/']); $loader->setPsr4('tests\\', [$wt . '/tests/']);` (or run `composer install` inside the isolated worktree).
  - EspoCRM `Di\*Setter` traits (`ConfigSetter`, `MetadataSetter`, `InjectableFactorySetter`, `UserSetter`) declare untyped properties (`protected $config;`) annotated with non-nullable `@var`, so both `$this->config?->get(...)` (`nullsafe.neverNull`) and `isset($this->config)` (`isset.property`) fail PHPStan Level 8 even though direct unit-test instantiation leaves them `null` at runtime. Assign through a local `/** @var ?Config $config */ $config = $this->config; $config?->get(...);` (or check `$this->prop instanceof ClassName`).
  - `GlobalRestriction` folds `entityDefs.<Scope>.fields.<field>.readOnly: true` and `links.<link>.readOnly: true` into `TYPE_READ_ONLY`, making `Acl::checkField(..., ACTION_EDIT)` and `Acl::checkLink(..., ACTION_EDIT)` return `false` **even for Admins** on built-in derived/system fields (e.g., `Meeting.account`, `Call.account`, `Task.account`, `Task.contact`, `Email.account`, `KnowledgeBaseCategory.order`, `Case.collaborators`). Never blanket-bypass `entityDefs.readOnly` (which would also bypass Entity Manager admin-configured read-only fields) — allowlist only verified derived/system fields while still enforcing `disabled`, `entityAcl`, and Role `fieldTable`.
- **Real InnoDB `FULLTEXT` integration tests require `#[\integration\Core\NoTransaction]`**:
  - `BaseTestCase` wraps normal integration tests in an uncommitted transaction where InnoDB `FULLTEXT` indexes do not index newly inserted rows, causing real `MATCH(...)` queries to return 0 rows even for `admin`. Annotate real FTS tests with `#[NoTransaction]` imported from **`use integration\Core\NoTransaction;`** (note the namespace has no `tests\` prefix; `BaseTestCase::tearDown()` marks the test DB dirty so state resets cleanly afterward).
- **`TransactionManager::rollback()` nested savepoint guard & `PDO::FETCH_ASSOC` integer FK comparison**:
  - `TransactionManager::rollback()` decrements `$this->level` before calling `rollbackToSavepoint()`, so callers opening a nested savepoint should capture `$startLevel = $tm->getLevel()` before `start()` and guard `catch` blocks with `while ($tm->getLevel() > $startLevel)` to avoid double-rolling back an outer transaction on failure.
  - `PDO::FETCH_ASSOC` can return native PHP `int` for integer FK columns while `Entity::getId()` returns `string`; compare with `(is_string($v) || is_int($v)) && (string) $v === $id` rather than loose `==` or bare `===`.
- **Integration `createUser()` unfetched `User` trap & `BaseMapper` multi-word `fromAlias` pitfall**:
  - `$this->createUser(...)` in `tests/integration/Core/BaseTestCase.php` returns the newly created `User` entity with `isFetched() === false`. Passing it directly to `SelectBuilder::forUser($user)->withWherePermissionCheck()` throws `RuntimeException: User must be fetched before ACL check.` from `Acl\Table\DefaultTable:110` unless re-fetched via `$em->getEntityById(User::ENTITY_TYPE, $user->getId())` (or logged in via `$this->authenticate(...)`).
  - `BaseMapper::addFromAliasToSelectQuery()` unconditionally aliases unaliased `FROM` clauses to `lcfirst($entityType)` (e.g., `FROM target_list AS targetList`), which equals the table name for single-word entities (`account` = `account`) but differs for multi-word entities (`target_list` ≠ `targetList`). Unit tests on single-word entities or raw `Where\Converter` arrays mask this discrepancy; always verify correlated-subquery filters (`notLinkedWith`, `arrayNoneOf`, `arrayIsEmpty`, `NOT` subqueries) on multi-word entities (`TargetList`, `DocumentFolder`, `LayoutSet`) through `RDBRepository::clone($query)->find()` in real DB integration tests.
- **EspoCRM DI nullable parameter trap & `ORM\Defs` vs `Core\Utils\Metadata` (`ormMetadata.php`)**:
  - `InjectableFactory` (`application/Espo/Core/InjectableFactory.php:277`) resolves optional nullable constructor parameters (`?T $param = null`) to **`null`** rather than auto-instantiating `T` whenever `T` is not explicitly bound in `Binding.php` or `containerServices.json`. To preserve 10.1.4 constructor BC without silent `null` injection, implement existing `Di\*Aware` + `Di\*Setter` traits (invoked automatically by `InjectableFactory::createWith()` / `createResolved()`) or instantiate unbound helpers via `$this->injectableFactory->create(...)`.
  - `EntityManager::getDefs()` reads `data/cache/application/ormMetadata.php`, which omits non-ORM filter/UI field params (e.g., `link` and `column` on `Contact.acceptanceStatusMeetings` return `null` from `ORM\Defs`). Read those params via `Espo\Core\Utils\Metadata` (`entityDefs.<Scope>.fields.<field>.*`).
- **PowerShell `git archive | tar` pipe failure & PHPUnit `--bootstrap` early autoload (`class-aliases.php`)**:
  - In PowerShell on Windows, piping `git archive <ref> ... | tar -x -C <dir>` fails (`tar.exe: Error opening archive: Failed to open '\\.\tape0'`) because PowerShell pipelines serialize text rather than raw binary streams and BSD `tar.exe` defaults to tape device without `-f -`. Always archive to a temporary file (`git archive --format=tar -o <file>.tar <ref> ...`) and extract with `tar -xf <file>.tar -C <dir>`, removing the `.tar` in `finally`.
  - When running cross-commit unit before/after spot-checks via `vendor/bin/phpunit --bootstrap <custom-psr4.php>`, remember that `vendor/bin/phpunit` loads Composer's `autoload_files` (including EspoCRM's `class-aliases.php`) **before** `--bootstrap` executes, which can pre-load aliased classes from the live workspace instead of the archived parent commit. For aliased classes (such as `SaveContext`) or guaranteed isolation, register the prepend autoloader via PHP's `-d auto_prepend_file=<loader.php>` or run `composer install` inside a separate clone.
- **Custom `-TestDatabase` provisioning & protected-schema guard in `dev/win/run-checks.ps1`**:
  - `db.ps1 -Action init` only creates and grants `espocrm_dev` privileges on the default `espocrm_core` and `espocrm_core_test` schemas. Previously, passing a custom `-TestDatabase` (such as `espocrm_core_clean_test` during an isolated clean-directory rebuild) failed every integration test with `PDOException: SQLSTATE[HY000] [1044] Access denied for user 'espocrm_dev'@'127.0.0.1'`.
  - `dev/win/run-checks.ps1` now rejects protected schemas (live dev DB, `espocrm_qa`, `espocrm_qa_test`, `mysql`, `information_schema`, `performance_schema`, `sys`) before starting MariaDB and automatically invokes `dev/win/db.ps1 -Action reset-db -Database <targetTestDb>` for explicit custom `-TestDatabase` names. Remember to `DROP DATABASE` + `REVOKE ALL PRIVILEGES` + `FLUSH PRIVILEGES` on both the custom app DB and custom test DB inside the outer `finally` block when tearing down a clean rebuild.
- **PHP 8.4 `clearstatcache(true, $path)` relative-path trap, `bootstrap.php` `include_path`, and CLI OPcache testing**:
  - Passing a relative path (e.g., `'data/config.php'`) or mixed-slash path to `clearstatcache(true, $path)` evicts **0** entries from PHP's `realpath_cache`. Always call argumentless `clearstatcache(true)` when invalidating relative or symlinked paths, and pair with `opcache_invalidate($path, true)` (plus the `realpath()` variant if different).
  - Requiring EspoCRM's `bootstrap.php` calls `set_include_path(dirname(__FILE__))` (replacing PHP's `include_path` with the repository root). In subprocess tests that `chdir($tempDir)` and `include('data/config.php')`, PHP will silently resolve `data/config.php` from the live repository root unless `set_include_path($tempDir . PATH_SEPARATOR . get_include_path())` is also called.
  - When writing real PHP 8.4 OPcache CLI tests: `opcache.file_update_protection=2` (default) skips caching files modified within 2 seconds; `opcache.enable=0` in `php.ini` overrides `-d opcache.enable_cli=1`; and passing `-d zend_extension=opcache` unconditionally emits a duplicate-load warning if already loaded. Check `!extension_loaded('Zend OPcache')` before adding `-d zend_extension=opcache`, pass `-d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.restrict_api= -d opcache.file_update_protection=0`, and assert `opcache_is_script_cached()`.
- **Windows CP1252 `ctype_alpha()` locale trap, HTML5 Lexbor bounds, and transient npm git-dep preparation failures**:
  - On Windows PHP 8.4 under `English_United States.1252`, `ctype_alpha("\xE9")` returns `true`, breaking ASCII-only parsers/tokenizers (such as WHATWG HTML5 tag-open rules); always use explicit ASCII range checks `($ch >= 'a' && $ch <= 'z') || ($ch >= 'A' && $ch <= 'Z')`.
  - Lazy PCRE patterns over >1 MB inputs (e.g., `/<!--.*?-->/s`) hit `PREG_BACKTRACK_LIMIT_ERROR` (default 1,000,000), return `null`, and fail open via `?? $content`. Additionally, PHP 8.4's built-in Lexbor `\Dom\HTMLDocument` does not strip a leading UTF-8 BOM (`\xEF\xBB\xBF`) on standalone documents and exhibits `O(N^2)` CPU / OOM blowups on deeply nested tags, 40k unique attributes per element, Adoption Agency formatting elements, and Active Formatting Element (AFE) reconstruction cloning unless fronted by a strict monotonic `O(N)` complexity bound.
  - During `npm ci`, EspoCRM's `git+ssh://` dependencies (`bullbone`, `frontend-build-tools`, `selectize-for-espo`, etc.) execute a nested `npm install --force` against live `registry.npmjs.org` for unpinned transitive build devDeps (e.g., `rollup`). A momentary npm CDN 404 right after an upstream publish can abort `npm ci` (accompanied by harmless Windows `EPERM rmdir` cleanup warnings); re-running `setup-app.ps1` succeeds once the tarball propagates. Also note the temporary `phantomjs.exe` shim is compiled at `D:\learn-data\.tmp\npm-shims\phantomjs.exe` (not under `tools\bin`).
  - When running clean-directory rebuild scripts, put `DROP DATABASE` + `REVOKE ALL PRIVILEGES` cleanup inside the outer `finally` block (not only after `run-checks.ps1`) so an early typo or check failure never leaves an orphan temporary database behind.
- **EspoCRM integration test API quirks (`auth()` vs `authenticate()`, `SaveOptions`, `Integration` repo, `NoTransaction` cleanup, symlinked `data/` permissions, inline-attachment/WYSIWYG fixture setup)**:
  - Calling `$this->auth($username)` mid-test in `BaseTestCase` only records credentials without logging in or resetting the container's `user`/`acl` services (leaving the test silently running as `admin`); always call `$this->authenticate($username)` when switching users inside an integration test.
  - Instantiate `Espo\ORM\Repository\Option\SaveOptions` via `SaveOptions::fromAssoc([])` (there is no `::default()` or `::create()` factory in 10.1.4).
  - `Espo\Repositories\Integration::getById()` never returns `null` when an `Integration` row is missing or soft-deleted — it synthesizes an unsaved `Entity` (`isNew() === true`). Query via `->where([Attribute::ID => $id])->findOne()` (and `->withDeleted()` when cleaning up `#[\integration\Core\NoTransaction]` tests).
  - `Permission::getRequiredPermissions()` resolves paths with `Util::toAbsolutePath()` (not `realpath()`), so passing a `realpath()`-resolved file path under a symlinked `data/` directory fails `writableMap['data']` matching and strips group-write bits down to `0644`. Always pass the un-resolved `data/...` path for permission lookups.
  - Creating a `Template`/`EmailTemplate`/`KnowledgeBaseArticle` fixture whose HTML body embeds `?entryPoint=attachment&id=<id>` triggers `Hooks\Common\InlineAttachment`, which automatically attaches that `Attachment` to the fixture (changing its `related` link unless explicitly detached afterward); also note `KnowledgeBaseArticle.isHtml` defaults to `false` (`hasPlain: true`), so tests targeting `WysiwygCheck::extractAttributeIds()` must explicitly set `isHtml => true`.
- **PHP array numeric-string key coercion**: In PHP, `get_object_vars((object) ['123' => 1.5])` and associative maps keyed by pure-digit strings (such as `'15557708822'` phone numbers or numeric currency keys) silently coerce array keys to `int` even when PHPStan stubs annotate them as `string`. Always guard or normalize keys explicitly (e.g., `is_string($k)` / `(string) $k === $expected`).
- **Exporting git diffs or file contents in PowerShell (`git diff --output=...` / `git show`)**: Piping `git diff` or `git show <ref>:<path>` into `Set-Content -NoNewline` collapses the entire output onto a single line because PowerShell streams lines as string elements (breaking `//` comments and PHP tokenization). Always use `git diff --output=<path> -- <files>` for diffs and `(git show <ref>:<path>) -join "`n"` (or `Copy-Item` / `git checkout <ref> -- <path>`) when copying files across commits.
- **Method-level integration filtering via `run-checks.ps1 -IntegrationPaths`**: `run-checks.ps1` forwards `-IntegrationPaths` tokens verbatim to PHPUnit, so fast targeted before/after repro runs work via `pwsh -NoProfile -Command "& 'dev/win/run-checks.ps1' -IncludeIntegration -AllowStaleBuild -SkipLint -SkipPhpstan -SkipUnit -SkipTsc -IntegrationPaths @('--filter','testMethodName','tests/integration/Espo/Path/SuiteTest.php')"` (~15s). Remember `-RebuildTestBuild` whenever metadata JSONs, hooks, or newly created PHP files change.
- **Outer `BaseTestCase` transaction hides `addAfterCommitCallback()` in integration tests**: Integration tests execute inside an outer `TransactionManager` (`tmLevel = 1`), so outermost post-commit callbacks (such as `Hooks\Attachment\RemoveFile` physical disk unlink) do not fire during the test body unless the test method is annotated with `#[\integration\Core\NoTransaction]` (or calls `$this->reCreateApplication()`).
- **Never invoke `php vendor/bin/phpunit --testsuite integration` directly without `run-checks.ps1`**: Because `dev/win/run-checks.ps1` intentionally removes `tests/integration/config.php` before and after every run and passes `TEST_DATABASE_*` env vars dynamically, running `phpunit --testsuite integration` directly fails immediately with `RuntimeException: Config tests/integration/config.php not found`. Always run integration suites via `dev/win/run-checks.ps1 -IncludeIntegration ...` (use `-SkipLint -SkipPhpstan -SkipUnit -SkipTsc` for targeted runs).
- **PowerShell backtick escaping and benign SSL warning on `mariadb.exe --execute`**: Inside PowerShell double-quoted SQL strings, SQL backticks around identifiers must be escaped as `` `` `` (otherwise PowerShell treats `` ` `` as its escape character); on loopback `127.0.0.1`, `mariadb.exe` also emits a harmless `WARNING: option --ssl-verify-server-cert is disabled, because of an insecure passwordless login.` on stderr while succeeding with exit code `0`.
- **Never share `vendor/` across Git worktrees via NTFS junctions (`mklink /J`)**: Composer's generated `vendor/composer/autoload_psr4.php` computes `$baseDir = dirname($vendorDir)` from `__DIR__`, which PHP resolves through the NTFS junction target back to the main workspace. As a result, PHP classes autoload from the main repo's `application/Espo/` instead of the worktree's checked-out commit while `build/EspoCRM-*` metadata comes from the worktree — silently mixing two commits during before/after testing! Always run a real `composer install` inside the isolated clone/worktree (~15s from `D:\learn-data\.cache\composer`), or for fast pure-unit before/after checks pass a custom `--bootstrap` that prepends a PSR-4 autoloader for `$worktree/application/Espo/` ahead of the main `bootstrap.php`.
- **Locating `mariadb.exe` via `dev/win/env.ps1`**: `Get-EspoPaths` / `Initialize-EspoToolEnv` exposes `MariaDbBinDir` (not `MariaDbExe`); resolve the client binary via `Join-Path $paths.MariaDbBinDir 'mariadb.exe'`.
- **Passing multiple `-IntegrationPaths` to `run-checks.ps1` (`pwsh -File` vs `-Command`)**: Under `pwsh -NoProfile -File dev/win/run-checks.ps1 ...`, PowerShell's `-File` parameter binding does **not** evaluate PowerShell array expressions — passing `a.php,b.php` binds as a single string (`Test file "a.php,b.php" not found`), and passing `@('a.php', 'b.php')` splits tokens across positional parameters (spilling `'b.php'` into `-TestDatabase` and failing `Assert-SqlIdentifier`). Always invoke multi-path integration runs via `-Command` with an explicit PowerShell array: `pwsh -NoProfile -Command "& 'dev/win/run-checks.ps1' -IncludeIntegration -IntegrationPaths @('tests/integration/A.php','tests/integration/B.php')"`.
- **Default `setup-app.ps1` vs `-WithTestBuild` (`npx grunt internal` vs `offline-test`)**: Running default `dev/win/setup-app.ps1` executes `npx grunt internal` (sufficient for the live web app, PHPStan, and unit tests, and does **not** require Git `usr\bin`), but it does **not** generate `build/EspoCRM-10.1.4`. Before running PHPUnit integration tests, either pass `-WithTestBuild` on initial setup (`dev/win/setup-app.ps1 -WithTestBuild`), run `dev/win/setup-app.ps1 -SkipDeps -WithTestBuild`, or pass `-RebuildTestBuild` to `dev/win/run-checks.ps1 -IncludeIntegration`.
- **MariaDB auto-stop before live `server.ps1` testing**: `setup-app.ps1` stops MariaDB automatically on exit unless `-KeepDbRunning` is specified. Before running live API/CRUD smoke tests against `server.ps1 -Action start -Port 8080`, ensure MariaDB is started (`dev/win/db.ps1 -Action start`) or pass `-KeepDbRunning` to `setup-app.ps1`, then stop both services when done.
- **Temporary verification database privilege cleanup**: Passing `-Database <temp_db>` to `setup-app.ps1` creates `<temp_db>` and grants `ALL PRIVILEGES` on `<temp_db>.*` to `espocrm_dev`. When tearing down temporary rebuild databases, run both `DROP DATABASE IF EXISTS <temp_db>` and `REVOKE ALL PRIVILEGES ON <temp_db>.*` + `FLUSH PRIVILEGES` so MariaDB grant tables do not accumulate stale schema grants.
- **Benign npm 11 warnings during `npm ci`**: On Node 26 / npm 11, `npm ci` may print `npm warn install-scripts 1 package has install scripts not yet covered by allowScripts: chromedriver@157.0.0` (harmless because `setup-app.ps1` sets `CHROMEDRIVER_SKIP_DOWNLOAD=true`) and `npm warn Unknown env config "store-dir"` if a parent shell exports `npm_config_store_dir`. Neither indicates a build failure.
- **Reading local MariaDB credentials (`dev-credentials.json` & `MYSQL_PWD`)**: Never hardcode JSON property names or pass `-p"$var"` directly to `mariadb.exe` — if a misspelled key expands to an empty string (`-p`), `mariadb.exe` blocks indefinitely waiting for an interactive password on stdin (and CLI `-p<secret>` also exposes secrets in process arguments). Always load credentials via `Get-EspoDevCredentials -RequireRoot` from `dev/win/env.ps1` (which returns PascalCase PowerShell properties `DbHost`, `DbPort`, `DbUser`, `DbPassword`, `DbRootPassword`, `DbName`, `DbTestName` — note `DbRootPassword`, not `rootPassword`) and pass passwords via `$env:MYSQL_PWD` (removing `Env:MYSQL_PWD` immediately afterward).
- **Sequential heavy tasks**: Run `composer install`, `npm ci`, `grunt`, `phpstan`, `phpunit tests/unit`, and `phpunit tests/integration` one at a time (test concurrency `<= 2`).
- **Stale `build/EspoCRM-*` snapshot trap in integration tests**: `tests/integration/Core/Tester.php` copies `build/EspoCRM-10.1.4` to `build/test` and executes `chdir('build/test')`. While Composer autoloads existing PHP classes from the repo root `application/`, **metadata JSONs, templates, `install/`, and hook file discovery (`FileManager::getFileList`) come from `build/EspoCRM-*`**. Editing metadata or adding a new hook class without rebuilding causes integration tests to silently run against stale files. `dev/win/run-checks.ps1 -IncludeIntegration` now checks `application/`, `public/`, `install/`, `schema/`, `bootstrap.php`, and `composer.lock` timestamps against `build/EspoCRM-*` and fails fast unless `-RebuildTestBuild` (runs `npx grunt offline-test`) or `-AllowStaleBuild` is passed.
- **Single-session MariaDB lifecycle in automated shells (Windows Job Objects)**: Non-interactive tool runners on Windows often attach a Job Object to each shell invocation and terminate child processes when that shell exits. Always run `db.ps1 -Action start`, your test/CLI command, and `db.ps1 -Action stop` inside the **same** shell invocation (as `run-checks.ps1` and `setup-app.ps1` do) rather than expecting a daemon started in an earlier shell to survive across commands.
- **Single MariaDB data directory / port mismatch guard**: `D:\learn-data\tools\mariadb\data` (`ibdata1`) can only be opened by one `mariadbd.exe` process at a time. `db.ps1 -Action start` checks whether our managed PID is already running on a different port and refuses to overwrite `my.ini` or launch a second `mariadbd.exe`; stop the running instance first (`dev/win/db.ps1 -Action stop`).
- **Parallel integration tests (reuse `crm-qa` runner)**: Rather than maintaining a second parallel integration harness, full multi-worker integration runs can reuse `crm-qa`'s 2-worker sharded runner (`scripts/qa/run-regression.ps1` from `ai-lab/qa`) pointed at `crm-core`'s own port and schema (`-Workers 2 -DbPort 3306 -TestDbName espocrm_core_test -HttpPort 8080 -UseExistingDb`).
- **Windows + Node 26 `npm ci` (`phantomjs-prebuilt`)**: `selectize-for-espo` pulls `phantomjs-prebuilt@2.1.16` during git-dep preparation; its legacy `extract-zip` fails on Node 26 and `execFile()` rejects `.cmd` shims (`EINVAL`). `dev/win/setup-app.ps1` automatically compiles a tiny temporary `phantomjs.exe` version shim (`2.1.1`) into `D:\learn-data\.tmp\npm-shims` using Windows' built-in `.NET` `csc.exe` and sets `CHROMEDRIVER_SKIP_DOWNLOAD=true` during `npm ci`.
- **Git for Windows `usr\bin` required for Grunt & Integration**: `Gruntfile.js` (`grunt offline-test`) and `Tester.php` invoke Unix utilities (`find`, `chmod`, `rm`, `cp`). `Initialize-EspoToolEnv -IncludeGitUnixBin` (enabled automatically by `setup-app.ps1 -WithTestBuild` and `run-checks.ps1 -IncludeIntegration`) prepends Git's `usr\bin` to `PATH`.
- **`ext-sodium` required by `composer.lock`**: `lcobucci/jwt` (via `league/oauth2-server`) requires `ext-sodium`. It is enabled in `D:\learn-data\tools\php\php.ini` and `dev/win/install-tools.ps1`.
- **`php.ini` CA bundle**: If Composer or curl reports SSL certificate errors, verify `D:\learn-data\tools\php\extras\ssl\cacert.pem` exists and `php -i | Select-String cainfo` points to it.
- **Integration config cleanup**: EspoCRM's `Tester.php` writes `tests/integration/config.php` (gitignored) during a run; `dev/win/run-checks.ps1` automatically deletes `tests/integration/config.php` before and after runs so `TEST_DATABASE_*` env vars are always honored and no DB credentials remain inside the repo tree.
- **Service state at rest**: Always stop both the PHP dev server (`dev/win/server.ps1 -Action stop -Port 8080`) and MariaDB (`dev/win/db.ps1 -Action stop`) when finished so no idle background daemons remain. Both `setup-app.ps1` and `run-checks.ps1 -IncludeIntegration` automatically stop MariaDB on exit if they started it themselves (pass `-KeepDbRunning` to leave it up). All `crm-core` scripts explicitly refuse ports `3307` and `8081` so `crm-core` cannot collide with `crm-qa`.
