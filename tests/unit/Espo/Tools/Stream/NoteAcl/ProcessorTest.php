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
 ************************************************************************/

namespace tests\unit\Espo\Tools\Stream\NoteAcl;

use Espo\Core\AclManager;
use Espo\Core\Field\DateTime;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Stream\NoteAcl\Processor;
use PHPUnit\Framework\TestCase;

class ProcessorTest extends TestCase
{
    public function testProcessUpdatesNoteUsersOnCollaboratorsChangeWithoutSthCursor(): void
    {
        $entity = $this->createCaseEntityStub(
            assignedUserId: 'u-owner',
            assignedChanged: false,
            collaboratorIds: ['u-collab-2'],
            collaboratorsChanged: true,
        );

        $note = $this->createNoteMock();
        $note->expects($this->once())->method('setUsersIds')->with(['u-owner', 'u-collab-2']);

        [$processor, $entityManager] = $this->createProcessorWithSingleNote($note);
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($note, ['forceProcessNotifications' => false]);

        $processor->process($entity);
    }

    public function testProcessPreservesCollaboratorsWhenAssignedUserChanges(): void
    {
        $entity = $this->createCaseEntityStub(
            assignedUserId: 'u-new-owner',
            assignedChanged: true,
            collaboratorIds: ['u-collab-1', 'u-new-owner'],
            collaboratorsChanged: false,
        );

        $note = $this->createNoteMock();
        $note->expects($this->once())->method('setUsersIds')->with(['u-new-owner', 'u-collab-1']);

        [$processor, $entityManager] = $this->createProcessorWithSingleNote($note);
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($note, ['forceProcessNotifications' => false]);

        $processor->process($entity);
    }

    /**
     * @param string[] $collaboratorIds
     */
    private function createCaseEntityStub(
        string $assignedUserId,
        bool $assignedChanged,
        array $collaboratorIds,
        bool $collaboratorsChanged,
    ): CoreEntity {
        $entity = new CoreEntity(
            'Case',
            [
                'attributes' => [
                    'id' => ['type' => \Espo\ORM\Entity::ID],
                    'assignedUserId' => ['type' => \Espo\ORM\Entity::FOREIGN_ID],
                    'collaboratorsIds' => [
                        'type' => \Espo\ORM\Entity::JSON_ARRAY,
                        'notStorable' => true,
                        'isLinkMultipleIdList' => true,
                    ],
                    'collaboratorsNames' => ['type' => \Espo\ORM\Entity::JSON_OBJECT, 'notStorable' => true],
                ],
                'fields' => [
                    'assignedUser' => ['type' => FieldType::LINK],
                    'collaborators' => ['type' => FieldType::LINK_MULTIPLE],
                ],
                'relations' => [
                    'assignedUser' => ['type' => \Espo\ORM\Entity::BELONGS_TO, 'entity' => 'User'],
                    'collaborators' => ['type' => \Espo\ORM\Entity::MANY_MANY, 'entity' => 'User'],
                ],
            ],
            $this->createMock(EntityManager::class),
        );

        $initialAssigned = $assignedChanged ? 'u-old-owner' : $assignedUserId;
        $initialCollaborators = $collaboratorsChanged ? ['u-collab-1', 'u-collab-2'] : $collaboratorIds;

        $entity->setMultiple([
            'id' => 'case-1',
            'assignedUserId' => $initialAssigned,
            'collaboratorsIds' => $initialCollaborators,
        ]);
        $entity->setAsFetched();

        if ($assignedChanged) {
            $entity->set('assignedUserId', $assignedUserId);
        }

        if ($collaboratorsChanged) {
            $entity->set('collaboratorsIds', $collaboratorIds);
        }

        return $entity;
    }

    private function createNoteMock(): Note&\PHPUnit\Framework\MockObject\MockObject
    {
        $note = $this->createMock(Note::class);
        $note->method('getCreatedAt')->willReturn(DateTime::createNow());

        return $note;
    }

    /**
     * @return array{Processor, EntityManager&\PHPUnit\Framework\MockObject\MockObject}
     */
    private function createProcessorWithSingleNote(Note $note): array
    {
        $fieldDefs = $this->createMock(FieldDefs::class);
        $fieldDefs->method('getType')->willReturn(FieldType::LINK);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('hasField')->with('assignedUser')->willReturn(true);
        $entityDefs->method('getField')->with('assignedUser')->willReturn($fieldDefs);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Case')->willReturn($entityDefs);

        $capturedSelect = [];
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('where')->willReturnSelf();
        $selectBuilder->method('select')->willReturnCallback(
            function (array $cols) use ($selectBuilder, &$capturedSelect): RDBSelectBuilder {
                $capturedSelect = $cols;

                return $selectBuilder;
            }
        );
        $selectBuilder->method('order')->willReturnSelf();
        $selectBuilder->method('limit')->willReturnSelf();
        $selectBuilder->method('find')->willReturnCallback(
            function () use ($note, &$capturedSelect): EntityCollection {
                $this->assertContains('type', $capturedSelect);
                $this->assertContains('createdById', $capturedSelect);
                $this->assertContains('isPinned', $capturedSelect);

                return new EntityCollection([$note], Note::ENTITY_TYPE);
            }
        );

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->expects($this->never())->method('sth');
        $noteRepo->method('where')->willReturn($selectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('getRDBRepository')->with(Note::ENTITY_TYPE)->willReturn($noteRepo);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            fn (string $key, mixed $default = null): mixed => $default
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getReadOwnerUserField')->with('Case')->willReturn('assignedUser');

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            fn (string $key): mixed => $key === 'scopes.Case.collaborators' ? true : null
        );

        $processor = new Processor($entityManager, $config, $aclManager, $metadata);

        return [$processor, $entityManager];
    }
}
