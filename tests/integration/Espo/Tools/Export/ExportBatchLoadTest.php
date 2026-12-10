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

namespace tests\integration\Espo\Tools\Export;

use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\ActionHistory\Action;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Entities\ActionHistoryRecord;
use Espo\Entities\Attachment;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportEntity as ImportEntityRecord;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Task;
use Espo\Modules\Crm\Tools\Activities\Service as ActivitiesService;
use Espo\ORM\EntityCollection;
use Espo\Tools\ActionHistory\Service as ActionHistoryService;
use Espo\Tools\Export\Factory as ExportFactory;
use Espo\Tools\Export\Params as ExportParams;
use Espo\Tools\Kanban\Kanban;
use PDO;
use tests\integration\Core\BaseTestCase;

class ExportBatchLoadTest extends BaseTestCase
{
    public function testExportStreamingMultiChunkBatchLoadsLinkParentAndLinkMultiple(): void
    {
        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Export Parent Corp']);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Grace',
            'lastName' => 'Hopper',
        ]);
        $teamAlpha = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Export Team Alpha']);
        $teamBeta = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Export Team Beta']);

        // Create 205 tasks (> Export\Collection::BATCH_SIZE = 200) to span 2 chunks (200 + 5).
        $bulkTasks = new EntityCollection([], Task::ENTITY_TYPE);

        for ($i = 1; $i <= 205; $i++) {
            $name = sprintf('BatchExp-%03d', $i);
            $task = $em->getNewEntity(Task::ENTITY_TYPE);
            $task->set([
                'id' => sprintf('batchexp%03d', $i),
                'name' => $name,
                'status' => Task::STATUS_NOT_STARTED,
                'parentType' => null,
                'parentId' => null,
            ]);

            if ($i === 1 || $i === 201) {
                $task->set('parentType', Account::ENTITY_TYPE);
                $task->set('parentId', $account->getId());
            } elseif ($i === 2 || $i === 205) {
                $task->set('parentType', Contact::ENTITY_TYPE);
                $task->set('parentId', $contact->getId());
            }

            $bulkTasks->append($task);
        }

        $em->getMapper()->massInsert($bulkTasks);

        // Relate teams on featured rows in BOTH chunk 1 (#1, #2) and chunk 2 (#201, #205).
        $taskRepo = $em->getRDBRepository(Task::ENTITY_TYPE);
        $t001 = $em->getEntityById(Task::ENTITY_TYPE, 'batchexp001');
        $t002 = $em->getEntityById(Task::ENTITY_TYPE, 'batchexp002');
        $t201 = $em->getEntityById(Task::ENTITY_TYPE, 'batchexp201');
        $t205 = $em->getEntityById(Task::ENTITY_TYPE, 'batchexp205');

        $this->assertNotNull($t001);
        $this->assertNotNull($t002);
        $this->assertNotNull($t201);
        $this->assertNotNull($t205);

        $taskRepo->getRelation($t001, 'teams')->relate($teamBeta);
        $taskRepo->getRelation($t001, 'teams')->relate($teamAlpha);
        $taskRepo->getRelation($t002, 'teams')->relate($teamAlpha);
        $taskRepo->getRelation($t201, 'teams')->relate($teamBeta);
        $taskRepo->getRelation($t205, 'teams')->relate($teamAlpha);
        $taskRepo->getRelation($t205, 'teams')->relate($teamBeta);

        $searchParams = SearchParams::fromRaw([
            'where' => [
                [
                    'type' => 'startsWith',
                    'attribute' => 'name',
                    'value' => 'BatchExp-',
                ],
            ],
            'orderBy' => 'name',
            'order' => 'ASC',
        ]);

        $params = ExportParams::create(Task::ENTITY_TYPE)
            ->withFieldList(['name', 'parent', 'teams'])
            ->withSearchParams($searchParams)
            ->withFormat('csv');

        $factory = $this->getInjectableFactory()->create(ExportFactory::class);

        $selectBefore = $this->getSessionSelectCount();

        $attachmentId = $factory->create()
            ->setParams($params)
            ->run()
            ->getAttachmentId();

        $selectDelta = $this->getSessionSelectDelta($selectBefore);

        // 205 tasks across 2 chunks (200 + 5): O(chunks) SELECTs (~7-10), never O(N) >= 205.
        if ($selectDelta !== null) {
            $this->assertGreaterThan(0, $selectDelta);
            $this->assertLessThanOrEqual(
                15,
                $selectDelta,
                "Expected O(chunks) SELECTs for 205-row export, got {$selectDelta}."
            );
        }

        /** @var Attachment $attachment */
        $attachment = $em->getEntityById(Attachment::ENTITY_TYPE, $attachmentId);
        $this->assertNotNull($attachment);

        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');
        $contents = $fileStorageManager->getContents($attachment);

        $lines = explode("\n", trim($contents));
        $this->assertCount(206, $lines, 'Header + 205 exported tasks across 2 chunks.');

        $header = str_getcsv($lines[0], ',', '"', "\0");
        $rowsByName = [];

        for ($i = 1; $i < count($lines); $i++) {
            $cols = str_getcsv($lines[$i], ',', '"', "\0");
            $assoc = array_combine($header, $cols);
            $rowsByName[$assoc['name']] = $assoc;
        }

        // Verify exact order preserved from #001 to #205.
        $this->assertSame('BatchExp-001', array_key_first($rowsByName));
        $this->assertSame('BatchExp-205', array_key_last($rowsByName));

        // Chunk 1 row #1: Account parent + 2 teams ordered by name ASC.
        $this->assertSame('Export Parent Corp', $rowsByName['BatchExp-001']['parentName']);
        $this->assertSame(
            [$teamAlpha->getId(), $teamBeta->getId()],
            json_decode($rowsByName['BatchExp-001']['teamsIds'], true)
        );
        $this->assertSame(
            [
                $teamAlpha->getId() => 'Export Team Alpha',
                $teamBeta->getId() => 'Export Team Beta',
            ],
            json_decode($rowsByName['BatchExp-001']['teamsNames'], true)
        );

        // Chunk 1 row #2: Contact personName parent + 1 team.
        $this->assertSame('Grace Hopper', $rowsByName['BatchExp-002']['parentName']);
        $this->assertSame([$teamAlpha->getId()], json_decode($rowsByName['BatchExp-002']['teamsIds'], true));
        $this->assertSame(
            [$teamAlpha->getId() => 'Export Team Alpha'],
            json_decode($rowsByName['BatchExp-002']['teamsNames'], true)
        );

        // Chunk 1 row #100: No parent, no teams.
        $this->assertSame('', $rowsByName['BatchExp-100']['parentName']);
        $this->assertSame([], json_decode($rowsByName['BatchExp-100']['teamsIds'], true));
        $this->assertSame([], json_decode($rowsByName['BatchExp-100']['teamsNames'], true));

        // Chunk 2 row #201 (first item of second chunk!): Account parent + 1 team.
        $this->assertSame('Export Parent Corp', $rowsByName['BatchExp-201']['parentName']);
        $this->assertSame([$teamBeta->getId()], json_decode($rowsByName['BatchExp-201']['teamsIds'], true));
        $this->assertSame(
            [$teamBeta->getId() => 'Export Team Beta'],
            json_decode($rowsByName['BatchExp-201']['teamsNames'], true)
        );

        // Chunk 2 row #205 (last item of final partial chunk!): Contact parent + 2 teams.
        $this->assertSame('Grace Hopper', $rowsByName['BatchExp-205']['parentName']);
        $this->assertSame(
            [$teamAlpha->getId(), $teamBeta->getId()],
            json_decode($rowsByName['BatchExp-205']['teamsIds'], true)
        );
        $this->assertSame(
            [
                $teamAlpha->getId() => 'Export Team Alpha',
                $teamBeta->getId() => 'Export Team Beta',
            ],
            json_decode($rowsByName['BatchExp-205']['teamsNames'], true)
        );
    }

    public function testKanbanBatchLoadsAcrossStatusColumnsAndRespectsCountDisabled(): void
    {
        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Kanban Co']);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Ada',
            'lastName' => 'Lovelace',
        ]);
        $team = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Kanban Team']);

        $t1 = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'KB-1',
            'status' => Task::STATUS_NOT_STARTED,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'teamsIds' => [$team->getId()],
        ]);
        $t2 = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'KB-2',
            'status' => Task::STATUS_NOT_STARTED,
            'parentType' => Contact::ENTITY_TYPE,
            'parentId' => $contact->getId(),
        ]);
        $t3 = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'KB-3',
            'status' => Task::STATUS_NOT_STARTED,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
        ]);
        $t4 = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'KB-4',
            'status' => Task::STATUS_STARTED,
            'parentType' => Contact::ENTITY_TYPE,
            'parentId' => $contact->getId(),
            'teamsIds' => [$team->getId()],
        ]);
        $t5 = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'KB-5',
            'status' => Task::STATUS_COMPLETED,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
        ]);

        $ids = [$t1->getId(), $t2->getId(), $t3->getId(), $t4->getId(), $t5->getId()];

        $searchParams = SearchParams::fromRaw([
            'select' => ['id', 'name', 'status', 'parentId', 'parentType', 'parentName', 'teamsIds', 'teamsNames'],
            'where' => [
                [
                    'type' => 'in',
                    'attribute' => 'id',
                    'value' => $ids,
                ],
            ],
            'orderBy' => 'name',
            'order' => 'ASC',
        ]);

        // 1. Standard mode (with counts) across all columns.
        $kanban = $this->getInjectableFactory()->create(Kanban::class);
        $selectBeforeStandard = $this->getSessionSelectCount();
        $result = $kanban
            ->setEntityType(Task::ENTITY_TYPE)
            ->setSearchParams($searchParams)
            ->getResult();
        $selectDeltaStandard = $this->getSessionSelectDelta($selectBeforeStandard);

        $this->assertSame(5, $result->getTotal());

        $statusCount = count($result->getGroups());
        $this->assertGreaterThan(0, $statusCount);
        // Per-status find + count + overall count + 3 cross-column batch queries (Account, Contact, Team).
        if ($selectDeltaStandard !== null) {
            $this->assertLessThanOrEqual(
                $statusCount * 2 + 5,
                $selectDeltaStandard,
                "Expected O(columns) SELECTs for standard Kanban, got {$selectDeltaStandard}."
            );
        }

        $groupsByName = [];

        foreach ($result->getGroups() as $group) {
            $groupsByName[$group->name] = $group;
        }

        $notStartedItems = iterator_to_array($groupsByName[Task::STATUS_NOT_STARTED]->collection->getCollection());
        $startedItems = iterator_to_array($groupsByName[Task::STATUS_STARTED]->collection->getCollection());
        $completedItems = iterator_to_array($groupsByName[Task::STATUS_COMPLETED]->collection->getCollection());

        $this->assertCount(3, $notStartedItems);
        $this->assertSame('Kanban Co', $notStartedItems[0]->get('parentName'));
        $this->assertSame([$team->getId()], $notStartedItems[0]->get('teamsIds'));
        $this->assertEquals(
            (object) [$team->getId() => 'Kanban Team'],
            $notStartedItems[0]->get('teamsNames')
        );
        $this->assertSame('Ada Lovelace', $notStartedItems[1]->get('parentName'));
        $this->assertSame([], $notStartedItems[1]->get('teamsIds'));
        $this->assertEquals((object) [], $notStartedItems[1]->get('teamsNames'));
        $this->assertSame('Kanban Co', $notStartedItems[2]->get('parentName'));
        $this->assertEquals((object) [], $notStartedItems[2]->get('teamsNames'));

        $this->assertCount(1, $startedItems);
        $this->assertSame('Ada Lovelace', $startedItems[0]->get('parentName'));
        $this->assertSame([$team->getId()], $startedItems[0]->get('teamsIds'));
        $this->assertEquals(
            (object) [$team->getId() => 'Kanban Team'],
            $startedItems[0]->get('teamsNames')
        );

        $this->assertCount(1, $completedItems);
        $this->assertSame('Kanban Co', $completedItems[0]->get('parentName'));
        $this->assertEquals((object) [], $completedItems[0]->get('teamsNames'));

        // 2. countDisabled mode with maxSize = 2 (trims 3rd Not Started card).
        $kanbanNoCount = $this->getInjectableFactory()->create(Kanban::class);
        $selectBeforeNoCount = $this->getSessionSelectCount();
        $noCountResult = $kanbanNoCount
            ->setEntityType(Task::ENTITY_TYPE)
            ->setCountDisabled(true)
            ->setSearchParams($searchParams->withMaxSize(2))
            ->getResult();
        $selectDeltaNoCount = $this->getSessionSelectDelta($selectBeforeNoCount);

        if ($selectDeltaNoCount !== null && $selectDeltaStandard !== null) {
            $this->assertLessThanOrEqual(
                $statusCount + 4,
                $selectDeltaNoCount,
                "Expected O(columns) SELECTs for countDisabled Kanban, got {$selectDeltaNoCount}."
            );
            $this->assertLessThan($selectDeltaStandard, $selectDeltaNoCount);
        }

        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $noCountResult->getTotal());

        $noCountGroups = [];

        foreach ($noCountResult->getGroups() as $group) {
            $noCountGroups[$group->name] = $group;
        }

        $this->assertSame(
            RecordCollection::TOTAL_HAS_MORE,
            $noCountGroups[Task::STATUS_NOT_STARTED]->collection->getTotal()
        );
        $trimmedNotStarted = iterator_to_array($noCountGroups[Task::STATUS_NOT_STARTED]->collection->getCollection());
        $this->assertCount(2, $trimmedNotStarted);
        $this->assertSame('Kanban Co', $trimmedNotStarted[0]->get('parentName'));
        $this->assertEquals(
            (object) [$team->getId() => 'Kanban Team'],
            $trimmedNotStarted[0]->get('teamsNames')
        );
        $this->assertSame('Ada Lovelace', $trimmedNotStarted[1]->get('parentName'));
        $this->assertEquals((object) [], $trimmedNotStarted[1]->get('teamsNames'));

        $this->assertSame(
            RecordCollection::TOTAL_HAS_NO_MORE,
            $noCountGroups[Task::STATUS_STARTED]->collection->getTotal()
        );
        $noCountStarted = iterator_to_array($noCountGroups[Task::STATUS_STARTED]->collection->getCollection());
        $this->assertCount(1, $noCountStarted);
        $this->assertSame('Ada Lovelace', $noCountStarted[0]->get('parentName'));
        $this->assertEquals(
            (object) [$team->getId() => 'Kanban Team'],
            $noCountStarted[0]->get('teamsNames')
        );
    }

    public function testActionHistoryGetLastViewedBatchLoadsTargetsAndTrimsOverflow(): void
    {
        $em = $this->getEntityManager();
        $user = $this->getContainer()->getByClass(User::class);

        $acc1 = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Viewed Corp']);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Alan',
            'lastName' => 'Turing',
        ]);
        // Distinct 3rd targetType (Task) for the overflow row so LinkParentLoader genuinely
        // skips querying the Task table when page1 trims overflow BEFORE batch loading.
        $overflowTask = $em->createEntity(Task::ENTITY_TYPE, ['name' => 'Overflow Task']);

        $em->createEntity(ActionHistoryRecord::ENTITY_TYPE, [
            'userId' => $user->getId(),
            'action' => Action::READ,
            'targetType' => Account::ENTITY_TYPE,
            'targetId' => $acc1->getId(),
            'createdAt' => '2026-01-03 10:00:00',
        ], [SaveOption::IMPORT => true]);
        $em->createEntity(ActionHistoryRecord::ENTITY_TYPE, [
            'userId' => $user->getId(),
            'action' => Action::READ,
            'targetType' => Contact::ENTITY_TYPE,
            'targetId' => $contact->getId(),
            'createdAt' => '2026-01-02 10:00:00',
        ], [SaveOption::IMPORT => true]);
        $em->createEntity(ActionHistoryRecord::ENTITY_TYPE, [
            'userId' => $user->getId(),
            'action' => Action::READ,
            'targetType' => Task::ENTITY_TYPE,
            'targetId' => $overflowTask->getId(),
            'createdAt' => '2026-01-01 10:00:00',
        ], [SaveOption::IMPORT => true]);

        $service = $this->getInjectableFactory()->create(ActionHistoryService::class);

        // maxSize = 2: triggers overflow trimming (+1 row dropped), TOTAL_HAS_MORE
        $selectBeforePage1 = $this->getSessionSelectCount();
        $page1 = $service->getLastViewed(2, 0);
        $selectDeltaPage1 = $this->getSessionSelectDelta($selectBeforePage1);
        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $page1->getTotal());

        $items1 = iterator_to_array($page1->getCollection());
        $this->assertCount(2, $items1);
        $this->assertSame('Viewed Corp', $items1[0]->get('targetName'));
        $this->assertSame('Alan Turing', $items1[1]->get('targetName'));
        $this->assertNotEmpty($items1[0]->getId());
        $this->assertNotEmpty($items1[1]->getId());
        $this->assertNotSame($items1[0]->getId(), $items1[1]->getId());

        // maxSize = 5: returns all 3 records, TOTAL_HAS_NO_MORE
        $selectBeforeAll = $this->getSessionSelectCount();
        $all = $service->getLastViewed(5, 0);
        $selectDeltaAll = $this->getSessionSelectDelta($selectBeforeAll);
        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $all->getTotal());

        // Overflow row (Task) was trimmed BEFORE listLoadProcessor->processCollection(),
        // so page1 skips the Task batch SELECT that loading all 3 items must execute.
        if ($selectDeltaPage1 !== null && $selectDeltaAll !== null) {
            $this->assertGreaterThan(0, $selectDeltaPage1);
            $this->assertLessThan($selectDeltaAll, $selectDeltaPage1);
        }

        $allItems = iterator_to_array($all->getCollection());
        $this->assertCount(3, $allItems);
        $this->assertSame('Viewed Corp', $allItems[0]->get('targetName'));
        $this->assertSame('Alan Turing', $allItems[1]->get('targetName'));
        $this->assertSame('Overflow Task', $allItems[2]->get('targetName'));
    }

    public function testImportFindLinkedBatchLoadsParentNames(): void
    {
        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Import Parent Co']);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Marie',
            'lastName' => 'Curie',
        ]);

        $task1 = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'ImpTask-1',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
        ]);
        $task2 = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'ImpTask-2',
            'parentType' => Contact::ENTITY_TYPE,
            'parentId' => $contact->getId(),
        ]);

        $import = $em->createEntity(ImportEntity::ENTITY_TYPE, [
            'entityType' => Task::ENTITY_TYPE,
            'status' => ImportEntity::STATUS_COMPLETE,
        ]);

        $em->createEntity(ImportEntityRecord::ENTITY_TYPE, [
            'importId' => $import->getId(),
            'entityType' => Task::ENTITY_TYPE,
            'entityId' => $task1->getId(),
            'isImported' => true,
        ]);
        $em->createEntity(ImportEntityRecord::ENTITY_TYPE, [
            'importId' => $import->getId(),
            'entityType' => Task::ENTITY_TYPE,
            'entityId' => $task2->getId(),
            'isImported' => true,
        ]);

        $importService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->get(ImportEntity::ENTITY_TYPE);

        $result = $importService->findLinked(
            $import->getId(),
            'imported',
            SearchParams::fromRaw([
                'orderBy' => 'name',
                'order' => 'ASC',
            ])
        );

        $this->assertSame(2, $result->getTotal());

        $items = iterator_to_array($result->getCollection());
        $this->assertCount(2, $items);
        $this->assertSame('ImpTask-1', $items[0]->get('name'));
        $this->assertSame('Import Parent Co', $items[0]->get('parentName'));
        $this->assertSame('ImpTask-2', $items[1]->get('name'));
        $this->assertSame('Marie Curie', $items[1]->get('parentName'));
    }

    public function testActivitiesFindActivitiesEntityTypeBatchLoadsParentAndTeams(): void
    {
        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Activity Corp']);
        $team = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Activity Team']);

        $em->createEntity(Meeting::ENTITY_TYPE, [
            'name' => 'ActMeeting-1',
            'status' => Meeting::STATUS_PLANNED,
            'dateStart' => '2026-06-01 10:00:00',
            'dateEnd' => '2026-06-01 11:00:00',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'teamsIds' => [$team->getId()],
        ]);
        $em->createEntity(Meeting::ENTITY_TYPE, [
            'name' => 'ActMeeting-2',
            'status' => Meeting::STATUS_PLANNED,
            'dateStart' => '2026-06-02 10:00:00',
            'dateEnd' => '2026-06-02 11:00:00',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
        ]);

        $activitiesService = $this->getInjectableFactory()->create(ActivitiesService::class);

        $result = $activitiesService->findActivitiesEntityType(
            Account::ENTITY_TYPE,
            $account->getId(),
            Meeting::ENTITY_TYPE,
            false,
            SearchParams::fromRaw([
                'select' => ['id', 'name', 'parentId', 'parentType', 'parentName', 'teamsIds', 'teamsNames'],
                'orderBy' => 'name',
                'order' => 'ASC',
            ])
        );

        $this->assertSame(2, $result->getTotal());

        $items = iterator_to_array($result->getCollection());
        $this->assertCount(2, $items);
        $this->assertSame('ActMeeting-1', $items[0]->get('name'));
        $this->assertSame('Activity Corp', $items[0]->get('parentName'));
        $this->assertSame([$team->getId()], $items[0]->get('teamsIds'));
        $this->assertEquals(
            (object) [$team->getId() => 'Activity Team'],
            $items[0]->get('teamsNames')
        );

        $this->assertSame('ActMeeting-2', $items[1]->get('name'));
        $this->assertSame('Activity Corp', $items[1]->get('parentName'));
        $this->assertSame([], $items[1]->get('teamsIds'));
    }

    public function testKanbanWithUserIdOrderingAndO1QueryCount(): void
    {
        $em = $this->getEntityManager();
        $user = $this->getContainer()->getByClass(User::class);

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Kanban Order Co']);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Katherine',
            'lastName' => 'Johnson',
        ]);
        $team = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Kanban Order Team']);

        $taskIds = [];
        $tasksByName = [];

        // 20 tasks across 3 status columns, every task having both parent and team.
        // Without cross-column batching, N+1 would execute >= 40 extra SELECTs.
        for ($i = 1; $i <= 20; $i++) {
            $status = match (true) {
                $i <= 10 => Task::STATUS_NOT_STARTED,
                $i <= 16 => Task::STATUS_STARTED,
                default => Task::STATUS_COMPLETED,
            };

            $isAccountParent = ($i % 2) === 1;
            $name = sprintf('KBOrd-%02d', $i);

            $task = $em->createEntity(Task::ENTITY_TYPE, [
                'name' => $name,
                'status' => $status,
                'parentType' => $isAccountParent ? Account::ENTITY_TYPE : Contact::ENTITY_TYPE,
                'parentId' => $isAccountParent ? $account->getId() : $contact->getId(),
                'teamsIds' => [$team->getId()],
            ]);

            $taskIds[] = $task->getId();
            $tasksByName[$name] = $task;
        }

        // Custom per-user KanbanOrder: pin KBOrd-10 (order=0) and KBOrd-05 (order=1) at top of Not Started.
        $em->createEntity('KanbanOrder', [
            'entityType' => Task::ENTITY_TYPE,
            'entityId' => $tasksByName['KBOrd-10']->getId(),
            'group' => Task::STATUS_NOT_STARTED,
            'userId' => $user->getId(),
            'order' => 0,
        ]);
        $em->createEntity('KanbanOrder', [
            'entityType' => Task::ENTITY_TYPE,
            'entityId' => $tasksByName['KBOrd-05']->getId(),
            'group' => Task::STATUS_NOT_STARTED,
            'userId' => $user->getId(),
            'order' => 1,
        ]);

        $searchParams = SearchParams::fromRaw([
            'select' => ['id', 'name', 'status', 'parentId', 'parentType', 'parentName', 'teamsIds', 'teamsNames'],
            'where' => [
                [
                    'type' => 'in',
                    'attribute' => 'id',
                    'value' => $taskIds,
                ],
            ],
            'orderBy' => 'name',
            'order' => 'ASC',
        ]);

        $kanban = $this->getInjectableFactory()->create(Kanban::class);
        $selectBefore = $this->getSessionSelectCount();
        $result = $kanban
            ->setEntityType(Task::ENTITY_TYPE)
            ->setUserId($user->getId())
            ->setSearchParams($searchParams)
            ->getResult();
        $selectDelta = $this->getSessionSelectDelta($selectBefore);

        $this->assertSame(20, $result->getTotal());

        $statusCount = count($result->getGroups());
        // 20 tasks * 2 relations = 40+ extra queries if N+1; batched runs only 3 extra queries total.
        if ($selectDelta !== null) {
            $this->assertLessThanOrEqual(
                $statusCount * 2 + 5,
                $selectDelta,
                "Expected O(columns) SELECTs for 20-card Kanban with setUserId(), got {$selectDelta}."
            );
        }

        $groupsByName = [];

        foreach ($result->getGroups() as $group) {
            $groupsByName[$group->name] = $group;
        }

        $notStarted = iterator_to_array($groupsByName[Task::STATUS_NOT_STARTED]->collection->getCollection());
        $this->assertCount(10, $notStarted);

        // Verify per-user KanbanOrder took precedence over name ASC, and batch fields hydrated accurately.
        $this->assertSame('KBOrd-10', $notStarted[0]->get('name'));
        $this->assertSame('Katherine Johnson', $notStarted[0]->get('parentName'));
        $this->assertSame([$team->getId()], $notStarted[0]->get('teamsIds'));
        $this->assertEquals(
            (object) [$team->getId() => 'Kanban Order Team'],
            $notStarted[0]->get('teamsNames')
        );

        $this->assertSame('KBOrd-05', $notStarted[1]->get('name'));
        $this->assertSame('Kanban Order Co', $notStarted[1]->get('parentName'));
        $this->assertEquals(
            (object) [$team->getId() => 'Kanban Order Team'],
            $notStarted[1]->get('teamsNames')
        );

        $this->assertSame('KBOrd-01', $notStarted[2]->get('name'));
        $this->assertSame('Kanban Order Co', $notStarted[2]->get('parentName'));

        // Also check Started and Completed columns received batch-loaded fields.
        $started = iterator_to_array($groupsByName[Task::STATUS_STARTED]->collection->getCollection());
        $this->assertCount(6, $started);
        $this->assertSame('Kanban Order Co', $started[0]->get('parentName'));
        $this->assertEquals(
            (object) [$team->getId() => 'Kanban Order Team'],
            $started[0]->get('teamsNames')
        );

        $completed = iterator_to_array($groupsByName[Task::STATUS_COMPLETED]->collection->getCollection());
        $this->assertCount(4, $completed);
        $this->assertSame('Kanban Order Co', $completed[0]->get('parentName'));
        $this->assertEquals(
            (object) [$team->getId() => 'Kanban Order Team'],
            $completed[0]->get('teamsNames')
        );

        // Verify setUserId() + countDisabled mode with maxSize = 3 trims overflow cleanly in O(columns) SELECTs.
        $kanbanNoCount = $this->getInjectableFactory()->create(Kanban::class);
        $selectBeforeNoCount = $this->getSessionSelectCount();
        $noCountResult = $kanbanNoCount
            ->setEntityType(Task::ENTITY_TYPE)
            ->setUserId($user->getId())
            ->setCountDisabled(true)
            ->setSearchParams($searchParams->withMaxSize(3))
            ->getResult();
        $selectDeltaNoCount = $this->getSessionSelectDelta($selectBeforeNoCount);

        $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $noCountResult->getTotal());
        if ($selectDeltaNoCount !== null) {
            $this->assertLessThanOrEqual(
                $statusCount + 4,
                $selectDeltaNoCount,
                "Expected O(columns) SELECTs for countDisabled Kanban with setUserId(), got {$selectDeltaNoCount}."
            );
        }

        $noCountGroups = [];

        foreach ($noCountResult->getGroups() as $group) {
            $noCountGroups[$group->name] = $group;
        }

        $trimmedNotStarted = iterator_to_array($noCountGroups[Task::STATUS_NOT_STARTED]->collection->getCollection());
        $this->assertCount(3, $trimmedNotStarted);
        $this->assertSame('KBOrd-10', $trimmedNotStarted[0]->get('name'));
        $this->assertSame('KBOrd-05', $trimmedNotStarted[1]->get('name'));
        $this->assertSame('KBOrd-01', $trimmedNotStarted[2]->get('name'));
    }

    public function testEmptyExportAndEmptyKanbanBoardSkipBatchLoadQueries(): void
    {
        $em = $this->getEntityManager();
        $user = $this->getContainer()->getByClass(User::class);

        // 1. Empty Export: 0 matching records -> CSV header only, no batch loader SELECTs.
        $emptyExportSearch = SearchParams::fromRaw([
            'where' => [
                [
                    'type' => 'equals',
                    'attribute' => 'id',
                    'value' => '__non_existent_export_task__',
                ],
            ],
        ]);

        $exportParams = ExportParams::create(Task::ENTITY_TYPE)
            ->withFieldList(['name', 'parent', 'teams'])
            ->withSearchParams($emptyExportSearch)
            ->withFormat('csv');

        $factory = $this->getInjectableFactory()->create(ExportFactory::class);

        $selectBeforeExport = $this->getSessionSelectCount();
        $attachmentId = $factory->create()
            ->setParams($exportParams)
            ->run()
            ->getAttachmentId();
        $selectDeltaExport = $this->getSessionSelectDelta($selectBeforeExport);

        if ($selectDeltaExport !== null) {
            $this->assertGreaterThan(0, $selectDeltaExport);
            $this->assertLessThanOrEqual(
                5,
                $selectDeltaExport,
                "Empty export should not issue batch loader SELECTs, got {$selectDeltaExport}."
            );
        }

        /** @var Attachment $attachment */
        $attachment = $em->getEntityById(Attachment::ENTITY_TYPE, $attachmentId);
        $this->assertNotNull($attachment);

        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');
        $contents = trim($fileStorageManager->getContents($attachment));
        $lines = explode("\n", $contents);

        $this->assertCount(1, $lines, 'Empty export must contain CSV header row only.');
        $header = str_getcsv($lines[0], ',', '"', "\0");
        $this->assertContains('name', $header);
        $this->assertContains('parentName', $header);
        $this->assertContains('teamsIds', $header);
        $this->assertContains('teamsNames', $header);

        // 2. All-empty Kanban board (standard mode + countDisabled with setUserId).
        $emptyKanbanSearch = SearchParams::fromRaw([
            'select' => ['id', 'name', 'status', 'parentId', 'parentType', 'parentName', 'teamsIds', 'teamsNames'],
            'where' => [
                [
                    'type' => 'equals',
                    'attribute' => 'id',
                    'value' => '__non_existent_kanban_task__',
                ],
            ],
        ]);

        $kanbanStandard = $this->getInjectableFactory()->create(Kanban::class);
        $selectBeforeKanban = $this->getSessionSelectCount();
        $emptyResult = $kanbanStandard
            ->setEntityType(Task::ENTITY_TYPE)
            ->setSearchParams($emptyKanbanSearch)
            ->getResult();
        $selectDeltaKanban = $this->getSessionSelectDelta($selectBeforeKanban);

        $this->assertSame(0, $emptyResult->getTotal());
        $statusCount = count($emptyResult->getGroups());
        $this->assertGreaterThan(0, $statusCount);

        foreach ($emptyResult->getGroups() as $group) {
            $this->assertSame(0, $group->collection->getTotal());
            $this->assertCount(0, iterator_to_array($group->collection->getCollection()));
        }

        // Only per-status find + count + overall count; 0 batch loader queries since $allEntities === [].
        if ($selectDeltaKanban !== null) {
            $this->assertSame($statusCount * 2 + 1, $selectDeltaKanban);
        }

        $kanbanNoCount = $this->getInjectableFactory()->create(Kanban::class);
        $selectBeforeKanbanNoCount = $this->getSessionSelectCount();
        $emptyNoCountResult = $kanbanNoCount
            ->setEntityType(Task::ENTITY_TYPE)
            ->setUserId($user->getId())
            ->setCountDisabled(true)
            ->setSearchParams($emptyKanbanSearch->withMaxSize(10))
            ->getResult();
        $selectDeltaKanbanNoCount = $this->getSessionSelectDelta($selectBeforeKanbanNoCount);

        $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $emptyNoCountResult->getTotal());

        foreach ($emptyNoCountResult->getGroups() as $group) {
            $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $group->collection->getTotal());
            $this->assertCount(0, iterator_to_array($group->collection->getCollection()));
        }

        // Only 1 find per status column; 0 count queries and 0 batch loader queries.
        if ($selectDeltaKanbanNoCount !== null) {
            $this->assertSame($statusCount, $selectDeltaKanbanNoCount);
        }
    }

    public function testImportFindLinkedAndActivitiesExecuteO1SelectQueries(): void
    {
        $em = $this->getEntityManager();

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'O1 Corp']);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Tim',
            'lastName' => 'Berners-Lee',
        ]);
        $team = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'O1 Team']);

        // 1. Import::findLinked() with 15 imported tasks across Account + Contact parents.
        $import = $em->createEntity(ImportEntity::ENTITY_TYPE, [
            'entityType' => Task::ENTITY_TYPE,
            'status' => ImportEntity::STATUS_COMPLETE,
        ]);

        for ($i = 1; $i <= 15; $i++) {
            $isAccount = ($i % 2) === 1;
            $task = $em->createEntity(Task::ENTITY_TYPE, [
                'name' => sprintf('ImpO1-%02d', $i),
                'parentType' => $isAccount ? Account::ENTITY_TYPE : Contact::ENTITY_TYPE,
                'parentId' => $isAccount ? $account->getId() : $contact->getId(),
            ]);

            $em->createEntity(ImportEntityRecord::ENTITY_TYPE, [
                'importId' => $import->getId(),
                'entityType' => Task::ENTITY_TYPE,
                'entityId' => $task->getId(),
                'isImported' => true,
            ]);
        }

        $importService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->get(ImportEntity::ENTITY_TYPE);

        $selectBeforeImport = $this->getSessionSelectCount();
        $importResult = $importService->findLinked(
            $import->getId(),
            'imported',
            SearchParams::fromRaw([
                'orderBy' => 'name',
                'order' => 'ASC',
            ])
        );
        $selectDeltaImport = $this->getSessionSelectDelta($selectBeforeImport);

        $this->assertSame(15, $importResult->getTotal());
        $importItems = iterator_to_array($importResult->getCollection());
        $this->assertCount(15, $importItems);
        $this->assertSame('O1 Corp', $importItems[0]->get('parentName'));
        $this->assertSame('Tim Berners-Lee', $importItems[1]->get('parentName'));

        // Unbatched N+1 would run >= 18 SELECTs; batched runs ~5 SELECTs.
        if ($selectDeltaImport !== null) {
            $this->assertGreaterThan(0, $selectDeltaImport);
            $this->assertLessThanOrEqual(
                10,
                $selectDeltaImport,
                "Expected O(1) SELECTs for 15-row Import::findLinked(), got {$selectDeltaImport}."
            );
        }

        // 2. Activities::findActivitiesEntityType() with 15 meetings having parent + teams.
        for ($i = 1; $i <= 15; $i++) {
            $em->createEntity(Meeting::ENTITY_TYPE, [
                'name' => sprintf('ActO1-%02d', $i),
                'status' => Meeting::STATUS_PLANNED,
                'dateStart' => sprintf('2026-07-%02d 10:00:00', $i),
                'dateEnd' => sprintf('2026-07-%02d 11:00:00', $i),
                'parentType' => Account::ENTITY_TYPE,
                'parentId' => $account->getId(),
                'teamsIds' => [$team->getId()],
            ]);
        }

        $activitiesService = $this->getInjectableFactory()->create(ActivitiesService::class);

        $selectBeforeActivities = $this->getSessionSelectCount();
        $activitiesResult = $activitiesService->findActivitiesEntityType(
            Account::ENTITY_TYPE,
            $account->getId(),
            Meeting::ENTITY_TYPE,
            false,
            SearchParams::fromRaw([
                'select' => ['id', 'name', 'parentId', 'parentType', 'parentName', 'teamsIds', 'teamsNames'],
                'orderBy' => 'name',
                'order' => 'ASC',
            ])
        );
        $selectDeltaActivities = $this->getSessionSelectDelta($selectBeforeActivities);

        $this->assertSame(15, $activitiesResult->getTotal());
        $activityItems = iterator_to_array($activitiesResult->getCollection());
        $this->assertCount(15, $activityItems);
        $this->assertSame('O1 Corp', $activityItems[0]->get('parentName'));
        $this->assertSame([$team->getId()], $activityItems[0]->get('teamsIds'));
        $this->assertEquals(
            (object) [$team->getId() => 'O1 Team'],
            $activityItems[0]->get('teamsNames')
        );

        // Unbatched N+1 would run >= 33 SELECTs (15 parent + 15 teams + base); batched runs ~5 SELECTs.
        if ($selectDeltaActivities !== null) {
            $this->assertGreaterThan(0, $selectDeltaActivities);
            $this->assertLessThanOrEqual(
                9,
                $selectDeltaActivities,
                "Expected O(1) SELECTs for 15-row Activities::findActivitiesEntityType(), got {$selectDeltaActivities}."
            );
        }
    }

    private function getSessionSelectCount(): ?int
    {
        $pdo = $this->getEntityManager()->getPDO();

        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return null;
        }

        $sth = $pdo->query("SHOW SESSION STATUS LIKE 'Com_select'");
        $this->assertNotFalse($sth);

        return (int) $sth->fetchColumn(1);
    }

    private function getSessionSelectDelta(?int $before): ?int
    {
        if ($before === null) {
            return null;
        }

        $after = $this->getSessionSelectCount();

        return $after !== null ? $after - $before : null;
    }
}
