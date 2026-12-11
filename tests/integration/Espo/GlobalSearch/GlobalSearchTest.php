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

use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SearchParams;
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
