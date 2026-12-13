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

namespace Espo\Tools\Lock;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\ErrorSilent;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\MassAction\Result;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Collection;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Exceptions\ValidationException;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Type\AttributeType;
use WeakReference;

class LockService
{
    public function __construct(
        private Acl $acl,
        private EntityManager $entityManager,
        private LockMetadataProvider $lockMetadataProvider,
        private ?User $user = null,
    ) {}

    /**
     * @param Collection<Entity> $collection
     */
    public function massLock(Collection $collection): Result
    {
        $count = 0;

        foreach ($collection as $entity) {
            try {
                $this->lock($entity);
            } catch (Error|Forbidden|BadRequest|Conflict|NotFound|ValidationException) {
                continue;
            }

            $count++;
        }

        return new Result(count: $count);
    }

    /**
     * @param Collection<Entity> $collection
     */
    public function massUnlock(Collection $collection): Result
    {
        $count = 0;

        foreach ($collection as $entity) {
            try {
                $this->unlock($entity);
            } catch (Error|Forbidden|BadRequest|Conflict|NotFound|ValidationException) {
                continue;
            }

            $count++;
        }

        return new Result(count: $count);
    }

    public function isEnabled(string $entityType): bool
    {
        return $this->lockMetadataProvider->isEnabled($entityType);
    }

    public function isAllowed(string $entityType): bool
    {
        if (!$this->acl->checkScope($entityType, Acl\Table::ACTION_EDIT)) {
            return false;
        }

        if ($this->acl->getPermissionLevel(Acl\Permission::LOCK) !== Acl\Table::LEVEL_YES) {
            return false;
        }

        return true;
    }

    /**
     * @throws Error
     * @throws Forbidden
     * @throws BadRequest
     * @throws Conflict
     * @throws NotFound
     * @throws ValidationException
     */
    public function lock(Entity $entity): void
    {
        $this->check($entity);

        $this->setLockState($entity, true);
    }

    /**
     * @throws Error
     * @throws Forbidden
     * @throws BadRequest
     * @throws Conflict
     * @throws NotFound
     * @throws ValidationException
     */
    public function unlock(Entity $entity): void
    {
        $this->check($entity);

        $this->setLockState($entity, false);
    }

    /**
     * @throws BadRequest
     * @throws Conflict
     * @throws Forbidden
     * @throws NotFound
     * @throws ValidationException
     */
    private function setLockState(Entity $entity, bool $locked): void
    {
        $entityType = $entity->getEntityType();
        $id = $entity->getId();

        $transactionManager = $this->entityManager->getTransactionManager();

        $transactionManager->run(function () use ($entity, $entityType, $id, $locked, $transactionManager): void {
            $liveEntity = $this->fetchLockedEntityForUpdate($entityType, $id);

            if (!$liveEntity) {
                throw new NotFound("Record not found.");
            }

            if (!$this->acl->checkEntityEdit($liveEntity)) {
                throw new ForbiddenSilent("No edit access.");
            }

            $isCurrentlyLocked = (bool) $liveEntity->get(Field::IS_LOCKED);

            if ($locked && $isCurrentlyLocked) {
                throw new BadRequest("Already locked.");
            }

            if (!$locked && !$isCurrentlyLocked) {
                throw new BadRequest("Already unlocked.");
            }

            $liveEntity->set(Field::IS_LOCKED, $locked);

            $saveOptions = [
                'skipFormula' => true,
            ];

            if ($this->user !== null && $this->user->hasId()) {
                $saveOptions[SaveOption::MODIFIED_BY_ID] = $this->user->getId();
            }

            $entityRef = WeakReference::create($entity);

            if ($entity instanceof BaseEntity) {
                $saveState = $entity->captureSaveState();

                $transactionManager->addAfterRollbackCallback(
                    static function () use ($entityRef, $saveState): void {
                        $target = $entityRef->get();

                        if ($target instanceof BaseEntity) {
                            $target->restoreSaveState($saveState);
                        }
                    }
                );
            } else {
                $hadValue = $entity->has(Field::IS_LOCKED);
                $prevValue = $hadValue ? $entity->get(Field::IS_LOCKED) : null;
                $hadFetched = $entity->hasFetched(Field::IS_LOCKED);
                $prevFetched = $hadFetched ? $entity->getFetched(Field::IS_LOCKED) : null;

                $transactionManager->addAfterRollbackCallback(
                    static function () use ($entityRef, $hadValue, $prevValue, $hadFetched, $prevFetched): void {
                        $target = $entityRef->get();

                        if ($target === null) {
                            return;
                        }

                        if ($hadValue) {
                            $target->set(Field::IS_LOCKED, $prevValue);
                        } else {
                            $target->clear(Field::IS_LOCKED);
                        }

                        if ($hadFetched) {
                            $target->setFetched(Field::IS_LOCKED, $prevFetched);
                        }
                    }
                );
            }

            $this->entityManager->saveEntity($liveEntity, $saveOptions);

            $entity->set(Field::IS_LOCKED, $locked);
            $entity->setFetched(Field::IS_LOCKED, $locked);
        });
    }

    private function fetchLockedEntityForUpdate(string $entityType, string $id): ?Entity
    {
        $builder = $this->entityManager
            ->getRDBRepository($entityType)
            ->where([Attribute::ID => $id])
            ->forUpdate();

        $ownAttrs = $this->getOwnStorableAttributeList($entityType);

        if ($ownAttrs !== []) {
            $builder->select($ownAttrs);
        }

        return $builder->findOne();
    }

    /**
     * Select only own-table storable columns to prevent LEFT JOIN lock amplification
     * on MariaDB and PostgreSQL SQLSTATE 0A000 on FOR UPDATE with outer joins.
     *
     * @return list<string>
     */
    private function getOwnStorableAttributeList(string $entityType): array
    {
        $entityDefs = $this->entityManager->getDefs()->tryGetEntity($entityType);

        if ($entityDefs === null) {
            return [];
        }

        $attrs = [];

        foreach ($entityDefs->getAttributeList() as $attrDefs) {
            if (
                $attrDefs->isNotStorable() ||
                $attrDefs->getType() === AttributeType::FOREIGN ||
                $attrDefs->getParam('select') !== null
            ) {
                continue;
            }

            $source = $attrDefs->getParam('source');

            if (is_string($source) && $source !== '' && $source !== 'db') {
                continue;
            }

            $attrs[] = $attrDefs->getName();
        }

        return $attrs;
    }

    /**
     * @throws Error
     * @throws Forbidden
     */
    private function check(Entity $entity): void
    {
        if (!$this->isEnabled($entity->getEntityType())) {
            throw new ErrorSilent("Lock is not enabled.");
        }

        if ($this->acl->getPermissionLevel(Acl\Permission::LOCK) !== Acl\Table::LEVEL_YES) {
            throw new ForbiddenSilent("Not lock permission.");
        }

        if (!$this->acl->checkEntityEdit($entity)) {
            throw new ForbiddenSilent("No edit access.");
        }
    }
}
