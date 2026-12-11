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

namespace Espo\Tools\Stream\Jobs;

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;
use Espo\Core\Job\Job;
use Espo\Core\Job\Job\Data;
use Espo\Core\Portal\AclManagerContainer as PortalAclManagerContainer;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Entities\Portal;
use Espo\Entities\StreamSubscription;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Stream\Service as Service;
use PDO;

/**
 * Unfollows users that don't have access.
 */
class ControlFollowers implements Job
{
    public const int CHUNK_SIZE = 200;

    public function __construct(
        private Service $service,
        private UserAclManagerProvider $userAclManagerProvider,
        private PortalAclManagerContainer $portalAclManagerContainer,
        private EntityManager $entityManager,
    ) {}

    public function run(Data $data): void
    {
        $entityType = $data->get('entityType');
        $entityId = $data->get('entityId');

        if (!is_string($entityId) || $entityId === '' || !is_string($entityType) || $entityType === '') {
            return;
        }

        if (!$this->service->checkIsEnabled($entityType)) {
            $delete = $this->entityManager
                ->getQueryBuilder()
                ->delete()
                ->from(StreamSubscription::ENTITY_TYPE)
                ->where([
                    'entityType' => $entityType,
                    'entityId' => $entityId,
                ])
                ->build();

            $this->entityManager->getQueryExecutor()->execute($delete);

            return;
        }

        if (!$this->entityManager->hasRepository($entityType)) {
            return;
        }

        $entity = $this->entityManager->getEntityById($entityType, $entityId);

        if (!$entity) {
            return;
        }

        // Fetch lightweight (id, userId) rows in ONE single query to avoid repeated full-table
        // scans and filesorts when stream_subscription has no index on (entityId, entityType, id).
        $subscriptionList = $this->entityManager
            ->getRDBRepositoryByClass(StreamSubscription::class)
            ->select([Attribute::ID, 'userId'])
            ->where([
                'entityType' => $entityType,
                'entityId' => $entityId,
            ])
            ->find();

        /** @var list<array{id: ?string, userId: ?string}> $rows */
        $rows = [];

        foreach ($subscriptionList as $subscription) {
            $subscriptionId = $subscription->hasId() ? $subscription->getId() : null;
            $rawUserId = $subscription->get('userId');
            $userId = is_string($rawUserId) && $rawUserId !== '' ? $rawUserId : null;

            $rows[] = [
                'id' => $subscriptionId,
                'userId' => $userId,
            ];
        }

        unset($subscriptionList);

        if ($rows === []) {
            return;
        }

        /** @var array<string, ?Portal> $activePortalCache */
        $activePortalCache = [];

        foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
            $userIdList = [];
            /** @var array<string, string[]> $subscriptionIdsByUserId */
            $subscriptionIdsByUserId = [];
            /** @var string[] $subscriptionIdsToDelete */
            $subscriptionIdsToDelete = [];

            foreach ($chunk as $row) {
                $subscriptionId = $row['id'];
                $userId = $row['userId'];

                if ($userId === null) {
                    if ($subscriptionId !== null) {
                        $subscriptionIdsToDelete[] = $subscriptionId;
                    }

                    continue;
                }

                $userIdList[] = $userId;

                if ($subscriptionId !== null) {
                    $subscriptionIdsByUserId[$userId][] = $subscriptionId;
                }
            }

            $userIdList = array_values(array_unique($userIdList));
            /** @var string[] $fallbackUnfollowUserIds */
            $fallbackUnfollowUserIds = [];

            if ($userIdList !== []) {
                $usersById = $this->loadUsersById($userIdList);

                /** @var string[] $portalUserIdList */
                $portalUserIdList = [];

                foreach ($userIdList as $userId) {
                    $user = $usersById[$userId] ?? null;

                    if ($user && $user->isActive() && !$user->isSystem() && $user->isPortal()) {
                        $portalUserIdList[] = $userId;
                    }
                }

                $activePortalsByUserId = $portalUserIdList !== []
                    ? $this->loadActivePortalsForUsers($portalUserIdList, $activePortalCache)
                    : [];

                foreach ($userIdList as $userId) {
                    $user = $usersById[$userId] ?? null;

                    if (!$user || !$user->isActive() || $user->isSystem()) {
                        $this->collectRevocation(
                            $userId,
                            $subscriptionIdsByUserId,
                            $subscriptionIdsToDelete,
                            $fallbackUnfollowUserIds
                        );

                        continue;
                    }

                    if ($user->isPortal()) {
                        $hasAccess = $this->checkPortalUserAccess(
                            $user,
                            $entity,
                            $activePortalsByUserId[$userId] ?? [],
                        );
                    } else {
                        $hasAccess = $this->checkInternalUserAccess($user, $entity);
                    }

                    if ($hasAccess) {
                        continue;
                    }

                    $this->collectRevocation(
                        $userId,
                        $subscriptionIdsByUserId,
                        $subscriptionIdsToDelete,
                        $fallbackUnfollowUserIds
                    );
                }
            }

            if ($subscriptionIdsToDelete !== []) {
                $delete = $this->entityManager
                    ->getQueryBuilder()
                    ->delete()
                    ->from(StreamSubscription::ENTITY_TYPE)
                    ->where([Attribute::ID => array_values(array_unique($subscriptionIdsToDelete))])
                    ->build();

                $this->entityManager->getQueryExecutor()->execute($delete);
            }

            foreach ($fallbackUnfollowUserIds as $userId) {
                $this->service->unfollowEntity($entity, $userId);
            }
        }
    }

    private function checkInternalUserAccess(User $user, Entity $entity): bool
    {
        try {
            $aclManager = $this->userAclManagerProvider->get($user);

            return
                $aclManager->checkEntityStream($user, $entity) &&
                $aclManager->checkEntityRead($user, $entity);
        } catch (AclNotImplemented | NotAvailable) {
            return false;
        }
    }

    /**
     * @param Portal[] $activePortals
     */
    private function checkPortalUserAccess(User $user, Entity $entity, array $activePortals): bool
    {
        foreach ($activePortals as $portal) {
            if (!$portal->isActive()) {
                continue;
            }

            try {
                $aclManager = $this->portalAclManagerContainer->get($portal);

                if (
                    $aclManager->checkEntityStream($user, $entity) &&
                    $aclManager->checkEntityRead($user, $entity)
                ) {
                    return true;
                }
            } catch (AclNotImplemented | NotAvailable) {
                continue;
            }
        }

        return false;
    }

    /**
     * @param string[] $portalUserIdList
     * @param array<string, ?Portal> $activePortalCache
     * @return array<string, Portal[]>
     */
    private function loadActivePortalsForUsers(array $portalUserIdList, array &$activePortalCache): array
    {
        $linkQuery = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from(Portal::ENTITY_TYPE)
            ->select('portalUser.userId', 'userId')
            ->select(Attribute::ID, 'portalId')
            ->join(
                'PortalUser',
                'portalUser',
                [
                    'portalUser.portalId:' => Attribute::ID,
                    'portalUser.deleted' => false,
                ]
            )
            ->where([
                'portalUser.userId' => $portalUserIdList,
                'isActive' => true,
            ])
            ->build();

        /** @var array<int, array<string, mixed>> $linkRows */
        $linkRows = $this->entityManager
            ->getQueryExecutor()
            ->execute($linkQuery)
            ->fetchAll(PDO::FETCH_ASSOC);

        /** @var array<string, array<string, string>> $portalIdsByUserId */
        $portalIdsByUserId = [];
        /** @var array<string, string> $missingPortalIdMap */
        $missingPortalIdMap = [];

        foreach ($linkRows as $row) {
            $userId = $row['userId'] ?? null;
            $portalId = $row['portalId'] ?? null;

            if (!is_string($userId) || $userId === '' || !is_string($portalId) || $portalId === '') {
                continue;
            }

            $portalIdsByUserId[$userId][$portalId] = $portalId;

            if (!array_key_exists($portalId, $activePortalCache)) {
                $missingPortalIdMap[$portalId] = $portalId;
            }
        }

        if ($missingPortalIdMap !== []) {
            $missingPortalIds = array_values($missingPortalIdMap);

            foreach ($missingPortalIds as $portalId) {
                $activePortalCache[$portalId] = null;
            }

            $portalCollection = $this->entityManager
                ->getRDBRepositoryByClass(Portal::class)
                ->where([
                    Attribute::ID => $missingPortalIds,
                    'isActive' => true,
                ])
                ->find();

            foreach ($portalCollection as $portal) {
                if ($portal->hasId() && $portal->isActive()) {
                    $activePortalCache[$portal->getId()] = $portal;
                }
            }
        }

        /** @var array<string, Portal[]> $activePortalsByUserId */
        $activePortalsByUserId = [];

        foreach ($portalIdsByUserId as $userId => $portalIdMap) {
            $portals = [];

            foreach ($portalIdMap as $portalId) {
                $portal = $activePortalCache[$portalId] ?? null;

                if ($portal !== null) {
                    $portals[] = $portal;
                }
            }

            $activePortalsByUserId[$userId] = $portals;
        }

        return $activePortalsByUserId;
    }

    /**
     * @param array<string, string[]> $subscriptionIdsByUserId
     * @param string[] $subscriptionIdsToDelete
     * @param string[] $fallbackUnfollowUserIds
     */
    private function collectRevocation(
        string $userId,
        array $subscriptionIdsByUserId,
        array &$subscriptionIdsToDelete,
        array &$fallbackUnfollowUserIds,
    ): void {
        if (isset($subscriptionIdsByUserId[$userId]) && $subscriptionIdsByUserId[$userId] !== []) {
            foreach ($subscriptionIdsByUserId[$userId] as $subscriptionId) {
                $subscriptionIdsToDelete[] = $subscriptionId;
            }

            return;
        }

        $fallbackUnfollowUserIds[] = $userId;
    }

    /**
     * @param string[] $userIdList
     * @return array<string, User>
     */
    private function loadUsersById(array $userIdList): array
    {
        $userList = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->where([
                Attribute::ID => $userIdList,
            ])
            ->find();

        $usersById = [];

        foreach ($userList as $user) {
            $usersById[$user->getId()] = $user;
        }

        return $usersById;
    }
}
