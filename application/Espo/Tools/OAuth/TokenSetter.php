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

namespace Espo\Tools\OAuth;

use Espo\Core\Field\DateTime;
use Espo\Core\Utils\Crypt;
use Espo\Entities\OAuthAccount;
use League\OAuth2\Client\Token\AccessTokenInterface;
use UnexpectedValueException;

/**
 * @internal
 */
class TokenSetter
{
    /**
     * Maximum MySQL/MariaDB DATETIME timestamp (9999-12-31 23:59:59 UTC).
     */
    private const int MAX_EXPIRES_TIMESTAMP = 253402300799;

    public function __construct(
        private Crypt $crypt,
    ) {}

    /**
     * @throws UnexpectedValueException
     */
    public function set(
        OAuthAccount $account,
        AccessTokenInterface $tokens,
        bool $keepExistingRefreshToken = false,
    ): void {
        /** @var mixed $rawAccessToken */
        $rawAccessToken = $tokens->getToken();

        if (!is_string($rawAccessToken) || $rawAccessToken === '') {
            throw new UnexpectedValueException("Invalid access token.");
        }

        /** @var mixed $rawRefreshToken */
        $rawRefreshToken = $tokens->getRefreshToken();

        if ($rawRefreshToken !== null && !is_string($rawRefreshToken)) {
            throw new UnexpectedValueException("Invalid refresh token.");
        }

        /** @var mixed $rawExpires */
        $rawExpires = $tokens->getExpires();

        if ($rawExpires !== null && !is_int($rawExpires) && !is_float($rawExpires)) {
            throw new UnexpectedValueException("Invalid expires value.");
        }

        $expiresTimestamp = null;

        if (is_int($rawExpires) && $rawExpires > 0 && $rawExpires <= self::MAX_EXPIRES_TIMESTAMP) {
            $expiresTimestamp = $rawExpires;
        } elseif (
            is_float($rawExpires) &&
            is_finite($rawExpires) &&
            $rawExpires >= 1.0 &&
            $rawExpires <= (float) self::MAX_EXPIRES_TIMESTAMP
        ) {
            $expiresTimestamp = (int) floor($rawExpires);
        }

        $expires = $expiresTimestamp !== null ?
            DateTime::fromTimestamp($expiresTimestamp) :
            null;

        $accessToken = $this->crypt->encrypt($rawAccessToken);

        $account->setAccessToken($accessToken);

        if ($rawRefreshToken !== null && $rawRefreshToken !== '') {
            $account->setRefreshToken($this->crypt->encrypt($rawRefreshToken));
        } elseif (!$keepExistingRefreshToken) {
            $account->setRefreshToken(null);
        }

        $account->setExpiresAt($expires);
    }
}
