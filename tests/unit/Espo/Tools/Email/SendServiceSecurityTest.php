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

use Espo\Classes\RecordHooks\Email\CheckFromAddress;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\DateTime;
use Espo\Core\Field\EmailAddress as EmailAddressValue;
use Espo\Core\Field\EmailAddressGroup;
use Espo\Core\Field\Link;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\Mail\Account\Account;
use Espo\Core\Mail\Account\GroupAccount\AccountFactory as GroupAccountFactory;
use Espo\Core\Mail\Account\GroupAccount\Service as GroupAccountService;
use Espo\Core\Mail\Account\PersonalAccount\AccountFactory as PersonalAccountFactory;
use Espo\Core\Mail\Account\PersonalAccount\Service as PersonalAccountService;
use Espo\Core\Mail\Account\SendingAccountProvider;
use Espo\Core\Mail\Account\Util\AddressUtil;
use Espo\Core\Mail\ConfigDataProvider;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Sender;
use Espo\Core\Mail\Smtp\HandlerProcessor;
use Espo\Core\Mail\SmtpParams;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Security\HostCheck;
use Espo\Entities\Email;
use Espo\Entities\EmailAccount;
use Espo\Entities\EmailAddress;
use Espo\Entities\Import;
use Espo\Entities\InboundEmail;
use Espo\Entities\User;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Email\Api\PostSendTest;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Email\SendService;
use Espo\Tools\Email\TestSendData;
use Espo\Tools\Stream\Service as StreamService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SendServiceSecurityTest extends TestCase
{
    private EntityManager&MockObject $entityManager;
    private FieldValidationManager&MockObject $fieldValidationManager;
    private EmailSender&MockObject $emailSender;
    private StreamService&MockObject $streamService;
    private Config&MockObject $config;
    private Log&MockObject $log;
    private Acl&MockObject $acl;
    private SendingAccountProvider&MockObject $accountProvider;
    private PersonalAccountService&MockObject $personalAccountService;
    private GroupAccountService&MockObject $groupAccountService;
    private HandlerProcessor&MockObject $handlerProcessor;
    private PersonalAccountFactory&MockObject $personalAccountFactory;
    private GroupAccountFactory&MockObject $groupAccountFactory;
    private ConfigDataProvider&MockObject $configDataProvider;
    private GroupFolderApplier&MockObject $groupFolderApplier;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->fieldValidationManager = $this->createMock(FieldValidationManager::class);
        $this->emailSender = $this->createMock(EmailSender::class);
        $this->streamService = $this->createMock(StreamService::class);
        $this->config = $this->createMock(Config::class);
        $this->log = $this->createMock(Log::class);
        $this->acl = $this->createMock(Acl::class);
        $this->accountProvider = $this->createMock(SendingAccountProvider::class);
        $this->personalAccountService = $this->createMock(PersonalAccountService::class);
        $this->groupAccountService = $this->createMock(GroupAccountService::class);
        $this->handlerProcessor = $this->createMock(HandlerProcessor::class);
        $this->personalAccountFactory = $this->createMock(PersonalAccountFactory::class);
        $this->groupAccountFactory = $this->createMock(GroupAccountFactory::class);
        $this->configDataProvider = $this->createMock(ConfigDataProvider::class);
        $this->groupFolderApplier = $this->createMock(GroupFolderApplier::class);
    }

    private function createService(User $user): SendService
    {
        return new SendService(
            $user,
            $this->entityManager,
            $this->fieldValidationManager,
            $this->emailSender,
            $this->streamService,
            $this->config,
            $this->log,
            $this->acl,
            $this->accountProvider,
            $this->personalAccountService,
            $this->groupAccountService,
            $this->handlerProcessor,
            $this->personalAccountFactory,
            $this->groupAccountFactory,
            $this->configDataProvider,
            $this->groupFolderApplier,
        );
    }

    /**
     * @param string[] $emailAddresses
     * @return User&MockObject
     */
    private function createMockUser(
        string $id,
        bool $isAdmin = false,
        bool $isPortal = false,
        array $emailAddresses = [],
    ): User&MockObject {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('isEffectiveAdmin')->willReturn($isAdmin);
        $user->method('isAdmin')->willReturn($isAdmin);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('getName')->willReturn('User ' . $id);

        $addressValues = array_map(
            static fn (string $addr): EmailAddressValue => EmailAddressValue::create($addr),
            $emailAddresses
        );
        $user->method('getEmailAddressGroup')->willReturn(new EmailAddressGroup($addressValues));

        return $user;
    }

    public function testSendTestEmailBlocksNonOwnerEmailAccountWithNonNullPassword(): void
    {
        $attacker = $this->createMockUser('attacker-id', isAdmin: false, isPortal: false);

        $this->acl->method('checkScope')
            ->with(EmailAccount::ENTITY_TYPE)
            ->willReturn(true);

        $victimAccount = $this->createMock(EmailAccount::class);
        $victimAccount->method('getAssignedUser')->willReturn(Link::create('victim-id'));
        $victimAccount->method('getSmtpHandlerClassName')
            ->willReturn('Espo\\Core\\Mail\\Smtp\\Handler');

        $this->entityManager->method('getEntityById')
            ->with(EmailAccount::ENTITY_TYPE, 'victim-account-id')
            ->willReturn($victimAccount);

        $this->handlerProcessor->expects($this->never())->method('handle');
        $this->emailSender->expects($this->never())->method('withSmtpParams');

        $params = SmtpParams::create('attacker.example.com', 587)
            ->withAuth(true)
            ->withUsername('victim@example.com')
            ->withPassword('x');

        $data = new TestSendData('attacker@example.com', 'emailAccount', 'victim-account-id', null);

        $this->expectException(Forbidden::class);

        $this->createService($attacker)->sendTestEmail($params, $data);
    }

    public function testSendTestEmailBlocksOwnerEmailAccountWhenEntityEditDenied(): void
    {
        $owner = $this->createMockUser('owner-id', isAdmin: false, isPortal: false);

        $ownAccount = $this->createMock(EmailAccount::class);
        $ownAccount->method('getAssignedUser')->willReturn(Link::create('owner-id'));

        $this->acl->method('checkScope')->with(EmailAccount::ENTITY_TYPE)->willReturn(true);
        $this->acl->expects($this->once())->method('checkEntityEdit')->with($ownAccount)->willReturn(false);

        $this->entityManager->method('getEntityById')
            ->with(EmailAccount::ENTITY_TYPE, 'own-account-id')
            ->willReturn($ownAccount);

        $this->handlerProcessor->expects($this->never())->method('handle');
        $this->emailSender->expects($this->never())->method('withSmtpParams');

        $params = SmtpParams::create('smtp.example.com', 587)
            ->withAuth(true)
            ->withPassword('x');

        $data = new TestSendData('owner@example.com', 'emailAccount', 'own-account-id', null);

        $this->expectException(Forbidden::class);

        $this->createService($owner)->sendTestEmail($params, $data);
    }

    public function testSendTestEmailBlocksNonExistentEmailAccountWithForbiddenForNonAdmin(): void
    {
        $attacker = $this->createMockUser('attacker-id', isAdmin: false, isPortal: false);

        $this->acl->method('checkScope')
            ->with(EmailAccount::ENTITY_TYPE)
            ->willReturn(true);

        $this->entityManager->method('getEntityById')
            ->with(EmailAccount::ENTITY_TYPE, 'missing-account-id')
            ->willReturn(null);

        $this->handlerProcessor->expects($this->never())->method('handle');
        $this->emailSender->expects($this->never())->method('withSmtpParams');

        $params = SmtpParams::create('attacker.example.com', 587)
            ->withAuth(true)
            ->withPassword('x');

        $data = new TestSendData('attacker@example.com', 'emailAccount', 'missing-account-id', null);

        $this->expectException(Forbidden::class);

        $this->createService($attacker)->sendTestEmail($params, $data);
    }

    public function testSendTestEmailAdminMissingEmailAccountThrowsNotFound(): void
    {
        $admin = $this->createMockUser('admin-id', isAdmin: true, isPortal: false);

        $this->acl->method('checkScope')
            ->with(EmailAccount::ENTITY_TYPE)
            ->willReturn(true);

        $this->entityManager->method('getEntityById')
            ->with(EmailAccount::ENTITY_TYPE, 'missing-account-id')
            ->willReturn(null);

        $this->handlerProcessor->expects($this->never())->method('handle');
        $this->emailSender->expects($this->never())->method('withSmtpParams');

        $params = SmtpParams::create('smtp.example.com', 587)
            ->withAuth(true)
            ->withPassword('x');

        $data = new TestSendData('admin@example.com', 'emailAccount', 'missing-account-id', null);

        $this->expectException(NotFound::class);

        $this->createService($admin)->sendTestEmail($params, $data);
    }

    public function testSendTestEmailBlocksNonAdminInboundEmailWithNonNullPassword(): void
    {
        $attacker = $this->createMockUser('attacker-id', isAdmin: false, isPortal: false);

        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->handlerProcessor->expects($this->never())->method('handle');
        $this->emailSender->expects($this->never())->method('withSmtpParams');

        $params = SmtpParams::create('attacker.example.com', 587)
            ->withAuth(true)
            ->withPassword('x');

        $data = new TestSendData('attacker@example.com', 'inboundEmail', 'admin-inbound-id', null);

        $this->expectException(Forbidden::class);

        $this->createService($attacker)->sendTestEmail($params, $data);
    }

    public function testSendTestEmailBlocksNonAdminGlobalSystemSmtpWithNonNullPassword(): void
    {
        $attacker = $this->createMockUser('attacker-id', isAdmin: false, isPortal: false);

        $this->handlerProcessor->expects($this->never())->method('handle');
        $this->emailSender->expects($this->never())->method('withSmtpParams');

        $params = SmtpParams::create('attacker.example.com', 587)
            ->withAuth(true)
            ->withPassword('x');

        $data = new TestSendData('attacker@example.com', null, null, null);

        $this->expectException(Forbidden::class);

        $this->createService($attacker)->sendTestEmail($params, $data);
    }

    public function testSendTestEmailBlocksPortalUser(): void
    {
        $portalUser = $this->createMockUser('portal-id', isAdmin: false, isPortal: true);

        $this->acl->method('checkScope')->willReturn(true);
        $this->handlerProcessor->expects($this->never())->method('handle');
        $this->emailSender->expects($this->never())->method('withSmtpParams');

        $params = SmtpParams::create('mail.example.com', 587)
            ->withAuth(true)
            ->withPassword('x');

        $data = new TestSendData('portal@example.com', 'emailAccount', null, null);

        $this->expectException(Forbidden::class);

        $this->createService($portalUser)->sendTestEmail($params, $data);
    }

    public function testSendTestEmailBlocksNonAdminInvalidType(): void
    {
        $user = $this->createMockUser('user-id', isAdmin: false, isPortal: false);

        $this->handlerProcessor->expects($this->never())->method('handle');
        $this->emailSender->expects($this->never())->method('withSmtpParams');

        $params = SmtpParams::create('mail.example.com', 587)
            ->withAuth(true)
            ->withPassword('x');

        $data = new TestSendData('user@example.com', 'unknownType', 'some-id', null);

        $this->expectException(Forbidden::class);

        $this->createService($user)->sendTestEmail($params, $data);
    }

    public function testSendTestEmailBlocksUserWithoutEmailAccountScopeOrCreatePermission(): void
    {
        $user = $this->createMockUser('user-id', isAdmin: false, isPortal: false);

        // Case 1: No EmailAccount scope access at all.
        $this->acl->method('checkScope')
            ->willReturnCallback(
                static fn (string $scope, ?string $action = null): bool =>
                    $scope === EmailAccount::ENTITY_TYPE && $action === null
            );

        $this->handlerProcessor->expects($this->never())->method('handle');
        $this->emailSender->expects($this->never())->method('withSmtpParams');

        $params = SmtpParams::create('mail.example.com', 587)
            ->withAuth(true)
            ->withPassword('x');

        $data = new TestSendData('user@example.com', 'emailAccount', null, null);

        $this->expectException(Forbidden::class);

        $this->createService($user)->sendTestEmail($params, $data);
    }

    public function testSendTestEmailAllowsOwnerEmailAccountWithHandler(): void
    {
        $owner = $this->createMockUser('owner-id', isAdmin: false, isPortal: false);

        /** @var class-string<object> $handlerClass */
        $handlerClass = HandlerProcessor::class;

        $ownAccount = $this->createMock(EmailAccount::class);
        $ownAccount->method('getAssignedUser')->willReturn(Link::create('owner-id'));
        $ownAccount->method('getSmtpHandlerClassName')->willReturn($handlerClass);

        $this->acl->method('checkScope')->with(EmailAccount::ENTITY_TYPE)->willReturn(true);
        $this->acl->expects($this->once())->method('checkEntityEdit')->with($ownAccount)->willReturn(true);

        $this->entityManager->method('getEntityById')
            ->with(EmailAccount::ENTITY_TYPE, 'own-account-id')
            ->willReturn($ownAccount);

        $this->stubNewTestEmailEntity();

        $params = SmtpParams::create('smtp.example.com', 587)
            ->withAuth(true)
            ->withPassword('x');

        $handledParams = $params->withPassword('oauth-token');

        $this->handlerProcessor->expects($this->once())
            ->method('handle')
            ->with($handlerClass, $params, 'own-account-id')
            ->willReturn($handledParams);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->once())->method('send');

        $this->emailSender->expects($this->once())
            ->method('withSmtpParams')
            ->with($handledParams)
            ->willReturn($sender);

        $data = new TestSendData('owner@example.com', 'emailAccount', 'own-account-id', null);

        $this->createService($owner)->sendTestEmail($params, $data);
    }

    public function testSendTestEmailAllowsAdminInboundEmailWithHandler(): void
    {
        $admin = $this->createMockUser('admin-id', isAdmin: true, isPortal: false);

        /** @var class-string<object> $handlerClass */
        $handlerClass = HandlerProcessor::class;

        $inboundEmail = $this->createMock(InboundEmail::class);
        $inboundEmail->method('getSmtpHandlerClassName')
            ->willReturn($handlerClass);

        $this->entityManager->method('getEntityById')
            ->with(InboundEmail::ENTITY_TYPE, 'inbound-1')
            ->willReturn($inboundEmail);

        $this->stubNewTestEmailEntity();

        $params = SmtpParams::create('smtp.example.com', 587)
            ->withAuth(true)
            ->withPassword('x');

        $handledParams = $params->withPassword('oauth-token');

        $this->handlerProcessor->expects($this->once())
            ->method('handle')
            ->with($handlerClass, $params, 'inbound-1')
            ->willReturn($handledParams);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->once())->method('send');

        $this->emailSender->expects($this->once())
            ->method('withSmtpParams')
            ->with($handledParams)
            ->willReturn($sender);

        $data = new TestSendData('admin@example.com', 'inboundEmail', 'inbound-1', null);

        $this->createService($admin)->sendTestEmail($params, $data);
    }

    public function testPostSendTestRejectsPortalUserBeforeHostCheck(): void
    {
        $portalUser = $this->createMockUser('portal-id', isAdmin: false, isPortal: true);
        $sendService = $this->createMock(SendService::class);
        $hostCheck = $this->createMock(HostCheck::class);
        $addressUtil = $this->createMock(AddressUtil::class);

        $this->acl->method('checkScope')->willReturn(true);
        $hostCheck->expects($this->never())->method('isHostAndNotInternal');
        $sendService->expects($this->never())->method('sendTestEmail');

        $action = new PostSendTest(
            $sendService,
            $this->acl,
            $hostCheck,
            $addressUtil,
            $portalUser,
        );

        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn((object) [
            'server' => '93.184.216.34',
            'port' => 587,
            'emailAddress' => 'portal@example.com',
            'type' => 'emailAccount',
            'auth' => true,
            'password' => 'x',
        ]);

        $this->expectException(Forbidden::class);

        $action->process($request);
    }

    public function testPostSendTestRejectsNonOwnerEmailAccountBeforeHostCheck(): void
    {
        $attacker = $this->createMockUser('attacker-id', isAdmin: false, isPortal: false);
        $hostCheck = $this->createMock(HostCheck::class);
        $addressUtil = $this->createMock(AddressUtil::class);

        $this->acl->method('checkScope')->willReturn(true);

        $victimAccount = $this->createMock(EmailAccount::class);
        $victimAccount->method('getAssignedUser')->willReturn(Link::create('victim-id'));

        $this->entityManager->method('getEntityById')
            ->with(EmailAccount::ENTITY_TYPE, 'victim-acc-id')
            ->willReturn($victimAccount);

        $hostCheck->expects($this->never())->method('isHostAndNotInternal');
        $this->emailSender->expects($this->never())->method('withSmtpParams');

        $action = new PostSendTest(
            $this->createService($attacker),
            $this->acl,
            $hostCheck,
            $addressUtil,
            $attacker,
        );

        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn((object) [
            'server' => '93.184.216.34',
            'port' => 587,
            'emailAddress' => 'attacker@example.com',
            'type' => 'emailAccount',
            'id' => 'victim-acc-id',
            'auth' => true,
            'password' => 'x',
        ]);

        $this->expectException(Forbidden::class);

        $action->process($request);
    }

    public function testPostSendTestBlocksUserWithoutEmailAccountCreateAccessBeforeHostCheck(): void
    {
        $user = $this->createMockUser('user-id', isAdmin: false, isPortal: false);
        $hostCheck = $this->createMock(HostCheck::class);
        $addressUtil = $this->createMock(AddressUtil::class);

        $this->acl->method('checkScope')
            ->willReturnCallback(
                static fn (string $scope, ?string $action = null): bool =>
                    $scope === Email::ENTITY_TYPE ||
                    ($scope === EmailAccount::ENTITY_TYPE && $action !== Table::ACTION_CREATE)
            );

        $hostCheck->expects($this->never())->method('isHostAndNotInternal');
        $this->emailSender->expects($this->never())->method('withSmtpParams');

        $action = new PostSendTest(
            $this->createService($user),
            $this->acl,
            $hostCheck,
            $addressUtil,
            $user,
        );

        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn((object) [
            'server' => '93.184.216.34',
            'port' => 587,
            'emailAddress' => 'user@example.com',
            'type' => 'emailAccount',
            'id' => null,
            'auth' => true,
            'password' => 'x',
        ]);

        $this->expectException(Forbidden::class);

        $action->process($request);
    }

    public function testCheckFromAddressBlocksSpoofedFromWhenSendingEvenWithImportScope(): void
    {
        $user = $this->createMockUser('user-1', isAdmin: false, emailAddresses: ['alice@example.com']);

        $this->acl->method('checkScope')
            ->with(Import::ENTITY_TYPE)
            ->willReturn(true);

        $this->accountProvider->method('getShared')->willReturn(null);
        $this->accountProvider->method('getSystem')->willReturn(null);
        $this->configDataProvider->method('isSystemOutboundAddressShared')->willReturn(true);

        $email = $this->createMock(Email::class);
        $email->method('getFromAddress')->willReturn('ceo@example.com');
        $email->method('getStatus')->willReturn(Email::STATUS_SENDING);
        $email->method('isAttributeChanged')->willReturnCallback(
            static fn (string $attr): bool => $attr === 'from'
        );

        $hook = new CheckFromAddress(
            $user,
            $this->accountProvider,
            $this->acl,
            $this->configDataProvider,
        );

        $this->expectException(Forbidden::class);

        $hook->process($email);
    }

    public function testCheckFromAddressBlocksSpoofedFromWhenDraftEvenWithImportScope(): void
    {
        $user = $this->createMockUser('user-1', isAdmin: false, emailAddresses: ['alice@example.com']);

        $this->acl->method('checkScope')
            ->with(Import::ENTITY_TYPE)
            ->willReturn(true);

        $this->accountProvider->method('getShared')->willReturn(null);
        $this->accountProvider->method('getSystem')->willReturn(null);

        $email = $this->createMock(Email::class);
        $email->method('getFromAddress')->willReturn('ceo@example.com');
        $email->method('getStatus')->willReturn(Email::STATUS_DRAFT);
        $email->method('isAttributeChanged')->willReturnCallback(
            static fn (string $attr): bool => $attr === 'from'
        );

        $hook = new CheckFromAddress(
            $user,
            $this->accountProvider,
            $this->acl,
            $this->configDataProvider,
        );

        $this->expectException(Forbidden::class);

        $hook->process($email);
    }

    public function testCheckFromAddressBlocksScheduledDraftWithSpoofedFromEvenWhenFromUnchanged(): void
    {
        $user = $this->createMockUser('user-1', isAdmin: false, emailAddresses: ['alice@example.com']);

        $this->acl->method('checkScope')
            ->with(Import::ENTITY_TYPE)
            ->willReturn(true);

        $this->accountProvider->method('getShared')->willReturn(null);
        $this->accountProvider->method('getSystem')->willReturn(null);

        $email = $this->createMock(Email::class);
        $email->method('getFromAddress')->willReturn('ceo@example.com');
        $email->method('getStatus')->willReturn(Email::STATUS_DRAFT);
        $email->method('getSendAt')->willReturn(DateTime::createNow());
        $email->method('isAttributeChanged')->willReturn(false);

        $hook = new CheckFromAddress(
            $user,
            $this->accountProvider,
            $this->acl,
            $this->configDataProvider,
        );

        $this->expectException(Forbidden::class);

        $hook->process($email);
    }

    public function testCheckFromAddressBlocksStatusTransitionToSendingWithSpoofedFrom(): void
    {
        $user = $this->createMockUser('user-1', isAdmin: false, emailAddresses: ['alice@example.com']);

        $this->acl->method('checkScope')
            ->with(Import::ENTITY_TYPE)
            ->willReturn(true);

        $this->accountProvider->method('getShared')->willReturn(null);
        $this->accountProvider->method('getSystem')->willReturn(null);

        $email = $this->createMock(Email::class);
        $email->method('getFromAddress')->willReturn('ceo@example.com');
        $email->method('getStatus')->willReturn(Email::STATUS_SENDING);
        $email->method('isAttributeChanged')->willReturnCallback(
            static fn (string $attr): bool => $attr === Email::FIELD_STATUS
        );

        $hook = new CheckFromAddress(
            $user,
            $this->accountProvider,
            $this->acl,
            $this->configDataProvider,
        );

        $this->expectException(Forbidden::class);

        $hook->process($email);
    }

    public function testCheckFromAddressBlocksAlreadySendingEmailWhenNeitherFromNorStatusChanged(): void
    {
        $user = $this->createMockUser('user-1', isAdmin: false, emailAddresses: ['alice@example.com']);

        $this->acl->method('checkScope')
            ->with(Import::ENTITY_TYPE)
            ->willReturn(true);

        $this->accountProvider->method('getShared')->willReturn(null);
        $this->accountProvider->method('getSystem')->willReturn(null);

        $email = $this->createMock(Email::class);
        $email->method('getFromAddress')->willReturn('ceo@example.com');
        $email->method('getStatus')->willReturn(Email::STATUS_SENDING);
        $email->method('isAttributeChanged')->willReturn(false);

        $hook = new CheckFromAddress(
            $user,
            $this->accountProvider,
            $this->acl,
            $this->configDataProvider,
        );

        $this->expectException(Forbidden::class);

        $hook->process($email);
    }

    public function testCheckFromAddressAllowsArchivedImportWithImportScope(): void
    {
        $user = $this->createMockUser('user-1', isAdmin: false, emailAddresses: ['alice@example.com']);

        $this->acl->method('checkScope')
            ->with(Import::ENTITY_TYPE)
            ->willReturn(true);

        $email = $this->createMock(Email::class);
        $email->method('getFromAddress')->willReturn('external-client@other.example.com');
        $email->method('getStatus')->willReturn(Email::STATUS_ARCHIVED);
        $email->method('isAttributeChanged')->willReturnCallback(
            static fn (string $attr): bool => $attr === 'from'
        );

        $hook = new CheckFromAddress(
            $user,
            $this->accountProvider,
            $this->acl,
            $this->configDataProvider,
        );

        $hook->process($email);

        $this->addToAssertionCount(1);
    }

    public function testCheckFromAddressBlocksArchivedExternalFromWithoutImportScope(): void
    {
        $user = $this->createMockUser('user-1', isAdmin: false, emailAddresses: ['alice@example.com']);

        $this->acl->method('checkScope')
            ->with(Import::ENTITY_TYPE)
            ->willReturn(false);

        $this->accountProvider->method('getShared')->willReturn(null);
        $this->accountProvider->method('getSystem')->willReturn(null);

        $email = $this->createMock(Email::class);
        $email->method('getFromAddress')->willReturn('external-client@other.example.com');
        $email->method('getStatus')->willReturn(Email::STATUS_ARCHIVED);
        $email->method('isAttributeChanged')->willReturnCallback(
            static fn (string $attr): bool => $attr === 'from'
        );

        $hook = new CheckFromAddress(
            $user,
            $this->accountProvider,
            $this->acl,
            $this->configDataProvider,
        );

        $this->expectException(Forbidden::class);

        $hook->process($email);
    }

    public function testSendBlocksNonAdminSpoofedFromWhenSystemOutboundIsShared(): void
    {
        $user = $this->createMockUser('user-1', isAdmin: false, emailAddresses: ['alice@example.com']);

        $this->configureSendDependencies($user, ['alice@example.com'], systemIsShared: true, systemFrom: 'system@example.com');
        $this->accountProvider->method('getShared')->willReturn(null);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->never())->method('send');
        $this->emailSender->method('create')->willReturn($sender);

        $email = $this->createSendEmailMock('ceo@example.com');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("Not allowed 'from' address.");

        $this->createService($user)->send($email, $user);
    }

    public function testSendAllowsNonAdminOwnAddressWithSharedSystemSmtp(): void
    {
        $user = $this->createMockUser('user-1', isAdmin: false, emailAddresses: ['alice@example.com']);

        $this->configureSendDependencies($user, ['alice@example.com'], systemIsShared: true, systemFrom: 'system@example.com');
        $this->accountProvider->method('getPersonal')->willReturn(null);
        $this->accountProvider->method('getShared')->willReturn(null);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->once())->method('send');
        $this->emailSender->method('create')->willReturn($sender);

        $email = $this->createSendEmailMock('alice@example.com');

        $this->createService($user)->send($email, $user);
    }

    public function testSendAllowsNonAdminSharedSystemOutboundAddress(): void
    {
        $user = $this->createMockUser('user-1', isAdmin: false, emailAddresses: ['alice@example.com']);

        $this->configureSendDependencies($user, ['alice@example.com'], systemIsShared: true, systemFrom: 'system@example.com');
        $this->accountProvider->method('getShared')->willReturn(null);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->once())->method('send');
        $this->emailSender->method('create')->willReturn($sender);

        $email = $this->createSendEmailMock('system@example.com');

        $this->createService($user)->send($email, $user);
    }

    public function testSendAllowsNonAdminSharedGroupAccountAddress(): void
    {
        $user = $this->createMockUser('user-1', isAdmin: false, emailAddresses: ['alice@example.com']);

        $this->configureSendDependencies($user, ['alice@example.com'], systemIsShared: false, systemFrom: 'system@example.com');

        $groupAccount = $this->createMock(Account::class);
        $groupAccount->method('getSmtpParams')->willReturn(SmtpParams::create('smtp.example.com', 587));
        $groupAccount->method('getId')->willReturn('group-1');

        $this->accountProvider->method('getShared')
            ->with($user, 'support@example.com')
            ->willReturn($groupAccount);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->once())->method('send');
        $this->emailSender->method('create')->willReturn($sender);

        $email = $this->createSendEmailMock('support@example.com');

        $this->createService($user)->send($email, $user);
    }

    public function testSendAllowsAdminArbitraryFromWithSharedSystemSmtp(): void
    {
        $admin = $this->createMockUser('admin-1', isAdmin: true, emailAddresses: ['admin@example.com']);

        $this->configureSendDependencies($admin, ['admin@example.com'], systemIsShared: true, systemFrom: 'system@example.com');
        $this->accountProvider->method('getShared')->willReturn(null);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->once())->method('send');
        $this->emailSender->method('create')->willReturn($sender);

        $email = $this->createSendEmailMock('any-sender@example.com');

        $this->createService($admin)->send($email, $admin);
    }

    private function stubNewTestEmailEntity(): void
    {
        $email = $this->createMock(Email::class);
        $email->method('setSubject')->willReturnSelf();
        $email->method('setBody')->willReturnSelf();
        $email->method('setIsHtml')->willReturnSelf();
        $email->method('addToAddress')->willReturnSelf();

        /** @var RDBRepository<Email>&MockObject $emailRepo */
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($email);

        $this->entityManager->method('getRDBRepositoryByClass')
            ->with(Email::class)
            ->willReturn($emailRepo);
    }

    /**
     * @param string[] $userAddresses
     */
    private function configureSendDependencies(
        User $user,
        array $userAddresses,
        bool $systemIsShared,
        ?string $systemFrom,
    ): void {
        $this->fieldValidationManager->method('check')->willReturn(true);
        $this->configDataProvider->method('isSystemOutboundAddressShared')->willReturn($systemIsShared);
        $this->configDataProvider->method('getSystemOutboundAddress')->willReturn($systemFrom);
        $this->config->method('get')->willReturn(null);

        $entities = [];

        foreach ($userAddresses as $addr) {
            $ea = $this->createMock(EmailAddress::class);
            $ea->method('getLower')->willReturn(strtolower($addr));
            $entities[] = $ea;
        }

        /** @var RDBRelation<EmailAddress>&MockObject $relation */
        $relation = $this->createMock(RDBRelation::class);
        $relation->method('find')->willReturn(new EntityCollection($entities));

        $this->entityManager->method('getRelation')
            ->with($user, 'emailAddresses')
            ->willReturn($relation);
    }

    /**
     * @return Email&MockObject
     */
    private function createSendEmailMock(string $fromAddress): Email&MockObject
    {
        $email = $this->createMock(Email::class);
        $email->method('getStatus')->willReturn(Email::STATUS_SENDING);
        $email->method('getFromAddress')->willReturn($fromAddress);
        $email->method('getToAddressList')->willReturn(['recipient@example.com']);
        $email->method('getCcAddressList')->willReturn([]);
        $email->method('getBccAddressList')->willReturn([]);
        $email->method('getParentId')->willReturn(null);
        $email->method('getParentType')->willReturn(null);
        $email->method('getReplied')->willReturn(null);

        return $email;
    }
}
