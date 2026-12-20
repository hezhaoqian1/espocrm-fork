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
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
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
use Throwable;

class RecordService implements Di\UserAware, Di\AclManagerAware, Di\InjectableFactoryAware
{
    private const string COLUMN_GROUP_TYPE = 'groupType';
    private const string COLUMN_GROUP_UNREAD_COUNT = 'groupedUnreadCount';
    private const int MAX_LOOKAHEAD_BATCHES = 20;
    private const int NOT_READ_COUNT_BATCH_SIZE = 200;
    private const int MAX_NOT_READ_COUNT_BATCHES = 50;
    private const string MAX_SIGNED_BIGINT = '9223372036854775807';

    private ?User $currentUser = null;
    private ?AclManager $aclManager = null;
    private ?InjectableFactory $injectableFactory = null;
    private ?Acl $activeAcl = null;
    private ?string $activeAclUserId = null;
    private ?User $activeUser = null;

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
        $prevUser = $this->activeUser;
        $this->activeAcl = $this->resolveUserAcl($user);
        $this->activeAclUserId = $user->getId();
        $this->activeUser = $user;

        try {
            return $fn();
        } finally {
            $this->activeAcl = $prevAcl;
            $this->activeAclUserId = $prevUserId;
            $this->activeUser = $prevUser;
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

        $hasLimit = $limit !== null;
        $canLookahead = $hasLimit && ($offset === null || $offset === 0);

        $kept = [];
        $cursorBeforeNumber = $beforeNumber;
        $rawHasMore = false;
        $batches = 0;

        while (true) {
            $batches++;

            $queryBuilder = $this->isGroupingEnabled($user) ?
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

            $preparedBatch = $this->prepareCollection($rawCollection, $user);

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

        $groupedCountMap = $this->getActionGroupedCountMap($collection, $user->getId());

        $ids = [];
        $actionIds = [];

        foreach ($collection as $entity) {
            if (!$entity->getGroupType()) {
                $ids[] = $entity->getId();
            }

            $groupedCount = null;

            if ($this->isGroupingEnabled($user) && $entity->getGroupType()) {
                $groupedCount = -1;

                $relatedParentType = $entity->get(Notification::ATTR_RELATED_PARENT_TYPE);

                if (is_string($relatedParentType) && $relatedParentType !== '' && $this->canReadEntityName($relatedParentType)) {
                    $entity->loadParentNameField(Notification::FIELD_RELATED_PARENT);
                }
            }

            if ($entity->getActionId() && $this->isActionGroupingEnabled() && !$this->isGroupingEnabled($user)) {
                $actionIds[] = $entity->getActionId();

                $groupedCount = $groupedCountMap[$entity->getActionId()] ?? 0;
            }

            $entity->setGroupedCount($groupedCount);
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
        return $this->withUserAcl($user, function () use ($collection, $user): EntityCollection {
            if (!$collection instanceof EntityCollection) {
                $collection = new EntityCollection([...$collection], Notification::ENTITY_TYPE);
            }

            $count = count($collection);

            foreach ($collection as $i => $entity) {
                $this->prepareListItem(
                    entity: $entity,
                    index: $i,
                    collection: $collection,
                    count: $count,
                    user: $user,
                );
            }

            /** @var EntityCollection<Notification> */
            return new EntityCollection([...$collection], Notification::ENTITY_TYPE);
        });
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

        $query = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Notification::ENTITY_TYPE)
            ->set([Notification::ATTR_READ => true])
            ->where([Notification::ATTR_USER_ID => $user->getId()])
            ->where(
                Cond::or(
                    Cond::in(Expr::column(Attribute::ID), $ids),
                    Cond::in(Expr::column(Notification::ATTR_ACTION_ID), $actionIds),
                )
            )
            ->build();

        $this->entityManager->getQueryExecutor()->execute($query);
    }

    /**
     * @param EntityCollection<Notification> $collection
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
            $note->clear($field . 'Ids');
            $note->clear($field . 'Names');

            if ($field === 'attachments') {
                $note->clear('attachmentsTypes');
            }

            return;
        }

        $note->loadLinkMultipleField($field);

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

            if (!$this->canReadRecord($targetEntityType, $id, $viewer)) {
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

        $note->set($field . 'Ids', $keptIds);

        if ($canReadName) {
            $note->set($field . 'Names', $keptNames);
        } else {
            $note->clear($field . 'Names');
        }

        if ($field === 'attachments') {
            $note->set('attachmentsTypes', $keptTypes);
        }
    }

    private function scrubNoteAuthorFields(Note $note, ?User $viewer = null): void
    {
        $this->scrubNoteCreatedByFields($note, $viewer);
        $this->scrubNoteModifiedByFields($note, $viewer);
    }

    private function scrubNoteCreatedByFields(Note $note, ?User $viewer = null): void
    {
        $rawCreatedById = $note->get('createdById');
        $createdById = is_string($rawCreatedById) && $rawCreatedById !== '' ? $rawCreatedById : null;

        if ($createdById !== null) {
            $actorAccess = $this->resolveUserActorAccess($createdById, $viewer);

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

    private function scrubNoteModifiedByFields(Note $note, ?User $viewer = null): void
    {
        $rawModifiedById = $note->get('modifiedById');
        $modifiedById = is_string($rawModifiedById) && $rawModifiedById !== '' ? $rawModifiedById : null;

        if ($modifiedById !== null) {
            $actorAccess = $this->resolveUserActorAccess($modifiedById, $viewer);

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
     * @return array<string, int>
     */
    private function getActionGroupedCountMap(EntityCollection $collection, string $userId): array
    {
        if (!$this->isActionGroupingEnabled()) {
            return [];
        }

        $groupedCountMap = [];

        $actionIds = [];

        foreach ($collection as $note) {
            if ($note->getActionId()) {
                $actionIds[] = $note->getActionId();
            }
        }

        $countsQuery = SelectBuilder::create()
            ->from(Notification::ENTITY_TYPE)
            ->select(Expr::count(Expr::column(Attribute::ID)), 'count')
            ->select(Expr::column(Notification::ATTR_ACTION_ID))
            ->where([
                Notification::ATTR_ACTION_ID => $actionIds,
                Notification::ATTR_USER_ID => $userId,
            ])
            ->group(Expr::column(Notification::ATTR_ACTION_ID))
            ->build();

        $rows = $this->entityManager->getQueryExecutor()->execute($countsQuery)->fetchAll();

        foreach ($rows as $row) {
            $actionId = $row[Notification::ATTR_ACTION_ID] ?? null;

            if (!is_string($actionId)) {
                continue;
            }

            $groupedCountMap[$actionId] = $row['count'] ?? 0;
        }

        return $groupedCountMap;
    }

    private function isActionGroupingEnabled(): bool
    {
        // @todo Param in preferences?
        return (bool) ($this->config->get('notificationGrouping') ?? true);
    }

    private function prepareSetFields(
        Notification $entity,
        ?string $relatedType = null,
        ?User $viewer = null,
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
        $createdByAccess = $createdById !== null ? $this->resolveUserActorAccess($createdById, $viewer) : 'none';
        $dataUserAccess = $dataUserId !== null
            ? ($dataUserId === $createdById ? $createdByAccess : $this->resolveUserActorAccess($dataUserId, $viewer))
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

    private function buildReadableEntityIdSubQuery(
        string $entityType,
        User $user,
        bool $isBooleanScope = false
    ): Select {
        $resolverKey = $user->isPortal()
            ? 'portalAccessControlFilterResolverClassName'
            : 'accessControlFilterResolverClassName';
        $hasCustomResolver = !empty($this->metadata->get(['selectDefs', $entityType, $resolverKey]));

        if (!$isBooleanScope && !$hasCustomResolver && $this->canReadScope($entityType)) {
            $acl = $this->getAcl();

            try {
                $readLevel = $acl->getLevel($entityType, Table::ACTION_READ);
            } catch (AclNotImplemented) {
                $readLevel = null;
            }

            if ($readLevel === Table::LEVEL_NO) {
                $scopeItem = $this->metadata->get(['scopes', $entityType]);
                $scopeAclMode = is_array($scopeItem)
                    ? ($user->isPortal() ? ($scopeItem['aclPortal'] ?? null) : ($scopeItem['acl'] ?? null))
                    : null;

                if (in_array($scopeAclMode, ['boolean', false, null], true)) {
                    $isBooleanScope = true;
                }
            }
        }

        if ($isBooleanScope && !$hasCustomResolver) {
            return $this->buildBooleanScopeReadableEntityIdSubQuery($entityType, $user);
        }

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

    private function buildBooleanScopeReadableEntityIdSubQuery(string $entityType, User $user): Select
    {
        $allFilterName = $user->isPortal() ? 'portalAll' : 'all';
        $hasCustomMandatory = !empty(
            $this->metadata->get(['selectDefs', $entityType, 'accessControlFilterClassNameMap', 'mandatory'])
        );
        $hasCustomAll = !empty(
            $this->metadata->get(['selectDefs', $entityType, 'accessControlFilterClassNameMap', $allFilterName])
        );

        $builder = SelectBuilder::create()
            ->from($entityType)
            ->select([Attribute::ID]);

        if (!$hasCustomMandatory && !$hasCustomAll) {
            return $builder->build();
        }

        $emptyQuery = static fn (): Select => SelectBuilder::create()
            ->from($entityType)
            ->select([Attribute::ID])
            ->where([Attribute::ID => null])
            ->build();

        if ($this->injectableFactory === null) {
            return $emptyQuery();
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
                !$this->aclManager instanceof PortalAclManager
            ) {
                return $emptyQuery();
            }

            $bindingsBuilder->bindInstance(PortalAcl::class, $activeAcl);
            $bindingsBuilder->bindInstance(PortalAclManager::class, $this->aclManager);
        }

        try {
            $filterFactory = $this->injectableFactory->createWithBinding(
                AccessControlFilterFactory::class,
                $bindingsBuilder->build()
            );

            if ($hasCustomMandatory) {
                if (!$filterFactory->has($entityType, 'mandatory')) {
                    return $emptyQuery();
                }

                $filterFactory->create($entityType, $user, 'mandatory')->apply($builder);
            }

            if ($hasCustomAll) {
                if (!$filterFactory->has($entityType, $allFilterName)) {
                    return $emptyQuery();
                }

                $filterFactory->create($entityType, $user, $allFilterName)->apply($builder);
            }
        } catch (Throwable) {
            return $emptyQuery();
        }

        return $builder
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

        $isPortalAcl = $acl instanceof PortalAcl;
        $isAdmin = $user !== null
            ? ($user->isEffectiveAdmin() && !$user->isPortal() && $acl->checkAdmin())
            : (!$isPortalAcl && $acl->checkAdmin());
        $isSuperAdmin = $user !== null && $user->isSuperAdmin() && $isAdmin;
        $allFilterKey = $isPortalAcl ? 'portalAll' : 'all';
        $resolverKey = $isPortalAcl
            ? 'portalAccessControlFilterResolverClassName'
            : 'accessControlFilterResolverClassName';
        $checkerKey = $isPortalAcl
            ? 'portalAccessCheckerClassName'
            : 'accessCheckerClassName';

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
            $hasSelectAll = !empty($this->metadata->get(['selectDefs', $scope, 'accessControlFilterClassNameMap', $allFilterKey]));
            $hasSelectResolver = !empty($this->metadata->get(['selectDefs', $scope, $resolverKey]));
            $hasCustomAccessChecker = !empty($this->metadata->get(['aclDefs', $scope, $checkerKey]));

            if ($level === Table::LEVEL_ALL) {
                if (
                    ($scope === User::ENTITY_TYPE && !$isSuperAdmin) ||
                    (!$isSuperAdmin && ($hasSelectMandatory || $hasSelectAll || $hasSelectResolver || $hasCustomAccessChecker))
                ) {
                    $restricted[] = $scope;
                }

                continue;
            }

            if ($level === Table::LEVEL_NO) {
                if (!$isSuperAdmin && ($hasSelectResolver || $hasSelectFilterMap)) {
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
            $user !== null &&
            $user->isSuperAdmin() &&
            $user->isEffectiveAdmin() &&
            !$user->isPortal() &&
            !$isPortalAcl &&
            $acl->checkAdmin()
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
        $levelFilterKeyMap = $isPortalAcl
            ? [
                Table::LEVEL_ALL => 'portalAll',
                Table::LEVEL_OWN => 'portalOnlyOwn',
                PortalTable::LEVEL_ACCOUNT => 'portalOnlyAccount',
                PortalTable::LEVEL_CONTACT => 'portalOnlyContact',
            ]
            : [
                Table::LEVEL_ALL => 'all',
                Table::LEVEL_TEAM => 'onlyTeam',
                Table::LEVEL_OWN => 'onlyOwn',
            ];
        // Exact built-in CRM checkers whose checkEntityRead() delegates LEVEL_ALL directly to DefaultAccessChecker (always true).
        // Never skip by scope name alone so custom AccessChecker overrides on Meeting/Call/MassEmail still route to Rest.
        $sqlParityLevelAllCheckerMap = [
            'Meeting' => 'Espo\\Modules\\Crm\\Classes\\Acl\\Meeting\\AccessChecker',
            'Call' => 'Espo\\Modules\\Crm\\Classes\\Acl\\Call\\AccessChecker',
            'MassEmail' => 'Espo\\Modules\\Crm\\Classes\\Acl\\MassEmail\\AccessChecker',
        ];

        foreach ($scopes as $scope => $item) {
            if (
                !is_string($scope) ||
                !is_array($item) ||
                empty($item['entity']) ||
                !empty($item['skipRebuild']) ||
                $scope === Note::ENTITY_TYPE ||
                $scope === Email::ENTITY_TYPE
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

            $checkerClass = $this->metadata->get(['aclDefs', $scope, $checkerKey]);

            if (
                !$isPortalAcl &&
                $level === Table::LEVEL_ALL &&
                isset($sqlParityLevelAllCheckerMap[$scope]) &&
                $checkerClass === $sqlParityLevelAllCheckerMap[$scope]
            ) {
                continue;
            }

            if ($this->metadata->get(['selectDefs', $scope, $resolverKey])) {
                continue;
            }

            $filterMap = $this->metadata->get(['selectDefs', $scope, 'accessControlFilterClassNameMap']);
            $levelFilterKey = $levelFilterKeyMap[$level] ?? null;
            $hasLevelSqlFilter = is_array($filterMap) && (
                ($levelFilterKey !== null && !empty($filterMap[$levelFilterKey])) ||
                ($level === Table::LEVEL_NO && !empty($filterMap[$allFilterKey])) ||
                ($level !== Table::LEVEL_NO && !empty($filterMap['mandatory']))
            );

            if (!$hasLevelSqlFilter && $checkerClass) {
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

        $resolverKey = $user->isPortal()
            ? 'portalAccessControlFilterResolverClassName'
            : 'accessControlFilterResolverClassName';

        if ($this->metadata->get(['selectDefs', $entityType, $resolverKey])) {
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
                !$this->aclManager instanceof PortalAclManager
            ) {
                return null;
            }

            $bindingsBuilder->bindInstance(PortalAcl::class, $activeAcl);
            $bindingsBuilder->bindInstance(PortalAclManager::class, $this->aclManager);
        }

        try {
            $filterFactory = $this->injectableFactory->createWithBinding(
                AccessControlFilterFactory::class,
                $bindingsBuilder->build()
            );

            if (!$filterFactory->has($entityType, $streamFilterName)) {
                return null;
            }

            $streamBuilder = SelectBuilder::create()
                ->from($entityType)
                ->select([Attribute::ID]);

            if ($filterFactory->has($entityType, 'mandatory')) {
                $filterFactory->create($entityType, $user, 'mandatory')->apply($streamBuilder);
            }

            $filterFactory->create($entityType, $user, $streamFilterName)->apply($streamBuilder);
        } catch (Throwable) {
            return null;
        }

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
        if ($user->isSuperAdmin() && $user->isEffectiveAdmin() && !$user->isPortal()) {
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
        $isRegularAdmin = $user->isEffectiveAdmin() && !$user->isSuperAdmin() && !$user->isPortal();
        $parentOrBranches = [];

        // Branch 1: parentless Note::TYPE_POST matching Note\AccessChecker / AclPortal\Note\AccessChecker.
        $parentlessTargetOr = [
            Cond::equal(Expr::column('createdById'), Expr::value($user->getId())),
        ];

        $activePortalNoteSub = SelectBuilder::create()
            ->from('NotePortal')
            ->select(['noteId'])
            ->where([
                Attribute::DELETED => false,
                'portalId=s' => SelectBuilder::create()
                    ->from(Portal::ENTITY_TYPE)
                    ->select([Attribute::ID])
                    ->where([Attribute::DELETED => false])
                    ->build(),
            ])
            ->where(Expr::isNotNull(Expr::column('noteId')))
            ->build();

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
        } elseif ($isRegularAdmin) {
            $parentlessTargetOr[] = AndGroup::create(
                Cond::equal(Expr::column('targetType'), Expr::value(Note::TARGET_ALL)),
                Cond::equal(Expr::column('isGlobal'), Expr::value(true))
            );

            $parentlessTargetOr[] = AndGroup::create(
                Cond::equal(Expr::column('targetType'), Expr::value(Note::TARGET_TEAMS)),
                Cond::in(
                    Expr::column(Attribute::ID),
                    SelectBuilder::create()
                        ->from('NoteTeam')
                        ->select(['noteId'])
                        ->where([
                            Attribute::DELETED => false,
                            'teamId=s' => SelectBuilder::create()
                                ->from(Team::ENTITY_TYPE)
                                ->select([Attribute::ID])
                                ->where([Attribute::DELETED => false])
                                ->build(),
                        ])
                        ->where(Expr::isNotNull(Expr::column('noteId')))
                        ->build()
                )
            );

            $parentlessTargetOr[] = AndGroup::create(
                Cond::equal(Expr::column('targetType'), Expr::value(Note::TARGET_PORTALS)),
                Cond::in(Expr::column(Attribute::ID), $activePortalNoteSub)
            );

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
                        ->where(Expr::isNotNull(Expr::column('noteId')))
                        ->build()
                )
            );

            if (
                $this->entityManager->hasRepository(User::ENTITY_TYPE) &&
                $this->entityManager->getRepository(User::ENTITY_TYPE) instanceof RDBRepository &&
                $this->canReadScope(User::ENTITY_TYPE)
            ) {
                $readableUsersSub = $this->buildReadableEntityIdSubQuery(User::ENTITY_TYPE, $user);

                $parentlessTargetOr[] = AndGroup::create(
                    Cond::equal(Expr::column('targetType'), Expr::value(Note::TARGET_SELF)),
                    Expr::isNotNull(Expr::column('createdById')),
                    Cond::in(Expr::column('createdById'), $readableUsersSub)
                );

                $parentlessTargetOr[] = AndGroup::create(
                    Cond::equal(Expr::column('targetType'), Expr::value(Note::TARGET_USERS)),
                    Expr::isNotNull(Expr::column('createdById')),
                    Cond::in(Expr::column('createdById'), $readableUsersSub),
                    Cond::in(
                        Expr::column(Attribute::ID),
                        SelectBuilder::create()
                            ->from('NoteUser')
                            ->select(['noteId'])
                            ->where([Attribute::DELETED => false])
                            ->where(Expr::isNotNull(Expr::column('noteId')))
                            ->where(Expr::isNotNull(Expr::column('userId')))
                            ->where(Cond::notEqual(Expr::column('userId'), Expr::value('')))
                            ->build()
                    ),
                    Cond::notIn(
                        Expr::column(Attribute::ID),
                        SelectBuilder::create()
                            ->from('NoteUser')
                            ->select(['noteId'])
                            ->where([Attribute::DELETED => false])
                            ->where(Expr::isNotNull(Expr::column('noteId')))
                            ->where(Expr::isNotNull(Expr::column('userId')))
                            ->where(Cond::notEqual(Expr::column('userId'), Expr::value('')))
                            ->where(
                                Cond::notIn(Expr::column('userId'), $readableUsersSub)
                            )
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
                $parentlessTargetOr[] = AndGroup::create(
                    Cond::equal(Expr::column('targetType'), Expr::value(Note::TARGET_PORTALS)),
                    Cond::in(Expr::column(Attribute::ID), $activePortalNoteSub)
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

        // Branch 2: parented Note requiring live parent existence + ACTION_READ (+ ACTION_STREAM for non-admins).
        $scopes = $this->metadata->get('scopes', []);
        $phpOnlyScopeMap = array_fill_keys($this->getPhpOnlyRestrictedScopes($user), true);

        if (is_array($scopes)) {
            foreach ($scopes as $scope => $item) {
                if (
                    !is_string($scope) ||
                    !is_array($item) ||
                    empty($item['entity']) ||
                    !empty($item['skipRebuild']) ||
                    $scope === Note::ENTITY_TYPE ||
                    isset($phpOnlyScopeMap[$scope])
                ) {
                    continue;
                }

                if (
                    !$isRegularAdmin &&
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

                if (!$this->canReadScope($scope)) {
                    continue;
                }

                if (!$isRegularAdmin && !$this->canStreamScope($scope)) {
                    continue;
                }

                try {
                    $readLevel = $acl->getLevel($scope, Table::ACTION_READ);
                    $streamLevel = $isRegularAdmin ? Table::LEVEL_ALL : $acl->getLevel($scope, Table::ACTION_STREAM);
                } catch (AclNotImplemented) {
                    continue;
                }

                // Boolean / non-level ACL scopes (e.g. Import, Webhook) use ScopeData::fromRaw(true),
                // where canReadScope() is true while getLevel(ACTION_READ) returns LEVEL_NO.
                $scopeAclMode = $user->isPortal()
                    ? ($item['aclPortal'] ?? null)
                    : ($item['acl'] ?? null);
                $isBooleanScope = in_array($scopeAclMode, ['boolean', false, null], true) &&
                    $readLevel === Table::LEVEL_NO &&
                    ($isRegularAdmin || $streamLevel === Table::LEVEL_NO);

                if (
                    (!$isBooleanScope && $readLevel === Table::LEVEL_NO) ||
                    (!$isRegularAdmin && !$isBooleanScope && $streamLevel === Table::LEVEL_NO)
                ) {
                    continue;
                }

                $scopeBranch = [
                    Cond::equal(Expr::column('parentType'), Expr::value($scope)),
                    Expr::isNotNull(Expr::column('parentId')),
                    Cond::in(
                        Expr::column('parentId'),
                        $this->buildReadableEntityIdSubQuery($scope, $user, $isBooleanScope)
                    ),
                ];

                if (
                    !$isRegularAdmin &&
                    !$isBooleanScope &&
                    $streamLevel !== Table::LEVEL_ALL &&
                    $streamLevel !== $readLevel
                ) {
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

                if (!$user->isSuperAdmin() || !$user->isEffectiveAdmin() || $user->isPortal()) {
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

        return $this->canReadMissingRecordInCurrentAcl(
            $entityType,
            $viewer ?? $this->activeUser ?? $this->currentUser
        );
    }

    /**
     * @internal
     */
    public function canReadMissingRecord(string $entityType, ?User $user = null): bool
    {
        $effectiveUser = $user ?? $this->activeUser ?? $this->currentUser;

        if ($user !== null) {
            return $this->withUserAcl(
                $user,
                fn (): bool => $this->canReadMissingRecordInCurrentAcl($entityType, $effectiveUser)
            );
        }

        return $this->canReadMissingRecordInCurrentAcl($entityType, $effectiveUser);
    }

    private function canReadMissingRecordInCurrentAcl(string $entityType, ?User $effectiveUser): bool
    {
        $acl = $this->getAcl();

        if (!$this->canReadScope($entityType)) {
            return false;
        }

        if ($acl->getLevel($entityType, Table::ACTION_READ) !== Table::LEVEL_ALL) {
            return false;
        }

        $isSuperAdmin = $effectiveUser !== null &&
            $effectiveUser->isSuperAdmin() &&
            $effectiveUser->isEffectiveAdmin() &&
            !$effectiveUser->isPortal() &&
            $acl->checkAdmin();

        if ($isSuperAdmin) {
            return true;
        }

        if ($entityType === User::ENTITY_TYPE) {
            return false;
        }

        if (!empty($this->metadata->get(['selectDefs', $entityType, 'accessControlFilterClassNameMap', 'mandatory']))) {
            return false;
        }

        if ($effectiveUser === null) {
            if (
                !empty($this->metadata->get(['selectDefs', $entityType, 'accessControlFilterClassNameMap', 'all'])) ||
                !empty($this->metadata->get(['selectDefs', $entityType, 'accessControlFilterClassNameMap', 'portalAll'])) ||
                !empty($this->metadata->get(['selectDefs', $entityType, 'accessControlFilterResolverClassName'])) ||
                !empty($this->metadata->get(['selectDefs', $entityType, 'portalAccessControlFilterResolverClassName'])) ||
                !empty($this->metadata->get(['aclDefs', $entityType, 'accessCheckerClassName'])) ||
                !empty($this->metadata->get(['aclDefs', $entityType, 'portalAccessCheckerClassName']))
            ) {
                return false;
            }

            return true;
        }

        $allFilterKey = $effectiveUser->isPortal() ? 'portalAll' : 'all';

        if (!empty($this->metadata->get(['selectDefs', $entityType, 'accessControlFilterClassNameMap', $allFilterKey]))) {
            return false;
        }

        $resolverKey = $effectiveUser->isPortal()
            ? 'portalAccessControlFilterResolverClassName'
            : 'accessControlFilterResolverClassName';

        if (!empty($this->metadata->get(['selectDefs', $entityType, $resolverKey]))) {
            return false;
        }

        $checkerKey = $effectiveUser->isPortal()
            ? 'portalAccessCheckerClassName'
            : 'accessCheckerClassName';

        if (!empty($this->metadata->get(['aclDefs', $entityType, $checkerKey]))) {
            return false;
        }

        return true;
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

        $hasAllUsersLevel = $acl->getLevel(User::ENTITY_TYPE, Table::ACTION_READ) === Table::LEVEL_ALL;

        $isEffectiveSuperAdmin = $viewer !== null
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

        return $isEffectiveSuperAdmin ? 'readable' : 'denied';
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

    private function canReadPersonEntity(string $entityType, string $id, ?User $viewer = null): bool
    {
        if (!$this->canReadScope($entityType) || !$this->canReadRecord($entityType, $id, $viewer)) {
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

    private function canReadWrappedEmailNote(Note $note, ?User $viewer = null): bool
    {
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
            if (!$this->canReadRecord(Email::ENTITY_TYPE, $emailId, $viewer)) {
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

    private function outerEmailNotificationHasUnreadableSender(
        Notification $entity,
        ?User $viewer = null,
        ?stdClass $noteData = null,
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
            if ($this->resolveUserActorAccess($uid, $viewer) === 'system') {
                continue;
            }

            if (!$this->canReadPersonEntity(User::ENTITY_TYPE, $uid, $viewer)) {
                return true;
            }
        }

        return false;
    }

    private function outerNotificationHasUnreadablePerson(Notification $entity, ?User $viewer = null): bool
    {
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
            !$this->canReadPersonEntity($pType, $pId, $viewer);
    }

    private function scrubOuterEmailFromFields(
        Notification $entity,
        ?User $viewer = null,
        bool $scrubFromString = true,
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

        if ($createdById === null || $this->resolveUserActorAccess($createdById, $viewer) !== 'system') {
            $entity->clear('createdById');
            $entity->clear('createdByName');
        }
    }

    private function scrubEmailReceivedNotification(Notification $entity, ?User $viewer = null): void
    {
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

            if ($createdById === null || $this->resolveUserActorAccess($createdById, $viewer) !== 'system') {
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
                !$this->canReadPersonEntity($pType, $pId, $viewer)
            );

            if (
                $personUnreadable ||
                (!$hasPerson && $this->outerEmailNotificationHasUnreadableSender($entity, $viewer, $cloned))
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

                if ($createdById === null || $this->resolveUserActorAccess($createdById, $viewer) !== 'system') {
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
