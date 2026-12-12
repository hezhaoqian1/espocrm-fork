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

namespace tests\unit\Espo\Tools\Stream\Jobs;

use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;
use Espo\Core\AclManager;
use Espo\Core\Job\Job\Data;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Entities\Note;
use Espo\Entities\StreamSubscription;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Notification\HookProcessor\Params;
use Espo\Tools\Notification\Service as NotificationService;
use Espo\Tools\Stream\Jobs\AutoFollow;
use Espo\Tools\Stream\Service as StreamService;
use PDO;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class AutoFollowTest extends TestCase
{
    private StreamService&MockObject $streamService;
    private NotificationService&MockObject $notificationService;
    private AclManager&MockObject $aclManager;
    private EntityManager&MockObject $entityManager;

    protected function setUp(): void
    {
        $this->streamService = $this->createMock(StreamService::class);
        $this->notificationService = $this->createMock(NotificationService::class);
        $this->aclManager = $this->createMock(AclManager::class);
        $this->entityManager = $this->createMock(EntityManager::class);
    }

    private function createJob(): AutoFollow
    {
        return new AutoFollow(
            $this->streamService,
            $this->notificationService,
            $this->aclManager,
            $this->entityManager,
        );
    }

    public function testRunEarlyExitsOnInvalidOrEmptyInputsWithoutQueryingUsersOrSubscriptions(): void
    {
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->entityManager->expects($this->never())->method('getRDBRepository');
        $this->streamService->expects($this->never())->method('checkIsFollowed');
        $this->streamService->expects($this->never())->method('followEntityMass');
        $this->notificationService->expects($this->never())->method('notifyAboutNote');

        $this->streamService
            ->expects($this->once())
            ->method('checkIsEnabled')
            ->with('Account')
            ->willReturn(true);

        $this->entityManager
            ->expects($this->once())
            ->method('hasRepository')
            ->with('Account')
            ->willReturn(true);

        $this->entityManager
            ->expects($this->once())
            ->method('getEntityById')
            ->with('Account', '0')
            ->willReturn(null);

        $job = $this->createJob();

        $job->run(Data::create([]));
        $job->run(Data::create(['entityType' => '', 'entityId' => 'acc-1', 'userIdList' => ['u-1']]));
        $job->run(Data::create(['entityType' => 'Account', 'entityId' => '', 'userIdList' => ['u-1']]));
        $job->run(Data::create(['entityType' => 123, 'entityId' => 'acc-1', 'userIdList' => ['u-1']]));
        $job->run(Data::create(['entityType' => 'Account', 'entityId' => false, 'userIdList' => ['u-1']]));
        $job->run(Data::create(['entityType' => 'Account', 'entityId' => 'acc-1', 'userIdList' => []]));
        $job->run(Data::create(['entityType' => 'Account', 'entityId' => 'acc-1', 'userIdList' => 'not-an-array']));
        $job->run(Data::create([
            'entityType' => 'Account',
            'entityId' => 'acc-1',
            'userIdList' => ['', null, 0, false, 1.5, [], new stdClass()],
        ]));

        // Valid entityId '0' with valid userIdList -> calls getEntityById('Account', '0'), returns when null.
        $job->run(Data::create(['entityType' => 'Account', 'entityId' => '0', 'userIdList' => ['u-1']]));
    }

    public function testRunEarlyExitsWhenStreamDisabled(): void
    {
        $this->streamService
            ->expects($this->once())
            ->method('checkIsEnabled')
            ->with('Account')
            ->willReturn(false);

        $this->entityManager->expects($this->never())->method('hasRepository');
        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->entityManager->expects($this->never())->method('getRDBRepository');
        $this->aclManager->expects($this->never())->method('checkEntityStream');
        $this->streamService->expects($this->never())->method('followEntityMass');
        $this->notificationService->expects($this->never())->method('notifyAboutNote');

        $this->createJob()->run(Data::create([
            'entityType' => 'Account',
            'entityId' => 'acc-1',
            'userIdList' => ['u-1', 'u-2'],
        ]));
    }

    public function testRunEarlyExitsWhenRepositoryMissing(): void
    {
        $this->streamService
            ->expects($this->once())
            ->method('checkIsEnabled')
            ->with('MissingEntity')
            ->willReturn(true);

        $this->entityManager
            ->expects($this->once())
            ->method('hasRepository')
            ->with('MissingEntity')
            ->willReturn(false);

        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->entityManager->expects($this->never())->method('getRDBRepository');
        $this->aclManager->expects($this->never())->method('checkEntityStream');
        $this->streamService->expects($this->never())->method('followEntityMass');
        $this->notificationService->expects($this->never())->method('notifyAboutNote');

        $this->createJob()->run(Data::create([
            'entityType' => 'MissingEntity',
            'entityId' => 'missing-1',
            'userIdList' => ['u-1'],
        ]));
    }

    public function testRunExcludesInactiveAndSystemUsersAndCallsFollowEntityMassWithSkipAclCheck(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-1');
        $activeUser = $this->createUser('u-active');
        $systemUser = $this->createUser('u-system', User::TYPE_SYSTEM);
        $note = $this->createNote('note-1');

        $this->streamService
            ->expects($this->once())
            ->method('checkIsEnabled')
            ->with('Account')
            ->willReturn(true);

        $this->entityManager
            ->expects($this->once())
            ->method('hasRepository')
            ->with('Account')
            ->willReturn(true);

        $this->entityManager
            ->expects($this->once())
            ->method('getEntityById')
            ->with('Account', 'acc-1')
            ->willReturn($entity);

        $userBuilder = $this->createMock(RDBSelectBuilder::class);
        $userBuilder
            ->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([
                // Inactive user ('u-inactive') is filtered out by DB via User::ATTR_IS_ACTIVE => true.
                $activeUser,
                $systemUser,
            ]));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo
            ->expects($this->once())
            ->method('where')
            ->with([
                Attribute::ID => ['u-active', 'u-inactive', 'u-system'],
                User::ATTR_IS_ACTIVE => true,
            ])
            ->willReturn($userBuilder);

        // System user must be skipped before checkEntityStream().
        $this->aclManager
            ->expects($this->once())
            ->method('checkEntityStream')
            ->with($activeUser, $entity)
            ->willReturn(true);

        $this->aclManager
            ->expects($this->once())
            ->method('checkEntityRead')
            ->with($activeUser, $entity)
            ->willReturn(true);

        $subBuilder = $this->createMock(RDBSelectBuilder::class);
        $subBuilder
            ->expects($this->once())
            ->method('where')
            ->with([
                'entityType' => 'Account',
                'entityId' => 'acc-1',
                'userId' => ['u-active'],
            ])
            ->willReturnSelf();
        $subBuilder
            ->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([]));

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->expects($this->once())->method('select')->with(['userId'])->willReturn($subBuilder);

        $noteBuilder = $this->createMock(RDBSelectBuilder::class);
        $noteBuilder->expects($this->once())->method('order')->with('number')->willReturnSelf();
        $noteBuilder->expects($this->once())->method('find')->willReturn(new EntityCollection([$note]));

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo
            ->expects($this->once())
            ->method('where')
            ->with([
                'parentType' => 'Account',
                'parentId' => 'acc-1',
            ])
            ->willReturn($noteBuilder);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);

        $this->entityManager
            ->expects($this->once())
            ->method('getRDBRepository')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturn($subRepo);

        $this->streamService
            ->expects($this->once())
            ->method('followEntityMass')
            ->with($entity, ['u-active'], true);

        $this->notificationService
            ->expects($this->once())
            ->method('notifyAboutNote')
            ->with(['u-active'], $note, $this->isInstanceOf(Params::class));

        $this->createJob()->run(Data::create([
            'entityType' => 'Account',
            'entityId' => 'acc-1',
            'userIdList' => ['u-active', 'u-inactive', 'u-system'],
        ]));
    }

    public function testRunBatchesUsersAndSubscriptionsBy500PreservesOrderAndZeroIdAndNotifies(): void
    {
        $entity = $this->createTargetEntity('Account', '0');

        $this->streamService
            ->expects($this->once())
            ->method('checkIsEnabled')
            ->with('Account')
            ->willReturn(true);

        $this->entityManager
            ->expects($this->once())
            ->method('hasRepository')
            ->with('Account')
            ->willReturn(true);

        $this->entityManager
            ->expects($this->once())
            ->method('getEntityById')
            ->with('Account', '0')
            ->willReturn($entity);

        // Must never do per-user checkIsFollowed() N+1 queries!
        $this->streamService->expects($this->never())->method('checkIsFollowed');

        // 1005 unique valid string IDs mixed with invalid values & duplicates:
        // '0' (allowed, not followed)
        // '00123' (allowed, already followed)
        // '123' (allowed, not followed - must not collide with '00123')
        // 'missing-user' (missing from DB)
        // 'denied-user' (ACL false)
        // 'not-impl-user' (ACL throws AclNotImplemented)
        // 'u-7' .. 'u-1005' (allowed, 'u-1005' already followed)
        $rawUserIdList = [
            '',
            null,
            0,
            false,
            1.5,
            [],
            new stdClass(),
            '0',
            '00123',
            '123',
            'missing-user',
            'denied-user',
            'not-impl-user',
            '0',
            '123',
        ];

        for ($i = 7; $i <= 1005; $i++) {
            $rawUserIdList[] = 'u-' . $i;
        }

        $rawUserIdList[] = '00123';
        $rawUserIdList[] = 'u-1005';

        /** @var array<int, list<mixed>> $userQueryChunks */
        $userQueryChunks = [];

        $userRepo = $this->createMock(RDBRepository::class);
        // Must never do per-user getById() N+1 queries!
        $userRepo->expects($this->never())->method('getById');
        $userRepo
            ->expects($this->exactly(3))
            ->method('where')
            ->willReturnCallback(function (array $where) use (&$userQueryChunks): RDBSelectBuilder {
                $this->assertTrue($where[User::ATTR_IS_ACTIVE] ?? null);
                $this->assertIsArray($where[Attribute::ID] ?? null);
                $userQueryChunks[] = $where[Attribute::ID];

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder
                    ->expects($this->once())
                    ->method('find')
                    ->willReturnCallback(function () use (&$userQueryChunks): EntityCollection {
                        $chunk = $userQueryChunks[count($userQueryChunks) - 1];
                        $users = [];

                        foreach ($chunk as $uid) {
                            if ($uid === 'missing-user') {
                                continue;
                            }

                            $users[] = $this->createUser((string) $uid);
                        }

                        return new EntityCollection($users);
                    });

                return $builder;
            });

        $this->aclManager
            ->method('checkEntityStream')
            ->willReturnCallback(function (User $user, Entity $e) use ($entity): bool {
                $this->assertSame($entity, $e);

                if ($user->getId() === 'denied-user') {
                    return false;
                }

                if ($user->getId() === 'not-impl-user') {
                    throw new AclNotImplemented();
                }

                return true;
            });

        $this->aclManager
            ->method('checkEntityRead')
            ->willReturnCallback(function (User $user, Entity $e) use ($entity): bool {
                $this->assertSame($entity, $e);

                return true;
            });

        /** @var array<int, list<mixed>> $subQueryChunks */
        $subQueryChunks = [];

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo
            ->expects($this->exactly(3))
            ->method('select')
            ->with(['userId'])
            ->willReturnCallback(function () use (&$subQueryChunks): RDBSelectBuilder {
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder
                    ->expects($this->once())
                    ->method('where')
                    ->willReturnCallback(function (array $where) use (&$subQueryChunks, $builder): RDBSelectBuilder {
                        $this->assertSame('Account', $where['entityType'] ?? null);
                        $this->assertSame('0', $where['entityId'] ?? null);
                        $this->assertIsArray($where['userId'] ?? null);

                        $subQueryChunks[] = $where['userId'];

                        return $builder;
                    });
                $builder
                    ->expects($this->once())
                    ->method('find')
                    ->willReturnCallback(function () use (&$subQueryChunks): EntityCollection {
                        $chunk = $subQueryChunks[count($subQueryChunks) - 1];
                        $existing = [];

                        foreach (['00123', 'u-1005'] as $alreadyId) {
                            if (in_array($alreadyId, $chunk, true)) {
                                $existing[] = $this->createSubscription($alreadyId, 'Account', '0');
                            }
                        }

                        return new EntityCollection($existing);
                    });

                return $builder;
            });

        $note1 = $this->createNote('n-1');
        $note2 = $this->createNote('n-2');

        $noteSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $noteSelectBuilder
            ->expects($this->once())
            ->method('order')
            ->with('number')
            ->willReturnSelf();
        $noteSelectBuilder
            ->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$note1, $note2]));

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo
            ->expects($this->once())
            ->method('where')
            ->with([
                'parentType' => 'Account',
                'parentId' => '0',
            ])
            ->willReturn($noteSelectBuilder);

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);

        $this->entityManager
            ->method('getRDBRepository')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturn($subRepo);

        /** @var list<string> $followedUserIds */
        $followedUserIds = [];
        $this->streamService
            ->expects($this->once())
            ->method('followEntityMass')
            ->willReturnCallback(function (Entity $e, array $userIds, bool $skipAclCheck = false) use ($entity, &$followedUserIds): void {
                $this->assertSame($entity, $e);
                $this->assertTrue($skipAclCheck);
                $followedUserIds = $userIds;
            });

        /** @var list<array{userIds: string[], note: Note, params: ?Params}> $notifiedCalls */
        $notifiedCalls = [];
        $this->notificationService
            ->expects($this->exactly(2))
            ->method('notifyAboutNote')
            ->willReturnCallback(function (array $userIds, Note $note, ?Params $params) use (&$notifiedCalls): void {
                $notifiedCalls[] = [
                    'userIds' => $userIds,
                    'note' => $note,
                    'params' => $params,
                ];
            });

        $this->createJob()->run(Data::create([
            'entityType' => 'Account',
            'entityId' => '0',
            'userIdList' => $rawUserIdList,
        ]));

        // 1005 unique valid user IDs -> chunks [500, 500, 5].
        $this->assertCount(3, $userQueryChunks);
        $this->assertCount(500, $userQueryChunks[0]);
        $this->assertCount(500, $userQueryChunks[1]);
        $this->assertCount(5, $userQueryChunks[2]);
        $this->assertSame('0', $userQueryChunks[0][0]);
        $this->assertSame('00123', $userQueryChunks[0][1]);
        $this->assertSame('123', $userQueryChunks[0][2]);

        // 1002 eligible users (1005 minus missing-user, denied-user, not-impl-user) -> chunks [500, 500, 2].
        $this->assertCount(3, $subQueryChunks);
        $this->assertCount(500, $subQueryChunks[0]);
        $this->assertCount(500, $subQueryChunks[1]);
        $this->assertCount(2, $subQueryChunks[2]);

        // 1000 newly followed users (1002 minus 00123 and u-1005), preserving input order.
        $this->assertCount(1000, $followedUserIds);
        $this->assertSame('0', $followedUserIds[0]);
        $this->assertSame('123', $followedUserIds[1]);
        $this->assertSame('u-7', $followedUserIds[2]);
        $this->assertSame('u-1004', $followedUserIds[999]);
        $this->assertNotContains('00123', $followedUserIds);
        $this->assertNotContains('u-1005', $followedUserIds);

        // Both notes notified with same user list and shared Params instance.
        $this->assertCount(2, $notifiedCalls);
        $this->assertSame($followedUserIds, $notifiedCalls[0]['userIds']);
        $this->assertSame($note1, $notifiedCalls[0]['note']);
        $this->assertSame($followedUserIds, $notifiedCalls[1]['userIds']);
        $this->assertSame($note2, $notifiedCalls[1]['note']);
        $this->assertInstanceOf(Params::class, $notifiedCalls[0]['params']);
        $this->assertSame($notifiedCalls[0]['params'], $notifiedCalls[1]['params']);
        $this->assertNotEmpty($notifiedCalls[0]['params']->actionId);
    }

    public function testRunEarlyExitsWhenNoEligibleUsersWithoutQueryingSubscriptions(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-1');

        $this->streamService
            ->expects($this->once())
            ->method('checkIsEnabled')
            ->with('Account')
            ->willReturn(true);

        $this->entityManager
            ->expects($this->once())
            ->method('hasRepository')
            ->with('Account')
            ->willReturn(true);

        $this->entityManager
            ->expects($this->once())
            ->method('getEntityById')
            ->with('Account', 'acc-1')
            ->willReturn($entity);

        $builder = $this->createMock(RDBSelectBuilder::class);
        $builder->expects($this->once())->method('find')->willReturn(new EntityCollection([
            $this->createUser('u-denied'),
        ]));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo
            ->expects($this->once())
            ->method('where')
            ->with([
                Attribute::ID => ['u-denied'],
                User::ATTR_IS_ACTIVE => true,
            ])
            ->willReturn($builder);

        $this->entityManager
            ->expects($this->once())
            ->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);

        $this->aclManager->expects($this->once())->method('checkEntityStream')->willReturn(false);

        $this->entityManager->expects($this->never())->method('getRDBRepository');
        $this->streamService->expects($this->never())->method('followEntityMass');
        $this->notificationService->expects($this->never())->method('notifyAboutNote');

        $this->createJob()->run(Data::create([
            'entityType' => 'Account',
            'entityId' => 'acc-1',
            'userIdList' => ['u-denied'],
        ]));
    }

    public function testRunEarlyExitsWhenAllEligibleUsersAlreadyFollowed(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-1');

        $this->streamService
            ->expects($this->once())
            ->method('checkIsEnabled')
            ->with('Account')
            ->willReturn(true);

        $this->entityManager
            ->expects($this->once())
            ->method('hasRepository')
            ->with('Account')
            ->willReturn(true);

        $this->entityManager
            ->expects($this->once())
            ->method('getEntityById')
            ->with('Account', 'acc-1')
            ->willReturn($entity);

        $userBuilder = $this->createMock(RDBSelectBuilder::class);
        $userBuilder->expects($this->once())->method('find')->willReturn(new EntityCollection([
            $this->createUser('u-1'),
        ]));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo
            ->expects($this->once())
            ->method('where')
            ->with([
                Attribute::ID => ['u-1'],
                User::ATTR_IS_ACTIVE => true,
            ])
            ->willReturn($userBuilder);

        $this->entityManager
            ->expects($this->once())
            ->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);

        $this->aclManager->expects($this->once())->method('checkEntityStream')->willReturn(true);
        $this->aclManager->expects($this->once())->method('checkEntityRead')->willReturn(true);

        $subBuilder = $this->createMock(RDBSelectBuilder::class);
        $subBuilder->expects($this->once())->method('where')->with([
            'entityType' => 'Account',
            'entityId' => 'acc-1',
            'userId' => ['u-1'],
        ])->willReturnSelf();
        $subBuilder->expects($this->once())->method('find')->willReturn(new EntityCollection([
            $this->createSubscription('u-1', 'Account', 'acc-1'),
        ]));

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->expects($this->once())->method('select')->with(['userId'])->willReturn($subBuilder);

        $this->entityManager
            ->expects($this->once())
            ->method('getRDBRepository')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturn($subRepo);

        $this->streamService->expects($this->never())->method('followEntityMass');
        $this->notificationService->expects($this->never())->method('notifyAboutNote');

        $this->createJob()->run(Data::create([
            'entityType' => 'Account',
            'entityId' => 'acc-1',
            'userIdList' => ['u-1'],
        ]));
    }

    public function testBatchedQueriesSqlParityMariaDbAndPostgresql(): void
    {
        $ormMetadata = new OrmMetadata(new class () implements MetadataDataProvider {
            /**
             * @return array<string, mixed>
             */
            public function get(): array
            {
                return [
                    User::ENTITY_TYPE => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'isActive' => ['type' => Entity::BOOL],
                        ],
                    ],
                    StreamSubscription::ENTITY_TYPE => [
                        'attributes' => [
                            'id' => ['type' => Entity::ID, 'dbType' => 'bigint', 'autoincrement' => true],
                            'entityId' => ['type' => Entity::FOREIGN_ID],
                            'entityType' => ['type' => Entity::FOREIGN_TYPE],
                            'userId' => ['type' => Entity::FOREIGN_ID],
                        ],
                    ],
                ];
            }
        });

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(fn (string $v): string => "'" . str_replace("'", "''", $v) . "'");

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')
            ->willReturnCallback(fn (string $entityType): Entity => match ($entityType) {
                User::ENTITY_TYPE => $this->createUser(''),
                StreamSubscription::ENTITY_TYPE => $this->createSubscription('', '', ''),
                default => $this->createTargetEntity($entityType, ''),
            });
        $mysqlComposer = new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata);
        $pgComposer = new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata);

        $userSelect = SelectBuilder::create()
            ->from(User::ENTITY_TYPE)
            ->select([Attribute::ID])
            ->where([
                Attribute::ID => ['0', '00123', '123'],
                User::ATTR_IS_ACTIVE => true,
            ])
            ->build();

        $subSelect = SelectBuilder::create()
            ->from(StreamSubscription::ENTITY_TYPE)
            ->select(['userId'])
            ->where([
                'entityType' => 'Account',
                'entityId' => '0',
                'userId' => ['0', '00123', '123'],
            ])
            ->build();

        $this->assertStringContainsString("IN ('0','00123','123')", $mysqlComposer->composeSelect($userSelect));
        $this->assertStringContainsString("IN ('0','00123','123')", $pgComposer->composeSelect($userSelect));
        $this->assertStringContainsString("IN ('0','00123','123')", $mysqlComposer->composeSelect($subSelect));
        $this->assertStringContainsString("IN ('0','00123','123')", $pgComposer->composeSelect($subSelect));
    }

    public function testMariaDbCiPadSpaceFallbackResolvesUsersAndPreventsDuplicateSubscriptions(): void
    {
        // Case A: MariaDB CI — requested ['USER1', 'user2'], DB returns User('user1') and User('user2').
        // Subscription batch returns StreamSubscription(userId: 'USER2') for 'user2' -> 'user2' is ALREADY followed!
        // Only 'USER1' should be passed to followEntityMass and notified!
        $entity = $this->createTargetEntity('Account', 'acc-ci');
        $u1 = $this->createUser('user1');
        $u2 = $this->createUser('user2');

        $this->streamService->method('checkIsEnabled')->with('Account')->willReturn(true);
        $this->entityManager->method('hasRepository')->with('Account')->willReturn(true);
        $this->entityManager->method('getEntityById')->with('Account', 'acc-ci')->willReturn($entity);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->willReturnCallback(function (array $where) use ($u1, $u2): RDBSelectBuilder {
            $builder = $this->createMock(RDBSelectBuilder::class);
            $idClause = $where[Attribute::ID] ?? null;

            if (is_array($idClause)) {
                $builder->method('find')->willReturn(new EntityCollection([$u1, $u2]));
            } else {
                $builder->method('findOne')->willReturn($idClause === 'USER1' ? $u1 : null);
            }

            return $builder;
        });

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->method('select')->with(['userId'])->willReturnCallback(function () use ($entity): RDBSelectBuilder {
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->method('where')->willReturnSelf();
            $builder->method('find')->willReturn(new EntityCollection([
                $this->createSubscription('USER2', 'Account', $entity->getId()),
            ]));

            return $builder;
        });

        $noteBuilder = $this->createMock(RDBSelectBuilder::class);
        $noteBuilder->method('order')->willReturnSelf();
        $noteBuilder->method('find')->willReturn(new EntityCollection([$this->createNote('note-1')]));

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('where')->willReturn($noteBuilder);

        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [Note::class, $noteRepo],
        ]);
        $this->entityManager->method('getRDBRepository')->with(StreamSubscription::ENTITY_TYPE)->willReturn($subRepo);

        $this->aclManager->method('checkEntityStream')->willReturn(true);
        $this->aclManager->method('checkEntityRead')->willReturn(true);

        // DB-native checkIsFollowed() returns true for 'user2' (CI match against 'USER2') and false for 'USER1'.
        $this->streamService->method('checkIsFollowed')->willReturnCallback(
            static fn (Entity $e, string $uid): bool => $uid === 'user2'
        );

        $followedIds = [];
        $this->streamService
            ->expects($this->once())
            ->method('followEntityMass')
            ->willReturnCallback(static function (Entity $e, array $ids) use (&$followedIds): void {
                $followedIds = $ids;
            });

        $notifiedIds = [];
        $this->notificationService
            ->expects($this->once())
            ->method('notifyAboutNote')
            ->willReturnCallback(static function (array $ids) use (&$notifiedIds): void {
                $notifiedIds = $ids;
            });

        $this->createJob()->run(Data::create([
            'entityType' => 'Account',
            'entityId' => 'acc-ci',
            'userIdList' => ['user1', 'USER1', 'user2'],
        ]));

        // Both 'user1' and 'USER1' resolve to canonical 'user1' -> deduplicated to ONE follow & ONE notification!
        $this->assertSame(['user1'], $followedIds, 'Collation-equivalent user1/USER1 must deduplicate to canonical user1 and user2 must NOT get duplicate subscription');
        $this->assertSame(['user1'], $notifiedIds);
    }

    private function createTargetEntity(string $entityType, string $id): BaseEntity
    {
        $entity = new BaseEntity($entityType, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
            ],
        ], $this->entityManager);
        $entity->set('id', $id);

        return $entity;
    }

    private function createUser(string $id, string $type = User::TYPE_REGULAR, bool $isActive = true): User
    {
        $user = new User(User::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'type' => ['type' => Entity::VARCHAR],
                'isActive' => ['type' => Entity::BOOL],
            ],
        ], $this->entityManager, $this->createMock(OrmHelper::class));
        $user->set([
            'id' => $id,
            'type' => $type,
            'isActive' => $isActive,
        ]);

        return $user;
    }

    private function createSubscription(string $userId, string $entityType, string $entityId): StreamSubscription
    {
        $sub = new StreamSubscription(StreamSubscription::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'entityId' => ['type' => Entity::FOREIGN_ID],
                'entityType' => ['type' => Entity::FOREIGN_TYPE],
                'userId' => ['type' => Entity::FOREIGN_ID],
            ],
        ], $this->entityManager);
        $sub->set([
            'userId' => $userId,
            'entityType' => $entityType,
            'entityId' => $entityId,
        ]);

        return $sub;
    }

    private function createNote(string $id): Note
    {
        $note = new Note(Note::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
            ],
        ], $this->entityManager);
        $note->set('id', $id);

        return $note;
    }
}
