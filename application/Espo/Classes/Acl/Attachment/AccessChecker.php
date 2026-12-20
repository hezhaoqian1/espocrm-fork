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
use Espo\Core\Utils\InlineAttachment\InlineAttachmentUtil;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Stream\Service as StreamService;
use PDO;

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
        if ($user->isSuperAdmin() && $user->isEffectiveAdmin() && !$user->isPortal()) {
            return true;
        }

        $hydrated = $this->hydrateAttachmentForAcl($entity);

        if ($hydrated === null) {
            return false;
        }

        $entity = $hydrated;

        $parentType = $entity->getParentType();
        $parentId = $entity->getParentId() ?? $entity->getParent()?->getId();

        $relatedType = $entity->getRelatedType();
        $relatedId = $entity->getRelatedId() ?? $entity->getRelated()?->getId();

        $hasParentId = is_string($parentId) && $parentId !== '';
        $hasParentType = is_string($parentType) && $parentType !== '';
        $hasRelatedId = is_string($relatedId) && $relatedId !== '';
        $hasRelatedType = is_string($relatedType) && $relatedType !== '';

        if (
            $relatedType === Settings::ENTITY_TYPE &&
            $entity->getTargetField() === Settings::FIELD_COMPANY_LOGO &&
            (!$hasParentType || $parentType === Settings::ENTITY_TYPE) &&
            (!$hasParentId || $parentType === Settings::ENTITY_TYPE)
        ) {
            return true;
        }

        $parent = null;

        if (
            $user->isEffectiveAdmin() &&
            !$user->isPortal() &&
            ($parentType === Settings::ENTITY_TYPE || $relatedType === Settings::ENTITY_TYPE) &&
            (!$hasParentType || $parentType === Settings::ENTITY_TYPE) &&
            (!$hasParentId || $parentType === Settings::ENTITY_TYPE) &&
            (!$hasRelatedType || $relatedType === Settings::ENTITY_TYPE) &&
            (!$hasRelatedId || $relatedType === Settings::ENTITY_TYPE)
        ) {
            return true;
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
            if ($user->isEffectiveAdmin() && !$user->isPortal()) {
                $creatorId = $this->resolveAttachmentCreatorId($entity);

                if ($creatorId !== null && $creatorId !== $user->getId()) {
                    $creator = $this->entityManager->getEntityById(User::ENTITY_TYPE, $creatorId);

                    if (
                        $creator === null ||
                        (!$creator->isSystem() && !$this->aclManager->tryCheck($user, $creator, Table::ACTION_READ))
                    ) {
                        return false;
                    }
                }
            }

            return $this->defaultAccessChecker->checkEntityRead($user, $entity, $data);
        }

        if ($related !== null) {
            $isNoteStreamParent = $parent instanceof Note &&
                $related->getEntityType() === $parent->getParentType() &&
                $related->getId() === $parent->getParentId();

            if ($related instanceof Note) {
                if (!$this->checkEntityReadNoteParent($user, $related, $entity)) {
                    return false;
                }
            } elseif (!$isNoteStreamParent) {
                if (
                    !$this->aclManager->tryCheck($user, $related, Table::ACTION_READ) ||
                    !$this->canAccessTargetFieldForEntity($user, $related, $entity, Table::ACTION_READ)
                ) {
                    return false;
                }
            }
        }

        if ($parent instanceof Note) {
            return $this->checkEntityReadNoteParent($user, $parent, $entity);
        }

        return $this->aclManager->tryCheck($user, $parent, Table::ACTION_READ) &&
            $this->canAccessTargetFieldForEntity($user, $parent, $entity, Table::ACTION_READ);
    }

    public function checkEntityEdit(User $user, Entity $entity, ScopeData $data): bool
    {
        return $this->checkEntityModify($user, $entity, $data, Table::ACTION_EDIT);
    }

    public function checkEntityDelete(User $user, Entity $entity, ScopeData $data): bool
    {
        return $this->checkEntityModify($user, $entity, $data, Table::ACTION_DELETE);
    }

    /**
     * @param Table::ACTION_EDIT|Table::ACTION_DELETE $action
     */
    private function checkEntityModify(User $user, Attachment $entity, ScopeData $data, string $action): bool
    {
        if ($user->isSuperAdmin() && $user->isEffectiveAdmin() && !$user->isPortal()) {
            return true;
        }

        $hydrated = $this->hydrateAttachmentForAcl($entity);

        if ($hydrated === null) {
            return false;
        }

        $entity = $hydrated;

        $baseAllowed = $action === Table::ACTION_EDIT
            ? $this->defaultAccessChecker->checkEntityEdit($user, $entity, $data)
            : $this->defaultAccessChecker->checkEntityDelete($user, $entity, $data);

        if (!$baseAllowed) {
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

        if ($parentType === Settings::ENTITY_TYPE || $relatedType === Settings::ENTITY_TYPE) {
            return $user->isEffectiveAdmin() &&
                !$user->isPortal() &&
                (!$hasParentType || $parentType === Settings::ENTITY_TYPE) &&
                (!$hasParentId || $parentType === Settings::ENTITY_TYPE) &&
                (!$hasRelatedType || $relatedType === Settings::ENTITY_TYPE) &&
                (!$hasRelatedId || $relatedType === Settings::ENTITY_TYPE);
        }

        if (!$this->checkEntityRead($user, $entity, $data)) {
            return false;
        }

        if ($hasParentId) {
            if (!$hasParentType || !$this->isValidRdbEntityType($parentType)) {
                return false;
            }

            $parent = $this->entityManager->getEntityById($parentType, $parentId);
            $parentAction = $parent instanceof Note ? $action : Table::ACTION_EDIT;

            if (
                !$parent ||
                !$this->aclManager->tryCheck($user, $parent, $parentAction) ||
                !$this->canEditTargetFieldForEntity($user, $parent, $entity)
            ) {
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

                $isNoteStreamParent = $parent instanceof Note &&
                    $related->getEntityType() === $parent->getParentType() &&
                    $related->getId() === $parent->getParentId();

                if ($isNoteStreamParent) {
                    if (
                        !$this->aclManager->tryCheck($user, $related, Table::ACTION_READ) ||
                        ((!$user->isEffectiveAdmin() || $user->isPortal()) && !$this->aclManager->tryCheck($user, $related, Table::ACTION_STREAM))
                    ) {
                        return false;
                    }
                } else {
                    $relatedAction = $related instanceof Note ? $action : Table::ACTION_EDIT;

                    if (
                        !$this->aclManager->tryCheck($user, $related, $relatedAction) ||
                        !$this->canEditTargetFieldForEntity($user, $related, $entity)
                    ) {
                        return false;
                    }
                }
            }

            return true;
        }

        if ($hasRelatedId) {
            if (!$hasRelatedType || !$this->isValidRdbEntityType($relatedType)) {
                return false;
            }

            $related = $this->entityManager->getEntityById($relatedType, $relatedId);
            $relatedAction = $related instanceof Note ? $action : Table::ACTION_EDIT;

            return $related !== null &&
                $this->aclManager->tryCheck($user, $related, $relatedAction) &&
                $this->canEditTargetFieldForEntity($user, $related, $entity);
        }

        $creatorId = $this->resolveAttachmentCreatorId($entity);

        if (!$user->isEffectiveAdmin() || $user->isPortal()) {
            return $creatorId !== null && $creatorId === $user->getId();
        }

        if ($creatorId !== null && $creatorId !== $user->getId()) {
            $creator = $this->entityManager->getEntityById(User::ENTITY_TYPE, $creatorId);

            if (
                $creator === null ||
                (!$creator->isSystem() && !$this->aclManager->tryCheck($user, $creator, Table::ACTION_EDIT))
            ) {
                return false;
            }
        }

        return true;
    }

    private function canEditTargetFieldForEntity(User $user, Entity $owner, Attachment $entity): bool
    {
        return $this->canAccessTargetFieldForEntity($user, $owner, $entity, Table::ACTION_EDIT);
    }

    /**
     * @param Table::ACTION_READ|Table::ACTION_EDIT $action
     */
    private function canAccessTargetFieldForEntity(
        User $user,
        Entity $owner,
        Attachment $entity,
        string $action,
    ): bool {
        $targetField = $entity->getTargetField();
        $hasTargetField = is_string($targetField) && $targetField !== '';
        $attachmentId = $entity->hasId() ? $entity->getId() : null;
        $hasAttachmentId = is_string($attachmentId) && $attachmentId !== '';

        if ($owner instanceof Note) {
            $noteFileFields = $this->getOwnerAttachmentFieldTypes(Note::ENTITY_TYPE, false);
            $noteWysiwygFields = $this->getOwnerAttachmentFieldTypes(Note::ENTITY_TYPE, true);
            $allMatchedFields = $hasAttachmentId
                ? array_values(array_unique(array_merge(
                    $this->findMatchedOwnerAttachmentFields($owner, $attachmentId, $noteFileFields, false),
                    $this->findMatchedOwnerAttachmentFields($owner, $attachmentId, $noteWysiwygFields, true),
                )))
                : [];

            if ($hasTargetField && !$this->isFieldAndLinkAllowed($user, Note::ENTITY_TYPE, $targetField, $action)) {
                return false;
            }

            if ($allMatchedFields !== []) {
                if ($action === Table::ACTION_EDIT) {
                    foreach ($allMatchedFields as $fieldName) {
                        if (!$this->isFieldAndLinkAllowed($user, Note::ENTITY_TYPE, $fieldName, $action)) {
                            return false;
                        }
                    }

                    if ($hasTargetField && $allMatchedFields === [$targetField]) {
                        return true;
                    }
                } elseif ($hasTargetField && in_array($targetField, $allMatchedFields, true)) {
                    return true;
                } else {
                    foreach ($allMatchedFields as $fieldName) {
                        if (!$this->isFieldAndLinkAllowed($user, Note::ENTITY_TYPE, $fieldName, $action)) {
                            return false;
                        }
                    }
                }
            }

            if ($hasTargetField && $targetField !== Note::FIELD_ATTACHMENTS) {
                $targetType = $noteFileFields[$targetField] ?? $noteWysiwygFields[$targetField] ?? null;

                if ($targetType === 'attachmentMultiple') {
                    return true;
                }

                if ($targetType !== null) {
                    if ($hasAttachmentId && in_array($targetField, $allMatchedFields, true)) {
                        return true;
                    }

                    if (
                        !$hasAttachmentId ||
                        !$this->isOwnerFieldDisproven($owner, $targetField, $targetType, $attachmentId)
                    ) {
                        return true;
                    }
                }

                return $this->areAllAttachmentMultipleFieldsAllowed(
                    $user,
                    Note::ENTITY_TYPE,
                    $noteFileFields,
                    Note::FIELD_ATTACHMENTS,
                    $action,
                    $targetField
                );
            }

            if ($hasTargetField) {
                return true;
            }

            return $this->areAllAttachmentMultipleFieldsAllowed(
                $user,
                Note::ENTITY_TYPE,
                $noteFileFields,
                Note::FIELD_ATTACHMENTS,
                $action
            );
        }

        if ($owner instanceof Email) {
            $emailFileFields = $this->getOwnerAttachmentFieldTypes(Email::ENTITY_TYPE, false);
            $emailWysiwygFields = $this->getOwnerAttachmentFieldTypes(Email::ENTITY_TYPE, true);
            $allMatchedFields = $hasAttachmentId
                ? array_values(array_unique(array_merge(
                    $this->findMatchedOwnerAttachmentFields($owner, $attachmentId, $emailFileFields, false),
                    $this->findMatchedOwnerAttachmentFields($owner, $attachmentId, $emailWysiwygFields, true),
                )))
                : [];

            if ($hasTargetField && !$this->isFieldAndLinkAllowed($user, Email::ENTITY_TYPE, $targetField, $action)) {
                return false;
            }

            if ($entity->getRole() === Attachment::ROLE_INLINE_ATTACHMENT) {
                if (
                    $targetField !== 'body' &&
                    !$this->isFieldAndLinkAllowed($user, Email::ENTITY_TYPE, 'body', $action)
                ) {
                    return false;
                }

                foreach ($allMatchedFields as $fieldName) {
                    if ($fieldName === 'body' || ($hasTargetField && $fieldName === $targetField)) {
                        continue;
                    }

                    if (!$this->isFieldAndLinkAllowed($user, Email::ENTITY_TYPE, $fieldName, $action)) {
                        return false;
                    }
                }

                $bodyDisproven = $hasAttachmentId &&
                    $this->isOwnerFieldDisproven($owner, 'body', 'wysiwyg', $attachmentId);

                if ($bodyDisproven || ($action === Table::ACTION_EDIT && !$hasTargetField)) {
                    return $this->areAllAttachmentMultipleFieldsAllowed(
                        $user,
                        Email::ENTITY_TYPE,
                        $emailFileFields,
                        'attachments',
                        $action,
                        $hasTargetField ? $targetField : null
                    );
                }

                return true;
            }

            if ($allMatchedFields !== []) {
                if ($action === Table::ACTION_EDIT) {
                    foreach ($allMatchedFields as $fieldName) {
                        if (!$this->isFieldAndLinkAllowed($user, Email::ENTITY_TYPE, $fieldName, $action)) {
                            return false;
                        }
                    }

                    if ($hasTargetField && $allMatchedFields === [$targetField]) {
                        return true;
                    }
                } elseif ($hasTargetField && in_array($targetField, $allMatchedFields, true)) {
                    return true;
                } else {
                    foreach ($allMatchedFields as $fieldName) {
                        if (!$this->isFieldAndLinkAllowed($user, Email::ENTITY_TYPE, $fieldName, $action)) {
                            return false;
                        }
                    }
                }
            }

            if ($hasTargetField && $targetField !== 'attachments') {
                $targetType = $emailFileFields[$targetField] ?? $emailWysiwygFields[$targetField] ?? null;

                if ($targetType === 'attachmentMultiple') {
                    return true;
                }

                if ($targetType !== null) {
                    if ($hasAttachmentId && in_array($targetField, $allMatchedFields, true)) {
                        return true;
                    }

                    if (
                        !$hasAttachmentId ||
                        !$this->isOwnerFieldDisproven($owner, $targetField, $targetType, $attachmentId)
                    ) {
                        return true;
                    }
                }

                return $this->areAllAttachmentMultipleFieldsAllowed(
                    $user,
                    Email::ENTITY_TYPE,
                    $emailFileFields,
                    'attachments',
                    $action,
                    $targetField
                );
            }

            if ($hasTargetField) {
                return true;
            }

            return $this->areAllAttachmentMultipleFieldsAllowed(
                $user,
                Email::ENTITY_TYPE,
                $emailFileFields,
                'attachments',
                $action
            );
        }

        $ownerType = $owner->getEntityType();
        $isInline = $entity->getRole() === Attachment::ROLE_INLINE_ATTACHMENT;

        if ($hasTargetField && !$this->isFieldAndLinkAllowed($user, $ownerType, $targetField, $action)) {
            return false;
        }

        $roleFieldDefs = $this->getOwnerAttachmentFieldTypes($ownerType, $isInline);
        $oppositeRoleFieldDefs = $this->getOwnerAttachmentFieldTypes($ownerType, !$isInline);

        $matchedFields = $hasAttachmentId
            ? $this->findMatchedOwnerAttachmentFields($owner, $attachmentId, $roleFieldDefs, $isInline)
            : [];
        $oppositeMatched = $hasAttachmentId && $oppositeRoleFieldDefs !== []
            ? $this->findMatchedOwnerAttachmentFields($owner, $attachmentId, $oppositeRoleFieldDefs, !$isInline)
            : [];
        $allMatchedFields = array_values(array_unique(array_merge($matchedFields, $oppositeMatched)));

        if ($allMatchedFields !== []) {
            if ($action === Table::ACTION_EDIT) {
                foreach ($allMatchedFields as $fieldName) {
                    if (!$this->isFieldAndLinkAllowed($user, $ownerType, $fieldName, $action)) {
                        return false;
                    }
                }

                if (!$hasTargetField || $allMatchedFields !== [$targetField]) {
                    foreach (array_merge($roleFieldDefs, $oppositeRoleFieldDefs) as $fieldName => $fieldType) {
                        if (
                            $fieldType === 'attachmentMultiple' &&
                            !in_array($fieldName, $allMatchedFields, true) &&
                            !$this->isFieldAndLinkAllowed($user, $ownerType, $fieldName, $action)
                        ) {
                            return false;
                        }
                    }
                }

                return true;
            }

            if ($hasTargetField && in_array($targetField, $allMatchedFields, true)) {
                return true;
            }

            foreach ($allMatchedFields as $fieldName) {
                if (!$this->isFieldAndLinkAllowed($user, $ownerType, $fieldName, $action)) {
                    return false;
                }
            }

            return true;
        }

        if ($roleFieldDefs === [] && $oppositeRoleFieldDefs === []) {
            return true;
        }

        if ($hasTargetField) {
            $targetType = $roleFieldDefs[$targetField] ?? $oppositeRoleFieldDefs[$targetField] ?? null;

            if ($targetType === 'attachmentMultiple') {
                return true;
            }

            if (
                $targetType !== null &&
                (!$hasAttachmentId || !$this->isOwnerFieldDisproven($owner, $targetField, $targetType, $attachmentId))
            ) {
                return true;
            }
        }

        $fallbackFields = array_keys($roleFieldDefs);

        if ($fallbackFields === []) {
            $fallbackFields = array_keys($oppositeRoleFieldDefs);
        } else {
            foreach ($oppositeRoleFieldDefs as $oppFieldName => $oppFieldType) {
                if ($oppFieldType === 'attachmentMultiple' && !in_array($oppFieldName, $fallbackFields, true)) {
                    $fallbackFields[] = $oppFieldName;
                }
            }
        }

        foreach ($fallbackFields as $fieldName) {
            if (!$this->isFieldAndLinkAllowed($user, $ownerType, $fieldName, $action)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, string> $fieldDefs
     * @return list<string>
     */
    private function findMatchedOwnerAttachmentFields(
        Entity $owner,
        string $attachmentId,
        array $fieldDefs,
        bool $isInline
    ): array {
        /** @var list<string> $matchedFields */
        $matchedFields = [];
        $normalizedId = strtolower($attachmentId);

        if ($isInline) {
            foreach (array_keys($fieldDefs) as $fieldName) {
                $rawHtml = $owner->get($fieldName);

                if (
                    is_string($rawHtml) &&
                    $rawHtml !== '' &&
                    in_array(
                        $normalizedId,
                        array_map('strtolower', InlineAttachmentUtil::extractDecodedIds($rawHtml)),
                        true
                    )
                ) {
                    $matchedFields[] = $fieldName;
                }
            }

            return $matchedFields;
        }

        foreach ($fieldDefs as $fieldName => $fieldType) {
            if (!in_array($fieldType, ['file', 'image'], true)) {
                continue;
            }

            $rawValue = $owner->get($fieldName . 'Id');

            if (is_string($rawValue) && strtolower($rawValue) === $normalizedId) {
                $matchedFields[] = $fieldName;
            }
        }

        return $matchedFields;
    }

    private function isOwnerFieldDisproven(
        Entity $owner,
        string $fieldName,
        string $fieldType,
        string $attachmentId,
    ): bool {
        $normalizedId = strtolower($attachmentId);

        if ($fieldType === 'wysiwyg') {
            if (!$owner->has($fieldName)) {
                return false;
            }

            $value = $owner->get($fieldName);

            return !is_string($value) ||
                !in_array(
                    $normalizedId,
                    array_map('strtolower', InlineAttachmentUtil::extractDecodedIds($value)),
                    true
                );
        }

        if ($fieldType === 'file' || $fieldType === 'image') {
            $idAttr = $fieldName . 'Id';

            if (!$owner->has($idAttr)) {
                return false;
            }

            $rawValue = $owner->get($idAttr);

            return !is_string($rawValue) || strtolower($rawValue) !== $normalizedId;
        }

        return false;
    }

    /**
     * @param array<string, string> $fileFields
     * @param Table::ACTION_READ|Table::ACTION_EDIT $action
     */
    private function areAllAttachmentMultipleFieldsAllowed(
        User $user,
        string $scope,
        array $fileFields,
        string $defaultField,
        string $action,
        ?string $alreadyCheckedField = null,
    ): bool {
        $fieldsToCheck = [$defaultField];

        foreach ($fileFields as $fieldName => $fieldType) {
            if ($fieldType === 'attachmentMultiple' && !in_array($fieldName, $fieldsToCheck, true)) {
                $fieldsToCheck[] = $fieldName;
            }
        }

        foreach ($fieldsToCheck as $fieldName) {
            if ($alreadyCheckedField !== null && $fieldName === $alreadyCheckedField) {
                continue;
            }

            if (!$this->isFieldAndLinkAllowed($user, $scope, $fieldName, $action)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param Table::ACTION_READ|Table::ACTION_EDIT $action
     */
    private function isFieldAndLinkAllowed(User $user, string $scope, string $field, string $action): bool
    {
        $forbiddenFields = $this->aclManager->getScopeForbiddenFieldList($user, $scope, $action);
        $forbiddenAttrs = $this->aclManager->getScopeForbiddenAttributeList($user, $scope, $action);
        $forbiddenLinks = $this->aclManager->getScopeForbiddenLinkList($user, $scope, $action);

        if (in_array($field, $forbiddenLinks, true)) {
            return false;
        }

        foreach ([$field, $field . 'Id', $field . 'Name', $field . 'Ids', $field . 'Names', $field . 'Types'] as $attr) {
            if (
                in_array($attr, $forbiddenFields, true) ||
                in_array($attr, $forbiddenAttrs, true)
            ) {
                return false;
            }
        }

        return $this->aclManager->checkField($user, $scope, $field, $action);
    }

    /**
     * @return array<string, string>
     */
    private function getOwnerAttachmentFieldTypes(string $entityType, bool $inlineOnly = false): array
    {
        $allowedTypes = $inlineOnly ? ['wysiwyg'] : ['file', 'image', 'attachmentMultiple'];

        /** @var array<string, string> $result */
        $result = [];
        $metaFields = $this->metadata?->get(['entityDefs', $entityType, 'fields']);

        if (is_array($metaFields)) {
            foreach ($metaFields as $fieldName => $fieldDef) {
                $type = is_array($fieldDef) ? ($fieldDef['type'] ?? null) : null;

                if (
                    is_string($fieldName) &&
                    is_string($type) &&
                    in_array($type, $allowedTypes, true)
                ) {
                    $result[$fieldName] = $type;
                }
            }

            if ($result !== []) {
                return $result;
            }
        }

        $defs = $this->entityManager->getDefs();

        if (!$defs->hasEntity($entityType)) {
            return [];
        }

        foreach ($defs->getEntity($entityType)->getFieldList() as $fieldDefs) {
            $type = $fieldDefs->getType();

            if (in_array($type, $allowedTypes, true)) {
                $result[$fieldDefs->getName()] = $type;
            }
        }

        return $result;
    }

    private function hydrateAttachmentForAcl(Attachment $entity): ?Attachment
    {
        if (!$entity->hasId() || $entity->getId() === '') {
            return $entity;
        }

        $isPartial = $entity->isPartiallyLoaded();

        if (!$isPartial && $entity->isNew()) {
            return $entity;
        }

        $requiredAttrs = [
            'parentId',
            'parentType',
            'relatedId',
            'relatedType',
            'field',
            'role',
            'createdById',
        ];

        foreach ($requiredAttrs as $attr) {
            $isMissing = $isPartial
                ? (!$entity->hasLoadedAttribute($attr) || !$entity->hasLoadedFetchedAttribute($attr))
                : !$entity->has($attr);

            if ($isMissing) {
                $loaded = $this->entityManager->getEntityById(Attachment::ENTITY_TYPE, $entity->getId());

                return $loaded instanceof Attachment ? $loaded : null;
            }
        }

        return $entity;
    }

    private function resolveAttachmentCreatorId(Attachment $entity): ?string
    {
        $creatorId = $entity->get('createdById');

        return is_string($creatorId) && $creatorId !== '' ? $creatorId : null;
    }

    private function checkEntityReadNoteParent(User $user, Note $note, ?Attachment $attachment = null): bool
    {
        if ($user->isPortal() && $note->isInternal()) {
            return false;
        }

        if ($attachment !== null) {
            if (!$this->canAccessTargetFieldForEntity($user, $note, $attachment, Table::ACTION_READ)) {
                return false;
            }
        } elseif (!$this->isFieldAndLinkAllowed($user, Note::ENTITY_TYPE, Note::FIELD_ATTACHMENTS, Table::ACTION_READ)) {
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

            if (!$this->aclManager->tryCheck($user, $parent, Table::ACTION_READ)) {
                return false;
            }

            if ($user->isEffectiveAdmin() && !$user->isPortal()) {
                return true;
            }

            return $this->aclManager->tryCheck($user, $parent, Table::ACTION_STREAM);
        }

        if ($noteType !== Note::TYPE_POST) {
            return false;
        }

        $creatorId = $this->resolveNoteCreatorId($note);

        if ($creatorId === $user->getId()) {
            return true;
        }

        if ($user->isEffectiveAdmin() && !$user->isPortal()) {
            $targetType = $note->getTargetType();

            if ($targetType === Note::TARGET_SELF) {
                if ($creatorId === null) {
                    return false;
                }

                $creator = $this->entityManager->getEntityById(User::ENTITY_TYPE, $creatorId);

                return $creator !== null && $this->aclManager->tryCheck($user, $creator, Table::ACTION_READ);
            }

            if ($targetType === Note::TARGET_USERS) {
                $targetUserIds = $this->getAllNoteTargetUserIds($note);

                if (in_array($user->getId(), $targetUserIds, true)) {
                    return true;
                }

                if ($creatorId === null) {
                    return false;
                }

                $creator = $this->entityManager->getEntityById(User::ENTITY_TYPE, $creatorId);

                if ($creator === null || !$this->aclManager->tryCheck($user, $creator, Table::ACTION_READ)) {
                    return false;
                }

                if ($targetUserIds === []) {
                    return false;
                }

                foreach ($targetUserIds as $targetUserId) {
                    $targetUser = $this->entityManager->getEntityById(User::ENTITY_TYPE, $targetUserId);

                    if ($targetUser === null || !$this->aclManager->tryCheck($user, $targetUser, Table::ACTION_READ)) {
                        return false;
                    }
                }

                return true;
            }

            if ($targetType === Note::TARGET_ALL) {
                return $note->isGlobal();
            }

            if ($targetType === Note::TARGET_TEAMS) {
                return $note->getLinkMultipleIdList(Field::TEAMS) !== [];
            }

            if ($targetType === Note::TARGET_PORTALS) {
                return $note->getLinkMultipleIdList('portals') !== [];
            }

            return false;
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
                $this->aclManager->getPermissionLevel($user, Permission::PORTAL) === Table::LEVEL_YES &&
                $note->getLinkMultipleIdList('portals') !== [];
        }

        return false;
    }

    private function resolveNoteCreatorId(Note $note): ?string
    {
        $creatorId = $note->getCreatedById();

        if (is_string($creatorId) && $creatorId !== '') {
            return $creatorId;
        }

        if (!$note->has('createdById') && $note->hasId() && $note->getId() !== '') {
            $loaded = $this->entityManager->getEntityById(Note::ENTITY_TYPE, $note->getId());

            if ($loaded instanceof Note) {
                $loadedCreatorId = $loaded->getCreatedById();

                return is_string($loadedCreatorId) && $loadedCreatorId !== '' ? $loadedCreatorId : null;
            }
        }

        return null;
    }

    /**
     * @return string[]
     */
    private function getAllNoteTargetUserIds(Note $note): array
    {
        /** @var array<string, true> $idMap */
        $idMap = [];

        foreach ($note->getLinkMultipleIdList('users') as $uid) {
            if ($uid !== '') {
                $idMap[$uid] = true;
            }
        }

        if ($note->hasId() && $note->getId() !== '') {
            $select = SelectBuilder::create()
                ->from('NoteUser')
                ->select(['userId'])
                ->where([
                    'noteId' => $note->getId(),
                    Attribute::DELETED => false,
                ])
                ->build();

            $sth = $this->entityManager->getQueryExecutor()->execute($select);

            while (is_array($row = $sth->fetch(PDO::FETCH_NUM))) {
                $uid = $row[0] ?? null;

                if (is_string($uid) && $uid !== '') {
                    $idMap[$uid] = true;
                }
            }
        }

        return array_map('strval', array_keys($idMap));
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

        if (!$this->isFieldAndLinkAllowed($user, Email::ENTITY_TYPE, 'attachments', Table::ACTION_READ)) {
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

        $isSuperAdmin = $user->isSuperAdmin() && $user->isEffectiveAdmin() && !$user->isPortal();

        if (
            !$isSuperAdmin &&
            (
                $this->hasMandatoryAccessControlFilter($relatedType, $user) ||
                $this->hasCustomAccessChecker($relatedType, $user)
            )
        ) {
            return false;
        }

        return $this->aclManager->tryCheck($user, $relatedType, Table::ACTION_READ) &&
            $this->aclManager->getLevel($user, $relatedType, Table::ACTION_READ) === Table::LEVEL_ALL;
    }

    private function hasMandatoryAccessControlFilter(string $entityType, User $user): bool
    {
        if ($this->metadata === null) {
            return true;
        }

        $allFilterKey = $user->isPortal() ? 'portalAll' : 'all';
        $resolverKey = $user->isPortal()
            ? 'portalAccessControlFilterResolverClassName'
            : 'accessControlFilterResolverClassName';

        return !empty($this->metadata->get(['selectDefs', $entityType, 'accessControlFilterClassNameMap', 'mandatory'])) ||
            !empty($this->metadata->get(['selectDefs', $entityType, 'accessControlFilterClassNameMap', $allFilterKey])) ||
            !empty($this->metadata->get(['selectDefs', $entityType, $resolverKey]));
    }

    private function hasCustomAccessChecker(string $entityType, User $user): bool
    {
        if ($this->metadata === null) {
            return true;
        }

        $checkerKey = $user->isPortal() ? 'portalAccessCheckerClassName' : 'accessCheckerClassName';

        return !empty($this->metadata->get(['aclDefs', $entityType, $checkerKey]));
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
