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

namespace Espo\Tools\Notification;

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Name\Field;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\ObjectUtil;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\User;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use stdClass;

class AccessChecker
{
    private const int PREFETCH_CHUNK_SIZE = 200;

    /** @var string[] */
    private const array ENTITY_BOUND_TYPES = [
        Notification::TYPE_ASSIGN,
        Notification::TYPE_COLLABORATING,
        'EventAttendee',
        Notification::TYPE_EMAIL_RECEIVED,
        'EmailInbox',
    ];

    /** @var array<string, ?AclManager> */
    private array $aclManagerCache = [];
    /** @var array<string, ?Entity> */
    private array $entityCache = [];
    /** @var array<string, ?Entity> */
    private array $deletedEntityCache = [];
    /** @var array<string, bool> */
    private array $scopeReadCache = [];
    /** @var array<string, bool> */
    private array $entityReadCache = [];
    /** @var array<string, bool> */
    private array $removedEntityReadCache = [];
    /** @var array<string, bool> */
    private array $parentStreamCache = [];
    /** @var array<string, bool> */
    private array $noteAccessCache = [];
    /** @var array<string, bool> */
    private array $fieldReadCache = [];
    /** @var array<string, string[]> */
    private array $forbiddenFieldsCache = [];
    /** @var array<string, string[]> */
    private array $forbiddenAttributesCache = [];
    /** @var array<string, string[]> */
    private array $forbiddenLinksCache = [];

    public function __construct(
        private EntityManager $entityManager,
        private Metadata $metadata,
        private UserAclManagerProvider $userAclManagerProvider,
        private ?Config $config = null,
    ) {}

    public function clearCache(): void
    {
        $this->aclManagerCache = [];
        $this->entityCache = [];
        $this->deletedEntityCache = [];
        $this->scopeReadCache = [];
        $this->entityReadCache = [];
        $this->removedEntityReadCache = [];
        $this->parentStreamCache = [];
        $this->noteAccessCache = [];
        $this->fieldReadCache = [];
        $this->forbiddenFieldsCache = [];
        $this->forbiddenAttributesCache = [];
        $this->forbiddenLinksCache = [];
    }

    /**
     * Batch-prefetches entities referenced by a batch of notifications into the local entity cache
     * to avoid N+1 database queries during access checks.
     *
     * @param iterable<Notification> $notifications
     */
    public function prefetchForNotifications(
        User $user,
        iterable $notifications,
        ?AclManager $aclManager = null,
    ): void {
        $aclManager = $this->resolveAclManager($user, $aclManager);

        if (!$aclManager) {
            return;
        }

        /** @var array<string, array<string, true>> $idsByType */
        $idsByType = [];
        /** @var array<string, array<string, true>> $deletedIdsByType */
        $deletedIdsByType = [];
        /** @var array<string, true> $noteIds */
        $noteIds = [];

        foreach ($notifications as $notification) {
            if ($notification->getType() === Notification::TYPE_ENTITY_REMOVED) {
                $data = $notification->getData();
                $dataEntityType = $data !== null ? ($data->entityType ?? null) : null;
                $dataEntityId = $data !== null ? ($data->entityId ?? null) : null;

                if (
                    is_string($dataEntityType) &&
                    $dataEntityType !== '' &&
                    is_string($dataEntityId) &&
                    $dataEntityId !== '' &&
                    $this->checkScopeReadInternal($user, $dataEntityType, $aclManager)
                ) {
                    $this->collectDeletedEntityIdForPrefetch($deletedIdsByType, $dataEntityType, $dataEntityId);
                }

                $relatedType = $notification->get(Notification::ATTR_RELATED_TYPE);
                $relatedId = $notification->get(Notification::ATTR_RELATED_ID);

                if (
                    is_string($relatedType) &&
                    $relatedType !== '' &&
                    is_string($relatedId) &&
                    $relatedId !== '' &&
                    $this->checkScopeReadInternal($user, $relatedType, $aclManager)
                ) {
                    $this->collectDeletedEntityIdForPrefetch($deletedIdsByType, $relatedType, $relatedId);
                }

                $relatedParentType = $notification->get(Notification::ATTR_RELATED_PARENT_TYPE);
                $relatedParentId = $notification->get(Notification::ATTR_RELATED_PARENT_ID);

                if (
                    is_string($relatedParentType) &&
                    $relatedParentType !== '' &&
                    is_string($relatedParentId) &&
                    $relatedParentId !== '' &&
                    $this->checkScopeReadInternal($user, $relatedParentType, $aclManager)
                ) {
                    $this->collectDeletedEntityIdForPrefetch($deletedIdsByType, $relatedParentType, $relatedParentId);
                }

                $dataEmailId = $data !== null ? ($data->emailId ?? null) : null;

                if (
                    is_string($dataEmailId) &&
                    $dataEmailId !== '' &&
                    $this->checkScopeReadInternal($user, Email::ENTITY_TYPE, $aclManager)
                ) {
                    $this->collectDeletedEntityIdForPrefetch($deletedIdsByType, Email::ENTITY_TYPE, $dataEmailId);
                }

                continue;
            }

            if ($this->isNoteNotification($notification)) {
                $noteId = $this->getNoteId($notification);

                if ($noteId !== null) {
                    $noteIds[$noteId] = true;
                    $this->collectEntityIdForPrefetch($idsByType, Note::ENTITY_TYPE, $noteId);
                }

                $relatedType = $notification->get(Notification::ATTR_RELATED_TYPE);
                $relatedId = $notification->get(Notification::ATTR_RELATED_ID);

                if (
                    is_string($relatedType) &&
                    $relatedType !== '' &&
                    $relatedType !== Note::ENTITY_TYPE &&
                    is_string($relatedId) &&
                    $relatedId !== '' &&
                    $this->checkScopeReadInternal($user, $relatedType, $aclManager)
                ) {
                    $this->collectEntityIdForPrefetch($idsByType, $relatedType, $relatedId);
                }

                $relatedParentType = $notification->get(Notification::ATTR_RELATED_PARENT_TYPE);
                $relatedParentId = $notification->get(Notification::ATTR_RELATED_PARENT_ID);

                if (
                    is_string($relatedParentType) &&
                    $relatedParentType !== '' &&
                    is_string($relatedParentId) &&
                    $relatedParentId !== '' &&
                    $this->checkScopeReadInternal($user, $relatedParentType, $aclManager)
                ) {
                    $this->collectEntityIdForPrefetch($idsByType, $relatedParentType, $relatedParentId);
                }

                $data = $notification->getData();
                $dataEntityType = $data !== null ? ($data->entityType ?? null) : null;
                $dataEntityId = $data !== null ? ($data->entityId ?? null) : null;

                if (
                    is_string($dataEntityType) &&
                    $dataEntityType !== '' &&
                    is_string($dataEntityId) &&
                    $dataEntityId !== '' &&
                    $this->checkScopeReadInternal($user, $dataEntityType, $aclManager)
                ) {
                    $this->collectEntityIdForPrefetch($idsByType, $dataEntityType, $dataEntityId);
                }

                $dataEmailId = $data !== null ? ($data->emailId ?? null) : null;

                if (
                    is_string($dataEmailId) &&
                    $dataEmailId !== '' &&
                    $this->checkScopeReadInternal($user, Email::ENTITY_TYPE, $aclManager)
                ) {
                    $this->collectEntityIdForPrefetch($idsByType, Email::ENTITY_TYPE, $dataEmailId);
                }

                continue;
            }

            $relatedType = $notification->get(Notification::ATTR_RELATED_TYPE);
            $relatedId = $notification->get(Notification::ATTR_RELATED_ID);

            if (
                is_string($relatedType) &&
                $relatedType !== '' &&
                is_string($relatedId) &&
                $relatedId !== '' &&
                $this->checkScopeReadInternal($user, $relatedType, $aclManager)
            ) {
                $this->collectEntityIdForPrefetch($idsByType, $relatedType, $relatedId);
            }

            $data = $notification->getData();
            $dataEntityType = $data !== null ? ($data->entityType ?? null) : null;
            $dataEntityId = $data !== null ? ($data->entityId ?? null) : null;

            if (
                is_string($dataEntityType) &&
                $dataEntityType !== '' &&
                is_string($dataEntityId) &&
                $dataEntityId !== '' &&
                $this->checkScopeReadInternal($user, $dataEntityType, $aclManager)
            ) {
                $this->collectEntityIdForPrefetch($idsByType, $dataEntityType, $dataEntityId);
            }

            $dataEmailId = $data !== null ? ($data->emailId ?? null) : null;

            if (
                is_string($dataEmailId) &&
                $dataEmailId !== '' &&
                $this->checkScopeReadInternal($user, Email::ENTITY_TYPE, $aclManager)
            ) {
                $this->collectEntityIdForPrefetch($idsByType, Email::ENTITY_TYPE, $dataEmailId);
            }

            $relatedParentType = $notification->get(Notification::ATTR_RELATED_PARENT_TYPE);
            $relatedParentId = $notification->get(Notification::ATTR_RELATED_PARENT_ID);

            if (
                is_string($relatedParentType) &&
                $relatedParentType !== '' &&
                is_string($relatedParentId) &&
                $relatedParentId !== '' &&
                $this->checkScopeReadInternal($user, $relatedParentType, $aclManager)
            ) {
                $this->collectEntityIdForPrefetch($idsByType, $relatedParentType, $relatedParentId);
            }
        }

        $this->prefetchEntitiesByTypeMap($idsByType);
        $this->prefetchDeletedEntitiesByTypeMap($deletedIdsByType);

        if ($noteIds === []) {
            return;
        }

        /** @var array<string, array<string, true>> $noteRefIdsByType */
        $noteRefIdsByType = [];

        foreach (array_keys($noteIds) as $noteId) {
            $noteKey = Note::ENTITY_TYPE . ':' . $noteId;
            $note = $this->entityCache[$noteKey] ?? null;

            if (!$note instanceof Note) {
                continue;
            }

            if ($user->isPortal() && $note->isInternal()) {
                continue;
            }

            $noteRelatedType = $note->getRelatedType();
            $noteRelatedId = $note->getRelatedId();

            if (
                $noteRelatedType !== null &&
                $noteRelatedType !== '' &&
                $noteRelatedId !== null &&
                $noteRelatedId !== '' &&
                $this->checkScopeReadInternal($user, $noteRelatedType, $aclManager)
            ) {
                $this->collectEntityIdForPrefetch($noteRefIdsByType, $noteRelatedType, $noteRelatedId);
            }

            $noteDataEmailId = $note->getData()->emailId ?? null;

            if (
                is_string($noteDataEmailId) &&
                $noteDataEmailId !== '' &&
                $this->checkScopeReadInternal($user, Email::ENTITY_TYPE, $aclManager)
            ) {
                $this->collectEntityIdForPrefetch($noteRefIdsByType, Email::ENTITY_TYPE, $noteDataEmailId);
            }

            $noteParentType = $note->getParentType();
            $noteParentId = $note->getParentId();

            if (
                $noteParentType !== null &&
                $noteParentType !== '' &&
                $noteParentId !== null &&
                $noteParentId !== '' &&
                $this->metadata->get(['scopes', $noteParentType, 'stream']) &&
                $this->checkScopeReadInternal($user, $noteParentType, $aclManager)
            ) {
                $this->collectEntityIdForPrefetch($noteRefIdsByType, $noteParentType, $noteParentId);
            }
        }

        $this->prefetchEntitiesByTypeMap($noteRefIdsByType);
    }

    /**
     * Batch-prefetches User and person entities needed for output sanitization and field preparation.
     *
     * @param iterable<Notification> $notifications
     */
    public function prefetchForOutput(
        User $user,
        iterable $notifications,
        ?AclManager $aclManager = null,
    ): void {
        $aclManager = $this->resolveAclManager($user, $aclManager);

        if (!$aclManager) {
            return;
        }

        $currentUserId = ($user->hasId() && !$user->isSystem()) ? $user->getId() : null;
        $rawSystemUserId = $this->config?->get('systemUserId');
        $systemUserId = is_string($rawSystemUserId) && $rawSystemUserId !== '' ? $rawSystemUserId : null;
        $isPortal = $user->isPortal();
        $canPrefetchUsers = null;
        /** @var array<string, array<string, true>> $idsByType */
        $idsByType = [];
        /** @var array<string, array<string, true>> $deletedIdsByType */
        $deletedIdsByType = [];

        foreach ($notifications as $notification) {
            $createdById = $notification->get('createdById');

            if (
                is_string($createdById) &&
                $createdById !== '' &&
                $createdById !== $currentUserId
            ) {
                if (!$isPortal) {
                    if ($createdById !== $systemUserId) {
                        $this->collectDeletedEntityIdForPrefetch($deletedIdsByType, User::ENTITY_TYPE, $createdById);
                    }
                } else {
                    $canPrefetchUsers ??= $this->checkScopeReadInternal($user, User::ENTITY_TYPE, $aclManager);

                    if ($canPrefetchUsers) {
                        $this->collectEntityIdForPrefetch($idsByType, User::ENTITY_TYPE, $createdById);
                    }
                }
            }

            $rawData = $notification->getData();

            if (!$rawData instanceof stdClass) {
                continue;
            }

            if (property_exists($rawData, 'userName') || property_exists($rawData, 'userId')) {
                $dataUserId = $rawData->userId ?? null;

                if (
                    is_string($dataUserId) &&
                    $dataUserId !== '' &&
                    $dataUserId !== $currentUserId
                ) {
                    if (!$isPortal) {
                        if ($dataUserId !== $systemUserId) {
                            $this->collectDeletedEntityIdForPrefetch($deletedIdsByType, User::ENTITY_TYPE, $dataUserId);
                        }
                    } else {
                        $canPrefetchUsers ??= $this->checkScopeReadInternal($user, User::ENTITY_TYPE, $aclManager);

                        if ($canPrefetchUsers) {
                            $this->collectEntityIdForPrefetch($idsByType, User::ENTITY_TYPE, $dataUserId);
                        }
                    }
                }
            }

            if (
                property_exists($rawData, 'personEntityName') ||
                property_exists($rawData, 'personEntityType') ||
                property_exists($rawData, 'personEntityId')
            ) {
                $personType = $rawData->personEntityType ?? null;
                $personId = $rawData->personEntityId ?? null;

                if (
                    is_string($personType) &&
                    $personType !== '' &&
                    is_string($personId) &&
                    $personId !== '' &&
                    $this->checkScopeReadInternal($user, $personType, $aclManager)
                ) {
                    $this->collectEntityIdForPrefetch($idsByType, $personType, $personId);
                }
            }
        }

        $this->prefetchEntitiesByTypeMap($idsByType);
        $this->prefetchDeletedEntitiesByTypeMap($deletedIdsByType);
    }

    public function check(User $user, Notification $notification, ?AclManager $aclManager = null): bool
    {
        $aclManager = $this->resolveAclManager($user, $aclManager);

        if (!$aclManager) {
            return false;
        }

        if ($notification->getType() === Notification::TYPE_ENTITY_REMOVED) {
            return $this->checkEntityRemoved($user, $notification, $aclManager);
        }

        if ($this->isNoteNotification($notification)) {
            return $this->checkNoteNotification($user, $notification, $aclManager);
        }

        return $this->checkOtherNotification($user, $notification, $aclManager);
    }

    public function checkNote(User $user, Note $note, ?AclManager $aclManager = null): bool
    {
        $aclManager = $this->resolveAclManager($user, $aclManager);

        if (!$aclManager) {
            return false;
        }

        return $this->checkNoteInternal($user, $note, $aclManager);
    }

    public function checkEntityRead(
        User $user,
        string $entityType,
        string $entityId,
        ?AclManager $aclManager = null,
    ): bool {
        $aclManager = $this->resolveAclManager($user, $aclManager);

        if (!$aclManager) {
            return false;
        }

        return $this->checkEntityReadInternal($user, $entityType, $entityId, $aclManager);
    }

    public function checkScopeRead(User $user, string $scope, ?AclManager $aclManager = null): bool
    {
        $aclManager = $this->resolveAclManager($user, $aclManager);

        if (!$aclManager) {
            return false;
        }

        return $this->checkScopeReadInternal($user, $scope, $aclManager);
    }

    public function checkFieldRead(
        User $user,
        string $scope,
        string $field,
        ?AclManager $aclManager = null,
    ): bool {
        $aclManager = $this->resolveAclManager($user, $aclManager);

        if (!$aclManager) {
            return false;
        }

        return $this->checkFieldReadInternal($user, $scope, $field, $aclManager);
    }

    public function checkEntityNameRead(
        User $user,
        string $scope,
        ?AclManager $aclManager = null,
    ): bool {
        $aclManager = $this->resolveAclManager($user, $aclManager);

        if (!$aclManager) {
            return false;
        }

        return $this->checkEntityNameReadInternal($user, $scope, $aclManager);
    }

    public function checkActorUserRecordRead(
        User $user,
        string $actorUserId,
        ?AclManager $aclManager = null,
    ): bool {
        $aclManager = $this->resolveAclManager($user, $aclManager);

        if (!$aclManager) {
            return false;
        }

        return $this->checkActorUserRecordReadInternal($user, $actorUserId, $aclManager);
    }

    public function checkActorUserNameRead(
        User $user,
        string $actorUserId,
        ?AclManager $aclManager = null,
    ): bool {
        $aclManager = $this->resolveAclManager($user, $aclManager);

        if (!$aclManager) {
            return false;
        }

        return $this->checkActorUserNameReadInternal($user, $actorUserId, $aclManager);
    }

    private function checkActorUserRecordReadInternal(
        User $user,
        string $actorUserId,
        AclManager $aclManager,
    ): bool {
        if ($user->hasId() && !$user->isSystem() && $actorUserId === $user->getId()) {
            return true;
        }

        if (!$this->checkScopeReadInternal($user, User::ENTITY_TYPE, $aclManager)) {
            return false;
        }

        if ($user->isPortal()) {
            $actor = $this->loadEntity(User::ENTITY_TYPE, $actorUserId);

            if (!$actor instanceof User) {
                return false;
            }

            if (!$actor->isActive()) {
                return false;
            }

            if ($actor->getType() === User::TYPE_PORTAL) {
                return $this->checkEntityReadInternal($user, User::ENTITY_TYPE, $actorUserId, $aclManager);
            }

            return in_array(
                $actor->getType(),
                [User::TYPE_REGULAR, User::TYPE_ADMIN],
                true,
            );
        }

        return $this->checkEntityReadInternal($user, User::ENTITY_TYPE, $actorUserId, $aclManager);
    }

    private function checkActorUserNameReadInternal(
        User $user,
        string $actorUserId,
        AclManager $aclManager,
    ): bool {
        if ($user->hasId() && !$user->isSystem() && $actorUserId === $user->getId()) {
            return true;
        }

        if (!$this->canReadActorUserNameScopeAndField($user, $aclManager)) {
            return false;
        }

        return $this->checkActorUserRecordReadInternal($user, $actorUserId, $aclManager);
    }

    private function canReadActorUserNameScopeAndField(
        User $user,
        AclManager $aclManager,
    ): bool {
        return $this->checkEntityNameReadInternal($user, User::ENTITY_TYPE, $aclManager);
    }

    /**
     * @return string[]
     */
    public function getScopeForbiddenAttributeList(
        User $user,
        string $scope,
        ?AclManager $aclManager = null,
    ): array {
        $aclManager = $this->resolveAclManager($user, $aclManager);

        if (!$aclManager) {
            return [];
        }

        return $this->getScopeForbiddenAttributeListInternal($user, $scope, $aclManager);
    }

    /**
     * @return string[]
     */
    private function getScopeForbiddenFieldListInternal(
        User $user,
        string $scope,
        AclManager $aclManager,
    ): array {
        $key = $this->getContextKey($user, $aclManager) . ':' . $scope;

        if (!array_key_exists($key, $this->forbiddenFieldsCache)) {
            $this->forbiddenFieldsCache[$key] = $aclManager->getScopeForbiddenFieldList($user, $scope);
        }

        return $this->forbiddenFieldsCache[$key];
    }

    /**
     * @return string[]
     */
    private function getScopeForbiddenAttributeListInternal(
        User $user,
        string $scope,
        AclManager $aclManager,
    ): array {
        $key = $this->getContextKey($user, $aclManager) . ':' . $scope;

        if (!array_key_exists($key, $this->forbiddenAttributesCache)) {
            $this->forbiddenAttributesCache[$key] = $aclManager->getScopeForbiddenAttributeList($user, $scope);
        }

        return $this->forbiddenAttributesCache[$key];
    }

    /**
     * @return string[]
     */
    private function getScopeForbiddenLinkListInternal(
        User $user,
        string $scope,
        AclManager $aclManager,
    ): array {
        $key = $this->getContextKey($user, $aclManager) . ':' . $scope;

        if (!array_key_exists($key, $this->forbiddenLinksCache)) {
            $this->forbiddenLinksCache[$key] = $aclManager->getScopeForbiddenLinkList($user, $scope);
        }

        return $this->forbiddenLinksCache[$key];
    }

    public function getLoadedNote(string $noteId): ?Note
    {
        return $this->loadNote($noteId);
    }

    public function getLoadedEntity(string $entityType, string $entityId): ?Entity
    {
        return $this->loadEntity($entityType, $entityId);
    }

    /**
     * Scrubs field-level forbidden names and raw snapshot attributes from a Notification before API output.
     */
    public function sanitizeNotificationOutput(
        Notification $entity,
        User $user,
        ?AclManager $aclManager = null,
    ): void {
        $aclManager = $this->resolveAclManager($user, $aclManager);

        if (!$aclManager) {
            $entity->set(Notification::FIELD_RELATED_PARENT . 'Name', null);
            $entity->set('relatedName', null);
            $entity->set('createdById', null);
            $entity->set('createdByName', null);
            $entity->set('data', (object) []);

            return;
        }

        $relatedParentType = $entity->get(Notification::ATTR_RELATED_PARENT_TYPE);
        $canReadRelatedParentName = true;

        if (is_string($relatedParentType) && $relatedParentType !== '') {
            $canReadRelatedParentName = $this->checkEntityNameReadInternal(
                $user,
                $relatedParentType,
                $aclManager,
            );

            if (!$canReadRelatedParentName) {
                $entity->set(Notification::FIELD_RELATED_PARENT . 'Name', null);
            }
        }

        $relatedType = $entity->get(Notification::ATTR_RELATED_TYPE);
        $rawData = $entity->getData();
        $dataEntityTypeFromRaw = $rawData instanceof stdClass ? ($rawData->entityType ?? null) : null;

        if (is_string($relatedType) && $relatedType !== '' && $relatedType !== Note::ENTITY_TYPE) {
            if (!$this->checkEntityNameReadInternal($user, $relatedType, $aclManager)) {
                $entity->set('relatedName', null);
            }
        } elseif ($relatedType !== Note::ENTITY_TYPE && $entity->get('relatedName') !== null) {
            if (
                !is_string($dataEntityTypeFromRaw) ||
                $dataEntityTypeFromRaw === '' ||
                $dataEntityTypeFromRaw === Note::ENTITY_TYPE ||
                !$this->checkEntityNameReadInternal($user, $dataEntityTypeFromRaw, $aclManager)
            ) {
                $entity->set('relatedName', null);
            }
        }

        $createdById = $entity->get('createdById');
        $canReadCreatedByName = false;
        $isSystemCreatedBy = false;

        if (is_string($createdById) && $createdById !== '') {
            $isSelfCreatedBy = $user->hasId() && !$user->isSystem() && $createdById === $user->getId();

            if ($isSelfCreatedBy) {
                $canReadCreatedByName = true;
            } elseif (!$user->isPortal() && $this->isSystemUserActor($createdById)) {
                $isSystemCreatedBy = true;
                $canReadCreatedByName = true;
            } elseif (!$this->checkActorUserRecordReadInternal($user, $createdById, $aclManager)) {
                $entity->set('createdById', null);
                $entity->set('createdByName', null);
            } elseif ($this->checkEntityNameReadInternal($user, User::ENTITY_TYPE, $aclManager)) {
                $canReadCreatedByName = true;
            } else {
                $entity->set('createdByName', null);
            }
        } elseif (
            $user->isSuperAdmin() &&
            $user->isEffectiveAdmin() &&
            !$user->isPortal() &&
            $aclManager->getLevel($user, User::ENTITY_TYPE, Table::ACTION_READ) === Table::LEVEL_ALL &&
            $this->checkEntityNameReadInternal($user, User::ENTITY_TYPE, $aclManager)
        ) {
            $canReadCreatedByName = true;
        } else {
            $entity->set('createdByName', null);
        }

        if (!$rawData instanceof stdClass) {
            return;
        }

        $data = ObjectUtil::clone($rawData);
        $dataModified = false;

        if (property_exists($data, 'relatedName')) {
            $dataEntityType = $data->entityType ?? null;
            $relatedNameScope = null;

            if (is_string($relatedType) && $relatedType !== '' && $relatedType !== Note::ENTITY_TYPE) {
                $relatedNameScope = $relatedType;
            } elseif (is_string($dataEntityType) && $dataEntityType !== '' && $dataEntityType !== Note::ENTITY_TYPE) {
                $relatedNameScope = $dataEntityType;
            }

            $canReadDataRelatedName =
                $relatedNameScope !== null &&
                $this->checkEntityNameReadInternal($user, $relatedNameScope, $aclManager);

            if (
                $canReadDataRelatedName &&
                is_string($dataEntityType) &&
                $dataEntityType !== '' &&
                $dataEntityType !== Note::ENTITY_TYPE &&
                $dataEntityType !== $relatedNameScope
            ) {
                $canReadDataRelatedName = $this->checkEntityNameReadInternal($user, $dataEntityType, $aclManager);
            }

            if (!$canReadDataRelatedName) {
                unset($data->relatedName);
                $dataModified = true;
            }
        }

        if (!$canReadCreatedByName && property_exists($data, 'createdByName')) {
            unset($data->createdByName);
            $dataModified = true;
        }

        if (property_exists($data, 'userName') || property_exists($data, 'userId')) {
            $dataUserId = $data->userId ?? null;

            if (is_string($dataUserId) && $dataUserId !== '') {
                $isSelfDataUser = $user->hasId() && !$user->isSystem() && $dataUserId === $user->getId();

                if ($isSelfDataUser || (!$user->isPortal() && $this->isSystemUserActor($dataUserId))) {
                    // Self and CRM system actors retain userId and userName.
                } elseif (!$this->checkActorUserRecordReadInternal($user, $dataUserId, $aclManager)) {
                    if (property_exists($data, 'userId')) {
                        unset($data->userId);
                        $dataModified = true;
                    }

                    if (property_exists($data, 'userName')) {
                        unset($data->userName);
                        $dataModified = true;
                    }
                } elseif (
                    property_exists($data, 'userName') &&
                    !$this->checkEntityNameReadInternal($user, User::ENTITY_TYPE, $aclManager)
                ) {
                    unset($data->userName);
                    $dataModified = true;
                }
            } else {
                $hadDataUserIdProp = property_exists($data, 'userId');

                if ($hadDataUserIdProp) {
                    unset($data->userId);
                    $dataModified = true;
                }

                $allowSystemFallbackUserName =
                    $isSystemCreatedBy &&
                    !$hadDataUserIdProp &&
                    $entity->getType() !== Notification::TYPE_EMAIL_RECEIVED &&
                    !$this->isEmailReceivedGroup($entity);

                if (property_exists($data, 'userName') && !$allowSystemFallbackUserName) {
                    unset($data->userName);
                    $dataModified = true;
                }
            }
        }

        if (property_exists($data, 'entityName')) {
            $dataEntityType = $data->entityType ?? null;
            $entityNameScope = is_string($dataEntityType) && $dataEntityType !== ''
                ? $dataEntityType
                : (is_string($relatedParentType) && $relatedParentType !== '' ? $relatedParentType : null);

            $canReadEntityName = $entityNameScope !== null &&
                $this->checkEntityNameReadInternal($user, $entityNameScope, $aclManager);

            if (!$canReadEntityName || !$canReadRelatedParentName) {
                unset($data->entityName);
                $dataModified = true;
            }
        }

        if (property_exists($data, 'emailName')) {
            if (!$this->checkEntityNameReadInternal($user, Email::ENTITY_TYPE, $aclManager)) {
                unset($data->emailName);
                $dataModified = true;
            }
        }

        if (
            property_exists($data, 'personEntityName') ||
            property_exists($data, 'personEntityType') ||
            property_exists($data, 'personEntityId')
        ) {
            $personType = $data->personEntityType ?? null;
            $personId = $data->personEntityId ?? null;
            $canReadPerson =
                $this->canReadEmailFromInternal($user, $aclManager) &&
                is_string($personType) &&
                $personType !== '' &&
                is_string($personId) &&
                $personId !== '' &&
                $this->canReadPersonEntityInternal($user, $personType, $personId, $aclManager);

            if (!$canReadPerson) {
                unset($data->personEntityName, $data->personEntityType, $data->personEntityId);
                $dataModified = true;
            }
        }

        if (property_exists($data, 'fromString')) {
            if (!$this->canReadEmailFromInternal($user, $aclManager)) {
                unset($data->fromString);
                $dataModified = true;
            }
        }

        if ($dataModified) {
            $entity->set('data', $data);
        }
    }

    public function isNoteNotification(Notification $notification): bool
    {
        $relatedType = $notification->get(Notification::ATTR_RELATED_TYPE);

        if ($relatedType === Note::ENTITY_TYPE) {
            return true;
        }

        return in_array($notification->getType(), [
            Notification::TYPE_NOTE,
            Notification::TYPE_MENTION_IN_POST,
            Notification::TYPE_USER_REACTION,
        ], true);
    }

    public function getNoteId(Notification $notification): ?string
    {
        $relatedType = $notification->get(Notification::ATTR_RELATED_TYPE);
        $relatedId = $notification->get(Notification::ATTR_RELATED_ID);

        if ($relatedType === Note::ENTITY_TYPE && is_string($relatedId) && $relatedId !== '') {
            return $relatedId;
        }

        $data = $notification->getData();
        $noteId = $data !== null ? ($data->noteId ?? null) : null;

        return is_string($noteId) && $noteId !== '' ? $noteId : null;
    }

    /**
     * Returns true only when the notification references a Note whose DB row is genuinely missing.
     */
    public function isNoteMissing(Notification $notification): bool
    {
        if (!$this->isNoteNotification($notification)) {
            return false;
        }

        $noteId = $this->getNoteId($notification);

        if ($noteId === null) {
            return false;
        }

        return $this->loadNote($noteId) === null;
    }

    private function checkEntityRemoved(User $user, Notification $notification, AclManager $aclManager): bool
    {
        if (
            $this->isEmailReceivedGroup($notification) &&
            !$this->checkScopeReadInternal($user, Email::ENTITY_TYPE, $aclManager)
        ) {
            return false;
        }

        $checkedAny = false;

        $data = $notification->getData();
        $dataEntityType = $data !== null ? ($data->entityType ?? null) : null;
        $dataEntityId = $data !== null ? ($data->entityId ?? null) : null;
        $hasDataEntityType = is_string($dataEntityType) && $dataEntityType !== '';
        $hasDataEntityId = is_string($dataEntityId) && $dataEntityId !== '';

        if (!$hasDataEntityType && $hasDataEntityId) {
            return false;
        }

        if ($hasDataEntityType) {
            $checkedAny = true;

            if (!$this->checkRemovedTargetReadInternal($user, $dataEntityType, $hasDataEntityId ? $dataEntityId : null, $aclManager)) {
                return false;
            }
        }

        $relatedType = $notification->get(Notification::ATTR_RELATED_TYPE);
        $relatedId = $notification->get(Notification::ATTR_RELATED_ID);
        $hasRelatedType = is_string($relatedType) && $relatedType !== '';
        $hasRelatedId = is_string($relatedId) && $relatedId !== '';

        if (!$hasRelatedType && $hasRelatedId) {
            return false;
        }

        if ($hasRelatedType) {
            $checkedAny = true;

            if (!$this->checkRemovedTargetReadInternal($user, $relatedType, $hasRelatedId ? $relatedId : null, $aclManager)) {
                return false;
            }
        }

        $relatedParentType = $notification->get(Notification::ATTR_RELATED_PARENT_TYPE);
        $relatedParentId = $notification->get(Notification::ATTR_RELATED_PARENT_ID);
        $hasRelatedParentType = is_string($relatedParentType) && $relatedParentType !== '';
        $hasRelatedParentId = is_string($relatedParentId) && $relatedParentId !== '';

        if (!$hasRelatedParentType && $hasRelatedParentId) {
            return false;
        }

        if ($hasRelatedParentType) {
            $checkedAny = true;

            if (!$this->checkRemovedTargetReadInternal($user, $relatedParentType, $hasRelatedParentId ? $relatedParentId : null, $aclManager)) {
                return false;
            }
        }

        $dataEmailId = $data !== null ? ($data->emailId ?? null) : null;

        if (is_string($dataEmailId) && $dataEmailId !== '') {
            $checkedAny = true;

            if (!$this->checkRemovedTargetReadInternal($user, Email::ENTITY_TYPE, $dataEmailId, $aclManager)) {
                return false;
            }
        }

        return $checkedAny;
    }

    private function checkRemovedTargetReadInternal(
        User $user,
        string $entityType,
        ?string $entityId,
        AclManager $aclManager,
    ): bool {
        if (!$this->checkScopeReadInternal($user, $entityType, $aclManager)) {
            return false;
        }

        if ($entityId === null || $entityId === '') {
            return $this->canReadMissingRemovedTargetInternal($user, $entityType, $aclManager);
        }

        $contextKey = $this->getContextKey($user, $aclManager);
        $cacheKey = $contextKey . ':' . $entityType . ':' . $entityId;

        if (array_key_exists($cacheKey, $this->removedEntityReadCache)) {
            return $this->removedEntityReadCache[$cacheKey];
        }

        if (!$this->entityManager->hasRepository($entityType)) {
            $this->removedEntityReadCache[$cacheKey] = false;

            return false;
        }

        $repository = $this->entityManager->getRepository($entityType);

        if (!$repository instanceof RDBRepository) {
            $allowed = $this->canReadMissingRemovedTargetInternal($user, $entityType, $aclManager);
            $this->removedEntityReadCache[$cacheKey] = $allowed;

            return $allowed;
        }

        $softDeleted = $this->loadEntityIncludingDeleted($entityType, $entityId);

        if ($softDeleted !== null) {
            $allowed = $aclManager->tryCheck($user, $softDeleted, Table::ACTION_READ);
            $this->removedEntityReadCache[$cacheKey] = $allowed;

            return $allowed;
        }

        $allowed = $this->canReadMissingRemovedTargetInternal($user, $entityType, $aclManager);
        $this->removedEntityReadCache[$cacheKey] = $allowed;

        return $allowed;
    }

    private function canReadMissingRemovedTargetInternal(
        User $user,
        string $entityType,
        AclManager $aclManager,
    ): bool {
        if (!$aclManager->checkReadAll($user, $entityType)) {
            return false;
        }

        if ($user->isSuperAdmin() && $user->isEffectiveAdmin() && !$user->isPortal()) {
            return true;
        }

        if ($entityType === User::ENTITY_TYPE) {
            return false;
        }

        if ($this->hasMandatoryAccessControlFilter($entityType)) {
            return false;
        }

        $allFilterKey = $user->isPortal() ? 'portalAll' : 'all';

        if (!empty($this->metadata->get(['selectDefs', $entityType, 'accessControlFilterClassNameMap', $allFilterKey]))) {
            return false;
        }

        $resolverKey = $user->isPortal()
            ? 'portalAccessControlFilterResolverClassName'
            : 'accessControlFilterResolverClassName';

        if (!empty($this->metadata->get(['selectDefs', $entityType, $resolverKey]))) {
            return false;
        }

        $checkerKey = $user->isPortal() ? 'portalAccessCheckerClassName' : 'accessCheckerClassName';

        if (!empty($this->metadata->get(['aclDefs', $entityType, $checkerKey]))) {
            return false;
        }

        return true;
    }

    private function hasMandatoryAccessControlFilter(string $entityType): bool
    {
        return (bool) $this->metadata->get([
            'selectDefs',
            $entityType,
            'accessControlFilterClassNameMap',
            'mandatory',
        ]);
    }

    private function checkNoteNotification(User $user, Notification $notification, AclManager $aclManager): bool
    {
        if (
            $this->isEmailReceivedGroup($notification) &&
            !$this->checkScopeReadInternal($user, Email::ENTITY_TYPE, $aclManager)
        ) {
            return false;
        }

        $relatedType = $notification->get(Notification::ATTR_RELATED_TYPE);
        $relatedId = $notification->get(Notification::ATTR_RELATED_ID);
        $hasRelatedType = is_string($relatedType) && $relatedType !== '';
        $hasRelatedId = is_string($relatedId) && $relatedId !== '';

        if ($hasRelatedType !== $hasRelatedId) {
            return false;
        }

        $noteId = $this->getNoteId($notification);

        if ($noteId === null) {
            return false;
        }

        $note = $this->loadNote($noteId);

        if ($note === null) {
            return false;
        }

        if (!$this->checkNoteInternal($user, $note, $aclManager)) {
            return false;
        }

        if ($hasRelatedType && $hasRelatedId && $relatedType !== Note::ENTITY_TYPE) {
            if (!$this->checkEntityReadInternal($user, $relatedType, $relatedId, $aclManager)) {
                return false;
            }
        }

        $relatedParentType = $notification->get(Notification::ATTR_RELATED_PARENT_TYPE);
        $relatedParentId = $notification->get(Notification::ATTR_RELATED_PARENT_ID);
        $hasRelatedParentType = is_string($relatedParentType) && $relatedParentType !== '';
        $hasRelatedParentId = is_string($relatedParentId) && $relatedParentId !== '';

        if ($hasRelatedParentType !== $hasRelatedParentId) {
            return false;
        }

        if ($hasRelatedParentType && $hasRelatedParentId) {
            if ($this->metadata->get(['scopes', $relatedParentType, 'stream'])) {
                if (!$this->checkParentStreamInternal($user, $relatedParentType, $relatedParentId, $aclManager)) {
                    return false;
                }
            } elseif (!$this->checkEntityReadInternal($user, $relatedParentType, $relatedParentId, $aclManager)) {
                return false;
            }
        }

        $data = $notification->getData();
        $dataEntityType = $data !== null ? ($data->entityType ?? null) : null;
        $dataEntityId = $data !== null ? ($data->entityId ?? null) : null;
        $hasDataEntityType = is_string($dataEntityType) && $dataEntityType !== '';
        $hasDataEntityId = is_string($dataEntityId) && $dataEntityId !== '';

        if ($hasDataEntityType !== $hasDataEntityId) {
            return false;
        }

        if ($hasDataEntityType && $hasDataEntityId) {
            if (!$this->checkEntityReadInternal($user, $dataEntityType, $dataEntityId, $aclManager)) {
                return false;
            }
        }

        $dataEmailId = $data !== null ? ($data->emailId ?? null) : null;

        if (is_string($dataEmailId) && $dataEmailId !== '') {
            if (
                !$this->checkScopeReadInternal($user, Email::ENTITY_TYPE, $aclManager) ||
                !$this->checkEntityReadInternal($user, Email::ENTITY_TYPE, $dataEmailId, $aclManager)
            ) {
                return false;
            }
        }

        return true;
    }

    private function checkOtherNotification(User $user, Notification $notification, AclManager $aclManager): bool
    {
        $checkedAny = false;
        $type = $notification->getType();

        $relatedType = $notification->get(Notification::ATTR_RELATED_TYPE);
        $relatedId = $notification->get(Notification::ATTR_RELATED_ID);
        $hasRelatedType = is_string($relatedType) && $relatedType !== '';
        $hasRelatedId = is_string($relatedId) && $relatedId !== '';

        if ($hasRelatedType !== $hasRelatedId) {
            return false;
        }

        if ($hasRelatedType && $hasRelatedId) {
            $checkedAny = true;

            if (!$this->checkEntityReadInternal($user, $relatedType, $relatedId, $aclManager)) {
                return false;
            }
        }

        $data = $notification->getData();
        $dataEntityType = $data !== null ? ($data->entityType ?? null) : null;
        $dataEntityId = $data !== null ? ($data->entityId ?? null) : null;
        $hasDataEntityType = is_string($dataEntityType) && $dataEntityType !== '';
        $hasDataEntityId = is_string($dataEntityId) && $dataEntityId !== '';

        if ($hasDataEntityType !== $hasDataEntityId) {
            return false;
        }

        if ($hasDataEntityType && $hasDataEntityId) {
            $checkedAny = true;

            if (!$this->checkEntityReadInternal($user, $dataEntityType, $dataEntityId, $aclManager)) {
                return false;
            }
        }

        $dataEmailId = $data !== null ? ($data->emailId ?? null) : null;
        $hasDataEmailId = is_string($dataEmailId) && $dataEmailId !== '';

        if ($hasDataEmailId) {
            $checkedAny = true;

            if (
                !$this->checkScopeReadInternal($user, Email::ENTITY_TYPE, $aclManager) ||
                !$this->checkEntityReadInternal($user, Email::ENTITY_TYPE, $dataEmailId, $aclManager)
            ) {
                return false;
            }
        }

        if (
            in_array($type, [Notification::TYPE_EMAIL_RECEIVED, 'EmailInbox'], true) ||
            $this->isEmailReceivedGroup($notification)
        ) {
            if (!$this->checkScopeReadInternal($user, Email::ENTITY_TYPE, $aclManager)) {
                return false;
            }

            $checkedEmail =
                ($relatedType === Email::ENTITY_TYPE && $hasRelatedId) ||
                $hasDataEmailId;

            if (!$checkedEmail) {
                return false;
            }
        }

        $relatedParentType = $notification->get(Notification::ATTR_RELATED_PARENT_TYPE);
        $relatedParentId = $notification->get(Notification::ATTR_RELATED_PARENT_ID);
        $hasRelatedParentType = is_string($relatedParentType) && $relatedParentType !== '';
        $hasRelatedParentId = is_string($relatedParentId) && $relatedParentId !== '';

        if ($hasRelatedParentType !== $hasRelatedParentId) {
            return false;
        }

        if ($hasRelatedParentType && $hasRelatedParentId) {
            $checkedAny = true;

            if (!$this->checkEntityReadInternal($user, $relatedParentType, $relatedParentId, $aclManager)) {
                return false;
            }
        }

        if (!$checkedAny && is_string($type) && in_array($type, self::ENTITY_BOUND_TYPES, true)) {
            return false;
        }

        return true;
    }

    private function isEmailReceivedGroup(Notification $notification): bool
    {
        $groupType = $notification->getGroupType() ?? $notification->get('groupType');

        return $groupType === Notification::GROUP_TYPE_EMAIL_RECEIVED;
    }

    private function checkNoteInternal(User $user, Note $note, AclManager $aclManager): bool
    {
        $cacheKey = $note->hasId() ?
            $this->getContextKey($user, $aclManager) . ':' . $note->getId() :
            null;

        if ($cacheKey !== null && array_key_exists($cacheKey, $this->noteAccessCache)) {
            return $this->noteAccessCache[$cacheKey];
        }

        $allowed = $this->evaluateNoteAccess($user, $note, $aclManager);

        if ($cacheKey !== null) {
            $this->noteAccessCache[$cacheKey] = $allowed;
        }

        return $allowed;
    }

    private function evaluateNoteAccess(User $user, Note $note, AclManager $aclManager): bool
    {
        if ($user->isPortal() && $note->isInternal()) {
            return false;
        }

        $relatedType = $note->getRelatedType();
        $relatedId = $note->getRelatedId();
        $hasRelatedType = $relatedType !== null && $relatedType !== '';
        $hasRelatedId = $relatedId !== null && $relatedId !== '';

        if ($hasRelatedType !== $hasRelatedId) {
            return false;
        }

        if ($hasRelatedType && $hasRelatedId) {
            if (!$this->checkEntityReadInternal($user, $relatedType, $relatedId, $aclManager)) {
                return false;
            }
        }

        $noteType = $note->getType();
        $isExplicitEmailType = in_array($noteType, [Note::TYPE_EMAIL_SENT, Note::TYPE_EMAIL_RECEIVED], true);
        $dataEmailId = $note->getData()->emailId ?? null;
        $hasDataEmailId = is_string($dataEmailId) && $dataEmailId !== '';

        if ($hasDataEmailId) {
            if (!$this->checkEntityReadInternal($user, Email::ENTITY_TYPE, $dataEmailId, $aclManager)) {
                return false;
            }
        }

        if ($isExplicitEmailType || $relatedType === Email::ENTITY_TYPE) {
            if (!$this->checkScopeReadInternal($user, Email::ENTITY_TYPE, $aclManager)) {
                return false;
            }

            $hasVerifiedEmailId =
                ($relatedType === Email::ENTITY_TYPE && $hasRelatedId) ||
                $hasDataEmailId;

            if (
                !$hasVerifiedEmailId &&
                !(
                    $user->isEffectiveAdmin() &&
                    !$user->isPortal() &&
                    $aclManager->getLevel($user, Email::ENTITY_TYPE, Table::ACTION_READ) === Table::LEVEL_ALL
                )
            ) {
                return false;
            }
        }

        $parentType = $note->getParentType();
        $parentId = $note->getParentId();
        $hasParentType = $parentType !== null && $parentType !== '';
        $hasParentId = $parentId !== null && $parentId !== '';

        if ($hasParentType !== $hasParentId) {
            return false;
        }

        if ($hasParentType && $hasParentId) {
            if (!$this->checkParentStreamInternal($user, $parentType, $parentId, $aclManager)) {
                return false;
            }

            // Parent stream, related entity, and email-backed references already verified using cached entities;
            // checking scope-level Note read avoids redundant uncached $note->getParent()/$note->getRelated() queries.
            return $this->checkScopeReadInternal($user, Note::ENTITY_TYPE, $aclManager);
        }

        return $aclManager->tryCheck($user, $note, Table::ACTION_READ);
    }

    private function checkParentStreamInternal(
        User $user,
        string $parentType,
        string $parentId,
        AclManager $aclManager,
    ): bool {
        $contextKey = $this->getContextKey($user, $aclManager);
        $key = $contextKey . ':' . $parentType . ':' . $parentId;

        if (array_key_exists($key, $this->parentStreamCache)) {
            return $this->parentStreamCache[$key];
        }

        $scopeKey = $contextKey . ':' . $parentType;

        if (
            (array_key_exists($scopeKey, $this->scopeReadCache) && !$this->scopeReadCache[$scopeKey]) ||
            !$this->metadata->get(['scopes', $parentType, 'stream']) ||
            !$this->entityManager->hasRepository($parentType)
        ) {
            $this->parentStreamCache[$key] = false;

            return false;
        }

        $parent = $this->loadEntity($parentType, $parentId);

        if ($parent === null) {
            $this->parentStreamCache[$key] = false;

            return false;
        }

        if (!array_key_exists($key, $this->entityReadCache)) {
            $this->entityReadCache[$key] = $aclManager->tryCheck($user, $parent, Table::ACTION_READ);
        }

        $allowed =
            $this->entityReadCache[$key] &&
            $aclManager->tryCheck($user, $parent, Table::ACTION_STREAM);

        $this->parentStreamCache[$key] = $allowed;

        return $allowed;
    }

    private function checkEntityReadInternal(
        User $user,
        string $entityType,
        string $entityId,
        AclManager $aclManager,
    ): bool {
        $contextKey = $this->getContextKey($user, $aclManager);
        $key = $contextKey . ':' . $entityType . ':' . $entityId;

        if (array_key_exists($key, $this->entityReadCache)) {
            return $this->entityReadCache[$key];
        }

        $scopeKey = $contextKey . ':' . $entityType;

        if (
            (array_key_exists($scopeKey, $this->scopeReadCache) && !$this->scopeReadCache[$scopeKey]) ||
            !$this->entityManager->hasRepository($entityType)
        ) {
            $this->entityReadCache[$key] = false;

            return false;
        }

        $entity = $this->loadEntity($entityType, $entityId);

        $allowed =
            $entity !== null &&
            $aclManager->tryCheck($user, $entity, Table::ACTION_READ);

        $this->entityReadCache[$key] = $allowed;

        return $allowed;
    }

    private function checkScopeReadInternal(User $user, string $scope, AclManager $aclManager): bool
    {
        $key = $this->getContextKey($user, $aclManager) . ':' . $scope;

        if (array_key_exists($key, $this->scopeReadCache)) {
            return $this->scopeReadCache[$key];
        }

        $allowed = $aclManager->tryCheck($user, $scope, Table::ACTION_READ);

        $this->scopeReadCache[$key] = $allowed;

        return $allowed;
    }

    private function checkFieldReadInternal(
        User $user,
        string $scope,
        string $field,
        AclManager $aclManager,
    ): bool {
        $key = $this->getContextKey($user, $aclManager) . ':' . $scope . ':' . $field;

        if (array_key_exists($key, $this->fieldReadCache)) {
            return $this->fieldReadCache[$key];
        }

        $allowed =
            $this->checkScopeReadInternal($user, $scope, $aclManager) &&
            $aclManager->checkField($user, $scope, $field) &&
            !in_array($field, $this->getScopeForbiddenFieldListInternal($user, $scope, $aclManager), true) &&
            !in_array($field, $this->getScopeForbiddenAttributeListInternal($user, $scope, $aclManager), true);

        $this->fieldReadCache[$key] = $allowed;

        return $allowed;
    }

    private function checkEntityNameReadInternal(
        User $user,
        string $scope,
        AclManager $aclManager,
    ): bool {
        if (!$this->checkFieldReadInternal($user, $scope, Field::NAME, $aclManager)) {
            return false;
        }

        if ($scope === Email::ENTITY_TYPE) {
            return $this->checkFieldReadInternal($user, Email::ENTITY_TYPE, 'subject', $aclManager);
        }

        $forbiddenFields = $this->getScopeForbiddenFieldListInternal($user, $scope, $aclManager);
        $forbiddenAttrs = $this->getScopeForbiddenAttributeListInternal($user, $scope, $aclManager);
        $forbiddenLinks = $this->getScopeForbiddenLinkListInternal($user, $scope, $aclManager);

        $nameFieldType = $this->metadata->get(['entityDefs', $scope, 'fields', Field::NAME, 'type']);

        if ($nameFieldType === 'personName' || in_array($scope, [User::ENTITY_TYPE, 'Contact', 'Lead', 'Target'], true)) {
            $requiredParts = ['firstName', 'lastName'];
            $personNameFormat = $this->config?->get('personNameFormat');

            if (!in_array($personNameFormat, ['firstLast', 'lastFirst'], true)) {
                $requiredParts[] = 'middleName';
            }

            foreach ($requiredParts as $part) {
                if (
                    !$this->checkFieldReadInternal($user, $scope, $part, $aclManager) ||
                    in_array($part, $forbiddenFields, true) ||
                    in_array($part, $forbiddenAttrs, true)
                ) {
                    return false;
                }
            }
        }

        /** @var array<string, true> $dependees */
        $dependees = [];
        $metaDependees = $this->metadata->get(['entityDefs', $scope, 'fields', Field::NAME, 'dependeeAttributeList']);

        if (is_array($metaDependees)) {
            foreach ($metaDependees as $dep) {
                if (is_string($dep) && $dep !== '') {
                    $dependees[$dep] = true;
                }
            }
        }

        $defs = $this->entityManager->getDefs();

        if ($defs->hasEntity($scope)) {
            $entityDefs = $defs->getEntity($scope);

            if ($entityDefs->hasAttribute(Field::NAME)) {
                $depList = $entityDefs->getAttribute(Field::NAME)->getParam(AttributeParam::DEPENDEE_ATTRIBUTE_LIST);

                if (is_array($depList)) {
                    foreach ($depList as $dep) {
                        if (is_string($dep) && $dep !== '') {
                            $dependees[$dep] = true;
                        }
                    }
                }
            }
        }

        if ($scope === 'Lead') {
            $dependees['emailAddress'] = true;
            $dependees['phoneNumber'] = true;
            $dependees['accountName'] = true;
        } elseif ($scope === User::ENTITY_TYPE) {
            $dependees['userName'] = true;
        }

        foreach (array_keys($dependees) as $dep) {
            if (
                !$this->checkFieldReadInternal($user, $scope, $dep, $aclManager) ||
                in_array($dep, $forbiddenFields, true) ||
                in_array($dep, $forbiddenAttrs, true)
            ) {
                return false;
            }

            if ($dep === 'emailAddress') {
                if (
                    in_array('emailAddressData', $forbiddenFields, true) ||
                    in_array('emailAddressData', $forbiddenAttrs, true) ||
                    in_array('emailAddresses', $forbiddenFields, true) ||
                    in_array('emailAddresses', $forbiddenAttrs, true) ||
                    in_array('emailAddresses', $forbiddenLinks, true)
                ) {
                    return false;
                }
            }

            if ($dep === 'phoneNumber') {
                if (
                    in_array('phoneNumberData', $forbiddenFields, true) ||
                    in_array('phoneNumberData', $forbiddenAttrs, true) ||
                    in_array('phoneNumbers', $forbiddenFields, true) ||
                    in_array('phoneNumbers', $forbiddenAttrs, true) ||
                    in_array('phoneNumbers', $forbiddenLinks, true)
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    private function canReadEmailFromInternal(User $user, AclManager $aclManager): bool
    {
        if (!$this->checkScopeReadInternal($user, Email::ENTITY_TYPE, $aclManager)) {
            return false;
        }

        $forbiddenFields = $this->getScopeForbiddenFieldListInternal($user, Email::ENTITY_TYPE, $aclManager);
        $forbiddenAttrs = $this->getScopeForbiddenAttributeListInternal($user, Email::ENTITY_TYPE, $aclManager);
        $forbiddenLinks = $this->getScopeForbiddenLinkListInternal($user, Email::ENTITY_TYPE, $aclManager);

        if (in_array('fromEmailAddress', $forbiddenLinks, true)) {
            return false;
        }

        foreach ([
            'from',
            'fromString',
            'fromName',
            'fromAddress',
            'fromEmailAddress',
            'fromEmailAddressId',
            'fromEmailAddressName',
        ] as $field) {
            if (
                in_array($field, $forbiddenFields, true) ||
                in_array($field, $forbiddenAttrs, true)
            ) {
                return false;
            }
        }

        return $this->checkFieldReadInternal($user, Email::ENTITY_TYPE, 'from', $aclManager) &&
            $this->checkFieldReadInternal($user, Email::ENTITY_TYPE, 'fromString', $aclManager) &&
            $this->checkFieldReadInternal($user, Email::ENTITY_TYPE, 'fromName', $aclManager);
    }

    private function canReadPersonEntityInternal(
        User $user,
        string $entityType,
        string $entityId,
        AclManager $aclManager,
    ): bool {
        if (
            !$this->checkScopeReadInternal($user, $entityType, $aclManager) ||
            !$this->checkEntityReadInternal($user, $entityType, $entityId, $aclManager) ||
            !$this->checkEntityNameReadInternal($user, $entityType, $aclManager)
        ) {
            return false;
        }

        $forbiddenFields = $this->getScopeForbiddenFieldListInternal($user, $entityType, $aclManager);
        $forbiddenAttrs = $this->getScopeForbiddenAttributeListInternal($user, $entityType, $aclManager);
        $forbiddenLinks = $this->getScopeForbiddenLinkListInternal($user, $entityType, $aclManager);

        if (in_array('emailAddresses', $forbiddenLinks, true)) {
            return false;
        }

        foreach (['emailAddress', 'emailAddressData', 'emailAddresses'] as $field) {
            if (
                in_array($field, $forbiddenFields, true) ||
                in_array($field, $forbiddenAttrs, true)
            ) {
                return false;
            }
        }

        return $this->checkFieldReadInternal($user, $entityType, 'emailAddress', $aclManager);
    }

    private function isSystemUserActor(string $userId): bool
    {
        $systemUserId = $this->config?->get('systemUserId');

        if (is_string($systemUserId) && $systemUserId !== '' && $userId === $systemUserId) {
            return true;
        }

        $key = User::ENTITY_TYPE . ':' . $userId;

        if (array_key_exists($key, $this->deletedEntityCache)) {
            $cached = $this->deletedEntityCache[$key];

            return $cached instanceof User &&
                ($cached->isSystem() || $cached->getType() === User::TYPE_SYSTEM);
        }

        if (array_key_exists($key, $this->entityCache)) {
            $cached = $this->entityCache[$key];

            if ($cached instanceof User) {
                return $cached->isSystem() || $cached->getType() === User::TYPE_SYSTEM;
            }
        }

        $loaded = $this->loadEntityIncludingDeleted(User::ENTITY_TYPE, $userId);

        return $loaded instanceof User &&
            ($loaded->isSystem() || $loaded->getType() === User::TYPE_SYSTEM);
    }

    private function loadEntityIncludingDeleted(string $entityType, string $entityId): ?Entity
    {
        $key = $entityType . ':' . $entityId;

        if (array_key_exists($key, $this->deletedEntityCache)) {
            return $this->deletedEntityCache[$key];
        }

        if (isset($this->entityCache[$key])) {
            $this->deletedEntityCache[$key] = $this->entityCache[$key];

            return $this->deletedEntityCache[$key];
        }

        if (!$this->entityManager->hasRepository($entityType)) {
            $this->deletedEntityCache[$key] = null;

            return null;
        }

        $repository = $this->entityManager->getRepository($entityType);

        if ($repository instanceof RDBRepository) {
            $entity = $repository
                ->clone(
                    SelectBuilder::create()
                        ->from($entityType)
                        ->where([Attribute::ID => $entityId])
                        ->withDeleted()
                        ->build()
                )
                ->findOne();

            $this->deletedEntityCache[$key] = $entity;

            if ($entity !== null && !(bool) $entity->get('deleted')) {
                $this->entityCache[$key] = $entity;
            } elseif (!array_key_exists($key, $this->entityCache)) {
                $this->entityCache[$key] = null;
            }

            return $entity;
        }

        $entity = $this->entityManager->getEntityById($entityType, $entityId);
        $this->deletedEntityCache[$key] = $entity;

        if (!array_key_exists($key, $this->entityCache)) {
            $this->entityCache[$key] = $entity;
        }

        return $entity;
    }

    /**
     * @param array<string, array<string, true>> $idsByType
     */
    private function collectDeletedEntityIdForPrefetch(array &$idsByType, string $entityType, string $entityId): void
    {
        $key = $entityType . ':' . $entityId;

        if (array_key_exists($key, $this->deletedEntityCache)) {
            return;
        }

        if (isset($this->entityCache[$key])) {
            $this->deletedEntityCache[$key] = $this->entityCache[$key];

            return;
        }

        if (!$this->entityManager->hasRepository($entityType)) {
            $this->deletedEntityCache[$key] = null;

            if (!array_key_exists($key, $this->entityCache)) {
                $this->entityCache[$key] = null;
            }

            return;
        }

        $idsByType[$entityType][$entityId] = true;
    }

    /**
     * @param array<string, array<string, true>> $idsByType
     */
    private function prefetchDeletedEntitiesByTypeMap(array $idsByType): void
    {
        foreach ($idsByType as $entityType => $idMap) {
            $ids = array_map(strval(...), array_keys($idMap));

            if ($ids === []) {
                continue;
            }

            if (!$this->entityManager->hasRepository($entityType)) {
                foreach ($ids as $id) {
                    $key = $entityType . ':' . $id;
                    $this->deletedEntityCache[$key] = null;

                    if (!array_key_exists($key, $this->entityCache)) {
                        $this->entityCache[$key] = null;
                    }
                }

                continue;
            }

            $repository = $this->entityManager->getRepository($entityType);

            if (!$repository instanceof RDBRepository) {
                continue;
            }

            foreach (array_chunk($ids, self::PREFETCH_CHUNK_SIZE) as $chunk) {
                $query = SelectBuilder::create()
                    ->from($entityType)
                    ->where([Attribute::ID => $chunk])
                    ->withDeleted()
                    ->build();

                $collection = $repository->clone($query)->find();

                foreach ($chunk as $id) {
                    $key = $entityType . ':' . $id;
                    $this->deletedEntityCache[$key] = null;

                    if (!array_key_exists($key, $this->entityCache)) {
                        $this->entityCache[$key] = null;
                    }
                }

                foreach ($collection as $entity) {
                    if ($entity->hasId()) {
                        $key = $entityType . ':' . $entity->getId();
                        $this->deletedEntityCache[$key] = $entity;

                        if (!(bool) $entity->get('deleted')) {
                            $this->entityCache[$key] = $entity;
                        }
                    }
                }
            }
        }
    }

    private function loadNote(string $noteId): ?Note
    {
        $entity = $this->loadEntity(Note::ENTITY_TYPE, $noteId);

        return $entity instanceof Note ? $entity : null;
    }

    private function loadEntity(string $entityType, string $entityId): ?Entity
    {
        $key = $entityType . ':' . $entityId;

        if (!array_key_exists($key, $this->entityCache)) {
            if (!$this->entityManager->hasRepository($entityType)) {
                $this->entityCache[$key] = null;
            } else {
                $this->entityCache[$key] = $this->entityManager->getEntityById($entityType, $entityId);
            }
        }

        return $this->entityCache[$key];
    }

    /**
     * @param array<string, array<string, true>> $idsByType
     */
    private function collectEntityIdForPrefetch(array &$idsByType, string $entityType, string $entityId): void
    {
        $key = $entityType . ':' . $entityId;

        if (array_key_exists($key, $this->entityCache)) {
            return;
        }

        if (!$this->entityManager->hasRepository($entityType)) {
            $this->entityCache[$key] = null;

            return;
        }

        $idsByType[$entityType][$entityId] = true;
    }

    /**
     * @param array<string, array<string, true>> $idsByType
     */
    private function prefetchEntitiesByTypeMap(array $idsByType): void
    {
        foreach ($idsByType as $entityType => $idMap) {
            $ids = array_map(strval(...), array_keys($idMap));

            if ($ids === []) {
                continue;
            }

            if (!$this->entityManager->hasRepository($entityType)) {
                foreach ($ids as $id) {
                    $this->entityCache[$entityType . ':' . $id] = null;
                }

                continue;
            }

            $repository = $this->entityManager->getRepository($entityType);

            if (!$repository instanceof RDBRepository) {
                continue;
            }

            foreach (array_chunk($ids, self::PREFETCH_CHUNK_SIZE) as $chunk) {
                $collection = $repository
                    ->where([Attribute::ID => $chunk])
                    ->find();

                foreach ($chunk as $id) {
                    $this->entityCache[$entityType . ':' . $id] = null;
                }

                foreach ($collection as $entity) {
                    if ($entity->hasId()) {
                        $this->entityCache[$entityType . ':' . $entity->getId()] = $entity;
                    }
                }
            }
        }
    }

    private function resolveAclManager(User $user, ?AclManager $aclManager): ?AclManager
    {
        $resolved = $aclManager ?? $this->getAclManager($user);

        if ($resolved === null) {
            return null;
        }

        if ($user->isPortal() !== ($resolved instanceof PortalAclManager)) {
            return null;
        }

        return $resolved;
    }

    private function getAclManager(User $user): ?AclManager
    {
        $key = $this->getUserKey($user);

        if (!array_key_exists($key, $this->aclManagerCache)) {
            try {
                $this->aclManagerCache[$key] = $this->userAclManagerProvider->get($user);
            } catch (NotAvailable) {
                $this->aclManagerCache[$key] = null;
            }
        }

        return $this->aclManagerCache[$key];
    }

    private function getContextKey(User $user, AclManager $aclManager): string
    {
        return $this->getUserKey($user) . '#' . spl_object_id($aclManager);
    }

    private function getUserKey(User $user): string
    {
        $base = $user->hasId() ? $user->getId() : spl_object_hash($user);
        $portalId = $user->getPortalId();
        $scopes = $user->getScopes();

        if ($portalId !== null && $portalId !== '') {
            $base .= '@p:' . $portalId;
        }

        if ($scopes !== null) {
            $sorted = $scopes;
            sort($sorted);
            $base .= '@s:' . implode(',', $sorted);
        }

        return $base;
    }
}
