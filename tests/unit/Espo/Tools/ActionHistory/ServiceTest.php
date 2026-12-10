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

namespace tests\unit\Espo\Tools\ActionHistory;

use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FieldProcessing\Loader\Params as FieldLoaderParams;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Utils\Metadata;
use Espo\Entities\ActionHistoryRecord;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\ActionHistory\Service;
use PHPUnit\Framework\TestCase;

class ServiceTest extends TestCase
{
    private function createHistoryRow(string $targetType, string $targetId): Entity
    {
        $entity = new BaseEntity(ActionHistoryRecord::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'targetType' => ['type' => Entity::VARCHAR],
                'targetId' => ['type' => Entity::ID],
                'targetName' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $entity->set('targetType', $targetType);
        $entity->set('targetId', $targetId);

        return $entity;
    }

    /**
     * @param Entity[] $rows
     * @param array<int, array{?int, ?int}> $capturedLimits
     * @param-out array<int, array{?int, ?int}> $capturedLimits
     */
    private function createService(
        array $rows,
        ListLoadProcessor $listLoadProcessor,
        array &$capturedLimits = [],
    ): Service {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes')->willReturn([
            'Account' => ['object' => true],
            'Contact' => ['object' => true],
        ]);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('order')->willReturnSelf();
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->method('group')->willReturnSelf();
        $selectBuilder
            ->method('limit')
            ->willReturnCallback(static function (?int $offset = null, ?int $limit = null) use ($selectBuilder, &$capturedLimits): RDBSelectBuilder {
                $capturedLimits[] = [$offset, $limit];

                return $selectBuilder;
            });
        $selectBuilder->method('find')->willReturn(
            new EntityCollection($rows, ActionHistoryRecord::ENTITY_TYPE)
        );

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('where')->willReturn($selectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager
            ->method('getRDBRepositoryByClass')
            ->with(ActionHistoryRecord::class)
            ->willReturn($repository);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        return new Service(
            metadata: $metadata,
            entityManager: $entityManager,
            user: $user,
            listLoadProcessor: $listLoadProcessor,
        );
    }

    public function testGetLastViewedUsesProcessCollectionAndTrimsOverflowBeforeLoading(): void
    {
        $row1 = $this->createHistoryRow('Account', 'acc-1');
        $row2 = $this->createHistoryRow('Contact', 'con-1');
        $rowOverflow = $this->createHistoryRow('Account', 'acc-overflow');

        $batchedTargets = [];
        $capturedLimits = [];

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor
            ->expects($this->once())
            ->method('processCollection')
            ->willReturnCallback(function (iterable $collection, ?FieldLoaderParams $params = null) use (&$batchedTargets): void {
                $this->assertInstanceOf(FieldLoaderParams::class, $params);
                $this->assertSame(
                    ['targetId', 'targetType', 'targetName', 'number', 'createdAt'],
                    $params->getSelect()
                );

                foreach ($collection as $entity) {
                    $this->assertFalse(
                        $entity->has('id'),
                        'Synthetic IDs must be assigned after processCollection(), not before.'
                    );

                    $targetId = $entity->get('targetId');
                    $batchedTargets[] = $targetId;
                    $entity->set('targetName', 'Name for ' . $targetId);
                }
            });

        $service = $this->createService([$row1, $row2, $rowOverflow], $listLoadProcessor, $capturedLimits);

        $result = $service->getLastViewed(2, 0);

        $this->assertSame([[0, 3]], $capturedLimits);

        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());

        $items = iterator_to_array($result->getCollection());
        $this->assertCount(2, $items);
        $this->assertSame(['acc-1', 'con-1'], $batchedTargets);

        $this->assertSame('Name for acc-1', $items[0]->get('targetName'));
        $this->assertNotEmpty($items[0]->get('id'));
        $this->assertSame('Name for con-1', $items[1]->get('targetName'));
        $this->assertNotEmpty($items[1]->get('id'));
        $this->assertNotSame($items[0]->get('id'), $items[1]->get('id'));

        $this->assertFalse(
            $rowOverflow->has('id'),
            'Discarded +1 overflow row must not have synthetic ID generated.'
        );
        $this->assertFalse(
            $rowOverflow->has('targetName'),
            'Discarded +1 overflow row must not be loaded by ListLoadProcessor.'
        );
    }

    public function testGetLastViewedNoOverflowReturnsTotalHasNoMore(): void
    {
        $row1 = $this->createHistoryRow('Account', 'acc-1');
        $row2 = $this->createHistoryRow('Contact', 'con-1');

        $capturedLimits = [];

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor
            ->expects($this->once())
            ->method('processCollection')
            ->willReturnCallback(function (iterable $collection, ?FieldLoaderParams $params = null): void {
                $this->assertInstanceOf(FieldLoaderParams::class, $params);
                $this->assertSame(
                    ['targetId', 'targetType', 'targetName', 'number', 'createdAt'],
                    $params->getSelect()
                );

                foreach ($collection as $entity) {
                    $entity->set('targetName', 'Loaded-' . $entity->get('targetId'));
                }
            });

        $service = $this->createService([$row1, $row2], $listLoadProcessor, $capturedLimits);

        $result = $service->getLastViewed(5, 0);

        $this->assertSame([[0, 6]], $capturedLimits);
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $result->getTotal());

        $items = iterator_to_array($result->getCollection());
        $this->assertCount(2, $items);
        $this->assertSame('Loaded-acc-1', $items[0]->get('targetName'));
        $this->assertSame('Loaded-con-1', $items[1]->get('targetName'));
        $this->assertNotEmpty($items[0]->get('id'));
        $this->assertNotEmpty($items[1]->get('id'));
    }

    public function testGetLastViewedWithZeroMaxSizeProbesOneRowAndSkipsLoaderWhenRowExists(): void
    {
        $probeRow = $this->createHistoryRow('Account', 'acc-1');
        $capturedLimits = [];

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor->expects($this->never())->method('processCollection');

        $service = $this->createService([$probeRow], $listLoadProcessor, $capturedLimits);

        $result = $service->getLastViewed(0, 0);

        $this->assertSame([[0, 1]], $capturedLimits);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
        $this->assertSame([], iterator_to_array($result->getCollection()));
        $this->assertFalse($probeRow->has('id'));
        $this->assertFalse($probeRow->has('targetName'));
    }

    public function testGetLastViewedWithZeroMaxSizeReturnsHasNoMoreWhenEmpty(): void
    {
        $capturedLimits = [];

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor->expects($this->never())->method('processCollection');

        $service = $this->createService([], $listLoadProcessor, $capturedLimits);

        $result = $service->getLastViewed(0, 0);

        $this->assertSame([[0, 1]], $capturedLimits);
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $result->getTotal());
        $this->assertSame([], iterator_to_array($result->getCollection()));
    }

    public function testGetLastViewedWithNullMaxSizeDefaultsToZeroProbe(): void
    {
        $probeRow = $this->createHistoryRow('Account', 'acc-1');
        $capturedLimits = [];

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->never())->method('process');
        $listLoadProcessor->expects($this->never())->method('processCollection');

        $service = $this->createService([$probeRow], $listLoadProcessor, $capturedLimits);

        $result = $service->getLastViewed(null, null);

        $this->assertSame([[0, 1]], $capturedLimits);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
        $this->assertSame([], iterator_to_array($result->getCollection()));
        $this->assertFalse($probeRow->has('id'));
        $this->assertFalse($probeRow->has('targetName'));
    }
}
