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
use Espo\ORM\Type\AttributeType;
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
        $account = null;
        $transactionManager = $this->entityManager->getTransactionManager();
        $isNestedTx = $transactionManager->isStarted();

        // Ensuring the token is not being refreshed; run() guarantees rollback on failure.
        // Inside an active outer transaction, acquire FOR UPDATE upfront so a subsequent refresh()
        // cannot trigger an S -> X lock-upgrade AB-BA deadlock across concurrent nested callers.
        $transactionManager->run(function () use ($id, $isNestedTx, &$account): void {
            $repository = $this->entityManager->getRDBRepositoryByClass(OAuthAccount::class);
            $builder = ($isNestedTx ? $repository->forUpdate() : $repository->forShare())
                ->where([Attribute::ID => $id]);

            $ownAttrs = $this->getOwnStorableAttributeList();

            if ($ownAttrs !== []) {
                $builder->select($ownAttrs);
            }

            $account = $builder->findOne();
        });

        if (!$account instanceof OAuthAccount) {
            throw new AccountNotFound();
        }

        $this->getActiveProvider($account);

        if (!$account->getAccessToken()) {
            throw new NoToken();
        }

        return $account;
    }

    /**
     * @throws ProviderNotAvailable
     * @throws TokenObtainingFailure
     */
    private function refresh(OAuthAccount $account): void
    {
        /** @var array<string, AccessTokenInterface> $refreshedTokens */
        $refreshedTokens = [];
        $syncedAccount = null;

        $this->entityManager
            ->getTransactionManager()
            ->run(function () use ($account, &$refreshedTokens, &$syncedAccount): void {
                $syncedAccount = $this->refreshInTransaction($account, $refreshedTokens);
            });

        if ($syncedAccount instanceof OAuthAccount) {
            $account->setAccessToken($syncedAccount->getAccessToken());
            $account->setRefreshToken($syncedAccount->getRefreshToken());
            $account->setExpiresAt($syncedAccount->getExpiresAt());
        }
    }

    /**
     * @param array<string, AccessTokenInterface> $refreshedTokens
     * @throws ProviderNotAvailable
     * @throws TokenObtainingFailure
     */
    private function refreshInTransaction(OAuthAccount $account, array &$refreshedTokens): OAuthAccount
    {
        $builder = $this->entityManager
            ->getRDBRepositoryByClass(OAuthAccount::class)
            ->forUpdate()
            ->where([Attribute::ID => $account->getId()]);

        $ownAttrs = $this->getOwnStorableAttributeList();

        if ($ownAttrs !== []) {
            $builder->select($ownAttrs);
        }

        $lockedAccount = $builder->findOne();

        if (!$lockedAccount instanceof OAuthAccount) {
            throw new TokenObtainingFailure("OAuth account not found.");
        }

        $provider = $this->getActiveProvider($lockedAccount);

        if (!$this->needsRefresh($lockedAccount)) {
            return $lockedAccount;
        }

        $encryptedRefreshToken = $lockedAccount->getRefreshToken();

        if (!$encryptedRefreshToken) {
            throw new TokenObtainingFailure("No refresh token.");
        }

        $refreshToken = $this->crypt->decrypt($encryptedRefreshToken);
        $providerId = (string) ($lockedAccount->get('providerId') ?? '');
        $cacheKey = hash('sha256', $providerId . "\0" . $refreshToken);

        if (isset($refreshedTokens[$cacheKey])) {
            $tokens = $refreshedTokens[$cacheKey];
        } else {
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

            $refreshedTokens[$cacheKey] = $tokens;
        }

        try {
            $this->tokenSetter->set($lockedAccount, $tokens, keepExistingRefreshToken: true);
        } catch (UnexpectedValueException $e) {
            throw new TokenObtainingFailure($e->getMessage(), (int) $e->getCode(), $e);
        }

        $this->entityManager->saveEntity($lockedAccount);

        return $lockedAccount;
    }

    private function needsRefresh(OAuthAccount $account): bool
    {
        return
            (bool) $account->getRefreshToken() &&
            $account->getExpiresAt() !== null &&
            $account->getExpiresAt()->isLessThan(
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

    /**
     * @return list<string>
     */
    private function getOwnStorableAttributeList(): array
    {
        $entityDefs = $this->entityManager->getDefs()->tryGetEntity(OAuthAccount::ENTITY_TYPE);

        if ($entityDefs === null) {
            return [];
        }

        $attrs = [];

        foreach ($entityDefs->getAttributeNameList() as $attrName) {
            $attrDefs = $entityDefs->tryGetAttribute($attrName);

            if ($attrDefs === null) {
                continue;
            }

            if (
                $attrDefs->isNotStorable() ||
                $attrDefs->getType() === AttributeType::FOREIGN ||
                $attrDefs->getParam('select') !== null
            ) {
                continue;
            }

            $source = $attrDefs->getParam('source');

            if ($source !== null && $source !== 'db') {
                continue;
            }

            $attrs[] = $attrName;
        }

        return $attrs;
    }
}
