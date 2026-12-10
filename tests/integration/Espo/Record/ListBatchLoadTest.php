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

namespace tests\integration\Espo\Record;

use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Entities\Attachment;
use Espo\Entities\Team;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Task;
use Espo\ORM\EntityManager;
use tests\integration\Core\BaseTestCase;

class ListBatchLoadTest extends BaseTestCase
{
    public function testAccountListBatchLoadsTeams(): void
    {
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $teamBeta = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Batch Team Beta']);
        $teamAlpha = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Batch Team Alpha']);
        $teamDeleted = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Batch Team Deleted']);

        $acc1 = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Batch Acc 1',
            'teamsIds' => [$teamBeta->getId(), $teamAlpha->getId(), $teamDeleted->getId()],
        ]);
        $acc2 = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Batch Acc 2',
            'teamsIds' => [$teamBeta->getId()],
        ]);
        $acc3 = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Batch Acc 3',
        ]);

        $em->removeEntity($teamDeleted);

        $service = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->get(Account::ENTITY_TYPE);

        $searchParams = SearchParams::fromRaw([
            'select' => ['id', 'name', 'teamsIds', 'teamsNames'],
            'where' => [
                [
                    'type' => 'in',
                    'attribute' => 'id',
                    'value' => [$acc1->getId(), $acc2->getId(), $acc3->getId()],
                ],
            ],
            'orderBy' => 'name',
            'order' => 'ASC',
        ]);

        $result = $service->find($searchParams);
        $list = iterator_to_array($result->getCollection());

        $this->assertCount(3, $list);

        /** @var CoreEntity $r1 */
        $r1 = $list[0];
        /** @var CoreEntity $r2 */
        $r2 = $list[1];
        /** @var CoreEntity $r3 */
        $r3 = $list[2];

        // Ordered by Team collection orderBy ('name' ASC); deleted team excluded
        $this->assertSame([$teamAlpha->getId(), $teamBeta->getId()], $r1->get('teamsIds'));
        $this->assertEquals(
            (object) [
                $teamAlpha->getId() => 'Batch Team Alpha',
                $teamBeta->getId() => 'Batch Team Beta',
            ],
            $r1->get('teamsNames')
        );
        $this->assertFalse($r1->isAttributeWritten('teamsIds'));
        $this->assertFalse($r1->isAttributeWritten('teamsNames'));
        $this->assertTrue($r1->isPartiallyLoaded());

        $this->assertSame([$teamBeta->getId()], $r2->get('teamsIds'));
        $this->assertEquals(
            (object) [$teamBeta->getId() => 'Batch Team Beta'],
            $r2->get('teamsNames')
        );

        // Zero-link account still gets empty array / empty object
        $this->assertSame([], $r3->get('teamsIds'));
        $this->assertEquals((object) [], $r3->get('teamsNames'));
        $this->assertFalse($r3->isAttributeWritten('teamsIds'));
    }

    public function testTaskListBatchLoadsMixedParentTeamsAndAttachments(): void
    {
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Parent Account']);
        $deletedAccount = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Gone Account']);
        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Ada',
            'lastName' => 'Lovelace',
        ]);

        $team1 = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Ops Team']);
        $team2 = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Dev Team']);

        $task1 = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'Batch Task 1',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'teamsIds' => [$team1->getId(), $team2->getId()],
        ]);
        $task2 = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'Batch Task 2',
            'parentType' => Contact::ENTITY_TYPE,
            'parentId' => $contact->getId(),
            'teamsIds' => [$team1->getId()],
        ]);
        $task3 = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'Batch Task 3',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
        ]);
        $task4 = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'Batch Task 4',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $deletedAccount->getId(),
        ]);
        $task5 = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'Batch Task 5',
        ]);

        // Attachments on task1: matching field='attachments', matching field=null (OR),
        // non-matching field='other', and soft-deleted attachment
        $att1 = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'a-spec.pdf',
            'type' => 'application/pdf',
            'parentType' => Task::ENTITY_TYPE,
            'parentId' => $task1->getId(),
            'field' => 'attachments',
            'role' => 'Attachment',
        ]);
        $att2 = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'b-note.txt',
            'type' => 'text/plain',
            'parentType' => Task::ENTITY_TYPE,
            'parentId' => $task1->getId(),
            'field' => null,
            'role' => 'Attachment',
        ]);
        $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'ignored-other-field.txt',
            'type' => 'text/plain',
            'parentType' => Task::ENTITY_TYPE,
            'parentId' => $task1->getId(),
            'field' => 'otherField',
            'role' => 'Attachment',
        ]);
        $attDeleted = $em->createEntity(Attachment::ENTITY_TYPE, [
            'name' => 'deleted.txt',
            'type' => 'text/plain',
            'parentType' => Task::ENTITY_TYPE,
            'parentId' => $task1->getId(),
            'field' => 'attachments',
            'role' => 'Attachment',
        ]);

        $em->removeEntity($attDeleted);
        $em->removeEntity($deletedAccount);

        $service = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->get(Task::ENTITY_TYPE);

        $searchParams = SearchParams::fromRaw([
            'select' => [
                'id',
                'name',
                'parentId',
                'parentType',
                'parentName',
                'teamsIds',
                'teamsNames',
                'attachmentsIds',
                'attachmentsNames',
            ],
            'where' => [
                [
                    'type' => 'in',
                    'attribute' => 'id',
                    'value' => [
                        $task1->getId(),
                        $task2->getId(),
                        $task3->getId(),
                        $task4->getId(),
                        $task5->getId(),
                    ],
                ],
            ],
            'orderBy' => 'name',
            'order' => 'ASC',
        ]);

        $result = $service->find($searchParams);
        $list = iterator_to_array($result->getCollection());

        $this->assertCount(5, $list);

        /** @var CoreEntity $r1 */
        $r1 = $list[0];
        /** @var CoreEntity $r2 */
        $r2 = $list[1];
        /** @var CoreEntity $r3 */
        $r3 = $list[2];
        /** @var CoreEntity $r4 */
        $r4 = $list[3];
        /** @var CoreEntity $r5 */
        $r5 = $list[4];

        // Task 1: Account parent + 2 teams + 2 attachments (OR condition) + types
        $this->assertSame('Parent Account', $r1->get('parentName'));
        $this->assertSame([$team2->getId(), $team1->getId()], $r1->get('teamsIds'));
        $this->assertSame([$att1->getId(), $att2->getId()], $r1->get('attachmentsIds'));
        $this->assertEquals(
            (object) [
                $att1->getId() => 'a-spec.pdf',
                $att2->getId() => 'b-note.txt',
            ],
            $r1->get('attachmentsNames')
        );
        $this->assertEquals(
            (object) [
                $att1->getId() => 'application/pdf',
                $att2->getId() => 'text/plain',
            ],
            $r1->get('attachmentsTypes')
        );
        $this->assertFalse($r1->isAttributeWritten('attachmentsIds'));
        $this->assertFalse($r1->isAttributeWritten('attachmentsTypes'));
        $this->assertTrue($r1->isPartiallyLoaded());

        // Task 2: Contact personName parent + 1 team + 0 attachments
        $this->assertSame('Ada Lovelace', $r2->get('parentName'));
        $this->assertSame([$team1->getId()], $r2->get('teamsIds'));
        $this->assertSame([], $r2->get('attachmentsIds'));
        $this->assertEquals((object) [], $r2->get('attachmentsTypes'));

        // Task 3: Shared Account parent (deduplicated) + 0 teams
        $this->assertSame('Parent Account', $r3->get('parentName'));
        $this->assertSame([], $r3->get('teamsIds'));

        // Task 4: Deleted Account parent -> null
        $this->assertNull($r4->get('parentName'));

        // Task 5: Empty parent -> null
        $this->assertNull($r5->get('parentName'));
    }

    public function testContactListBatchLoadsAccountsWithColumnsAndBoolCoercion(): void
    {
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $acc1 = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Alpha Co']);
        $acc2 = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Beta Co']);

        $contact1 = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Alice',
            'lastName' => 'Smith',
        ]);
        $contact2 = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Bob',
            'lastName' => 'Jones',
        ]);

        $contactRepo = $em->getRDBRepository(Contact::ENTITY_TYPE);
        $contactRepo->getRelation($contact1, 'accounts')->relate($acc1, [
            'role' => 'CEO',
            'isInactive' => false,
        ]);
        $contactRepo->getRelation($contact1, 'accounts')->relate($acc2, [
            'role' => 'Advisor',
            'isInactive' => true,
        ]);

        $service = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->get(Contact::ENTITY_TYPE);

        $searchParams = SearchParams::fromRaw([
            'select' => ['id', 'firstName', 'accountsIds', 'accountsNames', 'accountsColumns'],
            'where' => [
                [
                    'type' => 'in',
                    'attribute' => 'id',
                    'value' => [$contact1->getId(), $contact2->getId()],
                ],
            ],
            'orderBy' => 'firstName',
            'order' => 'ASC',
        ]);

        $result = $service->find($searchParams);
        $list = iterator_to_array($result->getCollection());

        $this->assertCount(2, $list);

        /** @var CoreEntity $r1 */
        $r1 = $list[0];
        /** @var CoreEntity $r2 */
        $r2 = $list[1];

        $acc1Id = $acc1->getId();
        $acc2Id = $acc2->getId();

        $this->assertSame([$acc1Id, $acc2Id], $r1->get('accountsIds'));
        $this->assertEquals(
            (object) [
                $acc1Id => 'Alpha Co',
                $acc2Id => 'Beta Co',
            ],
            $r1->get('accountsNames')
        );

        $columns = $r1->get('accountsColumns');
        $this->assertSame('CEO', $columns->$acc1Id->role);
        $this->assertFalse($columns->$acc1Id->isInactive);
        $this->assertSame('Advisor', $columns->$acc2Id->role);
        $this->assertTrue($columns->$acc2Id->isInactive);
        $this->assertFalse($r1->isAttributeWritten('accountsColumns'));
        $this->assertTrue($r1->isPartiallyLoaded());

        // Zero-link contact gets empty structures
        $this->assertSame([], $r2->get('accountsIds'));
        $this->assertEquals((object) [], $r2->get('accountsNames'));
        $this->assertEquals((object) [], $r2->get('accountsColumns'));
        $this->assertFalse($r2->isAttributeWritten('accountsColumns'));
    }

    public function testFindLinkedBatchLoadsParentAndTeams(): void
    {
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Linked Parent Co']);
        $team = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Linked Team']);

        $task1 = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'Linked Task 1',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
            'teamsIds' => [$team->getId()],
        ]);
        $task2 = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'Linked Task 2',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
        ]);

        $accountService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->get(Account::ENTITY_TYPE);

        $searchParams = SearchParams::fromRaw([
            'select' => ['id', 'name', 'parentId', 'parentType', 'parentName', 'teamsIds', 'teamsNames'],
            'orderBy' => 'name',
            'order' => 'ASC',
        ]);

        $result = $accountService->findLinked($account->getId(), 'tasks', $searchParams);
        $list = iterator_to_array($result->getCollection());

        $this->assertCount(2, $list);

        /** @var CoreEntity $r1 */
        $r1 = $list[0];
        /** @var CoreEntity $r2 */
        $r2 = $list[1];

        $this->assertSame($task1->getId(), $r1->getId());
        $this->assertSame('Linked Parent Co', $r1->get('parentName'));
        $this->assertSame([$team->getId()], $r1->get('teamsIds'));
        $this->assertEquals((object) [$team->getId() => 'Linked Team'], $r1->get('teamsNames'));
        $this->assertTrue($r1->isPartiallyLoaded());

        $this->assertSame($task2->getId(), $r2->getId());
        $this->assertSame('Linked Parent Co', $r2->get('parentName'));
        $this->assertSame([], $r2->get('teamsIds'));
        $this->assertTrue($r2->isPartiallyLoaded());
    }

    public function testSelectOnlyParentIdDoesNotTriggerPartialLoadRefetch(): void
    {
        $em = $this->getContainer()->getByClass(EntityManager::class);

        $account = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Partial Guard Account']);
        $task = $em->createEntity(Task::ENTITY_TYPE, [
            'name' => 'Partial Guard Task',
            'description' => 'Unselected secret text',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $account->getId(),
        ]);

        $service = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->get(Task::ENTITY_TYPE);

        $searchParams = SearchParams::fromRaw([
            'select' => ['id', 'parentId'],
            'where' => [
                [
                    'type' => 'equals',
                    'attribute' => 'id',
                    'value' => $task->getId(),
                ],
            ],
        ]);

        $result = $service->find($searchParams);
        $list = iterator_to_array($result->getCollection());

        $this->assertCount(1, $list);

        /** @var CoreEntity $loaded */
        $loaded = $list[0];

        $this->assertTrue($loaded->isPartiallyLoaded());
        $valueMap = $loaded->getValueMap();
        $this->assertSame($account->getId(), $valueMap->parentId);
        $this->assertFalse(property_exists($valueMap, 'description'));
        $this->assertFalse(property_exists($valueMap, 'parentType'));
        $this->assertFalse(property_exists($valueMap, 'parentName'));
    }
}
