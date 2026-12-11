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

namespace tests\unit\Espo\Tools\GlobalSearch;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Collection;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Text\FullTextSearch\DataComposer as FullTextDataComposer;
use Espo\Core\Select\Text\FullTextSearch\DataComposerFactory as FullTextDataComposerFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Defs\AttributeDefs;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\Union;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\Tools\GlobalSearch\Api\Get as GetAction;
use Espo\Tools\GlobalSearch\Service;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class GlobalSearchSecurityTest extends TestCase
{
    /**
     * @param array<string, mixed> $metaMap
     */
    private function createMetadataFromMap(array $metaMap): Metadata
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (array|string $path) use ($metaMap): mixed {
                $key = is_array($path) ? implode('.', $path) : $path;

                return $metaMap[$key] ?? null;
            }
        );

        return $metadata;
    }

    /**
     * @param array<string, mixed> $configMap
     */
    private function createConfigFromMap(array $configMap): Config
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => $configMap[$key] ?? null
        );

        return $config;
    }

    private function createService(
        EntityManager $entityManager,
        Metadata $metadata,
        Acl $acl,
        Config $config,
        ?SelectBuilderFactory $selectBuilderFactory = null,
        ?FullTextDataComposerFactory $ftFactory = null,
        ?ServiceContainer $serviceContainer = null,
        int $recordsPerPage = 20,
    ): Service {
        $appConfig = $this->createMock(ApplicationConfig::class);
        $appConfig->method('getRecordsPerPage')->willReturn($recordsPerPage);

        if (!$ftFactory) {
            $ftComposer = $this->createMock(FullTextDataComposer::class);
            $ftComposer->method('compose')->willReturn(null);
            $ftFactory = $this->createMock(FullTextDataComposerFactory::class);
            $ftFactory->method('create')->willReturn($ftComposer);
        }

        return new Service(
            $ftFactory,
            $selectBuilderFactory ?? $this->createMock(SelectBuilderFactory::class),
            $entityManager,
            $metadata,
            $acl,
            $config,
            $appConfig,
            $serviceContainer ?? $this->createMock(ServiceContainer::class),
        );
    }

    /**
     * @param array<string, mixed> $nameParams
     * @param array<string, mixed> $statusParams
     */
    private function createEntityDefsMock(
        bool $hasNameField = true,
        bool $nameNotStorable = false,
        array $nameParams = [],
        ?string $nameFieldType = FieldType::VARCHAR,
        ?string $statusField = null,
        bool $statusNotStorable = false,
        array $statusParams = [],
        bool $hasPersonParts = false,
    ): EntityDefs {
        $entityDefs = $this->createMock(EntityDefs::class);

        $nameFieldDefs = null;
        if ($hasNameField && $nameFieldType !== null) {
            $nameFieldDefs = $this->createMock(FieldDefs::class);
            $nameFieldDefs->method('getType')->willReturn($nameFieldType);
        }

        $makeAttr = function (bool $notStorable, array $params): AttributeDefs {
            $attr = $this->createMock(AttributeDefs::class);
            $attr->method('isNotStorable')->willReturn($notStorable);
            $attr->method('getParam')->willReturnCallback(
                static fn (string $p): mixed => $params[$p] ?? null
            );

            return $attr;
        };

        $attrs = [];
        if ($hasNameField) {
            $attrs[Field::NAME] = $makeAttr($nameNotStorable, $nameParams);
        }
        if ($statusField !== null) {
            $attrs[$statusField] = $makeAttr($statusNotStorable, $statusParams);
        }
        if ($hasPersonParts) {
            $attrs['firstName'] = $makeAttr(false, []);
            $attrs['lastName'] = $makeAttr(false, []);
        }

        $entityDefs->method('hasField')->willReturnCallback(
            static fn (string $f): bool => ($f === Field::NAME && $hasNameField) || ($statusField !== null && $f === $statusField)
        );
        $entityDefs->method('tryGetField')->willReturnCallback(
            static fn (string $f): ?FieldDefs => $f === Field::NAME ? $nameFieldDefs : null
        );
        $entityDefs->method('hasAttribute')->willReturnCallback(
            static fn (string $a): bool => isset($attrs[$a])
        );
        $entityDefs->method('getAttribute')->willReturnCallback(
            static fn (string $a): AttributeDefs => $attrs[$a] ?? throw new RuntimeException("Unexpected attribute: {$a}")
        );

        return $entityDefs;
    }

    /**
     * @param string[] $distinctEntityTypes
     */
    private function createPassthroughSelectBuilderFactory(
        ?string $forbiddenEntityType = null,
        ?string $badRequestEntityType = null,
        array $distinctEntityTypes = [],
    ): SelectBuilderFactory {
        $factory = $this->createMock(SelectBuilderFactory::class);
        $factory->method('create')->willReturnCallback(
            function () use ($forbiddenEntityType, $badRequestEntityType, $distinctEntityTypes): CoreSelectBuilder {
                $from = '';
                $builder = $this->createMock(CoreSelectBuilder::class);
                $builder->method('from')->willReturnCallback(
                    static function (string $et) use ($builder, &$from): CoreSelectBuilder {
                        $from = $et;

                        return $builder;
                    }
                );
                $builder->method('withStrictAccessControl')->willReturnSelf();
                $builder->method('withTextFilter')->willReturnSelf();
                $builder->method('build')->willReturnCallback(
                    static function () use (&$from, $forbiddenEntityType, $badRequestEntityType, $distinctEntityTypes): Select {
                        if ($from === $forbiddenEntityType) {
                            throw new Forbidden("No text filter fields.");
                        }
                        if ($from === $badRequestEntityType) {
                            throw new BadRequest("Bad text filter.");
                        }

                        $sb = SelectBuilder::create()->from($from);
                        if (in_array($from, $distinctEntityTypes, true)) {
                            $sb->distinct();
                        }

                        return $sb->build();
                    }
                );

                return $builder;
            }
        );

        return $factory;
    }

    // -------------------------------------------------------------------------
    // 1. Api\Get rejects empty/whitespace q before calling Service::find()
    // -------------------------------------------------------------------------

    public function testApiGetRejectsNullEmptyAndWhitespaceQuery(): void
    {
        $service = $this->createMock(Service::class);
        $service->expects($this->never())->method('find');

        $fetcher = $this->createMock(SearchParamsFetcher::class);
        $fetcher->expects($this->never())->method('fetch');

        $action = new GetAction($service, $fetcher);

        foreach ([null, '', '   ', "\t\r\n"] as $q) {
            $request = $this->createMock(Request::class);
            $request->method('getQueryParam')->with('q')->willReturn($q);

            $caught = false;
            try {
                $action->process($request);
            } catch (BadRequest) {
                $caught = true;
            }
            $this->assertTrue($caught, 'Api\Get must reject null/empty/whitespace `q` with BadRequest.');
        }
    }

    // -------------------------------------------------------------------------
    // 2. Service::find() validates offset/maxSize bounds & prevents int overflow/DoS
    // -------------------------------------------------------------------------

    public function testFindRejectsNegativeOrOverflowOffsetAndExcessiveMaxSize(): void
    {
        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('getQueryExecutor');

        $service = $this->createService(
            $em,
            $this->createMetadataFromMap([]),
            $this->createMock(Acl::class),
            $this->createConfigFromMap([
                'globalSearchEntityList' => ['Account'],
                'recordListMaxSizeLimit' => 200,
            ]),
        );

        foreach ([
            [-1, 10],
            [0, -1],
            [PHP_INT_MAX, 10],
            [1_000_000, 10],
        ] as [$offset, $maxSize]) {
            $caughtBad = false;
            try {
                $service->find('acme', $offset, $maxSize);
            } catch (BadRequest) {
                $caughtBad = true;
            }
            $this->assertTrue($caughtBad, "Expected BadRequest for offset={$offset}, maxSize={$maxSize}.");
        }

        $caughtMax = false;
        try {
            $service->find('acme', 0, 201);
        } catch (Forbidden) {
            $caughtMax = true;
        }
        $this->assertTrue($caughtMax, 'Expected Forbidden when maxSize exceeds recordListMaxSizeLimit.');

        $empty1 = $service->find('acme', 0, 0);
        $this->assertCount(0, $empty1->getCollection());

        $empty2 = $service->find('   ', 0, 10);
        $this->assertCount(0, $empty2->getCollection());
    }

    // -------------------------------------------------------------------------
    // 3. Scope ACL uses tryCheck, skips unsupported scopes, deduplicates, handles Forbidden vs BadRequest
    // -------------------------------------------------------------------------

    public function testFindUsesTryCheckSkipsUnsupportedScopesDeduplicatesAndHandlesForbiddenVsBadRequest(): void
    {
        $accountDefs = $this->createEntityDefsMock(hasNameField: true);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturnCallback(
            static fn (string $et): ?EntityDefs => match ($et) {
                'Account', 'Case', 'BadFilterEntity' => $accountDefs,
                default => null,
            }
        );

        $capturedUnion = null;
        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetch')->willReturn(false);
        $sth->expects($this->once())->method('closeCursor');

        $executor = $this->createMock(QueryExecutor::class);
        $executor->expects($this->once())->method('execute')->willReturnCallback(
            static function (Query $query) use (&$capturedUnion, $sth): PDOStatement {
                $capturedUnion = $query;

                return $sth;
            }
        );

        $rdbRepo = $this->createMock(RDBRepository::class);
        $nonRdbRepo = $this->createMock(Repository::class);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($executor);
        $em->method('hasRepository')->willReturnCallback(
            static fn (string $et): bool => in_array(
                $et,
                ['Account', 'Case', 'BadFilterEntity', 'Preferences', 'Settings', 'DisabledEntity'],
                true
            )
        );
        $em->method('getRepository')->willReturnCallback(
            static fn (string $et): Repository => $et === 'Preferences' ? $nonRdbRepo : $rdbRepo
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willThrowException(new NotImplemented('Must use tryCheck'));
        $acl->method('tryCheck')->willReturnCallback(
            static fn (string $et, string $action): bool => $action === Table::ACTION_READ && $et !== 'NoAclScope'
        );
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);

        $metadata = $this->createMetadataFromMap([
            'scopes.Account.entity' => true,
            'scopes.Case.entity' => true,
            'scopes.BadFilterEntity.entity' => true,
            'scopes.Stream.entity' => false,
            'scopes.DisabledEntity.entity' => true,
            'scopes.DisabledEntity.disabled' => true,
            'scopes.Preferences.entity' => true,
            'scopes.Settings.entity' => true,
            'entityDefs.Settings.skipRebuild' => true,
        ]);

        $service = $this->createService(
            $em,
            $metadata,
            $acl,
            $this->createConfigFromMap([
                'globalSearchEntityList' => [
                    'NoAclScope',
                    'Stream',
                    'DisabledEntity',
                    'Preferences',
                    'Settings',
                    'Case',      // SelectBuilder throws Forbidden -> must skip, not 500
                    'Account',
                    'Account',   // Duplicate -> must appear only once in UNION
                    '',
                ],
            ]),
            $this->createPassthroughSelectBuilderFactory(forbiddenEntityType: 'Case'),
        );

        $result = $service->find('acme', 5, 10);

        $this->assertCount(0, $result->getCollection());
        $this->assertInstanceOf(Union::class, $capturedUnion);
        $unionRaw = $capturedUnion->getRaw();
        $this->assertSame(5, $unionRaw['offset'] ?? null);
        $this->assertSame(11, $unionRaw['limit'] ?? null);

        /** @var Select[] $queries */
        $queries = $unionRaw['queries'] ?? [];
        $this->assertCount(1, $queries, 'Only 1 deduplicated, supported, non-forbidden entity query must be in UNION.');
        $this->assertSame(0, $queries[0]->getRaw()['offset'] ?? null);
        $this->assertSame(16, $queries[0]->getRaw()['limit'] ?? null, 'Subquery limit must equal offset + maxSize + 1.');

        // BadRequest from SelectBuilder::build() MUST propagate as BadRequest (HTTP 400), not RuntimeException (HTTP 500).
        $badService = $this->createService(
            $em,
            $metadata,
            $acl,
            $this->createConfigFromMap(['globalSearchEntityList' => ['BadFilterEntity']]),
            $this->createPassthroughSelectBuilderFactory(badRequestEntityType: 'BadFilterEntity'),
        );

        $caughtBad = false;
        try {
            $badService->find('bad', 0, 10);
        } catch (BadRequest) {
            $caughtBad = true;
        }
        $this->assertTrue($caughtBad, 'BadRequest from SelectBuilder must propagate as BadRequest.');
    }

    // -------------------------------------------------------------------------
    // 4. Readable personName + SELECT DISTINCT, forbidden name/status, non-selectable attributes & custom order fallback
    // -------------------------------------------------------------------------

    public function testFindPreservesPersonNameSelectUnderDistinctAndEnforcesSelectabilityAndFieldAcls(): void
    {
        // 1. Contact: readable personName (notStorable with array 'select' + custom 'order') + DISTINCT query
        //    MUST include 'firstName' and 'lastName' in UNION subquery select so MySQL ONLY_FULL_GROUP_BY & PostgreSQL succeed!
        $contactDefs = $this->createEntityDefsMock(
            hasNameField: true,
            nameNotStorable: true,
            nameParams: [
                'select' => ['select' => 'CONCAT(first_name, last_name)'],
                'order' => ['order' => [['firstName', '{direction}'], ['lastName', '{direction}']]],
            ],
            nameFieldType: FieldType::PERSON_NAME,
            hasPersonParts: true,
        );
        // 2. Lead: personName with name & status READ-FORBIDDEN -> MUST use ['id', 'name'] and ['VALUE:', 'firstName'/'lastName']!
        $leadDefs = $this->createEntityDefsMock(
            hasNameField: true,
            nameNotStorable: true,
            nameParams: ['select' => ['select' => 'CONCAT(first_name, last_name)']],
            nameFieldType: FieldType::PERSON_NAME,
            statusField: 'status',
            hasPersonParts: true,
        );
        // 3. Ticket: lacks 'name', has readable storable 'status'.
        $ticketDefs = $this->createEntityDefsMock(hasNameField: false, statusField: 'status');
        // 4. BadNameA: notStorable name with falsy select=[] + notStorable statusField with select=null -> BOTH omitted!
        $badNameADefs = $this->createEntityDefsMock(
            hasNameField: true,
            nameNotStorable: true,
            nameParams: ['select' => []],
            statusField: 'status',
            statusNotStorable: true,
        );
        // 5. BadNameB: name with noSelect=true or source='custom' -> omitted!
        $badNameBDefs = $this->createEntityDefsMock(
            hasNameField: true,
            nameNotStorable: false,
            nameParams: ['source' => 'custom'],
        );
        // 6. CustomOrder: non-person entity with custom 'order' param on 'name' under DISTINCT -> falls back to order('id')!
        $customOrderDefs = $this->createEntityDefsMock(
            hasNameField: true,
            nameParams: ['order' => ['order' => [['otherCol', '{direction}']]]],
        );

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturnCallback(
            static fn (string $et): ?EntityDefs => match ($et) {
                'Contact' => $contactDefs,
                'Lead' => $leadDefs,
                'Ticket' => $ticketDefs,
                'BadNameA' => $badNameADefs,
                'BadNameB' => $badNameBDefs,
                'CustomOrder' => $customOrderDefs,
                default => null,
            }
        );

        $capturedUnion = null;
        $rows = [
            ['id' => 'c1', 'entityType' => 'Contact'],
            ['id' => 'l1', 'entityType' => 'Lead'],
            ['id' => 't1', 'entityType' => 'Ticket'],
            ['id' => 'a1', 'entityType' => 'BadNameA'],
            ['id' => 'b1', 'entityType' => 'BadNameB'],
        ];
        $rowIdx = 0;

        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetch')->willReturnCallback(
            static function () use ($rows, &$rowIdx): array|false {
                return $rows[$rowIdx++] ?? false;
            }
        );
        $sth->expects($this->once())->method('closeCursor');

        $executor = $this->createMock(QueryExecutor::class);
        $executor->expects($this->once())->method('execute')->willReturnCallback(
            static function (Query $query) use (&$capturedUnion, $sth): PDOStatement {
                $capturedUnion = $query;

                return $sth;
            }
        );

        $capturedHydrationSelects = [];
        $repos = [];
        foreach (['Contact' => 'c1', 'Lead' => 'l1', 'Ticket' => 't1', 'BadNameA' => 'a1', 'BadNameB' => 'b1', 'CustomOrder' => 'co1'] as $et => $eid) {
            $e = $this->createMock(Entity::class);
            $e->method('getId')->willReturn($eid);
            $rdbSb = $this->createMock(RDBSelectBuilder::class);
            $rdbSb->expects($this->never())->method('findOne');
            $rdbSb->method('where')->willReturnSelf();
            $rdbSb->method('find')->willReturn(new EntityCollection([$e], $et));

            $repo = $this->createMock(RDBRepository::class);
            $repo->method('select')->willReturnCallback(
                static function (array $select) use (&$capturedHydrationSelects, $et, $rdbSb): RDBSelectBuilder {
                    $capturedHydrationSelects[$et] = $select;

                    return $rdbSb;
                }
            );
            $repos[$et] = $repo;
        }

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($executor);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturnCallback(static fn (string $et): RDBRepository => $repos[$et]);
        $em->method('getRDBRepository')->willReturnCallback(static fn (string $et): RDBRepository => $repos[$et]);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturnMap([
            ['Contact', Table::ACTION_READ, []],
            ['Lead', Table::ACTION_READ, [Field::NAME, 'status']],
            ['Ticket', Table::ACTION_READ, []],
            ['BadNameA', Table::ACTION_READ, []],
            ['BadNameB', Table::ACTION_READ, []],
            ['CustomOrder', Table::ACTION_READ, []],
        ]);

        $metadata = $this->createMetadataFromMap([
            'scopes.Contact.entity' => true,
            'scopes.Lead.entity' => true,
            'scopes.Lead.statusField' => 'status',
            'scopes.Ticket.entity' => true,
            'scopes.Ticket.statusField' => 'status',
            'scopes.BadNameA.entity' => true,
            'scopes.BadNameA.statusField' => 'status',
            'scopes.BadNameB.entity' => true,
            'scopes.CustomOrder.entity' => true,
        ]);

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->exactly(5))->method('prepareEntityForOutput');
        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->willReturn($recordService);

        $service = $this->createService(
            $em,
            $metadata,
            $acl,
            $this->createConfigFromMap([
                'globalSearchEntityList' => ['Contact', 'Lead', 'Ticket', 'BadNameA', 'BadNameB', 'CustomOrder'],
            ]),
            $this->createPassthroughSelectBuilderFactory(distinctEntityTypes: ['Contact', 'CustomOrder']),
            serviceContainer: $serviceContainer,
        );

        $result = $service->find('test', 0, 10);
        $this->assertCount(5, $result->getCollection());

        $this->assertInstanceOf(Union::class, $capturedUnion);
        /** @var Select[] $subQueries */
        $subQueries = $capturedUnion->getRaw()['queries'];
        $this->assertCount(6, $subQueries);

        // Contact (index 0): readable personName + DISTINCT -> selects 'name', 'firstName', 'lastName' and orders by 'name'.
        $contactSelect = $subQueries[0]->getRaw()['select'] ?? [];
        $this->assertContains(Field::NAME, $contactSelect);
        $this->assertContains('firstName', $contactSelect);
        $this->assertContains('lastName', $contactSelect);
        $this->assertCount(7, $contactSelect);

        // Lead (index 1): forbidden personName -> selects ['id', 'name'], ['VALUE:', 'firstName'], ['VALUE:', 'lastName'].
        $leadSelect = $subQueries[1]->getRaw()['select'] ?? [];
        $this->assertContains([Attribute::ID, Field::NAME], $leadSelect);
        $this->assertNotContains(Field::NAME, $leadSelect);
        $this->assertContains(['VALUE:', 'firstName'], $leadSelect);
        $this->assertContains(['VALUE:', 'lastName'], $leadSelect);
        $this->assertNotContains('firstName', $leadSelect);
        $this->assertNotContains('lastName', $leadSelect);
        $this->assertCount(7, $leadSelect);

        // Ticket (2), BadNameA (3), BadNameB (4): all select ['id', 'name'] and keep exact 7-column UNION width.
        foreach ([2, 3, 4] as $idx) {
            $sqSelect = $subQueries[$idx]->getRaw()['select'] ?? [];
            $this->assertContains([Attribute::ID, Field::NAME], $sqSelect);
            $this->assertNotContains(Field::NAME, $sqSelect);
            $this->assertCount(7, $sqSelect);
        }

        // CustomOrder (index 5): non-person with custom order param under DISTINCT -> falls back to ORDER BY id!
        $customOrderBy = $subQueries[5]->getRaw()['orderBy'] ?? [];
        $this->assertSame([[Attribute::ID, 'ASC']], $customOrderBy);

        // Hydration selects respect selectability & field READ ACLs:
        $this->assertSame([Attribute::ID, Field::NAME], $capturedHydrationSelects['Contact'] ?? null);
        $this->assertSame([Attribute::ID], $capturedHydrationSelects['Lead'] ?? null);
        $this->assertSame([Attribute::ID, 'status'], $capturedHydrationSelects['Ticket'] ?? null);
        $this->assertSame([Attribute::ID], $capturedHydrationSelects['BadNameA'] ?? null);
        $this->assertSame([Attribute::ID], $capturedHydrationSelects['BadNameB'] ?? null);
    }

    // -------------------------------------------------------------------------
    // 5. Batch hydration: eliminates N+1, preserves UNION order, deduplicates rows, validates entityType & pagination
    // -------------------------------------------------------------------------

    public function testFindBatchHydratesDeduplicatesPreservesUnionOrderAndNoCountPagination(): void
    {
        $defsObj = $this->createEntityDefsMock(hasNameField: true);
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn($defsObj);

        // maxSize = 2 -> UNION returns 3 valid distinct rows (maxSize + 1) plus a duplicate and an unexpected User row!
        $rows = [
            ['id' => 'a2', 'entityType' => 'Account'],
            ['id' => 'c1', 'entityType' => 'Contact'],
            ['id' => 'a2', 'entityType' => 'Account'], // Duplicate row -> must be deduplicated before hydration/prepare!
            ['id' => 'u1', 'entityType' => 'User'],    // Unexpected entityType NOT in UNION -> must be ignored!
            ['id' => 'a1', 'entityType' => 'Account'], // 3rd sentinel row triggers TOTAL_HAS_MORE (-1) and gets trimmed!
        ];
        $rowIdx = 0;

        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetch')->willReturnCallback(
            static function () use ($rows, &$rowIdx): array|false {
                return $rows[$rowIdx++] ?? false;
            }
        );
        $sth->expects($this->once())->method('closeCursor');

        $executor = $this->createMock(QueryExecutor::class);
        $executor->expects($this->once())->method('execute')->willReturn($sth);

        $a1 = $this->createMock(Entity::class);
        $a1->method('getId')->willReturn('a1');
        $a2 = $this->createMock(Entity::class);
        $a2->method('getId')->willReturn('a2');
        $c1 = $this->createMock(Entity::class);
        $c1->method('getId')->willReturn('c1');

        $accountSb = $this->createMock(RDBSelectBuilder::class);
        $accountSb->expects($this->never())->method('findOne');
        $accountSb->expects($this->once())->method('where')->with([Attribute::ID => ['a2', 'a1']])->willReturnSelf();
        $accountSb->expects($this->once())->method('find')->willReturn(new EntityCollection([$a1, $a2], 'Account'));

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->expects($this->once())->method('select')->with([Attribute::ID, Field::NAME])->willReturn($accountSb);

        $contactSb = $this->createMock(RDBSelectBuilder::class);
        $contactSb->expects($this->never())->method('findOne');
        $contactSb->expects($this->once())->method('where')->with([Attribute::ID => ['c1']])->willReturnSelf();
        $contactSb->expects($this->once())->method('find')->willReturn(new EntityCollection([$c1], 'Contact'));

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->expects($this->once())->method('select')->with([Attribute::ID, Field::NAME])->willReturn($contactSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($executor);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturnCallback(
            static fn (string $et): RDBRepository => match ($et) {
                'Account' => $accountRepo,
                'Contact' => $contactRepo,
                default => throw new RuntimeException("Must never fetch unexpected repository: {$et}"),
            }
        );
        $em->method('getRDBRepository')->willReturnCallback(
            static fn (string $et): RDBRepository => match ($et) {
                'Account' => $accountRepo,
                'Contact' => $contactRepo,
                default => throw new RuntimeException("Must never hydrate unexpected repository: {$et}"),
            }
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);

        $metadata = $this->createMetadataFromMap([
            'scopes.Account.entity' => true,
            'scopes.Contact.entity' => true,
        ]);

        $preparedIds = [];
        $recordService = $this->createMock(RecordService::class);
        $recordService->method('prepareEntityForOutput')->willReturnCallback(
            static function (Entity $e) use (&$preparedIds): void {
                $preparedIds[] = $e->getId();
            }
        );
        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->willReturn($recordService);

        $service = $this->createService(
            $em,
            $metadata,
            $acl,
            $this->createConfigFromMap(['globalSearchEntityList' => ['Account', 'Contact']]),
            $this->createPassthroughSelectBuilderFactory(),
            serviceContainer: $serviceContainer,
        );

        $result = $service->find('acme', 0, 2);

        $resultIds = [];
        foreach ($result->getCollection() as $entity) {
            $resultIds[] = $entity->getId();
        }

        // maxSize=2 with 3 distinct rows -> Collection::createNoCount trims 3rd sentinel row and sets total = TOTAL_HAS_MORE (-1)!
        $this->assertSame(['a2', 'c1'], $resultIds, 'Must preserve UNION order and trim maxSize+1 sentinel row.');
        $this->assertSame(Collection::TOTAL_HAS_MORE, $result->getTotal());
        // Duplicate ('Account', 'a2') must NOT invoke prepareEntityForOutput twice!
        $this->assertSame(['a2', 'c1', 'a1'], $preparedIds);
    }
}
