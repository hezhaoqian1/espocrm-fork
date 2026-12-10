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

use Espo\Core\Acl\Table;
use Espo\Core\Name\Field;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Entities\EmailTemplate;
use Espo\Entities\Team;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Tools\Stars\StarService;
use tests\integration\Core\BaseTestCase;

class StarredListTest extends BaseTestCase
{
    public function testContactListStarredUnstarredAndMultiUserIsolation(): void
    {
        $em = $this->getEntityManager();

        $userA = $this->createUser(
            ['userName' => 'star_user_a'],
            [
                'data' => [
                    Contact::ENTITY_TYPE => [
                        'read' => Table::LEVEL_ALL,
                    ],
                ],
            ]
        );

        $userB = $this->createUser(
            ['userName' => 'star_user_b'],
            [
                'data' => [
                    Contact::ENTITY_TYPE => [
                        'read' => Table::LEVEL_ALL,
                    ],
                ],
            ]
        );

        $c1 = $em->createEntity(Contact::ENTITY_TYPE, ['firstName' => 'Alpha', 'lastName' => 'One']);
        $c2 = $em->createEntity(Contact::ENTITY_TYPE, ['firstName' => 'Beta', 'lastName' => 'Two']);
        $c3 = $em->createEntity(Contact::ENTITY_TYPE, ['firstName' => 'Gamma', 'lastName' => 'Three']);

        $starService = $this->getInjectableFactory()->create(StarService::class);
        $starService->star($c1, $userA);
        $starService->star($c2, $userB);

        $ids = [$c1->getId(), $c2->getId(), $c3->getId()];

        // User A: c1 starred, c2 & c3 unstarred
        $this->authenticate('star_user_a');

        $serviceA = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->get(Contact::ENTITY_TYPE);

        $listParams = SearchParams::fromRaw([
            'select' => ['id', 'firstName'],
            'where' => [
                [
                    'type' => 'in',
                    'attribute' => 'id',
                    'value' => $ids,
                ],
            ],
            'orderBy' => 'firstName',
            'order' => 'ASC',
        ]);

        $resultA = $serviceA->find($listParams);
        $itemsA = iterator_to_array($resultA->getCollection());

        $this->assertSame(3, $resultA->getTotal());
        $this->assertCount(3, $itemsA);
        $this->assertSame($c1->getId(), $itemsA[0]->getId());
        $this->assertTrue($itemsA[0]->get(Field::IS_STARRED));
        $this->assertSame($c2->getId(), $itemsA[1]->getId());
        $this->assertFalse($itemsA[1]->get(Field::IS_STARRED));
        $this->assertSame($c3->getId(), $itemsA[2]->getId());
        $this->assertFalse($itemsA[2]->get(Field::IS_STARRED));

        // User A: default select (all attributes)
        $allSelectResultA = $serviceA->find(SearchParams::fromRaw([
            'where' => [
                [
                    'type' => 'in',
                    'attribute' => 'id',
                    'value' => $ids,
                ],
            ],
            'orderBy' => 'firstName',
            'order' => 'ASC',
        ]));
        $allItemsA = iterator_to_array($allSelectResultA->getCollection());

        $this->assertSame(3, $allSelectResultA->getTotal());
        $this->assertTrue($allItemsA[0]->get(Field::IS_STARRED));
        $this->assertFalse($allItemsA[1]->get(Field::IS_STARRED));
        $this->assertFalse($allItemsA[2]->get(Field::IS_STARRED));

        // User A: primary filter 'starred'
        $starredResultA = $serviceA->find(SearchParams::fromRaw([
            'primaryFilter' => 'starred',
            'select' => ['id', 'firstName'],
            'where' => [
                [
                    'type' => 'in',
                    'attribute' => 'id',
                    'value' => $ids,
                ],
            ],
        ]));
        $starredItemsA = iterator_to_array($starredResultA->getCollection());

        $this->assertSame(1, $starredResultA->getTotal());
        $this->assertCount(1, $starredItemsA);
        $this->assertSame($c1->getId(), $starredItemsA[0]->getId());
        $this->assertTrue($starredItemsA[0]->get(Field::IS_STARRED));

        // User A: getEntity
        $loadedC1 = $serviceA->getEntity($c1->getId());
        $loadedC2 = $serviceA->getEntity($c2->getId());
        $this->assertNotNull($loadedC1);
        $this->assertNotNull($loadedC2);
        $this->assertTrue($loadedC1->get(Field::IS_STARRED));
        $this->assertFalse($loadedC2->get(Field::IS_STARRED));

        // User B: c1 unstarred, c2 starred, c3 unstarred
        $this->authenticate('star_user_b');

        $serviceB = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->get(Contact::ENTITY_TYPE);

        $resultB = $serviceB->find($listParams);
        $itemsB = iterator_to_array($resultB->getCollection());

        $this->assertSame(3, $resultB->getTotal());
        $this->assertCount(3, $itemsB);
        $this->assertSame($c1->getId(), $itemsB[0]->getId());
        $this->assertFalse($itemsB[0]->get(Field::IS_STARRED));
        $this->assertSame($c2->getId(), $itemsB[1]->getId());
        $this->assertTrue($itemsB[1]->get(Field::IS_STARRED));
        $this->assertSame($c3->getId(), $itemsB[2]->getId());
        $this->assertFalse($itemsB[2]->get(Field::IS_STARRED));

        $starredResultB = $serviceB->find(SearchParams::fromRaw([
            'primaryFilter' => 'starred',
            'select' => ['id', 'firstName'],
            'where' => [
                [
                    'type' => 'in',
                    'attribute' => 'id',
                    'value' => $ids,
                ],
            ],
        ]));
        $starredItemsB = iterator_to_array($starredResultB->getCollection());

        $this->assertSame(1, $starredResultB->getTotal());
        $this->assertCount(1, $starredItemsB);
        $this->assertSame($c2->getId(), $starredItemsB[0]->getId());
        $this->assertTrue($starredItemsB[0]->get(Field::IS_STARRED));

        // Unstar c2 for User B and verify 0 starred
        $starServiceB = $this->getInjectableFactory()->create(StarService::class);
        $starServiceB->unstar($c2, $userB);

        $afterUnstarB = $serviceB->find(SearchParams::fromRaw([
            'primaryFilter' => 'starred',
            'select' => ['id', 'firstName'],
            'where' => [
                [
                    'type' => 'in',
                    'attribute' => 'id',
                    'value' => $ids,
                ],
            ],
        ]));

        $this->assertSame(0, $afterUnstarB->getTotal());
        $this->assertCount(0, iterator_to_array($afterUnstarB->getCollection()));
    }

    public function testMultiWordEntityAndManyManyFindLinkedAndTeamDistinct(): void
    {
        $em = $this->getEntityManager();

        $team = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'Star Team']);

        $user = $this->createUser(
            [
                'userName' => 'star_team_user',
                'teamsIds' => [$team->getId()],
            ],
            [
                'data' => [
                    Contact::ENTITY_TYPE => [
                        'read' => Table::LEVEL_TEAM,
                    ],
                    Account::ENTITY_TYPE => [
                        'read' => Table::LEVEL_TEAM,
                    ],
                    EmailTemplate::ENTITY_TYPE => [
                        'read' => Table::LEVEL_ALL,
                    ],
                ],
            ]
        );

        // Multi-word starred entity: EmailTemplate (email_template AS emailTemplate)
        $tpl1 = $em->createEntity(EmailTemplate::ENTITY_TYPE, ['name' => 'Alpha Tpl']);
        $tpl2 = $em->createEntity(EmailTemplate::ENTITY_TYPE, ['name' => 'Beta Tpl']);

        // Team-scoped Account + Contacts (triggers DISTINCT + MANY_MANY findLinked)
        $account = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'Star Account',
            'teamsIds' => [$team->getId()],
        ]);
        $c1 = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Alice',
            'lastName' => 'Star',
            'teamsIds' => [$team->getId()],
            'accountsIds' => [$account->getId()],
        ]);
        $c2 = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Bob',
            'lastName' => 'Plain',
            'teamsIds' => [$team->getId()],
            'accountsIds' => [$account->getId()],
        ]);

        $starService = $this->getInjectableFactory()->create(StarService::class);
        $starService->star($tpl1, $user);
        $starService->star($c1, $user);

        $this->authenticate('star_team_user');

        // 1. EmailTemplate list + primaryFilter=starred
        $tplService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->get(EmailTemplate::ENTITY_TYPE);

        $tplResult = $tplService->find(SearchParams::fromRaw([
            'select' => ['id', 'name'],
            'where' => [
                [
                    'type' => 'in',
                    'attribute' => 'id',
                    'value' => [$tpl1->getId(), $tpl2->getId()],
                ],
            ],
            'orderBy' => 'name',
            'order' => 'ASC',
        ]));
        $tplItems = iterator_to_array($tplResult->getCollection());

        $this->assertSame(2, $tplResult->getTotal());
        $this->assertTrue($tplItems[0]->get(Field::IS_STARRED));
        $this->assertFalse($tplItems[1]->get(Field::IS_STARRED));

        $tplStarredResult = $tplService->find(SearchParams::fromRaw([
            'primaryFilter' => 'starred',
            'select' => ['id', 'name'],
            'where' => [
                [
                    'type' => 'in',
                    'attribute' => 'id',
                    'value' => [$tpl1->getId(), $tpl2->getId()],
                ],
            ],
        ]));
        $tplStarredItems = iterator_to_array($tplStarredResult->getCollection());

        $this->assertSame(1, $tplStarredResult->getTotal());
        $this->assertCount(1, $tplStarredItems);
        $this->assertSame($tpl1->getId(), $tplStarredItems[0]->getId());
        $this->assertTrue($tplStarredItems[0]->get(Field::IS_STARRED));

        $loadedTpl1 = $tplService->getEntity($tpl1->getId());
        $loadedTpl2 = $tplService->getEntity($tpl2->getId());
        $this->assertNotNull($loadedTpl1);
        $this->assertNotNull($loadedTpl2);
        $this->assertTrue($loadedTpl1->get(Field::IS_STARRED));
        $this->assertFalse($loadedTpl2->get(Field::IS_STARRED));

        // 2. Team-restricted Contact list (DISTINCT + COUNT)
        $contactService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->get(Contact::ENTITY_TYPE);

        $contactResult = $contactService->find(SearchParams::fromRaw([
            'select' => ['id', 'firstName'],
            'orderBy' => 'firstName',
            'order' => 'ASC',
        ]));
        $contactItems = iterator_to_array($contactResult->getCollection());

        $this->assertSame(2, $contactResult->getTotal());
        $this->assertCount(2, $contactItems);
        $this->assertTrue($contactItems[0]->get(Field::IS_STARRED));
        $this->assertFalse($contactItems[1]->get(Field::IS_STARRED));

        // 3. MANY_MANY findLinked (Account -> contacts) round-tripping Select::getSelect()
        $accountService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->get(Account::ENTITY_TYPE);

        $linkedResult = $accountService->findLinked(
            $account->getId(),
            'contacts',
            SearchParams::fromRaw([
                'select' => ['id', 'firstName'],
                'orderBy' => 'firstName',
                'order' => 'ASC',
            ])
        );
        $linkedItems = iterator_to_array($linkedResult->getCollection());

        $this->assertSame(2, $linkedResult->getTotal());
        $this->assertCount(2, $linkedItems);
        $this->assertSame($c1->getId(), $linkedItems[0]->getId());
        $this->assertTrue($linkedItems[0]->get(Field::IS_STARRED));
        $this->assertSame($c2->getId(), $linkedItems[1]->getId());
        $this->assertFalse($linkedItems[1]->get(Field::IS_STARRED));
    }
}
