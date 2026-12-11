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

namespace tests\integration\Espo\GlobalSearch;

use Espo\Core\Field\Address;
use Espo\Core\Record\Collection;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Utils\Config;
use Espo\Modules\Crm\Entities\Account;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\Tools\GlobalSearch\Service;
use integration\Core\NoTransaction;
use tests\integration\Core\BaseTestCase;

class GlobalSearchTest extends BaseTestCase
{
    public function testSearch1(): void
    {

        $em = $this->getEntityManager();

        $team = $em->createEntity('Team', [
            'name' => 'test',
        ]);

        $contact = $em->createEntity('Contact', [
            'lastName' => '1',
            'teamsIds' => [$team->getId()],
        ]);

        $account = $em->createEntity('Account', [
            'name' => '1',
            'teamsIds' => [$team->getId()],
        ]);
        $account = $em->createEntity('Account', [
            'name' => '2',
            'teamsIds' => [$team->getId()],
        ]);
        $account = $em->createEntity('Account', [
            'name' => '1',
        ]);

        $this->createUser([
            'userName' => 'tester',
            'teamsIds' => [$team->getId()],
        ], [
            'data' => [
                'Account' => [
                    'create' => 'no',
                    'read' => 'team',
                    'edit' => 'no',
                    'delete' => 'no',
                    'stream' => 'no',
                ],
                'Contact' => [
                    'create' => 'no',
                    'read' => 'team',
                    'edit' => 'no',
                    'delete' => 'no',
                    'stream' => 'no',
                ],
            ],
        ]);

        $this->authenticate('tester');

        $service = $this->getInjectableFactory()->create(Service::class);

        $result = $service->find('1', 0, 10);

        $this->assertEquals(2, count($result->getCollection()));
    }

    public function testSearchMultiEntityBatchedHydrationOrderingStatusAndPagination(): void
    {
        $em = $this->getEntityManager();

        $team = $em->createEntity('Team', [
            'name' => 'search-team',
        ]);

        // Create out of alphabetical order across multiple entity types (including statusField on Opportunity).
        $accB = $em->createEntity('Account', [
            'name' => 'z9 Account B',
            'teamsIds' => [$team->getId()],
        ]);
        $accA = $em->createEntity('Account', [
            'name' => 'z9 Account A',
            'teamsIds' => [$team->getId()],
        ]);
        $conB = $em->createEntity('Contact', [
            'lastName' => 'z9 Contact B',
            'teamsIds' => [$team->getId()],
        ]);
        $conA = $em->createEntity('Contact', [
            'lastName' => 'z9 Contact A',
            'teamsIds' => [$team->getId()],
        ]);
        $oppB = $em->createEntity('Opportunity', [
            'name' => 'z9 Opp B',
            'stage' => 'Qualification',
            'teamsIds' => [$team->getId()],
        ]);
        $oppA = $em->createEntity('Opportunity', [
            'name' => 'z9 Opp A',
            'stage' => 'Prospecting',
            'teamsIds' => [$team->getId()],
        ]);

        // Out-of-team record must be excluded by ACL.
        $em->createEntity('Opportunity', [
            'name' => 'z9 Opp Hidden',
            'stage' => 'Closed Lost',
        ]);

        $this->createUser([
            'userName' => 'batchtester',
            'teamsIds' => [$team->getId()],
        ], [
            'data' => [
                'Account' => [
                    'create' => 'no',
                    'read' => 'team',
                    'edit' => 'no',
                    'delete' => 'no',
                    'stream' => 'no',
                ],
                'Contact' => [
                    'create' => 'no',
                    'read' => 'team',
                    'edit' => 'no',
                    'delete' => 'no',
                    'stream' => 'no',
                ],
                'Opportunity' => [
                    'create' => 'no',
                    'read' => 'team',
                    'edit' => 'no',
                    'delete' => 'no',
                    'stream' => 'no',
                ],
            ],
        ]);

        $this->authenticate('batchtester');

        $service = $this->getInjectableFactory()->create(Service::class);

        $result = $service->find('z9', 0, 10);
        $valueMapList = $result->getValueMapList();
        $items = [...$result->getCollection()];

        $this->assertSame(Collection::TOTAL_HAS_NO_MORE, $result->getTotal());
        $this->assertCount(6, $items);

        $expectedOrder = [
            'Account:' . $accA->getId(),
            'Account:' . $accB->getId(),
            'Contact:' . $conA->getId(),
            'Contact:' . $conB->getId(),
            'Opportunity:' . $oppA->getId(),
            'Opportunity:' . $oppB->getId(),
        ];

        $this->assertSame(
            $expectedOrder,
            array_map(static fn (Entity $e): string => $e->getEntityType() . ':' . $e->getId(), $items),
        );

        // Verify Opportunity statusField ('stage') is eagerly hydrated via getValueMapList() without lazy loading.
        $this->assertInstanceOf(BaseEntity::class, $items[4]);
        $this->assertTrue($items[4]->isPartiallyLoaded());
        $this->assertInstanceOf(BaseEntity::class, $items[5]);
        $this->assertTrue($items[5]->isPartiallyLoaded());
        $this->assertSame('Prospecting', $valueMapList[4]->stage);
        $this->assertSame('Qualification', $valueMapList[5]->stage);

        // Verify pagination with maxSize + 1 detection.
        $page1 = $service->find('z9', 0, 3);
        $page1Items = [...$page1->getCollection()];

        $this->assertSame(Collection::TOTAL_HAS_MORE, $page1->getTotal());
        $this->assertSame(
            array_slice($expectedOrder, 0, 3),
            array_map(static fn (Entity $e): string => $e->getEntityType() . ':' . $e->getId(), $page1Items),
        );

        $page2 = $service->find('z9', 3, 3);
        $page2Items = [...$page2->getCollection()];

        $this->assertSame(Collection::TOTAL_HAS_NO_MORE, $page2->getTotal());
        $this->assertSame(
            array_slice($expectedOrder, 3, 3),
            array_map(static fn (Entity $e): string => $e->getEntityType() . ':' . $e->getId(), $page2Items),
        );

        // Verify empty search result.
        $emptyResult = $service->find('q8NoMatch', 0, 10);

        $this->assertSame(Collection::TOTAL_HAS_NO_MORE, $emptyResult->getTotal());
        $this->assertCount(0, $emptyResult->getCollection());
    }

    public function testDuplicateScopeInGlobalSearchProducesIndependentEntityInstances(): void
    {
        $em = $this->getEntityManager();

        $account = $em->createEntity('Account', [
            'name' => 'dupScope99 Acme',
            'billingAddressCity' => 'OriginalCity',
        ]);

        $config = $this->createMock(Config::class);
        $config
            ->method('get')
            ->with('globalSearchEntityList')
            ->willReturn(['Account', 'Account']);

        $service = $this->getInjectableFactory()->createWith(Service::class, [
            'config' => $config,
        ]);

        $result = $service->find('dupScope99', 0, 10);
        $items = [...$result->getCollection()];

        $this->assertCount(2, $items);
        $this->assertInstanceOf(Account::class, $items[0]);
        $this->assertInstanceOf(Account::class, $items[1]);
        $this->assertSame($account->getId(), $items[0]->getId());
        $this->assertSame($account->getId(), $items[1]->getId());
        $this->assertNotSame($items[0], $items[1]);
        $this->assertTrue($items[1]->isPartiallyLoaded());

        // Mutating value object on $items[1] must NOT mutate $items[0].
        $items[1]->setBillingAddress(
            Address::createBuilder()
                ->clone($items[1]->getBillingAddress())
                ->setCity('SecondOnlyCity')
                ->build()
        );
        $this->assertSame('SecondOnlyCity', $items[1]->getBillingAddress()->getCity());
        $this->assertSame('OriginalCity', $items[0]->getBillingAddress()->getCity());

        // Destroy $items[0] & collection and force GC; $items[1]'s RDBRelations & ValueAccessor must remain valid.
        $second = $items[1];
        unset($items, $result);
        gc_collect_cycles();

        $second->setAssignedUser(null);
        $this->assertSame('SecondOnlyCity', $second->getBillingAddress()->getCity());
        $this->assertSame($account->getId(), $second->getId());
    }

    #[NoTransaction]
    public function testFullTextSearchAndGlobalSearchEnforceFieldLevelAcl(): void
    {
        $this->setConfigParams([
            'globalSearchEntityList' => ['Note', 'Case', 'Contact'],
        ]);

        $em = $this->getEntityManager();

        $caseSecret = $em->createEntity('Case', [
            'name' => 'SharedProjectCase',
            'description' => 'confidentialtoken confidentialtoken confidentialtoken',
            'status' => 'Assigned',
        ]);

        $casePlain = $em->createEntity('Case', [
            'name' => 'SharedProjectCase',
            'description' => 'ordinary notes without keyword',
            'status' => 'New',
        ]);

        $contact = $em->createEntity('Contact', [
            'firstName' => 'HiddenFirst',
            'lastName' => 'HiddenLast',
        ]);

        $note = $em->createEntity('Note', [
            'type' => 'Post',
            'post' => 'noteposttoken visible note body',
        ]);

        // Baseline as admin: confirm InnoDB FULLTEXT index is live and matches 'confidentialtoken'.
        $adminCaseService = $this->getContainer()->getByClass(RecordServiceContainer::class)->get('Case');
        $adminFtResult = $adminCaseService->find(
            SearchParams::fromRaw(['textFilter' => 'ft:confidentialtoken'])
        );
        $this->assertSame(1, count($adminFtResult->getCollection()));
        $this->assertSame($caseSecret->getId(), $adminFtResult->getCollection()[0]->getId());

        $adminGlobalSearch = $this->getInjectableFactory()->create(Service::class);
        $adminGsResult = $adminGlobalSearch->find('confidentialtoken', 0, 10);
        $this->assertSame(1, count($adminGsResult->getCollection()));
        $this->assertSame($caseSecret->getId(), $adminGsResult->getCollection()[0]->getId());

        // Nameless entity (Note) at index 0 of globalSearchEntityList succeeds cleanly without Unknown column 'name'.
        $adminGsNote = $adminGlobalSearch->find('noteposttoken', 0, 10);
        $this->assertSame(1, count($adminGsNote->getCollection()));
        $this->assertSame($note->getId(), $adminGsNote->getCollection()[0]->getId());

        // Restricted internal user: Case.description and Case.status forbidden; Contact.name forbidden.
        $this->createUser(
            ['userName' => 'fts_restricted'],
            [
                'data' => [
                    'Case' => [
                        'create' => 'no',
                        'read' => 'all',
                        'edit' => 'no',
                        'delete' => 'no',
                        'stream' => 'no',
                    ],
                    'Contact' => [
                        'create' => 'no',
                        'read' => 'all',
                        'edit' => 'no',
                        'delete' => 'no',
                        'stream' => 'no',
                    ],
                    'Note' => [
                        'create' => 'no',
                        'read' => 'all',
                        'edit' => 'no',
                        'delete' => 'no',
                        'stream' => 'no',
                    ],
                ],
                'fieldData' => [
                    'Case' => [
                        'description' => ['read' => 'no', 'edit' => 'no'],
                        'status' => ['read' => 'no', 'edit' => 'no'],
                    ],
                    'Contact' => [
                        'name' => ['read' => 'no', 'edit' => 'no'],
                    ],
                ],
            ]
        );

        $this->authenticate('fts_restricted');

        $restrictedCaseService = $this->getContainer()->getByClass(RecordServiceContainer::class)->get('Case');

        // 1. Normal text search MUST NOT match forbidden Case.description via composite FTS.
        $normalSecretResult = $restrictedCaseService->find(
            SearchParams::fromRaw(['textFilter' => 'confidentialtoken'])
        );
        $this->assertSame(0, count($normalSecretResult->getCollection()));

        // 2. Explicit ft: query MUST return 0 rows cleanly (no bypass, no InnoDB Error 1191).
        $forcedFtResult = $restrictedCaseService->find(
            SearchParams::fromRaw(['textFilter' => 'ft:confidentialtoken'])
        );
        $this->assertSame(0, count($forcedFtResult->getCollection()));

        // 3. Normal text search falls back to LIKE on allowed Case.name and strips forbidden fields.
        $allowedNameResult = $restrictedCaseService->find(
            SearchParams::fromRaw(['textFilter' => 'SharedProjectCase'])
        );
        $this->assertSame(2, count($allowedNameResult->getCollection()));
        foreach ($allowedNameResult->getCollection() as $item) {
            $this->assertFalse($item->has('description'));
            $this->assertFalse($item->has('status'));
        }

        // 4. GlobalSearch MUST NOT match forbidden Case.description or Contact.name.
        $restrictedGlobalSearch = $this->getInjectableFactory()->create(Service::class);

        $gsSecretCase = $restrictedGlobalSearch->find('confidentialtoken', 0, 10);
        $this->assertSame(0, count($gsSecretCase->getCollection()));

        $gsSecretContact = $restrictedGlobalSearch->find('HiddenLast', 0, 10);
        $this->assertSame(0, count($gsSecretContact->getCollection()));

        // 5. GlobalSearch LIKE fallback finds allowed Case.name & nameless Note without SQL error.
        $gsAllowedCases = $restrictedGlobalSearch->find('SharedProjectCase', 0, 10);
        $this->assertSame(2, count($gsAllowedCases->getCollection()));
        $foundCaseIds = [];
        foreach ($gsAllowedCases->getCollection() as $item) {
            $foundCaseIds[] = $item->getId();
            $this->assertFalse($item->has('description'));
            $this->assertFalse($item->has('status'));
        }
        $this->assertContains($caseSecret->getId(), $foundCaseIds);
        $this->assertContains($casePlain->getId(), $foundCaseIds);

        // Prevent unused variable warning on $contact fixture.
        $this->assertNotEmpty($contact->getId());
    }
}
