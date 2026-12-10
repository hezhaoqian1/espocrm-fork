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

use Espo\Classes\RecordHooks\Note\AssignmentCheck;
use Espo\Classes\RecordHooks\Note\BeforeCreate;
use Espo\Core\Acl;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Entities\Note;
use Espo\Entities\Pipeline;
use Espo\Entities\Portal;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Campaign;
use Espo\Modules\Crm\Entities\CaseObj;
use tests\integration\Core\BaseTestCase;

class NoteWriteAccessTest extends BaseTestCase
{
    public function testPortalCannotCreateNoteWithoutStreamAccess(): void
    {
        $em = $this->getEntityManager();

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Main Portal']);
        $accountOwn = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Own Account']);
        $accountOther = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Other Account']);

        $noStreamPortalUser = $this->createUser([
            User::FIELD_USER_NAME => 'portal_no_stream',
            'portalsIds' => [$portal->getId()],
            'accountsIds' => [$accountOwn->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
            ],
        ], isPortal: true);

        $streamPortalUser = $this->createUser([
            User::FIELD_USER_NAME => 'portal_with_stream',
            'portalsIds' => [$portal->getId()],
            'accountsIds' => [$accountOwn->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ], isPortal: true);

        $ownCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Own Case',
            'accountId' => $accountOwn->getId(),
        ], [SaveOption::CREATED_BY_ID => $noStreamPortalUser->getId(), SaveOption::SILENT => true]);

        $otherCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Other Case',
            'accountId' => $accountOther->getId(),
        ], [SaveOption::SILENT => true]);

        $pipeline = $em->createEntity(Pipeline::ENTITY_TYPE, [
            Field::NAME => 'Sales Pipeline',
            Pipeline::FIELD_ENTITY_TYPE => CaseObj::ENTITY_TYPE,
            Pipeline::FIELD_FIELD => 'status',
        ], [SaveOption::SILENT => true]);

        $existingNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setParent($ownCase)
            ->setType(Note::TYPE_POST)
            ->setPost('Existing');
        $em->saveEntity($existingNote, [SaveOption::SILENT => true]);

        // 1. Portal user with Case.read=account, Case.stream=no MUST be blocked.
        $this->authenticatePortal('portal_no_stream', $portal->getId());
        $noteService = $this->getNoteService();
        $acl = $this->getContainer()->getByClass(Acl::class);

        $this->assertTrue($acl->checkEntityRead($ownCase));
        $this->assertFalse($acl->checkEntityStream($ownCase));

        $this->assertForbidden(fn () => $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Unauthorized portal post',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $ownCase->getId(),
        ], CreateParams::create()), 'Portal user with stream=no must not create Note on Case.');

        // Defense-in-depth: BeforeCreate hook itself must reject when parent lacks stream access.
        $beforeCreate = $this->getInjectableFactory()->create(BeforeCreate::class);
        $directNote = $this->getEntityManager()->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($ownCase)
            ->setPost('Direct hook bypass attempt');
        $this->assertForbidden(
            fn () => $beforeCreate->process($directNote),
            'BeforeCreate hook must enforce stream access, not only read access.'
        );

        // 2. Portal user with Case.stream=account: allowed on own Case, blocked on other/non-stream/invalid parents.
        $this->authenticatePortal('portal_with_stream', $portal->getId());
        $noteService = $this->getNoteService();

        // Positive control: own account Case with stream=account succeeds.
        $created = $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Legitimate portal comment',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $ownCase->getId(),
        ], CreateParams::create())->getEntity();

        $this->assertSame($ownCase->getId(), $created->getParentId());
        $this->assertNotEmpty($created->getId());

        // Foreign account Case blocked.
        $this->assertForbidden(fn () => $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Foreign case post',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $otherCase->getId(),
        ], CreateParams::create()), 'Portal user must not post to foreign account Case.');

        // Non-stream boolean-ACL entity (Pipeline is mandatory true in aclPortal.json) blocked.
        $this->assertForbidden(fn () => $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Pipeline post',
            'parentType' => Pipeline::ENTITY_TYPE,
            'parentId' => $pipeline->getId(),
        ], CreateParams::create()), 'Portal user must not post to non-stream boolean-ACL entity Pipeline.');

        // Non-existent entityType returns Forbidden/BadRequest (no 500 crash), and ACL + BeforeCreate fail closed directly.
        $this->assertForbiddenOrBadRequest(fn () => $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Bogus parent type',
            'parentType' => 'NonExistentEntityType',
            'parentId' => '123456',
        ], CreateParams::create()), 'Bogus parentType must be rejected without crashing.');

        $bogusPortalNote = $this->getEntityManager()->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->set('parentType', 'NonExistentEntityType')
            ->set('parentId', '123456')
            ->setPost('Bogus parent direct check');
        $this->assertFalse($this->getContainer()->getByClass(Acl::class)->checkEntityCreate($bogusPortalNote));
        $this->assertForbidden(
            fn () => $this->getInjectableFactory()->create(BeforeCreate::class)->process($bogusPortalNote),
            'BeforeCreate must reject bogus parentType without crashing.'
        );

        // CRED-only entity (Note as parent) returns Forbidden (no NotImplemented 500 crash).
        $this->assertForbidden(fn () => $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Nested note parent',
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $existingNote->getId(),
        ], CreateParams::create()), 'Note as parent must return Forbidden without NotImplemented crash.');

        // Half-linked parent (only parentType or only parentId) rejected.
        $this->assertForbiddenOrBadRequest(fn () => $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Only parentType',
            'parentType' => CaseObj::ENTITY_TYPE,
        ], CreateParams::create()), 'Half-linked parentType without parentId must be rejected.');

        $this->assertForbiddenOrBadRequest(fn () => $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Only parentId',
            'parentId' => $ownCase->getId(),
        ], CreateParams::create()), 'Half-linked parentId without parentType must be rejected.');
    }

    public function testPortalCannotCreateStandaloneNote(): void
    {
        $em = $this->getEntityManager();

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Portal Standalone']);

        $this->createUser([
            User::FIELD_USER_NAME => 'portal_standalone',
            'portalsIds' => [$portal->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_OWN,
                    Table::ACTION_STREAM => Table::LEVEL_OWN,
                ],
            ],
        ], isPortal: true);

        $this->authenticatePortal('portal_standalone', $portal->getId());
        $noteService = $this->getNoteService();

        $this->assertForbidden(fn () => $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Standalone self post from portal',
            'targetType' => Note::TARGET_SELF,
        ], CreateParams::create()), 'Portal user must not create standalone targetType=self Note.');

        $this->assertForbidden(fn () => $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Orphan post from portal without targetType',
        ], CreateParams::create()), 'Portal user must not create orphan standalone Note.');

        $this->assertForbidden(fn () => $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Global post from portal',
            'targetType' => Note::TARGET_ALL,
        ], CreateParams::create()), 'Portal user must not create global Note.');

        $this->assertForbidden(fn () => $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Portal broadcast from portal user',
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => [$portal->getId()],
        ], CreateParams::create()), 'Portal user must not create TARGET_PORTALS Note.');
    }

    public function testPortalCannotEditOrDeleteOwnNoteAfterParentAccessRevokedOrMarkedInternal(): void
    {
        $em = $this->getEntityManager();

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Portal Edit']);
        $accountOwn = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Own Account']);
        $accountOther = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Other Account']);

        $portalUser = $this->createUser([
            User::FIELD_USER_NAME => 'portal_editor',
            'portalsIds' => [$portal->getId()],
            'accountsIds' => [$accountOwn->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ], isPortal: true);

        $revokedCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Revoked Case',
            'accountId' => $accountOwn->getId(),
        ], [SaveOption::SILENT => true]);

        $activeCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Active Case',
            'accountId' => $accountOwn->getId(),
        ], [SaveOption::SILENT => true]);

        // Seed 3 notes authored by portalUser on both cases while they have access.
        $noteOnRevokedCase = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setPost('Initial comment on case soon revoked')
            ->setParent($revokedCase);
        $em->saveEntity($noteOnRevokedCase, [SaveOption::CREATED_BY_ID => $portalUser->getId(), SaveOption::SILENT => true]);

        $noteMarkedInternal = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setPost('Comment soon marked internal')
            ->setParent($activeCase);
        $em->saveEntity($noteMarkedInternal, [SaveOption::CREATED_BY_ID => $portalUser->getId(), SaveOption::SILENT => true]);

        $noteStillAccessible = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setPost('Accessible comment')
            ->setParent($activeCase);
        $em->saveEntity($noteStillAccessible, [SaveOption::CREATED_BY_ID => $portalUser->getId(), SaveOption::SILENT => true]);

        // Admin revokes access to revokedCase (moves it to other account) and marks noteMarkedInternal internal.
        $revokedCase->set('accountId', $accountOther->getId());
        $em->saveEntity($revokedCase, [SaveOption::SILENT => true]);

        $noteMarkedInternal->setIsInternal(true);
        $em->saveEntity($noteMarkedInternal, [SaveOption::SILENT => true]);

        // Re-authenticate as portal user.
        $this->authenticatePortal('portal_editor', $portal->getId());
        $noteService = $this->getNoteService();
        $acl = $this->getContainer()->getByClass(Acl::class);

        $freshRevokedNote = $this->getEntityManager()->getRDBRepositoryByClass(Note::class)->getById($noteOnRevokedCase->getId());
        $freshInternalNote = $this->getEntityManager()->getRDBRepositoryByClass(Note::class)->getById($noteMarkedInternal->getId());
        $this->assertNotNull($freshRevokedNote);
        $this->assertNotNull($freshInternalNote);
        $this->assertSame($portalUser->getId(), $freshRevokedNote->getCreatedById());
        $this->assertFalse($acl->checkEntityRead($freshRevokedNote));
        $this->assertFalse($acl->checkEntityRead($freshInternalNote));

        // Update and delete on revoked parent MUST be Forbidden.
        $this->assertForbidden(fn () => $noteService->update($noteOnRevokedCase->getId(), (object) [
            'post' => 'Tampered after revoke',
        ], UpdateParams::create()), 'Portal user must not edit own Note after parent access revoked.');

        $this->assertForbidden(
            fn () => $noteService->delete($noteOnRevokedCase->getId(), DeleteParams::create()),
            'Portal user must not delete own Note after parent access revoked.'
        );

        // Update and delete on internal note MUST be Forbidden.
        $this->assertForbidden(fn () => $noteService->update($noteMarkedInternal->getId(), (object) [
            'post' => 'Tampered internal note',
        ], UpdateParams::create()), 'Portal user must not edit own Note after marked internal.');

        $this->assertForbidden(
            fn () => $noteService->delete($noteMarkedInternal->getId(), DeleteParams::create()),
            'Portal user must not delete own Note after marked internal.'
        );

        // Positive control: still-accessible own note CAN be updated and deleted.
        $updated = $noteService->update($noteStillAccessible->getId(), (object) [
            'post' => 'Legitimately updated comment',
        ], UpdateParams::create())->getEntity();
        $this->assertSame('Legitimately updated comment', $updated->getPost());

        $noteService->delete($noteStillAccessible->getId(), DeleteParams::create());
        $this->assertNull($this->getEntityManager()->getRDBRepositoryByClass(Note::class)->getById($noteStillAccessible->getId()));
    }

    public function testInternalUserNoteCreateEditDeleteEnforcement(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Team B']);

        $staff = $this->createUser([
            User::FIELD_USER_NAME => 'staff_note_writer',
            'teamsIds' => [$teamA->getId()],
        ], [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                    Table::ACTION_STREAM => Table::LEVEL_TEAM,
                ],
                Campaign::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $noStreamStaff = $this->createUser('staff_no_stream', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
            ],
        ]);

        $accountTeamA = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Account Team A',
            'teamsIds' => [$teamA->getId()],
        ], [SaveOption::SILENT => true]);

        $campaign = $em->createEntity(Campaign::ENTITY_TYPE, [
            Field::NAME => 'Non-Stream Campaign',
        ], [SaveOption::SILENT => true]);

        $existingNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setParent($accountTeamA)
            ->setType(Note::TYPE_POST)
            ->setPost('Existing');
        $em->saveEntity($existingNote, [SaveOption::SILENT => true]);

        // 1. User with Account.read=all, Account.stream=no cannot create Note on Account.
        $this->authenticate($noStreamStaff->getUserName());
        $noteService = $this->getNoteService();

        $this->assertForbidden(fn () => $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'No stream access',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $accountTeamA->getId(),
        ], CreateParams::create()), 'Internal user with stream=no must not create Note on Account.');

        // 2. Staff with Team A stream access creates Note, plus invalid parent checks.
        $this->authenticate($staff->getUserName());
        $noteService = $this->getNoteService();

        $createdOnAccount = $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Team A note',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => $accountTeamA->getId(),
        ], CreateParams::create())->getEntity();

        // Positive control: internal user can create standalone TARGET_SELF note.
        $selfNote = $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'My personal memo',
            'targetType' => Note::TARGET_SELF,
        ], CreateParams::create())->getEntity();
        $this->assertSame(Note::TARGET_SELF, $selfNote->getTargetType());

        // Non-stream entity Campaign blocked.
        $this->assertForbidden(fn () => $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Campaign post',
            'parentType' => Campaign::ENTITY_TYPE,
            'parentId' => $campaign->getId(),
        ], CreateParams::create()), 'Internal user must not post Note to non-stream entity Campaign.');

        // Bogus parentType returns Forbidden/BadRequest (not 500), and ACL + BeforeCreate fail closed directly.
        $this->assertForbiddenOrBadRequest(fn () => $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Bogus parent',
            'parentType' => 'NonExistentScopeXyz',
            'parentId' => '999',
        ], CreateParams::create()), 'Bogus parentType must be rejected.');

        $bogusStaffNote = $this->getEntityManager()->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->set('parentType', 'NonExistentScopeXyz')
            ->set('parentId', '999')
            ->setPost('Bogus parent direct check');
        $this->assertFalse($this->getContainer()->getByClass(Acl::class)->checkEntityCreate($bogusStaffNote));
        $this->assertForbidden(
            fn () => $this->getInjectableFactory()->create(BeforeCreate::class)->process($bogusStaffNote),
            'BeforeCreate must reject bogus parentType without crashing.'
        );

        // CRED-only entity (Note) as parent returns Forbidden (not NotImplemented 500).
        $this->assertForbidden(fn () => $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Nested note',
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $existingNote->getId(),
        ], CreateParams::create()), 'Note as parent must return Forbidden.');

        // Half-linked parent rejected.
        $this->assertForbiddenOrBadRequest(fn () => $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Half parentType',
            'parentType' => Account::ENTITY_TYPE,
        ], CreateParams::create()), 'Half-linked parentType must be rejected.');

        $this->assertForbiddenOrBadRequest(fn () => $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Half parentId',
            'parentId' => $accountTeamA->getId(),
        ], CreateParams::create()), 'Half-linked parentId must be rejected.');

        // Positive control: staff CAN edit their own note while still in Team A.
        $updated = $noteService->update($createdOnAccount->getId(), (object) [
            'post' => 'Team A note edited',
        ], UpdateParams::create())->getEntity();
        $this->assertSame('Team A note edited', $updated->getPost());

        // System user moves accountTeamA to Team B -> staff loses stream access.
        $this->authenticate(null);
        $em = $this->getEntityManager();
        $accountReloaded = $em->getEntityById(Account::ENTITY_TYPE, $accountTeamA->getId());
        $this->assertNotNull($accountReloaded);
        $accountReloaded->set('teamsIds', [$teamB->getId()]);
        $em->saveEntity($accountReloaded, [SaveOption::SILENT => true]);

        // Re-authenticate as staff: edit and delete on revoked parent MUST be Forbidden.
        $this->authenticate($staff->getUserName());
        $noteService = $this->getNoteService();

        $this->assertForbidden(fn () => $noteService->update($createdOnAccount->getId(), (object) [
            'post' => 'Tampered after team removal',
        ], UpdateParams::create()), 'Internal user must not edit own Note after losing parent stream access.');

        $this->assertForbidden(
            fn () => $noteService->delete($createdOnAccount->getId(), DeleteParams::create()),
            'Internal user must not delete own Note after losing parent stream access.'
        );

        // Positive control: standalone TARGET_SELF note is still editable & deletable by its author.
        $selfUpdated = $noteService->update($selfNote->getId(), (object) [
            'post' => 'Updated personal memo',
        ], UpdateParams::create())->getEntity();
        $this->assertSame('Updated personal memo', $selfUpdated->getPost());
        $noteService->delete($selfNote->getId(), DeleteParams::create());
    }

    public function testAssignmentCheckBlocksNonExistentUsersBypass(): void
    {
        $em = $this->getEntityManager();

        $teamA = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Msg Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'Msg Team B']);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Msg Portal']);

        $portalTarget = $this->createUser([
            User::FIELD_USER_NAME => 'msg_portal_target',
            'portalsIds' => [$portal->getId()],
        ], [], isPortal: true);

        $sameTeamUser = $this->createUser([
            User::FIELD_USER_NAME => 'msg_same_team',
            'teamsIds' => [$teamA->getId()],
        ]);

        $otherTeamUser = $this->createUser([
            User::FIELD_USER_NAME => 'msg_other_team',
            'teamsIds' => [$teamB->getId()],
        ]);

        $noMsgNoPortalUser = $this->createUser('msg_no_portal_no', [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Permission::MESSAGE . 'Permission' => Table::LEVEL_NO,
            Permission::PORTAL . 'Permission' => Table::LEVEL_NO,
        ]);

        $noMsgYesPortalUser = $this->createUser('msg_no_portal_yes', [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Permission::MESSAGE . 'Permission' => Table::LEVEL_NO,
            Permission::PORTAL . 'Permission' => Table::LEVEL_YES,
        ]);

        $teamMsgUser = $this->createUser([
            User::FIELD_USER_NAME => 'msg_team_user',
            'teamsIds' => [$teamA->getId()],
        ], [
            Role::FIELD_DATA => [
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Permission::MESSAGE . 'Permission' => Table::LEVEL_TEAM,
            Permission::PORTAL . 'Permission' => Table::LEVEL_NO,
        ]);

        // 1. messagePermission=no, portalPermission=no: nonexistent user ID MUST NOT bypass AssignmentCheck.
        $this->authenticate($noMsgNoPortalUser->getUserName());
        $noteService = $this->getNoteService();
        $assignmentCheck = $this->getInjectableFactory()->create(AssignmentCheck::class);

        $ghostNote = $this->getEntityManager()->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setPost('Ghost user bypass')
            ->set('targetType', Note::TARGET_USERS)
            ->setUsersIds(['nonexistent-user-id-001']);

        $this->assertForbidden(
            fn () => $assignmentCheck->process($ghostNote),
            'AssignmentCheck must reject nonexistent usersIds when messagePermission=no.'
        );

        $this->assertForbidden(fn () => $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Ghost user bypass',
            'targetType' => Note::TARGET_USERS,
            'usersIds' => ['nonexistent-user-id-001'],
        ], CreateParams::create()), 'Nonexistent usersIds must not bypass messagePermission=no.');

        // Positive control: posting to self via TARGET_USERS is still allowed.
        $selfDm = $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Self DM',
            'targetType' => Note::TARGET_USERS,
            'usersIds' => [$noMsgNoPortalUser->getId()],
        ], CreateParams::create())->getEntity();
        $this->assertSame(Note::TARGET_USERS, $selfDm->getTargetType());

        // 2. messagePermission=no, portalPermission=yes: mixed portal + nonexistent ID must fail; valid portal succeeds.
        $this->authenticate($noMsgYesPortalUser->getUserName());
        $noteService = $this->getNoteService();
        $assignmentCheck = $this->getInjectableFactory()->create(AssignmentCheck::class);

        $mixedGhostNote = $this->getEntityManager()->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setPost('Mixed ghost user bypass')
            ->set('targetType', Note::TARGET_USERS)
            ->setUsersIds([$portalTarget->getId(), 'nonexistent-user-id-002']);

        $this->assertForbidden(
            fn () => $assignmentCheck->process($mixedGhostNote),
            'AssignmentCheck must reject mixed valid portal + nonexistent user ID.'
        );

        $validPortalDm = $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Valid portal DM',
            'targetType' => Note::TARGET_USERS,
            'usersIds' => [$portalTarget->getId()],
        ], CreateParams::create())->getEntity();
        $this->assertSame(Note::TARGET_USERS, $validPortalDm->getTargetType());

        // 3. messagePermission=team: nonexistent user ID and foreign team user must fail; same team user succeeds.
        $this->authenticate($teamMsgUser->getUserName());
        $noteService = $this->getNoteService();
        $assignmentCheck = $this->getInjectableFactory()->create(AssignmentCheck::class);

        $teamGhostNote = $this->getEntityManager()->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setPost('Team ghost user bypass')
            ->set('targetType', Note::TARGET_USERS)
            ->setUsersIds(['nonexistent-user-id-003']);

        $this->assertForbidden(
            fn () => $assignmentCheck->process($teamGhostNote),
            'AssignmentCheck must reject nonexistent usersIds under messagePermission=team.'
        );

        $this->assertForbidden(fn () => $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Foreign team user',
            'targetType' => Note::TARGET_USERS,
            'usersIds' => [$otherTeamUser->getId()],
        ], CreateParams::create()), 'Foreign team user must be rejected.');

        $sameTeamDm = $noteService->create((object) [
            'type' => Note::TYPE_POST,
            'post' => 'Valid same-team DM',
            'targetType' => Note::TARGET_USERS,
            'usersIds' => [$sameTeamUser->getId()],
        ], CreateParams::create())->getEntity();
        $this->assertSame(Note::TARGET_USERS, $sameTeamDm->getTargetType());
    }

    private function authenticatePortal(string $userName, string $portalId): void
    {
        $this->auth(
            userName: $userName,
            portalId: $portalId,
        );

        $app = $this->createApplication(
            portalId: $portalId,
            reuse: true,
        );

        $this->setApplication($app);
    }

    /**
     * @return RecordService<Note>
     */
    private function getNoteService(): RecordService
    {
        return $this->getContainer()
            ->getByClass(ServiceContainer::class)
            ->getByClass(Note::class);
    }

    private function assertForbidden(callable $callback, string $message): void
    {
        try {
            $callback();
        } catch (Forbidden) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail($message . ' (Expected Forbidden, but no Forbidden was thrown.)');
    }

    private function assertForbiddenOrBadRequest(callable $callback, string $message): void
    {
        try {
            $callback();
        } catch (Forbidden | BadRequest) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail($message . ' (Expected Forbidden or BadRequest, but neither was thrown.)');
    }
}
