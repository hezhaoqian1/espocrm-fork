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

use Espo\Core\Application;
use Espo\Core\Application\ApplicationParams;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Config;
use Espo\Entities\User;

/**
 * Standalone CLI helper for EspoCRM QA fresh-install verification.
 * Uses EspoCRM's real Installer lifecycle (saveData -> saveConfig -> rebuild -> createUser -> setSuccess).
 */

$startedAt = hrtime(true);
if (function_exists('ini_set')) {
    @ini_set('display_errors', '0');
}

$options = getopt('', [
    'target-dir:',
    'db-host:',
    'db-port:',
    'db-name:',
    'db-user:',
    'db-password:',
    'db-platform:',
    'site-url:',
    'admin-user:',
    'admin-password:',
    'timezone:',
    'language:',
]);

$knownLongOpts = [
    'target-dir',
    'db-host',
    'db-port',
    'db-name',
    'db-user',
    'db-password',
    'db-platform',
    'site-url',
    'admin-user',
    'admin-password',
    'timezone',
    'language',
];

$rawArgv = is_array($argv ?? null) ? $argv : [];
$duplicateOptName = null;
$cliArgError = null;
$seenOptCounts = [];
$passwordLongOpts = ['db-password', 'admin-password'];
$isAnyLongOptionToken = static function (string $tok): bool {
    return str_starts_with($tok, '--');
};
$isKnownLongOptToken = static function (string $tok) use ($knownLongOpts): bool {
    if ($tok === '--') {
        return true;
    }
    if (!str_starts_with($tok, '--')) {
        return false;
    }
    $eqPos = strpos($tok, '=');
    $tokName = $eqPos !== false ? substr($tok, 2, $eqPos - 2) : substr($tok, 2);

    return in_array($tokName, $knownLongOpts, true);
};
for ($ai = 1, $argc = count($rawArgv); $ai < $argc; $ai++) {
    $arg = (string) $rawArgv[$ai];
    if ($arg === '--') {
        if (($ai + 1) < $argc && $cliArgError === null) {
            $posArg = (string) $rawArgv[$ai + 1];
            $cliArgError = "Unexpected positional argument '{$posArg}' is not allowed.";
        }
        break;
    }
    if (!str_starts_with($arg, '-')) {
        if ($cliArgError === null) {
            $cliArgError = "Unexpected positional argument '{$arg}' is not allowed.";
        }
        continue;
    }
    if (!str_starts_with($arg, '--') || $arg === '-') {
        if ($cliArgError === null) {
            $cliArgError = "Unknown option '{$arg}' is not allowed.";
        }
        continue;
    }
    $eqPos = strpos($arg, '=');
    $optName = $eqPos !== false ? substr($arg, 2, $eqPos - 2) : substr($arg, 2);
    if (in_array($optName, $knownLongOpts, true)) {
        $seenOptCounts[$optName] = ($seenOptCounts[$optName] ?? 0) + 1;
        if ($seenOptCounts[$optName] > 1 && $duplicateOptName === null) {
            $duplicateOptName = $optName;
        }
        if ($eqPos === false) {
            if (($ai + 1) >= $argc) {
                if ($cliArgError === null) {
                    $cliArgError = "Missing value for --{$optName} option.";
                }
            } elseif (
                in_array($optName, $passwordLongOpts, true)
                    ? $isKnownLongOptToken((string) $rawArgv[$ai + 1])
                    : $isAnyLongOptionToken((string) $rawArgv[$ai + 1])
            ) {
                if ($cliArgError === null) {
                    $cliArgError = "Missing value for --{$optName} option.";
                }
            } else {
                $ai++;
            }
        }
    } elseif ($cliArgError === null) {
        $cliArgError = "Unknown option '{$arg}' is not allowed.";
    }
}
if ($duplicateOptName === null && is_array($options)) {
    foreach ($options as $optKey => $optVal) {
        if (is_array($optVal)) {
            $duplicateOptName = (string) $optKey;
            break;
        }
    }
}

$hasExplicitEmptyOpt = static function (string $key, bool $treatWhitespaceAsEmpty = false) use ($rawArgv, $knownLongOpts, $passwordLongOpts, $isAnyLongOptionToken, $isKnownLongOptToken): bool {
    $count = count($rawArgv);
    for ($i = 1; $i < $count; $i++) {
        $arg = (string) $rawArgv[$i];
        if ($arg === '--') {
            break;
        }
        if (!str_starts_with($arg, '--')) {
            continue;
        }
        $eqPos = strpos($arg, '=');
        $optName = $eqPos !== false ? substr($arg, 2, $eqPos - 2) : substr($arg, 2);
        if ($optName === $key) {
            if ($eqPos !== false) {
                $val = substr($arg, $eqPos + 1);
                if ($val === '' || ($treatWhitespaceAsEmpty && trim($val) === '')) {
                    return true;
                }
            } elseif (isset($rawArgv[$i + 1])) {
                $val = (string) $rawArgv[$i + 1];
                $nextIsFlag = in_array($optName, $passwordLongOpts, true)
                    ? $isKnownLongOptToken($val)
                    : $isAnyLongOptionToken($val);
                if ($nextIsFlag) {
                    continue;
                }
                if ($val === '' || ($treatWhitespaceAsEmpty && trim($val) === '')) {
                    return true;
                }
                if (in_array($optName, $knownLongOpts, true)) {
                    $i++;
                }
            }
            continue;
        }
        if (
            $eqPos === false
            && in_array($optName, $knownLongOpts, true)
            && isset($rawArgv[$i + 1])
            && !(
                in_array($optName, $passwordLongOpts, true)
                    ? $isKnownLongOptToken((string) $rawArgv[$i + 1])
                    : $isAnyLongOptionToken((string) $rawArgv[$i + 1])
            )
        ) {
            $i++;
        }
    }

    return false;
};

$getOpt = static function (string $key, string $default = '') use ($options): string {
    if (isset($options[$key]) && is_string($options[$key]) && $options[$key] !== '') {
        return $options[$key];
    }

    return $default;
};

$targetDir = $getOpt('target-dir');
$dbHost = $getOpt('db-host', '127.0.0.1');
$dbPort = $getOpt('db-port', '3307');
$dbName = $getOpt('db-name', 'espocrm_qa_install');
$dbUser = $getOpt('db-user', 'root');
$dbPlatform = $getOpt('db-platform', 'Mysql');
$siteUrl = $getOpt('site-url', 'http://127.0.0.1:8081');
$adminUser = $getOpt('admin-user', 'admin');
$timeZone = $getOpt('timezone', 'UTC');
$language = $getOpt('language', 'en_US');

$dbPassword = '';
if (isset($options['db-password']) && is_string($options['db-password'])) {
    $dbPassword = $options['db-password'];
} elseif ($hasExplicitEmptyOpt('db-password')) {
    // PHP getopt() with ':' omits an explicit '--db-password=' empty value; honor it over env fallback.
    $dbPassword = '';
} elseif (getenv('ESPO_QA_DB_PASSWORD') !== false) {
    $dbPassword = (string) getenv('ESPO_QA_DB_PASSWORD');
}

$explicitEmptyAdminPassword = $hasExplicitEmptyOpt('admin-password', true);
$explicitEmptyDbPort = $hasExplicitEmptyOpt('db-port', true);
$explicitEmptyTimeZone = $hasExplicitEmptyOpt('timezone', true);
$explicitEmptyNonEmptyOpt = null;
foreach (['db-host', 'db-name', 'db-user', 'db-platform', 'site-url', 'admin-user', 'language'] as $nonEmptyOptName) {
    if ($hasExplicitEmptyOpt($nonEmptyOptName, true)) {
        $explicitEmptyNonEmptyOpt = $nonEmptyOptName;
        break;
    }
}

$adminPassword = 'QaAdmin123!';
$invalidEnvAdminPassword = false;
if (isset($options['admin-password']) && is_string($options['admin-password']) && $options['admin-password'] !== '') {
    $adminPassword = $options['admin-password'];
} elseif (!$explicitEmptyAdminPassword) {
    $envAdminPass = getenv('ESPO_QA_ADMIN_PASSWORD');
    if ($envAdminPass !== false) {
        if (trim($envAdminPass) === '') {
            $invalidEnvAdminPassword = true;
        } else {
            $adminPassword = $envAdminPass;
        }
    }
}

$jsonEmitted = false;
$emitJsonAndExit = static function (array $payload, int $exitCode) use ($startedAt, &$jsonEmitted): never {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $payload['elapsedMs'] = (int) round((hrtime(true) - $startedAt) / 1_000_000);
    $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($encoded)) {
        $exitCode = 1;
        $encoded = json_encode([
            'installed' => false,
            'error' => 'Failed to encode install-app.php JSON payload.',
            'elapsedMs' => $payload['elapsedMs'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    $jsonEmitted = true;
    echo (is_string($encoded) ? $encoded : '{"installed":false,"error":"JSON encoding failure"}') . PHP_EOL;
    exit($exitCode);
};

register_shutdown_function(static function () use ($startedAt, &$jsonEmitted): void {
    if ($jsonEmitted) {
        return;
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $lastErr = error_get_last();
    $errMsg = is_array($lastErr)
        ? sprintf(
            'Fatal shutdown error (%d): %s (%s:%d)',
            $lastErr['type'],
            $lastErr['message'],
            $lastErr['file'],
            $lastErr['line']
        )
        : 'install-app.php terminated unexpectedly before emitting JSON.';
    $payload = [
        'installed' => false,
        'version' => null,
        'adminUserId' => null,
        'error' => $errMsg,
        'elapsedMs' => (int) round((hrtime(true) - $startedAt) / 1_000_000),
    ];
    $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $jsonEmitted = true;
    echo (is_string($encoded) ? $encoded : '{"installed":false,"error":"Fatal shutdown error"}') . PHP_EOL;
});

try {
    if ($cliArgError !== null) {
        throw new InvalidArgumentException($cliArgError);
    }

    if ($duplicateOptName !== null) {
        throw new InvalidArgumentException("Duplicate --{$duplicateOptName} option is not allowed.");
    }

    if (trim($targetDir) === '') {
        throw new InvalidArgumentException('Missing required --target-dir=<path> argument.');
    }

    if ($explicitEmptyDbPort) {
        throw new InvalidArgumentException('Invalid --db-port value: must not be empty (expected integer between 1 and 65535).');
    }
    if (!ctype_digit($dbPort) || (int) $dbPort < 1 || (int) $dbPort > 65535) {
        throw new InvalidArgumentException("Invalid --db-port value '{$dbPort}': must be an integer between 1 and 65535.");
    }

    if ($explicitEmptyTimeZone) {
        throw new InvalidArgumentException('Invalid --timezone value: must not be empty.');
    }
    try {
        new DateTimeZone($timeZone);
    } catch (Throwable $tzErr) {
        throw new InvalidArgumentException("Invalid --timezone value '{$timeZone}': {$tzErr->getMessage()}", 0, $tzErr);
    }

    if ($explicitEmptyAdminPassword) {
        throw new InvalidArgumentException('Invalid --admin-password value: explicit empty password is not allowed.');
    }
    if ($invalidEnvAdminPassword) {
        throw new InvalidArgumentException('Invalid ESPO_QA_ADMIN_PASSWORD value: empty or whitespace-only password is not allowed.');
    }

    if ($explicitEmptyNonEmptyOpt !== null) {
        throw new InvalidArgumentException("Invalid --{$explicitEmptyNonEmptyOpt} value: must not be empty.");
    }
    if (preg_match('/\A[A-Za-z0-9_]+\z/', $dbName) !== 1) {
        throw new InvalidArgumentException("Invalid --db-name value '{$dbName}': only [A-Za-z0-9_] characters are allowed.");
    }
    $dbHostValid = false;
    if (str_starts_with($dbHost, '[')) {
        if (str_ends_with($dbHost, ']') && strlen($dbHost) >= 4) {
            $innerV6 = substr($dbHost, 1, -1);
            $dbHostValid = preg_match('/\A[0-9A-Fa-f:.]+\z/', $innerV6) === 1
                && filter_var($innerV6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }
    } elseif (str_contains($dbHost, ':')) {
        $dbHostValid = preg_match('/\A[0-9A-Fa-f:.]+\z/', $dbHost) === 1
            && filter_var($dbHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    } elseif (strlen($dbHost) <= 253) {
        if (preg_match('/\A[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?)*\z/', $dbHost) === 1) {
            $dbHostValid = preg_match('/(?:\A|\.)[0-9]+\z/', $dbHost) === 1
                ? filter_var($dbHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
                : true;
        }
    }
    if (!$dbHostValid) {
        throw new InvalidArgumentException("Invalid --db-host value '{$dbHost}': must be a valid RFC 1123 hostname, IPv4, or IPv6 address (without port).");
    }

    if (!in_array($dbPlatform, ['Mysql', 'Postgresql'], true)) {
        throw new InvalidArgumentException("Invalid --db-platform value '{$dbPlatform}': must be 'Mysql' or 'Postgresql'.");
    }

    $parsedSiteUrl = preg_match('/[\x00-\x1F\x7F\s]/', $siteUrl) === 1 ? false : parse_url($siteUrl);
    $siteScheme = is_array($parsedSiteUrl) && isset($parsedSiteUrl['scheme']) ? strtolower((string) $parsedSiteUrl['scheme']) : '';
    $siteHost = is_array($parsedSiteUrl) && isset($parsedSiteUrl['host']) ? (string) $parsedSiteUrl['host'] : '';
    if (
        !is_array($parsedSiteUrl)
        || !in_array($siteScheme, ['http', 'https'], true)
        || $siteHost === ''
        || filter_var($siteUrl, FILTER_VALIDATE_URL) === false
    ) {
        throw new InvalidArgumentException("Invalid --site-url value '{$siteUrl}': must be a valid absolute http:// or https:// URL without whitespace or control characters.");
    }

    if (preg_match('/[\x00-\x20\x7F:]/', $adminUser) === 1) {
        throw new InvalidArgumentException("Invalid --admin-user value '{$adminUser}': must not contain whitespace, control characters, or ':'.");
    }

    if (preg_match('/\A[A-Za-z0-9_-]+\z/', $language) !== 1) {
        throw new InvalidArgumentException("Invalid --language value '{$language}': must match [A-Za-z0-9_-]+ without whitespace or control characters.");
    }

    $realTargetDir = realpath($targetDir);
    if ($realTargetDir === false || !is_dir($realTargetDir)) {
        throw new RuntimeException("Target directory does not exist: {$targetDir}");
    }

    $bootstrapPath = $realTargetDir . DIRECTORY_SEPARATOR . 'bootstrap.php';
    $installerPath = $realTargetDir . DIRECTORY_SEPARATOR . 'install' . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'Installer.php';

    if (!is_file($bootstrapPath)) {
        throw new RuntimeException("bootstrap.php not found in target directory: {$realTargetDir}");
    }
    if (!is_file($installerPath)) {
        throw new RuntimeException("install/core/Installer.php not found in target directory: {$realTargetDir}");
    }

    // Mirror tests/integration/Core/Utils::fixUndefinedVariables() for CLI invocation.
    foreach (['REQUEST_METHOD', 'REMOTE_ADDR', 'SERVER_NAME', 'SERVER_PORT', 'REQUEST_URI', 'HTTPS'] as $serverKey) {
        if (!array_key_exists($serverKey, $_SERVER)) {
            $_SERVER[$serverKey] = '';
        }
    }

    ob_start();

    chdir($realTargetDir);
    set_include_path($realTargetDir);

    require_once $bootstrapPath;
    require_once $installerPath;

    $applicationParams = new ApplicationParams(noErrorHandler: true);

    $databaseParams = [
        'platform' => $dbPlatform,
        'host' => $dbHost,
        'port' => $dbPort,
        'charset' => 'utf8mb4',
        'dbname' => $dbName,
        'user' => $dbUser,
        'password' => $dbPassword,
    ];

    $installConfigFile = $realTargetDir . DIRECTORY_SEPARATOR . 'install' . DIRECTORY_SEPARATOR . 'config.php';
    $installConfigData = is_file($installConfigFile) ? (include $installConfigFile) : null;
    $alreadyInstalled = (is_array($installConfigData) && !empty($installConfigData['isInstalled']))
        || (class_exists(Application::class) && (new Application($applicationParams))->isInstalled());
    if ($alreadyInstalled) {
        throw new RuntimeException("Target directory is already installed: {$realTargetDir}");
    }

    $installer = new Installer($applicationParams);

    if ($installer->isInstalled()) {
        throw new RuntimeException("Target directory is already installed: {$realTargetDir}");
    }

    /**
     * Validate Installer::getSystemRequirementList() output strictly (fail closed on
     * non-array, empty list, malformed entries, or non-true `acceptable`).
     *
     * @param mixed $requirements
     * @return list<string>
     */
    $evaluateSystemRequirements = static function (mixed $requirements, string $category): array {
        if (!is_array($requirements) || $requirements === []) {
            throw new RuntimeException(
                "Installer::getSystemRequirementList('{$category}') returned empty or invalid {$category} system requirements."
            );
        }

        $unmet = [];
        foreach ($requirements as $reqName => $reqInfo) {
            if (!is_array($reqInfo) || ($reqInfo['acceptable'] ?? false) !== true) {
                $actual = is_array($reqInfo) && isset($reqInfo['actual']) && is_scalar($reqInfo['actual'])
                    ? (string) $reqInfo['actual']
                    : 'unacceptable';
                $unmet[] = "{$reqName} ({$actual})";
            }
        }

        return $unmet;
    };

    $phpRequirements = $installer->getSystemRequirementList('php', true, ['databaseParams' => $databaseParams]);
    $unmetPhpRequirements = $evaluateSystemRequirements($phpRequirements, 'php');
    if ($unmetPhpRequirements !== []) {
        throw new RuntimeException('Unmet required PHP system requirements: ' . implode(', ', $unmetPhpRequirements));
    }

    // Verify DB connectivity (and create schema if absent).
    $installer->checkDatabaseConnection($databaseParams, true);

    $dbRequirements = $installer->getSystemRequirementList('database', true, ['databaseParams' => $databaseParams]);
    $unmetDbRequirements = $evaluateSystemRequirements($dbRequirements, 'database');
    if ($unmetDbRequirements !== []) {
        throw new RuntimeException('Unmet required database system requirements: ' . implode(', ', $unmetDbRequirements));
    }

    $saveDataOk = $installer->saveData([
        'database' => $databaseParams,
        'language' => $language,
        'siteUrl' => $siteUrl,
        'theme' => 'Espo',
    ]);
    if (!$saveDataOk) {
        throw new RuntimeException('Installer::saveData() returned false.');
    }

    $saveConfigOk = $installer->saveConfig([
        'timeZone' => $timeZone,
        'language' => $language,
        'siteUrl' => $siteUrl,
    ]);
    if (!$saveConfigOk) {
        throw new RuntimeException('Installer::saveConfig() returned false.');
    }

    // Reload Installer so its Application container reads newly written database config.
    $installer = new Installer($applicationParams);
    $installer->rebuild();

    $userCreated = $installer->createUser($adminUser, $adminPassword);
    if (!$userCreated) {
        throw new RuntimeException("Installer::createUser('{$adminUser}') returned false.");
    }

    $installer->setSuccess();

    // Verify final installed state from a fresh Application instance.
    $app = new Application($applicationParams);
    $isInstalled = $app->isInstalled();
    if (!$isInstalled) {
        throw new RuntimeException('Application::isInstalled() returned false after Installer::setSuccess().');
    }

    /** @var Config $config */
    $config = $app->getContainer()->getByClass(Config::class);
    $version = trim((string) ($config->get('version') ?? ''));
    if ($version === '' || $version === '@@version') {
        throw new RuntimeException("Installed EspoCRM reported invalid version '{$version}'.");
    }

    /** @var EntityManager $entityManager */
    $entityManager = $app->getContainer()->getByClass(EntityManager::class);
    $userEntity = $entityManager
        ->getRDBRepositoryByClass(User::class)
        ->where(['userName' => $adminUser])
        ->findOne();

    $adminUserId = $userEntity?->getId();
    if (!$userEntity instanceof User || !is_string($adminUserId) || $adminUserId === '') {
        throw new RuntimeException("Admin user '{$adminUser}' could not be loaded after installation.");
    }
    if (!$userEntity->isAdmin() || !$userEntity->get('isActive')) {
        throw new RuntimeException("Installed admin user '{$adminUser}' is not an active administrator.");
    }

    $emitJsonAndExit([
        'installed' => true,
        'version' => $version,
        'adminUserId' => $adminUserId,
        'adminUser' => $adminUser,
        'siteUrl' => $siteUrl,
        'database' => $dbName,
        'targetDir' => $realTargetDir,
    ], 0);
} catch (Throwable $e) {
    fwrite(STDERR, sprintf("[install-app.php] %s: %s (%s:%d)\n", get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));

    $emitJsonAndExit([
        'installed' => false,
        'version' => null,
        'adminUserId' => null,
        'error' => $e->getMessage(),
        'exception' => get_class($e),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ], 1);
}
