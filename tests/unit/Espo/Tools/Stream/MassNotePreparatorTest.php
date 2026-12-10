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

namespace tests\unit\Espo\Tools\Stream;

use Espo\Core\Field\LinkParent;
use Espo\Core\Utils\Config;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Entities\UserReaction;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Stream\MassNotePreparator;
use Generator;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class MassNotePreparatorTest extends TestCase
{
    private EntityManager&MockObject $entityManager;
    private User&MockObject $user;
    private Config&MockObject $config;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->user = $this->createMock(User::class);
        $this->user->method('getId')->willReturn('user-1');

        $this->config = $this->createMock(Config::class);
        $this->config->method('get')
            ->with('availableReactions', [])
            ->willReturn(['Like']);
    }

    public function testNoPostNotesSkipsReactionQueriesAndSetsEmptyReactionArrays(): void
    {
        $updateNote = $this->createNote('n-1', Note::TYPE_UPDATE);
        $statusNote = $this->createNote('n-2', Note::TYPE_STATUS);

        $this->entityManager
            ->expects($this->never())
            ->method('getRDBRepositoryByClass');

        $this->entityManager
            ->expects($this->never())
            ->method('getQueryExecutor');

        $preparator = new MassNotePreparator($this->entityManager, $this->user, $this->config);
        $preparator->prepare([$updateNote, $statusNote]);

        $this->assertSame([], $updateNote->get('myReactions'));
        $this->assertEquals((object) [], $updateNote->get('reactionCounts'));
        $this->assertSame([], $statusNote->get('myReactions'));
        $this->assertEquals((object) [], $statusNote->get('reactionCounts'));
    }

    public function testEmptyCollectionSkipsReactionQueries(): void
    {
        $this->entityManager
            ->expects($this->never())
            ->method('getRDBRepositoryByClass');

        $this->entityManager
            ->expects($this->never())
            ->method('getQueryExecutor');

        $preparator = new MassNotePreparator($this->entityManager, $this->user, $this->config);
        $preparator->prepare([]);
    }

    public function testSinglePassGeneratorWithNoPostNotesDoesNotThrowAndInitializesEmptyReactions(): void
    {
        $updateNote = $this->createNote('n-1', Note::TYPE_UPDATE);
        $statusNote = $this->createNote('n-2', Note::TYPE_STATUS);

        $generator = (static function () use ($updateNote, $statusNote): Generator {
            yield $updateNote;
            yield $statusNote;
        })();

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $preparator = new MassNotePreparator($this->entityManager, $this->user, $this->config);
        $preparator->prepare($generator);

        $this->assertSame([], $updateNote->get('myReactions'));
        $this->assertEquals((object) [], $updateNote->get('reactionCounts'));
        $this->assertSame([], $statusNote->get('myReactions'));
        $this->assertEquals((object) [], $statusNote->get('reactionCounts'));
    }

    public function testSinglePassGeneratorWithPostNotesPopulatesMyReactionsAndCastsCountsWithFetchAssoc(): void
    {
        $postWithReactions = $this->createNote('post-1', Note::TYPE_POST);
        $postWithoutReactions = $this->createNote('post-2', Note::TYPE_POST);
        $updateNote = $this->createNote('upd-1', Note::TYPE_UPDATE);

        $generator = (static function () use ($postWithReactions, $postWithoutReactions, $updateNote): Generator {
            yield $postWithReactions;
            yield $postWithoutReactions;
            yield $updateNote;
        })();

        $reaction1 = $this->createUserReaction('post-1', 'Like');
        $reaction2 = $this->createUserReaction('post-1', 'Heart');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder
            ->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$reaction1, $reaction2]));

        $repository = $this->createMock(RDBRepository::class);
        $repository
            ->expects($this->once())
            ->method('where')
            ->with([
                'userId' => 'user-1',
                'parentType' => Note::ENTITY_TYPE,
                'parentId' => ['post-1', 'post-2'],
            ])
            ->willReturn($selectBuilder);

        $this->entityManager
            ->expects($this->once())
            ->method('getRDBRepositoryByClass')
            ->with(UserReaction::class)
            ->willReturn($repository);

        $stmt = $this->createMock(PDOStatement::class);
        $stmt
            ->expects($this->once())
            ->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn([
                ['parentId' => 'post-1', 'type' => 'Like', 'count' => '3'],
                ['parentId' => 'post-1', 'type' => 'Heart', 'count' => '1'],
            ]);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($stmt);

        $this->entityManager
            ->expects($this->once())
            ->method('getQueryExecutor')
            ->willReturn($queryExecutor);

        $preparator = new MassNotePreparator($this->entityManager, $this->user, $this->config);
        $preparator->prepare($generator);

        $this->assertSame(['Like', 'Heart'], $postWithReactions->get('myReactions'));
        $this->assertSame(3, $postWithReactions->get('reactionCounts')->Like);
        $this->assertSame(1, $postWithReactions->get('reactionCounts')->Heart);

        $this->assertSame([], $postWithoutReactions->get('myReactions'));
        $this->assertEquals((object) [], $postWithoutReactions->get('reactionCounts'));

        $this->assertSame([], $updateNote->get('myReactions'));
        $this->assertEquals((object) [], $updateNote->get('reactionCounts'));
    }

    public function testDeduplicatesPostIdsPreservesNumericStringIdsAndChunksOver1000(): void
    {
        $notes = [];
        $notes[] = $this->createNote('00123', Note::TYPE_POST);
        $notes[] = $this->createNote('45678', Note::TYPE_POST);

        for ($i = 3; $i <= 1005; $i++) {
            $notes[] = $this->createNote('post-' . $i, Note::TYPE_POST);
        }

        // Duplicate post IDs (including numeric string) and a non-Post note.
        $duplicateNumeric = $this->createNote('45678', Note::TYPE_POST);
        $duplicateLast = $this->createNote('post-1005', Note::TYPE_POST);
        $updateNote = $this->createNote('upd-1', Note::TYPE_UPDATE);
        $notes[] = $duplicateNumeric;
        $notes[] = $duplicateLast;
        $notes[] = $updateNote;

        /** @var array<int, list<mixed>> $myReactionChunks */
        $myReactionChunks = [];
        $myReactionCallIndex = 0;

        $repository = $this->createMock(RDBRepository::class);
        $repository
            ->expects($this->exactly(2))
            ->method('where')
            ->willReturnCallback(
                function (array $where) use (&$myReactionChunks, &$myReactionCallIndex): RDBSelectBuilder {
                    $this->assertSame('user-1', $where['userId']);
                    $this->assertSame(Note::ENTITY_TYPE, $where['parentType']);
                    $this->assertIsArray($where['parentId']);

                    $myReactionChunks[] = $where['parentId'];

                    $collection = $myReactionCallIndex === 0
                        ? new EntityCollection([$this->createUserReaction('45678', 'Like')])
                        : new EntityCollection([$this->createUserReaction('post-1005', 'Heart')]);
                    $myReactionCallIndex++;

                    $builder = $this->createMock(RDBSelectBuilder::class);
                    $builder->expects($this->once())->method('find')->willReturn($collection);

                    return $builder;
                },
            );

        $this->entityManager
            ->expects($this->once())
            ->method('getRDBRepositoryByClass')
            ->with(UserReaction::class)
            ->willReturn($repository);

        /** @var array<int, list<mixed>> $countChunks */
        $countChunks = [];
        $countCallIndex = 0;

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(
                function (Select $query) use (&$countChunks, &$countCallIndex): PDOStatement {
                    $whereClause = $query->getRaw()['whereClause'] ?? [];
                    $this->assertIsArray($whereClause);
                    $this->assertSame(Note::ENTITY_TYPE, $whereClause['parentType'] ?? null);
                    $this->assertIsArray($whereClause['parentId'] ?? null);

                    $countChunks[] = $whereClause['parentId'];

                    $rows = $countCallIndex === 0
                        ? [['parentId' => '45678', 'type' => 'Like', 'count' => '7']]
                        : [['parentId' => 'post-1005', 'type' => 'Heart', 'count' => '2']];
                    $countCallIndex++;

                    $stmt = $this->createMock(PDOStatement::class);
                    $stmt->expects($this->once())->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn($rows);

                    return $stmt;
                },
            );

        $this->entityManager
            ->expects($this->once())
            ->method('getQueryExecutor')
            ->willReturn($queryExecutor);

        $preparator = new MassNotePreparator($this->entityManager, $this->user, $this->config);
        $preparator->prepare($notes);

        // 1005 unique IDs deduplicated from 1007 posts -> chunks [1000, 5].
        $this->assertCount(2, $myReactionChunks);
        $this->assertCount(1000, $myReactionChunks[0]);
        $this->assertCount(5, $myReactionChunks[1]);
        $this->assertSame('00123', $myReactionChunks[0][0]);
        $this->assertSame('45678', $myReactionChunks[0][1]);

        $this->assertCount(2, $countChunks);
        $this->assertCount(1000, $countChunks[0]);
        $this->assertCount(5, $countChunks[1]);
        $this->assertSame('00123', $countChunks[0][0]);
        $this->assertSame('45678', $countChunks[0][1]);

        // Chunk 1 & Chunk 2 reactions populated cleanly including duplicates and int counts.
        $this->assertSame(['Like'], $notes[1]->get('myReactions'));
        $this->assertSame(7, $notes[1]->get('reactionCounts')->Like);
        $this->assertSame(['Like'], $duplicateNumeric->get('myReactions'));
        $this->assertSame(7, $duplicateNumeric->get('reactionCounts')->Like);

        $this->assertSame(['Heart'], $notes[1004]->get('myReactions'));
        $this->assertSame(2, $notes[1004]->get('reactionCounts')->Heart);
        $this->assertSame(['Heart'], $duplicateLast->get('myReactions'));
        $this->assertSame(2, $duplicateLast->get('reactionCounts')->Heart);

        $this->assertSame([], $updateNote->get('myReactions'));
        $this->assertEquals((object) [], $updateNote->get('reactionCounts'));
    }

    private function createUserReaction(string $parentId, string $type): UserReaction
    {
        $reaction = $this->createMock(UserReaction::class);
        $reaction->method('getType')->willReturn($type);
        $reaction->method('getParent')->willReturn(LinkParent::create(Note::ENTITY_TYPE, $parentId));

        return $reaction;
    }

    private function createNote(string $id, string $type): Note
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => 'id'],
                'type' => ['type' => 'varchar'],
                'myReactions' => ['type' => 'jsonArray', 'notStorable' => true],
                'reactionCounts' => ['type' => 'jsonObject', 'notStorable' => true],
            ],
        ];

        $note = new Note(Note::ENTITY_TYPE, $defs, $this->entityManager);
        $note->set([
            'id' => $id,
            'type' => $type,
        ]);

        return $note;
    }
}
