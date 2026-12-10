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

use Espo\Core\Utils\Config;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\Tools\Stream\MassNotePreparator;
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
