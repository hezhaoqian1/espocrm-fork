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
use Espo\Core\Duplicate\Finder;
use Espo\Core\Duplicate\WhereBuilderFactory;
use Espo\Core\Exceptions\ConflictSilent;
use Espo\Core\InjectableFactory;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Entities\Team;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Where\OrGroup;
use Espo\ORM\Query\Part\WhereClause;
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

    public function testExistingEntityUpdateExcludesSelfWhileReturningRealDuplicatesAcrossBranches(): void
    {
        $service = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Contact::class);

        $skip = CreateParams::create()->withSkipDuplicateCheck();

        $target = $service->create((object) [
            'firstName' => 'Carol',
            'lastName' => 'Update',
            'emailAddress' => 'carol.original@dup.test',
        ], $skip)->getEntity();

        $nameDup = $service->create((object) [
            'firstName' => 'Carol',
            'lastName' => 'Update',
            'emailAddress' => 'carol.namedup@dup.test',
        ], $skip)->getEntity();

        $emailDup = $service->create((object) [
            'firstName' => 'Different',
            'lastName' => 'Person',
            'emailAddress' => 'carol.shared@dup.test',
        ], $skip)->getEntity();

        // Reload target (hasId() === true) and modify emailAddress so it matches both branches.
        $fetchedTarget = $this->getEntityManager()->getEntityById(Contact::ENTITY_TYPE, $target->getId());
        $this->assertNotNull($fetchedTarget);
        $fetchedTarget->set('emailAddress', 'carol.shared@dup.test');

        $this->assertTrue($service->checkIsDuplicate($fetchedTarget));

        $duplicates = $service->findDuplicates($fetchedTarget);
        $this->assertNotNull($duplicates);

        $foundIds = [];
        foreach ($duplicates as $duplicate) {
            $foundIds[] = $duplicate->getId();
        }

        $this->assertNotContains($target->getId(), $foundIds);
        $this->assertContains($nameDup->getId(), $foundIds);
        $this->assertContains($emailDup->getId(), $foundIds);
        $this->assertCount(2, $foundIds);
    }

    public function testContactMultiEmailDataAndMultiPhoneDuplicateDetection(): void
    {
        $service = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Contact::class);

        $skip = CreateParams::create()->withSkipDuplicateCheck();

        $bySecondaryEmail = $service->create((object) [
            'firstName' => 'MailMatch',
            'lastName' => 'One',
            'emailAddressData' => [
                (object) ['emailAddress' => 'primary.one@dup.test', 'primary' => true],
                (object) ['emailAddress' => 'secondary.match@dup.test', 'primary' => false],
            ],
        ], $skip)->getEntity();

        $byPhone = $service->create((object) [
            'firstName' => 'PhoneMatch',
            'lastName' => 'Two',
            'phoneNumberData' => [
                (object) ['phoneNumber' => '+15550001111', 'primary' => true],
                (object) ['phoneNumber' => '+15550002222', 'primary' => false],
            ],
        ], $skip)->getEntity();

        $unrelated = $service->create((object) [
            'firstName' => 'Unrelated',
            'lastName' => 'Three',
            'emailAddress' => 'unrelated.three@dup.test',
            'phoneNumber' => '+15559999999',
        ], $skip)->getEntity();

        // 4 distinct emails in emailAddressData (incl. uppercase) via service.
        $candidate = $this->getEntityManager()->getNewEntity(Contact::ENTITY_TYPE);
        $candidate->set([
            'firstName' => 'New',
            'lastName' => 'Candidate',
            'emailAddressData' => [
                (object) ['emailAddress' => 'NO1@DUP.TEST', 'primary' => true],
                (object) ['emailAddress' => 'NO2@DUP.TEST', 'primary' => false],
                (object) ['emailAddress' => 'SECONDARY.MATCH@DUP.TEST', 'primary' => false],
                (object) ['emailAddress' => 'no3@dup.test', 'primary' => false],
            ],
        ]);

        $this->assertTrue($service->checkIsDuplicate($candidate));

        $emailDuplicates = $service->findDuplicates($candidate);
        $this->assertNotNull($emailDuplicates);
        $this->assertCount(1, $emailDuplicates);
        $this->assertSame($bySecondaryEmail->getId(), $emailDuplicates[0]->getId());

        // Multi-email (incl. mixed-case duplicate) + multi-phone (and phoneNumberNumeric) via Finder against real DB.
        $finder = $this->getContainer()->getByClass(InjectableFactory::class)->create(Finder::class);

        $multiEmailPhoneWhere = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('emailAddress'), 'NO1@DUP.TEST'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'no1@dup.test'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'SECONDARY.MATCH@DUP.TEST'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'no2@dup.test'))
            ->add(Cond::equal(Cond::column('phoneNumber'), '+15550008888'))
            ->add(Cond::equal(Cond::column('phoneNumber'), '+15550002222'))
            ->build();

        $emptyCandidate = $this->getEntityManager()->getNewEntity(Contact::ENTITY_TYPE);

        $this->assertTrue($finder->checkByWhere($emptyCandidate, $multiEmailPhoneWhere));

        $multiDuplicates = $finder->findByWhere($emptyCandidate, $multiEmailPhoneWhere);
        $this->assertNotNull($multiDuplicates);

        $foundIds = [];
        foreach ($multiDuplicates as $duplicate) {
            $foundIds[] = $duplicate->getId();
        }

        $this->assertContains($bySecondaryEmail->getId(), $foundIds);
        $this->assertContains($byPhone->getId(), $foundIds);
        $this->assertNotContains($unrelated->getId(), $foundIds);
        $this->assertCount(2, $foundIds);

        // Multi phoneNumberNumeric coalescing against real DB.
        $numericPhoneWhere = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('phoneNumberNumeric'), '15550008888'))
            ->add(Cond::equal(Cond::column('phoneNumberNumeric'), '15550002222'))
            ->build();

        $this->assertTrue($finder->checkByWhere($emptyCandidate, $numericPhoneWhere));

        $numericDuplicates = $finder->findByWhere($emptyCandidate, $numericPhoneWhere);
        $this->assertNotNull($numericDuplicates);
        $this->assertCount(1, $numericDuplicates);
        $this->assertSame($byPhone->getId(), $numericDuplicates[0]->getId());
    }

    public function testLegacyWhereClauseCheckByWhereAndFindByWhereWithRealDatabase(): void
    {
        $accountService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Account::class);

        $skip = CreateParams::create()->withSkipDuplicateCheck();

        $acme = $accountService->create((object) [
            'name' => 'Acme Legacy',
            'emailAddress' => 'acme.legacy@dup.test',
        ], $skip)->getEntity();

        $other = $accountService->create((object) [
            'name' => 'Other Legacy',
            'emailAddress' => 'other.legacy@dup.test',
        ], $skip)->getEntity();

        $finder = $this->getContainer()->getByClass(InjectableFactory::class)->create(Finder::class);
        $candidate = $this->getEntityManager()->getNewEntity(Account::ENTITY_TYPE);

        // Legacy string-key OR WhereClause.
        $legacyOr = WhereClause::fromRaw([
            'OR' => [
                'name' => 'NoSuchAccount',
                'emailAddress' => 'ACME.LEGACY@DUP.TEST',
            ],
        ]);

        $this->assertTrue($finder->checkByWhere($candidate, $legacyOr));

        $found = $finder->findByWhere($candidate, $legacyOr);
        $this->assertNotNull($found);
        $this->assertCount(1, $found);
        $this->assertSame($acme->getId(), $found[0]->getId());

        // Legacy WhereClause with OR + AND sibling preserves sibling restriction.
        $mixedWhere = WhereClause::fromRaw([
            'OR' => [
                ['name' => 'Acme Legacy'],
                ['emailAddress' => 'other.legacy@dup.test'],
            ],
            'name' => 'Acme Legacy',
        ]);

        $this->assertTrue($finder->checkByWhere($candidate, $mixedWhere));

        $mixedFound = $finder->findByWhere($candidate, $mixedWhere);
        $this->assertNotNull($mixedFound);
        $this->assertCount(1, $mixedFound);
        $this->assertSame($acme->getId(), $mixedFound[0]->getId());
        $this->assertNotSame($other->getId(), $mixedFound[0]->getId());
    }

    public function testFinderPreservesEntityIdAndCustomSelectWhenAdditionalApplierAppendsSelectWithoutWildcard(): void
    {
        $service = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Contact::class);

        $existing = $service->create((object) [
            'firstName' => 'SelectTest',
            'lastName' => 'Applier',
            'emailAddress' => 'select.applier@dup.test',
        ], CreateParams::create())->getEntity();

        $injectableFactory = $this->getContainer()->getByClass(InjectableFactory::class);
        $realSelectBuilderFactory = $injectableFactory->create(SelectBuilderFactory::class);
        $realWhereBuilderFactory = $injectableFactory->create(WhereBuilderFactory::class);

        $appSelectBuilder = $this->createMock(SelectBuilder::class);
        $appSelectBuilder->method('from')->with(Contact::ENTITY_TYPE)->willReturnSelf();
        $appSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $appSelectBuilder->method('buildQueryBuilder')
            ->willReturnCallback(
                static fn () => $realSelectBuilderFactory
                    ->create()
                    ->from(Contact::ENTITY_TYPE)
                    ->withStrictAccessControl()
                    ->buildQueryBuilder()
                    ->select(Expr::value(true), 'isStarred')
            );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($appSelectBuilder);

        $finder = new Finder(
            $this->getEntityManager(),
            $selectBuilderFactory,
            $realWhereBuilderFactory,
        );

        $candidate = $this->getEntityManager()->getNewEntity(Contact::ENTITY_TYPE);

        // Multi-branch path with AdditionalApplier select item (no '*').
        $multiWhere = OrGroup::createBuilder()
            ->add(Cond::and(
                Cond::equal(Cond::column('firstName'), 'NoMatch'),
                Cond::equal(Cond::column('lastName'), 'Person'),
            ))
            ->add(Cond::equal(Cond::column('emailAddress'), 'select.applier@dup.test'))
            ->build();

        $multiFound = $finder->findByWhere($candidate, $multiWhere);
        $this->assertNotNull($multiFound);
        $this->assertCount(1, $multiFound);
        $this->assertSame($existing->getId(), $multiFound[0]->getId());
        $this->assertSame('SelectTest', $multiFound[0]->get('firstName'));
        $this->assertTrue($multiFound[0]->get('isStarred'));

        // Single-branch direct fetch path with AdditionalApplier select item (no '*').
        $singleWhere = Cond::equal(Cond::column('emailAddress'), 'select.applier@dup.test');

        $singleFound = $finder->findByWhere($candidate, $singleWhere);
        $this->assertNotNull($singleFound);
        $this->assertCount(1, $singleFound);
        $this->assertSame($existing->getId(), $singleFound[0]->getId());
        $this->assertSame('SelectTest', $singleFound[0]->get('firstName'));
        $this->assertTrue($singleFound[0]->get('isStarred'));
    }

    public function testFindByWhereWithForeignAccountNameInOrGroupPreservesImplicitBelongsToJoin(): void
    {
        $accountService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Account::class);
        $contactService = $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Contact::class);

        $skip = CreateParams::create()->withSkipDuplicateCheck();

        $account = $accountService->create((object) [
            'name' => 'ImplicitJoin Corp',
        ], $skip)->getEntity();

        $matchedByAccount = $contactService->create((object) [
            'firstName' => 'Implicit',
            'lastName' => 'Match',
            'accountId' => $account->getId(),
            'emailAddress' => 'implicit.match@dup.test',
        ], $skip)->getEntity();

        $finder = $this->getContainer()->getByClass(InjectableFactory::class)->create(Finder::class);
        $candidate = $this->getEntityManager()->getNewEntity(Contact::ENTITY_TYPE);

        $foreignOr = OrGroup::createBuilder()
            ->add(Cond::equal(Cond::column('accountName'), 'ImplicitJoin Corp'))
            ->add(Cond::equal(Cond::column('emailAddress'), 'no.match@dup.test'))
            ->build();

        $found = $finder->findByWhere($candidate, $foreignOr);

        $this->assertNotNull($found);
        $this->assertCount(1, $found);
        $this->assertSame($matchedByAccount->getId(), $found[0]->getId());
        $this->assertSame('ImplicitJoin Corp', $found[0]->get('accountName'));

        // checkByWhere() must also preserve the implicit BELONGS_TO join on both OR and single-branch predicates.
        $this->assertTrue($finder->checkByWhere($candidate, $foreignOr));
        $this->assertTrue(
            $finder->checkByWhere($candidate, Cond::equal(Cond::column('accountName'), 'ImplicitJoin Corp'))
        );
    }
}
