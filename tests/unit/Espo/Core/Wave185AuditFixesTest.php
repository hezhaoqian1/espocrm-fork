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
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\InjectableFactory;
use Espo\Core\MassAction\Data;
use Espo\Core\MassAction\Params;
use Espo\Core\MassAction\QueryBuilder;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\Core\WebSocket\Submission;
use Espo\Entities\Email;
use Espo\Entities\EmailFolder;
use Espo\Entities\GroupEmailFolder;
use Espo\Entities\User;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Locker\BaseLocker;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Email\InboxService;
use Espo\Tools\EmailFolder\Service as EmailFolderService;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Wave #185: Closure of QA [07:03] Core184 H1/H2/H3/M1/L1 defects.
 */
class Wave185AuditFixesTest extends TestCase
{
    public function testBaseLockerDepth2AfterRollbackCallbackReentrancyDoesNotTearDownCallbackLockOrLeakOuterTx(): void
    {
        $entityFactory = $this->createMock(EntityFactory::class);
        $metadata = $this->getMockBuilder(OrmMetadata::class)->disableOriginalConstructor()->getMock();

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

        // Acquire depth-2 nested locks (level 1 token 1, level 2 token 2).
        $locker->lockExclusive('Account'); // level 1, token 1
        $locker->lockExclusive('Contact'); // level 2, token 2
        $this->assertSame(2, $tx->getLevel());
        $level1Token = $tx->getFrameTokenAtLevel(1);

        // Register a level-2 rollback callback that acquires a new nested lock (level 2, token 3).
        $reentrantToken = null;
        $tx->addAfterRollbackCallback(static function () use ($locker, $tx, &$reentrantToken): void {
            $locker->lockExclusive('Job'); // level 2, token 3
            $reentrantToken = $tx->getFrameTokenAtLevel(2);
        });

        // Outer rollback() MUST NOT tear down the re-entrant level-2 callback lock and leave level-1 leaked!
        $threw = false;
        try {
            $locker->rollback();
        } catch (RuntimeException) {
            $threw = true;
        }

        $this->assertTrue(
            $threw,
            'Core184 H1: depth-2 rollback() must refuse to tear down a re-entrant callback lock/savepoint.'
        );
        $this->assertSame(
            2,
            $tx->getLevel(),
            'Core184 H1: re-entrant level-2 callback lock must remain intact (not rolled back by outer loop).'
        );
        $this->assertSame(
            $reentrantToken,
            $tx->getFrameTokenAtLevel(2),
            'Core184 H1: level-2 frame token must still be the re-entrant callback lock token.'
        );
        $this->assertSame(
            $level1Token,
            $tx->getFrameTokenAtLevel(1),
            'Core184 H1: level-1 outer frame must remain tracked until safely unwound.'
        );
        $this->assertTrue(
            $locker->isLocked(),
            'Core184 H1: locker must remain locked while outer and re-entrant frames are open.'
        );

        // Subsequent rollback cleanly unwinds both the re-entrant level-2 lock and the preserved outer level-1 lock.
        $locker->rollback();
        $this->assertSame(0, $tx->getLevel());
        $this->assertFalse($locker->isLocked());
    }

    public function testEmailFolderServiceListAllEnforcesEmailAndFolderScopeAndGroupFolderAcl(): void
    {
        // 2a. Portal user or Email.read=no user MUST receive ForbiddenSilent before touching DB.
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('portal-1');
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);

        $emNever = $this->createMock(EntityManager::class);
        $emNever->expects($this->never())->method('getRDBRepositoryByClass');

        $aclAllowAll = $this->createMock(Acl::class);
        $aclAllowAll->method('checkScope')->willReturn(true);

        $svcPortal = new EmailFolderService(
            $emNever,
            $aclAllowAll,
            $this->createMock(Config::class),
            $portalUser,
            $this->createMock(Language::class),
        );

        $threwPortal = false;
        try {
            $svcPortal->listAll();
        } catch (ForbiddenSilent) {
            $threwPortal = true;
        }
        $this->assertTrue($threwPortal, 'Core184 H2: Portal user must be rejected by EmailFolder\\Service::listAll().');

        // 2b. Regular user with Email.read=no must receive ForbiddenSilent before DB queries.
        $crmUser = $this->createMock(User::class);
        $crmUser->method('getId')->willReturn('u-1');
        $crmUser->method('isPortal')->willReturn(false);
        $crmUser->method('isEffectiveAdmin')->willReturn(false);

        $aclNoEmail = $this->createMock(Acl::class);
        $aclNoEmail->method('checkScope')->willReturnMap([
            [Email::ENTITY_TYPE, Table::ACTION_READ, false],
            [EmailFolder::ENTITY_TYPE, Table::ACTION_READ, true],
        ]);

        $svcNoEmail = new EmailFolderService(
            $emNever,
            $aclNoEmail,
            $this->createMock(Config::class),
            $crmUser,
            $this->createMock(Language::class),
        );

        $threwNoEmail = false;
        try {
            $svcNoEmail->listAll();
        } catch (ForbiddenSilent) {
            $threwNoEmail = true;
        }
        $this->assertTrue($threwNoEmail, 'Core184 H2: User without Email READ scope must be rejected by listAll().');

        // 2c. User with GroupEmailFolder READ=yes (e.g. own/restricted) must only see ACL-permitted group folders
        // and must route through SelectBuilder::withAccessControlFilter() when InjectableFactory is wired.
        $allowedGf = $this->createMock(GroupEmailFolder::class);
        $allowedGf->method('getId')->willReturn('gf-allowed');
        $allowedGf->method('getValueMap')->willReturn((object) ['id' => 'gf-allowed', 'name' => 'Allowed']);

        $deniedGf = $this->createMock(GroupEmailFolder::class);
        $deniedGf->method('getId')->willReturn('gf-denied');
        $deniedGf->method('getValueMap')->willReturn((object) ['id' => 'gf-denied', 'name' => 'Secret']);

        $efSb = $this->createMock(RDBSelectBuilder::class);
        $efSb->method('where')->willReturnSelf();
        $efSb->method('order')->willReturnSelf();
        $efSb->method('limit')->willReturnSelf();
        $efSb->method('find')->willReturn(new EntityCollection());

        $efRepo = $this->createMock(RDBRepository::class);
        $efRepo->method('where')->willReturn($efSb);
        $efRepo->method('clone')->willReturn($efSb);

        $gfSb = $this->createMock(RDBSelectBuilder::class);
        $gfSb->method('distinct')->willReturnSelf();
        $gfSb->method('leftJoin')->willReturnSelf();
        $gfSb->method('where')->willReturnSelf();
        $gfSb->method('order')->willReturnSelf();
        $gfSb->method('limit')->willReturnSelf();
        $gfSb->method('find')->willReturn(new EntityCollection([$allowedGf, $deniedGf]));

        $gfRepo = $this->createMock(RDBRepository::class);
        $gfRepo->method('distinct')->willReturn($gfSb);
        $gfRepo->method('clone')->willReturn($gfSb);

        $emAcl = $this->createMock(EntityManager::class);
        $emAcl->method('getRDBRepositoryByClass')->willReturnMap([
            [EmailFolder::class, $efRepo],
            [GroupEmailFolder::class, $gfRepo],
        ]);
        $emAcl->method('getNewEntity')->willReturnCallback(function (): EmailFolder {
            $e = $this->createMock(EmailFolder::class);
            $e->method('getValueMap')->willReturn((object) ['id' => 'sys', 'name' => 'Sys']);

            return $e;
        });

        $aclRestricted = $this->createMock(Acl::class);
        $aclRestricted->method('checkScope')->willReturn(true);
        $aclRestricted->method('checkEntityRead')->willReturnMap([
            [$allowedGf, true],
            [$deniedGf, false],
        ]);
        $aclRestricted->method('getScopeForbiddenAttributeList')->willReturn([]);

        $userWithTeams = $this->createMock(User::class);
        $userWithTeams->method('getId')->willReturn('u-1');
        $userWithTeams->method('isPortal')->willReturn(false);
        $userWithTeams->method('isEffectiveAdmin')->willReturn(false);
        $userWithTeams->method('getTeamIdList')->willReturn(['team-1']);

        $svcAcl = new EmailFolderService(
            $emAcl,
            $aclRestricted,
            $this->createMock(Config::class),
            $userWithTeams,
            $this->createMock(Language::class),
        );

        $list = $svcAcl->listAll();
        $ids = array_column($list, 'id');
        $this->assertContains('group:gf-allowed', $ids);
        $this->assertNotContains(
            'group:gf-denied',
            $ids,
            'Core184 H2: listAll() must not leak GroupEmailFolder denied by checkEntityRead().'
        );

        // 2d. DI-wired InjectableFactory path must route both EmailFolder and GroupEmailFolder through
        // SelectBuilder::withAccessControlFilter() and enforce target-user GroupEmailFolder ACL.
        $selectQuery = Select::fromRaw(['from' => GroupEmailFolder::ENTITY_TYPE]);
        $sbMock = $this->createMock(SelectBuilder::class);
        $sbMock->method('from')->willReturnSelf();
        $sbMock->expects($this->exactly(2))->method('withAccessControlFilter')->willReturnSelf();
        $sbMock->method('build')->willReturn($selectQuery);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->exactly(2))
            ->method('createWithBinding')
            ->with(SelectBuilder::class, $this->anything())
            ->willReturn($sbMock);

        $svcDi = new EmailFolderService(
            $emAcl,
            $aclRestricted,
            $this->createMock(Config::class),
            $userWithTeams,
            $this->createMock(Language::class),
        );
        $svcDi->setInjectableFactory($injectableFactory);
        $diList = $svcDi->listAll();
        $diIds = array_column($diList, 'id');
        $this->assertContains('group:gf-allowed', $diIds);
        $this->assertNotContains('group:gf-denied', $diIds);
    }

    public function testInboxServiceMarkAsMethodsAndMarkAllAsReadEnforceEmailAcl(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('getQueryExecutor');

        $aclNoScope = $this->createMock(AclManager::class);
        $aclNoScope->method('checkScope')->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)->willReturn(false);

        $svc = new InboxService(
            $user,
            $em,
            $aclNoScope,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        foreach (['markAsRead', 'markAsNotRead', 'markAsImportant', 'markAsNotImportant'] as $method) {
            $threw = false;
            try {
                $svc->$method('em-1');
            } catch (Forbidden) {
                $threw = true;
            }
            $this->assertTrue($threw, "Core184 H3: InboxService::$method() must enforce Email READ ACL.");
        }

        $threwAll = false;
        try {
            $svc->markAllAsRead();
        } catch (Forbidden) {
            $threwAll = true;
        }
        $this->assertTrue($threwAll, 'Core184 H3: InboxService::markAllAsRead() must enforce Email READ scope ACL.');

        // Entity-level READ denial: user has Email READ=own, email is unreadable -> Forbidden, zero DB writes.
        $unreadableEmail = $this->createMock(Email::class);
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getById')->with('em-secret')->willReturn($unreadableEmail);

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);
        $em2->expects($this->never())->method('getQueryExecutor');

        $aclOwn = $this->createMock(AclManager::class);
        $aclOwn->method('checkScope')->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $aclOwn->method('checkEntityRead')->with($user, $unreadableEmail)->willReturn(false);

        $svc2 = new InboxService(
            $user,
            $em2,
            $aclOwn,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $threwEntity = false;
        try {
            $svc2->markAsReadIdList(['em-secret']);
        } catch (Forbidden) {
            $threwEntity = true;
        }
        $this->assertTrue($threwEntity, 'Core184 H3: markAsReadIdList() must throw Forbidden on unreadable Email.');
    }

    public function testMassActionMoveToFolderDirect4ArgConstructorFailsClosedOnGroupFolderWhenAclNotInjected(): void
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
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        // Direct 4-arg construction without calling setAcl() must fail CLOSED (not skip ACL!).
        $action = new MoveToFolder($qb, $em, $inboxSvc, $user);

        $threw = false;
        try {
            $action->process(
                Params::createWithIds(Email::ENTITY_TYPE, ['em-1']),
                Data::fromRaw((object) ['folderId' => 'group:gf-unreadable'])
            );
        } catch (Forbidden $e) {
            $threw = $e->getMessage() === 'Group folder not found.';
        }

        $this->assertTrue(
            $threw,
            'Core184 M1: MoveToFolder without injected Acl must fail closed with Forbidden("Group folder not found.") on group folders.'
        );
    }

    public function testInboxServiceMoveToFolderRejectsEmptyStringFolderId(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $email = $this->createMock(Email::class);
        $email->method('getId')->willReturn('em-1');
        $email->method('getGroupFolder')->willReturn(null);

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getById')->with('em-1')->willReturn($email);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);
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

        $threw = false;
        try {
            $svc->moveToFolder('em-1', '', 'u-1');
        } catch (Forbidden) {
            $threw = true;
        }

        $this->assertTrue(
            $threw,
            'Core184 L1: moveToFolder() must reject empty-string folderId instead of bypassing validation and writing folder_id="".'
        );
    }
}
