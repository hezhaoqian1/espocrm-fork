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
use Espo\Core\AclManager;
use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\InjectableFactory;
use Espo\Core\Portal\AclManagerContainer as PortalAclManagerContainer;
use Espo\Core\Utils\Acl\UserAclManagerProvider;

use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

use Espo\ORM\Name\Attribute;
use Espo\Tools\Stream\Service as Service;
use Espo\Entities\Portal;
use Espo\Entities\StreamSubscription;
use Espo\Entities\User;

/**
 * Unfollows users that don't have access.
 */
class ControlFollowers implements Job, InjectableFactoryAware
{
    private const int BATCH_SIZE = 500;

    private ?InjectableFactory $injectableFactory = null;
    private ?PortalAclManagerContainer $portalAclManagerContainer = null;

    public function __construct(
        private Service $service,
        private AclManager $aclManager,
        private EntityManager $entityManager,
        private ?UserAclManagerProvider $userAclManagerProvider = null,
    ) {}

    public function setInjectableFactory(InjectableFactory $injectableFactory): void
    {
        $this->injectableFactory = $injectableFactory;
    }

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

        /** @var array<string, true> $seenIds */
        $seenIds = [];
        /** @var list<string> $idList */
        $idList = [];

        foreach ($subscriptions as $subscription) {
            $followerId = $subscription->get('userId');

            if (!is_string($followerId) || $followerId === '') {
                continue;
            }

            $key = "\0" . $followerId;

            if (isset($seenIds[$key])) {
                continue;
            }

            $seenIds[$key] = true;
            $idList[] = $followerId;
        }

        if ($idList === []) {
            return;
        }

        $userRepository = $this->entityManager->getRDBRepositoryByClass(User::class);
        /** @var array<string, true> $foundUserIdMap */
        $foundUserIdMap = [];
        /** @var list<string> $toUnfollowUserIdList */
        $toUnfollowUserIdList = [];

        foreach (array_chunk($idList, self::BATCH_SIZE) as $idChunk) {
            $userList = $userRepository
                ->where([Attribute::ID => $idChunk])
                ->find();

            foreach ($userList as $user) {
                $userId = $user->getId();
                $foundUserIdMap["\0" . $userId] = true;

                if (!$user->isActive()) {
                    $toUnfollowUserIdList[] = $userId;

                    continue;
                }

                $hasAccess = $this->checkUserAccess($user, $entity);

                if ($hasAccess) {
                    continue;
                }

                $toUnfollowUserIdList[] = $userId;
            }
        }

        foreach ($idList as $followerId) {
            if (!isset($foundUserIdMap["\0" . $followerId])) {
                $toUnfollowUserIdList[] = $followerId;
            }
        }

        if ($toUnfollowUserIdList !== []) {
            $this->service->unfollowEntityMass($entity, $toUnfollowUserIdList);
        }
    }

    private function checkUserAccess(User $user, Entity $entity): bool
    {
        if ($user->isPortal()) {
            return $this->checkPortalUserAccess($user, $entity);
        }

        try {
            $aclManager = $this->resolveUserAclManager($user);

            return $aclManager->checkEntityStream($user, $entity) &&
                $aclManager->checkEntityRead($user, $entity);
        } catch (NotAvailable|AclNotImplemented) {
            return false;
        }
    }

    private function checkPortalUserAccess(User $user, Entity $entity): bool
    {
        if ($this->portalAclManagerContainer === null && $this->injectableFactory !== null) {
            $this->portalAclManagerContainer = $this->injectableFactory->create(PortalAclManagerContainer::class);
        }

        if ($this->portalAclManagerContainer !== null) {
            /** @var iterable<Portal> $activePortalList */
            $activePortalList = $this->entityManager
                ->getRDBRepositoryByClass(User::class)
                ->getRelation($user, 'portals')
                ->where(['isActive' => true])
                ->find();

            foreach ($activePortalList as $portal) {
                try {
                    $aclManager = $this->portalAclManagerContainer->get($portal);
                    $portalUser = clone $user;
                    $portalUser->set('portalId', $portal->getId());

                    if (
                        $aclManager->checkEntityStream($portalUser, $entity) &&
                        $aclManager->checkEntityRead($portalUser, $entity)
                    ) {
                        return true;
                    }
                } catch (AclNotImplemented) {
                    continue;
                }
            }

            return false;
        }

        try {
            $aclManager = $this->resolveUserAclManager($user);

            return $aclManager->checkEntityStream($user, $entity) &&
                $aclManager->checkEntityRead($user, $entity);
        } catch (NotAvailable|AclNotImplemented) {
            return false;
        }
    }

    /**
     * @throws NotAvailable
     */
    private function resolveUserAclManager(User $user): AclManager
    {
        if ($this->userAclManagerProvider === null && $this->injectableFactory !== null) {
            $this->userAclManagerProvider = $this->injectableFactory->create(UserAclManagerProvider::class);
        }

        if ($this->userAclManagerProvider !== null) {
            return $this->userAclManagerProvider->get($user);
        }

        if ($user->isPortal()) {
            throw new NotAvailable('UserAclManagerProvider is not available for portal user.');
        }

        return $this->aclManager;
    }
}
