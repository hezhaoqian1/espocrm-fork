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

namespace Espo\Classes\Acl\AuthToken;

use Espo\Core\Acl\AccessEntityCREDChecker;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Traits\DefaultAccessCheckerDependency;
use Espo\Core\AclManager;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;

/**
 * @implements AccessEntityCREDChecker<Entity>
 */
class AccessChecker implements AccessEntityCREDChecker
{
    use DefaultAccessCheckerDependency;

    public function __construct(
        DefaultAccessChecker $defaultAccessChecker,
        private ?EntityManager $entityManager = null,
        private ?AclManager $aclManager = null,
    ) {
        $this->defaultAccessChecker = $defaultAccessChecker;
    }

    public function check(User $user, ScopeData $data): bool
    {
        return $this->isAdmin($user);
    }

    public function checkCreate(User $user, ScopeData $data): bool
    {
        return false;
    }

    public function checkRead(User $user, ScopeData $data): bool
    {
        return $this->isAdmin($user);
    }

    public function checkEdit(User $user, ScopeData $data): bool
    {
        return $this->isAdmin($user);
    }

    public function checkDelete(User $user, ScopeData $data): bool
    {
        return $this->isAdmin($user);
    }

    public function checkEntityCreate(User $user, Entity $entity, ScopeData $data): bool
    {
        return false;
    }

    public function checkEntityRead(User $user, Entity $entity, ScopeData $data): bool
    {
        return $this->isAdmin($user) && $this->checkTokenUserAccess($user, $entity);
    }

    public function checkEntityEdit(User $user, Entity $entity, ScopeData $data): bool
    {
        return $this->isAdmin($user) && $this->checkTokenUserAccess($user, $entity);
    }

    public function checkEntityDelete(User $user, Entity $entity, ScopeData $data): bool
    {
        return $this->isAdmin($user) && $this->checkTokenUserAccess($user, $entity);
    }

    private function isAdmin(User $user): bool
    {
        return $this->aclManager !== null ?
            $this->aclManager->checkAdmin($user) :
            $user->isEffectiveAdmin();
    }

    private function checkTokenUserAccess(User $user, Entity $entity): bool
    {
        if ($this->entityManager === null) {
            return $user->isSuperAdmin();
        }

        if ($entity->has('userId')) {
            $targetUserId = $entity->get('userId');
        } else {
            if (!$entity->hasId()) {
                return false;
            }

            $tokenEntityType = $entity->getEntityType();

            if (!$this->entityManager->hasRepository($tokenEntityType)) {
                return false;
            }

            $tokenQuery = $this->entityManager
                ->getQueryBuilder()
                ->select([Attribute::ID, 'userId'])
                ->from($tokenEntityType)
                ->where([
                    Attribute::ID => $entity->getId(),
                ])
                ->withDeleted()
                ->build();

            $reloadedToken = $this->entityManager
                ->getRDBRepository($tokenEntityType)
                ->clone($tokenQuery)
                ->findOne();

            if (!$reloadedToken instanceof Entity || $reloadedToken->getId() !== $entity->getId()) {
                return false;
            }

            $targetUserId = $reloadedToken->get('userId');
        }

        if ($targetUserId === null || $targetUserId === '') {
            return true;
        }

        if (!is_string($targetUserId)) {
            return false;
        }

        $userQuery = $this->entityManager
            ->getQueryBuilder()
            ->select([Attribute::ID, 'type'])
            ->from(User::ENTITY_TYPE)
            ->where([
                Attribute::ID => $targetUserId,
            ])
            ->withDeleted()
            ->build();

        /** @var ?User $targetUser */
        $targetUser = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->clone($userQuery)
            ->findOne();

        if ($targetUser instanceof User && $targetUser->isSystem()) {
            return false;
        }

        if (!$targetUser instanceof User || $targetUser->getId() !== $targetUserId) {
            return $user->isSuperAdmin();
        }

        if ($targetUser->isSuperAdmin() && !$user->isSuperAdmin()) {
            return false;
        }

        return true;
    }
}
