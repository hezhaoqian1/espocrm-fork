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
