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

namespace Espo\Tools\ExternalAccount;

use Closure;
use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Metadata;
use Espo\Entities\ExternalAccount;
use Espo\Entities\Integration;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use PDOException;
use stdClass;

/**
 * @since 10.0.0
 */
class Service
{
    private const int MAX_DUPLICATE_KEY_ATTEMPTS = 4;
    public function __construct(
        private Metadata $metadata,
        private EntityManager $entityManager,
        private Acl $acl,
        private User $user,
        private ApplicationConfig $config,
        private OAuthService $oAuthService,
    ) {}

    /**
     * @internal
     */
    public function getList(): stdClass
    {
        $integrations = $this->entityManager
            ->getRDBRepositoryByClass(Integration::class)
            ->find();

        $list = [];

        foreach ($integrations as $entity) {
            if (
                !$entity->isEnabled() ||
                !$this->metadata->get("integrations.{$entity->getId()}.allowUserAccounts")
            ) {
                continue;
            }

            $id = $entity->getId();

            $userAccountAclScope = $this->metadata->get(['integrations', $id, 'userAccountAclScope']);

            if ($userAccountAclScope && !$this->acl->checkScope($userAccountAclScope)) {
                continue;
            }

            $list[] = [
                'id' => $id,
            ];
        }

        return (object) [
            'list' => $list
        ];
    }

    /** @var list<string> */
    private const array PROTECTED_INPUT_ATTRIBUTES = [
        'deleted',
        'isLocked',
        'data',
        'accessToken',
        'refreshToken',
        'tokenType',
        'expiresAt',
        'refreshTokenAttempts',
    ];

    /** @var list<string> */
    private const array DEFAULT_SECRET_ATTRIBUTES = [
        'accessToken',
        'refreshToken',
    ];

    /**
     * @throws BadRequest
     * @throws Forbidden
     * @throws NotFound
     * @internal
     */
    public function getActionGetOAuth2Info(string $id): ?stdClass
    {
        [$integration, $userId] = $this->parseId($id);

        $this->processAccessCheck($integration, $userId);

        $entity = $this->entityManager->getRDBRepositoryByClass(Integration::class)->getById($integration);

        if (!$entity || $entity->getId() !== $integration) {
            return null;
        }

        return (object) [
            'clientId' => $entity->get('clientId'),
            'redirectUri' => $this->config->getSiteUrl() . '?entryPoint=oauthCallback',
            'isConnected' => $this->oAuthService->ping($integration, $userId)
        ];
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     * @throws NotFound
     */
    public function update(string $id, stdClass $data): stdClass
    {
        [$integration, $userId] = $this->parseId($id);

        $this->processAccessCheck($integration, $userId);

        $data = clone $data;

        if (property_exists($data, Attribute::ID)) {
            if (!is_string($data->id) || $data->id !== $id) {
                throw new Forbidden();
            }

            unset($data->id);
        }

        foreach (self::PROTECTED_INPUT_ATTRIBUTES as $protectedAttribute) {
            unset($data->$protectedAttribute);
        }

        if (isset($data->enabled) && !$data->enabled) {
            $data->data = null;
            $data->isLocked = false;
        }

        /** @var ExternalAccount $entity */
        $entity = $this->runWithDuplicateKeyRetry(
            fn (): ExternalAccount => $this->entityManager->getTransactionManager()->run(
                function () use ($id, $data): ExternalAccount {
                    $repository = $this->entityManager->getRDBRepositoryByClass(ExternalAccount::class);

                    $entity = $this->lockExternalAccountWithDeleted($id);

                    if ($entity !== null && $entity->getId() !== $id) {
                        throw new NotFound();
                    }

                    if ($entity === null) {
                        $entity = $repository->getNew();
                        $entity->set(Attribute::ID, $id);
                    } else if ((bool) $entity->get(Attribute::DELETED)) {
                        $this->restoreDeletedExternalAccount($id);
                        $entity = $this->lockExternalAccountWithDeleted($id);

                        if ($entity === null || $entity->getId() !== $id) {
                            throw new NotFound();
                        }
                    }

                    $entity->setMultiple($data);
                    $entity->set(Attribute::ID, $id);

                    $this->entityManager->saveEntity($entity);

                    return $entity;
                }
            )
        );

        $this->clearSecretAttributes($entity, $integration);

        return $entity->getValueMap();
    }

    private function lockExternalAccountWithDeleted(string $id): ?ExternalAccount
    {
        $query = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from(ExternalAccount::ENTITY_TYPE)
            ->where([Attribute::ID => $id])
            ->forUpdate()
            ->withDeleted()
            ->build();

        return $this->entityManager
            ->getRDBRepositoryByClass(ExternalAccount::class)
            ->clone($query)
            ->findOne();
    }

    private function restoreDeletedExternalAccount(string $id): void
    {
        $update = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(ExternalAccount::ENTITY_TYPE)
            ->set([
                Attribute::DELETED => false,
                'data' => null,
                'enabled' => false,
                'isLocked' => false,
            ])
            ->where([Attribute::ID => $id])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);
    }

    /**
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    private function runWithDuplicateKeyRetry(Closure $callback): mixed
    {
        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                return $callback();
            } catch (PDOException $e) {
                if (
                    !$this->isDuplicateKeyException($e) ||
                    $attempt >= self::MAX_DUPLICATE_KEY_ATTEMPTS
                ) {
                    throw $e;
                }
            }
        }
    }

    private function isDuplicateKeyException(PDOException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? (string) $e->getCode();
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return ($sqlState === '23000' && $driverCode === 1062) || $sqlState === '23505';
    }

    /**
     * @internal
     * @throws BadRequest
     * @throws Forbidden
     * @throws NotFound
     * @throws Error
     */
    public function authorizationCode(string $id, string $code): void
    {
        [$integration, $userId] = $this->parseId($id);

        $this->processAccessCheck($integration, $userId);

        $this->oAuthService->authorizationCode($integration, $userId, $code);
    }

    /**
     * @return array{0: string, 1: string}
     * @throws BadRequest
     */
    private function parseId(string $id): array
    {
        $parts = explode('__', $id);

        if (
            count($parts) !== 2 ||
            $parts[0] === '' ||
            $parts[1] === '' ||
            preg_match('/\A[A-Za-z0-9_-]+\z/', $parts[0]) !== 1 ||
            trim($parts[1]) !== $parts[1]
        ) {
            throw new BadRequest("Invalid ExternalAccount ID.");
        }

        return [$parts[0], $parts[1]];
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function processAccessCheck(string $integration, string $userId): void
    {
        if (!$this->acl->checkScope(ExternalAccount::ENTITY_TYPE)) {
            throw new Forbidden();
        }

        if ($this->user->getId() !== $userId && !$this->acl->checkAdmin()) {
            throw new Forbidden();
        }

        /** @var ?User $targetUser */
        $targetUser = $this->entityManager->getEntityById(User::ENTITY_TYPE, $userId);

        if (!$targetUser || $targetUser->getId() !== $userId) {
            throw new NotFound();
        }

        if ($targetUser->isSystem() || $targetUser->isPortal() || $targetUser->isApi()) {
            throw new Forbidden();
        }

        if ($targetUser->isSuperAdmin() && !$this->user->isSuperAdmin()) {
            throw new Forbidden();
        }

        $allIntegrations = $this->metadata->get('integrations') ?? [];

        if (!is_array($allIntegrations) || !array_key_exists($integration, $allIntegrations)) {
            throw new NotFound();
        }

        if (!$this->metadata->get(['integrations', $integration, 'allowUserAccounts'])) {
            throw new Forbidden();
        }

        $userAccountAclScope = $this->metadata->get(['integrations', $integration, 'userAccountAclScope']);

        if (is_string($userAccountAclScope) && $userAccountAclScope !== '' && !$this->acl->checkScope($userAccountAclScope)) {
            throw new Forbidden();
        }
    }

    private function clearSecretAttributes(ExternalAccount $entity, string $integration): void
    {
        /** @var list<string> $secretAttributeList */
        $secretAttributeList =
            $this->metadata->get(['integrations', $integration, 'externalAccountSecretAttributeList']) ?? [];

        foreach (array_unique([...self::DEFAULT_SECRET_ATTRIBUTES, ...$secretAttributeList]) as $attribute) {
            $entity->clear($attribute);
        }
    }
}
