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

namespace tests\unit\Espo\Tools\OAuth;

use Espo\Core\Field\DateTime;
use Espo\Core\Utils\Crypt;
use Espo\Entities\OAuthAccount;
use Espo\Tools\OAuth\TokenSetter;
use League\OAuth2\Client\Token\AccessToken;
use League\OAuth2\Client\Token\AccessTokenInterface;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class TokenSetterTest extends TestCase
{
    private function createCryptMock(): Crypt
    {
        $crypt = $this->createMock(Crypt::class);
        $crypt->method('encrypt')->willReturnCallback(fn (string $v): string => 'enc:' . $v);

        return $crypt;
    }

    public function testSetInitialConnectClearsStaleRefreshTokenWhenOmitted(): void
    {
        $setter = new TokenSetter($this->createCryptMock());

        $account = $this->createMock(OAuthAccount::class);
        $account->expects($this->once())->method('setAccessToken')->with('enc:new-access');
        $account->expects($this->once())->method('setRefreshToken')->with(null);
        $account->expects($this->once())->method('setExpiresAt')->with($this->isInstanceOf(DateTime::class));

        $tokens = new AccessToken([
            'access_token' => 'new-access',
            'expires_in' => 3600,
        ]);

        // Test 2-arg default ($preserveRefreshToken defaults to false)
        $setter->set($account, $tokens);
    }

    public function testSetRefreshPreservesExistingRefreshTokenWhenOmittedByIdp(): void
    {
        $setter = new TokenSetter($this->createCryptMock());

        $account = $this->createMock(OAuthAccount::class);
        $account->expects($this->once())->method('setAccessToken')->with('enc:refreshed-access');
        $account->expects($this->never())->method('setRefreshToken');
        $account->expects($this->once())->method('setExpiresAt')->with($this->isInstanceOf(DateTime::class));

        $tokens = new AccessToken([
            'access_token' => 'refreshed-access',
            'expires_in' => 3600,
        ]);

        $setter->set($account, $tokens, true);
    }

    public function testSetRefreshRotatesRefreshTokenWhenProvided(): void
    {
        $setter = new TokenSetter($this->createCryptMock());

        $account = $this->createMock(OAuthAccount::class);
        $account->expects($this->once())->method('setAccessToken')->with('enc:refreshed-access');
        $account->expects($this->once())->method('setRefreshToken')->with('enc:rotated-refresh');
        $account->expects($this->once())->method('setExpiresAt')->with($this->isInstanceOf(DateTime::class));

        $tokens = new AccessToken([
            'access_token' => 'refreshed-access',
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 3600,
        ]);

        $setter->set($account, $tokens, true);
    }

    public function testSetZeroExpiresInSetsNullExpiresAtNotEpoch1970(): void
    {
        $setter = new TokenSetter($this->createCryptMock());

        $account = $this->createMock(OAuthAccount::class);
        $account->expects($this->once())->method('setAccessToken')->with('enc:non-expiring');
        $account->expects($this->once())->method('setExpiresAt')->with(null);

        $tokens = new AccessToken([
            'access_token' => 'non-expiring',
            'expires_in' => 0,
        ]);

        $setter->set($account, $tokens, true);
    }

    public function testSetOmittedOrNegativeExpiresSetsNullExpiresAt(): void
    {
        $setter = new TokenSetter($this->createCryptMock());

        // Omitted expires
        $account1 = $this->createMock(OAuthAccount::class);
        $account1->expects($this->once())->method('setExpiresAt')->with(null);
        $setter->set($account1, new AccessToken(['access_token' => 'no-exp']), true);

        // Negative Unix timestamp (passed via AccessTokenInterface mock because
        // AccessToken::__construct adds time() to small integer 'expires' values)
        $negTokens = $this->createMock(AccessTokenInterface::class);
        $negTokens->method('getToken')->willReturn('neg-exp');
        $negTokens->method('getRefreshToken')->willReturn(null);
        $negTokens->method('getExpires')->willReturn(-10);

        $account2 = $this->createMock(OAuthAccount::class);
        $account2->expects($this->once())->method('setAccessToken')->with('enc:neg-exp');
        $account2->expects($this->once())->method('setExpiresAt')->with(null);
        $setter->set($account2, $negTokens, true);
    }

    public function testSetRejectsNonStringAccessTokenAndNonStringRefreshToken(): void
    {
        $setter = new TokenSetter($this->createCryptMock());

        $badPayloads = [
            ['access_token' => ['array-token']],
            ['access_token' => 12345],
            ['access_token' => 'valid-at', 'refresh_token' => true],
            ['access_token' => 'valid-at', 'refresh_token' => ['array-rt']],
        ];

        foreach ($badPayloads as $idx => $payload) {
            $account = $this->createMock(OAuthAccount::class);
            $account->expects($this->never())->method('setAccessToken');
            $account->expects($this->never())->method('setRefreshToken');

            $caught = false;

            try {
                $setter->set($account, new AccessToken($payload), true);
            } catch (UnexpectedValueException) {
                $caught = true;
            }

            $this->assertTrue($caught, "Malformed token payload #$idx must throw UnexpectedValueException.");
        }
    }
}
