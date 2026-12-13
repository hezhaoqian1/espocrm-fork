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

use Espo\Classes\Acl\User\AccessChecker as UserAccessChecker;
use Espo\Core\Acl;
use Espo\Core\Acl\AccessChecker\ScopeChecker;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Entities\Person;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\DataLoader\Loader as EntityLoader;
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
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use stdClass;

class NoteHelperPerfTest extends TestCase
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

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(null);

        $this->helper = new NoteHelper($this->entityManager, $this->fieldUtil);
        $this->helper->setAcl($acl);
        $this->helper->setMetadata($metadata);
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
        $userBuilder->expects($this->never())->method('sth');
        $userBuilder->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('User', 'u1', 'Jane Doe'),
        ]));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->never())->method('select');
        $userRepo
            ->expects($this->once())
            ->method('where')
            ->with(['id' => ['u1']])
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

    /**
     * @param array<string, mixed> $values
     */
    private function createRealUserWithLoader(
        array $values,
        EntityLoader $loader,
        bool $partiallyLoaded,
    ): User {
        $userDefs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'userName' => ['type' => AttributeType::VARCHAR],
                'isActive' => ['type' => AttributeType::BOOL],
                'type' => ['type' => AttributeType::VARCHAR],
            ],
        ];

        $ref = new ReflectionClass(User::class);
        /** @var User $user */
        $user = $ref->newInstanceWithoutConstructor();

        (new ReflectionMethod(BaseEntity::class, '__construct'))->invoke(
            $user,
            User::ENTITY_TYPE,
            $userDefs,
            $this->entityManager,
            null,
            null,
            $loader,
        );
        (new ReflectionProperty(Person::class, 'helper'))->setValue(
            $user,
            $this->createMock(OrmHelper::class),
        );

        $user->setMultiple($values);
        $user->setAsNotNew();
        $user->setAsFetched();

        if ($partiallyLoaded) {
            $user->setAsPartiallyLoaded();
        }

        return $user;
    }

    public function testPrepareCollectionDoesNotUseSthOrNarrowSelectForCustomAccessCheckerScopes(): void
    {
        $this->setDefs([
            'Account' => [
                'relations' => [
                    'assignedUsers' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => User::ENTITY_TYPE,
                    ],
                    'teams' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Team',
                    ],
                    'customSecrets' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'CustomSecret',
                    ],
                ],
            ],
            User::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'isActive' => ['type' => AttributeType::BOOL],
                    'type' => ['type' => AttributeType::VARCHAR],
                ],
            ],
            'Team' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                ],
            ],
            'CustomSecret' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'secretFlag' => ['type' => AttributeType::BOOL],
                ],
            ],
        ]);

        $note = $this->createNote('n-custom-acl', Note::TYPE_UPDATE, 'Account', 'acc1', (object) [
            'fields' => ['assignedUsers', 'teams', 'customSecrets'],
            'attributes' => (object) [
                'was' => (object) [
                    'assignedUsersIds' => ['u-active', 'u-inactive'],
                    'teamsIds' => ['t-1'],
                    'customSecretsIds' => ['cs-1'],
                ],
            ],
        ]);

        $this->fieldUtil
            ->method('getFieldType')
            ->willReturnMap([
                ['Account', 'assignedUsers', FieldType::LINK_MULTIPLE],
                ['Account', 'teams', FieldType::LINK_MULTIPLE],
                ['Account', 'customSecrets', FieldType::LINK_MULTIPLE],
                [User::ENTITY_TYPE, 'name', FieldType::VARCHAR],
                ['Team', 'name', FieldType::VARCHAR],
                ['CustomSecret', 'name', FieldType::VARCHAR],
            ]);

        $entityLoader = $this->createMock(EntityLoader::class);
        $entityLoader->expects($this->never())->method('load');

        $viewer = $this->createRealUserWithLoader(
            ['id' => 'viewer-1', 'name' => 'Regular Viewer', 'isActive' => true, 'type' => User::TYPE_REGULAR],
            $entityLoader,
            partiallyLoaded: false,
        );

        $aclManager = $this->createMock(AclManager::class);
        $defaultChecker = new DefaultAccessChecker(
            $aclManager,
            $this->createMock(Config::class),
            new ScopeChecker(),
        );
        $userAccessChecker = new UserAccessChecker($defaultChecker, $aclManager);
        $userScopeData = ScopeData::fromRaw((object) [
            Table::ACTION_READ => Table::LEVEL_ALL,
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('checkField')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('tryCheck')->willReturnCallback(
            static function (mixed $subject, ?string $action = null) use ($userAccessChecker, $viewer, $userScopeData): bool {
                if ($subject instanceof User) {
                    return $userAccessChecker->checkEntityRead($viewer, $subject, $userScopeData);
                }

                return true;
            }
        );

        // User repo: if select() is called, simulate real ORM returning partially-loaded User entities (id+name only),
        // which triggers EntityLoader::load() when User\AccessChecker reads isActive/type!
        $makeUserBuilder = function (bool $narrowed) use ($entityLoader): RDBSelectBuilder {
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->method('where')->willReturnSelf();
            $builder->expects($this->never())->method('sth');
            $builder->method('find')->willReturnCallback(function () use ($narrowed, $entityLoader): EntityCollection {
                if ($narrowed) {
                    return new EntityCollection([
                        $this->createRealUserWithLoader(['id' => 'u-active', 'name' => 'Active User'], $entityLoader, partiallyLoaded: true),
                        $this->createRealUserWithLoader(['id' => 'u-inactive', 'name' => 'Inactive User'], $entityLoader, partiallyLoaded: true),
                    ], User::ENTITY_TYPE);
                }

                return new EntityCollection([
                    $this->createRealUserWithLoader(
                        ['id' => 'u-active', 'name' => 'Active User', 'isActive' => true, 'type' => User::TYPE_REGULAR],
                        $entityLoader,
                        partiallyLoaded: false,
                    ),
                    $this->createRealUserWithLoader(
                        ['id' => 'u-inactive', 'name' => 'Inactive User', 'isActive' => false, 'type' => User::TYPE_REGULAR],
                        $entityLoader,
                        partiallyLoaded: false,
                    ),
                ], User::ENTITY_TYPE);
            });

            return $builder;
        };

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('select')->willReturnCallback(static fn (): RDBSelectBuilder => $makeUserBuilder(true));
        $userRepo->method('where')->willReturnCallback(static fn (): RDBSelectBuilder => $makeUserBuilder(false));

        // Normal scope (Team): still narrows select(['id', 'name']) under LEVEL_ALL, and must NOT call sth().
        $teamBuilder = $this->createMock(RDBSelectBuilder::class);
        $teamBuilder->expects($this->once())->method('where')->with(['id' => ['t-1']])->willReturnSelf();
        $teamBuilder->expects($this->never())->method('sth');
        $teamBuilder->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('Team', 't-1', 'Alpha Team'),
        ], 'Team'));

        $teamRepo = $this->createMock(RDBRepository::class);
        $teamRepo->expects($this->once())->method('select')->with(['id', 'name'])->willReturn($teamBuilder);

        // Custom metadata scope (CustomSecret): has aclDefs.CustomSecret.accessCheckerClassName -> must NOT narrow select() or call sth().
        $customBuilder = $this->createMock(RDBSelectBuilder::class);
        $customBuilder->expects($this->never())->method('sth');
        $customBuilder->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('CustomSecret', 'cs-1', 'Secret One'),
        ], 'CustomSecret'));

        $customRepo = $this->createMock(RDBRepository::class);
        $customRepo->expects($this->never())->method('select');
        $customRepo->expects($this->once())->method('where')->with(['id' => ['cs-1']])->willReturn($customBuilder);

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager
            ->method('getRepository')
            ->willReturnMap([
                [User::ENTITY_TYPE, $userRepo],
                ['Team', $teamRepo],
                ['CustomSecret', $customRepo],
            ]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (mixed $key): mixed {
            if ($key === ['aclDefs', 'CustomSecret', 'accessCheckerClassName']) {
                return 'Custom\\Acl\\CustomSecret\\AccessChecker';
            }

            if ($key === ['aclDefs', User::ENTITY_TYPE, 'accessCheckerClassName']) {
                return UserAccessChecker::class;
            }

            return null;
        });

        $helper = new NoteHelper($this->entityManager, $this->fieldUtil);
        $helper->setAcl($acl);

        if (method_exists($helper, 'setMetadata')) {
            $helper->setMetadata($metadata);
        }

        $helper->prepareCollection([$note]);

        $was = $note->getData()->attributes->was;
        $this->assertSame('Active User', $was->assignedUsersNames->{'u-active'});
        $this->assertObjectNotHasProperty('u-inactive', $was->assignedUsersNames);
        $this->assertSame('Alpha Team', $was->teamsNames->{'t-1'});
        $this->assertSame('Secret One', $was->customSecretsNames->{'cs-1'});
    }

    public function testPrepareSingleNoteRespectsNotStorableNamelessAndSqlSelectabilityUnderLevelAll(): void
    {
        $note = $this->createNote('n-single-1', Note::TYPE_UPDATE, 'Account', 'acc1', (object) [
            'fields' => ['computedItems', 'sqlItems', 'namelessItems'],
            'attributes' => (object) [
                'was' => (object) [
                    'computedItemsIds' => ['ci1'],
                    'sqlItemsIds' => ['si1'],
                    'namelessItemsIds' => ['nl1'],
                ],
            ],
        ]);

        $this->fieldUtil
            ->method('getFieldType')
            ->willReturnMap([
                ['Account', 'computedItems', FieldType::LINK_MULTIPLE],
                ['Account', 'sqlItems', FieldType::LINK_MULTIPLE],
                ['Account', 'namelessItems', FieldType::LINK_MULTIPLE],
            ]);

        // ComputedItem has notStorable=true without select -> single-note prepare() MUST NOT call select(['id', 'name']).
        $computedBuilder = $this->createMock(RDBSelectBuilder::class);
        $computedBuilder->expects($this->never())->method('select');
        $computedBuilder->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('ComputedItem', 'ci1', 'Computed Name'),
        ]));

        $computedRepo = $this->createMock(RDBRepository::class);
        $computedRepo->expects($this->once())->method('where')->with(['id' => ['ci1']])->willReturn($computedBuilder);

        // SqlItem has notStorable=true WITH select -> MAY narrow select(['id', 'name']).
        $sqlBuilder = $this->createMock(RDBSelectBuilder::class);
        $sqlBuilder->expects($this->once())->method('select')->with(['id', 'name'])->willReturnSelf();
        $sqlBuilder->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('SqlItem', 'si1', 'SQL Name'),
        ]));

        $sqlRepo = $this->createMock(RDBRepository::class);
        $sqlRepo->expects($this->once())->method('where')->with(['id' => ['si1']])->willReturn($sqlBuilder);

        // NamelessItem has NO name attribute -> MUST select(['id']) only and assign null.
        $namelessEntity = new CoreEntity('NamelessItem', [
            'attributes' => ['id' => ['type' => AttributeType::ID]],
        ]);
        $namelessEntity->set('id', 'nl1');

        $namelessBuilder = $this->createMock(RDBSelectBuilder::class);
        $namelessBuilder->expects($this->once())->method('select')->with(['id'])->willReturnSelf();
        $namelessBuilder->method('find')->willReturn(new EntityCollection([$namelessEntity]));

        $namelessRepo = $this->createMock(RDBRepository::class);
        $namelessRepo->expects($this->once())->method('where')->with(['id' => ['nl1']])->willReturn($namelessBuilder);

        $this->entityManager
            ->method('getRDBRepository')
            ->willReturnMap([
                ['ComputedItem', $computedRepo],
                ['SqlItem', $sqlRepo],
                ['NamelessItem', $namelessRepo],
            ]);

        $this->helper->prepare($note);

        $was = $note->getData()->attributes->was;
        $this->assertSame('Computed Name', $was->computedItemsNames->ci1);
        $this->assertSame('SQL Name', $was->sqlItemsNames->si1);
        $this->assertTrue(property_exists($was->namelessItemsNames, 'nl1'));
        $this->assertNull($was->namelessItemsNames->nl1);
    }

    public function testCanNarrowSelectFailsClosedWhenMetadataNotInjected(): void
    {
        $batchNote = $this->createNote('n-no-meta-batch', Note::TYPE_UPDATE, 'Account', 'acc1', (object) [
            'fields' => ['teams'],
            'attributes' => (object) [
                'was' => (object) [
                    'teamsIds' => ['t1'],
                ],
            ],
        ]);
        $singleNote = $this->createNote('n-no-meta-single', Note::TYPE_UPDATE, 'Account', 'acc1', (object) [
            'fields' => ['teams'],
            'attributes' => (object) [
                'was' => (object) [
                    'teamsIds' => ['t1'],
                ],
            ],
        ]);

        $this->fieldUtil
            ->method('getFieldType')
            ->willReturnMap([
                ['Account', 'teams', FieldType::LINK_MULTIPLE],
                ['Team', 'name', FieldType::VARCHAR],
            ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $batchBuilder = $this->createMock(RDBSelectBuilder::class);
        $batchBuilder->expects($this->never())->method('select');
        $batchBuilder->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('Team', 't1', 'Team One'),
        ]));

        $singleBuilder = $this->createMock(RDBSelectBuilder::class);
        $singleBuilder->expects($this->never())->method('select');
        $singleBuilder->method('find')->willReturn(new EntityCollection([
            $this->createForeignEntity('Team', 't1', 'Team One'),
        ]));

        $teamRepo = $this->createMock(RDBRepository::class);
        $teamRepo->expects($this->never())->method('select');
        $teamRepo
            ->expects($this->exactly(2))
            ->method('where')
            ->with(['id' => ['t1']])
            ->willReturnOnConsecutiveCalls($batchBuilder, $singleBuilder);

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getRepository')->with('Team')->willReturn($teamRepo);
        $this->entityManager->method('getRDBRepository')->with('Team')->willReturn($teamRepo);

        // Intentionally do NOT call setMetadata() -> must fail closed and skip narrow SELECT.
        $helperWithoutMetadata = new NoteHelper($this->entityManager, $this->fieldUtil);
        $helperWithoutMetadata->setAcl($acl);

        $helperWithoutMetadata->prepareCollection([$batchNote]);
        $helperWithoutMetadata->prepare($singleNote);

        $this->assertSame('Team One', $batchNote->getData()->attributes->was->teamsNames->t1);
        $this->assertSame('Team One', $singleNote->getData()->attributes->was->teamsNames->t1);
    }
}
