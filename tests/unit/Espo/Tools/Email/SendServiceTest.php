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

namespace tests\unit\Espo\Tools\Email;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\Link;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\Mail\Account\GroupAccount\AccountFactory as GroupAccountFactory;
use Espo\Core\Mail\Account\GroupAccount\Service as GroupAccountService;
use Espo\Core\Mail\Account\PersonalAccount\AccountFactory as PersonalAccountFactory;
use Espo\Core\Mail\Account\PersonalAccount\Service as PersonalAccountService;
use Espo\Core\Mail\Account\SendingAccountProvider;
use Espo\Core\Mail\ConfigDataProvider;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Sender;
use Espo\Core\Mail\Smtp\HandlerProcessor;
use Espo\Core\Mail\SmtpParams;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\Entities\Email;
use Espo\Entities\EmailAccount;
use Espo\Entities\InboundEmail;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Email\SendService;
use Espo\Tools\Email\TestSendData;
use Espo\Tools\Stream\Service as StreamService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SendServiceTest extends TestCase
{
    private User&MockObject $user;
    private EntityManager&MockObject $entityManager;
    private EmailSender&MockObject $emailSender;
    private Acl&MockObject $acl;
    private HandlerProcessor&MockObject $handlerProcessor;
    private GroupAccountFactory&MockObject $groupAccountFactory;
    private SendService $service;

    protected function setUp(): void
    {
        $this->user = $this->createMock(User::class);
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->emailSender = $this->createMock(EmailSender::class);
        $this->acl = $this->createMock(Acl::class);
        $this->handlerProcessor = $this->createMock(HandlerProcessor::class);
        $this->groupAccountFactory = $this->createMock(GroupAccountFactory::class);

        $email = $this->createMock(Email::class);
        $email->method('setSubject')->willReturnSelf();
        $email->method('setBody')->willReturnSelf();
        $email->method('setIsHtml')->willReturnSelf();
        $email->method('addToAddress')->willReturnSelf();

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($email);

        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [Email::class, $emailRepo],
        ]);

        $this->service = new SendService(
            $this->user,
            $this->entityManager,
            $this->createMock(FieldValidationManager::class),
            $this->emailSender,
            $this->createMock(StreamService::class),
            $this->createMock(Config::class),
            $this->createMock(Log::class),
            $this->acl,
            $this->createMock(SendingAccountProvider::class),
            $this->createMock(PersonalAccountService::class),
            $this->createMock(GroupAccountService::class),
            $this->handlerProcessor,
            $this->createMock(PersonalAccountFactory::class),
            $this->groupAccountFactory,
            $this->createMock(ConfigDataProvider::class),
            $this->createMock(GroupFolderApplier::class),
        );
    }

    public function testSendTestEmailBlocksNonAdminInboundEmailHandlerEvenWhenPasswordProvided(): void
    {
        $this->user->method('getId')->willReturn('user-regular');
        $this->user->method('isEffectiveAdmin')->willReturn(false);

        $inboundEmail = $this->createMock(InboundEmail::class);
        $inboundEmail->method('getSmtpHandlerClassName')->willReturn('TestOAuthSmtpHandler');

        $this->entityManager->method('getEntityById')
            ->with(InboundEmail::ENTITY_TYPE, 'inb-victim')
            ->willReturn($inboundEmail);

        $this->handlerProcessor->expects($this->never())->method('handle');
        $this->emailSender->expects($this->never())->method('withSmtpParams');

        $params = SmtpParams::create('attacker.example.org', 587)
            ->withAuth(true)
            ->withPassword('dummy-bypass');

        $this->expectException(Forbidden::class);

        $this->service->sendTestEmail(
            $params,
            new TestSendData('to@example.org', 'inboundEmail', 'inb-victim', null)
        );
    }

    public function testSendTestEmailBlocksNonAdminOtherUsersEmailAccountEvenWhenPasswordProvided(): void
    {
        $this->user->method('getId')->willReturn('user-attacker');
        $this->user->method('isEffectiveAdmin')->willReturn(false);
        $this->acl->method('checkScope')->willReturnCallback(
            fn (string $scope): bool => in_array($scope, ['EmailAccountScope', EmailAccount::ENTITY_TYPE], true)
        );

        $victimAccount = $this->createMock(EmailAccount::class);
        $victimAccount->method('getAssignedUser')->willReturn(Link::create('user-victim'));
        $victimAccount->method('getSmtpHandlerClassName')->willReturn('TestOAuthSmtpHandler');

        $this->entityManager->method('getEntityById')
            ->with(EmailAccount::ENTITY_TYPE, 'ea-victim')
            ->willReturn($victimAccount);

        $this->handlerProcessor->expects($this->never())->method('handle');
        $this->emailSender->expects($this->never())->method('withSmtpParams');

        $params = SmtpParams::create('attacker.example.org', 587)
            ->withAuth(true)
            ->withPassword('dummy-bypass');

        $this->expectException(Forbidden::class);

        $this->service->sendTestEmail(
            $params,
            new TestSendData('to@example.org', 'emailAccount', 'ea-victim', null)
        );
    }

    public function testSendTestEmailBlocksNonAdminSystemSmtpEvenWhenPasswordProvided(): void
    {
        $this->user->method('getId')->willReturn('user-regular');
        $this->user->method('isEffectiveAdmin')->willReturn(false);

        $this->emailSender->expects($this->never())->method('withSmtpParams');

        $params = SmtpParams::create('smtp.example.org', 587)
            ->withAuth(true)
            ->withPassword('dummy-password');

        $this->expectException(Forbidden::class);

        $this->service->sendTestEmail(
            $params,
            new TestSendData('to@example.org', null, null, null)
        );
    }

    public function testSendTestEmailThrowsNotFoundForAdminMissingInboundEmailAndBadRequestForUnknownType(): void
    {
        $this->user->method('getId')->willReturn('admin-1');
        $this->user->method('isEffectiveAdmin')->willReturn(true);

        $this->entityManager->method('getEntityById')
            ->with(InboundEmail::ENTITY_TYPE, 'inb-missing')
            ->willReturn(null);
        $this->groupAccountFactory->expects($this->never())->method('create');

        try {
            $this->service->sendTestEmail(
                SmtpParams::create('smtp.example.org', 587)->withAuth(true),
                new TestSendData('to@example.org', 'inboundEmail', 'inb-missing', null)
            );
            $this->fail('Expected NotFound for missing InboundEmail.');
        } catch (NotFound) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(BadRequest::class);

        $this->service->sendTestEmail(
            SmtpParams::create('smtp.example.org', 587)->withAuth(true)->withPassword('secret'),
            new TestSendData('to@example.org', 'unknownType', null, null)
        );
    }

    public function testSendTestEmailAllowsOwnerTestingOwnEmailAccount(): void
    {
        $this->user->method('getId')->willReturn('user-owner');
        $this->user->method('isEffectiveAdmin')->willReturn(false);
        $this->acl->method('checkScope')->willReturnCallback(
            fn (string $scope): bool => in_array($scope, ['EmailAccountScope', EmailAccount::ENTITY_TYPE], true)
        );

        $ownAccount = $this->createMock(EmailAccount::class);
        $ownAccount->method('getAssignedUser')->willReturn(Link::create('user-owner'));
        $ownAccount->method('getSmtpHandlerClassName')->willReturn(null);

        $this->entityManager->expects($this->once())
            ->method('getEntityById')
            ->with(EmailAccount::ENTITY_TYPE, 'ea-own')
            ->willReturn($ownAccount);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->once())->method('send');

        $this->emailSender->expects($this->once())
            ->method('withSmtpParams')
            ->willReturn($sender);

        $params = SmtpParams::create('smtp.example.org', 587)
            ->withAuth(false);

        $this->service->sendTestEmail(
            $params,
            new TestSendData('to@example.org', 'emailAccount', 'ea-own', null)
        );
    }

    public function testSendTestEmailBlocksRegularUserWithoutEmailAccountScopeEvenIfEmailAccountMandatoryTrue(): void
    {
        $this->user->method('getId')->willReturn('user-no-ea-scope');
        $this->user->method('isEffectiveAdmin')->willReturn(false);

        // Mandatory EmailAccount scope is true, but Role-gated EmailAccountScope is false.
        $this->acl->method('checkScope')->willReturnCallback(
            fn (string $scope): bool => $scope === EmailAccount::ENTITY_TYPE
        );

        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->handlerProcessor->expects($this->never())->method('handle');
        $this->emailSender->expects($this->never())->method('withSmtpParams');

        $this->expectException(Forbidden::class);

        $this->service->sendTestEmail(
            SmtpParams::create('attacker.example.org', 587)->withAuth(true)->withPassword('x'),
            new TestSendData('to@example.org', 'emailAccount', 'ea-own', null)
        );
    }

    public function testSendTestEmailMissingEmailAccountReturnsForbiddenForNonAdminAndNotFoundForAdmin(): void
    {
        $this->acl->method('checkScope')->willReturn(true);
        $this->entityManager->method('getEntityById')
            ->with(EmailAccount::ENTITY_TYPE, 'ea-missing')
            ->willReturn(null);
        $this->emailSender->expects($this->never())->method('withSmtpParams');

        // Non-admin receives Forbidden (uniform with other-user EmailAccount, no ID existence oracle).
        $this->user->method('getId')->willReturn('user-regular');
        $this->user->method('isEffectiveAdmin')->willReturn(false);

        try {
            $this->service->sendTestEmail(
                SmtpParams::create('smtp.example.org', 587)->withAuth(true)->withPassword('x'),
                new TestSendData('to@example.org', 'emailAccount', 'ea-missing', null)
            );
            $this->fail('Expected Forbidden for non-admin missing EmailAccount.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        // Admin receives NotFound.
        $admin = $this->createMock(User::class);
        $admin->method('getId')->willReturn('admin-1');
        $admin->method('isEffectiveAdmin')->willReturn(true);

        $adminService = new SendService(
            $admin,
            $this->entityManager,
            $this->createMock(FieldValidationManager::class),
            $this->emailSender,
            $this->createMock(StreamService::class),
            $this->createMock(Config::class),
            $this->createMock(Log::class),
            $this->acl,
            $this->createMock(SendingAccountProvider::class),
            $this->createMock(PersonalAccountService::class),
            $this->createMock(GroupAccountService::class),
            $this->handlerProcessor,
            $this->createMock(PersonalAccountFactory::class),
            $this->groupAccountFactory,
            $this->createMock(ConfigDataProvider::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $this->expectException(NotFound::class);

        $adminService->sendTestEmail(
            SmtpParams::create('smtp.example.org', 587)->withAuth(true)->withPassword('x'),
            new TestSendData('to@example.org', 'emailAccount', 'ea-missing', null)
        );
    }
}
