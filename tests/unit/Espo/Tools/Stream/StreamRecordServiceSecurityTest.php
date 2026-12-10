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
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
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
        $noteAccessControl->method('apply')
            ->willReturnCallback(function (Note $note, User $u) use (&$noteAccessControlUsers, &$noteAccessControlNotes): void {
                $noteAccessControlUsers[] = $u;
                $noteAccessControlNotes[] = $note;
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
        $noteAccessControl->method('apply')
            ->willReturnCallback(function (Note $note, User $u) use (&$noteAccessControlUsers): void {
                $noteAccessControlUsers[] = $u;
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
        $entityManager->method('getEntityById')
            ->with(Account::ENTITY_TYPE, 'acc-1')
            ->willReturn($account);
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
        $noteAccessControl->expects($this->once())->method('apply')->with($note, $admin);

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
        $noteAccessControl->expects($this->once())->method('apply')->with($note, $portalUser);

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
        $entityManager->method('hasRepository')->with(Account::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')
            ->willReturnCallback(fn (string $entityType, string $id): ?Entity => match ($entityType . ':' . $id) {
                Account::ENTITY_TYPE . ':secret-1' => $secretAccount1,
                Account::ENTITY_TYPE . ':secret-2' => $secretAccount2,
                Account::ENTITY_TYPE . ':public-1' => $publicAccount,
                default => null,
            });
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
        $noteAccessControl->expects($this->exactly(3))->method('apply');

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
        $entityManager->method('hasRepository')->with(Account::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')
            ->willReturnCallback(fn (string $entityType, string $id): ?Entity => match ($entityType . ':' . $id) {
                Account::ENTITY_TYPE . ':acc-ok' => $okAccount,
                Account::ENTITY_TYPE . ':acc-lost' => $lostAccount,
                default => null,
            });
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
        $account = $this->createMock(Account::class);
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
        $acl->method('checkEntityRead')->with($account)->willReturn(false);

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
        $entityManager->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);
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

        $relatedLookupCounts = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('hasRepository')
            ->willReturnCallback(fn (string $entityType): bool => $entityType !== 'MissingRepoEntity');
        $entityManager->method('getEntityById')
            ->willReturnCallback(function (string $entityType, string $id) use (
                $account,
                $forbiddenEmail,
                $forbiddenOpportunity,
                $allowedOpportunity,
                &$relatedLookupCounts,
            ): ?Entity {
                $key = $entityType . ':' . $id;
                $relatedLookupCounts[$key] = ($relatedLookupCounts[$key] ?? 0) + 1;

                return match ($key) {
                    Account::ENTITY_TYPE . ':acc-1' => $account,
                    Email::ENTITY_TYPE . ':email-secret' => $forbiddenEmail,
                    Opportunity::ENTITY_TYPE . ':opp-secret' => $forbiddenOpportunity,
                    Opportunity::ENTITY_TYPE . ':opp-own' => $allowedOpportunity,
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

        $result = $service->find(SearchParams::create()->withMaxSize(10));

        // Only allowed Opportunity note and deleted Account-related (read=all) note remain.
        $returnedNotes = iterator_to_array($result->getCollection());
        $this->assertSame([$allowedOppNote, $deletedAllRelatedNote], $returnedNotes);

        // Per-request related cache must deduplicate the 2 notes referencing Email/email-secret to 1 DB lookup.
        $this->assertSame(1, $relatedLookupCounts[Email::ENTITY_TYPE . ':email-secret'] ?? 0);
        // Missing repository must fail closed before calling getEntityById.
        $this->assertArrayNotHasKey('MissingRepoEntity:missing-1', $relatedLookupCounts);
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
        $entityManager->method('hasRepository')
            ->with(Account::ENTITY_TYPE)
            ->willReturn(true);
        $entityManager->method('getEntityById')
            ->with(Account::ENTITY_TYPE, 'acc-stream-only')
            ->willReturn($streamOnlyAccount);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        // Simulate Note\AccessChecker::checkEntityRead returning true because stream=true on parent,
        // while checkEntityRead($streamOnlyAccount) is FALSE!
        $acl->method('checkEntityStream')->with($streamOnlyAccount)->willReturn(true);
        $acl->method('checkEntityRead')
            ->willReturnCallback(function (Entity $entity) use ($targetUser, $streamOnlyAccount, $note): bool {
                if ($entity === $targetUser || $entity === $note) {
                    return true;
                }

                if ($entity === $streamOnlyAccount) {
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

        $parentLoads = 0;
        $relatedLoads = 0;
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('hasRepository')
            ->willReturnCallback(
                fn (string $type): bool => in_array($type, [Account::ENTITY_TYPE, Email::ENTITY_TYPE], true)
            );
        $entityManager->method('getEntityById')
            ->willReturnCallback(function (string $type, string $id) use (
                $publicAccount,
                $secretEmail,
                &$parentLoads,
                &$relatedLoads,
            ): ?Entity {
                if ($type === Account::ENTITY_TYPE && $id === 'public-1') {
                    $parentLoads++;

                    return $publicAccount;
                }

                if ($type === Email::ENTITY_TYPE && $id === 'email-secret') {
                    $relatedLoads++;

                    return $secretEmail;
                }

                return null;
            });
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
        $this->assertSame(1, $parentLoads);
        $this->assertSame(1, $relatedLoads);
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

        $oppLoads = 0;
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('hasRepository')
            ->willReturnCallback(
                fn (string $type): bool => in_array(
                    $type,
                    [Account::ENTITY_TYPE, Email::ENTITY_TYPE, Lead::ENTITY_TYPE, Opportunity::ENTITY_TYPE],
                    true
                )
            );
        $entityManager->method('getEntityById')
            ->willReturnCallback(function (string $type, string $id) use ($account, $allowedOpp, &$oppLoads): ?Entity {
                if ($type === 'GhostScope') {
                    $this->fail('Must not call getEntityById for relatedType without repository.');
                }

                if ($type === Account::ENTITY_TYPE && $id === 'acc-1') {
                    return $account;
                }

                if ($type === Opportunity::ENTITY_TYPE && $id === 'opp-ok') {
                    $oppLoads++;

                    return $allowedOpp;
                }

                return null;
            });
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

        $this->assertSame(1, $oppLoads, 'Related entity ACL cache must deduplicate repeated lookups.');
        $this->assertSame(
            [$deletedLeadNote, $oppNote1, $oppNote2, $plainNoteAfter],
            iterator_to_array($result->getCollection()),
        );
    }

    public function testGlobalRecordServiceFilterChecksParentBeforeRelatedAndPopulatesIgnoreListWithoutRelatedQueries(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);

        $deniedAccount = $this->createMock(Account::class);
        $allowedAccount = $this->createMock(Account::class);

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

        $emailLookups = 0;
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getEntityById')
            ->willReturnCallback(function (string $type, string $id) use ($deniedAccount, $allowedAccount, &$emailLookups): ?Entity {
                if ($type === Email::ENTITY_TYPE) {
                    $emailLookups++;

                    return null;
                }

                if ($type === Account::ENTITY_TYPE && $id === 'acc-secret') {
                    return $deniedAccount;
                }

                if ($type === Account::ENTITY_TYPE && $id === 'acc-ok') {
                    return $allowedAccount;
                }

                return null;
            });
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
        $this->assertSame(0, $emailLookups);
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

    private function createUserMock(string $id, bool $isPortal, bool $isEffectiveAdmin): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('isEffectiveAdmin')->willReturn($isEffectiveAdmin);
        $user->method('isAdmin')->willReturn($isEffectiveAdmin);
        $user->method('getTeamIdList')->willReturn([]);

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
