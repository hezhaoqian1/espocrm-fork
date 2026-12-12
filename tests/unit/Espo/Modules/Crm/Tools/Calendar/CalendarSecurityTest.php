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

use DateTimeImmutable;
use DateTimeZone;
use Espo\Core\Acl;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\DateTime as DateTimeField;
use Espo\Core\Select\Helpers\RelationQueryHelper;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\ServiceFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Tools\Calendar\Api\GetBusyRanges;
use Espo\Modules\Crm\Tools\Calendar\Api\GetCalendar;
use Espo\Modules\Crm\Tools\Calendar\Api\GetTimeline;
use Espo\Modules\Crm\Tools\Calendar\FetchParams;
use Espo\Modules\Crm\Tools\Calendar\FreeBusy\FetchParams as FetchBusyParams;
use Espo\Modules\Crm\Tools\Calendar\Items\BusyRange;
use Espo\Modules\Crm\Tools\Calendar\Items\Event;
use Espo\Modules\Crm\Tools\Calendar\Service;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Query\Union;
use Espo\ORM\Query\UnionBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\WorkingTime\CalendarFactory as WorkingCalendarFactory;
use Espo\Tools\WorkingTime\UserCalendar;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CalendarSecurityTest extends TestCase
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
    /** @var User&MockObject */
    private User $currentUser;
    /** @var ServiceFactory&MockObject */
    private ServiceFactory $serviceFactory;
    /** @var RelationQueryHelper&MockObject */
    private RelationQueryHelper $relationQueryHelper;
    /** @var ApplicationConfig&MockObject */
    private ApplicationConfig $applicationConfig;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->config = $this->createMock(Config::class);
        $this->workingCalendarFactory = $this->createMock(WorkingCalendarFactory::class);
        $this->acl = $this->createMock(Acl::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $this->currentUser = $this->createMock(User::class);
        $this->serviceFactory = $this->createMock(ServiceFactory::class);
        $this->relationQueryHelper = $this->createMock(RelationQueryHelper::class);
        $this->applicationConfig = $this->createMock(ApplicationConfig::class);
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

    /**
     * @param string $id
     * @return User&MockObject
     */
    private function createUserMock(string $id): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);

        return $user;
    }

    /**
     * @param array<string, ?User> $userMap
     */
    private function stubUserRepository(array $userMap): void
    {
        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getById')
            ->willReturnCallback(static fn (string $id): ?User => $userMap[$id] ?? null);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($repo);
    }

    /**
     * Stubs union query building & execution for Service::fetchInternal().
     *
     * @param array<int, array<string, mixed>> $rows
     * @param string[] $queriedScopes Captured scopes passed to selectBuilderFactory
     */
    private function stubCalendarQueryExecution(array $rows, array &$queriedScopes = []): void
    {
        $this->serviceFactory->method('checkExists')->willReturn(false);

        $seed = $this->createMock(Entity::class);
        $seed->method('hasAttribute')->willReturn(true);
        $this->entityManager->method('getNewEntity')->willReturn($seed);

        $this->selectBuilderFactory->method('create')->willReturnCallback(
            function () use (&$queriedScopes): SelectBuilder {
                $selectBuilder = $this->createMock(SelectBuilder::class);

                $selectBuilder->method('from')->willReturnCallback(
                    function (string $scope) use ($selectBuilder, &$queriedScopes): SelectBuilder {
                        $queriedScopes[] = $scope;

                        return $selectBuilder;
                    }
                );
                $selectBuilder->method('withStrictAccessControl')->willReturnSelf();

                $ormSelectBuilder = $this->createMock(OrmSelectBuilder::class);
                $ormSelectBuilder->method('select')->willReturnSelf();
                $ormSelectBuilder->method('leftJoin')->willReturnSelf();
                $ormSelectBuilder->method('where')->willReturnSelf();
                $ormSelectBuilder->method('build')->willReturn(Select::fromRaw([]));

                $selectBuilder->method('buildQueryBuilder')->willReturn($ormSelectBuilder);

                return $selectBuilder;
            }
        );

        $unionBuilder = $this->createMock(UnionBuilder::class);
        $unionBuilder->method('query')->willReturnSelf();
        $unionQuery = Union::fromRaw(['queries' => [Select::fromRaw([])]]);
        $unionBuilder->method('build')->willReturn($unionQuery);

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('union')->willReturn($unionBuilder);
        $this->entityManager->method('getQueryBuilder')->willReturn($queryBuilder);

        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn($rows);

        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->with($unionQuery)->willReturn($sth);
        $this->entityManager->method('getQueryExecutor')->willReturn($executor);
    }

    /**
     * @param array<string, ?string> $queryParams
     * @return Request&MockObject
     */
    private function createRequestMock(array $queryParams): Request
    {
        $request = $this->createMock(Request::class);
        $request->method('getQueryParam')
            ->willReturnCallback(static fn (string $name): ?string => $queryParams[$name] ?? null);

        return $request;
    }

    // -------------------------------------------------------------------------
    // Requirement 1: Service::fetchInternal()
    // -------------------------------------------------------------------------

    public function testFetchEnforcesReadActionOnScopeAcl(): void
    {
        $user = $this->createUserMock('user-1');
        $this->stubUserRepository(['user-1' => $user]);

        $this->acl->method('checkUserPermission')
            ->with($user, Permission::USER_CALENDAR)
            ->willReturn(true);

        $this->config->method('get')
            ->willReturnMap([
                ['calendarEntityList', [], [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE]],
            ]);

        $this->metadata->method('get')->willReturnCallback(
            static function (array $path): mixed {
                if ($path === ['scopes', Meeting::ENTITY_TYPE, 'calendar']) {
                    return true;
                }
                if ($path === ['scopes', Call::ENTITY_TYPE, 'calendar']) {
                    return true;
                }

                return null;
            }
        );

        // Meeting scope is enabled (action=null => true) but READ is denied (action=read => false).
        // Call scope allows READ.
        $checkScopeCalls = [];
        $this->acl->method('checkScope')->willReturnCallback(
            static function (string $scope, ?string $action = null) use (&$checkScopeCalls): bool {
                $checkScopeCalls[] = [$scope, $action];

                if ($scope === Meeting::ENTITY_TYPE) {
                    return $action === null;
                }

                if ($scope === Call::ENTITY_TYPE) {
                    return true;
                }

                return false;
            }
        );

        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $queriedScopes = [];
        $this->stubCalendarQueryExecution(
            [
                [
                    'scope' => Call::ENTITY_TYPE,
                    'id' => 'call-1',
                    'name' => 'Visible Call',
                    'dateStart' => '2026-06-01 10:00:00',
                    'dateEnd' => '2026-06-01 11:00:00',
                    'status' => 'Planned',
                ],
            ],
            $queriedScopes
        );

        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        );

        $items = $this->createService()->fetch('user-1', $params);

        $this->assertSame(
            [
                [Meeting::ENTITY_TYPE, Table::ACTION_READ],
                [Call::ENTITY_TYPE, Table::ACTION_READ],
            ],
            $checkScopeCalls
        );
        $this->assertSame([Call::ENTITY_TYPE], $queriedScopes);
        $this->assertCount(1, $items);
        $this->assertInstanceOf(Event::class, $items[0]);
        $this->assertSame('call-1', $items[0]->getId());
    }

    public function testFetchStripsReadForbiddenAttributesAndPreservesStructuralAttributes(): void
    {
        $user = $this->createUserMock('user-1');
        $this->stubUserRepository(['user-1' => $user]);

        $this->acl->method('checkUserPermission')
            ->with($user, Permission::USER_CALENDAR)
            ->willReturn(true);

        $this->config->method('get')
            ->willReturnMap([
                ['calendarEntityList', [], [Meeting::ENTITY_TYPE]],
            ]);

        $this->metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['scopes', Meeting::ENTITY_TYPE, 'calendar'] ? true : null
        );

        $this->acl->method('checkScope')
            ->with(Meeting::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        // Even if structural attributes appear in the forbidden list, they MUST be preserved;
        // non-structural read-forbidden attributes MUST be stripped.
        $this->acl->expects($this->once())
            ->method('getScopeForbiddenAttributeList')
            ->with(Meeting::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn([
                'name',
                'status',
                'description',
                'parentId',
                'parentName',
                'parentType',
                'assignedUserId',
                'assignedUserName',
                'id',
                'scope',
                'dateStart',
                'dateEnd',
                'isAllDay',
            ]);

        $this->stubCalendarQueryExecution([
            [
                'scope' => Meeting::ENTITY_TYPE,
                'id' => 'meeting-1',
                'name' => 'Secret M&A Discussion',
                'dateStart' => '2026-06-01 09:00:00',
                'dateEnd' => '2026-06-01 10:00:00',
                'isAllDay' => false,
                'status' => 'Planned',
                'description' => 'Top secret notes',
                'parentId' => 'acc-1',
                'parentName' => 'Secret Client',
                'parentType' => 'Account',
                'assignedUserId' => 'user-1',
                'assignedUserName' => 'Alice',
                'createdAt' => '2026-05-01 00:00:00',
            ],
        ]);

        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        );

        $items = $this->createService()->fetch('user-1', $params);

        $this->assertCount(1, $items);
        $this->assertInstanceOf(Event::class, $items[0]);

        $raw = $items[0]->getRaw();
        $attrs = $items[0]->getAttributes();

        // Required structural attributes are preserved
        $this->assertSame('meeting-1', $raw->id);
        $this->assertSame(Meeting::ENTITY_TYPE, $raw->scope);
        $this->assertSame('2026-06-01 09:00:00', $raw->dateStart);
        $this->assertSame('2026-06-01 10:00:00', $raw->dateEnd);
        $this->assertFalse($raw->isAllDay);
        // Non-forbidden attributes are preserved
        $this->assertSame('2026-05-01 00:00:00', $raw->createdAt);

        // Read-forbidden fields are stripped
        foreach (['name', 'status', 'description', 'parentId', 'parentName', 'parentType', 'assignedUserId', 'assignedUserName'] as $forbidden) {
            $this->assertObjectNotHasProperty($forbidden, $raw, "Raw output leaked forbidden attribute '$forbidden'");
            $this->assertArrayNotHasKey($forbidden, $attrs, "Event attributes leaked forbidden attribute '$forbidden'");
        }
    }

    public function testFetchCachesForbiddenAttributeListPerScopePerCall(): void
    {
        $user = $this->createUserMock('user-1');
        $this->stubUserRepository(['user-1' => $user]);

        $this->acl->method('checkUserPermission')->willReturn(true);
        $this->config->method('get')->willReturnMap([
            ['calendarEntityList', [], [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE]],
        ]);
        $this->metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => in_array($path, [
                ['scopes', Meeting::ENTITY_TYPE, 'calendar'],
                ['scopes', Call::ENTITY_TYPE, 'calendar'],
            ], true) ? true : null
        );
        $this->acl->method('checkScope')->willReturn(true);

        $callsByScope = [];
        $this->acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static function (string $scope, string $action) use (&$callsByScope): array {
                $callsByScope[$scope] = ($callsByScope[$scope] ?? 0) + 1;

                return $scope === Meeting::ENTITY_TYPE ? ['name', 'description'] : ['status'];
            }
        );

        $this->stubCalendarQueryExecution([
            [
                'scope' => Meeting::ENTITY_TYPE,
                'id' => 'm1',
                'name' => 'Secret 1',
                'description' => 'Desc 1',
                'dateStart' => '2026-06-01 09:00:00',
                'dateEnd' => '2026-06-01 10:00:00',
                'status' => 'Planned',
            ],
            [
                'scope' => Meeting::ENTITY_TYPE,
                'id' => 'm2',
                'name' => 'Secret 2',
                'description' => 'Desc 2',
                'dateStart' => '2026-06-01 10:00:00',
                'dateEnd' => '2026-06-01 11:00:00',
                'status' => 'Planned',
            ],
            [
                'scope' => Call::ENTITY_TYPE,
                'id' => 'c1',
                'name' => 'Public Call 1',
                'dateStart' => '2026-06-01 11:00:00',
                'dateEnd' => '2026-06-01 12:00:00',
                'status' => 'Held',
            ],
            [
                'scope' => Call::ENTITY_TYPE,
                'id' => 'c2',
                'name' => 'Public Call 2',
                'dateStart' => '2026-06-01 12:00:00',
                'dateEnd' => '2026-06-01 13:00:00',
                'status' => 'Planned',
            ],
        ]);

        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        );

        $items = $this->createService()->fetch('user-1', $params);

        // Zero N+1: called once per scope despite 2 rows per scope
        $this->assertSame([Meeting::ENTITY_TYPE => 1, Call::ENTITY_TYPE => 1], $callsByScope);
        $this->assertCount(4, $items);

        $this->assertObjectNotHasProperty('name', $items[0]->getRaw());
        $this->assertObjectNotHasProperty('description', $items[1]->getRaw());
        $this->assertSame('Planned', $items[0]->getRaw()->status);
        $this->assertObjectNotHasProperty('status', $items[2]->getRaw());
        $this->assertSame('Public Call 2', $items[3]->getRaw()->name);
    }

    public function testFetchBusyRangesSkipsForbiddenAttributeStrippingSoCanceledStatusStillFiltered(): void
    {
        $user = $this->createUserMock('user-1');

        $this->config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'calendarEntityList' => [Meeting::ENTITY_TYPE],
                'busyRangesEntityList' => [Meeting::ENTITY_TYPE],
                default => $default,
            }
        );
        $this->metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => match ($path) {
                ['scopes', Meeting::ENTITY_TYPE, 'calendar'] => true,
                ['scopes', Meeting::ENTITY_TYPE, 'canceledStatusList'] => ['Not Held'],
                default => null,
            }
        );
        $this->acl->method('tryCheck')->willReturn(true);
        // Must NOT call getScopeForbiddenAttributeList when skipAcl is true
        $this->acl->expects($this->never())->method('getScopeForbiddenAttributeList');

        $this->stubCalendarQueryExecution([
            [
                'scope' => Meeting::ENTITY_TYPE,
                'id' => 'canceled-1',
                'dateStart' => '2026-06-01 09:00:00',
                'dateEnd' => '2026-06-01 10:00:00',
                'status' => 'Not Held',
            ],
            [
                'scope' => Meeting::ENTITY_TYPE,
                'id' => 'active-1',
                'dateStart' => '2026-06-01 11:00:00',
                'dateEnd' => '2026-06-01 12:00:00',
                'status' => 'Planned',
            ],
        ]);

        $from = DateTimeField::fromString('2026-06-01 00:00:00');
        $to = DateTimeField::fromString('2026-06-02 00:00:00');

        $ranges = $this->createService()->fetchBusyRanges(
            $user,
            new FetchBusyParams(from: $from, to: $to, accessCheck: false),
            FetchParams::create($from, $to)
        );

        $this->assertCount(1, $ranges);
        $this->assertSame('2026-06-01 11:00:00', $ranges[0]->getStart()->toString());
        $this->assertSame('2026-06-01 12:00:00', $ranges[0]->getEnd()->toString());
    }

    // -------------------------------------------------------------------------
    // Requirement 2: fetchTimelineForUsers() and fetchForUsers() missing users
    // -------------------------------------------------------------------------

    public function testFetchTimelineForUsersSkipsMissingAndForbiddenUsersCleanly(): void
    {
        $validUser = $this->createUserMock('valid-user');
        $forbiddenUser = $this->createUserMock('forbidden-user');

        $this->stubUserRepository([
            'valid-user' => $validUser,
            'forbidden-user' => $forbiddenUser,
        ]);

        $this->acl->method('checkUserPermission')
            ->willReturnCallback(static fn (User $u): bool => $u->getId() === 'valid-user');

        $this->config->method('get')->willReturnCallback(
            static function (string $key, mixed $default = null): mixed {
                return match ($key) {
                    'calendarEntityList' => [Meeting::ENTITY_TYPE],
                    'busyRangesEntityList' => [Meeting::ENTITY_TYPE],
                    default => $default,
                };
            }
        );

        $this->metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['scopes', Meeting::ENTITY_TYPE, 'calendar'] ? true : null
        );
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $workingCalendar = $this->createMock(UserCalendar::class);
        $workingCalendar->method('isAvailable')->willReturn(false);
        $this->workingCalendarFactory->method('createForUser')->willReturn($workingCalendar);

        $this->stubCalendarQueryExecution([
            [
                'scope' => Meeting::ENTITY_TYPE,
                'id' => 'm1',
                'name' => 'Team Sync',
                'dateStart' => '2026-06-01 09:00:00',
                'dateEnd' => '2026-06-01 10:00:00',
                'status' => 'Planned',
            ],
        ]);

        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        );

        $result = $this->createService()->fetchTimelineForUsers(
            ['missing-user', 'valid-user', 'forbidden-user'],
            $params
        );

        $this->assertArrayNotHasKey('missing-user', $result);
        $this->assertArrayNotHasKey('forbidden-user', $result);
        $this->assertArrayHasKey('valid-user', $result);
        $this->assertCount(1, $result['valid-user']);
        $this->assertInstanceOf(Event::class, $result['valid-user'][0]);
        $this->assertSame('m1', $result['valid-user'][0]->getId());
    }

    public function testFetchForUsersSkipsMissingAndForbiddenUsersCleanly(): void
    {
        $validUser = $this->createUserMock('valid-user');
        $forbiddenUser = $this->createUserMock('forbidden-user');

        $this->stubUserRepository([
            'valid-user' => $validUser,
            'forbidden-user' => $forbiddenUser,
        ]);

        $this->acl->method('checkUserPermission')
            ->willReturnCallback(static fn (User $u): bool => $u->getId() === 'valid-user');

        $this->config->method('get')->willReturnMap([
            ['calendarEntityList', [], [Meeting::ENTITY_TYPE]],
        ]);
        $this->metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['scopes', Meeting::ENTITY_TYPE, 'calendar'] ? true : null
        );
        $this->acl->method('checkScope')->willReturn(true);
        $this->acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $this->stubCalendarQueryExecution([
            [
                'scope' => Meeting::ENTITY_TYPE,
                'id' => 'm1',
                'name' => 'Review',
                'dateStart' => '2026-06-01 09:00:00',
                'dateEnd' => '2026-06-01 10:00:00',
                'status' => 'Planned',
            ],
        ]);

        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        );

        $items = $this->createService()->fetchForUsers(
            ['missing-user', 'valid-user', 'forbidden-user'],
            $params
        );

        $this->assertCount(1, $items);
        $this->assertInstanceOf(Event::class, $items[0]);
        $this->assertSame('valid-user', $items[0]->getAttribute('userId'));
    }

    public function testSingleUserFetchStillThrowsNotFoundForMissingUser(): void
    {
        $this->stubUserRepository([]);

        $params = FetchParams::create(
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        );

        $this->expectException(NotFound::class);

        $this->createService()->fetch('missing-user', $params);
    }

    // -------------------------------------------------------------------------
    // Requirement 3: Service::fetchBusyRanges() ignore map & interval merge
    // -------------------------------------------------------------------------

    public function testFetchBusyRangesCompositeIgnorePreventsCrossEntityCollision(): void
    {
        $user = $this->createUserMock('user-1');

        $this->config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'calendarEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
                'busyRangesEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
                default => $default,
            }
        );
        $this->metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => match ($path) {
                ['scopes', Meeting::ENTITY_TYPE, 'calendar'] => true,
                ['scopes', Call::ENTITY_TYPE, 'calendar'] => true,
                default => null,
            }
        );
        $this->acl->method('tryCheck')->willReturn(true);

        // Both a Meeting and a Call share the same record ID 'same-id-1'
        $this->stubCalendarQueryExecution([
            [
                'scope' => Meeting::ENTITY_TYPE,
                'id' => 'same-id-1',
                'name' => 'Ignored Meeting',
                'dateStart' => '2026-06-01 09:00:00',
                'dateEnd' => '2026-06-01 10:00:00',
                'status' => 'Planned',
            ],
            [
                'scope' => Call::ENTITY_TYPE,
                'id' => 'same-id-1',
                'name' => 'Active Call With Same ID',
                'dateStart' => '2026-06-01 11:00:00',
                'dateEnd' => '2026-06-01 12:00:00',
                'status' => 'Planned',
            ],
        ]);

        $ignoreEvent = new Event(
            DateTimeField::fromString('2026-06-01 09:00:00'),
            DateTimeField::fromString('2026-06-01 10:00:00'),
            Meeting::ENTITY_TYPE,
            ['id' => 'same-id-1']
        );

        $from = DateTimeField::fromString('2026-06-01 00:00:00');
        $to = DateTimeField::fromString('2026-06-02 00:00:00');

        $ranges = $this->createService()->fetchBusyRanges(
            $user,
            new FetchBusyParams(from: $from, to: $to, accessCheck: false, ignoreEventList: [$ignoreEvent]),
            FetchParams::create($from, $to)
        );

        $this->assertCount(1, $ranges);
        $this->assertInstanceOf(BusyRange::class, $ranges[0]);
        $this->assertSame('2026-06-01 11:00:00', $ranges[0]->getStart()->toString());
        $this->assertSame('2026-06-01 12:00:00', $ranges[0]->getEnd()->toString());
    }

    public function testFetchBusyRangesIgnoreBackwardsCompatibleWithoutEntityType(): void
    {
        $user = $this->createUserMock('user-1');

        $this->config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'calendarEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
                'busyRangesEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
                default => $default,
            }
        );
        $this->metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => match ($path) {
                ['scopes', Meeting::ENTITY_TYPE, 'calendar'] => true,
                ['scopes', Call::ENTITY_TYPE, 'calendar'] => true,
                default => null,
            }
        );
        $this->acl->method('tryCheck')->willReturn(true);

        $this->stubCalendarQueryExecution([
            [
                'scope' => Meeting::ENTITY_TYPE,
                'id' => 'legacy-1',
                'dateStart' => '2026-06-01 09:00:00',
                'dateEnd' => '2026-06-01 10:00:00',
                'status' => 'Planned',
            ],
            [
                'scope' => Call::ENTITY_TYPE,
                'id' => 'keep-2',
                'dateStart' => '2026-06-01 11:00:00',
                'dateEnd' => '2026-06-01 12:00:00',
                'status' => 'Planned',
            ],
        ]);

        // Legacy ignore entry omitting entityType (empty string)
        $ignoreEvent = new Event(null, null, '', ['id' => 'legacy-1']);

        $from = DateTimeField::fromString('2026-06-01 00:00:00');
        $to = DateTimeField::fromString('2026-06-02 00:00:00');

        $ranges = $this->createService()->fetchBusyRanges(
            $user,
            new FetchBusyParams(from: $from, to: $to, accessCheck: false, ignoreEventList: [$ignoreEvent]),
            FetchParams::create($from, $to)
        );

        $this->assertCount(1, $ranges);
        $this->assertSame('2026-06-01 11:00:00', $ranges[0]->getStart()->toString());
        $this->assertSame('2026-06-01 12:00:00', $ranges[0]->getEnd()->toString());
    }

    public function testFetchBusyRangesSortsAndMergesOverlappingAdjacentNestedAndBridgingIntervals(): void
    {
        $user = $this->createUserMock('user-1');

        $this->config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'calendarEntityList' => [Meeting::ENTITY_TYPE],
                'busyRangesEntityList' => [Meeting::ENTITY_TYPE],
                default => $default,
            }
        );
        $this->metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['scopes', Meeting::ENTITY_TYPE, 'calendar'] ? true : null
        );
        $this->acl->method('tryCheck')->willReturn(true);

        // Intentionally unsorted with:
        // - bridging interval (09:30-11:30 linking 09:00-10:00 and 11:00-12:00)
        // - strictly nested interval (10:00-10:30)
        // - adjacent interval (12:00-13:00 touching 11:00-12:00)
        // - duplicate interval (14:00-15:00 twice)
        $this->stubCalendarQueryExecution([
            ['scope' => Meeting::ENTITY_TYPE, 'id' => 'e1', 'dateStart' => '2026-06-01 14:00:00', 'dateEnd' => '2026-06-01 15:00:00', 'status' => 'Planned'],
            ['scope' => Meeting::ENTITY_TYPE, 'id' => 'e2', 'dateStart' => '2026-06-01 09:00:00', 'dateEnd' => '2026-06-01 10:00:00', 'status' => 'Planned'],
            ['scope' => Meeting::ENTITY_TYPE, 'id' => 'e3', 'dateStart' => '2026-06-01 11:00:00', 'dateEnd' => '2026-06-01 12:00:00', 'status' => 'Planned'],
            ['scope' => Meeting::ENTITY_TYPE, 'id' => 'e4', 'dateStart' => '2026-06-01 09:30:00', 'dateEnd' => '2026-06-01 11:30:00', 'status' => 'Planned'],
            ['scope' => Meeting::ENTITY_TYPE, 'id' => 'e5', 'dateStart' => '2026-06-01 10:00:00', 'dateEnd' => '2026-06-01 10:30:00', 'status' => 'Planned'],
            ['scope' => Meeting::ENTITY_TYPE, 'id' => 'e6', 'dateStart' => '2026-06-01 12:00:00', 'dateEnd' => '2026-06-01 13:00:00', 'status' => 'Planned'],
            ['scope' => Meeting::ENTITY_TYPE, 'id' => 'e7', 'dateStart' => '2026-06-01 14:00:00', 'dateEnd' => '2026-06-01 15:00:00', 'status' => 'Planned'],
        ]);

        $from = DateTimeField::fromString('2026-06-01 00:00:00');
        $to = DateTimeField::fromString('2026-06-02 00:00:00');

        $ranges = $this->createService()->fetchBusyRanges(
            $user,
            new FetchBusyParams(from: $from, to: $to, accessCheck: false),
            FetchParams::create($from, $to)
        );

        $this->assertCount(2, $ranges);
        $this->assertSame('2026-06-01 09:00:00', $ranges[0]->getStart()->toString());
        $this->assertSame('2026-06-01 13:00:00', $ranges[0]->getEnd()->toString());
        $this->assertSame('2026-06-01 14:00:00', $ranges[1]->getStart()->toString());
        $this->assertSame('2026-06-01 15:00:00', $ranges[1]->getEnd()->toString());
    }

    public function testFetchBusyRangesMergesAccuratelyAcrossDstFallBackEdge(): void
    {
        $user = $this->createUserMock('user-1');

        $this->config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'calendarEntityList' => [Meeting::ENTITY_TYPE],
                'busyRangesEntityList' => [Meeting::ENTITY_TYPE],
                default => $default,
            }
        );
        $this->metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['scopes', Meeting::ENTITY_TYPE, 'calendar'] ? true : null
        );
        $this->acl->method('tryCheck')->willReturn(true);

        // America/New_York DST fall-back on 2025-11-02:
        // Event B (01:30 EST - 02:30 EST = 06:30 UTC - 07:30 UTC) appears BEFORE
        // Event A (01:30 EDT - 01:30 EST = 05:30 UTC - 06:30 UTC) — adjacent across DST transition!
        $edtStart = (new DateTimeImmutable('2025-11-02T01:30:00-04:00'))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $estStart = (new DateTimeImmutable('2025-11-02T01:30:00-05:00'))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $estEnd = (new DateTimeImmutable('2025-11-02T02:30:00-05:00'))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        $this->stubCalendarQueryExecution([
            ['scope' => Meeting::ENTITY_TYPE, 'id' => 'dst-2', 'dateStart' => $estStart, 'dateEnd' => $estEnd, 'status' => 'Planned'],
            ['scope' => Meeting::ENTITY_TYPE, 'id' => 'dst-1', 'dateStart' => $edtStart, 'dateEnd' => $estStart, 'status' => 'Planned'],
        ]);

        $from = DateTimeField::fromString('2025-11-02 00:00:00');
        $to = DateTimeField::fromString('2025-11-03 00:00:00');

        $ranges = $this->createService()->fetchBusyRanges(
            $user,
            new FetchBusyParams(from: $from, to: $to, accessCheck: false),
            FetchParams::create($from, $to)
        );

        $this->assertCount(1, $ranges);
        $this->assertSame('2025-11-02 05:30:00', $ranges[0]->getStart()->toString());
        $this->assertSame('2025-11-02 07:30:00', $ranges[0]->getEnd()->toString());
        $this->assertSame(7200, $ranges[0]->getEnd()->toTimestamp() - $ranges[0]->getStart()->toTimestamp());
    }

    // -------------------------------------------------------------------------
    // Requirement 4: Service::fetchBusyRangesForUsers()
    // -------------------------------------------------------------------------

    public function testFetchBusyRangesForUsersRejectsNonCalendarEntityType(): void
    {
        $this->config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'calendarEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
                'busyRangesEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
                default => $default,
            }
        );

        // Even if user has full access to Account, Account is NOT in calendarEntityList
        $this->acl->method('check')->with('Account')->willReturn(true);
        $this->acl->method('tryCheck')->with('Account', Table::ACTION_READ)->willReturn(true);

        $this->expectException(Forbidden::class);

        $this->createService()->fetchBusyRangesForUsers(
            ['user-1'],
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00'),
            'Account'
        );
    }

    public function testFetchBusyRangesForUsersRequiresReadAclOnEntityType(): void
    {
        $this->config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'calendarEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
                'busyRangesEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
                default => $default,
            }
        );

        // Scope enabled, but both READ and CREATE actions denied
        $this->acl->method('check')->with(Meeting::ENTITY_TYPE)->willReturn(true);
        $this->acl->expects($this->exactly(2))
            ->method('tryCheck')
            ->willReturnCallback(
                static fn (string $scope, ?string $action = null): bool => false
            );

        $this->expectException(Forbidden::class);

        $this->createService()->fetchBusyRangesForUsers(
            ['user-1'],
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00'),
            Meeting::ENTITY_TYPE
        );
    }

    public function testFetchBusyRangesForUsersChecksAccessBeforeWorkingCalendarFactory(): void
    {
        $unauthorizedUser = $this->createUserMock('secret-user');
        $this->stubUserRepository(['secret-user' => $unauthorizedUser]);

        $this->config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'calendarEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
                'busyRangesEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
                'busyRangesMaxRange' => 20,
                default => $default,
            }
        );

        $this->acl->method('check')
            ->with('Calendar')
            ->willReturn(true);

        $this->acl->method('checkUserPermission')
            ->with($unauthorizedUser, Permission::USER_CALENDAR)
            ->willReturn(false);

        // Working calendar MUST NEVER be created/queried for an unauthorized user
        $this->workingCalendarFactory->expects($this->never())->method('createForUser');

        // Test BOTH short range (<= 20 days) and long range (> 20 days where $toReturn = false!)
        $shortResult = $this->createService()->fetchBusyRangesForUsers(
            ['secret-user'],
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-05 00:00:00')
        );
        $this->assertSame([], $shortResult);

        $longResult = $this->createService()->fetchBusyRangesForUsers(
            ['secret-user'],
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-07-15 00:00:00')
        );
        $this->assertSame([], $longResult);
    }

    // -------------------------------------------------------------------------
    // Requirement 5: Api/GetCalendar.php
    // -------------------------------------------------------------------------

    public function testGetCalendarMalformedDateThrowsBadRequest(): void
    {
        $service = $this->createMock(Service::class);
        $this->acl->method('check')->with('Calendar')->willReturn(true);

        $action = new GetCalendar($service, $this->acl, $this->currentUser);
        $request = $this->createRequestMock([
            'from' => 'not-a-valid-date',
            'to' => '2026-06-02 00:00:00',
        ]);

        $this->expectException(BadRequest::class);

        $action->process($request);
    }

    public function testGetCalendarInvertedRangeThrowsBadRequest(): void
    {
        $service = $this->createMock(Service::class);
        $this->acl->method('check')->with('Calendar')->willReturn(true);

        $action = new GetCalendar($service, $this->acl, $this->currentUser);
        $request = $this->createRequestMock([
            'from' => '2026-06-10 00:00:00',
            'to' => '2026-06-01 00:00:00',
        ]);

        $this->expectException(BadRequest::class);

        $action->process($request);
    }

    public function testGetCalendarRangeExceedingMaxThrowsForbidden(): void
    {
        $service = $this->createMock(Service::class);
        $this->acl->method('check')->with('Calendar')->willReturn(true);

        $action = new GetCalendar($service, $this->acl, $this->currentUser);
        $request = $this->createRequestMock([
            'from' => '2026-01-01 00:00:00',
            'to' => '2026-05-04 00:00:01', // 123 days + 1 second
        ]);

        $this->expectException(Forbidden::class);

        $action->process($request);
    }

    public function testGetCalendarAllowsExactlyMaxRange(): void
    {
        $this->acl->method('check')->with('Calendar')->willReturn(true);
        $this->currentUser->method('getId')->willReturn('user-1');

        $service = $this->createMock(Service::class);
        $service->expects($this->once())
            ->method('fetch')
            ->with(
                'user-1',
                $this->callback(
                    static fn (FetchParams $p): bool =>
                        $p->getFrom()->toString() === '2026-01-01 00:00:00' &&
                        $p->getTo()->toString() === '2026-05-04 00:00:00'
                )
            )
            ->willReturn([]);

        $action = new GetCalendar($service, $this->acl, $this->currentUser);
        $response = $action->process($this->createRequestMock([
            'from' => '2026-01-01 00:00:00',
            'to' => '2026-05-04 00:00:00', // exactly 123 days
        ]));

        $this->assertSame('[]', (string) $response->getBody());
    }

    // -------------------------------------------------------------------------
    // Requirement 5: Api/GetTimeline.php
    // -------------------------------------------------------------------------

    public function testGetTimelineMalformedDateThrowsBadRequest(): void
    {
        $service = $this->createMock(Service::class);
        $this->acl->method('check')->with('Calendar')->willReturn(true);

        $action = new GetTimeline($service, $this->acl);
        $request = $this->createRequestMock([
            'from' => '2026-99-99 00:00',
            'to' => '2026-06-02 00:00',
            'userId' => 'user-1',
        ]);

        $this->expectException(BadRequest::class);

        $action->process($request);
    }

    public function testGetTimelineInvertedRangeThrowsBadRequest(): void
    {
        $service = $this->createMock(Service::class);
        $this->acl->method('check')->with('Calendar')->willReturn(true);

        $action = new GetTimeline($service, $this->acl);
        $request = $this->createRequestMock([
            'from' => '2026-06-10 12:00',
            'to' => '2026-06-01 12:00',
            'userId' => 'user-1',
        ]);

        $this->expectException(BadRequest::class);

        $action->process($request);
    }

    public function testGetTimelineRangeExceedingMaxThrowsForbidden(): void
    {
        $service = $this->createMock(Service::class);
        $this->acl->method('check')->with('Calendar')->willReturn(true);

        $action = new GetTimeline($service, $this->acl);
        $request = $this->createRequestMock([
            'from' => '2026-01-01 00:00',
            'to' => '2026-05-05 00:00', // 124 days
            'userId' => 'user-1',
        ]);

        $this->expectException(Forbidden::class);

        $action->process($request);
    }

    public function testGetTimelineAcceptsBothMinutesAndSecondsPrecision(): void
    {
        $this->acl->method('check')->with('Calendar')->willReturn(true);

        $captured = [];
        $service = $this->createMock(Service::class);
        $service->expects($this->exactly(2))
            ->method('fetchTimelineForUsers')
            ->willReturnCallback(static function (array $userIdList, FetchParams $params) use (&$captured): array {
                $captured[] = [$params->getFrom()->toString(), $params->getTo()->toString()];

                return [];
            });

        $action = new GetTimeline($service, $this->acl);

        // Format 1: HH:mm (legacy frontend format)
        $action->process($this->createRequestMock([
            'from' => '2026-06-01 09:30',
            'to' => '2026-06-02 17:45',
            'userId' => 'user-1',
        ]));

        // Format 2: HH:mm:ss (must NOT double-append ':00')
        $action->process($this->createRequestMock([
            'from' => '2026-06-01 09:30:15',
            'to' => '2026-06-02 17:45:30',
            'userId' => 'user-1',
        ]));

        $this->assertSame(
            [
                ['2026-06-01 09:30:00', '2026-06-02 17:45:00'],
                ['2026-06-01 09:30:15', '2026-06-02 17:45:30'],
            ],
            $captured
        );
    }

    // -------------------------------------------------------------------------
    // Requirement 5: Api/GetBusyRanges.php
    // -------------------------------------------------------------------------

    public function testGetBusyRangesRejectsPortalUserAndUnauthorizedCallerWithoutCalendarOrCalendarEntityRead(): void
    {
        // Case 1: Portal user rejected directly by GetBusyRanges before calling Service.
        $serviceMock = $this->createMock(Service::class);
        $serviceMock->expects($this->never())->method('fetchBusyRangesForUsers');

        $portalUser = $this->createMock(User::class);
        $portalUser->method('isPortal')->willReturn(true);

        $portalAction = new GetBusyRanges($serviceMock, $portalUser);
        $caughtPortal = false;
        try {
            $portalAction->process($this->createRequestMock([
                'from' => '2026-06-01 00:00:00',
                'to' => '2026-06-02 00:00:00',
                'userIdList' => 'user-1',
            ]));
        } catch (Forbidden) {
            $caughtPortal = true;
        }
        $this->assertTrue($caughtPortal, 'Portal user must be rejected with Forbidden.');

        // Case 2: Non-portal caller without Calendar scope or any calendar entity READ/CREATE access.
        $this->acl->method('check')->with('Calendar')->willReturn(false);
        $this->config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'calendarEntityList', 'busyRangesEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
                default => $default,
            }
        );
        $this->metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => in_array($path, [
                ['scopes', Meeting::ENTITY_TYPE, 'calendar'],
                ['scopes', Call::ENTITY_TYPE, 'calendar'],
            ], true) ? true : null
        );
        $this->acl->method('tryCheck')->willReturn(false);
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $action = new GetBusyRanges($this->createService(), $this->currentUser);
        $request = $this->createRequestMock([
            'from' => '2026-06-01 00:00:00',
            'to' => '2026-06-02 00:00:00',
            'userIdList' => 'user-1',
        ]);

        $this->expectException(Forbidden::class);

        $action->process($request);
    }

    public function testGetBusyRangesAllowsCallerWithValidCalendarEntityReadWithoutCalendarScope(): void
    {
        $u1 = $this->createUserMock('user-1');
        $u2 = $this->createUserMock('user-2');
        $this->stubUserRepository(['user-1' => $u1, 'user-2' => $u2]);

        $this->acl->method('check')->with('Calendar')->willReturn(false);
        $this->acl->method('checkUserPermission')->willReturn(true);
        $this->config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'calendarEntityList', 'busyRangesEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
                'busyRangesMaxRange' => 20,
                default => $default,
            }
        );
        $this->metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['scopes', Meeting::ENTITY_TYPE, 'calendar'] ? true : null
        );
        $this->acl->method('tryCheck')
            ->willReturnCallback(
                static fn (string $scope, ?string $action = null): bool =>
                    $scope === Meeting::ENTITY_TYPE && $action === Table::ACTION_READ
            );

        $workingCalendar = $this->createMock(UserCalendar::class);
        $workingCalendar->method('isAvailable')->willReturn(false);
        $this->workingCalendarFactory->method('createForUser')->willReturn($workingCalendar);
        $this->stubCalendarQueryExecution([]);

        $action = new GetBusyRanges($this->createService(), $this->currentUser);
        $response = $action->process($this->createRequestMock([
            'from' => '2026-06-01 00:00:00',
            'to' => '2026-06-02 00:00:00',
            'userIdList' => 'user-1,user-2,user-1',
            'entityType' => Meeting::ENTITY_TYPE,
        ]));

        $this->assertSame('{"user-1":[],"user-2":[]}', (string) $response->getBody());
    }

    public function testGetBusyRangesAllowsCallerWithoutEntityTypeWhenCalendarEntityReadable(): void
    {
        $u1 = $this->createUserMock('user-1');
        $this->stubUserRepository(['user-1' => $u1]);

        $this->acl->method('check')->with('Calendar')->willReturn(false);
        $this->acl->method('checkUserPermission')->willReturn(true);
        $this->config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'calendarEntityList', 'busyRangesEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
                'busyRangesMaxRange' => 20,
                default => $default,
            }
        );
        $this->metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['scopes', Call::ENTITY_TYPE, 'calendar'] ? true : null
        );
        $this->acl->method('tryCheck')
            ->willReturnCallback(
                static fn (string $scope, ?string $action = null): bool =>
                    $scope === Call::ENTITY_TYPE && $action === Table::ACTION_READ
            );

        $workingCalendar = $this->createMock(UserCalendar::class);
        $workingCalendar->method('isAvailable')->willReturn(false);
        $this->workingCalendarFactory->method('createForUser')->willReturn($workingCalendar);
        $this->stubCalendarQueryExecution([]);

        $action = new GetBusyRanges($this->createService(), $this->currentUser);
        $response = $action->process($this->createRequestMock([
            'from' => '2026-06-01 00:00:00',
            'to' => '2026-06-02 00:00:00',
            'userIdList' => 'user-1',
        ]));

        $this->assertSame('{"user-1":[]}', (string) $response->getBody());
    }

    public function testGetBusyRangesRejectsNonCalendarEntityTypeWithoutCalendarScope(): void
    {
        $this->acl->method('check')->with('Calendar')->willReturn(false);
        $this->config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'calendarEntityList', 'busyRangesEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
                default => $default,
            }
        );
        $this->metadata->method('get')->willReturn(null);
        $this->acl->method('tryCheck')->willReturn(true);
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $action = new GetBusyRanges($this->createService(), $this->currentUser);

        $this->expectException(Forbidden::class);

        $action->process($this->createRequestMock([
            'from' => '2026-06-01 00:00:00',
            'to' => '2026-06-02 00:00:00',
            'userIdList' => 'user-1',
            'entityType' => 'Account',
        ]));
    }

    public function testGetBusyRangesMalformedDateThrowsBadRequest(): void
    {
        $service = $this->createMock(Service::class);

        $action = new GetBusyRanges($service, $this->currentUser);
        $request = $this->createRequestMock([
            'from' => 'invalid-date',
            'to' => '2026-06-02 00:00:00',
            'userIdList' => 'user-1',
        ]);

        $this->expectException(BadRequest::class);

        $action->process($request);
    }

    public function testGetBusyRangesInvertedRangeThrowsBadRequest(): void
    {
        $service = $this->createMock(Service::class);

        $action = new GetBusyRanges($service, $this->currentUser);
        $request = $this->createRequestMock([
            'from' => '2026-06-10 00:00:00',
            'to' => '2026-06-01 00:00:00',
            'userIdList' => 'user-1',
        ]);

        $this->expectException(BadRequest::class);

        $action->process($request);
    }

    public function testGetBusyRangesRangeExceedingMaxThrowsForbidden(): void
    {
        $service = $this->createMock(Service::class);

        $action = new GetBusyRanges($service, $this->currentUser);
        $request = $this->createRequestMock([
            'from' => '2026-01-01 00:00:00',
            'to' => '2026-05-05 00:00:00', // 124 days > 123 MAX_CALENDAR_RANGE
            'userIdList' => 'user-1',
        ]);

        $this->expectException(Forbidden::class);

        $action->process($request);
    }

    public function testGetBusyRangesRejectsEmptyOrMalformedUserIdListElements(): void
    {
        $service = $this->createMock(Service::class);
        $service->expects($this->never())->method('fetchBusyRangesForUsers');

        $action = new GetBusyRanges($service, $this->currentUser);

        foreach ([',,,', 'user-1,,user-2', '   ', 'user-1,bad/id!'] as $badList) {
            $threw = false;

            try {
                $action->process($this->createRequestMock([
                    'from' => '2026-06-01 00:00:00',
                    'to' => '2026-06-02 00:00:00',
                    'userIdList' => $badList,
                ]));
            } catch (BadRequest) {
                $threw = true;
            }

            $this->assertTrue($threw, "Expected BadRequest for invalid userIdList '$badList'");
        }
    }

    public function testFetchBusyRangesRespectsSkipAclForCreateOnlyActivityScope(): void
    {
        $user = $this->createUserMock('user-b');
        $this->stubUserRepository(['user-b' => $user]);

        $this->acl->method('checkUserPermission')->willReturn(true);
        $this->config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'calendarEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
                'busyRangesEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
                default => $default,
            }
        );
        $this->metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => match ($path) {
                ['scopes', Call::ENTITY_TYPE, 'calendar'] => true,
                ['scopes', Meeting::ENTITY_TYPE, 'calendar'] => true,
                ['scopes', Call::ENTITY_TYPE, 'canceledStatusList'] => ['Not Held'],
                ['scopes', Meeting::ENTITY_TYPE, 'canceledStatusList'] => ['Not Held'],
                default => null,
            }
        );

        // User A has Call: create=yes, read=no -> tryCheck('Call', CREATE)=true, tryCheck('Call', READ)=false
        $this->acl->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool =>
                $scope === Call::ENTITY_TYPE && $action === null
        );
        $this->acl->method('tryCheck')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool =>
                $scope === Call::ENTITY_TYPE && $action === Table::ACTION_CREATE
        );

        $this->stubCalendarQueryExecution([
            [
                'scope' => Call::ENTITY_TYPE,
                'id' => 'call-1',
                'dateStart' => '2026-06-01 10:00:00',
                'dateEnd' => '2026-06-01 11:00:00',
                'status' => 'Planned',
            ],
        ]);

        $from = DateTimeField::fromString('2026-06-01 00:00:00');
        $to = DateTimeField::fromString('2026-06-02 00:00:00');

        $ranges = $this->createService()->fetchBusyRanges(
            $user,
            new FetchBusyParams(from: $from, to: $to),
            FetchParams::create($from, $to)->withScopeList([Call::ENTITY_TYPE])
        );

        $this->assertCount(1, $ranges, 'BusyRanges with skipAcl must include create-only Call scope to prevent double-booking.');
        $this->assertSame('2026-06-01 10:00:00', $ranges[0]->getStart()->toString());
        $this->assertSame('2026-06-01 11:00:00', $ranges[0]->getEnd()->toString());
    }

    public function testFetchPreservesDateStartDateAndDateEndDateWhenDateFieldReadForbidden(): void
    {
        $user = $this->createUserMock('user-1');
        $this->stubUserRepository(['user-1' => $user]);

        $this->acl->method('checkUserPermission')->willReturn(true);
        $this->config->method('get')->willReturnMap([
            ['calendarEntityList', [], [Meeting::ENTITY_TYPE]],
        ]);
        $this->metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['scopes', Meeting::ENTITY_TYPE, 'calendar'] ? true : null
        );
        $this->acl->method('checkScope')->with(Meeting::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $this->acl->method('getScopeForbiddenAttributeList')
            ->with(Meeting::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(['name', 'dateStart', 'dateStartDate', 'dateEnd', 'dateEndDate']);

        $this->stubCalendarQueryExecution([
            [
                'scope' => Meeting::ENTITY_TYPE,
                'id' => 'all-day-1',
                'name' => 'Secret All Day',
                'dateStart' => '2026-06-01 00:00:00',
                'dateEnd' => '2026-06-02 00:00:00',
                'dateStartDate' => '2026-06-01',
                'dateEndDate' => '2026-06-01',
                'isAllDay' => true,
            ],
        ]);

        $items = $this->createService()->fetch(
            'user-1',
            FetchParams::create(
                DateTimeField::fromString('2026-06-01 00:00:00'),
                DateTimeField::fromString('2026-06-03 00:00:00'),
            )->withScopeList([Meeting::ENTITY_TYPE])
        );

        $this->assertCount(1, $items);
        $raw = $items[0]->getRaw();
        $this->assertObjectNotHasProperty('name', $raw);
        $this->assertSame('2026-06-01', $raw->dateStartDate ?? null, 'dateStartDate must be preserved as structural attribute for all-day events.');
        $this->assertSame('2026-06-01', $raw->dateEndDate ?? null, 'dateEndDate must be preserved as structural attribute for all-day events.');
    }

    public function testBusyRangesAllowsMetadataCalendarEntityOutsideUiListAndCreateOnlyRole(): void
    {
        $user = $this->createUserMock('user-1');
        $this->stubUserRepository(['user-1' => $user]);
        $this->acl->method('checkUserPermission')->willReturn(true);

        // Call removed from UI config.calendarEntityList, but still has metadata scopes.Call.calendar=true
        $this->config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'calendarEntityList' => [Meeting::ENTITY_TYPE],
                'busyRangesEntityList' => [Meeting::ENTITY_TYPE],
                default => $default,
            }
        );
        $this->metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['scopes', Call::ENTITY_TYPE, 'calendar'] ? true : null
        );
        $this->acl->method('check')->with('Calendar')->willReturn(false);
        $this->acl->method('checkScope')->willReturn(false);
        // Caller has Call: create=yes, read=no
        $this->acl->method('tryCheck')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool =>
                $scope === Call::ENTITY_TYPE && $action === Table::ACTION_CREATE
        );

        $workingCalendar = $this->createMock(UserCalendar::class);
        $workingCalendar->method('isAvailable')->willReturn(false);
        $this->workingCalendarFactory->method('createForUser')->willReturn($workingCalendar);

        // 1. Service::fetchBusyRangesForUsers must allow Call (not throw Forbidden)
        $result = $this->createService()->fetchBusyRangesForUsers(
            ['user-1'],
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00'),
            Call::ENTITY_TYPE
        );
        $this->assertArrayHasKey('user-1', $result);

        // 2. GetBusyRanges API must also allow Call with create-only access
        $serviceMock = $this->createMock(Service::class);
        $serviceMock->expects($this->once())->method('fetchBusyRangesForUsers')->willReturn(['user-1' => []]);

        $action = new GetBusyRanges($serviceMock, $this->currentUser);
        $response = $action->process($this->createRequestMock([
            'from' => '2026-06-01 00:00:00',
            'to' => '2026-06-02 00:00:00',
            'userIdList' => 'user-1',
            'entityType' => Call::ENTITY_TYPE,
        ]));
        $this->assertSame('{"user-1":[]}', (string) $response->getBody());
    }

    public function testFetchBusyRangesForUsersExcludesScopeWithStreamOnlyAccessWhenReadAndCreateDenied(): void
    {
        $user = $this->createUserMock('user-1');
        $this->stubUserRepository(['user-1' => $user]);
        $this->acl->method('checkUserPermission')->with($user, Permission::USER_CALENDAR)->willReturn(true);

        $this->config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'calendarEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
                'busyRangesEntityList' => [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE],
                'busyRangesMaxRange' => 20,
                default => $default,
            }
        );
        $this->metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => match ($path) {
                ['scopes', Meeting::ENTITY_TYPE, 'calendar'] => true,
                ['scopes', Call::ENTITY_TYPE, 'calendar'] => true,
                default => null,
            }
        );

        // Meeting has read=no, create=no, stream=own -> checkScope('Meeting') would be true,
        // while tryCheck('Meeting', READ) and tryCheck('Meeting', CREATE) are both false!
        // Call has read=yes.
        $this->acl->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool =>
                $action === null || $scope === Call::ENTITY_TYPE
        );
        $this->acl->method('tryCheck')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool =>
                $scope === Call::ENTITY_TYPE && $action === Table::ACTION_READ
        );

        $workingCalendar = $this->createMock(UserCalendar::class);
        $workingCalendar->method('isAvailable')->willReturn(false);
        $this->workingCalendarFactory->method('createForUser')->willReturn($workingCalendar);

        $queriedScopes = [];
        $this->stubCalendarQueryExecution(
            [
                [
                    'scope' => Call::ENTITY_TYPE,
                    'id' => 'call-1',
                    'dateStart' => '2026-06-01 10:00:00',
                    'dateEnd' => '2026-06-01 11:00:00',
                    'status' => 'Planned',
                ],
            ],
            $queriedScopes
        );

        $result = $this->createService()->fetchBusyRangesForUsers(
            ['user-1'],
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00')
        );

        $this->assertSame(
            [Call::ENTITY_TYPE],
            $queriedScopes,
            'Meeting with read=no, create=no, stream=own must be excluded from busy-range queries.'
        );
        $this->assertArrayHasKey('user-1', $result);
        $this->assertCount(1, $result['user-1']);
    }

    public function testFetchBusyRangesForUsersHandlesNullCalendarEntityListConfig(): void
    {
        $user = $this->createUserMock('user-1');
        $this->stubUserRepository(['user-1' => $user]);
        $this->acl->method('checkUserPermission')->with($user, Permission::USER_CALENDAR)->willReturn(true);

        // Explicitly return null for calendarEntityList despite default=[]
        $this->config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'calendarEntityList' => null,
                'busyRangesEntityList' => [Meeting::ENTITY_TYPE],
                'busyRangesMaxRange' => 20,
                default => $default,
            }
        );
        $this->metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['scopes', Meeting::ENTITY_TYPE, 'calendar'] ? true : null
        );
        $this->acl->method('tryCheck')->willReturn(true);

        $workingCalendar = $this->createMock(UserCalendar::class);
        $workingCalendar->method('isAvailable')->willReturn(false);
        $this->workingCalendarFactory->method('createForUser')->willReturn($workingCalendar);

        $result = $this->createService()->fetchBusyRangesForUsers(
            ['user-1'],
            DateTimeField::fromString('2026-06-01 00:00:00'),
            DateTimeField::fromString('2026-06-02 00:00:00'),
            Meeting::ENTITY_TYPE
        );

        $this->assertSame(['user-1' => []], $result);
    }

    public function testFetchBusyRangesHandlesEventWithNullIdSafely(): void
    {
        $user = $this->createUserMock('user-1');

        $this->config->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'calendarEntityList' => [Meeting::ENTITY_TYPE],
                'busyRangesEntityList' => [Meeting::ENTITY_TYPE],
                default => $default,
            }
        );
        $this->metadata->method('get')->willReturnCallback(
            static fn (array $path): mixed => $path === ['scopes', Meeting::ENTITY_TYPE, 'calendar'] ? true : null
        );
        $this->acl->method('tryCheck')->willReturn(true);

        $this->stubCalendarQueryExecution([
            [
                'scope' => Meeting::ENTITY_TYPE,
                'id' => null,
                'dateStart' => '2026-06-01 09:00:00',
                'dateEnd' => '2026-06-01 10:00:00',
                'status' => 'Planned',
            ],
            [
                'scope' => Meeting::ENTITY_TYPE,
                'id' => 'ignored-1',
                'dateStart' => '2026-06-01 11:00:00',
                'dateEnd' => '2026-06-01 12:00:00',
                'status' => 'Planned',
            ],
        ]);

        $from = DateTimeField::fromString('2026-06-01 00:00:00');
        $to = DateTimeField::fromString('2026-06-02 00:00:00');

        $ranges = $this->createService()->fetchBusyRanges(
            $user,
            new FetchBusyParams(
                from: $from,
                to: $to,
                accessCheck: false,
                ignoreEventList: [
                    new Event(null, null, Meeting::ENTITY_TYPE, ['id' => null]),
                    new Event(null, null, Meeting::ENTITY_TYPE, ['id' => 'ignored-1']),
                ],
            ),
            FetchParams::create($from, $to)
        );

        $this->assertCount(1, $ranges);
        $this->assertSame('2026-06-01 09:00:00', $ranges[0]->getStart()->toString());
        $this->assertSame('2026-06-01 10:00:00', $ranges[0]->getEnd()->toString());
    }

    public function testGetBusyRangesCapsUniqueUserIdListCount(): void
    {
        // 50 unique users plus 5 duplicates -> allowed (deduplicated to 50)
        $fiftyIds = array_map(static fn (int $i): string => 'user-' . $i, range(1, 50));
        $withDuplicates = array_merge($fiftyIds, ['user-1', 'user-2', 'user-3', 'user-4', 'user-5']);

        $serviceAllow = $this->createMock(Service::class);
        $serviceAllow->expects($this->once())
            ->method('fetchBusyRangesForUsers')
            ->with(
                $fiftyIds,
                $this->anything(),
                $this->anything(),
                null,
                null
            )
            ->willReturn([]);

        $actionAllow = new GetBusyRanges($serviceAllow, $this->currentUser);
        $response = $actionAllow->process($this->createRequestMock([
            'from' => '2026-06-01 00:00:00',
            'to' => '2026-06-02 00:00:00',
            'userIdList' => implode(',', $withDuplicates),
        ]));
        $this->assertSame('{}', (string) $response->getBody());

        // 51 unique users -> Forbidden('Too many users.')
        $fiftyOneIds = array_map(static fn (int $i): string => 'user-' . $i, range(1, 51));

        $serviceDeny = $this->createMock(Service::class);
        $serviceDeny->expects($this->never())->method('fetchBusyRangesForUsers');

        $actionDeny = new GetBusyRanges($serviceDeny, $this->currentUser);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Too many users.');

        $actionDeny->process($this->createRequestMock([
            'from' => '2026-06-01 00:00:00',
            'to' => '2026-06-02 00:00:00',
            'userIdList' => implode(',', $fiftyOneIds),
        ]));
    }
}
