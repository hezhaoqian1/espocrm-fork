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

use Espo\Classes\RecordHooks\Note\AssignmentCheck;
use Espo\Core\Acl;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\Link;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\HttpClient\ClientFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\File\MimeType;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\Security\UrlCheck;
use Espo\Core\WebSocket\Submission;
use Espo\Entities\Email;
use Espo\Entities\EmailFolder;
use Espo\Entities\GroupEmailFolder;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Locker\BaseLocker;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\Query\Select as SelectQuery;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Repositories\User as UserRepository;
use Espo\Tools\Attachment\AccessChecker as AttachmentAccessChecker;
use Espo\Tools\Attachment\DetailsObtainer;
use Espo\Tools\Attachment\UploadUrlService;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Email\InboxService;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * Wave #181: Strict audit defect fixes across BaseLocker, InboxService, UploadUrlService, Note\AssignmentCheck.
 */
class Wave181AuditFixesTest extends TestCase
{
    public function testBaseLockerExplicitLevelStackProtectsInterleavedCallerSavepointAndExternalRollback(): void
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

        // 1a. Interleaved caller savepoint on commit(): must reject atomically BEFORE mutating level 4
        // or caller's level 3, keeping locks tracked until inner savepoints close.
        [$tx1, $locker1] = $makeRealTxAndLocker();
        $tx1->start(); // level 1 (outer caller tx)
        $locker1->lockExclusive('Account'); // level 2 (locker #1)
        $tx1->start(); // level 3 (interleaved caller savepoint!)
        $locker1->lockExclusive('Contact'); // level 4 (locker #2)
        $this->assertSame(4, $tx1->getLevel());

        $threwOnInterleavedCommit = false;
        try {
            $locker1->commit();
        } catch (RuntimeException) {
            $threwOnInterleavedCommit = true;
        }
        $this->assertTrue(
            $threwOnInterleavedCommit,
            'Defect 1a: commit() must throw instead of silently committing interleaved caller savepoint (level 3).'
        );
        $this->assertSame(4, $tx1->getLevel(), 'Defect 1a: Must reject atomically without mutating level 4 or level 3.');
        $this->assertTrue($locker1->isLocked(), 'Defect 1a: Outer lock at level 2 must remain tracked (not leaked).');

        // Also verify unclosed caller savepoint sitting directly above lock level 2:
        [$tx1b, $locker1b] = $makeRealTxAndLocker();
        $tx1b->start(); // level 1
        $locker1b->lockExclusive('Account'); // level 2
        $tx1b->start(); // level 3 (caller savepoint above lock)
        $threwAboveLock = false;
        try {
            $locker1b->commit();
        } catch (RuntimeException) {
            $threwAboveLock = true;
        }
        $this->assertTrue($threwAboveLock);
        $this->assertSame(3, $tx1b->getLevel());
        $tx1b->commit(); // caller finishes level 3 -> level 2
        $locker1b->commit(); // cleanly closes level 2 -> level 1
        $this->assertSame(1, $tx1b->getLevel());
        $this->assertFalse($locker1b->isLocked());

        // 1b. External rollback of level 4 -> level 3: sync must pop ONLY level 4 (not stay at depth 2).
        [$tx2, $locker2] = $makeRealTxAndLocker();
        $tx2->start(); // level 1
        $locker2->lockExclusive('Account'); // level 2
        $tx2->start(); // level 3 (caller savepoint)
        $locker2->lockExclusive('Contact'); // level 4
        $tx2->rollback(); // external rollback of level 4 -> level 3
        $this->assertSame(3, $tx2->getLevel());
        $this->assertTrue($locker2->isLocked());

        // Caller closes level 3 -> level 2; now locker->commit() must close ONLY level 2 -> level 1!
        $tx2->commit();
        $this->assertSame(2, $tx2->getLevel());
        $locker2->commit();
        $this->assertSame(1, $tx2->getLevel(), 'Defect 1b: After external level-4 rollback, commit() must unwind ONLY level 2 (leaving outer tx level 1 open).');
        $this->assertFalse($locker2->isLocked());

        // 1c. Interleaved caller savepoint on rollback(): must reject atomically without mutating level 4 or level 3.
        [$tx3, $locker3] = $makeRealTxAndLocker();
        $tx3->start(); // level 1
        $locker3->lockExclusive('Account'); // level 2
        $tx3->start(); // level 3 (caller savepoint)
        $locker3->lockExclusive('Contact'); // level 4

        $threwOnInterleavedRollback = false;
        try {
            $locker3->rollback();
        } catch (RuntimeException) {
            $threwOnInterleavedRollback = true;
        }
        $this->assertTrue(
            $threwOnInterleavedRollback,
            'Defect 1c: rollback() must throw instead of silently discarding caller savepoint at level 3.'
        );
        $this->assertSame(4, $tx3->getLevel());
        $this->assertTrue($locker3->isLocked());
        $tx3->rollback(); // unwinds level 4 -> 3
        $tx3->rollback(); // unwinds caller level 3 -> 2
        $locker3->rollback(); // cleanly rolls back level 2 -> 1
        $this->assertSame(1, $tx3->getLevel());
        $this->assertFalse($locker3->isLocked());
    }

    public function testInboxServiceGroupEmailFolderAclInNotReadCountsAndMoveToArchive(): void
    {
        // 2a. getFoldersNotReadCounts() with GroupEmailFolder read = no MUST NOT query GroupEmailFolder or return group:* keys.
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('getTeamIdList')->willReturn(['team-1']);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->willReturnCallback(
            static fn (User $u, string $scope, string $action): bool => $scope === Email::ENTITY_TYPE
        );

        $emailSelectQuery = SelectQuery::fromRaw(['from' => Email::ENTITY_TYPE]);
        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->method('withWhere')->willReturnSelf();
        $selectBuilder->method('build')->willReturn($emailSelectQuery);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $folderSelect = $this->createMock(RDBSelectBuilder::class);
        $folderSelect->method('where')->willReturnSelf();
        $folderSelect->method('find')->willReturn(new EntityCollection([]));

        $emailCountBuilder = $this->createMock(RDBSelectBuilder::class);
        $emailCountBuilder->method('count')->willReturn(0);

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('clone')->willReturn($emailCountBuilder);
        $emailFolderRepo = $this->createMock(RDBRepository::class);
        $emailFolderRepo->method('where')->willReturn($folderSelect);

        $leakedFolder = $this->createMock(GroupEmailFolder::class);
        $leakedFolder->method('getId')->willReturn('gf-secret');
        $groupFolderSelect = $this->createMock(RDBSelectBuilder::class);
        $groupFolderSelect->method('distinct')->willReturnSelf();
        $groupFolderSelect->method('leftJoin')->willReturnSelf();
        $groupFolderSelect->method('where')->willReturnSelf();
        $groupFolderSelect->method('find')->willReturn(new EntityCollection([$leakedFolder]));
        $groupFolderRepo = $this->createMock(RDBRepository::class);
        $groupFolderRepo->method('distinct')->willReturn($groupFolderSelect);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepository')->willReturnCallback(
            static fn (string $type): RDBRepository => $type === Email::ENTITY_TYPE ? $emailRepo : $emailFolderRepo
        );
        $em->method('getRDBRepositoryByClass')->with(GroupEmailFolder::class)->willReturn($groupFolderRepo);

        $service = new InboxService(
            $user,
            $em,
            $aclManager,
            $this->createMock(Log::class),
            $selectBuilderFactory,
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $counts = $service->getFoldersNotReadCounts();
        $this->assertArrayNotHasKey(
            'group:gf-secret',
            $counts,
            'Defect 2a: getFoldersNotReadCounts() must not leak GroupEmailFolder IDs/counts when GroupEmailFolder read scope is denied.'
        );

        // 2b. moveToArchive() on a group-folder Email MUST enforce GroupEmailFolder access check even when Email read+edit is allowed.
        $email = $this->createMock(Email::class);
        $email->method('getGroupFolder')->willReturn(Link::create('gf-restricted'));

        $restrictedFolder = $this->createMock(GroupEmailFolder::class);

        $acl2b = $this->createMock(AclManager::class);
        $acl2b->method('checkScope')->willReturn(true);
        $acl2b->method('checkEntityEdit')->willReturn(true);
        $acl2b->method('checkEntityRead')->willReturnCallback(
            static fn (User $u, object $e): bool => $e === $email
        );

        $em2b = $this->createMock(EntityManager::class);
        $em2b->method('getEntityById')
            ->with(GroupEmailFolder::ENTITY_TYPE, 'gf-restricted')
            ->willReturn($restrictedFolder);
        $em2b->expects($this->never())->method('saveEntity');

        $service2b = new InboxService(
            $user,
            $em2b,
            $acl2b,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $threwArchive = false;
        try {
            $service2b->moveToArchive($email, $user);
        } catch (Forbidden) {
            $threwArchive = true;
        }
        $this->assertTrue(
            $threwArchive,
            'Defect 2b: moveToArchive() must deny archiving a group-folder email when caller lacks read access to its GroupEmailFolder.'
        );
    }

    public function testUploadUrlServiceScrubsInvalidUtf8BytesInUrlFilename(): void
    {
        $mimeType = $this->createMock(MimeType::class);
        $mimeType->method('getMimeTypeByExtension')->willReturnCallback(
            static fn (string $ext): ?string => $ext === 'png' ? 'image/png' : null
        );
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(['png' => ['image/png']]);

        $service = new UploadUrlService(
            $this->createMock(AttachmentAccessChecker::class),
            $metadata,
            $this->createMock(EntityManager::class),
            $mimeType,
            $this->createMock(DetailsObtainer::class),
            $this->createMock(UrlCheck::class),
            $this->createMock(ClientFactory::class),
        );

        $ref = new ReflectionMethod($service, 'resolveNormalizedFileName');

        $name1 = $ref->invoke($service, 'https://example.com/caf%E9.png', 'image/png');
        $this->assertIsString($name1);
        $this->assertTrue(
            mb_check_encoding($name1, 'UTF-8'),
            'Defect 3: Non-UTF-8 percent-encoded URL bytes (caf%E9.png) must be scrubbed to valid UTF-8.'
        );
        $this->assertStringEndsWith('.png', $name1);

        $name2 = $ref->invoke($service, 'https://example.com/%FF%FE.png', 'image/png');
        $this->assertSame(
            'image.png',
            $name2,
            'Defect 3: Pure invalid UTF-8 stem (%FF%FE.png) must fall back to image.png.'
        );
    }

    public function testNoteAssignmentCheckClosesPortalOracleAndAllowsTeamlessSelfOrPortalAndRejectsEmptyUserIds(): void
    {
        $caller = $this->createMock(User::class);
        $caller->method('getId')->willReturn('u-caller');
        $caller->method('getTeamIdList')->willReturn([]);

        $portalTarget = $this->createMock(User::class);
        $portalTarget->method('getId')->willReturn('u-portal');
        $portalTarget->method('isPortal')->willReturn(true);

        $regularTarget = $this->createMock(User::class);
        $regularTarget->method('getId')->willReturn('u-regular');
        $regularTarget->method('isPortal')->willReturn(false);

        $selfTarget = $this->createMock(User::class);
        $selfTarget->method('getId')->willReturn('u-caller');
        $selfTarget->method('isPortal')->willReturn(false);

        $makeCheck = function (string $msgLevel, string $portalLevel, array $returnedUsers) use ($caller): AssignmentCheck {
            $acl = $this->createMock(Acl::class);
            $acl->method('getPermissionLevel')->willReturnCallback(
                static fn (string $perm): string => $perm === Permission::MESSAGE ? $msgLevel : $portalLevel
            );

            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('select')->willReturnSelf();
            $sb->method('where')->willReturnSelf();
            $sb->method('find')->willReturn(new EntityCollection($returnedUsers));

            $userRepo = $this->createMock(UserRepository::class);
            $userRepo->method('select')->willReturn($sb);
            $userRepo->method('checkBelongsToAnyOfTeams')->willReturn(false);

            $em = $this->createMock(EntityManager::class);
            $em->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepo);
            $em->method('getRepository')->with(User::ENTITY_TYPE)->willReturn($userRepo);

            return new AssignmentCheck($caller, $acl, $em);
        };

        $makeNote = function (array $userIds): Note {
            $note = $this->createMock(Note::class);
            $note->method('getTargetType')->willReturn(Note::TARGET_USERS);
            $note->method('getLinkMultipleIdList')->willReturnCallback(
                static fn (string $link): array => $link === 'users' ? $userIds : []
            );

            return $note;
        };

        // 4a. message=no, portal=no: Portal user vs regular user must return IDENTICAL Forbidden message (no oracle!)
        $msgNoPortal = null;
        try {
            $makeCheck(Table::LEVEL_NO, Table::LEVEL_NO, [$portalTarget])->process($makeNote(['u-portal']));
        } catch (Forbidden $e) {
            $msgNoPortal = $e->getMessage();
        }
        $msgNoRegular = null;
        try {
            $makeCheck(Table::LEVEL_NO, Table::LEVEL_NO, [$regularTarget])->process($makeNote(['u-regular']));
        } catch (Forbidden $e) {
            $msgNoRegular = $e->getMessage();
        }
        $this->assertNotNull($msgNoPortal);
        $this->assertSame(
            $msgNoRegular,
            $msgNoPortal,
            'Defect 4a: message=no & portal=no must emit identical Forbidden reason for portal vs regular users (no existence/type oracle).'
        );

        // 4b. message=team, portal=no: Portal user vs foreign regular user must return IDENTICAL Forbidden message!
        $msgTeamPortal = null;
        try {
            $makeCheck(Table::LEVEL_TEAM, Table::LEVEL_NO, [$portalTarget])->process($makeNote(['u-portal']));
        } catch (Forbidden $e) {
            $msgTeamPortal = $e->getMessage();
        }
        $msgTeamRegular = null;
        try {
            $makeCheck(Table::LEVEL_TEAM, Table::LEVEL_NO, [$regularTarget])->process($makeNote(['u-regular']));
        } catch (Forbidden $e) {
            $msgTeamRegular = $e->getMessage();
        }
        $this->assertNotNull($msgTeamPortal);
        $this->assertSame(
            $msgTeamRegular,
            $msgTeamPortal,
            'Defect 4b: message=team & portal=no must emit identical Forbidden reason for portal vs foreign regular users.'
        );

        // 4c. Teamless user with message=team & portal=yes MUST be allowed to post to self AND to Portal users!
        $makeCheck(Table::LEVEL_TEAM, Table::LEVEL_YES, [$selfTarget])->process($makeNote(['u-caller']));
        $makeCheck(Table::LEVEL_TEAM, Table::LEVEL_YES, [$portalTarget])->process($makeNote(['u-portal']));

        // 4d. usersIds = [''] must throw BadRequest ("No user IDs.")!
        $threwBadReq = false;
        try {
            $makeCheck(Table::LEVEL_ALL, Table::LEVEL_YES, [])->process($makeNote(['']));
        } catch (BadRequest) {
            $threwBadReq = true;
        }
        $this->assertTrue($threwBadReq, 'Defect 4d: usersIds = [\'\'] must throw BadRequest.');
    }
}
