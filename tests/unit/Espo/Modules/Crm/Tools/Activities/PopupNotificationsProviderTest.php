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

namespace tests\unit\Espo\Modules\Crm\Tools\Activities;

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\AclManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Reminder;
use Espo\Modules\Crm\Entities\Task;
use Espo\Modules\Crm\Tools\Activities\PopupNotificationsProvider;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\EventDispatcher;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Delete;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Tools\PopupNotification\Item;
use LogicException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PopupNotificationsProviderTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $rawDefsMap = [];
    private OrmMetadata $ormMetadata;
    private Defs $ormDefs;

    protected function setUp(): void
    {
        $this->rawDefsMap = $this->createDefaultDefsMap();
        $this->rebuildMetadata();
    }

    public function testEmptyRemindersReturnsEmptyWithoutTargetQueries(): void
    {
        $harness = $this->createHarness(
            reminders: [],
            entitiesByType: [],
            statusRowsByMiddleType: [],
        );

        $result = $harness['provider']->get($this->createUser('u1'));

        $this->assertSame([], $result);
        $this->assertSame([], $harness['batchLoadCalls']);
        $this->assertSame([], $harness['getEntityByIdCalls']);
        $this->assertSame([], $harness['selectQueries']);
        $this->assertSame([], $harness['deleteQueries']);
    }

    public function testRemindersWithMissingTargetTypeOrIdAreSkippedWithoutTargetQueries(): void
    {
        $reminders = [
            $this->createReminder('r1', '', 'm1'),
            $this->createReminder('r2', Meeting::ENTITY_TYPE, ''),
        ];

        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [],
            statusRowsByMiddleType: [],
        );

        $result = $harness['provider']->get($this->createUser('u1'));

        $this->assertSame([], $result);
        $this->assertSame([], $harness['batchLoadCalls']);
        $this->assertSame([], $harness['getEntityByIdCalls']);
        $this->assertSame([], $harness['selectQueries']);
        // Invalid reminders with missing target entityType/entityId are cleaned up in one batched DELETE.
        $this->assertCount(1, $harness['deleteQueries']);
        $this->assertSame(Reminder::ENTITY_TYPE, $harness['deleteQueries'][0]->getFrom());
        $this->assertSame([Attribute::ID => ['r1', 'r2']], $harness['deleteQueries'][0]->getRaw()['whereClause']);
    }

    public function testBatchesEntityLoadsAttendeeStatusChecksAndDeletesInExactOrder(): void
    {
        $m1 = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm1', [
            'name' => 'Kickoff',
            'dateStart' => '2026-12-11 10:00:00',
            'dateStartDate' => '2026-12-11',
        ]);
        $m2 = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm2', [
            'name' => 'Declined Meeting',
            'dateStart' => '2026-12-11 11:00:00',
            'dateStartDate' => null,
        ]);
        $c1 = $this->createTargetEntity(Call::ENTITY_TYPE, 'c1', [
            'name' => 'Declined Call',
            'dateStart' => '2026-12-11 12:00:00',
        ]);
        $c2 = $this->createTargetEntity(Call::ENTITY_TYPE, 'c2', [
            'name' => 'Non-Attendee Call',
            'dateStart' => '2026-12-11 13:00:00',
        ]);
        $t1 = $this->createTargetEntity(Task::ENTITY_TYPE, 't1', [
            'name' => 'Submit Report',
            'dateEnd' => '2026-12-11 18:00:00',
            'dateEndDate' => '2026-12-11',
        ]);

        $reminders = [
            $this->createReminder('r1', Meeting::ENTITY_TYPE, 'm1'),
            $this->createReminder('r2', Call::ENTITY_TYPE, 'c1'),
            $this->createReminder('r3', Task::ENTITY_TYPE, 't1'),
            $this->createReminder('r4', Meeting::ENTITY_TYPE, 'm2'),
            $this->createReminder('r5', Meeting::ENTITY_TYPE, 'm1'), // duplicate target entity
            $this->createReminder('r6', Call::ENTITY_TYPE, 'c2'), // non-attendee -> keep
            $this->createReminder('r7', Meeting::ENTITY_TYPE, 'm-missing'), // missing entity -> skip and delete
            $this->createReminder('r8', 'RemovedEntity', 'x1'), // missing repository -> skip and delete
        ];

        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [
                Meeting::ENTITY_TYPE => [$m1, $m2],
                Call::ENTITY_TYPE => [$c1, $c2],
                Task::ENTITY_TYPE => [$t1],
            ],
            statusRowsByMiddleType: [
                'MeetingUser' => [
                    ['entityId' => 'm1', 'status' => Meeting::ATTENDEE_STATUS_ACCEPTED],
                    ['entityId' => 'm2', 'status' => Meeting::ATTENDEE_STATUS_DECLINED],
                ],
                'CallUser' => [
                    ['entityId' => 'c1', 'status' => Meeting::ATTENDEE_STATUS_DECLINED],
                ],
            ],
            failOnLinkMultipleLoad: true,
        );

        $result = $harness['provider']->get($this->createUser('u1'));

        // Exact order and Item payloads preserved.
        $this->assertCount(4, $result);
        $this->assertSame(['r1', 'r3', 'r5', 'r6'], array_map(fn (Item $item) => $item->getId(), $result));

        $this->assertEquals(
            (object) [
                'id' => 'm1',
                'entityType' => Meeting::ENTITY_TYPE,
                'name' => 'Kickoff',
                'dateField' => 'dateStart',
                'attributes' => (object) [
                    'dateStart' => '2026-12-11 10:00:00',
                    'dateStartDate' => '2026-12-11',
                ],
            ],
            $result[0]->getData(),
        );

        $this->assertEquals(
            (object) [
                'id' => 't1',
                'entityType' => Task::ENTITY_TYPE,
                'name' => 'Submit Report',
                'dateField' => 'dateEnd',
                'attributes' => (object) [
                    'dateEnd' => '2026-12-11 18:00:00',
                    'dateEndDate' => '2026-12-11',
                ],
            ],
            $result[1]->getData(),
        );

        $this->assertEquals($result[0]->getData(), $result[2]->getData());

        $this->assertEquals(
            (object) [
                'id' => 'c2',
                'entityType' => Call::ENTITY_TYPE,
                'name' => 'Non-Attendee Call',
                'dateField' => 'dateStart',
                'attributes' => (object) [
                    'dateStart' => '2026-12-11 13:00:00',
                    'dateStartDate' => null,
                ],
            ],
            $result[3]->getData(),
        );

        // Zero N+1 getEntityById() or repository getById() calls on exact-case + missing-ID batches.
        $this->assertSame([], $harness['getEntityByIdCalls']);
        $this->assertSame([], $harness['repoGetByIdCalls']);

        // 1 batch RDB find per valid entity type with deduplicated IDs.
        $this->assertCount(3, $harness['batchLoadCalls']);
        $this->assertSame(
            [
                ['entityType' => Meeting::ENTITY_TYPE, 'ids' => ['m1', 'm2', 'm-missing'], 'sth' => true],
                ['entityType' => Call::ENTITY_TYPE, 'ids' => ['c1', 'c2'], 'sth' => true],
                ['entityType' => Task::ENTITY_TYPE, 'ids' => ['t1'], 'sth' => true],
            ],
            $harness['batchLoadCalls'],
        );

        // 1 attendee status SELECT for MeetingUser (only hydrated m1, m2), 1 for CallUser, 0 for Task.
        $this->assertCount(2, $harness['selectQueries']);
        $this->assertSame('MeetingUser', $harness['selectQueries'][0]->getFrom());
        $this->assertSame(
            [
                'userId' => 'u1',
                'meetingId' => ['m1', 'm2'],
                Attribute::DELETED => false,
            ],
            $harness['selectQueries'][0]->getRaw()['whereClause'],
        );
        $this->assertSame('CallUser', $harness['selectQueries'][1]->getFrom());
        $this->assertSame(
            [
                'userId' => 'u1',
                'callId' => ['c1', 'c2'],
                Attribute::DELETED => false,
            ],
            $harness['selectQueries'][1]->getRaw()['whereClause'],
        );

        // Single batched DELETE for missing-repo (r8), declined (r2, r4), and missing-entity (r7) reminders.
        $this->assertCount(1, $harness['deleteQueries']);
        $this->assertSame(Reminder::ENTITY_TYPE, $harness['deleteQueries'][0]->getFrom());
        $this->assertSame([Attribute::ID => ['r8', 'r2', 'r4', 'r7']], $harness['deleteQueries'][0]->getRaw()['whereClause']);
    }

    public function testNumericStringIdsDoNotCollide(): void
    {
        $mLeadingZero = $this->createTargetEntity(Meeting::ENTITY_TYPE, '0123', [
            'name' => 'Meeting 0123',
            'dateStart' => '2026-12-11 09:00:00',
            'dateStartDate' => null,
        ]);
        $mPlain = $this->createTargetEntity(Meeting::ENTITY_TYPE, '123', [
            'name' => 'Meeting 123',
            'dateStart' => '2026-12-11 10:00:00',
            'dateStartDate' => null,
        ]);

        $reminders = [
            $this->createReminder('01', Meeting::ENTITY_TYPE, '0123'),
            $this->createReminder('1', Meeting::ENTITY_TYPE, '123'),
        ];

        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [
                Meeting::ENTITY_TYPE => [$mLeadingZero, $mPlain],
            ],
            statusRowsByMiddleType: [
                'MeetingUser' => [
                    ['entityId' => '0123', 'status' => Meeting::ATTENDEE_STATUS_ACCEPTED],
                    ['entityId' => '123', 'status' => Meeting::ATTENDEE_STATUS_DECLINED],
                ],
            ],
            failOnLinkMultipleLoad: true,
        );

        $result = $harness['provider']->get($this->createUser('007'));

        $this->assertCount(1, $result);
        $this->assertSame('01', $result[0]->getId());
        $this->assertSame('0123', $result[0]->getData()->id);
        $this->assertSame('Meeting 0123', $result[0]->getData()->name);

        $this->assertCount(1, $harness['deleteQueries']);
        $this->assertSame([Attribute::ID => ['1']], $harness['deleteQueries'][0]->getRaw()['whereClause']);
    }

    public function testChunksEntityHydrationAttendeeStatusOver200AndDeletesOver500(): void
    {
        $reminders = [];
        $meetings = [];
        $statusRows = [];

        for ($i = 1; $i <= 505; $i++) {
            $mId = sprintf('m%04d', $i);
            $rId = sprintf('r%04d', $i);

            $reminders[] = $this->createReminder($rId, Meeting::ENTITY_TYPE, $mId);
            $meetings[] = $this->createTargetEntity(Meeting::ENTITY_TYPE, $mId, [
                'name' => 'Meeting ' . $i,
                'dateStart' => '2026-12-11 10:00:00',
            ]);

            $statusRows[] = [
                'entityId' => $mId,
                'status' => $i <= 501
                    ? Meeting::ATTENDEE_STATUS_DECLINED
                    : Meeting::ATTENDEE_STATUS_ACCEPTED,
            ];
        }

        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [Meeting::ENTITY_TYPE => $meetings],
            statusRowsByMiddleType: ['MeetingUser' => $statusRows],
            failOnLinkMultipleLoad: true,
        );

        $result = $harness['provider']->get($this->createUser('u1'));

        // 4 accepted reminders returned (r0502..r0505).
        $this->assertSame(
            ['r0502', 'r0503', 'r0504', 'r0505'],
            array_map(fn (Item $item) => $item->getId(), $result),
        );

        // Entity hydration chunked in 200-ID batches: 200, 200, 105.
        $this->assertSame(
            [200, 200, 105],
            array_map(fn (array $call) => count($call['ids']), $harness['batchLoadCalls']),
        );

        // Attendee status SELECT chunked in 200-ID batches: 200, 200, 105.
        $this->assertSame(
            [200, 200, 105],
            array_map(fn (Select $q) => count($q->getRaw()['whereClause']['meetingId']), $harness['selectQueries']),
        );

        // Reminder DELETE chunked in 500-ID batches: 500, 1.
        $this->assertSame(
            [500, 1],
            array_map(fn (Delete $q) => count($q->getRaw()['whereClause'][Attribute::ID]), $harness['deleteQueries']),
        );
    }

    public function testFallsBackForNonRdbRepositoryNonStandardRelationAndSupportsCustomActivity(): void
    {
        // Custom standard MANY_MANY activity entity with custom relationName & midKeys.
        $this->rawDefsMap['CustomActivity'] = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'dateStart' => ['type' => AttributeType::DATETIME],
                'dateStartDate' => ['type' => AttributeType::DATE],
                'usersIds' => [
                    'type' => AttributeType::JSON_ARRAY,
                    'notStorable' => true,
                    'isLinkMultipleIdList' => true,
                ],
                'usersColumns' => [
                    'type' => AttributeType::JSON_OBJECT,
                    'notStorable' => true,
                ],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
            'fields' => [
                'users' => [
                    'type' => 'linkMultiple',
                    'columns' => ['status' => 'acceptanceStatus'],
                ],
            ],
            'relations' => [
                'users' => [
                    'type' => RelationType::MANY_MANY,
                    'entity' => 'User',
                    'foreign' => 'customActivities',
                    'relationName' => 'customActivityUser',
                    'midKeys' => ['customEventId', 'attendeeUserId'],
                    'additionalColumns' => [
                        'status' => ['type' => AttributeType::VARCHAR],
                    ],
                    'columnAttributeMap' => [
                        'status' => 'acceptanceStatus',
                    ],
                ],
            ],
        ];
        $this->rawDefsMap['CustomActivityUser'] = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'customEventId' => ['type' => AttributeType::FOREIGN_ID],
                'attendeeUserId' => ['type' => AttributeType::FOREIGN_ID],
                'status' => ['type' => AttributeType::VARCHAR],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
        ];

        // RDB entity with non-standard relation (hasMany instead of manyMany) -> must fall back to getLinkMultipleColumn.
        $this->rawDefsMap['CustomNonStandardEvent'] = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'dateStart' => ['type' => AttributeType::DATETIME],
                'usersIds' => [
                    'type' => AttributeType::JSON_ARRAY,
                    'notStorable' => true,
                    'isLinkMultipleIdList' => true,
                ],
                'usersColumns' => [
                    'type' => AttributeType::JSON_OBJECT,
                    'notStorable' => true,
                ],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
            'relations' => [
                'users' => [
                    'type' => RelationType::HAS_MANY,
                    'entity' => 'User',
                ],
            ],
        ];

        // Non-RDB repository entity -> must fall back to getEntityById & getLinkMultipleColumn.
        $this->rawDefsMap['NonRdbEvent'] = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'dateStart' => ['type' => AttributeType::DATETIME],
                'usersIds' => [
                    'type' => AttributeType::JSON_ARRAY,
                    'notStorable' => true,
                    'isLinkMultipleIdList' => true,
                ],
                'usersColumns' => [
                    'type' => AttributeType::JSON_OBJECT,
                    'notStorable' => true,
                ],
            ],
            'relations' => [
                'users' => [
                    'type' => RelationType::MANY_MANY,
                    'entity' => 'User',
                    'relationName' => 'nonRdbEventUser',
                ],
            ],
        ];

        $this->rebuildMetadata();

        $customAccepted = $this->createTargetEntity('CustomActivity', 'ca1', [
            'name' => 'Custom Sync',
            'dateStart' => '2026-12-11 14:00:00',
        ]);
        $customDeclined = $this->createTargetEntity('CustomActivity', 'ca2', [
            'name' => 'Custom Declined',
            'dateStart' => '2026-12-11 15:00:00',
        ]);

        $nonStdFallbackCalls = [];
        $nonStdDeclined = $this->createSpyTargetEntity(
            'CustomNonStandardEvent',
            'ns1',
            ['name' => 'NonStd Event', 'dateStart' => '2026-12-11 16:00:00'],
            Meeting::ATTENDEE_STATUS_DECLINED,
            $nonStdFallbackCalls,
        );

        $nonRdbFallbackCalls = [];
        $nonRdbAccepted = $this->createSpyTargetEntity(
            'NonRdbEvent',
            'nr1',
            ['name' => 'NonRdb Event', 'dateStart' => '2026-12-11 17:00:00'],
            Meeting::ATTENDEE_STATUS_ACCEPTED,
            $nonRdbFallbackCalls,
        );

        $reminders = [
            $this->createReminder('r-ca1', 'CustomActivity', 'ca1'),
            $this->createReminder('r-ca2', 'CustomActivity', 'ca2'),
            $this->createReminder('r-ns1', 'CustomNonStandardEvent', 'ns1'),
            $this->createReminder('r-nr1', 'NonRdbEvent', 'nr1'),
        ];

        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [
                'CustomActivity' => [$customAccepted, $customDeclined],
                'CustomNonStandardEvent' => [$nonStdDeclined],
                'NonRdbEvent' => [$nonRdbAccepted],
            ],
            statusRowsByMiddleType: [
                'CustomActivityUser' => [
                    ['entityId' => 'ca1', 'status' => Meeting::ATTENDEE_STATUS_ACCEPTED],
                    ['entityId' => 'ca2', 'status' => Meeting::ATTENDEE_STATUS_DECLINED],
                ],
            ],
            nonRdbTypes: ['NonRdbEvent'],
        );

        $result = $harness['provider']->get($this->createUser('u1'));

        $this->assertSame(['r-ca1', 'r-nr1'], array_map(fn (Item $item) => $item->getId(), $result));

        // Non-RDB entity hydrated via getEntityById fallback only.
        $this->assertSame([['NonRdbEvent', 'nr1']], $harness['getEntityByIdCalls']);

        // CustomActivity resolved dynamically from EntityDefs & queried via CustomActivityUser.
        $this->assertCount(1, $harness['selectQueries']);
        $this->assertSame('CustomActivityUser', $harness['selectQueries'][0]->getFrom());
        $this->assertSame(
            [
                'attendeeUserId' => 'u1',
                'customEventId' => ['ca1', 'ca2'],
                Attribute::DELETED => false,
            ],
            $harness['selectQueries'][0]->getRaw()['whereClause'],
        );

        // Both non-standard RDB relation and non-RDB entity fell back cleanly to getLinkMultipleColumn.
        $this->assertSame([['ns1', 'users', 'status', 'u1']], $nonStdFallbackCalls);
        $this->assertSame([['nr1', 'users', 'status', 'u1']], $nonRdbFallbackCalls);

        // Declined reminders from both batched & fallback paths deleted in single batch DELETE.
        $this->assertCount(1, $harness['deleteQueries']);
        $this->assertSame(
            [Attribute::ID => ['r-ca2', 'r-ns1']],
            $harness['deleteQueries'][0]->getRaw()['whereClause'],
        );
    }

    public function testComposedSqlValidForMysqlAndPostgresql(): void
    {
        $m1 = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm1', [
            'name' => 'Standup',
            'dateStart' => '2026-12-11 09:00:00',
        ]);
        $m2 = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm2', [
            'name' => 'Sync',
            'dateStart' => '2026-12-11 10:00:00',
        ]);

        $reminders = [
            $this->createReminder('r1', Meeting::ENTITY_TYPE, 'm1'),
            $this->createReminder('r2', Meeting::ENTITY_TYPE, 'm2'),
        ];

        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [Meeting::ENTITY_TYPE => [$m1, $m2]],
            statusRowsByMiddleType: [
                'MeetingUser' => [
                    ['entityId' => 'm1', 'status' => Meeting::ATTENDEE_STATUS_DECLINED],
                    ['entityId' => 'm2', 'status' => Meeting::ATTENDEE_STATUS_DECLINED],
                ],
            ],
            failOnLinkMultipleLoad: true,
        );

        $result = $harness['provider']->get($this->createUser('u1'));

        $this->assertSame([], $result);
        $this->assertCount(1, $harness['selectQueries']);
        $this->assertCount(1, $harness['deleteQueries']);

        [$mysql, $pg] = $this->createComposers();

        $mysqlSelect = $mysql->composeSelect($harness['selectQueries'][0]);
        $pgSelect = $pg->composeSelect($harness['selectQueries'][0]);

        $this->assertSame(
            "SELECT meeting_user.meeting_id AS `entityId`, meeting_user.status AS `status` FROM `meeting_user` WHERE meeting_user.user_id = 'u1' AND meeting_user.meeting_id IN ('m1','m2') AND meeting_user.deleted = 0",
            $mysqlSelect,
        );

        $this->assertSame(
            'SELECT "meeting_user"."meeting_id" AS "entityId", "meeting_user"."status" AS "status" FROM "meeting_user" WHERE "meeting_user"."user_id" = \'u1\' AND "meeting_user"."meeting_id" IN (\'m1\',\'m2\') AND "meeting_user"."deleted" = false',
            $pgSelect,
        );

        $mysqlDelete = $mysql->composeDelete($harness['deleteQueries'][0]);
        $pgDelete = $pg->composeDelete($harness['deleteQueries'][0]);

        $this->assertSame("DELETE FROM `reminder` WHERE reminder.id IN ('r1','r2')", $mysqlDelete);
        $this->assertSame('DELETE FROM "reminder" WHERE "reminder"."id" IN (\'r1\',\'r2\')', $pgDelete);
    }

    public function testAuditR1GuardsNumericZeroPreloadedColumnsConditionsAndNonMiddleStatusFallback(): void
    {
        // 1. Custom activity with NO fields.users.columns despite middle additionalColumns.status -> must fall back, NOT query middle.status.
        $this->rawDefsMap['NoColumnsEvent'] = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'dateStart' => ['type' => AttributeType::DATETIME],
                'usersIds' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true, 'isLinkMultipleIdList' => true],
                'usersNames' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                'usersColumns' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
            'fields' => [
                'users' => ['type' => 'linkMultiple'],
            ],
            'relations' => [
                'users' => [
                    'type' => RelationType::MANY_MANY,
                    'entity' => 'User',
                    'foreign' => 'noColumnsEvents',
                    'relationName' => 'noColumnsEventUser',
                    'midKeys' => ['noColumnsEventId', 'userId'],
                    'additionalColumns' => ['status' => ['type' => AttributeType::VARCHAR]],
                ],
            ],
        ];
        $this->rawDefsMap['NoColumnsEventUser'] = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'noColumnsEventId' => ['type' => AttributeType::FOREIGN_ID],
                'userId' => ['type' => AttributeType::FOREIGN_ID],
                'status' => ['type' => AttributeType::VARCHAR],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
        ];

        // 2. Custom activity whose fields.users.columns['status'] maps to a storable User attribute (not middle column) -> must fall back.
        $this->rawDefsMap['User']['attributes']['customUserStatus'] = ['type' => AttributeType::VARCHAR];
        $this->rawDefsMap['ForeignAttrEvent'] = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'dateStart' => ['type' => AttributeType::DATETIME],
                'usersIds' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true, 'isLinkMultipleIdList' => true],
                'usersNames' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                'usersColumns' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
            'fields' => [
                'users' => ['type' => 'linkMultiple', 'columns' => ['status' => 'customUserStatus']],
            ],
            'relations' => [
                'users' => [
                    'type' => RelationType::MANY_MANY,
                    'entity' => 'User',
                    'foreign' => 'foreignAttrEvents',
                    'relationName' => 'foreignAttrEventUser',
                    'midKeys' => ['foreignAttrEventId', 'userId'],
                    'additionalColumns' => ['status' => ['type' => AttributeType::VARCHAR]],
                ],
            ],
        ];
        $this->rawDefsMap['ForeignAttrEventUser'] = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'foreignAttrEventId' => ['type' => AttributeType::FOREIGN_ID],
                'userId' => ['type' => AttributeType::FOREIGN_ID],
                'status' => ['type' => AttributeType::VARCHAR],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
        ];

        // 3. Middle table missing 'deleted' attribute -> must fall back instead of emitting SQL error.
        $this->rawDefsMap['NoDeletedMidEvent'] = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'dateStart' => ['type' => AttributeType::DATETIME],
                'usersIds' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true, 'isLinkMultipleIdList' => true],
                'usersNames' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                'usersColumns' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
            'fields' => [
                'users' => ['type' => 'linkMultiple', 'columns' => ['status' => 'acceptanceStatus']],
            ],
            'relations' => [
                'users' => [
                    'type' => RelationType::MANY_MANY,
                    'entity' => 'User',
                    'foreign' => 'noDeletedMidEvents',
                    'relationName' => 'noDeletedMidEventUser',
                    'midKeys' => ['noDeletedMidEventId', 'userId'],
                    'columnAttributeMap' => ['status' => 'acceptanceStatus'],
                ],
            ],
        ];
        $this->rawDefsMap['NoDeletedMidEventUser'] = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'noDeletedMidEventId' => ['type' => AttributeType::FOREIGN_ID],
                'userId' => ['type' => AttributeType::FOREIGN_ID],
                'status' => ['type' => AttributeType::VARCHAR],
            ],
        ];

        // 4. Colliding/unknown relation condition ('deleted' => true) -> must fall back.
        $this->rawDefsMap['BadCondEvent'] = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'dateStart' => ['type' => AttributeType::DATETIME],
                'usersIds' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true, 'isLinkMultipleIdList' => true],
                'usersNames' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                'usersColumns' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
            'fields' => [
                'users' => ['type' => 'linkMultiple', 'columns' => ['status' => 'acceptanceStatus']],
            ],
            'relations' => [
                'users' => [
                    'type' => RelationType::MANY_MANY,
                    'entity' => 'User',
                    'foreign' => 'badCondEvents',
                    'relationName' => 'badCondEventUser',
                    'midKeys' => ['badCondEventId', 'userId'],
                    'columnAttributeMap' => ['status' => 'acceptanceStatus'],
                    'conditions' => ['deleted' => true],
                ],
            ],
        ];
        $this->rawDefsMap['BadCondEventUser'] = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'badCondEventId' => ['type' => AttributeType::FOREIGN_ID],
                'userId' => ['type' => AttributeType::FOREIGN_ID],
                'status' => ['type' => AttributeType::VARCHAR],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
        ];

        // 5. Valid relation condition on a storable middle column ('role' => 'host') -> batched with condition applied.
        $this->rawDefsMap['ValidCondEvent'] = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'dateStart' => ['type' => AttributeType::DATETIME],
                'usersIds' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true, 'isLinkMultipleIdList' => true],
                'usersNames' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                'usersColumns' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
            'fields' => [
                'users' => ['type' => 'linkMultiple', 'columns' => ['status' => 'acceptanceStatus']],
            ],
            'relations' => [
                'users' => [
                    'type' => RelationType::MANY_MANY,
                    'entity' => 'User',
                    'foreign' => 'validCondEvents',
                    'relationName' => 'validCondEventUser',
                    'midKeys' => ['validCondEventId', 'userId'],
                    'columnAttributeMap' => ['status' => 'acceptanceStatus'],
                    'conditions' => ['role' => 'host'],
                ],
            ],
        ];
        $this->rawDefsMap['ValidCondEventUser'] = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'validCondEventId' => ['type' => AttributeType::FOREIGN_ID],
                'userId' => ['type' => AttributeType::FOREIGN_ID],
                'status' => ['type' => AttributeType::VARCHAR],
                'role' => ['type' => AttributeType::VARCHAR],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
        ];
        $this->rebuildMetadata();

        // Entity with numeric-string ID '0' and already-preloaded usersColumns (declined in memory -> 0 status SELECTs).
        $mZero = $this->createTargetEntity(Meeting::ENTITY_TYPE, '0', [
            'name' => 'Zero ID Meeting',
            'dateStart' => '2026-12-11 08:00:00',
            'usersColumns' => (object) ['0' => (object) ['status' => Meeting::ATTENDEE_STATUS_ACCEPTED]],
        ]);
        $mPreloadedDeclined = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm-pre-declined', [
            'name' => 'Preloaded Declined',
            'dateStart' => '2026-12-11 08:30:00',
            'usersColumns' => (object) ['0' => (object) ['status' => Meeting::ATTENDEE_STATUS_DECLINED]],
        ]);

        // Fallback entities (pre-seed empty usersColumns on getLinkMultipleColumn fallback by keeping getLinkMultipleColumn returning null).
        $noCols = $this->createTargetEntity('NoColumnsEvent', 'nc1', ['name' => 'NoCols', 'dateStart' => '2026-12-11 09:00:00']);
        $foreignAttr = $this->createTargetEntity('ForeignAttrEvent', 'fa1', ['name' => 'ForeignAttr', 'dateStart' => '2026-12-11 09:10:00']);
        $noDelMid = $this->createTargetEntity('NoDeletedMidEvent', 'nd1', ['name' => 'NoDelMid', 'dateStart' => '2026-12-11 09:20:00']);
        $badCond = $this->createTargetEntity('BadCondEvent', 'bc1', ['name' => 'BadCond', 'dateStart' => '2026-12-11 09:30:00']);
        $validCond = $this->createTargetEntity('ValidCondEvent', 'vc1', ['name' => 'ValidCond', 'dateStart' => '2026-12-11 09:40:00']);

        $reminders = [
            $this->createReminder('r-zero', Meeting::ENTITY_TYPE, '0'),
            $this->createReminder('r-pre-dec', Meeting::ENTITY_TYPE, 'm-pre-declined'),
            $this->createReminder('r-nc', 'NoColumnsEvent', 'nc1'),
            $this->createReminder('r-fa', 'ForeignAttrEvent', 'fa1'),
            $this->createReminder('r-nd', 'NoDeletedMidEvent', 'nd1'),
            $this->createReminder('r-bc', 'BadCondEvent', 'bc1'),
            $this->createReminder('r-vc', 'ValidCondEvent', 'vc1'),
        ];

        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [
                Meeting::ENTITY_TYPE => [$mZero, $mPreloadedDeclined],
                'NoColumnsEvent' => [$noCols],
                'ForeignAttrEvent' => [$foreignAttr],
                'NoDeletedMidEvent' => [$noDelMid],
                'BadCondEvent' => [$badCond],
                'ValidCondEvent' => [$validCond],
            ],
            statusRowsByMiddleType: [
                // Poison rows: if any of these 4 middle tables were wrongly queried, their reminders would be deleted!
                'NoColumnsEventUser' => [['entityId' => 'nc1', 'status' => Meeting::ATTENDEE_STATUS_DECLINED]],
                'ForeignAttrEventUser' => [['entityId' => 'fa1', 'status' => Meeting::ATTENDEE_STATUS_DECLINED]],
                'NoDeletedMidEventUser' => [['entityId' => 'nd1', 'status' => Meeting::ATTENDEE_STATUS_DECLINED]],
                'BadCondEventUser' => [['entityId' => 'bc1', 'status' => Meeting::ATTENDEE_STATUS_DECLINED]],
                'ValidCondEventUser' => [['entityId' => 'vc1', 'status' => Meeting::ATTENDEE_STATUS_ACCEPTED]],
            ],
        );

        $result = $harness['provider']->get($this->createUser('0'));

        // Only ValidCondEventUser should have been queried in batch (Meeting had preloaded usersColumns; 4 unsafe types fell back).
        $this->assertCount(1, $harness['selectQueries']);
        $this->assertSame('ValidCondEventUser', $harness['selectQueries'][0]->getFrom());
        $this->assertSame(
            [
                'userId' => '0',
                'validCondEventId' => ['vc1'],
                Attribute::DELETED => false,
                'role' => 'host',
            ],
            $harness['selectQueries'][0]->getRaw()['whereClause'],
        );

        // Only preloaded declined reminder 'r-pre-dec' should be deleted; 'r-zero' & all 4 fallback events stay!
        $this->assertCount(1, $harness['deleteQueries']);
        $this->assertSame([Attribute::ID => ['r-pre-dec']], $harness['deleteQueries'][0]->getRaw()['whereClause']);

        $returnedIds = array_map(static fn ($item) => $item->getId(), $result);
        $this->assertSame(['r-zero', 'r-nc', 'r-fa', 'r-nd', 'r-bc', 'r-vc'], $returnedIds);
        $this->assertSame('0', $result[0]->getData()->id);
    }

    public function testCaseInsensitiveCollationDoesNotDeleteLiveRemindersAndPreservesAttendeeChecks(): void
    {
        $m1 = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'meet1', [
            'name' => 'CI Meeting 1',
            'dateStart' => '2026-12-11 10:00:00',
            'dateStartDate' => '2026-12-11',
        ]);
        $m2 = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'meet2', [
            'name' => 'CI Meeting 2',
            'dateStart' => '2026-12-11 11:00:00',
        ]);
        $m3 = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'meet3', [
            'name' => 'CI Meeting 3',
            'dateStart' => '2026-12-11 12:00:00',
        ]);
        $m4 = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'meet4', [
            'name' => 'CI Meeting 4',
            'dateStart' => '2026-12-11 13:00:00',
        ]);

        $reminders = [
            // Uppercase entityId duplicated across r1 & r2 -> fallback getById called once.
            $this->createReminder('r1', Meeting::ENTITY_TYPE, 'MEET1'),
            $this->createReminder('r2', Meeting::ENTITY_TYPE, 'MEET1'),
            // Declined meeting where Reminder has uppercase ID and MeetingUser has canonical lowercase ID.
            $this->createReminder('r3', Meeting::ENTITY_TYPE, 'MEET2'),
            // Same chunk has exact 'meet3', case-variant 'MEET3', and PAD-SPACE 'meet3 '.
            $this->createReminder('r4', Meeting::ENTITY_TYPE, 'meet3'),
            $this->createReminder('r5', Meeting::ENTITY_TYPE, 'MEET3'),
            $this->createReminder('r6', Meeting::ENTITY_TYPE, 'meet3 '),
            // Declined meeting where MeetingUser itself stores uppercase 'MEET4'.
            $this->createReminder('r7', Meeting::ENTITY_TYPE, 'MEET4'),
            // Genuinely missing entity -> must still be deleted.
            $this->createReminder('r8', Meeting::ENTITY_TYPE, 'M-MISSING'),
        ];

        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [Meeting::ENTITY_TYPE => [$m1, $m2, $m3, $m4]],
            statusRowsByMiddleType: [
                'MeetingUser' => [
                    ['entityId' => 'meet1', 'status' => Meeting::ATTENDEE_STATUS_ACCEPTED],
                    ['entityId' => 'meet2', 'status' => Meeting::ATTENDEE_STATUS_DECLINED],
                    ['entityId' => 'meet3', 'status' => Meeting::ATTENDEE_STATUS_ACCEPTED],
                    ['entityId' => 'MEET4', 'status' => Meeting::ATTENDEE_STATUS_DECLINED],
                ],
            ],
            failOnLinkMultipleLoad: true,
            caseInsensitiveLookup: true,
        );

        $result = $harness['provider']->get($this->createUser('u1'));

        // All 5 live reminders delivered (NOT deleted!), preserving order and canonical entity IDs.
        $this->assertSame(['r1', 'r2', 'r4', 'r5', 'r6'], array_map(static fn (Item $item) => $item->getId(), $result));
        $this->assertSame('meet1', $result[0]->getData()->id);
        $this->assertSame('meet1', $result[1]->getData()->id);
        $this->assertSame('meet3', $result[2]->getData()->id);
        $this->assertSame('meet3', $result[3]->getData()->id);
        $this->assertSame('meet3', $result[4]->getData()->id);

        // Only declined (r3, r7) and genuinely missing (r8) reminders deleted.
        $this->assertCount(1, $harness['deleteQueries']);
        $this->assertSame(
            [Attribute::ID => ['r3', 'r7', 'r8']],
            $harness['deleteQueries'][0]->getRaw()['whereClause'],
        );

        // Attendee status query deduplicated by canonical stored Meeting IDs.
        $this->assertCount(1, $harness['selectQueries']);
        $statusWhere = $harness['selectQueries'][0]->getRaw()['whereClause'];
        $this->assertSame('u1', $statusWhere['userId']);
        $this->assertFalse($statusWhere[Attribute::DELETED]);
        $queriedMeetingIds = $statusWhere['meetingId'];
        sort($queriedMeetingIds);
        $this->assertSame(['meet1', 'meet2', 'meet3', 'meet4'], $queriedMeetingIds);

        // Duplicate mismatched ID 'MEET1' hit getById at most once.
        $this->assertSame(
            1,
            count(array_filter(
                $harness['repoGetByIdCalls'],
                static fn (array $call): bool => $call === [Meeting::ENTITY_TYPE, 'MEET1'],
            )),
        );
    }

    public function testCaseSensitiveCollationDoesNotFalseMatchDifferentCaseIds(): void
    {
        $m1 = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'meet1', [
            'name' => 'CS Meeting',
            'dateStart' => '2026-12-11 10:00:00',
        ]);

        $reminders = [
            $this->createReminder('r-exact', Meeting::ENTITY_TYPE, 'meet1'),
            $this->createReminder('r-upper', Meeting::ENTITY_TYPE, 'MEET1'),
            $this->createReminder('r-unrelated-missing', Meeting::ENTITY_TYPE, 'other-missing'),
        ];

        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [Meeting::ENTITY_TYPE => [$m1]],
            statusRowsByMiddleType: ['MeetingUser' => []],
            failOnLinkMultipleLoad: true,
            caseInsensitiveLookup: false,
        );

        $result = $harness['provider']->get($this->createUser('u1'));

        $this->assertSame(['r-exact'], array_map(static fn (Item $item) => $item->getId(), $result));
        $this->assertCount(1, $harness['deleteQueries']);
        $this->assertSame(
            [Attribute::ID => ['r-upper', 'r-unrelated-missing']],
            $harness['deleteQueries'][0]->getRaw()['whereClause'],
        );
        // Unrelated missing ASCII ID must not trigger N+1 getById().
        $this->assertNotContains([Meeting::ENTITY_TYPE, 'other-missing'], $harness['repoGetByIdCalls']);
    }

    public function testSkipsInactivePortalAndNotAvailableAclUsersWithoutQueryingReminders(): void
    {
        $m1 = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm1', [
            'name' => 'Meeting',
            'dateStart' => '2026-12-11 10:00:00',
        ]);
        $reminders = [$this->createReminder('r1', Meeting::ENTITY_TYPE, 'm1')];

        // 1. Inactive user -> early return [], 0 reminder queries, 0 ACL lookups.
        $aclCalls = 0;
        $inactiveHarness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [Meeting::ENTITY_TYPE => [$m1]],
            statusRowsByMiddleType: [],
            userAclManagerResolver: static function () use (&$aclCalls): AclManager {
                $aclCalls++;

                throw new LogicException('ACL must not be requested for inactive user.');
            },
        );
        $this->assertSame([], $inactiveHarness['provider']->get($this->createUser('u-inactive', isActive: false)));
        $this->assertSame(0, $aclCalls);
        $this->assertSame(0, $inactiveHarness['reminderFindCalls']);
        $this->assertSame([], $inactiveHarness['deleteQueries']);

        // 2. Portal user -> early return [], 0 reminder queries, 0 ACL lookups.
        $portalHarness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [Meeting::ENTITY_TYPE => [$m1]],
            statusRowsByMiddleType: [],
            userAclManagerResolver: static function () use (&$aclCalls): AclManager {
                $aclCalls++;

                throw new LogicException('ACL must not be requested for portal user.');
            },
        );
        $this->assertSame([], $portalHarness['provider']->get($this->createUser('u-portal', isActive: true, isPortal: true)));
        $this->assertSame(0, $aclCalls);
        $this->assertSame(0, $portalHarness['reminderFindCalls']);
        $this->assertSame([], $portalHarness['deleteQueries']);

        // 3. UserAclManagerProvider throws NotAvailable -> early return [], 0 reminder queries.
        $notAvailHarness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [Meeting::ENTITY_TYPE => [$m1]],
            statusRowsByMiddleType: [],
            userAclManagerResolver: static function (): AclManager {
                throw new NotAvailable('ACL unavailable');
            },
        );
        $this->assertSame([], $notAvailHarness['provider']->get($this->createUser('u-no-acl')));
        $this->assertSame(0, $notAvailHarness['reminderFindCalls']);
        $this->assertSame([], $notAvailHarness['deleteQueries']);
    }

    public function testEnforcesEntityReadAclFieldRedactionAndTaskDefaultDateEnd(): void
    {
        // Remove reminders.dateField from Task defs to exercise the hardcoded Task => 'dateEnd' default.
        $this->rawDefsMap[Task::ENTITY_TYPE]['fields'] = [
            'reminders' => ['type' => 'jsonArray'],
        ];
        $this->rebuildMetadata();

        $mDenied = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm-denied', [
            'name' => 'Denied',
            'dateStart' => '2026-12-11 09:00:00',
        ]);
        $mNotImpl = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm-not-impl', [
            'name' => 'NotImpl',
            'dateStart' => '2026-12-11 09:30:00',
        ]);
        $mMaskName = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm-mask-name', [
            'name' => 'Hidden Name Meeting',
            'dateStart' => '2026-12-11 10:00:00',
            'dateStartDate' => '2026-12-11',
        ]);
        $cMaskDate = $this->createTargetEntity(Call::ENTITY_TYPE, 'c-mask-date', [
            'name' => 'Visible Call',
            'dateStart' => '2026-12-11 11:00:00',
        ]);
        $tDefault = $this->createTargetEntity(Task::ENTITY_TYPE, 't-default', [
            'name' => 'Task With Default DateEnd',
            'dateStart' => '2026-12-10 08:00:00',
            'dateEnd' => '2026-12-11 18:00:00',
            'dateEndDate' => '2026-12-11',
        ]);

        $reminders = [
            $this->createReminder('r-denied', Meeting::ENTITY_TYPE, 'm-denied'),
            $this->createReminder('r-not-impl', Meeting::ENTITY_TYPE, 'm-not-impl'),
            $this->createReminder('r-mask-name', Meeting::ENTITY_TYPE, 'm-mask-name'),
            $this->createReminder('r-mask-date', Call::ENTITY_TYPE, 'c-mask-date'),
            $this->createReminder('r-task', Task::ENTITY_TYPE, 't-default'),
        ];

        $checkFieldCalls = [];
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->willReturnCallback(
            static function (User $user, Entity $entity): bool {
                if ($entity->getId() === 'm-denied') {
                    return false;
                }

                if ($entity->getId() === 'm-not-impl') {
                    throw new NotImplemented('No ACL implementation');
                }

                return true;
            }
        );
        $aclManager->method('checkField')->willReturnCallback(
            static function (User $user, string $entityType, string $field) use (&$checkFieldCalls): bool {
                $checkFieldCalls[] = [$entityType, $field];

                if ($entityType === Meeting::ENTITY_TYPE && $field === Field::NAME) {
                    return false;
                }

                if ($entityType === Call::ENTITY_TYPE && $field === 'dateStart') {
                    return false;
                }

                return true;
            }
        );

        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [
                Meeting::ENTITY_TYPE => [$mDenied, $mNotImpl, $mMaskName],
                Call::ENTITY_TYPE => [$cMaskDate],
                Task::ENTITY_TYPE => [$tDefault],
            ],
            statusRowsByMiddleType: [
                'MeetingUser' => [],
                'CallUser' => [],
            ],
            failOnLinkMultipleLoad: true,
            userAclManagerResolver: static fn (): AclManager => $aclManager,
        );

        $result = $harness['provider']->get($this->createUser('u1'));

        // Denied & NotImplemented reminders deleted; attendee status NOT queried for them.
        $this->assertCount(1, $harness['deleteQueries']);
        $this->assertSame(
            [Attribute::ID => ['r-denied', 'r-not-impl']],
            $harness['deleteQueries'][0]->getRaw()['whereClause'],
        );
        $this->assertSame(['m-mask-name'], $harness['selectQueries'][0]->getRaw()['whereClause']['meetingId']);

        $this->assertSame(['r-mask-name', 'r-mask-date', 'r-task'], array_map(static fn (Item $i) => $i->getId(), $result));

        // Meeting: checkField(name) => false masks name to null while preserving dateStart/dateStartDate.
        $this->assertEquals(
            (object) [
                'id' => 'm-mask-name',
                'entityType' => Meeting::ENTITY_TYPE,
                'name' => null,
                'dateField' => 'dateStart',
                'attributes' => (object) [
                    'dateStart' => '2026-12-11 10:00:00',
                    'dateStartDate' => '2026-12-11',
                ],
            ],
            $result[0]->getData(),
        );

        // Call: checkField(dateStart) => false masks dateStart/dateStartDate to null while preserving name.
        $this->assertEquals(
            (object) [
                'id' => 'c-mask-date',
                'entityType' => Call::ENTITY_TYPE,
                'name' => 'Visible Call',
                'dateField' => 'dateStart',
                'attributes' => (object) [
                    'dateStart' => null,
                    'dateStartDate' => null,
                ],
            ],
            $result[1]->getData(),
        );

        // Task without reminders.dateField defaults to dateEnd and checks ACL on dateEnd.
        $this->assertEquals(
            (object) [
                'id' => 't-default',
                'entityType' => Task::ENTITY_TYPE,
                'name' => 'Task With Default DateEnd',
                'dateField' => 'dateEnd',
                'attributes' => (object) [
                    'dateEnd' => '2026-12-11 18:00:00',
                    'dateEndDate' => '2026-12-11',
                ],
            ],
            $result[2]->getData(),
        );
        $this->assertContains([Task::ENTITY_TYPE, 'dateEnd'], $checkFieldCalls);

        // Also verify Task dateEnd field redaction when checkField('Task', 'dateEnd') => false.
        $taskMaskAcl = $this->createMock(AclManager::class);
        $taskMaskAcl->method('checkEntityRead')->willReturn(true);
        $taskMaskAcl->method('checkField')->willReturnCallback(
            static fn (User $user, string $entityType, string $field): bool => $field !== 'dateEnd'
        );
        $taskMaskHarness = $this->createHarness(
            reminders: [$this->createReminder('r-task-masked', Task::ENTITY_TYPE, 't-default')],
            entitiesByType: [Task::ENTITY_TYPE => [$tDefault]],
            statusRowsByMiddleType: [],
            failOnLinkMultipleLoad: true,
            userAclManagerResolver: static fn (): AclManager => $taskMaskAcl,
        );
        $taskMaskResult = $taskMaskHarness['provider']->get($this->createUser('u1'));
        $this->assertCount(1, $taskMaskResult);
        $this->assertEquals(
            (object) [
                'id' => 't-default',
                'entityType' => Task::ENTITY_TYPE,
                'name' => 'Task With Default DateEnd',
                'dateField' => 'dateEnd',
                'attributes' => (object) [
                    'dateEnd' => null,
                    'dateEndDate' => null,
                ],
            ],
            $taskMaskResult[0]->getData(),
        );
    }

    /**
     * @param list<Reminder> $reminders
     * @param array<string, list<Entity>> $entitiesByType
     * @param array<string, list<array<string, mixed>>> $statusRowsByMiddleType
     * @param list<string> $nonRdbTypes
     * @param (\Closure(User): AclManager)|null $userAclManagerResolver
     * @return array{
     *     provider: PopupNotificationsProvider,
     *     reminderFindCalls: int,
     *     batchLoadCalls: list<array{entityType: string, ids: list<string>, sth: bool}>,
     *     repoGetByIdCalls: list<array{string, string}>,
     *     getEntityByIdCalls: list<array{string, string}>,
     *     selectQueries: list<Select>,
     *     deleteQueries: list<Delete>,
     * }
     */
    private function createHarness(
        array $reminders,
        array $entitiesByType,
        array $statusRowsByMiddleType,
        array $nonRdbTypes = [],
        bool $failOnLinkMultipleLoad = false,
        bool $caseInsensitiveLookup = false,
        ?\Closure $userAclManagerResolver = null,
    ): array {
        $reminderFindCalls = 0;
        $batchLoadCalls = [];
        $repoGetByIdCalls = [];
        $getEntityByIdCalls = [];
        $selectQueries = [];
        $deleteQueries = [];

        $lookupKey = static fn (string $id): string => $caseInsensitiveLookup
            ? "\0" . mb_strtolower(rtrim($id, ' '), 'UTF-8')
            : "\0" . $id;

        $config = $this->createMock(Config::class);
        $config->method('get')
            ->willReturnCallback(fn (string $key, mixed $default = null) => $default);

        $reminderBuilder = $this->createMock(RDBSelectBuilder::class);
        $reminderBuilder->method('select')->willReturnSelf();
        $reminderBuilder->method('where')->willReturnSelf();
        $reminderBuilder->method('find')->willReturnCallback(
            function () use ($reminders, &$reminderFindCalls): EntityCollection {
                $reminderFindCalls++;

                return new EntityCollection($reminders, Reminder::ENTITY_TYPE);
            }
        );

        $reminderRepo = $this->createMock(RDBRepository::class);
        $reminderRepo->method('select')->willReturn($reminderBuilder);
        $reminderRepo->method('where')->willReturn($reminderBuilder);

        $entityIndexByType = [];
        foreach ($entitiesByType as $entityType => $list) {
            foreach ($list as $entity) {
                $entityIndexByType[$entityType][$lookupKey($entity->getId())] = $entity;
            }
        }

        /** @var array<string, Repository<Entity>> $repoMap */
        $repoMap = [
            Reminder::ENTITY_TYPE => $reminderRepo,
        ];

        foreach (array_keys($this->rawDefsMap) as $entityType) {
            if ($entityType === Reminder::ENTITY_TYPE || str_ends_with($entityType, 'User')) {
                continue;
            }

            if (in_array($entityType, $nonRdbTypes, true)) {
                $repoMap[$entityType] = $this->createMock(Repository::class);

                continue;
            }

            $repo = $this->createMock(RDBRepository::class);

            if ($failOnLinkMultipleLoad) {
                $repo->method('getRelation')->willThrowException(
                    new LogicException("N+1 getRelation/loadLinkMultipleField must not be called for $entityType.")
                );
            } else {
                $relationBuilder = $this->createMock(\Espo\ORM\Repository\RDBRelationSelectBuilder::class);
                $relationBuilder->method('select')->willReturnSelf();
                $relationBuilder->method('order')->willReturnSelf();
                $relationBuilder->method('limit')->willReturnSelf();
                $relationBuilder->method('where')->willReturnSelf();
                $relationBuilder->method('sth')->willReturnSelf();
                $relationBuilder->method('find')->willReturn(new EntityCollection());

                $relation = $this->createMock(\Espo\ORM\Repository\RDBRelation::class);
                $relation->method('select')->willReturn($relationBuilder);
                $relation->method('order')->willReturn($relationBuilder);
                $relation->method('limit')->willReturn($relationBuilder);
                $relation->method('where')->willReturn($relationBuilder);
                $relation->method('sth')->willReturn($relationBuilder);
                $relation->method('find')->willReturn(new EntityCollection());
                $repo->method('getRelation')->willReturn($relation);
            }

            $repo->method('getById')->willReturnCallback(
                function (string $id) use ($entityType, $entityIndexByType, &$repoGetByIdCalls, $lookupKey): ?Entity {
                    $repoGetByIdCalls[] = [$entityType, $id];

                    return $entityIndexByType[$entityType][$lookupKey($id)] ?? null;
                }
            );

            $repo->method('where')->willReturnCallback(
                function (array $where) use ($entityType, $entityIndexByType, &$batchLoadCalls, $lookupKey): RDBSelectBuilder {
                    $ids = $where[Attribute::ID] ?? [];
                    /** @var list<string> $idList */
                    $idList = is_array($ids) ? array_values($ids) : [(string) $ids];

                    $useSth = false;

                    $builder = $this->createMock(RDBSelectBuilder::class);
                    $builder->method('sth')->willReturnCallback(function () use (&$useSth, $builder): RDBSelectBuilder {
                        $useSth = true;

                        return $builder;
                    });
                    $builder->method('find')->willReturnCallback(
                        function () use ($entityType, $idList, $entityIndexByType, &$batchLoadCalls, &$useSth, $lookupKey): EntityCollection {
                            $batchLoadCalls[] = [
                                'entityType' => $entityType,
                                'ids' => $idList,
                                'sth' => $useSth,
                            ];

                            $found = [];
                            $seenStored = [];
                            foreach ($idList as $id) {
                                $key = $lookupKey($id);
                                if (isset($entityIndexByType[$entityType][$key])) {
                                    $entity = $entityIndexByType[$entityType][$key];
                                    $storedKey = "\0" . $entity->getId();
                                    if (!isset($seenStored[$storedKey])) {
                                        $seenStored[$storedKey] = true;
                                        $found[] = $entity;
                                    }
                                }
                            }

                            return new EntityCollection($found, $entityType);
                        }
                    );

                    return $builder;
                }
            );

            $repoMap[$entityType] = $repo;
        }

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use (&$selectQueries, &$deleteQueries, $statusRowsByMiddleType, $lookupKey): PDOStatement {
                if ($query instanceof Select) {
                    $selectQueries[] = $query;
                    $middleType = (string) ($query->getFrom() ?? '');
                    $where = $query->getRaw()['whereClause'] ?? [];
                    $allRows = $statusRowsByMiddleType[$middleType] ?? [];

                    // Filter mock rows to IDs actually requested in this chunk.
                    $requestedEntityIds = null;
                    foreach ($where as $k => $v) {
                        if (is_array($v) && $k !== Attribute::DELETED) {
                            $requestedEntityIds = [];
                            foreach ($v as $item) {
                                $requestedEntityIds[$lookupKey((string) $item)] = true;
                            }
                        }
                    }

                    $filtered = [];
                    foreach ($allRows as $row) {
                        if (
                            $requestedEntityIds === null ||
                            isset($requestedEntityIds[$lookupKey((string) ($row['entityId'] ?? ''))])
                        ) {
                            $filtered[] = $row;
                        }
                    }

                    return $this->createStatement($filtered);
                }

                if ($query instanceof Delete) {
                    $deleteQueries[] = $query;

                    return $this->createStatement([]);
                }

                throw new LogicException('Unexpected query type: ' . $query::class);
            }
        );

        /** @var EntityManager&MockObject $entityManager */
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($this->ormDefs);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(Reminder::class)
            ->willReturn($reminderRepo);
        $entityManager->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => isset($repoMap[$type]));
        $entityManager->method('getRepository')
            ->willReturnCallback(function (string $type) use ($repoMap): Repository {
                if (!isset($repoMap[$type])) {
                    throw new LogicException("Repository '$type' does not exist.");
                }

                return $repoMap[$type];
            });
        $entityManager->method('getRDBRepository')
            ->willReturnCallback(function (string $type) use ($repoMap): RDBRepository {
                $repo = $repoMap[$type] ?? null;

                if (!$repo instanceof RDBRepository) {
                    throw new LogicException("Repository '$type' is not RDB.");
                }

                return $repo;
            });
        $entityManager->method('getEntityById')
            ->willReturnCallback(
                function (string $type, string $id) use ($entityIndexByType, &$getEntityByIdCalls, $lookupKey): ?Entity {
                    $getEntityByIdCalls[] = [$type, $id];

                    return $entityIndexByType[$type][$lookupKey($id)] ?? null;
                }
            );

        // Bind entityManager into target entities so any unintended loadLinkMultipleField hits our spy repo.
        foreach ($entitiesByType as $list) {
            foreach ($list as $entity) {
                if ($entity instanceof BaseEntity) {
                    $ref = new \ReflectionProperty(BaseEntity::class, 'entityManager');
                    $ref->setValue($entity, $entityManager);
                }
            }
        }

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);

        $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        if ($userAclManagerResolver !== null) {
            $userAclManagerProvider->method('get')->willReturnCallback($userAclManagerResolver);
        } else {
            $userAclManagerProvider->method('get')->willReturn($aclManager);
        }

        $provider = new PopupNotificationsProvider($config, $entityManager, $userAclManagerProvider);

        return [
            'provider' => $provider,
            'reminderFindCalls' => &$reminderFindCalls,
            'batchLoadCalls' => &$batchLoadCalls,
            'repoGetByIdCalls' => &$repoGetByIdCalls,
            'getEntityByIdCalls' => &$getEntityByIdCalls,
            'selectQueries' => &$selectQueries,
            'deleteQueries' => &$deleteQueries,
        ];
    }

    private function createUser(string $id, bool $isActive = true, bool $isPortal = false): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('isActive')->willReturn($isActive);
        $user->method('isPortal')->willReturn($isPortal);

        return $user;
    }

    private function createReminder(string $id, string $entityType, string $entityId): Reminder
    {
        $reminder = new Reminder(Reminder::ENTITY_TYPE, $this->rawDefsMap[Reminder::ENTITY_TYPE]);
        $reminder->set([
            'id' => $id,
            'entityType' => $entityType,
            'entityId' => $entityId,
        ]);
        $reminder->setAsNotNew();
        $reminder->setAsFetched();

        return $reminder;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createTargetEntity(string $entityType, string $id, array $values = []): CoreEntity
    {
        $entity = new CoreEntity($entityType, $this->rawDefsMap[$entityType]);
        $entity->set(array_merge(['id' => $id], $values));
        $entity->setAsNotNew();
        $entity->setAsFetched();

        return $entity;
    }

    /**
     * @param array<string, mixed> $values
     * @param list<array{string, string, string, string}> $calls
     */
    private function createSpyTargetEntity(
        string $entityType,
        string $id,
        array $values,
        ?string $statusToReturn,
        array &$calls,
    ): CoreEntity {
        $recorder = function (string $entityId, string $field, string $column, string $userId) use (&$calls): void {
            $calls[] = [$entityId, $field, $column, $userId];
        };

        $entity = new class (
            $entityType,
            $this->rawDefsMap[$entityType],
            $statusToReturn,
            $recorder,
        ) extends CoreEntity {
            /**
             * @param array<string, mixed> $defs
             * @param \Closure(string, string, string, string): void $recorder
             */
            public function __construct(
                string $entityType,
                array $defs,
                private ?string $statusToReturn,
                private \Closure $recorder,
            ) {
                parent::__construct($entityType, $defs);
            }

            public function getLinkMultipleColumn(string $field, string $column, string $id): mixed
            {
                ($this->recorder)($this->getId(), $field, $column, $id);

                return $this->statusToReturn;
            }
        };

        $entity->set(array_merge(['id' => $id], $values));
        $entity->setAsNotNew();
        $entity->setAsFetched();

        return $entity;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function createStatement(array $rows): PDOStatement
    {
        $stmt = $this->createMock(PDOStatement::class);
        $index = 0;

        $stmt->method('fetch')
            ->with(PDO::FETCH_ASSOC)
            ->willReturnCallback(function () use ($rows, &$index): array|false {
                if (!isset($rows[$index])) {
                    return false;
                }

                return $rows[$index++];
            });

        return $stmt;
    }

    /**
     * @return array{MysqlQueryComposer, PostgresqlQueryComposer}
     */
    private function createComposers(): array
    {
        $pdo = new class extends PDO {
            public function __construct() {}

            public function quote(string $string, int $type = PDO::PARAM_STR): string
            {
                return "'" . str_replace("'", "''", $string) . "'";
            }
        };

        $metadata = $this->ormMetadata;

        $entityFactory = new class ($metadata) implements EntityFactory {
            public function __construct(private OrmMetadata $metadata) {}

            public function create(string $entityType): Entity
            {
                return new BaseEntity($entityType, $this->metadata->get($entityType) ?? []);
            }

            public function setEntityManager(EntityManager $entityManager): void {}

            public function setValueAccessorFactory(ValueAccessorFactory $valueAccessorFactory): void {}
        };

        return [
            new MysqlQueryComposer($pdo, $entityFactory, $this->ormMetadata),
            new PostgresqlQueryComposer($pdo, $entityFactory, $this->ormMetadata),
        ];
    }

    private function rebuildMetadata(): void
    {
        $raw = $this->rawDefsMap;

        $provider = new class ($raw) implements MetadataDataProvider {
            /** @param array<string, array<string, mixed>> $data */
            public function __construct(private array $data) {}

            /** @return array<string, array<string, mixed>> */
            public function get(): array
            {
                return $this->data;
            }
        };

        $this->ormMetadata = new OrmMetadata($provider, new EventDispatcher());
        $this->ormDefs = $this->ormMetadata->getDefs();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function createDefaultDefsMap(): array
    {
        return [
            Reminder::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'entityId' => ['type' => AttributeType::FOREIGN_ID],
                    'entityType' => ['type' => AttributeType::VARCHAR],
                    'type' => ['type' => AttributeType::VARCHAR],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'remindAt' => ['type' => AttributeType::DATETIME],
                    'startAt' => ['type' => AttributeType::DATETIME],
                    'seconds' => ['type' => AttributeType::INT],
                    'isSubmitted' => ['type' => AttributeType::BOOL],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            'User' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'acceptanceStatus' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [
                    'meetings' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => Meeting::ENTITY_TYPE,
                        'foreign' => 'users',
                        'relationName' => 'meetingUser',
                        'columnAttributeMap' => ['status' => 'acceptanceStatus'],
                    ],
                    'calls' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => Call::ENTITY_TYPE,
                        'foreign' => 'users',
                        'relationName' => 'callUser',
                        'columnAttributeMap' => ['status' => 'acceptanceStatus'],
                    ],
                ],
            ],
            Meeting::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'dateStart' => ['type' => AttributeType::DATETIME],
                    'dateStartDate' => ['type' => AttributeType::DATE],
                    'usersIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        'isLinkMultipleIdList' => true,
                    ],
                    'usersNames' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                    'usersColumns' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'fields' => [
                    'users' => [
                        'type' => 'linkMultiple',
                        'columns' => ['status' => 'acceptanceStatus'],
                    ],
                ],
                'relations' => [
                    'users' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'User',
                        'foreign' => 'meetings',
                        'relationName' => 'meetingUser',
                        'midKeys' => ['meetingId', 'userId'],
                        'additionalColumns' => [
                            'status' => ['type' => AttributeType::VARCHAR, 'len' => 36, 'default' => 'None'],
                        ],
                        'columnAttributeMap' => ['status' => 'acceptanceStatus'],
                    ],
                ],
            ],
            'MeetingUser' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'meetingId' => ['type' => AttributeType::FOREIGN_ID],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            Call::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'dateStart' => ['type' => AttributeType::DATETIME],
                    'usersIds' => [
                        'type' => AttributeType::JSON_ARRAY,
                        'notStorable' => true,
                        'isLinkMultipleIdList' => true,
                    ],
                    'usersNames' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                    'usersColumns' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'fields' => [
                    'users' => [
                        'type' => 'linkMultiple',
                        'columns' => ['status' => 'acceptanceStatus'],
                    ],
                ],
                'relations' => [
                    'users' => [
                        'type' => RelationType::MANY_MANY,
                        'entity' => 'User',
                        'foreign' => 'calls',
                        'relationName' => 'callUser',
                        'midKeys' => ['callId', 'userId'],
                        'additionalColumns' => [
                            'status' => ['type' => AttributeType::VARCHAR, 'len' => 36, 'default' => 'None'],
                        ],
                        'columnAttributeMap' => ['status' => 'acceptanceStatus'],
                    ],
                ],
            ],
            'CallUser' => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'callId' => ['type' => AttributeType::FOREIGN_ID],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
            ],
            Task::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'dateStart' => ['type' => AttributeType::DATETIME],
                    'dateEnd' => ['type' => AttributeType::DATETIME],
                    'dateEndDate' => ['type' => AttributeType::DATE],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'fields' => [
                    'reminders' => [
                        'type' => 'jsonArray',
                        'dateField' => 'dateEnd',
                    ],
                ],
            ],
        ];
    }
}
