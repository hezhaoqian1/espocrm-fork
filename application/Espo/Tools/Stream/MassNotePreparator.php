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
use Espo\ORM\Query\Part\Condition;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Query\SelectBuilder;
use RuntimeException;

/**
 * @internal
 */
class MassNotePreparator
{
    private const string FIELD_MY_REACTIONS = 'myReactions';
    private const string FIELD_REACTION_COUNTS = 'reactionCounts';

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

        if ($canReadMyReactions) {
            $this->prepareMyReactions($ids, $noteList, $availableReactions);
        }

        if ($canReadReactionCounts) {
            $this->prepareReactionCounts($ids, $noteList, $availableReactions);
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
            if ($note->getType() !== Note::TYPE_POST || !$note->hasId()) {
                continue;
            }

            try {
                $id = $note->getId();
            } catch (RuntimeException) {
                continue;
            }

            if ($id === '' || isset($seen[$id])) {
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
     */
    private function prepareMyReactions(array $ids, array $notes, array $availableReactions): void
    {
        try {
            $userId = $this->user->hasId() ? $this->user->getId() : '';
        } catch (RuntimeException) {
            $userId = '';
        }

        if ($userId === '') {
            $this->setEmptyMyReactions($notes);

            return;
        }

        $myUserReactionCollection = $this->entityManager
            ->getRDBRepositoryByClass(UserReaction::class)
            ->where([
                'userId' => $userId,
                'parentType' => Note::ENTITY_TYPE,
                'parentId' => $ids,
                'type' => $availableReactions,
            ])
            ->find();

        /** @var UserReaction[] $myUserReactions */
        $myUserReactions = iterator_to_array($myUserReactionCollection);

        foreach ($notes as $note) {
            if ($note->getType() !== Note::TYPE_POST || !$note->hasId()) {
                continue;
            }

            try {
                $noteId = $note->getId();
            } catch (RuntimeException) {
                continue;
            }

            $noteMyReactions = [];

            foreach ($myUserReactions as $reaction) {
                if ($reaction->getParent()->getId() !== $noteId) {
                    continue;
                }

                $reactionType = $reaction->getType();

                if (!in_array($reactionType, $availableReactions, true)) {
                    continue;
                }

                $noteMyReactions[] = $reactionType;
            }

            $note->set(self::FIELD_MY_REACTIONS, $noteMyReactions);
        }
    }

    /**
     * @param string[] $ids
     * @param Note[] $notes
     * @param string[] $availableReactions
     */
    private function prepareReactionCounts(array $ids, array $notes, array $availableReactions): void
    {
        try {
            if (!$this->acl->checkScope(User::ENTITY_TYPE, Table::ACTION_READ)) {
                $this->setEmptyReactionCounts($notes);

                return;
            }

            $visibleUsersSubQuery = $this->selectBuilderFactory
                ->create()
                ->from(User::ENTITY_TYPE)
                ->forUser($this->user)
                ->withAccessControlFilter()
                ->buildQueryBuilder()
                ->select([Attribute::ID])
                ->build();
        } catch (Forbidden|BadRequest|NotAvailable|NotImplemented|RuntimeException) {
            $this->setEmptyReactionCounts($notes);

            return;
        }

        $query = SelectBuilder::create()
            ->from(UserReaction::ENTITY_TYPE)
            ->select([
                Selection::create(Expression::count(Expression::column('id')), 'count'),
                'parentId',
                'type',
            ])
            ->where([
                'parentType' => Note::ENTITY_TYPE,
                'parentId' => $ids,
                'type' => $availableReactions,
            ])
            ->where(
                Condition::in(
                    Expression::column('userId'),
                    $visibleUsersSubQuery
                )
            )
            ->group('parentId')
            ->group('type')
            ->build();

        /** @var array<int, array{count: int|numeric-string, type: string, parentId: string}> $rows */
        $rows = $this->entityManager
            ->getQueryExecutor()
            ->execute($query)
            ->fetchAll();

        foreach ($notes as $note) {
            if ($note->getType() !== Note::TYPE_POST || !$note->hasId()) {
                continue;
            }

            try {
                $noteId = $note->getId();
            } catch (RuntimeException) {
                continue;
            }

            $counts = [];

            foreach ($rows as $row) {
                if (
                    $row['parentId'] !== $noteId ||
                    !in_array($row['type'], $availableReactions, true)
                ) {
                    continue;
                }

                $counts[$row['type']] = (int) $row['count'];
            }

            $note->set(self::FIELD_REACTION_COUNTS, $counts);
        }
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
            if ($note->getType() !== Note::TYPE_POST || !$note->hasId()) {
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
            if ($note->getType() !== Note::TYPE_POST || !$note->hasId()) {
                continue;
            }

            $note->set(self::FIELD_REACTION_COUNTS, []);
        }
    }
}
