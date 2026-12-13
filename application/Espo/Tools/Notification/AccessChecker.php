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
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\ObjectUtil;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\User;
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
    /** @var array<string, bool> */
    private array $scopeReadCache = [];
    /** @var array<string, bool> */
    private array $entityReadCache = [];
    /** @var array<string, bool> */
    private array $parentStreamCache = [];
    /** @var array<string, bool> */
    private array $noteAccessCache = [];
    /** @var array<string, bool> */
    private array $fieldReadCache = [];
    /** @var array<string, string[]> */
    private array $forbiddenAttributesCache = [];

    public function __construct(
        private EntityManager $entityManager,
        private Metadata $metadata,
        private UserAclManagerProvider $userAclManagerProvider,
    ) {}

    public function clearCache(): void
    {
        $this->aclManagerCache = [];
        $this->entityCache = [];
        $this->scopeReadCache = [];
        $this->entityReadCache = [];
        $this->parentStreamCache = [];
        $this->noteAccessCache = [];
        $this->fieldReadCache = [];
        $this->forbiddenAttributesCache = [];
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
        /** @var array<string, true> $noteIds */
        $noteIds = [];

        foreach ($notifications as $notification) {
            if ($notification->getType() === Notification::TYPE_ENTITY_REMOVED) {
                continue;
            }

            if ($this->isNoteNotification($notification)) {
                $noteId = $this->getNoteId($notification);

                if ($noteId !== null) {
                    $noteIds[$noteId] = true;
                    $this->collectEntityIdForPrefetch($idsByType, Note::ENTITY_TYPE, $noteId);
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

            if (in_array($notification->getType(), [Notification::TYPE_EMAIL_RECEIVED, 'EmailInbox'], true)) {
                $dataEmailId = $data !== null ? ($data->emailId ?? null) : null;

                if (
                    is_string($dataEmailId) &&
                    $dataEmailId !== '' &&
                    $this->checkScopeReadInternal($user, Email::ENTITY_TYPE, $aclManager)
                ) {
                    $this->collectEntityIdForPrefetch($idsByType, Email::ENTITY_TYPE, $dataEmailId);
                }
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
        $canPrefetchUsers = null;
        /** @var array<string, array<string, true>> $idsByType */
        $idsByType = [];

        foreach ($notifications as $notification) {
            $createdById = $notification->get('createdById');

            if (
                is_string($createdById) &&
                $createdById !== '' &&
                $createdById !== $currentUserId
            ) {
                $canPrefetchUsers ??= $this->canReadActorUserNameScopeAndField($user, $aclManager);

                if ($canPrefetchUsers) {
                    $this->collectEntityIdForPrefetch($idsByType, User::ENTITY_TYPE, $createdById);
                }
            }

            $rawData = $notification->getData();

            if (!$rawData instanceof stdClass) {
                continue;
            }

            if (property_exists($rawData, 'userName')) {
                $dataUserId = $rawData->userId ?? null;

                if (
                    is_string($dataUserId) &&
                    $dataUserId !== '' &&
                    $dataUserId !== $currentUserId
                ) {
                    $canPrefetchUsers ??= $this->canReadActorUserNameScopeAndField($user, $aclManager);

                    if ($canPrefetchUsers) {
                        $this->collectEntityIdForPrefetch($idsByType, User::ENTITY_TYPE, $dataUserId);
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

        if (is_string($createdById) && $createdById !== '') {
            $canReadCreatedByName = $this->checkActorUserNameReadInternal($user, $createdById, $aclManager);
        } elseif (
            $user->isEffectiveAdmin() ||
            (
                $aclManager->getLevel($user, User::ENTITY_TYPE, Table::ACTION_READ) === Table::LEVEL_ALL &&
                $this->checkEntityNameReadInternal($user, User::ENTITY_TYPE, $aclManager)
            )
        ) {
            $canReadCreatedByName = true;
        }

        if (!$canReadCreatedByName) {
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

        if (property_exists($data, 'userName')) {
            $dataUserId = $data->userId ?? null;
            $canReadDataUserName = false;

            if (is_string($dataUserId) && $dataUserId !== '') {
                $canReadDataUserName = $this->checkActorUserNameReadInternal($user, $dataUserId, $aclManager);
            }

            if (!$canReadDataUserName) {
                unset($data->userName);
                $dataModified = true;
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
                $this->checkFieldReadInternal($user, Email::ENTITY_TYPE, 'from', $aclManager) &&
                $this->checkFieldReadInternal($user, Email::ENTITY_TYPE, 'fromName', $aclManager) &&
                is_string($personType) &&
                $personType !== '' &&
                is_string($personId) &&
                $personId !== '' &&
                $this->checkEntityReadInternal($user, $personType, $personId, $aclManager) &&
                $this->checkEntityNameReadInternal($user, $personType, $aclManager);

            if (!$canReadPerson) {
                unset($data->personEntityName, $data->personEntityType, $data->personEntityId);
                $dataModified = true;
            }
        }

        if (property_exists($data, 'fromString')) {
            $canReadFromString =
                $this->checkFieldReadInternal($user, Email::ENTITY_TYPE, 'from', $aclManager) &&
                $this->checkFieldReadInternal($user, Email::ENTITY_TYPE, 'fromString', $aclManager);

            if (!$canReadFromString) {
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
        $checkedAny = false;

        $data = $notification->getData();
        $dataEntityType = $data !== null ? ($data->entityType ?? null) : null;
        $dataEntityId = $data !== null ? ($data->entityId ?? null) : null;

        if (is_string($dataEntityType) && $dataEntityType !== '') {
            $checkedAny = true;

            if (!$this->checkRemovedTargetReadInternal($user, $dataEntityType, is_string($dataEntityId) ? $dataEntityId : null, $aclManager)) {
                return false;
            }
        }

        $relatedType = $notification->get(Notification::ATTR_RELATED_TYPE);
        $relatedId = $notification->get(Notification::ATTR_RELATED_ID);

        if (is_string($relatedType) && $relatedType !== '') {
            $checkedAny = true;

            if (!$this->checkRemovedTargetReadInternal($user, $relatedType, is_string($relatedId) ? $relatedId : null, $aclManager)) {
                return false;
            }
        }

        $relatedParentType = $notification->get(Notification::ATTR_RELATED_PARENT_TYPE);
        $relatedParentId = $notification->get(Notification::ATTR_RELATED_PARENT_ID);

        if (is_string($relatedParentType) && $relatedParentType !== '') {
            $checkedAny = true;

            if (!$this->checkRemovedTargetReadInternal($user, $relatedParentType, is_string($relatedParentId) ? $relatedParentId : null, $aclManager)) {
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
            return $this->canReadHardDeletedRemovedTarget($user, $entityType, $aclManager);
        }

        if (!$this->entityManager->hasRepository($entityType)) {
            return false;
        }

        $repository = $this->entityManager->getRepository($entityType);

        if (!$repository instanceof RDBRepository) {
            return $this->canReadHardDeletedRemovedTarget($user, $entityType, $aclManager);
        }

        $softDeleted = $repository
            ->clone(
                SelectBuilder::create()
                    ->from($entityType)
                    ->where([Attribute::ID => $entityId])
                    ->withDeleted()
                    ->build()
            )
            ->findOne();

        if ($softDeleted !== null) {
            return $aclManager->tryCheck($user, $softDeleted, Table::ACTION_READ);
        }

        return $this->canReadHardDeletedRemovedTarget($user, $entityType, $aclManager);
    }

    private function canReadHardDeletedRemovedTarget(
        User $user,
        string $entityType,
        AclManager $aclManager,
    ): bool {
        if ($user->isSuperAdmin() && $user->isEffectiveAdmin()) {
            return true;
        }

        if ($this->hasMandatoryAccessControlFilter($entityType)) {
            return false;
        }

        return $aclManager->checkReadAll($user, $entityType);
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

        $relatedParentType = $notification->get(Notification::ATTR_RELATED_PARENT_TYPE);
        $relatedParentId = $notification->get(Notification::ATTR_RELATED_PARENT_ID);

        if (is_string($relatedParentType) && $relatedParentType !== '') {
            if (!is_string($relatedParentId) || $relatedParentId === '') {
                return false;
            }

            if ($this->metadata->get(['scopes', $relatedParentType, 'stream'])) {
                if (!$this->checkParentStreamInternal($user, $relatedParentType, $relatedParentId, $aclManager)) {
                    return false;
                }
            } elseif (!$this->checkEntityReadInternal($user, $relatedParentType, $relatedParentId, $aclManager)) {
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

        if (is_string($relatedType) && $relatedType !== '') {
            if (!is_string($relatedId) || $relatedId === '') {
                return false;
            }

            $checkedAny = true;

            if (!$this->checkEntityReadInternal($user, $relatedType, $relatedId, $aclManager)) {
                return false;
            }
        }

        $data = $notification->getData();
        $dataEntityType = $data !== null ? ($data->entityType ?? null) : null;
        $dataEntityId = $data !== null ? ($data->entityId ?? null) : null;

        if (is_string($dataEntityType) && $dataEntityType !== '') {
            if (!is_string($dataEntityId) || $dataEntityId === '') {
                return false;
            }

            $checkedAny = true;

            if (!$this->checkEntityReadInternal($user, $dataEntityType, $dataEntityId, $aclManager)) {
                return false;
            }
        }

        if (in_array($type, [Notification::TYPE_EMAIL_RECEIVED, 'EmailInbox'], true)) {
            if (!$this->checkScopeReadInternal($user, Email::ENTITY_TYPE, $aclManager)) {
                return false;
            }

            $checkedEmail =
                $relatedType === Email::ENTITY_TYPE &&
                is_string($relatedId) &&
                $relatedId !== '';

            $dataEmailId = $data !== null ? ($data->emailId ?? null) : null;

            if (is_string($dataEmailId) && $dataEmailId !== '') {
                $checkedAny = true;
                $checkedEmail = true;

                if (!$this->checkEntityReadInternal($user, Email::ENTITY_TYPE, $dataEmailId, $aclManager)) {
                    return false;
                }
            }

            if (!$checkedEmail) {
                return false;
            }
        }

        $relatedParentType = $notification->get(Notification::ATTR_RELATED_PARENT_TYPE);
        $relatedParentId = $notification->get(Notification::ATTR_RELATED_PARENT_ID);

        if (is_string($relatedParentType) && $relatedParentType !== '') {
            if (!is_string($relatedParentId) || $relatedParentId === '') {
                return false;
            }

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

            if (!$hasVerifiedEmailId && !($user->isEffectiveAdmin() && !$user->isPortal())) {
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
            !in_array($field, $this->getForbiddenAttributeListInternal($user, $scope, $aclManager), true);

        $this->fieldReadCache[$key] = $allowed;

        return $allowed;
    }

    /**
     * @return string[]
     */
    private function getForbiddenAttributeListInternal(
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

        $nameFieldType = $this->metadata->get(['entityDefs', $scope, 'fields', Field::NAME, 'type']);

        if ($nameFieldType === 'personName' || in_array($scope, [User::ENTITY_TYPE, 'Contact', 'Lead'], true)) {
            foreach (['firstName', 'lastName', 'middleName'] as $personAttr) {
                if (!$this->checkFieldReadInternal($user, $scope, $personAttr, $aclManager)) {
                    return false;
                }
            }
        }

        return true;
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
