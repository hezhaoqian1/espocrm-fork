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

    public function testSetHandlesFractionalOverflowingAndOutOfRangeExpiresSafely(): void
    {
        $setter = new TokenSetter($this->createCryptMock());

        // 1. Fractional expires_in (e.g. 3599.5) produces float timestamp -> must floor cleanly without E_DEPRECATED
        $capturedDateTime = null;
        $accountFractional = $this->createMock(OAuthAccount::class);
        $accountFractional->expects($this->once())->method('setAccessToken')->with('enc:frac-at');
        $accountFractional->expects($this->once())->method('setExpiresAt')
            ->with($this->callback(static function (mixed $v) use (&$capturedDateTime): bool {
                $capturedDateTime = $v;

                return $v instanceof DateTime;
            }));

        $deprecationTriggered = false;
        set_error_handler(static function (int $errno) use (&$deprecationTriggered): bool {
            if ($errno === E_DEPRECATED) {
                $deprecationTriggered = true;

                return true;
            }

            return false;
        });

        try {
            $setter->set($accountFractional, new AccessToken([
                'access_token' => 'frac-at',
                'expires_in' => 3599.5,
            ]), true);
        } finally {
            restore_error_handler();
        }

        $this->assertFalse($deprecationTriggered, 'Fractional expires_in must not trigger PHP E_DEPRECATED.');
        $this->assertInstanceOf(DateTime::class, $capturedDateTime);

        // 2. Overflowing float sentinel (1e20) & millisecond timestamp (1765315200000 > MySQL 9999-12-31 max 253402300799)
        foreach (
            [
                new AccessToken(['access_token' => 'inf-at', 'expires_in' => 1e20]),
                new AccessToken(['access_token' => 'ms-at', 'expires' => 1765315200000]),
            ] as $idx => $token
        ) {
            $account = $this->createMock(OAuthAccount::class);
            $account->expects($this->once())->method('setAccessToken');
            $account->expects($this->once())->method('setExpiresAt')->with(null);

            $setter->set($account, $token, true);
            $this->addToAssertionCount(1);
            unset($idx);
        }

        // 3. Non-numeric expires (corrupted implementation) -> UnexpectedValueException without mutating account
        $badTokens = new class ('valid-at') implements AccessTokenInterface {
            public function __construct(private string $token) {}

            public function getToken(): string
            {
                return $this->token;
            }

            public function getRefreshToken(): ?string
            {
                return null;
            }

            /** @phpstan-ignore method.childReturnType */
            public function getExpires()
            {
                return 'not-a-timestamp';
            }

            public function hasExpired(): bool
            {
                return false;
            }

            public function getValues(): array
            {
                return [];
            }

            public function __toString(): string
            {
                return $this->token;
            }

            public function jsonSerialize(): array
            {
                return [];
            }
        };

        $accountUntouched = $this->createMock(OAuthAccount::class);
        $accountUntouched->expects($this->never())->method('setAccessToken');
        $accountUntouched->expects($this->never())->method('setExpiresAt');

        $this->expectException(UnexpectedValueException::class);
        $setter->set($accountUntouched, $badTokens, true);
    }
}
