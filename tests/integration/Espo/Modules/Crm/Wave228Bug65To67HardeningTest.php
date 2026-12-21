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

namespace tests\integration\Espo\Modules\Crm;

use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseWrapper;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\DateTime as DateTimeField;
use Espo\Core\Field\LinkParent;
use Espo\Core\FieldValidation\Exceptions\ValidationError;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Mail\Sender as MailSender;
use Espo\Core\Mail\Sender\AttachmentContainer;
use Espo\Core\MassAction\Params as MassActionParams;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Utils\Client\ActionRenderer;
use Espo\Core\Utils\Client\ActionRenderer\Params as ActionRendererParams;
use Espo\Entities\Email;
use Espo\Entities\Portal;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\UniqueId;
use Espo\Entities\User;
use Espo\Modules\Crm\Business\Event\Invitations;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\EntryPoints\EventConfirmation;
use Espo\Modules\Crm\Tools\Activities\Api\GetComposeAddressList;
use Espo\Modules\Crm\Tools\Case\Service as CaseService;
use Espo\Modules\Crm\Tools\Meeting\Invitation\Invitee;
use Espo\Modules\Crm\Tools\Meeting\Invitation\Sender as InvitationSender;
use Espo\Modules\Crm\Tools\Opportunity\Service as OpportunityService;
use Espo\Tools\MassUpdate\Data as MassUpdateData;
use Espo\Tools\MassUpdate\Processor as MassUpdateProcessor;
use Espo\Tools\User\Api\PutTeamUserPosition;
use GuzzleHttp\Psr7\Response as Psr7Response;
use tests\integration\Core\BaseTestCase;

class Wave228Bug65To67HardeningTest extends BaseTestCase
{
    public function testBug65RealDbIcsAclEmptyTargetsImmutableWhereAndPostSmtpStatus(): void
    {
        $admin = $this->createUser([
            'type' => User::TYPE_ADMIN,
            'userName' => 'bug65_admin',
            'lastName' => 'OrganizerAdmin',
            'emailAddress' => 'org.admin65@example.com',
        ]);

        $restrictedUser = $this->createUser([
            'userName' => 'bug65_restricted',
            'lastName' => 'RestrictedUser',
            'emailAddress' => 'restricted65@example.com',
        ], [
            Role::FIELD_DATA => [
                Meeting::ENTITY_TYPE => [
                    'read' => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => false,
                Lead::ENTITY_TYPE => false,
                User::ENTITY_TYPE => [
                    'read' => Table::LEVEL_OWN,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Meeting::ENTITY_TYPE => [
                    'description' => [
                        'read' => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $fullReadUser = $this->createUser([
            'userName' => 'bug65_fullread',
            'lastName' => 'FullReadUser',
            'emailAddress' => 'fullread65@example.com',
        ], [
            Role::FIELD_DATA => [
                Meeting::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
                Contact::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
                Lead::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
                User::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
            ],
        ]);

        $em = $this->getEntityManager();

        $secretContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'lastName' => 'SecretClient65',
            'emailAddress' => 'vip65@secret.example',
        ]);
        $secretLead = $em->createEntity(Lead::ENTITY_TYPE, [
            'lastName' => 'HiddenLead65',
            'emailAddress' => 'lead65@secret.example',
        ]);

        $meeting = $em->createEntity(Meeting::ENTITY_TYPE, [
            'name' => 'Board Deal Review 65',
            'description' => 'CONFIDENTIAL_BOARD_NOTES_65',
            'status' => Meeting::STATUS_PLANNED,
            'dateStart' => '2030-07-01 10:00:00',
            'dateEnd' => '2030-07-01 11:00:00',
            'assignedUserId' => $admin->getId(),
            'usersIds' => [$admin->getId(), $restrictedUser->getId(), $fullReadUser->getId()],
            'contactsIds' => [$secretContact->getId()],
            'leadsIds' => [$secretLead->getId()],
        ]);

        // Set explicit RSVP statuses: admin = Accepted, fullReadUser = Accepted, restrictedUser = None.
        $meetingUsersRel = $em->getRelation($meeting, Meeting::LINK_USERS);
        $meetingUsersRel->updateColumns($admin, ['status' => Meeting::ATTENDEE_STATUS_ACCEPTED]);
        $meetingUsersRel->updateColumns($fullReadUser, ['status' => Meeting::ATTENDEE_STATUS_ACCEPTED]);
        $meetingUsersRel->updateColumns($restrictedUser, ['status' => Meeting::ATTENDEE_STATUS_NONE]);

        $this->auth('bug65_admin');
        $app = $this->createApplication();
        $realFactory = $app->getInjectableFactory();

        /** @var list<array{to: string, ics: string}> $sentEmails */
        $sentEmails = [];
        $failToAddress = null;

        $createCapturingEmailSender = function () use (&$sentEmails, &$failToAddress): EmailSender {
            $emailSender = $this->createMock(EmailSender::class);
            $emailSender->method('create')->willReturnCallback(function () use (&$sentEmails, &$failToAddress): MailSender {
                $capturedIcs = '';
                $mailSender = $this->createMock(MailSender::class);
                $mailSender->method('withoutInlineAttachments')->willReturnSelf();
                $mailSender->method('withSmtpParams')->willReturnSelf();
                $mailSender->method('withAttachments')->willReturnCallback(
                    static function (array $containers) use (&$capturedIcs, $mailSender): MailSender {
                        foreach ($containers as $c) {
                            if ($c instanceof AttachmentContainer) {
                                $capturedIcs = (string) $c->attachment->get('contents');
                            }
                        }

                        return $mailSender;
                    }
                );
                $mailSender->method('send')->willReturnCallback(
                    static function (Email $email) use (&$sentEmails, &$capturedIcs, &$failToAddress): void {
                        $to = (string) $email->get('to');
                        if ($failToAddress !== null && strcasecmp($to, $failToAddress) === 0) {
                            throw new SendingError('Simulated SMTP failure');
                        }
                        $sentEmails[] = ['to' => $to, 'ics' => $capturedIcs];
                    }
                );

                return $mailSender;
            });

            return $emailSender;
        };

        $capturingEmailSender = $createCapturingEmailSender();
        $wrapperFactory = $this->createMock(InjectableFactory::class);
        $wrapperFactory->method('create')->willReturnCallback(
            static fn (string $className): object => $realFactory->create($className)
        );
        $wrapperFactory->method('createWithBinding')->willReturnCallback(
            static function (string $className, \Espo\Core\Binding\BindingContainer $bindingContainer) use ($realFactory, $capturingEmailSender): object {
                if ($className === Invitations::class) {
                    return $realFactory->createWithBinding(
                        $className,
                        BindingContainerBuilder::create()
                            ->bindInstance(EmailSender::class, $capturingEmailSender)
                            ->build()
                    );
                }

                return $realFactory->createWithBinding($className, $bindingContainer);
            }
        );

        $sendServiceMock = $this->createMock(\Espo\Tools\Email\SendService::class);
        $sendServiceMock->method('getUserSmtpParams')->willReturn(null);

        $sender = $realFactory->createWithBinding(
            InvitationSender::class,
            BindingContainerBuilder::create()
                ->bindInstance(\Espo\Tools\Email\SendService::class, $sendServiceMock)
                ->bindInstance(InjectableFactory::class, $wrapperFactory)
                ->build()
        );

        // 1. V2: Explicit empty targets [] MUST send 0 emails and preserve Accepted statuses in DB!
        $resEmpty = $sender->sendInvitation($meeting, []);
        $this->assertSame([], $resEmpty);
        $this->assertSame([], $sentEmails);
        $this->assertSame(Meeting::ATTENDEE_STATUS_ACCEPTED, $meetingUsersRel->getColumn($admin, 'status'));
        $this->assertSame(Meeting::ATTENDEE_STATUS_ACCEPTED, $meetingUsersRel->getColumn($fullReadUser, 'status'));

        // 2. V2c + V1a + V1b: Default sendInvitation($meeting, null) MUST send ONLY to status=None
        //    (restrictedUser + contact + lead), MUST NOT re-invite or wipe Accepted admin/fullReadUser,
        //    and restrictedUser's .ics MUST redact description, Contact, Lead, and unreadable organizer!
        $resNull = $sender->sendInvitation($meeting, null);
        $sentIds = array_map(static fn ($e): string => $e->getId(), $resNull);
        $this->assertContains($restrictedUser->getId(), $sentIds);
        $this->assertNotContains($admin->getId(), $sentIds, 'BUG-65 V2c: Accepted admin must NOT be re-invited when $targets=null.');
        $this->assertNotContains($fullReadUser->getId(), $sentIds, 'BUG-65 V2c: Accepted fullReadUser must NOT be re-invited when $targets=null.');
        $this->assertSame(Meeting::ATTENDEE_STATUS_ACCEPTED, $meetingUsersRel->getColumn($admin, 'status'));
        $this->assertSame(Meeting::ATTENDEE_STATUS_ACCEPTED, $meetingUsersRel->getColumn($fullReadUser, 'status'));

        $restrictedIcs = null;
        $contactIcs = null;
        foreach ($sentEmails as $sent) {
            if ($sent['to'] === 'restricted65@example.com') {
                $restrictedIcs = $sent['ics'];
            }
            if ($sent['to'] === 'vip65@secret.example') {
                $contactIcs = $sent['ics'];
            }
        }
        $this->assertNotNull($restrictedIcs);
        $this->assertStringNotContainsString('CONFIDENTIAL_BOARD_NOTES_65', $restrictedIcs, 'BUG-65 V1a: Real-DB .ics must redact forbidden Meeting.description.');
        $this->assertStringNotContainsString('vip65@secret.example', $restrictedIcs, 'BUG-65 V1b: Real-DB .ics must redact forbidden Contact.');
        $this->assertStringNotContainsString('lead65@secret.example', $restrictedIcs, 'BUG-65 V1b: Real-DB .ics must redact forbidden Lead.');
        $this->assertStringNotContainsString('org.admin65@example.com', $restrictedIcs, 'BUG-65: Real-DB .ics must redact unreadable organizer.');
        $this->assertStringContainsString('restricted65@example.com', $restrictedIcs);

        $this->assertNotNull($contactIcs);
        $this->assertStringNotContainsString('CONFIDENTIAL_BOARD_NOTES_65', $contactIcs, 'BUG-65: External Contact .ics must redact internal description.');

        // 3. V3a + full-read BC control: Partial SMTP SendingError keeps failed fullReadUser as Accepted
        //    while resetting succeeded admin; full-read user receives full description when SMTP succeeds!
        $sentEmails = [];
        $failToAddress = 'fullread65@example.com';
        $resPartial = $sender->sendInvitation($meeting, [
            new Invitee(User::ENTITY_TYPE, $fullReadUser->getId()),
            new Invitee(User::ENTITY_TYPE, $admin->getId()),
        ]);
        $this->assertCount(1, $resPartial);
        $this->assertSame($admin->getId(), $resPartial[0]->getId());
        $this->assertSame(Meeting::ATTENDEE_STATUS_ACCEPTED, $meetingUsersRel->getColumn($fullReadUser, 'status'), 'BUG-65 V3a: Failed SMTP attendee must retain Accepted.');
        $this->assertSame(Meeting::ATTENDEE_STATUS_NONE, $meetingUsersRel->getColumn($admin, 'status'));

        $failToAddress = null;
        $sentEmails = [];
        $sender->sendInvitation($meeting, [new Invitee(User::ENTITY_TYPE, $fullReadUser->getId())]);
        $this->assertCount(1, $sentEmails);
        $this->assertStringContainsString('CONFIDENTIAL_BOARD_NOTES_65', $sentEmails[0]['ics'], 'BC: Full-read User still gets description in .ics.');
        $this->assertStringContainsString('vip65@secret.example', $sentEmails[0]['ics']);

        // 4. V3b: Cancellation on canceled Meeting MUST preserve Accepted status & enforce .ics ACL, and [] returns []!
        $meetingUsersRel->updateColumns($fullReadUser, ['status' => Meeting::ATTENDEE_STATUS_ACCEPTED]);
        $meeting->set('status', Meeting::STATUS_NOT_HELD);
        $em->saveEntity($meeting);

        $sentEmails = [];
        $this->assertSame([], $sender->sendCancellation($meeting, []));
        $this->assertSame([], $sentEmails);

        $resCancel = $sender->sendCancellation($meeting, [
            new Invitee(User::ENTITY_TYPE, $fullReadUser->getId()),
            new Invitee(User::ENTITY_TYPE, $restrictedUser->getId()),
        ]);
        $this->assertCount(2, $resCancel);
        $this->assertSame(Meeting::ATTENDEE_STATUS_ACCEPTED, $meetingUsersRel->getColumn($fullReadUser, 'status'), 'BUG-65 V3b: Cancellation must NOT wipe Accepted status.');
        $cancelRestrictedIcs = null;
        foreach ($sentEmails as $sent) {
            if ($sent['to'] === 'restricted65@example.com') {
                $cancelRestrictedIcs = $sent['ics'];
            }
        }
        $this->assertNotNull($cancelRestrictedIcs);
        $this->assertStringNotContainsString('CONFIDENTIAL_BOARD_NOTES_65', $cancelRestrictedIcs);
        $this->assertStringNotContainsString('vip65@secret.example', $cancelRestrictedIcs);
    }

    public function testBug66RealDbComposeAddressListEnforcesEmailCreateParentLinkAndForeignNameAcl(): void
    {
        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'SecretAccount66',
            'emailAddress' => 'acc66@example.com',
        ]);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Alice',
            'lastName' => 'Contact66',
            'emailAddress' => 'con66@example.com',
        ]);
        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'Case66',
            'accountId' => $account->getId(),
            'contactId' => $contact->getId(),
            'contactsIds' => [$contact->getId()],
        ]);
        $opp = $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'Opp66',
            'accountId' => $account->getId(),
            'contactsIds' => [$contact->getId()],
        ]);

        // 1. V3b: Email read=all, Email create=no MUST be rejected with Forbidden across ALL 3 services!
        $this->createUser('bug66_no_email_create', [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => ['create' => Table::LEVEL_NO, 'read' => Table::LEVEL_ALL],
                CaseObj::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
                Opportunity::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
                Account::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
                Contact::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
            ],
        ]);
        $this->auth('bug66_no_email_create');
        $appNoCreate = $this->createApplication();
        $reqCase = $this->createMock(Request::class);
        $reqCase->method('getRouteParam')->willReturnMap([['parentType', CaseObj::ENTITY_TYPE], ['id', $case->getId()]]);

        $threwApi = false;
        try {
            $appNoCreate->getInjectableFactory()->create(GetComposeAddressList::class)->process($reqCase);
        } catch (Forbidden) {
            $threwApi = true;
        }
        $this->assertTrue($threwApi, 'BUG-66 V3b: GetComposeAddressList must deny Email create=no.');

        $threwCase = false;
        try {
            $appNoCreate->getInjectableFactory()->create(CaseService::class)->getEmailAddressList($case->getId());
        } catch (Forbidden) {
            $threwCase = true;
        }
        $this->assertTrue($threwCase, 'BUG-66 V3b: Case\\Service must deny Email create=no.');

        $threwOpp = false;
        try {
            $appNoCreate->getInjectableFactory()->create(OpportunityService::class)->getEmailAddressList($opp->getId());
        } catch (Forbidden) {
            $threwOpp = true;
        }
        $this->assertTrue($threwOpp, 'BUG-66 V3b: Opportunity\\Service must deny Email create=no.');

        // 2. V1: Case.account read=no MUST skip Account and fall back to readable Contact!
        $this->createUser('bug66_no_case_account', [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => ['create' => Table::LEVEL_YES, 'read' => Table::LEVEL_ALL],
                CaseObj::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
                Account::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
                Contact::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
            ],
            Role::FIELD_FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    'account' => ['read' => Table::LEVEL_NO],
                ],
            ],
        ]);
        $this->auth('bug66_no_case_account');
        $appV1 = $this->createApplication();
        $respV1 = $appV1->getInjectableFactory()->create(GetComposeAddressList::class)->process($reqCase);
        $listV1 = json_decode($respV1->getBody());
        $this->assertCount(1, $listV1);
        $this->assertSame('con66@example.com', $listV1[0]->emailAddress, 'BUG-66 V1: Must skip forbidden Case.account and fall back to Contact.');

        // 3. V2: Account.name read=no + Contact.name read=no MUST return readable emailAddress with name=null!
        $this->createUser('bug66_no_names', [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => ['create' => Table::LEVEL_YES, 'read' => Table::LEVEL_ALL],
                CaseObj::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
                Opportunity::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
                Account::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
                Contact::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
            ],
            Role::FIELD_FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    'name' => ['read' => Table::LEVEL_NO],
                ],
                Contact::ENTITY_TYPE => [
                    'name' => ['read' => Table::LEVEL_NO],
                ],
            ],
        ]);
        $this->auth('bug66_no_names');
        $appV2 = $this->createApplication();
        $respV2 = $appV2->getInjectableFactory()->create(GetComposeAddressList::class)->process($reqCase);
        $listV2 = json_decode($respV2->getBody());
        $this->assertCount(1, $listV2);
        $this->assertSame('acc66@example.com', $listV2[0]->emailAddress);
        $this->assertNull($listV2[0]->name, 'BUG-66 V2: GetComposeAddressList must redact Account.name when read=no.');

        $caseList = $appV2->getInjectableFactory()->create(CaseService::class)->getEmailAddressList($case->getId());
        $this->assertCount(1, $caseList);
        $this->assertSame('con66@example.com', $caseList[0]->getValueMap()->emailAddress);
        $this->assertNull($caseList[0]->getValueMap()->name, 'BUG-66: Case\\Service must redact Contact.name when read=no.');

        $oppList = $appV2->getInjectableFactory()->create(OpportunityService::class)->getEmailAddressList($opp->getId());
        $this->assertCount(1, $oppList);
        $this->assertSame('con66@example.com', $oppList[0]->getValueMap()->emailAddress);
        $this->assertNull($oppList[0]->getValueMap()->name, 'BUG-66: Opportunity\\Service must redact Contact.name when read=no.');
    }

    public function testBug67RealDbUserTeamsPositionAllowlistCreateUpdateMassUpdateAndNullClear(): void
    {
        $this->createUser([
            'type' => User::TYPE_ADMIN,
            'userName' => 'bug67_admin',
            'lastName' => 'Admin67',
        ]);

        $em = $this->getEntityManager();
        $team = $em->createEntity(Team::ENTITY_TYPE, [
            'name' => 'SalesTeam67',
            'positionList' => ['Manager', 'Sales'],
        ]);
        $teamId = $team->getId();

        $this->auth('bug67_admin');
        $app = $this->createApplication();
        $userService = $app->getContainer()->getByClass(ServiceContainer::class)->get(User::ENTITY_TYPE);

        // 1. V1b: User create with unlisted team position MUST fail with BadRequest (400)!
        $threwCreate = false;
        try {
            $userService->create((object) [
                'userName' => 'bug67_bad_create',
                'lastName' => 'BadCreate',
                'teamsIds' => [$teamId],
                'teamsColumns' => (object) [$teamId => (object) ['role' => 'InjectedCEO']],
            ], CreateParams::create());
        } catch (BadRequest) {
            $threwCreate = true;
        }
        $this->assertTrue($threwCreate, 'BUG-67 V1b: User create must reject unlisted teamsColumns.role.');

        // 2. Valid create with allowed position succeeds.
        $targetUser = $userService->create((object) [
            'userName' => 'bug67_good_user',
            'lastName' => 'GoodUser',
            'teamsIds' => [$teamId],
            'teamsColumns' => (object) [$teamId => (object) ['role' => 'Manager']],
        ], CreateParams::create())->getEntity();
        $this->assertSame('Manager', $em->getRelation($team, 'users')->getColumn($targetUser, 'role'));

        // 3. V1: User update with unlisted position MUST fail with BadRequest and preserve DB role!
        $threwUpdate = false;
        try {
            $userService->update($targetUser->getId(), (object) [
                'teamsIds' => [$teamId],
                'teamsColumns' => (object) [$teamId => (object) ['role' => 'UnlistedVP']],
            ], UpdateParams::create());
        } catch (BadRequest) {
            $threwUpdate = true;
        }
        $this->assertTrue($threwUpdate, 'BUG-67 V1: User update must reject unlisted teamsColumns.role.');
        $this->assertSame('Manager', $em->getRelation($team, 'users')->getColumn($targetUser, 'role'));

        // 4. V2: MassUpdate with unlisted position MUST reject/skip record and preserve DB role!
        $massProcessor = $app->getInjectableFactory()->create(MassUpdateProcessor::class);
        $massResult = $massProcessor->process(
            MassActionParams::createWithIds(User::ENTITY_TYPE, [$targetUser->getId()]),
            MassUpdateData::create()
                ->with('teamsIds', [$teamId])
                ->with('teamsColumns', (object) [$teamId => (object) ['role' => 'MassInjectedCEO']])
        );
        $this->assertSame(0, $massResult->getCount(), 'BUG-67 V2: MassUpdate must reject unlisted teamsColumns.role.');
        $this->assertSame('Manager', $em->getRelation($team, 'users')->getColumn($targetUser, 'role'));

        // 5. Ctrl F: Clearing position via role => null AND role => '' MUST succeed!
        $userService->update($targetUser->getId(), (object) [
            'teamsIds' => [$teamId],
            'teamsColumns' => (object) [$teamId => (object) ['role' => null]],
        ], UpdateParams::create());
        $this->assertNull($em->getRelation($team, 'users')->getColumn($targetUser, 'role'), 'BUG-67 Ctrl F: role => null must clear position.');

        $userService->update($targetUser->getId(), (object) [
            'teamsIds' => [$teamId],
            'teamsColumns' => (object) [$teamId => (object) ['role' => 'Sales']],
        ], UpdateParams::create());
        $this->assertSame('Sales', $em->getRelation($team, 'users')->getColumn($targetUser, 'role'));

        $userService->update($targetUser->getId(), (object) [
            'teamsIds' => [$teamId],
            'teamsColumns' => (object) [$teamId => (object) ['role' => '']],
        ], UpdateParams::create());
        $this->assertNull($em->getRelation($team, 'users')->getColumn($targetUser, 'role'), 'BUG-67: Empty string role must sanitize to null and clear position.');

        // 6. PutTeamUserPosition empty string clears to null cleanly.
        $userService->update($targetUser->getId(), (object) [
            'teamsIds' => [$teamId],
            'teamsColumns' => (object) [$teamId => (object) ['role' => 'Manager']],
        ], UpdateParams::create());
        $putAction = $app->getInjectableFactory()->create(PutTeamUserPosition::class);
        $putReq = $this->createMock(Request::class);
        $putReq->method('getRouteParam')->with('id')->willReturn($teamId);
        $putReq->method('getParsedBody')->willReturn((object) ['id' => $targetUser->getId(), 'position' => '']);
        $putAction->process($putReq);
        $this->assertNull($em->getRelation($team, 'users')->getColumn($targetUser, 'role'));

        // 7. Legacy BC: Unchanged pre-existing legacy role on existing User must NOT block unrelated edits!
        $em->getRelation($team, 'users')->updateColumns($targetUser, ['role' => 'LegacyPreMigrationRole']);
        $userService->update($targetUser->getId(), (object) [
            'title' => 'Senior',
            'teamsIds' => [$teamId],
            'teamsColumns' => (object) [$teamId => (object) ['role' => 'LegacyPreMigrationRole']],
        ], UpdateParams::create());
        $this->assertSame('LegacyPreMigrationRole', $em->getRelation($team, 'users')->getColumn($targetUser, 'role'));
    }

    public function testWave228bRealDbEventConfirmationAclLeadFallbackAppendOnlyTeamsAndNonMemberPut(): void
    {
        $em = $this->getEntityManager();

        $admin = $this->createUser([
            'type' => User::TYPE_ADMIN,
            'userName' => 'w228b_admin',
            'lastName' => 'Admin228b',
            'emailAddress' => 'admin228b@example.com',
        ]);

        // 1. Audit #1 / W228-01 & W228-03: EventConfirmation live User ACL + Invitations UniqueId + Portal .ics description!
        $noReadUser = $this->createUser([
            'userName' => 'w228b_noread',
            'lastName' => 'NoRead228b',
            'emailAddress' => 'noread228b@example.com',
        ], [
            Role::FIELD_DATA => [
                Meeting::ENTITY_TYPE => false,
            ],
        ]);

        $fieldRestrictedUser = $this->createUser([
            'userName' => 'w228b_fieldrestricted',
            'lastName' => 'FieldRestricted228b',
            'emailAddress' => 'fieldres228b@example.com',
        ], [
            Role::FIELD_DATA => [
                Meeting::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
            ],
            Role::FIELD_FIELD_DATA => [
                Meeting::ENTITY_TYPE => [
                    'name' => ['read' => Table::LEVEL_NO],
                    'dateStart' => ['read' => Table::LEVEL_NO],
                ],
            ],
        ]);

        $portal = $em->createEntity(Portal::ENTITY_TYPE, ['name' => 'Portal228b']);
        $portalUser = $this->createUser(
            [
                'userName' => 'w228b_portal',
                'lastName' => 'Portal228b',
                'emailAddress' => 'portal228b@example.com',
                'portalsIds' => [$portal->getId()],
            ],
            [
                Role::FIELD_DATA => [
                    Meeting::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
                ],
            ],
            true
        );

        $meeting = $em->createEntity(Meeting::ENTITY_TYPE, [
            'name' => 'Secret Board Sync 228b',
            'description' => 'INTERNAL_PORTAL_BLOCKED_228B',
            'status' => Meeting::STATUS_PLANNED,
            'dateStart' => '2030-09-01 10:00:00',
            'dateEnd' => '2030-09-01 11:00:00',
            'assignedUserId' => $admin->getId(),
            'usersIds' => [$admin->getId(), $noReadUser->getId(), $fieldRestrictedUser->getId(), $portalUser->getId()],
        ]);

        $this->auth('w228b_admin');
        $app = $this->createApplication();
        $realFactory = $app->getInjectableFactory();

        /** @var list<array{to: string, ics: string}> $sent */
        $sent = [];
        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('create')->willReturnCallback(function () use (&$sent): MailSender {
            $capturedIcs = '';
            $ms = $this->createMock(MailSender::class);
            $ms->method('withoutInlineAttachments')->willReturnSelf();
            $ms->method('withSmtpParams')->willReturnSelf();
            $ms->method('withAttachments')->willReturnCallback(static function (array $containers) use (&$capturedIcs, $ms): MailSender {
                foreach ($containers as $c) {
                    if ($c instanceof AttachmentContainer) {
                        $capturedIcs = (string) $c->attachment->get('contents');
                    }
                }

                return $ms;
            });
            $ms->method('send')->willReturnCallback(static function (Email $email) use (&$sent, &$capturedIcs): void {
                $sent[] = ['to' => (string) $email->get('to'), 'ics' => $capturedIcs];
            });

            return $ms;
        });

        /** @var Invitations $invitations */
        $invitations = $realFactory->createWithBinding(
            Invitations::class,
            BindingContainerBuilder::create()->bindInstance(EmailSender::class, $emailSender)->build()
        );

        $noReadUser = $em->getRDBRepositoryByClass(User::class)->getById($noReadUser->getId());
        $fieldRestrictedUser = $em->getRDBRepositoryByClass(User::class)->getById($fieldRestrictedUser->getId());
        $portalUser = $em->getRDBRepositoryByClass(User::class)->getById($portalUser->getId());
        $this->assertNotNull($noReadUser);
        $this->assertNotNull($fieldRestrictedUser);
        $this->assertNotNull($portalUser);

        $invitations->sendInvitation($meeting, $noReadUser, Meeting::LINK_USERS);
        $invitations->sendInvitation($meeting, $fieldRestrictedUser, Meeting::LINK_USERS);
        $invitations->sendInvitation($meeting, $portalUser, Meeting::LINK_USERS);

        // No UniqueId created for unreadable user; UniqueId for field-restricted user omits dateStart!
        $allUids = [...$em->getRDBRepositoryByClass(UniqueId::class)->where(['targetId' => $meeting->getId()])->find()];
        $uidByInvitee = [];
        foreach ($allUids as $u) {
            $uidByInvitee[(string) ($u->getData()->inviteeId ?? '')] = $u;
        }
        $this->assertArrayNotHasKey($noReadUser->getId(), $uidByInvitee, 'W228-01: Must NOT create UniqueId for unreadable User.');
        $this->assertArrayHasKey($fieldRestrictedUser->getId(), $uidByInvitee);
        $this->assertNull($uidByInvitee[$fieldRestrictedUser->getId()]->getData()->dateStart ?? null, 'W228-01: UniqueId must omit dateStart when read=no.');

        // Portal user .ics must NOT contain internal description!
        $portalIcs = null;
        foreach ($sent as $row) {
            if ($row['to'] === 'portal228b@example.com') {
                $portalIcs = $row['ics'];
            }
        }
        $this->assertNotNull($portalIcs);
        $this->assertStringNotContainsString('INTERNAL_PORTAL_BLOCKED_228B', $portalIcs, 'W228-03: Portal User .ics must redact internal description.');

        // Insert a stale pre-revocation UniqueId for $noReadUser and run real EventConfirmation!
        $staleUid = $em->getRDBRepositoryByClass(UniqueId::class)->getNew();
        $staleUid->setData([
            'eventType' => Meeting::ENTITY_TYPE,
            'eventId' => $meeting->getId(),
            'inviteeId' => $noReadUser->getId(),
            'inviteeType' => User::ENTITY_TYPE,
            'link' => Meeting::LINK_USERS,
            'dateStart' => '2030-09-01 10:00:00',
        ]);
        $staleUid->setTarget(LinkParent::fromEntity($meeting));
        $staleUid->setTerminateAt(DateTimeField::fromString('2030-10-01 10:00:00'));
        $em->saveEntity($staleUid);

        $runEventConfirmation = function (string $uidToken) use ($realFactory): ActionRendererParams {
            $captured = null;
            $renderer = $this->createMock(ActionRenderer::class);
            $renderer->method('write')->willReturnCallback(static function (Response $r, ActionRendererParams $p) use (&$captured): void {
                $captured = $p;
            });

            /** @var EventConfirmation $entryPoint */
            $entryPoint = $realFactory->createWithBinding(
                EventConfirmation::class,
                BindingContainerBuilder::create()->bindInstance(ActionRenderer::class, $renderer)->build()
            );

            $req = $this->createMock(Request::class);
            $req->method('getQueryParam')->willReturnCallback(static fn (string $k): ?string => match ($k) {
                'uid' => $uidToken,
                'action' => 'accept',
                default => null,
            });
            $entryPoint->run($req, new ResponseWrapper(new Psr7Response()));
            $this->assertNotNull($captured);

            return $captured;
        };

        $deniedParams = $runEventConfirmation($staleUid->getIdValue());
        $this->assertSame('error404', $deniedParams->getAction(), 'Audit #1 / W228-01: Real DB EventConfirmation must return 404 when User cannot read Meeting.');
        $this->assertNotSame(
            Meeting::ATTENDEE_STATUS_ACCEPTED,
            $em->getRelation($meeting, Meeting::LINK_USERS)->getColumn($noReadUser, 'status')
        );

        $fieldResParams = $runEventConfirmation($uidByInvitee[$fieldRestrictedUser->getId()]->getIdValue());
        $this->assertSame('confirmEvent', $fieldResParams->getAction());
        $fieldResData = $fieldResParams->getData();
        $this->assertIsArray($fieldResData);
        $this->assertNull($fieldResData['eventName'], 'W228-01: Real DB EventConfirmation must redact forbidden eventName.');
        $this->assertNull($fieldResData['dateStart'], 'W228-01: Real DB EventConfirmation must redact forbidden dateStart.');
        $this->assertNull($fieldResData['sentDateStart'], 'W228-01: Real DB EventConfirmation must redact forbidden sentDateStart.');
        $this->assertSame(
            Meeting::ATTENDEE_STATUS_ACCEPTED,
            $em->getRelation($meeting, Meeting::LINK_USERS)->getColumn($fieldRestrictedUser, 'status')
        );

        // R1 #1: Deactivated internal & portal Users (who had Meeting read=all while active) MUST get 404
        // from EventConfirmation (zero status mutation!) and MUST NOT receive new UniqueId tokens from Invitations!
        $portalUser->set('isActive', false);
        $em->saveEntity($portalUser);
        $deactivatedPortal = $em->getRDBRepositoryByClass(User::class)->getById($portalUser->getId());
        $this->assertNotNull($deactivatedPortal);

        $deactivatedPortalUid = $uidByInvitee[$portalUser->getId()] ?? null;
        $this->assertNotNull($deactivatedPortalUid);
        $deactivatedParams = $runEventConfirmation($deactivatedPortalUid->getIdValue());
        $this->assertSame('error404', $deactivatedParams->getAction(), 'R1 #1: Deactivated Portal User must get 404 from EventConfirmation.');
        $this->assertNotSame(
            Meeting::ATTENDEE_STATUS_ACCEPTED,
            $em->getRelation($meeting, Meeting::LINK_USERS)->getColumn($deactivatedPortal, 'status')
        );

        $uidCountBeforeDeactivatedSend = $em->getRDBRepositoryByClass(UniqueId::class)
            ->where(['targetId' => $meeting->getId()])
            ->count();
        $sent = [];
        $invitations->sendInvitation($meeting, $deactivatedPortal, Meeting::LINK_USERS);
        $this->assertSame(
            $uidCountBeforeDeactivatedSend,
            $em->getRDBRepositoryByClass(UniqueId::class)->where(['targetId' => $meeting->getId()])->count(),
            'R1 #1: Invitations must NOT create a new UniqueId for a deactivated User.'
        );
        $this->assertStringNotContainsString('Secret Board Sync 228b', $sent[0]['ics'] ?? '', 'R1 #1: Deactivated User .ics must be redacted.');

        // 2. Audit #2 & W228-05: Real DB existing User append-only teamsColumns + defaultTeamId (NO silent wipe!) + PutTeamUserPosition non-member rejection!
        $teamA = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'TeamA228b', 'positionList' => ['Manager']]);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'TeamB228b', 'positionList' => ['Sales']]);

        $userService = $app->getContainer()->getByClass(ServiceContainer::class)->get(User::ENTITY_TYPE);
        $appendUser = $userService->create((object) [
            'userName' => 'w228b_append_user',
            'lastName' => 'AppendUser',
            'teamsIds' => [$teamA->getId()],
            'defaultTeamId' => $teamA->getId(),
        ], CreateParams::create())->getEntity();

        // Append teamB + set defaultTeamId=teamB on freshly fetched User (omitting teamsIds) through real
        // FieldValidationManager (runs IsUserTeam before PositionsValid) + saveEntity -> MUST NOT wipe teamsColumns!
        $fieldValidationManager = $realFactory->create(FieldValidationManager::class);
        $freshAppendUser = $em->getRDBRepositoryByClass(User::class)->getById($appendUser->getId());
        $this->assertNotNull($freshAppendUser);
        $appendPayload = (object) [
            'defaultTeamId' => $teamB->getId(),
            'teamsColumns' => (object) [$teamB->getId() => (object) ['role' => 'Sales']],
        ];
        $freshAppendUser->setMultiple($appendPayload);
        $fieldValidationManager->process($freshAppendUser, $appendPayload);
        $this->assertFalse($freshAppendUser->has('teamsIds'), 'Audit #2: IsUserTeam must not mutate entity by loading teamsIds.');
        $em->saveEntity($freshAppendUser);
        $this->assertTrue($em->getRelation($teamB, 'users')->isRelated($appendUser), 'Audit #2: Append-only teamsColumns with defaultTeamId must link teamB without silent data loss.');
        $this->assertSame('Sales', $em->getRelation($teamB, 'users')->getColumn($appendUser, 'role'));
        $this->assertTrue($em->getRelation($teamA, 'users')->isRelated($appendUser));

        // Append-only invalid role with defaultTeamId=teamA (existing DB team) -> IsUserTeam must NOT wipe teamsColumns so PositionsValid rejects it!
        $freshInvalidUser = $em->getRDBRepositoryByClass(User::class)->getById($appendUser->getId());
        $this->assertNotNull($freshInvalidUser);
        $invalidAppendPayload = (object) [
            'defaultTeamId' => $teamA->getId(),
            'teamsColumns' => (object) [$teamB->getId() => (object) ['role' => 'InjectedCEO']],
        ];
        $freshInvalidUser->setMultiple($invalidAppendPayload);
        $threwInvalidAppend = false;
        try {
            $fieldValidationManager->process($freshInvalidUser, $invalidAppendPayload);
        } catch (ValidationError) {
            $threwInvalidAppend = true;
        }
        $this->assertTrue($threwInvalidAppend, 'Audit #2: IsUserTeam must not wipe invalid teamsColumns before PositionsValid runs.');
        $this->assertSame('Sales', $em->getRelation($teamB, 'users')->getColumn($appendUser, 'role'));

        // W228-05: PutTeamUserPosition rejects non-member user with BadRequest!
        $nonMemberUser = $userService->create((object) [
            'userName' => 'w228b_nonmember',
            'lastName' => 'NonMember',
        ], CreateParams::create())->getEntity();
        $putAction = $realFactory->create(PutTeamUserPosition::class);
        $putReq = $this->createMock(Request::class);
        $putReq->method('getRouteParam')->with('id')->willReturn($teamB->getId());
        $putReq->method('getParsedBody')->willReturn((object) ['id' => $nonMemberUser->getId(), 'position' => 'Sales']);
        $threwNonMember = false;
        try {
            $putAction->process($putReq);
        } catch (BadRequest) {
            $threwNonMember = true;
        }
        $this->assertTrue($threwNonMember, 'W228-05: PutTeamUserPosition must reject non-member user with BadRequest.');

        // 3. W228-02 & R1 #2: Real DB Lead blank personName, middleName-only (default firstLast), AND PHP falsy '0'
        //    falling back to accountName when Lead.accountName read=no!
        $lead = $em->createEntity(Lead::ENTITY_TYPE, [
            'accountName' => 'SecretLeadCorp228b',
            'emailAddress' => 'lead228b@example.com',
        ]);
        $leadMiddle = $em->createEntity(Lead::ENTITY_TYPE, [
            'middleName' => 'M',
            'accountName' => 'SecretMiddleCorp228b',
            'emailAddress' => 'leadmid228b@example.com',
        ]);
        $leadZero = $em->createEntity(Lead::ENTITY_TYPE, [
            'firstName' => '0',
            'accountName' => 'SecretZeroCorp228b',
            'emailAddress' => 'leadzero228b@example.com',
        ]);
        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'CaseLead228b',
            'leadId' => $lead->getId(),
        ]);
        $caseMid = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'CaseLeadMid228b',
            'leadId' => $leadMiddle->getId(),
        ]);
        $caseZero = $em->createEntity(CaseObj::ENTITY_TYPE, [
            'name' => 'CaseLeadZero228b',
            'leadId' => $leadZero->getId(),
        ]);

        $this->createUser('w228b_lead_no_accname', [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => ['create' => Table::LEVEL_YES, 'read' => Table::LEVEL_ALL],
                CaseObj::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
                Lead::ENTITY_TYPE => ['read' => Table::LEVEL_ALL],
            ],
            Role::FIELD_FIELD_DATA => [
                Lead::ENTITY_TYPE => [
                    'accountName' => ['read' => Table::LEVEL_NO],
                ],
            ],
        ]);
        $this->auth('w228b_lead_no_accname');
        $appLead = $this->createApplication();

        foreach (
            [
                'blank' => [$case, 'lead228b@example.com'],
                'middleName-only' => [$caseMid, 'leadmid228b@example.com'],
                'zero-firstName' => [$caseZero, 'leadzero228b@example.com'],
            ] as $label => [$targetCase, $expectedEmail]
        ) {
            $reqLeadCase = $this->createMock(Request::class);
            $reqLeadCase->method('getRouteParam')->willReturnMap([['parentType', CaseObj::ENTITY_TYPE], ['id', $targetCase->getId()]]);
            $respLead = $appLead->getInjectableFactory()->create(GetComposeAddressList::class)->process($reqLeadCase);
            $listLead = json_decode($respLead->getBody());
            $this->assertCount(1, $listLead, "GetComposeAddressList ({$label})");
            $this->assertSame($expectedEmail, $listLead[0]->emailAddress);
            $this->assertNull($listLead[0]->name, "W228-02 / R1 #2: GetComposeAddressList must redact Lead accountName fallback ({$label}).");

            $caseLeadList = $appLead->getInjectableFactory()->create(CaseService::class)->getEmailAddressList($targetCase->getId());
            $this->assertCount(1, $caseLeadList, "CaseService ({$label}) must resolve deferred-loaded Lead emailAddress.");
            $this->assertSame($expectedEmail, $caseLeadList[0]->getValueMap()->emailAddress);
            $this->assertNull($caseLeadList[0]->getValueMap()->name, "W228-02 / R1 #2: Case\\Service must redact Lead accountName fallback ({$label}).");
        }

        // 4. R2 #1: Real DB partial-select Lead & User MUST hydrate before fallback on very first getName()
        //    (returning personName, NEVER accountName/userName), and clear('name') must survive partial load!
        $namedLead = $em->createEntity(Lead::ENTITY_TYPE, [
            'firstName' => 'Jane',
            'lastName' => 'Doe228b',
            'accountName' => 'Top Secret Holdings 228b',
            'emailAddress' => 'jane228b@example.com',
        ]);
        /** @var ?Lead $partialLead */
        $partialLead = $em->getRDBRepositoryByClass(Lead::class)
            ->select(['id', 'status'])
            ->where(['id' => $namedLead->getId()])
            ->findOne();
        $this->assertNotNull($partialLead);
        $this->assertSame('Jane Doe228b', $partialLead->getName(), 'R2 #1: First getName() on partial-select Lead must return personName, not accountName.');

        /** @var ?Lead $clearedPartialLead */
        $clearedPartialLead = $em->getRDBRepositoryByClass(Lead::class)
            ->select(['id', 'status'])
            ->where(['id' => $namedLead->getId()])
            ->findOne();
        $this->assertNotNull($clearedPartialLead);
        $clearedPartialLead->clear('name');
        $this->assertSame('jane228b@example.com', $clearedPartialLead->getEmailAddress());
        $this->assertFalse($clearedPartialLead->has('name'), 'R2 #1: clear(name) on partial-select Lead must survive lazy load.');
        $this->assertNull($clearedPartialLead->getName());

        $namedUser = $this->createUser([
            'userName' => 'secret_user_228b',
            'firstName' => 'Alice',
            'lastName' => 'Smith228b',
            'emailAddress' => 'alice228b@example.com',
        ]);
        /** @var ?User $partialUser */
        $partialUser = $em->getRDBRepositoryByClass(User::class)
            ->select(['id', 'emailAddress'])
            ->where(['id' => $namedUser->getId()])
            ->findOne();
        $this->assertNotNull($partialUser);
        $this->assertSame('Alice Smith228b', $partialUser->getName(), 'R2 #1: First getName() on partial-select User must return personName, not userName.');

        // 5. R3 #1 & #2: Real DB partial-select Email subject edit survives lazy load; blank-name Lead with cleared accountName does not leak!
        $emailRow = $em->createEntity(Email::ENTITY_TYPE, [
            'name' => 'Old Subject 228b',
            'body' => 'Body Content 228b',
            'status' => Email::STATUS_ARCHIVED,
        ]);
        /** @var ?Email $partialEmail */
        $partialEmail = $em->getRDBRepositoryByClass(Email::class)
            ->select(['id', 'name'])
            ->where(['id' => $emailRow->getId()])
            ->findOne();
        $this->assertNotNull($partialEmail);
        $partialEmail->set('subject', 'Edited Subject 228b');
        $this->assertSame('Body Content 228b', $partialEmail->get('body'));
        $this->assertSame('Edited Subject 228b', $partialEmail->get('name'), 'R3 #1: Partial-select Email subject edit must survive lazy load.');

        /** @var ?Lead $partialBlankLead */
        $partialBlankLead = $em->getRDBRepositoryByClass(Lead::class)
            ->select(['id', 'emailAddress'])
            ->where(['id' => $lead->getId()])
            ->findOne();
        $this->assertNotNull($partialBlankLead);
        $partialBlankLead->clear('accountName');
        $partialBlankLead->clear('lastName');
        $this->assertSame('lead228b@example.com', $partialBlankLead->getName(), 'R3 #2: Cleared accountName on blank Lead must not leak via RDBLoader.');
        $this->assertNull($partialBlankLead->getFetched('name'));

        // 6. Wave #228c Post-228b Audit #1-#3 real-DB end-to-end verification:
        //    #1: Partial-select nameless User & company-only Lead getValueMap() must NOT expand via RDBLoader
        //        or leak unselected columns (password/apiKey/description); formatPersonName under firstLast skips middleName.
        $namelessUser = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'w228c_nameless_api',
            'type' => User::TYPE_API,
            'apiKey' => 'secret-w228c-apikey',
            'secretKey' => 'secret-w228c-secretkey',
        ]);
        /** @var ?User $partialNamelessUser */
        $partialNamelessUser = $em->getRDBRepositoryByClass(User::class)
            ->select(['id', 'firstName', 'lastName'])
            ->where(['id' => $namelessUser->getId()])
            ->findOne();
        $this->assertNotNull($partialNamelessUser);
        $this->assertTrue($partialNamelessUser->isPartiallyLoaded());
        $partialUserMap = $partialNamelessUser->getValueMap();
        $this->assertTrue($partialNamelessUser->isPartiallyLoaded(), 'Audit #1: getValueMap() must keep partially-loaded User partial.');
        $this->assertFalse(property_exists($partialUserMap, 'apiKey'), 'Audit #1: getValueMap() must not leak apiKey on partial User.');
        $this->assertFalse(property_exists($partialUserMap, 'secretKey'), 'Audit #1: getValueMap() must not leak secretKey on partial User.');
        $this->assertFalse(property_exists($partialUserMap, 'password'), 'Audit #1: getValueMap() must not leak password on partial User.');

        $companyOnlyLead = $em->createEntity(Lead::ENTITY_TYPE, [
            'accountName' => 'Audit228c Corp',
            'description' => 'Audit228c Confidential Description',
        ]);
        /** @var ?Lead $partialCompanyLead */
        $partialCompanyLead = $em->getRDBRepositoryByClass(Lead::class)
            ->select(['id', 'firstName', 'lastName'])
            ->where(['id' => $companyOnlyLead->getId()])
            ->findOne();
        $this->assertNotNull($partialCompanyLead);
        $partialLeadMap = $partialCompanyLead->getValueMap();
        $this->assertTrue($partialCompanyLead->isPartiallyLoaded(), 'Audit #1: getValueMap() must keep partially-loaded Lead partial.');
        $this->assertFalse(property_exists($partialLeadMap, 'description'), 'Audit #1: getValueMap() must not leak unselected Lead.description.');

        // Positive control: select(['id', 'firstName', 'lastName', 'accountName']) still computes fallback name without expanding description.
        /** @var ?Lead $partialLeadWithAcc */
        $partialLeadWithAcc = $em->getRDBRepositoryByClass(Lead::class)
            ->select(['id', 'firstName', 'lastName', 'accountName'])
            ->where(['id' => $companyOnlyLead->getId()])
            ->findOne();
        $this->assertNotNull($partialLeadWithAcc);
        $partialLeadWithAccMap = $partialLeadWithAcc->getValueMap();
        $this->assertSame('Audit228c Corp', $partialLeadWithAccMap->name ?? null);
        $this->assertFalse(property_exists($partialLeadWithAccMap, 'description'));

        // Helper::formatPersonName() under default firstLast must NOT trigger RDBLoader when setting firstName on (id, firstName, lastName).
        /** @var ?Lead $partialNamedLead */
        $partialNamedLead = $em->getRDBRepositoryByClass(Lead::class)
            ->select(['id', 'firstName', 'lastName'])
            ->where(['id' => $namedLead->getId()])
            ->findOne();
        $this->assertNotNull($partialNamedLead);
        $partialNamedLead->set('firstName', 'Janet');
        $this->assertTrue($partialNamedLead->isPartiallyLoaded(), 'Audit #1: Setting firstName on partial Lead(firstName,lastName) must not trigger RDBLoader via middleName.');

        //    #2: Invitations omits Email.parent when invitee cannot read event (prevents Message-ID ID disclosure).
        $this->auth('admin');
        $capturedEmails228c = [];
        $mockSender228c = $this->createMock(MailSender::class);
        $mockSender228c->method('withoutInlineAttachments')->willReturnSelf();
        $mockSender228c->method('withAttachments')->willReturnSelf();
        $mockSender228c->method('withSmtpParams')->willReturnSelf();
        $mockSender228c->method('send')->willReturnCallback(
            static function (Email $email) use (&$capturedEmails228c): void {
                $capturedEmails228c[] = [
                    'parentType' => $email->getParentType(),
                    'parentId' => $email->getParentId(),
                ];
            }
        );
        $mockEmailSender228c = $this->createMock(EmailSender::class);
        $mockEmailSender228c->method('create')->willReturn($mockSender228c);
        $invBinding228c = BindingContainerBuilder::create()
            ->bindInstance(EmailSender::class, $mockEmailSender228c)
            ->build();
        $inv228c = $realFactory->createWithBinding(Invitations::class, $invBinding228c);
        $inv228c->sendInvitation($meeting, $noReadUser, Meeting::LINK_USERS);
        $this->assertCount(1, $capturedEmails228c);
        $this->assertNull($capturedEmails228c[0]['parentId'], 'Audit #2: Unreadable invitee outbound email must not set parentId (leaks event ID in Message-ID).');
        $this->assertNull($capturedEmails228c[0]['parentType']);
        $inv228c->sendInvitation($meeting, $fieldRestrictedUser, Meeting::LINK_USERS);
        $this->assertCount(2, $capturedEmails228c);
        $this->assertSame($meeting->getId(), $capturedEmails228c[1]['parentId'], 'Audit #2 BC: Readable invitee outbound email must still set parentId.');
        $this->assertSame(Meeting::ENTITY_TYPE, $capturedEmails228c[1]['parentType']);

        //    #3: PositionsValid preserves unchanged legacy role on freshly fetched User (no preloaded teamsIds/teamsColumns) via FieldValidationManager.
        $em->getRelation($appendUser, 'teams')->updateColumnsById($teamA->getId(), ['role' => 'LegacyDirector228c']);
        $freshLegacyUser = $em->getRDBRepositoryByClass(User::class)->getById($appendUser->getId());
        $this->assertNotNull($freshLegacyUser);
        $legacyPreservePayload = (object) [
            'defaultTeamId' => $teamA->getId(),
            'teamsColumns' => (object) [
                $teamA->getId() => (object) ['role' => 'LegacyDirector228c'],
                $teamB->getId() => (object) ['role' => 'Sales'],
            ],
        ];
        $freshLegacyUser->setMultiple($legacyPreservePayload);
        $fieldValidationManager->process($freshLegacyUser, $legacyPreservePayload);
        $this->assertFalse($freshLegacyUser->has('teamsIds'), 'Audit #3: PositionsValid must inspect DB teams read-only without mutating teamsIds.');
    }
}
