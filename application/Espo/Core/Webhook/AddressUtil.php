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

namespace Espo\Core\Webhook;

use Espo\Core\Utils\Config;

/**
 * @internal
 */
class AddressUtil
{
    public function __construct(
        private Config $config,
    ) {}

    /**
     * @internal
     */
    public function isAllowedUrl(string $url): bool
    {
        return $this->matchAllowedAddress($url) !== null;
    }

    /**
     * Returns the single normalized allowlisted `host:port` matching the URL, or null if not allowlisted.
     *
     * @internal
     */
    public function matchAllowedAddress(string $url): ?string
    {
        $parsed = self::parseValidUrl($url);

        if ($parsed === null) {
            return null;
        }

        $allowedAddressList = $this->getNormalizedAllowedAddressList();

        if ($allowedAddressList === []) {
            return null;
        }

        $address = $parsed['host'] . ':' . $parsed['port'];

        return in_array($address, $allowedAddressList, true) ? $address : null;
    }

    /**
     * @internal
     * @return string[]
     */
    public function getNormalizedAllowedAddressList(): array
    {
        $rawList = $this->config->get('webhookAllowedAddressList') ?? [];

        if (!is_array($rawList)) {
            return [];
        }

        $normalized = [];

        foreach ($rawList as $item) {
            if (!is_string($item)) {
                continue;
            }

            $trimmed = strtolower(trim($item));

            if ($trimmed === '') {
                continue;
            }

            $normalized[] = $trimmed;
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Validates a webhook URL (strictly http/https, no control chars, backslashes, or userinfo, valid port).
     *
     * @internal
     * @return ?array{scheme: string, host: string, port: int}
     */
    public static function parseValidUrl(string $url): ?array
    {
        if ($url === '' || trim($url) !== $url) {
            return null;
        }

        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $url) === 1) {
            return null;
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parts = parse_url($url);

        if (!is_array($parts)) {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : '';

        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }

        $host = $parts['host'] ?? null;

        if (
            !is_string($host) ||
            $host === '' ||
            str_contains($host, '@') ||
            preg_match('/[\s\x00-\x1F\x7F]/', $host) === 1
        ) {
            return null;
        }

        if (array_key_exists('port', $parts)) {
            $port = $parts['port'];

            if ($port < 1 || $port > 65535) {
                return null;
            }
        } else {
            $port = $scheme === 'https' ? 443 : 80;
        }

        return [
            'scheme' => $scheme,
            'host' => strtolower($host),
            'port' => $port,
        ];
    }
}
