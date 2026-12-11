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
use Espo\Core\Acl\Table;
use Espo\Core\Select\SearchParams;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\Union;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\QueryComposerWrapper;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\SthCollection;
use Espo\Tools\Stream\GlobalRecordService;
use Espo\Tools\Stream\MassNotePreparator;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService\Helper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use PHPUnit\Framework\TestCase;

class GlobalRecordServiceTest extends TestCase
{
    public function testFindExcludesUnreadableRelatedScopesAndEmailNotesInSqlAndFilter(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $account = $this->createMock(Entity::class);

        // Forbidden related note appears BEFORE an allowed note on the SAME parent Account A,
        // and an EmailReceived note appears AFTER the allowed note (when Account A is in $allowList).
        $leadRelatedNote = $this->createNoteStub('n-lead', 300, 'Account', 'acc-1', 'Lead', Note::TYPE_CREATE_RELATED);
        $allowedPostNote = $this->createNoteStub('n-post', 200, 'Account', 'acc-1', null, Note::TYPE_POST);
        $emailNote = $this->createNoteStub('n-email', 100, 'Account', 'acc-1', Email::ENTITY_TYPE, Note::TYPE_EMAIL_RECEIVED);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            function (string $scope, ?string $action = null): bool {
                if ($scope === GlobalRecordService::SCOPE_NAME || $scope === 'Account') {
                    return true;
                }

                return false;
            }
        );
        $acl->method('tryCheck')->willReturnCallback(
            fn (string $scope, ?string $action = null): bool => $scope === 'Account'
        );
        $acl->method('checkEntityStream')->with($account)->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes')->willReturn([
            'Account' => ['entity' => true, 'stream' => true],
            'Lead' => ['entity' => true, 'stream' => true],
        ]);

        $capturedUnions = [];
        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturnCallback(
            function (Query $query) use (&$capturedUnions): string {
                $capturedUnions[] = $query;

                return 'SELECT 1';
            }
        );

        $callCount = 0;
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturnCallback(
            function () use (&$callCount, $leadRelatedNote, $allowedPostNote, $emailNote): SthCollection {
                $callCount++;
                $items = $callCount === 1 ? [$leadRelatedNote, $allowedPostNote, $emailNote] : [];

                $sth = $this->createMock(SthCollection::class);
                $sth->method('getIterator')->willReturn(new ArrayIterator($items));

                return $sth;
            }
        );

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);
        $entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($account);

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
        $helper->method('getIgnoreScopeList')->with($user)->willReturn(['Lead', Email::ENTITY_TYPE]);

        $service = new GlobalRecordService(
            $acl,
            $user,
            $metadata,
            $entityManager,
            $queryHelper,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $helper,
        );

        $result = $service->find(SearchParams::create()->withMaxSize(10));

        $ids = [];
        foreach ($result->getCollection() as $note) {
            $ids[] = $note->getId();
        }

        // Only the allowed Account post survives; Lead-related note did not poison ignoreList for Account,
        // and EmailReceived note did not bypass via Account allowList.
        $this->assertSame(['n-post'], $ids);

        $this->assertNotEmpty($capturedUnions);
        $this->assertInstanceOf(Union::class, $capturedUnions[0]);
        $queriesRaw = array_map(
            fn (\Espo\ORM\Query\Select $q): array => $q->getRaw(),
            $capturedUnions[0]->getRaw()['queries']
        );
        $rawJson = json_encode($queriesRaw);
        $this->assertIsString($rawJson);
        $this->assertStringContainsString('"relatedType!=":["Lead","Email"]', $rawJson);
        $this->assertStringContainsString('EmailReceived', $rawJson);
        $this->assertStringContainsString('EmailSent', $rawJson);
    }

    public function testFindFiltersUnknownRelatedTypeWithoutThrowingNotImplemented(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $account = $this->createMock(Entity::class);
        $unknownRelatedNote = $this->createNoteStub('n-old', 200, 'Account', 'acc-1', 'RemovedCustomEntity', Note::TYPE_CREATE_RELATED);
        $allowedPostNote = $this->createNoteStub('n-ok', 100, 'Account', 'acc-1', null, Note::TYPE_POST);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            function (string $scope, ?string $action = null): bool {
                if ($scope === 'RemovedCustomEntity') {
                    throw new Acl\Exceptions\NotImplemented("Not implemented for 'RemovedCustomEntity'.");
                }

                return $scope === GlobalRecordService::SCOPE_NAME || $scope === 'Account';
            }
        );
        $acl->method('tryCheck')->willReturnCallback(
            fn (string $scope, ?string $action = null): bool => $scope === 'Account'
        );
        $acl->method('checkEntityStream')->with($account)->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes')->willReturn([
            'Account' => ['entity' => true, 'stream' => true],
        ]);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $callCount = 0;
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturnCallback(
            function () use (&$callCount, $unknownRelatedNote, $allowedPostNote): SthCollection {
                $callCount++;
                $items = $callCount === 1 ? [$unknownRelatedNote, $allowedPostNote] : [];

                $sth = $this->createMock(SthCollection::class);
                $sth->method('getIterator')->willReturn(new ArrayIterator($items));

                return $sth;
            }
        );

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);
        $entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($account);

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
        $helper->method('getIgnoreScopeList')->with($user)->willReturn([]);

        $service = new GlobalRecordService(
            $acl,
            $user,
            $metadata,
            $entityManager,
            $queryHelper,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $helper,
        );

        $result = $service->find(SearchParams::create()->withMaxSize(10));

        $ids = [];
        foreach ($result->getCollection() as $note) {
            $ids[] = $note->getId();
        }

        $this->assertSame(['n-ok'], $ids);
    }

    public function testFindSkipsBelongToParentQueryWhenEntityTypeListIsEmpty(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            fn (string $scope, ?string $action = null): bool => $scope === GlobalRecordService::SCOPE_NAME
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes')->willReturn([
            'Account' => ['entity' => true, 'stream' => true],
        ]);

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');

        $sth = $this->createMock(SthCollection::class);
        $sth->method('getIterator')->willReturn(new ArrayIterator([]));

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturn($sth);

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            fn (?string $entityType, array $list): EntityCollection => new EntityCollection($list, $entityType)
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $entityManager->method('getCollectionFactory')->willReturn($collectionFactory);
        $entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')->willReturn(SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number', 'data']);
        $queryHelper->method('buildPostedToUserQuery')->willReturn(SelectBuilder::create()->from(Note::ENTITY_TYPE)->build());
        $queryHelper->method('buildPostedByUserQuery')->willReturn(SelectBuilder::create()->from(Note::ENTITY_TYPE)->build());
        $queryHelper->method('buildPostedToPortalQuery')->willReturn(null);
        $queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);
        $queryHelper->expects($this->never())->method('buildAccessQueries');

        $helper = $this->createMock(Helper::class);
        $helper->method('getIgnoreScopeList')->with($user)->willReturn(['Account']);

        $service = new GlobalRecordService(
            $acl,
            $user,
            $metadata,
            $entityManager,
            $queryHelper,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $helper,
        );

        $result = $service->find(SearchParams::create()->withMaxSize(10));

        $this->assertCount(0, $result->getCollection());
    }

    private function createNoteStub(
        string $id,
        int $number,
        ?string $parentType,
        ?string $parentId,
        ?string $relatedType,
        string $type
    ): Note {
        $note = $this->createMock(Note::class);
        $note->method('getId')->willReturn($id);
        $note->method('getNumber')->willReturn($number);
        $note->method('getParentType')->willReturn($parentType);
        $note->method('getParentId')->willReturn($parentId);
        $note->method('getRelatedType')->willReturn($relatedType);
        $note->method('getType')->willReturn($type);

        return $note;
    }
}
