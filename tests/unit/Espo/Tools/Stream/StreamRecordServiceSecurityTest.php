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
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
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
use ReflectionMethod;
use stdClass;
use TypeError;

class StreamRecordServiceSecurityTest extends TestCase
{
    public function testUserRecordServiceFindRejectsDeniedUserPermission(): void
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
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_TEAM);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(false);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $portalCaller,
            acl: $acl,
        );

        $this->expectException(Forbidden::class);

        $service->find('internal-1', SearchParams::create()->withMaxSize(20));
    }

    public function testUserRecordServiceFindRejectsLevelNoUserPermissionBeforeDbLookup(): void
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
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_NO);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
        );

        $this->expectException(Forbidden::class);

        $service->find('non-existent-user', SearchParams::create()->withMaxSize(10));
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

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthCollection)
            ->willReturn(new EntityCollection([$allowedNote, $forbiddenNote], Note::ENTITY_TYPE));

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
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('tryCheck')
            ->willReturnCallback(
                fn (Entity|string $target, ?string $action = null): bool =>
                    $target === $allowedNote && $action === Table::ACTION_READ
            );

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')
            ->willReturnCallback(function (User $u, bool $forParent = false) use ($caller): array {
                if ($u === $caller) {
                    return $forParent ? [Email::ENTITY_TYPE, Lead::ENTITY_TYPE] : [Email::ENTITY_TYPE];
                }

                return [];
            });

        $accessQueryBuilders = [];

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $queryHelper->method('buildAccessQueries')
            ->willReturnCallback(
                function (User $u, SelectBuilder $baseBuilder, array &$queryList, bool $super = false) use (
                    &$accessQueryBuilders,
                ): void {
                    $built = $baseBuilder->build();
                    $accessQueryBuilders[] = $built;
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

        $noteAccessControlUsers = [];
        $noteAccessControlNotes = [];
        $noteAccessControl = $this->createMock(NoteAccessControl::class);
        $noteAccessControl->expects($this->once())
            ->method('apply')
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

        // 1. Caller's ignore scopes (Email + Lead) must be applied on base/subscription queries.
        $this->assertNotEmpty($accessQueryBuilders);
        $whereJson = json_encode($accessQueryBuilders[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($whereJson);
        $this->assertStringContainsString('Email', $whereJson);
        $this->assertStringContainsString('Lead', $whereJson);
        $this->assertStringContainsString(Note::TYPE_EMAIL_RECEIVED, $whereJson);

        // 2. Forbidden note must be filtered out; allowed note must remain.
        $returnedNotes = iterator_to_array($result->getCollection());
        $this->assertCount(1, $returnedNotes);
        $this->assertSame($allowedNote, $returnedNotes[0]);

        // 3. NoteAccessControl MUST be applied with caller ($this->user), never target user.
        $this->assertSame([$caller], $noteAccessControlUsers);
        $this->assertSame([$allowedNote], $noteAccessControlNotes);
    }

    public function testUserRecordServiceFindOwnRejectsDeniedUserPermission(): void
    {
        $portalCaller = $this->createUserMock('portal-1', isPortal: true, isEffectiveAdmin: false);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: false);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('target-1')->willReturn($targetUser);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
            ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_TEAM);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(false);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $portalCaller,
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
            ->willReturn(new EntityCollection([$allowedNote, $forbiddenNote], Note::ENTITY_TYPE));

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
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('tryCheck')
            ->willReturnCallback(
                fn (Entity|string $target, ?string $action = null): bool =>
                    $target === $allowedNote && $action === Table::ACTION_READ
            );

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')
            ->willReturnCallback(function (User $u, bool $forParent = false) use ($caller): array {
                if ($u === $caller) {
                    return $forParent ? [Email::ENTITY_TYPE, Opportunity::ENTITY_TYPE] : [Email::ENTITY_TYPE];
                }

                return [];
            });

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);

        $noteAccessControlUsers = [];
        $noteAccessControl = $this->createMock(NoteAccessControl::class);
        $noteAccessControl->expects($this->once())
            ->method('apply')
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

        $this->assertInstanceOf(Union::class, $capturedUnion);
        /** @var Select[] $subQueries */
        $subQueries = $capturedUnion->getRaw()['queries'] ?? [];
        $this->assertNotEmpty($subQueries);
        $whereJson = json_encode($subQueries[0]->getRaw()['whereClause'] ?? []);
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
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')
            ->willReturnCallback(
                fn (User $u, bool $forParent = false): array =>
                    $forParent ? [Opportunity::ENTITY_TYPE] : []
            );

        $service = $this->createUserRecordService(
            entityManager: $this->createMock(EntityManager::class),
            caller: $user,
            acl: $this->createMock(Acl::class),
            helper: $helper,
        );

        $method = new ReflectionMethod($service, 'getSubscriptionIgnoreWhereClause');
        $whereClause = $method->invoke($service, $user);

        $this->assertIsArray($whereClause);
        $whereJson = json_encode($whereClause);
        $this->assertIsString($whereJson);
        $this->assertStringContainsString('parentType!=', $whereJson);
        $this->assertStringContainsString('Opportunity', $whereJson);
        $this->assertStringNotContainsString('relatedType!=', $whereJson);
    }

    public function testGlobalRecordServiceRejectsDeniedGlobalStreamScope(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true, isEffectiveAdmin: false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(GlobalRecordService::SCOPE_NAME)->willReturn(false);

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
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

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

        $metadata = $this->createScopesMetadataMock([
            Account::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
            Contact::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
            Lead::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
            Email::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => false],
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->willReturnCallback(function (string $scope, ?string $action = null): bool {
                if ($scope === GlobalRecordService::SCOPE_NAME || $scope === Account::ENTITY_TYPE) {
                    return true;
                }

                if ($scope === Contact::ENTITY_TYPE) {
                    return $action === Table::ACTION_READ;
                }

                return false;
            });
        $acl->method('tryCheck')
            ->willReturnCallback(fn (Entity|string $target): bool => $target === $account);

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
        $this->configureEntityRepositories($entityManager, [
            Account::ENTITY_TYPE => ['acc-1' => $account],
        ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $capturedParentSelects = [];
        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);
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
        $rawWhere = $capturedSelects[0]->getRaw()['whereClause'] ?? [];
        $ignoreClauseJson = json_encode($rawWhere[0] ?? []);
        $this->assertIsString($ignoreClauseJson);

        $this->assertStringContainsString('parentType!=', $ignoreClauseJson);
        $this->assertStringContainsString('Opportunity', $ignoreClauseJson);
        $this->assertStringNotContainsString('relatedType!=', $ignoreClauseJson);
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

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);

        $service = new RecordService(
            entityManager: $entityManager,
            user: $user,
            acl: $acl,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            helper: $this->createMock(Helper::class),
            queryHelper: $queryHelper,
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
        $acl->method('checkEntity')
            ->willReturnCallback(fn (Entity $e, ?string $action = null): bool => $action === Table::ACTION_STREAM);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);

        $service = new RecordService(
            entityManager: $entityManager,
            user: $user,
            acl: $acl,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            helper: $this->createMock(Helper::class),
            queryHelper: $queryHelper,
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
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('checkAdmin')->willReturn(true);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $accessQueryUsers = [];
        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);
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
            ->method('apply')
            ->with($note, $admin);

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
        $acl->method('checkAdmin')->willReturn(false);

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);
        $helper->method('getNotAllEntityTypeList')->with($portalUser)->willReturn([Lead::ENTITY_TYPE]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);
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
            ->method('apply')
            ->with($note, $portalUser);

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

        $metadata = $this->createScopesMetadataMock([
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
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);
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

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);

        $service = new RecordService(
            entityManager: $entityManager,
            user: $user,
            acl: $acl,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            helper: $this->createMock(Helper::class),
            queryHelper: $queryHelper,
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
            selectBuilderFactory: $this->createMock(SelectBuilderFactory::class),
        );

        $this->expectException(Forbidden::class);

        $service->findUpdates(Account::ENTITY_TYPE, 'acc-1', SearchParams::create());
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
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_NO);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
        );

        $this->expectException(Forbidden::class);

        $service->findOwn('non-existent-user', SearchParams::create()->withMaxSize(10));
    }

    public function testUserRecordServiceCrossUserCursorPaginationPreservesHasMore(): void
    {
        $caller = $this->createUserMock('caller-1', isPortal: false, isEffectiveAdmin: false);
        $targetUser = $this->createUserMock('target-1', isPortal: false, isEffectiveAdmin: true);

        // Batch 1: 50 forbidden notes (matches MIN_FILTER_BATCH_SIZE = 50).
        $batch1Notes = [];
        for ($i = 0; $i < 50; $i++) {
            $batch1Notes[] = $this->createNoteMock(
                id: 'forb-' . $i,
                number: 200 - $i,
                parentType: Account::ENTITY_TYPE,
                parentId: 'secret-' . ($i % 2),
            );
        }

        // Batch 2: 3 allowed notes (maxSize=2 needs 3 to detect TOTAL_HAS_MORE).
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
        $acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_ALL);
        $acl->method('checkUserPermission')->with($targetUser, Permission::USER)->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('tryCheck')
            ->willReturnCallback(
                fn (Entity|string $entity, ?string $action = null): bool =>
                    $entity instanceof Note && $entity->getParentId() === 'public-1' && $action === Table::ACTION_READ
            );

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);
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

        $appliedNotes = [];
        $noteAccessControl = $this->createMock(NoteAccessControl::class);
        $noteAccessControl->method('apply')
            ->willReturnCallback(function (Note $n, User $u) use (&$appliedNotes, $caller): void {
                $this->assertSame($caller, $u);
                $appliedNotes[] = $n->getId();
            });

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            noteAccessControl: $noteAccessControl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->find('target-1', SearchParams::create()->withMaxSize(2));

        // 1. Both batches executed; second batch used number< keyset cursor.
        $this->assertSame(2, $batchCall);
        $this->assertCount(2, $capturedUnions);
        /** @var Select[] $batch2Queries */
        $batch2Queries = $capturedUnions[1]->getRaw()['queries'] ?? [];
        $this->assertNotEmpty($batch2Queries);
        $batch2Json = json_encode($batch2Queries[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($batch2Json);
        $this->assertStringContainsString('"number<":151', $batch2Json);

        // 2. Page contains 2 allowed notes and preserves TOTAL_HAS_MORE (-1).
        $returned = iterator_to_array($result->getCollection());
        $this->assertSame([$allowed1, $allowed2], $returned);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
        $this->assertCount(3, $appliedNotes);
    }

    public function testGlobalRecordServiceFiltersParentNotesWhenStreamAllowedButReadDenied(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $note = $this->createNoteMock('note-1', 10, parentType: Account::ENTITY_TYPE, parentId: 'acc-1');

        $metadata = $this->createScopesMetadataMock([
            Account::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->willReturnCallback(
                fn (string $scope): bool => $scope === GlobalRecordService::SCOPE_NAME || $scope === Account::ENTITY_TYPE
            );
        // Entity-level: stream=true, read=false -> checkParentAccess MUST reject!
        $acl->method('tryCheck')
            ->willReturnCallback(
                fn (Entity|string $target, ?string $action = null): bool =>
                    $target === $account && $action === Table::ACTION_STREAM
            );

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
        $this->configureEntityRepositories($entityManager, [
            Account::ENTITY_TYPE => ['acc-1' => $account],
        ]);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);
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

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);

        $service = new RecordService(
            entityManager: $entityManager,
            user: $user,
            acl: $acl,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            helper: $this->createMock(Helper::class),
            queryHelper: $queryHelper,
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

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);

        $service = new RecordService(
            entityManager: $entityManager,
            user: $user,
            acl: $acl,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            helper: $this->createMock(Helper::class),
            queryHelper: $queryHelper,
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
            selectBuilderFactory: $this->createMock(SelectBuilderFactory::class),
        );

        $this->expectException(Forbidden::class);

        $service->findUpdates(User::ENTITY_TYPE, 'non-existent-user', SearchParams::create());
    }

    public function testGlobalRecordServiceEnforcesEntityReadOnRelatedRecords(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $forbiddenEmail = $this->createEntityMock(Email::ENTITY_TYPE, 'email-secret');
        $allowedEmail = $this->createEntityMock(Email::ENTITY_TYPE, 'email-public');
        $forbiddenOpp = $this->createEntityMock(Opportunity::ENTITY_TYPE, 'opp-secret');

        $noteAllowedEmail = $this->createNoteMock(
            id: 'note-ok-email',
            number: 100,
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'email-public',
        );
        $noteForbiddenEmail = $this->createNoteMock(
            id: 'note-forb-email',
            number: 99,
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            relatedType: Email::ENTITY_TYPE,
            relatedId: 'email-secret',
        );
        $noteForbiddenOpp = $this->createNoteMock(
            id: 'note-forb-opp',
            number: 98,
            type: Note::TYPE_CREATE_RELATED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            relatedType: Opportunity::ENTITY_TYPE,
            relatedId: 'opp-secret',
        );

        $metadata = $this->createScopesMetadataMock([
            Account::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
            Email::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => false],
            Opportunity::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('tryCheck')
            ->willReturnCallback(
                fn (Entity|string $target): bool => $target === $account || $target === $allowedEmail
            );

        $batch = $this->createSthCollectionMock([$noteAllowedEmail, $noteForbiddenEmail, $noteForbiddenOpp]);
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
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([[Note::class, $noteRepo]]);
        $this->configureEntityRepositories($entityManager, [
            Account::ENTITY_TYPE => ['acc-1' => $account],
            Email::ENTITY_TYPE => [
                'email-public' => $allowedEmail,
                'email-secret' => $forbiddenEmail,
            ],
            Opportunity::ENTITY_TYPE => ['opp-secret' => $forbiddenOpp],
        ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);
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

        $returned = iterator_to_array($result->getCollection());
        $this->assertSame([$noteAllowedEmail], $returned);
    }

    public function testGlobalRecordServiceCheckAccessHandlesNotImplementedCleanly(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);
        $note = $this->createNoteMock(
            id: 'note-non-acl',
            number: 10,
            parentType: 'NonAclScope',
            parentId: 'rec-1',
        );

        $metadata = $this->createScopesMetadataMock([]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->willReturnCallback(function (string $scope): bool {
                if ($scope === GlobalRecordService::SCOPE_NAME) {
                    return true;
                }

                throw new NotImplemented("Not implemented for $scope");
            });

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
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([[Note::class, $noteRepo]]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);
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

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('caller-1')->willReturn($caller);

        $sthCollection = $this->createSthCollectionMock($notes);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sthCollection);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')
            ->with($sthCollection)
            ->willReturn(new EntityCollection($notes, Note::ENTITY_TYPE));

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
        $acl->method('checkUserPermission')->with($caller, Permission::USER)->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('tryCheck')
            ->willReturnCallback(
                fn (Entity|string $e, ?string $action = null): bool =>
                    $e instanceof Note && str_starts_with($e->getId(), 'ok-') && $action === Table::ACTION_READ
            );

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);
        $queryHelper->method('buildBaseQueryBuilder')
            ->willReturnCallback(fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);

        $service = $this->createUserRecordService(
            entityManager: $entityManager,
            caller: $caller,
            acl: $acl,
            helper: $helper,
            queryHelper: $queryHelper,
        );

        $result = $service->findOwn('caller-1', SearchParams::create()->withOffset(5)->withMaxSize(2));

        $ids = array_map(fn (Note $n): string => $n->getId(), iterator_to_array($result->getCollection()));
        $this->assertSame(['ok-5', 'ok-6'], $ids);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $result->getTotal());
    }

    public function testGlobalRecordServiceEnforcesRelatedScopeReadForNonObjectScopesBeforeRepoLookup(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $note = $this->createNoteMock(
            id: 'note-non-object-rel',
            number: 10,
            type: Note::TYPE_CREATE_RELATED,
            parentType: Account::ENTITY_TYPE,
            parentId: 'acc-1',
            relatedType: 'CustomNonObject',
            relatedId: 'rec-1',
        );

        $metadata = $this->createScopesMetadataMock([
            Account::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
            'CustomNonObject' => ['entity' => true, 'object' => false],
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->willReturnCallback(
                fn (string $scope): bool => $scope === GlobalRecordService::SCOPE_NAME || $scope === Account::ENTITY_TYPE
            );
        $acl->method('tryCheck')->willReturnCallback(fn (Entity|string $e): bool => $e === $account);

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
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([[Note::class, $noteRepo]]);
        $this->configureEntityRepositories($entityManager, [
            Account::ENTITY_TYPE => ['acc-1' => $account],
        ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);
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

    public function testGlobalRecordServiceCheckAccessGuardsMissingParentRepository(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);
        $missingRepoParentNote = $this->createNoteMock(
            id: 'note-missing-repo',
            number: 10,
            parentType: 'NonExistentRepo',
            parentId: 'rec-1',
        );

        $metadata = $this->createScopesMetadataMock([]);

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
        $entityManager->method('hasRepository')->with('NonExistentRepo')->willReturn(false);
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);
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

    public function testRecordServiceFindAndFindUpdatesConvertScopeAclNotImplementedToForbidden(): void
    {
        $user = $this->createUserMock('user-1', isPortal: false, isEffectiveAdmin: false);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);

        // 1. RecordService::find() -> checkAccess() throws NotImplemented on checkScope(..., STREAM)
        $aclForFind = $this->createMock(Acl::class);
        $aclForFind->method('checkScope')
            ->willReturnCallback(static function (string $scope, ?string $action = null): bool {
                if ($action === Table::ACTION_STREAM) {
                    throw new NotImplemented();
                }

                return true;
            });

        $serviceForFind = new RecordService(
            entityManager: $entityManager,
            user: $user,
            acl: $aclForFind,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            helper: $this->createMock(Helper::class),
            queryHelper: $queryHelper,
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
            selectBuilderFactory: $this->createMock(SelectBuilderFactory::class),
        );

        try {
            $serviceForFind->find(Account::ENTITY_TYPE, 'acc-1', SearchParams::create());
            $this->fail('Expected Forbidden when checkScope throws NotImplemented in find().');
        } catch (Forbidden $e) {
            $this->assertStringContainsString('No stream access', $e->getMessage());
        }

        // 2. RecordService::findUpdates() -> throws NotImplemented on checkScope(..., READ)
        $aclForUpdates = $this->createMock(Acl::class);
        $aclForUpdates->method('getPermissionLevel')->with(Permission::AUDIT)->willReturn(Table::LEVEL_YES);
        $aclForUpdates->method('checkScope')->with(Account::ENTITY_TYPE, Table::ACTION_READ)->willThrowException(new NotImplemented());

        $serviceForUpdates = new RecordService(
            entityManager: $entityManager,
            user: $user,
            acl: $aclForUpdates,
            noteAccessControl: $this->createMock(NoteAccessControl::class),
            helper: $this->createMock(Helper::class),
            queryHelper: $queryHelper,
            noteHelper: $this->createMock(NoteHelper::class),
            massNotePreparator: $this->createMock(MassNotePreparator::class),
            selectBuilderFactory: $this->createMock(SelectBuilderFactory::class),
        );

        $this->expectException(Forbidden::class);

        $serviceForUpdates->findUpdates(Account::ENTITY_TYPE, 'acc-1', SearchParams::create());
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
        $queryHelper->method('isValidRdbEntityType')->willReturn(true);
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
     * @param array<string, array<string, mixed>> $scopes
     */
    private function createScopesMetadataMock(array $scopes): Metadata
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->willReturnCallback(static fn (string|array $key): mixed => $key === 'scopes' ? $scopes : null);

        return $metadata;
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
        $note->method('getData')->willReturn(new stdClass());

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
     * @param EntityManager&\PHPUnit\Framework\MockObject\MockObject $entityManager
     * @param array<string, array<int|string, Entity>> $entitiesByType
     */
    private function configureEntityRepositories(
        EntityManager $entityManager,
        array $entitiesByType,
    ): void {
        $entityManager->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => array_key_exists($type, $entitiesByType));

        $entityManager->method('getRepository')
            ->willReturnCallback(function (string $type): RDBRepository {
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('findOne')->willReturn(null);
                $repo = $this->createMock(RDBRepository::class);
                $repo->method('clone')->willReturn($sb);

                return $repo;
            });

        $entityManager->method('getEntityById')
            ->willReturnCallback(fn (string $type, string $id): ?Entity => $entitiesByType[$type][$id] ?? null);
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
