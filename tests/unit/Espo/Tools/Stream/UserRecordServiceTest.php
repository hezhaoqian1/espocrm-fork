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
use Espo\Core\Name\Field;
use Espo\Core\Select\SearchParams;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\QueryBuilder as OrmQueryBuilder;
use Espo\ORM\QueryComposer\QueryComposerWrapper;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\SthCollection;
use Espo\Tools\Stream\MassNotePreparator;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService\Helper;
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
    /** @var Metadata&MockObject */
    private Metadata $metadata;
    /** @var UserAclManagerProvider&MockObject */
    private UserAclManagerProvider $userAclManagerProvider;
    /** @var NoteAccessControl&MockObject */
    private NoteAccessControl $noteAccessControl;
    /** @var Helper&MockObject */
    private Helper $helper;
    /** @var QueryHelper&MockObject */
    private QueryHelper $queryHelper;
    /** @var MassNotePreparator&MockObject */
    private MassNotePreparator $massNotePreparator;
    private UserRecordService $service;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->viewer = $this->createMock(User::class);
        $this->acl = $this->createMock(Acl::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $this->noteAccessControl = $this->createMock(NoteAccessControl::class);
        $this->helper = $this->createMock(Helper::class);
        $this->queryHelper = $this->createMock(QueryHelper::class);
        $this->massNotePreparator = $this->createMock(MassNotePreparator::class);

        $this->viewer->method('hasId')->willReturn(true);
        $this->viewer->method('getId')->willReturn('u-viewer');
        $this->viewer->method('isPortal')->willReturn(false);
        $this->viewer->method('getTeamIdList')->willReturn([]);

        $this->entityManager
            ->method('getQueryBuilder')
            ->willReturnCallback(static fn (): OrmQueryBuilder => new OrmQueryBuilder());

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT 1');
        $this->entityManager->method('getQueryComposer')->willReturn($queryComposer);

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturnCallback(
            static fn (?string $entityType, array $list): EntityCollection =>
                new EntityCollection($list, $entityType)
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

        $this->service = new UserRecordService(
            $this->entityManager,
            $this->viewer,
            $this->acl,
            $this->metadata,
            $this->userAclManagerProvider,
            $this->noteAccessControl,
            $this->helper,
            $this->queryHelper,
            $this->massNotePreparator,
        );
    }

    public function testFilteredFindPrecomputesAccessListsOnceAcrossPaginationIterations(): void
    {
        $targetUser = $this->createTargetUser('u-target', isPortal: false);

        $this->configureViewerTargetAccess($targetUser);

        $this->metadata->method('get')->willReturnCallback(
            static function (mixed $key): mixed {
                if ($key === 'scopes') {
                    return [
                        'Account' => ['entity' => true, 'stream' => true],
                    ];
                }

                if ($key === ['scopes', 'Account', 'stream']) {
                    return true;
                }

                return null;
            }
        );

        // Precomputation assertion: even across 3 pagination iterations (and 2 calls per iteration
        // for subscription + super-parent queries = 6 buildAccessQueries calls), Helper scans ONCE!
        $this->helper->expects($this->once())
            ->method('getOnlyTeamEntityTypeList')
            ->with($targetUser)
            ->willReturn(['Account']);
        $this->helper->expects($this->once())
            ->method('getOnlyOwnEntityTypeList')
            ->with($targetUser)
            ->willReturn(['Opportunity']);
        $this->helper->method('getIgnoreScopeList')->willReturn([]);

        $observedTeamLists = [];
        $observedOwnLists = [];

        $this->queryHelper->expects($this->exactly(6))
            ->method('buildAccessQueries')
            ->willReturnCallback(
                static function (
                    User $user,
                    OrmSelectBuilder $baseBuilder,
                    array &$queryList,
                    bool $super = false,
                    ?array $onlyTeamEntityTypeList = null,
                    ?array $onlyOwnEntityTypeList = null,
                ) use (&$observedTeamLists, &$observedOwnLists): void {
                    $observedTeamLists[] = $onlyTeamEntityTypeList;
                    $observedOwnLists[] = $onlyOwnEntityTypeList;
                    $queryList[] = (clone $baseBuilder)->build();
                }
            );

        $this->queryHelper->method('buildPostedToPortalQuery')->willReturn(null);

        // 3 batches:
        // Batch 0: 20 denied notes (batchSize = 20 -> continues to iteration 1)
        // Batch 1: 20 denied notes (continues to iteration 2)
        // Batch 2: 2 allowed notes (finishes)
        $batch0 = [];
        for ($i = 0; $i < 20; $i++) {
            $batch0[] = $this->createNoteMock("n-d0-$i", 100 - $i, 'Account', 'acc-denied');
        }

        $batch1 = [];
        for ($i = 0; $i < 20; $i++) {
            $batch1[] = $this->createNoteMock("n-d1-$i", 80 - $i, 'Account', 'acc-denied');
        }

        $allowedNote1 = $this->createNoteMock('n-ok-1', 50, 'Account', 'acc-allowed');
        $allowedNote2 = $this->createNoteMock('n-ok-2', 49, 'Account', 'acc-allowed');
        $batch2 = [$allowedNote1, $allowedNote2];

        $this->mockNoteBatches($targetUser, [$batch0, $batch1, $batch2]);

        $allowedAccount = $this->createRecordEntity('acc-allowed', 'Allowed Account');
        $deniedAccount = $this->createRecordEntity('acc-denied', 'Denied Account');

        $this->mockEntityRepositories([
            'Account' => [
                'acc-allowed' => $allowedAccount,
                'acc-denied' => $deniedAccount,
            ],
        ]);

        $this->acl->method('tryCheck')->willReturnCallback(
            static function (mixed $subject, ?string $action = null) use ($allowedAccount): bool {
                if (is_string($subject)) {
                    return true;
                }

                return $subject === $allowedAccount;
            }
        );

        $result = $this->service->find('u-target', SearchParams::create()->withMaxSize(2));

        $ids = [];
        foreach ($result->getCollection() as $note) {
            $ids[] = $note->getId();
        }

        $this->assertSame(['n-ok-1', 'n-ok-2'], $ids);
        $this->assertCount(6, $observedTeamLists);
        foreach ($observedTeamLists as $list) {
            $this->assertSame(['Account'], $list);
        }
        foreach ($observedOwnLists as $list) {
            $this->assertSame(['Opportunity'], $list);
        }
    }

    public function testFilteredFindPrecomputesActivePortalsAndNotAllListOnceForPortalTarget(): void
    {
        $portalTarget = $this->createTargetUser('u-portal-target', isPortal: true);

        $this->configureViewerTargetAccess($portalTarget);

        $this->metadata->method('get')->willReturnCallback(
            static function (mixed $key): mixed {
                if ($key === 'scopes') {
                    return [
                        'Case' => ['entity' => true, 'stream' => true],
                    ];
                }

                if ($key === ['scopes', 'Case', 'stream']) {
                    return true;
                }

                return null;
            }
        );

        $portalAclManager = $this->createMock(AclManager::class);
        $portalAclManager->expects($this->once())
            ->method('tryCheck')
            ->with($portalTarget, Email::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $this->userAclManagerProvider->expects($this->once())
            ->method('get')
            ->with($portalTarget)
            ->willReturn($portalAclManager);

        // Precomputation assertions across 2 pagination iterations:
        // Active portal DB query & NotAll metadata/ACL scan MUST each run ONLY ONCE!
        $this->queryHelper->expects($this->once())
            ->method('getActivePortalIdList')
            ->with($portalTarget)
            ->willReturn(['portal-active-1']);

        $this->helper->expects($this->once())
            ->method('getNotAllEntityTypeList')
            ->with($portalTarget)
            ->willReturn(['Opportunity']);
        $this->helper->expects($this->never())->method('getOnlyTeamEntityTypeList');
        $this->helper->expects($this->never())->method('getOnlyOwnEntityTypeList');
        $this->helper->method('getIgnoreScopeList')->willReturn([]);

        $observedPortalLists = [];
        $this->queryHelper->expects($this->exactly(2))
            ->method('buildPostedToPortalQuery')
            ->willReturnCallback(
                static function (User $user, OrmSelectBuilder $builder, ?array $activePortalIds = null) use (&$observedPortalLists): Select {
                    $observedPortalLists[] = $activePortalIds;

                    return (clone $builder)->build();
                }
            );

        $batch0 = [];
        for ($i = 0; $i < 20; $i++) {
            $batch0[] = $this->createNoteMock("n-p0-$i", 100 - $i, 'Case', 'case-denied');
        }
        $allowedNote = $this->createNoteMock('n-p-ok', 50, 'Case', 'case-allowed');
        $batch1 = [$allowedNote];

        $this->mockNoteBatches($portalTarget, [$batch0, $batch1]);

        $allowedCase = $this->createRecordEntity('case-allowed', 'Allowed Case');
        $deniedCase = $this->createRecordEntity('case-denied', 'Denied Case');

        $this->mockEntityRepositories([
            'Case' => [
                'case-allowed' => $allowedCase,
                'case-denied' => $deniedCase,
            ],
        ]);

        $this->acl->method('tryCheck')->willReturnCallback(
            static function (mixed $subject, ?string $action = null) use ($allowedCase): bool {
                if (is_string($subject)) {
                    return true;
                }

                return $subject === $allowedCase;
            }
        );

        $result = $this->service->find('u-portal-target', SearchParams::create()->withMaxSize(2));

        $ids = [];
        foreach ($result->getCollection() as $note) {
            $ids[] = $note->getId();
        }

        $this->assertSame(['n-p-ok'], $ids);
        $this->assertSame([['portal-active-1'], ['portal-active-1']], $observedPortalLists);
    }

    public function testHalfBrokenForeignKeysFailClosedWithoutEmptyIdPrefetch(): void
    {
        $targetUser = $this->createTargetUser('u-target', isPortal: false);

        $this->configureViewerTargetAccess($targetUser);

        $this->metadata->method('get')->willReturnCallback(
            static function (mixed $key): mixed {
                if ($key === 'scopes') {
                    return [
                        'Account' => ['entity' => true, 'stream' => true],
                    ];
                }

                if ($key === ['scopes', 'Account', 'stream']) {
                    return true;
                }

                return null;
            }
        );

        $this->helper->method('getOnlyTeamEntityTypeList')->willReturn([]);
        $this->helper->method('getOnlyOwnEntityTypeList')->willReturn([]);
        $this->helper->method('getIgnoreScopeList')->willReturn([]);
        $this->queryHelper->method('buildAccessQueries')->willReturnCallback(
            static function (User $user, OrmSelectBuilder $baseBuilder, array &$queryList): void {
                $queryList[] = (clone $baseBuilder)->build();
            }
        );
        $this->queryHelper->method('buildPostedToPortalQuery')->willReturn(null);

        $notes = [
            // Half-broken related FK: relatedType set, relatedId null / empty
            $this->createNoteMock('n-rel-null', 100, 'Account', 'acc-ok', 'Opportunity', null),
            $this->createNoteMock('n-rel-empty', 99, 'Account', 'acc-ok', 'Opportunity', ''),
            // Half-broken related FK: relatedType null / empty, relatedId set
            $this->createNoteMock('n-rel-notype', 98, 'Account', 'acc-ok', null, 'opp-orphan'),
            $this->createNoteMock('n-rel-emptytype', 97, 'Account', 'acc-ok', '', 'opp-orphan'),
            // Half-broken parent FK: parentType set, parentId null / empty
            $this->createNoteMock('n-par-null', 96, 'Account', null),
            $this->createNoteMock('n-par-empty', 95, 'Account', ''),
            // Half-broken parent FK: parentType null / empty, parentId set
            $this->createNoteMock('n-par-notype', 94, null, 'acc-orphan'),
            $this->createNoteMock('n-par-emptytype', 93, '', 'acc-orphan'),
            // Valid note (positive control)
            $this->createNoteMock('n-valid', 92, 'Account', 'acc-ok', 'Opportunity', 'opp-ok'),
        ];

        // Return the same batch once for find() and once for findOwn().
        $this->mockNoteBatches($targetUser, [$notes, $notes]);

        $allowedAccount = $this->createRecordEntity('acc-ok', 'Readable Account');
        $allowedOpp = $this->createRecordEntity('opp-ok', 'Readable Opportunity');

        /** @var array<string, list<string[]>> $capturedPrefetchIds */
        $capturedPrefetchIds = [];

        $this->mockEntityRepositories(
            [
                'Account' => ['acc-ok' => $allowedAccount],
                'Opportunity' => ['opp-ok' => $allowedOpp],
            ],
            $capturedPrefetchIds,
        );

        $this->acl->method('tryCheck')->willReturn(true);
        // Even if standalone checkEntityRead($note) would return true, half-broken parent FKs MUST NOT reach it!
        $this->acl->method('checkEntityRead')->willReturn(true);

        $findResult = $this->service->find('u-target', SearchParams::create()->withMaxSize(20));
        $findIds = [];
        foreach ($findResult->getCollection() as $note) {
            $findIds[] = $note->getId();
        }
        $this->assertSame(['n-valid'], $findIds);

        $findOwnResult = $this->service->findOwn('u-target', SearchParams::create()->withMaxSize(20));
        $findOwnIds = [];
        foreach ($findOwnResult->getCollection() as $note) {
            $findOwnIds[] = $note->getId();
        }
        $this->assertSame(['n-valid'], $findOwnIds);

        // Verify neither empty string '' nor orphan IDs were ever sent into WHERE id IN (...).
        $this->assertSame([['acc-ok'], ['acc-ok']], $capturedPrefetchIds['Account'] ?? []);
        $this->assertSame([['opp-ok'], ['opp-ok']], $capturedPrefetchIds['Opportunity'] ?? []);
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
        $this->acl->method('checkEntityRead')->willReturn(true);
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

    /**
     * @param array<string, array<string, Entity>> $entitiesByType
     * @param array<string, list<string[]>> $capturedPrefetchIds
     */
    private function mockEntityRepositories(array $entitiesByType, array &$capturedPrefetchIds = []): void
    {
        $this->entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => array_key_exists($type, $entitiesByType)
        );

        $repos = [];
        foreach ($entitiesByType as $entityType => $idMap) {
            $repo = $this->createMock(RDBRepository::class);
            $repo->method('where')->willReturnCallback(
                function (mixed $where) use ($entityType, $idMap, &$capturedPrefetchIds): RDBSelectBuilder {
                    /** @var string[] $ids */
                    $ids = is_array($where) && is_array($where[Attribute::ID] ?? null) ?
                        $where[Attribute::ID] :
                        [];
                    $capturedPrefetchIds[$entityType][] = $ids;

                    $found = [];
                    foreach ($ids as $id) {
                        if (isset($idMap[$id])) {
                            $found[] = $idMap[$id];
                        }
                    }

                    $selectBuilder = $this->createMock(RDBSelectBuilder::class);
                    $selectBuilder->method('find')->willReturn(new EntityCollection($found, $entityType));

                    return $selectBuilder;
                }
            );
            $repos[$entityType] = $repo;
        }

        $this->entityManager->method('getRepository')->willReturnCallback(
            static fn (string $type): RDBRepository => $repos[$type]
        );
    }

    private function createNoteMock(
        string $id,
        int $number,
        ?string $parentType,
        ?string $parentId,
        ?string $relatedType = null,
        ?string $relatedId = null,
    ): Note {
        $note = $this->createMock(Note::class);
        $note->method('getId')->willReturn($id);
        $note->method('getNumber')->willReturn($number);
        $note->method('getType')->willReturn(Note::TYPE_POST);
        $note->method('isInternal')->willReturn(false);
        $note->method('isGlobal')->willReturn(false);
        $note->method('getParentType')->willReturn($parentType);
        $note->method('getParentId')->willReturn($parentId);
        $note->method('getRelatedType')->willReturn($relatedType);
        $note->method('getRelatedId')->willReturn($relatedId);
        $note->method('has')->willReturn(true);

        return $note;
    }

    private function createRecordEntity(string $id, string $name): Entity
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getId')->willReturn($id);
        $entity->method('has')->with(Field::NAME)->willReturn(true);
        $entity->method('get')->with(Field::NAME)->willReturn($name);

        return $entity;
    }
}
