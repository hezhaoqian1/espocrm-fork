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

namespace tests\unit\Espo\Core;

use Espo\Classes\MassAction\Email\MoveToFolder;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\Link;
use Espo\Core\MassAction\Data;
use Espo\Core\MassAction\Params;
use Espo\Core\MassAction\QueryBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Log;
use Espo\Core\WebSocket\Submission;
use Espo\Entities\Email;
use Espo\Entities\EmailFolder;
use Espo\Entities\GroupEmailFolder;
use Espo\Entities\User;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Locker\BaseLocker;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Email\InboxService;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/**
 * Wave #184: Closure of QA [15:39] H1/H6/M3/L1 and Strict Auditor cbc031f7 #1/#5.
 */
class Wave184AuditFixesTest extends TestCase
{
    public function testBaseLockerFrameTokensRejectExternalCommitStaleLockAndAtomicContiguityOnInterleavedSavepoint(): void
    {
        $entityFactory = $this->createMock(EntityFactory::class);
        $metadata = $this->getMockBuilder(OrmMetadata::class)->disableOriginalConstructor()->getMock();

        $makeRealTxAndLocker = function () use ($entityFactory, $metadata): array {
            $inTx = false;
            $pdo = $this->createMock(PDO::class);
            $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$inTx): bool {
                $inTx = true;

                return true;
            });
            $pdo->method('commit')->willReturnCallback(static function () use (&$inTx): bool {
                $inTx = false;

                return true;
            });
            $pdo->method('rollBack')->willReturnCallback(static function () use (&$inTx): bool {
                $inTx = false;

                return true;
            });
            $pdo->method('inTransaction')->willReturnCallback(static function () use (&$inTx): bool {
                return $inTx;
            });
            $pdo->method('exec')->willReturn(0);

            $composer = new PostgresqlQueryComposer($pdo, $entityFactory, $metadata);
            $tx = new TransactionManager($pdo, $composer);
            $locker = new BaseLocker($pdo, $composer, $tx);

            return [$tx, $locker];
        };

        // 1a. QA H1: External $tx->commit() clears level 1->0 without rollback callbacks;
        // do NOT poll isLocked() while level=0; enter $tx->run() directly (new frame token at level 1!)
        // -> BaseLocker MUST detect token mismatch and NOT prematurely commit the enclosing $tx->run()!
        [$tx1, $locker1] = $makeRealTxAndLocker();
        $locker1->lockExclusive('Account'); // level 1, frame token 1
        $tx1->commit(); // external commit: level 1 -> 0 (NO intermediate isLocked() call!)

        $tx1->run(function () use ($locker1, $tx1): void {
            $locker1->lockExclusive('Job'); // level 2, frame token 3 (stale level-1 token 1 pruned!)
            $locker1->commit();
            $this->assertSame(1, $tx1->getLevel(), 'QA H1: BaseLocker::commit() must NOT prematurely commit enclosing TransactionManager::run().');
        });
        $this->assertSame(0, $tx1->getLevel());
        $this->assertFalse($locker1->isLocked());

        // 1b. Auditor #1: Atomic contiguity validation BEFORE mutating ANY savepoint!
        [$tx2, $locker2] = $makeRealTxAndLocker();
        $tx2->start(); // level 1
        $locker2->lockExclusive('Account'); // level 2
        $tx2->start(); // level 3 (caller savepoint)
        $locker2->lockExclusive('Contact'); // level 4
        $this->assertSame(4, $tx2->getLevel());

        $threwCommit = false;
        try {
            $locker2->commit();
        } catch (RuntimeException) {
            $threwCommit = true;
        }
        $this->assertTrue($threwCommit);
        $this->assertSame(4, $tx2->getLevel(), 'Auditor #1: commit() must reject interleaved savepoint atomically BEFORE mutating level 4.');

        $threwRollback = false;
        try {
            $locker2->rollback();
        } catch (RuntimeException) {
            $threwRollback = true;
        }
        $this->assertTrue($threwRollback);
        $this->assertSame(4, $tx2->getLevel(), 'Auditor #1: rollback() must reject interleaved savepoint atomically BEFORE destroying level 4.');

        // 1c. QA L1: Repeated lock/commit cycles inside outer tx must NOT accumulate O(N) afterRollbackCallbacks.
        [$tx3, $locker3] = $makeRealTxAndLocker();
        $tx3->start();
        for ($i = 0; $i < 20; $i++) {
            $locker3->lockExclusive('Account');
            $locker3->commit();
        }
        $cbProp = new ReflectionProperty(TransactionManager::class, 'afterRollbackCallbacks');
        $callbacks = $cbProp->getValue($tx3);
        $totalCallbacks = 0;
        foreach ($callbacks as $list) {
            $totalCallbacks += count($list);
        }
        $this->assertSame(0, $totalCallbacks, 'QA L1: Repeated lock/commit cycles must not leak O(N) rollback callbacks.');
        $tx3->commit();
    }

    public function testMassActionMoveToFolderClosesGroupEmailFolder403Vs200Oracle(): void
    {
        $folder = $this->createMock(GroupEmailFolder::class);

        $sb = $this->createMock(RDBSelectBuilder::class);
        $sb->method('findOne')->willReturn($folder);

        $folderRepo = $this->createMock(RDBRepository::class);
        $folderRepo->method('where')->willReturn($sb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(GroupEmailFolder::class)->willReturn($folderRepo);

        $qb = $this->createMock(QueryBuilder::class);
        $qb->expects($this->never())->method('build');

        $inboxSvc = $this->createMock(InboxService::class);
        $inboxSvc->expects($this->never())->method('moveToFolder');

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('checkEntityRead')->with($folder)->willReturn(false);

        $action = new MoveToFolder($qb, $em, $inboxSvc, $user);
        if (method_exists($action, 'setAcl')) {
            $action->setAcl($acl);
        }

        $threwForbidden = false;
        try {
            $action->process(
                Params::createWithIds(Email::ENTITY_TYPE, ['em-1']),
                Data::fromRaw((object) ['folderId' => 'group:gf-unreadable'])
            );
        } catch (Forbidden $e) {
            $threwForbidden = $e->getMessage() === 'Group folder not found.';
        }
        $this->assertTrue(
            $threwForbidden,
            'QA H6: MoveToFolder must throw identical 403 Forbidden("Group folder not found.") for existing unreadable GroupEmailFolder (closing 403-vs-200 oracle).'
        );
    }

    public function testInboxServiceRetrieveFromArchiveEnforcesEmailReadAndGroupFolderAcl(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $unreadableEmail = $this->createMock(Email::class);
        $unreadableEmail->method('getId')->willReturn('em-secret');

        $acl = $this->createMock(AclManager::class);
        $acl->method('checkEntityRead')->with($user, $unreadableEmail)->willReturn(false);

        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('getQueryExecutor');
        $em->expects($this->never())->method('saveEntity');

        $svc = new InboxService(
            $user,
            $em,
            $acl,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $threw = false;
        try {
            $svc->retrieveFromArchive($unreadableEmail, $user);
        } catch (Forbidden) {
            $threw = true;
        }
        $this->assertTrue($threw, 'Auditor #5: retrieveFromArchive() must enforce checkEntityRead($user, $email).');

        // 3b. Group-archived email where caller lacks GroupEmailFolder read access -> must throw Forbidden!
        $groupEmail = $this->createMock(Email::class);
        $groupEmail->method('getId')->willReturn('em-group');
        $groupEmail->method('getGroupFolder')->willReturn(Link::create('gf-denied'));
        $groupEmail->method('getGroupStatusFolder')->willReturn(Email::GROUP_STATUS_FOLDER_ARCHIVE);

        $deniedFolder = $this->createMock(GroupEmailFolder::class);
        $acl2 = $this->createMock(AclManager::class);
        $acl2->method('checkScope')->willReturn(true);
        $acl2->method('checkEntityRead')->willReturnCallback(
            static fn (User $u, object $e): bool => $e === $groupEmail
        );
        $acl2->method('checkEntityEdit')->willReturn(true);

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getEntityById')->with(GroupEmailFolder::ENTITY_TYPE, 'gf-denied')->willReturn($deniedFolder);
        $em2->expects($this->never())->method('getQueryExecutor');
        $em2->expects($this->never())->method('saveEntity');

        $svc2 = new InboxService(
            $user,
            $em2,
            $acl2,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $threwGroup = false;
        try {
            $svc2->retrieveFromArchive($groupEmail, $user);
        } catch (Forbidden) {
            $threwGroup = true;
        }
        $this->assertTrue($threwGroup, 'Auditor #5: retrieveFromArchive() must enforce GroupEmailFolder access check.');
    }

    public function testInboxServiceMoveToFolderEnforcesPersonalEmailFolderOwnershipAndTrashHidesMissingGroupFolder(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $email = $this->createMock(Email::class);
        $email->method('getId')->willReturn('em-1');
        $email->method('getGroupFolder')->willReturn(null);

        $emailSb = $this->createMock(RDBSelectBuilder::class);
        $emailSb->method('select')->willReturnSelf();
        $emailSb->method('where')->willReturnSelf();
        $emailSb->method('order')->willReturnSelf();
        $emailSb->method('forUpdate')->willReturnSelf();
        $emailSb->method('find')->willReturn(new \Espo\ORM\EntityCollection([$email]));

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('select')->willReturn($emailSb);
        $emailRepo->method('where')->willReturn($emailSb);
        $emailRepo->method('getById')->with('em-1')->willReturn($email);

        $folderSb = $this->createMock(RDBSelectBuilder::class);
        $folderSb->method('select')->willReturnSelf();
        $folderSb->method('forShare')->willReturnSelf();
        $folderSb->method('findOne')->willReturn(null);
        $personalFolderRepo = $this->createMock(RDBRepository::class);
        $personalFolderRepo->method('where')->with([
            'id' => 'foreign-folder-id',
            'assignedUserId' => 'u-1',
        ])->willReturn($folderSb);

        $tmPass = $this->createMock(TransactionManager::class);
        $tmPass->method('run')->willReturnCallback(static fn (callable $fn): mixed => $fn());
        $defsNull = $this->createMock(\Espo\ORM\Defs::class);
        $defsNull->method('tryGetEntity')->willReturn(null);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [Email::class, $emailRepo],
            [EmailFolder::class, $personalFolderRepo],
        ]);
        $em->method('getTransactionManager')->willReturn($tmPass);
        $em->method('getDefs')->willReturn($defsNull);
        $em->expects($this->never())->method('getQueryExecutor');

        $acl = $this->createMock(AclManager::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);

        $svc = new InboxService(
            $user,
            $em,
            $acl,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        // 4a. QA M3: moving email into another user's / non-existent personal EmailFolder must throw Forbidden
        $threwPersonal = false;
        try {
            $svc->moveToFolder('em-1', 'foreign-folder-id', 'u-1');
        } catch (Forbidden) {
            $threwPersonal = true;
        }
        $this->assertTrue($threwPersonal, 'QA M3: moveToFolder() must verify personal EmailFolder ownership before updating email_user.');

        // 4b. QA M3: moveToTrash() with missing groupFolder & !checkReadAll must throw Forbidden (not 404 NotFound)
        $emailWithMissingGf = $this->createMock(Email::class);
        $emailWithMissingGf->method('getId')->willReturn('em-2');
        $emailWithMissingGf->method('getGroupFolder')->willReturn(Link::create('gf-missing'));

        $emailSb2 = $this->createMock(RDBSelectBuilder::class);
        $emailSb2->method('select')->willReturnSelf();
        $emailSb2->method('where')->willReturnSelf();
        $emailSb2->method('order')->willReturnSelf();
        $emailSb2->method('forUpdate')->willReturnSelf();
        $emailSb2->method('find')->willReturn(new \Espo\ORM\EntityCollection([$emailWithMissingGf]));

        $emailRepo2 = $this->createMock(RDBRepository::class);
        $emailRepo2->method('select')->willReturn($emailSb2);
        $emailRepo2->method('where')->willReturn($emailSb2);
        $emailRepo2->method('getById')->with('em-2')->willReturn($emailWithMissingGf);

        $gfSb = $this->createMock(RDBSelectBuilder::class);
        $gfSb->method('select')->willReturnSelf();
        $gfSb->method('where')->willReturnSelf();
        $gfSb->method('order')->willReturnSelf();
        $gfSb->method('forShare')->willReturnSelf();
        $gfSb->method('find')->willReturn(new \Espo\ORM\EntityCollection([]));

        $gfRepo = $this->createMock(RDBRepository::class);
        $gfRepo->method('select')->willReturn($gfSb);
        $gfRepo->method('where')->willReturn($gfSb);
        $gfRepo->method('getById')->with('gf-missing')->willReturn(null);

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getRDBRepositoryByClass')->willReturnMap([
            [Email::class, $emailRepo2],
            [GroupEmailFolder::class, $gfRepo],
        ]);
        $em2->method('getTransactionManager')->willReturn($tmPass);
        $em2->method('getDefs')->willReturn($defsNull);

        $acl2 = $this->createMock(AclManager::class);
        $acl2->method('checkScope')->willReturn(true);
        $acl2->method('checkEntityRead')->willReturn(true);
        $acl2->method('checkReadAll')->willReturn(false);

        $svc2 = new InboxService(
            $user,
            $em2,
            $acl2,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $trashEx = null;
        try {
            $svc2->moveToTrash('em-2', 'u-1');
        } catch (Forbidden|NotFound $e) {
            $trashEx = $e;
        }
        $this->assertInstanceOf(
            Forbidden::class,
            $trashEx,
            'QA M3: moveToTrash() must throw Forbidden (not 404 NotFound) when groupFolder is missing and !checkReadAll.'
        );
    }

    public function testBaseLockerCommitAndRollbackPreserveReentrantCallbackLocks(): void
    {
        $entityFactory = $this->createMock(EntityFactory::class);
        $metadata = $this->getMockBuilder(OrmMetadata::class)->disableOriginalConstructor()->getMock();

        $makeRealTxAndLocker = function () use ($entityFactory, $metadata): array {
            $inTx = false;
            $pdo = $this->createMock(PDO::class);
            $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$inTx): bool {
                $inTx = true;

                return true;
            });
            $pdo->method('commit')->willReturnCallback(static function () use (&$inTx): bool {
                $inTx = false;

                return true;
            });
            $pdo->method('rollBack')->willReturnCallback(static function () use (&$inTx): bool {
                $inTx = false;

                return true;
            });
            $pdo->method('inTransaction')->willReturnCallback(static function () use (&$inTx): bool {
                return $inTx;
            });
            $pdo->method('exec')->willReturn(0);

            $composer = new PostgresqlQueryComposer($pdo, $entityFactory, $metadata);
            $tx = new TransactionManager($pdo, $composer);
            $locker = new BaseLocker($pdo, $composer, $tx);

            return [$tx, $locker];
        };

        // 5a. QA [05:58] M1: afterCommitCallback acquiring a new lock MUST NOT have its lock popped/committed by outer commit().
        [$tx1, $locker1] = $makeRealTxAndLocker();
        $locker1->lockExclusive('Account'); // level 1, token 1
        $tx1->addAfterCommitCallback(function () use ($locker1): void {
            $this->assertFalse($locker1->isLocked(), 'QA M1: outer lock must already be released when afterCommitCallback executes.');
            $locker1->lockExclusive('User'); // level 1, token 2
        });

        $locker1->commit();

        $this->assertTrue($locker1->isLocked(), 'QA M1: re-entrant lock acquired inside afterCommitCallback must remain tracked after outer commit() returns.');
        $this->assertSame(1, $tx1->getLevel(), 'QA M1: outer commit() must not commit the re-entrant callback transaction.');
        $locker1->commit();
        $this->assertFalse($locker1->isLocked());
        $this->assertSame(0, $tx1->getLevel());

        // 5b. Symmetric afterRollbackCallback re-entrancy guard: rollback() must not roll back a lock opened by afterRollbackCallback.
        [$tx2, $locker2] = $makeRealTxAndLocker();
        $locker2->lockExclusive('Account'); // level 1, token 1
        $tx2->addAfterRollbackCallback(function () use ($locker2): void {
            $this->assertFalse($locker2->isLocked(), 'QA M1: outer lock must already be released when afterRollbackCallback executes.');
            $locker2->lockExclusive('User'); // level 1, token 2
        });

        $locker2->rollback();

        $this->assertTrue($locker2->isLocked(), 'QA M1: re-entrant lock acquired inside afterRollbackCallback must remain tracked after outer rollback() returns.');
        $this->assertSame(1, $tx2->getLevel());
        $locker2->rollback();
        $this->assertFalse($locker2->isLocked());
        $this->assertSame(0, $tx2->getLevel());
    }

    public function testMassActionMoveToFolderPropagatesForbiddenAndBadRequestFromQueryBuilder(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $em = $this->createMock(EntityManager::class);
        $inboxService = $this->createMock(InboxService::class);
        $acl = $this->createMock(Acl::class);

        $qbForbidden = $this->createMock(QueryBuilder::class);
        $qbForbidden->method('build')->willThrowException(new Forbidden('No list access.'));

        $actionForbidden = new MoveToFolder($qbForbidden, $em, $inboxService, $user);
        $actionForbidden->setAcl($acl);

        $thrownForbidden = null;
        try {
            $actionForbidden->process(
                Params::createWithIds(Email::ENTITY_TYPE, ['em-1']),
                Data::fromRaw((object) ['folderId' => 'inbox'])
            );
        } catch (Forbidden|RuntimeException $e) {
            $thrownForbidden = $e;
        }
        $this->assertInstanceOf(
            Forbidden::class,
            $thrownForbidden,
            'QA [05:58]: MoveToFolder must propagate Forbidden from QueryBuilder::build() instead of wrapping as 500 RuntimeException.'
        );

        $qbBadRequest = $this->createMock(QueryBuilder::class);
        $qbBadRequest->method('build')->willThrowException(new BadRequest('Invalid search params.'));

        $actionBadRequest = new MoveToFolder($qbBadRequest, $em, $inboxService, $user);
        $actionBadRequest->setAcl($acl);

        $thrownBadRequest = null;
        try {
            $actionBadRequest->process(
                Params::createWithIds(Email::ENTITY_TYPE, ['em-1']),
                Data::fromRaw((object) ['folderId' => 'inbox'])
            );
        } catch (BadRequest|RuntimeException $e) {
            $thrownBadRequest = $e;
        }
        $this->assertInstanceOf(
            BadRequest::class,
            $thrownBadRequest,
            'QA [05:58]: MoveToFolder must propagate BadRequest from QueryBuilder::build() instead of wrapping as 500 RuntimeException.'
        );
    }
}
