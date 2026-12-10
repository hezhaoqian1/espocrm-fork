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
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Tools\Notification\GroupAllService as NotificationGroupAllService;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\RecordService;
use Espo\Tools\Stream\RecordService\NoteHelper;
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
