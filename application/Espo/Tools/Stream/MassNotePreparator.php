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

use Espo\Core\Utils\Config;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Entities\UserReaction;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Query\SelectBuilder;
use PDO;

/**
 * @internal
 */
class MassNotePreparator
{
    private const int BATCH_SIZE = 1000;

    public function __construct(
        private EntityManager $entityManager,
        private User $user,
        private Config $config,
    ) {}

    /**
     * @param iterable<Note> $notes
     */
    public function prepare(iterable $notes): void
    {
        if ($this->noAvailableReactions()) {
            return;
        }

        $noteList = is_array($notes)
            ? $notes
            : iterator_to_array($notes, false);

        $ids = $this->getPostIds($noteList);

        if ($ids === []) {
            foreach ($noteList as $note) {
                $note->set('myReactions', []);
                $note->set('reactionCounts', []);
            }

            return;
        }

        $this->prepareMyReactions($ids, $noteList);
        $this->prepareReactionCounts($ids, $noteList);
    }

    /**
     * @param Note[] $notes
     * @return string[]
     */
    private function getPostIds(array $notes): array
    {
        /** @var array<string, string> $idMap */
        $idMap = [];

        foreach ($notes as $note) {
            if ($note->getType() !== Note::TYPE_POST) {
                continue;
            }

            $id = $note->getId();
            $idMap[$id] = $id;
        }

        return array_values($idMap);
    }

    /**
     * @param string[] $ids
     * @param Note[] $notes
     */
    private function prepareMyReactions(array $ids, array $notes): void
    {
        /** @var array<string, string[]> $myReactionsByNoteId */
        $myReactionsByNoteId = [];

        $repository = $this->entityManager->getRDBRepositoryByClass(UserReaction::class);
        $userId = $this->user->getId();

        foreach (array_chunk($ids, self::BATCH_SIZE) as $chunk) {
            $myUserReactionCollection = $repository
                ->where([
                    'userId' => $userId,
                    'parentType' => Note::ENTITY_TYPE,
                    'parentId' => $chunk,
                ])
                ->find();

            foreach ($myUserReactionCollection as $reaction) {
                $myReactionsByNoteId[$reaction->getParent()->getId()][] = $reaction->getType();
            }
        }

        foreach ($notes as $note) {
            $note->set('myReactions', $myReactionsByNoteId[$note->getId()] ?? []);
        }
    }

    /**
     * @param string[] $ids
     * @param Note[] $notes
     */
    private function prepareReactionCounts(array $ids, array $notes): void
    {
        /** @var array<string, array<string, int>> $countsByNoteId */
        $countsByNoteId = [];

        $queryExecutor = $this->entityManager->getQueryExecutor();

        foreach (array_chunk($ids, self::BATCH_SIZE) as $chunk) {
            $query = SelectBuilder::create()
                ->from(UserReaction::ENTITY_TYPE)
                ->select([
                    Selection::create(Expression::count(Expression::column('id')), 'count'),
                    'parentId',
                    'type',
                ])
                ->where([
                    'parentType' => Note::ENTITY_TYPE,
                    'parentId' => $chunk,
                ])
                ->group('parentId')
                ->group('type')
                ->build();

            /** @var array<int, array{count: int|string, type: string, parentId: string|int}> $rows */
            $rows = $queryExecutor
                ->execute($query)
                ->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rows as $row) {
                $parentId = (string) $row['parentId'];
                $countsByNoteId[$parentId][$row['type']] = (int) $row['count'];
            }
        }

        foreach ($notes as $note) {
            $note->set('reactionCounts', $countsByNoteId[$note->getId()] ?? []);
        }
    }

    private function noAvailableReactions(): bool
    {
        return $this->config->get('availableReactions', []) === [];
    }
}
