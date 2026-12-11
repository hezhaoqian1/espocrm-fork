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

use Espo\Core\Name\Field;
use Espo\Core\Notification\AssignmentNotificatorFactory;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Notification;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Delete;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\Tools\Notification\CollaboratorsNotificator;
use Espo\Tools\Notification\HookProcessor;
use Espo\Tools\Stream\Service as StreamService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class HookProcessorTest extends TestCase
{
    private Metadata&MockObject $metadata;
    private Config&MockObject $config;
    private EntityManager&MockObject $entityManager;
    private StreamService&MockObject $streamService;
    private AssignmentNotificatorFactory&MockObject $notificatorFactory;
    private User&MockObject $user;
    private CollaboratorsNotificator&MockObject $collaboratorsNotificator;

    protected function setUp(): void
    {
        $this->metadata = $this->createMock(Metadata::class);
        $this->config = $this->createMock(Config::class);
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->streamService = $this->createMock(StreamService::class);
        $this->notificatorFactory = $this->createMock(AssignmentNotificatorFactory::class);
        $this->user = $this->createMock(User::class);
        $this->collaboratorsNotificator = $this->createMock(CollaboratorsNotificator::class);

        $this->user->method('getId')->willReturn('current-user');
        $this->user->method('get')->with(Field::NAME)->willReturn('Current User');
    }

    private function createProcessor(): HookProcessor
    {
        return new HookProcessor(
            $this->metadata,
            $this->config,
            $this->entityManager,
            $this->streamService,
            $this->notificatorFactory,
            $this->user,
            $this->collaboratorsNotificator,
        );
    }

    public function testBeforeRemoveEarlyExitsWhenEntityHasNoId(): void
    {
        $entity = new BaseEntity('Account', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                Field::NAME => ['type' => Entity::VARCHAR],
            ],
        ], $this->entityManager);

        $this->assertFalse($entity->hasId());

        $this->metadata->expects($this->never())->method('get');
        $this->streamService->expects($this->never())->method('getEntityFollowers');
        $this->streamService->expects($this->never())->method('getEntityFollowerIdList');
        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->entityManager->expects($this->never())->method('createEntity');

        $this->createProcessor()->beforeRemove($entity, ['modifiedById' => 'actor-1']);
    }

    public function testAfterRemoveEarlyExitsWhenEntityHasNoId(): void
    {
        $entity = new BaseEntity('Account', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                Field::NAME => ['type' => Entity::VARCHAR],
            ],
        ], $this->entityManager);

        $this->assertFalse($entity->hasId());

        $this->entityManager->expects($this->never())->method('getQueryBuilder');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        $this->createProcessor()->afterRemove($entity);
    }

    public function testBeforeRemoveEarlyExitsWhenStreamDisabled(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-1', 'Acme');

        $this->metadata
            ->expects($this->once())
            ->method('get')
            ->with(['scopes', 'Account', 'stream'])
            ->willReturn(false);

        $this->streamService->expects($this->never())->method('getEntityFollowers');
        $this->streamService->expects($this->never())->method('getEntityFollowerIdList');
        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->entityManager->expects($this->never())->method('createEntity');

        $this->createProcessor()->beforeRemove($entity, ['modifiedById' => 'actor-1']);
    }

    public function testBeforeRemoveUsesFollowerIdListAndSkipsUserLookupWhenNoTargetFollowers(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-1', 'Acme');

        $this->metadata
            ->expects($this->once())
            ->method('get')
            ->with(['scopes', 'Account', 'stream'])
            ->willReturn(true);

        // Must never call getEntityFollowers() (avoids ORDER BY + name hydration) while capping at 200 followers.
        $this->streamService->expects($this->never())->method('getEntityFollowers');

        /** @var array<int, mixed> $onlyInvalidAndSelf */
        $onlyInvalidAndSelf = ['', null, 0, false, 1.5, [], new stdClass(), 'actor-1'];

        $this->streamService
            ->expects($this->exactly(3))
            ->method('getEntityFollowerIdList')
            ->with($entity, 200)
            ->willReturnOnConsecutiveCalls(
                [],
                ['actor-1'],
                $onlyInvalidAndSelf,
            );

        // Must never fetch User name when there are 0 other followers to notify!
        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->entityManager->expects($this->never())->method('createEntity');

        $processor = $this->createProcessor();
        $processor->beforeRemove($entity, ['modifiedById' => 'actor-1']);
        $processor->beforeRemove($entity, ['modifiedById' => 'actor-1']);
        $processor->beforeRemove($entity, ['modifiedById' => 'actor-1']);
    }

    public function testBeforeRemoveNotifiesNormalizedFollowersExcludingRemoverAndPreservingZeroId(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-1', 'Acme Corp');

        $this->metadata
            ->expects($this->once())
            ->method('get')
            ->with(['scopes', 'Account', 'stream'])
            ->willReturn(true);

        $this->streamService->expects($this->never())->method('getEntityFollowers');

        /** @var array<int, mixed> $followers */
        $followers = ['', null, 0, false, '0', '00123', '123', 'actor-1', '0', '00123'];

        $this->streamService
            ->expects($this->once())
            ->method('getEntityFollowerIdList')
            ->with($entity, 200)
            ->willReturn($followers);

        $actor = $this->createUserEntity('actor-1', 'Alice Remover');

        $this->entityManager
            ->expects($this->once())
            ->method('getEntityById')
            ->with(User::ENTITY_TYPE, 'actor-1')
            ->willReturn($actor);

        /** @var list<array<string, mixed>> $createdNotifications */
        $createdNotifications = [];
        $this->entityManager
            ->expects($this->exactly(3))
            ->method('createEntity')
            ->willReturnCallback(function (string $entityType, array $data) use (&$createdNotifications): Entity {
                $this->assertSame(Notification::ENTITY_TYPE, $entityType);
                $createdNotifications[] = $data;

                return $this->createMock(Notification::class);
            });

        $this->createProcessor()->beforeRemove($entity, ['modifiedById' => 'actor-1']);

        $this->assertCount(3, $createdNotifications);
        $this->assertSame(['0', '00123', '123'], array_column($createdNotifications, 'userId'));

        foreach ($createdNotifications as $payload) {
            $this->assertSame(Notification::TYPE_ENTITY_REMOVED, $payload['type']);
            $this->assertSame([
                'entityType' => 'Account',
                'entityId' => 'acc-1',
                'entityName' => 'Acme Corp',
                'userId' => 'actor-1',
                'userName' => 'Alice Remover',
            ], $payload['data']);
        }
    }

    public function testBeforeRemoveFallsBackToCurrentUserWithoutUserLookup(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-2', 'Beta LLC');

        $this->metadata
            ->expects($this->once())
            ->method('get')
            ->with(['scopes', 'Account', 'stream'])
            ->willReturn(true);

        $this->streamService->expects($this->never())->method('getEntityFollowers');
        $this->streamService
            ->expects($this->once())
            ->method('getEntityFollowerIdList')
            ->with($entity, 200)
            ->willReturn(['current-user', 'u-2']);

        $this->entityManager->expects($this->never())->method('getEntityById');

        $this->entityManager
            ->expects($this->once())
            ->method('createEntity')
            ->with(Notification::ENTITY_TYPE, [
                'userId' => 'u-2',
                'type' => Notification::TYPE_ENTITY_REMOVED,
                'data' => [
                    'entityType' => 'Account',
                    'entityId' => 'acc-2',
                    'entityName' => 'Beta LLC',
                    'userId' => 'current-user',
                    'userName' => 'Current User',
                ],
            ])
            ->willReturn($this->createMock(Notification::class));

        $this->createProcessor()->beforeRemove($entity, []);
    }

    public function testBeforeRemoveTreatsEmptyModifiedByIdAsUnsetAndExcludesCurrentUser(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-empty-mod', 'Gamma Inc');

        $this->metadata
            ->expects($this->once())
            ->method('get')
            ->with(['scopes', 'Account', 'stream'])
            ->willReturn(true);

        $this->streamService
            ->expects($this->once())
            ->method('getEntityFollowerIdList')
            ->with($entity, 200)
            ->willReturn(['current-user']);

        // Empty modifiedById must fall back to current-user, excluding self -> 0 DB/create calls.
        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->entityManager->expects($this->never())->method('createEntity');

        $this->createProcessor()->beforeRemove($entity, ['modifiedById' => '']);
    }

    public function testBeforeRemoveHandlesMissingModifiedByUserAndNullCurrentUserNameWithoutError(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-missing-mod', 'Delta Co');

        $this->metadata
            ->expects($this->once())
            ->method('get')
            ->with(['scopes', 'Account', 'stream'])
            ->willReturn(true);

        $this->streamService
            ->expects($this->exactly(2))
            ->method('getEntityFollowerIdList')
            ->with($entity, 200)
            ->willReturn(['u-2']);

        // Missing user lookup cached once, falls back to ID string without warning/TypeError.
        $this->entityManager
            ->expects($this->once())
            ->method('getEntityById')
            ->with(User::ENTITY_TYPE, 'deleted-user-id')
            ->willReturn(null);

        /** @var list<array<string, mixed>> $created */
        $created = [];
        $this->entityManager
            ->expects($this->exactly(2))
            ->method('createEntity')
            ->willReturnCallback(function (string $entityType, array $data) use (&$created): Entity {
                $this->assertSame(Notification::ENTITY_TYPE, $entityType);
                $created[] = $data;

                return $this->createMock(Notification::class);
            });

        $processor = $this->createProcessor();
        $processor->beforeRemove($entity, ['modifiedById' => 'deleted-user-id']);
        $processor->beforeRemove($entity, ['modifiedById' => 'deleted-user-id']);

        $this->assertCount(2, $created);
        $this->assertSame('deleted-user-id', $created[0]['data']['userName']);
        $this->assertSame('deleted-user-id', $created[1]['data']['userName']);

        // Also verify current user with null name falls back to user ID string.
        $nullNameUser = $this->createMock(User::class);
        $nullNameUser->method('getId')->willReturn('0');
        $nullNameUser->method('get')->with(Field::NAME)->willReturn(null);

        $em2 = $this->createMock(EntityManager::class);
        $em2->expects($this->never())->method('getEntityById');
        $em2->expects($this->once())
            ->method('createEntity')
            ->with(Notification::ENTITY_TYPE, [
                'userId' => 'u-3',
                'type' => Notification::TYPE_ENTITY_REMOVED,
                'data' => [
                    'entityType' => 'Account',
                    'entityId' => 'acc-missing-mod',
                    'entityName' => 'Delta Co',
                    'userId' => '0',
                    'userName' => '0',
                ],
            ])
            ->willReturn($this->createMock(Notification::class));

        $stream2 = $this->createMock(StreamService::class);
        $stream2
            ->expects($this->once())
            ->method('getEntityFollowerIdList')
            ->with($entity, 200)
            ->willReturn(['0', 'u-3']);

        $meta2 = $this->createMock(Metadata::class);
        $meta2->method('get')->with(['scopes', 'Account', 'stream'])->willReturn(true);

        $processor2 = new HookProcessor(
            $meta2,
            $this->config,
            $em2,
            $stream2,
            $this->notificatorFactory,
            $nullNameUser,
            $this->collaboratorsNotificator,
        );
        $processor2->beforeRemove($entity, ['modifiedById' => '']);
    }

    public function testAfterRemoveExecutesTwoSeparateIndexedDeletesWithoutOrAndSqlParity(): void
    {
        $entity = $this->createTargetEntity('Account', '00123', 'Acme Corp');

        $this->entityManager
            ->method('getQueryBuilder')
            ->willReturn(new QueryBuilder());

        /** @var list<Delete> $executedDeletes */
        $executedDeletes = [];
        $executor = $this->createMock(QueryExecutor::class);
        $executor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Delete $delete) use (&$executedDeletes): PDOStatement {
                $executedDeletes[] = $delete;

                return $this->createMock(PDOStatement::class);
            });

        $this->entityManager
            ->method('getQueryExecutor')
            ->willReturn($executor);

        $this->createProcessor()->afterRemove($entity);

        $this->assertCount(2, $executedDeletes);

        $raw0 = $executedDeletes[0]->getRaw();
        $raw1 = $executedDeletes[1]->getRaw();

        $this->assertSame(Notification::ENTITY_TYPE, $raw0['from'] ?? null);
        $this->assertSame([
            'relatedId' => '00123',
            'relatedType' => 'Account',
        ], $raw0['whereClause'] ?? null);

        $this->assertSame(Notification::ENTITY_TYPE, $raw1['from'] ?? null);
        $this->assertSame([
            'relatedParentId' => '00123',
            'relatedParentType' => 'Account',
        ], $raw1['whereClause'] ?? null);

        // Verify MariaDB 11.4 and PostgreSQL 17 SQL parity (two indexed DELETEs, zero OR predicates).
        $ormMetadata = new OrmMetadata(new class () implements MetadataDataProvider {
            /**
             * @return array<string, mixed>
             */
            public function get(): array
            {
                return [
                    Notification::ENTITY_TYPE => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'relatedId' => ['type' => Entity::FOREIGN_ID],
                            'relatedType' => ['type' => Entity::FOREIGN_TYPE],
                            'relatedParentId' => ['type' => Entity::FOREIGN_ID],
                            'relatedParentType' => ['type' => Entity::FOREIGN_TYPE],
                        ],
                    ],
                ];
            }
        });

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(fn (string $v): string => "'" . str_replace("'", "''", $v) . "'");

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')
            ->with(Notification::ENTITY_TYPE)
            ->willReturnCallback(fn (): Notification => new Notification(Notification::ENTITY_TYPE, [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'relatedId' => ['type' => Entity::FOREIGN_ID],
                    'relatedType' => ['type' => Entity::FOREIGN_TYPE],
                    'relatedParentId' => ['type' => Entity::FOREIGN_ID],
                    'relatedParentType' => ['type' => Entity::FOREIGN_TYPE],
                ],
            ], $this->entityManager));
        $mysqlComposer = new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata);
        $pgComposer = new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata);

        $mysqlSql0 = $mysqlComposer->composeDelete($executedDeletes[0]);
        $mysqlSql1 = $mysqlComposer->composeDelete($executedDeletes[1]);
        $pgSql0 = $pgComposer->composeDelete($executedDeletes[0]);
        $pgSql1 = $pgComposer->composeDelete($executedDeletes[1]);

        foreach ([$mysqlSql0, $mysqlSql1, $pgSql0, $pgSql1] as $sql) {
            $this->assertStringNotContainsString(' OR ', $sql);
        }

        $this->assertStringContainsString('DELETE FROM `notification`', $mysqlSql0);
        $this->assertStringContainsString("related_id = '00123'", $mysqlSql0);
        $this->assertStringContainsString("related_type = 'Account'", $mysqlSql0);

        $this->assertStringContainsString('DELETE FROM `notification`', $mysqlSql1);
        $this->assertStringContainsString("related_parent_id = '00123'", $mysqlSql1);
        $this->assertStringContainsString("related_parent_type = 'Account'", $mysqlSql1);

        $this->assertStringContainsString('DELETE FROM "notification"', $pgSql0);
        $this->assertStringContainsString('"notification"."related_id" = \'00123\'', $pgSql0);
        $this->assertStringContainsString('"notification"."related_type" = \'Account\'', $pgSql0);

        $this->assertStringContainsString('DELETE FROM "notification"', $pgSql1);
        $this->assertStringContainsString('"notification"."related_parent_id" = \'00123\'', $pgSql1);
        $this->assertStringContainsString('"notification"."related_parent_type" = \'Account\'', $pgSql1);
    }

    private function createTargetEntity(string $entityType, string $id, string $name): BaseEntity
    {
        $entity = new BaseEntity($entityType, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                Field::NAME => ['type' => Entity::VARCHAR],
            ],
        ], $this->entityManager);
        $entity->set([
            'id' => $id,
            Field::NAME => $name,
        ]);

        return $entity;
    }

    private function createUserEntity(string $id, string $name): User
    {
        $user = new User(User::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                Field::NAME => ['type' => Entity::VARCHAR],
                'firstName' => ['type' => Entity::VARCHAR],
                'lastName' => ['type' => Entity::VARCHAR],
            ],
        ], $this->entityManager, $this->createMock(OrmHelper::class));
        $user->set([
            'id' => $id,
            Field::NAME => $name,
        ]);

        return $user;
    }
}
