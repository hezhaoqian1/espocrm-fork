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

namespace tests\unit\Espo\Tools\Export;

use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FieldProcessing\Loader\Params as LoaderParams;
use Espo\Core\Record\Service as RecordService;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\SthCollection;
use Espo\Tools\Export\AdditionalFieldsLoader;
use Espo\Tools\Export\BatchAdditionalFieldsLoader;
use Espo\Tools\Export\Collection;
use Espo\Tools\Export\Processor\Params as ProcessorParams;
use Closure;
use Generator;
use LogicException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CollectionPerfTest extends TestCase
{
    private function createEntity(int $index): Entity
    {
        $entity = new BaseEntity('Task', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'secret' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $entity->set('id', 'task-' . $index);
        $entity->set('name', 'Task ' . $index);
        $entity->set('secret', 'hidden-' . $index);

        return $entity;
    }

    /**
     * Creates a single-pass SthCollection mock that counts yielded rows and rejects a second iteration.
     *
     * @return SthCollection<Entity>
     */
    private function createStreamingSthCollection(int $count, int &$yieldedCount): SthCollection
    {
        $iterated = false;

        $sthCollection = $this->createMock(SthCollection::class);
        $sthCollection
            ->method('getIterator')
            ->willReturnCallback(function () use ($count, &$yieldedCount, &$iterated): Generator {
                if ($iterated) {
                    throw new LogicException('SthCollection must only be iterated once.');
                }

                $iterated = true;

                for ($i = 0; $i < $count; $i++) {
                    $yieldedCount++;

                    yield $this->createEntity($i);
                }
            });

        /** @var SthCollection<Entity>&MockObject $sthCollection */
        return $sthCollection;
    }

    public function testStreamsSthCollectionInChunksOf200CallingProcessCollection(): void
    {
        $yieldedCount = 0;
        $sthCollection = $this->createStreamingSthCollection(450, $yieldedCount);

        $loaderParams = LoaderParams::create()->withSelect(['id', 'name']);
        $processorParams = new ProcessorParams('export.csv', ['id', 'name'], ['name']);

        /** @var int[] $batchSizes */
        $batchSizes = [];
        /** @var array<string, bool> $batchProcessed */
        $batchProcessed = [];

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor
            ->expects($this->exactly(3))
            ->method('processCollection')
            ->willReturnCallback(
                function (iterable $chunk, ?LoaderParams $params) use (
                    $loaderParams,
                    &$batchSizes,
                    &$batchProcessed
                ): void {
                    $this->assertIsArray($chunk);
                    $this->assertSame($loaderParams, $params);
                    $batchSizes[] = count($chunk);

                    foreach ($chunk as $entity) {
                        $batchProcessed[$entity->getId()] = true;
                    }
                }
            );

        $additionalLoadedCount = 0;
        $additionalFieldsLoader = $this->createMock(AdditionalFieldsLoader::class);
        $additionalFieldsLoader
            ->expects($this->exactly(450))
            ->method('load')
            ->willReturnCallback(
                function (Entity $entity, array $fieldList) use (&$batchProcessed, &$additionalLoadedCount): void {
                    $this->assertTrue(
                        $batchProcessed[$entity->getId()] ?? false,
                        'processCollection must run before additionalFieldsLoader->load().'
                    );
                    $this->assertSame(['name'], $fieldList);
                    $additionalLoadedCount++;
                }
            );

        $recordService = $this->createMock(RecordService::class);

        $exportCollection = new Collection(
            collection: $sthCollection,
            listLoadProcessor: $listLoadProcessor,
            loaderParams: $loaderParams,
            additionalFieldsLoader: $additionalFieldsLoader,
            recordService: $recordService,
            processorParams: $processorParams,
        );

        // iterator_to_array preserves keys by default — also verifies sequential keys 0..449 across chunks.
        $results = iterator_to_array($exportCollection);

        $this->assertSame([200, 200, 50], $batchSizes);
        $this->assertSame(450, $yieldedCount);
        $this->assertSame(450, $additionalLoadedCount);
        $this->assertCount(450, $results);
        $this->assertSame(range(0, 449), array_keys($results));

        foreach ($results as $idx => $entity) {
            $this->assertSame('task-' . $idx, $entity->getId());
            $this->assertSame('Task ' . $idx, $entity->get('name'));
            $this->assertFalse($entity->has('secret'), 'Unselected attributes must still be cleared.');
        }
    }

    public function testExactMultipleOfBatchSizeDoesNotFlushEmptyChunk(): void
    {
        $yieldedCount = 0;
        $sthCollection = $this->createStreamingSthCollection(200, $yieldedCount);

        $loaderParams = LoaderParams::create()->withSelect(['id', 'name']);
        $processorParams = new ProcessorParams('export.csv', ['id', 'name'], null);

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor
            ->expects($this->once())
            ->method('processCollection')
            ->with(
                $this->callback(fn (mixed $chunk): bool => is_array($chunk) && count($chunk) === 200),
                $this->identicalTo($loaderParams)
            );

        $exportCollection = new Collection(
            collection: $sthCollection,
            listLoadProcessor: $listLoadProcessor,
            loaderParams: $loaderParams,
            additionalFieldsLoader: null,
            recordService: $this->createMock(RecordService::class),
            processorParams: $processorParams,
        );

        $results = iterator_to_array($exportCollection);

        $this->assertCount(200, $results);
        $this->assertSame(200, $yieldedCount);
    }

    public function testEmptyCollectionNeverCallsProcessCollection(): void
    {
        $yieldedCount = 0;
        $sthCollection = $this->createStreamingSthCollection(0, $yieldedCount);

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor->expects($this->never())->method('processCollection');

        $exportCollection = new Collection(
            collection: $sthCollection,
            listLoadProcessor: $listLoadProcessor,
            loaderParams: LoaderParams::create(),
            additionalFieldsLoader: null,
            recordService: $this->createMock(RecordService::class),
            processorParams: new ProcessorParams('export.csv', ['id'], null),
        );

        $this->assertSame([], iterator_to_array($exportCollection));
        $this->assertSame(0, $yieldedCount);
    }

    public function testEarlyBreakOnlyReadsFirstChunkAndStopsPreparing(): void
    {
        $yieldedCount = 0;
        $sthCollection = $this->createStreamingSthCollection(500, $yieldedCount);

        $loaderParams = LoaderParams::create()->withSelect(['id', 'name']);
        $processorParams = new ProcessorParams('export.csv', ['id', 'name'], ['name']);

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor
            ->expects($this->once())
            ->method('processCollection')
            ->with(
                $this->callback(fn (mixed $chunk): bool => is_array($chunk) && count($chunk) === 200),
                $this->identicalTo($loaderParams)
            );

        $additionalFieldsLoader = $this->createMock(AdditionalFieldsLoader::class);
        $additionalFieldsLoader->expects($this->exactly(5))->method('load');

        $exportCollection = new Collection(
            collection: $sthCollection,
            listLoadProcessor: $listLoadProcessor,
            loaderParams: $loaderParams,
            additionalFieldsLoader: $additionalFieldsLoader,
            recordService: $this->createMock(RecordService::class),
            processorParams: $processorParams,
        );

        $collected = [];

        foreach ($exportCollection as $entity) {
            $collected[] = $entity->getId();

            if (count($collected) === 5) {
                break;
            }
        }

        $this->assertSame(['task-0', 'task-1', 'task-2', 'task-3', 'task-4'], $collected);
        $this->assertSame(
            200,
            $yieldedCount,
            'Early break after 5 rows must read only the first chunk of 200 rows, not the full cursor.'
        );
    }

    public function testCallsBcLoadAdditionalFieldsForExportAfterProcessCollection(): void
    {
        $yieldedCount = 0;
        $sthCollection = $this->createStreamingSthCollection(3, $yieldedCount);

        $log = [];

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor
            ->expects($this->once())
            ->method('processCollection')
            ->willReturnCallback(function (iterable $chunk) use (&$log): void {
                $ids = [];

                foreach ($chunk as $e) {
                    $ids[] = $e->getId();
                }

                $log[] = 'batch:' . implode(',', $ids);
            });

        $appendLog = static function (string $entry) use (&$log): void {
            $log[] = $entry;
        };

        $recordService = new class ($appendLog) extends RecordService {
            /** @param Closure(string): void $appendLog */
            public function __construct(private Closure $appendLog) {}

            public function loadAdditionalFieldsForExport(Entity $entity): void
            {
                ($this->appendLog)('bc:' . $entity->getId());
            }

            public function prepareEntityForOutput(Entity $entity): void {}
        };

        $exportCollection = new Collection(
            collection: $sthCollection,
            listLoadProcessor: $listLoadProcessor,
            loaderParams: LoaderParams::create()->withSelect(['id', 'name']),
            additionalFieldsLoader: null,
            recordService: $recordService,
            processorParams: new ProcessorParams('export.csv', ['id', 'name'], null),
        );

        $results = iterator_to_array($exportCollection);

        $this->assertCount(3, $results);
        $this->assertSame(
            [
                'batch:task-0,task-1,task-2',
                'bc:task-0',
                'bc:task-1',
                'bc:task-2',
            ],
            $log
        );
    }

    public function testCallsBatchAdditionalFieldsLoaderOncePerChunkAndNeverCallsLoad(): void
    {
        $yieldedCount = 0;
        $sthCollection = $this->createStreamingSthCollection(450, $yieldedCount);

        $loaderParams = LoaderParams::create()->withSelect(['id', 'name']);
        $processorParams = new ProcessorParams('export.csv', ['id', 'name'], ['name', 'teams']);

        /** @var int[] $listBatchSizes */
        $listBatchSizes = [];
        /** @var int[] $additionalBatchSizes */
        $additionalBatchSizes = [];
        /** @var array<string, bool> $listBatchProcessed */
        $listBatchProcessed = [];

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor
            ->expects($this->exactly(3))
            ->method('processCollection')
            ->willReturnCallback(
                function (iterable $chunk, ?LoaderParams $params) use (
                    $loaderParams,
                    &$listBatchSizes,
                    &$listBatchProcessed
                ): void {
                    $this->assertIsArray($chunk);
                    $this->assertSame($loaderParams, $params);
                    $listBatchSizes[] = count($chunk);

                    foreach ($chunk as $entity) {
                        $listBatchProcessed[$entity->getId()] = true;
                    }
                }
            );

        $additionalFieldsLoader = $this->createMock(BatchAdditionalFieldsLoader::class);
        $additionalFieldsLoader->expects($this->never())->method('load');
        $additionalFieldsLoader
            ->expects($this->exactly(3))
            ->method('loadBatch')
            ->willReturnCallback(
                function (array $entityList, array $fieldList) use (
                    &$additionalBatchSizes,
                    &$listBatchProcessed
                ): void {
                    $this->assertSame(['name', 'teams'], $fieldList);
                    $additionalBatchSizes[] = count($entityList);

                    foreach ($entityList as $entity) {
                        $this->assertTrue(
                            $listBatchProcessed[$entity->getId()] ?? false,
                            'processCollection must run before BatchAdditionalFieldsLoader::loadBatch().'
                        );
                        $entity->set('name', $entity->get('name') . ' [batched]');
                    }
                }
            );

        $exportCollection = new Collection(
            collection: $sthCollection,
            listLoadProcessor: $listLoadProcessor,
            loaderParams: $loaderParams,
            additionalFieldsLoader: $additionalFieldsLoader,
            recordService: $this->createMock(RecordService::class),
            processorParams: $processorParams,
        );

        $results = iterator_to_array($exportCollection);

        $this->assertSame([200, 200, 50], $listBatchSizes);
        $this->assertSame([200, 200, 50], $additionalBatchSizes);
        $this->assertSame(450, $yieldedCount);
        $this->assertCount(450, $results);
        $this->assertSame(range(0, 449), array_keys($results));

        foreach ($results as $idx => $entity) {
            $this->assertSame('task-' . $idx, $entity->getId());
            $this->assertSame('Task ' . $idx . ' [batched]', $entity->get('name'));
            $this->assertFalse($entity->has('secret'), 'Disallowed attributes must be cleared.');
        }
    }

    public function testCallsBcLoadAdditionalFieldsForExportBeforeBatchAdditionalFieldsLoader(): void
    {
        $yieldedCount = 0;
        $sthCollection = $this->createStreamingSthCollection(3, $yieldedCount);

        $log = [];

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor
            ->expects($this->once())
            ->method('processCollection')
            ->willReturnCallback(function (iterable $chunk) use (&$log): void {
                $ids = [];

                foreach ($chunk as $e) {
                    $ids[] = $e->getId();
                }

                $log[] = 'listBatch:' . implode(',', $ids);
            });

        $appendLog = static function (string $entry) use (&$log): void {
            $log[] = $entry;
        };

        $recordService = new class ($appendLog) extends RecordService {
            /** @param Closure(string): void $appendLog */
            public function __construct(private Closure $appendLog) {}

            public function loadAdditionalFieldsForExport(Entity $entity): void
            {
                ($this->appendLog)('bc:' . $entity->getId());
            }

            public function prepareEntityForOutput(Entity $entity): void {}
        };

        $additionalFieldsLoader = $this->createMock(BatchAdditionalFieldsLoader::class);
        $additionalFieldsLoader->expects($this->never())->method('load');
        $additionalFieldsLoader
            ->expects($this->once())
            ->method('loadBatch')
            ->willReturnCallback(function (array $entityList, array $fieldList) use (&$log): void {
                $this->assertSame(['name'], $fieldList);

                $ids = array_map(static fn (Entity $e): string => $e->getId(), $entityList);
                $log[] = 'additionalBatch:' . implode(',', $ids);
            });

        $exportCollection = new Collection(
            collection: $sthCollection,
            listLoadProcessor: $listLoadProcessor,
            loaderParams: LoaderParams::create()->withSelect(['id', 'name']),
            additionalFieldsLoader: $additionalFieldsLoader,
            recordService: $recordService,
            processorParams: new ProcessorParams('export.csv', ['id', 'name'], ['name']),
        );

        $results = iterator_to_array($exportCollection);

        $this->assertCount(3, $results);
        $this->assertSame(
            [
                'listBatch:task-0,task-1,task-2',
                'bc:task-0',
                'bc:task-1',
                'bc:task-2',
                'additionalBatch:task-0,task-1,task-2',
            ],
            $log
        );
    }

    public function testBatchAdditionalFieldsLoaderSkippedWhenFieldListIsNullOrEmpty(): void
    {
        foreach ([null, []] as $fieldList) {
            $yieldedCount = 0;
            $sthCollection = $this->createStreamingSthCollection(3, $yieldedCount);

            $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
            $listLoadProcessor->expects($this->once())->method('processCollection');

            $additionalFieldsLoader = $this->createMock(BatchAdditionalFieldsLoader::class);
            $additionalFieldsLoader->expects($this->never())->method('load');
            $additionalFieldsLoader->expects($this->never())->method('loadBatch');

            $exportCollection = new Collection(
                collection: $sthCollection,
                listLoadProcessor: $listLoadProcessor,
                loaderParams: LoaderParams::create(),
                additionalFieldsLoader: $additionalFieldsLoader,
                recordService: $this->createMock(RecordService::class),
                processorParams: new ProcessorParams('export.csv', ['id', 'name'], $fieldList),
            );

            $results = iterator_to_array($exportCollection);
            $this->assertCount(3, $results);
        }
    }

    public function testEmptyAllowedAttributeListClearsAllAttributes(): void
    {
        $yieldedCount = 0;
        $sthCollection = $this->createStreamingSthCollection(2, $yieldedCount);

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->once())->method('processCollection');

        $exportCollection = new Collection(
            collection: $sthCollection,
            listLoadProcessor: $listLoadProcessor,
            loaderParams: LoaderParams::create(),
            additionalFieldsLoader: null,
            recordService: $this->createMock(RecordService::class),
            processorParams: new ProcessorParams('export.csv', [], null),
        );

        $results = iterator_to_array($exportCollection);
        $this->assertCount(2, $results);

        foreach ($results as $entity) {
            $this->assertFalse($entity->has('name'));
            $this->assertFalse($entity->has('secret'));
        }
    }
}
