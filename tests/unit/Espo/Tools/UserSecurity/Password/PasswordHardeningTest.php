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

namespace tests\unit\Espo\Tools\UserSecurity\Password;

use Espo\Core\Acl;
use Espo\Core\Api\Request;
use Espo\Core\ApplicationState;
use Espo\Core\Authentication\AuthToken\EspoManager;
use Espo\Core\Authentication\Logins\Espo as EspoLogin;
use Espo\Core\Authentication\Util\MethodProvider as AuthenticationMethodProvider;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\EmailAddress;
use Espo\Core\Field\EmailAddressGroup;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\Job\JobScheduler;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Mail\Sender as MailSender;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\PasswordHash;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\AuthToken as AuthTokenEntity;
use Espo\Entities\Email;
use Espo\Entities\PasswordChangeRequest;
use Espo\Entities\Portal;
use Espo\Entities\SystemData;
use Espo\Entities\User;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\OAuthServer\Entities\AccessToken;
use Espo\Tools\OAuthServer\Entities\AuthorizationCode;
use Espo\Tools\OAuthServer\Entities\RefreshToken;
use Espo\Tools\OAuthServer\Record\RevokeService;
use Espo\Tools\OAuthServer\Record\RevokeService\Params as RevokeParams;
use Espo\Tools\UserSecurity\Api\PostPasswordChangeRequest;
use Espo\Tools\UserSecurity\Password\Checker;
use Espo\Tools\UserSecurity\Password\Generator;
use Espo\Tools\UserSecurity\Password\Recovery\UrlValidator;
use Espo\Tools\UserSecurity\Password\RecoveryService;
use Espo\Tools\UserSecurity\Password\Sender;
use Espo\Tools\UserSecurity\Password\Service as PasswordService;
use Espo\Tools\UserSecurity\RevokeAuthenticationTokensService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class PasswordHardeningTest extends TestCase
{
    public function testUrlValidatorFiltersActivePortalsOnlyAndRejectsJavascriptWhenEmpty(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->with('siteUrl')->willReturn('');

        $emptyUrlPortal = $this->createMock(Portal::class);
        $emptyUrlPortal->method('getUrl')->willReturn('');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$emptyUrlPortal], Portal::ENTITY_TYPE));

        $portalRepo = $this->createMock(RDBRepository::class);
        $portalRepo->expects($this->once())
            ->method('where')
            ->with(['isActive' => true])
            ->willReturn($selectBuilder);
        $portalRepo->expects($this->never())->method('find');

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')
            ->with(Portal::class)
            ->willReturn($portalRepo);

        $validator = new UrlValidator($config, $em);

        $this->expectException(Forbidden::class);
        $validator->validate('javascript:alert(1)');
    }

    public function testPostPasswordChangeRequestRejectsNonStringUrlWithBadRequest(): void
    {
        $recoveryService = $this->createMock(RecoveryService::class);
        $recoveryService->expects($this->never())->method('request');

        $action = new PostPasswordChangeRequest($recoveryService);

        foreach ([['https://site.com'], 12345, true, (object) ['a' => 1]] as $badUrl) {
            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn((object) [
                'userName' => 'alice',
                'emailAddress' => 'alice@example.com',
                'url' => $badUrl,
            ]);

            $thrown = false;

            try {
                $action->process($request);
            } catch (BadRequest) {
                $thrown = true;
            }

            $this->assertTrue($thrown, 'Non-string url must throw 400 BadRequest instead of 500 TypeError.');
        }
    }

    public function testRecoveryServiceComputesRemainingDelayInMillisecondsNotMicrosecondsDividedBy1000(): void
    {
        $method = new ReflectionMethod(RecoveryService::class, 'calculateRemainingDelayMs');

        $service = $this->createRecoveryServiceStub();

        // Delay = 3000ms, elapsed = 1.2s (= 1200ms) => remaining MUST be 1800ms (previously bug: 3000 - floor(1.2/1000) = 3000ms!).
        $remaining = $method->invoke($service, 3000, 1000.0, 1001.2);
        $this->assertSame(1800, $remaining);

        // Elapsed >= delay => 0ms (no extra sleep).
        $this->assertSame(0, $method->invoke($service, 3000, 1000.0, 1003.5));
    }

    public function testRecoveryServicePersistsRequestUnderUserLockBeforeSmtpSendAndRollsBackRequestOnSendingError(): void
    {
        $events = [];

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isActive')->willReturn(true);
        $user->method('isAdmin')->willReturn(false);
        $user->method('isRegular')->willReturn(true);
        $user->method('isApi')->willReturn(false);
        $user->method('isSystem')->willReturn(false);
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $requestEntity = $this->createMock(PasswordChangeRequest::class);
        $requestEntity->method('getId')->willReturn('pcr-1');
        $requestEntity->method('getRequestId')->willReturn('req-token-1');
        $requestEntity->method('setUserId')->willReturnSelf();
        $requestEntity->method('setRequestId')->willReturnSelf();
        $requestEntity->method('setUrl')->willReturnSelf();

        $userFindSelect = $this->createMock(RDBSelectBuilder::class);
        $userFindSelect->method('findOne')->willReturn($user);

        $userLockSelect = $this->createMock(RDBSelectBuilder::class);
        $userLockSelect->method('where')->with([Attribute::ID => 'u-1'])->willReturnSelf();
        $userLockSelect->expects($this->once())->method('forUpdate')->willReturnCallback(
            function () use (&$events, $userLockSelect): RDBSelectBuilder {
                $events[] = 'lock_user';

                return $userLockSelect;
            }
        );
        $userLockSelect->method('findOne')->willReturn($user);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->willReturn($userFindSelect);
        $userRepo->method('select')->with([Attribute::ID, Attribute::DELETED, User::ATTR_TYPE, User::FIELD_IS_ACTIVE])->willReturn($userLockSelect);

        $pcrSelect = $this->createMock(RDBSelectBuilder::class);
        $pcrSelect->method('order')->willReturnSelf();
        $pcrSelect->method('forUpdate')->willReturnSelf();
        $pcrSelect->method('findOne')->willReturn(null);
        $pcrSelect->method('find')->willReturn(new EntityCollection([], PasswordChangeRequest::ENTITY_TYPE));

        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')->willReturn($pcrSelect);
        $pcrRepo->method('getNew')->willReturn($requestEntity);

        $emailEntity = $this->createMock(Email::class);
        $emailEntity->method('setSubject')->willReturnSelf();
        $emailEntity->method('setBody')->willReturnSelf();
        $emailEntity->method('addToAddress')->willReturnSelf();

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($emailEntity);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(
            function (callable $fn) use (&$events): mixed {
                $events[] = 'tx_start';
                $res = $fn();
                $events[] = 'tx_end';

                return $res;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [PasswordChangeRequest::class, $pcrRepo],
            [Email::class, $emailRepo],
        ]);
        $em->expects($this->once())
            ->method('saveEntity')
            ->with($requestEntity)
            ->willReturnCallback(function () use (&$events): void {
                $events[] = 'save_request';
            });
        $em->expects($this->once())
            ->method('removeEntity')
            ->with($requestEntity)
            ->willReturnCallback(function () use (&$events): void {
                $events[] = 'remove_request_on_error';
            });

        $mailSender = $this->createMock(MailSender::class);
        $mailSender->method('withoutInlineAttachments')->willReturnSelf();
        $mailSender->expects($this->once())
            ->method('send')
            ->willReturnCallback(function () use (&$events): void {
                $events[] = 'smtp_send';

                throw new SendingError('SMTP refused');
            });

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('hasSystemSmtp')->willReturn(true);
        $emailSender->method('create')->willReturn($mailSender);

        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturn('rendered');
        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->method('create')->willReturn($htmlizer);

        $templateManager = $this->createMock(TemplateFileManager::class);
        $templateManager->method('getTemplate')->willReturn('tpl');

        $authMethodProvider = $this->createMock(AuthenticationMethodProvider::class);
        $authMethodProvider->method('get')->willReturn(EspoLogin::NAME);

        $appConfig = $this->createMock(ApplicationConfig::class);
        $appConfig->method('getSiteUrl')->willReturn('https://my-site.com');

        $service = new RecoveryService(
            $em,
            $this->createMock(Config::class),
            $emailSender,
            $htmlizerFactory,
            $templateManager,
            $this->createMock(Log::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ApplicationState::class),
            $authMethodProvider,
            $this->createMock(UrlValidator::class),
            $appConfig,
        );

        try {
            $service->request('alice@example.com', 'alice', null);
            $this->fail('Expected Error on SMTP failure.');
        } catch (Error) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(
            ['tx_start', 'lock_user', 'save_request', 'tx_end', 'smtp_send', 'remove_request_on_error'],
            $events,
            'Request must be reserved under User FOR UPDATE lock BEFORE slow SMTP send, and removed if SMTP fails.'
        );
    }

    public function testChangePasswordByRecoveryLocksRequestAtomicallyRejectsInactiveUserAndClearsSiblingRequests(): void
    {
        // Case 1: Inactive user with an old recovery link MUST be rejected with Forbidden!
        $inactiveUser = $this->createMock(User::class);
        $inactiveUser->method('getId')->willReturn('u-inactive');
        $inactiveUser->method('isActive')->willReturn(false);
        $inactiveUser->method('isAdmin')->willReturn(false);
        $inactiveUser->method('isSuperAdmin')->willReturn(false);
        $inactiveUser->method('isApi')->willReturn(false);
        $inactiveUser->method('isSystem')->willReturn(false);

        $pcr = $this->createMock(PasswordChangeRequest::class);
        $pcr->method('getId')->willReturn('pcr-1');
        $pcr->method('getUserId')->willReturn('u-inactive');
        $pcr->method('getUrl')->willReturn('https://my-site.com');

        $pcrLockSelect = $this->createMock(RDBSelectBuilder::class);
        $pcrLockSelect->method('where')->willReturnSelf();
        $pcrLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $pcrLockSelect->method('findOne')->willReturn($pcr);

        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')->willReturn($pcrLockSelect);

        $userLockSelect = $this->createMock(RDBSelectBuilder::class);
        $userLockSelect->method('where')->with([Attribute::ID => 'u-inactive'])->willReturnSelf();
        $userLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $userLockSelect->method('findOne')->willReturn($inactiveUser);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('select')->with([Attribute::ID, User::ATTR_TYPE, User::FIELD_IS_ACTIVE])->willReturn($userLockSelect);
        $userRepo->method('getById')->with('u-inactive')->willReturn($inactiveUser);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (callable $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [PasswordChangeRequest::class, $pcrRepo],
            [User::class, $userRepo],
        ]);
        $em->method('getRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
        ]);
        $em->expects($this->never())->method('saveEntity');

        $recovery = $this->createMock(RecoveryService::class);
        $recovery->method('getRequest')->with('req-1')->willReturn($pcr);

        $revokeService = $this->createMock(RevokeAuthenticationTokensService::class);
        $revokeService->expects($this->never())->method('revokeAll');

        $passwordService = $this->createPasswordService($em, $recovery, $revokeService);

        try {
            $passwordService->changePasswordByRecovery('req-1', 'StrongPass123!');
            $this->fail('Expected Forbidden for inactive user redeeming recovery link.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        // Case 2: Concurrent replay where FOR UPDATE lookup finds null -> throws NotFound without saving password!
        $pcrGoneSelect = $this->createMock(RDBSelectBuilder::class);
        $pcrGoneSelect->method('where')->willReturnSelf();
        $pcrGoneSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $pcrGoneSelect->method('findOne')->willReturn(null);

        $pcrGoneRepo = $this->createMock(RDBRepository::class);
        $pcrGoneRepo->method('where')->willReturn($pcrGoneSelect);

        $userLockSelect2 = $this->createMock(RDBSelectBuilder::class);
        $userLockSelect2->method('where')->with([Attribute::ID => 'u-inactive'])->willReturnSelf();
        $userLockSelect2->expects($this->once())->method('forUpdate')->willReturnSelf();
        $userLockSelect2->method('findOne')->willReturn($inactiveUser);

        $userRepo2 = $this->createMock(RDBRepository::class);
        $userRepo2->method('select')->with([Attribute::ID, User::ATTR_TYPE, User::FIELD_IS_ACTIVE])->willReturn($userLockSelect2);

        $txManager2 = $this->createMock(TransactionManager::class);
        $txManager2->expects($this->once())->method('run')->willReturnCallback(fn (callable $fn): mixed => $fn());

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getTransactionManager')->willReturn($txManager2);
        $em2->method('getRDBRepositoryByClass')->willReturnMap([
            [PasswordChangeRequest::class, $pcrGoneRepo],
            [User::class, $userRepo2],
        ]);
        $em2->expects($this->never())->method('saveEntity');

        $passwordService2 = $this->createPasswordService($em2, $recovery, $revokeService);

        try {
            $passwordService2->changePasswordByRecovery('req-1', 'StrongPass123!');
            $this->fail('Expected NotFound when request was already redeemed concurrently.');
        } catch (NotFound) {
            $this->addToAssertionCount(1);
        }

        // Case 3: Active regular user redemption locks User THEN Request, removes ALL pending requests for userId, and revokes all tokens!
        $lockEvents = [];
        $activeUser = $this->createMock(User::class);
        $activeUser->method('getId')->willReturn('u-active');
        $activeUser->method('isActive')->willReturn(true);
        $activeUser->method('isAdmin')->willReturn(false);
        $activeUser->method('isSuperAdmin')->willReturn(false);
        $activeUser->method('isApi')->willReturn(false);
        $activeUser->method('isSystem')->willReturn(false);

        $pcrActive = $this->createMock(PasswordChangeRequest::class);
        $pcrActive->method('getId')->willReturn('pcr-active');
        $pcrActive->method('getUserId')->willReturn('u-active');
        $pcrActive->method('getUrl')->willReturn('https://my-site.com');

        $pcrActiveLockSelect = $this->createMock(RDBSelectBuilder::class);
        $pcrActiveLockSelect->method('where')->willReturnSelf();
        $pcrActiveLockSelect->expects($this->once())->method('forUpdate')->willReturnCallback(
            function () use (&$lockEvents, $pcrActiveLockSelect): RDBSelectBuilder {
                $lockEvents[] = 'lock_pcr';

                return $pcrActiveLockSelect;
            }
        );
        $pcrActiveLockSelect->method('findOne')->willReturn($pcrActive);

        $pcrActiveRepo = $this->createMock(RDBRepository::class);
        $pcrActiveRepo->method('where')->willReturn($pcrActiveLockSelect);

        $userActiveLockSelect = $this->createMock(RDBSelectBuilder::class);
        $userActiveLockSelect->method('where')->with([Attribute::ID => 'u-active'])->willReturnSelf();
        $userActiveLockSelect->expects($this->once())->method('forUpdate')->willReturnCallback(
            function () use (&$lockEvents, $userActiveLockSelect): RDBSelectBuilder {
                $lockEvents[] = 'lock_user';

                return $userActiveLockSelect;
            }
        );
        $userActiveLockSelect->method('findOne')->willReturn($activeUser);

        $userActiveRepo = $this->createMock(RDBRepository::class);
        $userActiveRepo->method('select')->with([Attribute::ID, User::ATTR_TYPE, User::FIELD_IS_ACTIVE])->willReturn($userActiveLockSelect);
        $userActiveRepo->method('getById')->with('u-active')->willReturn($activeUser);

        $txManager3 = $this->createMock(TransactionManager::class);
        $txManager3->expects($this->once())->method('run')->willReturnCallback(fn (callable $fn): mixed => $fn());

        $em3 = $this->createMock(EntityManager::class);
        $em3->method('getTransactionManager')->willReturn($txManager3);
        $em3->method('getRDBRepositoryByClass')->willReturnMap([
            [PasswordChangeRequest::class, $pcrActiveRepo],
            [User::class, $userActiveRepo],
        ]);
        $em3->method('getRepositoryByClass')->willReturnMap([
            [User::class, $userActiveRepo],
        ]);
        $em3->expects($this->once())->method('saveEntity')->with($activeUser);

        $recovery3 = $this->createMock(RecoveryService::class);
        $recovery3->method('getRequest')->with('req-ok')->willReturn($pcrActive);
        $recovery3->expects($this->once())->method('removeRequestsForUser')->with('u-active');

        $revoke3 = $this->createMock(RevokeAuthenticationTokensService::class);
        $revoke3->expects($this->once())->method('revokeAll')->with('u-active');

        $passwordService3 = $this->createPasswordService($em3, $recovery3, $revoke3);
        $this->assertSame('https://my-site.com', $passwordService3->changePasswordByRecovery('req-ok', 'StrongPass123!'));
        $this->assertSame(
            ['lock_user', 'lock_pcr'],
            $lockEvents,
            'Canonical lock order must lock User FOR UPDATE before PasswordChangeRequest FOR UPDATE to prevent AB-BA deadlocks.'
        );
    }

    public function testChangePasswordWithCheckClearsPendingRecoveryRequests(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-self');
        $user->method('isActive')->willReturn(true);
        $user->method('isAdmin')->willReturn(false);
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isApi')->willReturn(false);
        $user->method('isSystem')->willReturn(false);
        $user->method('getPassword')->willReturn('$2y$10$oldhash');

        $userLockSelect = $this->createMock(RDBSelectBuilder::class);
        $userLockSelect->method('where')->with([Attribute::ID => 'u-self'])->willReturnSelf();
        $userLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $userLockSelect->method('findOne')->willReturn($user);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('select')->with([Attribute::ID])->willReturn($userLockSelect);
        $userRepo->method('getById')->with('u-self')->willReturn($user);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (callable $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
        ]);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
        ]);
        $em->expects($this->once())->method('saveEntity')->with($user);

        $recovery = $this->createMock(RecoveryService::class);
        $recovery->expects($this->once())->method('removeRequestsForUser')->with('u-self');

        $revokeService = $this->createMock(RevokeAuthenticationTokensService::class);
        $revokeService->expects($this->once())->method('revokeAll')->with('u-self');

        $passwordHash = $this->createMock(PasswordHash::class);
        $passwordHash->method('verify')->with('OldPass123!', '$2y$10$oldhash')->willReturn(true);
        $passwordHash->method('hash')->willReturn('$2y$10$newhash');

        $passwordService = $this->createPasswordService(
            $em,
            $recovery,
            $revokeService,
            passwordHash: $passwordHash,
        );

        $passwordService->changePasswordWithCheck('u-self', 'NewPass123!', 'OldPass123!');
    }

    public function testCreateAndSendRequestForExistingUserRollsBackRequestOnSendingError(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-existing');
        $user->method('isActive')->willReturn(true);
        $user->method('isRegular')->willReturn(true);
        $user->method('isSystem')->willReturn(false);
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(false);
        $user->method('getEmailAddressGroup')->willReturn(
            EmailAddressGroup::create([EmailAddress::create('existing@example.com')])
        );

        $requestEntity = $this->createMock(PasswordChangeRequest::class);
        $requestEntity->method('getId')->willReturn('pcr-existing');
        $requestEntity->method('getRequestId')->willReturn('req-existing');
        $requestEntity->method('setUserId')->willReturnSelf();
        $requestEntity->method('setRequestId')->willReturnSelf();
        $requestEntity->method('setUrl')->willReturnSelf();

        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('getNew')->willReturn($requestEntity);

        $emailEntity = $this->createMock(Email::class);
        $emailEntity->method('setSubject')->willReturnSelf();
        $emailEntity->method('setBody')->willReturnSelf();
        $emailEntity->method('addToAddress')->willReturnSelf();

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($emailEntity);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [PasswordChangeRequest::class, $pcrRepo],
            [Email::class, $emailRepo],
        ]);
        $em->expects($this->once())->method('saveEntity')->with($requestEntity);
        $em->expects($this->once())->method('removeEntity')->with($requestEntity);

        $mailSender = $this->createMock(MailSender::class);
        $mailSender->method('withoutInlineAttachments')->willReturnSelf();
        $mailSender->expects($this->once())->method('send')->willThrowException(new SendingError('SMTP down'));

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('hasSystemSmtp')->willReturn(true);
        $emailSender->method('create')->willReturn($mailSender);

        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturn('rendered');
        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->method('create')->willReturn($htmlizer);

        $templateManager = $this->createMock(TemplateFileManager::class);
        $templateManager->method('getTemplate')->willReturn('tpl');

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->expects($this->never())->method('create');

        $appConfig = $this->createMock(ApplicationConfig::class);
        $appConfig->method('getSiteUrl')->willReturn('https://my-site.com');

        $service = new RecoveryService(
            $em,
            $this->createMock(Config::class),
            $emailSender,
            $htmlizerFactory,
            $templateManager,
            $this->createMock(Log::class),
            $jobSchedulerFactory,
            $this->createMock(ApplicationState::class),
            $this->createMock(AuthenticationMethodProvider::class),
            $this->createMock(UrlValidator::class),
            $appConfig,
        );

        try {
            $service->createAndSendRequestForExistingUser($user);
            $this->fail('Expected Error on SMTP failure.');
        } catch (Error) {
            $this->addToAssertionCount(1);
        }
    }

    public function testInternalSmtpIntervalReservesUnderForUpdateAndRestoresOnSendFailure(): void
    {
        $events = [];
        $storedDate = '2020-01-01 00:00:00';

        $systemData = $this->createMock(SystemData::class);
        $systemData->method('get')->with('lastPasswordRecoveryDate')->willReturnCallback(
            function () use (&$storedDate): ?string {
                return $storedDate;
            }
        );
        $systemData->method('set')->willReturnCallback(
            function (string $attr, mixed $val) use (&$storedDate, &$events, $systemData): SystemData {
                if ($attr === 'lastPasswordRecoveryDate') {
                    $storedDate = is_string($val) ? $val : null;
                    $events[] = $storedDate === '2020-01-01 00:00:00' ? 'restore_date' : 'reserve_date';
                }

                return $systemData;
            }
        );

        $sysDataSelect = $this->createMock(RDBSelectBuilder::class);
        $sysDataSelect->method('where')->with([Attribute::ID => SystemData::ONLY_ID])->willReturnSelf();
        $sysDataSelect->expects($this->exactly(2))->method('forUpdate')->willReturnCallback(
            function () use (&$events, $sysDataSelect): RDBSelectBuilder {
                $events[] = 'lock_system_data';

                return $sysDataSelect;
            }
        );
        $sysDataSelect->method('findOne')->willReturn($systemData);

        $sysDataRepo = $this->createMock(RDBRepository::class);
        $sysDataRepo->method('where')->willReturn($sysDataSelect);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-internal');
        $user->method('isActive')->willReturn(true);
        $user->method('isRegular')->willReturn(true);
        $user->method('isSystem')->willReturn(false);
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(false);
        $user->method('getEmailAddressGroup')->willReturn(
            EmailAddressGroup::create([EmailAddress::create('int@example.com')])
        );

        $requestEntity = $this->createMock(PasswordChangeRequest::class);
        $requestEntity->method('getId')->willReturn('pcr-int');
        $requestEntity->method('getRequestId')->willReturn('req-int');
        $requestEntity->method('setUserId')->willReturnSelf();
        $requestEntity->method('setRequestId')->willReturnSelf();
        $requestEntity->method('setUrl')->willReturnSelf();

        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('getNew')->willReturn($requestEntity);

        $emailEntity = $this->createMock(Email::class);
        $emailEntity->method('setSubject')->willReturnSelf();
        $emailEntity->method('setBody')->willReturnSelf();
        $emailEntity->method('addToAddress')->willReturnSelf();

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($emailEntity);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->exactly(2))->method('run')->willReturnCallback(fn (callable $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [SystemData::class, $sysDataRepo],
            [PasswordChangeRequest::class, $pcrRepo],
            [Email::class, $emailRepo],
        ]);
        $em->method('saveEntity');
        $em->expects($this->once())->method('removeEntity')->with($requestEntity);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(fn (string $key): mixed => match ($key) {
            'internalSmtpServer' => 'smtp.internal.test',
            'internalSmtpPort' => 587,
            'internalSmtpAuth' => false,
            default => null,
        });

        $mailSender = $this->createMock(MailSender::class);
        $mailSender->method('withoutInlineAttachments')->willReturnSelf();
        $mailSender->method('withSmtpParams')->willReturnSelf();
        $mailSender->expects($this->once())->method('send')->willReturnCallback(function () use (&$events): void {
            $events[] = 'smtp_send';

            throw new SendingError('Internal relay failed');
        });

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('hasSystemSmtp')->willReturn(false);
        $emailSender->method('create')->willReturn($mailSender);

        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturn('rendered');
        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->method('create')->willReturn($htmlizer);

        $templateManager = $this->createMock(TemplateFileManager::class);
        $templateManager->method('getTemplate')->willReturn('tpl');

        $appConfig = $this->createMock(ApplicationConfig::class);
        $appConfig->method('getSiteUrl')->willReturn('https://my-site.com');

        $service = new RecoveryService(
            $em,
            $config,
            $emailSender,
            $htmlizerFactory,
            $templateManager,
            $this->createMock(Log::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(AuthenticationMethodProvider::class),
            $this->createMock(UrlValidator::class),
            $appConfig,
        );

        try {
            $service->createAndSendRequestForExistingUser($user);
            $this->fail('Expected Error on internal SMTP send failure.');
        } catch (Error) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(
            ['lock_system_data', 'reserve_date', 'smtp_send', 'lock_system_data', 'restore_date'],
            $events,
            'Internal SMTP interval must reserve timestamp under FOR UPDATE before send and restore it on send failure.'
        );
        $this->assertSame('2020-01-01 00:00:00', $storedDate);
    }

    public function testGenerateAndSendNewPasswordRejectsInactiveUserRevokesAllTokensAndClearsPendingRequests(): void
    {
        $admin = $this->createMock(User::class);
        $admin->method('isEffectiveAdmin')->willReturn(true);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(true);

        // Case 1: Inactive target user -> Forbidden before sending email!
        $inactiveUser = $this->createMock(User::class);
        $inactiveUser->method('getId')->willReturn('u-off');
        $inactiveUser->method('isActive')->willReturn(false);
        $inactiveUser->method('isApi')->willReturn(false);
        $inactiveUser->method('isSuperAdmin')->willReturn(false);
        $inactiveUser->method('isSystem')->willReturn(false);
        $inactiveUser->method('getEmailAddress')->willReturn('off@example.com');

        $userRecordService = $this->createMock(RecordService::class);
        $userRecordService->method('getEntity')->with('u-off')->willReturn($inactiveUser);

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('getByClass')->with(User::class)->willReturn($userRecordService);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('sendPassword');

        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('saveEntity');

        $passwordService = $this->createPasswordService(
            $em,
            $this->createMock(RecoveryService::class),
            $this->createMock(RevokeAuthenticationTokensService::class),
            currentUser: $admin,
            acl: $acl,
            serviceContainer: $serviceContainer,
            sender: $sender,
        );

        try {
            $passwordService->generateAndSendNewPasswordForUser('u-off');
            $this->fail('Expected Forbidden for inactive user in generateAndSendNewPasswordForUser.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        // Case 2: Active target user -> saves password, clears pending recovery requests, AND revokes all auth/OAuth tokens!
        $activeUser = $this->createMock(User::class);
        $activeUser->method('getId')->willReturn('u-on');
        $activeUser->method('isActive')->willReturn(true);
        $activeUser->method('isApi')->willReturn(false);
        $activeUser->method('isSuperAdmin')->willReturn(false);
        $activeUser->method('isSystem')->willReturn(false);
        $activeUser->method('getEmailAddress')->willReturn('on@example.com');

        $userRecordService2 = $this->createMock(RecordService::class);
        $userRecordService2->method('getEntity')->with('u-on')->willReturn($activeUser);

        $serviceContainer2 = $this->createMock(ServiceContainer::class);
        $serviceContainer2->method('getByClass')->with(User::class)->willReturn($userRecordService2);

        $sender2 = $this->createMock(Sender::class);
        $sender2->expects($this->once())->method('sendPassword');

        $userLockSelect2 = $this->createMock(RDBSelectBuilder::class);
        $userLockSelect2->method('where')->with([Attribute::ID => 'u-on'])->willReturnSelf();
        $userLockSelect2->expects($this->once())->method('forUpdate')->willReturnSelf();
        $userLockSelect2->method('findOne')->willReturn($activeUser);

        $userRepo2 = $this->createMock(RDBRepository::class);
        $userRepo2->method('select')->with([Attribute::ID, Attribute::DELETED, User::ATTR_TYPE, User::FIELD_IS_ACTIVE])->willReturn($userLockSelect2);

        $txManager2 = $this->createMock(TransactionManager::class);
        $txManager2->expects($this->once())->method('run')->willReturnCallback(fn (callable $fn): mixed => $fn());

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getTransactionManager')->willReturn($txManager2);
        $em2->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo2);
        $em2->expects($this->once())->method('saveEntity')->with($activeUser);

        $recovery2 = $this->createMock(RecoveryService::class);
        $recovery2->expects($this->once())->method('removeRequestsForUser')->with('u-on');

        $revoke2 = $this->createMock(RevokeAuthenticationTokensService::class);
        $revoke2->expects($this->once())->method('revokeAll')->with('u-on');

        $passwordService2 = $this->createPasswordService(
            $em2,
            $recovery2,
            $revoke2,
            currentUser: $admin,
            acl: $acl,
            serviceContainer: $serviceContainer2,
            sender: $sender2,
        );

        $passwordService2->generateAndSendNewPasswordForUser('u-on');
    }

    public function testAuthTokenEspoManagerInactivateAllForUserAvoidsSthAndUsesKeysetBatching(): void
    {
        $t1 = $this->createMock(AuthTokenEntity::class);
        $t1->method('getId')->willReturn('at-1');
        $t2 = $this->createMock(AuthTokenEntity::class);
        $t2->method('getId')->willReturn('at-2');

        $batchCalls = 0;
        $capturedWheres = [];
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->never())->method('sth');
        $selectBuilder->method('where')->willReturnCallback(function (array $w) use (&$capturedWheres, $selectBuilder): RDBSelectBuilder {
            $capturedWheres[] = $w;

            return $selectBuilder;
        });
        $selectBuilder->method('order')->willReturnSelf();
        $selectBuilder->method('limit')->willReturnSelf();
        $selectBuilder->method('find')->willReturnCallback(function () use (&$batchCalls, $t1, $t2): EntityCollection {
            $batchCalls++;

            return $batchCalls === 1
                ? new EntityCollection([$t1, $t2], AuthTokenEntity::ENTITY_TYPE)
                : new EntityCollection([], AuthTokenEntity::ENTITY_TYPE);
        });

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('select')->with([Attribute::ID])->willReturn($selectBuilder);
        $repo->expects($this->exactly(2))->method('save');

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(AuthTokenEntity::class)->willReturn($repo);

        $manager = new EspoManager($em);
        $manager->inactivateAllForUser('u-1');

        $this->assertSame(1, $batchCalls, 'Batch smaller than page size must terminate in 1 query without extra round-trip.');
        $this->assertSame(
            [[AuthTokenEntity::ATTR_USER_ID => 'u-1', AuthTokenEntity::FIELD_IS_ACTIVE => true]],
            $capturedWheres
        );
    }

    public function testOAuthRevokeServiceRetainsAdminOnlyJoinAndAvoidsSthDuringSaves(): void
    {
        $authCode = $this->createMock(AuthorizationCode::class);
        $authCode->method('getId')->willReturn('ac-1');
        $authCode->expects($this->once())->method('setRevoked');

        $refreshToken = $this->createMock(RefreshToken::class);
        $refreshToken->method('getId')->willReturn('rt-1');
        $refreshToken->expects($this->once())->method('setRevoked');

        $accessToken = $this->createMock(AccessToken::class);
        $accessToken->method('getId')->willReturn('at-1');
        $accessToken->expects($this->once())->method('setRevoked');

        $makeRepo = function (string $entityType, object $token, string $expectedJoin): RDBRepository {
            $call = 0;
            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->expects($this->never())->method('sth');
            $builder->expects($this->atLeastOnce())->method('join')->with($expectedJoin)->willReturnSelf();
            $builder->method('where')->willReturnSelf();
            $builder->method('order')->willReturnSelf();
            $builder->method('limit')->willReturnSelf();
            $builder->expects($this->atLeastOnce())->method('forUpdate')->willReturnSelf();
            $builder->expects($this->atLeastOnce())->method('find')->willReturnCallback(
                static function () use (&$call, $token, $entityType): EntityCollection {
                    $call++;

                    return $call === 1
                        ? new EntityCollection([$token], $entityType)
                        : new EntityCollection([], $entityType);
                }
            );

            $repo = $this->createMock(RDBRepository::class);
            // Calling $repo->join() and discarding the returned builder was the original bug!
            $repo->expects($this->never())->method('join');
            $repo->method('select')->willReturn($builder);
            $repo->method('where')->willReturn($builder);

            return $repo;
        };

        $authCodeRepo = $makeRepo(AuthorizationCode::ENTITY_TYPE, $authCode, AuthorizationCode::FIELD_USER);
        $refreshRepo = $makeRepo(RefreshToken::ENTITY_TYPE, $refreshToken, RefreshToken::FIELD_USER);
        $accessRepo = $makeRepo(AccessToken::ENTITY_TYPE, $accessToken, AccessToken::FIELD_USER);

        $adminUserBuilder = $this->createMock(RDBSelectBuilder::class);
        $adminUserBuilder->method('where')->willReturnSelf();
        $adminUserBuilder->method('order')->with(Attribute::ID)->willReturnSelf();
        $adminUserBuilder->expects($this->once())->method('forUpdate')->willReturnSelf();
        $adminUserBuilder->expects($this->once())->method('find')->willReturn(new EntityCollection([], User::ENTITY_TYPE));
        $adminUserRepo = $this->createMock(RDBRepository::class);
        $adminUserRepo->method('select')->with([Attribute::ID])->willReturn($adminUserBuilder);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (callable $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $adminUserRepo],
            [AuthorizationCode::class, $authCodeRepo],
            [RefreshToken::class, $refreshRepo],
            [AccessToken::class, $accessRepo],
        ]);
        $em->expects($this->exactly(3))->method('saveEntity');

        $service = new RevokeService($em);
        $service->revoke(new RevokeParams(adminOnly: true));
    }

    private function createRecoveryServiceStub(): RecoveryService
    {
        return new RecoveryService(
            $this->createMock(EntityManager::class),
            $this->createMock(Config::class),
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
    }

    private function createPasswordService(
        EntityManager $em,
        RecoveryService $recovery,
        RevokeAuthenticationTokensService $revokeService,
        ?User $currentUser = null,
        ?Acl $acl = null,
        ?ServiceContainer $serviceContainer = null,
        ?Sender $sender = null,
        ?PasswordHash $passwordHash = null,
    ): PasswordService {
        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('hasSystemSmtp')->willReturn(true);

        $generator = $this->createMock(Generator::class);
        $generator->method('generate')->willReturn('GeneratedPass123!');

        if ($passwordHash === null) {
            $passwordHash = $this->createMock(PasswordHash::class);
            $passwordHash->method('hash')->willReturn('$2y$10$hashed');
        }

        $validation = $this->createMock(FieldValidationManager::class);
        $validation->method('check')->willReturn(true);

        $checker = $this->createMock(Checker::class);
        $checker->method('checkStrength')->willReturn(true);

        $authMethodProvider = $this->createMock(AuthenticationMethodProvider::class);
        $authMethodProvider->method('get')->willReturn(EspoLogin::NAME);

        return new PasswordService(
            $currentUser ?? $this->createMock(User::class),
            $serviceContainer ?? $this->createMock(ServiceContainer::class),
            $emailSender,
            $this->createMock(Config::class),
            $generator,
            $sender ?? $this->createMock(Sender::class),
            $passwordHash,
            $em,
            $recovery,
            $validation,
            $checker,
            $authMethodProvider,
            $this->createMock(ApplicationState::class),
            $revokeService,
            $acl,
        );
    }
}
