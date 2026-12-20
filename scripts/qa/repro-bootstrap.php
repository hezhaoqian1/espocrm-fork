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

/**
 * PHPUnit bootstrap wrapper for scripts/qa/verify-repro.ps1 and scripts/qa/verify-change.ps1.
 *
 * Redirects Composer's PSR-4 `Espo\`, `Espo\Custom\`, and `Espo\Modules\` mappings to the
 * swapped build package's `application/Espo` (and sibling `custom/Espo/*` when present) via
 * ESPO_QA_OVERRIDE_APP_DIR so tests load PHP classes from the isolated unfixed/fixed build
 * package instead of the repository working tree, without ever modifying repo `application/`.
 * Also supports ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR and ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS.
 */

$repoRoot = dirname(__DIR__, 2);
$autoloadPath = $repoRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

if (!is_file($autoloadPath)) {
    throw new RuntimeException("Composer autoloader not found at '{$autoloadPath}'.");
}

$realOverrideDir = null;
$overrideCustomDir = null;
$overrideModulesDir = null;
$overrideAppDir = getenv('ESPO_QA_OVERRIDE_APP_DIR');
if ($overrideAppDir !== false && trim($overrideAppDir) !== '') {
    $resolvedApp = realpath($overrideAppDir);
    if ($resolvedApp === false || !is_dir($resolvedApp)) {
        throw new RuntimeException(
            "ESPO_QA_OVERRIDE_APP_DIR does not point to an existing directory: '{$overrideAppDir}'."
        );
    }
    $realOverrideDir = $resolvedApp;

    $normCompare = static function (string $path): string {
        $norm = rtrim(str_replace('\\', '/', $path), '/');
        return DIRECTORY_SEPARATOR === '\\' ? strtolower($norm) : $norm;
    };

    $repoAppEspoRaw = realpath($repoRoot . DIRECTORY_SEPARATOR . 'application' . DIRECTORY_SEPARATOR . 'Espo');
    $repoCustomEspoRaw = realpath($repoRoot . DIRECTORY_SEPARATOR . 'custom' . DIRECTORY_SEPARATOR . 'Espo');
    if ($repoAppEspoRaw !== false && $normCompare($realOverrideDir) !== $normCompare($repoAppEspoRaw)) {
        $repoPreloadPrefixes = [$normCompare($repoAppEspoRaw) . '/'];
        if ($repoCustomEspoRaw !== false) {
            $repoPreloadPrefixes[] = $normCompare($repoCustomEspoRaw) . '/';
        }
        $preloadedRepoEspo = [];
        $declaredSymbols = array_merge(
            get_declared_classes(),
            get_declared_interfaces(),
            get_declared_traits(),
        );
        foreach ($declaredSymbols as $symbol) {
            if (!str_starts_with($symbol, 'Espo\\')) {
                continue;
            }
            try {
                $rc = new ReflectionClass($symbol);
                $symFile = $rc->getFileName();
            } catch (ReflectionException) {
                continue;
            }
            if (!is_string($symFile) || $symFile === '') {
                continue;
            }
            $symRealNorm = $normCompare(realpath($symFile) ?: $symFile);
            $matchesRepoPrefix = false;
            foreach ($repoPreloadPrefixes as $rp) {
                if (str_starts_with($symRealNorm, $rp)) {
                    $matchesRepoPrefix = true;
                    break;
                }
            }
            if ($matchesRepoPrefix) {
                $preloadedRepoEspo[] = $symbol;
                if (count($preloadedRepoEspo) >= 5) {
                    break;
                }
            }
        }
        if ($preloadedRepoEspo !== []) {
            throw new RuntimeException(
                'repro-bootstrap.php cannot safely apply ESPO_QA_OVERRIDE_APP_DIR because Espo\\ symbol(s) '
                . 'were already loaded from repository application/Espo or custom/Espo ('
                . implode(', ', $preloadedRepoEspo)
                . '). Invoke PHP with -d auto_prepend_file=scripts/qa/repro-bootstrap.php so overrides apply before vendor/autoload.php.'
            );
        }
    }

    if (
        strtolower(basename($realOverrideDir)) === 'espo'
        && strtolower(basename(dirname($realOverrideDir))) === 'application'
    ) {
        $overridePkgRoot = dirname($realOverrideDir, 2);
        $candCustom = realpath($overridePkgRoot . DIRECTORY_SEPARATOR . 'custom' . DIRECTORY_SEPARATOR . 'Espo' . DIRECTORY_SEPARATOR . 'Custom');
        if ($candCustom !== false && is_dir($candCustom)) {
            $overrideCustomDir = $candCustom;
        }
        $candModules = realpath($overridePkgRoot . DIRECTORY_SEPARATOR . 'custom' . DIRECTORY_SEPARATOR . 'Espo' . DIRECTORY_SEPARATOR . 'Modules');
        if ($candModules !== false && is_dir($candModules)) {
            $overrideModulesDir = $candModules;
        }
    }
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

/** @var array<string, string> $deniedIntegRelMap lowercase relPath (under tests/integration/) => original relPath */
$deniedIntegRelMap = [];
$rawDeniedInteg = getenv('ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS');
if ($rawDeniedInteg !== false && trim($rawDeniedInteg) !== '') {
    $trimmedDeny = trim($rawDeniedInteg);
    $denyItems = [];
    if (str_starts_with($trimmedDeny, '{')) {
        throw new RuntimeException(
            'ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS must be a JSON string array or semicolon/newline-delimited path list, not a JSON object.'
        );
    }
    if (str_starts_with($trimmedDeny, '[')) {
        $decodedDeny = json_decode($trimmedDeny, true);
        if (!is_array($decodedDeny) || !array_is_list($decodedDeny)) {
            throw new RuntimeException('ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS contains invalid JSON array.');
        }
        $denyItems = $decodedDeny;
        $isJsonDenyMode = true;
    } else {
        $denyItems = preg_split('/[;\r\n]+/', $trimmedDeny) ?: [];
        $isJsonDenyMode = false;
    }
    foreach ($denyItems as $idx => $rawEntry) {
        if (!is_string($rawEntry)) {
            throw new RuntimeException(
                "ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS entry #{$idx} must be a non-empty string."
            );
        }
        $trimmedItem = trim($rawEntry);
        if ($trimmedItem === '') {
            if ($isJsonDenyMode) {
                throw new RuntimeException(
                    "ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS entry #{$idx} must not be empty."
                );
            }
            continue;
        }
        $normEntry = ltrim(str_replace('\\', '/', $trimmedItem), '/');
        while (str_starts_with($normEntry, './')) {
            $normEntry = substr($normEntry, 2);
        }
        if (str_starts_with(strtolower($normEntry), 'tests/integration/')) {
            $normEntry = substr($normEntry, 18);
        }
        $normEntry = ltrim($normEntry, '/');
        while (str_starts_with($normEntry, './')) {
            $normEntry = substr($normEntry, 2);
        }
        $normEntry = rtrim($normEntry, '/');
        $segments = $normEntry !== '' ? explode('/', $normEntry) : [];
        if (
            $normEntry === ''
            || $normEntry === '.'
            || in_array('..', $segments, true)
            || in_array('.', $segments, true)
        ) {
            throw new RuntimeException(
                "ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS entry '{$rawEntry}' resolves to an empty, prefix-only, or traversal path."
            );
        }
        $deniedIntegRelMap[strtolower($normEntry)] = $normEntry;
    }
    if (!$isJsonDenyMode && $deniedIntegRelMap === []) {
        throw new RuntimeException(
            'ESPO_QA_DENY_INTEGRATION_TESTS_RELPATHS resolved to 0 valid relative paths.'
        );
    }
}

/** @var array<string, string> $deniedIntegFileMap */
$deniedIntegFileMap = [];
/** @var array<string, string> $deniedIntegDirPrefixes */
$deniedIntegDirPrefixes = [];
foreach ($deniedIntegRelMap as $denyKeyLower => $denyOrigRel) {
    if (str_ends_with($denyKeyLower, '.php')) {
        $deniedIntegFileMap[$denyKeyLower] = $denyOrigRel;
    } else {
        $deniedIntegDirPrefixes[$denyKeyLower . '/'] = $denyOrigRel;
    }
}
$isDeniedIntegRel = static function (string $relSlashLower) use ($deniedIntegFileMap, $deniedIntegDirPrefixes): bool {
    if (isset($deniedIntegFileMap[$relSlashLower])) {
        return true;
    }
    foreach ($deniedIntegDirPrefixes as $dirPrefixLower => $_origDir) {
        if (str_starts_with($relSlashLower, $dirPrefixLower)) {
            return true;
        }
    }

    return false;
};

/** @var list<ClassLoader> $registeredLoadersRef */
$registeredLoadersRef = [];
/** @var ?ReflectionProperty $missingClassesProp */
$missingClassesProp = null;

// Register a prepended PSR-4 autoloader BEFORE requiring vendor/autoload.php, suppress Composer's
// eager require of repository class-aliases.php until PSR-4 & classMap are rewritten, and re-prepend
// AFTER require $autoloadPath (since Composer itself calls $loader->register(true)) so optimized
// Composer classmaps (-o / --classmap-authoritative) can never bypass the override directory.
$overrideAutoloader = null;
if ($realOverrideDir !== null || $realOverrideIntegDir !== null || $deniedIntegRelMap !== []) {
    $overrideAutoloader = static function (string $class) use (
        $realOverrideDir,
        $overrideCustomDir,
        $overrideModulesDir,
        $realOverrideIntegDir,
        $deniedIntegRelMap,
        $isDeniedIntegRel,
        &$registeredLoadersRef,
        &$missingClassesProp,
    ): void {
        $classLower = strtolower($class);
        if ($realOverrideDir !== null && str_starts_with($classLower, 'espo\\')) {
            if (str_starts_with($classLower, 'espo\\custom\\')) {
                if ($overrideCustomDir !== null) {
                    $relCustom = substr($class, 12);
                    $candidateCustom = $overrideCustomDir . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relCustom) . '.php';
                    if (is_file($candidateCustom)) {
                        require_once $candidateCustom;
                    }
                }

                return;
            }
            if (str_starts_with($classLower, 'espo\\modules\\')) {
                $relMod = substr($class, 13);
                if ($overrideModulesDir !== null) {
                    $candidateCustomMod = $overrideModulesDir . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relMod) . '.php';
                    if (is_file($candidateCustomMod)) {
                        require_once $candidateCustomMod;

                        return;
                    }
                }
                $candidateCoreMod = $realOverrideDir . DIRECTORY_SEPARATOR . 'Modules' . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relMod) . '.php';
                if (is_file($candidateCoreMod)) {
                    require_once $candidateCoreMod;
                }

                return;
            }
            $rel = substr($class, 5);
            $candidate = $realOverrideDir . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $rel) . '.php';
            if (is_file($candidate)) {
                require_once $candidate;
            }

            return;
        }

        if (str_starts_with($classLower, 'tests\\integration\\')) {
            $rel = substr($class, 18);
            $relSlash = str_replace('\\', '/', $rel) . '.php';
            if ($realOverrideIntegDir !== null) {
                $candidate = $realOverrideIntegDir . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $rel) . '.php';
                if (is_file($candidate)) {
                    require_once $candidate;

                    return;
                }
            }
            if ($deniedIntegRelMap !== [] && $missingClassesProp !== null && $isDeniedIntegRel(strtolower($relSlash))) {
                foreach ($registeredLoadersRef as $ldr) {
                    $mc = $missingClassesProp->getValue($ldr);
                    if (is_array($mc)) {
                        if (!isset($mc[$class])) {
                            $mc[$class] = true;
                            $missingClassesProp->setValue($ldr, $mc);
                        }
                    } elseif ($mc instanceof ArrayAccess) {
                        $mc[$class] = true;
                    }
                }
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
$registeredLoadersRef = $loaders;
$missingClassesProp = new ReflectionProperty(ClassLoader::class, 'missingClasses');

if ($realOverrideDir !== null || $realOverrideIntegDir !== null || $deniedIntegRelMap !== []) {
    foreach ($loaders as $loader) {
        $missingClassesProp->setValue($loader, []);
        $loader->setApcuPrefix(null);
    }
}

if ($realOverrideDir !== null) {
    if ($loaders === []) {
        throw new RuntimeException('Failed to locate any registered Composer ClassLoader to override Espo\\ PSR-4.');
    }

    foreach ($loaders as $loader) {
        $loader->setPsr4('Espo\\', [$realOverrideDir]);
        $loader->setPsr4('Espo\\Custom\\', $overrideCustomDir !== null ? [$overrideCustomDir] : []);
        $loader->setPsr4('Espo\\Modules\\', $overrideModulesDir !== null ? [$overrideModulesDir] : []);
        if ($loader->isClassMapAuthoritative()) {
            $loader->setClassMapAuthoritative(false);
        }
        $classMap = $loader->getClassMap();
        if ($classMap !== []) {
            $updatedClassMap = $classMap;
            $classMapChanged = false;
            foreach ($classMap as $cls => $_path) {
                $clsLower = strtolower($cls);
                if (str_starts_with($clsLower, 'espo\\custom\\')) {
                    $relCustom = substr($cls, 12);
                    $mappedCustom = $overrideCustomDir !== null
                        ? $overrideCustomDir . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relCustom) . '.php'
                        : null;
                    if ($mappedCustom !== null && is_file($mappedCustom)) {
                        $updatedClassMap[$cls] = $mappedCustom;
                    } else {
                        unset($updatedClassMap[$cls]);
                    }
                    $classMapChanged = true;
                } elseif (str_starts_with($clsLower, 'espo\\modules\\')) {
                    $relMod = substr($cls, 13);
                    $mappedCustomMod = $overrideModulesDir !== null
                        ? $overrideModulesDir . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relMod) . '.php'
                        : null;
                    $mappedCoreMod = $realOverrideDir . DIRECTORY_SEPARATOR . 'Modules' . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relMod) . '.php';
                    if ($mappedCustomMod !== null && is_file($mappedCustomMod)) {
                        $updatedClassMap[$cls] = $mappedCustomMod;
                    } elseif (is_file($mappedCoreMod)) {
                        $updatedClassMap[$cls] = $mappedCoreMod;
                    } else {
                        unset($updatedClassMap[$cls]);
                    }
                    $classMapChanged = true;
                } elseif (str_starts_with($clsLower, 'espo\\')) {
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

if ($realOverrideIntegDir !== null || $deniedIntegRelMap !== []) {
    if ($loaders === []) {
        throw new RuntimeException(
            'Failed to locate any registered Composer ClassLoader to override tests\\integration\\ PSR-4.'
        );
    }

    $repoIntegDir = $repoRoot . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'integration';
    $repoIntegEspoDir = $repoIntegDir . DIRECTORY_SEPARATOR . 'Espo';
    $integPaths = $realOverrideIntegDir !== null ? [$realOverrideIntegDir, $repoIntegDir] : [$repoIntegDir];
    $overrideIntegEspoDir = $realOverrideIntegDir !== null ? $realOverrideIntegDir . DIRECTORY_SEPARATOR . 'Espo' : null;
    $integEspoPaths = ($overrideIntegEspoDir !== null && is_dir($overrideIntegEspoDir))
        ? [$overrideIntegEspoDir, $repoIntegEspoDir]
        : [$repoIntegEspoDir];

    foreach ($loaders as $loader) {
        if ($realOverrideIntegDir !== null) {
            $loader->setPsr4('tests\\integration\\', $integPaths);
            $loader->setPsr4('tests\\integration\\Espo\\', $integEspoPaths);
        }
        if ($loader->isClassMapAuthoritative()) {
            $loader->setClassMapAuthoritative(false);
        }
        $classMap = $loader->getClassMap();
        if ($classMap !== []) {
            $updatedClassMap = $classMap;
            $classMapChanged = false;
            foreach ($classMap as $cls => $_path) {
                if (str_starts_with(strtolower($cls), 'tests\\integration\\')) {
                    $rel = substr($cls, 18);
                    $relSlashLower = strtolower(str_replace('\\', '/', $rel) . '.php');
                    $mappedPath = $realOverrideIntegDir !== null
                        ? $realOverrideIntegDir . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $rel) . '.php'
                        : null;
                    if ($mappedPath !== null && is_file($mappedPath)) {
                        $updatedClassMap[$cls] = $mappedPath;
                        $classMapChanged = true;
                    } elseif ($realOverrideIntegDir !== null || $isDeniedIntegRel($relSlashLower)) {
                        unset($updatedClassMap[$cls]);
                        $classMapChanged = true;
                    }
                }
            }
            if ($classMapChanged) {
                $classMapProp = new ReflectionProperty(ClassLoader::class, 'classMap');
                $classMapProp->setValue($loader, $updatedClassMap);
            }
        }
        if ($deniedIntegRelMap !== []) {
            $existingMissingRaw = $missingClassesProp->getValue($loader);
            /** @var array<string, bool> $exactInitial */
            $exactInitial = is_array($existingMissingRaw) ? $existingMissingRaw : [];
            /** @var array<string, bool> $deniedLowerInitial */
            $deniedLowerInitial = [];
            $isWinFsInteg = DIRECTORY_SEPARATOR === '\\';
            $realRepoIntegDir = realpath($repoIntegDir) ?: $repoIntegDir;
            $realRepoIntegNorm = rtrim(str_replace('\\', '/', $realRepoIntegDir), '/');
            $realRepoIntegCmp = $isWinFsInteg ? strtolower($realRepoIntegNorm) : $realRepoIntegNorm;
            $realRepoIntegPrefixCmp = $realRepoIntegCmp . '/';

            foreach ($deniedIntegFileMap as $origRel) {
                $candidateRels = [$origRel];
                $repoCandPath = $repoIntegDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $origRel);
                $realRepoCand = is_file($repoCandPath) ? realpath($repoCandPath) : false;
                if ($realRepoCand !== false) {
                    $realCandNorm = str_replace('\\', '/', $realRepoCand);
                    $realCandCmp = $isWinFsInteg ? strtolower($realCandNorm) : $realCandNorm;
                    if (str_starts_with($realCandCmp, $realRepoIntegPrefixCmp)) {
                        $canonRel = substr($realCandNorm, strlen($realRepoIntegNorm) + 1);
                        if ($canonRel !== '' && str_ends_with(strtolower($canonRel), '.php') && $canonRel !== $origRel) {
                            $candidateRels[] = $canonRel;
                        }
                    }
                }
                foreach ($candidateRels as $relEntry) {
                    $overrideCand = $realOverrideIntegDir !== null
                        ? $realOverrideIntegDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relEntry)
                        : null;
                    if ($overrideCand === null || !is_file($overrideCand)) {
                        $deniedClass = 'tests\\integration\\' . str_replace('/', '\\', substr($relEntry, 0, -4));
                        $deniedLowerInitial[strtolower($deniedClass)] = true;
                    }
                }
            }
            foreach ($deniedIntegDirPrefixes as $origDir) {
                $scanDir = $repoIntegDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $origDir);
                $realScanDir = is_dir($scanDir) ? realpath($scanDir) : false;
                if ($realScanDir === false || !is_dir($realScanDir)) {
                    continue;
                }
                $realScanNorm = rtrim(str_replace('\\', '/', $realScanDir), '/');
                $realScanCmp = $isWinFsInteg ? strtolower($realScanNorm) : $realScanNorm;
                if (
                    $realScanCmp !== $realRepoIntegCmp
                    && !str_starts_with($realScanCmp, $realRepoIntegPrefixCmp)
                ) {
                    continue;
                }
                $it = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($realScanDir, FilesystemIterator::SKIP_DOTS)
                );
                /** @var SplFileInfo $fileInfo */
                foreach ($it as $fileInfo) {
                    if (!$fileInfo->isFile()) {
                        continue;
                    }
                    $realFullPath = $fileInfo->getRealPath();
                    $fullNorm = str_replace('\\', '/', $realFullPath !== false ? $realFullPath : $fileInfo->getPathname());
                    $fullCmp = $isWinFsInteg ? strtolower($fullNorm) : $fullNorm;
                    if (!str_starts_with($fullCmp, $realRepoIntegPrefixCmp)) {
                        continue;
                    }
                    $relFromRoot = ltrim(substr($fullNorm, strlen($realRepoIntegNorm) + 1), '/');
                    if (!str_ends_with(strtolower($relFromRoot), '.php')) {
                        continue;
                    }
                    $overrideCand = $realOverrideIntegDir !== null
                        ? $realOverrideIntegDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relFromRoot)
                        : null;
                    if ($overrideCand === null || !is_file($overrideCand)) {
                        $deniedClass = 'tests\\integration\\' . str_replace('/', '\\', substr($relFromRoot, 0, -4));
                        $deniedLowerInitial[strtolower($deniedClass)] = true;
                    }
                }
            }
            /** @implements ArrayAccess<string, bool> */
            $caseInsensitiveMissing = new class ($exactInitial, $deniedLowerInitial, $isDeniedIntegRel, $realOverrideIntegDir) implements ArrayAccess {
                /** @var array<string, bool> */
                private array $exact = [];
                /** @var array<string, bool> */
                private array $deniedLower = [];
                /** @var callable(string): bool */
                private $isDeniedIntegRel;
                private ?string $overrideIntegDir;

                /**
                 * @param array<string, bool> $exactInitial
                 * @param array<string, bool> $deniedLowerInitial
                 * @param callable(string): bool $isDeniedIntegRel
                 */
                public function __construct(
                    array $exactInitial,
                    array $deniedLowerInitial,
                    callable $isDeniedIntegRel,
                    ?string $overrideIntegDir
                ) {
                    $this->exact = $exactInitial;
                    $this->deniedLower = $deniedLowerInitial;
                    $this->isDeniedIntegRel = $isDeniedIntegRel;
                    $this->overrideIntegDir = $overrideIntegDir;
                }

                public function offsetExists(mixed $offset): bool
                {
                    if (!is_string($offset)) {
                        return false;
                    }
                    if (isset($this->exact[$offset])) {
                        return true;
                    }
                    $low = strtolower($offset);
                    if (isset($this->deniedLower[$low])) {
                        return true;
                    }
                    if (str_starts_with($low, 'tests\\integration\\')) {
                        $rel = substr($offset, 18);
                        $relSlashLower = strtolower(str_replace('\\', '/', $rel) . '.php');
                        if (($this->isDeniedIntegRel)($relSlashLower)) {
                            $overrideCand = $this->overrideIntegDir !== null
                                ? $this->overrideIntegDir . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $rel) . '.php'
                                : null;
                            if ($overrideCand === null) {
                                $this->deniedLower[$low] = true;

                                return true;
                            }
                            if (!is_file($overrideCand)) {
                                // Do not populate $deniedLower when an override directory is configured so a
                                // non-canonical probe cannot poison canonical case lookups on POSIX filesystems.
                                $this->exact[$offset] = true;

                                return true;
                            }
                        }
                    }

                    return false;
                }

                public function offsetGet(mixed $offset): bool
                {
                    return $this->offsetExists($offset);
                }

                public function offsetSet(mixed $offset, mixed $value): void
                {
                    if (!is_string($offset)) {
                        return;
                    }
                    // Keep Composer's runtime missingClasses cache strictly case-sensitive so
                    // non-canonical probes never poison subsequent canonical autoloading.
                    if ($value) {
                        $this->exact[$offset] = true;
                    } else {
                        unset($this->exact[$offset]);
                    }
                }

                public function offsetUnset(mixed $offset): void
                {
                    if (is_string($offset)) {
                        unset($this->exact[$offset]);
                    }
                }
            };
            $missingClassesProp->setValue($loader, $caseInsensitiveMissing);
        }
    }
}

define('ESPO_QA_REPRO_BOOTSTRAPPED', true);
