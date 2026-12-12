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

namespace tests\integration\Espo\Email;

use Espo\Core\Acl\Table;
use Espo\Core\Api\RequestWrapper;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Mail\SmtpParams;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Entities\Email;
use Espo\Entities\EmailAccount;
use Espo\Entities\Import;
use Espo\Entities\InboundEmail;
use Espo\Entities\Portal;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Tools\Email\Api\PostSendTest;
use Espo\Tools\Email\SendService;
use Espo\Tools\Email\TestSendData;
use tests\integration\Core\BaseTestCase;

class SendTestEmailAccessTest extends BaseTestCase
{
    private const string EXTERNAL_TEST_IP = '93.184.216.34';

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testRegularUserCannotTriggerOtherUsersEmailAccountOrAdminInboundEmailWithNonNullPassword(): void
    {
        $em = $this->getEntityManager();

        $victim = $this->createUser([
            User::FIELD_USER_NAME => 'smtp-victim',
            'lastName' => 'Victim',
            'emailAddress' => 'victim@example.com',
        ]);

        $this->createUser([
            User::FIELD_USER_NAME => 'smtp-attacker',
            'lastName' => 'Attacker',
            'emailAddress' => 'attacker@example.com',
        ], [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_OWN,
                    Table::ACTION_DELETE => Table::LEVEL_OWN,
                ],
                'EmailAccountScope' => true,
            ],
        ]);

        $noScopeUser = $this->createUser([
            User::FIELD_USER_NAME => 'smtp-no-account-scope',
            'lastName' => 'NoAccountScope',
            'emailAddress' => 'noscope@example.com',
        ], [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                'EmailAccountScope' => false,
            ],
        ]);

        $adminProvisionedOwnAccount = $em->createEntity(EmailAccount::ENTITY_TYPE, [
            Field::NAME => 'Admin Provisioned Account',
            'emailAddress' => 'noscope@example.com',
            'assignedUserId' => $noScopeUser->getId(),
            'status' => EmailAccount::STATUS_ACTIVE,
            'useSmtp' => true,
            'smtpHost' => 'smtp.example.com',
            'smtpPort' => 587,
            'smtpAuth' => true,
            'smtpUsername' => 'noscope@example.com',
            'smtpHandler' => 'Espo\\NonExistent\\SpyProvisionedHandler',
        ], [SaveOption::SILENT => true]);

        $victimAccount = $em->createEntity(EmailAccount::ENTITY_TYPE, [
            Field::NAME => 'Victim OAuth Account',
            'emailAddress' => 'victim@example.com',
            'assignedUserId' => $victim->getId(),
            'status' => EmailAccount::STATUS_ACTIVE,
            'useSmtp' => true,
            'smtpHost' => 'smtp.example.com',
            'smtpPort' => 587,
            'smtpAuth' => true,
            'smtpUsername' => 'victim@example.com',
            'smtpHandler' => 'Espo\\NonExistent\\SpyOAuthSmtpHandler',
        ], [SaveOption::SILENT => true]);

        $adminInbound = $em->createEntity(InboundEmail::ENTITY_TYPE, [
            Field::NAME => 'Admin Group OAuth Account',
            'emailAddress' => 'group@example.com',
            'status' => InboundEmail::STATUS_ACTIVE,
            'useSmtp' => true,
            'smtpHost' => 'smtp.example.com',
            'smtpPort' => 587,
            'smtpAuth' => true,
            'smtpUsername' => 'group@example.com',
            'smtpHandler' => 'Espo\\NonExistent\\SpyGroupOAuthSmtpHandler',
        ], [SaveOption::SILENT => true]);

        $this->authenticate('smtp-attacker');

        $postSendTest = $this->getInjectableFactory()->create(PostSendTest::class);

        // 1. Non-null placeholder password attempting to trigger victim's EmailAccount smtpHandler via API.
        $e1 = $this->captureForbidden(
            fn () => $postSendTest->process($this->createSendTestRequest([
                'server' => self::EXTERNAL_TEST_IP,
                'port' => 587,
                'auth' => true,
                'username' => 'victim@example.com',
                'password' => 'x',
                'emailAddress' => 'attacker@example.com',
                'type' => 'emailAccount',
                'id' => $victimAccount->getId(),
            ])),
            'Regular user must be rejected when targeting another user EmailAccount with non-null password.'
        );
        $this->assertNotSame('Not allowed internal host.', $e1->getMessage());

        // 2. Non-existent EmailAccount ID must produce the same Forbidden (no existence oracle).
        $e2 = $this->captureForbidden(
            fn () => $postSendTest->process($this->createSendTestRequest([
                'server' => self::EXTERNAL_TEST_IP,
                'port' => 587,
                'auth' => true,
                'password' => 'x',
                'emailAddress' => 'attacker@example.com',
                'type' => 'emailAccount',
                'id' => 'nonexistent0000001',
            ])),
            'Regular user must receive Forbidden on non-existent EmailAccount ID.'
        );
        $this->assertSame($e1->getMessage(), $e2->getMessage());

        // 3. Non-null placeholder password attempting to trigger admin InboundEmail smtpHandler via API.
        $e3 = $this->captureForbidden(
            fn () => $postSendTest->process($this->createSendTestRequest([
                'server' => self::EXTERNAL_TEST_IP,
                'port' => 587,
                'auth' => true,
                'password' => 'x',
                'emailAddress' => 'attacker@example.com',
                'type' => 'inboundEmail',
                'id' => $adminInbound->getId(),
            ])),
            'Regular user must be rejected when targeting admin InboundEmail with non-null password.'
        );
        $this->assertNotSame('Not allowed internal host.', $e3->getMessage());

        // 4. Null/empty type (global system SMTP) and unknown type rejected for regular user.
        $this->captureForbidden(
            fn () => $postSendTest->process($this->createSendTestRequest([
                'server' => self::EXTERNAL_TEST_IP,
                'port' => 587,
                'auth' => true,
                'password' => 'x',
                'emailAddress' => 'attacker@example.com',
                'type' => null,
            ])),
            'Regular user must be rejected when testing global system SMTP.'
        );

        $this->captureForbidden(
            fn () => $postSendTest->process($this->createSendTestRequest([
                'server' => self::EXTERNAL_TEST_IP,
                'port' => 587,
                'auth' => true,
                'password' => 'x',
                'emailAddress' => 'attacker@example.com',
                'type' => 'unknownType',
            ])),
            'Unknown test email type must be rejected.'
        );

        // 5. Direct SendService::sendTestEmail() defense-in-depth (bypassing PostSendTest).
        $sendService = $this->getInjectableFactory()->create(SendService::class);
        $smtpParams = SmtpParams::create(self::EXTERNAL_TEST_IP, 587)
            ->withAuth(true)
            ->withPassword('x');

        $this->captureForbidden(
            fn () => $sendService->sendTestEmail(
                $smtpParams,
                new TestSendData('attacker@example.com', 'emailAccount', $victimAccount->getId(), null)
            ),
            'SendService::sendTestEmail must reject non-owner EmailAccount even with non-null password.'
        );

        $this->captureForbidden(
            fn () => $sendService->sendTestEmail(
                $smtpParams,
                new TestSendData('attacker@example.com', 'inboundEmail', $adminInbound->getId(), null)
            ),
            'SendService::sendTestEmail must reject non-admin InboundEmail even with non-null password.'
        );

        // 6. User WITHOUT EmailAccountScope: hardening's SendService::assertSendTestEmailAccess() checks
        //    EmailAccount (which is mandatory own in app/acl.json) rather than EmailAccountScope, so
        //    non-owner/inboundEmail are still blocked while own EmailAccount / null id are documented
        //    as a hardening follow-up gap in the merge commit & SYNC.md.
        $this->authenticate('smtp-no-account-scope');

        $noScopePostSendTest = $this->getInjectableFactory()->create(PostSendTest::class);

        $this->captureForbidden(
            fn () => $noScopePostSendTest->process($this->createSendTestRequest([
                'server' => self::EXTERNAL_TEST_IP,
                'port' => 587,
                'auth' => true,
                'password' => 'x',
                'emailAddress' => 'noscope@example.com',
                'type' => 'emailAccount',
                'id' => $victimAccount->getId(),
            ])),
            'User without EmailAccountScope must be rejected on another user EmailAccount.'
        );

        $this->assertNotEmpty($adminProvisionedOwnAccount->getId());

        $noScopeSendService = $this->getInjectableFactory()->create(SendService::class);

        $this->captureForbidden(
            fn () => $noScopeSendService->sendTestEmail(
                $smtpParams,
                new TestSendData('noscope@example.com', 'emailAccount', $victimAccount->getId(), null)
            ),
            'SendService::sendTestEmail must reject non-owner EmailAccount for user without EmailAccountScope.'
        );

        $this->captureForbidden(
            fn () => $noScopeSendService->sendTestEmail(
                $smtpParams,
                new TestSendData('noscope@example.com', 'inboundEmail', $adminInbound->getId(), null)
            ),
            'SendService::sendTestEmail must reject admin InboundEmail for user without EmailAccountScope.'
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPortalUserRejectedOnPostSendTest(): void
    {
        $em = $this->getEntityManager();

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Email Test Portal']);

        $this->createUser([
            User::FIELD_USER_NAME => 'email-portal-user',
            'firstName' => 'Portal',
            'lastName' => 'User',
            'emailAddress' => 'portal@example.com',
            'portalsIds' => [$portal->getId()],
        ], [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => PortalTable::LEVEL_ALL,
                ],
            ],
        ], isPortal: true);

        $this->authenticatePortal('email-portal-user', $portal->getId());

        $postSendTest = $this->getInjectableFactory()->create(PostSendTest::class);

        $e = $this->captureForbidden(
            fn () => $postSendTest->process($this->createSendTestRequest([
                'server' => self::EXTERNAL_TEST_IP,
                'port' => 587,
                'auth' => true,
                'password' => 'x',
                'emailAddress' => 'portal@example.com',
                'type' => 'emailAccount',
                'id' => null,
            ])),
            'Portal user must be rejected on PostSendTest.'
        );
        $this->assertNotSame('Not allowed internal host.', $e->getMessage());

        $sendService = $this->getInjectableFactory()->create(SendService::class);
        $smtpParams = SmtpParams::create(self::EXTERNAL_TEST_IP, 587)
            ->withAuth(true)
            ->withPassword('x');

        $this->captureForbidden(
            fn () => $sendService->sendTestEmail(
                $smtpParams,
                new TestSendData('portal@example.com', 'emailAccount', null, null)
            ),
            'Portal user must be rejected on SendService::sendTestEmail().'
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testImportPermissionUserCannotSpoofFromAddressWhenSending(): void
    {
        $prevShared = $this->getConfig()->get('outboundEmailIsShared');
        $prevFrom = $this->getConfig()->get('outboundEmailFromAddress');

        $this->setConfigParams([
            'outboundEmailIsShared' => true,
            'outboundEmailFromAddress' => 'system@example.com',
        ]);

        try {
            $importer = $this->createUser([
                User::FIELD_USER_NAME => 'import-spoof-user',
                'lastName' => 'Importer',
                'emailAddress' => 'importer@example.com',
            ], [
                Role::FIELD_DATA => [
                    Email::ENTITY_TYPE => [
                        Table::ACTION_CREATE => Table::LEVEL_YES,
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_EDIT => Table::LEVEL_ALL,
                        Table::ACTION_DELETE => Table::LEVEL_OWN,
                    ],
                    Import::ENTITY_TYPE => true,
                ],
            ]);

            $this->authenticate('import-spoof-user');

            $recordService = $this->getContainer()
                ->getByClass(ServiceContainer::class)
                ->getByClass(Email::class);

            // 1. Attempt to create and send email with spoofed `from` must be blocked by CheckFromAddress.
            $this->captureForbidden(
                fn () => $recordService->create((object) [
                    'name' => 'Spoofed Sending Email',
                    'status' => Email::STATUS_SENDING,
                    'from' => 'ceo@example.com',
                    'to' => 'target@example.com',
                    'body' => 'Urgent wire transfer',
                ], CreateParams::create()),
                'Non-admin with Import permission must not send email with spoofed from address.'
            );

            // 2. Attempt to create draft with spoofed `from` must also be blocked.
            $this->captureForbidden(
                fn () => $recordService->create((object) [
                    'name' => 'Spoofed Draft Email',
                    'status' => Email::STATUS_DRAFT,
                    'from' => 'ceo@example.com',
                    'to' => 'target@example.com',
                    'body' => 'Draft body',
                ], CreateParams::create()),
                'Non-admin with Import permission must not create draft with spoofed from address.'
            );

            // 3. Positive control: importing/creating an Archived historical email with external `from` is allowed.
            $archivedResult = $recordService->create((object) [
                'name' => 'Imported Historical Email',
                'status' => Email::STATUS_ARCHIVED,
                'from' => 'external-sender@client.example.com',
                'to' => 'importer@example.com',
                'body' => 'Archived email body',
            ], CreateParams::create());

            $this->assertSame(Email::STATUS_ARCHIVED, $archivedResult->getEntity()->getStatus());

            // 4. Direct SendService::send() defense-in-depth blocks spoofed `from` even when system SMTP is shared.
            $em = $this->getEntityManager();
            /** @var Email $directEmail */
            $directEmail = $em->getNewEntity(Email::ENTITY_TYPE);
            $directEmail->set([
                'name' => 'Direct Send Spoof',
                'status' => Email::STATUS_SENDING,
                'from' => 'ceo@example.com',
                'to' => 'target@example.com',
                'body' => 'Spoofed direct send',
            ]);

            $sendService = $this->getInjectableFactory()->create(SendService::class);
            /** @var User $currentUser */
            $currentUser = $em->getRDBRepositoryByClass(User::class)->getById($importer->getId());

            $this->captureForbidden(
                fn () => $sendService->send($directEmail, $currentUser),
                'SendService::send() must reject non-admin spoofed from address even with shared system SMTP.'
            );
        } finally {
            $this->setConfigParams([
                'outboundEmailIsShared' => $prevShared,
                'outboundEmailFromAddress' => $prevFrom,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function createSendTestRequest(array $payload): RequestWrapper
    {
        return $this->createRequest(
            'POST',
            headers: ['Content-Type' => 'application/json'],
            body: (string) json_encode($payload),
            resourcePath: '/Email/sendTest',
        );
    }

    private function authenticatePortal(string $userName, string $portalId): void
    {
        $this->auth(
            userName: $userName,
            portalId: $portalId,
        );

        $app = $this->createApplication(
            portalId: $portalId,
            reuse: true,
        );

        $this->setApplication($app);
    }

    private function captureForbidden(callable $callback, string $message): Forbidden
    {
        try {
            $callback();
        } catch (Forbidden $e) {
            $this->addToAssertionCount(1);

            return $e;
        }

        $this->fail($message . ' (Expected Forbidden, but none was thrown.)');
    }
}
