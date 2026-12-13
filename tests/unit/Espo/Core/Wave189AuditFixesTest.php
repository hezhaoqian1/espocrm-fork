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
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\ApplicationState;
use Espo\Core\Authentication\Util\MethodProvider as AuthenticationMethodProvider;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\Link;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Converter as WhereConverter;
use Espo\Core\Select\Where\ConverterFactory as WhereConverterFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\PasswordHash;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Core\WebSocket\Submission;
use Espo\Entities\Email;
use Espo\Entities\EmailFolder;
use Espo\Entities\GroupEmailFolder;
use Espo\Entities\PasswordChangeRequest;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Tools\Activities\Upcoming\Params as UpcomingParams;
use Espo\Modules\Crm\Tools\Activities\UpcomingService;
use Espo\ORM\Defs;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Part\WhereClause;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Query\Union;
use Espo\ORM\Query\UnionBuilder;
use Espo\ORM\Query\UpdateBuilder;
use Espo\ORM\QueryBuilder as OrmQueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Email\InboxService;
use Espo\Tools\UserSecurity\Password\Checker as PasswordChecker;
use Espo\Tools\UserSecurity\Password\Generator as PasswordGenerator;
use Espo\Tools\UserSecurity\Password\Recovery\UrlValidator;
use Espo\Tools\UserSecurity\Password\RecoveryService;
use Espo\Tools\UserSecurity\Password\Sender as PasswordSender;
use Espo\Tools\UserSecurity\Password\Service as PasswordService;
use Espo\Tools\UserSecurity\RevokeAuthenticationTokensService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

/**
 * Wave #189: Closure of all 4 findings from Strict Adversarial Auditor ae1b081c
 * (#1 HIGH InboxService single-item tx/locks & markAllAsRead tx, #2 MEDIUM Parent->Child lock order
 * + source GroupEmailFolder FOR SHARE, #3 MEDIUM Password recovery in-tx revokeAll + expiry check,
 * #4 LOW UpcomingService backfill pagination & TOTAL_HAS_MORE).
 */
class Wave189AuditFixesTest extends TestCase
{
    public function testInboxServiceSingleItemMoveTrashAndMarkAllAsReadRunAtomicallyWithLocks(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $inTx = false;
        $txRuns = 0;
        $forUpdateInsideTx = 0;

        $email = $this->createMock(Email::class);
        $email->method('getId')->willReturn('em-1');
        $email->method('getGroupFolder')->willReturn(null);

        $emailSb = $this->createMock(RDBSelectBuilder::class);
        $emailSb->method('select')->willReturnSelf();
        $emailSb->method('where')->willReturnSelf();
        $emailSb->method('order')->willReturnSelf();
        $emailSb->method('forUpdate')->willReturnCallback(static function () use (&$inTx, &$forUpdateInsideTx, $emailSb): RDBSelectBuilder {
            if ($inTx) {
                $forUpdateInsideTx++;
            }

            return $emailSb;
        });
        $emailSb->method('find')->willReturn(new EntityCollection([$email]));

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('select')->willReturn($emailSb);
        $emailRepo->method('where')->willReturn($emailSb);
        $emailRepo->method('getById')->with('em-1')->willReturn($email);

        $personalFolder = $this->createMock(EmailFolder::class);
        $personalFolder->method('getId')->willReturn('ef-1');
        $efSb = $this->createMock(RDBSelectBuilder::class);
        $efSb->method('select')->willReturnSelf();
        $efSb->method('where')->willReturnSelf();
        $efSb->method('forShare')->willReturnSelf();
        $efSb->method('findOne')->willReturn($personalFolder);
        $efRepo = $this->createMock(RDBRepository::class);
        $efRepo->method('select')->willReturn($efSb);
        $efRepo->method('where')->willReturn($efSb);

        $updateBuilder = $this->createMock(UpdateBuilder::class);
        $updateBuilder->method('in')->willReturnSelf();
        $updateBuilder->method('set')->willReturnSelf();
        $updateBuilder->method('where')->willReturnSelf();
        $updateBuilder->method('build')->willReturn((new UpdateBuilder())->in(Email::RELATIONSHIP_EMAIL_USER)->set(['inTrash' => false])->build());

        $ormQb = $this->createMock(OrmQueryBuilder::class);
        $ormQb->method('update')->willReturn($updateBuilder);

        $updatesInsideTx = 0;
        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(static function () use (&$inTx, &$updatesInsideTx): PDOStatement {
            if ($inTx) {
                $updatesInsideTx++;
            }

            return new PDOStatement();
        });

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('isStarted')->willReturnCallback(static fn (): bool => $inTx);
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

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [Email::class, $emailRepo],
            [EmailFolder::class, $efRepo],
        ]);
        $em->method('getQueryBuilder')->willReturn($ormQb);
        $em->method('getQueryExecutor')->willReturn($executor);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getDefs')->willReturn($defs);

        $acl = $this->createMock(AclManager::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkEntityEdit')->willReturn(true);

        $svc = new InboxService(
            $user,
            $em,
            $acl,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $svc->moveToFolder('em-1', 'ef-1');
        $svc->retrieveFromTrash('em-1');
        $svc->markAllAsRead();

        $this->assertSame(
            3,
            $txRuns,
            'Auditor ae1b081c #1 HIGH: moveToFolder(), retrieveFromTrash(), and markAllAsRead() must each run inside TransactionManager::run().'
        );
        $this->assertSame(
            2,
            $forUpdateInsideTx,
            'Auditor ae1b081c #1 HIGH: single-item moveToFolder() and retrieveFromTrash() must acquire FOR UPDATE inside tx.'
        );
        $this->assertSame(
            4,
            $updatesInsideTx,
            'Auditor ae1b081c #1 HIGH: all DB updates (incl. both markAllAsRead UPDATEs) must run strictly inside tx.'
        );
    }

    public function testInboxServiceBatchMoveAcquiresParentFolderShareLocksBeforeChildEmailUpdateLocks(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $lockOrder = [];
        $inTx = false;

        $email1 = $this->createMock(Email::class);
        $email1->method('getId')->willReturn('em-1');
        $email1->method('getGroupFolder')->willReturn(Link::create('gf-source'));
        $email1->method('setGroupFolder')->willReturnSelf();
        $email1->method('setGroupStatusFolder')->willReturnSelf();

        $email2 = $this->createMock(Email::class);
        $email2->method('getId')->willReturn('em-2');
        $email2->method('getGroupFolder')->willReturn(null);
        $email2->method('setGroupFolder')->willReturnSelf();
        $email2->method('setGroupStatusFolder')->willReturnSelf();

        $gfSource = $this->createMock(GroupEmailFolder::class);
        $gfSource->method('getId')->willReturn('gf-source');
        $gfTarget = $this->createMock(GroupEmailFolder::class);
        $gfTarget->method('getId')->willReturn('gf-target');

        $provisionalSb = $this->createMock(RDBSelectBuilder::class);
        $provisionalSb->method('select')->willReturnSelf();
        $provisionalSb->method('where')->willReturnSelf();
        $provisionalSb->method('order')->willReturnSelf();
        $provisionalSb->method('forUpdate')->willReturnCallback(static function () use (&$inTx, &$lockOrder, $provisionalSb): RDBSelectBuilder {
            if ($inTx) {
                $lockOrder[] = 'Email:FOR_UPDATE';
            }

            return $provisionalSb;
        });
        $provisionalSb->method('find')->willReturn(new EntityCollection([$email1, $email2]));

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('select')->willReturn($provisionalSb);
        $emailRepo->method('where')->willReturn($provisionalSb);

        $lockedGfIds = null;
        $selectedGfColumns = null;
        $gfSb = $this->createMock(RDBSelectBuilder::class);
        $gfSb->method('select')->willReturnCallback(static function (mixed $cols) use (&$selectedGfColumns, $gfSb): RDBSelectBuilder {
            $selectedGfColumns = $cols;

            return $gfSb;
        });
        $gfSb->method('where')->willReturnCallback(static function (array $where) use (&$lockedGfIds, $gfSb): RDBSelectBuilder {
            if (isset($where['id'])) {
                $lockedGfIds = $where['id'];
            }

            return $gfSb;
        });
        $gfSb->method('order')->willReturnSelf();
        $gfSb->method('forShare')->willReturnCallback(static function () use (&$inTx, &$lockOrder, $gfSb): RDBSelectBuilder {
            if ($inTx) {
                $lockOrder[] = 'GroupEmailFolder:FOR_SHARE';
            }

            return $gfSb;
        });
        $gfSb->method('find')->willReturn(new EntityCollection([$gfSource, $gfTarget]));
        $gfSb->method('findOne')->willReturn($gfTarget);

        $gfRepo = $this->createMock(RDBRepository::class);
        $gfRepo->method('select')->willReturnCallback(static function (mixed $cols) use (&$selectedGfColumns, $gfSb): RDBSelectBuilder {
            $selectedGfColumns = $cols;

            return $gfSb;
        });
        $gfRepo->method('where')->willReturn($gfSb);
        $gfRepo->method('getById')->willReturn($gfTarget);

        $updateBuilder = $this->createMock(UpdateBuilder::class);
        $updateBuilder->method('in')->willReturnSelf();
        $updateBuilder->method('set')->willReturnSelf();
        $updateBuilder->method('where')->willReturnSelf();
        $updateBuilder->method('build')->willReturn((new UpdateBuilder())->in(Email::RELATIONSHIP_EMAIL_USER)->set(['inArchive' => false])->build());
        $ormQb = $this->createMock(OrmQueryBuilder::class);
        $ormQb->method('update')->willReturn($updateBuilder);

        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturn(new PDOStatement());

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('isStarted')->willReturnCallback(static fn (): bool => $inTx);
        $tm->method('run')->willReturnCallback(static function (callable $fn) use (&$inTx): mixed {
            $inTx = true;
            try {
                return $fn();
            } finally {
                $inTx = false;
            }
        });

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn(null);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [Email::class, $emailRepo],
            [GroupEmailFolder::class, $gfRepo],
        ]);
        $em->method('getEntityById')->with(GroupEmailFolder::ENTITY_TYPE, 'gf-source')->willReturn($gfSource);
        $em->method('getQueryBuilder')->willReturn($ormQb);
        $em->method('getQueryExecutor')->willReturn($executor);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getDefs')->willReturn($defs);

        $acl = $this->createMock(AclManager::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkEntityEdit')->willReturn(true);

        $svc = new InboxService(
            $user,
            $em,
            $acl,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $svc->moveToFolderIdList(['em-2', 'em-1'], 'group:gf-target');

        $this->assertGreaterThanOrEqual(2, count($lockOrder));
        $this->assertSame(
            'GroupEmailFolder:FOR_SHARE',
            $lockOrder[0],
            'Auditor ae1b081c #2 MEDIUM: Parent GroupEmailFolder FOR SHARE locks must be acquired BEFORE child Email FOR UPDATE locks.'
        );
        $this->assertSame(
            'Email:FOR_UPDATE',
            $lockOrder[1],
            'Auditor ae1b081c #2 MEDIUM: Child Email FOR UPDATE must follow parent GroupEmailFolder FOR SHARE.'
        );
        $this->assertSame(
            ['gf-source', 'gf-target'],
            $lockedGfIds,
            'Auditor ae1b081c #2 MEDIUM: Both source and target GroupEmailFolders must be locked FOR SHARE in sorted ID order.'
        );
        $this->assertIsArray($selectedGfColumns);
        $this->assertNotContains(
            'skipNotifications',
            $selectedGfColumns,
            'GroupEmailFolder schema does not have skipNotifications; FOR SHARE select must only select valid GroupEmailFolder columns.'
        );
    }

    public function testPasswordServiceChangePasswordByRecoveryRevokesTokensInsideTransactionAndRejectsExpiredRequest(): void
    {
        // 3a. revokeAll() MUST run strictly INSIDE TransactionManager::run()!
        $inTx = false;
        $revokedInsideTx = false;

        $activeUser = $this->createMock(User::class);
        $activeUser->method('getId')->willReturn('u-1');
        $activeUser->method('isActive')->willReturn(true);
        $activeUser->method('isApi')->willReturn(false);
        $activeUser->method('isSystem')->willReturn(false);
        $activeUser->method('isPortal')->willReturn(false);
        $activeUser->method('isRegular')->willReturn(true);

        $freshRequest = $this->createMock(PasswordChangeRequest::class);
        $freshRequest->method('getId')->willReturn('pcr-1');
        $freshRequest->method('getUserId')->willReturn('u-1');
        $freshRequest->method('getUrl')->willReturn('https://example.test');
        $freshRequest->method('get')->willReturnMap([
            ['createdAt', gmdate('Y-m-d H:i:s')],
        ]);

        $userSb = $this->createMock(RDBSelectBuilder::class);
        $userSb->method('select')->willReturnSelf();
        $userSb->method('where')->willReturnSelf();
        $userSb->method('forUpdate')->willReturnSelf();
        $userSb->method('findOne')->willReturn($activeUser);
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('select')->willReturn($userSb);
        $userRepo->method('where')->willReturn($userSb);
        $userRepo->method('getById')->with('u-1')->willReturn($activeUser);

        $reqSb = $this->createMock(RDBSelectBuilder::class);
        $reqSb->method('where')->willReturnSelf();
        $reqSb->method('forUpdate')->willReturnSelf();
        $reqSb->method('order')->willReturnSelf();
        $reqSb->method('limit')->willReturnSelf();
        $reqSb->method('findOne')->willReturn($freshRequest);
        $reqSb->method('find')->willReturn(new EntityCollection([]));
        $reqRepo = $this->createMock(RDBRepository::class);
        $reqRepo->method('where')->willReturn($reqSb);

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('run')->willReturnCallback(static function (callable $fn) use (&$inTx): mixed {
            $inTx = true;
            try {
                return $fn();
            } finally {
                $inTx = false;
            }
        });

        $em = $this->createMock(CoreEntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getEntityById')->with(User::ENTITY_TYPE, 'u-1')->willReturn($activeUser);
        $em->method('getRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [PasswordChangeRequest::class, $reqRepo],
        ]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(static fn (string $k, mixed $d = null): mixed => match ($k) {
            'passwordRecoveryDisabled' => false,
            'passwordRecoveryRequestLifetime' => '3 hours',
            'passwordChangeRequestNewUserLifetime' => '2 days',
            'passwordChangeRequestExistingUserLifetime' => '2 days',
            default => $d,
        });

        $recoveryService = new RecoveryService(
            $em,
            $config,
            $this->createMock(EmailSender::class),
            $this->createMock(HtmlizerFactory::class),
            $this->createMock(TemplateFileManager::class),
            $this->createMock(Log::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(AuthenticationMethodProvider::class),
            $this->createMock(UrlValidator::class),
            $this->createMock(ApplicationConfig::class),
        );

        $revokeService = $this->createMock(RevokeAuthenticationTokensService::class);
        $revokeService->expects($this->once())
            ->method('revokeAll')
            ->with('u-1')
            ->willReturnCallback(static function () use (&$inTx, &$revokedInsideTx): void {
                $revokedInsideTx = $inTx;
            });

        $hash = $this->createMock(PasswordHash::class);
        $hash->method('hash')->willReturn('hashed');
        $checker = $this->createMock(PasswordChecker::class);
        $checker->method('checkStrength')->willReturn(true);
        $fieldValidationManager = $this->createMock(FieldValidationManager::class);
        $fieldValidationManager->method('check')->willReturn(true);
        $authMethodProvider = $this->createMock(AuthenticationMethodProvider::class);
        $authMethodProvider->method('get')->willReturn('Espo');

        $passwordService = new PasswordService(
            $this->createMock(User::class),
            $this->createMock(ServiceContainer::class),
            $this->createMock(EmailSender::class),
            $config,
            $this->createMock(PasswordGenerator::class),
            $this->createMock(PasswordSender::class),
            $hash,
            $em,
            $recoveryService,
            $fieldValidationManager,
            $checker,
            $authMethodProvider,
            $this->createMock(ApplicationState::class),
            $revokeService,
        );

        $passwordService->changePasswordByRecovery('req-fresh', 'StrongPass123!');

        $this->assertTrue(
            $revokedInsideTx,
            'Auditor ae1b081c #3 MEDIUM: revokeAll() must run strictly INSIDE TransactionManager::run() so password change and token revocation are atomic.'
        );

        // 3b. Expired request (createdAt 10 days ago) MUST be rejected with NotFound!
        $expiredRequest = $this->createMock(PasswordChangeRequest::class);
        $expiredRequest->method('getId')->willReturn('pcr-expired');
        $expiredRequest->method('getUserId')->willReturn('u-1');
        $expiredRequest->method('get')->willReturnMap([
            ['createdAt', gmdate('Y-m-d H:i:s', time() - 10 * 86400)],
        ]);

        $reqSbExpired = $this->createMock(RDBSelectBuilder::class);
        $reqSbExpired->method('where')->willReturnSelf();
        $reqSbExpired->method('forUpdate')->willReturnSelf();
        $reqSbExpired->method('findOne')->willReturn($expiredRequest);
        $reqRepoExpired = $this->createMock(RDBRepository::class);
        $reqRepoExpired->method('where')->willReturn($reqSbExpired);

        $emExpired = $this->createMock(CoreEntityManager::class);
        $emExpired->method('getTransactionManager')->willReturn($tm);
        $emExpired->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [PasswordChangeRequest::class, $reqRepoExpired],
        ]);
        $emExpired->expects($this->never())->method('saveEntity');

        $recoveryExpired = new RecoveryService(
            $emExpired,
            $config,
            $this->createMock(EmailSender::class),
            $this->createMock(HtmlizerFactory::class),
            $this->createMock(TemplateFileManager::class),
            $this->createMock(Log::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(AuthenticationMethodProvider::class),
            $this->createMock(UrlValidator::class),
            $this->createMock(ApplicationConfig::class),
        );

        $passwordServiceExpired = new PasswordService(
            $this->createMock(User::class),
            $this->createMock(ServiceContainer::class),
            $this->createMock(EmailSender::class),
            $config,
            $this->createMock(PasswordGenerator::class),
            $this->createMock(PasswordSender::class),
            $hash,
            $emExpired,
            $recoveryExpired,
            $this->createMock(FieldValidationManager::class),
            $checker,
            $authMethodProvider,
            $this->createMock(ApplicationState::class),
            $this->createMock(RevokeAuthenticationTokensService::class),
        );

        $threwExpired = false;
        try {
            $passwordServiceExpired->changePasswordByRecovery('req-expired', 'StrongPass123!');
        } catch (NotFound) {
            $threwExpired = true;
        }
        $this->assertTrue(
            $threwExpired,
            'Auditor ae1b081c #3 MEDIUM: expired PasswordChangeRequest must be rejected with NotFound even if cleanup cron has not run.'
        );
    }

    public function testUpcomingServiceGetListBackfillsUnderfilledPagesAndSignalsTotalHasMoreWhenFiltered(): void
    {
        $targetUser = $this->createMock(User::class);
        $targetUser->method('getId')->willReturn('u-target');

        $denied = $this->createMock(CoreEntity::class);
        $denied->method('getId')->willReturn('m-denied-1');

        $ok1 = $this->createMock(CoreEntity::class);
        $ok1->method('getId')->willReturn('m-ok-1');
        $ok1->method('hasLinkParentField')->willReturn(false);

        $ok2 = $this->createMock(CoreEntity::class);
        $ok2->method('getId')->willReturn('m-ok-2');
        $ok2->method('hasLinkParentField')->willReturn(false);

        $ok3 = $this->createMock(CoreEntity::class);
        $ok3->method('getId')->willReturn('m-ok-3');
        $ok3->method('hasLinkParentField')->willReturn(false);

        $allSqlRows = [
            ['entityType' => Meeting::ENTITY_TYPE, 'id' => 'm-denied-1'],
            ['entityType' => Meeting::ENTITY_TYPE, 'id' => 'm-ok-1'],
            ['entityType' => Meeting::ENTITY_TYPE, 'id' => 'm-ok-2'],
            ['entityType' => Meeting::ENTITY_TYPE, 'id' => 'm-ok-3'],
        ];

        $selectQuery = Select::fromRaw(['from' => Meeting::ENTITY_TYPE]);
        $ormSb = $this->createMock(OrmSelectBuilder::class);
        $ormSb->method('select')->willReturnSelf();
        $ormSb->method('build')->willReturn($selectQuery);

        $coreSb = $this->createMock(SelectBuilder::class);
        $coreSb->method('from')->willReturnSelf();
        $coreSb->method('forUser')->willReturnSelf();
        $coreSb->method('withStrictAccessControl')->willReturnSelf();
        $coreSb->method('withPrimaryFilter')->willReturnSelf();
        $coreSb->method('withWhere')->willReturnSelf();
        $coreSb->method('clone')->willReturnSelf();
        $coreSb->method('build')->willReturn($selectQuery);
        $coreSb->method('buildQueryBuilder')->willReturn($ormSb);

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $curOffset = 0;
        $curLimit = 2;
        $unionBuilder = $this->createMock(UnionBuilder::class);
        $unionBuilder->method('query')->willReturnSelf();
        $unionBuilder->method('order')->willReturnSelf();
        $unionBuilder->method('limit')->willReturnCallback(
            static function (?int $offset, ?int $max) use (&$curOffset, &$curLimit, $unionBuilder): UnionBuilder {
                $curOffset = $offset ?? 0;
                $curLimit = $max ?? 10;

                return $unionBuilder;
            }
        );
        $unionBuilder->method('build')->willReturnCallback(
            static function () use (&$curOffset, &$curLimit): Union {
                return Union::fromRaw([
                    'queries' => [Select::fromRaw(['from' => Meeting::ENTITY_TYPE])],
                    'offset' => $curOffset,
                    'limit' => $curLimit,
                ]);
            }
        );

        $countSelectBuilder = $this->createMock(OrmSelectBuilder::class);
        $countSelectBuilder->method('fromQuery')->willReturnSelf();
        $countSelectBuilder->method('select')->willReturnSelf();
        $countSelectBuilder->method('build')->willReturn(Select::fromRaw(['from' => Meeting::ENTITY_TYPE]));

        $ormQb = $this->createMock(OrmQueryBuilder::class);
        $ormQb->method('union')->willReturn($unionBuilder);
        $ormQb->method('select')->willReturn($countSelectBuilder);

        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(
            function (object $query) use ($allSqlRows): PDOStatement {
                $sth = $this->createMock(PDOStatement::class);
                if ($query instanceof Select) {
                    $sth->method('fetch')->with(PDO::FETCH_ASSOC)->willReturn(['count' => count($allSqlRows)]);

                    return $sth;
                }
                if ($query instanceof Union) {
                    $raw = $query->getRaw();
                    $slice = array_slice($allSqlRows, (int) ($raw['offset'] ?? 0), (int) ($raw['limit'] ?? 10));
                    $sth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn($slice);

                    return $sth;
                }

                return $sth;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->willReturnCallback(static fn (string $type, string $id): mixed => match ("$type:$id") {
            User::ENTITY_TYPE . ':u-target' => $targetUser,
            Meeting::ENTITY_TYPE . ':m-denied-1' => $denied,
            Meeting::ENTITY_TYPE . ':m-ok-1' => $ok1,
            Meeting::ENTITY_TYPE . ':m-ok-2' => $ok2,
            Meeting::ENTITY_TYPE . ':m-ok-3' => $ok3,
            default => null,
        });
        $em->method('getQueryBuilder')->willReturn($ormQb);
        $em->method('getQueryExecutor')->willReturn($executor);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('tryCheck')->willReturnCallback(static fn (mixed $s): bool => $s !== $denied);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (mixed $path): mixed => match ($path) {
            ['scopes', Meeting::ENTITY_TYPE, 'activity'] => true,
            ['scopes', Meeting::ENTITY_TYPE, 'activityStatusList'] => ['Planned'],
            ['entityDefs', Meeting::ENTITY_TYPE, 'fields', 'dateStart'] => ['type' => 'datetime'],
            ['entityDefs', Meeting::ENTITY_TYPE, 'fields', 'dateEnd'] => ['type' => 'datetime'],
            ['entityDefs', Meeting::ENTITY_TYPE, 'fields', 'dateStart', 'type'] => 'datetime',
            ['entityDefs', Meeting::ENTITY_TYPE, 'fields', 'dateEnd', 'type'] => 'datetime',
            default => null,
        });

        $recordService = $this->createMock(RecordService::class);
        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->willReturn($recordService);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn([Meeting::ENTITY_TYPE]);

        $converter = $this->createMock(WhereConverter::class);
        $converter->method('convert')->willReturn(WhereClause::fromRaw([]));
        $whereConverterFactory = $this->createMock(WhereConverterFactory::class);
        $whereConverterFactory->method('create')->willReturn($converter);

        $svc = new UpcomingService(
            $whereConverterFactory,
            $sbf,
            $config,
            $metadata,
            $acl,
            $em,
            $serviceContainer,
            $this->createMock(ApplicationConfig::class),
        );

        $result = $svc->get('u-target', new UpcomingParams(
            offset: 0,
            maxSize: 2,
            futureDays: 3,
            entityTypeList: [Meeting::ENTITY_TYPE],
        ));

        $ids = [];
        foreach ($result->getCollection() as $item) {
            $ids[] = $item->getId();
        }

        $this->assertSame(
            ['m-ok-1', 'm-ok-2'],
            $ids,
            'Auditor ae1b081c #4 LOW: UpcomingService::get() must backfill filtered-out rows instead of returning an underfilled page.'
        );
        $this->assertSame(
            RecordCollection::TOTAL_HAS_MORE,
            $result->getTotal(),
            'Auditor ae1b081c #4 LOW: UpcomingService::get() must signal TOTAL_HAS_MORE (-1) when ACL filtering skipped rows and more records remain.'
        );
    }
}
