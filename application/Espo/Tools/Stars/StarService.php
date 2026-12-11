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

namespace Espo\Tools\Stars;

use Espo\Core\Exceptions\Error\Body;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\DateTime;
use Espo\Core\Utils\Metadata;
use Espo\Entities\StarSubscription;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use PDOException;

class StarService
{
    public function __construct(
        private EntityManager $entityManager,
        private Metadata $metadata,
        private Config $config
    ) {}

    public function isStarred(Entity $entity, User $user): bool
    {
        return (bool) $this->entityManager
            ->getRDBRepository(StarSubscription::ENTITY_TYPE)
            ->select([Attribute::ID])
            ->where([
                'userId' => $user->getId(),
                'entityType' => $entity->getEntityType(),
                'entityId' => $entity->getId(),
            ])
            ->findOne();
    }

    public function isEnabled(string $entityType): bool
    {
        if ($entityType === '' || trim($entityType) !== $entityType) {
            return false;
        }

        return
            (bool) $this->metadata->get(['scopes', $entityType, 'stars']) &&
            (bool) $this->metadata->get(['scopes', $entityType, 'entity']) &&
            !$this->metadata->get(['scopes', $entityType, 'disabled']) &&
            !$this->metadata->get(['entityDefs', $entityType, 'skipRebuild']);
    }

    /**
     * @throws Forbidden
     */
    public function star(Entity $entity, User $user): void
    {
        if (
            !$this->hasValidId($entity) ||
            !$this->hasValidId($user) ||
            $user->isSystem() ||
            !$this->isEnabled($entity->getEntityType())
        ) {
            throw new Forbidden();
        }

        $limit = $this->resolveLimit();

        try {
            $this->entityManager->getTransactionManager()->run(
                function () use ($entity, $user, $limit): void {
                    if ($limit !== null) {
                        // Lock per-user row first so InnoDB REPEATABLE READ & PostgreSQL serialize concurrent starsLimit checks.
                        $this->entityManager
                            ->getRDBRepositoryByClass(User::class)
                            ->select([Attribute::ID])
                            ->where([Attribute::ID => $user->getId()])
                            ->forUpdate()
                            ->findOne();
                    }

                    if ($this->isStarred($entity, $user)) {
                        return;
                    }

                    if ($limit !== null) {
                        $this->checkLimit($entity->getEntityType(), $user, $limit);
                    }

                    $this->entityManager->createEntity(StarSubscription::ENTITY_TYPE, [
                        'entityId' => $entity->getId(),
                        'entityType' => $entity->getEntityType(),
                        'userId' => $user->getId(),
                        Field::CREATED_AT => DateTime::getSystemNowString(),
                    ]);
                }
            );
        } catch (PDOException $e) {
            if ($this->isDuplicateKeyException($e)) {
                // Duplicate.
                return;
            }

            throw $e;
        }
    }

    /**
     * @throws Forbidden
     */
    public function unstar(Entity $entity, User $user): void
    {
        if (
            !$this->hasValidId($entity) ||
            !$this->hasValidId($user) ||
            $user->isSystem() ||
            !$this->isEnabled($entity->getEntityType())
        ) {
            throw new Forbidden();
        }

        $delete = $this->entityManager->getQueryBuilder()
            ->delete()
            ->from(StarSubscription::ENTITY_TYPE)
            ->where([
                'userId' => $user->getId(),
                'entityId' => $entity->getId(),
                'entityType' => $entity->getEntityType(),
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($delete);
    }

    private function hasValidId(Entity $entity): bool
    {
        if (!$entity->hasId()) {
            return false;
        }

        $id = $entity->get(Attribute::ID);

        if (is_string($id) && trim($id) === '') {
            return false;
        }

        return true;
    }

    private function isDuplicateKeyException(PDOException $e): bool
    {
        $code = (string) $e->getCode();
        $sqlState = isset($e->errorInfo[0]) ? (string) $e->errorInfo[0] : '';

        if ($code === '23505' || $sqlState === '23505') {
            return true;
        }

        if ($code === '23000' || $sqlState === '23000') {
            $driverCode = $e->errorInfo[1] ?? null;

            if ($driverCode !== null) {
                return in_array((int) $driverCode, [1062, 1169], true);
            }

            return true;
        }

        return false;
    }

    private function resolveLimit(): ?int
    {
        $limit = $this->config->get('starsLimit');

        if (is_string($limit) && preg_match('/\A-?\d+\z/', trim($limit)) === 1) {
            $limit = (int) trim($limit);
        }

        if (!is_int($limit)) {
            return null;
        }

        return $limit;
    }

    /**
     * @throws Forbidden
     */
    private function checkLimit(string $entityType, User $user, int $limit): void
    {
        $count = $this->entityManager
            ->getRDBRepositoryByClass(StarSubscription::class)
            ->where([
                'userId' => $user->getId(),
                'entityType' => $entityType,
            ])
            ->count();

        if ($count >= $limit) {
            throw Forbidden::createWithBody(
                'starsLimitExceeded',
                Body::create()->withMessageTranslation('starsLimitExceeded')
            );
        }
    }
}
