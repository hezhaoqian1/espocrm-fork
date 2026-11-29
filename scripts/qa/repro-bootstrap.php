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

$primaryLoader = require $autoloadPath;

$overrideAppDir = getenv('ESPO_QA_OVERRIDE_APP_DIR');
if ($overrideAppDir !== false && trim($overrideAppDir) !== '') {
    $realOverrideDir = realpath($overrideAppDir);
    if ($realOverrideDir === false || !is_dir($realOverrideDir)) {
        throw new RuntimeException(
            "ESPO_QA_OVERRIDE_APP_DIR does not point to an existing directory: '{$overrideAppDir}'."
        );
    }

    $remapped = false;

    if ($primaryLoader instanceof ClassLoader) {
        $primaryLoader->setPsr4('Espo\\', [$realOverrideDir]);
        $remapped = true;
    }

    foreach (ClassLoader::getRegisteredLoaders() as $loader) {
        $loader->setPsr4('Espo\\', [$realOverrideDir]);
        $remapped = true;
    }

    if (!$remapped) {
        throw new RuntimeException('Failed to locate any registered Composer ClassLoader to override Espo\\ PSR-4.');
    }
}

$overrideIntegDir = getenv('ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR');
if ($overrideIntegDir !== false && trim($overrideIntegDir) !== '') {
    $realOverrideIntegDir = realpath($overrideIntegDir);
    if ($realOverrideIntegDir === false || !is_dir($realOverrideIntegDir)) {
        throw new RuntimeException(
            "ESPO_QA_OVERRIDE_INTEGRATION_TESTS_DIR does not point to an existing directory: '{$overrideIntegDir}'."
        );
    }

    $repoIntegDir = $repoRoot . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'integration';
    $overrideIntegEspoDir = $realOverrideIntegDir . DIRECTORY_SEPARATOR . 'Espo';
    $repoIntegEspoDir = $repoIntegDir . DIRECTORY_SEPARATOR . 'Espo';

    $integPaths = [$realOverrideIntegDir, $repoIntegDir];
    $integEspoPaths = is_dir($overrideIntegEspoDir)
        ? [$overrideIntegEspoDir, $repoIntegEspoDir]
        : [$repoIntegEspoDir];

    $remappedInteg = false;
    if ($primaryLoader instanceof ClassLoader) {
        $primaryLoader->setPsr4('tests\\integration\\', $integPaths);
        $primaryLoader->setPsr4('tests\\integration\\Espo\\', $integEspoPaths);
        $remappedInteg = true;
    }

    foreach (ClassLoader::getRegisteredLoaders() as $loader) {
        $loader->setPsr4('tests\\integration\\', $integPaths);
        $loader->setPsr4('tests\\integration\\Espo\\', $integEspoPaths);
        $remappedInteg = true;
    }

    if (!$remappedInteg) {
        throw new RuntimeException(
            'Failed to locate any registered Composer ClassLoader to override tests\\integration\\ PSR-4.'
        );
    }
}
