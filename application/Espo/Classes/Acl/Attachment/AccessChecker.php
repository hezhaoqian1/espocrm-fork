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

namespace Espo\Classes\Acl\Attachment;

use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Name\Field;
use Espo\Entities\Attachment;
use Espo\Entities\Note;
use Espo\Entities\Settings;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\Core\Acl\AccessEntityCREDChecker;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Traits\DefaultAccessCheckerDependency;
use Espo\Core\AclManager;
use Espo\Core\ORM\EntityManager;
use Espo\Tools\Stream\Service as StreamService;

/**
 * @implements AccessEntityCREDChecker<Attachment>
 */
class AccessChecker implements AccessEntityCREDChecker
{
    use DefaultAccessCheckerDependency;

    public function __construct(
        private DefaultAccessChecker $defaultAccessChecker,
        private AclManager $aclManager,
        private EntityManager $entityManager,
        private StreamService $streamService,
    ) {}

    public function checkEntityRead(User $user, Entity $entity, ScopeData $data): bool
    {
        if ($this->aclManager->checkAdmin($user)) {
            return true;
        }

        if (
            $entity->getRelatedType() === Settings::ENTITY_TYPE &&
            $entity->getTargetField() === Settings::FIELD_COMPANY_LOGO
        ) {
            return true;
        }

        if (
            $entity->getRelatedType() === Settings::ENTITY_TYPE ||
            $entity->getParentType() === Settings::ENTITY_TYPE
        ) {
            return false;
        }

        $parent = null;

        $parentType = $entity->getParentType();
        $parentId = $entity->getParentId();

        $relatedType = $entity->getRelatedType();
        $relatedId = $entity->getRelatedId();

        if ($parentType === Note::ENTITY_TYPE && !$parentId && $relatedId) {
            if (!$this->isCreatedByUser($user, $entity) || !$relatedType) {
                return false;
            }

            $related = $this->findEntityById($relatedType, $relatedId);

            if (!$related) {
                return false;
            }

            return $this->checkNoteTargetStreamAccess($user, $related);
        }

        if ($parentId) {
            if (!$parentType) {
                return false;
            }

            $parent = $this->findEntityById($parentType, $parentId);
        } else if ($relatedId) {
            if (!$relatedType) {
                return false;
            }

            $parent = $this->findEntityById($relatedType, $relatedId);
        }

        if (!$parent) {
            if ($parentId || $relatedId) {
                return false;
            }

            return $this->defaultAccessChecker->checkEntityRead($user, $entity, $data);
        }

        if ($parent instanceof Note) {
            return $this->checkEntityReadNoteParent($user, $parent);
        }

        if (!$this->aclManager->checkEntity($user, $parent)) {
            return false;
        }

        if (
            $entity->getTargetField() &&
            !$this->aclManager->checkField($user, $parent->getEntityType(), $entity->getTargetField())
        ) {
            return false;
        }

        return true;
    }

    public function checkEntityEdit(User $user, Entity $entity, ScopeData $data): bool
    {
        return $this->checkEntityEditOrDelete($user, $entity, $data, false);
    }

    public function checkEntityDelete(User $user, Entity $entity, ScopeData $data): bool
    {
        return $this->checkEntityEditOrDelete($user, $entity, $data, true);
    }

    private function checkEntityEditOrDelete(
        User $user,
        Attachment $entity,
        ScopeData $data,
        bool $isDelete,
    ): bool {
        if ($this->aclManager->checkAdmin($user)) {
            return true;
        }

        if (
            $entity->getRelatedType() === Settings::ENTITY_TYPE ||
            $entity->getParentType() === Settings::ENTITY_TYPE
        ) {
            return false;
        }

        if ($entity->isBeingUploaded() && !$this->isCreatedByUser($user, $entity)) {
            return false;
        }

        $parent = null;

        $parentType = $entity->getParentType();
        $parentId = $entity->getParentId();

        $relatedType = $entity->getRelatedType();
        $relatedId = $entity->getRelatedId();

        if ($parentType === Note::ENTITY_TYPE && !$parentId) {
            if (!$this->isCreatedByUser($user, $entity)) {
                return false;
            }

            if (!$relatedId) {
                return $isDelete
                    ? $this->defaultAccessChecker->checkEntityDelete($user, $entity, $data)
                    : $this->defaultAccessChecker->checkEntityEdit($user, $entity, $data);
            }

            if (!$relatedType) {
                return false;
            }

            $related = $this->findEntityById($relatedType, $relatedId);

            if (!$related) {
                return false;
            }

            return $this->checkNoteTargetStreamAccess($user, $related);
        }

        if ($parentId) {
            if (!$parentType) {
                return false;
            }

            $parent = $this->findEntityById($parentType, $parentId);
        } else if ($relatedId) {
            if (!$relatedType) {
                return false;
            }

            $parent = $this->findEntityById($relatedType, $relatedId);
        }

        if (!$parent) {
            if ($parentId || $relatedId) {
                return false;
            }

            return $isDelete
                ? $this->defaultAccessChecker->checkEntityDelete($user, $entity, $data)
                : $this->defaultAccessChecker->checkEntityEdit($user, $entity, $data);
        }

        if ($parent instanceof Note) {
            return $this->checkEntityReadNoteParent($user, $parent) &&
                $this->aclManager->checkEntityEdit($user, $parent);
        }

        if (!$this->aclManager->checkEntityEdit($user, $parent)) {
            return false;
        }

        if (
            $entity->getTargetField() &&
            !$this->aclManager->checkField($user, $parent->getEntityType(), $entity->getTargetField(), Table::ACTION_EDIT)
        ) {
            return false;
        }

        return true;
    }

    private function checkEntityReadNoteParent(User $user, Note $note): bool
    {
        $noteRelatedId = $note->getRelatedId();
        $noteRelatedType = $note->getRelatedType();

        if ($noteRelatedId) {
            if (!$noteRelatedType) {
                return false;
            }

            $noteRelated = $this->findEntityById($noteRelatedType, $noteRelatedId);

            if (!$noteRelated || !$this->aclManager->tryCheck($user, $noteRelated)) {
                return false;
            }
        }

        $noteParentId = $note->getParentId();
        $noteParentType = $note->getParentType();

        if ($noteParentId && $noteParentType) {
            $noteParent = $this->findEntityById($noteParentType, $noteParentId);

            if (!$noteParent) {
                return false;
            }

            if ($this->streamService->checkIsEnabled($noteParent->getEntityType())) {
                try {
                    return $this->aclManager->checkEntityStream($user, $noteParent);
                } catch (NotImplemented) {}
            }

            return $this->aclManager->checkEntity($user, $noteParent);
        }

        if ($noteParentId) {
            return false;
        }

        if (
            $note->getType() === Note::TYPE_POST &&
            $note->getCreatedById() !== null &&
            $note->getCreatedById() === $user->getId()
        ) {
            return true;
        }

        if ($note->getTargetType() === Note::TARGET_ALL) {
            return true;
        }

        if ($note->getTargetType() === Note::TARGET_TEAMS) {
            $intersect = array_intersect(
                $note->getLinkMultipleIdList(Field::TEAMS),
                $user->getLinkMultipleIdList(Field::TEAMS)
            );

            return count($intersect) > 0;
        }

        if ($note->getTargetType() === Note::TARGET_USERS) {
            return $this->entityManager
                ->getRelation($note, Note::LINK_USERS)
                ->isRelated($user);
        }

        if ($note->getTargetType() === Note::TARGET_PORTALS) {
            return $this->aclManager->getPermissionLevel($user, Permission::PORTAL) === Table::LEVEL_YES;
        }

        return false;
    }

    private function checkNoteTargetStreamAccess(User $user, Entity $target): bool
    {
        if (!$this->aclManager->checkEntity($user, $target)) {
            return false;
        }

        if ($this->streamService->checkIsEnabled($target->getEntityType())) {
            try {
                return $this->aclManager->checkEntityStream($user, $target);
            } catch (NotImplemented) {
                return false;
            }
        }

        return true;
    }

    private function isCreatedByUser(User $user, Attachment $entity): bool
    {
        $createdById = $entity->get('createdById');

        return is_string($createdById) &&
            $createdById !== '' &&
            $createdById === $user->getId();
    }

    private function findEntityById(string $entityType, string $id): ?Entity
    {
        if (!$this->entityManager->hasRepository($entityType)) {
            return null;
        }

        return $this->entityManager->getEntityById($entityType, $id);
    }
}
