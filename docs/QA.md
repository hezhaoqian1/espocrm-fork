# EspoCRM QA 回归测试与环境工程指南

本文档面向 `ai-lab/qa` 分支，说明如何在 Windows（PowerShell `>= 7.3`，所有脚本顶部均声明 `#Requires -Version 7.3`）下完成环境自检、独立数据库与端口隔离、无 Grunt 纯 PowerShell 构建、一键回归流水线、未修复版本对比证明及可见报告生成。

> Windows 平台兼容性阻塞证据与绕法（`npm ci` / `Gruntfile.js` / `tests/integration/Core/Tester.php`）详见 **[`docs/WINDOWS.md`](WINDOWS.md)**。

---

## 1. 隔离约定与工具链自动发现

QA 流水线与 `crm-core`（端口 `8080` / `3306`）完全隔离，默认根目录按以下优先级解析（`Get-QaDefaults`）：
1. **环境变量显式覆写**：`ESPO_QA_TMP_ROOT` / `ESPO_QA_TOOLS_ROOT` / `ESPO_QA_CACHE_ROOT` / `COMPOSER_CACHE_DIR` / `COMPOSER_HOME`
2. **共享数据根目录 `D:\learn-data`**：仅当 **`D:\learn-data` 目录存在**（`Test-Path -LiteralPath 'D:\learn-data' -PathType Container`，绝不只检测裸 `D:\` 盘符，防止光驱/恢复分区/无关媒体盘劫持默认路径）时，默认使用 `D:\learn-data\.tmp\`、`D:\learn-data\tools\`、`D:\learn-data\.cache\`
3. **仓库本地回退 `<repo>\build\.qa-local\`**：未设置环境变量且不存在 `D:\learn-data` 时，自动回落至 `<repo>\build\.qa-local\`（`.tmp` / `tools` / `.cache`，按需自动建目录）

| 项目 | QA 默认值 | 说明 |
| --- | --- | --- |
| HTTP 冒烟服务 | `127.0.0.1:8081` | 仅在安装冒烟期间短暂启动，探测完成后立即停机 |
| MariaDB 实例 | `127.0.0.1:3307` | 独立 `mariadbd` 进程（首参显式 `--defaults-file=<TmpRoot>\espocrm-qa-mariadb-3307.ini`，显式配置 `default-time-zone=+00:00` 与一次性测试库专用 InnoDB 调优；MariaDB 11.4+ 客户端自动追加 `--no-defaults` 与 `--skip-ssl`），在**同一次 Shell 会话**内启停并于 `finally` 可靠回收 |
| 测试数据库 Schema | `espocrm_qa_test`（单 Worker）<br>`espocrm_qa_test_w1` / `espocrm_qa_test_w2`（`-Workers 2`） | 每次集成测试前 `DROP/CREATE`（`utf8mb4_unicode_ci`）；单/双 Worker 各自独占独立 Schema、端口/PID 隔离目录 `build/test-<DbPort>-p<PID>` / `build/test-<DbPort>-p<PID>-w{1,2}` 与每轮独立配置 `TEST_CONFIG_PATH` |
| 安装冒烟 Schema | `espocrm_qa_install` | 独立于测试库，用于验证真实 `Installer` 全流程 |
| MariaDB 数据目录 | `D:\learn-data\.tmp\espocrm-qa-mariadb-data[-<DbPort>]` | 首次启动自动初始化，不共享 `crm-core` 数据目录（非默认端口自动追加 `-<DbPort>`，临时目录与 INI 同样按端口隔离） |
| 安装冒烟目录 | `D:\learn-data\.tmp\espocrm-qa-install-smoke[-<HttpPort>]-p<PID>-<runId>`（HTTP 冒烟脚本：`espocrm-qa-http-smoke[-<HttpPort>]-p<PID>-<runId>`） | 从干净构建包复制后执行真实 CLI 安装与 HTTP 探活（按端口、PID 与运行 ID 隔离，防并发安装目录碰撞，并在 `finally` 清理） |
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
| `scripts/qa/common.ps1` | 共享函数库：工具链发现、默认根目录解析（`D:\learn-data` 优先，回落 `<repo>\build\.qa-local`）、`Resolve-QaManagedDbHost`、共享入口预检 `Assert-QaEnvironmentPreflight`（由 5 套独立 QA 入口脚本统一调用 `check-env.ps1 -Json` 闭失败拦检；支持 `-RequireVendor $true`，4 套不自动执行 `composer install` 的独立脚本 `http-smoke.ps1`/`verify-change.ps1`/`verify-repro.ps1`/`run-live-repros.ps1` 在干净仓库缺 `vendor/` 时于启库前即闭失败拦截并提示先运行 `composer install` 或 `run-regression.ps1`）、共享内置服务参数 `Get-QaPhpServerArgs`（显式注入 `memory_limit=512M`、`opcache.enable=0`、`opcache.restrict_api=`、`date.timezone=UTC`、`file_uploads=1`、`max_file_uploads=20`、`enable_post_data_reading=1`、`post_max_size=50M`、`upload_max_filesize=50M`、`max_execution_time=180`、`max_input_time=180`）、TCP 端口检测、独立 MariaDB 启停（`default-time-zone=+00:00` + `default-storage-engine=InnoDB` + `transaction-isolation=REPEATABLE-READ` + 严格 `sql-mode` + MariaDB 11.4+ `--skip-ssl`，本地 MariaDB 初始化强依赖 `mariadb-install-db.exe`）、完整数据库 8 项硬条件强校验（`Assert-QaDbRequirements`：版本、UTC、`utf8mb4`、`max_allowed_packet >= 16M`、`InnoDB=DEFAULT` 且 `default_storage_engine=InnoDB`、`transaction_isolation` 为 `REPEATABLE-READ`/`READ-COMMITTED`、严格且兼容 `sql_mode` 含 `STRICT_TRANS_TABLES`/`STRICT_ALL_TABLES`/`TRADITIONAL` 且无 `ANSI_QUOTES`/`NO_BACKSLASH_ESCAPES` 及按目标 Schema `-RequiredSchemas` 校验的完整 DML/DDL 权限 `SELECT`/`INSERT`/`UPDATE`/`DELETE`/`CREATE`/`DROP`/`ALTER`/`INDEX` 或 `ALL PRIVILEGES`，未传时默认校验全部 5 个 QA Schema）、SQL/库重置、纯 PowerShell 打包 `build/EspoCRM-<version>` 并写入 `.qa-build-meta.json` 清单及含 PID 锁的中断备份自恢复（`Restore-QaInterruptedHeadBackup`）、隔离且零冲突的失败现场归档（`Save-QaFailureArtifacts`） |
| `scripts/qa/check-env.ps1` + `check-env.php` | 环境自检（PowerShell `>= 7.3`、64 位 PHP 8.4–8.5 版本与 `PHP_INT_SIZE === 8`、27 项必选扩展含 `ext-sodium`/`ext-fileinfo`/`ext-sockets`/`ext-xmlwriter`/`ext-xmlreader`/`ext-simplexml`/`ext-libxml`/`ext-zlib`/`ext-filter`/`ext-phar`/`ext-tokenizer`/`ext-hash`/`ext-bcmath`/`ext-session`、`bcadd`/`bcsub`/`bcmul`/`bcdiv`/`bccomp` + `gd` FreeType/PNG/JPG/GIF/WEBP（含 `imagettftext`/`imagepng`/`imagecreatetruecolor` 及全部 17 项 `imagecreatefrompng`/`imagecreatefromjpeg`/`imagecreatefromgif`/`imagecreatefromwebp`/`imagejpeg`/`imagegif`/`imagewebp`/`imagesavealpha`/`imagecolorallocatealpha`/`imagefill`/`imagecolordeallocate`/`imagedestroy`/`imagealphablending`/`imagettfbbox`/`imagecopyresampled`/`imagerotate`/`imagefilledrectangle` 编解码与绘图函数）+ `exif`（`exif_read_data`）+ 核心运行类 `\ZipArchive` / `\finfo`（含 `FILEINFO_MIME_TYPE`）/ PHP 8.4 HTML5 `\Dom\HTMLDocument::createFromString()` / `\Dom\HTMLElement` / `\Dom\NodeList` / `\Dom\Attr` / `\Dom\NamedNodeMap` / `\Dom\HTMLCollection` / `\Dom\Text` / `\Dom\Comment` / `\Dom\DocumentFragment` / `\PDO` / `\PDOStatement` / `\DOMDocument` / `\DOMXPath` / `\DOMElement` / `\DOMAttr` / `\DOMCharacterData` / `\DOMText` / `\DOMDocumentFragment` / `\DOMNode` / `\DOMNodeList` / `\DOMException` / `\SimpleXMLElement` / `\Phar` / `\XMLWriter` / `\XMLReader` / `\DateTimeZone` / `\DateTimeImmutable` / `\DateTime` / `\DateInterval` / `\DatePeriod` / `\DateInvalidTimeZoneException` / `\DateMalformedStringException` / `\Random\RandomException` / `\ReflectionClass` / `\ReflectionMethod` / `\ReflectionProperty` / `\ReflectionObject` / `\ReflectionFunction` / `\ReflectionParameter` / `\ReflectionNamedType` / `\ReflectionUnionType` / `\ReflectionAttribute` / `\ReflectionException` / `\ReflectionEnum` / `\ReflectionEnumUnitCase` / `\ReflectionEnumBackedCase` / `\RecursiveDirectoryIterator` / `\RecursiveIteratorIterator` / `\FilesystemIterator` / `\SplFileInfo` / `\Closure` / `\OpenSSLCertificate` / `\OpenSSLAsymmetricKey` / `\PDOException` / `\RuntimeException` / `\GdImage` / `\CurlHandle` / `\Socket` / `\InflateContext` / `\DeflateContext` / `\InvalidArgumentException` / `\LogicException` / `\ValueError` / `\DivisionByZeroError` / `\TypeError` / `\ErrorException` / `\UnexpectedValueException` / `\DomainException` / `\RangeException` / `\OutOfBoundsException` / `\SplFileObject` / `\SplTempFileObject` / `\DirectoryIterator` / `\FilterIterator` / `\RecursiveFilterIterator` / `\IteratorIterator` / `\AppendIterator` / `\RegexIterator` / `\RecursiveRegexIterator` / `\JsonException` / `\stdClass` / `\Exception` / `\Error` / `\Attribute` / `\BadMethodCallException` / `\ArrayIterator` / `\ArrayObject` / `\SplObjectStorage` / `\WeakMap` / `\WeakReference` / `\Generator`（全部 93 项均不可被 `php.ini` `disable_classes` 禁用，且 `Closure`、`DateTimeZone`、`OpenSSLCertificate` 或 `--check-live-db` 下 `PDO`/`PDOStatement`/`PDOException`/`RuntimeException` 被禁用时 `check-env.php` 优雅降级输出洁净 `FAIL` JSON 而非致命崩溃）+ `curl`（`curl_init`/`curl_setopt`/`curl_setopt_array`/`curl_exec`/`curl_errno`/`curl_error`/`curl_getinfo`/`curl_reset`/`curl_close`/`curl_version`）+ `dns_get_record` + `openssl`（`openssl_encrypt`/`openssl_decrypt`/`openssl_random_pseudo_bytes`/`openssl_pkey_get_private`/`openssl_pkey_get_public`/`openssl_pkey_get_details`/`openssl_sign`/`openssl_verify`/`openssl_x509_read`/`openssl_x509_parse`/`openssl_get_cert_locations`，X.509 校验函数禁用时 TLS CA 校验闭失败）+ `inet_pton`/`inet_ntop` + `password_hash`/`password_verify` + `random_bytes`/`random_int` + 132 项核心运行期函数（`getopt`/`php_ini_loaded_file`/`get_cfg_var`/`json_encode`/`json_decode`/`preg_replace_callback`/`flock`/`ini_set`/`mb_convert_encoding`/`hash_hmac`/`get_included_files`/`realpath`/`is_dir`/`preg_match`/`fclose`/`filter_var`/`is_file`/`is_readable`/`filesize`/`file_get_contents`/`is_writable`/`file_put_contents`/`unlink`/`sys_get_temp_dir`/`preg_replace`/`set_error_handler`/`getenv`/`fopen`/`fread`/`fwrite`/`mkdir`/`rmdir`/`rename`/`copy`/`scandir`/`getcwd`/`preg_match_all`/`stream_context_create`/`spl_autoload_register`/`php_uname`/`date_default_timezone_get`/`version_compare`/`defined`/`method_exists`/`dirname`/`array_is_list`/`chr`/`mb_strlen`/`mb_check_encoding`/`mb_strtolower`/`mb_substr`/`spl_autoload_unregister`/`preg_split`/`preg_quote`/`restore_error_handler`/`ctype_digit`/`ctype_alpha`/`hash_equals`/`hash_file`/`mb_strpos`/`mb_strtoupper`/`mb_stripos`/`mb_trim`/`mb_str_split`/`mb_str_pad`/`mb_ereg_replace`/`intdiv`/`chdir`/`set_include_path`/`hrtime`/`ob_start`/`ob_get_level`/`ob_end_clean`/`ob_get_clean`/`hash`/`bin2hex`/`clearstatcache`/`file_exists`/`filemtime`/`parse_url`/`http_response_code`/`ord`/`sprintf`/`base64_encode`/`base64_decode`/`parse_str`/`http_build_query`/`header`/`readfile`/`pathinfo`/`basename`/`fputcsv`/`fgetcsv`/`serialize`/`unserialize`/`tmpfile`/`stream_get_meta_data`/`var_export`/`gmdate`/`md5`/`uniqid`/`strtr`/`time`/`microtime`/`set_exception_handler`/`restore_exception_handler`/`rawurldecode`/`round`/`php_ini_scanned_files`/`usleep`/`libxml_use_internal_errors`/`json_last_error`/`urlencode`/`urldecode`/`glob`/`memory_get_usage`/`memory_get_peak_usage`/`class_alias`/`class_implements`/`property_exists`/`call_user_func`/`error_reporting`/`libxml_clear_errors`/`libxml_get_errors`/`stream_select`/`stream_set_blocking`/`fseek`/`fflush`/`ftruncate`/`register_shutdown_function`/`error_get_last`/`vsprintf`，含 `ord`/`sprintf`/`round`/`intdiv`/`bin2hex`/`preg_quote` 自保护回退，禁用任一函数均输出洁净 `FAIL` JSON 退出码 `1` 而非 `exit=255`）+ `session`（`session_start`/`session_status`/`session_unset`/`session_cache_limiter`/`session_cache_expire`）能力校验、严格 CLI 参数与端口 `[ValidateRange(1,65535)]` 校验（拒绝未知选项/多余位置参数/重复单值选项/显式空值、纯空白或纯分隔符 `--db-names` 与非法端口）、`open_basedir`（非空且阻塞仓库/临时目录报 `FAIL`，否则报 `WARN` 且不破坏 `--json`）、`auto_prepend_file`/`auto_append_file`（非空报 `FAIL`）、`filter.default`（须为空或 `unsafe_raw`，否则报 `FAIL`）、运行期安全 INI（`zlib.output_compression=Off`、`short_open_tag=Off`、`unserialize_max_depth=0` 或 `>=1024`、`max_input_vars>=1000`、`max_input_nesting_level>=16`、`pcre.recursion_limit>=10000`、`pcre.backtrack_limit>=100000`）、CLI 运行期 INI（`variables_order` 须含 `GPCS` 且防 `$_SERVER` 为空时静默退 0、`register_argc_argv = On` 防 `getopt()` `TypeError`）、字符集与查询编码（`default_charset = UTF-8`、`arg_separator.output = &`、`arg_separator.input` 须含 `&`）与浮点精度（`precision = -1` 或 `>= 14`、`serialize_precision = -1` 或 `>= 14`）、`proc_open`/`proc_close`/`proc_get_status`/`proc_terminate`/`getmypid`/`escapeshellarg`/`putenv` 可用性、`stream_socket_server`/`stream_socket_accept`/`stream_socket_get_name`/`fsockopen`/`stream_set_timeout`/`stream_get_contents` 与 `tcp://127.0.0.1:0` 临时回环绑定+连接探针（供真实回环 `HttpClient::send()` SSRF/重定向/超时测试及 `T53`/`T55` 探针使用，并配合 `NO_PROXY`/`no_proxy=127.0.0.1,localhost` 绕过宿主机代理）、`robocopy.exe`、**必选 `git.exe`**、1 项推荐扩展、`php.ini` 参数（含经 `get_cfg_var()` 核验的 `max_execution_time` 与 `max_input_time`、及 `PHP CLI OPcache` 检查）、`date.timezone`（非 UTC 报 `WARN`）、`allow_url_fopen = On`（Composer 强依赖）、`file_uploads = On`、`max_file_uploads >= 20` 且 `enable_post_data_reading = On`（HTTP 上传与表单 POST 必选）、TLS CA 根证书包（含 `openssl.cafile` / `openssl.capath` / `curl.cainfo` / `SSL_CERT_FILE` / `SSL_CERT_DIR`）、`sys_get_temp_dir()`/`upload_tmp_dir`/`session.save_path`（`files` 处理器）存在且 `tempnam()` 可用与真写探针（`PHP Temp Directory`）与完整写入/回读/销毁会话运行期探针（`PHP Session Runtime`，含 `session.auto_start=1` 零残留清理与致命启动模块错误升级 `FAIL`）、Composer `2.x` 可执行性与版本、`vendor/`、MariaDB `>=10.6` / MySQL `>=8.0` 服务端（仅客户端 `-CheckLiveDb`/`-UseExistingDb` 模式下缺失或旧版/不兼容本地 `mariadbd.exe`/`mysqld.exe` 均降为非阻塞 `WARN`）、本地 MariaDB 必选初始化工具 `mariadb-install-db.exe`（托管模式下经共享 `Test-QaDaemonRequiresMariaDbInstallDb` 识别 `mariadbd.exe` 及 `mysqld.exe` 命名的 MariaDB 10.6–10.11，缺失报 `FAIL`）与客户端 `--version`、目录写权限、端口 8081/3307、可选实时 DB 8 项硬条件探活并支持 `-RequiredDbNames` / `--db-names` 目标 Schema 授权校验） |
| `scripts/qa/test-qa-harness.ps1` | 零数据库快速 QA 脚本契约自测（79 项 `T1..T79`，~14s）：校验 `composer.lock` 全量必选 PHP 扩展与 `bcmath`/GD（FreeType/PNG/JPG/GIF/WEBP/`imagecreatetruecolor` 与全部 17 项编解码与绘图函数）/`exif_read_data`/`ZipArchive`/`finfo`/`\Dom\HTMLDocument`/`\Dom\HTMLElement` 等 Lexbor HTML5 子类/`PDO`（含 `--check-live-db` 防崩溃与 `PDOStatement`）/`DOMDocument`/`DOMXPath`/`DOMElement`/`DOMAttr`/`DOMCharacterData`/`DOMText`/`DOMDocumentFragment`/`SimpleXMLElement`/`Phar`/`XMLWriter`/`XMLReader`/`DateTimeZone`（含防 `exit=255` 崩溃守卫）/`DateTimeImmutable`/`DateTime`/`DateInterval`/`DatePeriod`/`DateInvalidTimeZoneException`/`DateMalformedStringException`/`Random\RandomException`/`ReflectionClass`/`ReflectionMethod`/`ReflectionProperty`/`ReflectionObject`/`ReflectionFunction`/`ReflectionParameter`/`ReflectionNamedType`/`ReflectionEnum*`/`RecursiveDirectoryIterator`/`RecursiveIteratorIterator`/`FilesystemIterator`/`FilterIterator`/`RecursiveFilterIterator`/`IteratorIterator`/`AppendIterator`/`RegexIterator`/`RecursiveRegexIterator`/`SplFileInfo`/`SplTempFileObject`/`Closure`（含防堆破坏崩溃守卫）/`Generator` 等全部 93 项核心类/`curl_*`（含 `curl_setopt_array`/`curl_version`）/`dns_get_record`/`openssl_*`（含 `pkey`/`sign`/`verify`/`openssl_x509_read`/`openssl_x509_parse`/`openssl_get_cert_locations` 及闭失败 CA 校验）/`inet_pton`/`inet_ntop`/`password_hash`/`password_verify`/`random_bytes`/`random_int`/132 项核心运行期文件/环境/正则/多字节/字符校验/哈希/自动加载/错误处理/输出缓冲/计时/URL/编解码/CSV/序列化/流与进程辅助函数（含 `getopt`/`php_ini_loaded_file`/`get_cfg_var`/`json_encode`/`json_decode`/`preg_replace_callback`/`flock`/`ini_set`/`mb_convert_encoding`/`hash_hmac`/`ord`/`sprintf`/`intdiv`/`bin2hex`/`hrtime`/`ob_*`/`chdir`/`set_include_path`/`hash`/`clearstatcache`/`file_exists`/`filemtime`/`parse_url`/`http_response_code`/`base64_encode`/`base64_decode`/`parse_str`/`http_build_query`/`header`/`readfile`/`pathinfo`/`basename`/`fputcsv`/`fgetcsv`/`serialize`/`unserialize`/`tmpfile`/`stream_get_meta_data`/`var_export`/`gmdate`/`md5`/`uniqid`/`strtr`/`time`/`microtime`/`set_exception_handler`/`restore_exception_handler`/`rawurldecode`/`round`/`php_ini_scanned_files`/`usleep`/`libxml_use_internal_errors`/`json_last_error`/`urlencode`/`urldecode`/`glob`/`memory_get_usage`/`memory_get_peak_usage`/`class_alias`/`class_implements`/`property_exists`/`call_user_func`/`error_reporting`/`libxml_clear_errors`/`libxml_get_errors`/`stream_select`/`stream_set_blocking`/`fseek`/`fflush`/`ftruncate`/`register_shutdown_function`/`error_get_last`/`vsprintf`）防 `exit=255` 崩溃守卫/`session_*`/`proc_*`/`getmypid`/`escapeshellarg`/`putenv`/`stream_socket_server`/`stream_socket_accept`/`stream_socket_get_name`/`fsockopen`/`stream_set_timeout`/`stream_get_contents`/`tempnam` 能力、可移植 `open_basedir`（`FAIL` + `WARN`）、`auto_prepend_file`/`auto_append_file`、`filter.default`（空或 `unsafe_raw`）、`variables_order`（`GPCS`）/ `register_argc_argv = On` / `default_charset = UTF-8` / `arg_separator.output = &` / `arg_separator.input`（含 `&`）/ `max_file_uploads >= 20` / `enable_post_data_reading = On` / `max_input_nesting_level >= 16` / `precision = -1` 或 `>= 14` / `serialize_precision` 门禁、全套 QA 执行器（`run-regression.ps1`/`verify-change.ps1`/`verify-repro.ps1`/`run-live-repros.ps1`/`http-smoke.ps1` + `Get-QaPhpServerArgs` + `Invoke-QaInstallerWithEnvCleanup` + `Invoke-QaComposer` + `check-env.ps1` Composer 探针 + `MultiProcessConcurrentWriteRegressionTest::buildWorkerCommand()` + `AttachmentAndSettingsSecurityRegressionTest::buildLoopbackServerCommand()`）每轮/每 Worker/子进程独立 `sys_temp_dir`、`date.timezone=UTC`、`session.auto_start=0`、`session.save_handler=files`、`session.save_path` 与 `TEMP`/`TMP`/`TMPDIR` 隔离、含辅助方法追踪的全量 `QaRegression` 元数据与配置写入 `#[NoTransaction]` + `finally` 还原词法扫描守卫、`Stop-QaMariaDb` 已释放进程容错与全 5 套执行器 `finally` `try/catch` AST 守卫、`check-env` `MYSQL_PWD` 隔离/PHP `allow_url_fopen = On`/`file_uploads = On`/`PHP CLI OPcache`（`opcache.restrict_api` 非空无论 `enable`/`enable_cli` 均无条件报 `FAIL`、`enable_cli=1` 带 `validate_timestamps=0`/`file_cache_only=1` 报 `FAIL`、`enable_cli=1` 配 `validate_timestamps=1` 或 `opcache.enable=1` + `enable_cli=0` 带不安全参数报 `WARN`、且全部 QA CLI 执行器与 `MultiProcessConcurrentWriteRegressionTest::buildWorkerCommand()` 逐点传 `-d opcache.enable_cli=0 -d opcache.restrict_api=` 并兼容 Linux/Docker `conf.d` 扫描配置、`php -S` 传 `-d opcache.enable=0 -d opcache.restrict_api=`）/`max_execution_time`（仅 `0` 为无限）/`max_input_time`（`-1`/未设继承 `max_execution_time`）/TLS CA 根证书（`openssl.cafile`/`openssl.capath`/`curl.cainfo`/`SSL_CERT_FILE`/`SSL_CERT_DIR`/`default_cert_dir` 含 0 字节/非 PEM/损坏 PEM/未哈希与错哈希目录拦截及 OpenSSL `<8-hex>.0` 真实 X.509 校验与宿主机探针一致性）/`PHP Temp Directory`（`sys_temp_dir`/`upload_tmp_dir`/`session.save_path` 含 `N;MODE;` 前缀缺失与非目录拦截及真写探针）/`PHP Session Runtime`（`session.auto_start=1` 零残留 + 完整写/关/重开回读/销毁 + 尾部/致命启动噪声升级 `FAIL`）/Composer 2.x/DB 版本/本地 MariaDB `mariadb-install-db.exe` 强制校验（含 `mysqld.exe` 命名真进程端到端实跑）/客户端仅模式 `-CheckLiveDb` 缺失或旧本地 `mysqld.exe`/`mariadbd.exe` 及缺 `mariadb-install-db.exe` 均降为 `WARN`/`InnoDB=DEFAULT` 与兼容 MariaDB 10.6–11.0 `tx_isolation` 回退的 `transaction_isolation`（`REPEATABLE-READ`/`READ-COMMITTED`）/严格 `sql_mode`、目标 Schema `--db-names` 与支持 MySQL 8.0 `partial_revokes`（`REVOKE ... FROM`）的完整 DML+DDL 权限 live DB 8 项评估器向量、5 套入口统一调用 `Assert-QaEnvironmentPreflight`、全套端口参数 `[ValidateRange(1,65535)]` 与 `php -S` 共享 `Get-QaPhpServerArgs` 显式 INI 注入、AST 级端口/PID 隔离与 `TEST_INSTALL_PATH`/`TEST_CONFIG_PATH` 顺序、`Restore-QaInterruptedHeadBackup` PID 锁、`Save-QaFailureArtifacts` 零陈旧日志污染与多目录去重及 `verify-repro`/`verify-change`（含 `Invoke-VcPhpUnitSingle` 清理陈旧 `$InstallPathForRun` 与 Check-2c 活缺陷日志清理前 `-LiteralPath` 快照）/`run-regression`/`run-live-repros` 失败日志快照、DB Schema dump、worker 日志与报告时序（绝不让通过轮次日志覆写失败日志）、`repro-bootstrap.php` `-d auto_prepend_file` 延迟 `class-aliases.php` 零泄漏 `HEAD` 新类并重写 `Espo\`/`tests\integration\` 优化类图、`generate-report.ps1` 跳过/空套件/0 失败用例整轮 `FAIL` 时仍输出失败现场目录与 EspoCRM 日志摘录/严格白名单（`PASS`/`WARN`/`FAIL`）且降级型 `-OverallStatusOverride`（`PASS` 绝不掩盖 `FAIL`/`EMPTY`，非法值直接抛错）/强类型 `InstallSmokeJson`（含 `"installed":"false"`/`"ok":"false"`/`statusCode` 与 `expected` 一致性/非数组 `httpProbes`/缺字段拦截）与 `proof.json`（强制校验 `repeatFixed`、每轮 `fixed.runs[].signature` 一致性、`unfixed.failures` 明细与 `failed`/`errors` 计数匹配、`allowUnfixedError` 下逐条正则校验 `expectedErrorPattern`、以及 `parseError`/`testCountParity`/`unfixed.skipped == 0`/非数组 `fixed.runs`/`durationSec`/连续递增 `run`/精确计数和与渲染强类型）/坏 JSON 拦截、全 4 套 JUnit 解析器 XML 命名空间兼容（`local-name()`）与 `<testsuites>` 直接 `<testcase>`、同用例双 `<failure>`+`<error>`、`<warning>` 故障、suite 级 `<error>`/`<failure>`/`<warning>`、`<testsuite>` 汇总属性与子 `<testcase>` 计数一致性及多错误完整捕获（零 `OutputExcerpt` 回落放行）、`verify-repro.ps1` `Test-QaFixedRunsDeterministic` 拒绝 `parseError` 与分歧退出码及脏树独立清洗目录不污染 `build/EspoCRM-<version>`（`isOverlay` 保持 `false`）、`verify-change.ps1` 闭失败 `git status` 及 `TargetRef == HEAD` 脏树自动隔离、`Test-QaLiveReproGate` 活缺陷结果集与汇总计数一致性及 `verify-change.ps1` 活雷达门禁/状态跃迁校验、`run-regression.ps1`（含 `-Repeat` 大小写敏感 `-cne` 签名与计数/`ParseError` 确定性门禁）、`http-smoke.ps1` 与 `run-live-repros.ps1` 共享 `Assert-QaBuildPackageIntegrity` 及闭失败 `Test-QaBuildPackageStale`（`-SkipBuild` 缺包快速失败、5 文件完整性、缺失 `.qa-build-meta.json` / 缺失 `treeHash` 或 `dirtySignature` 闭失败、`treeHash`/`composerLockHash`/`vendorInstalledHash` 与 `isOverlay` 布尔拦截，及全部覆盖生成器经 `Write-QaOverlayBuildMeta` 显式标记 `isOverlay=true` 并经 `Get-QaOverlayPathspecs`/`Test-QaOverlayPath` 覆盖全部运行期文件）、`router.php` 与 `install-app.php` 负控（含纯空白 CLI 参数拦截）、`http-smoke.ps1` 负向与记录级 `own` ACL 覆盖、正写 `S2c`/`S4e-own`/`S4f-own` 及 `S3d` 后续 `GET` 持久化验证、`S4a-verify` 兼容 `countDisabled`（`total=-2` 且 `list=[]`）、`S2f`/`S2g` 响应防泄漏及真实 `HttpListener` 非静默外部清理、`verify-repro.ps1`/`verify-change.ps1`/`run-regression.ps1` 三套集成执行器 AST 零改写共享 `tests/integration/config.php`、`verify-change.ps1` 早期失败保留原 `config.php`、`TargetRef != HEAD` 脏/未追踪 `tests/integration/` 隔离（含脏 tracked `QaRegression`/支持类从干净 `HEAD` 导出）、全量 `QaRegression` AST 覆盖与 `InlineAttachmentUtil`/ORM 并发（`BaseEntity`/`RDBRelations`/`RDBRepository`/`Core/Repositories/Database`）/OAuth/Attachment/Preferences/DataPrivacy/ORM `TransactionManager`/User/Email/Note/`FieldDuplicators`/`FieldProcessing`/`TwoFactor`/`Merge`/`RecordTree`/`GlobalSearch`/`Resources/metadata/fields/*.json`/核心与 CRM 模块安全层（`Core/Acl.php`/`Modules/Crm/Resources/metadata/{app/acl*,aclDefs,entityAcl}`/`Modules/Crm/Classes/Select`/`Classes/ConsoleCommands`/`Core/Console`/`Tools/Layout`/`Controllers`/`Templates`/`ApplicationRunners`/`Session`/`Loaders`/`routes.json`/`authenticationMethods/*.json`/`app/*.json`/`recordDefs/*.json`/`integrations/*.json`/`Binding.php`/`Core/Di`/`Core/Exceptions`/`Classes/JobPreparators`/`Classes/TemplateHelpers`/`Tools/OAuth|Oidc|Formula|ExportCustom|LinkManager|EmailAccount`/`HookManager`/`DataManager`/`defaults/*.php`）/通用实体层/CRM 实体 `.php` 及 Check-3 `TargetRef` 独有集成测试发现与导出/`phpunit.xml`/`Sync-VcUnitWorkDirAppOverlay`/`Invoke-VcLiveBugReproOnPackage` 实测执行与 `BUG_SOURCE_FILES` 100% 全量零盲区/零兜底对齐、`common.ps1` 共享 `Invoke-QaInstallerWithEnvCleanup`（由 `run-regression.ps1` 与 `http-smoke.ps1` 共同调用）凭据恢复实测，以及 `Tester.php` 新鲜度键、真实 PHP 8.4 CLI OPcache 失效（`restoreCleanSnapshot` + `reset()` `fullReset`/增量双路径 `clearstatcache(true)` + `realpath`）、按目录隔离的 `.qa-install-state.json`（零 `config.php` 凭据回写、复制后持久化、增量清理失败阻断）与 Windows `robocopy` 失败直落 `FileManager`（零 `shell_exec` 注入） |
| `scripts/qa/install-app.php` | 独立 CLI 安装器：调用真实 `install/core/Installer.php` 完成 `saveData -> saveConfig -> rebuild -> createUser -> setSuccess` 并输出结构化 JSON |
| `scripts/qa/router.php` | `php -S 127.0.0.1:8081 -t public` 轻量路由脚本，模拟 `public/web.config` 规则以支持 `/api/v1/*`、`/oauth/*`、`/.well-known/*` 与 `/client/*` 探活，拒绝 `.htaccess`/`web.config`（403）与缺失 `/client/*`（404） |
| `scripts/qa/http-smoke.ps1` | 34 项真实 HTTP `127.0.0.1:8081` API 端到端冒烟脚本（含鉴权、运行级唯一命名 CRUD、Role 重复/引用保护 409、ACL 403/404 覆盖 `POST`/`GET`/`PUT`/`DELETE`/`Export`/`Attachment/file` 响应体防泄漏、记录级 `read=own`/`edit=own`/`delete=own` 正向对照 `S4c-own`/`S4e-own`/`S4f-own` 与 `S4a/S4e/S4f-verify` DB 未篡改校验、CSV 导出防注入与附件下载、Token 注销与 `-BaseUrl` 非静默外部夹具清理门禁 `S-cleanup`/`cleanupFailures`，自动启停隔离 MariaDB 3307 与 PHP 内置服务） |
| `scripts/qa/run-live-repros.ps1` + `repros/verify-live-bugs.php` | 当前 `HEAD` / 任意指定提交（`-TargetRef`）活 Bug 真实 MariaDB 复现验证套件（53 项实测：`BUG-01..05` 业务逻辑/时区/WorkingTime/2FA/邮件/Hook + `BUG-06..08` Import/Export × ACL + `BUG-09` 删公司悬空 FK + `BUG-10..12` 定时/后台作业 + `BUG-13..14` Team/User 软删恢复 + `BUG-15..20` Webhook 停用外泄/双通道提醒 ACL 穿透/邮箱电话标量绕过与清零/LinkCheck `parentType` 绕过/Pipeline 级联恢复/RunIdle `created_by_id='system'` + `BUG-21..26` ScheduledEmails/EmailNotifications/NotifyAboutAssignment/ProcessMassEmail/ControlFollowers Portal 跨租户与 `Case.isInternal` 触发/SendAccessInfo 覆写密码 + `BUG-27..30` 改密留存 OAuth2 令牌/停用留存与 OAuth2 刷新续命/密码恢复越权与永不过期/UserSecurity 跳密码与篡改 super-admin 2FA + `BUG-31..34` Activities UpcomingService 跨用户 ACL 绕过/Merge 关系与 Portal 跨租户越权/Meeting&Call getAttendees 实参反写/全文与全局搜索穿透字段级 read=no ACL + `BUG-35..38` UserStream 跨用户与 findOwn 越权/GlobalStream 泄露 read=no 关联与邮件/Portal Note 绕过 stream=no/Lead 转化劫持无关日程与篡改 edit=no 记录 + `BUG-39..43` LinkCheck `{link}Columns` 与 `Email.tasksColumns` `readOnly` 绕过/Batch `SP-A`（Portal `checkUserPermission`、`Avatar`、`GetBusyRanges`、`AclCheck`、`Note\WebSocketSubmit`、`PostSendTest`）/Portal 通知列表活数据与附件 `own` 兜底越权/定时邮件冒充 Admin 发信/货币换算科学计数法、负汇率与 `MassConvertCurrency` 静默损坏 + `BUG-44..47` Preferences body `id` 跨用户覆写与 `autofollow` 篡改/Where 点号关联穿透目标范围与记录级 `read=own` 及字段级 ACL/`ImportEml` 静默绑定无权读取的 `Case`/`Account` 父记录并回显 `parentName`/`Note` 列表与 CSV 导出（及 Portal `isInternal`）`OnlyOwn` ACL 绕过 + `BUG-48..53` 邮件附件改删与链接/分片上传 ACL 绕过及 `NoSmtp` 卡在 `Sending`/`ExternalAccount` 与 `Integration` body `id` 越权覆写及 OAuth2/密钥多通道外泄/`DashboardTemplate` 受限作用域 Admin 及 `Dashboard\Service` ACL 绕过/`UploadUrlService` 原始 URL 文件名导致 `Service::copy()` 403、`Dompdf` 静默丢图、大写转码 MIME 拒收、`VARCHAR(255)` 溢出及伪造 HTML 落库/`DataPrivacy\Erasor` 复合字段 `personName`/`address` `edit=no` 双向 ACL 绕过/`Duplicate\Finder::checkByWhere()` 同步与后台 `Import\Jobs\RunIdle` 跨租户及 `read=no` 查重神谕、`DuplicateWhereBuilders\General` 与 `DuplicateWhereBuilders\Name` `read=no` 字段神谕（含 `Contact` `updateDuplicateCheck` 与写权限落库校验）及 `Lead\ConvertService::processDuplicateCheck()` `create=no` 绕过、明文外泄 `read=no, edit=no` `Account.name`/`Contact.name`/`Opportunity.name` 与缺失 `filterCreateInput()`（`read=yes, edit=no` `emailAddress`/`leadSource` 注入与 `Account`/`Opportunity` `id` 查重抑制），独立安装至 `build/repro-live-<DbPort>-p<PID>` + `espocrm_qa_repro`，零 DB Mock，逐条输出 `REPRODUCED` / `FIXED` / `ERROR` 证据，支持 `-ExpectAllReproduced` 与 `-ExpectAllFixed`） |
| `scripts/qa/verify-change.ps1` | 核心组“改完之后跑这个”一键变更验证脚本：输入 `-BaseRef` + `-TargetRef`（支持远端分支提交，零修改当前工作树），一次性输出三段结果并出 Markdown/JSON 报告——① 受影响集成测试类（`-Workers 2` LPT 并行，真实 MariaDB）、② 新增/改动测试与复现证明（含 `-ProveNewTestsFailOnBase` / `-ReproTestPath` / `BUG-01..53` 活 Bug 前后状态对比）、③ 现有全量单元测试（`tests/unit`，~2s），将单次修复验证从 14 分钟压缩至 2–3 分钟内 |
| `scripts/qa/run-regression.ps1` | 一键回归流水线：自检 → 依赖检查 → 启动 MariaDB 3307 → 纯 PS 组装构建包 → 真实安装 + HTTP 8081 冒烟（含响应体与 JSON 校验、绕过代理）→ PHPUnit（支持 `-Module`、`-Workers 1..2`、`-Repeat` 反 flaky 校验）→ 生成报告 + 失败留证 |
| `scripts/qa/generate-report.ps1` | 解析 PHPUnit JUnit XML（及可选 `verify-repro.ps1` Proof JSON），生成 `docs/qa-report-<YYYY-MM-DD>.md` |
| `scripts/qa/verify-repro.ps1` + `repro-bootstrap.php` | 提交门禁自动化证明：在不修改仓库工作树的前提下，经共享 `Get-QaOverlayPathspecs` 覆盖全部运行期打包路径（`application/`、`install/`、`public/`、`html/`、`bin/`、`client/{res,fonts,modules,img,css,sounds,custom,lib}/` 及根目录 `*.php`/`.htaccess`/`web.config`）构造 `<FixCommit>~1` 未修复构建（若当前工作树在上述路径存在未提交改动，先将隔离构建包清洗回干净 `HEAD` 再镜像覆盖，确保未修复与已修复两阶段均不受脏树污染），并通过 `repro-bootstrap.php` 重定向 Composer PSR-4 `Espo\` 自动加载至切换后的 `build/EspoCRM-<version>/application/Espo`，默认严格要求未修复版本产生**纯断言失败且零跳过**（`failed > 0 && errors == 0 && skipped == 0` 且与修复后用例数一致；若缺陷本身表现为未捕获异常，需显式传入 `-AllowUnfixedError -ExpectedErrorPattern <regex>`），再恢复 `HEAD` 连跑 3 次验证**确定性全绿** |

### 2.1 环境自检

```powershell
# 人类可读表格 + 缺失项精确修复指令
pwsh -File scripts/qa/check-env.ps1

# JSON 输出（供流水线消费）
pwsh -File scripts/qa/check-env.ps1 -Json

# 若已有运行中的 QA/外部 MariaDB 实例，附加实时版本/字符集/时区/目标 Schema 授权探测（支持纯客户端主机无本地 mariadbd.exe）
pwsh -File scripts/qa/check-env.ps1 -CheckLiveDb -DbPort 3307 -RequiredDbNames custom_ci
```

**已校验的 EspoCRM 10.1.4 运行要求：**
- **PowerShell**：`>= 7.3`（脚本使用 `$PSNativeCommandUseErrorActionPreference` 并通过 `#Requires -Version 7.3` 显式声明）
- **PHP**：`>=8.4.0 <8.6.0` 且必须为 **64 位（x64，`PHP_INT_SIZE === 8`）**（匹配 `composer.lock` 中 `maennchen/zipstream-php` 的 `php-64bit` 平台硬约束；`check-env.php` 将非 64 位 PHP 判为 `FAIL`）
- **必选扩展（27 项）**：`json`, `openssl`（`openssl_encrypt`/`openssl_decrypt`/`openssl_random_pseudo_bytes`/`openssl_pkey_get_private`/`openssl_pkey_get_public`/`openssl_pkey_get_details`/`openssl_sign`/`openssl_verify` 均不可被 `disable_functions` 禁用）, `mbstring`, `zip`（**需具备 `\ZipArchive` 且未被 `disable_classes` 禁用**，供 `Pdf\MassService` ZIP 校验与 `AttachmentAndSettingsSecurityRegressionTest` 使用）, `gd`（**需编译启用 FreeType / `imagettftext` 与 PNG/JPEG/GIF/WebP（`imagepng`/`imagecreatetruecolor`/`IMG_PNG`/`IMG_JPG`/`IMG_GIF`/`IMG_WEBP` 及全部 17 项 `imagecreatefrompng`/`imagecreatefromjpeg`/`imagecreatefromgif`/`imagecreatefromwebp`/`imagejpeg`/`imagegif`/`imagewebp`/`imagesavealpha`/`imagecolorallocatealpha`/`imagefill`/`imagecolordeallocate`/`imagedestroy`/`imagealphablending`/`imagettfbbox`/`imagecopyresampled`/`imagerotate`/`imagefilledrectangle`）**，供 `EntryPoints\Avatar`、`EntryPoints\Image` 与 `BUG-40` 使用）, `iconv`, `xml`, `dom`（**需具备 PHP 8.4 Lexbor HTML5 `\Dom\HTMLDocument::createFromString()`、`\Dom\HTMLElement`、`\Dom\NodeList`、`\Dom\Attr`、`\Dom\NamedNodeMap`、`\Dom\HTMLCollection`、`\Dom\Text`、`\Dom\Comment`、`\Dom\DocumentFragment` 及 `\DOMDocument`、`\DOMXPath`、`\DOMElement`、`\DOMAttr`、`\DOMCharacterData`、`\DOMText`、`\DOMDocumentFragment`、`\DOMNode`、`\DOMNodeList` 与 `\DOMException`**，均不可被 `disable_classes` 禁用）, `curl`（**`curl_init`/`curl_setopt`/`curl_setopt_array`/`curl_exec`/`curl_errno`/`curl_error`/`curl_getinfo`/`curl_reset`/`curl_close`/`curl_version` 均不可被 `disable_functions` 禁用**，供 `ApiClient.php`、`HttpClient::send()` 及 HTTP 集成测试使用）, `exif`（**`exif_read_data` 不可被 `disable_functions` 禁用**）, `pdo`（**`\PDO` 不可被 `disable_classes` 禁用**）, `pdo_mysql`, `ctype`, `sodium`, `fileinfo`（**需具备 `\finfo` 与 `FILEINFO_MIME_TYPE`**，供附件 MIME 嗅探与安全回归使用；注：Windows 官方 PHP zip 为动态 `extension=fileinfo`，`php -n` 可卸载用于 `T49` 真实缺失自测，而 Linux/Docker `php:8.4-cli` 常以 `--enable-fileinfo` 静态编入内核无法由 `php -n` 卸载，`T49`/`T51` 已按运行期动态探测并结合 `reproHasFileinfoSupport()` 真值表双路径兼容）, `sockets`, `xmlwriter`（**`\XMLWriter` 不可禁用**）, `xmlreader`（**`\XMLReader` 不可禁用**）, `simplexml`（**`\SimpleXMLElement` 不可禁用**）, `libxml`, `zlib`, `filter`, `phar`（**`\Phar` 不可禁用**）, `tokenizer`, `hash`, `bcmath`（`bcadd`/`bcsub`/`bcmul`/`bcdiv`/`bccomp` 不可禁用，供高精度货币换算 `CalculatorUtil` 与 `BUG-43` 活雷达校验使用，缺失时 `CalculatorUtil` 会静默退化为浮点运算）, `session`（**`session_start`/`session_status`/`session_unset`/`session_cache_limiter`/`session_cache_expire` 均不可禁用**，供 `Core\Session\DefaultSession` 会话与 OAuth 授权流使用），另要求全部 93 项核心日期、反射、DOM、Lexbor HTML5、XML、SPL、生成器、闭包、弱引用、异常与 PDO 类 **`DateTimeZone` / `DateTimeImmutable` / `DateTime` / `DateInterval` / `DatePeriod` / `DateInvalidTimeZoneException` / `DateMalformedStringException` / `Random\RandomException` / `ReflectionClass` / `ReflectionMethod` / `ReflectionProperty` / `ReflectionObject` / `ReflectionFunction` / `ReflectionParameter` / `ReflectionNamedType` / `ReflectionUnionType` / `ReflectionAttribute` / `ReflectionException` / `ReflectionEnum` / `ReflectionEnumUnitCase` / `ReflectionEnumBackedCase` / `RecursiveDirectoryIterator` / `RecursiveIteratorIterator` / `FilesystemIterator` / `FilterIterator` / `RecursiveFilterIterator` / `IteratorIterator` / `AppendIterator` / `RegexIterator` / `RecursiveRegexIterator` / `SplFileInfo` / `SplTempFileObject` / `Closure` / `Generator` / `PDOStatement` / `OpenSSLCertificate` / `OpenSSLAsymmetricKey` / `PDOException` / `RuntimeException` / `GdImage` / `CurlHandle` / `Socket` / `InflateContext` / `DeflateContext` / `InvalidArgumentException` / `LogicException` / `ValueError` / `DivisionByZeroError` / `TypeError` / `ErrorException` / `UnexpectedValueException` / `DomainException` / `RangeException` / `OutOfBoundsException` / `SplFileObject` / `DirectoryIterator` / `DOMElement` / `DOMAttr` / `DOMCharacterData` / `DOMText` / `DOMDocumentFragment` / `DOMNode` / `DOMNodeList` / `DOMException` / `Dom\HTMLElement` / `Dom\NodeList` / `Dom\Attr` / `Dom\NamedNodeMap` / `Dom\HTMLCollection` / `Dom\Text` / `Dom\Comment` / `Dom\DocumentFragment` / `XMLReader` / `JsonException` / `stdClass` / `Exception` / `Error` / `Attribute` / `BadMethodCallException` / `ArrayIterator` / `ArrayObject` / `SplObjectStorage` / `WeakMap` / `WeakReference`** 不可被 `disable_classes` 禁用，且 **`dns_get_record`、`inet_pton`/`inet_ntop`、`password_hash`/`password_verify`、`random_bytes`/`random_int`、`openssl_x509_read`/`openssl_x509_parse`/`openssl_get_cert_locations`、132 项核心运行期文件/环境/正则/多字节/字符校验/哈希/自动加载/错误处理/输出缓冲/计时/URL/编解码/CSV/序列化/流与进程辅助函数（含 `getopt`/`php_ini_loaded_file`/`get_cfg_var`/`json_encode`/`json_decode`/`preg_replace_callback`/`flock`/`ini_set`/`mb_convert_encoding`/`hash_hmac`/`getenv`/`fopen`/`fread`/`fwrite`/`mkdir`/`rmdir`/`rename`/`copy`/`scandir`/`getcwd`/`preg_match_all`/`stream_context_create`/`spl_autoload_register`/`spl_autoload_unregister`/`php_uname`/`date_default_timezone_get`/`version_compare`/`defined`/`method_exists`/`dirname`/`array_is_list`/`chr`/`mb_strlen`/`mb_check_encoding`/`mb_strtolower`/`mb_substr`/`preg_split`/`preg_quote`/`restore_error_handler`/`ctype_digit`/`ctype_alpha`/`hash_equals`/`hash_file`/`mb_strpos`/`mb_strtoupper`/`mb_stripos`/`mb_trim`/`mb_str_split`/`mb_str_pad`/`mb_ereg_replace`/`intdiv`/`chdir`/`set_include_path`/`hrtime`/`ob_start`/`ob_get_level`/`ob_end_clean`/`ob_get_clean`/`hash`/`bin2hex`/`clearstatcache`/`file_exists`/`filemtime`/`parse_url`/`http_response_code`/`ord`/`sprintf`/`base64_encode`/`base64_decode`/`parse_str`/`http_build_query`/`header`/`readfile`/`pathinfo`/`basename`/`fputcsv`/`fgetcsv`/`serialize`/`unserialize`/`tmpfile`/`stream_get_meta_data`/`var_export`/`gmdate`/`md5`/`uniqid`/`strtr`/`time`/`microtime`/`set_exception_handler`/`restore_exception_handler`/`rawurldecode`/`round`/`php_ini_scanned_files`/`usleep`/`libxml_use_internal_errors`/`json_last_error`/`urlencode`/`urldecode`/`glob`/`memory_get_usage`/`memory_get_peak_usage`/`class_alias`/`class_implements`/`property_exists`/`call_user_func`/`error_reporting`/`libxml_clear_errors`/`libxml_get_errors`/`stream_select`/`stream_set_blocking`/`fseek`/`fflush`/`ftruncate`/`register_shutdown_function`/`error_get_last`/`vsprintf`）** 不可被 `disable_functions` 禁用（涵盖 `composer.json`、`systemConfig.php`、`pdo_mysql`、`fileinfo`、`bcmath`、`session` 以及全部非 `provide` 的 `composer.lock` 硬依赖扩展；注：Windows 官方 PHP 8.4 zip 默认注释了 `sodium`、`fileinfo` 与 `sockets`，`check-env.php` 会逐项主动 `FAIL` 拦截并提示在 `php.ini` 中补齐）
- **推荐扩展（1 项）**：`intl`
- **必选运行时能力与命令行工具**：
  - PHP 进程与运行期函数 `proc_open`、`proc_close`、`proc_get_status`、`proc_terminate`、`getmypid`、`escapeshellarg`、`putenv` 未被 `disable_functions` 禁用（用于 `Symfony\Component\Process` 双进程并发回归套件、`Tester.php` 及 `NO_PROXY` 回环环境变量隔离；`check-env.php` 逐项强检）
  - PHP 回环套接字函数 `stream_socket_server`、`stream_socket_accept`、`stream_socket_get_name`、`fsockopen`、`stream_set_timeout`、`stream_get_contents`（以及临时文件函数 `tempnam`）未被 `disable_functions` 禁用，且宿主机允许在 `127.0.0.1:0` 绑定并连接临时本地回环端口（供真实回环 `HttpClient::send()` SSRF/重定向/超时回归与 `T53`/`T55` 零库探针使用；用例内部会在 `try/finally` 中临时设置并还原 `NO_PROXY=127.0.0.1,localhost` / `no_proxy=127.0.0.1,localhost` 以绕过宿主机代理，`check-env.php` 会逐项强检并实测 `tcp://127.0.0.1:0` 绑定/连接与 `tempnam()` 可写性）
  - Windows `robocopy.exe` 在 `PATH` 中可用（`C:\Windows\System32`）
  - **`git.exe` 在 `PATH` 中可用**（`check-env.ps1` 强制校验并通过 `git --version` 报告版本；为 `verify-change.ps1`、`verify-repro.ps1`、`run-live-repros.ps1 -TargetRef`、构建清单 `.qa-build-meta.json` 及 `generate-report.ps1` 的强依赖）
  - **无需前端/归档工具**：所有 `scripts/qa/*.ps1` 脚本均**不依赖** `Node.js`、`npm`、`Grunt` 或 `tar`（打包与镜像完全基于纯 PowerShell + `robocopy.exe`）
- **`php.ini`**：`memory_limit >= 256M`（测试套件建议 `1024M`）、`post_max_size >= 20M`、`upload_max_filesize >= 20M`、`max_execution_time` 为 `0` 或 `>= 180`（`-1` 为非法值报 `WARN`）、`max_input_time` 为 `0`/`-1`（`-1` 或未设继承 `max_execution_time`）或 `>= 180`（`check-env.php` 通过 `get_cfg_var()` 校验 `php.ini` 原始配置；`http-smoke.ps1` 与 `run-regression.ps1` 的 `php -S` 内置服务统一经 `Get-QaPhpServerArgs` 显式注入 `memory_limit=512M`、`opcache.enable=0`、`opcache.restrict_api=`、`date.timezone=UTC`、`session.auto_start=0`、`file_uploads=1`、`max_file_uploads=20`、`enable_post_data_reading=1`、`post_max_size=50M`、`upload_max_filesize=50M`、`max_execution_time=180`、`max_input_time=180` 及每轮独立 `sys_temp_dir`/`upload_tmp_dir`/`session.save_handler=files`/`session.save_path`；全部 QA CLI/Composer/子进程执行器亦统一注入 `-d date.timezone=UTC -d session.auto_start=0 -d session.save_handler=files -d session.save_path=<tmpDir>`）、`date.timezone = UTC`（显式配置有效非 UTC IANA 时区会触发 `check-env.php` `WARN`，非法时区或 `DateTimeZone` 被禁用报 `FAIL`）、`open_basedir` 为空（阻塞仓库/临时目录报 `FAIL`，否则报 `WARN` 且保持 `--json` 零警告）、`auto_prepend_file` 与 `auto_append_file` 均为空（非空报 `FAIL`）、`filter.default` 为空或 `unsafe_raw`（非 `unsafe_raw` 会静默 HTML 转义 HTTP 请求参数并报 `FAIL`）、`zlib.output_compression = Off`、`short_open_tag = Off`、`unserialize_max_depth = 0` 或 `>= 1024`、`max_input_vars >= 1000`、`max_input_nesting_level >= 16`、`pcre.recursion_limit >= 10000`、`pcre.backtrack_limit >= 100000`（不满足报 `FAIL`，且 `parseIniBytes()` / 整型 INI 解析支持 PHP 8.2+ `0x`/`0o`/`0b` 与整数溢出保护）、`variables_order` 须含 `GPCS` 且 `register_argc_argv = On`（缺 `S` 会导致 PHPUnit 崩 `exit=255` 及 `$_SERVER` 为空，关闭 `register_argc_argv` 会导致 `getopt()` 失败与 PHPUnit 崩溃）、`default_charset = UTF-8`、`arg_separator.output = &` 且 `arg_separator.input` 须含 `&`（`ISO-8859-1` 或非 `&` 查询分隔符实测导致查询解析与 EspoCRM 核心单测失败）、`precision = -1`（或 `>= 14`）且 `serialize_precision = -1`（或 `>= 14`，防止浮点与 JSON 序列化精度截断）、**`allow_url_fopen = On`**（Composer 强依赖，`check-env.php` 的 `PHP allow_url_fopen` 项关闭即报 `FAIL`）、**`file_uploads = On`、`max_file_uploads >= 20` 且 `enable_post_data_reading = On`**（HTTP 文件/分片上传与表单 POST 强依赖，`check-env.php` 的 `PHP file_uploads` 项不满足即报 `FAIL`，`Get-QaPhpServerArgs` 同步显式注入 `enable_post_data_reading=1`）、**`PHP CLI OPcache` 检查**（建议保持 `opcache.enable_cli = 0` 且 `opcache.restrict_api = ''`，全部 QA CLI 执行器已显式注入 `-d opcache.enable_cli=0 -d opcache.restrict_api=`；只要 `opcache.restrict_api` 非空，即使 `opcache.enable = 0`/`enable_cli = 0` PHP 8.4 的 `opcache_invalidate()` 仍会触发未静默 `PHP Warning`，故无条件报 `FAIL`；`opcache.enable_cli = 1` 且 `opcache.validate_timestamps = 0` 或 `opcache.file_cache_only = 1` 报 `FAIL`，防止重置期间命中陈旧 `data/config.php`；`opcache.enable_cli = 1` 配 `validate_timestamps = 1` 或 `opcache.enable = 1` + `enable_cli = 0` 带 `validate_timestamps = 0`/`file_cache_only = 1` 均报 `WARN`）、**可读 TLS CA 根证书包**（Windows 官方 PHP zip 无内置系统根证书，需下载 `cacert.pem` 并在 `php.ini` 设置 `openssl.cafile` 与 `curl.cainfo`（如配置 `openssl.capath`，亦须指向含有效 OpenSSL 主体哈希 `<8位哈希>.0` 证书的可读目录），或设置 `SSL_CERT_FILE` / 经 `openssl rehash` 生成 `<8位主体哈希>.0` 证书的 `SSL_CERT_DIR`；`check-env.php` 的 `PHP TLS CA Bundle` 项会对缺失、损坏、未哈希或哈希不匹配路径直接报 `FAIL`）、**已存在且可写的 PHP 运行时临时与会话目录及可用会话处理器**（如将 `sys_temp_dir`/`upload_tmp_dir`/`session.save_path` 指向 D 盘 `D:/learn-data/.tmp`，必须先确保目录已创建——PHP 不会自动新建 `sys_temp_dir`/`upload_tmp_dir`/`session.save_path`，且 `session.save_handler` 须指向已安装处理器（默认 `files`），若在 `session.save_path` 使用 `N;path`（`N > 0`）多级哈希目录须预先创建对应子目录，否则 `session_start()` 会在运行期失败；`check-env.php` 通过 `PHP Temp Directory` 真写探针与隔离 CLI `PHP Session Runtime` 探针双强检）
- **数据库（8 项硬条件）**：MariaDB `>=10.6.0`（或 MySQL `>=8.0.0`；本地托管 MariaDB 实例须提供 `mariadb-install-db.exe` / `mysql_install_db.exe` 初始化数据目录，因 `mariadbd.exe` 不支持 MySQL 的 `--initialize-insecure`，`check-env.ps1` 托管模式缺失即报 `FAIL`），`character-set-server=utf8mb4`、固定无夏令时 UTC 时区（`default-time-zone=+00:00`，`@@session.time_zone` 须显式为 `+00:00`/`UTC`/`Etc/UTC`/`Z`，或 `SYSTEM` 且 `@@system_time_zone` 为固定 UTC，同时实测偏移为 `0`；即便冬季偏移为 `0` 也会拒绝 `Europe/London`、`SYSTEM` + `GMT Standard Time` 等含夏令时时区）、`max_allowed_packet >= 16M`（托管实例自动配置 `64M`）、`InnoDB` 为默认存储引擎（`InnoDB=DEFAULT` 且 `default_storage_engine=InnoDB`，因 EspoCRM `Schema\Builder` 建表不带 `ENGINE=InnoDB`）、`transaction_isolation`（通过 `SHOW SESSION VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation')` 兼容 MariaDB 10.6–11.0 `tx_isolation` 与 MariaDB 11.1+ / MySQL 8.0+ `transaction_isolation`）为 `REPEATABLE-READ` 或 `READ-COMMITTED`（托管实例固定 `REPEATABLE-READ`，拒绝 `SERIALIZABLE` 与 `READ-UNCOMMITTED`）、开启严格模式且兼容的 `sql_mode`（须含 `STRICT_TRANS_TABLES` / `STRICT_ALL_TABLES` / `TRADITIONAL` 之一，且不包含 `ANSI_QUOTES` / `NO_BACKSLASH_ESCAPES`；托管实例由 `Start-QaMariaDb` 显式写入 `sql-mode=STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION`），以及数据库账号具备覆盖**实际目标 Schema**的完整 DML/DDL 权限（`ALL PRIVILEGES` 或显式 `SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX`，并按序解析 MySQL 8.0 `partial_revokes` 输出的 `REVOKE ... FROM` 行，通过 `check-env.ps1 -RequiredDbNames` / `check-env.php --db-names=<csv>` 与 `Assert-QaDbRequirements -RequiredSchemas` 指定，各 QA 脚本自动按当前 `-TestDbName`/`-InstallDbName`/`-DbName`/`-ReproDbName`/`-Workers`/`-SkipInstallSmoke` 精确传入，未指定时默认校验全部 5 个 QA Schema；仅客户端运行 `-CheckLiveDb`/`-UseExistingDb` 时缺失或旧版/不兼容本地 `mariadbd.exe`/`mysqld.exe` 仅报非阻塞 `WARN`，而 `mariadb.exe`/`mysql.exe` 与全部 8 项实时 DB 校验保持 `FAIL` 强制拦截；MariaDB `11.4+` 客户端连接本地非加密实例必须传 `--skip-ssl`，QA 脚本已自动注入）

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
  - 每个 Worker 通过 `TEST_DATABASE_NAME=espocrm_qa_test_w{1,2}`、`TEST_INSTALL_PATH=build/test-<DbPort>-p<PID>-w{1,2}`（单 Worker 为 `build/test-<DbPort>-p<PID>`）与 `TEST_CONFIG_PATH=<runDir>\integration-config-*-w{1,2}.php` 完全隔离运行，互不争抢库、目录或 `tests/integration/config.php`；`finally` 中无条件终止残留子进程树并清理这些端口/PID 隔离目录。
- `-TimingBaselineJunit <path>`: 可选，显式指定用于 `-Workers 2` LPT 分片估算的基线 JUnit XML 文件或目录
- `-Filter <pattern>`: 透传给 PHPUnit `--filter`（启用 `-Filter` 时自动保持单 Worker 执行以避免空分片）
- `-Repeat <1..20>`: 连续运行次数，>1 时自动校验跨轮次确定性
- `-SkipInstallSmoke`: 跳过 `espocrm_qa_install` 全新安装与 HTTP 8081 冒烟
- `-UseExistingDb`: 复用已在 `-DbHost:-DbPort` 运行的 MariaDB（不自动启停，且仅客户端主机缺失或旧版/不兼容本地 `mariadbd.exe`/`mysqld.exe` 时不阻塞；**强制要求 8 项硬条件**：外部数据库必须满足 MariaDB `>=10.6.0` / MySQL `>=8.0.0`、`default-time-zone=+00:00`（UTC）、`character-set-server=utf8mb4`、`max_allowed_packet >= 16M`、`InnoDB=DEFAULT`（`default_storage_engine=InnoDB`）、`transaction_isolation` 为 `REPEATABLE-READ` 或 `READ-COMMITTED`、严格且兼容的 `sql_mode`（含 `STRICT_TRANS_TABLES`/`STRICT_ALL_TABLES`/`TRADITIONAL` 且不含 `ANSI_QUOTES`/`NO_BACKSLASH_ESCAPES`）且当前账号具备覆盖本次实际使用目标 Schema 的完整 DML/DDL 权限 `SELECT`/`INSERT`/`UPDATE`/`DELETE`/`CREATE`/`DROP`/`ALTER`/`INDEX` 或 `ALL PRIVILEGES`；省略 `-UseExistingDb` 时 `Resolve-QaManagedDbHost` 会自动拒绝非回环 `-DbHost` 并将 `localhost` 规范为 `127.0.0.1` 规避 Windows IPv6 `::1` 解析问题）
- `-SkipBuild`: 复用已存在的 `build/EspoCRM-<version>`
- `-ReportPath <path>`: 自定义 Markdown 报告输出路径（默认 `docs/qa-report-<YYYY-MM-DD>.md`）
- `-DbHost`, `-DbPort`, `-DbUser`, `-DbPassword`, `-TestDbName`, `-InstallDbName`, `-HttpPort`
- `-PhpBin`, `-ComposerBin`, `-MariaDbBinDir`

### 2.2.1 隔离 MariaDB 3307 配置、TLS (`--skip-ssl`)、UTC 时区与 Windows 生命周期约束

`Start-QaMariaDb` 为独立的 3307 QA 实例生成 `<TmpRoot>\espocrm-qa-mariadb-3307.ini` 时，在保持 **100% 真实 MariaDB InnoDB SQL/DDL/事务/锁/约束语义** 的前提下，强制设置 `character-set-server=utf8mb4`、`collation-server=utf8mb4_unicode_ci` 与 **`default-time-zone=+00:00`**，并仅为每次都会重建的临时 QA 测试库关闭断电落盘 `fsync` 与 binlog，大幅降低 Windows NTFS 下高频 `Installer::rebuild()` DDL 的 I/O 开销：

```ini
default-time-zone=+00:00
default-storage-engine=InnoDB
transaction-isolation=REPEATABLE-READ
sql-mode=STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION
innodb-flush-log-at-trx-commit=0
innodb-doublewrite=0
innodb-flush-neighbors=0
skip-log-bin
innodb-buffer-pool-size=256M
innodb-log-file-size=128M
table-open-cache=1024
table-definition-cache=1024
```

- **MariaDB 11.4+ 必选 `--skip-ssl`**：从 MariaDB `11.4` 起，`mariadb.exe` / `mariadb-admin.exe` / `mariadb-dump.exe` 默认开启 `--ssl-verify-server-cert=ON`，直连未配置 TLS 证书的本地回环 `127.0.0.1:3307` 会直接拒绝连接。`common.ps1` 的 `Get-QaMariaDbSslArgs` 已自动对 `mariadb*` 客户端追加 `--skip-ssl`；手工通过 `mariadb.exe` 调试 3307 实例时同样必须加 `--no-defaults --skip-ssl`。
- **`-UseExistingDb` 与托管实例的 8 项数据库硬校验**：若传入 `-UseExistingDb` 连接外部已运行的 MariaDB/MySQL 实例，该实例必须同时满足 MariaDB `>=10.6.0` / MySQL `>=8.0.0`、`default-time-zone=+00:00`（UTC）、`character-set-server=utf8mb4`、`max_allowed_packet >= 16M`、`InnoDB=DEFAULT`（`default_storage_engine=InnoDB`，因 EspoCRM 建表省略 `ENGINE=InnoDB`）、`transaction_isolation` 为 `REPEATABLE-READ` 或 `READ-COMMITTED`、严格且兼容的 `sql_mode`（须含 `STRICT_TRANS_TABLES`/`STRICT_ALL_TABLES`/`TRADITIONAL` 且不含 `ANSI_QUOTES`/`NO_BACKSLASH_ESCAPES`）且当前数据库账号具备覆盖本次实际目标 Schema 的完整 DML/DDL 权限（`ALL PRIVILEGES` 或显式 `SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX`）；`check-env.ps1 -CheckLiveDb -RequiredDbNames`（→ `check-env.php --db-names`）及 `Assert-QaDbRequirements -RequiredSchemas`（由 `Start-QaMariaDb` 及全部 5 个数据库脚本 `run-regression.ps1`、`http-smoke.ps1`、`verify-change.ps1`、`run-live-repros.ps1`、`verify-repro.ps1` 在 `-UseExistingDb` 时按各自活跃 Schema 精确传入）会对任一项不达标直接返回 `FAIL` / 抛错拦截，防止非 UTC 宿主机上 `TimezoneDateFilterRegressionTest` 与 `BUG-01` 结果失真，或非默认引擎/事务隔离级/SQL 模式/缺权/大包/字符集问题隐藏至深层失败（无本地或本地为旧版/不兼容 `mariadbd.exe`/`mysqld.exe` 的仅客户端主机传 `-CheckLiveDb`/`-UseExistingDb` 仅报非阻塞 `WARN`）。
- **Windows Job Object / 单会话生命周期约束**：在自动化执行器、CI Runner 或 Agent Shell 中，每次命令调用通常绑定到开启 `KILL_ON_JOB_CLOSE` 的 Windows Job Object——在一次 Shell 调用中后台拉起的 `mariadbd.exe` 会在该次调用退出时被系统自动回收。因此**禁止跨多次独立命令调用持久化后台 `mariadbd.exe` 再传 `-UseExistingDb`**；必须由单个 QA 脚本在**同一次 Shell 调用内**完成“启动 MariaDB → 执行测试 → `finally` 优雅停机”（或将 `-UseExistingDb` 指向独立 Windows 系统服务）。
- **兼容性回退**：若不同版本数据库二进制不识别其中某项参数或遇到日志尺寸不兼容，`Start-QaMariaDb` 会自动降级关闭调优项并重试启动，绝不阻塞测试执行；且该配置文件仅作用于 3307 临时 QA 实例，严禁用于生产库或 3306 开发库。

### 2.2.2 集成测试加速机制与同机实测基准

除 3307 临时库 InnoDB 调优与 `-Workers 2` LPT 负载均衡分片外，QA 测试基座在 `tests/integration/Core/` 中实现了两项**零损真实库隔离**的提速优化（绝不 mock 数据库或跳过真实事务）：
1. **洁净事务内存快照复用**（`Registry::$cleanSnapshot` + `Tester::install()` + `BaseTestCase::tearDown()`）：当上一个用例为洁净事务型用例、回滚成功且未在 `EntityManager` 连接上触发隐式提交 DDL 时，下一个用例直接清空 `data/`、`custom/Espo/Custom`、`client/custom` 并按字节还原洁净安装后的配置快照（自动校验清理与写入结果并失效 OPcache），跳过重复的 75 表 `INFORMATION_SCHEMA` 全量检查与 `Installer::rebuild()`；若任一用例在 `EntityManager` 连接触发隐式提交 DDL（嵌套回滚异常或事务提前结束）、调用 `reCreateApplication(reuse: false)`、带 `dataFile`/`pathToFiles`/`initData`（含约定路径 fixture）/`#[NoTransaction]` 或 `fullReset()`，自动令 `Registry::$isCleanAndReady = false` 触发完整删表重建（注：`DataManager::rebuild()` 使用独立数据库连接，因此直接调用 `DataManager::rebuild()` 的新用例仍应显式标注 `#[NoTransaction]`）。可通过环境变量 `TEST_DISABLE_CLEAN_SNAPSHOT=1` 强制关闭用于排查。
2. **Windows 原生 `robocopy /MIR /MT:8` 与按安装目录隔离的 `.qa-install-state.json`**（`Tester::reset()`）：`$fullReset` 场景在 Windows 下优先使用原生多线程 `robocopy /MIR` 替代 POSIX `rm -rf` + `cp -r`（POSIX 分支通过 `DIRECTORY_SEPARATOR !== '\\'` 严格隔离为非 Windows 专用，Windows 下 `robocopy` 失败直接回退纯 PHP `FileManager`，无需 `Git\usr\bin` 或 `-d disable_functions=shell_exec`）；安装新鲜度状态（`lastModifiedTime` / `lastBuildToken`）按 `TEST_INSTALL_PATH` 隔离保存于 `<installPath>/.qa-install-state.json`（全量重置复制前先清除、仅在复制成功后原子写入），绝不回写 `tests/integration/config.php`（避免环境变量模式凭据外泄或跨目录误跳过重置）。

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

工作原理（**零侵入仓库工作树**）：
1. 通过 `git diff --name-status --no-renames <FixCommit>~1 <FixCommit> -- <Get-QaOverlayPathspecs>` 精确提取该提交修改/新增/删除的运行覆盖文件（兼容普通提交与合并提交，统一覆盖 `common.ps1` `Get-QaOverlayPathspecs` 全部 27 项运行时路径：`application/`、`install/`、`public/`、`html/`、`bin/`、`client/{res,fonts,modules,img,css,sounds,custom,lib}/`、根目录 `*.php`、`LICENSE.txt`、`.htaccess` 与 `web.config`）。
2. 构建 `build/EspoCRM-<version>` 后，若检测到当前工作树在 `Get-QaOverlayPathspecs` 任一运行时路径存在未提交改动或未追踪文件（`Get-QaDirtyOverlayPaths` 在 `git status` 失败时亦严格 fail-closed 抛错，避免脏树漏洗），立即告警并在 `$defaults.TmpRoot` 下构造独立的隔离干净基线副本 `espocrm-qa-cleanhead-<shortSha>-<runId>`（通过 `Sync-QaReproOverlayDir` 清洗回干净 `HEAD` 并写入 `isOverlay: true` 标记，**绝不**原地修改或污染 `build/EspoCRM-<version>` 的原始 `.qa-build-meta.json`），再分别派生未修复副本 `espocrm-qa-unfixed-<shortSha>-<runId>`（按 `<FixCommit>~1` 原始字节恢复 `M`/`D` 文件、删除 `A` 文件）与已修复阶段使用，并在 `finally` 还原原始 `build/EspoCRM-<version>`，确保未修复与已修复两阶段均不受脏工作树污染。
3. 仅替换 `build/EspoCRM-<version>`（同卷原子重命名，跨卷自动回退 `robocopy`），使用端口/PID 隔离目录 `build/test-<DbPort>-p<PID>` 与每轮独立 `TEST_CONFIG_PATH`（完全隔离且绝不修改仓库根目录 `tests/integration/config.php`），通过 `-d auto_prepend_file=scripts/qa/repro-bootstrap.php` 与 `--bootstrap scripts/qa/repro-bootstrap.php`（配合 `ESPO_QA_OVERRIDE_APP_DIR` 及 `ESPO_QA_REPRO_BOOTSTRAPPED` 幂等守卫）在 `vendor/bin/phpunit` 加载 `class-aliases.php` 之前即完成 `Espo\`/`tests\integration\` PSR-4 与优化类图覆盖，在真实 MariaDB 上运行指定集成测试并验证其**真实失败**。
4. 在 `finally` 中无条件恢复 `HEAD` 构建包，再对 `HEAD` 连续运行 `-RepeatFixed`（默认 3）次，验证全部通过且结果完全一致，输出 JSON 证据并可选渲染到 Markdown 报告。

> 说明：`verify-repro.ps1` 通过替换 `build/EspoCRM-<version>` 实现零侵入验证，因此仅适用于集成测试（`tests/integration/...`）；若传入 `tests/unit/...` 会立即报错防止误判。

### 2.4 活 Bug 真实复现套件（`run-live-repros.ps1`）

针对当前 `HEAD` 或任意指定提交（`-TargetRef`）在真实 MariaDB（独立 Schema `espocrm_qa_repro` + 端口/PID 隔离安装目录 `build/repro-live-<DbPort>-p<PID>`）上验证 `BUG-01..53` 的活复现/已修复状态，零 DB Mock，零改动当前工作树：

```powershell
# 1) 报告模式：运行全部 53 项活 Bug 复现并输出 JSON 报告
pwsh -NoProfile -File scripts/qa/run-live-repros.ps1 `
    -OutputJson D:\learn-data\.tmp\espocrm-qa-artifacts\live-repros.json

# 2) 仅跑指定一项或多项 Bug，并要求全部复现（CI 门禁：确认未修复分支必现）
pwsh -NoProfile -File scripts/qa/run-live-repros.ps1 `
    -Only BUG-06-import-acl-bypass,BUG-07-import-service-revert-delete-acl `
    -ExpectAllReproduced

# 3) 对指定修复提交（无需切换分支）验证目标 Bug 已修复（CI 门禁：要求全部 FIXED）
pwsh -NoProfile -File scripts/qa/run-live-repros.ps1 `
    -TargetRef b3c895a663 `
    -Only BUG-06-import-acl-bypass `
    -ExpectAllFixed

# 4) 强制重建构建包或复用已有构建包
pwsh -NoProfile -File scripts/qa/run-live-repros.ps1 -RebuildPackage -Only BUG-01-timezone-allday-date-filter
pwsh -NoProfile -File scripts/qa/run-live-repros.ps1 -SkipBuild -Only BUG-01-timezone-allday-date-filter
```

**常用参数：**
- `-TargetRef <git-ref>`：可选，在不改动工作树的前提下将指定提交相对 `HEAD` 的全部运行时覆盖路径（`Get-QaOverlayPathspecs`，含 `application/`、`install/`、`public/`、`html/`、`bin/`、`client/{res,fonts,modules,img,css,sounds,custom,lib}/`、根目录 `*.php`、`LICENSE.txt`、`.htaccess` 与 `web.config`）差异覆盖到隔离的 `build/repro-live-<DbPort>-p<PID>`；若当前工作树在上述路径存在未提交改动，会输出显式告警并在隔离副本中同步为 `-TargetRef` 对应内容，避免脏工作树污染验证结果。
- `-Only <bugId[,bugId...]>`：按 ID 过滤只跑指定 Bug（支持逗号分隔或数组，校验白名单 `BUG-01..53`）。
- `-ExpectAllReproduced`：门禁模式——要求全部所选 Bug 均返回 `REPRODUCED` 且 `ERRORS == 0`，否则以非零退出码失败（不可与 `-ExpectAllFixed` 同用）。
- `-ExpectAllFixed`：门禁模式——要求全部所选 Bug 均返回 `FIXED` 且 `ERRORS == 0`，否则以非零退出码失败。
- `-RebuildPackage`：强制以 `-Force` 全量重建 `build/EspoCRM-<version>`（不可与 `-SkipBuild` 同用）。
- `-SkipBuild`：复用已存在的 `build/EspoCRM-<version>`（不自动重建）；当与 `-TargetRef` 联用时，**仍强制校验** `build/EspoCRM-<version>/.qa-build-meta.json`（要求清单存在、`headSha === HEAD`、`treeHash`/`composerLockHash`/`vendorInstalledHash` 匹配、`dirtyAppInstall === false` 且非 overlay 包，不满足时直接报错退出，防止陈旧/脏基线或错配 `vendor/` 污染覆盖结果）。默认（未传 `-SkipBuild` / `-RebuildPackage`）同样会检查 `.qa-build-meta.json` 清单及 `application/`、`install/`、`public/`、`client/`、`html/`、`bin/`、`composer.lock`、`vendor/composer/installed.json` 与根目录 `*.php` 脚本的时间戳，发现过旧即自动同步重建。
- 其他参数：`-OutputJson <path>`、`-UseExistingDb`（需满足第 2.2.1 节 `Assert-QaDbRequirements` 全部 8 项数据库硬校验：版本、UTC 时区、`utf8mb4`、`max_allowed_packet >= 16M`、`InnoDB=DEFAULT`、`transaction_isolation` 为 `REPEATABLE-READ`/`READ-COMMITTED`、严格且兼容 `sql_mode` 及目标 Schema 完整 DML/DDL 权限 `SELECT`/`INSERT`/`UPDATE`/`DELETE`/`CREATE`/`DROP`/`ALTER`/`INDEX` 或 `ALL PRIVILEGES`）、`-DbHost`、`-DbPort`、`-DbUser`、`-DbPassword`、`-DbName`（默认 `espocrm_qa_repro`）、`-PhpBin`、`-ComposerBin`、`-MariaDbBinDir`。

### 2.5 一键变更验证（`verify-change.ps1`，核心组“改完之后跑这个”）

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
1. **受影响的集成测试类**：根据 `git diff BaseRef..TargetRef` 精准映射至对应上游模块测试（含 `TargetRef` 独有的分支加固测试，通过 `git ls-tree` 自动发现并导出）与 QA 回归套件（自动排除阶段 2 已跑的新增/改动用例，避免重复运行），在真实 MariaDB 3307 上以 `-Workers 2` LPT 均衡并行执行。
2. **新增/改动测试与复现证明**：运行本提交新增/修改的单元与集成测试；加 `-ProveNewTestsFailOnBase` 可在 `BaseRef` 上反向证明新用例修复前必败——默认严格要求**纯断言失败且零跳过**（`!ParseError && Total > 0 && ExitCode != 0 && Failed > 0 && Errors == 0 && Skipped == 0`，并显式记录 `ErrorsOnlyOnBase`，防止缺少类/引导崩溃或跳过用例被误算作有效复现；仅当未修复缺陷本身表现为未捕获异常时才可配合 `-AllowUnfixedError -ExpectedErrorPattern <regex>` 放行）；传 `-ReproTestPath` 且 `TargetRef != HEAD` 时若文件存在于 `TargetRef` 则自动从 `TargetRef` 导出，单元测试复现均在隔离 `$unitWorkDir` 中执行以确保 CWD 相对路径 `application/Espo/Resources/` JSON 元数据与目标 ref 严格一致；传 `-ReproBugIds`（或文件命中 `BUG-01..53` 自动触发）可在真实 MariaDB 对比 `BaseRef -> TargetRef` 状态跃迁（`REPRODUCED -> FIXED` 即 `FIXED_VERIFIED`，`FIXED -> REPRODUCED` 即 `REGRESSED`）。
3. **现有全量单元测试（`tests/unit`）**：在隔离目录中运行目标提交（`TargetRef`）的全部现有单元测试（`ai-lab/qa` 基线 `HEAD` 含 `1,848` 个用例；随不同分支/提交增减，如下方 `hardening` 提交含 `1,878` 个用例；耗时 ~2s），确保无回归。

**构建清单（`.qa-build-meta.json`）与异常中断自恢复：**
- `Build-QaEspoPackage` 会在 `build/EspoCRM-<version>/.qa-build-meta.json` 写入 `{ headSha, treeHash, dirtyAppInstall, dirtySignature, composerLockHash, vendorInstalledHash, isOverlay, builtAtUtc }`。`run-regression.ps1`、`http-smoke.ps1`、`run-live-repros.ps1` 与 `verify-change.ps1` 在未传 `-SkipBuild` 时每次复用包前均先调用 `Test-QaBuildPackageStale` 校验清单，且 `-SkipBuild` 仍经 `Assert-QaBuildPackageIntegrity -RejectOverlay` 严格要求 `isOverlay === false`、`headSha` 非空与布尔 `dirtyAppInstall`，只要清单缺失、标记为覆盖包、`HEAD`/树哈希/脏工作树/`composer.lock`/`vendor/composer/installed.json` 哈希变化，或 `application/`、`install/`、`public/`、`client/`、`html/`、`bin/` 及根目录 `*.php` 脚本存在更新文件，即自动触发重建或闭失败拦截。
- `verify-change.ps1` 与 `verify-repro.ps1` 切换目标/未修复版本前均将原 `HEAD` 构建包同卷原子移动至 `build/EspoCRM-<version>.qa-head-backup-<runId>`，在 `finally` 恢复原包并**保留原始 `.qa-build-meta.json` 与时间戳**；若上次运行被强杀（`SIGKILL` / `taskkill /F`）遗留了 `build/EspoCRM-<version>.qa-head-backup-*`，下次启动 `verify-change.ps1`、`verify-repro.ps1`、`run-live-repros.ps1`、`run-regression.ps1` 或 `http-smoke.ps1`（即便传入 `-SkipBuild`）都会在启动阶段无条件调用 `Restore-QaInterruptedHeadBackup` 自动恢复。

**同机实测验证基准（Windows 11 / PHP 8.4.28 / MariaDB 11.4.14，含 `-ProveNewTestsFailOnBase`）：**
- `403951e5b8`（CSV 导入截断修复）：**`109.33s`（1.8 分钟）**，三段全绿（Affected 8/8 + `ImportTest` 23/23 + Full Unit 1,878/1,878；注：开启严格 `Errors == 0` 校验后，若 Base 侧因新增方法产生 1 条 PHPUnit error，需搭配 `-AllowUnfixedError -ExpectedErrorPattern <regex>`）。
- `b3c895a663`（CSV 导入 ACL-01 修复）：**`141.62s`（2.4 分钟）**，三段全绿（Affected 8/8 + `ImportTest` 36/36 且 Base 纯断言失败 13 fail / 0 err + `BUG-06` `REPRODUCED -> FIXED` + Full Unit 1,878/1,878）。

### 2.6 单独生成可见报告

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
- **Failure Details**：精确断言/异常栈（含 `SKIPPED` 用例详情）+ `$ArtifactDir` 中失败 Worker 的 `failed-logs-*/`（或回退 `-LogDir`，默认 `build/test/data/logs/*.log`）尾部摘录 + 现场目录路径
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
| `composer install` 报错缺 `ext-sodium` / `ext-sockets` / `ext-xmlwriter` 或 `php-64bit` | `composer.lock` 强要求 64 位 PHP 与 `sodium`（`lcobucci/jwt`）、`sockets`（`php-amqplib`）、`xmlwriter`（`phpspreadsheet`/`phpunit`），且 Windows PHP zip 默认注释了 `sodium`/`fileinfo`/`sockets` | 确认使用 64 位（x64）PHP 8.4/8.5，并在对应 `php.ini` 取消注释 `extension=sodium`、`extension=fileinfo`、`extension=sockets`、`extension=xmlwriter`，重跑 `check-env.ps1` |
| `Port 3307 is already in use` | 已有进程占用 3307 端口 | 运行 `Get-NetTCPConnection -LocalPort 3307` 排查；若复用已有 QA 实例可传 `-UseExistingDb`，否则换 `-DbPort` |
| `Port 8081 is already in use` | 已有进程占用 8081 端口 | 停止占用进程或传 `-HttpPort <port>`，或使用 `-SkipInstallSmoke` |
| 集成测试报 `Could not read bootstrap.php` | 上游 Windows 下 `Tester.php` 误走 `rm -rf`/`cp -r` 分支（详见 [`docs/WINDOWS.md`](WINDOWS.md)） | `ai-lab/qa` 的 `Tester.php` 在 Windows 下优先调用原生 `robocopy.exe /MIR /MT:8`，并将 POSIX `rm -rf`/`cp -r` 分支隔离在 `DIRECTORY_SEPARATOR !== '\\'` 下，不可用时自动直接回退纯 PHP `FileManager`（无需 `Git\usr\bin` 或 `-d disable_functions=shell_exec`） |
| 集成测试连接到了旧库/错误端口 | 直接裸跑 `phpunit` 时仓库中残留 `tests/integration/config.php` 优先级高于 `TEST_DATABASE_*` 环境变量 | 始终经由 `run-regression.ps1`、`verify-repro.ps1` 或 `verify-change.ps1` 执行——三者均通过每轮隔离的 `TEST_CONFIG_PATH` 精准定向并绝不依赖或修改仓库根目录 `tests/integration/config.php` |
| `MariaDB exited prematurely` | 数据目录损坏或参数不兼容 | 查看 `<TmpRoot>\espocrm-qa-mariadb-<DbPort>-error.log`；可删除 `<TmpRoot>\espocrm-qa-mariadb-data[-<DbPort>]` 后重跑自动重建 |
| `TLS/SSL error: self-signed certificate`（MariaDB 11.4+） | MariaDB `11.4+` 客户端默认强制校验 TLS 证书 | QA 脚本已通过 `Get-QaMariaDbSslArgs` 自动传 `--skip-ssl`；手工执行 `mariadb.exe` 时需加 `--no-defaults --skip-ssl` |
| 时区/日期筛选用例失败（配合 `-UseExistingDb`） | 外部 MariaDB 未配置 UTC 时区 | 启动外部 DB 时配置 `default-time-zone=+00:00`，或去掉 `-UseExistingDb` 由 QA 脚本管理 3307 实例 |
| 后台启动的 `mariadbd` 在下一条命令中消失 | 自动化 Runner 的 Windows Job Object 在命令结束时回收子进程 | 将启动、测试、停机保持在**同一次 Shell 调用**内（让 QA 脚本自动管理 MariaDB），勿跨命令拆分为 `-UseExistingDb` |
| 上次强杀后 `build/EspoCRM-<ver>` 缺失或残留 `.qa-head-backup-*` | `verify-change.ps1` 或 `verify-repro.ps1` 在换包期间被强杀 | 重新运行 `verify-change.ps1`、`verify-repro.ps1`、`run-live-repros.ps1`、`run-regression.ps1` 或 `http-smoke.ps1` 时，`Restore-QaInterruptedHeadBackup` 会在启动阶段无条件检测并恢复，再按 `.qa-build-meta.json` 校验新鲜度 |
| 集成测试中 DI 可空参数静默为 `null` 或 `ORM\Defs` 取不到字段 `link`/`column` | 核心组 `5003cd9314` 确认两处 EspoCRM 框架陷阱：`InjectableFactory` 对未在 `Binding.php`/`containerServices.json` 显式绑定的 `?T $param = null` 静默注入 `null`；`EntityManager::getDefs()` 仅读 `ormMetadata.php`，不含非 ORM 的 UI/过滤字段参数（如 `Contact.acceptanceStatusMeetings`） | 编写无构造 BC 改动的依赖或测试探针时通过 `Di\*Aware` + `Di\*Setter` 或 `$injectableFactory->create(...)` 获取依赖；读取非 ORM 字段参数时统一使用 `Espo\Core\Utils\Metadata`（`entityDefs.<Scope>.fields.<field>.*`）而非 `ORM\Defs` |
| 集成测试 `createUser()` 传 `SelectBuilder::forUser()` 报 `User must be fetched`，或多词实体子查询报 `Unknown column` | 核心组 `519c706744` 确认两处集成测试坑点：① `BaseTestCase::createUser()` 返回的新建 `User` 实体的 `isFetched() === false`，直接传给 `SelectBuilder::forUser($user)->withWherePermissionCheck()` 会触发 `Acl\Table\DefaultTable:110` 抛 `RuntimeException: User must be fetched before ACL check.`；② `BaseMapper::addFromAliasToSelectQuery()` 会将未设别名的 `FROM` 统一改写为 `lcfirst($entityType)`（如 `FROM target_list AS targetList`），单词实体表名与别名相同而多词实体不同 | ① 传 `User` 给 `forUser()` 前先经 `$em->getEntityById(User::ENTITY_TYPE, $user->getId())` 重查（或经 `$this->authenticate(...)` 登录）；② 验证相关子查询过滤器（`notLinkedWith`/`arrayNoneOf`/`arrayIsEmpty`/`NOT`）时必须在真实 MariaDB 上以多词实体（`TargetList`/`DocumentFolder`/`EmailFilter`）走 `RDBRepository::clone($query)->find()/count()` |
| 真实 InnoDB `FULLTEXT` 集成测试返回 0 行，或嵌套 savepoint / `PDO::FETCH_ASSOC` 整数 FK / PowerShell `git show` 踩坑 | 核心组 `34602222fa`（`docs/DEV_ENV.md`）确认 4 处真库/工具链坑点：① `BaseTestCase` 外层未提交事务下 InnoDB `FULLTEXT` 索引不会索引新建行，导致真实 `MATCH(...)` 即使对 `admin` 也返回 0 行；② `TransactionManager::rollback()` 在 `rollbackToSavepoint()` 前先递减 `$this->level`；③ `PDO::FETCH_ASSOC` 对整数外键可返回原生 `int` 而 `Entity::getId()` 返回 `string`；④ PowerShell `git show <ref>:<path> \| Set-Content -NoNewline` 会把整份文件拼成单行破坏 `//` 注释与 PHP 词法 | ① 真库 `FULLTEXT` 用例必须标注 `#[NoTransaction]`（导入 `use integration\Core\NoTransaction;`，无 `tests\` 前缀）并在 `finally` 清理数据；② 嵌套 savepoint 先记录 `$startLevel = $tm->getLevel()` 并在 `catch` 中用 `while ($tm->getLevel() > $startLevel)` 守卫；③ 比较 FK 时用 `(is_string($v) \|\| is_int($v)) && (string) $v === $id`；④ 跨提交导出文件用 `(git show <ref>:<path>) -join "\`n"` 或 `git checkout <ref> -- <path>` |
| Detached `git worktree` 改前抽查误读主仓库类、PHPStan L8 `Di\*Setter` 报错、或 `entityDefs.readOnly` 拦住 Admin | 核心组 `941b1c58a5`（`docs/DEV_ENV.md`）确认 3 处坑点：① 在 detached worktree 中用 `--bootstrap <主仓库>/vendor/autoload.php` 会按主仓库路径解析 `Espo\` PSR-4 致改前验证假绿；② `Di\*Setter` trait 属性无原生类型却标了非空 `@var`，`$this->config?->get()` 与 `isset($this->config)` 均被 PHPStan L8 拦截；③ `GlobalRestriction` 将 `entityDefs.<Scope>.fields/links.*.readOnly: true` 折入 `TYPE_READ_ONLY`，使 `Acl::checkField/checkLink(..., ACTION_EDIT)` **对 Admin 也返回 `false`** | ① 独立 worktree 务必独立 `composer install` 或经自定义 bootstrap 调用 `$loader->setPsr4('Espo\\', [$wt . '/application/Espo/'])` 重定向；② `Di\*Setter` 通过局部 `/** @var ?Config $config */ $config = $this->config;` 或 `instanceof` 判空；③ 切勿全局豁免 `entityDefs.readOnly`（会绕过 Entity Manager 只读字段），仅白名单核实过的内置派生字段 |

---

## 5. QA 工程红线

1. **真实数据库铁律**：所有集成与回归测试必须在真实 MariaDB 上执行，禁止 mock 数据库或弱化断言凑绿。
2. **严禁修改业务代码**：QA 分支只修改 `tests/`、`scripts/qa/`、`docs/QA.md` 及报告文件，绝不改动 `application/`、`client/`、`composer.json`、`package.json`、`Gruntfile.js`、`.gitignore`。若在 `HEAD` 中发现新缺陷，提交最小复现单交由 `crm-core` 修复。
3. **提交前双门禁**：每个历史缺陷回归测试必须经 `verify-repro.ps1` 证明“未修复版本失败 + 修复版本连跑 3 次稳定通过”，并经只读 Diff 审查通过后方可提交；仅推送到 `github ai-lab/qa`，严禁推送上游 `origin`。
4. **进程与环境洁癖**：禁止留存孤儿 `mariadbd` 或 `php -S` 进程；所有临时数据与产物必须留在第 1 节约定的隔离临时根目录（优先 `$env:ESPO_QA_TMP_ROOT`，其次在 `D:\learn-data` 目录存在时使用 `D:\learn-data\.tmp\`，否则自动回落至 `<repo>\build\.qa-local\.tmp\`），严禁污染系统盘用户目录或仓库工作树。
