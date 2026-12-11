<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from CLI.\n");
    exit(1);
}

$repoRoot = dirname(__DIR__, 2);
chdir($repoRoot);
set_include_path($repoRoot);

require_once $repoRoot . '/bootstrap.php';
require_once $repoRoot . '/install/core/Installer.php';

$requiredEnv = static function (string $name): string {
    $val = getenv($name);
    if ($val === false || $val === '') {
        throw new RuntimeException("Required environment variable '{$name}' is not set.");
    }
    return $val;
};

try {
    $dbHost = getenv('ESPO_DB_HOST') ?: '127.0.0.1';
    $dbPort = getenv('ESPO_DB_PORT') ?: '3306';
    if (!ctype_digit($dbPort)) {
        throw new RuntimeException("Invalid ESPO_DB_PORT '{$dbPort}'.");
    }
    $dbPortInt = (int) $dbPort;
    if ($dbPortInt === 3307) {
        throw new RuntimeException('Port 3307 is reserved for crm-qa. crm-core must use its own MariaDB port (default 3306).');
    }
    if ($dbPortInt < 1024 || $dbPortInt > 65535) {
        throw new RuntimeException("Invalid ESPO_DB_PORT {$dbPortInt}. Expected a non-privileged port between 1024 and 65535.");
    }
    $dbName = $requiredEnv('ESPO_DB_NAME');
    $dbUser = $requiredEnv('ESPO_DB_USER');
    $dbPassword = $requiredEnv('ESPO_DB_PASSWORD');
    $adminUser = getenv('ESPO_ADMIN_USER') ?: 'admin';
    $adminPassword = $requiredEnv('ESPO_ADMIN_PASSWORD');
    $siteUrl = getenv('ESPO_SITE_URL') ?: 'http://127.0.0.1:8080';

    $packageJsonPath = $repoRoot . '/package.json';
    $packageData = json_decode((string) file_get_contents($packageJsonPath), true, 512, JSON_THROW_ON_ERROR);
    $version = is_string($packageData['version'] ?? null) ? $packageData['version'] : '10.1.4';

    $dbParams = [
        'platform' => 'Mysql',
        'host' => $dbHost,
        'port' => $dbPort,
        'dbname' => $dbName,
        'user' => $dbUser,
        'password' => $dbPassword,
        'charset' => 'utf8mb4',
    ];

    $installer = new Installer();

    if ($installer->isInstalled()) {
        fwrite(STDOUT, "[Install] EspoCRM is already marked as installed.\n");
        exit(0);
    }

    fwrite(STDOUT, "[Install] Checking database connection ({$dbUser}@{$dbHost}:{$dbPort}/{$dbName})...\n");
    $installer->checkDatabaseConnection($dbParams, false);

    fwrite(STDOUT, "[Install] Writing configuration (version {$version}, siteUrl {$siteUrl})...\n");
    $saved = $installer->saveData([
        'database' => $dbParams,
        'language' => 'en_US',
        'siteUrl' => $siteUrl,
        'theme' => 'Espo',
    ]);
    if (!$saved) {
        throw new RuntimeException('Installer::saveData() returned false.');
    }
    $installer->saveConfig(['version' => $version]);

    // Reload installer so the Application container binds to the saved database configuration.
    $installer = new Installer();

    fwrite(STDOUT, "[Install] Building database schema and metadata...\n");
    $installer->rebuild();

    fwrite(STDOUT, "[Install] Creating admin user '{$adminUser}'...\n");
    if (!$installer->createUser($adminUser, $adminPassword)) {
        throw new RuntimeException("Failed to create admin user '{$adminUser}'.");
    }

    fwrite(STDOUT, "[Install] Saving default preferences...\n");
    $installer->savePreferences([
        'dateFormat' => 'MM/DD/YYYY',
        'timeFormat' => 'hh:mm a',
        'timeZone' => 'UTC',
        'weekStart' => 0,
        'defaultCurrency' => 'USD',
        'thousandSeparator' => ',',
        'decimalMark' => '.',
        'language' => 'en_US',
    ]);

    fwrite(STDOUT, "[Install] Populating initial records and finalizing installation...\n");
    $installer->setSuccess();

    if (!$installer->isInstalled()) {
        throw new RuntimeException('Installation finished but Installer::isInstalled() is still false.');
    }

    fwrite(STDOUT, "[Install] EspoCRM {$version} installed successfully into '{$dbName}'.\n");
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '[Install] ERROR: ' . $e->getMessage() . "\n");
    if ($e->getPrevious()) {
        fwrite(STDERR, '[Install] CAUSED BY: ' . $e->getPrevious()->getMessage() . "\n");
    }
    exit(1);
}
