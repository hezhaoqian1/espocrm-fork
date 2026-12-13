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
use Espo\Entities\Preferences;
use Espo\Entities\Role;
use Espo\Entities\Settings;
use Espo\Entities\User;
use Espo\Entities\UserReaction;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Document;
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

        $reactorOne = $this->createUser([
            User::FIELD_USER_NAME => 'reactor-placeholder-1',
            'firstName' => 'Placeholder',
            'lastName' => 'One',
        ]);

        $reactorTwo = $this->createUser([
            User::FIELD_USER_NAME => 'reactor-placeholder-2',
            'firstName' => 'Placeholder',
            'lastName' => 'Two',
        ]);

        // Force id ASC order to be strictly opposite to userName ASC and name ASC so fallback
        // ordering by id cannot pass by coincidence.
        if (strcmp($reactorOne->getId(), $reactorTwo->getId()) < 0) {
            $smallerIdReactor = $reactorOne;
            $largerIdReactor = $reactorTwo;
        } else {
            $smallerIdReactor = $reactorTwo;
            $largerIdReactor = $reactorOne;
        }

        $smallerIdReactor
            ->set(User::FIELD_USER_NAME, 'reactor-zulu')
            ->set('firstName', 'Zulu')
            ->set('lastName', 'Person');
        $em->saveEntity($smallerIdReactor, [SaveOption::SILENT => true]);

        $largerIdReactor
            ->set(User::FIELD_USER_NAME, 'reactor-alpha')
            ->set('firstName', 'Alpha')
            ->set('lastName', 'Person');
        $em->saveEntity($largerIdReactor, [SaveOption::SILENT => true]);

        $reactorAlpha = $largerIdReactor;
        $reactorBeta = $smallerIdReactor;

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
        $this->assertSame([$reactorAlpha->getId(), $reactorBeta->getId()], [$data->list[0]->id, $data->list[1]->id]);
        $this->assertSame('reactor-alpha', $data->list[0]->userName);
        $this->assertSame('Alpha Person', $data->list[0]->name);
        $this->assertFalse(property_exists($data->list[0], 'password'));

        // Positive control: textFilter works when all textFilterFields are readable.
        $filteredResponse = $this->getInjectableFactory()
            ->create(GetNoteReactors::class)
            ->process($this->createRequest(
                'GET',
                queryParams: ['textFilter' => 'reactor-alpha'],
                routeParams: $routeParams,
            ));

        /** @var stdClass $filteredData */
        $filteredData = json_decode((string) $filteredResponse->getBody());

        $this->assertSame(1, $filteredData->total);
        $this->assertCount(1, $filteredData->list);
        $this->assertSame($reactorAlpha->getId(), $filteredData->list[0]->id);

        // 2. User.name = no: name must be omitted while id and userName remain; where and textFilter are Forbidden.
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
        $this->assertSame([$reactorAlpha->getId(), $reactorBeta->getId()], [$data->list[0]->id, $data->list[1]->id]);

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

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(GetNoteReactors::class)
                ->process($this->createRequest(
                    'GET',
                    queryParams: ['textFilter' => 'Alpha'],
                    routeParams: $routeParams,
                )),
            'textFilter must be rejected when User.name is forbidden.',
            'Text filter is not allowed.'
        );

        // 3. User.userName = no: userName must be omitted even when frontend sends orderBy=userName,
        //    and order must fall back to id (strictly opposite to userName ASC); where/textFilter are Forbidden.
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
        $this->assertSame(
            [$smallerIdReactor->getId(), $largerIdReactor->getId()],
            [$data->list[0]->id, $data->list[1]->id],
            'GetNoteReactors must order by id ASC rather than forbidden userName ASC.'
        );

        foreach ($data->list as $item) {
            $this->assertTrue(property_exists($item, 'id'));
            $this->assertTrue(property_exists($item, 'name'));
            $this->assertFalse(property_exists($item, 'userName'));
        }

        $descResponse = $this->getInjectableFactory()
            ->create(GetNoteReactors::class)
            ->process($this->createRequest(
                'GET',
                queryParams: ['orderBy' => User::FIELD_USER_NAME, 'order' => 'desc'],
                routeParams: $routeParams,
            ));

        /** @var stdClass $descData */
        $descData = json_decode((string) $descResponse->getBody());

        $this->assertSame(
            [$largerIdReactor->getId(), $smallerIdReactor->getId()],
            [$descData->list[0]->id, $descData->list[1]->id],
            'GetNoteReactors must order by id DESC when order=desc and userName is forbidden.'
        );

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

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(GetNoteReactors::class)
                ->process($this->createRequest(
                    'GET',
                    queryParams: ['textFilter' => 'reactor-alpha'],
                    routeParams: $routeParams,
                )),
            'textFilter must be rejected when User.userName is forbidden.',
            'Text filter is not allowed.'
        );

        // 4. Custom User.collection.orderBy = name + User.name = no: must fall back to id ASC,
        //    while full-access viewer still gets name ASC order.
        $metadata = $this->getMetadata();
        $originalOrderBy = $metadata->get(['entityDefs', User::ENTITY_TYPE, 'collection', 'orderBy']);

        $metadata->set('entityDefs', User::ENTITY_TYPE, [
            'collection' => [
                'orderBy' => Field::NAME,
            ],
        ]);
        $metadata->save();

        try {
            $this->authenticate('reactors-viewer-full');

            $fullCustomOrderResponse = $this->getInjectableFactory()
                ->create(GetNoteReactors::class)
                ->process($this->createRequest('GET', routeParams: $routeParams));

            /** @var stdClass $fullCustomOrderData */
            $fullCustomOrderData = json_decode((string) $fullCustomOrderResponse->getBody());

            $this->assertSame(
                [$reactorAlpha->getId(), $reactorBeta->getId()],
                [$fullCustomOrderData->list[0]->id, $fullCustomOrderData->list[1]->id],
                'Full-access user should receive custom User.collection.orderBy=name ASC order.'
            );

            $this->authenticate('reactors-viewer-no-name');

            $restrictedCustomOrderResponse = $this->getInjectableFactory()
                ->create(GetNoteReactors::class)
                ->process($this->createRequest('GET', routeParams: $routeParams));

            /** @var stdClass $restrictedCustomOrderData */
            $restrictedCustomOrderData = json_decode((string) $restrictedCustomOrderResponse->getBody());

            $this->assertSame(
                [$smallerIdReactor->getId(), $largerIdReactor->getId()],
                [$restrictedCustomOrderData->list[0]->id, $restrictedCustomOrderData->list[1]->id],
                'User with User.name=no must fall back to id ASC when User.collection.orderBy=name.'
            );

            foreach ($restrictedCustomOrderData->list as $item) {
                $this->assertFalse(property_exists($item, 'name'));
            }
        } finally {
            $metadata->set('entityDefs', User::ENTITY_TYPE, [
                'collection' => [
                    'orderBy' => $originalOrderBy,
                ],
            ]);
            $metadata->save();
        }

        // 5. User scope read = no: endpoint throws Forbidden.
        $this->authenticate('reactors-viewer-no-user-scope');

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(GetNoteReactors::class)
                ->process($this->createRequest('GET', routeParams: $routeParams)),
            'User without User read scope must not access GetNoteReactors.',
            'No read access.'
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

        $adminUser = $this->createUser([
            User::FIELD_USER_NAME => 'pin-admin',
            'lastName' => 'Admin',
            User::FIELD_TYPE => User::TYPE_ADMIN,
        ]);

        $superAdminUser = $this->createUser([
            User::FIELD_USER_NAME => 'pin-super-admin',
            'lastName' => 'SuperAdmin',
            User::FIELD_TYPE => User::TYPE_SUPER_ADMIN,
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

        // Notes targeting Settings (non-getById repo), Preferences (non-RDB repo), and Document (no stream).
        $settingsNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent(LinkParent::create(Settings::ENTITY_TYPE, '1'))
            ->setPost('Settings parent post')
            ->setIsPinned(false);
        $em->saveEntity($settingsNote, [SaveOption::SKIP_HOOKS => true, SaveOption::SILENT => true]);

        $settingsPinnedNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent(LinkParent::create(Settings::ENTITY_TYPE, '1'))
            ->setPost('Settings parent pinned post')
            ->setIsPinned(true);
        $em->saveEntity($settingsPinnedNote, [SaveOption::SKIP_HOOKS => true, SaveOption::SILENT => true]);

        $preferencesNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent(LinkParent::create(Preferences::ENTITY_TYPE, $adminUser->getId()))
            ->setPost('Preferences parent post')
            ->setIsPinned(false);
        $em->saveEntity($preferencesNote, [SaveOption::SKIP_HOOKS => true, SaveOption::SILENT => true]);

        $preferencesPinnedNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent(LinkParent::create(Preferences::ENTITY_TYPE, $adminUser->getId()))
            ->setPost('Preferences parent pinned post')
            ->setIsPinned(true);
        $em->saveEntity($preferencesPinnedNote, [SaveOption::SKIP_HOOKS => true, SaveOption::SILENT => true]);

        $document = $em->createEntity(Document::ENTITY_TYPE, [Field::NAME => 'Pin Non-Stream Document']);

        $documentNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($document)
            ->setPost('Document parent post')
            ->setIsPinned(false);
        $em->saveEntity($documentNote, [SaveOption::SKIP_HOOKS => true, SaveOption::SILENT => true]);

        $documentPinnedNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($document)
            ->setPost('Document parent pinned post')
            ->setIsPinned(true);
        $em->saveEntity($documentPinnedNote, [SaveOption::SKIP_HOOKS => true, SaveOption::SILENT => true]);

        $superAdminParentNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($superAdminUser)
            ->setPost('Super-admin parent post')
            ->setIsPinned(false);
        $em->saveEntity($superAdminParentNote, [SaveOption::SKIP_HOOKS => true, SaveOption::SILENT => true]);

        // 1. User with edit=all but stream=no must receive Forbidden for both pin and unpin.
        $this->authenticate('pin-no-stream');

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $note->getId()])),
            'User without stream access must not pin a note.',
            'No read access.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteNotePin::class)
                ->process($this->createRequest('DELETE', routeParams: ['id' => $pinnedNote->getId()])),
            'User without stream access must not unpin a note.',
            'No read access.'
        );

        // 2. User with stream=all but edit=no must receive Forbidden for both pin and unpin.
        $this->authenticate('pin-no-edit');

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $note->getId()])),
            'User without parent edit access must not pin a note.',
            'No parent edit access.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteNotePin::class)
                ->process($this->createRequest('DELETE', routeParams: ['id' => $pinnedNote->getId()])),
            'User without parent edit access must not unpin a note.',
            'No parent edit access.'
        );

        // 3a. Invalid parentType, non-RDB (Preferences), Settings, and non-stream (Note/Document) parents
        //     must return Forbidden (never 500 or 200) even for Super-Admin (passing checkEntityRead).
        $this->authenticate('pin-super-admin');

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $orphanNote->getId()])),
            'Invalid parentType must throw Forbidden instead of 500 on pin.',
            'No parent stream.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteNotePin::class)
                ->process($this->createRequest('DELETE', routeParams: ['id' => $orphanPinnedNote->getId()])),
            'Invalid parentType must throw Forbidden instead of 500 on unpin.',
            'No parent stream.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $nonStreamParentNote->getId()])),
            'Non-stream parent scope must throw Forbidden instead of NotImplemented on pin.',
            'No parent stream.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteNotePin::class)
                ->process($this->createRequest('DELETE', routeParams: ['id' => $nonStreamParentPinnedNote->getId()])),
            'Non-stream parent scope must throw Forbidden instead of NotImplemented on unpin.',
            'No parent stream.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $settingsNote->getId()])),
            'Settings parent must throw Forbidden instead of 500 on pin.',
            'No parent stream.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteNotePin::class)
                ->process($this->createRequest('DELETE', routeParams: ['id' => $settingsPinnedNote->getId()])),
            'Settings parent must throw Forbidden instead of 500 on unpin.',
            'No parent stream.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $preferencesNote->getId()])),
            'Preferences parent must throw Forbidden instead of 200 on pin.',
            'No parent stream.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteNotePin::class)
                ->process($this->createRequest('DELETE', routeParams: ['id' => $preferencesPinnedNote->getId()])),
            'Preferences parent must throw Forbidden instead of 200 on unpin.',
            'No parent stream.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $documentNote->getId()])),
            'Document (no stream) parent must throw Forbidden instead of 200 on pin.',
            'No parent stream.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteNotePin::class)
                ->process($this->createRequest('DELETE', routeParams: ['id' => $documentPinnedNote->getId()])),
            'Document (no stream) parent must throw Forbidden instead of 200 on unpin.',
            'No parent stream.'
        );

        // 3b. Regular Admin must NOT bypass Note::checkEntityRead() on invalid/non-RDB or super-admin parents,
        //     and must still receive Forbidden('No parent stream.') on valid-RDB non-stream parents.
        $this->authenticate('pin-admin');

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $orphanNote->getId()])),
            'Regular admin must fail Note::checkEntityRead on invalid parentType.',
            'No read access.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteNotePin::class)
                ->process($this->createRequest('DELETE', routeParams: ['id' => $orphanPinnedNote->getId()])),
            'Regular admin must fail Note::checkEntityRead on invalid parentType unpin.',
            'No read access.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $settingsNote->getId()])),
            'Regular admin must fail Note::checkEntityRead on Settings parent.',
            'No read access.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $preferencesNote->getId()])),
            'Regular admin must fail Note::checkEntityRead on Preferences parent.',
            'No read access.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $superAdminParentNote->getId()])),
            'Regular admin must fail Note::checkEntityRead on super-admin User parent.',
            'No read access.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $nonStreamParentNote->getId()])),
            'Regular admin on valid-RDB non-stream Note parent must get No parent stream.',
            'No parent stream.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $documentNote->getId()])),
            'Regular admin on valid-RDB non-stream Document parent must get No parent stream.',
            'No parent stream.'
        );

        // 4. Positive control & non-Admin Settings crash guard.
        $this->authenticate('pin-allowed');

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $settingsNote->getId()])),
            'Non-admin must get Forbidden instead of SQL error for Settings parent on pin.',
            'No read access.'
        );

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
    public function testNotePinPortalUserAccessAndNoInternalPinnedCountLeak(): void
    {
        $em = $this->getEntityManager();

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Pin Portal']);
        $account = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Pin Portal Account']);

        $this->createUser([
            User::FIELD_USER_NAME => 'portal-pin-no-edit',
            'lastName' => 'NoEdit',
            'portalsIds' => [$portal->getId()],
            'accountsIds' => [$account->getId()],
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ], isPortal: true);

        $this->createUser([
            User::FIELD_USER_NAME => 'portal-pin-editor',
            'lastName' => 'Editor',
            'portalsIds' => [$portal->getId()],
            'accountsIds' => [$account->getId()],
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_EDIT => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ], isPortal: true);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Portal Pin Case',
            'accountId' => $account->getId(),
        ], [SaveOption::SILENT => true]);

        // Create 5 internal pinned notes (reaching default notePinnedMaxCount=5) + 1 internal unpinned note.
        $internalPinnedNote = null;

        for ($i = 0; $i < 5; $i++) {
            $internalPinned = $em->getRDBRepositoryByClass(Note::class)->getNew()
                ->setType(Note::TYPE_POST)
                ->setParent($case)
                ->setPost("Internal pinned #$i")
                ->setIsInternal(true)
                ->setIsPinned(true);
            $em->saveEntity($internalPinned, [SaveOption::SILENT => true]);
            $internalPinnedNote = $internalPinned;
        }

        $internalUnpinnedNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($case)
            ->setPost('Internal unpinned')
            ->setIsInternal(true)
            ->setIsPinned(false);
        $em->saveEntity($internalUnpinnedNote, [SaveOption::SILENT => true]);

        $publicNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($case)
            ->setPost('Public unpinned')
            ->setIsInternal(false)
            ->setIsPinned(false);
        $em->saveEntity($publicNote, [SaveOption::SILENT => true]);

        $publicPinnedNote = $em->getRDBRepositoryByClass(Note::class)->getNew()
            ->setType(Note::TYPE_POST)
            ->setParent($case)
            ->setPost('Public pinned')
            ->setIsInternal(false)
            ->setIsPinned(true);
        $em->saveEntity($publicPinnedNote, [SaveOption::SILENT => true]);

        // 1. Portal user without Case.edit cannot pin or unpin public notes.
        $this->authenticatePortal('portal-pin-no-edit', $portal->getId());

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $publicNote->getId()])),
            'Portal user without Case.edit must not pin public note.',
            'No parent edit access.'
        );

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteNotePin::class)
                ->process($this->createRequest('DELETE', routeParams: ['id' => $publicPinnedNote->getId()])),
            'Portal user without Case.edit must not unpin public note.',
            'No parent edit access.'
        );

        // 2. Portal user with Case.edit cannot pin/unpin internal notes, and pinning a public note
        //    must NOT count internal pinned notes or leak their count via pinnedMaxCountExceeded.
        $this->authenticatePortal('portal-pin-editor', $portal->getId());

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(PostNotePin::class)
                ->process($this->createRequest('POST', routeParams: ['id' => $internalUnpinnedNote->getId()])),
            'Portal user must not pin an internal note.',
            'No read access.'
        );

        $this->assertNotNull($internalPinnedNote);

        $this->assertForbidden(
            fn () => $this->getInjectableFactory()
                ->create(DeleteNotePin::class)
                ->process($this->createRequest('DELETE', routeParams: ['id' => $internalPinnedNote->getId()])),
            'Portal user must not unpin an internal note.',
            'No read access.'
        );

        // Even though 5 internal pinned notes + 1 public pinned note exist (6 >= 5),
        // only 1 non-internal pinned note is counted for Portal, so pinning succeeds without leaking internal count.
        $this->getInjectableFactory()
            ->create(PostNotePin::class)
            ->process($this->createRequest('POST', routeParams: ['id' => $publicNote->getId()]));

        $reloadedPublic = $this->getEntityManager()->getRDBRepositoryByClass(Note::class)->getById($publicNote->getId());
        $this->assertNotNull($reloadedPublic);
        $this->assertTrue($reloadedPublic->isPinned());

        $this->getInjectableFactory()
            ->create(DeleteNotePin::class)
            ->process($this->createRequest('DELETE', routeParams: ['id' => $publicNote->getId()]));

        $reloadedPublic = $this->getEntityManager()->getRDBRepositoryByClass(Note::class)->getById($publicNote->getId());
        $this->assertNotNull($reloadedPublic);
        $this->assertFalse($reloadedPublic->isPinned());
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

    private function assertForbidden(
        callable $callback,
        string $message,
        ?string $expectedMessageContains = null,
    ): void {
        try {
            $callback();
        } catch (Forbidden $e) {
            if ($expectedMessageContains !== null) {
                $this->assertStringContainsString($expectedMessageContains, $e->getMessage(), $message);

                return;
            }

            $this->addToAssertionCount(1);

            return;
        }

        $this->fail($message . ' (Expected Forbidden, but no Forbidden was thrown.)');
    }
}
