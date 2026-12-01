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

use Composer\Autoload\ClassLoader;

if (defined('ESPO_QA_REPRO_BOOTSTRAPPED')) {
    return;
}
define('ESPO_QA_REPRO_BOOTSTRAPPED', true);

/**
 * PHPUnit bootstrap wrapper for scripts/qa/verify-repro.ps1.
 *
 * Redirects Composer's PSR-4 `Espo\` mapping to the swapped build package's
 * `application/Espo` directory (via ESPO_QA_OVERRIDE_APP_DIR) so integration
 * tests load PHP classes from the isolated unfixed/fixed build package instead
 * of the repository working tree, without ever modifying repo `application/`.
 */

$repoRoot = dirname(__DIR__, 2);
$autoloadPath = $repoRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

if (!is_file($autoloadPath)) {
    throw new RuntimeException("Composer autoloader not found at '{$autoloadPath}'.");
}

$realOverrideDir = null;
$overrideAppDir = getenv('ESPO_QA_OVERRIDE_APP_DIR');
if ($overrideAppDir !== false && trim($overrideAppDir) !== '') {
    $resolvedApp = realpath($overrideAppDir);
    if ($resolvedApp === false || !is_dir($resolvedApp)) {
        throw new RuntimeException(
            "ESPO_QA_OVERRIDE_APP_DIR does not point to an existing directory: '{$overrideAppDir}'."
        );
    }
    $realOverrideDir = $resolvedApp;
}

$realOverrideIntegDir = null;
$overrideIntegDir = getenv('ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR');
if ($overrideIntegDir !== false && trim($overrideIntegDir) !== '') {
    $resolvedInteg = realpath($overrideIntegDir);
    if ($resolvedInteg === false || !is_dir($resolvedInteg)) {
        throw new RuntimeException(
            "ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR does not point to an existing directory: '{$overrideIntegDir}'."
        );
    }
    $realOverrideIntegDir = $resolvedInteg;
}

// Register a prepended PSR-4 autoloader BEFORE requiring vendor/autoload.php, preload any
// Espo\ classes referenced by class-aliases.php from ESPO_QA_OVERRIDE_APP_DIR before Composer's
// autoload_files.php runs, and re-prepend AFTER require $autoloadPath (since Composer itself calls
// $loader->register(true)) so optimized Composer classmaps (-o / --classmap-authoritative) can
// never bypass the override directory.
$overrideAutoloader = null;
if ($realOverrideDir !== null || $realOverrideIntegDir !== null) {
    $overrideAutoloader = static function (string $class) use ($realOverrideDir, $realOverrideIntegDir): void {
        if ($realOverrideDir !== null && str_starts_with($class, 'Espo\\')) {
            $rel = substr($class, 5);
            $candidate = $realOverrideDir . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $rel) . '.php';
            if (is_file($candidate)) {
                require_once $candidate;
            }

            return;
        }

        if ($realOverrideIntegDir !== null && str_starts_with($class, 'tests\\integration\\')) {
            $rel = substr($class, 18);
            $candidate = $realOverrideIntegDir . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $rel) . '.php';
            if (is_file($candidate)) {
                require_once $candidate;
            }
        }
    };

    spl_autoload_register($overrideAutoloader, true, true);

    if ($realOverrideDir !== null) {
        // Suppress Composer's eager require of the repository's `class-aliases.php` during `require $autoloadPath`
        // BEFORE we rewrite PSR-4 `Espo\` -> `$realOverrideDir`. Otherwise, any class listed in `class-aliases.php`
        // that does NOT exist on BaseRef (only on HEAD) would fall through Composer's un-rewritten loader and leak
        // HEAD's class into the BaseRef run! We require `$realOverrideDir/Resources/defaults/class-aliases.php`
        // right AFTER rewriting PSR-4 and `$classMap` below.
        $deferredAliasFile = null;
        $aliasFileTracked = false;
        $autoloadFilesMapPath = $repoRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'composer' . DIRECTORY_SEPARATOR . 'autoload_files.php';
        if (is_file($autoloadFilesMapPath)) {
            $autoloadFilesMap = require $autoloadFilesMapPath;
            if (is_array($autoloadFilesMap)) {
                foreach ($autoloadFilesMap as $fileId => $filePath) {
                    if (!is_string($fileId) || !is_string($filePath)) {
                        continue;
                    }
                    $normFile = str_replace('\\', '/', $filePath);
                    if (str_ends_with($normFile, '/application/Espo/Resources/defaults/class-aliases.php')) {
                        $aliasFileTracked = true;
                        if (empty($GLOBALS['__composer_autoload_files'][$fileId])) {
                            $GLOBALS['__composer_autoload_files'][$fileId] = true;
                            $deferredAliasFile = $realOverrideDir . DIRECTORY_SEPARATOR . 'Resources' . DIRECTORY_SEPARATOR . 'defaults' . DIRECTORY_SEPARATOR . 'class-aliases.php';
                        }
                    }
                }
            }
        }
        // Fallback pre-load if autoload_files.php was absent or renamed: only load classes present in $realOverrideDir.
        if (!$aliasFileTracked) {
            $aliasTargets = ['Espo\\ORM\\Repository\\Option\\SaveContext'];
            $aliasFile = $realOverrideDir . DIRECTORY_SEPARATOR . 'Resources' . DIRECTORY_SEPARATOR . 'defaults' . DIRECTORY_SEPARATOR . 'class-aliases.php';
            if (is_file($aliasFile)) {
                $aliasSrc = file_get_contents($aliasFile);
                if ($aliasSrc !== false && preg_match_all('/=>\s*[\'"](Espo\\\\[A-Za-z0-9_\\\\]+)[\'"]/', $aliasSrc, $m) > 0) {
                    foreach ($m[1] as $rawTarget) {
                        $normalizedTarget = str_replace('\\\\', '\\', $rawTarget);
                        if (!in_array($normalizedTarget, $aliasTargets, true)) {
                            $aliasTargets[] = $normalizedTarget;
                        }
                    }
                }
            }
            foreach ($aliasTargets as $targetClass) {
                if (
                    !class_exists($targetClass, false)
                    && !interface_exists($targetClass, false)
                    && !trait_exists($targetClass, false)
                    && !enum_exists($targetClass, false)
                ) {
                    $overrideAutoloader($targetClass);
                }
            }
        }
    }
}

$primaryLoader = require $autoloadPath;

if ($overrideAutoloader !== null) {
    spl_autoload_unregister($overrideAutoloader);
    spl_autoload_register($overrideAutoloader, true, true);
}

/** @var list<ClassLoader> $loaders */
$loaders = [];
if ($primaryLoader instanceof ClassLoader) {
    $loaders[] = $primaryLoader;
}
foreach (ClassLoader::getRegisteredLoaders() as $loader) {
    if (!in_array($loader, $loaders, true)) {
        $loaders[] = $loader;
    }
}

if ($realOverrideDir !== null) {
    if ($loaders === []) {
        throw new RuntimeException('Failed to locate any registered Composer ClassLoader to override Espo\\ PSR-4.');
    }

    foreach ($loaders as $loader) {
        $loader->setPsr4('Espo\\', [$realOverrideDir]);
        if ($loader->isClassMapAuthoritative()) {
            $loader->setClassMapAuthoritative(false);
        }
        $classMap = $loader->getClassMap();
        if ($classMap !== []) {
            $updatedClassMap = $classMap;
            $classMapChanged = false;
            foreach ($classMap as $cls => $_path) {
                if (str_starts_with($cls, 'Espo\\')) {
                    $rel = substr($cls, 5);
                    $mappedPath = $realOverrideDir . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $rel) . '.php';
                    if (is_file($mappedPath)) {
                        $updatedClassMap[$cls] = $mappedPath;
                    } else {
                        unset($updatedClassMap[$cls]);
                    }
                    $classMapChanged = true;
                }
            }
            if ($classMapChanged) {
                $classMapProp = new ReflectionProperty(ClassLoader::class, 'classMap');
                $classMapProp->setValue($loader, $updatedClassMap);
            }
        }
    }

    if (isset($deferredAliasFile) && is_string($deferredAliasFile) && is_file($deferredAliasFile)) {
        (static function (string $aliasPath): void {
            require_once $aliasPath;
        })($deferredAliasFile);
    }
}

if ($realOverrideIntegDir !== null) {
    if ($loaders === []) {
        throw new RuntimeException(
            'Failed to locate any registered Composer ClassLoader to override tests\\integration\\ PSR-4.'
        );
    }

    $repoIntegDir = $repoRoot . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'integration';
    $overrideIntegEspoDir = $realOverrideIntegDir . DIRECTORY_SEPARATOR . 'Espo';
    $repoIntegEspoDir = $repoIntegDir . DIRECTORY_SEPARATOR . 'Espo';

    $integPaths = [$realOverrideIntegDir, $repoIntegDir];
    $integEspoPaths = is_dir($overrideIntegEspoDir)
        ? [$overrideIntegEspoDir, $repoIntegEspoDir]
        : [$repoIntegEspoDir];

    foreach ($loaders as $loader) {
        $loader->setPsr4('tests\\integration\\', $integPaths);
        $loader->setPsr4('tests\\integration\\Espo\\', $integEspoPaths);
        if ($loader->isClassMapAuthoritative()) {
            $loader->setClassMapAuthoritative(false);
        }
        $classMap = $loader->getClassMap();
        if ($classMap !== []) {
            $updatedClassMap = $classMap;
            $classMapChanged = false;
            foreach ($classMap as $cls => $_path) {
                if (str_starts_with($cls, 'tests\\integration\\')) {
                    $rel = substr($cls, 18);
                    $mappedPath = $realOverrideIntegDir . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $rel) . '.php';
                    if (is_file($mappedPath)) {
                        $updatedClassMap[$cls] = $mappedPath;
                    } else {
                        unset($updatedClassMap[$cls]);
                    }
                    $classMapChanged = true;
                }
            }
            if ($classMapChanged) {
                $classMapProp = new ReflectionProperty(ClassLoader::class, 'classMap');
                $classMapProp->setValue($loader, $updatedClassMap);
            }
        }
    }
}
