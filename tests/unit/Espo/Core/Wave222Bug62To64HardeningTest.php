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

use DateTimeImmutable;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Binding\BindingContainer;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\Date;
use Espo\Core\FieldProcessing\Loader\Params as LoaderParams;
use Espo\Core\FieldProcessing\Reminder\Loader as ReminderLoader;
use Espo\Core\FieldProcessing\Reminder\Saver;
use Espo\Core\FieldProcessing\Saver\Params as SaverParams;
use Espo\Core\HookManager;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\DateTime\Clock;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Preferences;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\Entities\Reminder;
use Espo\Modules\Crm\Entities\TargetList;
use Espo\Modules\Crm\Tools\Opportunity\Report\ByLeadSource;
use Espo\Modules\Crm\Tools\Opportunity\Report\ByStage;
use Espo\Modules\Crm\Tools\Opportunity\Report\DateRange;
use Espo\Modules\Crm\Tools\Opportunity\Report\SalesByMonth;
use Espo\Modules\Crm\Tools\Opportunity\Report\SalesPipeline;
use Espo\Modules\Crm\Tools\Opportunity\Report\Util as OpportunityReportUtil;
use Espo\Modules\Crm\Tools\TargetList\MetadataProvider as TargetListMetadataProvider;
use Espo\Modules\Crm\Tools\TargetList\RecordService as TargetListRecordService;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Delete;
use Espo\ORM\Query\Insert;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use stdClass;

class Wave222Bug62To64HardeningTest extends TestCase
{
    public function testBug62NonAttendeeReminderEditDoesNotDuplicateExistingAttendeesReminders(): void
    {
        $executedInserts = [];
        $executedDeletes = [];

        $existingRows = [
            ['userId' => 'user-a', 'type' => Reminder::TYPE_POPUP, 'seconds' => 600],
            ['userId' => 'user-b', 'type' => Reminder::TYPE_EMAIL, 'seconds' => 1200],
        ];

        $saver = $this->createReminderSaver(
            currentUserId: 'user-non-attendee',
            existingRows: $existingRows,
            preferencesMap: [
                'user-a' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300]],
                'user-b' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300]],
            ],
            executedInserts: $executedInserts,
            executedDeletes: $executedDeletes
        );

        $meeting = $this->createMeetingEntity(
            id: 'meeting-1',
            isNew: false,
            dateStart: '2030-05-01 10:00:00',
            fetchedDateStart: '2030-05-01 10:00:00',
            usersIds: ['user-a', 'user-b'],
            fetchedUsersIds: ['user-a', 'user-b'],
            hasReminders: true,
            remindersChanged: true,
            reminders: [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 900]]
        );

        $saver->process($meeting, SaverParams::create());

        $this->assertSame([], $executedInserts, 'Non-attendee reminder edit must not insert duplicate reminders for attendees.');
        $this->assertSame([], $executedDeletes, 'Non-attendee reminder edit must not delete any reminders.');
    }

    public function testBug62UnchangedLoadedRemindersDuringUnrelatedEditDoesNotWipeAllReminders(): void
    {
        $executedInserts = [];
        $executedDeletes = [];

        $existingRows = [
            ['userId' => 'user-a', 'type' => Reminder::TYPE_EMAIL, 'seconds' => 900],
            ['userId' => 'user-b', 'type' => Reminder::TYPE_POPUP, 'seconds' => 1800],
        ];

        $saver = $this->createReminderSaver(
            currentUserId: 'user-a',
            existingRows: $existingRows,
            preferencesMap: [
                'user-a' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300]],
                'user-b' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300]],
            ],
            executedInserts: $executedInserts,
            executedDeletes: $executedDeletes
        );

        $meeting = $this->createMeetingEntity(
            id: 'meeting-4',
            isNew: false,
            dateStart: '2030-05-01 10:00:00',
            fetchedDateStart: '2030-05-01 10:00:00',
            usersIds: ['user-a', 'user-b'],
            fetchedUsersIds: ['user-a', 'user-b'],
            hasReminders: true,
            remindersChanged: false,
            reminders: [(object) ['type' => Reminder::TYPE_EMAIL, 'seconds' => 900]]
        );

        $saver->process($meeting, SaverParams::create());

        $this->assertSame([], $executedDeletes, 'Saving with unchanged loaded reminders must not delete reminders.');
        $this->assertSame([], $executedInserts, 'Saving with unchanged loaded reminders must not rewrite reminders.');
    }

    public function testBug62ReschedulingDateStartPreservesSelfAndOtherAttendeesCustomReminders(): void
    {
        $executedInserts = [];
        $executedDeletes = [];

        $existingRows = [
            ['userId' => 'user-a', 'type' => Reminder::TYPE_EMAIL, 'seconds' => 900],
            ['userId' => 'user-b', 'type' => Reminder::TYPE_POPUP, 'seconds' => 1800],
        ];

        $saver = $this->createReminderSaver(
            currentUserId: 'user-a',
            existingRows: $existingRows,
            preferencesMap: [
                'user-a' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300]],
                'user-b' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300]],
            ],
            executedInserts: $executedInserts,
            executedDeletes: $executedDeletes
        );

        $meeting = $this->createMeetingEntity(
            id: 'meeting-2',
            isNew: false,
            dateStart: '2030-05-02 14:00:00',
            fetchedDateStart: '2030-05-01 10:00:00',
            usersIds: ['user-a', 'user-b'],
            fetchedUsersIds: ['user-a', 'user-b'],
            hasReminders: false,
            remindersChanged: false,
            reminders: null
        );

        $saver->process($meeting, SaverParams::create());

        $this->assertCount(1, $executedDeletes);
        $this->assertCount(2, $executedInserts, 'Both current user and other attendee must retain their custom reminders.');

        $byUser = [];
        foreach ($executedInserts as $row) {
            $byUser[$row['userId']][] = [
                'type' => $row['type'],
                'seconds' => $row['seconds'],
                'startAt' => $row['startAt'],
                'remindAt' => $row['remindAt'],
            ];
        }

        $this->assertSame([
            [
                'type' => Reminder::TYPE_EMAIL,
                'seconds' => 900,
                'startAt' => '2030-05-02 14:00:00',
                'remindAt' => '2030-05-02 13:45:00',
            ],
        ], $byUser['user-a'] ?? null, 'Current user custom reminder must be preserved and rescheduled.');

        $this->assertSame([
            [
                'type' => Reminder::TYPE_POPUP,
                'seconds' => 1800,
                'startAt' => '2030-05-02 14:00:00',
                'remindAt' => '2030-05-02 13:30:00',
            ],
        ], $byUser['user-b'] ?? null, 'Other attendee custom reminder must be preserved and rescheduled.');
    }

    public function testBug62AddingNewAttendeePreservesExistingAttendeesAndAppliesPreferencesOnlyToNewAttendee(): void
    {
        $executedInserts = [];
        $executedDeletes = [];

        // user-a has custom reminder; user-b intentionally cleared all reminders (0 rows); user-c is newly added.
        $existingRows = [
            ['userId' => 'user-a', 'type' => Reminder::TYPE_EMAIL, 'seconds' => 600],
        ];

        $saver = $this->createReminderSaver(
            currentUserId: 'user-a',
            existingRows: $existingRows,
            preferencesMap: [
                'user-a' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300]],
                'user-b' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300]],
                'user-c' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 120]],
            ],
            executedInserts: $executedInserts,
            executedDeletes: $executedDeletes
        );

        $meeting = $this->createMeetingEntity(
            id: 'meeting-3',
            isNew: false,
            dateStart: '2030-05-03 10:00:00',
            fetchedDateStart: '2030-05-03 10:00:00',
            usersIds: ['user-a', 'user-b', 'user-c'],
            fetchedUsersIds: ['user-a', 'user-b'],
            hasReminders: false,
            remindersChanged: false,
            reminders: null
        );

        $saver->process($meeting, SaverParams::create());

        // Attendee-only change (dateStart unchanged) must NOT wipe/recreate existing user-a's row (preserves isSubmitted/ID).
        $this->assertCount(1, $executedDeletes);
        $deleteWhere = $executedDeletes[0]->getRaw()['whereClause'] ?? [];
        $this->assertSame(
            [['userId!=' => ['user-a', 'user-b', 'user-c']], ['userId' => null]],
            $deleteWhere['OR'] ?? null
        );

        $byUser = [];
        foreach ($executedInserts as $row) {
            $byUser[$row['userId']][] = [
                'type' => $row['type'],
                'seconds' => $row['seconds'],
            ];
        }

        $this->assertArrayNotHasKey('user-a', $byUser, 'Existing attendee must keep existing reminder row untouched when dateStart is unchanged.');
        $this->assertArrayNotHasKey('user-b', $byUser, 'Existing attendee with explicitly cleared reminders must stay empty.');
        $this->assertSame([['type' => Reminder::TYPE_POPUP, 'seconds' => 120]], $byUser['user-c'] ?? null);
    }

    public function testBug62LoaderSetsFetchedAndSelfAddWithLoadedEmptyRemindersAppliesPreferences(): void
    {
        $executedInserts = [];
        $executedDeletes = [];
        $existingRows = [
            ['userId' => 'user-a', 'type' => Reminder::TYPE_EMAIL, 'seconds' => 600],
        ];

        // 1. Verify Reminder\Loader sets fetched value on existing entity so unrelated updates see unchanged reminders.
        $meetingDefs = $this->createMock(EntityDefs::class);
        $meetingDefs->method('hasField')->with('reminders')->willReturn(true);
        $loaderDefs = $this->createMock(Defs::class);
        $loaderDefs->method('getEntity')->with('Meeting')->willReturn($meetingDefs);

        $loaderRepo = $this->createMock(RDBRepository::class);
        $loaderSelect = $this->createMock(RDBSelectBuilder::class);
        $loaderSelect->method('select')->willReturnSelf();
        $loaderSelect->method('where')->willReturnSelf();
        $loaderSelect->method('distinct')->willReturnSelf();
        $loaderSelect->method('order')->willReturnSelf();
        $loaderSelect->method('find')->willReturn(new EntityCollection([]));
        $loaderRepo->method('select')->willReturn($loaderSelect);

        $loaderEm = $this->createMock(EntityManager::class);
        $loaderEm->method('getDefs')->willReturn($loaderDefs);
        $loaderEm->method('getRDBRepository')->with(Reminder::ENTITY_TYPE)->willReturn($loaderRepo);

        $actingUser = $this->createMock(User::class);
        $actingUser->method('getId')->willReturn('user-self');

        $meeting = $this->createMeetingEntity(
            id: 'meeting-5',
            isNew: false,
            dateStart: '2030-05-03 10:00:00',
            fetchedDateStart: '2030-05-03 10:00:00',
            usersIds: ['user-a'],
            fetchedUsersIds: ['user-a'],
            hasReminders: false,
            remindersChanged: false,
            reminders: null
        );

        $loader = new ReminderLoader($loaderEm, $actingUser);
        $loader->process($meeting, LoaderParams::create());

        $this->assertTrue($meeting->hasFetched('reminders'), 'Reminder\\Loader must set fetched reminders on existing entity.');
        $this->assertFalse($meeting->isAttributeChanged('reminders'), 'Loaded reminders must not appear changed.');

        // 2. Acting user adds themselves to usersIds without modifying reminders -> must receive default preferences.
        $meeting->set('usersIds', ['user-a', 'user-self']);

        $saver = $this->createReminderSaver(
            currentUserId: 'user-self',
            existingRows: $existingRows,
            preferencesMap: [
                'user-self' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 450]],
            ],
            executedInserts: $executedInserts,
            executedDeletes: $executedDeletes
        );

        $saver->process($meeting, SaverParams::create());

        $this->assertCount(1, $executedInserts);
        $this->assertSame('user-self', $executedInserts[0]['userId']);
        $this->assertSame(450, $executedInserts[0]['seconds']);
    }

    public function testBug62ReschedulingFallbackNullSecondsReminderSchedulesForFutureStartNotNow(): void
    {
        $executedInserts = [];
        $executedDeletes = [];

        $existingRows = [
            ['userId' => 'user-a', 'type' => Reminder::TYPE_EMAIL, 'seconds' => null],
        ];

        $saver = $this->createReminderSaver(
            currentUserId: 'user-a',
            existingRows: $existingRows,
            preferencesMap: [],
            executedInserts: $executedInserts,
            executedDeletes: $executedDeletes
        );

        $meeting = $this->createMeetingEntity(
            id: 'meeting-6',
            isNew: false,
            dateStart: '2030-06-01 14:00:00',
            fetchedDateStart: '2030-01-01 00:05:00',
            usersIds: ['user-a'],
            fetchedUsersIds: ['user-a'],
            hasReminders: false,
            remindersChanged: false,
            reminders: null
        );

        $saver->process($meeting, SaverParams::create());

        $this->assertCount(1, $executedInserts);
        $this->assertSame(0, $executedInserts[0]['seconds'], 'Fallback seconds=null row must normalize to 0 on future reschedule.');
        $this->assertSame('2030-06-01 14:00:00', $executedInserts[0]['startAt']);
        $this->assertSame('2030-06-01 14:00:00', $executedInserts[0]['remindAt'], 'Rescheduled fallback reminder must fire at future startAt, not immediately at now.');
    }

    public function testBug63UtilHandleDistinctReportQueryPreservesAclAndJoinsWithoutOuterDoubleCount(): void
    {
        $metadata = $this->createMock(Metadata::class);
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());

        $util = new OpportunityReportUtil($metadata, $entityManager);

        $whereClause = [
            ['stage!=' => ['Closed Lost']],
            ['stage!=' => null],
            ['teamsFilter.id' => 'team-1'],
        ];

        $queryBuilder = SelectBuilder::create()
            ->from(Opportunity::ENTITY_TYPE)
            ->distinct()
            ->join('teams', 'teamsAccess')
            ->where(['teamsAccess.id' => ['team-1', 'team-2']])
            ->select([
                'stage',
                ['SUM:amountConverted', 'amount'],
            ])
            ->group('stage')
            ->where($whereClause)
            ->join('teams', 'teamsFilter');

        $util->handleDistinctReportQueryBuilder($queryBuilder, $whereClause);

        $outer = $queryBuilder->build();

        $this->assertFalse($outer->isDistinct(), 'Outer aggregate query must not stay DISTINCT with joins.');
        $this->assertSame([], $outer->getJoins(), 'Outer aggregate query must not retain team joins that cause SUM double-counting.');
        $this->assertSame([], $outer->getLeftJoins(), 'Outer aggregate query must not retain left joins.');

        $outerWhereRaw = $outer->getWhere()?->getRaw() ?? [];
        $this->assertArrayHasKey('id=s', $outerWhereRaw, 'Outer query must filter by id IN (subquery).');
        $this->assertInstanceOf(Select::class, $outerWhereRaw['id=s']);

        /** @var Select $subQuery */
        $subQuery = $outerWhereRaw['id=s'];

        $this->assertTrue($subQuery->isDistinct(), 'Inner ID subquery must stay DISTINCT.');

        $subJoinAliases = array_map(
            static fn ($join): ?string => $join->getAlias(),
            $subQuery->getJoins()
        );
        $this->assertContains('teamsAccess', $subJoinAliases, 'Inner subquery must preserve ACL team join.');
        $this->assertContains('teamsFilter', $subJoinAliases, 'Inner subquery must preserve teamsFilter join (prevents Unknown column teamsFilter.id).');

        $subWhereJson = json_encode($subQuery->getWhere()?->getRaw());
        $this->assertIsString($subWhereJson);
        $this->assertStringContainsString('teamsAccess.id', $subWhereJson, 'Inner subquery must preserve ACL where clause.');
        $this->assertStringContainsString('teamsFilter.id', $subWhereJson, 'Inner subquery must preserve report where clause.');
    }

    public function testBug63OpportunityReportsEnforceFieldAndTeamReadAcl(): void
    {
        $rangeBetween = new DateRange(
            DateRange::TYPE_BETWEEN,
            Date::fromString('2030-01-01'),
            Date::fromString('2030-12-31')
        );

        // 1. ByStage: denies when stage or closeDate is forbidden.
        $this->assertThrowsForbidden(function () use ($rangeBetween): void {
            $report = $this->createByStageReport(forbiddenFields: ['stage']);
            $report->run($rangeBetween);
        }, 'ByStage must enforce stage READ ACL.');

        $this->assertThrowsForbidden(function () use ($rangeBetween): void {
            $report = $this->createByStageReport(forbiddenFields: ['closeDate']);
            $report->run($rangeBetween);
        }, 'ByStage must enforce closeDate READ ACL when date filter is active.');

        // 2. ByLeadSource: denies when stage, leadSource, probability, amountWeightedConverted, or closeDate is forbidden.
        foreach (['stage', 'leadSource', 'probability', 'amountWeightedConverted', 'closeDate'] as $field) {
            $this->assertThrowsForbidden(function () use ($rangeBetween, $field): void {
                $report = $this->createByLeadSourceReport(forbiddenFields: [$field]);
                $report->run($rangeBetween);
            }, "ByLeadSource must enforce '$field' READ ACL.");
        }

        // 3. SalesByMonth: denies when stage or closeDate is forbidden.
        foreach (['stage', 'closeDate'] as $field) {
            $this->assertThrowsForbidden(function () use ($rangeBetween, $field): void {
                $report = $this->createSalesByMonthReport(forbiddenFields: [$field]);
                $report->run($rangeBetween);
            }, "SalesByMonth must enforce '$field' READ ACL.");
        }

        // 4. SalesPipeline: denies when stage/lastStage/closeDate/teams/Team scope/team record READ is forbidden.
        $this->assertThrowsForbidden(function () use ($rangeBetween): void {
            $report = $this->createSalesPipelineReport(forbiddenFields: ['stage']);
            $report->run($rangeBetween, false, null);
        }, 'SalesPipeline must enforce stage READ ACL.');

        $this->assertThrowsForbidden(function () use ($rangeBetween): void {
            $report = $this->createSalesPipelineReport(forbiddenFields: ['lastStage']);
            $report->run($rangeBetween, true, null);
        }, 'SalesPipeline with useLastStage=true must enforce lastStage READ ACL.');

        $this->assertThrowsForbidden(function () use ($rangeBetween): void {
            $report = $this->createSalesPipelineReport(forbiddenFields: ['closeDate']);
            $report->run($rangeBetween, false, null);
        }, 'SalesPipeline must enforce closeDate READ ACL.');

        $this->assertThrowsForbidden(function () use ($rangeBetween): void {
            $report = $this->createSalesPipelineReport(forbiddenFields: ['teams']);
            $report->run($rangeBetween, false, 'team-secret');
        }, 'SalesPipeline with teamId must enforce Opportunity.teams field READ ACL.');

        $this->assertThrowsForbidden(function () use ($rangeBetween): void {
            $report = $this->createSalesPipelineReport(teamScopeReadable: false);
            $report->run($rangeBetween, false, 'team-secret');
        }, 'SalesPipeline with teamId must enforce Team scope READ ACL.');

        $this->assertThrowsForbidden(function () use ($rangeBetween): void {
            $report = $this->createSalesPipelineReport(teamEntityReadable: false);
            $report->run($rangeBetween, false, 'team-secret');
        }, 'SalesPipeline with teamId must enforce record-level Team READ ACL.');
    }

    public function testBug64TargetListUnlinkAllEnforcesScopeLinkFieldAndPerRecordForeignAcl(): void
    {
        // A. Scope EDIT denied -> Forbidden BEFORE querying TargetList by ID (prevents ID oracle).
        $emA = $this->createMock(EntityManager::class);
        $emA->expects($this->never())->method('getRDBRepositoryByClass');

        $aclA = $this->createMock(Acl::class);
        $aclA->method('checkScope')->willReturn(false);

        $serviceA = new TargetListRecordService(
            $emA,
            $aclA,
            $this->createMock(HookManager::class),
            $this->createTargetListMetadataProvider()
        );

        $this->assertThrowsForbidden(
            static fn (): mixed => $serviceA->unlinkAll('tl-nonexistent', 'contacts'),
            'TargetList::unlinkAll must reject users without TargetList EDIT scope before fetching by ID.'
        );

        // B. Foreign Contact.targetLists link/field EDIT forbidden -> Forbidden, zero UPDATEs.
        $executedUpdatesB = [];
        $serviceB = $this->createTargetListServiceScenario(
            foreignScopeRead: true,
            forbiddenEditLinksByScope: ['Contact' => ['targetLists']],
            linkedContacts: [['id' => 'c-1', 'readable' => true]],
            executedUpdates: $executedUpdatesB
        );

        $this->assertThrowsForbidden(
            static fn (): mixed => $serviceB->unlinkAll('tl-1', 'contacts'),
            'TargetList::unlinkAll must reject when foreign link Contact.targetLists EDIT is forbidden.'
        );
        $this->assertSame([], $executedUpdatesB);

        // C. Foreign Contact scope READ denied -> Forbidden, zero UPDATEs.
        $executedUpdatesC = [];
        $serviceC = $this->createTargetListServiceScenario(
            foreignScopeRead: false,
            forbiddenEditLinksByScope: [],
            linkedContacts: [['id' => 'c-1', 'readable' => false]],
            executedUpdates: $executedUpdatesC
        );

        $this->assertThrowsForbidden(
            static fn (): mixed => $serviceC->unlinkAll('tl-1', 'contacts'),
            'TargetList::unlinkAll must reject when foreign scope Contact READ is denied.'
        );
        $this->assertSame([], $executedUpdatesC);

        // D. Partial foreign READ (Contact: read=own) -> ONLY unlinks readable contact c-own, preserves c-admin!
        $executedUpdatesD = [];
        $serviceD = $this->createTargetListServiceScenario(
            foreignScopeRead: true,
            forbiddenEditLinksByScope: [],
            linkedContacts: [
                ['id' => 'c-own', 'readable' => true],
                ['id' => 'c-admin', 'readable' => false],
            ],
            executedUpdates: $executedUpdatesD
        );

        $serviceD->unlinkAll('tl-1', 'contacts');

        $this->assertCount(1, $executedUpdatesD, 'Must execute scoped batch UPDATE for authorized contact IDs only.');
        $whereRaw = $executedUpdatesD[0]->getRaw()['whereClause'] ?? [];
        $this->assertSame('tl-1', $whereRaw['targetListId'] ?? null);
        $this->assertSame(['c-own'], $whereRaw['contactId'] ?? null, 'Must only unlink authorized foreign IDs, never unreadable c-admin.');
        $this->assertSame('active', $whereRaw['customCondition'] ?? null, 'Batch UPDATE must preserve RelationDefs::getConditions().');
    }

    /**
     * @param array<int, array{userId: string, type: string, seconds: ?int}> $existingRows
     * @param array<string, stdClass[]> $preferencesMap
     * @param array<int, array<string, mixed>> $executedInserts
     * @param array<int, Delete> $executedDeletes
     */
    private function createReminderSaver(
        string $currentUserId,
        array &$existingRows,
        array $preferencesMap,
        array &$executedInserts,
        array &$executedDeletes
    ): Saver {
        $reminderDefs = $this->createMock(EntityDefs::class);
        $typeField = $this->createMock(FieldDefs::class);
        $typeField->method('getParam')->with('options')->willReturn([Reminder::TYPE_POPUP, Reminder::TYPE_EMAIL]);
        $reminderDefs->method('getField')->with('type')->willReturn($typeField);

        $meetingDefs = $this->createMock(EntityDefs::class);
        $meetingDefs->method('hasField')->with('reminders')->willReturn(true);
        $remindersField = $this->createMock(FieldDefs::class);
        $remindersField->method('getParam')->with('dateField')->willReturn('dateStart');
        $meetingDefs->method('getField')->with('reminders')->willReturn($remindersField);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturnCallback(
            static fn (string $entityType): EntityDefs => match ($entityType) {
                Reminder::ENTITY_TYPE => $reminderDefs,
                'Meeting' => $meetingDefs,
                default => throw new \RuntimeException("Unexpected entityType: $entityType"),
            }
        );

        $reminderRepo = $this->createMock(RDBRepository::class);
        $reminderRepo->method('select')->willReturnCallback(
            function () use (&$existingRows): RDBSelectBuilder {
                $filterUserId = null;

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('select')->willReturnSelf();
                $builder->method('where')->willReturnCallback(
                    function ($clause) use (&$filterUserId, $builder): RDBSelectBuilder {
                        if (is_array($clause) && isset($clause['userId']) && is_string($clause['userId'])) {
                            $filterUserId = $clause['userId'];
                        }
                        return $builder;
                    }
                );
                $builder->method('distinct')->willReturnSelf();
                $builder->method('order')->willReturnSelf();
                $builder->method('find')->willReturnCallback(
                    function () use (&$existingRows, &$filterUserId): EntityCollection {
                        $items = [];
                        foreach ($existingRows as $row) {
                            if ($filterUserId !== null && $row['userId'] !== $filterUserId) {
                                continue;
                            }
                            $r = $this->createMock(Reminder::class);
                            $r->method('get')->willReturnCallback(
                                static fn (string $attr): mixed => $row[$attr] ?? null
                            );
                            $r->method('getUserId')->willReturn($row['userId']);
                            $r->method('getType')->willReturn($row['type']);
                            $r->method('getSeconds')->willReturn((int) ($row['seconds'] ?? 0));
                            $items[] = $r;
                        }

                        /** @var EntityCollection<Reminder> */
                        return new EntityCollection($items);
                    }
                );

                return $builder;
            }
        );

        $preferencesRepo = $this->createMock(RDBRepository::class);
        $preferencesRepo->method('getById')->willReturnCallback(
            function (string $userId) use ($preferencesMap): ?Preferences {
                if (!isset($preferencesMap[$userId])) {
                    return null;
                }
                $pref = $this->createMock(Preferences::class);
                $pref->method('get')->willReturnCallback(
                    static fn (string $attr): mixed => $attr === 'defaultReminders' ? $preferencesMap[$userId] : null
                );
                return $pref;
            }
        );

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function ($query) use (&$existingRows, &$executedInserts, &$executedDeletes): PDOStatement {
                if ($query instanceof Delete) {
                    $executedDeletes[] = $query;
                    $where = $query->getRaw()['whereClause'] ?? [];
                    if (isset($where['userId'])) {
                        $existingRows = array_values(array_filter(
                            $existingRows,
                            static fn (array $row): bool => $row['userId'] !== $where['userId']
                        ));
                    } elseif (isset($where['userId!=']) && is_array($where['userId!='])) {
                        $keep = $where['userId!='];
                        $existingRows = array_values(array_filter(
                            $existingRows,
                            static fn (array $row): bool => in_array($row['userId'], $keep, true)
                        ));
                    } else {
                        $existingRows = [];
                    }
                } elseif ($query instanceof Insert) {
                    $values = $query->getRaw()['values'] ?? [];
                    if (is_array($values)) {
                        $executedInserts[] = $values;
                    }
                }

                return $this->createMock(PDOStatement::class);
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('getRDBRepository')->with(Reminder::ENTITY_TYPE)->willReturn($reminderRepo);
        $entityManager->method('getRepositoryByClass')->with(Preferences::class)->willReturn($preferencesRepo);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $idCounter = 0;
        $idGenerator = $this->createMock(RecordIdGenerator::class);
        $idGenerator->method('generate')->willReturnCallback(
            static function () use (&$idCounter): string {
                return 'rem-' . (++$idCounter);
            }
        );

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($currentUserId);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn([]);

        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('2030-01-01 00:00:00'));

        return new Saver($entityManager, $idGenerator, $user, $metadata, $clock);
    }

    /**
     * @param string[] $usersIds
     * @param string[] $fetchedUsersIds
     * @param ?stdClass[] $reminders
     */
    private function createMeetingEntity(
        string $id,
        bool $isNew,
        string $dateStart,
        ?string $fetchedDateStart,
        array $usersIds,
        array $fetchedUsersIds,
        bool $hasReminders,
        bool $remindersChanged,
        ?array $reminders
    ): CoreEntity {
        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'dateStart' => ['type' => Entity::DATETIME],
                'status' => ['type' => Entity::VARCHAR],
                'usersIds' => [
                    'type' => Entity::JSON_ARRAY,
                    'notStorable' => true,
                    'isLinkMultipleIdList' => true,
                ],
                'usersNames' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
                'reminders' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
            ],
            'fields' => [
                'users' => ['type' => 'linkMultiple'],
                'reminders' => ['type' => 'jsonArray'],
            ],
            'relations' => [
                'users' => ['type' => Entity::MANY_MANY, 'entity' => 'User'],
            ],
        ];

        $entity = new CoreEntity('Meeting', $defs);
        $entity->set('id', $id);
        $entity->set('status', 'Planned');
        $entity->set('dateStart', $fetchedDateStart);
        $entity->set('usersIds', $fetchedUsersIds);

        if ($hasReminders && !$remindersChanged) {
            $entity->set('reminders', $reminders);
        }

        if (!$isNew) {
            $entity->setAsNotNew();
            $entity->updateFetchedValues();
        }

        $entity->set('dateStart', $dateStart);
        $entity->set('usersIds', $usersIds);

        if ($hasReminders && $remindersChanged) {
            $entity->set('reminders', $reminders);
        }

        return $entity;
    }

    /**
     * @param string[] $forbiddenFields
     */
    private function createByStageReport(array $forbiddenFields): ByStage
    {
        [$acl, $config, $metadata, $em, $sbf, $util] = $this->createOpportunityReportDeps($forbiddenFields);
        return new ByStage($acl, $config, $metadata, $em, $sbf, $util);
    }

    /**
     * @param string[] $forbiddenFields
     */
    private function createByLeadSourceReport(array $forbiddenFields): ByLeadSource
    {
        [$acl, $config, $metadata, $em, $sbf, $util] = $this->createOpportunityReportDeps($forbiddenFields);
        return new ByLeadSource($acl, $config, $metadata, $em, $sbf, $util);
    }

    /**
     * @param string[] $forbiddenFields
     */
    private function createSalesByMonthReport(array $forbiddenFields): SalesByMonth
    {
        [$acl, $config, $metadata, $em, $sbf, $util] = $this->createOpportunityReportDeps($forbiddenFields);
        return new SalesByMonth($acl, $config, $em, $sbf, $util);
    }

    /**
     * @param string[] $forbiddenFields
     */
    private function createSalesPipelineReport(
        array $forbiddenFields = [],
        bool $teamScopeReadable = true,
        bool $teamEntityReadable = true
    ): SalesPipeline {
        [$acl, $config, $metadata, $em, $sbf, $util] = $this->createOpportunityReportDeps(
            $forbiddenFields,
            $teamScopeReadable,
            $teamEntityReadable
        );
        return new SalesPipeline($acl, $config, $metadata, $em, $sbf, $util);
    }

    /**
     * @param string[] $forbiddenFields
     * @return array{Acl, Config, Metadata, EntityManager, SelectBuilderFactory, OpportunityReportUtil}
     */
    private function createOpportunityReportDeps(
        array $forbiddenFields = [],
        bool $teamScopeReadable = true,
        bool $teamEntityReadable = true
    ): array {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            static fn (string $scope): bool => match ($scope) {
                Opportunity::ENTITY_TYPE => true,
                Team::ENTITY_TYPE => $teamScopeReadable,
                default => false,
            }
        );
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => !in_array($field, $forbiddenFields, true)
        );
        $acl->method('checkLink')->willReturnCallback(
            static fn (string $scope, string $link): bool => !in_array($link, $forbiddenFields, true)
        );
        $acl->method('checkEntityRead')->willReturn($teamEntityReadable);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(0);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn ($path): mixed => match ($path) {
                'entityDefs.Opportunity.fields.stage.options' => ['Prospecting', 'Closed Won', 'Closed Lost'],
                ['entityDefs', Opportunity::ENTITY_TYPE, 'fields', 'stage', 'probabilityMap'] => [
                    'Prospecting' => 10,
                    'Closed Won' => 100,
                    'Closed Lost' => 0,
                ],
                'entityDefs.Lead.fields.source.options' => ['Web', 'Email'],
                default => [],
            }
        );

        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetchAll')->willReturn([]);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturn($sth);

        $team = $this->createMock(Team::class);
        $team->method('getId')->willReturn('team-secret');

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => $type === Team::ENTITY_TYPE ? $team : null
        );

        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->method('from')->willReturnSelf();
        $coreSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $coreSelectBuilder->method('buildQueryBuilder')->willReturnCallback(
            static fn (): SelectBuilder => SelectBuilder::create()->from(Opportunity::ENTITY_TYPE)
        );

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSelectBuilder);

        $util = new OpportunityReportUtil($metadata, $em);

        return [$acl, $config, $metadata, $em, $sbf, $util];
    }

    private function createTargetListMetadataProvider(): TargetListMetadataProvider
    {
        $provider = $this->createMock(TargetListMetadataProvider::class);
        $provider->method('getTargetLinkList')->willReturn(['accounts', 'contacts', 'leads', 'users']);
        return $provider;
    }

    /**
     * @param array<string, string[]> $forbiddenEditLinksByScope
     * @param array<int, array{id: string, readable: bool}> $linkedContacts
     * @param array<int, Update> $executedUpdates
     */
    private function createTargetListServiceScenario(
        bool $foreignScopeRead,
        array $forbiddenEditLinksByScope,
        array $linkedContacts,
        array &$executedUpdates
    ): TargetListRecordService {
        $targetList = new TargetList(TargetList::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
            ],
            'relations' => [
                'contacts' => [
                    'type' => Entity::MANY_MANY,
                    'entity' => 'Contact',
                    'foreign' => 'targetLists',
                    'relationName' => 'contactTargetList',
                    'midKeys' => ['targetListId', 'contactId'],
                ],
            ],
        ]);
        $targetList->set('id', 'tl-1');
        $targetList->setAsNotNew();

        $relationDefs = $this->createMock(RelationDefs::class);
        $relationDefs->method('getType')->willReturn(Entity::MANY_MANY);
        $relationDefs->method('isManyToMany')->willReturn(true);
        $relationDefs->method('hasForeignEntityType')->willReturn(true);
        $relationDefs->method('getForeignEntityType')->willReturn('Contact');
        $relationDefs->method('hasForeignRelationName')->willReturn(true);
        $relationDefs->method('getForeignRelationName')->willReturn('targetLists');
        $relationDefs->method('getRelationshipName')->willReturn('contactTargetList');
        $relationDefs->method('hasMidKey')->willReturn(true);
        $relationDefs->method('getMidKey')->willReturn('targetListId');
        $relationDefs->method('hasForeignMidKey')->willReturn(true);
        $relationDefs->method('getForeignMidKey')->willReturn('contactId');
        $relationDefs->method('getConditions')->willReturn(['customCondition' => 'active']);

        $tlEntityDefs = $this->createMock(EntityDefs::class);
        $tlEntityDefs->method('tryGetRelation')->with('contacts')->willReturn($relationDefs);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with(TargetList::ENTITY_TYPE)->willReturn($tlEntityDefs);

        $readableById = [];
        $contactEntities = [];
        foreach ($linkedContacts as $item) {
            $readableById[$item['id']] = $item['readable'];
            $contact = $this->createMock(Entity::class);
            $contact->method('getEntityType')->willReturn('Contact');
            $contact->method('getId')->willReturn($item['id']);
            $contactEntities[] = $contact;
        }

        $relSelectBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $relSelectBuilder->method('order')->willReturnSelf();
        $relSelectBuilder->method('limit')->willReturnSelf();
        $relSelectBuilder->method('where')->willReturnSelf();
        $relSelectBuilder->method('find')->willReturnCallback(
            static fn (): EntityCollection => new EntityCollection($contactEntities)
        );

        $relation = $this->createMock(RDBRelation::class);
        $relation->method('order')->willReturn($relSelectBuilder);
        $relation->method('clone')->willReturn($relSelectBuilder);

        $tlRepo = $this->createMock(RDBRepository::class);
        $tlRepo->method('getById')->with('tl-1')->willReturn($targetList);
        $tlRepo->method('getRelation')->with($targetList, 'contacts')->willReturn($relation);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function ($query) use (&$executedUpdates): PDOStatement {
                if ($query instanceof Update) {
                    $executedUpdates[] = $query;
                }
                return $this->createMock(PDOStatement::class);
            }
        );

        $txMgr = $this->createMock(TransactionManager::class);
        $txMgr->method('run')->willReturnCallback(static fn (\Closure $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepositoryByClass')->with(TargetList::class)->willReturn($tlRepo);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getTransactionManager')->willReturn($txMgr);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool => match ($scope) {
                TargetList::ENTITY_TYPE => true,
                'Contact' => $foreignScopeRead,
                default => false,
            }
        );
        $acl->method('check')->willReturnCallback(
            static function ($subject, ?string $action = null) use ($targetList, $readableById): bool {
                if ($subject === $targetList) {
                    return true;
                }
                if ($subject instanceof Entity) {
                    return $readableById[$subject->getId()] ?? false;
                }
                return false;
            }
        );
        $acl->method('checkLink')->willReturnCallback(
            static fn (string $scope, string $link): bool => !in_array($link, $forbiddenEditLinksByScope[$scope] ?? [], true)
        );
        $acl->method('getScopeForbiddenLinkList')->willReturnCallback(
            static fn (string $scope): array => $forbiddenEditLinksByScope[$scope] ?? []
        );
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeRestrictedLinkList')->willReturn([]);
        $acl->method('getScopeRestrictedFieldList')->willReturn([]);
        $acl->method('getMapData')->willReturn((object) []);
        $acl->method('checkAdmin')->willReturn(false);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn ($path): mixed => match ($path) {
                'recordDefs.TargetList.relationships.contacts.linkRequiredForeignAccess',
                ['recordDefs', TargetList::ENTITY_TYPE, 'relationships', 'contacts', 'linkRequiredForeignAccess'] => Table::ACTION_READ,
                default => null,
            }
        );

        $linkCheck = $this->createMock(LinkCheck::class);
        $linkCheck->method('processUnlinkForeign')->willReturnCallback(
            static function (Entity $e, string $link, Entity $foreign) use ($readableById): void {
                if (!($readableById[$foreign->getId()] ?? false)) {
                    throw new Forbidden();
                }
            }
        );

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(false);
        $user->method('hasId')->willReturn(true);
        $user->method('getId')->willReturn('u-tl-1');

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            function (string $className, BindingContainer $binding) use ($linkCheck, $acl, $user): LinkCheck {
                $this->assertSame(LinkCheck::class, $className);
                $this->assertTrue($binding->hasByInterface(Acl::class));
                $this->assertSame($acl, $binding->getByInterface(Acl::class)->getValue());
                $this->assertTrue($binding->hasByInterface(User::class));
                $this->assertSame($user, $binding->getByInterface(User::class)->getValue());

                return $linkCheck;
            }
        );

        return new TargetListRecordService(
            $em,
            $acl,
            $this->createMock(HookManager::class),
            $this->createTargetListMetadataProvider(),
            $injectableFactory,
            $metadata,
            $user
        );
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
