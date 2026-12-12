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

use Closure;
use Espo\Core\Field\DateTime;
use Espo\Core\Utils\Crypt;
use Espo\Entities\OAuthAccount;
use Espo\Entities\OAuthProvider;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\OAuth\Exceptions\AccountNotFound;
use Espo\Tools\OAuth\Exceptions\NoToken;
use Espo\Tools\OAuth\Exceptions\ProviderNotAvailable;
use Espo\Tools\OAuth\Exceptions\TokenObtainingFailure;
use Espo\Tools\OAuth\GenericProviderFactory;
use Espo\Tools\OAuth\TokenSetter;
use Espo\Tools\OAuth\TokensProvider;
use InvalidArgumentException;
use League\OAuth2\Client\Provider\GenericProvider;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UnexpectedValueException;

class TokensProviderTest extends TestCase
{
    private function createCryptMock(): Crypt
    {
        $crypt = $this->createMock(Crypt::class);
        $crypt->method('encrypt')->willReturnCallback(fn (string $v): string => 'enc:' . $v);
        $crypt->method('decrypt')->willReturnCallback(
            fn (string $v): string => str_starts_with($v, 'enc:') ? substr($v, 4) : $v
        );

        return $crypt;
    }

    /**
     * @return OAuthAccount&MockObject
     */
    private function createAccountMock(
        string $id,
        ?string $accessToken,
        ?string $refreshToken,
        ?DateTime $expiresAt,
        ?OAuthProvider $provider = null,
        bool $providerMissing = false,
    ): OAuthAccount {
        $account = $this->createMock(OAuthAccount::class);
        $account->method('getId')->willReturn($id);

        $state = (object) [
            'accessToken' => $accessToken,
            'refreshToken' => $refreshToken,
            'expiresAt' => $expiresAt,
        ];

        $account->method('getAccessToken')->willReturnCallback(fn (): ?string => $state->accessToken);
        $account->method('getRefreshToken')->willReturnCallback(fn (): ?string => $state->refreshToken);
        $account->method('getExpiresAt')->willReturnCallback(fn (): ?DateTime => $state->expiresAt);
        $account->method('setAccessToken')->willReturnCallback(function (?string $v) use ($state, $account): OAuthAccount {
            $state->accessToken = $v;

            return $account;
        });
        $account->method('setRefreshToken')->willReturnCallback(function (?string $v) use ($state, $account): OAuthAccount {
            $state->refreshToken = $v;

            return $account;
        });
        $account->method('setExpiresAt')->willReturnCallback(function (?DateTime $v) use ($state, $account): OAuthAccount {
            $state->expiresAt = $v;

            return $account;
        });

        if ($providerMissing) {
            $account->method('getProvider')->willThrowException(new UnexpectedValueException('No provider.'));
        } else {
            if (!$provider) {
                $provider = $this->createMock(OAuthProvider::class);
                $provider->method('isActive')->willReturn(true);
            }

            $account->method('getProvider')->willReturn($provider);
        }

        return $account;
    }

    public function testFetchUsesTransactionManagerRunNotUnguardedStartCommit(): void
    {
        $tx = $this->createMock(TransactionManager::class);
        $tx->expects($this->never())->method('start');
        $tx->expects($this->never())->method('commit');
        $tx->expects($this->once())
            ->method('run')
            ->willReturnCallback(fn (Closure $fn): mixed => $fn());

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('where')->with([Attribute::ID => 'acc-1'])->willReturnSelf();
        $selectBuilder->method('findOne')->willThrowException(new RuntimeException('DB timeout'));

        $repo = $this->createMock(RDBRepository::class);
        $repo->expects($this->once())->method('forShare')->willReturn($selectBuilder);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getRDBRepositoryByClass')->with(OAuthAccount::class)->willReturn($repo);

        $crypt = $this->createCryptMock();
        $provider = new TokensProvider(
            $em,
            $this->createMock(GenericProviderFactory::class),
            new TokenSetter($crypt),
            $crypt,
        );

        $this->expectException(RuntimeException::class);
        $provider->get('acc-1');
    }

    public function testRefreshExecutesForUpdateFindOneAndSkipsIdpWhenAlreadyRefreshedConcurrently(): void
    {
        $staleAccount = $this->createAccountMock(
            'acc-1',
            'enc:AT1',
            'enc:RT1',
            DateTime::createNow()->addSeconds(10),
        );

        $freshExpiresAt = DateTime::createNow()->addSeconds(3600);
        $freshAccount = $this->createAccountMock(
            'acc-1',
            'enc:AT2',
            'enc:RT2',
            $freshExpiresAt,
        );

        $tx = $this->createMock(TransactionManager::class);
        $tx->expects($this->exactly(2))
            ->method('run')
            ->willReturnCallback(fn (Closure $fn): mixed => $fn());

        $shareBuilder = $this->createMock(RDBSelectBuilder::class);
        $shareBuilder->method('where')->with([Attribute::ID => 'acc-1'])->willReturnSelf();
        $shareBuilder->expects($this->once())->method('findOne')->willReturn($staleAccount);

        $updateBuilder = $this->createMock(RDBSelectBuilder::class);
        $updateBuilder->expects($this->never())->method('sth');
        $updateBuilder->expects($this->never())->method('find');
        $updateBuilder->method('where')->with([Attribute::ID => 'acc-1'])->willReturnSelf();
        $updateBuilder->expects($this->once())->method('findOne')->willReturn($freshAccount);

        $repo = $this->createMock(RDBRepository::class);
        $repo->expects($this->once())->method('forShare')->willReturn($shareBuilder);
        $repo->expects($this->once())->method('forUpdate')->willReturn($updateBuilder);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getRDBRepositoryByClass')->with(OAuthAccount::class)->willReturn($repo);
        $em->expects($this->never())->method('saveEntity');

        $genericProviderFactory = $this->createMock(GenericProviderFactory::class);
        $genericProviderFactory->expects($this->never())->method('create');

        $crypt = $this->createCryptMock();
        $provider = new TokensProvider($em, $genericProviderFactory, new TokenSetter($crypt), $crypt);

        $tokens = $provider->get('acc-1');

        $this->assertEquals('AT2', $tokens->getAccessToken());
        $this->assertEquals('RT2', $tokens->getRefreshToken());
        $this->assertEquals($freshExpiresAt, $tokens->getExpiresAt());
    }

    public function testRefreshUsesFreshRefreshTokenUnderLockAndPreservesItWhenIdpOmitsRefreshToken(): void
    {
        $staleAccount = $this->createAccountMock(
            'acc-1',
            'enc:AT1',
            'enc:RT1',
            DateTime::createNow()->addSeconds(10),
        );

        $lockedAccount = $this->createAccountMock(
            'acc-1',
            'enc:AT1',
            'enc:RT2',
            DateTime::createNow()->addSeconds(10),
        );

        $tx = $this->createMock(TransactionManager::class);
        $tx->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

        $shareBuilder = $this->createMock(RDBSelectBuilder::class);
        $shareBuilder->method('where')->with([Attribute::ID => 'acc-1'])->willReturnSelf();
        $shareBuilder->method('findOne')->willReturn($staleAccount);

        $updateBuilder = $this->createMock(RDBSelectBuilder::class);
        $updateBuilder->method('where')->with([Attribute::ID => 'acc-1'])->willReturnSelf();
        $updateBuilder->method('findOne')->willReturn($lockedAccount);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('forShare')->willReturn($shareBuilder);
        $repo->method('forUpdate')->willReturn($updateBuilder);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getRDBRepositoryByClass')->with(OAuthAccount::class)->willReturn($repo);
        $em->expects($this->once())->method('saveEntity')->with($lockedAccount);

        $genericProvider = $this->createMock(GenericProvider::class);
        $genericProvider->expects($this->once())
            ->method('getAccessToken')
            ->with('refresh_token', ['refresh_token' => 'RT2'])
            ->willReturn(new AccessToken([
                'access_token' => 'AT3',
                'expires_in' => 3600,
            ]));

        $genericProviderFactory = $this->createMock(GenericProviderFactory::class);
        $genericProviderFactory->expects($this->once())->method('create')->willReturn($genericProvider);

        $crypt = $this->createCryptMock();
        $provider = new TokensProvider($em, $genericProviderFactory, new TokenSetter($crypt), $crypt);

        $tokens = $provider->get('acc-1');

        $this->assertEquals('AT3', $tokens->getAccessToken());
        $this->assertEquals('RT2', $tokens->getRefreshToken(), 'Existing RT2 must be preserved when IdP omits refresh_token.');
        $this->assertEquals('enc:RT2', $lockedAccount->getRefreshToken());
    }

    public function testRefreshAbortsWhenAccountDisconnectedDeletedOrProviderDeactivatedUnderLock(): void
    {
        $inactiveProvider = $this->createMock(OAuthProvider::class);
        $inactiveProvider->method('isActive')->willReturn(false);

        $cases = [
            'deleted' => [null, TokenObtainingFailure::class],
            'disconnected' => [$this->createAccountMock('acc-1', null, null, null), NoToken::class],
            'providerInactive' => [
                $this->createAccountMock('acc-1', 'enc:AT1', 'enc:RT1', DateTime::createNow()->addSeconds(5), $inactiveProvider),
                ProviderNotAvailable::class,
            ],
            'providerMissing' => [
                $this->createAccountMock('acc-1', 'enc:AT1', 'enc:RT1', DateTime::createNow()->addSeconds(5), null, true),
                ProviderNotAvailable::class,
            ],
        ];

        foreach ($cases as $label => [$lockedResult, $expectedException]) {
            $staleAccount = $this->createAccountMock(
                'acc-1',
                'enc:AT1',
                'enc:RT1',
                DateTime::createNow()->addSeconds(10),
            );

            $tx = $this->createMock(TransactionManager::class);
            $tx->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

            $shareBuilder = $this->createMock(RDBSelectBuilder::class);
            $shareBuilder->method('where')->willReturnSelf();
            $shareBuilder->method('findOne')->willReturn($staleAccount);

            $updateBuilder = $this->createMock(RDBSelectBuilder::class);
            $updateBuilder->method('where')->willReturnSelf();
            $updateBuilder->method('findOne')->willReturn($lockedResult);

            $repo = $this->createMock(RDBRepository::class);
            $repo->method('forShare')->willReturn($shareBuilder);
            $repo->method('forUpdate')->willReturn($updateBuilder);

            $em = $this->createMock(EntityManager::class);
            $em->method('getTransactionManager')->willReturn($tx);
            $em->method('getRDBRepositoryByClass')->with(OAuthAccount::class)->willReturn($repo);
            $em->expects($this->never())->method('saveEntity');

            $genericProviderFactory = $this->createMock(GenericProviderFactory::class);
            $genericProviderFactory->expects($this->never())->method('create');

            $crypt = $this->createCryptMock();
            $provider = new TokensProvider($em, $genericProviderFactory, new TokenSetter($crypt), $crypt);

            $caught = false;

            try {
                $provider->get('acc-1');
            } catch (\Throwable $e) {
                $this->assertInstanceOf($expectedException, $e, "Case '$label' must throw $expectedException.");
                $caught = true;
            }

            $this->assertTrue($caught, "Case '$label' must throw $expectedException.");
        }
    }

    public function testRefreshWrapsMalformedIdpExceptionsAndMissingProviderOnFetch(): void
    {
        // 1. Fetch with missing provider throws ProviderNotAvailable (not raw UnexpectedValueException)
        $missingProviderAccount = $this->createAccountMock(
            'acc-missing',
            'enc:AT1',
            null,
            null,
            null,
            true,
        );

        $txFetch = $this->createMock(TransactionManager::class);
        $txFetch->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

        $shareBuilder = $this->createMock(RDBSelectBuilder::class);
        $shareBuilder->method('where')->willReturnSelf();
        $shareBuilder->method('findOne')->willReturn($missingProviderAccount);

        $repoFetch = $this->createMock(RDBRepository::class);
        $repoFetch->method('forShare')->willReturn($shareBuilder);

        $emFetch = $this->createMock(EntityManager::class);
        $emFetch->method('getTransactionManager')->willReturn($txFetch);
        $emFetch->method('getRDBRepositoryByClass')->willReturn($repoFetch);

        $crypt = $this->createCryptMock();
        $providerFetch = new TokensProvider(
            $emFetch,
            $this->createMock(GenericProviderFactory::class),
            new TokenSetter($crypt),
            $crypt,
        );

        $caughtProvider = false;

        try {
            $providerFetch->get('acc-missing');
        } catch (ProviderNotAvailable $e) {
            $this->assertInstanceOf(UnexpectedValueException::class, $e->getPrevious());
            $caughtProvider = true;
        }

        $this->assertTrue($caughtProvider, 'Missing provider on fetch must throw ProviderNotAvailable.');

        // 2. GenericProviderFactory::create() throwing UnexpectedValueException -> ProviderNotAvailable
        $expiringBadProv = $this->createAccountMock('acc-badprov', 'enc:AT1', 'enc:RT1', DateTime::createNow()->addSeconds(5));
        $txBadProv = $this->createMock(TransactionManager::class);
        $txBadProv->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());
        $sbBad1 = $this->createMock(RDBSelectBuilder::class);
        $sbBad1->method('where')->willReturnSelf();
        $sbBad1->method('findOne')->willReturn($expiringBadProv);
        $sbBad2 = $this->createMock(RDBSelectBuilder::class);
        $sbBad2->method('where')->willReturnSelf();
        $sbBad2->method('findOne')->willReturn($expiringBadProv);
        $repoBad = $this->createMock(RDBRepository::class);
        $repoBad->method('forShare')->willReturn($sbBad1);
        $repoBad->method('forUpdate')->willReturn($sbBad2);
        $emBad = $this->createMock(EntityManager::class);
        $emBad->method('getTransactionManager')->willReturn($txBadProv);
        $emBad->method('getRDBRepositoryByClass')->willReturn($repoBad);
        $emBad->expects($this->never())->method('saveEntity');
        $gpfBad = $this->createMock(GenericProviderFactory::class);
        $factoryErr = new UnexpectedValueException('No token endpoint.');
        $gpfBad->method('create')->willThrowException($factoryErr);
        $tpBad = new TokensProvider($emBad, $gpfBad, new TokenSetter($crypt), $crypt);
        $caughtBadProv = false;

        try {
            $tpBad->get('acc-badprov');
        } catch (ProviderNotAvailable $e) {
            $this->assertSame($factoryErr, $e->getPrevious());
            $caughtBadProv = true;
        }

        $this->assertTrue($caughtBadProv, 'GenericProviderFactory UnexpectedValueException must be wrapped as ProviderNotAvailable.');

        // 3. UnexpectedValueException, InvalidArgumentException, and malformed token payload wrapped as TokenObtainingFailure
        foreach ([new UnexpectedValueException('Invalid JSON', 400), new InvalidArgumentException('Missing access_token')] as $idpException) {
            $expiring = $this->createAccountMock('acc-2', 'enc:AT1', 'enc:RT1', DateTime::createNow()->addSeconds(5));

            $tx = $this->createMock(TransactionManager::class);
            $tx->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

            $sb1 = $this->createMock(RDBSelectBuilder::class);
            $sb1->method('where')->willReturnSelf();
            $sb1->method('findOne')->willReturn($expiring);

            $sb2 = $this->createMock(RDBSelectBuilder::class);
            $sb2->method('where')->willReturnSelf();
            $sb2->method('findOne')->willReturn($expiring);

            $repo = $this->createMock(RDBRepository::class);
            $repo->method('forShare')->willReturn($sb1);
            $repo->method('forUpdate')->willReturn($sb2);

            $em = $this->createMock(EntityManager::class);
            $em->method('getTransactionManager')->willReturn($tx);
            $em->method('getRDBRepositoryByClass')->willReturn($repo);
            $em->expects($this->never())->method('saveEntity');

            $gp = $this->createMock(GenericProvider::class);
            $gp->method('getAccessToken')->willThrowException($idpException);

            $gpf = $this->createMock(GenericProviderFactory::class);
            $gpf->method('create')->willReturn($gp);

            $tp = new TokensProvider($em, $gpf, new TokenSetter($crypt), $crypt);

            $caughtFailure = false;

            try {
                $tp->get('acc-2');
            } catch (TokenObtainingFailure $e) {
                $this->assertSame($idpException, $e->getPrevious());
                $caughtFailure = true;
            }

            $this->assertTrue($caughtFailure, get_class($idpException) . ' must be wrapped as TokenObtainingFailure.');
        }

        // 4. Malformed non-string refresh_token from IdP wrapped as TokenObtainingFailure (not corrupting RT or TypeError)
        $expiringMal = $this->createAccountMock('acc-mal', 'enc:AT1', 'enc:RT1', DateTime::createNow()->addSeconds(5));
        $txMal = $this->createMock(TransactionManager::class);
        $txMal->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());
        $sbMal1 = $this->createMock(RDBSelectBuilder::class);
        $sbMal1->method('where')->willReturnSelf();
        $sbMal1->method('findOne')->willReturn($expiringMal);
        $sbMal2 = $this->createMock(RDBSelectBuilder::class);
        $sbMal2->method('where')->willReturnSelf();
        $sbMal2->method('findOne')->willReturn($expiringMal);
        $repoMal = $this->createMock(RDBRepository::class);
        $repoMal->method('forShare')->willReturn($sbMal1);
        $repoMal->method('forUpdate')->willReturn($sbMal2);
        $emMal = $this->createMock(EntityManager::class);
        $emMal->method('getTransactionManager')->willReturn($txMal);
        $emMal->method('getRDBRepositoryByClass')->willReturn($repoMal);
        $emMal->expects($this->never())->method('saveEntity');
        $gpMal = $this->createMock(GenericProvider::class);
        $gpMal->method('getAccessToken')->willReturn(new AccessToken(['access_token' => 'AT2', 'refresh_token' => true]));
        $gpfMal = $this->createMock(GenericProviderFactory::class);
        $gpfMal->method('create')->willReturn($gpMal);
        $tpMal = new TokensProvider($emMal, $gpfMal, new TokenSetter($crypt), $crypt);
        $caughtMal = false;

        try {
            $tpMal->get('acc-mal');
        } catch (TokenObtainingFailure) {
            $caughtMal = true;
        }

        $this->assertTrue($caughtMal, 'Non-string refresh_token from IdP must throw TokenObtainingFailure.');
        $this->assertEquals('enc:RT1', $expiringMal->getRefreshToken(), 'Existing RT1 must remain untouched on malformed IdP token.');
    }

    public function testRefreshDeadlockRetryOnSaveDoesNotReplayConsumedRefreshToken(): void
    {
        $staleAccount = $this->createAccountMock('acc-dl', 'enc:AT1', 'enc:RT1', DateTime::createNow()->addSeconds(10));
        $lockedAttempt1 = $this->createAccountMock('acc-dl', 'enc:AT1', 'enc:RT1', DateTime::createNow()->addSeconds(10));
        $lockedAttempt2 = $this->createAccountMock('acc-dl', 'enc:AT1', 'enc:RT1', DateTime::createNow()->addSeconds(10));

        $txCall = 0;
        $tx = $this->createMock(TransactionManager::class);
        $tx->method('run')->willReturnCallback(function (Closure $fn) use (&$txCall): mixed {
            $txCall++;

            if ($txCall === 1) {
                return $fn();
            }

            // Simulate TransactionManager retrying closure once after a deadlock on saveEntity()
            try {
                return $fn();
            } catch (RuntimeException) {
                return $fn();
            }
        });

        $shareBuilder = $this->createMock(RDBSelectBuilder::class);
        $shareBuilder->method('where')->with([Attribute::ID => 'acc-dl'])->willReturnSelf();
        $shareBuilder->method('findOne')->willReturn($staleAccount);

        $updateBuilder = $this->createMock(RDBSelectBuilder::class);
        $updateBuilder->method('where')->with([Attribute::ID => 'acc-dl'])->willReturnSelf();
        $updateBuilder->expects($this->exactly(2))
            ->method('findOne')
            ->willReturnOnConsecutiveCalls($lockedAttempt1, $lockedAttempt2);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('forShare')->willReturn($shareBuilder);
        $repo->method('forUpdate')->willReturn($updateBuilder);

        $saveCalls = 0;
        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getRDBRepositoryByClass')->with(OAuthAccount::class)->willReturn($repo);
        $em->expects($this->exactly(2))
            ->method('saveEntity')
            ->willReturnCallback(function () use (&$saveCalls): void {
                $saveCalls++;

                if ($saveCalls === 1) {
                    throw new RuntimeException('Deadlock found when trying to get lock');
                }
            });

        $genericProvider = $this->createMock(GenericProvider::class);
        $genericProvider->expects($this->once())
            ->method('getAccessToken')
            ->with('refresh_token', ['refresh_token' => 'RT1'])
            ->willReturn(new AccessToken([
                'access_token' => 'AT2',
                'refresh_token' => 'RT2',
                'expires_in' => 3600,
            ]));

        $gpf = $this->createMock(GenericProviderFactory::class);
        $gpf->expects($this->once())->method('create')->willReturn($genericProvider);

        $crypt = $this->createCryptMock();
        $provider = new TokensProvider($em, $gpf, new TokenSetter($crypt), $crypt);

        $tokens = $provider->get('acc-dl');

        $this->assertEquals('AT2', $tokens->getAccessToken());
        $this->assertEquals('RT2', $tokens->getRefreshToken());
        $this->assertEquals('enc:AT2', $lockedAttempt2->getAccessToken());
        $this->assertEquals('enc:RT2', $lockedAttempt2->getRefreshToken());
    }
}
