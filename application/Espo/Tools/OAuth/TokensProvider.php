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
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Tools\OAuth\Exceptions\NoToken;
use Espo\Tools\OAuth\Exceptions\ProviderNotAvailable;
use Espo\Tools\OAuth\Exceptions\AccountNotFound;
use Espo\Tools\OAuth\Exceptions\TokenObtainingFailure;
use GuzzleHttp\Exception\GuzzleException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessTokenInterface;
use LogicException;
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

        if ($this->isRefreshNeeded($account)) {
            $this->refresh($account);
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

        if (!$this->isProviderActive($account)) {
            throw new ProviderNotAvailable();
        }

        if (!$account->getAccessToken()) {
            throw new NoToken();
        }

        return $account;
    }

    /**
     * @throws AccountNotFound
     * @throws ProviderNotAvailable
     * @throws TokenObtainingFailure
     */
    private function refresh(OAuthAccount $account): void
    {
        /** @var ?AccessTokenInterface $obtainedTokens */
        $obtainedTokens = null;
        /** @var ?string $obtainedForRefreshToken */
        $obtainedForRefreshToken = null;

        /** @var OAuthAccount $freshAccount */
        $freshAccount = $this->entityManager
            ->getTransactionManager()
            ->run(function () use ($account, &$obtainedTokens, &$obtainedForRefreshToken): OAuthAccount {
                return $this->refreshInTransaction($account, $obtainedTokens, $obtainedForRefreshToken);
            });

        $this->syncTokens($account, $freshAccount);
    }

    /**
     * @throws AccountNotFound
     * @throws ProviderNotAvailable
     * @throws TokenObtainingFailure
     */
    private function refreshInTransaction(
        OAuthAccount $account,
        ?AccessTokenInterface &$obtainedTokens,
        ?string &$obtainedForRefreshToken,
    ): OAuthAccount {
        $freshAccount = $this->entityManager
            ->getRDBRepositoryByClass(OAuthAccount::class)
            ->forUpdate()
            ->where([Attribute::ID => $account->getId()])
            ->findOne();

        if (!$freshAccount) {
            throw new AccountNotFound();
        }

        if (!$this->isProviderActive($freshAccount)) {
            throw new ProviderNotAvailable();
        }

        if (!$this->isRefreshNeeded($freshAccount)) {
            return $freshAccount;
        }

        $encryptedRefreshToken = $freshAccount->getRefreshToken();

        if (!$encryptedRefreshToken) {
            throw new LogicException();
        }

        if ($obtainedTokens !== null && $obtainedForRefreshToken === $encryptedRefreshToken) {
            $tokens = $obtainedTokens;
        } else {
            $refreshToken = $this->crypt->decrypt($encryptedRefreshToken);

            $genericProvider = $this->genericProviderFactory->create($freshAccount->getProvider());

            try {
                $tokens = $genericProvider->getAccessToken('refresh_token', ['refresh_token' => $refreshToken]);
            } catch (GuzzleException|IdentityProviderException $e) {
                throw new TokenObtainingFailure($e->getMessage(), $e->getCode(), $e);
            }

            $obtainedTokens = $tokens;
            $obtainedForRefreshToken = $encryptedRefreshToken;
        }

        $this->tokenSetter->set($freshAccount, $tokens, keepExistingRefreshToken: true);

        $this->entityManager->saveEntity($freshAccount);

        return $freshAccount;
    }

    private function isProviderActive(OAuthAccount $account): bool
    {
        try {
            return $account->getProvider()->isActive();
        } catch (UnexpectedValueException) {
            return false;
        }
    }

    private function isRefreshNeeded(OAuthAccount $account): bool
    {
        return $account->getRefreshToken() &&
            $account->getExpiresAt() &&
            $account->getExpiresAt()->isLessThan(
                DateTime::createNow()->addSeconds(self::EXPIRATION_LEAD_TIME)
            );
    }

    private function syncTokens(OAuthAccount $target, OAuthAccount $source): void
    {
        $target->setAccessToken($source->getAccessToken());
        $target->setRefreshToken($source->getRefreshToken());
        $target->setExpiresAt($source->getExpiresAt());
    }
}
