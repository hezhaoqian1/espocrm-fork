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

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Entities\UserReaction;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Query\SelectBuilder;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use TypeError;

/**
 * @internal
 */
class MassNotePreparator
{
    private const string FIELD_MY_REACTIONS = 'myReactions';
    private const string FIELD_REACTION_COUNTS = 'reactionCounts';
    private const int ID_CHUNK_SIZE = 500;
    private const int USER_VISIBILITY_CHUNK_SIZE = 500;

    public function __construct(
        private EntityManager $entityManager,
        private User $user,
        private Config $config,
        private Acl $acl,
        private SelectBuilderFactory $selectBuilderFactory,
    ) {}

    /**
     * @param iterable<Note> $notes
     */
    public function prepare(iterable $notes): void
    {
        $availableReactions = $this->getAvailableReactions();

        if ($availableReactions === []) {
            return;
        }

        /** @var Note[] $noteList */
        $noteList = [];

        foreach ($notes as $note) {
            $noteList[] = $note;
        }

        if ($noteList === []) {
            return;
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

        if (!$canReadMyReactions) {
            $this->clearAttribute($noteList, self::FIELD_MY_REACTIONS);
        }

        if (!$canReadReactionCounts) {
            $this->clearAttribute($noteList, self::FIELD_REACTION_COUNTS);
        }

        if (!$canReadMyReactions && !$canReadReactionCounts) {
            return;
        }

        $ids = $this->getPostIds($noteList);

        if ($ids === []) {
            return;
        }

        /** @var ?array<string, list<string>> $myReactionsByNoteKey */
        $myReactionsByNoteKey = null;

        if ($canReadMyReactions) {
            $myReactionsByNoteKey = $this->prepareMyReactions($ids, $noteList, $availableReactions);
        }

        if ($canReadReactionCounts) {
            $this->prepareReactionCounts($ids, $noteList, $availableReactions, $myReactionsByNoteKey);
        }
    }

    /**
     * @param Note[] $notes
     * @return string[]
     */
    private function getPostIds(array $notes): array
    {
        $ids = [];
        $seen = [];

        foreach ($notes as $note) {
            $id = $this->getPostNoteId($note);

            if ($id === null || isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * @param string[] $ids
     * @param Note[] $notes
     * @param string[] $availableReactions
     * @return array<string, list<string>>
     */
    private function prepareMyReactions(array $ids, array $notes, array $availableReactions): array
    {
        $userId = $this->getCurrentUserId();

        if ($userId === '') {
            $this->setEmptyMyReactions($notes);

            return [];
        }

        /** @var array<string, true> $availableReactionSet */
        $availableReactionSet = [];

        foreach ($availableReactions as $type) {
            $availableReactionSet['k:' . $type] = true;
        }

        /** @var array<string, list<string>> $reactionsByNoteKey */
        $reactionsByNoteKey = [];

        $repository = $this->entityManager->getRDBRepositoryByClass(UserReaction::class);

        foreach (array_chunk($ids, self::ID_CHUNK_SIZE) as $idChunk) {
            $myUserReactionCollection = $repository
                ->where([
                    'userId' => $userId,
                    'parentType' => Note::ENTITY_TYPE,
                    'parentId' => $idChunk,
                    'type' => $availableReactions,
                ])
                ->find();

            foreach ($myUserReactionCollection as $reaction) {
                $parentId = $this->extractReactionParentId($reaction);

                if ($parentId === null) {
                    continue;
                }

                $reactionType = $this->extractReactionType($reaction);

                if ($reactionType === null || !isset($availableReactionSet['k:' . $reactionType])) {
                    continue;
                }

                $reactionsByNoteKey['k:' . $parentId][] = $reactionType;
            }
        }

        foreach ($notes as $note) {
            $noteId = $this->getPostNoteId($note);

            if ($noteId === null) {
                continue;
            }

            $note->set(self::FIELD_MY_REACTIONS, $reactionsByNoteKey['k:' . $noteId] ?? []);
        }

        return $reactionsByNoteKey;
    }

    /**
     * @param string[] $ids
     * @param Note[] $notes
     * @param string[] $availableReactions
     * @param ?array<string, list<string>> $myReactionsByNoteKey
     */
    private function prepareReactionCounts(
        array $ids,
        array $notes,
        array $availableReactions,
        ?array $myReactionsByNoteKey = null,
    ): void {
        $currentUserId = $this->getCurrentUserId();

        if ($this->isSelfOnlyReactionScope()) {
            if ($currentUserId === '') {
                $this->setEmptyReactionCounts($notes);

                return;
            }

            if ($myReactionsByNoteKey !== null) {
                $this->applySelfOnlyReactionCountsFromMyReactions($notes, $myReactionsByNoteKey);

                return;
            }

            /** @var array<string, array<string, int>> $countsByNoteKey */
            $countsByNoteKey = [];

            foreach (array_chunk($ids, self::ID_CHUNK_SIZE) as $idChunk) {
                $this->accumulateAggregatedCounts(
                    $countsByNoteKey,
                    $this->executeAggregatedReactionCountsQuery($idChunk, $availableReactions, $currentUserId),
                    $availableReactions,
                );
            }

            $this->applyReactionCounts($notes, $countsByNoteKey);

            return;
        }

        // Retain the 3-step ACL-filtered hybrid strategy even for high-privilege roles:
        // User's Mandatory access control filter always enforces type != system (plus soft-delete,
        // isActive, portal, super-admin, team, and any extension filters). Keeping DISTINCT userId
        // + chunked User ACL filtering + chunked GROUP BY avoids full-table userId IN (SELECT ...)
        // scans on zero/sparse reaction pages and preserves fail-closed own-reaction consistency.
        $distinctUserRows = $this->fetchDistinctReactorUserRows($ids, $availableReactions);

        if ($distinctUserRows === []) {
            $this->setEmptyReactionCounts($notes);

            return;
        }

        $hasCurrentUser = false;

        /** @var array<string, true> $otherUserIdSet */
        $otherUserIdSet = [];
        /** @var list<string> $otherUserIds */
        $otherUserIds = [];

        foreach ($distinctUserRows as $row) {
            $reactorId = $row['userId'] ?? null;

            if (!is_string($reactorId) || $reactorId === '') {
                continue;
            }

            if ($currentUserId !== '' && $reactorId === $currentUserId) {
                $hasCurrentUser = true;

                continue;
            }

            if (isset($otherUserIdSet[$reactorId])) {
                continue;
            }

            $otherUserIdSet[$reactorId] = true;
            $otherUserIds[] = $reactorId;
        }

        /** @var array<string, true> $visibleUserIdSet */
        $visibleUserIdSet = [];
        /** @var list<string> $visibleUserIds */
        $visibleUserIds = [];

        if ($hasCurrentUser && $currentUserId !== '') {
            $visibleUserIdSet[$currentUserId] = true;
            $visibleUserIds[] = $currentUserId;
        }

        if ($otherUserIds !== []) {
            foreach ($this->resolveVisibleOtherUserIds($otherUserIds) as $visibleId) {
                if (isset($visibleUserIdSet[$visibleId])) {
                    continue;
                }

                $visibleUserIdSet[$visibleId] = true;
                $visibleUserIds[] = $visibleId;
            }
        }

        if ($visibleUserIds === []) {
            $this->setEmptyReactionCounts($notes);

            return;
        }

        /** @var array<string, array<string, int>> $countsByNoteKey */
        $countsByNoteKey = [];

        foreach (array_chunk($ids, self::ID_CHUNK_SIZE) as $idChunk) {
            foreach (array_chunk($visibleUserIds, self::USER_VISIBILITY_CHUNK_SIZE) as $visibleChunk) {
                $this->accumulateAggregatedCounts(
                    $countsByNoteKey,
                    $this->executeAggregatedReactionCountsQuery($idChunk, $availableReactions, $visibleChunk),
                    $availableReactions,
                );
            }
        }

        $this->applyReactionCounts($notes, $countsByNoteKey);
    }

    /**
     * @param string[] $ids
     * @param string[] $availableReactions
     * @return array<int, array{userId?: mixed}>
     */
    private function fetchDistinctReactorUserRows(array $ids, array $availableReactions): array
    {
        /** @var array<int, array{userId?: mixed}> $rows */
        $rows = [];

        foreach (array_chunk($ids, self::ID_CHUNK_SIZE) as $idChunk) {
            $distinctUsersQuery = SelectBuilder::create()
                ->from(UserReaction::ENTITY_TYPE)
                ->select(['userId'])
                ->distinct()
                ->where([
                    'parentType' => Note::ENTITY_TYPE,
                    'parentId' => $idChunk,
                    'type' => $availableReactions,
                ])
                ->build();

            /** @var array<int, array{userId?: mixed}> $chunkRows */
            $chunkRows = $this->entityManager
                ->getQueryExecutor()
                ->execute($distinctUsersQuery)
                ->fetchAll(PDO::FETCH_ASSOC);

            foreach ($chunkRows as $row) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param Note[] $notes
     * @param array<string, list<string>> $myReactionsByNoteKey
     */
    private function applySelfOnlyReactionCountsFromMyReactions(array $notes, array $myReactionsByNoteKey): void
    {
        foreach ($notes as $note) {
            $noteId = $this->getPostNoteId($note);

            if ($noteId === null) {
                continue;
            }

            $types = $myReactionsByNoteKey['k:' . $noteId] ?? [];

            if ($types === []) {
                $note->set(self::FIELD_REACTION_COUNTS, []);

                continue;
            }

            /** @var array<string, int> $counts */
            $counts = [];

            foreach ($types as $type) {
                $counts[$type] = ($counts[$type] ?? 0) + 1;
            }

            $note->set(self::FIELD_REACTION_COUNTS, $counts);
        }
    }

    private function extractReactionParentId(UserReaction $reaction): ?string
    {
        $rawParentId = $reaction->get('parentId');

        if (is_string($rawParentId) && $rawParentId !== '') {
            return $rawParentId;
        }

        try {
            $parent = $reaction->getParent();
        } catch (TypeError|RuntimeException|InvalidArgumentException) {
            return null;
        }

        $parentId = $parent->getId();

        return $parentId !== '' ? $parentId : null;
    }

    private function extractReactionType(UserReaction $reaction): ?string
    {
        $rawType = $reaction->get('type');

        if (is_string($rawType) && $rawType !== '') {
            return $rawType;
        }

        try {
            $type = $reaction->getType();
        } catch (TypeError|RuntimeException) {
            return null;
        }

        return $type !== '' ? $type : null;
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
     * @param string[] $ids
     * @param string[] $availableReactions
     * @param string|list<string> $userIdFilter
     * @return array<int, array{count?: mixed, parentId?: mixed, type?: mixed}>
     */
    private function executeAggregatedReactionCountsQuery(
        array $ids,
        array $availableReactions,
        string|array $userIdFilter,
    ): array {
        $query = SelectBuilder::create()
            ->from(UserReaction::ENTITY_TYPE)
            ->select([
                Selection::create(Expression::count(Expression::column(Attribute::ID)), 'count'),
                'parentId',
                'type',
            ])
            ->where([
                'parentType' => Note::ENTITY_TYPE,
                'parentId' => $ids,
                'type' => $availableReactions,
                'userId' => $userIdFilter,
            ])
            ->group('parentId')
            ->group('type')
            ->build();

        /** @var array<int, array{count?: mixed, parentId?: mixed, type?: mixed}> $rows */
        $rows = $this->entityManager
            ->getQueryExecutor()
            ->execute($query)
            ->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * @param array<string, array<string, int>> $countsByNoteId
     * @param array<int, array{count?: mixed, parentId?: mixed, type?: mixed}> $rows
     * @param string[] $availableReactions
     */
    private function accumulateAggregatedCounts(
        array &$countsByNoteId,
        array $rows,
        array $availableReactions,
    ): void {
        foreach ($rows as $row) {
            $parentId = $row['parentId'] ?? null;

            if (!is_string($parentId) || $parentId === '') {
                continue;
            }

            $reactionType = $row['type'] ?? null;

            if (!is_string($reactionType) || !in_array($reactionType, $availableReactions, true)) {
                continue;
            }

            $rawCount = $row['count'] ?? null;

            if (!is_int($rawCount) && !(is_string($rawCount) && is_numeric($rawCount))) {
                continue;
            }

            $count = (int) $rawCount;

            if ($count <= 0) {
                continue;
            }

            $noteKey = 'k:' . $parentId;
            $countsByNoteId[$noteKey][$reactionType] = ($countsByNoteId[$noteKey][$reactionType] ?? 0) + $count;
        }
    }

    /**
     * @param Note[] $notes
     * @param array<string, array<string, int>> $countsByNoteKey
     */
    private function applyReactionCounts(array $notes, array $countsByNoteKey): void
    {
        foreach ($notes as $note) {
            $noteId = $this->getPostNoteId($note);

            if ($noteId === null) {
                continue;
            }

            $note->set(self::FIELD_REACTION_COUNTS, $countsByNoteKey['k:' . $noteId] ?? []);
        }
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

    private function getPostNoteId(Note $note): ?string
    {
        if ($note->getType() !== Note::TYPE_POST || !$note->hasId()) {
            return null;
        }

        try {
            $id = $note->getId();
        } catch (RuntimeException) {
            return null;
        }

        return $id !== '' ? $id : null;
    }

    /**
     * @return string[]
     */
    private function getAvailableReactions(): array
    {
        $raw = $this->config->get('availableReactions', []);

        if (!is_array($raw)) {
            return [];
        }

        $list = [];

        foreach ($raw as $item) {
            if (is_string($item) && $item !== '') {
                $list[] = $item;
            }
        }

        return array_values(array_unique($list));
    }

    /**
     * @param Note[] $notes
     */
    private function clearAttribute(array $notes, string $attribute): void
    {
        foreach ($notes as $note) {
            $note->clear($attribute);
        }
    }

    /**
     * @param Note[] $notes
     */
    private function setEmptyMyReactions(array $notes): void
    {
        foreach ($notes as $note) {
            if ($this->getPostNoteId($note) === null) {
                continue;
            }

            $note->set(self::FIELD_MY_REACTIONS, []);
        }
    }

    /**
     * @param Note[] $notes
     */
    private function setEmptyReactionCounts(array $notes): void
    {
        foreach ($notes as $note) {
            if ($this->getPostNoteId($note) === null) {
                continue;
            }

            $note->set(self::FIELD_REACTION_COUNTS, []);
        }
    }
}
