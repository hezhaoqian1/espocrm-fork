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

namespace tests\unit\Espo\Modules\Crm\Jobs;

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\AclManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\Core\WebSocket\ConfigDataProvider;
use Espo\Core\WebSocket\Submission as WebSocketSubmission;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Reminder;
use Espo\Modules\Crm\Entities\Task;
use Espo\Modules\Crm\Jobs\SubmitPopupReminders;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\DefsData;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager as OrmEntityManager;
use Espo\ORM\EventDispatcher;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Delete;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\ORM\Value\ValueAccessorFactory;
use LogicException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SubmitPopupRemindersTest extends TestCase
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

    public function testSkipsImmediatelyWhenWebSocketDisabled(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $config = $this->createMock(Config::class);
        $wsSubmission = $this->createMock(WebSocketSubmission::class);
        $wsSubmission->expects($this->never())->method('submit');

        $log = $this->createMock(Log::class);
        $wsConfig = $this->createMock(ConfigDataProvider::class);
        $wsConfig->method('isEnabled')->willReturn(false);

        $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);

        $job = new SubmitPopupReminders($entityManager, $config, $wsSubmission, $log, $wsConfig, $userAclManagerProvider);
        $job->run();
    }

    public function testEmptyRemindersDoesNoFurtherQueriesOrSubmissions(): void
    {
        $harness = $this->createHarness(
            reminders: [],
            entitiesByType: [],
            statusRowsByMiddleType: [],
        );

        $harness['job']->run();

        $this->assertSame([], $harness['userBatchLoadCalls']);
        $this->assertSame([], $harness['batchLoadCalls']);
        $this->assertSame([], $harness['getEntityByIdCalls']);
        $this->assertSame([], $harness['selectQueries']);
        $this->assertSame([], $harness['deleteQueries']);
        $this->assertSame([], $harness['updateQueries']);
        $this->assertSame([], $harness['saveEntityCalls']);
        $this->assertSame([], $harness['deleteFromDbCalls']);
        $this->assertSame([], $harness['wsSubmissions']);
    }

    public function testBatchesEntityLoadsAttendeeChecksDeletesUpdatesAndCachesDateField(): void
    {
        $this->rawDefsMap['CustomEvent'] = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'dateDue' => ['type' => AttributeType::DATETIME],
                'dateDueDate' => ['type' => AttributeType::DATE],
                'deleted' => ['type' => AttributeType::BOOL],
            ],
            'fields' => [
                'reminders' => [
                    'type' => 'jsonArray',
                    'dateField' => 'dateDue',
                ],
            ],
        ];
        $this->rebuildMetadata();

        $m1 = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm1', [
            'name' => 'Kickoff',
            'dateStart' => '2026-12-11 10:00:00',
            'dateStartDate' => '2026-12-11',
        ]);
        $m2 = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm2', [
            'name' => 'Planning',
            'dateStart' => '2026-12-11 11:00:00',
            'dateStartDate' => null,
        ]);
        $c1 = $this->createTargetEntity(Call::ENTITY_TYPE, 'c1', [
            'name' => 'Customer Call',
            'dateStart' => '2026-12-11 12:00:00',
        ]);
        $t1 = $this->createTargetEntity(Task::ENTITY_TYPE, 't1', [
            'name' => 'Ship Feature',
            'dateEnd' => '2026-12-11 18:00:00',
            'dateEndDate' => '2026-12-11',
        ]);
        $ce1 = $this->createTargetEntity('CustomEvent', 'ce1', [
            'name' => 'Custom Milestone',
            'dateDue' => '2026-12-11 19:00:00',
            'dateDueDate' => '2026-12-11',
        ]);

        $reminders = [
            $this->createReminder('r1', 'u1', Meeting::ENTITY_TYPE, 'm1'),
            $this->createReminder('r2', 'u2', Meeting::ENTITY_TYPE, 'm1'), // declined for u2
            $this->createReminder('r3', 'u1', Call::ENTITY_TYPE, 'c1'), // non-attendee -> keep
            $this->createReminder('r4', 'u2', Task::ENTITY_TYPE, 't1'), // Task -> dateEnd
            $this->createReminder('r5', 'u1', 'CustomEvent', 'ce1'), // custom reminders.dateField = dateDue
            $this->createReminder('r6', 'u1', Meeting::ENTITY_TYPE, 'm-missing'), // missing entity -> delete
            $this->createReminder('r7', 'u1', 'RemovedEntity', 'x1'), // missing repository -> delete
            $this->createReminder('r8', '', Meeting::ENTITY_TYPE, 'm1'), // missing userId -> delete
            $this->createReminder('r9', 'u1', Meeting::ENTITY_TYPE, 'm2'), // second Meeting -> dateField cached
        ];

        $defsGetEntityCalls = [];
        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [
                Meeting::ENTITY_TYPE => [$m1, $m2],
                Call::ENTITY_TYPE => [$c1],
                Task::ENTITY_TYPE => [$t1],
                'CustomEvent' => [$ce1],
            ],
            statusRowsByMiddleType: [
                'MeetingUser' => [
                    ['entityId' => 'm1', 'userId' => 'u1', 'status' => Meeting::ATTENDEE_STATUS_ACCEPTED],
                    ['entityId' => 'm1', 'userId' => 'u2', 'status' => Meeting::ATTENDEE_STATUS_DECLINED],
                    ['entityId' => 'm2', 'userId' => 'u1', 'status' => Meeting::ATTENDEE_STATUS_ACCEPTED],
                ],
                'CallUser' => [],
            ],
            failOnLinkMultipleLoad: true,
            onDefsGetEntity: function (string $entityType) use (&$defsGetEntityCalls): void {
                $defsGetEntityCalls[] = $entityType;
            },
        );

        $harness['job']->run();

        // Zero N+1 individual entity loads, saves, or deletes.
        $this->assertSame([], $harness['getEntityByIdCalls']);
        $this->assertSame([], $harness['userGetByIdCalls']);
        $this->assertSame([], $harness['repoGetByIdCalls']);
        $this->assertSame([], $harness['saveEntityCalls']);
        $this->assertSame([], $harness['deleteFromDbCalls']);

        // 1 batch load for users (deduplicated) + 1 batch load per valid entity type.
        $this->assertSame(
            [
                ['ids' => ['u1', 'u2'], 'sth' => true],
            ],
            $harness['userBatchLoadCalls'],
        );
        $this->assertSame(
            [
                ['entityType' => Meeting::ENTITY_TYPE, 'ids' => ['m1', 'm-missing', 'm2'], 'sth' => true],
                ['entityType' => Call::ENTITY_TYPE, 'ids' => ['c1'], 'sth' => true],
                ['entityType' => Task::ENTITY_TYPE, 'ids' => ['t1'], 'sth' => true],
                ['entityType' => 'CustomEvent', 'ids' => ['ce1'], 'sth' => true],
            ],
            $harness['batchLoadCalls'],
        );

        // 1 attendee status SELECT for MeetingUser, 1 for CallUser, 0 for Task/CustomEvent.
        $this->assertCount(2, $harness['selectQueries']);
        $this->assertSame('MeetingUser', $harness['selectQueries'][0]->getFrom());
        $this->assertSame(
            [
                'meetingId' => ['m1', 'm2'],
                'userId' => ['u1', 'u2'],
                Attribute::DELETED => false,
            ],
            $harness['selectQueries'][0]->getRaw()['whereClause'],
        );
        $this->assertSame('CallUser', $harness['selectQueries'][1]->getFrom());
        $this->assertSame(
            [
                'callId' => ['c1'],
                'userId' => ['u1'],
                Attribute::DELETED => false,
            ],
            $harness['selectQueries'][1]->getRaw()['whereClause'],
        );

        // Single batched DELETE for invalid/missing/declined reminders.
        $this->assertCount(1, $harness['deleteQueries']);
        $this->assertSame(Reminder::ENTITY_TYPE, $harness['deleteQueries'][0]->getFrom());
        $this->assertSame(
            [Attribute::ID => ['r7', 'r8', 'r6', 'r2']],
            $this->canonicalizeIdListWhere($harness['deleteQueries'][0]->getRaw()['whereClause'], ['r2', 'r6', 'r7', 'r8']),
        );

        // Single batched UPDATE marking submitted reminders isSubmitted = true.
        $this->assertCount(1, $harness['updateQueries']);
        $this->assertSame(Reminder::ENTITY_TYPE, $harness['updateQueries'][0]->getIn());
        $this->assertSame(['isSubmitted' => true], $harness['updateQueries'][0]->getSet());
        $this->assertSame(
            [Attribute::ID => ['r1', 'r3', 'r4', 'r5', 'r9']],
            $this->canonicalizeIdListWhere($harness['updateQueries'][0]->getRaw()['whereClause'], ['r1', 'r3', 'r4', 'r5', 'r9']),
        );

        // Date field lookup for Meeting cached (resolved once for dateField across r1 and r9;
        // total getEntity('Meeting') calls <= 2: at most once for relation metadata + once for dateField).
        $meetingDefsCalls = count(array_filter($defsGetEntityCalls, fn (string $t) => $t === Meeting::ENTITY_TYPE));
        $this->assertLessThanOrEqual(2, $meetingDefsCalls);

        // Exact WebSocket submissions preserving user grouping, order, and payload shape.
        $this->assertCount(2, $harness['wsSubmissions']);

        $this->assertSame('popupNotifications.event', $harness['wsSubmissions'][0]['category']);
        $this->assertSame('u1', $harness['wsSubmissions'][0]['userId']);
        $this->assertEquals(
            [
                'list' => [
                    [
                        'id' => 'r1',
                        'data' => (object) [
                            'id' => 'm1',
                            'entityType' => Meeting::ENTITY_TYPE,
                            'name' => 'Kickoff',
                            'dateField' => 'dateStart',
                            'attributes' => (object) [
                                'dateStart' => '2026-12-11 10:00:00',
                                'dateStartDate' => '2026-12-11',
                            ],
                        ],
                    ],
                    [
                        'id' => 'r3',
                        'data' => (object) [
                            'id' => 'c1',
                            'entityType' => Call::ENTITY_TYPE,
                            'name' => 'Customer Call',
                            'dateField' => 'dateStart',
                            'attributes' => (object) [
                                'dateStart' => '2026-12-11 12:00:00',
                                'dateStartDate' => null,
                            ],
                        ],
                    ],
                    [
                        'id' => 'r5',
                        'data' => (object) [
                            'id' => 'ce1',
                            'entityType' => 'CustomEvent',
                            'name' => 'Custom Milestone',
                            'dateField' => 'dateDue',
                            'attributes' => (object) [
                                'dateDue' => '2026-12-11 19:00:00',
                                'dateDueDate' => '2026-12-11',
                            ],
                        ],
                    ],
                    [
                        'id' => 'r9',
                        'data' => (object) [
                            'id' => 'm2',
                            'entityType' => Meeting::ENTITY_TYPE,
                            'name' => 'Planning',
                            'dateField' => 'dateStart',
                            'attributes' => (object) [
                                'dateStart' => '2026-12-11 11:00:00',
                                'dateStartDate' => null,
                            ],
                        ],
                    ],
                ],
            ],
            $harness['wsSubmissions'][0]['data'],
        );

        $this->assertSame('popupNotifications.event', $harness['wsSubmissions'][1]['category']);
        $this->assertSame('u2', $harness['wsSubmissions'][1]['userId']);
        $this->assertEquals(
            [
                'list' => [
                    [
                        'id' => 'r4',
                        'data' => (object) [
                            'id' => 't1',
                            'entityType' => Task::ENTITY_TYPE,
                            'name' => 'Ship Feature',
                            'dateField' => 'dateEnd',
                            'attributes' => (object) [
                                'dateEnd' => '2026-12-11 18:00:00',
                                'dateEndDate' => '2026-12-11',
                            ],
                        ],
                    ],
                ],
            ],
            $harness['wsSubmissions'][1]['data'],
        );
    }

    public function testNumericStringEntityAndUserIdsDoNotCollide(): void
    {
        $mLeadingZero = $this->createTargetEntity(Meeting::ENTITY_TYPE, '0123', [
            'name' => 'Meeting 0123',
            'dateStart' => '2026-12-11 09:00:00',
        ]);
        $mPlain = $this->createTargetEntity(Meeting::ENTITY_TYPE, '123', [
            'name' => 'Meeting 123',
            'dateStart' => '2026-12-11 10:00:00',
        ]);

        $reminders = [
            $this->createReminder('01', '007', Meeting::ENTITY_TYPE, '0123'), // accepted
            $this->createReminder('1', '7', Meeting::ENTITY_TYPE, '0123'), // declined
            $this->createReminder('02', '007', Meeting::ENTITY_TYPE, '123'), // declined
            $this->createReminder('2', '7', Meeting::ENTITY_TYPE, '123'), // accepted
        ];

        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [Meeting::ENTITY_TYPE => [$mLeadingZero, $mPlain]],
            statusRowsByMiddleType: [
                'MeetingUser' => [
                    ['entityId' => '0123', 'userId' => '007', 'status' => Meeting::ATTENDEE_STATUS_ACCEPTED],
                    ['entityId' => '0123', 'userId' => '7', 'status' => Meeting::ATTENDEE_STATUS_DECLINED],
                    ['entityId' => '123', 'userId' => '007', 'status' => Meeting::ATTENDEE_STATUS_DECLINED],
                    ['entityId' => '123', 'userId' => '7', 'status' => Meeting::ATTENDEE_STATUS_ACCEPTED],
                ],
            ],
            failOnLinkMultipleLoad: true,
        );

        $harness['job']->run();

        // Exactly 2 WebSocket submissions with distinct string userIds '007' and '7'.
        $this->assertCount(2, $harness['wsSubmissions']);
        $this->assertSame('007', $harness['wsSubmissions'][0]['userId']);
        $this->assertSame('01', $harness['wsSubmissions'][0]['data']['list'][0]['id']);
        $this->assertSame('0123', $harness['wsSubmissions'][0]['data']['list'][0]['data']->id);

        $this->assertSame('7', $harness['wsSubmissions'][1]['userId']);
        $this->assertSame('2', $harness['wsSubmissions'][1]['data']['list'][0]['id']);
        $this->assertSame('123', $harness['wsSubmissions'][1]['data']['list'][0]['data']->id);

        $this->assertCount(1, $harness['deleteQueries']);
        $this->assertSame([Attribute::ID => ['1', '02']], $harness['deleteQueries'][0]->getRaw()['whereClause']);

        $this->assertCount(1, $harness['updateQueries']);
        $this->assertSame([Attribute::ID => ['01', '2']], $harness['updateQueries'][0]->getRaw()['whereClause']);
    }

    public function testChunksOver200EntitiesOver200UsersAndOver500DeletesAndUpdates(): void
    {
        // Part A: 505 valid Meetings + 505 missing Meetings -> tests 200-entity hydration,
        // 200-entity attendee chunking, 500-ID UPDATE chunking, and 500-ID DELETE chunking.
        $reminders = [];
        $meetings = [];
        $statusRows = [];

        for ($i = 1; $i <= 505; $i++) {
            $mId = sprintf('m%04d', $i);
            $uId = 'u' . (($i % 2) + 1);
            $reminders[] = $this->createReminder(sprintf('rs%04d', $i), $uId, Meeting::ENTITY_TYPE, $mId);
            $meetings[] = $this->createTargetEntity(Meeting::ENTITY_TYPE, $mId, [
                'name' => 'Meeting ' . $i,
                'dateStart' => '2026-12-11 10:00:00',
            ]);
            $statusRows[] = [
                'entityId' => $mId,
                'userId' => $uId,
                'status' => Meeting::ATTENDEE_STATUS_ACCEPTED,
            ];
        }

        for ($i = 1; $i <= 505; $i++) {
            $reminders[] = $this->createReminder(
                sprintf('rd%04d', $i),
                'u1',
                Meeting::ENTITY_TYPE,
                sprintf('missing%04d', $i),
            );
        }

        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [Meeting::ENTITY_TYPE => $meetings],
            statusRowsByMiddleType: ['MeetingUser' => $statusRows],
            failOnLinkMultipleLoad: true,
        );

        $harness['job']->run();

        // 1010 unique Meeting IDs -> 6 hydration chunks: 200, 200, 200, 200, 200, 10.
        $this->assertSame(
            [200, 200, 200, 200, 200, 10],
            array_map(fn (array $c) => count($c['ids']), $harness['batchLoadCalls']),
        );

        // 505 hydrated Meetings -> 3 attendee status chunks: 200, 200, 105.
        $this->assertSame(
            [200, 200, 105],
            array_map(fn (Select $q) => count($q->getRaw()['whereClause']['meetingId']), $harness['selectQueries']),
        );

        // 505 deletes -> 2 chunks: 500, 5.
        $this->assertSame(
            [500, 5],
            array_map(fn (Delete $q) => count($q->getRaw()['whereClause'][Attribute::ID]), $harness['deleteQueries']),
        );

        // 505 updates -> 2 chunks: 500, 5.
        $this->assertSame(
            [500, 5],
            array_map(fn (Update $q) => count($q->getRaw()['whereClause'][Attribute::ID]), $harness['updateQueries']),
        );

        // Part B: All-hands meeting (1 Meeting, 450 distinct users, 1 declined at index 449 -> no missed pair!).
        $allHands = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm-all', [
            'name' => 'All Hands',
            'dateStart' => '2026-12-11 14:00:00',
        ]);
        $allHandsReminders = [];
        $allHandsStatusRows = [];

        for ($i = 1; $i <= 450; $i++) {
            $uId = sprintf('u%04d', $i);
            $allHandsReminders[] = $this->createReminder(sprintf('ra%04d', $i), $uId, Meeting::ENTITY_TYPE, 'm-all');
            $allHandsStatusRows[] = [
                'entityId' => 'm-all',
                'userId' => $uId,
                'status' => $i === 449
                    ? Meeting::ATTENDEE_STATUS_DECLINED
                    : Meeting::ATTENDEE_STATUS_ACCEPTED,
            ];
        }

        $allHandsHarness = $this->createHarness(
            reminders: $allHandsReminders,
            entitiesByType: [Meeting::ENTITY_TYPE => [$allHands]],
            statusRowsByMiddleType: ['MeetingUser' => $allHandsStatusRows],
            failOnLinkMultipleLoad: true,
        );

        $allHandsHarness['job']->run();

        $this->assertSame(
            [200, 200, 50],
            array_map(fn (array $c) => count($c['ids']), $allHandsHarness['userBatchLoadCalls']),
        );
        $this->assertCount(1, $allHandsHarness['batchLoadCalls']);
        $this->assertSame(
            [200, 200, 50],
            array_map(fn (Select $q) => count($q->getRaw()['whereClause']['userId']), $allHandsHarness['selectQueries']),
        );
        $this->assertCount(1, $allHandsHarness['deleteQueries']);
        $this->assertSame([Attribute::ID => ['ra0449']], $allHandsHarness['deleteQueries'][0]->getRaw()['whereClause']);
        $this->assertCount(1, $allHandsHarness['updateQueries']);
        $this->assertCount(449, $allHandsHarness['updateQueries'][0]->getRaw()['whereClause'][Attribute::ID]);
        $this->assertCount(449, $allHandsHarness['wsSubmissions']);
    }

    public function testFallsBackForNonRdbRepositoryAndNonStandardUsersRelation(): void
    {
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
        $this->rawDefsMap['NonStandardRdbEvent'] = [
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
        $this->rebuildMetadata();

        $nonRdbCalls = [];
        $nonRdbEntity = $this->createSpyTargetEntity(
            'NonRdbEvent',
            'nr1',
            ['name' => 'NonRdb', 'dateStart' => '2026-12-11 10:00:00'],
            Meeting::ATTENDEE_STATUS_ACCEPTED,
            $nonRdbCalls,
        );

        $nonStdCalls = [];
        $nonStdEntity = $this->createSpyTargetEntity(
            'NonStandardRdbEvent',
            'ns1',
            ['name' => 'NonStd', 'dateStart' => '2026-12-11 11:00:00'],
            Meeting::ATTENDEE_STATUS_DECLINED,
            $nonStdCalls,
        );

        $reminders = [
            $this->createReminder('r-nr', 'u1', 'NonRdbEvent', 'nr1'),
            $this->createReminder('r-ns', 'u1', 'NonStandardRdbEvent', 'ns1'),
        ];

        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [
                'NonRdbEvent' => [$nonRdbEntity],
                'NonStandardRdbEvent' => [$nonStdEntity],
            ],
            statusRowsByMiddleType: [],
            nonRdbTypes: ['NonRdbEvent'],
        );

        $harness['job']->run();

        $this->assertSame([['NonRdbEvent', 'nr1']], $harness['getEntityByIdCalls']);
        $this->assertSame([['nr1', 'users', 'status', 'u1']], $nonRdbCalls);
        $this->assertSame([['ns1', 'users', 'status', 'u1']], $nonStdCalls);
        $this->assertSame([], $harness['selectQueries']);

        $this->assertCount(1, $harness['deleteQueries']);
        $this->assertSame([Attribute::ID => ['r-ns']], $harness['deleteQueries'][0]->getRaw()['whereClause']);

        $this->assertCount(1, $harness['updateQueries']);
        $this->assertSame([Attribute::ID => ['r-nr']], $harness['updateQueries'][0]->getRaw()['whereClause']);

        $this->assertCount(1, $harness['wsSubmissions']);
        $this->assertSame('u1', $harness['wsSubmissions'][0]['userId']);
        $this->assertSame('r-nr', $harness['wsSubmissions'][0]['data']['list'][0]['id']);
    }

    public function testWebSocketExceptionIsIsolatedAndLoggedPerUser(): void
    {
        $m1 = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm1', [
            'name' => 'Sync',
            'dateStart' => '2026-12-11 10:00:00',
        ]);

        $reminders = [
            $this->createReminder('r1', 'u1', Meeting::ENTITY_TYPE, 'm1'),
            $this->createReminder('r2', 'u2', Meeting::ENTITY_TYPE, 'm1'),
            $this->createReminder('r3', 'u3', Meeting::ENTITY_TYPE, 'm1'),
        ];

        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [Meeting::ENTITY_TYPE => [$m1]],
            statusRowsByMiddleType: ['MeetingUser' => []],
            failOnLinkMultipleLoad: true,
            wsThrowForUserId: 'u2',
        );

        $harness['job']->run();

        // u1 and u3 still succeeded despite u2 throwing.
        $this->assertSame(['u1', 'u3'], array_column($harness['wsSubmissions'], 'userId'));
        $this->assertSame(['Job SubmitPopupReminders: [503] WS down'], $harness['loggedErrors']);

        // Batch UPDATE for all 3 reminders still executed.
        $this->assertCount(1, $harness['updateQueries']);
        $this->assertSame([Attribute::ID => ['r1', 'r2', 'r3']], $harness['updateQueries'][0]->getRaw()['whereClause']);
    }

    public function testComposedSqlValidForMysqlAndPostgresql(): void
    {
        $m1 = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm1', [
            'name' => 'Standup',
            'dateStart' => '2026-12-11 09:00:00',
        ]);
        $m2 = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm2', [
            'name' => 'Retro',
            'dateStart' => '2026-12-11 10:00:00',
        ]);

        $reminders = [
            $this->createReminder('r1', 'u1', Meeting::ENTITY_TYPE, 'm1'),
            $this->createReminder('r2', 'u2', Meeting::ENTITY_TYPE, 'm2'),
        ];

        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [Meeting::ENTITY_TYPE => [$m1, $m2]],
            statusRowsByMiddleType: [
                'MeetingUser' => [
                    ['entityId' => 'm1', 'userId' => 'u1', 'status' => Meeting::ATTENDEE_STATUS_ACCEPTED],
                    ['entityId' => 'm2', 'userId' => 'u2', 'status' => Meeting::ATTENDEE_STATUS_DECLINED],
                ],
            ],
            failOnLinkMultipleLoad: true,
        );

        $harness['job']->run();

        $this->assertCount(1, $harness['selectQueries']);
        $this->assertCount(1, $harness['deleteQueries']);
        $this->assertCount(1, $harness['updateQueries']);

        [$mysql, $pg] = $this->createComposers();

        $mysqlSelect = $mysql->composeSelect($harness['selectQueries'][0]);
        $pgSelect = $pg->composeSelect($harness['selectQueries'][0]);

        $this->assertSame(
            "SELECT meeting_user.meeting_id AS `entityId`, meeting_user.user_id AS `userId`, meeting_user.status AS `status` FROM `meeting_user` WHERE meeting_user.meeting_id IN ('m1','m2') AND meeting_user.user_id IN ('u1','u2') AND meeting_user.deleted = 0",
            $mysqlSelect,
        );

        $this->assertSame(
            'SELECT "meeting_user"."meeting_id" AS "entityId", "meeting_user"."user_id" AS "userId", "meeting_user"."status" AS "status" FROM "meeting_user" WHERE "meeting_user"."meeting_id" IN (\'m1\',\'m2\') AND "meeting_user"."user_id" IN (\'u1\',\'u2\') AND "meeting_user"."deleted" = false',
            $pgSelect,
        );

        $mysqlDelete = $mysql->composeDelete($harness['deleteQueries'][0]);
        $pgDelete = $pg->composeDelete($harness['deleteQueries'][0]);

        $this->assertSame("DELETE FROM `reminder` WHERE reminder.id IN ('r2')", $mysqlDelete);
        $this->assertSame('DELETE FROM "reminder" WHERE "reminder"."id" IN (\'r2\')', $pgDelete);

        $mysqlUpdate = $mysql->composeUpdate($harness['updateQueries'][0]);
        $pgUpdate = $pg->composeUpdate($harness['updateQueries'][0]);

        $this->assertSame("UPDATE `reminder` SET reminder.is_submitted = 1 WHERE reminder.id IN ('r1')", $mysqlUpdate);
        $this->assertSame('UPDATE "reminder" SET "is_submitted" = true WHERE "reminder"."id" IN (\'r1\')', $pgUpdate);
    }

    public function testAuditR1GuardsNumericZeroPreloadedColumnsConditionsUnsafeStatusAndScopedUserChunks(): void
    {
        // Unsafe custom entity: missing fields.users.columns despite middle additionalColumns.status -> must fall back.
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

        // Colliding condition ('userId' => 'evil') -> must fall back instead of overwriting distantKey!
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
                    'conditions' => ['userId' => 'evil'],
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
        $this->rebuildMetadata();

        // Numeric-string entityId '0' & userId '0' (must NOT be deleted as falsy!).
        $mZero = $this->createTargetEntity(Meeting::ENTITY_TYPE, '0', [
            'name' => 'Zero Meeting',
            'dateStart' => '2026-12-11 08:00:00',
            'usersColumns' => (object) ['0' => (object) ['status' => Meeting::ATTENDEE_STATUS_ACCEPTED]],
        ]);
        // Two meetings with disjoint users (>200 total unique users -> 2 user chunks; each chunk must scope meetingId only to its intersecting meeting!).
        $mA = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm-a', ['name' => 'Meeting A', 'dateStart' => '2026-12-11 09:00:00']);
        $mB = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm-b', ['name' => 'Meeting B', 'dateStart' => '2026-12-11 10:00:00']);
        $noCols = $this->createTargetEntity('NoColumnsEvent', 'nc1', ['name' => 'NoCols', 'dateStart' => '2026-12-11 11:00:00']);
        $badCond = $this->createTargetEntity('BadCondEvent', 'bc1', ['name' => 'BadCond', 'dateStart' => '2026-12-11 12:00:00']);

        $reminders = [
            $this->createReminder('r-zero', '0', Meeting::ENTITY_TYPE, '0'),
            $this->createReminder('r-nc', '0', 'NoColumnsEvent', 'nc1'),
            $this->createReminder('r-bc', '0', 'BadCondEvent', 'bc1'),
        ];

        for ($i = 1; $i <= 200; $i++) {
            $reminders[] = $this->createReminder('r-a-' . $i, 'ua-' . $i, Meeting::ENTITY_TYPE, 'm-a');
        }
        for ($i = 1; $i <= 5; $i++) {
            $reminders[] = $this->createReminder('r-b-' . $i, 'ub-' . $i, Meeting::ENTITY_TYPE, 'm-b');
        }

        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [
                Meeting::ENTITY_TYPE => [$mZero, $mA, $mB],
                'NoColumnsEvent' => [$noCols],
                'BadCondEvent' => [$badCond],
            ],
            statusRowsByMiddleType: [
                'MeetingUser' => [],
                'NoColumnsEventUser' => [['entityId' => 'nc1', 'userId' => '0', 'status' => Meeting::ATTENDEE_STATUS_DECLINED]],
                'BadCondEventUser' => [['entityId' => 'bc1', 'userId' => '0', 'status' => Meeting::ATTENDEE_STATUS_DECLINED]],
            ],
        );

        $harness['job']->run();

        // Zero deletes (neither 'r-zero' nor fallback 'r-nc'/'r-bc' should be deleted).
        $this->assertSame([], $harness['deleteQueries']);

        // MeetingUser should have 2 status queries: chunk 1 ONLY includes 'm-a', chunk 2 ONLY includes 'm-b' (no '0', no cross-meeting pollution).
        $this->assertCount(2, $harness['selectQueries']);
        $this->assertSame('MeetingUser', $harness['selectQueries'][0]->getFrom());
        $this->assertSame(['m-a'], $harness['selectQueries'][0]->getRaw()['whereClause']['meetingId']);
        $this->assertCount(200, $harness['selectQueries'][0]->getRaw()['whereClause']['userId']);
        $this->assertSame(['m-b'], $harness['selectQueries'][1]->getRaw()['whereClause']['meetingId']);
        $this->assertCount(5, $harness['selectQueries'][1]->getRaw()['whereClause']['userId']);

        // User '0' received all 3 reminders (r-zero, r-nc, r-bc) and was submitted cleanly.
        $wsByUser = [];
        foreach ($harness['wsSubmissions'] as $sub) {
            $wsByUser["\0" . $sub['userId']] = $sub['data']['list'];
        }
        $this->assertArrayHasKey("\0" . '0', $wsByUser);
        $this->assertSame(['r-zero', 'r-nc', 'r-bc'], array_column($wsByUser["\0" . '0'], 'id'));
    }

    public function testCaseInsensitiveCollationDoesNotDeleteLiveRemindersAndPreservesAttendeeChecks(): void
    {
        $u1 = $this->createUser('user1');
        $u2 = $this->createUser('user2');

        $m1 = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'meet1', [
            'name' => 'CI Meeting 1',
            'dateStart' => '2026-12-11 10:00:00',
            'dateStartDate' => '2026-12-11',
        ]);
        $m2 = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'meet2', [
            'name' => 'CI Meeting 2',
            'dateStart' => '2026-12-11 11:00:00',
            'dateStartDate' => null,
        ]);
        $m3 = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'meet3', [
            'name' => 'CI Meeting 3',
            'dateStart' => '2026-12-11 12:00:00',
            'dateStartDate' => null,
        ]);

        $reminders = [
            // Case-mismatched userId + entityId (duplicated across r1 & r2 -> fallback getById cached!).
            $this->createReminder('r1', 'USER1', Meeting::ENTITY_TYPE, 'MEET1'),
            $this->createReminder('r2', 'USER1', Meeting::ENTITY_TYPE, 'MEET1'),
            // Declined user whose Reminder has uppercase FK, MeetingUser has canonical lowercase IDs.
            $this->createReminder('r3', 'USER2', Meeting::ENTITY_TYPE, 'MEET1'),
            // Declined user where MeetingUser itself has case-mismatched FKs.
            $this->createReminder('r4', 'USER1', Meeting::ENTITY_TYPE, 'MEET2'),
            // Same chunk has BOTH exact 'meet3' and case-variant 'MEET3' (plus PAD-SPACE trailing space 'meet3 ').
            $this->createReminder('r5', 'user1', Meeting::ENTITY_TYPE, 'meet3'),
            $this->createReminder('r6', 'USER1', Meeting::ENTITY_TYPE, 'MEET3'),
            $this->createReminder('r7', 'user1 ', Meeting::ENTITY_TYPE, 'meet3 '),
            // Genuinely missing entity -> must still be deleted.
            $this->createReminder('r8', 'USER1', Meeting::ENTITY_TYPE, 'M-MISSING'),
        ];

        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [Meeting::ENTITY_TYPE => [$m1, $m2, $m3]],
            statusRowsByMiddleType: [
                'MeetingUser' => [
                    ['entityId' => 'meet1', 'userId' => 'user1', 'status' => Meeting::ATTENDEE_STATUS_ACCEPTED],
                    ['entityId' => 'meet1', 'userId' => 'user2', 'status' => Meeting::ATTENDEE_STATUS_DECLINED],
                    ['entityId' => 'MEET2', 'userId' => 'USER1', 'status' => Meeting::ATTENDEE_STATUS_DECLINED],
                    ['entityId' => 'meet3', 'userId' => 'user1', 'status' => Meeting::ATTENDEE_STATUS_ACCEPTED],
                ],
            ],
            failOnLinkMultipleLoad: true,
            users: [$u1, $u2],
            caseInsensitiveLookup: true,
        );

        $harness['job']->run();

        // Only declined (r3, r4) and genuinely missing (r8) reminders deleted; NO live reminders destroyed!
        $this->assertCount(1, $harness['deleteQueries']);
        $this->canonicalizeIdListWhere($harness['deleteQueries'][0]->getRaw()['whereClause'], ['r3', 'r4', 'r8']);

        // All 5 live reminders submitted and grouped under canonical userId 'user1'.
        $this->assertCount(1, $harness['updateQueries']);
        $this->canonicalizeIdListWhere($harness['updateQueries'][0]->getRaw()['whereClause'], ['r1', 'r2', 'r5', 'r6', 'r7']);

        $this->assertCount(1, $harness['wsSubmissions']);
        $this->assertSame('user1', $harness['wsSubmissions'][0]['userId']);
        $this->assertSame(
            ['r1', 'r2', 'r5', 'r6', 'r7'],
            array_column($harness['wsSubmissions'][0]['data']['list'], 'id'),
        );
        $this->assertSame('meet1', $harness['wsSubmissions'][0]['data']['list'][0]['data']->id);
        $this->assertSame('meet3', $harness['wsSubmissions'][0]['data']['list'][3]['data']->id);

        // Attendee status query used canonical stored entity/user IDs (deduplicated!).
        $this->assertCount(1, $harness['selectQueries']);
        $this->assertSame(
            [
                'meetingId' => ['meet1', 'meet2', 'meet3'],
                'userId' => ['user1', 'user2'],
                Attribute::DELETED => false,
            ],
            $harness['selectQueries'][0]->getRaw()['whereClause'],
        );

        // Duplicate mismatched IDs ('USER1', 'MEET1') hit getById at most once each!
        $this->assertSame(1, count(array_keys($harness['userGetByIdCalls'], 'USER1', true)));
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
        $u1 = $this->createUser('user1');
        $m1 = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'meet1', [
            'name' => 'CS Meeting',
            'dateStart' => '2026-12-11 10:00:00',
        ]);

        // Under case-sensitive DB (e.g. PostgreSQL), 'MEET1' and 'USER1' do NOT exist when only 'meet1'/'user1' exist.
        $reminders = [
            $this->createReminder('r-exact', 'user1', Meeting::ENTITY_TYPE, 'meet1'),
            $this->createReminder('r-upper-entity', 'user1', Meeting::ENTITY_TYPE, 'MEET1'),
            $this->createReminder('r-upper-user', 'USER1', Meeting::ENTITY_TYPE, 'meet1'),
            $this->createReminder('r-unrelated-missing', 'user1', Meeting::ENTITY_TYPE, 'other-missing'),
        ];

        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [Meeting::ENTITY_TYPE => [$m1]],
            statusRowsByMiddleType: ['MeetingUser' => []],
            failOnLinkMultipleLoad: true,
            users: [$u1],
            caseInsensitiveLookup: false,
        );

        $harness['job']->run();

        $this->assertCount(1, $harness['deleteQueries']);
        $this->canonicalizeIdListWhere(
            $harness['deleteQueries'][0]->getRaw()['whereClause'],
            ['r-upper-entity', 'r-upper-user', 'r-unrelated-missing'],
        );

        $this->assertCount(1, $harness['updateQueries']);
        $this->assertSame([Attribute::ID => ['r-exact']], $harness['updateQueries'][0]->getRaw()['whereClause']);

        $this->assertCount(1, $harness['wsSubmissions']);
        $this->assertSame('user1', $harness['wsSubmissions'][0]['userId']);
        $this->assertSame(['r-exact'], array_column($harness['wsSubmissions'][0]['data']['list'], 'id'));

        // Unrelated missing ASCII ID 'other-missing' must NOT trigger an N+1 getById() call.
        $this->assertNotContains([Meeting::ENTITY_TYPE, 'other-missing'], $harness['repoGetByIdCalls']);
    }

    public function testAclEnforcementFieldRedactionAndTaskDefaultDateEnd(): void
    {
        // Remove reminders.dateField from Task defs to exercise the hardcoded Task => 'dateEnd' default.
        $this->rawDefsMap[Task::ENTITY_TYPE]['fields'] = [
            'reminders' => ['type' => 'jsonArray'],
        ];
        $this->rebuildMetadata();

        $uActive = $this->createUser('u-active', isActive: true, isPortal: false);
        $uInactive = $this->createUser('u-inactive', isActive: false, isPortal: false);
        $uPortal = $this->createUser('u-portal', isActive: true, isPortal: true);
        $uNoAcl = $this->createUser('u-no-acl', isActive: true, isPortal: false);
        $uMaskName = $this->createUser('u-mask-name', isActive: true, isPortal: false);
        $uMaskDate = $this->createUser('u-mask-date', isActive: true, isPortal: false);

        $mAllowed = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm-ok', [
            'name' => 'Secret Meeting',
            'dateStart' => '2026-12-11 10:00:00',
            'dateStartDate' => '2026-12-11',
        ]);
        $mDenied = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm-denied', [
            'name' => 'Denied Meeting',
            'dateStart' => '2026-12-11 11:00:00',
        ]);
        $mNotImpl = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm-not-impl', [
            'name' => 'NotImpl Meeting',
            'dateStart' => '2026-12-11 12:00:00',
        ]);
        $mOnlyInactive = $this->createTargetEntity(Meeting::ENTITY_TYPE, 'm-inactive-only', [
            'name' => 'Should Not Load',
            'dateStart' => '2026-12-11 13:00:00',
        ]);
        $t1 = $this->createTargetEntity(Task::ENTITY_TYPE, 't-default', [
            'name' => 'Default Task',
            'dateStart' => '2026-12-10 09:00:00',
            'dateEnd' => '2026-12-11 18:00:00',
            'dateEndDate' => '2026-12-11',
        ]);

        $reminders = [
            $this->createReminder('r-inactive', 'u-inactive', Meeting::ENTITY_TYPE, 'm-inactive-only'),
            $this->createReminder('r-portal', 'u-portal', Meeting::ENTITY_TYPE, 'm-inactive-only'),
            $this->createReminder('r-missing-user', 'u-ghost', Meeting::ENTITY_TYPE, 'm-inactive-only'),
            $this->createReminder('r-not-avail-1', 'u-no-acl', Meeting::ENTITY_TYPE, 'm-inactive-only'),
            $this->createReminder('r-not-avail-2', 'u-no-acl', Meeting::ENTITY_TYPE, 'm-ok'),
            $this->createReminder('r-denied', 'u-active', Meeting::ENTITY_TYPE, 'm-denied'),
            $this->createReminder('r-not-impl', 'u-active', Meeting::ENTITY_TYPE, 'm-not-impl'),
            $this->createReminder('r-mask-name', 'u-mask-name', Meeting::ENTITY_TYPE, 'm-ok'),
            $this->createReminder('r-mask-date', 'u-mask-date', Meeting::ENTITY_TYPE, 'm-ok'),
            $this->createReminder('r-task-ok', 'u-active', Task::ENTITY_TYPE, 't-default'),
            $this->createReminder('r-task-mask-date', 'u-mask-date', Task::ENTITY_TYPE, 't-default'),
        ];

        $aclProviderCallsByUser = [];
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
                $checkFieldCalls[] = [$user->getId(), $entityType, $field];

                if ($user->getId() === 'u-mask-name' && $field === Field::NAME) {
                    return false;
                }

                if ($user->getId() === 'u-mask-date' && ($field === 'dateStart' || $field === 'dateEnd')) {
                    return false;
                }

                return true;
            }
        );

        $harness = $this->createHarness(
            reminders: $reminders,
            entitiesByType: [
                Meeting::ENTITY_TYPE => [$mAllowed, $mDenied, $mNotImpl, $mOnlyInactive],
                Task::ENTITY_TYPE => [$t1],
            ],
            statusRowsByMiddleType: ['MeetingUser' => []],
            failOnLinkMultipleLoad: true,
            users: [$uActive, $uInactive, $uPortal, $uNoAcl, $uMaskName, $uMaskDate],
            userAclManagerResolver: static function (User $user) use ($aclManager, &$aclProviderCallsByUser): AclManager {
                $uid = $user->getId();
                $aclProviderCallsByUser[$uid] = ($aclProviderCallsByUser[$uid] ?? 0) + 1;

                if ($uid === 'u-no-acl') {
                    throw new NotAvailable('ACL unavailable');
                }

                return $aclManager;
            },
        );

        $harness['job']->run();

        // UserAclManagerProvider::get() called once for u-no-acl (NotAvailable cached across r-not-avail-1 & r-not-avail-2)
        // and never called for inactive/portal users.
        $this->assertSame(1, $aclProviderCallsByUser['u-no-acl'] ?? 0);
        $this->assertArrayNotHasKey('u-inactive', $aclProviderCallsByUser);
        $this->assertArrayNotHasKey('u-portal', $aclProviderCallsByUser);

        // m-inactive-only was never loaded because every user referencing it was rejected before target hydration.
        $loadedMeetingIds = [];
        foreach ($harness['batchLoadCalls'] as $call) {
            if ($call['entityType'] === Meeting::ENTITY_TYPE) {
                $loadedMeetingIds = array_merge($loadedMeetingIds, $call['ids']);
            }
        }
        $this->assertNotContains('m-inactive-only', $loadedMeetingIds);

        // Attendee status query only ran for authorized meeting 'm-ok' (never m-denied or m-not-impl).
        $this->assertCount(1, $harness['selectQueries']);
        $this->assertSame(['m-ok'], $harness['selectQueries'][0]->getRaw()['whereClause']['meetingId']);

        // All rejected reminders deleted in one batch.
        $this->assertCount(1, $harness['deleteQueries']);
        $this->canonicalizeIdListWhere(
            $harness['deleteQueries'][0]->getRaw()['whereClause'],
            [
                'r-inactive',
                'r-portal',
                'r-missing-user',
                'r-not-avail-1',
                'r-not-avail-2',
                'r-denied',
                'r-not-impl',
            ],
        );

        // Authorized reminders marked submitted.
        $this->assertCount(1, $harness['updateQueries']);
        $this->canonicalizeIdListWhere(
            $harness['updateQueries'][0]->getRaw()['whereClause'],
            ['r-mask-name', 'r-mask-date', 'r-task-ok', 'r-task-mask-date'],
        );

        $wsByUser = [];
        foreach ($harness['wsSubmissions'] as $sub) {
            $wsByUser[$sub['userId']] = $sub['data']['list'];
        }

        // checkField(name) => false masks name to null while preserving dateStart/dateStartDate.
        $this->assertEquals(
            (object) [
                'id' => 'm-ok',
                'entityType' => Meeting::ENTITY_TYPE,
                'name' => null,
                'dateField' => 'dateStart',
                'attributes' => (object) [
                    'dateStart' => '2026-12-11 10:00:00',
                    'dateStartDate' => '2026-12-11',
                ],
            ],
            $wsByUser['u-mask-name'][0]['data'],
        );

        // checkField(dateStart) => false masks both dateStart & dateStartDate to null while preserving name.
        $this->assertEquals(
            (object) [
                'id' => 'm-ok',
                'entityType' => Meeting::ENTITY_TYPE,
                'name' => 'Secret Meeting',
                'dateField' => 'dateStart',
                'attributes' => (object) [
                    'dateStart' => null,
                    'dateStartDate' => null,
                ],
            ],
            $wsByUser['u-mask-date'][0]['data'],
        );

        // Task without reminders.dateField metadata defaults to dateEnd and checks ACL on dateEnd.
        $this->assertEquals(
            (object) [
                'id' => 't-default',
                'entityType' => Task::ENTITY_TYPE,
                'name' => 'Default Task',
                'dateField' => 'dateEnd',
                'attributes' => (object) [
                    'dateEnd' => '2026-12-11 18:00:00',
                    'dateEndDate' => '2026-12-11',
                ],
            ],
            $wsByUser['u-active'][0]['data'],
        );

        // Task with checkField('Task', 'dateEnd') => false masks dateEnd & dateEndDate to null.
        $this->assertEquals(
            (object) [
                'id' => 't-default',
                'entityType' => Task::ENTITY_TYPE,
                'name' => 'Default Task',
                'dateField' => 'dateEnd',
                'attributes' => (object) [
                    'dateEnd' => null,
                    'dateEndDate' => null,
                ],
            ],
            $wsByUser['u-mask-date'][1]['data'],
        );

        $this->assertContains(['u-active', Task::ENTITY_TYPE, 'dateEnd'], $checkFieldCalls);
        $this->assertContains(['u-mask-date', Task::ENTITY_TYPE, 'dateEnd'], $checkFieldCalls);
    }

    /**
     * Asserts that $where has only Attribute::ID matching $expectedIds (as a set) and returns $where normalized.
     *
     * @param array<string, mixed> $where
     * @param list<string> $expectedIds
     * @return array<string, mixed>
     */
    private function canonicalizeIdListWhere(array $where, array $expectedIds): array
    {
        $this->assertSame([Attribute::ID], array_keys($where));

        $actual = $where[Attribute::ID] ?? [];
        $this->assertIsArray($actual);

        $sortedActual = $actual;
        $sortedExpected = $expectedIds;
        sort($sortedActual);
        sort($sortedExpected);

        $this->assertSame($sortedExpected, $sortedActual);

        return [Attribute::ID => $actual];
    }

    /**
     * @param list<Reminder> $reminders
     * @param array<string, list<Entity>> $entitiesByType
     * @param array<string, list<array<string, mixed>>> $statusRowsByMiddleType
     * @param list<string> $nonRdbTypes
     * @param (\Closure(string): void)|null $onDefsGetEntity
     * @param list<User>|null $users
     * @param (\Closure(User): AclManager)|null $userAclManagerResolver
     * @return array{
     *     job: SubmitPopupReminders,
     *     userBatchLoadCalls: list<array{ids: list<string>, sth: bool}>,
     *     userGetByIdCalls: list<string>,
     *     batchLoadCalls: list<array{entityType: string, ids: list<string>, sth: bool}>,
     *     repoGetByIdCalls: list<array{string, string}>,
     *     getEntityByIdCalls: list<array{string, string}>,
     *     selectQueries: list<Select>,
     *     deleteQueries: list<Delete>,
     *     updateQueries: list<Update>,
     *     saveEntityCalls: list<Entity>,
     *     deleteFromDbCalls: list<string>,
     *     wsSubmissions: list<array{category: string, userId: string, data: array<string, mixed>}>,
     *     loggedErrors: list<string>,
     * }
     */
    private function createHarness(
        array $reminders,
        array $entitiesByType,
        array $statusRowsByMiddleType,
        array $nonRdbTypes = [],
        bool $failOnLinkMultipleLoad = false,
        ?string $wsThrowForUserId = null,
        ?\Closure $onDefsGetEntity = null,
        ?array $users = null,
        bool $caseInsensitiveLookup = false,
        ?\Closure $userAclManagerResolver = null,
    ): array {
        $userBatchLoadCalls = [];
        $userGetByIdCalls = [];
        $batchLoadCalls = [];
        $repoGetByIdCalls = [];
        $getEntityByIdCalls = [];
        $selectQueries = [];
        $deleteQueries = [];
        $updateQueries = [];
        $saveEntityCalls = [];
        $deleteFromDbCalls = [];
        $wsSubmissions = [];
        $loggedErrors = [];

        $lookupKey = static fn (string $id): string => $caseInsensitiveLookup
            ? "\0" . mb_strtolower(rtrim($id, ' '), 'UTF-8')
            : "\0" . $id;

        $config = $this->createMock(Config::class);
        $config->method('get')
            ->willReturnCallback(fn (string $key, mixed $default = null) => $default);

        $wsConfig = $this->createMock(ConfigDataProvider::class);
        $wsConfig->method('isEnabled')->willReturn(true);

        $wsSubmission = $this->createMock(WebSocketSubmission::class);
        $wsSubmission->method('submit')->willReturnCallback(
            function (string $category, ?string $userId, array $data) use (&$wsSubmissions, $wsThrowForUserId): void {
                if ($wsThrowForUserId !== null && $userId === $wsThrowForUserId) {
                    throw new RuntimeException('WS down', 503);
                }

                $wsSubmissions[] = [
                    'category' => $category,
                    'userId' => (string) $userId,
                    'data' => $data,
                ];
            }
        );

        $log = $this->createMock(Log::class);
        $log->method('error')->willReturnCallback(function (string $message) use (&$loggedErrors): void {
            $loggedErrors[] = $message;
        });

        $reminderBuilder = $this->createMock(RDBSelectBuilder::class);
        $reminderBuilder->method('select')->willReturnSelf();
        $reminderBuilder->method('where')->willReturnSelf();
        $reminderBuilder->method('find')->willReturn(new EntityCollection($reminders, Reminder::ENTITY_TYPE));

        $reminderRepo = $this->createMock(RDBRepository::class);
        $reminderRepo->method('select')->willReturn($reminderBuilder);
        $reminderRepo->method('where')->willReturn($reminderBuilder);
        $reminderRepo->method('deleteFromDb')->willReturnCallback(
            function (string $id) use (&$deleteFromDbCalls): void {
                $deleteFromDbCalls[] = $id;
            }
        );

        $userIndex = [];
        if ($users !== null) {
            foreach ($users as $user) {
                $userIndex[$lookupKey($user->getId())] = $user;
            }
        } else {
            foreach ($reminders as $reminder) {
                $uid = $reminder->getUserId();

                if ($uid === null || $uid === '') {
                    continue;
                }

                $uKey = $lookupKey($uid);

                if (!isset($userIndex[$uKey])) {
                    $userIndex[$uKey] = $this->createUser($uid);
                }
            }
        }

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->willReturnCallback(
            function (string $id) use ($userIndex, &$userGetByIdCalls, $lookupKey): ?User {
                $userGetByIdCalls[] = $id;

                return $userIndex[$lookupKey($id)] ?? null;
            }
        );
        $userRepo->method('where')->willReturnCallback(
            function (array $where) use ($userIndex, &$userBatchLoadCalls, $lookupKey): RDBSelectBuilder {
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
                    function () use ($idList, $userIndex, &$userBatchLoadCalls, &$useSth, $lookupKey): EntityCollection {
                        $userBatchLoadCalls[] = [
                            'ids' => $idList,
                            'sth' => $useSth,
                        ];

                        $found = [];
                        $seenStored = [];
                        foreach ($idList as $id) {
                            $key = $lookupKey($id);
                            if (isset($userIndex[$key])) {
                                $storedKey = "\0" . $userIndex[$key]->getId();
                                if (!isset($seenStored[$storedKey])) {
                                    $seenStored[$storedKey] = true;
                                    $found[] = $userIndex[$key];
                                }
                            }
                        }

                        return new EntityCollection($found, User::ENTITY_TYPE);
                    }
                );

                return $builder;
            }
        );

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
            function (Query $query) use (&$selectQueries, &$deleteQueries, &$updateQueries, $statusRowsByMiddleType, $lookupKey): PDOStatement {
                if ($query instanceof Select) {
                    $selectQueries[] = $query;
                    $middleType = (string) ($query->getFrom() ?? '');
                    $where = $query->getRaw()['whereClause'] ?? [];
                    $allRows = $statusRowsByMiddleType[$middleType] ?? [];

                    // Filter mock rows to (entityId, userId) sets actually requested in this chunk.
                    $entityFilter = null;
                    $userFilter = null;

                    foreach ($where as $k => $v) {
                        if ($k === Attribute::DELETED) {
                            continue;
                        }

                        if ($k === 'userId' || str_ends_with((string) $k, 'UserId')) {
                            $userFilter = [];
                            foreach ((array) $v as $item) {
                                $userFilter[$lookupKey((string) $item)] = true;
                            }

                            continue;
                        }

                        $entityFilter = [];
                        foreach ((array) $v as $item) {
                            $entityFilter[$lookupKey((string) $item)] = true;
                        }
                    }

                    $filtered = [];
                    foreach ($allRows as $row) {
                        $eOk = $entityFilter === null || isset($entityFilter[$lookupKey((string) ($row['entityId'] ?? ''))]);
                        $uOk = $userFilter === null || isset($userFilter[$lookupKey((string) ($row['userId'] ?? ''))]);

                        if ($eOk && $uOk) {
                            $filtered[] = $row;
                        }
                    }

                    return $this->createStatement($filtered);
                }

                if ($query instanceof Delete) {
                    $deleteQueries[] = $query;

                    return $this->createStatement([]);
                }

                if ($query instanceof Update) {
                    $updateQueries[] = $query;

                    return $this->createStatement([]);
                }

                throw new LogicException('Unexpected query type: ' . $query::class);
            }
        );

        $defs = $this->ormDefs;

        if ($onDefsGetEntity !== null) {
            $metadata = $this->ormMetadata;
            $defsData = new class ($metadata, $onDefsGetEntity) extends DefsData {
                /** @param \Closure(string): void $onGetEntity */
                public function __construct(OrmMetadata $metadata, private \Closure $onGetEntity)
                {
                    parent::__construct($metadata);
                }

                public function getEntity(string $name): EntityDefs
                {
                    ($this->onGetEntity)($name);

                    return parent::getEntity($name);
                }
            };
            $defs = new Defs($defsData);
        }

        /** @var EntityManager&MockObject $entityManager */
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(
                static fn (string $className): RDBRepository => match ($className) {
                    Reminder::class => $reminderRepo,
                    User::class => $userRepo,
                    default => throw new LogicException("Unexpected RDB repository class: $className"),
                }
            );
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
        $entityManager->method('saveEntity')
            ->willReturnCallback(function (Entity $entity) use (&$saveEntityCalls): void {
                $saveEntityCalls[] = $entity;
            });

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

        $job = new SubmitPopupReminders($entityManager, $config, $wsSubmission, $log, $wsConfig, $userAclManagerProvider);

        return [
            'job' => $job,
            'userBatchLoadCalls' => &$userBatchLoadCalls,
            'userGetByIdCalls' => &$userGetByIdCalls,
            'batchLoadCalls' => &$batchLoadCalls,
            'repoGetByIdCalls' => &$repoGetByIdCalls,
            'getEntityByIdCalls' => &$getEntityByIdCalls,
            'selectQueries' => &$selectQueries,
            'deleteQueries' => &$deleteQueries,
            'updateQueries' => &$updateQueries,
            'saveEntityCalls' => &$saveEntityCalls,
            'deleteFromDbCalls' => &$deleteFromDbCalls,
            'wsSubmissions' => &$wsSubmissions,
            'loggedErrors' => &$loggedErrors,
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

    private function createReminder(string $id, string $userId, string $entityType, string $entityId): Reminder
    {
        $reminder = new Reminder(Reminder::ENTITY_TYPE, $this->rawDefsMap[Reminder::ENTITY_TYPE]);
        $reminder->set([
            'id' => $id,
            'userId' => $userId,
            'entityType' => $entityType,
            'entityId' => $entityId,
            'isSubmitted' => false,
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

            public function setEntityManager(OrmEntityManager $entityManager): void {}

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
                    'reminders' => [
                        'type' => 'jsonArray',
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
                    'reminders' => [
                        'type' => 'jsonArray',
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
