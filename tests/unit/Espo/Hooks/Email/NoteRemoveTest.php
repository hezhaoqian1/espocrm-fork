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

namespace tests\unit\Espo\Hooks\Email;

use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Hooks\Email\NoteRemove;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use PHPUnit\Framework\TestCase;

class NoteRemoveTest extends TestCase
{
    public function testAfterRemoveDeletesAllNotesBeyondFiveAcrossMultipleBatches(): void
    {
        $totalNotes = 106;
        $notesById = [];

        for ($i = 1; $i <= $totalNotes; $i++) {
            $id = sprintf('note-%04d', $i);
            $note = $this->createMock(Note::class);
            $note->method('getId')->willReturn($id);
            $notesById[$id] = $note;
        }

        $removedIds = [];
        $currentWhere = [];
        $currentLimit = null;

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('order')->willReturnSelf();
        $selectBuilder->method('limit')->willReturnCallback(
            function (int $offset, int $maxSize) use ($selectBuilder, &$currentLimit): RDBSelectBuilder {
                $currentLimit = $maxSize;

                return $selectBuilder;
            }
        );
        $selectBuilder->method('find')->willReturnCallback(
            function () use (&$notesById, &$currentWhere, &$currentLimit): EntityCollection {
                $afterId = $currentWhere[Attribute::ID . '>'] ?? null;
                $matched = [];

                foreach ($notesById as $id => $note) {
                    if (is_string($afterId) && strcmp($id, $afterId) <= 0) {
                        continue;
                    }

                    $matched[] = $note;

                    if ($currentLimit !== null && count($matched) >= $currentLimit) {
                        break;
                    }
                }

                return new EntityCollection($matched, Note::ENTITY_TYPE);
            }
        );

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')->willReturnCallback(
            function (array $where) use ($selectBuilder, &$currentWhere): RDBSelectBuilder {
                $currentWhere = $where;

                return $selectBuilder;
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($repo);
        $entityManager->method('removeEntity')->willReturnCallback(
            function (Entity $note) use (&$notesById, &$removedIds): void {
                $removedIds[] = $note->getId();
                unset($notesById[$note->getId()]);
            }
        );

        $email = new Email(Email::ENTITY_TYPE, ['attributes' => ['id' => ['type' => Entity::ID]]], $entityManager);
        $email->set('id', 'email-1');

        $hook = new NoteRemove($entityManager);
        $hook->afterRemove($email, RemoveOptions::fromAssoc([]));

        $this->assertCount($totalNotes, $removedIds, 'All associated email notes must be removed with zero orphans.');
        $this->assertSame([], $notesById);
    }

    public function testAfterRemoveTerminatesWhenRowsAreNotRemoved(): void
    {
        $batch = [];

        for ($i = 1; $i <= 100; $i++) {
            $note = $this->createMock(Note::class);
            $note->method('getId')->willReturn(sprintf('stuck-%04d', $i));
            $batch[] = $note;
        }

        $findCalls = 0;

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('order')->willReturnSelf();
        $selectBuilder->method('limit')->willReturnSelf();
        $selectBuilder->method('find')->willReturnCallback(
            function () use (&$findCalls, $batch): EntityCollection {
                $findCalls++;

                if ($findCalls > 5) {
                    $this->fail('Infinite loop detected in NoteRemove::afterRemove().');
                }

                return new EntityCollection($batch, Note::ENTITY_TYPE);
            }
        );

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')->willReturn($selectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($repo);

        $email = new Email(Email::ENTITY_TYPE, ['attributes' => ['id' => ['type' => Entity::ID]]], $entityManager);
        $email->set('id', 'email-stuck');

        $hook = new NoteRemove($entityManager);
        $hook->afterRemove($email, RemoveOptions::fromAssoc([]));

        $this->assertLessThanOrEqual(2, $findCalls, 'Must stop when cursor makes no forward progress.');
    }
}
