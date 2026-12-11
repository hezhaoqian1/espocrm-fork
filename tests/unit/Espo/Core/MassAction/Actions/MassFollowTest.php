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

namespace tests\unit\Espo\Core\MassAction\Actions;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\MassAction\Actions\MassFollow;
use Espo\Core\MassAction\Data;
use Espo\Core\MassAction\Params;
use Espo\Core\MassAction\QueryBuilder;
use Espo\Core\ORM\EntityManager;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\SthCollection;
use Espo\Tools\Stream\Service as StreamService;
use Generator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class MassFollowTest extends TestCase
{
    private QueryBuilder&MockObject $queryBuilder;
    private Acl&MockObject $acl;
    private StreamService&MockObject $streamService;
    private EntityManager&MockObject $entityManager;
    private User&MockObject $user;

    protected function setUp(): void
    {
        $this->queryBuilder = $this->createMock(QueryBuilder::class);
        $this->acl = $this->createMock(Acl::class);
        $this->streamService = $this->createMock(StreamService::class);
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->user = $this->createMock(User::class);

        $this->user->method('getId')->willReturn('user-1');
    }

    public function testProcessThrowsForbiddenWhenNonAdminPassesUserId(): void
    {
        $this->user->method('isEffectiveAdmin')->willReturn(false);

        $action = new MassFollow(
            $this->queryBuilder,
            $this->acl,
            $this->streamService,
            $this->entityManager,
            $this->user,
        );

        $this->expectException(Forbidden::class);

        $action->process(
            Params::createWithIds('Account', ['a-1']),
            Data::fromRaw((object) ['userId' => 'other-user']),
        );
    }

    public function testProcessThrowsForbiddenWhenNoStreamScopeAccess(): void
    {
        $this->acl
            ->expects($this->once())
            ->method('check')
            ->with('Account', Table::ACTION_STREAM)
            ->willReturn(false);

        $action = new MassFollow(
            $this->queryBuilder,
            $this->acl,
            $this->streamService,
            $this->entityManager,
            $this->user,
        );

        $this->expectException(Forbidden::class);

        $action->process(
            Params::createWithIds('Account', ['a-1']),
            Data::fromRaw((object) []),
        );
    }

    public function testProcessStreamsPermittedEntitiesToFollowEntityCollectionAndPreservesResult(): void
    {
        $params = Params::createWithIds('Account', ['a-1', 'a-2', 'a-3', 'a-4']);
        $query = SelectBuilder::create()->from('Account')->build();

        $this->acl
            ->expects($this->once())
            ->method('check')
            ->with('Account', Table::ACTION_STREAM)
            ->willReturn(true);

        $this->queryBuilder
            ->expects($this->once())
            ->method('build')
            ->with($params)
            ->willReturn($query);

        $e1 = $this->createEntity('Account', 'a-1');
        $e2 = $this->createEntity('Account', 'a-2');
        $e3 = $this->createEntity('Account', 'a-3');
        $e4 = $this->createEntity('Account', '00456');

        $sthCollection = $this->createSthCollection([$e1, $e2, $e3, $e4]);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->once())->method('sth')->willReturnSelf();
        $selectBuilder->expects($this->once())->method('find')->willReturn($sthCollection);

        $repository = $this->createMock(RDBRepository::class);
        $repository->expects($this->once())->method('clone')->with($query)->willReturn($selectBuilder);

        $this->entityManager
            ->expects($this->once())
            ->method('getRDBRepository')
            ->with('Account')
            ->willReturn($repository);

        // e1: stream=true, read=true -> permitted
        // e2: stream=false -> denied
        // e3: stream=true, read=false -> denied
        // e4: stream=true, read=true -> permitted
        $this->acl
            ->method('checkEntityStream')
            ->willReturnCallback(fn (Entity $e): bool => $e->getId() !== 'a-2');

        $this->acl
            ->method('checkEntityRead')
            ->willReturnCallback(fn (Entity $e): bool => $e->getId() !== 'a-3');

        $this->streamService->expects($this->never())->method('followEntity');

        /** @var list<string> $receivedIds */
        $receivedIds = [];
        $wasGenerator = false;

        $this->streamService
            ->expects($this->once())
            ->method('followEntityCollection')
            ->willReturnCallback(
                function (string $entityType, iterable $entities, string $userId) use (
                    &$receivedIds,
                    &$wasGenerator
                ): array {
                    $this->assertSame('Account', $entityType);
                    $this->assertSame('user-1', $userId);
                    $wasGenerator = $entities instanceof Generator;

                    foreach ($entities as $entity) {
                        $receivedIds[] = $entity->getId();
                    }

                    return $receivedIds;
                },
            );

        $action = new MassFollow(
            $this->queryBuilder,
            $this->acl,
            $this->streamService,
            $this->entityManager,
            $this->user,
        );

        $result = $action->process($params, Data::fromRaw((object) []));

        $this->assertTrue($wasGenerator, 'MassFollow must pass a streaming Generator to followEntityCollection.');
        $this->assertSame(['a-1', '00456'], $receivedIds);
        $this->assertSame(2, $result->getCount());
        $this->assertSame(['a-1', '00456'], $result->getIds());
    }

    public function testProcessAllowsEffectiveAdminToFollowForAnotherUser(): void
    {
        $this->user->method('isEffectiveAdmin')->willReturn(true);

        $params = Params::createWithIds('Account', ['a-1']);
        $query = SelectBuilder::create()->from('Account')->build();

        $this->acl->method('check')->with('Account', Table::ACTION_STREAM)->willReturn(true);
        $this->acl->method('checkEntityStream')->willReturn(true);
        $this->acl->method('checkEntityRead')->willReturn(true);

        $this->queryBuilder->method('build')->with($params)->willReturn($query);

        $sthCollection = $this->createSthCollection([$this->createEntity('Account', 'a-1')]);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('sth')->willReturnSelf();
        $selectBuilder->method('find')->willReturn($sthCollection);

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('clone')->with($query)->willReturn($selectBuilder);

        $this->entityManager->method('getRDBRepository')->with('Account')->willReturn($repository);

        $this->streamService
            ->expects($this->once())
            ->method('followEntityCollection')
            ->willReturnCallback(function (string $entityType, iterable $entities, string $userId): array {
                $this->assertSame('Account', $entityType);
                $this->assertSame('target-user', $userId);

                $ids = [];

                foreach ($entities as $entity) {
                    $ids[] = $entity->getId();
                }

                return $ids;
            });

        $action = new MassFollow(
            $this->queryBuilder,
            $this->acl,
            $this->streamService,
            $this->entityManager,
            $this->user,
        );

        $result = $action->process($params, Data::fromRaw((object) ['userId' => 'target-user']));

        $this->assertSame(1, $result->getCount());
        $this->assertSame(['a-1'], $result->getIds());
    }

    private function createEntity(string $entityType, string $id): BaseEntity
    {
        $entity = new BaseEntity($entityType, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
            ],
        ], $this->entityManager);
        $entity->set('id', $id);

        return $entity;
    }

    /**
     * @param list<Entity> $entities
     * @return SthCollection<Entity>
     */
    private function createSthCollection(array $entities): SthCollection
    {
        /** @var SthCollection<Entity>&MockObject $collection */
        $collection = $this->createMock(SthCollection::class);
        $collection
            ->method('getIterator')
            ->willReturnCallback(static function () use ($entities): Generator {
                foreach ($entities as $entity) {
                    yield $entity;
                }
            });

        return $collection;
    }
}
