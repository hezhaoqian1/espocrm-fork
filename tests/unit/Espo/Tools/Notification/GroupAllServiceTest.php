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

namespace tests\unit\Espo\Tools\Notification;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Entities\Notification;
use Espo\Entities\User;
use Espo\ORM\Collection as OrmCollection;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\Tools\Notification\GroupAllService;
use Espo\Tools\Notification\RecordService;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class GroupAllServiceTest extends TestCase
{
    public function testGetAllReadRunsSingleQueryWithoutDuplicateFetch(): void
    {
        $notifications = [
            $this->createNotification('n1', true),
            $this->createNotification('n2', true),
            $this->createNotification('n3', true),
        ];

        $selectQueries = [];
        $updateQueries = [];
        $preparedIdLists = [];

        $service = $this->createService(
            notifications: $notifications,
            selectQueries: $selectQueries,
            updateQueries: $updateQueries,
            preparedIdLists: $preparedIdLists,
        );

        $result = $service->get(
            Notification::GROUP_TYPE_RECORD,
            'Record_Account_acc-1',
            SearchParams::create()->withMaxSize(5),
        );

        $this->assertCount(1, $selectQueries);
        $this->assertSame(6, $selectQueries[0]->getLimit());
        $this->assertSame(['n1', 'n2', 'n3'], $this->extractIds($result));
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $result->getTotal());
        $this->assertSame([['n1', 'n2', 'n3']], $preparedIdLists);
        $this->assertCount(0, $updateQueries);
    }

    public function testGetAllReadWithMoreRowsPreservesTotalHasMoreInSingleQuery(): void
    {
        $notifications = [
            $this->createNotification('n1', true),
            $this->createNotification('n2', true),
            $this->createNotification('n3', true),
        ];

        $selectQueries = [];
        $updateQueries = [];
        $preparedIdLists = [];

        $service = $this->createService(
            notifications: $notifications,
            selectQueries: $selectQueries,
            updateQueries: $updateQueries,
            preparedIdLists: $preparedIdLists,
        );

        $result = $service->get(
            Notification::GROUP_TYPE_RECORD,
            'Record_Account_acc-1',
            SearchParams::create()->withMaxSize(2),
        );

        $this->assertCount(1, $selectQueries);
        $this->assertSame(3, $selectQueries[0]->getLimit());
        $this->assertSame(['n1', 'n2'], $this->extractIds($result));
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
        $this->assertSame([['n1', 'n2', 'n3']], $preparedIdLists);
        $this->assertCount(0, $updateQueries);
    }

    public function testGetAllUnreadRunsSingleQueryWithoutDuplicateFetch(): void
    {
        $notifications = [
            $this->createNotification('u1', false),
            $this->createNotification('u2', false),
            $this->createNotification('u3', false),
        ];

        $selectQueries = [];
        $updateQueries = [];
        $preparedIdLists = [];

        $service = $this->createService(
            notifications: $notifications,
            selectQueries: $selectQueries,
            updateQueries: $updateQueries,
            preparedIdLists: $preparedIdLists,
        );

        $result = $service->get(
            Notification::GROUP_TYPE_RECORD,
            'Record_Account_acc-1',
            SearchParams::create()->withMaxSize(5),
        );

        $this->assertCount(1, $selectQueries);
        $this->assertSame(['u1', 'u2', 'u3'], $this->extractIds($result));
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $result->getTotal());
        $this->assertSame([['u1', 'u2', 'u3']], $preparedIdLists);
        $this->assertCount(1, $updateQueries);
        $this->assertSame(['u1', 'u2', 'u3'], $this->extractMarkedIds($updateQueries[0]));
    }

    public function testGetUnreadThenReadSlicesToUnreadPrefixWithTotalHasMoreInSingleQuery(): void
    {
        // Initial fetch returns 4 rows for maxSize=5 (so raw total would be TOTAL_HAS_NO_MORE),
        // but trimming at first read index (2) MUST produce TOTAL_HAS_MORE and ONLY prepare/mark ['u1', 'u2'].
        $notifications = [
            $this->createNotification('u1', false),
            $this->createNotification('u2', false),
            $this->createNotification('r1', true),
            $this->createNotification('r2', true),
        ];

        $selectQueries = [];
        $updateQueries = [];
        $preparedIdLists = [];

        $service = $this->createService(
            notifications: $notifications,
            selectQueries: $selectQueries,
            updateQueries: $updateQueries,
            preparedIdLists: $preparedIdLists,
        );

        $result = $service->get(
            Notification::GROUP_TYPE_RECORD,
            'Record_Account_acc-1',
            SearchParams::create()->withMaxSize(5),
        );

        $this->assertCount(1, $selectQueries);
        $this->assertSame(['u1', 'u2'], $this->extractIds($result));
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
        $this->assertInstanceOf(EntityCollection::class, $result->getCollection());
        $this->assertSame(Notification::ENTITY_TYPE, $result->getCollection()->getEntityType());
        $this->assertSame([['u1', 'u2', 'r1', 'r2']], $preparedIdLists);
        $this->assertCount(1, $updateQueries);
        $this->assertSame(['u1', 'u2'], $this->extractMarkedIds($updateQueries[0]));
    }

    public function testGetEmailReceivedUnreadThenReadWhenInitialFetchHitMaxSizeRunsSingleQuery(): void
    {
        $notifications = [
            $this->createNotification('u1', false, Notification::TYPE_EMAIL_RECEIVED),
            $this->createNotification('r1', true, Notification::TYPE_EMAIL_RECEIVED),
            $this->createNotification('r2', true, Notification::TYPE_EMAIL_RECEIVED),
            $this->createNotification('r3', true, Notification::TYPE_EMAIL_RECEIVED),
        ];

        $selectQueries = [];
        $updateQueries = [];
        $preparedIdLists = [];

        $service = $this->createService(
            notifications: $notifications,
            selectQueries: $selectQueries,
            updateQueries: $updateQueries,
            preparedIdLists: $preparedIdLists,
        );

        $result = $service->get(
            Notification::GROUP_TYPE_EMAIL_RECEIVED,
            Notification::GROUP_TYPE_EMAIL_RECEIVED,
            SearchParams::create()->withMaxSize(3),
        );

        $this->assertCount(1, $selectQueries);
        $this->assertSame(4, $selectQueries[0]->getLimit());
        $whereRaw = $selectQueries[0]->getWhere()?->getRaw() ?? [];
        $this->assertSame(Notification::TYPE_EMAIL_RECEIVED, $this->findWhereValue($whereRaw, Notification::FIELD_TYPE));
        $this->assertSame('user-1', $this->findWhereValue($whereRaw, Notification::ATTR_USER_ID));

        $this->assertSame(['u1'], $this->extractIds($result));
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
        $this->assertSame([['u1', 'r1', 'r2', 'r3']], $preparedIdLists);
        $this->assertCount(1, $updateQueries);
        $this->assertSame(['u1'], $this->extractMarkedIds($updateQueries[0]));
    }

    public function testGetUnreadAfterReadDoesNotTrimAndRunsSingleQuery(): void
    {
        // Case 1: [U1, R1, U2] -> unread after read prevents trimming.
        $selectQueries1 = [];
        $updateQueries1 = [];
        $preparedIdLists1 = [];

        $service1 = $this->createService(
            notifications: [
                $this->createNotification('u1', false),
                $this->createNotification('r1', true),
                $this->createNotification('u2', false),
            ],
            selectQueries: $selectQueries1,
            updateQueries: $updateQueries1,
            preparedIdLists: $preparedIdLists1,
        );

        $result1 = $service1->get(
            Notification::GROUP_TYPE_RECORD,
            'Record_Account_acc-1',
            SearchParams::create()->withMaxSize(5),
        );

        $this->assertCount(1, $selectQueries1);
        $this->assertSame(['u1', 'r1', 'u2'], $this->extractIds($result1));
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $result1->getTotal());
        $this->assertSame([['u1', 'r1', 'u2']], $preparedIdLists1);
        $this->assertCount(1, $updateQueries1);
        $this->assertSame(['u1', 'u2'], $this->extractMarkedIds($updateQueries1[0]));
        $this->assertFalse($this->findWhereValue($updateQueries1[0]->getWhere()?->getRaw() ?? [], Notification::ATTR_READ));

        // Case 2: [R1, U1] -> starts with read, followed by unread -> prevents trimming.
        $selectQueries2 = [];
        $updateQueries2 = [];
        $preparedIdLists2 = [];

        $service2 = $this->createService(
            notifications: [
                $this->createNotification('r1', true),
                $this->createNotification('u1', false),
            ],
            selectQueries: $selectQueries2,
            updateQueries: $updateQueries2,
            preparedIdLists: $preparedIdLists2,
        );

        $result2 = $service2->get(
            Notification::GROUP_TYPE_RECORD,
            'Record_Account_acc-1',
            SearchParams::create()->withMaxSize(5),
        );

        $this->assertCount(1, $selectQueries2);
        $this->assertSame(['r1', 'u1'], $this->extractIds($result2));
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $result2->getTotal());
        $this->assertCount(1, $updateQueries2);
        $this->assertSame(['u1'], $this->extractMarkedIds($updateQueries2[0]));
        $this->assertFalse($this->findWhereValue($updateQueries2[0]->getWhere()?->getRaw() ?? [], Notification::ATTR_READ));
    }

    public function testGetWithBeforeNumberSkipsTrimmingAndRunsSingleQuery(): void
    {
        $notifications = [
            $this->createNotification('u1', false),
            $this->createNotification('r1', true),
            $this->createNotification('r2', true),
        ];

        $selectQueries = [];
        $updateQueries = [];
        $preparedIdLists = [];

        $service = $this->createService(
            notifications: $notifications,
            selectQueries: $selectQueries,
            updateQueries: $updateQueries,
            preparedIdLists: $preparedIdLists,
        );

        $searchParams = SearchParams::create()
            ->withMaxSize(5)
            ->withWhere(
                WhereItem::fromRaw([
                    'type' => WhereItem\Type::LESS_THAN,
                    'attribute' => Notification::ATTR_NUMBER,
                    'value' => 100,
                ])
            );

        $result = $service->get(
            Notification::GROUP_TYPE_RECORD,
            'Record_Account_acc-1',
            $searchParams,
        );

        $this->assertCount(1, $selectQueries);
        // Must NOT trim to ['u1'] because before-number pagination is active.
        $this->assertSame(['u1', 'r1', 'r2'], $this->extractIds($result));
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $result->getTotal());
        $this->assertCount(1, $updateQueries);
        $this->assertSame(['u1'], $this->extractMarkedIds($updateQueries[0]));
        $this->assertFalse($this->findWhereValue($updateQueries[0]->getWhere()?->getRaw() ?? [], Notification::ATTR_READ));
    }

    public function testGetEmailReceivedWithNullMaxSizeTrimsUnreadPrefixInSingleQuery(): void
    {
        $notifications = [
            $this->createNotification('u1', false, Notification::TYPE_EMAIL_RECEIVED),
            $this->createNotification('u2', false, Notification::TYPE_EMAIL_RECEIVED),
            $this->createNotification('r1', true, Notification::TYPE_EMAIL_RECEIVED),
        ];

        $selectQueries = [];
        $updateQueries = [];
        $preparedIdLists = [];

        $service = $this->createService(
            notifications: $notifications,
            selectQueries: $selectQueries,
            updateQueries: $updateQueries,
            preparedIdLists: $preparedIdLists,
        );

        $result = $service->get(
            Notification::GROUP_TYPE_EMAIL_RECEIVED,
            Notification::GROUP_TYPE_EMAIL_RECEIVED,
            SearchParams::create(),
        );

        $this->assertCount(1, $selectQueries);
        $this->assertNull($selectQueries[0]->getLimit());
        $this->assertSame(['u1', 'u2'], $this->extractIds($result));
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
        $this->assertCount(1, $updateQueries);
        $this->assertSame(['u1', 'u2'], $this->extractMarkedIds($updateQueries[0]));
    }

    public function testGetEmptyResultRunsSingleQueryAndSkipsMarkAsReadUpdate(): void
    {
        $selectQueries = [];
        $updateQueries = [];
        $preparedIdLists = [];

        $service = $this->createService(
            notifications: [],
            selectQueries: $selectQueries,
            updateQueries: $updateQueries,
            preparedIdLists: $preparedIdLists,
        );

        $result = $service->get(
            Notification::GROUP_TYPE_RECORD,
            'Record_Account_acc-1',
            SearchParams::create()->withMaxSize(5),
        );

        $this->assertCount(1, $selectQueries);
        $this->assertSame([], $this->extractIds($result));
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $result->getTotal());
        $this->assertCount(0, $updateQueries);
    }

    public function testGetRecordGroupWithoutScopeAccessChecksAclOnceAndReturnsZeroTotalWithoutQueries(): void
    {
        $selectQueries = [];
        $updateQueries = [];
        $preparedIdLists = [];
        $aclCheckCalls = [];

        $service = $this->createService(
            notifications: [$this->createNotification('u1', false)],
            selectQueries: $selectQueries,
            updateQueries: $updateQueries,
            preparedIdLists: $preparedIdLists,
            aclAllowed: false,
            aclCheckCalls: $aclCheckCalls,
        );

        $result = $service->get(
            Notification::GROUP_TYPE_RECORD,
            'Record_Account_acc-1',
            SearchParams::create()->withMaxSize(5),
        );

        $this->assertSame(['Account'], $aclCheckCalls);
        $this->assertCount(0, $selectQueries);
        $this->assertCount(0, $updateQueries);
        $this->assertSame([], $this->extractIds($result));
        $this->assertSame(0, $result->getTotal());
    }

    public function testGetRecordGroupAppliesExpectedWhereConditions(): void
    {
        $selectQueries = [];
        $updateQueries = [];
        $preparedIdLists = [];

        $service = $this->createService(
            notifications: [$this->createNotification('n1', true)],
            selectQueries: $selectQueries,
            updateQueries: $updateQueries,
            preparedIdLists: $preparedIdLists,
        );

        $service->get(
            Notification::GROUP_TYPE_RECORD,
            'Record_Account_acc_with_underscore',
            SearchParams::create()->withMaxSize(5),
        );

        $this->assertCount(1, $selectQueries);
        $whereRaw = $selectQueries[0]->getWhere()?->getRaw() ?? [];
        $this->assertSame('user-1', $this->findWhereValue($whereRaw, Notification::ATTR_USER_ID));
        $this->assertSame('Account', $this->findWhereValue($whereRaw, Notification::ATTR_RELATED_PARENT_TYPE));
        $this->assertSame('acc_with_underscore', $this->findWhereValue($whereRaw, Notification::ATTR_RELATED_PARENT_ID));
        $this->assertSame(
            [Notification::TYPE_NOTE, Notification::TYPE_MENTION_IN_POST],
            $this->findWhereValue($whereRaw, Notification::FIELD_TYPE),
        );
    }

    public function testGetThrowsBadRequestOnInvalidGroupType(): void
    {
        $selectQueries = [];
        $updateQueries = [];
        $preparedIdLists = [];

        $service = $this->createService(
            notifications: [],
            selectQueries: $selectQueries,
            updateQueries: $updateQueries,
            preparedIdLists: $preparedIdLists,
        );

        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('Bad group.');

        $service->get('InvalidGroupType', 'Invalid_1', SearchParams::create()->withMaxSize(5));
    }

    public function testGetThrowsBadRequestOnMalformedRecordGroupId(): void
    {
        $selectQueries = [];
        $updateQueries = [];
        $preparedIdLists = [];

        $service = $this->createService(
            notifications: [],
            selectQueries: $selectQueries,
            updateQueries: $updateQueries,
            preparedIdLists: $preparedIdLists,
        );

        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('Bad ID.');

        $service->get(Notification::GROUP_TYPE_RECORD, 'Record_MissingEntityId', SearchParams::create()->withMaxSize(5));
    }

    public function testGetPropagatesForbiddenFromSelectBuilder(): void
    {
        $selectQueries = [];
        $updateQueries = [];
        $preparedIdLists = [];

        $service = $this->createService(
            notifications: [],
            selectQueries: $selectQueries,
            updateQueries: $updateQueries,
            preparedIdLists: $preparedIdLists,
            throwForbiddenInBuilder: true,
        );

        $this->expectException(Forbidden::class);

        $service->get(
            Notification::GROUP_TYPE_EMAIL_RECEIVED,
            Notification::GROUP_TYPE_EMAIL_RECEIVED,
            SearchParams::create()->withMaxSize(5),
        );
    }

    public function testGetWithRootLeafWhereItemHandlesNumberAndNonNumberWithoutThrowing(): void
    {
        // Case A: root leaf WhereItem with attribute = 'number' -> skips trimming without throwing.
        $notifications1 = [
            $this->createNotification('u1', false),
            $this->createNotification('r1', true),
            $this->createNotification('r2', true),
        ];

        $selectQueries1 = [];
        $updateQueries1 = [];
        $preparedIdLists1 = [];

        $service1 = $this->createService(
            notifications: $notifications1,
            selectQueries: $selectQueries1,
            updateQueries: $updateQueries1,
            preparedIdLists: $preparedIdLists1,
        );

        $leafNumberParams = $this->createMock(SearchParams::class);
        $leafNumberParams->method('getMaxSize')->willReturn(5);
        $leafNumberParams->method('getOffset')->willReturn(null);
        $leafNumberParams->method('withMaxSize')->willReturnSelf();
        $leafNumberParams->method('getWhere')->willReturn(
            WhereItem::fromRaw([
                'type' => WhereItem\Type::LESS_THAN,
                'attribute' => Notification::ATTR_NUMBER,
                'value' => 100,
            ])
        );

        $result1 = $service1->get(
            Notification::GROUP_TYPE_RECORD,
            'Record_Account_acc-1',
            $leafNumberParams,
        );

        $this->assertSame(['u1', 'r1', 'r2'], $this->extractIds($result1));
        $this->assertCount(1, $updateQueries1);
        $this->assertSame(['u1'], $this->extractMarkedIds($updateQueries1[0]));

        // Case B: root leaf WhereItem with non-number attribute -> does NOT throw, still trims unread prefix.
        $notifications2 = [
            $this->createNotification('u1', false),
            $this->createNotification('r1', true),
        ];

        $selectQueries2 = [];
        $updateQueries2 = [];
        $preparedIdLists2 = [];

        $service2 = $this->createService(
            notifications: $notifications2,
            selectQueries: $selectQueries2,
            updateQueries: $updateQueries2,
            preparedIdLists: $preparedIdLists2,
        );

        $leafOtherParams = $this->createMock(SearchParams::class);
        $leafOtherParams->method('getMaxSize')->willReturn(5);
        $leafOtherParams->method('getOffset')->willReturn(null);
        $leafOtherParams->method('withMaxSize')->willReturnSelf();
        $leafOtherParams->method('getWhere')->willReturn(
            WhereItem::fromRaw([
                'type' => WhereItem\Type::EQUALS,
                'attribute' => Notification::FIELD_TYPE,
                'value' => Notification::TYPE_NOTE,
            ])
        );

        $result2 = $service2->get(
            Notification::GROUP_TYPE_RECORD,
            'Record_Account_acc-1',
            $leafOtherParams,
        );

        $this->assertSame(['u1'], $this->extractIds($result2));
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result2->getTotal());
    }

    public function testGetWithNestedDepth2AndOrBeforeNumberSkipsTrimming(): void
    {
        $notifications = [
            $this->createNotification('u1', false),
            $this->createNotification('r1', true),
            $this->createNotification('r2', true),
        ];

        $selectQueries = [];
        $updateQueries = [];
        $preparedIdLists = [];

        $service = $this->createService(
            notifications: $notifications,
            selectQueries: $selectQueries,
            updateQueries: $updateQueries,
            preparedIdLists: $preparedIdLists,
        );

        // Depth-2/3 nested AND -> OR -> AND -> number < 100
        $searchParams = SearchParams::create()
            ->withMaxSize(5)
            ->withWhere(
                WhereItem::fromRaw([
                    'type' => WhereItem::TYPE_OR,
                    'value' => [
                        [
                            'type' => WhereItem::TYPE_AND,
                            'value' => [
                                [
                                    'type' => WhereItem\Type::LESS_THAN,
                                    'attribute' => Notification::ATTR_NUMBER,
                                    'value' => 100,
                                ],
                            ],
                        ],
                    ],
                ])
            );

        $result = $service->get(
            Notification::GROUP_TYPE_RECORD,
            'Record_Account_acc-1',
            $searchParams,
        );

        $this->assertSame(['u1', 'r1', 'r2'], $this->extractIds($result));
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $result->getTotal());
        $this->assertCount(1, $updateQueries);
        $this->assertSame(['u1'], $this->extractMarkedIds($updateQueries[0]));
        $this->assertFalse($this->findWhereValue($updateQueries[0]->getWhere()?->getRaw() ?? [], Notification::ATTR_READ));
    }

    public function testMarkAsReadByIdsEmitsReadFalseWhereAndChunksOver500UnreadIds(): void
    {
        $notifications = [];

        for ($i = 1; $i <= 505; $i++) {
            $notifications[] = $this->createNotification('u' . $i, false);
        }

        $selectQueries = [];
        $updateQueries = [];
        $preparedIdLists = [];

        $service = $this->createService(
            notifications: $notifications,
            selectQueries: $selectQueries,
            updateQueries: $updateQueries,
            preparedIdLists: $preparedIdLists,
        );

        $result = $service->get(
            Notification::GROUP_TYPE_EMAIL_RECEIVED,
            Notification::GROUP_TYPE_EMAIL_RECEIVED,
            SearchParams::create(),
        );

        $this->assertCount(505, $this->extractIds($result));
        $this->assertCount(2, $updateQueries);

        $chunk1Ids = $this->extractMarkedIds($updateQueries[0]);
        $chunk2Ids = $this->extractMarkedIds($updateQueries[1]);

        $this->assertCount(500, $chunk1Ids);
        $this->assertCount(5, $chunk2Ids);
        $this->assertSame('u1', $chunk1Ids[0]);
        $this->assertSame('u500', $chunk1Ids[499]);
        $this->assertSame(['u501', 'u502', 'u503', 'u504', 'u505'], $chunk2Ids);

        foreach ($updateQueries as $updateQuery) {
            $rawWhere = $updateQuery->getWhere()?->getRaw() ?? [];
            $this->assertSame('user-1', $this->findWhereValue($rawWhere, Notification::ATTR_USER_ID));
            $this->assertFalse($this->findWhereValue($rawWhere, Notification::ATTR_READ));
        }
    }

    public function testMarkAsReadPreservesNumericZeroIdAndSkipsEmptyOrNullIds(): void
    {
        $notifications = [
            $this->createNotification('0', false),
            $this->createNotification('', false),
            $this->createNotification(null, false),
            $this->createNotification('r1', true),
        ];

        $selectQueries = [];
        $updateQueries = [];
        $preparedIdLists = [];

        $service = $this->createService(
            notifications: $notifications,
            selectQueries: $selectQueries,
            updateQueries: $updateQueries,
            preparedIdLists: $preparedIdLists,
        );

        $service->get(
            Notification::GROUP_TYPE_RECORD,
            'Record_Account_acc-1',
            SearchParams::create()->withMaxSize(10),
        );

        $this->assertCount(1, $updateQueries);
        $this->assertSame(['0'], $this->extractMarkedIds($updateQueries[0]));
        $this->assertFalse($this->findWhereValue($updateQueries[0]->getWhere()?->getRaw() ?? [], Notification::ATTR_READ));
    }

    /**
     * @param list<Notification> $notifications
     * @param list<Select> $selectQueries
     * @param list<Update> $updateQueries
     * @param list<list<string>> $preparedIdLists
     * @param list<string> $aclCheckCalls
     */
    private function createService(
        array $notifications,
        array &$selectQueries,
        array &$updateQueries,
        array &$preparedIdLists,
        bool $aclAllowed = true,
        array &$aclCheckCalls = [],
        bool $throwForbiddenInBuilder = false,
    ): GroupAllService {
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            static fn (?string $entityType = null): EntityCollection => new EntityCollection([], $entityType)
        );
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use (&$updateQueries): PDOStatement {
                $this->assertInstanceOf(Update::class, $query);
                $updateQueries[] = $query;

                return $this->createMock(PDOStatement::class);
            }
        );
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        /** @var RDBRepository<Notification>&MockObject $notificationRepo */
        $notificationRepo = $this->createMock(RDBRepository::class);
        $notificationRepo->method('clone')->willReturnCallback(
            function (Select $query) use ($notifications, &$selectQueries): RDBSelectBuilder {
                /** @var RDBSelectBuilder<Notification>&MockObject $rdbBuilder */
                $rdbBuilder = $this->createMock(RDBSelectBuilder::class);
                $rdbBuilder->method('find')->willReturnCallback(
                    static function () use ($query, $notifications, &$selectQueries): EntityCollection {
                        $selectQueries[] = $query;

                        $offset = $query->getOffset() ?? 0;
                        $limit = $query->getLimit();
                        $slice = $limit !== null
                            ? array_slice($notifications, $offset, $limit)
                            : array_slice($notifications, $offset);

                        return new EntityCollection($slice, Notification::ENTITY_TYPE);
                    }
                );

                return $rdbBuilder;
            }
        );

        $entityManager
            ->method('getRDBRepositoryByClass')
            ->with(Notification::class)
            ->willReturn($notificationRepo);
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $entityManager->method('getEntityById')->willReturn($this->createMock(Entity::class));

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            static function (string $scope) use ($aclAllowed, &$aclCheckCalls): bool {
                $aclCheckCalls[] = $scope;

                return $aclAllowed;
            }
        );
        $acl->method('tryCheck')->willReturn($aclAllowed);

        $user = $this->createUser('user-1');

        $recordService = $this->createMock(RecordService::class);
        $recordService
            ->method('getRecordGroupNoteTypes')
            ->willReturn([Notification::TYPE_NOTE, Notification::TYPE_MENTION_IN_POST]);
        $recordService->method('getNoteGroupPartitionWhere')->willReturn([]);
        $recordService->method('getEmailGroupPartitionWhere')->willReturn([]);
        $recordService->method('canReadMissingRecord')->willReturn($aclAllowed);
        $recordService
            ->method('prepareCollection')
            ->willReturnCallback(
                static function (OrmCollection $collection, User $passedUser) use ($user, &$preparedIdLists): EntityCollection {
                    self::assertSame($user, $passedUser);

                    $items = [...$collection];
                    $preparedIdLists[] = array_values(
                        array_map(
                            static function (Notification $n): string {
                                $id = $n->get('id');

                                return is_string($id) ? $id : '';
                            },
                            $items
                        )
                    );

                    return new EntityCollection($items, Notification::ENTITY_TYPE);
                }
            );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturnCallback(
            function () use ($throwForbiddenInBuilder): CoreSelectBuilder {
                /** @var ?SearchParams $capturedParams */
                $capturedParams = null;

                /** @var CoreSelectBuilder&MockObject $coreBuilder */
                $coreBuilder = $this->createMock(CoreSelectBuilder::class);
                $coreBuilder->method('from')->with(Notification::ENTITY_TYPE)->willReturnSelf();
                $coreBuilder->method('withComplexExpressionsForbidden')->willReturnSelf();
                $coreBuilder->method('withSearchParams')->willReturnCallback(
                    static function (SearchParams $params) use ($coreBuilder, &$capturedParams): CoreSelectBuilder {
                        $capturedParams = $params;

                        return $coreBuilder;
                    }
                );
                $coreBuilder->method('buildQueryBuilder')->willReturnCallback(
                    static function () use (&$capturedParams, $throwForbiddenInBuilder): OrmSelectBuilder {
                        if ($throwForbiddenInBuilder) {
                            throw new Forbidden('Forbidden expression.');
                        }

                        $ormBuilder = OrmSelectBuilder::create()->from(Notification::ENTITY_TYPE);

                        if ($capturedParams !== null) {
                            $offset = $capturedParams->getOffset();
                            $maxSize = $capturedParams->getMaxSize();

                            if ($offset !== null || $maxSize !== null) {
                                $ormBuilder->limit($offset, $maxSize);
                            }
                        }

                        return $ormBuilder;
                    }
                );

                return $coreBuilder;
            }
        );

        return new GroupAllService(
            $entityManager,
            $acl,
            $user,
            $recordService,
            $selectBuilderFactory,
        );
    }

    private function createUser(string $id): User
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
            ],
            'relations' => [],
        ];

        $user = new User(
            User::ENTITY_TYPE,
            $defs,
            $this->createMock(EntityManager::class),
            $this->createMock(OrmHelper::class),
        );
        $user->set('id', $id);

        return $user;
    }

    private function createNotification(
        ?string $id,
        bool $read,
        string $type = Notification::TYPE_NOTE,
    ): Notification {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'read' => ['type' => AttributeType::BOOL],
                'type' => ['type' => AttributeType::VARCHAR],
            ],
            'relations' => [],
        ];

        $notification = new Notification(
            Notification::ENTITY_TYPE,
            $defs,
            $this->createMock(EntityManager::class),
        );
        $data = [
            'read' => $read,
            'type' => $type,
        ];

        if ($id !== null) {
            $data['id'] = $id;
        }

        $notification->set($data);

        return $notification;
    }

    /**
     * @param RecordCollection<Notification> $recordCollection
     * @return list<string>
     */
    private function extractIds(RecordCollection $recordCollection): array
    {
        $ids = [];

        foreach ($recordCollection->getCollection() as $notification) {
            $ids[] = $notification->getId();
        }

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function extractMarkedIds(Update $query): array
    {
        $rawWhere = $query->getWhere()?->getRaw() ?? [];
        $ids = $this->findWhereValue($rawWhere, Attribute::ID . '=');

        if ($ids === null) {
            $ids = $this->findWhereValue($rawWhere, Attribute::ID);
        }

        if (!is_array($ids)) {
            return [];
        }

        return array_values(array_map('strval', $ids));
    }

    /**
     * @param array<int|string, mixed> $where
     */
    private function findWhereValue(array $where, string $key): mixed
    {
        if (array_key_exists($key, $where)) {
            return $where[$key];
        }

        foreach ($where as $value) {
            if (is_array($value)) {
                $found = $this->findWhereValue($value, $key);

                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }
}
