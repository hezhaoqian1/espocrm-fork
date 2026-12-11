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

use Espo\Core\ApplicationState;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfigDataProvider;
use Espo\Core\Field\DateTime;
use Espo\Core\HookManager;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityFactory as CoreEntityFactory;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Repositories\CategoryTree;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Core\Utils\Config\SystemConfig;
use Espo\Core\Utils\Crypt;
use Espo\Core\Utils\DataCache;
use Espo\Core\Utils\Event\EventDispatcher;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\CurrencyRecord;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\OAuthAccount;
use Espo\Entities\OAuthProvider;
use Espo\Hooks\Email\NoteRemove;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Select;
use Espo\ORM\Relation\RelationsMap;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Currency\RateEntryProvider;
use Espo\Tools\Currency\SyncManager;
use Espo\Tools\OAuth\Exceptions\ProviderNotAvailable;
use Espo\Tools\OAuth\GenericProviderFactory;
use Espo\Tools\OAuth\TokenSetter;
use Espo\Tools\OAuth\TokensProvider;
use League\OAuth2\Client\Provider\GenericProvider;
use League\OAuth2\Client\Token\AccessToken;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use UnexpectedValueException;

class TokensProviderTest extends TestCase
{
    public function testOAuthTokensProviderFetchUsesTransactionManagerRunToPreventLeakOnError(): void
    {
        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->never())->method('start');
        $txManager->expects($this->never())->method('commit');
        $txManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(fn (callable $fn) => $fn());

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('where')->willReturnSelf();
        $selectBuilder->method('findOne')->willThrowException(new RuntimeException('DB read failure'));

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('forShare')->willReturn($selectBuilder);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(OAuthAccount::class)->willReturn($repo);

        $provider = new TokensProvider(
            $em,
            $this->createMock(GenericProviderFactory::class),
            $this->createMock(TokenSetter::class),
            $this->createMock(Crypt::class),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DB read failure');

        $provider->get('acc-1');
    }

    public function testOAuthTokensProviderRefreshLocksRowAndSkipsProviderWhenAlreadyRefreshedByPeer(): void
    {
        $expiredAt = DateTime::createNow()->modify('-5 minutes');
        $freshExpiresAt = DateTime::createNow()->modify('+1 hour');

        $providerEntity = $this->createMock(OAuthProvider::class);
        $providerEntity->method('isActive')->willReturn(true);

        $staleAccount = $this->createMock(OAuthAccount::class);
        $staleAccount->method('getId')->willReturn('oa-1');
        $staleAccount->method('getProvider')->willReturn($providerEntity);

        /** @var ?string $currentAccess */
        $currentAccess = 'enc-old-access';
        /** @var ?string $currentRefresh */
        $currentRefresh = 'enc-old-refresh';
        /** @var ?DateTime $currentExpires */
        $currentExpires = $expiredAt;

        $staleAccount->method('getAccessToken')->willReturnCallback(function () use (&$currentAccess): ?string {
            return $currentAccess;
        });
        $staleAccount->method('getRefreshToken')->willReturnCallback(function () use (&$currentRefresh): ?string {
            return $currentRefresh;
        });
        $staleAccount->method('getExpiresAt')->willReturnCallback(function () use (&$currentExpires): ?DateTime {
            return $currentExpires;
        });
        $staleAccount->method('setAccessToken')->willReturnCallback(function (?string $v) use (&$currentAccess, $staleAccount): OAuthAccount {
            $currentAccess = $v;

            return $staleAccount;
        });
        $staleAccount->method('setRefreshToken')->willReturnCallback(function (?string $v) use (&$currentRefresh, $staleAccount): OAuthAccount {
            $currentRefresh = $v;

            return $staleAccount;
        });
        $staleAccount->method('setExpiresAt')->willReturnCallback(function (?DateTime $v) use (&$currentExpires, $staleAccount): OAuthAccount {
            $currentExpires = $v;

            return $staleAccount;
        });

        // Fresh row read under FOR UPDATE was ALREADY refreshed by a concurrent worker!
        $freshAccount = $this->createMock(OAuthAccount::class);
        $freshAccount->method('getId')->willReturn('oa-1');
        $freshAccount->method('getProvider')->willReturn($providerEntity);
        $freshAccount->method('getAccessToken')->willReturn('enc-peer-new-access');
        $freshAccount->method('getRefreshToken')->willReturn('enc-peer-new-refresh');
        $freshAccount->method('getExpiresAt')->willReturn($freshExpiresAt);

        $shareSelect = $this->createMock(RDBSelectBuilder::class);
        $shareSelect->method('where')->willReturnSelf();
        $shareSelect->method('findOne')->willReturn($staleAccount);

        // FOR UPDATE lock MUST call findOne() (not unconsumed sth()->find()) to execute SQL and read current state.
        $forUpdateSelect = $this->createMock(RDBSelectBuilder::class);
        $forUpdateSelect->expects($this->never())->method('sth');
        $forUpdateSelect->method('where')->with(['id' => 'oa-1'])->willReturnSelf();
        $forUpdateSelect->expects($this->once())->method('findOne')->willReturn($freshAccount);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('forShare')->willReturn($shareSelect);
        $repo->expects($this->once())->method('forUpdate')->willReturn($forUpdateSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(fn (callable $fn) => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(OAuthAccount::class)->willReturn($repo);
        $em->expects($this->never())->method('saveEntity');

        $genericProviderFactory = $this->createMock(GenericProviderFactory::class);
        $genericProviderFactory->expects($this->never())->method('create');

        $crypt = $this->createMock(Crypt::class);
        $crypt->method('decrypt')->willReturnCallback(fn (string $v): string => str_replace('enc-', 'plain-', $v));

        $provider = new TokensProvider(
            $em,
            $genericProviderFactory,
            $this->createMock(TokenSetter::class),
            $crypt,
        );

        $tokens = $provider->get('oa-1');

        $this->assertSame('plain-peer-new-access', $tokens->getAccessToken());
        $this->assertSame('plain-peer-new-refresh', $tokens->getRefreshToken());
    }

    public function testOAuthTokensProviderRefreshUsesFreshLockedRefreshTokenWhenStillExpired(): void
    {
        $expiredAt = DateTime::createNow()->modify('-5 minutes');
        $newTimestamp = time() + 3600;

        $providerEntity = $this->createMock(OAuthProvider::class);
        $providerEntity->method('isActive')->willReturn(true);

        $staleAccount = $this->createMock(OAuthAccount::class);
        $staleAccount->method('getId')->willReturn('oa-2');
        $staleAccount->method('getProvider')->willReturn($providerEntity);
        /** @var ?string $staleAccess */
        $staleAccess = 'enc-old-access';
        /** @var ?string $staleRefresh */
        $staleRefresh = 'enc-stale-refresh';
        /** @var ?DateTime $staleExpires */
        $staleExpires = $expiredAt;

        $staleAccount->method('getAccessToken')->willReturnCallback(function () use (&$staleAccess): ?string {
            return $staleAccess;
        });
        $staleAccount->method('getRefreshToken')->willReturnCallback(function () use (&$staleRefresh): ?string {
            return $staleRefresh;
        });
        $staleAccount->method('getExpiresAt')->willReturnCallback(function () use (&$staleExpires): ?DateTime {
            return $staleExpires;
        });
        $staleAccount->method('setAccessToken')->willReturnCallback(function (?string $v) use (&$staleAccess, $staleAccount): OAuthAccount {
            $staleAccess = $v;

            return $staleAccount;
        });
        $staleAccount->method('setRefreshToken')->willReturnCallback(function (?string $v) use (&$staleRefresh, $staleAccount): OAuthAccount {
            $staleRefresh = $v;

            return $staleAccount;
        });
        $staleAccount->method('setExpiresAt')->willReturnCallback(function (?DateTime $v) use (&$staleExpires, $staleAccount): OAuthAccount {
            $staleExpires = $v;

            return $staleAccount;
        });

        /** @var ?string $freshAccess */
        $freshAccess = 'enc-old-access';
        /** @var ?string $freshRefresh */
        $freshRefresh = 'enc-fresh-db-refresh';
        /** @var ?DateTime $freshExpires */
        $freshExpires = $expiredAt;

        $freshAccount = $this->createMock(OAuthAccount::class);
        $freshAccount->method('getId')->willReturn('oa-2');
        $freshAccount->method('getProvider')->willReturn($providerEntity);
        $freshAccount->method('getAccessToken')->willReturnCallback(function () use (&$freshAccess): ?string {
            return $freshAccess;
        });
        $freshAccount->method('getRefreshToken')->willReturnCallback(function () use (&$freshRefresh): ?string {
            return $freshRefresh;
        });
        $freshAccount->method('getExpiresAt')->willReturnCallback(function () use (&$freshExpires): ?DateTime {
            return $freshExpires;
        });
        $freshAccount->method('setAccessToken')->willReturnCallback(function (?string $v) use (&$freshAccess, $freshAccount): OAuthAccount {
            $freshAccess = $v;

            return $freshAccount;
        });
        $freshAccount->method('setRefreshToken')->willReturnCallback(function (?string $v) use (&$freshRefresh, $freshAccount): OAuthAccount {
            $freshRefresh = $v;

            return $freshAccount;
        });
        $freshAccount->method('setExpiresAt')->willReturnCallback(function (?DateTime $v) use (&$freshExpires, $freshAccount): OAuthAccount {
            $freshExpires = $v;

            return $freshAccount;
        });

        $shareSelect = $this->createMock(RDBSelectBuilder::class);
        $shareSelect->method('where')->willReturnSelf();
        $shareSelect->method('findOne')->willReturn($staleAccount);

        $forUpdateSelect = $this->createMock(RDBSelectBuilder::class);
        $forUpdateSelect->expects($this->never())->method('sth');
        $forUpdateSelect->method('where')->with(['id' => 'oa-2'])->willReturnSelf();
        $forUpdateSelect->expects($this->once())->method('findOne')->willReturn($freshAccount);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('forShare')->willReturn($shareSelect);
        $repo->expects($this->once())->method('forUpdate')->willReturn($forUpdateSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(fn (callable $fn) => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(OAuthAccount::class)->willReturn($repo);
        $em->expects($this->once())->method('saveEntity')->with($freshAccount);

        $oauthToken = new AccessToken([
            'access_token' => 'rotated-access',
            'refresh_token' => 'rotated-refresh',
            'expires' => $newTimestamp,
        ]);

        $genericProvider = $this->createMock(GenericProvider::class);
        $genericProvider->expects($this->once())
            ->method('getAccessToken')
            ->with('refresh_token', ['refresh_token' => 'plain-fresh-db-refresh'])
            ->willReturn($oauthToken);

        $genericProviderFactory = $this->createMock(GenericProviderFactory::class);
        $genericProviderFactory->expects($this->once())->method('create')->willReturn($genericProvider);

        $crypt = $this->createMock(Crypt::class);
        $crypt->method('decrypt')->willReturnCallback(fn (string $v): string => str_replace('enc-', 'plain-', $v));
        $crypt->method('encrypt')->willReturnCallback(fn (string $v): string => 'enc-' . $v);

        $tokenSetter = new TokenSetter($crypt);

        $provider = new TokensProvider($em, $genericProviderFactory, $tokenSetter, $crypt);
        $tokens = $provider->get('oa-2');

        $this->assertSame('plain-rotated-access', $tokens->getAccessToken());
        $this->assertSame('plain-rotated-refresh', $tokens->getRefreshToken());
    }

    public function testOAuthTokensProviderPreservesExistingRefreshTokenWhenProviderOmitsItOnRefresh(): void
    {
        $expiredAt = DateTime::createNow()->modify('-5 minutes');
        $newTimestamp = time() + 3600;

        $providerEntity = $this->createMock(OAuthProvider::class);
        $providerEntity->method('isActive')->willReturn(true);

        $staleAccount = $this->createStatefulAccountMock('oa-nonrot', $providerEntity, 'enc-old-access', 'enc-existing-refresh', $expiredAt);
        $freshAccount = $this->createStatefulAccountMock('oa-nonrot', $providerEntity, 'enc-old-access', 'enc-existing-refresh', $expiredAt);

        $shareSelect = $this->createMock(RDBSelectBuilder::class);
        $shareSelect->method('where')->willReturnSelf();
        $shareSelect->method('findOne')->willReturn($staleAccount);

        $forUpdateSelect = $this->createMock(RDBSelectBuilder::class);
        $forUpdateSelect->method('where')->with(['id' => 'oa-nonrot'])->willReturnSelf();
        $forUpdateSelect->expects($this->once())->method('findOne')->willReturn($freshAccount);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('forShare')->willReturn($shareSelect);
        $repo->expects($this->once())->method('forUpdate')->willReturn($forUpdateSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(fn (callable $fn) => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(OAuthAccount::class)->willReturn($repo);
        $em->expects($this->once())->method('saveEntity')->with($freshAccount);

        // Non-rotating IdP (e.g. Google/Salesforce per RFC 6749 §6) omits refresh_token in response.
        $oauthToken = new AccessToken([
            'access_token' => 'new-access',
            'expires' => $newTimestamp,
        ]);

        $genericProvider = $this->createMock(GenericProvider::class);
        $genericProvider->expects($this->once())
            ->method('getAccessToken')
            ->with('refresh_token', ['refresh_token' => 'plain-existing-refresh'])
            ->willReturn($oauthToken);

        $genericProviderFactory = $this->createMock(GenericProviderFactory::class);
        $genericProviderFactory->expects($this->once())->method('create')->willReturn($genericProvider);

        $crypt = $this->createMock(Crypt::class);
        $crypt->method('decrypt')->willReturnCallback(fn (string $v): string => str_replace('enc-', 'plain-', $v));
        $crypt->method('encrypt')->willReturnCallback(fn (string $v): string => 'enc-' . $v);

        $tokenSetter = new TokenSetter($crypt);
        $provider = new TokensProvider($em, $genericProviderFactory, $tokenSetter, $crypt);

        $tokens = $provider->get('oa-nonrot');

        $this->assertSame('enc-existing-refresh', $freshAccount->getRefreshToken(), 'Existing refresh token must not be overwritten with null on refresh.');
        $this->assertSame('plain-new-access', $tokens->getAccessToken());
        $this->assertSame('plain-existing-refresh', $tokens->getRefreshToken());

        // Fresh authorization_code connect (default keepExistingRefreshToken=false) must still clear refreshToken when omitted.
        $connectAccount = $this->createStatefulAccountMock('oa-connect', $providerEntity, 'enc-old', 'enc-old-refresh', $expiredAt);
        $tokenSetter->set($connectAccount, $oauthToken);
        $this->assertNull($connectAccount->getRefreshToken());
    }

    public function testOAuthTokensProviderRejectsDeactivatedProviderUnderForUpdateLock(): void
    {
        $expiredAt = DateTime::createNow()->modify('-5 minutes');

        $activeProvider = $this->createMock(OAuthProvider::class);
        $activeProvider->method('isActive')->willReturn(true);

        $deactivatedProvider = $this->createMock(OAuthProvider::class);
        $deactivatedProvider->method('isActive')->willReturn(false);

        $staleAccount = $this->createStatefulAccountMock('oa-deact', $activeProvider, 'enc-old-access', 'enc-refresh', $expiredAt);
        $freshAccount = $this->createStatefulAccountMock('oa-deact', $deactivatedProvider, 'enc-old-access', 'enc-refresh', $expiredAt);

        $shareSelect = $this->createMock(RDBSelectBuilder::class);
        $shareSelect->method('where')->willReturnSelf();
        $shareSelect->method('findOne')->willReturn($staleAccount);

        $forUpdateSelect = $this->createMock(RDBSelectBuilder::class);
        $forUpdateSelect->method('where')->with(['id' => 'oa-deact'])->willReturnSelf();
        $forUpdateSelect->expects($this->once())->method('findOne')->willReturn($freshAccount);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('forShare')->willReturn($shareSelect);
        $repo->expects($this->once())->method('forUpdate')->willReturn($forUpdateSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(fn (callable $fn) => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(OAuthAccount::class)->willReturn($repo);
        $em->expects($this->never())->method('saveEntity');

        $genericProviderFactory = $this->createMock(GenericProviderFactory::class);
        $genericProviderFactory->expects($this->never())->method('create');

        $provider = new TokensProvider(
            $em,
            $genericProviderFactory,
            $this->createMock(TokenSetter::class),
            $this->createMock(Crypt::class),
        );

        $this->expectException(ProviderNotAvailable::class);

        $provider->get('oa-deact');
    }

    public function testOAuthTokensProviderDeadlockRetryReusesObtainedTokensWithoutReplayingIdpCall(): void
    {
        $expiredAt = DateTime::createNow()->modify('-5 minutes');
        $newTimestamp = time() + 3600;

        $providerEntity = $this->createMock(OAuthProvider::class);
        $providerEntity->method('isActive')->willReturn(true);

        $staleAccount = $this->createStatefulAccountMock('oa-deadlock', $providerEntity, 'enc-A1', 'enc-R1', $expiredAt);
        $freshAttempt1 = $this->createStatefulAccountMock('oa-deadlock', $providerEntity, 'enc-A1', 'enc-R1', $expiredAt);
        $freshAttempt2 = $this->createStatefulAccountMock('oa-deadlock', $providerEntity, 'enc-A1', 'enc-R1', $expiredAt);

        $shareSelect = $this->createMock(RDBSelectBuilder::class);
        $shareSelect->method('where')->willReturnSelf();
        $shareSelect->method('findOne')->willReturn($staleAccount);

        $forUpdateSelect = $this->createMock(RDBSelectBuilder::class);
        $forUpdateSelect->method('where')->with(['id' => 'oa-deadlock'])->willReturnSelf();
        $forUpdateSelect->expects($this->exactly(2))
            ->method('findOne')
            ->willReturnOnConsecutiveCalls($freshAttempt1, $freshAttempt2);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('forShare')->willReturn($shareSelect);
        $repo->expects($this->exactly(2))->method('forUpdate')->willReturn($forUpdateSelect);

        $txAttempt = 0;
        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(function (callable $fn) use (&$txAttempt) {
            while (true) {
                $txAttempt++;

                try {
                    return $fn();
                } catch (DeadlockException) {
                    if ($txAttempt >= 3) {
                        throw new RuntimeException('Too many retries');
                    }
                }
            }
        });

        $saveAttempt = 0;
        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->with(OAuthAccount::class)->willReturn($repo);
        $em->expects($this->exactly(2))
            ->method('saveEntity')
            ->willReturnCallback(function (OAuthAccount $saved) use (&$saveAttempt, $staleAccount): void {
                $saveAttempt++;

                if ($saveAttempt === 1) {
                    // Caller account must remain untouched until commit succeeds.
                    $this->assertSame('enc-A1', $staleAccount->getAccessToken());
                    throw new DeadlockException('Deadlock on save');
                }

                $this->assertSame('enc-A2', $saved->getAccessToken());
                $this->assertSame('enc-R2', $saved->getRefreshToken());
            });

        $rotatedToken = new AccessToken([
            'access_token' => 'A2',
            'refresh_token' => 'R2',
            'expires' => $newTimestamp,
        ]);

        // Rotating IdP MUST ONLY be called ONCE even when DB save deadlocks and retries!
        $genericProvider = $this->createMock(GenericProvider::class);
        $genericProvider->expects($this->once())
            ->method('getAccessToken')
            ->with('refresh_token', ['refresh_token' => 'plain-R1'])
            ->willReturn($rotatedToken);

        $genericProviderFactory = $this->createMock(GenericProviderFactory::class);
        $genericProviderFactory->expects($this->once())->method('create')->willReturn($genericProvider);

        $crypt = $this->createMock(Crypt::class);
        $crypt->method('decrypt')->willReturnCallback(fn (string $v): string => str_replace('enc-', 'plain-', $v));
        $crypt->method('encrypt')->willReturnCallback(fn (string $v): string => 'enc-' . $v);

        $tokenSetter = new TokenSetter($crypt);
        $provider = new TokensProvider($em, $genericProviderFactory, $tokenSetter, $crypt);

        $tokens = $provider->get('oa-deadlock');

        $this->assertSame(2, $saveAttempt);
        $this->assertSame('plain-A2', $tokens->getAccessToken());
        $this->assertSame('plain-R2', $tokens->getRefreshToken());
    }

    public function testOAuthTokensProviderConvertsDeletedProviderExceptionToProviderNotAvailable(): void
    {
        $expiredAt = DateTime::createNow()->modify('-5 minutes');

        // Case 1: Provider deleted before fetch().
        $accountMissingProvider = $this->createMock(OAuthAccount::class);
        $accountMissingProvider->method('getId')->willReturn('oa-del-1');
        $accountMissingProvider->method('getProvider')->willThrowException(new UnexpectedValueException('No provider.'));

        $shareSelect1 = $this->createMock(RDBSelectBuilder::class);
        $shareSelect1->method('where')->willReturnSelf();
        $shareSelect1->method('findOne')->willReturn($accountMissingProvider);

        $repo1 = $this->createMock(RDBRepository::class);
        $repo1->method('forShare')->willReturn($shareSelect1);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(fn (callable $fn) => $fn());

        $em1 = $this->createMock(EntityManager::class);
        $em1->method('getTransactionManager')->willReturn($txManager);
        $em1->method('getRDBRepositoryByClass')->with(OAuthAccount::class)->willReturn($repo1);

        $provider1 = new TokensProvider(
            $em1,
            $this->createMock(GenericProviderFactory::class),
            $this->createMock(TokenSetter::class),
            $this->createMock(Crypt::class),
        );

        try {
            $provider1->get('oa-del-1');
            $this->fail('Expected ProviderNotAvailable when provider missing on fetch.');
        } catch (ProviderNotAvailable) {
            // Expected.
        }

        // Case 2: Provider active on fetch(), then deleted concurrently before refreshInTransaction() FOR UPDATE.
        $activeProvider = $this->createMock(OAuthProvider::class);
        $activeProvider->method('isActive')->willReturn(true);

        $staleAccount = $this->createStatefulAccountMock('oa-del-2', $activeProvider, 'enc-A1', 'enc-R1', $expiredAt);

        $freshAccountDeletedProvider = $this->createMock(OAuthAccount::class);
        $freshAccountDeletedProvider->method('getId')->willReturn('oa-del-2');
        $freshAccountDeletedProvider->method('getProvider')->willThrowException(new UnexpectedValueException('No provider.'));

        $shareSelect2 = $this->createMock(RDBSelectBuilder::class);
        $shareSelect2->method('where')->willReturnSelf();
        $shareSelect2->method('findOne')->willReturn($staleAccount);

        $forUpdateSelect2 = $this->createMock(RDBSelectBuilder::class);
        $forUpdateSelect2->method('where')->willReturnSelf();
        $forUpdateSelect2->method('findOne')->willReturn($freshAccountDeletedProvider);

        $repo2 = $this->createMock(RDBRepository::class);
        $repo2->method('forShare')->willReturn($shareSelect2);
        $repo2->method('forUpdate')->willReturn($forUpdateSelect2);

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getTransactionManager')->willReturn($txManager);
        $em2->method('getRDBRepositoryByClass')->with(OAuthAccount::class)->willReturn($repo2);

        $provider2 = new TokensProvider(
            $em2,
            $this->createMock(GenericProviderFactory::class),
            $this->createMock(TokenSetter::class),
            $this->createMock(Crypt::class),
        );

        $this->expectException(ProviderNotAvailable::class);

        $provider2->get('oa-del-2');
    }

    private function createStatefulAccountMock(
        string $id,
        OAuthProvider $provider,
        ?string $accessToken,
        ?string $refreshToken,
        ?DateTime $expiresAt,
    ): OAuthAccount {
        $account = $this->createMock(OAuthAccount::class);
        $account->method('getId')->willReturn($id);
        $account->method('getProvider')->willReturn($provider);

        $account->method('getAccessToken')->willReturnCallback(function () use (&$accessToken): ?string {
            return $accessToken;
        });
        $account->method('getRefreshToken')->willReturnCallback(function () use (&$refreshToken): ?string {
            return $refreshToken;
        });
        $account->method('getExpiresAt')->willReturnCallback(function () use (&$expiresAt): ?DateTime {
            return $expiresAt;
        });
        $account->method('setAccessToken')->willReturnCallback(function (?string $v) use (&$accessToken, $account): OAuthAccount {
            $accessToken = $v;

            return $account;
        });
        $account->method('setRefreshToken')->willReturnCallback(function (?string $v) use (&$refreshToken, $account): OAuthAccount {
            $refreshToken = $v;

            return $account;
        });
        $account->method('setExpiresAt')->willReturnCallback(function (?DateTime $v) use (&$expiresAt, $account): OAuthAccount {
            $expiresAt = $v;

            return $account;
        });

        return $account;
    }

    public function testCategoryTreeLockPathEntriesExecutesForUpdateOrderedByIdAndDrainsCursor(): void
    {
        $executedQuery = null;
        $fetchCalls = 0;

        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetch')->willReturnCallback(function () use (&$fetchCalls) {
            $fetchCalls++;

            return $fetchCalls <= 2 ? ['id' => $fetchCalls] : false;
        });

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Select $query) use (&$executedQuery, $sth): PDOStatement {
                $executedQuery = $query;

                return $sth;
            });

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->expects($this->never())->method('getRDBRepository');

        $repo = new CategoryTree(
            'DocumentFolder',
            $em,
            $this->createMock(CoreEntityFactory::class),
            $this->createMock(Metadata::class),
            $this->createMock(HookManager::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(RecordIdGenerator::class),
            $this->createMock(SystemUser::class),
            new RelationsMap(),
        );

        $folder = new CoreEntity('DocumentFolder', [
            'attributes' => ['id' => ['type' => Entity::ID]],
        ], $em);
        $folder->set('id', 'folder-1');
        $folder->setAsFetched();

        $lockMethod = new ReflectionMethod(CategoryTree::class, 'lockPathEntries');
        $lockMethod->invoke($repo, $folder);

        $this->assertInstanceOf(Select::class, $executedQuery);
        $this->assertSame('DocumentFolderPath', $executedQuery->getFrom());
        $this->assertTrue($executedQuery->isForUpdate());
        $this->assertNotEmpty($executedQuery->getOrder());
        $this->assertSame(3, $fetchCalls, 'Lock cursor must be drained to EOF.');
    }

    public function testCurrencySyncManagerLockExecutesForUpdateOrderedByIdAndDrainsCursor(): void
    {
        $executedQuery = null;
        $fetchCalls = 0;

        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetch')->willReturnCallback(function () use (&$fetchCalls) {
            $fetchCalls++;

            return $fetchCalls === 1 ? ['id' => 'cur-1'] : false;
        });

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Select $query) use (&$executedQuery, $sth): PDOStatement {
                $executedQuery = $query;

                return $sth;
            });

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->expects($this->never())->method('getRDBRepositoryByClass');

        $syncManager = new SyncManager(
            $this->createMock(CurrencyConfigDataProvider::class),
            $em,
            $this->createMock(ConfigWriter::class),
            $this->createMock(RateEntryProvider::class),
            $this->createMock(DataCache::class),
            $this->createMock(SystemConfig::class),
            $this->createMock(EventDispatcher::class),
        );

        $lockMethod = new ReflectionMethod(SyncManager::class, 'lock');
        $lockMethod->invoke($syncManager);

        $this->assertInstanceOf(Select::class, $executedQuery);
        $this->assertSame(CurrencyRecord::ENTITY_TYPE, $executedQuery->getFrom());
        $this->assertTrue($executedQuery->isForUpdate());
        $this->assertNotEmpty($executedQuery->getOrder());
        $this->assertSame(2, $fetchCalls, 'Lock cursor must be drained to EOF.');
    }

    public function testEmailNoteRemoveUsesOrderedBatchedLimitWithoutSthBeforeRemovingNotes(): void
    {
        $note = new Note(Note::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => Entity::ID]],
        ], $this->createMock(EntityManager::class));
        $note->set('id', 'note-1');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->once())
            ->method('order')
            ->willReturnSelf();
        $selectBuilder->expects($this->once())
            ->method('limit')
            ->with(0, 100)
            ->willReturnSelf();
        $selectBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$note], Note::ENTITY_TYPE));

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->expects($this->never())->method('sth');
        $noteRepo->expects($this->once())->method('where')->willReturn($selectBuilder);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $em->expects($this->once())->method('removeEntity')->with($note);

        $email = new Email(Email::ENTITY_TYPE, [
            'attributes' => ['id' => ['type' => Entity::ID]],
        ], $em);
        $email->set('id', 'email-1');

        $hook = new NoteRemove($em);
        $hook->afterRemove($email, RemoveOptions::fromAssoc([]));
    }
}
