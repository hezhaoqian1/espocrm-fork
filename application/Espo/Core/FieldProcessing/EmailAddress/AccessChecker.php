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

namespace Espo\Core\FieldProcessing\EmailAddress;

use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;

use Espo\Entities\EmailAddress;
use Espo\Entities\User;

use Espo\Core\AclManager;
use Espo\Core\ORM\EntityManager;

class AccessChecker
{
    public function __construct(
        private EntityManager $entityManager,
        private AclManager $aclManager
    ) {}

    public function checkEdit(User $user, EmailAddress $emailAddress, Entity $excludeEntity): bool
    {
        if (!$this->checkLinkedUsersEditable($user, $emailAddress, $excludeEntity)) {
            return false;
        }

        $where = [
            'emailAddressId' => $emailAddress->getId(),
            'entityType!=' => User::ENTITY_TYPE,
            Attribute::DELETED => false,
        ];

        if ($excludeEntity->hasId() && $excludeEntity->getEntityType() !== User::ENTITY_TYPE) {
            $where[] = [
                'OR' => [
                    'entityType!=' => $excludeEntity->getEntityType(),
                    'entityId!=' => $excludeEntity->getId(),
                ],
            ];
        }

        $itemList = $this->entityManager
            ->getRDBRepository(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->sth()
            ->select(['entityType', 'entityId'])
            ->where($where)
            ->find();

        foreach ($itemList as $item) {
            $itemEntityType = $item->get('entityType');
            $itemEntityId = $item->get('entityId');

            if (
                !is_string($itemEntityType) ||
                $itemEntityType === '' ||
                !is_string($itemEntityId) ||
                $itemEntityId === ''
            ) {
                continue;
            }

            if (!$this->entityManager->hasRepository($itemEntityType)) {
                continue;
            }

            $e = $this->entityManager->getEntityById($itemEntityType, $itemEntityId);

            if (!$e) {
                continue;
            }

            if (!$this->aclManager->checkEntityEdit($user, $e)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether any super-admin or system User (including inactive or soft-deleted) is linked to this EmailAddress.
     */
    public function isLinkedToProtectedUser(EmailAddress $emailAddress, ?Entity $excludeEntity = null): bool
    {
        $userLinkWhere = [
            'emailAddressId' => $emailAddress->getId(),
            'entityType' => User::ENTITY_TYPE,
            Attribute::DELETED => false,
        ];

        if (
            $excludeEntity !== null &&
            $excludeEntity->getEntityType() === User::ENTITY_TYPE &&
            $excludeEntity->hasId()
        ) {
            $userLinkWhere['entityId!='] = $excludeEntity->getId();
        }

        $userLinks = $this->entityManager
            ->getRDBRepository(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->sth()
            ->select(['entityId'])
            ->where($userLinkWhere)
            ->find();

        foreach ($userLinks as $link) {
            $userId = $link->get('entityId');

            if (!is_string($userId) || $userId === '') {
                continue;
            }

            $linkedUser = $this->findUserIncludingDeleted($userId);

            if ($linkedUser instanceof User && ($linkedUser->isSuperAdmin() || $linkedUser->isSystem())) {
                return true;
            }
        }

        return false;
    }

    private function checkLinkedUsersEditable(User $user, EmailAddress $emailAddress, Entity $excludeEntity): bool
    {
        $userLinkWhere = [
            'emailAddressId' => $emailAddress->getId(),
            'entityType' => User::ENTITY_TYPE,
            Attribute::DELETED => false,
        ];

        if ($excludeEntity->getEntityType() === User::ENTITY_TYPE && $excludeEntity->hasId()) {
            $userLinkWhere['entityId!='] = $excludeEntity->getId();
        }

        $userLinks = $this->entityManager
            ->getRDBRepository(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
            ->sth()
            ->select(['entityId'])
            ->where($userLinkWhere)
            ->find();

        foreach ($userLinks as $link) {
            $userId = $link->get('entityId');

            if (!is_string($userId) || $userId === '') {
                continue;
            }

            $linkedUser = $this->findUserIncludingDeleted($userId);

            if (!$linkedUser instanceof User) {
                continue;
            }

            if ($linkedUser->isSuperAdmin() || $linkedUser->isSystem()) {
                if ($user->isSystem() && $user->getScopes() === null) {
                    continue;
                }

                if (!$user->isSuperAdmin()) {
                    return false;
                }

                if (!$this->aclManager->checkEntityEdit($user, $linkedUser)) {
                    return false;
                }

                continue;
            }

            if ((bool) $linkedUser->get(Attribute::DELETED) || !$linkedUser->isActive()) {
                continue;
            }

            if ($this->aclManager->checkEntityEdit($user, $linkedUser)) {
                continue;
            }

            if (
                $linkedUser->isPortal() &&
                $excludeEntity->getEntityType() === 'Contact' &&
                $excludeEntity->hasId() &&
                $linkedUser->get('contactId') === $excludeEntity->getId()
            ) {
                continue;
            }

            return false;
        }

        return true;
    }

    private function findUserIncludingDeleted(string $userId): ?User
    {
        $query = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from(User::ENTITY_TYPE)
            ->where([Attribute::ID => $userId])
            ->withDeleted()
            ->build();

        return $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->clone($query)
            ->findOne();
    }
}
