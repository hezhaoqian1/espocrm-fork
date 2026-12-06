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
use Espo\Core\Exceptions\ConflictSilent;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Entities\Team;
use Espo\Modules\Crm\Entities\Contact;
use tests\integration\Core\BaseTestCase;

class DuplicateFindTest extends BaseTestCase
{
    public function testAccount1()
    {
        $service = $this->getContainer()
            ->get('recordServiceContainer')
            ->get('Account');

        $data1 = (object) [
            'name' => 'test1',
            'emailAddress' => 'test@test.com',
        ];

        $service->create($data1, CreateParams::create());

        $this->expectException(ConflictSilent::class);

        $data2 = (object) [
            'name' => 'test2',
            'emailAddress' => 'test@test.com',
        ];

        $service->create($data2, CreateParams::create());
    }

    public function testAccountSkip()
    {
        $service = $this->getContainer()
            ->get('recordServiceContainer')
            ->get('Account');

        $data1 = (object) [
            'name' => 'test1',
            'emailAddress' => 'test@test.com',
        ];

        $service->create($data1, CreateParams::create());

        $data2 = (object) [
            'name' => 'test2',
            'emailAddress' => 'test@test.com',
        ];

        $service->create($data2, CreateParams::create()->withSkipDuplicateCheck());

        $this->assertTrue(true);
    }

    public function testLead1()
    {
        $service = $this->getContainer()
            ->get('recordServiceContainer')
            ->get('Lead');

        $data1 = (object) [
            'lastName' => 'test1',
            'emailAddress' => 'test@test.com',
        ];

        $service->create($data1, CreateParams::create());

        $this->expectException(ConflictSilent::class);

        $data2 = (object) [
            'lastName' => 'test2',
            'emailAddress' => 'test@test.com',
        ];

        $service->create($data2, CreateParams::create());
    }

    public function testLeadSkip()
    {
        $service = $this->getContainer()
            ->get('recordServiceContainer')
            ->get('Lead');

        $data1 = (object) [
            'lastName' => 'test1',
            'emailAddress' => 'test@test.com',
        ];

        $service->create($data1, CreateParams::create());

        $data2 = (object) [
            'lastName' => 'test2',
            'emailAddress' => 'test@test.com',
        ];

        $service->create($data2, CreateParams::create()->withSkipDuplicateCheck());

        $this->assertTrue(true);
    }

    public function testContactFindAndCheckAcrossBranchesDeduplicatesAndCapsAtLimit(): void
    {
        $service = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Contact::class);

        $skip = CreateParams::create()->withSkipDuplicateCheck();

        $c1 = $service->create((object) [
            'firstName' => 'Alice',
            'lastName' => 'Shared',
            'emailAddress' => 'alice1@dup.test',
        ], $skip)->getEntity();

        $c2 = $service->create((object) [
            'firstName' => 'Alice',
            'lastName' => 'Shared',
            'emailAddress' => 'alice2@dup.test',
        ], $skip)->getEntity();

        // Matches BOTH name branch and email branch.
        $c3 = $service->create((object) [
            'firstName' => 'Alice',
            'lastName' => 'Shared',
            'emailAddress' => 'shared@dup.test',
        ], $skip)->getEntity();

        $c4 = $service->create((object) [
            'firstName' => 'OtherFour',
            'lastName' => 'Person',
            'emailAddress' => 'shared@dup.test',
        ], $skip)->getEntity();

        $c5 = $service->create((object) [
            'firstName' => 'OtherFive',
            'lastName' => 'Person',
            'emailAddress' => 'shared@dup.test',
        ], $skip)->getEntity();

        $c6 = $service->create((object) [
            'firstName' => 'OtherSix',
            'lastName' => 'Person',
            'emailAddress' => 'shared@dup.test',
        ], $skip)->getEntity();

        $unrelated = $service->create((object) [
            'firstName' => 'Unrelated',
            'lastName' => 'Nobody',
            'emailAddress' => 'nobody@dup.test',
        ], $skip)->getEntity();

        $candidate = $this->getEntityManager()->getNewEntity(Contact::ENTITY_TYPE);
        $candidate->set([
            'firstName' => 'Alice',
            'lastName' => 'Shared',
            'emailAddress' => 'shared@dup.test',
        ]);

        $this->assertTrue($service->checkIsDuplicate($candidate));

        $duplicates = $service->findDuplicates($candidate);

        $this->assertNotNull($duplicates);
        $this->assertCount(5, $duplicates);

        $foundIds = [];
        foreach ($duplicates as $duplicate) {
            $foundIds[] = $duplicate->getId();
            $this->assertNotEmpty($duplicate->get('lastName'));
        }

        $this->assertSame(array_values(array_unique($foundIds)), $foundIds);
        $this->assertNotContains($unrelated->getId(), $foundIds);

        $validPool = [$c1->getId(), $c2->getId(), $c3->getId(), $c4->getId(), $c5->getId(), $c6->getId()];
        foreach ($foundIds as $id) {
            $this->assertContains($id, $validPool);
        }

        // Self-exclusion on an existing unique entity.
        $this->assertFalse($service->checkIsDuplicate($unrelated));
        $this->assertNull($service->findDuplicates($unrelated));
    }

    public function testContactDuplicateMatchesByIndividualBranchAndCaseInsensitiveEmail(): void
    {
        $service = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Contact::class);

        $existing = $service->create((object) [
            'firstName' => 'Bob',
            'lastName' => 'Miller',
            'emailAddress' => 'bob.miller@dup.test',
        ], CreateParams::create())->getEntity();

        // Name-only match.
        $byName = $this->getEntityManager()->getNewEntity(Contact::ENTITY_TYPE);
        $byName->set([
            'firstName' => 'Bob',
            'lastName' => 'Miller',
            'emailAddress' => 'different@dup.test',
        ]);

        $this->assertTrue($service->checkIsDuplicate($byName));
        $nameDups = $service->findDuplicates($byName);
        $this->assertNotNull($nameDups);
        $this->assertCount(1, $nameDups);
        $this->assertSame($existing->getId(), $nameDups[0]->getId());

        // Email-only match (case-insensitive).
        $byEmail = $this->getEntityManager()->getNewEntity(Contact::ENTITY_TYPE);
        $byEmail->set([
            'firstName' => 'Different',
            'lastName' => 'Person',
            'emailAddress' => 'BOB.MILLER@DUP.TEST',
        ]);

        $this->assertTrue($service->checkIsDuplicate($byEmail));
        $emailDups = $service->findDuplicates($byEmail);
        $this->assertNotNull($emailDups);
        $this->assertCount(1, $emailDups);
        $this->assertSame($existing->getId(), $emailDups[0]->getId());

        // Non-matching candidate.
        $noMatch = $this->getEntityManager()->getNewEntity(Contact::ENTITY_TYPE);
        $noMatch->set([
            'firstName' => 'Nobody',
            'lastName' => 'Here',
            'emailAddress' => 'none@dup.test',
        ]);

        $this->assertFalse($service->checkIsDuplicate($noMatch));
        $this->assertNull($service->findDuplicates($noMatch));
    }

    public function testContactFindDuplicatesRespectsStrictAccessControl(): void
    {
        $em = $this->getEntityManager();
        $team1 = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'DupTeam1']);
        $team2 = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'DupTeam2']);

        $this->createUser([
            'userName' => 'dupuser',
            'defaultTeamId' => $team1->getId(),
            'teamsIds' => [$team1->getId()],
        ], [
            'data' => [
                Contact::ENTITY_TYPE => [
                    'create' => Table::LEVEL_YES,
                    'read' => Table::LEVEL_TEAM,
                    'edit' => Table::LEVEL_TEAM,
                    'delete' => Table::LEVEL_NO,
                ],
            ],
        ]);

        $adminService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Contact::class);

        $skip = CreateParams::create()->withSkipDuplicateCheck();

        $visible = $adminService->create((object) [
            'firstName' => 'Visible',
            'lastName' => 'Member',
            'emailAddress' => 'acl@dup.test',
            'teamsIds' => [$team1->getId()],
        ], $skip)->getEntity();

        $adminService->create((object) [
            'firstName' => 'HiddenEmail',
            'lastName' => 'Member',
            'emailAddress' => 'acl@dup.test',
            'teamsIds' => [$team2->getId()],
        ], $skip);

        $adminService->create((object) [
            'firstName' => 'HiddenFirst',
            'lastName' => 'HiddenLast',
            'emailAddress' => 'other@dup.test',
            'teamsIds' => [$team2->getId()],
        ], $skip);

        $this->authenticate('dupuser');

        $userService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Contact::class);

        $candidate = $this->getEntityManager()->getNewEntity(Contact::ENTITY_TYPE);
        $candidate->set([
            'firstName' => 'HiddenFirst',
            'lastName' => 'HiddenLast',
            'emailAddress' => 'acl@dup.test',
        ]);

        $found = $userService->findDuplicates($candidate);
        $this->assertNotNull($found);
        $this->assertCount(1, $found);
        $this->assertSame($visible->getId(), $found[0]->getId());

        $hiddenOnly = $this->getEntityManager()->getNewEntity(Contact::ENTITY_TYPE);
        $hiddenOnly->set([
            'firstName' => 'HiddenFirst',
            'lastName' => 'HiddenLast',
        ]);

        $this->assertTrue($userService->checkIsDuplicate($hiddenOnly));
        $this->assertNull($userService->findDuplicates($hiddenOnly));
    }
}
