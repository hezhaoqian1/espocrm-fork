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
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\Date;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Entities\Preferences;
use Espo\Entities\Team;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\Entities\Reminder;
use Espo\Modules\Crm\Entities\TargetList;
use Espo\Modules\Crm\Tools\Opportunity\Report\ByLeadSource;
use Espo\Modules\Crm\Tools\Opportunity\Report\ByStage;
use Espo\Modules\Crm\Tools\Opportunity\Report\DateRange;
use Espo\Modules\Crm\Tools\Opportunity\Report\SalesByMonth;
use Espo\Modules\Crm\Tools\Opportunity\Report\SalesPipeline;
use Espo\Modules\Crm\Tools\TargetList\RecordService as TargetListRecordService;
use tests\integration\Core\BaseTestCase;

class Bug62To64HardeningTest extends BaseTestCase
{
    public function testBug62MeetingRemindersPreserveCustomRemindersAndAvoidNonAttendeeDuplicates(): void
    {
        $role = [
            'assignmentPermission' => Table::LEVEL_ALL,
            'data' => [
                Meeting::ENTITY_TYPE => [
                    'create' => Table::LEVEL_YES,
                    'read' => Table::LEVEL_ALL,
                    'edit' => Table::LEVEL_ALL,
                    'delete' => Table::LEVEL_ALL,
                ],
                'User' => [
                    'read' => Table::LEVEL_ALL,
                ],
            ],
        ];

        $userA = $this->createUser('bug62_user_a', $role);
        $userB = $this->createUser('bug62_user_b', $role);
        $userC = $this->createUser('bug62_user_c', $role);

        $em = $this->getEntityManager();
        foreach ([$userA, $userB, $userC] as $u) {
            $pref = $em->getRepositoryByClass(Preferences::class)->getById($u->getId());
            $this->assertNotNull($pref);
            $pref->set('defaultReminders', [
                (object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300],
            ]);
            $em->saveEntity($pref);
        }

        // 1. User A creates Meeting with A & B and sets custom Email(900) for A.
        $this->auth('bug62_user_a');
        $appA = $this->createApplication();
        $meetingServiceA = $appA->getContainer()->getByClass(ServiceContainer::class)->get(Meeting::ENTITY_TYPE);

        $meeting = $meetingServiceA->create((object) [
            'name' => 'Bug62 Review',
            'status' => 'Planned',
            'assignedUserId' => $userA->getId(),
            'dateStart' => '2030-06-01 10:00:00',
            'dateEnd' => '2030-06-01 11:00:00',
            'usersIds' => [$userA->getId(), $userB->getId()],
            'reminders' => [
                (object) ['type' => Reminder::TYPE_EMAIL, 'seconds' => 900],
            ],
        ], CreateParams::create());

        // 2. User B customizes their own reminder to Popup(1800).
        $this->auth('bug62_user_b');
        $appB = $this->createApplication();
        $meetingServiceB = $appB->getContainer()->getByClass(ServiceContainer::class)->get(Meeting::ENTITY_TYPE);

        $meetingServiceB->update($meeting->getId(), (object) [
            'reminders' => [
                (object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 1800],
            ],
        ], UpdateParams::create());

        // 3. Non-attendee User C edits reminders -> must NOT duplicate A or B reminders.
        $this->auth('bug62_user_c');
        $appC = $this->createApplication();
        $meetingServiceC = $appC->getContainer()->getByClass(ServiceContainer::class)->get(Meeting::ENTITY_TYPE);

        $meetingServiceC->update($meeting->getId(), (object) [
            'reminders' => [
                (object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 600],
            ],
        ], UpdateParams::create());

        $rowsAfterNonAttendee = $this->fetchMeetingReminders($meeting->getId());
        $this->assertCount(2, $rowsAfterNonAttendee, 'Non-attendee reminder edit must not duplicate attendees reminders.');

        // 4. User A reschedules dateStart WITHOUT sending reminders -> BOTH A and B keep custom reminders rescheduled!
        $this->auth('bug62_user_a');
        $appA2 = $this->createApplication();
        $meetingServiceA2 = $appA2->getContainer()->getByClass(ServiceContainer::class)->get(Meeting::ENTITY_TYPE);

        $meetingServiceA2->update($meeting->getId(), (object) [
            'dateStart' => '2030-06-02 15:00:00',
            'dateEnd' => '2030-06-02 16:00:00',
        ], UpdateParams::create());

        $rowsAfterReschedule = $this->fetchMeetingReminders($meeting->getId());
        $this->assertCount(2, $rowsAfterReschedule);

        $byUser = [];
        foreach ($rowsAfterReschedule as $row) {
            $byUser[$row->getUserId()][] = [
                'type' => $row->getType(),
                'seconds' => $row->getSeconds(),
                'startAt' => $row->get('startAt'),
                'remindAt' => $row->get('remindAt'),
            ];
        }

        $this->assertSame([[
            'type' => Reminder::TYPE_EMAIL,
            'seconds' => 900,
            'startAt' => '2030-06-02 15:00:00',
            'remindAt' => '2030-06-02 14:45:00',
        ]], $byUser[$userA->getId()] ?? null);

        $this->assertSame([[
            'type' => Reminder::TYPE_POPUP,
            'seconds' => 1800,
            'startAt' => '2030-06-02 15:00:00',
            'remindAt' => '2030-06-02 14:30:00',
        ]], $byUser[$userB->getId()] ?? null);

        // 5. Mark userA reminder as submitted, then run unrelated name update -> exact ID & isSubmitted MUST stay untouched!
        $userAReminderId = null;
        $userBReminderId = null;
        foreach ($rowsAfterReschedule as $row) {
            if ($row->getUserId() === $userA->getId()) {
                $userAReminderId = $row->getId();
                $row->set('isSubmitted', true);
                $em->saveEntity($row);
            } elseif ($row->getUserId() === $userB->getId()) {
                $userBReminderId = $row->getId();
            }
        }
        $this->assertNotNull($userAReminderId);
        $this->assertNotNull($userBReminderId);

        $meetingServiceA2->update($meeting->getId(), (object) [
            'name' => 'Bug62 Review Renamed',
        ], UpdateParams::create());

        $rowsAfterRename = $this->fetchMeetingReminders($meeting->getId());
        $this->assertCount(2, $rowsAfterRename);
        $userARowAfterRename = $em->getEntityById(Reminder::ENTITY_TYPE, $userAReminderId);
        $this->assertNotNull($userARowAfterRename, 'Unrelated name edit must not delete/recreate reminder rows.');
        $this->assertTrue((bool) $userARowAfterRename->get('isSubmitted'), 'Unrelated name edit must preserve isSubmitted=true.');

        // 6. User C adds themselves to usersIds (dateStart unchanged, Loader set empty reminders=[]) ->
        //    existing A (ID + isSubmitted=true) and B (ID) stay untouched, while C gets default preference Popup(300)!
        $this->auth('bug62_user_c');
        $appC2 = $this->createApplication();
        $meetingServiceC2 = $appC2->getContainer()->getByClass(ServiceContainer::class)->get(Meeting::ENTITY_TYPE);

        $meetingServiceC2->update($meeting->getId(), (object) [
            'usersIds' => [$userA->getId(), $userB->getId(), $userC->getId()],
        ], UpdateParams::create());

        $rowsAfterSelfAdd = $this->fetchMeetingReminders($meeting->getId());
        $this->assertCount(3, $rowsAfterSelfAdd);

        $userARowAfterAdd = $em->getEntityById(Reminder::ENTITY_TYPE, $userAReminderId);
        $this->assertNotNull($userARowAfterAdd, 'Attendee-only edit must preserve existing attendee reminder ID.');
        $this->assertTrue((bool) $userARowAfterAdd->get('isSubmitted'), 'Attendee-only edit must preserve isSubmitted=true.');

        $userBRowAfterAdd = $em->getEntityById(Reminder::ENTITY_TYPE, $userBReminderId);
        $this->assertNotNull($userBRowAfterAdd);

        $userCReminders = array_values(array_filter(
            $rowsAfterSelfAdd,
            static fn (Reminder $r): bool => $r->getUserId() === $userC->getId()
        ));
        $this->assertCount(1, $userCReminders, 'Self-added acting user must receive default preference reminders.');
        $this->assertSame(Reminder::TYPE_POPUP, $userCReminders[0]->getType());
        $this->assertSame(300, $userCReminders[0]->getSeconds());
    }

    public function testBug63OpportunityReportsPreventMultiTeamDoubleCountingSqlCrashAndFieldTeamAclBypass(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Bug63 Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Bug63 Team B']);
        $teamSecret = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Bug63 Team Secret']);

        $this->createUser(
            [
                'userName' => 'bug63_sales',
                'teamsIds' => [$teamA->getId(), $teamB->getId()],
            ],
            [
                'data' => [
                    Opportunity::ENTITY_TYPE => [
                        'read' => Table::LEVEL_TEAM,
                    ],
                    Team::ENTITY_TYPE => [
                        'read' => Table::LEVEL_TEAM,
                    ],
                ],
            ]
        );

        $this->createUser(
            [
                'userName' => 'bug63_no_stage',
                'teamsIds' => [$teamA->getId()],
            ],
            [
                'data' => [
                    Opportunity::ENTITY_TYPE => [
                        'read' => Table::LEVEL_TEAM,
                    ],
                    Team::ENTITY_TYPE => [
                        'read' => Table::LEVEL_TEAM,
                    ],
                ],
                'fieldData' => [
                    Opportunity::ENTITY_TYPE => [
                        'stage' => ['read' => Table::LEVEL_NO],
                    ],
                ],
            ]
        );

        // Multi-team Opportunity visible via BOTH teamA and teamB (tests double-count & teamsFilter crash).
        $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'Bug63 Shared Open',
            'stage' => 'Prospecting',
            'amount' => 100.0,
            'amountCurrency' => 'USD',
            'probability' => 50,
            'leadSource' => 'Web Site',
            'closeDate' => '2030-06-15',
            'teamsIds' => [$teamA->getId(), $teamB->getId()],
        ]);

        // Multi-team Closed Won Opportunity.
        $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'Bug63 Shared Won',
            'stage' => 'Closed Won',
            'amount' => 250.0,
            'amountCurrency' => 'USD',
            'probability' => 100,
            'leadSource' => 'Web Site',
            'closeDate' => '2030-06-20',
            'teamsIds' => [$teamA->getId(), $teamB->getId()],
        ]);

        // Secret team Opportunity that bug63_sales MUST NOT see.
        $em->createEntity(Opportunity::ENTITY_TYPE, [
            'name' => 'Bug63 Secret Deal',
            'stage' => 'Prospecting',
            'amount' => 9999.0,
            'amountCurrency' => 'USD',
            'probability' => 50,
            'leadSource' => 'Web Site',
            'closeDate' => '2030-06-15',
            'teamsIds' => [$teamSecret->getId()],
        ]);

        $range = new DateRange(
            DateRange::TYPE_BETWEEN,
            Date::fromString('2030-06-01'),
            Date::fromString('2030-07-01')
        );

        $this->auth('bug63_sales');
        $appSales = $this->createApplication();
        $factorySales = $appSales->getContainer()->getByClass(\Espo\Core\InjectableFactory::class);

        // 1. SalesPipeline with readable teamA: must NOT crash (teamsFilter.id) and must NOT double-count or leak secret!
        $pipeline = $factorySales->create(SalesPipeline::class)->run($range, false, $teamA->getId());
        $stageMap = [];
        foreach ($pipeline->dataList as $item) {
            $stageMap[$item['stage']] = $item['value'];
        }
        $this->assertEqualsWithDelta(100.0, $stageMap['Prospecting'] ?? -1, 0.01);
        $this->assertEqualsWithDelta(250.0, $stageMap['Closed Won'] ?? -1, 0.01);

        // 2. SalesPipeline with unreadable teamSecret: must throw Forbidden!
        $this->assertThrowsForbidden(
            static fn (): mixed => $factorySales->create(SalesPipeline::class)->run($range, false, $teamSecret->getId()),
            'SalesPipeline must deny filtering by an unreadable teamId.'
        );

        // 3. ByStage: must NOT double-count and must exclude secret deal!
        $byStage = $factorySales->create(ByStage::class)->run($range);
        $this->assertEqualsWithDelta(100.0, $byStage->Prospecting ?? -1, 0.01);

        // 4. ByLeadSource: 100*50% + 250*100% = 300.0 (not 600.0 double-count, not including 9999*50% secret).
        $byLeadSource = $factorySales->create(ByLeadSource::class)->run($range);
        $this->assertEqualsWithDelta(300.0, $byLeadSource->{'Web Site'} ?? -1, 0.01);

        // 5. SalesByMonth: 250.0 (not 500.0 double-count).
        $salesByMonth = $factorySales->create(SalesByMonth::class)->run($range);
        $this->assertEqualsWithDelta(250.0, $salesByMonth->dataMap['2030-06'] ?? -1, 0.01);

        // 6. Restricted user with Opportunity.stage read=no: all 4 reports must throw Forbidden!
        $this->auth('bug63_no_stage');
        $appRestricted = $this->createApplication();
        $factoryRestricted = $appRestricted->getContainer()->getByClass(\Espo\Core\InjectableFactory::class);

        $this->assertThrowsForbidden(
            static fn (): mixed => $factoryRestricted->create(SalesPipeline::class)->run($range, false, null),
            'SalesPipeline must deny when stage READ is forbidden.'
        );
        $this->assertThrowsForbidden(
            static fn (): mixed => $factoryRestricted->create(ByStage::class)->run($range),
            'ByStage must deny when stage READ is forbidden.'
        );
        $this->assertThrowsForbidden(
            static fn (): mixed => $factoryRestricted->create(ByLeadSource::class)->run($range),
            'ByLeadSource must deny when stage READ is forbidden.'
        );
        $this->assertThrowsForbidden(
            static fn (): mixed => $factoryRestricted->create(SalesByMonth::class)->run($range),
            'SalesByMonth must deny when stage READ is forbidden.'
        );
    }

    public function testBug64TargetListUnlinkAllEnforcesScopeLinkFieldAndPerRecordForeignAcl(): void
    {
        $em = $this->getEntityManager();

        $userOwnContacts = $this->createUser('bug64_own_contacts', [
            'data' => [
                TargetList::ENTITY_TYPE => [
                    'read' => Table::LEVEL_ALL,
                    'edit' => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    'read' => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $this->createUser('bug64_no_contacts', [
            'data' => [
                TargetList::ENTITY_TYPE => [
                    'read' => Table::LEVEL_ALL,
                    'edit' => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    'read' => Table::LEVEL_NO,
                ],
            ],
        ]);

        $this->createUser('bug64_forbidden_link', [
            'data' => [
                TargetList::ENTITY_TYPE => [
                    'read' => Table::LEVEL_ALL,
                    'edit' => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    'read' => Table::LEVEL_ALL,
                ],
            ],
            'fieldData' => [
                Contact::ENTITY_TYPE => [
                    'targetLists' => ['edit' => Table::LEVEL_NO],
                ],
            ],
        ]);

        $targetList = $em->createEntity(TargetList::ENTITY_TYPE, ['name' => 'Bug64 List']);

        $contactOwn = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Own',
            'lastName' => 'Contact',
            'assignedUserId' => $userOwnContacts->getId(),
        ]);
        $contactAdmin = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Admin',
            'lastName' => 'SecretContact',
            'assignedUserId' => '1',
        ]);

        $em->getRDBRepositoryByClass(TargetList::class)
            ->getRelation($targetList, 'contacts')
            ->relate($contactOwn);
        $em->getRDBRepositoryByClass(TargetList::class)
            ->getRelation($targetList, 'contacts')
            ->relate($contactAdmin);

        // 1. User with Contact: read=no -> Forbidden, both contacts remain linked.
        $this->auth('bug64_no_contacts');
        $appNo = $this->createApplication();
        $serviceNo = $appNo->getContainer()->getByClass(\Espo\Core\InjectableFactory::class)->create(TargetListRecordService::class);
        $this->assertThrowsForbidden(
            static fn (): mixed => $serviceNo->unlinkAll($targetList->getId(), 'contacts'),
            'TargetList::unlinkAll must reject users without Contact READ scope.'
        );
        $this->assertEqualsCanonicalizing(
            [$contactOwn->getId(), $contactAdmin->getId()],
            $this->fetchLinkedContactIds($targetList)
        );

        // 2. User with Contact.targetLists edit=no -> Forbidden, both contacts remain linked.
        $this->auth('bug64_forbidden_link');
        $appForb = $this->createApplication();
        $serviceForb = $appForb->getContainer()->getByClass(\Espo\Core\InjectableFactory::class)->create(TargetListRecordService::class);
        $this->assertThrowsForbidden(
            static fn (): mixed => $serviceForb->unlinkAll($targetList->getId(), 'contacts'),
            'TargetList::unlinkAll must reject when Contact.targetLists EDIT is forbidden.'
        );
        $this->assertEqualsCanonicalizing(
            [$contactOwn->getId(), $contactAdmin->getId()],
            $this->fetchLinkedContactIds($targetList)
        );

        // 3. User with Contact: read=own -> ONLY unlinks own contact, preserves admin's unreadable contact!
        $this->auth('bug64_own_contacts');
        $appOwn = $this->createApplication();
        $serviceOwn = $appOwn->getContainer()->getByClass(\Espo\Core\InjectableFactory::class)->create(TargetListRecordService::class);
        $serviceOwn->unlinkAll($targetList->getId(), 'contacts');

        $this->assertSame(
            [$contactAdmin->getId()],
            $this->fetchLinkedContactIds($targetList),
            'TargetList::unlinkAll must preserve unreadable foreign contacts while unlinking authorized contacts.'
        );
    }

    /**
     * @return Reminder[]
     */
    private function fetchMeetingReminders(string $meetingId): array
    {
        $collection = $this->getEntityManager()
            ->getRDBRepositoryByClass(Reminder::class)
            ->where([
                'entityType' => Meeting::ENTITY_TYPE,
                'entityId' => $meetingId,
            ])
            ->order('seconds')
            ->find();

        return iterator_to_array($collection, false);
    }

    /**
     * @return string[]
     */
    private function fetchLinkedContactIds(TargetList $targetList): array
    {
        $collection = $this->getEntityManager()
            ->getRDBRepositoryByClass(TargetList::class)
            ->getRelation($targetList, 'contacts')
            ->find();

        $ids = [];
        foreach ($collection as $contact) {
            $ids[] = $contact->getId();
        }

        return $ids;
    }

    private function assertThrowsForbidden(callable $fn, string $message): void
    {
        try {
            $fn();
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
            return;
        }

        $this->fail($message);
    }
}
