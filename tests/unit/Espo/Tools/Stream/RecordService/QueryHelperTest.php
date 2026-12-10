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

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\User;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\QueryBuilder as OrmQueryBuilder;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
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
    /** @var UserAclManagerProvider&MockObject */
    private UserAclManagerProvider $userAclManagerProvider;
    /** @var Metadata&MockObject */
    private Metadata $metadata;
    private QueryHelper $queryHelper;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $this->aclManager = $this->createMock(AclManager::class);
        $this->helper = $this->createMock(Helper::class);
        $this->scanner = new Scanner($this->entityManager);
        $this->user = $this->createMock(User::class);
        $this->userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $this->metadata = $this->createMock(Metadata::class);

        $this->entityManager
            ->method('getQueryBuilder')
            ->willReturnCallback(static fn (): OrmQueryBuilder => new OrmQueryBuilder());

        $this->metadata
            ->method('get')
            ->willReturn(['post']);

        $this->queryHelper = new QueryHelper(
            $this->entityManager,
            $this->selectBuilderFactory,
            $this->aclManager,
            $this->helper,
            $this->scanner,
            $this->user,
            $this->userAclManagerProvider,
            $this->metadata,
        );
    }

    public function testEmptySearchParamsForInternalUserReturnsPlainNoteBuilder(): void
    {
        $this->user->method('isPortal')->willReturn(false);
        $this->userAclManagerProvider->expects($this->never())->method('get');
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $query = $this->queryHelper->buildBaseQueryBuilder(SearchParams::create())->build();

        $this->assertSame(Note::ENTITY_TYPE, $query->getFrom());
        $this->assertNull($query->getWhere());
    }

    public function testEmptySearchParamsForPortalUserEnforcesIsInternalFalse(): void
    {
        $this->user->method('isPortal')->willReturn(true);
        $this->userAclManagerProvider->expects($this->never())->method('get');
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $query = $this->queryHelper->buildBaseQueryBuilder(SearchParams::create())->build();

        $this->assertSame([Note::FIELD_IS_INTERNAL => false], $query->getWhere()?->getRaw());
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

    public function testWhereSuperParentForbidden(): void
    {
        foreach (['superParent', 'superParentId', 'superParentType'] as $attr) {
            $this->setUp();
            $this->selectBuilderFactory->expects($this->never())->method('create');

            try {
                $this->queryHelper->buildBaseQueryBuilder(
                    SearchParams::fromRaw([
                        'where' => [
                            ['type' => 'equals', 'attribute' => $attr, 'value' => 'acc1'],
                        ],
                    ])
                );
                $this->fail("Expected Forbidden exception for '$attr' in where.");
            } catch (Forbidden $e) {
                $this->assertSame("Not allowed 'superParent' attribute in where.", $e->getMessage());
            }
        }
    }

    public function testWherePostForbiddenWhenNotePostDenied(): void
    {
        $acl = $this->createAclManagerMock(
            notePostAllowed: false,
            emailReadAllowed: true,
            emailBodyAllowed: true,
            emailBodyPlainAllowed: true,
        );
        $this->userAclManagerProvider->method('get')->with($this->user)->willReturn($acl);
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("Forbidden attribute 'post' in where.");

        $this->queryHelper->buildBaseQueryBuilder(
            SearchParams::fromRaw([
                'where' => [
                    ['type' => 'contains', 'attribute' => 'post', 'value' => 'secret'],
                ],
            ])
        );
    }

    public function testWherePostForbiddenWhenNotePostInForbiddenAttributeList(): void
    {
        $acl = $this->createAclManagerMock(
            notePostAllowed: true,
            emailReadAllowed: true,
            emailBodyAllowed: true,
            emailBodyPlainAllowed: true,
            noteForbiddenAttributes: [Note::FIELD_POST],
        );
        $this->userAclManagerProvider->method('get')->with($this->user)->willReturn($acl);
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage("Forbidden attribute 'post' in where.");

        $this->queryHelper->buildBaseQueryBuilder(
            SearchParams::fromRaw([
                'where' => [
                    [
                        'type' => 'or',
                        'value' => [
                            ['type' => 'contains', 'attribute' => 'post', 'value' => 'secret'],
                            ['type' => 'equals', 'attribute' => 'type', 'value' => Note::TYPE_POST],
                        ],
                    ],
                ],
            ])
        );
    }

    public function testTextFilterForcesEmptyResultAndSkipsSelectBuilderWhenNotePostDenied(): void
    {
        $this->user->method('isPortal')->willReturn(false);

        $acl = $this->createAclManagerMock(
            notePostAllowed: false,
            emailReadAllowed: true,
            emailBodyAllowed: true,
            emailBodyPlainAllowed: true,
        );
        $this->userAclManagerProvider->method('get')->with($this->user)->willReturn($acl);
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $query = $this->queryHelper
            ->buildBaseQueryBuilder(SearchParams::create()->withTextFilter('ft:confidential'))
            ->build();

        $this->assertSame([Attribute::ID => null], $query->getWhere()?->getRaw());
    }

    public function testTextFilterWithPrimaryFilterStripsTextFilterAndForcesEmptyWhenNotePostDenied(): void
    {
        $this->user->method('isPortal')->willReturn(false);

        $acl = $this->createAclManagerMock(
            notePostAllowed: false,
            emailReadAllowed: true,
            emailBodyAllowed: true,
            emailBodyPlainAllowed: true,
        );
        $this->userAclManagerProvider->method('get')->with($this->user)->willReturn($acl);

        $capturedParams = null;
        $this->mockSelectBuilder($capturedParams);

        $query = $this->queryHelper
            ->buildBaseQueryBuilder(
                SearchParams::create()
                    ->withTextFilter('secret')
                    ->withPrimaryFilter('posts')
            )
            ->build();

        $this->assertInstanceOf(SearchParams::class, $capturedParams);
        $this->assertNull($capturedParams->getTextFilter());
        $this->assertSame('posts', $capturedParams->getPrimaryFilter());
        $this->assertSame([Attribute::ID => null], $query->getWhere()?->getRaw());
    }

    public function testTextFilterExcludesEmailNotesWhenEmailBodyOrBodyPlainOrScopeDenied(): void
    {
        $cases = [
            ['emailRead' => true, 'body' => false, 'bodyPlain' => true, 'emailForbiddenAttrs' => []],
            ['emailRead' => true, 'body' => true, 'bodyPlain' => false, 'emailForbiddenAttrs' => []],
            ['emailRead' => false, 'body' => true, 'bodyPlain' => true, 'emailForbiddenAttrs' => []],
            ['emailRead' => true, 'body' => true, 'bodyPlain' => true, 'emailForbiddenAttrs' => ['body']],
            ['emailRead' => true, 'body' => true, 'bodyPlain' => true, 'emailForbiddenAttrs' => ['bodyPlain']],
        ];

        foreach ($cases as $case) {
            $this->setUp();
            $this->user->method('isPortal')->willReturn(false);

            $acl = $this->createAclManagerMock(
                notePostAllowed: true,
                emailReadAllowed: $case['emailRead'],
                emailBodyAllowed: $case['body'],
                emailBodyPlainAllowed: $case['bodyPlain'],
                emailForbiddenAttributes: $case['emailForbiddenAttrs'],
            );
            $this->userAclManagerProvider->method('get')->with($this->user)->willReturn($acl);

            $capturedParams = null;
            $this->mockSelectBuilder($capturedParams);

            $query = $this->queryHelper
                ->buildBaseQueryBuilder(SearchParams::create()->withTextFilter('secret-token'))
                ->build();

            $this->assertInstanceOf(SearchParams::class, $capturedParams);
            $this->assertSame('secret-token', $capturedParams->getTextFilter());
            $this->assertSame(
                [Note::FIELD_TYPE . '!=' => [Note::TYPE_EMAIL_RECEIVED, Note::TYPE_EMAIL_SENT]],
                $query->getWhere()?->getRaw(),
            );
        }
    }

    public function testWherePostExcludesEmailNotesWhenEmailBodyDenied(): void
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
            $this->user->method('isPortal')->willReturn(false);

            $acl = $this->createAclManagerMock(
                notePostAllowed: true,
                emailReadAllowed: true,
                emailBodyAllowed: false,
                emailBodyPlainAllowed: true,
            );
            $this->userAclManagerProvider->method('get')->with($this->user)->willReturn($acl);

            $capturedParams = null;
            $this->mockSelectBuilder($capturedParams);

            $query = $this->queryHelper
                ->buildBaseQueryBuilder(SearchParams::fromRaw(['where' => $where]))
                ->build();

            $this->assertSame(
                [Note::FIELD_TYPE . '!=' => [Note::TYPE_EMAIL_RECEIVED, Note::TYPE_EMAIL_SENT]],
                $query->getWhere()?->getRaw(),
            );
        }
    }

    public function testTextFilterAndWherePostAllowEmailNotesWhenEmailBodyAndBodyPlainAllowed(): void
    {
        $this->user->method('isPortal')->willReturn(false);

        $acl = $this->createAclManagerMock(
            notePostAllowed: true,
            emailReadAllowed: true,
            emailBodyAllowed: true,
            emailBodyPlainAllowed: true,
        );
        $this->userAclManagerProvider->method('get')->with($this->user)->willReturn($acl);

        $capturedParams = null;
        $this->mockSelectBuilder($capturedParams);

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

    public function testSelectAndOrderByAreStrippedBeforePassingToSelectBuilder(): void
    {
        $this->user->method('isPortal')->willReturn(false);

        $acl = $this->createAclManagerMock(
            notePostAllowed: true,
            emailReadAllowed: true,
            emailBodyAllowed: true,
            emailBodyPlainAllowed: true,
        );
        $this->userAclManagerProvider->method('get')->with($this->user)->willReturn($acl);

        $capturedParams = null;
        $this->mockSelectBuilder($capturedParams);

        $searchParams = SearchParams::create()
            ->withPrimaryFilter('updates')
            ->withSelect(['id', 'data'])
            ->withOrderBy('data')
            ->withOrder(SearchParams::ORDER_ASC)
            ->withOffset(10)
            ->withMaxSize(25);

        $this->queryHelper->buildBaseQueryBuilder($searchParams);

        $this->assertInstanceOf(SearchParams::class, $capturedParams);
        $this->assertNull($capturedParams->getSelect());
        $this->assertNull($capturedParams->getOrderBy());
        $this->assertNull($capturedParams->getOrder());
        $this->assertNull($capturedParams->getOffset());
        $this->assertNull($capturedParams->getMaxSize());
        $this->assertSame('updates', $capturedParams->getPrimaryFilter());
    }

    public function testNotAvailableAclFailsClosedForFilteredQueries(): void
    {
        // 1. textFilter -> strips textFilter, returns impossible-match query without calling SelectBuilder.
        $this->user->method('isPortal')->willReturn(true);
        $this->userAclManagerProvider->method('get')->with($this->user)->willThrowException(new NotAvailable());
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $query = $this->queryHelper
            ->buildBaseQueryBuilder(SearchParams::create()->withTextFilter('secret'))
            ->build();

        $rawWhere = $query->getWhere()?->getRaw();
        $this->assertIsArray($rawWhere);
        $this->assertCount(2, $rawWhere);
        $this->assertArrayHasKey(Note::FIELD_IS_INTERNAL, $rawWhere);
        $this->assertFalse($rawWhere[Note::FIELD_IS_INTERNAL]);
        $this->assertArrayHasKey(Attribute::ID, $rawWhere);
        $this->assertNull($rawWhere[Attribute::ID]);

        // 2. primaryFilter -> throws Forbidden instead of crashing inside SelectBuilder.
        $this->setUp();
        $this->user->method('isPortal')->willReturn(true);
        $this->userAclManagerProvider->method('get')->with($this->user)->willThrowException(new NotAvailable());
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $this->expectException(Forbidden::class);
        $this->queryHelper->buildBaseQueryBuilder(SearchParams::create()->withPrimaryFilter('posts'));
    }

    public function testBuildPostedToPortalQueryExcludesInactivePortalsAndIsolatesSessionPortal(): void
    {
        $baseBuilder = OrmSelectBuilder::create()->from(Note::ENTITY_TYPE);

        // Case 1: Portal user with no session portalId -> returns only active linked portals + isInternal=false.
        $portalUser = $this->createMock(User::class);
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('hasId')->willReturn(true);
        $portalUser->method('getId')->willReturn('u-portal-1');
        $portalUser->method('getPortalId')->willReturn(null);

        $activePortal = $this->createMock(Portal::class);
        $activePortal->method('getId')->willReturn('portal-active');

        $relationBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $relationBuilder->expects($this->once())->method('where')->with(['isActive' => true])->willReturnSelf();
        $relationBuilder->expects($this->once())->method('find')->willReturn(new EntityCollection([$activePortal]));

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())->method('select')->with([Attribute::ID])->willReturn($relationBuilder);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())->method('getRelation')->with($portalUser, User::LINK_PORTALS)->willReturn($relation);
        $this->entityManager->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepo);

        $select = $this->queryHelper->buildPostedToPortalQuery($portalUser, $baseBuilder);
        $this->assertNotNull($select);
        $whereRaw = $select->getWhere()?->getRaw();
        $this->assertIsArray($whereRaw);
        $this->assertFalse($whereRaw[Note::FIELD_IS_INTERNAL]);
        $this->assertSame(Note::TARGET_PORTALS, $whereRaw['targetType']);

        // Case 2: Portal user with only inactive portals -> returns null.
        $this->setUp();
        $portalUser2 = $this->createMock(User::class);
        $portalUser2->method('isPortal')->willReturn(true);
        $portalUser2->method('hasId')->willReturn(true);
        $portalUser2->method('getId')->willReturn('u-portal-2');
        $portalUser2->method('getPortalId')->willReturn(null);

        $relationBuilder2 = $this->createMock(RDBRelationSelectBuilder::class);
        $relationBuilder2->method('where')->with(['isActive' => true])->willReturnSelf();
        $relationBuilder2->method('find')->willReturn(new EntityCollection([]));

        $relation2 = $this->createMock(RDBRelation::class);
        $relation2->method('select')->willReturn($relationBuilder2);

        $userRepo2 = $this->createMock(RDBRepository::class);
        $userRepo2->method('getRelation')->willReturn($relation2);
        $this->entityManager->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepo2);

        $this->assertNull($this->queryHelper->buildPostedToPortalQuery($portalUser2, $baseBuilder));

        // Case 3: Portal user logged into specific portalId -> filters relation by both isActive=true AND id=portalId.
        $this->setUp();
        $portalUser3 = $this->createMock(User::class);
        $portalUser3->method('isPortal')->willReturn(true);
        $portalUser3->method('hasId')->willReturn(true);
        $portalUser3->method('getId')->willReturn('u-portal-3');
        $portalUser3->method('getPortalId')->willReturn('portal-a');

        $portalA = $this->createMock(Portal::class);
        $portalA->method('getId')->willReturn('portal-a');

        $seenWheres = [];
        $relationBuilder3 = $this->createMock(RDBRelationSelectBuilder::class);
        $relationBuilder3->method('where')->willReturnCallback(
            static function (mixed $clause) use (&$seenWheres, $relationBuilder3): RDBRelationSelectBuilder {
                $seenWheres[] = $clause;

                return $relationBuilder3;
            }
        );
        $relationBuilder3->method('find')->willReturn(new EntityCollection([$portalA]));

        $relation3 = $this->createMock(RDBRelation::class);
        $relation3->method('select')->willReturn($relationBuilder3);

        $userRepo3 = $this->createMock(RDBRepository::class);
        $userRepo3->method('getRelation')->willReturn($relation3);
        $this->entityManager->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepo3);

        $select3 = $this->queryHelper->buildPostedToPortalQuery($portalUser3, $baseBuilder);
        $this->assertNotNull($select3);
        $this->assertSame([['isActive' => true], [Attribute::ID => 'portal-a']], $seenWheres);

        // Case 4: Internal user without portalPermission -> returns null.
        $this->setUp();
        $internalUser = $this->createMock(User::class);
        $internalUser->method('isPortal')->willReturn(false);
        $this->aclManager->method('getPermissionLevel')
            ->with($internalUser, Permission::PORTAL)
            ->willReturn(Table::LEVEL_NO);

        $this->assertNull($this->queryHelper->buildPostedToPortalQuery($internalUser, $baseBuilder));
    }

    public function testSuperParentNameInWhereThrowsForbiddenAndMalformedNonArrayThrowsBadRequest(): void
    {
        $this->user->method('isPortal')->willReturn(false);

        $threwForbidden = false;

        try {
            $this->queryHelper->buildBaseQueryBuilder(
                SearchParams::create()->withWhere(
                    Item::fromRaw(['type' => 'equals', 'attribute' => 'superParentName', 'value' => 'Acme'])
                )
            );
        } catch (Forbidden) {
            $threwForbidden = true;
        }

        $this->assertTrue($threwForbidden);

        $threwBadRequest = false;

        try {
            $this->queryHelper->buildBaseQueryBuilder(
                SearchParams::create()->withWhere(
                    Item::fromRaw(['type' => 'and', 'value' => [123]])
                )
            );
        } catch (BadRequest) {
            $threwBadRequest = true;
        }

        $this->assertTrue($threwBadRequest);
    }

    public function testWhereAndOrderByCreatedByGenderForbiddenForUnauthorizedUsersAndPortalUsers(): void
    {
        $whereVariants = [
            [['type' => 'equals', 'attribute' => 'createdByGender', 'value' => 'Female']],
            [['type' => 'equals', 'attribute' => 'note.createdByGender', 'value' => 'Female']],
            [['type' => 'equals', 'attribute' => 'LOWER:(createdByGender)', 'value' => 'female']],
            [['type' => 'equals', 'attribute' => 'createdBy.gender', 'value' => 'Female']],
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

        // 1. Default internal user (User.read = own, User.gender = false) blocked across all where shapes.
        foreach ($whereVariants as $where) {
            $this->setUp();
            $this->user->method('isPortal')->willReturn(false);
            $this->user->method('isEffectiveAdmin')->willReturn(false);

            $acl = $this->createAclManagerMock(
                notePostAllowed: true,
                emailReadAllowed: true,
                emailBodyAllowed: true,
                emailBodyPlainAllowed: true,
                userReadLevel: Table::LEVEL_OWN,
                userGenderAllowed: false,
            );
            $this->userAclManagerProvider->method('get')->with($this->user)->willReturn($acl);
            $this->selectBuilderFactory->expects($this->never())->method('create');

            try {
                $this->queryHelper->buildBaseQueryBuilder(SearchParams::fromRaw(['where' => $where]));
                $this->fail('Expected Forbidden for createdByGender in where.');
            } catch (Forbidden $e) {
                $this->assertSame("Not allowed 'createdByGender' attribute in where.", $e->getMessage());
            }
        }

        // 2. Denied ACL configurations: User.read=team, User.gender=no, gender in forbiddenAttributes, portal user.
        $deniedConfigs = [
            ['isPortal' => false, 'userReadLevel' => Table::LEVEL_TEAM, 'userGenderAllowed' => true, 'userForbiddenAttrs' => []],
            ['isPortal' => false, 'userReadLevel' => Table::LEVEL_ALL, 'userGenderAllowed' => false, 'userForbiddenAttrs' => []],
            ['isPortal' => false, 'userReadLevel' => Table::LEVEL_ALL, 'userGenderAllowed' => true, 'userForbiddenAttrs' => ['gender']],
            ['isPortal' => true, 'userReadLevel' => Table::LEVEL_ALL, 'userGenderAllowed' => true, 'userForbiddenAttrs' => []],
        ];

        foreach ($deniedConfigs as $cfg) {
            $this->setUp();
            $this->user->method('isPortal')->willReturn($cfg['isPortal']);
            $this->user->method('isEffectiveAdmin')->willReturn(false);

            $acl = $this->createAclManagerMock(
                notePostAllowed: true,
                emailReadAllowed: true,
                emailBodyAllowed: true,
                emailBodyPlainAllowed: true,
                userReadLevel: $cfg['userReadLevel'],
                userGenderAllowed: $cfg['userGenderAllowed'],
                userForbiddenAttributes: $cfg['userForbiddenAttrs'],
            );
            $this->userAclManagerProvider->method('get')->with($this->user)->willReturn($acl);
            $this->selectBuilderFactory->expects($this->never())->method('create');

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
                $this->assertSame("Not allowed 'createdByGender' attribute in where.", $e->getMessage());
            }
        }

        // 3. orderBy = createdByGender / createdBy.gender also blocked for unauthorized users (even with empty where).
        foreach (['createdByGender', 'note.createdByGender', 'createdBy.gender'] as $orderBy) {
            $this->setUp();
            $this->user->method('isPortal')->willReturn(false);
            $this->user->method('isEffectiveAdmin')->willReturn(false);

            $acl = $this->createAclManagerMock(
                notePostAllowed: true,
                emailReadAllowed: true,
                emailBodyAllowed: true,
                emailBodyPlainAllowed: true,
                userReadLevel: Table::LEVEL_OWN,
                userGenderAllowed: false,
            );
            $this->userAclManagerProvider->method('get')->with($this->user)->willReturn($acl);
            $this->selectBuilderFactory->expects($this->never())->method('create');

            try {
                $this->queryHelper->buildBaseQueryBuilder(SearchParams::create()->withOrderBy($orderBy));
                $this->fail("Expected Forbidden for orderBy '$orderBy'.");
            } catch (Forbidden $e) {
                $this->assertSame("Not allowed 'createdByGender' attribute in orderBy.", $e->getMessage());
            }
        }
    }

    public function testWhereAndOrderByCreatedByGenderAllowedForAuthorizedUserAndAdmin(): void
    {
        // 1. Regular user with User.read=all and User.gender=yes succeeds with mandatory author filter.
        $this->user->method('isPortal')->willReturn(false);
        $this->user->method('isEffectiveAdmin')->willReturn(false);
        $this->user->method('isSuperAdmin')->willReturn(false);
        $this->user->method('hasId')->willReturn(true);
        $this->user->method('getId')->willReturn('u-reader');

        $acl = $this->createAclManagerMock(
            notePostAllowed: true,
            emailReadAllowed: true,
            emailBodyAllowed: true,
            emailBodyPlainAllowed: true,
            userReadLevel: Table::LEVEL_ALL,
            userGenderAllowed: true,
        );
        $this->userAclManagerProvider->method('get')->with($this->user)->willReturn($acl);

        $capturedParams = null;
        $this->mockSelectBuilder($capturedParams);

        $query = $this->queryHelper
            ->buildBaseQueryBuilder(
                SearchParams::fromRaw([
                    'where' => [
                        ['type' => 'equals', 'attribute' => 'createdByGender', 'value' => 'Female'],
                    ],
                    'orderBy' => 'createdByGender',
                ])
            )
            ->build();

        $this->assertInstanceOf(SearchParams::class, $capturedParams);
        $this->assertNull($capturedParams->getOrderBy());
        $whereRaw = $query->getWhere()?->getRaw();
        $this->assertIsArray($whereRaw);
        $this->assertArrayHasKey('OR', $whereRaw);
        $orClauses = $whereRaw['OR'];
        $this->assertSame(['createdById' => null], $orClauses[0]);
        $this->assertFalse($orClauses[1]['createdBy.deleted']);
        $this->assertTrue($orClauses[1]['createdBy.isActive']);
        $this->assertSame(
            [User::TYPE_SYSTEM, User::TYPE_SUPER_ADMIN, User::TYPE_API, User::TYPE_PORTAL],
            $orClauses[1][0]['OR'][1]['createdBy.type!=']
        );
        $this->assertSame(['createdById' => 'u-reader'], $orClauses[2]);

        // 1b. Pure orderBy=createdByGender (without where) MUST still apply mandatory User filter.
        $this->setUp();
        $this->user->method('isPortal')->willReturn(false);
        $this->user->method('isEffectiveAdmin')->willReturn(false);
        $this->user->method('isSuperAdmin')->willReturn(false);
        $this->user->method('hasId')->willReturn(true);
        $this->user->method('getId')->willReturn('u-reader');

        $orderOnlyAcl = $this->createAclManagerMock(
            notePostAllowed: true,
            emailReadAllowed: true,
            emailBodyAllowed: true,
            emailBodyPlainAllowed: true,
            userReadLevel: Table::LEVEL_ALL,
            userGenderAllowed: true,
        );
        $this->userAclManagerProvider->method('get')->with($this->user)->willReturn($orderOnlyAcl);
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $orderOnlyQuery = $this->queryHelper
            ->buildBaseQueryBuilder(SearchParams::fromRaw(['orderBy' => 'createdByGender']))
            ->build();

        $orderOnlyWhereRaw = $orderOnlyQuery->getWhere()?->getRaw();
        $this->assertIsArray($orderOnlyWhereRaw);
        $this->assertArrayHasKey('OR', $orderOnlyWhereRaw);
        $this->assertFalse($orderOnlyWhereRaw['OR'][1]['createdBy.deleted']);
        $this->assertTrue($orderOnlyWhereRaw['OR'][1]['createdBy.isActive']);
        $this->assertSame(
            [User::TYPE_SYSTEM, User::TYPE_SUPER_ADMIN, User::TYPE_API, User::TYPE_PORTAL],
            $orderOnlyWhereRaw['OR'][1][0]['OR'][1]['createdBy.type!=']
        );

        // 2. Effective admin succeeds without isActive restriction, while still excluding soft-deleted authors.
        $this->setUp();
        $this->user->method('isPortal')->willReturn(false);
        $this->user->method('isEffectiveAdmin')->willReturn(true);
        $this->user->method('isSuperAdmin')->willReturn(false);
        $this->user->method('hasId')->willReturn(true);
        $this->user->method('getId')->willReturn('u-admin');

        $adminAcl = $this->createAclManagerMock(
            notePostAllowed: true,
            emailReadAllowed: true,
            emailBodyAllowed: true,
            emailBodyPlainAllowed: true,
            isAdmin: true,
        );
        $this->userAclManagerProvider->method('get')->with($this->user)->willReturn($adminAcl);

        $adminCapturedParams = null;
        $this->mockSelectBuilder($adminCapturedParams);

        $adminQuery = $this->queryHelper
            ->buildBaseQueryBuilder(
                SearchParams::fromRaw([
                    'where' => [
                        ['type' => 'equals', 'attribute' => 'createdByGender', 'value' => 'Female'],
                    ],
                ])
            )
            ->build();

        $adminWhereRaw = $adminQuery->getWhere()?->getRaw();
        $this->assertIsArray($adminWhereRaw);
        $this->assertArrayHasKey('OR', $adminWhereRaw);
        $adminAuthorClause = $adminWhereRaw['OR'][1];
        $this->assertArrayHasKey('OR', $adminAuthorClause);
        $this->assertSame(['createdBy.id' => null], $adminAuthorClause['OR'][0]);
        $this->assertFalse($adminAuthorClause['OR'][1]['createdBy.deleted']);
        $this->assertArrayNotHasKey('createdBy.isActive', $adminAuthorClause['OR'][1]);
        $this->assertSame(
            [User::TYPE_SYSTEM, User::TYPE_SUPER_ADMIN],
            $adminAuthorClause['OR'][1][0]['OR'][1]['createdBy.type!=']
        );

        // 2b. Pure orderBy=createdBy.gender for admin also applies mandatory filter.
        $this->setUp();
        $this->user->method('isPortal')->willReturn(false);
        $this->user->method('isEffectiveAdmin')->willReturn(true);
        $this->user->method('isSuperAdmin')->willReturn(false);
        $this->user->method('hasId')->willReturn(true);
        $this->user->method('getId')->willReturn('u-admin');

        $adminOrderOnlyAcl = $this->createAclManagerMock(
            notePostAllowed: true,
            emailReadAllowed: true,
            emailBodyAllowed: true,
            emailBodyPlainAllowed: true,
            isAdmin: true,
        );
        $this->userAclManagerProvider->method('get')->with($this->user)->willReturn($adminOrderOnlyAcl);
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $adminOrderOnlyQuery = $this->queryHelper
            ->buildBaseQueryBuilder(SearchParams::fromRaw(['orderBy' => 'createdBy.gender']))
            ->build();

        $adminOrderOnlyWhereRaw = $adminOrderOnlyQuery->getWhere()?->getRaw();
        $this->assertIsArray($adminOrderOnlyWhereRaw);
        $this->assertArrayHasKey('OR', $adminOrderOnlyWhereRaw);
        $this->assertFalse($adminOrderOnlyWhereRaw['OR'][1]['OR'][1]['createdBy.deleted']);
    }

    public function testWhereAttachmentsForbiddenWhenNoteAttachmentsDenied(): void
    {
        $whereVariants = [
            [['type' => 'isLinked', 'attribute' => 'attachments']],
            [['type' => 'linkedWith', 'attribute' => 'attachments', 'value' => ['att-1']]],
            [['type' => 'linkedWithAll', 'attribute' => 'attachments', 'value' => ['att-1']]],
            [['type' => 'isNotLinked', 'attribute' => 'attachments']],
            [['type' => 'notLinkedWith', 'attribute' => 'attachments', 'value' => ['att-1']]],
            [['type' => 'contains', 'attribute' => 'attachments.name', 'value' => 'secret']],
            [['type' => 'contains', 'attribute' => 'note.attachments.name', 'value' => 'secret']],
            [['type' => 'contains', 'attribute' => 'LOWER:(note.attachments.name)', 'value' => 'secret']],
            [
                [
                    'type' => 'or',
                    'value' => [
                        ['type' => 'equals', 'attribute' => 'type', 'value' => Note::TYPE_POST],
                        ['type' => 'isLinked', 'attribute' => 'attachments'],
                    ],
                ],
            ],
        ];

        // 1. Note.attachments checkField === false.
        foreach ($whereVariants as $where) {
            $this->setUp();
            $this->user->method('isPortal')->willReturn(false);

            $acl = $this->createAclManagerMock(
                notePostAllowed: true,
                emailReadAllowed: true,
                emailBodyAllowed: true,
                emailBodyPlainAllowed: true,
                noteAttachmentsAllowed: false,
            );
            $this->userAclManagerProvider->method('get')->with($this->user)->willReturn($acl);
            $this->selectBuilderFactory->expects($this->never())->method('create');

            try {
                $this->queryHelper->buildBaseQueryBuilder(SearchParams::fromRaw(['where' => $where]));
                $this->fail('Expected Forbidden when Note.attachments is denied.');
            } catch (Forbidden $e) {
                $this->assertSame("Forbidden attribute 'attachments' in where.", $e->getMessage());
            }
        }

        // 2. Forbidden virtual attributes (attachmentsIds, attachmentsNames) and forbidden link (attachments).
        foreach ([
            ['noteForbiddenAttributes' => ['attachmentsIds'], 'noteForbiddenLinks' => []],
            ['noteForbiddenAttributes' => ['attachmentsNames'], 'noteForbiddenLinks' => []],
            ['noteForbiddenAttributes' => [], 'noteForbiddenLinks' => [Note::FIELD_ATTACHMENTS]],
        ] as $config) {
            $this->setUp();
            $this->user->method('isPortal')->willReturn(false);

            $acl = $this->createAclManagerMock(
                notePostAllowed: true,
                emailReadAllowed: true,
                emailBodyAllowed: true,
                emailBodyPlainAllowed: true,
                noteForbiddenAttributes: $config['noteForbiddenAttributes'],
                noteAttachmentsAllowed: true,
                noteForbiddenLinks: $config['noteForbiddenLinks'],
            );
            $this->userAclManagerProvider->method('get')->with($this->user)->willReturn($acl);
            $this->selectBuilderFactory->expects($this->never())->method('create');

            try {
                $this->queryHelper->buildBaseQueryBuilder(
                    SearchParams::fromRaw([
                        'where' => [
                            ['type' => 'isLinked', 'attribute' => 'attachments'],
                        ],
                    ])
                );
                $this->fail('Expected Forbidden when Note.attachments virtual attribute or link is denied.');
            } catch (Forbidden $e) {
                $this->assertSame("Forbidden attribute 'attachments' in where.", $e->getMessage());
            }
        }
    }

    public function testWhereAttachmentsExcludesEmailNotesWhenEmailAttachmentsDeniedAndAllowsWhenPermitted(): void
    {
        $deniedCases = [
            ['emailRead' => true, 'emailAttachments' => false, 'emailForbiddenAttrs' => []],
            ['emailRead' => false, 'emailAttachments' => true, 'emailForbiddenAttrs' => []],
            ['emailRead' => true, 'emailAttachments' => true, 'emailForbiddenAttrs' => ['attachmentsIds']],
        ];

        foreach ($deniedCases as $case) {
            $this->setUp();
            $this->user->method('isPortal')->willReturn(false);

            $acl = $this->createAclManagerMock(
                notePostAllowed: true,
                emailReadAllowed: $case['emailRead'],
                emailBodyAllowed: true,
                emailBodyPlainAllowed: true,
                emailForbiddenAttributes: $case['emailForbiddenAttrs'],
                noteAttachmentsAllowed: true,
                emailAttachmentsAllowed: $case['emailAttachments'],
            );
            $this->userAclManagerProvider->method('get')->with($this->user)->willReturn($acl);

            $capturedParams = null;
            $this->mockSelectBuilder($capturedParams);

            $query = $this->queryHelper
                ->buildBaseQueryBuilder(
                    SearchParams::fromRaw([
                        'where' => [
                            ['type' => 'isLinked', 'attribute' => 'attachments'],
                        ],
                    ])
                )
                ->build();

            $whereRaw = $query->getWhere()?->getRaw();
            $this->assertIsArray($whereRaw);
            $this->assertSame(
                [Note::TYPE_EMAIL_RECEIVED, Note::TYPE_EMAIL_SENT],
                $whereRaw[Note::FIELD_TYPE . '!='] ?? null,
            );
            $this->assertSame(
                [
                    'relatedType' => null,
                    'relatedType!=' => Email::ENTITY_TYPE,
                ],
                $whereRaw['OR'] ?? null,
            );
        }

        // Positive control: both Note.attachments and Email.attachments allowed -> no email exclusion injected.
        $this->setUp();
        $this->user->method('isPortal')->willReturn(false);

        $aclAllowed = $this->createAclManagerMock(
            notePostAllowed: true,
            emailReadAllowed: true,
            emailBodyAllowed: true,
            emailBodyPlainAllowed: true,
            noteAttachmentsAllowed: true,
            emailAttachmentsAllowed: true,
        );
        $this->userAclManagerProvider->method('get')->with($this->user)->willReturn($aclAllowed);

        $capturedAllowed = null;
        $this->mockSelectBuilder($capturedAllowed);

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

    public function testPrecomputedPortalAndAccessListsAvoidRepeatedLookups(): void
    {
        $baseBuilder = OrmSelectBuilder::create()->from(Note::ENTITY_TYPE);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('getId')->willReturn('u-portal');

        // Precomputed activePortalIdList must bypass DB query completely (both non-empty and empty).
        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $select = $this->queryHelper->buildPostedToPortalQuery($portalUser, $baseBuilder, ['p-1']);
        $this->assertNotNull($select);
        $this->assertNull($this->queryHelper->buildPostedToPortalQuery($portalUser, $baseBuilder, []));

        // Precomputed onlyTeam / onlyOwn lists must bypass Helper scans completely.
        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('u-reg');
        $regularUser->method('getTeamIdList')->willReturn(['t-1']);

        $this->helper->expects($this->never())->method('getOnlyTeamEntityTypeList');
        $this->helper->expects($this->never())->method('getOnlyOwnEntityTypeList');

        $queryList = [];
        $this->queryHelper->buildAccessQueries(
            user: $regularUser,
            baseBuilder: $baseBuilder,
            queryList: $queryList,
            super: false,
            onlyTeamEntityTypeList: ['Account'],
            onlyOwnEntityTypeList: ['Opportunity'],
        );

        $this->assertCount(3, $queryList);
    }

    /**
     * @param string[] $noteForbiddenAttributes
     * @param string[] $emailForbiddenAttributes
     * @param string[] $userForbiddenAttributes
     * @param string[] $noteForbiddenLinks
     * @param string[] $emailForbiddenLinks
     * @return AclManager&MockObject
     */
    private function createAclManagerMock(
        bool $notePostAllowed,
        bool $emailReadAllowed,
        bool $emailBodyAllowed,
        bool $emailBodyPlainAllowed,
        array $noteForbiddenAttributes = [],
        array $emailForbiddenAttributes = [],
        bool $noteAttachmentsAllowed = true,
        bool $emailAttachmentsAllowed = true,
        bool $userReadAllowed = true,
        string $userReadLevel = Table::LEVEL_OWN,
        bool $userGenderAllowed = false,
        bool $noteCreatedByGenderAllowed = true,
        array $userForbiddenAttributes = [],
        bool $isAdmin = false,
        ?string $portalPermissionLevel = null,
        array $noteForbiddenLinks = [],
        array $emailForbiddenLinks = [],
    ): AclManager {
        $acl = $this->createMock(AclManager::class);
        $effectivePortalPerm = $portalPermissionLevel ?? ($isAdmin ? Table::LEVEL_YES : Table::LEVEL_NO);

        $acl->method('checkAdmin')->willReturn($isAdmin);
        $acl->method('getPermissionLevel')->willReturnCallback(
            static function (User $user, string $permission) use ($effectivePortalPerm): string {
                if ($permission === Permission::PORTAL) {
                    return $effectivePortalPerm;
                }

                return Table::LEVEL_NO;
            }
        );

        $acl->method('checkField')->willReturnCallback(
            static function (User $user, string $scope, string $field) use (
                $notePostAllowed,
                $emailBodyAllowed,
                $emailBodyPlainAllowed,
                $noteAttachmentsAllowed,
                $emailAttachmentsAllowed,
                $userGenderAllowed,
                $noteCreatedByGenderAllowed,
            ): bool {
                if ($scope === Note::ENTITY_TYPE && $field === Note::FIELD_POST) {
                    return $notePostAllowed;
                }

                if ($scope === Note::ENTITY_TYPE && $field === Note::FIELD_ATTACHMENTS) {
                    return $noteAttachmentsAllowed;
                }

                if ($scope === Note::ENTITY_TYPE && $field === 'createdByGender') {
                    return $noteCreatedByGenderAllowed;
                }

                if ($scope === Email::ENTITY_TYPE && $field === 'body') {
                    return $emailBodyAllowed;
                }

                if ($scope === Email::ENTITY_TYPE && $field === 'bodyPlain') {
                    return $emailBodyPlainAllowed;
                }

                if ($scope === Email::ENTITY_TYPE && $field === 'attachments') {
                    return $emailAttachmentsAllowed;
                }

                if ($scope === User::ENTITY_TYPE && $field === 'gender') {
                    return $userGenderAllowed;
                }

                return true;
            }
        );

        $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static function (User $user, string $scope) use (
                $noteForbiddenAttributes,
                $emailForbiddenAttributes,
                $userForbiddenAttributes,
            ): array {
                if ($scope === Note::ENTITY_TYPE) {
                    return $noteForbiddenAttributes;
                }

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
            static function (User $user, string $scope) use (
                $noteForbiddenLinks,
                $emailForbiddenLinks,
            ): array {
                if ($scope === Note::ENTITY_TYPE) {
                    return $noteForbiddenLinks;
                }

                if ($scope === Email::ENTITY_TYPE) {
                    return $emailForbiddenLinks;
                }

                return [];
            }
        );

        $acl->method('tryCheck')->willReturnCallback(
            static function (User $user, mixed $subject, ?string $action = null) use (
                $emailReadAllowed,
                $userReadAllowed,
            ): bool {
                if ($subject === Email::ENTITY_TYPE && $action === Table::ACTION_READ) {
                    return $emailReadAllowed;
                }

                if ($subject === User::ENTITY_TYPE && $action === Table::ACTION_READ) {
                    return $userReadAllowed;
                }

                return true;
            }
        );

        $acl->method('getLevel')->willReturnCallback(
            static function (User $user, string $scope, string $action) use ($userReadLevel): string {
                if ($scope === User::ENTITY_TYPE && $action === Table::ACTION_READ) {
                    return $userReadLevel;
                }

                return Table::LEVEL_ALL;
            }
        );

        return $acl;
    }

    private function mockSelectBuilder(?SearchParams &$capturedParams): void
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
