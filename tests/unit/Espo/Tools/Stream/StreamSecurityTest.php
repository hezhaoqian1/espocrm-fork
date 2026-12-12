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

namespace tests\unit\Espo\Tools\Stream;

use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentHelper;
use Espo\Core\AclManager;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Portal\AclManagerContainer as PortalAclManagerContainer;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\Note;
use Espo\Entities\StreamSubscription;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Mapper\Mapper;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Notification\Service as NotificationService;
use Espo\Tools\Object\MetadataProvider as ObjectMetadataProvider;
use Espo\Tools\Stream\Jobs\AutoFollow;
use Espo\Tools\Stream\Service;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class StreamSecurityTest extends TestCase
{
    public function testAutoFollowChecksAclSkipsAlreadyFollowedAndNotifiesOnlyNewlyFollowedUsers(): void
    {
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-n1');
        $note = $this->createMock(Note::class);

        $uExisting = $this->createUserMock('u-existing');
        $uNew1 = $this->createUserMock('u-new-1');
        $uNew2 = $this->createUserMock('u-new-2');

        $userBuilder = $this->createMock(RDBSelectBuilder::class);
        $userBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$uNew1, $uNew2], User::ENTITY_TYPE));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->willReturnMap([
            ['u-existing', $uExisting],
            ['u-new-1', $uNew1],
            ['u-new-2', $uNew2],
        ]);
        $userRepo->expects($this->once())
            ->method('where')
            ->with([
                Attribute::ID => ['u-new-1', 'u-new-2'],
                User::ATTR_IS_ACTIVE => true,
            ])
            ->willReturn($userBuilder);

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->method('select')->willReturnCallback(function () use ($uExisting): RDBSelectBuilder {
            $capturedUserId = null;
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('where')->willReturnCallback(static function (array $w) use (&$capturedUserId, $sb): RDBSelectBuilder {
                $capturedUserId = $w['userId'] ?? null;

                return $sb;
            });
            $sb->method('findOne')->willReturnCallback(function () use (&$capturedUserId): ?Entity {
                return $capturedUserId === 'u-existing' ? $this->createSubscriptionStub() : null;
            });

            return $sb;
        });

        $noteBuilder = $this->createMock(RDBSelectBuilder::class);
        $noteBuilder->method('order')->with('number')->willReturnSelf();
        $noteBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$note], Note::ENTITY_TYPE));

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->expects($this->once())
            ->method('where')
            ->with([
                'parentType' => CaseObj::ENTITY_TYPE,
                'parentId' => 'case-n1',
            ])
            ->willReturn($noteBuilder);

        $caseLockSelect = $this->createMock(RDBSelectBuilder::class);
        $caseLockSelect->method('where')->willReturnSelf();
        $caseLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $caseLockSelect->method('findOne')->willReturn($case);
        $caseRepo = $this->createMock(RDBRepository::class);
        $caseRepo->method('select')->willReturn($caseLockSelect);

        // Transactional DELETE + massInsert for the newly followed users under FOR UPDATE entity lock.
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query): PDOStatement {
                $this->assertInstanceOf(\Espo\ORM\Query\Delete::class, $query);
                $raw = $query->getRaw();
                $this->assertSame(StreamSubscription::ENTITY_TYPE, $raw['from'] ?? null);
                $this->assertSame(['u-new-1', 'u-new-2'], $raw['whereClause']['userId'] ?? null);

                return $this->createMock(PDOStatement::class);
            });

        $insertedUserIds = [];
        $mapper = $this->createMock(Mapper::class);
        $mapper->expects($this->once())
            ->method('massInsert')
            ->willReturnCallback(function (EntityCollection $collection) use (&$insertedUserIds): void {
                foreach ($collection as $sub) {
                    $insertedUserIds[] = $sub->get('userId');
                }
            });

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(fn (callable $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $em->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-n1')->willReturn($case);
        $em->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $em->method('getRDBRepository')
            ->willReturnMap([
                [StreamSubscription::ENTITY_TYPE, $subRepo],
                [CaseObj::ENTITY_TYPE, $caseRepo],
            ]);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getMapper')->willReturn($mapper);
        $em->method('getNewEntity')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturnCallback(fn (): Entity => $this->createSubscriptionStub());

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityStream')->willReturn(true);
        $aclManager->method('checkEntityRead')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->willReturn($aclManager);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Case.stream')->willReturn(true);

        $streamService = $this->createStreamService(
            entityManager: $em,
            metadata: $metadata,
            userAclManagerProvider: $provider,
        );

        $notifiedUserIds = null;
        $notificationService = $this->createMock(NotificationService::class);
        $notificationService->expects($this->once())
            ->method('notifyAboutNote')
            ->willReturnCallback(function (array $userIds, Note $n) use ($note, &$notifiedUserIds): void {
                $this->assertSame($note, $n);
                $notifiedUserIds = $userIds;
            });

        $job = new AutoFollow($streamService, $notificationService, $aclManager, $em, $provider);
        $job->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => 'case-n1',
            'userIdList' => ['u-existing', 'u-new-1', 'u-new-2'],
        ]));

        $this->assertSame(['u-new-1', 'u-new-2'], $insertedUserIds);
        $this->assertSame(['u-new-1', 'u-new-2'], $notifiedUserIds);
    }

    public function testAutoFollowSkipsNoteQueryAndNotificationsWhenAllAuthorizedUsersAreAlreadyFollowed(): void
    {
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-all-followed');
        $u1 = $this->createUserMock('u-1');
        $u2 = $this->createUserMock('u-2');

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->willReturnMap([
            ['u-1', $u1],
            ['u-2', $u2],
        ]);

        $subSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $subSelectBuilder->method('where')->willReturnSelf();
        $subSelectBuilder->method('findOne')->willReturnCallback(fn (): Entity => $this->createSubscriptionStub());
        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->method('select')->willReturn($subSelectBuilder);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->expects($this->never())->method('where');

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->never())->method('execute');

        $mapper = $this->createMock(Mapper::class);
        $mapper->expects($this->never())->method('massInsert');

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $em->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-all-followed')->willReturn($case);
        $em->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $em->method('getRDBRepository')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturn($subRepo);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getMapper')->willReturn($mapper);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityStream')->willReturn(true);
        $aclManager->method('checkEntityRead')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->willReturn($aclManager);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Case.stream')->willReturn(true);

        $streamService = $this->createStreamService(
            entityManager: $em,
            metadata: $metadata,
            userAclManagerProvider: $provider,
        );

        $notificationService = $this->createMock(NotificationService::class);
        $notificationService->expects($this->never())->method('notifyAboutNote');

        $job = new AutoFollow($streamService, $notificationService, $aclManager, $em, $provider);
        $job->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => 'case-all-followed',
            'userIdList' => ['u-1', 'u-2'],
        ]));
    }

    public function testFollowEntityMassRunsInsideTransactionManagerWithEntityForUpdateLockAndPropagatesErrors(): void
    {
        $entity = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-race');
        $timeline = [];

        $accLockSelect = $this->createMock(RDBSelectBuilder::class);
        $accLockSelect->method('where')->willReturnSelf();
        $accLockSelect->expects($this->once())
            ->method('forUpdate')
            ->willReturnCallback(function () use ($accLockSelect, &$timeline): RDBSelectBuilder {
                $timeline[] = 'entity-for-update';

                return $accLockSelect;
            });
        $accLockSelect->method('findOne')->willReturn($entity);
        $accRepo = $this->createMock(RDBRepository::class);
        $accRepo->method('select')->willReturn($accLockSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(function (callable $fn) use (&$timeline): mixed {
                $timeline[] = 'tx-run-start';
                $res = $fn();
                $timeline[] = 'tx-run-end';

                return $res;
            });

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$timeline): PDOStatement {
                $this->assertInstanceOf(\Espo\ORM\Query\Delete::class, $query);
                $timeline[] = 'sub-delete';

                return $this->createMock(PDOStatement::class);
            });

        $mapper = $this->createMock(Mapper::class);
        $mapper->expects($this->once())
            ->method('massInsert')
            ->willReturnCallback(function () use (&$timeline): void {
                $timeline[] = 'sub-mass-insert';
            });

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepository')->with(Account::ENTITY_TYPE)->willReturn($accRepo);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getMapper')->willReturn($mapper);
        $em->method('getNewEntity')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturnCallback(fn (): Entity => $this->createSubscriptionStub());

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Account.stream')->willReturn(true);

        $service = $this->createStreamService(entityManager: $em, metadata: $metadata);
        $service->followEntityMass($entity, ['u-race'], true);

        $this->assertSame([
            'tx-run-start',
            'entity-for-update',
            'sub-delete',
            'sub-mass-insert',
            'tx-run-end',
        ], $timeline);

        // Non-deadlock DB write error inside TransactionManager::run() propagates cleanly.
        $accLockSelectErr = $this->createMock(RDBSelectBuilder::class);
        $accLockSelectErr->method('where')->willReturnSelf();
        $accLockSelectErr->method('forUpdate')->willReturnSelf();
        $accLockSelectErr->method('findOne')->willReturn($entity);
        $accRepoErr = $this->createMock(RDBRepository::class);
        $accRepoErr->method('select')->willReturn($accLockSelectErr);

        $txManagerErr = $this->createMock(TransactionManager::class);
        $txManagerErr->expects($this->once())->method('run')->willReturnCallback(fn (callable $fn): mixed => $fn());

        $qeErr = $this->createMock(QueryExecutor::class);
        $qeErr->expects($this->once())->method('execute')->willReturn($this->createMock(PDOStatement::class));

        $mapperErr = $this->createMock(Mapper::class);
        $mapperErr->expects($this->once())
            ->method('massInsert')
            ->willThrowException(new RuntimeException('DB write failed'));

        $emErr = $this->createMock(EntityManager::class);
        $emErr->method('getRDBRepository')->with(Account::ENTITY_TYPE)->willReturn($accRepoErr);
        $emErr->method('getTransactionManager')->willReturn($txManagerErr);
        $emErr->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $emErr->method('getQueryExecutor')->willReturn($qeErr);
        $emErr->method('getMapper')->willReturn($mapperErr);
        $emErr->method('getNewEntity')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturnCallback(fn (): Entity => $this->createSubscriptionStub());

        $serviceErr = $this->createStreamService(entityManager: $emErr, metadata: $metadata);

        $threw = false;

        try {
            $serviceErr->followEntityMass($entity, ['u-1'], true);
        } catch (RuntimeException $e) {
            $threw = $e->getMessage() === 'DB write failed';
        }

        $this->assertTrue($threw, 'Expected DB write RuntimeException to propagate from TransactionManager::run().');
    }

    public function testFollowerReadQueriesUseSemiJoinSubqueryWithoutDistinctJoinConflict(): void
    {
        $entity = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-dup');

        $assertSubscriptionSubQuery = function (mixed $whereClause, string $context): void {
            $this->assertIsArray($whereClause, "{$context}: where clause must be an array.");
            $this->assertArrayHasKey('id=s', $whereClause, "{$context}: must filter via id=s StreamSubscription semi-join.");
            $subQuery = $whereClause['id=s'];
            $this->assertInstanceOf(Select::class, $subQuery);
            $raw = $subQuery->getRaw();
            $this->assertSame(StreamSubscription::ENTITY_TYPE, $raw['from'] ?? null);
            $this->assertSame(['userId'], $raw['select'] ?? null);
            $this->assertSame(
                ['entityId' => 'acc-dup', 'entityType' => Account::ENTITY_TYPE],
                $raw['whereClause'] ?? null
            );
        };

        // 1. findEntityFollowers must use id=s semi-join and NOT distinct()+JOIN.
        $ormSelectBuilder = OrmSelectBuilder::create()->from(User::ENTITY_TYPE);

        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->method('from')->with(User::ENTITY_TYPE)->willReturnSelf();
        $coreSelectBuilder->method('withSearchParams')->willReturnSelf();
        $coreSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $coreSelectBuilder->method('buildQueryBuilder')->willReturn($ormSelectBuilder);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($coreSelectBuilder);

        /** @var ?Select $capturedFindQuery */
        $capturedFindQuery = null;
        /** @var ?Select $capturedCountQuery */
        $capturedCountQuery = null;

        $findRdbBuilder = $this->createMock(RDBSelectBuilder::class);
        $findRdbBuilder->method('find')->willReturn(new EntityCollection([], User::ENTITY_TYPE));

        $countRdbBuilder = $this->createMock(RDBSelectBuilder::class);
        $countRdbBuilder->method('count')->willReturn(0);

        $userRepoByClass = $this->createMock(RDBRepository::class);
        $userRepoByClass->expects($this->once())
            ->method('clone')
            ->willReturnCallback(function (Select $q) use (&$capturedFindQuery, $findRdbBuilder): RDBSelectBuilder {
                $capturedFindQuery = $q;

                return $findRdbBuilder;
            });

        $userRepoForCount = $this->createMock(RDBRepository::class);
        $userRepoForCount->expects($this->once())
            ->method('clone')
            ->willReturnCallback(function (Select $q) use (&$capturedCountQuery, $countRdbBuilder): RDBSelectBuilder {
                $capturedCountQuery = $q;

                return $countRdbBuilder;
            });

        $recordService = $this->createMock(RecordService::class);
        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->with(User::ENTITY_TYPE)->willReturn($recordService);

        $emFind = $this->createMock(EntityManager::class);
        $emFind->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $emFind->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepoByClass);
        $emFind->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepoForCount);

        $serviceFind = $this->createStreamService(
            entityManager: $emFind,
            selectBuilderFactory: $selectBuilderFactory,
            recordServiceContainer: $recordServiceContainer,
        );

        $serviceFind->findEntityFollowers($entity, SearchParams::create());

        $this->assertNotNull($capturedFindQuery);
        $this->assertFalse($capturedFindQuery->isDistinct(), 'findEntityFollowers must NOT use DISTINCT with Order::createByPositionInList.');
        $this->assertEmpty($capturedFindQuery->getRaw()['joins'] ?? [], 'findEntityFollowers must NOT JOIN StreamSubscription.');
        $assertSubscriptionSubQuery($capturedFindQuery->getRaw()['whereClause'] ?? null, 'findEntityFollowers');
        $this->assertNotNull($capturedCountQuery);
        $this->assertFalse($capturedCountQuery->isDistinct());

        // 2. getEntityFollowers must use id=s semi-join without distinct() or join().
        $capturedGetWhere = null;
        $followersBuilder = $this->createMock(RDBSelectBuilder::class);
        $followersBuilder->expects($this->never())->method('distinct');
        $followersBuilder->expects($this->never())->method('join');
        $followersBuilder->method('limit')->willReturnSelf();
        $followersBuilder->expects($this->once())->method('where')->willReturnCallback(
            static function (mixed $w) use (&$capturedGetWhere, $followersBuilder): RDBSelectBuilder {
                $capturedGetWhere = $w;

                return $followersBuilder;
            }
        );
        $followersBuilder->method('order')->willReturnSelf();
        $followersBuilder->method('find')->willReturn(new EntityCollection([], User::ENTITY_TYPE));

        $userRepoGet = $this->createMock(RDBRepository::class);
        $userRepoGet->method('select')->with([Attribute::ID, 'name'])->willReturn($followersBuilder);

        $emGet = $this->createMock(EntityManager::class);
        $emGet->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $emGet->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepoGet);

        $serviceGet = $this->createStreamService(entityManager: $emGet);
        $serviceGet->getEntityFollowers($entity);

        $assertSubscriptionSubQuery($capturedGetWhere, 'getEntityFollowers');
        $this->assertTrue($capturedGetWhere['isActive'] ?? false);

        // 3. getEntityFollowerIdList must use id=s semi-join without distinct() or join().
        $capturedIdsWhere = null;
        $idListBuilder = $this->createMock(RDBSelectBuilder::class);
        $idListBuilder->expects($this->never())->method('distinct');
        $idListBuilder->expects($this->never())->method('join');
        $idListBuilder->expects($this->once())->method('where')->willReturnCallback(
            static function (mixed $w) use (&$capturedIdsWhere, $idListBuilder): RDBSelectBuilder {
                $capturedIdsWhere = $w;

                return $idListBuilder;
            }
        );
        $idListBuilder->method('find')->willReturn(new EntityCollection([], User::ENTITY_TYPE));

        $userRepoIds = $this->createMock(RDBRepository::class);
        $userRepoIds->method('select')->with([Attribute::ID])->willReturn($idListBuilder);

        $emIds = $this->createMock(EntityManager::class);
        $emIds->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $emIds->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepoIds);

        $serviceIds = $this->createStreamService(entityManager: $emIds);
        $serviceIds->getEntityFollowerIdList($entity);

        $assertSubscriptionSubQuery($capturedIdsWhere, 'getEntityFollowerIdList');
        $this->assertTrue($capturedIdsWhere['isActive'] ?? false);
    }

    private function createEntityMock(string $entityType, string $id): Entity
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn($entityType);
        $entity->method('getId')->willReturn($id);
        $entity->method('hasId')->willReturn(true);

        return $entity;
    }

    private function createUserMock(string $id): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('hasId')->willReturn(true);
        $user->method('isActive')->willReturn(true);
        $user->method('isPortal')->willReturn(false);
        $user->method('isSystem')->willReturn(false);

        return $user;
    }

    private function createSubscriptionStub(): StreamSubscription
    {
        $sub = $this->createMock(StreamSubscription::class);
        $stored = [];
        $sub->method('set')
            ->willReturnCallback(function (string|array $k, mixed $v = null) use (&$stored, $sub): StreamSubscription {
                if (is_array($k)) {
                    $stored = array_merge($stored, $k);
                } else {
                    $stored[$k] = $v;
                }

                return $sub;
            });
        $sub->method('get')
            ->willReturnCallback(static function (string $k) use (&$stored): mixed {
                return $stored[$k] ?? null;
            });

        return $sub;
    }

    private function createStreamService(
        ?EntityManager $entityManager = null,
        ?Metadata $metadata = null,
        ?UserAclManagerProvider $userAclManagerProvider = null,
        ?SelectBuilderFactory $selectBuilderFactory = null,
        ?RecordServiceContainer $recordServiceContainer = null,
    ): Service {
        $systemUser = $this->createMock(SystemUser::class);
        $systemUser->method('getId')->willReturn('system');

        $currentUser = $this->createMock(User::class);
        $currentUser->method('getId')->willReturn('current-user');
        $currentUser->method('hasId')->willReturn(true);

        return new Service(
            $entityManager ?? $this->createMock(EntityManager::class),
            $this->createMock(Config::class),
            $currentUser,
            $metadata ?? $this->createMock(Metadata::class),
            $this->createMock(AclManager::class),
            $this->createMock(FieldUtil::class),
            $selectBuilderFactory ?? $this->createMock(SelectBuilderFactory::class),
            $userAclManagerProvider ?? $this->createMock(UserAclManagerProvider::class),
            $recordServiceContainer ?? $this->createMock(RecordServiceContainer::class),
            $systemUser,
            $this->createMock(AssignmentHelper::class),
            $this->createMock(ObjectMetadataProvider::class),
            $this->createMock(PortalAclManagerContainer::class),
        );
    }
}
