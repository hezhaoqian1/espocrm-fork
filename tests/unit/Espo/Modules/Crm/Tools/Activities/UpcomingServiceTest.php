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

use Closure;
use Espo\Core\Acl;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Converter as WhereConverter;
use Espo\Core\Select\Where\ConverterFactory as WhereConverterFactory;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Select\Where\Item\Data\DateTime as DateTimeWhereData;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Task;
use Espo\Modules\Crm\Tools\Activities\Upcoming\Params;
use Espo\Modules\Crm\Tools\Activities\UpcomingService;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\WhereItem as OrmWhereItem;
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
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class UpcomingServiceTest extends TestCase
{
    public function testResolvesPreferencesTimeZoneOnceAcrossMultipleActivityTypes(): void
    {
        $preferences = new Preferences(Preferences::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'timeZone' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $preferences->set('id', 'user-1');
        $preferences->set('timeZone', 'America/New_York');

        $preferencesFetchCount = 0;
        $capturedTimeZones = [];

        $harness = $this->createHarness(
            entityTypeList: ['Meeting', 'Call', 'Task'],
            unionRows: [],
            preferences: $preferences,
            preferencesFetchCount: $preferencesFetchCount,
            capturedTimeZones: $capturedTimeZones,
        );

        $result = $harness['service']->get('user-1', new Params(offset: 0, maxSize: 20));

        $this->assertSame(0, $result->getTotal());
        $this->assertSame(
            1,
            $preferencesFetchCount,
            'Preferences timeZone must be resolved once per UpcomingService::get() call.'
        );
        $this->assertSame(
            [
                'Meeting:America/New_York',
                'Meeting:America/New_York',
                'Call:America/New_York',
                'Call:America/New_York',
                'Task:America/New_York',
                'Task:America/New_York',
            ],
            $capturedTimeZones
        );
    }

    public function testResolvesApplicationConfigTimeZoneFallbackOnceAndZeroTimesWhenNoAllowedTypes(): void
    {
        $preferencesFetchCount = 0;
        $capturedTimeZones = [];

        $harness = $this->createHarness(
            entityTypeList: ['Meeting', 'Call'],
            unionRows: [],
            preferences: null,
            appTimeZone: 'Europe/Berlin',
            preferencesFetchCount: $preferencesFetchCount,
            capturedTimeZones: $capturedTimeZones,
        );

        $harness['service']->get('user-1', new Params(offset: 0, maxSize: 10));

        $this->assertSame(1, $preferencesFetchCount);
        $this->assertSame(
            [
                'Meeting:Europe/Berlin',
                'Meeting:Europe/Berlin',
                'Call:Europe/Berlin',
                'Call:Europe/Berlin',
            ],
            $capturedTimeZones
        );

        // Zero Preferences lookups when no entity types pass ACL/metadata checks.
        $zeroPrefsCount = 0;
        $zeroHarness = $this->createHarness(
            entityTypeList: ['Meeting', 'Call'],
            allowedEntityTypes: [],
            unionRows: [],
            preferencesFetchCount: $zeroPrefsCount,
        );

        $emptyResult = $zeroHarness['service']->get('user-1', new Params(offset: 0, maxSize: 10));

        $this->assertSame(0, $emptyResult->getTotal());
        $this->assertSame([], iterator_to_array($emptyResult->getCollection()));
        $this->assertSame(0, $zeroPrefsCount);
    }

    public function testSkipsCountQueryOnUnderFullFirstPageAndShortCircuitsEmptyRows(): void
    {
        $m1 = $this->createActivityEntity('Meeting', 'm1');
        $c1 = $this->createActivityEntity('Call', 'c1');

        $executedQueries = [];

        $harness = $this->createHarness(
            entityTypeList: ['Meeting', 'Call'],
            unionRows: [
                ['entityType' => 'Meeting', 'id' => 'm1'],
                ['entityType' => 'Call', 'id' => 'c1'],
            ],
            entitiesByType: [
                'Meeting' => ['m1' => $m1],
                'Call' => ['c1' => $c1],
            ],
            countResult: 999,
            executedQueries: $executedQueries,
        );

        $result = $harness['service']->get('user-1', new Params(offset: 0, maxSize: 20));

        $this->assertSame(2, $result->getTotal());
        $this->assertCount(
            1,
            $executedQueries,
            'Under-full first page must skip COUNT(*) query completely.'
        );
        $this->assertInstanceOf(Union::class, $executedQueries[0]);

        // Empty first page: 1 UNION query, 0 COUNT query, 0 hydration/parent/service queries.
        $emptyQueries = [];
        $repoCalls = [];
        $serviceContainerCalls = [];

        $emptyHarness = $this->createHarness(
            entityTypeList: ['Meeting', 'Call'],
            unionRows: [],
            executedQueries: $emptyQueries,
            repoQueryLog: $repoCalls,
            serviceContainerCalls: $serviceContainerCalls,
        );

        $emptyResult = $emptyHarness['service']->get('user-1', new Params(offset: 0, maxSize: 20));

        $this->assertSame(0, $emptyResult->getTotal());
        $this->assertSame([], iterator_to_array($emptyResult->getCollection()));
        $this->assertCount(1, $emptyQueries);
        $this->assertInstanceOf(Union::class, $emptyQueries[0]);
        $this->assertSame([], $repoCalls);
        $this->assertSame([], $serviceContainerCalls);
    }

    public function testExecutesUnionBeforeCountWhenFirstPageIsFullOrOffsetIsPositive(): void
    {
        // Case 1: Full page 1 (offset = 0, maxSize = 2, rows = 2) -> UNION first, COUNT second.
        $m1 = $this->createActivityEntity('Meeting', 'm1');
        $m2 = $this->createActivityEntity('Meeting', 'm2');

        $fullPageQueries = [];

        $fullHarness = $this->createHarness(
            entityTypeList: ['Meeting'],
            unionRows: [
                ['entityType' => 'Meeting', 'id' => 'm1'],
                ['entityType' => 'Meeting', 'id' => 'm2'],
            ],
            entitiesByType: [
                'Meeting' => ['m1' => $m1, 'm2' => $m2],
            ],
            countResult: 15,
            executedQueries: $fullPageQueries,
        );

        $fullResult = $fullHarness['service']->get('user-1', new Params(offset: 0, maxSize: 2));

        $this->assertSame(15, $fullResult->getTotal());
        $this->assertCount(2, $fullPageQueries);
        $this->assertInstanceOf(Union::class, $fullPageQueries[0]);
        $this->assertInstanceOf(Select::class, $fullPageQueries[1]);

        $unionRaw = $fullPageQueries[0]->getRaw();
        $this->assertSame(0, $unionRaw['offset']);
        $this->assertSame(2, $unionRaw['limit']);
        $this->assertNotEmpty($unionRaw['orderBy']);

        // Count query must wrap an unordered, unlimited UNION.
        /** @var Union $innerUnion */
        $innerUnion = $fullPageQueries[1]->getFromQuery();
        $this->assertInstanceOf(Union::class, $innerUnion);
        $innerRaw = $innerUnion->getRaw();
        $this->assertArrayNotHasKey('limit', $innerRaw);
        $this->assertArrayNotHasKey('offset', $innerRaw);
        $this->assertArrayNotHasKey('orderBy', $innerRaw);

        // Case 2: Positive offset with under-full page (offset = 2, maxSize = 10, rows = 1) -> still runs COUNT.
        $page2Queries = [];

        $page2Harness = $this->createHarness(
            entityTypeList: ['Meeting'],
            unionRows: [
                ['entityType' => 'Meeting', 'id' => 'm1'],
            ],
            entitiesByType: [
                'Meeting' => ['m1' => $m1],
            ],
            countResult: 3,
            executedQueries: $page2Queries,
        );

        $page2Result = $page2Harness['service']->get('user-1', new Params(offset: 2, maxSize: 10));

        $this->assertSame(3, $page2Result->getTotal());
        $this->assertCount(2, $page2Queries);
        $this->assertInstanceOf(Union::class, $page2Queries[0]);
        $this->assertInstanceOf(Select::class, $page2Queries[1]);

        // Case 3: Positive offset with empty page (past end) -> UNION + COUNT, 0 hydration queries.
        $pastEndQueries = [];
        $pastEndRepoLog = [];

        $pastEndHarness = $this->createHarness(
            entityTypeList: ['Meeting'],
            unionRows: [],
            countResult: 15,
            executedQueries: $pastEndQueries,
            repoQueryLog: $pastEndRepoLog,
        );

        $pastEndResult = $pastEndHarness['service']->get('user-1', new Params(offset: 20, maxSize: 10));

        $this->assertSame(15, $pastEndResult->getTotal());
        $this->assertSame([], iterator_to_array($pastEndResult->getCollection()));
        $this->assertCount(2, $pastEndQueries);
        $this->assertInstanceOf(Union::class, $pastEndQueries[0]);
        $this->assertInstanceOf(Select::class, $pastEndQueries[1]);
        $this->assertSame([], $pastEndRepoLog);
    }

    public function testZeroOrNullMaxSizeSkipsUnionDataQueryAndReturnsCount(): void
    {
        foreach ([0, null] as $maxSize) {
            $executedQueries = [];
            $repoLog = [];

            $harness = $this->createHarness(
                entityTypeList: ['Meeting', 'Call'],
                unionRows: [],
                countResult: 42,
                executedQueries: $executedQueries,
                repoQueryLog: $repoLog,
            );

            $result = $harness['service']->get('user-1', new Params(offset: 0, maxSize: $maxSize));

            $this->assertSame(42, $result->getTotal());
            $this->assertSame([], iterator_to_array($result->getCollection()));
            $this->assertCount(
                1,
                $executedQueries,
                'Zero or null maxSize must skip executing the UNION data query.'
            );
            $this->assertInstanceOf(Select::class, $executedQueries[0]);
            $this->assertSame([], $repoLog);
        }
    }

    public function testBatchesEntityHydrationByTypePreservesOrderHandlesConcurrentDeleteAndCachesServices(): void
    {
        $m1 = $this->createActivityEntity('Meeting', 'm1');
        $m2 = $this->createActivityEntity('Meeting', 'm2');
        $c1 = $this->createActivityEntity('Call', 'c1');
        $c2 = $this->createActivityEntity('Call', 'c2');
        $t1 = $this->createActivityEntity('Task', 't1');

        $repoQueryLog = [];
        $entityByIdCalls = [];
        $serviceContainerCalls = [];
        $preparedLog = [];

        $harness = $this->createHarness(
            entityTypeList: ['Meeting', 'Call', 'Task'],
            unionRows: [
                ['entityType' => 'Meeting', 'id' => 'm1'],
                ['entityType' => 'Call', 'id' => 'c1'],
                ['entityType' => 'Meeting', 'id' => 'm2'],
                ['entityType' => 'Task', 'id' => 't1'],
                ['entityType' => 'Meeting', 'id' => 'm-deleted'],
                ['entityType' => 'Call', 'id' => 'c2'],
            ],
            entitiesByType: [
                'Meeting' => ['m1' => $m1, 'm2' => $m2],
                'Call' => ['c1' => $c1, 'c2' => $c2],
                'Task' => ['t1' => $t1],
            ],
            repoQueryLog: $repoQueryLog,
            entityByIdCalls: $entityByIdCalls,
            serviceContainerCalls: $serviceContainerCalls,
            preparedLog: $preparedLog,
        );

        $result = $harness['service']->get('user-1', new Params(offset: 0, maxSize: 20));

        $this->assertSame(6, $result->getTotal());

        $items = iterator_to_array($result->getCollection());
        $this->assertSame(
            [
                'Meeting:m1',
                'Call:c1',
                'Meeting:m2',
                'Task:t1',
                'Meeting:m-deleted',
                'Call:c2',
            ],
            array_map(
                static fn (Entity $e): string => $e->getEntityType() . ':' . $e->getId(),
                $items
            )
        );

        // Concurrent-delete fallback is a new entity with id populated.
        $this->assertTrue($items[4]->isNew());
        $this->assertSame('m-deleted', $items[4]->getId());

        // No per-row getEntityById calls for RDB activities (only User + Preferences).
        $this->assertSame(
            ['User:user-1', 'Preferences:user-1'],
            $entityByIdCalls
        );

        // Exactly 1 batched query per entityType (3 total instead of 6).
        $this->assertSame(
            [
                ['entityType' => 'Meeting', 'select' => null, 'ids' => ['m1', 'm2', 'm-deleted']],
                ['entityType' => 'Call', 'select' => null, 'ids' => ['c1', 'c2']],
                ['entityType' => 'Task', 'select' => null, 'ids' => ['t1']],
            ],
            $repoQueryLog
        );

        // ServiceContainer::get() cached per entityType (3 calls total instead of 6).
        $this->assertSame(['Meeting', 'Call', 'Task'], $serviceContainerCalls);

        // prepareEntityForOutput called strictly in UNION order.
        $this->assertSame(
            [
                'Meeting:m1',
                'Call:c1',
                'Meeting:m2',
                'Task:t1',
                'Meeting:m-deleted',
                'Call:c2',
            ],
            $preparedLog
        );
    }

    public function testHydrationFallsBackForNonRdbRepositoryAndChunksLargeBatches(): void
    {
        // Non-RDB repository falls back to getEntityById().
        $custom1 = $this->createActivityEntity('CustomActivity', 'ca-1');
        $custom2 = $this->createActivityEntity('CustomActivity', 'ca-2');
        $entityByIdCalls = [];

        $nonRdbHarness = $this->createHarness(
            entityTypeList: ['CustomActivity'],
            unionRows: [
                ['entityType' => 'CustomActivity', 'id' => 'ca-1'],
                ['entityType' => 'CustomActivity', 'id' => 'ca-2'],
            ],
            entitiesByType: [
                'CustomActivity' => ['ca-1' => $custom1, 'ca-2' => $custom2],
            ],
            nonRdbTypes: ['CustomActivity'],
            entityByIdCalls: $entityByIdCalls,
        );

        $nonRdbResult = $nonRdbHarness['service']->get('user-1', new Params(offset: 0, maxSize: 20));
        $this->assertSame(2, $nonRdbResult->getTotal());
        $this->assertSame(
            ['ca-1', 'ca-2'],
            array_map(static fn (Entity $e): string => $e->getId(), iterator_to_array($nonRdbResult->getCollection()))
        );
        $this->assertSame(
            ['User:user-1', 'Preferences:user-1', 'CustomActivity:ca-1', 'CustomActivity:ca-2'],
            $entityByIdCalls
        );

        // 205 rows for one RDB type must chunk into [200, 5].
        $rows = [];
        $meetings = [];

        for ($i = 1; $i <= 205; $i++) {
            $id = 'm-' . $i;
            $rows[] = ['entityType' => 'Meeting', 'id' => $id];
            $meetings[$id] = $this->createActivityEntity('Meeting', $id);
        }

        $repoQueryLog = [];

        $chunkHarness = $this->createHarness(
            entityTypeList: ['Meeting'],
            unionRows: $rows,
            entitiesByType: ['Meeting' => $meetings],
            repoQueryLog: $repoQueryLog,
        );

        $chunkResult = $chunkHarness['service']->get('user-1', new Params(offset: 0, maxSize: 250));
        $this->assertSame(205, $chunkResult->getTotal());
        $this->assertCount(2, $repoQueryLog);
        $this->assertCount(200, $repoQueryLog[0]['ids']);
        $this->assertCount(5, $repoQueryLog[1]['ids']);
        $this->assertSame('m-1', $repoQueryLog[0]['ids'][0]);
        $this->assertSame('m-200', $repoQueryLog[0]['ids'][199]);
        $this->assertSame('m-201', $repoQueryLog[1]['ids'][0]);
        $this->assertSame('m-205', $repoQueryLog[1]['ids'][4]);
    }

    public function testBatchesParentNameLoadingWithSqlSelectabilityFallbacksAndFetchedSemantics(): void
    {
        $fallbackCalled = [];

        // 1. Storable Account parent (2 activities share same parent 'acc-1', 1 deleted parent 'acc-deleted').
        $mAcc1 = $this->createActivityEntity('Meeting', 'm-acc-1', 'Account', 'acc-1');
        $cAcc1 = $this->createActivityEntity('Call', 'c-acc-1', 'Account', 'acc-1');
        $mAccDeleted = $this->createActivityEntity('Meeting', 'm-acc-del', 'Account', 'acc-deleted', staleParentName: 'Stale Name');

        // 2. SQL-computed non-storable Contact parent (has 'select' param -> select [id, name]).
        $mContact = $this->createActivityEntity('Meeting', 'm-contact', 'Contact', 'con-1');

        // 3. Entity::FOREIGN non-storable parent -> select [id, name].
        $mForeign = $this->createActivityEntity('Meeting', 'm-foreign', 'ForeignNamed', 'fn-1');

        // 4. PHP-computed non-storable parent (no 'select' param -> full select, omit ->select()).
        $mPhp = $this->createActivityEntity('Meeting', 'm-php', 'PhpComputed', 'php-1');

        // 5. Empty parentId / empty parentType -> clears stale parentName + sets fetched.
        $mEmptyParent = $this->createActivityEntity('Meeting', 'm-empty', 'Account', null, staleParentName: 'Old');

        // 6. Dirty parentId (changed attribute) -> sets parentName, does NOT call setFetched.
        $mDirtyParentId = $this->createActivityEntity('Meeting', 'm-dirty-id', 'Account', 'acc-1');
        $mDirtyParentId->set('parentId', 'acc-2');

        // 7. Dirty parentType (changed attribute) -> sets parentName, does NOT call setFetched.
        $mDirtyParentType = $this->createActivityEntity('Meeting', 'm-dirty-type', 'Account', 'con-1');
        $mDirtyParentType->set('parentType', 'Contact');

        // 8. Fallback cases: non-RDB parent repo, missing defs parent, nameless parent.
        $mNonRdbParent = $this->createFallbackTrackingEntity('Meeting', 'm-nonrdb', 'NonRdbParent', 'nr-1', $fallbackCalled);
        $mMissingDefs = $this->createFallbackTrackingEntity('Meeting', 'm-nodefs', 'MissingDefsParent', 'md-1', $fallbackCalled);
        $mNameless = $this->createFallbackTrackingEntity('Meeting', 'm-nameless', 'NamelessParent', 'nl-1', $fallbackCalled);

        // 9. Unknown parentType (hasRepository === false) -> untouched.
        $mUnknown = $this->createActivityEntity('Meeting', 'm-unknown', 'GhostType', 'g-1', staleParentName: 'KeepMe');

        // 10. Non-CoreEntity (no link-parent) -> safely skipped.
        $plainEntity = new BaseEntity('Call', ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $plainEntity->set('id', 'c-plain');
        $plainEntity->setAsFetched();

        $acc1 = $this->createParentEntity('Account', 'acc-1', 'Acme Corp');
        $acc2 = $this->createParentEntity('Account', 'acc-2', 'Beta LLC');
        $con1 = $this->createParentEntity('Contact', 'con-1', 'Jane Doe');
        $fn1 = $this->createParentEntity('ForeignNamed', 'fn-1', 'Foreign Label');
        $php1 = $this->createParentEntity('PhpComputed', 'php-1', 'Computed Name');

        $repoQueryLog = [];
        $parentNameAtPrepareTime = [];

        $harness = $this->createHarness(
            entityTypeList: ['Meeting', 'Call'],
            unionRows: [
                ['entityType' => 'Meeting', 'id' => 'm-acc-1'],
                ['entityType' => 'Call', 'id' => 'c-acc-1'],
                ['entityType' => 'Meeting', 'id' => 'm-acc-del'],
                ['entityType' => 'Meeting', 'id' => 'm-contact'],
                ['entityType' => 'Meeting', 'id' => 'm-foreign'],
                ['entityType' => 'Meeting', 'id' => 'm-php'],
                ['entityType' => 'Meeting', 'id' => 'm-empty'],
                ['entityType' => 'Meeting', 'id' => 'm-dirty-id'],
                ['entityType' => 'Meeting', 'id' => 'm-dirty-type'],
                ['entityType' => 'Meeting', 'id' => 'm-nonrdb'],
                ['entityType' => 'Meeting', 'id' => 'm-nodefs'],
                ['entityType' => 'Meeting', 'id' => 'm-nameless'],
                ['entityType' => 'Meeting', 'id' => 'm-unknown'],
                ['entityType' => 'Call', 'id' => 'c-plain'],
            ],
            entitiesByType: [
                'Meeting' => [
                    'm-acc-1' => $mAcc1,
                    'm-acc-del' => $mAccDeleted,
                    'm-contact' => $mContact,
                    'm-foreign' => $mForeign,
                    'm-php' => $mPhp,
                    'm-empty' => $mEmptyParent,
                    'm-dirty-id' => $mDirtyParentId,
                    'm-dirty-type' => $mDirtyParentType,
                    'm-nonrdb' => $mNonRdbParent,
                    'm-nodefs' => $mMissingDefs,
                    'm-nameless' => $mNameless,
                    'm-unknown' => $mUnknown,
                ],
                'Call' => [
                    'c-acc-1' => $cAcc1,
                    'c-plain' => $plainEntity,
                ],
                'Account' => [
                    'acc-1' => $acc1,
                    'acc-2' => $acc2,
                ],
                'Contact' => [
                    'con-1' => $con1,
                ],
                'ForeignNamed' => [
                    'fn-1' => $fn1,
                ],
                'PhpComputed' => [
                    'php-1' => $php1,
                ],
            ],
            nonRdbTypes: ['NonRdbParent'],
            noRepositoryTypes: ['GhostType'],
            parentEntityDefs: [
                'Account' => [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'name' => ['type' => AttributeType::VARCHAR],
                    ],
                ],
                'Contact' => [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'firstName' => ['type' => AttributeType::VARCHAR],
                        'lastName' => ['type' => AttributeType::VARCHAR],
                        'name' => [
                            'type' => AttributeType::VARCHAR,
                            'notStorable' => true,
                            'select' => ['select' => "CONCAT:(firstName, ' ', lastName)"],
                        ],
                    ],
                ],
                'ForeignNamed' => [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'name' => [
                            'type' => Entity::FOREIGN,
                            'notStorable' => true,
                        ],
                    ],
                ],
                'PhpComputed' => [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'name' => [
                            'type' => AttributeType::VARCHAR,
                            'notStorable' => true,
                        ],
                    ],
                ],
                'NonRdbParent' => [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'name' => ['type' => AttributeType::VARCHAR],
                    ],
                ],
                'NamelessParent' => [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                    ],
                ],
                // MissingDefsParent intentionally omitted from defs.
            ],
            repoQueryLog: $repoQueryLog,
            onPrepareEntityForOutput: static function (Entity $e) use (&$parentNameAtPrepareTime): void {
                if ($e->hasAttribute('parentName')) {
                    $parentNameAtPrepareTime[$e->getId()] = $e->get('parentName');
                }
            },
        );

        $harness['service']->get('user-1', new Params(offset: 0, maxSize: 20));

        // Verify batched parent queries and SQL-selectability rules.
        $parentQueries = array_values(array_filter(
            $repoQueryLog,
            static fn (array $q): bool => !in_array($q['entityType'], ['Meeting', 'Call'], true)
        ));

        $this->assertSame(
            [
                ['entityType' => 'Account', 'select' => [Attribute::ID, Field::NAME], 'ids' => ['acc-1', 'acc-deleted', 'acc-2']],
                ['entityType' => 'Contact', 'select' => [Attribute::ID, Field::NAME], 'ids' => ['con-1']],
                ['entityType' => 'ForeignNamed', 'select' => [Attribute::ID, Field::NAME], 'ids' => ['fn-1']],
                ['entityType' => 'PhpComputed', 'select' => null, 'ids' => ['php-1']],
            ],
            $parentQueries
        );

        // Verify parentName values + fetched state.
        $this->assertSame('Acme Corp', $mAcc1->get('parentName'));
        $this->assertSame('Acme Corp', $mAcc1->getFetched('parentName'));
        $this->assertSame('Acme Corp', $cAcc1->get('parentName'));
        $this->assertSame('Acme Corp', $cAcc1->getFetched('parentName'));

        // Deleted parent clears stale parentName and marks fetched null.
        $this->assertNull($mAccDeleted->get('parentName'));
        $this->assertTrue($mAccDeleted->hasFetched('parentName'));
        $this->assertNull($mAccDeleted->getFetched('parentName'));

        // SQL-computed, foreign, and PHP-computed parents all loaded properly.
        $this->assertSame('Jane Doe', $mContact->get('parentName'));
        $this->assertSame('Jane Doe', $mContact->getFetched('parentName'));
        $this->assertSame('Foreign Label', $mForeign->get('parentName'));
        $this->assertSame('Computed Name', $mPhp->get('parentName'));

        // Empty parentId clears stale parentName and sets fetched null.
        $this->assertNull($mEmptyParent->get('parentName'));
        $this->assertTrue($mEmptyParent->hasFetched('parentName'));
        $this->assertNull($mEmptyParent->getFetched('parentName'));

        // Dirty parentId or parentType updates parentName without updating fetched value.
        $this->assertSame('Beta LLC', $mDirtyParentId->get('parentName'));
        $this->assertFalse($mDirtyParentId->hasFetched('parentName'));
        $this->assertSame('Jane Doe', $mDirtyParentType->get('parentName'));
        $this->assertFalse($mDirtyParentType->hasFetched('parentName'));

        // Fallbacks invoked cleanly for non-RDB, missing defs, and nameless parent types.
        $this->assertSame(['m-nonrdb', 'm-nodefs', 'm-nameless'], $fallbackCalled);

        // Unknown parent type left untouched.
        $this->assertSame('KeepMe', $mUnknown->get('parentName'));

        // parentName was already populated BEFORE prepareEntityForOutput() ran.
        $this->assertSame('Acme Corp', $parentNameAtPrepareTime['m-acc-1'] ?? null);
        $this->assertSame('Jane Doe', $parentNameAtPrepareTime['m-contact'] ?? null);
        $this->assertSame('Computed Name', $parentNameAtPrepareTime['m-php'] ?? null);
    }

    public function testParentNameBatchingChunksOverBatchSize(): void
    {
        $rows = [];
        $meetings = [];
        $accounts = [];

        for ($i = 1; $i <= 205; $i++) {
            $mId = 'm-' . $i;
            $aId = 'acc-' . $i;
            $rows[] = ['entityType' => 'Meeting', 'id' => $mId];
            $meetings[$mId] = $this->createActivityEntity('Meeting', $mId, 'Account', $aId);
            $accounts[$aId] = $this->createParentEntity('Account', $aId, 'Account ' . $i);
        }

        $repoQueryLog = [];

        $harness = $this->createHarness(
            entityTypeList: ['Meeting'],
            unionRows: $rows,
            entitiesByType: [
                'Meeting' => $meetings,
                'Account' => $accounts,
            ],
            parentEntityDefs: [
                'Account' => [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'name' => ['type' => AttributeType::VARCHAR],
                    ],
                ],
            ],
            repoQueryLog: $repoQueryLog,
        );

        $harness['service']->get('user-1', new Params(offset: 0, maxSize: 250));

        $accountQueries = array_values(array_filter(
            $repoQueryLog,
            static fn (array $q): bool => $q['entityType'] === 'Account'
        ));

        $this->assertCount(2, $accountQueries);
        $this->assertCount(200, $accountQueries[0]['ids']);
        $this->assertCount(5, $accountQueries[1]['ids']);
        $this->assertSame('Account 1', $meetings['m-1']->get('parentName'));
        $this->assertSame('Account 205', $meetings['m-205']->get('parentName'));
    }

    public function testMariaDbAndPostgresql17SqlParityWithNumericStringIds(): void
    {
        // Numeric-string IDs including leading-zero collision pair ('123' vs '0123') to verify PG 17 string quoting.
        $m123 = $this->createActivityEntity('Meeting', '123', 'Account', '456');
        $m0123 = $this->createActivityEntity('Meeting', '0123', 'Account', '0456');
        $t789 = $this->createActivityEntity('Task', '789', 'PhpComputed', '999');

        $acc456 = $this->createParentEntity('Account', '456', 'Numeric Account 456');
        $acc0456 = $this->createParentEntity('Account', '0456', 'Leading Zero Account 0456');
        $php999 = $this->createParentEntity('PhpComputed', '999', 'Numeric Computed 999');

        $executedQueries = [];
        $repoQueryLog = [];

        $harness = $this->createHarness(
            entityTypeList: ['Meeting', 'Task'],
            unionRows: [
                ['entityType' => 'Meeting', 'id' => '123'],
                ['entityType' => 'Meeting', 'id' => '0123'],
                ['entityType' => 'Task', 'id' => '789'],
            ],
            entitiesByType: [
                'Meeting' => ['123' => $m123, '0123' => $m0123],
                'Task' => ['789' => $t789],
                'Account' => ['456' => $acc456, '0456' => $acc0456],
                'PhpComputed' => ['999' => $php999],
            ],
            parentEntityDefs: [
                'Account' => [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'name' => ['type' => AttributeType::VARCHAR],
                    ],
                ],
                'PhpComputed' => [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'name' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    ],
                ],
            ],
            countResult: 10,
            executedQueries: $executedQueries,
            repoQueryLog: $repoQueryLog,
        );

        // Full page 1 (maxSize = 3, rows = 3) so both UNION and COUNT execute.
        $result = $harness['service']->get('user-1', new Params(offset: 0, maxSize: 3));

        $this->assertSame(10, $result->getTotal());
        $this->assertSame('Numeric Account 456', $m123->get('parentName'));
        $this->assertSame('Leading Zero Account 0456', $m0123->get('parentName'));
        $this->assertSame('Numeric Computed 999', $t789->get('parentName'));

        // Strictly verify all batch IDs passed to repositories are strings (never PHP int-coerced).
        foreach ($repoQueryLog as $entry) {
            foreach ($entry['ids'] as $id) {
                $this->assertIsString($id, 'Batch IDs must stay strict strings for PostgreSQL 17 parity.');
            }
        }

        // Compose every captured query on BOTH MysqlQueryComposer (MariaDB 11.4) and PostgresqlQueryComposer (PG 17).
        [$mysqlComposer, $pgComposer] = $this->createDualQueryComposers();

        $this->assertCount(2, $executedQueries);
        $this->assertInstanceOf(Union::class, $executedQueries[0]);
        $this->assertInstanceOf(Select::class, $executedQueries[1]);

        $mysqlUnionSql = $mysqlComposer->composeUnion($executedQueries[0]);
        $pgUnionSql = $pgComposer->composeUnion($executedQueries[0]);

        $this->assertStringContainsString('UNION', $mysqlUnionSql);
        $this->assertStringContainsString('ORDER BY `dateEndIsNull` ASC, `order` ASC, `dateStart` ASC, `dateEnd` ASC, `name` ASC LIMIT 0, 3', $mysqlUnionSql);
        $this->assertStringContainsString('UNION', $pgUnionSql);
        $this->assertStringContainsString('ORDER BY "dateEndIsNull" ASC, "order" ASC, "dateStart" ASC, "dateEnd" ASC, "name" ASC LIMIT 3 OFFSET 0', $pgUnionSql);

        $mysqlCountSql = $mysqlComposer->composeSelect($executedQueries[1]);
        $pgCountSql = $pgComposer->composeSelect($executedQueries[1]);

        $this->assertStringContainsString('SELECT COUNT(c.id) AS `count` FROM (', $mysqlCountSql);
        $this->assertStringNotContainsString('LIMIT', $mysqlCountSql);
        $this->assertStringContainsString('SELECT COUNT("c"."id") AS "count" FROM (', $pgCountSql);
        $this->assertStringNotContainsString('LIMIT', $pgCountSql);

        // Compose each batch hydration & parentName query on both dialects and assert string-quoted IN (...) clauses.
        foreach ($repoQueryLog as $entry) {
            $builder = OrmSelectBuilder::create()
                ->from($entry['entityType'])
                ->where([Attribute::ID => $entry['ids']]);

            if ($entry['select'] !== null) {
                $builder->select($entry['select']);
            }

            $selectQuery = $builder->build();
            $mysqlSql = $mysqlComposer->composeSelect($selectQuery);
            $pgSql = $pgComposer->composeSelect($selectQuery);

            if ($entry['entityType'] === 'Meeting') {
                $this->assertStringContainsString("meeting.id IN ('123','0123')", $mysqlSql);
                $this->assertStringContainsString('"meeting"."id" IN (\'123\',\'0123\')', $pgSql);
            } elseif ($entry['entityType'] === 'Account') {
                $this->assertStringContainsString('SELECT account.id AS `id`, account.name AS `name`', $mysqlSql);
                $this->assertStringContainsString("account.id IN ('456','0456')", $mysqlSql);
                $this->assertStringContainsString('SELECT "account"."id" AS "id", "account"."name" AS "name"', $pgSql);
                $this->assertStringContainsString('"account"."id" IN (\'456\',\'0456\')', $pgSql);
            } elseif ($entry['entityType'] === 'PhpComputed') {
                $this->assertStringContainsString("php_computed.id IN ('999')", $mysqlSql);
                $this->assertStringContainsString('"php_computed"."id" IN (\'999\')', $pgSql);
                $this->assertStringContainsString('php_computed.code AS `code`', $mysqlSql);
                $this->assertStringContainsString('"php_computed"."code" AS "code"', $pgSql);
            }
        }
    }

    /**
     * @return array{MysqlQueryComposer, PostgresqlQueryComposer}
     */
    private function createDualQueryComposers(): array
    {
        $rawMetadata = [
            'Meeting' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'dateStart' => ['type' => Entity::DATETIME],
                    'dateEnd' => ['type' => Entity::DATETIME],
                    'parentId' => ['type' => Entity::FOREIGN_ID],
                    'parentType' => ['type' => Entity::FOREIGN_TYPE],
                    'deleted' => ['type' => Entity::BOOL, 'default' => 0],
                ],
            ],
            'Task' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'dateStart' => ['type' => Entity::DATETIME],
                    'dateEnd' => ['type' => Entity::DATETIME],
                    'parentId' => ['type' => Entity::FOREIGN_ID],
                    'parentType' => ['type' => Entity::FOREIGN_TYPE],
                    'deleted' => ['type' => Entity::BOOL, 'default' => 0],
                ],
            ],
            'Account' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'deleted' => ['type' => Entity::BOOL, 'default' => 0],
                ],
            ],
            'PhpComputed' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'code' => ['type' => Entity::VARCHAR],
                    'name' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'deleted' => ['type' => Entity::BOOL, 'default' => 0],
                ],
            ],
        ];

        $provider = $this->createMock(MetadataDataProvider::class);
        $provider->method('get')->willReturn($rawMetadata);
        $ormMetadata = new OrmMetadata($provider);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            static fn (string $value): string => "'" . str_replace("'", "''", $value) . "'"
        );

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            static fn (string $entityType): Entity => new BaseEntity($entityType, $ormMetadata->get($entityType) ?? [])
        );

        return [
            new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata),
            new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata),
        ];
    }

    private function createActivityEntity(
        string $entityType,
        string $id,
        ?string $parentType = null,
        ?string $parentId = null,
        ?string $staleParentName = null,
        ?EntityManager $entityManager = null,
    ): CoreEntity {
        $entity = new CoreEntity($entityType, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'parentId' => ['type' => AttributeType::FOREIGN_ID],
                'parentType' => ['type' => AttributeType::FOREIGN_TYPE],
                'parentName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
            ],
        ], $entityManager ?? $this->createMock(EntityManager::class));
        $entity->set('id', $id);
        $entity->set('name', $entityType . ' ' . $id);
        $entity->set('parentType', $parentType);
        $entity->set('parentId', $parentId);

        if ($staleParentName !== null) {
            $entity->set('parentName', $staleParentName);
        }

        $entity->setAsFetched();

        return $entity;
    }

    /**
     * @param string[] $fallbackCalled
     */
    private function createFallbackTrackingEntity(
        string $entityType,
        string $id,
        string $parentType,
        string $parentId,
        array &$fallbackCalled,
    ): CoreEntity {
        $onFallback = static function (string $entityId) use (&$fallbackCalled): void {
            $fallbackCalled[] = $entityId;
        };

        $entity = new class ($entityType, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'parentId' => ['type' => AttributeType::FOREIGN_ID],
                'parentType' => ['type' => AttributeType::FOREIGN_TYPE],
                'parentName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
            ],
        ], $onFallback) extends CoreEntity {
            /**
             * @param array<string, mixed> $defs
             * @param Closure(string): void $onFallback
             */
            public function __construct(
                string $entityType,
                array $defs,
                private Closure $onFallback,
            ) {
                parent::__construct($entityType, $defs);
            }

            public function loadParentNameField(string $field): void
            {
                ($this->onFallback)($this->getId());
                $this->set($field . 'Name', 'Fallback:' . $this->get($field . 'Type'));
            }
        };

        $entity->set('id', $id);
        $entity->set('parentType', $parentType);
        $entity->set('parentId', $parentId);
        $entity->setAsFetched();

        return $entity;
    }

    private function createParentEntity(string $entityType, string $id, ?string $name): BaseEntity
    {
        $entity = new BaseEntity($entityType, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
        ]);
        $entity->set('id', $id);
        $entity->set('name', $name);
        $entity->setAsFetched();

        return $entity;
    }

    /**
     * @param string[] $entityTypeList
     * @param ?string[] $allowedEntityTypes
     * @param array<int, array<string, mixed>> $unionRows
     * @param array<string, array<int|string, Entity>> $entitiesByType
     * @param string[] $nonRdbTypes
     * @param string[] $noRepositoryTypes
     * @param array<string, array<string, mixed>> $parentEntityDefs
     * @param int $preferencesFetchCount
     * @param string[] $capturedTimeZones
     * @param Query[] $executedQueries
     * @param array<int, array{entityType: string, select: ?string[], ids: mixed[]}> $repoQueryLog
     * @param string[] $entityByIdCalls
     * @param string[] $serviceContainerCalls
     * @param string[] $preparedLog
     * @param ?callable(Entity): void $onPrepareEntityForOutput
     * @return array{service: UpcomingService}
     */
    private function createHarness(
        array $entityTypeList,
        array $unionRows,
        ?array $allowedEntityTypes = null,
        array $entitiesByType = [],
        array $nonRdbTypes = [],
        array $noRepositoryTypes = [],
        array $parentEntityDefs = [],
        ?Preferences $preferences = null,
        string $appTimeZone = 'UTC',
        int $countResult = 0,
        int &$preferencesFetchCount = 0,
        array &$capturedTimeZones = [],
        array &$executedQueries = [],
        array &$repoQueryLog = [],
        array &$entityByIdCalls = [],
        array &$serviceContainerCalls = [],
        array &$preparedLog = [],
        ?callable $onPrepareEntityForOutput = null,
    ): array {
        $allowedEntityTypes ??= $entityTypeList;

        $entityManager = $this->createMock(EntityManager::class);

        $user = new User(
            User::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                ],
            ],
            $entityManager,
            $this->createMock(OrmHelper::class),
        );
        $user->set('id', 'user-1');

        $whereConverterFactory = $this->createMock(WhereConverterFactory::class);
        $whereConverterFactory
            ->method('create')
            ->willReturnCallback(function (string $entityType) use (&$capturedTimeZones): WhereConverter {
                $converter = $this->createMock(WhereConverter::class);
                $converter
                    ->method('convert')
                    ->willReturnCallback(
                        static function (OrmSelectBuilder $qb, WhereItem $item) use ($entityType, &$capturedTimeZones): OrmWhereItem {
                            $data = $item->getData();
                            $tz = $data instanceof DateTimeWhereData ? $data->getTimeZone() : null;

                            if ($tz !== null) {
                                $capturedTimeZones[] = $entityType . ':' . $tz;
                            }

                            return Cond::equal(Expr::column('id'), '1');
                        }
                    );

                return $converter;
            });

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory
            ->method('create')
            ->willReturnCallback(function (): CoreSelectBuilder {
                $currentEntityType = 'Meeting';
                $builder = $this->createMock(CoreSelectBuilder::class);
                $builder->method('from')->willReturnCallback(
                    static function (string $entityType) use ($builder, &$currentEntityType): CoreSelectBuilder {
                        $currentEntityType = $entityType;

                        return $builder;
                    }
                );
                $builder->method('forUser')->willReturnSelf();
                $builder->method('withBoolFilter')->willReturnSelf();
                $builder->method('withStrictAccessControl')->willReturnSelf();
                $builder->method('withPrimaryFilter')->willReturnSelf();
                $builder->method('buildQueryBuilder')->willReturnCallback(
                    static function () use (&$currentEntityType): OrmSelectBuilder {
                        return OrmSelectBuilder::create()->from($currentEntityType);
                    }
                );

                return $builder;
            });

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static function (string $key, mixed $default = null) use ($entityTypeList): mixed {
                if ($key === 'activitiesEntityList') {
                    return $entityTypeList;
                }

                return $default;
            }
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (mixed $path) use ($allowedEntityTypes): mixed {
                if (is_array($path) && count($path) === 3 && $path[0] === 'scopes' && $path[2] === 'activity') {
                    return in_array($path[1], $allowedEntityTypes, true) && $path[1] !== Task::ENTITY_TYPE;
                }

                if (
                    is_array($path) &&
                    count($path) === 4 &&
                    $path[0] === 'entityDefs' &&
                    $path[2] === 'fields' &&
                    in_array($path[3], ['dateStart', 'dateEnd'], true)
                ) {
                    return in_array($path[1], $allowedEntityTypes, true);
                }

                return null;
            }
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->with($user, Acl\Permission::USER_CALENDAR)->willReturn(true);
        $acl->method('checkScope')->willReturnCallback(
            static fn (string $entityType): bool => in_array($entityType, $allowedEntityTypes, true)
        );

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor
            ->method('execute')
            ->willReturnCallback(
                function (Query $query) use ($unionRows, $countResult, &$executedQueries): PDOStatement {
                    $executedQueries[] = $query;

                    $sth = $this->createMock(PDOStatement::class);

                    if ($query instanceof Union) {
                        $sth->method('fetchAll')->willReturn($unionRows);
                    } else {
                        $sth->method('fetch')->willReturn(['count' => $countResult]);
                    }

                    return $sth;
                }
            );

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(
            static fn (string $entityType): bool => array_key_exists($entityType, $parentEntityDefs)
        );
        $defs->method('getEntity')->willReturnCallback(
            static fn (string $entityType): EntityDefs => EntityDefs::fromRaw(
                $parentEntityDefs[$entityType] ?? [],
                $entityType
            )
        );

        $repoCache = [];

        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $entityType): bool => !in_array($entityType, $noRepositoryTypes, true)
        );
        $entityManager->method('getEntityById')->willReturnCallback(
            static function (string $entityType, string $id) use (
                $user,
                $preferences,
                $entitiesByType,
                &$preferencesFetchCount,
                &$entityByIdCalls,
            ): ?Entity {
                $entityByIdCalls[] = $entityType . ':' . $id;

                if ($entityType === User::ENTITY_TYPE && $id === 'user-1') {
                    return $user;
                }

                if ($entityType === Preferences::ENTITY_TYPE) {
                    $preferencesFetchCount++;

                    return $preferences;
                }

                return $entitiesByType[$entityType][$id] ?? null;
            }
        );
        $entityManager->method('getNewEntity')->willReturnCallback(
            static function (string $entityType) use ($entityManager): CoreEntity {
                return new CoreEntity($entityType, [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'name' => ['type' => AttributeType::VARCHAR],
                        'parentId' => ['type' => AttributeType::FOREIGN_ID],
                        'parentType' => ['type' => AttributeType::FOREIGN_TYPE],
                        'parentName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    ],
                ], $entityManager);
            }
        );
        $entityManager->method('getRepository')->willReturnCallback(
            function (string $entityType) use (
                $nonRdbTypes,
                $entitiesByType,
                &$repoCache,
                &$repoQueryLog,
            ): Repository {
                if (isset($repoCache[$entityType])) {
                    return $repoCache[$entityType];
                }

                if (in_array($entityType, $nonRdbTypes, true)) {
                    /** @var Repository<Entity>&MockObject $nonRdb */
                    $nonRdb = $this->createMock(Repository::class);
                    $repoCache[$entityType] = $nonRdb;

                    return $nonRdb;
                }

                $repo = $this->createMockRdbRepository(
                    $entityType,
                    $entitiesByType[$entityType] ?? [],
                    $repoQueryLog
                );
                $repoCache[$entityType] = $repo;

                return $repo;
            }
        );

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer
            ->method('get')
            ->willReturnCallback(
                function (string $entityType) use (&$serviceContainerCalls, &$preparedLog, $onPrepareEntityForOutput): RecordService {
                    $serviceContainerCalls[] = $entityType;

                    /** @var RecordService<Entity>&MockObject $recordService */
                    $recordService = $this->createMock(RecordService::class);
                    $recordService
                        ->method('prepareEntityForOutput')
                        ->willReturnCallback(
                            static function (Entity $entity) use (&$preparedLog, $onPrepareEntityForOutput): void {
                                $preparedLog[] = $entity->getEntityType() . ':' . $entity->getId();

                                if ($onPrepareEntityForOutput !== null) {
                                    $onPrepareEntityForOutput($entity);
                                }
                            }
                        );

                    return $recordService;
                }
            );

        $applicationConfig = $this->createMock(ApplicationConfig::class);
        $applicationConfig->method('getTimeZone')->willReturn($appTimeZone);

        $service = new UpcomingService(
            whereConverterFactory: $whereConverterFactory,
            selectBuilderFactory: $selectBuilderFactory,
            config: $config,
            metadata: $metadata,
            acl: $acl,
            entityManager: $entityManager,
            serviceContainer: $serviceContainer,
            applicationConfig: $applicationConfig,
        );

        return ['service' => $service];
    }

    /**
     * @param array<int|string, Entity> $store
     * @param array<int, array{entityType: string, select: ?string[], ids: mixed[]}> $repoQueryLog
     * @return RDBRepository<Entity>&MockObject
     */
    private function createMockRdbRepository(
        string $entityType,
        array $store,
        array &$repoQueryLog,
    ): RDBRepository {
        /** @var RDBRepository<Entity>&MockObject $repo */
        $repo = $this->createMock(RDBRepository::class);

        $makeBuilder = function (?array $initialSelect = null) use ($entityType, $store, &$repoQueryLog): RDBSelectBuilder {
            /** @var ?string[] $selected */
            $selected = $initialSelect;
            /** @var mixed[] $whereIds */
            $whereIds = [];

            /** @var RDBSelectBuilder<Entity, EntityCollection<Entity>>&MockObject $builder */
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->method('select')->willReturnCallback(
                static function (mixed $cols) use ($builder, &$selected): RDBSelectBuilder {
                    /** @var string[] $colsList */
                    $colsList = is_array($cols) ? $cols : [(string) $cols];
                    $selected = $colsList;

                    return $builder;
                }
            );
            $builder->method('where')->willReturnCallback(
                static function (mixed $clause) use ($builder, &$whereIds): RDBSelectBuilder {
                    if (is_array($clause) && array_key_exists(Attribute::ID, $clause)) {
                        $val = $clause[Attribute::ID];
                        $whereIds = is_array($val) ? $val : [$val];
                    }

                    return $builder;
                }
            );
            $builder->method('sth')->willReturnSelf();
            $builder->method('find')->willReturnCallback(
                static function () use ($entityType, $store, &$repoQueryLog, &$selected, &$whereIds): EntityCollection {
                    $repoQueryLog[] = [
                        'entityType' => $entityType,
                        'select' => $selected,
                        'ids' => $whereIds,
                    ];

                    $matched = [];

                    foreach ($whereIds as $id) {
                        $key = (string) $id;

                        if (isset($store[$key])) {
                            $matched[] = $store[$key];
                        }
                    }

                    return new EntityCollection($matched, $entityType);
                }
            );

            return $builder;
        };

        $repo->method('select')->willReturnCallback(
            static function (mixed $cols) use ($makeBuilder): RDBSelectBuilder {
                /** @var string[] $colsList */
                $colsList = is_array($cols) ? $cols : [(string) $cols];

                return $makeBuilder($colsList);
            }
        );

        $repo->method('where')->willReturnCallback(
            static function (mixed $clause) use ($makeBuilder): RDBSelectBuilder {
                $builder = $makeBuilder(null);

                return $builder->where($clause);
            }
        );

        return $repo;
    }
}
