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

namespace Espo\Core\MassAction\Actions;

use Espo\Tools\Stream\Service as StreamService;
use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\MassAction\Data;
use Espo\Core\MassAction\MassAction;
use Espo\Core\MassAction\Params;
use Espo\Core\MassAction\QueryBuilder;
use Espo\Core\MassAction\Result;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Entities\User;

class MassFollow implements MassAction
{
    private QueryBuilder $queryBuilder;
    private Acl $acl;
    private StreamService $streamService;
    private EntityManager $entityManager;
    private User $user;
    private UserAclManagerProvider $userAclManagerProvider;

    public function __construct(
        QueryBuilder $queryBuilder,
        Acl $acl,
        StreamService $streamService,
        EntityManager $entityManager,
        User $user,
        UserAclManagerProvider $userAclManagerProvider
    ) {
        $this->queryBuilder = $queryBuilder;
        $this->acl = $acl;
        $this->streamService = $streamService;
        $this->entityManager = $entityManager;
        $this->user = $user;
        $this->userAclManagerProvider = $userAclManagerProvider;
    }

    public function process(Params $params, Data $data): Result
    {
        $entityType = $params->getEntityType();

        $passedUserId = $data->get('userId');

        if ($passedUserId !== null) {
            if (!is_string($passedUserId) || $passedUserId === '' || trim($passedUserId) !== $passedUserId) {
                throw new BadRequest("Bad 'userId'.");
            }

            if (!$this->user->isEffectiveAdmin()) {
                throw new Forbidden();
            }
        }

        $userId = $passedUserId ?? $this->user->getId();

        if (!$this->acl->tryCheck($entityType, Acl\Table::ACTION_STREAM)) {
            throw new Forbidden("No stream access for '{$entityType}'.");
        }

        $targetUser = null;
        $targetAclManager = null;

        if ($passedUserId !== null && $passedUserId !== $this->user->getId()) {
            $targetUser = $this->entityManager->getRDBRepositoryByClass(User::class)->getById($passedUserId);

            if (!$targetUser) {
                throw new NotFound("User '{$passedUserId}' not found.");
            }

            if ($targetUser->isSuperAdmin() && !$this->user->isSuperAdmin()) {
                throw new Forbidden();
            }

            if (!$targetUser->isActive() || $targetUser->isSystem()) {
                throw new Forbidden("User '{$passedUserId}' cannot follow records.");
            }

            try {
                $targetAclManager = $this->userAclManagerProvider->get($targetUser);
            } catch (NotAvailable) {
                throw new Forbidden("Cannot resolve ACL for user '{$passedUserId}'.");
            }

            try {
                $targetHasScopeAccess =
                    $targetAclManager->checkScope($targetUser, $entityType, Acl\Table::ACTION_STREAM) &&
                    $targetAclManager->checkScope($targetUser, $entityType, Acl\Table::ACTION_READ);
            } catch (AclNotImplemented) {
                $targetHasScopeAccess = false;
            }

            if (!$targetHasScopeAccess) {
                return new Result(0, []);
            }
        } else if (!$this->user->isActive() || $this->user->isSystem()) {
            return new Result(0, []);
        }

        $query = $this->queryBuilder->build($params);

        $collection = $this->entityManager
            ->getRDBRepository($entityType)
            ->clone($query)
            ->sth()
            ->find();

        $ids = [];

        $count = 0;

        foreach ($collection as $entity) {
            if (
                !$this->acl->tryCheck($entity, Acl\Table::ACTION_STREAM) ||
                !$this->acl->tryCheck($entity, Acl\Table::ACTION_READ)
            ) {
                continue;
            }

            if ($targetUser !== null && $targetAclManager !== null) {
                try {
                    $targetHasAccess =
                        $targetAclManager->checkEntityStream($targetUser, $entity) &&
                        $targetAclManager->checkEntityRead($targetUser, $entity);
                } catch (AclNotImplemented) {
                    $targetHasAccess = false;
                }

                if (!$targetHasAccess) {
                    continue;
                }
            }

            $followResult = $this->streamService->followEntity($entity, $userId, true);

            if (!$followResult) {
                continue;
            }

            /** @var string $id */
            $id = $entity->getId();

            $ids[] = $id;
            $count++;
        }

        return new Result($count, $ids);
    }
}
