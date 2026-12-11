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
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\Link;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\Mail\Account\GroupAccount\Account as GroupAccount;
use Espo\Core\Mail\Account\GroupAccount\AccountFactory as GroupAccountFactory;
use Espo\Core\Mail\Account\GroupAccount\Service as GroupAccountService;
use Espo\Core\Mail\Account\PersonalAccount\Account as PersonalAccount;
use Espo\Core\Mail\Account\PersonalAccount\AccountFactory as PersonalAccountFactory;
use Espo\Core\Mail\Account\PersonalAccount\Service as PersonalAccountService;
use Espo\Core\Mail\Account\SendingAccountProvider;
use Espo\Core\Mail\Account\Util\AddressUtil;
use Espo\Core\Mail\ConfigDataProvider;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Sender;
use Espo\Core\Mail\SenderParams;
use Espo\Core\Mail\Smtp\HandlerProcessor;
use Espo\Core\Mail\SmtpParams;
use Espo\Core\Notification\UserEnabledChecker;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Security\HostCheck;
use Espo\Entities\Email;
use Espo\Entities\EmailAccount;
use Espo\Entities\InboundEmail;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Email\Api\PostSendTest;
use Espo\Tools\Email\Api\PostUsers;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Email\SendService;
use Espo\Tools\Email\TestSendData;
use Espo\Tools\Stream\Service as StreamService;
use LogicException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class SendServiceAndEmailApiSecurityTest extends TestCase
{
    /**
     * @return array{
     *     service: SendService,
     *     user: User&MockObject,
     *     entityManager: EntityManager&MockObject,
     *     fieldValidationManager: FieldValidationManager&MockObject,
     *     emailSender: EmailSender&MockObject,
     *     streamService: StreamService&MockObject,
     *     config: Config&MockObject,
     *     log: Log&MockObject,
     *     acl: Acl&MockObject,
     *     accountProvider: SendingAccountProvider&MockObject,
     *     personalAccountService: PersonalAccountService&MockObject,
     *     groupAccountService: GroupAccountService&MockObject,
     *     handlerProcessor: HandlerProcessor&MockObject,
     *     personalAccountFactory: PersonalAccountFactory&MockObject,
     *     groupAccountFactory: GroupAccountFactory&MockObject,
     *     configDataProvider: ConfigDataProvider&MockObject,
     *     groupFolderApplier: GroupFolderApplier&MockObject,
     * }
     */
    private function createSendServiceHarness(
        string $userId = 'user-1',
        bool $isEffectiveAdmin = false,
        bool $isPortal = false,
    ): array {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($userId);
        $user->method('isEffectiveAdmin')->willReturn($isEffectiveAdmin);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('getName')->willReturn('Test User');

        $entityManager = $this->createMock(EntityManager::class);
        $fieldValidationManager = $this->createMock(FieldValidationManager::class);
        $emailSender = $this->createMock(EmailSender::class);
        $streamService = $this->createMock(StreamService::class);
        $config = $this->createMock(Config::class);
        $log = $this->createMock(Log::class);
        $acl = $this->createMock(Acl::class);
        $accountProvider = $this->createMock(SendingAccountProvider::class);
        $personalAccountService = $this->createMock(PersonalAccountService::class);
        $groupAccountService = $this->createMock(GroupAccountService::class);
        $handlerProcessor = $this->createMock(HandlerProcessor::class);
        $personalAccountFactory = $this->createMock(PersonalAccountFactory::class);
        $groupAccountFactory = $this->createMock(GroupAccountFactory::class);
        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $groupFolderApplier = $this->createMock(GroupFolderApplier::class);

        $service = new SendService(
            $user,
            $entityManager,
            $fieldValidationManager,
            $emailSender,
            $streamService,
            $config,
            $log,
            $acl,
            $accountProvider,
            $personalAccountService,
            $groupAccountService,
            $handlerProcessor,
            $personalAccountFactory,
            $groupAccountFactory,
            $configDataProvider,
            $groupFolderApplier,
        );

        return [
            'service' => $service,
            'user' => $user,
            'entityManager' => $entityManager,
            'fieldValidationManager' => $fieldValidationManager,
            'emailSender' => $emailSender,
            'streamService' => $streamService,
            'config' => $config,
            'log' => $log,
            'acl' => $acl,
            'accountProvider' => $accountProvider,
            'personalAccountService' => $personalAccountService,
            'groupAccountService' => $groupAccountService,
            'handlerProcessor' => $handlerProcessor,
            'personalAccountFactory' => $personalAccountFactory,
            'groupAccountFactory' => $groupAccountFactory,
            'configDataProvider' => $configDataProvider,
            'groupFolderApplier' => $groupFolderApplier,
        ];
    }

    private function mockNewEmailRepo(EntityManager&MockObject $entityManager): void
    {
        $email = $this->createMock(Email::class);
        $email->method('setSubject')->willReturnSelf();
        $email->method('setBody')->willReturnSelf();
        $email->method('setIsHtml')->willReturnSelf();
        $email->method('addToAddress')->willReturnSelf();

        /** @var RDBRepository<Email>&MockObject $emailRepo */
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($email);

        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(static function (string $className) use ($emailRepo): RDBRepository {
                if ($className === Email::class) {
                    return $emailRepo;
                }

                throw new LogicException("Unexpected repository class: {$className}");
            });
    }

    // -------------------------------------------------------------------------
    // Fix 1: SendService::sendTestEmail() — OAuth2 / SMTP Handler ACL Bypass
    // -------------------------------------------------------------------------

    public function testSendTestEmailBlocksNonAdminInboundEmailHandlerBypassWithDummyPassword(): void
    {
        $h = $this->createSendServiceHarness('attacker-1', isEffectiveAdmin: false);

        $inboundEmail = $this->createMock(InboundEmail::class);
        $inboundEmail->method('getSmtpHandlerClassName')->willReturn(stdClass::class);
        $inboundEmail->method('getSmtpHost')->willReturn('smtp.office365.com');

        $h['entityManager']->method('getEntityById')
            ->with(InboundEmail::ENTITY_TYPE, 'corp-ie-1')
            ->willReturn($inboundEmail);

        $this->mockNewEmailRepo($h['entityManager']);

        $h['handlerProcessor']->expects($this->never())->method('handle');
        $h['emailSender']->expects($this->never())->method('withSmtpParams');

        $params = SmtpParams::create('attacker.evil.com', 587)
            ->withAuth(true)
            ->withPassword('dummy');

        $data = new TestSendData('attacker@evil.com', 'inboundEmail', 'corp-ie-1', null);

        $this->expectException(Forbidden::class);

        $h['service']->sendTestEmail($params, $data);
    }

    public function testSendTestEmailBlocksNonAdminOtherUsersEmailAccountHandlerBypassWithDummyPassword(): void
    {
        $h = $this->createSendServiceHarness('attacker-1', isEffectiveAdmin: false);

        $h['acl']->method('checkScope')->with(EmailAccount::ENTITY_TYPE)->willReturn(true);
        $h['acl']->method('checkEntityEdit')->willReturn(true);

        $victimAccount = $this->createMock(EmailAccount::class);
        $victimAccount->method('getAssignedUser')->willReturn(Link::create('victim-2'));
        $victimAccount->method('get')->with('assignedUserId')->willReturn('victim-2');
        $victimAccount->method('getSmtpHandlerClassName')->willReturn(stdClass::class);
        $victimAccount->method('getSmtpHost')->willReturn('smtp.gmail.com');

        $h['entityManager']->method('getEntityById')
            ->with(EmailAccount::ENTITY_TYPE, 'victim-ea-1')
            ->willReturn($victimAccount);

        $this->mockNewEmailRepo($h['entityManager']);

        $h['handlerProcessor']->expects($this->never())->method('handle');
        $h['emailSender']->expects($this->never())->method('withSmtpParams');

        $params = SmtpParams::create('attacker.evil.com', 587)
            ->withAuth(true)
            ->withPassword('dummy');

        $data = new TestSendData('attacker@evil.com', 'emailAccount', 'victim-ea-1', null);

        $this->expectException(Forbidden::class);

        $h['service']->sendTestEmail($params, $data);
    }

    public function testSendTestEmailBlocksNonAdminWithoutEmailAccountScopeWithDummyPassword(): void
    {
        $h = $this->createSendServiceHarness('user-1', isEffectiveAdmin: false);

        $h['acl']->method('checkScope')->with(EmailAccount::ENTITY_TYPE)->willReturn(false);

        $this->mockNewEmailRepo($h['entityManager']);

        $h['entityManager']->expects($this->never())->method('getEntityById');
        $h['handlerProcessor']->expects($this->never())->method('handle');
        $h['emailSender']->expects($this->never())->method('withSmtpParams');

        $params = SmtpParams::create('smtp.example.com', 587)
            ->withAuth(true)
            ->withPassword('dummy');

        $data = new TestSendData('user@example.com', 'emailAccount', null, null);

        $this->expectException(Forbidden::class);

        $h['service']->sendTestEmail($params, $data);
    }

    public function testSendTestEmailBlocksNonAdminEmailAccountWithoutEditAccessWithDummyPassword(): void
    {
        $h = $this->createSendServiceHarness('user-1', isEffectiveAdmin: false);

        $ownAccount = $this->createMock(EmailAccount::class);
        $ownAccount->method('getAssignedUser')->willReturn(Link::create('user-1'));
        $ownAccount->method('get')->with('assignedUserId')->willReturn('user-1');
        $ownAccount->method('getSmtpHandlerClassName')->willReturn(stdClass::class);
        $ownAccount->method('getSmtpHost')->willReturn('smtp.gmail.com');

        $h['acl']->method('checkScope')->with(EmailAccount::ENTITY_TYPE)->willReturn(true);
        $h['acl']->method('checkEntityEdit')->with($ownAccount)->willReturn(false);

        $h['entityManager']->method('getEntityById')
            ->with(EmailAccount::ENTITY_TYPE, 'ea-1')
            ->willReturn($ownAccount);

        $this->mockNewEmailRepo($h['entityManager']);

        $h['handlerProcessor']->expects($this->never())->method('handle');
        $h['emailSender']->expects($this->never())->method('withSmtpParams');

        $params = SmtpParams::create('smtp.gmail.com', 587)
            ->withAuth(true)
            ->withPassword('dummy');

        $data = new TestSendData('user@example.com', 'emailAccount', 'ea-1', null);

        $this->expectException(Forbidden::class);

        $h['service']->sendTestEmail($params, $data);
    }

    public function testSendTestEmailBlocksNonAdminSystemTestEmailVariantsWithDummyPassword(): void
    {
        foreach ([null, '', 'system'] as $type) {
            $h = $this->createSendServiceHarness('user-1', isEffectiveAdmin: false);
            $this->mockNewEmailRepo($h['entityManager']);
            $h['emailSender']->expects($this->never())->method('withSmtpParams');

            $params = SmtpParams::create('smtp.relay.example.com', 587)
                ->withAuth(true)
                ->withPassword('dummy');

            $data = new TestSendData('user@example.com', $type, null, null);

            $caught = false;

            try {
                $h['service']->sendTestEmail($params, $data);
            } catch (Forbidden) {
                $caught = true;
            }

            $this->assertTrue(
                $caught,
                'Non-admin must receive Forbidden for system test email type=' . var_export($type, true)
            );
        }
    }

    public function testSendTestEmailRejectsPortalUserUnconditionally(): void
    {
        $h = $this->createSendServiceHarness('portal-1', isEffectiveAdmin: false, isPortal: true);
        $h['acl']->method('checkScope')->with(EmailAccount::ENTITY_TYPE)->willReturn(true);
        $this->mockNewEmailRepo($h['entityManager']);

        $h['emailSender']->expects($this->never())->method('withSmtpParams');

        $params = SmtpParams::create('smtp.example.com', 587)
            ->withAuth(true)
            ->withPassword('dummy');

        $data = new TestSendData('portal@example.com', 'emailAccount', null, null);

        $this->expectException(Forbidden::class);

        $h['service']->sendTestEmail($params, $data);
    }

    public function testSendTestEmailRejectsUnrecognizedTypeWithBadRequest(): void
    {
        $h = $this->createSendServiceHarness('admin-1', isEffectiveAdmin: true);
        $this->mockNewEmailRepo($h['entityManager']);

        $h['emailSender']->expects($this->never())->method('withSmtpParams');

        $params = SmtpParams::create('smtp.example.com', 587)
            ->withAuth(true)
            ->withPassword('dummy');

        $data = new TestSendData('admin@example.com', 'bogusType', null, null);

        $this->expectException(BadRequest::class);

        $h['service']->sendTestEmail($params, $data);
    }

    public function testSendTestEmailThrowsNotFoundForMissingEmailAccountOrInboundEmail(): void
    {
        $h1 = $this->createSendServiceHarness('user-1', isEffectiveAdmin: false);
        $h1['acl']->method('checkScope')->with(EmailAccount::ENTITY_TYPE)->willReturn(true);
        $h1['entityManager']->method('getEntityById')->with(EmailAccount::ENTITY_TYPE, 'missing-ea')->willReturn(null);
        $this->mockNewEmailRepo($h1['entityManager']);

        $caughtEa = false;

        try {
            $h1['service']->sendTestEmail(
                SmtpParams::create('smtp.example.com', 587)->withAuth(true)->withPassword('dummy'),
                new TestSendData('u@example.com', 'emailAccount', 'missing-ea', null)
            );
        } catch (NotFound) {
            $caughtEa = true;
        }

        $this->assertTrue($caughtEa, 'Missing EmailAccount must throw NotFound.');

        $h2 = $this->createSendServiceHarness('admin-1', isEffectiveAdmin: true);
        $h2['entityManager']->method('getEntityById')->with(InboundEmail::ENTITY_TYPE, 'missing-ie')->willReturn(null);
        $this->mockNewEmailRepo($h2['entityManager']);

        $caughtIe = false;

        try {
            $h2['service']->sendTestEmail(
                SmtpParams::create('smtp.example.com', 587)->withAuth(true)->withPassword('dummy'),
                new TestSendData('a@example.com', 'inboundEmail', 'missing-ie', null)
            );
        } catch (NotFound) {
            $caughtIe = true;
        }

        $this->assertTrue($caughtIe, 'Missing InboundEmail must throw NotFound.');
    }

    public function testSendTestEmailBlocksOAuthHandlerHostMismatchForOwnerEmailAccount(): void
    {
        foreach (['dummy', null] as $password) {
            $h = $this->createSendServiceHarness('user-1', isEffectiveAdmin: false);

            $ownAccount = $this->createMock(EmailAccount::class);
            $ownAccount->method('getAssignedUser')->willReturn(Link::create('user-1'));
            $ownAccount->method('getSmtpHandlerClassName')->willReturn(stdClass::class);
            $ownAccount->method('getSmtpHost')->willReturn('smtp.gmail.com');

            $h['acl']->method('checkScope')->with(EmailAccount::ENTITY_TYPE)->willReturn(true);
            $h['acl']->method('checkEntityEdit')->with($ownAccount)->willReturn(true);
            $h['entityManager']->method('getEntityById')
                ->with(EmailAccount::ENTITY_TYPE, 'ea-oauth-1')
                ->willReturn($ownAccount);

            $this->mockNewEmailRepo($h['entityManager']);

            $h['personalAccountFactory']->expects($this->never())->method('create');
            $h['handlerProcessor']->expects($this->never())->method('handle');
            $h['emailSender']->expects($this->never())->method('withSmtpParams');

            $params = SmtpParams::create('attacker.evil.com', 587)
                ->withAuth(true)
                ->withPassword($password);

            $data = new TestSendData('user@example.com', 'emailAccount', 'ea-oauth-1', null);

            $caught = false;

            try {
                $h['service']->sendTestEmail($params, $data);
            } catch (Forbidden) {
                $caught = true;
            }

            $this->assertTrue(
                $caught,
                'Mismatched SMTP host for OAuth handler must throw Forbidden when password=' . var_export($password, true)
            );
        }
    }

    public function testSendTestEmailBlocksOAuthHandlerHostMismatchForAdminInboundEmail(): void
    {
        $h = $this->createSendServiceHarness('admin-1', isEffectiveAdmin: true);

        $inboundEmail = $this->createMock(InboundEmail::class);
        $inboundEmail->method('getSmtpHandlerClassName')->willReturn(stdClass::class);
        $inboundEmail->method('getSmtpHost')->willReturn('smtp.office365.com');

        $h['entityManager']->method('getEntityById')
            ->with(InboundEmail::ENTITY_TYPE, 'ie-oauth-1')
            ->willReturn($inboundEmail);

        $this->mockNewEmailRepo($h['entityManager']);

        $h['groupAccountFactory']->expects($this->never())->method('create');
        $h['handlerProcessor']->expects($this->never())->method('handle');
        $h['emailSender']->expects($this->never())->method('withSmtpParams');

        $params = SmtpParams::create('attacker.evil.com', 587)
            ->withAuth(true)
            ->withPassword('dummy');

        $data = new TestSendData('admin@example.com', 'inboundEmail', 'ie-oauth-1', null);

        $this->expectException(Forbidden::class);

        $h['service']->sendTestEmail($params, $data);
    }

    public function testSendTestEmailBlocksStoredPasswordHostMismatchForEmailAccountAndSystem(): void
    {
        // EmailAccount stored password exfiltration attempt
        $h1 = $this->createSendServiceHarness('user-1', isEffectiveAdmin: false);

        $ownAccount = $this->createMock(EmailAccount::class);
        $ownAccount->method('getAssignedUser')->willReturn(Link::create('user-1'));
        $ownAccount->method('getSmtpHandlerClassName')->willReturn(null);
        $ownAccount->method('getSmtpHost')->willReturn('smtp.company.com');

        $h1['acl']->method('checkScope')->with(EmailAccount::ENTITY_TYPE)->willReturn(true);
        $h1['acl']->method('checkEntityEdit')->with($ownAccount)->willReturn(true);
        $h1['entityManager']->method('getEntityById')
            ->with(EmailAccount::ENTITY_TYPE, 'ea-pw-1')
            ->willReturn($ownAccount);

        $personalAccount = $this->createMock(PersonalAccount::class);
        $personalAccount->method('getUser')->willReturn(Link::create('user-1'));
        $personalAccount->method('getSmtpParams')->willReturn(
            SmtpParams::create('smtp.company.com', 587)->withAuth(true)->withPassword('stored-secret')
        );
        $h1['personalAccountFactory']->method('create')->with('ea-pw-1')->willReturn($personalAccount);

        $this->mockNewEmailRepo($h1['entityManager']);
        $h1['emailSender']->expects($this->never())->method('withSmtpParams');

        $caughtEa = false;

        try {
            $h1['service']->sendTestEmail(
                SmtpParams::create('attacker.evil.com', 587)->withAuth(true)->withPassword(null),
                new TestSendData('user@example.com', 'emailAccount', 'ea-pw-1', null)
            );
        } catch (Forbidden) {
            $caughtEa = true;
        }

        $this->assertTrue($caughtEa, 'Stored EmailAccount password must not be sent to a mismatched SMTP server.');

        // System config stored password exfiltration attempt
        $h2 = $this->createSendServiceHarness('admin-1', isEffectiveAdmin: true);
        $h2['config']->method('get')->willReturnMap([
            ['smtpServer', null, 'smtp.system.com'],
            ['smtpPassword', null, 'sys-stored-secret'],
        ]);
        $this->mockNewEmailRepo($h2['entityManager']);
        $h2['emailSender']->expects($this->never())->method('withSmtpParams');

        $caughtSys = false;

        try {
            $h2['service']->sendTestEmail(
                SmtpParams::create('attacker.evil.com', 587)->withAuth(true)->withPassword(null),
                new TestSendData('admin@example.com', 'system', null, null)
            );
        } catch (Forbidden) {
            $caughtSys = true;
        }

        $this->assertTrue($caughtSys, 'Stored system SMTP password must not be sent to a mismatched SMTP server.');

        // InboundEmail stored password exfiltration attempt
        $h3 = $this->createSendServiceHarness('admin-1', isEffectiveAdmin: true);

        $inboundEmail = $this->createMock(InboundEmail::class);
        $inboundEmail->method('getSmtpHandlerClassName')->willReturn(null);
        $inboundEmail->method('getSmtpHost')->willReturn('smtp.inbound.corp.com');

        $h3['entityManager']->method('getEntityById')
            ->with(InboundEmail::ENTITY_TYPE, 'ie-pw-1')
            ->willReturn($inboundEmail);

        $groupAccount = $this->createMock(GroupAccount::class);
        $groupAccount->method('getSmtpParams')->willReturn(
            SmtpParams::create('smtp.inbound.corp.com', 587)->withAuth(true)->withPassword('ie-stored-secret')
        );
        $h3['groupAccountFactory']->method('create')->with('ie-pw-1')->willReturn($groupAccount);

        $this->mockNewEmailRepo($h3['entityManager']);
        $h3['emailSender']->expects($this->never())->method('withSmtpParams');

        $caughtIe = false;

        try {
            $h3['service']->sendTestEmail(
                SmtpParams::create('attacker.evil.com', 587)->withAuth(true)->withPassword(null),
                new TestSendData('admin@example.com', 'inboundEmail', 'ie-pw-1', null)
            );
        } catch (Forbidden) {
            $caughtIe = true;
        }

        $this->assertTrue($caughtIe, 'Stored InboundEmail password must not be sent to a mismatched SMTP server.');
    }

    public function testSendTestEmailDoesNotFetchStoredPasswordWhenAuthDisabled(): void
    {
        $h = $this->createSendServiceHarness('user-1', isEffectiveAdmin: false);

        $ownAccount = $this->createMock(EmailAccount::class);
        $ownAccount->method('getAssignedUser')->willReturn(Link::create('user-1'));
        $ownAccount->method('getSmtpHandlerClassName')->willReturn(null);
        $ownAccount->method('getSmtpHost')->willReturn('smtp.old.com');

        $h['acl']->method('checkScope')->with(EmailAccount::ENTITY_TYPE)->willReturn(true);
        $h['acl']->method('checkEntityEdit')->with($ownAccount)->willReturn(true);
        $h['entityManager']->method('getEntityById')
            ->with(EmailAccount::ENTITY_TYPE, 'ea-noauth')
            ->willReturn($ownAccount);

        $this->mockNewEmailRepo($h['entityManager']);

        $h['personalAccountFactory']->expects($this->never())->method('create');

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->once())->method('send');

        $h['emailSender']->expects($this->once())
            ->method('withSmtpParams')
            ->with($this->callback(static fn (SmtpParams $p): bool =>
                $p->getServer() === 'smtp.new-open-relay.com' &&
                $p->useAuth() === false &&
                $p->getPassword() === null
            ))
            ->willReturn($sender);

        $h['service']->sendTestEmail(
            SmtpParams::create('smtp.new-open-relay.com', 25)->withAuth(false),
            new TestSendData('user@example.com', 'emailAccount', 'ea-noauth', null)
        );
    }

    public function testSendTestEmailAllowsLegitimateOwnerEmailAccountWithMatchingHostCaseInsensitive(): void
    {
        $h = $this->createSendServiceHarness('user-1', isEffectiveAdmin: false);

        $ownAccount = $this->createMock(EmailAccount::class);
        $ownAccount->method('getAssignedUser')->willReturn(Link::create('user-1'));
        $ownAccount->method('getSmtpHandlerClassName')->willReturn(stdClass::class);
        $ownAccount->method('getSmtpHost')->willReturn('smtp.gmail.com');

        $h['acl']->method('checkScope')->with(EmailAccount::ENTITY_TYPE)->willReturn(true);
        $h['acl']->method('checkEntityEdit')->with($ownAccount)->willReturn(true);
        $h['entityManager']->method('getEntityById')
            ->with(EmailAccount::ENTITY_TYPE, 'ea-oauth-1')
            ->willReturn($ownAccount);

        $this->mockNewEmailRepo($h['entityManager']);

        $handledParams = SmtpParams::create('SMTP.GMAIL.COM', 587)
            ->withAuth(true)
            ->withPassword('oauth-token');

        $h['handlerProcessor']->expects($this->once())
            ->method('handle')
            ->with(stdClass::class, $this->isInstanceOf(SmtpParams::class), 'ea-oauth-1')
            ->willReturn($handledParams);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->once())->method('send');

        $h['emailSender']->expects($this->once())
            ->method('withSmtpParams')
            ->with($handledParams)
            ->willReturn($sender);

        $params = SmtpParams::create(' SMTP.GMAIL.COM ', 587)
            ->withAuth(true)
            ->withPassword('dummy');

        $h['service']->sendTestEmail(
            $params,
            new TestSendData('user@example.com', 'emailAccount', 'ea-oauth-1', null)
        );
    }

    public function testSendTestEmailAllowsLegitimateOwnerChangingHostWithNewPassword(): void
    {
        $h = $this->createSendServiceHarness('user-1', isEffectiveAdmin: false);

        $ownAccount = $this->createMock(EmailAccount::class);
        $ownAccount->method('getAssignedUser')->willReturn(Link::create('user-1'));
        $ownAccount->method('getSmtpHandlerClassName')->willReturn(null);
        $ownAccount->method('getSmtpHost')->willReturn('smtp.old-provider.com');

        $h['acl']->method('checkScope')->with(EmailAccount::ENTITY_TYPE)->willReturn(true);
        $h['acl']->method('checkEntityEdit')->with($ownAccount)->willReturn(true);
        $h['entityManager']->method('getEntityById')
            ->with(EmailAccount::ENTITY_TYPE, 'ea-1')
            ->willReturn($ownAccount);

        $this->mockNewEmailRepo($h['entityManager']);

        $sender = $this->createMock(Sender::class);
        $sender->expects($this->once())->method('send');

        $h['emailSender']->expects($this->once())
            ->method('withSmtpParams')
            ->with($this->callback(static fn (SmtpParams $p): bool =>
                $p->getServer() === 'smtp.new-provider.com' && $p->getPassword() === 'new-password'
            ))
            ->willReturn($sender);

        $params = SmtpParams::create('smtp.new-provider.com', 587)
            ->withAuth(true)
            ->withPassword('new-password');

        $h['service']->sendTestEmail(
            $params,
            new TestSendData('user@example.com', 'emailAccount', 'ea-1', null)
        );
    }

    public function testSendTestEmailAllowsLegitimateAdminInboundEmailAndSystem(): void
    {
        // Admin InboundEmail with OAuth handler and matching host
        $h1 = $this->createSendServiceHarness('admin-1', isEffectiveAdmin: true);

        $inboundEmail = $this->createMock(InboundEmail::class);
        $inboundEmail->method('getSmtpHandlerClassName')->willReturn(stdClass::class);
        $inboundEmail->method('getSmtpHost')->willReturn('smtp.office365.com');

        $h1['entityManager']->method('getEntityById')
            ->with(InboundEmail::ENTITY_TYPE, 'ie-1')
            ->willReturn($inboundEmail);

        $this->mockNewEmailRepo($h1['entityManager']);

        $handledParams = SmtpParams::create('smtp.office365.com', 587)->withAuth(true)->withPassword('oauth-token');
        $h1['handlerProcessor']->expects($this->once())
            ->method('handle')
            ->with(stdClass::class, $this->isInstanceOf(SmtpParams::class), 'ie-1')
            ->willReturn($handledParams);

        $sender1 = $this->createMock(Sender::class);
        $sender1->expects($this->once())->method('send');
        $h1['emailSender']->expects($this->once())->method('withSmtpParams')->with($handledParams)->willReturn($sender1);

        $h1['service']->sendTestEmail(
            SmtpParams::create('smtp.office365.com', 587)->withAuth(true)->withPassword('dummy'),
            new TestSendData('admin@example.com', 'inboundEmail', 'ie-1', null)
        );

        // Admin system test email with stored password and matching host
        $h2 = $this->createSendServiceHarness('admin-1', isEffectiveAdmin: true);
        $h2['config']->method('get')->willReturnMap([
            ['smtpServer', null, 'smtp.system.com'],
            ['smtpPassword', null, 'sys-secret'],
        ]);
        $this->mockNewEmailRepo($h2['entityManager']);

        $sender2 = $this->createMock(Sender::class);
        $sender2->expects($this->once())->method('send');
        $h2['emailSender']->expects($this->once())
            ->method('withSmtpParams')
            ->with($this->callback(static fn (SmtpParams $p): bool =>
                $p->getServer() === 'smtp.system.com' && $p->getPassword() === 'sys-secret'
            ))
            ->willReturn($sender2);

        $h2['service']->sendTestEmail(
            SmtpParams::create('smtp.system.com', 587)->withAuth(true)->withPassword(null),
            new TestSendData('admin@example.com', 'system', null, null)
        );
    }

    // -------------------------------------------------------------------------
    // Fix 2: PostSendTest — Portal Check, Strict Type Validation, Port/Email
    // -------------------------------------------------------------------------

    /**
     * @return array{
     *     action: PostSendTest,
     *     sendService: SendService&MockObject,
     *     acl: Acl&MockObject,
     *     hostCheck: HostCheck&MockObject,
     *     addressUtil: AddressUtil&MockObject,
     *     user: User&MockObject,
     * }
     */
    private function createPostSendTestHarness(bool $isPortal = false, bool $hasEmailScope = true): array
    {
        $sendService = $this->createMock(SendService::class);
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(Email::ENTITY_TYPE)->willReturn($hasEmailScope);

        $hostCheck = $this->createMock(HostCheck::class);
        $hostCheck->method('isHostAndNotInternal')->willReturn(true);

        $addressUtil = $this->createMock(AddressUtil::class);
        $addressUtil->method('isAllowedAddress')->willReturn(false);

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn($isPortal);

        $action = new PostSendTest($sendService, $acl, $hostCheck, $addressUtil, $user);

        return [
            'action' => $action,
            'sendService' => $sendService,
            'acl' => $acl,
            'hostCheck' => $hostCheck,
            'addressUtil' => $addressUtil,
            'user' => $user,
        ];
    }

    public function testPostSendTestRejectsPortalUser(): void
    {
        $h = $this->createPostSendTestHarness(isPortal: true, hasEmailScope: true);
        $h['sendService']->expects($this->never())->method('sendTestEmail');

        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn((object) [
            'server' => 'smtp.example.com',
            'port' => 587,
            'emailAddress' => 'portal@example.com',
            'auth' => false,
        ]);

        $this->expectException(Forbidden::class);

        $h['action']->process($request);
    }

    public function testPostSendTestRejectsInvalidOptionalFieldTypesWithBadRequest(): void
    {
        $invalidFieldCases = [
            ['type', 123],
            ['type', ['emailAccount']],
            ['id', 456],
            ['id', (object) ['x' => 1]],
            ['username', ['user']],
            ['password', 999],
            ['authMechanism', true],
            ['security', ['TLS']],
            ['userId', 100],
            ['fromAddress', ['a@b.com']],
            ['fromName', false],
            ['auth', 'true'],
            ['auth', 1],
            ['auth', []],
        ];

        foreach ($invalidFieldCases as [$field, $badValue]) {
            $h = $this->createPostSendTestHarness(isPortal: false, hasEmailScope: true);
            $h['sendService']->expects($this->never())->method('sendTestEmail');

            $body = (object) [
                'server' => 'smtp.example.com',
                'port' => 587,
                'emailAddress' => 'test@example.com',
                'auth' => true,
            ];
            $body->$field = $badValue;

            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn($body);

            $caughtBadRequest = false;

            try {
                $h['action']->process($request);
            } catch (BadRequest) {
                $caughtBadRequest = true;
            }

            $this->assertTrue(
                $caughtBadRequest,
                "Invalid type for optional field `{$field}` must throw BadRequest (not TypeError)."
            );
        }
    }

    public function testPostSendTestAllowsNullAuthWithoutTypeError(): void
    {
        $h = $this->createPostSendTestHarness(isPortal: false, hasEmailScope: true);

        $h['sendService']->expects($this->once())
            ->method('sendTestEmail')
            ->with(
                $this->callback(static fn (SmtpParams $p): bool =>
                    $p->getServer() === 'smtp.example.com' &&
                    $p->getPort() === 587 &&
                    $p->useAuth() === false
                ),
                $this->callback(static fn (TestSendData $d): bool =>
                    $d->getEmailAddress() === 'test@example.com'
                )
            );

        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn((object) [
            'server' => 'smtp.example.com',
            'port' => 587,
            'emailAddress' => 'test@example.com',
        ]);

        $response = $h['action']->process($request);
        $this->assertSame('true', (string) $response->getBody());
    }

    public function testPostSendTestValidatesServerPortAndEmailAddress(): void
    {
        $invalidBodies = [
            'empty server' => (object) ['server' => '', 'port' => 587, 'emailAddress' => 'a@example.com'],
            'whitespace server' => (object) ['server' => '   ', 'port' => 587, 'emailAddress' => 'a@example.com'],
            'port zero' => (object) ['server' => 'smtp.example.com', 'port' => 0, 'emailAddress' => 'a@example.com'],
            'negative port' => (object) ['server' => 'smtp.example.com', 'port' => -25, 'emailAddress' => 'a@example.com'],
            'port > 65535' => (object) ['server' => 'smtp.example.com', 'port' => 65536, 'emailAddress' => 'a@example.com'],
            'invalid email' => (object) ['server' => 'smtp.example.com', 'port' => 587, 'emailAddress' => 'not-an-email'],
        ];

        foreach ($invalidBodies as $label => $body) {
            $h = $this->createPostSendTestHarness(isPortal: false, hasEmailScope: true);
            $h['sendService']->expects($this->never())->method('sendTestEmail');

            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn($body);

            $caught = false;

            try {
                $h['action']->process($request);
            } catch (BadRequest) {
                $caught = true;
            }

            $this->assertTrue($caught, "Expected BadRequest for case: {$label}");
        }

        // Valid boundary ports 1 and 65535 succeed
        foreach ([1, 65535] as $validPort) {
            $h = $this->createPostSendTestHarness(isPortal: false, hasEmailScope: true);
            $h['sendService']->expects($this->once())->method('sendTestEmail');

            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn((object) [
                'server' => 'smtp.example.com',
                'port' => $validPort,
                'emailAddress' => 'ok@example.com',
                'auth' => false,
            ]);

            $h['action']->process($request);
        }
    }

    // -------------------------------------------------------------------------
    // Fix 3: SendService::send() — Parent Repository Guard & CaseObj Read ACL
    // -------------------------------------------------------------------------

    /**
     * @param array{
     *     service: SendService,
     *     user: User&MockObject,
     *     entityManager: EntityManager&MockObject,
     *     fieldValidationManager: FieldValidationManager&MockObject,
     *     emailSender: EmailSender&MockObject,
     *     streamService: StreamService&MockObject,
     *     config: Config&MockObject,
     *     log: Log&MockObject,
     *     acl: Acl&MockObject,
     *     accountProvider: SendingAccountProvider&MockObject,
     *     personalAccountService: PersonalAccountService&MockObject,
     *     groupAccountService: GroupAccountService&MockObject,
     *     handlerProcessor: HandlerProcessor&MockObject,
     *     personalAccountFactory: PersonalAccountFactory&MockObject,
     *     groupAccountFactory: GroupAccountFactory&MockObject,
     *     configDataProvider: ConfigDataProvider&MockObject,
     *     groupFolderApplier: GroupFolderApplier&MockObject,
     * } $h
     */
    private function configureSendCommonMocks(
        array $h,
        ?SenderParams &$capturedParams,
    ): Email&MockObject {
        $h['fieldValidationManager']->method('check')->willReturn(true);
        $h['configDataProvider']->method('isSystemOutboundAddressShared')->willReturn(true);
        $h['configDataProvider']->method('getSystemOutboundAddress')->willReturn('system@example.com');
        $h['config']->method('get')->willReturn('System');

        $relation = $this->createMock(RDBRelation::class);
        $relation->method('find')->willReturn(new EntityCollection([]));
        $h['entityManager']->method('getRelation')->willReturn($relation);

        $h['accountProvider']->method('getPersonal')->willReturn(null);
        $h['accountProvider']->method('getShared')->willReturn(null);
        $h['accountProvider']->method('getGroup')->willReturn(null);

        $sender = $this->createMock(Sender::class);
        $sender->method('withParams')->willReturnCallback(
            static function (SenderParams $params) use (&$capturedParams, $sender): Sender {
                $capturedParams = $params;

                return $sender;
            }
        );
        $sender->expects($this->once())->method('send');

        $h['emailSender']->method('create')->willReturn($sender);

        $email = $this->createMock(Email::class);
        $email->method('getStatus')->willReturn(Email::STATUS_SENDING);
        $email->method('getFromAddress')->willReturn('system@example.com');
        $email->method('getToAddressList')->willReturn(['recipient@example.com']);
        $email->method('getCcAddressList')->willReturn([]);
        $email->method('getBccAddressList')->willReturn([]);
        $email->method('getReplied')->willReturn(null);
        $email->method('getId')->willReturn('email-1');

        return $email;
    }

    public function testSendSkipsParentLookupWhenParentTypeHasNoRepository(): void
    {
        $h = $this->createSendServiceHarness('user-1', isEffectiveAdmin: false);
        $capturedParams = null;
        $email = $this->configureSendCommonMocks($h, $capturedParams);

        $email->method('getParentType')->willReturn('NonExistentEntityType');
        $email->method('getParentId')->willReturn('bad-parent-id');

        $h['entityManager']->expects($this->once())
            ->method('hasRepository')
            ->with('NonExistentEntityType')
            ->willReturn(false);

        $h['entityManager']->expects($this->never())->method('getEntityById');
        $h['streamService']->expects($this->never())->method('noteEmailSent');

        $h['service']->send($email, $h['user']);

        $this->assertInstanceOf(SenderParams::class, $capturedParams);
        $this->assertNull($capturedParams->getReplyToAddress());
    }

    public function testSendSkipsCaseReplyToWhenCurrentNonAdminUserCannotReadCase(): void
    {
        $h = $this->createSendServiceHarness('user-1', isEffectiveAdmin: false);
        $capturedParams = null;
        $email = $this->configureSendCommonMocks($h, $capturedParams);

        $email->method('getParentType')->willReturn(CaseObj::ENTITY_TYPE);
        $email->method('getParentId')->willReturn('secret-case-1');

        $case = $this->createMock(CaseObj::class);
        $case->method('getInboundEmailId')->willReturn('secret-ie-1');

        $h['entityManager']->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $h['entityManager']->method('getEntityById')
            ->with(CaseObj::ENTITY_TYPE, 'secret-case-1')
            ->willReturn($case);

        $h['acl']->expects($this->once())
            ->method('tryCheck')
            ->with($case, Table::ACTION_READ)
            ->willReturn(false);

        $h['entityManager']->expects($this->never())->method('getRDBRepositoryByClass');
        $h['streamService']->expects($this->never())->method('noteEmailSent');

        $h['service']->send($email, $h['user']);

        $this->assertInstanceOf(SenderParams::class, $capturedParams);
        $this->assertNull($capturedParams->getReplyToAddress());
    }

    public function testSendTestEmailTreatsEmptyStringSmtpHandlerAsAbsentAndAllowsExplicitPasswordHostChange(): void
    {
        $h = $this->createSendServiceHarness('user-1', isEffectiveAdmin: false);

        $emailAccount = $this->createMock(EmailAccount::class);
        $emailAccount->method('getAssignedUser')->willReturn(Link::create('user-1'));
        $emailAccount->method('getSmtpHandlerClassName')->willReturn('');
        $emailAccount->method('getSmtpHost')->willReturn('old-smtp.example.com');

        $h['acl']->method('checkScope')->with(EmailAccount::ENTITY_TYPE)->willReturn(true);
        $h['acl']->method('checkEntityEdit')->with($emailAccount)->willReturn(true);
        $h['entityManager']->method('getEntityById')->with(EmailAccount::ENTITY_TYPE, 'ea-empty-handler')->willReturn($emailAccount);

        $emailEntity = $this->createMock(Email::class);
        $emailEntity->method('setSubject')->willReturnSelf();
        $emailEntity->method('setBody')->willReturnSelf();
        $emailEntity->method('setIsHtml')->willReturnSelf();
        $emailEntity->method('addToAddress')->willReturnSelf();

        /** @var RDBRepository<Email>&MockObject $emailRepo */
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($emailEntity);
        $h['entityManager']->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);

        $h['handlerProcessor']->expects($this->never())->method('handle');
        $sender = $this->createMock(Sender::class);
        $sender->expects($this->once())->method('send')->with($emailEntity);
        $h['emailSender']->expects($this->once())
            ->method('withSmtpParams')
            ->with($this->callback(static fn (SmtpParams $p): bool =>
                $p->getServer() === 'new-smtp.example.com' &&
                $p->getPassword() === 'explicit-new-password'
            ))
            ->willReturn($sender);

        $params = SmtpParams::create('new-smtp.example.com', 587)
            ->withAuth(true)
            ->withUsername('me@example.com')
            ->withPassword('explicit-new-password');

        $h['service']->sendTestEmail($params, new TestSendData('dest@example.com', 'emailAccount', 'ea-empty-handler', null));
    }

    public function testSendAppliesCaseReplyToWhenUserHasReadAccessOrIsAdmin(): void
    {
        // Case A: regular user with checkEntityRead === true
        $h1 = $this->createSendServiceHarness('user-1', isEffectiveAdmin: false);
        $captured1 = null;
        $email1 = $this->configureSendCommonMocks($h1, $captured1);
        $email1->method('getParentType')->willReturn(CaseObj::ENTITY_TYPE);
        $email1->method('getParentId')->willReturn('case-1');

        $case1 = $this->createMock(CaseObj::class);
        $case1->method('getInboundEmailId')->willReturn('ie-1');

        $ie1 = $this->createMock(InboundEmail::class);
        $ie1->method('getReplyToAddress')->willReturn('support-reply@example.com');

        /** @var RDBRepository<InboundEmail>&MockObject $ieRepo1 */
        $ieRepo1 = $this->createMock(RDBRepository::class);
        $ieRepo1->method('getById')->with('ie-1')->willReturn($ie1);

        $h1['entityManager']->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $h1['entityManager']->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case1);
        $h1['entityManager']->method('getRDBRepositoryByClass')->with(InboundEmail::class)->willReturn($ieRepo1);
        $h1['acl']->method('tryCheck')->with($case1, Table::ACTION_READ)->willReturn(true);

        $h1['service']->send($email1, $h1['user']);

        $this->assertInstanceOf(SenderParams::class, $captured1);
        $this->assertSame('support-reply@example.com', $captured1->getReplyToAddress());

        // Case B: effective admin bypasses tryCheck
        $h2 = $this->createSendServiceHarness('admin-1', isEffectiveAdmin: true);
        $captured2 = null;
        $email2 = $this->configureSendCommonMocks($h2, $captured2);
        $email2->method('getParentType')->willReturn(CaseObj::ENTITY_TYPE);
        $email2->method('getParentId')->willReturn('case-2');

        $case2 = $this->createMock(CaseObj::class);
        $case2->method('getInboundEmailId')->willReturn('ie-2');

        $ie2 = $this->createMock(InboundEmail::class);
        $ie2->method('getReplyToAddress')->willReturn('admin-reply@example.com');

        /** @var RDBRepository<InboundEmail>&MockObject $ieRepo2 */
        $ieRepo2 = $this->createMock(RDBRepository::class);
        $ieRepo2->method('getById')->with('ie-2')->willReturn($ie2);

        $h2['entityManager']->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $h2['entityManager']->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-2')->willReturn($case2);
        $h2['entityManager']->method('getRDBRepositoryByClass')->with(InboundEmail::class)->willReturn($ieRepo2);
        $h2['acl']->expects($this->never())->method('tryCheck');

        $h2['service']->send($email2, $h2['user']);

        $this->assertInstanceOf(SenderParams::class, $captured2);
        $this->assertSame('admin-reply@example.com', $captured2->getReplyToAddress());
    }

    // -------------------------------------------------------------------------
    // Fix 4: PostUsers — Route Param, Portal Check, Deduplication, Batch Limit, Active User
    // -------------------------------------------------------------------------

    /**
     * @return array{
     *     action: PostUsers,
     *     entityProvider: EntityProvider&MockObject,
     *     acl: Acl&MockObject,
     *     entityManager: EntityManager&MockObject,
     *     userEnabledChecker: UserEnabledChecker&MockObject,
     *     user: User&MockObject,
     * }
     */
    private function createPostUsersHarness(string $currentUserId = 'user-1', bool $isPortal = false): array
    {
        $entityProvider = $this->createMock(EntityProvider::class);
        $acl = $this->createMock(Acl::class);
        $entityManager = $this->createMock(EntityManager::class);
        $userEnabledChecker = $this->createMock(UserEnabledChecker::class);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($currentUserId);
        $user->method('getName')->willReturn('Current User');
        $user->method('isPortal')->willReturn($isPortal);

        $action = new PostUsers(
            $entityProvider,
            $acl,
            $entityManager,
            $userEnabledChecker,
            $user,
        );

        return [
            'action' => $action,
            'entityProvider' => $entityProvider,
            'acl' => $acl,
            'entityManager' => $entityManager,
            'userEnabledChecker' => $userEnabledChecker,
            'user' => $user,
        ];
    }

    public function testPostUsersRejectsMissingOrBlankRouteIdWithBadRequest(): void
    {
        foreach ([null, '', '   '] as $badRouteId) {
            $h = $this->createPostUsersHarness();
            $h['entityProvider']->expects($this->never())->method('getByClass');

            $request = $this->createMock(Request::class);
            $request->method('getRouteParam')->with('id')->willReturn($badRouteId);
            $request->method('getParsedBody')->willReturn((object) ['ids' => ['u-2']]);

            $caught = false;

            try {
                $h['action']->process($request);
            } catch (BadRequest) {
                $caught = true;
            }

            $this->assertTrue(
                $caught,
                'Missing/blank route param `id` must throw BadRequest (not RuntimeException): ' . var_export($badRouteId, true)
            );
        }
    }

    public function testPostUsersRejectsPortalUser(): void
    {
        $h = $this->createPostUsersHarness('portal-1', isPortal: true);
        $h['entityProvider']->expects($this->never())->method('getByClass');

        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->with('id')->willReturn('email-1');
        $request->method('getParsedBody')->willReturn((object) ['ids' => ['u-2']]);

        $this->expectException(Forbidden::class);

        $h['action']->process($request);
    }

    public function testPostUsersValidatesIdsPayloadAndRejectsEmptyOrMalformedInputs(): void
    {
        $badPayloads = [
            'empty body' => (object) [],
            'empty ids list' => (object) ['ids' => []],
            'non-array ids string' => (object) ['ids' => 'u-2'],
            'non-array ids int' => (object) ['ids' => 123],
            'associative ids' => (object) ['ids' => ['k' => 'u-2']],
            'non-zero-indexed list' => (object) ['ids' => [1 => 'u-2']],
            'empty string id' => (object) ['id' => ''],
            'whitespace id' => (object) ['id' => '   '],
            'non-string id' => (object) ['id' => 123],
            'empty string in ids' => (object) ['ids' => ['u-2', '']],
            'whitespace in ids' => (object) ['ids' => ['u-2', '   ']],
            'non-string in ids' => (object) ['ids' => ['u-2', 42]],
        ];

        foreach ($badPayloads as $label => $payload) {
            $h = $this->createPostUsersHarness();

            $email = $this->createMock(Email::class);
            $h['entityProvider']->method('getByClass')->with(Email::class, 'email-1')->willReturn($email);
            $h['acl']->method('checkEntityEdit')->with($email)->willReturn(true);

            $request = $this->createMock(Request::class);
            $request->method('getRouteParam')->with('id')->willReturn('email-1');
            $request->method('getParsedBody')->willReturn($payload);

            $caught = false;

            try {
                $h['action']->process($request);
            } catch (BadRequest) {
                $caught = true;
            }

            $this->assertTrue($caught, "Expected BadRequest for PostUsers payload: {$label}");
        }
    }

    public function testPostUsersEnforcesBatchLimitOf100(): void
    {
        $ids101 = [];
        for ($i = 1; $i <= 101; $i++) {
            $ids101[] = "user-{$i}";
        }

        $h1 = $this->createPostUsersHarness();
        $email1 = $this->createMock(Email::class);
        $h1['entityProvider']->method('getByClass')->willReturn($email1);
        $h1['acl']->method('checkEntityEdit')->willReturn(true);

        $request1 = $this->createMock(Request::class);
        $request1->method('getRouteParam')->with('id')->willReturn('email-1');
        $request1->method('getParsedBody')->willReturn((object) ['ids' => $ids101]);

        $caught1 = false;

        try {
            $h1['action']->process($request1);
        } catch (BadRequest) {
            $caught1 = true;
        }

        $this->assertTrue($caught1, '101 IDs in `ids` must throw BadRequest.');

        // 100 in `ids` + 1 distinct in `id` = 101 total -> BadRequest
        $ids100 = array_slice($ids101, 0, 100);

        $h2 = $this->createPostUsersHarness();
        $email2 = $this->createMock(Email::class);
        $h2['entityProvider']->method('getByClass')->willReturn($email2);
        $h2['acl']->method('checkEntityEdit')->willReturn(true);

        $request2 = $this->createMock(Request::class);
        $request2->method('getRouteParam')->with('id')->willReturn('email-1');
        $request2->method('getParsedBody')->willReturn((object) [
            'id' => 'extra-user-101',
            'ids' => $ids100,
        ]);

        $caught2 = false;

        try {
            $h2['action']->process($request2);
        } catch (BadRequest) {
            $caught2 = true;
        }

        $this->assertTrue($caught2, '100 IDs in `ids` + 1 distinct `id` (101 total) must throw BadRequest.');
    }

    public function testPostUsersDeduplicatesAndTrimsForeignIds(): void
    {
        $h = $this->createPostUsersHarness('current-1');

        $email = $this->createMock(Email::class);
        $email->method('getId')->willReturn('email-1');
        $email->method('getSubject')->willReturn('Hello');

        $h['entityProvider']->method('getByClass')->with(Email::class, 'email-1')->willReturn($email);
        $h['acl']->method('checkEntityEdit')->with($email)->willReturn(true);
        $h['acl']->method('checkAssignmentPermission')->willReturn(true);
        $h['acl']->method('checkEntityRead')->willReturn(true);
        $h['userEnabledChecker']->method('checkAssignment')->willReturn(false);

        $target1 = $this->createMock(User::class);
        $target1->method('getId')->willReturn('u-1');
        $target1->method('isRegular')->willReturn(true);
        $target1->method('isActive')->willReturn(true);

        $target2 = $this->createMock(User::class);
        $target2->method('getId')->willReturn('u-2');
        $target2->method('isRegular')->willReturn(true);
        $target2->method('isActive')->willReturn(true);

        $collection = new EntityCollection([$target1, $target2], User::ENTITY_TYPE);

        /** @var RDBSelectBuilder<User>&MockObject $selectBuilder */
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('find')->willReturn($collection);

        /** @var RDBRepository<User>&MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => ['u-1', 'u-2']])
            ->willReturn($selectBuilder);

        $h['entityManager']->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);

        $relation = $this->createMock(RDBRelation::class);
        $relation->method('isRelated')->willReturn(false);
        $relation->expects($this->exactly(2))->method('relate');

        $h['entityManager']->method('getRelation')
            ->with($email, 'users')
            ->willReturn($relation);

        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->with('id')->willReturn('email-1');
        $request->method('getParsedBody')->willReturn((object) [
            'id' => ' u-1 ',
            'ids' => ['u-1', ' u-2 ', 'u-2'],
        ]);

        $response = $h['action']->process($request);
        $this->assertSame('true', (string) $response->getBody());
    }

    public function testPostUsersAllowsExactBatchLimitOf100(): void
    {
        $h = $this->createPostUsersHarness('current-1');

        $email = $this->createMock(Email::class);
        $email->method('getId')->willReturn('email-1');
        $email->method('getSubject')->willReturn('Batch');

        $h['entityProvider']->method('getByClass')->with(Email::class, 'email-1')->willReturn($email);
        $h['acl']->method('checkEntityEdit')->with($email)->willReturn(true);
        $h['acl']->method('checkAssignmentPermission')->willReturn(true);
        $h['acl']->method('checkEntityRead')->willReturn(true);
        $h['userEnabledChecker']->method('checkAssignment')->willReturn(false);

        $ids = [];
        $users = [];

        for ($i = 1; $i <= PostUsers::MAX_BATCH_SIZE; $i++) {
            $uid = "u-{$i}";
            $ids[] = $uid;

            $u = $this->createMock(User::class);
            $u->method('getId')->willReturn($uid);
            $u->method('isRegular')->willReturn(true);
            $u->method('isActive')->willReturn(true);
            $users[] = $u;
        }

        $collection = new EntityCollection($users, User::ENTITY_TYPE);

        /** @var RDBSelectBuilder<User>&MockObject $selectBuilder */
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('find')->willReturn($collection);

        /** @var RDBRepository<User>&MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => $ids])
            ->willReturn($selectBuilder);

        $h['entityManager']->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);

        $relation = $this->createMock(RDBRelation::class);
        $relation->method('isRelated')->willReturn(false);
        $relation->expects($this->exactly(PostUsers::MAX_BATCH_SIZE))->method('relate');

        $h['entityManager']->method('getRelation')
            ->with($email, 'users')
            ->willReturn($relation);

        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->with('id')->willReturn('email-1');
        $request->method('getParsedBody')->willReturn((object) ['ids' => $ids]);

        $response = $h['action']->process($request);
        $this->assertSame('true', (string) $response->getBody());
    }

    public function testPostUsersRejectsInactiveTargetUser(): void
    {
        $h = $this->createPostUsersHarness('current-1');

        $email = $this->createMock(Email::class);
        $h['entityProvider']->method('getByClass')->with(Email::class, 'email-1')->willReturn($email);
        $h['acl']->method('checkEntityEdit')->with($email)->willReturn(true);
        $h['acl']->method('checkAssignmentPermission')->willReturn(true);
        $h['acl']->method('checkEntityRead')->willReturn(true);

        $inactiveUser = $this->createMock(User::class);
        $inactiveUser->method('getId')->willReturn('u-inactive');
        $inactiveUser->method('isRegular')->willReturn(true);
        $inactiveUser->method('isAdmin')->willReturn(false);
        $inactiveUser->method('isActive')->willReturn(false);

        $collection = new EntityCollection([$inactiveUser], User::ENTITY_TYPE);

        /** @var RDBSelectBuilder<User>&MockObject $selectBuilder */
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('find')->willReturn($collection);

        /** @var RDBRepository<User>&MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->with([Attribute::ID => ['u-inactive']])->willReturn($selectBuilder);

        $h['entityManager']->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->never())->method('relate');

        $h['entityManager']->method('getRelation')
            ->with($email, 'users')
            ->willReturn($relation);

        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->with('id')->willReturn('email-1');
        $request->method('getParsedBody')->willReturn((object) ['ids' => ['u-inactive']]);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('User is not active.');

        $h['action']->process($request);
    }

    public function testSendTreatsParentWithNotImplementedAclAsUnreadableWithoutCrashing(): void
    {
        $h = $this->createSendServiceHarness('user-1', isEffectiveAdmin: false);
        $capturedParams = null;
        $email = $this->configureSendCommonMocks($h, $capturedParams);

        $email->method('getParentType')->willReturn('NextNumber');
        $email->method('getParentId')->willReturn('nn-1');

        $parent = $this->createMock(\Espo\ORM\Entity::class);

        $h['entityManager']->method('hasRepository')->with('NextNumber')->willReturn(true);
        $h['entityManager']->method('getEntityById')->with('NextNumber', 'nn-1')->willReturn($parent);

        $h['acl']->method('checkEntityRead')
            ->with($parent)
            ->willThrowException(new NotImplemented('No scope ACL for NextNumber'));
        $h['acl']->method('tryCheck')
            ->with($parent, Table::ACTION_READ)
            ->willReturn(false);

        $h['streamService']->expects($this->never())->method('noteEmailSent');

        $h['service']->send($email, $h['user']);

        $this->assertInstanceOf(SenderParams::class, $capturedParams);
    }

    public function testSendTestEmailFailsClosedWhenStoredSmtpServerIsNullOrEmptyWithHandlerOrStoredPassword(): void
    {
        // Case A: EmailAccount with OAuth2 smtpHandler and null/empty smtpHost must fail closed (Forbidden)
        $h1 = $this->createSendServiceHarness('user-1', isEffectiveAdmin: false);

        $emailAccount = $this->createMock(EmailAccount::class);
        $emailAccount->method('getAssignedUser')->willReturn(Link::create('user-1'));
        $emailAccount->method('getSmtpHandlerClassName')->willReturn(stdClass::class);
        $emailAccount->method('getSmtpHost')->willReturn(null);

        $h1['acl']->method('checkScope')->with(EmailAccount::ENTITY_TYPE)->willReturn(true);
        $h1['acl']->method('checkEntityEdit')->with($emailAccount)->willReturn(true);
        $h1['entityManager']->method('getEntityById')
            ->with(EmailAccount::ENTITY_TYPE, 'ea-empty-host')
            ->willReturn($emailAccount);
        $this->mockNewEmailRepo($h1['entityManager']);

        $h1['handlerProcessor']->expects($this->never())->method('handle');
        $h1['emailSender']->expects($this->never())->method('withSmtpParams');

        $caughtHandler = false;
        try {
            $h1['service']->sendTestEmail(
                SmtpParams::create('attacker.evil.com', 587)->withAuth(true)->withPassword('dummy'),
                new TestSendData('user@example.com', 'emailAccount', 'ea-empty-host', null),
            );
        } catch (Forbidden) {
            $caughtHandler = true;
        }
        $this->assertTrue($caughtHandler, 'Stored SMTP handler must not execute when stored smtpHost is null/empty.');

        // Case B: System config with empty smtpServer and stored smtpPassword must fail closed (Forbidden)
        $h2 = $this->createSendServiceHarness('admin-1', isEffectiveAdmin: true);
        $h2['config']->method('get')->willReturnMap([
            ['smtpServer', null, ''],
            ['smtpPassword', null, 'stored-sys-secret'],
        ]);
        $this->mockNewEmailRepo($h2['entityManager']);
        $h2['emailSender']->expects($this->never())->method('withSmtpParams');

        $caughtSystem = false;
        try {
            $h2['service']->sendTestEmail(
                SmtpParams::create('attacker.evil.com', 587)->withAuth(true)->withPassword(null),
                new TestSendData('admin@example.com', 'system', null, null),
            );
        } catch (Forbidden) {
            $caughtSystem = true;
        }
        $this->assertTrue($caughtSystem, 'Stored system SMTP password must not be sent when stored smtpServer is empty.');
    }
}
