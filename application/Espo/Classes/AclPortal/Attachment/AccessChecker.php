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

namespace Espo\Classes\AclPortal\Attachment;

use Espo\Core\Acl\AccessEntityCREDChecker;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Portal\Acl\DefaultAccessChecker;
use Espo\Core\Portal\Acl\Traits\DefaultAccessCheckerDependency;
use Espo\Core\Portal\AclManager;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Settings;
use Espo\Entities\User;
use Espo\ORM\Entity;

/**
 * @implements AccessEntityCREDChecker<Attachment>
 */
class AccessChecker implements AccessEntityCREDChecker
{
    use DefaultAccessCheckerDependency;

    private const string EMAIL_FIELD_ATTACHMENTS = 'attachments';

    public function __construct(
        private DefaultAccessChecker $defaultAccessChecker,
        private AclManager $aclManager,
        private EntityManager $entityManager,
    ) {}

    public function checkEntityRead(User $user, Entity $entity, ScopeData $data): bool
    {
        if (
            $entity->getRelatedType() === Settings::ENTITY_TYPE &&
            $entity->getTargetField() === Settings::FIELD_COMPANY_LOGO
        ) {
            return true;
        }

        $parentType = $entity->getParentType();
        $parentId = $entity->getParentId();

        $relatedType = $entity->getRelatedType();
        $relatedId = $entity->getRelatedId();

        $hasParentId = $parentId !== null && $parentId !== '';
        $hasParentType = $parentType !== null && $parentType !== '';
        $hasRelatedId = $relatedId !== null && $relatedId !== '';
        $hasRelatedType = $relatedType !== null && $relatedType !== '';

        if (!$hasParentId && !$hasRelatedId) {
            $createdById = $entity->getCreatedBy()?->getId();

            if (
                $createdById === null ||
                $createdById === '' ||
                !$user->hasId() ||
                $createdById !== $user->getId()
            ) {
                return false;
            }

            return $this->defaultAccessChecker->checkEntityRead($user, $entity, $data);
        }

        $parent = null;

        if ($hasParentId) {
            if (!$hasParentType) {
                return false;
            }

            $parent = $this->fetchTargetEntity($parentType, $parentId);
        } elseif ($hasRelatedId) {
            if (!$hasRelatedType) {
                return false;
            }

            $parent = $this->fetchTargetEntity($relatedType, $relatedId);
        }

        if (!$parent) {
            return false;
        }

        if ($parent instanceof Note) {
            return $this->checkEntityReadNoteParent($user, $parent, $entity);
        }

        try {
            if (!$this->aclManager->checkEntity($user, $parent)) {
                return false;
            }
        } catch (NotImplemented) {
            return false;
        }

        $targetField = $entity->getTargetField();

        if (
            $targetField !== null &&
            $targetField !== '' &&
            !$this->canReadField($user, $parent->getEntityType(), $targetField)
        ) {
            return false;
        }

        return true;
    }

    private function checkEntityReadNoteParent(User $user, Note $note, Attachment $attachment): bool
    {
        if ($note->isInternal()) {
            return false;
        }

        $noteParentType = $note->getParentType();
        $noteParentId = $note->getParentId();

        if (
            $noteParentId !== null &&
            $noteParentId !== '' &&
            (
                $noteParentType === null ||
                $noteParentType === '' ||
                !$this->hasReadableRepository($noteParentType)
            )
        ) {
            return false;
        }

        $noteRelatedType = $note->getRelatedType();
        $noteRelatedId = $note->getRelatedId();

        if (
            $noteRelatedId !== null &&
            $noteRelatedId !== '' &&
            (
                $noteRelatedType === null ||
                $noteRelatedType === '' ||
                !$this->hasReadableRepository($noteRelatedType) ||
                $note->getRelated() === null
            )
        ) {
            return false;
        }

        try {
            if (!$this->aclManager->checkEntityRead($user, $note)) {
                return false;
            }
        } catch (NotImplemented) {
            return false;
        }

        $targetField = $attachment->getTargetField();
        $noteField = ($targetField !== null && $targetField !== '') ?
            $targetField :
            Note::FIELD_ATTACHMENTS;

        if (!$this->canReadField($user, Note::ENTITY_TYPE, $noteField)) {
            return false;
        }

        if (
            $note->getType() === Note::TYPE_EMAIL_RECEIVED ||
            $note->getType() === Note::TYPE_EMAIL_SENT ||
            $noteRelatedType === Email::ENTITY_TYPE
        ) {
            if (!$this->aclManager->tryCheck($user, Email::ENTITY_TYPE, Table::ACTION_READ)) {
                return false;
            }

            if (!$this->canReadField($user, Email::ENTITY_TYPE, self::EMAIL_FIELD_ATTACHMENTS)) {
                return false;
            }
        }

        return true;
    }

    private function fetchTargetEntity(string $entityType, string $id): ?Entity
    {
        if (!$this->hasReadableRepository($entityType)) {
            return null;
        }

        return $this->entityManager->getEntityById($entityType, $id);
    }

    private function hasReadableRepository(string $entityType): bool
    {
        if ($entityType === Settings::ENTITY_TYPE) {
            return false;
        }

        return $this->entityManager->hasRepository($entityType);
    }

    private function canReadField(User $user, string $scope, string $field): bool
    {
        if (!$this->aclManager->checkField($user, $scope, $field)) {
            return false;
        }

        $forbiddenAttributes = $this->aclManager->getScopeForbiddenAttributeList($user, $scope);

        if (
            in_array($field, $forbiddenAttributes, true) ||
            in_array($field . 'Id', $forbiddenAttributes, true) ||
            in_array($field . 'Ids', $forbiddenAttributes, true)
        ) {
            return false;
        }

        return true;
    }
}
