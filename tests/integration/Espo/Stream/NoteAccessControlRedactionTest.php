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
use Espo\Entities\Portal;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Tools\EntityManager\EntityManager as EntityManagerTool;
use Espo\Tools\Stream\GlobalRecordService;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService;
use Espo\Tools\Stream\Service as StreamService;
use Espo\Tools\Stream\UserRecordService;
use tests\integration\Core\BaseTestCase;

class NoteAccessControlRedactionTest extends BaseTestCase
{
    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testParentAndRelatedNameRedactedAcrossStreamsAndDirectNoteRead(): void
    {
        $em = $this->getEntityManager();
        $admin = $this->createUser([
            'userName' => 'redaction-pos-admin',
            'type' => User::TYPE_ADMIN,
        ]);

        $viewer = $this->createUser('name-redacted-viewer', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                GlobalRecordService::SCOPE_NAME => true,
            ],
            Role::FIELD_FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Field::NAME => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
                CaseObj::ENTITY_TYPE => [
                    Field::NAME => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
                Opportunity::ENTITY_TYPE => [
                    Field::NAME => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        // Viewer with Account.read = own (cannot read $account) to verify superParent entity-level ACL.
        $ownAccountViewer = $this->createUser('super-parent-own-viewer', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Secret Parent Account',
        ], [SaveOption::SILENT => true]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Secret Child Case',
            'accountId' => $account->getId(),
        ], [SaveOption::SILENT => true]);

        $opportunity = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Secret Related Deal',
            'accountId' => $account->getId(),
        ], [SaveOption::SILENT => true]);

        // Child note with parent = Case, superParent = Account, related = Opportunity
        // so RecordService::find(Account, $account) loads parentName non-vacuously.
        $note = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $note->setType(Note::TYPE_CREATE_RELATED);
        $note->setParent($case);
        $note->setSuperParent($account);
        $note->setRelated($opportunity);
        $note->setData((object) [
            'entityType' => Opportunity::ENTITY_TYPE,
            'entityId' => $opportunity->getId(),
            'entityName' => 'Secret Related Deal',
        ]);
        $em->saveEntity($note);

        $streamService = $this->getInjectableFactory()->create(StreamService::class);
        $streamService->followEntity($account, $admin->getId());
        $streamService->followEntity($account, $viewer->getId());
        $streamService->followEntity($case, $admin->getId());
        $streamService->followEntity($case, $viewer->getId());

        // Authenticate as the real admin user (not system user) for positive controls across all 4 endpoints.
        $this->auth(userName: 'redaction-pos-admin');
        $this->reCreateApplication(reuse: true);
        $em = $this->getEntityManager();
        $admin = $this->getContainer()->getByClass(User::class);

        // Admin positive controls across all 4 endpoints + superParentName.
        $adminRecordService = $this->getInjectableFactory()->create(RecordService::class);
        $adminRecordNote = $this->findNoteById(
            $adminRecordService->find(Account::ENTITY_TYPE, $account->getId(), SearchParams::create())->getCollection(),
            $note->getId()
        );
        $this->assertNotNull($adminRecordNote);
        $this->assertSame('Secret Child Case', $adminRecordNote->get('parentName'));
        $this->assertSame('Secret Related Deal', $adminRecordNote->get('relatedName'));
        $this->assertSame('Secret Related Deal', $adminRecordNote->getData()->entityName ?? null);

        $adminGlobalService = $this->getInjectableFactory()->create(GlobalRecordService::class);
        $adminGlobalNote = $this->findNoteById(
            $adminGlobalService->find(SearchParams::create()->withMaxSize(20))->getCollection(),
            $note->getId()
        );
        $this->assertNotNull($adminGlobalNote);
        $this->assertSame('Secret Child Case', $adminGlobalNote->get('parentName'));
        $this->assertSame('Secret Related Deal', $adminGlobalNote->get('relatedName'));

        $adminUserStreamService = $this->getInjectableFactory()->create(UserRecordService::class);
        $adminUserStreamNote = $this->findNoteById(
            $adminUserStreamService->find(null, SearchParams::create()->withMaxSize(20))->getCollection(),
            $note->getId()
        );
        $this->assertNotNull($adminUserStreamNote);
        $this->assertSame('Secret Child Case', $adminUserStreamNote->get('parentName'));
        $this->assertSame('Secret Related Deal', $adminUserStreamNote->get('relatedName'));

        $adminNoteRecordService = $this->getContainer()->getByClass(RecordServiceContainer::class)->get(Note::ENTITY_TYPE);
        /** @var Note $adminDirectNote */
        $adminDirectNote = $adminNoteRecordService->read($note->getId(), ReadParams::create())->getEntity();
        $this->assertSame('Secret Child Case', $adminDirectNote->get('parentName'));
        $this->assertSame('Secret Related Deal', $adminDirectNote->get('relatedName'));

        // superParentName positive control for admin, redacted by field ACL & entity-level Account.read = own.
        $noteAccessControl = $this->getInjectableFactory()->create(NoteAccessControl::class);

        $fetchedForAdmin = $em->getRDBRepositoryByClass(Note::class)->getById($note->getId());
        $this->assertNotNull($fetchedForAdmin);
        $fetchedForAdmin->loadParentNameField('superParent');
        $noteAccessControl->apply($fetchedForAdmin, $admin);
        $this->assertSame('Secret Parent Account', $fetchedForAdmin->get('superParentName'));

        $fetchedViewer = $em->getRDBRepositoryByClass(User::class)->getById($viewer->getId());
        $this->assertNotNull($fetchedViewer);
        $fetchedForFieldRedacted = $em->getRDBRepositoryByClass(Note::class)->getById($note->getId());
        $this->assertNotNull($fetchedForFieldRedacted);
        $fetchedForFieldRedacted->loadParentNameField('superParent');
        $noteAccessControl->apply($fetchedForFieldRedacted, $fetchedViewer);
        $this->assertNull($fetchedForFieldRedacted->get('superParentName'));

        $fetchedOwnAccountViewer = $em->getRDBRepositoryByClass(User::class)->getById($ownAccountViewer->getId());
        $this->assertNotNull($fetchedOwnAccountViewer);
        $fetchedForOwnAccount = $em->getRDBRepositoryByClass(Note::class)->getById($note->getId());
        $this->assertNotNull($fetchedForOwnAccount);
        $fetchedForOwnAccount->loadParentNameField('superParent');
        $noteAccessControl->apply($fetchedForOwnAccount, $fetchedOwnAccountViewer);
        $this->assertNull($fetchedForOwnAccount->get('superParentName'));

        // Restricted viewer across all 4 endpoints.
        $this->auth(userName: 'name-redacted-viewer');
        $this->reCreateApplication(reuse: true);

        // 1. Record stream
        $recordService = $this->getInjectableFactory()->create(RecordService::class);
        $recordNote = $this->findNoteById(
            $recordService->find(Account::ENTITY_TYPE, $account->getId(), SearchParams::create())->getCollection(),
            $note->getId()
        );
        $this->assertNotNull($recordNote);
        $this->assertNull($recordNote->get('parentName'));
        $this->assertNull($recordNote->get('relatedName'));
        $this->assertFalse(property_exists($recordNote->getData(), 'entityName'));

        // 2. Global stream
        $globalService = $this->getInjectableFactory()->create(GlobalRecordService::class);
        $globalNote = $this->findNoteById(
            $globalService->find(SearchParams::create()->withMaxSize(20))->getCollection(),
            $note->getId()
        );
        $this->assertNotNull($globalNote);
        $this->assertNull($globalNote->get('parentName'));
        $this->assertNull($globalNote->get('relatedName'));
        $this->assertFalse(property_exists($globalNote->getData(), 'entityName'));

        // 3. User stream
        $userStreamService = $this->getInjectableFactory()->create(UserRecordService::class);
        $userStreamNote = $this->findNoteById(
            $userStreamService->find(null, SearchParams::create()->withMaxSize(20))->getCollection(),
            $note->getId()
        );
        $this->assertNotNull($userStreamNote);
        $this->assertNull($userStreamNote->get('parentName'));
        $this->assertNull($userStreamNote->get('relatedName'));
        $this->assertFalse(property_exists($userStreamNote->getData(), 'entityName'));

        // 4. Direct GET /Note/:id
        $noteRecordService = $this->getContainer()->getByClass(RecordServiceContainer::class)->get(Note::ENTITY_TYPE);
        /** @var Note $directNote */
        $directNote = $noteRecordService->read($note->getId(), ReadParams::create())->getEntity();
        $this->assertNull($directNote->get('parentName'));
        $this->assertNull($directNote->get('relatedName'));
        $this->assertFalse(property_exists($directNote->getData(), 'entityName'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testLegacyTypeStatusRedactsValueAndStyleWhenStatusFieldForbidden(): void
    {
        $em = $this->getEntityManager();

        $this->createUser('status-redacted-viewer', [
            Role::FIELD_DATA => [
                Opportunity::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Opportunity::ENTITY_TYPE => [
                    'stage' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $opportunity = $em->createEntity(Opportunity::ENTITY_TYPE, [
            Field::NAME => 'Status Deal',
            'stage' => 'Closed Won',
        ], [SaveOption::SILENT => true]);

        $statusNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $statusNote->setType(Note::TYPE_STATUS);
        $statusNote->setParent($opportunity);
        $statusNote->setData((object) [
            'field' => 'stage',
            'value' => 'Closed Won',
            'style' => 'success',
        ]);
        $em->saveEntity($statusNote);

        // Admin sees value and style.
        $adminService = $this->getInjectableFactory()->create(RecordService::class);
        $adminNote = $this->findNoteById(
            $adminService->find(Opportunity::ENTITY_TYPE, $opportunity->getId(), SearchParams::create())->getCollection(),
            $statusNote->getId()
        );
        $this->assertNotNull($adminNote);
        $this->assertSame('Closed Won', $adminNote->getData()->value ?? null);
        $this->assertSame('success', $adminNote->getData()->style ?? null);

        // Restricted user sees neither value nor style in RecordService or GET /Note/:id.
        $this->auth(userName: 'status-redacted-viewer');
        $this->reCreateApplication(reuse: true);

        $recordService = $this->getInjectableFactory()->create(RecordService::class);
        $restrictedNote = $this->findNoteById(
            $recordService->find(Opportunity::ENTITY_TYPE, $opportunity->getId(), SearchParams::create())->getCollection(),
            $statusNote->getId()
        );
        $this->assertNotNull($restrictedNote);
        $this->assertFalse(property_exists($restrictedNote->getData(), 'value'));
        $this->assertFalse(property_exists($restrictedNote->getData(), 'style'));

        $noteRecordService = $this->getContainer()->getByClass(RecordServiceContainer::class)->get(Note::ENTITY_TYPE);
        /** @var Note $directNote */
        $directNote = $noteRecordService->read($statusNote->getId(), ReadParams::create())->getEntity();
        $this->assertFalse(property_exists($directNote->getData(), 'value'));
        $this->assertFalse(property_exists($directNote->getData(), 'style'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testTypeAssignAndCreateEnforceParentAssignedFieldAndUserAcl(): void
    {
        $em = $this->getEntityManager();

        $myTeam = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Assign Team A']);
        $otherTeam = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Assign Team B']);

        $colleague = $this->createUser([
            'userName' => 'assign-colleague',
            'firstName' => 'Clara',
            'lastName' => 'Colleague',
            'teamsIds' => [$myTeam->getId()],
        ]);

        $outsider = $this->createUser([
            'userName' => 'assign-outsider',
            'firstName' => 'Oscar',
            'lastName' => 'Outsider',
            'teamsIds' => [$otherTeam->getId()],
        ]);

        // Viewer 1: Case.assignedUser readable, User.read = team
        $this->createUser([
            'userName' => 'assign-team-viewer',
            'teamsIds' => [$myTeam->getId()],
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                ],
            ],
        ]);

        // Viewer 2: Case.assignedUser and Case.status forbidden
        $this->createUser('assign-field-forbidden', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Field::ASSIGNED_USER => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                    'status' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        // Viewer 3: User.name forbidden
        $noUserNameViewer = $this->createUser([
            'userName' => 'no-user-name-viewer',
            'firstName' => 'Self',
            'lastName' => 'Author',
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Field::NAME => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Assignment ACL Case',
        ], [SaveOption::SILENT => true]);

        $assignSingleOutsider = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $assignSingleOutsider->setType(Note::TYPE_ASSIGN);
        $assignSingleOutsider->setParent($case);
        $assignSingleOutsider->setData((object) [
            Note::DATA_ATTR_ASSIGNED_USER_ID => $outsider->getId(),
            Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Oscar Outsider',
        ]);
        $em->saveEntity($assignSingleOutsider, [SaveOption::CREATED_BY_ID => $outsider->getId()]);

        $assignMulti = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $assignMulti->setType(Note::TYPE_ASSIGN);
        $assignMulti->setParent($case);
        $assignMulti->setData((object) [
            Note::DATA_ATTR_ADDED_ASSIGNED_USERS => [
                ['id' => $colleague->getId(), 'name' => 'Stale Clara'],
                ['id' => $outsider->getId(), 'name' => 'Oscar Outsider'],
            ],
            Note::DATA_ATTR_REMOVED_ASSIGNED_USERS => [
                ['id' => $outsider->getId(), 'name' => 'Oscar Outsider'],
            ],
        ]);
        $em->saveEntity($assignMulti, [SaveOption::CREATED_BY_ID => $noUserNameViewer->getId()]);

        $createNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $createNote->setType(Note::TYPE_CREATE);
        $createNote->setParent($case);
        $createNote->setData((object) [
            Note::DATA_ATTR_STATUS_FIELD => 'status',
            Note::DATA_ATTR_STATUS_VALUE => 'New',
            Note::DATA_ATTR_ASSIGNED_USER_ID => $outsider->getId(),
            Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Oscar Outsider',
            Note::DATA_ATTR_ASSIGNED_USERS => [
                ['id' => $colleague->getId(), 'name' => 'Stale Clara'],
                ['id' => $outsider->getId(), 'name' => 'Oscar Outsider'],
            ],
        ]);
        $em->saveEntity($createNote, [SaveOption::CREATED_BY_ID => $colleague->getId()]);

        // 0. Admin positive control: sees all names, status, and createdByName.
        $adminService = $this->getInjectableFactory()->create(RecordService::class);
        $adminNotes = $adminService->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())->getCollection();

        $adminSingle = $this->findNoteById($adminNotes, $assignSingleOutsider->getId());
        $this->assertNotNull($adminSingle);
        $this->assertSame('Oscar Outsider', $adminSingle->get('createdByName'));
        $this->assertSame('Oscar Outsider', $adminSingle->getData()->assignedUserName ?? null);

        $adminCreate = $this->findNoteById($adminNotes, $createNote->getId());
        $this->assertNotNull($adminCreate);
        $this->assertSame('Clara Colleague', $adminCreate->get('createdByName'));
        $this->assertSame('New', $adminCreate->getData()->statusValue ?? null);
        $this->assertSame('Oscar Outsider', $adminCreate->getData()->assignedUserName ?? null);
        $this->assertSame('Clara Colleague', $adminCreate->getData()->assignedUsers[0]->name ?? null);
        $this->assertSame('Oscar Outsider', $adminCreate->getData()->assignedUsers[1]->name ?? null);

        // 1. User.read = team: colleague preserved, outsider redacted (including createdByName!)
        $this->auth(userName: 'assign-team-viewer');
        $this->reCreateApplication(reuse: true);

        $teamService = $this->getInjectableFactory()->create(RecordService::class);
        $teamNotes = $teamService->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())->getCollection();

        $foundSingle = $this->findNoteById($teamNotes, $assignSingleOutsider->getId());
        $this->assertNotNull($foundSingle);
        $this->assertNull($foundSingle->get('createdByName'));
        $this->assertSame($outsider->getId(), $foundSingle->getData()->assignedUserId ?? null);
        $this->assertFalse(property_exists($foundSingle->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));

        $foundMulti = $this->findNoteById($teamNotes, $assignMulti->getId());
        $this->assertNotNull($foundMulti);
        $this->assertSame('Clara Colleague', $foundMulti->getData()->addedAssignedUsers[0]->name ?? null);
        $this->assertNull($foundMulti->getData()->addedAssignedUsers[1]->name ?? null);
        $this->assertNull($foundMulti->getData()->removedAssignedUsers[0]->name ?? null);

        $foundCreate = $this->findNoteById($teamNotes, $createNote->getId());
        $this->assertNotNull($foundCreate);
        $this->assertSame('Clara Colleague', $foundCreate->get('createdByName'));
        $this->assertSame('New', $foundCreate->getData()->statusValue ?? null);
        $this->assertFalse(property_exists($foundCreate->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertSame('Clara Colleague', $foundCreate->getData()->assignedUsers[0]->name ?? null);
        $this->assertNull($foundCreate->getData()->assignedUsers[1]->name ?? null);

        // 2. Case.assignedUser & Case.status forbidden: assignedUserId/Name and statusValue scrubbed
        $this->auth(userName: 'assign-field-forbidden');
        $this->reCreateApplication(reuse: true);

        $forbiddenService = $this->getInjectableFactory()->create(RecordService::class);
        $forbiddenNotes = $forbiddenService->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())->getCollection();

        $foundForbiddenSingle = $this->findNoteById($forbiddenNotes, $assignSingleOutsider->getId());
        $this->assertNotNull($foundForbiddenSingle);
        $this->assertFalse(property_exists($foundForbiddenSingle->getData(), Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($foundForbiddenSingle->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));

        $foundForbiddenCreate = $this->findNoteById($forbiddenNotes, $createNote->getId());
        $this->assertNotNull($foundForbiddenCreate);
        $this->assertNull($foundForbiddenCreate->getData()->statusValue);
        $this->assertFalse(property_exists($foundForbiddenCreate->getData(), 'statusStyle'));
        $this->assertFalse(property_exists($foundForbiddenCreate->getData(), Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($foundForbiddenCreate->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));

        // 3. User.name forbidden: other user's createdByName and assignedUserName scrubbed; own createdByName preserved
        $this->auth(userName: 'no-user-name-viewer');
        $this->reCreateApplication(reuse: true);

        $noNameService = $this->getInjectableFactory()->create(RecordService::class);
        $noNameNotes = $noNameService->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())->getCollection();

        $foundOtherAuthor = $this->findNoteById($noNameNotes, $assignSingleOutsider->getId());
        $this->assertNotNull($foundOtherAuthor);
        $this->assertNull($foundOtherAuthor->get('createdByName'));
        $this->assertFalse(property_exists($foundOtherAuthor->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));

        $foundOwnAuthor = $this->findNoteById($noNameNotes, $assignMulti->getId());
        $this->assertNotNull($foundOwnAuthor);
        $this->assertSame('Self Author', $foundOwnAuthor->get('createdByName'));
        $this->assertNull($foundOwnAuthor->getData()->addedAssignedUsers[0]->name ?? null);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testCaseAssignedUsersFieldAclDenial(): void
    {
        $entityManagerTool = $this->getInjectableFactory()->create(EntityManagerTool::class);
        /** @noinspection PhpArrayKeyDoesNotMatchArrayShapeInspection */
        $entityManagerTool->update(CaseObj::ENTITY_TYPE, ['assignedUsers' => true]);
        $this->getDataManager()->rebuildMetadata();
        $this->reCreateApplication(reuse: true);

        try {
            $em = $this->getEntityManager();

            $assignee = $this->createUser([
                'userName' => 'multi-assign-target',
                'firstName' => 'Maya',
                'lastName' => 'Assignee',
            ]);

            $this->createUser('assigned-users-forbidden-viewer', [
                Role::FIELD_DATA => [
                    CaseObj::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                        Table::ACTION_STREAM => Table::LEVEL_ALL,
                    ],
                    User::ENTITY_TYPE => [
                        Table::ACTION_READ => Table::LEVEL_ALL,
                    ],
                ],
                Role::FIELD_FIELD_DATA => [
                    CaseObj::ENTITY_TYPE => [
                        Field::ASSIGNED_USERS => [
                            Table::ACTION_READ => Table::LEVEL_NO,
                        ],
                    ],
                ],
            ]);

            $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
                Field::NAME => 'Multi Assigned Users Case',
            ], [SaveOption::SILENT => true]);

            $createMulti = $em->getRDBRepositoryByClass(Note::class)->getNew();
            $createMulti->setType(Note::TYPE_CREATE);
            $createMulti->setParent($case);
            $createMulti->setData((object) [
                Note::DATA_ATTR_ASSIGNED_USERS => [
                    ['id' => $assignee->getId(), 'name' => 'Maya Assignee'],
                ],
            ]);
            $em->saveEntity($createMulti);

            $assignMulti = $em->getRDBRepositoryByClass(Note::class)->getNew();
            $assignMulti->setType(Note::TYPE_ASSIGN);
            $assignMulti->setParent($case);
            $assignMulti->setData((object) [
                Note::DATA_ATTR_ADDED_ASSIGNED_USERS => [
                    ['id' => $assignee->getId(), 'name' => 'Maya Assignee'],
                ],
                Note::DATA_ATTR_REMOVED_ASSIGNED_USERS => [
                    ['id' => $assignee->getId(), 'name' => 'Maya Assignee'],
                ],
            ]);
            $em->saveEntity($assignMulti);

            // Admin positive control.
            $adminService = $this->getInjectableFactory()->create(RecordService::class);
            $adminNotes = $adminService->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())->getCollection();

            $adminCreate = $this->findNoteById($adminNotes, $createMulti->getId());
            $this->assertNotNull($adminCreate);
            $this->assertSame('Maya Assignee', $adminCreate->getData()->assignedUsers[0]->name ?? null);

            $adminAssign = $this->findNoteById($adminNotes, $assignMulti->getId());
            $this->assertNotNull($adminAssign);
            $this->assertSame('Maya Assignee', $adminAssign->getData()->addedAssignedUsers[0]->name ?? null);
            $this->assertSame('Maya Assignee', $adminAssign->getData()->removedAssignedUsers[0]->name ?? null);

            // Restricted viewer: Case.assignedUsers forbidden -> all multi-assign arrays scrubbed.
            $this->auth(userName: 'assigned-users-forbidden-viewer');
            $this->reCreateApplication(reuse: true);

            $recordService = $this->getInjectableFactory()->create(RecordService::class);
            $viewerNotes = $recordService->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())->getCollection();

            $viewerCreate = $this->findNoteById($viewerNotes, $createMulti->getId());
            $this->assertNotNull($viewerCreate);
            $this->assertFalse(property_exists($viewerCreate->getData(), Note::DATA_ATTR_ASSIGNED_USERS));

            $viewerAssign = $this->findNoteById($viewerNotes, $assignMulti->getId());
            $this->assertNotNull($viewerAssign);
            $this->assertFalse(property_exists($viewerAssign->getData(), Note::DATA_ATTR_ADDED_ASSIGNED_USERS));
            $this->assertFalse(property_exists($viewerAssign->getData(), Note::DATA_ATTR_REMOVED_ASSIGNED_USERS));

            $noteRecordService = $this->getContainer()->getByClass(RecordServiceContainer::class)->get(Note::ENTITY_TYPE);
            /** @var Note $directCreate */
            $directCreate = $noteRecordService->read($createMulti->getId(), ReadParams::create())->getEntity();
            $this->assertFalse(property_exists($directCreate->getData(), Note::DATA_ATTR_ASSIGNED_USERS));
        } finally {
            $this->auth(userName: 'admin');
            $this->reCreateApplication(reuse: true);
            $restoreTool = $this->getInjectableFactory()->create(EntityManagerTool::class);
            /** @noinspection PhpArrayKeyDoesNotMatchArrayShapeInspection */
            $restoreTool->update(CaseObj::ENTITY_TYPE, ['assignedUsers' => false]);
            $this->getDataManager()->rebuildMetadata();
            $this->reCreateApplication(reuse: true);
        }
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testEmailReceivedAndSentRedactForbiddenFieldsAndPersonAcl(): void
    {
        $em = $this->getEntityManager();

        $otherOwner = $this->createUser('email-other-owner');

        $viewer = $this->createUser('email-note-viewer', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    'subject' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                    'body' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                    'fromString' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $ownContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Visible',
            'lastName' => 'Sender',
            'assignedUserId' => $viewer->getId(),
        ]);

        $secretContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Secret',
            'lastName' => 'Sender',
            'assignedUserId' => $otherOwner->getId(),
        ]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Email Redaction Case',
        ], [SaveOption::SILENT => true]);

        $email1 = $em->createEntity(Email::ENTITY_TYPE, [
            Field::NAME => 'Confidential Inbound Subject',
            'body' => 'Confidential Inbound Body',
            'status' => Email::STATUS_ARCHIVED,
        ], [SaveOption::SILENT => true]);

        $email2 = $em->createEntity(Email::ENTITY_TYPE, [
            Field::NAME => 'Confidential Outbound Subject',
            'body' => 'Confidential Outbound Body',
            'status' => Email::STATUS_SENT,
        ], [SaveOption::SILENT => true]);

        $receivedNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $receivedNote->setType(Note::TYPE_EMAIL_RECEIVED);
        $receivedNote->setParent($case);
        $receivedNote->setRelated($email1);
        $receivedNote->setPost('Confidential Inbound Body');
        $receivedNote->setData((object) [
            'emailId' => $email1->getId(),
            'emailName' => 'Confidential Inbound Subject',
            Note::DATA_ATTR_PERSON_TYPE => Contact::ENTITY_TYPE,
            Note::DATA_ATTR_PERSON_ID => $ownContact->getId(),
            Note::DATA_ATTR_PERSON_NAME => 'Stale Visible Sender',
            Note::DATA_ATTR_FROM_STRING => 'visible@example.com',
        ]);
        $em->saveEntity($receivedNote);

        $sentNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $sentNote->setType(Note::TYPE_EMAIL_SENT);
        $sentNote->setParent($case);
        $sentNote->setRelated($email2);
        $sentNote->setPost('Confidential Outbound Body');
        $sentNote->setData((object) [
            'emailId' => $email2->getId(),
            'emailName' => 'Confidential Outbound Subject',
            Note::DATA_ATTR_PERSON_TYPE => Contact::ENTITY_TYPE,
            Note::DATA_ATTR_PERSON_ID => $secretContact->getId(),
            Note::DATA_ATTR_PERSON_NAME => 'Secret Sender',
            Note::DATA_ATTR_FROM_STRING => 'secret@example.com',
        ]);
        $em->saveEntity($sentNote);

        $createRelatedEmail = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $createRelatedEmail->setType(Note::TYPE_CREATE_RELATED);
        $createRelatedEmail->setParent($case);
        $createRelatedEmail->setRelated($email1);
        $createRelatedEmail->setData((object) [
            'entityType' => Email::ENTITY_TYPE,
            'entityId' => $email1->getId(),
            'entityName' => 'Confidential Inbound Subject',
        ]);
        $em->saveEntity($createRelatedEmail);

        $relateEmail = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $relateEmail->setType(Note::TYPE_RELATE);
        $relateEmail->setParent($case);
        $relateEmail->setRelated($email2);
        $relateEmail->setData((object) [
            'entityType' => Email::ENTITY_TYPE,
            'entityId' => $email2->getId(),
            'entityName' => 'Confidential Outbound Subject',
        ]);
        $em->saveEntity($relateEmail);

        // Admin positive control.
        $adminRecordService = $this->getInjectableFactory()->create(RecordService::class);
        $adminNotes = $adminRecordService->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())->getCollection();

        $adminReceived = $this->findNoteById($adminNotes, $receivedNote->getId());
        $this->assertNotNull($adminReceived);
        $this->assertSame('Confidential Inbound Body', $adminReceived->getPost());
        $this->assertSame('Confidential Inbound Subject', $adminReceived->get('relatedName'));
        $this->assertSame('Confidential Inbound Subject', $adminReceived->getData()->emailName ?? null);
        $this->assertSame('visible@example.com', $adminReceived->getData()->fromString ?? null);
        $this->assertSame('Visible Sender', $adminReceived->getData()->personEntityName ?? null);

        $adminSent = $this->findNoteById($adminNotes, $sentNote->getId());
        $this->assertNotNull($adminSent);
        $this->assertSame('Secret Sender', $adminSent->getData()->personEntityName ?? null);

        $adminCreateRelated = $this->findNoteById($adminNotes, $createRelatedEmail->getId());
        $this->assertNotNull($adminCreateRelated);
        $this->assertSame('Confidential Inbound Subject', $adminCreateRelated->get('relatedName'));
        $this->assertSame('Confidential Inbound Subject', $adminCreateRelated->getData()->entityName ?? null);

        $adminRelate = $this->findNoteById($adminNotes, $relateEmail->getId());
        $this->assertNotNull($adminRelate);
        $this->assertSame('Confidential Outbound Subject', $adminRelate->get('relatedName'));
        $this->assertSame('Confidential Outbound Subject', $adminRelate->getData()->entityName ?? null);

        // Restricted viewer.
        $this->auth(userName: 'email-note-viewer');
        $this->reCreateApplication(reuse: true);

        $recordService = $this->getInjectableFactory()->create(RecordService::class);
        $notes = $recordService->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())->getCollection();

        $foundReceived = $this->findNoteById($notes, $receivedNote->getId());
        $this->assertNotNull($foundReceived);
        $this->assertNull($foundReceived->getPost());
        $this->assertNull($foundReceived->get('relatedName'));
        $this->assertFalse(property_exists($foundReceived->getData(), 'emailName'));
        $this->assertFalse(property_exists($foundReceived->getData(), Note::DATA_ATTR_FROM_STRING));
        $this->assertSame(Contact::ENTITY_TYPE, $foundReceived->getData()->personEntityType ?? null);
        $this->assertSame($ownContact->getId(), $foundReceived->getData()->personEntityId ?? null);
        $this->assertSame('Visible Sender', $foundReceived->getData()->personEntityName ?? null);

        $foundSent = $this->findNoteById($notes, $sentNote->getId());
        $this->assertNotNull($foundSent);
        $this->assertNull($foundSent->getPost());
        $this->assertNull($foundSent->get('relatedName'));
        $this->assertFalse(property_exists($foundSent->getData(), 'emailName'));
        $this->assertFalse(property_exists($foundSent->getData(), Note::DATA_ATTR_FROM_STRING));
        $this->assertFalse(property_exists($foundSent->getData(), Note::DATA_ATTR_PERSON_TYPE));
        $this->assertFalse(property_exists($foundSent->getData(), Note::DATA_ATTR_PERSON_ID));
        $this->assertFalse(property_exists($foundSent->getData(), Note::DATA_ATTR_PERSON_NAME));

        // Email.subject forbidden also redacts relatedName & data->entityName on CreateRelated & Relate.
        $foundCreateRelated = $this->findNoteById($notes, $createRelatedEmail->getId());
        $this->assertNotNull($foundCreateRelated);
        $this->assertNull($foundCreateRelated->get('relatedName'));
        $this->assertFalse(property_exists($foundCreateRelated->getData(), 'entityName'));

        $foundRelate = $this->findNoteById($notes, $relateEmail->getId());
        $this->assertNotNull($foundRelate);
        $this->assertNull($foundRelate->get('relatedName'));
        $this->assertFalse(property_exists($foundRelate->getData(), 'entityName'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testSoftDeletedAndHardDeletedAuthorizedEntityNamePreservation(): void
    {
        $em = $this->getEntityManager();

        $myTeam = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Deleted Team A']);
        $otherTeam = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Deleted Team B']);

        $otherOwner = $this->createUser([
            'userName' => 'deleted-other-owner',
            'teamsIds' => [$otherTeam->getId()],
        ]);

        $viewer = $this->createUser([
            'userName' => 'deleted-acl-viewer',
            'teamsIds' => [$myTeam->getId()],
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                ],
                Contact::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
        ]);

        $deletedColleague = $this->createUser([
            'userName' => 'deleted-colleague',
            'firstName' => 'Deleted',
            'lastName' => 'Colleague',
            'teamsIds' => [$myTeam->getId()],
            'isActive' => true,
        ]);
        $deletedOutsider = $this->createUser([
            'userName' => 'deleted-outsider',
            'firstName' => 'Deleted',
            'lastName' => 'Outsider',
            'teamsIds' => [$otherTeam->getId()],
            'isActive' => true,
        ]);
        $hardDeletedUser = $this->createUser([
            'userName' => 'hard-deleted-user',
            'firstName' => 'Hard',
            'lastName' => 'Deleted',
            'teamsIds' => [$myTeam->getId()],
        ]);

        $deletedOwnContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Deleted',
            'lastName' => 'OwnContact',
            'assignedUserId' => $viewer->getId(),
        ]);
        $deletedSecretContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Deleted',
            'lastName' => 'SecretContact',
            'assignedUserId' => $otherOwner->getId(),
        ]);
        $hardDeletedContact = $em->createEntity(Contact::ENTITY_TYPE, [
            'firstName' => 'Hard',
            'lastName' => 'DeletedContact',
            'assignedUserId' => $viewer->getId(),
        ]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Deleted Snapshot Case',
        ], [SaveOption::SILENT => true]);

        $assignDeletedAllowed = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $assignDeletedAllowed->setType(Note::TYPE_ASSIGN);
        $assignDeletedAllowed->setParent($case);
        $assignDeletedAllowed->setData((object) [
            Note::DATA_ATTR_ASSIGNED_USER_ID => $deletedColleague->getId(),
            Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Stale Colleague',
        ]);
        $em->saveEntity($assignDeletedAllowed, [SaveOption::CREATED_BY_ID => $deletedColleague->getId()]);

        $assignDeletedDenied = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $assignDeletedDenied->setType(Note::TYPE_ASSIGN);
        $assignDeletedDenied->setParent($case);
        $assignDeletedDenied->setData((object) [
            Note::DATA_ATTR_ASSIGNED_USER_ID => $deletedOutsider->getId(),
            Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Deleted Outsider',
        ]);
        $em->saveEntity($assignDeletedDenied, [SaveOption::CREATED_BY_ID => $deletedOutsider->getId()]);

        $assignHardDeleted = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $assignHardDeleted->setType(Note::TYPE_ASSIGN);
        $assignHardDeleted->setParent($case);
        $assignHardDeleted->setData((object) [
            Note::DATA_ATTR_ASSIGNED_USER_ID => $hardDeletedUser->getId(),
            Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Hard Deleted Snapshot',
        ]);
        $em->saveEntity($assignHardDeleted);

        $assignSystemUser = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $assignSystemUser->setType(Note::TYPE_ASSIGN);
        $assignSystemUser->setParent($case);
        $assignSystemUser->setData((object) [
            Note::DATA_ATTR_ASSIGNED_USER_ID => 'system',
            Note::DATA_ATTR_ASSIGNED_USER_NAME => 'System',
        ]);
        $em->saveEntity($assignSystemUser);

        $emailDeletedOwn = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $emailDeletedOwn->setType(Note::TYPE_EMAIL_RECEIVED);
        $emailDeletedOwn->setParent($case);
        $emailDeletedOwn->setData((object) [
            Note::DATA_ATTR_PERSON_TYPE => Contact::ENTITY_TYPE,
            Note::DATA_ATTR_PERSON_ID => $deletedOwnContact->getId(),
            Note::DATA_ATTR_PERSON_NAME => 'Stale OwnContact',
        ]);
        $em->saveEntity($emailDeletedOwn);

        $emailDeletedSecret = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $emailDeletedSecret->setType(Note::TYPE_EMAIL_RECEIVED);
        $emailDeletedSecret->setParent($case);
        $emailDeletedSecret->setData((object) [
            Note::DATA_ATTR_PERSON_TYPE => Contact::ENTITY_TYPE,
            Note::DATA_ATTR_PERSON_ID => $deletedSecretContact->getId(),
            Note::DATA_ATTR_PERSON_NAME => 'Deleted SecretContact',
        ]);
        $em->saveEntity($emailDeletedSecret);

        $emailHardDeleted = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $emailHardDeleted->setType(Note::TYPE_EMAIL_RECEIVED);
        $emailHardDeleted->setParent($case);
        $emailHardDeleted->setData((object) [
            Note::DATA_ATTR_PERSON_TYPE => Contact::ENTITY_TYPE,
            Note::DATA_ATTR_PERSON_ID => $hardDeletedContact->getId(),
            Note::DATA_ATTR_PERSON_NAME => 'Hard Deleted Contact Snapshot',
        ]);
        $em->saveEntity($emailHardDeleted);

        // Soft-delete 4 records, permanently hard-delete 2 records.
        $em->removeEntity($deletedColleague);
        $em->removeEntity($deletedOutsider);
        $em->removeEntity($deletedOwnContact);
        $em->removeEntity($deletedSecretContact);
        $em->getRDBRepositoryByClass(User::class)->deleteFromDb($hardDeletedUser->getId());
        $em->getRDBRepositoryByClass(Contact::class)->deleteFromDb($hardDeletedContact->getId());

        // 1. Admin: preserves soft-deleted & genuinely hard-deleted snapshots, but scrubs live system user.
        $adminRecordService = $this->getInjectableFactory()->create(RecordService::class);
        $adminNotes = $adminRecordService->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())->getCollection();

        $adminDeletedAllowed = $this->findNoteById($adminNotes, $assignDeletedAllowed->getId());
        $this->assertNotNull($adminDeletedAllowed);
        $this->assertSame('Deleted Colleague', $adminDeletedAllowed->getData()->assignedUserName ?? null);

        $adminDeletedDenied = $this->findNoteById($adminNotes, $assignDeletedDenied->getId());
        $this->assertNotNull($adminDeletedDenied);
        $this->assertSame('Deleted Outsider', $adminDeletedDenied->getData()->assignedUserName ?? null);

        $adminHardDeleted = $this->findNoteById($adminNotes, $assignHardDeleted->getId());
        $this->assertNotNull($adminHardDeleted);
        $this->assertSame('Hard Deleted Snapshot', $adminHardDeleted->getData()->assignedUserName ?? null);

        $adminSystem = $this->findNoteById($adminNotes, $assignSystemUser->getId());
        $this->assertNotNull($adminSystem);
        $this->assertFalse(property_exists($adminSystem->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));

        $adminEmailOwn = $this->findNoteById($adminNotes, $emailDeletedOwn->getId());
        $this->assertNotNull($adminEmailOwn);
        $this->assertSame('Deleted OwnContact', $adminEmailOwn->getData()->personEntityName ?? null);

        $adminEmailHard = $this->findNoteById($adminNotes, $emailHardDeleted->getId());
        $this->assertNotNull($adminEmailHard);
        $this->assertSame('Hard Deleted Contact Snapshot', $adminEmailHard->getData()->personEntityName ?? null);

        // 2. Non-admin viewer: preserves authorized soft-deleted records, scrubs unauthorized & hard-deleted.
        $this->auth(userName: 'deleted-acl-viewer');
        $this->reCreateApplication(reuse: true);

        $viewerRecordService = $this->getInjectableFactory()->create(RecordService::class);
        $viewerNotes = $viewerRecordService->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())->getCollection();

        $vDeletedAllowed = $this->findNoteById($viewerNotes, $assignDeletedAllowed->getId());
        $this->assertNotNull($vDeletedAllowed);
        $this->assertSame('Deleted Colleague', $vDeletedAllowed->getData()->assignedUserName ?? null);

        $vDeletedDenied = $this->findNoteById($viewerNotes, $assignDeletedDenied->getId());
        $this->assertNotNull($vDeletedDenied);
        $this->assertFalse(property_exists($vDeletedDenied->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));

        $vHardDeleted = $this->findNoteById($viewerNotes, $assignHardDeleted->getId());
        $this->assertNotNull($vHardDeleted);
        $this->assertFalse(property_exists($vHardDeleted->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));

        $vEmailOwn = $this->findNoteById($viewerNotes, $emailDeletedOwn->getId());
        $this->assertNotNull($vEmailOwn);
        $this->assertSame('Deleted OwnContact', $vEmailOwn->getData()->personEntityName ?? null);

        $vEmailSecret = $this->findNoteById($viewerNotes, $emailDeletedSecret->getId());
        $this->assertNotNull($vEmailSecret);
        $this->assertFalse(property_exists($vEmailSecret->getData(), Note::DATA_ATTR_PERSON_NAME));
        $this->assertFalse(property_exists($vEmailSecret->getData(), Note::DATA_ATTR_PERSON_TYPE));
        $this->assertFalse(property_exists($vEmailSecret->getData(), Note::DATA_ATTR_PERSON_ID));

        $vEmailHard = $this->findNoteById($viewerNotes, $emailHardDeleted->getId());
        $this->assertNotNull($vEmailHard);
        $this->assertFalse(property_exists($vEmailHard->getData(), Note::DATA_ATTR_PERSON_NAME));
        $this->assertFalse(property_exists($vEmailHard->getData(), Note::DATA_ATTR_PERSON_TYPE));
        $this->assertFalse(property_exists($vEmailHard->getData(), Note::DATA_ATTR_PERSON_ID));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testStandaloneTypePostFiltersUsersAndTeamsNames(): void
    {
        $em = $this->getEntityManager();

        $myTeam = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Standalone Team A']);
        $otherTeam = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Standalone Team B']);

        $colleague = $this->createUser([
            'userName' => 'standalone-colleague',
            'firstName' => 'Sam',
            'lastName' => 'Colleague',
            'teamsIds' => [$myTeam->getId()],
        ]);
        $outsider = $this->createUser([
            'userName' => 'standalone-outsider',
            'firstName' => 'Uma',
            'lastName' => 'Outsider',
            'teamsIds' => [$otherTeam->getId()],
        ]);
        $viewer = $this->createUser([
            'userName' => 'standalone-viewer',
            'firstName' => 'Val',
            'lastName' => 'Viewer',
            'teamsIds' => [$myTeam->getId()],
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                ],
                Team::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                ],
                GlobalRecordService::SCOPE_NAME => true,
            ],
        ]);

        $userPost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $userPost->setType(Note::TYPE_POST);
        $userPost->set('targetType', Note::TARGET_USERS);
        $userPost->setUsersIds([$viewer->getId(), $colleague->getId(), $outsider->getId()]);
        $userPost->setPost('Standalone user-targeted post');
        $em->saveEntity($userPost);

        $teamPost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $teamPost->setType(Note::TYPE_POST);
        $teamPost->set('targetType', Note::TARGET_TEAMS);
        $teamPost->setTeamsIds([$myTeam->getId(), $otherTeam->getId()]);
        $teamPost->setPost('Standalone team-targeted post');
        $em->saveEntity($teamPost);

        // Admin positive control via GlobalRecordService.
        $adminGlobal = $this->getInjectableFactory()->create(GlobalRecordService::class);
        $adminCollection = $adminGlobal->find(SearchParams::create()->withMaxSize(20))->getCollection();

        $adminUserPost = $this->findNoteById($adminCollection, $userPost->getId());
        $this->assertNotNull($adminUserPost);
        $adminUsersNames = (array) ($adminUserPost->get('usersNames') ?? []);
        $this->assertSame('Val Viewer', $adminUsersNames[$viewer->getId()] ?? null);
        $this->assertSame('Sam Colleague', $adminUsersNames[$colleague->getId()] ?? null);
        $this->assertSame('Uma Outsider', $adminUsersNames[$outsider->getId()] ?? null);

        $adminTeamPost = $this->findNoteById($adminCollection, $teamPost->getId());
        $this->assertNotNull($adminTeamPost);
        $adminTeamsNames = (array) ($adminTeamPost->get('teamsNames') ?? []);
        $this->assertSame('Standalone Team A', $adminTeamsNames[$myTeam->getId()] ?? null);
        $this->assertSame('Standalone Team B', $adminTeamsNames[$otherTeam->getId()] ?? null);

        // Restricted viewer: User.read = team, Team.read = team.
        $this->auth(userName: 'standalone-viewer');
        $this->reCreateApplication(reuse: true);

        $viewerGlobal = $this->getInjectableFactory()->create(GlobalRecordService::class);
        $viewerCollection = $viewerGlobal->find(SearchParams::create()->withMaxSize(20))->getCollection();

        $viewerUserPost = $this->findNoteById($viewerCollection, $userPost->getId());
        $this->assertNotNull($viewerUserPost);
        $viewerUsersNames = (array) ($viewerUserPost->get('usersNames') ?? []);
        $this->assertSame('Val Viewer', $viewerUsersNames[$viewer->getId()] ?? null);
        $this->assertSame('Sam Colleague', $viewerUsersNames[$colleague->getId()] ?? null);
        $this->assertArrayNotHasKey($outsider->getId(), $viewerUsersNames);

        $viewerTeamPost = $this->findNoteById($viewerCollection, $teamPost->getId());
        $this->assertNotNull($viewerTeamPost);
        $viewerTeamsNames = (array) ($viewerTeamPost->get('teamsNames') ?? []);
        $this->assertSame('Standalone Team A', $viewerTeamsNames[$myTeam->getId()] ?? null);
        $this->assertArrayNotHasKey($otherTeam->getId(), $viewerTeamsNames);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testTypePostRedactsPostWhenNotePostFieldForbiddenAndNotAvailableFailsClosed(): void
    {
        $em = $this->getEntityManager();

        $this->createUser('post-redacted-viewer', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Post Redaction Case',
        ], [SaveOption::SILENT => true]);

        $postNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $postNote->setType(Note::TYPE_POST);
        $postNote->setParent($case);
        $postNote->setPost('Confidential post text');
        $em->saveEntity($postNote);

        // Inactive portal user -> NotAvailable fail-closed check across note types.
        $inactivePortal = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'Inactive Portal Redaction',
            'isActive' => false,
        ]);
        $portalUser = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'inactive-portal-redaction',
            'lastName' => 'Inactive Portal',
            'type' => User::TYPE_PORTAL,
            'portalsIds' => [$inactivePortal->getId()],
        ]);
        $fetchedPortalUser = $em->getRDBRepositoryByClass(User::class)->getById($portalUser->getId());
        $this->assertNotNull($fetchedPortalUser);

        $failClosedPost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $failClosedPost->setType(Note::TYPE_POST);
        $failClosedPost->setParent($case);
        $failClosedPost->set('parentName', 'Post Redaction Case');
        $failClosedPost->setPost('Secret fail-closed post');

        $failClosedAssign = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $failClosedAssign->setType(Note::TYPE_ASSIGN);
        $failClosedAssign->setParent($case);
        $failClosedAssign->setData((object) [
            Note::DATA_ATTR_ASSIGNED_USER_ID => 'u1',
            Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Secret User',
        ]);

        $failClosedStatus = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $failClosedStatus->setType(Note::TYPE_STATUS);
        $failClosedStatus->setParent($case);
        $failClosedStatus->setData((object) ['field' => 'status', 'value' => 'Closed', 'style' => 'success']);

        $noteAccessControl = $this->getInjectableFactory()->create(NoteAccessControl::class);
        $noteAccessControl->applyCollection([$failClosedPost, $failClosedAssign, $failClosedStatus], $fetchedPortalUser);

        $this->assertNull($failClosedPost->getPost());
        $this->assertNull($failClosedPost->get('parentName'));
        $this->assertFalse(property_exists($failClosedAssign->getData(), Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($failClosedAssign->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertFalse(property_exists($failClosedStatus->getData(), 'value'));
        $this->assertFalse(property_exists($failClosedStatus->getData(), 'style'));

        // Note has `acl: false` in scopes/Note.json so role fieldData is stripped by DefaultTable;
        // enforce Note.post restriction via EspoCRM's mandatory scopeFieldLevel metadata and clean up in finally.
        $this->getMetadata()->set('app', 'acl', [
            'mandatory' => [
                'scopeFieldLevel' => [
                    Note::ENTITY_TYPE => [
                        Note::FIELD_POST => false,
                    ],
                ],
            ],
        ]);
        $this->getMetadata()->save();

        try {
            // Positive control: admin still sees post text.
            $adminRecordService = $this->getInjectableFactory()->create(RecordService::class);
            $adminFound = $this->findNoteById(
                $adminRecordService->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())->getCollection(),
                $postNote->getId()
            );
            $this->assertNotNull($adminFound);
            $this->assertSame('Confidential post text', $adminFound->getPost());

            // Restricted non-admin user: Note.post redacted in both stream list and direct Note read.
            $this->auth(userName: 'post-redacted-viewer');
            $this->reCreateApplication(reuse: true);

            $recordService = $this->getInjectableFactory()->create(RecordService::class);
            $foundPost = $this->findNoteById(
                $recordService->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())->getCollection(),
                $postNote->getId()
            );
            $this->assertNotNull($foundPost);
            $this->assertNull($foundPost->getPost());

            $noteRecordService = $this->getContainer()->getByClass(RecordServiceContainer::class)->get(Note::ENTITY_TYPE);
            /** @var Note $directPost */
            $directPost = $noteRecordService->read($postNote->getId(), ReadParams::create())->getEntity();
            $this->assertNull($directPost->getPost());
        } finally {
            $this->auth(userName: 'admin');
            $this->reCreateApplication(reuse: true);
            $this->getMetadata()->delete('app', 'acl', ['mandatory.scopeFieldLevel.Note']);
            $this->getMetadata()->save();
        }
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testAssignAndCreatePreserveSelfUserNameWhenUserAclRestricted(): void
    {
        $em = $this->getEntityManager();

        $outsider = $this->createUser([
            'userName' => 'assign-self-outsider',
            'firstName' => 'Secret',
            'lastName' => 'Outsider',
        ]);

        $selfViewer = $this->createUser([
            'userName' => 'assign-self-viewer',
            'firstName' => 'Self',
            'lastName' => 'Assignee',
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Field::NAME => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Self Assign Case',
        ], [SaveOption::SILENT => true]);

        $assignSelfSingle = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $assignSelfSingle->setType(Note::TYPE_ASSIGN);
        $assignSelfSingle->setParent($case);
        $assignSelfSingle->setData((object) [
            Note::DATA_ATTR_ASSIGNED_USER_ID => $selfViewer->getId(),
            Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Stale Self Name',
        ]);
        $em->saveEntity($assignSelfSingle);

        $assignOutsiderSingle = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $assignOutsiderSingle->setType(Note::TYPE_ASSIGN);
        $assignOutsiderSingle->setParent($case);
        $assignOutsiderSingle->setData((object) [
            Note::DATA_ATTR_ASSIGNED_USER_ID => $outsider->getId(),
            Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Secret Outsider',
        ]);
        $em->saveEntity($assignOutsiderSingle);

        $createSelfSingle = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $createSelfSingle->setType(Note::TYPE_CREATE);
        $createSelfSingle->setParent($case);
        $createSelfSingle->setData((object) [
            Note::DATA_ATTR_ASSIGNED_USER_ID => $selfViewer->getId(),
            Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Self Assignee',
        ]);
        $em->saveEntity($createSelfSingle);

        $assignMulti = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $assignMulti->setType(Note::TYPE_ASSIGN);
        $assignMulti->setParent($case);
        $assignMulti->setData((object) [
            Note::DATA_ATTR_ADDED_ASSIGNED_USERS => [
                (object) ['id' => $selfViewer->getId(), 'name' => 'Stale Self Multi'],
                (object) ['id' => $outsider->getId(), 'name' => 'Secret Outsider'],
            ],
        ]);
        $em->saveEntity($assignMulti);

        $this->auth(userName: 'assign-self-viewer');
        $this->reCreateApplication(reuse: true);

        $recordService = $this->getInjectableFactory()->create(RecordService::class);
        $collection = $recordService->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())->getCollection();

        $foundSelfAssign = $this->findNoteById($collection, $assignSelfSingle->getId());
        $this->assertNotNull($foundSelfAssign);
        $this->assertSame('Self Assignee', $foundSelfAssign->getData()->assignedUserName ?? null);

        $foundOutsiderAssign = $this->findNoteById($collection, $assignOutsiderSingle->getId());
        $this->assertNotNull($foundOutsiderAssign);
        $this->assertFalse(property_exists($foundOutsiderAssign->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));

        $foundSelfCreate = $this->findNoteById($collection, $createSelfSingle->getId());
        $this->assertNotNull($foundSelfCreate);
        $this->assertSame('Self Assignee', $foundSelfCreate->getData()->assignedUserName ?? null);

        $foundMulti = $this->findNoteById($collection, $assignMulti->getId());
        $this->assertNotNull($foundMulti);
        $added = $foundMulti->getData()->addedAssignedUsers ?? [];
        $this->assertCount(2, $added);
        $this->assertSame('Self Assignee', $added[0]->name ?? null);
        $this->assertTrue(property_exists($added[1], 'name'));
        $this->assertNull($added[1]->name);
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testPortalCaseStreamShowsActiveStaffNamesAndRespectsUserNameAndAssignedUserFieldAcl(): void
    {
        $em = $this->getEntityManager();

        $portalDefault = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Portal Default Staff Names']);
        $portalHideUserNames = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Portal Hide User Names']);
        $portalHideAssigned = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Portal Hide AssignedUser']);
        $account = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Portal Case Account']);

        $activeAgent = $this->createUser([
            'userName' => 'portal-active-agent',
            'firstName' => 'Jane',
            'lastName' => 'Support',
            'gender' => 'Female',
            'isActive' => true,
        ]);

        $inactiveAgent = $this->createUser([
            'userName' => 'portal-inactive-agent',
            'firstName' => 'Former',
            'lastName' => 'Employee',
            'isActive' => false,
        ]);

        $portalUserDefault = $this->createUser([
            'userName' => 'portal-case-default',
            'firstName' => 'Customer',
            'lastName' => 'Default',
            'portalsIds' => [$portalDefault->getId()],
            'accountsIds' => [$account->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ], isPortal: true);

        $portalUserHideNames = $this->createUser([
            'userName' => 'portal-case-hide-names',
            'firstName' => 'Customer',
            'lastName' => 'HideNames',
            'portalsIds' => [$portalHideUserNames->getId()],
            'accountsIds' => [$account->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ], isPortal: true);

        $this->createUser([
            'userName' => 'portal-case-hide-assigned',
            'firstName' => 'Customer',
            'lastName' => 'HideAssigned',
            'portalsIds' => [$portalHideAssigned->getId()],
            'accountsIds' => [$account->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
            'fieldData' => [
                CaseObj::ENTITY_TYPE => [
                    'assignedUser' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
            ],
        ], isPortal: true);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Customer Support Ticket',
            'accountId' => $account->getId(),
        ], [SaveOption::SILENT => true]);

        $agentPost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $agentPost->setType(Note::TYPE_POST);
        $agentPost->setParent($case);
        $agentPost->setPost('We are looking into your ticket.');
        $em->saveEntity($agentPost, [SaveOption::CREATED_BY_ID => $activeAgent->getId(), SaveOption::SILENT => true]);

        $inactivePost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $inactivePost->setType(Note::TYPE_POST);
        $inactivePost->setParent($case);
        $inactivePost->setPost('Old note by inactive employee.');
        $em->saveEntity($inactivePost, [SaveOption::CREATED_BY_ID => $inactiveAgent->getId(), SaveOption::SILENT => true]);

        $systemPost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $systemPost->setType(Note::TYPE_POST);
        $systemPost->setParent($case);
        $systemPost->setPost('Automated message.');
        $em->saveEntity($systemPost, [SaveOption::CREATED_BY_ID => 'system', SaveOption::SILENT => true]);

        $ownPortalPost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $ownPortalPost->setType(Note::TYPE_POST);
        $ownPortalPost->setParent($case);
        $ownPortalPost->setPost('Customer follow-up.');
        $em->saveEntity($ownPortalPost, [SaveOption::CREATED_BY_ID => $portalUserHideNames->getId(), SaveOption::SILENT => true]);

        $assignNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $assignNote->setType(Note::TYPE_ASSIGN);
        $assignNote->setParent($case);
        $assignNote->setData((object) [
            Note::DATA_ATTR_ASSIGNED_USER_ID => $activeAgent->getId(),
            Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Stale Agent Name',
            Note::DATA_ATTR_ADDED_ASSIGNED_USERS => [
                (object) ['id' => $activeAgent->getId(), 'name' => 'Stale Agent Name'],
                (object) ['id' => $inactiveAgent->getId(), 'name' => 'Former Employee'],
            ],
        ]);
        $em->saveEntity($assignNote, [SaveOption::CREATED_BY_ID => $activeAgent->getId(), SaveOption::SILENT => true]);

        // 1. Default PortalRole (User.name allowed, User.gender=false via strictDefault, User.read=own mandatory):
        // Active support agent name MUST be visible on Case stream & direct Note read; gender/inactive/system scrubbed.
        $this->auth(userName: $portalUserDefault->getUserName(), portalId: $portalDefault->getId());
        $app = $this->createApplication(portalId: $portalDefault->getId(), reuse: true);
        $this->setApplication($app);

        $streamService = $this->getInjectableFactory()->create(RecordService::class);
        $notes = $streamService->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())->getCollection();

        $foundAgentPost = $this->findNoteById($notes, $agentPost->getId());
        $this->assertNotNull($foundAgentPost);
        $this->assertSame('Jane Support', $foundAgentPost->get('createdByName'));
        $this->assertNull($foundAgentPost->get('createdByGender'));

        $foundInactivePost = $this->findNoteById($notes, $inactivePost->getId());
        $this->assertNotNull($foundInactivePost);
        $this->assertNull($foundInactivePost->get('createdByName'));

        $foundSystemPost = $this->findNoteById($notes, $systemPost->getId());
        $this->assertNotNull($foundSystemPost);
        $this->assertNull($foundSystemPost->get('createdByName'));

        $foundAssign = $this->findNoteById($notes, $assignNote->getId());
        $this->assertNotNull($foundAssign);
        $this->assertSame('Jane Support', $foundAssign->get('createdByName'));
        $this->assertSame('Jane Support', $foundAssign->getData()->assignedUserName ?? null);
        $added = $foundAssign->getData()->addedAssignedUsers ?? [];
        $this->assertCount(2, $added);
        $this->assertSame('Jane Support', $added[0]->name ?? null);
        $this->assertTrue(property_exists($added[1], 'name'));
        $this->assertNull($added[1]->name);

        // Direct GET /Note/:id parity.
        $noteRecordService = $this->getContainer()->getByClass(RecordServiceContainer::class)->get(Note::ENTITY_TYPE);
        /** @var Note $directAgentPost */
        $directAgentPost = $noteRecordService->read($agentPost->getId(), ReadParams::create())->getEntity();
        $this->assertSame('Jane Support', $directAgentPost->get('createdByName'));
        $this->assertNull($directAgentPost->get('createdByGender'));

        // 2. Opt-out aclPortal metadata with User.name=false (scopes/User.json has no aclPortal:true so
        //    Portal\Acl\Table strips PortalRole fieldData.User; mandatory scopeFieldLevel governs User.name on Portal):
        //    staff names scrubbed; own name preserved.
        $this->authenticate(null);
        $this->getMetadata()->set('app', 'aclPortal', [
            'mandatory' => [
                'scopeFieldLevel' => [
                    User::ENTITY_TYPE => [
                        Field::NAME => false,
                    ],
                ],
            ],
        ]);
        $this->getMetadata()->save();

        try {
            $this->auth(userName: $portalUserHideNames->getUserName(), portalId: $portalHideUserNames->getId());
            $app = $this->createApplication(portalId: $portalHideUserNames->getId(), reuse: true);
            $this->setApplication($app);

            $hideNamesService = $this->getInjectableFactory()->create(RecordService::class);
            $hideNotes = $hideNamesService->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())->getCollection();

            $hiddenAgentPost = $this->findNoteById($hideNotes, $agentPost->getId());
            $this->assertNotNull($hiddenAgentPost);
            $this->assertNull($hiddenAgentPost->get('createdByName'));

            $hiddenAssign = $this->findNoteById($hideNotes, $assignNote->getId());
            $this->assertNotNull($hiddenAssign);
            $this->assertFalse(property_exists($hiddenAssign->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));
            $hiddenAdded = $hiddenAssign->getData()->addedAssignedUsers ?? [];
            $this->assertCount(2, $hiddenAdded);
            $this->assertTrue(property_exists($hiddenAdded[0], 'name'));
            $this->assertNull($hiddenAdded[0]->name);
            $this->assertTrue(property_exists($hiddenAdded[1], 'name'));
            $this->assertNull($hiddenAdded[1]->name);

            $ownPost = $this->findNoteById($hideNotes, $ownPortalPost->getId());
            $this->assertNotNull($ownPost);
            $this->assertSame('Customer HideNames', $ownPost->get('createdByName'));
        } finally {
            $this->authenticate(null);
            $this->getMetadata()->delete('app', 'aclPortal', ['mandatory.scopeFieldLevel.User.name']);
            $this->getMetadata()->save();
        }

        // 3. Opt-out PortalRole with Case.assignedUser=no: assignedUser scrubbed, createdByName preserved.
        $this->auth(userName: 'portal-case-hide-assigned', portalId: $portalHideAssigned->getId());
        $app = $this->createApplication(portalId: $portalHideAssigned->getId(), reuse: true);
        $this->setApplication($app);

        $hideAssignedService = $this->getInjectableFactory()->create(RecordService::class);
        $hideAssignedNotes = $hideAssignedService->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())->getCollection();

        $assignWithHiddenField = $this->findNoteById($hideAssignedNotes, $assignNote->getId());
        $this->assertNotNull($assignWithHiddenField);
        $this->assertSame('Jane Support', $assignWithHiddenField->get('createdByName'));
        $this->assertFalse(property_exists($assignWithHiddenField->getData(), Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($assignWithHiddenField->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));
    }

    /**
     * When a non-portal user has User.read = all and User.gender = yes but User.name = no,
     * resolving createdByGender into $resolvedByType[User] must NOT leak names into
     * TYPE_ASSIGN multi-assign arrays (addedAssignedUsers / assignedUsers).
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testCreatedByGenderResolutionDoesNotLeakMultiAssignNamesWhenUserNameFieldDenied(): void
    {
        $em = $this->getEntityManager();

        $authorWithGender = $this->createUser([
            'userName' => 'gender-author-secret-name',
            'firstName' => 'Secret',
            'lastName' => 'AuthorName',
            'gender' => 'Female',
            'isActive' => true,
        ]);

        $this->createUser('viewer-user-gender-yes-name-no', [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            'fieldData' => [
                User::ENTITY_TYPE => [
                    Field::NAME => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                    'gender' => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                    ],
                ],
            ],
        ]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Gender vs MultiAssign Redaction Case',
        ], [SaveOption::SILENT => true]);

        $assignNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $assignNote->setType(Note::TYPE_ASSIGN);
        $assignNote->setParent($case);
        $assignNote->setData((object) [
            Note::DATA_ATTR_ASSIGNED_USER_ID => $authorWithGender->getId(),
            Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Stale Name',
            Note::DATA_ATTR_ADDED_ASSIGNED_USERS => [
                (object) ['id' => $authorWithGender->getId(), 'name' => 'Stale Name'],
            ],
            Note::DATA_ATTR_ASSIGNED_USERS => [
                (object) ['id' => $authorWithGender->getId(), 'name' => 'Stale Name'],
            ],
        ]);
        $em->saveEntity($assignNote, [
            SaveOption::CREATED_BY_ID => $authorWithGender->getId(),
            SaveOption::SILENT => true,
        ]);

        $this->auth(userName: 'viewer-user-gender-yes-name-no');
        $this->reCreateApplication(reuse: true);

        $streamService = $this->getInjectableFactory()->create(RecordService::class);
        $notes = $streamService->find(CaseObj::ENTITY_TYPE, $case->getId(), SearchParams::create())->getCollection();

        $found = $this->findNoteById($notes, $assignNote->getId());
        $this->assertNotNull($found);
        $this->assertNull($found->get('createdByName'));
        $this->assertSame('Female', $found->get('createdByGender'));
        $this->assertFalse(property_exists($found->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));

        $added = $found->getData()->addedAssignedUsers ?? [];
        $this->assertCount(1, $added);
        $this->assertTrue(property_exists($added[0], 'name'));
        $this->assertNull($added[0]->name);

        $assigned = $found->getData()->assignedUsers ?? [];
        $this->assertCount(1, $assigned);
        $this->assertTrue(property_exists($assigned[0], 'name'));
        $this->assertNull($assigned[0]->name);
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
