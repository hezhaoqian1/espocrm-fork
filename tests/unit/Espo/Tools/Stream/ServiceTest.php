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
 ************************************************************************/

namespace tests\unit\Espo\Tools\Stream;

use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentHelper;
use Espo\Core\AclManager;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\StreamSubscription;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Mapper\RDBMapper;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Object\MetadataProvider as ObjectMetadataProvider;
use Espo\Tools\Stream\Service;
use PHPUnit\Framework\TestCase;

class ServiceTest extends TestCase
{
    public function testFollowEntityMassUsesUserAclManagerAndLocksEntityInsideTransaction(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('Case');
        $entity->method('getId')->willReturn('case-1');
        $entity->method('hasId')->willReturn(true);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('portal-u1');

        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('reg-u2');

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->never())->method('select');
        $userRepo->expects($this->once())->method('where')->with([
            'id' => ['portal-u1', 'reg-u2'],
            User::ATTR_IS_ACTIVE => true,
        ])->willReturnCallback(
            function () use ($portalUser, $regularUser): RDBSelectBuilder {
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->expects($this->once())->method('find')->willReturn(
                    new EntityCollection([$portalUser, $regularUser], User::ENTITY_TYPE)
                );

                return $sb;
            }
        );

        $events = [];

        $caseLockSelect = $this->createMock(RDBSelectBuilder::class);
        $caseLockSelect->method('where')->willReturnSelf();
        $caseLockSelect->expects($this->once())->method('forUpdate')->willReturnCallback(
            function () use ($caseLockSelect, &$events): RDBSelectBuilder {
                $events[] = 'lock';

                return $caseLockSelect;
            }
        );
        $caseLockSelect->method('findOne')->willReturn($entity);

        $caseRepo = $this->createMock(RDBRepository::class);
        $caseRepo->method('select')->willReturn($caseLockSelect);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())->method('execute')->willReturnCallback(
            function () use (&$events): \PDOStatement {
                $events[] = 'delete';

                return $this->createMock(\PDOStatement::class);
            }
        );

        $insertedUserIds = [];
        $mapper = $this->createMock(RDBMapper::class);
        $mapper->expects($this->once())->method('massInsert')->willReturnCallback(
            function (EntityCollection $collection) use (&$events, &$insertedUserIds): void {
                $events[] = 'massInsert';
                foreach ($collection as $item) {
                    $insertedUserIds[] = $item->get('userId');
                }
            }
        );

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(
            function (callable $fn) use (&$events): void {
                $events[] = 'txStart';
                $fn();
                $events[] = 'txEnd';
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $entityManager->method('getRDBRepository')->with('Case')->willReturn($caseRepo);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getMapper')->willReturn($mapper);
        $entityManager->method('getTransactionManager')->willReturn($txManager);
        $entityManager->method('getNewEntity')->with(StreamSubscription::ENTITY_TYPE)->willReturnCallback(
            fn (): \Espo\ORM\BaseEntity => new \Espo\ORM\BaseEntity(
                StreamSubscription::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'userId' => ['type' => Entity::FOREIGN_ID],
                        'entityId' => ['type' => Entity::FOREIGN_ID],
                        'entityType' => ['type' => Entity::VARCHAR],
                    ],
                    'relations' => [],
                ],
                $entityManager,
            )
        );

        // Global regular AclManager MUST NOT be called directly in followEntityMass;
        // UserAclManagerProvider must resolve the proper AclManager per user.
        $globalAclManager = $this->createMock(AclManager::class);
        $globalAclManager->expects($this->never())->method('checkEntityStream');

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->expects($this->once())
            ->method('checkEntityStream')
            ->with($portalUser, $entity)
            ->willReturn(false);

        $regularAclManager = $this->createMock(AclManager::class);
        $regularAclManager->expects($this->once())
            ->method('checkEntityStream')
            ->with($regularUser, $entity)
            ->willReturn(true);
        $regularAclManager->expects($this->once())
            ->method('checkEntityRead')
            ->with($regularUser, $entity)
            ->willReturn(true);

        $aclProvider = $this->createMock(UserAclManagerProvider::class);
        $aclProvider->method('get')->willReturnCallback(
            fn (User $u): AclManager => $u === $portalUser ? $portalAclManager : $regularAclManager
        );

        $service = $this->createService($entityManager, $globalAclManager, $aclProvider);

        $service->followEntityMass($entity, ['portal-u1', 'reg-u2']);

        $this->assertSame(['reg-u2'], $insertedUserIds);
        $this->assertSame(['txStart', 'lock', 'delete', 'massInsert', 'txEnd'], $events);
    }

    public function testFollowEntityAcquiresRowLockAndReChecksInsideTransaction(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('Account');
        $entity->method('getId')->willReturn('acc-1');
        $entity->method('hasId')->willReturn(true);

        $events = [];

        // Fast-path check returns false (not yet followed); re-check inside tx returns true (concurrent follower won).
        $checkCount = 0;
        $subSelect = $this->createMock(RDBSelectBuilder::class);
        $subSelect->method('where')->willReturnSelf();
        $subSelect->method('findOne')->willReturnCallback(
            function () use (&$checkCount, &$events): ?Entity {
                $checkCount++;
                $events[] = 'check#' . $checkCount;

                return $checkCount === 1 ? null : $this->createMock(Entity::class);
            }
        );

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->method('select')->willReturn($subSelect);

        $accLockSelect = $this->createMock(RDBSelectBuilder::class);
        $accLockSelect->method('where')->willReturnSelf();
        $accLockSelect->expects($this->once())->method('forUpdate')->willReturnCallback(
            function () use ($accLockSelect, &$events): RDBSelectBuilder {
                $events[] = 'lock';

                return $accLockSelect;
            }
        );
        $accLockSelect->method('findOne')->willReturn($entity);

        $accRepo = $this->createMock(RDBRepository::class);
        $accRepo->method('select')->willReturn($accLockSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(
            function (callable $fn) use (&$events): mixed {
                $events[] = 'txStart';
                $res = $fn();
                $events[] = 'txEnd';

                return $res;
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->willReturnMap([
            [StreamSubscription::ENTITY_TYPE, $subRepo],
            ['Account', $accRepo],
        ]);
        $entityManager->method('getTransactionManager')->willReturn($txManager);
        // Because the re-check inside the locked transaction saw the concurrent row,
        // createEntity MUST NOT be called (no duplicate StreamSubscription).
        $entityManager->expects($this->never())->method('createEntity');

        $service = $this->createService(
            $entityManager,
            $this->createMock(AclManager::class),
            $this->createMock(UserAclManagerProvider::class),
        );

        $result = $service->followEntity($entity, 'u-1', skipAclCheck: true);

        $this->assertTrue($result);
        $this->assertSame(['check#1', 'txStart', 'lock', 'check#2', 'txEnd'], $events);
    }

    public function testFollowEntityReturnsFalseAndSkipsInsertWhenLockedEntityWasDeleted(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('Account');
        $entity->method('getId')->willReturn('acc-deleted');
        $entity->method('hasId')->willReturn(true);

        $subSelect = $this->createMock(RDBSelectBuilder::class);
        $subSelect->method('where')->willReturnSelf();
        $subSelect->method('findOne')->willReturn(null);

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->method('select')->willReturn($subSelect);

        $accLockSelect = $this->createMock(RDBSelectBuilder::class);
        $accLockSelect->method('where')->willReturnSelf();
        $accLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $accLockSelect->method('findOne')->willReturn(null);

        $accRepo = $this->createMock(RDBRepository::class);
        $accRepo->method('select')->willReturn($accLockSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(
            fn (callable $fn): mixed => $fn()
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->willReturnMap([
            [StreamSubscription::ENTITY_TYPE, $subRepo],
            ['Account', $accRepo],
        ]);
        $entityManager->method('getTransactionManager')->willReturn($txManager);
        $entityManager->expects($this->never())->method('createEntity');

        $service = $this->createService(
            $entityManager,
            $this->createMock(AclManager::class),
            $this->createMock(UserAclManagerProvider::class),
        );

        $this->assertFalse($service->followEntity($entity, 'u-1', skipAclCheck: true));
    }

    public function testFollowEntityMassSkipsDeleteAndInsertWhenLockedEntityWasDeleted(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('Case');
        $entity->method('getId')->willReturn('case-deleted');
        $entity->method('hasId')->willReturn(true);

        $caseLockSelect = $this->createMock(RDBSelectBuilder::class);
        $caseLockSelect->method('where')->willReturnSelf();
        $caseLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $caseLockSelect->method('findOne')->willReturn(null);

        $caseRepo = $this->createMock(RDBRepository::class);
        $caseRepo->method('select')->willReturn($caseLockSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(
            fn (callable $fn): mixed => $fn()
        );

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->never())->method('execute');

        $mapper = $this->createMock(RDBMapper::class);
        $mapper->expects($this->never())->method('massInsert');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->with('Case')->willReturn($caseRepo);
        $entityManager->method('getTransactionManager')->willReturn($txManager);
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getMapper')->willReturn($mapper);
        $entityManager->method('getNewEntity')->willReturnCallback(
            fn (): \Espo\ORM\BaseEntity => new \Espo\ORM\BaseEntity(
                StreamSubscription::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'userId' => ['type' => Entity::FOREIGN_ID],
                        'entityId' => ['type' => Entity::FOREIGN_ID],
                        'entityType' => ['type' => Entity::VARCHAR],
                    ],
                    'relations' => [],
                ],
                $entityManager,
            )
        );

        $service = $this->createService(
            $entityManager,
            $this->createMock(AclManager::class),
            $this->createMock(UserAclManagerProvider::class),
        );

        $service->followEntityMass($entity, ['u-1'], skipAclCheck: true);
    }

    public function testFollowEntityValidatesActiveUserCatchesNotImplementedAndInsertsInsideLockedTx(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('Account');
        $entity->method('getId')->willReturn('acc-1');
        $entity->method('hasId')->willReturn(true);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $userSelect = $this->createMock(RDBSelectBuilder::class);
        $userSelect->method('findOne')->willReturn($user);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->exactly(2))
            ->method('where')
            ->with([
                'id' => 'u-1',
                User::ATTR_IS_ACTIVE => true,
            ])
            ->willReturn($userSelect);

        $subSelect = $this->createMock(RDBSelectBuilder::class);
        $subSelect->method('where')->willReturnSelf();
        $subSelect->method('findOne')->willReturn(null);

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->method('select')->willReturn($subSelect);

        $accLockSelect = $this->createMock(RDBSelectBuilder::class);
        $accLockSelect->method('where')->willReturnSelf();
        $accLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $accLockSelect->method('findOne')->willReturn($entity);

        $accRepo = $this->createMock(RDBRepository::class);
        $accRepo->method('select')->willReturn($accLockSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(
            fn (callable $fn): mixed => $fn()
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $entityManager->method('getRDBRepository')->willReturnMap([
            [StreamSubscription::ENTITY_TYPE, $subRepo],
            ['Account', $accRepo],
        ]);
        $entityManager->method('getTransactionManager')->willReturn($txManager);
        $entityManager->expects($this->once())
            ->method('createEntity')
            ->with(StreamSubscription::ENTITY_TYPE, [
                'entityId' => 'acc-1',
                'entityType' => 'Account',
                'userId' => 'u-1',
            ]);

        $userAclManager = $this->createMock(AclManager::class);
        $aclCall = 0;
        $userAclManager->method('check')->willReturnCallback(
            function () use (&$aclCall): bool {
                $aclCall++;
                if ($aclCall === 1) {
                    throw new \Espo\Core\Acl\Exceptions\NotImplemented('No stream checker');
                }

                return true;
            }
        );

        $aclProvider = $this->createMock(UserAclManagerProvider::class);
        $aclProvider->method('get')->with($user)->willReturn($userAclManager);

        $service = $this->createService(
            $entityManager,
            $this->createMock(AclManager::class),
            $aclProvider,
        );

        // First call: NotImplemented is caught and returns false without touching DB.
        $this->assertFalse($service->followEntity($entity, 'u-1'));
        // Second call: ACL passes, locks entity inside tx, inserts StreamSubscription and returns true.
        $this->assertTrue($service->followEntity($entity, 'u-1'));
    }

    public function testFollowEntityForSelfReusesCurrentUserPreservingOAuthScopes(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('Account');
        $entity->method('getId')->willReturn('acc-1');
        $entity->method('hasId')->willReturn(true);

        $currentUser = $this->createMock(User::class);
        $currentUser->method('hasId')->willReturn(true);
        $currentUser->method('getId')->willReturn('current-u');
        $currentUser->method('isActive')->willReturn(true);

        // Must NOT re-fetch User from DB (which would drop in-memory OAuth2 scopes on $this->user).
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->never())->method('where');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $userAclManager = $this->createMock(AclManager::class);
        $userAclManager->expects($this->once())
            ->method('check')
            ->with($this->identicalTo($currentUser), $entity, \Espo\Core\Acl\Table::ACTION_STREAM)
            ->willReturn(false);

        $aclProvider = $this->createMock(UserAclManagerProvider::class);
        $aclProvider->method('get')->with($this->identicalTo($currentUser))->willReturn($userAclManager);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(true);

        $systemUser = $this->createMock(SystemUser::class);
        $systemUser->method('getId')->willReturn('system');

        $service = new Service(
            $entityManager,
            $this->createMock(Config::class),
            $currentUser,
            $metadata,
            $this->createMock(AclManager::class),
            $this->createMock(FieldUtil::class),
            $this->createMock(SelectBuilderFactory::class),
            $aclProvider,
            $this->createMock(RecordServiceContainer::class),
            $systemUser,
            $this->createMock(AssignmentHelper::class),
            $this->createMock(ObjectMetadataProvider::class),
        );

        $this->assertFalse($service->followEntity($entity, 'current-u'));
    }

    public function testFollowEntityDoesNotCrashWhenCurrentUserHasNoId(): void
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn('Account');
        $entity->method('getId')->willReturn('acc-1');
        $entity->method('hasId')->willReturn(true);

        // Simulates CLI/unauthenticated/stub User entity whose getId() throws RuntimeException when hasId() is false.
        $idlessUser = $this->createMock(User::class);
        $idlessUser->method('hasId')->willReturn(false);
        $idlessUser->method('getId')->willThrowException(new \RuntimeException('Entity has no ID.'));

        $targetUser = $this->createMock(User::class);
        $targetUser->method('getId')->willReturn('u-target');

        $userSelect = $this->createMock(RDBSelectBuilder::class);
        $userSelect->expects($this->once())->method('findOne')->willReturn($targetUser);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())
            ->method('where')
            ->with([
                \Espo\ORM\Name\Attribute::ID => 'u-target',
                User::ATTR_IS_ACTIVE => true,
            ])
            ->willReturn($userSelect);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $userAclManager = $this->createMock(AclManager::class);
        $userAclManager->expects($this->once())
            ->method('check')
            ->with($targetUser, $entity, \Espo\Core\Acl\Table::ACTION_STREAM)
            ->willReturn(false);

        $aclProvider = $this->createMock(UserAclManagerProvider::class);
        $aclProvider->method('get')->with($targetUser)->willReturn($userAclManager);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(true);

        $systemUser = $this->createMock(SystemUser::class);
        $systemUser->method('getId')->willReturn('system');

        $service = new Service(
            $entityManager,
            $this->createMock(Config::class),
            $idlessUser,
            $metadata,
            $this->createMock(AclManager::class),
            $this->createMock(FieldUtil::class),
            $this->createMock(SelectBuilderFactory::class),
            $aclProvider,
            $this->createMock(RecordServiceContainer::class),
            $systemUser,
            $this->createMock(AssignmentHelper::class),
            $this->createMock(ObjectMetadataProvider::class),
        );

        $this->assertFalse($service->followEntity($entity, 'u-target'));
    }

    private function createService(
        EntityManager $entityManager,
        AclManager $aclManager,
        UserAclManagerProvider $aclProvider,
    ): Service {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(true);

        $systemUser = $this->createMock(SystemUser::class);
        $systemUser->method('getId')->willReturn('system');

        $currentUser = $this->createMock(User::class);
        $currentUser->method('hasId')->willReturn(true);
        $currentUser->method('getId')->willReturn('current-u');

        return new Service(
            $entityManager,
            $this->createMock(Config::class),
            $currentUser,
            $metadata,
            $aclManager,
            $this->createMock(FieldUtil::class),
            $this->createMock(SelectBuilderFactory::class),
            $aclProvider,
            $this->createMock(RecordServiceContainer::class),
            $systemUser,
            $this->createMock(AssignmentHelper::class),
            $this->createMock(ObjectMetadataProvider::class),
        );
    }
}
