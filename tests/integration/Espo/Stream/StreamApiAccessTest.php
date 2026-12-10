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
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\LinkMultiple;
use Espo\Core\Field\LinkParent;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Core\Select\SearchParams;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Entities\UserReaction;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Tools\Stream\Api\DeleteNotePin;
use Espo\Tools\Stream\Api\GetNoteReactors;
use Espo\Tools\Stream\Api\PostNotePin;
use Espo\Tools\Stream\RecordService;
use stdClass;
use tests\integration\Core\BaseTestCase;

class StreamApiAccessTest extends BaseTestCase
{
    private const string REACTION_LIKE = 'Like';

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testGetNoteReactorsFieldAclAndScopeAccess(): void
    {
        $em = $this->getEntityManager();

        $reactorAlpha = $this->createUser([
            User::FIELD_USER_NAME => 'reactor-alpha',
            'firstName' => 'Alpha',
            'lastName' => 'Person',
        ]);

        $reactorBeta = $this->createUser([
            User::FIELD_USER_NAME => 'reactor-beta',
            'firstName' => 'Beta',
            'lastName' => 'Person',
        ]);

        $this->createUser('reactors-viewer-full', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->createUser('reactors-viewer-no-name', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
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

        $this->createUser('reactors-viewer-no-username', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                User::ENTITY_TYPE => [
                    User::FIELD_USER_NAME => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        $this->createUser('reactors-viewer-no-user-scope', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                User::ENTITY_TYPE => false,
            ],
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Reactors Account']);

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($account)
            ->setPost('Reaction target');
        $em->saveEntity($note, [SaveOption::SILENT => true]);

        foreach ([$reactorAlpha, $reactorBeta] as $reactor) {
            $reaction = $em->getRDBRepositoryByClass(UserReaction::class)->getNew()
                ->setParent($note)
                ->setUser($reactor)
                ->setType(self::REACTION_LIKE);
            $em->saveEntity($reaction);
        }

        $routeParams = [
            'id' => $note->getId(),
            'type' => self::REACTION_LIKE,
        ];

        // 1. Positive control: full access returns id, name, userName (and strips extra caller select).
        $this->authenticate('reactors-viewer-full');

        $response = $this->getInjectableFactory()
            ->create(GetNoteReactors::class)
            ->process($this->createRequest(
                'GET',
                queryParams: ['select' => 'id,name,userName,password'],
                routeParams: $routeParams,
            ));

        /** @var stdClass $data */
        $data = json_decode((string) $response->getBody());

        $this->assertSame(2, $data->total);
        $this->assertCount(2, $data->list);
        $this->assertSame('reactor-alpha', $data->list[0]->userName);
        $this->assertSame('Alpha Person', $data->list[0]->name);
        $this->assertFalse(property_exists($data->list[0], 'password'));

        // 2. User.name = no: name must be omitted while id and userName remain; where on name is Forbidden.
        $this->authenticate('reactors-viewer-no-name');

        $response = $this->getInjectableFactory()
            ->create(GetNoteReactors::class)
            ->process($this->createRequest(
                'GET',
                queryParams: ['select' => 'id,name,userName'],
                routeParams: $routeParams,
            ));

        /** @var stdClass $data */
        $data = json_decode((string) $response->getBody());

        $this->assertSame(2, $data->total);
        $this->assertCount(2, $data->list);

        foreach ($data->list as $item) {
            $this->assertTrue(property_exists($item, 'id'));
            $this->assertTrue(property_exists($item, 'userName'));
            $this->assertFalse(property_exists($item, 'name'));
        }

        $whereNameJson = (string) json_encode([
            'where' => [
                [
                    'type' => 'equals',
                    'attribute' => Field::NAME,
                    'value' => 'Alpha Person',
                ],
            ],
        ]);

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(GetNoteReactors::class)
                ->process($this->createRequest(
                    'GET',
                    queryParams: ['searchParams' => $whereNameJson],
                    routeParams: $routeParams,
                )),
            'Filtering GetNoteReactors by forbidden User.name must be rejected.'
        );

        // 3. User.userName = no: userName must be omitted even when frontend sends orderBy=userName;
        //    where on userName is Forbidden.
        $this->authenticate('reactors-viewer-no-username');

        $response = $this->getInjectableFactory()
            ->create(GetNoteReactors::class)
            ->process($this->createRequest(
                'GET',
                queryParams: ['orderBy' => User::FIELD_USER_NAME, 'order' => 'asc', 'select' => 'id,name,userName'],
                routeParams: $routeParams,
            ));

        /** @var stdClass $data */
        $data = json_decode((string) $response->getBody());

        $this->assertSame(2, $data->total);
        $this->assertCount(2, $data->list);

        foreach ($data->list as $item) {
            $this->assertTrue(property_exists($item, 'id'));
            $this->assertTrue(property_exists($item, 'name'));
            $this->assertFalse(property_exists($item, 'userName'));
        }

        $whereUserNameJson = (string) json_encode([
            'where' => [
                [
                    'type' => 'equals',
                    'attribute' => User::FIELD_USER_NAME,
                    'value' => 'reactor-alpha',
                ],
            ],
        ]);

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(GetNoteReactors::class)
                ->process($this->createRequest(
                    'GET',
                    queryParams: ['searchParams' => $whereUserNameJson],
                    routeParams: $routeParams,
                )),
            'Filtering GetNoteReactors by forbidden User.userName must be rejected.'
        );

        // 4. User scope read = no: endpoint throws Forbidden.
        $this->authenticate('reactors-viewer-no-user-scope');

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(GetNoteReactors::class)
                ->process($this->createRequest('GET', routeParams: $routeParams)),
            'User without User read scope must not access GetNoteReactors.'
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testGetNoteReactorsPortalUserSeesOnlySelf(): void
    {
        $em = $this->getEntityManager();

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Reactors Portal']);
        $account = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Portal Account']);

        $internalReactor = $this->createUser([
            User::FIELD_USER_NAME => 'internal-reactor',
            'firstName' => 'Internal',
            'lastName' => 'Staff',
        ]);

        $portalUser = $this->createUser([
            User::FIELD_USER_NAME => 'portal-reactor',
            'firstName' => 'Portal',
            'lastName' => 'Customer',
            'portalsIds' => [$portal->getId()],
            'accountsIds' => [$account->getId()],
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ], isPortal: true);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Portal Case',
            'accountId' => $account->getId(),
        ], [SaveOption::SILENT => true]);

        $publicNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($case)
            ->setPost('Public post');
        $em->saveEntity($publicNote, [SaveOption::SILENT => true]);

        $internalNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($case)
            ->setPost('Internal post')
            ->setIsInternal(true);
        $em->saveEntity($internalNote, [SaveOption::SILENT => true]);

        foreach ([$internalReactor, $portalUser] as $reactor) {
            $reaction = $em->getRDBRepositoryByClass(UserReaction::class)->getNew()
                ->setParent($publicNote)
                ->setUser($reactor)
                ->setType(self::REACTION_LIKE);
            $em->saveEntity($reaction);
        }

        $internalReaction = $em->getRDBRepositoryByClass(UserReaction::class)->getNew()
            ->setParent($internalNote)
            ->setUser($internalReactor)
            ->setType(self::REACTION_LIKE);
        $em->saveEntity($internalReaction);

        $this->authenticatePortal('portal-reactor', $portal->getId());

        $response = $this->getInjectableFactory()
            ->create(GetNoteReactors::class)
            ->process($this->createRequest('GET', routeParams: [
                'id' => $publicNote->getId(),
                'type' => self::REACTION_LIKE,
            ]));

        /** @var stdClass $data */
        $data = json_decode((string) $response->getBody());

        $this->assertSame(1, $data->total);
        $this->assertCount(1, $data->list);
        $this->assertSame($portalUser->getId(), $data->list[0]->id);

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(GetNoteReactors::class)
                ->process($this->createRequest('GET', routeParams: [
                    'id' => $internalNote->getId(),
                    'type' => self::REACTION_LIKE,
                ])),
            'Portal user must not view reactors on an internal note.'
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testNotePinAndUnpinAccessControlAndInvalidParent(): void
    {
        $em = $this->getEntityManager();

        $this->createUser([
            User::FIELD_USER_NAME => 'pin-admin',
            'lastName' => 'Admin',
            User::FIELD_TYPE => User::TYPE_ADMIN,
        ]);

        $this->createUser('pin-no-stream', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
            ],
        ]);

        $this->createUser('pin-no-edit', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->createUser('pin-allowed', [
            Role::FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_EDIT => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $account = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Pin Account']);

        $note = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($account)
            ->setPost('Pin target')
            ->setIsPinned(false);
        $em->saveEntity($note, [SaveOption::SILENT => true]);

        $pinnedNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($account)
            ->setPost('Already pinned')
            ->setIsPinned(true);
        $em->saveEntity($pinnedNote, [SaveOption::SILENT => true]);

        // Note with deleted/non-existent parentType.
        $orphanNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent(LinkParent::create('NonExistentEntity', 'missing-parent-id'))
            ->setPost('Orphan post')
            ->setIsPinned(false);
        $em->saveEntity($orphanNote, [SaveOption::SKIP_HOOKS => true, SaveOption::SILENT => true]);

        $orphanPinnedNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent(LinkParent::create('NonExistentEntity', 'missing-parent-id'))
            ->setPost('Orphan pinned post')
            ->setIsPinned(true);
        $em->saveEntity($orphanPinnedNote, [SaveOption::SKIP_HOOKS => true, SaveOption::SILENT => true]);

        // Note whose parent is a scope without AccessEntityStreamChecker (Note itself).
        $nonStreamParentNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($note)
            ->setPost('Nested on non-stream parent')
            ->setIsPinned(false);
        $em->saveEntity($nonStreamParentNote, [SaveOption::SKIP_HOOKS => true, SaveOption::SILENT => true]);

        $nonStreamParentPinnedNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($note)
            ->setPost('Nested pinned on non-stream parent')
            ->setIsPinned(true);
        $em->saveEntity($nonStreamParentPinnedNote, [SaveOption::SKIP_HOOKS => true, SaveOption::SILENT => true]);

        // 1. User with edit=all but stream=no must receive Forbidden for both pin and unpin.
        $this->authenticate('pin-no-stream');

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $note->getId()])),
            'User without stream access must not pin a note.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteNotePin::class)
                ->process($this->createRequest('DELETE', routeParams: ['id' => $pinnedNote->getId()])),
            'User without stream access must not unpin a note.'
        );

        // 2. User with stream=all but edit=no must receive Forbidden for both pin and unpin.
        $this->authenticate('pin-no-edit');

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $note->getId()])),
            'User without parent edit access must not pin a note.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteNotePin::class)
                ->process($this->createRequest('DELETE', routeParams: ['id' => $pinnedNote->getId()])),
            'User without parent edit access must not unpin a note.'
        );

        // 3. Invalid parentType and non-stream parent scope must return Forbidden (never 500) even for Admin.
        $this->authenticate('pin-admin');

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $orphanNote->getId()])),
            'Invalid parentType must throw Forbidden instead of 500 on pin.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteNotePin::class)
                ->process($this->createRequest('DELETE', routeParams: ['id' => $orphanPinnedNote->getId()])),
            'Invalid parentType must throw Forbidden instead of 500 on unpin.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $nonStreamParentNote->getId()])),
            'Non-stream parent scope must throw Forbidden instead of NotImplemented on pin.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteNotePin::class)
                ->process($this->createRequest('DELETE', routeParams: ['id' => $nonStreamParentPinnedNote->getId()])),
            'Non-stream parent scope must throw Forbidden instead of NotImplemented on unpin.'
        );

        // 4. Positive control: user with edit=all and stream=all can pin and unpin.
        $this->authenticate('pin-allowed');

        $this->getInjectableFactory()
            ->create(PostNotePin::class)
            ->process($this->createRequest('POST', routeParams: ['id' => $note->getId()]));

        $reloaded = $this->getEntityManager()->getRDBRepositoryByClass(Note::class)->getById($note->getId());
        $this->assertNotNull($reloaded);
        $this->assertTrue($reloaded->isPinned());

        $this->getInjectableFactory()
            ->create(DeleteNotePin::class)
            ->process($this->createRequest('DELETE', routeParams: ['id' => $note->getId()]));

        $reloaded = $this->getEntityManager()->getRDBRepositoryByClass(Note::class)->getById($note->getId());
        $this->assertNotNull($reloaded);
        $this->assertFalse($reloaded->isPinned());
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testCallAndMeetingCheckEntityStreamForInvitedUsers(): void
    {
        $em = $this->getEntityManager();

        $owner = $this->createUser('activity-owner');

        $invitedTeamStream = $this->createUser('activity-invited-team-stream', [
            Role::FIELD_DATA => [
                Call::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_TEAM,
                ],
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_TEAM,
                ],
            ],
        ]);

        $uninvitedTeamStream = $this->createUser('activity-uninvited-team-stream', [
            Role::FIELD_DATA => [
                Call::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_TEAM,
                ],
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_TEAM,
                ],
            ],
        ]);

        $invitedNoStream = $this->createUser('activity-invited-no-stream', [
            Role::FIELD_DATA => [
                Call::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
                Meeting::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
            ],
        ]);

        $attendees = LinkMultiple::create()
            ->withAddedId($invitedTeamStream->getId())
            ->withAddedId($invitedNoStream->getId());

        $call = $em->getRDBRepositoryByClass(Call::class)->getNew()
            ->setName('Team Stream Call')
            ->setAssignedUser($owner)
            ->setUsers($attendees);
        $em->saveEntity($call, [SaveOption::SILENT => true]);

        $meeting = $em->getRDBRepositoryByClass(Meeting::class)->getNew()
            ->setName('Team Stream Meeting')
            ->setAssignedUser($owner)
            ->setUsers($attendees);
        $em->saveEntity($meeting, [SaveOption::SILENT => true]);

        $callNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($call)
            ->setPost('Call discussion');
        $em->saveEntity($callNote, [SaveOption::SILENT => true]);

        $meetingNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($meeting)
            ->setPost('Meeting discussion');
        $em->saveEntity($meetingNote, [SaveOption::SILENT => true]);

        $reloadedCall = $em->getRDBRepositoryByClass(Call::class)->getById($call->getId());
        $reloadedMeeting = $em->getRDBRepositoryByClass(Meeting::class)->getById($meeting->getId());
        $reloadedInvitedTeam = $em->getRDBRepositoryByClass(User::class)->getById($invitedTeamStream->getId());
        $reloadedUninvitedTeam = $em->getRDBRepositoryByClass(User::class)->getById($uninvitedTeamStream->getId());
        $reloadedInvitedNo = $em->getRDBRepositoryByClass(User::class)->getById($invitedNoStream->getId());

        $this->assertNotNull($reloadedCall);
        $this->assertNotNull($reloadedMeeting);
        $this->assertNotNull($reloadedInvitedTeam);
        $this->assertNotNull($reloadedUninvitedTeam);
        $this->assertNotNull($reloadedInvitedNo);

        $aclManager = $this->getContainer()->getByClass(AclManager::class);

        // read = all, stream = team: invited user MUST have stream access; non-invited MUST NOT.
        $this->assertTrue($aclManager->checkEntityStream($reloadedInvitedTeam, $reloadedCall));
        $this->assertTrue($aclManager->checkEntityStream($reloadedInvitedTeam, $reloadedMeeting));

        $this->assertFalse($aclManager->checkEntityStream($reloadedUninvitedTeam, $reloadedCall));
        $this->assertFalse($aclManager->checkEntityStream($reloadedUninvitedTeam, $reloadedMeeting));

        // read = team, stream = no: invited user MUST have read access, MUST NOT have stream access.
        $this->assertTrue($aclManager->checkEntityRead($reloadedInvitedNo, $reloadedCall));
        $this->assertTrue($aclManager->checkEntityRead($reloadedInvitedNo, $reloadedMeeting));
        $this->assertFalse($aclManager->checkEntityStream($reloadedInvitedNo, $reloadedCall));
        $this->assertFalse($aclManager->checkEntityStream($reloadedInvitedNo, $reloadedMeeting));

        // End-to-end Stream RecordService check for invited user with read = all, stream = team.
        $this->authenticate('activity-invited-team-stream');

        $streamRecordService = $this->getInjectableFactory()->create(RecordService::class);
        $callStream = $streamRecordService->find(Call::ENTITY_TYPE, $call->getId(), SearchParams::create());
        $meetingStream = $streamRecordService->find(Meeting::ENTITY_TYPE, $meeting->getId(), SearchParams::create());

        $this->assertGreaterThanOrEqual(1, $callStream->getTotal());
        $this->assertGreaterThanOrEqual(1, $meetingStream->getTotal());

        // End-to-end Stream RecordService check for invited user with read = team, stream = no.
        $this->authenticate('activity-invited-no-stream');

        $streamRecordService = $this->getInjectableFactory()->create(RecordService::class);

        $this->assertForbidden(
            fn () => $streamRecordService->find(Call::ENTITY_TYPE, $call->getId(), SearchParams::create()),
            'Invited user with Call stream=no must not read Call stream.'
        );

        $this->assertForbidden(
            fn () => $streamRecordService->find(Meeting::ENTITY_TYPE, $meeting->getId(), SearchParams::create()),
            'Invited user with Meeting stream=no must not read Meeting stream.'
        );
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
}
