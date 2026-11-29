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

use Espo\Core\Job\Job;
use Espo\Core\Job\Job\Data;

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;
use Espo\Core\Utils\Acl\UserAclManagerProvider;

use Espo\ORM\EntityManager;

use Espo\ORM\Name\Attribute;
use Espo\Tools\Stream\Service as Service;
use Espo\Entities\StreamSubscription;
use Espo\Entities\User;

/**
 * Unfollows users that don't have access.
 */
class ControlFollowers implements Job
{
    public function __construct(
        private Service $service,
        private UserAclManagerProvider $userAclManagerProvider,
        private EntityManager $entityManager,
    ) {}

    public function run(Data $data): void
    {
        $entityType = $data->get('entityType');
        $entityId = $data->get('entityId');

        if (
            !is_string($entityId) ||
            $entityId === '' ||
            !is_string($entityType) ||
            $entityType === '' ||
            !$this->entityManager->hasRepository($entityType)
        ) {
            return;
        }

        $entity = $this->entityManager->getEntityById($entityType, $entityId);

        if (!$entity) {
            return;
        }

        // Query StreamSubscription directly so inactive and soft-deleted/missing users
        // are also evaluated and unfollowed (getEntityFollowerIdList() filters isActive=true).
        $subscriptions = $this->entityManager
            ->getRDBRepository(StreamSubscription::ENTITY_TYPE)
            ->select(['userId'])
            ->where([
                'entityType' => $entity->getEntityType(),
                'entityId' => $entity->getId(),
            ])
            ->find();

        /** @var string[] $idList */
        $idList = [];

        foreach ($subscriptions as $subscription) {
            $followerId = $subscription->get('userId');

            if (is_string($followerId) && $followerId !== '') {
                $idList[] = $followerId;
            }
        }

        $idList = array_values(array_unique($idList));

        if ($idList === []) {
            return;
        }

        $userList = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->where([Attribute::ID => $idList])
            ->find();

        $foundUserIdMap = [];

        foreach ($userList as $user) {
            $userId = $user->getId();
            $foundUserIdMap[$userId] = true;

            if (!$user->isActive()) {
                $this->service->unfollowEntity($entity, $userId);

                continue;
            }

            try {
                $aclManager = $this->userAclManagerProvider->get($user);
                $hasAccess = $aclManager->checkEntityStream($user, $entity) &&
                    $aclManager->checkEntityRead($user, $entity);
            } catch (NotAvailable|AclNotImplemented) {
                $hasAccess = false;
            }

            if ($hasAccess) {
                continue;
            }

            $this->service->unfollowEntity($entity, $userId);
        }

        foreach ($idList as $followerId) {
            if (!isset($foundUserIdMap[$followerId])) {
                $this->service->unfollowEntity($entity, $followerId);
            }
        }
    }
}
