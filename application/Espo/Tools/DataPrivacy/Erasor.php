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
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FieldProcessing\EmailAddress\AccessChecker as EmailAddressAccessChecker;
use Espo\Core\FieldProcessing\File\Saver as FileSaver;
use Espo\Core\FieldProcessing\PhoneNumber\AccessChecker as PhoneNumberAccessChecker;
use Espo\Core\Name\Field;
use Espo\Core\Name\Link;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;

use Espo\Core\Di;
use Espo\Entities\Attachment;
use Espo\Entities\EmailAddress;
use Espo\Entities\PhoneNumber;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\Repository\RDBRepository;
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

    /**
     * @param string[] $fieldList
     * @throws BadRequest
     * @throws Forbidden
     * @throws NotFound
     */
    public function erase(string $entityType, string $id, array $fieldList): void
    {
        if ($this->acl->getPermissionLevel(Permission::DATA_PRIVACY) !== Table::LEVEL_YES) {
            throw new Forbidden();
        }

        if (
            $entityType === '' ||
            trim($entityType) !== $entityType ||
            $id === '' ||
            trim($id) !== $id ||
            $fieldList === [] ||
            !array_is_list($fieldList)
        ) {
            throw new BadRequest();
        }

        /** @var string[] $validatedFieldList */
        $validatedFieldList = [];

        foreach ($fieldList as $field) {
            if (!is_string($field) || $field === '' || trim($field) !== $field) {
                throw new BadRequest();
            }

            $validatedFieldList[] = $field;
        }

        $uniqueFieldList = array_values(array_unique($validatedFieldList, SORT_STRING));

        if (
            !$this->acl->tryCheck($entityType, Table::ACTION_READ) ||
            !$this->acl->tryCheck($entityType, Table::ACTION_EDIT)
        ) {
            throw new Forbidden("No read or edit access.");
        }

        if (
            !$this->metadata->get(['scopes', $entityType, 'entity']) ||
            !$this->entityManager->hasRepository($entityType) ||
            !$this->entityManager->getRepository($entityType) instanceof RDBRepository ||
            $this->metadata->get(['entityDefs', $entityType, 'skipRebuild'])
        ) {
            throw new Forbidden("Entity type '{$entityType}' is not supported.");
        }

        $entity = $this->entityManager->getEntityById($entityType, $id);

        if (!$entity) {
            throw new NotFound();
        }

        if (
            !$this->acl->tryCheck($entity, Table::ACTION_READ) ||
            !$this->acl->tryCheck($entity, Table::ACTION_EDIT)
        ) {
            throw new Forbidden("No read or edit access.");
        }

        if ($entity instanceof User) {
            $isEffectiveAdmin = $this->acl->checkAdmin();

            if (
                $entity->isSystem() ||
                ($entity->isSuperAdmin() && (!$isEffectiveAdmin || !$this->user->isSuperAdmin())) ||
                ($entity->isAdmin() && !$isEffectiveAdmin)
            ) {
                throw new Forbidden("Cannot erase protected user.");
            }
        }

        $entityDefs = $this->entityManager->getDefs()->tryGetEntity($entityType);
        $forbiddenReadFieldList = $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenEditFieldList = $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_EDIT);

        foreach ($uniqueFieldList as $field) {
            if (!$entityDefs || !$entityDefs->hasField($field)) {
                throw new BadRequest("Field '$field' does not exist.");
            }

            if (!$this->metadata->get(['entityDefs', $entityType, 'fields', $field, 'isPersonalData'])) {
                throw new Forbidden("Field '$field' is not personal data.");
            }

            if ($this->metadata->get(['entityDefs', $entityType, 'fields', $field, 'readOnly'])) {
                throw new Forbidden("Field '$field' is read-only.");
            }

            if (
                in_array($field, $forbiddenReadFieldList, true) ||
                in_array($field, $forbiddenEditFieldList, true)
            ) {
                throw new Forbidden("Field '$field' is forbidden to read or edit.");
            }
        }

        $service = $this->recordServiceContainer->get($entityType);

        $service->loadAdditionalFields($entity);

        $saveOptions = $this->user->hasId()
            ? [SaveOption::MODIFIED_BY_ID => $this->user->getId()]
            : [];

        $entitySaveOptions = [...$saveOptions, FileSaver::SAVE_OPTION_SKIP_REMOVE_PREVIOUS => true];

        /** @var list<array{string, string, bool}> $attachmentsToRemove */
        $attachmentsToRemove = [];
        $attempt = 0;

        $this->entityManager->getTransactionManager()->run(
            function () use (
                $entity,
                $entityType,
                $id,
                $service,
                $uniqueFieldList,
                $entityDefs,
                $saveOptions,
                $entitySaveOptions,
                &$attachmentsToRemove,
                &$attempt,
            ): void {
                $attachmentsToRemove = [];

                if ($attempt === 0) {
                    $txEntity = $entity;
                } else {
                    $txEntity = $this->entityManager->getEntityById($entityType, $id);

                    if (!$txEntity) {
                        throw new NotFound();
                    }

                    $service->loadAdditionalFields($txEntity);
                }

                $attempt++;
                $fieldUtil = $this->fieldUtil;

                foreach ($uniqueFieldList as $field) {
                    $type = $this->metadata->get(['entityDefs', $entityType, 'fields', $field, 'type']);

                    $attributeList = $fieldUtil->getActualAttributeList($entityType, $field);

                    if ($type === FieldType::EMAIL) {
                        /** @var Traversable<int, EmailAddress> $emailAddresses */
                        $emailAddresses = $this->entityManager
                            ->getRelation($txEntity, Link::EMAIL_ADDRESSES)
                            ->find();

                        foreach ($emailAddresses as $emailAddress) {
                            if (
                                $this->emailAddressAccessChecker->checkEdit($this->user, $emailAddress, $txEntity)
                            ) {
                                $emailAddress->set(Field::NAME, 'ERASED:' . $emailAddress->getId());
                                $emailAddress->setOptedOut(true);

                                $this->entityManager->saveEntity($emailAddress, $saveOptions);
                            }
                        }

                        $txEntity->clear($field);
                        $txEntity->clear($field . 'Data');

                        continue;
                    }

                    if ($type === FieldType::PHONE) {
                        /** @var Traversable<int, PhoneNumber> $phoneNumbers */
                        $phoneNumbers = $this->entityManager
                            ->getRelation($txEntity, Link::PHONE_NUMBERS)
                            ->find();

                        foreach ($phoneNumbers as $phoneNumber) {
                            if (
                                $this->phoneNumberAccessChecker->checkEdit($this->user, $phoneNumber, $txEntity)
                            ) {
                                $phoneNumber->set(Field::NAME, 'ERASED:' . $phoneNumber->getId());
                                $phoneNumber->setOptedOut(true);

                                $this->entityManager->saveEntity($phoneNumber, $saveOptions);
                            }
                        }

                        $txEntity->clear($field);
                        $txEntity->clear($field . 'Data');

                        continue;
                    }

                    if ($type === FieldType::FILE || $type === FieldType::IMAGE) {
                        $attachmentId = $txEntity->get($field . 'Id');

                        if (is_string($attachmentId) && $attachmentId !== '') {
                            $attachmentsToRemove[] = [$attachmentId, $field, false];
                        }
                    } else if ($type === FieldType::ATTACHMENT_MULTIPLE) {
                        if ($entityDefs->hasRelation($field)) {
                            $attachmentList = $this->entityManager
                                ->getRelation($txEntity, $field)
                                ->find();

                            foreach ($attachmentList as $attachment) {
                                if (
                                    $attachment instanceof Attachment &&
                                    $this->isAttachmentOwnedByEntity($attachment, $txEntity, $field, true)
                                ) {
                                    $attachmentsToRemove[] = [$attachment->getId(), $field, true];
                                }
                            }
                        }
                    }

                    foreach ($attributeList as $attribute) {
                        $txEntity->set($attribute, null);
                    }
                }

                $this->entityManager->saveEntity($txEntity, $entitySaveOptions);
            }
        );

        /** @var array<string, bool> $processedAttachmentIds */
        $processedAttachmentIds = [];

        foreach ($attachmentsToRemove as [$attachmentId, $field, $requireParent]) {
            if (isset($processedAttachmentIds[$attachmentId])) {
                continue;
            }

            $attachment = $this->entityManager->getEntityById(Attachment::ENTITY_TYPE, $attachmentId);

            if (!$attachment instanceof Attachment) {
                $processedAttachmentIds[$attachmentId] = true;

                continue;
            }

            if ($this->isAttachmentOwnedByEntity($attachment, $entity, $field, $requireParent)) {
                $processedAttachmentIds[$attachmentId] = true;

                $this->entityManager->removeEntity($attachment);
            }
        }
    }

    private function isAttachmentOwnedByEntity(
        Attachment $attachment,
        Entity $entity,
        string $field,
        bool $requireParent = false,
    ): bool {
        $role = $attachment->getRole();

        if ($role !== null && $role !== '' && $role !== Attachment::ROLE_ATTACHMENT) {
            return false;
        }

        $targetField = $attachment->getTargetField();

        if ($targetField !== null && $targetField !== '' && $targetField !== $field) {
            return false;
        }

        $entityType = $entity->getEntityType();
        $entityId = $entity->getId();

        $parentType = $attachment->getParentType();
        $parentId = $attachment->getParentId();
        $relatedType = $attachment->getRelatedType();
        $relatedId = $attachment->getRelatedId();

        $hasParent =
            ($parentType !== null && $parentType !== '') ||
            ($parentId !== null && $parentId !== '');
        $hasRelated =
            ($relatedType !== null && $relatedType !== '') ||
            ($relatedId !== null && $relatedId !== '');

        if (!$hasParent && !$hasRelated) {
            return false;
        }

        if ($requireParent && !$hasParent) {
            return false;
        }

        if ($hasParent && ($parentType !== $entityType || $parentId !== $entityId)) {
            return false;
        }

        if ($hasRelated && ($relatedType !== $entityType || $relatedId !== $entityId)) {
            return false;
        }

        return true;
    }
}
