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

namespace tests\unit\Espo\Core\FieldProcessing;

use Espo\Core\Acl;
use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\Loader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\FieldProcessing\ReadLoadProcessor;
use Espo\Core\InjectableFactory;
use Espo\Core\Record\Service;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\SthCollection;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ReadLoadProcessorTest extends TestCase
{
    /**
     * @param string[] $globalLoaderClassList
     * @param array<string, string[]> $recordDefsLoaderMap
     * @param array<string, Loader<Entity>> $loaderInstanceMap
     * @param array<string, array<string, array<string, mixed>>> $entityFieldsMap
     */
    private function createProcessor(
        array $globalLoaderClassList,
        array $recordDefsLoaderMap,
        array $loaderInstanceMap,
        array $entityFieldsMap = [],
    ): ReadLoadProcessor {
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory
            ->method('createWithBinding')
            ->willReturnCallback(
                fn (string $className): Loader => $loaderInstanceMap[$className]
            );

        $metadata = $this->createMock(Metadata::class);
        $metadata
            ->method('get')
            ->willReturnCallback(
                function (array $path) use ($globalLoaderClassList, $recordDefsLoaderMap): mixed {
                    if ($path === ['app', 'fieldProcessing', 'readLoaderClassNameList']) {
                        return $globalLoaderClassList;
                    }

                    if (
                        count($path) === 3 &&
                        $path[0] === 'recordDefs' &&
                        $path[2] === 'readLoaderClassNameList'
                    ) {
                        return $recordDefsLoaderMap[$path[1]] ?? [];
                    }

                    return null;
                }
            );

        $defs = $this->createMock(Defs::class);
        $defs
            ->method('getEntity')
            ->willReturnCallback(
                fn (string $type): EntityDefs => EntityDefs::fromRaw(
                    ['fields' => $entityFieldsMap[$type] ?? []],
                    $type
                )
            );

        return new ReadLoadProcessor(
            $injectableFactory,
            $metadata,
            $this->createMock(Acl::class),
            $this->createMock(User::class),
            $defs,
        );
    }

    private function createEntity(string $entityType, string $id): Entity
    {
        $entity = new BaseEntity($entityType, ['attributes' => ['id' => ['type' => Entity::ID]]]);
        $entity->set('id', $id);

        return $entity;
    }

    public function testProcessCollectionEmptyDoesNotInstantiateLoaders(): void
    {
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('createWithBinding');

        $processor = new ReadLoadProcessor(
            $injectableFactory,
            $this->createMock(Metadata::class),
            $this->createMock(Acl::class),
            $this->createMock(User::class),
            $this->createMock(Defs::class),
        );

        $processor->processCollection([]);
    }

    public function testProcessCollectionRunsBatchAndPerEntityLoadersInExactOrder(): void
    {
        $log = [];

        /** @var Loader<Entity>&BatchLoader<Entity> $batchLoader */
        $batchLoader = new class ($log) implements Loader, BatchLoader {
            /** @param string[] $log */
            public function __construct(private array &$log) {}

            public function process(Entity $entity, Params $params): void
            {
                $this->log[] = 'batch:single:' . $entity->getId();
            }

            public function processBatch(array $entityList, Params $params): void
            {
                $ids = array_map(fn (Entity $e) => $e->getId(), $entityList);
                $this->log[] = 'batch:' . implode(',', $ids);
            }
        };

        /** @var Loader<Entity> $regularLoader */
        $regularLoader = new class ($log) implements Loader {
            /** @param string[] $log */
            public function __construct(private array &$log) {}

            public function process(Entity $entity, Params $params): void
            {
                $this->log[] = 'single:' . $entity->getId();
            }
        };

        /** @var Loader<Entity>&BatchLoader<Entity> $fieldBatchLoader */
        $fieldBatchLoader = new class ($log) implements Loader, BatchLoader {
            /** @param string[] $log */
            public function __construct(private array &$log) {}

            public function process(Entity $entity, Params $params): void
            {
                $this->log[] = 'field:single:' . $entity->getId();
            }

            public function processBatch(array $entityList, Params $params): void
            {
                $ids = array_map(fn (Entity $e) => $e->getId(), $entityList);
                $this->log[] = 'fieldBatch:' . implode(',', $ids);
            }
        };

        $processor = $this->createProcessor(
            ['BatchLoader1'],
            ['Account' => ['RegularLoader']],
            [
                'BatchLoader1' => $batchLoader,
                'RegularLoader' => $regularLoader,
                'FieldBatchLoader' => $fieldBatchLoader,
            ],
            [
                'Account' => [
                    'customField' => [
                        'type' => 'varchar',
                        'loaderClassName' => 'FieldBatchLoader',
                    ],
                ],
            ],
        );

        $e1 = $this->createEntity('Account', 'a1');
        $e2 = $this->createEntity('Account', 'a2');

        $processor->processCollection([$e1, $e2], Params::create());

        $this->assertSame(
            [
                'batch:a1,a2',
                'single:a1',
                'single:a2',
                'fieldBatch:a1,a2',
            ],
            $log
        );
    }

    public function testProcessCollectionGroupsByEntityType(): void
    {
        $log = [];

        /** @var Loader<Entity>&BatchLoader<Entity> $batchLoader */
        $batchLoader = new class ($log) implements Loader, BatchLoader {
            /** @param string[] $log */
            public function __construct(private array &$log) {}

            public function process(Entity $entity, Params $params): void
            {
                $this->log[] = 'single:' . $entity->getEntityType() . ':' . $entity->getId();
            }

            public function processBatch(array $entityList, Params $params): void
            {
                $items = array_map(
                    fn (Entity $e) => $e->getEntityType() . ':' . $e->getId(),
                    $entityList
                );
                $this->log[] = 'batch:' . implode(',', $items);
            }
        };

        $processor = $this->createProcessor(
            ['BatchLoader'],
            [],
            ['BatchLoader' => $batchLoader],
        );

        $a1 = $this->createEntity('Account', 'a1');
        $t1 = $this->createEntity('Task', 't1');
        $a2 = $this->createEntity('Account', 'a2');

        $processor->processCollection([$a1, $t1, $a2]);

        $this->assertSame(
            [
                'batch:Account:a1,Account:a2',
                'batch:Task:t1',
            ],
            $log
        );
    }

    public function testProcessSingleStillCallsProcessOnBatchLoader(): void
    {
        $log = [];

        /** @var Loader<Entity>&BatchLoader<Entity> $batchLoader */
        $batchLoader = new class ($log) implements Loader, BatchLoader {
            /** @param string[] $log */
            public function __construct(private array &$log) {}

            public function process(Entity $entity, Params $params): void
            {
                $this->log[] = 'single:' . $entity->getId();
            }

            public function processBatch(array $entityList, Params $params): void
            {
                $this->log[] = 'batch';
            }
        };

        $processor = $this->createProcessor(
            ['BatchLoader'],
            [],
            ['BatchLoader' => $batchLoader],
        );

        $processor->process($this->createEntity('Account', 'a1'));

        $this->assertSame(['single:a1'], $log);
    }

    public function testProcessCollectionThrowsOnSthCollection(): void
    {
        $processor = $this->createProcessor([], [], []);

        $sthCollection = $this->createMock(SthCollection::class);
        $sthCollection->expects($this->never())->method('getIterator');

        $this->expectException(InvalidArgumentException::class);

        $processor->processCollection($sthCollection);
    }

    public function testProcessCollectionThrowsOnGenerator(): void
    {
        $processor = $this->createProcessor([], [], []);

        $started = false;
        $entity = $this->createEntity('Account', 'a1');

        $generator = (function () use (&$started, $entity) {
            $started = true;

            yield $entity;
        })();

        try {
            $processor->processCollection($generator);
            $this->fail('Expected InvalidArgumentException to be thrown for Generator.');
        } catch (InvalidArgumentException) {
            $this->assertFalse($started, 'Generator must not be started/consumed before throwing.');
        }
    }

    public function testRecordServiceCachesReadLoadProcessorAndSupportsCollectionLoading(): void
    {
        $readLoadProcessor = $this->createMock(ReadLoadProcessor::class);
        $readLoadProcessor
            ->expects($this->exactly(2))
            ->method('process');
        $readLoadProcessor
            ->expects($this->once())
            ->method('processCollection')
            ->willReturnCallback(function (iterable $collection): void {
                $ids = [];

                foreach ($collection as $entity) {
                    $ids[] = $entity->getId();
                }

                $this->assertSame(['a1', 'a2'], $ids);
            });

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory
            ->expects($this->once())
            ->method('createWithBinding')
            ->with(ReadLoadProcessor::class, $this->anything())
            ->willReturn($readLoadProcessor);

        /** @var Service<Entity> $service */
        $service = new Service($this->createMock(SelectBuilderFactory::class), 'Account');
        $service->setInjectableFactory($injectableFactory);
        $service->setAcl($this->createMock(Acl::class));
        $service->setUser($this->createMock(User::class));

        $e1 = $this->createEntity('Account', 'a1');
        $e2 = $this->createEntity('Account', 'a2');

        // Empty array and empty EntityCollection return early without calling processCollection().
        $service->loadAdditionalFieldsForCollection([]);
        $service->loadAdditionalFieldsForCollection(new EntityCollection([], 'Account'));

        // Repeated single calls + batch call must reuse the exact same cached ReadLoadProcessor.
        $service->loadAdditionalFields($e1);
        $service->loadAdditionalFields($e2);
        $service->loadAdditionalFieldsForCollection([$e1, $e2]);
    }

    public function testRecordServiceLoadAdditionalFieldsForCollectionStillRejectsSthCollection(): void
    {
        $realReadLoadProcessor = $this->createProcessor([], [], []);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory
            ->expects($this->once())
            ->method('createWithBinding')
            ->with(ReadLoadProcessor::class, $this->anything())
            ->willReturn($realReadLoadProcessor);

        /** @var Service<Entity> $service */
        $service = new Service($this->createMock(SelectBuilderFactory::class), 'Account');
        $service->setInjectableFactory($injectableFactory);
        $service->setAcl($this->createMock(Acl::class));
        $service->setUser($this->createMock(User::class));

        $sthCollection = $this->createMock(SthCollection::class);
        $sthCollection->expects($this->never())->method('count');
        $sthCollection->expects($this->never())->method('getIterator');

        $this->expectException(InvalidArgumentException::class);

        $service->loadAdditionalFieldsForCollection($sthCollection);
    }
}
