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

namespace tests\unit\Espo\Modules\Crm\Classes\FieldProcessing\Meeting;

use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Entities\User;
use Espo\Modules\Crm\Classes\FieldProcessing\Meeting\AcceptanceStatusLoader;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\EventDispatcher;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\ORM\Value\ValueAccessorFactory;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AcceptanceStatusLoaderTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $rawDefsMap = [];
    private OrmMetadata $ormMetadata;
    private Defs $ormDefs;
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var QueryExecutor&MockObject */
    private QueryExecutor $queryExecutor;
    /** @var User&MockObject */
    private User $user;
    private AcceptanceStatusLoader $loader;

    protected function setUp(): void
    {
        $this->rawDefsMap = [
            'User' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [
                    'meetings' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Meeting',
                        'foreign' => 'users',
                        'relationName' => 'meetingUser',
                        'columnAttributeMap' => [
                            'status' => 'acceptanceStatus',
                        ],
                    ],
                    'calls' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'Call',
                        'foreign' => 'users',
                        'relationName' => 'callUser',
                        'columnAttributeMap' => [
                            'status' => 'acceptanceStatus',
                        ],
                    ],
                ],
            ],
            'Meeting' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'acceptanceStatus' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [
                    'users' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'User',
                        'foreign' => 'meetings',
                        'relationName' => 'meetingUser',
                        'midKeys' => ['meetingId', 'userId'],
                        'columnAttributeMap' => [
                            'status' => 'acceptanceStatus',
                        ],
                    ],
                ],
            ],
            'Call' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'acceptanceStatus' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [
                    'users' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'User',
                        'foreign' => 'calls',
                        'relationName' => 'callUser',
                        'midKeys' => ['callId', 'userId'],
                        'columnAttributeMap' => [
                            'status' => 'acceptanceStatus',
                        ],
                    ],
                ],
            ],
        ];

        $this->rebuildLoader('u1');
    }

    private function rebuildLoader(?string $userId): void
    {
        $raw = $this->rawDefsMap;

        $provider = new class ($raw) implements MetadataDataProvider {
            /** @param array<string, array<string, mixed>> $data */
            public function __construct(private array $data) {}

            /** @return array<string, array<string, mixed>> */
            public function get(): array
            {
                return $this->data;
            }
        };

        $this->ormMetadata = new OrmMetadata($provider, new EventDispatcher());
        $this->ormDefs = $this->ormMetadata->getDefs();

        $this->queryExecutor = $this->createMock(QueryExecutor::class);
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->entityManager->method('getDefs')->willReturn($this->ormDefs);
        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $this->entityManager->method('getQueryExecutor')->willReturn($this->queryExecutor);

        $this->user = $this->createMock(User::class);
        $this->user->method('hasId')->willReturn($userId !== null && $userId !== '');

        if ($userId !== null && $userId !== '') {
            $this->user->method('getId')->willReturn($userId);
        }

        $this->loader = new AcceptanceStatusLoader($this->entityManager, $this->user);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createEventEntity(string $entityType, ?string $id, array $values = []): CoreEntity
    {
        $entity = new CoreEntity($entityType, $this->rawDefsMap[$entityType]);

        if ($id !== null) {
            $entity->set('id', $id);
        }

        if ($values !== []) {
            $entity->set($values);
        }

        $entity->setAsNotNew();
        $entity->setAsFetched();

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
    private function createComposers(): array
    {
        $pdo = new class extends PDO {
            public function __construct() {}

            public function quote(string $string, int $type = PDO::PARAM_STR): string
            {
                return "'" . str_replace("'", "''", $string) . "'";
            }
        };

        $metadata = $this->ormMetadata;

        $entityFactory = new class ($metadata) implements EntityFactory {
            public function __construct(private OrmMetadata $metadata) {}

            public function create(string $entityType): Entity
            {
                return new BaseEntity($entityType, $this->metadata->get($entityType) ?? []);
            }

            public function setEntityManager(EntityManager $entityManager): void {}

            public function setValueAccessorFactory(ValueAccessorFactory $valueAccessorFactory): void {}
        };

        return [
            new MysqlQueryComposer($pdo, $entityFactory, $this->ormMetadata),
            new PostgresqlQueryComposer($pdo, $entityFactory, $this->ormMetadata),
        ];
    }

    public function testImplementsBatchLoader(): void
    {
        $this->assertInstanceOf(BatchLoader::class, $this->loader);
    }

    public function testProcessBatchEarlyReturnsWhenEmptyOrSelectOmitsFieldOrUserHasNoId(): void
    {
        $this->queryExecutor->expects($this->never())->method('execute');

        $meeting = $this->createEventEntity('Meeting', 'm1');

        $this->loader->processBatch([], Params::create()->withSelect(['acceptanceStatus']));
        $this->loader->processBatch([$meeting], Params::create());
        $this->loader->processBatch([$meeting], Params::create()->withSelect(['id', 'name']));

        $this->assertFalse($meeting->has('acceptanceStatus'));

        // User without ID
        $this->rebuildLoader(null);
        $this->queryExecutor->expects($this->never())->method('execute');

        $this->loader->processBatch([$meeting], Params::create()->withSelect(['acceptanceStatus']));
        $this->assertFalse($meeting->has('acceptanceStatus'));
    }

    public function testProcessBatchSkipsAlreadyLoadedAndSetsNullForInvalidIdEntities(): void
    {
        $alreadySet = $this->createEventEntity('Meeting', 'm1', ['acceptanceStatus' => 'Tentative']);
        $noId = $this->createEventEntity('Meeting', null);
        $emptyId = $this->createEventEntity('Meeting', '');
        $badId = new class ('Meeting', $this->rawDefsMap['Meeting']) extends CoreEntity {
            public function get(string $attribute): mixed
            {
                if ($attribute === 'id') {
                    return ['not-scalar'];
                }

                return parent::get($attribute);
            }
        };

        $this->queryExecutor->expects($this->never())->method('execute');

        $this->loader->processBatch(
            [$alreadySet, $noId, $emptyId, $badId],
            Params::create()->withSelect(['id', 'acceptanceStatus']),
        );

        $this->assertSame('Tentative', $alreadySet->get('acceptanceStatus'));
        $this->assertTrue($noId->has('acceptanceStatus'));
        $this->assertNull($noId->get('acceptanceStatus'));
        $this->assertTrue($emptyId->has('acceptanceStatus'));
        $this->assertNull($emptyId->get('acceptanceStatus'));
        $this->assertTrue($badId->has('acceptanceStatus'));
        $this->assertNull($badId->get('acceptanceStatus'));
    }

    public function testProcessBatchSetsNullOnIdLessEntitiesMixedWithValidEntities(): void
    {
        $mValid = $this->createEventEntity('Meeting', 'm1');
        $mNoId = $this->createEventEntity('Meeting', null);
        $mEmptyId = $this->createEventEntity('Meeting', '');

        $capturedJoinIds = null;

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedJoinIds): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $joinCond = $query->getJoins()[0]->getConditions()?->getRaw() ?? [];
                $capturedJoinIds = $joinCond['meetingId'] ?? null;

                return $this->createStatement([
                    ['__ownerId' => 'm1', '__status' => 'Accepted'],
                ]);
            });

        $this->loader->processBatch(
            [$mValid, $mNoId, $mEmptyId],
            Params::create()->withSelect(['id', 'acceptanceStatus']),
        );

        $this->assertSame(['m1'], $capturedJoinIds);
        $this->assertSame('Accepted', $mValid->get('acceptanceStatus'));
        $this->assertTrue($mNoId->has('acceptanceStatus'));
        $this->assertNull($mNoId->get('acceptanceStatus'));
        $this->assertTrue($mEmptyId->has('acceptanceStatus'));
        $this->assertNull($mEmptyId->get('acceptanceStatus'));
    }

    public function testProcessBatchFallsBackForNonIdCustomKeyIncludingIdLessEntities(): void
    {
        $this->rawDefsMap['Meeting']['attributes']['externalKey'] = ['type' => AttributeType::VARCHAR];
        $this->rawDefsMap['Meeting']['relations']['users']['key'] = 'externalKey';

        $this->rebuildLoader('u1');

        $mWithId = $this->createEventEntity('Meeting', 'm1', ['externalKey' => 'ext-1']);
        $mWithoutId = $this->createEventEntity('Meeting', null, ['externalKey' => 'ext-2']);
        $mEmptyId = $this->createEventEntity('Meeting', '', ['externalKey' => 'ext-3']);

        $this->queryExecutor->expects($this->never())->method('execute');

        $makeUser = static function (string $status): Entity {
            $user = new BaseEntity('User', [
                'attributes' => ['acceptanceStatus' => ['type' => AttributeType::VARCHAR]],
            ]);
            $user->set('acceptanceStatus', $status);

            return $user;
        };

        $seenKeys = [];

        $meetingRepo = $this->createMock(RDBRepository::class);
        $meetingRepo
            ->expects($this->exactly(3))
            ->method('getRelation')
            ->willReturnCallback(function (Entity $entity, string $relationName) use (&$seenKeys, $makeUser): RDBRelation {
                $this->assertSame('users', $relationName);
                $extKey = $entity->get('externalKey');
                $seenKeys[] = $extKey;

                $returnUser = match ($extKey) {
                    'ext-1' => $makeUser('Accepted'),
                    'ext-2' => $makeUser('Tentative'),
                    default => null,
                };

                $relBuilder = $this->createMock(RDBRelationSelectBuilder::class);
                $relBuilder->method('where')->with(['id' => 'u1'])->willReturnSelf();
                $relBuilder->method('select')->with(['acceptanceStatus'])->willReturnSelf();
                $relBuilder->method('findOne')->willReturn($returnUser);

                $relation = $this->createMock(RDBRelation::class);
                $relation->expects($this->once())->method('where')->with(['id' => 'u1'])->willReturn($relBuilder);

                return $relation;
            });

        $this->entityManager
            ->method('getRDBRepository')
            ->with('Meeting')
            ->willReturn($meetingRepo);

        $this->loader->processBatch(
            [$mWithId, $mWithoutId, $mEmptyId],
            Params::create()->withSelect(['id', 'acceptanceStatus']),
        );

        $this->assertSame(['ext-1', 'ext-2', 'ext-3'], $seenKeys);
        $this->assertSame('Accepted', $mWithId->get('acceptanceStatus'));
        $this->assertSame('Tentative', $mWithoutId->get('acceptanceStatus'));
        $this->assertTrue($mEmptyId->has('acceptanceStatus'));
        $this->assertNull($mEmptyId->get('acceptanceStatus'));
    }

    public function testProcessBatchResolveStatusColumnRequiresAdditionalColumnsStatusOrFallsBack(): void
    {
        // Meeting: no columnAttributeMap on either side, BUT additionalColumns defines 'status' -> batch query OK
        unset($this->rawDefsMap['User']['relations']['meetings']['columnAttributeMap']);
        unset($this->rawDefsMap['Meeting']['relations']['users']['columnAttributeMap']);
        $this->rawDefsMap['Meeting']['relations']['users']['additionalColumns'] = [
            'status' => ['type' => AttributeType::VARCHAR],
        ];

        // Call: no columnAttributeMap on either side AND additionalColumns lacks 'status' -> must fall back
        unset($this->rawDefsMap['User']['relations']['calls']['columnAttributeMap']);
        unset($this->rawDefsMap['Call']['relations']['users']['columnAttributeMap']);
        $this->rawDefsMap['Call']['relations']['users']['additionalColumns'] = [
            'role' => ['type' => AttributeType::VARCHAR],
        ];

        // CustomEvent: no columnAttributeMap and no additionalColumns at all -> must fall back
        $this->rawDefsMap['CustomEvent'] = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'acceptanceStatus' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
            'relations' => [
                'users' => [
                    'type' => RelationType::MANY_MANY,
                    'entity' => 'User',
                    'relationName' => 'customEventUser',
                    'midKeys' => ['customEventId', 'userId'],
                ],
            ],
        ];

        $this->rebuildLoader('u1');

        $m1 = $this->createEventEntity('Meeting', 'm1');
        $c1 = $this->createEventEntity('Call', 'c1');
        $e1 = $this->createEventEntity('CustomEvent', 'e1');

        $capturedQuery = null;

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedQuery): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $this->assertSame('MeetingUser', $query->getJoins()[0]->getTarget());
                $capturedQuery = $query;

                return $this->createStatement([
                    ['__ownerId' => 'm1', '__status' => 'Accepted'],
                ]);
            });

        $userWithDeclined = new BaseEntity('User', [
            'attributes' => ['acceptanceStatus' => ['type' => AttributeType::VARCHAR]],
        ]);
        $userWithDeclined->set('acceptanceStatus', 'Declined');

        $makeFallbackRepo = function (?Entity $returnUser): RDBRepository {
            $relBuilder = $this->createMock(RDBRelationSelectBuilder::class);
            $relBuilder->method('where')->with(['id' => 'u1'])->willReturnSelf();
            $relBuilder->method('select')->with(['acceptanceStatus'])->willReturnSelf();
            $relBuilder->method('findOne')->willReturn($returnUser);

            $relation = $this->createMock(RDBRelation::class);
            $relation->expects($this->once())->method('where')->with(['id' => 'u1'])->willReturn($relBuilder);

            $repo = $this->createMock(RDBRepository::class);
            $repo->expects($this->once())->method('getRelation')->willReturn($relation);

            return $repo;
        };

        $callRepo = $makeFallbackRepo($userWithDeclined);
        $customRepo = $makeFallbackRepo(null);

        $this->entityManager
            ->method('getRDBRepository')
            ->willReturnMap([
                ['Call', $callRepo],
                ['CustomEvent', $customRepo],
            ]);

        $this->loader->processBatch(
            [$m1, $c1, $e1],
            Params::create()->withSelect(['id', 'acceptanceStatus']),
        );

        $this->assertInstanceOf(Select::class, $capturedQuery);
        [$mysql, $pg] = $this->createComposers();

        $this->assertStringContainsString('meetingUser.status AS `__status`', $mysql->composeSelect($capturedQuery));
        $this->assertStringContainsString('"meetingUser"."status" AS "__status"', $pg->composeSelect($capturedQuery));

        $this->assertSame('Accepted', $m1->get('acceptanceStatus'));
        $this->assertSame('Declined', $c1->get('acceptanceStatus'));
        $this->assertTrue($e1->has('acceptanceStatus'));
        $this->assertNull($e1->get('acceptanceStatus'));
    }

    public function testProcessBatchLoadsMeetingsAndCallsInOneQueryPerTypeWithDeletedAndPgParity(): void
    {
        $m1 = $this->createEventEntity('Meeting', 'm1');
        $m1Dup = $this->createEventEntity('Meeting', 'm1');
        $mNumeric = $this->createEventEntity('Meeting', '12345');
        $mUnmatched = $this->createEventEntity('Meeting', 'm2');
        $mAlready = $this->createEventEntity('Meeting', 'm3', ['acceptanceStatus' => 'Tentative']);
        $c1 = $this->createEventEntity('Call', 'c1');
        $cUnmatched = $this->createEventEntity('Call', 'c2');

        /** @var Select[] $executedQueries */
        $executedQueries = [];

        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$executedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $executedQueries[] = $query;

                $target = $query->getJoins()[0]->getTarget();

                if ($target === 'MeetingUser') {
                    return $this->createStatement([
                        ['__ownerId' => 'm1', '__status' => 'Accepted'],
                        ['__ownerId' => '12345', '__status' => 'None'],
                    ]);
                }

                if ($target === 'CallUser') {
                    return $this->createStatement([
                        ['__ownerId' => 'c1', '__status' => 'Declined'],
                    ]);
                }

                $this->fail('Unexpected join target: ' . (is_string($target) ? $target : 'subquery'));
            });

        $this->loader->processBatch(
            [$m1, $m1Dup, $mNumeric, $mUnmatched, $mAlready, $c1, $cUnmatched],
            Params::create()->withSelect(['id', 'acceptanceStatus']),
        );

        // Verify strict string deduplicated IDs (no 'm3', numeric '12345' stays string)
        $meetingJoinCond = $executedQueries[0]->getJoins()[0]->getConditions()?->getRaw() ?? [];
        $this->assertSame(['m1', '12345', 'm2'], $meetingJoinCond['meetingId'] ?? null);
        $this->assertFalse($meetingJoinCond['deleted'] ?? true);

        $callJoinCond = $executedQueries[1]->getJoins()[0]->getConditions()?->getRaw() ?? [];
        $this->assertSame(['c1', 'c2'], $callJoinCond['callId'] ?? null);
        $this->assertFalse($callJoinCond['deleted'] ?? true);

        // Verify both MySQL and PG SQL enforce BOTH user.deleted = 0/false AND middle.deleted = 0/false
        [$mysql, $pg] = $this->createComposers();

        $meetingMysqlSql = $mysql->composeSelect($executedQueries[0]);
        $meetingPgSql = $pg->composeSelect($executedQueries[0]);

        $this->assertStringContainsString("meetingUser.deleted = 0", $meetingMysqlSql);
        $this->assertStringContainsString("user.deleted = 0", $meetingMysqlSql);
        $this->assertStringContainsString("user.id = 'u1'", $meetingMysqlSql);
        $this->assertStringContainsString("meetingUser.meeting_id IN ('m1','12345','m2')", $meetingMysqlSql);

        $this->assertStringContainsString('"meetingUser"."deleted" = false', $meetingPgSql);
        $this->assertStringContainsString('"user"."deleted" = false', $meetingPgSql);
        $this->assertStringContainsString('"user"."id" = \'u1\'', $meetingPgSql);
        $this->assertStringContainsString('"meetingUser"."meeting_id" IN (\'m1\',\'12345\',\'m2\')', $meetingPgSql);

        // Verify populated values
        $this->assertSame('Accepted', $m1->get('acceptanceStatus'));
        $this->assertSame('Accepted', $m1Dup->get('acceptanceStatus'));
        $this->assertSame('None', $mNumeric->get('acceptanceStatus'));
        $this->assertTrue($mUnmatched->has('acceptanceStatus'));
        $this->assertNull($mUnmatched->get('acceptanceStatus'));
        $this->assertSame('Tentative', $mAlready->get('acceptanceStatus'));

        $this->assertSame('Declined', $c1->get('acceptanceStatus'));
        $this->assertTrue($cUnmatched->has('acceptanceStatus'));
        $this->assertNull($cUnmatched->get('acceptanceStatus'));
    }

    public function testProcessBatchChunksOver1000Entities(): void
    {
        $meetings = [];

        for ($i = 1; $i <= 1005; $i++) {
            $meetings[] = $this->createEventEntity('Meeting', 'm' . $i);
        }

        $chunkSizes = [];

        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$chunkSizes): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $joinCond = $query->getJoins()[0]->getConditions()?->getRaw() ?? [];
                $chunkSizes[] = count($joinCond['meetingId']);

                return $this->createStatement([]);
            });

        $this->loader->processBatch(
            $meetings,
            Params::create()->withSelect(['id', 'acceptanceStatus']),
        );

        $this->assertSame([1000, 5], $chunkSizes);
    }

    public function testProcessBatchFallsBackToProcessWhenRelationNotManyManyOrMissingRelationName(): void
    {
        // Case A: users relation is HAS_MANY instead of MANY_MANY
        $this->rawDefsMap['Meeting']['relations']['users'] = [
            'type' => RelationType::HAS_MANY,
            'entity' => 'User',
        ];
        // Case B: Call users relation lacks relationName
        unset($this->rawDefsMap['Call']['relations']['users']['relationName']);

        $this->rebuildLoader('u1');

        $m1 = $this->createEventEntity('Meeting', 'm1');
        $c1 = $this->createEventEntity('Call', 'c1');

        $this->queryExecutor->expects($this->never())->method('execute');

        $userWithAccepted = new BaseEntity('User', [
            'attributes' => ['acceptanceStatus' => ['type' => AttributeType::VARCHAR]],
        ]);
        $userWithAccepted->set('acceptanceStatus', 'Accepted');

        $makeRepo = function (?Entity $returnUser): RDBRepository {
            $relBuilder = $this->createMock(RDBRelationSelectBuilder::class);
            $relBuilder->method('where')->with(['id' => 'u1'])->willReturnSelf();
            $relBuilder->method('select')->with(['acceptanceStatus'])->willReturnSelf();
            $relBuilder->method('findOne')->willReturn($returnUser);

            $relation = $this->createMock(RDBRelation::class);
            $relation->expects($this->once())->method('where')->with(['id' => 'u1'])->willReturn($relBuilder);

            $repo = $this->createMock(RDBRepository::class);
            $repo->expects($this->once())->method('getRelation')->willReturn($relation);

            return $repo;
        };

        $meetingRepo = $makeRepo($userWithAccepted);
        $callRepo = $makeRepo(null);

        $this->entityManager
            ->method('getRDBRepository')
            ->willReturnMap([
                ['Meeting', $meetingRepo],
                ['Call', $callRepo],
            ]);

        $this->loader->processBatch(
            [$m1, $c1],
            Params::create()->withSelect(['id', 'acceptanceStatus']),
        );

        $this->assertSame('Accepted', $m1->get('acceptanceStatus'));
        $this->assertTrue($c1->has('acceptanceStatus'));
        $this->assertNull($c1->get('acceptanceStatus'));
    }

    public function testProcessBatchSupportsCustomColumnAttributeMapAndRelationConditions(): void
    {
        $this->rawDefsMap['User']['relations']['meetings']['columnAttributeMap'] = [
            'inviteState' => 'acceptanceStatus',
        ];
        $this->rawDefsMap['Meeting']['relations']['users']['columnAttributeMap'] = [
            'inviteState' => 'acceptanceStatus',
        ];
        $this->rawDefsMap['Meeting']['relations']['users']['conditions'] = [
            'attendeeType' => 'internal',
        ];

        $this->rebuildLoader('u1');

        $m1 = $this->createEventEntity('Meeting', 'm1');
        $capturedQuery = null;

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedQuery): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $capturedQuery = $query;

                return $this->createStatement([
                    ['__ownerId' => 'm1', '__status' => 'Accepted'],
                ]);
            });

        $this->loader->processBatch(
            [$m1],
            Params::create()->withSelect(['id', 'acceptanceStatus']),
        );

        $this->assertInstanceOf(Select::class, $capturedQuery);
        [$mysql, $pg] = $this->createComposers();

        $mysqlSql = $mysql->composeSelect($capturedQuery);
        $pgSql = $pg->composeSelect($capturedQuery);

        $this->assertStringContainsString('meetingUser.invite_state AS `__status`', $mysqlSql);
        $this->assertStringContainsString("meetingUser.attendee_type = 'internal'", $mysqlSql);
        $this->assertStringContainsString('"meetingUser"."invite_state" AS "__status"', $pgSql);
        $this->assertStringContainsString('"meetingUser"."attendee_type" = \'internal\'', $pgSql);

        $this->assertSame('Accepted', $m1->get('acceptanceStatus'));
    }

    public function testProcessBatchPrefixRelationConditionsHandlesWhitespaceOrExpressionAndArrayValues(): void
    {
        $this->rawDefsMap['Meeting']['relations']['users']['conditions'] = [
            'OR' => [
                ['attendeeType' => 'internal'],
                ['attendeeType' => 'external'],
            ],
            'OR ' => [
                ['role' => 'host'],
                ['@relation.role' => 'guest'],
            ],
            'NOT ' => [
                'isMuted' => true,
            ],
            'colA' => Expression::column('@relation.colB'),
            'userId=s' => [
                'from' => 'User',
                'select' => ['id'],
                'whereClause' => [
                    'id:' => '@relation.userId',
                ],
            ],
        ];

        $this->rebuildLoader('u1');

        $m1 = $this->createEventEntity('Meeting', 'm1');
        $capturedQuery = null;

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedQuery): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $capturedQuery = $query;

                return $this->createStatement([]);
            });

        $this->loader->processBatch([$m1], Params::create()->withSelect(['id', 'acceptanceStatus']));

        $this->assertInstanceOf(Select::class, $capturedQuery);
        [$mysql, $pg] = $this->createComposers();

        $mysqlSql = $mysql->composeSelect($capturedQuery);
        $pgSql = $pg->composeSelect($capturedQuery);

        $this->assertStringContainsString("(meetingUser.attendee_type = 'internal' OR meetingUser.attendee_type = 'external')", $mysqlSql);
        $this->assertStringContainsString("(meetingUser.role = 'host' OR meetingUser.role = 'guest')", $mysqlSql);
        $this->assertStringContainsString('NOT (meetingUser.is_muted = 1)', $mysqlSql);
        $this->assertStringContainsString('meetingUser.col_a = meetingUser.col_b', $mysqlSql);
        $this->assertStringContainsString('user.id = meetingUser.user_id', $mysqlSql);
        $this->assertStringNotContainsString('meetingUser.OR', $mysqlSql);
        $this->assertStringNotContainsString('meetingUser.o_r', $mysqlSql);
        $this->assertStringNotContainsString('meetingUser.n_o_t', $mysqlSql);
        $this->assertStringNotContainsString('@relation.', $mysqlSql);

        $this->assertStringContainsString('("meetingUser"."attendee_type" = \'internal\' OR "meetingUser"."attendee_type" = \'external\')', $pgSql);
        $this->assertStringContainsString('("meetingUser"."role" = \'host\' OR "meetingUser"."role" = \'guest\')', $pgSql);
        $this->assertStringContainsString('NOT ("meetingUser"."is_muted" = true)', $pgSql);
        $this->assertStringContainsString('"meetingUser"."col_a" = "meetingUser"."col_b"', $pgSql);
        $this->assertStringContainsString('"user"."id" = "meetingUser"."user_id"', $pgSql);
        $this->assertStringNotContainsString('"meetingUser"."OR"', $pgSql);
        $this->assertStringNotContainsString('"meetingUser"."o_r"', $pgSql);
        $this->assertStringNotContainsString('"meetingUser"."n_o_t"', $pgSql);
        $this->assertStringNotContainsString('@relation.', $pgSql);
    }

    public function testProcessBatchFallsBackWhenColumnAttributeMapMapsStatusToDifferentAttribute(): void
    {
        // Meeting: foreign columnAttributeMap maps 'status' => 'customStatus' (not acceptanceStatus)
        $this->rawDefsMap['User']['relations']['meetings']['columnAttributeMap'] = [
            'status' => 'customStatus',
        ];
        unset($this->rawDefsMap['Meeting']['relations']['users']['columnAttributeMap']);
        $this->rawDefsMap['Meeting']['relations']['users']['additionalColumns'] = [
            'status' => ['type' => AttributeType::VARCHAR],
        ];

        // Call: near columnAttributeMap maps 'status' => 'customStatus' (not acceptanceStatus)
        unset($this->rawDefsMap['User']['relations']['calls']['columnAttributeMap']);
        $this->rawDefsMap['Call']['relations']['users']['columnAttributeMap'] = [
            'status' => 'customStatus',
        ];
        $this->rawDefsMap['Call']['relations']['users']['additionalColumns'] = [
            'status' => ['type' => AttributeType::VARCHAR],
        ];

        $this->rebuildLoader('u1');

        $m1 = $this->createEventEntity('Meeting', 'm1');
        $c1 = $this->createEventEntity('Call', 'c1');

        $this->queryExecutor->expects($this->never())->method('execute');

        $makeFallbackRepo = function (?string $status): RDBRepository {
            $returnUser = null;

            if ($status !== null) {
                $returnUser = new BaseEntity('User', [
                    'attributes' => ['acceptanceStatus' => ['type' => AttributeType::VARCHAR]],
                ]);
                $returnUser->set('acceptanceStatus', $status);
            }

            $relBuilder = $this->createMock(RDBRelationSelectBuilder::class);
            $relBuilder->method('where')->with(['id' => 'u1'])->willReturnSelf();
            $relBuilder->method('select')->with(['acceptanceStatus'])->willReturnSelf();
            $relBuilder->method('findOne')->willReturn($returnUser);

            $relation = $this->createMock(RDBRelation::class);
            $relation->expects($this->once())->method('where')->with(['id' => 'u1'])->willReturn($relBuilder);

            $repo = $this->createMock(RDBRepository::class);
            $repo->expects($this->once())->method('getRelation')->willReturn($relation);

            return $repo;
        };

        $meetingRepo = $makeFallbackRepo('Accepted');
        $callRepo = $makeFallbackRepo('Tentative');

        $this->entityManager
            ->method('getRDBRepository')
            ->willReturnMap([
                ['Meeting', $meetingRepo],
                ['Call', $callRepo],
            ]);

        $this->loader->processBatch(
            [$m1, $c1],
            Params::create()->withSelect(['id', 'acceptanceStatus']),
        );

        $this->assertSame('Accepted', $m1->get('acceptanceStatus'));
        $this->assertSame('Tentative', $c1->get('acceptanceStatus'));
    }

    public function testProcessBatchFallsBackToDefaultKeysWhenMidKeysOrForeignKeyAreEmptyStrings(): void
    {
        $this->rawDefsMap['Meeting']['relations']['users']['midKeys'] = ['', ''];
        $this->rawDefsMap['Meeting']['relations']['users']['foreignKey'] = '';

        $this->rebuildLoader('u1');

        $m1 = $this->createEventEntity('Meeting', 'm1');
        $capturedQuery = null;

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedQuery): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $capturedQuery = $query;

                return $this->createStatement([
                    ['__ownerId' => 'm1', '__status' => 'Accepted'],
                ]);
            });

        $this->loader->processBatch(
            [$m1],
            Params::create()->withSelect(['id', 'acceptanceStatus']),
        );

        $this->assertInstanceOf(Select::class, $capturedQuery);
        [$mysql, $pg] = $this->createComposers();

        $mysqlSql = $mysql->composeSelect($capturedQuery);
        $pgSql = $pg->composeSelect($capturedQuery);

        $this->assertStringContainsString('meetingUser.user_id = user.id', $mysqlSql);
        $this->assertStringContainsString("meetingUser.meeting_id IN ('m1')", $mysqlSql);
        $this->assertStringContainsString('"meetingUser"."user_id" = "user"."id"', $pgSql);
        $this->assertStringContainsString('"meetingUser"."meeting_id" IN (\'m1\')', $pgSql);
        $this->assertSame('Accepted', $m1->get('acceptanceStatus'));
    }
}
