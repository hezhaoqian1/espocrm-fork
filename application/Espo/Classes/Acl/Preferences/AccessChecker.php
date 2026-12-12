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

namespace Espo\Classes\Acl\Preferences;

use Espo\Core\Acl\AccessEntityCREDChecker;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\Scope;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Traits\DefaultAccessCheckerDependency;
use Espo\Core\AclManager;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;

/**
 * @implements AccessEntityCREDChecker<Preferences>
 */
class AccessChecker implements AccessEntityCREDChecker
{
    use DefaultAccessCheckerDependency;

    public function __construct(
        DefaultAccessChecker $defaultAccessChecker,
        private AclManager $aclManager,
        private ?EntityManager $entityManager = null,
    ) {
        $this->defaultAccessChecker = $defaultAccessChecker;
    }

    public function check(User $user, ScopeData $data): bool
    {
        return $this->hasScopedAccess($user) &&
            $this->defaultAccessChecker->check($user, $data);
    }

    public function checkCreate(User $user, ScopeData $data): bool
    {
        return false;
    }

    public function checkRead(User $user, ScopeData $data): bool
    {
        return $this->hasScopedAccess($user) &&
            $this->defaultAccessChecker->checkRead($user, $data);
    }

    public function checkEdit(User $user, ScopeData $data): bool
    {
        return $this->hasScopedAccess($user) &&
            $this->defaultAccessChecker->checkEdit($user, $data);
    }

    public function checkDelete(User $user, ScopeData $data): bool
    {
        return false;
    }

    public function checkEntityCreate(User $user, Entity $entity, ScopeData $data): bool
    {
        return false;
    }

    public function checkEntityRead(User $user, Entity $entity, ScopeData $data): bool
    {
        return $this->checkRead($user, $data) &&
            $this->checkEntityUserAccess($user, $entity);
    }

    public function checkEntityEdit(User $user, Entity $entity, ScopeData $data): bool
    {
        return $this->checkEdit($user, $data) &&
            $this->checkEntityUserAccess($user, $entity);
    }

    public function checkEntityDelete(User $user, Entity $entity, ScopeData $data): bool
    {
        return false;
    }

    private function hasScopedAccess(User $user): bool
    {
        $scopes = $user->getScopes();

        if (
            $scopes === null ||
            $this->aclManager->checkAdmin($user) ||
            in_array(Scope::GLOBAL, $scopes, true)
        ) {
            return true;
        }

        return in_array(Preferences::ENTITY_TYPE, $scopes, true);
    }

    private function checkEntityUserAccess(User $user, Entity $entity): bool
    {
        if (!$entity->hasId()) {
            return false;
        }

        $targetUserId = $entity->getId();
        $isAdmin = $this->aclManager->checkAdmin($user);

        if (!$isAdmin && $targetUserId !== $user->getId()) {
            return false;
        }

        if ($this->entityManager === null) {
            return $user->isSuperAdmin() || $targetUserId === $user->getId();
        }

        $userQuery = $this->entityManager
            ->getQueryBuilder()
            ->select([Attribute::ID, 'type', Attribute::DELETED])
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

        if (
            !$targetUser instanceof User ||
            $targetUser->getId() !== $targetUserId ||
            (bool) $targetUser->get(Attribute::DELETED)
        ) {
            return false;
        }

        if ($targetUser->isSuperAdmin() && !$user->isSuperAdmin()) {
            return false;
        }

        return true;
    }
}
