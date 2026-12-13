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
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Binding\BindingContainer;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\Link;
use Espo\Core\InjectableFactory;
use Espo\Core\MassAction\Data;
use Espo\Core\MassAction\Params;
use Espo\Core\MassAction\QueryBuilder;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Helper as CoreOrmHelper;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Core\WebSocket\Submission;
use Espo\Entities\Email;
use Espo\Entities\EmailFolder;
use Espo\Entities\GroupEmailFolder;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Locker\BaseLocker;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Query\Update;
use Espo\ORM\Query\UpdateBuilder;
use Espo\ORM\QueryBuilder as OrmQueryBuilder;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Email\InboxService;
use Espo\Tools\EmailFolder\Service as EmailFolderService;
use Espo\Tools\Stream\Api\GetNoteReactors;
use Espo\Tools\Stream\FollowerRecordService;
use Espo\Tools\Stream\Service as StreamService;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Wave #187: Closure of QA [09:44] Core185 HIGH-1, MED-1..4, LOW-1, and Wave185 test gaps.
 */
class Wave187AuditFixesTest extends TestCase
{
    public function testBaseLockerBareTxStartReentrancyInRollbackAndFailedCommitPreservesOuterLockTracking(): void
    {
        $entityFactory = $this->createMock(EntityFactory::class);
        $metadata = $this->getMockBuilder(OrmMetadata::class)->disableOriginalConstructor()->getMock();

        $makeSetup = function (?callable $execHook = null) use ($entityFactory, $metadata): array {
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
            $pdo->method('exec')->willReturnCallback(static function (string $sql) use ($execHook): int {
                if ($execHook !== null) {
                    $execHook($sql);
                }

                return 0;
            });

            $composer = new PostgresqlQueryComposer($pdo, $entityFactory, $metadata);
            $tx = new TransactionManager($pdo, $composer);
            $locker = new BaseLocker($pdo, $composer, $tx);

            return [$tx, $locker];
        };

        // 1a. rollback(): depth-2 afterRollbackCallback opens a bare $tx->start() (NOT $locker->lock*()).
        [$tx1, $locker1] = $makeSetup();
        $locker1->lockExclusive('Account'); // level 1
        $locker1->lockExclusive('Contact'); // level 2

        $tx1->addAfterRollbackCallback(static function () use ($tx1): void {
            $tx1->start(); // bare savepoint at level 2
        });

        $threwRollback = false;
        try {
            $locker1->rollback();
        } catch (RuntimeException) {
            $threwRollback = true;
        }

        $this->assertTrue($threwRollback, 'Core185 HIGH-1: rollback() must throw when callback opens bare savepoint.');
        $this->assertSame(2, $tx1->getLevel(), 'Core185 HIGH-1: bare callback savepoint must stay intact.');
        $this->assertTrue(
            $locker1->isLocked(),
            'Core185 HIGH-1: locker must restore trackTransactionLevel=true and isLocked=true after bare $tx->start() callback re-entrancy in rollback().'
        );

        // Rolling back the bare savepoint leaves L1 intact and still tracked by BaseLocker.
        $tx1->rollback();
        $this->assertSame(1, $tx1->getLevel());
        $this->assertTrue($locker1->isLocked(), 'Core185 HIGH-1: outer L1 lock must remain tracked until explicitly released.');

        $locker1->rollback();
        $this->assertSame(0, $tx1->getLevel());
        $this->assertFalse($locker1->isLocked());

        // 1b. cleanupAfterFailedTrackedCommit(): L2 RELEASE SAVEPOINT fails, rollback callback opens bare $tx->start().
        $failReleaseOnce = true;
        [$tx2, $locker2] = $makeSetup(static function (string $sql) use (&$failReleaseOnce): void {
            if ($failReleaseOnce && str_contains($sql, 'RELEASE SAVEPOINT')) {
                $failReleaseOnce = false;

                throw new PDOException('Simulated savepoint release failure');
            }
        });

        $locker2->lockExclusive('Account'); // level 1
        $locker2->lockExclusive('Contact'); // level 2

        $tx2->addAfterRollbackCallback(static function () use ($tx2): void {
            $tx2->start(); // bare savepoint at level 2 during failed-commit cleanup
        });

        $threwCommit = false;
        try {
            $locker2->commit();
        } catch (PDOException) {
            $threwCommit = true;
        }

        $this->assertTrue($threwCommit);
        $this->assertSame(2, $tx2->getLevel(), 'Core185 HIGH-1: failed-commit cleanup must leave bare callback savepoint intact.');
        $this->assertTrue(
            $locker2->isLocked(),
            'Core185 HIGH-1: cleanupAfterFailedTrackedCommit() must restore trackTransactionLevel=true and isLocked=true so outer L1 lock is never leaked.'
        );

        $tx2->rollback();
        $this->assertSame(1, $tx2->getLevel());
        $this->assertTrue($locker2->isLocked());
        $locker2->rollback();
        $this->assertSame(0, $tx2->getLevel());
        $this->assertFalse($locker2->isLocked());
    }

    public function testEmailFolderServiceListAllRejectsPortalTargetUserAndHandlesNotAvailableWithout500(): void
    {
        $admin = $this->createMock(User::class);
        $admin->method('getId')->willReturn('admin-1');
        $admin->method('isPortal')->willReturn(false);

        $portalTarget = $this->createMock(User::class);
        $portalTarget->method('getId')->willReturn('portal-target-1');
        $portalTarget->method('isPortal')->willReturn(true);

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->with(User::ENTITY_TYPE, 'portal-target-1')->willReturn($portalTarget);
        $em->expects($this->never())->method('getRDBRepositoryByClass');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(true);
        $acl->method('checkEntityRead')->with($portalTarget)->willReturn(true);

        $service = new EmailFolderService(
            $em,
            $acl,
            $this->createMock(Config::class),
            $admin,
            $this->createMock(Language::class),
        );

        // 2a. Admin calling listAll($portalUserId) MUST throw ForbiddenSilent instead of hitting DB / 500 NotAvailable.
        $threwForbiddenSilent = false;
        try {
            $service->listAll('portal-target-1');
        } catch (ForbiddenSilent) {
            $threwForbiddenSilent = true;
        }
        $this->assertTrue(
            $threwForbiddenSilent,
            'Core185 MED-1: listAll($portalUserId) must reject portal target user with ForbiddenSilent.'
        );

        // 2b. SelectBuilder::withAccessControlFilter() throwing NotAvailable must NOT propagate as HTTP 500.
        $crmUser = $this->createMock(User::class);
        $crmUser->method('getId')->willReturn('u-1');
        $crmUser->method('isPortal')->willReturn(false);

        $sbThrowing = $this->createMock(SelectBuilder::class);
        $sbThrowing->method('from')->willReturnSelf();
        $sbThrowing->method('withAccessControlFilter')->willThrowException(new NotAvailable('ACL unavailable.'));

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturn($sbThrowing);

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getNewEntity')->willReturnCallback(function (): EmailFolder {
            $e = $this->createMock(EmailFolder::class);
            $e->method('hasId')->willReturn(true);
            $e->method('getId')->willReturn('inbox');
            $e->method('getValueMap')->willReturn((object) ['id' => 'inbox', 'name' => 'Inbox']);

            return $e;
        });

        $acl2 = $this->createMock(Acl::class);
        $acl2->method('checkScope')->willReturn(true);
        $acl2->method('getScopeForbiddenAttributeList')->willReturn([]);

        $service2 = new EmailFolderService(
            $em2,
            $acl2,
            $this->createMock(Config::class),
            $crmUser,
            $this->createMock(Language::class),
        );
        $service2->setInjectableFactory($injectableFactory);

        $caughtNotAvailable = false;
        $result = null;
        try {
            $result = $service2->listAll();
        } catch (NotAvailable) {
            $caughtNotAvailable = true;
        }

        $this->assertFalse(
            $caughtNotAvailable,
            'Core185 MED-1: listAll() must catch Acl\\Exceptions\\NotAvailable instead of leaking uncaught 500.'
        );
        $this->assertIsArray($result);
    }

    public function testEmailFolderServiceMoveUpAndMoveDownEnforceAclAntiOracleSiblingEditAndTransaction(): void
    {
        // 3a. Portal user or EmailFolder EDIT=no must get Forbidden BEFORE any DB read.
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('portal-1');
        $portalUser->method('isPortal')->willReturn(true);

        $emNever = $this->createMock(EntityManager::class);
        $emNever->expects($this->never())->method('getEntityById');

        $aclAll = $this->createMock(Acl::class);
        $aclAll->method('checkScope')->willReturn(true);

        $svcPortal = new EmailFolderService(
            $emNever,
            $aclAll,
            $this->createMock(Config::class),
            $portalUser,
            $this->createMock(Language::class),
        );

        foreach (['moveUp', 'moveDown'] as $method) {
            $threw = false;
            try {
                $svcPortal->$method('ef-1');
            } catch (Forbidden) {
                $threw = true;
            }
            $this->assertTrue($threw, "Core185 MED-2: Portal user must be rejected by $method() before DB lookup.");
        }

        // 3b. Non-checkReadAll user probing nonexistent folder ID must receive Forbidden (NOT 404 NotFound).
        $crmUser = $this->createMock(User::class);
        $crmUser->method('getId')->willReturn('u-1');
        $crmUser->method('isPortal')->willReturn(false);

        $emMissing = $this->createMock(EntityManager::class);
        $emMissing->method('getEntityById')->with(EmailFolder::ENTITY_TYPE, 'ef-nonexistent')->willReturn(null);

        $aclOwn = $this->createMock(Acl::class);
        $aclOwn->method('checkScope')->with(EmailFolder::ENTITY_TYPE, Table::ACTION_EDIT)->willReturn(true);
        $aclOwn->method('checkReadAll')->with(EmailFolder::ENTITY_TYPE)->willReturn(false);

        $svcOracle = new EmailFolderService(
            $emMissing,
            $aclOwn,
            $this->createMock(Config::class),
            $crmUser,
            $this->createMock(Language::class),
        );

        foreach (['moveUp', 'moveDown'] as $method) {
            $thrown = null;
            try {
                $svcOracle->$method('ef-nonexistent');
            } catch (Forbidden|NotFound $e) {
                $thrown = $e;
            }
            $this->assertInstanceOf(
                Forbidden::class,
                $thrown,
                "Core185 MED-2: $method() must throw Forbidden (not 404 NotFound) on missing ID when !checkReadAll."
            );
        }

        // 3c. Sibling failing checkEntityEdit() must throw Forbidden inside TransactionManager::run() with zero saves.
        $folderA = $this->createMock(EmailFolder::class);
        $folderA->method('getId')->willReturn('ef-a');
        $folderA->method('get')->willReturnMap([
            ['order', 1],
            ['assignedUserId', 'u-1'],
        ]);

        $folderB = $this->createMock(EmailFolder::class);
        $folderB->method('getId')->willReturn('ef-b');
        $folderB->method('get')->willReturnMap([
            ['order', 2],
            ['assignedUserId', 'u-1'],
        ]);

        $txRuns = 0;
        $tm = $this->createMock(TransactionManager::class);
        $tm->method('run')->willReturnCallback(static function (callable $fn) use (&$txRuns): mixed {
            $txRuns++;

            return $fn();
        });

        $lockSb = $this->createMock(RDBSelectBuilder::class);
        $lockSb->method('select')->willReturnSelf();
        $lockSb->method('where')->willReturnSelf();
        $lockSb->method('order')->willReturnSelf();
        $lockSb->method('forUpdate')->willReturnSelf();
        $lockSb->method('find')->willReturn(new EntityCollection([$folderA, $folderB]));
        $lockSb->method('findOne')->willReturn($folderA);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('select')->willReturn($lockSb);
        $repo->method('where')->willReturn($lockSb);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn(null);

        $emTx = $this->createMock(EntityManager::class);
        $emTx->method('getEntityById')->with(EmailFolder::ENTITY_TYPE, 'ef-b')->willReturn($folderB);
        $emTx->method('getRDBRepositoryByClass')->with(EmailFolder::class)->willReturn($repo);
        $emTx->method('getTransactionManager')->willReturn($tm);
        $emTx->method('getDefs')->willReturn($defs);
        $emTx->expects($this->never())->method('saveEntity');

        $aclDenySibling = $this->createMock(Acl::class);
        $aclDenySibling->method('checkScope')->with(EmailFolder::ENTITY_TYPE, Table::ACTION_EDIT)->willReturn(true);
        $aclDenySibling->method('check')->willReturn(true);
        $aclDenySibling->method('checkEntityEdit')->willReturnCallback(
            static fn (object $e): bool => $e === $folderB
        );

        $svcSibling = new EmailFolderService(
            $emTx,
            $aclDenySibling,
            $this->createMock(Config::class),
            $crmUser,
            $this->createMock(Language::class),
        );

        $threwSibling = false;
        try {
            $svcSibling->moveUp('ef-b');
        } catch (Forbidden) {
            $threwSibling = true;
        }
        $this->assertTrue(
            $threwSibling,
            'Core185 MED-2: moveUp() must enforce checkEntityEdit($sibling) before swapping order.'
        );
        $this->assertSame(
            1,
            $txRuns,
            'Core185 MED-2: moveUp() must execute lock + validation + swap inside TransactionManager::run().'
        );
    }

    public function testEmailFolderServiceFetchGroupFolders5ArgFallbackFailsClosedCrossUserAndPaginatesAfterFilter(): void
    {
        // 4a. Direct 5-arg construction (no InjectableFactory, no AclManager) querying ANOTHER user must fail closed ([]).
        $admin = $this->createMock(User::class);
        $admin->method('getId')->willReturn('admin-1');
        $admin->method('isPortal')->willReturn(false);

        $otherUser = $this->createMock(User::class);
        $otherUser->method('getId')->willReturn('u-other');
        $otherUser->method('isPortal')->willReturn(false);
        $otherUser->method('isEffectiveAdmin')->willReturn(false);
        $otherUser->method('getTeamIdList')->willReturn(['team-1']);

        $otherGf = $this->createMock(GroupEmailFolder::class);
        $otherGf->method('getId')->willReturn('gf-leak');
        $otherGf->method('getValueMap')->willReturn((object) ['id' => 'gf-leak', 'name' => 'Secret']);

        $efSb = $this->createMock(RDBSelectBuilder::class);
        $efSb->method('where')->willReturnSelf();
        $efSb->method('order')->willReturnSelf();
        $efSb->method('limit')->willReturnSelf();
        $efSb->method('find')->willReturn(new EntityCollection());

        $efRepo = $this->createMock(RDBRepository::class);
        $efRepo->method('where')->willReturn($efSb);

        $gfSb = $this->createMock(RDBSelectBuilder::class);
        $gfSb->method('distinct')->willReturnSelf();
        $gfSb->method('leftJoin')->willReturnSelf();
        $gfSb->method('where')->willReturnSelf();
        $gfSb->method('order')->willReturnSelf();
        $gfSb->method('limit')->willReturnSelf();
        $gfSb->method('find')->willReturn(new EntityCollection([$otherGf]));

        $gfRepo = $this->createMock(RDBRepository::class);
        $gfRepo->method('distinct')->willReturn($gfSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->with(User::ENTITY_TYPE, 'u-other')->willReturn($otherUser);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [EmailFolder::class, $efRepo],
            [GroupEmailFolder::class, $gfRepo],
        ]);
        $em->method('getNewEntity')->willReturnCallback(function (): EmailFolder {
            $e = $this->createMock(EmailFolder::class);
            $e->method('hasId')->willReturn(true);
            $e->method('getId')->willReturn('sys');
            $e->method('getValueMap')->willReturn((object) ['id' => 'sys', 'name' => 'Sys']);

            return $e;
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $svc5Arg = new EmailFolderService(
            $em,
            $acl,
            $this->createMock(Config::class),
            $admin,
            $this->createMock(Language::class),
        );

        $list = $svc5Arg->listAll('u-other');
        $ids = array_column($list, 'id');
        $this->assertNotContains(
            'group:gf-leak',
            $ids,
            'Core185 MED-4: 5-arg fallback without InjectableFactory/AclManager must fail closed on cross-user GroupEmailFolder.'
        );

        // 4b. Pre-LIMIT post-filter truncation: when limit=2 and first 2 rows are denied, next page's allowed rows MUST be returned.
        $denied1 = $this->createMock(GroupEmailFolder::class);
        $denied1->method('getId')->willReturn('gf-d1');
        $denied2 = $this->createMock(GroupEmailFolder::class);
        $denied2->method('getId')->willReturn('gf-d2');
        $allowed1 = $this->createMock(GroupEmailFolder::class);
        $allowed1->method('getId')->willReturn('gf-a1');
        $allowed1->method('getValueMap')->willReturn((object) ['id' => 'gf-a1', 'name' => 'Allowed 1']);
        $allowed2 = $this->createMock(GroupEmailFolder::class);
        $allowed2->method('getId')->willReturn('gf-a2');
        $allowed2->method('getValueMap')->willReturn((object) ['id' => 'gf-a2', 'name' => 'Allowed 2']);

        $allPages = [$denied1, $denied2, $allowed1, $allowed2];
        $curOffset = 0;
        $curMax = 2;

        $pagedGfSb = $this->createMock(RDBSelectBuilder::class);
        $pagedGfSb->method('distinct')->willReturnSelf();
        $pagedGfSb->method('leftJoin')->willReturnSelf();
        $pagedGfSb->method('where')->willReturnSelf();
        $pagedGfSb->method('order')->willReturnSelf();
        $pagedGfSb->method('limit')->willReturnCallback(
            static function (?int $offset, ?int $max) use (&$curOffset, &$curMax, $pagedGfSb): RDBSelectBuilder {
                $curOffset = $offset ?? 0;
                $curMax = $max ?? 100;

                return $pagedGfSb;
            }
        );
        $pagedGfSb->method('find')->willReturnCallback(
            static function () use (&$curOffset, &$curMax, $allPages): EntityCollection {
                return new EntityCollection(array_slice($allPages, $curOffset, $curMax));
            }
        );

        $pagedGfRepo = $this->createMock(RDBRepository::class);
        $pagedGfRepo->method('distinct')->willReturn($pagedGfSb);

        $emPaged = $this->createMock(EntityManager::class);
        $emPaged->method('getRDBRepositoryByClass')->willReturnMap([
            [EmailFolder::class, $efRepo],
            [GroupEmailFolder::class, $pagedGfRepo],
        ]);
        $emPaged->method('getNewEntity')->willReturnCallback(function (): EmailFolder {
            $e = $this->createMock(EmailFolder::class);
            $e->method('hasId')->willReturn(true);
            $e->method('getId')->willReturn('sys');
            $e->method('getValueMap')->willReturn((object) ['id' => 'sys', 'name' => 'Sys']);

            return $e;
        });

        $aclPaged = $this->createMock(Acl::class);
        $aclPaged->method('checkScope')->willReturn(true);
        $aclPaged->method('checkEntityRead')->willReturnCallback(
            static fn (object $e): bool => $e === $allowed1 || $e === $allowed2
        );
        $aclPaged->method('getScopeForbiddenAttributeList')->willReturn([]);

        $cfgLimit2 = $this->createMock(Config::class);
        $cfgLimit2->method('get')->with('emailFolderMaxCount')->willReturn(2);

        $selfUser = $this->createMock(User::class);
        $selfUser->method('getId')->willReturn('u-1');
        $selfUser->method('isPortal')->willReturn(false);
        $selfUser->method('isEffectiveAdmin')->willReturn(false);
        $selfUser->method('getTeamIdList')->willReturn(['team-1']);

        $svcPaged = new EmailFolderService(
            $emPaged,
            $aclPaged,
            $cfgLimit2,
            $selfUser,
            $this->createMock(Language::class),
        );

        $pagedIds = array_column($svcPaged->listAll(), 'id');
        $this->assertContains(
            'group:gf-a1',
            $pagedIds,
            'Core185 MED-4: post-filter pagination must not truncate allowed group folders when earlier rows are filtered out.'
        );
        $this->assertContains('group:gf-a2', $pagedIds);
    }

    public function testInboxServiceEnforcesEmailFolderAclLimitPortalMarkAllMarkNotificationAndDanglingGroupFolder(): void
    {
        // 5a. moveToFolder() personal EmailFolder must enforce EmailFolder READ scope & entity ACL.
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $email = $this->createMock(Email::class);
        $email->method('getId')->willReturn('em-1');
        $email->method('getGroupFolder')->willReturn(null);

        $personalFolder = $this->createMock(EmailFolder::class);
        $personalFolder->method('getId')->willReturn('ef-1');

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getById')->with('em-1')->willReturn($email);

        $efSb = $this->createMock(RDBSelectBuilder::class);
        $efSb->method('findOne')->willReturn($personalFolder);
        $efRepo = $this->createMock(RDBRepository::class);
        $efRepo->method('where')->willReturn($efSb);

        $em5a = $this->createMock(EntityManager::class);
        $em5a->method('getRDBRepositoryByClass')->willReturnMap([
            [Email::class, $emailRepo],
            [EmailFolder::class, $efRepo],
        ]);
        $em5a->expects($this->never())->method('getQueryExecutor');

        $aclNoEfScope = $this->createMock(AclManager::class);
        $aclNoEfScope->method('checkScope')->willReturnMap([
            [$user, Email::ENTITY_TYPE, Table::ACTION_READ, true],
            [$user, EmailFolder::ENTITY_TYPE, Table::ACTION_READ, false],
        ]);
        $aclNoEfScope->method('checkEntityRead')->with($user, $email)->willReturn(true);

        $svc5a = new InboxService(
            $user,
            $em5a,
            $aclNoEfScope,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $threwNoEf = false;
        try {
            $svc5a->moveToFolder('em-1', 'ef-1', 'u-1');
        } catch (Forbidden) {
            $threwNoEf = true;
        }
        $this->assertTrue(
            $threwNoEf,
            'Core185 MED-3: InboxService::moveToFolder() must deny personal folder move when EmailFolder READ scope is denied.'
        );

        // 5b. getFoldersNotReadCounts() must skip EmailFolder when EmailFolder READ=no (no leaked personal folder counts).
        $emailSelectQuery = Select::fromRaw(['from' => Email::ENTITY_TYPE]);
        $sb5b = $this->createMock(SelectBuilder::class);
        $sb5b->method('from')->willReturnSelf();
        $sb5b->method('withAccessControlFilter')->willReturnSelf();
        $sb5b->method('withWhere')->willReturnSelf();
        $sb5b->method('build')->willReturn($emailSelectQuery);

        $sbf5b = $this->createMock(SelectBuilderFactory::class);
        $sbf5b->method('create')->willReturn($sb5b);

        $emailCountSb = $this->createMock(RDBSelectBuilder::class);
        $emailCountSb->method('count')->willReturn(0);
        $emailCountRepo = $this->createMock(RDBRepository::class);
        $emailCountRepo->method('clone')->willReturn($emailCountSb);

        $efLeakSb = $this->createMock(RDBSelectBuilder::class);
        $efLeakSb->method('where')->willReturnSelf();
        $efLeakSb->method('order')->willReturnSelf();
        $efLeakSb->method('limit')->willReturnSelf();
        $efLeakSb->method('find')->willReturn(new EntityCollection([$personalFolder]));
        $efLeakRepo = $this->createMock(RDBRepository::class);
        $efLeakRepo->method('where')->willReturn($efLeakSb);
        $efLeakRepo->method('clone')->willReturn($efLeakSb);

        $em5b = $this->createMock(EntityManager::class);
        $em5b->method('getRDBRepository')->willReturnCallback(
            static fn (string $type): RDBRepository => $type === Email::ENTITY_TYPE ? $emailCountRepo : $efLeakRepo
        );

        $acl5b = $this->createMock(AclManager::class);
        $acl5b->method('checkScope')->willReturnCallback(
            static fn (User $u, string $scope, string $action): bool => $scope === Email::ENTITY_TYPE
        );

        $svc5b = new InboxService(
            $user,
            $em5b,
            $acl5b,
            $this->createMock(Log::class),
            $sbf5b,
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $counts = $svc5b->getFoldersNotReadCounts();
        $this->assertArrayNotHasKey(
            'ef-1',
            $counts,
            'Core185 MED-3: getFoldersNotReadCounts() must not leak personal EmailFolder counts when EmailFolder READ is denied.'
        );

        // 5c. Portal user calling markAllAsRead() and unauthorized caller calling public markNotificationAsRead() MUST throw Forbidden.
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('portal-1');
        $portalUser->method('isPortal')->willReturn(true);

        $emNoWrite = $this->createMock(EntityManager::class);
        $emNoWrite->expects($this->never())->method('getQueryExecutor');
        $emNoWrite->expects($this->never())->method('saveEntity');

        $aclAllowAll = $this->createMock(AclManager::class);
        $aclAllowAll->method('checkScope')->willReturn(true);
        $aclAllowAll->method('checkAdmin')->willReturn(false);

        $svcPortal = new InboxService(
            $portalUser,
            $emNoWrite,
            $aclAllowAll,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $threwPortalAll = false;
        try {
            $svcPortal->markAllAsRead();
        } catch (Forbidden) {
            $threwPortalAll = true;
        }
        $this->assertTrue($threwPortalAll, 'Core185 LOW-1: Portal user must be rejected by markAllAsRead().');

        $notif = $this->createMock(Notification::class);
        $notifSb = $this->createMock(RDBSelectBuilder::class);
        $notifSb->method('findOne')->willReturn($notif);
        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('where')->willReturn($notifSb);

        $emNotif = $this->createMock(EntityManager::class);
        $emNotif->method('getRDBRepositoryByClass')->with(Notification::class)->willReturn($notifRepo);
        $emNotif->expects($this->never())->method('saveEntity');

        $svcNotif = new InboxService(
            $user,
            $emNotif,
            $aclAllowAll,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $threwCrossNotif = false;
        try {
            $svcNotif->markNotificationAsRead('em-1', 'victim-user-2');
        } catch (Forbidden) {
            $threwCrossNotif = true;
        }
        $this->assertTrue(
            $threwCrossNotif,
            'Core185 LOW-1: public markNotificationAsRead() must enforce caller/ACL authorization before updating another user notification.'
        );

        // 5d. Admin (checkReadAll=true) calling moveToTrash/retrieveFromTrash on dangling groupFolderId must succeed (not 404).
        $danglingEmail = $this->createMock(Email::class);
        $danglingEmail->method('getId')->willReturn('em-dangling');
        $danglingEmail->method('getGroupFolder')->willReturn(Link::create('gf-deleted'));

        $emailSb5d = $this->createMock(RDBSelectBuilder::class);
        $emailSb5d->method('select')->willReturnSelf();
        $emailSb5d->method('where')->willReturnSelf();
        $emailSb5d->method('order')->willReturnSelf();
        $emailSb5d->method('forUpdate')->willReturnSelf();
        $emailSb5d->method('find')->willReturn(new EntityCollection([$danglingEmail]));

        $emailRepo5d = $this->createMock(RDBRepository::class);
        $emailRepo5d->method('select')->willReturn($emailSb5d);
        $emailRepo5d->method('where')->willReturn($emailSb5d);
        $emailRepo5d->method('getById')->with('em-dangling')->willReturn($danglingEmail);

        $gfSb5d = $this->createMock(RDBSelectBuilder::class);
        $gfSb5d->method('select')->willReturnSelf();
        $gfSb5d->method('where')->willReturnSelf();
        $gfSb5d->method('order')->willReturnSelf();
        $gfSb5d->method('forShare')->willReturnSelf();
        $gfSb5d->method('find')->willReturn(new EntityCollection([]));

        $gfRepo5d = $this->createMock(RDBRepository::class);
        $gfRepo5d->method('select')->willReturn($gfSb5d);
        $gfRepo5d->method('where')->willReturn($gfSb5d);
        $gfRepo5d->method('getById')->with('gf-deleted')->willReturn(null);

        $tm5d = $this->createMock(TransactionManager::class);
        $tm5d->method('run')->willReturnCallback(static fn (callable $fn): mixed => $fn());
        $defs5d = $this->createMock(Defs::class);
        $defs5d->method('tryGetEntity')->willReturn(null);

        $em5d = $this->createMock(EntityManager::class);
        $em5d->method('getRDBRepositoryByClass')->willReturnMap([
            [Email::class, $emailRepo5d],
            [GroupEmailFolder::class, $gfRepo5d],
        ]);
        $em5d->method('getEntityById')->with(GroupEmailFolder::ENTITY_TYPE, 'gf-deleted')->willReturn(null);
        $em5d->method('getTransactionManager')->willReturn($tm5d);
        $em5d->method('getDefs')->willReturn($defs5d);
        $em5d->expects($this->exactly(2))->method('saveEntity');

        $aclAdmin = $this->createMock(AclManager::class);
        $aclAdmin->method('checkScope')->willReturn(true);
        $aclAdmin->method('checkReadAll')->willReturn(true);
        $aclAdmin->method('checkEntityRead')->willReturn(true);
        $aclAdmin->method('checkEntityEdit')->willReturn(true);

        $svc5d = new InboxService(
            $user,
            $em5d,
            $aclAdmin,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $svc5d->moveToTrash('em-dangling', 'u-1');
        $svc5d->retrieveFromTrash('em-dangling', 'u-1');
    }

    public function testMassActionMoveToFolderShortCircuitsEmptyIdsAndFailsClosedOnPersonalFolderWithoutAcl(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $aclAll = $this->createMock(Acl::class);
        $aclAll->method('checkScope')->willReturn(true);
        $aclAll->method('checkEntityRead')->willReturn(true);

        // 6a. Empty '' and 'group:' must throw Forbidden BEFORE touching EntityManager / DB!
        $emNever = $this->createMock(EntityManager::class);
        $emNever->expects($this->never())->method('getRDBRepositoryByClass');

        $qbNever = $this->createMock(QueryBuilder::class);
        $qbNever->expects($this->never())->method('build');

        $actionEmpty = new MoveToFolder($qbNever, $emNever, $this->createMock(InboxService::class), $user);
        $actionEmpty->setAcl($aclAll);

        foreach (['', 'group:'] as $badFolderId) {
            $threw = false;
            try {
                $actionEmpty->process(
                    Params::createWithIds(Email::ENTITY_TYPE, ['em-1']),
                    Data::fromRaw((object) ['folderId' => $badFolderId])
                );
            } catch (Forbidden) {
                $threw = true;
            }
            $this->assertTrue(
                $threw,
                "Core185 LOW-1: MoveToFolder must short-circuit invalid folderId '$badFolderId' before querying DB."
            );
        }

        // 6b. Personal folder when $acl === null (4-arg direct constructor) MUST fail closed with ZERO DB calls!
        $emNoDb = $this->createMock(EntityManager::class);
        $emNoDb->expects($this->never())->method('getRDBRepositoryByClass');

        $actionNoAcl = new MoveToFolder($qbNever, $emNoDb, $this->createMock(InboxService::class), $user);

        $threwNoAcl = false;
        try {
            $actionNoAcl->process(
                Params::createWithIds(Email::ENTITY_TYPE, ['em-1']),
                Data::fromRaw((object) ['folderId' => 'ef-1'])
            );
        } catch (Forbidden $e) {
            $threwNoAcl = $e->getMessage() === 'Folder not found.';
        }
        $this->assertTrue(
            $threwNoAcl,
            'Core185 MED-3: MoveToFolder without injected Acl must fail closed on personal EmailFolder symmetrically with group folders.'
        );

        // 6c. Group folder when $acl === null must also fail closed with ZERO DB calls!
        $emNoDbGroup = $this->createMock(EntityManager::class);
        $emNoDbGroup->expects($this->never())->method('getRDBRepositoryByClass');

        $actionNoAclGroup = new MoveToFolder($qbNever, $emNoDbGroup, $this->createMock(InboxService::class), $user);
        $threwNoAclGroup = false;
        try {
            $actionNoAclGroup->process(
                Params::createWithIds(Email::ENTITY_TYPE, ['em-1']),
                Data::fromRaw((object) ['folderId' => 'group:gf-1'])
            );
        } catch (Forbidden $e) {
            $threwNoAclGroup = $e->getMessage() === 'Group folder not found.';
        }
        $this->assertTrue(
            $threwNoAclGroup,
            'Core185 gap: MoveToFolder without injected Acl must fail closed on group folders with zero DB queries.'
        );
    }

    public function testEmailFolderListAllStripsForbiddenAttributesClampsLimitAndChecksBindingUser(): void
    {
        $admin = $this->createMock(User::class);
        $admin->method('getId')->willReturn('admin-1');
        $admin->method('isPortal')->willReturn(false);

        $targetUser = $this->createMock(User::class);
        $targetUser->method('getId')->willReturn('u-target');
        $targetUser->method('isPortal')->willReturn(false);

        $ef = $this->createMock(EmailFolder::class);
        $ef->method('hasId')->willReturn(true);
        $ef->method('getId')->willReturn('ef-1');
        $ef->method('getValueMap')->willReturn((object) [
            'id' => 'ef-1',
            'name' => 'Work',
            'secretNote' => 'TOP_SECRET_EF',
        ]);

        $gf = $this->createMock(GroupEmailFolder::class);
        $gf->method('getId')->willReturn('gf-1');
        $gf->method('getValueMap')->willReturn((object) [
            'id' => 'gf-1',
            'name' => 'Support',
            'secretTeamField' => 'TOP_SECRET_GF',
        ]);

        $observedLimits = [];
        $efSb = $this->createMock(RDBSelectBuilder::class);
        $efSb->method('where')->willReturnSelf();
        $efSb->method('order')->willReturnSelf();
        $efSb->method('limit')->willReturnCallback(
            static function (?int $offset, ?int $max) use (&$observedLimits, $efSb): RDBSelectBuilder {
                $observedLimits['ef'] = $max;

                return $efSb;
            }
        );
        $efSb->method('find')->willReturn(new EntityCollection([$ef]));

        $gfSb = $this->createMock(RDBSelectBuilder::class);
        $gfSb->method('order')->willReturnSelf();
        $gfSb->method('limit')->willReturnCallback(
            static function (?int $offset, ?int $max) use (&$observedLimits, $gfSb): RDBSelectBuilder {
                $observedLimits['gf'] = $max;

                return $gfSb;
            }
        );
        $gfSb->method('find')->willReturn(new EntityCollection([$gf]));

        $efRepo = $this->createMock(RDBRepository::class);
        $efRepo->method('clone')->willReturn($efSb);
        $gfRepo = $this->createMock(RDBRepository::class);
        $gfRepo->method('clone')->willReturn($gfSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->with(User::ENTITY_TYPE, 'u-target')->willReturn($targetUser);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [EmailFolder::class, $efRepo],
            [GroupEmailFolder::class, $gfRepo],
        ]);
        $em->method('getNewEntity')->willReturnCallback(function (): EmailFolder {
            $e = $this->createMock(EmailFolder::class);
            $e->method('hasId')->willReturn(true);
            $e->method('getId')->willReturn('inbox');
            $e->method('getValueMap')->willReturn((object) ['id' => 'inbox', 'name' => 'Inbox']);

            return $e;
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturnMap([
            [EmailFolder::ENTITY_TYPE, Table::ACTION_READ, ['secretNote']],
            [GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ, ['secretTeamField']],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('checkEntityRead')->willReturn(true);

        $boundUsers = [];
        $selectQuery = Select::fromRaw(['from' => EmailFolder::ENTITY_TYPE]);
        $sbMock = $this->createMock(SelectBuilder::class);
        $sbMock->method('from')->willReturnSelf();
        $sbMock->method('withAccessControlFilter')->willReturnSelf();
        $sbMock->method('build')->willReturn($selectQuery);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            static function (string $className, \Espo\Core\Binding\BindingContainer $binding) use (&$boundUsers, $sbMock): SelectBuilder {
                $boundUsers[] = $binding->getByInterface(User::class)->getValue();

                return $sbMock;
            }
        );

        $cfgHuge = $this->createMock(Config::class);
        $cfgHuge->method('get')->with('emailFolderMaxCount')->willReturn(999999);

        $svc = new EmailFolderService(
            $em,
            $acl,
            $cfgHuge,
            $admin,
            $this->createMock(Language::class),
        );
        $svc->setInjectableFactory($injectableFactory);
        $svc->setAclManager($aclManager);

        $rows = $svc->listAll('u-target');

        $this->assertSame([$targetUser, $targetUser], $boundUsers, 'Core185 gap & Wave188: both EmailFolder and GroupEmailFolder SelectBuilder must bind target user.');
        $this->assertSame(1000, $observedLimits['ef'] ?? null, 'Core185 gap: emailFolderMaxCount must clamp at 1000.');
        $this->assertSame(1000, $observedLimits['gf'] ?? null, 'Core185 gap: group folder limit must clamp at 1000.');

        $byId = [];
        foreach ($rows as $row) {
            if (isset($row['id']) && is_string($row['id'])) {
                $byId[$row['id']] = $row;
            }
        }
        $this->assertArrayHasKey('ef-1', $byId);
        $this->assertArrayNotHasKey('secretNote', $byId['ef-1'], 'Core185 gap: forbidden EmailFolder attributes must be stripped.');
        $this->assertArrayHasKey('group:gf-1', $byId);
        $this->assertArrayNotHasKey('secretTeamField', $byId['group:gf-1'], 'Core185 gap: forbidden GroupEmailFolder attributes must be stripped.');

        // Also assert non-admin cross-user denial and EmailFolder.read=no denial.
        $nonAdminAcl = $this->createMock(Acl::class);
        $nonAdminAcl->method('checkScope')->willReturn(true);
        $nonAdminAcl->method('checkAdmin')->willReturn(false);

        $svcNonAdmin = new EmailFolderService(
            $this->createMock(EntityManager::class),
            $nonAdminAcl,
            $cfgHuge,
            $targetUser,
            $this->createMock(Language::class),
        );
        $threwNonAdmin = false;
        try {
            $svcNonAdmin->listAll('admin-1');
        } catch (ForbiddenSilent) {
            $threwNonAdmin = true;
        }
        $this->assertTrue($threwNonAdmin, 'Core185 gap: non-admin must not query another user folders.');

        $aclNoEf = $this->createMock(Acl::class);
        $aclNoEf->method('checkScope')->willReturnMap([
            [Email::ENTITY_TYPE, Table::ACTION_READ, true],
            [EmailFolder::ENTITY_TYPE, Table::ACTION_READ, false],
        ]);
        $svcNoEf = new EmailFolderService(
            $this->createMock(EntityManager::class),
            $aclNoEf,
            $cfgHuge,
            $targetUser,
            $this->createMock(Language::class),
        );
        $threwNoEf = false;
        try {
            $svcNoEf->listAll();
        } catch (ForbiddenSilent) {
            $threwNoEf = true;
        }
        $this->assertTrue($threwNoEf, 'Core185 gap: EmailFolder.read=no must be rejected by listAll().');

        // Also assert !checkReadAll missing email ID throws Forbidden (not NotFound) across all 4 markAs*IdList methods.
        $missingEmailRepo = $this->createMock(RDBRepository::class);
        $missingEmailRepo->method('getById')->with('em-missing')->willReturn(null);
        $emMissing = $this->createMock(EntityManager::class);
        $emMissing->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($missingEmailRepo);
        $emMissing->expects($this->never())->method('getQueryExecutor');

        $aclNoReadAll = $this->createMock(AclManager::class);
        $aclNoReadAll->method('checkScope')->with($targetUser, Email::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $aclNoReadAll->method('checkReadAll')->with($targetUser, Email::ENTITY_TYPE)->willReturn(false);

        $inboxSvc = new InboxService(
            $targetUser,
            $emMissing,
            $aclNoReadAll,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        foreach (['markAsReadIdList', 'markAsNotReadIdList', 'markAsImportantIdList', 'markAsNotImportantIdList'] as $m) {
            $thrown = null;
            try {
                $inboxSvc->$m(['em-missing']);
            } catch (Forbidden|NotFound $e) {
                $thrown = $e;
            }
            $this->assertInstanceOf(
                Forbidden::class,
                $thrown,
                "Core185 gap: InboxService::$m() must throw Forbidden (not 404 NotFound) on missing email when !checkReadAll."
            );
        }
    }

    public function testGetNoteReactorsEnforcesMiddleNameFieldAclAndForbiddenAttribute(): void
    {
        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->willReturnMap([
            ['id', 'note-1'],
            ['type', 'Like'],
        ]);

        $em = $this->createMock(EntityManager::class);
        $note = new Note(Note::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => 'id'],
                'type' => ['type' => 'varchar'],
            ],
        ], $em);
        $note->set('id', 'note-1');
        $note->set('type', Note::TYPE_POST);

        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->method('getByClass')->with(Note::class, 'note-1')->willReturn($note);

        $searchParamsFetcher = $this->createMock(SearchParamsFetcher::class);
        $searchParamsFetcher->method('fetch')->willReturn(SearchParams::create());

        $ormHelper = $this->createMock(CoreOrmHelper::class);
        $reactor = new User(User::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => 'id'],
                'name' => ['type' => 'varchar'],
                'firstName' => ['type' => 'varchar'],
                'middleName' => ['type' => 'varchar'],
                'lastName' => ['type' => 'varchar'],
                'userName' => ['type' => 'varchar'],
            ],
        ], $em, $ormHelper);
        $reactor->set('id', 'u-reactor');
        $reactor->set('firstName', 'Alice');
        $reactor->set('middleName', 'SecretMiddle');
        $reactor->set('lastName', 'Smith');
        $reactor->set('name', 'Alice SecretMiddle Smith');
        $reactor->set('userName', 'alice');

        $ormSb = OrmSelectBuilder::create()->from(User::ENTITY_TYPE);
        $coreSb = $this->createMock(SelectBuilder::class);
        $coreSb->method('from')->willReturnSelf();
        $coreSb->method('withSearchParams')->willReturnSelf();
        $coreSb->method('withStrictAccessControl')->willReturnSelf();
        $coreSb->method('withDefaultOrder')->willReturnSelf();
        $coreSb->method('buildQueryBuilder')->willReturnCallback(static fn (): OrmSelectBuilder => clone $ormSb);

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $userSb = $this->createMock(RDBSelectBuilder::class);
        $userSb->method('find')->willReturn(new EntityCollection([$reactor], User::ENTITY_TYPE));
        $userSb->method('count')->willReturn(1);
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('clone')->willReturn($userSb);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        // middleName is forbidden in User forbiddenAttributeList!
        $acl->method('getScopeForbiddenAttributeList')->willReturnMap([
            [Note::ENTITY_TYPE, []],
            [User::ENTITY_TYPE, ['middleName']],
        ]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(['name', 'userName']);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $k, mixed $d = null): mixed => $k === 'availableReactions' ? ['Like'] : $d
        );

        $action = new GetNoteReactors(
            $entityProvider,
            $searchParamsFetcher,
            $sbf,
            $em,
            $acl,
            $metadata,
        );
        $action->setConfig($config);

        $response = $action->process($request);
        $body = json_decode((string) $response->getBody(), false);
        $this->assertIsObject($body);
        $this->assertNotEmpty($body->list);
        $this->assertObjectNotHasProperty(
            'name',
            $body->list[0],
            'Auditor 5307662d #1: GetNoteReactors must not expose User.name when User.middleName is forbidden.'
        );
    }

    public function testFollowerRecordServiceHidesMissingRecordForAclTrueScopeWithCustomCheckerOrMandatoryFilter(): void
    {
        $customRepo = $this->createMock(RDBRepository::class);
        $customRepo->method('getById')->with('missing-1')->willReturn(null);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with('CustomCase')->willReturn(true);
        $em->method('getRepository')->with('CustomCase')->willReturn($customRepo);

        $acl = $this->createMock(Acl::class);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (array $path): mixed {
            if ($path === ['scopes', 'CustomCase', 'stream']) {
                return true;
            }
            if ($path === ['scopes', 'CustomCase', 'acl']) {
                return true;
            }
            if ($path === ['aclDefs', 'CustomCase', 'accessCheckerClassName']) {
                return 'Custom\\AccessChecker';
            }

            return null;
        });

        $svc = new FollowerRecordService(
            $em,
            $user,
            $acl,
            $metadata,
            $this->createMock(StreamService::class),
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(SystemUser::class),
        );

        $thrown = null;
        try {
            $svc->find('CustomCase', 'missing-1', SearchParams::create());
        } catch (Forbidden|NotFound $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf(
            Forbidden::class,
            $thrown,
            'Auditor 5307662d #2: acl:true stream scope with accessCheckerClassName/mandatory filter must throw Forbidden (not 404 NotFound) on missing ID for non-admin.'
        );
    }

    public function testInboxServiceBatchMoveAndTrashPreValidateAllIdsPropagateForbiddenAndRunInTransaction(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $readable = $this->createMock(Email::class);
        $readable->method('getId')->willReturn('em-ok');
        $readable->method('getGroupFolder')->willReturn(null);

        $unreadable = $this->createMock(Email::class);
        $unreadable->method('getId')->willReturn('em-secret');
        $unreadable->method('getGroupFolder')->willReturn(null);

        $emailSb = $this->createMock(RDBSelectBuilder::class);
        $emailSb->method('select')->willReturnSelf();
        $emailSb->method('where')->willReturnSelf();
        $emailSb->method('order')->willReturnSelf();
        $emailSb->method('forUpdate')->willReturnSelf();
        $emailSb->method('find')->willReturn(new EntityCollection([$readable, $unreadable]));

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('select')->willReturn($emailSb);
        $emailRepo->method('where')->willReturn($emailSb);
        $emailRepo->method('getById')->willReturnMap([
            ['em-ok', $readable],
            ['em-secret', $unreadable],
        ]);

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('run')->willReturnCallback(static fn (callable $fn): mixed => $fn());

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn(null);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getDefs')->willReturn($defs);
        // CRITICAL: Must NOT update 'em-ok' when 'em-secret' is forbidden!
        $em->expects($this->never())->method('getQueryExecutor');
        $em->expects($this->never())->method('saveEntity');

        $acl = $this->createMock(AclManager::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturnMap([
            [$user, $readable, true],
            [$user, $unreadable, false],
        ]);

        $svc = new InboxService(
            $user,
            $em,
            $acl,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        foreach (['moveToFolderIdList', 'moveToTrashIdList', 'retrieveFromTrashIdList'] as $method) {
            $threw = false;
            try {
                if ($method === 'moveToFolderIdList') {
                    $svc->moveToFolderIdList(['em-ok', 'em-secret'], 'inbox');
                } else {
                    $svc->$method(['em-ok', 'em-secret']);
                }
            } catch (Forbidden) {
                $threw = true;
            }
            $this->assertTrue(
                $threw,
                "Auditor 5307662d #3: InboxService::$method() must pre-validate all IDs and throw Forbidden (zero partial writes, no swallowed Exception)."
            );
        }
    }

    public function testInboxServiceMarkAsReadIdListRunsInTransactionAndEmitsWebSocketOnceAfterCommit(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $em1 = $this->createMock(Email::class);
        $em2 = $this->createMock(Email::class);

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getById')->willReturnMap([
            ['em-1', $em1],
            ['em-2', $em2],
        ]);

        $notif1 = $this->createMock(Notification::class);
        $notif2 = $this->createMock(Notification::class);
        $notifSb = $this->createMock(RDBSelectBuilder::class);
        $notifSb->method('findOne')->willReturnOnConsecutiveCalls($notif1, $notif2);
        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('where')->willReturn($notifSb);

        $updateBuilder = $this->createMock(UpdateBuilder::class);
        $updateBuilder->method('in')->willReturnSelf();
        $updateBuilder->method('set')->willReturnSelf();
        $updateBuilder->method('where')->willReturnSelf();
        $updateBuilder->method('build')->willReturn((new UpdateBuilder())->in(Email::RELATIONSHIP_EMAIL_USER)->set(['isRead' => true])->build());

        $ormQb = $this->createMock(OrmQueryBuilder::class);
        $ormQb->method('update')->willReturn($updateBuilder);

        $events = [];
        $txRuns = 0;
        $tm = $this->createMock(TransactionManager::class);
        $tm->method('run')->willReturnCallback(static function (callable $fn) use (&$txRuns, &$events): mixed {
            $txRuns++;
            $events[] = 'tx:start';
            $res = $fn();
            $events[] = 'tx:commit';

            return $res;
        });

        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(static function () use (&$events): \PDOStatement {
            $events[] = 'db:update';

            return new \PDOStatement();
        });

        $ws = $this->createMock(Submission::class);
        $ws->expects($this->once())
            ->method('submit')
            ->with('newNotification', 'u-1')
            ->willReturnCallback(static function () use (&$events): void {
                $events[] = 'ws:submit';
            });

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [Email::class, $emailRepo],
            [Notification::class, $notifRepo],
        ]);
        $em->method('getQueryBuilder')->willReturn($ormQb);
        $em->method('getQueryExecutor')->willReturn($executor);
        $em->method('getTransactionManager')->willReturn($tm);

        $acl = $this->createMock(AclManager::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);

        $svc = new InboxService(
            $user,
            $em,
            $acl,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $ws,
            $this->createMock(GroupFolderApplier::class),
        );

        $svc->markAsReadIdList(['em-1', 'em-2']);

        $this->assertSame(1, $txRuns, 'Auditor 5307662d #4: markAsReadIdList() must wrap batch updates inside TransactionManager::run().');
        $this->assertSame('ws:submit', end($events), 'Auditor 5307662d #4: WebSocket notification must emit once AFTER commit.');
    }
}
