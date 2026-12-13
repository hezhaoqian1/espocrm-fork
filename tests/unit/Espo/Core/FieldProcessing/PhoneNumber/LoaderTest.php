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

namespace tests\unit\Espo\Core\FieldProcessing\PhoneNumber;

use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\FieldProcessing\PhoneNumber\Loader;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Entities\PhoneNumber;
use Espo\ORM\Defs as OrmDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\Repository;
use Espo\ORM\Type\AttributeType;
use Espo\Repositories\PhoneNumber as PhoneNumberRepository;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class LoaderTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $rawDefsMap = [];
    /** @var array<string, EntityDefs> */
    private array $defsMap = [];
    /** @var OrmDefs&MockObject */
    private OrmDefs $ormDefs;
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var QueryExecutor&MockObject */
    private QueryExecutor $queryExecutor;
    /** @var PhoneNumberRepository&MockObject */
    private PhoneNumberRepository $phoneRepository;
    private Loader $loader;

    protected function setUp(): void
    {
        $this->rawDefsMap = [
            'Contact' => [
                'fields' => [
                    'phoneNumber' => ['type' => FieldType::PHONE],
                ],
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'phoneNumberData' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
                ],
            ],
            'Lead' => [
                'fields' => [
                    'phoneNumber' => ['type' => FieldType::PHONE],
                ],
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'phoneNumberData' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
                ],
            ],
            'Task' => [
                'fields' => [
                    'name' => ['type' => FieldType::VARCHAR],
                ],
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                ],
            ],
            'Note' => [
                'fields' => [
                    'phoneNumber' => ['type' => FieldType::VARCHAR],
                ],
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'phoneNumberData' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
                ],
            ],
            PhoneNumber::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'type' => ['type' => AttributeType::VARCHAR],
                    'invalid' => ['type' => AttributeType::BOOL],
                    'optOut' => ['type' => AttributeType::BOOL],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            PhoneNumber::RELATION_ENTITY_PHONE_NUMBER => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'entityId' => ['type' => AttributeType::FOREIGN_ID],
                    'phoneNumberId' => ['type' => AttributeType::FOREIGN_ID],
                    'entityType' => ['type' => AttributeType::VARCHAR],
                    'primary' => ['type' => AttributeType::BOOL],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
        ];

        foreach ($this->rawDefsMap as $type => $raw) {
            $this->defsMap[$type] = EntityDefs::fromRaw($raw, $type);
        }

        $this->ormDefs = $this->createMock(OrmDefs::class);
        $this->ormDefs
            ->method('hasEntity')
            ->willReturnCallback(fn (string $type): bool => isset($this->defsMap[$type]));
        $this->ormDefs
            ->method('getEntity')
            ->willReturnCallback(fn (string $type): EntityDefs => $this->defsMap[$type]);

        $this->queryExecutor = $this->createMock(QueryExecutor::class);
        $this->phoneRepository = $this->createMock(PhoneNumberRepository::class);

        $this->entityManager = $this->createMock(EntityManager::class);
        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $this->entityManager->method('getQueryExecutor')->willReturn($this->queryExecutor);
        $this->entityManager
            ->method('getRepository')
            ->with(PhoneNumber::ENTITY_TYPE)
            ->willReturn($this->phoneRepository);

        $this->loader = new Loader($this->ormDefs, $this->entityManager);
    }

    private function createEntity(string $entityType, mixed $id = null): CoreEntity
    {
        $entity = new CoreEntity($entityType, [
            'attributes' => $this->rawDefsMap[$entityType]['attributes'] ?? [
                'id' => ['type' => AttributeType::ID],
            ],
        ]);

        if ($id !== null) {
            $entity->set('id', $id);
            $entity->setAsNotNew();
            $entity->setAsFetched();
        }

        return $entity;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function createStatement(array $rows): PDOStatement
    {
        $stmt = $this->createMock(PDOStatement::class);
        $index = 0;

        $stmt->method('fetch')
            ->with(PDO::FETCH_ASSOC)
            ->willReturnCallback(function () use ($rows, &$index): array|false {
                if (!isset($rows[$index])) {
                    return false;
                }

                return $rows[$index++];
            });

        return $stmt;
    }

    /**
     * @return array{MysqlQueryComposer, PostgresqlQueryComposer}
     */
    private function createQueryComposers(): array
    {
        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn($this->rawDefsMap);
        $ormMetadata = new OrmMetadata($metadataDataProvider);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            fn (string $value): string => "'" . str_replace("'", "\\'", $value) . "'"
        );

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            fn (string $type): CoreEntity => $this->createEntity($type)
        );

        return [
            new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata),
            new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata),
        ];
    }

    public function testImplementsBatchLoader(): void
    {
        $this->assertInstanceOf(BatchLoader::class, $this->loader);
    }

    public function testProcessSingleEntityParity(): void
    {
        $contact = $this->createEntity('Contact', 'c1');
        $expected = [
            (object) [
                'phoneNumber' => '+15551234567',
                'type' => 'Mobile',
                'primary' => true,
                'optOut' => false,
                'invalid' => false,
            ],
        ];

        $this->phoneRepository
            ->expects($this->once())
            ->method('getPhoneNumberData')
            ->with($contact)
            ->willReturn($expected);

        $this->loader->process($contact, Params::create());

        $this->assertEquals($expected, $contact->get('phoneNumberData'));
        $this->assertEquals($expected, $contact->getFetched('phoneNumberData'));
    }

    public function testProcessBatchEmptyListDoesNotQuery(): void
    {
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->loader->processBatch([], Params::create());
    }

    public function testProcessBatchGroupsByEntityTypeAndVerifiesMysqlAndPgSql(): void
    {
        $c1 = $this->createEntity('Contact', 'c1');
        $c1Dup = $this->createEntity('Contact', 'c1');
        $c2 = $this->createEntity('Contact', 'c2');
        $l1 = $this->createEntity('Lead', 'l1');
        $task = $this->createEntity('Task', 't1');
        $note = $this->createEntity('Note', 'n1');

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        $this->phoneRepository->expects($this->never())->method('getPhoneNumberData');
        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                $where = $query->getRaw()['whereClause'] ?? [];

                if (($where['en.entityType'] ?? null) === 'Contact') {
                    return $this->createStatement([
                        [
                            'entityId' => 'c1',
                            'name' => '+15550001111',
                            'type' => 'Mobile',
                            'primary' => 1,
                            'optOut' => 0,
                            'invalid' => 0,
                        ],
                        [
                            'entityId' => 'c1',
                            'name' => '+15550002222',
                            'type' => 'Office',
                            'primary' => 0,
                            'optOut' => 1,
                            'invalid' => 1,
                        ],
                    ]);
                }

                return $this->createStatement([
                    [
                        'entityId' => 'l1',
                        'name' => '+447700900123',
                        'type' => null,
                        'primary' => true,
                        'optOut' => false,
                        'invalid' => false,
                    ],
                ]);
            });

        $this->loader->processBatch([$c1, $c1Dup, $c2, $l1, $task, $note], Params::create());

        // Verify SQL on BOTH MariaDB/MySQL and PostgreSQL 17
        [$mysqlComposer, $pgComposer] = $this->createQueryComposers();

        $mysqlSql = $mysqlComposer->composeSelect($executedQueries[0]);
        $pgSql = $pgComposer->composeSelect($executedQueries[0]);

        $this->assertStringContainsString('FROM `phone_number` AS `phoneNumber`', $mysqlSql);
        $this->assertStringContainsString('JOIN `entity_phone_number` AS `en`', $mysqlSql);
        $this->assertStringContainsString("en.entity_type = 'Contact'", $mysqlSql);
        $this->assertStringContainsString("en.entity_id IN ('c1','c2')", $mysqlSql);
        $this->assertStringContainsString('en.deleted = 0', $mysqlSql);
        $this->assertStringContainsString('phoneNumber.deleted = 0', $mysqlSql);
        $this->assertStringContainsString('ORDER BY en.primary DESC', $mysqlSql);

        $this->assertStringContainsString('FROM "phone_number" AS "phoneNumber"', $pgSql);
        $this->assertStringContainsString('JOIN "entity_phone_number" AS "en"', $pgSql);
        $this->assertStringContainsString('"en"."entity_type" = \'Contact\'', $pgSql);
        $this->assertStringContainsString('"en"."entity_id" IN (\'c1\',\'c2\')', $pgSql);
        $this->assertStringContainsString('"en"."deleted" = false', $pgSql);
        $this->assertStringContainsString('"phoneNumber"."deleted" = false', $pgSql);
        $this->assertStringContainsString('ORDER BY "en"."primary" DESC', $pgSql);

        // Verify exact stdClass parity & setFetched
        $expectedC1 = [
            (object) [
                'phoneNumber' => '+15550001111',
                'type' => 'Mobile',
                'primary' => true,
                'optOut' => false,
                'invalid' => false,
            ],
            (object) [
                'phoneNumber' => '+15550002222',
                'type' => 'Office',
                'primary' => false,
                'optOut' => true,
                'invalid' => true,
            ],
        ];
        $this->assertEquals($expectedC1, $c1->get('phoneNumberData'));
        $this->assertEquals($expectedC1, $c1->getFetched('phoneNumberData'));
        $this->assertEquals($expectedC1, $c1Dup->get('phoneNumberData'));
        $this->assertNotSame($c1->get('phoneNumberData')[0], $c1Dup->get('phoneNumberData')[0]);

        $this->assertSame([], $c2->get('phoneNumberData'));
        $this->assertSame([], $c2->getFetched('phoneNumberData'));

        $this->assertEquals([
            (object) [
                'phoneNumber' => '+447700900123',
                'type' => null,
                'primary' => true,
                'optOut' => false,
                'invalid' => false,
            ],
        ], $l1->get('phoneNumberData'));
        $this->assertFalse($task->has('phoneNumberData'));
        $this->assertFalse($note->has('phoneNumberData'));
    }

    public function testProcessBatchNormalizesPostgresqlStringifiedBooleans(): void
    {
        $c1 = $this->createEntity('Contact', 'c1');

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatement([
                [
                    'entityId' => 'c1',
                    'name' => '+1111',
                    'type' => 'Mobile',
                    'primary' => 't',
                    'optOut' => 'f',
                    'invalid' => '1',
                ],
                [
                    'entityId' => 'c1',
                    'name' => '+2222',
                    'type' => 'Home',
                    'primary' => 'f',
                    'optOut' => 'true',
                    'invalid' => '0',
                ],
                [
                    'entityId' => 'c1',
                    'name' => '+3333',
                    'type' => 'Other',
                    'primary' => null,
                    'optOut' => 'false',
                    'invalid' => null,
                ],
            ]));

        $this->loader->processBatch([$c1], Params::create());

        $data = $c1->get('phoneNumberData');
        $this->assertCount(3, $data);

        $this->assertTrue($data[0]->primary);
        $this->assertFalse($data[0]->optOut);
        $this->assertTrue($data[0]->invalid);

        $this->assertFalse($data[1]->primary);
        $this->assertTrue($data[1]->optOut);
        $this->assertFalse($data[1]->invalid);

        $this->assertNull($data[2]->primary);
        $this->assertFalse($data[2]->optOut);
        $this->assertNull($data[2]->invalid);
    }

    public function testProcessBatchPreservesNumericStringIdsZeroLeadingZerosAndSkipsInvalidIds(): void
    {
        $cZero = $this->createEntity('Contact', '0');
        $cLeading = $this->createEntity('Contact', '01');
        $cOne = $this->createEntity('Contact', '1');
        $cNoId = $this->createEntity('Contact', null);
        $cEmpty = $this->createEntity('Contact', '');

        $capturedIds = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedIds): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $capturedIds = $query->getRaw()['whereClause']['en.entityId'] ?? [];

                return $this->createStatement([
                    ['entityId' => '0', 'name' => '+0', 'type' => 'Mobile', 'primary' => 't', 'optOut' => 'f', 'invalid' => 'f'],
                    ['entityId' => '01', 'name' => '+01', 'type' => 'Mobile', 'primary' => 't', 'optOut' => 'f', 'invalid' => 'f'],
                    ['entityId' => '1', 'name' => '+1', 'type' => 'Mobile', 'primary' => 't', 'optOut' => 'f', 'invalid' => 'f'],
                ]);
            });

        $this->loader->processBatch([$cZero, $cLeading, $cOne, $cNoId, $cEmpty], Params::create());

        $this->assertSame(['0', '01', '1'], $capturedIds);
        $this->assertSame('+0', $cZero->get('phoneNumberData')[0]->phoneNumber);
        $this->assertSame('+01', $cLeading->get('phoneNumberData')[0]->phoneNumber);
        $this->assertSame('+1', $cOne->get('phoneNumberData')[0]->phoneNumber);

        $this->assertSame([], $cNoId->get('phoneNumberData'));
        $this->assertSame([], $cNoId->getFetched('phoneNumberData'));
        $this->assertFalse($cEmpty->has('phoneNumberData'));
    }

    public function testProcessBatchChunksAt500Ids(): void
    {
        $entities = [];

        for ($i = 1; $i <= 505; $i++) {
            $entities[] = $this->createEntity('Contact', 'c' . $i);
        }

        $chunkSizes = [];

        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$chunkSizes): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $chunkSizes[] = count($query->getRaw()['whereClause']['en.entityId'] ?? []);

                return $this->createStatement([]);
            });

        $this->loader->processBatch($entities, Params::create());

        $this->assertSame([500, 5], $chunkSizes);
    }

    public function testProcessBatchHandlesMariaDbCaseInsensitiveMatchAndPreservesPgCaseSensitivity(): void
    {
        // MariaDB CI mismatch
        $ciEntity = $this->createEntity('Contact', 'AbC1');

        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnOnConsecutiveCalls(
                $this->createStatement([
                    ['entityId' => 'abc1', 'name' => '+999', 'type' => 'Mobile', 'primary' => 1, 'optOut' => 0, 'invalid' => 0],
                ]),
                $this->createStatement([
                    ['entityId' => 'abc1', 'name' => '+999', 'type' => 'Mobile', 'primary' => 1, 'optOut' => 0, 'invalid' => 0],
                ]),
            );

        $this->loader->processBatch([$ciEntity], Params::create());
        $this->assertSame('+999', $ciEntity->get('phoneNumberData')[0]->phoneNumber);

        // PG case-sensitive batch with both 'AbC1' and 'abc1'
        $upper = $this->createEntity('Contact', 'AbC1');
        $lower = $this->createEntity('Contact', 'abc1');

        $this->loader->processBatch([$upper, $lower], Params::create());
        $this->assertSame([], $upper->get('phoneNumberData'));
        $this->assertSame('+999', $lower->get('phoneNumberData')[0]->phoneNumber);
    }

    public function testProcessBatchResolvesCaseInsensitiveRowsPerChunkWithoutCrossChunkPollution(): void
    {
        $firstChunkEntity = $this->createEntity('Contact', 'AbC1');
        $entities = [$firstChunkEntity];

        for ($i = 1; $i <= 499; $i++) {
            $entities[] = $this->createEntity('Contact', 'pad_' . $i);
        }

        $secondChunkEntity = $this->createEntity('Contact', 'abc1');
        $entities[] = $secondChunkEntity;

        $callIndex = 0;

        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function () use (&$callIndex): PDOStatement {
                $callIndex++;

                if ($callIndex === 1) {
                    return $this->createStatement([
                        ['entityId' => 'abc1', 'name' => '+555', 'type' => 'Mobile', 'primary' => 't', 'optOut' => 'f', 'invalid' => 'f'],
                    ]);
                }

                return $this->createStatement([]);
            });

        $this->loader->processBatch($entities, Params::create());

        $this->assertSame('+555', $firstChunkEntity->get('phoneNumberData')[0]->phoneNumber);
        $this->assertSame([], $secondChunkEntity->get('phoneNumberData'));
    }

    public function testProcessBatchFallsBackToPerEntityWhenCustomRepository(): void
    {
        $c1 = $this->createEntity('Contact', 'c1');
        $c2 = $this->createEntity('Contact', 'c2');

        $customRepo = new class () implements Repository {
            /** @var string[] */
            public array $calledIds = [];

            /** @return array<int, \stdClass> */
            public function getPhoneNumberData(Entity $entity): array
            {
                $this->calledIds[] = $entity->getId();

                return [
                    (object) [
                        'phoneNumber' => '+custom-' . $entity->getId(),
                        'type' => 'Mobile',
                        'primary' => true,
                        'optOut' => false,
                        'invalid' => false,
                    ],
                ];
            }

            public function getById(string $id): ?Entity
            {
                return null;
            }

            public function getNew(): Entity
            {
                throw new \LogicException('Not used');
            }

            public function save(Entity $entity, array $options = []): void
            {}

            public function remove(Entity $entity, array $options = []): void
            {}

            public function get(): ?Entity
            {
                return null;
            }
        };

        $em = $this->createMock(EntityManager::class);
        $em->method('getRepository')->with(PhoneNumber::ENTITY_TYPE)->willReturn($customRepo);
        $em->expects($this->never())->method('getQueryExecutor');

        (new Loader($this->ormDefs, $em))->processBatch([$c1, $c2], Params::create());

        $this->assertSame(['c1', 'c2'], $customRepo->calledIds);
        $this->assertSame('+custom-c1', $c1->get('phoneNumberData')[0]->phoneNumber);
        $this->assertSame('+custom-c2', $c2->get('phoneNumberData')[0]->phoneNumber);
    }
}
