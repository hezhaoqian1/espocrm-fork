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

use Espo\Core\Acl;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\DateTime as DateTimeField;
use Espo\Core\Name\Field;
use Espo\Core\Select\Helpers\RelationQueryHelper;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\ServiceFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Task;
use Espo\Modules\Crm\Tools\Calendar\FetchParams;
use Espo\Modules\Crm\Tools\Calendar\Items\Event;
use Espo\Modules\Crm\Tools\Calendar\Service;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Query\Union;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\Tools\WorkingTime\CalendarFactory as WorkingCalendarFactory;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class ServiceHardeningTest extends TestCase
{
    private EntityManager&MockObject $entityManager;
    private Config&MockObject $config;
    private WorkingCalendarFactory&MockObject $workingCalendarFactory;
    private Acl&MockObject $acl;
    private Metadata&MockObject $metadata;
    private SelectBuilderFactory&MockObject $selectBuilderFactory;
    private User&MockObject $currentUser;
    private ServiceFactory&MockObject $serviceFactory;
    private RelationQueryHelper&MockObject $relationQueryHelper;
    private ApplicationConfig&MockObject $applicationConfig;
    private Service $service;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->config = $this->createMock(Config::class);
        $this->workingCalendarFactory = $this->createMock(WorkingCalendarFactory::class);
        $this->acl = $this->createMock(Acl::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $this->currentUser = $this->createMock(User::class);
        $this->currentUser->method('getId')->willReturn('current-user');
        $this->serviceFactory = $this->createMock(ServiceFactory::class);
        $this->relationQueryHelper = $this->createMock(RelationQueryHelper::class);
        $this->applicationConfig = $this->createMock(ApplicationConfig::class);

        $this->serviceFactory->method('checkExists')->willReturn(false);

        $this->selectBuilderFactory->method('create')->willReturnCallback(function (): CoreSelectBuilder {
            $from = null;
            $builder = $this->createMock(CoreSelectBuilder::class);
            $builder->method('from')->willReturnCallback(function (string $scope) use (&$from, $builder): CoreSelectBuilder {
                $from = $scope;

                return $builder;
            });
            $builder->method('withStrictAccessControl')->willReturnSelf();
            $builder->method('buildQueryBuilder')->willReturnCallback(function () use (&$from): OrmSelectBuilder {
                return OrmSelectBuilder::create()->from((string) $from);
            });

            return $builder;
        });

        $this->service = new Service(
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

    public function testMeetingQueryNullsForbiddenAttributesAndPreservesUnionColumns(): void
    {
        $this->stubMetadataAdditionalAttributes(['color', 'secretTag']);
        $this->stubNewEntity(Meeting::ENTITY_TYPE, ['color', 'secretTag']);

        $this->acl->method('getScopeForbiddenAttributeList')
            ->with(Meeting::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn([
                'name',
                'status',
                'dateStart',
                'dateStartDate',
                'parentType',
                'parentId',
                'createdAt',
                'color',
                'secretTag',
            ]);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);

        $select = $this->invokeProtectedQuery(
            'getCalendarMeetingQuery',
            ['user-1', '2026-06-01 00:00:00', '2026-06-02 00:00:00', false]
        );

        $pairs = $this->extractSelectPairs($select);

        $this->assertSame([
            ['"Meeting"', 'scope'],
            ['id', 'id'],
            ['null', 'name'],
            ['null', 'dateStart'],
            ['dateEnd', 'dateEnd'],
            ['null', 'status'],
            ['null', 'dateStartDate'],
            ['dateEndDate', 'dateEndDate'],
            ['null', 'parentType'],
            ['null', 'parentId'],
            ['null', 'createdAt'],
            ['null', 'color'],
            ['null', 'secretTag'],
        ], $pairs);
    }

    public function testCallQueryNullsForbiddenAttributesAndPreservesUnionColumns(): void
    {
        $this->stubMetadataAdditionalAttributes(['color']);
        $this->stubNewEntity(Call::ENTITY_TYPE, ['color']);

        $this->acl->method('getScopeForbiddenAttributeList')
            ->with(Call::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn([
                'name',
                'dateEnd',
                'status',
                'parentType',
                'parentId',
                'createdAt',
                'color',
            ]);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);

        $select = $this->invokeProtectedQuery(
            'getCalendarCallQuery',
            ['user-1', '2026-06-01 00:00:00', '2026-06-02 00:00:00', false]
        );

        $pairs = $this->extractSelectPairs($select);

        $this->assertSame([
            ['"Call"', 'scope'],
            ['id', 'id'],
            ['null', 'name'],
            ['dateStart', 'dateStart'],
            ['null', 'dateEnd'],
            ['null', 'status'],
            ['null', 'dateStartDate'],
            ['null', 'dateEndDate'],
            ['null', 'parentType'],
            ['null', 'parentId'],
            ['null', 'createdAt'],
            ['null', 'color'],
        ], $pairs);
    }

    public function testTaskQueryNullsForbiddenAttributesAndPreservesUnionColumns(): void
    {
        $this->stubMetadataAdditionalAttributes(['color']);
        $this->stubNewEntity(Task::ENTITY_TYPE, ['color']);

        $this->acl->method('getScopeForbiddenAttributeList')
            ->with(Task::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn([
                'name',
                'status',
                'dateStart',
                'dateEnd',
                'parentType',
                'parentId',
                'createdAt',
                'color',
            ]);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);

        $select = $this->invokeProtectedQuery(
            'getCalendarTaskQuery',
            ['user-1', '2026-06-01 00:00:00', '2026-06-02 00:00:00', false]
        );

        $pairs = $this->extractSelectPairs($select);

        $this->assertSame([
            ['"Task"', 'scope'],
            ['id', 'id'],
            ['null', 'name'],
            ['null', 'dateStart'],
            ['null', 'dateEnd'],
            ['null', 'status'],
            ['null', 'dateStartDate'],
            ['null', 'dateEndDate'],
            ['null', 'parentType'],
            ['null', 'parentId'],
            ['null', 'createdAt'],
            ['null', 'color'],
        ], $pairs);
    }

    public function testBaseQueryDateEntityNullsDateStartDateAndDateEndDateWhenDateFieldsForbidden(): void
    {
        $scope = 'CustomDateEvent';
        $this->stubMetadataAdditionalAttributes(['color']);
        $this->stubNewEntity(
            $scope,
            ['status', 'parentType', 'parentId', 'color'],
            AttributeType::DATE
        );
        $this->stubDefsWithoutUsersRelation($scope);

        // DATE fields only produce ['dateStart', 'dateEnd'] in getScopeForbiddenAttributeList (not *Date suffix).
        $this->acl->method('getScopeForbiddenAttributeList')
            ->with($scope, Table::ACTION_READ)
            ->willReturn(['name', 'dateStart', 'dateEnd', 'status', 'parentType', 'parentId', 'createdAt', 'color']);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);

        $select = $this->invokeProtectedQuery(
            'getCalenderBaseQuery',
            [$scope, 'user-1', '2026-06-01 00:00:00', '2026-06-02 00:00:00', false]
        );

        $pairs = $this->extractSelectPairs($select);

        $this->assertSame([
            ['"CustomDateEvent"', 'scope'],
            ['id', 'id'],
            ['null', 'name'],
            ['null', 'dateStart'],
            ['null', 'dateEnd'],
            ['null', 'status'],
            ['null', 'dateStartDate'],
            ['null', 'dateEndDate'],
            ['null', 'parentType'],
            ['null', 'parentId'],
            ['null', 'createdAt'],
            ['null', 'color'],
        ], $pairs);
    }

    public function testBaseQueryDatetimeEntityRespectsForbiddenFieldListForParent(): void
    {
        $scope = 'CustomEvent';
        $this->stubMetadataAdditionalAttributes(['color']);
        $this->stubNewEntity(
            $scope,
            ['status', 'dateStartDate', 'dateEndDate', 'parentType', 'parentId', 'color'],
            AttributeType::DATETIME
        );
        $this->stubDefsWithoutUsersRelation($scope);

        $this->acl->method('getScopeForbiddenAttributeList')
            ->with($scope, Table::ACTION_READ)
            ->willReturn(['color']);
        $this->acl->method('getScopeForbiddenFieldList')
            ->with($scope, Table::ACTION_READ)
            ->willReturn(['parent']);

        $select = $this->invokeProtectedQuery(
            'getCalenderBaseQuery',
            [$scope, 'user-1', '2026-06-01 00:00:00', '2026-06-02 00:00:00', false]
        );

        $pairs = $this->extractSelectPairs($select);

        $this->assertSame([
            ['"CustomEvent"', 'scope'],
            ['id', 'id'],
            ['name', 'name'],
            ['dateStart', 'dateStart'],
            ['dateEnd', 'dateEnd'],
            ['status', 'status'],
            ['dateStartDate', 'dateStartDate'],
            ['dateEndDate', 'dateEndDate'],
            ['null', 'parentType'],
            ['null', 'parentId'],
            ['createdAt', 'createdAt'],
            ['null', 'color'],
        ], $pairs);
    }

    public function testSkipAclPreservesAllSelectedColumns(): void
    {
        $this->stubMetadataAdditionalAttributes(['color']);
        $this->stubNewEntity(Meeting::ENTITY_TYPE, ['color']);

        $this->acl->expects($this->never())->method('getScopeForbiddenAttributeList');
        $this->acl->expects($this->never())->method('getScopeForbiddenFieldList');

        $select = $this->invokeProtectedQuery(
            'getCalendarMeetingQuery',
            ['user-1', '2026-06-01 00:00:00', '2026-06-02 00:00:00', true]
        );

        $pairs = $this->extractSelectPairs($select);

        $this->assertSame([
            ['"Meeting"', 'scope'],
            ['id', 'id'],
            ['name', 'name'],
            ['dateStart', 'dateStart'],
            ['dateEnd', 'dateEnd'],
            ['status', 'status'],
            ['dateStartDate', 'dateStartDate'],
            ['dateEndDate', 'dateEndDate'],
            ['parentType', 'parentType'],
            ['parentId', 'parentId'],
            ['createdAt', 'createdAt'],
            ['color', 'color'],
        ], $pairs);
    }

    public function testFetchMultiScopeUnionHasIdenticalColumnsAndStripsPerScopeForbiddenAttributes(): void
    {
        $targetUser = $this->createMock(User::class);
        $targetUser->method('getId')->willReturn('user-target');

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-target')->willReturn($targetUser);
        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
        ]);

        $this->config->method('get')->willReturnCallback(function (string $key, $default = null) {
            if ($key === 'calendarEntityList') {
                return [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE, Task::ENTITY_TYPE];
            }

            return $default;
        });

        $this->metadata->method('get')->willReturnCallback(function ($key) {
            if ($key === ['app', 'calendar', 'additionalAttributeList']) {
                return ['color'];
            }

            if (is_array($key) && count($key) === 3 && $key[0] === 'scopes' && $key[2] === 'calendar') {
                return true;
            }

            return null;
        });

        $this->entityManager->method('getNewEntity')->willReturnCallback(function (string $scope): Entity {
            $seed = $this->createMock(Entity::class);
            $seed->method('hasAttribute')->willReturnCallback(
                fn (string $attr): bool => in_array($attr, ['color', 'status', 'parentType', 'parentId', 'dateStartDate', 'dateEndDate'], true)
            );

            return $seed;
        });

        $this->acl->method('checkUserPermission')->with($targetUser, Permission::USER_CALENDAR)->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            function (string $scope, string $action = Table::ACTION_READ): array {
                if ($action !== Table::ACTION_READ) {
                    return [];
                }

                return match ($scope) {
                    Meeting::ENTITY_TYPE => ['name', 'parentType', 'parentId'],
                    Call::ENTITY_TYPE => ['status', 'color'],
                    Task::ENTITY_TYPE => ['dateStart', 'dateStartDate', 'createdAt'],
                    default => [],
                };
            }
        );

        $capturedUnion = null;
        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn([
            [
                'scope' => Meeting::ENTITY_TYPE,
                'id' => 'm-1',
                'name' => 'Secret Board Meeting',
                'dateStart' => '2026-06-01 09:00:00',
                'dateEnd' => '2026-06-01 10:00:00',
                'status' => 'Planned',
                'dateStartDate' => null,
                'dateEndDate' => null,
                'parentType' => 'Account',
                'parentId' => 'acc-secret',
                'createdAt' => '2026-05-01 08:00:00',
                'color' => '#336699',
            ],
            [
                'scope' => Call::ENTITY_TYPE,
                'id' => 'c-1',
                'name' => 'Visible Call',
                'dateStart' => '2026-06-01 11:00:00',
                'dateEnd' => '2026-06-01 11:30:00',
                'status' => 'Held',
                'dateStartDate' => null,
                'dateEndDate' => null,
                'parentType' => 'Lead',
                'parentId' => 'lead-1',
                'createdAt' => '2026-05-01 09:00:00',
                'color' => '#ff0000',
            ],
            [
                'scope' => Task::ENTITY_TYPE,
                'id' => 't-1',
                'name' => 'Visible Task',
                'dateStart' => '2026-06-01 12:00:00',
                'dateEnd' => '2026-06-01 13:00:00',
                'status' => 'Started',
                'dateStartDate' => '2026-06-01',
                'dateEndDate' => '2026-06-01',
                'parentType' => 'Opportunity',
                'parentId' => 'opp-1',
                'createdAt' => '2026-05-01 10:00:00',
                'color' => '#00aa00',
            ],
        ]);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function ($query) use (&$capturedUnion, $sth): PDOStatement {
                $capturedUnion = $query;

                return $sth;
            }
        );

        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $this->entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $fetchParams = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        );

        $items = $this->service->fetch('user-target', $fetchParams);

        $this->assertInstanceOf(Union::class, $capturedUnion);
        /** @var Select[] $queries */
        $queries = $capturedUnion->getRaw()['queries'];
        $this->assertCount(3, $queries);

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
            'color',
        ];

        foreach ($queries as $branchQuery) {
            $branchAliases = array_map(fn (array $pair): string => $pair[1], $this->extractSelectPairs($branchQuery));
            $this->assertSame($expectedAliases, $branchAliases, 'All UNION branches must keep identical column count and aliases.');
        }

        // Verify per-scope SQL nullification in UNION branches.
        $meetingExprByAlias = array_column($this->extractSelectPairs($queries[0]), 0, 1);
        $this->assertSame('null', $meetingExprByAlias['name']);
        $this->assertSame('null', $meetingExprByAlias['parentType']);
        $this->assertSame('null', $meetingExprByAlias['parentId']);
        $this->assertSame('status', $meetingExprByAlias['status']);

        $callExprByAlias = array_column($this->extractSelectPairs($queries[1]), 0, 1);
        $this->assertSame('name', $callExprByAlias['name']);
        $this->assertSame('null', $callExprByAlias['status']);
        $this->assertSame('null', $callExprByAlias['color']);

        $taskExprByAlias = array_column($this->extractSelectPairs($queries[2]), 0, 1);
        $this->assertSame('null', $taskExprByAlias['dateStart']);
        $this->assertSame('null', $taskExprByAlias['dateStartDate']);
        $this->assertSame('dateEnd', $taskExprByAlias['dateEnd']);
        $this->assertSame('dateEndDate', $taskExprByAlias['dateEndDate']);
        $this->assertSame('null', $taskExprByAlias['createdAt']);
        $this->assertStringNotContainsString(
            'dateStart',
            json_encode($queries[2]->getWhere()?->getRawValue(), JSON_THROW_ON_ERROR),
            'Task WHERE clause must not filter on read-forbidden dateStart.'
        );

        // Verify Event row hydration strips forbidden attributes per scope without leaking via getRaw().
        $this->assertCount(3, $items);

        /** @var Event $meetingEvent */
        $meetingEvent = $items[0];
        $this->assertInstanceOf(Event::class, $meetingEvent);
        $this->assertSame('m-1', $meetingEvent->getId());
        $this->assertNull($meetingEvent->getAttribute('name'));
        $this->assertNull($meetingEvent->getAttribute('parentType'));
        $this->assertNull($meetingEvent->getAttribute('parentId'));
        $this->assertArrayNotHasKey('name', $meetingEvent->getAttributes());
        $this->assertArrayNotHasKey('parentType', $meetingEvent->getAttributes());
        $this->assertArrayNotHasKey('parentId', $meetingEvent->getAttributes());
        $meetingRaw = $meetingEvent->getRaw();
        $this->assertFalse(property_exists($meetingRaw, 'name'));
        $this->assertFalse(property_exists($meetingRaw, 'parentType'));
        $this->assertFalse(property_exists($meetingRaw, 'parentId'));
        $this->assertSame('Planned', $meetingRaw->status);
        $this->assertSame('#336699', $meetingRaw->color);

        /** @var Event $callEvent */
        $callEvent = $items[1];
        $this->assertInstanceOf(Event::class, $callEvent);
        $this->assertSame('c-1', $callEvent->getId());
        $this->assertSame('Visible Call', $callEvent->getAttribute('name'));
        $this->assertNull($callEvent->getAttribute('status'));
        $this->assertNull($callEvent->getAttribute('color'));
        $callRaw = $callEvent->getRaw();
        $this->assertFalse(property_exists($callRaw, 'status'));
        $this->assertFalse(property_exists($callRaw, 'color'));
        $this->assertSame('Lead', $callRaw->parentType);
        $this->assertSame('lead-1', $callRaw->parentId);

        /** @var Event $taskEvent */
        $taskEvent = $items[2];
        $this->assertInstanceOf(Event::class, $taskEvent);
        $this->assertSame('t-1', $taskEvent->getId());
        $this->assertNull($taskEvent->getStart());
        $this->assertSame('2026-06-01 13:00:00', $taskEvent->getEnd()?->toString());
        $this->assertNull($taskEvent->getAttribute('dateStart'));
        $this->assertSame('2026-06-01 13:00:00', $taskEvent->getAttribute('dateEnd'));
        $this->assertNull($taskEvent->getAttribute('dateStartDate'));
        $this->assertSame('2026-06-01', $taskEvent->getAttribute('dateEndDate'));
        $this->assertNull($taskEvent->getAttribute('createdAt'));
        $taskRaw = $taskEvent->getRaw();
        $this->assertNull($taskRaw->dateStart);
        $this->assertSame('2026-06-01 13:00:00', $taskRaw->dateEnd);
        $this->assertFalse(property_exists($taskRaw, 'dateStartDate'));
        $this->assertSame('2026-06-01', $taskRaw->dateEndDate);
        $this->assertFalse(property_exists($taskRaw, 'createdAt'));
        $this->assertSame('Visible Task', $taskRaw->name);
        $this->assertSame('Started', $taskRaw->status);
    }

    public function testFetchLegacyServiceGetCalenderQueryStillStripsForbiddenAttributes(): void
    {
        $legacyServiceFactory = $this->createMock(ServiceFactory::class);
        $legacyCustomService = new class {
            public function getCalenderQuery(string $userId, string $from, string $to, bool $skipAcl): Select
            {
                return OrmSelectBuilder::create()
                    ->from('LegacyEvent')
                    ->select([['"LegacyEvent"', 'scope'], 'id', 'name', 'dateStart', 'dateEnd', 'secretAttr'])
                    ->build();
            }
        };
        $legacyServiceFactory->method('checkExists')->with('LegacyEvent')->willReturn(true);
        $legacyServiceFactory->method('create')->with('LegacyEvent')->willReturn($legacyCustomService);

        $service = new Service(
            $this->entityManager,
            $this->config,
            $this->workingCalendarFactory,
            $this->acl,
            $this->metadata,
            $this->selectBuilderFactory,
            $this->currentUser,
            $legacyServiceFactory,
            $this->relationQueryHelper,
            $this->applicationConfig,
        );

        $targetUser = $this->createMock(User::class);
        $targetUser->method('getId')->willReturn('user-1');

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-1')->willReturn($targetUser);
        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
        ]);

        $this->config->method('get')->willReturn(['LegacyEvent']);
        $this->metadata->method('get')->willReturn(true);
        $this->acl->method('checkUserPermission')->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenAttributeList')
            ->with('LegacyEvent', Table::ACTION_READ)
            ->willReturn(['name', 'secretAttr']);

        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn([
            [
                'scope' => 'LegacyEvent',
                'id' => 'leg-1',
                'name' => 'Leaked Legacy Name',
                'dateStart' => '2026-06-01 10:00:00',
                'dateEnd' => '2026-06-01 11:00:00',
                'secretAttr' => 'top-secret',
            ],
        ]);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturn($sth);

        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $this->entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $items = $service->fetch(
            'user-1',
            FetchParams::create(
                DateTimeField::fromString('2026-06-01 00:00:00'),
                DateTimeField::fromString('2026-06-02 00:00:00')
            )
        );

        $this->assertCount(1, $items);
        /** @var Event $event */
        $event = $items[0];
        $this->assertSame('2026-06-01 10:00:00', $event->getStart()?->toString());
        $this->assertSame('2026-06-01 11:00:00', $event->getEnd()?->toString());
        $raw = $event->getRaw();
        $this->assertSame('2026-06-01 10:00:00', $raw->dateStart);
        $this->assertFalse(property_exists($raw, 'name'));
        $this->assertFalse(property_exists($raw, 'secretAttr'));
    }

    public function testFetchForTeamsSkipsIndividualForbiddenTeamMembersWithoutAborting(): void
    {
        $this->acl->method('getPermissionLevel')
            ->with(Permission::USER_CALENDAR)
            ->willReturn(Table::LEVEL_TEAM);

        $this->currentUser->method('getLinkMultipleIdList')
            ->with(Field::TEAMS)
            ->willReturn(['team-1']);

        $user1 = $this->createUserMock('user-1', 'Alice');
        $user2 = $this->createUserMock('user-2', 'Restricted Admin');
        $user3 = $this->createUserMock('user-3', 'Charlie');

        $this->acl->method('checkUserPermission')->willReturnCallback(
            fn (User $target, string $perm): bool =>
                $perm === Permission::USER_CALENDAR && $target->getId() !== 'user-2'
        );
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenAttributeList')
            ->with(Meeting::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(['parentType', 'parentId']);

        $this->relationQueryHelper->method('prepareLinkWhereMany')
            ->willReturn(Cond::equal(Expr::column('id'), 'placeholder'));

        $userSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $userSelectBuilder->method('select')->willReturnSelf();
        $userSelectBuilder->method('where')->willReturnSelf();
        $userSelectBuilder->method('find')->willReturn(new EntityCollection([$user1, $user2, $user3]));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('select')->willReturn($userSelectBuilder);
        $userRepo->method('getById')->willReturnMap([
            ['user-1', $user1],
            ['user-2', $user2],
            ['user-3', $user3],
        ]);

        $teamSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $teamSelectBuilder->method('where')->willReturnSelf();
        $teamSelectBuilder->method('find')->willReturn(new EntityCollection([]));

        $teamRepo = $this->createMock(RDBRepository::class);
        $teamRepo->method('where')->willReturn($teamSelectBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [Team::class, $teamRepo],
        ]);

        $this->config->method('get')->willReturnCallback(function (string $key, $default = null) {
            if ($key === 'calendarEntityList') {
                return [Meeting::ENTITY_TYPE];
            }

            return $default;
        });

        $this->metadata->method('get')->willReturnCallback(function ($key) {
            if ($key === ['app', 'calendar', 'additionalAttributeList']) {
                return [];
            }

            if ($key === ['scopes', Meeting::ENTITY_TYPE, 'calendar']) {
                return true;
            }

            return null;
        });

        $seed = $this->createMock(Entity::class);
        $seed->method('hasAttribute')->willReturn(false);
        $this->entityManager->method('getNewEntity')->willReturn($seed);

        $callIndex = 0;
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(function () use (&$callIndex): PDOStatement {
            $callIndex++;
            $sth = $this->createMock(PDOStatement::class);

            if ($callIndex === 1) {
                // user-1 events
                $sth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn([
                    [
                        'scope' => Meeting::ENTITY_TYPE,
                        'id' => 'm-shared',
                        'name' => 'Shared Standup',
                        'dateStart' => '2026-06-01 09:00:00',
                        'dateEnd' => '2026-06-01 09:30:00',
                        'status' => 'Planned',
                        'dateStartDate' => null,
                        'dateEndDate' => null,
                        'parentType' => 'Account',
                        'parentId' => 'acc-secret',
                        'createdAt' => '2026-05-01 08:00:00',
                    ],
                ]);
            } else {
                // user-3 events (user-2 was skipped by catch Forbidden!)
                $sth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn([
                    [
                        'scope' => Meeting::ENTITY_TYPE,
                        'id' => 'm-shared',
                        'name' => 'Shared Standup',
                        'dateStart' => '2026-06-01 09:00:00',
                        'dateEnd' => '2026-06-01 09:30:00',
                        'status' => 'Planned',
                        'dateStartDate' => null,
                        'dateEndDate' => null,
                        'parentType' => 'Account',
                        'parentId' => 'acc-secret',
                        'createdAt' => '2026-05-01 08:00:00',
                    ],
                    [
                        'scope' => Meeting::ENTITY_TYPE,
                        'id' => 'm-charlie',
                        'name' => 'Charlie 1:1',
                        'dateStart' => '2026-06-01 14:00:00',
                        'dateEnd' => '2026-06-01 14:30:00',
                        'status' => 'Planned',
                        'dateStartDate' => null,
                        'dateEndDate' => null,
                        'parentType' => 'Account',
                        'parentId' => 'acc-secret-2',
                        'createdAt' => '2026-05-01 08:00:00',
                    ],
                ]);
            }

            return $sth;
        });

        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $this->entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $fetchParams = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        );

        $items = $this->service->fetchForTeams(['team-1'], $fetchParams);

        $this->assertSame(2, $callIndex, 'Only accessible users (user-1 and user-3) should execute calendar queries.');
        $this->assertCount(2, $items);

        /** @var Event $sharedEvent */
        $sharedEvent = $items[0];
        $this->assertSame('m-shared', $sharedEvent->getId());
        $this->assertSame(['user-1', 'user-3'], $sharedEvent->getUserIdList());
        $sharedRaw = $sharedEvent->getRaw();
        $this->assertEquals((object) ['user-1' => 'Alice', 'user-3' => 'Charlie'], $sharedRaw->userNameMap);
        $this->assertFalse(property_exists($sharedRaw, 'parentType'));
        $this->assertFalse(property_exists($sharedRaw, 'parentId'));

        /** @var Event $charlieEvent */
        $charlieEvent = $items[1];
        $this->assertSame('m-charlie', $charlieEvent->getId());
        $this->assertSame(['user-3'], $charlieEvent->getUserIdList());
        $this->assertEquals((object) ['user-3' => 'Charlie'], $charlieEvent->getRaw()->userNameMap);
    }

    public function testFetchForTeamsThrowsForbiddenWhenUserCalendarPermissionIsNo(): void
    {
        $this->acl->method('getPermissionLevel')
            ->with(Permission::USER_CALENDAR)
            ->willReturn(Table::LEVEL_NO);

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $this->expectException(Forbidden::class);

        $this->service->fetchForTeams(
            ['team-1'],
            FetchParams::create(
                DateTimeField::fromString('2026-06-01 00:00:00'),
                DateTimeField::fromString('2026-06-02 00:00:00')
            )
        );
    }

    public function testFetchForTeamsThrowsForbiddenWhenRequestingUnauthorizedTeamWithTeamPermission(): void
    {
        $this->acl->method('getPermissionLevel')
            ->with(Permission::USER_CALENDAR)
            ->willReturn(Table::LEVEL_TEAM);

        $this->currentUser->method('getLinkMultipleIdList')
            ->with(Field::TEAMS)
            ->willReturn(['team-1']);

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $this->expectException(Forbidden::class);

        $this->service->fetchForTeams(
            ['team-1', 'team-2'],
            FetchParams::create(
                DateTimeField::fromString('2026-06-01 00:00:00'),
                DateTimeField::fromString('2026-06-02 00:00:00')
            )
        );
    }

    public function testDateRangeWhereClauseEliminatesForbiddenDateOraclesAcrossBuiltInScopes(): void
    {
        $this->stubMetadataAdditionalAttributes([]);
        $this->stubDefsWithoutUsersRelation('CustomEvent');

        $seed = $this->createMock(Entity::class);
        $seed->method('hasAttribute')->willReturn(true);
        $seed->method('getAttributeType')->willReturn(AttributeType::DATETIME);
        $seed->method('hasRelation')->willReturn(false);
        $this->entityManager->method('getNewEntity')->willReturn($seed);

        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array => match ($scope) {
                Meeting::ENTITY_TYPE => ['dateEnd'],
                Call::ENTITY_TYPE => ['dateStart'],
                Task::ENTITY_TYPE => ['dateEnd'],
                'CustomEvent' => ['dateStart'],
                default => [],
            }
        );

        $meetingQuery = $this->invokeProtectedQuery(
            'getCalendarMeetingQuery',
            ['user-1', '2026-06-01 00:00:00', '2026-06-02 00:00:00', false]
        );
        $meetingWhereJson = json_encode($meetingQuery->getWhere()?->getRawValue(), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('dateStart>=', $meetingWhereJson);
        $this->assertStringNotContainsString('dateEnd', $meetingWhereJson, 'Meeting WHERE must not leak forbidden dateEnd.');

        $callQuery = $this->invokeProtectedQuery(
            'getCalendarCallQuery',
            ['user-1', '2026-06-01 00:00:00', '2026-06-02 00:00:00', false]
        );
        $callWhereJson = json_encode($callQuery->getWhere()?->getRawValue(), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('dateEnd>=', $callWhereJson);
        $this->assertStringNotContainsString('dateStart', $callWhereJson, 'Call WHERE must not leak forbidden dateStart.');

        $taskQuery = $this->invokeProtectedQuery(
            'getCalendarTaskQuery',
            ['user-1', '2026-06-01 00:00:00', '2026-06-02 00:00:00', false]
        );
        $taskWhereJson = json_encode($taskQuery->getWhere()?->getRawValue(), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('dateStart>=', $taskWhereJson);
        $this->assertStringNotContainsString('dateEnd', $taskWhereJson, 'Task WHERE must not leak forbidden dateEnd or dateEnd IS NULL.');

        $baseQuery = $this->invokeProtectedQuery(
            'getCalenderBaseQuery',
            ['CustomEvent', 'user-1', '2026-06-01 00:00:00', '2026-06-02 00:00:00', false]
        );
        $baseWhereJson = json_encode($baseQuery->getWhere()?->getRawValue(), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('dateEnd>=', $baseWhereJson);
        $this->assertStringNotContainsString('dateStart', $baseWhereJson, 'Base WHERE must not leak forbidden dateStart.');
    }

    public function testFetchSkipsScopesWhenBothDatesForbiddenOrLegacyDateForbiddenOrReadScopeDenied(): void
    {
        $legacyCalled = false;
        $legacyCustomService = new class ($legacyCalled) {
            public function __construct(private bool &$called) {}

            public function getCalenderQuery(string $userId, string $from, string $to, bool $skipAcl): Select
            {
                $this->called = true;

                return OrmSelectBuilder::create()->from('LegacyEvent')->select([['"LegacyEvent"', 'scope'], 'id'])->build();
            }
        };

        $serviceFactory = $this->createMock(ServiceFactory::class);
        $serviceFactory->method('checkExists')->willReturnCallback(
            static fn (string $scope): bool => $scope === 'LegacyEvent'
        );
        $serviceFactory->method('create')->with('LegacyEvent')->willReturn($legacyCustomService);

        $service = new Service(
            $this->entityManager,
            $this->config,
            $this->workingCalendarFactory,
            $this->acl,
            $this->metadata,
            $this->selectBuilderFactory,
            $this->currentUser,
            $serviceFactory,
            $this->relationQueryHelper,
            $this->applicationConfig,
        );

        $targetUser = $this->createUserMock('user-target', 'Target');
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-target')->willReturn($targetUser);
        $this->entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $this->config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'calendarEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE, 'LegacyEvent'],
                default => null,
            }
        );
        $this->metadata->method('get')->willReturnCallback(
            static fn ($key): mixed => is_array($key) && ($key[0] ?? null) === 'scopes' && ($key[2] ?? null) === 'calendar' ? true : null
        );

        $this->acl->method('checkUserPermission')->willReturn(true);
        // Call has scope enabled (action=null => true), but ACTION_READ denied (false)!
        $this->acl->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool =>
                !($scope === Call::ENTITY_TYPE && $action === Table::ACTION_READ)
        );
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array => match ($scope) {
                Meeting::ENTITY_TYPE => ['dateStart', 'dateEnd'],
                'LegacyEvent' => ['dateEnd'],
                default => [],
            }
        );

        // No scope survives ACL checks -> QueryExecutor must NEVER be called!
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->never())->method('execute');
        $this->entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $items = $service->fetch(
            'user-target',
            FetchParams::create(
                DateTimeField::fromString('2026-06-01 00:00:00'),
                DateTimeField::fromString('2026-06-02 00:00:00')
            )
        );

        $this->assertSame([], $items);
        $this->assertFalse($legacyCalled, 'Legacy getCalenderQuery() must be skipped when either dateStart or dateEnd is read-forbidden.');
    }

    public function testFetchForTeamsRejectsNonAllNonTeamUserCalendarPermissionLevels(): void
    {
        foreach (['', Table::LEVEL_OWN] as $deniedLevel) {
            $acl = $this->createMock(Acl::class);
            $acl->method('getPermissionLevel')
                ->with(Permission::USER_CALENDAR)
                ->willReturn($deniedLevel);

            $em = $this->createMock(EntityManager::class);
            $em->expects($this->never())->method('getRDBRepositoryByClass');

            $workingFactory = $this->createMock(WorkingCalendarFactory::class);
            $workingFactory->expects($this->never())->method('createForTeam');

            $service = new Service(
                $em,
                $this->config,
                $workingFactory,
                $acl,
                $this->metadata,
                $this->selectBuilderFactory,
                $this->currentUser,
                $this->serviceFactory,
                $this->relationQueryHelper,
                $this->applicationConfig,
            );

            $thrown = false;

            try {
                $service->fetchForTeams(
                    ['team-1'],
                    FetchParams::create(
                        DateTimeField::fromString('2026-06-01 00:00:00'),
                        DateTimeField::fromString('2026-06-02 00:00:00')
                    )
                );
            } catch (Forbidden) {
                $thrown = true;
            }

            $this->assertTrue($thrown, "USER_CALENDAR level '$deniedLevel' must fail-closed with Forbidden.");
        }
    }

    public function testFetchWithSkipAclBypassesRowStrippingForBusyRanges(): void
    {
        $targetUser = $this->createUserMock('user-target', 'Target');
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-target')->willReturn($targetUser);
        $this->entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $seed = $this->createMock(Entity::class);
        $seed->method('hasAttribute')->willReturn(true);
        $this->entityManager->method('getNewEntity')->willReturn($seed);

        $this->config->method('get')->willReturnCallback(
            static fn (string $key): mixed => $key === 'calendarEntityList' ? [Meeting::ENTITY_TYPE] : null
        );
        $this->metadata->method('get')->willReturnCallback(
            static fn ($key): mixed => match ($key) {
                ['scopes', Meeting::ENTITY_TYPE, 'calendar'] => true,
                ['app', 'calendar', 'additionalAttributeList'] => [],
                default => null,
            }
        );

        $this->acl->method('checkUserPermission')->willReturn(true);
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn(['name', 'dateStart', 'dateEnd']);
        $this->acl->method('getScopeForbiddenFieldList')->willReturn([]);

        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn([
            [
                'scope' => Meeting::ENTITY_TYPE,
                'id' => 'm-busy',
                'name' => 'Busy Meeting',
                'dateStart' => '2026-06-01 09:00:00',
                'dateEnd' => '2026-06-01 10:00:00',
                'status' => 'Planned',
                'dateStartDate' => null,
                'dateEndDate' => null,
                'parentType' => null,
                'parentId' => null,
                'createdAt' => '2026-05-01 08:00:00',
            ],
        ]);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturn($sth);

        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $this->entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $items = $this->service->fetch(
            'user-target',
            FetchParams::create(
                DateTimeField::fromString('2026-06-01 00:00:00'),
                DateTimeField::fromString('2026-06-02 00:00:00')
            )->withSkipAcl()
        );

        $this->assertCount(1, $items);
        /** @var Event $event */
        $event = $items[0];
        $this->assertSame('2026-06-01 09:00:00', $event->getStart()?->toString());
        $this->assertSame('2026-06-01 10:00:00', $event->getEnd()?->toString());
        $this->assertSame('Busy Meeting', $event->getAttribute('name'));
    }

    /**
     * @param string[] $attributes
     */
    private function stubMetadataAdditionalAttributes(array $attributes): void
    {
        $this->metadata->method('get')->willReturnCallback(
            function ($key) use ($attributes) {
                if ($key === ['app', 'calendar', 'additionalAttributeList']) {
                    return $attributes;
                }

                return null;
            }
        );
    }

    /**
     * @param string[] $presentAttributes
     */
    private function stubNewEntity(
        string $scope,
        array $presentAttributes,
        string $dateStartType = AttributeType::DATETIME
    ): void {
        $seed = $this->createMock(Entity::class);
        $seed->method('hasAttribute')->willReturnCallback(
            fn (string $attr): bool => in_array($attr, $presentAttributes, true)
        );
        $seed->method('getAttributeType')->willReturnCallback(
            fn (string $attr): ?string => $attr === 'dateStart' ? $dateStartType : null
        );
        $seed->method('hasRelation')->willReturn(false);

        $this->entityManager->method('getNewEntity')
            ->with($scope)
            ->willReturn($seed);
    }

    private function stubDefsWithoutUsersRelation(string $scope): void
    {
        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('tryGetRelation')->willReturn(null);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with($scope)->willReturn($entityDefs);

        $this->entityManager->method('getDefs')->willReturn($defs);
    }

    /**
     * @param mixed[] $args
     */
    private function invokeProtectedQuery(string $methodName, array $args): Select
    {
        $method = new ReflectionMethod(Service::class, $methodName);

        /** @var Select */
        return $method->invokeArgs($this->service, $args);
    }

    /**
     * @return array<int, array{0: string, 1: string}>
     */
    private function extractSelectPairs(Select $select): array
    {
        return array_map(
            static function (Selection $selection): array {
                $expr = $selection->getExpression()->getValue();
                $alias = $selection->getAlias() ?? $expr;

                return [$expr, $alias];
            },
            $select->getSelect()
        );
    }

    private function createUserMock(string $id, string $name): User&MockObject
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('getName')->willReturn($name);

        return $user;
    }
}
