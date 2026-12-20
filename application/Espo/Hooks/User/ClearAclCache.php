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

namespace Espo\Hooks\User;

use Closure;
use Espo\Core\Acl\Cache\Clearer;
use Espo\Core\DataManager;
use Espo\Core\Di\EntityManagerAware;
use Espo\Core\Hook\Hook\AfterMassRelate;
use Espo\Core\Hook\Hook\AfterRelate;
use Espo\Core\Hook\Hook\AfterRemove;
use Espo\Core\Hook\Hook\AfterSave;
use Espo\Core\Hook\Hook\AfterUnrelate;
use Espo\Core\Name\Field;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Hooks\Team\ClearAclCache as TeamClearAclCache;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\Option\MassRelateOptions;
use Espo\ORM\Repository\Option\RelateOptions;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\Repository\Option\UnrelateOptions;
use PDOException;
use Throwable;
use WeakReference;

/**
 * @implements AfterSave<User>
 * @implements AfterRemove<User>
 * @implements AfterRelate<User>
 * @implements AfterUnrelate<User>
 * @implements AfterMassRelate<User>
 * @noinspection PhpUnused
 */
class ClearAclCache implements AfterSave, AfterRemove, AfterRelate, AfterUnrelate, AfterMassRelate, EntityManagerAware
{
    private const array ACL_RELATIONS = [
        'roles',
        'teams',
        'portalRoles',
        'portals',
        'accounts',
    ];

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
        if (
            !$entity->isAttributeChanged(User::FIELD_TYPE) &&
            !$entity->isAttributeChanged('contactId') &&
            !$entity->isAttributeChanged(User::FIELD_IS_ACTIVE)
        ) {
            return;
        }

        $clearBothScopes = false;

        if ($entity->isAttributeChanged(User::FIELD_TYPE)) {
            $hasFetchedType = $entity->hasFetched(User::FIELD_TYPE);
            $fetchedType = $hasFetchedType ? $entity->getFetched(User::FIELD_TYPE) : null;
            $clearBothScopes = !$hasFetchedType ||
                $fetchedType === null ||
                (($fetchedType === User::TYPE_PORTAL) !== $entity->isPortal());
        }

        $this->clearForUser($entity, $clearBothScopes);
    }

    public function afterRemove(Entity $entity, RemoveOptions $options): void
    {
        $this->clearForUser($entity);
    }

    public function afterRelate(
        Entity $entity,
        string $relationName,
        Entity $relatedEntity,
        array $columnData,
        RelateOptions $options
    ): void {
        $this->clearForUserRelation($entity, $relationName);
    }

    public function afterUnrelate(
        Entity $entity,
        string $relationName,
        Entity $relatedEntity,
        UnrelateOptions $options
    ): void {
        if ($relationName === 'teams' && $this->entityManager !== null) {
            $teamId = $relatedEntity->getId();
            $hasTeamName = ($relatedEntity instanceof BaseEntity && $relatedEntity->isPartiallyLoaded())
                ? $relatedEntity->hasLoadedAttribute(Field::NAME)
                : $relatedEntity->has(Field::NAME);
            $rawTeamName = $hasTeamName ? $relatedEntity->get(Field::NAME) : null;
            $teamName = is_string($rawTeamName) ? $rawTeamName : null;

            // Snapshot loaded attribute state BEFORE executing UPDATE so partially-loaded User
            // entities do not lazy-load the already-updated NULL inside the same transaction.
            $hasDefaultTeam = $entity->hasLoadedAttribute('defaultTeamId');
            $currentDefaultTeamId = $hasDefaultTeam ? $entity->get('defaultTeamId') : null;
            $wasWrittenDefaultTeam = $entity->isAttributeWritten('defaultTeamId');
            $hasFetchedDefaultTeam = $entity->hasLoadedFetchedAttribute('defaultTeamId');
            $fetchedDefaultTeamId = $hasFetchedDefaultTeam ? $entity->getFetched('defaultTeamId') : null;
            $hasDefaultTeamName = $entity->hasLoadedAttribute('defaultTeamName');
            $prevDefaultTeamName = $hasDefaultTeamName ? $entity->get('defaultTeamName') : null;
            $wasWrittenDefaultTeamName = $entity->isAttributeWritten('defaultTeamName');
            $hasFetchedDefaultTeamName = $entity->hasLoadedFetchedAttribute('defaultTeamName');
            $prevFetchedDefaultTeamName = $hasFetchedDefaultTeamName
                ? $entity->getFetched('defaultTeamName')
                : null;

            $update = $this->entityManager
                ->getQueryBuilder()
                ->update()
                ->in(User::ENTITY_TYPE)
                ->set(['defaultTeamId' => null])
                ->where([
                    Attribute::ID => $entity->getId(),
                    'defaultTeamId' => $teamId,
                ])
                ->build();

            $sth = $this->entityManager->getQueryExecutor()->execute($update);

            if ($sth->rowCount() > 0) {
                $matchesCurrent = $hasDefaultTeam && is_string($currentDefaultTeamId) && $currentDefaultTeamId === $teamId;
                $matchesFetched = $hasFetchedDefaultTeam && is_string($fetchedDefaultTeamId) && $fetchedDefaultTeamId === $teamId;
                $txManager = $this->entityManager->getTransactionManager();

                $needsUnfetchedDefaultTeam = !$hasFetchedDefaultTeam;
                $needsUnfetchedDefaultTeamName = !$hasFetchedDefaultTeamName &&
                    ($matchesFetched || !$hasFetchedDefaultTeam);

                if (
                    ($matchesCurrent || $matchesFetched || $needsUnfetchedDefaultTeam || $needsUnfetchedDefaultTeamName) &&
                    $txManager->getLevel() > 0
                ) {
                    if ($teamName === null && $needsUnfetchedDefaultTeamName) {
                        $teamName = $this->fetchTeamName($teamId);
                    }

                    $userRef = WeakReference::create($entity);
                    $registeredClearSeq = TeamClearAclCache::getRollbackClearSeq();

                    if ($needsUnfetchedDefaultTeamName) {
                        $txManager->addAfterCommitCallback(
                            static function () use ($userRef): void {
                                $u = $userRef->get();

                                if ($u instanceof BaseEntity) {
                                    TeamClearAclCache::clearRollbackClearedDefaultTeamName($u);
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
                                if (!$wasWrittenDefaultTeam) {
                                    $u->restoreLoadedAttributeNotWritten('defaultTeamId', $currentDefaultTeamId);
                                } else {
                                    $u->set('defaultTeamId', $currentDefaultTeamId);
                                }

                                if ($hasDefaultTeamName) {
                                    if (!$wasWrittenDefaultTeamName) {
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

                            if ($needsUnfetchedDefaultTeam) {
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

                            if ($needsUnfetchedDefaultTeamName) {
                                $hasLoadedFetchedName = $u->hasLoadedFetchedAttribute('defaultTeamName');
                                $hasLoadedName = $u->hasLoadedAttribute('defaultTeamName');
                                $clearedState = TeamClearAclCache::getRollbackClearedDefaultTeamName($u);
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
                                            TeamClearAclCache::clearRollbackClearedDefaultTeamNameSince($u, $registeredClearSeq);
                                        }
                                    } elseif (!$u->isAttributeWritten('defaultTeamName') && $hasLoadedName) {
                                        $u->clearLoadedAttributeAndFetched('defaultTeamName');

                                        if (!$u->isPartiallyLoaded()) {
                                            TeamClearAclCache::markRollbackClearedDefaultTeamName($u, true, $hasLoadedFetchedName);
                                        }
                                    } elseif ($hasLoadedFetchedName) {
                                        $u->unsetLoadedFetchedAttribute('defaultTeamName');

                                        if (!$u->isPartiallyLoaded()) {
                                            TeamClearAclCache::markRollbackClearedDefaultTeamName($u, false, true);
                                        }
                                    }
                                }
                            }
                        }
                    );
                }

                if ($matchesCurrent) {
                    $entity->set('defaultTeamId', null);

                    if ($hasDefaultTeamName) {
                        $entity->set('defaultTeamName', null);
                    }
                }

                if ($matchesFetched) {
                    $entity->setFetched('defaultTeamId', null);

                    if ($hasFetchedDefaultTeamName && $prevFetchedDefaultTeamName !== null) {
                        $entity->setFetched('defaultTeamName', null);
                    }
                }
            }
        }

        $this->clearForUserRelation($entity, $relationName);
    }

    public function afterMassRelate(
        Entity $entity,
        string $relationName,
        Select $query,
        array $columnData,
        MassRelateOptions $options
    ): void {
        $this->clearForUserRelation($entity, $relationName);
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

    private function clearForUserRelation(User $user, string $relationName): void
    {
        if (!in_array($relationName, self::ACL_RELATIONS, true)) {
            return;
        }

        $this->clearForUser($user);
    }

    private function clearForUser(User $user, bool $clearBothScopes = false): void
    {
        $userId = $user->getId();
        $capturedType = $user->has(User::FIELD_TYPE) ? $user->getType() : null;
        $capturedSnapshot = $capturedType !== null ? clone $user : null;
        $fallbackInternalUser = clone $user;
        $fallbackInternalUser->set(User::FIELD_TYPE, User::TYPE_REGULAR);

        $this->runOrDefer(function () use ($fallbackInternalUser, $userId, $capturedSnapshot, $clearBothScopes): void {
            $targetUser = $capturedSnapshot;
            $reloadedUser = null;

            if ($this->entityManager !== null && $userId !== '') {
                $loaded = $this->entityManager->getEntityById(User::ENTITY_TYPE, $userId);

                if ($loaded instanceof User && $loaded->getType() !== null) {
                    $reloadedUser = $loaded;

                    if ($targetUser === null) {
                        $targetUser = $loaded;
                    }
                }
            }

            if ($targetUser !== null) {
                $this->clearer->clearForUser($targetUser);
                $clearedOppositeScope = false;

                if (
                    $reloadedUser !== null &&
                    $reloadedUser !== $targetUser &&
                    $reloadedUser->isPortal() !== $targetUser->isPortal()
                ) {
                    $this->clearer->clearForUser($reloadedUser);
                    $clearedOppositeScope = true;
                }

                if ($clearBothScopes && !$clearedOppositeScope) {
                    $oppositeScopeUser = clone $targetUser;
                    $oppositeScopeUser->set(
                        User::FIELD_TYPE,
                        $targetUser->isPortal() ? User::TYPE_REGULAR : User::TYPE_PORTAL
                    );
                    $this->clearer->clearForUser($oppositeScopeUser);
                }
            } else {
                $this->clearer->clearForUser($fallbackInternalUser);
                $this->clearer->clearForAllPortalUsers();
            }

            $this->dataManager->updateCacheTimestamp();
        });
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
