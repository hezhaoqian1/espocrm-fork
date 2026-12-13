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
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\Option\MassRelateOptions;
use Espo\ORM\Repository\Option\RelateOptions;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\Option\UnrelateOptions;
use WeakReference;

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
            $teamId = $entity->getId();
            // Snapshot loaded attribute state BEFORE executing UPDATE so partially-loaded User
            // entities do not lazy-load the already-updated NULL inside the same transaction.
            $isBaseEntity = $relatedEntity instanceof BaseEntity;
            $hasDefaultTeam = $isBaseEntity
                ? $relatedEntity->hasLoadedAttribute('defaultTeamId')
                : $relatedEntity->has('defaultTeamId');
            $currentDefaultTeamId = $hasDefaultTeam ? $relatedEntity->get('defaultTeamId') : null;
            $hasFetchedDefaultTeam = $isBaseEntity
                ? $relatedEntity->hasLoadedFetchedAttribute('defaultTeamId')
                : $relatedEntity->hasFetched('defaultTeamId');
            $fetchedDefaultTeamId = $hasFetchedDefaultTeam ? $relatedEntity->getFetched('defaultTeamId') : null;
            $hasDefaultTeamName = $isBaseEntity
                ? $relatedEntity->hasLoadedAttribute('defaultTeamName')
                : $relatedEntity->has('defaultTeamName');
            $prevDefaultTeamName = $hasDefaultTeamName ? $relatedEntity->get('defaultTeamName') : null;
            $hasFetchedDefaultTeamName = $isBaseEntity
                ? $relatedEntity->hasLoadedFetchedAttribute('defaultTeamName')
                : $relatedEntity->hasFetched('defaultTeamName');
            $prevFetchedDefaultTeamName = $hasFetchedDefaultTeamName
                ? $relatedEntity->getFetched('defaultTeamName')
                : null;

            $update = $this->entityManager
                ->getQueryBuilder()
                ->update()
                ->in(User::ENTITY_TYPE)
                ->set(['defaultTeamId' => null])
                ->where([
                    Attribute::ID => $relatedEntity->getId(),
                    'defaultTeamId' => $teamId,
                ])
                ->build();

            $sth = $this->entityManager->getQueryExecutor()->execute($update);

            if ($sth->rowCount() > 0) {
                $matchesCurrent = $hasDefaultTeam && is_string($currentDefaultTeamId) && $currentDefaultTeamId === $teamId;
                $matchesFetched = $hasFetchedDefaultTeam && is_string($fetchedDefaultTeamId) && $fetchedDefaultTeamId === $teamId;
                $txManager = $this->entityManager->getTransactionManager();

                if ($matchesCurrent || $matchesFetched) {
                    if ($txManager->getLevel() > 0) {
                        $userRef = WeakReference::create($relatedEntity);
                        $txManager->addAfterRollbackCallback(
                            static function () use (
                                $userRef,
                                $matchesCurrent,
                                $currentDefaultTeamId,
                                $matchesFetched,
                                $fetchedDefaultTeamId,
                                $hasDefaultTeamName,
                                $prevDefaultTeamName,
                                $hasFetchedDefaultTeamName,
                                $prevFetchedDefaultTeamName
                            ): void {
                                $u = $userRef->get();

                                if ($u === null) {
                                    return;
                                }

                                if ($matchesCurrent) {
                                    $u->set('defaultTeamId', $currentDefaultTeamId);

                                    if ($hasDefaultTeamName) {
                                        $u->set('defaultTeamName', $prevDefaultTeamName);
                                    }
                                }

                                if ($matchesFetched) {
                                    $u->setFetched('defaultTeamId', $fetchedDefaultTeamId);

                                    if ($hasFetchedDefaultTeamName && $prevFetchedDefaultTeamName !== null) {
                                        $u->setFetched('defaultTeamName', $prevFetchedDefaultTeamName);
                                    }
                                }
                            }
                        );
                    }

                    if ($matchesCurrent) {
                        $relatedEntity->set('defaultTeamId', null);

                        if ($hasDefaultTeamName) {
                            $relatedEntity->set('defaultTeamName', null);
                        }
                    }

                    if ($matchesFetched) {
                        $relatedEntity->setFetched('defaultTeamId', null);

                        if ($hasFetchedDefaultTeamName && $prevFetchedDefaultTeamName !== null) {
                            $relatedEntity->setFetched('defaultTeamName', null);
                        }
                    }
                } elseif (
                    $isBaseEntity &&
                    !$hasDefaultTeam &&
                    !$hasFetchedDefaultTeam &&
                    $txManager->getLevel() > 0
                ) {
                    $userRef = WeakReference::create($relatedEntity);
                    $txManager->addAfterRollbackCallback(
                        static function () use ($userRef, $teamId): void {
                            $u = $userRef->get();

                            if (!$u instanceof BaseEntity) {
                                return;
                            }

                            if ($u->hasLoadedFetchedAttribute('defaultTeamId') && $u->getFetched('defaultTeamId') === null) {
                                $u->setFetched('defaultTeamId', $teamId);
                            }

                            if (
                                $u->hasLoadedAttribute('defaultTeamId') &&
                                !$u->isAttributeWritten('defaultTeamId') &&
                                $u->get('defaultTeamId') === null
                            ) {
                                $u->set('defaultTeamId', $teamId);
                            }
                        }
                    );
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
