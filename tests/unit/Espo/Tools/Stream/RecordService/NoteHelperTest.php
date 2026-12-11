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

namespace tests\unit\Espo\Tools\Stream\RecordService;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\FieldUtil;
use Espo\Entities\Note;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\Tools\Stream\RecordService\NoteHelper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class NoteHelperTest extends TestCase
{
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var FieldUtil&MockObject */
    private FieldUtil $fieldUtil;
    /** @var Defs&MockObject */
    private Defs $defs;
    private NoteHelper $helper;

    /** @var array<string, EntityDefs> */
    private array $defsMap = [];

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->fieldUtil = $this->createMock(FieldUtil::class);
        $this->defs = $this->createMock(Defs::class);

        $this->setDefs([
            'Account' => [
                'relations' => [
                    'teams' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Team',
                    ],
                    'assignedUsers' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'User',
                    ],
                    'computedItems' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'ComputedItem',
                    ],
                    'sqlItems' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'SqlItem',
                    ],
                    'namelessItems' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'NamelessItem',
                    ],
                    'virtualItems' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'VirtualItem',
                    ],
                ],
            ],
            'Case' => [
                'relations' => [
                    'teams' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Team',
                    ],
                ],
            ],
            'Team' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                ],
            ],
            'User' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                ],
            ],
            'ComputedItem' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => [
                        'type' => AttributeType::VARCHAR,
                        'notStorable' => true,
                    ],
                ],
            ],
            'SqlItem' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => [
                        'type' => AttributeType::VARCHAR,
                        'notStorable' => true,
                        'select' => 'CONCAT(first_name, last_name)',
                    ],
                ],
            ],
            'NamelessItem' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                ],
            ],
            'VirtualItem' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                ],
            ],
        ]);

        $this->entityManager->method('getDefs')->willReturn($this->defs);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $this->helper = new NoteHelper($this->entityManager, $this->fieldUtil);
        $this->helper->setAcl($acl);
    }

    /**
     * @param array<string, array<string, mixed>> $rawMap
     */
    private function setDefs(array $rawMap): void
    {
        $this->defsMap = [];

        foreach ($rawMap as $entityType => $raw) {
            $this->defsMap[$entityType] = EntityDefs::fromRaw($raw, $entityType);
        }

        $this->defs->method('hasEntity')->willReturnCallback(
            fn (string $entityType): bool => isset($this->defsMap[$entityType])
        );
        $this->defs->method('getEntity')->willReturnCallback(
            fn (string $entityType): EntityDefs => $this->defsMap[$entityType]
        );
    }

    private function createNote(
        string $id,
        string $type,
        ?string $parentType,
        ?string $parentId,
        ?stdClass $data = null,
    ): Note {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'type' => ['type' => AttributeType::VARCHAR],
                'parentType' => ['type' => AttributeType::FOREIGN_TYPE],
                'parentId' => ['type' => AttributeType::FOREIGN_ID],
                'data' => ['type' => AttributeType::JSON_OBJECT],
            ],
        ];

        $note = new Note(Note::ENTITY_TYPE, $defs, $this->entityManager);
        $note->setMultiple([
            'id' => $id,
            'type' => $type,
            'parentType' => $parentType,
            'parentId' => $parentId,
            'data' => $data,
        ]);
        $note->setAsNotNew();
        $note->setAsFetched();

        return $note;
    }

    private function createForeignEntity(string $entityType, string $id, ?string $name): CoreEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
        ];

        $entity = new CoreEntity($entityType, $defs);
        $entity->set('id', $id);
        $entity->set('name', $name);

        return $entity;
    }

    public function testPrepareCollectionBatchesLinkMultipleWasNamesOneQueryPerForeignType(): void
    {
        $n1 = $this->createNote('n1', Note::TYPE_UPDATE, 'Account', 'acc1', (object) [
            'fields' => ['teams', 'status'],
            'attributes' => (object) [
                'was' => (object) [
                    'teamsIds' => ['t1', 't2', 'missingTeam'],
                    'status' => 'New',
                ],
            ],
        ]);
        $n2 = $this->createNote('n2', Note::TYPE_UPDATE, 'Case', 'case1', (object) [
            'fields' => ['teams'],
            'attributes' => (object) [
                'was' => (object) [
                    'teamsIds' => ['t2', 't3'],
                ],
            ],
        ]);
        $n3 = $this->createNote('n3', Note::TYPE_UPDATE, 'Account', 'acc2', (object) [
            'fields' => ['assignedUsers'],
            'attributes' => (object) [
                'was' => (object) [
                    'assignedUsersIds' => ['u1'],
                ],
            ],
        ]);
        $postNote = $this->createNote('n4', Note::TYPE_POST, 'Account', 'acc1', (object) [
            'fields' => ['teams'],
            'attributes' => (object) [
                'was' => (object) ['teamsIds' => ['t99']],
            ],
        ]);

        $this->fieldUtil
            ->method('getFieldType')
            ->willReturnMap([
                ['Account', 'teams', FieldType::LINK_MULTIPLE],
                ['Account', 'status', FieldType::ENUM],
                ['Account', 'assignedUsers', FieldType::LINK_MULTIPLE],
                ['Case', 'teams', FieldType::LINK_MULTIPLE],
            ]);

        $teamBuilder = $this->createMock(RDBSelectBuilder::class);
        $teamBuilder
            ->expects($this->once())
            ->method('where')
            ->with($this->callback(function (array $where): bool {
                $ids = $where['id'] ?? [];
                sort($ids);

                return $ids === ['missingTeam', 't1', 't2', 't3'];
            }))
            ->willReturnSelf();
        $teamBuilder->method('sth')->willReturnSelf();
        $teamBuilder->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('Team', 't1', 'Sales'),
            $this->createForeignEntity('Team', 't2', 'Support'),
            $this->createForeignEntity('Team', 't3', null),
        ]));

        $teamRepo = $this->createMock(RDBRepository::class);
        $teamRepo
            ->expects($this->once())
            ->method('select')
            ->with(['id', 'name'])
            ->willReturn($teamBuilder);

        $userBuilder = $this->createMock(RDBSelectBuilder::class);
        $userBuilder
            ->expects($this->once())
            ->method('where')
            ->with(['id' => ['u1']])
            ->willReturnSelf();
        $userBuilder->method('sth')->willReturnSelf();
        $userBuilder->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('User', 'u1', 'Jane Doe'),
        ]));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo
            ->expects($this->once())
            ->method('select')
            ->with(['id', 'name'])
            ->willReturn($userBuilder);

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager
            ->method('getRepository')
            ->willReturnMap([
                ['Team', $teamRepo],
                ['User', $userRepo],
            ]);

        $this->helper->prepareCollection([$n1, $n2, $n3, $postNote]);

        $was1 = $n1->getData()->attributes->was;
        $this->assertSame('Sales', $was1->teamsNames->t1);
        $this->assertSame('Support', $was1->teamsNames->t2);
        $this->assertObjectNotHasProperty('missingTeam', $was1->teamsNames);

        $was2 = $n2->getData()->attributes->was;
        $this->assertSame('Support', $was2->teamsNames->t2);
        $this->assertTrue(property_exists($was2->teamsNames, 't3'));
        $this->assertNull($was2->teamsNames->t3);

        $was3 = $n3->getData()->attributes->was;
        $this->assertSame('Jane Doe', $was3->assignedUsersNames->u1);

        $this->assertObjectNotHasProperty('teamsNames', $postNote->getData()->attributes->was);
    }

    public function testPrepareCollectionEmptyIdsSkipsQueryAndSetsEmptyNamesObject(): void
    {
        $n1 = $this->createNote('n1', Note::TYPE_UPDATE, 'Account', 'acc1', (object) [
            'fields' => ['teams'],
            'attributes' => (object) [
                'was' => (object) [
                    'teamsIds' => [],
                ],
            ],
        ]);

        $this->fieldUtil
            ->method('getFieldType')
            ->willReturnMap([
                ['Account', 'teams', FieldType::LINK_MULTIPLE],
                ['Team', 'name', FieldType::VARCHAR],
            ]);

        $this->entityManager->expects($this->never())->method('getRepository');

        $this->helper->prepareCollection([$n1]);

        $was = $n1->getData()->attributes->was;
        $this->assertEquals((object) [], $was->teamsNames);
    }

    public function testPrepareCollectionRespectsSqlSelectabilityRuleForNameAttribute(): void
    {
        $n1 = $this->createNote('n1', Note::TYPE_UPDATE, 'Account', 'acc1', (object) [
            'fields' => ['computedItems', 'sqlItems'],
            'attributes' => (object) [
                'was' => (object) [
                    'computedItemsIds' => ['ci1'],
                    'sqlItemsIds' => ['si1'],
                ],
            ],
        ]);

        $this->fieldUtil
            ->method('getFieldType')
            ->willReturnMap([
                ['Account', 'computedItems', FieldType::LINK_MULTIPLE],
                ['Account', 'sqlItems', FieldType::LINK_MULTIPLE],
            ]);

        // ComputedItem has notStorable=true without select -> must NOT call select(['id', 'name']).
        $computedBuilder = $this->createMock(RDBSelectBuilder::class);
        $computedBuilder->method('sth')->willReturnSelf();
        $computedBuilder->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('ComputedItem', 'ci1', 'Computed Name'),
        ]));

        $computedRepo = $this->createMock(RDBRepository::class);
        $computedRepo->expects($this->never())->method('select');
        $computedRepo
            ->expects($this->once())
            ->method('where')
            ->with(['id' => ['ci1']])
            ->willReturn($computedBuilder);

        // SqlItem has notStorable=true WITH select param -> MUST call select(['id', 'name']).
        $sqlBuilder = $this->createMock(RDBSelectBuilder::class);
        $sqlBuilder->expects($this->once())->method('where')->with(['id' => ['si1']])->willReturnSelf();
        $sqlBuilder->method('sth')->willReturnSelf();
        $sqlBuilder->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('SqlItem', 'si1', 'SQL Name'),
        ]));

        $sqlRepo = $this->createMock(RDBRepository::class);
        $sqlRepo
            ->expects($this->once())
            ->method('select')
            ->with(['id', 'name'])
            ->willReturn($sqlBuilder);

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager
            ->method('getRepository')
            ->willReturnMap([
                ['ComputedItem', $computedRepo],
                ['SqlItem', $sqlRepo],
            ]);

        $this->helper->prepareCollection([$n1]);

        $was = $n1->getData()->attributes->was;
        $this->assertSame('Computed Name', $was->computedItemsNames->ci1);
        $this->assertSame('SQL Name', $was->sqlItemsNames->si1);
    }

    public function testPrepareCollectionGuardsNonRdbRepositoryAndNamelessEntity(): void
    {
        $n1 = $this->createNote('n1', Note::TYPE_UPDATE, 'Account', 'acc1', (object) [
            'fields' => ['virtualItems', 'namelessItems'],
            'attributes' => (object) [
                'was' => (object) [
                    'virtualItemsIds' => ['v1'],
                    'namelessItemsIds' => ['nl1'],
                ],
            ],
        ]);

        $this->fieldUtil
            ->method('getFieldType')
            ->willReturnMap([
                ['Account', 'virtualItems', FieldType::LINK_MULTIPLE],
                ['Account', 'namelessItems', FieldType::LINK_MULTIPLE],
            ]);

        $nonRdbRepo = $this->createMock(Repository::class);

        $namelessEntity = new CoreEntity('NamelessItem', [
            'attributes' => ['id' => ['type' => AttributeType::ID]],
        ]);
        $namelessEntity->set('id', 'nl1');

        $namelessBuilder = $this->createMock(RDBSelectBuilder::class);
        $namelessBuilder->expects($this->once())->method('where')->with(['id' => ['nl1']])->willReturnSelf();
        $namelessBuilder->method('sth')->willReturnSelf();
        $namelessBuilder->method('find')->willReturn(new EntityCollection([$namelessEntity]));

        $namelessRepo = $this->createMock(RDBRepository::class);
        $namelessRepo
            ->expects($this->once())
            ->method('select')
            ->with(['id'])
            ->willReturn($namelessBuilder);

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager
            ->method('getRepository')
            ->willReturnMap([
                ['VirtualItem', $nonRdbRepo],
                ['NamelessItem', $namelessRepo],
            ]);

        $this->helper->prepareCollection([$n1]);

        $was = $n1->getData()->attributes->was;
        $this->assertEquals((object) [], $was->virtualItemsNames);
        $this->assertTrue(property_exists($was->namelessItemsNames, 'nl1'));
        $this->assertNull($was->namelessItemsNames->nl1);
    }

    public function testPrepareCollectionChunksOver1000IdsWithNumericStringKeys(): void
    {
        $ids = ['123'];

        for ($i = 1; $i <= 1004; $i++) {
            $ids[] = 'team-' . $i;
        }

        $n1 = $this->createNote('n1', Note::TYPE_UPDATE, 'Account', 'acc1', (object) [
            'fields' => ['teams'],
            'attributes' => (object) [
                'was' => (object) [
                    'teamsIds' => $ids,
                ],
            ],
        ]);

        $this->fieldUtil
            ->method('getFieldType')
            ->willReturnMap([
                ['Account', 'teams', FieldType::LINK_MULTIPLE],
                ['Team', 'name', FieldType::VARCHAR],
            ]);

        $chunkSizes = [];
        $teamBuilder = $this->createMock(RDBSelectBuilder::class);
        $teamBuilder
            ->expects($this->exactly(2))
            ->method('where')
            ->willReturnCallback(function (array $where) use (&$chunkSizes, $teamBuilder): RDBSelectBuilder {
                $chunkSizes[] = count($where['id']);

                return $teamBuilder;
            });
        $teamBuilder->method('sth')->willReturnSelf();
        $teamBuilder
            ->expects($this->exactly(2))
            ->method('find')
            ->willReturnOnConsecutiveCalls(
                new EntityCollection([
                    $this->createForeignEntity('Team', '123', 'Numeric Team'),
                ]),
                new EntityCollection([
                    $this->createForeignEntity('Team', 'team-1004', 'Last Team'),
                ]),
            );

        $teamRepo = $this->createMock(RDBRepository::class);
        $teamRepo->method('select')->with(['id', 'name'])->willReturn($teamBuilder);

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getRepository')->with('Team')->willReturn($teamRepo);

        $this->helper->prepareCollection([$n1]);

        $this->assertSame([1000, 5], $chunkSizes);
        $was = $n1->getData()->attributes->was;
        $this->assertSame('Numeric Team', $was->teamsNames->{'123'});
        $this->assertSame('Last Team', $was->teamsNames->{'team-1004'});
    }
}
