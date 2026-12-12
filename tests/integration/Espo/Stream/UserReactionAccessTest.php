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

use Espo\Controllers\Stream as StreamController;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Method;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Entities\UserReaction;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Tools\Stream\Api\DeleteMyReactions;
use Espo\Tools\Stream\Api\PostMyReactions;
use Espo\Tools\Stream\MyReactionsService;
use Espo\Tools\Stream\Service as StreamService;
use stdClass;
use tests\integration\Core\BaseTestCase;

class UserReactionAccessTest extends BaseTestCase
{
    private const string REACTION_LIKE = 'Like';

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testReactAndUnReactEnforceParentStreamPostFieldAndPortalInternalAcl(): void
    {
        $em = $this->getEntityManager();

        $accountA = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Reaction Acct A']);
        $accountB = $em->createEntity(Account::ENTITY_TYPE, [Field::NAME => 'Reaction Acct B']);
        $portal = $em->createEntity(Portal::ENTITY_TYPE, [Field::NAME => 'Reaction Portal']);

        $caseA = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Secret Case Alpha',
            'accountId' => $accountA->getId(),
        ]);
        $caseB = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Other Account Case Beta',
            'accountId' => $accountB->getId(),
        ]);

        $author = $this->createUser([
            User::FIELD_USER_NAME => 'ur-author',
            'firstName' => 'Alice',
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
        ]);

        $internalNoStream = $this->createUser([
            User::FIELD_USER_NAME => 'ur-int-no-stream',
            'firstName' => 'Bob',
            'lastName' => 'NoStream',
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
            ],
        ]);

        $internalNoPostField = $this->createUser([
            User::FIELD_USER_NAME => 'ur-int-no-post',
            'firstName' => 'Carl',
            'lastName' => 'NoPost',
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $portalUserA = $this->createUser([
            User::FIELD_USER_NAME => 'ur-portal-a',
            'firstName' => 'Dana',
            'lastName' => 'PortalA',
            'portalsIds' => [$portal->getId()],
            'accountsIds' => [$accountA->getId()],
        ], [
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => PortalTable::LEVEL_ACCOUNT,
                    Table::ACTION_STREAM => PortalTable::LEVEL_ACCOUNT,
                ],
            ],
        ], isPortal: true);

        $publicNoteA = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Public Case A post',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $caseA->getId(),
            'isInternal' => false,
        ], [SaveOption::CREATED_BY_ID => $author->getId()]);

        $internalNoteA = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Internal staff-only note on Case A',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $caseA->getId(),
            'isInternal' => true,
        ], [SaveOption::CREATED_BY_ID => $author->getId()]);

        $publicNoteB = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Public Case B post',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $caseB->getId(),
            'isInternal' => false,
        ], [SaveOption::CREATED_BY_ID => $author->getId()]);

        // Pre-insert a stale reaction row for portal user on internalNoteA to prove unReact also enforces ACL.
        $em->createEntity(UserReaction::ENTITY_TYPE, [
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $internalNoteA->getId(),
            'userId' => $portalUserA->getId(),
            'type' => self::REACTION_LIKE,
        ]);

        // 1. Portal user A: allowed on publicNoteA, forbidden on internalNoteA (react & unReact) and publicNoteB.
        $this->auth(userName: $portalUserA->getUserName(), portalId: $portal->getId());
        $portalApp = $this->createApplication(portalId: $portal->getId(), reuse: true);
        $this->setApplication($portalApp);

        $postAction = $this->getInjectableFactory()->create(PostMyReactions::class);
        $deleteAction = $this->getInjectableFactory()->create(DeleteMyReactions::class);

        // Positive control: portal user can react & unReact on own Account's public Post note.
        $postAction->process($this->createRequest(
            method: Method::POST,
            routeParams: ['id' => $publicNoteA->getId(), 'type' => self::REACTION_LIKE],
        ));
        $this->assertNotNull(
            $em->getRDBRepositoryByClass(UserReaction::class)->where([
                'parentType' => Note::ENTITY_TYPE,
                'parentId' => $publicNoteA->getId(),
                'userId' => $portalUserA->getId(),
                'type' => self::REACTION_LIKE,
            ])->findOne()
        );

        $deleteAction->process($this->createRequest(
            method: Method::DELETE,
            routeParams: ['id' => $publicNoteA->getId(), 'type' => self::REACTION_LIKE],
        ));
        $this->assertNull(
            $em->getRDBRepositoryByClass(UserReaction::class)->where([
                'parentType' => Note::ENTITY_TYPE,
                'parentId' => $publicNoteA->getId(),
                'userId' => $portalUserA->getId(),
                'type' => self::REACTION_LIKE,
            ])->findOne()
        );

        // Portal user MUST be rejected on internalNoteA (both react and unReact) and publicNoteB.
        $portalMyReactions = $this->getInjectableFactory()->create(MyReactionsService::class);
        $this->assertThrowsForbidden(fn () => $portalMyReactions->react($internalNoteA, self::REACTION_LIKE));
        $this->assertThrowsForbidden(fn () => $portalMyReactions->unReact($internalNoteA, self::REACTION_LIKE));
        $this->assertThrowsForbidden(fn () => $portalMyReactions->react($publicNoteB, self::REACTION_LIKE));

        // 2. Internal user without Case.stream access: forbidden on react & unReact.
        $this->auth(userName: $internalNoStream->getUserName());
        $this->reCreateApplication(reuse: true);
        $noStreamService = $this->getInjectableFactory()->create(MyReactionsService::class);
        $this->assertThrowsForbidden(fn () => $noStreamService->react($publicNoteA, self::REACTION_LIKE));
        $this->assertThrowsForbidden(fn () => $noStreamService->unReact($publicNoteA, self::REACTION_LIKE));

        // 3. Internal user when Note.post field is forbidden via app.acl.mandatory.scopeFieldLevel:
        //    forbidden on both react & unReact.
        $this->auth(userName: 'admin');
        $this->reCreateApplication(reuse: true);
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
            $this->auth(userName: $internalNoPostField->getUserName());
            $this->reCreateApplication(reuse: true);
            $noPostService = $this->getInjectableFactory()->create(MyReactionsService::class);
            $this->assertThrowsForbidden(fn () => $noPostService->react($publicNoteA, self::REACTION_LIKE));
            $this->assertThrowsForbidden(fn () => $noPostService->unReact($publicNoteA, self::REACTION_LIKE));
        } finally {
            $this->auth(userName: 'admin');
            $this->reCreateApplication(reuse: true);
            $this->getMetadata()->delete('app', 'acl', ['mandatory.scopeFieldLevel.Note.' . Note::FIELD_POST]);
            $this->getMetadata()->save();
        }
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testReactionNotificationEnforcesRecipientActiveAclAndFieldRedaction(): void
    {
        $em = $this->getEntityManager();

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Confidential Merger Case',
        ]);

        $reactor = $this->createUser([
            User::FIELD_USER_NAME => 'ur-notif-reactor',
            'firstName' => 'Secret',
            'lastName' => 'Reactor',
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
        ]);

        // Author 1: active, full access -> receives notification with userName & entityName.
        $authorFull = $this->createUser([
            User::FIELD_USER_NAME => 'ur-notif-author-full',
            'firstName' => 'Full',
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
        ]);

        // Author 2: inactive -> MUST NOT receive notification.
        $authorInactive = $this->createUser([
            User::FIELD_USER_NAME => 'ur-notif-author-inactive',
            'firstName' => 'Inactive',
            'lastName' => 'Author',
            User::FIELD_IS_ACTIVE => false,
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        // Author 3: active, Case.read=no -> MUST NOT receive notification.
        $authorRevoked = $this->createUser([
            User::FIELD_USER_NAME => 'ur-notif-author-revoked',
            'firstName' => 'Revoked',
            'lastName' => 'Author',
        ], [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                    Table::ACTION_STREAM => Table::LEVEL_NO,
                ],
            ],
        ]);

        // Author 4: active, Case read/stream=all, but User.read=own and Case.name=no ->
        // receives notification WITHOUT reactor userName and WITHOUT Case entityName.
        $authorRedacted = $this->createUser([
            User::FIELD_USER_NAME => 'ur-notif-author-redacted',
            'firstName' => 'Redacted',
            'lastName' => 'Author',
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
                CaseObj::ENTITY_TYPE => [
                    Field::NAME => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);

        foreach ([$authorFull, $authorInactive, $authorRevoked, $authorRedacted] as $recipient) {
            $prefs = $em->getEntityById(Preferences::ENTITY_TYPE, $recipient->getId());
            $this->assertNotNull($prefs);
            $prefs->set([
                'reactionNotifications' => true,
                'reactionNotificationsNotFollowed' => true,
            ]);
            $em->saveEntity($prefs);
        }

        $noteFull = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Note by full author',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
        ], [SaveOption::CREATED_BY_ID => $authorFull->getId()]);

        $noteInactive = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Note by inactive author',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
        ], [SaveOption::CREATED_BY_ID => $authorInactive->getId()]);

        $noteRevoked = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Note by revoked author',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
        ], [SaveOption::CREATED_BY_ID => $authorRevoked->getId()]);

        $noteRedacted = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Note by redacted author',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
        ], [SaveOption::CREATED_BY_ID => $authorRedacted->getId()]);

        $this->auth(userName: $reactor->getUserName());
        $this->reCreateApplication(reuse: true);

        $service = $this->getInjectableFactory()->create(MyReactionsService::class);
        $service->react($noteFull, self::REACTION_LIKE);
        $service->react($noteInactive, self::REACTION_LIKE);
        $service->react($noteRevoked, self::REACTION_LIKE);
        $service->react($noteRedacted, self::REACTION_LIKE);

        // Author 1 received notification with userName & entityName.
        $notifFull = $em->getRDBRepositoryByClass(Notification::class)->where([
            'type' => Notification::TYPE_USER_REACTION,
            'userId' => $authorFull->getId(),
            'relatedId' => $noteFull->getId(),
        ])->findOne();
        $this->assertNotNull($notifFull);
        $fullData = $notifFull->getData();
        $this->assertSame('Secret Reactor', $fullData->userName ?? null);
        $this->assertSame('Confidential Merger Case', $fullData->entityName ?? null);

        // Author 2 (inactive) and Author 3 (revoked) received ZERO notifications.
        $this->assertNull(
            $em->getRDBRepositoryByClass(Notification::class)->where([
                'type' => Notification::TYPE_USER_REACTION,
                'userId' => $authorInactive->getId(),
                'relatedId' => $noteInactive->getId(),
            ])->findOne()
        );
        $this->assertNull(
            $em->getRDBRepositoryByClass(Notification::class)->where([
                'type' => Notification::TYPE_USER_REACTION,
                'userId' => $authorRevoked->getId(),
                'relatedId' => $noteRevoked->getId(),
            ])->findOne()
        );

        // Author 4 (redacted) received notification with BOTH userName and entityName omitted.
        $notifRedacted = $em->getRDBRepositoryByClass(Notification::class)->where([
            'type' => Notification::TYPE_USER_REACTION,
            'userId' => $authorRedacted->getId(),
            'relatedId' => $noteRedacted->getId(),
        ])->findOne();
        $this->assertNotNull($notifRedacted);
        $redactedData = $notifRedacted->getData();
        $this->assertNotNull($redactedData);
        $this->assertFalse(property_exists($redactedData, 'userName'));
        $this->assertFalse(property_exists($redactedData, 'entityName'));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testStreamControllerReactionUpdatesEnforcesValidationAndSelfOnlyIsolation(): void
    {
        $em = $this->getEntityManager();

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Polling Stream Case',
        ]);

        $viewerAll = $this->createUser([
            User::FIELD_USER_NAME => 'ur-poll-all',
            'firstName' => 'Viewer',
            'lastName' => 'All',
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
        ]);

        $viewerOwn = $this->createUser([
            User::FIELD_USER_NAME => 'ur-poll-own',
            'firstName' => 'Viewer',
            'lastName' => 'Own',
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
            'portalPermission' => Table::LEVEL_NO,
        ]);

        $streamService = $this->getInjectableFactory()->create(StreamService::class);
        $streamService->followEntity($case, $viewerAll->getId(), true);
        $streamService->followEntity($case, $viewerOwn->getId(), true);

        $postNote = $em->createEntity(Note::ENTITY_TYPE, [
            'type' => Note::TYPE_POST,
            'post' => 'Polled stream post',
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
        ], [SaveOption::CREATED_BY_ID => $viewerAll->getId()]);

        // ViewerAll reacts to the note.
        $em->createEntity(UserReaction::ENTITY_TYPE, [
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $postNote->getId(),
            'userId' => $viewerAll->getId(),
            'type' => self::REACTION_LIKE,
        ]);

        $afterStr = gmdate('Y-m-d H:i:s', time() - 300);

        // 1. ViewerAll sees the reaction update in StreamController::getActionList() for User scope.
        $this->auth(userName: $viewerAll->getUserName());
        $this->reCreateApplication(reuse: true);

        $controllerAll = $this->getInjectableFactory()->create(StreamController::class);
        $resultAll = $controllerAll->getActionList(
            $this->createRequest(
                method: Method::GET,
                routeParams: ['scope' => User::ENTITY_TYPE],
                queryParams: [
                    'reactionsAfter' => $afterStr,
                    'reactionsCheckNoteIds' => $postNote->getId(),
                ],
            )
        );
        /** @var array<int, stdClass> $updatesAll */
        $updatesAll = $resultAll->updatedReactions ?? [];
        $this->assertCount(1, $updatesAll);
        $this->assertSame($postNote->getId(), $updatesAll[0]->id);
        $this->assertSame(1, $updatesAll[0]->reactionCounts->{self::REACTION_LIKE} ?? null);
        $this->assertSame([self::REACTION_LIKE], $updatesAll[0]->myReactions ?? null);

        // Invalid reactionsAfter MUST throw BadRequest (400), not InvalidArgumentException (500).
        $threwBadRequest = false;

        try {
            $controllerAll->getActionList(
                $this->createRequest(
                    method: Method::GET,
                    routeParams: ['scope' => User::ENTITY_TYPE],
                    queryParams: [
                        'reactionsAfter' => 'not-a-valid-datetime',
                        'reactionsCheckNoteIds' => $postNote->getId(),
                    ],
                )
            );
        } catch (BadRequest) {
            $threwBadRequest = true;
        }

        $this->assertTrue($threwBadRequest, 'Invalid reactionsAfter must throw BadRequest.');

        // 2. ViewerOwn (User.read=own, portalPermission=no): MUST NOT detect ViewerAll's reaction via polling.
        $this->auth(userName: $viewerOwn->getUserName());
        $this->reCreateApplication(reuse: true);

        $controllerOwn = $this->getInjectableFactory()->create(StreamController::class);
        $resultOwnBeforeSelf = $controllerOwn->getActionList(
            $this->createRequest(
                method: Method::GET,
                routeParams: ['scope' => User::ENTITY_TYPE],
                queryParams: [
                    'reactionsAfter' => $afterStr,
                    'reactionsCheckNoteIds' => $postNote->getId(),
                ],
            )
        );
        $this->assertSame([], $resultOwnBeforeSelf->updatedReactions ?? null);

        // Once ViewerOwn adds own reaction, polling returns ONLY self-scoped count (1, not 2).
        $em->createEntity(UserReaction::ENTITY_TYPE, [
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $postNote->getId(),
            'userId' => $viewerOwn->getId(),
            'type' => self::REACTION_LIKE,
        ]);

        $resultOwnAfterSelf = $controllerOwn->getActionList(
            $this->createRequest(
                method: Method::GET,
                routeParams: ['scope' => User::ENTITY_TYPE],
                queryParams: [
                    'reactionsAfter' => $afterStr,
                    'reactionsCheckNoteIds' => $postNote->getId(),
                ],
            )
        );
        /** @var array<int, stdClass> $updatesOwn */
        $updatesOwn = $resultOwnAfterSelf->updatedReactions ?? [];
        $this->assertCount(1, $updatesOwn);
        $this->assertSame($postNote->getId(), $updatesOwn[0]->id);
        $this->assertSame(1, $updatesOwn[0]->reactionCounts->{self::REACTION_LIKE} ?? null);
        $this->assertSame([self::REACTION_LIKE], $updatesOwn[0]->myReactions ?? null);
    }

    private function assertThrowsForbidden(callable $fn): void
    {
        $threw = false;

        try {
            $fn();
        } catch (Forbidden) {
            $threw = true;
        }

        $this->assertTrue($threw, 'Expected Forbidden exception was not thrown.');
    }
}
