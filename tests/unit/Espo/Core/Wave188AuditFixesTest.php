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

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\ApplicationState;
use Espo\Core\Binding\BindingContainer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\Link;
use Espo\Core\InjectableFactory;
use Espo\Core\Portal\AclManagerContainer;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\WebSocket\Submission;
use Espo\Entities\Email;
use Espo\Entities\EmailFolder;
use Espo\Entities\GroupEmailFolder;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\UpdateBuilder;
use Espo\ORM\QueryBuilder as OrmQueryBuilder;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Email\InboxService;
use Espo\Tools\EmailFolder\Service as EmailFolderService;
use Espo\Tools\Notification\AccessChecker as NotificationAccessChecker;
use Espo\Tools\Notification\NoteMentionHookProcessor;
use Espo\Tools\Notification\Service as NotificationService;
use Espo\Tools\Stream\Api\GetNoteReactors;
use Espo\Tools\Stream\Api\GetStreamAttachments;
use Espo\Tools\Stream\RecordService as StreamRecordService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Wave #188: Closure of Strict Quality Auditor c17991bf (#1 HIGH, #2 MEDIUM, #3 LOW)
 * and QA [11:54] Core186 H-1, H-2 (GetStreamAttachments), M-3, M-5, L-1, L-2.
 */
class Wave188AuditFixesTest extends TestCase
{
    public function testInboxServiceBatchMoveAndTrashLockAndValidateInsideTransactionPreventingMvccToctou(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $inTx = false;
        $txRuns = 0;
        $forUpdateCalledInsideTx = false;
        $folderCheckedInsideTx = false;
        $capturedOrder = null;

        $email1 = $this->createMock(Email::class);
        $email1->method('getId')->willReturn('em-1');
        // Inside TX, concurrent request moved em-1 into a group folder where caller lacks EDIT!
        $email1->method('getGroupFolder')->willReturn(Link::create('gf-1'));

        $email2 = $this->createMock(Email::class);
        $email2->method('getId')->willReturn('em-2');
        $email2->method('getGroupFolder')->willReturn(null);

        $personalFolder = $this->createMock(EmailFolder::class);
        $personalFolder->method('getId')->willReturn('ef-1');

        $emailSb = $this->createMock(RDBSelectBuilder::class);
        $emailSb->method('select')->willReturnSelf();
        $emailSb->method('where')->willReturnSelf();
        $emailSb->method('order')->willReturnCallback(static function (string $col) use (&$capturedOrder, $emailSb): RDBSelectBuilder {
            $capturedOrder = $col;

            return $emailSb;
        });
        $emailSb->method('forUpdate')->willReturnCallback(static function () use (&$inTx, &$forUpdateCalledInsideTx, $emailSb): RDBSelectBuilder {
            if ($inTx) {
                $forUpdateCalledInsideTx = true;
            }

            return $emailSb;
        });
        $emailSb->method('find')->willReturn(new EntityCollection([$email1, $email2]));

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('select')->willReturn($emailSb);
        $emailRepo->method('where')->willReturn($emailSb);
        $emailRepo->method('getById')->willReturnCallback(static function (string $id) use ($email1, $email2): Email {
            return $id === 'em-1' ? $email1 : $email2;
        });

        $efSb = $this->createMock(RDBSelectBuilder::class);
        $efSb->method('select')->willReturnSelf();
        $efSb->method('where')->willReturnSelf();
        $efSb->method('forShare')->willReturnSelf();
        $efSb->method('findOne')->willReturnCallback(static function () use (&$inTx, &$folderCheckedInsideTx, $personalFolder): EmailFolder {
            if ($inTx) {
                $folderCheckedInsideTx = true;
            }

            return $personalFolder;
        });
        $efRepo = $this->createMock(RDBRepository::class);
        $efRepo->method('select')->willReturn($efSb);
        $efRepo->method('where')->willReturn($efSb);

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('run')->willReturnCallback(static function (callable $fn) use (&$inTx, &$txRuns): mixed {
            $txRuns++;
            $inTx = true;
            try {
                return $fn();
            } finally {
                $inTx = false;
            }
        });

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn(null);

        $gf1 = $this->createMock(GroupEmailFolder::class);
        $gf1->method('getId')->willReturn('gf-1');
        $gfSb = $this->createMock(RDBSelectBuilder::class);
        $gfSb->method('select')->willReturnSelf();
        $gfSb->method('where')->willReturnSelf();
        $gfSb->method('order')->willReturnSelf();
        $gfSb->method('forShare')->willReturnSelf();
        $gfSb->method('find')->willReturn(new EntityCollection([$gf1]));
        $gfRepo = $this->createMock(RDBRepository::class);
        $gfRepo->method('select')->willReturn($gfSb);
        $gfRepo->method('where')->willReturn($gfSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [Email::class, $emailRepo],
            [EmailFolder::class, $efRepo],
            [GroupEmailFolder::class, $gfRepo],
        ]);
        $em->method('getEntityById')->with(GroupEmailFolder::ENTITY_TYPE, 'gf-1')->willReturn($gf1);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getDefs')->willReturn($defs);
        $em->expects($this->never())->method('getQueryExecutor');
        $em->expects($this->never())->method('saveEntity');

        $acl = $this->createMock(AclManager::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkEntityEdit')->willReturn(false);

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
            $svc->moveToFolderIdList(['em-2', 'em-1'], 'ef-1');
        } catch (Forbidden) {
            $threw = true;
        }

        $this->assertTrue($threw);
        $this->assertSame(1, $txRuns, 'Auditor #1 HIGH: moveToFolderIdList() must load, lock, and validate inside TransactionManager::run().');
        $this->assertTrue($forUpdateCalledInsideTx, 'Auditor #1 HIGH: moveToFolderIdList() must acquire FOR UPDATE row locks inside TransactionManager::run().');
        $this->assertTrue($folderCheckedInsideTx, 'Auditor #1 HIGH: target folder validation must execute inside TransactionManager::run().');
        $this->assertSame('id', $capturedOrder, 'Auditor #1 HIGH: row locks must be acquired in deterministic ORDER BY id ASC.');
    }

    public function testInboxServiceWebSocketDefersInsideNestedTransactionAndResetsFlagOnDeadlockRetry(): void
    {
        $entityFactory = $this->createMock(EntityFactory::class);
        $ormMetadata = $this->getMockBuilder(OrmMetadata::class)->disableOriginalConstructor()->getMock();

        $makeRealTx = function () use ($entityFactory, $ormMetadata): TransactionManager {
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

            $composer = new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata);

            return new TransactionManager($pdo, $composer);
        };

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $email = $this->createMock(Email::class);
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getById')->with('em-1')->willReturn($email);

        $notif = $this->createMock(Notification::class);
        $notifSb = $this->createMock(RDBSelectBuilder::class);
        $notifSb->method('findOne')->willReturn($notif);
        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('where')->willReturn($notifSb);

        $updateBuilder = $this->createMock(UpdateBuilder::class);
        $updateBuilder->method('in')->willReturnSelf();
        $updateBuilder->method('set')->willReturnSelf();
        $updateBuilder->method('where')->willReturnSelf();
        $updateBuilder->method('build')->willReturn((new UpdateBuilder())->in(Email::RELATIONSHIP_EMAIL_USER)->set(['isRead' => true])->build());

        $ormQb = $this->createMock(OrmQueryBuilder::class);
        $ormQb->method('update')->willReturn($updateBuilder);

        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturn(new PDOStatement());

        $acl = $this->createMock(AclManager::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);

        // 2a. Nested outer transaction ROLLBACK -> WebSocket MUST NOT fire!
        $txRollback = $makeRealTx();
        $wsCountRollback = 0;
        $wsRollback = $this->createMock(Submission::class);
        $wsRollback->method('submit')->willReturnCallback(static function () use (&$wsCountRollback): void {
            $wsCountRollback++;
        });

        $em1 = $this->createMock(EntityManager::class);
        $em1->method('getRDBRepositoryByClass')->willReturnMap([
            [Email::class, $emailRepo],
            [Notification::class, $notifRepo],
        ]);
        $em1->method('getQueryBuilder')->willReturn($ormQb);
        $em1->method('getQueryExecutor')->willReturn($executor);
        $em1->method('getTransactionManager')->willReturn($txRollback);

        $svc1 = new InboxService(
            $user,
            $em1,
            $acl,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $wsRollback,
            $this->createMock(GroupFolderApplier::class),
        );

        $txRollback->start(); // outer level 1
        $svc1->markAsReadIdList(['em-1']);
        $this->assertSame(
            0,
            $wsCountRollback,
            'Auditor #2 MEDIUM: markAsReadIdList() must NOT emit WebSocket while enclosing outer transaction is uncommitted.'
        );
        $txRollback->rollback();
        $this->assertSame(
            0,
            $wsCountRollback,
            'Auditor #2 MEDIUM: rolled-back outer transaction must discard deferred WebSocket notification.'
        );

        // 2b. Deadlock retry reset: attempt 1 updates notification then deadlocks; attempt 2 finds no unread notification -> 0 WebSocket submits!
        $notifAttempt = 0;
        $notifSbRetry = $this->createMock(RDBSelectBuilder::class);
        $notifSbRetry->method('findOne')->willReturnCallback(static function () use (&$notifAttempt, $notif): ?Notification {
            $notifAttempt++;

            return $notifAttempt === 1 ? $notif : null;
        });
        $notifRepoRetry = $this->createMock(RDBRepository::class);
        $notifRepoRetry->method('where')->willReturn($notifSbRetry);

        $runAttempt = 0;
        $tmRetry = $this->createMock(TransactionManager::class);
        $tmRetry->method('isStarted')->willReturn(false);
        $tmRetry->method('run')->willReturnCallback(static function (callable $fn) use (&$runAttempt): mixed {
            $runAttempt++;
            $fn();
            if ($runAttempt === 1) {
                $runAttempt++;

                return $fn();
            }

            return null;
        });

        $wsRetryCount = 0;
        $wsRetry = $this->createMock(Submission::class);
        $wsRetry->method('submit')->willReturnCallback(static function () use (&$wsRetryCount): void {
            $wsRetryCount++;
        });

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getRDBRepositoryByClass')->willReturnMap([
            [Email::class, $emailRepo],
            [Notification::class, $notifRepoRetry],
        ]);
        $em2->method('getQueryBuilder')->willReturn($ormQb);
        $em2->method('getQueryExecutor')->willReturn($executor);
        $em2->method('getTransactionManager')->willReturn($tmRetry);

        $svc2 = new InboxService(
            $user,
            $em2,
            $acl,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $wsRetry,
            $this->createMock(GroupFolderApplier::class),
        );

        $svc2->markAsReadIdList(['em-1']);
        $this->assertSame(
            0,
            $wsRetryCount,
            'Auditor #2 MEDIUM: $notificationUpdated must reset at start of TransactionManager::run() closure on deadlock retry.'
        );
    }

    public function testInboxServiceBatchIdListMethodsEnforceMaxBatchSizeLimit(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('getRDBRepositoryByClass');
        $em->expects($this->never())->method('getTransactionManager');

        $acl = $this->createMock(AclManager::class);
        $acl->method('checkScope')->willReturn(true);

        $svc = new InboxService(
            $user,
            $em,
            $acl,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $tooMany = [];
        for ($i = 0; $i < 201; $i++) {
            $tooMany[] = 'em-' . $i;
        }

        foreach ([
            'moveToFolderIdList',
            'moveToTrashIdList',
            'retrieveFromTrashIdList',
            'markAsReadIdList',
            'markAsNotReadIdList',
            'markAsImportantIdList',
            'markAsNotImportantIdList',
        ] as $method) {
            $threwBadRequest = false;
            try {
                if ($method === 'moveToFolderIdList') {
                    $svc->moveToFolderIdList($tooMany, 'inbox');
                } else {
                    $svc->$method($tooMany);
                }
            } catch (BadRequest) {
                $threwBadRequest = true;
            }
            $this->assertTrue(
                $threwBadRequest,
                "Core186 M-5: InboxService::$method() must reject > 200 IDs with BadRequest before DB queries."
            );
        }
    }

    public function testEmailFolderServiceCrossUserAclSymmetryForPersonalAndGroupFolders(): void
    {
        $admin = $this->createMock(User::class);
        $admin->method('getId')->willReturn('admin-1');
        $admin->method('isPortal')->willReturn(false);

        $otherUser = $this->createMock(User::class);
        $otherUser->method('getId')->willReturn('u-other');
        $otherUser->method('isPortal')->willReturn(false);

        $ef = $this->createMock(EmailFolder::class);
        $ef->method('hasId')->willReturn(true);
        $ef->method('getId')->willReturn('ef-other');
        $ef->method('getValueMap')->willReturn((object) ['id' => 'ef-other', 'name' => 'Other Personal']);

        $gf = $this->createMock(GroupEmailFolder::class);
        $gf->method('getId')->willReturn('gf-other');
        $gf->method('getValueMap')->willReturn((object) ['id' => 'gf-other', 'name' => 'Other Group']);

        $efSb = $this->createMock(RDBSelectBuilder::class);
        $efSb->method('where')->willReturnSelf();
        $efSb->method('order')->willReturnSelf();
        $efSb->method('limit')->willReturnSelf();
        $efSb->method('find')->willReturn(new EntityCollection([$ef]));
        $efRepo = $this->createMock(RDBRepository::class);
        $efRepo->method('where')->willReturn($efSb);
        $efRepo->method('clone')->willReturn($efSb);

        $gfSb = $this->createMock(RDBSelectBuilder::class);
        $gfSb->method('order')->willReturnSelf();
        $gfSb->method('limit')->willReturnSelf();
        $gfSb->method('find')->willReturn(new EntityCollection([$gf]));
        $gfRepo = $this->createMock(RDBRepository::class);
        $gfRepo->method('clone')->willReturn($gfSb);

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

        $selectQuery = Select::fromRaw(['from' => EmailFolder::ENTITY_TYPE]);
        $sbMock = $this->createMock(SelectBuilder::class);
        $sbMock->method('from')->willReturnSelf();
        $sbMock->method('withAccessControlFilter')->willReturnSelf();
        $sbMock->method('build')->willReturn($selectQuery);

        $boundUsers = [];
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            static function (string $className, BindingContainer $binding) use (&$boundUsers, $sbMock): SelectBuilder {
                $boundUsers[] = $binding->getByInterface(User::class)->getValue();

                return $sbMock;
            }
        );

        // 4a. Without AclManager (even if InjectableFactory IS wired), cross-user listAll() must fail closed for BOTH personal and group folders!
        $svcNoAclMgr = new EmailFolderService(
            $em,
            $acl,
            $this->createMock(Config::class),
            $admin,
            $this->createMock(Language::class),
        );
        $svcNoAclMgr->setInjectableFactory($injectableFactory);

        $idsNoAclMgr = array_column($svcNoAclMgr->listAll('u-other'), 'id');
        $this->assertNotContains(
            'ef-other',
            $idsNoAclMgr,
            'Auditor #3 LOW: fetchPersonalFolders() must fail closed on cross-user query when AclManager is null.'
        );
        $this->assertNotContains(
            'group:gf-other',
            $idsNoAclMgr,
            'Auditor #3 LOW: fetchGroupFolders() must fail closed on cross-user query when AclManager is null (even with InjectableFactory).'
        );

        // 4b. With AclManager + InjectableFactory: bind $targetUser for BOTH EmailFolder and GroupEmailFolder, and enforce target-user checkEntityRead on personal folders!
        $boundUsers = [];
        $aclManagerDenyEf = $this->createMock(AclManager::class);
        $aclManagerDenyEf->method('checkScope')->willReturn(true);
        $aclManagerDenyEf->method('checkEntityRead')->willReturnCallback(
            static fn (User $u, object $entity): bool => $entity !== $ef
        );

        $svcWired = new EmailFolderService(
            $em,
            $acl,
            $this->createMock(Config::class),
            $admin,
            $this->createMock(Language::class),
        );
        $svcWired->setInjectableFactory($injectableFactory);
        $svcWired->setAclManager($aclManagerDenyEf);

        $idsWired = array_column($svcWired->listAll('u-other'), 'id');
        $this->assertSame(
            [$otherUser, $otherUser],
            $boundUsers,
            'Auditor #3 LOW: cross-user fetchPersonalFolders() and fetchGroupFolders() must both bind $targetUser to SelectBuilder.'
        );
        $this->assertNotContains(
            'ef-other',
            $idsWired,
            'Auditor #3 LOW: fetchPersonalFolders() must filter out personal folders denied by $aclManager->checkEntityRead($targetUser, $folder).'
        );
    }

    public function testGetNoteReactorsUsesIdenticalForbiddenReasonForMissingAndForbiddenNoteForNonAdmin(): void
    {
        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->willReturnMap([
            ['id', 'note-probe'],
            ['type', 'Like'],
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $k, mixed $d = null): mixed => $k === 'availableReactions' ? ['Like'] : $d
        );

        $messages = [];
        foreach ([new NotFound(), new Forbidden()] as $label => $exception) {
            $ep = $this->createMock(EntityProvider::class);
            $ep->method('getByClass')->willThrowException($exception);

            $action = new GetNoteReactors(
                $ep,
                $this->createMock(SearchParamsFetcher::class),
                $this->createMock(SelectBuilderFactory::class),
                $this->createMock(EntityManager::class),
                $acl,
                $this->createMock(Metadata::class),
            );
            $action->setConfig($config);

            try {
                $action->process($request);
                $this->fail('Expected Forbidden.');
            } catch (Forbidden $e) {
                $messages[$label] = $e->getMessage();
            }
        }

        $this->assertSame(
            $messages[0],
            $messages[1],
            'Core186 H-1: GetNoteReactors must throw identical Forbidden message for missing Note and forbidden Note (closing X-Status-Reason oracle).'
        );
    }

    public function testGetStreamAttachmentsEnforcesPreDbScopeAndUniformNonAdminAntiOracle(): void
    {
        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->willReturnMap([
            ['entityType', 'Account'],
            ['id', 'acc-secret'],
        ]);

        // 6a. Missing Account READ or STREAM scope must throw Forbidden BEFORE EntityProvider::get().
        $epNever = $this->createMock(EntityProvider::class);
        $epNever->expects($this->never())->method('get');

        $aclNoStream = $this->createMock(Acl::class);
        $aclNoStream->method('tryCheck')->willReturnMap([
            ['Account', Table::ACTION_READ, true],
            ['Account', Table::ACTION_STREAM, false],
        ]);

        $actionNoScope = new GetStreamAttachments(
            $epNever,
            $aclNoStream,
            $this->createMock(SearchParamsFetcher::class),
            $this->createMock(StreamRecordService::class),
        );

        $threwScope = false;
        try {
            $actionNoScope->process($request);
        } catch (Forbidden) {
            $threwScope = true;
        }
        $this->assertTrue($threwScope, 'Core186 H-2: GetStreamAttachments must enforce scope READ/STREAM before EntityProvider::get().');

        // 6b. Non-admin missing entity (NotFound) vs forbidden entity (Forbidden("")) vs checkEntityStream=false -> IDENTICAL Forbidden message!
        $aclNonAdmin = $this->createMock(Acl::class);
        $aclNonAdmin->method('tryCheck')->willReturn(true);
        $aclNonAdmin->method('checkAdmin')->willReturn(false);
        $aclNonAdmin->method('checkEntityStream')->willReturn(false);

        $entity = $this->createMock(Entity::class);
        $messages = [];
        foreach (['missing', 'forbidden', 'no_stream'] as $case) {
            $ep = $this->createMock(EntityProvider::class);
            if ($case === 'missing') {
                $ep->method('get')->willThrowException(new NotFound());
            } elseif ($case === 'forbidden') {
                $ep->method('get')->willThrowException(new Forbidden());
            } else {
                $ep->method('get')->willReturn($entity);
            }

            $action = new GetStreamAttachments(
                $ep,
                $aclNonAdmin,
                $this->createMock(SearchParamsFetcher::class),
                $this->createMock(StreamRecordService::class),
            );

            try {
                $action->process($request);
                $this->fail("Expected Forbidden for case '$case'.");
            } catch (Forbidden $e) {
                $messages[$case] = $e->getMessage();
            }
        }

        $this->assertSame($messages['missing'], $messages['forbidden'], 'Core186 H-2: GetStreamAttachments must unify missing and forbidden responses.');
        $this->assertSame($messages['missing'], $messages['no_stream'], 'Core186 H-2: GetStreamAttachments must unify missing and no-stream responses.');
    }

    public function testUserAclManagerProviderHandlesUnsavedPortalUserAndFailsClosedOnInactiveRequestPortal(): void
    {
        // 7a. Unsaved Portal user (hasId() === false) must throw NotAvailable (NOT uncaught RuntimeException).
        $unsavedPortalUser = $this->createMock(User::class);
        $unsavedPortalUser->method('isPortal')->willReturn(true);
        $unsavedPortalUser->method('hasId')->willReturn(false);
        $unsavedPortalUser->method('getId')->willThrowException(new RuntimeException('Entity has no ID.'));
        $unsavedPortalUser->method('getPortalId')->willReturn(null);

        $appStateCrm = $this->createMock(ApplicationState::class);
        $appStateCrm->method('isPortal')->willReturn(false);

        $provider1 = new UserAclManagerProvider(
            $this->createMock(EntityManager::class),
            $this->createMock(AclManager::class),
            $this->createMock(AclManagerContainer::class),
            $appStateCrm,
            $this->createMock(Config::class),
        );

        $caughtNotAvailable = false;
        try {
            $provider1->get($unsavedPortalUser);
        } catch (NotAvailable) {
            $caughtNotAvailable = true;
        } catch (RuntimeException) {
            $caughtNotAvailable = false;
        }
        $this->assertTrue(
            $caughtNotAvailable,
            'Core186 M-3: UserAclManagerProvider::get() must throw NotAvailable (not uncaught RuntimeException) for unsaved Portal user without ID.'
        );

        // 7b. Request-portal user whose current request Portal is INACTIVE must fail closed with NotAvailable (NOT fall back to defaultPortalId).
        $portalUser = $this->createMock(User::class);
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('hasId')->willReturn(true);
        $portalUser->method('getId')->willReturn('portal-u-1');
        $portalUser->method('getPortalId')->willReturn(null);

        $inactiveRequestPortal = $this->createMock(Portal::class);
        $inactiveRequestPortal->method('getId')->willReturn('portal-req');
        $inactiveRequestPortal->method('isActive')->willReturn(false);

        $defaultPortal = $this->createMock(Portal::class);
        $defaultPortal->method('getId')->willReturn('portal-default');
        $defaultPortal->method('isActive')->willReturn(true);

        $appStatePortal = $this->createMock(ApplicationState::class);
        $appStatePortal->method('isPortal')->willReturn(true);
        $appStatePortal->method('getPortal')->willReturn($inactiveRequestPortal);
        $appStatePortal->method('hasUser')->willReturn(true);
        $appStatePortal->method('getUser')->willReturn($portalUser);

        $relSb = $this->createMock(RDBRelationSelectBuilder::class);
        $relSb->method('where')->willReturnSelf();
        $relSb->method('order')->willReturnSelf();
        $relSb->method('findOne')->willReturn($defaultPortal);

        $rel = $this->createMock(RDBRelation::class);
        $rel->method('where')->willReturn($relSb);
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getRelation')->willReturn($rel);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepo);

        $cfg = $this->createMock(Config::class);
        $cfg->method('get')->with('defaultPortalId')->willReturn('portal-default');

        $provider2 = new UserAclManagerProvider(
            $em,
            $this->createMock(AclManager::class),
            $this->createMock(AclManagerContainer::class),
            $appStatePortal,
            $cfg,
        );

        $failedClosed = false;
        try {
            $provider2->get($portalUser);
        } catch (NotAvailable) {
            $failedClosed = true;
        }
        $this->assertTrue(
            $failedClosed,
            'Core186 L-2: inactive request portal for current portal user must fail closed with NotAvailable instead of falling back to defaultPortalId.'
        );
    }

    public function testNoteMentionHookProcessorChecksFirstLastMiddleNameViaCheckField(): void
    {
        $em = $this->createMock(EntityManager::class);
        $note = new Note(Note::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => 'id'],
                'type' => ['type' => 'varchar'],
                'post' => ['type' => 'text'],
                'data' => ['type' => 'jsonObject'],
                'parentType' => ['type' => 'varchar'],
                'parentId' => ['type' => 'id'],
            ],
        ], $em);
        $note->set('id', 'note-1');
        $note->set('type', Note::TYPE_POST);
        $note->set('post', 'Hello @alice');

        $em->expects($this->never())->method('getRDBRepositoryByClass');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        // name & userName are allowed, forbiddenAttributeList is empty, but lastName checkField() is FALSE!
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => !($scope === User::ENTITY_TYPE && $field === 'lastName')
        );

        $currentUser = $this->createMock(User::class);
        $currentUser->method('getId')->willReturn('u-author');
        $currentUser->method('isPortal')->willReturn(false);

        $processor = new NoteMentionHookProcessor(
            $this->createMock(NotificationService::class),
            $em,
            $currentUser,
            $acl,
            $this->createMock(NotificationAccessChecker::class),
        );

        $processor->beforeSave($note);
        $data = $note->getData();
        $this->assertFalse(
            property_exists($data, 'mentions'),
            'Core186 L-1: NoteMentionHookProcessor must enforce checkField() on User.firstName/lastName/middleName.'
        );
    }
}
