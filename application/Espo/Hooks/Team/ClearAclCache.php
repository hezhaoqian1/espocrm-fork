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

namespace Espo\Hooks\Team;

use Espo\Core\Acl\Cache\Clearer;
use Espo\Core\DataManager;
use Espo\Core\Di\EntityManagerAware;
use Espo\Core\Hook\Hook\AfterMassRelate;
use Espo\Core\Hook\Hook\AfterRelate;
use Espo\Core\Hook\Hook\AfterRemove;
use Espo\Core\Hook\Hook\AfterUnrelate;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\Option\MassRelateOptions;
use Espo\ORM\Repository\Option\RelateOptions;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\Option\UnrelateOptions;

/**
 * @implements AfterRemove<Team>
 * @implements AfterRelate<Team>
 * @implements AfterUnrelate<Team>
 * @implements AfterMassRelate<Team>
 * @noinspection PhpUnused
 */
class ClearAclCache implements AfterRemove, AfterRelate, AfterUnrelate, AfterMassRelate, EntityManagerAware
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

    public function afterRemove(Entity $entity, RemoveOptions $options): void
    {
        if ($this->entityManager !== null) {
            $update = $this->entityManager
                ->getQueryBuilder()
                ->update()
                ->in(User::ENTITY_TYPE)
                ->set(['defaultTeamId' => null])
                ->where(['defaultTeamId' => $entity->getId()])
                ->build();

            $this->entityManager->getQueryExecutor()->execute($update);
        }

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
        if ($relationName === 'users' && $this->entityManager !== null) {
            $hasDefaultTeam = $relatedEntity->has('defaultTeamId');
            $defaultTeamId = $hasDefaultTeam ? $relatedEntity->get('defaultTeamId') : null;

            if (!$hasDefaultTeam || (is_string($defaultTeamId) && $defaultTeamId === $entity->getId())) {
                $update = $this->entityManager
                    ->getQueryBuilder()
                    ->update()
                    ->in(User::ENTITY_TYPE)
                    ->set(['defaultTeamId' => null])
                    ->where([
                        Attribute::ID => $relatedEntity->getId(),
                        'defaultTeamId' => $entity->getId(),
                    ])
                    ->build();

                $this->entityManager->getQueryExecutor()->execute($update);

                if ($hasDefaultTeam) {
                    $prevDefaultTeamId = $defaultTeamId;
                    $hasDefaultTeamName = $relatedEntity->has('defaultTeamName');
                    $prevDefaultTeamName = $hasDefaultTeamName ? $relatedEntity->get('defaultTeamName') : null;
                    $txManager = $this->entityManager->getTransactionManager();

                    if ($txManager->getLevel() > 0) {
                        $txManager->addAfterRollbackCallback(
                            static function () use (
                                $relatedEntity,
                                $prevDefaultTeamId,
                                $hasDefaultTeamName,
                                $prevDefaultTeamName
                            ): void {
                                $relatedEntity->set('defaultTeamId', $prevDefaultTeamId);

                                if ($hasDefaultTeamName) {
                                    $relatedEntity->set('defaultTeamName', $prevDefaultTeamName);
                                }
                            }
                        );
                    }

                    $relatedEntity->set('defaultTeamId', null);

                    if ($hasDefaultTeamName) {
                        $relatedEntity->set('defaultTeamName', null);
                    }
                }
            }
        }

        $this->clearForRelation($relationName, $relatedEntity);
    }

    public function afterMassRelate(
        Entity $entity,
        string $relationName,
        Select $query,
        array $columnData,
        MassRelateOptions $options
    ): void {
        if ($relationName !== 'users' && $relationName !== 'roles') {
            return;
        }

        $this->runOrDefer(function (): void {
            $this->clearer->clearForAllInternalUsers();
            $this->dataManager->updateCacheTimestamp();
        });
    }

    private function clearForRelation(string $relationName, Entity $relatedEntity): void
    {
        if ($relationName === 'users' && $relatedEntity instanceof User) {
            $this->runOrDefer(function () use ($relatedEntity): void {
                $this->clearer->clearForUser($relatedEntity);
                $this->dataManager->updateCacheTimestamp();
            });

            return;
        }

        if ($relationName === 'roles') {
            $this->runOrDefer(function (): void {
                $this->clearer->clearForAllInternalUsers();
                $this->dataManager->updateCacheTimestamp();
            });
        }
    }

    /**
     * @param \Closure(): void $fn
     */
    private function runOrDefer(\Closure $fn): void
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
