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
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Entities\StreamSubscription;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Stream\Service as Service;

/**
 * Unfollows users that don't have access.
 */
class ControlFollowers implements Job
{
    public const int CHUNK_SIZE = 200;

    public function __construct(
        private Service $service,
        private UserAclManagerProvider $userAclManagerProvider,
        private EntityManager $entityManager,
    ) {}

    public function run(Data $data): void
    {
        $entityType = $data->get('entityType');
        $entityId = $data->get('entityId');

        if (!is_string($entityId) || $entityId === '' || !is_string($entityType) || $entityType === '') {
            return;
        }

        if (!$this->entityManager->hasRepository($entityType)) {
            return;
        }

        $entity = $this->entityManager->getEntityById($entityType, $entityId);

        if (!$entity) {
            return;
        }

        $lastSubscriptionId = null;

        while (true) {
            $previousLastId = $lastSubscriptionId;

            $where = [
                'entityType' => $entityType,
                'entityId' => $entityId,
            ];

            if ($lastSubscriptionId !== null) {
                $where[Attribute::ID . '>'] = $lastSubscriptionId;
            }

            $subscriptionList = $this->entityManager
                ->getRDBRepositoryByClass(StreamSubscription::class)
                ->select([Attribute::ID, 'userId'])
                ->where($where)
                ->order(Attribute::ID)
                ->limit(0, self::CHUNK_SIZE)
                ->find();

            $chunkCount = 0;
            $userIdList = [];

            foreach ($subscriptionList as $subscription) {
                $chunkCount++;

                if ($subscription->hasId()) {
                    $lastSubscriptionId = $subscription->getId();
                }

                $userId = $subscription->get('userId');

                if (!is_string($userId) || $userId === '') {
                    continue;
                }

                $userIdList[] = $userId;
            }

            if ($chunkCount === 0) {
                break;
            }

            $userIdList = array_values(array_unique($userIdList));

            if ($userIdList !== []) {
                $usersById = $this->loadUsersById($userIdList);

                foreach ($userIdList as $userId) {
                    $user = $usersById[$userId] ?? null;

                    if (!$user || !$user->isActive() || $user->isSystem()) {
                        $this->service->unfollowEntity($entity, $userId);

                        continue;
                    }

                    try {
                        $aclManager = $this->userAclManagerProvider->get($user);

                        $hasAccess =
                            $aclManager->checkEntityStream($user, $entity) &&
                            $aclManager->checkEntityRead($user, $entity);
                    } catch (AclNotImplemented | NotAvailable) {
                        $hasAccess = false;
                    }

                    if ($hasAccess) {
                        continue;
                    }

                    $this->service->unfollowEntity($entity, $userId);
                }
            }

            if (
                $chunkCount < self::CHUNK_SIZE ||
                $lastSubscriptionId === null ||
                $lastSubscriptionId === $previousLastId
            ) {
                break;
            }
        }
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
