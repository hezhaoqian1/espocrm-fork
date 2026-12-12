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
use Espo\Core\Acl\Scope;
use Espo\Core\Acl\Table;
use Espo\Core\Name\Field;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Settings;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\Core\Acl\AccessEntityCREDChecker;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Traits\DefaultAccessCheckerDependency;
use Espo\Core\AclManager;
use Espo\Core\Di\MetadataAware;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Stream\Service as StreamService;

/**
 * @implements AccessEntityCREDChecker<Attachment>
 */
class AccessChecker implements AccessEntityCREDChecker, MetadataAware
{
    use DefaultAccessCheckerDependency;

    private ?Metadata $metadata = null;

    public function __construct(
        private DefaultAccessChecker $defaultAccessChecker,
        private AclManager $aclManager,
        private EntityManager $entityManager,
        StreamService $streamService,
    ) {
        unset($streamService);
    }

    public function setMetadata(Metadata $metadata): void
    {
        $this->metadata = $metadata;
    }

    public function checkEntityRead(User $user, Entity $entity, ScopeData $data): bool
    {
        if ($this->isEffectiveCrmAdmin($user)) {
            return $this->checkAdminAccess($user, $entity, Table::ACTION_READ);
        }

        if (
            $entity->getRelatedType() === Settings::ENTITY_TYPE &&
            $entity->getTargetField() === Settings::FIELD_COMPANY_LOGO
        ) {
            return true;
        }

        if ($entity->isBeingUploaded() && !$this->isCreatedByUser($user, $entity)) {
            return false;
        }

        $parent = null;

        $parentType = $entity->getParentType();
        $parentId = $entity->getParentId() ?? $entity->getParent()?->getId();

        $relatedType = $entity->getRelatedType();
        $relatedId = $entity->getRelatedId() ?? $entity->getRelated()?->getId();

        $hasParentId = is_string($parentId) && $parentId !== '';
        $hasParentType = is_string($parentType) && $parentType !== '';
        $hasRelatedId = is_string($relatedId) && $relatedId !== '';
        $hasRelatedType = is_string($relatedType) && $relatedType !== '';

        if ($parentType === Note::ENTITY_TYPE && !$hasParentId) {
            if (!$this->isCreatedByUser($user, $entity)) {
                return false;
            }

            if (!$hasRelatedId) {
                return true;
            }

            if (!$hasRelatedType || !$this->isValidRdbEntityType($relatedType)) {
                return false;
            }

            $relatedTarget = $this->entityManager->getEntityById($relatedType, $relatedId);

            if (!$relatedTarget) {
                return false;
            }

            return $this->aclManager->tryCheck($user, $relatedTarget, Table::ACTION_READ) &&
                $this->aclManager->tryCheck($user, $relatedTarget, Table::ACTION_STREAM);
        }

        if (
            ($hasParentId && $hasRelatedType && !$hasRelatedId) ||
            ($hasRelatedId && $hasParentType && !$hasParentId)
        ) {
            return false;
        }

        $related = null;

        if ($hasParentId) {
            if (!$hasParentType || !$this->isValidRdbEntityType($parentType)) {
                return false;
            }

            $parent = $this->entityManager->getEntityById($parentType, $parentId);

            if (!$parent) {
                return false;
            }

            if ($hasRelatedId && ($relatedType !== $parentType || $relatedId !== $parentId)) {
                if (!$hasRelatedType || !$this->isValidRdbEntityType($relatedType)) {
                    return false;
                }

                $related = $this->entityManager->getEntityById($relatedType, $relatedId);

                if (!$related) {
                    return false;
                }
            }
        } else if ($hasRelatedId) {
            if (!$hasRelatedType || !$this->isValidRdbEntityType($relatedType)) {
                return false;
            }

            $parent = $this->entityManager->getEntityById($relatedType, $relatedId);

            if (!$parent) {
                return false;
            }
        } else {
            return $this->defaultAccessChecker->checkEntityRead($user, $entity, $data);
        }

        $targetField = $entity->getTargetField();

        if ($related !== null) {
            if ($related instanceof Note) {
                if (!$this->checkEntityReadNoteParent($user, $related, $entity)) {
                    return false;
                }
            } else {
                if (!$this->aclManager->tryCheck($user, $related, Table::ACTION_READ)) {
                    return false;
                }

                if (
                    is_string($targetField) &&
                    $targetField !== '' &&
                    !$this->aclManager->checkField($user, $related->getEntityType(), $targetField, Table::ACTION_READ)
                ) {
                    return false;
                }

                if ($related instanceof Email && !$this->canReadEmailAttachmentByRole($user, $entity)) {
                    return false;
                }
            }
        }

        if ($parent instanceof Note) {
            return $this->checkEntityReadNoteParent($user, $parent, $entity);
        }

        if ($this->aclManager->tryCheck($user, $parent, Table::ACTION_READ)) {
            if (is_string($targetField) && $targetField !== '') {
                if (!$this->aclManager->checkField($user, $parent->getEntityType(), $targetField, Table::ACTION_READ)) {
                    return false;
                }
            }

            if ($parent instanceof Email && !$this->canReadEmailAttachmentByRole($user, $entity)) {
                return false;
            }

            return true;
        }

        return false;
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
        $action = $isDelete ? Table::ACTION_DELETE : Table::ACTION_EDIT;

        if ($this->isEffectiveCrmAdmin($user)) {
            return $this->checkAdminAccess($user, $entity, $action);
        }

        $defaultAllowed = $isDelete
            ? $this->defaultAccessChecker->checkEntityDelete($user, $entity, $data)
            : $this->defaultAccessChecker->checkEntityEdit($user, $entity, $data);

        if (!$defaultAllowed) {
            return false;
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

        $parentType = $entity->getParentType();
        $parentId = $entity->getParentId() ?? $entity->getParent()?->getId();

        $relatedType = $entity->getRelatedType();
        $relatedId = $entity->getRelatedId() ?? $entity->getRelated()?->getId();

        $hasParentId = is_string($parentId) && $parentId !== '';
        $hasParentType = is_string($parentType) && $parentType !== '';
        $hasRelatedId = is_string($relatedId) && $relatedId !== '';
        $hasRelatedType = is_string($relatedType) && $relatedType !== '';

        if ($parentType === Note::ENTITY_TYPE && !$hasParentId) {
            if (!$this->isCreatedByUser($user, $entity)) {
                return false;
            }

            if (!$hasRelatedId) {
                return true;
            }

            if (!$hasRelatedType || !$this->isValidRdbEntityType($relatedType)) {
                return false;
            }

            $relatedTarget = $this->entityManager->getEntityById($relatedType, $relatedId);

            if (!$relatedTarget) {
                return false;
            }

            return $this->aclManager->tryCheck($user, $relatedTarget, Table::ACTION_READ) &&
                $this->aclManager->tryCheck($user, $relatedTarget, Table::ACTION_STREAM);
        }

        if (
            ($hasParentId && $hasRelatedType && !$hasRelatedId) ||
            ($hasRelatedId && $hasParentType && !$hasParentId)
        ) {
            return false;
        }

        $parent = null;
        $related = null;

        if ($hasParentId) {
            if (!$hasParentType || !$this->isValidRdbEntityType($parentType)) {
                return false;
            }

            $parent = $this->entityManager->getEntityById($parentType, $parentId);

            if (!$parent) {
                return false;
            }

            if ($hasRelatedId && ($relatedType !== $parentType || $relatedId !== $parentId)) {
                if (!$hasRelatedType || !$this->isValidRdbEntityType($relatedType)) {
                    return false;
                }

                $related = $this->entityManager->getEntityById($relatedType, $relatedId);

                if (!$related) {
                    return false;
                }
            }
        } else if ($hasRelatedId) {
            if (!$hasRelatedType || !$this->isValidRdbEntityType($relatedType)) {
                return false;
            }

            $parent = $this->entityManager->getEntityById($relatedType, $relatedId);

            if (!$parent) {
                return false;
            }
        } else {
            return $this->isCreatedByUser($user, $entity);
        }

        $targetField = $entity->getTargetField();

        if ($related !== null) {
            if (!$this->checkLinkedEntityEdit($user, $related, $entity, $targetField)) {
                return false;
            }
        }

        return $this->checkLinkedEntityEdit($user, $parent, $entity, $targetField);
    }

    private function isEffectiveCrmAdmin(User $user): bool
    {
        if ($user->isPortal()) {
            return false;
        }

        if ($this->aclManager->checkAdmin($user)) {
            return true;
        }

        if (!$user->isEffectiveAdmin()) {
            return false;
        }

        try {
            return $this->aclManager->checkScope($user, Scope::ADMIN);
        } catch (NotImplemented) {
            return false;
        }
    }

    /**
     * @param Table::ACTION_* $action
     */
    private function checkAdminAccess(User $user, Attachment $entity, string $action): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if ($entity->isBeingUploaded() && !$this->isCreatedByUser($user, $entity)) {
            $creatorId = $entity->get('createdById') ?? $entity->getCreatedBy()?->getId();

            if (
                is_string($creatorId) &&
                $creatorId !== '' &&
                !$this->checkAdminTargetUserAccess($user, $creatorId, $action)
            ) {
                return false;
            }
        }

        $refs = [
            [$entity->getParentType(), $entity->getParentId() ?? $entity->getParent()?->getId()],
            [$entity->getRelatedType(), $entity->getRelatedId() ?? $entity->getRelated()?->getId()],
        ];

        foreach ($refs as [$refType, $refId]) {
            if (!is_string($refType) || $refType === '' || !is_string($refId) || $refId === '') {
                continue;
            }

            if ($refType === User::ENTITY_TYPE) {
                if (!$this->checkAdminTargetUserAccess($user, $refId, $action)) {
                    return false;
                }

                continue;
            }

            if ($refType === Note::ENTITY_TYPE) {
                $note = $this->entityManager->getEntityById(Note::ENTITY_TYPE, $refId);

                if (!$note instanceof Note) {
                    continue;
                }

                $noteRefs = [
                    [$note->getParentType(), $note->getParentId()],
                    [$note->getRelatedType(), $note->getRelatedId()],
                ];

                foreach ($noteRefs as [$noteRefType, $noteRefId]) {
                    if (
                        $noteRefType === User::ENTITY_TYPE &&
                        is_string($noteRefId) &&
                        $noteRefId !== '' &&
                        !$this->checkAdminTargetUserAccess($user, $noteRefId, $action)
                    ) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * @param Table::ACTION_* $action
     */
    private function checkAdminTargetUserAccess(User $user, string $targetUserId, string $action): bool
    {
        $targetUser = $this->entityManager->getEntityById(User::ENTITY_TYPE, $targetUserId);

        if (!$targetUser instanceof User) {
            return true;
        }

        if ($targetUser->isSuperAdmin() || $targetUser->isSystem()) {
            return $this->aclManager->tryCheck($user, $targetUser, $action);
        }

        return true;
    }

    private function checkLinkedEntityEdit(
        User $user,
        Entity $linked,
        Attachment $entity,
        ?string $targetField,
    ): bool {
        if ($linked instanceof Note) {
            if (
                !$this->checkEntityReadNoteParent($user, $linked, $entity) ||
                !$this->aclManager->tryCheck($user, $linked, Table::ACTION_EDIT) ||
                !$this->canEditNoteAttachmentsField($user)
            ) {
                return false;
            }

            if (
                is_string($targetField) &&
                $targetField !== '' &&
                $targetField !== Note::FIELD_ATTACHMENTS &&
                !$this->aclManager->checkField($user, Note::ENTITY_TYPE, $targetField, Table::ACTION_EDIT)
            ) {
                return false;
            }

            return true;
        }

        if (!$this->aclManager->tryCheck($user, $linked, Table::ACTION_EDIT)) {
            return false;
        }

        if (
            is_string($targetField) &&
            $targetField !== '' &&
            !$this->aclManager->checkField($user, $linked->getEntityType(), $targetField, Table::ACTION_EDIT)
        ) {
            return false;
        }

        if ($linked instanceof Email && !$this->canEditEmailAttachmentByRole($user, $entity)) {
            return false;
        }

        return true;
    }

    private function canEditNoteAttachmentsField(User $user): bool
    {
        $forbiddenFields = $this->aclManager->getScopeForbiddenFieldList($user, Note::ENTITY_TYPE, Table::ACTION_EDIT);
        $forbiddenAttrs = $this->aclManager->getScopeForbiddenAttributeList($user, Note::ENTITY_TYPE, Table::ACTION_EDIT);
        $forbiddenLinks = $this->aclManager->getScopeForbiddenLinkList($user, Note::ENTITY_TYPE, Table::ACTION_EDIT);

        if (in_array(Note::FIELD_ATTACHMENTS, $forbiddenLinks, true)) {
            return false;
        }

        foreach (['attachments', 'attachmentsIds', 'attachmentsNames', 'attachmentsTypes'] as $field) {
            if (
                in_array($field, $forbiddenFields, true) ||
                in_array($field, $forbiddenAttrs, true)
            ) {
                return false;
            }
        }

        return $this->aclManager->checkField($user, Note::ENTITY_TYPE, Note::FIELD_ATTACHMENTS, Table::ACTION_EDIT);
    }

    private function canEditEmailAttachmentByRole(User $user, Attachment $entity): bool
    {
        if ($entity->getRole() === Attachment::ROLE_INLINE_ATTACHMENT) {
            return $this->aclManager->checkField($user, Email::ENTITY_TYPE, 'body', Table::ACTION_EDIT);
        }

        $forbiddenFields = $this->aclManager->getScopeForbiddenFieldList($user, Email::ENTITY_TYPE, Table::ACTION_EDIT);
        $forbiddenAttrs = $this->aclManager->getScopeForbiddenAttributeList($user, Email::ENTITY_TYPE, Table::ACTION_EDIT);
        $forbiddenLinks = $this->aclManager->getScopeForbiddenLinkList($user, Email::ENTITY_TYPE, Table::ACTION_EDIT);

        if (in_array('attachments', $forbiddenLinks, true)) {
            return false;
        }

        foreach (['attachments', 'attachmentsIds', 'attachmentsNames', 'attachmentsTypes'] as $field) {
            if (
                in_array($field, $forbiddenFields, true) ||
                in_array($field, $forbiddenAttrs, true)
            ) {
                return false;
            }
        }

        return $this->aclManager->checkField($user, Email::ENTITY_TYPE, 'attachments', Table::ACTION_EDIT);
    }

    private function isCreatedByUser(User $user, Attachment $entity): bool
    {
        $createdById = $entity->get('createdById') ?? $entity->getCreatedBy()?->getId();

        return is_string($createdById) &&
            $createdById !== '' &&
            $createdById === $user->getId();
    }

    private function checkEntityReadNoteParent(User $user, Note $note, ?Attachment $attachment = null): bool
    {
        if ($user->isPortal() && $note->isInternal()) {
            return false;
        }

        if (!$this->canReadNoteAttachmentsField($user)) {
            return false;
        }

        $targetField = $attachment?->getTargetField();

        if (
            is_string($targetField) &&
            $targetField !== '' &&
            $targetField !== Note::FIELD_ATTACHMENTS &&
            !$this->aclManager->checkField($user, Note::ENTITY_TYPE, $targetField, Table::ACTION_READ)
        ) {
            return false;
        }

        $noteType = $note->getType();
        $dataEmailId = $note->getData()->emailId ?? null;
        $hasDataEmailId = is_string($dataEmailId) && $dataEmailId !== '';
        $isEmailBacked =
            $noteType === Note::TYPE_EMAIL_SENT ||
            $noteType === Note::TYPE_EMAIL_RECEIVED ||
            $note->getRelatedType() === Email::ENTITY_TYPE ||
            $hasDataEmailId;

        if ($isEmailBacked) {
            if (!$this->checkEmailNoteAttachmentRead($user, $note)) {
                return false;
            }
        }

        if ($note->getRelatedType() !== Email::ENTITY_TYPE) {
            if (!$this->checkGenericNoteRelatedRead($user, $note)) {
                return false;
            }
        }

        $parentId = $note->getParentId();
        $parentType = $note->getParentType();
        $hasParentId = is_string($parentId) && $parentId !== '';
        $hasParentType = is_string($parentType) && $parentType !== '';

        if ($hasParentId || $hasParentType) {
            if (!$hasParentId || !$hasParentType || !$this->isValidRdbEntityType($parentType)) {
                return false;
            }

            $parent = $this->entityManager->getEntityById($parentType, $parentId);

            if (!$parent) {
                return false;
            }

            return $this->aclManager->tryCheck($user, $parent, Table::ACTION_READ) &&
                $this->aclManager->tryCheck($user, $parent, Table::ACTION_STREAM);
        }

        if ($noteType !== Note::TYPE_POST) {
            return false;
        }

        if ($note->getCreatedById() === $user->getId()) {
            return true;
        }

        if ($note->getTargetType() === Note::TARGET_TEAMS) {
            $noteTeamIds = $note->getLinkMultipleIdList(Field::TEAMS);

            foreach ($user->getLinkMultipleIdList(Field::TEAMS) as $teamId) {
                if (in_array($teamId, $noteTeamIds, true)) {
                    return true;
                }
            }

            return false;
        }

        if ($note->getTargetType() === Note::TARGET_USERS) {
            return $this->entityManager
                ->getRelation($note, Note::LINK_USERS)
                ->isRelated($user);
        }

        if ($note->getTargetType() === Note::TARGET_ALL) {
            return $note->isGlobal() && !$user->isPortal() && !$user->isApi();
        }

        if ($note->getTargetType() === Note::TARGET_PORTALS) {
            return !$user->isPortal() &&
                $this->aclManager->getPermissionLevel($user, Permission::PORTAL) === Table::LEVEL_YES;
        }

        return false;
    }

    private function canReadNoteAttachmentsField(User $user): bool
    {
        $forbiddenFields = $this->aclManager->getScopeForbiddenFieldList($user, Note::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenAttrs = $this->aclManager->getScopeForbiddenAttributeList($user, Note::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenLinks = $this->aclManager->getScopeForbiddenLinkList($user, Note::ENTITY_TYPE, Table::ACTION_READ);

        if (in_array(Note::FIELD_ATTACHMENTS, $forbiddenLinks, true)) {
            return false;
        }

        foreach (['attachments', 'attachmentsIds', 'attachmentsNames', 'attachmentsTypes'] as $field) {
            if (
                in_array($field, $forbiddenFields, true) ||
                in_array($field, $forbiddenAttrs, true)
            ) {
                return false;
            }
        }

        return $this->aclManager->checkField($user, Note::ENTITY_TYPE, Note::FIELD_ATTACHMENTS, Table::ACTION_READ);
    }

    private function canReadEmailAttachmentByRole(User $user, Attachment $entity): bool
    {
        if ($entity->getRole() === Attachment::ROLE_INLINE_ATTACHMENT) {
            return $this->aclManager->checkField($user, Email::ENTITY_TYPE, 'body', Table::ACTION_READ);
        }

        return $this->canReadEmailAttachmentsField($user);
    }

    private function canReadEmailAttachmentsField(User $user): bool
    {
        $forbiddenFields = $this->aclManager->getScopeForbiddenFieldList($user, Email::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenAttrs = $this->aclManager->getScopeForbiddenAttributeList($user, Email::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenLinks = $this->aclManager->getScopeForbiddenLinkList($user, Email::ENTITY_TYPE, Table::ACTION_READ);

        if (in_array('attachments', $forbiddenLinks, true)) {
            return false;
        }

        foreach (['attachments', 'attachmentsIds', 'attachmentsNames', 'attachmentsTypes'] as $field) {
            if (
                in_array($field, $forbiddenFields, true) ||
                in_array($field, $forbiddenAttrs, true)
            ) {
                return false;
            }
        }

        return $this->aclManager->checkField($user, Email::ENTITY_TYPE, 'attachments', Table::ACTION_READ);
    }

    private function checkEmailNoteAttachmentRead(User $user, Note $note): bool
    {
        try {
            if (!$this->aclManager->checkScope($user, Email::ENTITY_TYPE, Table::ACTION_READ)) {
                return false;
            }
        } catch (NotImplemented) {
            return false;
        }

        if (!$this->canReadEmailAttachmentsField($user)) {
            return false;
        }

        if (!$this->isValidRdbEntityType(Email::ENTITY_TYPE)) {
            return false;
        }

        $emailIdList = [];

        if ($note->getRelatedType() === Email::ENTITY_TYPE) {
            $relatedId = $note->getRelatedId();

            if (is_string($relatedId) && $relatedId !== '') {
                $emailIdList[$relatedId] = true;
            }
        }

        $data = $note->getData();
        $dataEmailId = $data->emailId ?? null;

        if (is_string($dataEmailId) && $dataEmailId !== '') {
            $emailIdList[$dataEmailId] = true;
        }

        if ($emailIdList === []) {
            return false;
        }

        foreach (array_map('strval', array_keys($emailIdList)) as $emailId) {
            $email = $this->entityManager->getEntityById(Email::ENTITY_TYPE, $emailId);

            if (!$email || !$this->aclManager->tryCheck($user, $email, Table::ACTION_READ)) {
                return false;
            }
        }

        return true;
    }

    private function checkGenericNoteRelatedRead(User $user, Note $note): bool
    {
        $relatedId = $note->getRelatedId();
        $relatedType = $note->getRelatedType();
        $hasRelatedId = is_string($relatedId) && $relatedId !== '';
        $hasRelatedType = is_string($relatedType) && $relatedType !== '';

        if (!$hasRelatedId && !$hasRelatedType) {
            return true;
        }

        if (!$hasRelatedId || !$hasRelatedType || !$this->isValidRdbEntityType($relatedType)) {
            return false;
        }

        $related = $this->entityManager->getEntityById($relatedType, $relatedId);

        if ($related) {
            return $this->aclManager->tryCheck($user, $related, Table::ACTION_READ);
        }

        $repo = $this->entityManager->getRepository($relatedType);

        if (!$repo instanceof RDBRepository) {
            return false;
        }

        $deletedRelated = $repo
            ->clone(
                SelectBuilder::create()
                    ->from($relatedType)
                    ->where([Attribute::ID => $relatedId])
                    ->withDeleted()
                    ->build()
            )
            ->findOne();

        if ($deletedRelated) {
            return $this->aclManager->tryCheck($user, $deletedRelated, Table::ACTION_READ);
        }

        if ($relatedType === User::ENTITY_TYPE) {
            return false;
        }

        if (
            (!$user->isEffectiveAdmin() || $user->isPortal()) &&
            $this->hasMandatoryAccessControlFilter($relatedType)
        ) {
            return false;
        }

        return $this->aclManager->tryCheck($user, $relatedType, Table::ACTION_READ) &&
            $this->aclManager->getLevel($user, $relatedType, Table::ACTION_READ) === Table::LEVEL_ALL;
    }

    private function hasMandatoryAccessControlFilter(string $entityType): bool
    {
        if ($this->metadata === null) {
            return true;
        }

        return !empty($this->metadata->get(['selectDefs', $entityType, 'accessControlFilterClassNameMap', 'mandatory']));
    }

    private function isValidRdbEntityType(string $entityType): bool
    {
        if (
            !$this->entityManager->hasRepository($entityType) ||
            !$this->entityManager->getRepository($entityType) instanceof RDBRepository
        ) {
            return false;
        }

        $defs = $this->entityManager->getDefs();

        if ($defs->hasEntity($entityType) && $defs->getEntity($entityType)->getParam('skipRebuild')) {
            return false;
        }

        return true;
    }
}
