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

use Closure;
use DateTimeImmutable;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldProcessing\Loader\Params as LoaderParams;
use Espo\Core\FieldProcessing\Reminder\Loader as ReminderLoader;
use Espo\Core\FieldProcessing\Reminder\Saver as ReminderSaver;
use Espo\Core\FieldProcessing\Saver\Params as SaverParams;
use Espo\Core\FieldValidation\Validator\Data as ValidatorData;
use Espo\Core\HookManager;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\Deleted\RestorerFactory;
use Espo\Core\Utils\DateTime\Clock;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\Modules\Crm\Classes\FieldValidators\Event\Reminders\Valid as RemindersValidator;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Reminder;
use Espo\Modules\Crm\Entities\TargetList;
use Espo\Modules\Crm\Tools\Opportunity\Report\DateRange;
use Espo\Modules\Crm\Tools\Opportunity\Report\Util as ReportUtil;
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
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Wave #226b: Deep Audit HIGH #2, QA [18:05] #222 red-team 4M, and Deep Audit MEDIUM #6/#7/#8
 * across Reminder/{Loader,Saver}, Event/Reminders/Valid, TargetList/RecordService, and Opportunity/Report/Util.
 */
class Wave226bReminderTargetListReportUtilTest extends TestCase
{
    public function testReminderSaverNeverCreatesRemindersOnCompletedOrCanceledStatusEvenWhenUnchanged(): void
    {
        $inserts = [];
        $deletes = [];

        $saver = $this->createReminderSaver(
            currentUserId: 'user-a',
            existingRows: [['userId' => 'user-a', 'type' => Reminder::TYPE_EMAIL, 'seconds' => 600]],
            preferencesMap: [
                'user-a' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300]],
                'user-b' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300]],
            ],
            inserts: $inserts,
            deletes: $deletes,
        );

        // 1a. Existing Meeting ALREADY in status='Held' (status unchanged!) has dateStart rescheduled
        //     and a new attendee added -> MUST NOT create reminders and MUST clean up stale rows!
        $heldExisting = $this->createMeeting(
            id: 'm-held-1',
            isNew: false,
            status: 'Held',
            fetchedStatus: 'Held',
            dateStart: '2030-07-02 10:00:00',
            fetchedDateStart: '2030-07-01 10:00:00',
            usersIds: ['user-a', 'user-b'],
            fetchedUsersIds: ['user-a'],
        );
        $saver->process($heldExisting, SaverParams::create());
        $this->assertSame(
            [],
            $inserts,
            'Wave #226b: Editing dateStart/users on already-Held event (status unchanged) must NOT create reminders.'
        );
        $this->assertNotEmpty($deletes, 'Existing completed/canceled event should clean up any stale reminders.');

        // 1b. Editing reminders explicitly on an already-Held event (status unchanged!) -> MUST NOT create reminders!
        $inserts = [];
        $deletes = [];
        $heldRemindersEdit = $this->createMeeting(
            id: 'm-held-2',
            isNew: false,
            status: 'Held',
            fetchedStatus: 'Held',
            dateStart: '2030-07-01 10:00:00',
            fetchedDateStart: '2030-07-01 10:00:00',
            usersIds: ['user-a'],
            fetchedUsersIds: ['user-a'],
        );
        $heldRemindersEdit->set('reminders', [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 600]]);
        $saver->process($heldRemindersEdit, SaverParams::create());
        $this->assertSame(
            [],
            $inserts,
            'Wave #226b: Editing reminders on already-Held event (status unchanged) must NOT create reminders.'
        );

        // 1c. Brand-new Meeting created directly in status='Not Held' -> MUST NOT create reminders!
        $inserts = [];
        $deletes = [];
        $canceledNew = $this->createMeeting(
            id: 'm-canceled-new',
            isNew: true,
            status: 'Not Held',
            fetchedStatus: null,
            dateStart: '2030-07-02 10:00:00',
            fetchedDateStart: null,
            usersIds: ['user-a'],
            fetchedUsersIds: [],
        );
        $saver->process($canceledNew, SaverParams::create());
        $this->assertSame(
            [],
            $inserts,
            'Wave #226b: Creating an event directly in canceled/completed status must NOT create reminders.'
        );
    }

    public function testReminderLoaderNotWrittenPreservesExplicitEmptyRemindersOnSelfAddAndReopen(): void
    {
        // Loader must populate reminders WITHOUT setting writtenMap['reminders'] = true.
        $meetingDefs = $this->createMock(EntityDefs::class);
        $meetingDefs->method('hasField')->with('reminders')->willReturn(true);
        $loaderDefs = $this->createMock(Defs::class);
        $loaderDefs->method('getEntity')->with('Meeting')->willReturn($meetingDefs);

        $orderArgs = [];
        $loaderSelect = $this->createMock(RDBSelectBuilder::class);
        $loaderSelect->method('select')->willReturnSelf();
        $loaderSelect->method('where')->willReturnSelf();
        $loaderSelect->method('distinct')->willReturnSelf();
        $loaderSelect->method('order')->willReturnCallback(
            static function (string $col) use (&$orderArgs, $loaderSelect): RDBSelectBuilder {
                $orderArgs[] = $col;

                return $loaderSelect;
            }
        );
        $loaderSelect->method('find')->willReturn(new EntityCollection([]));

        $loaderRepo = $this->createMock(RDBRepository::class);
        $loaderRepo->method('select')->willReturn($loaderSelect);
        $loaderEm = $this->createMock(EntityManager::class);
        $loaderEm->method('getDefs')->willReturn($loaderDefs);
        $loaderEm->method('getRDBRepository')->with(Reminder::ENTITY_TYPE)->willReturn($loaderRepo);

        $userSelf = $this->createMock(User::class);
        $userSelf->method('getId')->willReturn('user-self');

        $meeting = $this->createMeeting(
            id: 'm-self-1',
            isNew: false,
            status: 'Planned',
            fetchedStatus: 'Planned',
            dateStart: '2030-07-01 10:00:00',
            fetchedDateStart: '2030-07-01 10:00:00',
            usersIds: ['user-a'],
            fetchedUsersIds: ['user-a'],
        );

        $loader = new ReminderLoader($loaderEm, $userSelf);
        $loader->process($meeting, LoaderParams::create());

        $this->assertTrue($meeting->has('reminders'));
        $this->assertTrue($meeting->hasFetched('reminders'));
        $this->assertFalse(
            $meeting->isAttributeWritten('reminders'),
            'Wave #226b: Reminder\\Loader must restore loaded reminders without marking attribute as written.'
        );
        $this->assertSame(['seconds', 'type'], $orderArgs, 'Reminder\\Loader must tie-break order by type.');

        // Now user-self adds themselves AND explicitly writes reminders=[] -> MUST stay empty (NOT inject defaults!).
        $meeting->set('usersIds', ['user-a', 'user-self']);
        $meeting->set('reminders', []);
        $this->assertTrue($meeting->isAttributeWritten('reminders'));

        $inserts = [];
        $deletes = [];
        $saver = $this->createReminderSaver(
            currentUserId: 'user-self',
            existingRows: [['userId' => 'user-a', 'type' => Reminder::TYPE_EMAIL, 'seconds' => 600]],
            preferencesMap: ['user-self' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 450]]],
            inserts: $inserts,
            deletes: $deletes,
        );

        $saver->process($meeting, SaverParams::create());
        $this->assertSame(
            [],
            $inserts,
            'Wave #226b: Self-add with explicit reminders=[] must NOT silently inject default preference reminders.'
        );

        // R1 Finding #1: Full-payload REST PUT adding user-b while sending UNCHANGED reminders for existing
        // attendee user-a (isAttributeWritten=true, isAttributeChanged=false) MUST NOT delete/recreate user-a's
        // existing reminder (preserving isSubmitted state)!
        $existingReminder = (object) ['type' => Reminder::TYPE_EMAIL, 'seconds' => 600];
        $mFullPut = $this->createMeeting(
            id: 'm-full-put',
            isNew: false,
            status: 'Planned',
            fetchedStatus: 'Planned',
            dateStart: '2030-07-01 10:00:00',
            fetchedDateStart: '2030-07-01 10:00:00',
            usersIds: ['user-a', 'user-b'],
            fetchedUsersIds: ['user-a'],
        );
        $mFullPut->setFetched('reminders', [$existingReminder]);
        $mFullPut->set('reminders', [$existingReminder]); // full PUT: written=true, changed=false!
        $this->assertTrue($mFullPut->isAttributeWritten('reminders'));
        $this->assertFalse($mFullPut->isAttributeChanged('reminders'));

        $insertsFullPut = [];
        $deletesFullPut = [];
        $saverFullPut = $this->createReminderSaver(
            currentUserId: 'user-a',
            existingRows: [['userId' => 'user-a', 'type' => Reminder::TYPE_EMAIL, 'seconds' => 600]],
            preferencesMap: ['user-b' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300]]],
            inserts: $insertsFullPut,
            deletes: $deletesFullPut,
        );
        $saverFullPut->process($mFullPut, SaverParams::create());

        $insertedUsers = array_column($insertsFullPut, 'userId');
        $this->assertSame(
            ['user-b'],
            $insertedUsers,
            'R1 Finding #1: Full-payload PUT with unchanged reminders must NOT recreate existing attendee user-a reminder.'
        );
        $this->assertCount(
            1,
            $deletesFullPut,
            'R1 Finding #1: Only deleteAllExceptUsers should run, NEVER deleteAllForUser on unchanged reminders.'
        );
    }

    public function testReminderSaverHandlesNullUsersIdsSkipRemove3vlAndStrictValidation(): void
    {
        // 3a. Non-new Meeting with usersIds=null (LinkMultipleSaver no-ops) + dateStart change -> MUST preserve DB attendees!
        $inserts = [];
        $deletes = [];
        $saver = $this->createReminderSaver(
            currentUserId: 'user-a',
            existingRows: [['userId' => 'user-a', 'type' => Reminder::TYPE_EMAIL, 'seconds' => 900]],
            preferencesMap: [],
            inserts: $inserts,
            deletes: $deletes,
            dbRelationUserIds: ['user-a'],
        );

        $mNullUsers = $this->createMeeting(
            id: 'm-null-u',
            isNew: false,
            status: 'Planned',
            fetchedStatus: 'Planned',
            dateStart: '2030-07-05 10:00:00',
            fetchedDateStart: '2030-07-01 10:00:00',
            usersIds: ['user-a'],
            fetchedUsersIds: ['user-a'],
        );
        $mNullUsers->set('usersIds', null);

        $saver->process($mNullUsers, SaverParams::create());
        $this->assertCount(
            1,
            $inserts,
            'Wave #226b: Setting usersIds=null on non-new entity must NOT wipe persisted attendees reminders.'
        );
        $this->assertSame('user-a', $inserts[0]['userId']);
        $this->assertSame(900, $inserts[0]['seconds']);

        // 3b. skipLinkMultipleRemove=true (additive update) must NOT delete existing DB attendees' reminders,
        //     and deleteAllExceptUsers() must include OR userId IS NULL (SQL 3VL).
        $inserts = [];
        $deletes = [];
        $saverSkip = $this->createReminderSaver(
            currentUserId: 'user-c',
            existingRows: [['userId' => 'user-a', 'type' => Reminder::TYPE_EMAIL, 'seconds' => 900]],
            preferencesMap: ['user-c' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300]]],
            inserts: $inserts,
            deletes: $deletes,
            dbRelationUserIds: ['user-a', 'user-c'],
        );

        $mAdditive = $this->createMeeting(
            id: 'm-add-1',
            isNew: false,
            status: 'Planned',
            fetchedStatus: 'Planned',
            dateStart: '2030-07-01 10:00:00',
            fetchedDateStart: '2030-07-01 10:00:00',
            usersIds: ['user-c'],
            fetchedUsersIds: [], // simulates LinkMultipleSaver when skipRemove && skipUpdate
        );
        $saverSkip->process($mAdditive, SaverParams::create()->withRawOptions([
            'skipLinkMultipleRemove' => true,
            'skipLinkMultipleUpdate' => true,
        ]));

        $this->assertCount(1, $deletes);
        $delWhere = $deletes[0]->getRaw()['whereClause'] ?? [];
        $delJson = json_encode($delWhere);
        $this->assertIsString($delJson);
        $this->assertStringContainsString('"user-a"', $delJson, 'Additive skipLinkMultipleRemove must keep existing DB attendee user-a.');
        $this->assertStringContainsString('"userId":null', $delJson, 'deleteAllExceptUsers must clean orphan userId IS NULL rows (SQL 3VL).');

        // R1 Finding #2: Existing 0-reminder attendee user-b must NOT receive phantom defaultReminders on
        // usersIds=null (unfetched) OR skipLinkMultipleRemove+skipLinkMultipleUpdate!
        $insertsZeroNull = [];
        $deletesZeroNull = [];
        $saverZeroNull = $this->createReminderSaver(
            currentUserId: 'user-a',
            existingRows: [['userId' => 'user-a', 'type' => Reminder::TYPE_EMAIL, 'seconds' => 900]],
            preferencesMap: ['user-b' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300]]],
            inserts: $insertsZeroNull,
            deletes: $deletesZeroNull,
            dbRelationUserIds: ['user-a', 'user-b'],
        );
        $mNullUnfetched = $this->createMeeting(
            id: 'm-null-unfetched',
            isNew: false,
            status: 'Planned',
            fetchedStatus: 'Planned',
            dateStart: '2030-07-01 10:00:00',
            fetchedDateStart: '2030-07-01 10:00:00',
            usersIds: ['user-a', 'user-b'],
            fetchedUsersIds: ['user-a', 'user-b'],
        );
        $mNullUnfetched->clearLoadedAttributeAndFetched('usersIds');
        $mNullUnfetched->set('usersIds', null);
        $saverZeroNull->process($mNullUnfetched, SaverParams::create());
        $this->assertSame(
            [],
            $insertsZeroNull,
            'R1 Finding #2a: usersIds=null without fetched usersIds must NOT inject phantom defaultReminders for 0-reminder attendee user-b.'
        );

        $insertsZeroSkip = [];
        $deletesZeroSkip = [];
        $saverZeroSkip = $this->createReminderSaver(
            currentUserId: 'user-c',
            existingRows: [['userId' => 'user-a', 'type' => Reminder::TYPE_EMAIL, 'seconds' => 900]],
            preferencesMap: [
                'user-b' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 300]],
                'user-c' => [(object) ['type' => Reminder::TYPE_POPUP, 'seconds' => 120]],
            ],
            inserts: $insertsZeroSkip,
            deletes: $deletesZeroSkip,
            dbRelationUserIds: ['user-a', 'user-b', 'user-c'],
        );
        $mAdditiveZero = $this->createMeeting(
            id: 'm-add-zero',
            isNew: false,
            status: 'Planned',
            fetchedStatus: 'Planned',
            dateStart: '2030-07-01 10:00:00',
            fetchedDateStart: '2030-07-01 10:00:00',
            usersIds: ['user-c'],
            fetchedUsersIds: [],
        );
        $saverZeroSkip->process($mAdditiveZero, SaverParams::create()->withRawOptions([
            'skipLinkMultipleRemove' => true,
            'skipLinkMultipleUpdate' => true,
        ]));
        $this->assertSame(
            ['user-c'],
            array_column($insertsZeroSkip, 'userId'),
            'R1 Finding #2b: skipLinkMultipleRemove+skipLinkMultipleUpdate must NOT inject phantom defaults for pre-existing 0-reminder attendee user-b.'
        );

        // 3c. Strict type & non-negative seconds validation in Event\Reminders\Valid and Saver::sanitizeList().
        $typeField = $this->createMock(FieldDefs::class);
        $typeField->method('getParam')->with('options')->willReturn([Reminder::TYPE_POPUP, Reminder::TYPE_EMAIL]);
        $remDefs = $this->createMock(EntityDefs::class);
        $remDefs->method('getField')->with('type')->willReturn($typeField);
        $ormDefs = $this->createMock(Defs::class);
        $ormDefs->method('getEntity')->with(Reminder::ENTITY_TYPE)->willReturn($remDefs);

        $validator = new RemindersValidator($ormDefs);
        $badTypeEntity = $this->createMeeting('m-val', true, 'Planned', null, '2030-07-01 10:00:00', null, ['user-a'], []);
        $badTypeEntity->set('reminders', [(object) ['type' => true, 'seconds' => 60]]);
        $this->assertNotNull(
            $validator->validate($badTypeEntity, 'reminders', new ValidatorData(new \stdClass())),
            'Wave #226b: Event\\Reminders\\Valid must use strict in_array and reject boolean true as type.'
        );

        $inserts = [];
        $deletes = [];
        $saverSan = $this->createReminderSaver('user-a', [], [], $inserts, $deletes);
        $badSecEntity = $this->createMeeting('m-neg', true, 'Planned', null, '2030-07-01 10:00:00', null, ['user-a'], []);
        $badSecEntity->set('reminders', [
            (object) ['type' => true, 'seconds' => 60],
            (object) ['type' => Reminder::TYPE_POPUP, 'seconds' => -600],
            'not-an-object',
        ]);
        $saverSan->process($badSecEntity, SaverParams::create());
        $this->assertSame([], $inserts, 'Wave #226b: Saver::sanitizeList must reject non-string type, negative seconds, and non-objects.');
    }

    public function testTargetListRecordServiceEnforcesAclAlignmentReadForbiddenTxSoftDeletedCleanupAndHookGate(): void
    {
        // 4a. Forbidden link on ACTION_READ (even when ACTION_EDIT list is empty) MUST throw Forbidden!
        $aclReadForb = $this->createMock(Acl::class);
        $aclReadForb->method('checkScope')->willReturn(true);
        $aclReadForb->method('check')->willReturn(true);
        $aclReadForb->method('checkLink')->willReturn(true);
        $aclReadForb->method('getScopeForbiddenLinkList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array =>
                $scope === TargetList::ENTITY_TYPE && $action === Table::ACTION_READ ? ['contacts'] : []
        );
        $aclReadForb->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclReadForb->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclReadForb->method('getScopeRestrictedFieldList')->willReturn([]);
        $aclReadForb->method('getMapData')->willReturn((object) []);
        $aclReadForb->method('checkAdmin')->willReturn(false);

        $tlDefs = EntityDefs::fromRaw([
            'relations' => [
                'contacts' => [
                    'type' => Entity::MANY_MANY,
                    'entity' => Contact::ENTITY_TYPE,
                    'foreign' => 'targetLists',
                    'relationName' => 'targetListContact',
                    'midKeys' => ['targetListId', 'contactId'],
                ],
            ],
        ], TargetList::ENTITY_TYPE);
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with(TargetList::ENTITY_TYPE)->willReturn($tlDefs);

        $tlEntityReadForb = $this->createMock(TargetList::class);
        $tlEntityReadForb->method('getId')->willReturn('tl-1');
        $tlEntityReadForb->method('getRelationParam')->willReturn(Contact::ENTITY_TYPE);
        $relSbEmpty = $this->createMock(RDBRelationSelectBuilder::class);
        $relSbEmpty->method('order')->willReturnSelf();
        $relSbEmpty->method('limit')->willReturnSelf();
        $relSbEmpty->method('where')->willReturnSelf();
        $relSbEmpty->method('find')->willReturn(new EntityCollection([], Contact::ENTITY_TYPE));
        $relEmpty = $this->createMock(RDBRelation::class);
        $relEmpty->method('order')->willReturn($relSbEmpty);
        $relEmpty->method('clone')->willReturn($relSbEmpty);
        $tlRepoReadForb = $this->createMock(RDBRepository::class);
        $tlRepoReadForb->method('getById')->with('tl-1')->willReturn($tlEntityReadForb);
        $tlRepoReadForb->method('getRelation')->with($tlEntityReadForb, 'contacts')->willReturn($relEmpty);

        $emReadForb = $this->createMock(EntityManager::class);
        $emReadForb->method('getDefs')->willReturn($defs);
        $emReadForb->method('getRDBRepositoryByClass')->with(TargetList::class)->willReturn($tlRepoReadForb);

        $metaProvider = $this->createMock(TargetListMetadataProvider::class);
        $metaProvider->method('getTargetLinkList')->willReturn(['contacts']);

        $svcReadForb = new TargetListRecordService(
            $emReadForb,
            $aclReadForb,
            $this->createMock(HookManager::class),
            $metaProvider
        );

        $caughtReadForb = false;
        try {
            $svcReadForb->unlinkAll('tl-1', 'contacts');
        } catch (Forbidden) {
            $caughtReadForb = true;
        }
        $this->assertTrue(
            $caughtReadForb,
            'Wave #226b: TargetList::unlinkAll must deny when link is in getScopeForbiddenLinkList(..., ACTION_READ).'
        );

        // 4b. Portal User paired with non-Portal Acl MUST fail closed with Forbidden!
        $portalUser = $this->createMock(User::class);
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('getId')->willReturn('u-portal');

        $aclInternal = $this->createMock(Acl::class);
        $aclInternal->method('checkScope')->willReturn(true);
        $aclInternal->method('check')->willReturn(true);
        $aclInternal->method('checkLink')->willReturn(true);
        $aclInternal->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclInternal->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclInternal->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclInternal->method('getScopeRestrictedFieldList')->willReturn([]);
        $aclInternal->method('getMapData')->willReturn((object) []);

        $tlEntity = $this->createMock(TargetList::class);
        $tlEntity->method('getId')->willReturn('tl-1');
        $tlEntity->method('getRelationParam')->willReturn(Contact::ENTITY_TYPE);
        $tlRepo = $this->createMock(RDBRepository::class);
        $tlRepo->method('getById')->with('tl-1')->willReturn($tlEntity);
        $emPortal = $this->createMock(EntityManager::class);
        $emPortal->method('getDefs')->willReturn($defs);
        $emPortal->method('getRDBRepositoryByClass')->with(TargetList::class)->willReturn($tlRepo);

        $svcPortalMismatch = new TargetListRecordService(
            $emPortal,
            $aclInternal,
            $this->createMock(HookManager::class),
            $metaProvider,
            $this->createMock(InjectableFactory::class),
            $this->createMock(Metadata::class),
            $portalUser
        );
        $caughtPortalMismatch = false;
        try {
            $svcPortalMismatch->unlinkAll('tl-1', 'contacts');
        } catch (Forbidden) {
            $caughtPortalMismatch = true;
        }
        $this->assertTrue(
            $caughtPortalMismatch,
            'Wave #226b: Portal User paired with non-Portal Acl must fail closed with Forbidden.'
        );

        // 4c. 0 authorized targets -> afterUnlinkAll hook MUST NOT fire;
        //     soft-deleted target with active junction row -> cleaned up inside transaction when authorized!
        $hookNever = $this->createMock(HookManager::class);
        $hookNever->expects($this->never())->method('process');

        $unauthContact = $this->createMock(Contact::class);
        $unauthContact->method('getId')->willReturn('c-unauth');

        $relSbUnauth = $this->createMock(RDBRelationSelectBuilder::class);
        $relSbUnauth->method('order')->willReturnSelf();
        $relSbUnauth->method('limit')->willReturnSelf();
        $relSbUnauth->method('where')->willReturnSelf();
        $relSbUnauth->method('find')->willReturn(new EntityCollection([$unauthContact], Contact::ENTITY_TYPE));

        $relUnauth = $this->createMock(RDBRelation::class);
        $relUnauth->method('order')->willReturn($relSbUnauth);
        $relUnauth->method('clone')->willReturn($relSbUnauth);

        $tlRepoUnauth = $this->createMock(RDBRepository::class);
        $tlRepoUnauth->method('getById')->with('tl-1')->willReturn($tlEntity);
        $tlRepoUnauth->method('getRelation')->with($tlEntity, 'contacts')->willReturn($relUnauth);

        $txCalls = 0;
        $txMgr = $this->createMock(TransactionManager::class);
        $txMgr->method('run')->willReturnCallback(static function (Closure $fn) use (&$txCalls): mixed {
            $txCalls++;

            return $fn();
        });

        $emZero = $this->createMock(EntityManager::class);
        $emZero->method('getDefs')->willReturn($defs);
        $emZero->method('getRDBRepositoryByClass')->with(TargetList::class)->willReturn($tlRepoUnauth);
        $emZero->method('getTransactionManager')->willReturn($txMgr);

        $aclDenyForeign = $this->createMock(Acl::class);
        $aclDenyForeign->method('checkScope')->willReturn(true);
        $aclDenyForeign->method('check')->willReturnCallback(
            static fn (Entity $e): bool => $e === $tlEntity
        );
        $aclDenyForeign->method('checkLink')->willReturn(true);
        $aclDenyForeign->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclDenyForeign->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclDenyForeign->method('getScopeRestrictedLinkList')->willReturn([]);
        $aclDenyForeign->method('getScopeRestrictedFieldList')->willReturn([]);
        $aclDenyForeign->method('getMapData')->willReturn((object) []);

        $svcZero = new TargetListRecordService($emZero, $aclDenyForeign, $hookNever, $metaProvider);
        $svcZero->unlinkAll('tl-1', 'contacts');

        // 4d. MANY_MANY uses withDeleted() to clean soft-deleted targets' active junction rows;
        //     HAS_MANY does NOT use withDeleted() (BaseMapper skips deleted=1 rows) AND passes SaveOption::API => true inside TransactionManager::run()!
        $capturedManyManySelect = null;
        $relSbMm = $this->createMock(RDBRelationSelectBuilder::class);
        $relSbMm->method('find')->willReturn(new EntityCollection([], Contact::ENTITY_TYPE));
        $relMm = $this->createMock(RDBRelation::class);
        $relMm->method('clone')->willReturnCallback(
            static function (\Espo\ORM\Query\Select $q) use (&$capturedManyManySelect, $relSbMm): RDBRelationSelectBuilder {
                $capturedManyManySelect = $q;

                return $relSbMm;
            }
        );
        $tlRepoMm = $this->createMock(RDBRepository::class);
        $tlRepoMm->method('getById')->with('tl-1')->willReturn($tlEntity);
        $tlRepoMm->method('getRelation')->with($tlEntity, 'contacts')->willReturn($relMm);
        $emMm = $this->createMock(EntityManager::class);
        $emMm->method('getDefs')->willReturn($defs);
        $emMm->method('getRDBRepositoryByClass')->with(TargetList::class)->willReturn($tlRepoMm);
        $emMm->method('getTransactionManager')->willReturn($txMgr);

        $svcMm = new TargetListRecordService($emMm, $aclInternal, $this->createMock(HookManager::class), $metaProvider);
        $svcMm->unlinkAll('tl-1', 'contacts');
        $this->assertInstanceOf(\Espo\ORM\Query\Select::class, $capturedManyManySelect);
        $this->assertTrue(
            (bool) ($capturedManyManySelect->getRaw()['withDeleted'] ?? false),
            'Wave #226b: MANY_MANY unlinkAll must scan withDeleted() to clean active junction rows of soft-deleted targets.'
        );

        $hasManyDefs = EntityDefs::fromRaw([
            'relations' => [
                'customItems' => [
                    'type' => Entity::HAS_MANY,
                    'entity' => Contact::ENTITY_TYPE,
                    'foreign' => 'targetList',
                ],
            ],
        ], TargetList::ENTITY_TYPE);
        $defsHm = $this->createMock(Defs::class);
        $defsHm->method('getEntity')->with(TargetList::ENTITY_TYPE)->willReturn($hasManyDefs);

        $authItem = $this->createMock(Contact::class);
        $authItem->method('getId')->willReturn('c-auth-1');

        $capturedUnrelateOptions = null;
        $capturedHasManySelect = null;
        $relSbHm = $this->createMock(RDBRelationSelectBuilder::class);
        $relSbHm->method('order')->willReturnSelf();
        $relSbHm->method('limit')->willReturnSelf();
        $relSbHm->method('where')->willReturnSelf();
        $relSbHm->method('find')->willReturn(new EntityCollection([$authItem], Contact::ENTITY_TYPE));

        $relHm = $this->createMock(RDBRelation::class);
        $relHm->method('order')->willReturn($relSbHm);
        $relHm->method('clone')->willReturnCallback(
            static function (\Espo\ORM\Query\Select $q) use (&$capturedHasManySelect, $relSbHm): RDBRelationSelectBuilder {
                $capturedHasManySelect = $q;

                return $relSbHm;
            }
        );
        $relHm->expects($this->once())
            ->method('unrelate')
            ->willReturnCallback(static function (Entity $e, array $opts = []) use (&$capturedUnrelateOptions): void {
                $capturedUnrelateOptions = $opts;
            });

        $tlRepoHm = $this->createMock(RDBRepository::class);
        $tlRepoHm->method('getById')->with('tl-1')->willReturn($tlEntity);
        $tlRepoHm->method('getRelation')->with($tlEntity, 'customItems')->willReturn($relHm);

        $emHm = $this->createMock(EntityManager::class);
        $emHm->method('getDefs')->willReturn($defsHm);
        $emHm->method('getRDBRepositoryByClass')->with(TargetList::class)->willReturn($tlRepoHm);
        $emHm->method('getTransactionManager')->willReturn($txMgr);

        $hookOnce = $this->createMock(HookManager::class);
        $hookOnce->expects($this->once())->method('process')->with(TargetList::ENTITY_TYPE, 'afterUnlinkAll', $tlEntity, [], ['link' => 'customItems']);

        $metaProviderHm = $this->createMock(TargetListMetadataProvider::class);
        $metaProviderHm->method('getTargetLinkList')->willReturn(['customItems']);

        $svcHm = new TargetListRecordService($emHm, $aclInternal, $hookOnce, $metaProviderHm);
        $svcHm->unlinkAll('tl-1', 'customItems');

        $this->assertInstanceOf(\Espo\ORM\Query\Select::class, $capturedHasManySelect);
        $this->assertFalse(
            (bool) ($capturedHasManySelect->getRaw()['withDeleted'] ?? false),
            'R1 Finding #3: HAS_MANY unlinkAll must NOT set withDeleted() (BaseMapper ignores deleted=1 rows).'
        );
        $this->assertGreaterThanOrEqual(1, $txCalls, 'Wave #226b: unlinkAll batch mutations must run inside TransactionManager::run().');
        $this->assertTrue(
            ($capturedUnrelateOptions[SaveOption::API] ?? false) === true,
            'Wave #226b: Non-manyMany unrelate() must pass [SaveOption::API => true].'
        );

        // 4e. R1 Finding #5: Distinct synthetic User (hasId=false) paired with real Acl bound to another User MUST fail closed!
        $realUser = $this->createMock(User::class);
        $realUser->method('hasId')->willReturn(true);
        $realUser->method('getId')->willReturn('u-real');
        $realUser->method('isPortal')->willReturn(false);

        $syntheticUser = $this->createMock(User::class);
        $syntheticUser->method('hasId')->willReturn(false);
        $syntheticUser->method('isPortal')->willReturn(false);

        $realAcl = new Acl($this->createMock(AclManager::class), $realUser);
        $svcDistinctNoId = new TargetListRecordService(
            $emHm,
            $realAcl,
            $this->createMock(HookManager::class),
            $metaProviderHm,
            null,
            null,
            $syntheticUser
        );
        $caughtDistinctNoId = false;
        try {
            $svcDistinctNoId->unlinkAll('tl-1', 'customItems');
        } catch (Forbidden) {
            $caughtDistinctNoId = true;
        }
        $this->assertTrue(
            $caughtDistinctNoId,
            'R1 Finding #5: Distinct User without ID paired with Acl bound to a different User must throw Forbidden.'
        );
    }

    public function testOpportunityReportUtilUnsetsCustomHavingRetainsReferencedOuterJoinsAndPreservesWithRecursive(): void
    {
        $oppDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'accountId' => ['type' => AttributeType::FOREIGN_ID],
                'accountName' => ['type' => AttributeType::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
            ],
        ], 'Opportunity');
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->with('Opportunity')->willReturn($oppDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getDefs')->willReturn($defs);

        $util = new ReportUtil($this->createMock(Metadata::class), $em);

        $cteUnion = \Espo\ORM\Query\UnionBuilder::create()
            ->query(SelectBuilder::create()->from('Account')->select(['id'])->build())
            ->build();
        $lateralSubQuery = SelectBuilder::create()
            ->from('Contact')
            ->select(['id'])
            ->where(['lateralDep.id:' => 'contact.accountId'])
            ->build();
        $rawQuery = \Espo\ORM\Query\Select::fromRaw([
            'from' => 'Opportunity',
            'distinct' => true,
            'select' => [
                ['accountAlias.industry', 'industry'],
                ['SUM:amountConverted', 'amount'],
            ],
            'leftJoins' => [
                ['Account', 'accountAlias', ['accountAlias.id:' => 'accountId']],
                ['Account', 'quotedHavingAlias', ['quotedHavingAlias.id:' => 'accountId']],
                ['Account', 'lateralDep', ['lateralDep.id:' => 'accountId']],
                [$lateralSubQuery, 'lateralAlias', ['lateralAlias.id:' => 'contactId'], ['isLateral' => true]],
                ['account', 'account'],
                ['Team', 'teamsFilter', ['teamsFilter.id' => 'team-1']],
            ],
            'whereClause' => [
                'teamsFilter.id' => 'team-1',
            ],
            'groupBy' => ['accountAlias.industry'],
            'orderBy' => [['accountAlias.industry', 'ASC'], ['accountName', 'ASC']],
            'customHaving' => 'SUM(`quotedHavingAlias`.`amount`) > 100 AND SUM("lateralAlias"."amount") > 0',
            'withRecursive' => [[$cteUnion, 'cteName']],
        ]);

        $qb = SelectBuilder::create()->clone($rawQuery);
        $util->handleDistinctReportQueryBuilder($qb, ['stage' => ['Closed Won']]);

        $outerRaw = $qb->build()->getRaw();
        $subQuery = $outerRaw['whereClause']['id=s'] ?? null;
        $this->assertInstanceOf(\Espo\ORM\Query\Select::class, $subQuery);
        $subRaw = $subQuery->getRaw();

        $this->assertArrayNotHasKey(
            'customHaving',
            $subRaw,
            'Wave #226b: Inner id=s subquery must strip customHaving alongside havingClause.'
        );
        $this->assertSame(
            'SUM(`quotedHavingAlias`.`amount`) > 100 AND SUM("lateralAlias"."amount") > 0',
            $outerRaw['customHaving'] ?? null,
            'Wave #226b: Outer query must preserve customHaving.'
        );
        $this->assertArrayHasKey(
            'withRecursive',
            $outerRaw,
            'Wave #226b: Outer query must preserve withRecursive CTEs.'
        );

        $outerLeftJoins = $outerRaw['leftJoins'] ?? [];
        $outerLeftJoinAliases = array_map(
            static fn ($j): string => is_array($j) ? (string) ($j[1] ?? $j[0]) : (string) $j,
            is_array($outerLeftJoins) ? $outerLeftJoins : []
        );
        foreach (['accountAlias', 'quotedHavingAlias', 'lateralAlias', 'lateralDep', 'account'] as $keptAlias) {
            $this->assertContains(
                $keptAlias,
                $outerLeftJoinAliases,
                "Wave #226b / R1 Finding #4: Outer query must retain join '$keptAlias'."
            );
        }
        $this->assertNotContains(
            'teamsFilter',
            $outerLeftJoinAliases,
            'Wave #226b: Outer query must NOT re-join unreferenced inner-only filter joins like teamsFilter.'
        );
    }

    public function testPost226dAuditDefaultRestorerAutoJoinCollisionArityAndDateRangeLsp(): void
    {
        // 6a. Post-226d Finding #1: DefaultRestorer must reject case-variant & hijack collisions with
        //     auto-joined BELONGS_TO / HAS_ONE relations while still allowing exact-case reuse (e.g. portalUser).
        $taskDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'accountId' => ['type' => AttributeType::FOREIGN_ID],
                'otherId' => ['type' => AttributeType::FOREIGN_ID],
                'amount' => ['type' => AttributeType::FLOAT],
                'createdAt' => ['type' => AttributeType::DATETIME],
            ],
            'relations' => [
                'account' => [
                    'type' => Entity::BELONGS_TO,
                    'entity' => 'Account',
                    'key' => 'accountId',
                    'foreignKey' => 'id',
                ],
                'portalUser' => [
                    'type' => Entity::HAS_ONE,
                    'entity' => 'User',
                    'key' => 'id',
                    'foreignKey' => 'contactId',
                ],
            ],
        ], 'Task');
        $accountDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
        ], 'Account');
        $otherDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'label' => ['type' => AttributeType::VARCHAR],
            ],
        ], 'OtherEntity');
        $userDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'userName' => ['type' => AttributeType::VARCHAR],
            ],
        ], 'User');

        $entityMap = [
            'Task' => $taskDefs,
            'Account' => $accountDefs,
            'OtherEntity' => $otherDefs,
            'User' => $userDefs,
        ];
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturnCallback(
            static fn (string $n): ?EntityDefs => $entityMap[$n] ?? null
        );
        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(null);

        $restorer = new DefaultRestorer($em, $metadata, $this->createMock(RestorerFactory::class));
        $hasValid = new ReflectionMethod(DefaultRestorer::class, 'hasValidCustomOrder');

        $this->assertFalse(
            $hasValid->invoke($restorer, [
                'order' => [['Account.name', '{direction}']],
                'leftJoins' => [['Account', 'Account', ['Account.id:' => 'accountId']]],
            ], $taskDefs),
            'Post-226d Finding #1: Case-variant alias `Account` colliding with auto-joined BELONGS_TO `account` must be rejected.'
        );
        $this->assertFalse(
            $hasValid->invoke($restorer, [
                'order' => [['account.label', '{direction}']],
                'leftJoins' => [['OtherEntity', 'account', ['account.id:' => 'otherId']]],
            ], $taskDefs),
            'Post-226d Finding #1: Alias `account` hijacking auto-joined BELONGS_TO `account` to OtherEntity must be rejected.'
        );
        $this->assertTrue(
            $hasValid->invoke($restorer, [
                'order' => [['portalUser.id', '{direction}']],
                'leftJoins' => [['portalUser', 'portalUser']],
            ], $taskDefs),
            'Positive control: Exact-case reuse of HAS_ONE `portalUser` must remain valid.'
        );

        // 6b. Post-226d Finding #2: Fixed-arity & upper-bound arity validation for built-in ORM functions!
        foreach ([
            'IS_NULL:(name, id)',
            'IS_NOT_NULL:(name, id)',
            'NOT:(name, id)',
            'BINARY:(name, id)',
            'UNIX_TIMESTAMP:(createdAt, createdAt)',
            'YEAR:(createdAt, createdAt)',
            'YEAR_3:(createdAt, createdAt)',
            'QUARTER_11:(createdAt, createdAt)',
            'LOWER:(name, id)',
            'ROUND:(amount, 2, 3)',
            'EQUAL:(name, \'a\', \'b\')',
        ] as $badArityExpr) {
            $this->assertFalse(
                $hasValid->invoke($restorer, ['order' => [[$badArityExpr, '{direction}']]], $taskDefs),
                "Post-226d Finding #2: Over-arity ORM function '$badArityExpr' must be rejected."
            );
        }
        $this->assertTrue(
            $hasValid->invoke($restorer, ['order' => [['ROUND:(amount, 2)', '{direction}']]], $taskDefs),
            'Positive control: 2-arg ROUND:(amount, 2) must remain valid.'
        );

        // 6c. Post-226d Finding #3: DateRange::getRange(): array MUST preserve exact 10.1.4 0-arg PHP 8.4 LSP signature!
        $refGetRange = new ReflectionMethod(DateRange::class, 'getRange');
        $this->assertSame(
            0,
            $refGetRange->getNumberOfParameters(),
            'Post-226d Finding #3: DateRange::getRange() must have 0 parameters to preserve PHP 8.4 LSP compatibility for 10.1.4 subclasses.'
        );
    }

    /**
     * @param array<int, array{userId: string, type: string, seconds: ?int}> $existingRows
     * @param array<string, mixed[]> $preferencesMap
     * @param array<int, array<string, mixed>> $inserts
     * @param array<int, Delete> $deletes
     * @param string[] $dbRelationUserIds
     */
    private function createReminderSaver(
        string $currentUserId,
        array $existingRows,
        array $preferencesMap,
        array &$inserts,
        array &$deletes,
        array $dbRelationUserIds = [],
    ): ReminderSaver {
        $typeField = $this->createMock(FieldDefs::class);
        $typeField->method('getParam')->with('options')->willReturn([Reminder::TYPE_POPUP, Reminder::TYPE_EMAIL]);
        $remDefs = $this->createMock(EntityDefs::class);
        $remDefs->method('getField')->with('type')->willReturn($typeField);

        $remField = $this->createMock(FieldDefs::class);
        $remField->method('getParam')->with('dateField')->willReturn('dateStart');
        $meetingDefs = $this->createMock(EntityDefs::class);
        $meetingDefs->method('hasField')->with('reminders')->willReturn(true);
        $meetingDefs->method('getField')->with('reminders')->willReturn($remField);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturnCallback(
            static fn (string $t): EntityDefs => $t === Reminder::ENTITY_TYPE ? $remDefs : $meetingDefs
        );

        $remSelect = $this->createMock(RDBSelectBuilder::class);
        $remSelect->method('select')->willReturnSelf();
        $remSelect->method('where')->willReturnSelf();
        $remSelect->method('order')->willReturnSelf();
        $remSelect->method('find')->willReturnCallback(function () use ($existingRows): EntityCollection {
            $items = [];
            foreach ($existingRows as $row) {
                $r = $this->createMock(Reminder::class);
                $r->method('get')->willReturnCallback(static fn (string $a): mixed => $row[$a] ?? null);
                $items[] = $r;
            }

            return new EntityCollection($items, Reminder::ENTITY_TYPE);
        });

        $remRepo = $this->createMock(RDBRepository::class);
        $remRepo->method('select')->willReturn($remSelect);

        $relUsers = [];
        foreach ($dbRelationUserIds as $uid) {
            $u = $this->createMock(User::class);
            $u->method('hasId')->willReturn(true);
            $u->method('getId')->willReturn($uid);
            $relUsers[] = $u;
        }
        $usersRelSb = $this->createMock(RDBRelationSelectBuilder::class);
        $usersRelSb->method('find')->willReturn(new EntityCollection($relUsers, User::ENTITY_TYPE));
        $usersRel = $this->createMock(RDBRelation::class);
        $usersRel->method('select')->willReturn($usersRelSb);
        $usersRel->method('find')->willReturn(new EntityCollection($relUsers, User::ENTITY_TYPE));

        $meetingRepo = $this->createMock(RDBRepository::class);
        $meetingRepo->method('getRelation')->with($this->anything(), 'users')->willReturn($usersRel);

        $prefRepo = $this->createMock(RDBRepository::class);
        $prefRepo->method('getById')->willReturnCallback(function (string $uid) use ($preferencesMap): ?Preferences {
            if (!isset($preferencesMap[$uid])) {
                return null;
            }
            $pref = $this->createMock(Preferences::class);
            $pref->method('get')->willReturnCallback(
                static fn (string $a): mixed => $a === 'defaultReminders' ? $preferencesMap[$uid] : null
            );

            return $pref;
        });

        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(
            function (object $query) use (&$inserts, &$deletes): PDOStatement {
                if ($query instanceof Insert) {
                    $raw = $query->getRaw();
                    $values = $raw['values'] ?? [];
                    if (is_array($values) && array_is_list($values) && isset($values[0]) && is_array($values[0])) {
                        $inserts[] = array_combine($raw['columns'], $values[0]);
                    } elseif (is_array($values)) {
                        $inserts[] = $values;
                    }
                } elseif ($query instanceof Delete) {
                    $deletes[] = $query;
                }

                return $this->createMock(PDOStatement::class);
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->willReturnCallback(
            static fn (string $t): RDBRepository => $t === Reminder::ENTITY_TYPE ? $remRepo : $meetingRepo
        );
        $em->method('getRepositoryByClass')->with(Preferences::class)->willReturn($prefRepo);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($executor);

        $idGen = $this->createMock(RecordIdGenerator::class);
        $seq = 0;
        $idGen->method('generate')->willReturnCallback(static function () use (&$seq): string {
            $seq++;

            return 'rem-' . $seq;
        });

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($currentUserId);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (string $path): mixed => match ($path) {
                'scopes.Meeting.completedStatusList' => ['Held'],
                'scopes.Meeting.canceledStatusList' => ['Not Held'],
                default => [],
            }
        );

        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('2030-01-01 00:00:00'));

        return new ReminderSaver($em, $idGen, $user, $metadata, $clock);
    }

    /**
     * @param string[] $usersIds
     * @param string[] $fetchedUsersIds
     */
    private function createMeeting(
        string $id,
        bool $isNew,
        string $status,
        ?string $fetchedStatus,
        string $dateStart,
        ?string $fetchedDateStart,
        array $usersIds,
        array $fetchedUsersIds,
    ): CoreEntity {
        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'dateStart' => ['type' => Entity::DATETIME],
                'status' => ['type' => Entity::VARCHAR],
                'usersIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true, 'isLinkMultipleIdList' => true],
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
        $entity->set('status', $fetchedStatus ?? $status);
        $entity->set('dateStart', $fetchedDateStart ?? $dateStart);
        $entity->set('usersIds', $fetchedUsersIds);

        if (!$isNew) {
            $entity->setAsNotNew();
            $entity->updateFetchedValues();
        }

        $entity->set('status', $status);
        $entity->set('dateStart', $dateStart);
        $entity->set('usersIds', $usersIds);

        return $entity;
    }
}
