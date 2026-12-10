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
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\Where\Item;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\PortalRole;
use Espo\Entities\Role;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Tools\Stream\RecordService;
use Espo\Tools\Stream\RecordService\QueryHelper;
use Espo\Tools\Stream\Service as StreamService;
use Espo\Tools\Stream\UserRecordService;
use integration\Core\NoTransaction;
use tests\integration\Core\BaseTestCase;

class StreamTextFilterAccessTest extends BaseTestCase
{
    /**
     * Production-default full-text search requires committed rows for InnoDB FTS indexing.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    #[NoTransaction]
    public function testTextFilterAndWherePostCannotProbeForbiddenEmailBodyAcrossRecordAndUserStreams(): void
    {
        $em = $this->getEntityManager();

        $emailBodyForbiddenUser = $this->createUser('stream-email-body-forbidden', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    'body' => [Table::ACTION_READ => Table::LEVEL_NO],
                    'bodyPlain' => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ],
        ]);

        $emailBodyAllowedUser = $this->createUser('stream-email-body-allowed', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Side Channel Case',
        ], [SaveOption::SILENT => true]);

        $receivedEmail = $em->createEntity(Email::ENTITY_TYPE, [
            Field::NAME => 'Inbound Customer Email',
            'status' => Email::STATUS_ARCHIVED,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'body' => 'UltraSecretEmailBodyToken999',
            'bodyPlain' => 'UltraSecretEmailBodyToken999',
        ], [SaveOption::SILENT => true]);

        $sentEmail = $em->createEntity(Email::ENTITY_TYPE, [
            Field::NAME => 'Outbound Staff Email',
            'status' => Email::STATUS_SENT,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
            'body' => 'UltraSecretSentBodyToken888',
            'bodyPlain' => 'UltraSecretSentBodyToken888',
        ], [SaveOption::SILENT => true]);

        $normalPost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $normalPost->setType(Note::TYPE_POST);
        $normalPost->setParent($case);
        $normalPost->setPost('alpha123 normal visible post');
        $em->saveEntity($normalPost);

        $receivedNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $receivedNote->setType(Note::TYPE_EMAIL_RECEIVED);
        $receivedNote->setParent($case);
        $receivedNote->setRelated($receivedEmail);
        $receivedNote->setPost('UltraSecretEmailBodyToken999');
        $receivedNote->setData((object) [
            'emailId' => $receivedEmail->getId(),
            'emailName' => 'Inbound Customer Email',
        ]);
        $em->saveEntity($receivedNote);

        $sentNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $sentNote->setType(Note::TYPE_EMAIL_SENT);
        $sentNote->setParent($case);
        $sentNote->setRelated($sentEmail);
        $sentNote->setPost('UltraSecretSentBodyToken888');
        $sentNote->setData((object) [
            'emailId' => $sentEmail->getId(),
            'emailName' => 'Outbound Staff Email',
        ]);
        $em->saveEntity($sentNote);

        $streamService = $this->getInjectableFactory()->create(StreamService::class);
        $streamService->followEntity($case, $emailBodyForbiddenUser->getId());
        $streamService->followEntity($case, $emailBodyAllowedUser->getId());

        // 1. Forbidden Email.body user cannot probe email notes via textFilter or where[post].
        $this->auth(userName: 'stream-email-body-forbidden');
        $this->reCreateApplication(reuse: true);

        $recordService = $this->getInjectableFactory()->create(RecordService::class);
        $userRecordService = $this->getInjectableFactory()->create(UserRecordService::class);

        $this->assertCount(
            0,
            $recordService->find(
                CaseObj::ENTITY_TYPE,
                $case->getId(),
                SearchParams::create()->withTextFilter('UltraSecretEmailBodyToken999')
            )->getCollection()
        );

        $this->assertCount(
            0,
            $recordService->find(
                CaseObj::ENTITY_TYPE,
                $case->getId(),
                SearchParams::create()->withTextFilter('UltraSecretSentBodyToken888')
            )->getCollection()
        );

        $this->assertCount(
            0,
            $recordService->find(
                CaseObj::ENTITY_TYPE,
                $case->getId(),
                SearchParams::create()->withWhere(
                    Item::fromRaw([
                        'type' => 'contains',
                        'attribute' => Note::FIELD_POST,
                        'value' => 'UltraSecretEmailBodyToken999',
                    ])
                )
            )->getCollection()
        );

        $this->assertCount(
            0,
            $userRecordService->find(
                $emailBodyForbiddenUser->getId(),
                SearchParams::create()->withTextFilter('UltraSecretEmailBodyToken999')
            )->getCollection()
        );

        // Positive control for the same user: regular TYPE_POST search still works.
        $normalResults = $recordService->find(
            CaseObj::ENTITY_TYPE,
            $case->getId(),
            SearchParams::create()->withTextFilter('alpha123')
        )->getCollection();
        $this->assertCount(1, $normalResults);
        $this->assertSame($normalPost->getId(), $this->firstNoteId($normalResults));

        // 2. Positive control: authorized Email.body user finds both email notes via textFilter.
        $this->auth(userName: 'stream-email-body-allowed');
        $this->reCreateApplication(reuse: true);

        $allowedRecordService = $this->getInjectableFactory()->create(RecordService::class);
        $allowedUserRecordService = $this->getInjectableFactory()->create(UserRecordService::class);

        $receivedResults = $allowedRecordService->find(
            CaseObj::ENTITY_TYPE,
            $case->getId(),
            SearchParams::create()->withTextFilter('UltraSecretEmailBodyToken999')
        )->getCollection();
        $this->assertCount(1, $receivedResults);
        $this->assertSame($receivedNote->getId(), $this->firstNoteId($receivedResults));

        $sentResults = $allowedUserRecordService->find(
            $emailBodyAllowedUser->getId(),
            SearchParams::create()->withTextFilter('UltraSecretSentBodyToken888')
        )->getCollection();
        $this->assertCount(1, $sentResults);
        $this->assertSame($sentNote->getId(), $this->firstNoteId($sentResults));
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testWhereDataAndSuperParentBlockedEvenWhenNestedOrQualified(): void
    {
        $em = $this->getEntityManager();

        $this->createUser('stream-where-blocker', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Where Filter Case',
        ], [SaveOption::SILENT => true]);

        $normalPost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $normalPost->setType(Note::TYPE_POST);
        $normalPost->setParent($case);
        $normalPost->setPost('Allowed filter target post');
        $em->saveEntity($normalPost);

        $this->auth(userName: 'stream-where-blocker');
        $this->reCreateApplication(reuse: true);

        $recordService = $this->getInjectableFactory()->create(RecordService::class);

        // Positive control: legitimate where clause succeeds.
        $allowedResults = $recordService->find(
            CaseObj::ENTITY_TYPE,
            $case->getId(),
            SearchParams::create()->withWhere(
                Item::fromRaw(['type' => 'equals', 'attribute' => 'type', 'value' => Note::TYPE_POST])
            )
        )->getCollection();
        $this->assertCount(1, $allowedResults);
        $this->assertSame($normalPost->getId(), $this->firstNoteId($allowedResults));

        $forbiddenWhereList = [
            ['type' => 'contains', 'attribute' => 'data', 'value' => 'secret'],
            [
                'type' => 'or',
                'value' => [
                    ['type' => 'contains', 'attribute' => 'note.data', 'value' => 'secret'],
                ],
            ],
            ['type' => 'equals', 'attribute' => 'superParentId', 'value' => 'acc-1'],
            ['type' => 'equals', 'attribute' => 'superParentName', 'value' => 'Acme'],
            [
                'type' => 'not',
                'value' => [
                    ['type' => 'equals', 'attribute' => 'superParentType', 'value' => Account::ENTITY_TYPE],
                ],
            ],
        ];

        foreach ($forbiddenWhereList as $rawWhere) {
            $threw = false;

            try {
                $recordService->find(
                    CaseObj::ENTITY_TYPE,
                    $case->getId(),
                    SearchParams::create()->withWhere(Item::fromRaw($rawWhere))
                );
            } catch (Forbidden) {
                $threw = true;
            }

            $this->assertTrue($threw, 'Expected Forbidden for where: ' . json_encode($rawWhere));
        }

        // Malformed non-array nested where element throws BadRequest (400), not uncaught TypeError (500).
        $threwBadRequest = false;

        try {
            $recordService->find(
                CaseObj::ENTITY_TYPE,
                $case->getId(),
                SearchParams::create()->withWhere(Item::fromRaw(['type' => 'and', 'value' => [123]]))
            );
        } catch (BadRequest) {
            $threwBadRequest = true;
        }

        $this->assertTrue($threwBadRequest, 'Expected BadRequest for malformed non-array where element.');
    }

    /**
     * Production-default full-text search requires committed rows for InnoDB FTS indexing.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    #[NoTransaction]
    public function testTextFilterAndWherePostEnforceNotePostFieldAcl(): void
    {
        $em = $this->getEntityManager();

        $this->createUser('stream-note-post-forbidden', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Note Post Field ACL Case',
        ], [SaveOption::SILENT => true]);

        $postNote = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $postNote->setType(Note::TYPE_POST);
        $postNote->setParent($case);
        $postNote->setPost('ConfidentialPostProbeToken777');
        $em->saveEntity($postNote);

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
            // Positive control: admin still finds the post via textFilter.
            $adminRecordService = $this->getInjectableFactory()->create(RecordService::class);
            $adminResults = $adminRecordService->find(
                CaseObj::ENTITY_TYPE,
                $case->getId(),
                SearchParams::create()->withTextFilter('ConfidentialPostProbeToken777')
            )->getCollection();
            $this->assertCount(1, $adminResults);
            $this->assertSame($postNote->getId(), $this->firstNoteId($adminResults));

            // Restricted non-admin: textFilter returns 0 (no side-channel), where[post] throws Forbidden.
            $this->auth(userName: 'stream-note-post-forbidden');
            $this->reCreateApplication(reuse: true);

            $recordService = $this->getInjectableFactory()->create(RecordService::class);

            $this->assertCount(
                0,
                $recordService->find(
                    CaseObj::ENTITY_TYPE,
                    $case->getId(),
                    SearchParams::create()->withTextFilter('ConfidentialPostProbeToken777')
                )->getCollection()
            );

            $threw = false;

            try {
                $recordService->find(
                    CaseObj::ENTITY_TYPE,
                    $case->getId(),
                    SearchParams::create()->withWhere(
                        Item::fromRaw([
                            'type' => 'contains',
                            'attribute' => Note::FIELD_POST,
                            'value' => 'ConfidentialPostProbeToken777',
                        ])
                    )
                );
            } catch (Forbidden) {
                $threw = true;
            }

            $this->assertTrue($threw, 'Expected Forbidden when filtering on forbidden Note.post attribute.');
        } finally {
            $this->auth(userName: 'admin');
            $this->reCreateApplication(reuse: true);
            $this->getMetadata()->delete('app', 'acl', ['mandatory.scopeFieldLevel.Note']);
            $this->getMetadata()->save();
        }
    }

    /**
     * Production-default full-text search requires committed rows for InnoDB FTS indexing.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    #[NoTransaction]
    public function testPortalStreamExcludesInactivePortalAndInternalNotesEvenWithTextFilter(): void
    {
        $em = $this->getEntityManager();

        $activePortal = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'Active Filter Portal',
            'isActive' => true,
        ], [SaveOption::SILENT => true]);

        $otherActivePortal = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'Other Active Filter Portal',
            'isActive' => true,
        ], [SaveOption::SILENT => true]);

        $inactivePortal = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'Inactive Filter Portal',
            'isActive' => false,
        ], [SaveOption::SILENT => true]);

        $portalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [
            Field::NAME => 'Portal Filter Role',
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => 'account',
                    Table::ACTION_STREAM => 'account',
                ],
            ],
        ], [SaveOption::SILENT => true]);

        $em->getRDBRepositoryByClass(Portal::class)->getRelation($activePortal, 'portalRoles')->relate($portalRole);
        $em->getRDBRepositoryByClass(Portal::class)->getRelation($otherActivePortal, 'portalRoles')->relate($portalRole);
        $em->getRDBRepositoryByClass(Portal::class)->getRelation($inactivePortal, 'portalRoles')->relate($portalRole);

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Portal Filter Account',
        ], [SaveOption::SILENT => true]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Portal Filter Case',
            'accountId' => $account->getId(),
        ], [SaveOption::SILENT => true]);

        $portalUser = $this->createUser(
            [
                'userName' => 'portal-filter-user',
                'lastName' => 'Portal Filter',
                'portalsIds' => [$activePortal->getId(), $otherActivePortal->getId(), $inactivePortal->getId()],
                'accountsIds' => [$account->getId()],
            ],
            [
                Role::FIELD_DATA => [
                    CaseObj::ENTITY_TYPE => [
                        Table::ACTION_READ => 'account',
                        Table::ACTION_STREAM => 'account',
                    ],
                ],
            ],
            isPortal: true,
        );

        $inactiveOnlyPortalUser = $this->createUser(
            [
                'userName' => 'inactive-only-portal-filter-user',
                'lastName' => 'Inactive Portal Filter',
                'portalsIds' => [$inactivePortal->getId()],
                'accountsIds' => [$account->getId()],
            ],
            [
                Role::FIELD_DATA => [
                    CaseObj::ENTITY_TYPE => [
                        Table::ACTION_READ => 'account',
                        Table::ACTION_STREAM => 'account',
                    ],
                ],
            ],
            isPortal: true,
        );

        $activePortalPost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $activePortalPost->setType(Note::TYPE_POST);
        $activePortalPost->set([
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => [$activePortal->getId()],
            'isInternal' => false,
            'post' => 'ActivePortalAnnouncementToken111',
        ]);
        $em->saveEntity($activePortalPost);

        $otherActivePortalPost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $otherActivePortalPost->setType(Note::TYPE_POST);
        $otherActivePortalPost->set([
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => [$otherActivePortal->getId()],
            'isInternal' => false,
            'post' => 'OtherActivePortalSecretToken444',
        ]);
        $em->saveEntity($otherActivePortalPost);

        $standaloneInternalPortalPost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $standaloneInternalPortalPost->setType(Note::TYPE_POST);
        $standaloneInternalPortalPost->set([
            'targetType' => Note::TARGET_PORTALS,
            'isGlobal' => false,
            'isInternal' => true,
            'post' => 'StandaloneInternalPortalSecret555',
        ]);
        $em->saveEntity($standaloneInternalPortalPost, [SaveOption::SKIP_HOOKS => true]);
        $notePortalsRelation = $em->getRDBRepositoryByClass(Note::class)
            ->getRelation($standaloneInternalPortalPost, Note::LINK_PORTALS);
        $notePortalsRelation->relate($activePortal, null, [SaveOption::SKIP_HOOKS => true]);
        $this->assertTrue($notePortalsRelation->isRelated($activePortal));
        $reloadedInternalPortalPost = $em->getRDBRepositoryByClass(Note::class)->getById($standaloneInternalPortalPost->getId());
        $this->assertNotNull($reloadedInternalPortalPost);
        $this->assertTrue($reloadedInternalPortalPost->isInternal());

        $inactivePortalPost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $inactivePortalPost->setType(Note::TYPE_POST);
        $inactivePortalPost->set([
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => [$inactivePortal->getId()],
            'isInternal' => false,
            'post' => 'InactivePortalSecretToken222',
        ]);
        $em->saveEntity($inactivePortalPost);

        $internalCasePost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $internalCasePost->setType(Note::TYPE_POST);
        $internalCasePost->setParent($case);
        $internalCasePost->set('isInternal', true);
        $internalCasePost->setPost('InternalStaffOnlyToken333');
        $em->saveEntity($internalCasePost);

        $streamService = $this->getInjectableFactory()->create(StreamService::class);
        $streamService->followEntity($case, $portalUser->getId());

        // Inactive-only portal user must get null from QueryHelper::buildPostedToPortalQuery().
        $fetchedInactivePortalUser = $em->getRDBRepositoryByClass(User::class)->getById($inactiveOnlyPortalUser->getId());
        $this->assertNotNull($fetchedInactivePortalUser);
        $queryHelper = $this->getInjectableFactory()->create(QueryHelper::class);
        $this->assertNull(
            $queryHelper->buildPostedToPortalQuery(
                $fetchedInactivePortalUser,
                $queryHelper->buildBaseQueryBuilder(SearchParams::create())
            )
        );

        // Authenticate portal user on activePortal.
        $this->auth(userName: 'portal-filter-user', portalId: $activePortal->getId());
        $portalApp = $this->createApplication(portalId: $activePortal->getId(), reuse: true);
        $this->setApplication($portalApp);

        $portalUserRecordService = $this->getInjectableFactory()->create(UserRecordService::class);
        $portalRecordService = $this->getInjectableFactory()->create(RecordService::class);

        $activeFound = $portalUserRecordService->find(
            $portalUser->getId(),
            SearchParams::create()->withTextFilter('ActivePortalAnnouncementToken111')
        )->getCollection();
        $this->assertCount(1, $activeFound);
        $this->assertSame($activePortalPost->getId(), $this->firstNoteId($activeFound));

        // Cross-active-portal isolation: Portal B post must not appear in Portal A session.
        $this->assertCount(
            0,
            $portalUserRecordService->find(
                $portalUser->getId(),
                SearchParams::create()->withTextFilter('OtherActivePortalSecretToken444')
            )->getCollection()
        );

        // Standalone isInternal=true post targeting activePortal must not appear in portal user stream.
        $this->assertCount(
            0,
            $portalUserRecordService->find(
                $portalUser->getId(),
                SearchParams::create()->withTextFilter('StandaloneInternalPortalSecret555')
            )->getCollection()
        );

        $this->assertCount(
            0,
            $portalUserRecordService->find(
                $portalUser->getId(),
                SearchParams::create()->withTextFilter('InactivePortalSecretToken222')
            )->getCollection()
        );

        $this->assertCount(
            0,
            $portalRecordService->find(
                CaseObj::ENTITY_TYPE,
                $case->getId(),
                SearchParams::create()->withTextFilter('InternalStaffOnlyToken333')
            )->getCollection()
        );
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testWhereAndOrderByCreatedByGenderEnforceUserGenderAcl(): void
    {
        $em = $this->getEntityManager();

        $femaleAuthor = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'gender-female-author',
            'firstName' => 'Fiona',
            'lastName' => 'Author',
            'type' => User::TYPE_REGULAR,
            'isActive' => true,
            'gender' => 'Female',
        ]);

        $inactiveFemaleAuthor = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'gender-inactive-female-author',
            'firstName' => 'Iris',
            'lastName' => 'Inactive',
            'type' => User::TYPE_REGULAR,
            'isActive' => false,
            'gender' => 'Female',
        ]);

        $softDeletedFemaleAuthor = $em->createEntity(User::ENTITY_TYPE, [
            'userName' => 'gender-softdeleted-female-author',
            'firstName' => 'Delia',
            'lastName' => 'Deleted',
            'type' => User::TYPE_REGULAR,
            'isActive' => true,
            'gender' => 'Female',
        ]);

        // Default regular user: User.read defaults to 'own', User.gender defaults to false (strictDefault).
        $this->createUser('gender-default-user', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
            ],
        ]);

        // Authorized internal user: explicit User.read = all AND User.gender = yes.
        $this->createUser('gender-allowed-user', [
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
                    'gender' => [Table::ACTION_READ => Table::LEVEL_YES],
                ],
            ],
        ]);

        $portal = $em->createEntity(Portal::ENTITY_TYPE, [
            Field::NAME => 'Gender Check Portal',
            'isActive' => true,
        ], [SaveOption::SILENT => true]);

        $portalRole = $em->createEntity(PortalRole::ENTITY_TYPE, [
            Field::NAME => 'Gender Check Portal Role',
            'data' => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => 'account',
                    Table::ACTION_STREAM => 'account',
                ],
            ],
        ], [SaveOption::SILENT => true]);
        $em->getRDBRepositoryByClass(Portal::class)->getRelation($portal, 'portalRoles')->relate($portalRole);

        $account = $em->createEntity(Account::ENTITY_TYPE, [
            Field::NAME => 'Gender Check Account',
        ], [SaveOption::SILENT => true]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Gender Side Channel Case',
            'accountId' => $account->getId(),
        ], [SaveOption::SILENT => true]);

        $this->createUser(
            [
                'userName' => 'gender-portal-user',
                'lastName' => 'Gender Portal',
                'portalsIds' => [$portal->getId()],
                'accountsIds' => [$account->getId()],
            ],
            [
                Role::FIELD_DATA => [
                    CaseObj::ENTITY_TYPE => [
                        Table::ACTION_READ => 'account',
                        Table::ACTION_STREAM => 'account',
                    ],
                ],
            ],
            isPortal: true,
        );

        $femalePost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $femalePost->setType(Note::TYPE_POST);
        $femalePost->setParent($case);
        $femalePost->setPost('Active female author post');
        $em->saveEntity($femalePost, [SaveOption::CREATED_BY_ID => $femaleAuthor->getId()]);

        $inactiveFemalePost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $inactiveFemalePost->setType(Note::TYPE_POST);
        $inactiveFemalePost->setParent($case);
        $inactiveFemalePost->setPost('Inactive female author post');
        $em->saveEntity($inactiveFemalePost, [SaveOption::CREATED_BY_ID => $inactiveFemaleAuthor->getId()]);

        $softDeletedFemalePost = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $softDeletedFemalePost->setType(Note::TYPE_POST);
        $softDeletedFemalePost->setParent($case);
        $softDeletedFemalePost->setPost('Soft-deleted active female author post');
        $em->saveEntity($softDeletedFemalePost, [SaveOption::CREATED_BY_ID => $softDeletedFemaleAuthor->getId()]);

        // Soft-delete the active female user (deleted = 1 while isActive remains 1).
        $em->removeEntity($softDeletedFemaleAuthor);

        $genderWhere = SearchParams::create()->withWhere(
            Item::fromRaw(['type' => 'equals', 'attribute' => 'createdByGender', 'value' => 'Female'])
        );
        $dottedGenderWhere = SearchParams::create()->withWhere(
            Item::fromRaw(['type' => 'equals', 'attribute' => 'createdBy.gender', 'value' => 'Female'])
        );
        $genderOrderBy = SearchParams::create()->withOrderBy('createdByGender');

        // 1. Positive control: admin sees active and inactive authors, but NOT soft-deleted author.
        $adminRecordService = $this->getInjectableFactory()->create(RecordService::class);
        $adminIds = $this->collectNoteIds(
            $adminRecordService->find(CaseObj::ENTITY_TYPE, $case->getId(), $genderWhere)->getCollection()
        );
        $this->assertContains($femalePost->getId(), $adminIds);
        $this->assertContains($inactiveFemalePost->getId(), $adminIds);
        $this->assertNotContains($softDeletedFemalePost->getId(), $adminIds);

        // 2. Default regular user is blocked from where[createdByGender], where[createdBy.gender], and orderBy.
        $this->auth(userName: 'gender-default-user');
        $this->reCreateApplication(reuse: true);
        $defaultRecordService = $this->getInjectableFactory()->create(RecordService::class);

        foreach ([$genderWhere, $dottedGenderWhere, $genderOrderBy] as $params) {
            $threw = false;

            try {
                $defaultRecordService->find(CaseObj::ENTITY_TYPE, $case->getId(), $params);
            } catch (Forbidden) {
                $threw = true;
            }

            $this->assertTrue($threw, 'Expected Forbidden for default user probing createdByGender.');
        }

        // 3. Positive control: User.read=all & User.gender=yes sees active colleague,
        //    but NOT inactive or soft-deleted user (for BOTH where and pure orderBy).
        $this->auth(userName: 'gender-allowed-user');
        $this->reCreateApplication(reuse: true);
        $allowedRecordService = $this->getInjectableFactory()->create(RecordService::class);

        $allowedIds = $this->collectNoteIds(
            $allowedRecordService->find(CaseObj::ENTITY_TYPE, $case->getId(), $genderWhere)->getCollection()
        );
        $this->assertContains($femalePost->getId(), $allowedIds);
        $this->assertNotContains($inactiveFemalePost->getId(), $allowedIds);
        $this->assertNotContains($softDeletedFemalePost->getId(), $allowedIds);

        $allowedOrderOnlyIds = $this->collectNoteIds(
            $allowedRecordService->find(CaseObj::ENTITY_TYPE, $case->getId(), $genderOrderBy)->getCollection()
        );
        $this->assertContains($femalePost->getId(), $allowedOrderOnlyIds);
        $this->assertNotContains($inactiveFemalePost->getId(), $allowedOrderOnlyIds);
        $this->assertNotContains($softDeletedFemalePost->getId(), $allowedOrderOnlyIds);

        // 4. Portal user is blocked from where[createdByGender] and orderBy[createdByGender].
        $this->auth(userName: 'gender-portal-user', portalId: $portal->getId());
        $portalApp = $this->createApplication(portalId: $portal->getId(), reuse: true);
        $this->setApplication($portalApp);
        $portalRecordService = $this->getInjectableFactory()->create(RecordService::class);

        foreach ([$genderWhere, $genderOrderBy] as $params) {
            $threw = false;

            try {
                $portalRecordService->find(CaseObj::ENTITY_TYPE, $case->getId(), $params);
            } catch (Forbidden) {
                $threw = true;
            }

            $this->assertTrue($threw, 'Expected Forbidden for portal user probing createdByGender.');
        }
    }

    /**
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testWhereAttachmentsEnforceNoteAndEmailAttachmentsAcl(): void
    {
        $em = $this->getEntityManager();

        $this->createUser('att-email-denied', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Email::ENTITY_TYPE => [
                    'attachments' => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ],
        ]);

        $this->createUser('att-email-allowed', [
            Role::FIELD_DATA => [
                CaseObj::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                    Table::ACTION_STREAM => Table::LEVEL_ALL,
                ],
                Email::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $case = $em->createEntity(CaseObj::ENTITY_TYPE, [
            Field::NAME => 'Attachments Filter Case',
        ], [SaveOption::SILENT => true]);

        $email = $em->createEntity(Email::ENTITY_TYPE, [
            Field::NAME => 'Email With Secret Attachment',
            'status' => Email::STATUS_ARCHIVED,
            'parentType' => CaseObj::ENTITY_TYPE,
            'parentId' => $case->getId(),
        ], [SaveOption::SILENT => true]);

        $postWithAttachment = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $postWithAttachment->setType(Note::TYPE_POST);
        $postWithAttachment->setParent($case);
        $postWithAttachment->setPost('Regular post with attachment');
        $em->saveEntity($postWithAttachment);

        $em->createEntity(Attachment::ENTITY_TYPE, [
            Field::NAME => 'post-doc.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $postWithAttachment->getId(),
            'field' => Note::FIELD_ATTACHMENTS,
        ], [SaveOption::SILENT => true]);

        $postWithoutAttachment = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $postWithoutAttachment->setType(Note::TYPE_POST);
        $postWithoutAttachment->setParent($case);
        $postWithoutAttachment->setPost('Regular post without attachment');
        $em->saveEntity($postWithoutAttachment);

        $emailNoteWithAttachment = $em->getRDBRepositoryByClass(Note::class)->getNew();
        $emailNoteWithAttachment->setType(Note::TYPE_EMAIL_RECEIVED);
        $emailNoteWithAttachment->setParent($case);
        $emailNoteWithAttachment->setRelated($email);
        $emailNoteWithAttachment->setData((object) [
            'emailId' => $email->getId(),
            'emailName' => 'Email With Secret Attachment',
        ]);
        $em->saveEntity($emailNoteWithAttachment);

        $em->createEntity(Attachment::ENTITY_TYPE, [
            Field::NAME => 'secret-email-doc.txt',
            'type' => 'text/plain',
            'role' => Attachment::ROLE_ATTACHMENT,
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => $emailNoteWithAttachment->getId(),
            'field' => Note::FIELD_ATTACHMENTS,
        ], [SaveOption::SILENT => true]);

        $attachmentsWhere = SearchParams::create()->withWhere(
            Item::fromRaw(['type' => 'isLinked', 'attribute' => Note::FIELD_ATTACHMENTS])
        );
        $attachmentsIsNotLinkedWhere = SearchParams::create()->withWhere(
            Item::fromRaw(['type' => 'isNotLinked', 'attribute' => Note::FIELD_ATTACHMENTS])
        );

        // 1. Email.attachments=no: excludes Email note across both isLinked and isNotLinked.
        $this->auth(userName: 'att-email-denied');
        $this->reCreateApplication(reuse: true);
        $deniedService = $this->getInjectableFactory()->create(RecordService::class);

        $deniedIds = $this->collectNoteIds(
            $deniedService->find(CaseObj::ENTITY_TYPE, $case->getId(), $attachmentsWhere)->getCollection()
        );
        $this->assertContains($postWithAttachment->getId(), $deniedIds);
        $this->assertNotContains($emailNoteWithAttachment->getId(), $deniedIds);

        $deniedIsNotLinkedIds = $this->collectNoteIds(
            $deniedService->find(CaseObj::ENTITY_TYPE, $case->getId(), $attachmentsIsNotLinkedWhere)->getCollection()
        );
        $this->assertContains($postWithoutAttachment->getId(), $deniedIsNotLinkedIds);
        $this->assertNotContains($postWithAttachment->getId(), $deniedIsNotLinkedIds);
        $this->assertNotContains($emailNoteWithAttachment->getId(), $deniedIsNotLinkedIds);

        // 2. Positive control: Email.attachments=yes sees both Post and Email notes with attachments.
        $this->auth(userName: 'att-email-allowed');
        $this->reCreateApplication(reuse: true);
        $allowedService = $this->getInjectableFactory()->create(RecordService::class);

        $allowedIds = $this->collectNoteIds(
            $allowedService->find(CaseObj::ENTITY_TYPE, $case->getId(), $attachmentsWhere)->getCollection()
        );
        $this->assertContains($postWithAttachment->getId(), $allowedIds);
        $this->assertContains($emailNoteWithAttachment->getId(), $allowedIds);

        // 3. Note.attachments=no (mandatory scopeFieldLevel): where[attachments] throws Forbidden.
        $this->auth(userName: 'admin');
        $this->reCreateApplication(reuse: true);
        $this->getMetadata()->set('app', 'acl', [
            'mandatory' => [
                'scopeFieldLevel' => [
                    Note::ENTITY_TYPE => [
                        Note::FIELD_ATTACHMENTS => false,
                    ],
                ],
            ],
        ]);
        $this->getMetadata()->save();

        try {
            $this->auth(userName: 'att-email-allowed');
            $this->reCreateApplication(reuse: true);
            $noteAttDeniedService = $this->getInjectableFactory()->create(RecordService::class);

            $threw = false;

            try {
                $noteAttDeniedService->find(CaseObj::ENTITY_TYPE, $case->getId(), $attachmentsWhere);
            } catch (Forbidden) {
                $threw = true;
            }

            $this->assertTrue($threw, 'Expected Forbidden when filtering on forbidden Note.attachments.');
        } finally {
            $this->auth(userName: 'admin');
            $this->reCreateApplication(reuse: true);
            $this->getMetadata()->delete('app', 'acl', ['mandatory.scopeFieldLevel.Note']);
            $this->getMetadata()->save();
        }
    }

    /**
     * @param iterable<Note> $collection
     * @return string[]
     */
    private function collectNoteIds(iterable $collection): array
    {
        $ids = [];

        foreach ($collection as $note) {
            $ids[] = $note->getId();
        }

        return $ids;
    }

    /**
     * @param iterable<Note> $collection
     */
    private function firstNoteId(iterable $collection): ?string
    {
        foreach ($collection as $note) {
            return $note->getId();
        }

        return null;
    }
}
