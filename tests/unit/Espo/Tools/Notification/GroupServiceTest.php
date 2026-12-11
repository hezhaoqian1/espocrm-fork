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

use Espo\Entities\Notification;
use Espo\Entities\User;
use Espo\ORM\Collection;
use Espo\ORM\CollectionFactory;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Notification\GroupService;
use Espo\Tools\Notification\RecordService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class GroupServiceTest extends TestCase
{
    /**
     * @return Notification&MockObject
     */
    private function createNotification(
        string $id,
        int $number,
        ?string $actionId = 'act-1',
        ?string $userId = 'u-1',
        string $type = Notification::TYPE_ENTITY_REMOVED,
    ): Notification {
        $entity = $this->createMock(Notification::class);
        $entity->method('getId')->willReturn($id);
        $entity->method('getActionId')->willReturn($actionId);
        $entity->method('getUserId')->willReturn($userId);
        $entity->method('getType')->willReturn($type);
        $entity->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                Notification::ATTR_NUMBER => $number,
                Notification::ATTR_ACTION_ID => $actionId,
                Notification::ATTR_USER_ID => $userId,
                default => null,
            }
        );

        return $entity;
    }

    /**
     * @return User&MockObject
     */
    private function createUser(string $id = 'u-1'): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);

        return $user;
    }

    /**
     * @param list<list<Notification>> $batches
     * @return array{EntityManager&MockObject, array<int, array<string, mixed>>}
     */
    private function createEntityManagerForBatches(array $batches): array
    {
        $capturedWheres = [];
        $batchIndex = 0;

        /** @var RDBRepository<Notification>&MockObject $repository */
        $repository = $this->createMock(RDBRepository::class);
        $repository->method('where')->willReturnCallback(
            function (array $where) use ($batches, &$batchIndex, &$capturedWheres): RDBSelectBuilder {
                $capturedWheres[] = $where;
                $currentBatch = $batches[$batchIndex] ?? [];
                $batchIndex++;

                /** @var RDBSelectBuilder<Notification>&MockObject $builder */
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('limit')->willReturnSelf();
                $builder->method('order')->willReturnSelf();
                $builder->method('find')->willReturn(
                    new EntityCollection($currentBatch, Notification::ENTITY_TYPE)
                );

                return $builder;
            }
        );

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            static fn (string $entityType): EntityCollection => new EntityCollection([], $entityType)
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(Notification::class)
            ->willReturn($repository);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        return [$entityManager, &$capturedWheres];
    }

    /**
     * Repro for P1-1:
     * When the first 100 grouped notifications are dropped by RecordService::prepareCollection()
     * (e.g. EntityRemoved for another team's deleted Account under LEVEL_TEAM), GroupService MUST
     * keep advancing the cursor to batch 2 and return the readable notification #101 instead of
     * truncating to an empty collection.
     */
    public function testContinuesPaginationWhenBatchIsDroppedByRecordServicePrepareCollection(): void
    {
        $user = $this->createUser('u-1');
        $root = $this->createNotification('n-root', 1, 'act-1', 'u-1');

        $batch1 = [];

        for ($i = 1; $i <= 100; $i++) {
            $batch1[] = $this->createNotification("n-hidden-{$i}", $i + 1, 'act-1', 'u-1');
        }

        $visibleItem = $this->createNotification('n-visible-101', 102, 'act-1', 'u-1');
        $batch2 = [$visibleItem];

        [$entityManager] = $this->createEntityManagerForBatches([$batch1, $batch2]);

        $prepareCallCount = 0;
        $recordService = $this->createMock(RecordService::class);
        $recordService->method('prepareCollection')->willReturnCallback(
            static function (Collection $collection) use (&$prepareCallCount): EntityCollection {
                $prepareCallCount++;
                $kept = [];

                foreach ($collection as $item) {
                    if ($item->getId() === 'n-root' || $item->getId() === 'n-visible-101') {
                        $kept[] = $item;
                    }
                }

                return new EntityCollection($kept, Notification::ENTITY_TYPE);
            }
        );

        $service = new GroupService($entityManager, $user, $recordService);
        $result = $service->get($root);

        $this->assertSame(1, $result->getTotal());
        $items = [...$result->getCollection()];
        $this->assertCount(1, $items);
        $this->assertSame('n-visible-101', $items[0]->getId());
        // 1 call for root + 1 call for batch 1 + 1 call for batch 2 (no redundant second pass).
        $this->assertSame(3, $prepareCallCount);
    }

    /**
     * Repro for P1-1:
     * When the root notification itself is rejected by RecordService::prepareCollection()
     * (e.g. inaccessible EntityRemoved), GroupService MUST fail closed and not query children.
     */
    public function testReturnsEmptyWhenRootNotificationRejectedByRecordService(): void
    {
        $user = $this->createUser('u-1');
        $root = $this->createNotification('n-root-denied', 1, 'act-1', 'u-1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            static fn (string $entityType): EntityCollection => new EntityCollection([], $entityType)
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->once())
            ->method('prepareCollection')
            ->willReturn(new EntityCollection([], Notification::ENTITY_TYPE));

        $service = new GroupService($entityManager, $user, $recordService);
        $result = $service->get($root);

        $this->assertSame(0, $result->getTotal());
        $this->assertCount(0, [...$result->getCollection()]);
    }

    public function testReturnsEmptyForMismatchedUserOrMissingActionIdWithoutCallingPrepareCollection(): void
    {
        $user = $this->createUser('u-1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            static fn (string $entityType): EntityCollection => new EntityCollection([], $entityType)
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->never())->method('prepareCollection');

        $service = new GroupService($entityManager, $user, $recordService);

        $otherUserNotification = $this->createNotification('n-other', 1, 'act-1', 'u-2');
        $this->assertSame(0, $service->get($otherUserNotification)->getTotal());

        $noActionNotification = $this->createNotification('n-no-action', 2, null, 'u-1');
        $this->assertSame(0, $service->get($noActionNotification)->getTotal());
    }

    public function testStopsAtLimit100WithoutExtraPreparePass(): void
    {
        $user = $this->createUser('u-1');
        $root = $this->createNotification('n-root', 1, 'act-1', 'u-1');

        $batch1 = [];

        for ($i = 1; $i <= 100; $i++) {
            $batch1[] = $this->createNotification("n-{$i}", $i + 1, 'act-1', 'u-1');
        }

        $batch2 = [
            $this->createNotification('n-101', 102, 'act-1', 'u-1'),
        ];

        [$entityManager] = $this->createEntityManagerForBatches([$batch1, $batch2]);

        $prepareCallCount = 0;
        $recordService = $this->createMock(RecordService::class);
        $recordService->method('prepareCollection')->willReturnCallback(
            static function (Collection $collection) use (&$prepareCallCount): EntityCollection {
                $prepareCallCount++;

                return new EntityCollection([...$collection], Notification::ENTITY_TYPE);
            }
        );

        $service = new GroupService($entityManager, $user, $recordService);
        $result = $service->get($root);

        $this->assertSame(100, $result->getTotal());
        $this->assertCount(100, [...$result->getCollection()]);
        // 1 call for root + 1 call for batch 1 (never fetches batch 2 or re-prepares).
        $this->assertSame(2, $prepareCallCount);
    }
}
