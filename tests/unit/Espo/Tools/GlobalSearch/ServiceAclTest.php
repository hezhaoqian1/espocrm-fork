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
use Espo\Core\Acl\Table as AclTable;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Text\FullTextSearch\Data as FullTextSearchData;
use Espo\Core\Select\Text\FullTextSearch\DataComposer;
use Espo\Core\Select\Text\FullTextSearch\DataComposerFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select as SelectQuery;
use Espo\ORM\Query\Union;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\GlobalSearch\Service as GlobalSearchService;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class ServiceAclTest extends TestCase
{
    /**
     * @param string[] $entityTypeList
     * @param array<string, array{
     *     hasName?: bool,
     *     isPerson?: bool,
     *     statusField?: ?string,
     *     ftsFields?: string[],
     *     ftsColumns?: string[],
     *     forbiddenFields?: string[],
     *     forbiddenAttributes?: string[],
     * }> $entitySpecs
     * @param list<array<string, mixed>> $unionRows
     * @param list<Union> $capturedUnions
     * @param array<string, list<string>> $capturedHydrationSelects
     * @param array<string, list<string>> $capturedFtsFilters
     */
    private function createService(
        array $entityTypeList,
        array $entitySpecs,
        array $unionRows = [],
        array &$capturedUnions = [],
        array &$capturedHydrationSelects = [],
        ?string $personNameFormat = null,
        array &$capturedFtsFilters = [],
    ): GlobalSearchService {
        $ftsFactory = $this->createMock(DataComposerFactory::class);
        $ftsFactory->method('create')->willReturnCallback(
            function (string $entityType) use ($entitySpecs, &$capturedFtsFilters): DataComposer {
                $spec = $entitySpecs[$entityType] ?? [];
                $ftsFields = $spec['ftsFields'] ?? [];
                $ftsColumns = $spec['ftsColumns'] ?? $ftsFields;

                $composer = $this->createMock(DataComposer::class);
                $composer->method('compose')->willReturnCallback(
                    function (string $filter) use ($entityType, $ftsFields, $ftsColumns, &$capturedFtsFilters): ?FullTextSearchData {
                        $capturedFtsFilters[$entityType][] = $filter;

                        if ($ftsFields === [] && $ftsColumns === []) {
                            return null;
                        }

                        $data = $this->createMock(FullTextSearchData::class);
                        $data->method('getFieldList')->willReturn($ftsFields);
                        $data->method('getColumnList')->willReturn($ftsColumns);
                        $data->method('getExpression')->willReturn(
                            Expr::create("MATCH_NATURAL_LANGUAGE:(" . implode(', ', $ftsColumns) . ", 'query')")
                        );

                        return $data;
                    }
                );

                return $composer;
            }
        );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturnCallback(
            function (): SelectBuilder {
                $entityType = '';
                $sb = $this->createMock(SelectBuilder::class);
                $sb->method('from')->willReturnCallback(function (string $type) use (&$entityType, $sb): SelectBuilder {
                    $entityType = $type;

                    return $sb;
                });
                $sb->method('withStrictAccessControl')->willReturnSelf();
                $sb->method('withTextFilter')->willReturnSelf();
                $sb->method('build')->willReturnCallback(
                    function () use (&$entityType): SelectQuery {
                        return SelectQuery::fromRaw(['from' => $entityType]);
                    }
                );

                return $sb;
            }
        );

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturnCallback(
            function (string $entityType) use ($entitySpecs): EntityDefs {
                $spec = $entitySpecs[$entityType] ?? [];
                $hasName = $spec['hasName'] ?? true;
                $isPerson = $spec['isPerson'] ?? false;
                $statusField = $spec['statusField'] ?? null;

                $entityDefs = $this->createMock(EntityDefs::class);
                $entityDefs->method('hasField')->willReturnCallback(
                    static fn (string $field): bool => match ($field) {
                        'name' => $hasName,
                        default => $statusField !== null && $field === $statusField,
                    }
                );
                $entityDefs->method('hasAttribute')->willReturnCallback(
                    static fn (string $attr): bool => match ($attr) {
                        'id' => true,
                        'name' => $hasName,
                        'firstName', 'lastName' => $isPerson,
                        default => $statusField !== null && $attr === $statusField,
                    }
                );
                $entityDefs->method('tryGetField')->willReturnCallback(
                    function (string $field) use ($hasName, $isPerson): ?FieldDefs {
                        if ($field !== 'name' || !$hasName) {
                            return null;
                        }
                        $fieldDefs = $this->createMock(FieldDefs::class);
                        $fieldDefs->method('getType')->willReturn(
                            $isPerson ? FieldType::PERSON_NAME : FieldType::VARCHAR
                        );

                        return $fieldDefs;
                    }
                );

                return $entityDefs;
            }
        );

        $rowIndex = 0;
        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetch')->willReturnCallback(
            static function () use ($unionRows, &$rowIndex): array|false {
                if (!isset($unionRows[$rowIndex])) {
                    return false;
                }

                return $unionRows[$rowIndex++];
            }
        );

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use (&$capturedUnions, $sth): PDOStatement {
                if ($query instanceof Union) {
                    $capturedUnions[] = $query;
                }

                return $sth;
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getRDBRepository')->willReturnCallback(
            function (string $entityType) use (&$capturedHydrationSelects): RDBRepository {
                $repo = $this->createMock(RDBRepository::class);
                $repo->method('select')->willReturnCallback(
                    function (array $select) use ($entityType, &$capturedHydrationSelects): RDBSelectBuilder {
                        /** @var list<string> $select */
                        $capturedHydrationSelects[$entityType] = $select;

                        $capturedIds = [];

                        $rdbSb = $this->createMock(RDBSelectBuilder::class);
                        $rdbSb->method('where')->willReturnCallback(
                            static function (array $where) use (&$capturedIds, $rdbSb): RDBSelectBuilder {
                                $idParam = $where['id'] ?? [];
                                $capturedIds = is_array($idParam) ? $idParam : [$idParam];

                                return $rdbSb;
                            }
                        );
                        $rdbSb->method('find')->willReturnCallback(
                            function () use ($entityType, &$capturedIds): EntityCollection {
                                $entities = [];

                                foreach ($capturedIds as $id) {
                                    $entity = $this->createMock(Entity::class);
                                    $entity->method('getEntityType')->willReturn($entityType);
                                    $entity->method('getId')->willReturn((string) $id);
                                    $entities[] = $entity;
                                }

                                return new EntityCollection($entities);
                            }
                        );

                        return $rdbSb;
                    }
                );

                return $repo;
            }
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (string $key) use ($entitySpecs): mixed {
                if (preg_match('/^scopes\.([^.]+)$/', $key, $m)) {
                    return isset($entitySpecs[$m[1]]) ? ['entity' => true] : null;
                }
                if (preg_match('/^scopes\.([^.]+)\.statusField$/', $key, $m)) {
                    return $entitySpecs[$m[1]]['statusField'] ?? null;
                }

                return null;
            }
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool =>
                $action === AclTable::ACTION_READ && isset($entitySpecs[$scope])
        );
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $scope): array => $entitySpecs[$scope]['forbiddenFields'] ?? []
        );
        $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope): array => $entitySpecs[$scope]['forbiddenAttributes'] ?? []
        );

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'globalSearchEntityList' => $entityTypeList,
                'personNameFormat' => $personNameFormat,
                default => null,
            }
        );

        $appConfig = $this->createMock(ApplicationConfig::class);
        $appConfig->method('getRecordsPerPage')->willReturn(20);

        $recordService = $this->createMock(RecordService::class);
        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->willReturn($recordService);

        return new GlobalSearchService(
            $ftsFactory,
            $selectBuilderFactory,
            $entityManager,
            $metadata,
            $acl,
            $config,
            $appConfig,
            $serviceContainer,
        );
    }

    public function testDisablesFtsRelevanceAndMasksForbiddenFieldsAndHandlesNamelessEntity(): void
    {
        $capturedUnions = [];
        $capturedHydrationSelects = [];

        $service = $this->createService(
            entityTypeList: ['Note', 'Case', 'Contact'],
            entitySpecs: [
                'Note' => [
                    'hasName' => false,
                    'ftsFields' => ['post'],
                    'ftsColumns' => ['post'],
                    'forbiddenFields' => ['post'],
                    'forbiddenAttributes' => ['post'],
                ],
                'Case' => [
                    'hasName' => true,
                    'statusField' => 'status',
                    'ftsFields' => ['name', 'description'],
                    'ftsColumns' => ['name', 'description'],
                    'forbiddenFields' => ['description', 'name', 'status'],
                    'forbiddenAttributes' => ['description', 'name', 'status'],
                ],
                'Contact' => [
                    'hasName' => true,
                    'isPerson' => true,
                    'ftsFields' => ['name'],
                    'ftsColumns' => ['firstName', 'lastName'],
                    'forbiddenFields' => [],
                    'forbiddenAttributes' => ['lastName'],
                ],
            ],
            unionRows: [
                ['id' => 'n1', 'entityType' => 'Note'],
                ['id' => 'c1', 'entityType' => 'Case'],
                ['id' => 'ct1', 'entityType' => 'Contact'],
            ],
            capturedUnions: $capturedUnions,
            capturedHydrationSelects: $capturedHydrationSelects,
        );

        $result = $service->find('query', 0, 10);
        $this->assertCount(3, $result->getCollection());
        $this->assertCount(1, $capturedUnions);

        $unionRaw = $capturedUnions[0]->getRaw();

        // None of the 3 entities may contribute FTS relevance when any FTS field/column is forbidden.
        $outerOrderColumns = array_map(
            static fn (array $item): string => (string) $item[0],
            $unionRaw['orderBy'] ?? []
        );
        $this->assertNotContains('relevance', $outerOrderColumns);

        /** @var SelectQuery[] $subQueries */
        $subQueries = $unionRaw['queries'];
        $this->assertCount(3, $subQueries);

        // 1. Note (nameless + forbidden 'post'): aliases id AS name, constant relevance, no MATCH.
        $noteRaw = $subQueries[0]->getRaw();
        $this->assertContains(['id', 'name'], $noteRaw['select']);
        $this->assertSame(['id'], $capturedHydrationSelects['Note']);
        foreach ($noteRaw['select'] as $item) {
            $expr = is_array($item) ? (string) $item[0] : (string) $item;
            $this->assertStringNotContainsString('MATCH_NATURAL_LANGUAGE', $expr);
        }

        // 2. Case (forbidden description, name, status): no MATCH, id AS name, VALUE: status, ORDER BY id.
        $caseRaw = $subQueries[1]->getRaw();
        $this->assertContains(['id', 'name'], $caseRaw['select']);
        $this->assertNotContains('name', $caseRaw['select']);
        $this->assertContains(['VALUE:', 'status'], $caseRaw['select']);
        $this->assertNotContains(['status', 'status'], $caseRaw['select']);
        $caseOrderCols = array_map(
            static fn ($order): string => $order->getExpression()->getValue(),
            $subQueries[1]->getOrder()
        );
        $this->assertSame(['id'], $caseOrderCols);
        $this->assertSame(['id'], $capturedHydrationSelects['Case']);
        foreach ($caseRaw['select'] as $item) {
            $expr = is_array($item) ? (string) $item[0] : (string) $item;
            $this->assertStringNotContainsString('MATCH_NATURAL_LANGUAGE', $expr);
        }

        // 3. Contact (forbidden lastName attribute): no MATCH, lastName masked, name falls back to id.
        $contactRaw = $subQueries[2]->getRaw();
        $this->assertContains(['id', 'name'], $contactRaw['select']);
        $this->assertNotContains('lastName', $contactRaw['select']);
        $this->assertContains(['VALUE:', 'lastName'], $contactRaw['select']);
        $contactOrderCols = array_map(
            static fn ($order): string => $order->getExpression()->getValue(),
            $subQueries[2]->getOrder()
        );
        $this->assertSame(['id'], $contactOrderCols);
        $this->assertSame(['id'], $capturedHydrationSelects['Contact']);
    }

    public function testPersonNameMiddleNameAclAndFtPrefixStripping(): void
    {
        // 1. Forbidden middleName under firstMiddleLast masks Contact.name in UNION & hydration.
        $unions1 = [];
        $hydration1 = [];
        $ftsFilters1 = [];
        $service1 = $this->createService(
            entityTypeList: ['Contact', 'KnowledgeBaseArticle', 'Case'],
            entitySpecs: [
                'Contact' => [
                    'hasName' => true,
                    'isPerson' => true,
                    'forbiddenFields' => ['middleName'],
                    'forbiddenAttributes' => ['middleName'],
                ],
                'KnowledgeBaseArticle' => [
                    'hasName' => true,
                    'ftsFields' => ['name', 'bodyPlain'],
                    'ftsColumns' => ['name', 'bodyPlain'],
                ],
                'Case' => [
                    'hasName' => true,
                    'ftsFields' => ['name', 'description'],
                    'ftsColumns' => ['name', 'description'],
                    'forbiddenFields' => ['description'],
                    'forbiddenAttributes' => ['description'],
                ],
            ],
            unionRows: [
                ['id' => 'ct1', 'entityType' => 'Contact'],
            ],
            capturedUnions: $unions1,
            capturedHydrationSelects: $hydration1,
            personNameFormat: 'firstMiddleLast',
            capturedFtsFilters: $ftsFilters1,
        );

        $service1->find('ft:secret', 0, 10);

        $this->assertSame(['secret'], $ftsFilters1['KnowledgeBaseArticle']);
        $this->assertSame(['secret'], $ftsFilters1['Case']);

        $unionRaw1 = $unions1[0]->getRaw();
        $outerOrders1 = array_map(static fn (array $item): string => (string) $item[0], $unionRaw1['orderBy'] ?? []);
        // Allowed KnowledgeBaseArticle still enables relevance ordering, while forbidden Case uses constant 1.1.
        $this->assertContains('relevance', $outerOrders1);

        /** @var SelectQuery[] $sub1 */
        $sub1 = $unionRaw1['queries'];
        $this->assertContains(['id', 'name'], $sub1[0]->getRaw()['select']);
        $this->assertNotContains('name', $sub1[0]->getRaw()['select']);
        $this->assertSame(['id'], $hydration1['Contact']);

        // Case (index 2) has no MATCH expression.
        foreach ($sub1[2]->getRaw()['select'] as $item) {
            $expr = is_array($item) ? (string) $item[0] : (string) $item;
            $this->assertStringNotContainsString('MATCH_NATURAL_LANGUAGE', $expr);
        }

        // 2. Forbidden middleName under default firstLast still allows Contact.name.
        $unions2 = [];
        $hydration2 = [];
        $service2 = $this->createService(
            entityTypeList: ['Contact'],
            entitySpecs: [
                'Contact' => [
                    'hasName' => true,
                    'isPerson' => true,
                    'forbiddenFields' => ['middleName'],
                    'forbiddenAttributes' => ['middleName'],
                ],
            ],
            unionRows: [
                ['id' => 'ct1', 'entityType' => 'Contact'],
            ],
            capturedUnions: $unions2,
            capturedHydrationSelects: $hydration2,
            personNameFormat: 'firstLast',
        );

        $service2->find('alice', 0, 10);

        /** @var SelectQuery[] $sub2 */
        $sub2 = $unions2[0]->getRaw()['queries'];
        $this->assertContains('name', $sub2[0]->getRaw()['select']);
        $this->assertSame(['id', 'name'], $hydration2['Contact']);
    }
}
