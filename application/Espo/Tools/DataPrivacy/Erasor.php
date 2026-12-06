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

namespace Espo\Tools\DataPrivacy;

use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FieldProcessing\EmailAddress\AccessChecker as EmailAddressAccessChecker;
use Espo\Core\FieldProcessing\PhoneNumber\AccessChecker as PhoneNumberAccessChecker;
use Espo\Core\Name\Field;
use Espo\Core\Name\Link;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Utils\SystemUser;

use Espo\Core\Di;
use Espo\Entities\AppLogRecord;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\PhoneNumber;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Traversable;

class Erasor implements

    Di\AclAware,
    Di\AclManagerAware,
    Di\MetadataAware,
    Di\ServiceFactoryAware,
    Di\EntityManagerAware,
    Di\FieldUtilAware,
    Di\UserAware
{
    use Di\AclSetter;
    use Di\AclManagerSetter;
    use Di\MetadataSetter;
    use Di\ServiceFactorySetter;
    use Di\EntityManagerSetter;
    use Di\FieldUtilSetter;
    use Di\UserSetter;

    public function __construct(
        private RecordServiceContainer $recordServiceContainer,
        private EmailAddressAccessChecker $emailAddressAccessChecker,
        private PhoneNumberAccessChecker $phoneNumberAccessChecker,
    ) {}

    /** @var string[] */
    private const array ATTACHMENT_LOCK_COLUMN_LIST = [
        Attribute::ID,
        'name',
        'type',
        'size',
        'parentType',
        'parentId',
        'relatedType',
        'relatedId',
        'sourceId',
        'field',
        'isBeingUploaded',
        'role',
        'storage',
        'storageFilePath',
        'global',
        'createdById',
        'createdAt',
        'modifiedAt',
        Attribute::DELETED,
    ];

    /** @var string[] */
    private const array EMAIL_IMMUTABLE_ALLOWED_FIELD_LIST = [
        Field::PARENT,
        Field::TEAMS,
        Field::ASSIGNED_USER,
    ];

    /**
     * @param string[] $fieldList
     * @throws Forbidden
     * @throws NotFound
     */
    public function erase(string $entityType, string $id, array $fieldList): void
    {
        if ($this->acl->getPermissionLevel(Permission::DATA_PRIVACY) === Table::LEVEL_NO) {
            throw new Forbidden();
        }

        if (
            in_array(
                $entityType,
                [
                    \Espo\Entities\Integration::ENTITY_TYPE,
                    \Espo\Entities\ExternalAccount::ENTITY_TYPE,
                    Attachment::ENTITY_TYPE,
                    AppLogRecord::ENTITY_TYPE,
                ],
                true
            ) ||
            $this->metadata->get(['entityAcl', $entityType, 'systemWriteForbidden'])
        ) {
            throw new Forbidden("Cannot erase '$entityType' entity.");
        }

        [
            'entityFieldDefs' => $entityFieldDefs,
            'forbiddenAttributeMap' => $forbiddenAttributeMap,
            'readOnlyAfterCreateAttributeMap' => $readOnlyAfterCreateAttributeMap,
            'forbiddenLinkAttributeMap' => $forbiddenLinkAttributeMap,
        ] = $this->buildEditRestrictionMaps($entityType);

        foreach ($fieldList as $field) {
            if (!is_string($field) || $field === '') {
                throw new Forbidden("Invalid field name.");
            }

            if (!array_key_exists($field, $entityFieldDefs)) {
                throw new Forbidden("Invalid field '$field'.");
            }

            if ($this->isFieldInAttributeMap($entityType, $field, $forbiddenAttributeMap)) {
                throw new Forbidden("Field '$field' is forbidden to edit.");
            }

            if ($this->isFieldInAttributeMap($entityType, $field, $readOnlyAfterCreateAttributeMap)) {
                throw new Forbidden("Field '$field' is read-only after create.");
            }

            $deniedLink = $this->findDeniedLinkForField($entityType, $field, $forbiddenLinkAttributeMap);

            if ($deniedLink !== null) {
                throw new Forbidden("Link '$deniedLink' is forbidden to edit.");
            }
        }

        $service = $this->recordServiceContainer->get($entityType);

        if ($entityType === Email::ENTITY_TYPE) {
            $this->entityManager->getTransactionManager()->run(
                function () use (
                    $entityType,
                    $id,
                    $fieldList,
                    $service,
                    $forbiddenAttributeMap,
                    $readOnlyAfterCreateAttributeMap,
                    $forbiddenLinkAttributeMap,
                ): void {
                    $lockedEmail = $this->lockEmailForErase($id);

                    $entity = $this->loadAndCheckEntity($entityType, $id);

                    $this->assertLockedEmailErasable($lockedEmail, $fieldList);

                    $this->eraseEntity(
                        $entity,
                        $entityType,
                        $fieldList,
                        $service,
                        $forbiddenAttributeMap,
                        $readOnlyAfterCreateAttributeMap,
                        $forbiddenLinkAttributeMap,
                    );
                }
            );

            return;
        }

        $this->entityManager->getTransactionManager()->run(
            function () use (
                $entityType,
                $id,
                $fieldList,
                $service,
                $forbiddenAttributeMap,
                $readOnlyAfterCreateAttributeMap,
                $forbiddenLinkAttributeMap,
            ): void {
                $this->lockEntityForErase($entityType, $id);

                $entity = $this->loadAndCheckEntity($entityType, $id);

                $this->eraseEntity(
                    $entity,
                    $entityType,
                    $fieldList,
                    $service,
                    $forbiddenAttributeMap,
                    $readOnlyAfterCreateAttributeMap,
                    $forbiddenLinkAttributeMap,
                );
            }
        );
    }

    /**
     * @throws NotFound
     */
    private function lockEntityForErase(string $entityType, string $id): void
    {
        $locked = $this->entityManager
            ->getRDBRepository($entityType)
            ->select([Attribute::ID])
            ->forUpdate()
            ->where([
                Attribute::ID => $id,
                Attribute::DELETED => false,
            ])
            ->findOne();

        if (!$locked || $locked->getId() !== $id) {
            throw new NotFound();
        }
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function loadAndCheckEntity(string $entityType, string $id): Entity
    {
        $entity = $this->entityManager->getEntityById($entityType, $id);

        if (!$entity || $entity->isNew() || $entity->getId() !== $id) {
            throw new NotFound();
        }

        if (!$this->acl->check($entity, Table::ACTION_EDIT)) {
            throw new Forbidden("No edit access.");
        }

        return $entity;
    }

    /**
     * @throws NotFound
     */
    private function lockEmailForErase(string $id): Email
    {
        $lockedEmail = $this->entityManager
            ->getRDBRepositoryByClass(Email::class)
            ->select([
                Attribute::ID,
                'status',
                'createdById',
            ])
            ->forUpdate()
            ->where([
                Attribute::ID => $id,
                Attribute::DELETED => false,
            ])
            ->findOne();

        if (!$lockedEmail || $lockedEmail->getId() !== $id) {
            throw new NotFound();
        }

        return $lockedEmail;
    }

    /**
     * @param string[] $fieldList
     * @throws Forbidden
     */
    private function assertLockedEmailErasable(Email $lockedEmail, array $fieldList): void
    {
        $persistedStatus = $lockedEmail->getStatus();

        if ($persistedStatus === Email::STATUS_SENDING) {
            throw new Forbidden("Cannot erase an email while sending.");
        }

        $isAdminOrSystem = $this->acl->checkAdmin() || $this->user->isSystem();

        if ($isAdminOrSystem) {
            return;
        }

        $isImmutable =
            $persistedStatus === Email::STATUS_SENT ||
            (
                $persistedStatus === Email::STATUS_ARCHIVED &&
                !$this->isEmailManuallyArchived($lockedEmail, $persistedStatus)
            );

        if (!$isImmutable) {
            return;
        }

        foreach ($fieldList as $field) {
            if (!in_array($field, self::EMAIL_IMMUTABLE_ALLOWED_FIELD_LIST, true)) {
                throw new Forbidden("Cannot erase field '$field' of a non-editable email.");
            }
        }
    }

    private function isEmailManuallyArchived(Email $email, ?string $status): bool
    {
        if ($status !== Email::STATUS_ARCHIVED) {
            return false;
        }

        $userId = $email->getCreatedBy()?->getId();

        if (!$userId) {
            return false;
        }

        $user = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->getById($userId);

        if (!$user) {
            return true;
        }

        return $user->getUserName() !== SystemUser::NAME;
    }

    /**
     * @param string[] $fieldList
     * @param \Espo\Core\Record\Service<Entity> $service
     * @param array<string, true> $forbiddenAttributeMap
     * @param array<string, true> $readOnlyAfterCreateAttributeMap
     * @param array<string, string> $forbiddenLinkAttributeMap
     * @throws Forbidden
     */
    private function eraseEntity(
        Entity $entity,
        string $entityType,
        array $fieldList,
        \Espo\Core\Record\Service $service,
        array $forbiddenAttributeMap,
        array $readOnlyAfterCreateAttributeMap,
        array $forbiddenLinkAttributeMap,
    ): void {
        $service->loadAdditionalFields($entity);

        $fieldUtil = $this->fieldUtil;
        $isAdminOrSystem = $this->acl->checkAdmin() || $this->user->isSystem();

        foreach ($fieldList as $field) {
            $type = $this->metadata->get(['entityDefs', $entityType, 'fields', $field, 'type']);

            $attributeList = $fieldUtil->getActualAttributeList($entityType, $field);

            if ($type === FieldType::EMAIL) {
                /** @var Traversable<int, EmailAddress> $emailAddresses */
                $emailAddresses = $this->entityManager
                    ->getRelation($entity, Link::EMAIL_ADDRESSES)
                    ->find();

                foreach ($emailAddresses as $emailAddress) {
                    if (
                        $this->emailAddressAccessChecker->checkEdit($this->user, $emailAddress, $entity)
                    ) {
                        $emailAddress->set(Field::NAME, 'ERASED:' . $emailAddress->getId());
                        $emailAddress->setOptedOut(true);

                        $this->entityManager->saveEntity($emailAddress);
                    }
                }

                $entity->clear($field);
                $entity->clear($field . 'Data');

                continue;
            }

            if ($type === FieldType::PHONE) {
                /** @var Traversable<int, PhoneNumber> $phoneNumbers */
                $phoneNumbers = $this->entityManager
                    ->getRelation($entity, Link::PHONE_NUMBERS)
                    ->find();

                foreach ($phoneNumbers as $phoneNumber) {
                    if (
                        $this->phoneNumberAccessChecker->checkEdit($this->user, $phoneNumber, $entity)
                    ) {
                        $phoneNumber->set(Field::NAME, 'ERASED:' . $phoneNumber->getId());
                        $phoneNumber->setOptedOut(true);

                        $this->entityManager->saveEntity($phoneNumber);
                    }
                }

                $entity->clear($field);
                $entity->clear($field . 'Data');

                continue;
            }

            if ($type === FieldType::LINK_MULTIPLE) {
                $primaryLink = $this->metadata->get(['entityDefs', $entityType, 'fields', $field, 'primaryLink']);

                if (!is_string($primaryLink) || $primaryLink === '') {
                    $primaryLink = ($entityType === 'Contact' && $field === 'accounts') ? 'account' : null;
                }

                if ($primaryLink !== null) {
                    $primaryIsForbidden =
                        $this->isFieldInAttributeMap($entityType, $primaryLink, $forbiddenAttributeMap) ||
                        $this->isFieldInAttributeMap($entityType, $primaryLink, $readOnlyAfterCreateAttributeMap) ||
                        $this->findDeniedLinkForField($entityType, $primaryLink, $forbiddenLinkAttributeMap) !== null ||
                        !$this->acl->checkLink($entityType, $primaryLink, Table::ACTION_EDIT);
                    $currentPrimaryId = $entity->get($primaryLink . 'Id');
                    $hasPrimaryValue = $currentPrimaryId !== null && $currentPrimaryId !== '';

                    if ($hasPrimaryValue && $primaryIsForbidden) {
                        throw new Forbidden("Field '$primaryLink' is forbidden to edit.");
                    }

                    if (!$primaryIsForbidden) {
                        if ($entity->hasAttribute($primaryLink . 'Id')) {
                            $entity->set($primaryLink . 'Id', null);
                        }

                        if ($entity->hasAttribute($primaryLink . 'Name')) {
                            $entity->set($primaryLink . 'Name', null);
                        }
                    }
                }

                if ($entity->hasAttribute($field . 'Ids')) {
                    $entity->set($field . 'Ids', []);
                }

                if ($entity->hasAttribute($field . 'Columns')) {
                    $entity->clear($field . 'Columns');
                }

                if ($entity->hasAttribute($field . 'Names')) {
                    $entity->set($field . 'Names', (object) []);
                }

                continue;
            }

            if ($type === FieldType::FILE || $type === FieldType::IMAGE) {
                $attachmentId = $entity->get($field . 'Id');

                if (is_string($attachmentId) && $attachmentId !== '') {
                    $attachment = $this->lockSingleAttachmentForErase($attachmentId);

                    if ($attachment instanceof Attachment) {
                        $this->assertFileAttachmentBelongsToEntity($attachment, $entity, $field);

                        if ($attachment->isBeingUploaded()) {
                            throw new Forbidden("Attachment is still being uploaded.");
                        }

                        $this->entityManager->removeEntity($attachment);
                    }
                }
            } else if ($type === FieldType::ATTACHMENT_MULTIPLE) {
                if ($entityType === Email::ENTITY_TYPE && $field === 'attachments') {
                    // Explicit direct-column SELECT prevents LEFT JOIN user X-lock amplification.
                    $lockedAttachments = $this->entityManager
                        ->getRDBRepositoryByClass(Attachment::class)
                        ->select(self::ATTACHMENT_LOCK_COLUMN_LIST)
                        ->forUpdate()
                        ->where([
                            Attribute::DELETED => false,
                            'parentType' => Email::ENTITY_TYPE,
                            'parentId' => $entity->getId(),
                            'OR' => [
                                ['field' => null],
                                ['field' => 'attachments'],
                            ],
                        ])
                        ->order(Attribute::ID, 'ASC')
                        ->find();

                    /** @var list<Attachment> $toRemove */
                    $toRemove = [];

                    foreach ($lockedAttachments as $attachment) {
                        $this->assertAttachmentMultipleAllowed($attachment, $entityType, $field, $isAdminOrSystem);
                        $toRemove[] = $attachment;
                    }

                    foreach ($toRemove as $attachment) {
                        $this->entityManager->removeEntity($attachment);
                    }
                } else if ($entity->hasRelation($field)) {
                    $lockedAttachments = $this->lockRelatedAttachmentsForErase($entity, $field);

                    foreach ($lockedAttachments as $attachment) {
                        $this->assertAttachmentMultipleAllowed($attachment, $entityType, $field, $isAdminOrSystem);
                    }

                    foreach ($lockedAttachments as $attachment) {
                        $this->entityManager->removeEntity($attachment);
                    }
                }
            }

            foreach ($attributeList as $attribute) {
                if (
                    in_array($entity->getAttributeType($attribute), [$entity::VARCHAR, $entity::TEXT]) &&
                    $entity->get($attribute)
                ) {
                    $entity->set($attribute, null);
                } else {
                    $entity->set($attribute, null);
                }
            }
        }

        $saveOptions = [];

        if ($entityType === Email::ENTITY_TYPE && !$this->user->isSystem()) {
            $saveOptions[SaveOption::MODIFIED_BY_ID] = $this->user->getId();
        }

        $this->entityManager->saveEntity($entity, $saveOptions);
    }

    private function lockSingleAttachmentForErase(string $attachmentId): ?Attachment
    {
        $attachment = $this->entityManager
            ->getRDBRepositoryByClass(Attachment::class)
            ->select(self::ATTACHMENT_LOCK_COLUMN_LIST)
            ->forUpdate()
            ->where([
                Attribute::ID => $attachmentId,
                Attribute::DELETED => false,
            ])
            ->findOne();

        if (!$attachment || $attachment->getId() !== $attachmentId) {
            return null;
        }

        return $attachment;
    }

    /**
     * @throws Forbidden
     */
    private function assertFileAttachmentBelongsToEntity(Attachment $attachment, Entity $entity, string $field): void
    {
        $entityType = $entity->getEntityType();
        $entityId = $entity->getId();

        $relatedType = $attachment->get('relatedType');
        $relatedId = $attachment->get('relatedId');
        $parentType = $attachment->get('parentType');
        $parentId = $attachment->get('parentId');

        $hasRelatedBinding = $relatedType === $entityType && $relatedId === $entityId;
        $hasParentBinding = $parentType === $entityType && $parentId === $entityId;

        if ($relatedType !== null && $relatedType !== '' && $relatedType !== $entityType) {
            throw new Forbidden("Attachment is not linked to the target entity.");
        }

        if ($relatedId !== null && $relatedId !== '' && !$hasRelatedBinding) {
            throw new Forbidden("Attachment is not linked to the target entity.");
        }

        if ($parentType !== null && $parentType !== '' && $parentType !== $entityType) {
            throw new Forbidden("Attachment is not linked to the target entity.");
        }

        if ($parentId !== null && $parentId !== '' && !$hasParentBinding) {
            throw new Forbidden("Attachment is not linked to the target entity.");
        }

        if (!$hasRelatedBinding && !$hasParentBinding) {
            throw new Forbidden("Attachment is not linked to the target entity.");
        }

        $attField = $attachment->get('field');

        if (is_string($attField) && $attField !== '' && $attField !== $field) {
            throw new Forbidden("Attachment field does not match.");
        }
    }

    /**
     * @return Attachment[]
     */
    private function lockRelatedAttachmentsForErase(Entity $entity, string $field): array
    {
        $entityType = $entity->getEntityType();

        $where = [
            Attribute::DELETED => false,
            'parentType' => $entityType,
            'parentId' => $entity->getId(),
        ];

        $relationDefs = $this->entityManager
            ->getDefs()
            ->getEntity($entityType)
            ->tryGetRelation($field);

        $conditions = $relationDefs?->getParam('conditions');

        if (is_array($conditions) && $conditions !== []) {
            $where = array_merge($where, $conditions);
        } else if ($field === 'attachments') {
            $where['OR'] = [
                ['field' => null],
                ['field' => $field],
            ];
        } else {
            $where['field'] = $field;
        }

        $collection = $this->entityManager
            ->getRDBRepositoryByClass(Attachment::class)
            ->select(self::ATTACHMENT_LOCK_COLUMN_LIST)
            ->forUpdate()
            ->where($where)
            ->order(Attribute::ID, 'ASC')
            ->find();

        $list = [];

        foreach ($collection as $attachment) {
            $list[] = $attachment;
        }

        return $list;
    }

    /**
     * @throws Forbidden
     */
    private function assertAttachmentMultipleAllowed(
        Attachment $attachment,
        string $entityType,
        string $field,
        bool $isAdminOrSystem,
    ): void {
        if ($attachment->isBeingUploaded()) {
            throw new Forbidden("Attachment is still being uploaded.");
        }

        $attRole = $attachment->getRole();

        if ($attRole === Attachment::ROLE_INLINE_ATTACHMENT && !$isAdminOrSystem) {
            throw new Forbidden("Cannot erase a bound inline attachment.");
        }

        if (
            $attRole !== null &&
            $attRole !== '' &&
            $attRole !== Attachment::ROLE_ATTACHMENT &&
            (!$isAdminOrSystem || $attRole !== Attachment::ROLE_INLINE_ATTACHMENT)
        ) {
            throw new Forbidden("Attachment role is not allowed for {$entityType}.{$field}.");
        }
    }

    /**
     * @return array{
     *     entityFieldDefs: array<string, mixed>,
     *     forbiddenAttributeMap: array<string, true>,
     *     readOnlyAfterCreateAttributeMap: array<string, true>,
     *     forbiddenLinkAttributeMap: array<string, string>,
     * }
     */
    private function buildEditRestrictionMaps(string $entityType): array
    {
        $rawEntityFieldDefs = $this->metadata->get(['entityDefs', $entityType, 'fields']);
        /** @var array<string, mixed> $entityFieldDefs */
        $entityFieldDefs = is_array($rawEntityFieldDefs) ? $rawEntityFieldDefs : [];

        $forbiddenFieldList = $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_EDIT);
        $forbiddenAttributeList = $this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_EDIT);

        $forbiddenAttributeMap = [];

        foreach ($forbiddenAttributeList as $forbiddenAttribute) {
            $forbiddenAttributeMap[$forbiddenAttribute] = true;
        }

        foreach ($forbiddenFieldList as $forbiddenField) {
            $forbiddenAttributeMap[$forbiddenField] = true;

            foreach ($this->fieldUtil->getAttributeList($entityType, $forbiddenField) as $forbiddenAttribute) {
                $forbiddenAttributeMap[$forbiddenAttribute] = true;
            }
        }

        $readOnlyAfterCreateAttributeMap = [];
        $forbiddenLinkAttributeMap = [];
        $checkedLinks = [];

        foreach ($entityFieldDefs as $definedField => $fieldDef) {
            if (!is_array($fieldDef)) {
                continue;
            }

            if (!empty($fieldDef['readOnlyAfterCreate'])) {
                $readOnlyAfterCreateAttributeMap[$definedField] = true;

                foreach ($this->fieldUtil->getAttributeList($entityType, $definedField) as $roAttribute) {
                    $readOnlyAfterCreateAttributeMap[$roAttribute] = true;
                }
            }

            $link = $this->resolveFieldLink($definedField, $fieldDef['type'] ?? null);

            if ($link === null) {
                continue;
            }

            if (!array_key_exists($link, $checkedLinks)) {
                $checkedLinks[$link] = $this->acl->checkLink($entityType, $link, Table::ACTION_EDIT);
            }

            if ($checkedLinks[$link]) {
                continue;
            }

            $forbiddenLinkAttributeMap[$definedField] = $link;

            foreach ($this->fieldUtil->getAttributeList($entityType, $definedField) as $linkAttribute) {
                $forbiddenLinkAttributeMap[$linkAttribute] = $link;
            }
        }

        return [
            'entityFieldDefs' => $entityFieldDefs,
            'forbiddenAttributeMap' => $forbiddenAttributeMap,
            'readOnlyAfterCreateAttributeMap' => $readOnlyAfterCreateAttributeMap,
            'forbiddenLinkAttributeMap' => $forbiddenLinkAttributeMap,
        ];
    }

    private function resolveFieldLink(string $field, mixed $fieldType): ?string
    {
        return match (true) {
            in_array(
                $fieldType,
                [
                    FieldType::LINK,
                    FieldType::LINK_ONE,
                    FieldType::LINK_MULTIPLE,
                    FieldType::LINK_PARENT,
                    FieldType::FILE,
                    FieldType::IMAGE,
                    FieldType::ATTACHMENT_MULTIPLE,
                ],
                true
            ) => $field,
            $fieldType === FieldType::EMAIL => Link::EMAIL_ADDRESSES,
            $fieldType === FieldType::PHONE => Link::PHONE_NUMBERS,
            default => null,
        };
    }

    /**
     * @param array<string, true> $attributeMap
     */
    private function isFieldInAttributeMap(string $entityType, string $field, array $attributeMap): bool
    {
        if (isset($attributeMap[$field])) {
            return true;
        }

        foreach ($this->fieldUtil->getAttributeList($entityType, $field) as $attribute) {
            if (isset($attributeMap[$attribute])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $forbiddenLinkAttributeMap
     */
    private function findDeniedLinkForField(
        string $entityType,
        string $field,
        array $forbiddenLinkAttributeMap,
    ): ?string {
        if (isset($forbiddenLinkAttributeMap[$field])) {
            return $forbiddenLinkAttributeMap[$field];
        }

        foreach ($this->fieldUtil->getAttributeList($entityType, $field) as $attribute) {
            if (isset($forbiddenLinkAttributeMap[$attribute])) {
                return $forbiddenLinkAttributeMap[$attribute];
            }
        }

        return null;
    }
}
