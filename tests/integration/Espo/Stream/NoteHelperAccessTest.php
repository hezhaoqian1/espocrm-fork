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

namespace tests\integration\Espo\Stream;

use Espo\Core\Acl\Table;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Core\Record\ReadParams;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\Entities\Task;
use Espo\Tools\Notification\GroupAllService as NotificationGroupAllService;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\GlobalRecordService;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\Service as StreamService;
use Espo\Tools\Stream\UserRecordService;
use stdClass;
use tests\integration\Core\BaseTestCase;

class NoteHelperAccessTest extends BaseTestCase
{
    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testContactReadOwnSeesOnlyAccessibleNameAndClearsStale(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createUser('own-reader', [
            Role::FIELD_DATA => [
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $otherUser = $this->createUser('other-owner');

        $ownContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Alice',
            'lastName' => 'Accessible',
            'assignedUserId' => $user->getId(),
        ]);

        $secretContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Bob',
            'lastName' => 'Confidential',
            'assignedUserId' => $otherUser->getId(),
        ]);

        $opportunity = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Deal 1',
        ]);

        $note = $this->createContactsUpdateNote(
            $opportunity,
            [$ownContact->getId(), $secretContact->getId()],
            (object) [
                $ownContact->getId() => 'Stale Alice',
                $secretContact->getId() => 'Stale Confidential',
            ]
        );

        // Direct NoteHelper::prepare() with explicit user.
        $fetchedUser = $em->getRDBRepositoryByClass(User::class)->getById($user->getId());
        $this->assertNotNull($fetchedUser);

        $fetchedNote = $em->getRDBRepositoryByClass(Note::class)->getById($note->getId());
        $this->assertNotNull($fetchedNote);

        $noteHelper = $this->getInjectableFactory()->create(NoteHelper::class);
        $noteHelper->prepare($fetchedNote, $fetchedUser);

        $directNames = $fetchedNote->getData()->attributes->was->contactsNames ?? null;
        $this->assertInstanceOf(stdClass::class, $directNames);
        $this->assertEquals(
            (object) [$ownContact->getId() => 'Alice Accessible'],
            $directNames
        );
        $this->assertFalse(property_exists($directNames, $secretContact->getId()));

        // End-to-end RecordService::find() as restricted user.
        $this->auth(userName: 'own-reader');
        $this->reCreateApplication(reuse: true);

        $service = $this->getInjectableFactory()->create(RecordService::class);
        $collection = $service->find(Opportunity::ENTITY_TYPE, $opportunity->getId(), SearchParams::create())
            ->getCollection();

        $foundNote = $this->findNoteById($collection, $note->getId());
        $this->assertNotNull($foundNote);

        $streamNames = $foundNote->getData()->attributes->was->contactsNames ?? null;
        $this->assertEquals(
            (object) [$ownContact->getId() => 'Alice Accessible'],
            $streamNames
        );

        // Became linkMultiple names must also be ACL-filtered (never leak secretContact).
        $streamBecameNames = $foundNote->getData()->attributes->became->contactsNames ?? null;
        $this->assertEquals(
            (object) [$ownContact->getId() => 'Alice Accessible'],
            $streamBecameNames
        );
        $this->assertFalse(property_exists($streamBecameNames, $secretContact->getId()));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testContactReadNoReturnsEmptyNames(): void
    {
        $em = $this->getEntityManager();

        $this->createUser('no-contact-reader', [
            Role::FIELD_DATA => [
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                ],
            ],
        ]);

        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Hidden',
            'lastName' => 'Person',
        ]);

        $opportunity = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Deal 2',
        ]);

        $note = $this->createContactsUpdateNote(
            $opportunity,
            [$contact->getId()],
            (object) [$contact->getId() => 'Stale Hidden Person']
        );

        $this->auth(userName: 'no-contact-reader');
        $this->reCreateApplication(reuse: true);

        $service = $this->getInjectableFactory()->create(RecordService::class);
        $collection = $service->find(Opportunity::ENTITY_TYPE, $opportunity->getId(), SearchParams::create())
            ->getCollection();

        $foundNote = $this->findNoteById($collection, $note->getId());
        $this->assertNotNull($foundNote);
        $this->assertEquals((object) [], $foundNote->getData()->attributes->was->contactsNames ?? null);
        $this->assertEquals((object) [], $foundNote->getData()->attributes->became->contactsNames ?? null);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testForbiddenForeignNameAttributeReturnsEmptyNames(): void
    {
        $em = $this->getEntityManager();

        $this->createUser('no-contact-name-reader', [
            Role::FIELD_DATA => [
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Contact::ENTITY_TYPE => [
                    Field::NAME => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $contact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Masked',
            'lastName' => 'Identity',
        ]);

        $opportunity = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Deal 3',
        ]);

        $note = $this->createContactsUpdateNote(
            $opportunity,
            [$contact->getId()],
            (object) [$contact->getId() => 'Stale Masked Identity']
        );

        $this->auth(userName: 'no-contact-name-reader');
        $this->reCreateApplication(reuse: true);

        $service = $this->getInjectableFactory()->create(RecordService::class);
        $collection = $service->find(Opportunity::ENTITY_TYPE, $opportunity->getId(), SearchParams::create())
            ->getCollection();

        $foundNote = $this->findNoteById($collection, $note->getId());
        $this->assertNotNull($foundNote);
        $this->assertEquals((object) [], $foundNote->getData()->attributes->was->contactsNames ?? null);
        $this->assertEquals((object) [], $foundNote->getData()->attributes->became->contactsNames ?? null);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testAccountTeamsUpdateRespectsTeamReadAcl(): void
    {
        $em = $this->getEntityManager();

        $myTeam = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Team Alpha']);
        $otherTeam = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Secret Team Beta']);

        $this->createUser([
            'userName' => 'team-reader',
            'teamsIds' => [$myTeam->getId()],
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Team::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                ],
            ],
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Acme Corp']);

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $note->setParent($account);
        $note->setType(Note::TYPE_UPDATE);
        $note->setData((object) [
            'fields' => [Field::TEAMS],
            'attributes' => (object) [
                'was' => (object) [
                    'teamsIds' => [$myTeam->getId(), $otherTeam->getId()],
                    'teamsNames' => (object) [
                        $myTeam->getId() => 'Stale Alpha',
                        $otherTeam->getId() => 'Stale Secret Beta',
                    ],
                ],
                'became' => (object) [
                    'teamsIds' => [$myTeam->getId(), $otherTeam->getId()],
                    'teamsNames' => (object) [
                        $myTeam->getId() => 'Stale Alpha',
                        $otherTeam->getId() => 'Stale Secret Beta',
                    ],
                ],
            ],
        ]);
        $em->saveEntity($note);

        $this->auth(userName: 'team-reader');
        $this->reCreateApplication(reuse: true);

        $service = $this->getInjectableFactory()->create(RecordService::class);
        $collection = $service->find(Account::ENTITY_TYPE, $account->getId(), SearchParams::create())
            ->getCollection();

        $foundNote = $this->findNoteById($collection, $note->getId());
        $this->assertNotNull($foundNote);
        $this->assertEquals(
            (object) [$myTeam->getId() => 'Team Alpha'],
            $foundNote->getData()->attributes->was->teamsNames ?? null
        );
        $this->assertEquals(
            (object) [$myTeam->getId() => 'Team Alpha'],
            $foundNote->getData()->attributes->became->teamsNames ?? null
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPortalUserSeesOnlyPortalAccessibleNames(): void
    {
        $em = $this->getEntityManager();

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Customer Portal']);
        $account = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Portal Account']);

        $portalContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Portal',
            'lastName' => 'Allowed',
            'accountId' => $account->getId(),
        ]);

        $otherContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Private',
            'lastName' => 'Denied',
        ]);

        $portalUser = $this->createUser([
            'userName' => 'portal-stream-user',
            'portalsIds' => [$portal->getId()],
            'contactId' => $portalContact->getId(),
            'accountsIds' => [$account->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_CONTACT,
                ],
            ],
        ], isPortal: true);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Portal Case',
            'accountId' => $account->getId(),
        ], [SaveOption::CREATED_BY_ID => $portalUser->getId(), SaveOption::SILENT => true]);

        $note = $this->createContactsUpdateNote(
            $case,
            [$portalContact->getId(), $otherContact->getId()],
            (object) [
                $portalContact->getId() => 'Stale Portal',
                $otherContact->getId() => 'Stale Private Denied',
            ]
        );

        // Direct NoteHelper::prepare() with explicit portal user from non-portal app.
        $fetchedPortalUser = $em->getRDBRepositoryByClass(User::class)->getById($portalUser->getId());
        $this->assertNotNull($fetchedPortalUser);

        $fetchedNote = $em->getRDBRepositoryByClass(Note::class)->getById($note->getId());
        $this->assertNotNull($fetchedNote);

        $noteHelper = $this->getInjectableFactory()->create(NoteHelper::class);
        $noteHelper->prepare($fetchedNote, $fetchedPortalUser);

        $this->assertEquals(
            (object) [$portalContact->getId() => 'Portal Allowed'],
            $fetchedNote->getData()->attributes->was->contactsNames ?? null
        );

        // End-to-end RecordService::find() inside portal app context.
        $this->auth(
            userName: 'portal-stream-user',
            portalId: $portal->getId(),
        );

        $app = $this->createApplication(
            portalId: $portal->getId(),
            reuse: true,
        );

        $this->setApplication($app);

        $service = $this->getInjectableFactory()->create(RecordService::class);
        $collection = $service->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())
            ->getCollection();

        $foundNote = $this->findNoteById($collection, $note->getId());
        $this->assertNotNull($foundNote);
        $this->assertEquals(
            (object) [$portalContact->getId() => 'Portal Allowed'],
            $foundNote->getData()->attributes->was->contactsNames ?? null
        );
        $this->assertEquals(
            (object) [$portalContact->getId() => 'Portal Allowed'],
            $foundNote->getData()->attributes->became->contactsNames ?? null
        );

        // Direct GET /Note/:id inside portal app context must also scrub was & became names
        $portalNoteService = $this->getContainer()->getByClass(RecordServiceContainer::class)->get(Note::ENTITY_TYPE);
        /** @var Note $portalDirectNote */
        $portalDirectNote = $portalNoteService->read($note->getId(), ReadParams::create())->getEntity();
        $this->assertEquals(
            (object) [$portalContact->getId() => 'Portal Allowed'],
            $portalDirectNote->getData()->attributes->was->contactsNames ?? null
        );
        $this->assertEquals(
            (object) [$portalContact->getId() => 'Portal Allowed'],
            $portalDirectNote->getData()->attributes->became->contactsNames ?? null
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testAuthorizedUserAndAdminSeeAllNames(): void
    {
        $em = $this->getEntityManager();

        $this->createUser('full-reader', [
            Role::FIELD_DATA => [
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $contact1 = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'First',
            'lastName' => 'Contact',
        ]);

        $contact2 = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Second',
            'lastName' => 'Contact',
        ]);

        $opportunity = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Deal All',
        ]);

        $note = $this->createContactsUpdateNote(
            $opportunity,
            [$contact1->getId(), $contact2->getId()],
            (object) []
        );

        $expectedNames = (object) [
            $contact1->getId() => 'First Contact',
            $contact2->getId() => 'Second Contact',
        ];

        // Admin sees all names.
        $adminService = $this->getInjectableFactory()->create(RecordService::class);
        $adminCollection = $adminService->find(Opportunity::ENTITY_TYPE, $opportunity->getId(), SearchParams::create())
            ->getCollection();

        $adminNote = $this->findNoteById($adminCollection, $note->getId());
        $this->assertNotNull($adminNote);
        $this->assertEquals($expectedNames, $adminNote->getData()->attributes->was->contactsNames ?? null);
        $this->assertEquals($expectedNames, $adminNote->getData()->attributes->became->contactsNames ?? null);

        // Authorized regular user sees all names.
        $this->auth(userName: 'full-reader');
        $this->reCreateApplication(reuse: true);

        $userService = $this->getInjectableFactory()->create(RecordService::class);
        $userCollection = $userService->find(Opportunity::ENTITY_TYPE, $opportunity->getId(), SearchParams::create())
            ->getCollection();

        $userNote = $this->findNoteById($userCollection, $note->getId());
        $this->assertNotNull($userNote);
        $this->assertEquals($expectedNames, $userNote->getData()->attributes->was->contactsNames ?? null);
        $this->assertEquals($expectedNames, $userNote->getData()->attributes->became->contactsNames ?? null);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testDirectNoteReadAndNotificationEndpointsScrubLinkMultipleNames(): void
    {
        $em = $this->getEntityManager();

        $user = $this->createUser('direct-note-reader', [
            Role::FIELD_DATA => [
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $otherUser = $this->createUser('direct-note-other');

        $ownContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Visible',
            'lastName' => 'Contact',
            'assignedUserId' => $user->getId(),
        ]);

        $secretContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Hidden',
            'lastName' => 'Contact',
            'assignedUserId' => $otherUser->getId(),
        ]);

        $opportunity = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Direct Read Deal',
        ]);

        $note = $this->createContactsUpdateNote(
            $opportunity,
            [$ownContact->getId(), $secretContact->getId()],
            (object) [
                $ownContact->getId() => 'Stale Visible',
                $secretContact->getId() => 'Stale Hidden',
            ]
        );

        $em->createEntity(Notification::ENTITY_TYPE, [
            'type' => Notification::TYPE_NOTE,
            'userId' => $user->getId(),
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => $note->getId(),
            'relatedParentType' => Opportunity::ENTITY_TYPE,
            'relatedParentId' => $opportunity->getId(),
            'read' => false,
        ]);

        $this->auth(userName: 'direct-note-reader');
        $this->reCreateApplication(reuse: true);

        // 1. Direct GET /Note/:id (RecordService::read -> Note\OutputFilter -> NoteAccessControl -> NoteHelper)
        $noteService = $this->getContainer()->getByClass(RecordServiceContainer::class)->get(Note::ENTITY_TYPE);
        /** @var Note $directNote */
        $directNote = $noteService->read($note->getId(), ReadParams::create())->getEntity();
        $expected = (object) [$ownContact->getId() => 'Visible Contact'];
        $this->assertEquals($expected, $directNote->getData()->attributes->was->contactsNames ?? null);
        $this->assertEquals($expected, $directNote->getData()->attributes->became->contactsNames ?? null);

        // 2a. Grouped Notification endpoint (default in EspoCRM: GroupAllService::get -> NoteAccessControl -> NoteHelper)
        $groupAllService = $this->getInjectableFactory()->create(NotificationGroupAllService::class);
        $groupedNotifs = $groupAllService->get(
            Notification::GROUP_TYPE_RECORD,
            Notification::GROUP_TYPE_RECORD . '_' . Opportunity::ENTITY_TYPE . '_' . $opportunity->getId(),
            SearchParams::create()->withMaxSize(20)
        );

        $foundGroupedNoteData = null;
        foreach ($groupedNotifs->getCollection() as $notif) {
            if ($notif->get('relatedId') === $note->getId()) {
                $foundGroupedNoteData = $notif->get('noteData');
                break;
            }
        }

        $this->assertNotNull($foundGroupedNoteData);
        $this->assertEquals($expected, $foundGroupedNoteData->data->attributes->was->contactsNames ?? null);
        $this->assertEquals($expected, $foundGroupedNoteData->data->attributes->became->contactsNames ?? null);

        // 2b. Flat Notification endpoint (notificationGrouping=false: Notification\RecordService::get -> NoteAccessControl -> NoteHelper)
        $prefs = $em->getEntityById(Preferences::ENTITY_TYPE, $user->getId());
        if ($prefs !== null) {
            $prefs->set('notificationGrouping', false);
            $em->saveEntity($prefs);
        }

        $this->reCreateApplication(reuse: true);
        $notifService = $this->getInjectableFactory()->create(NotificationRecordService::class);
        $currentUser = $this->getContainer()->getByClass(User::class);
        $notifs = $notifService->get($currentUser, SearchParams::create()->withMaxSize(20));

        $foundNoteData = null;
        foreach ($notifs->getCollection() as $notif) {
            if ($notif->get('relatedId') === $note->getId()) {
                $foundNoteData = $notif->get('noteData');
                break;
            }
        }

        $this->assertNotNull($foundNoteData);
        $this->assertEquals($expected, $foundNoteData->data->attributes->was->contactsNames ?? null);
        $this->assertEquals($expected, $foundNoteData->data->attributes->became->contactsNames ?? null);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSoftDeletedContactBecameNamePreservedForAuthorizedAndHiddenForUnauthorized(): void
    {
        $em = $this->getEntityManager();

        $this->createUser([
            'userName' => 'softdel-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $ownReader = $this->createUser('softdel-own-reader', [
            Role::FIELD_DATA => [
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $this->createUser('softdel-all-reader', [
            Role::FIELD_DATA => [
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $otherOwner = $this->createUser('softdel-other-owner');

        $ownContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Alice',
            'lastName' => 'SoftDeletedOwn',
            'assignedUserId' => $ownReader->getId(),
        ]);

        $secretContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Bob',
            'lastName' => 'SoftDeletedSecret',
            'assignedUserId' => $otherOwner->getId(),
        ]);

        $purgedContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Charlie',
            'lastName' => 'HardDeleted',
            'assignedUserId' => $otherOwner->getId(),
        ]);

        $opportunity = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'SoftDel Deal',
        ]);

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $note->setParent($opportunity);
        $note->setType(Note::TYPE_UPDATE);
        $note->setData((object) [
            'fields' => ['contacts'],
            'attributes' => (object) [
                'was' => (object) [
                    'contactsIds' => [],
                ],
                'became' => (object) [
                    'contactsIds' => [$ownContact->getId(), $secretContact->getId(), $purgedContact->getId()],
                    'contactsNames' => (object) [
                        $ownContact->getId() => 'Alice SoftDeletedOwn',
                        $secretContact->getId() => 'Bob SoftDeletedSecret',
                        $purgedContact->getId() => 'Charlie HardDeleted',
                    ],
                ],
            ],
        ]);
        $em->saveEntity($note);

        // Soft-delete ownContact & secretContact; hard-delete purgedContact.
        $em->removeEntity($ownContact);
        $em->removeEntity($secretContact);
        $em->getRDBRepositoryByClass(Contact::class)->deleteFromDb($purgedContact->getId());

        // 1. Admin preserves both soft-deleted names AND hard-deleted persisted snapshot.
        $this->auth(userName: 'softdel-admin');
        $this->reCreateApplication(reuse: true);
        $adminService = $this->getInjectableFactory()->create(RecordService::class);
        $adminNote = $this->findNoteById(
            $adminService->find(Opportunity::ENTITY_TYPE, $opportunity->getId(), SearchParams::create())->getCollection(),
            $note->getId()
        );
        $this->assertNotNull($adminNote);
        $this->assertEquals(
            (object) [
                $ownContact->getId() => 'Alice SoftDeletedOwn',
                $secretContact->getId() => 'Bob SoftDeletedSecret',
                $purgedContact->getId() => 'Charlie HardDeleted',
            ],
            $adminNote->getData()->attributes->became->contactsNames ?? null
        );

        // 2. Non-admin read=ALL preserves both soft-deleted contacts, fails closed on hard-deleted.
        $this->auth(userName: 'softdel-all-reader');
        $this->reCreateApplication(reuse: true);
        $allService = $this->getInjectableFactory()->create(RecordService::class);
        $allNote = $this->findNoteById(
            $allService->find(Opportunity::ENTITY_TYPE, $opportunity->getId(), SearchParams::create())->getCollection(),
            $note->getId()
        );
        $this->assertNotNull($allNote);
        $allBecameNames = $allNote->getData()->attributes->became->contactsNames ?? null;
        $this->assertEquals(
            (object) [
                $ownContact->getId() => 'Alice SoftDeletedOwn',
                $secretContact->getId() => 'Bob SoftDeletedSecret',
            ],
            $allBecameNames
        );
        $this->assertFalse(property_exists($allBecameNames, $purgedContact->getId()));

        // 3. Non-admin read=OWN sees ONLY soft-deleted ownContact; secretContact & purgedContact stay hidden.
        $this->auth(userName: 'softdel-own-reader');
        $this->reCreateApplication(reuse: true);
        $ownService = $this->getInjectableFactory()->create(RecordService::class);
        $ownNote = $this->findNoteById(
            $ownService->find(Opportunity::ENTITY_TYPE, $opportunity->getId(), SearchParams::create())->getCollection(),
            $note->getId()
        );
        $this->assertNotNull($ownNote);
        $ownBecameNames = $ownNote->getData()->attributes->became->contactsNames ?? null;
        $this->assertEquals(
            (object) [
                $ownContact->getId() => 'Alice SoftDeletedOwn',
            ],
            $ownBecameNames
        );
        $this->assertFalse(property_exists($ownBecameNames, $secretContact->getId()));
        $this->assertFalse(property_exists($ownBecameNames, $purgedContact->getId()));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testNoteAccessControlHandlesInactivePortalAndMalformedDataWithoutCrash(): void
    {
        $em = $this->getEntityManager();

        $inactivePortal = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'Inactive Portal NoteAcl',
            'isActive' => false,
        ]);

        $portalUser = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'inactive-portal-note-acl',
            'lastName' => 'Inactive Portal',
            'type' => User::TYPE_PORTAL,
            'portalsIds' => [$inactivePortal->getId()],
        ]);
        $fetchedPortalUser = $em->getRDBRepositoryByClass(User::class)->getById($portalUser->getId());
        $this->assertNotNull($fetchedPortalUser);

        $opportunity = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Portal NoteAcl Deal',
        ]);

        $updateNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $updateNote->setParent($opportunity);
        $updateNote->setType(Note::TYPE_UPDATE);
        $updateNote->setData((object) [
            'fields' => ['stage', 'contacts'],
            'attributes' => (object) [
                'was' => (object) ['stage' => 'Prospecting', 'contactsNames' => (object) ['c1' => 'Secret']],
                'became' => (object) ['stage' => 'Closed Won', 'contactsNames' => (object) ['c1' => 'Secret']],
            ],
            'value' => 'Closed Won',
        ]);

        $createNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $createNote->setParent($opportunity);
        $createNote->setType(Note::TYPE_CREATE);
        $createNote->setData((object) [
            'statusField' => 'stage',
            'statusValue' => 'Prospecting',
            'statusStyle' => 'primary',
        ]);

        $noteAccessControl = $this->getInjectableFactory()->create(NoteAccessControl::class);
        $noteAccessControl->applyCollection([$updateNote, $createNote], $fetchedPortalUser);

        $this->assertSame([], $updateNote->getData()->fields);
        $this->assertEquals((object) [], $updateNote->getData()->attributes->was);
        $this->assertEquals((object) [], $updateNote->getData()->attributes->became);
        $this->assertFalse(property_exists($updateNote->getData(), 'value'));
        $this->assertNull($createNote->getData()->statusValue);
        $this->assertNull($createNote->getData()->statusStyle);

        // Malformed note.data for a normal user must not throw TypeError / Error.
        $normalUser = $this->createUser('malformed-note-reader', [
            Role::FIELD_DATA => [
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);
        $fetchedNormalUser = $em->getRDBRepositoryByClass(User::class)->getById($normalUser->getId());
        $this->assertNotNull($fetchedNormalUser);
        $malformedNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $malformedNote->setParent($opportunity);
        $malformedNote->setType(Note::TYPE_UPDATE);
        $malformedNote->setData((object) [
            'fields' => 'not-an-array',
            'attributes' => 'not-an-object',
        ]);

        $noteAccessControl->apply($malformedNote, $fetchedNormalUser);

        $this->assertSame([], $malformedNote->getData()->fields);
        $this->assertEquals((object) [], $malformedNote->getData()->attributes->was);
        $this->assertEquals((object) [], $malformedNote->getData()->attributes->became);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testGlobalAndUserStreamsHandleRealAuditedMeetingUpdateWithDistinctWasBecameAndUserLinkMultiple(): void
    {
        $em = $this->getEntityManager();

        $viewerTeam = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Meeting Viewer Team']);
        $otherTeam = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Meeting Secret Team']);

        $viewer = $this->createUser([
            'userName' => 'meeting-stream-viewer',
            'firstName' => 'Victor',
            'lastName' => 'Viewer',
            'teamsIds' => [$viewerTeam->getId()],
        ], [
            Role::FIELD_DATA => [
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                ],
                'GlobalStream' => true,
            ],
            'userPermission' => Table::LEVEL_TEAM,
        ]);

        $colleague = $this->createUser([
            'userName' => 'meeting-colleague',
            'firstName' => 'Clara',
            'lastName' => 'Colleague',
            'teamsIds' => [$viewerTeam->getId()],
        ]);

        $secretUser = $this->createUser([
            'userName' => 'meeting-secret-user',
            'firstName' => 'Sam',
            'lastName' => 'SecretUser',
            'teamsIds' => [$otherTeam->getId()],
        ]);

        $contact1 = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Own',
            'lastName' => 'WasContact',
            'assignedUserId' => $viewer->getId(),
        ]);
        $contact2 = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Secret',
            'lastName' => 'MiddleContact',
            'assignedUserId' => $secretUser->getId(),
        ]);
        $contact3 = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Own',
            'lastName' => 'BecameContact',
            'assignedUserId' => $viewer->getId(),
        ]);

        // Create real Meeting with initial contacts [contact1, contact2] and users [viewer, secretUser].
        $meeting = $em->createEntity(Meeting::ENTITY_TYPE, [
            Field::NAME => 'Real Audited Meeting',
            'dateStart' => '2026-12-10 10:00:00',
            'dateEnd' => '2026-12-10 11:00:00',
            'contactsIds' => [$contact1->getId(), $contact2->getId()],
            'usersIds' => [$viewer->getId(), $secretUser->getId()],
        ]);

        // Fetch fresh, load linkMultiple fields, then update to distinct became sets so Stream\Service::handleAudited() creates a real Update note.
        $fetchedMeeting = $em->getEntityById(Meeting::ENTITY_TYPE, $meeting->getId());
        $this->assertNotNull($fetchedMeeting);
        $fetchedMeeting->loadLinkMultipleField('contacts');
        $fetchedMeeting->loadLinkMultipleField('users');

        $fetchedMeeting->set([
            'contactsIds' => [$contact2->getId(), $contact3->getId()],
            'contactsNames' => (object) [
                $contact2->getId() => 'Secret MiddleContact',
                $contact3->getId() => 'Own BecameContact',
            ],
            'usersIds' => [$viewer->getId(), $colleague->getId()],
            'usersNames' => (object) [
                $viewer->getId() => 'Victor Viewer',
                $colleague->getId() => 'Clara Colleague',
            ],
        ]);
        $em->saveEntity($fetchedMeeting, [SaveOption::MODIFIED_BY_ID => $viewer->getId()]);

        // Subscribe viewer to Meeting so UserRecordService::find() includes it.
        $streamService = $this->getInjectableFactory()->create(StreamService::class);
        $streamService->followEntity($fetchedMeeting, $viewer->getId());

        // Verify a real audited TYPE_UPDATE note was persisted by handleAudited().
        $realNote = $em->getRDBRepositoryByClass(Note::class)
            ->where([
                'parentType' => Meeting::ENTITY_TYPE,
                'parentId' => $meeting->getId(),
                'type' => Note::TYPE_UPDATE,
            ])
            ->order('number', 'DESC')
            ->findOne();
        $this->assertNotNull($realNote);
        $this->assertContains('contacts', $realNote->getData()->fields ?? []);
        $this->assertContains('users', $realNote->getData()->fields ?? []);

        $this->auth(userName: 'meeting-stream-viewer');
        $this->reCreateApplication(reuse: true);

        $assertFilteredMeetingNote = function (?Note $found, string $source) use ($contact1, $contact2, $contact3, $viewer, $colleague, $secretUser): void {
            $this->assertNotNull($found, "Expected audited Meeting update note in {$source}");

            $was = $found->getData()->attributes->was ?? null;
            $became = $found->getData()->attributes->became ?? null;
            $this->assertInstanceOf(stdClass::class, $was);
            $this->assertInstanceOf(stdClass::class, $became);

            // Distinct was/became contacts: contact1 (was only), contact3 (became only), contact2 (denied in both).
            $this->assertEquals((object) [$contact1->getId() => 'Own WasContact'], $was->contactsNames ?? null, $source);
            $this->assertFalse(property_exists($was->contactsNames, $contact2->getId()), $source);
            $this->assertFalse(property_exists($was->contactsNames, $contact3->getId()), $source);

            $this->assertEquals((object) [$contact3->getId() => 'Own BecameContact'], $became->contactsNames ?? null, $source);
            $this->assertFalse(property_exists($became->contactsNames, $contact1->getId()), $source);
            $this->assertFalse(property_exists($became->contactsNames, $contact2->getId()), $source);

            // Distinct was/became users: viewer + colleague allowed, secretUser denied in was.
            $this->assertEquals((object) [$viewer->getId() => 'Victor Viewer'], $was->usersNames ?? null, $source);
            $this->assertFalse(property_exists($was->usersNames, $secretUser->getId()), $source);

            $this->assertEquals(
                (object) [
                    $viewer->getId() => 'Victor Viewer',
                    $colleague->getId() => 'Clara Colleague',
                ],
                $became->usersNames ?? null,
                $source
            );
            $this->assertFalse(property_exists($became->usersNames, $secretUser->getId()), $source);
        };

        // 1. GlobalRecordService::find()
        $globalService = $this->getInjectableFactory()->create(GlobalRecordService::class);
        $globalNote = $this->findNoteById(
            $globalService->find(SearchParams::create()->withMaxSize(20))->getCollection(),
            $realNote->getId()
        );
        $assertFilteredMeetingNote($globalNote, 'GlobalRecordService::find');

        // 2. UserRecordService::find()
        $userStreamService = $this->getInjectableFactory()->create(UserRecordService::class);
        $userStreamNote = $this->findNoteById(
            $userStreamService->find(null, SearchParams::create()->withMaxSize(20))->getCollection(),
            $realNote->getId()
        );
        $assertFilteredMeetingNote($userStreamNote, 'UserRecordService::find');

        // 3. UserRecordService::findOwn()
        $ownStreamNote = $this->findNoteById(
            $userStreamService->findOwn($viewer->getId(), SearchParams::create()->withMaxSize(20))->getCollection(),
            $realNote->getId()
        );
        $assertFilteredMeetingNote($ownStreamNote, 'UserRecordService::findOwn');
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testMandatoryUserFiltersEnforcedForAdminLiveSuperAdminAndNonAdminSoftDeletedApiUser(): void
    {
        $em = $this->getEntityManager();

        $regularAdmin = $this->createUser([
            'userName' => 'mandatory-regular-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $superAdmin = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'mandatory-super-admin',
            'firstName' => 'Hidden',
            'lastName' => 'SuperAdmin',
            'type' => User::TYPE_SUPER_ADMIN,
            'isActive' => true,
        ]);

        $apiUser = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'mandatory-api-user',
            'firstName' => 'Hidden',
            'lastName' => 'ApiUser',
            'type' => User::TYPE_API,
            'isActive' => true,
        ]);

        $regularReader = $this->createUser('mandatory-regular-reader', [
            Role::FIELD_DATA => [
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            'userPermission' => Table::LEVEL_ALL,
        ]);

        $meeting = $em->createEntity(Meeting::ENTITY_TYPE, [
            Field::NAME => 'Mandatory Filter Meeting',
            'dateStart' => '2026-12-10 12:00:00',
            'dateEnd' => '2026-12-10 13:00:00',
        ]);

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $note->setParent($meeting);
        $note->setType(Note::TYPE_UPDATE);
        $note->setData((object) [
            'fields' => ['users'],
            'attributes' => (object) [
                'was' => (object) ['usersIds' => []],
                'became' => (object) [
                    'usersIds' => [$superAdmin->getId(), $apiUser->getId()],
                    'usersNames' => (object) [
                        $superAdmin->getId() => 'Hidden SuperAdmin',
                        $apiUser->getId() => 'Hidden ApiUser',
                    ],
                ],
            ],
        ]);
        $em->saveEntity($note);

        // Soft-delete apiUser while keeping isActive = 1 (and keep superAdmin LIVE deleted = 0).
        $em->removeEntity($apiUser);

        // 1. Regular admin must NOT see live super-admin name (must not be mistaken for hard-deleted!).
        $this->auth(userName: 'mandatory-regular-admin');
        $this->reCreateApplication(reuse: true);
        $adminService = $this->getInjectableFactory()->create(RecordService::class);
        $adminNote = $this->findNoteById(
            $adminService->find(Meeting::ENTITY_TYPE, $meeting->getId(), SearchParams::create())->getCollection(),
            $note->getId()
        );
        $this->assertNotNull($adminNote);
        $adminBecameNames = $adminNote->getData()->attributes->became->usersNames ?? null;
        $this->assertInstanceOf(stdClass::class, $adminBecameNames);
        $this->assertFalse(property_exists($adminBecameNames, $superAdmin->getId()));
        $this->assertEquals($apiUser->get(Field::NAME), $adminBecameNames->{$apiUser->getId()} ?? null);

        // 2. Non-admin with User.read=ALL must NOT see soft-deleted active API user OR live super-admin!
        $this->auth(userName: 'mandatory-regular-reader');
        $this->reCreateApplication(reuse: true);
        $readerService = $this->getInjectableFactory()->create(RecordService::class);
        $readerNote = $this->findNoteById(
            $readerService->find(Meeting::ENTITY_TYPE, $meeting->getId(), SearchParams::create())->getCollection(),
            $note->getId()
        );
        $this->assertNotNull($readerNote);
        $readerBecameNames = $readerNote->getData()->attributes->became->usersNames ?? null;
        $this->assertInstanceOf(stdClass::class, $readerBecameNames);
        $this->assertFalse(property_exists($readerBecameNames, $superAdmin->getId()));
        $this->assertFalse(property_exists($readerBecameNames, $apiUser->getId()));
    }

    /**
     * Regression test for OnlyTeam and OnlyOwn (collaborators) SQL self-subquery `deleted = 0` contradiction:
     * soft-deleted became names MUST be preserved for Contact.read=team and Task.read=own/team collaborators,
     * while unauthorized soft-deleted records remain hidden.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSoftDeletedBecameNamesPreservedUnderTeamAndCollaboratorAcl(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'SoftDel Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'SoftDel Team B']);

        $teamReader = $this->createUser([
            'userName' => 'softdel-team-reader',
            'teamsIds' => [$teamA->getId()],
        ], [
            Role::FIELD_DATA => [
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Task::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                ],
            ],
        ]);

        $collabOwnReader = $this->createUser([
            'userName' => 'softdel-collab-own-reader',
            'teamsIds' => [$teamA->getId()],
        ], [
            Role::FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Task::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $outsider = $this->createUser([
            'userName' => 'softdel-outsider',
            'teamsIds' => [$teamB->getId()],
        ]);

        // 1. Contact.read = team: own contact + teammate contact in Team A, plus outsider contact in Team B.
        $ownContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Own',
            'lastName' => 'TeamAContact',
            'assignedUserId' => $teamReader->getId(),
            'teamsIds' => [$teamA->getId()],
        ]);
        $teamContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Mate',
            'lastName' => 'TeamAContact',
            'assignedUserId' => $collabOwnReader->getId(),
            'teamsIds' => [$teamA->getId()],
        ]);
        $outsiderContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Outsider',
            'lastName' => 'TeamBContact',
            'assignedUserId' => $outsider->getId(),
            'teamsIds' => [$teamB->getId()],
        ]);

        $opportunity = $em->createEntity(Opportunity::ENTITY_TYPE, [Field::NAME => 'Team SoftDel Deal']);
        $contactNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $contactNote->setParent($opportunity);
        $contactNote->setType(Note::TYPE_UPDATE);
        $contactNote->setData((object) [
            'fields' => ['contacts'],
            'attributes' => (object) [
                'was' => (object) ['contactsIds' => []],
                'became' => (object) [
                    'contactsIds' => [$ownContact->getId(), $teamContact->getId(), $outsiderContact->getId()],
                    'contactsNames' => (object) [
                        $ownContact->getId() => 'Own TeamAContact',
                        $teamContact->getId() => 'Mate TeamAContact',
                        $outsiderContact->getId() => 'Outsider TeamBContact',
                    ],
                ],
            ],
        ]);
        $em->saveEntity($contactNote);

        // 2. Task (has `collaborators` link, referenced via Email.tasks linkMultiple) under Task.read = own and Task.read = team.
        $emailParent = $em->createEntity(Email::ENTITY_TYPE, [
            Field::NAME => 'Collab SoftDel Email',
            'status' => Email::STATUS_ARCHIVED,
        ]);
        $collabTask = $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'Collab SoftDel Task',
            'assignedUserId' => $outsider->getId(),
            'collaboratorsIds' => [$collabOwnReader->getId()],
            'teamsIds' => [$teamA->getId()],
        ]);
        $otherTask = $em->createEntity(Task::ENTITY_TYPE, [
            Field::NAME => 'Secret TeamB Task',
            'assignedUserId' => $outsider->getId(),
            'teamsIds' => [$teamB->getId()],
        ]);

        $taskNoteData = (object) [
            'fields' => ['tasks'],
            'attributes' => (object) [
                'was' => (object) ['tasksIds' => []],
                'became' => (object) [
                    'tasksIds' => [$collabTask->getId(), $otherTask->getId()],
                    'tasksNames' => (object) [
                        $collabTask->getId() => 'Collab SoftDel Task',
                        $otherTask->getId() => 'Secret TeamB Task',
                    ],
                ],
            ],
        ];
        $taskNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $taskNote->setParent($emailParent);
        $taskNote->setType(Note::TYPE_UPDATE);
        $taskNote->setData($taskNoteData);
        $em->saveEntity($taskNote);

        // Soft-delete all referenced records.
        $em->removeEntity($ownContact);
        $em->removeEntity($teamContact);
        $em->removeEntity($outsiderContact);
        $em->removeEntity($collabTask);
        $em->removeEntity($otherTask);

        // Verify Contact.read = team AND Task.read = team preserve Team A records and hide Team B records.
        $this->auth(userName: 'softdel-team-reader');
        $this->reCreateApplication(reuse: true);
        $teamService = $this->getInjectableFactory()->create(RecordService::class);

        $foundContactNote = $this->findNoteById(
            $teamService->find(Opportunity::ENTITY_TYPE, $opportunity->getId(), SearchParams::create())->getCollection(),
            $contactNote->getId()
        );
        $this->assertNotNull($foundContactNote);
        $contactNames = $foundContactNote->getData()->attributes->became->contactsNames ?? null;
        $this->assertEquals(
            (object) [
                $ownContact->getId() => 'Own TeamAContact',
                $teamContact->getId() => 'Mate TeamAContact',
            ],
            $contactNames
        );
        $this->assertFalse(property_exists($contactNames, $outsiderContact->getId()));

        $teamNoteHelper = $this->getInjectableFactory()->create(NoteHelper::class);
        $fetchedTeamTaskNote = $this->getEntityManager()->getRDBRepositoryByClass(Note::class)->getById($taskNote->getId());
        $this->assertNotNull($fetchedTeamTaskNote);
        $teamNoteHelper->prepare($fetchedTeamTaskNote);
        $teamTaskNames = $fetchedTeamTaskNote->getData()->attributes->became->tasksNames ?? null;
        $this->assertEquals(
            (object) [
                $collabTask->getId() => 'Collab SoftDel Task',
            ],
            $teamTaskNames
        );
        $this->assertFalse(property_exists($teamTaskNames, $otherTask->getId()));

        // Verify Task.read = own preserves collaborator's soft-deleted Task and hides Team B Task.
        $this->auth(userName: 'softdel-collab-own-reader');
        $this->reCreateApplication(reuse: true);
        $ownNoteHelper = $this->getInjectableFactory()->create(NoteHelper::class);
        $fetchedOwnTaskNote = $this->getEntityManager()->getRDBRepositoryByClass(Note::class)->getById($taskNote->getId());
        $this->assertNotNull($fetchedOwnTaskNote);
        $ownNoteHelper->prepare($fetchedOwnTaskNote);
        $ownTaskNames = $fetchedOwnTaskNote->getData()->attributes->became->tasksNames ?? null;
        $this->assertEquals(
            (object) [
                $collabTask->getId() => 'Collab SoftDel Task',
            ],
            $ownTaskNames
        );
        $this->assertFalse(property_exists($ownTaskNames, $otherTask->getId()));
    }

    /**
     * @param string[] $contactIds
     */
    private function createContactsUpdateNote(
        Opportunity|CaseObj $parent,
        array $contactIds,
        stdClass $staleNames,
    ): Note {
        $em = $this->getEntityManager();

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $note->setParent($parent);
        $note->setType(Note::TYPE_UPDATE);
        $note->setData((object) [
            'fields' => ['contacts'],
            'attributes' => (object) [
                'was' => (object) [
                    'contactsIds' => $contactIds,
                    'contactsNames' => $staleNames,
                ],
                'became' => (object) [
                    'contactsIds' => $contactIds,
                    'contactsNames' => clone $staleNames,
                ],
            ],
        ]);
        $em->saveEntity($note);

        return $note;
    }

    /**
     * @param iterable<Note> $collection
     */
    private function findNoteById(iterable $collection, string $noteId): ?Note
    {
        foreach ($collection as $item) {
            if ($item->getId() === $noteId) {
                return $item;
            }
        }

        return null;
    }
}
