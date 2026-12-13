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

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Di;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\InjectableFactory;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\AccessControl\FilterFactory as AccessControlFilterFactory;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\Collection;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\SthCollection;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Query\Part\Where\AndGroup;
use Espo\ORM\Query\Part\Where\OrGroup;
use Espo\ORM\Query\Part\WhereItem;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\Union;
use Espo\ORM\Query\UnionBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\User\PreferencesProvider;
use PDO;
use stdClass;

class RecordService implements Di\UserAware, Di\AclManagerAware, Di\InjectableFactoryAware
{
    private const int BATCH_SIZE = 1000;
    private const string OWNER_ID_ALIAS = '__ownerId';
    private const string COLUMN_GROUP_TYPE = 'groupType';
    private const string COLUMN_GROUP_UNREAD_COUNT = 'groupedUnreadCount';
    private const int MAX_LOOKAHEAD_BATCHES = 20;
    private const int NOT_READ_COUNT_BATCH_SIZE = 200;
    private const int MAX_NOT_READ_COUNT_BATCHES = 50;
    private const int RECORD_ACL_PRELOAD_BATCH_SIZE = 200;
    private const string MAX_SIGNED_BIGINT = '9223372036854775807';

    private ?User $currentUser = null;
    private ?AclManager $aclManager = null;
    private ?InjectableFactory $injectableFactory = null;
    private ?Acl $activeAcl = null;
    private ?string $activeAclUserId = null;

    /** @var string[] */
    private array $noGroupAttributes = [
        Attribute::DELETED,
        Field::CREATED_BY . 'Id',
        Notification::ATTR_ACTION_ID,
        Notification::FIELD_DATA,
        Notification::FIELD_MESSAGE,
        Notification::FIELD_TYPE,
        Notification::ATTR_RELATED_ID,
        Notification::ATTR_RELATED_TYPE,
    ];

    public function __construct(
        private EntityManager $entityManager,
        private Acl $acl,
        private Metadata $metadata,
        private NoteAccessControl $noteAccessControl,
        private SelectBuilderFactory $selectBuilderFactory,
        private Config $config,
        private PreferencesProvider $preferencesProvider,
    ) {}

    public function setUser(User $user): void
    {
        $this->currentUser = $user;
    }

    public function setAclManager(AclManager $aclManager): void
    {
        $this->aclManager = $aclManager;
    }

    public function setInjectableFactory(InjectableFactory $injectableFactory): void
    {
        $this->injectableFactory = $injectableFactory;
    }

    /**
     * @throws Forbidden
     */
    private function resolveUserAcl(User $user): Acl
    {
        $targetUserId = $user->getId();

        if ($this->activeAcl !== null && $this->activeAclUserId === $targetUserId) {
            return $this->activeAcl;
        }

        if ($this->currentUser !== null && $targetUserId === $this->currentUser->getId()) {
            $this->assertAclMatchesUserContext($user, $this->acl);

            return $this->acl;
        }

        if ($this->aclManager !== null) {
            if ($user->isPortal()) {
                if (!$this->aclManager instanceof PortalAclManager) {
                    throw new Forbidden("Cannot evaluate Portal user notifications outside Portal ACL context.");
                }

                return $this->aclManager->createUserAcl($user);
            }

            if ($this->aclManager instanceof PortalAclManager) {
                throw new Forbidden("Cannot evaluate non-Portal user notifications inside Portal ACL context.");
            }

            return $this->aclManager->createUserAcl($user);
        }

        if ($this->currentUser === null) {
            $this->assertAclMatchesUserContext($user, $this->acl);

            return $this->acl;
        }

        if ($user->isPortal()) {
            throw new Forbidden("Cannot evaluate Portal user notifications outside Portal ACL context.");
        }

        throw new Forbidden("Cannot evaluate another user's notifications without AclManager.");
    }

    /**
     * @throws Forbidden
     */
    private function assertAclMatchesUserContext(User $user, Acl $acl): void
    {
        if ($user->isPortal() && !$acl instanceof PortalAcl) {
            throw new Forbidden("Cannot evaluate Portal user notifications outside Portal ACL context.");
        }

        if (!$user->isPortal() && $acl instanceof PortalAcl) {
            throw new Forbidden("Cannot evaluate non-Portal user notifications inside Portal ACL context.");
        }
    }

    /**
     * @internal
     */
    public static function isValidBeforeNumber(string $value): bool
    {
        if ($value === '' || !ctype_digit($value)) {
            return false;
        }

        $normalized = ltrim($value, '0');
        $normalized = $normalized === '' ? '0' : $normalized;

        $maxLen = strlen(self::MAX_SIGNED_BIGINT);
        $len = strlen($normalized);

        return $len < $maxLen || ($len === $maxLen && strcmp($normalized, self::MAX_SIGNED_BIGINT) <= 0);
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function withUserAcl(User $user, callable $fn): mixed
    {
        $prevAcl = $this->activeAcl;
        $prevUserId = $this->activeAclUserId;
        $this->activeAcl = $this->resolveUserAcl($user);
        $this->activeAclUserId = $user->getId();

        try {
            return $fn();
        } finally {
            $this->activeAcl = $prevAcl;
            $this->activeAclUserId = $prevUserId;
        }
    }

    private function getAcl(): Acl
    {
        return $this->activeAcl ?? $this->acl;
    }

    /**
     * Get notifications for a user.
     *
     * @return RecordCollection<Notification>
     * @throws Error
     * @throws BadRequest
     * @throws Forbidden
     *
     * @internal
     */
    public function get(User $user, SearchParams $searchParams, ?string $beforeNumber = null): RecordCollection
    {
        return $this->withUserAcl($user, function () use ($user, $searchParams, $beforeNumber): RecordCollection {
            return $this->getInternal($user, $searchParams, $beforeNumber);
        });
    }

    /**
     * @return RecordCollection<Notification>
     * @throws Error
     * @throws BadRequest
     * @throws Forbidden
     */
    private function getInternal(User $user, SearchParams $searchParams, ?string $beforeNumber = null): RecordCollection
    {
        if ($beforeNumber !== null && $beforeNumber !== '' && !self::isValidBeforeNumber($beforeNumber)) {
            throw new BadRequest("Invalid beforeNumber cursor.");
        }

        $offset = $searchParams->getOffset();
        $limit = $searchParams->getMaxSize();

        if ($limit !== null && $limit <= 0) {
            /** @var EntityCollection<Notification> $empty */
            $empty = new EntityCollection([], Notification::ENTITY_TYPE);

            return new RecordCollection($empty, RecordCollection::TOTAL_HAS_NO_MORE);
        }

        $isGroupingEnabled = $this->isGroupingEnabled($user);
        $hasLimit = $limit !== null;
        $canLookahead = $hasLimit && ($offset === null || $offset === 0);

        $kept = [];
        $cursorBeforeNumber = $beforeNumber;
        $rawHasMore = false;
        $batches = 0;
        /** @var array<string, array<string, ?Entity>> $groupedPreloadedEntities */
        $groupedPreloadedEntities = [];
        /** @var array<string, array<string, true>> $groupedPreloadedAbsent */
        $groupedPreloadedAbsent = [];

        while (true) {
            $batches++;

            $queryBuilder = $isGroupingEnabled ?
                $this->prepareGroupingQueryBuilder($user, $searchParams, beforeNumber: $cursorBeforeNumber) :
                $this->prepareQueryBuilder($user, $searchParams, beforeNumber: $cursorBeforeNumber);

            if ($hasLimit) {
                $fetchLimit = $limit >= PHP_INT_MAX ? PHP_INT_MAX : $limit + 1;
                $queryBuilder->limit($offset, $fetchLimit);
            } elseif ($offset !== null && $offset > 0) {
                $queryBuilder->limit($offset, null);
            }

            $query = $queryBuilder->build();

            if ($query instanceof Union) {
                $rawCollection = $this->fetchAndPrepareCollectionFromUnion($query);
            } else {
                $rawCollection = $this->entityManager
                    ->getRDBRepositoryByClass(Notification::class)
                    ->clone($query)
                    ->find();
            }

            if (!$rawCollection instanceof EntityCollection) {
                throw new Error("Collection is not instance of EntityCollection.");
            }

            $rawList = [...$rawCollection];
            $batchRawHasMore = $hasLimit && count($rawList) > $limit;
            $rawHasMore = $batchRawHasMore;

            $preparedBatch = $isGroupingEnabled
                ? $this->prepareCollectionInternal(
                    $rawCollection,
                    $user,
                    $groupedPreloadedEntities,
                    $groupedPreloadedAbsent,
                    true,
                )
                : $this->prepareCollection($rawCollection, $user);

            foreach ($preparedBatch as $item) {
                $kept[] = $item;
            }

            if (!$canLookahead || !$batchRawHasMore || count($kept) >= $limit) {
                break;
            }

            $lastNumber = $this->extractCursorNumber($rawList);

            if ($lastNumber === null || !$this->isStrictlyBeforeCursor($lastNumber, $cursorBeforeNumber)) {
                break;
            }

            if ($batches >= self::MAX_LOOKAHEAD_BATCHES) {
                break;
            }

            $cursorBeforeNumber = $lastNumber;
        }

        $hasMore = $hasLimit && (
            count($kept) > $limit ||
            ($rawHasMore && (count($kept) > 0 || !$canLookahead))
        );

        if ($hasLimit && count($kept) > $limit) {
            $kept = array_slice($kept, 0, $limit);
        }

        /** @var EntityCollection<Notification> $collection */
        $collection = new EntityCollection($kept, Notification::ENTITY_TYPE);

        $groupedCountMap = !$isGroupingEnabled ?
            $this->getActionGroupedCountMap($collection, $user->getId()) :
            [];

        $ids = [];
        $actionIds = [];
        /** @var Notification[] $groupedEntities */
        $groupedEntities = [];

        foreach ($collection as $entity) {
            if (!$entity->getGroupType()) {
                $ids[] = $entity->getId();
            }

            $groupedCount = null;

            if ($isGroupingEnabled && $entity->getGroupType()) {
                $groupedCount = -1;

                $relatedParentType = $entity->get(Notification::ATTR_RELATED_PARENT_TYPE);

                if (is_string($relatedParentType) && $relatedParentType !== '' && $this->canReadEntityName($relatedParentType)) {
                    $groupedEntities[] = $entity;
                }
            }

            $actionId = $entity->getActionId();

            if ($actionId !== null && $actionId !== '' && $this->isActionGroupingEnabled() && !$isGroupingEnabled) {
                $actionIds[] = $actionId;

                $groupedCount = $groupedCountMap[$actionId] ?? 0;
            }

            $entity->setGroupedCount($groupedCount);
        }

        if ($groupedEntities !== []) {
            $this->loadParentNamesBatch(
                [
                    [Notification::FIELD_RELATED_PARENT, $groupedEntities],
                ],
                $groupedPreloadedEntities,
                $groupedPreloadedAbsent,
            );
        }

        $this->markAsRead($user, $ids, $actionIds);

        if ($hasLimit) {
            return new RecordCollection(
                $collection,
                $hasMore ? RecordCollection::TOTAL_HAS_MORE : RecordCollection::TOTAL_HAS_NO_MORE,
            );
        }

        return RecordCollection::createNoCount($collection, $limit);
    }

    /**
     * @param Collection<Notification> $collection
     * @return EntityCollection<Notification>
     */
    public function prepareCollection(Collection $collection, User $user): EntityCollection
    {
        return $this->prepareCollectionInternal($collection, $user);
    }

    /**
     * @param Collection<Notification> $collection
     * @param array<string, array<string, ?Entity>> $sharedPreloadedEntities
     * @param array<string, array<string, true>> $sharedPreloadedAbsent
     * @return EntityCollection<Notification>
     */
    private function prepareCollectionInternal(
        Collection $collection,
        User $user,
        array &$sharedPreloadedEntities = [],
        array &$sharedPreloadedAbsent = [],
        bool $useSharedCaches = false,
    ): EntityCollection {
        return $this->withUserAcl($user, function () use (
            $collection,
            $user,
            &$sharedPreloadedEntities,
            &$sharedPreloadedAbsent,
            $useSharedCaches,
        ): EntityCollection {
            $entities = [...$collection];

            if ($entities === []) {
                /** @var EntityCollection<Notification> */
                return new EntityCollection([], Notification::ENTITY_TYPE);
            }

            /** @var Notification[] $keptEntities */
            $keptEntities = [];

            foreach (array_chunk($entities, self::BATCH_SIZE) as $entityChunk) {
                if ($useSharedCaches) {
                    $chunkItems = $this->prepareEntityChunk(
                        $entityChunk,
                        $user,
                        $sharedPreloadedEntities,
                        $sharedPreloadedAbsent,
                    );
                } else {
                    /** @var array<string, array<string, ?Entity>> $chunkPreloadedEntities */
                    $chunkPreloadedEntities = [];
                    /** @var array<string, array<string, true>> $chunkPreloadedAbsent */
                    $chunkPreloadedAbsent = [];
                    $chunkItems = $this->prepareEntityChunk(
                        $entityChunk,
                        $user,
                        $chunkPreloadedEntities,
                        $chunkPreloadedAbsent,
                    );
                }

                foreach ($chunkItems as $keptEntity) {
                    $keptEntities[] = $keptEntity;
                }
            }

            /** @var EntityCollection<Notification> */
            return new EntityCollection($keptEntities, Notification::ENTITY_TYPE);
        });
    }

    /**
     * @param Notification[] $entities
     * @param array<string, array<string, ?Entity>> $preloadedEntities
     * @param array<string, array<string, true>> $preloadedAbsent
     * @return Notification[]
     */
    private function prepareEntityChunk(
        array $entities,
        User $user,
        array &$preloadedEntities,
        array &$preloadedAbsent,
    ): array {
        /** @var array<string, bool> $recordAccessCache */
        $recordAccessCache = [];
        /** @var array<string, 'system'|'readable'|'denied'> $userActorAccessCache */
        $userActorAccessCache = [];

        /** @var array<string, array<string, string>> $preloadLiveIdsByType */
        $preloadLiveIdsByType = [];
        /** @var array<string, array<string, string>> $preloadWithDeletedIdsByType */
        $preloadWithDeletedIdsByType = [];
        /** @var array<string, string> $preloadUserIds */
        $preloadUserIds = [];

        foreach ($entities as $entity) {
            $type = $entity->getType();
            $groupType = $entity->getGroupType();

            if (
                $groupType === Notification::GROUP_TYPE_EMAIL_RECEIVED &&
                !$this->canReadScope(Email::ENTITY_TYPE)
            ) {
                continue;
            }

            $includeDeleted = $type === Notification::TYPE_ENTITY_REMOVED;
            $rawParentType = $entity->get(Notification::ATTR_RELATED_PARENT_TYPE);
            $rawParentId = $entity->get(Notification::ATTR_RELATED_PARENT_ID);
            $relatedParentType = is_string($rawParentType) && $rawParentType !== '' ? $rawParentType : null;
            $relatedParentId = is_string($rawParentId) && $rawParentId !== '' ? $rawParentId : null;

            if ($relatedParentType !== null) {
                if (!$this->canReadScope($relatedParentType)) {
                    continue;
                }

                if ($relatedParentId !== null) {
                    if ($relatedParentType === User::ENTITY_TYPE) {
                        $preloadUserIds["\0" . $relatedParentId] = $relatedParentId;
                    } elseif ($includeDeleted) {
                        $preloadWithDeletedIdsByType[$relatedParentType]["\0" . $relatedParentId] = $relatedParentId;
                    } else {
                        $preloadLiveIdsByType[$relatedParentType]["\0" . $relatedParentId] = $relatedParentId;
                    }
                }
            }

            $data = $entity->getData();

            if (in_array($type, [
                Notification::TYPE_NOTE,
                Notification::TYPE_MENTION_IN_POST,
                Notification::TYPE_USER_REACTION,
            ], true)) {
                $this->collectNotificationUserActorIds($entity, $data, $preloadUserIds);

                continue;
            }

            $related = $entity->getRelated();
            $relatedType = $related?->getEntityType() ?? $entity->get(Notification::ATTR_RELATED_TYPE);
            $relatedId = $related?->getId() ?? $entity->get(Notification::ATTR_RELATED_ID);

            if (!is_string($relatedType) || $relatedType === '') {
                $rawEntityType = $data->entityType ?? null;
                $relatedType = is_string($rawEntityType) && $rawEntityType !== '' ? $rawEntityType : null;
            }

            if (!is_string($relatedId) || $relatedId === '') {
                $rawEntityId = $data->entityId ?? null;
                $relatedId = is_string($rawEntityId) && $rawEntityId !== '' ? $rawEntityId : null;
            }

            if ($type === Notification::TYPE_EMAIL_RECEIVED) {
                if (!$this->canReadScope(Email::ENTITY_TYPE)) {
                    continue;
                }

                if ($relatedId !== null) {
                    $preloadLiveIdsByType[Email::ENTITY_TYPE]["\0" . $relatedId] = $relatedId;
                }

                $rawEmailId = $data->emailId ?? null;

                if (is_string($rawEmailId) && $rawEmailId !== '') {
                    $preloadLiveIdsByType[Email::ENTITY_TYPE]["\0" . $rawEmailId] = $rawEmailId;
                }

                $pType = $data->{Note::DATA_ATTR_PERSON_TYPE} ?? null;
                $pId = $data->{Note::DATA_ATTR_PERSON_ID} ?? null;

                if (
                    is_string($pType) &&
                    $pType !== '' &&
                    is_string($pId) &&
                    $pId !== '' &&
                    $this->canReadScope($pType)
                ) {
                    if ($pType === User::ENTITY_TYPE) {
                        $preloadUserIds["\0" . $pId] = $pId;
                    } else {
                        $preloadLiveIdsByType[$pType]["\0" . $pId] = $pId;
                    }
                }
            } elseif ($relatedType !== null && $relatedType !== Note::ENTITY_TYPE) {
                if (!$this->canReadScope($relatedType)) {
                    continue;
                }

                if ($relatedId !== null) {
                    if ($relatedType === User::ENTITY_TYPE) {
                        $preloadUserIds["\0" . $relatedId] = $relatedId;
                    } elseif ($includeDeleted) {
                        $preloadWithDeletedIdsByType[$relatedType]["\0" . $relatedId] = $relatedId;
                    } else {
                        $preloadLiveIdsByType[$relatedType]["\0" . $relatedId] = $relatedId;
                    }
                }
            }

            $this->collectNotificationUserActorIds($entity, $data, $preloadUserIds);
        }

        $this->preloadRecordsForChunk($preloadLiveIdsByType, false, $preloadedEntities, $preloadedAbsent, true);
        $this->preloadRecordsForChunk($preloadWithDeletedIdsByType, true, $preloadedEntities, $preloadedAbsent, true);
        $this->preloadUsersForChunk($preloadUserIds, $preloadedEntities, $preloadedAbsent);

        /** @var array<int, string> $noteIdByIndex */
        $noteIdByIndex = [];
        /** @var array<int, ?string> $noteRelatedParentTypeByIndex */
        $noteRelatedParentTypeByIndex = [];
        /** @var array<string, string> $noteIdMap */
        $noteIdMap = [];
        /** @var array<int, Notification> $nonNoteByIndex */
        $nonNoteByIndex = [];

        foreach ($entities as $index => $entity) {
            $type = $entity->getType();
            $groupType = $entity->getGroupType();

            if (
                $groupType === Notification::GROUP_TYPE_EMAIL_RECEIVED &&
                !$this->canReadScope(Email::ENTITY_TYPE)
            ) {
                continue;
            }

            $rawParentType = $entity->get(Notification::ATTR_RELATED_PARENT_TYPE);
            $rawParentId = $entity->get(Notification::ATTR_RELATED_PARENT_ID);
            $relatedParentType = is_string($rawParentType) && $rawParentType !== '' ? $rawParentType : null;
            $relatedParentId = is_string($rawParentId) && $rawParentId !== '' ? $rawParentId : null;

            if ($relatedParentType !== null) {
                if (!$this->canReadScope($relatedParentType)) {
                    continue;
                }

                if (
                    $relatedParentId !== null &&
                    !$this->canReadRecordInChunk(
                        $relatedParentType,
                        $relatedParentId,
                        $user,
                        $type === Notification::TYPE_ENTITY_REMOVED,
                        $recordAccessCache,
                        $preloadedEntities,
                        $preloadedAbsent,
                        $userActorAccessCache,
                    )
                ) {
                    continue;
                }
            }

            if (in_array($type, [
                Notification::TYPE_NOTE,
                Notification::TYPE_MENTION_IN_POST,
                Notification::TYPE_USER_REACTION,
            ], true)) {
                $noteId = $this->getNoteId($entity);

                if (!is_string($noteId) || $noteId === '') {
                    continue;
                }

                $noteIdByIndex[$index] = $noteId;
                $noteRelatedParentTypeByIndex[$index] = $relatedParentType;
                $noteIdMap[$noteId] = $noteId;

                continue;
            }

            $data = $entity->getData();
            $related = $entity->getRelated();
            $relatedType = $related?->getEntityType() ?? $entity->get(Notification::ATTR_RELATED_TYPE);
            $relatedId = $related?->getId() ?? $entity->get(Notification::ATTR_RELATED_ID);

            if (!is_string($relatedType) || $relatedType === '') {
                $rawEntityType = $data->entityType ?? null;
                $relatedType = is_string($rawEntityType) && $rawEntityType !== '' ? $rawEntityType : null;
            }

            if (!is_string($relatedId) || $relatedId === '') {
                $rawEntityId = $data->entityId ?? null;
                $relatedId = is_string($rawEntityId) && $rawEntityId !== '' ? $rawEntityId : null;
            }

            if ($type === Notification::TYPE_EMAIL_RECEIVED) {
                if (!$this->canReadScope(Email::ENTITY_TYPE)) {
                    continue;
                }

                $relatedType = Email::ENTITY_TYPE;
                $emailIdsToCheck = [];

                if ($relatedId !== null) {
                    $emailIdsToCheck[$relatedId] = true;
                }

                $rawEmailId = $data->emailId ?? null;

                if (is_string($rawEmailId) && $rawEmailId !== '') {
                    $emailIdsToCheck[$rawEmailId] = true;

                    if ($relatedId === null) {
                        $relatedId = $rawEmailId;
                    }
                }

                if (
                    $emailIdsToCheck === [] &&
                    $this->getAcl()->getLevel(Email::ENTITY_TYPE, Table::ACTION_READ) !== Table::LEVEL_ALL
                ) {
                    continue;
                }

                $emailAllowed = true;

                foreach (array_map('strval', array_keys($emailIdsToCheck)) as $emId) {
                    if (
                        !$this->canReadRecordInChunk(
                            Email::ENTITY_TYPE,
                            $emId,
                            $user,
                            false,
                            $recordAccessCache,
                            $preloadedEntities,
                            $preloadedAbsent,
                            $userActorAccessCache,
                        )
                    ) {
                        $emailAllowed = false;

                        break;
                    }
                }

                if (!$emailAllowed) {
                    continue;
                }
            } elseif ($relatedType !== null && $relatedType !== Note::ENTITY_TYPE) {
                if (!$this->canReadScope($relatedType)) {
                    continue;
                }

                if (
                    $relatedId !== null &&
                    !$this->canReadRecordInChunk(
                        $relatedType,
                        $relatedId,
                        $user,
                        $type === Notification::TYPE_ENTITY_REMOVED,
                        $recordAccessCache,
                        $preloadedEntities,
                        $preloadedAbsent,
                        $userActorAccessCache,
                    )
                ) {
                    continue;
                }
            }

            $this->prepareSetFields(
                $entity,
                $relatedType,
                $user,
                $userActorAccessCache,
                $preloadedEntities,
                $preloadedAbsent,
                true,
            );

            if ($type === Notification::TYPE_EMAIL_RECEIVED) {
                $this->scrubEmailReceivedNotification(
                    $entity,
                    $user,
                    $recordAccessCache,
                    $userActorAccessCache,
                    $preloadedEntities,
                    $preloadedAbsent,
                    true,
                );
            }

            $nonNoteByIndex[$index] = $entity;
        }

        $noteMap = $this->loadNotesByIds($noteIdMap);

        $hasUnmatchedReturnedNote = false;
        $hasNonAsciiReturnedNote = false;
        /** @var array<string, true> $returnedNormalizedNoteIds */
        $returnedNormalizedNoteIds = [];

        foreach ($noteMap as $loadedId => $loadedNote) {
            $returnedNormalizedNoteIds["\0" . strtolower(rtrim($loadedId, ' '))] = true;

            if (!isset($noteIdMap[$loadedId])) {
                $hasUnmatchedReturnedNote = true;
            }

            if (preg_match('/[^\x20-\x7E]/', $loadedId) === 1) {
                $hasNonAsciiReturnedNote = true;
            }
        }

        /** @var array<int, ?Note> $resolvedNoteByIndex */
        $resolvedNoteByIndex = [];
        /** @var array<int, int> $resolvedNoteObjectCounts */
        $resolvedNoteObjectCounts = [];
        /** @var array<string, ?Note> $noteFallbackCache */
        $noteFallbackCache = [];

        foreach ($noteIdByIndex as $index => $noteId) {
            $resolvedNote = $noteMap[$noteId] ?? null;

            if (
                $resolvedNote === null &&
                $noteMap !== [] &&
                (
                    $hasUnmatchedReturnedNote ||
                    $hasNonAsciiReturnedNote ||
                    isset($returnedNormalizedNoteIds["\0" . strtolower(rtrim($noteId, ' '))]) ||
                    preg_match('/[^\x20-\x7E]/', $noteId) === 1
                )
            ) {
                $fallbackKey = "\0" . $noteId;

                if (!array_key_exists($fallbackKey, $noteFallbackCache)) {
                    $fetchedNote = $this->entityManager->getEntityById(Note::ENTITY_TYPE, $noteId);
                    $noteFallbackCache[$fallbackKey] = $fetchedNote instanceof Note ? $fetchedNote : null;
                }

                $resolvedNote = $noteFallbackCache[$fallbackKey];
            }

            $resolvedNoteByIndex[$index] = $resolvedNote;

            if ($resolvedNote !== null) {
                $objectId = spl_object_id($resolvedNote);
                $resolvedNoteObjectCounts[$objectId] = ($resolvedNoteObjectCounts[$objectId] ?? 0) + 1;
            }
        }

        /** @var Notification[] $keptEntities */
        $keptEntities = [];
        /** @var array<int, array{Notification, Note, ?string, bool, bool}> $preparedNoteItems */
        $preparedNoteItems = [];
        /** @var Note[] $noteParentEntities */
        $noteParentEntities = [];
        /** @var Note[] $noteRelatedEntities */
        $noteRelatedEntities = [];
        /** @var array<int, array{Note, string, string}> $pendingNoteRelatedChecks */
        $pendingNoteRelatedChecks = [];
        /** @var array<string, array<string, string>> $noteRelatedIdsToPreload */
        $noteRelatedIdsToPreload = [];
        /** @var Notification[] $reactionRelatedParentEntities */
        $reactionRelatedParentEntities = [];
        /** @var Note[] $attachmentNotes */
        $attachmentNotes = [];
        /** @var Note[] $usersNotes */
        $usersNotes = [];
        /** @var Note[] $teamsNotes */
        $teamsNotes = [];
        /** @var Note[] $portalsNotes */
        $portalsNotes = [];

        foreach ($entities as $index => $entity) {
            if (isset($nonNoteByIndex[$index])) {
                $keptEntities[] = $entity;

                continue;
            }

            if (!isset($noteIdByIndex[$index])) {
                continue;
            }

            $resolvedNote = $resolvedNoteByIndex[$index] ?? null;

            if ($resolvedNote === null) {
                $this->entityManager->removeEntity($entity);

                continue;
            }

            $note = ($resolvedNoteObjectCounts[spl_object_id($resolvedNote)] ?? 0) > 1
                ? clone $resolvedNote
                : $resolvedNote;

            if (
                ($user->isPortal() && $note->get('isInternal')) ||
                !$this->canReadNote($note)
            ) {
                continue;
            }

            $relatedParentType = $noteRelatedParentTypeByIndex[$index] ?? null;
            $noteRelatedType = $note->getRelatedType();
            $outerRelatedType = ($noteRelatedType !== null && $noteRelatedType !== '' && $noteRelatedType !== Note::ENTITY_TYPE)
                ? $noteRelatedType
                : $relatedParentType;

            $noteHadCreatedBy = is_string($note->get('createdById')) && $note->get('createdById') !== '';
            $noteHadPerson = $this->dataHasPersonAttributes($note->getData());

            $this->prepareSetFields(
                $entity,
                $outerRelatedType,
                $user,
                $userActorAccessCache,
                $preloadedEntities,
                $preloadedAbsent,
                true,
            );

            $keptEntities[] = $entity;
            $preparedNoteItems[] = [$entity, $note, $relatedParentType, $noteHadCreatedBy, $noteHadPerson];

            $isUserReaction = $entity->getType() === Notification::TYPE_USER_REACTION;

            $parentId = $note->getParentId();
            $parentType = $note->getParentType();

            if ($parentId && $parentType) {
                if (!$isUserReaction) {
                    if ($this->canReadEntityName($parentType)) {
                        $noteParentEntities[] = $note;
                    } else {
                        $note->clear(Field::PARENT . 'Name');
                    }
                }
            } elseif (!$note->isGlobal()) {
                $targetType = $note->getTargetType();

                if (!$targetType || $targetType === Note::TARGET_USERS) {
                    if (
                        $this->canReadNoteLinkField(Note::LINK_USERS) &&
                        $this->canReadScope(User::ENTITY_TYPE)
                    ) {
                        $usersNotes[] = $note;
                    } else {
                        $this->clearNoteLinkMultipleField($note, Note::LINK_USERS);
                    }
                }

                if ($targetType !== Note::TARGET_USERS) {
                    if (!$targetType || $targetType === Note::TARGET_TEAMS) {
                        if (
                            $this->canReadNoteLinkField(Field::TEAMS) &&
                            $this->canReadScope(Team::ENTITY_TYPE)
                        ) {
                            $teamsNotes[] = $note;
                        } else {
                            $this->clearNoteLinkMultipleField($note, Field::TEAMS);
                        }
                    } elseif ($targetType === Note::TARGET_PORTALS) {
                        if (
                            $this->canReadNoteLinkField(Note::LINK_PORTALS) &&
                            $this->canReadScope(Portal::ENTITY_TYPE)
                        ) {
                            $portalsNotes[] = $note;
                        } else {
                            $this->clearNoteLinkMultipleField($note, Note::LINK_PORTALS);
                        }
                    }
                }
            }

            $relatedId = $note->getRelatedId();
            $relatedType = $note->getRelatedType();

            if ($relatedId && $relatedType && !$isUserReaction) {
                if ($relatedType === Note::ENTITY_TYPE) {
                    if ($this->canReadEntityName($relatedType)) {
                        $noteRelatedEntities[] = $note;
                    } else {
                        $note->clear(Note::FIELD_RELATED . 'Name');
                    }
                } else {
                    $pendingNoteRelatedChecks[] = [$note, $relatedType, $relatedId];
                    $noteRelatedIdsToPreload[$relatedType]["\0" . $relatedId] = $relatedId;
                }
            }

            if (!$isUserReaction) {
                $isEmailNote = $this->isEmailBackedNote($note);

                if (
                    ($isEmailNote && !$this->canReadEmailAttachments()) ||
                    !$this->canReadNoteLinkField(Note::FIELD_ATTACHMENTS) ||
                    !$this->canReadScope(Attachment::ENTITY_TYPE)
                ) {
                    $this->clearNoteLinkMultipleField($note, Note::FIELD_ATTACHMENTS);
                } else {
                    $attachmentNotes[] = $note;
                }
            } elseif ($relatedParentType !== null && $this->canReadEntityName($relatedParentType)) {
                $reactionRelatedParentEntities[] = $entity;
            }
        }

        if ($noteRelatedIdsToPreload !== []) {
            $noteRelatedUserIds = $noteRelatedIdsToPreload[User::ENTITY_TYPE] ?? [];
            unset($noteRelatedIdsToPreload[User::ENTITY_TYPE]);

            if ($noteRelatedIdsToPreload !== []) {
                $this->preloadRecordsForChunk($noteRelatedIdsToPreload, false, $preloadedEntities, $preloadedAbsent, true);
            }

            if ($noteRelatedUserIds !== []) {
                $this->preloadUsersForChunk($noteRelatedUserIds, $preloadedEntities, $preloadedAbsent);
            }
        }

        foreach ($pendingNoteRelatedChecks as [$note, $relatedType, $relatedId]) {
            $canReadRelated = $this->canReadRecordInChunk(
                $relatedType,
                $relatedId,
                $user,
                false,
                $recordAccessCache,
                $preloadedEntities,
                $preloadedAbsent,
                $userActorAccessCache,
            );

            if ($canReadRelated && $this->canReadEntityName($relatedType)) {
                $noteRelatedEntities[] = $note;
            } else {
                $note->clear(Note::FIELD_RELATED . 'Name');
            }
        }

        $this->loadParentNamesBatch([
            [Field::PARENT, $noteParentEntities],
            [Note::FIELD_RELATED, $noteRelatedEntities],
            [Notification::FIELD_RELATED_PARENT, $reactionRelatedParentEntities],
        ], $preloadedEntities, $preloadedAbsent);

        if ($attachmentNotes !== []) {
            $this->loadNoteLinkMultipleBatch($attachmentNotes, Note::FIELD_ATTACHMENTS);
            $this->preloadNoteLinkMultipleRecords(
                $attachmentNotes,
                Note::FIELD_ATTACHMENTS,
                Attachment::ENTITY_TYPE,
                $preloadedEntities,
                $preloadedAbsent,
            );

            foreach ($attachmentNotes as $note) {
                $this->filterNoteLinkMultipleField(
                    $note,
                    Note::FIELD_ATTACHMENTS,
                    Attachment::ENTITY_TYPE,
                    $user,
                    $recordAccessCache,
                    $preloadedEntities,
                    true,
                    $preloadedAbsent,
                    $userActorAccessCache,
                );
            }
        }

        if ($usersNotes !== []) {
            $this->loadNoteLinkMultipleBatch($usersNotes, Note::LINK_USERS);
            $this->preloadNoteLinkMultipleRecords(
                $usersNotes,
                Note::LINK_USERS,
                User::ENTITY_TYPE,
                $preloadedEntities,
                $preloadedAbsent,
            );

            foreach ($usersNotes as $note) {
                $this->filterNoteLinkMultipleField(
                    $note,
                    Note::LINK_USERS,
                    User::ENTITY_TYPE,
                    $user,
                    $recordAccessCache,
                    $preloadedEntities,
                    true,
                    $preloadedAbsent,
                    $userActorAccessCache,
                );
            }
        }

        if ($teamsNotes !== []) {
            $this->loadNoteLinkMultipleBatch($teamsNotes, Field::TEAMS);
            $this->preloadNoteLinkMultipleRecords(
                $teamsNotes,
                Field::TEAMS,
                Team::ENTITY_TYPE,
                $preloadedEntities,
                $preloadedAbsent,
            );

            foreach ($teamsNotes as $note) {
                $this->filterNoteLinkMultipleField(
                    $note,
                    Field::TEAMS,
                    Team::ENTITY_TYPE,
                    $user,
                    $recordAccessCache,
                    $preloadedEntities,
                    true,
                    $preloadedAbsent,
                    $userActorAccessCache,
                );
            }
        }

        if ($portalsNotes !== []) {
            $this->loadNoteLinkMultipleBatch($portalsNotes, Note::LINK_PORTALS);
            $this->preloadNoteLinkMultipleRecords(
                $portalsNotes,
                Note::LINK_PORTALS,
                Portal::ENTITY_TYPE,
                $preloadedEntities,
                $preloadedAbsent,
            );

            foreach ($portalsNotes as $note) {
                $this->filterNoteLinkMultipleField(
                    $note,
                    Note::LINK_PORTALS,
                    Portal::ENTITY_TYPE,
                    $user,
                    $recordAccessCache,
                    $preloadedEntities,
                    true,
                    $preloadedAbsent,
                    $userActorAccessCache,
                );
            }
        }

        /** @var array<string, string> $noteAuthorUserIds */
        $noteAuthorUserIds = [];
        /** @var array<string, array<string, string>> $noteExtraLiveIdsByType */
        $noteExtraLiveIdsByType = [];

        foreach ($preparedNoteItems as [$entity, $note]) {
            $rawNoteCreatedById = $note->get('createdById');

            if (is_string($rawNoteCreatedById) && $rawNoteCreatedById !== '') {
                $noteAuthorUserIds["\0" . $rawNoteCreatedById] = $rawNoteCreatedById;
            }

            $rawNoteModifiedById = $note->get('modifiedById');

            if (is_string($rawNoteModifiedById) && $rawNoteModifiedById !== '') {
                $noteAuthorUserIds["\0" . $rawNoteModifiedById] = $rawNoteModifiedById;
            }

            if ($this->isEmailBackedNote($note)) {
                if ($this->canReadScope(Email::ENTITY_TYPE)) {
                    $rawWrappedEmailId = $note->getData()->emailId ?? null;

                    if (
                        (!is_string($rawWrappedEmailId) || $rawWrappedEmailId === '') &&
                        $note->getRelatedType() === Email::ENTITY_TYPE
                    ) {
                        $rawWrappedEmailId = $note->getRelatedId();
                    }

                    if (is_string($rawWrappedEmailId) && $rawWrappedEmailId !== '') {
                        $noteExtraLiveIdsByType[Email::ENTITY_TYPE]["\0" . $rawWrappedEmailId] = $rawWrappedEmailId;
                    }
                }

                $outerData = $entity->getData();
                $pType = $outerData->{Note::DATA_ATTR_PERSON_TYPE} ?? null;
                $pId = $outerData->{Note::DATA_ATTR_PERSON_ID} ?? null;

                if (
                    is_string($pType) &&
                    $pType !== '' &&
                    is_string($pId) &&
                    $pId !== '' &&
                    $this->canReadScope($pType)
                ) {
                    if ($pType === User::ENTITY_TYPE) {
                        $noteAuthorUserIds["\0" . $pId] = $pId;
                    } else {
                        $noteExtraLiveIdsByType[$pType]["\0" . $pId] = $pId;
                    }
                }
            }
        }

        if ($noteExtraLiveIdsByType !== []) {
            $this->preloadRecordsForChunk($noteExtraLiveIdsByType, false, $preloadedEntities, $preloadedAbsent, true);
        }

        if ($noteAuthorUserIds !== []) {
            $this->preloadUsersForChunk($noteAuthorUserIds, $preloadedEntities, $preloadedAbsent);
        }

        foreach ($preparedNoteItems as [$entity, $note, $relatedParentType, $noteHadCreatedBy, $noteHadPerson]) {
            $this->scrubNoteAuthorFields(
                $note,
                $user,
                $userActorAccessCache,
                $preloadedEntities,
                $preloadedAbsent,
                true,
            );

            $isEmailNote = $this->isEmailBackedNote($note);
            $canReadWrappedEmail = !$isEmailNote || $this->canReadWrappedEmailNote(
                $note,
                $user,
                $recordAccessCache,
                $preloadedEntities,
                $preloadedAbsent,
                $userActorAccessCache,
                true,
            );

            $this->noteAccessControl->apply($note, $user);

            if ($isEmailNote) {
                $emailFromDenied = !$canReadWrappedEmail || !$this->canReadEmailFrom();
                $noteSenderWasScrubbed = $noteHadCreatedBy && !$note->has('createdById');
                $notePersonWasScrubbed = $noteHadPerson && !$this->dataHasPersonAttributes($note->getData());

                if ($emailFromDenied) {
                    $this->scrubOuterEmailFromFields(
                        $entity,
                        $user,
                        scrubFromString: true,
                        userActorAccessCache: $userActorAccessCache,
                        preloadedEntities: $preloadedEntities,
                        preloadedAbsent: $preloadedAbsent,
                        useChunkCache: true,
                    );
                } elseif (
                    $noteSenderWasScrubbed ||
                    $notePersonWasScrubbed ||
                    $this->outerNotificationHasUnreadablePerson(
                        $entity,
                        $user,
                        $recordAccessCache,
                        $userActorAccessCache,
                        $preloadedEntities,
                        $preloadedAbsent,
                        true,
                    ) ||
                    $this->outerEmailNotificationHasUnreadableSender(
                        $entity,
                        $user,
                        $note->getData(),
                        $recordAccessCache,
                        $userActorAccessCache,
                        $preloadedEntities,
                        $preloadedAbsent,
                        true,
                    )
                ) {
                    $this->scrubOuterEmailFromFields(
                        $entity,
                        $user,
                        scrubFromString: false,
                        userActorAccessCache: $userActorAccessCache,
                        preloadedEntities: $preloadedEntities,
                        preloadedAbsent: $preloadedAbsent,
                        useChunkCache: true,
                    );
                }
            }

            $entity->set('noteData', $note->getValueMap());

            if ($relatedParentType !== null && !$this->canReadEntityName($relatedParentType)) {
                $data = $entity->getData();

                if ($data && property_exists($data, 'entityName')) {
                    $cloned = clone $data;
                    unset($cloned->entityName);
                    $entity->set(Notification::FIELD_DATA, $cloned);
                }
            }
        }

        return $keptEntities;
    }

    /**
     * @param array<string, string> $noteIdMap
     * @return array<string, Note>
     */
    private function loadNotesByIds(array $noteIdMap): array
    {
        if ($noteIdMap === []) {
            return [];
        }

        /** @var array<string, Note> $noteMap */
        $noteMap = [];

        $noteRepository = $this->entityManager->getRDBRepositoryByClass(Note::class);

        foreach (array_chunk(array_values($noteIdMap), self::BATCH_SIZE) as $chunk) {
            $notes = $noteRepository
                ->where([Attribute::ID => $chunk])
                ->find();

            if (!$notes instanceof EntityCollection && !$notes instanceof SthCollection) {
                foreach ($chunk as $noteId) {
                    $note = $noteRepository->getById($noteId);

                    if ($note instanceof Note) {
                        $noteMap[(string) $note->getId()] = $note;
                    }
                }

                continue;
            }

            foreach ($notes as $note) {
                $noteMap[(string) $note->getId()] = $note;
            }
        }

        return $noteMap;
    }

    /**
     * @param array<int, array{string, CoreEntity[]}> $fieldEntityGroups
     * @param array<string, array<string, ?Entity>> $preloadedEntities
     * @param array<string, array<string, true>> $preloadedAbsent
     */
    private function loadParentNamesBatch(
        array $fieldEntityGroups,
        array $preloadedEntities = [],
        array $preloadedAbsent = [],
    ): void {
        $defs = $this->entityManager->getDefs();

        /** @var array<int, array{CoreEntity, string, string, string, string, bool}> $pending */
        $pending = [];
        /** @var array<string, array<string, string>> $idsByType */
        $idsByType = [];
        /** @var array<int, array{CoreEntity, string}> $fallbackItems */
        $fallbackItems = [];
        /** @var array<string, array<string, mixed>> $nameMap */
        $nameMap = [];

        foreach ($fieldEntityGroups as [$field, $entities]) {
            if ($entities === []) {
                continue;
            }

            $idAttribute = $field . 'Id';
            $typeAttribute = $field . 'Type';
            $nameAttribute = $field . 'Name';

            foreach ($entities as $entity) {
                if (!$entity->hasLinkParentField($field)) {
                    $fallbackItems[] = [$entity, $field];

                    continue;
                }

                $parentId = $entity->get($idAttribute);
                $parentType = $entity->get($typeAttribute);
                $toSetFetched = !$entity->isNew() &&
                    !$entity->isAttributeChanged($idAttribute) &&
                    !$entity->isAttributeChanged($typeAttribute);

                if (!$parentId || !$parentType) {
                    $entity->set($nameAttribute, null);

                    if ($toSetFetched) {
                        $entity->setFetched($nameAttribute, null);
                    }

                    continue;
                }

                if ((!is_string($parentId) && !is_int($parentId)) || !is_string($parentType)) {
                    continue;
                }

                if (!$this->entityManager->hasRepository($parentType)) {
                    continue;
                }

                if (!$defs->hasEntity($parentType)) {
                    $fallbackItems[] = [$entity, $field];

                    continue;
                }

                $entityDefs = $defs->getEntity($parentType);

                if (
                    !$entityDefs->hasAttribute(Attribute::ID) ||
                    !$entityDefs->hasAttribute(Field::NAME)
                ) {
                    $fallbackItems[] = [$entity, $field];

                    continue;
                }

                $parentIdStr = (string) $parentId;
                $pending[] = [$entity, $field, $nameAttribute, $parentType, $parentIdStr, $toSetFetched];

                $liveBucketKey = "\0" . $parentType . "\0" . '0';
                $withDeletedBucketKey = "\0" . $parentType . "\0" . '1';
                $idKey = "\0" . $parentIdStr;
                $preloadedEntity = $preloadedEntities[$liveBucketKey][$idKey] ?? null;

                if ($preloadedEntity instanceof Entity) {
                    $preloadedName = $preloadedEntity->get(Field::NAME);

                    if ($preloadedName !== null || $preloadedEntity->has(Field::NAME)) {
                        $nameMap[$parentType][$parentIdStr] = $preloadedName;

                        continue;
                    }
                } elseif (
                    isset($preloadedAbsent[$liveBucketKey][$idKey]) ||
                    isset($preloadedAbsent[$withDeletedBucketKey][$idKey])
                ) {
                    $nameMap[$parentType][$parentIdStr] = null;

                    continue;
                }

                $idsByType[$parentType][$parentIdStr] = $parentIdStr;
            }
        }

        /** @var array<string, true> $fallbackTypes */
        $fallbackTypes = [];

        foreach ($idsByType as $parentType => $idMap) {
            $repository = $this->entityManager->getRepository($parentType);

            if (!$repository instanceof RDBRepository) {
                $fallbackTypes[$parentType] = true;

                continue;
            }

            $nameAttr = $defs->getEntity($parentType)->getAttribute(Field::NAME);
            $canSelectNameOnly =
                !$nameAttr->isNotStorable() ||
                $nameAttr->getType() === Entity::FOREIGN ||
                (bool) $nameAttr->getParam('select');

            foreach (array_chunk(array_values($idMap), self::BATCH_SIZE) as $chunk) {
                $collection = (
                    $canSelectNameOnly
                        ? $repository->select([Attribute::ID, Field::NAME])->where([Attribute::ID => $chunk])
                        : $repository->where([Attribute::ID => $chunk])
                )->find();

                if (!$collection instanceof EntityCollection && !$collection instanceof SthCollection) {
                    $fallbackTypes[$parentType] = true;

                    break;
                }

                foreach ($collection as $foreignEntity) {
                    $nameMap[$parentType][(string) $foreignEntity->getId()] = $foreignEntity->get(Field::NAME);
                }
            }
        }

        foreach ($fallbackItems as [$entity, $field]) {
            $entity->loadParentNameField($field);
        }

        foreach ($pending as [$entity, $field, $nameAttribute, $parentType, $parentIdStr, $toSetFetched]) {
            if (isset($fallbackTypes[$parentType])) {
                $entity->loadParentNameField($field);

                continue;
            }

            $entityName = $nameMap[$parentType][$parentIdStr] ?? null;

            $entity->set($nameAttribute, $entityName);

            if ($toSetFetched) {
                $entity->setFetched($nameAttribute, $entityName);
            }
        }
    }

    /**
     * @param Note[] $notes
     */
    private function loadNoteLinkMultipleBatch(array $notes, string $field): void
    {
        if ($notes === []) {
            return;
        }

        $ormDefs = $this->entityManager->getDefs();

        if (!$ormDefs->hasEntity(Note::ENTITY_TYPE)) {
            $this->fallbackLoadNoteLinkMultiple($notes, $field);

            return;
        }

        $noteDefs = $ormDefs->getEntity(Note::ENTITY_TYPE);

        if (!$noteDefs->hasRelation($field)) {
            $this->fallbackLoadNoteLinkMultiple($notes, $field);

            return;
        }

        $rawColumns = $noteDefs->tryGetField($field)?->getParam('columns');

        if (is_array($rawColumns) && $rawColumns !== []) {
            $this->fallbackLoadNoteLinkMultiple($notes, $field);

            return;
        }

        $relationDefs = $noteDefs->getRelation($field);
        $relType = $relationDefs->getType();
        $foreignEntityType = $relationDefs->tryGetForeignEntityType();

        if (
            !$foreignEntityType ||
            !$ormDefs->hasEntity($foreignEntityType) ||
            !in_array($relType, [Entity::MANY_MANY, Entity::HAS_MANY, Entity::HAS_CHILDREN], true)
        ) {
            $this->fallbackLoadNoteLinkMultiple($notes, $field);

            return;
        }

        $foreignEntityDefs = $ormDefs->getEntity($foreignEntityType);

        if (
            !$foreignEntityDefs->hasAttribute(Attribute::ID) ||
            !$foreignEntityDefs->hasAttribute(Field::NAME) ||
            $this->isPhpComputedAttribute($foreignEntityDefs, Field::NAME)
        ) {
            $this->fallbackLoadNoteLinkMultiple($notes, $field);

            return;
        }

        $hasType = $noteDefs->hasAttribute($field . 'Types');

        if (
            $hasType &&
            (
                !$foreignEntityDefs->hasAttribute('type') ||
                $this->isPhpComputedAttribute($foreignEntityDefs, 'type')
            )
        ) {
            $this->fallbackLoadNoteLinkMultiple($notes, $field);

            return;
        }

        $middleName = null;
        $relationConditions = $relationDefs->getParam(RelationParam::CONDITIONS);

        if ($relType === Entity::MANY_MANY) {
            $rawMiddleName = $relationDefs->getParam(RelationParam::RELATION_NAME);

            if (!is_string($rawMiddleName) || $rawMiddleName === '') {
                $this->fallbackLoadNoteLinkMultiple($notes, $field);

                return;
            }

            if (is_array($relationConditions) && $relationConditions !== []) {
                $this->fallbackLoadNoteLinkMultiple($notes, $field);

                return;
            }

            $foreign = $relationDefs->tryGetForeignRelationName();

            if ($foreign !== null && $foreignEntityDefs->hasRelation($foreign)) {
                $colAttrMap = $foreignEntityDefs->getRelation($foreign)->getParam('columnAttributeMap');

                if (is_array($colAttrMap) && $colAttrMap !== []) {
                    $this->fallbackLoadNoteLinkMultiple($notes, $field);

                    return;
                }
            }

            $middleName = $rawMiddleName;
        }

        $key = $relationDefs->hasKey() ? $relationDefs->getKey() : Attribute::ID;

        /** @var array<string, string> $ownerKeyMap */
        $ownerKeyMap = [];

        foreach ($notes as $note) {
            if (!$note->hasLinkMultipleField($field)) {
                $this->fallbackLoadNoteLinkMultiple($notes, $field);

                return;
            }

            $ownerKey = $note->get($key);

            if ((!is_string($ownerKey) && !is_int($ownerKey)) || $ownerKey === '') {
                continue;
            }

            $ownerKeyStr = (string) $ownerKey;
            $ownerKeyMap[$ownerKeyStr] = $ownerKeyStr;
        }

        if ($ownerKeyMap === []) {
            foreach ($notes as $note) {
                $note->setLinkMultipleFieldData(
                    $field,
                    [],
                    (object) [],
                    $hasType ? (object) [] : null,
                );
            }

            return;
        }

        $orderParams = $this->getRelationOrderParams($noteDefs, $relationDefs, $foreignEntityDefs, $field);
        $orderBy = $orderParams['orderBy'] ?? null;
        $order = $orderParams['order'] ?? null;

        if ($this->hasRelationAliasOrder($orderBy)) {
            $this->fallbackLoadNoteLinkMultiple($notes, $field);

            return;
        }

        $selectAttributes = [Attribute::ID, Field::NAME];

        if ($hasType) {
            $selectAttributes[] = 'type';
        }

        /** @var string[] $orderColumns */
        $orderColumns = [];

        if (is_string($orderBy)) {
            $orderColumns[] = $orderBy;
        } elseif ($orderBy instanceof Order) {
            $col = $orderBy->getExpression()->getValue();

            if ($col !== '') {
                $orderColumns[] = $col;
            }
        } elseif ($orderBy instanceof Expr) {
            $col = $orderBy->getValue();

            if ($col !== '') {
                $orderColumns[] = $col;
            }
        } elseif (is_array($orderBy)) {
            foreach ($orderBy as $item) {
                $col = null;

                if (is_string($item)) {
                    $col = $item;
                } elseif ($item instanceof Order) {
                    $col = $item->getExpression()->getValue();
                } elseif ($item instanceof Expr) {
                    $col = $item->getValue();
                } elseif (is_array($item) && isset($item[0])) {
                    $col = match (true) {
                        $item[0] instanceof Order => $item[0]->getExpression()->getValue(),
                        $item[0] instanceof Expr => $item[0]->getValue(),
                        default => $item[0],
                    };
                }

                if (is_string($col) && $col !== '') {
                    $orderColumns[] = $col;
                }
            }
        }

        foreach ($orderColumns as $col) {
            if (str_contains($col, '.')) {
                continue;
            }

            if ($this->isPhpComputedAttribute($foreignEntityDefs, $col)) {
                $this->fallbackLoadNoteLinkMultiple($notes, $field);

                return;
            }

            if (
                !in_array($col, $selectAttributes, true) &&
                $foreignEntityDefs->hasAttribute($col)
            ) {
                $selectAttributes[] = $col;
            }
        }

        $fromAlias = lcfirst($foreignEntityType);
        $middleAlias = $middleName !== null ? lcfirst($middleName) : '';

        if ($middleName !== null && $middleAlias === $fromAlias) {
            $middleAlias .= 'Middle';
        }

        $foreignKey = $this->resolveForeignKey($relationDefs, $relType, $foreignEntityDefs);
        $foreignType = $this->resolveForeignType($relationDefs);
        $nearKey = $relationDefs->hasMidKey() ? $relationDefs->getMidKey() : lcfirst(Note::ENTITY_TYPE) . 'Id';
        $distantKey = $relationDefs->hasForeignMidKey()
            ? $relationDefs->getForeignMidKey()
            : lcfirst($foreignEntityType) . 'Id';

        /** @var array<int, Selection|string> $selectItems */
        $selectItems = [];

        foreach ($selectAttributes as $attr) {
            $selectItems[] = $attr;
        }

        $selectItems[] = $relType === Entity::MANY_MANY
            ? Selection::create(Expr::column($middleAlias . '.' . $nearKey), self::OWNER_ID_ALIAS)
            : Selection::create(Expr::column($foreignKey), self::OWNER_ID_ALIAS);

        $foreignPrototype = $this->entityManager->getEntityFactory()->create($foreignEntityType);
        $queryBuilder = $this->entityManager->getQueryBuilder();
        $queryExecutor = $this->entityManager->getQueryExecutor();

        /**
         * @var array<string, array{
         *     ids: string[],
         *     names: stdClass,
         *     types: stdClass,
         * }> $groupedRows
         */
        $groupedRows = [];

        foreach (array_chunk(array_values($ownerKeyMap), self::BATCH_SIZE) as $chunk) {
            $selectBuilder = $queryBuilder
                ->select()
                ->from($foreignEntityType, $fromAlias)
                ->select($selectItems);

            if ($relType === Entity::MANY_MANY) {
                $selectBuilder->join(
                    ucfirst((string) $middleName),
                    $middleAlias,
                    [
                        $middleAlias . '.' . $distantKey . ':' => $fromAlias . '.' . $foreignKey,
                        $middleAlias . '.' . $nearKey => $chunk,
                        $middleAlias . '.' . Attribute::DELETED => false,
                    ],
                );
            } else {
                $selectBuilder->where([$foreignKey => $chunk]);

                if ($relType === Entity::HAS_CHILDREN) {
                    $selectBuilder->where([$foreignType => Note::ENTITY_TYPE]);
                }

                if (is_array($relationConditions) && $relationConditions !== []) {
                    $selectBuilder->where($relationConditions);
                }
            }

            if ($orderBy !== null && $orderBy !== []) {
                /** @var Order|Expr|string|array<int, string[]>|string[] $orderByParam */
                $orderByParam = $orderBy;
                $selectBuilder->order($orderByParam, $order);
            }

            $sth = $queryExecutor->execute($selectBuilder->build());

            while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
                $rawOwnerId = $row[self::OWNER_ID_ALIAS] ?? null;
                $rawId = $row[Attribute::ID] ?? null;

                if (
                    (!is_string($rawOwnerId) && !is_int($rawOwnerId)) ||
                    $rawOwnerId === '' ||
                    (!is_string($rawId) && !is_int($rawId)) ||
                    $rawId === ''
                ) {
                    continue;
                }

                $ownerId = (string) $rawOwnerId;
                $id = (string) $rawId;

                unset($row[self::OWNER_ID_ALIAS]);
                $row[Attribute::ID] = $id;

                $rowEntity = clone $foreignPrototype;
                $rowEntity->setMultiple($row);
                $rowEntity->setAsFetched();

                if (!isset($groupedRows[$ownerId])) {
                    $groupedRows[$ownerId] = [
                        'ids' => [],
                        'names' => (object) [],
                        'types' => (object) [],
                    ];
                }

                $groupedRows[$ownerId]['ids'][] = $id;
                $groupedRows[$ownerId]['names']->$id = $rowEntity->get(Field::NAME);

                if ($hasType) {
                    $groupedRows[$ownerId]['types']->$id = $rowEntity->get('type');
                }
            }
        }

        foreach ($notes as $note) {
            $ownerKey = $note->get($key);
            $ownerKeyStr = (is_string($ownerKey) || is_int($ownerKey)) && $ownerKey !== ''
                ? (string) $ownerKey
                : null;
            $data = $ownerKeyStr !== null ? ($groupedRows[$ownerKeyStr] ?? null) : null;

            $ids = $data['ids'] ?? [];
            $names = $data !== null ? clone $data['names'] : (object) [];
            $types = $hasType ? ($data !== null ? clone $data['types'] : (object) []) : null;

            $note->setLinkMultipleFieldData($field, $ids, $names, $types);
        }
    }

    /**
     * @param Note[] $notes
     */
    private function fallbackLoadNoteLinkMultiple(array $notes, string $field): void
    {
        foreach ($notes as $note) {
            $note->loadLinkMultipleField($field);
        }
    }

    private function clearNoteLinkMultipleField(Note $note, string $field): void
    {
        $note->clear($field . 'Ids');
        $note->clear($field . 'Names');

        if ($field === 'attachments') {
            $note->clear('attachmentsTypes');
        }
    }

    private function isPhpComputedAttribute(EntityDefs $entityDefs, string $attribute): bool
    {
        if (!$entityDefs->hasAttribute($attribute)) {
            return false;
        }

        $attrDefs = $entityDefs->getAttribute($attribute);

        return
            $attrDefs->isNotStorable() &&
            $attrDefs->getType() !== Entity::FOREIGN &&
            !$attrDefs->getParam('select');
    }

    /**
     * @return ?array{
     *     orderBy: Order|Expr|string|array<mixed>,
     *     order: (Order::ASC|Order::DESC)|null,
     * }
     */
    private function getRelationOrderParams(
        EntityDefs $entityDefs,
        RelationDefs $relationDefs,
        EntityDefs $foreignEntityDefs,
        string $field,
    ): ?array {
        $idsAttribute = $field . 'Ids';

        if ($entityDefs->hasAttribute($idsAttribute)) {
            $idsAttrDefs = $entityDefs->getAttribute($idsAttribute);
            $attrOrderBy = $idsAttrDefs->getParam('orderBy');

            if ($this->isValidOrderBy($attrOrderBy)) {
                /** @var Order|Expr|string|array<mixed> $attrOrderBy */
                $direction = $this->normalizeOrderDirection($idsAttrDefs->getParam('orderDirection'));

                return [
                    'orderBy' => $attrOrderBy,
                    'order' => $attrOrderBy instanceof Order ? $direction : ($direction ?? Order::ASC),
                ];
            }
        }

        $relOrderBy = $relationDefs->getParam('orderBy');

        if ($this->isValidOrderBy($relOrderBy)) {
            /** @var Order|Expr|string|array<mixed> $relOrderBy */
            $direction = $this->normalizeOrderDirection($relationDefs->getParam('order'));

            return [
                'orderBy' => $relOrderBy,
                'order' => $relOrderBy instanceof Order ? $direction : ($direction ?? Order::ASC),
            ];
        }

        $collectionDefs = $foreignEntityDefs->getParam('collection');

        if (!is_array($collectionDefs)) {
            return null;
        }

        $colOrderBy = $collectionDefs['orderBy'] ?? null;
        $colOrder = $collectionDefs['order'] ?? Order::ASC;

        if (!is_string($colOrderBy) || $colOrderBy === '' || !$foreignEntityDefs->hasAttribute($colOrderBy)) {
            return null;
        }

        return [
            'orderBy' => $colOrderBy,
            'order' => $this->normalizeOrderDirection($colOrder) ?? Order::ASC,
        ];
    }

    private function isValidOrderBy(mixed $orderBy): bool
    {
        if (is_string($orderBy)) {
            return $orderBy !== '';
        }

        if (is_array($orderBy)) {
            return $orderBy !== [];
        }

        if ($orderBy instanceof Order) {
            return $orderBy->getExpression()->getValue() !== '';
        }

        if ($orderBy instanceof Expr) {
            return $orderBy->getValue() !== '';
        }

        return false;
    }

    /**
     * @param Order|Expr|string|array<mixed>|null $orderBy
     */
    private function hasRelationAliasOrder(Order|Expr|string|array|null $orderBy): bool
    {
        if (is_string($orderBy)) {
            return str_contains($orderBy, '@relation.');
        }

        if ($orderBy instanceof Order) {
            return str_contains($orderBy->getExpression()->getValue(), '@relation.');
        }

        if ($orderBy instanceof Expr) {
            return str_contains($orderBy->getValue(), '@relation.');
        }

        if (!is_array($orderBy)) {
            return false;
        }

        foreach ($orderBy as $item) {
            if (is_string($item) && str_contains($item, '@relation.')) {
                return true;
            }

            if ($item instanceof Order && str_contains($item->getExpression()->getValue(), '@relation.')) {
                return true;
            }

            if ($item instanceof Expr && str_contains($item->getValue(), '@relation.')) {
                return true;
            }

            if (is_array($item) && isset($item[0])) {
                $expr = match (true) {
                    $item[0] instanceof Order => $item[0]->getExpression()->getValue(),
                    $item[0] instanceof Expr => $item[0]->getValue(),
                    default => $item[0],
                };

                if (is_string($expr) && str_contains($expr, '@relation.')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return (Order::ASC|Order::DESC)|null
     */
    private function normalizeOrderDirection(mixed $direction): ?string
    {
        if (is_bool($direction)) {
            return $direction ? Order::DESC : Order::ASC;
        }

        if (!is_string($direction) || $direction === '') {
            return null;
        }

        return strtoupper($direction) === Order::DESC ? Order::DESC : Order::ASC;
    }

    private function resolveForeignKey(
        RelationDefs $relationDefs,
        string $relType,
        EntityDefs $foreignEntityDefs,
    ): string {
        if ($relType === Entity::MANY_MANY) {
            $foreignKey = $relationDefs->hasForeignKey() ? $relationDefs->getForeignKey() : '';

            return $foreignKey !== '' ? $foreignKey : Attribute::ID;
        }

        if ($relType === Entity::HAS_CHILDREN) {
            if ($relationDefs->hasForeignKey() && $relationDefs->getForeignKey() !== '') {
                return $relationDefs->getForeignKey();
            }

            if ($relationDefs->hasForeignRelationName() && $relationDefs->getForeignRelationName() !== '') {
                return $relationDefs->getForeignRelationName() . 'Id';
            }

            return 'parentId';
        }

        $foreignKey = $relationDefs->hasForeignKey() ? $relationDefs->getForeignKey() : '';

        if ($foreignKey !== '') {
            return $foreignKey;
        }

        if ($relationDefs->hasForeignRelationName()) {
            $foreignRelName = $relationDefs->getForeignRelationName();

            if ($foreignRelName !== '') {
                if (
                    $foreignEntityDefs->hasRelation($foreignRelName) &&
                    $foreignEntityDefs->getRelation($foreignRelName)->getType() === Entity::BELONGS_TO &&
                    $foreignEntityDefs->getRelation($foreignRelName)->hasKey()
                ) {
                    $inverseKey = $foreignEntityDefs->getRelation($foreignRelName)->getKey();

                    if ($inverseKey !== '') {
                        return $inverseKey;
                    }
                }

                return $foreignRelName . 'Id';
            }
        }

        return lcfirst(Note::ENTITY_TYPE) . 'Id';
    }

    private function resolveForeignType(RelationDefs $relationDefs): string
    {
        $foreignType = $relationDefs->getParam('foreignType');

        if (is_string($foreignType) && $foreignType !== '') {
            return $foreignType;
        }

        if ($relationDefs->hasForeignRelationName() && $relationDefs->getForeignRelationName() !== '') {
            return $relationDefs->getForeignRelationName() . 'Type';
        }

        return 'parentType';
    }

    /**
     * @param string[] $ids
     * @param string[] $actionIds
     */
    private function markAsRead(User $user, array $ids, array $actionIds): void
    {
        if ($ids === [] && $actionIds === []) {
            return;
        }

        $ids = array_values(array_unique($ids, SORT_STRING));
        $actionIds = array_values(array_unique($actionIds, SORT_STRING));

        $idChunks = array_chunk($ids, self::BATCH_SIZE);
        $actionIdChunks = array_chunk($actionIds, self::BATCH_SIZE);
        $chunkCount = max(count($idChunks), count($actionIdChunks));

        for ($i = 0; $i < $chunkCount; $i++) {
            $idChunk = $idChunks[$i] ?? [];
            $actionIdChunk = $actionIdChunks[$i] ?? [];

            $condition = match (true) {
                $idChunk !== [] && $actionIdChunk !== [] => Cond::or(
                    Cond::in(Expr::column(Attribute::ID), $idChunk),
                    Cond::in(Expr::column(Notification::ATTR_ACTION_ID), $actionIdChunk),
                ),
                $idChunk !== [] => Cond::in(Expr::column(Attribute::ID), $idChunk),
                default => Cond::in(Expr::column(Notification::ATTR_ACTION_ID), $actionIdChunk),
            };

            $query = $this->entityManager
                ->getQueryBuilder()
                ->update()
                ->in(Notification::ENTITY_TYPE)
                ->set([Notification::ATTR_READ => true])
                ->where([Notification::ATTR_USER_ID => $user->getId()])
                ->where($condition)
                ->build();

            $this->entityManager->getQueryExecutor()->execute($query);
        }
    }

    /**
     * @param EntityCollection<Notification> $collection
     * @phpstan-ignore method.unused
     */
    private function prepareListItem(
        Notification $entity,
        int $index,
        EntityCollection $collection,
        ?int &$count,
        User $user
    ): void {
        $prevAcl = $this->activeAcl;
        $prevUserId = $this->activeAclUserId;
        $this->activeAcl = $this->resolveUserAcl($user);
        $this->activeAclUserId = $user->getId();

        try {
            $this->prepareListItemInternal($entity, $index, $collection, $count, $user);
        } finally {
            $this->activeAcl = $prevAcl;
            $this->activeAclUserId = $prevUserId;
        }
    }

    /**
     * @param EntityCollection<Notification> $collection
     */
    private function prepareListItemInternal(
        Notification $entity,
        int $index,
        EntityCollection $collection,
        ?int &$count,
        User $user
    ): void {
        $type = $entity->getType();
        $groupType = $entity->getGroupType();

        if (
            $groupType === Notification::GROUP_TYPE_EMAIL_RECEIVED &&
            !$this->canReadScope(Email::ENTITY_TYPE)
        ) {
            $this->dropFromCollection($collection, $index, $count);

            return;
        }

        $rawParentType = $entity->get(Notification::ATTR_RELATED_PARENT_TYPE);
        $rawParentId = $entity->get(Notification::ATTR_RELATED_PARENT_ID);
        $relatedParentType = is_string($rawParentType) && $rawParentType !== '' ? $rawParentType : null;
        $relatedParentId = is_string($rawParentId) && $rawParentId !== '' ? $rawParentId : null;

        if ($relatedParentType !== null) {
            if (!$this->canReadScope($relatedParentType)) {
                $this->dropFromCollection($collection, $index, $count);

                return;
            }

            if (
                $relatedParentId !== null &&
                !$this->canReadRecord(
                    $relatedParentType,
                    $relatedParentId,
                    $user,
                    includeDeleted: $type === Notification::TYPE_ENTITY_REMOVED
                )
            ) {
                $this->dropFromCollection($collection, $index, $count);

                return;
            }
        }

        if (in_array($type, [
            Notification::TYPE_NOTE,
            Notification::TYPE_MENTION_IN_POST,
            Notification::TYPE_USER_REACTION,
        ], true)) {
            $noteId = $this->getNoteId($entity);

            if (!is_string($noteId) || $noteId === '') {
                $this->dropFromCollection($collection, $index, $count);

                return;
            }

            $note = $this->entityManager->getRDBRepositoryByClass(Note::class)->getById($noteId);

            if (!$note) {
                $this->dropFromCollection($collection, $index, $count);
                $this->entityManager->removeEntity($entity);

                return;
            }

            if (
                ($user->isPortal() && $note->get('isInternal')) ||
                !$this->canReadNote($note)
            ) {
                $this->dropFromCollection($collection, $index, $count);

                return;
            }

            $noteRelatedType = $note->getRelatedType();
            $outerRelatedType = ($noteRelatedType !== null && $noteRelatedType !== '' && $noteRelatedType !== Note::ENTITY_TYPE)
                ? $noteRelatedType
                : $relatedParentType;

            $noteHadCreatedBy = is_string($note->get('createdById')) && $note->get('createdById') !== '';
            $noteHadPerson = $this->dataHasPersonAttributes($note->getData());

            $this->prepareSetFields($entity, $outerRelatedType, $user);
            $this->loadNoteFields($note, $entity, $user);

            $isEmailNote = $this->isEmailBackedNote($note);
            $canReadWrappedEmail = !$isEmailNote || $this->canReadWrappedEmailNote($note, $user);

            $this->noteAccessControl->apply($note, $user);

            if ($isEmailNote) {
                $emailFromDenied = !$canReadWrappedEmail || !$this->canReadEmailFrom();
                $noteSenderWasScrubbed = $noteHadCreatedBy && !$note->has('createdById');
                $notePersonWasScrubbed = $noteHadPerson && !$this->dataHasPersonAttributes($note->getData());

                if ($emailFromDenied) {
                    $this->scrubOuterEmailFromFields($entity, $user, scrubFromString: true);
                } elseif (
                    $noteSenderWasScrubbed ||
                    $notePersonWasScrubbed ||
                    $this->outerNotificationHasUnreadablePerson($entity, $user) ||
                    $this->outerEmailNotificationHasUnreadableSender($entity, $user, $note->getData())
                ) {
                    $this->scrubOuterEmailFromFields($entity, $user, scrubFromString: false);
                }
            }

            $entity->set('noteData', $note->getValueMap());

            $canReadParentName = $relatedParentType !== null &&
                $this->canReadEntityName($relatedParentType);

            if ($type === Notification::TYPE_USER_REACTION && $canReadParentName) {
                $entity->loadParentNameField(Notification::FIELD_RELATED_PARENT);
            } elseif ($relatedParentType !== null && !$canReadParentName) {
                $data = $entity->getData();

                if ($data && property_exists($data, 'entityName')) {
                    $cloned = clone $data;
                    unset($cloned->entityName);
                    $entity->set(Notification::FIELD_DATA, $cloned);
                }
            }

            return;
        }

        $data = $entity->getData();
        $related = $entity->getRelated();
        $relatedType = $related?->getEntityType() ?? $entity->get(Notification::ATTR_RELATED_TYPE);
        $relatedId = $related?->getId() ?? $entity->get(Notification::ATTR_RELATED_ID);

        if (!is_string($relatedType) || $relatedType === '') {
            $rawEntityType = $data->entityType ?? null;
            $relatedType = is_string($rawEntityType) && $rawEntityType !== '' ? $rawEntityType : null;
        }

        if (!is_string($relatedId) || $relatedId === '') {
            $rawEntityId = $data->entityId ?? null;
            $relatedId = is_string($rawEntityId) && $rawEntityId !== '' ? $rawEntityId : null;
        }

        if ($type === Notification::TYPE_EMAIL_RECEIVED) {
            if (!$this->canReadScope(Email::ENTITY_TYPE)) {
                $this->dropFromCollection($collection, $index, $count);

                return;
            }

            $relatedType = Email::ENTITY_TYPE;
            $emailIdsToCheck = [];

            if ($relatedId !== null) {
                $emailIdsToCheck[$relatedId] = true;
            }

            $rawEmailId = $data->emailId ?? null;

            if (is_string($rawEmailId) && $rawEmailId !== '') {
                $emailIdsToCheck[$rawEmailId] = true;

                if ($relatedId === null) {
                    $relatedId = $rawEmailId;
                }
            }

            if (
                $emailIdsToCheck === [] &&
                $this->getAcl()->getLevel(Email::ENTITY_TYPE, Table::ACTION_READ) !== Table::LEVEL_ALL
            ) {
                $this->dropFromCollection($collection, $index, $count);

                return;
            }

            foreach (array_map('strval', array_keys($emailIdsToCheck)) as $emId) {
                if (!$this->canReadRecord(Email::ENTITY_TYPE, $emId, $user)) {
                    $this->dropFromCollection($collection, $index, $count);

                    return;
                }
            }
        } elseif ($relatedType !== null && $relatedType !== Note::ENTITY_TYPE) {
            if (!$this->canReadScope($relatedType)) {
                $this->dropFromCollection($collection, $index, $count);

                return;
            }

            if (
                $relatedId !== null &&
                !$this->canReadRecord(
                    $relatedType,
                    $relatedId,
                    $user,
                    includeDeleted: $type === Notification::TYPE_ENTITY_REMOVED
                )
            ) {
                $this->dropFromCollection($collection, $index, $count);

                return;
            }
        }

        $this->prepareSetFields($entity, $relatedType, $user);

        if ($type === Notification::TYPE_EMAIL_RECEIVED) {
            $this->scrubEmailReceivedNotification($entity, $user);
        }
    }

    /**
     * Read-only, zero-mutation visibility predicate mirroring prepareListItemInternal() drop logic.
     *
     * @param array<string, bool> $recordAccessCache
     */
    private function canViewNotification(
        Notification $entity,
        User $user,
        array &$recordAccessCache = [],
    ): bool {
        $type = $entity->getType();
        $groupType = $entity->getGroupType();

        if (
            $groupType === Notification::GROUP_TYPE_EMAIL_RECEIVED &&
            !$this->canReadScope(Email::ENTITY_TYPE)
        ) {
            return false;
        }

        $rawParentType = $entity->get(Notification::ATTR_RELATED_PARENT_TYPE);
        $rawParentId = $entity->get(Notification::ATTR_RELATED_PARENT_ID);
        $relatedParentType = is_string($rawParentType) && $rawParentType !== '' ? $rawParentType : null;
        $relatedParentId = is_string($rawParentId) && $rawParentId !== '' ? $rawParentId : null;

        if ($relatedParentType !== null) {
            if (!$this->canReadScope($relatedParentType)) {
                return false;
            }

            if (
                $relatedParentId !== null &&
                !$this->canReadRecordCached(
                    $relatedParentType,
                    $relatedParentId,
                    $user,
                    $type === Notification::TYPE_ENTITY_REMOVED,
                    $recordAccessCache
                )
            ) {
                return false;
            }
        }

        if (in_array($type, [
            Notification::TYPE_NOTE,
            Notification::TYPE_MENTION_IN_POST,
            Notification::TYPE_USER_REACTION,
        ], true)) {
            $noteId = $this->getNoteId($entity);

            if (!is_string($noteId) || $noteId === '') {
                return false;
            }

            $note = $this->entityManager->getRDBRepositoryByClass(Note::class)->getById($noteId);

            if (!$note) {
                return false;
            }

            if (
                ($user->isPortal() && $note->get('isInternal')) ||
                !$this->canReadNote($note)
            ) {
                return false;
            }

            return true;
        }

        $data = $entity->getData();
        $related = $entity->getRelated();
        $relatedType = $related?->getEntityType() ?? $entity->get(Notification::ATTR_RELATED_TYPE);
        $relatedId = $related?->getId() ?? $entity->get(Notification::ATTR_RELATED_ID);

        if (!is_string($relatedType) || $relatedType === '') {
            $rawEntityType = $data->entityType ?? null;
            $relatedType = is_string($rawEntityType) && $rawEntityType !== '' ? $rawEntityType : null;
        }

        if (!is_string($relatedId) || $relatedId === '') {
            $rawEntityId = $data->entityId ?? null;
            $relatedId = is_string($rawEntityId) && $rawEntityId !== '' ? $rawEntityId : null;
        }

        if ($type === Notification::TYPE_EMAIL_RECEIVED) {
            if (!$this->canReadScope(Email::ENTITY_TYPE)) {
                return false;
            }

            $emailIdsToCheck = [];

            if ($relatedId !== null) {
                $emailIdsToCheck[$relatedId] = true;
            }

            $rawEmailId = $data->emailId ?? null;

            if (is_string($rawEmailId) && $rawEmailId !== '') {
                $emailIdsToCheck[$rawEmailId] = true;
            }

            if (
                $emailIdsToCheck === [] &&
                $this->getAcl()->getLevel(Email::ENTITY_TYPE, Table::ACTION_READ) !== Table::LEVEL_ALL
            ) {
                return false;
            }

            foreach (array_map('strval', array_keys($emailIdsToCheck)) as $emId) {
                if (!$this->canReadRecordCached(Email::ENTITY_TYPE, $emId, $user, false, $recordAccessCache)) {
                    return false;
                }
            }

            return true;
        }

        if ($relatedType !== null && $relatedType !== Note::ENTITY_TYPE) {
            if (!$this->canReadScope($relatedType)) {
                return false;
            }

            if (
                $relatedId !== null &&
                !$this->canReadRecordCached(
                    $relatedType,
                    $relatedId,
                    $user,
                    $type === Notification::TYPE_ENTITY_REMOVED,
                    $recordAccessCache
                )
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, bool> $recordAccessCache
     */
    private function canReadRecordCached(
        string $entityType,
        string $id,
        User $viewer,
        bool $includeDeleted,
        array &$recordAccessCache,
    ): bool {
        $cacheKey = $entityType . "\0" . $id . "\0" . ($includeDeleted ? '1' : '0');

        if (!array_key_exists($cacheKey, $recordAccessCache)) {
            $recordAccessCache[$cacheKey] = $this->canReadRecord(
                $entityType,
                $id,
                $viewer,
                includeDeleted: $includeDeleted
            );
        }

        return $recordAccessCache[$cacheKey];
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    public function getNotReadCount(User $user): int
    {
        return $this->withUserAcl($user, function () use ($user): int {
            $groupingEnabled = $this->isGroupingEnabled($user);
            $batchParams = SearchParams::create()->withMaxSize(self::NOT_READ_COUNT_BATCH_SIZE);
            $cursorBeforeNumber = null;
            $count = 0;
            $batches = 0;
            /** @var array<string, bool> $recordAccessCache */
            $recordAccessCache = [];

            while ($batches < self::MAX_NOT_READ_COUNT_BATCHES) {
                $batches++;

                $queryBuilder = $groupingEnabled
                    ? $this->prepareGroupingQueryBuilder($user, $batchParams, notRead: true, beforeNumber: $cursorBeforeNumber)
                    : $this->prepareQueryBuilder($user, $batchParams, notRead: true, beforeNumber: $cursorBeforeNumber);

                $queryBuilder->limit(0, self::NOT_READ_COUNT_BATCH_SIZE);
                $query = $queryBuilder->build();

                if ($query instanceof Union) {
                    $rawCollection = $this->fetchAndPrepareCollectionFromUnion($query);
                } else {
                    $rawCollection = $this->entityManager
                        ->getRDBRepositoryByClass(Notification::class)
                        ->clone($query)
                        ->find();
                }

                $rawList = [...$rawCollection];

                foreach ($rawList as $item) {
                    if ($item instanceof Notification && $this->canViewNotification($item, $user, $recordAccessCache)) {
                        $count++;
                    }
                }

                if (count($rawList) < self::NOT_READ_COUNT_BATCH_SIZE) {
                    break;
                }

                $lastNumber = $this->extractCursorNumber($rawList);

                if ($lastNumber === null || !$this->isStrictlyBeforeCursor($lastNumber, $cursorBeforeNumber)) {
                    break;
                }

                $cursorBeforeNumber = $lastNumber;
            }

            return $count;
        });
    }

    public function markAllRead(string $userId): bool
    {
        $update = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Notification::ENTITY_TYPE)
            ->set(['read' => true])
            ->where([
                'userId' => $userId,
                'read' => false,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);

        return true;
    }

    /**
     * @return string[]
     */
    private function getIgnoreScopeList(): array
    {
        $ignoreScopeList = [];

        $scopes = $this->metadata->get('scopes', []);

        if (!is_array($scopes)) {
            return [];
        }

        foreach ($scopes as $scope => $item) {
            if (!is_string($scope) || !is_array($item) || empty($item['entity']) || !empty($item['skipRebuild'])) {
                continue;
            }

            if (!$this->canReadScope($scope)) {
                $ignoreScopeList[] = $scope;
            }
        }

        return $ignoreScopeList;
    }

    private function getNoteId(Notification $entity): ?string
    {
        $noteId = null;

        $data = $entity->getData();

        if ($data) {
            $noteId = $data->noteId ?? null;
        }

        if ($entity->getRelated()?->getEntityType() === Note::ENTITY_TYPE) {
            $noteId = $entity->getRelated()->getId();
        }

        return $noteId;
    }

    private function loadNoteFields(Note $note, Notification $notification, ?User $viewer = null): void
    {
        $parentId = $note->getParentId();
        $parentType = $note->getParentType();

        if ($parentId && $parentType) {
            if ($notification->getType() !== Notification::TYPE_USER_REACTION) {
                if ($this->canReadEntityName($parentType)) {
                    $note->loadParentNameField(Field::PARENT);
                } else {
                    $note->clear(Field::PARENT . 'Name');
                }
            }
        } else if (!$note->isGlobal()) {
            $targetType = $note->getTargetType();

            if (!$targetType || $targetType === Note::TARGET_USERS) {
                $this->loadAndFilterNoteLinkMultiple($note, 'users', User::ENTITY_TYPE, $viewer);
            }

            if ($targetType !== Note::TARGET_USERS) {
                if (!$targetType || $targetType === Note::TARGET_TEAMS) {
                    $this->loadAndFilterNoteLinkMultiple($note, Field::TEAMS, Team::ENTITY_TYPE, $viewer);
                } else if ($targetType === Note::TARGET_PORTALS) {
                    $this->loadAndFilterNoteLinkMultiple($note, 'portals', Portal::ENTITY_TYPE, $viewer);
                }
            }
        }

        $relatedId = $note->getRelatedId();
        $relatedType = $note->getRelatedType();

        if (
            $relatedId &&
            $relatedType &&
            $notification->getType() !== Notification::TYPE_USER_REACTION
        ) {
            $canReadRelated = $relatedType === Note::ENTITY_TYPE ||
                $this->canReadRecord($relatedType, $relatedId, $viewer);

            if ($canReadRelated && $this->canReadEntityName($relatedType)) {
                $note->loadParentNameField(Note::FIELD_RELATED);
            } else {
                $note->clear(Note::FIELD_RELATED . 'Name');
            }
        }

        if ($notification->getType() !== Notification::TYPE_USER_REACTION) {
            $isEmailNote = $this->isEmailBackedNote($note);

            if ($isEmailNote && !$this->canReadEmailAttachments()) {
                $note->clear('attachmentsIds');
                $note->clear('attachmentsNames');
                $note->clear('attachmentsTypes');
            } else {
                $this->loadAndFilterNoteLinkMultiple($note, 'attachments', Attachment::ENTITY_TYPE, $viewer);
            }
        }

        $this->scrubNoteAuthorFields($note, $viewer);
    }

    private function loadAndFilterNoteLinkMultiple(
        Note $note,
        string $field,
        string $targetEntityType,
        ?User $viewer = null,
    ): void {
        if (
            !$this->canReadNoteLinkField($field) ||
            !$this->canReadScope($targetEntityType)
        ) {
            $this->clearNoteLinkMultipleField($note, $field);

            return;
        }

        $note->loadLinkMultipleField($field);

        $this->filterNoteLinkMultipleField($note, $field, $targetEntityType, $viewer);
    }

    /**
     * @param array<string, bool> $recordAccessCache
     * @param array<string, array<string, ?Entity>> $preloadedEntities
     * @param array<string, array<string, true>> $preloadedAbsent
     * @param array<string, 'system'|'readable'|'denied'> $userActorAccessCache
     */
    private function filterNoteLinkMultipleField(
        Note $note,
        string $field,
        string $targetEntityType,
        ?User $viewer = null,
        array &$recordAccessCache = [],
        array &$preloadedEntities = [],
        bool $useChunkCache = false,
        array $preloadedAbsent = [],
        array &$userActorAccessCache = [],
    ): void {
        $rawIds = $note->get($field . 'Ids');

        if (!is_array($rawIds)) {
            return;
        }

        $canReadName = $this->canReadEntityName($targetEntityType);
        $rawNames = $note->get($field . 'Names');
        $rawTypes = $field === 'attachments' ? $note->get('attachmentsTypes') : null;

        /** @var string[] $keptIds */
        $keptIds = [];
        $keptNames = (object) [];
        $keptTypes = (object) [];

        foreach ($rawIds as $id) {
            if (!is_string($id) || $id === '') {
                continue;
            }

            $canRead = $useChunkCache && $viewer !== null
                ? $this->canReadRecordInChunk(
                    $targetEntityType,
                    $id,
                    $viewer,
                    false,
                    $recordAccessCache,
                    $preloadedEntities,
                    $preloadedAbsent,
                    $userActorAccessCache,
                )
                : $this->canReadRecord($targetEntityType, $id, $viewer);

            if (!$canRead) {
                continue;
            }

            $keptIds[] = $id;

            if ($canReadName) {
                if ($rawNames instanceof stdClass && property_exists($rawNames, $id)) {
                    $keptNames->$id = $rawNames->$id;
                } elseif (is_array($rawNames) && array_key_exists($id, $rawNames)) {
                    $keptNames->$id = $rawNames[$id];
                }
            }

            if ($field === 'attachments') {
                if ($rawTypes instanceof stdClass && property_exists($rawTypes, $id)) {
                    $keptTypes->$id = $rawTypes->$id;
                } elseif (is_array($rawTypes) && array_key_exists($id, $rawTypes)) {
                    $keptTypes->$id = $rawTypes[$id];
                }
            }
        }

        $wasFetched = $note->hasFetched($field . 'Ids');

        $note->set($field . 'Ids', $keptIds);

        if ($wasFetched) {
            $note->setFetched($field . 'Ids', $keptIds);
        }

        if ($canReadName) {
            $note->set($field . 'Names', $keptNames);

            if ($wasFetched) {
                $note->setFetched($field . 'Names', $keptNames);
            }
        } else {
            $note->clear($field . 'Names');
        }

        if ($field === 'attachments') {
            $note->set('attachmentsTypes', $keptTypes);

            if ($wasFetched) {
                $note->setFetched('attachmentsTypes', $keptTypes);
            }
        }
    }

    /**
     * @param array<string, 'system'|'readable'|'denied'> $userActorAccessCache
     * @param array<string, array<string, ?Entity>> $preloadedEntities
     * @param array<string, array<string, true>> $preloadedAbsent
     */
    private function scrubNoteAuthorFields(
        Note $note,
        ?User $viewer = null,
        array &$userActorAccessCache = [],
        array $preloadedEntities = [],
        array $preloadedAbsent = [],
        bool $useChunkCache = false,
    ): void {
        $this->scrubNoteCreatedByFields(
            $note,
            $viewer,
            $userActorAccessCache,
            $preloadedEntities,
            $preloadedAbsent,
            $useChunkCache,
        );
        $this->scrubNoteModifiedByFields(
            $note,
            $viewer,
            $userActorAccessCache,
            $preloadedEntities,
            $preloadedAbsent,
            $useChunkCache,
        );
    }

    /**
     * @param array<string, 'system'|'readable'|'denied'> $userActorAccessCache
     * @param array<string, array<string, ?Entity>> $preloadedEntities
     * @param array<string, array<string, true>> $preloadedAbsent
     */
    private function scrubNoteCreatedByFields(
        Note $note,
        ?User $viewer = null,
        array &$userActorAccessCache = [],
        array $preloadedEntities = [],
        array $preloadedAbsent = [],
        bool $useChunkCache = false,
    ): void {
        $rawCreatedById = $note->get('createdById');
        $createdById = is_string($rawCreatedById) && $rawCreatedById !== '' ? $rawCreatedById : null;

        if ($createdById !== null) {
            $actorAccess = $useChunkCache
                ? $this->resolveUserActorAccessInChunk(
                    $createdById,
                    $viewer,
                    $userActorAccessCache,
                    $preloadedEntities,
                    $preloadedAbsent,
                )
                : $this->resolveUserActorAccess($createdById, $viewer);

            if ($actorAccess === 'system') {
                return;
            }

            if ($actorAccess !== 'readable') {
                $note->clear('createdById');
                $note->clear('createdByName');
                $note->clear('createdByGender');

                return;
            }
        } elseif (!$this->canReadScope(User::ENTITY_TYPE)) {
            $note->clear('createdById');
            $note->clear('createdByName');
            $note->clear('createdByGender');

            return;
        }

        if (!$this->canReadEntityName(User::ENTITY_TYPE)) {
            $note->clear('createdByName');
        }

        if (!$this->canReadUserGender()) {
            $note->clear('createdByGender');
        }
    }

    /**
     * @param array<string, 'system'|'readable'|'denied'> $userActorAccessCache
     * @param array<string, array<string, ?Entity>> $preloadedEntities
     * @param array<string, array<string, true>> $preloadedAbsent
     */
    private function scrubNoteModifiedByFields(
        Note $note,
        ?User $viewer = null,
        array &$userActorAccessCache = [],
        array $preloadedEntities = [],
        array $preloadedAbsent = [],
        bool $useChunkCache = false,
    ): void {
        $rawModifiedById = $note->get('modifiedById');
        $modifiedById = is_string($rawModifiedById) && $rawModifiedById !== '' ? $rawModifiedById : null;

        if ($modifiedById !== null) {
            $actorAccess = $useChunkCache
                ? $this->resolveUserActorAccessInChunk(
                    $modifiedById,
                    $viewer,
                    $userActorAccessCache,
                    $preloadedEntities,
                    $preloadedAbsent,
                )
                : $this->resolveUserActorAccess($modifiedById, $viewer);

            if ($actorAccess === 'system') {
                return;
            }

            if ($actorAccess !== 'readable') {
                $note->clear('modifiedById');
                $note->clear('modifiedByName');

                return;
            }
        } elseif (!$this->canReadScope(User::ENTITY_TYPE)) {
            $note->clear('modifiedById');
            $note->clear('modifiedByName');

            return;
        }

        if (!$this->canReadEntityName(User::ENTITY_TYPE)) {
            $note->clear('modifiedByName');
        }
    }

    private function getActionIdWhere(string $userId): WhereItem
    {
        return Cond::or(
            Expr::isNull(Expr::column('actionId')),
            Cond::and(
                Expr::isNotNull(Expr::column('actionId')),
                Cond::not(
                    Cond::exists(
                        SelectBuilder::create()
                            ->from(Notification::ENTITY_TYPE, 'sub')
                            ->select('id')
                            ->where(
                                Cond::equal(
                                    Expr::column('sub.actionId'),
                                    Expr::column('notification.actionId')
                                )
                            )
                            ->where(
                                Cond::less(
                                    Expr::column('sub.number'),
                                    Expr::column('notification.number')
                                )
                            )
                            ->where([Notification::ATTR_USER_ID => $userId])
                            ->build()
                    )
                )
            )
        );
    }

    /**
     * @param EntityCollection<Notification> $collection
     * @return array<int|string, int>
     */
    private function getActionGroupedCountMap(EntityCollection $collection, string $userId): array
    {
        if (!$this->isActionGroupingEnabled()) {
            return [];
        }

        /** @var array<string, string> $actionIdMap */
        $actionIdMap = [];

        foreach ($collection as $notification) {
            $actionId = $notification->getActionId();

            if ($actionId !== null && $actionId !== '') {
                $actionIdMap[$actionId] = $actionId;
            }
        }

        if ($actionIdMap === []) {
            return [];
        }

        /** @var array<int|string, int> $groupedCountMap */
        $groupedCountMap = [];

        foreach (array_chunk(array_values($actionIdMap), self::BATCH_SIZE) as $chunk) {
            $countsQuery = SelectBuilder::create()
                ->from(Notification::ENTITY_TYPE)
                ->select(Expr::count(Expr::column(Attribute::ID)), 'count')
                ->select(Expr::column(Notification::ATTR_ACTION_ID))
                ->where([
                    Notification::ATTR_ACTION_ID => $chunk,
                    Notification::ATTR_USER_ID => $userId,
                ])
                ->group(Expr::column(Notification::ATTR_ACTION_ID))
                ->build();

            $rows = $this->entityManager->getQueryExecutor()->execute($countsQuery)->fetchAll();

            foreach ($rows as $row) {
                $actionId = $row[Notification::ATTR_ACTION_ID] ?? null;

                if ((!is_string($actionId) && !is_int($actionId)) || $actionId === '') {
                    continue;
                }

                $groupedCountMap[(string) $actionId] = (int) ($row['count'] ?? 0);
            }
        }

        return $groupedCountMap;
    }

    private function isActionGroupingEnabled(): bool
    {
        // @todo Param in preferences?
        return (bool) ($this->config->get('notificationGrouping') ?? true);
    }

    /**
     * @param array<string, 'system'|'readable'|'denied'> $userActorAccessCache
     * @param array<string, array<string, ?Entity>> $preloadedEntities
     * @param array<string, array<string, true>> $preloadedAbsent
     */
    private function prepareSetFields(
        Notification $entity,
        ?string $relatedType = null,
        ?User $viewer = null,
        array &$userActorAccessCache = [],
        array $preloadedEntities = [],
        array $preloadedAbsent = [],
        bool $useChunkCache = false,
    ): void {
        $data = $entity->getData();
        $relatedName = $data->relatedName ?? null;
        $createdByName = $data->createdByName ?? null;
        $dataChanged = false;
        $clonedData = $data ? clone $data : null;

        if ($relatedType !== null && $relatedType !== Note::ENTITY_TYPE) {
            if ($this->canReadEntityName($relatedType)) {
                if ($entity->getRelated() && $relatedName !== null) {
                    $entity->set('relatedName', $relatedName);
                }
            } else {
                $entity->clear('relatedName');

                if ($clonedData) {
                    if (property_exists($clonedData, 'relatedName')) {
                        unset($clonedData->relatedName);
                        $dataChanged = true;
                    }

                    if (property_exists($clonedData, 'entityName')) {
                        unset($clonedData->entityName);
                        $dataChanged = true;
                    }

                    if (property_exists($clonedData, 'emailName')) {
                        unset($clonedData->emailName);
                        $dataChanged = true;
                    }
                }
            }
        } elseif ($entity->getRelated() && $relatedName !== null) {
            $entity->set('relatedName', $relatedName);
        }

        $rawCreatedById = $entity->getCreatedBy()?->getId() ?? $entity->get('createdById');
        $createdById = is_string($rawCreatedById) && $rawCreatedById !== '' ? $rawCreatedById : null;
        $rawDataUserId = $clonedData->userId ?? null;
        $dataUserId = is_string($rawDataUserId) && $rawDataUserId !== '' ? $rawDataUserId : null;

        $canReadUserName = $this->canReadEntityName(User::ENTITY_TYPE);
        $createdByAccess = $createdById !== null
            ? (
                $useChunkCache
                    ? $this->resolveUserActorAccessInChunk(
                        $createdById,
                        $viewer,
                        $userActorAccessCache,
                        $preloadedEntities,
                        $preloadedAbsent,
                    )
                    : $this->resolveUserActorAccess($createdById, $viewer)
            )
            : 'none';
        $dataUserAccess = $dataUserId !== null
            ? (
                $dataUserId === $createdById
                    ? $createdByAccess
                    : (
                        $useChunkCache
                            ? $this->resolveUserActorAccessInChunk(
                                $dataUserId,
                                $viewer,
                                $userActorAccessCache,
                                $preloadedEntities,
                                $preloadedAbsent,
                            )
                            : $this->resolveUserActorAccess($dataUserId, $viewer)
                    )
            )
            : 'none';

        if ($createdByAccess === 'denied') {
            $entity->clear('createdById');
            $entity->clear('createdByName');

            if ($clonedData) {
                if (property_exists($clonedData, 'createdByName')) {
                    unset($clonedData->createdByName);
                    $dataChanged = true;
                }

                if ($dataUserId === null && property_exists($clonedData, 'userName')) {
                    unset($clonedData->userName);
                    $dataChanged = true;
                }
            }
        } elseif ($createdByAccess === 'system' || $canReadUserName) {
            if ($entity->getCreatedBy() && $createdByName !== null) {
                $entity->set('createdByName', $createdByName);
            }
        } else {
            $entity->clear('createdByName');

            if ($clonedData && property_exists($clonedData, 'createdByName')) {
                unset($clonedData->createdByName);
                $dataChanged = true;
            }
        }

        if ($dataUserAccess === 'denied') {
            if ($clonedData) {
                if (property_exists($clonedData, 'userId')) {
                    unset($clonedData->userId);
                    $dataChanged = true;
                }

                if (property_exists($clonedData, 'userName')) {
                    unset($clonedData->userName);
                    $dataChanged = true;
                }
            }
        } elseif (
            $dataUserAccess !== 'system' &&
            !(
                $entity->getType() !== Notification::TYPE_EMAIL_RECEIVED &&
                $dataUserAccess === 'none' &&
                $createdByAccess === 'system'
            ) &&
            !$canReadUserName
        ) {
            if ($clonedData && property_exists($clonedData, 'userName')) {
                unset($clonedData->userName);
                $dataChanged = true;
            }
        }

        if ($dataChanged && $clonedData !== null) {
            $entity->set(Notification::FIELD_DATA, $clonedData);
        }
    }

    private function isGroupingEnabled(User $user): bool
    {
        return $this->preferencesProvider->tryGet($user->getId())?->get('notificationGrouping') ?? false;
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function prepareGroupingQueryBuilder(
        User $user,
        SearchParams $searchParams,
        bool $notRead = false,
        ?string $beforeNumber = null,
    ): UnionBuilder {

        $noteGroupBuilder = $this->prepareNoteGroupBuilder(
            searchParams: $searchParams,
            user: $user,
            notRead: $notRead,
            beforeNumber: $beforeNumber,
        );

        $emailGroupBuilder = $this->prepareEmailGroupBuilder(
            searchParams: $searchParams,
            user: $user,
            notRead: $notRead,
            beforeNumber: $beforeNumber,
        );

        $restBuilder = $this->prepareRestBuilder(
            searchParams: $searchParams,
            user: $user,
            notRead: $notRead,
            beforeNumber: $beforeNumber,
        );

        return UnionBuilder::create()
            ->query($noteGroupBuilder->build())
            ->query($emailGroupBuilder->build())
            ->query($restBuilder->build())
            ->order(Notification::ATTR_NUMBER, Order::DESC);
    }

    /**
     * @param RDBSelectBuilder<Notification>|SelectBuilder $builder
     */
    private function applyRelatedAccess(RDBSelectBuilder|SelectBuilder $builder): void
    {
        $ignoreScopeList = $this->getIgnoreScopeList();

        if ($ignoreScopeList === []) {
            return;
        }

        $builder->where([
            'OR' => [
                Notification::ATTR_RELATED_PARENT_TYPE => null,
                Notification::ATTR_RELATED_PARENT_TYPE . '!=' => $ignoreScopeList,
            ],
        ]);

        $builder->where([
            'OR' => [
                Notification::ATTR_RELATED_TYPE => null,
                Notification::ATTR_RELATED_TYPE . '!=' => $ignoreScopeList,
            ],
        ]);
    }

    /**
     * @return EntityCollection<Notification>
     */
    private function fetchAndPrepareCollectionFromUnion(Union $query): EntityCollection
    {
        $sth = $this->entityManager->getQueryExecutor()->execute($query);

        /** @var EntityCollection<Notification> $collection */
        $collection = $this->entityManager->getCollectionFactory()->create(Notification::ENTITY_TYPE);

        while ($row = $sth->fetch(PDO::FETCH_ASSOC)) {
            $entity = $this->entityManager->getRDBRepositoryByClass(Notification::class)->getNew();

            $entity->setMultiple($row);
            $entity->setAsFetched();

            $collection[] = $entity;
        }

        return $collection;
    }

    /**
     * @return Selection[]
     */
    private function getNullNoGroupSelections(): array
    {
        return array_map(function ($attribute) {
            $raw = null;

            if ($attribute === Attribute::DELETED) {
                $raw = false;
            }

            return Selection::create(Expr::value($raw), $attribute);
        }, $this->noGroupAttributes);
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function prepareQueryBuilder(
        User $user,
        SearchParams $searchParams,
        bool $notRead = false,
        ?string $beforeNumber = null,
    ): SelectBuilder {
        return $this->withUserAcl($user, function () use ($user, $searchParams, $notRead, $beforeNumber): SelectBuilder {
            $builder = $this->selectBuilderFactory
                ->create()
                ->from(Notification::ENTITY_TYPE)
                ->withSearchParams($searchParams)
                ->withComplexExpressionsForbidden()
                ->buildQueryBuilder()
                ->where([Notification::ATTR_USER_ID => $user->getId()])
                ->order([])
                ->order(Notification::ATTR_NUMBER, SearchParams::ORDER_DESC);

            if ($notRead) {
                $builder->where([Notification::ATTR_READ => false]);
            }

            if ($beforeNumber !== null && $beforeNumber !== '') {
                $builder->where([Notification::ATTR_NUMBER . '<' => $beforeNumber]);
            }

            $this->applyRelatedAccess($builder);

            if (!$this->canReadScope(Email::ENTITY_TYPE)) {
                $builder->where([
                    'OR' => [
                        Notification::FIELD_TYPE => null,
                        Notification::FIELD_TYPE . '!=' => Notification::TYPE_EMAIL_RECEIVED,
                    ],
                ]);
            }

            if ($this->isActionGroupingEnabled()) {
                $builder->where($this->getActionIdWhere($user->getId()));
            }

            return $builder;
        });
    }

    /**
     * Strip inner offset from union branch params (only outer UnionBuilder applies offset)
     * and expand per-branch limit to cover offset + limit + 1.
     */
    private function prepareUnionBranchSearchParams(SearchParams $searchParams): SearchParams
    {
        $branchOffset = max(0, $searchParams->getOffset() ?? 0);
        $branchMaxSize = $searchParams->getMaxSize();

        if ($searchParams->getOffset() !== null) {
            $searchParams = $searchParams->withOffset(null);
        }

        if ($branchMaxSize !== null && $branchMaxSize > 0) {
            $expanded = $branchOffset > PHP_INT_MAX - $branchMaxSize - 1
                ? PHP_INT_MAX
                : $branchOffset + $branchMaxSize + 1;

            $searchParams = $searchParams->withMaxSize($expanded);
        }

        return $searchParams;
    }

    private function buildReadableEntityIdSubQuery(string $entityType, User $user): Select
    {
        return $this->selectBuilderFactory
            ->create()
            ->from($entityType)
            ->forUser($user)
            ->withAccessControlFilter()
            ->buildQueryBuilder()
            ->select([Attribute::ID])
            ->order([])
            ->limit(null, null)
            ->build();
    }

    private function buildReadableEmailIdSubQuery(User $user): Select
    {
        return $this->buildReadableEntityIdSubQuery(Email::ENTITY_TYPE, $user);
    }

    /**
     * @return string[]
     */
    private function getRestrictedRelatedScopes(?User $user = null): array
    {
        $restricted = [];
        $acl = $this->getAcl();
        $scopes = $this->metadata->get('scopes', []);

        if (!is_array($scopes)) {
            return [];
        }

        $isAdmin = $acl->checkAdmin();
        $isSuperAdmin = $user !== null && $user->isSuperAdmin() && $isAdmin;

        foreach ($scopes as $scope => $item) {
            if (
                !is_string($scope) ||
                !is_array($item) ||
                empty($item['entity']) ||
                !empty($item['skipRebuild']) ||
                $scope === Note::ENTITY_TYPE
            ) {
                continue;
            }

            if (!$this->canReadScope($scope)) {
                continue;
            }

            if (
                !$this->entityManager->hasRepository($scope) ||
                !$this->entityManager->getRepository($scope) instanceof RDBRepository
            ) {
                continue;
            }

            try {
                $level = $acl->getLevel($scope, Table::ACTION_READ);
            } catch (AclNotImplemented) {
                continue;
            }

            $hasSelectFilterMap = !empty($this->metadata->get(['selectDefs', $scope, 'accessControlFilterClassNameMap']));
            $hasSelectMandatory = !empty($this->metadata->get(['selectDefs', $scope, 'accessControlFilterClassNameMap', 'mandatory']));
            $hasSelectResolver = !empty($this->metadata->get(['selectDefs', $scope, 'accessControlFilterResolverClassName']));

            if ($level === Table::LEVEL_ALL) {
                if (
                    ($scope === User::ENTITY_TYPE && !$isSuperAdmin) ||
                    (!$isAdmin && $hasSelectMandatory)
                ) {
                    $restricted[] = $scope;
                }

                continue;
            }

            if ($level === Table::LEVEL_NO) {
                if (!$isAdmin && ($hasSelectResolver || $hasSelectFilterMap)) {
                    $restricted[] = $scope;
                }

                continue;
            }

            $restricted[] = $scope;
        }

        return $restricted;
    }

    private function isEmailBackedNote(Note $note): bool
    {
        if (in_array($note->getType(), [Note::TYPE_EMAIL_SENT, Note::TYPE_EMAIL_RECEIVED], true)) {
            return true;
        }

        if ($note->getRelatedType() === Email::ENTITY_TYPE) {
            return true;
        }

        $dataEmailId = $note->getData()->emailId ?? null;

        return is_string($dataEmailId) && $dataEmailId !== '';
    }

    /**
     * Non-object / boolean RDB scopes that pass checkScope(READ) for non-admins
     * and define a custom PHP AccessChecker without an SQL Select AccessControlFilterResolver.
     *
     * @return string[]
     */
    private function getPhpOnlyRestrictedScopes(?User $user = null): array
    {
        $acl = $this->getAcl();
        $isPortalAcl = $acl instanceof PortalAcl;

        if (
            ($user !== null && $user->isEffectiveAdmin() && !$user->isPortal()) ||
            ($user === null && !$isPortalAcl && $acl->checkAdmin())
        ) {
            return [];
        }

        $scopes = $this->metadata->get('scopes', []);

        if (!is_array($scopes)) {
            return [];
        }

        $phpOnly = [];
        $checkerKey = $isPortalAcl ? 'portalAccessCheckerClassName' : 'accessCheckerClassName';
        $resolverKey = $isPortalAcl
            ? 'portalAccessControlFilterResolverClassName'
            : 'accessControlFilterResolverClassName';
        $allFilterKey = $isPortalAcl ? 'portalAll' : 'all';

        foreach ($scopes as $scope => $item) {
            if (
                !is_string($scope) ||
                !is_array($item) ||
                empty($item['entity']) ||
                !empty($item['skipRebuild']) ||
                $scope === Note::ENTITY_TYPE
            ) {
                continue;
            }

            if (!$this->canReadScope($scope)) {
                continue;
            }

            try {
                $level = $acl->getLevel($scope, Table::ACTION_READ);
            } catch (AclNotImplemented) {
                continue;
            }

            if ($level !== Table::LEVEL_NO) {
                continue;
            }

            if ($this->metadata->get(['selectDefs', $scope, $resolverKey])) {
                continue;
            }

            $filterMap = $this->metadata->get(['selectDefs', $scope, 'accessControlFilterClassNameMap']);
            $hasLevelSqlFilter = is_array($filterMap) && !empty($filterMap[$allFilterKey]);

            if (!$hasLevelSqlFilter && $this->metadata->get(['aclDefs', $scope, $checkerKey])) {
                $phpOnly[] = $scope;
            }
        }

        return $phpOnly;
    }

    /**
     * @return string[]
     */
    private function getIgnoreStreamParentScopeList(): array
    {
        $ignore = [];
        $scopes = $this->metadata->get('scopes', []);

        if (!is_array($scopes)) {
            return [];
        }

        foreach ($scopes as $scope => $item) {
            if (!is_string($scope) || !is_array($item) || empty($item['entity']) || !empty($item['skipRebuild'])) {
                continue;
            }

            if (!$this->canReadScope($scope) || !$this->canStreamScope($scope)) {
                $ignore[] = $scope;
            }
        }

        return $ignore;
    }

    /**
     * @param string[] $restrictedScopes
     */
    private function buildRestrictedRelatedTypeGuard(
        array $restrictedScopes,
        User $user,
        string $typeColumn = 'relatedType',
        string $idColumn = 'relatedId',
    ): OrGroup {
        $orBranches = [
            Expr::isNull(Expr::column($idColumn)),
            Expr::isNull(Expr::column($typeColumn)),
            Cond::notIn(Expr::column($typeColumn), $restrictedScopes),
        ];

        foreach ($restrictedScopes as $scope) {
            $orBranches[] = AndGroup::create(
                Cond::equal(Expr::column($typeColumn), Expr::value($scope)),
                Cond::in(Expr::column($idColumn), $this->buildReadableEntityIdSubQuery($scope, $user))
            );
        }

        return OrGroup::create(...$orBranches);
    }

    private function buildStreamableEntityIdSubQuery(string $entityType, User $user, string $streamLevel): ?Select
    {
        $streamFilterName = $user->isPortal()
            ? match ($streamLevel) {
                Table::LEVEL_OWN => 'portalOnlyOwn',
                PortalTable::LEVEL_ACCOUNT => 'portalOnlyAccount',
                PortalTable::LEVEL_CONTACT => 'portalOnlyContact',
                Table::LEVEL_ALL => 'portalAll',
                default => null,
            }
            : match ($streamLevel) {
                Table::LEVEL_OWN => 'onlyOwn',
                Table::LEVEL_TEAM => 'onlyTeam',
                default => null,
            };

        if ($streamFilterName === null || $this->injectableFactory === null) {
            return null;
        }

        $activeAcl = $this->getAcl();
        $bindingsBuilder = BindingContainerBuilder::create()
            ->bindInstance(Acl::class, $activeAcl);

        if ($this->aclManager !== null) {
            $bindingsBuilder->bindInstance(AclManager::class, $this->aclManager);
        }

        if ($user->isPortal()) {
            if (
                !$activeAcl instanceof PortalAcl ||
                ($this->aclManager !== null && !$this->aclManager instanceof PortalAclManager)
            ) {
                return null;
            }

            $bindingsBuilder->bindInstance(PortalAcl::class, $activeAcl);

            if ($this->aclManager instanceof PortalAclManager) {
                $bindingsBuilder->bindInstance(PortalAclManager::class, $this->aclManager);
            }
        }

        $filterFactory = $this->injectableFactory->createWithBinding(
            AccessControlFilterFactory::class,
            $bindingsBuilder->build()
        );

        if (!$filterFactory->has($entityType, $streamFilterName)) {
            return null;
        }

        $streamBuilder = SelectBuilder::create()
            ->from($entityType)
            ->select([Attribute::ID])
            ->where([Attribute::DELETED => false]);

        if ($filterFactory->has($entityType, 'mandatory')) {
            $filterFactory->create($entityType, $user, 'mandatory')->apply($streamBuilder);
        }

        $filterFactory->create($entityType, $user, $streamFilterName)->apply($streamBuilder);

        return $streamBuilder
            ->select([Attribute::ID])
            ->order([])
            ->limit(null, null)
            ->build();
    }

    private function buildNoEmailIdDataCondition(string $dataColumn): OrGroup
    {
        $dataExpr = Expr::column($dataColumn);

        return OrGroup::create(
            Expr::isNull($dataExpr),
            AndGroup::create(
                Cond::equal(Expr::binary(Expr::replace($dataExpr, 'emailId', '')), Expr::binary($dataExpr)),
                Cond::equal(Expr::binary(Expr::replace($dataExpr, '\\u', '')), Expr::binary($dataExpr))
            )
        );
    }

    private function buildSafeEmailDataCondition(string $dataColumn, string $idColumn): OrGroup
    {
        $dataExpr = Expr::column($dataColumn);
        $idExpr = Expr::column($idColumn);
        $safeId = AndGroup::create(
            Cond::equal(Expr::binary(Expr::replace($idExpr, '"', '')), Expr::binary($idExpr)),
            Cond::equal(Expr::binary(Expr::replace($idExpr, '\\', '')), Expr::binary($idExpr))
        );
        $exactJson = Expr::concat('{"emailId":"', $idExpr, '"}');
        $prefixComma = Expr::concat('{"emailId":"', $idExpr, '",');
        $remainder = Expr::replace($dataExpr, $prefixComma, '');

        return OrGroup::create(
            Expr::isNull($dataExpr),
            AndGroup::create(
                Cond::equal(Expr::binary(Expr::replace($dataExpr, 'emailId', '')), Expr::binary($dataExpr)),
                Cond::equal(Expr::binary(Expr::replace($dataExpr, '\\u', '')), Expr::binary($dataExpr))
            ),
            AndGroup::create(
                $safeId,
                Cond::equal(Expr::binary($dataExpr), Expr::binary($exactJson))
            ),
            AndGroup::create(
                $safeId,
                Cond::equal(Expr::binary($dataExpr), Expr::binary(Expr::concat($prefixComma, $remainder))),
                Cond::equal(Expr::binary(Expr::replace($remainder, 'emailId', '')), Expr::binary($remainder)),
                Cond::equal(Expr::binary(Expr::replace($remainder, '\\u', '')), Expr::binary($remainder))
            )
        );
    }

    private function shouldPartitionUnsafeEmailNoteData(User $user): bool
    {
        if ($user->isEffectiveAdmin() && !$user->isPortal()) {
            return false;
        }

        if (!$this->canReadScope(Note::ENTITY_TYPE)) {
            return false;
        }

        return !$this->canReadScope(Email::ENTITY_TYPE) || (
            $this->entityManager->hasRepository(Email::ENTITY_TYPE) &&
            $this->entityManager->getRepository(Email::ENTITY_TYPE) instanceof RDBRepository
        );
    }

    private function buildUnsafeEmailDataNoteSubQuery(): Select
    {
        return SelectBuilder::create()
            ->from(Note::ENTITY_TYPE)
            ->select([Attribute::ID])
            ->where([Attribute::DELETED => false])
            ->where(Expr::isNotNull(Expr::column(Note::FIELD_DATA)))
            ->where(
                OrGroup::create(
                    AndGroup::create(
                        OrGroup::create(
                            Expr::isNull(Expr::column('relatedType')),
                            Cond::notEqual(Expr::column('relatedType'), Expr::value(Email::ENTITY_TYPE)),
                            Expr::isNull(Expr::column('relatedId'))
                        ),
                        Cond::not($this->buildNoEmailIdDataCondition(Note::FIELD_DATA))
                    ),
                    AndGroup::create(
                        Cond::equal(Expr::column('relatedType'), Expr::value(Email::ENTITY_TYPE)),
                        Expr::isNotNull(Expr::column('relatedId')),
                        Cond::not($this->buildSafeEmailDataCondition(Note::FIELD_DATA, 'relatedId'))
                    )
                )
            )
            ->build();
    }

    /**
     * Scopes whose Note parent stream ACL cannot be expressed via SQL AccessControlFilterFactory
     * (e.g. 7-arg BC callers without setInjectableFactory(), custom filter resolvers, or Portal ACL mismatch),
     * routed to Rest for exact PHP ACL evaluation instead of being silently dropped.
     *
     * @return string[]
     */
    private function getPhpOnlyStreamParentScopes(User $user): array
    {
        if ($user->isEffectiveAdmin() && !$user->isPortal()) {
            return [];
        }

        $acl = $this->getAcl();
        $scopes = $this->metadata->get('scopes', []);

        if (!is_array($scopes)) {
            return [];
        }

        $phpOnlyStreamScopes = [];

        foreach ($scopes as $scope => $item) {
            if (
                !is_string($scope) ||
                !is_array($item) ||
                empty($item['entity']) ||
                !empty($item['skipRebuild']) ||
                $scope === Note::ENTITY_TYPE
            ) {
                continue;
            }

            if (
                empty($item['stream']) &&
                empty($item['object']) &&
                ($item['acl'] ?? null) !== true
            ) {
                continue;
            }

            if (
                !$this->entityManager->hasRepository($scope) ||
                !$this->entityManager->getRepository($scope) instanceof RDBRepository
            ) {
                continue;
            }

            if (!$this->canReadScope($scope) || !$this->canStreamScope($scope)) {
                continue;
            }

            try {
                $readLevel = $acl->getLevel($scope, Table::ACTION_READ);
                $streamLevel = $acl->getLevel($scope, Table::ACTION_STREAM);
            } catch (AclNotImplemented) {
                continue;
            }

            if ($readLevel === Table::LEVEL_NO || $streamLevel === Table::LEVEL_NO) {
                continue;
            }

            if ($streamLevel !== Table::LEVEL_ALL && $streamLevel !== $readLevel) {
                if ($this->buildStreamableEntityIdSubQuery($scope, $user, $streamLevel) === null) {
                    $phpOnlyStreamScopes[] = $scope;
                }
            }
        }

        return $phpOnlyStreamScopes;
    }

    /**
     * Partition predicates identifying EmailReceived notifications owned by EmailGroup (vs Rest).
     *
     * @return WhereItem[]
     * @internal
     */
    public function getEmailGroupPartitionWhere(User $user): array
    {
        return $this->withUserAcl($user, function () use ($user): array {
            $predicates = [
                Expr::isNotNull(Expr::column(Notification::ATTR_RELATED_ID)),
                $this->buildSafeEmailDataCondition(Notification::FIELD_DATA, Notification::ATTR_RELATED_ID),
            ];

            $phpOnlyRestrictedScopes = $this->getPhpOnlyRestrictedScopes($user);

            if ($phpOnlyRestrictedScopes !== []) {
                $predicates[] = OrGroup::create(
                    Expr::isNull(Expr::column(Notification::ATTR_RELATED_PARENT_TYPE)),
                    Cond::notIn(Expr::column(Notification::ATTR_RELATED_PARENT_TYPE), $phpOnlyRestrictedScopes)
                );
            }

            return $predicates;
        });
    }

    /**
     * Partition predicates identifying Record-group notifications owned by NoteGroup (vs Rest).
     *
     * @return WhereItem[]
     * @internal
     */
    public function getNoteGroupPartitionWhere(User $user): array
    {
        return $this->withUserAcl($user, function () use ($user): array {
            $noteBackedGroupTypes = [
                Notification::TYPE_NOTE,
                Notification::TYPE_USER_REACTION,
            ];
            $phpOnlyRestrictedScopes = $this->getPhpOnlyRestrictedScopes($user);
            $phpOnlyStreamParentScopes = $this->getPhpOnlyStreamParentScopes($user);

            $predicates = [
                Expr::isNotNull(Expr::column(Notification::ATTR_RELATED_ID)),
                OrGroup::create(
                    Cond::notIn(Expr::column(Notification::FIELD_TYPE), $noteBackedGroupTypes),
                    Cond::equal(Expr::column(Notification::ATTR_RELATED_TYPE), Expr::value(Note::ENTITY_TYPE))
                ),
            ];

            if ($phpOnlyRestrictedScopes !== []) {
                $predicates[] = OrGroup::create(
                    Expr::isNull(Expr::column(Notification::ATTR_RELATED_PARENT_TYPE)),
                    Cond::notIn(Expr::column(Notification::ATTR_RELATED_PARENT_TYPE), $phpOnlyRestrictedScopes)
                );
                $predicates[] = OrGroup::create(
                    Cond::in(Expr::column(Notification::FIELD_TYPE), $noteBackedGroupTypes),
                    Expr::isNull(Expr::column(Notification::ATTR_RELATED_TYPE)),
                    Cond::notIn(Expr::column(Notification::ATTR_RELATED_TYPE), $phpOnlyRestrictedScopes)
                );
            }

            $restRoutedNoteOr = [];

            if ($this->shouldPartitionUnsafeEmailNoteData($user)) {
                $restRoutedNoteOr[] = AndGroup::create(
                    Expr::isNotNull(Expr::column(Note::FIELD_DATA)),
                    OrGroup::create(
                        AndGroup::create(
                            OrGroup::create(
                                Expr::isNull(Expr::column('relatedType')),
                                Cond::notEqual(Expr::column('relatedType'), Expr::value(Email::ENTITY_TYPE)),
                                Expr::isNull(Expr::column('relatedId'))
                            ),
                            Cond::not($this->buildNoEmailIdDataCondition(Note::FIELD_DATA))
                        ),
                        AndGroup::create(
                            Cond::equal(Expr::column('relatedType'), Expr::value(Email::ENTITY_TYPE)),
                            Expr::isNotNull(Expr::column('relatedId')),
                            Cond::not($this->buildSafeEmailDataCondition(Note::FIELD_DATA, 'relatedId'))
                        )
                    )
                );
            }

            if ($phpOnlyRestrictedScopes !== []) {
                $restRoutedNoteOr[] = Cond::in(Expr::column('relatedType'), $phpOnlyRestrictedScopes);
                $restRoutedNoteOr[] = Cond::in(Expr::column('parentType'), $phpOnlyRestrictedScopes);
            }

            if ($phpOnlyStreamParentScopes !== []) {
                $restRoutedNoteOr[] = Cond::in(Expr::column('parentType'), $phpOnlyStreamParentScopes);
            }

            if ($restRoutedNoteOr !== []) {
                $restRoutedNoteSub = SelectBuilder::create()
                    ->from(Note::ENTITY_TYPE)
                    ->select([Attribute::ID])
                    ->where([Attribute::DELETED => false])
                    ->where(
                        count($restRoutedNoteOr) === 1
                            ? $restRoutedNoteOr[0]
                            : OrGroup::create(...$restRoutedNoteOr)
                    )
                    ->build();

                $predicates[] = OrGroup::create(
                    Cond::notIn(Expr::column(Notification::FIELD_TYPE), $noteBackedGroupTypes),
                    Cond::notIn(Expr::column(Notification::ATTR_RELATED_ID), $restRoutedNoteSub)
                );
            }

            return $predicates;
        });
    }

    private function buildNoteParentAclGuard(User $user): WhereItem
    {
        $acl = $this->getAcl();
        $parentOrBranches = [];

        // Branch 1: parentless Note::TYPE_POST matching Note\AccessChecker / AclPortal\Note\AccessChecker.
        $parentlessTargetOr = [
            Cond::equal(Expr::column('createdById'), Expr::value($user->getId())),
        ];

        if ($user->isPortal()) {
            $portalId = $user->getPortalId();

            if (is_string($portalId) && $portalId !== '') {
                $parentlessTargetOr[] = AndGroup::create(
                    Cond::equal(Expr::column('targetType'), Expr::value(Note::TARGET_PORTALS)),
                    Cond::in(
                        Expr::column(Attribute::ID),
                        SelectBuilder::create()
                            ->from('NotePortal')
                            ->select(['noteId'])
                            ->where([
                                'portalId' => $portalId,
                                Attribute::DELETED => false,
                            ])
                            ->build()
                    )
                );
            }
        } else {
            if (!$user->isApi()) {
                $parentlessTargetOr[] = AndGroup::create(
                    Cond::equal(Expr::column('targetType'), Expr::value(Note::TARGET_ALL)),
                    Cond::equal(Expr::column('isGlobal'), Expr::value(true))
                );
            }

            $teamIdList = $user->getTeamIdList();

            if ($teamIdList !== []) {
                $parentlessTargetOr[] = AndGroup::create(
                    Cond::equal(Expr::column('targetType'), Expr::value(Note::TARGET_TEAMS)),
                    Cond::in(
                        Expr::column(Attribute::ID),
                        SelectBuilder::create()
                            ->from('NoteTeam')
                            ->select(['noteId'])
                            ->where([
                                'teamId' => $teamIdList,
                                Attribute::DELETED => false,
                            ])
                            ->build()
                    )
                );
            }

            $parentlessTargetOr[] = AndGroup::create(
                Cond::equal(Expr::column('targetType'), Expr::value(Note::TARGET_USERS)),
                Cond::in(
                    Expr::column(Attribute::ID),
                    SelectBuilder::create()
                        ->from('NoteUser')
                        ->select(['noteId'])
                        ->where([
                            'userId' => $user->getId(),
                            Attribute::DELETED => false,
                        ])
                        ->build()
                )
            );

            if ($acl->getPermissionLevel(Permission::PORTAL) === Table::LEVEL_YES) {
                $parentlessTargetOr[] = Cond::equal(
                    Expr::column('targetType'),
                    Expr::value(Note::TARGET_PORTALS)
                );
            }
        }

        $parentOrBranches[] = AndGroup::create(
            Expr::isNull(Expr::column('parentType')),
            Expr::isNull(Expr::column('parentId')),
            Cond::equal(Expr::column(Note::FIELD_TYPE), Expr::value(Note::TYPE_POST)),
            count($parentlessTargetOr) === 1
                ? $parentlessTargetOr[0]
                : OrGroup::create(...$parentlessTargetOr)
        );

        // Branch 2: parented Note requiring live parent existence + ACTION_READ + ACTION_STREAM.
        $scopes = $this->metadata->get('scopes', []);

        if (is_array($scopes)) {
            foreach ($scopes as $scope => $item) {
                if (
                    !is_string($scope) ||
                    !is_array($item) ||
                    empty($item['entity']) ||
                    !empty($item['skipRebuild']) ||
                    $scope === Note::ENTITY_TYPE
                ) {
                    continue;
                }

                if (
                    empty($item['stream']) &&
                    empty($item['object']) &&
                    ($item['acl'] ?? null) !== true
                ) {
                    continue;
                }

                if (
                    !$this->entityManager->hasRepository($scope) ||
                    !$this->entityManager->getRepository($scope) instanceof RDBRepository
                ) {
                    continue;
                }

                if (!$this->canReadScope($scope) || !$this->canStreamScope($scope)) {
                    continue;
                }

                try {
                    $readLevel = $acl->getLevel($scope, Table::ACTION_READ);
                    $streamLevel = $acl->getLevel($scope, Table::ACTION_STREAM);
                } catch (AclNotImplemented) {
                    continue;
                }

                if ($readLevel === Table::LEVEL_NO || $streamLevel === Table::LEVEL_NO) {
                    continue;
                }

                $scopeBranch = [
                    Cond::equal(Expr::column('parentType'), Expr::value($scope)),
                    Expr::isNotNull(Expr::column('parentId')),
                    Cond::in(
                        Expr::column('parentId'),
                        $this->buildReadableEntityIdSubQuery($scope, $user)
                    ),
                ];

                if ($streamLevel !== Table::LEVEL_ALL && $streamLevel !== $readLevel) {
                    $streamSubQuery = $this->buildStreamableEntityIdSubQuery($scope, $user, $streamLevel);

                    if ($streamSubQuery === null) {
                        continue;
                    }

                    $scopeBranch[] = Cond::in(Expr::column('parentId'), $streamSubQuery);
                }

                $parentOrBranches[] = AndGroup::create(...$scopeBranch);
            }
        }

        return count($parentOrBranches) === 1
            ? $parentOrBranches[0]
            : OrGroup::create(...$parentOrBranches);
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function prepareNoteGroupBuilder(
        SearchParams $searchParams,
        User $user,
        bool $notRead,
        ?string $beforeNumber,
    ): SelectBuilder {
        return $this->withUserAcl($user, function () use ($searchParams, $user, $notRead, $beforeNumber): SelectBuilder {
            $searchParams = $this->prepareUnionBranchSearchParams($searchParams);

            $builder = $this->selectBuilderFactory
                ->create()
                ->from(Notification::ENTITY_TYPE)
                ->withComplexExpressionsForbidden()
                ->withSearchParams($searchParams)
                ->buildQueryBuilder()
                ->select([
                    Selection::create(
                        Expr::value(Notification::GROUP_TYPE_RECORD),
                        self::COLUMN_GROUP_TYPE
                    ),
                    Selection::create(
                        Expr::concat(
                            Expr::value(Notification::GROUP_TYPE_RECORD),
                            Expr::value('_'),
                            Expr::column(Notification::ATTR_RELATED_PARENT_TYPE),
                            Expr::value('_'),
                            Expr::column(Notification::ATTR_RELATED_PARENT_ID),
                        ),
                        Attribute::ID
                    ),
                    Selection::create(
                        $this->getMaxNumberExpr(),
                        Notification::ATTR_NUMBER
                    ),
                    Notification::ATTR_RELATED_PARENT_ID,
                    Notification::ATTR_RELATED_PARENT_TYPE,
                    Selection::create(
                        Expr::switch(
                            Expr::greater(
                                Expr::sum(
                                    Expr::switch(
                                        Expr::column(Notification::ATTR_READ),
                                        Expr::value(0),
                                        Expr::value(1),
                                    ),
                                ),
                                0
                            ),
                            Expr::value(false),
                            Expr::value(true),
                        ),
                        Notification::ATTR_READ
                    ),
                    Selection::create(
                        Expr::sum(
                            Expr::switch(
                                Expr::column(Notification::ATTR_READ),
                                Expr::value(0),
                                Expr::value(1),
                            ),
                        ),
                        self::COLUMN_GROUP_UNREAD_COUNT
                    ),
                    Selection::create(
                        Expr::max(Expr::column(Field::CREATED_AT)),
                        Field::CREATED_AT,
                    ),
                    Selection::create(
                        Expr::switch(
                            Expr::greater(
                                Expr::sum(
                                    Expr::switch(
                                        Expr::and(
                                            Expr::not(Expr::column(Notification::ATTR_READ)),
                                            Expr::column(Notification::FIELD_IS_FEATURED),
                                        ),
                                        Expr::value(1),
                                        Expr::value(0),
                                    ),
                                ),
                                0
                            ),
                            true,
                            false,
                        ),
                        Notification::FIELD_IS_FEATURED
                    ),
                    ...$this->getNullNoGroupSelections(),
                ])
                ->where([
                    Notification::ATTR_RELATED_PARENT_ID . '!=' => null,
                    Notification::ATTR_RELATED_PARENT_TYPE . '!=' => null,
                    Notification::ATTR_RELATED_ID . '!=' => null,
                    Notification::FIELD_TYPE => $this->getRecordGroupNoteTypes(),
                ])
                ->where([Notification::ATTR_USER_ID => $user->getId()])
                ->group(Notification::ATTR_RELATED_PARENT_ID)
                ->group(Notification::ATTR_RELATED_PARENT_TYPE)
                ->order([])
                ->order($this->getMaxNumberExpr(), Order::DESC);

            if ($beforeNumber !== null && $beforeNumber !== '') {
                $builder->having(
                    Cond::less(
                        $this->getMaxNumberExpr(),
                        Expr::value($beforeNumber)
                    )
                );
            }

            $this->applyRelatedAccess($builder);

            $noteBackedGroupTypes = [
                Notification::TYPE_NOTE,
                Notification::TYPE_USER_REACTION,
            ];

            $builder->where(
                OrGroup::create(
                    Cond::notIn(Expr::column(Notification::FIELD_TYPE), $noteBackedGroupTypes),
                    Cond::equal(Expr::column(Notification::ATTR_RELATED_TYPE), Expr::value(Note::ENTITY_TYPE))
                )
            );

            $restrictedRelatedScopes = $this->getRestrictedRelatedScopes($user);
            $phpOnlyRestrictedScopes = $this->getPhpOnlyRestrictedScopes($user);

            if ($phpOnlyRestrictedScopes !== []) {
                $builder->where(
                    OrGroup::create(
                        Expr::isNull(Expr::column(Notification::ATTR_RELATED_PARENT_TYPE)),
                        Cond::notIn(Expr::column(Notification::ATTR_RELATED_PARENT_TYPE), $phpOnlyRestrictedScopes)
                    )
                );

                $builder->where(
                    OrGroup::create(
                        Cond::in(Expr::column(Notification::FIELD_TYPE), $noteBackedGroupTypes),
                        Expr::isNull(Expr::column(Notification::ATTR_RELATED_TYPE)),
                        Cond::notIn(Expr::column(Notification::ATTR_RELATED_TYPE), $phpOnlyRestrictedScopes)
                    )
                );
            }

            if ($restrictedRelatedScopes !== []) {
                $builder->where(
                    $this->buildRestrictedRelatedTypeGuard(
                        $restrictedRelatedScopes,
                        $user,
                        Notification::ATTR_RELATED_PARENT_TYPE,
                        Notification::ATTR_RELATED_PARENT_ID
                    )
                );

                $builder->where(
                    OrGroup::create(
                        Cond::in(Expr::column(Notification::FIELD_TYPE), $noteBackedGroupTypes),
                        $this->buildRestrictedRelatedTypeGuard($restrictedRelatedScopes, $user)
                    )
                );
            }

            if (!$this->canReadScope(Note::ENTITY_TYPE)) {
                $builder->where(
                    Cond::notIn(Expr::column(Notification::FIELD_TYPE), $noteBackedGroupTypes)
                );
            } else {
                $noteSubBuilder = SelectBuilder::create()
                    ->from(Note::ENTITY_TYPE)
                    ->select([Attribute::ID])
                    ->where([Attribute::DELETED => false]);

                if ($user->isPortal()) {
                    $noteSubBuilder->where([
                        'OR' => [
                            Note::FIELD_IS_INTERNAL => null,
                            Note::FIELD_IS_INTERNAL . '=' => false,
                        ],
                    ]);
                }

                $ignoreScopeList = $this->getIgnoreScopeList();
                $ignoreStreamParentScopeList = $this->getIgnoreStreamParentScopeList();

                if ($ignoreStreamParentScopeList !== []) {
                    $noteSubBuilder->where([
                        'OR' => [
                            'parentType' => null,
                            'parentType!=' => $ignoreStreamParentScopeList,
                        ],
                    ]);
                }

                if ($ignoreScopeList !== []) {
                    $noteSubBuilder->where([
                        'OR' => [
                            'relatedType' => null,
                            'relatedType!=' => $ignoreScopeList,
                        ],
                    ]);
                }

                if ($phpOnlyRestrictedScopes !== []) {
                    $noteSubBuilder->where([
                        'OR' => [
                            'relatedType' => null,
                            'relatedType!=' => $phpOnlyRestrictedScopes,
                        ],
                    ]);
                    $noteSubBuilder->where([
                        'OR' => [
                            'parentType' => null,
                            'parentType!=' => $phpOnlyRestrictedScopes,
                        ],
                    ]);
                }

                if (!$user->isEffectiveAdmin() || $user->isPortal()) {
                    $noteSubBuilder->where($this->buildNoteParentAclGuard($user));
                }

                $partitionUnsafeNoteData = $this->shouldPartitionUnsafeEmailNoteData($user);

                if (!$this->canReadScope(Email::ENTITY_TYPE)) {
                    $noteSubBuilder->where([
                        'OR' => [
                            Note::FIELD_TYPE => null,
                            Note::FIELD_TYPE . '!=' => [Note::TYPE_EMAIL_RECEIVED, Note::TYPE_EMAIL_SENT],
                        ],
                    ]);
                    $noteSubBuilder->where([
                        'OR' => [
                            'relatedType' => null,
                            'relatedType!=' => Email::ENTITY_TYPE,
                        ],
                    ]);

                    if ($partitionUnsafeNoteData) {
                        $noteSubBuilder->where($this->buildNoEmailIdDataCondition(Note::FIELD_DATA));
                    }
                } elseif (
                    $this->entityManager->hasRepository(Email::ENTITY_TYPE) &&
                    $this->entityManager->getRepository(Email::ENTITY_TYPE) instanceof RDBRepository
                ) {
                    $readableEmailSub = $this->buildReadableEmailIdSubQuery($user);

                    $nonEmailParts = [
                        OrGroup::create(
                            Expr::isNull(Expr::column(Note::FIELD_TYPE)),
                            Cond::notIn(
                                Expr::column(Note::FIELD_TYPE),
                                [Note::TYPE_EMAIL_RECEIVED, Note::TYPE_EMAIL_SENT]
                            )
                        ),
                        OrGroup::create(
                            Expr::isNull(Expr::column('relatedType')),
                            Cond::notEqual(Expr::column('relatedType'), Expr::value(Email::ENTITY_TYPE))
                        ),
                    ];

                    $emailParts = [
                        Cond::equal(Expr::column('relatedType'), Expr::value(Email::ENTITY_TYPE)),
                        Cond::in(Expr::column('relatedId'), $readableEmailSub),
                    ];

                    if ($partitionUnsafeNoteData) {
                        $nonEmailParts[] = $this->buildNoEmailIdDataCondition(Note::FIELD_DATA);
                        $emailParts[] = $this->buildSafeEmailDataCondition(Note::FIELD_DATA, 'relatedId');
                    }

                    $noteSubBuilder->where(
                        OrGroup::create(
                            AndGroup::create(...$nonEmailParts),
                            AndGroup::create(...$emailParts)
                        )
                    );
                }

                $nonEmailRestrictedScopes = array_values(array_filter(
                    $restrictedRelatedScopes,
                    static fn (string $s): bool => $s !== Email::ENTITY_TYPE
                ));

                if ($nonEmailRestrictedScopes !== []) {
                    $noteSubBuilder->where(
                        $this->buildRestrictedRelatedTypeGuard($nonEmailRestrictedScopes, $user)
                    );
                }

                $builder->where(
                    OrGroup::create(
                        Cond::notIn(Expr::column(Notification::FIELD_TYPE), $noteBackedGroupTypes),
                        Cond::in(Expr::column(Notification::ATTR_RELATED_ID), $noteSubBuilder->build())
                    )
                );
            }

            if ($notRead) {
                $builder->where([Notification::ATTR_READ => false]);
            }

            return $builder;
        });
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function prepareEmailGroupBuilder(
        SearchParams $searchParams,
        User $user,
        bool $notRead,
        ?string $beforeNumber,
    ): SelectBuilder {
        return $this->withUserAcl($user, function () use ($searchParams, $user, $notRead, $beforeNumber): SelectBuilder {
            $searchParams = $this->prepareUnionBranchSearchParams($searchParams);

            $builder = $this->selectBuilderFactory
                ->create()
                ->from(Notification::ENTITY_TYPE)
                ->withSearchParams($searchParams)
                ->withComplexExpressionsForbidden()
                ->buildQueryBuilder()
                ->select([
                    Selection::create(
                        Expr::value(Notification::GROUP_TYPE_EMAIL_RECEIVED),
                        self::COLUMN_GROUP_TYPE
                    ),
                    Selection::create(
                        Expr::concat(
                            Expr::value(Notification::GROUP_TYPE_EMAIL_RECEIVED),
                            Expr::value('_'),
                        ),
                        Attribute::ID
                    ),
                    Selection::create(
                        $this->getMaxNumberExpr(),
                        Notification::ATTR_NUMBER
                    ),
                    Selection::create(
                        Expr::value(null),
                        Notification::ATTR_RELATED_PARENT_ID,
                    ),
                    Selection::create(
                        Expr::value(null),
                        Notification::ATTR_RELATED_PARENT_TYPE,
                    ),
                    Selection::create(
                        Expr::switch(
                            Expr::greater(
                                Expr::sum(
                                    Expr::switch(
                                        Expr::column(Notification::ATTR_READ),
                                        Expr::value(0),
                                        Expr::value(1),
                                    ),
                                ),
                                0
                            ),
                            Expr::value(false),
                            Expr::value(true),
                        ),
                        Notification::ATTR_READ
                    ),
                    Selection::create(
                        Expr::sum(
                            Expr::switch(
                                Expr::column(Notification::ATTR_READ),
                                Expr::value(0),
                                Expr::value(1),
                            ),
                        ),
                        self::COLUMN_GROUP_UNREAD_COUNT
                    ),
                    Selection::create(
                        Expr::max(Expr::column(Field::CREATED_AT)),
                        Field::CREATED_AT,
                    ),
                    Selection::create(
                        Expr::value(false),
                        Notification::FIELD_IS_FEATURED,
                    ),
                    ...$this->getNullNoGroupSelections(),
                ])
                ->where([
                    Notification::FIELD_TYPE => Notification::TYPE_EMAIL_RECEIVED,
                    Notification::ATTR_RELATED_ID . '!=' => null,
                ])
                ->where([Notification::ATTR_USER_ID => $user->getId()])
                ->group(Notification::FIELD_TYPE)
                ->order([])
                ->order($this->getMaxNumberExpr(), Order::DESC);

            if ($beforeNumber !== null && $beforeNumber !== '') {
                $builder->having(
                    Cond::less(
                        $this->getMaxNumberExpr(),
                        Expr::value($beforeNumber)
                    )
                );
            }

            if ($notRead) {
                $builder->where([Notification::ATTR_READ => false]);
            }

            $this->applyRelatedAccess($builder);

            // Partition rows with divergent/escaped/nested data->emailId (or phpOnly relatedParentType) into Rest for exact PHP ACL.
            $builder->where(
                $this->buildSafeEmailDataCondition(Notification::FIELD_DATA, Notification::ATTR_RELATED_ID)
            );

            $phpOnlyRestrictedScopes = $this->getPhpOnlyRestrictedScopes($user);

            if ($phpOnlyRestrictedScopes !== []) {
                $builder->where(
                    OrGroup::create(
                        Expr::isNull(Expr::column(Notification::ATTR_RELATED_PARENT_TYPE)),
                        Cond::notIn(Expr::column(Notification::ATTR_RELATED_PARENT_TYPE), $phpOnlyRestrictedScopes)
                    )
                );
            }

            $restrictedRelatedScopes = $this->getRestrictedRelatedScopes($user);

            if ($restrictedRelatedScopes !== []) {
                $builder->where(
                    $this->buildRestrictedRelatedTypeGuard(
                        $restrictedRelatedScopes,
                        $user,
                        Notification::ATTR_RELATED_PARENT_TYPE,
                        Notification::ATTR_RELATED_PARENT_ID
                    )
                );
            }

            if (!$this->canReadScope(Email::ENTITY_TYPE)) {
                $builder->where(Cond::equal(Expr::value(1), Expr::value(0)));
            } else {
                $builder->where(
                    Cond::in(
                        Expr::column(Notification::ATTR_RELATED_ID),
                        $this->buildReadableEmailIdSubQuery($user)
                    )
                );
            }

            return $builder;
        });
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function prepareRestBuilder(
        SearchParams $searchParams,
        User $user,
        bool $notRead,
        ?string $beforeNumber,
    ): SelectBuilder {
        return $this->withUserAcl($user, function () use ($searchParams, $user, $notRead, $beforeNumber): SelectBuilder {
            $searchParams = $this->prepareUnionBranchSearchParams($searchParams);
            $noteBackedGroupTypes = [
                Notification::TYPE_NOTE,
                Notification::TYPE_USER_REACTION,
            ];
            $phpOnlyRestrictedScopes = $this->getPhpOnlyRestrictedScopes($user);
            $phpOnlyStreamParentScopes = $this->getPhpOnlyStreamParentScopes($user);

            $noteGroupComplementOr = [
                Notification::FIELD_TYPE => null,
                Notification::FIELD_TYPE . '!=' => $this->getRecordGroupNoteTypes(),
                Notification::ATTR_RELATED_PARENT_ID => null,
                Notification::ATTR_RELATED_PARENT_TYPE => null,
                Notification::ATTR_RELATED_ID => null,
                [
                    Notification::FIELD_TYPE => $noteBackedGroupTypes,
                    'OR' => [
                        Notification::ATTR_RELATED_TYPE => null,
                        Notification::ATTR_RELATED_TYPE . '!=' => Note::ENTITY_TYPE,
                    ],
                ],
            ];

            if ($this->shouldPartitionUnsafeEmailNoteData($user)) {
                $noteGroupComplementOr[] = [
                    Notification::FIELD_TYPE => $noteBackedGroupTypes,
                    Notification::ATTR_RELATED_TYPE => Note::ENTITY_TYPE,
                    Notification::ATTR_RELATED_ID . '=s' => $this->buildUnsafeEmailDataNoteSubQuery(),
                ];
            }

            if ($phpOnlyRestrictedScopes !== []) {
                $noteGroupComplementOr[] = [
                    Notification::ATTR_RELATED_PARENT_TYPE => $phpOnlyRestrictedScopes,
                ];
                $noteGroupComplementOr[] = [
                    Notification::FIELD_TYPE . '!=' => $noteBackedGroupTypes,
                    Notification::ATTR_RELATED_TYPE => $phpOnlyRestrictedScopes,
                ];
                $noteGroupComplementOr[] = [
                    Notification::FIELD_TYPE => $noteBackedGroupTypes,
                    Notification::ATTR_RELATED_TYPE => Note::ENTITY_TYPE,
                    Notification::ATTR_RELATED_ID . '=s' => SelectBuilder::create()
                        ->from(Note::ENTITY_TYPE)
                        ->select([Attribute::ID])
                        ->where([
                            Attribute::DELETED => false,
                            'OR' => [
                                ['relatedType' => $phpOnlyRestrictedScopes],
                                ['parentType' => $phpOnlyRestrictedScopes],
                            ],
                        ])
                        ->build(),
                ];
            }

            if ($phpOnlyStreamParentScopes !== []) {
                $noteGroupComplementOr[] = [
                    Notification::FIELD_TYPE => $noteBackedGroupTypes,
                    Notification::ATTR_RELATED_TYPE => Note::ENTITY_TYPE,
                    Notification::ATTR_RELATED_ID . '=s' => SelectBuilder::create()
                        ->from(Note::ENTITY_TYPE)
                        ->select([Attribute::ID])
                        ->where([
                            Attribute::DELETED => false,
                            'parentType' => $phpOnlyStreamParentScopes,
                        ])
                        ->build(),
                ];
            }

            $emailGroupComplementBranches = [
                Expr::isNull(Expr::column(Notification::FIELD_TYPE)),
                Cond::notEqual(Expr::column(Notification::FIELD_TYPE), Expr::value(Notification::TYPE_EMAIL_RECEIVED)),
                Expr::isNull(Expr::column(Notification::ATTR_RELATED_ID)),
                AndGroup::create(
                    Expr::isNotNull(Expr::column(Notification::FIELD_DATA)),
                    Cond::not(
                        $this->buildSafeEmailDataCondition(Notification::FIELD_DATA, Notification::ATTR_RELATED_ID)
                    )
                ),
            ];

            if ($phpOnlyRestrictedScopes !== []) {
                $emailGroupComplementBranches[] = Cond::in(
                    Expr::column(Notification::ATTR_RELATED_PARENT_TYPE),
                    $phpOnlyRestrictedScopes
                );
            }

            $builder = $this->selectBuilderFactory
                ->create()
                ->from(Notification::ENTITY_TYPE)
                ->withSearchParams($searchParams)
                ->withComplexExpressionsForbidden()
                ->buildQueryBuilder()
                ->select([
                    Selection::create(
                        Expr::value(null),
                        self::COLUMN_GROUP_TYPE,
                    ),
                    Attribute::ID,
                    Notification::ATTR_NUMBER,
                    Notification::ATTR_RELATED_PARENT_ID,
                    Notification::ATTR_RELATED_PARENT_TYPE,
                    Notification::ATTR_READ,
                    Selection::create(
                        Expr::switch(
                            Expr::column(Notification::ATTR_READ),
                            Expr::value(0),
                            Expr::value(1),
                        ),
                        self::COLUMN_GROUP_UNREAD_COUNT
                    ),
                    Field::CREATED_AT,
                    Selection::create(
                        Expr::value(null),
                        Notification::FIELD_IS_FEATURED,
                    ),
                    ...$this->noGroupAttributes,
                ])
                ->where([
                    [
                        'OR' => $noteGroupComplementOr,
                    ],
                ])
                ->where(OrGroup::create(...$emailGroupComplementBranches))
                ->where([Notification::ATTR_USER_ID => $user->getId()])
                ->order([])
                ->order(Notification::ATTR_NUMBER, Order::DESC);

            if ($notRead) {
                $builder->where([Notification::ATTR_READ => false]);
            }

            if ($beforeNumber !== null && $beforeNumber !== '') {
                $builder->where([Notification::ATTR_NUMBER . '<' => $beforeNumber]);
            }

            $this->applyRelatedAccess($builder);

            return $builder;
        });
    }

    /**
     * @param EntityCollection<Notification> $collection
     */
    private function dropFromCollection(EntityCollection $collection, int $index, ?int &$count): void
    {
        unset($collection[$index]);

        if ($count !== null) {
            $count--;
        }
    }

    private function canReadScope(string $scope): bool
    {
        try {
            return $this->getAcl()->checkScope($scope, Table::ACTION_READ);
        } catch (AclNotImplemented) {
            return false;
        }
    }

    private function canStreamScope(string $scope): bool
    {
        try {
            return $this->getAcl()->checkScope($scope, Table::ACTION_STREAM);
        } catch (AclNotImplemented) {
            return false;
        }
    }

    /**
     * @param array<string, string> $preloadUserIds
     */
    private function collectNotificationUserActorIds(
        Notification $entity,
        ?stdClass $data,
        array &$preloadUserIds,
    ): void {
        $rawCreatedById = $entity->getCreatedBy()?->getId() ?? $entity->get('createdById');

        if (is_string($rawCreatedById) && $rawCreatedById !== '') {
            $preloadUserIds["\0" . $rawCreatedById] = $rawCreatedById;
        }

        $rawDataUserId = $data->userId ?? null;

        if (is_string($rawDataUserId) && $rawDataUserId !== '') {
            $preloadUserIds["\0" . $rawDataUserId] = $rawDataUserId;
        }
    }

    /**
     * @param Note[] $notes
     * @param array<string, array<string, ?Entity>> $preloadedEntities
     * @param array<string, array<string, true>> $preloadedAbsent
     */
    private function preloadNoteLinkMultipleRecords(
        array $notes,
        string $field,
        string $targetEntityType,
        array &$preloadedEntities,
        array &$preloadedAbsent = [],
    ): void {
        /** @var array<string, string> $ids */
        $ids = [];

        foreach ($notes as $note) {
            $rawIds = $note->get($field . 'Ids');

            if (!is_array($rawIds)) {
                continue;
            }

            foreach ($rawIds as $id) {
                if (is_string($id) && $id !== '') {
                    $ids["\0" . $id] = $id;
                }
            }
        }

        if ($ids !== []) {
            if ($targetEntityType === User::ENTITY_TYPE) {
                $this->preloadUsersForChunk($ids, $preloadedEntities, $preloadedAbsent);
            } else {
                $this->preloadRecordsForChunk([$targetEntityType => $ids], false, $preloadedEntities, $preloadedAbsent, true);
            }
        }
    }

    /**
     * @param array<string, string> $userIdMap
     * @param array<string, array<string, ?Entity>> $preloadedEntities
     * @param array<string, array<string, true>> $preloadedAbsent
     */
    private function preloadUsersForChunk(
        array $userIdMap,
        array &$preloadedEntities,
        array &$preloadedAbsent,
    ): void {
        if ($userIdMap === []) {
            return;
        }

        $systemUserId = $this->config->get('systemUserId');
        /** @var array<string, string> $filteredUserIdMap */
        $filteredUserIdMap = [];

        foreach ($userIdMap as $key => $userId) {
            if (is_string($systemUserId) && $systemUserId !== '' && $userId === $systemUserId) {
                continue;
            }

            $filteredUserIdMap[$key] = $userId;
        }

        if ($filteredUserIdMap === []) {
            return;
        }

        $this->preloadRecordsForChunk(
            [User::ENTITY_TYPE => $filteredUserIdMap],
            false,
            $preloadedEntities,
            $preloadedAbsent,
            true,
        );

        $liveBucketKey = "\0" . User::ENTITY_TYPE . "\0" . '0';
        $withDeletedBucketKey = "\0" . User::ENTITY_TYPE . "\0" . '1';
        /** @var array<string, string> $missingLiveUserIdMap */
        $missingLiveUserIdMap = [];

        foreach ($filteredUserIdMap as $key => $userId) {
            $idKey = "\0" . $userId;

            if (
                isset($preloadedEntities[$liveBucketKey][$idKey]) ||
                isset($preloadedEntities[$withDeletedBucketKey][$idKey]) ||
                isset($preloadedAbsent[$withDeletedBucketKey][$idKey])
            ) {
                continue;
            }

            $missingLiveUserIdMap[$key] = $userId;
        }

        if ($missingLiveUserIdMap !== []) {
            $this->preloadRecordsForChunk(
                [User::ENTITY_TYPE => $missingLiveUserIdMap],
                true,
                $preloadedEntities,
                $preloadedAbsent,
                true,
            );
        }
    }

    /**
     * @param array<string, array<string, string>> $idsByType
     * @param array<string, array<string, ?Entity>> $preloadedEntities
     * @param array<string, array<string, true>> $preloadedAbsent
     */
    private function preloadRecordsForChunk(
        array $idsByType,
        bool $includeDeleted,
        array &$preloadedEntities,
        array &$preloadedAbsent = [],
        bool $trackAbsent = false,
    ): void {
        foreach ($idsByType as $entityType => $idMap) {
            if ($idMap === [] || !$this->entityManager->hasRepository($entityType)) {
                continue;
            }

            $repository = $this->entityManager->getRepository($entityType);

            if (!$repository instanceof RDBRepository) {
                continue;
            }

            $bucketKey = "\0" . $entityType . "\0" . ($includeDeleted ? '1' : '0');
            $liveBucketKey = "\0" . $entityType . "\0" . '0';
            $withDeletedBucketKey = "\0" . $entityType . "\0" . '1';

            /** @var string[] $idsToLoad */
            $idsToLoad = [];

            foreach ($idMap as $id) {
                $idKey = "\0" . $id;

                if (isset($preloadedEntities[$bucketKey][$idKey])) {
                    continue;
                }

                if ($includeDeleted && isset($preloadedEntities[$liveBucketKey][$idKey])) {
                    continue;
                }

                if (isset($preloadedAbsent[$bucketKey][$idKey])) {
                    continue;
                }

                if (!$includeDeleted && isset($preloadedAbsent[$withDeletedBucketKey][$idKey])) {
                    continue;
                }

                $idsToLoad[] = $id;
            }

            if ($idsToLoad === []) {
                continue;
            }

            foreach (array_chunk($idsToLoad, self::RECORD_ACL_PRELOAD_BATCH_SIZE) as $chunk) {
                $collection = $includeDeleted
                    ? $repository
                        ->clone(
                            SelectBuilder::create()
                                ->from($entityType)
                                ->where([Attribute::ID => $chunk])
                                ->withDeleted()
                                ->build()
                        )
                        ->find()
                    : $repository
                        ->where([Attribute::ID => $chunk])
                        ->find();

                if (!$collection instanceof EntityCollection && !$collection instanceof SthCollection) {
                    break;
                }

                /** @var array<string, true> $chunkIdSet */
                $chunkIdSet = [];

                foreach ($chunk as $requestedId) {
                    $chunkIdSet["\0" . $requestedId] = true;
                }

                $hasUnmatchedReturnedId = false;
                $hasNonAsciiReturnedId = false;
                /** @var array<string, true> $returnedNormalizedIds */
                $returnedNormalizedIds = [];

                foreach ($collection as $loadedEntity) {
                    $loadedId = $loadedEntity->getId();

                    if ($loadedId !== '') {
                        $loadedIdKey = "\0" . $loadedId;
                        $preloadedEntities[$bucketKey][$loadedIdKey] = $loadedEntity;
                        $returnedNormalizedIds["\0" . strtolower(rtrim($loadedId, ' '))] = true;

                        if (!isset($chunkIdSet[$loadedIdKey])) {
                            $hasUnmatchedReturnedId = true;
                        }

                        if (preg_match('/[^\x20-\x7E]/', $loadedId) === 1) {
                            $hasNonAsciiReturnedId = true;
                        }
                    }
                }

                if (
                    $trackAbsent &&
                    ($returnedNormalizedIds === [] || (!$hasUnmatchedReturnedId && !$hasNonAsciiReturnedId))
                ) {
                    foreach ($chunk as $requestedId) {
                        $requestedIdKey = "\0" . $requestedId;

                        if (
                            !isset($preloadedEntities[$bucketKey][$requestedIdKey]) &&
                            preg_match('/[^\x20-\x7E]/', $requestedId) !== 1 &&
                            (
                                $returnedNormalizedIds === [] ||
                                !isset($returnedNormalizedIds["\0" . strtolower(rtrim($requestedId, ' '))])
                            )
                        ) {
                            $preloadedAbsent[$bucketKey][$requestedIdKey] = true;
                        }
                    }
                }
            }
        }
    }

    /**
     * @param array<string, bool> $recordAccessCache
     * @param array<string, array<string, ?Entity>> $preloadedEntities
     * @param array<string, array<string, true>> $preloadedAbsent
     * @param array<string, 'system'|'readable'|'denied'> $userActorAccessCache
     */
    private function canReadRecordInChunk(
        string $entityType,
        string $id,
        User $user,
        bool $includeDeleted,
        array &$recordAccessCache,
        array &$preloadedEntities,
        array $preloadedAbsent = [],
        array &$userActorAccessCache = [],
    ): bool {
        $cacheKey = "\0" . $entityType . "\0" . $id . "\0" . ($includeDeleted ? '1' : '0');

        if (array_key_exists($cacheKey, $recordAccessCache)) {
            return $recordAccessCache[$cacheKey];
        }

        if ($entityType === User::ENTITY_TYPE) {
            $allowed = $this->resolveUserActorAccessInChunk(
                $id,
                $user,
                $userActorAccessCache,
                $preloadedEntities,
                $preloadedAbsent,
            ) === 'readable';
            $recordAccessCache[$cacheKey] = $allowed;

            return $allowed;
        }

        $idKey = "\0" . $id;
        $bucketKey = "\0" . $entityType . "\0" . ($includeDeleted ? '1' : '0');
        $withDeletedBucketKey = "\0" . $entityType . "\0" . '1';
        $preloadedEntity = $preloadedEntities[$bucketKey][$idKey] ?? null;

        if ($preloadedEntity === null && $includeDeleted) {
            $preloadedEntity = $preloadedEntities["\0" . $entityType . "\0" . '0'][$idKey] ?? null;
        }

        if ($preloadedEntity instanceof Entity) {
            $allowed = $this->getAcl()->tryCheck($preloadedEntity, Table::ACTION_READ);
            $recordAccessCache[$cacheKey] = $allowed;

            return $allowed;
        }

        if (
            isset($preloadedAbsent[$bucketKey][$idKey]) ||
            (!$includeDeleted && isset($preloadedAbsent[$withDeletedBucketKey][$idKey]))
        ) {
            $allowed = $this->canReadMissingRecord($entityType);
            $recordAccessCache[$cacheKey] = $allowed;

            return $allowed;
        }

        $allowed = $this->canReadRecord($entityType, $id, $user, includeDeleted: $includeDeleted);
        $recordAccessCache[$cacheKey] = $allowed;

        return $allowed;
    }

    private function canReadRecord(
        string $entityType,
        string $id,
        ?User $viewer = null,
        bool $includeDeleted = false,
    ): bool {
        if ($entityType === User::ENTITY_TYPE) {
            return $this->resolveUserActorAccess($id, $viewer) === 'readable';
        }

        if (!$this->entityManager->hasRepository($entityType)) {
            return false;
        }

        $repository = $this->entityManager->getRepository($entityType);

        if (!$repository instanceof RDBRepository) {
            return false;
        }

        $record = $this->entityManager->getEntityById($entityType, $id);

        if (!$record && $includeDeleted) {
            $record = $repository
                ->clone(
                    SelectBuilder::create()
                        ->from($entityType)
                        ->where([Attribute::ID => $id])
                        ->withDeleted()
                        ->build()
                )
                ->findOne();
        }

        $acl = $this->getAcl();

        if ($record) {
            return $acl->tryCheck($record, Table::ACTION_READ);
        }

        return $this->canReadMissingRecord($entityType);
    }

    /**
     * @internal
     */
    public function canReadMissingRecord(string $entityType, ?User $user = null): bool
    {
        $check = function () use ($entityType): bool {
            $acl = $this->getAcl();

            if (!$this->canReadScope($entityType)) {
                return false;
            }

            if ($acl->getLevel($entityType, Table::ACTION_READ) !== Table::LEVEL_ALL) {
                return false;
            }

            if (
                !$acl->checkAdmin() &&
                !empty($this->metadata->get(['selectDefs', $entityType, 'accessControlFilterClassNameMap', 'mandatory']))
            ) {
                return false;
            }

            return true;
        };

        return $user !== null ? $this->withUserAcl($user, $check) : $check();
    }

    private function canReadNote(Note $note): bool
    {
        if (!$this->getAcl()->tryCheck($note, Table::ACTION_READ)) {
            return false;
        }

        $relatedType = $note->getRelatedType();

        if ($relatedType !== null && $relatedType !== '' && !$this->canReadScope($relatedType)) {
            return false;
        }

        $parentType = $note->getParentType();

        if ($parentType !== null && $parentType !== '' && !$this->canReadScope($parentType)) {
            return false;
        }

        return true;
    }

    private function canReadEntityName(string $entityType): bool
    {
        if ($entityType === Note::ENTITY_TYPE) {
            return true;
        }

        if (!$this->canReadScope($entityType)) {
            return false;
        }

        $acl = $this->getAcl();
        $forbiddenFields = $acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenAttrs = $acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);
        $forbiddenLinks = $acl->getScopeForbiddenLinkList($entityType, Table::ACTION_READ);

        if (
            !$acl->checkField($entityType, Field::NAME, Table::ACTION_READ) ||
            in_array(Field::NAME, $forbiddenFields, true) ||
            in_array(Field::NAME, $forbiddenAttrs, true)
        ) {
            return false;
        }

        if ($entityType === Email::ENTITY_TYPE) {
            if (
                !$acl->checkField($entityType, 'subject', Table::ACTION_READ) ||
                in_array('subject', $forbiddenFields, true) ||
                in_array('subject', $forbiddenAttrs, true)
            ) {
                return false;
            }
        }

        if ($this->metadata->get(['entityDefs', $entityType, 'fields', Field::NAME, 'type']) === 'personName') {
            $requiredParts = ['firstName', 'lastName'];
            $personNameFormat = $this->config->get('personNameFormat');

            if (!in_array($personNameFormat, ['firstLast', 'lastFirst'], true)) {
                $requiredParts[] = 'middleName';
            }

            foreach ($requiredParts as $part) {
                if (
                    !$acl->checkField($entityType, $part, Table::ACTION_READ) ||
                    in_array($part, $forbiddenFields, true) ||
                    in_array($part, $forbiddenAttrs, true)
                ) {
                    return false;
                }
            }
        }

        $dependees = [];
        $metaDependees = $this->metadata->get(['entityDefs', $entityType, 'fields', Field::NAME, 'dependeeAttributeList']);

        if (is_array($metaDependees)) {
            foreach ($metaDependees as $dep) {
                if (is_string($dep) && $dep !== '') {
                    $dependees[$dep] = true;
                }
            }
        }

        if ($entityType === 'Lead') {
            $dependees['emailAddress'] = true;
            $dependees['phoneNumber'] = true;
            $dependees['accountName'] = true;
        } elseif ($entityType === User::ENTITY_TYPE) {
            $dependees['userName'] = true;
        }

        foreach (array_keys($dependees) as $dep) {
            if (
                !$acl->checkField($entityType, $dep, Table::ACTION_READ) ||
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

    private function canReadEmailFrom(): bool
    {
        $acl = $this->getAcl();
        $forbiddenFields = $acl->getScopeForbiddenFieldList(Email::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenAttrs = $acl->getScopeForbiddenAttributeList(Email::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenLinks = $acl->getScopeForbiddenLinkList(Email::ENTITY_TYPE, Table::ACTION_READ);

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

        return $acl->checkField(Email::ENTITY_TYPE, 'from', Table::ACTION_READ);
    }

    private function canReadEmailAttachments(): bool
    {
        if (!$this->canReadScope(Email::ENTITY_TYPE)) {
            return false;
        }

        $acl = $this->getAcl();
        $forbiddenFields = $acl->getScopeForbiddenFieldList(Email::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenAttrs = $acl->getScopeForbiddenAttributeList(Email::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenLinks = $acl->getScopeForbiddenLinkList(Email::ENTITY_TYPE, Table::ACTION_READ);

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

        return $acl->checkField(Email::ENTITY_TYPE, 'attachments', Table::ACTION_READ);
    }

    private function canReadNoteLinkField(string $field): bool
    {
        $acl = $this->getAcl();
        $forbiddenFields = $acl->getScopeForbiddenFieldList(Note::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenAttrs = $acl->getScopeForbiddenAttributeList(Note::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenLinks = $acl->getScopeForbiddenLinkList(Note::ENTITY_TYPE, Table::ACTION_READ);

        if (
            in_array($field, $forbiddenLinks, true) ||
            in_array($field, $forbiddenFields, true) ||
            in_array($field . 'Ids', $forbiddenAttrs, true) ||
            in_array($field . 'Names', $forbiddenAttrs, true) ||
            ($field === 'attachments' && in_array('attachmentsTypes', $forbiddenAttrs, true))
        ) {
            return false;
        }

        return $acl->checkField(Note::ENTITY_TYPE, $field, Table::ACTION_READ);
    }

    /**
     * @return 'system'|'readable'|'denied'
     */
    private function resolveUserActorAccess(string $userId, ?User $viewer = null): string
    {
        $systemUserId = $this->config->get('systemUserId');

        if (is_string($systemUserId) && $systemUserId !== '' && $userId === $systemUserId) {
            return 'system';
        }

        if (!$this->entityManager->hasRepository(User::ENTITY_TYPE)) {
            return 'denied';
        }

        $repository = $this->entityManager->getRepository(User::ENTITY_TYPE);

        if (!$repository instanceof RDBRepository) {
            return 'denied';
        }

        $record = $this->entityManager->getEntityById(User::ENTITY_TYPE, $userId);

        if (!$record) {
            $record = $repository
                ->clone(
                    SelectBuilder::create()
                        ->from(User::ENTITY_TYPE)
                        ->where([Attribute::ID => $userId])
                        ->withDeleted()
                        ->build()
                )
                ->findOne();
        }

        if ($record instanceof User && $record->isSystem()) {
            return 'system';
        }

        if (!$this->canReadScope(User::ENTITY_TYPE)) {
            return 'denied';
        }

        $acl = $this->getAcl();

        if ($record) {
            return $acl->tryCheck($record, Table::ACTION_READ) ? 'readable' : 'denied';
        }

        return $this->canReadMissingUserActor($viewer) ? 'readable' : 'denied';
    }

    private function canReadMissingUserActor(?User $viewer = null): bool
    {
        $acl = $this->getAcl();
        $hasAllUsersLevel = $acl->getLevel(User::ENTITY_TYPE, Table::ACTION_READ) === Table::LEVEL_ALL;

        return $viewer !== null
            ? (
                $viewer->isSuperAdmin() &&
                $viewer->isEffectiveAdmin() &&
                (
                    $acl !== $this->acl ||
                    $this->currentUser === null ||
                    ($this->currentUser->isSuperAdmin() && $this->currentUser->isEffectiveAdmin())
                ) &&
                $acl->checkAdmin() &&
                $hasAllUsersLevel
            )
            : (
                $this->currentUser !== null &&
                $this->currentUser->isSuperAdmin() &&
                $this->currentUser->isEffectiveAdmin() &&
                $acl->checkAdmin() &&
                $hasAllUsersLevel
            );
    }

    /**
     * @param array<string, 'system'|'readable'|'denied'> $userActorAccessCache
     * @param array<string, array<string, ?Entity>> $preloadedEntities
     * @param array<string, array<string, true>> $preloadedAbsent
     * @return 'system'|'readable'|'denied'
     */
    private function resolveUserActorAccessInChunk(
        string $userId,
        ?User $viewer,
        array &$userActorAccessCache,
        array $preloadedEntities,
        array $preloadedAbsent = [],
    ): string {
        $idKey = "\0" . $userId;

        if (isset($userActorAccessCache[$idKey])) {
            return $userActorAccessCache[$idKey];
        }

        $systemUserId = $this->config->get('systemUserId');

        if (is_string($systemUserId) && $systemUserId !== '' && $userId === $systemUserId) {
            $userActorAccessCache[$idKey] = 'system';

            return 'system';
        }

        $liveBucketKey = "\0" . User::ENTITY_TYPE . "\0" . '0';
        $withDeletedBucketKey = "\0" . User::ENTITY_TYPE . "\0" . '1';
        $preloadedEntity = $preloadedEntities[$liveBucketKey][$idKey]
            ?? $preloadedEntities[$withDeletedBucketKey][$idKey]
            ?? null;

        if ($preloadedEntity instanceof Entity) {
            if ($preloadedEntity instanceof User && $preloadedEntity->isSystem()) {
                $userActorAccessCache[$idKey] = 'system';

                return 'system';
            }

            if (!$this->canReadScope(User::ENTITY_TYPE)) {
                $userActorAccessCache[$idKey] = 'denied';

                return 'denied';
            }

            $access = $this->getAcl()->tryCheck($preloadedEntity, Table::ACTION_READ) ? 'readable' : 'denied';
            $userActorAccessCache[$idKey] = $access;

            return $access;
        }

        if (isset($preloadedAbsent[$withDeletedBucketKey][$idKey])) {
            if (!$this->canReadScope(User::ENTITY_TYPE)) {
                $userActorAccessCache[$idKey] = 'denied';

                return 'denied';
            }

            $access = $this->canReadMissingUserActor($viewer) ? 'readable' : 'denied';
            $userActorAccessCache[$idKey] = $access;

            return $access;
        }

        $access = $this->resolveUserActorAccess($userId, $viewer);
        $userActorAccessCache[$idKey] = $access;

        return $access;
    }

    private function canReadUserGender(): bool
    {
        $acl = $this->getAcl();
        $forbiddenFields = $acl->getScopeForbiddenFieldList(User::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenAttrs = $acl->getScopeForbiddenAttributeList(User::ENTITY_TYPE, Table::ACTION_READ);

        if (
            in_array('gender', $forbiddenFields, true) ||
            in_array('gender', $forbiddenAttrs, true)
        ) {
            return false;
        }

        return $acl->checkField(User::ENTITY_TYPE, 'gender', Table::ACTION_READ);
    }

    /**
     * @param array<string, bool> $recordAccessCache
     * @param array<string, 'system'|'readable'|'denied'> $userActorAccessCache
     * @param array<string, array<string, ?Entity>> $preloadedEntities
     * @param array<string, array<string, true>> $preloadedAbsent
     */
    private function canReadPersonEntity(
        string $entityType,
        string $id,
        ?User $viewer = null,
        array &$recordAccessCache = [],
        array &$userActorAccessCache = [],
        array &$preloadedEntities = [],
        array $preloadedAbsent = [],
        bool $useChunkCache = false,
    ): bool {
        if (!$this->canReadScope($entityType)) {
            return false;
        }

        $canRead = $useChunkCache && $viewer !== null
            ? $this->canReadRecordInChunk(
                $entityType,
                $id,
                $viewer,
                false,
                $recordAccessCache,
                $preloadedEntities,
                $preloadedAbsent,
                $userActorAccessCache,
            )
            : $this->canReadRecord($entityType, $id, $viewer);

        if (!$canRead) {
            return false;
        }

        if (!$this->canReadEntityName($entityType)) {
            return false;
        }

        $acl = $this->getAcl();
        $forbiddenFields = $acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenAttrs = $acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);
        $forbiddenLinks = $acl->getScopeForbiddenLinkList($entityType, Table::ACTION_READ);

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

        return $acl->checkField($entityType, 'emailAddress', Table::ACTION_READ);
    }

    /**
     * @param Notification[] $rawList
     */
    private function extractCursorNumber(array $rawList): ?string
    {
        $last = $rawList[count($rawList) - 1] ?? null;

        if (!$last instanceof Notification) {
            return null;
        }

        $num = $last->get(Notification::ATTR_NUMBER);

        if (is_int($num)) {
            return (string) $num;
        }

        if (is_string($num) && $num !== '' && ctype_digit($num)) {
            return $num;
        }

        return null;
    }

    private function isStrictlyBeforeCursor(string $candidate, ?string $previous): bool
    {
        if ($previous === null || $previous === '') {
            return true;
        }

        if (!ctype_digit($previous)) {
            return $candidate !== $previous;
        }

        $a = ltrim($candidate, '0');
        $b = ltrim($previous, '0');
        $a = $a === '' ? '0' : $a;
        $b = $b === '' ? '0' : $b;

        if (strlen($a) !== strlen($b)) {
            return strlen($a) < strlen($b);
        }

        return strcmp($a, $b) < 0;
    }

    /**
     * @param array<string, bool> $recordAccessCache
     * @param array<string, array<string, ?Entity>> $preloadedEntities
     * @param array<string, array<string, true>> $preloadedAbsent
     * @param array<string, 'system'|'readable'|'denied'> $userActorAccessCache
     */
    private function canReadWrappedEmailNote(
        Note $note,
        ?User $viewer = null,
        array &$recordAccessCache = [],
        array &$preloadedEntities = [],
        array $preloadedAbsent = [],
        array &$userActorAccessCache = [],
        bool $useChunkCache = false,
    ): bool {
        if (!$this->canReadScope(Email::ENTITY_TYPE)) {
            return false;
        }

        $emailIdList = [];

        if ($note->getRelatedType() === Email::ENTITY_TYPE) {
            $relatedId = $note->getRelatedId();

            if (is_string($relatedId) && $relatedId !== '') {
                $emailIdList[] = $relatedId;
            }
        }

        $rawEmailId = $note->getData()->emailId ?? null;

        if (is_string($rawEmailId) && $rawEmailId !== '' && !in_array($rawEmailId, $emailIdList, true)) {
            $emailIdList[] = $rawEmailId;
        }

        if ($emailIdList === []) {
            return $this->getAcl()->getLevel(Email::ENTITY_TYPE, Table::ACTION_READ) === Table::LEVEL_ALL;
        }

        foreach ($emailIdList as $emailId) {
            $canReadEmail = $useChunkCache && $viewer !== null
                ? $this->canReadRecordInChunk(
                    Email::ENTITY_TYPE,
                    $emailId,
                    $viewer,
                    false,
                    $recordAccessCache,
                    $preloadedEntities,
                    $preloadedAbsent,
                    $userActorAccessCache,
                )
                : $this->canReadRecord(Email::ENTITY_TYPE, $emailId, $viewer);

            if (!$canReadEmail) {
                return false;
            }
        }

        return true;
    }

    private function dataHasPersonAttributes(?stdClass $data): bool
    {
        if (!$data instanceof stdClass) {
            return false;
        }

        return property_exists($data, Note::DATA_ATTR_PERSON_TYPE) ||
            property_exists($data, Note::DATA_ATTR_PERSON_ID) ||
            property_exists($data, Note::DATA_ATTR_PERSON_NAME);
    }

    /**
     * @param array<string, bool> $recordAccessCache
     * @param array<string, 'system'|'readable'|'denied'> $userActorAccessCache
     * @param array<string, array<string, ?Entity>> $preloadedEntities
     * @param array<string, array<string, true>> $preloadedAbsent
     */
    private function outerEmailNotificationHasUnreadableSender(
        Notification $entity,
        ?User $viewer = null,
        ?stdClass $noteData = null,
        array &$recordAccessCache = [],
        array &$userActorAccessCache = [],
        array &$preloadedEntities = [],
        array $preloadedAbsent = [],
        bool $useChunkCache = false,
    ): bool {
        $data = $entity->getData();
        $hasFromString =
            ($data instanceof stdClass && property_exists($data, Note::DATA_ATTR_FROM_STRING)) ||
            ($noteData instanceof stdClass && property_exists($noteData, Note::DATA_ATTR_FROM_STRING));

        if (!$hasFromString) {
            return false;
        }

        $candidateIds = [];

        if ($data instanceof stdClass) {
            $rawDataUserId = $data->userId ?? null;

            if (is_string($rawDataUserId) && $rawDataUserId !== '') {
                $candidateIds[] = $rawDataUserId;
            }
        }

        $rawCreatedById = $entity->get('createdById');

        if (is_string($rawCreatedById) && $rawCreatedById !== '' && !in_array($rawCreatedById, $candidateIds, true)) {
            $candidateIds[] = $rawCreatedById;
        }

        foreach ($candidateIds as $uid) {
            $actorAccess = $useChunkCache
                ? $this->resolveUserActorAccessInChunk($uid, $viewer, $userActorAccessCache, $preloadedEntities, $preloadedAbsent)
                : $this->resolveUserActorAccess($uid, $viewer);

            if ($actorAccess === 'system') {
                continue;
            }

            if (!$this->canReadPersonEntity(
                User::ENTITY_TYPE,
                $uid,
                $viewer,
                $recordAccessCache,
                $userActorAccessCache,
                $preloadedEntities,
                $preloadedAbsent,
                $useChunkCache,
            )) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, bool> $recordAccessCache
     * @param array<string, 'system'|'readable'|'denied'> $userActorAccessCache
     * @param array<string, array<string, ?Entity>> $preloadedEntities
     * @param array<string, array<string, true>> $preloadedAbsent
     */
    private function outerNotificationHasUnreadablePerson(
        Notification $entity,
        ?User $viewer = null,
        array &$recordAccessCache = [],
        array &$userActorAccessCache = [],
        array &$preloadedEntities = [],
        array $preloadedAbsent = [],
        bool $useChunkCache = false,
    ): bool {
        $data = $entity->getData();

        if (!$data instanceof stdClass) {
            return false;
        }

        $hasPerson = property_exists($data, Note::DATA_ATTR_PERSON_TYPE) ||
            property_exists($data, Note::DATA_ATTR_PERSON_ID) ||
            property_exists($data, Note::DATA_ATTR_PERSON_NAME);

        if (!$hasPerson) {
            return false;
        }

        $pType = $data->{Note::DATA_ATTR_PERSON_TYPE} ?? null;
        $pId = $data->{Note::DATA_ATTR_PERSON_ID} ?? null;

        return !is_string($pType) ||
            $pType === '' ||
            !is_string($pId) ||
            $pId === '' ||
            !$this->canReadPersonEntity(
                $pType,
                $pId,
                $viewer,
                $recordAccessCache,
                $userActorAccessCache,
                $preloadedEntities,
                $preloadedAbsent,
                $useChunkCache,
            );
    }

    /**
     * @param array<string, 'system'|'readable'|'denied'> $userActorAccessCache
     * @param array<string, array<string, ?Entity>> $preloadedEntities
     * @param array<string, array<string, true>> $preloadedAbsent
     */
    private function scrubOuterEmailFromFields(
        Notification $entity,
        ?User $viewer = null,
        bool $scrubFromString = true,
        array &$userActorAccessCache = [],
        array $preloadedEntities = [],
        array $preloadedAbsent = [],
        bool $useChunkCache = false,
    ): void {
        $data = $entity->getData();

        if ($data instanceof stdClass) {
            $cloned = clone $data;
            $changed = false;

            $keys = [
                'userId',
                'userName',
                'createdByName',
                Note::DATA_ATTR_PERSON_TYPE,
                Note::DATA_ATTR_PERSON_ID,
                Note::DATA_ATTR_PERSON_NAME,
            ];

            if ($scrubFromString) {
                $keys[] = Note::DATA_ATTR_FROM_STRING;
            }

            foreach ($keys as $key) {
                if (property_exists($cloned, $key)) {
                    unset($cloned->$key);
                    $changed = true;
                }
            }

            if ($changed) {
                $entity->set(Notification::FIELD_DATA, $cloned);
            }
        }

        $rawCreatedById = $entity->get('createdById');
        $createdById = is_string($rawCreatedById) && $rawCreatedById !== '' ? $rawCreatedById : null;

        $createdByAccess = $createdById === null
            ? 'none'
            : (
                $useChunkCache
                    ? $this->resolveUserActorAccessInChunk($createdById, $viewer, $userActorAccessCache, $preloadedEntities, $preloadedAbsent)
                    : $this->resolveUserActorAccess($createdById, $viewer)
            );

        if ($createdByAccess !== 'system') {
            $entity->clear('createdById');
            $entity->clear('createdByName');
        }
    }

    /**
     * @param array<string, bool> $recordAccessCache
     * @param array<string, 'system'|'readable'|'denied'> $userActorAccessCache
     * @param array<string, array<string, ?Entity>> $preloadedEntities
     * @param array<string, array<string, true>> $preloadedAbsent
     */
    private function scrubEmailReceivedNotification(
        Notification $entity,
        ?User $viewer = null,
        array &$recordAccessCache = [],
        array &$userActorAccessCache = [],
        array &$preloadedEntities = [],
        array $preloadedAbsent = [],
        bool $useChunkCache = false,
    ): void {
        $data = $entity->getData();
        $cloned = $data instanceof stdClass ? clone $data : null;
        $changed = false;

        if (!$this->canReadEntityName(Email::ENTITY_TYPE)) {
            $entity->clear('relatedName');

            if ($cloned !== null) {
                foreach (['emailName', 'relatedName'] as $key) {
                    if (property_exists($cloned, $key)) {
                        unset($cloned->$key);
                        $changed = true;
                    }
                }
            }
        }

        if (!$this->canReadEmailFrom()) {
            if ($cloned !== null) {
                foreach ([
                    'userId',
                    'userName',
                    'createdByName',
                    Note::DATA_ATTR_FROM_STRING,
                    Note::DATA_ATTR_PERSON_TYPE,
                    Note::DATA_ATTR_PERSON_ID,
                    Note::DATA_ATTR_PERSON_NAME,
                ] as $key) {
                    if (property_exists($cloned, $key)) {
                        unset($cloned->$key);
                        $changed = true;
                    }
                }
            }

            $rawCreatedById = $entity->get('createdById');
            $createdById = is_string($rawCreatedById) && $rawCreatedById !== '' ? $rawCreatedById : null;

            $createdByAccess = $createdById === null
                ? 'none'
                : (
                    $useChunkCache
                        ? $this->resolveUserActorAccessInChunk($createdById, $viewer, $userActorAccessCache, $preloadedEntities, $preloadedAbsent)
                        : $this->resolveUserActorAccess($createdById, $viewer)
                );

            if ($createdByAccess !== 'system') {
                $entity->clear('createdById');
                $entity->clear('createdByName');
            }
        } elseif ($cloned !== null) {
            $pType = $cloned->{Note::DATA_ATTR_PERSON_TYPE} ?? null;
            $pId = $cloned->{Note::DATA_ATTR_PERSON_ID} ?? null;

            $hasPerson = property_exists($cloned, Note::DATA_ATTR_PERSON_TYPE) ||
                property_exists($cloned, Note::DATA_ATTR_PERSON_ID) ||
                property_exists($cloned, Note::DATA_ATTR_PERSON_NAME);

            $personUnreadable = $hasPerson && (
                !is_string($pType) ||
                $pType === '' ||
                !is_string($pId) ||
                $pId === '' ||
                !$this->canReadPersonEntity(
                    $pType,
                    $pId,
                    $viewer,
                    $recordAccessCache,
                    $userActorAccessCache,
                    $preloadedEntities,
                    $preloadedAbsent,
                    $useChunkCache,
                )
            );

            if (
                $personUnreadable ||
                (
                    !$hasPerson &&
                    $this->outerEmailNotificationHasUnreadableSender(
                        $entity,
                        $viewer,
                        $cloned,
                        $recordAccessCache,
                        $userActorAccessCache,
                        $preloadedEntities,
                        $preloadedAbsent,
                        $useChunkCache,
                    )
                )
            ) {
                foreach ([
                    'userId',
                    'userName',
                    'createdByName',
                    Note::DATA_ATTR_PERSON_TYPE,
                    Note::DATA_ATTR_PERSON_ID,
                    Note::DATA_ATTR_PERSON_NAME,
                ] as $key) {
                    if (property_exists($cloned, $key)) {
                        unset($cloned->$key);
                        $changed = true;
                    }
                }

                $rawCreatedById = $entity->get('createdById');
                $createdById = is_string($rawCreatedById) && $rawCreatedById !== '' ? $rawCreatedById : null;

                $createdByAccess = $createdById === null
                    ? 'none'
                    : (
                        $useChunkCache
                            ? $this->resolveUserActorAccessInChunk($createdById, $viewer, $userActorAccessCache, $preloadedEntities, $preloadedAbsent)
                            : $this->resolveUserActorAccess($createdById, $viewer)
                    );

                if ($createdByAccess !== 'system') {
                    $entity->clear('createdById');
                    $entity->clear('createdByName');
                }
            }
        }

        if ($changed && $cloned !== null) {
            $entity->set(Notification::FIELD_DATA, $cloned);
        }
    }

    private function getMaxNumberExpr(): Expr
    {
        return Expr::max(Expr::column(Notification::ATTR_NUMBER));
    }

    /**
     * @internal
     * @return string[]
     */
    public function getRecordGroupNoteTypes(): array
    {
        return [
            Notification::TYPE_NOTE,
            Notification::TYPE_USER_REACTION,
            Notification::TYPE_COLLABORATING,
            'EventAttendee',
        ];
    }
}
