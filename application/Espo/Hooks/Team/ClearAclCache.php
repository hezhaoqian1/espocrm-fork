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
use Espo\Core\Name\Field;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\Option\MassRelateOptions;
use Espo\ORM\Repository\Option\RelateOptions;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\Option\UnrelateOptions;
use PDOException;
use Throwable;
use WeakMap;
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
    /** @var ?WeakMap<BaseEntity, array{valueSeq: int, fetchedSeq: int}> */
    private static ?WeakMap $rollbackClearedDefaultTeamName = null;

    private static int $rollbackClearSeq = 0;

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
            $hasTeamName = ($entity instanceof BaseEntity && $entity->isPartiallyLoaded())
                ? $entity->hasLoadedAttribute(Field::NAME)
                : $entity->has(Field::NAME);
            $rawTeamName = $hasTeamName ? $entity->get(Field::NAME) : null;
            $teamName = is_string($rawTeamName) ? $rawTeamName : null;

            // Snapshot loaded attribute state BEFORE executing UPDATE so partially-loaded User
            // entities do not lazy-load the already-updated NULL inside the same transaction.
            $isBaseEntity = $relatedEntity instanceof BaseEntity;
            $hasDefaultTeam = $isBaseEntity
                ? $relatedEntity->hasLoadedAttribute('defaultTeamId')
                : $relatedEntity->has('defaultTeamId');
            $currentDefaultTeamId = $hasDefaultTeam ? $relatedEntity->get('defaultTeamId') : null;
            $wasWrittenDefaultTeam = $isBaseEntity ? $relatedEntity->isAttributeWritten('defaultTeamId') : true;
            $hasFetchedDefaultTeam = $isBaseEntity
                ? $relatedEntity->hasLoadedFetchedAttribute('defaultTeamId')
                : $relatedEntity->hasFetched('defaultTeamId');
            $fetchedDefaultTeamId = $hasFetchedDefaultTeam ? $relatedEntity->getFetched('defaultTeamId') : null;
            $hasDefaultTeamName = $isBaseEntity
                ? $relatedEntity->hasLoadedAttribute('defaultTeamName')
                : $relatedEntity->has('defaultTeamName');
            $prevDefaultTeamName = $hasDefaultTeamName ? $relatedEntity->get('defaultTeamName') : null;
            $wasWrittenDefaultTeamName = $isBaseEntity ? $relatedEntity->isAttributeWritten('defaultTeamName') : true;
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

                $needsUnfetchedDefaultTeam = $isBaseEntity && !$hasFetchedDefaultTeam;
                $needsUnfetchedDefaultTeamName = $isBaseEntity &&
                    !$hasFetchedDefaultTeamName &&
                    ($matchesFetched || !$hasFetchedDefaultTeam);

                if (
                    ($matchesCurrent || $matchesFetched || $needsUnfetchedDefaultTeam || $needsUnfetchedDefaultTeamName) &&
                    $txManager->getLevel() > 0
                ) {
                    if ($teamName === null && $needsUnfetchedDefaultTeamName) {
                        $teamName = $this->fetchTeamName($teamId);
                    }

                    $userRef = WeakReference::create($relatedEntity);
                    $registeredClearSeq = self::getRollbackClearSeq();

                    if ($needsUnfetchedDefaultTeamName && $relatedEntity instanceof BaseEntity) {
                        $txManager->addAfterCommitCallback(
                            static function () use ($userRef): void {
                                $u = $userRef->get();

                                if ($u instanceof BaseEntity) {
                                    self::clearRollbackClearedDefaultTeamName($u);
                                }
                            }
                        );
                    }

                    $txManager->addAfterRollbackCallback(
                        static function () use (
                            $userRef,
                            $registeredClearSeq,
                            $teamId,
                            $teamName,
                            $matchesCurrent,
                            $currentDefaultTeamId,
                            $wasWrittenDefaultTeam,
                            $matchesFetched,
                            $fetchedDefaultTeamId,
                            $hasDefaultTeamName,
                            $prevDefaultTeamName,
                            $wasWrittenDefaultTeamName,
                            $hasFetchedDefaultTeamName,
                            $prevFetchedDefaultTeamName,
                            $needsUnfetchedDefaultTeam,
                            $needsUnfetchedDefaultTeamName
                        ): void {
                            $u = $userRef->get();

                            if ($u === null) {
                                return;
                            }

                            if ($matchesCurrent) {
                                if ($u instanceof BaseEntity && !$wasWrittenDefaultTeam) {
                                    $u->restoreLoadedAttributeNotWritten('defaultTeamId', $currentDefaultTeamId);
                                } else {
                                    $u->set('defaultTeamId', $currentDefaultTeamId);
                                }

                                if ($hasDefaultTeamName) {
                                    if ($u instanceof BaseEntity && !$wasWrittenDefaultTeamName) {
                                        $u->restoreLoadedAttributeNotWritten('defaultTeamName', $prevDefaultTeamName);
                                    } else {
                                        $u->set('defaultTeamName', $prevDefaultTeamName);
                                    }
                                }
                            }

                            if ($matchesFetched) {
                                $u->setFetched('defaultTeamId', $fetchedDefaultTeamId);

                                if ($hasFetchedDefaultTeamName && $prevFetchedDefaultTeamName !== null) {
                                    $u->setFetched('defaultTeamName', $prevFetchedDefaultTeamName);
                                }
                            }

                            if ($needsUnfetchedDefaultTeam && $u instanceof BaseEntity) {
                                if ($u->hasLoadedFetchedAttribute('defaultTeamId')) {
                                    $u->setFetched('defaultTeamId', $teamId);
                                }

                                if (
                                    $u->hasLoadedAttribute('defaultTeamId') &&
                                    !$u->isAttributeWritten('defaultTeamId')
                                ) {
                                    $u->restoreLoadedAttributeNotWritten('defaultTeamId', $teamId);
                                }
                            }

                            if ($needsUnfetchedDefaultTeamName && $u instanceof BaseEntity) {
                                $hasLoadedFetchedName = $u->hasLoadedFetchedAttribute('defaultTeamName');
                                $hasLoadedName = $u->hasLoadedAttribute('defaultTeamName');
                                $clearedState = self::getRollbackClearedDefaultTeamName($u);
                                $hasInnerValueClear = $clearedState !== null &&
                                    $clearedState['valueSeq'] > $registeredClearSeq;
                                $hasInnerFetchedClear = $clearedState !== null &&
                                    $clearedState['fetchedSeq'] > $registeredClearSeq;
                                $canRestoreValueFromInnerClear = $teamName !== null &&
                                    !$u->isPartiallyLoaded() &&
                                    !$u->isAttributeWritten('defaultTeamName') &&
                                    $hasInnerValueClear;
                                $canRestoreFetchedFromInnerClear = $teamName !== null &&
                                    !$u->isPartiallyLoaded() &&
                                    $hasInnerFetchedClear;

                                if (
                                    $hasLoadedFetchedName ||
                                    ($hasLoadedName && !$u->isAttributeWritten('defaultTeamName')) ||
                                    $canRestoreValueFromInnerClear ||
                                    $canRestoreFetchedFromInnerClear
                                ) {
                                    if ($teamName !== null) {
                                        if ($hasLoadedFetchedName || $canRestoreFetchedFromInnerClear) {
                                            $u->setFetched('defaultTeamName', $teamName);
                                        }

                                        if (
                                            ($hasLoadedName && !$u->isAttributeWritten('defaultTeamName')) ||
                                            $canRestoreValueFromInnerClear
                                        ) {
                                            $u->restoreLoadedAttributeNotWritten('defaultTeamName', $teamName);
                                        }

                                        if ($hasInnerValueClear || $hasInnerFetchedClear) {
                                            self::clearRollbackClearedDefaultTeamNameSince($u, $registeredClearSeq);
                                        }
                                    } elseif (!$u->isAttributeWritten('defaultTeamName') && $hasLoadedName) {
                                        $u->clearLoadedAttributeAndFetched('defaultTeamName');

                                        if (!$u->isPartiallyLoaded()) {
                                            self::markRollbackClearedDefaultTeamName($u, true, $hasLoadedFetchedName);
                                        }
                                    } elseif ($hasLoadedFetchedName) {
                                        $u->unsetLoadedFetchedAttribute('defaultTeamName');

                                        if (!$u->isPartiallyLoaded()) {
                                            self::markRollbackClearedDefaultTeamName($u, false, true);
                                        }
                                    }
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

    private function fetchTeamName(string $teamId): ?string
    {
        if ($this->entityManager === null) {
            return null;
        }

        try {
            $select = $this->entityManager
                ->getQueryBuilder()
                ->select()
                ->from(Team::ENTITY_TYPE)
                ->select([Field::NAME])
                ->where([Attribute::ID => $teamId])
                ->limit(0, 1)
                ->build();

            $name = $this->entityManager->getQueryExecutor()->execute($select)->fetchColumn();

            return is_string($name) ? $name : null;
        } catch (DeadlockException | PDOException $e) {
            throw $e;
        } catch (Throwable) {
            return null;
        }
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

    /**
     * @internal
     */
    public static function getRollbackClearSeq(): int
    {
        return self::$rollbackClearSeq;
    }

    /**
     * @internal
     */
    public static function markRollbackClearedDefaultTeamName(
        BaseEntity $user,
        bool $clearedValue,
        bool $clearedFetched,
    ): void {
        if (self::$rollbackClearedDefaultTeamName === null) {
            /** @var WeakMap<BaseEntity, array{valueSeq: int, fetchedSeq: int}> $map */
            $map = new WeakMap();
            self::$rollbackClearedDefaultTeamName = $map;
        }

        $prev = self::$rollbackClearedDefaultTeamName[$user] ?? ['valueSeq' => 0, 'fetchedSeq' => 0];
        $seq = ++self::$rollbackClearSeq;

        self::$rollbackClearedDefaultTeamName[$user] = [
            'valueSeq' => $clearedValue ? $seq : $prev['valueSeq'],
            'fetchedSeq' => $clearedFetched ? $seq : $prev['fetchedSeq'],
        ];
    }

    /**
     * @internal
     * @return ?array{valueSeq: int, fetchedSeq: int}
     */
    public static function getRollbackClearedDefaultTeamName(BaseEntity $user): ?array
    {
        if (self::$rollbackClearedDefaultTeamName === null) {
            return null;
        }

        return self::$rollbackClearedDefaultTeamName[$user] ?? null;
    }

    /**
     * @internal
     */
    public static function clearRollbackClearedDefaultTeamNameSince(BaseEntity $user, int $sinceSeq): void
    {
        if (self::$rollbackClearedDefaultTeamName === null || !isset(self::$rollbackClearedDefaultTeamName[$user])) {
            return;
        }

        $state = self::$rollbackClearedDefaultTeamName[$user];
        $valueSeq = $state['valueSeq'] > $sinceSeq ? 0 : $state['valueSeq'];
        $fetchedSeq = $state['fetchedSeq'] > $sinceSeq ? 0 : $state['fetchedSeq'];

        if ($valueSeq === 0 && $fetchedSeq === 0) {
            unset(self::$rollbackClearedDefaultTeamName[$user]);

            return;
        }

        self::$rollbackClearedDefaultTeamName[$user] = [
            'valueSeq' => $valueSeq,
            'fetchedSeq' => $fetchedSeq,
        ];
    }

    /**
     * @internal
     */
    public static function clearRollbackClearedDefaultTeamName(BaseEntity $user): void
    {
        if (self::$rollbackClearedDefaultTeamName !== null && isset(self::$rollbackClearedDefaultTeamName[$user])) {
            unset(self::$rollbackClearedDefaultTeamName[$user]);
        }
    }
}
