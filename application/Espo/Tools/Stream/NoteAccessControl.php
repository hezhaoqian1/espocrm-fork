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

namespace Espo\Tools\Stream;

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Di;
use Espo\Core\Name\Field;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use stdClass;

class NoteAccessControl implements Di\EntityManagerAware, Di\ConfigAware
{
    use Di\EntityManagerSetter;

    private ?Config $config = null;

    public function __construct(
        private UserAclManagerProvider $userAclManagerProvider,
        private Metadata $metadata,
    ) {}

    public function setConfig(Config $config): void
    {
        $this->config = $config;
    }

    public function apply(Note $note, User $user): void
    {
        $this->scrubNoteUserActor($note, $user, 'createdBy', true);
        $this->scrubNoteUserActor($note, $user, 'modifiedBy', false);
        $this->scrubLinkNameField($note, $user, Field::PARENT);
        $this->scrubLinkNameField($note, $user, Note::FIELD_RELATED);

        $type = $note->getType();
        $parentType = $note->getParentType();

        if ($type === Note::TYPE_UPDATE && $parentType) {
            $data = $note->getData();

            $fields = $data->fields ?? [];

            $data->attributes = $data->attributes ?? (object) [];
            $data->attributes->was = $data->attributes->was ?? (object) [];
            $data->attributes->became = $data->attributes->became ?? (object) [];

            $aclManager = $this->tryGetAclManager($user);

            if (!$aclManager) {
                $data->fields = [];
                $data->attributes->was = (object) [];
                $data->attributes->became = (object) [];
                unset($data->value);
                $note->setData($data);
            } else {
                $forbiddenFieldList = $aclManager->getScopeForbiddenFieldList($user, $parentType);
                $forbiddenAttributeList = $aclManager->getScopeForbiddenAttributeList($user, $parentType);

                $data->fields = array_values(array_diff($fields, $forbiddenFieldList));

                foreach ($forbiddenAttributeList as $attribute) {
                    unset($data->attributes->was->$attribute);
                    unset($data->attributes->became->$attribute);
                }

                $statusField = $this->metadata->get("scopes.{$parentType}.statusField");

                if (
                    $statusField &&
                    !$aclManager->checkField($user, $parentType, $statusField)
                ) {
                    unset($data->value);
                }

                $note->setData($data);
            }
        } elseif ($type === Note::TYPE_CREATE && $parentType) {
            $data = $note->getData();
            $aclManager = $this->tryGetAclManager($user);

            if (!$aclManager) {
                $data->statusValue = null;
                $data->statusStyle = null;
                unset(
                    $data->{Note::DATA_ATTR_ASSIGNED_USER_ID},
                    $data->{Note::DATA_ATTR_ASSIGNED_USER_NAME},
                    $data->{Note::DATA_ATTR_ASSIGNED_USERS},
                    $data->{Note::DATA_ATTR_ADDED_ASSIGNED_USERS},
                    $data->{Note::DATA_ATTR_REMOVED_ASSIGNED_USERS}
                );
                $note->setData($data);
            } else {
                $forbiddenFieldList = $aclManager->getScopeForbiddenFieldList($user, $parentType);
                $forbiddenAttributeList = $aclManager->getScopeForbiddenAttributeList($user, $parentType);
                $forbiddenLinkList = $aclManager->getScopeForbiddenLinkList($user, $parentType);

                $rawStatusField = $data->statusField ?? null;
                $field = (is_string($rawStatusField) && $rawStatusField !== '')
                    ? $rawStatusField
                    : $this->metadata->get("scopes.{$parentType}.statusField");

                if (
                    is_string($field) &&
                    $field !== '' &&
                    (
                        in_array($field, $forbiddenFieldList, true) ||
                        !$aclManager->checkField($user, $parentType, $field, Table::ACTION_READ)
                    )
                ) {
                    $data->statusValue = null;
                    $data->statusStyle = null; // Legacy.
                }

                $this->scrubAssignmentFields($aclManager, $user, $parentType, $forbiddenFieldList, $forbiddenAttributeList, $forbiddenLinkList, $data);

                $note->setData($data);
            }
        } elseif ($type === Note::TYPE_ASSIGN && $parentType) {
            $data = $note->getData();
            $aclManager = $this->tryGetAclManager($user);

            if (!$aclManager) {
                unset(
                    $data->{Note::DATA_ATTR_ASSIGNED_USER_ID},
                    $data->{Note::DATA_ATTR_ASSIGNED_USER_NAME},
                    $data->{Note::DATA_ATTR_ASSIGNED_USERS},
                    $data->{Note::DATA_ATTR_ADDED_ASSIGNED_USERS},
                    $data->{Note::DATA_ATTR_REMOVED_ASSIGNED_USERS}
                );
                $note->setData($data);
            } else {
                $forbiddenFieldList = $aclManager->getScopeForbiddenFieldList($user, $parentType);
                $forbiddenAttributeList = $aclManager->getScopeForbiddenAttributeList($user, $parentType);
                $forbiddenLinkList = $aclManager->getScopeForbiddenLinkList($user, $parentType);

                $this->scrubAssignmentFields($aclManager, $user, $parentType, $forbiddenFieldList, $forbiddenAttributeList, $forbiddenLinkList, $data);

                $note->setData($data);
            }
        } elseif ($type === Note::TYPE_STATUS && $parentType) {
            $data = $note->getData();
            $aclManager = $this->tryGetAclManager($user);

            if (!$aclManager) {
                unset($data->value, $data->style);
                $note->setData($data);
            } else {
                $forbiddenFieldList = $aclManager->getScopeForbiddenFieldList($user, $parentType);

                $rawField = $data->field ?? null;
                $statusField = (is_string($rawField) && $rawField !== '')
                    ? $rawField
                    : $this->metadata->get("scopes.{$parentType}.statusField");

                if (
                    is_string($statusField) &&
                    $statusField !== '' &&
                    (
                        in_array($statusField, $forbiddenFieldList, true) ||
                        !$aclManager->checkField($user, $parentType, $statusField, Table::ACTION_READ)
                    )
                ) {
                    unset($data->value, $data->style);
                }

                $note->setData($data);
            }
        }

        $dataEmailId = $note->getData()->emailId ?? null;
        $hasDataEmailId = is_string($dataEmailId) && $dataEmailId !== '';

        if (
            $type === Note::TYPE_EMAIL_RECEIVED ||
            $type === Note::TYPE_EMAIL_SENT ||
            $note->getRelatedType() === Email::ENTITY_TYPE ||
            $hasDataEmailId
        ) {
            $this->applyEmailNote($note, $user);
        }
    }

    /**
     * @param string[] $forbiddenFieldList
     * @param string[] $forbiddenAttributeList
     * @param string[] $forbiddenLinkList
     */
    private function scrubAssignmentFields(
        AclManager $aclManager,
        User $user,
        string $parentType,
        array $forbiddenFieldList,
        array $forbiddenAttributeList,
        array $forbiddenLinkList,
        stdClass $data,
    ): void {
        $assignedUserForbidden =
            !$aclManager->checkField($user, $parentType, Field::ASSIGNED_USER, Table::ACTION_READ) ||
            in_array(Field::ASSIGNED_USER, $forbiddenFieldList, true) ||
            in_array(Field::ASSIGNED_USER . 'Id', $forbiddenAttributeList, true) ||
            in_array(Field::ASSIGNED_USER . 'Name', $forbiddenAttributeList, true) ||
            in_array(Field::ASSIGNED_USER, $forbiddenLinkList, true);

        if ($assignedUserForbidden) {
            unset($data->{Note::DATA_ATTR_ASSIGNED_USER_ID}, $data->{Note::DATA_ATTR_ASSIGNED_USER_NAME});
        }

        $assignedUsersForbidden =
            !$aclManager->checkField($user, $parentType, 'assignedUsers', Table::ACTION_READ) ||
            in_array('assignedUsers', $forbiddenFieldList, true) ||
            in_array('assignedUsersIds', $forbiddenAttributeList, true) ||
            in_array('assignedUsers', $forbiddenLinkList, true);

        if ($assignedUsersForbidden) {
            unset(
                $data->{Note::DATA_ATTR_ASSIGNED_USERS},
                $data->{Note::DATA_ATTR_ADDED_ASSIGNED_USERS},
                $data->{Note::DATA_ATTR_REMOVED_ASSIGNED_USERS}
            );
        }
    }

    private function applyEmailNote(Note $note, User $user): void
    {
        $aclManager = $this->tryGetAclManager($user);

        if (!$aclManager) {
            $data = $note->getData();
            unset(
                $data->emailId,
                $data->emailName,
                $data->attachmentsIds,
                $data->hasAttachment,
                $data->{Note::DATA_ATTR_FROM_STRING},
                $data->{Note::DATA_ATTR_PERSON_TYPE},
                $data->{Note::DATA_ATTR_PERSON_ID},
                $data->{Note::DATA_ATTR_PERSON_NAME}
            );
            $note->setData($data);
            $note->clear('post');
            $note->clear('attachmentsIds');
            $note->clear('attachmentsNames');
            $note->clear('attachmentsTypes');

            if ($note->getRelatedType() === Email::ENTITY_TYPE) {
                $note->clear('relatedId');
                $note->clear('relatedName');
            }

            $note->clear('createdById');
            $note->clear('createdByName');
            $note->clear('createdByGender');

            return;
        }

        $emailForbiddenFields = $aclManager->getScopeForbiddenFieldList($user, Email::ENTITY_TYPE);
        $emailForbiddenAttrs = $aclManager->getScopeForbiddenAttributeList($user, Email::ENTITY_TYPE);
        $emailForbiddenLinks = $aclManager->getScopeForbiddenLinkList($user, Email::ENTITY_TYPE);

        $data = $note->getData();
        $dataModified = false;

        $canReadEmail = $this->canReadEmailEntity($aclManager, $user, $note, $data);

        if (!$canReadEmail) {
            if (property_exists($data, 'emailId')) {
                unset($data->emailId);
                $dataModified = true;
            }

            if ($note->getRelatedType() === Email::ENTITY_TYPE) {
                $note->clear('relatedId');
            }
        }

        $canReadSubject =
            $canReadEmail &&
            $aclManager->checkField($user, Email::ENTITY_TYPE, Field::NAME, Table::ACTION_READ) &&
            $aclManager->checkField($user, Email::ENTITY_TYPE, 'subject', Table::ACTION_READ) &&
            !in_array(Field::NAME, $emailForbiddenFields, true) &&
            !in_array('subject', $emailForbiddenFields, true) &&
            !in_array(Field::NAME, $emailForbiddenAttrs, true) &&
            !in_array('subject', $emailForbiddenAttrs, true);

        if (!$canReadSubject) {
            if (property_exists($data, 'emailName')) {
                unset($data->emailName);
                $dataModified = true;
            }

            if ($note->getRelatedType() === Email::ENTITY_TYPE) {
                $note->clear('relatedName');
            }
        }

        $canReadBody =
            $canReadEmail &&
            $aclManager->checkField($user, Email::ENTITY_TYPE, 'body', Table::ACTION_READ) &&
            $aclManager->checkField($user, Email::ENTITY_TYPE, 'bodyPlain', Table::ACTION_READ) &&
            !in_array('body', $emailForbiddenFields, true) &&
            !in_array('bodyPlain', $emailForbiddenFields, true) &&
            !in_array('body', $emailForbiddenAttrs, true) &&
            !in_array('bodyPlain', $emailForbiddenAttrs, true);

        if (!$canReadBody) {
            $note->clear('post');
        }

        $canReadAttachments =
            $canReadEmail &&
            $aclManager->checkField($user, Email::ENTITY_TYPE, 'attachments', Table::ACTION_READ) &&
            !in_array('attachments', $emailForbiddenFields, true) &&
            !in_array('attachments', $emailForbiddenLinks, true) &&
            !in_array('attachmentsIds', $emailForbiddenAttrs, true) &&
            !in_array('attachmentsNames', $emailForbiddenAttrs, true) &&
            !in_array('attachmentsTypes', $emailForbiddenAttrs, true);

        if (!$canReadAttachments) {
            if (property_exists($data, 'attachmentsIds')) {
                unset($data->attachmentsIds);
                $dataModified = true;
            }

            if (property_exists($data, 'hasAttachment')) {
                unset($data->hasAttachment);
                $dataModified = true;
            }

            $note->clear('attachmentsIds');
            $note->clear('attachmentsNames');
            $note->clear('attachmentsTypes');
        }

        $canReadFrom = $canReadEmail && $this->canReadEmailFrom(
            $aclManager,
            $user,
            $emailForbiddenFields,
            $emailForbiddenAttrs,
            $emailForbiddenLinks
        );

        $hadFromString = property_exists($data, Note::DATA_ATTR_FROM_STRING);

        if (!$canReadFrom && $hadFromString) {
            unset($data->{Note::DATA_ATTR_FROM_STRING});
            $dataModified = true;
        }

        $hasPersonAttrs =
            property_exists($data, Note::DATA_ATTR_PERSON_TYPE) ||
            property_exists($data, Note::DATA_ATTR_PERSON_ID) ||
            property_exists($data, Note::DATA_ATTR_PERSON_NAME);

        $senderScrubbed = !$canReadFrom;

        if ($hasPersonAttrs) {
            $personType = $data->{Note::DATA_ATTR_PERSON_TYPE} ?? null;
            $personId = $data->{Note::DATA_ATTR_PERSON_ID} ?? null;

            $canReadPerson =
                $canReadFrom &&
                is_string($personType) &&
                $personType !== '' &&
                is_string($personId) &&
                $personId !== '' &&
                $this->canReadPersonEntity($aclManager, $user, $personType, $personId);

            if (!$canReadPerson) {
                unset(
                    $data->{Note::DATA_ATTR_PERSON_TYPE},
                    $data->{Note::DATA_ATTR_PERSON_ID},
                    $data->{Note::DATA_ATTR_PERSON_NAME}
                );
                $dataModified = true;
                $senderScrubbed = true;
            }
        } elseif (property_exists($data, Note::DATA_ATTR_FROM_STRING)) {
            $rawCreatedById = $note->get('createdById');
            $createdById = is_string($rawCreatedById) && $rawCreatedById !== '' ? $rawCreatedById : null;

            if (
                $createdById !== null &&
                !$this->isSystemUserActor($createdById) &&
                !$this->canReadPersonEntity($aclManager, $user, User::ENTITY_TYPE, $createdById)
            ) {
                $senderScrubbed = true;
            }
        }

        if (!$canReadEmail) {
            $note->clear('createdById');
            $note->clear('createdByName');
            $note->clear('createdByGender');
        } elseif ($senderScrubbed) {
            $noteType = $note->getType();
            $rawCreatedById = $note->get('createdById');
            $createdById = is_string($rawCreatedById) && $rawCreatedById !== '' ? $rawCreatedById : null;

            if (
                $noteType === Note::TYPE_EMAIL_SENT ||
                ($noteType === Note::TYPE_EMAIL_RECEIVED && !$this->isSystemUserActor($createdById)) ||
                (($hadFromString || $hasPersonAttrs) && !$this->isSystemUserActor($createdById))
            ) {
                $note->clear('createdById');
                $note->clear('createdByName');
                $note->clear('createdByGender');
            }
        }

        if ($dataModified) {
            $note->setData($data);
        }
    }

    private function canReadEmailEntity(AclManager $aclManager, User $user, Note $note, stdClass $data): bool
    {
        if (!$aclManager->checkScope($user, Email::ENTITY_TYPE, Table::ACTION_READ)) {
            return false;
        }

        $emailIdList = [];

        $rawEmailId = $data->emailId ?? null;

        if (is_string($rawEmailId) && $rawEmailId !== '') {
            $emailIdList[] = $rawEmailId;
        }

        if ($note->getRelatedType() === Email::ENTITY_TYPE) {
            $relatedId = $note->getRelatedId();

            if (is_string($relatedId) && $relatedId !== '' && !in_array($relatedId, $emailIdList, true)) {
                $emailIdList[] = $relatedId;
            }
        }

        $hasAllEmailRead = $aclManager->getLevel($user, Email::ENTITY_TYPE, Table::ACTION_READ) === Table::LEVEL_ALL;

        if ($emailIdList === []) {
            return $hasAllEmailRead;
        }

        /** @var ?EntityManager $em */
        $em = $this->entityManager;

        if (!$em instanceof EntityManager) {
            return $hasAllEmailRead;
        }

        if (
            !$em->hasRepository(Email::ENTITY_TYPE) ||
            !$em->getRepository(Email::ENTITY_TYPE) instanceof RDBRepository
        ) {
            return false;
        }

        foreach ($emailIdList as $emailId) {
            $email = $em->getEntityById(Email::ENTITY_TYPE, $emailId);

            if ($email === null) {
                if (!$user->isEffectiveAdmin() || $user->isPortal()) {
                    return false;
                }

                continue;
            }

            if (!$aclManager->tryCheck($user, $email, Table::ACTION_READ)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string[] $forbiddenFields
     * @param string[] $forbiddenAttrs
     * @param string[] $forbiddenLinks
     */
    private function canReadEmailFrom(
        AclManager $aclManager,
        User $user,
        array $forbiddenFields,
        array $forbiddenAttrs,
        array $forbiddenLinks,
    ): bool {
        return
            $aclManager->checkField($user, Email::ENTITY_TYPE, Email::ADDRESS_FROM, Table::ACTION_READ) &&
            !in_array(Email::ADDRESS_FROM, $forbiddenFields, true) &&
            !in_array(Email::ADDRESS_FROM, $forbiddenAttrs, true) &&
            !in_array('fromString', $forbiddenFields, true) &&
            !in_array('fromString', $forbiddenAttrs, true) &&
            !in_array('fromName', $forbiddenFields, true) &&
            !in_array('fromName', $forbiddenAttrs, true) &&
            !in_array('fromAddress', $forbiddenFields, true) &&
            !in_array('fromAddress', $forbiddenAttrs, true) &&
            !in_array('fromEmailAddress', $forbiddenFields, true) &&
            !in_array('fromEmailAddress', $forbiddenLinks, true) &&
            !in_array('fromEmailAddressId', $forbiddenAttrs, true) &&
            !in_array('fromEmailAddressName', $forbiddenAttrs, true);
    }

    private function canReadPersonEntity(
        AclManager $aclManager,
        User $user,
        string $personType,
        string $personId,
    ): bool {
        /** @var ?EntityManager $em */
        $em = $this->entityManager;

        if (!$em instanceof EntityManager) {
            return false;
        }

        if (!$aclManager->tryCheck($user, $personType, Table::ACTION_READ)) {
            return false;
        }

        if (
            !$em->hasRepository($personType) ||
            !$em->getRepository($personType) instanceof RDBRepository
        ) {
            return false;
        }

        $targetEntity = $em->getEntityById($personType, $personId);

        if ($targetEntity === null || !$aclManager->tryCheck($user, $targetEntity, Table::ACTION_READ)) {
            return false;
        }

        return $this->canReadTargetNameAndEmail($aclManager, $user, $targetEntity);
    }

    private function canReadTargetNameAndEmail(AclManager $aclManager, User $user, Entity $targetEntity): bool
    {
        $entityType = $targetEntity->getEntityType();
        $forbiddenFields = $aclManager->getScopeForbiddenFieldList($user, $entityType);
        $forbiddenAttrs = $aclManager->getScopeForbiddenAttributeList($user, $entityType);
        $forbiddenLinks = $aclManager->getScopeForbiddenLinkList($user, $entityType);

        if (
            !$aclManager->checkField($user, $entityType, Field::NAME, Table::ACTION_READ) ||
            in_array(Field::NAME, $forbiddenFields, true) ||
            in_array(Field::NAME, $forbiddenAttrs, true)
        ) {
            return false;
        }

        foreach (['firstName', 'middleName', 'lastName'] as $namePart) {
            if (!$targetEntity->hasAttribute($namePart)) {
                continue;
            }

            if (
                !$aclManager->checkField($user, $entityType, $namePart, Table::ACTION_READ) ||
                in_array($namePart, $forbiddenFields, true) ||
                in_array($namePart, $forbiddenAttrs, true)
            ) {
                return false;
            }
        }

        if ($targetEntity->hasAttribute('emailAddress')) {
            if (
                !$aclManager->checkField($user, $entityType, 'emailAddress', Table::ACTION_READ) ||
                in_array('emailAddress', $forbiddenFields, true) ||
                in_array('emailAddress', $forbiddenAttrs, true) ||
                in_array('emailAddressData', $forbiddenAttrs, true) ||
                in_array('emailAddresses', $forbiddenLinks, true) ||
                in_array('emailAddresses', $forbiddenFields, true)
            ) {
                return false;
            }
        }

        return true;
    }

    private function isSystemUserActor(?string $userId): bool
    {
        if ($userId === null || $userId === '') {
            return false;
        }

        $systemUserId = $this->config?->get('systemUserId');

        if (is_string($systemUserId) && $systemUserId !== '' && $userId === $systemUserId) {
            return true;
        }

        /** @var ?EntityManager $em */
        $em = $this->entityManager;

        if (
            !$em instanceof EntityManager ||
            !$em->hasRepository(User::ENTITY_TYPE) ||
            !$em->getRepository(User::ENTITY_TYPE) instanceof RDBRepository
        ) {
            return false;
        }

        $author = $em->getEntityById(User::ENTITY_TYPE, $userId);

        if ($author === null) {
            /** @var RDBRepository<User> $userRepo */
            $userRepo = $em->getRepository(User::ENTITY_TYPE);
            $author = $userRepo
                ->clone(
                    SelectBuilder::create()
                        ->from(User::ENTITY_TYPE)
                        ->where([Attribute::ID => $userId])
                        ->withDeleted()
                        ->build()
                )
                ->findOne();
        }

        return $author instanceof User && $author->isSystem();
    }

    private function scrubNoteUserActor(Note $note, User $user, string $prefix, bool $hasGender): void
    {
        $idAttr = $prefix . 'Id';
        $nameAttr = $prefix . 'Name';
        $genderAttr = $prefix . 'Gender';

        $rawActorId = $note->get($idAttr);
        $actorId = is_string($rawActorId) && $rawActorId !== '' ? $rawActorId : null;

        if (
            $actorId === null &&
            !$note->has($nameAttr) &&
            (!$hasGender || !$note->has($genderAttr))
        ) {
            return;
        }

        $systemUserId = $this->config?->get('systemUserId');

        if ($actorId !== null && is_string($systemUserId) && $systemUserId !== '' && $actorId === $systemUserId) {
            return;
        }

        $aclManager = $this->tryGetAclManager($user);

        if (!$aclManager) {
            $note->clear($idAttr);
            $note->clear($nameAttr);
            if ($hasGender) {
                $note->clear($genderAttr);
            }

            return;
        }

        $canReadUserScope = false;

        try {
            $canReadUserScope = $aclManager->checkScope($user, User::ENTITY_TYPE, Table::ACTION_READ);
        } catch (AclNotImplemented) {
            $canReadUserScope = false;
        }

        $canReadUserGender = !$hasGender || $this->canReadUserGender($aclManager, $user);

        $isEffectiveSuperAdmin =
            $user->isSuperAdmin() &&
            $user->isEffectiveAdmin() &&
            $canReadUserScope &&
            $aclManager->createUserAcl($user)->checkAdmin() &&
            $aclManager->getLevel($user, User::ENTITY_TYPE, Table::ACTION_READ) === Table::LEVEL_ALL &&
            $this->canReadUserName($aclManager, $user) &&
            $canReadUserGender;

        if ($isEffectiveSuperAdmin) {
            return;
        }

        if ($actorId !== null) {
            /** @var ?EntityManager $em */
            $em = $this->entityManager;

            if (
                !$em instanceof EntityManager ||
                !$em->hasRepository(User::ENTITY_TYPE) ||
                !$em->getRepository(User::ENTITY_TYPE) instanceof RDBRepository
            ) {
                $note->clear($idAttr);
                $note->clear($nameAttr);
                if ($hasGender) {
                    $note->clear($genderAttr);
                }

                return;
            }

            $author = $em->getEntityById(User::ENTITY_TYPE, $actorId);

            if ($author === null) {
                /** @var RDBRepository<User> $userRepo */
                $userRepo = $em->getRepository(User::ENTITY_TYPE);
                $author = $userRepo
                    ->clone(
                        SelectBuilder::create()
                            ->from(User::ENTITY_TYPE)
                            ->where([Attribute::ID => $actorId])
                            ->withDeleted()
                            ->build()
                    )
                    ->findOne();
            }

            if ($author instanceof User && $author->isSystem()) {
                return;
            }

            if (
                !$canReadUserScope ||
                !$author instanceof User ||
                !$aclManager->tryCheck($user, $author, Table::ACTION_READ)
            ) {
                $note->clear($idAttr);
                $note->clear($nameAttr);
                if ($hasGender) {
                    $note->clear($genderAttr);
                }

                return;
            }
        } elseif (!$canReadUserScope) {
            $note->clear($idAttr);
            $note->clear($nameAttr);
            if ($hasGender) {
                $note->clear($genderAttr);
            }

            return;
        }

        if (!$this->canReadUserName($aclManager, $user)) {
            $note->clear($nameAttr);
        }

        if ($hasGender && !$canReadUserGender) {
            $note->clear($genderAttr);
        }
    }

    private function scrubLinkNameField(Note $note, User $user, string $field): void
    {
        $nameAttr = $field . 'Name';

        if (!$note->has($nameAttr) || $note->get($nameAttr) === null) {
            return;
        }

        $aclManager = $this->tryGetAclManager($user);

        if (!$aclManager) {
            $note->clear($nameAttr);

            return;
        }

        $noteForbiddenFields = $aclManager->getScopeForbiddenFieldList($user, Note::ENTITY_TYPE);
        $noteForbiddenAttrs = $aclManager->getScopeForbiddenAttributeList($user, Note::ENTITY_TYPE);
        $noteForbiddenLinks = $aclManager->getScopeForbiddenLinkList($user, Note::ENTITY_TYPE);

        if (
            !$aclManager->checkField($user, Note::ENTITY_TYPE, $field, Table::ACTION_READ) ||
            in_array($field, $noteForbiddenFields, true) ||
            in_array($nameAttr, $noteForbiddenAttrs, true) ||
            in_array($field, $noteForbiddenLinks, true)
        ) {
            $note->clear($nameAttr);

            return;
        }

        $targetType = $note->get($field . 'Type');

        if (!is_string($targetType) || $targetType === '') {
            $note->clear($nameAttr);

            return;
        }

        if (!$this->canReadEntityName($aclManager, $user, $targetType)) {
            $note->clear($nameAttr);
        }
    }

    private function canReadEntityName(AclManager $aclManager, User $user, string $entityType): bool
    {
        try {
            if (!$aclManager->checkScope($user, $entityType, Table::ACTION_READ)) {
                return false;
            }
        } catch (AclNotImplemented) {
            return false;
        }

        $forbiddenFields = $aclManager->getScopeForbiddenFieldList($user, $entityType);
        $forbiddenAttrs = $aclManager->getScopeForbiddenAttributeList($user, $entityType);

        if (
            !$aclManager->checkField($user, $entityType, Field::NAME, Table::ACTION_READ) ||
            in_array(Field::NAME, $forbiddenFields, true) ||
            in_array(Field::NAME, $forbiddenAttrs, true)
        ) {
            return false;
        }

        if (
            $entityType === Email::ENTITY_TYPE &&
            (
                !$aclManager->checkField($user, $entityType, 'subject', Table::ACTION_READ) ||
                in_array('subject', $forbiddenFields, true) ||
                in_array('subject', $forbiddenAttrs, true)
            )
        ) {
            return false;
        }

        if ($this->metadata->get(['entityDefs', $entityType, 'fields', Field::NAME, 'type']) === 'personName') {
            $rawFormat = $this->config?->get('personNameFormat');
            $format = is_string($rawFormat) && $rawFormat !== '' ? $rawFormat : 'firstLast';
            $nameParts = ($format === 'firstLast' || $format === 'lastFirst')
                ? ['firstName', 'lastName']
                : ['firstName', 'middleName', 'lastName'];

            foreach ($nameParts as $part) {
                if (
                    !$aclManager->checkField($user, $entityType, $part, Table::ACTION_READ) ||
                    in_array($part, $forbiddenFields, true) ||
                    in_array($part, $forbiddenAttrs, true)
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    private function canReadUserGender(AclManager $aclManager, User $user): bool
    {
        $forbiddenFields = $aclManager->getScopeForbiddenFieldList($user, User::ENTITY_TYPE);
        $forbiddenAttrs = $aclManager->getScopeForbiddenAttributeList($user, User::ENTITY_TYPE);

        return !in_array('gender', $forbiddenFields, true) &&
            !in_array('gender', $forbiddenAttrs, true) &&
            $aclManager->checkField($user, User::ENTITY_TYPE, 'gender', Table::ACTION_READ);
    }

    private function canReadUserName(AclManager $aclManager, User $user): bool
    {
        $forbiddenFields = $aclManager->getScopeForbiddenFieldList($user, User::ENTITY_TYPE);
        $forbiddenAttrs = $aclManager->getScopeForbiddenAttributeList($user, User::ENTITY_TYPE);

        $requiredFields = ['name', 'firstName', 'lastName'];
        $rawFormat = $this->config?->get('personNameFormat');
        $personNameFormat = is_string($rawFormat) && $rawFormat !== '' ? $rawFormat : 'firstLast';

        if (!in_array($personNameFormat, ['firstLast', 'lastFirst'], true)) {
            $requiredFields[] = 'middleName';
        }

        foreach ($requiredFields as $field) {
            if (
                in_array($field, $forbiddenFields, true) ||
                in_array($field, $forbiddenAttrs, true) ||
                !$aclManager->checkField($user, User::ENTITY_TYPE, $field, Table::ACTION_READ)
            ) {
                return false;
            }
        }

        return true;
    }

    private function tryGetAclManager(User $user): ?AclManager
    {
        try {
            return $this->userAclManagerProvider->get($user);
        } catch (NotAvailable) {
            return null;
        }
    }
}
