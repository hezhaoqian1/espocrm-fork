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

use ArrayIterator;
use Espo\Core\Acl;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\CollectionFactory;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\Union;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\QueryComposerWrapper;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\SthCollection;
use Espo\Tools\Stream\MassNotePreparator;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService\Helper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use Espo\Tools\Stream\UserRecordService;
use PHPUnit\Framework\TestCase;

class UserRecordServiceTest extends TestCase
{
    public function testFindCrossUserNonAdminFiltersUnauthorizedNotesAndAppliesRequesterNoteAcl(): void
    {
        $requester = $this->createUserStub('req-1', false, false);
        $targetUser = $this->createUserStub('target-1', true, false);

        $deniedPrivatePost = $this->createNoteStub('n-private', 200, null, null, null, null);
        $allowedNote = $this->createNoteStub('n-allowed', 100, 'Account', 'acc-1', null, null);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $sthCollection = $this->createMock(SthCollection::class);
        $sthCollection->method('getIterator')->willReturn(new ArrayIterator([$deniedPrivatePost, $allowedNote]));

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
        );

        $capturedUnions = [];
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturnCallback(
            function (Query $q) use (&$capturedUnions): string {
                $capturedUnions[] = $q;

                return 'SELECT 1';
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);
        $entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [Note::class, $noteRepo],
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('tryCheck')->willReturnCallback(
            fn (Note $n, ?string $action): bool => $action === Table::ACTION_READ && $n->getId() === 'n-allowed'
        );

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')->willReturn(SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number', 'data']);
        $queryHelper->method('buildPostedToUserQuery')->willReturn(SelectBuilder::create()->from(Note::ENTITY_TYPE)->build());
        $queryHelper->method('buildPostedByUserQuery')->willReturn(SelectBuilder::create()->from(Note::ENTITY_TYPE)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);
        $queryHelper->method('buildAccessQueries')->willReturnCallback(
            function (User $u, SelectBuilder $b, array &$q): void {
                $q[] = $b->build();
            }
        );

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturnCallback(
            fn (User $u, bool $forParent = false): array => $u === $requester ? [Email::ENTITY_TYPE] : []
        );

        $noteAccessControl = $this->createMock(NoteAccessControl::class);
        $noteAccessControl
            ->expects($this->once())
            ->method('apply')
            ->with($this->identicalTo($allowedNote), $this->identicalTo($requester));

        $service = new UserRecordService(
            $entityManager,
            $requester,
            $acl,
            $this->createMock(UserAclManagerProvider::class),
            $noteAccessControl,
            $helper,
            $queryHelper,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $result = $service->find('target-1', SearchParams::create()->withMaxSize(10));

        $returnedIds = [];
        foreach ($result->getCollection() as $item) {
            $returnedIds[] = $item->getId();
        }

        $this->assertSame(['n-allowed'], $returnedIds);
        $this->assertNotEmpty($capturedUnions);
        $this->assertInstanceOf(Union::class, $capturedUnions[0]);
        $rawJson = json_encode(
            array_map(fn (Select $q): array => $q->getRaw(), $capturedUnions[0]->getRaw()['queries'])
        );
        $this->assertIsString($rawJson);
        $this->assertStringContainsString('EmailReceived', $rawJson);
    }

    public function testFindAndFindOwnForbidPortalProbingOtherOrNonExistentUsersBeforeLookup(): void
    {
        $portalRequester = $this->createUserStub('portal-1', false, true);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->never())->method('getById');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->willReturn(true);

        $service = new UserRecordService(
            $entityManager,
            $portalRequester,
            $acl,
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(NoteAccessControl::class),
            $this->createMock(Helper::class),
            $this->createMock(QueryHelper::class),
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        try {
            $service->find('non-existent-id', SearchParams::create()->withMaxSize(10));
            $this->fail('Expected Forbidden for portal cross-user find().');
        } catch (Forbidden) {
        }

        try {
            $service->findOwn('non-existent-id', SearchParams::create()->withMaxSize(10));
            $this->fail('Expected Forbidden for portal cross-user findOwn().');
        } catch (Forbidden) {
        }

        $this->addToAssertionCount(2);
    }

    public function testFindOwnFiltersUnauthorizedNotesAppliesRequesterIgnoreAndRequesterNoteAcl(): void
    {
        $requester = $this->createUserStub('req-1', false, false);
        $adminTarget = $this->createUserStub('admin-1', true, false);

        $noteDenied1 = $this->createNoteStub('n-denied-1', 50, 'Lead', 'lead-1', null, null);
        $noteAllowed1 = $this->createNoteStub('n-allowed-1', 40, 'Account', 'acc-1', null, null);
        $noteDenied2 = $this->createNoteStub('n-denied-2', 30, null, null, null, null);
        $noteAllowed2 = $this->createNoteStub('n-allowed-2', 20, 'Account', 'acc-2', null, null);
        $noteAllowed3 = $this->createNoteStub('n-allowed-3', 10, 'Account', 'acc-3', null, null);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('admin-1')->willReturn($adminTarget);

        /** @var Select[] $capturedQueries */
        $capturedQueries = [];

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')->willReturnCallback(
            function (Select $query) use (
                &$capturedQueries,
                $noteDenied1,
                $noteAllowed1,
                $noteDenied2,
                $noteAllowed2,
                $noteAllowed3
            ): RDBSelectBuilder {
                $capturedQueries[] = $query;

                $rdbSelect = $this->createMock(RDBSelectBuilder::class);
                $rdbSelect->method('find')->willReturn(
                    new EntityCollection(
                        [$noteDenied1, $noteAllowed1, $noteDenied2, $noteAllowed2, $noteAllowed3],
                        Note::ENTITY_TYPE
                    )
                );

                return $rdbSelect;
            }
        );

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);
        $entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [Note::class, $noteRepo],
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->with($adminTarget, Permission::USER)->willReturn(true);
        $acl->method('tryCheck')->willReturnCallback(
            fn (Note $n, ?string $action): bool =>
                $action === Table::ACTION_READ &&
                in_array($n->getId(), ['n-allowed-1', 'n-allowed-2', 'n-allowed-3'], true)
        );

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturnCallback(
            function (User $u, bool $forParent = false) use ($requester): array {
                $this->assertSame($requester, $u);

                return $forParent ? ['Lead', Email::ENTITY_TYPE] : [Email::ENTITY_TYPE];
            }
        );

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')->willReturn(SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number', 'data']);

        $appliedUsers = [];
        $noteAccessControl = $this->createMock(NoteAccessControl::class);
        $noteAccessControl->method('apply')->willReturnCallback(
            function (Note $n, User $u) use (&$appliedUsers): void {
                $appliedUsers[$n->getId()] = $u;
            }
        );

        $service = new UserRecordService(
            $entityManager,
            $requester,
            $acl,
            $this->createMock(UserAclManagerProvider::class),
            $noteAccessControl,
            $helper,
            $queryHelper,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $result = $service->findOwn('admin-1', SearchParams::create()->withOffset(0)->withMaxSize(2));

        $returnedIds = [];
        foreach ($result->getCollection() as $item) {
            $returnedIds[] = $item->getId();
        }

        $this->assertSame(['n-allowed-1', 'n-allowed-2'], $returnedIds);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
        $this->assertSame($requester, $appliedUsers['n-allowed-1'] ?? null);
        $this->assertSame($requester, $appliedUsers['n-allowed-2'] ?? null);

        $this->assertCount(1, $capturedQueries);
        $rawWhere = json_encode($capturedQueries[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($rawWhere);
        $this->assertStringContainsString('"createdById":"admin-1"', $rawWhere);
        $this->assertStringContainsString('"parentType!=":["Lead","Email"]', $rawWhere);
        $this->assertStringContainsString('"relatedType!=":["Email"]', $rawWhere);
        $this->assertStringContainsString('EmailReceived', $rawWhere);
    }

    public function testFindOwnMultiBatchKeysetCursorOffsetAndParentAclCaching(): void
    {
        $requester = $this->createUserStub('req-1', false, false);
        $adminTarget = $this->createUserStub('admin-1', true, false);

        // Batch 1: 49 denied notes on the SAME parent (Account, acc-denied) + 1 allowed note (number 51).
        $batch1 = [];
        for ($i = 0; $i < 49; $i++) {
            $batch1[] = $this->createNoteStub('n-denied-' . $i, 100 - $i, 'Account', 'acc-denied', null, null);
        }
        $batch1[] = $this->createNoteStub('n-allowed-1', 51, 'Account', 'acc-ok', null, null);

        // Batch 2: 2 more notes on the SAME allowed parent (Account, acc-ok) + 2 standalone posts (never cached).
        $batch2 = [
            $this->createNoteStub('n-allowed-2', 50, 'Account', 'acc-ok', null, null),
            $this->createNoteStub('n-standalone-denied', 49, null, null, null, null),
            $this->createNoteStub('n-standalone-allowed', 48, null, null, null, null),
            $this->createNoteStub('n-allowed-3', 47, 'Account', 'acc-ok', null, null),
        ];

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('admin-1')->willReturn($adminTarget);

        /** @var Select[] $capturedQueries */
        $capturedQueries = [];

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')->willReturnCallback(
            function (Select $query) use (&$capturedQueries, $batch1, $batch2): RDBSelectBuilder {
                $capturedQueries[] = $query;
                $items = count($capturedQueries) === 1 ? $batch1 : $batch2;

                $rdbSelect = $this->createMock(RDBSelectBuilder::class);
                $rdbSelect->method('find')->willReturn(new EntityCollection($items, Note::ENTITY_TYPE));

                return $rdbSelect;
            }
        );

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);
        $entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [Note::class, $noteRepo],
        ]);

        $checkedNoteIds = [];
        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->with($adminTarget, Permission::USER)->willReturn(true);
        $acl->method('tryCheck')->willReturnCallback(
            function (Note $n, ?string $action) use (&$checkedNoteIds): bool {
                $this->assertSame(Table::ACTION_READ, $action);
                $checkedNoteIds[] = $n->getId();

                return in_array($n->getId(), ['n-allowed-1', 'n-allowed-2', 'n-standalone-allowed', 'n-allowed-3'], true);
            }
        );

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')->willReturn(SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number', 'data']);

        $service = new UserRecordService(
            $entityManager,
            $requester,
            $acl,
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(NoteAccessControl::class),
            $helper,
            $queryHelper,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        // offset=1 skips n-allowed-1; returns [n-allowed-2, n-standalone-allowed] with TOTAL_HAS_MORE (via n-allowed-3).
        $result = $service->findOwn('admin-1', SearchParams::create()->withOffset(1)->withMaxSize(2));

        $returnedIds = [];
        foreach ($result->getCollection() as $item) {
            $returnedIds[] = $item->getId();
        }

        $this->assertSame(['n-allowed-2', 'n-standalone-allowed'], $returnedIds);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());

        // Batch 2 must use keyset pagination `number < 51`.
        $this->assertCount(2, $capturedQueries);
        $batch2Where = json_encode($capturedQueries[1]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($batch2Where);
        $this->assertStringContainsString('"number<":51', $batch2Where);

        // 49 notes on acc-denied collapsed into 1 ACL check; 3 notes on acc-ok collapsed into 1 ACL check;
        // both standalone posts checked individually (4 total ACL checks instead of 54).
        $this->assertSame(['n-denied-0', 'n-allowed-1', 'n-standalone-denied', 'n-standalone-allowed'], $checkedNoteIds);
    }

    public function testFindOwnAdminWithNullMaxSizeDoesNotTruncateToOne(): void
    {
        $admin = $this->createUserStub('admin-1', true, false);
        $target = $this->createUserStub('u-1', false, false);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('u-1')->willReturn($target);

        $capturedUnion = null;
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturnCallback(
            function (Query $q) use (&$capturedUnion): string {
                $capturedUnion = $q;

                return 'SELECT 1';
            }
        );

        $sthCollection = $this->createMock(SthCollection::class);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->willReturn(new EntityCollection([], Note::ENTITY_TYPE));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);
        $entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [Note::class, $noteRepo],
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->willReturn(true);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')->willReturn(SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number', 'data']);

        $service = new UserRecordService(
            $entityManager,
            $admin,
            $acl,
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(NoteAccessControl::class),
            $helper,
            $queryHelper,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $service->findOwn('u-1', SearchParams::create());

        $this->assertInstanceOf(Union::class, $capturedUnion);
        $rawUnion = $capturedUnion->getRaw();
        $this->assertArrayNotHasKey('limit', $rawUnion);
        $innerRaw = $rawUnion['queries'][0]->getRaw();
        $this->assertArrayNotHasKey('limit', $innerRaw);
    }

    public function testFindOwnPortalRequesterExcludesInternalNotes(): void
    {
        $portalRequester = $this->createUserStub('portal-1', false, true);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('portal-1')->willReturn($portalRequester);

        /** @var Select[] $capturedQueries */
        $capturedQueries = [];

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')->willReturnCallback(
            function (Select $query) use (&$capturedQueries): RDBSelectBuilder {
                $capturedQueries[] = $query;

                $rdbSelect = $this->createMock(RDBSelectBuilder::class);
                $rdbSelect->method('find')->willReturn(new EntityCollection([], Note::ENTITY_TYPE));

                return $rdbSelect;
            }
        );

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);
        $entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [Note::class, $noteRepo],
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->with($portalRequester, Permission::USER)->willReturn(true);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')->willReturn(SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number', 'data']);

        $service = new UserRecordService(
            $entityManager,
            $portalRequester,
            $acl,
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(NoteAccessControl::class),
            $helper,
            $queryHelper,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $service->findOwn('portal-1', SearchParams::create()->withMaxSize(10));

        $this->assertCount(1, $capturedQueries);
        $rawWhere = json_encode($capturedQueries[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($rawWhere);
        $this->assertStringContainsString('"isInternal":false', $rawWhere);
    }

    public function testGetSubscriptionIgnoreWhereClauseOmitsEmptyRelatedTypeListWhenAllScopesReadable(): void
    {
        $user = $this->createUserStub('u-1', false, false);

        $capturedUnion = null;
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturnCallback(
            function (Query $query) use (&$capturedUnion): string {
                $capturedUnion = $query;

                return 'SELECT 1';
            }
        );

        $sthCollection = $this->createMock(SthCollection::class);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->willReturn(new EntityCollection([], Note::ENTITY_TYPE));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);
        $entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->willReturn(true);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturnCallback(
            fn (User $u, bool $forParent = false): array => $forParent ? ['Contact'] : []
        );

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')->willReturn(SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number', 'data']);
        $queryHelper->method('buildPostedToUserQuery')->willReturn(SelectBuilder::create()->from(Note::ENTITY_TYPE)->build());
        $queryHelper->method('buildPostedByUserQuery')->willReturn(SelectBuilder::create()->from(Note::ENTITY_TYPE)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);
        $queryHelper->method('buildAccessQueries')->willReturnCallback(
            function (User $u, SelectBuilder $b, array &$q): void {
                $q[] = $b->build();
            }
        );

        $service = new UserRecordService(
            $entityManager,
            $user,
            $acl,
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(NoteAccessControl::class),
            $helper,
            $queryHelper,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $service->find('u-1', SearchParams::create()->withMaxSize(10));

        $this->assertInstanceOf(Union::class, $capturedUnion);
        $queriesRaw = array_map(
            fn (Select $q): array => $q->getRaw(),
            $capturedUnion->getRaw()['queries']
        );
        $rawJson = json_encode($queriesRaw);
        $this->assertIsString($rawJson);
        $this->assertStringContainsString('"parentType!=":["Contact"]', $rawJson);
        $this->assertStringNotContainsString('"relatedType!=":[]', $rawJson);
    }

    public function testFindOwnDoesNotTruncateAtOffset2000AndBoundsUncachedAclDoS(): void
    {
        $requester = $this->createUserStub('req-1', false, false);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('req-1')->willReturn($requester);

        $cursor = 3000;
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')->willReturnCallback(
            function (Select $query) use (&$cursor): RDBSelectBuilder {
                $limit = $query->getRaw()['limit'] ?? 100;
                $items = [];
                for ($i = 0; $i < $limit && $cursor > 950; $i++) {
                    $items[] = $this->createNoteStub('n-' . $cursor, $cursor, 'Account', 'acc-1', null, null);
                    $cursor--;
                }

                $rdbSelect = $this->createMock(RDBSelectBuilder::class);
                $rdbSelect->method('find')->willReturn(new EntityCollection($items, Note::ENTITY_TYPE));

                return $rdbSelect;
            }
        );

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);
        $entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [Note::class, $noteRepo],
        ]);

        $aclChecks = 0;
        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->willReturn(true);
        $acl->method('tryCheck')->willReturnCallback(
            function () use (&$aclChecks): bool {
                $aclChecks++;

                return true;
            }
        );

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')->willReturn(SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number', 'data']);

        $service = new UserRecordService(
            $entityManager,
            $requester,
            $acl,
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(NoteAccessControl::class),
            $helper,
            $queryHelper,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $result = $service->findOwn('req-1', SearchParams::create()->withOffset(2000)->withMaxSize(10));

        $this->assertCount(10, $result->getCollection());
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
        $this->assertSame(1, $aclChecks);
    }

    private function createUserStub(string $id, bool $isAdmin, bool $isPortal): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('isEffectiveAdmin')->willReturn($isAdmin);
        $user->method('isPortal')->willReturn($isPortal);

        return $user;
    }

    private function createNoteStub(
        string $id,
        int $number,
        ?string $parentType,
        ?string $parentId,
        ?string $relatedType,
        ?string $relatedId,
        bool $isInternal = false,
    ): Note {
        $note = $this->createMock(Note::class);
        $note->method('getId')->willReturn($id);
        $note->method('getNumber')->willReturn($number);
        $note->method('getParentType')->willReturn($parentType);
        $note->method('getParentId')->willReturn($parentId);
        $note->method('getRelatedType')->willReturn($relatedType);
        $note->method('getRelatedId')->willReturn($relatedId);
        $note->method('isInternal')->willReturn($isInternal);

        return $note;
    }
}
