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
 * Lightweight PHP built-in server router for local QA HTTP smoke checks.
 * Usage: php -S 127.0.0.1:8081 -t <installDir>/public scripts/qa/router.php
 * Mirrors EspoCRM's public/web.config & .htaccess rewrite rules for /api/v1/, /portal/, and /client/.
 */

$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$uriPath = (string) (parse_url($requestUri, PHP_URL_PATH) ?: '/');
$decodedUriPath = rawurldecode($uriPath);

if (
    str_contains($uriPath, '..')
    || str_contains($decodedUriPath, '..')
    || str_contains($uriPath, "\0")
    || str_contains($decodedUriPath, "\0")
) {
    http_response_code(400);
    echo 'Bad Request';

    return true;
}

$isDeniedConfigPath = static function (string $path): bool {
    $normalized = str_replace('\\', '/', $path);
    $trimmed = rtrim($normalized, '/');
    $base = strtolower(basename($trimmed));
    $base = explode(':', $base, 2)[0];
    $base = rtrim($base, ". \t\r\n");

    return $base === 'web.config' || $base === '.htaccess';
};

if ($isDeniedConfigPath($uriPath) || $isDeniedConfigPath($decodedUriPath)) {
    http_response_code(403);
    echo 'Forbidden';

    return true;
}

if (isset($_SERVER['HTTP_AUTHORIZATION']) && !isset($_SERVER['HTTP_ESPO_CGI_AUTH'])) {
    $_SERVER['HTTP_ESPO_CGI_AUTH'] = $_SERVER['HTTP_AUTHORIZATION'];
}

$cwd = getcwd() ?: '.';
$docRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? $cwd)) ?: $cwd;
$appRoot = dirname($docRoot);

$dispatch = static function (string $scriptName, string $targetPath): bool {
    if (!is_file($targetPath)) {
        http_response_code(404);
        echo 'Not Found';

        return true;
    }

    $_SERVER['SCRIPT_NAME'] = $scriptName;
    $_SERVER['SCRIPT_FILENAME'] = $targetPath;
    chdir(dirname($targetPath));

    require $targetPath;

    return true;
};

if (preg_match('#^/api/v1/portal-access(?:/|$)#', $uriPath) === 1) {
    return $dispatch(
        '/api/v1/portal-access/index.php',
        $docRoot . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'portal-access' . DIRECTORY_SEPARATOR . 'index.php'
    );
}

if (preg_match('#^/api/v1(?:/|$)#', $uriPath) === 1) {
    return $dispatch(
        '/api/v1/index.php',
        $docRoot . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'index.php'
    );
}

if (preg_match('#^/portal(?:/|$)#', $uriPath) === 1) {
    return $dispatch(
        '/portal/index.php',
        $docRoot . DIRECTORY_SEPARATOR . 'portal' . DIRECTORY_SEPARATOR . 'index.php'
    );
}

if (preg_match('#^/oauth(?:/|$)#', $uriPath) === 1) {
    return $dispatch(
        '/oauth/index.php',
        $docRoot . DIRECTORY_SEPARATOR . 'oauth' . DIRECTORY_SEPARATOR . 'index.php'
    );
}

if (preg_match('#^/\.well-known(?:/|$)#', $uriPath) === 1) {
    return $dispatch(
        '/.well-known/index.php',
        $docRoot . DIRECTORY_SEPARATOR . '.well-known' . DIRECTORY_SEPARATOR . 'index.php'
    );
}

$decodedClientPath = str_replace('\\', '/', $decodedUriPath);
if (str_starts_with($decodedClientPath, '/client/')) {
    $clientBase = realpath($appRoot . DIRECTORY_SEPARATOR . 'client');
    $candidate = realpath($appRoot . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $decodedUriPath));
    $clientPrefix = $clientBase !== false ? rtrim($clientBase, '\\/') . DIRECTORY_SEPARATOR : null;

    if (
        $clientPrefix !== null
        && $candidate !== false
        && str_starts_with($candidate, $clientPrefix)
        && is_file($candidate)
    ) {
        $candBase = strtolower(basename($candidate));
        if ($candBase === 'web.config' || $candBase === '.htaccess') {
            http_response_code(403);
            echo 'Forbidden';

            return true;
        }
        $ext = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
        $mimeMap = [
            'js' => 'application/javascript; charset=utf-8',
            'css' => 'text/css; charset=utf-8',
            'json' => 'application/json; charset=utf-8',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'ico' => 'image/x-icon',
            'tpl' => 'text/plain; charset=utf-8',
            'woff2' => 'font/woff2',
        ];
        if (isset($mimeMap[$ext])) {
            header('Content-Type: ' . $mimeMap[$ext]);
        }
        readfile($candidate);

        return true;
    }

    http_response_code(404);
    echo 'Not Found';

    return true;
}

$docRootPrefix = rtrim($docRoot, '\\/') . DIRECTORY_SEPARATOR;
$staticPath = realpath($docRoot . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $decodedUriPath));
if (
    $staticPath !== false
    && str_starts_with($staticPath, $docRootPrefix)
    && is_file($staticPath)
) {
    $staticBase = strtolower(basename($staticPath));
    if ($staticBase === 'web.config' || $staticBase === '.htaccess') {
        http_response_code(403);
        echo 'Forbidden';

        return true;
    }

    return false;
}

return $dispatch('/index.php', $docRoot . DIRECTORY_SEPARATOR . 'index.php');
