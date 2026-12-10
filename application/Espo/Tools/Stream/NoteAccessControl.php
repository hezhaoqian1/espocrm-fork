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
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Stream\RecordService\NoteHelper;
use RuntimeException;
use stdClass;

class NoteAccessControl
{
    /** @var string[] */
    private const array MULTI_ASSIGN_ATTRS = [
        Note::DATA_ATTR_ASSIGNED_USERS,
        Note::DATA_ATTR_ADDED_ASSIGNED_USERS,
        Note::DATA_ATTR_REMOVED_ASSIGNED_USERS,
    ];

    /** @var array<string, string> */
    private const array POST_TARGET_NAME_MAP = [
        'usersNames' => User::ENTITY_TYPE,
        'teamsNames' => Team::ENTITY_TYPE,
        'portalsNames' => Portal::ENTITY_TYPE,
    ];

    public function __construct(
        private UserAclManagerProvider $userAclManagerProvider,
        private Metadata $metadata,
        private NoteHelper $noteHelper,
        private EntityManager $entityManager,
        private SelectBuilderFactory $selectBuilderFactory,
    ) {}

    public function apply(Note $note, User $user): void
    {
        $this->applyCollection([$note], $user);
    }

    /**
     * @param iterable<Note> $notes
     */
    public function applyCollection(iterable $notes, User $user): void
    {
        /** @var Note[] $noteList */
        $noteList = [];

        foreach ($notes as $note) {
            $noteList[] = $note;
        }

        if ($noteList === []) {
            return;
        }

        try {
            $aclManager = $this->userAclManagerProvider->get($user);
        } catch (NotAvailable) {
            foreach ($noteList as $note) {
                $this->scrubFailClosed($note);
            }

            return;
        }

        $defs = null;

        /** @var array<string, bool> $fieldReadCache */
        $fieldReadCache = [];
        /** @var array<string, bool> $scopeReadCache */
        $scopeReadCache = [];
        /** @var array<string, string[]> $forbiddenFieldsByScope */
        $forbiddenFieldsByScope = [];
        /** @var array<string, string[]> $forbiddenAttributesByScope */
        $forbiddenAttributesByScope = [];
        /** @var array<string, ?string> $statusFieldByScope */
        $statusFieldByScope = [];
        /** @var array<string, bool> $entityNameFieldReadableCache */
        $entityNameFieldReadableCache = [];
        /** @var array<string, bool> $entityTypeReadableCache */
        $entityTypeReadableCache = [];

        /** @var array<string, array<string, true>> $idsByEntityType */
        $idsByEntityType = [];

        /** @var Note[] $updateNotes */
        $updateNotes = [];

        /**
         * @var list<array{
         *   note: Note,
         *   userId: string,
         *   checkName: bool,
         *   checkGender: bool,
         * }> $createdByTasks
         */
        $createdByTasks = [];

        /**
         * @var list<array{
         *   note: Note,
         *   entityType: string,
         *   entityId: string,
         * }> $superParentTasks
         */
        $superParentTasks = [];

        /**
         * @var list<array{
         *   note: Note,
         *   attribute: string,
         *   entityType: string,
         *   entries: array<array-key, mixed>,
         *   isObject: bool,
         * }> $postTargetNameTasks
         */
        $postTargetNameTasks = [];

        /**
         * @var list<array{
         *   note: Note,
         *   data: stdClass,
         *   entityType: string,
         *   entityId: string,
         *   secondaryType: ?string,
         *   secondaryId: ?string,
         * }> $relatedEntityTasks
         */
        $relatedEntityTasks = [];

        /**
         * @var list<array{
         *   note: Note,
         *   data: stdClass,
         *   checkSingle: bool,
         *   multiAttrs: string[],
         *   modified: bool,
         * }> $assignTasks
         */
        $assignTasks = [];

        /**
         * @var list<array{
         *   note: Note,
         *   data: stdClass,
         *   personType: string,
         *   personId: string,
         *   modified: bool,
         * }> $emailPersonTasks
         */
        $emailPersonTasks = [];

        $currentUserId = $user->hasId() ? $user->getId() : null;
        $isSelfExemptEligible = !$user->isSystem() && $currentUserId !== null && $currentUserId !== '';
        $rawSelfName = $isSelfExemptEligible ? $user->get(Field::NAME) : null;
        $selfDisplayName = is_string($rawSelfName) && $rawSelfName !== '' ? $rawSelfName : null;
        $isPortalUser = $user->isPortal();

        /** @var array<string, true> $portalCollaboratorUserIds */
        $portalCollaboratorUserIds = [];

        foreach ($noteList as $note) {
            $type = $note->getType();
            $parentType = $note->getParentType();
            $parentId = $note->getParentId();
            $relatedType = $note->getRelatedType();
            $relatedId = $note->getRelatedId();
            $superParentType = $note->getSuperParentType();
            $superParentId = $note->getSuperParentId();

            if ($note->get('parentName') !== null) {
                if (
                    $parentType === null ||
                    $parentType === '' ||
                    !$this->canReadEntityNameField(
                        $aclManager,
                        $user,
                        $parentType,
                        $scopeReadCache,
                        $fieldReadCache,
                        $forbiddenAttributesByScope,
                        $entityNameFieldReadableCache,
                    )
                ) {
                    $note->set('parentName', null);
                }
            }

            if ($note->get('relatedName') !== null) {
                if (
                    $relatedType === null ||
                    $relatedType === '' ||
                    !$this->canReadEntityNameField(
                        $aclManager,
                        $user,
                        $relatedType,
                        $scopeReadCache,
                        $fieldReadCache,
                        $forbiddenAttributesByScope,
                        $entityNameFieldReadableCache,
                    )
                ) {
                    $note->set('relatedName', null);
                }
            }

            if ($note->get('superParentName') !== null) {
                if (
                    $superParentType === null ||
                    $superParentType === '' ||
                    $superParentId === null ||
                    $superParentId === '' ||
                    !$this->canQueryEntityTypeNames(
                        $superParentType,
                        $aclManager,
                        $user,
                        $defs,
                        $scopeReadCache,
                        $fieldReadCache,
                        $forbiddenAttributesByScope,
                        $entityNameFieldReadableCache,
                        $entityTypeReadableCache,
                    )
                ) {
                    $note->set('superParentName', null);
                } else {
                    $idsByEntityType[$superParentType][$superParentId] = true;
                    $superParentTasks[] = [
                        'note' => $note,
                        'entityType' => $superParentType,
                        'entityId' => $superParentId,
                    ];
                }
            }

            $createdById = $note->getCreatedById();
            $isOwnCreatedBy =
                $currentUserId !== null &&
                $currentUserId !== '' &&
                $createdById === $currentUserId;

            $hasCreatedByName = $note->get('createdByName') !== null;
            $hasCreatedByGender = $note->get('createdByGender') !== null;

            if (!$isOwnCreatedBy && ($hasCreatedByName || $hasCreatedByGender)) {
                if ($hasCreatedByGender) {
                    $userForbiddenAttributes = $this->getForbiddenAttributeList(
                        $aclManager,
                        $user,
                        User::ENTITY_TYPE,
                        $forbiddenAttributesByScope,
                    );
                    $canReadGenderField =
                        $this->checkScopeRead($aclManager, $user, User::ENTITY_TYPE, $scopeReadCache) &&
                        $this->checkFieldRead($aclManager, $user, User::ENTITY_TYPE, 'gender', $fieldReadCache) &&
                        !in_array('gender', $userForbiddenAttributes, true);

                    if (!$canReadGenderField) {
                        $note->set('createdByGender', null);
                        $hasCreatedByGender = false;
                    }
                }

                if (
                    $hasCreatedByName &&
                    !$this->canQueryEntityTypeNames(
                        User::ENTITY_TYPE,
                        $aclManager,
                        $user,
                        $defs,
                        $scopeReadCache,
                        $fieldReadCache,
                        $forbiddenAttributesByScope,
                        $entityNameFieldReadableCache,
                        $entityTypeReadableCache,
                    )
                ) {
                    $note->set('createdByName', null);
                    $hasCreatedByName = false;
                }

                if ($hasCreatedByName || $hasCreatedByGender) {
                    $canQueryUserEntity =
                        $createdById !== null &&
                        $createdById !== '' &&
                        $this->checkScopeRead($aclManager, $user, User::ENTITY_TYPE, $scopeReadCache) &&
                        $this->entityManager->hasRepository(User::ENTITY_TYPE) &&
                        $this->entityManager->getRepository(User::ENTITY_TYPE) instanceof RDBRepository;

                    if (!$canQueryUserEntity) {
                        if ($hasCreatedByName) {
                            $note->set('createdByName', null);
                        }

                        if ($hasCreatedByGender) {
                            $note->set('createdByGender', null);
                        }
                    } else {
                        if ($isPortalUser) {
                            if ($hasCreatedByName) {
                                $portalCollaboratorUserIds[$createdById] = true;
                            }

                            if ($hasCreatedByGender) {
                                $idsByEntityType[User::ENTITY_TYPE][$createdById] = true;
                            }
                        } else {
                            $idsByEntityType[User::ENTITY_TYPE][$createdById] = true;
                        }

                        $createdByTasks[] = [
                            'note' => $note,
                            'userId' => $createdById,
                            'checkName' => $hasCreatedByName,
                            'checkGender' => $hasCreatedByGender,
                        ];
                    }
                }
            }

            if ($type === Note::TYPE_POST) {
                $noteForbiddenAttributes = $this->getForbiddenAttributeList(
                    $aclManager,
                    $user,
                    Note::ENTITY_TYPE,
                    $forbiddenAttributesByScope,
                );

                if ($note->getPost() !== null) {
                    if (
                        !$this->checkFieldRead($aclManager, $user, Note::ENTITY_TYPE, Note::FIELD_POST, $fieldReadCache) ||
                        in_array(Note::FIELD_POST, $noteForbiddenAttributes, true)
                    ) {
                        $note->set(Note::FIELD_POST, null);
                    }
                }

                $canReadNoteAttachments =
                    $this->checkFieldRead($aclManager, $user, Note::ENTITY_TYPE, Note::FIELD_ATTACHMENTS, $fieldReadCache) &&
                    !in_array(Note::FIELD_ATTACHMENTS, $noteForbiddenAttributes, true) &&
                    !in_array('attachmentsIds', $noteForbiddenAttributes, true);

                if (!$canReadNoteAttachments) {
                    $postData = $note->getData();

                    if ($this->scrubNoteAttachments($note, $postData)) {
                        $note->setData($postData);
                    }
                }

                if ($parentId === null || $parentId === '') {
                    foreach (self::POST_TARGET_NAME_MAP as $namesAttr => $targetEntityType) {
                        $rawNames = $note->get($namesAttr);

                        if ($rawNames === null) {
                            continue;
                        }

                        if ($rawNames instanceof stdClass) {
                            $entries = get_object_vars($rawNames);
                            $isObject = true;
                        } elseif (is_array($rawNames)) {
                            $entries = $rawNames;
                            $isObject = false;
                        } else {
                            $note->set($namesAttr, (object) []);

                            continue;
                        }

                        if ($entries === []) {
                            continue;
                        }

                        /** @var string[] $idsToCheck */
                        $idsToCheck = [];
                        $hasInvalidKey = false;

                        foreach ($entries as $rawKey => $ignored) {
                            $idStr = (string) $rawKey;

                            if ($idStr === '') {
                                $hasInvalidKey = true;

                                continue;
                            }

                            if (
                                $targetEntityType === User::ENTITY_TYPE &&
                                $currentUserId !== null &&
                                $currentUserId !== '' &&
                                $idStr === $currentUserId
                            ) {
                                continue;
                            }

                            $idsToCheck[] = $idStr;
                        }

                        if ($idsToCheck === []) {
                            if ($hasInvalidKey) {
                                $filtered = [];

                                foreach ($entries as $rawKey => $rawValue) {
                                    $idStr = (string) $rawKey;

                                    if ($idStr !== '') {
                                        $filtered[$idStr] = $rawValue;
                                    }
                                }

                                $this->setNameMapAttribute($note, $namesAttr, $filtered, $isObject);
                            }

                            continue;
                        }

                        if ($this->canQueryEntityTypeNames(
                            $targetEntityType,
                            $aclManager,
                            $user,
                            $defs,
                            $scopeReadCache,
                            $fieldReadCache,
                            $forbiddenAttributesByScope,
                            $entityNameFieldReadableCache,
                            $entityTypeReadableCache,
                        )) {
                            foreach ($idsToCheck as $idStr) {
                                $idsByEntityType[$targetEntityType][$idStr] = true;
                            }

                            $postTargetNameTasks[] = [
                                'note' => $note,
                                'attribute' => $namesAttr,
                                'entityType' => $targetEntityType,
                                'entries' => $entries,
                                'isObject' => $isObject,
                            ];
                        } else {
                            $filtered = [];

                            if (
                                $targetEntityType === User::ENTITY_TYPE &&
                                $currentUserId !== null &&
                                $currentUserId !== ''
                            ) {
                                foreach ($entries as $rawKey => $rawValue) {
                                    if ((string) $rawKey === $currentUserId) {
                                        $filtered[$currentUserId] = $rawValue;
                                    }
                                }
                            }

                            $this->setNameMapAttribute($note, $namesAttr, $filtered, $isObject);
                        }
                    }
                }

                continue;
            }

            if ($type === Note::TYPE_UPDATE) {
                if (
                    $parentType === null ||
                    $parentType === '' ||
                    !$this->checkScopeRead($aclManager, $user, $parentType, $scopeReadCache)
                ) {
                    $this->scrubUpdateDataFailClosed($note);

                    continue;
                }

                $forbiddenFieldList = $this->getForbiddenFieldList(
                    $aclManager,
                    $user,
                    $parentType,
                    $forbiddenFieldsByScope
                );
                $forbiddenAttributeList = $this->getForbiddenAttributeList(
                    $aclManager,
                    $user,
                    $parentType,
                    $forbiddenAttributesByScope
                );
                $statusField = $this->getStatusField($parentType, $statusFieldByScope);
                $statusForbidden =
                    $statusField === null ||
                    !$this->checkFieldRead($aclManager, $user, $parentType, $statusField, $fieldReadCache) ||
                    in_array($statusField, $forbiddenAttributeList, true);

                $data = $note->getData();

                /** @var mixed $rawFields */
                $rawFields = $data->fields ?? [];
                /** @var string[] $fields */
                $fields = is_array($rawFields) ?
                    array_values(array_filter($rawFields, static fn (mixed $f): bool => is_string($f))) :
                    [];

                $attributes = ($data->attributes ?? null) instanceof stdClass ?
                    $data->attributes :
                    (object) [];

                $was = ($attributes->was ?? null) instanceof stdClass ?
                    $attributes->was :
                    (object) [];

                $became = ($attributes->became ?? null) instanceof stdClass ?
                    $attributes->became :
                    (object) [];

                $attributes->was = $was;
                $attributes->became = $became;
                $data->attributes = $attributes;

                $data->fields = array_values(array_diff($fields, $forbiddenFieldList));

                foreach ($forbiddenAttributeList as $attribute) {
                    unset($was->$attribute);
                    unset($became->$attribute);
                }

                if ($statusForbidden) {
                    unset($data->value, $data->style);
                }

                $note->setData($data);

                $updateNotes[] = $note;

                continue;
            }

            if ($type === Note::TYPE_STATUS) {
                $data = $note->getData();
                $statusForbidden = true;

                if (
                    $parentType !== null &&
                    $parentType !== '' &&
                    $this->checkScopeRead($aclManager, $user, $parentType, $scopeReadCache)
                ) {
                    $metadataStatusField = $this->getStatusField($parentType, $statusFieldByScope);
                    $rawDataField = $data->field ?? null;
                    $dataField = is_string($rawDataField) && $rawDataField !== '' ? $rawDataField : null;

                    if ($dataField !== null || $metadataStatusField !== null) {
                        $forbiddenAttributeList = $this->getForbiddenAttributeList(
                            $aclManager,
                            $user,
                            $parentType,
                            $forbiddenAttributesByScope
                        );

                        $statusForbidden =
                            ($dataField !== null && (
                                !$this->checkFieldRead(
                                    $aclManager,
                                    $user,
                                    $parentType,
                                    $dataField,
                                    $fieldReadCache
                                ) ||
                                in_array($dataField, $forbiddenAttributeList, true)
                            )) ||
                            ($metadataStatusField !== null && (
                                !$this->checkFieldRead(
                                    $aclManager,
                                    $user,
                                    $parentType,
                                    $metadataStatusField,
                                    $fieldReadCache
                                ) ||
                                in_array($metadataStatusField, $forbiddenAttributeList, true)
                            ));
                    }
                }

                if ($statusForbidden && (property_exists($data, 'value') || property_exists($data, 'style'))) {
                    unset($data->value, $data->style);
                    $note->setData($data);
                }

                continue;
            }

            if ($type === Note::TYPE_CREATE || $type === Note::TYPE_ASSIGN) {
                $data = $note->getData();
                $modified = false;

                $canReadParentScope =
                    $parentType !== null &&
                    $parentType !== '' &&
                    $this->checkScopeRead($aclManager, $user, $parentType, $scopeReadCache);

                if ($type === Note::TYPE_CREATE) {
                    $statusForbidden = true;

                    if ($canReadParentScope) {
                        /** @var string $parentType */
                        $rawStatusField = $data->{Note::DATA_ATTR_STATUS_FIELD} ?? null;
                        $dataStatusField = is_string($rawStatusField) && $rawStatusField !== '' ?
                            $rawStatusField :
                            null;
                        $metadataStatusField = $this->getStatusField($parentType, $statusFieldByScope);

                        if ($dataStatusField !== null || $metadataStatusField !== null) {
                            $forbiddenAttributeList = $this->getForbiddenAttributeList(
                                $aclManager,
                                $user,
                                $parentType,
                                $forbiddenAttributesByScope
                            );

                            $statusForbidden =
                                ($dataStatusField !== null && (
                                    !$this->checkFieldRead(
                                        $aclManager,
                                        $user,
                                        $parentType,
                                        $dataStatusField,
                                        $fieldReadCache
                                    ) ||
                                    in_array($dataStatusField, $forbiddenAttributeList, true)
                                )) ||
                                ($metadataStatusField !== null && (
                                    !$this->checkFieldRead(
                                        $aclManager,
                                        $user,
                                        $parentType,
                                        $metadataStatusField,
                                        $fieldReadCache
                                    ) ||
                                    in_array($metadataStatusField, $forbiddenAttributeList, true)
                                ));
                        }
                    }

                    if ($statusForbidden) {
                        if (
                            property_exists($data, Note::DATA_ATTR_STATUS_VALUE) &&
                            $data->{Note::DATA_ATTR_STATUS_VALUE} !== null
                        ) {
                            $data->{Note::DATA_ATTR_STATUS_VALUE} = null;
                            $modified = true;
                        }

                        if (
                            property_exists($data, 'statusStyle') &&
                            $data->statusStyle !== null
                        ) {
                            $data->statusStyle = null; // Legacy.
                            $modified = true;
                        }
                    }
                }

                $parentForbiddenAttributes = ($canReadParentScope && $parentType !== null) ?
                    $this->getForbiddenAttributeList(
                        $aclManager,
                        $user,
                        $parentType,
                        $forbiddenAttributesByScope,
                    ) :
                    [];

                $canReadAssignedUserField =
                    $canReadParentScope &&
                    $parentType !== null &&
                    $this->checkFieldRead($aclManager, $user, $parentType, Field::ASSIGNED_USER, $fieldReadCache) &&
                    !in_array('assignedUserId', $parentForbiddenAttributes, true) &&
                    !in_array('assignedUserName', $parentForbiddenAttributes, true);

                $canReadAssignedUsersField =
                    $canReadParentScope &&
                    $parentType !== null &&
                    $this->checkFieldRead($aclManager, $user, $parentType, Field::ASSIGNED_USERS, $fieldReadCache) &&
                    !in_array('assignedUsersIds', $parentForbiddenAttributes, true) &&
                    !in_array('assignedUsersNames', $parentForbiddenAttributes, true);

                $checkSingle = false;
                /** @var string[] $multiAttrs */
                $multiAttrs = [];

                if (!$canReadAssignedUserField) {
                    if (
                        property_exists($data, Note::DATA_ATTR_ASSIGNED_USER_ID) ||
                        property_exists($data, Note::DATA_ATTR_ASSIGNED_USER_NAME)
                    ) {
                        unset(
                            $data->{Note::DATA_ATTR_ASSIGNED_USER_ID},
                            $data->{Note::DATA_ATTR_ASSIGNED_USER_NAME},
                        );
                        $modified = true;
                    }
                } elseif (property_exists($data, Note::DATA_ATTR_ASSIGNED_USER_NAME)) {
                    $assignedUserId = $data->{Note::DATA_ATTR_ASSIGNED_USER_ID} ?? null;

                    if (!is_string($assignedUserId) || $assignedUserId === '') {
                        unset($data->{Note::DATA_ATTR_ASSIGNED_USER_NAME});
                        $modified = true;
                    } elseif (
                        $isSelfExemptEligible &&
                        $assignedUserId === $currentUserId
                    ) {
                        if (
                            $selfDisplayName !== null &&
                            $data->{Note::DATA_ATTR_ASSIGNED_USER_NAME} !== $selfDisplayName
                        ) {
                            $data->{Note::DATA_ATTR_ASSIGNED_USER_NAME} = $selfDisplayName;
                            $modified = true;
                        }
                    } elseif ($this->canQueryEntityTypeNames(
                        User::ENTITY_TYPE,
                        $aclManager,
                        $user,
                        $defs,
                        $scopeReadCache,
                        $fieldReadCache,
                        $forbiddenAttributesByScope,
                        $entityNameFieldReadableCache,
                        $entityTypeReadableCache,
                    )) {
                        if ($isPortalUser) {
                            $portalCollaboratorUserIds[$assignedUserId] = true;
                        } else {
                            $idsByEntityType[User::ENTITY_TYPE][$assignedUserId] = true;
                        }

                        $checkSingle = true;
                    } else {
                        unset($data->{Note::DATA_ATTR_ASSIGNED_USER_NAME});
                        $modified = true;
                    }
                }

                if (!$canReadAssignedUsersField) {
                    foreach (self::MULTI_ASSIGN_ATTRS as $attr) {
                        if (property_exists($data, $attr)) {
                            unset($data->{$attr});
                            $modified = true;
                        }
                    }
                } else {
                    $canQueryUsers = null;

                    foreach (self::MULTI_ASSIGN_ATTRS as $attr) {
                        if (!property_exists($data, $attr)) {
                            continue;
                        }

                        if (!is_array($data->{$attr})) {
                            unset($data->{$attr});
                            $modified = true;

                            continue;
                        }

                        $canQueryUsers ??= $this->canQueryEntityTypeNames(
                            User::ENTITY_TYPE,
                            $aclManager,
                            $user,
                            $defs,
                            $scopeReadCache,
                            $fieldReadCache,
                            $forbiddenAttributesByScope,
                            $entityNameFieldReadableCache,
                            $entityTypeReadableCache,
                        );

                        if ($canQueryUsers) {
                            foreach ($data->{$attr} as $item) {
                                $itemId = $this->extractAssignItemId($item);

                                if (
                                    $itemId === null ||
                                    ($isSelfExemptEligible && $itemId === $currentUserId)
                                ) {
                                    continue;
                                }

                                if ($isPortalUser) {
                                    $portalCollaboratorUserIds[$itemId] = true;
                                } else {
                                    $idsByEntityType[User::ENTITY_TYPE][$itemId] = true;
                                }
                            }
                        }

                        $multiAttrs[] = $attr;
                    }
                }

                if ($checkSingle || $multiAttrs !== []) {
                    $assignTasks[] = [
                        'note' => $note,
                        'data' => $data,
                        'checkSingle' => $checkSingle,
                        'multiAttrs' => $multiAttrs,
                        'modified' => $modified,
                    ];
                } elseif ($modified) {
                    $note->setData($data);
                }

                continue;
            }

            if ($type === Note::TYPE_EMAIL_RECEIVED || $type === Note::TYPE_EMAIL_SENT) {
                $data = $note->getData();
                $modified = false;

                $canReadEmailScope = $this->checkScopeRead(
                    $aclManager,
                    $user,
                    Email::ENTITY_TYPE,
                    $scopeReadCache
                );

                $canReadSubject = $this->canReadEntityNameField(
                    $aclManager,
                    $user,
                    Email::ENTITY_TYPE,
                    $scopeReadCache,
                    $fieldReadCache,
                    $forbiddenAttributesByScope,
                    $entityNameFieldReadableCache,
                );

                if (!$canReadSubject && property_exists($data, 'emailName')) {
                    unset($data->emailName);
                    $modified = true;
                }

                $emailForbiddenAttributes = $this->getForbiddenAttributeList(
                    $aclManager,
                    $user,
                    Email::ENTITY_TYPE,
                    $forbiddenAttributesByScope,
                );
                $noteForbiddenAttributes = $this->getForbiddenAttributeList(
                    $aclManager,
                    $user,
                    Note::ENTITY_TYPE,
                    $forbiddenAttributesByScope,
                );

                if ($note->getPost() !== null) {
                    $canReadBody =
                        $canReadEmailScope &&
                        $this->checkFieldRead($aclManager, $user, Email::ENTITY_TYPE, 'body', $fieldReadCache) &&
                        $this->checkFieldRead($aclManager, $user, Email::ENTITY_TYPE, 'bodyPlain', $fieldReadCache) &&
                        !in_array('body', $emailForbiddenAttributes, true) &&
                        !in_array('bodyPlain', $emailForbiddenAttributes, true) &&
                        $this->checkFieldRead($aclManager, $user, Note::ENTITY_TYPE, Note::FIELD_POST, $fieldReadCache) &&
                        !in_array(Note::FIELD_POST, $noteForbiddenAttributes, true);

                    if (!$canReadBody) {
                        $note->set(Note::FIELD_POST, null);
                    }
                }

                $canReadAttachments =
                    $canReadEmailScope &&
                    $this->checkFieldRead($aclManager, $user, Email::ENTITY_TYPE, 'attachments', $fieldReadCache) &&
                    !in_array('attachments', $emailForbiddenAttributes, true) &&
                    !in_array('attachmentsIds', $emailForbiddenAttributes, true) &&
                    $this->checkFieldRead($aclManager, $user, Note::ENTITY_TYPE, Note::FIELD_ATTACHMENTS, $fieldReadCache) &&
                    !in_array(Note::FIELD_ATTACHMENTS, $noteForbiddenAttributes, true) &&
                    !in_array('attachmentsIds', $noteForbiddenAttributes, true);

                if (!$canReadAttachments && $this->scrubNoteAttachments($note, $data)) {
                    $modified = true;
                }

                if (property_exists($data, Note::DATA_ATTR_FROM_STRING)) {
                    $canReadFromString =
                        $canReadEmailScope &&
                        $this->checkFieldRead($aclManager, $user, Email::ENTITY_TYPE, 'from', $fieldReadCache) &&
                        $this->checkFieldRead($aclManager, $user, Email::ENTITY_TYPE, 'fromString', $fieldReadCache) &&
                        $this->checkFieldRead($aclManager, $user, Email::ENTITY_TYPE, 'fromAddress', $fieldReadCache) &&
                        $this->checkFieldRead($aclManager, $user, Email::ENTITY_TYPE, 'fromName', $fieldReadCache) &&
                        !in_array('from', $emailForbiddenAttributes, true) &&
                        !in_array('fromString', $emailForbiddenAttributes, true) &&
                        !in_array('fromAddress', $emailForbiddenAttributes, true) &&
                        !in_array('fromName', $emailForbiddenAttributes, true);

                    if (!$canReadFromString) {
                        unset($data->{Note::DATA_ATTR_FROM_STRING});
                        $modified = true;
                    }
                }

                $hasPersonFields =
                    property_exists($data, Note::DATA_ATTR_PERSON_NAME) ||
                    property_exists($data, Note::DATA_ATTR_PERSON_TYPE) ||
                    property_exists($data, Note::DATA_ATTR_PERSON_ID);

                $queuedPersonTask = false;

                if ($hasPersonFields) {
                    $emailForbiddenAttributes = $this->getForbiddenAttributeList(
                        $aclManager,
                        $user,
                        Email::ENTITY_TYPE,
                        $forbiddenAttributesByScope,
                    );

                    $canReadFromPerson =
                        $canReadEmailScope &&
                        $this->checkFieldRead($aclManager, $user, Email::ENTITY_TYPE, 'from', $fieldReadCache) &&
                        $this->checkFieldRead($aclManager, $user, Email::ENTITY_TYPE, 'fromName', $fieldReadCache) &&
                        !in_array('from', $emailForbiddenAttributes, true) &&
                        !in_array('fromName', $emailForbiddenAttributes, true);

                    if (!$canReadFromPerson) {
                        unset(
                            $data->{Note::DATA_ATTR_PERSON_NAME},
                            $data->{Note::DATA_ATTR_PERSON_TYPE},
                            $data->{Note::DATA_ATTR_PERSON_ID},
                        );
                        $modified = true;
                    } else {
                        $personType = $data->{Note::DATA_ATTR_PERSON_TYPE} ?? null;
                        $personId = $data->{Note::DATA_ATTR_PERSON_ID} ?? null;

                        if (
                            is_string($personType) &&
                            $personType !== '' &&
                            is_string($personId) &&
                            $personId !== ''
                        ) {
                            if ($this->canQueryEntityTypeNames(
                                $personType,
                                $aclManager,
                                $user,
                                $defs,
                                $scopeReadCache,
                                $fieldReadCache,
                                $forbiddenAttributesByScope,
                                $entityNameFieldReadableCache,
                                $entityTypeReadableCache,
                            )) {
                                $idsByEntityType[$personType][$personId] = true;
                                $emailPersonTasks[] = [
                                    'note' => $note,
                                    'data' => $data,
                                    'personType' => $personType,
                                    'personId' => $personId,
                                    'modified' => $modified,
                                ];
                                $queuedPersonTask = true;
                            } else {
                                unset(
                                    $data->{Note::DATA_ATTR_PERSON_NAME},
                                    $data->{Note::DATA_ATTR_PERSON_TYPE},
                                    $data->{Note::DATA_ATTR_PERSON_ID},
                                );
                                $modified = true;
                            }
                        } else {
                            unset(
                                $data->{Note::DATA_ATTR_PERSON_NAME},
                                $data->{Note::DATA_ATTR_PERSON_TYPE},
                                $data->{Note::DATA_ATTR_PERSON_ID},
                            );
                            $modified = true;
                        }
                    }
                }

                if ($modified && !$queuedPersonTask) {
                    $note->setData($data);
                }

                continue;
            }

            if (
                $type === Note::TYPE_CREATE_RELATED ||
                $type === Note::TYPE_RELATE ||
                $type === Note::TYPE_UNRELATE
            ) {
                $data = $note->getData();

                if (!property_exists($data, 'entityName')) {
                    continue;
                }

                $hasRelatedType = $relatedType !== null && $relatedType !== '';
                $rawDataEntityType = $data->entityType ?? null;
                $dataEntityType = is_string($rawDataEntityType) && $rawDataEntityType !== '' ?
                    $rawDataEntityType :
                    null;

                $effectiveType = $hasRelatedType ? $relatedType : $dataEntityType;

                $canReadEntityName =
                    $effectiveType !== null &&
                    $this->canReadEntityNameField(
                        $aclManager,
                        $user,
                        $effectiveType,
                        $scopeReadCache,
                        $fieldReadCache,
                        $forbiddenAttributesByScope,
                        $entityNameFieldReadableCache,
                    );

                if (
                    $canReadEntityName &&
                    $dataEntityType !== null &&
                    $dataEntityType !== $effectiveType
                ) {
                    $canReadEntityName = $this->canReadEntityNameField(
                        $aclManager,
                        $user,
                        $dataEntityType,
                        $scopeReadCache,
                        $fieldReadCache,
                        $forbiddenAttributesByScope,
                        $entityNameFieldReadableCache,
                    );
                }

                if (!$canReadEntityName) {
                    unset($data->entityName);
                    $note->setData($data);

                    continue;
                }

                $hasRelatedId = $relatedId !== null && $relatedId !== '';
                $rawDataEntityId = $data->entityId ?? null;
                $dataEntityId = is_string($rawDataEntityId) && $rawDataEntityId !== '' ?
                    $rawDataEntityId :
                    null;

                $effectiveId = $hasRelatedId ? $relatedId : $dataEntityId;

                if (
                    $effectiveId === null ||
                    $effectiveType === null ||
                    !$this->canQueryEntityTypeNames(
                        $effectiveType,
                        $aclManager,
                        $user,
                        $defs,
                        $scopeReadCache,
                        $fieldReadCache,
                        $forbiddenAttributesByScope,
                        $entityNameFieldReadableCache,
                        $entityTypeReadableCache,
                    )
                ) {
                    unset($data->entityName);
                    $note->setData($data);

                    continue;
                }

                $secondaryType = null;
                $secondaryId = null;

                if (
                    $hasRelatedId &&
                    $dataEntityId !== null &&
                    (
                        $dataEntityId !== $relatedId ||
                        ($dataEntityType !== null && $dataEntityType !== $effectiveType)
                    )
                ) {
                    $candidateSecondaryType = $dataEntityType ?? $effectiveType;

                    if (
                        !$this->canQueryEntityTypeNames(
                            $candidateSecondaryType,
                            $aclManager,
                            $user,
                            $defs,
                            $scopeReadCache,
                            $fieldReadCache,
                            $forbiddenAttributesByScope,
                            $entityNameFieldReadableCache,
                            $entityTypeReadableCache,
                        )
                    ) {
                        unset($data->entityName);
                        $note->setData($data);

                        continue;
                    }

                    $secondaryType = $candidateSecondaryType;
                    $secondaryId = $dataEntityId;
                    $idsByEntityType[$secondaryType][$secondaryId] = true;
                }

                $idsByEntityType[$effectiveType][$effectiveId] = true;
                $relatedEntityTasks[] = [
                    'note' => $note,
                    'data' => $data,
                    'entityType' => $effectiveType,
                    'entityId' => $effectiveId,
                    'secondaryType' => $secondaryType,
                    'secondaryId' => $secondaryId,
                ];
            }
        }

        /**
         * @var array<string, array{
         *   live: array<string, ?string>,
         *   deleted: array<string, ?string>,
         *   existing: array<string, true>,
         *   queryFailed: bool,
         * }> $resolvedByType
         */
        $resolvedByType = [];

        $isAdmin = $aclManager->checkAdmin($user);

        foreach ($idsByEntityType as $entityType => $idMap) {
            /** @var string[] $allIds */
            $allIds = array_map(strval(...), array_keys($idMap));
            $resolvedByType[$entityType] = $this->resolveEntityNames(
                $entityType,
                $allIds,
                $user,
                $aclManager,
                $isAdmin,
                $defs,
            );
        }

        /** @var array<string, ?string> $portalCollaboratorNames */
        $portalCollaboratorNames = $isPortalUser && $portalCollaboratorUserIds !== [] ?
            $this->fetchPortalCollaboratorUserNames(array_map(strval(...), array_keys($portalCollaboratorUserIds))) :
            [];

        if ($createdByTasks !== []) {
            $resolution = $resolvedByType[User::ENTITY_TYPE] ?? null;

            foreach ($createdByTasks as $task) {
                $userId = $task['userId'];
                $taskNote = $task['note'];

                if ($isPortalUser) {
                    if ($task['checkName']) {
                        if (array_key_exists($userId, $portalCollaboratorNames)) {
                            $resolvedName = $portalCollaboratorNames[$userId];

                            if ($taskNote->get('createdByName') !== $resolvedName) {
                                $taskNote->set('createdByName', $resolvedName);
                            }
                        } else {
                            $taskNote->set('createdByName', null);
                        }
                    }

                    if (
                        $task['checkGender'] &&
                        ($resolution === null || !array_key_exists($userId, $resolution['live']))
                    ) {
                        $taskNote->set('createdByGender', null);
                    }

                    continue;
                }

                if ($resolution !== null && array_key_exists($userId, $resolution['live'])) {
                    if ($task['checkName']) {
                        $resolvedName = $resolution['live'][$userId];

                        if ($taskNote->get('createdByName') !== $resolvedName) {
                            $taskNote->set('createdByName', $resolvedName);
                        }
                    }
                } elseif ($resolution !== null && array_key_exists($userId, $resolution['deleted'])) {
                    if ($task['checkName']) {
                        $resolvedName = $resolution['deleted'][$userId];

                        if ($taskNote->get('createdByName') !== $resolvedName) {
                            $taskNote->set('createdByName', $resolvedName);
                        }
                    }
                } elseif (
                    $isAdmin &&
                    $resolution !== null &&
                    !$resolution['queryFailed'] &&
                    !isset($resolution['existing'][$userId])
                ) {
                    // Preserve historical snapshot for genuinely hard-deleted user (Admin only).
                } else {
                    if ($task['checkName']) {
                        $taskNote->set('createdByName', null);
                    }

                    if ($task['checkGender']) {
                        $taskNote->set('createdByGender', null);
                    }
                }
            }
        }

        foreach ($superParentTasks as $task) {
            $entityId = $task['entityId'];
            $taskNote = $task['note'];
            $resolution = $resolvedByType[$task['entityType']] ?? null;

            if ($resolution !== null && array_key_exists($entityId, $resolution['live'])) {
                $resolvedName = $resolution['live'][$entityId];

                if ($taskNote->get('superParentName') !== $resolvedName) {
                    $taskNote->set('superParentName', $resolvedName);
                }
            } elseif ($resolution !== null && array_key_exists($entityId, $resolution['deleted'])) {
                $resolvedName = $resolution['deleted'][$entityId];

                if ($taskNote->get('superParentName') !== $resolvedName) {
                    $taskNote->set('superParentName', $resolvedName);
                }
            } elseif (
                $isAdmin &&
                $resolution !== null &&
                !$resolution['queryFailed'] &&
                !isset($resolution['existing'][$entityId])
            ) {
                // Preserve historical snapshot for genuinely hard-deleted superParent (Admin only).
            } else {
                $taskNote->set('superParentName', null);
            }
        }

        foreach ($postTargetNameTasks as $task) {
            $resolution = $resolvedByType[$task['entityType']] ?? null;
            $filtered = [];
            $changed = false;

            foreach ($task['entries'] as $rawKey => $rawValue) {
                $id = (string) $rawKey;

                if ($id === '') {
                    $changed = true;

                    continue;
                }

                if (
                    $task['entityType'] === User::ENTITY_TYPE &&
                    $currentUserId !== null &&
                    $currentUserId !== '' &&
                    $id === $currentUserId
                ) {
                    $filtered[$id] = $rawValue;

                    continue;
                }

                if ($resolution !== null && array_key_exists($id, $resolution['live'])) {
                    $resolved = $resolution['live'][$id];
                    $filtered[$id] = $resolved;

                    if ($resolved !== $rawValue) {
                        $changed = true;
                    }
                } elseif ($resolution !== null && array_key_exists($id, $resolution['deleted'])) {
                    $resolved = $resolution['deleted'][$id];
                    $filtered[$id] = $resolved;

                    if ($resolved !== $rawValue) {
                        $changed = true;
                    }
                } elseif (
                    $isAdmin &&
                    $resolution !== null &&
                    !$resolution['queryFailed'] &&
                    !isset($resolution['existing'][$id])
                ) {
                    $filtered[$id] = $rawValue;
                } else {
                    $changed = true;
                }
            }

            if ($changed) {
                $this->setNameMapAttribute($task['note'], $task['attribute'], $filtered, $task['isObject']);
            }
        }

        foreach ($relatedEntityTasks as $task) {
            $data = $task['data'];
            $entityId = $task['entityId'];
            $resolution = $resolvedByType[$task['entityType']] ?? null;

            $secondaryAllowed = true;

            if ($task['secondaryType'] !== null && $task['secondaryId'] !== null) {
                $secResolution = $resolvedByType[$task['secondaryType']] ?? null;
                $secId = $task['secondaryId'];
                $secondaryAllowed =
                    ($secResolution !== null && array_key_exists($secId, $secResolution['live'])) ||
                    ($secResolution !== null && array_key_exists($secId, $secResolution['deleted'])) ||
                    (
                        $isAdmin &&
                        $secResolution !== null &&
                        !$secResolution['queryFailed'] &&
                        !isset($secResolution['existing'][$secId])
                    );
            }

            if (!$secondaryAllowed) {
                unset($data->entityName);
                $task['note']->setData($data);

                continue;
            }

            if ($resolution !== null && array_key_exists($entityId, $resolution['live'])) {
                $resolvedName = $resolution['live'][$entityId];

                if ($data->entityName !== $resolvedName) {
                    $data->entityName = $resolvedName;
                    $task['note']->setData($data);
                }
            } elseif ($resolution !== null && array_key_exists($entityId, $resolution['deleted'])) {
                $resolvedName = $resolution['deleted'][$entityId];

                if ($data->entityName !== $resolvedName) {
                    $data->entityName = $resolvedName;
                    $task['note']->setData($data);
                }
            } elseif (
                $isAdmin &&
                $resolution !== null &&
                !$resolution['queryFailed'] &&
                !isset($resolution['existing'][$entityId])
            ) {
                // Preserve historical snapshot for genuinely hard-deleted related entity (Admin only).
            } else {
                unset($data->entityName);
                $task['note']->setData($data);
            }
        }

        if ($assignTasks !== []) {
            $resolution = ($entityTypeReadableCache[User::ENTITY_TYPE] ?? false) ?
                ($resolvedByType[User::ENTITY_TYPE] ?? null) :
                null;

            foreach ($assignTasks as $task) {
                $data = $task['data'];
                $taskModified = $task['modified'];

                if ($task['checkSingle']) {
                    $assignedUserId = $data->{Note::DATA_ATTR_ASSIGNED_USER_ID} ?? null;

                    if (is_string($assignedUserId) && $assignedUserId !== '') {
                        if ($isPortalUser) {
                            if (array_key_exists($assignedUserId, $portalCollaboratorNames)) {
                                $resolvedName = $portalCollaboratorNames[$assignedUserId];

                                if ($data->{Note::DATA_ATTR_ASSIGNED_USER_NAME} !== $resolvedName) {
                                    $data->{Note::DATA_ATTR_ASSIGNED_USER_NAME} = $resolvedName;
                                    $taskModified = true;
                                }
                            } else {
                                unset($data->{Note::DATA_ATTR_ASSIGNED_USER_NAME});
                                $taskModified = true;
                            }
                        } elseif ($resolution !== null && array_key_exists($assignedUserId, $resolution['live'])) {
                            $resolvedName = $resolution['live'][$assignedUserId];

                            if ($data->{Note::DATA_ATTR_ASSIGNED_USER_NAME} !== $resolvedName) {
                                $data->{Note::DATA_ATTR_ASSIGNED_USER_NAME} = $resolvedName;
                                $taskModified = true;
                            }
                        } elseif ($resolution !== null && array_key_exists($assignedUserId, $resolution['deleted'])) {
                            $resolvedName = $resolution['deleted'][$assignedUserId];

                            if ($data->{Note::DATA_ATTR_ASSIGNED_USER_NAME} !== $resolvedName) {
                                $data->{Note::DATA_ATTR_ASSIGNED_USER_NAME} = $resolvedName;
                                $taskModified = true;
                            }
                        } elseif (
                            $isAdmin &&
                            $resolution !== null &&
                            !$resolution['queryFailed'] &&
                            !isset($resolution['existing'][$assignedUserId])
                        ) {
                            // Preserve historical snapshot for genuinely hard-deleted user (Admin only).
                        } else {
                            unset($data->{Note::DATA_ATTR_ASSIGNED_USER_NAME});
                            $taskModified = true;
                        }
                    } else {
                        unset($data->{Note::DATA_ATTR_ASSIGNED_USER_NAME});
                        $taskModified = true;
                    }
                }

                foreach ($task['multiAttrs'] as $attr) {
                    /** @var array<mixed> $rawItems */
                    $rawItems = is_array($data->{$attr} ?? null) ? $data->{$attr} : [];
                    $sanitizedItems = [];
                    $attrModified = false;

                    foreach ($rawItems as $item) {
                        if (is_array($item)) {
                            $itemId = $this->extractAssignItemId($item);
                            $hasOriginalName = array_key_exists(Field::NAME, $item);
                            $originalName = $hasOriginalName ? $item[Field::NAME] : null;
                            $resolvedName = $this->resolveAssignUserName(
                                $itemId,
                                $originalName,
                                $isSelfExemptEligible ? $currentUserId : null,
                                $selfDisplayName,
                                $isPortalUser,
                                $portalCollaboratorNames,
                                $resolution,
                                $isAdmin,
                            );

                            $sanitizedItem = $item;
                            $sanitizedItem[Field::NAME] = $resolvedName;
                            $sanitizedItems[] = $sanitizedItem;

                            if (!$hasOriginalName || $originalName !== $resolvedName) {
                                $attrModified = true;
                            }
                        } elseif ($item instanceof stdClass) {
                            $itemId = $this->extractAssignItemId($item);
                            $hasOriginalName = property_exists($item, Field::NAME);
                            $originalName = $hasOriginalName ? $item->{Field::NAME} : null;
                            $resolvedName = $this->resolveAssignUserName(
                                $itemId,
                                $originalName,
                                $isSelfExemptEligible ? $currentUserId : null,
                                $selfDisplayName,
                                $isPortalUser,
                                $portalCollaboratorNames,
                                $resolution,
                                $isAdmin,
                            );

                            $sanitizedItem = clone $item;
                            $sanitizedItem->{Field::NAME} = $resolvedName;
                            $sanitizedItems[] = $sanitizedItem;

                            if (!$hasOriginalName || $originalName !== $resolvedName) {
                                $attrModified = true;
                            }
                        } else {
                            $attrModified = true;
                        }
                    }

                    if ($attrModified) {
                        $data->{$attr} = $sanitizedItems;
                        $taskModified = true;
                    }
                }

                if ($taskModified) {
                    $task['note']->setData($data);
                }
            }
        }

        foreach ($emailPersonTasks as $task) {
            $data = $task['data'];
            $taskModified = $task['modified'];
            $personId = $task['personId'];
            $resolution = $resolvedByType[$task['personType']] ?? null;

            if ($resolution !== null && array_key_exists($personId, $resolution['live'])) {
                if (
                    property_exists($data, Note::DATA_ATTR_PERSON_NAME) &&
                    $data->{Note::DATA_ATTR_PERSON_NAME} !== $resolution['live'][$personId]
                ) {
                    $data->{Note::DATA_ATTR_PERSON_NAME} = $resolution['live'][$personId];
                    $taskModified = true;
                }
            } elseif ($resolution !== null && array_key_exists($personId, $resolution['deleted'])) {
                if (
                    property_exists($data, Note::DATA_ATTR_PERSON_NAME) &&
                    $data->{Note::DATA_ATTR_PERSON_NAME} !== $resolution['deleted'][$personId]
                ) {
                    $data->{Note::DATA_ATTR_PERSON_NAME} = $resolution['deleted'][$personId];
                    $taskModified = true;
                }
            } elseif (
                $isAdmin &&
                $resolution !== null &&
                !$resolution['queryFailed'] &&
                !isset($resolution['existing'][$personId])
            ) {
                // Preserve historical snapshot for genuinely hard-deleted person (Admin only).
            } else {
                unset(
                    $data->{Note::DATA_ATTR_PERSON_NAME},
                    $data->{Note::DATA_ATTR_PERSON_TYPE},
                    $data->{Note::DATA_ATTR_PERSON_ID},
                );
                $taskModified = true;
            }

            if ($taskModified) {
                $task['note']->setData($data);
            }
        }

        if ($updateNotes !== []) {
            $this->noteHelper->prepareCollection($updateNotes, $user);
        }
    }

    /**
     * @param string[] $ids
     * @return array{
     *   live: array<string, ?string>,
     *   deleted: array<string, ?string>,
     *   existing: array<string, true>,
     *   queryFailed: bool,
     * }
     */
    private function resolveEntityNames(
        string $entityType,
        array $ids,
        User $user,
        AclManager $aclManager,
        bool $isAdmin,
        ?Defs &$defs,
    ): array {
        $queryFailed = false;
        $live = $this->fetchAllowedNames($entityType, $ids, $user, $queryFailed);

        if ($queryFailed) {
            return [
                'live' => [],
                'deleted' => [],
                'existing' => [],
                'queryFailed' => true,
            ];
        }

        /** @var string[] $missingIds */
        $missingIds = array_values(array_diff($ids, array_map(strval(...), array_keys($live))));

        if ($missingIds === []) {
            return [
                'live' => $live,
                'deleted' => [],
                'existing' => [],
                'queryFailed' => false,
            ];
        }

        $defs ??= $this->entityManager->getDefs();
        $hasDeletedAttribute =
            $defs->hasEntity($entityType) &&
            $defs->getEntity($entityType)->hasAttribute(Attribute::DELETED);

        /** @var array<string, ?string> $deleted */
        $deleted = [];
        /** @var array<string, true> $deletedExistingIds */
        $deletedExistingIds = [];

        if ($hasDeletedAttribute) {
            $deletedQuery = OrmSelectBuilder::create()
                ->from($entityType)
                ->where([
                    Attribute::ID => $missingIds,
                    Attribute::DELETED => true,
                ])
                ->withDeleted()
                ->build();

            $deletedCollection = $this->entityManager
                ->getRDBRepository($entityType)
                ->clone($deletedQuery)
                ->find();

            foreach ($deletedCollection as $deletedEntity) {
                $deletedId = $deletedEntity->getId();
                $deletedExistingIds[$deletedId] = true;

                if ($this->isAllowedDeletedEntity($entityType, $deletedEntity, $user, $aclManager)) {
                    $name = $deletedEntity->get(Field::NAME);
                    $deleted[$deletedId] = is_string($name) ? $name : null;
                }
            }
        }

        /** @var array<string, true> $existing */
        $existing = $deletedExistingIds;

        if ($isAdmin) {
            /** @var string[] $stillMissingIds */
            $stillMissingIds = array_values(
                array_diff($missingIds, array_map(strval(...), array_keys($deletedExistingIds)))
            );

            if ($stillMissingIds !== []) {
                $existsQueryBuilder = OrmSelectBuilder::create()
                    ->from($entityType)
                    ->select([Attribute::ID])
                    ->where([Attribute::ID => $stillMissingIds]);

                if ($hasDeletedAttribute) {
                    $existsQueryBuilder->withDeleted();
                }

                $existingCollection = $this->entityManager
                    ->getRDBRepository($entityType)
                    ->clone($existsQueryBuilder->build())
                    ->find();

                foreach ($existingCollection as $existingEntity) {
                    $existing[$existingEntity->getId()] = true;
                }
            }
        }

        return [
            'live' => $live,
            'deleted' => $deleted,
            'existing' => $existing,
            'queryFailed' => false,
        ];
    }

    /**
     * @param string[] $ids
     * @return array<string, ?string>
     */
    private function fetchAllowedNames(
        string $entityType,
        array $ids,
        User $user,
        bool &$queryFailed = false,
    ): array {
        if ($ids === []) {
            return [];
        }

        try {
            $query = $this->selectBuilderFactory
                ->create()
                ->from($entityType)
                ->forUser($user)
                ->withAccessControlFilter()
                ->buildQueryBuilder()
                ->select([Attribute::ID, Field::NAME])
                ->where([Attribute::ID => $ids])
                ->build();
        } catch (Forbidden|BadRequest|NotAvailable|NotImplemented|RuntimeException) {
            $queryFailed = true;

            return [];
        }

        $collection = $this->entityManager
            ->getRDBRepository($entityType)
            ->clone($query)
            ->find();

        /** @var array<string, ?string> $allowedNames */
        $allowedNames = [];

        foreach ($collection as $entity) {
            $name = $entity->get(Field::NAME);
            $allowedNames[$entity->getId()] = is_string($name) ? $name : null;
        }

        return $allowedNames;
    }

    private function isAllowedDeletedEntity(
        string $entityType,
        Entity $deletedEntity,
        User $user,
        AclManager $aclManager,
    ): bool {
        if ($entityType === User::ENTITY_TYPE) {
            if ($deletedEntity instanceof User) {
                $targetType = $deletedEntity->getType();
                $isActive = $deletedEntity->isActive();
            } else {
                $rawType = $deletedEntity->get(User::FIELD_TYPE);
                $targetType = is_string($rawType) ? $rawType : null;
                $isActive = (bool) $deletedEntity->get(User::ATTR_IS_ACTIVE);
            }

            if ($targetType === User::TYPE_SYSTEM) {
                return false;
            }

            if ($targetType === User::TYPE_SUPER_ADMIN && !$user->isSuperAdmin()) {
                return false;
            }

            if (!$user->isEffectiveAdmin() && ($targetType === User::TYPE_API || !$isActive)) {
                return false;
            }

            if (
                $targetType === User::TYPE_PORTAL &&
                $aclManager->getPermissionLevel($user, Permission::PORTAL) !== Table::LEVEL_YES &&
                (!$user->hasId() || !$deletedEntity->hasId() || $deletedEntity->getId() !== $user->getId())
            ) {
                return false;
            }
        }

        return $aclManager->tryCheck($user, $deletedEntity, Table::ACTION_READ);
    }

    /**
     * @param string[] $ids
     * @return array<string, ?string>
     */
    private function fetchPortalCollaboratorUserNames(array $ids): array
    {
        if (
            $ids === [] ||
            !$this->entityManager->hasRepository(User::ENTITY_TYPE) ||
            !$this->entityManager->getRepository(User::ENTITY_TYPE) instanceof RDBRepository
        ) {
            return [];
        }

        $query = OrmSelectBuilder::create()
            ->from(User::ENTITY_TYPE)
            ->select([Attribute::ID, Field::NAME])
            ->where([
                Attribute::ID => $ids,
                User::ATTR_IS_ACTIVE => true,
                User::FIELD_TYPE => [
                    User::TYPE_REGULAR,
                    User::TYPE_ADMIN,
                    User::TYPE_PORTAL,
                ],
            ])
            ->build();

        $collection = $this->entityManager
            ->getRDBRepository(User::ENTITY_TYPE)
            ->clone($query)
            ->find();

        /** @var array<string, ?string> $names */
        $names = [];

        foreach ($collection as $entity) {
            $name = $entity->get(Field::NAME);
            $names[$entity->getId()] = is_string($name) ? $name : null;
        }

        return $names;
    }

    /**
     * @param array<string, ?string> $portalCollaboratorNames
     * @param ?array{
     *   live: array<string, ?string>,
     *   deleted: array<string, ?string>,
     *   existing: array<string, true>,
     *   queryFailed: bool,
     * } $resolution
     */
    private function resolveAssignUserName(
        ?string $id,
        mixed $originalName,
        ?string $currentUserId,
        ?string $selfDisplayName,
        bool $isPortalUser,
        array $portalCollaboratorNames,
        ?array $resolution,
        bool $isAdmin,
    ): ?string {
        if ($id !== null && $currentUserId !== null && $currentUserId !== '' && $id === $currentUserId) {
            return $selfDisplayName ?? (is_string($originalName) ? $originalName : null);
        }

        if ($isPortalUser) {
            return $id !== null && array_key_exists($id, $portalCollaboratorNames) ?
                $portalCollaboratorNames[$id] :
                null;
        }

        return $this->resolveNameWithDeletedFallback(
            $id,
            $originalName,
            $resolution,
            $isAdmin,
        );
    }

    /**
     * @param ?array{
     *   live: array<string, ?string>,
     *   deleted: array<string, ?string>,
     *   existing: array<string, true>,
     *   queryFailed: bool,
     * } $resolution
     */
    private function resolveNameWithDeletedFallback(
        ?string $id,
        mixed $originalName,
        ?array $resolution,
        bool $isAdmin,
    ): ?string {
        if ($id === null || $resolution === null) {
            return null;
        }

        if (array_key_exists($id, $resolution['live'])) {
            return $resolution['live'][$id];
        }

        if (array_key_exists($id, $resolution['deleted'])) {
            return $resolution['deleted'][$id];
        }

        if ($isAdmin && !$resolution['queryFailed'] && !isset($resolution['existing'][$id])) {
            return is_string($originalName) ? $originalName : null;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $filtered
     */
    private function setNameMapAttribute(Note $note, string $attribute, array $filtered, bool $isObject): void
    {
        if ($isObject) {
            $obj = new stdClass();

            foreach ($filtered as $k => $v) {
                $obj->{$k} = $v;
            }

            $note->set($attribute, $obj);

            return;
        }

        $note->set($attribute, $filtered);
    }

    /**
     * @param array<string, bool> $scopeReadCache
     * @param array<string, bool> $fieldReadCache
     * @param array<string, string[]> $forbiddenAttributesByScope
     * @param array<string, bool> $entityNameFieldReadableCache
     */
    private function canReadEntityNameField(
        AclManager $aclManager,
        User $user,
        string $scope,
        array &$scopeReadCache,
        array &$fieldReadCache,
        array &$forbiddenAttributesByScope,
        array &$entityNameFieldReadableCache,
    ): bool {
        if (array_key_exists($scope, $entityNameFieldReadableCache)) {
            return $entityNameFieldReadableCache[$scope];
        }

        $allowed =
            $this->checkScopeRead($aclManager, $user, $scope, $scopeReadCache) &&
            $this->checkFieldRead($aclManager, $user, $scope, Field::NAME, $fieldReadCache);

        if ($allowed) {
            $forbiddenAttributes = $this->getForbiddenAttributeList(
                $aclManager,
                $user,
                $scope,
                $forbiddenAttributesByScope,
            );

            $allowed = !in_array(Field::NAME, $forbiddenAttributes, true);

            if ($allowed && $scope === Email::ENTITY_TYPE) {
                $allowed =
                    $this->checkFieldRead($aclManager, $user, Email::ENTITY_TYPE, 'subject', $fieldReadCache) &&
                    !in_array('subject', $forbiddenAttributes, true);
            }
        }

        $entityNameFieldReadableCache[$scope] = $allowed;

        return $allowed;
    }

    /**
     * @param array<string, bool> $scopeReadCache
     * @param array<string, bool> $fieldReadCache
     * @param array<string, string[]> $forbiddenAttributesByScope
     * @param array<string, bool> $entityNameFieldReadableCache
     * @param array<string, bool> $entityTypeReadableCache
     */
    private function canQueryEntityTypeNames(
        string $entityType,
        AclManager $aclManager,
        User $user,
        ?Defs &$defs,
        array &$scopeReadCache,
        array &$fieldReadCache,
        array &$forbiddenAttributesByScope,
        array &$entityNameFieldReadableCache,
        array &$entityTypeReadableCache,
    ): bool {
        if (array_key_exists($entityType, $entityTypeReadableCache)) {
            return $entityTypeReadableCache[$entityType];
        }

        if (!$this->canReadEntityNameField(
            $aclManager,
            $user,
            $entityType,
            $scopeReadCache,
            $fieldReadCache,
            $forbiddenAttributesByScope,
            $entityNameFieldReadableCache,
        )) {
            $entityTypeReadableCache[$entityType] = false;

            return false;
        }

        $defs ??= $this->entityManager->getDefs();

        $allowed =
            $defs->hasEntity($entityType) &&
            $this->entityManager->hasRepository($entityType) &&
            $this->entityManager->getRepository($entityType) instanceof RDBRepository &&
            $defs->getEntity($entityType)->hasAttribute(Field::NAME);

        $entityTypeReadableCache[$entityType] = $allowed;

        return $allowed;
    }

    /**
     * @param array<string, bool> $fieldReadCache
     */
    private function checkFieldRead(
        AclManager $aclManager,
        User $user,
        string $scope,
        string $field,
        array &$fieldReadCache,
    ): bool {
        $key = $scope . ':' . $field;

        if (!array_key_exists($key, $fieldReadCache)) {
            $fieldReadCache[$key] = $aclManager->checkField($user, $scope, $field);
        }

        return $fieldReadCache[$key];
    }

    /**
     * @param array<string, bool> $scopeReadCache
     */
    private function checkScopeRead(
        AclManager $aclManager,
        User $user,
        string $scope,
        array &$scopeReadCache,
    ): bool {
        if (!array_key_exists($scope, $scopeReadCache)) {
            $scopeReadCache[$scope] = $aclManager->tryCheck($user, $scope, Table::ACTION_READ);
        }

        return $scopeReadCache[$scope];
    }

    /**
     * @param array<string, string[]> $forbiddenFieldsByScope
     * @return string[]
     */
    private function getForbiddenFieldList(
        AclManager $aclManager,
        User $user,
        string $scope,
        array &$forbiddenFieldsByScope,
    ): array {
        if (!array_key_exists($scope, $forbiddenFieldsByScope)) {
            $forbiddenFieldsByScope[$scope] = $aclManager->getScopeForbiddenFieldList($user, $scope);
        }

        return $forbiddenFieldsByScope[$scope];
    }

    /**
     * @param array<string, string[]> $forbiddenAttributesByScope
     * @return string[]
     */
    private function getForbiddenAttributeList(
        AclManager $aclManager,
        User $user,
        string $scope,
        array &$forbiddenAttributesByScope,
    ): array {
        if (!array_key_exists($scope, $forbiddenAttributesByScope)) {
            $forbiddenAttributesByScope[$scope] = $aclManager->getScopeForbiddenAttributeList($user, $scope);
        }

        return $forbiddenAttributesByScope[$scope];
    }

    /**
     * @param array<string, ?string> $statusFieldByScope
     */
    private function getStatusField(string $scope, array &$statusFieldByScope): ?string
    {
        if (!array_key_exists($scope, $statusFieldByScope)) {
            /** @var mixed $statusField */
            $statusField = $this->metadata->get("scopes.{$scope}.statusField");
            $statusFieldByScope[$scope] = is_string($statusField) && $statusField !== '' ? $statusField : null;
        }

        return $statusFieldByScope[$scope];
    }

    private function extractAssignItemId(mixed $item): ?string
    {
        if (is_array($item)) {
            $id = $item[Attribute::ID] ?? null;

            return is_string($id) && $id !== '' ? $id : null;
        }

        if ($item instanceof stdClass) {
            $id = $item->{Attribute::ID} ?? null;

            return is_string($id) && $id !== '' ? $id : null;
        }

        return null;
    }

    private function scrubUpdateDataFailClosed(Note $note): void
    {
        $data = $note->getData();
        $data->fields = [];
        $data->attributes = (object) [
            'was' => (object) [],
            'became' => (object) [],
        ];
        unset($data->value, $data->style);
        $note->setData($data);
    }

    private function scrubNoteAttachments(Note $note, ?stdClass $data = null): bool
    {
        if ($note->get('attachmentsIds') !== null) {
            $note->set('attachmentsIds', []);
        }

        foreach (['attachmentsNames', 'attachmentsTypes'] as $attr) {
            $val = $note->get($attr);

            if ($val !== null) {
                $note->set($attr, is_array($val) ? [] : (object) []);
            }
        }

        if ($data !== null && property_exists($data, 'attachmentsIds')) {
            unset($data->attachmentsIds);

            return true;
        }

        return false;
    }

    private function scrubFailClosed(Note $note): void
    {
        foreach (['parentName', 'relatedName', 'superParentName', 'createdByName', 'createdByGender'] as $attr) {
            if ($note->get($attr) !== null) {
                $note->set($attr, null);
            }
        }

        if ($note->getPost() !== null) {
            $note->set(Note::FIELD_POST, null);
        }

        if ($note->get('attachmentsIds') !== null) {
            $note->set('attachmentsIds', []);
        }

        foreach (['attachmentsNames', 'attachmentsTypes', 'usersNames', 'teamsNames', 'portalsNames'] as $attr) {
            $val = $note->get($attr);

            if ($val !== null) {
                $note->set($attr, is_array($val) ? [] : (object) []);
            }
        }

        $type = $note->getType();
        $data = $note->getData();
        $dataModified = false;

        if ($type === Note::TYPE_UPDATE) {
            $data->fields = [];
            $data->attributes = (object) [
                'was' => (object) [],
                'became' => (object) [],
            ];
            $dataModified = true;
        } else {
            if (property_exists($data, Note::DATA_ATTR_FIELDS)) {
                $data->fields = [];
                $dataModified = true;
            }

            if (property_exists($data, Note::DATA_ATTR_ATTRIBUTES)) {
                $data->attributes = (object) [
                    'was' => (object) [],
                    'became' => (object) [],
                ];
                $dataModified = true;
            }
        }

        if (
            property_exists($data, Note::DATA_ATTR_STATUS_VALUE) &&
            $data->{Note::DATA_ATTR_STATUS_VALUE} !== null
        ) {
            $data->{Note::DATA_ATTR_STATUS_VALUE} = null;
            $dataModified = true;
        }

        if (property_exists($data, 'statusStyle') && $data->statusStyle !== null) {
            $data->statusStyle = null;
            $dataModified = true;
        }

        $unsetAttrs = [
            'attachmentsIds',
            'entityName',
            'emailName',
            Note::DATA_ATTR_PERSON_NAME,
            Note::DATA_ATTR_PERSON_TYPE,
            Note::DATA_ATTR_PERSON_ID,
            Note::DATA_ATTR_FROM_STRING,
            'value',
            'style',
            Note::DATA_ATTR_ASSIGNED_USER_ID,
            Note::DATA_ATTR_ASSIGNED_USER_NAME,
            Note::DATA_ATTR_ASSIGNED_USERS,
            Note::DATA_ATTR_ADDED_ASSIGNED_USERS,
            Note::DATA_ATTR_REMOVED_ASSIGNED_USERS,
        ];

        foreach ($unsetAttrs as $attr) {
            if (property_exists($data, $attr)) {
                unset($data->{$attr});
                $dataModified = true;
            }
        }

        if ($dataModified) {
            $note->setData($data);
        }
    }
}
