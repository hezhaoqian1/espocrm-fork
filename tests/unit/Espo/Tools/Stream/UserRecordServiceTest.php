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
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Select\SearchParams;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\CollectionFactory;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\QueryBuilder as OrmQueryBuilder;
use Espo\ORM\QueryComposer\QueryComposerWrapper;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Where\OrGroup;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Query\Union;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\SthCollection;
use Espo\Tools\Stream\MassNotePreparator;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService\Helper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use Espo\Tools\Stream\UserRecordService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class UserRecordServiceTest extends TestCase
{
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var User&MockObject */
    private User $viewer;
    /** @var Acl&MockObject */
    private Acl $acl;
    /** @var UserAclManagerProvider&MockObject */
    private UserAclManagerProvider $userAclManagerProvider;
    /** @var NoteAccessControl&MockObject */
    private NoteAccessControl $noteAccessControl;
    /** @var Helper&MockObject */
    private Helper $helper;
    /** @var QueryHelper&MockObject */
    private QueryHelper $queryHelper;
    /** @var NoteHelper&MockObject */
    private NoteHelper $noteHelper;
    /** @var MassNotePreparator&MockObject */
    private MassNotePreparator $massNotePreparator;
    private UserRecordService $service;

    /** @var list<Union> */
    private array $composedUnions = [];

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->viewer = $this->createMock(User::class);
        $this->acl = $this->createMock(Acl::class);
        $this->userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $this->noteAccessControl = $this->createMock(NoteAccessControl::class);
        $this->helper = $this->createMock(Helper::class);
        $this->queryHelper = $this->createMock(QueryHelper::class);
        $this->noteHelper = $this->createMock(NoteHelper::class);
        $this->massNotePreparator = $this->createMock(MassNotePreparator::class);
        $this->composedUnions = [];

        $this->viewer->method('hasId')->willReturn(true);
        $this->viewer->method('getId')->willReturn('u-viewer');
        $this->viewer->method('isPortal')->willReturn(false);
        $this->viewer->method('getTeamIdList')->willReturn([]);

        $this->entityManager
            ->method('getQueryBuilder')
            ->willReturnCallback(static fn (): OrmQueryBuilder => new OrmQueryBuilder());

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturnCallback(
            function (mixed $query): string {
                if ($query instanceof Union) {
                    $this->composedUnions[] = $query;
                }

                return 'SELECT 1';
            }
        );
        $this->entityManager->method('getQueryComposer')->willReturn($queryComposer);

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('createFromSthCollection')->willReturnCallback(
            static function (SthCollection $sth): EntityCollection {
                $items = [];

                foreach ($sth as $item) {
                    $items[] = $item;
                }

                return new EntityCollection($items, Note::ENTITY_TYPE);
            }
        );
        $this->entityManager->method('getCollectionFactory')->willReturn($collectionFactory);

        $this->queryHelper
            ->method('buildBaseQueryBuilder')
            ->willReturnCallback(static fn (): OrmSelectBuilder => OrmSelectBuilder::create()->from(Note::ENTITY_TYPE));
        $this->queryHelper->method('getUserQuerySelect')->willReturn(['id', 'number']);
        $this->queryHelper->method('buildPostedToUserQuery')->willReturn(
            OrmSelectBuilder::create()->from(Note::ENTITY_TYPE)->build()
        );
        $this->queryHelper->method('buildPostedByUserQuery')->willReturn(
            OrmSelectBuilder::create()->from(Note::ENTITY_TYPE)->build()
        );
        $this->queryHelper->method('buildPostedToGlobalQuery')->willReturn(null);
        $this->queryHelper->method('buildPostedToTeamsQuery')->willReturn(null);
        $this->queryHelper->method('buildRestrictedEmailNoteGuard')->willReturn(
            OrGroup::create(Cond::notEqual(Expr::column('type'), Expr::value(Note::TYPE_EMAIL_RECEIVED)))
        );

        $this->service = new UserRecordService(
            $this->entityManager,
            $this->viewer,
            $this->acl,
            $this->userAclManagerProvider,
            $this->noteAccessControl,
            $this->helper,
            $this->queryHelper,
            $this->noteHelper,
            $this->massNotePreparator,
        );
    }

    public function testFilteredFindBuildsAccessQueriesOnceAcrossCursorPaginationIterations(): void
    {
        $targetUser = $this->createTargetUser('u-target', isPortal: false);
        $this->configureViewerTargetAccess($targetUser);
        $this->helper->method('getIgnoreScopeList')->willReturn([]);

        // Queries are built ONCE before the cursor pagination loop (1x subscription + 1x super-parent = 2 calls),
        // even across 3 cursor pagination batches!
        $superFlags = [];
        $this->queryHelper->expects($this->exactly(2))
            ->method('buildAccessQueries')
            ->willReturnCallback(
                static function (
                    User $user,
                    OrmSelectBuilder $baseBuilder,
                    array &$queryList,
                    bool $super = false,
                ) use (&$superFlags): void {
                    $superFlags[] = $super;
                    $queryList[] = (clone $baseBuilder)->build();
                }
            );
        $this->queryHelper->expects($this->once())->method('buildPostedToPortalQuery')->willReturn(null);

        // MIN_FILTER_BATCH_SIZE = 50 for offset=0:
        // Batch 0: 50 denied notes (numbers 200..151 -> cursor advances to < 151)
        // Batch 1: 50 denied notes (numbers 150..101 -> cursor advances to < 101)
        // Batch 2: 2 allowed notes (numbers 50, 49 -> finishes)
        $batch0 = [];
        for ($i = 0; $i < 50; $i++) {
            $batch0[] = $this->createNoteMock("n-d0-$i", 200 - $i, 'Account', 'acc-denied');
        }

        $batch1 = [];
        for ($i = 0; $i < 50; $i++) {
            $batch1[] = $this->createNoteMock("n-d1-$i", 150 - $i, 'Account', 'acc-denied');
        }

        $allowedNote1 = $this->createNoteMock('n-ok-1', 50, 'Account', 'acc-allowed');
        $allowedNote2 = $this->createNoteMock('n-ok-2', 49, 'Account', 'acc-allowed');
        $batch2 = [$allowedNote1, $allowedNote2];

        $this->mockNoteBatches($targetUser, [$batch0, $batch1, $batch2]);

        $this->acl->method('tryCheck')->willReturnCallback(
            static fn (mixed $subject, ?string $action = null): bool =>
                $subject === $allowedNote1 || $subject === $allowedNote2
        );

        $scrubbedNotes = [];
        $this->noteAccessControl->expects($this->exactly(2))
            ->method('apply')
            ->willReturnCallback(
                function (Note $note, User $user) use (&$scrubbedNotes): void {
                    $this->assertSame($this->viewer, $user);
                    $scrubbedNotes[] = $note->getId();
                }
            );
        $this->noteHelper->expects($this->once())
            ->method('prepareCollection')
            ->with(
                $this->callback(static function (iterable $notes): bool {
                    $ids = [];

                    foreach ($notes as $note) {
                        $ids[] = $note->getId();
                    }

                    return $ids === ['n-ok-1', 'n-ok-2'];
                }),
                $this->acl,
            );
        $this->massNotePreparator->expects($this->once())->method('prepare');

        $result = $this->service->find('u-target', SearchParams::create()->withMaxSize(2));

        $ids = [];
        foreach ($result->getCollection() as $note) {
            $ids[] = $note->getId();
        }

        $this->assertSame(['n-ok-1', 'n-ok-2'], $ids);
        $this->assertSame(['n-ok-1', 'n-ok-2'], $scrubbedNotes);
        $this->assertSame([false, true], $superFlags);
        $this->assertCount(3, $this->composedUnions);
    }

    public function testFilteredFindBuildsPortalQueriesAndNotAllListOnceAcrossPaginationIterations(): void
    {
        $portalTarget = $this->createTargetUser('u-portal-target', isPortal: true);
        $this->configureViewerTargetAccess($portalTarget);
        $this->helper->method('getIgnoreScopeList')->willReturn([]);

        $portalAclManager = $this->createMock(AclManager::class);
        $portalAclManager->expects($this->once())
            ->method('check')
            ->with($portalTarget, Email::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $this->userAclManagerProvider->expects($this->once())
            ->method('get')
            ->with($portalTarget)
            ->willReturn($portalAclManager);

        // Portal subscription & posted-to-portal query builders run ONLY ONCE across 2 pagination batches!
        $this->helper->expects($this->once())
            ->method('getNotAllEntityTypeList')
            ->with($portalTarget)
            ->willReturn(['Opportunity']);
        $this->queryHelper->expects($this->never())->method('buildAccessQueries');
        $this->queryHelper->expects($this->once())
            ->method('buildPostedToPortalQuery')
            ->with($portalTarget, $this->isInstanceOf(OrmSelectBuilder::class))
            ->willReturnCallback(
                static fn (User $user, OrmSelectBuilder $builder): Select => (clone $builder)->build()
            );

        $batch0 = [];
        for ($i = 0; $i < 50; $i++) {
            $batch0[] = $this->createNoteMock("n-p0-$i", 100 - $i, 'Case', 'case-denied');
        }
        $allowedNote = $this->createNoteMock('n-p-ok', 50, 'Case', 'case-allowed');
        $batch1 = [$allowedNote];

        $this->mockNoteBatches($portalTarget, [$batch0, $batch1]);

        $this->acl->method('tryCheck')->willReturnCallback(
            static fn (mixed $subject, ?string $action = null): bool => $subject === $allowedNote
        );

        $this->noteAccessControl->expects($this->once())->method('apply')->with($allowedNote, $this->viewer);
        $this->noteHelper->expects($this->once())
            ->method('prepareCollection')
            ->with(
                $this->callback(static function (iterable $notes) use ($allowedNote): bool {
                    $list = [];

                    foreach ($notes as $note) {
                        $list[] = $note;
                    }

                    return $list === [$allowedNote];
                }),
                $this->acl,
            );
        $this->massNotePreparator->expects($this->once())->method('prepare');

        $result = $this->service->find('u-portal-target', SearchParams::create()->withMaxSize(2));

        $ids = [];
        foreach ($result->getCollection() as $note) {
            $ids[] = $note->getId();
        }

        $this->assertSame(['n-p-ok'], $ids);
        $this->assertCount(2, $this->composedUnions);
    }

    public function testCrossUserFindAndFindOwnEnforceCallerNoteAclAndPortalInternalGuard(): void
    {
        // Configure portal caller viewing another user's stream / own notes.
        $portalViewer = $this->createMock(User::class);
        $portalViewer->method('hasId')->willReturn(true);
        $portalViewer->method('getId')->willReturn('u-portal-viewer');
        $portalViewer->method('isPortal')->willReturn(true);
        $portalViewer->method('getTeamIdList')->willReturn([]);

        $service = new UserRecordService(
            $this->entityManager,
            $portalViewer,
            $this->acl,
            $this->userAclManagerProvider,
            $this->noteAccessControl,
            $this->helper,
            $this->queryHelper,
            $this->noteHelper,
            $this->massNotePreparator,
        );

        $targetUser = $this->createTargetUser('u-target', isPortal: false);
        $this->configureViewerTargetAccess($targetUser);
        $this->helper->method('getIgnoreScopeList')->willReturn([]);
        $this->queryHelper->method('buildAccessQueries')->willReturnCallback(
            static function (User $user, OrmSelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = (clone $baseBuilder)->build();
            }
        );
        $this->queryHelper->method('buildPostedToPortalQuery')->willReturn(null);

        $deniedBrokenRel = $this->createNoteMock('n-rel-null', 100, 'Account', 'acc-ok', 'Opportunity', null);
        $deniedBrokenPar = $this->createNoteMock('n-par-null', 99, 'Account', null);
        $internalNote = $this->createNoteMock('n-internal', 98, 'Account', 'acc-ok', isInternal: true);
        $validNote = $this->createNoteMock('n-valid', 97, 'Account', 'acc-ok', 'Opportunity', 'opp-ok');

        $notes = [$deniedBrokenRel, $deniedBrokenPar, $internalNote, $validNote];

        // Return the same batch once for find() and once for findOwn().
        $this->mockNoteBatches($targetUser, [$notes, $notes]);

        // Even if tryCheck() would return true for $internalNote, portal caller MUST still drop it!
        $this->acl->method('tryCheck')->willReturnCallback(
            static fn (mixed $subject, ?string $action = null): bool =>
                $subject === $internalNote || $subject === $validNote
        );

        $this->noteAccessControl->expects($this->exactly(2))->method('apply')->with($validNote, $portalViewer);
        $this->noteHelper->expects($this->exactly(2))
            ->method('prepareCollection')
            ->with(
                $this->callback(static function (iterable $notes) use ($validNote): bool {
                    $list = [];

                    foreach ($notes as $note) {
                        $list[] = $note;
                    }

                    return $list === [$validNote];
                }),
                $this->acl,
            );
        $this->massNotePreparator->expects($this->exactly(2))->method('prepare');

        $findResult = $service->find('u-target', SearchParams::create()->withMaxSize(20));
        $findIds = [];
        foreach ($findResult->getCollection() as $note) {
            $findIds[] = $note->getId();
        }
        $this->assertSame(['n-valid'], $findIds);

        $findOwnResult = $service->findOwn('u-target', SearchParams::create()->withMaxSize(20));
        $findOwnIds = [];
        foreach ($findOwnResult->getCollection() as $note) {
            $findOwnIds[] = $note->getId();
        }
        $this->assertSame(['n-valid'], $findOwnIds);
    }

    public function testFindAndFindOwnRejectNoUserPermissionAndMissingTargetUser(): void
    {
        // 1. Permission::USER === LEVEL_NO throws Forbidden without loading target user.
        $this->acl->method('getPermissionLevel')
            ->with(Permission::USER)
            ->willReturn(Table::LEVEL_NO);

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        try {
            $this->service->find('u-other', SearchParams::create());
            $this->fail('Expected Forbidden when USER permission level is NO.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->service->findOwn('u-other', SearchParams::create());
            $this->fail('Expected Forbidden in findOwn when USER permission level is NO.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        // 2. Missing target user throws NotFound.
        $this->setUp();
        $this->acl->method('getPermissionLevel')->with(Permission::USER)->willReturn(Table::LEVEL_YES);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('u-missing')->willReturn(null);
        $this->entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $this->expectException(NotFound::class);
        $this->service->find('u-missing', SearchParams::create());
    }

    private function createTargetUser(string $id, bool $isPortal): User
    {
        $user = $this->createMock(User::class);
        $user->method('hasId')->willReturn(true);
        $user->method('getId')->willReturn($id);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('isApi')->willReturn(false);
        $user->method('getTeamIdList')->willReturn([]);

        return $user;
    }

    private function configureViewerTargetAccess(User $targetUser): void
    {
        $this->acl->method('checkAdmin')->willReturn(false);
        $this->acl->method('checkUserPermission')
            ->with($targetUser, Permission::USER)
            ->willReturn(true);
        $this->acl->method('getPermissionLevel')->willReturn(Table::LEVEL_YES);
    }

    /**
     * @param list<Note[]> $batches
     */
    private function mockNoteBatches(User $targetUser, array $batches): void
    {
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with($targetUser->getId())->willReturn($targetUser);

        $batchIndex = 0;
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('findBySql')->willReturnCallback(
            function () use (&$batchIndex, $batches): SthCollection {
                $batch = $batches[$batchIndex] ?? [];
                $batchIndex++;

                $sth = $this->createMock(SthCollection::class);
                $sth->method('getIterator')->willReturn(new ArrayIterator($batch));

                return $sth;
            }
        );

        $this->entityManager->method('getRDBRepositoryByClass')->willReturnCallback(
            static function (string $className) use ($userRepo, $noteRepo): RDBRepository {
                if ($className === User::class) {
                    return $userRepo;
                }

                return $noteRepo;
            }
        );
    }

    private function createNoteMock(
        string $id,
        int $number,
        ?string $parentType,
        ?string $parentId,
        ?string $relatedType = null,
        ?string $relatedId = null,
        bool $isInternal = false,
    ): Note {
        $note = $this->createMock(Note::class);
        $note->method('getId')->willReturn($id);
        $note->method('getNumber')->willReturn($number);
        $note->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === 'number' ? $number : null
        );
        $note->method('getType')->willReturn(Note::TYPE_POST);
        $note->method('isInternal')->willReturn($isInternal);
        $note->method('isGlobal')->willReturn(false);
        $note->method('getParentType')->willReturn($parentType);
        $note->method('getParentId')->willReturn($parentId);
        $note->method('getRelatedType')->willReturn($relatedType);
        $note->method('getRelatedId')->willReturn($relatedId);
        $note->method('has')->willReturn(true);

        return $note;
    }
}
