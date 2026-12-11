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

namespace tests\unit\Espo\Core\Utils\Config;

use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Core\Utils\Config\ConfigWriterFileManager;
use Espo\Core\Utils\Config\ConfigWriterHelper;
use Espo\Core\Utils\Config\InternalConfigHelper;
use PHPUnit\Framework\TestCase;

class ConfigWriterTest extends TestCase
{
    private $fileManager;
    private $config;
    private $helper;
    private $internalConfigHelper;
    private $configWriter;

    private $configPath;
    private $internalConfigPath;
    private $stateConfigPath;

    protected function setUp(): void
    {
        $this->fileManager = $this->createMock(ConfigWriterFileManager::class);
        $this->config = $this->createMock(Config::class);
        $this->helper = $this->createMock(ConfigWriterHelper::class);
        $this->internalConfigHelper = $this->createMock(InternalConfigHelper::class);

        $this->configWriter = new ConfigWriter(
            $this->config,
            $this->fileManager,
            $this->helper,
            $this->internalConfigHelper
        );

        $this->configPath = 'somePath';
        $this->internalConfigPath = 'internalSomePath';
        $this->stateConfigPath = 'stateSomePath';

        $this->config
            ->expects($this->any())
            ->method('getConfigPath')
            ->willReturn($this->configPath);

        $this->config
            ->expects($this->any())
            ->method('getInternalConfigPath')
            ->willReturn($this->internalConfigPath);

        $this->config
            ->expects($this->any())
            ->method('getStateConfigPath')
            ->willReturn($this->stateConfigPath);
    }

    public function testSave1(): void
    {
        $this->configWriter->set('k1', 'v1');

        $this->configWriter->setMultiple([
            'k2' => 'v2',
            'k3' => 'v3',
        ]);

        $this->configWriter->remove('k4');

        $previousData = [
            'k3' => 'e3',
            'k4' => 'e4',
            'microtime' => 0.0,
            'cacheTimestamp' => 0,
        ];

        $newData = [
            'k1' => 'v1',
            'k2' => 'v2',
            'k3' => 'v3',
            'microtime' => 1.0,
            'cacheTimestamp' => 1,
        ];

        $this->helper
            ->expects($this->once())
            ->method('generateMicrotime')
            ->willReturn(1.0);

        $this->helper
            ->expects($this->once())
            ->method('generateCacheTimestamp')
            ->willReturn(1);

        $this->config
            ->expects($this->once())
            ->method('update');

        $this->fileManager
            ->expects($this->any())
            ->method('isFile')
            ->willReturnMap([
                [$this->configPath, true],
                [$this->internalConfigPath, false],
                [$this->stateConfigPath, false],
            ]);

        $this->fileManager
            ->expects($this->once())
            ->method('putPhpContents')
            ->with($this->configPath, $newData);

        $this->fileManager
            ->expects($this->exactly(2))
            ->method('getPhpContents')
            ->willReturnMap([
                [$this->configPath, $previousData],
                [$this->configPath, $previousData],
            ]);

        $this->configWriter->save();
    }

    public function testSave2(): void
    {
        $this->configWriter->set('k1', 'v1');
        $this->configWriter->set('k2', 'v2');

        $this->internalConfigHelper
            ->expects($this->any())
            ->method('isParamForInternalConfig')
            ->willReturnMap(
                [
                    ['k1', false],
                    ['k2', true],
                    ['cacheTimestamp', false],
                ]
            );

        $this->internalConfigHelper
            ->expects($this->any())
            ->method('isParamForStateConfig')
            ->willReturnMap(
                [
                    ['k1', false],
                    ['k2', false],
                    ['cacheTimestamp', true],
                ]
            );

        $this->helper
            ->expects($this->exactly(3))
            ->method('generateMicrotime')
            ->willReturn(1.0);

        $this->helper
            ->expects($this->once())
            ->method('generateCacheTimestamp')
            ->willReturn(1);

        $this->fileManager
            ->expects(self::any())
            ->method('isFile')
            ->willReturnMap([
                [$this->configPath, true],
                [$this->internalConfigPath, true],
                [$this->stateConfigPath, true],
            ]);

        $this->fileManager
            ->expects($this->exactly(6))
            ->method('getPhpContents')
            ->willReturnMap([
                [$this->configPath, []],
                [$this->internalConfigPath, []],
                [$this->stateConfigPath, []],
            ]);

        $this->fileManager
            ->expects(self::any())
            ->method('putPhpContents')
            ->willReturnMap([
                [
                    $this->internalConfigPath,
                    ['k2' => 'v2', 'microtimeInternal' => 1.0]
                ],
                [
                    $this->configPath,
                    ['k1' => 'v1', 'microtime' => 1.0]
                ],
                [
                    $this->stateConfigPath,
                    ['cacheTimestamp' => 1, 'microtimeState' => 1.0]
                ],
            ]);

        $this->configWriter->save();
    }

    public function testSave3(): void
    {
        $this->configWriter->set('k1', 'v1');
        $this->configWriter->set('k2', 'v2');

        $this->internalConfigHelper
            ->expects($this->any())
            ->method('isParamForInternalConfig')
            ->willReturnMap(
                [
                    ['k1', false],
                    ['k2', true],
                    ['cacheTimestamp', false],
                ]
            );

        $this->internalConfigHelper
            ->expects($this->any())
            ->method('isParamForStateConfig')
            ->willReturnMap(
                [
                    ['k1', false],
                    ['k2', false],
                    ['cacheTimestamp', true],
                ]
            );

        $this->helper
            ->expects($this->exactly(3))
            ->method('generateMicrotime')
            ->willReturn(1.0);

        $this->helper
            ->expects($this->once())
            ->method('generateCacheTimestamp')
            ->willReturn(1);

        $this->fileManager
            ->expects(self::any())
            ->method('isFile')
            ->willReturnMap([
                [$this->configPath, true],
                [$this->internalConfigPath, true],
                [$this->stateConfigPath, true],
            ]);

        $this->fileManager
            ->expects($this->exactly(6))
            ->method('getPhpContents')
            ->willReturnMap([
                [$this->configPath, []],
                [$this->internalConfigPath, []],
                [$this->stateConfigPath, []],
            ]);

        $this->fileManager
            ->expects(self::any())
            ->method('putPhpContents')
            ->willReturnMap([
                [
                    $this->internalConfigPath,
                    ['k2' => 'v2', 'microtimeInternal' => 1.0]
                ],
                [
                    $this->configPath,
                    ['k1' => 'v1', 'microtime' => 1.0]
                ],
                [
                    $this->stateConfigPath,
                    ['cacheTimestamp' => 1, 'microtimeState' => 1.0]
                ],
            ]);

        $this->configWriter->save();
    }

    public function testsRemove1(): void
    {
        $this->configWriter->remove('k1');

        $this->internalConfigHelper
            ->expects($this->any())
            ->method('isParamForInternalConfig')
            ->willReturnMap(
                [
                    ['k1', false],
                    ['cacheTimestamp', false],
                ]
            );

        $this->internalConfigHelper
            ->expects($this->any())
            ->method('isParamForStateConfig')
            ->willReturnMap(
                [
                    ['k1', false],
                    ['cacheTimestamp', false],
                ]
            );

        $this->helper
            ->expects($this->once())
            ->method('generateCacheTimestamp')
            ->willReturn(1);

        $this->fileManager
            ->expects(self::any())
            ->method('isFile')
            ->willReturnMap([
                [$this->configPath, true],
                [$this->internalConfigPath, true],
                [$this->stateConfigPath, true],
            ]);

        $this->fileManager
            ->expects(self::any())
            ->method('isFile')
            ->willReturnMap([
                [$this->configPath, true],
                [$this->internalConfigPath, true],
                [$this->stateConfigPath, true],
            ]);

        $this->fileManager
            ->expects($this->exactly(4))
            ->method('getPhpContents')
            ->willReturnMap([
                [$this->configPath, ['k1' => 'v1', 'k2' => 'v2']],
                [$this->internalConfigPath, []],
                [$this->stateConfigPath, []],
            ]);

        $this->fileManager
            ->expects($this->exactly(1))
            ->method('putPhpContents')
            ->willReturnMap([
                [
                    $this->configPath,
                    ['k2' => 'v2', 'microtime' => 1.0]
                ],
            ]);

        $this->configWriter->save();
    }

    public function testSaveAndConfigUpdateInvalidateOpcacheAgainstCrossProcessStaleRead(): void
    {
        $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'espo-opcache-test-' . bin2hex(random_bytes(6));
        mkdir($tempDir, 0777, true);

        try {
            $scriptPath = $tempDir . DIRECTORY_SEPARATOR . 'probe.php';
            $repoRoot = realpath(__DIR__ . '/../../../../../..');
            $this->assertNotFalse($repoRoot);

            $probeScript = <<<'PHP'
<?php
declare(strict_types=1);

$repoRoot = $argv[1];
$tempDir = $argv[2];

require $repoRoot . '/bootstrap.php';

if (!function_exists('opcache_get_status')) {
    fwrite(STDERR, "OPCACHE_NOT_INSTALLED\n");
    exit(2);
}

$status = opcache_get_status(false);
if (!is_array($status) || empty($status['opcache_enabled'])) {
    fwrite(STDERR, "OPCACHE_DISABLED\n");
    exit(8);
}

// Switch cwd and include_path into $tempDir so File\Manager creates data/tmp inside $tempDir
// on the same filesystem and relative data/config*.php resolves strictly inside $tempDir.
chdir($tempDir);
set_include_path($tempDir . PATH_SEPARATOR . get_include_path());
mkdir($tempDir . '/data', 0777, true);

$configPath = 'data/config.php';
$internalPath = 'data/config-internal.php';
$statePath = 'data/state.php';
$overridePath = 'data/config-override.php';
$internalOverridePath = 'data/config-internal-override.php';

$writePhp = static function (string $path, array $data): void {
    file_put_contents($path, "<?php\nreturn " . var_export($data, true) . ";\n", LOCK_EX);
};

$writePhp($configPath, ['initial' => 'v0', 'integrations' => ['Existing' => true]]);
$writePhp($internalPath, ['internalInitial' => 'iv0']);
$writePhp($statePath, ['stateInitial' => 'sv0']);

$pastTime = time() - 10;
touch($configPath, $pastTime);
touch($internalPath, $pastTime);
touch($statePath, $pastTime);
clearstatcache(true);

$configFileManager = new \Espo\Core\Utils\Config\ConfigFileManager();
$config = new \Espo\Core\Utils\Config($configFileManager);

$systemConfigRp = new ReflectionProperty(\Espo\Core\Utils\Config::class, 'systemConfigPath');
$systemConfigRp->setValue($config, $repoRoot . '/application/Espo/Resources/defaults/systemConfig.php');

$writerFileManager = new \Espo\Core\Utils\Config\ConfigWriterFileManager($config);
$internalHelper = new class () extends \Espo\Core\Utils\Config\InternalConfigHelper {
    public function __construct() {}

    public function isParamForInternalConfig(string $name): bool
    {
        return $name === 'passwordSalt';
    }

    public function isParamForStateConfig(string $name): bool
    {
        return in_array($name, ['cacheTimestamp', 'version'], true);
    }
};
$configWriter = new \Espo\Core\Utils\Config\ConfigWriter(
    $config,
    $writerFileManager,
    new \Espo\Core\Utils\Config\ConfigWriterHelper(),
    $internalHelper
);

// Warm OPcache for all 3 relative config files in this worker (simulating FPM request startup).
if ($config->get('initial') !== 'v0') {
    fwrite(STDERR, "WARM_FAILED\n");
    exit(3);
}
$writerFileManager->getPhpContents($configPath);
$writerFileManager->getPhpContents($internalPath);
$writerFileManager->getPhpContents($statePath);

if (
    !opcache_is_script_cached(realpath($configPath)) ||
    !opcache_is_script_cached(realpath($internalPath)) ||
    !opcache_is_script_cached(realpath($statePath))
) {
    fwrite(STDERR, "OPCACHE_NOT_CACHED\n");
    exit(6);
}

// Simulate concurrent Process A (e.g. CLI cron) writing new keys within the same second.
$writePhp($configPath, [
    'initial' => 'v0',
    'integrations' => ['Existing' => true, 'GoogleMaps' => true],
    'fromProcessA' => 'alpha',
]);
$writePhp($internalPath, [
    'internalInitial' => 'iv0',
    'internalFromA' => 'secretA',
]);
$writePhp($statePath, [
    'stateInitial' => 'sv0',
    'stateFromA' => 'stateA',
]);

// 1. Config::update() (used inside Services\Integration::syncIntegrationsConfig() under lock)
//    MUST see Process A's committed updates immediately despite revalidate_freq=60.
$config->update();
if (
    $config->get('fromProcessA') !== 'alpha' ||
    $config->get('integrations') !== ['Existing' => true, 'GoogleMaps' => true] ||
    $config->get('internalFromA') !== 'secretA' ||
    $config->get('stateFromA') !== 'stateA'
) {
    fwrite(STDERR, 'CONFIG_UPDATE_STALE:' . json_encode([
        'fromProcessA' => $config->get('fromProcessA'),
        'integrations' => $config->get('integrations'),
        'internalFromA' => $config->get('internalFromA'),
        'stateFromA' => $config->get('stateFromA'),
    ]) . "\n");
    exit(4);
}

// Ensure step-1 refreshed files are also compiled in OPcache before testing ConfigWriter::save() merge.
if (
    !opcache_is_script_cached(realpath($configPath)) ||
    !opcache_is_script_cached(realpath($internalPath)) ||
    !opcache_is_script_cached(realpath($statePath))
) {
    fwrite(STDERR, "STEP2_OPCACHE_NOT_CACHED\n");
    exit(7);
}

// 2. Simulate another same-second Process A write right before ConfigWriter::save() merges Process B's delta.
$writePhp($configPath, [
    'initial' => 'v0',
    'integrations' => ['Existing' => true, 'GoogleMaps' => true],
    'fromProcessA' => 'alpha2',
]);
$writePhp($internalPath, [
    'internalInitial' => 'iv0',
    'internalFromA' => 'secretA2',
]);
$writePhp($statePath, [
    'stateInitial' => 'sv0',
    'stateFromA' => 'stateA2',
]);

$configWriter->set('fromProcessB', 'beta');
$configWriter->set('passwordSalt', 'saltB');
$configWriter->set('version', '10.1.4-b');
$configWriter->save();

// Inspect disk contents directly via include WITHOUT manual opcache_invalidate()
// (also proving ConfigWriterFileManager::putPhpContentsInternal() invalidated same-second OPcache).
$diskMain = include $configPath;
$diskInternal = include $internalPath;
$diskState = include $statePath;

if (
    ($diskMain['fromProcessA'] ?? null) !== 'alpha2' ||
    ($diskMain['fromProcessB'] ?? null) !== 'beta' ||
    ($diskInternal['internalFromA'] ?? null) !== 'secretA2' ||
    ($diskInternal['passwordSalt'] ?? null) !== 'saltB' ||
    ($diskState['stateFromA'] ?? null) !== 'stateA2' ||
    ($diskState['version'] ?? null) !== '10.1.4-b'
) {
    fwrite(STDERR, 'LOST_UPDATE:' . json_encode([
        'main' => $diskMain,
        'internal' => $diskInternal,
        'state' => $diskState,
    ]) . "\n");
    exit(5);
}

// 3. Directly discriminate ConfigFileManager::putPhpContents() & ConfigWriterFileManager::putPhpContents()
//    forced post-write OPcache invalidation on same-second overwrites (no manual opcache_invalidate).
$directPath1 = 'data/direct-cfg.php';
$directPath2 = 'data/direct-writer.php';
$writePhp($directPath1, ['v' => 'old1']);
$writePhp($directPath2, ['v' => 'old2']);
$warm1 = include $directPath1;
$warm2 = include $directPath2;
if (($warm1['v'] ?? null) !== 'old1' || ($warm2['v'] ?? null) !== 'old2') {
    fwrite(STDERR, "STEP3_WARM_FAILED\n");
    exit(9);
}
if (!opcache_is_script_cached(realpath($directPath1)) || !opcache_is_script_cached(realpath($directPath2))) {
    fwrite(STDERR, "STEP3_NOT_CACHED\n");
    exit(10);
}

$configFileManager->putPhpContents($directPath1, ['v' => 'new1']);
$writerFileManager->putPhpContents($directPath2, ['v' => 'new2']);

$after1 = include $directPath1;
$after2 = include $directPath2;
if (($after1['v'] ?? null) !== 'new1' || ($after2['v'] ?? null) !== 'new2') {
    fwrite(STDERR, 'PUT_POST_WRITE_STALE:' . json_encode(['after1' => $after1, 'after2' => $after2]) . "\n");
    exit(11);
}

// 4. R7-F4: StateConfigDirect::getCacheTimestamp() MUST invalidate OPcache so long-running
//    workers (ExitPolicy::toExit()) immediately observe cross-process cacheTimestamp bumps.
$writePhp($statePath, ['cacheTimestamp' => 1001]);
opcache_invalidate(realpath($statePath), true);
$stateConfigDirect = new \Espo\Core\Utils\Config\StateConfigDirect($configFileManager);
$ts1 = $stateConfigDirect->getCacheTimestamp();
if ($ts1 !== 1001 || !opcache_is_script_cached(realpath($statePath))) {
    fwrite(STDERR, 'STEP4_WARM_FAILED:' . json_encode(['ts1' => $ts1]) . "\n");
    exit(12);
}
// Simulate Process A updating data/state.php in the same second without invalidating Process B's OPcache.
$writePhp($statePath, ['cacheTimestamp' => 2002]);
$ts2 = $stateConfigDirect->getCacheTimestamp();
if ($ts2 !== 2002) {
    fwrite(STDERR, 'STATE_CONFIG_DIRECT_STALE:' . json_encode(['ts2' => $ts2]) . "\n");
    exit(13);
}

echo "OK\n";
PHP;

            file_put_contents($scriptPath, $probeScript);

            $cmd = [PHP_BINARY];

            if (!extension_loaded('Zend OPcache')) {
                $cmd[] = '-d';
                $cmd[] = 'zend_extension=opcache';
            }

            array_push(
                $cmd,
                '-d', 'opcache.enable=1',
                '-d', 'opcache.enable_cli=1',
                '-d', 'opcache.restrict_api=',
                '-d', 'opcache.validate_timestamps=1',
                '-d', 'opcache.revalidate_freq=60',
                '-d', 'opcache.file_update_protection=0',
                $scriptPath,
                $repoRoot,
                $tempDir
            );

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $proc = proc_open($cmd, $descriptors, $pipes);
            $this->assertIsResource($proc);
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($proc);

            if ($exitCode === 2 && str_contains((string) $stderr, 'OPCACHE_NOT_INSTALLED')) {
                $this->markTestSkipped('Zend OPcache extension is not available in this PHP build.');
            }

            $this->assertSame(
                0,
                $exitCode,
                "AUDIT2-F2 OPcache cross-process test failed (exit={$exitCode}): stdout={$stdout} stderr={$stderr}"
            );
            $this->assertSame('OK', trim((string) $stdout));
        } finally {
            $cleanupDir = static function (string $dir) use (&$cleanupDir): void {
                if (!is_dir($dir)) {
                    return;
                }

                foreach (scandir($dir) ?: [] as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }

                    $full = $dir . DIRECTORY_SEPARATOR . $entry;

                    if (is_dir($full) && !is_link($full)) {
                        $cleanupDir($full);
                    } else {
                        @unlink($full);
                    }
                }

                @rmdir($dir);
            };

            $cleanupDir($tempDir);
        }
    }
}
