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
    // 3. Scope ACL checks READ & catches NotImplemented, skips disabled/non-entity scopes, deduplicates, handles Forbidden vs BadRequest
    // -------------------------------------------------------------------------

    public function testFindChecksScopeAclCatchesNotImplementedSkipsUnsupportedScopesDeduplicatesAndHandlesForbiddenVsBadRequest(): void
    {
        $accountDefs = $this->createEntityDefsMock(hasNameField: true);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturnCallback(
            static fn (string $et): EntityDefs => match ($et) {
                'Account', 'Case', 'BadFilterEntity' => $accountDefs,
                default => throw new RuntimeException("Unexpected getEntity: {$et}"),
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

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($executor);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            static function (string $et, ?string $action = null): bool {
                if ($et === 'NotImplScope') {
                    throw new NotImplemented('Scope ACL not implemented');
                }

                return $action === Table::ACTION_READ && $et !== 'NoAclScope';
            }
        );
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);

        $metadata = $this->createMetadataFromMap([
            'scopes.Account' => ['entity' => true],
            'scopes.Case' => ['entity' => true],
            'scopes.BadFilterEntity' => ['entity' => true],
            'scopes.Stream' => ['entity' => false],
            'scopes.DisabledEntity' => ['entity' => true, 'disabled' => true],
            'scopes.NotImplScope' => ['entity' => true],
        ]);

        $service = $this->createService(
            $em,
            $metadata,
            $acl,
            $this->createConfigFromMap([
                'globalSearchEntityList' => [
                    'NoAclScope',
                    'NotImplScope',   // checkScope throws NotImplemented -> must skip cleanly
                    'Stream',         // entity=false -> must skip
                    'DisabledEntity', // disabled=true -> must skip
                    'MissingScope',   // null metadata -> must skip
                    'Case',           // SelectBuilder throws Forbidden -> must skip, not 500
                    'Account',
                    'Account',        // Duplicate -> must appear only once in UNION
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
    // 4. Readable personName + SELECT DISTINCT, forbidden name/status/person parts & field/attribute ACLs
    // -------------------------------------------------------------------------

    public function testFindPreservesPersonNameSelectUnderDistinctAndEnforcesFieldAndAttributeAcls(): void
    {
        // 1. Contact: readable personName + DISTINCT -> includes 'name', 'firstName', 'lastName' in UNION subquery.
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
        // 2. Lead: personName with name & status READ-FORBIDDEN -> MUST use ['id', 'name'], ['VALUE:', 'firstName'/'lastName'], ['VALUE:', 'status']!
        $leadDefs = $this->createEntityDefsMock(
            hasNameField: true,
            nameNotStorable: true,
            nameParams: ['select' => ['select' => 'CONCAT(first_name, last_name)']],
            nameFieldType: FieldType::PERSON_NAME,
            statusField: 'status',
            hasPersonParts: true,
        );
        // 3. Ticket: lacks 'name', has readable 'status'.
        $ticketDefs = $this->createEntityDefsMock(hasNameField: false, statusField: 'status');
        // 4. PartialPerson: personName where firstName is forbidden by attribute ACL -> name must NOT be exposed, firstName must be ['VALUE:', 'firstName']!
        $partialPersonDefs = $this->createEntityDefsMock(
            hasNameField: true,
            nameNotStorable: true,
            nameFieldType: FieldType::PERSON_NAME,
            hasPersonParts: true,
        );

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturnCallback(
            static fn (string $et): EntityDefs => match ($et) {
                'Contact' => $contactDefs,
                'Lead' => $leadDefs,
                'Ticket' => $ticketDefs,
                'PartialPerson' => $partialPersonDefs,
                default => throw new RuntimeException("Unexpected getEntity: {$et}"),
            }
        );

        $capturedUnion = null;
        $rows = [
            ['id' => 'c1', 'entityType' => 'Contact'],
            ['id' => 'l1', 'entityType' => 'Lead'],
            ['id' => 't1', 'entityType' => 'Ticket'],
            ['id' => 'p1', 'entityType' => 'PartialPerson'],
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
        foreach (['Contact' => 'c1', 'Lead' => 'l1', 'Ticket' => 't1', 'PartialPerson' => 'p1'] as $et => $eid) {
            $e = $this->createMock(Entity::class);
            $e->method('getId')->willReturn($eid);
            $rdbSb = $this->createMock(RDBSelectBuilder::class);
            $rdbSb->expects($this->once())->method('where')->with([Attribute::ID => $eid])->willReturnSelf();
            $rdbSb->expects($this->once())->method('findOne')->willReturn($e);
            $rdbSb->expects($this->never())->method('find');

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
        $em->method('getRDBRepository')->willReturnCallback(static fn (string $et): RDBRepository => $repos[$et]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $et): array => $et === 'PartialPerson' ? ['firstName'] : []
        );
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $et): array => $et === 'Lead' ? [Field::NAME, 'status'] : []
        );

        $metadata = $this->createMetadataFromMap([
            'scopes.Contact' => ['entity' => true],
            'scopes.Lead' => ['entity' => true],
            'scopes.Lead.statusField' => 'status',
            'scopes.Ticket' => ['entity' => true],
            'scopes.Ticket.statusField' => 'status',
            'scopes.PartialPerson' => ['entity' => true],
        ]);

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->exactly(4))->method('prepareEntityForOutput');
        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->willReturn($recordService);

        $service = $this->createService(
            $em,
            $metadata,
            $acl,
            $this->createConfigFromMap([
                'globalSearchEntityList' => ['Contact', 'Lead', 'Ticket', 'PartialPerson'],
            ]),
            $this->createPassthroughSelectBuilderFactory(distinctEntityTypes: ['Contact']),
            serviceContainer: $serviceContainer,
        );

        $result = $service->find('test', 0, 10);
        $this->assertCount(4, $result->getCollection());

        $this->assertInstanceOf(Union::class, $capturedUnion);
        /** @var Select[] $subQueries */
        $subQueries = $capturedUnion->getRaw()['queries'];
        $this->assertCount(4, $subQueries);

        // Contact (index 0): readable personName + DISTINCT -> selects 'name', 'firstName', 'lastName' and orders by 'name'.
        $contactSelect = $subQueries[0]->getRaw()['select'] ?? [];
        $this->assertContains(Field::NAME, $contactSelect);
        $this->assertContains('firstName', $contactSelect);
        $this->assertContains('lastName', $contactSelect);
        $this->assertCount(8, $contactSelect);

        // Lead (index 1): forbidden personName & status -> selects ['id', 'name'], ['VALUE:', 'firstName'], ['VALUE:', 'lastName'], ['VALUE:', 'status'].
        $leadSelect = $subQueries[1]->getRaw()['select'] ?? [];
        $this->assertContains([Attribute::ID, Field::NAME], $leadSelect);
        $this->assertNotContains(Field::NAME, $leadSelect);
        $this->assertContains(['VALUE:', 'firstName'], $leadSelect);
        $this->assertContains(['VALUE:', 'lastName'], $leadSelect);
        $this->assertContains(['VALUE:', 'status'], $leadSelect);
        $this->assertNotContains('firstName', $leadSelect);
        $this->assertNotContains('lastName', $leadSelect);
        $this->assertCount(8, $leadSelect);

        // Ticket (index 2): lacks 'name', readable 'status' -> selects ['id', 'name'] and ['status', 'status'].
        $ticketSelect = $subQueries[2]->getRaw()['select'] ?? [];
        $this->assertContains([Attribute::ID, Field::NAME], $ticketSelect);
        $this->assertNotContains(Field::NAME, $ticketSelect);
        $this->assertContains(['status', 'status'], $ticketSelect);
        $this->assertCount(8, $ticketSelect);

        // PartialPerson (index 3): forbidden firstName -> 'name' & 'firstName' masked, 'lastName' allowed.
        $partialSelect = $subQueries[3]->getRaw()['select'] ?? [];
        $this->assertContains([Attribute::ID, Field::NAME], $partialSelect);
        $this->assertNotContains(Field::NAME, $partialSelect);
        $this->assertContains(['VALUE:', 'firstName'], $partialSelect);
        $this->assertNotContains('firstName', $partialSelect);
        $this->assertCount(8, $partialSelect);

        // Hydration selects respect field & attribute READ ACLs:
        $this->assertSame([Attribute::ID, Field::NAME], $capturedHydrationSelects['Contact'] ?? null);
        $this->assertSame([Attribute::ID], $capturedHydrationSelects['Lead'] ?? null);
        $this->assertSame([Attribute::ID, 'status'], $capturedHydrationSelects['Ticket'] ?? null);
        $this->assertSame([Attribute::ID], $capturedHydrationSelects['PartialPerson'] ?? null);
    }

    // -------------------------------------------------------------------------
    // 5. Hybrid batch hydration: findOne for 1 ID, find for >1 IDs, preserves UNION order, deduplicates rows, validates entityType & pagination
    // -------------------------------------------------------------------------

    public function testFindBatchHydratesDeduplicatesPreservesUnionOrderAndNoCountPagination(): void
    {
        $defsObj = $this->createEntityDefsMock(hasNameField: true);
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturn($defsObj);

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

        // >1 IDs -> batch hydration via find()
        $accountSb = $this->createMock(RDBSelectBuilder::class);
        $accountSb->expects($this->never())->method('findOne');
        $accountSb->expects($this->once())->method('where')->with([Attribute::ID => ['a2', 'a1']])->willReturnSelf();
        $accountSb->expects($this->once())->method('find')->willReturn(new EntityCollection([$a1, $a2], 'Account'));

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->expects($this->once())->method('select')->with([Attribute::ID, Field::NAME])->willReturn($accountSb);

        // 1 ID -> single-row hydration via findOne()
        $contactSb = $this->createMock(RDBSelectBuilder::class);
        $contactSb->expects($this->never())->method('find');
        $contactSb->expects($this->once())->method('where')->with([Attribute::ID => 'c1'])->willReturnSelf();
        $contactSb->expects($this->once())->method('findOne')->willReturn($c1);

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->expects($this->once())->method('select')->with([Attribute::ID, Field::NAME])->willReturn($contactSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($executor);
        $em->method('getRDBRepository')->willReturnCallback(
            static fn (string $et): RDBRepository => match ($et) {
                'Account' => $accountRepo,
                'Contact' => $contactRepo,
                default => throw new RuntimeException("Must never hydrate unexpected repository: {$et}"),
            }
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);

        $metadata = $this->createMetadataFromMap([
            'scopes.Account' => ['entity' => true],
            'scopes.Contact' => ['entity' => true],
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

        // maxSize=2 with 3 distinct rows -> caps returned collection at maxSize=2, skips unnecessary
        // prepareEntityForOutput on discarded sentinel row 'a1', and sets total = TOTAL_HAS_MORE (-1).
        $this->assertSame(['a2', 'c1'], $resultIds, 'Must preserve UNION order and trim maxSize+1 sentinel row.');
        $this->assertSame(Collection::TOTAL_HAS_MORE, $result->getTotal());
        // Duplicate ('Account', 'a2') must NOT invoke prepareEntityForOutput twice!
        $this->assertSame(['a2', 'c1'], $preparedIds);
    }

    // -------------------------------------------------------------------------
    // 6. Audit Fix #40 ([GS-2] & [GS-3]): Numeric-string recordListMaxSizeLimit & integer PDO row IDs
    // -------------------------------------------------------------------------

    public function testFindSupportsNumericStringMaxSizeLimitAndIntegerPdoRowIds(): void
    {
        $defsObj = $this->createEntityDefsMock(hasNameField: true);
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturn($defsObj);

        // Native PDO fetches (ATTR_STRINGIFY_FETCHES=false) may return integer PKs.
        $rows = [
            ['id' => 42, 'entityType' => 'Account'],
            ['id' => 43, 'entityType' => 'Account'],
            ['id' => 42, 'entityType' => 'Account'], // Duplicate int PK must also deduplicate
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

        $a42 = $this->createMock(Entity::class);
        $a42->method('getId')->willReturn('42');
        $a43 = $this->createMock(Entity::class);
        $a43->method('getId')->willReturn('43');

        $accountSb = $this->createMock(RDBSelectBuilder::class);
        $accountSb->expects($this->once())->method('where')->with([Attribute::ID => ['42', '43']])->willReturnSelf();
        $accountSb->expects($this->once())->method('find')->willReturn(new EntityCollection([$a43, $a42], 'Account'));

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->expects($this->once())->method('select')->with([Attribute::ID, Field::NAME])->willReturn($accountSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($executor);
        $em->method('getRDBRepository')->with('Account')->willReturn($accountRepo);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);

        $metadata = $this->createMetadataFromMap(['scopes.Account' => ['entity' => true]]);

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->exactly(2))->method('prepareEntityForOutput');
        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Account')->willReturn($recordService);

        // [GS-2] Numeric-string config '500' must allow maxSize=350 without spurious Forbidden!
        $service = $this->createService(
            $em,
            $metadata,
            $acl,
            $this->createConfigFromMap([
                'globalSearchEntityList' => ['Account'],
                'recordListMaxSizeLimit' => '500',
            ]),
            $this->createPassthroughSelectBuilderFactory(),
            serviceContainer: $serviceContainer,
        );

        $result = $service->find('acme', 0, 350);

        $ids = [];
        foreach ($result->getCollection() as $entity) {
            $ids[] = $entity->getId();
        }
        $this->assertSame(['42', '43'], $ids, 'Integer PDO row IDs must normalize to strings and preserve UNION order.');

        // Exceeding numeric-string limit ('500') must still throw Forbidden.
        $caught = false;
        try {
            $service->find('acme', 0, 501);
        } catch (Forbidden) {
            $caught = true;
        }
        $this->assertTrue($caught, 'maxSize > numeric-string recordListMaxSizeLimit must throw Forbidden.');

        // Malformed / overflowing string limits must safely fall back to DEFAULT_MAX_SIZE_LIMIT (200).
        foreach (['999999999999999999999999999', 'invalid', '-50', '0'] as $badLimit) {
            $fallbackService = $this->createService(
                $this->createMock(EntityManager::class),
                $metadata,
                $acl,
                $this->createConfigFromMap([
                    'globalSearchEntityList' => ['Account'],
                    'recordListMaxSizeLimit' => $badLimit,
                ]),
            );

            $caughtFallback = false;
            try {
                $fallbackService->find('acme', 0, 201);
            } catch (Forbidden) {
                $caughtFallback = true;
            }
            $this->assertTrue($caughtFallback, "Malformed limit '{$badLimit}' must fall back to default 200.");
        }
    }

    public function testF6SkipsFtsBelowMinLengthChecksSqlSelectabilityReverifiesEntityReadAndPreservesHasMore(): void
    {
        // 1. Query shorter than fullTextSearchMinLength=4 (without 'ft:' or FTS operators) must skip FTS relevance
        //    so non-FTS entities do not outrank FTS entities with constant 1.1 > 0.0.
        $ftComposer = $this->createMock(FullTextDataComposer::class);
        $ftComposer->expects($this->never())->method('compose');
        $ftFactory = $this->createMock(FullTextDataComposerFactory::class);
        $ftFactory->method('create')->willReturn($ftComposer);

        // 2. Entity with notStorable=true (no select expr) on name and noSelect=true on status must fall back cleanly!
        $accountDefs = $this->createEntityDefsMock(
            hasNameField: true,
            nameNotStorable: true,
            nameParams: [],
            statusField: 'status',
            statusNotStorable: false,
            statusParams: ['noSelect' => true],
        );

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($accountDefs);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            'scopes.Account' => ['entity' => true],
            'scopes.Account.statusField' => 'status',
            default => null,
        });

        // 3. UNION returns maxSize+1 (=3) rows, where row #2 fails Phase-2 acl->checkEntityRead() ->
        //    only 2 entities returned? Wait: maxSize=2, row #1 ok, row #2 denied by checkEntityRead, row #3 ok ->
        //    even after filtering/dedup, raw UNION rows (3) > maxSize (2) MUST report TOTAL_HAS_MORE (-1)!
        $unionRows = [
            ['id' => 'a-1', 'entityType' => 'Account'],
            ['id' => 'a-denied', 'entityType' => 'Account'],
            ['id' => 'a-3', 'entityType' => 'Account'],
        ];
        $rowIdx = 0;
        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetch')->willReturnCallback(static function () use ($unionRows, &$rowIdx): array|false {
            return $unionRows[$rowIdx++] ?? false;
        });

        $capturedUnion = null;
        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(function (Union $u) use (&$capturedUnion, $sth): PDOStatement {
            $capturedUnion = $u;

            return $sth;
        });

        $e1 = $this->createMock(Entity::class);
        $e1->method('getId')->willReturn('a-1');
        $e1->method('getEntityType')->willReturn('Account');
        $eDenied = $this->createMock(Entity::class);
        $eDenied->method('getId')->willReturn('a-denied');
        $eDenied->method('getEntityType')->willReturn('Account');
        $e3 = $this->createMock(Entity::class);
        $e3->method('getId')->willReturn('a-3');
        $e3->method('getEntityType')->willReturn('Account');

        $rdbSb = $this->createMock(RDBSelectBuilder::class);
        $rdbSb->method('where')->willReturnSelf();
        $rdbSb->method('find')->willReturn(new EntityCollection([$e1, $eDenied, $e3], 'Account'));

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('select')->willReturn($rdbSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($executor);
        $em->method('getRDBRepository')->with('Account')->willReturn($repo);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('checkEntityRead')->willReturnCallback(
            static fn (Entity $e): bool => $e->getId() !== 'a-denied'
        );

        $recordService = $this->createMock(RecordService::class);
        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Account')->willReturn($recordService);

        $service = $this->createService(
            $em,
            $metadata,
            $acl,
            $this->createConfigFromMap([
                'globalSearchEntityList' => ['Account'],
                'fullTextSearchMinLength' => 4,
            ]),
            $this->createPassthroughSelectBuilderFactory(),
            $ftFactory,
            $serviceContainer,
        );

        $result = $service->find('ab', 0, 2);

        $this->assertNotNull($capturedUnion);
        $unionRaw = $capturedUnion->getRaw();
        $outerOrderCols = array_map(static fn (array $o): string => (string) $o[0], $unionRaw['orderBy'] ?? []);
        $this->assertNotContains('relevance', $outerOrderCols, 'F6: query shorter than fullTextSearchMinLength must not sort by relevance.');

        /** @var Select $sub */
        $sub = $unionRaw['queries'][0];
        $subSelect = $sub->getRaw()['select'];
        $this->assertContains(['id', 'name'], $subSelect, 'F6: notStorable name without select expr must fall back to id AS name.');
        $this->assertNotContains('name', $subSelect);
        $this->assertContains(['VALUE:', 'status'], $subSelect, 'F6: noSelect statusField must fall back to VALUE:.');
        $this->assertNotContains(['status', 'status'], $subSelect);

        $returnedIds = [];
        foreach ($result->getCollection() as $entity) {
            $returnedIds[] = $entity->getId();
        }
        $this->assertSame(['a-1', 'a-3'], $returnedIds, 'F6: Phase-2 hydration must exclude entity denied by checkEntityRead().');
        $this->assertSame(
            \Espo\Core\Record\Collection::TOTAL_HAS_MORE,
            $result->getTotal(),
            'F6: TOTAL_HAS_MORE must reflect raw UNION row count > maxSize even when a row is filtered/deduped.'
        );
    }
}
