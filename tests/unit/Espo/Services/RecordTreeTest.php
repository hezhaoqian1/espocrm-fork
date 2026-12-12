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

namespace tests\unit\Espo\Services;

use Espo\Core\Acl;
use Espo\Core\Acl\Table as AclTable;
use Espo\Core\Api\Request;
use Espo\Core\Controllers\RecordTree as RecordTreeController;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\CreateParamsFetcher;
use Espo\Core\Record\DeleteParamsFetcher;
use Espo\Core\Record\FindParamsFetcher;
use Espo\Core\Record\Output\FilterProvider as OutputFilterProvider;
use Espo\Core\Record\ReadParamsFetcher;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Record\UpdateParamsFetcher;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Query\Select as SelectQuery;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\Services\RecordTree as RecordTreeService;
use Espo\Tools\CategoryTree\Record\ReadTreeParams;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

class RecordTreeTest extends TestCase
{
    private const ENTITY_TYPE = 'DocumentFolder';

    /**
     * @param array<string, BaseEntity> $nodes
     * @param array<string, bool> $readableMap
     * @param string[] $forbiddenFields
     * @param string[] $forbiddenAttributes
     * @param list<SelectQuery> $capturedQueries
     * @return RecordTreeService<Entity>
     */
    private function createService(
        array $nodes,
        array $readableMap,
        ?InjectableFactory $injectableFactory = null,
        ?int &$lookupCount = null,
        int $maxLookups = 0,
        array $forbiddenFields = [],
        array $forbiddenAttributes = [],
        array &$capturedQueries = [],
        int $maxFindQueries = 0,
    ): RecordTreeService {
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager
            ->method('getEntityById')
            ->willReturnCallback(
                function (string $entityType, string $id) use ($nodes, &$lookupCount, $maxLookups): ?Entity {
                    if ($lookupCount !== null) {
                        $lookupCount++;
                        if ($maxLookups > 0 && $lookupCount > $maxLookups) {
                            throw new AssertionFailedError(
                                "Infinite cycle traversal detected after {$lookupCount} lookups."
                            );
                        }
                    }

                    if ($entityType !== self::ENTITY_TYPE) {
                        return null;
                    }

                    return $nodes[$id] ?? null;
                }
            );
        $entityManager
            ->method('getNewEntity')
            ->willReturnCallback(fn (): BaseEntity => $this->createNode('seed', null, ''));

        $findCount = 0;

        $repository = $this->createMock(RDBRepository::class);
        $repository
            ->method('clone')
            ->willReturnCallback(
                function (SelectQuery $query) use (
                    $nodes,
                    $readableMap,
                    &$capturedQueries,
                    &$findCount,
                    $maxFindQueries
                ): RDBSelectBuilder {
                    $findCount++;
                    if ($maxFindQueries > 0 && $findCount > $maxFindQueries) {
                        throw new AssertionFailedError(
                            "Infinite getTreeInternal recursion detected after {$findCount} queries."
                        );
                    }

                    $capturedQueries[] = $query;

                    $whereClause = $query->getRaw()['whereClause'] ?? [];
                    $hasParentFilter = is_array($whereClause) && array_key_exists('parentId', $whereClause);
                    $parentFilter = $hasParentFilter ? $whereClause['parentId'] : null;

                    $matched = [];
                    foreach ($nodes as $id => $node) {
                        if (!($readableMap[$id] ?? false)) {
                            continue;
                        }

                        if ($hasParentFilter && $node->get('parentId') !== $parentFilter) {
                            continue;
                        }

                        // Return a fresh clone per query so output clearing doesn't mutate fixtures.
                        $matched[] = clone $node;
                    }

                    $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
                    $rdbSelectBuilder
                        ->method('find')
                        ->willReturn(new EntityCollection($matched, self::ENTITY_TYPE));

                    return $rdbSelectBuilder;
                }
            );
        $entityManager
            ->method('getRDBRepository')
            ->willReturn($repository);

        $acl = $this->createMock(Acl::class);
        $acl
            ->method('check')
            ->willReturnCallback(
                function (Entity|string $subject, ?string $action = null) use ($readableMap): bool {
                    if ($action !== AclTable::ACTION_READ) {
                        return false;
                    }

                    if (is_string($subject)) {
                        return $subject === self::ENTITY_TYPE;
                    }

                    return $readableMap[$subject->getId()] ?? false;
                }
            );
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn($forbiddenFields);
        $acl->method('getScopeForbiddenAttributeList')->willReturn($forbiddenAttributes);

        if ($injectableFactory === null) {
            $outputFilterProvider = $this->createMock(OutputFilterProvider::class);
            $outputFilterProvider->method('get')->willReturn([]);

            $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
            $selectBuilderFactory
                ->method('create')
                ->willReturnCallback(function (): SelectBuilder {
                    $sb = $this->createMock(SelectBuilder::class);
                    $sb->method('from')->willReturnSelf();
                    $sb->method('withStrictAccessControl')->willReturnSelf();
                    $sb->method('withSearchParams')->willReturnSelf();
                    $sb->method('buildQueryBuilder')->willReturnCallback(
                        fn (): OrmSelectBuilder => OrmSelectBuilder::create()->from(self::ENTITY_TYPE)
                    );

                    return $sb;
                });

            $injectableFactory = $this->createMock(InjectableFactory::class);
            $injectableFactory
                ->method('createWithBinding')
                ->willReturnCallback(
                    function (string $className) use ($selectBuilderFactory, $outputFilterProvider): object {
                        if ($className === SelectBuilderFactory::class) {
                            return $selectBuilderFactory;
                        }

                        if ($className === OutputFilterProvider::class) {
                            return $outputFilterProvider;
                        }

                        throw new AssertionFailedError("Unexpected createWithBinding({$className}).");
                    }
                );
        }

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(null);

        /** @var RecordTreeService<Entity> $service */
        $service = new RecordTreeService(
            $this->createMock(SelectBuilderFactory::class),
            self::ENTITY_TYPE
        );
        $service->setEntityManager($entityManager);
        $service->setAcl($acl);
        $service->setUser($this->createMock(User::class));
        $service->setMetadata($metadata);
        $service->setInjectableFactory($injectableFactory);

        return $service;
    }

    private function createNode(
        string $id,
        ?string $parentId,
        string $name = '',
        ?string $parentName = null,
        ?string $description = null,
        int $order = 0,
    ): BaseEntity {
        $entity = new BaseEntity(self::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'description' => ['type' => AttributeType::TEXT],
                'parentId' => ['type' => AttributeType::FOREIGN_ID],
                'parentName' => ['type' => AttributeType::FOREIGN],
                'order' => ['type' => AttributeType::INT],
                'childList' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
            ],
        ]);

        $entity->set([
            'id' => $id,
            'name' => $name,
            'description' => $description,
            'parentId' => $parentId,
            'parentName' => $parentName,
            'order' => $order,
        ]);

        return $entity;
    }

    public function testGetTreeItemPathEnforcesRecordLevelReadAcl(): void
    {
        $nodes = [
            'root' => $this->createNode('root', null, 'Public Root'),
            'pub-mid' => $this->createNode('pub-mid', 'root', 'Public Mid', 'Public Root'),
            'pub-leaf' => $this->createNode('pub-leaf', 'pub-mid', 'Public Leaf', 'Public Mid'),
            'secret' => $this->createNode('secret', 'root', 'Secret Folder', 'Public Root'),
            'child-under-secret' => $this->createNode('child-under-secret', 'secret', 'Shared Child', 'Secret Folder'),
            'secret-leaf' => $this->createNode('secret-leaf', 'child-under-secret', 'Secret Leaf', 'Shared Child'),
        ];
        $readable = [
            'root' => true,
            'pub-mid' => true,
            'pub-leaf' => true,
            'secret' => false,
            'child-under-secret' => true,
            'secret-leaf' => false,
        ];

        $service = $this->createService($nodes, $readable);

        // Legitimate readable chain preserves full root-to-leaf order.
        $this->assertSame(['root', 'pub-mid', 'pub-leaf'], $service->getTreeItemPath('pub-leaf'));

        // Unreadable target must return [] (indistinguishable from nonexistent ID).
        $this->assertSame([], $service->getTreeItemPath('secret'));
        $this->assertSame([], $service->getTreeItemPath('secret-leaf'));
        $this->assertSame([], $service->getTreeItemPath('does-not-exist'));

        // Readable child under unreadable ancestor stops before unreadable ancestor.
        $this->assertSame(['child-under-secret'], $service->getTreeItemPath('child-under-secret'));
    }

    public function testGetTreeItemPathRespectsForbiddenParentField(): void
    {
        $nodes = [
            'root' => $this->createNode('root', null, 'Public Root'),
            'pub-mid' => $this->createNode('pub-mid', 'root', 'Public Mid', 'Public Root'),
            'pub-leaf' => $this->createNode('pub-leaf', 'pub-mid', 'Public Leaf', 'Public Mid'),
            'secret' => $this->createNode('secret', 'root', 'Secret Folder', 'Public Root'),
        ];
        $readable = [
            'root' => true,
            'pub-mid' => true,
            'pub-leaf' => true,
            'secret' => false,
        ];

        $service = $this->createService(
            $nodes,
            $readable,
            forbiddenFields: ['parent'],
            forbiddenAttributes: ['parentId', 'parentName'],
        );

        // Readable node returns only itself (no parent hierarchy traversal).
        $this->assertSame(['pub-leaf'], $service->getTreeItemPath('pub-leaf'));
        // Unreadable node still returns [].
        $this->assertSame([], $service->getTreeItemPath('secret'));
    }

    public function testGetTreeItemPathTerminatesOnCyclicParentChain(): void
    {
        $nodes = [
            'a' => $this->createNode('a', 'b', 'A'),
            'b' => $this->createNode('b', 'a', 'B'),
            'self' => $this->createNode('self', 'self', 'Self'),
        ];
        $readable = [
            'a' => true,
            'b' => true,
            'self' => true,
        ];

        $lookups = 0;
        $service = $this->createService($nodes, $readable, lookupCount: $lookups, maxLookups: 10);

        $this->assertSame(['b', 'a'], $service->getTreeItemPath('a'));
        $this->assertSame(2, $lookups);

        $lookups = 0;
        $this->assertSame(['self'], $service->getTreeItemPath('self'));
        $this->assertSame(1, $lookups);
    }

    public function testGetCategoryDataEnforcesRecordAndFieldLevelAclAndDanglingParent(): void
    {
        $nodes = [
            'root' => $this->createNode('root', null, 'Public Root'),
            'pub-mid' => $this->createNode('pub-mid', 'root', 'Public Mid', 'Public Root'),
            'secret' => $this->createNode('secret', 'root', 'Top Secret Parent', 'Public Root'),
            'child' => $this->createNode('child', 'secret', 'Shared Child', 'Top Secret Parent'),
            'dangling' => $this->createNode('dangling', 'missing-parent', 'Dangling Child', 'Ghost Parent'),
            'empty-parent' => $this->createNode('empty-parent', '', 'Empty Parent Child', 'Stale Parent'),
        ];
        $readable = [
            'root' => true,
            'pub-mid' => true,
            'secret' => false,
            'child' => true,
            'dangling' => true,
            'empty-parent' => true,
        ];

        // 1. Unrestricted fields: readable upper returned, unreadable / dangling / empty upper masked.
        $service = $this->createService($nodes, $readable);

        $publicData = $service->getCategoryData('pub-mid');
        $this->assertNotNull($publicData);
        $this->assertSame('root', $publicData->upperId);
        $this->assertSame('Public Root', $publicData->upperName);
        $this->assertSame('Public Mid', $publicData->name);

        foreach (['child', 'dangling', 'empty-parent'] as $maskedId) {
            $maskedData = $service->getCategoryData($maskedId);
            $this->assertNotNull($maskedData);
            $this->assertNull($maskedData->upperId, "Expected null upperId for '{$maskedId}'.");
            $this->assertNull($maskedData->upperName, "Expected null upperName for '{$maskedId}'.");
        }

        // 2. 'name' forbidden (with 'parent' allowed): BOTH name AND upperName must be null.
        $nameForbiddenService = $this->createService(
            $nodes,
            $readable,
            forbiddenFields: ['name'],
            forbiddenAttributes: ['name'],
        );
        $nameHiddenData = $nameForbiddenService->getCategoryData('pub-mid');
        $this->assertNotNull($nameHiddenData);
        $this->assertSame('root', $nameHiddenData->upperId);
        $this->assertNull($nameHiddenData->upperName);
        $this->assertNull($nameHiddenData->name);

        // 3. 'parent' forbidden (with 'name' allowed): upperId & upperName null, name preserved.
        $parentForbiddenService = $this->createService(
            $nodes,
            $readable,
            forbiddenFields: ['parent'],
            forbiddenAttributes: ['parentId', 'parentName'],
        );
        $parentHiddenData = $parentForbiddenService->getCategoryData('pub-mid');
        $this->assertNotNull($parentHiddenData);
        $this->assertNull($parentHiddenData->upperId);
        $this->assertNull($parentHiddenData->upperName);
        $this->assertSame('Public Mid', $parentHiddenData->name);
    }

    public function testGetTreeInternalTerminatesOnCyclesAndEnforcesMaxDepthAndCurrentPath(): void
    {
        // 1. Cyclic children graph (a <-> b, self -> self) terminates cleanly via $visited.
        $cycleNodes = [
            'a' => $this->createNode('a', 'b', 'A'),
            'b' => $this->createNode('b', 'a', 'B'),
        ];
        $cycleService = $this->createService(
            $cycleNodes,
            ['a' => true, 'b' => true],
            maxFindQueries: 10,
        );

        $cycleCollection = $cycleService->getTree(new ReadTreeParams(parentId: 'a', maxDepth: 10));
        $this->assertNotNull($cycleCollection);
        $cycleList = $cycleCollection->getValueMapList();
        $this->assertCount(1, $cycleList);
        $this->assertSame('b', $cycleList[0]->id);
        // Under 'b', 'a' is already visited so childList under 'a' stops (null).
        $this->assertCount(1, $cycleList[0]->childList);
        $this->assertSame('a', $cycleList[0]->childList[0]->id);
        $this->assertNull($cycleList[0]->childList[0]->childList);

        // 2. Non-positive maxDepth (0 and -1) returns null with zero DB queries.
        $queries = [];
        $boundedService = $this->createService(
            ['d0' => $this->createNode('d0', null, 'D0')],
            ['d0' => true],
            capturedQueries: $queries,
        );
        $this->assertNull($boundedService->getTree(new ReadTreeParams(maxDepth: 0)));
        $this->assertNull($boundedService->getTree(new ReadTreeParams(maxDepth: -1)));
        $this->assertCount(0, $queries);

        // 3. Deep tree with currentId expands along path past maxDepth=1 while pruning off-path siblings.
        $deepNodes = [
            'd0' => $this->createNode('d0', null, 'D0'),
            'd1' => $this->createNode('d1', 'd0', 'D1', 'D0'),
            'd2' => $this->createNode('d2', 'd1', 'D2', 'D1'),
            'd3' => $this->createNode('d3', 'd2', 'D3', 'D2'),
            'other2' => $this->createNode('other2', 'd1', 'Other2', 'D1'),
            'other2-child' => $this->createNode('other2-child', 'other2', 'Other2Child', 'Other2'),
        ];
        $deepReadable = array_fill_keys(array_keys($deepNodes), true);

        $deepService = $this->createService($deepNodes, $deepReadable, maxFindQueries: 15);
        $deepCollection = $deepService->getTree(new ReadTreeParams(maxDepth: 1, currentId: 'd3'));
        $this->assertNotNull($deepCollection);
        $list = $deepCollection->getValueMapList();
        $this->assertCount(1, $list);
        $this->assertSame('d0', $list[0]->id);
        $this->assertCount(1, $list[0]->childList);
        $this->assertSame('d1', $list[0]->childList[0]->id);

        $d1Children = $list[0]->childList[0]->childList;
        $this->assertCount(2, $d1Children);
        $byId = [];
        foreach ($d1Children as $item) {
            $byId[$item->id] = $item;
        }

        // On-path 'd2' expands to 'd3'; off-path sibling 'other2' is pruned (childList === null).
        $this->assertCount(1, $byId['d2']->childList);
        $this->assertSame('d3', $byId['d2']->childList[0]->id);
        $this->assertNull($byId['other2']->childList);
    }

    public function testGetTreeInternalEnforcesFieldLevelOutputAndOrderAcl(): void
    {
        $nodes = [
            'root' => $this->createNode('root', null, 'Secret Root Name', null, 'Top secret root desc'),
            'child' => $this->createNode('child', 'root', 'Secret Child Name', 'Secret Root Name', 'Top secret child desc'),
        ];
        $readable = ['root' => true, 'child' => true];

        // 1. Forbidden 'description' and 'name': both cleared recursively, parentName cleared, ORDER BY uses id.
        $queries = [];
        $service = $this->createService(
            $nodes,
            $readable,
            forbiddenFields: ['description', 'name'],
            forbiddenAttributes: ['description', 'name'],
            capturedQueries: $queries,
        );

        $collection = $service->getTree(new ReadTreeParams(maxDepth: 2));
        $this->assertNotNull($collection);
        $list = $collection->getValueMapList();
        $this->assertCount(1, $list);

        $rootOut = $list[0];
        $this->assertSame('root', $rootOut->id);
        $this->assertObjectNotHasProperty('name', $rootOut);
        $this->assertObjectNotHasProperty('description', $rootOut);
        $this->assertCount(1, $rootOut->childList);

        $childOut = $rootOut->childList[0];
        $this->assertSame('child', $childOut->id);
        $this->assertObjectNotHasProperty('name', $childOut);
        $this->assertObjectNotHasProperty('description', $childOut);
        $this->assertObjectNotHasProperty('parentName', $childOut);

        $this->assertNotEmpty($queries);
        $orderBy = $queries[0]->getOrder();
        $orderColumns = array_map(static fn ($order): string => $order->getExpression()->getValue(), $orderBy);
        $this->assertNotContains('name', $orderColumns);
        $this->assertContains('id', $orderColumns);

        // 2. Forbidden 'parent': flat non-recursive list without parentId filter; parentId/parentName stripped.
        $parentQueries = [];
        $parentForbiddenService = $this->createService(
            $nodes,
            $readable,
            forbiddenFields: ['parent'],
            forbiddenAttributes: ['parentId', 'parentName'],
            capturedQueries: $parentQueries,
        );

        $flatCollection = $parentForbiddenService->getTree(new ReadTreeParams(maxDepth: 2));
        $this->assertNotNull($flatCollection);
        $this->assertCount(1, $parentQueries);
        $this->assertArrayNotHasKey('parentId', $parentQueries[0]->getRaw()['whereClause'] ?? []);

        $flatList = $flatCollection->getValueMapList();
        $this->assertCount(2, $flatList);
        foreach ($flatList as $item) {
            $this->assertNull($item->childList);
            $this->assertObjectNotHasProperty('parentId', $item);
            $this->assertObjectNotHasProperty('parentName', $item);
        }

        // Filtering by parentId or calling getLastChildrenIdList when 'parent' is forbidden throws Forbidden.
        $threwGetTree = false;
        try {
            $parentForbiddenService->getTree(new ReadTreeParams(parentId: 'root'));
        } catch (Forbidden) {
            $threwGetTree = true;
        }
        $this->assertTrue($threwGetTree);

        $threwLastChildren = false;
        try {
            $parentForbiddenService->getLastChildrenIdList(null);
        } catch (Forbidden) {
            $threwLastChildren = true;
        }
        $this->assertTrue($threwLastChildren);
    }

    public function testGetTreeAndGetLastChildrenIdListRejectForbiddenParentId(): void
    {
        $nodes = [
            'secret' => $this->createNode('secret', null, 'Secret Folder'),
        ];
        $readable = [
            'secret' => false,
        ];

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('createWithBinding');

        $service = $this->createService($nodes, $readable, injectableFactory: $injectableFactory);

        $treeForbidden = false;
        try {
            $service->getTree(new ReadTreeParams(parentId: 'secret'));
        } catch (Forbidden) {
            $treeForbidden = true;
        }
        $this->assertTrue($treeForbidden, 'getTree() must throw Forbidden for an unreadable parentId.');

        $childrenForbidden = false;
        try {
            $service->getLastChildrenIdList('secret');
        } catch (Forbidden) {
            $childrenForbidden = true;
        }
        $this->assertTrue($childrenForbidden, 'getLastChildrenIdList() must throw Forbidden for an unreadable parentId.');
    }

    public function testControllerGetActionListTreeFailsFastBeforeGetTreeOnForbiddenParentId(): void
    {
        $service = $this->createMock(RecordTreeService::class);
        $service
            ->expects($this->once())
            ->method('getCategoryData')
            ->with('secret')
            ->willThrowException(new Forbidden());
        $service
            ->expects($this->never())
            ->method('getTree');
        $service
            ->expects($this->never())
            ->method('getTreeItemPath');

        $controller = $this->createController($service);

        $request = $this->createMock(Request::class);
        $request->method('getQueryParam')->willReturnCallback(
            fn (string $name): ?string => $name === 'parentId' ? 'secret' : null
        );

        $this->expectException(Forbidden::class);
        $controller->getActionListTree($request);
    }

    public function testControllerGetActionListTreeValidatesAndForwardsMaxDepth(): void
    {
        foreach (['-1', '0', '2.5', 'abc', ''] as $invalidMaxDepth) {
            $service = $this->createMock(RecordTreeService::class);
            $service->expects($this->never())->method('getCategoryData');
            $service->expects($this->never())->method('getTree');

            $controller = $this->createController($service);

            $request = $this->createMock(Request::class);
            $request->method('getQueryParam')->willReturnCallback(
                fn (string $name): ?string => $name === 'maxDepth' ? $invalidMaxDepth : null
            );

            $threw = false;
            try {
                $controller->getActionListTree($request);
            } catch (BadRequest) {
                $threw = true;
            }

            $this->assertTrue($threw, "Expected BadRequest for maxDepth='{$invalidMaxDepth}'.");
        }

        // Valid positive integer string is parsed to int and forwarded in ReadTreeParams.
        $capturedParams = null;
        $service = $this->createMock(RecordTreeService::class);
        $service->expects($this->once())->method('getCategoryData')->with(null)->willReturn(null);
        $service
            ->expects($this->once())
            ->method('getTree')
            ->willReturnCallback(function (ReadTreeParams $params) use (&$capturedParams): EntityCollection {
                $capturedParams = $params;

                return new EntityCollection([], self::ENTITY_TYPE);
            });
        $service->expects($this->once())->method('getTreeItemPath')->with(null)->willReturn([]);

        $controller = $this->createController($service);
        $request = $this->createMock(Request::class);
        $request->method('getQueryParam')->willReturnCallback(
            fn (string $name): ?string => $name === 'maxDepth' ? '3' : null
        );

        $response = $controller->getActionListTree($request);

        $this->assertInstanceOf(ReadTreeParams::class, $capturedParams);
        $this->assertSame(3, $capturedParams->maxDepth);
        $this->assertSame([], $response->list);
        $this->assertSame([], $response->path);
        $this->assertNull($response->data);
        $this->assertNull($response->openPath);
    }

    /**
     * @param RecordTreeService<Entity> $service
     */
    private function createController(RecordTreeService $service): RecordTreeController
    {
        $searchParamsFetcher = $this->createMock(SearchParamsFetcher::class);
        $searchParamsFetcher->method('fetch')->willReturn(SearchParams::create());

        $serviceContainer = $this->createMock(RecordServiceContainer::class);
        $serviceContainer->method('get')->willReturn($service);

        return new RecordTreeController(
            $searchParamsFetcher,
            $this->createMock(CreateParamsFetcher::class),
            $this->createMock(ReadParamsFetcher::class),
            $this->createMock(UpdateParamsFetcher::class),
            $this->createMock(DeleteParamsFetcher::class),
            $serviceContainer,
            $this->createMock(FindParamsFetcher::class),
            $this->createMock(Config::class),
            $this->createMock(User::class),
            $this->createMock(Acl::class),
            $this->createMock(InjectableFactory::class),
        );
    }
}
