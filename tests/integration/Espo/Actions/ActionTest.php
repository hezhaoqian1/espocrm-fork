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

namespace tests\integration\Espo\Actions;

use Espo\Core\Action\Actions\Merge\Merger;
use Espo\Core\Action\Api\PostProcess;
use Espo\Core\Action\Params;
use Espo\Core\Application;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\EmailAddress;
use Espo\Core\Field\PhoneNumber;
use Espo\Core\ORM\EntityManager;

use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use tests\integration\Core\BaseTestCase;

class ActionTest extends BaseTestCase
{
    /** @var EntityManager */
    private $entityManager;

    /** @var Merger */
    private $merger;

    private ?PostProcess $action = null;

    private function init(): void
    {
        $this->entityManager = $this->getApplication()
            ->getContainer()
            ->getByClass(EntityManager::class);

        $this->action = $this->getInjectableFactory()->create(PostProcess::class);

        $this->merger = $this->getApplication()
            ->getInjectableFactory()
            ->create(Merger::class);
    }

    public function testActionNotAllowed(): void
    {
        $this->init();

        $data = [
            'entityType' => 'Role',
            'action' => 'convertCurrency',
            'id' => 'arbitrary-id',
            'data' => (object) [],
        ];

        $request = $this->createRequest(
            'POST',
            [],
            ['Content-Type' => 'application/json'],
            json_encode($data)
        );

        $this->expectException(Forbidden::class);

        $this->action->process($request);
    }

    public function testActionMerge1(): void
    {
        $this->createUser('tester', [
            'assignmentPermission' => 'all',
            'data' => [
                'Contact' => [
                    'create' => 'all',
                    'read' => 'all',
                    'edit' => 'all',
                    'delete' => 'all',
                    'stream' => 'all',
                ],
                'Account' => [
                    'read' => 'all',
                    'edit' => 'all',
                ],
                'Opportunity' => [
                    'read' => 'all',
                    'edit' => 'all',
                ],
                'Team' => [
                    'read' => 'all',
                ],
            ],
        ]);

        $this->authenticate('tester');

        $this->init();

        $team1 = $this->entityManager->createEntity('Team', []);
        $team2 = $this->entityManager->createEntity('Team', []);

        $account1 = $this->entityManager->createEntity('Account', []);
        $account2 = $this->entityManager->createEntity('Account', []);

        /* @var $contact1 Contact */
        $contact1 = $this->entityManager->getNewEntity('Contact');

        $emailAddressGroup1 = $contact1->getEmailAddressGroup()
            ->withAdded(EmailAddress::create('c1a@test.com'))
            ->withAdded(EmailAddress::create('c1b@test.com')->invalid());

        $contact1->setEmailAddressGroup($emailAddressGroup1);

        $phoneNumberGroup1 = $contact1->getPhoneNumberGroup()
            ->withAdded(PhoneNumber::create('+11000000000'))
            ->withAdded(PhoneNumber::create('+12000000000')->invalid());

        $contact1->setPhoneNumberGroup($phoneNumberGroup1);

        $contact1->set('accountId', $account1->getId());

        $contact1->set('teamsIds', [$team1->getId()]);

        /* @var $contact2 Contact */
        $contact2 =  $this->entityManager->getNewEntity('Contact');

        $emailAddressGroup2 = $contact1->getEmailAddressGroup()
            ->withAdded(EmailAddress::create('c2a@test.com'))
            ->withAdded(EmailAddress::create('c2b@test.com')->optedOut());

        $contact2->setEmailAddressGroup($emailAddressGroup2);

        $phoneNumberGroup2 = $contact2->getPhoneNumberGroup()
            ->withAdded(PhoneNumber::create('+11100000000'))
            ->withAdded(PhoneNumber::create('+12100000000')->optedOut());

        $contact2->setPhoneNumberGroup($phoneNumberGroup2);

        $contact2->set('accountId', $account2->getId());

        $contact2->set('teamsIds', [$team2->getId()]);

        $this->entityManager->saveEntity($contact1);
        $this->entityManager->saveEntity($contact2);

        $this->entityManager->createEntity('Note', [
            'type' => 'Post',
            'parentType' => 'Contact',
            'parentId' => $contact1->getId(),
        ]);

        $note2 = $this->entityManager->createEntity('Note', [
            'type' => 'Post',
            'parentType' => 'Contact',
            'parentId' => $contact2->getId(),
        ]);

        $opportunity1 = $this->entityManager->createEntity('Opportunity', []);
        $opportunity2 = $this->entityManager->createEntity('Opportunity', []);

        $this->entityManager
            ->getRDBRepository('Contact')
            ->getRelation($contact1, 'opportunities')
            ->relate($opportunity1);

        $this->entityManager
            ->getRDBRepository('Contact')
            ->getRelation($contact2, 'opportunities')
            ->relate($opportunity2);

        $data = [
            'entityType' => 'Contact',
            'action' => 'merge',
            'id' => $contact1->getId(),
            'data' => (object) [
                'attributes' => (object) [
                    'description' => 'merged',
                ],
                'sourceIdList' => [$contact2->getId()],
            ],
        ];

        $request = $this->createRequest(
            'POST',
            [],
            ['Content-Type' => 'application/json'],
            json_encode($data)
        );

        $this->action->process($request);

        /* @var $contact1Reloaded Contact */
        $contact1Reloaded = $this->entityManager->getEntityById('Contact', $contact1->getId());
        $contact2Reloaded = $this->entityManager->getEntityById('Contact', $contact2->getId());

        $this->assertEquals('merged', $contact1Reloaded->get('description'));

        $this->assertNull($contact2Reloaded);

        $emailAddressGroup = $contact1Reloaded->getEmailAddressGroup();
        $phoneNumberGroup = $contact1Reloaded->getPhoneNumberGroup();

        $this->assertEquals(4, $emailAddressGroup->getCount());
        $this->assertEquals(4, $phoneNumberGroup->getCount());

        $this->assertEquals(
            'c1a@test.com',
            $emailAddressGroup->getPrimary()->getAddress()
        );

        $this->assertEquals(
            '+11000000000',
            $phoneNumberGroup->getPrimary()->getNumber()
        );

        $this->assertTrue(
            $emailAddressGroup->getByAddress('c2b@test.com')->isOptedOut()
        );

        $this->assertTrue(
            $emailAddressGroup->getByAddress('c1b@test.com')->isInvalid()
        );

        $this->assertTrue(
            $phoneNumberGroup->getByNumber('+12100000000')->isOptedOut()
        );

        $this->assertTrue(
            $phoneNumberGroup->getByNumber('+12000000000')->isInvalid()
        );

        $this->assertEquals(
            $contact1->getId(),
            $this->entityManager
                ->getEntityById('Note', $note2->getId())
                ->get('parentId')
        );

        $this->assertEquals(
            2,
            $this->entityManager
                ->getRDBRepository('Contact')
                ->getRelation($contact1Reloaded, 'opportunities')
                ->count()
        );

        $this->assertEquals(
            2,
            $this->entityManager
                ->getRDBRepository('Contact')
                ->getRelation($contact1Reloaded, 'teams')
                ->count()
        );

        $this->assertEquals(
            2,
            count($contact1Reloaded->getLinkMultipleIdList('accounts'))
        );
    }

    public function testMergeRelationshipColumns(): void
    {
        $em = $this->getEntityManager();

        $account = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $accountSource = $em->getRDBRepositoryByClass(Account::class)->getNew();
        $contact = $em->getRDBRepositoryByClass(Contact::class)->getNew();

        $em->saveEntity($account);
        $em->saveEntity($accountSource);
        $em->saveEntity($contact);

        $em->getRelation($accountSource, 'contacts')
            ->relate($contact, [
                'role' => 'Tester',
                'isInactive' => true,
            ]);

        $merger = $this->getInjectableFactory()->create(Merger::class);

        /** @noinspection PhpUnhandledExceptionInspection */
        $merger->process(
            new Params(Account::ENTITY_TYPE, $account->getId()),
            [$accountSource->getId()],
            (object) []
        );

        $em->refreshEntity($account);

        $relation = $em->getRelation($account, 'contacts');

        $this->assertEquals(
            'Tester',
            $relation->getColumn($contact, 'role')
        );

        $this->assertTrue(
            $relation->getColumn($contact, 'isInactive')
        );
    }

    public function testMergeNoEditAccess(): void
    {
        $this->createUser('tester', [
            'assignmentPermission' => 'all',
            'data' => [
                'Contact' => [
                    'create' => 'own',
                    'read' => 'all',
                    'edit' => 'own',
                    'delete' => 'no',
                ],
            ],
        ]);

        $this->authenticate('tester');

        $this->init();

        $contact1 = $this->entityManager->createEntity('Contact', []);
        $contact2 = $this->entityManager->createEntity('Contact', []);

        $params = new Params('Contact', $contact1->getId());

        $this->expectException(Forbidden::class);

        $this->merger->process($params, [$contact2->getId()], (object) []);
    }

    public function testMergeNoDeleteAccess(): void
    {
        $this->createUser('tester', [
            'assignmentPermission' => 'all',
            'data' => [
                'Contact' => [
                    'create' => 'own',
                    'read' => 'all',
                    'edit' => 'all',
                    'delete' => 'no',
                ],
            ],
        ]);

        $this->authenticate('tester');

        $this->init();

        $contact1 = $this->entityManager->createEntity('Contact', []);
        $contact2 = $this->entityManager->createEntity('Contact', []);

        $params = new Params('Contact', $contact1->getId());

        $this->expectException(Forbidden::class);

        $this->merger->process($params, [$contact2->getId()], (object) []);
    }

    public function testMergeBlocksSelfMergeAndEnforcesNoteForeignEntityAndAssignmentAcl(): void
    {
        $this->createUser('restricted_merger', [
            'assignmentPermission' => 'no',
            'data' => [
                'Contact' => [
                    'create' => 'all',
                    'read' => 'all',
                    'edit' => 'all',
                    'delete' => 'all',
                    'stream' => 'no',
                ],
                'Opportunity' => false,
                'Team' => [
                    'read' => 'all',
                ],
            ],
        ]);

        $this->authenticate('restricted_merger');
        $this->init();

        $c1 = $this->entityManager->createEntity('Contact', ['lastName' => 'Target']);
        $c2 = $this->entityManager->createEntity('Contact', ['lastName' => 'SourceWithNote']);
        $c3 = $this->entityManager->createEntity('Contact', ['lastName' => 'SourceWithOpp']);
        $c4 = $this->entityManager->createEntity('Contact', ['lastName' => 'SourceWithTeam']);

        $note = $this->entityManager->createEntity('Note', [
            'type' => 'Post',
            'post' => 'Private stream note',
            'parentType' => 'Contact',
            'parentId' => $c2->getId(),
        ]);

        $opp = $this->entityManager->createEntity('Opportunity', ['name' => 'Secret Opp']);
        $this->entityManager->getRDBRepository('Contact')->getRelation($c3, 'opportunities')->relate($opp);

        $team = $this->entityManager->createEntity('Team', ['name' => 'Executive Team']);
        $this->entityManager->getRDBRepository('Contact')->getRelation($c4, 'teams')->relate($team);

        $sendMerge = function (string $targetId, array $sourceIds): void {
            $request = $this->createRequest(
                'POST',
                [],
                ['Content-Type' => 'application/json'],
                json_encode([
                    'entityType' => 'Contact',
                    'action' => 'merge',
                    'id' => $targetId,
                    'data' => (object) [
                        'attributes' => (object) [],
                        'sourceIdList' => $sourceIds,
                    ],
                ])
            );

            $this->action->process($request);
        };

        // 1. Self-merge throws BadRequest and never deletes target.
        $selfThrew = false;
        try {
            $sendMerge($c1->getId(), [$c1->getId()]);
        } catch (\Espo\Core\Exceptions\BadRequest) {
            $selfThrew = true;
        }
        $this->assertTrue($selfThrew);
        $this->assertNotNull($this->entityManager->getEntityById('Contact', $c1->getId()));

        // 2. Source with Note while Contact.stream=no throws Forbidden; Note & source remain untouched.
        $noteThrew = false;
        try {
            $sendMerge($c1->getId(), [$c2->getId()]);
        } catch (Forbidden) {
            $noteThrew = true;
        }
        $this->assertTrue($noteThrew);
        $this->assertSame($c2->getId(), $this->entityManager->getEntityById('Note', $note->getId())?->get('parentId'));
        $this->assertNotNull($this->entityManager->getEntityById('Contact', $c2->getId()));

        // 3. Source with unauthorized Opportunity throws Forbidden; Opportunity not linked & source intact.
        $oppThrew = false;
        try {
            $sendMerge($c1->getId(), [$c3->getId()]);
        } catch (Forbidden) {
            $oppThrew = true;
        }
        $this->assertTrue($oppThrew);
        $this->assertSame(0, $this->entityManager->getRDBRepository('Contact')->getRelation($c1, 'opportunities')->count());
        $this->assertNotNull($this->entityManager->getEntityById('Contact', $c3->getId()));

        // 4. Source with unauthorized Team while assignmentPermission=no throws Forbidden; Team not added & source intact.
        $teamThrew = false;
        try {
            $sendMerge($c1->getId(), [$c4->getId()]);
        } catch (Forbidden) {
            $teamThrew = true;
        }
        $this->assertTrue($teamThrew);
        $this->assertSame(0, $this->entityManager->getRDBRepository('Contact')->getRelation($c1, 'teams')->count());
        $this->assertNotNull($this->entityManager->getEntityById('Contact', $c4->getId()));
    }

    public function testActionMergeAccountWithMeetingAndContactWithTaskAndMeetingUsersAcl(): void
    {
        // 1. Admin merging two Accounts where source Account has a Meeting & Task (entityDefs-only readOnly
        //    derived belongsTo fields Meeting.account / Task.account) MUST succeed and reparent both.
        $this->init();

        $acc1 = $this->entityManager->createEntity('Account', ['name' => 'Target Acc']);
        $acc2 = $this->entityManager->createEntity('Account', ['name' => 'Source Acc']);

        $meeting = $this->entityManager->createEntity('Meeting', [
            'name' => 'Acc2 Meeting',
            'parentType' => 'Account',
            'parentId' => $acc2->getId(),
            'dateStart' => '2026-12-10 10:00:00',
            'dateEnd' => '2026-12-10 11:00:00',
        ]);
        $accTask = $this->entityManager->createEntity('Task', [
            'name' => 'Acc2 Task',
            'parentType' => 'Account',
            'parentId' => $acc2->getId(),
        ]);

        $this->merger->process(new Params('Account', $acc1->getId()), [$acc2->getId()], (object) ['name' => 'Target Acc']);

        $this->assertNull($this->entityManager->getEntityById('Account', $acc2->getId()));
        $reloadedMeeting = $this->entityManager->getEntityById('Meeting', $meeting->getId());
        $reloadedAccTask = $this->entityManager->getEntityById('Task', $accTask->getId());
        $this->assertSame($acc1->getId(), $reloadedMeeting?->get('accountId'));
        $this->assertSame($acc1->getId(), $reloadedMeeting?->get('parentId'));
        $this->assertSame($acc1->getId(), $reloadedAccTask?->get('accountId'));
        $this->assertSame($acc1->getId(), $reloadedAccTask?->get('parentId'));

        // 2. Non-admin merging two Contacts where source Contact has a Task (Task.contact entityDefs-only readOnly)
        //    MUST succeed, while Meeting.users merge with assignmentPermission=no MUST throw Forbidden.
        $otherUser = $this->createUser('merge-other', []);

        $this->createUser('merge-activity-user', [
            'assignmentPermission' => 'no',
            'data' => [
                'Contact' => ['read' => 'all', 'edit' => 'all', 'delete' => 'all', 'stream' => 'all'],
                'Task' => ['read' => 'all', 'edit' => 'all'],
                'Meeting' => ['read' => 'all', 'edit' => 'all', 'delete' => 'all', 'stream' => 'all'],
                'User' => ['read' => 'all'],
            ],
        ]);
        $this->authenticate('merge-activity-user');
        $this->init();

        $ct1 = $this->entityManager->createEntity('Contact', ['lastName' => 'CtTarget']);
        $ct2 = $this->entityManager->createEntity('Contact', ['lastName' => 'CtSource']);
        $ctTask = $this->entityManager->createEntity('Task', [
            'name' => 'Ct2 Task',
            'parentType' => 'Contact',
            'parentId' => $ct2->getId(),
        ]);

        $this->merger->process(new Params('Contact', $ct1->getId()), [$ct2->getId()], (object) ['lastName' => 'CtTarget']);

        $this->assertNull($this->entityManager->getEntityById('Contact', $ct2->getId()));
        $reloadedCtTask = $this->entityManager->getEntityById('Task', $ctTask->getId());
        $this->assertSame($ct1->getId(), $reloadedCtTask?->get('contactId'));
        $this->assertSame($ct1->getId(), $reloadedCtTask?->get('parentId'));

        $m1 = $this->entityManager->createEntity('Meeting', [
            'name' => 'Target Meeting',
            'dateStart' => '2026-12-11 10:00:00',
            'dateEnd' => '2026-12-11 11:00:00',
        ]);
        $m2 = $this->entityManager->createEntity('Meeting', [
            'name' => 'Source Meeting',
            'dateStart' => '2026-12-11 12:00:00',
            'dateEnd' => '2026-12-11 13:00:00',
        ]);
        $this->entityManager->getRDBRepository('Meeting')->getRelation($m2, 'users')->relate($otherUser);

        $threwMeetingUsers = false;
        try {
            $this->merger->process(new Params('Meeting', $m1->getId()), [$m2->getId()], (object) []);
        } catch (Forbidden) {
            $threwMeetingUsers = true;
        }
        $this->assertTrue($threwMeetingUsers, 'Merging Meeting with unauthorized attendee user must throw Forbidden.');
        $this->assertNotNull($this->entityManager->getEntityById('Meeting', $m2->getId()));
        $this->assertFalse(
            $this->entityManager->getRDBRepository('Meeting')->getRelation($m1, 'users')->isRelated($otherUser)
        );
    }
}
