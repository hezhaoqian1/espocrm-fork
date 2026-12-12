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

namespace Espo\Tools\UserSecurity\Password\Recovery;

use const FILTER_VALIDATE_URL;

/**
 * @internal
 */
class UrlValidatorUtil
{
    public static function validate(string $url, string $siteUrl): bool
    {
        if ($url === '' || $siteUrl === '') {
            return false;
        }

        if (
            str_contains($url, '\\') ||
            str_contains($siteUrl, '\\') ||
            preg_match('/[<>"\'\x00-\x1F\x7F\s]/', $url) === 1 ||
            preg_match('/[\x00-\x1F\x7F\s]/', $siteUrl) === 1
        ) {
            return false;
        }

        if (!filter_var($url, FILTER_VALIDATE_URL) || !filter_var($siteUrl, FILTER_VALIDATE_URL)) {
            return false;
        }

        $urlParts = parse_url($url);
        $siteParts = parse_url($siteUrl);

        if (!is_array($urlParts) || !is_array($siteParts)) {
            return false;
        }

        if (
            isset($urlParts['user']) ||
            isset($urlParts['pass']) ||
            isset($siteParts['user']) ||
            isset($siteParts['pass'])
        ) {
            return false;
        }

        $urlScheme = isset($urlParts['scheme']) ? strtolower($urlParts['scheme']) : '';
        $siteScheme = isset($siteParts['scheme']) ? strtolower($siteParts['scheme']) : '';

        if (!in_array($urlScheme, ['http', 'https'], true) || $urlScheme !== $siteScheme) {
            return false;
        }

        $urlHost = isset($urlParts['host']) ? strtolower($urlParts['host']) : '';
        $siteHost = isset($siteParts['host']) ? strtolower($siteParts['host']) : '';

        if ($urlHost === '' || $urlHost !== $siteHost) {
            return false;
        }

        $defaultPort = $urlScheme === 'https' ? 443 : 80;
        $urlPort = $urlParts['port'] ?? $defaultPort;
        $sitePort = $siteParts['port'] ?? $defaultPort;

        if ($urlPort !== $sitePort) {
            return false;
        }

        $urlPath = $urlParts['path'] ?? '';
        $sitePath = rtrim($siteParts['path'] ?? '', '/');

        if (self::hasUnsafePathSegments($urlPath)) {
            return false;
        }

        if ($sitePath !== '' && $urlPath !== $sitePath && !str_starts_with($urlPath, $sitePath . '/')) {
            return false;
        }

        return true;
    }

    private static function hasUnsafePathSegments(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        $decodedPath = rawurldecode($path);

        if (
            str_contains($decodedPath, '\\') ||
            preg_match('/[\x00-\x1F\x7F]/', $decodedPath) === 1
        ) {
            return true;
        }

        foreach ([$path, $decodedPath] as $candidate) {
            foreach (explode('/', $candidate) as $segment) {
                if ($segment === '.' || $segment === '..') {
                    return true;
                }
            }
        }

        return false;
    }
}
