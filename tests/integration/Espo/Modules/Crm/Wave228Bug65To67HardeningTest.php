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
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Mail\Sender as MailSender;
use Espo\Core\Mail\Sender\AttachmentContainer;
use Espo\Core\MassAction\Params as MassActionParams;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Entities\Email;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Business\Event\Invitations;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\Tools\Activities\Api\GetComposeAddressList;
use Espo\Modules\Crm\Tools\Case\Service as CaseService;
use Espo\Modules\Crm\Tools\Meeting\Invitation\Invitee;
use Espo\Modules\Crm\Tools\Meeting\Invitation\Sender as InvitationSender;
use Espo\Modules\Crm\Tools\Opportunity\Service as OpportunityService;
use Espo\Tools\MassUpdate\Data as MassUpdateData;
use Espo\Tools\MassUpdate\Processor as MassUpdateProcessor;
use Espo\Tools\User\Api\PutTeamUserPosition;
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
}
