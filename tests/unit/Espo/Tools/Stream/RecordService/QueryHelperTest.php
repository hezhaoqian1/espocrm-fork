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

namespace tests\unit\Espo\Tools\Stream\RecordService;

use Espo\Core\Acl;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\QueryBuilder as OrmQueryBuilder;
use Espo\ORM\Query\Select as OrmSelect;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Stream\RecordService\Helper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class QueryHelperTest extends TestCase
{
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var SelectBuilderFactory&MockObject */
    private SelectBuilderFactory $selectBuilderFactory;
    /** @var AclManager&MockObject */
    private AclManager $aclManager;
    /** @var Helper&MockObject */
    private Helper $helper;
    private Scanner $scanner;
    /** @var User&MockObject */
    private User $user;
    /** @var Metadata&MockObject */
    private Metadata $metadata;
    /** @var Config&MockObject */
    private Config $config;
    private QueryHelper $queryHelper;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $this->aclManager = $this->createMock(AclManager::class);
        $this->helper = $this->createMock(Helper::class);
        $this->scanner = new Scanner($this->entityManager);
        $this->user = $this->createMock(User::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->config = $this->createMock(Config::class);

        $this->entityManager
            ->method('getQueryBuilder')
            ->willReturnCallback(static fn (): OrmQueryBuilder => new OrmQueryBuilder());

        $this->queryHelper = new QueryHelper(
            $this->entityManager,
            $this->selectBuilderFactory,
            $this->aclManager,
            $this->helper,
            $this->scanner,
        );
        $this->queryHelper->setUser($this->user);
        $this->queryHelper->setMetadata($this->metadata);
        $this->queryHelper->setConfig($this->config);
    }

    public function testEmptySearchParamsReturnsPlainNoteBuilderWithoutCallingSelectBuilder(): void
    {
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $query = $this->queryHelper->buildBaseQueryBuilder(SearchParams::create())->build();

        $this->assertSame(Note::ENTITY_TYPE, $query->getFrom());
        $this->assertNull($query->getWhere());
    }

    public function testWhereDataForbiddenDirectNestedAndComplex(): void
    {
        $cases = [
            [['type' => 'contains', 'attribute' => 'data', 'value' => 'secret']],
            [
                [
                    'type' => 'or',
                    'value' => [
                        ['type' => 'equals', 'attribute' => 'type', 'value' => Note::TYPE_POST],
                        ['type' => 'contains', 'attribute' => 'data', 'value' => 'secret'],
                    ],
                ],
            ],
            [
                [
                    'type' => 'not',
                    'value' => [
                        ['type' => 'contains', 'attribute' => 'data', 'value' => 'secret'],
                    ],
                ],
            ],
            [
                [
                    'type' => 'subQueryIn',
                    'value' => [
                        ['type' => 'contains', 'attribute' => 'data', 'value' => 'secret'],
                    ],
                ],
            ],
            [['type' => 'contains', 'attribute' => 'LOWER:(data)', 'value' => 'secret']],
            [['type' => 'contains', 'attribute' => 'note.data', 'value' => 'secret']],
        ];

        foreach ($cases as $where) {
            $this->setUp();
            $this->selectBuilderFactory->expects($this->never())->method('create');

            try {
                $this->queryHelper->buildBaseQueryBuilder(SearchParams::fromRaw(['where' => $where]));
                $this->fail('Expected Forbidden exception for data in where.');
            } catch (Forbidden $e) {
                $this->assertSame("Not allowed 'data' attribute in where.", $e->getMessage());
            }
        }
    }

    public function testMalformedNonArrayWhereSubItemThrowsBadRequest(): void
    {
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $this->expectException(BadRequest::class);

        $this->queryHelper->buildBaseQueryBuilder(
            SearchParams::create()->withWhere(
                Item::fromRaw(['type' => 'and', 'value' => [123]])
            )
        );
    }

    public function testTextFilterExcludesEmailNotesWithSql3vlWhenEmailBodyOrScopeOrLevelDenied(): void
    {
        $cases = [
            ['emailRead' => true, 'emailLevel' => Table::LEVEL_ALL, 'body' => false, 'bodyPlain' => true, 'emailForbiddenAttrs' => []],
            ['emailRead' => true, 'emailLevel' => Table::LEVEL_ALL, 'body' => true, 'bodyPlain' => false, 'emailForbiddenAttrs' => []],
            ['emailRead' => false, 'emailLevel' => Table::LEVEL_ALL, 'body' => true, 'bodyPlain' => true, 'emailForbiddenAttrs' => []],
            ['emailRead' => true, 'emailLevel' => Table::LEVEL_OWN, 'body' => true, 'bodyPlain' => true, 'emailForbiddenAttrs' => []],
            ['emailRead' => true, 'emailLevel' => Table::LEVEL_ALL, 'body' => true, 'bodyPlain' => true, 'emailForbiddenAttrs' => ['body']],
            ['emailRead' => true, 'emailLevel' => Table::LEVEL_ALL, 'body' => true, 'bodyPlain' => true, 'emailForbiddenAttrs' => ['bodyPlain']],
        ];

        foreach ($cases as $case) {
            $this->setUp();

            $acl = $this->createAclMock(
                emailReadAllowed: $case['emailRead'],
                emailReadLevel: $case['emailLevel'],
                emailBodyAllowed: $case['body'],
                emailBodyPlainAllowed: $case['bodyPlain'],
                emailForbiddenAttributes: $case['emailForbiddenAttrs'],
            );
            $this->queryHelper->setAcl($acl);

            $capturedParams = null;
            $this->mockNoteSelectBuilder($capturedParams);

            $query = $this->queryHelper
                ->buildBaseQueryBuilder(SearchParams::create()->withTextFilter('secret-token'))
                ->build();

            $this->assertInstanceOf(SearchParams::class, $capturedParams);
            $this->assertSame('secret-token', $capturedParams->getTextFilter());
            $this->assertExcludeEmailNoteTypes3vlWhere($query->getWhere()?->getRaw());
        }
    }

    public function testWherePostExcludesEmailNotesWithSql3vlWhenEmailBodyDenied(): void
    {
        $whereVariants = [
            [['type' => 'contains', 'attribute' => 'post', 'value' => 'secret']],
            [['type' => 'notContains', 'attribute' => 'post', 'value' => 'secret']],
            [['type' => 'isNotNull', 'attribute' => 'post']],
            [
                [
                    'type' => 'or',
                    'value' => [
                        ['type' => 'contains', 'attribute' => 'post', 'value' => 'secret'],
                        ['type' => 'equals', 'attribute' => 'type', 'value' => Note::TYPE_POST],
                    ],
                ],
            ],
        ];

        foreach ($whereVariants as $where) {
            $this->setUp();

            $acl = $this->createAclMock(
                emailReadAllowed: true,
                emailReadLevel: Table::LEVEL_ALL,
                emailBodyAllowed: false,
                emailBodyPlainAllowed: true,
            );
            $this->queryHelper->setAcl($acl);

            $capturedParams = null;
            $this->mockNoteSelectBuilder($capturedParams);

            $query = $this->queryHelper
                ->buildBaseQueryBuilder(SearchParams::fromRaw(['where' => $where]))
                ->build();

            $this->assertExcludeEmailNoteTypes3vlWhere($query->getWhere()?->getRaw());
        }
    }

    public function testTextFilterAndWherePostAllowEmailNotesWhenEmailBodyAndBodyPlainAllowedAtLevelAll(): void
    {
        $acl = $this->createAclMock(
            emailReadAllowed: true,
            emailReadLevel: Table::LEVEL_ALL,
            emailBodyAllowed: true,
            emailBodyPlainAllowed: true,
        );
        $this->queryHelper->setAcl($acl);

        $capturedParams = null;
        $this->mockNoteSelectBuilder($capturedParams);

        $query = $this->queryHelper
            ->buildBaseQueryBuilder(
                SearchParams::fromRaw([
                    'textFilter' => 'hello',
                    'where' => [
                        ['type' => 'contains', 'attribute' => 'post', 'value' => 'world'],
                    ],
                ])
            )
            ->build();

        $this->assertNull($query->getWhere());
    }

    public function testSelectOffsetMaxSizeAndOrderByAreStrippedBeforePassingToSelectBuilder(): void
    {
        $acl = $this->createAclMock(
            emailReadAllowed: true,
            emailReadLevel: Table::LEVEL_ALL,
            emailBodyAllowed: true,
            emailBodyPlainAllowed: true,
        );
        $this->queryHelper->setAcl($acl);

        $capturedParams = null;
        $this->mockNoteSelectBuilder($capturedParams);

        $searchParams = SearchParams::create()
            ->withPrimaryFilter('updates')
            ->withSelect(['id', 'data'])
            ->withOrderBy('data')
            ->withOrder(SearchParams::ORDER_ASC)
            ->withOffset(10)
            ->withMaxSize(25);

        $query = $this->queryHelper->buildBaseQueryBuilder($searchParams)->build();

        $this->assertInstanceOf(SearchParams::class, $capturedParams);
        $this->assertNull($capturedParams->getSelect());
        $this->assertNull($capturedParams->getOrderBy());
        $this->assertNull($capturedParams->getOffset());
        $this->assertNull($capturedParams->getMaxSize());
        $this->assertSame('updates', $capturedParams->getPrimaryFilter());
        $this->assertSame([], $query->getOrder());
    }

    public function testNullAclFailsClosedForEmailAndUserLinkFilters(): void
    {
        // 1. textFilter without injected Acl -> excludes Email notes via SQL 3VL guard.
        $capturedParams = null;
        $this->mockNoteSelectBuilder($capturedParams);

        $query = $this->queryHelper
            ->buildBaseQueryBuilder(SearchParams::create()->withTextFilter('secret'))
            ->build();

        $this->assertExcludeEmailNoteTypes3vlWhere($query->getWhere()?->getRaw());

        // 2. where createdBy* without injected Acl -> throws Forbidden.
        $this->setUp();
        $capturedParams2 = null;
        $this->mockNoteSelectBuilder($capturedParams2);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("Forbidden link 'createdBy' in where.");

        $this->queryHelper->buildBaseQueryBuilder(
            SearchParams::fromRaw([
                'where' => [
                    ['type' => 'equals', 'attribute' => 'createdById', 'value' => 'u1'],
                ],
            ])
        );
    }

    public function testBuildPostedToPortalQueryIsolatesSessionPortalAndChecksPortalPermission(): void
    {
        $baseBuilder = OrmSelectBuilder::create()->from(Note::ENTITY_TYPE);

        // Case 1: Portal user with no session portalId -> fails closed (returns null).
        $portalUserNoSession = $this->createMock(User::class);
        $portalUserNoSession->method('isPortal')->willReturn(true);
        $portalUserNoSession->method('getPortalId')->willReturn(null);

        $this->assertNull($this->queryHelper->buildPostedToPortalQuery($portalUserNoSession, $baseBuilder));

        // Case 2: Portal user with empty session portalId -> fails closed (returns null).
        $portalUserEmpty = $this->createMock(User::class);
        $portalUserEmpty->method('isPortal')->willReturn(true);
        $portalUserEmpty->method('getPortalId')->willReturn('');

        $this->assertNull($this->queryHelper->buildPostedToPortalQuery($portalUserEmpty, $baseBuilder));

        // Case 3: Portal user logged into specific portalId -> filters NotePortal by portalId and deleted=false.
        $portalUserActive = $this->createMock(User::class);
        $portalUserActive->method('isPortal')->willReturn(true);
        $portalUserActive->method('getId')->willReturn('u-portal-3');
        $portalUserActive->method('getPortalId')->willReturn('portal-a');

        $select = $this->queryHelper->buildPostedToPortalQuery($portalUserActive, $baseBuilder);
        $this->assertNotNull($select);
        $whereRaw = $select->getWhere()?->getRaw();
        $this->assertIsArray($whereRaw);
        $this->assertSame(Note::TARGET_PORTALS, $whereRaw['targetType']);
        $this->assertSame('u-portal-3', $whereRaw['createdById!=']);
        $this->assertFalse($whereRaw['isGlobal']);
        $this->assertArrayHasKey('id=s', $whereRaw);
        $subQuery = $whereRaw['id=s'];
        $this->assertInstanceOf(OrmSelect::class, $subQuery);
        $this->assertSame(
            ['portalId' => 'portal-a', Attribute::DELETED => false],
            $subQuery->getRaw()['whereClause'] ?? null,
        );

        // Case 4: Internal user without portalPermission -> returns null.
        $internalNoPerm = $this->createMock(User::class);
        $internalNoPerm->method('isPortal')->willReturn(false);
        $this->aclManager->method('getPermissionLevel')
            ->with($internalNoPerm, Permission::PORTAL)
            ->willReturn(Table::LEVEL_NO);

        $this->assertNull($this->queryHelper->buildPostedToPortalQuery($internalNoPerm, $baseBuilder));

        // Case 5: Internal user with portalPermission === YES -> returns portals query.
        $this->setUp();
        $internalWithPerm = $this->createMock(User::class);
        $internalWithPerm->method('isPortal')->willReturn(false);
        $internalWithPerm->method('getId')->willReturn('u-internal');
        $this->aclManager->method('getPermissionLevel')
            ->with($internalWithPerm, Permission::PORTAL)
            ->willReturn(Table::LEVEL_YES);

        $internalSelect = $this->queryHelper->buildPostedToPortalQuery($internalWithPerm, $baseBuilder);
        $this->assertNotNull($internalSelect);
        $this->assertSame(Note::TARGET_PORTALS, $internalSelect->getWhere()?->getRaw()['targetType'] ?? null);
    }

    public function testWhereCreatedByGenderForbiddenWhenUserGenderDeniedAndOraclesBlocked(): void
    {
        $directVariants = [
            [['type' => 'equals', 'attribute' => 'createdByGender', 'value' => 'Female']],
            [['type' => 'equals', 'attribute' => 'note.createdByGender', 'value' => 'Female']],
            [['type' => 'equals', 'attribute' => 'LOWER:(createdByGender)', 'value' => 'female']],
            [['type' => 'equals', 'attribute' => 'createdBy.gender', 'value' => 'Female']],
        ];

        // 1. User.gender denied -> all shapes throw Forbidden.
        foreach ($directVariants as $where) {
            $this->setUp();

            $acl = $this->createAclMock(
                emailReadAllowed: true,
                emailReadLevel: Table::LEVEL_ALL,
                emailBodyAllowed: true,
                emailBodyPlainAllowed: true,
                userReadAllowed: true,
                userGenderAllowed: false,
            );
            $this->queryHelper->setAcl($acl);

            $capturedParams = null;
            $this->mockNoteSelectBuilder($capturedParams);

            try {
                $this->queryHelper->buildBaseQueryBuilder(SearchParams::fromRaw(['where' => $where]));
                $this->fail('Expected Forbidden for createdByGender when User.gender denied.');
            } catch (Forbidden $e) {
                $this->assertStringContainsString('in where.', $e->getMessage());
            }
        }

        // 2. User.gender in forbiddenAttrs or User scope denied -> throws Forbidden.
        foreach ([
            ['userReadAllowed' => false, 'userGenderAllowed' => true, 'userForbiddenAttrs' => []],
            ['userReadAllowed' => true, 'userGenderAllowed' => true, 'userForbiddenAttrs' => ['gender']],
        ] as $cfg) {
            $this->setUp();

            $acl = $this->createAclMock(
                emailReadAllowed: true,
                emailReadLevel: Table::LEVEL_ALL,
                emailBodyAllowed: true,
                emailBodyPlainAllowed: true,
                userReadAllowed: $cfg['userReadAllowed'],
                userGenderAllowed: $cfg['userGenderAllowed'],
                userForbiddenAttributes: $cfg['userForbiddenAttrs'],
            );
            $this->queryHelper->setAcl($acl);

            $capturedParams = null;
            $this->mockNoteSelectBuilder($capturedParams);

            try {
                $this->queryHelper->buildBaseQueryBuilder(
                    SearchParams::fromRaw([
                        'where' => [
                            ['type' => 'equals', 'attribute' => 'createdByGender', 'value' => 'Female'],
                        ],
                    ])
                );
                $this->fail('Expected Forbidden for restricted user filtering by createdByGender.');
            } catch (Forbidden $e) {
                $this->assertSame("Forbidden attribute 'createdByGender' in where.", $e->getMessage());
            }
        }

        // 3. Even when User.gender is allowed, disjunctive / negated / subQueryIn oracle patterns on createdBy* are blocked for non-SuperAdmin!
        $oracleVariants = [
            [
                [
                    'type' => 'or',
                    'value' => [
                        ['type' => 'equals', 'attribute' => 'type', 'value' => Note::TYPE_POST],
                        ['type' => 'equals', 'attribute' => 'createdByGender', 'value' => 'Female'],
                    ],
                ],
            ],
            [
                [
                    'type' => 'not',
                    'value' => [
                        ['type' => 'equals', 'attribute' => 'createdByGender', 'value' => 'Male'],
                    ],
                ],
            ],
            [
                [
                    'type' => 'subQueryIn',
                    'value' => [
                        ['type' => 'equals', 'attribute' => 'createdBy.gender', 'value' => 'Female'],
                    ],
                ],
            ],
        ];

        foreach ($oracleVariants as $where) {
            $this->setUp();
            $this->user->method('isSuperAdmin')->willReturn(false);
            $this->user->method('isEffectiveAdmin')->willReturn(false);

            $acl = $this->createAclMock(
                emailReadAllowed: true,
                emailReadLevel: Table::LEVEL_ALL,
                emailBodyAllowed: true,
                emailBodyPlainAllowed: true,
                userReadAllowed: true,
                userReadLevel: Table::LEVEL_ALL,
                userGenderAllowed: true,
            );
            $this->queryHelper->setAcl($acl);

            $capturedParams = null;
            $this->mockNoteSelectBuilder($capturedParams);

            try {
                $this->queryHelper->buildBaseQueryBuilder(SearchParams::fromRaw(['where' => $where]));
                $this->fail('Expected Forbidden for existence-oracle filter on createdBy.');
            } catch (Forbidden $e) {
                $this->assertSame("Forbidden existence-oracle filter on 'createdBy'.", $e->getMessage());
            }
        }
    }

    public function testWhereCreatedByGenderAppliesUserAclConstraintForRegularUserAndBypassesForSuperAdmin(): void
    {
        // 1. Regular user with User.read=all and User.gender=yes gets createdById ACL subquery constraint.
        $this->user->method('isSuperAdmin')->willReturn(false);
        $this->user->method('isEffectiveAdmin')->willReturn(false);
        $this->config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'systemUserId' => 'system',
                'personNameFormat' => 'firstLast',
                default => null,
            }
        );

        $acl = $this->createAclMock(
            emailReadAllowed: true,
            emailReadLevel: Table::LEVEL_ALL,
            emailBodyAllowed: true,
            emailBodyPlainAllowed: true,
            userReadAllowed: true,
            userReadLevel: Table::LEVEL_ALL,
            userGenderAllowed: true,
            emailFromAllowed: true,
        );
        $this->queryHelper->setAcl($acl);

        $noteSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $noteSelectBuilder->method('from')->with(Note::ENTITY_TYPE)->willReturnSelf();
        $noteSelectBuilder->method('withComplexExpressionsForbidden')->willReturnSelf();
        $noteSelectBuilder->method('withWherePermissionCheck')->willReturnSelf();
        $noteSelectBuilder->method('withSearchParams')->willReturnSelf();
        $noteSelectBuilder->method('buildQueryBuilder')->willReturn(OrmSelectBuilder::create()->from(Note::ENTITY_TYPE));

        $userSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $userSelectBuilder->expects($this->once())->method('from')->with(User::ENTITY_TYPE)->willReturnSelf();
        $userSelectBuilder->expects($this->once())->method('forUser')->with($this->user)->willReturnSelf();
        $userSelectBuilder->expects($this->once())->method('withAccessControlFilter')->willReturnSelf();
        $userSelectBuilder->expects($this->once())->method('buildQueryBuilder')->willReturn(OrmSelectBuilder::create()->from(User::ENTITY_TYPE));

        $call = 0;
        $this->selectBuilderFactory->expects($this->exactly(2))->method('create')->willReturnCallback(
            static function () use (&$call, $noteSelectBuilder, $userSelectBuilder): CoreSelectBuilder {
                $call++;

                return $call === 1 ? $noteSelectBuilder : $userSelectBuilder;
            }
        );

        $query = $this->queryHelper
            ->buildBaseQueryBuilder(
                SearchParams::fromRaw([
                    'where' => [
                        ['type' => 'equals', 'attribute' => 'createdByGender', 'value' => 'Female'],
                    ],
                ])
            )
            ->build();

        $whereRaw = $query->getWhere()?->getRaw();
        $this->assertIsArray($whereRaw);
        $this->assertArrayHasKey('OR', $whereRaw);
        // OR contains: readableUsersQuery IN, IS_NULL:(createdById):, systemUsersQuery IN, createdById = 'system'.
        $this->assertCount(4, $whereRaw['OR']);
        $this->assertArrayHasKey('createdById=s', $whereRaw['OR'][0]);
        $this->assertSame(['IS_NULL:(createdById):' => null], $whereRaw['OR'][1]);
        $this->assertArrayHasKey('createdById=s', $whereRaw['OR'][2]);
        $this->assertSame(['createdById=:' => "'system'"], $whereRaw['OR'][3]);

        // 2. Unrestricted SuperAdmin bypasses createdById ACL constraint and email exclusion.
        $this->setUp();
        $this->user->method('isSuperAdmin')->willReturn(true);
        $this->user->method('isEffectiveAdmin')->willReturn(true);
        $this->config->method('get')->willReturnCallback(
            static fn (string $key): mixed => $key === 'personNameFormat' ? 'firstLast' : null
        );

        $superAcl = $this->createAclMock(
            emailReadAllowed: true,
            emailReadLevel: Table::LEVEL_ALL,
            emailBodyAllowed: true,
            emailBodyPlainAllowed: true,
            userReadAllowed: true,
            userReadLevel: Table::LEVEL_ALL,
            userGenderAllowed: true,
            emailFromAllowed: true,
            isAdmin: true,
        );
        $this->queryHelper->setAcl($superAcl);

        $capturedSuperParams = null;
        $this->mockNoteSelectBuilder($capturedSuperParams);

        $superQuery = $this->queryHelper
            ->buildBaseQueryBuilder(
                SearchParams::fromRaw([
                    'where' => [
                        ['type' => 'equals', 'attribute' => 'createdByGender', 'value' => 'Female'],
                    ],
                ])
            )
            ->build();

        $this->assertNull($superQuery->getWhere());
    }

    public function testWhereAttachmentsExcludesEmailNotesWithSql3vlWhenEmailAttachmentsDeniedAndAllowsWhenPermitted(): void
    {
        $deniedCases = [
            ['emailRead' => true, 'emailLevel' => Table::LEVEL_ALL, 'emailAttachments' => false, 'emailForbiddenAttrs' => [], 'emailForbiddenLinks' => []],
            ['emailRead' => false, 'emailLevel' => Table::LEVEL_ALL, 'emailAttachments' => true, 'emailForbiddenAttrs' => [], 'emailForbiddenLinks' => []],
            ['emailRead' => true, 'emailLevel' => Table::LEVEL_TEAM, 'emailAttachments' => true, 'emailForbiddenAttrs' => [], 'emailForbiddenLinks' => []],
            ['emailRead' => true, 'emailLevel' => Table::LEVEL_ALL, 'emailAttachments' => true, 'emailForbiddenAttrs' => ['attachmentsIds'], 'emailForbiddenLinks' => []],
            ['emailRead' => true, 'emailLevel' => Table::LEVEL_ALL, 'emailAttachments' => true, 'emailForbiddenAttrs' => [], 'emailForbiddenLinks' => ['attachments']],
        ];

        foreach ($deniedCases as $case) {
            $this->setUp();

            $acl = $this->createAclMock(
                emailReadAllowed: $case['emailRead'],
                emailReadLevel: $case['emailLevel'],
                emailBodyAllowed: true,
                emailBodyPlainAllowed: true,
                emailForbiddenAttributes: $case['emailForbiddenAttrs'],
                emailForbiddenLinks: $case['emailForbiddenLinks'],
                emailAttachmentsAllowed: $case['emailAttachments'],
            );
            $this->queryHelper->setAcl($acl);

            $capturedParams = null;
            $this->mockNoteSelectBuilder($capturedParams);

            $query = $this->queryHelper
                ->buildBaseQueryBuilder(
                    SearchParams::fromRaw([
                        'where' => [
                            ['type' => 'isLinked', 'attribute' => 'attachments'],
                        ],
                    ])
                )
                ->build();

            $this->assertExcludeEmailNoteTypes3vlWhere($query->getWhere()?->getRaw());
        }

        // Positive control: Email.read=all and Email.attachments allowed -> no email exclusion injected.
        $this->setUp();

        $aclAllowed = $this->createAclMock(
            emailReadAllowed: true,
            emailReadLevel: Table::LEVEL_ALL,
            emailBodyAllowed: true,
            emailBodyPlainAllowed: true,
            emailAttachmentsAllowed: true,
        );
        $this->queryHelper->setAcl($aclAllowed);

        $capturedAllowed = null;
        $this->mockNoteSelectBuilder($capturedAllowed);

        $allowedQuery = $this->queryHelper
            ->buildBaseQueryBuilder(
                SearchParams::fromRaw([
                    'where' => [
                        ['type' => 'isLinked', 'attribute' => 'attachments'],
                    ],
                ])
            )
            ->build();

        $this->assertNull($allowedQuery->getWhere());
    }

    public function testBuildAccessQueriesBuildsAllTeamOwnQueriesWithEmailAndLiveRelatedGuards(): void
    {
        $baseBuilder = OrmSelectBuilder::create()->from(Note::ENTITY_TYPE);

        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('u-reg');
        $regularUser->method('getTeamIdList')->willReturn(['t-1']);

        $this->helper->method('getOnlyTeamEntityTypeList')->with($regularUser)->willReturn(['Account']);
        $this->helper->method('getOnlyOwnEntityTypeList')->with($regularUser)->willReturn(['Opportunity']);

        $this->aclManager->method('checkScope')->willReturn(true);
        $this->aclManager->method('getLevel')->with($regularUser, Email::ENTITY_TYPE, Table::ACTION_READ)->willReturn(Table::LEVEL_OWN);

        $repo = $this->createMock(RDBRepository::class);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getRepository')->willReturn($repo);

        $this->selectBuilderFactory->method('create')->willReturnCallback(
            function () use ($regularUser): CoreSelectBuilder {
                $fromType = null;
                $sb = $this->createMock(CoreSelectBuilder::class);
                $sb->method('from')->willReturnCallback(
                    static function (string $entityType) use (&$fromType, $sb): CoreSelectBuilder {
                        $fromType = $entityType;

                        return $sb;
                    }
                );
                $sb->method('forUser')->with($regularUser)->willReturnSelf();
                $sb->method('withAccessControlFilter')->willReturnSelf();
                $sb->method('buildQueryBuilder')->willReturnCallback(
                    static fn (): OrmSelectBuilder => OrmSelectBuilder::create()->from($fromType ?? 'Account')
                );

                return $sb;
            }
        );

        $queryList = [];
        $this->queryHelper->buildAccessQueries(
            user: $regularUser,
            baseBuilder: $baseBuilder,
            queryList: $queryList,
            super: false,
        );

        $this->assertCount(3, $queryList);
    }

    private function assertExcludeEmailNoteTypes3vlWhere(mixed $whereRaw): void
    {
        $this->assertSame(
            [
                'OR' => [
                    [
                        [
                            'OR' => [
                                ['IS_NULL:(type):' => null],
                                ['type!=' => [Note::TYPE_EMAIL_SENT, Note::TYPE_EMAIL_RECEIVED]],
                            ],
                        ],
                        [
                            'OR' => [
                                ['IS_NULL:(relatedType):' => null],
                                ['relatedType!=:' => "'Email'"],
                            ],
                        ],
                    ],
                ],
            ],
            $whereRaw,
        );
    }

    /**
     * @param string[] $emailForbiddenAttributes
     * @param string[] $emailForbiddenLinks
     * @param string[] $userForbiddenAttributes
     * @return Acl&MockObject
     */
    private function createAclMock(
        bool $emailReadAllowed,
        string $emailReadLevel = Table::LEVEL_ALL,
        bool $emailBodyAllowed = true,
        bool $emailBodyPlainAllowed = true,
        array $emailForbiddenAttributes = [],
        array $emailForbiddenLinks = [],
        bool $emailAttachmentsAllowed = true,
        bool $emailFromAllowed = true,
        bool $userReadAllowed = true,
        string $userReadLevel = Table::LEVEL_OWN,
        bool $userGenderAllowed = false,
        array $userForbiddenAttributes = [],
        bool $isAdmin = false,
    ): Acl {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn($isAdmin);

        $acl->method('checkScope')->willReturnCallback(
            static function (string $scope, ?string $action = null) use ($emailReadAllowed, $userReadAllowed): bool {
                if ($scope === Email::ENTITY_TYPE) {
                    return $emailReadAllowed;
                }

                if ($scope === User::ENTITY_TYPE) {
                    return $userReadAllowed;
                }

                return true;
            }
        );

        $acl->method('getLevel')->willReturnCallback(
            static function (string $scope, string $action) use ($emailReadLevel, $userReadLevel): string {
                if ($scope === Email::ENTITY_TYPE && $action === Table::ACTION_READ) {
                    return $emailReadLevel;
                }

                if ($scope === User::ENTITY_TYPE && $action === Table::ACTION_READ) {
                    return $userReadLevel;
                }

                return Table::LEVEL_ALL;
            }
        );

        $acl->method('checkField')->willReturnCallback(
            static function (string $scope, string $field, ?string $action = null) use (
                $emailBodyAllowed,
                $emailBodyPlainAllowed,
                $emailAttachmentsAllowed,
                $emailFromAllowed,
                $userGenderAllowed,
            ): bool {
                if ($scope === Email::ENTITY_TYPE && $field === 'body') {
                    return $emailBodyAllowed;
                }

                if ($scope === Email::ENTITY_TYPE && $field === 'bodyPlain') {
                    return $emailBodyPlainAllowed;
                }

                if ($scope === Email::ENTITY_TYPE && $field === 'attachments') {
                    return $emailAttachmentsAllowed;
                }

                if ($scope === Email::ENTITY_TYPE && $field === 'from') {
                    return $emailFromAllowed;
                }

                if ($scope === User::ENTITY_TYPE && $field === 'gender') {
                    return $userGenderAllowed;
                }

                return true;
            }
        );

        $acl->method('getScopeForbiddenFieldList')->willReturn([]);

        $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static function (string $scope, string $action = Table::ACTION_READ) use (
                $emailForbiddenAttributes,
                $userForbiddenAttributes,
            ): array {
                if ($scope === Email::ENTITY_TYPE) {
                    return $emailForbiddenAttributes;
                }

                if ($scope === User::ENTITY_TYPE) {
                    return $userForbiddenAttributes;
                }

                return [];
            }
        );

        $acl->method('getScopeForbiddenLinkList')->willReturnCallback(
            static fn (string $scope, string $action = Table::ACTION_READ): array =>
                $scope === Email::ENTITY_TYPE ? $emailForbiddenLinks : []
        );

        return $acl;
    }

    private function mockNoteSelectBuilder(?SearchParams &$capturedParams): void
    {
        $ormBuilder = OrmSelectBuilder::create()->from(Note::ENTITY_TYPE);

        $selectBuilder = $this->createMock(CoreSelectBuilder::class);
        $selectBuilder->expects($this->once())->method('from')->with(Note::ENTITY_TYPE)->willReturnSelf();
        $selectBuilder->expects($this->once())->method('withComplexExpressionsForbidden')->willReturnSelf();
        $selectBuilder->expects($this->once())->method('withWherePermissionCheck')->willReturnSelf();
        $selectBuilder->expects($this->once())->method('withSearchParams')->willReturnCallback(
            static function (SearchParams $params) use (&$capturedParams, $selectBuilder): CoreSelectBuilder {
                $capturedParams = $params;

                return $selectBuilder;
            }
        );
        $selectBuilder->expects($this->once())->method('buildQueryBuilder')->willReturn($ormBuilder);

        $this->selectBuilderFactory->expects($this->once())->method('create')->willReturn($selectBuilder);
    }
}
