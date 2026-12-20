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

$requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$rawPath = explode('#', explode('?', $requestUri, 2)[0], 2)[0];
$decodedRawPath = rawurldecode($rawPath);
$isHeadRequest = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD';

$sendError = static function (int $statusCode, string $body) use ($isHeadRequest): bool {
    http_response_code($statusCode);
    if (!$isHeadRequest) {
        echo $body;
    }

    return true;
};

$isDeniedConfigPath = static function (string $path): bool {
    $normalized = str_replace('\\', '/', $path);
    $trimmed = rtrim($normalized, '/');
    $base = strtolower(basename($trimmed));
    $base = explode(':', $base, 2)[0];
    $base = rtrim($base, ". \t\r\n");

    return $base === 'web.config' || $base === '.htaccess';
};

if (
    str_contains($rawPath, '..')
    || str_contains($decodedRawPath, '..')
    || preg_match('/[\x00-\x1F\x7F]/', $requestUri) === 1
    || preg_match('/[\x00-\x1F\x7F]/', $rawPath) === 1
    || preg_match('/[\x00-\x1F\x7F]/', $decodedRawPath) === 1
    || ($requestUri !== '' && !str_starts_with($requestUri, '/'))
) {
    return $sendError(400, 'Bad Request');
}

if ($isDeniedConfigPath($rawPath) || $isDeniedConfigPath($decodedRawPath)) {
    return $sendError(403, 'Forbidden');
}

$normRawPath = str_replace('\\', '/', $rawPath);
$normDecodedRawPath = str_replace('\\', '/', $decodedRawPath);
$hasDisallowedPathSegment = static function (string $path): bool {
    return str_contains($path, '//')
        || str_contains($path, '/./')
        || str_ends_with($path, '/.')
        || $path === '.';
};

$parsedPath = $rawPath === '' ? '/' : parse_url('http://localhost' . $requestUri, PHP_URL_PATH);
if (
    $hasDisallowedPathSegment($normRawPath)
    || $hasDisallowedPathSegment($normDecodedRawPath)
    || ($rawPath !== '' && (!is_string($parsedPath) || $parsedPath === ''))
) {
    return $sendError(400, 'Bad Request');
}

$uriPath = is_string($parsedPath) && $parsedPath !== '' ? $parsedPath : '/';
$decodedUriPath = rawurldecode($uriPath);

if (
    str_contains($uriPath, '..')
    || str_contains($decodedUriPath, '..')
    || str_contains($uriPath, "\0")
    || str_contains($decodedUriPath, "\0")
) {
    return $sendError(400, 'Bad Request');
}

if ($isDeniedConfigPath($uriPath) || $isDeniedConfigPath($decodedUriPath)) {
    return $sendError(403, 'Forbidden');
}

if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
    $_SERVER['HTTP_ESPO_CGI_AUTH'] = $_SERVER['HTTP_AUTHORIZATION'];
} else {
    unset($_SERVER['HTTP_ESPO_CGI_AUTH']);
}

$cwd = getcwd() ?: '.';
$docRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? $cwd)) ?: $cwd;
$appRoot = dirname($docRoot);

$dispatch = static function (string $scriptName, string $targetPath) use ($sendError): bool {
    if (!is_file($targetPath)) {
        return $sendError(404, 'Not Found');
    }

    $_SERVER['SCRIPT_NAME'] = $scriptName;
    $_SERVER['SCRIPT_FILENAME'] = $targetPath;
    chdir(dirname($targetPath));

    require $targetPath;

    return true;
};

$isWindowsFs = PHP_OS_FAMILY === 'Windows';
$routeFlags = $isWindowsFs ? 'i' : '';
$decodedNormPath = str_replace('\\', '/', $decodedUriPath);

if (preg_match('#^/api/v1/portal-access(?:/|\z)#' . $routeFlags, $decodedNormPath) === 1) {
    return $dispatch(
        '/api/v1/portal-access/index.php',
        $docRoot . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'portal-access' . DIRECTORY_SEPARATOR . 'index.php'
    );
}

if (preg_match('#^/api/v1(?:/|\z)#' . $routeFlags, $decodedNormPath) === 1) {
    return $dispatch(
        '/api/v1/index.php',
        $docRoot . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'index.php'
    );
}

if (preg_match('#^/portal/oauth-callback\.php\z#' . $routeFlags, $decodedNormPath) === 1) {
    return $dispatch(
        '/portal/oauth-callback.php',
        $docRoot . DIRECTORY_SEPARATOR . 'portal' . DIRECTORY_SEPARATOR . 'oauth-callback.php'
    );
}

if (preg_match('#^/oauth-callback\.php\z#' . $routeFlags, $decodedNormPath) === 1) {
    return $dispatch(
        '/oauth-callback.php',
        $docRoot . DIRECTORY_SEPARATOR . 'oauth-callback.php'
    );
}

if (preg_match('#^/install(?:/|/index\.php)?\z#' . $routeFlags, $decodedNormPath) === 1) {
    return $dispatch(
        '/install/index.php',
        $docRoot . DIRECTORY_SEPARATOR . 'install' . DIRECTORY_SEPARATOR . 'index.php'
    );
}

if (preg_match('#^/portal(?:/|\z)#' . $routeFlags, $decodedNormPath) === 1) {
    return $dispatch(
        '/portal/index.php',
        $docRoot . DIRECTORY_SEPARATOR . 'portal' . DIRECTORY_SEPARATOR . 'index.php'
    );
}

if (preg_match('#^/oauth(?:/|\z)#' . $routeFlags, $decodedNormPath) === 1) {
    return $dispatch(
        '/oauth/index.php',
        $docRoot . DIRECTORY_SEPARATOR . 'oauth' . DIRECTORY_SEPARATOR . 'index.php'
    );
}

if (preg_match('#^/\.well-known(?:/|\z)#' . $routeFlags, $decodedNormPath) === 1) {
    return $dispatch(
        '/.well-known/index.php',
        $docRoot . DIRECTORY_SEPARATOR . '.well-known' . DIRECTORY_SEPARATOR . 'index.php'
    );
}

if (preg_match('#^/index\.php\z#' . $routeFlags, $decodedNormPath) === 1) {
    return $dispatch('/index.php', $docRoot . DIRECTORY_SEPARATOR . 'index.php');
}

$isClientRoute = $isWindowsFs
    ? (stripos($decodedNormPath, '/client/') === 0)
    : str_starts_with($decodedNormPath, '/client/');
if ($isClientRoute) {
    $clientRelPath = trim(substr($decodedNormPath, strlen('/client/')), '/');
    $clientSegments = $clientRelPath === '' ? [] : explode('/', $clientRelPath);
    foreach ($clientSegments as $seg) {
        if (str_starts_with($seg, '.')) {
            return $sendError(403, 'Forbidden');
        }
    }
    $clientLeafRaw = $clientSegments !== [] ? $clientSegments[count($clientSegments) - 1] : '';
    $clientLeafSanitized = rtrim(explode(':', strtolower($clientLeafRaw), 2)[0], ". \t\r\n");
    $clientLeafExt = strtolower((string) pathinfo($clientLeafSanitized, PATHINFO_EXTENSION));
    if (in_array($clientLeafExt, ['php', 'phtml', 'phar', 'inc'], true)) {
        return $sendError(403, 'Forbidden');
    }

    $clientBase = realpath($appRoot . DIRECTORY_SEPARATOR . 'client');
    $candidate = realpath($appRoot . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $decodedNormPath));
    $clientPrefix = $clientBase !== false ? rtrim($clientBase, '\\/') . DIRECTORY_SEPARATOR : null;
    $candidateUnderClient = $clientPrefix !== null
        && $candidate !== false
        && ($isWindowsFs ? stripos($candidate, $clientPrefix) === 0 : str_starts_with($candidate, $clientPrefix));

    if (
        $candidateUnderClient
        && is_file($candidate)
    ) {
        $candBase = strtolower(basename($candidate));
        $candExt = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
        if (
            $candBase === 'web.config'
            || $candBase === '.htaccess'
            || str_starts_with($candBase, '.')
            || in_array($candExt, ['php', 'phtml', 'phar', 'inc'], true)
        ) {
            return $sendError(403, 'Forbidden');
        }
        $ext = $candExt;
        $mimeMap = [
            'js' => 'application/javascript; charset=utf-8',
            'css' => 'text/css; charset=utf-8',
            'json' => 'application/json; charset=utf-8',
            'map' => 'application/json; charset=utf-8',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'ico' => 'image/x-icon',
            'tpl' => 'text/plain; charset=utf-8',
            'txt' => 'text/plain; charset=utf-8',
            'woff2' => 'font/woff2',
            'woff' => 'font/woff',
            'ttf' => 'font/ttf',
            'eot' => 'application/vnd.ms-fontobject',
            'ogg' => 'audio/ogg',
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
        ];
        header('Content-Type: ' . ($mimeMap[$ext] ?? 'application/octet-stream'));
        $size = filesize($candidate);
        if (is_int($size)) {
            header('Content-Length: ' . $size);
        }
        if (!$isHeadRequest) {
            readfile($candidate);
        }

        return true;
    }

    return $sendError(404, 'Not Found');
}

$publicRelPath = trim($decodedNormPath, '/');
$publicSegments = $publicRelPath === '' ? [] : explode('/', $publicRelPath);
foreach ($publicSegments as $pubSeg) {
    if (str_starts_with($pubSeg, '.')) {
        return $sendError(403, 'Forbidden');
    }
}
$publicLeafRaw = $publicSegments !== [] ? $publicSegments[count($publicSegments) - 1] : '';
$publicLeafSanitized = rtrim(explode(':', strtolower($publicLeafRaw), 2)[0], ". \t\r\n");
$publicLeafExt = strtolower((string) pathinfo($publicLeafSanitized, PATHINFO_EXTENSION));
if (in_array($publicLeafExt, ['php', 'phtml', 'phar', 'inc'], true)) {
    return $sendError(403, 'Forbidden');
}

$docRootPrefix = rtrim($docRoot, '\\/') . DIRECTORY_SEPARATOR;
$staticPath = realpath($docRoot . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $decodedNormPath));
$staticUnderDocRoot = $staticPath !== false
    && ($isWindowsFs ? stripos($staticPath, $docRootPrefix) === 0 : str_starts_with($staticPath, $docRootPrefix));
if (
    $staticUnderDocRoot
    && is_file($staticPath)
) {
    $staticBase = strtolower(basename($staticPath));
    $staticExt = strtolower(pathinfo($staticPath, PATHINFO_EXTENSION));
    if (
        $staticBase === 'web.config'
        || $staticBase === '.htaccess'
        || str_starts_with($staticBase, '.')
        || in_array($staticExt, ['php', 'phtml', 'phar', 'inc'], true)
    ) {
        return $sendError(403, 'Forbidden');
    }

    if ($staticExt !== 'php') {
        return false;
    }
}

return $dispatch('/index.php', $docRoot . DIRECTORY_SEPARATOR . 'index.php');
