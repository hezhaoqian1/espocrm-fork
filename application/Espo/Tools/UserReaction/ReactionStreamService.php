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

namespace Espo\Tools\UserReaction;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\DateTime;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Entities\UserReaction;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Stream\UserRecordService;
use PDO;
use RuntimeException;
use stdClass;

class ReactionStreamService
{
    private const int MAX_NOTE_COUNT = 100;
    private const string MAX_PERIOD = '2 hours';
    private const string FIELD_MY_REACTIONS = 'myReactions';
    private const string FIELD_REACTION_COUNTS = 'reactionCounts';
    private const int USER_VISIBILITY_CHUNK_SIZE = 500;

    public function __construct(
        private EntityManager $entityManager,
        private UserRecordService $userRecordService,
        private User $user,
        private Config $config,
        private Acl $acl,
        private Metadata $metadata,
        private SelectBuilderFactory $selectBuilderFactory,
    ) {}

    /**
     * Get reaction updates.
     *
     * @param string[] $noteIds
     * @return stdClass[]
     * @throws Forbidden
     * @throws BadRequest
     * @throws NotFound
     * @internal
     */
    public function getReactionUpdates(DateTime $after, array $noteIds, ?string $userId): array
    {
        $maxCount = $this->getMaxCount();
        $maxRawCount = max(1000, min($maxCount, intdiv(PHP_INT_MAX, 10)) * 10);

        if (count($noteIds) > $maxRawCount) {
            throw new Forbidden("Too many note IDs.");
        }

        /** @var list<string> $filteredNoteIds */
        $filteredNoteIds = [];
        /** @var array<string, true> $seenNoteIds */
        $seenNoteIds = [];

        foreach ($noteIds as $noteId) {
            if ($noteId === '' || isset($seenNoteIds[$noteId])) {
                continue;
            }

            $seenNoteIds[$noteId] = true;
            $filteredNoteIds[] = $noteId;
        }

        if ($filteredNoteIds === []) {
            return [];
        }

        if (count($filteredNoteIds) > $maxCount) {
            throw new Forbidden("Too many note IDs.");
        }

        $availableReactions = $this->getAvailableReactions();

        if ($availableReactions === []) {
            return [];
        }

        $forbiddenAttributeList = $this->acl->getScopeForbiddenAttributeList(Note::ENTITY_TYPE);

        $canReadPost =
            $this->acl->checkField(Note::ENTITY_TYPE, Note::FIELD_POST) &&
            !in_array(Note::FIELD_POST, $forbiddenAttributeList, true);

        $canReadMyReactions =
            $canReadPost &&
            $this->acl->checkField(Note::ENTITY_TYPE, self::FIELD_MY_REACTIONS) &&
            !in_array(self::FIELD_MY_REACTIONS, $forbiddenAttributeList, true);

        $canReadReactionCounts =
            $canReadPost &&
            $this->acl->checkField(Note::ENTITY_TYPE, self::FIELD_REACTION_COUNTS) &&
            !in_array(self::FIELD_REACTION_COUNTS, $forbiddenAttributeList, true);

        if (!$canReadMyReactions && !$canReadReactionCounts) {
            return [];
        }

        $userId ??= $this->user->getId();

        $after = $this->getAfter($after);

        $updatedIds = $this->findUpdatedNoteIds(
            $filteredNoteIds,
            $after,
            $availableReactions,
            $canReadReactionCounts,
        );

        if ($updatedIds === []) {
            return [];
        }

        $searchParams = SearchParams::create()
            ->withSelect([Attribute::ID, self::FIELD_REACTION_COUNTS, self::FIELD_MY_REACTIONS])
            ->withWhereAdded(
                Item::createBuilder()
                    ->setType(Item\Type::IN)
                    ->setAttribute('id')
                    ->setValue($updatedIds)
                    ->build()
            );

        $updatedNotes = $this->userRecordService->find($userId, $searchParams);

        /** @var list<Note> $postNotes */
        $postNotes = [];

        foreach ($updatedNotes->getCollection() as $note) {
            if ($note->getType() !== Note::TYPE_POST) {
                continue;
            }

            $postNotes[] = $note;
        }

        if ($postNotes === []) {
            return [];
        }

        /** @var array<string, bool> $parentScopeCache */
        $parentScopeCache = [];
        /** @var array<string, bool> $relatedScopeCache */
        $relatedScopeCache = [];

        $preloadedEntities = $this->preloadNoteReferenceEntities(
            $postNotes,
            $parentScopeCache,
            $relatedScopeCache,
        );

        /** @var array<string, bool> $parentAccessCache */
        $parentAccessCache = [];
        /** @var array<string, bool> $relatedAccessCache */
        $relatedAccessCache = [];

        $result = [];

        foreach ($postNotes as $note) {
            if (
                !$this->canAccessNote(
                    $note,
                    $parentAccessCache,
                    $relatedAccessCache,
                    $preloadedEntities,
                    $parentScopeCache,
                    $relatedScopeCache,
                )
            ) {
                continue;
            }

            $item = (object) [
                'id' => $note->getId(),
            ];

            $hasPayload = false;

            if ($canReadMyReactions && $note->has(self::FIELD_MY_REACTIONS)) {
                $item->myReactions = $note->get(self::FIELD_MY_REACTIONS);
                $hasPayload = true;
            }

            if ($canReadReactionCounts && $note->has(self::FIELD_REACTION_COUNTS)) {
                $item->reactionCounts = $note->get(self::FIELD_REACTION_COUNTS);
                $hasPayload = true;
            }

            if (!$hasPayload) {
                continue;
            }

            $result[] = $item;
        }

        return $result;
    }

    public function getMaxCount(): int
    {
        $maxCount = $this->config->get('streamReactionsCheckMaxSize');

        if (!is_int($maxCount)) {
            return self::MAX_NOTE_COUNT;
        }

        return max(0, $maxCount);
    }

    /**
     * @param list<string> $noteIds
     * @param list<string> $availableReactions
     * @return list<string>
     */
    private function findUpdatedNoteIds(
        array $noteIds,
        DateTime $after,
        array $availableReactions,
        bool $canReadReactionCounts,
    ): array {
        $currentUserId = $this->getCurrentUserId();
        $selfOnly = !$canReadReactionCounts || $this->isSelfOnlyReactionScope();

        if ($selfOnly) {
            if ($currentUserId === '') {
                return [];
            }

            $query = SelectBuilder::create()
                ->from(UserReaction::ENTITY_TYPE)
                ->select('parentId')
                ->where([
                    'parentId' => $noteIds,
                    'parentType' => Note::ENTITY_TYPE,
                    'type' => $availableReactions,
                    'userId' => $currentUserId,
                    'createdAt>=' => $after->toString(),
                ])
                ->group('parentId')
                ->build();

            /** @var array<int, array{parentId?: mixed}> $rows */
            $rows = $this->entityManager
                ->getQueryExecutor()
                ->execute($query)
                ->fetchAll(PDO::FETCH_ASSOC);

            /** @var list<string> $updatedIds */
            $updatedIds = [];
            /** @var array<string, true> $seenUpdatedIds */
            $seenUpdatedIds = [];

            foreach ($rows as $row) {
                $parentId = $row['parentId'] ?? null;

                if (!is_string($parentId) || $parentId === '' || isset($seenUpdatedIds[$parentId])) {
                    continue;
                }

                $seenUpdatedIds[$parentId] = true;
                $updatedIds[] = $parentId;
            }

            return $updatedIds;
        }

        $query = SelectBuilder::create()
            ->from(UserReaction::ENTITY_TYPE)
            ->select(['parentId', 'userId'])
            ->distinct()
            ->where([
                'parentId' => $noteIds,
                'parentType' => Note::ENTITY_TYPE,
                'type' => $availableReactions,
                'createdAt>=' => $after->toString(),
            ])
            ->build();

        /** @var array<int, array{parentId?: mixed, userId?: mixed}> $rows */
        $rows = $this->entityManager
            ->getQueryExecutor()
            ->execute($query)
            ->fetchAll(PDO::FETCH_ASSOC);

        if ($rows === []) {
            return [];
        }

        /** @var list<array{parentId: string, userId: string}> $validRows */
        $validRows = [];
        /** @var array<string, true> $otherUserIdSet */
        $otherUserIdSet = [];
        /** @var list<string> $otherUserIds */
        $otherUserIds = [];

        foreach ($rows as $row) {
            $parentId = $row['parentId'] ?? null;
            $reactorId = $row['userId'] ?? null;

            if (!is_string($parentId) || $parentId === '' || !is_string($reactorId) || $reactorId === '') {
                continue;
            }

            $validRows[] = [
                'parentId' => $parentId,
                'userId' => $reactorId,
            ];

            if ($currentUserId !== '' && $reactorId === $currentUserId) {
                continue;
            }

            if (!isset($otherUserIdSet[$reactorId])) {
                $otherUserIdSet[$reactorId] = true;
                $otherUserIds[] = $reactorId;
            }
        }

        /** @var array<string, true> $visibleUserIdSet */
        $visibleUserIdSet = [];

        if ($currentUserId !== '') {
            $visibleUserIdSet[$currentUserId] = true;
        }

        if ($otherUserIds !== []) {
            foreach ($this->resolveVisibleOtherUserIds($otherUserIds) as $visibleId) {
                $visibleUserIdSet[$visibleId] = true;
            }
        }

        /** @var list<string> $updatedIds */
        $updatedIds = [];
        /** @var array<string, true> $seenUpdatedIds */
        $seenUpdatedIds = [];

        foreach ($validRows as $row) {
            $parentId = $row['parentId'];
            $reactorId = $row['userId'];

            if (!isset($visibleUserIdSet[$reactorId]) || isset($seenUpdatedIds[$parentId])) {
                continue;
            }

            $seenUpdatedIds[$parentId] = true;
            $updatedIds[] = $parentId;
        }

        return $updatedIds;
    }

    /**
     * @param list<Note> $notes
     * @param array<string, bool> $parentScopeCache
     * @param array<string, bool> $relatedScopeCache
     * @return array<string, array<string, ?Entity>>
     */
    private function preloadNoteReferenceEntities(
        array $notes,
        array &$parentScopeCache = [],
        array &$relatedScopeCache = [],
    ): array {
        if ($this->acl->checkAdmin() || !$this->acl->tryCheck(Note::ENTITY_TYPE, Table::ACTION_READ)) {
            return [];
        }

        $isPortal = $this->user->isPortal();

        /** @var array<string, array<string, true>> $idSetsByType */
        $idSetsByType = [];
        /** @var array<string, list<string>> $idsByType */
        $idsByType = [];

        foreach ($notes as $note) {
            if ($isPortal && $note->isInternal()) {
                continue;
            }

            $parentType = $note->getParentType();
            $parentId = $note->getParentId();
            $relatedType = $note->getRelatedType();
            $relatedId = $note->getRelatedId();

            $hasParentType = $parentType !== null && $parentType !== '';
            $hasParentId = $parentId !== null && $parentId !== '';
            $hasRelatedType = $relatedType !== null && $relatedType !== '';
            $hasRelatedId = $relatedId !== null && $relatedId !== '';

            if ($hasParentType !== $hasParentId || $hasRelatedType !== $hasRelatedId) {
                continue;
            }

            if ($hasRelatedType && $hasRelatedId) {
                if (!array_key_exists($relatedType, $relatedScopeCache)) {
                    $relatedScopeCache[$relatedType] =
                        $this->entityManager->hasRepository($relatedType) &&
                        $this->acl->tryCheck($relatedType, Table::ACTION_READ);
                }

                if ($relatedScopeCache[$relatedType]) {
                    $idKey = 'k:' . $relatedId;

                    if (!isset($idSetsByType[$relatedType][$idKey])) {
                        $idSetsByType[$relatedType][$idKey] = true;
                        $idsByType[$relatedType][] = $relatedId;
                    }
                }
            }

            if ($hasParentType && $hasParentId) {
                if (!array_key_exists($parentType, $parentScopeCache)) {
                    $parentScopeCache[$parentType] =
                        (bool) $this->metadata->get(['scopes', $parentType, 'stream']) &&
                        $this->entityManager->hasRepository($parentType) &&
                        $this->acl->tryCheck($parentType, Table::ACTION_READ) &&
                        $this->acl->tryCheck($parentType, Table::ACTION_STREAM);
                }

                if ($parentScopeCache[$parentType]) {
                    $idKey = 'k:' . $parentId;

                    if (!isset($idSetsByType[$parentType][$idKey])) {
                        $idSetsByType[$parentType][$idKey] = true;
                        $idsByType[$parentType][] = $parentId;
                    }
                }
            }
        }

        /** @var array<string, array<string, ?Entity>> $preloaded */
        $preloaded = [];

        foreach ($idsByType as $entityType => $ids) {
            foreach ($ids as $id) {
                $preloaded[$entityType]['k:' . $id] = null;
            }

            $repository = $this->entityManager->getRepository($entityType);

            if (!$repository instanceof RDBRepository) {
                continue;
            }

            foreach (array_chunk($ids, self::USER_VISIBILITY_CHUNK_SIZE) as $chunk) {
                $collection = $repository
                    ->where([Attribute::ID => $chunk])
                    ->find();

                foreach ($collection as $entity) {
                    if ($entity->hasId()) {
                        $preloaded[$entityType]['k:' . $entity->getId()] = $entity;
                    }
                }
            }
        }

        return $preloaded;
    }

    /**
     * @param array<string, bool> $parentAccessCache
     * @param array<string, bool> $relatedAccessCache
     * @param array<string, array<string, ?Entity>> $preloadedEntities
     * @param array<string, bool> $parentScopeCache
     * @param array<string, bool> $relatedScopeCache
     */
    private function canAccessNote(
        Note $note,
        array &$parentAccessCache,
        array &$relatedAccessCache,
        array $preloadedEntities = [],
        array &$parentScopeCache = [],
        array &$relatedScopeCache = [],
    ): bool {
        if ($this->user->isPortal() && $note->isInternal()) {
            return false;
        }

        if ($this->acl->checkAdmin()) {
            return true;
        }

        $parentType = $note->getParentType();
        $parentId = $note->getParentId();
        $relatedType = $note->getRelatedType();
        $relatedId = $note->getRelatedId();

        $hasParentType = $parentType !== null && $parentType !== '';
        $hasParentId = $parentId !== null && $parentId !== '';
        $hasRelatedType = $relatedType !== null && $relatedType !== '';
        $hasRelatedId = $relatedId !== null && $relatedId !== '';

        if ($hasParentType !== $hasParentId || $hasRelatedType !== $hasRelatedId) {
            return false;
        }

        if (!$this->acl->tryCheck(Note::ENTITY_TYPE, Table::ACTION_READ)) {
            return false;
        }

        if ($hasRelatedType && $hasRelatedId) {
            $relatedKey = $relatedType . ':' . $relatedId;

            if (!array_key_exists($relatedKey, $relatedAccessCache)) {
                if (!array_key_exists($relatedType, $relatedScopeCache)) {
                    $relatedScopeCache[$relatedType] =
                        $this->entityManager->hasRepository($relatedType) &&
                        $this->acl->tryCheck($relatedType, Table::ACTION_READ);
                }

                $relatedAllowed = false;

                if ($relatedScopeCache[$relatedType]) {
                    $idKey = 'k:' . $relatedId;
                    $related = array_key_exists($relatedType, $preloadedEntities) &&
                        array_key_exists($idKey, $preloadedEntities[$relatedType])
                        ? $preloadedEntities[$relatedType][$idKey]
                        : $this->entityManager->getEntityById($relatedType, $relatedId);
                    $relatedAllowed = $related !== null && $this->acl->tryCheck($related, Table::ACTION_READ);
                }

                $relatedAccessCache[$relatedKey] = $relatedAllowed;
            }

            if (!$relatedAccessCache[$relatedKey]) {
                return false;
            }
        }

        if ($hasParentType && $hasParentId) {
            $parentKey = $parentType . ':' . $parentId;

            if (!array_key_exists($parentKey, $parentAccessCache)) {
                if (!array_key_exists($parentType, $parentScopeCache)) {
                    $parentScopeCache[$parentType] =
                        (bool) $this->metadata->get(['scopes', $parentType, 'stream']) &&
                        $this->entityManager->hasRepository($parentType) &&
                        $this->acl->tryCheck($parentType, Table::ACTION_READ) &&
                        $this->acl->tryCheck($parentType, Table::ACTION_STREAM);
                }

                $parentAllowed = false;

                if ($parentScopeCache[$parentType]) {
                    $idKey = 'k:' . $parentId;
                    $parent = array_key_exists($parentType, $preloadedEntities) &&
                        array_key_exists($idKey, $preloadedEntities[$parentType])
                        ? $preloadedEntities[$parentType][$idKey]
                        : $this->entityManager->getEntityById($parentType, $parentId);
                    $parentAllowed =
                        $parent !== null &&
                        $this->acl->tryCheck($parent, Table::ACTION_READ) &&
                        $this->acl->tryCheck($parent, Table::ACTION_STREAM);
                }

                $parentAccessCache[$parentKey] = $parentAllowed;
            }

            return $parentAccessCache[$parentKey];
        }

        return $this->acl->checkEntityRead($note);
    }

    private function isSelfOnlyReactionScope(): bool
    {
        if ($this->user->isPortal()) {
            return true;
        }

        try {
            if (!$this->acl->checkScope(User::ENTITY_TYPE, Table::ACTION_READ)) {
                return true;
            }

            if (
                $this->acl->getLevel(User::ENTITY_TYPE, Table::ACTION_READ) === Table::LEVEL_OWN &&
                $this->acl->getPermissionLevel(Permission::PORTAL) !== Table::LEVEL_YES
            ) {
                return true;
            }
        } catch (Forbidden|BadRequest|NotAvailable|NotImplemented|RuntimeException) {
            return true;
        }

        return false;
    }

    /**
     * @param list<string> $userIds
     * @return list<string>
     */
    private function resolveVisibleOtherUserIds(array $userIds): array
    {
        try {
            $baseQuery = $this->selectBuilderFactory
                ->create()
                ->from(User::ENTITY_TYPE)
                ->forUser($this->user)
                ->withAccessControlFilter()
                ->buildQueryBuilder()
                ->select([Attribute::ID])
                ->build();

            $visibleIds = [];

            foreach (array_chunk($userIds, self::USER_VISIBILITY_CHUNK_SIZE) as $chunk) {
                $query = SelectBuilder::create()
                    ->clone($baseQuery)
                    ->where([Attribute::ID => $chunk])
                    ->build();

                /** @var array<int, array{id?: mixed}> $userRows */
                $userRows = $this->entityManager
                    ->getQueryExecutor()
                    ->execute($query)
                    ->fetchAll(PDO::FETCH_ASSOC);

                foreach ($userRows as $userRow) {
                    $id = $userRow['id'] ?? null;

                    if (is_string($id) && $id !== '') {
                        $visibleIds[] = $id;
                    }
                }
            }

            return $visibleIds;
        } catch (Forbidden|BadRequest|NotAvailable|NotImplemented|RuntimeException) {
            return [];
        }
    }

    private function getCurrentUserId(): string
    {
        try {
            return $this->user->hasId() ? $this->user->getId() : '';
        } catch (RuntimeException) {
            return '';
        }
    }

    /**
     * @return list<string>
     */
    private function getAvailableReactions(): array
    {
        $raw = $this->config->get('availableReactions');

        if (!is_array($raw)) {
            return [];
        }

        /** @var list<string> $list */
        $list = [];
        /** @var array<string, true> $seen */
        $seen = [];

        foreach ($raw as $item) {
            if (!is_string($item) || $item === '' || isset($seen[$item])) {
                continue;
            }

            $seen[$item] = true;
            $list[] = $item;
        }

        return $list;
    }

    private function getAfter(DateTime $after): DateTime
    {
        $afterMax = DateTime::createNow()->modify('-' . self::MAX_PERIOD);

        if ($afterMax->isGreaterThan($after)) {
            $after = $afterMax;
        }

        return $after;
    }
}
