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

namespace tests\unit\Espo\Modules\Crm\Tools\Calendar;

use DateTimeZone;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\DateTime as DateTimeField;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Select\Helpers\RelationQueryHelper;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\ServiceFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Preferences;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Task;
use Espo\Modules\Crm\Tools\Calendar\FetchParams;
use Espo\Modules\Crm\Tools\Calendar\Items\BusyRange;
use Espo\Modules\Crm\Tools\Calendar\Items\Event;
use Espo\Modules\Crm\Tools\Calendar\Items\NonWorkingRange;
use Espo\Modules\Crm\Tools\Calendar\Service;
use Espo\ORM\Defs as OrmDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\WhereItem;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Query\Union;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\Tools\WorkingTime\CalendarFactory as WorkingCalendarFactory;
use Espo\Tools\WorkingTime\UserCalendar;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ServiceTest extends TestCase
{
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var Config&MockObject */
    private Config $config;
    /** @var WorkingCalendarFactory&MockObject */
    private WorkingCalendarFactory $workingCalendarFactory;
    /** @var Acl&MockObject */
    private Acl $acl;
    /** @var Metadata&MockObject */
    private Metadata $metadata;
    /** @var SelectBuilderFactory&MockObject */
    private SelectBuilderFactory $selectBuilderFactory;
    private User $currentUser;
    /** @var ServiceFactory&MockObject */
    private ServiceFactory $serviceFactory;
    /** @var RelationQueryHelper&MockObject */
    private RelationQueryHelper $relationQueryHelper;
    /** @var ApplicationConfig&MockObject */
    private ApplicationConfig $applicationConfig;
    /** @var QueryExecutor&MockObject */
    private QueryExecutor $queryExecutor;

    /** @var array<string, mixed> */
    private array $configData = [];
    /** @var array<string, mixed> */
    private array $metadataData = [];
    /** @var array<int, array{scope: string, strictAcl: bool}> */
    private array $builtSelectLog = [];
    /** @var array<int, Union> */
    private array $executedUnions = [];
    /** @var array<string, array<string, mixed>> */
    private array $ormRawDefs = [];

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->config = $this->createMock(Config::class);
        $this->workingCalendarFactory = $this->createMock(WorkingCalendarFactory::class);
        $this->acl = $this->createMock(Acl::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $this->currentUser = $this->createUserMock('current-user', 'Current User');
        $this->serviceFactory = $this->createMock(ServiceFactory::class);
        $this->relationQueryHelper = $this->createMock(RelationQueryHelper::class);
        $this->applicationConfig = $this->createMock(ApplicationConfig::class);
        $this->queryExecutor = $this->createMock(QueryExecutor::class);

        $this->builtSelectLog = [];
        $this->executedUnions = [];

        $this->configData = [
            'calendarEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE, Task::ENTITY_TYPE],
            'busyRangesEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
            'busyRangesMaxRange' => 20,
        ];

        $this->metadataData = [
            'scopes' => [
                Meeting::ENTITY_TYPE => ['calendar' => true, 'canceledStatusList' => ['Not Held']],
                Call::ENTITY_TYPE => ['calendar' => true, 'canceledStatusList' => ['Not Held']],
                Task::ENTITY_TYPE => ['calendar' => true, 'canceledStatusList' => ['Canceled']],
                'CustomEvent' => ['calendar' => true, 'canceledStatusList' => []],
                'LegacyScope' => ['calendar' => true, 'canceledStatusList' => []],
            ],
            'entityDefs' => [
                Task::ENTITY_TYPE => [
                    'fields' => [
                        'assignedUsers' => [
                            'type' => FieldType::LINK_MULTIPLE,
                            'disabled' => true,
                        ],
                    ],
                ],
            ],
            'app' => [
                'calendar' => [
                    'additionalAttributeList' => [],
                ],
            ],
        ];

        $this->ormRawDefs = $this->buildDefaultOrmRawDefs();

        $this->config->method('get')->willReturnCallback(
            fn (string $key, mixed $default = null): mixed => $this->configData[$key] ?? $default
        );

        $this->metadata->method('get')->willReturnCallback(
            function (array $path, mixed $default = null): mixed {
                $cursor = $this->metadataData;

                foreach ($path as $segment) {
                    if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                        return $default;
                    }

                    $cursor = $cursor[$segment];
                }

                return $cursor;
            }
        );

        $this->applicationConfig->method('getTimeZone')->willReturn('UTC');

        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $this->entityManager->method('getQueryExecutor')->willReturn($this->queryExecutor);

        $this->entityManager->method('getNewEntity')->willReturnCallback(
            fn (string $entityType): CoreEntity => $this->createSeedEntity($entityType)
        );

        $ormDefs = $this->createMock(OrmDefs::class);
        $ormDefs->method('getEntity')->willReturnCallback(
            fn (string $entityType): EntityDefs => EntityDefs::fromRaw(
                $this->ormRawDefs[$entityType] ?? ['attributes' => ['id' => ['type' => AttributeType::ID]]],
                $entityType
            )
        );
        $this->entityManager->method('getDefs')->willReturn($ormDefs);

        $this->selectBuilderFactory->method('create')->willReturnCallback(
            function (): CoreSelectBuilder {
                $scope = '';
                $strictAcl = false;

                $builder = $this->createMock(CoreSelectBuilder::class);
                $builder->method('from')->willReturnCallback(
                    function (string $entityType) use ($builder, &$scope): CoreSelectBuilder {
                        $scope = $entityType;

                        return $builder;
                    }
                );
                $builder->method('withStrictAccessControl')->willReturnCallback(
                    function () use ($builder, &$strictAcl): CoreSelectBuilder {
                        $strictAcl = true;

                        return $builder;
                    }
                );
                $builder->method('buildQueryBuilder')->willReturnCallback(
                    function () use (&$scope, &$strictAcl): OrmSelectBuilder {
                        $this->builtSelectLog[] = [
                            'scope' => $scope,
                            'strictAcl' => $strictAcl,
                        ];

                        return OrmSelectBuilder::create()->from($scope);
                    }
                );

                return $builder;
            }
        );
    }

    private function createService(): Service
    {
        return new Service(
            $this->entityManager,
            $this->config,
            $this->workingCalendarFactory,
            $this->acl,
            $this->metadata,
            $this->selectBuilderFactory,
            $this->currentUser,
            $this->serviceFactory,
            $this->relationQueryHelper,
            $this->applicationConfig,
        );
    }

    private function createUserMock(string $id, string $name = 'User'): User
    {
        $user = new User(
            User::ENTITY_TYPE,
            $this->ormRawDefs[User::ENTITY_TYPE] ?? [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'isActive' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [],
            ],
            $this->entityManager,
            $this->createMock(OrmHelper::class)
        );
        $user->set(['id' => $id, 'name' => $name]);
        $user->setAsNotNew();

        return $user;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function buildDefaultOrmRawDefs(): array
    {
        $commonEventAttrs = [
            'id' => ['type' => AttributeType::ID],
            'name' => ['type' => AttributeType::VARCHAR],
            'deleted' => ['type' => AttributeType::BOOL],
            'dateStart' => ['type' => AttributeType::DATETIME],
            'dateEnd' => ['type' => AttributeType::DATETIME],
            'dateStartDate' => ['type' => AttributeType::DATE],
            'dateEndDate' => ['type' => AttributeType::DATE],
            'status' => ['type' => AttributeType::VARCHAR],
            'parentType' => ['type' => AttributeType::VARCHAR],
            'parentId' => ['type' => AttributeType::FOREIGN_ID],
            'createdAt' => ['type' => AttributeType::DATETIME],
            'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
            'description' => ['type' => AttributeType::TEXT],
        ];

        return [
            Meeting::ENTITY_TYPE => [
                'attributes' => $commonEventAttrs + [
                    'isAllDay' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [
                    'users' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => User::ENTITY_TYPE,
                        'foreign' => 'meetings',
                        'relationName' => 'meetingUser',
                        'midKeys' => ['meetingId', 'userId'],
                        'additionalColumns' => [
                            'status' => ['type' => AttributeType::VARCHAR],
                        ],
                    ],
                ],
            ],
            Call::ENTITY_TYPE => [
                'attributes' => array_diff_key($commonEventAttrs, ['dateStartDate' => true, 'dateEndDate' => true]),
                'relations' => [
                    'users' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => User::ENTITY_TYPE,
                        'foreign' => 'calls',
                        'relationName' => 'callUser',
                        'midKeys' => ['callId', 'userId'],
                        'additionalColumns' => [
                            'status' => ['type' => AttributeType::VARCHAR],
                        ],
                    ],
                ],
            ],
            Task::ENTITY_TYPE => [
                'attributes' => $commonEventAttrs,
                'relations' => [
                    'assignedUser' => [
                        'type' => RelationType::BELONGS_TO,
                        'entity' => User::ENTITY_TYPE,
                        'key' => 'assignedUserId',
                    ],
                ],
            ],
            'CustomEvent' => [
                'attributes' => $commonEventAttrs,
                'relations' => [],
            ],
            User::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                    'isActive' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [],
            ],
            'MeetingUser' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::INT],
                    'meetingId' => ['type' => AttributeType::FOREIGN_ID],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [],
            ],
            'CallUser' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::INT],
                    'callId' => ['type' => AttributeType::FOREIGN_ID],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [],
            ],
        ];
    }

    private function createSeedEntity(string $entityType): CoreEntity
    {
        $defs = $this->ormRawDefs[$entityType] ?? [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'dateStart' => ['type' => AttributeType::DATETIME],
                'dateEnd' => ['type' => AttributeType::DATETIME],
            ],
            'relations' => [],
        ];

        return new CoreEntity($entityType, $defs, $this->entityManager);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function createStatementMock(array $rows): PDOStatement
    {
        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn($rows);

        return $sth;
    }

    /**
     * @param array<int|string, User> $usersById
     * @param int[] $batchChunkSizes
     * @param callable(array<string, mixed>): void|null $onWhere
     * @return RDBRepository<User>&MockObject
     */
    private function createUserRepositoryMock(
        array $usersById,
        int &$getByIdCount = 0,
        int &$batchFindCount = 0,
        array &$batchChunkSizes = [],
        ?callable $onWhere = null
    ): RDBRepository {
        $getByIdCount = 0;
        $batchFindCount = 0;
        $batchChunkSizes = [];

        /** @var RDBRepository<User>&MockObject $repo */
        $repo = $this->createMock(RDBRepository::class);

        $repo->method('getById')->willReturnCallback(
            function (string $id) use ($usersById, &$getByIdCount): ?User {
                $getByIdCount++;

                return $usersById[$id] ?? null;
            }
        );

        $repo->method('where')->willReturnCallback(
            function (mixed $clause) use (
                $usersById,
                &$batchFindCount,
                &$batchChunkSizes,
                $onWhere
            ): RDBSelectBuilder {
                if (is_array($clause) && $onWhere !== null) {
                    $onWhere($clause);
                }

                $capturedIds = is_array($clause) && isset($clause['id']) && is_array($clause['id'])
                    ? $clause['id']
                    : null;

                /** @var RDBSelectBuilder<User, EntityCollection<User>>&MockObject $builder */
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('where')->willReturn($builder);
                $builder->method('find')->willReturnCallback(
                    function () use (
                        $usersById,
                        $capturedIds,
                        &$batchFindCount,
                        &$batchChunkSizes
                    ): EntityCollection {
                        $batchFindCount++;

                        if ($capturedIds !== null) {
                            $batchChunkSizes[] = count($capturedIds);
                            $found = [];

                            foreach ($capturedIds as $id) {
                                $idStr = (string) $id;

                                if (isset($usersById[$idStr])) {
                                    $found[] = $usersById[$idStr];
                                }
                            }

                            /** @var EntityCollection<User> */
                            return new EntityCollection($found, User::ENTITY_TYPE);
                        }

                        /** @var EntityCollection<User> */
                        return new EntityCollection(array_values($usersById), User::ENTITY_TYPE);
                    }
                );

                return $builder;
            }
        );

        return $repo;
    }

    /**
     * @return array<string, mixed>
     */
    private function makeEventRow(
        string $scope,
        string $id,
        string $name,
        string $dateStart,
        string $dateEnd,
        ?string $status = 'Planned',
        ?string $calendarUserId = null
    ): array {
        $row = [
            'scope' => $scope,
            'id' => $id,
            'name' => $name,
            'dateStart' => $dateStart,
            'dateEnd' => $dateEnd,
            'status' => $status,
            'dateStartDate' => null,
            'dateEndDate' => null,
            'parentType' => null,
            'parentId' => null,
            'createdAt' => '2026-01-01 00:00:00',
        ];

        if ($calendarUserId !== null) {
            $row['_calendarUserId'] = $calendarUserId;
        }

        return $row;
    }

    public function testCurrentUserTimezoneStringIsCachedPerCurrentUserId(): void
    {
        $u1 = $this->createUserMock('u1', 'User One');
        $u2 = $this->createUserMock('u2', 'User Two');

        $userRepo = $this->createUserRepositoryMock(['u1' => $u1, 'u2' => $u2]);

        $preferences = $this->createMock(Preferences::class);
        $preferences->method('getTimeZone')->willReturn('America/New_York');

        /** @var Repository<Preferences>&MockObject $prefRepo */
        $prefRepo = $this->createMock(Repository::class);
        $prefRepo->expects($this->once())
            ->method('getById')
            ->with('current-user')
            ->willReturn($preferences);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);
        $this->entityManager->method('getRepositoryByClass')
            ->with(Preferences::class)
            ->willReturn($prefRepo);

        $this->acl->method('checkUserPermission')->willReturn(true);
        $this->acl->method('checkScope')->willReturn(false);

        $workingCalendar = $this->createMock(UserCalendar::class);
        $workingCalendar->method('isAvailable')->willReturn(true);
        $workingCalendar->method('getTimezone')->willReturn(new DateTimeZone('UTC'));
        $workingCalendar->method('getWorkingWeekdays')->willReturn([]);
        $workingCalendar->method('getWorkingDates')->willReturn([]);
        $workingCalendar->method('getNonWorkingDates')->willReturn([]);

        $this->workingCalendarFactory->method('createForUser')->willReturn($workingCalendar);

        $service = $this->createService();
        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        )->withWorkingTimeRanges(true)->withIsAgenda(false);

        $service->fetch('u1', $params);
        $service->fetch('u2', $params);
    }

    public function testServiceFactoryCustomCalendarQueryCheckIsCachedPerScope(): void
    {
        $u1 = $this->createUserMock('u1', 'User One');
        $u2 = $this->createUserMock('u2', 'User Two');

        $userRepo = $this->createUserRepositoryMock(['u1' => $u1, 'u2' => $u2]);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);

        $this->acl->method('checkUserPermission')->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);

        $checkExistsCounts = [];
        $this->serviceFactory->method('checkExists')->willReturnCallback(
            function (string $scope) use (&$checkExistsCounts): bool {
                $checkExistsCounts[$scope] = ($checkExistsCounts[$scope] ?? 0) + 1;

                return false;
            }
        );

        $this->queryExecutor->method('execute')->willReturn($this->createStatementMock([]));

        $service = $this->createService();
        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        )->withScopeList([Meeting::ENTITY_TYPE, Call::ENTITY_TYPE]);

        $service->fetch('u1', $params);
        $service->fetch('u2', $params);

        $this->assertSame(
            [Meeting::ENTITY_TYPE => 1, Call::ENTITY_TYPE => 1],
            $checkExistsCounts,
            'serviceFactory->checkExists() must be cached per scope across repeated calls.'
        );
    }

    public function testFetchForTeamsBatchesEventsHydratesFullUsersDeduplicatesAndStripsAlias(): void
    {
        $u1 = $this->createUserMock('u1', 'Alice');
        $u2 = $this->createUserMock('u2', 'Bob');
        $u3 = $this->createUserMock('u3', 'Carol');

        $getByIdCount = 0;
        $batchFindCount = 0;
        $batchChunkSizes = [];

        $userRepo = $this->createUserRepositoryMock(
            ['u1' => $u1, 'u2' => $u2, 'u3' => $u3],
            $getByIdCount,
            $batchFindCount,
            $batchChunkSizes
        );
        $userRepo->expects($this->never())->method('select');

        /** @var RDBRepository<Team>&MockObject $teamRepo */
        $teamRepo = $this->createMock(RDBRepository::class);
        /** @var RDBSelectBuilder<Team, EntityCollection<Team>>&MockObject $teamSelectBuilder */
        $teamSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $teamSelectBuilder->method('find')->willReturn(new EntityCollection([], Team::ENTITY_TYPE));
        $teamRepo->method('where')->willReturn($teamSelectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [Team::class, $teamRepo],
        ]);

        $this->acl->method('getPermissionLevel')->willReturn(Table::LEVEL_ALL);
        $this->acl->method('checkUserPermission')->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);

        $this->relationQueryHelper->method('prepareLinkWhereMany')->willReturn(
            Cond::equal(Expr::column('id'), 'team-where')
        );

        $this->serviceFactory->method('checkExists')->willReturn(false);

        $this->workingCalendarFactory->expects($this->never())->method('createForUser');

        $this->queryExecutor->method('execute')->willReturnCallback(
            function (Query $query): PDOStatement {
                $this->assertInstanceOf(Union::class, $query);
                $this->executedUnions[] = $query;

                return $this->createStatementMock([
                    $this->makeEventRow(Meeting::ENTITY_TYPE, 'm1', 'Team Sync', '2026-06-01 09:00:00', '2026-06-01 10:00:00', 'Planned', 'u1'),
                    $this->makeEventRow(Meeting::ENTITY_TYPE, 'm1', 'Team Sync', '2026-06-01 09:00:00', '2026-06-01 10:00:00', 'Planned', 'u2'),
                    $this->makeEventRow(Call::ENTITY_TYPE, 'c1', 'Client Call', '2026-06-01 11:00:00', '2026-06-01 11:30:00', 'Planned', 'u2'),
                    $this->makeEventRow(Task::ENTITY_TYPE, 't1', 'Review PR', '2026-06-01 13:00:00', '2026-06-01 14:00:00', 'Not Started', 'u3'),
                ]);
            }
        );

        $service = $this->createService();
        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        )->withWorkingTimeRanges(true);

        $items = $service->fetchForTeams(['team-1'], $params);

        $this->assertSame(0, $getByIdCount, 'fetchForTeams must not call User::getById() when full users are hydrated.');
        $this->assertCount(1, $this->executedUnions, 'fetchForTeams must batch all team users into 1 UNION query.');
        $this->assertCount(3, $items);

        $event0 = $items[0];
        $event1 = $items[1];
        $event2 = $items[2];

        $this->assertInstanceOf(Event::class, $event0);
        $this->assertInstanceOf(Event::class, $event1);
        $this->assertInstanceOf(Event::class, $event2);

        $this->assertSame('m1', $event0->getId());
        $this->assertSame(['u1', 'u2'], $event0->getUserIdList());
        $this->assertEquals((object) ['u1' => 'Alice', 'u2' => 'Bob'], $event0->getRaw()->userNameMap);
        $this->assertArrayNotHasKey('_calendarUserId', $event0->getAttributes());
        $this->assertObjectNotHasProperty('_calendarUserId', $event0->getRaw());

        $this->assertSame('c1', $event1->getId());
        $this->assertSame(['u2'], $event1->getUserIdList());
        $this->assertEquals((object) ['u2' => 'Bob'], $event1->getRaw()->userNameMap);
        $this->assertArrayNotHasKey('_calendarUserId', $event1->getAttributes());

        $this->assertSame('t1', $event2->getId());
        $this->assertSame(['u3'], $event2->getUserIdList());
        $this->assertEquals((object) ['u3' => 'Carol'], $event2->getRaw()->userNameMap);
        $this->assertArrayNotHasKey('_calendarUserId', $event2->getAttributes());
    }

    public function testFetchForTeamsThrowsForbiddenIfTeamUserFailsAccessCheck(): void
    {
        $u1 = $this->createUserMock('u1', 'Alice');
        $u2 = $this->createUserMock('u2', 'ForbiddenBob');

        $userRepo = $this->createUserRepositoryMock(['u1' => $u1, 'u2' => $u2]);
        $this->entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $this->acl->method('getPermissionLevel')->willReturn(Table::LEVEL_ALL);
        $this->acl->method('checkUserPermission')->willReturnCallback(
            fn (User $u): bool => $u->getId() === 'u1'
        );
        $this->relationQueryHelper->method('prepareLinkWhereMany')->willReturn(
            Cond::equal(Expr::column('id'), 'team-where')
        );

        $this->queryExecutor->expects($this->never())->method('execute');

        $service = $this->createService();
        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        );

        $this->expectException(Forbidden::class);
        $service->fetchForTeams(['team-1'], $params);
    }

    public function testFetchForUsersBatchesUsersAndEventsSkipsForbiddenPreservesOrderAndHandlesNumericIds(): void
    {
        $u1 = $this->createUserMock('u1', 'Alice');
        $uForbidden = $this->createUserMock('uForbidden', 'Blocked');
        $uNumeric = $this->createUserMock('1001', 'Numeric User');

        $getByIdCount = 0;
        $batchFindCount = 0;
        $batchChunkSizes = [];

        $userRepo = $this->createUserRepositoryMock(
            ['u1' => $u1, 'uForbidden' => $uForbidden, '1001' => $uNumeric],
            $getByIdCount,
            $batchFindCount,
            $batchChunkSizes
        );

        $this->entityManager->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);

        $this->acl->method('checkUserPermission')->willReturnCallback(
            fn (User $u): bool => $u->getId() !== 'uForbidden'
        );
        $this->acl->method('checkScope')->willReturn(true);
        $this->serviceFactory->method('checkExists')->willReturn(false);

        $this->workingCalendarFactory->expects($this->never())->method('createForUser');

        $this->queryExecutor->method('execute')->willReturnCallback(
            function (Query $query): PDOStatement {
                $this->assertInstanceOf(Union::class, $query);
                $this->executedUnions[] = $query;

                // Return rows intentionally out of user order AND with int numeric ID (simulating PDO/PG).
                $numericRow = $this->makeEventRow(Call::ENTITY_TYPE, 'c-num', 'Numeric Call', '2026-06-01 10:00:00', '2026-06-01 11:00:00', 'Planned');
                $numericRow['_calendarUserId'] = 1001;

                return $this->createStatementMock([
                    $numericRow,
                    $this->makeEventRow(Meeting::ENTITY_TYPE, 'm-u1', 'Alice Meeting', '2026-06-01 09:00:00', '2026-06-01 09:30:00', 'Planned', 'u1'),
                ]);
            }
        );

        $service = $this->createService();
        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        )->withWorkingTimeRanges(true);

        $items = $service->fetchForUsers(['u1', 'uForbidden', '1001'], $params);

        $this->assertSame(0, $getByIdCount, 'fetchForUsers must batch-load users instead of calling getById().');
        $this->assertSame(1, $batchFindCount);
        $this->assertCount(1, $this->executedUnions, 'fetchForUsers must execute 1 batched UNION query.');
        $this->assertCount(2, $items);

        $this->assertInstanceOf(Event::class, $items[0]);
        $this->assertSame('m-u1', $items[0]->getId());
        $this->assertSame('u1', $items[0]->getAttribute('userId'));
        $this->assertArrayNotHasKey('_calendarUserId', $items[0]->getAttributes());

        $this->assertInstanceOf(Event::class, $items[1]);
        $this->assertSame('c-num', $items[1]->getId());
        $this->assertSame('1001', $items[1]->getAttribute('userId'));
        $this->assertArrayNotHasKey('_calendarUserId', $items[1]->getAttributes());
    }

    public function testFetchForUsersThrowsRuntimeExceptionWrappingNotFoundForMissingUser(): void
    {
        $u1 = $this->createUserMock('u1', 'Alice');

        $userRepo = $this->createUserRepositoryMock(['u1' => $u1]);
        $this->entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $this->acl->method('checkUserPermission')->willReturn(true);

        $this->queryExecutor->expects($this->never())->method('execute');

        $service = $this->createService();
        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        );

        try {
            $service->fetchForUsers(['u1', 'missing-id'], $params);
            $this->fail('Expected RuntimeException wrapping NotFound.');
        } catch (RuntimeException $e) {
            $this->assertInstanceOf(NotFound::class, $e->getPrevious());
        }
    }

    public function testFetchForUsersChunksUserLoadBy1000AndEventQueryBy200(): void
    {
        $usersById = [];
        $userIdList = [];

        for ($i = 1; $i <= 1005; $i++) {
            $id = 'user-' . $i;
            $userIdList[] = $id;
            $usersById[$id] = $this->createUserMock($id, 'User ' . $i);
        }

        $getByIdCount = 0;
        $batchFindCount = 0;
        $batchChunkSizes = [];

        $userRepo = $this->createUserRepositoryMock(
            $usersById,
            $getByIdCount,
            $batchFindCount,
            $batchChunkSizes
        );

        $this->entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $this->acl->method('checkUserPermission')->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);
        $this->serviceFactory->method('checkExists')->willReturn(false);

        $eventChunkSizes = [];
        $this->queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use (&$eventChunkSizes): PDOStatement {
                $this->assertInstanceOf(Union::class, $query);
                $this->executedUnions[] = $query;

                /** @var Select[] $subQueries */
                $subQueries = $query->getRaw()['queries'];
                $where = $subQueries[0]->getRaw()['whereClause'] ?? [];
                $ids = $where['usersMiddle.userId'] ?? [];
                $eventChunkSizes[] = is_array($ids) ? count($ids) : 1;

                if (is_array($ids) && in_array('user-1', $ids, true)) {
                    return $this->createStatementMock([
                        $this->makeEventRow(Meeting::ENTITY_TYPE, 'm-first', 'First', '2026-06-01 09:00:00', '2026-06-01 10:00:00', 'Planned', 'user-1'),
                    ]);
                }

                if (is_array($ids) && in_array('user-1005', $ids, true)) {
                    return $this->createStatementMock([
                        $this->makeEventRow(Meeting::ENTITY_TYPE, 'm-last', 'Last', '2026-06-01 11:00:00', '2026-06-01 12:00:00', 'Planned', 'user-1005'),
                    ]);
                }

                return $this->createStatementMock([]);
            }
        );

        $service = $this->createService();
        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        )->withScopeList([Meeting::ENTITY_TYPE]);

        $items = $service->fetchForUsers($userIdList, $params);

        $this->assertSame(0, $getByIdCount);
        $this->assertSame(2, $batchFindCount);
        $this->assertSame([1000, 5], $batchChunkSizes);
        $this->assertSame([200, 200, 200, 200, 200, 5], $eventChunkSizes);
        $this->assertCount(2, $items);
        $this->assertInstanceOf(Event::class, $items[0]);
        $this->assertInstanceOf(Event::class, $items[1]);
        $this->assertSame('user-1', $items[0]->getAttribute('userId'));
        $this->assertSame('user-1005', $items[1]->getAttribute('userId'));
    }

    public function testFetchTimelineForUsersChecksAccessOnceBatchesAclAndBusyEventsAndComputesWorkingRangesOnlyForPermitted(): void
    {
        $u1 = $this->createUserMock('u1', 'Alice');
        $uForbidden = $this->createUserMock('uForbidden', 'Blocked');
        $u2 = $this->createUserMock('u2', 'Bob');

        $getByIdCount = 0;
        $batchFindCount = 0;
        $batchChunkSizes = [];

        $userRepo = $this->createUserRepositoryMock(
            ['u1' => $u1, 'uForbidden' => $uForbidden, 'u2' => $u2],
            $getByIdCount,
            $batchFindCount,
            $batchChunkSizes
        );

        $this->entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $accessCheckCalls = [];
        $this->acl->method('checkUserPermission')->willReturnCallback(
            function (User $u) use (&$accessCheckCalls): bool {
                $id = $u->getId();
                $accessCheckCalls[$id] = ($accessCheckCalls[$id] ?? 0) + 1;

                return $id !== 'uForbidden';
            }
        );
        $this->acl->method('checkScope')->willReturn(true);
        $this->serviceFactory->method('checkExists')->willReturn(false);

        $workingCalendarUsers = [];
        $this->workingCalendarFactory->method('createForUser')->willReturnCallback(
            function (User $u) use (&$workingCalendarUsers): UserCalendar {
                $workingCalendarUsers[] = $u->getId();
                $cal = $this->createMock(UserCalendar::class);
                $cal->method('isAvailable')->willReturn(true);
                $cal->method('getTimezone')->willReturn(new DateTimeZone('UTC'));
                $cal->method('getWorkingWeekdays')->willReturn([]);
                $cal->method('getWorkingDates')->willReturn([]);
                $cal->method('getNonWorkingDates')->willReturn([]);

                return $cal;
            }
        );

        $unionCall = 0;
        $this->queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use (&$unionCall): PDOStatement {
                $this->assertInstanceOf(Union::class, $query);
                $this->executedUnions[] = $query;
                $unionCall++;

                if ($unionCall === 1) {
                    // ACL-filtered visible events
                    return $this->createStatementMock([
                        $this->makeEventRow(Meeting::ENTITY_TYPE, 'm-visible', 'Visible', '2026-06-01 09:00:00', '2026-06-01 10:00:00', 'Planned', 'u1'),
                    ]);
                }

                // Skip-ACL busy events:
                // - m-visible should be ignored because it's already in ACL events
                // - m-canceled should be ignored because status is Not Held
                // - m-hidden-1 & m-hidden-2 overlap and should merge into 1 BusyRange (11:00 - 13:00)
                // - c-u2 is busy for u2 (14:00 - 15:00)
                return $this->createStatementMock([
                    $this->makeEventRow(Meeting::ENTITY_TYPE, 'm-visible', 'Visible', '2026-06-01 09:00:00', '2026-06-01 10:00:00', 'Planned', 'u1'),
                    $this->makeEventRow(Meeting::ENTITY_TYPE, 'm-canceled', 'Canceled', '2026-06-01 10:00:00', '2026-06-01 10:30:00', 'Not Held', 'u1'),
                    $this->makeEventRow(Meeting::ENTITY_TYPE, 'm-hidden-1', 'Hidden 1', '2026-06-01 11:00:00', '2026-06-01 12:00:00', 'Planned', 'u1'),
                    $this->makeEventRow(Meeting::ENTITY_TYPE, 'm-hidden-2', 'Hidden 2', '2026-06-01 11:30:00', '2026-06-01 13:00:00', 'Planned', 'u1'),
                    $this->makeEventRow(Call::ENTITY_TYPE, 'c-u2', 'Secret Call', '2026-06-01 14:00:00', '2026-06-01 15:00:00', 'Planned', 'u2'),
                ]);
            }
        );

        $service = $this->createService();
        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        )->withScopeList([Meeting::ENTITY_TYPE, Call::ENTITY_TYPE]);

        $result = $service->fetchTimelineForUsers(['u1', 'uForbidden', 'u2'], $params);

        $this->assertSame(0, $getByIdCount);
        $this->assertSame(1, $batchFindCount);
        $this->assertSame(
            ['u1' => 1, 'uForbidden' => 1, 'u2' => 1],
            $accessCheckCalls,
            'fetchTimelineForUsers must check accessCheck($user) ONCE per user, not twice.'
        );
        $this->assertSame(
            ['u1', 'u2'],
            $workingCalendarUsers,
            'Working calendars must only be created for permitted users.'
        );
        $this->assertCount(2, $this->executedUnions, 'fetchTimelineForUsers must execute exactly 2 UNION queries (1 ACL + 1 skip-ACL).');
        $this->assertSame(['u1', 'u2'], array_keys($result));

        // Verify strictAcl was true for first batch and false for second batch
        $this->assertTrue($this->builtSelectLog[0]['strictAcl']);
        $this->assertTrue($this->builtSelectLog[1]['strictAcl']);
        $this->assertFalse($this->builtSelectLog[2]['strictAcl']);
        $this->assertFalse($this->builtSelectLog[3]['strictAcl']);

        // u1 order: [Event, NonWorkingRange, BusyRange]
        $u1Items = $result['u1'];
        $this->assertCount(3, $u1Items);
        $this->assertInstanceOf(Event::class, $u1Items[0]);
        $this->assertSame('m-visible', $u1Items[0]->getId());
        $this->assertArrayNotHasKey('_calendarUserId', $u1Items[0]->getAttributes());
        $this->assertInstanceOf(NonWorkingRange::class, $u1Items[1]);
        $this->assertInstanceOf(BusyRange::class, $u1Items[2]);
        $this->assertSame('2026-06-01 11:00:00', $u1Items[2]->getStart()->toString());
        $this->assertSame('2026-06-01 13:00:00', $u1Items[2]->getEnd()->toString());

        // u2 order: [NonWorkingRange, BusyRange]
        $u2Items = $result['u2'];
        $this->assertCount(2, $u2Items);
        $this->assertInstanceOf(NonWorkingRange::class, $u2Items[0]);
        $this->assertInstanceOf(BusyRange::class, $u2Items[1]);
        $this->assertSame('2026-06-01 14:00:00', $u2Items[1]->getStart()->toString());
        $this->assertSame('2026-06-01 15:00:00', $u2Items[1]->getEnd()->toString());
    }

    public function testFetchTimelineForUsersThrowsRuntimeExceptionWrappingNotFoundForMissingUser(): void
    {
        $u1 = $this->createUserMock('u1', 'Alice');
        $userRepo = $this->createUserRepositoryMock(['u1' => $u1]);

        $this->entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $this->acl->method('checkUserPermission')->willReturn(true);
        $this->queryExecutor->expects($this->never())->method('execute');

        $service = $this->createService();
        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        );

        try {
            $service->fetchTimelineForUsers(['u1', 'missing'], $params);
            $this->fail('Expected RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertInstanceOf(NotFound::class, $e->getPrevious());
            $this->assertSame('User missing not found.', $e->getMessage());
        }
    }

    public function testFetchBusyRangesForUsersChecksAccessBeforeWorkingCalendarBatchesEventsAndSkipsMissingAndForbidden(): void
    {
        $u1 = $this->createUserMock('u1', 'Alice');
        $uForbidden = $this->createUserMock('uForbidden', 'Blocked');
        $u2 = $this->createUserMock('u2', 'Bob');

        $getByIdCount = 0;
        $batchFindCount = 0;
        $batchChunkSizes = [];

        $userRepo = $this->createUserRepositoryMock(
            ['u1' => $u1, 'uForbidden' => $uForbidden, 'u2' => $u2],
            $getByIdCount,
            $batchFindCount,
            $batchChunkSizes
        );
        $this->entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $this->acl->method('check')->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkUserPermission')->willReturnCallback(
            fn (User $u): bool => $u->getId() !== 'uForbidden'
        );
        $this->serviceFactory->method('checkExists')->willReturn(false);

        $workingCalendarUsers = [];
        $this->workingCalendarFactory->method('createForUser')->willReturnCallback(
            function (User $u) use (&$workingCalendarUsers): UserCalendar {
                $workingCalendarUsers[] = $u->getId();
                $cal = $this->createMock(UserCalendar::class);
                $cal->method('isAvailable')->willReturn(true);
                $cal->method('getTimezone')->willReturn(new DateTimeZone('UTC'));
                $cal->method('getWorkingWeekdays')->willReturn([]);
                $cal->method('getWorkingDates')->willReturn([]);
                $cal->method('getNonWorkingDates')->willReturn([]);

                return $cal;
            }
        );

        $this->queryExecutor->method('execute')->willReturnCallback(
            function (Query $query): PDOStatement {
                $this->assertInstanceOf(Union::class, $query);
                $this->executedUnions[] = $query;

                return $this->createStatementMock([
                    $this->makeEventRow(Meeting::ENTITY_TYPE, 'm-ignore', 'Ignored', '2026-06-01 08:00:00', '2026-06-01 09:00:00', 'Planned', 'u1'),
                    $this->makeEventRow(Meeting::ENTITY_TYPE, 'm-1', 'Busy 1', '2026-06-01 10:00:00', '2026-06-01 11:00:00', 'Planned', 'u1'),
                    $this->makeEventRow(Call::ENTITY_TYPE, 'c-2', 'Busy 2', '2026-06-01 10:30:00', '2026-06-01 12:00:00', 'Planned', 'u1'),
                    $this->makeEventRow(Meeting::ENTITY_TYPE, 'm-canceled', 'Canceled', '2026-06-01 13:00:00', '2026-06-01 14:00:00', 'Not Held', 'u2'),
                ]);
            }
        );

        $service = $this->createService();
        $result = $service->fetchBusyRangesForUsers(
            ['u1', 'uMissing', 'uForbidden', 'u2'],
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00'),
            Meeting::ENTITY_TYPE,
            'm-ignore'
        );

        $this->assertSame(0, $getByIdCount);
        $this->assertSame(1, $batchFindCount);
        $this->assertSame(
            ['u1', 'u2'],
            $workingCalendarUsers,
            'fetchBusyRangesForUsers must NOT call workingCalendarFactory->createForUser() for forbidden or missing users.'
        );
        $this->assertCount(1, $this->executedUnions, 'fetchBusyRangesForUsers must batch skip-ACL busy events into 1 UNION query.');
        $this->assertSame(['u1', 'u2'], array_keys($result));

        // Order for fetchBusyRangesForUsers is [BusyRange..., NonWorkingRange...]
        $this->assertCount(2, $result['u1']);
        $this->assertInstanceOf(BusyRange::class, $result['u1'][0]);
        $this->assertSame('2026-06-01 10:00:00', $result['u1'][0]->getStart()->toString());
        $this->assertSame('2026-06-01 12:00:00', $result['u1'][0]->getEnd()->toString());
        $this->assertInstanceOf(NonWorkingRange::class, $result['u1'][1]);

        $this->assertCount(1, $result['u2']);
        $this->assertInstanceOf(NonWorkingRange::class, $result['u2'][0]);
    }

    public function testFetchBusyRangesForUsersSkipsEventQueryWhenRangeExceedsMaxDays(): void
    {
        $u1 = $this->createUserMock('u1', 'Alice');
        $uForbidden = $this->createUserMock('uForbidden', 'Blocked');

        $userRepo = $this->createUserRepositoryMock(['u1' => $u1, 'uForbidden' => $uForbidden]);
        $this->entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $this->acl->method('check')->with('Calendar')->willReturn(true);
        $this->acl->method('checkUserPermission')->willReturnCallback(fn (User $u): bool => $u->getId() === 'u1');

        $workingCalendarUsers = [];
        $this->workingCalendarFactory->method('createForUser')->willReturnCallback(
            function (User $u) use (&$workingCalendarUsers): UserCalendar {
                $workingCalendarUsers[] = $u->getId();
                $cal = $this->createMock(UserCalendar::class);
                $cal->method('isAvailable')->willReturn(false);

                return $cal;
            }
        );

        $this->queryExecutor->expects($this->never())->method('execute');

        $service = $this->createService();
        $result = $service->fetchBusyRangesForUsers(
            ['u1', 'uForbidden'],
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-07-05 00:00:00')
        );

        $this->assertSame(['u1'], $workingCalendarUsers);
        $this->assertSame(['u1' => []], $result);
    }

    public function testFetchForUsersFallsBackPerUserOnlyForTaskWhenAssignedUsersEnabledWhileBatchingMeetingAndCall(): void
    {
        $this->metadataData['entityDefs'][Task::ENTITY_TYPE]['fields']['assignedUsers']['disabled'] = false;

        $u1 = $this->createUserMock('u1', 'Alice');
        $u2 = $this->createUserMock('u2', 'Bob');
        $userRepo = $this->createUserRepositoryMock(['u1' => $u1, 'u2' => $u2]);

        $this->entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $this->acl->method('checkUserPermission')->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);
        $this->serviceFactory->method('checkExists')->willReturn(false);

        $assignedUsersWhereCalls = [];
        $this->relationQueryHelper->method('prepareAssignedUsersWhere')->willReturnCallback(
            function (string $entityType, string $userId) use (&$assignedUsersWhereCalls): WhereItem {
                $assignedUsersWhereCalls[] = [$entityType, $userId];

                return Cond::equal(Expr::column('assignedUserId'), $userId);
            }
        );

        $unionBranchScopes = [];
        $this->queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use (&$unionBranchScopes): PDOStatement {
                $this->assertInstanceOf(Union::class, $query);
                /** @var Select[] $subQueries */
                $subQueries = $query->getRaw()['queries'];
                $scopes = array_map(static fn (Select $q): string => (string) $q->getFrom(), $subQueries);
                $unionBranchScopes[] = $scopes;

                if ($scopes === [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE]) {
                    return $this->createStatementMock([
                        $this->makeEventRow(Meeting::ENTITY_TYPE, 'm1', 'Sync', '2026-06-01 09:00:00', '2026-06-01 10:00:00', 'Planned', 'u1'),
                        $this->makeEventRow(Call::ENTITY_TYPE, 'c2', 'Call', '2026-06-01 11:00:00', '2026-06-01 12:00:00', 'Planned', 'u2'),
                    ]);
                }

                $where = $subQueries[0]->getRaw()['whereClause'] ?? [];
                $isU1 = str_contains(serialize($where), 'u1');

                return $this->createStatementMock([
                    $this->makeEventRow(
                        Task::ENTITY_TYPE,
                        $isU1 ? 't1' : 't2',
                        $isU1 ? 'Task 1' : 'Task 2',
                        '2026-06-01 13:00:00',
                        '2026-06-01 14:00:00',
                        'Not Started'
                    ),
                ]);
            }
        );

        $service = $this->createService();
        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        );

        $items = $service->fetchForUsers(['u1', 'u2'], $params);

        $this->assertSame(
            [
                [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
                [Task::ENTITY_TYPE],
                [Task::ENTITY_TYPE],
            ],
            $unionBranchScopes,
            'Meeting and Call must be batched in 1 UNION while Task falls back per-user when assignedUsers is enabled.'
        );
        $this->assertSame(
            [[Task::ENTITY_TYPE, 'u1'], [Task::ENTITY_TYPE, 'u2']],
            $assignedUsersWhereCalls
        );
        $this->assertCount(4, $items);

        $summary = array_map(
            static function ($item): array {
                assert($item instanceof Event);

                return [$item->getEntityType(), $item->getId(), $item->getAttribute('userId')];
            },
            $items
        );
        $this->assertSame(
            [
                [Meeting::ENTITY_TYPE, 'm1', 'u1'],
                [Task::ENTITY_TYPE, 't1', 'u1'],
                [Call::ENTITY_TYPE, 'c2', 'u2'],
                [Task::ENTITY_TYPE, 't2', 'u2'],
            ],
            $summary
        );
    }

    public function testFetchForUsersFallsBackPerUserOnlyForCustomScopeAndLegacyGetCalenderQuery(): void
    {
        $this->configData['calendarEntityList'] = [Meeting::ENTITY_TYPE, 'CustomEvent', 'LegacyScope'];

        $u1 = $this->createUserMock('u1', 'Alice');
        $u2 = $this->createUserMock('u2', 'Bob');
        $userRepo = $this->createUserRepositoryMock(['u1' => $u1, 'u2' => $u2]);

        $this->entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $this->acl->method('checkUserPermission')->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);

        $legacyService = new class () {
            /** @var string[] */
            public array $calledForUsers = [];

            public function getCalenderQuery(string $userId, string $from, string $to, bool $skipAcl): Select
            {
                $this->calledForUsers[] = $userId;

                return OrmSelectBuilder::create()
                    ->from('LegacyScope')
                    ->select([['"LegacyScope"', 'scope'], 'id'])
                    ->where(['assignedUserId' => $userId])
                    ->build();
            }
        };

        $checkExistsCounts = [];
        $this->serviceFactory->method('checkExists')->willReturnCallback(
            function (string $scope) use (&$checkExistsCounts): bool {
                $checkExistsCounts[$scope] = ($checkExistsCounts[$scope] ?? 0) + 1;

                return $scope === 'LegacyScope';
            }
        );
        $createCounts = [];
        $this->serviceFactory->method('create')->willReturnCallback(
            function (string $scope) use ($legacyService, &$createCounts): object {
                $createCounts[$scope] = ($createCounts[$scope] ?? 0) + 1;

                return $legacyService;
            }
        );

        $unionBranchScopes = [];
        $this->queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use (&$unionBranchScopes): PDOStatement {
                $this->assertInstanceOf(Union::class, $query);
                /** @var Select[] $subQueries */
                $subQueries = $query->getRaw()['queries'];
                $scopes = array_map(static fn (Select $q): string => (string) $q->getFrom(), $subQueries);
                $unionBranchScopes[] = $scopes;

                if ($scopes === [Meeting::ENTITY_TYPE]) {
                    return $this->createStatementMock([
                        $this->makeEventRow(Meeting::ENTITY_TYPE, 'm1', 'Sync', '2026-06-01 09:00:00', '2026-06-01 10:00:00', 'Planned', 'u1'),
                    ]);
                }

                return $this->createStatementMock([]);
            }
        );

        $service = $this->createService();
        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        );

        $service->fetchForUsers(['u1', 'u2'], $params);

        $this->assertSame(
            [
                [Meeting::ENTITY_TYPE],
                ['CustomEvent', 'LegacyScope'],
                ['CustomEvent', 'LegacyScope'],
            ],
            $unionBranchScopes
        );
        $this->assertSame(['u1', 'u2'], $legacyService->calledForUsers);
        $this->assertSame([Meeting::ENTITY_TYPE => 1, 'CustomEvent' => 1, 'LegacyScope' => 1], $checkExistsCounts);
        $this->assertSame(['LegacyScope' => 1], $createCounts);
    }

    public function testBatchedUnionQueryCompilesValidSqlOnBothMysqlAndPostgresqlWithMatchingColumnsAndAliases(): void
    {
        $this->metadataData['app']['calendar']['additionalAttributeList'] = ['description', 'isAllDay'];

        $u1 = $this->createUserMock('u1', 'Alice');
        $u2 = $this->createUserMock('u2', 'Bob');
        $userRepo = $this->createUserRepositoryMock(['u1' => $u1, 'u2' => $u2]);

        $this->entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $this->acl->method('checkUserPermission')->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);
        $this->serviceFactory->method('checkExists')->willReturn(false);

        $this->queryExecutor->method('execute')->willReturnCallback(
            function (Query $query): PDOStatement {
                $this->assertInstanceOf(Union::class, $query);
                $this->executedUnions[] = $query;

                return $this->createStatementMock([]);
            }
        );

        $service = $this->createService();
        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        );

        $service->fetchForUsers(['u1', 'u2'], $params);

        $this->assertCount(1, $this->executedUnions);
        $unionQuery = $this->executedUnions[0];

        $metadataDataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataDataProvider->method('get')->willReturn($this->ormRawDefs);
        $ormMetadata = new OrmMetadata($metadataDataProvider);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            static fn (string $value): string => "'" . str_replace("'", "''", $value) . "'"
        );

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            fn (string $type): CoreEntity => $this->createSeedEntity($type)
        );

        $mysqlComposer = new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata);
        $pgsqlComposer = new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata);

        $mysqlSql = $mysqlComposer->composeUnion($unionQuery);
        $pgsqlSql = $pgsqlComposer->composeUnion($unionQuery);

        // Verify MySQL / MariaDB SQL structure
        $this->assertStringContainsString(' UNION ', $mysqlSql);
        $this->assertStringContainsString("AS `_calendarUserId`", $mysqlSql);
        $this->assertStringContainsString("usersMiddle.user_id AS `_calendarUserId`", $mysqlSql);
        $this->assertStringContainsString("task.assigned_user_id AS `_calendarUserId`", $mysqlSql);
        $this->assertStringContainsString("usersMiddle.user_id IN ('u1','u2')", $mysqlSql);
        $this->assertStringContainsString("task.assigned_user_id IN ('u1','u2')", $mysqlSql);
        $this->assertStringContainsString("usersMiddle.status <> 'Declined'", $mysqlSql);

        // Verify PostgreSQL 17 SQL structure
        $this->assertStringContainsString(' UNION ', $pgsqlSql);
        $this->assertStringContainsString('AS "_calendarUserId"', $pgsqlSql);
        $this->assertStringContainsString('"usersMiddle"."user_id" AS "_calendarUserId"', $pgsqlSql);
        $this->assertStringContainsString('"task"."assigned_user_id" AS "_calendarUserId"', $pgsqlSql);
        $this->assertStringContainsString('"usersMiddle"."user_id" IN (\'u1\',\'u2\')', $pgsqlSql);
        $this->assertStringContainsString('"task"."assigned_user_id" IN (\'u1\',\'u2\')', $pgsqlSql);
        $this->assertStringContainsString('"usersMiddle"."status" <> \'Declined\'', $pgsqlSql);

        // Verify EVERY UNION branch on BOTH MySQL & PostgreSQL has identical column count & exact alias order
        $expectedAliases = [
            'scope',
            'id',
            'name',
            'dateStart',
            'dateEnd',
            'status',
            'dateStartDate',
            'dateEndDate',
            'parentType',
            'parentId',
            'createdAt',
            'description',
            'isAllDay',
            '_calendarUserId',
        ];

        foreach (['mysql' => [$mysqlSql, '`'], 'pgsql' => [$pgsqlSql, '"']] as $engine => [$sql, $q]) {
            $branches = explode(' UNION ', $sql);
            $this->assertCount(3, $branches, "Expected 3 UNION branches on {$engine}.");

            foreach ($branches as $idx => $branchSql) {
                $this->assertMatchesRegularExpression('/^\(SELECT (.+?) FROM /s', $branchSql);
                preg_match('/^\(SELECT (.+?) FROM /s', $branchSql, $selectMatch);
                $selectClause = $selectMatch[1] ?? '';

                preg_match_all('/ AS ' . preg_quote($q, '/') . '([^' . preg_quote($q, '/') . ']+)' . preg_quote($q, '/') . '/', $selectClause, $aliasMatches);
                $this->assertSame(
                    $expectedAliases,
                    $aliasMatches[1],
                    "UNION branch #{$idx} on {$engine} must match exact column aliases and order."
                );
            }
        }
    }

    public function testEmptyAndAllForbiddenUserListsExecuteZeroEventAndWorkingCalendarQueries(): void
    {
        $uForbidden = $this->createUserMock('uForbidden', 'Blocked');
        $userRepo = $this->createUserRepositoryMock(['uForbidden' => $uForbidden]);

        $this->entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $this->acl->method('check')->with('Calendar')->willReturn(true);
        $this->acl->method('checkUserPermission')->willReturn(false);
        $this->workingCalendarFactory->expects($this->never())->method('createForUser');
        $this->queryExecutor->expects($this->never())->method('execute');

        $service = $this->createService();
        $from = DateTimeField::fromString('2026-06-01 00:00:00');
        $to = DateTimeField::fromString('2026-06-02 00:00:00');
        $params = FetchParams::create($from, $to);

        $this->assertSame([], $service->fetchForUsers([], $params));
        $this->assertSame([], $service->fetchTimelineForUsers([], $params));
        $this->assertSame([], $service->fetchBusyRangesForUsers([], $from, $to));
        $this->assertSame([], $service->fetchForUsers(['uForbidden'], $params));
        $this->assertSame([], $service->fetchTimelineForUsers(['uForbidden'], $params));
        $this->assertSame([], $service->fetchBusyRangesForUsers(['uForbidden'], $from, $to));
    }

    public function testFetchForTeamsWithNoActiveUsersSkipsEventQuery(): void
    {
        $userRepo = $this->createUserRepositoryMock([]);

        /** @var RDBRepository<Team>&MockObject $teamRepo */
        $teamRepo = $this->createMock(RDBRepository::class);
        /** @var RDBSelectBuilder<Team, EntityCollection<Team>>&MockObject $teamSelectBuilder */
        $teamSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $teamSelectBuilder->method('find')->willReturn(new EntityCollection([], Team::ENTITY_TYPE));
        $teamRepo->method('where')->willReturn($teamSelectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [Team::class, $teamRepo],
        ]);
        $this->acl->method('getPermissionLevel')->willReturn(Table::LEVEL_ALL);
        $this->relationQueryHelper->method('prepareLinkWhereMany')->willReturn(
            Cond::equal(Expr::column('id'), 'team-where')
        );
        $this->queryExecutor->expects($this->never())->method('execute');

        $service = $this->createService();
        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        );

        $this->assertSame([], $service->fetchForTeams(['team-empty'], $params));
    }

    public function testFetchForUsersDeduplicatesQueryForDuplicateUserIdsWhilePreservingOutputParity(): void
    {
        $u1 = $this->createUserMock('u1', 'Alice');
        $getByIdCount = 0;
        $batchFindCount = 0;
        $batchChunkSizes = [];

        $userRepo = $this->createUserRepositoryMock(['u1' => $u1], $getByIdCount, $batchFindCount, $batchChunkSizes);
        $this->entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $accessCheckCalls = 0;
        $this->acl->method('checkUserPermission')->willReturnCallback(
            function () use (&$accessCheckCalls): bool {
                $accessCheckCalls++;

                return true;
            }
        );
        $this->acl->method('checkScope')->willReturn(true);
        $this->serviceFactory->method('checkExists')->willReturn(false);

        $this->queryExecutor->method('execute')->willReturnCallback(
            function (Query $query): PDOStatement {
                $this->assertInstanceOf(Union::class, $query);
                $this->executedUnions[] = $query;

                return $this->createStatementMock([
                    $this->makeEventRow(Meeting::ENTITY_TYPE, 'm1', 'Sync', '2026-06-01 09:00:00', '2026-06-01 10:00:00', 'Planned', 'u1'),
                ]);
            }
        );

        $service = $this->createService();
        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        )->withScopeList([Meeting::ENTITY_TYPE]);

        $items = $service->fetchForUsers(['u1', 'u1'], $params);

        $this->assertSame(1, $batchFindCount);
        $this->assertSame([1], $batchChunkSizes);
        $this->assertSame(1, $accessCheckCalls);
        $this->assertCount(1, $this->executedUnions);
        $this->assertCount(2, $items);
        $this->assertInstanceOf(Event::class, $items[0]);
        $this->assertInstanceOf(Event::class, $items[1]);
        $this->assertSame('u1', $items[0]->getAttribute('userId'));
        $this->assertSame('u1', $items[1]->getAttribute('userId'));
    }

    public function testFetchBusyRangesMergesEnclosingEarlierAndLaterOverlappingEvents(): void
    {
        $u1 = $this->createUserMock('u1', 'Alice');
        $userRepo = $this->createUserRepositoryMock(['u1' => $u1]);

        $this->entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $this->acl->method('check')->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('checkUserPermission')->willReturn(true);
        $this->serviceFactory->method('checkExists')->willReturn(false);

        $cal = $this->createMock(UserCalendar::class);
        $cal->method('isAvailable')->willReturn(false);
        $this->workingCalendarFactory->method('createForUser')->willReturn($cal);

        $this->queryExecutor->method('execute')->willReturnCallback(
            function (Query $query): PDOStatement {
                $this->assertInstanceOf(Union::class, $query);

                return $this->createStatementMock([
                    // Ignored event must not widen merged range
                    $this->makeEventRow(Meeting::ENTITY_TYPE, 'm-ignored', 'Ignored', '2026-06-01 07:00:00', '2026-06-01 15:00:00', 'Planned', 'u1'),
                    // Base range: 10:00 - 12:00
                    $this->makeEventRow(Meeting::ENTITY_TYPE, 'm-base', 'Base', '2026-06-01 10:00:00', '2026-06-01 12:00:00', 'Planned', 'u1'),
                    // Earlier overlap (branch 2): 09:00 - 10:30 -> merges to 09:00 - 12:00
                    $this->makeEventRow(Meeting::ENTITY_TYPE, 'm-earlier', 'Earlier', '2026-06-01 09:00:00', '2026-06-01 10:30:00', 'Planned', 'u1'),
                    // Later overlap (branch 3): 11:30 - 13:00 -> merges to 09:00 - 13:00
                    $this->makeEventRow(Call::ENTITY_TYPE, 'c-later', 'Later', '2026-06-01 11:30:00', '2026-06-01 13:00:00', 'Planned', 'u1'),
                    // Enclosing overlap (branch 1): 08:00 - 14:00 -> merges to 08:00 - 14:00
                    $this->makeEventRow(Meeting::ENTITY_TYPE, 'm-enclosing', 'Enclosing', '2026-06-01 08:00:00', '2026-06-01 14:00:00', 'Planned', 'u1'),
                ]);
            }
        );

        $service = $this->createService();
        $result = $service->fetchBusyRangesForUsers(
            ['u1'],
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00'),
            Meeting::ENTITY_TYPE,
            'm-ignored'
        );

        $this->assertArrayHasKey('u1', $result);
        $this->assertCount(1, $result['u1']);
        $this->assertInstanceOf(BusyRange::class, $result['u1'][0]);
        $this->assertSame('2026-06-01 08:00:00', $result['u1'][0]->getStart()->toString());
        $this->assertSame('2026-06-01 14:00:00', $result['u1'][0]->getEnd()->toString());
    }
}
