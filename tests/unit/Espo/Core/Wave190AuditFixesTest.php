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
use Espo\Core\Authentication\Logins\Espo as EspoLogin;
use Espo\Core\Authentication\Util\MethodProvider as AuthenticationMethodProvider;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\PasswordHash;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Core\WebSocket\Submission;
use Espo\Entities\Note;
use Espo\Entities\PasswordChangeRequest;
use Espo\Entities\User;
use Espo\Entities\UserReaction;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\OAuthServer\Entities\AccessToken;
use Espo\Tools\OAuthServer\Entities\AuthorizationCode;
use Espo\Tools\OAuthServer\Entities\RefreshToken;
use Espo\Tools\OAuthServer\Record\RevokeService;
use Espo\Tools\OAuthServer\Record\RevokeService\Params as RevokeParams;
use Espo\Tools\Stream\MyReactionsService;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\UserReaction\NotificationService;
use Espo\Tools\UserSecurity\Password\Checker as PasswordChecker;
use Espo\Tools\UserSecurity\Password\Generator as PasswordGenerator;
use Espo\Tools\UserSecurity\Password\Recovery\UrlValidator;
use Espo\Tools\UserSecurity\Password\RecoveryService;
use Espo\Tools\UserSecurity\Password\Sender as PasswordSender;
use Espo\Tools\UserSecurity\Password\Service as PasswordService;
use Espo\Tools\UserSecurity\RevokeAuthenticationTokensService;
use PDOStatement;
use PHPUnit\Framework\TestCase;

/**
 * Wave #190: Closure of Strict Auditor 8ce94cec (#1 & #2 LOW MyReactionsService)
 * and QA [15:22] high-value security radar items BUG-27, BUG-28, BUG-29, BUG-59 V3.
 */
class Wave190AuditFixesTest extends TestCase
{
    public function testMyReactionsServiceReactLocksParentUserAndAllUserReactionsWithoutTypeFilter(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->with('availableReactions')->willReturn(['Like', 'Heart']);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $lockOrder = [];
        $reactionWhereClauses = [];
        $inTx = false;

        $userSb = $this->createMock(RDBSelectBuilder::class);
        $userSb->method('select')->willReturnSelf();
        $userSb->method('where')->willReturnSelf();
        $userSb->method('forUpdate')->willReturnCallback(static function () use (&$inTx, &$lockOrder, $userSb): RDBSelectBuilder {
            if ($inTx) {
                $lockOrder[] = 'User:FOR_UPDATE';
            }

            return $userSb;
        });
        $userSb->method('findOne')->willReturn($user);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('select')->willReturn($userSb);
        $userRepo->method('where')->willReturn($userSb);
        $userRepo->method('forUpdate')->willReturn($userSb);

        $newReaction = $this->createMock(UserReaction::class);
        $newReaction->method('setParent')->willReturnSelf();
        $newReaction->method('setUser')->willReturnSelf();
        $newReaction->method('setType')->willReturnSelf();

        $reactionSb = $this->createMock(RDBSelectBuilder::class);
        $reactionSb->method('select')->willReturnSelf();
        $reactionSb->method('where')->willReturnCallback(static function (array $where) use (&$reactionWhereClauses, $reactionSb): RDBSelectBuilder {
            $reactionWhereClauses[] = $where;

            return $reactionSb;
        });
        $reactionSb->method('order')->willReturnSelf();
        $reactionSb->method('forUpdate')->willReturnCallback(static function () use (&$inTx, &$lockOrder, $reactionSb): RDBSelectBuilder {
            if ($inTx) {
                $lockOrder[] = 'UserReaction:FOR_UPDATE';
            }

            return $reactionSb;
        });
        $reactionSb->method('find')->willReturn(new EntityCollection([], UserReaction::ENTITY_TYPE));
        $reactionSb->method('findOne')->willReturn(null);

        $reactionRepo = $this->createMock(RDBRepository::class);
        $reactionRepo->method('select')->willReturn($reactionSb);
        $reactionRepo->method('where')->willReturnCallback(static function (array $where) use (&$reactionWhereClauses, $reactionSb): RDBSelectBuilder {
            $reactionWhereClauses[] = $where;

            return $reactionSb;
        });
        $reactionRepo->method('forUpdate')->willReturnCallback(static function () use (&$inTx, &$lockOrder, $reactionSb): RDBSelectBuilder {
            if ($inTx) {
                $lockOrder[] = 'UserReaction:FOR_UPDATE';
            }

            return $reactionSb;
        });
        $reactionRepo->method('getNew')->willReturn($newReaction);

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

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getQueryExecutor')->willReturn($executor);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [UserReaction::class, $reactionRepo],
        ]);

        $note = new Note(Note::ENTITY_TYPE, ['attributes' => [
            'id' => ['type' => 'id'],
            'type' => ['type' => 'varchar'],
            'isInternal' => ['type' => 'bool'],
            'parentType' => ['type' => 'varchar'],
            'parentId' => ['type' => 'id'],
            'relatedType' => ['type' => 'varchar'],
            'relatedId' => ['type' => 'id'],
        ]], $em);
        $note->set(['id' => 'n-1', 'type' => Note::TYPE_POST, 'isInternal' => false]);

        $svc = new MyReactionsService(
            $config,
            $em,
            $user,
            $this->createMock(Submission::class),
            $this->createMock(NotificationService::class),
            $acl,
            $this->createMock(Metadata::class),
        );

        $svc->react($note, 'Like');

        $this->assertGreaterThanOrEqual(2, count($lockOrder));
        $this->assertSame(
            'User:FOR_UPDATE',
            $lockOrder[0],
            'Auditor 8ce94cec #1: react() must lock parent User FOR UPDATE before UserReaction to prevent MariaDB gap-lock deadlocks and PostgreSQL duplicate reactions.'
        );
        $this->assertSame(
            'UserReaction:FOR_UPDATE',
            $lockOrder[1],
            'Auditor 8ce94cec #1: react() must lock existing UserReaction rows after parent User.'
        );
        $this->assertNotEmpty($reactionWhereClauses);
        $this->assertArrayNotHasKey(
            'type',
            $reactionWhereClauses[0],
            'Auditor 8ce94cec #1: UserReaction FOR UPDATE query must NOT filter by type so cross-type reactions are serialized cleanly.'
        );
    }

    public function testMyReactionsServiceReactDoesNotEmitDuplicateWebSocketOrNotificationOnIdempotentNoOp(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->with('availableReactions')->willReturn(['Like']);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $existingReaction = $this->createMock(UserReaction::class);
        $existingReaction->method('getId')->willReturn('ur-1');
        $existingReaction->method('getType')->willReturn('Like');

        $userSb = $this->createMock(RDBSelectBuilder::class);
        $userSb->method('select')->willReturnSelf();
        $userSb->method('where')->willReturnSelf();
        $userSb->method('forUpdate')->willReturnSelf();
        $userSb->method('findOne')->willReturn($user);
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('select')->willReturn($userSb);
        $userRepo->method('where')->willReturn($userSb);
        $userRepo->method('forUpdate')->willReturn($userSb);

        $reactionSb = $this->createMock(RDBSelectBuilder::class);
        $reactionSb->method('select')->willReturnSelf();
        $reactionSb->method('where')->willReturnSelf();
        $reactionSb->method('order')->willReturnSelf();
        $reactionSb->method('forUpdate')->willReturnSelf();
        $reactionSb->method('find')->willReturn(new EntityCollection([$existingReaction], UserReaction::ENTITY_TYPE));
        $reactionSb->method('findOne')->willReturn($existingReaction);

        $reactionRepo = $this->createMock(RDBRepository::class);
        $reactionRepo->method('select')->willReturn($reactionSb);
        $reactionRepo->method('where')->willReturn($reactionSb);
        $reactionRepo->method('forUpdate')->willReturn($reactionSb);

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('isStarted')->willReturn(false);
        $tm->method('run')->willReturnCallback(static fn (callable $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [UserReaction::class, $reactionRepo],
        ]);
        $em->expects($this->never())->method('saveEntity');

        $wsCalls = 0;
        $ws = $this->createMock(Submission::class);
        $ws->method('submit')->willReturnCallback(static function () use (&$wsCalls): void {
            $wsCalls++;
        });

        $notifCalls = 0;
        $notif = $this->createMock(NotificationService::class);
        $notif->method('notifyNote')->willReturnCallback(static function () use (&$notifCalls): void {
            $notifCalls++;
        });

        $note = new Note(Note::ENTITY_TYPE, ['attributes' => [
            'id' => ['type' => 'id'],
            'type' => ['type' => 'varchar'],
            'isInternal' => ['type' => 'bool'],
            'parentType' => ['type' => 'varchar'],
            'parentId' => ['type' => 'id'],
            'relatedType' => ['type' => 'varchar'],
            'relatedId' => ['type' => 'id'],
        ]], $em);
        $note->set(['id' => 'n-1', 'type' => Note::TYPE_POST, 'isInternal' => false]);

        $svc = new MyReactionsService(
            $config,
            $em,
            $user,
            $ws,
            $notif,
            $acl,
            $this->createMock(Metadata::class),
        );

        $svc->react($note, 'Like');

        $this->assertSame(
            0,
            $wsCalls,
            'Auditor 8ce94cec #2: Idempotent react() no-op must NOT dispatch duplicate WebSocket updates.'
        );
        $this->assertSame(
            0,
            $notifCalls,
            'Auditor 8ce94cec #2: Idempotent react() no-op must NOT dispatch duplicate notifications.'
        );
    }

    public function testOAuthRevokeServiceRevokesActiveAuthorizationCodesWithKeysetPagination(): void
    {
        $refreshSb = $this->createMock(RDBSelectBuilder::class);
        $refreshSb->method('where')->willReturnSelf();
        $refreshSb->method('join')->willReturnSelf();
        $refreshSb->method('order')->willReturnSelf();
        $refreshSb->method('limit')->willReturnSelf();
        $refreshSb->method('forUpdate')->willReturnSelf();
        $refreshSb->method('find')->willReturn(new EntityCollection([], RefreshToken::ENTITY_TYPE));
        $refreshRepo = $this->createMock(RDBRepository::class);
        $refreshRepo->method('select')->willReturn($refreshSb);
        $refreshRepo->method('where')->willReturn($refreshSb);

        $accessSb = $this->createMock(RDBSelectBuilder::class);
        $accessSb->method('where')->willReturnSelf();
        $accessSb->method('join')->willReturnSelf();
        $accessSb->method('order')->willReturnSelf();
        $accessSb->method('limit')->willReturnSelf();
        $accessSb->method('forUpdate')->willReturnSelf();
        $accessSb->method('find')->willReturn(new EntityCollection([], AccessToken::ENTITY_TYPE));
        $accessRepo = $this->createMock(RDBRepository::class);
        $accessRepo->method('select')->willReturn($accessSb);
        $accessRepo->method('where')->willReturn($accessSb);

        $authCodeRevoked = false;
        $authCode = $this->createMock(AuthorizationCode::class);
        $authCode->method('getId')->willReturn('ac-1');
        $authCode->method('setRevoked')->willReturnCallback(static function () use (&$authCodeRevoked, $authCode): AuthorizationCode {
            $authCodeRevoked = true;

            return $authCode;
        });

        $authCodeSb = $this->createMock(RDBSelectBuilder::class);
        $authCodeSb->method('where')->willReturnSelf();
        $authCodeSb->method('join')->willReturnSelf();
        $authCodeSb->method('order')->willReturnSelf();
        $authCodeSb->method('limit')->willReturnSelf();
        $authCodeSb->method('forUpdate')->willReturnSelf();
        $authCodeSb->method('find')->willReturn(new EntityCollection([$authCode], AuthorizationCode::ENTITY_TYPE));
        $authCodeRepo = $this->createMock(RDBRepository::class);
        $authCodeRepo->method('select')->willReturn($authCodeSb);
        $authCodeRepo->method('where')->willReturn($authCodeSb);

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('run')->willReturnCallback(static fn (callable $fn): mixed => $fn());

        $userLockSb = $this->createMock(RDBSelectBuilder::class);
        $userLockSb->method('where')->willReturnSelf();
        $userLockSb->method('order')->willReturnSelf();
        $userLockSb->method('forUpdate')->willReturnSelf();
        $userLockSb->method('find')->willReturn(new EntityCollection([], User::ENTITY_TYPE));
        $userLockRepo = $this->createMock(RDBRepository::class);
        $userLockRepo->method('select')->willReturn($userLockSb);

        $savedEntities = [];
        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userLockRepo],
            [RefreshToken::class, $refreshRepo],
            [AccessToken::class, $accessRepo],
            [AuthorizationCode::class, $authCodeRepo],
        ]);
        $em->method('saveEntity')->willReturnCallback(static function (mixed $e) use (&$savedEntities): void {
            $savedEntities[] = $e;
        });

        $revokeService = new RevokeService($em);
        $revokeService->revoke(new RevokeParams(userId: 'u-1'));

        $this->assertTrue(
            $authCodeRevoked,
            'QA BUG-27: OAuthServer\\Record\\RevokeService::revoke() must revoke active AuthorizationCode records too.'
        );
        $this->assertContains(
            $authCode,
            $savedEntities,
            'QA BUG-27: Revoked AuthorizationCode must be persisted via saveEntity().'
        );
    }

    public function testPasswordServiceChangePasswordWithCheckAndUserRevokeTokensHookRevokeAllCredentials(): void
    {
        // Part A (BUG-27): changePasswordWithCheck() must run inside tx and call revokeAll($userId).
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-self');
        $user->method('isActive')->willReturn(true);
        $user->method('isAdmin')->willReturn(false);
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isApi')->willReturn(false);
        $user->method('isSystem')->willReturn(false);
        $user->method('getPassword')->willReturn('$2y$10$oldhash');

        $userSb = $this->createMock(RDBSelectBuilder::class);
        $userSb->method('select')->willReturnSelf();
        $userSb->method('where')->willReturnSelf();
        $userSb->method('forUpdate')->willReturnSelf();
        $userSb->method('findOne')->willReturn($user);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('u-self')->willReturn($user);
        $userRepo->method('select')->willReturn($userSb);
        $userRepo->method('where')->willReturn($userSb);

        $inTx = false;
        $revokedInsideTx = false;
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
        $em->method('getRepositoryByClass')->willReturnMap([[User::class, $userRepo]]);
        $em->method('getRDBRepositoryByClass')->willReturnMap([[User::class, $userRepo]]);
        $em->method('getTransactionManager')->willReturn($tm);

        $recovery = $this->createMock(RecoveryService::class);
        $revokeSvc = $this->createMock(RevokeAuthenticationTokensService::class);
        $revokeSvc->method('revokeAll')->with('u-self')->willReturnCallback(static function () use (&$inTx, &$revokedInsideTx): void {
            if ($inTx) {
                $revokedInsideTx = true;
            }
        });

        $passwordHash = $this->createMock(PasswordHash::class);
        $passwordHash->method('verify')->willReturn(true);
        $passwordHash->method('hash')->willReturn('$2y$10$newhash');

        $checker = $this->createMock(PasswordChecker::class);
        $checker->method('checkStrength')->willReturn(true);
        $fvm = $this->createMock(FieldValidationManager::class);
        $fvm->method('check')->willReturn(true);
        $authMethod = $this->createMock(AuthenticationMethodProvider::class);
        $authMethod->method('get')->willReturn(EspoLogin::NAME);

        $pwService = new PasswordService(
            $user,
            $this->createMock(ServiceContainer::class),
            $this->createMock(EmailSender::class),
            $this->createMock(Config::class),
            $this->createMock(PasswordGenerator::class),
            $this->createMock(PasswordSender::class),
            $passwordHash,
            $em,
            $recovery,
            $fvm,
            $checker,
            $authMethod,
            $this->createMock(ApplicationState::class),
            $revokeSvc,
        );

        $pwService->changePasswordWithCheck('u-self', 'NewPass123!', 'OldPass123!');

        $this->assertTrue(
            $revokedInsideTx,
            'QA BUG-27: changePasswordWithCheck() must invoke RevokeAuthenticationTokensService::revokeAll() atomically inside tx.'
        );

        // Part B (BUG-27 & BUG-28): ORM hook Espo\Hooks\User\RevokeTokens must exist and revoke on deactivation/password change.
        $hookClass = 'Espo\\Hooks\\User\\RevokeTokens';
        $this->assertTrue(
            class_exists($hookClass),
            'QA BUG-27/BUG-28: Auto-discovered User AfterSave hook Espo\\Hooks\\User\\RevokeTokens must exist.'
        );

        $hookRevokedIds = [];
        $hookRevokeSvc = $this->createMock(RevokeAuthenticationTokensService::class);
        $hookRevokeSvc->method('revokeAll')->willReturnCallback(static function (string $id) use (&$hookRevokedIds): void {
            $hookRevokedIds[] = $id;
        });

        $pcr = $this->createMock(PasswordChangeRequest::class);
        $pcr->method('getId')->willReturn('pcr-1');
        $pcrSb = $this->createMock(RDBSelectBuilder::class);
        $pcrSb->method('where')->willReturnSelf();
        $pcrSb->method('order')->willReturnSelf();
        $pcrSb->method('limit')->willReturnSelf();
        $pcrSb->method('forUpdate')->willReturnSelf();
        $pcrSb->method('find')->willReturn(new EntityCollection([$pcr], PasswordChangeRequest::ENTITY_TYPE));
        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')->willReturn($pcrSb);

        $hookTm = $this->createMock(TransactionManager::class);
        $hookTm->method('run')->willReturnCallback(static fn (callable $fn): mixed => $fn());
        $hookTm->method('getLevel')->willReturn(1);

        $removedRequests = 0;
        $hookEm = $this->createMock(EntityManager::class);
        $hookEm->method('getTransactionManager')->willReturn($hookTm);
        $hookEm->method('getRDBRepositoryByClass')->willReturnMap([
            [PasswordChangeRequest::class, $pcrRepo],
        ]);
        $hookEm->method('removeEntity')->willReturnCallback(static function () use (&$removedRequests): void {
            $removedRequests++;
        });

        /** @var object $hook */
        $hook = new $hookClass($hookRevokeSvc, $hookEm);

        // 1. Deactivation (isActive true -> false) revokes tokens & removes pending recovery requests.
        $deactivatedUser = $this->createMock(User::class);
        $deactivatedUser->method('isNew')->willReturn(false);
        $deactivatedUser->method('getId')->willReturn('u-deact');
        $deactivatedUser->method('isActive')->willReturn(false);
        $deactivatedUser->method('isAttributeChanged')->willReturnCallback(
            static fn (string $a): bool => $a === User::FIELD_IS_ACTIVE
        );
        $hook->afterSave($deactivatedUser, SaveOptions::fromAssoc([]));

        $this->assertSame(['u-deact'], $hookRevokedIds);
        $this->assertSame(1, $removedRequests, 'QA BUG-28: Deactivation must remove pending PasswordChangeRequests.');

        // 2. SILENT password save (e.g., sendAccessInfoForNewUser) revokes tokens but preserves PasswordChangeRequest!
        $silentPwdUser = $this->createMock(User::class);
        $silentPwdUser->method('isNew')->willReturn(false);
        $silentPwdUser->method('getId')->willReturn('u-new-welcome');
        $silentPwdUser->method('isActive')->willReturn(true);
        $silentPwdUser->method('isAttributeChanged')->willReturnCallback(
            static fn (string $a): bool => $a === User::FIELD_PASSWORD
        );
        $hook->afterSave($silentPwdUser, SaveOptions::fromAssoc([SaveOption::SILENT => true]));

        $this->assertSame(['u-deact', 'u-new-welcome'], $hookRevokedIds);
        $this->assertSame(1, $removedRequests, 'SILENT password save must NOT delete welcome PasswordChangeRequest.');

        // 3. Admin non-silent password update revokes tokens AND removes pending recovery requests.
        $adminPwdUser = $this->createMock(User::class);
        $adminPwdUser->method('isNew')->willReturn(false);
        $adminPwdUser->method('getId')->willReturn('u-admin-reset');
        $adminPwdUser->method('isActive')->willReturn(true);
        $adminPwdUser->method('isAttributeChanged')->willReturnCallback(
            static fn (string $a): bool => $a === User::FIELD_PASSWORD
        );
        $hook->afterSave($adminPwdUser, SaveOptions::fromAssoc([]));

        $this->assertSame(['u-deact', 'u-new-welcome', 'u-admin-reset'], $hookRevokedIds);
        $this->assertSame(2, $removedRequests, 'Admin password update must remove pending PasswordChangeRequests.');
    }

    public function testPasswordRecoveryEnforcesInternalAndAdminDisabledPoliciesAtRedemptionTime(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(static fn (string $key): mixed => match ($key) {
            'passwordRecoveryDisabled' => false,
            'passwordRecoveryForInternalUsersDisabled' => true,
            'passwordRecoveryForAdminDisabled' => false,
            'passwordRecoveryRequestLifetime' => '3 hours',
            'passwordChangeRequestNewUserLifetime' => '2 days',
            'passwordChangeRequestExistingUserLifetime' => '2 days',
            default => null,
        });

        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('u-reg');
        $regularUser->method('isActive')->willReturn(true);
        $regularUser->method('isRegular')->willReturn(true);
        $regularUser->method('isAdmin')->willReturn(false);
        $regularUser->method('isPortal')->willReturn(false);
        $regularUser->method('isSuperAdmin')->willReturn(false);
        $regularUser->method('isApi')->willReturn(false);
        $regularUser->method('isSystem')->willReturn(false);

        $pcr = $this->createMock(PasswordChangeRequest::class);
        $pcr->method('getId')->willReturn('pcr-1');
        $pcr->method('getRequestId')->willReturn('req-1');
        $pcr->method('getUserId')->willReturn('u-reg');
        $pcr->method('get')->with('createdAt')->willReturn(gmdate('Y-m-d H:i:s'));

        $pcrSb = $this->createMock(RDBSelectBuilder::class);
        $pcrSb->method('where')->willReturnSelf();
        $pcrSb->method('forUpdate')->willReturnSelf();
        $pcrSb->method('findOne')->willReturn($pcr);
        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')->willReturn($pcrSb);

        $userSb = $this->createMock(RDBSelectBuilder::class);
        $userSb->method('select')->willReturnSelf();
        $userSb->method('where')->willReturnSelf();
        $userSb->method('forUpdate')->willReturnSelf();
        $userSb->method('findOne')->willReturn($regularUser);
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('u-reg')->willReturn($regularUser);
        $userRepo->method('select')->willReturn($userSb);
        $userRepo->method('where')->willReturn($userSb);

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('run')->willReturnCallback(static fn (callable $fn): mixed => $fn());

        $em = $this->createMock(CoreEntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [PasswordChangeRequest::class, $pcrRepo],
            [User::class, $userRepo],
        ]);
        $em->method('getRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
        ]);
        $em->method('getTransactionManager')->willReturn($tm);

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

        $internalBlockedOnGet = false;
        try {
            $recoveryService->getRequest('req-1');
        } catch (Forbidden) {
            $internalBlockedOnGet = true;
        }
        $this->assertTrue(
            $internalBlockedOnGet,
            'QA BUG-29: RecoveryService::getRequest() must reject internal user when passwordRecoveryForInternalUsersDisabled=true.'
        );

        // Also test passwordRecoveryForAdminDisabled=true specifically for Admin user on changePasswordByRecovery().
        $adminConfig = $this->createMock(Config::class);
        $adminConfig->method('get')->willReturnCallback(static fn (string $key): mixed => match ($key) {
            'passwordRecoveryDisabled' => false,
            'passwordRecoveryForInternalUsersDisabled' => false,
            'passwordRecoveryForAdminDisabled' => true,
            'passwordRecoveryRequestLifetime' => '3 hours',
            'passwordChangeRequestNewUserLifetime' => '2 days',
            'passwordChangeRequestExistingUserLifetime' => '2 days',
            default => null,
        });

        $adminUser = $this->createMock(User::class);
        $adminUser->method('getId')->willReturn('u-adm');
        $adminUser->method('isActive')->willReturn(true);
        $adminUser->method('isRegular')->willReturn(false);
        $adminUser->method('isAdmin')->willReturn(true);
        $adminUser->method('isPortal')->willReturn(false);
        $adminUser->method('isSuperAdmin')->willReturn(false);
        $adminUser->method('isApi')->willReturn(false);
        $adminUser->method('isSystem')->willReturn(false);

        $pcrAdm = $this->createMock(PasswordChangeRequest::class);
        $pcrAdm->method('getId')->willReturn('pcr-adm');
        $pcrAdm->method('getRequestId')->willReturn('req-adm');
        $pcrAdm->method('getUserId')->willReturn('u-adm');
        $pcrAdm->method('get')->with('createdAt')->willReturn(gmdate('Y-m-d H:i:s'));

        $pcrAdmSb = $this->createMock(RDBSelectBuilder::class);
        $pcrAdmSb->method('where')->willReturnSelf();
        $pcrAdmSb->method('forUpdate')->willReturnSelf();
        $pcrAdmSb->method('findOne')->willReturn($pcrAdm);
        $pcrAdmRepo = $this->createMock(RDBRepository::class);
        $pcrAdmRepo->method('where')->willReturn($pcrAdmSb);

        $admUserSb = $this->createMock(RDBSelectBuilder::class);
        $admUserSb->method('select')->willReturnSelf();
        $admUserSb->method('where')->willReturnSelf();
        $admUserSb->method('forUpdate')->willReturnSelf();
        $admUserSb->method('findOne')->willReturn($adminUser);
        $admUserRepo = $this->createMock(RDBRepository::class);
        $admUserRepo->method('getById')->with('u-adm')->willReturn($adminUser);
        $admUserRepo->method('select')->willReturn($admUserSb);
        $admUserRepo->method('where')->willReturn($admUserSb);

        $emAdm = $this->createMock(CoreEntityManager::class);
        $emAdm->method('getRDBRepositoryByClass')->willReturnMap([
            [PasswordChangeRequest::class, $pcrAdmRepo],
            [User::class, $admUserRepo],
        ]);
        $emAdm->method('getRepositoryByClass')->willReturnMap([
            [User::class, $admUserRepo],
        ]);
        $emAdm->method('getTransactionManager')->willReturn($tm);

        $admRecovery = new RecoveryService(
            $emAdm,
            $adminConfig,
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

        $checker = $this->createMock(PasswordChecker::class);
        $checker->method('checkStrength')->willReturn(true);
        $fvm = $this->createMock(FieldValidationManager::class);
        $fvm->method('check')->willReturn(true);
        $authMethod = $this->createMock(AuthenticationMethodProvider::class);
        $authMethod->method('get')->willReturn(EspoLogin::NAME);

        $pwService = new PasswordService(
            $this->createMock(User::class),
            $this->createMock(ServiceContainer::class),
            $this->createMock(EmailSender::class),
            $adminConfig,
            $this->createMock(PasswordGenerator::class),
            $this->createMock(PasswordSender::class),
            $this->createMock(PasswordHash::class),
            $emAdm,
            $admRecovery,
            $fvm,
            $checker,
            $authMethod,
            $this->createMock(ApplicationState::class),
            $this->createMock(RevokeAuthenticationTokensService::class),
        );

        $adminBlocked = false;
        try {
            $pwService->changePasswordByRecovery('req-adm', 'NewAdminPass123!');
        } catch (Forbidden) {
            $adminBlocked = true;
        }
        $this->assertTrue(
            $adminBlocked,
            'QA BUG-29: changePasswordByRecovery() must reject admin user when passwordRecoveryForAdminDisabled=true.'
        );
    }

    public function testNoteAccessControlScrubsRelatedNameAndParentNameWhenTargetNameFieldForbidden(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->willReturnCallback(
            static fn (User $u, string $scope, ?string $action = null): bool => in_array($scope, ['Account', 'Case', 'Contact'], true)
        );
        $aclManager->method('checkField')->willReturnCallback(
            static function (User $u, string $scope, string $field): bool {
                if ($scope === 'Case' && $field === 'name') {
                    return false;
                }

                if ($scope === 'Contact' && $field === 'lastName') {
                    return false;
                }

                return true;
            }
        );
        $aclManager->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $scope): array => match ($scope) {
                'Case' => ['name'],
                'Contact' => ['lastName'],
                default => [],
            }
        );
        $aclManager->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $scope): array => match ($scope) {
                'Case' => ['name'],
                'Contact' => ['lastName'],
                default => [],
            }
        );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (mixed $key): mixed => match ($key) {
            ['entityDefs', 'Contact', 'fields', 'name', 'type'] => 'personName',
            default => null,
        });

        $em = $this->createMock(EntityManager::class);
        $nac = new NoteAccessControl($provider, $metadata);
        $nac->setEntityManager($em);

        // Case A: Account stream note referencing Case with Case.name read=no.
        $noteCase = new Note(Note::ENTITY_TYPE, ['attributes' => [
            'id' => ['type' => 'id'],
            'type' => ['type' => 'varchar'],
            'parentType' => ['type' => 'varchar'],
            'parentId' => ['type' => 'id'],
            'parentName' => ['type' => 'varchar'],
            'relatedType' => ['type' => 'varchar'],
            'relatedId' => ['type' => 'id'],
            'relatedName' => ['type' => 'varchar'],
        ]], $em);
        $noteCase->set([
            'id' => 'n-case',
            'type' => Note::TYPE_CREATE_RELATED,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'parentName' => 'Public Account',
            'relatedType' => 'Case',
            'relatedId' => 'case-1',
            'relatedName' => 'TOP-SECRET-CASE-NAME',
        ]);

        $nac->apply($noteCase, $user);

        $this->assertFalse(
            $noteCase->has('relatedName'),
            'QA BUG-59 V3: NoteAccessControl::apply() must scrub relatedName when Case.name is read=no.'
        );
        $this->assertSame(
            'Public Account',
            $noteCase->get('parentName'),
            'Readable Account.name parentName must remain intact.'
        );

        // Case B: Parent is Contact with Contact.lastName read=no (personName composite field).
        $noteContact = new Note(Note::ENTITY_TYPE, ['attributes' => [
            'id' => ['type' => 'id'],
            'type' => ['type' => 'varchar'],
            'parentType' => ['type' => 'varchar'],
            'parentId' => ['type' => 'id'],
            'parentName' => ['type' => 'varchar'],
        ]], $em);
        $noteContact->set([
            'id' => 'n-contact',
            'type' => Note::TYPE_POST,
            'parentType' => 'Contact',
            'parentId' => 'ct-1',
            'parentName' => 'Alice SecretSurname',
        ]);

        $nac->apply($noteContact, $user);

        $this->assertFalse(
            $noteContact->has('parentName'),
            'QA BUG-59 V3: NoteAccessControl::apply() must scrub parentName when personName part (lastName) is read=no.'
        );
    }
}
