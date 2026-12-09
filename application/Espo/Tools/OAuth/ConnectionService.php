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

use Espo\Core\Authentication\Oidc\PkceUtil;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Session\Session;
use Espo\Entities\OAuthAccount;
use Espo\Entities\OAuthProvider;
use Espo\ORM\EntityManager;
use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Provider\GenericProvider;
use SensitiveParameter;
use stdClass;
use UnexpectedValueException;

class ConnectionService
{
    public const string SESSION_KEY_CODE_VERIFIER = 'oauthCodeVerifier';

    private const int AUTH_STATE_TTL = 600;

    public function __construct(
        private EntityManager $entityManager,
        private GenericProviderFactory $genericProviderFactory,
        private TokenSetter $tokenSetter,
        private Session $session,
        private ConfigDataProvider $configDataProvider,
    ) {}

    /**
     * @throws Forbidden
     * @throws Error
     */
    public function connect(
        OAuthAccount $account,
        #[SensitiveParameter] string $code,
        #[SensitiveParameter] ?string $state = null,
    ): void {
        $provider = $this->getActiveProvider($account);
        $authState = $this->consumeAuthState($account->getId());

        $this->validateAuthState($authState, $provider, $state);

        $codeVerifier = $authState['verifier'] ?? null;

        if ($provider->useAuthorizationPkce() && (!is_string($codeVerifier) || $codeVerifier === '')) {
            throw new Forbidden("Invalid PKCE verifier.");
        }

        try {
            $genericProvider = $this->genericProviderFactory->create($provider);
        } catch (UnexpectedValueException $e) {
            throw new Error("Provider configuration error.", 500, $e);
        }

        if ($provider->useAuthorizationPkce() && is_string($codeVerifier)) {
            $genericProvider->setPkceCode($codeVerifier);
        }

        try {
            $tokens = $genericProvider->getAccessToken('authorization_code', ['code' => $code]);
        } catch (GuzzleException $e) {
            throw new Error("Token request error.", 500, $e);
        } catch (IdentityProviderException|UnexpectedValueException $e) {
            throw new Error("Token request response error.", 500, $e);
        } /** @phpstan-ignore catch.neverThrown (League AccessToken::__construct throws InvalidArgumentException when access_token is omitted) */ catch (InvalidArgumentException $e) {
            throw new Error("Token request response error.", 500, $e);
        }

        try {
            $this->tokenSetter->set($account, $tokens);
        } catch (UnexpectedValueException $e) {
            throw new Error("Token request response error.", 500, $e);
        }

        $this->entityManager->saveEntity($account);
    }

    public function disconnect(OAuthAccount $account): void
    {
        $account->setAccessToken(null);
        $account->setRefreshToken(null);
        $account->setExpiresAt(null);

        $this->entityManager->saveEntity($account);
    }

    /**
     * @throws Forbidden
     * @throws Error
     */
    public function getAuthorizationData(OAuthAccount $account): stdClass
    {
        $provider = $this->getActiveProvider($account);

        try {
            $endpoint = $provider->getAuthorizationEndpoint();
            $clientId = $provider->getClientId();
        } catch (UnexpectedValueException $e) {
            throw new Error("Provider configuration error.", 500, $e);
        }

        $scope = null;

        if ($provider->getScopes()) {
            $separator = $provider->getScopeSeparator();

            if ($separator === null || $separator === '') {
                $separator = ' ';
            }

            $scope = implode($separator, $provider->getScopes());
        }

        $state = bin2hex(random_bytes(32));
        $codeVerifier = null;
        $codeChallenge = null;

        if ($provider->useAuthorizationPkce()) {
            $codeVerifier = PkceUtil::generateCodeVerifier();
            $codeChallenge = PkceUtil::hashAndEncodeCodeVerifier($codeVerifier);
        }

        $this->storeAuthState(
            $account->getId(),
            $provider->getId(),
            $state,
            $codeVerifier,
            $provider->useAuthorizationPkce(),
        );

        return (object) [
            'endpoint' => $endpoint,
            'clientId' => $clientId,
            'redirectUri' => $this->configDataProvider->getRedirectUri(),
            'scope' => $scope,
            'prompt' => $provider->getAuthorizationPrompt(),
            'params' => $provider->getAuthorizationParams(),
            'state' => $state,
            'codeChallenge' => $codeChallenge,
            'codeChallengeMethod' => $codeChallenge ? 'S256' : null,
        ];
    }

    /**
     * @throws Forbidden
     */
    private function getActiveProvider(OAuthAccount $account): OAuthProvider
    {
        try {
            $provider = $account->getProvider();
        } catch (UnexpectedValueException) {
            throw new Forbidden("Provider is not available.");
        }

        if (!$provider->isActive()) {
            throw new Forbidden("Provider is not active.");
        }

        return $provider;
    }

    private function storeAuthState(
        string $accountId,
        string $providerId,
        string $state,
        ?string $codeVerifier,
        bool $usePkce,
    ): void {
        $now = time();
        $map = $this->pruneAuthStateMap($this->readAuthStateMap(), $now);

        $map[$this->getAuthStateKey($accountId)] = [
            'state' => $state,
            'verifier' => $codeVerifier,
            'providerId' => $providerId,
            'pkce' => $usePkce,
            'expiresAt' => $now + self::AUTH_STATE_TTL,
        ];

        $this->session->set(self::SESSION_KEY_CODE_VERIFIER, $map);
    }

    /**
     * Atomically pops and returns the stored auth state for an account so it is strictly single-use.
     *
     * @return ?array<string, mixed>
     */
    private function consumeAuthState(string $accountId): ?array
    {
        $map = $this->readAuthStateMap();
        $key = $this->getAuthStateKey($accountId);
        $entry = $map[$key] ?? null;

        unset($map[$key]);

        $map = $this->pruneAuthStateMap($map, time());

        if ($map === []) {
            $this->session->clear(self::SESSION_KEY_CODE_VERIFIER);
        } else {
            $this->session->set(self::SESSION_KEY_CODE_VERIFIER, $map);
        }

        return is_array($entry) ? $entry : null;
    }

    /**
     * Prefix keys so numeric-string account IDs cannot be coerced to int array keys by PHP.
     */
    private function getAuthStateKey(string $accountId): string
    {
        return 'id:' . $accountId;
    }

    /**
     * @param ?array<string, mixed> $entry
     * @throws Forbidden
     */
    private function validateAuthState(?array $entry, OAuthProvider $provider, ?string $state): void
    {
        if ($entry === null) {
            throw new Forbidden("Invalid state.");
        }

        $expiresAt = $entry['expiresAt'] ?? null;

        if (!is_int($expiresAt) || $expiresAt < time()) {
            throw new Forbidden("State expired.");
        }

        $storedProviderId = $entry['providerId'] ?? null;

        if (!is_string($storedProviderId) || $storedProviderId !== $provider->getId()) {
            throw new Forbidden("Provider mismatch.");
        }

        $storedState = $entry['state'] ?? null;

        if (
            !is_string($state) ||
            $state === '' ||
            !is_string($storedState) ||
            $storedState === '' ||
            !hash_equals($storedState, $state)
        ) {
            throw new Forbidden("Invalid state.");
        }

        $storedPkce = $entry['pkce'] ?? null;

        if (!is_bool($storedPkce) || $storedPkce !== $provider->useAuthorizationPkce()) {
            throw new Forbidden("Invalid PKCE verifier.");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readAuthStateMap(): array
    {
        $raw = $this->session->get(self::SESSION_KEY_CODE_VERIFIER);

        return is_array($raw) ? $raw : [];
    }

    /**
     * @param array<string, mixed> $map
     * @return array<string, array<string, mixed>>
     */
    private function pruneAuthStateMap(array $map, int $now): array
    {
        $pruned = [];

        foreach ($map as $accountId => $entry) {
            if (
                !is_string($accountId) ||
                !is_array($entry) ||
                !is_int($entry['expiresAt'] ?? null) ||
                $entry['expiresAt'] < $now
            ) {
                continue;
            }

            $pruned[$accountId] = $entry;
        }

        return $pruned;
    }
}
