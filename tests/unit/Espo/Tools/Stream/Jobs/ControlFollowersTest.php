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
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Entities\StreamSubscription;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Stream\Jobs\ControlFollowers;
use Espo\Tools\Stream\Service as StreamService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class ControlFollowersTest extends TestCase
{
    private StreamService&MockObject $streamService;
    private AclManager&MockObject $aclManager;
    private EntityManager&MockObject $entityManager;

    protected function setUp(): void
    {
        $this->streamService = $this->createMock(StreamService::class);
        $this->aclManager = $this->createMock(AclManager::class);
        $this->entityManager = $this->createMock(EntityManager::class);
    }

    private function createJob(?UserAclManagerProvider $userAclManagerProvider = null): ControlFollowers
    {
        return new ControlFollowers(
            $this->streamService,
            $this->aclManager,
            $this->entityManager,
            $userAclManagerProvider,
        );
    }

    public function testRunEarlyExitsOnInvalidDataOrMissingEntity(): void
    {
        $this->streamService->expects($this->never())->method('getEntityFollowerIdList');
        $this->entityManager->expects($this->never())->method('getRDBRepository');
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->streamService->expects($this->never())->method('unfollowEntity');
        $this->streamService->expects($this->never())->method('unfollowEntityMass');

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
        $job->run(Data::create(['entityType' => '', 'entityId' => 'acc-1']));
        $job->run(Data::create(['entityType' => 'Account', 'entityId' => '']));
        $job->run(Data::create(['entityType' => 123, 'entityId' => 'acc-1']));
        $job->run(Data::create(['entityType' => 'Account', 'entityId' => false]));
        $job->run(Data::create(['entityType' => 'Account', 'entityId' => '0']));
    }

    public function testRunEarlyExitsWithoutQueryingUsersWhenNoValidFollowers(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-1');

        $this->entityManager
            ->method('hasRepository')
            ->with('Account')
            ->willReturn(true);

        $this->entityManager
            ->method('getEntityById')
            ->with('Account', 'acc-1')
            ->willReturn($entity);

        /** @var array<int, mixed> $invalidFollowerIds */
        $invalidFollowerIds = ['', null, 0, false, 1.5, [], new stdClass()];
        $invalidSubscriptions = array_map(
            fn (mixed $uid): StreamSubscription => $this->createSubscription($uid),
            $invalidFollowerIds,
        );

        $subBuilder = $this->createMock(RDBSelectBuilder::class);
        $subBuilder
            ->expects($this->exactly(2))
            ->method('where')
            ->with([
                'entityType' => 'Account',
                'entityId' => 'acc-1',
            ])
            ->willReturnSelf();
        $subBuilder
            ->expects($this->exactly(2))
            ->method('find')
            ->willReturnOnConsecutiveCalls(
                new EntityCollection([]),
                new EntityCollection($invalidSubscriptions),
            );

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo
            ->expects($this->exactly(2))
            ->method('select')
            ->with(['userId'])
            ->willReturn($subBuilder);

        $this->entityManager
            ->expects($this->exactly(2))
            ->method('getRDBRepository')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturn($subRepo);

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->streamService->expects($this->never())->method('unfollowEntity');
        $this->streamService->expects($this->never())->method('unfollowEntityMass');

        $job = $this->createJob();
        $job->run(Data::create(['entityType' => 'Account', 'entityId' => 'acc-1']));
        $job->run(Data::create(['entityType' => 'Account', 'entityId' => 'acc-1']));
    }

    public function testRunChunksUsersBy500RespectsInactivePortalAclAndUsesUnfollowEntityMass(): void
    {
        $entity = $this->createTargetEntity('Account', '0');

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

        // Must never execute N individual unfollowEntity() DELETEs!
        $this->streamService->expects($this->never())->method('unfollowEntity');

        // 1005 unique valid follower IDs mixed with invalid values & duplicates:
        // '0' (active regular, ACL denied -> unfollow)
        // '00123' (inactive regular -> unfollow, no ACL check)
        // '123' (inactive portal -> unfollow, no ACL check)
        // 'active-portal' (active portal, portal ACL allowed -> keep)
        // 'allowed-user' (active regular, ACL true -> keep)
        // 'not-impl-user' (active regular, AclNotImplemented -> unfollow)
        // 'u-7' .. 'u-1005' (active regular; odd -> ACL false -> unfollow; even -> ACL true -> keep)
        /** @var array<int, mixed> $rawFollowerIds */
        $rawFollowerIds = [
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
            'active-portal',
            'allowed-user',
            'not-impl-user',
            '0',
        ];

        for ($i = 7; $i <= 1005; $i++) {
            $rawFollowerIds[] = 'u-' . $i;
        }

        $rawFollowerIds[] = '00123';
        $rawFollowerIds[] = 'u-1005';

        $subscriptions = array_map(
            fn (mixed $uid): StreamSubscription => $this->createSubscription($uid),
            $rawFollowerIds,
        );

        $subBuilder = $this->createMock(RDBSelectBuilder::class);
        $subBuilder
            ->expects($this->once())
            ->method('where')
            ->with([
                'entityType' => 'Account',
                'entityId' => '0',
            ])
            ->willReturnSelf();
        $subBuilder
            ->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection($subscriptions));

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo
            ->expects($this->once())
            ->method('select')
            ->with(['userId'])
            ->willReturn($subBuilder);

        $this->entityManager
            ->expects($this->once())
            ->method('getRDBRepository')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturn($subRepo);

        /** @var array<int, list<mixed>> $userQueryChunks */
        $userQueryChunks = [];

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo
            ->expects($this->exactly(3))
            ->method('where')
            ->willReturnCallback(function (array $where) use (&$userQueryChunks): RDBSelectBuilder {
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
                            $uidStr = (string) $uid;
                            $users[] = match ($uidStr) {
                                '00123' => $this->createUser($uidStr, isActive: false, type: User::TYPE_REGULAR),
                                '123' => $this->createUser($uidStr, isActive: false, type: User::TYPE_PORTAL),
                                'active-portal' => $this->createUser($uidStr, isActive: true, type: User::TYPE_PORTAL),
                                default => $this->createUser($uidStr, isActive: true, type: User::TYPE_REGULAR),
                            };
                        }

                        return new EntityCollection($users);
                    });

                return $builder;
            });

        $this->entityManager
            ->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);

        $this->aclManager
            ->method('checkEntityStream')
            ->willReturnCallback(function (User $user, Entity $e) use ($entity): bool {
                $this->assertSame($entity, $e);
                $id = $user->getId();

                // Inactive users and portal users must never hit regular AclManager!
                $this->assertNotSame('00123', $id);
                $this->assertNotSame('123', $id);
                $this->assertNotSame('active-portal', $id);

                if ($id === '0') {
                    return false;
                }

                if ($id === 'allowed-user') {
                    return true;
                }

                if ($id === 'not-impl-user') {
                    throw new AclNotImplemented();
                }

                if (str_starts_with($id, 'u-')) {
                    $num = (int) substr($id, 2);

                    return $num % 2 === 0;
                }

                return true;
            });

        $this->aclManager
            ->method('checkEntityRead')
            ->willReturnCallback(function (User $user, Entity $e) use ($entity): bool {
                $this->assertSame($entity, $e);

                return true;
            });

        $portalAclManager = $this->createMock(AclManager::class);
        $portalAclManager
            ->expects($this->once())
            ->method('checkEntityStream')
            ->willReturn(true);
        $portalAclManager
            ->expects($this->once())
            ->method('checkEntityRead')
            ->willReturn(true);

        $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclManagerProvider
            ->method('get')
            ->willReturnCallback(
                fn (User $u): AclManager => $u->isPortal() ? $portalAclManager : $this->aclManager
            );

        /** @var list<string> $unfollowedIds */
        $unfollowedIds = [];
        $this->streamService
            ->expects($this->once())
            ->method('unfollowEntityMass')
            ->willReturnCallback(function (Entity $e, array $userIds) use ($entity, &$unfollowedIds): bool {
                $this->assertSame($entity, $e);
                $unfollowedIds = $userIds;

                return true;
            });

        $this->createJob($userAclManagerProvider)->run(Data::create([
            'entityType' => 'Account',
            'entityId' => '0',
        ]));

        // 1005 unique valid follower IDs -> chunks [500, 500, 5].
        $this->assertCount(3, $userQueryChunks);
        $this->assertCount(500, $userQueryChunks[0]);
        $this->assertCount(500, $userQueryChunks[1]);
        $this->assertCount(5, $userQueryChunks[2]);
        $this->assertSame('0', $userQueryChunks[0][0]);
        $this->assertSame('00123', $userQueryChunks[0][1]);
        $this->assertSame('123', $userQueryChunks[0][2]);

        // Unfollowed: '0', '00123', '123', 'not-impl-user', plus odd u-7..u-1005 (500 odd numbers) => 504 total.
        $this->assertCount(504, $unfollowedIds);
        $this->assertSame('0', $unfollowedIds[0]);
        $this->assertSame('00123', $unfollowedIds[1]);
        $this->assertSame('123', $unfollowedIds[2]);
        $this->assertSame('not-impl-user', $unfollowedIds[3]);
        $this->assertSame('u-7', $unfollowedIds[4]);
        $this->assertSame('u-1005', $unfollowedIds[503]);
        $this->assertNotContains('active-portal', $unfollowedIds);
        $this->assertNotContains('allowed-user', $unfollowedIds);
        $this->assertNotContains('u-8', $unfollowedIds);
    }

    public function testRunSkipsUnfollowEntityMassWhenAllFollowersHaveAccess(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-1');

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

        $subBuilder = $this->createMock(RDBSelectBuilder::class);
        $subBuilder
            ->expects($this->once())
            ->method('where')
            ->with([
                'entityType' => 'Account',
                'entityId' => 'acc-1',
            ])
            ->willReturnSelf();
        $subBuilder
            ->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([
                $this->createSubscription('u-1'),
                $this->createSubscription('u-portal'),
            ]));

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo
            ->expects($this->once())
            ->method('select')
            ->with(['userId'])
            ->willReturn($subBuilder);

        $this->entityManager
            ->expects($this->once())
            ->method('getRDBRepository')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturn($subRepo);

        $builder = $this->createMock(RDBSelectBuilder::class);
        $builder->expects($this->once())->method('find')->willReturn(new EntityCollection([
            $this->createUser('u-1', isActive: true, type: User::TYPE_REGULAR),
            $this->createUser('u-portal', isActive: true, type: User::TYPE_PORTAL),
        ]));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())->method('where')->with([Attribute::ID => ['u-1', 'u-portal']])->willReturn($builder);

        $this->entityManager
            ->expects($this->once())
            ->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);

        $this->aclManager
            ->expects($this->once())
            ->method('checkEntityStream')
            ->willReturn(true);
        $this->aclManager
            ->expects($this->once())
            ->method('checkEntityRead')
            ->willReturn(true);

        $portalAclManager = $this->createMock(AclManager::class);
        $portalAclManager
            ->expects($this->once())
            ->method('checkEntityStream')
            ->willReturn(true);
        $portalAclManager
            ->expects($this->once())
            ->method('checkEntityRead')
            ->willReturn(true);

        $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclManagerProvider
            ->method('get')
            ->willReturnCallback(
                fn (User $u): AclManager => $u->isPortal() ? $portalAclManager : $this->aclManager
            );

        $this->streamService->expects($this->never())->method('unfollowEntity');
        $this->streamService->expects($this->never())->method('unfollowEntityMass');

        $this->createJob($userAclManagerProvider)->run(Data::create([
            'entityType' => 'Account',
            'entityId' => 'acc-1',
        ]));
    }

    public function testMariaDbCiDoesNotUnfollowActiveAuthorizedFollowerWhilePgCsUnfollowsMissingVariant(): void
    {
        // Case A: MariaDB CI — subscription stores 'USER1' & 'user2 ', DB returns active authorized User('user1')
        // and inactive User('user2'). 'USER1' MUST NOT be unfollowed; 'user2 ' MUST be unfollowed!
        $entity = $this->createTargetEntity('Account', 'acc-ci');

        $this->entityManager->method('hasRepository')->with('Account')->willReturn(true);
        $this->entityManager->method('getEntityById')->with('Account', 'acc-ci')->willReturn($entity);

        $subBuilder = $this->createMock(RDBSelectBuilder::class);
        $subBuilder->method('where')->willReturnSelf();
        $subBuilder->method('find')->willReturn(new EntityCollection([
            $this->createSubscription('USER1'),
            $this->createSubscription('user2 '),
            $this->createSubscription('u-missing-pg'),
        ]));

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->method('select')->willReturn($subBuilder);

        $userActive = $this->createUser('user1', isActive: true, type: User::TYPE_REGULAR);
        $userInactive = $this->createUser('user2', isActive: false, type: User::TYPE_REGULAR);

        $userBuilder = $this->createMock(RDBSelectBuilder::class);
        $userBuilder->method('find')->willReturn(new EntityCollection([
            $userActive,
            $userInactive,
        ]));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->willReturn($userBuilder);
        $userRepo->method('getById')->willReturnCallback(
            static fn (string $id): ?User => match ($id) {
                'USER1' => $userActive,
                'user2 ' => $userInactive,
                default => null,
            }
        );

        $this->entityManager->method('getRDBRepository')->with(StreamSubscription::ENTITY_TYPE)->willReturn($subRepo);
        $this->entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $this->aclManager->method('checkEntityStream')->willReturn(true);
        $this->aclManager->method('checkEntityRead')->willReturn(true);

        /** @var list<string> $unfollowed */
        $unfollowed = [];
        $this->streamService
            ->expects($this->once())
            ->method('unfollowEntityMass')
            ->willReturnCallback(static function (Entity $e, array $ids) use (&$unfollowed): bool {
                $unfollowed = $ids;

                return true;
            });

        $this->createJob()->run(Data::create([
            'entityType' => 'Account',
            'entityId' => 'acc-ci',
        ]));

        $this->assertNotContains('USER1', $unfollowed, 'Active authorized follower USER1 must NOT be unfollowed under MariaDB CI');
        $this->assertNotContains('user1', $unfollowed);
        $this->assertContains('user2 ', $unfollowed);
        $this->assertContains('u-missing-pg', $unfollowed);
    }

    public function testPgCsUnfollowsMissingCaseVariantWithoutCrossMatchingActiveLowercaseUser(): void
    {
        $entity = $this->createTargetEntity('Account', 'acc-pg');

        $this->entityManager->method('hasRepository')->with('Account')->willReturn(true);
        $this->entityManager->method('getEntityById')->with('Account', 'acc-pg')->willReturn($entity);

        $subBuilder = $this->createMock(RDBSelectBuilder::class);
        $subBuilder->method('where')->willReturnSelf();
        $subBuilder->method('find')->willReturn(new EntityCollection([
            $this->createSubscription('user1'),
            $this->createSubscription('USER1'),
        ]));

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->method('select')->willReturn($subBuilder);

        $userActive = $this->createUser('user1', isActive: true, type: User::TYPE_REGULAR);

        $userBuilder = $this->createMock(RDBSelectBuilder::class);
        $userBuilder->method('find')->willReturn(new EntityCollection([$userActive]));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->willReturn($userBuilder);
        // Under PG CS, getById('USER1') returns null.
        $userRepo->method('getById')->willReturnCallback(
            static fn (string $id): ?User => $id === 'user1' ? $userActive : null
        );

        $this->entityManager->method('getRDBRepository')->with(StreamSubscription::ENTITY_TYPE)->willReturn($subRepo);
        $this->entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $this->aclManager->method('checkEntityStream')->willReturn(true);
        $this->aclManager->method('checkEntityRead')->willReturn(true);

        /** @var list<string> $unfollowed */
        $unfollowed = [];
        $this->streamService
            ->expects($this->once())
            ->method('unfollowEntityMass')
            ->willReturnCallback(static function (Entity $e, array $ids) use (&$unfollowed): bool {
                $unfollowed = $ids;

                return true;
            });

        $this->createJob()->run(Data::create([
            'entityType' => 'Account',
            'entityId' => 'acc-pg',
        ]));

        $this->assertSame(['USER1'], $unfollowed);
    }

    private function createSubscription(mixed $userId): StreamSubscription
    {
        $sub = $this->createMock(StreamSubscription::class);
        $sub->method('get')
            ->with('userId')
            ->willReturn($userId);

        return $sub;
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

    private function createUser(string $id, bool $isActive, string $type): User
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
}
