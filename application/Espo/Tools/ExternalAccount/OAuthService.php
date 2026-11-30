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
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\ExternalAccount\ClientManager;
use Espo\Core\ExternalAccount\Clients\OAuth2Abstract;
use Espo\Core\HookManager;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Entities\ExternalAccount;
use Espo\Entities\Integration;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Exception;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * @since 10.0.0
 */
class OAuthService
{
    private const int MAX_DUPLICATE_KEY_ATTEMPTS = 4;

    public function __construct(
        private EntityManager $entityManager,
        private HookManager $hookManager,
        private ClientManager $clientManager,
    ) {}

    /**
     * @throws Error
     * @throws NotFound
     */
    public function authorizationCode(string $integration, string $userId, string $code): void
    {
        $integrationEntity = $this->entityManager
            ->getRDBRepositoryByClass(Integration::class)
            ->getById($integration);

        if (!$integrationEntity || $integrationEntity->getId() !== $integration) {
            throw new NotFound();
        }

        if (!$integrationEntity->isEnabled()) {
            throw new Error("$integration is disabled.");
        }

        $entityId = $integration . '__' . $userId;

        $client = $this->createClientForAuthorization($integration, $userId, $entityId);

        if (!$client instanceof OAuth2Abstract) {
            throw new RuntimeException("Could not load client for $integration.");
        }

        $result = $client->getAccessTokenFromAuthorizationCode($code);

        if (!$result || empty($result['accessToken'])) {
            throw new Error("Could not get access token for $integration.");
        }

        /** @var ExternalAccount $savedEntity */
        $savedEntity = $this->runWithDuplicateKeyRetry(
            fn (): ExternalAccount => $this->entityManager->getTransactionManager()->run(
                function () use ($entityId, $result): ExternalAccount {
                    $repository = $this->entityManager->getRDBRepositoryByClass(ExternalAccount::class);

                    $lockedEntity = $this->lockExternalAccountWithDeleted($entityId);

                    if ($lockedEntity !== null && $lockedEntity->getId() !== $entityId) {
                        throw new NotFound();
                    }

                    if ($lockedEntity === null) {
                        $lockedEntity = $repository->getNew();
                        $lockedEntity->set(Attribute::ID, $entityId);
                    } else if ((bool) $lockedEntity->get(Attribute::DELETED)) {
                        $this->restoreDeletedExternalAccount($entityId);
                        $lockedEntity = $this->lockExternalAccountWithDeleted($entityId);

                        if ($lockedEntity === null || $lockedEntity->getId() !== $entityId) {
                            throw new NotFound();
                        }
                    }

                    $lockedEntity->setIsEnabled(true);
                    $lockedEntity->clear('accessToken');
                    $lockedEntity->clear('refreshToken');
                    $lockedEntity->clear('tokenType');
                    $lockedEntity->clear('expiresAt');
                    $lockedEntity->setRefreshTokenAttempts(null);

                    foreach ($result as $name => $value) {
                        $lockedEntity->set($name, $value);
                    }

                    $lockedEntity->setIsLocked(false);

                    $this->entityManager->saveEntity($lockedEntity);

                    return $lockedEntity;
                }
            )
        );

        $this->hookManager->process('ExternalAccount', 'afterConnect', $savedEntity, [
            'integration' => $integration,
            'userId' => $userId,
            'code' => $code,
        ]);
    }

    /**
     * Instantiates the OAuth2 client without committing any temporary ExternalAccount row
     * prior to HTTP token exchange, preventing concurrent-callback row deletion races and
     * orphan rows on failure/crash.
     *
     * @throws NotFound
     */
    private function createClientForAuthorization(string $integration, string $userId, string $entityId): ?object
    {
        $repository = $this->entityManager->getRDBRepositoryByClass(ExternalAccount::class);

        $existing = $repository
            ->where([Attribute::ID => $entityId])
            ->findOne();

        if ($existing !== null && $existing->getId() !== $entityId) {
            throw new NotFound();
        }

        if ($existing !== null && $existing->isEnabled()) {
            $client = $this->getClient($integration, $userId);

            if ($client !== null) {
                return $client;
            }
        }

        $rollbackSentinel = new class () extends RuntimeException {};
        $client = null;

        try {
            $this->runWithDuplicateKeyRetry(
                function () use ($integration, $userId, $entityId, $repository, $rollbackSentinel, &$client): void {
                    $this->entityManager->getTransactionManager()->run(
                        function () use ($integration, $userId, $entityId, $repository, $rollbackSentinel, &$client): void {
                            $lockedEntity = $this->lockExternalAccountWithDeleted($entityId);

                            if ($lockedEntity !== null && $lockedEntity->getId() !== $entityId) {
                                throw new NotFound();
                            }

                            if ($lockedEntity === null) {
                                $lockedEntity = $repository->getNew();
                                $lockedEntity->set(Attribute::ID, $entityId);
                            } else if ((bool) $lockedEntity->get(Attribute::DELETED)) {
                                $this->restoreDeletedExternalAccount($entityId);
                                $lockedEntity = $this->lockExternalAccountWithDeleted($entityId);

                                if ($lockedEntity === null || $lockedEntity->getId() !== $entityId) {
                                    throw new NotFound();
                                }
                            }

                            if (!$lockedEntity->isEnabled()) {
                                $lockedEntity->setIsEnabled(true);
                                $this->entityManager->saveEntity($lockedEntity, [
                                    SaveOption::SKIP_HOOKS => true,
                                ]);
                            }

                            $client = $this->getClient($integration, $userId);

                            throw $rollbackSentinel;
                        }
                    );
                }
            );
        } catch (Throwable $e) {
            if ($e !== $rollbackSentinel) {
                throw $e;
            }
        }

        return $client;
    }

    private function lockExternalAccountWithDeleted(string $entityId): ?ExternalAccount
    {
        $query = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from(ExternalAccount::ENTITY_TYPE)
            ->where([Attribute::ID => $entityId])
            ->forUpdate()
            ->withDeleted()
            ->build();

        return $this->entityManager
            ->getRDBRepositoryByClass(ExternalAccount::class)
            ->clone($query)
            ->findOne();
    }

    private function restoreDeletedExternalAccount(string $entityId): void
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
            ->where([Attribute::ID => $entityId])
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

    public function ping(string $integration, string $userId): bool
    {
        try {
            $client = $this->getClient($integration, $userId);

            if (!$client) {
                return false;
            }

            if (!$client instanceof OAuth2Abstract) {
                throw new Exception("Could not load client for $integration.");
            }

            return $client->ping();
        } catch (Exception) {}

        return false;
    }

    /**
     * @throws NotFound
     * @throws Error
     */
    private function getClient(string $integration, string $id): ?object
    {
        $entity = $this->entityManager->getRDBRepositoryByClass(Integration::class)->getById($integration);

        if (!$entity || $entity->getId() !== $integration) {
            throw new NotFound();
        }

        if (!$entity->isEnabled()) {
            throw new Error("$integration is disabled.");
        }

        return $this->clientManager->create($integration, $id);
    }
}
