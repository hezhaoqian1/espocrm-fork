<?php

declare(strict_types=1);

/**
 * Router script for PHP's built-in development server (strictly bound to 127.0.0.1).
 * Emulates EspoCRM's .htaccess + public/ routing without exposing internal directories.
 */

$repoRoot = realpath(dirname(__DIR__, 2));
if ($repoRoot === false) {
    http_response_code(500);
    echo 'Internal Server Error';
    return true;
}

$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
if (str_starts_with($requestUri, '//')) {
    http_response_code(400);
    echo 'Bad Request';
    return true;
}

$rawPath = parse_url($requestUri, PHP_URL_PATH);
if ($rawPath === false) {
    http_response_code(400);
    echo 'Bad Request';
    return true;
}
if (!is_string($rawPath) || $rawPath === '') {
    $rawPath = '/';
}

$decodedPath = rawurldecode($rawPath);
if (
    preg_match('/[\x00-\x1F\x7F\\\\]/', $decodedPath)
    || preg_match('#(^|/)\.\.(/|$)#', $decodedPath)
) {
    http_response_code(400);
    echo 'Bad Request';
    return true;
}

// Forward Authorization header to HTTP_ESPO_CGI_AUTH (matching .htaccess behavior)
if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
    $_SERVER['HTTP_ESPO_CGI_AUTH'] = $_SERVER['HTTP_AUTHORIZATION'];
}

// Block direct access to internal directories, web.config, and dotfiles (except /.well-known/)
if (
    preg_match('#^/(data|application|custom|vendor|dev|tests|build|node_modules|frontend|js|schema|upgrades|docs|public|html|bin)(/|$)#i', $decodedPath)
    || preg_match('#(^|/)web\.config(/|$)#i', $decodedPath)
    || (!str_starts_with($decodedPath, '/.well-known/') && preg_match('#/\.#', $decodedPath))
) {
    http_response_code(403);
    echo 'Forbidden';
    return true;
}

$isWithinBase = static function (string $realFile, string $realBase): bool {
    $prefix = $realBase . DIRECTORY_SEPARATOR;
    if (DIRECTORY_SEPARATOR === '\\') {
        return str_starts_with(strtolower($realFile), strtolower($prefix));
    }
    return str_starts_with($realFile, $prefix);
};

$hasUnsafeWindowsStaticSegment = static function (string $path): bool {
    return str_contains($path, ':') || (bool) preg_match('#[.\s](/|$)#', $path);
};

$blockedStaticExts = ['php', 'phtml', 'pht', 'phar', 'inc', 'htaccess', 'ini', 'config'];

$dispatchPhp = static function (string $relativeScript, string $virtualScriptName) use ($repoRoot): bool {
    $targetFile = $repoRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativeScript);
    if (!is_file($targetFile)) {
        http_response_code(404);
        echo 'Not Found';
        return true;
    }

    $_SERVER['SCRIPT_FILENAME'] = $targetFile;
    $_SERVER['SCRIPT_NAME'] = $virtualScriptName;
    $_SERVER['PHP_SELF'] = $virtualScriptName;

    chdir(dirname($targetFile));
    require $targetFile;
    return true;
};

$serveStaticFile = static function (string $baseDir, string $relativePath) use ($isWithinBase, $hasUnsafeWindowsStaticSegment, $blockedStaticExts): bool {
    $trimmed = ltrim($relativePath, '/');
    if ($trimmed === '' || preg_match('#(^|/)\.#', $trimmed) || $hasUnsafeWindowsStaticSegment($trimmed)) {
        return false;
    }

    $realBase = realpath($baseDir);
    if ($realBase === false) {
        return false;
    }

    $candidate = $baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $trimmed);
    $realFile = realpath($candidate);
    if (
        $realFile === false
        || !is_file($realFile)
        || !$isWithinBase($realFile, $realBase)
    ) {
        return false;
    }

    $ext = strtolower(pathinfo($realFile, PATHINFO_EXTENSION));
    if (in_array($ext, $blockedStaticExts, true)) {
        http_response_code(403);
        echo 'Forbidden';
        return true;
    }

    $mimeMap = [
        'js'    => 'application/javascript; charset=utf-8',
        'mjs'   => 'application/javascript; charset=utf-8',
        'css'   => 'text/css; charset=utf-8',
        'html'  => 'text/html; charset=utf-8',
        'json'  => 'application/json; charset=utf-8',
        'map'   => 'application/json; charset=utf-8',
        'svg'   => 'image/svg+xml',
        'png'   => 'image/png',
        'jpg'   => 'image/jpeg',
        'jpeg'  => 'image/jpeg',
        'gif'   => 'image/gif',
        'ico'   => 'image/x-icon',
        'webp'  => 'image/webp',
        'woff'  => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf'   => 'font/ttf',
        'eot'   => 'application/vnd.ms-fontobject',
        'otf'   => 'font/otf',
        'tpl'   => 'text/plain; charset=utf-8',
        'txt'   => 'text/plain; charset=utf-8',
        'mp3'   => 'audio/mpeg',
        'ogg'   => 'audio/ogg',
        'wav'   => 'audio/wav',
    ];

    header('Content-Type: ' . ($mimeMap[$ext] ?? 'application/octet-stream'));
    header('Content-Length: ' . (string) filesize($realFile));
    readfile($realFile);
    return true;
};

// 1. Static client assets (/client/*) — verified inside repo/client and non-PHP
if (str_starts_with($decodedPath, '/client/')) {
    if ($hasUnsafeWindowsStaticSegment($decodedPath)) {
        http_response_code(404);
        echo 'Not Found';
        return true;
    }

    $clientBase = realpath($repoRoot . DIRECTORY_SEPARATOR . 'client');
    $clientFile = realpath($repoRoot . str_replace('/', DIRECTORY_SEPARATOR, $decodedPath));
    if (
        $clientBase !== false
        && $clientFile !== false
        && is_file($clientFile)
        && $isWithinBase($clientFile, $clientBase)
    ) {
        $ext = strtolower(pathinfo($clientFile, PATHINFO_EXTENSION));
        if (in_array($ext, $blockedStaticExts, true)) {
            http_response_code(403);
            echo 'Forbidden';
            return true;
        }
        return false; // Let PHP built-in server serve verified static asset
    }

    http_response_code(404);
    echo 'Not Found';
    return true;
}

// 2. Portal API (/api/v1/portal-access/*)
if ($decodedPath === '/api/v1/portal-access' || str_starts_with($decodedPath, '/api/v1/portal-access/')) {
    return $dispatchPhp('public/api/v1/portal-access/index.php', '/api/v1/portal-access/index.php');
}

// 3. Main REST API (/api/v1/*)
if ($decodedPath === '/api/v1' || str_starts_with($decodedPath, '/api/v1/')) {
    return $dispatchPhp('public/api/v1/index.php', '/api/v1/index.php');
}

// 4. Portal routes (/portal/*)
if ($decodedPath === '/portal/oauth-callback.php') {
    return $dispatchPhp('public/portal/oauth-callback.php', '/portal/oauth-callback.php');
}
if ($decodedPath === '/portal') {
    header('Location: /portal/', true, 301);
    return true;
}
if (str_starts_with($decodedPath, '/portal/')) {
    return $dispatchPhp('public/portal/index.php', '/portal/index.php');
}

// 5. OAuth endpoints (/oauth/* and /oauth-callback.php)
if ($decodedPath === '/oauth' || str_starts_with($decodedPath, '/oauth/')) {
    return $dispatchPhp('public/oauth/index.php', '/oauth/index.php');
}
if ($decodedPath === '/oauth-callback.php') {
    return $dispatchPhp('public/oauth-callback.php', '/oauth-callback.php');
}

// 6. Well-known OAuth metadata (/.well-known/*)
if (str_starts_with($decodedPath, '/.well-known/')) {
    return $dispatchPhp('public/.well-known/index.php', '/.well-known/index.php');
}

// 7. Installer (/install/*)
if ($decodedPath === '/install') {
    header('Location: /install/', true, 301);
    return true;
}
if (str_starts_with($decodedPath, '/install/')) {
    $subPath = substr($decodedPath, strlen('/install/'));
    if ($subPath === '' || $subPath === 'index.php') {
        return $dispatchPhp('public/install/index.php', '/install/index.php');
    }
    if ($serveStaticFile($repoRoot . '/public/install', $subPath)) {
        return true;
    }
    http_response_code(404);
    echo 'Not Found';
    return true;
}

// 8. robots.txt
if ($decodedPath === '/robots.txt') {
    if ($serveStaticFile($repoRoot . '/public', 'robots.txt')) {
        return true;
    }
}

// 9. Main SPA & EntryPoint (/ or /index.php)
if ($decodedPath === '/' || $decodedPath === '/index.php') {
    return $dispatchPhp('public/index.php', '/index.php');
}

http_response_code(404);
echo 'Not Found';
return true;
