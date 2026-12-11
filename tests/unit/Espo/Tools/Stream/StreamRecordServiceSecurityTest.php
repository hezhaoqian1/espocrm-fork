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

use ArrayIterator;
use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\StreamSubscription;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Part\Join\JoinType;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\Union;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\QueryComposerWrapper;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\SthCollection;
use Espo\Tools\Stream\GlobalRecordService;
use Espo\Tools\Stream\MassNotePreparator;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService;
use Espo\Tools\Stream\RecordService\Helper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use Espo\Tools\Stream\UserRecordService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use TypeError;

class StreamRecordServiceSecurityTest extends TestCase
{
    public function testUserRecordServiceFindRejectsPortalUserViewingOtherUser(): void
    {
        $portalCaller = $this->createUserMock('portal-1', isPortal: true, isEffectiveAdmin: false);
        $targetUser = $this->createUserMock('internal-1', isPortal: false, isEffectiveAdmin: false);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('internal-1')->willReturn($targetUser);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
            ]);

        $acl = $this->createMock(Acl::class);
        // Simulate non-strict Portal\AclManager delegating checkUserPermission and returning true.
        $acl->method('checkUserPermission')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $portalCaller,
            acl: $acl,
        );

        $this->expectException(Forbidden::class);

        $service->find('internal-1', SearchParams::create()->withMaxSize(20));
    }

    public function testUserRecordServiceFindRequiresEntityReadOnTargetUser(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: false);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
            ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);
        $acl->method('getPermissionLevel')
            ->with(Permission::USER)
            ->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')
            ->with($targetUser, Permission::USER)
            ->willReturn(true);
        $acl->method('checkEntityRead')
            ->with($targetUser)
            ->willReturn(false);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
        );

        $this->expectException(Forbidden::class);

        $service->find('target-1', SearchParams::create()->withMaxSize(20));
    }

    public function testUserRecordServiceFindCrossUserUsesCallerAclAndFiltersForbiddenNotes(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: true);

        $allowedNote = $this->createNoteMock('note-allowed', 100);
        $forbiddenNote = $this->createNoteMock('note-forbidden', 99);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $sthCollection = $this->createSthCollectionMock([$allowedNote, $forbiddenNote]);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $capturedUnion = null;
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')
            ->willReturnCallback(function (Union $query) use (&$capturedUnion): string {
                $capturedUnion = $query;

                return 'SELECT 1';
            });

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthCollection)
            ->willReturn(new EntityCollection([$allowedNote, $forbiddenNote], Note::ENTITY_TYPE));
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('checkEntityRead')
            ->willReturnCallback(function (Entity $entity) use ($targetUser, $allowedNote): bool {
                if ($entity === $targetUser) {
                    return true;
                }

                return $entity === $allowedNote;
            });

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')
            ->willReturnCallback(function (User $u, bool $forParent = false) use ($caller): array {
                if ($u === $caller) {
                    return $forParent ? [Email::ENTITY_TYPE, Lead::ENTITY_TYPE] : [Email::ENTITY_TYPE];
                }

                return [];
            });

        $accessQueryUsers = [];
        $accessQueryBuilders = [];

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(
                function (User $u, SelectBuilder $baseBuilder, array &$queryList, bool $super = false) use (
                    &$accessQueryUsers,
                    &$accessQueryBuilders,
                ): void {
                    $accessQueryUsers[] = $u;
                    $accessQueryBuilders[] = $baseBuilder->build();
                    $queryList[] = $baseBuilder->build();
                }
            );
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $noteAccessControlUsers = [];
        $noteAccessControlNotes = [];
        $noteAccessControl = $this->createMock(NoteAccessControl::class);
        $noteAccessControl->expects($this->once())
            ->method('applyList')
            ->willReturnCallback(function (iterable $notes, User $u) use (&$noteAccessControlUsers, &$noteAccessControlNotes): void {
                foreach ($notes as $note) {
                    $noteAccessControlUsers[] = $u;
                    $noteAccessControlNotes[] = $note;
                }
            });

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            noteAccessControl: $noteAccessControl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->find('target-1', SearchParams::create()->withMaxSize(20));

        // 1. buildAccessQueries MUST use caller ($this->user), not target user.
        $this->assertNotEmpty($accessQueryUsers);
        foreach ($accessQueryUsers as $u) {
            $this->assertSame($caller, $u, 'buildAccessQueries must enforce caller ACL, not target user ACL.');
        }

        // 2. Caller's ignore scopes (Email + Lead) must be applied on subscription queries.
        $this->assertNotEmpty($accessQueryBuilders);
        $whereJson = json_encode($accessQueryBuilders[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($whereJson);
        $this->assertStringContainsString('Email', $whereJson);
        $this->assertStringContainsString('Lead', $whereJson);
        $this->assertStringContainsString(Note::TYPE_EMAIL_RECEIVED, $whereJson);

        // 3. Forbidden note must be filtered out; allowed note must remain.
        $returnedNotes = iterator_to_array($result->getCollection());
        $this->assertCount(1, $returnedNotes);
        $this->assertSame($allowedNote, $returnedNotes[0]);

        // 4. NoteAccessControl MUST be applied with caller ($this->user), never target user.
        $this->assertSame([$caller], $noteAccessControlUsers);
        $this->assertSame([$allowedNote], $noteAccessControlNotes);
    }

    public function testUserRecordServiceFindOwnRejectsPortalUser(): void
    {
        $portalCaller = $this->createUserMock('portal-1', isPortal: true, isEffectiveAdmin: false);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('portal-1')->willReturn($portalCaller);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
            ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->willReturn(true);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $portalCaller,
            acl: $acl,
        );

        $this->expectException(Forbidden::class);

        $service->findOwn('portal-1', SearchParams::create()->withMaxSize(20));
    }

    public function testUserRecordServiceFindOwnRequiresEntityReadOnTargetUser(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: false);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
            ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('checkEntityRead')->with($targetUser)->willReturn(false);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
        );

        $this->expectException(Forbidden::class);

        $service->findOwn('target-1', SearchParams::create()->withMaxSize(20));
    }

    public function testUserRecordServiceFindOwnAppliesCallerAclAndFiltersNotes(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: true);

        $allowedNote = $this->createNoteMock('note-allowed', 10);
        $forbiddenNote = $this->createNoteMock('note-private', 9);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $sthCollection = $this->createSthCollectionMock([$allowedNote, $forbiddenNote]);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthCollection)
            ->willReturn(new EntityCollection([$allowedNote, $forbiddenNote], Note::ENTITY_TYPE));
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('checkEntityRead')
            ->willReturnCallback(function (Entity $entity) use ($targetUser, $allowedNote): bool {
                if ($entity === $targetUser) {
                    return true;
                }

                return $entity === $allowedNote;
            });

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')
            ->willReturnCallback(function (User $u, bool $forParent = false) use ($caller): array {
                if ($u === $caller) {
                    return $forParent ? [Email::ENTITY_TYPE, Opportunity::ENTITY_TYPE] : [Email::ENTITY_TYPE];
                }

                return [];
            });

        $accessQueryUsers = [];
        $capturedSelects = [];
        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(
                function (User $u, SelectBuilder $baseBuilder, array &$queryList, bool $super = false) use (
                    &$accessQueryUsers,
                    &$capturedSelects,
                ): void {
                    $accessQueryUsers[] = $u;
                    $built = $baseBuilder->build();
                    $capturedSelects[] = $built;
                    $queryList[] = $built;
                }
            );

        $noteAccessControlUsers = [];
        $noteAccessControl = $this->createMock(NoteAccessControl::class);
        $noteAccessControl->expects($this->once())
            ->method('applyList')
            ->willReturnCallback(function (iterable $notes, User $u) use (&$noteAccessControlUsers): void {
                foreach ($notes as $ignored) {
                    $noteAccessControlUsers[] = $u;
                }
            });

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            noteAccessControl: $noteAccessControl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->findOwn('target-1', SearchParams::create()->withMaxSize(20));

        $this->assertSame([$caller], $accessQueryUsers);
        $this->assertNotEmpty($capturedSelects);

        $whereJson = json_encode($capturedSelects[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($whereJson);
        $this->assertStringContainsString('Email', $whereJson);
        $this->assertStringContainsString('Opportunity', $whereJson);
        $this->assertStringContainsString(Note::TYPE_EMAIL_RECEIVED, $whereJson);

        $returnedNotes = iterator_to_array($result->getCollection());
        $this->assertCount(1, $returnedNotes);
        $this->assertSame($allowedNote, $returnedNotes[0]);

        $this->assertSame([$caller], $noteAccessControlUsers);
    }

    public function testUserRecordServiceIgnoreClauseHandlesIndependentLists(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);

        $sthCollection = $this->createSthCollectionMock([]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->willReturn(new EntityCollection([], Note::ENTITY_TYPE));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->willReturn(true);

        // Related ignore list is empty, parent ignore list is non-empty.
        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')
            ->willReturnCallback(fn (User $u, bool $forParent = false): array => $forParent ? [Opportunity::ENTITY_TYPE] : []);

        $capturedSelects = [];
        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(
                function (User $u, SelectBuilder $baseBuilder, array &$queryList, bool $super = false) use (&$capturedSelects): void {
                    $built = $baseBuilder->build();
                    $capturedSelects[] = $built;
                    $queryList[] = $built;
                }
            );
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $service->find('caller-1', SearchParams::create()->withMaxSize(10));

        $this->assertNotEmpty($capturedSelects);
        $whereClause = $capturedSelects[0]->getRaw()['whereClause'] ?? [];
        $whereJson = json_encode($whereClause);
        $this->assertIsString($whereJson);

        $this->assertStringContainsString('parentType!=', $whereJson);
        $this->assertStringContainsString('Opportunity', $whereJson);
        $this->assertStringNotContainsString('relatedType!=', $whereJson);
    }

    public function testGlobalRecordServiceRejectsPortalUser(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, isEffectiveAdmin: false);

        $acl = $this->createMock(Acl::class);
        // Even if GlobalStream scope check were mistakenly allowed, portal guard must reject.
        $acl->method('checkScope')->with(GlobalRecordService::SCOPE_NAME)->willReturn(true);

        $service = new GlobalRecordService(
            acl: $acl,
            user: $portalUser,
            metadata: $this->createMock(Metadata::class),
            entityManager: $this->createMock(EntityManager::class),
            queryHelper: $this->createMock(QueryHelper::class),
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
        );

        $this->expectException(Forbidden::class);

        $service->find(SearchParams::create()->withMaxSize(20));
    }

    public function testGlobalRecordServiceFiltersIgnoredRelatedScopesAndEmailNotes(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn(Account::ENTITY_TYPE);

        $allowedNote = $this->createNoteMock(
            id: 'note-ok',
            number: 100,
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
        );
        $forbiddenRelatedNote = $this->createNoteMock(
            id: 'note-lead-related',
            number: 99,
            type: Note::TYPE_CREATE_RELATED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            relatedType: Lead::ENTITY_TYPE,
            relatedId: 'lead-1',
        );
        $forbiddenEmailNote = $this->createNoteMock(
            id: 'note-email',
            number: 98,
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'email-1',
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with('scopes')
            ->willReturn([
                Account::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
                Contact::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
                Lead::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
                Email::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => false],
            ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->willReturnCallback(function (string $scope, ?string $action = null): bool {
                if ($scope === GlobalRecordService::SCOPE_NAME) {
                    return true;
                }

                if ($scope === Account::ENTITY_TYPE) {
                    return true;
                }

                if ($scope === Contact::ENTITY_TYPE) {
                    return $action === Table::ACTION_READ;
                }

                // Lead & Email have no read/stream access.
                return false;
            });
        $acl->method('checkEntityStream')->with($account)->willReturn(true);
        $acl->method('checkEntityRead')->with($account)->willReturn(true);

        $firstBatch = $this->createSthCollectionMock([$allowedNote, $forbiddenRelatedNote, $forbiddenEmailNote]);
        $emptyBatch = $this->createSthCollectionMock([]);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')
            ->willReturnOnConsecutiveCalls($firstBatch, $emptyBatch);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [Note::class, $noteRepo],
            ]);
        $this->configureEntityBatchRepositories($entityManager, [
            Account::ENTITY_TYPE => ['acc-1' => $account],
        ]);
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $capturedParentSelects = [];
        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(
                function (User $u, SelectBuilder $baseBuilder, array &$queryList) use (&$capturedParentSelects): void {
                    $built = $baseBuilder->build();
                    $capturedParentSelects[] = $built;
                    $queryList[] = $built;
                }
            );
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = new GlobalRecordService(
            acl: $acl,
            user: $user,
            metadata: $metadata,
            entityManager: $entityManager,
            queryHelper: $queryHelper,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
        );

        $result = $service->find(SearchParams::create()->withMaxSize(10));

        // 1. SQL query must include relatedType ignore list (Lead, Email) and Email note type exclusion.
        $this->assertNotEmpty($capturedParentSelects);
        $whereJson = json_encode($capturedParentSelects[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($whereJson);

        $this->assertStringContainsString('relatedType!=', $whereJson);
        $this->assertStringContainsString('Lead', $whereJson);
        $this->assertStringContainsString('Email', $whereJson);
        $this->assertStringContainsString(Note::TYPE_EMAIL_RECEIVED, $whereJson);
        $this->assertStringContainsString(Note::TYPE_EMAIL_SENT, $whereJson);

        // 2. Filtered output must NOT contain the Lead-related or Email note.
        $returnedNotes = iterator_to_array($result->getCollection());
        $this->assertCount(1, $returnedNotes);
        $this->assertSame($allowedNote, $returnedNotes[0]);
    }

    public function testRecordServiceApplyIgnoreDoesNotSkipParentIgnoreWhenRelatedIgnoreIsEmpty(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);
        $account = $this->createMock(Entity::class);

        $capturedSelects = [];
        $service = $this->createRecordServiceForFind(
            user: $user,
            entity: $account,
            ignoreParentScopes: [Opportunity::ENTITY_TYPE],
            ignoreRelatedScopes: [],
            capturedSelects: $capturedSelects,
        );

        $service->find(Account::ENTITY_TYPE, 'acc-1', SearchParams::create()->withMaxSize(20));

        $this->assertNotEmpty($capturedSelects);
        $whereJson = json_encode($capturedSelects[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($whereJson);

        // parentType!= MUST be applied even when ignoreRelatedScopeList is empty!
        $this->assertStringContainsString('parentType!=', $whereJson);
        $this->assertStringContainsString('Opportunity', $whereJson);
        // Must NOT emit empty relatedType!= clause.
        $this->assertStringNotContainsString('relatedType!=', $whereJson);
    }

    public function testRecordServiceApplyIgnoreDoesNotEmitEmptyParentIgnoreWhenOnlyRelatedIgnoreIsSet(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);
        $account = $this->createMock(Entity::class);

        $capturedSelects = [];
        $service = $this->createRecordServiceForFind(
            user: $user,
            entity: $account,
            ignoreParentScopes: [],
            ignoreRelatedScopes: [Email::ENTITY_TYPE, Lead::ENTITY_TYPE],
            capturedSelects: $capturedSelects,
        );

        $service->find(Account::ENTITY_TYPE, 'acc-1', SearchParams::create()->withMaxSize(20));

        $this->assertNotEmpty($capturedSelects);
        $whereJson = json_encode($capturedSelects[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($whereJson);

        $this->assertStringContainsString('relatedType!=', $whereJson);
        $this->assertStringContainsString('Email', $whereJson);
        $this->assertStringContainsString('Lead', $whereJson);
        $this->assertStringContainsString(Note::TYPE_EMAIL_RECEIVED, $whereJson);
        $this->assertStringContainsString(Note::TYPE_EMAIL_SENT, $whereJson);
        // Must NOT emit empty parentType!= clause.
        $this->assertStringNotContainsString('parentType!=', $whereJson);
    }

    public function testRecordServiceFindEnforcesReadAlongsideStreamAndPreventsExistenceOracle(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->willReturnCallback(fn (string $scope, ?string $action = null): bool => $action === Table::ACTION_STREAM);

        $service = new RecordService(
            entityManager: $entityManager,
            user: $user,
            acl: $acl,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            helper: $this->createMock(Helper::class),
            queryHelper: $this->createMock(QueryHelper::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
            selectBuilderFactory: $this->createMock(SelectBuilderFactory::class),
        );

        $this->expectException(Forbidden::class);

        $service->find(Account::ENTITY_TYPE, 'acc-1', SearchParams::create());
    }

    public function testRecordServiceFindEnforcesEntityReadAlongsideEntityStream(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);
        $account = $this->createMock(Entity::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntity')->with($account, Table::ACTION_STREAM)->willReturn(true);
        $acl->method('checkEntityRead')->with($account)->willReturn(false);

        $service = new RecordService(
            entityManager: $entityManager,
            user: $user,
            acl: $acl,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            helper: $this->createMock(Helper::class),
            queryHelper: $this->createMock(QueryHelper::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
            selectBuilderFactory: $this->createMock(SelectBuilderFactory::class),
        );

        $this->expectException(Forbidden::class);

        $service->find(Account::ENTITY_TYPE, 'acc-1', SearchParams::create());
    }

    public function testUserRecordServiceAdminViewingOtherUserStreamPreservesAccess(): void
    {
        $admin = $this->createUserMock('admin-1', isPortal: false, isEffectiveAdmin: true);
        $targetUser = $this->createUserMock('user-2', isPortal: false, isEffectiveAdmin: false);
        $note = $this->createNoteMock('note-1', 50);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-2')->willReturn($targetUser);

        $sthCollection = $this->createSthCollectionMock([$note]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthCollection)
            ->willReturn(new EntityCollection([$note], Note::ENTITY_TYPE));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->expects($this->once())->method('checkEntityRead')->with($targetUser)->willReturn(true);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $accessQueryUsers = [];
        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(
                function (User $u, SelectBuilder $baseBuilder, array &$queryList) use (&$accessQueryUsers): void {
                    $accessQueryUsers[] = $u;
                    $queryList[] = $baseBuilder->build();
                }
            );
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $noteAccessControl = $this->createMock(NoteAccessControl::class);
        $noteAccessControl->expects($this->once())
            ->method('applyList')
            ->with(
                $this->callback(fn (iterable $notes): bool => iterator_to_array($notes, false) === [$note]),
                $admin
            );

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $admin,
            acl: $acl,
            noteAccessControl: $noteAccessControl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->find('user-2', SearchParams::create()->withMaxSize(20));

        $this->assertNotEmpty($accessQueryUsers);
        foreach ($accessQueryUsers as $u) {
            $this->assertSame($targetUser, $u);
        }
        $this->assertCount(1, iterator_to_array($result->getCollection()));
    }

    public function testUserRecordServicePortalUserCanViewOwnStream(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, isEffectiveAdmin: false);
        $note = $this->createNoteMock('note-portal-1', 10);

        $sthCollection = $this->createSthCollectionMock([$note]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $capturedUnion = null;
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')
            ->willReturnCallback(function (Union $u) use (&$capturedUnion): string {
                $capturedUnion = $u;

                return 'SELECT 1';
            });

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthCollection)
            ->willReturn(new EntityCollection([$note], Note::ENTITY_TYPE));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->with($portalUser, Permission::USER)->willReturn(true);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);
        $helper->method('getNotAllEntityTypeList')->with($portalUser)->willReturn([Lead::ENTITY_TYPE]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $noteAccessControl = $this->createMock(NoteAccessControl::class);
        $noteAccessControl->expects($this->once())
            ->method('applyList')
            ->with(
                $this->callback(fn (iterable $notes): bool => iterator_to_array($notes, false) === [$note]),
                $portalUser
            );

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $portalUser,
            acl: $acl,
            noteAccessControl: $noteAccessControl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->find(null, SearchParams::create()->withMaxSize(20));

        $this->assertCount(1, iterator_to_array($result->getCollection()));
        $this->assertInstanceOf(Union::class, $capturedUnion);
        /** @var Select[] $subQueries */
        $subQueries = $capturedUnion->getRaw()['queries'] ?? [];
        $this->assertNotEmpty($subQueries);
        $firstWhereJson = json_encode($subQueries[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($firstWhereJson);
        $this->assertStringContainsString('"isInternal":false', $firstWhereJson);
    }

    public function testGlobalRecordServiceHandlesEmptyEntityTypeListSafely(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with('scopes')
            ->willReturn([
                Account::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
            ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->willReturnCallback(fn (string $scope): bool => $scope === GlobalRecordService::SCOPE_NAME);

        $emptyBatch = $this->createSthCollectionMock([]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($emptyBatch);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->expects($this->never())->method('buildAccessQueries');
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = new GlobalRecordService(
            acl: $acl,
            user: $user,
            metadata: $metadata,
            entityManager: $entityManager,
            queryHelper: $queryHelper,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
        );

        $result = $service->find(SearchParams::create()->withMaxSize(10));

        $this->assertCount(0, iterator_to_array($result->getCollection()));
    }

    public function testRecordServiceFindUpdatesPreventsExistenceOracleOnUnreadableScope(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')->with(Permission::AUDIT)->willReturn(Table::LEVEL_YES);
        $acl->method('checkScope')->with(Account::ENTITY_TYPE, Table::ACTION_READ)->willReturn(false);

        $service = new RecordService(
            entityManager: $entityManager,
            user: $user,
            acl: $acl,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            helper: $this->createMock(Helper::class),
            queryHelper: $this->createMock(QueryHelper::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
            selectBuilderFactory: $this->createMock(SelectBuilderFactory::class),
        );

        $this->expectException(Forbidden::class);

        $service->findUpdates(Account::ENTITY_TYPE, 'acc-1', SearchParams::create());
    }

    public function testUserRecordServiceFindRejectsUnreadableUserScopeBeforeDbLookup(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->never())->method('getById');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
            ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(false);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
        );

        $this->expectException(Forbidden::class);

        $service->find('non-existent-user', SearchParams::create()->withMaxSize(10));
    }

    public function testUserRecordServiceFindOwnRejectsLevelNoUserPermissionBeforeDbLookup(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->never())->method('getById');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
            ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_NO);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
        );

        $this->expectException(Forbidden::class);

        $service->findOwn('non-existent-user', SearchParams::create()->withMaxSize(10));
    }

    public function testUserRecordServiceCrossUserCursorPaginationPreservesHasMoreAndDeduplicatesParentAcl(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: true);

        // Batch 1: 50 forbidden notes split across only 2 distinct parents (Account/secret-1 and Account/secret-2).
        $batch1Notes = [];
        for ($i = 0; $i < 50; $i++) {
            $parentId = ($i % 2 === 0) ? 'secret-1' : 'secret-2';
            $batch1Notes[] = $this->createNoteMock(
                id: 'forb-' . $i,
                number: 200 - $i,
                parentType: Account::ENTITY_TYPE,
                parentId: $parentId,
            );
        }

        // Batch 2: 3 allowed notes on the same parent Account/public-1 (maxSize=2 needs 3 to detect TOTAL_HAS_MORE).
        $allowed1 = $this->createNoteMock('ok-1', 150, parentType: Account::ENTITY_TYPE, parentId: 'public-1');
        $allowed2 = $this->createNoteMock('ok-2', 149, parentType: Account::ENTITY_TYPE, parentId: 'public-1');
        $allowed3 = $this->createNoteMock('ok-3', 148, parentType: Account::ENTITY_TYPE, parentId: 'public-1');
        $batch2Notes = [$allowed1, $allowed2, $allowed3];

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $sthBatch1 = $this->createSthCollectionMock($batch1Notes);
        $sthBatch2 = $this->createSthCollectionMock($batch2Notes);

        $batchCall = 0;
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')
            ->willReturnCallback(function () use (&$batchCall, $sthBatch1, $sthBatch2): SthCollection {
                $batchCall++;

                return $batchCall === 1 ? $sthBatch1 : $sthBatch2;
            });

        /** @var Union[] $capturedUnions */
        $capturedUnions = [];
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')
            ->willReturnCallback(function (Union $u) use (&$capturedUnions): string {
                $capturedUnions[] = $u;

                return 'SELECT ' . count($capturedUnions);
            });

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->willReturnCallback(
                fn (SthCollection $sth): EntityCollection => $sth === $sthBatch1
                    ? new EntityCollection($batch1Notes, Note::ENTITY_TYPE)
                    : new EntityCollection($batch2Notes, Note::ENTITY_TYPE)
            );
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $secretAccount1 = $this->createMock(Entity::class);
        $secretAccount1->method('getId')->willReturn('secret-1');
        $secretAccount1->method('getEntityType')->willReturn(Account::ENTITY_TYPE);

        $secretAccount2 = $this->createMock(Entity::class);
        $secretAccount2->method('getId')->willReturn('secret-2');
        $secretAccount2->method('getEntityType')->willReturn(Account::ENTITY_TYPE);

        $publicAccount = $this->createMock(Entity::class);
        $publicAccount->method('getId')->willReturn('public-1');
        $publicAccount->method('getEntityType')->willReturn(Account::ENTITY_TYPE);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $this->configureEntityBatchRepositories($entityManager, [
            Account::ENTITY_TYPE => [
                'secret-1' => $secretAccount1,
                'secret-2' => $secretAccount2,
                'public-1' => $publicAccount,
            ],
        ]);
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $parentAclChecks = 0;
        $noteAclChecks = 0;
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->willReturnCallback(fn (string $scope): bool => $scope === User::ENTITY_TYPE || $scope === Account::ENTITY_TYPE);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('checkEntityStream')
            ->willReturnCallback(fn (Entity $entity): bool => $entity === $publicAccount);
        $acl->method('checkEntityRead')
            ->willReturnCallback(function (Entity $entity) use ($targetUser, $publicAccount, &$parentAclChecks, &$noteAclChecks): bool {
                if ($entity === $targetUser) {
                    return true;
                }

                if ($entity instanceof Note) {
                    $noteAclChecks++;

                    return $entity->getParentId() === 'public-1';
                }

                $parentAclChecks++;

                return $entity === $publicAccount;
            });

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $noteAccessControl = $this->createMock(NoteAccessControl::class);
        $noteAccessControl->expects($this->once())
            ->method('applyList')
            ->with(
                $this->callback(fn (iterable $notes): bool => count(iterator_to_array($notes, false)) === 3),
                $caller
            );

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            noteAccessControl: $noteAccessControl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->find('target-1', SearchParams::create()->withMaxSize(2));

        // 1. Both batches were executed; page contains 2 allowed notes and preserves TOTAL_HAS_MORE (-1).
        $this->assertSame(2, $batchCall);
        $returned = iterator_to_array($result->getCollection());
        $this->assertSame([$allowed1, $allowed2], $returned);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());

        // 2. Parent ACL cache deduplicated 53 notes across 3 unique parents to 3 parent checks and 0 redundant note checks.
        $this->assertSame(3, $parentAclChecks);
        $this->assertSame(0, $noteAclChecks);

        // 3. Second batch applied both number < 151 cursor AND SQL parent exclusion for secret-1/secret-2.
        $this->assertCount(2, $capturedUnions);
        /** @var Select[] $secondQueries */
        $secondQueries = $capturedUnions[1]->getRaw()['queries'] ?? [];
        $this->assertNotEmpty($secondQueries);
        $secondWhereJson = json_encode($secondQueries[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($secondWhereJson);
        $this->assertStringContainsString('"number<":151', $secondWhereJson);
        $this->assertStringContainsString('secret-1', $secondWhereJson);
        $this->assertStringContainsString('secret-2', $secondWhereJson);
    }

    public function testUserRecordServiceFindOwnSelfFiltersLostParentAccessNotes(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $allowedNote = $this->createNoteMock('note-ok', 20, parentType: Account::ENTITY_TYPE, parentId: 'acc-ok');
        $lostAccessNote = $this->createNoteMock('note-lost', 19, parentType: Account::ENTITY_TYPE, parentId: 'acc-lost');

        $sthCollection = $this->createSthCollectionMock([$allowedNote, $lostAccessNote]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthCollection)
            ->willReturn(new EntityCollection([$allowedNote, $lostAccessNote], Note::ENTITY_TYPE));
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $okAccount = $this->createMock(Entity::class);
        $okAccount->method('getId')->willReturn('acc-ok');
        $okAccount->method('getEntityType')->willReturn(Account::ENTITY_TYPE);

        $lostAccount = $this->createMock(Entity::class);
        $lostAccount->method('getId')->willReturn('acc-lost');
        $lostAccount->method('getEntityType')->willReturn(Account::ENTITY_TYPE);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [Note::class, $noteRepo],
            ]);
        $this->configureEntityBatchRepositories($entityManager, [
            Account::ENTITY_TYPE => [
                'acc-ok' => $okAccount,
                'acc-lost' => $lostAccount,
            ],
        ]);
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkUserPermission')->with($caller, Permission::USER)->willReturn(true);
        $acl->method('checkEntityStream')
            ->willReturnCallback(fn (Entity $e): bool => $e === $okAccount);
        $acl->method('checkEntityRead')
            ->willReturnCallback(fn (Entity $e): bool => $e === $okAccount || $e === $allowedNote);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->findOwn('caller-1', SearchParams::create()->withMaxSize(10));

        $this->assertSame([$allowedNote], iterator_to_array($result->getCollection()));
    }

    public function testGlobalRecordServiceFiltersParentNotesWhenStreamAllowedButReadDenied(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $note = $this->createNoteMock('note-1', 10, parentType: Account::ENTITY_TYPE, parentId: 'acc-1');

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with('scopes')
            ->willReturn([
                Account::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
            ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->willReturnCallback(function (string $scope, ?string $action = null): bool {
                if ($scope === GlobalRecordService::SCOPE_NAME) {
                    return true;
                }

                // Scope-level read is allowed, stream is allowed, so entityTypeList includes Account.
                return $scope === Account::ENTITY_TYPE;
            });
        // Entity-level: stream=true, read=false -> checkAccess MUST reject!
        $acl->method('checkEntityStream')->with($account)->willReturn(true);
        $acl->expects($this->once())->method('checkEntityRead')->with($account)->willReturn(false);

        $batch = $this->createSthCollectionMock([$note]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($batch);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $this->configureEntityBatchRepositories($entityManager, [
            Account::ENTITY_TYPE => ['acc-1' => $account],
        ]);
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = new GlobalRecordService(
            acl: $acl,
            user: $user,
            metadata: $metadata,
            entityManager: $entityManager,
            queryHelper: $queryHelper,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
        );

        $result = $service->find(SearchParams::create()->withMaxSize(10));

        $this->assertCount(0, iterator_to_array($result->getCollection()));
    }

    public function testRecordServiceFindConvertsNotImplementedScopeToForbidden(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willThrowException(new NotImplemented());

        $service = new RecordService(
            entityManager: $entityManager,
            user: $user,
            acl: $acl,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            helper: $this->createMock(Helper::class),
            queryHelper: $this->createMock(QueryHelper::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
            selectBuilderFactory: $this->createMock(SelectBuilderFactory::class),
        );

        $this->expectException(Forbidden::class);

        $service->find('InvalidScope', 'id-1', SearchParams::create());
    }

    public function testRecordServiceFindUpdatesRejectsNonAdminUserScopeBeforeDbLookup(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')->with(Permission::AUDIT)->willReturn(Table::LEVEL_YES);

        $service = new RecordService(
            entityManager: $entityManager,
            user: $user,
            acl: $acl,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            helper: $this->createMock(Helper::class),
            queryHelper: $this->createMock(QueryHelper::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
            selectBuilderFactory: $this->createMock(SelectBuilderFactory::class),
        );

        $this->expectException(Forbidden::class);

        $service->findUpdates(User::ENTITY_TYPE, 'non-existent-user', SearchParams::create());
    }

    public function testGlobalRecordServiceEnforcesEntityReadOnRelatedRecordsAndCachesLookups(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn(Account::ENTITY_TYPE);

        $forbiddenEmail = $this->createMock(Entity::class);
        $forbiddenEmail->method('getId')->willReturn('email-secret');
        $forbiddenEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $forbiddenOpportunity = $this->createMock(Entity::class);
        $forbiddenOpportunity->method('getId')->willReturn('opp-secret');
        $forbiddenOpportunity->method('getEntityType')->willReturn(Opportunity::ENTITY_TYPE);

        $allowedOpportunity = $this->createMock(Entity::class);
        $allowedOpportunity->method('getId')->willReturn('opp-own');
        $allowedOpportunity->method('getEntityType')->willReturn(Opportunity::ENTITY_TYPE);

        $emailNote1 = $this->createNoteMock(
            id: 'note-email-1',
            number: 105,
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'email-secret',
        );
        $emailNote2 = $this->createNoteMock(
            id: 'note-email-2',
            number: 104,
            type: Note::TYPE_EMAIL_SENT,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'email-secret',
        );
        $forbiddenOppNote = $this->createNoteMock(
            id: 'note-opp-secret',
            number: 103,
            type: Note::TYPE_CREATE_RELATED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            relatedType: Opportunity::ENTITY_TYPE,
            relatedId: 'opp-secret',
        );
        $allowedOppNote = $this->createNoteMock(
            id: 'note-opp-own',
            number: 102,
            type: Note::TYPE_CREATE_RELATED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            relatedType: Opportunity::ENTITY_TYPE,
            relatedId: 'opp-own',
        );
        $deletedOwnRelatedNote = $this->createNoteMock(
            id: 'note-opp-deleted',
            number: 101,
            type: Note::TYPE_CREATE_RELATED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            relatedType: Opportunity::ENTITY_TYPE,
            relatedId: 'opp-deleted',
        );
        $deletedAllRelatedNote = $this->createNoteMock(
            id: 'note-acc-deleted',
            number: 100,
            type: Note::TYPE_RELATE,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            relatedType: Account::ENTITY_TYPE,
            relatedId: 'acc-deleted',
        );
        $missingRepoRelatedNote = $this->createNoteMock(
            id: 'note-unknown-repo',
            number: 99,
            type: Note::TYPE_RELATE,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            relatedType: 'MissingRepoEntity',
            relatedId: 'missing-1',
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with('scopes')
            ->willReturn([
                Account::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
                Email::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => false],
                Opportunity::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
            ]);

        $acl = $this->createMock(Acl::class);
        // Scope-level read is allowed (e.g. own/team for Email & Opportunity), so ignoreRelatedScopeList is empty!
        $acl->method('checkScope')
            ->willReturnCallback(function (string $scope, ?string $action = null): bool {
                if ($scope === GlobalRecordService::SCOPE_NAME) {
                    return true;
                }

                if ($scope === Account::ENTITY_TYPE || $scope === Opportunity::ENTITY_TYPE) {
                    return true;
                }

                if ($scope === Email::ENTITY_TYPE || $scope === 'MissingRepoEntity') {
                    return $action === Table::ACTION_READ;
                }

                return false;
            });
        $acl->method('checkEntityStream')->with($account)->willReturn(true);
        $acl->method('checkEntityRead')
            ->willReturnCallback(
                fn (Entity $entity): bool => $entity === $account || $entity === $allowedOpportunity
            );
        $acl->method('checkReadAll')
            ->willReturnCallback(fn (string $scope): bool => $scope === Account::ENTITY_TYPE);

        $firstBatch = $this->createSthCollectionMock([
            $emailNote1,
            $emailNote2,
            $forbiddenOppNote,
            $allowedOppNote,
            $deletedOwnRelatedNote,
            $deletedAllRelatedNote,
            $missingRepoRelatedNote,
        ]);
        $emptyBatch = $this->createSthCollectionMock([]);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')
            ->willReturnOnConsecutiveCalls($firstBatch, $emptyBatch);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $batchQueries = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [Note::class, $noteRepo],
            ]);
        $this->configureEntityBatchRepositories(
            $entityManager,
            [
                Account::ENTITY_TYPE => ['acc-1' => $account],
                Email::ENTITY_TYPE => ['email-secret' => $forbiddenEmail],
                Opportunity::ENTITY_TYPE => [
                    'opp-secret' => $forbiddenOpportunity,
                    'opp-own' => $allowedOpportunity,
                ],
            ],
            $batchQueries,
        );
        $entityManager->method('getEntityById')
            ->willReturnCallback(function (string $entityType, string $id) use ($account): Entity {
                if ($entityType === Account::ENTITY_TYPE && $id === 'acc-1') {
                    return $account;
                }

                $this->fail("Unexpected unbatched getEntityById for related entity '$entityType:$id'.");
            });
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = new GlobalRecordService(
            acl: $acl,
            user: $user,
            metadata: $metadata,
            entityManager: $entityManager,
            queryHelper: $queryHelper,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
        );

        $result = $service->find(SearchParams::create()->withMaxSize(10));

        // Only allowed Opportunity note and deleted Account-related (read=all) note remain.
        $returnedNotes = iterator_to_array($result->getCollection());
        $this->assertSame([$allowedOppNote, $deletedAllRelatedNote], $returnedNotes);

        // Batch prefetch + per-request cache must deduplicate the 2 notes referencing Email/email-secret to 1 lookup.
        $this->assertSame([['email-secret']], $batchQueries[Email::ENTITY_TYPE] ?? []);
        // All 3 Opportunity related IDs must be prefetched in 1 batched query.
        $this->assertCount(1, $batchQueries[Opportunity::ENTITY_TYPE] ?? []);
        $this->assertEqualsCanonicalizing(
            ['opp-secret', 'opp-own', 'opp-deleted'],
            $batchQueries[Opportunity::ENTITY_TYPE][0],
        );
        // Missing repository must fail closed before any DB lookup.
        $this->assertArrayNotHasKey('MissingRepoEntity', $batchQueries);
    }

    public function testGlobalRecordServiceCheckAccessHandlesNotImplementedCleanly(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);
        $badScopeNote = $this->createNoteMock('note-bad-scope', 10, parentType: 'UnknownScope', parentId: 'u-1');

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes')->willReturn([]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->willReturnCallback(function (string $scope, ?string $action = null): bool {
                if ($scope === GlobalRecordService::SCOPE_NAME) {
                    return true;
                }

                throw new NotImplemented("Not implemented for $scope");
            });

        $firstBatch = $this->createSthCollectionMock([$badScopeNote]);
        $emptyBatch = $this->createSthCollectionMock([]);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')
            ->willReturnOnConsecutiveCalls($firstBatch, $emptyBatch);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [Note::class, $noteRepo],
            ]);
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = new GlobalRecordService(
            acl: $acl,
            user: $user,
            metadata: $metadata,
            entityManager: $entityManager,
            queryHelper: $queryHelper,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
        );

        $result = $service->find(SearchParams::create()->withMaxSize(10));

        $this->assertCount(0, iterator_to_array($result->getCollection()));
    }

    public function testUserRecordServiceDeniesParentWithStreamAllowedButReadDeniedInFindAndFindOwn(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: true);

        $streamOnlyAccount = $this->createMock(Entity::class);
        $streamOnlyAccount->method('getId')->willReturn('acc-stream-only');
        $streamOnlyAccount->method('getEntityType')->willReturn(Account::ENTITY_TYPE);

        $note = $this->createNoteMock(
            id: 'note-stream-only',
            number: 50,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-stream-only',
        );

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $sthFind = $this->createSthCollectionMock([$note]);
        $sthFindOwn = $this->createSthCollectionMock([$note]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')
            ->willReturnOnConsecutiveCalls($sthFind, $sthFindOwn);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->willReturnCallback(fn (): EntityCollection => new EntityCollection([$note], Note::ENTITY_TYPE));
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $this->configureEntityBatchRepositories($entityManager, [
            Account::ENTITY_TYPE => ['acc-stream-only' => $streamOnlyAccount],
        ]);
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $accountReadChecks = 0;
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        // Simulate Note\AccessChecker::checkEntityRead returning true because stream=true on parent,
        // while checkEntityRead($streamOnlyAccount) is FALSE!
        $acl->method('checkEntityStream')->with($streamOnlyAccount)->willReturn(true);
        $acl->method('checkEntityRead')
            ->willReturnCallback(function (Entity $entity) use ($targetUser, $streamOnlyAccount, $note, &$accountReadChecks): bool {
                if ($entity === $targetUser || $entity === $note) {
                    return true;
                }

                if ($entity === $streamOnlyAccount) {
                    $accountReadChecks++;

                    return false;
                }

                return false;
            });

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $findResult = $service->find('target-1', SearchParams::create()->withMaxSize(10));
        $this->assertCount(0, iterator_to_array($findResult->getCollection()), 'find() must deny parent when read=false.');

        $findOwnResult = $service->findOwn('target-1', SearchParams::create()->withMaxSize(10));
        $this->assertCount(0, iterator_to_array($findOwnResult->getCollection()), 'findOwn() must deny parent when read=false.');
        $this->assertSame(2, $accountReadChecks, 'Both find() and findOwn() must evaluate checkEntityRead on the loaded parent.');
    }

    public function testUserRecordServiceParentCacheDoesNotBypassRelatedRecordAclOnSameParent(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: true);

        $publicAccount = $this->createMock(Entity::class);
        $publicAccount->method('getId')->willReturn('public-1');
        $publicAccount->method('getEntityType')->willReturn(Account::ENTITY_TYPE);

        $plainNote = $this->createNoteMock(
            id: 'note-plain',
            number: 100,
            parentType: Account::ENTITY_TYPE,
            parentId: 'public-1',
            relatedType: null,
            relatedId: null,
        );
        $forbiddenRelatedNote = $this->createNoteMock(
            id: 'note-secret-email',
            number: 99,
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'public-1',
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'email-secret',
        );

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $sthCollection = $this->createSthCollectionMock([$plainNote, $forbiddenRelatedNote]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthCollection)
            ->willReturn(new EntityCollection([$plainNote, $forbiddenRelatedNote], Note::ENTITY_TYPE));
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $secretEmail = $this->createMock(Entity::class);
        $secretEmail->method('getId')->willReturn('email-secret');
        $secretEmail->method('getEntityType')->willReturn(Email::ENTITY_TYPE);

        $batchQueries = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $this->configureEntityBatchRepositories(
            $entityManager,
            [
                Account::ENTITY_TYPE => ['public-1' => $publicAccount],
                Email::ENTITY_TYPE => ['email-secret' => $secretEmail],
            ],
            $batchQueries,
        );
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('checkEntityStream')->with($publicAccount)->willReturn(true);
        $acl->method('checkEntityRead')
            ->willReturnCallback(function (Entity $entity) use (
                $targetUser,
                $publicAccount,
                $secretEmail,
            ): bool {
                if ($entity === $targetUser || $entity === $publicAccount) {
                    return true;
                }

                if ($entity === $secretEmail) {
                    return false;
                }

                return false;
            });

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->find('target-1', SearchParams::create()->withMaxSize(10));

        // Parent lookup is cached across both notes, and the second note with relatedId checks Email/email-secret and is denied.
        $this->assertSame([['public-1']], $batchQueries[Account::ENTITY_TYPE] ?? []);
        $this->assertSame([['email-secret']], $batchQueries[Email::ENTITY_TYPE] ?? []);
        $this->assertSame([$plainNote], iterator_to_array($result->getCollection()));
    }

    public function testUserRecordServiceRelatedAccessFailsClosedOnDeletedMissingRepoNotImplementedAndCaches(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: true);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn(Account::ENTITY_TYPE);

        $allowedOpp = $this->createMock(Entity::class);
        $allowedOpp->method('getId')->willReturn('opp-ok');
        $allowedOpp->method('getEntityType')->willReturn(Opportunity::ENTITY_TYPE);

        // 1. Deleted Email (read=own -> checkReadAll=false -> DENIED)
        $deletedEmailNote = $this->createNoteMock(
            'n-del-email',
            100,
            Note::TYPE_EMAIL_RECEIVED,
            Account::ENTITY_TYPE,
            'acc-1',
            Email::ENTITY_TYPE,
            'email-deleted',
        );
        // 2. Deleted Lead (read=all -> checkReadAll=true -> ALLOWED)
        $deletedLeadNote = $this->createNoteMock(
            'n-del-lead',
            99,
            Note::TYPE_CREATE_RELATED,
            Account::ENTITY_TYPE,
            'acc-1',
            Lead::ENTITY_TYPE,
            'lead-deleted',
        );
        // 3. Missing repository on relatedType -> DENIED without getEntityById
        $missingRepoNote = $this->createNoteMock(
            'n-missing-repo',
            98,
            Note::TYPE_CREATE_RELATED,
            Account::ENTITY_TYPE,
            'acc-1',
            'GhostScope',
            'ghost-1',
        );
        // 4. NotImplemented scope on relatedType -> DENIED cleanly
        $notImplNote = $this->createNoteMock(
            'n-not-impl',
            97,
            Note::TYPE_CREATE_RELATED,
            Account::ENTITY_TYPE,
            'acc-1',
            'UnsupportedScope',
            'unsup-1',
        );
        // 5 & 6. Two notes referencing the SAME allowed Opportunity -> cached (only 1 DB load!)
        $oppNote1 = $this->createNoteMock(
            'n-opp-1',
            96,
            Note::TYPE_CREATE_RELATED,
            Account::ENTITY_TYPE,
            'acc-1',
            Opportunity::ENTITY_TYPE,
            'opp-ok',
        );
        $oppNote2 = $this->createNoteMock(
            'n-opp-2',
            95,
            Note::TYPE_CREATE_RELATED,
            Account::ENTITY_TYPE,
            'acc-1',
            Opportunity::ENTITY_TYPE,
            'opp-ok',
        );
        // 7. Reversed order plain note AFTER denied related notes on SAME parent -> MUST still be allowed (no parent cache poisoning!)
        $plainNoteAfter = $this->createNoteMock(
            'n-plain-after',
            94,
            Note::TYPE_POST,
            Account::ENTITY_TYPE,
            'acc-1',
            null,
            null,
        );

        $allNotes = [
            $deletedEmailNote,
            $deletedLeadNote,
            $missingRepoNote,
            $notImplNote,
            $oppNote1,
            $oppNote2,
            $plainNoteAfter,
        ];

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $sthCollection = $this->createSthCollectionMock($allNotes);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthCollection)
            ->willReturn(new EntityCollection($allNotes, Note::ENTITY_TYPE));
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $batchQueries = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $this->configureEntityBatchRepositories(
            $entityManager,
            [
                Account::ENTITY_TYPE => ['acc-1' => $account],
                Email::ENTITY_TYPE => [],
                Lead::ENTITY_TYPE => [],
                Opportunity::ENTITY_TYPE => ['opp-ok' => $allowedOpp],
            ],
            $batchQueries,
        );
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->willReturnCallback(function (string $scope): bool {
                if ($scope === 'UnsupportedScope') {
                    throw new NotImplemented();
                }

                return true;
            });
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('checkEntityStream')->with($account)->willReturn(true);
        $acl->method('checkEntityRead')
            ->willReturnCallback(
                fn (Entity $e): bool => $e === $targetUser || $e === $account || $e === $allowedOpp
            );
        $acl->method('checkReadAll')
            ->willReturnCallback(fn (string $scope): bool => $scope === Lead::ENTITY_TYPE);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->find('target-1', SearchParams::create()->withMaxSize(20));

        $this->assertArrayNotHasKey('GhostScope', $batchQueries, 'Must not query relatedType without repository.');
        $this->assertArrayNotHasKey('UnsupportedScope', $batchQueries, 'Must not query NotImplemented scope.');
        $this->assertSame([['opp-ok']], $batchQueries[Opportunity::ENTITY_TYPE] ?? [], 'Related entity batch-prefetch + ACL cache must deduplicate repeated lookups.');
        $this->assertSame(
            [$deletedLeadNote, $oppNote1, $oppNote2, $plainNoteAfter],
            iterator_to_array($result->getCollection()),
        );
    }

    public function testGlobalRecordServiceFilterChecksParentBeforeRelatedAndPopulatesIgnoreListWithoutRelatedQueries(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);

        $deniedAccount = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-secret');
        $allowedAccount = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-ok');

        // Batch 1: 2 notes on denied Account/acc-secret referencing Emails (maxSize=1 -> subList count=2 >= maxSize+1 triggers batch 2)
        $deniedNote1 = $this->createNoteMock(
            'g-forb-1',
            100,
            Note::TYPE_EMAIL_RECEIVED,
            Account::ENTITY_TYPE,
            'acc-secret',
            Email::ENTITY_TYPE,
            'email-1',
        );
        $deniedNote2 = $this->createNoteMock(
            'g-forb-2',
            99,
            Note::TYPE_EMAIL_RECEIVED,
            Account::ENTITY_TYPE,
            'acc-secret',
            Email::ENTITY_TYPE,
            'email-2',
        );
        // Batch 2: 1 allowed note on Account/acc-ok
        $okNote = $this->createNoteMock(
            'g-ok-1',
            50,
            Note::TYPE_POST,
            Account::ENTITY_TYPE,
            'acc-ok',
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with('scopes')
            ->willReturn([
                Account::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
                Email::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => false],
            ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')
            ->willReturnCallback(fn (Entity $e): bool => $e === $allowedAccount);
        $acl->method('checkEntityStream')
            ->willReturnCallback(fn (Entity $e): bool => $e === $allowedAccount);

        $sth1 = $this->createSthCollectionMock([$deniedNote1, $deniedNote2]);
        $sth2 = $this->createSthCollectionMock([$okNote]);
        $sth3 = $this->createSthCollectionMock([]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturnOnConsecutiveCalls($sth1, $sth2, $sth3);

        /** @var Union[] $capturedUnions */
        $capturedUnions = [];
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')
            ->willReturnCallback(function (Union $u) use (&$capturedUnions): string {
                $capturedUnions[] = $u;

                return 'SELECT ' . count($capturedUnions);
            });

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $batchQueries = [];
        $entityManager = $this->createMock(EntityManager::class);
        $this->configureEntityBatchRepositories(
            $entityManager,
            [
                Account::ENTITY_TYPE => [
                    'acc-secret' => $deniedAccount,
                    'acc-ok' => $allowedAccount,
                ],
                Email::ENTITY_TYPE => [],
            ],
            $batchQueries,
        );
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = new GlobalRecordService(
            acl: $acl,
            user: $user,
            metadata: $metadata,
            entityManager: $entityManager,
            queryHelper: $queryHelper,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
        );

        $result = $service->find(SearchParams::create()->withMaxSize(1));

        // 1. ZERO Email DB lookups for notes belonging to denied parent acc-secret.
        $this->assertArrayNotHasKey(Email::ENTITY_TYPE, $batchQueries);
        $this->assertSame([['acc-secret'], ['acc-ok']], $batchQueries[Account::ENTITY_TYPE] ?? []);
        $this->assertSame([$okNote], iterator_to_array($result->getCollection()));

        // 2. Denied parent acc-secret was populated into $ignoreList and excluded in batch 2 SQL!
        $this->assertCount(3, $capturedUnions);
        /** @var Select[] $secondQueries */
        $secondQueries = $capturedUnions[1]->getRaw()['queries'] ?? [];
        $this->assertNotEmpty($secondQueries);
        $secondWhereJson = json_encode($secondQueries[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($secondWhereJson);
        $this->assertStringContainsString('acc-secret', $secondWhereJson);
    }

    public function testUserRecordServiceDynamicBatchSizeAccountsForOffsetAndUnboundedMaxSize(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);

        $sthEmpty1 = $this->createSthCollectionMock([]);
        $sthEmpty2 = $this->createSthCollectionMock([]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')
            ->willReturnOnConsecutiveCalls($sthEmpty1, $sthEmpty2);

        /** @var Union[] $capturedUnions */
        $capturedUnions = [];
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')
            ->willReturnCallback(function (Union $u) use (&$capturedUnions): string {
                $capturedUnions[] = $u;

                return 'SELECT 1';
            });

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->willReturnCallback(fn (): EntityCollection => new EntityCollection([], Note::ENTITY_TYPE));
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->with($caller, Permission::USER)->willReturn(true);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        // 1. offset=60, maxSize=20 => needed=81 => batchSize MUST be 81, not 21.
        $service->findOwn('caller-1', SearchParams::create()->withOffset(60)->withMaxSize(20));

        // 2. maxSize=null => unbounded batchSize MUST be 200.
        $service->findOwn('caller-1', SearchParams::create()->withOffset(0)->withMaxSize(null));

        $this->assertCount(2, $capturedUnions);
        $this->assertSame(81, $capturedUnions[0]->getRaw()['limit'] ?? null);
        $this->assertSame(200, $capturedUnions[1]->getRaw()['limit'] ?? null);
    }

    public function testUserRecordServiceDeduplicatesUnionAllNotesAndHandlesNullNumberSafely(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);

        // Duplicate note ID across UNION ALL + a note whose number is null (throws TypeError on getNumber / null in get('number')).
        $note1a = $this->createNoteMock('note-dup', 100);
        $note1b = $this->createNoteMock('note-dup', 100);

        $nullNumberNote = $this->createMock(Note::class);
        $nullNumberNote->method('getId')->willReturn('note-null-num');
        $nullNumberNote->method('has')->with(Note::FIELD_NUMBER)->willReturn(true);
        $nullNumberNote->method('get')->with(Note::FIELD_NUMBER)->willReturn(null);
        $nullNumberNote->method('getNumber')->willThrowException(new TypeError('Return value must be of type int, null returned'));
        $nullNumberNote->method('getType')->willReturn(Note::TYPE_POST);
        $nullNumberNote->method('getParentType')->willReturn(null);
        $nullNumberNote->method('getParentId')->willReturn(null);
        $nullNumberNote->method('getRelatedType')->willReturn(null);
        $nullNumberNote->method('getRelatedId')->willReturn(null);

        // Fill batch to 20 rows (ACCESS_CHECK_MIN_BATCH_SIZE) with forbidden notes to trigger cursor advance to batch 2,
        // proving nullNumberNote did NOT corrupt $minNumber from 80 to null.
        $batch1 = [$note1a, $note1b, $nullNumberNote];
        for ($i = 0; $i < 17; $i++) {
            $batch1[] = $this->createNoteMock('forb-' . $i, 99 - $i);
        }

        $batch2Note = $this->createNoteMock('note-batch-2', 50);
        $batch2 = [$batch2Note];

        $sth1 = $this->createSthCollectionMock($batch1);
        $sth2 = $this->createSthCollectionMock($batch2);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturnOnConsecutiveCalls($sth1, $sth2);

        /** @var Union[] $capturedUnions */
        $capturedUnions = [];
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')
            ->willReturnCallback(function (Union $u) use (&$capturedUnions): string {
                $capturedUnions[] = $u;

                return 'SELECT ' . count($capturedUnions);
            });

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->willReturnCallback(
                fn (SthCollection $sth): EntityCollection => $sth === $sth1
                    ? new EntityCollection($batch1, Note::ENTITY_TYPE)
                    : new EntityCollection($batch2, Note::ENTITY_TYPE)
            );
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $dupCheckCount = 0;
        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->with($caller, Permission::USER)->willReturn(true);
        $acl->method('checkEntityRead')
            ->willReturnCallback(function (Entity $e) use ($note1a, $note1b, $nullNumberNote, $batch2Note, &$dupCheckCount): bool {
                if ($e === $note1a || $e === $note1b) {
                    $dupCheckCount++;

                    return true;
                }

                return $e === $nullNumberNote || $e === $batch2Note;
            });

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->findOwn('caller-1', SearchParams::create()->withMaxSize(10));

        // 1. Duplicate note-dup checked once and returned once; nullNumberNote & batch2Note both preserved.
        $this->assertSame(1, $dupCheckCount);
        $this->assertSame([$note1a, $nullNumberNote, $batch2Note], iterator_to_array($result->getCollection()));

        // 2. Second batch advanced cursor with number < 83 (99 - 16), NOT corrupted to null.
        $this->assertCount(2, $capturedUnions);
        /** @var Select[] $secondQueries */
        $secondQueries = $capturedUnions[1]->getRaw()['queries'] ?? [];
        $this->assertNotEmpty($secondQueries);
        $secondWhereJson = json_encode($secondQueries[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($secondWhereJson);
        $this->assertStringContainsString('"number<":83', $secondWhereJson);
    }

    public function testUserRecordServiceFindOwnWithRealQueryHelperPreservesParentlessPosts(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: false);

        $parentlessPost = $this->createNoteMock(
            id: 'post-parentless-1',
            number: 42,
            type: Note::TYPE_POST,
            parentType: null,
            parentId: null,
            relatedType: null,
            relatedId: null,
        );

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $sthCollection = $this->createSthCollectionMock([$parentlessPost]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $capturedUnion = null;
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')
            ->willReturnCallback(function (Union $u) use (&$capturedUnion): string {
                $capturedUnion = $u;

                return 'SELECT 1';
            });

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthCollection)
            ->willReturn(new EntityCollection([$parentlessPost], Note::ENTITY_TYPE));
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('checkEntityRead')
            ->willReturnCallback(fn (Entity $e): bool => $e === $targetUser || $e === $parentlessPost);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);
        $helper->method('getOnlyTeamEntityTypeList')->with($caller)->willReturn([Opportunity::ENTITY_TYPE]);
        $helper->method('getOnlyOwnEntityTypeList')->with($caller)->willReturn([Email::ENTITY_TYPE]);

        // Use a REAL QueryHelper instance to verify SQL generation preserves parentless Posts.
        $realQueryHelper = new QueryHelper(
            entityManager: $entityManager,
            selectBuilderFactory: $this->createMock(SelectBuilderFactory::class),
            aclManager: $this->createMock(AclManager::class),
            helper: $helper,
            scanner: $this->createMock(Scanner::class),
        );

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $realQueryHelper,
        );

        $result = $service->findOwn('target-1', SearchParams::create()->withMaxSize(10));

        $this->assertInstanceOf(Union::class, $capturedUnion);
        /** @var Select[] $subQueries */
        $subQueries = $capturedUnion->getRaw()['queries'] ?? [];
        // Real QueryHelper::buildAccessQueries emits 3 branches: all (incl. relatedId=null), team, own.
        $this->assertCount(3, $subQueries);

        $allBranchWhereJson = json_encode($subQueries[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($allBranchWhereJson);
        $this->assertStringContainsString('"createdById":"target-1"', $allBranchWhereJson);
        $this->assertStringContainsString('"relatedId=":null', $allBranchWhereJson);
        // Must NOT restrict parentType in the relatedId=null branch (so parentless Posts match).
        $this->assertStringNotContainsString('parentType!=', $allBranchWhereJson);

        $this->assertSame([$parentlessPost], iterator_to_array($result->getCollection()));
    }

    public function testUserRecordServiceFindCrossUserNonAdminTargetPreservesTargetAccessQueriesAndEnforcesCallerAcl(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: false);

        $allowedAccount = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-ok');
        $deniedAccount = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-denied');
        $deniedEmail = $this->createEntityMock(Email::ENTITY_TYPE, 'email-denied');

        $allowedNote = $this->createNoteMock(
            id: 'note-ok',
            number: 100,
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-ok',
        );
        $deniedParentNote = $this->createNoteMock(
            id: 'note-denied-parent',
            number: 99,
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-denied',
        );
        $deniedRelatedNote = $this->createNoteMock(
            id: 'note-denied-related',
            number: 98,
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-ok',
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'email-denied',
        );

        $allNotes = [$allowedNote, $deniedParentNote, $deniedRelatedNote];

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $sthCollection = $this->createSthCollectionMock($allNotes);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $capturedUnion = null;
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')
            ->willReturnCallback(function (Union $u) use (&$capturedUnion): string {
                $capturedUnion = $u;

                return 'SELECT 1';
            });

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthCollection)
            ->willReturn(new EntityCollection($allNotes, Note::ENTITY_TYPE));
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $this->configureEntityBatchRepositories($entityManager, [
            Account::ENTITY_TYPE => [
                'acc-ok' => $allowedAccount,
                'acc-denied' => $deniedAccount,
            ],
            Email::ENTITY_TYPE => [
                'email-denied' => $deniedEmail,
            ],
        ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('checkEntityStream')
            ->willReturnCallback(fn (Entity $e): bool => $e === $allowedAccount);
        $acl->method('checkEntityRead')
            ->willReturnCallback(fn (Entity $e): bool => $e === $targetUser || $e === $allowedAccount);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);
        $helper->method('getOnlyTeamEntityTypeList')->willReturn([]);
        $helper->method('getOnlyOwnEntityTypeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->expects($this->never())->method('buildAccessQueries');
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $noteAccessControlUsers = [];
        $noteAccessControl = $this->createMock(NoteAccessControl::class);
        $noteAccessControl->expects($this->once())
            ->method('applyList')
            ->willReturnCallback(function (iterable $notes, User $u) use (&$noteAccessControlUsers): void {
                foreach ($notes as $ignored) {
                    $noteAccessControlUsers[] = $u;
                }
            });

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            noteAccessControl: $noteAccessControl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->find('target-1', SearchParams::create()->withMaxSize(20));

        // 1. Both regular and super subscription queries emit partitioned non-empty SQL queries (1 each when all-all).
        $this->assertInstanceOf(Union::class, $capturedUnion);
        /** @var Select[] $subQueries */
        $subQueries = $capturedUnion->getRaw()['queries'] ?? [];
        $this->assertCount(4, $subQueries);

        $regularRaw = $subQueries[0]->getRaw();
        $regularJoinsJson = json_encode($regularRaw['joins'] ?? []);
        $regularWhereJson = json_encode($regularRaw['whereClause'] ?? []);
        $this->assertIsString($regularJoinsJson);
        $this->assertIsString($regularWhereJson);
        $this->assertStringContainsString('StreamSubscription', $regularJoinsJson);
        $this->assertStringContainsString('"subscription"', $regularJoinsJson);
        $this->assertStringContainsString('"subscription.userId":"target-1"', $regularJoinsJson);
        $this->assertStringContainsString('"entityType:":"parentType"', $regularJoinsJson);
        $this->assertStringContainsString('"entityId:":"parentId"', $regularJoinsJson);
        $this->assertStringContainsString('"relatedId!=":null', $regularWhereJson);
        $this->assertStringContainsString('"relatedType!="', $regularWhereJson);
        $this->assertStringContainsString('"relatedId=":null', $regularWhereJson);
        $this->assertStringNotContainsString('"parentType!="', $regularWhereJson);

        $superRaw = $subQueries[1]->getRaw();
        $superJoins = $superRaw['joins'] ?? [];
        $superWhereJson = json_encode($superRaw['whereClause'] ?? []);
        $this->assertIsString($superWhereJson);
        $this->assertIsArray($superJoins);
        $this->assertCount(3, $superJoins);
        $this->assertSame('createdBy', $superJoins[0][0] ?? null);
        $this->assertSame(StreamSubscription::ENTITY_TYPE, $superJoins[1][0] ?? null);
        $this->assertSame('subscription', $superJoins[1][1] ?? null);
        $this->assertSame(
            [
                'entityType' => Account::ENTITY_TYPE,
                'entityId:' => 'superParentId',
                'subscription.userId' => 'target-1',
            ],
            $superJoins[1][2] ?? null,
        );
        $this->assertSame(StreamSubscription::ENTITY_TYPE, $superJoins[2][0] ?? null);
        $this->assertSame('subscriptionExclude', $superJoins[2][1] ?? null);
        $this->assertSame(
            [
                'entityType:' => 'parentType',
                'entityId:' => 'parentId',
                'subscriptionExclude.userId' => 'target-1',
            ],
            $superJoins[2][2] ?? null,
        );
        $this->assertSame(JoinType::left, $superJoins[2][3]['type'] ?? null);
        $this->assertStringContainsString('"superParentType":"Account"', $superWhereJson);
        $this->assertStringContainsString('"subscriptionExclude.id":null', $superWhereJson);
        $this->assertStringContainsString('"parentType!="', $superWhereJson);

        // 2. PHP access check STILL enforces caller's ACL on parent & related entities, and NoteAccessControl uses caller.
        $this->assertSame([$allowedNote], iterator_to_array($result->getCollection()));
        $this->assertSame([$caller], $noteAccessControlUsers);
    }

    public function testUserRecordServiceBatchPrefetchesParentsAndRelatedEntitiesInSingleQueryPerType(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: true);

        $accounts = [];
        for ($i = 1; $i <= 5; $i++) {
            $accounts["acc-$i"] = $this->createEntityMock(Account::ENTITY_TYPE, "acc-$i");
        }

        $opportunities = [];
        for ($i = 1; $i <= 4; $i++) {
            $opportunities["opp-$i"] = $this->createEntityMock(Opportunity::ENTITY_TYPE, "opp-$i");
        }

        // 10 notes across 5 distinct Accounts (2 notes each) and 4 distinct Opportunities (some denied).
        $notes = [];
        for ($i = 0; $i < 10; $i++) {
            $accId = 'acc-' . (($i % 5) + 1);
            $oppId = ($i < 8) ? ('opp-' . (($i % 4) + 1)) : null;
            $notes[] = $this->createNoteMock(
                id: "n-$i",
                number: 100 - $i,
                type: $oppId !== null ? Note::TYPE_CREATE_RELATED : Note::TYPE_POST,
                parentType: Account::ENTITY_TYPE,
                parentId: $accId,
                relatedType: $oppId !== null ? Opportunity::ENTITY_TYPE : null,
                relatedId: $oppId,
            );
        }

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $sthCollection = $this->createSthCollectionMock($notes);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthCollection)
            ->willReturn(new EntityCollection($notes, Note::ENTITY_TYPE));
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $batchQueries = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $entityManager->expects($this->never())->method('getEntityById');
        $this->configureEntityBatchRepositories(
            $entityManager,
            [
                Account::ENTITY_TYPE => $accounts,
                Opportunity::ENTITY_TYPE => $opportunities,
            ],
            $batchQueries,
        );
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        // Allow acc-1, acc-2, acc-3; deny acc-4, acc-5. Allow opp-1, opp-2; deny opp-3, opp-4.
        $acl->method('checkEntityStream')
            ->willReturnCallback(fn (Entity $e): bool => in_array($e->getId(), ['acc-1', 'acc-2', 'acc-3'], true));
        $acl->method('checkEntityRead')
            ->willReturnCallback(
                fn (Entity $e): bool => $e === $targetUser ||
                    in_array($e->getId(), ['acc-1', 'acc-2', 'acc-3', 'opp-1', 'opp-2'], true)
            );

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->find('target-1', SearchParams::create()->withMaxSize(20));

        // 1. ONLY 1 batched WHERE id IN (...) query for Account (all 5 IDs) and 1 for Opportunity (all 4 IDs).
        $this->assertCount(1, $batchQueries[Account::ENTITY_TYPE] ?? []);
        $this->assertEqualsCanonicalizing(
            ['acc-1', 'acc-2', 'acc-3', 'acc-4', 'acc-5'],
            $batchQueries[Account::ENTITY_TYPE][0],
        );
        $this->assertCount(1, $batchQueries[Opportunity::ENTITY_TYPE] ?? []);
        $this->assertEqualsCanonicalizing(
            ['opp-1', 'opp-2', 'opp-3', 'opp-4'],
            $batchQueries[Opportunity::ENTITY_TYPE][0],
        );

        // 2. Exact allowed notes:
        // n-0 (acc-1, opp-1) OK, n-1 (acc-2, opp-2) OK, n-5 (acc-1, opp-2) OK
        // n-2 (acc-3, opp-3) denied opp, n-3/4 denied acc, n-6 (acc-2, opp-3) denied opp,
        // n-7 (acc-3, opp-4) denied opp, n-8 (acc-4) denied acc, n-9 (acc-5) denied acc.
        $returnedIds = array_map(fn (Note $n): string => $n->getId(), iterator_to_array($result->getCollection()));
        $this->assertSame(['n-0', 'n-1', 'n-5'], $returnedIds);
    }

    public function testUserRecordServiceEscalatesBatchSizeOnLowYieldBatchesUpToMax(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);

        // Build 5 batches sized 21, 42, 84, 168, 200 to verify exponential doubling capped at 200.
        $makeDeniedBatch = function (string $prefix, int $count, int &$number): array {
            $list = [];
            for ($i = 0; $i < $count; $i++) {
                $list[] = $this->createNoteMock("$prefix-$i", $number--);
            }

            return $list;
        };

        $num = 1000;
        $b1 = $makeDeniedBatch('b1', 21, $num);
        $b2 = $makeDeniedBatch('b2', 42, $num);
        $b3 = $makeDeniedBatch('b3', 84, $num);
        $b4 = $makeDeniedBatch('b4', 168, $num);
        $allowedNotes = [];
        for ($i = 0; $i < 21; $i++) {
            $allowedNotes[] = $this->createNoteMock("ok-$i", $num--);
        }
        $b5 = $allowedNotes;

        $batches = [$b1, $b2, $b3, $b4, $b5];
        $sths = array_map(fn (array $b): SthCollection => $this->createSthCollectionMock($b), $batches);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturnOnConsecutiveCalls(...$sths);

        /** @var Union[] $capturedUnions */
        $capturedUnions = [];
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')
            ->willReturnCallback(function (Union $u) use (&$capturedUnions): string {
                $capturedUnions[] = $u;

                return 'SELECT ' . count($capturedUnions);
            });

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->willReturnCallback(function (SthCollection $sth) use ($sths, $batches): EntityCollection {
                foreach ($sths as $idx => $expectedSth) {
                    if ($sth === $expectedSth) {
                        return new EntityCollection($batches[$idx], Note::ENTITY_TYPE);
                    }
                }

                return new EntityCollection([], Note::ENTITY_TYPE);
            });
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([[Note::class, $noteRepo]]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->with($caller, Permission::USER)->willReturn(true);
        $acl->method('checkEntityRead')
            ->willReturnCallback(fn (Entity $e): bool => str_starts_with($e->getId(), 'ok-'));

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->findOwn('caller-1', SearchParams::create()->withOffset(0)->withMaxSize(20));

        $limits = array_map(fn (Union $u): mixed => $u->getRaw()['limit'] ?? null, $capturedUnions);
        $this->assertSame([21, 42, 84, 168, 200], $limits);
        $this->assertCount(20, iterator_to_array($result->getCollection()));
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
    }

    public function testUserRecordServiceOffsetSkipsDiscardedNotesAndPreservesHasMore(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);

        // 8 allowed notes interleaved with 4 denied notes; offset=5, maxSize=2 -> expect ok-5, ok-6 with HAS_MORE.
        $notes = [];
        $num = 100;
        for ($i = 0; $i < 8; $i++) {
            $notes[] = $this->createNoteMock("ok-$i", $num--);
            if ($i % 2 === 0) {
                $notes[] = $this->createNoteMock("denied-$i", $num--);
            }
        }

        $sthCollection = $this->createSthCollectionMock($notes);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthCollection)
            ->willReturn(new EntityCollection($notes, Note::ENTITY_TYPE));
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([[Note::class, $noteRepo]]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->with($caller, Permission::USER)->willReturn(true);
        $acl->method('checkEntityRead')
            ->willReturnCallback(fn (Entity $e): bool => str_starts_with($e->getId(), 'ok-'));

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });

        $appliedIds = [];
        $noteAccessControl = $this->createMock(NoteAccessControl::class);
        $noteAccessControl->expects($this->once())
            ->method('applyList')
            ->willReturnCallback(function (iterable $notes) use (&$appliedIds): void {
                foreach ($notes as $note) {
                    $appliedIds[] = $note->getId();
                }
            });

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            noteAccessControl: $noteAccessControl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->findOwn('caller-1', SearchParams::create()->withOffset(5)->withMaxSize(2));

        $returnedIds = array_map(fn (Note $n): string => $n->getId(), iterator_to_array($result->getCollection()));
        $this->assertSame(['ok-5', 'ok-6'], $returnedIds);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
        // Only the 3 page+hasMore notes (ok-5, ok-6, ok-7) were prepared, never the 5 skipped offset notes.
        $this->assertSame(['ok-5', 'ok-6', 'ok-7'], $appliedIds);
    }

    public function testUserRecordServiceRejectsExcessiveOffsetWithBadRequest(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: false);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->expects($this->never())->method('findBySql');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->willReturn(true);
        $acl->method('checkEntityRead')->with($targetUser)->willReturn(true);

        $helper = $this->createMock(Helper::class);
        $helper->expects($this->never())->method('getIgnoreScopeList');

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
        );

        try {
            $service->find('target-1', SearchParams::create()->withOffset(5001)->withMaxSize(20));
            $this->fail('Expected BadRequest for excessive offset in find().');
        } catch (BadRequest $e) {
            $this->assertStringContainsString('Offset is too large', $e->getMessage());
        }

        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('Offset is too large');

        $service->findOwn('caller-1', SearchParams::create()->withOffset(5001)->withMaxSize(20));
    }

    public function testUserRecordServiceAppliesIgnoreParentWhereOnlyToParentQueriesAndHoistsIgnoreClauses(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: true);

        $secretAccount = $this->createEntityMock(Account::ENTITY_TYPE, 'secret-1');
        $publicAccount = $this->createEntityMock(Account::ENTITY_TYPE, 'public-1');

        // Batch 1: 20 denied notes on Account/secret-1; Batch 2: 1 allowed note on Account/public-1.
        $batch1 = [];
        for ($i = 0; $i < 20; $i++) {
            $batch1[] = $this->createNoteMock("denied-$i", 200 - $i, parentType: Account::ENTITY_TYPE, parentId: 'secret-1');
        }
        $allowedNote = $this->createNoteMock('ok-1', 100, parentType: Account::ENTITY_TYPE, parentId: 'public-1');
        $batch2 = [$allowedNote];

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $sth1 = $this->createSthCollectionMock($batch1);
        $sth2 = $this->createSthCollectionMock($batch2);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturnOnConsecutiveCalls($sth1, $sth2);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->willReturnCallback(
                fn (SthCollection $sth): EntityCollection => $sth === $sth1
                    ? new EntityCollection($batch1, Note::ENTITY_TYPE)
                    : new EntityCollection($batch2, Note::ENTITY_TYPE)
            );
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $this->configureEntityBatchRepositories($entityManager, [
            Account::ENTITY_TYPE => [
                'secret-1' => $secretAccount,
                'public-1' => $publicAccount,
            ],
        ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('checkEntityStream')->willReturnCallback(fn (Entity $e): bool => $e === $publicAccount);
        $acl->method('checkEntityRead')->willReturnCallback(fn (Entity $e): bool => $e === $targetUser || $e === $publicAccount);

        $ignoreScopeCalls = 0;
        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')
            ->willReturnCallback(function () use (&$ignoreScopeCalls): array {
                $ignoreScopeCalls++;

                return [Lead::ENTITY_TYPE];
            });

        /** @var array<string, Select[]> $capturedByBranch */
        $capturedByBranch = [
            'sub' => [],
            'super' => [],
            'postedToUser' => [],
            'postedToPortal' => [],
            'postedToTeams' => [],
            'postedByUser' => [],
            'postedToGlobal' => [],
        ];

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(
                function (User $u, SelectBuilder $baseBuilder, array &$queryList, bool $super = false) use (&$capturedByBranch): void {
                    $built = $baseBuilder->build();
                    $capturedByBranch[$super ? 'super' : 'sub'][] = $built;
                    $queryList[] = $built;
                }
            );
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(function (User $u, SelectBuilder $b) use (&$capturedByBranch): Select {
                $built = (clone $b)->build();
                $capturedByBranch['postedToUser'][] = $built;

                return $built;
            });
        $queryHelper->method('buildPostedToPortalQuery')
            ->willReturnCallback(function (User $u, SelectBuilder $b) use (&$capturedByBranch): Select {
                $built = (clone $b)->build();
                $capturedByBranch['postedToPortal'][] = $built;

                return $built;
            });
        $queryHelper->method('buildPostedToTeamsQuery')
            ->willReturnCallback(function (User $u, SelectBuilder $b) use (&$capturedByBranch): Select {
                $built = (clone $b)->build();
                $capturedByBranch['postedToTeams'][] = $built;

                return $built;
            });
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(function (User $u, SelectBuilder $b) use (&$capturedByBranch): Select {
                $built = (clone $b)->build();
                $capturedByBranch['postedByUser'][] = $built;

                return $built;
            });
        $queryHelper->method('buildPostedToGlobalQuery')
            ->willReturnCallback(function (User $u, SelectBuilder $b) use (&$capturedByBranch): Select {
                $built = (clone $b)->build();
                $capturedByBranch['postedToGlobal'][] = $built;

                return $built;
            });

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->find('target-1', SearchParams::create()->withMaxSize(10));

        $this->assertSame([$allowedNote], iterator_to_array($result->getCollection()));

        // 1. Hoisted: across 2 iterations (4 subscription queries), getIgnoreScopeList is called ONLY 4 times total
        //    (2 for caller: parent + related, 2 for target: parent + related), NEVER recomputed per query/iteration.
        $this->assertSame(4, $ignoreScopeCalls);

        // 2. On batch 2 (index 1), $ignoreParentWhere ('secret-1') MUST be on sub & super ONLY.
        foreach (['sub', 'super'] as $parentBranch) {
            $json = json_encode($capturedByBranch[$parentBranch][1]->getRaw()['whereClause'] ?? []);
            $this->assertIsString($json);
            $this->assertStringContainsString('secret-1', $json, "Branch '$parentBranch' must apply ignoreParentWhere.");
        }

        // 3. On batch 2 (index 1), NONE of the 5 parentless PostedTo*/PostedBy* branches may carry $ignoreParentWhere!
        foreach (['postedToUser', 'postedToPortal', 'postedToTeams', 'postedByUser', 'postedToGlobal'] as $postBranch) {
            $json = json_encode($capturedByBranch[$postBranch][1]->getRaw()['whereClause'] ?? []);
            $this->assertIsString($json);
            $this->assertStringNotContainsString('secret-1', $json, "Parentless branch '$postBranch' must NOT carry ignoreParentWhere.");
        }
    }

    public function testUserRecordServiceRejectsAllHalfPopulatedParentAndRelatedTuples(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $halfParentTypeOnly = $this->createNoteMock('n-ptype-only', 100, parentType: Account::ENTITY_TYPE, parentId: null);
        $halfParentIdOnly = $this->createNoteMock('n-pid-only', 99, parentType: null, parentId: 'acc-1');
        $halfRelatedTypeOnly = $this->createNoteMock('n-rtype-only', 98, parentType: null, parentId: null, relatedType: Email::ENTITY_TYPE, relatedId: null);
        $halfRelatedIdOnly = $this->createNoteMock('n-rid-only', 97, parentType: Account::ENTITY_TYPE, parentId: 'acc-1', relatedType: null, relatedId: 'email-1');
        $validNote = $this->createNoteMock('n-valid', 96);

        $allNotes = [$halfParentTypeOnly, $halfParentIdOnly, $halfRelatedTypeOnly, $halfRelatedIdOnly, $validNote];

        $sthCollection = $this->createSthCollectionMock($allNotes);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthCollection)
            ->willReturn(new EntityCollection($allNotes, Note::ENTITY_TYPE));
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([[Note::class, $noteRepo]]);
        $this->configureEntityBatchRepositories($entityManager, [
            Account::ENTITY_TYPE => ['acc-1' => $account],
        ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkUserPermission')->with($caller, Permission::USER)->willReturn(true);
        $acl->method('checkEntityStream')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->findOwn('caller-1', SearchParams::create()->withMaxSize(20));

        $this->assertSame([$validNote], iterator_to_array($result->getCollection()));
    }

    public function testGlobalRecordServiceEffectiveAdminShortCircuitsRelatedAccessWithZeroDbQueries(): void
    {
        $admin = $this->createUserMock('admin-1', isPortal: false, isEffectiveAdmin: true);
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $emailNote = $this->createNoteMock(
            'n-email',
            100,
            Note::TYPE_EMAIL_RECEIVED,
            Account::ENTITY_TYPE,
            'acc-1',
            Email::ENTITY_TYPE,
            'email-1',
        );
        $plainNote = $this->createNoteMock('n-plain', 99, Note::TYPE_POST, Account::ENTITY_TYPE, 'acc-1');
        $ghostRelatedNote = $this->createNoteMock(
            'n-ghost',
            98,
            Note::TYPE_RELATE,
            Account::ENTITY_TYPE,
            'acc-1',
            'GhostRepo',
            'ghost-1',
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with('scopes')
            ->willReturn([
                Account::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
                Email::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => false],
            ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityStream')->with($account)->willReturn(true);
        $acl->expects($this->once())->method('checkEntityRead')->with($account)->willReturn(true);

        $firstBatch = $this->createSthCollectionMock([$emailNote, $plainNote, $ghostRelatedNote]);
        $emptyBatch = $this->createSthCollectionMock([]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturnOnConsecutiveCalls($firstBatch, $emptyBatch);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $batchQueries = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([[Note::class, $noteRepo]]);
        $this->configureEntityBatchRepositories(
            $entityManager,
            [
                Account::ENTITY_TYPE => ['acc-1' => $account],
                Email::ENTITY_TYPE => [],
            ],
            $batchQueries,
        );
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = new GlobalRecordService(
            acl: $acl,
            user: $admin,
            metadata: $metadata,
            entityManager: $entityManager,
            queryHelper: $queryHelper,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
        );

        $result = $service->find(SearchParams::create()->withMaxSize(10));

        // Parent Account/acc-1 batch-prefetched once; ZERO related DB queries for effective admin!
        $this->assertSame([['acc-1']], $batchQueries[Account::ENTITY_TYPE] ?? []);
        $this->assertArrayNotHasKey(Email::ENTITY_TYPE, $batchQueries);
        $this->assertSame([$emailNote, $plainNote], iterator_to_array($result->getCollection()));
    }

    public function testGlobalRecordServiceEnforcesRelatedScopeReadForNonObjectScopesBeforeRepoLookup(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        // Non-object scope omitted from $ignoreRelatedScopeList (object => false), denied by checkScope(ACTION_READ).
        $nonObjectNote = $this->createNoteMock(
            'n-non-object',
            100,
            Note::TYPE_RELATE,
            Account::ENTITY_TYPE,
            'acc-1',
            'CustomNonObject',
            'cno-1',
        );
        // Scope whose checkScope throws NotImplemented.
        $notImplNote = $this->createNoteMock(
            'n-not-impl',
            99,
            Note::TYPE_RELATE,
            Account::ENTITY_TYPE,
            'acc-1',
            'UnsupportedRelated',
            'ur-1',
        );
        $plainNote = $this->createNoteMock('n-plain', 98, Note::TYPE_POST, Account::ENTITY_TYPE, 'acc-1');

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with('scopes')
            ->willReturn([
                Account::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
                'CustomNonObject' => ['entity' => true, 'object' => false],
            ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->willReturnCallback(function (string $scope, ?string $action = null): bool {
                if ($scope === GlobalRecordService::SCOPE_NAME || $scope === Account::ENTITY_TYPE) {
                    return true;
                }

                if ($scope === 'CustomNonObject') {
                    return false;
                }

                throw new NotImplemented();
            });
        $acl->method('checkEntityStream')->with($account)->willReturn(true);
        $acl->method('checkEntityRead')->with($account)->willReturn(true);

        $firstBatch = $this->createSthCollectionMock([$nonObjectNote, $notImplNote, $plainNote]);
        $emptyBatch = $this->createSthCollectionMock([]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturnOnConsecutiveCalls($firstBatch, $emptyBatch);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $batchQueries = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([[Note::class, $noteRepo]]);
        $this->configureEntityBatchRepositories(
            $entityManager,
            [
                Account::ENTITY_TYPE => ['acc-1' => $account],
            ],
            $batchQueries,
        );
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = new GlobalRecordService(
            acl: $acl,
            user: $user,
            metadata: $metadata,
            entityManager: $entityManager,
            queryHelper: $queryHelper,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
        );

        $result = $service->find(SearchParams::create()->withMaxSize(10));

        $this->assertSame([['acc-1']], $batchQueries[Account::ENTITY_TYPE] ?? []);
        $this->assertArrayNotHasKey('CustomNonObject', $batchQueries);
        $this->assertArrayNotHasKey('UnsupportedRelated', $batchQueries);
        $this->assertSame([$plainNote], iterator_to_array($result->getCollection()));
    }

    public function testGlobalRecordServiceBatchPrefetchesRelatedEntitiesPerTypeAfterParentFilter(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);
        $allowedAccount = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-ok');
        $deniedAccount = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-denied');

        $opp1 = $this->createEntityMock(Opportunity::ENTITY_TYPE, 'opp-1');
        $opp2 = $this->createEntityMock(Opportunity::ENTITY_TYPE, 'opp-2');
        $opp3 = $this->createEntityMock(Opportunity::ENTITY_TYPE, 'opp-3');
        $opp4 = $this->createEntityMock(Opportunity::ENTITY_TYPE, 'opp-4');
        $email1 = $this->createEntityMock(Email::ENTITY_TYPE, 'email-1');

        $notes = [
            $this->createNoteMock('n-opp-1', 108, Note::TYPE_CREATE_RELATED, Account::ENTITY_TYPE, 'acc-ok', Opportunity::ENTITY_TYPE, 'opp-1'),
            $this->createNoteMock('n-opp-2', 107, Note::TYPE_CREATE_RELATED, Account::ENTITY_TYPE, 'acc-ok', Opportunity::ENTITY_TYPE, 'opp-2'),
            $this->createNoteMock('n-opp-3', 106, Note::TYPE_CREATE_RELATED, Account::ENTITY_TYPE, 'acc-ok', Opportunity::ENTITY_TYPE, 'opp-3'),
            $this->createNoteMock('n-opp-4', 105, Note::TYPE_CREATE_RELATED, Account::ENTITY_TYPE, 'acc-ok', Opportunity::ENTITY_TYPE, 'opp-4'),
            $this->createNoteMock('n-email-1', 104, Note::TYPE_EMAIL_RECEIVED, Account::ENTITY_TYPE, 'acc-ok', Email::ENTITY_TYPE, 'email-1'),
            $this->createNoteMock('n-email-del', 103, Note::TYPE_EMAIL_RECEIVED, Account::ENTITY_TYPE, 'acc-ok', Email::ENTITY_TYPE, 'email-deleted'),
            // On denied parent -> Lead MUST NOT be prefetched at all!
            $this->createNoteMock('n-denied-parent', 102, Note::TYPE_CREATE_RELATED, Account::ENTITY_TYPE, 'acc-denied', Lead::ENTITY_TYPE, 'lead-secret'),
        ];

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with('scopes')
            ->willReturn([
                Account::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
                Opportunity::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
                Email::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => false],
                Lead::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
            ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityStream')->willReturnCallback(fn (Entity $e): bool => $e === $allowedAccount);
        $acl->method('checkEntityRead')
            ->willReturnCallback(fn (Entity $e): bool => in_array($e, [$allowedAccount, $opp1, $opp3, $email1], true));
        $acl->method('checkReadAll')->willReturn(false);

        $firstBatch = $this->createSthCollectionMock($notes);
        $emptyBatch = $this->createSthCollectionMock([]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturnOnConsecutiveCalls($firstBatch, $emptyBatch);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $batchQueries = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([[Note::class, $noteRepo]]);
        $this->configureEntityBatchRepositories(
            $entityManager,
            [
                Account::ENTITY_TYPE => ['acc-ok' => $allowedAccount, 'acc-denied' => $deniedAccount],
                Opportunity::ENTITY_TYPE => ['opp-1' => $opp1, 'opp-2' => $opp2, 'opp-3' => $opp3, 'opp-4' => $opp4],
                Email::ENTITY_TYPE => ['email-1' => $email1],
                Lead::ENTITY_TYPE => [],
            ],
            $batchQueries,
        );
        // getEntityById may ONLY be called for Account parents, NEVER for related Opportunity/Email/Lead!
        $entityManager->method('getEntityById')
            ->willReturnCallback(function (string $type, string $id) use ($allowedAccount, $deniedAccount): ?Entity {
                if ($type !== Account::ENTITY_TYPE) {
                    $this->fail("Related entity '$type/$id' must be batch-prefetched, not loaded via getEntityById.");
                }

                return match ($id) {
                    'acc-ok' => $allowedAccount,
                    'acc-denied' => $deniedAccount,
                    default => null,
                };
            });
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = new GlobalRecordService(
            acl: $acl,
            user: $user,
            metadata: $metadata,
            entityManager: $entityManager,
            queryHelper: $queryHelper,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
        );

        $result = $service->find(SearchParams::create()->withMaxSize(20));

        // 1. Exactly 1 batched query for Opportunity (4 IDs) and 1 for Email (2 IDs), ZERO for Lead!
        $this->assertCount(1, $batchQueries[Opportunity::ENTITY_TYPE] ?? []);
        $this->assertEqualsCanonicalizing(['opp-1', 'opp-2', 'opp-3', 'opp-4'], $batchQueries[Opportunity::ENTITY_TYPE][0]);
        $this->assertCount(1, $batchQueries[Email::ENTITY_TYPE] ?? []);
        $this->assertEqualsCanonicalizing(['email-1', 'email-deleted'], $batchQueries[Email::ENTITY_TYPE][0]);
        $this->assertArrayNotHasKey(Lead::ENTITY_TYPE, $batchQueries);

        $returnedIds = array_map(fn (Note $n): string => $n->getId(), iterator_to_array($result->getCollection()));
        $this->assertSame(['n-opp-1', 'n-opp-3', 'n-email-1'], $returnedIds);
    }

    public function testGlobalRecordServiceRejectsAllHalfPopulatedParentAndRelatedTuples(): void
    {
        foreach ([false, true] as $isEffectiveAdmin) {
            $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: $isEffectiveAdmin);
            $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

            $halfParentTypeOnly = $this->createNoteMock('n-ptype-only', 100, parentType: Account::ENTITY_TYPE, parentId: null);
            $halfParentIdOnly = $this->createNoteMock('n-pid-only', 99, parentType: null, parentId: 'acc-1');
            $halfRelatedTypeOnly = $this->createNoteMock('n-rtype-only', 98, parentType: null, parentId: null, relatedType: Email::ENTITY_TYPE, relatedId: null);
            $halfRelatedIdOnly = $this->createNoteMock('n-rid-only', 97, parentType: Account::ENTITY_TYPE, parentId: 'acc-1', relatedType: null, relatedId: 'email-1');
            $validNote = $this->createNoteMock('n-valid', 96);

            $metadata = $this->createMock(Metadata::class);
            $metadata->method('get')
                ->with('scopes')
                ->willReturn([
                    Account::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
                    Email::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => false],
                ]);

            $acl = $this->createMock(Acl::class);
            $acl->method('checkScope')->willReturn(true);
            $acl->method('checkEntityStream')->willReturn(true);
            $acl->method('checkEntityRead')->willReturn(true);

            $firstBatch = $this->createSthCollectionMock([
                $halfParentTypeOnly,
                $halfParentIdOnly,
                $halfRelatedTypeOnly,
                $halfRelatedIdOnly,
                $validNote,
            ]);
            $emptyBatch = $this->createSthCollectionMock([]);
            $noteRepo = $this->createMock(RDBRepository::class);
            $noteRepo->method('findBySql')->willReturnOnConsecutiveCalls($firstBatch, $emptyBatch);

            $queryComposer = $this->createMock(QueryComposerWrapper::class);
            $queryComposer->method('compose')->willReturn('SELECT 1');

            $collectionFactory = $this->createMock(CollectionFactory::class);
            $collectionFactory->method('create')
                ->willReturnCallback(
                    fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
                );

            $entityManager = $this->createMock(EntityManager::class);
            $entityManager->method('getRDBRepositoryByClass')
                ->willReturnMap([[Note::class, $noteRepo]]);
            $this->configureEntityBatchRepositories($entityManager, [
                Account::ENTITY_TYPE => ['acc-1' => $account],
                Email::ENTITY_TYPE => [],
            ]);
            $entityManager->expects($this->never())->method('getEntityById');
            $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
            $entityManager->method('getQueryComposer')->willReturn($queryComposer);
            $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

            $queryHelper = $this->createMock(QueryHelper::class);
            $queryHelper->method('buildBaseQueryBuilder')
                ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
            $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
            $queryHelper->method('buildAccessQueries')
                ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                    $queryList[] = $baseBuilder->build();
                });
            $queryHelper->method('buildPostedToUserQuery')
                ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
            $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
            $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
            $queryHelper->method('buildPostedByUserQuery')
                ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
            $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

            $service = new GlobalRecordService(
                acl: $acl,
                user: $user,
                metadata: $metadata,
                entityManager: $entityManager,
                queryHelper: $queryHelper,
                noteAccessControl: $this->createMock(NoteAccessControl::class),
                noteHelper: $this->createMock(NoteHelper::class),
                massNotePreparator: $this->createMock(MassNotePreparator::class),
            );

            $result = $service->find(SearchParams::create()->withMaxSize(10));

            $this->assertSame(
                [$validNote],
                iterator_to_array($result->getCollection()),
                'Failed for isEffectiveAdmin=' . ($isEffectiveAdmin ? 'true' : 'false'),
            );
        }
    }

    public function testGlobalRecordServiceCheckAccessGuardsMissingParentRepository(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);
        $missingRepoParentNote = $this->createNoteMock('n-missing-parent-repo', 10, parentType: 'NoSuchRepo', parentId: 'p-1');

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes')->willReturn([]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);

        $firstBatch = $this->createSthCollectionMock([$missingRepoParentNote]);
        $emptyBatch = $this->createSthCollectionMock([]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturnOnConsecutiveCalls($firstBatch, $emptyBatch);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([[Note::class, $noteRepo]]);
        $entityManager->method('hasRepository')->with('NoSuchRepo')->willReturn(false);
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = new GlobalRecordService(
            acl: $acl,
            user: $user,
            metadata: $metadata,
            entityManager: $entityManager,
            queryHelper: $queryHelper,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
        );

        $result = $service->find(SearchParams::create()->withMaxSize(10));

        $this->assertCount(0, iterator_to_array($result->getCollection()));
    }

    public function testRecordServiceFindAndFindUpdatesConvertEntityAclNotImplementedToForbidden(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);
        $entity = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($entity);

        // 1. RecordService::find() -> checkAccess() throws NotImplemented on checkEntity(..., STREAM)
        $aclForFind = $this->createMock(Acl::class);
        $aclForFind->method('checkScope')->willReturn(true);
        $aclForFind->method('checkEntityRead')->with($entity)->willReturn(true);
        $aclForFind->method('checkEntity')->with($entity, Table::ACTION_STREAM)->willThrowException(new NotImplemented());

        $serviceForFind = new RecordService(
            entityManager: $entityManager,
            user: $user,
            acl: $aclForFind,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            helper: $this->createMock(Helper::class),
            queryHelper: $this->createMock(QueryHelper::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
            selectBuilderFactory: $this->createMock(SelectBuilderFactory::class),
        );

        try {
            $serviceForFind->find(Account::ENTITY_TYPE, 'acc-1', SearchParams::create());
            $this->fail('Expected Forbidden when checkEntity throws NotImplemented in find().');
        } catch (Forbidden $e) {
            $this->assertStringContainsString('No stream access', $e->getMessage());
        }

        // 2. RecordService::findUpdates() -> throws NotImplemented on checkEntityRead($entity)
        $aclForUpdates = $this->createMock(Acl::class);
        $aclForUpdates->method('getPermissionLevel')->with(Permission::AUDIT)->willReturn(Table::LEVEL_YES);
        $aclForUpdates->method('checkScope')->with(Account::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $aclForUpdates->method('checkEntityRead')->with($entity)->willThrowException(new NotImplemented());

        $serviceForUpdates = new RecordService(
            entityManager: $entityManager,
            user: $user,
            acl: $aclForUpdates,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            helper: $this->createMock(Helper::class),
            queryHelper: $this->createMock(QueryHelper::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
            selectBuilderFactory: $this->createMock(SelectBuilderFactory::class),
        );

        $this->expectException(Forbidden::class);

        $serviceForUpdates->findUpdates(Account::ENTITY_TYPE, 'acc-1', SearchParams::create());
    }

    public function testUserRecordServiceCrossUserNonAdminIntersectsTargetAndCallerAccessQueriesWithRealQueryHelper(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false, teamIdList: ['team-caller']);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: false, teamIdList: ['team-target']);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $sthEmpty = $this->createSthCollectionMock([]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthEmpty);

        $capturedUnion = null;
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')
            ->willReturnCallback(function (Union $u) use (&$capturedUnion): string {
                $capturedUnion = $u;

                return 'SELECT 1';
            });

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthEmpty)
            ->willReturn(new EntityCollection([], Note::ENTITY_TYPE));
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('checkEntityRead')->with($targetUser)->willReturn(true);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);
        // Target has Account: all, Lead: team, Email: own.
        // Caller has Account: own, Opportunity: team.
        $helper->method('getOnlyTeamEntityTypeList')
            ->willReturnCallback(fn (User $u): array => $u === $targetUser ? [Lead::ENTITY_TYPE] : [Opportunity::ENTITY_TYPE]);
        $helper->method('getOnlyOwnEntityTypeList')
            ->willReturnCallback(fn (User $u): array => $u === $targetUser ? [Email::ENTITY_TYPE] : [Account::ENTITY_TYPE]);

        $realQueryHelper = new QueryHelper(
            entityManager: $entityManager,
            selectBuilderFactory: $this->createMock(SelectBuilderFactory::class),
            aclManager: $this->createMock(AclManager::class),
            helper: $helper,
            scanner: $this->createMock(Scanner::class),
        );

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $realQueryHelper,
        );

        $service->find('target-1', SearchParams::create()->withMaxSize(20));

        $this->assertInstanceOf(Union::class, $capturedUnion);
        /** @var Select[] $subQueries */
        $subQueries = $capturedUnion->getRaw()['queries'] ?? [];

        // Exact non-empty bucket intersection reduces the 3x3 Cartesian product to 5 matching branches:
        // Subscription (5) + SuperSubscription (5) + PostedToUser + PostedToTeams + PostedByUser + PostedToGlobal = 14.
        $subscriptionQueries = [];
        $superQueries = [];

        $normalizeRaw = null;
        $normalizeRaw = function (mixed $value) use (&$normalizeRaw): mixed {
            if ($value instanceof Select) {
                return $normalizeRaw($value->getRaw());
            }

            if (is_array($value)) {
                $out = [];
                foreach ($value as $k => $v) {
                    $out[$k] = $normalizeRaw($v);
                }

                return $out;
            }

            return $value;
        };

        foreach ($subQueries as $query) {
            $raw = $query->getRaw();
            $joinsJson = json_encode($normalizeRaw($raw['joins'] ?? []));
            $whereJson = json_encode($normalizeRaw($raw['whereClause'] ?? []));
            $this->assertIsString($joinsJson);
            $this->assertIsString($whereJson);

            if (str_contains($joinsJson, 'subscriptionExclude')) {
                $superQueries[] = $whereJson;
            } elseif (str_contains($joinsJson, 'subscription')) {
                $subscriptionQueries[] = $whereJson;
            }
        }

        // Non-empty (targetBucket, callerBucket) intersections:
        // (all, all) + (team=Lead, all) + (own=Email, all) + (all, team=Opportunity) + (all, own=Account) = 5 branches (not 9!).
        $this->assertCount(5, $subscriptionQueries, 'Subscription branch must emit only the 5 non-empty target x caller buckets.');
        $this->assertCount(5, $superQueries, 'Super-subscription branch must emit only the 5 non-empty target x caller buckets.');

        // Caller's SQL pushdown (Account=own via NoteUser caller-1, Opportunity=team via NoteTeam team-caller) MUST appear!
        $allSubJson = implode("\n", $subscriptionQueries);
        $this->assertStringContainsString('"Account"', $allSubJson);
        $this->assertStringContainsString('"Opportunity"', $allSubJson);
        $this->assertStringContainsString('"caller-1"', $allSubJson);
        $this->assertStringContainsString('"team-caller"', $allSubJson);
        $this->assertStringContainsString('"Email"', $allSubJson);
        $this->assertStringContainsString('"Lead"', $allSubJson);
        $this->assertStringContainsString('"target-1"', $allSubJson);
        $this->assertStringContainsString('"team-target"', $allSubJson);

        $allSuperJson = implode("\n", $superQueries);
        $this->assertStringContainsString('"parentType="', $allSuperJson);
        $this->assertStringContainsString('"Account"', $allSuperJson);
        $this->assertStringContainsString('"caller-1"', $allSuperJson);
        $this->assertStringContainsString('"team-caller"', $allSuperJson);
        $this->assertStringContainsString('"target-1"', $allSuperJson);
        $this->assertStringContainsString('"team-target"', $allSuperJson);
    }

    public function testUserRecordServicePreservesValidZeroStringParentAndRelatedIds(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: true);

        $zeroAccount = $this->createEntityMock(Account::ENTITY_TYPE, '0');
        $zeroEmail = $this->createEntityMock(Email::ENTITY_TYPE, '0');

        $zeroBothNote = $this->createNoteMock(
            id: '0',
            number: 100,
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            parentId: '0',
            relatedType: Email::ENTITY_TYPE,
            relatedId: '0',
        );
        $zeroParentOnlyNote = $this->createNoteMock(
            id: 'note-parent-zero',
            number: 99,
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: '0',
            relatedType: null,
            relatedId: null,
        );
        $malformedZeroParentIdOnly = $this->createNoteMock(
            id: 'note-bad-zero',
            number: 98,
            type: Note::TYPE_POST,
            parentType: null,
            parentId: '0',
        );
        $malformedZeroRelatedIdOnly = $this->createNoteMock(
            id: 'note-bad-rel-zero',
            number: 97,
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: '0',
            relatedType: null,
            relatedId: '0',
        );

        $allNotes = [$zeroBothNote, $zeroParentOnlyNote, $malformedZeroParentIdOnly, $malformedZeroRelatedIdOnly];

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $sthCollection = $this->createSthCollectionMock($allNotes);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthCollection)
            ->willReturn(new EntityCollection($allNotes, Note::ENTITY_TYPE));
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $batchQueries = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $this->configureEntityBatchRepositories(
            $entityManager,
            [
                Account::ENTITY_TYPE => ['0' => $zeroAccount],
                Email::ENTITY_TYPE => ['0' => $zeroEmail],
            ],
            $batchQueries,
        );
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('checkEntityStream')->with($zeroAccount)->willReturn(true);
        $acl->method('checkEntityRead')
            ->willReturnCallback(fn (Entity $e): bool => $e === $targetUser || $e === $zeroAccount || $e === $zeroEmail);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->find('target-1', SearchParams::create()->withMaxSize(20));

        $this->assertSame([['0']], $batchQueries[Account::ENTITY_TYPE] ?? []);
        $this->assertSame([['0']], $batchQueries[Email::ENTITY_TYPE] ?? []);
        $this->assertSame([$zeroBothNote, $zeroParentOnlyNote], iterator_to_array($result->getCollection()));
    }

    public function testGlobalRecordServicePreservesValidZeroStringParentAndRelatedIds(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);
        $zeroAccount = $this->createEntityMock(Account::ENTITY_TYPE, '0');
        $zeroEmail = $this->createEntityMock(Email::ENTITY_TYPE, '0');
        $deniedZeroContact = $this->createEntityMock(Contact::ENTITY_TYPE, '0');

        $zeroAllowedNote = $this->createNoteMock(
            id: '0',
            number: 100,
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            parentId: '0',
            relatedType: Email::ENTITY_TYPE,
            relatedId: '0',
        );
        $zeroAllowedSecondNote = $this->createNoteMock(
            id: 'note-2',
            number: 99,
            type: Note::TYPE_POST,
            parentType: Account::ENTITY_TYPE,
            parentId: '0',
        );
        $zeroDeniedParentNote = $this->createNoteMock(
            id: 'note-3',
            number: 98,
            type: Note::TYPE_POST,
            parentType: Contact::ENTITY_TYPE,
            parentId: '0',
        );
        $malformedZeroParentNote = $this->createNoteMock(
            id: 'note-bad-zero',
            number: 97,
            type: Note::TYPE_POST,
            parentType: null,
            parentId: '0',
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with('scopes')
            ->willReturn([
                Account::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
                Contact::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
                Email::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => false],
            ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityStream')->willReturnCallback(fn (Entity $e): bool => $e === $zeroAccount);
        $acl->method('checkEntityRead')->willReturnCallback(fn (Entity $e): bool => $e === $zeroAccount || $e === $zeroEmail);

        $firstBatch = $this->createSthCollectionMock([
            $zeroAllowedNote,
            $zeroAllowedSecondNote,
            $zeroDeniedParentNote,
            $malformedZeroParentNote,
        ]);
        $emptyBatch = $this->createSthCollectionMock([]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturnOnConsecutiveCalls($firstBatch, $emptyBatch);

        /** @var Union[] $capturedUnions */
        $capturedUnions = [];
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')
            ->willReturnCallback(function (Union $u) use (&$capturedUnions): string {
                $capturedUnions[] = $u;

                return 'SELECT ' . count($capturedUnions);
            });

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $batchQueries = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([[Note::class, $noteRepo]]);
        $this->configureEntityBatchRepositories(
            $entityManager,
            [
                Account::ENTITY_TYPE => ['0' => $zeroAccount],
                Contact::ENTITY_TYPE => ['0' => $deniedZeroContact],
                Email::ENTITY_TYPE => ['0' => $zeroEmail],
            ],
            $batchQueries,
        );
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = new GlobalRecordService(
            acl: $acl,
            user: $user,
            metadata: $metadata,
            entityManager: $entityManager,
            queryHelper: $queryHelper,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
        );

        $result = $service->find(SearchParams::create()->withMaxSize(10));

        $this->assertSame([$zeroAllowedNote, $zeroAllowedSecondNote], iterator_to_array($result->getCollection()));
        $this->assertSame([['0']], $batchQueries[Account::ENTITY_TYPE] ?? []);
        $this->assertSame([['0']], $batchQueries[Contact::ENTITY_TYPE] ?? []);
        $this->assertSame([['0']], $batchQueries[Email::ENTITY_TYPE] ?? []);

        // Batch 2 SQL must exclude denied Contact/'0' via $ignoreList.
        $this->assertCount(2, $capturedUnions);
        /** @var Select[] $secondQueries */
        $secondQueries = $capturedUnions[1]->getRaw()['queries'] ?? [];
        $secondWhereJson = json_encode($secondQueries[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($secondWhereJson);
        $this->assertStringContainsString('"parentType!=":"Contact"', $secondWhereJson);
        $this->assertStringContainsString('"parentId!=":"0"', $secondWhereJson);
    }

    public function testUserRecordServiceTwoPhasePrefetchSkipsRelatedQueriesForDeniedParents(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: true);

        $allowedAccount = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-ok');
        $deniedAccount = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-denied');
        $allowedOpp = $this->createEntityMock(Opportunity::ENTITY_TYPE, 'opp-ok');

        $notes = [
            $this->createNoteMock(
                'n-denied-1',
                100,
                Note::TYPE_EMAIL_RECEIVED,
                Account::ENTITY_TYPE,
                'acc-denied',
                Email::ENTITY_TYPE,
                'email-secret',
            ),
            $this->createNoteMock(
                'n-denied-2',
                99,
                Note::TYPE_CREATE_RELATED,
                Account::ENTITY_TYPE,
                'acc-denied',
                Lead::ENTITY_TYPE,
                'lead-secret',
            ),
            $this->createNoteMock(
                'n-ok-1',
                98,
                Note::TYPE_CREATE_RELATED,
                Account::ENTITY_TYPE,
                'acc-ok',
                Opportunity::ENTITY_TYPE,
                'opp-ok',
            ),
        ];

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $sthCollection = $this->createSthCollectionMock($notes);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthCollection)
            ->willReturn(new EntityCollection($notes, Note::ENTITY_TYPE));
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $batchQueries = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $this->configureEntityBatchRepositories(
            $entityManager,
            [
                Account::ENTITY_TYPE => ['acc-ok' => $allowedAccount, 'acc-denied' => $deniedAccount],
                Opportunity::ENTITY_TYPE => ['opp-ok' => $allowedOpp],
                Email::ENTITY_TYPE => [],
                Lead::ENTITY_TYPE => [],
            ],
            $batchQueries,
        );
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('checkEntityStream')->willReturnCallback(fn (Entity $e): bool => $e === $allowedAccount);
        $acl->method('checkEntityRead')
            ->willReturnCallback(fn (Entity $e): bool => $e === $targetUser || $e === $allowedAccount || $e === $allowedOpp);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->find('target-1', SearchParams::create()->withMaxSize(20));

        $this->assertCount(1, $batchQueries[Account::ENTITY_TYPE] ?? []);
        $this->assertEqualsCanonicalizing(['acc-denied', 'acc-ok'], $batchQueries[Account::ENTITY_TYPE][0]);
        $this->assertSame([['opp-ok']], $batchQueries[Opportunity::ENTITY_TYPE] ?? []);
        // Two-phase prefetch MUST NOT query Email or Lead belonging solely to denied Account/acc-denied!
        $this->assertArrayNotHasKey(Email::ENTITY_TYPE, $batchQueries);
        $this->assertArrayNotHasKey(Lead::ENTITY_TYPE, $batchQueries);
        $this->assertSame([$notes[2]], iterator_to_array($result->getCollection()));
    }

    public function testUserRecordServiceUnionAllDuplicatesDoNotEscalateBatchSize(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);

        // offset=200, maxSize=20 -> needed=221 -> batch 1 batchSize=200.
        // Batch 1 has 199 unique allowed notes + 1 UNION ALL duplicate (0 denied!).
        $batch1 = [];
        $num = 1000;
        for ($i = 0; $i < 199; $i++) {
            $batch1[] = $this->createNoteMock("ok-$i", $num--);
        }
        $batch1[] = $this->createNoteMock('ok-0', 1000);

        $batch2 = [];
        for ($i = 199; $i < 221; $i++) {
            $batch2[] = $this->createNoteMock("ok-$i", $num--);
        }

        $sth1 = $this->createSthCollectionMock($batch1);
        $sth2 = $this->createSthCollectionMock($batch2);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturnOnConsecutiveCalls($sth1, $sth2);

        /** @var Union[] $capturedUnions */
        $capturedUnions = [];
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')
            ->willReturnCallback(function (Union $u) use (&$capturedUnions): string {
                $capturedUnions[] = $u;

                return 'SELECT ' . count($capturedUnions);
            });

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->willReturnCallback(
                fn (SthCollection $sth): EntityCollection => $sth === $sth1
                    ? new EntityCollection($batch1, Note::ENTITY_TYPE)
                    : new EntityCollection($batch2, Note::ENTITY_TYPE)
            );
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([[Note::class, $noteRepo]]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->with($caller, Permission::USER)->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->findOwn('caller-1', SearchParams::create()->withOffset(200)->withMaxSize(20));

        $limits = array_map(fn (Union $u): mixed => $u->getRaw()['limit'] ?? null, $capturedUnions);
        // Batch 1 had 0 denied notes (only 1 UNION ALL duplicate), so batch 2 MUST shrink to remaining (221 - 199 = 22), NOT stay pinned at 200!
        $this->assertSame([200, 22], $limits);
        $this->assertCount(20, iterator_to_array($result->getCollection()));
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
    }

    public function testGlobalRecordServiceBatchPrefetchesParentsPerTypeAndSkipsCachedAllowIgnoreLists(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);
        $acc1 = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $acc2 = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-2');
        $accDenied = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-denied');
        $acc3 = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-3');
        $con1 = $this->createEntityMock(Contact::ENTITY_TYPE, 'con-1');
        $con2 = $this->createEntityMock(Contact::ENTITY_TYPE, 'con-2');

        $batch1 = [
            $this->createNoteMock('n1', 100, Note::TYPE_POST, Account::ENTITY_TYPE, 'acc-1'),
            $this->createNoteMock('n2', 99, Note::TYPE_POST, Account::ENTITY_TYPE, 'acc-1'),
            $this->createNoteMock('n3', 98, Note::TYPE_POST, Account::ENTITY_TYPE, 'acc-2'),
            $this->createNoteMock('n4', 97, Note::TYPE_POST, Account::ENTITY_TYPE, 'acc-denied'),
            $this->createNoteMock('n5', 96, Note::TYPE_POST, Contact::ENTITY_TYPE, 'con-1'),
            $this->createNoteMock('n6', 95, Note::TYPE_POST, Contact::ENTITY_TYPE, 'con-2'),
        ];
        // Batch 2 repeats acc-1 (already in $allowList) and introduces acc-3.
        $batch2 = [
            $this->createNoteMock('n7', 94, Note::TYPE_POST, Account::ENTITY_TYPE, 'acc-1'),
            $this->createNoteMock('n8', 93, Note::TYPE_POST, Account::ENTITY_TYPE, 'acc-3'),
        ];

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with('scopes')
            ->willReturn([
                Account::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
                Contact::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
            ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityStream')->willReturnCallback(fn (Entity $e): bool => $e !== $accDenied);
        $acl->method('checkEntityRead')->willReturnCallback(fn (Entity $e): bool => $e !== $accDenied);

        $sth1 = $this->createSthCollectionMock($batch1);
        $sth2 = $this->createSthCollectionMock($batch2);
        $sth3 = $this->createSthCollectionMock([]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturnOnConsecutiveCalls($sth1, $sth2, $sth3);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $batchQueries = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([[Note::class, $noteRepo]]);
        $this->configureEntityBatchRepositories(
            $entityManager,
            [
                Account::ENTITY_TYPE => [
                    'acc-1' => $acc1,
                    'acc-2' => $acc2,
                    'acc-denied' => $accDenied,
                    'acc-3' => $acc3,
                ],
                Contact::ENTITY_TYPE => [
                    'con-1' => $con1,
                    'con-2' => $con2,
                ],
            ],
            $batchQueries,
        );
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = new GlobalRecordService(
            acl: $acl,
            user: $user,
            metadata: $metadata,
            entityManager: $entityManager,
            queryHelper: $queryHelper,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
        );

        $result = $service->find(SearchParams::create()->withMaxSize(10));

        // Batch 1 prefetches Account (3 distinct IDs) and Contact (2 distinct IDs) in 1 query each.
        // Batch 2 skips already-allowed acc-1 and prefetches ONLY acc-3.
        $this->assertCount(2, $batchQueries[Account::ENTITY_TYPE] ?? []);
        $this->assertEqualsCanonicalizing(['acc-1', 'acc-2', 'acc-denied'], $batchQueries[Account::ENTITY_TYPE][0]);
        $this->assertSame(['acc-3'], $batchQueries[Account::ENTITY_TYPE][1]);
        $this->assertCount(1, $batchQueries[Contact::ENTITY_TYPE] ?? []);
        $this->assertEqualsCanonicalizing(['con-1', 'con-2'], $batchQueries[Contact::ENTITY_TYPE][0]);

        $returnedIds = array_map(fn (Note $n): string => $n->getId(), iterator_to_array($result->getCollection()));
        $this->assertSame(['n1', 'n2', 'n3', 'n5', 'n6', 'n7', 'n8'], $returnedIds);
    }

    public function testUserRecordServiceClampsNegativeMaxSizeForRecordCollectionHasMore(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $note = $this->createNoteMock('note-1', 10);

        $sthEmpty = $this->createSthCollectionMock([]);
        $sthOne = $this->createSthCollectionMock([$note]);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturnOnConsecutiveCalls($sthEmpty, $sthOne);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->willReturnCallback(
                fn (SthCollection $sth): EntityCollection => $sth === $sthEmpty
                    ? new EntityCollection([], Note::ENTITY_TYPE)
                    : new EntityCollection([$note], Note::ENTITY_TYPE)
            );
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([[Note::class, $noteRepo]]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->with($caller, Permission::USER)->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = $baseBuilder->build();
            });

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        // 1. Empty result with maxSize=-1 MUST return TOTAL_HAS_NO_MORE (not TOTAL_HAS_MORE!).
        $emptyResult = $service->findOwn('caller-1', SearchParams::create()->withMaxSize(-1));
        $this->assertCount(0, iterator_to_array($emptyResult->getCollection()));
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $emptyResult->getTotal());

        // 2. Non-empty result with maxSize=-1 (clamped to 0) returns 0 records with TOTAL_HAS_MORE.
        $nonEmptyResult = $service->findOwn('caller-1', SearchParams::create()->withMaxSize(-1));
        $this->assertCount(0, iterator_to_array($nonEmptyResult->getCollection()));
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $nonEmptyResult->getTotal());
    }

    public function testUserRecordServiceCrossUserPortalTargetIntersectsCallerAccessQueries(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $portalTarget = $this->createUserMock('portal-target-1', isPortal: true, isEffectiveAdmin: false);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('portal-target-1')->willReturn($portalTarget);

        $sthEmpty = $this->createSthCollectionMock([]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthEmpty);

        $capturedUnion = null;
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')
            ->willReturnCallback(function (Union $u) use (&$capturedUnion): string {
                $capturedUnion = $u;

                return 'SELECT 1';
            });

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthEmpty)
            ->willReturn(new EntityCollection([], Note::ENTITY_TYPE));
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($portalTarget, Permission::USER)->willReturn(true);
        $acl->method('checkEntityRead')->with($portalTarget)->willReturn(true);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);
        $helper->method('getNotAllEntityTypeList')->with($portalTarget)->willReturn([Lead::ENTITY_TYPE]);

        $accessQueryUsers = [];
        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $baseBuilder, array &$queryList) use (&$accessQueryUsers): void {
                $accessQueryUsers[] = $u;
                $queryList[] = $baseBuilder->build();
            });
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $service->find('portal-target-1', SearchParams::create()->withMaxSize(10));

        // Caller's SQL access queries MUST be intersected onto the portal target's subscription query.
        $this->assertSame([$caller], $accessQueryUsers);
        $this->assertInstanceOf(Union::class, $capturedUnion);
        /** @var Select[] $subQueries */
        $subQueries = $capturedUnion->getRaw()['queries'] ?? [];
        $this->assertNotEmpty($subQueries);
        $firstWhereJson = json_encode($subQueries[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($firstWhereJson);
        $this->assertStringContainsString('"isInternal":false', $firstWhereJson);
    }

    public function testUserRecordServiceCrossUserSharedRoleEmitsOnlyThreeNonContradictoryBranches(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false, teamIdList: ['team-caller']);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: false, teamIdList: ['team-target']);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $sthEmpty = $this->createSthCollectionMock([]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthEmpty);

        $capturedUnion = null;
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')
            ->willReturnCallback(function (Union $u) use (&$capturedUnion): string {
                $capturedUnion = $u;

                return 'SELECT 1';
            });

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthEmpty)
            ->willReturn(new EntityCollection([], Note::ENTITY_TYPE));
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('checkEntityRead')->with($targetUser)->willReturn(true);

        // Shared role: BOTH target and caller have identical team=[Lead, Opportunity] and own=[Email]!
        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);
        $helper->method('getOnlyTeamEntityTypeList')->willReturn([Lead::ENTITY_TYPE, Opportunity::ENTITY_TYPE]);
        $helper->method('getOnlyOwnEntityTypeList')->willReturn([Email::ENTITY_TYPE]);

        $realQueryHelper = new QueryHelper(
            entityManager: $entityManager,
            selectBuilderFactory: $this->createMock(SelectBuilderFactory::class),
            aclManager: $this->createMock(AclManager::class),
            helper: $helper,
            scanner: $this->createMock(Scanner::class),
        );

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $realQueryHelper,
        );

        $service->find('target-1', SearchParams::create()->withMaxSize(10));

        $this->assertInstanceOf(Union::class, $capturedUnion);
        /** @var Select[] $subQueries */
        $subQueries = $capturedUnion->getRaw()['queries'] ?? [];

        $normalizeRaw = null;
        $normalizeRaw = function (mixed $value) use (&$normalizeRaw): mixed {
            if ($value instanceof Select) {
                return $normalizeRaw($value->getRaw());
            }

            if (is_array($value)) {
                $out = [];
                foreach ($value as $k => $v) {
                    $out[$k] = $normalizeRaw($v);
                }

                return $out;
            }

            return $value;
        };

        $subscriptionQueries = [];
        $superQueries = [];
        foreach ($subQueries as $query) {
            $raw = $query->getRaw();
            $joinsJson = json_encode($normalizeRaw($raw['joins'] ?? []));
            $whereJson = json_encode($normalizeRaw($raw['whereClause'] ?? []));
            $this->assertIsString($joinsJson);
            $this->assertIsString($whereJson);

            if (str_contains($joinsJson, 'subscriptionExclude')) {
                $superQueries[] = $whereJson;
            } elseif (str_contains($joinsJson, 'subscription')) {
                $subscriptionQueries[] = $whereJson;
            }
        }

        // Shared role MUST emit ONLY 3 branches (all/all, team/team, own/own), NOT 9!
        $this->assertCount(3, $subscriptionQueries, 'Shared role must emit exactly 3 subscription branches.');
        $this->assertCount(3, $superQueries, 'Shared role must emit exactly 3 super-subscription branches.');

        // Verify exact predicates on all 3 subscription branches:
        // 1. (all, all): NOT IN [Lead, Opportunity, Email] + relatedId IS NULL
        $this->assertStringContainsString('"relatedType!="', $subscriptionQueries[0]);
        $this->assertStringContainsString('"relatedId=":null', $subscriptionQueries[0]);
        // 2. (team, team): Lead & Opportunity intersected for BOTH target and caller!
        $this->assertStringContainsString('"Lead"', $subscriptionQueries[1]);
        $this->assertStringContainsString('"Opportunity"', $subscriptionQueries[1]);
        $this->assertStringContainsString('"team-target"', $subscriptionQueries[1]);
        $this->assertStringContainsString('"team-caller"', $subscriptionQueries[1]);
        $this->assertStringContainsString('"target-1"', $subscriptionQueries[1]);
        $this->assertStringContainsString('"caller-1"', $subscriptionQueries[1]);
        // 3. (own, own): Email intersected for BOTH target and caller!
        $this->assertStringContainsString('"Email"', $subscriptionQueries[2]);
        $this->assertStringContainsString('"target-1"', $subscriptionQueries[2]);
        $this->assertStringContainsString('"caller-1"', $subscriptionQueries[2]);
        $this->assertStringNotContainsString('NoteTeam', $subscriptionQueries[2]);

        // Verify super-subscription branches preserve parentType= / parentType!= semantics!
        $this->assertStringContainsString('"parentType!="', $superQueries[0]);
        $this->assertStringContainsString('"parentType="', $superQueries[1]);
        $this->assertStringContainsString('"parentType="', $superQueries[2]);
    }

    public function testUserRecordServiceSelfStreamProcessQueryListCallsApplyListOnceForWholeCollection(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $note1 = $this->createNoteMock('note-1', 100);
        $note2 = $this->createNoteMock('note-2', 99);
        $note3 = $this->createNoteMock('note-3', 98);

        $collection = new EntityCollection([$note1, $note2, $note3], Note::ENTITY_TYPE);
        $sthCollection = $this->createSthCollectionMock([$note1, $note2, $note3]);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthCollection)
            ->willReturn($collection);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([[Note::class, $noteRepo]]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->with($caller, Permission::USER)->willReturn(true);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(function (User $u, SelectBuilder $b, array &$queryList): void {
                $queryList[] = $b->build();
            });
        $queryHelper->method('buildPostedToUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedByUserQuery')
            ->willReturnCallback(fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);

        $noteAccessControl = $this->createMock(NoteAccessControl::class);
        $noteAccessControl->expects($this->never())->method('apply');
        $noteAccessControl->expects($this->once())
            ->method('applyList')
            ->with($collection, $caller);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            noteAccessControl: $noteAccessControl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->find('caller-1', SearchParams::create()->withMaxSize(20));

        $this->assertSame([$note1, $note2, $note3], iterator_to_array($result->getCollection()));
    }

    public function testUserRecordServiceGetAccessEntityTypeListsHandlesUserWithoutIdWithoutThrowing(): void
    {
        $userWithoutIdA = $this->createMock(User::class);
        $userWithoutIdA->method('hasId')->willReturn(false);
        $userWithoutIdA->method('getId')->willThrowException(new RuntimeException("No 'id' attribute."));

        $userWithoutIdB = $this->createMock(User::class);
        $userWithoutIdB->method('hasId')->willReturn(false);
        $userWithoutIdB->method('getId')->willThrowException(new RuntimeException("No 'id' attribute."));

        $teamCalls = [];
        $helper = $this->createMock(Helper::class);
        $helper->method('getOnlyTeamEntityTypeList')
            ->willReturnCallback(function (User $u) use ($userWithoutIdA, &$teamCalls): array {
                $teamCalls[] = $u;

                return $u === $userWithoutIdA ? [Lead::ENTITY_TYPE] : [Opportunity::ENTITY_TYPE];
            });
        $helper->method('getOnlyOwnEntityTypeList')
            ->willReturnCallback(fn (User $u): array => $u === $userWithoutIdA ? [Email::ENTITY_TYPE] : []);

        $service = $this->createUserRecordService(
            entityManager: $this->createMock(EntityManager::class),
            caller: $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false),
            acl: $this->createMock(Acl::class),
            helper: $helper,
        );

        $method = new ReflectionMethod(UserRecordService::class, 'getAccessEntityTypeLists');
        $cache = [];

        $firstA = $method->invokeArgs($service, [$userWithoutIdA, &$cache]);
        $secondA = $method->invokeArgs($service, [$userWithoutIdA, &$cache]);
        $firstB = $method->invokeArgs($service, [$userWithoutIdB, &$cache]);

        $this->assertSame(['team' => [Lead::ENTITY_TYPE], 'own' => [Email::ENTITY_TYPE]], $firstA);
        $this->assertSame($firstA, $secondA);
        $this->assertSame(['team' => [Opportunity::ENTITY_TYPE], 'own' => []], $firstB);
        $this->assertCount(2, $teamCalls, 'Cached per object ID without calling getId() when hasId() is false.');
    }

    public function testUserRecordServiceCrossUserEmptyTeamListOmitsDeadNoteTeamSubquery(): void
    {
        // Target has NO teams, caller has a team -> target team bucket must omit NoteTeam, caller team bucket keeps NoteTeam.
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false, teamIdList: ['team-caller']);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: false, teamIdList: []);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $sthEmpty = $this->createSthCollectionMock([]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthEmpty);

        $capturedUnion = null;
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')
            ->willReturnCallback(function (Union $u) use (&$capturedUnion): string {
                $capturedUnion = $u;

                return 'SELECT 1';
            });

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthEmpty)
            ->willReturn(new EntityCollection([], Note::ENTITY_TYPE));
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('checkEntityRead')->with($targetUser)->willReturn(true);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);
        $helper->method('getOnlyTeamEntityTypeList')
            ->willReturnCallback(fn (User $u): array => $u === $targetUser ? [Lead::ENTITY_TYPE] : [Opportunity::ENTITY_TYPE]);
        $helper->method('getOnlyOwnEntityTypeList')->willReturn([]);

        $realQueryHelper = new QueryHelper(
            entityManager: $entityManager,
            selectBuilderFactory: $this->createMock(SelectBuilderFactory::class),
            aclManager: $this->createMock(AclManager::class),
            helper: $helper,
            scanner: $this->createMock(Scanner::class),
        );

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $realQueryHelper,
        );

        $service->find('target-1', SearchParams::create()->withMaxSize(10));

        $this->assertInstanceOf(Union::class, $capturedUnion);
        /** @var Select[] $subQueries */
        $subQueries = $capturedUnion->getRaw()['queries'] ?? [];

        $normalizeRaw = null;
        $normalizeRaw = function (mixed $value) use (&$normalizeRaw): mixed {
            if ($value instanceof Select) {
                return $normalizeRaw($value->getRaw());
            }

            if (is_array($value)) {
                $out = [];
                foreach ($value as $k => $v) {
                    $out[$k] = $normalizeRaw($v);
                }

                return $out;
            }

            return $value;
        };

        $subscriptionQueries = [];
        foreach ($subQueries as $query) {
            $raw = $query->getRaw();
            $joinsJson = json_encode($normalizeRaw($raw['joins'] ?? []));
            $whereJson = json_encode($normalizeRaw($raw['whereClause'] ?? []));
            $this->assertIsString($joinsJson);
            $this->assertIsString($whereJson);

            if (!str_contains($joinsJson, 'subscriptionExclude') && str_contains($joinsJson, 'subscription')) {
                $subscriptionQueries[] = $whereJson;
            }
        }

        // 3 branches: (all, all), (team=Lead [target has NO teams], all), (all, team=Opportunity [caller has team-caller]).
        $this->assertCount(3, $subscriptionQueries);

        // Target Lead bucket MUST omit dead NoteTeam subquery and keep NoteUser for target-1!
        $this->assertStringContainsString('"Lead"', $subscriptionQueries[1]);
        $this->assertStringNotContainsString('NoteTeam', $subscriptionQueries[1]);
        $this->assertStringContainsString('NoteUser', $subscriptionQueries[1]);
        $this->assertStringContainsString('"target-1"', $subscriptionQueries[1]);

        // Caller Opportunity bucket MUST keep NoteTeam(team-caller) + NoteUser(caller-1)!
        $this->assertStringContainsString('"Opportunity"', $subscriptionQueries[2]);
        $this->assertStringContainsString('NoteTeam', $subscriptionQueries[2]);
        $this->assertStringContainsString('"team-caller"', $subscriptionQueries[2]);
        $this->assertStringContainsString('"caller-1"', $subscriptionQueries[2]);
    }

    public function testUserRecordServiceCrossUserAsymmetricTeamOwnIntersectionEmitsExactBuckets(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false, teamIdList: ['team-caller']);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: false, teamIdList: ['team-target']);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $sthEmpty = $this->createSthCollectionMock([]);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthEmpty);

        $capturedUnion = null;
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')
            ->willReturnCallback(function (Union $u) use (&$capturedUnion): string {
                $capturedUnion = $u;

                return 'SELECT 1';
            });

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthEmpty)
            ->willReturn(new EntityCollection([], Note::ENTITY_TYPE));
        $collectionFactory->method('create')
            ->willReturnCallback(
                fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('checkEntityRead')->with($targetUser)->willReturn(true);

        // Asymmetric cross-intersections:
        // Target: team=[Lead], own=[Opportunity]
        // Caller: team=[Opportunity], own=[Lead]
        // Non-empty buckets: (all, all), (team, own)=[Lead], (own, team)=[Opportunity].
        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);
        $helper->method('getOnlyTeamEntityTypeList')
            ->willReturnCallback(fn (User $u): array => $u === $targetUser ? [Lead::ENTITY_TYPE] : [Opportunity::ENTITY_TYPE]);
        $helper->method('getOnlyOwnEntityTypeList')
            ->willReturnCallback(fn (User $u): array => $u === $targetUser ? [Opportunity::ENTITY_TYPE] : [Lead::ENTITY_TYPE]);

        $realQueryHelper = new QueryHelper(
            entityManager: $entityManager,
            selectBuilderFactory: $this->createMock(SelectBuilderFactory::class),
            aclManager: $this->createMock(AclManager::class),
            helper: $helper,
            scanner: $this->createMock(Scanner::class),
        );

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $realQueryHelper,
        );

        $service->find('target-1', SearchParams::create()->withMaxSize(10));

        $this->assertInstanceOf(Union::class, $capturedUnion);
        /** @var Select[] $subQueries */
        $subQueries = $capturedUnion->getRaw()['queries'] ?? [];

        $normalizeRaw = null;
        $normalizeRaw = function (mixed $value) use (&$normalizeRaw): mixed {
            if ($value instanceof Select) {
                return $normalizeRaw($value->getRaw());
            }

            if (is_array($value)) {
                $out = [];
                foreach ($value as $k => $v) {
                    $out[$k] = $normalizeRaw($v);
                }

                return $out;
            }

            return $value;
        };

        $subscriptionQueries = [];
        $superQueries = [];
        foreach ($subQueries as $query) {
            $raw = $query->getRaw();
            $joinsJson = json_encode($normalizeRaw($raw['joins'] ?? []));
            $whereJson = json_encode($normalizeRaw($raw['whereClause'] ?? []));
            $this->assertIsString($joinsJson);
            $this->assertIsString($whereJson);

            if (str_contains($joinsJson, 'subscriptionExclude')) {
                $superQueries[] = $whereJson;
            } elseif (str_contains($joinsJson, 'subscription')) {
                $subscriptionQueries[] = $whereJson;
            }
        }

        $this->assertCount(3, $subscriptionQueries);
        $this->assertCount(3, $superQueries);

        // (all, all) excludes both Lead and Opportunity.
        $this->assertStringContainsString('"Lead"', $subscriptionQueries[0]);
        $this->assertStringContainsString('"Opportunity"', $subscriptionQueries[0]);
        $this->assertStringContainsString('"relatedType!="', $subscriptionQueries[0]);

        // (team, own) on Lead: target gets team-target + target-1; caller gets ONLY caller-1 (NOT team-caller).
        $this->assertStringContainsString('"Lead"', $subscriptionQueries[1]);
        $this->assertStringContainsString('"team-target"', $subscriptionQueries[1]);
        $this->assertStringContainsString('"target-1"', $subscriptionQueries[1]);
        $this->assertStringContainsString('"caller-1"', $subscriptionQueries[1]);
        $this->assertStringNotContainsString('"team-caller"', $subscriptionQueries[1]);

        // (own, team) on Opportunity: target gets ONLY target-1 (NOT team-target); caller gets team-caller + caller-1.
        $this->assertStringContainsString('"Opportunity"', $subscriptionQueries[2]);
        $this->assertStringContainsString('"target-1"', $subscriptionQueries[2]);
        $this->assertStringContainsString('"team-caller"', $subscriptionQueries[2]);
        $this->assertStringContainsString('"caller-1"', $subscriptionQueries[2]);
        $this->assertStringNotContainsString('"team-target"', $subscriptionQueries[2]);

        // Super-subscription branches match the exact same asymmetric buckets with parentType= / parentType!=.
        $this->assertStringContainsString('"parentType!="', $superQueries[0]);
        $this->assertStringContainsString('"parentType="', $superQueries[1]);
        $this->assertStringContainsString('"Lead"', $superQueries[1]);
        $this->assertStringNotContainsString('"team-caller"', $superQueries[1]);
        $this->assertStringContainsString('"parentType="', $superQueries[2]);
        $this->assertStringContainsString('"Opportunity"', $superQueries[2]);
        $this->assertStringNotContainsString('"team-target"', $superQueries[2]);
    }

    /**
     * @param string[] $ignoreParentScopes
     * @param string[] $ignoreRelatedScopes
     * @param Select[] $capturedSelects
     */
    private function createRecordServiceForFind(
        User $user,
        Entity $entity,
        array $ignoreParentScopes,
        array $ignoreRelatedScopes,
        array &$capturedSelects,
    ): RecordService {
        $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder->method('find')->willReturn(new EntityCollection([], Note::ENTITY_TYPE));
        $rdbSelectBuilder->method('count')->willReturn(0);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')
            ->willReturnCallback(function (Select $query) use (&$capturedSelects, $rdbSelectBuilder): RDBSelectBuilder {
                $capturedSelects[] = $query;

                return $rdbSelectBuilder;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($entity);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [Note::class, $noteRepo],
            ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntity')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);

        $helper = $this->createMock(Helper::class);
        $helper->method('getOnlyTeamEntityTypeList')->willReturn([]);
        $helper->method('getOnlyOwnEntityTypeList')->willReturn([]);
        $helper->method('getIgnoreScopeList')
            ->willReturnCallback(
                fn (User $u, bool $forParent = false): array => $forParent ? $ignoreParentScopes : $ignoreRelatedScopes
            );

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));

        return new RecordService(
            entityManager: $entityManager,
            user: $user,
            acl: $acl,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            helper: $helper,
            queryHelper: $queryHelper,
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
            selectBuilderFactory: $this->createMock(SelectBuilderFactory::class),
        );
    }

    private function createUserRecordService(
        EntityManager $entityManager,
        User $caller,
        Acl $acl,
        ?NoteAccessControl $noteAccessControl = null,
        ?Helper $helper = null,
        ?QueryHelper $queryHelper = null,
    ): UserRecordService {
        return new UserRecordService(
            entityManager: $entityManager,
            user: $caller,
            acl: $acl,
            userAclManagerProvider: $this->createMock(UserAclManagerProvider::class),
            noteAccessControl: $noteAccessControl ?? $this->createMock(NoteAccessControl::class),
            helper: $helper ?? $this->createMock(Helper::class),
            queryHelper: $queryHelper ?? $this->createMock(QueryHelper::class),
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
        );
    }

    /**
     * @param string[] $teamIdList
     */
    private function createUserMock(
        string $id,
        bool $isPortal,
        bool $isEffectiveAdmin,
        array $teamIdList = [],
    ): User {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('hasId')->willReturn($id !== '');
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('isEffectiveAdmin')->willReturn($isEffectiveAdmin);
        $user->method('isAdmin')->willReturn($isEffectiveAdmin);
        $user->method('getTeamIdList')->willReturn($teamIdList);

        return $user;
    }

    private function createNoteMock(
        string $id,
        ?int $number,
        string $type = Note::TYPE_POST,
        ?string $parentType = null,
        ?string $parentId = null,
        ?string $relatedType = null,
        ?string $relatedId = null,
    ): Note {
        $note = $this->createMock(Note::class);
        $note->method('getId')->willReturn($id);
        $note->method('has')
            ->willReturnCallback(fn (string $attribute): bool => $attribute === Note::FIELD_NUMBER);
        $note->method('get')
            ->willReturnCallback(fn (string $attribute): mixed => $attribute === Note::FIELD_NUMBER ? $number : null);

        if ($number !== null) {
            $note->method('getNumber')->willReturn($number);
        } else {
            $note->method('getNumber')
                ->willThrowException(new TypeError('Return value must be of type int, null returned'));
        }

        $note->method('getType')->willReturn($type);
        $note->method('getParentType')->willReturn($parentType);
        $note->method('getParentId')->willReturn($parentId);
        $note->method('getRelatedType')->willReturn($relatedType);
        $note->method('getRelatedId')->willReturn($relatedId);

        return $note;
    }

    private function createEntityMock(string $entityType, string $id): Entity
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getId')->willReturn($id);
        $entity->method('getEntityType')->willReturn($entityType);

        return $entity;
    }

    /**
     * Configures `hasRepository()` and `getRDBRepository()->where(['id' => $ids])->find()`
     * on a mocked EntityManager.
     *
     * @param EntityManager&\PHPUnit\Framework\MockObject\MockObject $entityManager
     * @param array<string, array<int|string, Entity>> $entitiesByType
     * @param array<string, list<list<string>>> $recordedBatchQueries
     */
    private function configureEntityBatchRepositories(
        EntityManager $entityManager,
        array $entitiesByType,
        array &$recordedBatchQueries = [],
    ): void {
        $entityManager->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => array_key_exists($type, $entitiesByType));

        $entityManager->method('getRDBRepository')
            ->willReturnCallback(function (string $type) use ($entitiesByType, &$recordedBatchQueries): RDBRepository {
                $entities = $entitiesByType[$type] ?? [];
                $repo = $this->createMock(RDBRepository::class);
                $repo->method('where')
                    ->willReturnCallback(function (mixed $clause) use ($type, $entities, &$recordedBatchQueries): RDBSelectBuilder {
                        $ids = [];

                        if (is_array($clause) && isset($clause['id'])) {
                            $rawIds = is_array($clause['id']) ? $clause['id'] : [$clause['id']];
                            foreach ($rawIds as $rawId) {
                                $ids[] = (string) $rawId;
                            }
                        }

                        $recordedBatchQueries[$type][] = $ids;

                        $found = [];

                        foreach ($ids as $id) {
                            if (isset($entities[$id])) {
                                $found[] = $entities[$id];
                            }
                        }

                        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
                        $selectBuilder->method('find')
                            ->willReturn(new EntityCollection($found, $type));

                        return $selectBuilder;
                    });

                return $repo;
            });
    }

    /**
     * @param Note[] $notes
     * @return SthCollection<Note>
     */
    private function createSthCollectionMock(array $notes): SthCollection
    {
        /** @var SthCollection<Note>&\PHPUnit\Framework\MockObject\MockObject $collection */
        $collection = $this->createMock(SthCollection::class);
        $collection->method('getIterator')->willReturn(new ArrayIterator($notes));

        return $collection;
    }
}
