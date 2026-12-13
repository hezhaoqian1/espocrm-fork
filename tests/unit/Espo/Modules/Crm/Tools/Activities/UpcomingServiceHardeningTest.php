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

namespace tests\unit\Espo\Modules\Crm\Tools\Activities;

use Espo\Core\Acl;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\Bool\Filters\OnlyMy;
use Espo\Core\Select\Bool\Filters\Shared;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Converter;
use Espo\Core\Select\Where\ConverterFactory as WhereConverterFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Task;
use Espo\Modules\Crm\Tools\Activities\Api\GetUpcoming;
use Espo\Modules\Crm\Tools\Activities\Upcoming\Params;
use Espo\Modules\Crm\Tools\Activities\UpcomingService;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Part\WhereClause;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\Repository;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class UpcomingServiceHardeningTest extends TestCase
{
    public function testCrossUserQueryAppliesCallerStrictAclInsteadOfTargetUserAcl(): void
    {
        $targetUser = $this->createMock(User::class);
        $targetUser->method('getId')->willReturn('admin-victim');

        $targetQuery = Select::fromRaw(['from' => Meeting::ENTITY_TYPE]);
        $callerOrmBuilder = new OrmSelectBuilder();
        $callerOrmBuilder->from(Meeting::ENTITY_TYPE);

        // First SelectBuilder builds target user's ownership (OnlyMy + Planned) WITHOUT withStrictAccessControl!
        $targetSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $targetSelectBuilder->expects($this->once())->method('from')->with(Meeting::ENTITY_TYPE)->willReturnSelf();
        $targetSelectBuilder->expects($this->once())->method('forUser')->with($targetUser)->willReturnSelf();
        $targetSelectBuilder->expects($this->once())->method('withBoolFilter')->with(OnlyMy::NAME)->willReturnSelf();
        $targetSelectBuilder->expects($this->once())->method('withPrimaryFilter')->with('planned')->willReturnSelf();
        $targetSelectBuilder->expects($this->never())->method('withStrictAccessControl');
        $targetSelectBuilder->expects($this->once())->method('build')->willReturn($targetQuery);

        // Second SelectBuilder clones targetQuery and enforces CALLER's strict ACL (NEVER forUser($targetUser))!
        $callerSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $callerSelectBuilder->expects($this->once())->method('from')->with(Meeting::ENTITY_TYPE)->willReturnSelf();
        $callerSelectBuilder->expects($this->never())->method('forUser');
        $callerSelectBuilder->expects($this->once())->method('clone')->with($targetQuery)->willReturnSelf();
        $callerSelectBuilder->expects($this->once())->method('withStrictAccessControl')->willReturnSelf();
        $callerSelectBuilder->expects($this->once())->method('buildQueryBuilder')->willReturn($callerOrmBuilder);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->expects($this->exactly(2))
            ->method('create')
            ->willReturnOnConsecutiveCalls($targetSelectBuilder, $callerSelectBuilder);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER_CALENDAR)->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('checkLink')->willReturn(true);

        $service = $this->createUpcomingService(
            targetUser: $targetUser,
            selectBuilderFactory: $selectBuilderFactory,
            acl: $acl,
            unionRows: [],
            totalCount: 0,
        );

        $collection = $service->get('admin-victim', new Params(
            offset: 0,
            maxSize: 5,
            futureDays: 3,
            entityTypeList: [Meeting::ENTITY_TYPE],
        ));

        $this->assertSame(0, $collection->getTotal());
    }

    public function testHydrationSkipsUnreadableAndDeletedRecordsAndGuardsParentNameAcl(): void
    {
        $targetUser = $this->createMock(User::class);
        $targetUser->method('getId')->willReturn('u-target');

        $deniedMeeting = $this->createMock(CoreEntity::class);
        $deniedMeeting->method('getId')->willReturn('m-denied');

        $readableMeetingHiddenParent = $this->createMock(CoreEntity::class);
        $readableMeetingHiddenParent->method('getId')->willReturn('m-hidden-parent');
        $readableMeetingHiddenParent->method('hasLinkParentField')->with(Field::PARENT)->willReturn(true);
        $readableMeetingHiddenParent->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => 'acc-secret',
            default => null,
        });
        $readableMeetingHiddenParent->expects($this->never())->method('loadParentNameField');
        $readableMeetingHiddenParent->expects($this->once())->method('clear')->with('parentName');

        $readableMeetingForbiddenParentNameField = $this->createMock(CoreEntity::class);
        $readableMeetingForbiddenParentNameField->method('getId')->willReturn('m-hidden-parent-name-field');
        $readableMeetingForbiddenParentNameField->method('hasLinkParentField')->with(Field::PARENT)->willReturn(true);
        $readableMeetingForbiddenParentNameField->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            'parentType' => 'SecretScope',
            'parentId' => 'sec-1',
            default => null,
        });
        $readableMeetingForbiddenParentNameField->expects($this->never())->method('loadParentNameField');
        $readableMeetingForbiddenParentNameField->expects($this->once())->method('clear')->with('parentName');

        $readableMeetingVisibleParent = $this->createMock(CoreEntity::class);
        $readableMeetingVisibleParent->method('getId')->willReturn('m-visible-parent');
        $readableMeetingVisibleParent->method('hasLinkParentField')->with(Field::PARENT)->willReturn(true);
        $readableMeetingVisibleParent->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => 'acc-public',
            default => null,
        });
        $readableMeetingVisibleParent->expects($this->never())->method('loadParentNameField');
        $readableMeetingVisibleParent->expects($this->once())->method('set')->with('parentName', 'Acme Corp');

        $readableMeetingNonRdbParent = $this->createMock(CoreEntity::class);
        $readableMeetingNonRdbParent->method('getId')->willReturn('m-non-rdb-parent');
        $readableMeetingNonRdbParent->method('hasLinkParentField')->with(Field::PARENT)->willReturn(true);
        $readableMeetingNonRdbParent->method('get')->willReturnCallback(static fn (string $attr): mixed => match ($attr) {
            'parentType' => 'VirtualScope',
            'parentId' => 'virt-1',
            default => null,
        });
        $readableMeetingNonRdbParent->expects($this->never())->method('loadParentNameField');
        $readableMeetingNonRdbParent->expects($this->once())->method('clear')->with('parentName');

        $secretAccount = $this->createMock(CoreEntity::class);
        $publicAccount = $this->createMock(CoreEntity::class);
        $publicAccount->method('get')->with(Field::NAME)->willReturn('Acme Corp');
        $secretScopeEntity = $this->createMock(CoreEntity::class);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, ?string $action = null): bool => !(
                $scope === 'SecretScope' && $field === Field::NAME
            )
        );
        $acl->expects($this->never())->method('checkEntityRead');
        $acl->method('tryCheck')->willReturnCallback(
            static fn (mixed $subject, ?string $action = null): bool => match ($subject) {
                $deniedMeeting => false,
                $secretAccount => false,
                default => true,
            }
        );

        $service = $this->createUpcomingService(
            targetUser: $targetUser,
            selectBuilderFactory: $this->createTwoStepSelectBuilderFactory($targetUser, Meeting::ENTITY_TYPE),
            acl: $acl,
            unionRows: [
                ['entityType' => Meeting::ENTITY_TYPE, 'id' => 'm-deleted'],
                ['entityType' => Meeting::ENTITY_TYPE, 'id' => 'm-denied'],
                ['entityType' => Meeting::ENTITY_TYPE, 'id' => 'm-hidden-parent'],
                ['entityType' => Meeting::ENTITY_TYPE, 'id' => 'm-hidden-parent-name-field'],
                ['entityType' => Meeting::ENTITY_TYPE, 'id' => 'm-non-rdb-parent'],
                ['entityType' => Meeting::ENTITY_TYPE, 'id' => 'm-visible-parent'],
            ],
            totalCount: 6,
            entitiesById: [
                Meeting::ENTITY_TYPE . ':m-deleted' => null,
                Meeting::ENTITY_TYPE . ':m-denied' => $deniedMeeting,
                Meeting::ENTITY_TYPE . ':m-hidden-parent' => $readableMeetingHiddenParent,
                Meeting::ENTITY_TYPE . ':m-hidden-parent-name-field' => $readableMeetingForbiddenParentNameField,
                Meeting::ENTITY_TYPE . ':m-non-rdb-parent' => $readableMeetingNonRdbParent,
                Meeting::ENTITY_TYPE . ':m-visible-parent' => $readableMeetingVisibleParent,
                Account::ENTITY_TYPE . ':acc-secret' => $secretAccount,
                Account::ENTITY_TYPE . ':acc-public' => $publicAccount,
                'SecretScope:sec-1' => $secretScopeEntity,
            ],
            nonRdbScopes: ['VirtualScope'],
        );

        $result = $service->get('u-target', new Params(
            offset: 0,
            maxSize: 10,
            futureDays: 3,
            entityTypeList: [Meeting::ENTITY_TYPE],
        ));

        $ids = [];

        foreach ($result->getCollection() as $item) {
            $ids[] = $item->getId();
        }

        $this->assertSame(
            ['m-hidden-parent', 'm-hidden-parent-name-field', 'm-non-rdb-parent', 'm-visible-parent'],
            $ids
        );
        $this->assertSame(4, $result->getTotal());
    }

    public function testForbiddenDateOrStatusFieldSkipsScopeAndForbiddenNameProjectsNull(): void
    {
        $targetUser = $this->createMock(User::class);
        $targetUser->method('getId')->willReturn('u-1');

        // Case 1: Meeting has forbidden dateStart, Task has forbidden status -> 0 queries executed!
        $selectBuilderFactory1 = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory1->expects($this->never())->method('create');

        $acl1 = $this->createMock(Acl::class);
        $acl1->method('checkUserPermission')->willReturn(true);
        $acl1->method('tryCheck')->willReturn(true);
        $acl1->method('checkScope')->willReturn(true);
        $acl1->method('checkLink')->willReturn(true);
        $acl1->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, ?string $action = null): bool => !(
                ($scope === Meeting::ENTITY_TYPE && $field === 'dateStart') ||
                ($scope === Task::ENTITY_TYPE && $field === 'status')
            )
        );

        $service1 = $this->createUpcomingService(
            targetUser: $targetUser,
            selectBuilderFactory: $selectBuilderFactory1,
            acl: $acl1,
            unionRows: [],
            totalCount: 0,
        );

        $res1 = $service1->get('u-1', new Params(
            offset: 0,
            maxSize: 5,
            futureDays: 3,
            entityTypeList: [Meeting::ENTITY_TYPE, Task::ENTITY_TYPE],
        ));

        $this->assertSame(0, $res1->getTotal());

        // Case 2: Meeting has readable dates/status but FORBIDDEN name -> SQL projection MUST use ['null', 'name']!
        $capturedSelect = null;
        $callerOrmBuilder = $this->getMockBuilder(OrmSelectBuilder::class)
            ->onlyMethods(['select', 'build'])
            ->getMock();
        $callerOrmBuilder->from(Meeting::ENTITY_TYPE);
        $callerOrmBuilder->expects($this->once())
            ->method('select')
            ->willReturnCallback(function (mixed $select) use (&$capturedSelect, $callerOrmBuilder): OrmSelectBuilder {
                $capturedSelect = $select;

                return $callerOrmBuilder;
            });
        $callerOrmBuilder->method('build')->willReturn(Select::fromRaw(['from' => Meeting::ENTITY_TYPE]));

        $acl2 = $this->createMock(Acl::class);
        $acl2->method('checkUserPermission')->willReturn(true);
        $acl2->method('tryCheck')->willReturn(true);
        $acl2->method('checkScope')->willReturn(true);
        $acl2->method('checkLink')->willReturn(true);
        $acl2->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, ?string $action = null): bool => $field !== Field::NAME
        );

        $service2 = $this->createUpcomingService(
            targetUser: $targetUser,
            selectBuilderFactory: $this->createTwoStepSelectBuilderFactory($targetUser, Meeting::ENTITY_TYPE, $callerOrmBuilder),
            acl: $acl2,
            unionRows: [],
            totalCount: 0,
        );

        $service2->get('u-1', new Params(
            offset: 0,
            maxSize: 5,
            futureDays: 3,
            entityTypeList: [Meeting::ENTITY_TYPE],
        ));

        $this->assertIsArray($capturedSelect);
        $this->assertContains(['null', Field::NAME], $capturedSelect, 'Forbidden name field must project NULL to close ORDER BY name oracle.');
        $this->assertNotContains(Field::NAME, $capturedSelect);
    }

    public function testInvalidOrExtremeFutureDaysThrowsBadRequestInApiAndService(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $searchParamsFetcher = $this->createMock(SearchParamsFetcher::class);
        $searchParamsFetcher->method('fetch')->willReturn(SearchParams::create());

        $upcomingServiceMock = $this->createMock(UpcomingService::class);
        $upcomingServiceMock->expects($this->never())->method('get');

        $action = new GetUpcoming($user, $searchParamsFetcher, $upcomingServiceMock);

        foreach (['-1', 'abc', '9999999999999999999999', '3651', "5\n", null] as $badValue) {
            $request = $this->createMock(Request::class);
            $request->method('hasQueryParam')->willReturnCallback(
                static fn (string $name): bool => $name === 'futureDays'
            );
            $request->method('getQueryParam')->willReturnCallback(
                static fn (string $name): ?string => $name === 'futureDays' ? $badValue : null
            );
            $request->method('getQueryParams')->willReturn([]);

            $thrown = false;

            try {
                $action->process($request);
            } catch (BadRequest) {
                $thrown = true;
            }

            $this->assertTrue($thrown, 'Invalid futureDays must throw 400 BadRequest, not 500 or silent 0.');
        }

        // Direct UpcomingService::get() also enforces bounds on futureDays!
        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->willReturn(true);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->expects($this->never())->method('create');

        $service = $this->createUpcomingService(
            targetUser: $user,
            selectBuilderFactory: $selectBuilderFactory,
            acl: $acl,
            unionRows: [],
            totalCount: 0,
        );

        foreach ([-5, 999999999] as $badDays) {
            $thrown = false;

            try {
                $service->get('u-1', new Params(futureDays: $badDays, entityTypeList: [Meeting::ENTITY_TYPE]));
            } catch (BadRequest) {
                $thrown = true;
            }

            $this->assertTrue($thrown, "UpcomingService::get() must throw BadRequest for futureDays={$badDays}.");
        }
    }

    public function testGetUpcomingAllowsEmptyFutureDaysFallbackAndRejectsInvalidUserId(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $searchParamsFetcher = $this->createMock(SearchParamsFetcher::class);
        $searchParamsFetcher->method('fetch')->willReturn(SearchParams::create());

        // Case 1: Empty string futureDays='' (cleared dashlet option) falls back cleanly to null!
        $capturedParams = null;
        $upcomingService = $this->createMock(UpcomingService::class);
        $upcomingService->expects($this->once())
            ->method('get')
            ->willReturnCallback(function (string $userId, Params $params) use (&$capturedParams): \Espo\Core\Record\Collection {
                $capturedParams = $params;

                return \Espo\Core\Record\Collection::create(new \Espo\ORM\EntityCollection(), 0);
            });

        $emptyFutureDaysRequest = $this->createMock(Request::class);
        $emptyFutureDaysRequest->method('hasQueryParam')->willReturnCallback(
            static fn (string $name): bool => $name === 'futureDays'
        );
        $emptyFutureDaysRequest->method('getQueryParam')->willReturnCallback(
            static fn (string $name): ?string => $name === 'futureDays' ? '' : null
        );
        $emptyFutureDaysRequest->method('getQueryParams')->willReturn([]);

        $action = new GetUpcoming($user, $searchParamsFetcher, $upcomingService);
        $action->process($emptyFutureDaysRequest);

        $this->assertInstanceOf(Params::class, $capturedParams);
        $this->assertNull($capturedParams->futureDays, 'Empty string futureDays should fall back to null default.');

        // Case 2: Empty or non-string userId query param must throw BadRequest.
        $upcomingService2 = $this->createMock(UpcomingService::class);
        $upcomingService2->expects($this->never())->method('get');
        $action2 = new GetUpcoming($user, $searchParamsFetcher, $upcomingService2);

        foreach (['', null] as $badUserId) {
            $badUserReq = $this->createMock(Request::class);
            $badUserReq->method('hasQueryParam')->willReturnCallback(
                static fn (string $name): bool => $name === 'userId'
            );
            $badUserReq->method('getQueryParam')->willReturnCallback(
                static fn (string $name): ?string => $name === 'userId' ? $badUserId : null
            );
            $badUserReq->method('getQueryParams')->willReturn([]);

            $thrown = false;

            try {
                $action2->process($badUserReq);
            } catch (BadRequest) {
                $thrown = true;
            }

            $this->assertTrue($thrown, 'Empty/array userId query param must throw BadRequest.');
        }
    }

    public function testNegativeOffsetOrMaxSizeThrowsBadRequestInServiceAndApi(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->willReturn(true);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->expects($this->never())->method('create');

        $service = $this->createUpcomingService(
            targetUser: $user,
            selectBuilderFactory: $selectBuilderFactory,
            acl: $acl,
            unionRows: [],
            totalCount: 0,
        );

        foreach ([[-1, 5], [0, -5]] as [$offset, $maxSize]) {
            $thrown = false;

            try {
                $service->get('u-1', new Params(
                    offset: $offset,
                    maxSize: $maxSize,
                    futureDays: 3,
                    entityTypeList: [Meeting::ENTITY_TYPE],
                ));
            } catch (BadRequest) {
                $thrown = true;
            }

            $this->assertTrue($thrown, "Negative offset={$offset}/maxSize={$maxSize} must throw 400 BadRequest.");
        }

        $badSearchParams = SearchParams::fromRaw(['offset' => -1, 'maxSize' => 5]);
        $fetcher = $this->createMock(SearchParamsFetcher::class);
        $fetcher->method('fetch')->willReturn($badSearchParams);

        $upcomingServiceMock = $this->createMock(UpcomingService::class);
        $upcomingServiceMock->expects($this->never())->method('get');

        $request = $this->createMock(Request::class);
        $request->method('hasQueryParam')->willReturn(false);
        $request->method('getQueryParam')->willReturn(null);
        $request->method('getQueryParams')->willReturn([]);

        $action = new GetUpcoming($user, $fetcher, $upcomingServiceMock);

        $this->expectException(BadRequest::class);
        $action->process($request);
    }

    public function testOwnershipAndCollaboratorsAndDateUtilityFieldOraclesAreBlocked(): void
    {
        $targetUser = $this->createMock(User::class);
        $targetUser->method('getId')->willReturn('u-target');
        $targetUser->method('isPortal')->willReturn(false);

        // Case 1: Meeting.users forbidden & Task.assignedUser forbidden -> 0 queries executed!
        $factory1 = $this->createMock(SelectBuilderFactory::class);
        $factory1->expects($this->never())->method('create');

        $acl1 = $this->createMock(Acl::class);
        $acl1->method('checkUserPermission')->willReturn(true);
        $acl1->method('tryCheck')->willReturn(true);
        $acl1->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, ?string $action = null): bool => !(
                ($scope === Meeting::ENTITY_TYPE && $field === 'users') ||
                ($scope === Task::ENTITY_TYPE && $field === Field::ASSIGNED_USER)
            )
        );
        $acl1->method('checkLink')->willReturn(true);

        $service1 = $this->createUpcomingService(
            targetUser: $targetUser,
            selectBuilderFactory: $factory1,
            acl: $acl1,
            unionRows: [],
            totalCount: 0,
        );

        $res1 = $service1->get('u-target', new Params(
            offset: 0,
            maxSize: 5,
            futureDays: 3,
            entityTypeList: [Meeting::ENTITY_TYPE, Task::ENTITY_TYPE],
        ));
        $this->assertSame(0, $res1->getTotal());

        // Case 2: Task.collaborators forbidden with includeShared=true -> Shared bool filter MUST NOT be applied!
        $targetQuery = Select::fromRaw(['from' => Task::ENTITY_TYPE]);
        $callerOrmBuilder = new OrmSelectBuilder();
        $callerOrmBuilder->from(Task::ENTITY_TYPE);

        $targetSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $targetSelectBuilder->method('from')->willReturnSelf();
        $targetSelectBuilder->method('forUser')->with($targetUser)->willReturnSelf();
        $targetSelectBuilder->expects($this->once())->method('withBoolFilter')->with(OnlyMy::NAME)->willReturnSelf();
        $targetSelectBuilder->method('withPrimaryFilter')->with('actual')->willReturnSelf();
        $targetSelectBuilder->method('build')->willReturn($targetQuery);

        $callerSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $callerSelectBuilder->method('from')->willReturnSelf();
        $callerSelectBuilder->method('clone')->with($targetQuery)->willReturnSelf();
        $callerSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $callerSelectBuilder->method('buildQueryBuilder')->willReturn($callerOrmBuilder);

        $factory2 = $this->createMock(SelectBuilderFactory::class);
        $factory2->method('create')->willReturnOnConsecutiveCalls($targetSelectBuilder, $callerSelectBuilder);

        $acl2 = $this->createMock(Acl::class);
        $acl2->method('checkUserPermission')->willReturn(true);
        $acl2->method('tryCheck')->willReturn(true);
        $acl2->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, ?string $action = null): bool => $field !== Field::COLLABORATORS
        );
        $acl2->method('checkLink')->willReturn(true);

        $service2 = $this->createUpcomingService(
            targetUser: $targetUser,
            selectBuilderFactory: $factory2,
            acl: $acl2,
            unionRows: [],
            totalCount: 0,
        );

        $service2->get('u-target', new Params(
            offset: 0,
            maxSize: 5,
            futureDays: 3,
            entityTypeList: [Task::ENTITY_TYPE],
            includeShared: true,
        ));
    }

    public function testMalformedConfigActivitiesEntityListDoesNotCrash(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->willReturn(true);

        $factory = $this->createMock(SelectBuilderFactory::class);
        $factory->expects($this->never())->method('create');

        $service = $this->createUpcomingService(
            targetUser: $user,
            selectBuilderFactory: $factory,
            acl: $acl,
            unionRows: [],
            totalCount: 0,
            configuredEntityTypeList: [123, '', ['bad']],
        );

        $result = $service->get('u-1', new Params(offset: 0, maxSize: 5, futureDays: 3));
        $this->assertSame(0, $result->getTotal());
    }

    private function createTwoStepSelectBuilderFactory(
        User $targetUser,
        string $entityType,
        ?OrmSelectBuilder $callerOrmBuilder = null
    ): SelectBuilderFactory {
        $targetQuery = Select::fromRaw(['from' => $entityType]);

        if ($callerOrmBuilder === null) {
            $callerOrmBuilder = new OrmSelectBuilder();
            $callerOrmBuilder->from($entityType);
        }

        $targetSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $targetSelectBuilder->method('from')->willReturnSelf();
        $targetSelectBuilder->method('forUser')->with($targetUser)->willReturnSelf();
        $targetSelectBuilder->method('withBoolFilter')->willReturnSelf();
        $targetSelectBuilder->method('withPrimaryFilter')->willReturnSelf();
        $targetSelectBuilder->method('build')->willReturn($targetQuery);

        $callerSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $callerSelectBuilder->method('from')->willReturnSelf();
        $callerSelectBuilder->method('clone')->with($targetQuery)->willReturnSelf();
        $callerSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $callerSelectBuilder->method('buildQueryBuilder')->willReturn($callerOrmBuilder);

        $factory = $this->createMock(SelectBuilderFactory::class);
        $factory->method('create')->willReturnOnConsecutiveCalls($targetSelectBuilder, $callerSelectBuilder);

        return $factory;
    }

    /**
     * @param array<int, array<string, mixed>> $unionRows
     * @param array<string, ?CoreEntity> $entitiesById
     * @param string[] $nonRdbScopes
     * @param mixed $configuredEntityTypeList
     */
    private function createUpcomingService(
        User $targetUser,
        SelectBuilderFactory $selectBuilderFactory,
        Acl $acl,
        array $unionRows,
        int $totalCount,
        array $entitiesById = [],
        array $nonRdbScopes = [],
        mixed $configuredEntityTypeList = null,
    ): UpcomingService {
        $converter = $this->createMock(Converter::class);
        $converter->method('convert')->willReturn(WhereClause::fromRaw([]));

        $whereConverterFactory = $this->createMock(WhereConverterFactory::class);
        $whereConverterFactory->method('create')->willReturn($converter);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static function (string $key, mixed $default = null) use ($configuredEntityTypeList): mixed {
                if ($key === 'activitiesEntityList' && $configuredEntityTypeList !== null) {
                    return $configuredEntityTypeList;
                }

                return $default;
            }
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (mixed $path): mixed {
            if ($path === ['scopes', Meeting::ENTITY_TYPE, 'activity']) {
                return true;
            }
            if ($path === 'scopes.Task.collaborators') {
                return true;
            }
            if ($path === ['entityDefs', Task::ENTITY_TYPE, 'fields', Field::ASSIGNED_USER]) {
                return ['type' => 'link'];
            }
            if ($path === ['entityDefs', Task::ENTITY_TYPE, 'fields', Field::ASSIGNED_USERS]) {
                return null;
            }
            if (is_array($path) && ($path[0] ?? null) === 'entityDefs') {
                $field = $path[3] ?? null;
                if (in_array($field, ['dateStart', 'dateEnd', 'dateStartDate', 'dateEndDate'], true)) {
                    return ['type' => 'datetime'];
                }

                return null;
            }

            return null;
        });

        $countSth = $this->createMock(PDOStatement::class);
        $countSth->method('fetch')->with(PDO::FETCH_ASSOC)->willReturn(['count' => $totalCount]);

        $rowsSth = $this->createMock(PDOStatement::class);
        $rowsSth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn($unionRows);

        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturnOnConsecutiveCalls($countSth, $rowsSth);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $nonRdbRepo = $this->createMock(Repository::class);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getParam')->with('skipRebuild')->willReturn(false);

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturn(true);
        $defs->method('getEntity')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturnCallback(
            static fn (string $scope): Repository => in_array($scope, $nonRdbScopes, true) ? $nonRdbRepo : $rdbRepo
        );
        $em->method('getDefs')->willReturn($defs);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($executor);
        $em->method('getEntityById')->willReturnCallback(
            static function (string $entityType, string $id) use ($targetUser, $entitiesById): mixed {
                if ($entityType === User::ENTITY_TYPE && $id === $targetUser->getId()) {
                    return $targetUser;
                }

                return $entitiesById[$entityType . ':' . $id] ?? null;
            }
        );

        $recordService = $this->createMock(RecordService::class);
        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->willReturn($recordService);

        $appConfig = $this->createMock(ApplicationConfig::class);
        $appConfig->method('getTimeZone')->willReturn('UTC');

        return new UpcomingService(
            $whereConverterFactory,
            $selectBuilderFactory,
            $config,
            $metadata,
            $acl,
            $em,
            $serviceContainer,
            $appConfig,
        );
    }
}
