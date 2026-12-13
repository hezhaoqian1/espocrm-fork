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

namespace Espo\Hooks\Role;

use Closure;
use Espo\Core\Acl\Cache\Clearer;
use Espo\Core\DataManager;
use Espo\Core\Di\EntityManagerAware;
use Espo\Core\Hook\Hook\AfterMassRelate;
use Espo\Core\Hook\Hook\AfterRelate;
use Espo\Core\Hook\Hook\AfterRemove;
use Espo\Core\Hook\Hook\AfterSave;
use Espo\Core\Hook\Hook\AfterUnrelate;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\Option\MassRelateOptions;
use Espo\ORM\Repository\Option\RelateOptions;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\Repository\Option\UnrelateOptions;

/**
 * @implements AfterSave<Role>
 * @implements AfterRemove<Role>
 * @implements AfterRelate<Role>
 * @implements AfterUnrelate<Role>
 * @implements AfterMassRelate<Role>
 * @noinspection PhpUnused
 */
class ClearAclCache implements AfterSave, AfterRemove, AfterRelate, AfterUnrelate, AfterMassRelate, EntityManagerAware
{
    private ?EntityManager $entityManager = null;

    public function __construct(
        private Clearer $clearer,
        private DataManager $dataManager,
    ) {}

    public function setEntityManager(EntityManager $entityManager): void
    {
        $this->entityManager = $entityManager;
    }

    public function afterSave(Entity $entity, SaveOptions $options): void
    {
        $this->runOrDefer(function (): void {
            $this->clearer->clearForAllInternalUsers();
            $this->dataManager->updateCacheTimestamp();
        });
    }

    public function afterRemove(Entity $entity, RemoveOptions $options): void
    {
        $this->runOrDefer(function (): void {
            $this->clearer->clearForAllInternalUsers();
            $this->dataManager->updateCacheTimestamp();
        });
    }

    public function afterRelate(
        Entity $entity,
        string $relationName,
        Entity $relatedEntity,
        array $columnData,
        RelateOptions $options
    ): void {
        $this->clearForRelation($relationName, $relatedEntity);
    }

    public function afterUnrelate(
        Entity $entity,
        string $relationName,
        Entity $relatedEntity,
        UnrelateOptions $options
    ): void {
        $this->clearForRelation($relationName, $relatedEntity);
    }

    public function afterMassRelate(
        Entity $entity,
        string $relationName,
        Select $query,
        array $columnData,
        MassRelateOptions $options
    ): void {
        if ($relationName !== Role::LINK_USERS && $relationName !== Role::LINK_TEAMS) {
            return;
        }

        $this->runOrDefer(function (): void {
            $this->clearer->clearForAllInternalUsers();
            $this->dataManager->updateCacheTimestamp();
        });
    }

    private function clearForRelation(string $relationName, Entity $relatedEntity): void
    {
        if ($relationName === Role::LINK_USERS && $relatedEntity instanceof User) {
            $this->runOrDefer(function () use ($relatedEntity): void {
                $this->clearer->clearForUser($relatedEntity);
                $this->dataManager->updateCacheTimestamp();
            });

            return;
        }

        if ($relationName === Role::LINK_TEAMS) {
            $this->runOrDefer(function (): void {
                $this->clearer->clearForAllInternalUsers();
                $this->dataManager->updateCacheTimestamp();
            });
        }
    }

    /**
     * @param Closure(): void $fn
     */
    private function runOrDefer(Closure $fn): void
    {
        if ($this->entityManager !== null) {
            $txManager = $this->entityManager->getTransactionManager();

            if ($txManager->getLevel() > 0) {
                $txManager->addAfterCommitCallback($fn);

                return;
            }
        }

        $fn();
    }
}
