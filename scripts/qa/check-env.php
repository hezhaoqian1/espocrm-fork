<?php
/************************************************************************
 * This file is part of EspoCRM.
 *
 * EspoCRM – Open Source CRM application.
 * Copyright (C) 2014-2026 EspoCRM, Inc.
 * Website: https://www.espocrm.com
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * The interactive user interfaces in modified source and object code versions
 * of this program must display Appropriate Legal Notices, as required under
 * Section 5 of the GNU Affero General Public License version 3.
 *
 * In accordance with Section 7(b) of the GNU Affero General Public License version 3,
 * these Appropriate Legal Notices must retain the display of the "EspoCRM" word.
 ************************************************************************/

declare(strict_types=1);

/**
 * Standalone EspoCRM QA PHP runtime & optional live DB environment self-check.
 * Zero dependency on vendor/autoload.php so it runs cleanly before `composer install`.
 */

$options = getopt('', [
    'check-live-db',
    'db-host:',
    'db-port:',
    'db-user:',
    'db-password:',
]);

$checkLiveDb = array_key_exists('check-live-db', $options);
$dbHost = isset($options['db-host']) && is_string($options['db-host']) ? $options['db-host'] : '127.0.0.1';
$dbPort = isset($options['db-port']) && is_string($options['db-port']) ? (int) $options['db-port'] : 3307;
$dbUser = isset($options['db-user']) && is_string($options['db-user']) ? $options['db-user'] : 'root';

$dbPassword = '';
if (isset($options['db-password']) && is_string($options['db-password'])) {
    $dbPassword = $options['db-password'];
} elseif (getenv('ESPO_QA_DB_PASSWORD') !== false) {
    $dbPassword = (string) getenv('ESPO_QA_DB_PASSWORD');
} elseif (getenv('MYSQL_PWD') !== false) {
    $dbPassword = (string) getenv('MYSQL_PWD');
}

/**
 * Convert PHP shorthand byte notation (e.g. 256M, 1G, 512K) into bytes.
 * Returns -1 for unlimited (-1), or null if unparseable.
 */
function parseIniBytes(string $raw): ?int
{
    $trimmed = trim($raw);
    if ($trimmed === '') {
        return null;
    }
    if ($trimmed === '-1') {
        return -1;
    }
    if (!preg_match('/^([0-9]+)\s*([KMG])?B?$/i', $trimmed, $m)) {
        return null;
    }

    $value = (int) $m[1];
    $unit = isset($m[2]) ? strtoupper($m[2]) : '';

    return match ($unit) {
        'K' => $value * 1024,
        'M' => $value * 1024 * 1024,
        'G' => $value * 1024 * 1024 * 1024,
        default => $value,
    };
}

$phpIniPath = php_ini_loaded_file();
$iniLabel = is_string($phpIniPath) && $phpIniPath !== '' ? $phpIniPath : 'php.ini';

$checks = [];

// 1. PHP Version (>= 8.4.0 && < 8.6.0)
$phpVersionOk = version_compare(PHP_VERSION, '8.4.0', '>=') && version_compare(PHP_VERSION, '8.6.0', '<');
$checks[] = [
    'name' => 'PHP Version',
    'category' => 'php',
    'status' => $phpVersionOk ? 'PASS' : 'FAIL',
    'value' => PHP_VERSION,
    'required' => '>=8.4.0 <8.6.0',
    'remediation' => $phpVersionOk
        ? ''
        : 'Install PHP 8.4.x or 8.5.x into D:\learn-data\tools\php (or set $env:ESPO_PHP_BIN).',
];

// 2. Required PHP Extensions
// Aligns with composer.json, systemConfig.php, pdo_mysql, plus ext-sodium (composer.lock -> league/oauth2-server -> lcobucci/jwt).
$requiredExtensions = [
    'json',
    'openssl',
    'mbstring',
    'zip',
    'gd',
    'iconv',
    'xml',
    'dom',
    'curl',
    'exif',
    'pdo',
    'pdo_mysql',
    'ctype',
    'sodium',
    'fileinfo',
];

$missingRequired = [];
foreach ($requiredExtensions as $ext) {
    if (!extension_loaded($ext)) {
        $missingRequired[] = $ext;
    }
}

$missingRequiredRemediations = [];
foreach ($missingRequired as $ext) {
    if ($ext === 'sodium') {
        $missingRequiredRemediations[] = "Add extension=sodium to {$iniLabel} — required by composer.lock -> league/oauth2-server -> lcobucci/jwt";
    } elseif ($ext === 'fileinfo') {
        $missingRequiredRemediations[] = "Add extension=fileinfo to {$iniLabel} — disabled by default in Windows PHP zip; required for Attachment MIME sniffing & QA security suites";
    } else {
        $missingRequiredRemediations[] = "Enable extension={$ext} in {$iniLabel}";
    }
}

$checks[] = [
    'name' => 'PHP Required Extensions',
    'category' => 'php',
    'status' => count($missingRequired) === 0 ? 'PASS' : 'FAIL',
    'value' => count($missingRequired) === 0
        ? sprintf('All %d loaded', count($requiredExtensions))
        : 'Missing: ' . implode(', ', $missingRequired),
    'required' => implode(', ', $requiredExtensions),
    'remediation' => implode('; ', $missingRequiredRemediations),
];

// 3. Recommended PHP Extensions
$recommendedExtensions = ['xmlwriter', 'bcmath', 'intl'];
$missingRecommended = [];
foreach ($recommendedExtensions as $ext) {
    if (!extension_loaded($ext)) {
        $missingRecommended[] = $ext;
    }
}

$checks[] = [
    'name' => 'PHP Recommended Extensions',
    'category' => 'php',
    'status' => count($missingRecommended) === 0 ? 'PASS' : 'WARN',
    'value' => count($missingRecommended) === 0
        ? sprintf('All %d loaded', count($recommendedExtensions))
        : 'Missing: ' . implode(', ', $missingRecommended),
    'required' => implode(', ', $recommendedExtensions),
    'remediation' => count($missingRecommended) === 0
        ? ''
        : 'Enable ' . implode(', ', array_map(static fn (string $e): string => "extension={$e}", $missingRecommended)) . " in {$iniLabel}.",
];

// 3b. Required PHP process function: proc_open (used by Symfony Process / multi-process QA suite & Windows robocopy mirror)
$procOpenEnabled = function_exists('proc_open');
$checks[] = [
    'name' => 'PHP proc_open Function',
    'category' => 'php',
    'status' => $procOpenEnabled ? 'PASS' : 'FAIL',
    'value' => $procOpenEnabled ? 'Enabled' : 'Disabled (listed in disable_functions)',
    'required' => 'proc_open enabled',
    'remediation' => $procOpenEnabled
        ? ''
        : "Remove proc_open from disable_functions in {$iniLabel} (required by multi-process concurrency tests and Windows Tester robocopy mirror).",
];

// 4. php.ini: memory_limit
$rawMemoryLimit = (string) ini_get('memory_limit');
$memoryBytes = parseIniBytes($rawMemoryLimit);
$minMemoryBytes = 256 * 1024 * 1024;
$recMemoryBytes = 1024 * 1024 * 1024;

if ($memoryBytes === -1 || ($memoryBytes !== null && $memoryBytes >= $recMemoryBytes)) {
    $memStatus = 'PASS';
    $memRemediation = '';
} elseif ($memoryBytes !== null && $memoryBytes >= $minMemoryBytes) {
    $memStatus = 'WARN';
    $memRemediation = "Set memory_limit = 1024M in {$iniLabel} for full PHPUnit integration suites (minimum 256M is met).";
} else {
    $memStatus = 'FAIL';
    $memRemediation = "Set memory_limit = 1024M (minimum 256M) in {$iniLabel}.";
}

$checks[] = [
    'name' => 'PHP memory_limit',
    'category' => 'php-ini',
    'status' => $memStatus,
    'value' => $rawMemoryLimit !== '' ? $rawMemoryLimit : '(unset)',
    'required' => '>=256M (recommend 1024M)',
    'remediation' => $memRemediation,
];

// 5. php.ini: post_max_size
$rawPostMax = (string) ini_get('post_max_size');
$postMaxBytes = parseIniBytes($rawPostMax);
$minPostBytes = 20 * 1024 * 1024;
$postOk = ($postMaxBytes === 0) || ($postMaxBytes !== null && $postMaxBytes >= $minPostBytes);

$checks[] = [
    'name' => 'PHP post_max_size',
    'category' => 'php-ini',
    'status' => $postOk ? 'PASS' : 'WARN',
    'value' => $rawPostMax !== '' ? $rawPostMax : '(unset)',
    'required' => '>=20M',
    'remediation' => $postOk ? '' : "Set post_max_size = 50M (minimum 20M) in {$iniLabel}.",
];

// 6. php.ini: upload_max_filesize (unlike post_max_size, 0 means 0 bytes allowed, not unlimited)
$rawUploadMax = (string) ini_get('upload_max_filesize');
$uploadMaxBytes = parseIniBytes($rawUploadMax);
$minUploadBytes = 20 * 1024 * 1024;
$uploadOk = ($uploadMaxBytes !== null && $uploadMaxBytes >= $minUploadBytes);

$checks[] = [
    'name' => 'PHP upload_max_filesize',
    'category' => 'php-ini',
    'status' => $uploadOk ? 'PASS' : 'WARN',
    'value' => $rawUploadMax !== '' ? $rawUploadMax : '(unset)',
    'required' => '>=20M',
    'remediation' => $uploadOk ? '' : "Set upload_max_filesize = 50M (minimum 20M) in {$iniLabel}.",
];

// 7. php.ini: date.timezone (explicitly set and valid IANA identifier)
$rawTimezone = trim((string) ini_get('date.timezone'));
$validIdentifiers = DateTimeZone::listIdentifiers();
if ($rawTimezone === '') {
    $tzStatus = 'WARN';
    $tzValue = sprintf('(unset; effective=%s)', date_default_timezone_get());
    $tzRemediation = "Explicitly set date.timezone = UTC in {$iniLabel}.";
} elseif (in_array($rawTimezone, $validIdentifiers, true)) {
    $tzStatus = 'PASS';
    $tzValue = $rawTimezone;
    $tzRemediation = '';
} else {
    $tzStatus = 'FAIL';
    $tzValue = $rawTimezone;
    $tzRemediation = "Invalid IANA timezone '{$rawTimezone}'. Set date.timezone = UTC in {$iniLabel}.";
}

$checks[] = [
    'name' => 'PHP date.timezone',
    'category' => 'php-ini',
    'status' => $tzStatus,
    'value' => $tzValue,
    'required' => 'Explicit valid IANA timezone (e.g. UTC)',
    'remediation' => $tzRemediation,
];

// 8. Optional Live DB connectivity, version, charset, and timezone check
$dbInfo = null;
if ($checkLiveDb) {
    if (!extension_loaded('pdo_mysql')) {
        $checks[] = [
            'name' => 'Live Database Connection',
            'category' => 'database',
            'status' => 'FAIL',
            'value' => 'pdo_mysql not loaded',
            'required' => 'MariaDB >=10.6.0 or MySQL >=8.0.0',
            'remediation' => "Enable extension=pdo_mysql in {$iniLabel}.",
        ];
    } else {
        $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $dbHost, $dbPort);
        try {
            $pdo = new PDO($dsn, $dbUser, $dbPassword, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 5,
            ]);

            $stmt = $pdo->query(
                'SELECT VERSION() AS ver, @@time_zone AS tz, @@system_time_zone AS sys_tz, ' .
                '@@character_set_server AS cs, @@collation_server AS col'
            );
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $verRaw = (string) ($row['ver'] ?? '');
            $tz = (string) ($row['tz'] ?? '');
            $sysTz = (string) ($row['sys_tz'] ?? '');
            $cs = (string) ($row['cs'] ?? '');
            $col = (string) ($row['col'] ?? '');

            $isMariaDb = stripos($verRaw, 'mariadb') !== false;
            $verNum = preg_match('/^([0-9]+\.[0-9]+(?:\.[0-9]+)?)/', $verRaw, $vm) ? $vm[1] : '0.0.0';
            $minVer = $isMariaDb ? '10.6.0' : '8.0.0';
            $engine = $isMariaDb ? 'MariaDB' : 'MySQL';
            $verOk = version_compare($verNum, $minVer, '>=');

            $dbInfo = [
                'engine' => $engine,
                'version' => $verRaw,
                'numericVersion' => $verNum,
                'timeZone' => $tz,
                'systemTimeZone' => $sysTz,
                'characterSetServer' => $cs,
                'collationServer' => $col,
            ];

            $checks[] = [
                'name' => 'Live Database Version',
                'category' => 'database',
                'status' => $verOk ? 'PASS' : 'FAIL',
                'value' => "{$engine} {$verRaw}",
                'required' => 'MariaDB >=10.6.0 or MySQL >=8.0.0',
                'remediation' => $verOk
                    ? ''
                    : "Upgrade {$engine} to >= {$minVer} (expected MariaDB 10.6+ in D:\\learn-data\\tools\\mariadb).",
            ];

            $csOk = stripos($cs, 'utf8mb4') === 0;
            $checks[] = [
                'name' => 'Live Database Charset & Timezone',
                'category' => 'database',
                'status' => $csOk ? 'PASS' : 'WARN',
                'value' => "charset={$cs}, collation={$col}, tz={$tz} (sys={$sysTz})",
                'required' => 'utf8mb4',
                'remediation' => $csOk
                    ? ''
                    : 'Start MariaDB with --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci (handled automatically by Start-QaMariaDb).',
            ];
        } catch (Throwable $e) {
            $checks[] = [
                'name' => 'Live Database Connection',
                'category' => 'database',
                'status' => 'FAIL',
                'value' => sprintf('%s:%d (%s)', $dbHost, $dbPort, $e->getMessage()),
                'required' => 'Reachable MariaDB/MySQL server',
                'remediation' => sprintf(
                    'Ensure MariaDB is listening on %s:%d with user "%s", or omit -CheckLiveDb and let scripts/qa/run-regression.ps1 manage an isolated instance.',
                    $dbHost,
                    $dbPort,
                    $dbUser
                ),
            ];
        }
    }
}

$hasFail = false;
foreach ($checks as $c) {
    if ($c['status'] === 'FAIL') {
        $hasFail = true;
        break;
    }
}

$payload = [
    'ok' => !$hasFail,
    'phpVersion' => PHP_VERSION,
    'phpBinary' => PHP_BINARY,
    'phpIniPath' => is_string($phpIniPath) && $phpIniPath !== '' ? $phpIniPath : null,
    'sapi' => PHP_SAPI,
    'database' => $dbInfo,
    'checks' => $checks,
];

echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit($hasFail ? 1 : 0);
