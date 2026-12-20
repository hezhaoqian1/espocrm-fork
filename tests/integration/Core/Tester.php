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

namespace tests\integration\Core;

use Composer\Autoload\ClassLoader;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Schema\SchemaException;
use Espo\Core\Authentication\Authentication;
use Espo\Core\Authentication\AuthenticationData;
use Espo\Core\Application;
use Espo\Core\Binding\Binder;
use Espo\Core\Binding\BindingProcessor;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Exceptions\ServiceUnavailable;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\DatabaseParamsFactory;
use Espo\Core\Portal\Application as PortalApplication;
use Espo\Core\Api\RequestWrapper;
use Espo\Core\Api\ResponseWrapper;
use Espo\Core\ApplicationRunners\Rebuild;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Database\Dbal\ConnectionFactoryFactory;
use Espo\Core\Utils\Database\Helper as DatabaseHelper;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\PasswordHash;
use Espo\Entities\PortalRole;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\PDO\PDOProvider;
use Installer;
use PDO;
use Psr\Http\Message\ServerRequestInterface as Psr7Request;
use ReflectionProperty;
use RuntimeException;
use Slim\Psr7\Factory\RequestFactory;
use Slim\Psr7\Response;

class Tester
{
    private const INSTALL_STATE_FILE = '.qa-install-state.json';

    private string $configPath = 'tests/integration/config.php';
    private bool $hasExplicitConfigPath = false;
    private string $envConfigPath = 'tests/integration/config-env.php';

    private string $buildPath = 'build';
    private string $installPath = 'build/test';
    private string $testDataPath = 'tests/integration/testData';
    private string $packageJsonPath = 'package.json';

    private ?Application $application = null;
    private ?DataLoader $dataLoader = null;
    private array $params;

    private ?string $userName = null;
    private ?string $password = null;

    private ?string $portalId = null;
    private ?string $authenticationMethod = null;
    private string $defaultUserPassword = '1';

    private ?RequestWrapper $request = null;
    private bool $entityManagerBorrowed = false;
    private ?BindingProcessor $lastCustomBinding = null;

    public function __construct(array $params)
    {
        $this->installPath = $this->resolveInstallPath();
        $this->configPath = $this->resolveConfigPath();
        $this->params = $this->normalizeParams($params);
    }

    private function resolveInstallPath(): string
    {
        $envPath = getenv('TEST_INSTALL_PATH');

        if ($envPath === false || $envPath === '') {
            return $this->installPath;
        }

        $trimmed = trim($envPath);

        if ($trimmed === '') {
            throw new RuntimeException('Invalid TEST_INSTALL_PATH: path must not be empty.');
        }

        if (preg_match('/[\s\x00-\x1F"\'\`$;|&<>!*?:%]/', $trimmed) === 1) {
            throw new RuntimeException("Invalid TEST_INSTALL_PATH '$envPath': contains disallowed characters.");
        }

        $normalized = rtrim(str_replace('\\', '/', $trimmed), '/');

        if (
            $normalized === '' ||
            str_starts_with($normalized, '/') ||
            preg_match('/^[A-Za-z]:/', $normalized) === 1
        ) {
            throw new RuntimeException("Invalid TEST_INSTALL_PATH '$envPath': must be a relative path.");
        }

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException("Invalid TEST_INSTALL_PATH '$envPath': unsafe path segment.");
            }
        }

        if (!str_starts_with($normalized, 'build/')) {
            throw new RuntimeException("Invalid TEST_INSTALL_PATH '$envPath': must be located under 'build/'.");
        }

        return $normalized;
    }

    private function resolveConfigPath(): string
    {
        $envPath = getenv('TEST_CONFIG_PATH');

        if ($envPath === false || $envPath === '') {
            $this->hasExplicitConfigPath = false;

            return $this->configPath;
        }

        $trimmed = trim($envPath);

        if ($trimmed === '') {
            throw new RuntimeException('Invalid TEST_CONFIG_PATH: path must not be empty.');
        }

        if (preg_match('/[\x00-\x1F*?]/', $trimmed) === 1) {
            throw new RuntimeException("Invalid TEST_CONFIG_PATH '$envPath': contains disallowed characters.");
        }

        $normalized = str_replace('\\', '/', $trimmed);

        if (preg_match('/^[A-Za-z]:(?!\/)/', $normalized) === 1) {
            throw new RuntimeException("Invalid TEST_CONFIG_PATH '$envPath': drive-relative paths are not allowed.");
        }

        if (str_ends_with($normalized, '/')) {
            throw new RuntimeException("Invalid TEST_CONFIG_PATH '$envPath': must be a file path.");
        }

        $pathForSegmentCheck = preg_replace('/^(?:[A-Za-z]:\/|\/+)/', '', $normalized) ?? $normalized;

        if ($pathForSegmentCheck === '' || str_contains($pathForSegmentCheck, ':')) {
            throw new RuntimeException("Invalid TEST_CONFIG_PATH '$envPath': invalid path format.");
        }

        $segments = explode('/', $pathForSegmentCheck);

        foreach ($segments as $segment) {
            if ($segment === '..') {
                throw new RuntimeException("Invalid TEST_CONFIG_PATH '$envPath': '..' segments are not allowed.");
            }
        }

        $leaf = end($segments);

        if ($leaf === '' || $leaf === '.') {
            throw new RuntimeException("Invalid TEST_CONFIG_PATH '$envPath': must be a file path.");
        }

        $this->hasExplicitConfigPath = true;

        return $normalized;
    }

    private function isCleanSnapshotDisabled(): bool
    {
        $raw = getenv('TEST_DISABLE_CLEAN_SNAPSHOT');

        if ($raw === false) {
            return false;
        }

        return in_array(strtolower(trim($raw)), ['1', 'true', 'yes', 'on'], true);
    }

    private function shouldInheritRepoConfigSiteUrl(): bool
    {
        if ($this->hasExplicitConfigPath) {
            return false;
        }

        $envDbName = getenv('TEST_DATABASE_NAME');

        return $envDbName === false || trim($envDbName) === '';
    }

    private function normalizeParams(array $params): array
    {
        $namespaceToRemove = 'tests\\integration\\Espo';

        $classPath = preg_replace(
            '/^' . preg_quote($namespaceToRemove) . '\\\\(.+)Test$/',
            '${1}',
            $params['className']
        );

        $params['testDataPath'] = realpath($this->testDataPath);

        if (isset($params['dataFile'])) {
            $params['dataFile'] = realpath($this->testDataPath) . '/' . $params['dataFile'];

            $dataFile = $params['dataFile'];

            if (!file_exists($dataFile)) {
                throw new RuntimeException("File '$dataFile' not found.");
            }
        } else {
            $params['dataFile'] = realpath($this->testDataPath) . '/' . str_replace('\\', '/', $classPath) . '.php';
        }

        if (isset($params['pathToFiles'])) {
            $params['pathToFiles'] = realpath($this->testDataPath) . '/' . $params['pathToFiles'];

            $pathToFiles = $params['pathToFiles'];

            if (!file_exists($pathToFiles)) {
                throw new RuntimeException("File '$pathToFiles' not found.");
            }
        } else {
            $params['pathToFiles'] = realpath($this->testDataPath) . '/' . str_replace('\\', '/', $classPath);
        }

        return $params;
    }

    private function getParam(string $name): mixed
    {
        if (isset($this->params[$name])) {
            return $this->params[$name];
        }

        return null;
    }

    public function setParam(string $name, mixed $value): void
    {
        $this->params[$name] = $value;
    }

    protected function getTestConfigData(): array
    {
        $this->changeDirToBase();

        if (file_exists($this->configPath)) {
            $data = include($this->configPath);
        } elseif ($this->hasExplicitConfigPath) {
            throw new RuntimeException("Explicit TEST_CONFIG_PATH `{$this->configPath}` not found.");
        } elseif (getenv('TEST_DATABASE_NAME')) {
            $data = include($this->envConfigPath);
        } else {
            throw new RuntimeException("Config `$this->configPath` not found. Create the config file.");
        }

        $packageData = json_decode(file_get_contents($this->packageJsonPath));

        $version = $packageData->version;

        $data['version'] = $version;

        return $data;
    }

    private function getInstallStatePath(): string
    {
        $cleanInstall = rtrim($this->installPath, "/\\");
        $isAbsolute = $cleanInstall !== '' && (
            $cleanInstall[0] === '/' ||
            $cleanInstall[0] === '\\' ||
            (DIRECTORY_SEPARATOR === '\\' && strlen($cleanInstall) >= 2 && $cleanInstall[1] === ':')
        );

        if (!$isAbsolute) {
            $cwd = getcwd();

            if ($cwd !== false) {
                $suffix = DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanInstall);
                $matchesSuffix = str_ends_with($cwd, $suffix) ||
                    (DIRECTORY_SEPARATOR === '\\' && str_ends_with(strtolower($cwd), strtolower($suffix)));

                if ($matchesSuffix && strlen($cwd) > strlen($suffix)) {
                    return self::INSTALL_STATE_FILE;
                }
            }
        }

        return $cleanInstall . '/' . self::INSTALL_STATE_FILE;
    }

    /**
     * @return ?array{lastModifiedTime: int, lastBuildToken: string}
     */
    private function readInstallState(): ?array
    {
        $statePath = $this->getInstallStatePath();
        clearstatcache(true, $statePath);

        if (!is_file($statePath)) {
            return null;
        }

        $raw = @file_get_contents($statePath);

        if ($raw === false || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (!is_array($decoded)) {
            return null;
        }

        $lastModifiedTime = $decoded['lastModifiedTime'] ?? null;
        $lastBuildToken = $decoded['lastBuildToken'] ?? null;

        if (!is_int($lastModifiedTime) || !is_string($lastBuildToken) || $lastBuildToken === '') {
            return null;
        }

        return [
            'lastModifiedTime' => $lastModifiedTime,
            'lastBuildToken' => $lastBuildToken,
        ];
    }

    private function clearInstallState(): void
    {
        $statePath = $this->getInstallStatePath();
        clearstatcache(true, $statePath);

        if (!is_file($statePath)) {
            return;
        }

        if (!@unlink($statePath)) {
            clearstatcache(true, $statePath);

            if (is_file($statePath)) {
                throw new RuntimeException("Failed to remove install state file '$statePath'.");
            }
        }

        clearstatcache(true, $statePath);
    }

    private function writeInstallState(int $lastModifiedTime, string $lastBuildToken): void
    {
        $statePath = $this->getInstallStatePath();
        $payload = json_encode(
            [
                'lastModifiedTime' => $lastModifiedTime,
                'lastBuildToken' => $lastBuildToken,
            ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        );

        if ($payload === false) {
            throw new RuntimeException("Failed to encode install state for '$this->installPath'.");
        }

        $payload .= "\n";
        $pid = getmypid();
        $tmpPath = $statePath . '.tmp.' . ($pid === false ? '0' : (string) $pid) . '.' . bin2hex(random_bytes(4));

        if (@file_put_contents($tmpPath, $payload, LOCK_EX) === false) {
            @unlink($tmpPath);

            throw new RuntimeException("Failed to write temporary install state file '$tmpPath'.");
        }

        if (!@rename($tmpPath, $statePath)) {
            @unlink($statePath);

            if (!@rename($tmpPath, $statePath)) {
                @unlink($tmpPath);

                if (@file_put_contents($statePath, $payload, LOCK_EX) === false) {
                    throw new RuntimeException("Failed to persist install state file '$statePath'.");
                }
            }
        }

        clearstatcache(true, $statePath);
    }

    public function auth(
        ?string $userName,
        ?string $password = null,
        ?string $portalId = null,
        ?string $authenticationMethod = null,
        ?RequestWrapper $request = null,
    ): void {

        $this->userName = $userName;
        $this->password = $password;
        $this->portalId = $portalId;
        $this->authenticationMethod = $authenticationMethod;
        $this->request = $request;
    }

    public function isEntityManagerBorrowed(): bool
    {
        return $this->entityManagerBorrowed;
    }

    public function getLastCustomBinding(): ?BindingProcessor
    {
        return $this->lastCustomBinding;
    }

    public function getApplication(
        bool $reload = false,
        bool $clearCache = true,
        ?string $portalId = null,
        ?BindingProcessor $binding = null,
        bool $reuse = false,
        bool $noUser = false,
    ): Application {

        if ($this->application && !$reload) {
            return $this->application;
        }

        $portalId ??= $this->portalId ?? null;

        // When `$reuse && !$noUser`, never reuse `'entityManager'` across containers because its
        // RepositoryFactory and HookManager remain pinned to the previous Container's ApplicationState/User.
        // Instead, share the underlying PDO + TransactionManager + Locker via PDOProvider callback so the
        // outer BaseTestCase transaction and nested savepoints remain intact.
        // When `$reuse && $noUser`, preserve `'entityManager'` reuse for unmodified upstream tests (e.g.,
        // OAuthServer AuthorizationServerTest / ExpirationTest) that save entities before a `'user'` service
        // exists, and mark `$entityManagerBorrowed = true` so BaseTestCase::authenticate() un-borrows it.
        $keepEntityManager = $reuse && $this->application !== null && $noUser;
        $prevPdo = null;
        $prevTransactionManager = null;
        $prevLocker = null;
        $effectiveBinding = $binding;

        if ($reuse && $this->application && !$keepEntityManager) {
            $prevEm = $this->application->getContainer()->getByClass(EntityManager::class);
            $prevPdo = $prevEm->getPDO();
            $prevTransactionManager = $prevEm->getTransactionManager();
            $prevLocker = $prevEm->getLocker();

            $sharedPdoProvider = new class ($prevPdo) implements PDOProvider {
                public function __construct(private PDO $pdo) {}

                public function get(): PDO
                {
                    return $this->pdo;
                }
            };

            $effectiveBinding = new class ($sharedPdoProvider, $binding) implements BindingProcessor {
                public function __construct(
                    private PDOProvider $pdoProvider,
                    private ?BindingProcessor $inner,
                ) {}

                public function process(Binder $binder): void
                {
                    $binder->bindCallback(PDOProvider::class, fn (): PDOProvider => $this->pdoProvider);

                    $this->inner?->process($binder);
                }
            };
        }

        $applicationParams = new Application\ApplicationParams(
            noErrorHandler: true,
            binding: $effectiveBinding,
            services: $this->prepareServices($reuse, $keepEntityManager),
        );

        if ($clearCache) {
            $this->clearCache();
        }

        if ($portalId) {
            try {
                $this->application = new PortalApplication($portalId, $applicationParams);
            } catch (Forbidden|NotFound $e) {
                throw new RuntimeException(previous: $e);
            }
        } else {
            $this->application = new Application($applicationParams);
        }

        $this->entityManagerBorrowed = $keepEntityManager;
        $this->lastCustomBinding = $binding;

        if ($prevTransactionManager !== null && $prevPdo !== null) {
            $newEm = $this->application->getContainer()->getByClass(EntityManager::class);

            if ($newEm->getPDO() === $prevPdo) {
                $tmProperty = new ReflectionProperty(EntityManager::class, 'transactionManager');
                $tmProperty->setValue($newEm, $prevTransactionManager);

                if ($prevLocker !== null) {
                    $lockerProperty = new ReflectionProperty(EntityManager::class, 'locker');
                    $lockerProperty->setValue($newEm, $prevLocker);
                }
            }
        }

        if (!$noUser) {
            if (isset($this->userName) || $this->authenticationMethod) {
                $this->login();
            } else {
                $this->application->setupSystemUser();
            }

            $this->application
                ->getContainer()
                ->getByClass(EntityManager::class)
                ->getMetadata()
                ->updateData();
        }

        return $this->application;
    }

    private function getDataLoader(): DataLoader
    {
        if (!isset($this->dataLoader)) {
            $this->dataLoader = new DataLoader($this->getApplication());
        }

        return $this->dataLoader;
    }

    private function changeDirToBase(): void
    {
        $cwd = getcwd();

        if ($cwd === false) {
            return;
        }

        $suffix = DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $this->installPath);

        $matchesSuffix = str_ends_with($cwd, $suffix) ||
            (DIRECTORY_SEPARATOR === '\\' && str_ends_with(strtolower($cwd), strtolower($suffix)));

        $baseDir = ($matchesSuffix && strlen($cwd) > strlen($suffix))
            ? substr($cwd, 0, -strlen($suffix))
            : $cwd;

        if (DIRECTORY_SEPARATOR === '\\' && preg_match('/^[A-Za-z]:$/', $baseDir) === 1) {
            $baseDir .= DIRECTORY_SEPARATOR;
        }

        chdir($baseDir);
        set_include_path($baseDir);
    }

    public function terminate(): void
    {
        $this->changeDirToBase();

        if ($this->getParam('fullReset')) {
            $this->clearInstallState();
            Registry::$isCleanAndReady = false;
            Registry::$cleanSnapshot = null;
        }
    }

    /**
     * @throws Error
     */
    public function install(): void
    {
        $fileManager = new FileManager();

        $configData = $this->getTestConfigData();

        $latestEspoDir = Utils::getLatestBuiltPath($this->buildPath);

        if (empty($latestEspoDir)) {
            throw new RuntimeException("Espo build is not found. Run `grunt test`.");
        }

        if ($this->shouldInheritRepoConfigSiteUrl() && !isset($configData['siteUrl']) && file_exists('data/config.php')) {
            $mainConfigData = include('data/config.php');

            if (isset($mainConfigData['siteUrl'])) {
                $configData['siteUrl'] = $mainConfigData['siteUrl'] . '/' . $this->installPath;
            }
        }

        if (isset($configData['siteUrl'])) {
            $this->params['siteUrl'] = $configData['siteUrl'];
        }

        $snapshotKey = $this->buildCleanSnapshotKey($latestEspoDir, $configData);
        $cleanSnapshotDisabled = $this->isCleanSnapshotDisabled();
        if ($cleanSnapshotDisabled) {
            Registry::$isCleanAndReady = false;
            Registry::$cleanSnapshot = null;
        }

        if (
            !$cleanSnapshotDisabled &&
            Registry::$isCleanAndReady &&
            !$this->getParam('fullReset') &&
            Registry::$cleanSnapshot !== null &&
            Registry::$cleanSnapshot['key'] === $snapshotKey &&
            file_exists($this->installPath . '/bootstrap.php')
        ) {
            if ($this->restoreCleanSnapshot($fileManager, Registry::$cleanSnapshot['files'])) {
                Utils::fixUndefinedVariables();

                chdir($this->installPath);
                set_include_path($this->installPath);

                if (!Registry::$isNamespaceConfigured) {
                    $this->configureNamespace();
                }

                return;
            }

            // Snapshot restoration failed (e.g. transient Windows lock) — fall back to full install.
        }

        // Unconditionally clear clean-snapshot flags whenever falling through to a full install
        // (e.g., fullReset=true, snapshot-key mismatch, missing bootstrap.php, or snapshot restore failure)
        // so prepareDatabase() never skips DROP TABLE based on stale Registry::$isCleanAndReady.
        Registry::$isCleanAndReady = false;
        Registry::$cleanSnapshot = null;

        if (!file_exists($this->installPath)) {
            $fileManager->mkdir($this->installPath);
        }

        if (!is_writable($this->installPath)) {
            throw new RuntimeException("Dir '$this->installPath' is not writable. Check permissions.");
        }

        $this->reset($fileManager, $latestEspoDir);

        Utils::fixUndefinedVariables();

        chdir($this->installPath);
        set_include_path($this->installPath);

        if (!file_exists('bootstrap.php')) {
            throw new RuntimeException("Could not read bootstrap.php.");
        }

        require_once('install/core/Installer.php');

        $applicationParams = new Application\ApplicationParams(noErrorHandler: true);

        $installer = new Installer($applicationParams);

        $installer->saveData(array_merge($configData, [
            'language' => 'en_US'
        ]));

        $installer->saveConfig($configData);

        $app = new Application($applicationParams);

        try {
            $this->createDatabaseIfDoesNotExist($app);
            $this->prepareDatabase($app);
        } catch (Exception $e) {
            throw new RuntimeException("DBAL error.", previous: $e);
        }

        $installer = new Installer($applicationParams); // reload installer to have all config data
        $installer->rebuild();
        $installer->setSuccess();

        if ($cleanSnapshotDisabled) {
            Registry::$isCleanAndReady = false;
            Registry::$cleanSnapshot = null;
        } else {
            Registry::$isCleanAndReady = true;
            $capturedFiles = $this->captureCleanSnapshotFiles();
            Registry::$cleanSnapshot = $capturedFiles !== null
                ? [
                    'key' => $snapshotKey,
                    'files' => $capturedFiles,
                ]
                : null;
        }

        if (!Registry::$isNamespaceConfigured) {
            $this->configureNamespace();
        }
    }

    private function computeBuildFreshnessToken(string $latestEspoDir): string
    {
        $appPath = $latestEspoDir . '/application';
        $metaPath = $latestEspoDir . '/.qa-build-meta.json';

        clearstatcache(true, $appPath);
        clearstatcache(true, $metaPath);

        $appMtime = file_exists($appPath) ? (string) filemtime($appPath) : '0';
        $metaHash = is_file($metaPath) ? (string) (@hash_file('sha256', $metaPath) ?: 'unreadable') : 'none';

        return $appMtime . '|' . $metaHash;
    }

    /**
     * @param array<string, mixed> $configData
     */
    private function buildCleanSnapshotKey(string $latestEspoDir, array $configData): string
    {
        $buildToken = $this->computeBuildFreshnessToken($latestEspoDir);

        $normalizedConfig = $configData;
        unset($normalizedConfig['lastModifiedTime'], $normalizedConfig['lastBuildToken']);
        ksort($normalizedConfig);

        return hash('sha256', $this->installPath . '|' . $latestEspoDir . '|' . $buildToken . '|' . json_encode($normalizedConfig));
    }

    /**
     * Captures clean post-install config/marker files (called while CWD is $this->installPath).
     * Returns null if any required file cannot be read so incomplete snapshots are never cached.
     *
     * @return ?array<string, string>
     */
    private function captureCleanSnapshotFiles(): ?array
    {
        $files = [];

        $candidates = [
            'install/config.php',
        ];

        if (is_dir('data')) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator('data', \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );

            foreach ($iterator as $fileInfo) {
                if (!$fileInfo->isFile()) {
                    continue;
                }

                $relPath = str_replace('\\', '/', $fileInfo->getPathname());

                if (str_starts_with($relPath, 'data/cache/') || str_starts_with($relPath, 'data/logs/')) {
                    continue;
                }

                $candidates[] = $relPath;
            }
        }

        foreach (array_unique($candidates) as $relPath) {
            if (!is_file($relPath)) {
                return null;
            }

            $contents = file_get_contents($relPath);

            if ($contents === false) {
                return null;
            }

            $files[$relPath] = $contents;
        }

        if (!isset($files['data/config.php'], $files['install/config.php'])) {
            return null;
        }

        return $files;
    }

    /**
     * Force-invalidate OPcache for specific PHP files (both logical and realpath keys)
     * plus any OPcache-cached scripts living under `$this->installPath`, then flush stat caches.
     *
     * @param string[] $explicitPaths
     */
    private function invalidateInstallOpcache(array $explicitPaths = []): void
    {
        $canInvalidate = function_exists('opcache_invalidate');

        if ($canInvalidate) {
            $seen = [];

            $invalidateOne = static function (string $path) use (&$seen): void {
                if ($path === '' || !str_ends_with(strtolower($path), '.php')) {
                    return;
                }

                $normKey = DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;

                if (!isset($seen[$normKey])) {
                    $seen[$normKey] = true;
                    @opcache_invalidate($path, true);
                }

                $realPath = @realpath($path);

                if (is_string($realPath) && $realPath !== '' && $realPath !== $path) {
                    $realKey = DIRECTORY_SEPARATOR === '\\' ? strtolower($realPath) : $realPath;

                    if (!isset($seen[$realKey])) {
                        $seen[$realKey] = true;
                        @opcache_invalidate($realPath, true);
                    }
                }
            };

            foreach ($explicitPaths as $p) {
                $invalidateOne($p);
            }

            $installReal = @realpath($this->installPath);

            if (is_string($installReal) && $installReal !== '' && function_exists('opcache_get_status')) {
                $status = @opcache_get_status(true);

                if (is_array($status) && isset($status['scripts']) && is_array($status['scripts'])) {
                    $prefix = rtrim($installReal, "\\/") . DIRECTORY_SEPARATOR;
                    $prefixCmp = DIRECTORY_SEPARATOR === '\\' ? strtolower($prefix) : $prefix;

                    foreach (array_keys($status['scripts']) as $scriptPath) {
                        if (!is_string($scriptPath)) {
                            continue;
                        }

                        $scriptCmp = DIRECTORY_SEPARATOR === '\\'
                            ? strtolower(str_replace('/', '\\', $scriptPath))
                            : $scriptPath;

                        if (str_starts_with($scriptCmp, $prefixCmp)) {
                            $invalidateOne($scriptPath);
                        }
                    }
                }
            }
        }

        clearstatcache(true);
    }

    /**
     * Restore a cached clean install state into the test install directory.
     *
     * @param array<string, string> $files
     */
    private function restoreCleanSnapshot(FileManager $fileManager, array $files): bool
    {
        try {
            $cleaned = $fileManager->removeInDir($this->installPath . '/data') &&
                $fileManager->removeInDir($this->installPath . '/custom/Espo/Custom') &&
                $fileManager->removeInDir($this->installPath . '/client/custom');

            $installConfigPath = $this->installPath . '/install/config.php';

            if (file_exists($installConfigPath)) {
                $cleaned = $cleaned && $fileManager->unlink($installConfigPath);
            }

            if (!$cleaned) {
                return false;
            }

            $writtenPhpPaths = [];

            foreach ($files as $relPath => $contents) {
                $targetPath = $this->installPath . '/' . $relPath;

                if (!$fileManager->putContents($targetPath, $contents)) {
                    return false;
                }

                if (str_ends_with($targetPath, '.php')) {
                    $writtenPhpPaths[] = $targetPath;
                }
            }

            $this->invalidateInstallOpcache($writtenPhpPaths);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    // PDO can't be instantiated as dbname is set but database does not exist.

    /**
     * @throws Exception
     */
    private function createDatabaseIfDoesNotExist(Application $app): void
    {
        $injectableFactory = $app->getContainer()->getByClass(InjectableFactory::class);

        $databaseHelper = $injectableFactory->create(DatabaseHelper::class);
        $databaseParamsFactory = $injectableFactory->create(DatabaseParamsFactory::class);
        $connectionFactoryFactory = $injectableFactory->create(ConnectionFactoryFactory::class);

        $params = $databaseParamsFactory->create();

        $dbname = $params->getName();

        if (!$dbname) {
            throw new RuntimeException('No "dbname" in database config.');
        }

        //$params = $params->withName(null);

        $pdo = $databaseHelper->createPDO($params);

        $connection = $connectionFactoryFactory
            ->create($params->getPlatform(), $pdo)
            ->create($params);

        $schemaManager = $connection->createSchemaManager();

        foreach ($schemaManager->introspectDatabaseNames() as $databaseName) {
            if ($dbname === $databaseName->getIdentifier()->getValue()) {
                return;
            }
        }

        $platform = $connection->getDatabasePlatform();

        $schemaManager->createDatabase($platform->quoteSingleIdentifier($dbname));
    }

    /**
     * @throws SchemaException
     * @throws Exception
     */
    private function prepareDatabase(Application $app): void
    {
        if (
            Registry::$isCleanAndReady &&
            !$this->isCleanSnapshotDisabled() &&
            !$this->getParam('fullReset')
        ) {
            return;
        }

        $databaseHelper = $app->getContainer()
            ->getByClass(InjectableFactory::class)
            ->create(DatabaseHelper::class);

        $schemaManager = $databaseHelper->getDbalConnection()->createSchemaManager();
        $platform = $databaseHelper->getDbalConnection()->getDatabasePlatform();

        $pdo = $databaseHelper->getPDO();

        $tables = $schemaManager->introspectTables();

        foreach ($tables as $table) {
            $tableQuoted = $table->getObjectName()->toSQL($platform);

            $sql = $platform->getDropTableSQL($tableQuoted);

            $pdo->query($sql);
        }
    }

    private function shouldSkipFullReset(int $modifiedTime, string $buildToken): bool
    {
        if ($this->getParam('fullReset')) {
            return false;
        }

        $bootstrapPath = $this->installPath . '/bootstrap.php';
        $appDirPath = $this->installPath . '/application';
        clearstatcache(true, $bootstrapPath);
        clearstatcache(true, $appDirPath);

        if (!is_file($bootstrapPath) || !is_dir($appDirPath)) {
            return false;
        }

        $state = $this->readInstallState();

        return $state !== null
            && $state['lastModifiedTime'] === $modifiedTime
            && $state['lastBuildToken'] === $buildToken;
    }

    private function reset(FileManager $fileManager, string $latestEspoDir): void
    {
        $this->changeDirToBase();

        $fullReset = true;
        $rawModifiedTime = null;
        $buildToken = null;

        $latestAppDir = $latestEspoDir . '/application';
        clearstatcache(true, $latestAppDir);

        if (file_exists($latestAppDir)) {
            $buildToken = $this->computeBuildFreshnessToken($latestEspoDir);
            $mtime = filemtime($latestAppDir);

            if ($mtime !== false) {
                $rawModifiedTime = $mtime;

                if ($this->shouldSkipFullReset($rawModifiedTime, $buildToken)) {
                    $fullReset = false;
                }
            }
        }

        $defaultConfigPaths = [
            $this->installPath . '/data/config.php',
            $this->installPath . '/data/config-internal.php',
            $this->installPath . '/install/config.php',
        ];

        if ($fullReset) {
            $this->clearInstallState();
            $this->invalidateInstallOpcache($defaultConfigPaths);

            $copySucceeded = false;

            if ($this->mirrorWithWindowsRobocopy($latestEspoDir, $this->installPath)) {
                $copySucceeded = true;
            } elseif (DIRECTORY_SEPARATOR !== '\\' && $this->isShellEnabled()) {
                $rmOutput = [];
                $rmExitCode = 0;
                exec('rm -rf ' . escapeshellarg($this->installPath), $rmOutput, $rmExitCode);

                $cpOutput = [];
                $cpExitCode = 0;

                if ($rmExitCode === 0) {
                    exec(
                        'cp -r ' . escapeshellarg($latestEspoDir) . ' ' . escapeshellarg($this->installPath),
                        $cpOutput,
                        $cpExitCode
                    );
                }

                $copySucceeded = $rmExitCode === 0 && $cpExitCode === 0;
            } else {
                $removed = $fileManager->removeInDir($this->installPath);
                $copySucceeded = $removed && $fileManager->copy($latestEspoDir, $this->installPath, true);
            }

            if (!$copySucceeded) {
                throw new RuntimeException(
                    "Failed to reset install directory '$this->installPath' from '$latestEspoDir'."
                );
            }

            $bootstrapPath = $this->installPath . '/bootstrap.php';
            $appDirPath = $this->installPath . '/application';
            $this->invalidateInstallOpcache($defaultConfigPaths);

            if (
                $rawModifiedTime !== null &&
                $buildToken !== null &&
                is_file($bootstrapPath) &&
                is_dir($appDirPath)
            ) {
                $this->writeInstallState($rawModifiedTime, $buildToken);
            }

            return;
        }

        $this->invalidateInstallOpcache($defaultConfigPaths);

        $dirsToClean = [
            $this->installPath . '/data',
            $this->installPath . '/custom/Espo/Custom',
            $this->installPath . '/client/custom',
        ];

        foreach ($dirsToClean as $dirPath) {
            clearstatcache(true, $dirPath);

            if (is_dir($dirPath) && !$fileManager->removeInDir($dirPath)) {
                $this->clearInstallState();

                throw new RuntimeException(
                    "Failed to clean directory '$dirPath' during incremental reset of '$this->installPath'."
                );
            }
        }

        $installConfigPath = $this->installPath . '/install/config.php';
        clearstatcache(true, $installConfigPath);

        if (is_file($installConfigPath) && !$fileManager->unlink($installConfigPath)) {
            $this->clearInstallState();

            throw new RuntimeException(
                "Failed to remove '$installConfigPath' during incremental reset of '$this->installPath'."
            );
        }

        $this->invalidateInstallOpcache($defaultConfigPaths);
    }

    public function hasDataToLoad(): bool
    {
        return (!empty($this->params['pathToFiles']) && file_exists($this->params['pathToFiles'])) ||
            (!empty($this->params['dataFile']) && file_exists($this->params['dataFile'])) ||
            !empty($this->params['initData']);
    }

    public function loadData(): void
    {
        $applyChanges = false;
        $dataLoader = null;

        try {
            if (!empty($this->params['pathToFiles']) && file_exists($this->params['pathToFiles'])) {
                Registry::$isCleanAndReady = false;
                $this->clearInstallState();
                $dataLoader = $this->getDataLoader();
                $dataLoader->loadFiles($this->params['pathToFiles']);

                $this->getApplication(true)->run(Rebuild::class);
            }

            if (!empty($this->params['dataFile']) && file_exists($this->params['dataFile'])) {
                Registry::$isCleanAndReady = false;
                $dataLoader = $this->getDataLoader();
                $dataLoader->loadData($this->params['dataFile']);

                $applyChanges = true;
            }

            if (!empty($this->params['initData'])) {
                Registry::$isCleanAndReady = false;
                $dataLoader = $this->getDataLoader();
                $dataLoader->setData($this->params['initData']);

                $applyChanges = true;
            }
        } finally {
            if ($dataLoader !== null) {
                $shouldClearInstallState = !is_callable([$dataLoader, 'hasLoadedFiles'])
                    || $dataLoader->hasLoadedFiles();

                if ($shouldClearInstallState) {
                    $this->clearInstallState();
                }
            }
        }

        if ($applyChanges) {
            $this->getApplication(true)->run(Rebuild::class);
        }
    }

    public function clearCache(): void
    {
        $this->clearVars();

        (new FileManager())->removeInDir('data/cache');
    }

    private function clearVars(): void
    {
        $this->dataLoader = null;
        $this->application = null;
        $this->entityManagerBorrowed = false;
        $this->lastCustomBinding = null;
    }

    /**
     * Create a user with roles.
     *
     * @param string|array<string, mixed> $userData If string, then it's a userName with the default password.
     */
    public function createUser($userData, ?array $roleData = null, bool $isPortal = false): User
    {
        if (!is_array($userData)) {
            $userData = [
                'userName' => $userData,
                'lastName' => $userData,
            ];
        }

        if (!empty($roleData)) {
            if (!isset($roleData['name'])) {
                $roleData['name'] = $userData['userName'] . 'Role';
            }

            $role = $this->createRole($roleData, $isPortal);

            $fieldName = $isPortal ? 'portalRolesIds' : 'rolesIds';

            if (!isset($userData[$fieldName])) {
                $userData[$fieldName] = [];
            }

            $userData[$fieldName][] = $role->getId();
        }

        $application = $this->getApplication();

        $entityManager = $application->getContainer()->getByClass(EntityManager::class);
        $config = $application->getContainer()->getByClass(Config::class);

        if (!isset($userData['password'])) {
            $userData['password'] = $this->defaultUserPassword;
        }

        $passwordHash = new PasswordHash($config);

        $userData['password'] = $passwordHash->hash($userData['password']);

        if ($isPortal) {
            $userData['type'] = 'portal';
        }

        $user = $entityManager->getNewEntity(User::ENTITY_TYPE);
        $user->setMultiple($userData);

        $entityManager->saveEntity($user);

        return $user;
    }

    private function createRole(array $roleData, bool $isPortal = false): Entity
    {
        $entityType = $isPortal ? PortalRole::ENTITY_TYPE : Role::ENTITY_TYPE;

        if (isset($roleData['data']) && is_array($roleData['data'])) {
            $roleData['data'] = json_encode($roleData['data']);
        }

        if (isset($roleData['fieldData']) && is_array($roleData['fieldData'])) {
            $roleData['fieldData'] = json_encode($roleData['fieldData']);
        }

        $application = $this->getApplication();
        $entityManager = $application->getContainer()->getByClass(EntityManager::class);

        $role = $entityManager->getNewEntity($entityType);
        $role->set($roleData);
        $entityManager->saveEntity($role);

        return $role;
    }

    public function normalizePath($path): string
    {
        return $this->getParam('testDataPath') . '/' . $path;
    }

    private function mirrorWithWindowsRobocopy(string $sourceDir, string $destDir): bool
    {
        if (DIRECTORY_SEPARATOR !== '\\' || !function_exists('proc_open')) {
            return false;
        }

        $srcWin = str_replace('/', '\\', $sourceDir);
        $dstWin = str_replace('/', '\\', $destDir);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', 'NUL', 'w'],
            2 => ['file', 'NUL', 'w'],
        ];

        $cmd = [
            'robocopy.exe',
            $srcWin,
            $dstWin,
            '/MIR',
            '/MT:8',
            '/NFL',
            '/NDL',
            '/NJH',
            '/NJS',
            '/NP',
            '/R:2',
            '/W:1',
        ];

        $proc = @proc_open($cmd, $descriptors, $pipes);

        if (!is_resource($proc)) {
            return false;
        }

        fclose($pipes[0]);

        $exitCode = proc_close($proc);

        return $exitCode >= 0 && $exitCode < 8;
    }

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

    public function login(): void
    {
        $this->password ??= $this->defaultUserPassword;

        $authenticationData = AuthenticationData::create()
            ->withUsername($this->userName)
            ->withPassword($this->password)
            ->withMethod($this->authenticationMethod);

        $auth = $this->application
            ->getInjectableFactory()
            ->createWith(Authentication::class, ['allowAnyAccess' => false]);

        /** @var Psr7Request $requestWrapped */
        $requestWrapped = (new RequestFactory())->createRequest('POST', '');

        $request = $this->request ?? new RequestWrapper($requestWrapped);

        $response = new ResponseWrapper(new Response());

        try {
            $auth->login($authenticationData, $request, $response);
        } catch (ServiceUnavailable|Forbidden $e) {
            throw new RuntimeException(previous: $e);
        }
    }

    /**
     * @return array<string, object>
     */
    private function prepareServices(bool $reuse, bool $keepEntityManager = false): array
    {
        $services = [];

        if ($reuse && $this->application) {
            $serviceList = [
                'ormMetadataData',
                'metadata',
            ];

            if ($keepEntityManager) {
                $this->application
                    ->getContainer()
                    ->getByClass(EntityManager::class)
                    ->getMetadata()
                    ->updateData();

                array_unshift($serviceList, 'entityManager', 'ormDefs');
            }

            foreach ($serviceList as $service) {
                $instance = $this->application->getContainer()->get($service);

                $services[$service] = $instance;
            }
        }

        return $services;
    }

    /**
     * Called after cwd if set to the install-path.
     */
    private function configureNamespace(): void
    {
        $classLoader = new ClassLoader();

        $classLoader->setPsr4("Espo\\Custom\\", "custom/Espo/Custom");
        $classLoader->register();

        Registry::$isNamespaceConfigured = true;
    }
}
