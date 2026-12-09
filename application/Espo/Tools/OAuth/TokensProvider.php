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
use Espo\Entities\OAuthProvider;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Tools\OAuth\Exceptions\NoToken;
use Espo\Tools\OAuth\Exceptions\ProviderNotAvailable;
use Espo\Tools\OAuth\Exceptions\AccountNotFound;
use Espo\Tools\OAuth\Exceptions\TokenObtainingFailure;
use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessTokenInterface;
use UnexpectedValueException;

class TokensProvider
{
    private const int EXPIRATION_LEAD_TIME = 60;

    public function __construct(
        private EntityManager $entityManager,
        private GenericProviderFactory $genericProviderFactory,
        private TokenSetter $tokenSetter,
        private Crypt $crypt,
    ) {}

    /**
     * @throws AccountNotFound
     * @throws ProviderNotAvailable
     * @throws NoToken
     * @throws TokenObtainingFailure
     */
    public function get(string $id): Tokens
    {
        $account = $this->fetch($id);

        if ($this->needsRefresh($account)) {
            $account = $this->refresh($id);
        }

        if (!$account->getAccessToken()) {
            throw new NoToken();
        }

        $accessToken = $this->crypt->decrypt($account->getAccessToken());

        $refreshToken = $account->getRefreshToken() ?
            $this->crypt->decrypt($account->getRefreshToken()) :
            null;

        return new Tokens(
            accessToken: $accessToken,
            refreshToken: $refreshToken,
            expiresAt: $account->getExpiresAt(),
        );
    }

    /**
     * @throws ProviderNotAvailable
     * @throws AccountNotFound
     * @throws NoToken
     */
    private function fetch(string $id): OAuthAccount
    {
        // Ensuring the token is not being refreshed.
        /** @var ?OAuthAccount $account */
        $account = $this->entityManager
            ->getTransactionManager()
            ->run(
                fn (): ?OAuthAccount => $this->entityManager
                    ->getRDBRepositoryByClass(OAuthAccount::class)
                    ->forShare()
                    ->where([Attribute::ID => $id])
                    ->findOne()
            );

        if (!$account) {
            throw new AccountNotFound();
        }

        $this->getActiveProvider($account);

        if (!$account->getAccessToken()) {
            throw new NoToken();
        }

        return $account;
    }

    /**
     * @throws AccountNotFound
     * @throws ProviderNotAvailable
     * @throws NoToken
     * @throws TokenObtainingFailure
     */
    private function refresh(string $id): OAuthAccount
    {
        /** @var ?AccessTokenInterface $obtainedTokens */
        $obtainedTokens = null;
        /** @var ?string $usedEncryptedRefreshToken */
        $usedEncryptedRefreshToken = null;

        /** @var OAuthAccount */
        return $this->entityManager
            ->getTransactionManager()
            ->run(
                function () use ($id, &$obtainedTokens, &$usedEncryptedRefreshToken): OAuthAccount {
                    return $this->refreshInTransaction($id, $obtainedTokens, $usedEncryptedRefreshToken);
                }
            );
    }

    /**
     * @throws AccountNotFound
     * @throws ProviderNotAvailable
     * @throws NoToken
     * @throws TokenObtainingFailure
     */
    private function refreshInTransaction(
        string $id,
        ?AccessTokenInterface &$obtainedTokens,
        ?string &$usedEncryptedRefreshToken,
    ): OAuthAccount {
        $account = $this->entityManager
            ->getRDBRepositoryByClass(OAuthAccount::class)
            ->forUpdate()
            ->where([Attribute::ID => $id])
            ->findOne();

        if (!$account) {
            throw new AccountNotFound();
        }

        $provider = $this->getActiveProvider($account);

        if (!$account->getAccessToken()) {
            throw new NoToken();
        }

        if (!$this->needsRefresh($account)) {
            return $account;
        }

        $encryptedRefreshToken = $account->getRefreshToken();

        if (!$encryptedRefreshToken) {
            return $account;
        }

        if ($obtainedTokens !== null && $encryptedRefreshToken === $usedEncryptedRefreshToken) {
            $tokens = $obtainedTokens;
        } else {
            $refreshToken = $this->crypt->decrypt($encryptedRefreshToken);

            try {
                $genericProvider = $this->genericProviderFactory->create($provider);
            } catch (UnexpectedValueException $e) {
                throw new ProviderNotAvailable($e->getMessage(), (int) $e->getCode(), $e);
            }

            try {
                $tokens = $genericProvider->getAccessToken('refresh_token', ['refresh_token' => $refreshToken]);
            } catch (
                GuzzleException|
                IdentityProviderException|
                UnexpectedValueException|
                InvalidArgumentException $e
            ) {
                throw new TokenObtainingFailure($e->getMessage(), (int) $e->getCode(), $e);
            }

            $obtainedTokens = $tokens;
            $usedEncryptedRefreshToken = $encryptedRefreshToken;
        }

        try {
            $this->tokenSetter->set($account, $tokens, preserveRefreshToken: true);
        } catch (UnexpectedValueException $e) {
            throw new TokenObtainingFailure($e->getMessage(), (int) $e->getCode(), $e);
        }

        $this->entityManager->saveEntity($account);

        return $account;
    }

    private function needsRefresh(OAuthAccount $account): bool
    {
        $expiresAt = $account->getExpiresAt();

        return $account->getRefreshToken() !== null &&
            $account->getRefreshToken() !== '' &&
            $expiresAt !== null &&
            $expiresAt->isLessThan(
                DateTime::createNow()->addSeconds(self::EXPIRATION_LEAD_TIME)
            );
    }

    /**
     * @throws ProviderNotAvailable
     */
    private function getActiveProvider(OAuthAccount $account): OAuthProvider
    {
        try {
            $provider = $account->getProvider();
        } catch (UnexpectedValueException $e) {
            throw new ProviderNotAvailable($e->getMessage(), (int) $e->getCode(), $e);
        }

        if (!$provider->isActive()) {
            throw new ProviderNotAvailable();
        }

        return $provider;
    }
}
