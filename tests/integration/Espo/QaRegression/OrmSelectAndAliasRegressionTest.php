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

namespace tests\integration\Espo\QaRegression;

use Espo\Core\Acl\Table;
use Espo\Core\Currency\Rates;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\Currency as CurrencyValueObject;
use InvalidArgumentException;
use RuntimeException;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Select\Applier\Factory as SelectApplierFactory;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Select\Where\Item\Type as WhereType;
use Espo\Core\Select\Where\Params as WhereParams;
use Espo\Core\Utils\Currency\DatabasePopulator;
use Espo\Entities\Currency;
use Espo\Entities\EmailFilter;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Document;
use Espo\Modules\Crm\Entities\DocumentFolder;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\ORM\Entity;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\Tools\Currency\RateService;
use Espo\Tools\Currency\SyncManager;
use tests\integration\Core\BaseTestCase;

class OrmSelectAndAliasRegressionTest extends BaseTestCase
{
    /**
     * Regression suite for multi-word entities (`DocumentFolder`, `EmailFilter`) going through
     * real `BaseMapper::addFromAliasToSelectQuery()` (where table `document_folder` is aliased as
     * `documentFolder` and `email_filter` as `emailFilter`), ensuring correlated `NOT EXISTS` /
     * `notLinkedWith` / `isNotLinked` / `arrayNoneOf` / `arrayIsEmpty` / `NOT` subqueries and
     * `distinct()->count()` execute cleanly without `SQLSTATE[42S22]: Unknown column` (catching
     * multi-word alias regressions such as `673d12e687`), alongside explicit `fromAlias` queries.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testMultiWordEntityCorrelatedSubqueriesAndFromAliasConsistency(): void
    {
        $em = $this->getEntityManager();
        /** @var SelectBuilderFactory $selectBuilderFactory */
        $selectBuilderFactory = $this->getInjectableFactory()->create(SelectBuilderFactory::class);

        $teamA = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'ORM MultiWord Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'ORM MultiWord Team B']);

        $folderWithAll = $em->createEntity(DocumentFolder::ENTITY_TYPE, [
            'name' => 'QA Folder With Team Doc Child',
            'teamsIds' => [$teamA->getId()],
        ]);
        $folderWithTeamBOnly = $em->createEntity(DocumentFolder::ENTITY_TYPE, [
            'name' => 'QA Folder Team B Only',
            'teamsIds' => [$teamB->getId()],
        ]);
        $folderEmpty = $em->createEntity(DocumentFolder::ENTITY_TYPE, [
            'name' => 'QA Folder Unlinked Empty',
        ]);
        $childFolder = $em->createEntity(DocumentFolder::ENTITY_TYPE, [
            'name' => 'QA Child Folder',
            'parentId' => $folderWithAll->getId(),
        ]);
        $em->createEntity(Document::ENTITY_TYPE, [
            'name' => 'QA Linked Document',
            'publishDate' => '2026-01-15',
            'folderId' => $folderWithAll->getId(),
        ]);

        $folderPool = [
            $folderWithAll->getId(),
            $folderWithTeamBOnly->getId(),
            $folderEmpty->getId(),
            $childFolder->getId(),
        ];

        $queryFolders = static function (array $filter) use ($em, $selectBuilderFactory, $folderPool): array {
            $query = $selectBuilderFactory->create()
                ->from(DocumentFolder::ENTITY_TYPE)
                ->withSearchParams(
                    SearchParams::create()->withWhere(
                        WhereItem::fromRaw([
                            'type' => WhereType::AND,
                            'value' => [
                                ['type' => WhereType::IN, 'attribute' => 'id', 'value' => $folderPool],
                                $filter,
                            ],
                        ])
                    )
                )
                ->build();

            $repo = $em->getRDBRepositoryByClass(DocumentFolder::class);
            $collection = $repo->clone($query)->find();
            $distinctCount = $repo->clone($query)->distinct()->count();

            $ids = [];
            foreach ($collection as $entity) {
                $ids[] = $entity->getId();
            }

            return ['ids' => $ids, 'count' => $distinctCount];
        };

        // 1. MANY_MANY `teams`: isNotLinkedWith, isLinkedWithNone, NOT(isLinkedWith)
        $notTeamA = $queryFolders([
            'type' => WhereType::IS_NOT_LINKED_WITH,
            'attribute' => 'teams',
            'value' => [$teamA->getId()],
        ]);
        $this->assertEqualsCanonicalizing(
            [$folderWithTeamBOnly->getId(), $folderEmpty->getId(), $childFolder->getId()],
            $notTeamA['ids'],
            'DocumentFolder MANY_MANY isNotLinkedWith(teams=TeamA) must exclude folderWithAll without SQL 42S22.'
        );
        $this->assertSame(3, $notTeamA['count']);

        $noTeams = $queryFolders([
            'type' => WhereType::IS_LINKED_WITH_NONE,
            'attribute' => 'teams',
        ]);
        $this->assertEqualsCanonicalizing(
            [$folderEmpty->getId(), $childFolder->getId()],
            $noTeams['ids'],
            'DocumentFolder MANY_MANY isLinkedWithNone(teams) must return only folders with zero teams.'
        );
        $this->assertSame(2, $noTeams['count']);

        $notLinkedTeamA = $queryFolders([
            'type' => WhereType::NOT,
            'value' => [
                ['type' => WhereType::IS_LINKED_WITH, 'attribute' => 'teams', 'value' => [$teamA->getId()]],
            ],
        ]);
        $this->assertEqualsCanonicalizing(
            [$folderWithTeamBOnly->getId(), $folderEmpty->getId(), $childFolder->getId()],
            $notLinkedTeamA['ids'],
            'DocumentFolder NOT(isLinkedWith teams=TeamA) must match non-TeamA folders cleanly.'
        );
        $this->assertSame(3, $notLinkedTeamA['count']);

        // 2. HAS_MANY `documents` & `children`: isNotLinkedWith, isLinkedWithNone
        $noDocs = $queryFolders([
            'type' => WhereType::IS_LINKED_WITH_NONE,
            'attribute' => 'documents',
        ]);
        $this->assertEqualsCanonicalizing(
            [$folderWithTeamBOnly->getId(), $folderEmpty->getId(), $childFolder->getId()],
            $noDocs['ids'],
            'DocumentFolder HAS_MANY isLinkedWithNone(documents) must exclude folderWithAll.'
        );
        $this->assertSame(3, $noDocs['count']);

        $notChild = $queryFolders([
            'type' => WhereType::IS_NOT_LINKED_WITH,
            'attribute' => 'children',
            'value' => [$childFolder->getId()],
        ]);
        $this->assertEqualsCanonicalizing(
            [$folderWithTeamBOnly->getId(), $folderEmpty->getId(), $childFolder->getId()],
            $notChild['ids'],
            'DocumentFolder self-referential HAS_MANY isNotLinkedWith(children) must exclude parent folder.'
        );
        $this->assertSame(3, $notChild['count']);

        $noChildren = $queryFolders([
            'type' => WhereType::IS_LINKED_WITH_NONE,
            'attribute' => 'children',
        ]);
        $this->assertEqualsCanonicalizing(
            [$folderWithTeamBOnly->getId(), $folderEmpty->getId(), $childFolder->getId()],
            $noChildren['ids'],
        );
        $this->assertSame(3, $noChildren['count']);

        // 3. Multi-word entity `EmailFilter` (`bodyContains` array): arrayNoneOf, arrayIsEmpty, NOT(arrayAnyOf)
        $filterUrgent = $em->createEntity(EmailFilter::ENTITY_TYPE, [
            'name' => 'QA Filter Urgent',
            'bodyContains' => ['urgent', 'invoice'],
        ]);
        $filterBilling = $em->createEntity(EmailFilter::ENTITY_TYPE, [
            'name' => 'QA Filter Billing',
            'bodyContains' => ['billing'],
        ]);
        $filterEmpty = $em->createEntity(EmailFilter::ENTITY_TYPE, [
            'name' => 'QA Filter Empty',
            'bodyContains' => [],
        ]);
        $filterPool = [$filterUrgent->getId(), $filterBilling->getId(), $filterEmpty->getId()];

        $queryEmailFilters = static function (array $filter) use ($em, $selectBuilderFactory, $filterPool): array {
            $query = $selectBuilderFactory->create()
                ->from(EmailFilter::ENTITY_TYPE)
                ->withSearchParams(
                    SearchParams::create()->withWhere(
                        WhereItem::fromRaw([
                            'type' => WhereType::AND,
                            'value' => [
                                ['type' => WhereType::IN, 'attribute' => 'id', 'value' => $filterPool],
                                $filter,
                            ],
                        ])
                    )
                )
                ->build();

            $repo = $em->getRDBRepositoryByClass(EmailFilter::class);
            $collection = $repo->clone($query)->find();
            $distinctCount = $repo->clone($query)->distinct()->count();

            $ids = [];
            foreach ($collection as $entity) {
                $ids[] = $entity->getId();
            }

            return ['ids' => $ids, 'count' => $distinctCount];
        };

        $noneUrgent = $queryEmailFilters([
            'type' => WhereType::ARRAY_NONE_OF,
            'attribute' => 'bodyContains',
            'value' => ['urgent'],
        ]);
        $this->assertEqualsCanonicalizing(
            [$filterBilling->getId(), $filterEmpty->getId()],
            $noneUrgent['ids'],
            'EmailFilter direct arrayNoneOf(bodyContains=urgent) must return billing + empty filters.'
        );
        $this->assertSame(2, $noneUrgent['count']);

        $emptyArr = $queryEmailFilters([
            'type' => WhereType::ARRAY_IS_EMPTY,
            'attribute' => 'bodyContains',
        ]);
        $this->assertSame([$filterEmpty->getId()], $emptyArr['ids']);
        $this->assertSame(1, $emptyArr['count']);

        $notAnyUrgent = $queryEmailFilters([
            'type' => WhereType::NOT,
            'value' => [
                ['type' => WhereType::ARRAY_ANY_OF, 'attribute' => 'bodyContains', 'value' => ['urgent']],
            ],
        ]);
        $this->assertEqualsCanonicalizing(
            [$filterBilling->getId(), $filterEmpty->getId()],
            $notAnyUrgent['ids'],
        );
        $this->assertSame(2, $notAnyUrgent['count']);

        // 4. Explicit `fromAlias` queries via ORM SelectBuilder + Where\Applier:
        //    - Canonical alias 'account' with isNotLinkedWith(teams)
        //    - Custom alias 'acc' with isLinkedWithNone(teams), isLinkedWith(teams), NOT, and BELONGS_TO isNotLinkedWith(assignedUser)
        $assignee = $this->createUser(['userName' => 'orm-alias-assignee', 'lastName' => 'Assignee']);
        $otherAssignee = $this->createUser(['userName' => 'orm-alias-assignee2', 'lastName' => 'Assignee2']);
        $accLinked = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'QA Alias Linked Account',
            'teamsIds' => [$teamA->getId()],
            'assignedUserId' => $assignee->getId(),
        ]);
        $accOtherAssignee = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'QA Alias Other Assignee Account',
            'teamsIds' => [$teamA->getId()],
            'assignedUserId' => $otherAssignee->getId(),
        ]);
        $accUnlinked = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'QA Alias Unlinked Account',
        ]);
        $accPool = [$accLinked->getId(), $accOtherAssignee->getId(), $accUnlinked->getId()];

        /** @var User $systemUser */
        $systemUser = $this->getContainer()->getByClass(User::class);
        /** @var SelectApplierFactory $applierFactory */
        $applierFactory = $this->getInjectableFactory()->create(SelectApplierFactory::class);
        $whereApplier = $applierFactory->createWhere(Account::ENTITY_TYPE, $systemUser);
        $whereParams = WhereParams::fromAssoc(['applyPermissionCheck' => false, 'forbidComplexExpressions' => false]);

        $runAliasQuery = static function (string $alias, array $filter) use ($em, $whereApplier, $whereParams, $accPool): array {
            $qb = OrmSelectBuilder::create()
                ->from(Account::ENTITY_TYPE, $alias)
                ->select(["{$alias}.id"]);
            $whereApplier->apply(
                $qb,
                WhereItem::fromRaw([
                    'type' => WhereType::AND,
                    'value' => [
                        ['type' => WhereType::IN, 'attribute' => 'id', 'value' => $accPool],
                        $filter,
                    ],
                ]),
                $whereParams,
            );
            $rows = $em->getQueryExecutor()->execute($qb->build())->fetchAll(\PDO::FETCH_COLUMN);

            return array_values(array_map('strval', $rows));
        };

        $this->assertSame(
            [$accUnlinked->getId()],
            $runAliasQuery('account', ['type' => WhereType::IS_NOT_LINKED_WITH, 'attribute' => 'teams', 'value' => [$teamA->getId()]])
        );
        $this->assertSame(
            [$accUnlinked->getId()],
            $runAliasQuery('acc', ['type' => WhereType::IS_LINKED_WITH_NONE, 'attribute' => 'teams'])
        );
        $this->assertEqualsCanonicalizing(
            [$accLinked->getId(), $accOtherAssignee->getId()],
            $runAliasQuery('acc', ['type' => WhereType::IS_LINKED_WITH, 'attribute' => 'teams', 'value' => [$teamA->getId()]])
        );
        $this->assertSame(
            [$accUnlinked->getId()],
            $runAliasQuery('acc', [
                'type' => WhereType::NOT,
                'value' => [['type' => WhereType::IS_LINKED_WITH, 'attribute' => 'teams', 'value' => [$teamA->getId()]]],
            ])
        );
        $this->assertSame(
            [$accOtherAssignee->getId()],
            $runAliasQuery('acc', ['type' => WhereType::IS_NOT_LINKED_WITH, 'attribute' => 'assignedUser', 'value' => [$assignee->getId()]])
        );

        // 5. Multi-word entity (`DocumentFolder`) explicit custom `fromAlias` ('df') + `withAccessControlFilter()` (read=team)
        $folderWhereApplier = $applierFactory->createWhere(DocumentFolder::ENTITY_TYPE, $systemUser);
        $runFolderAliasQuery = static function (string $alias, array $filter) use ($em, $folderWhereApplier, $whereParams, $folderPool): array {
            $qb = OrmSelectBuilder::create()
                ->from(DocumentFolder::ENTITY_TYPE, $alias)
                ->select(["{$alias}.id"]);
            $folderWhereApplier->apply(
                $qb,
                WhereItem::fromRaw([
                    'type' => WhereType::AND,
                    'value' => [
                        ['type' => WhereType::IN, 'attribute' => 'id', 'value' => $folderPool],
                        $filter,
                    ],
                ]),
                $whereParams,
            );
            $rows = $em->getQueryExecutor()->execute($qb->build())->fetchAll(\PDO::FETCH_COLUMN);

            return array_values(array_map('strval', $rows));
        };

        $this->assertEqualsCanonicalizing(
            [$folderWithTeamBOnly->getId(), $folderEmpty->getId(), $childFolder->getId()],
            $runFolderAliasQuery('documentFolder', ['type' => WhereType::IS_NOT_LINKED_WITH, 'attribute' => 'teams', 'value' => [$teamA->getId()]]),
            'Multi-word DocumentFolder with canonical fromAlias "documentFolder" must execute isNotLinkedWith cleanly.'
        );
        $this->assertEqualsCanonicalizing(
            [$folderEmpty->getId(), $childFolder->getId()],
            $runFolderAliasQuery('df', ['type' => WhereType::IS_LINKED_WITH_NONE, 'attribute' => 'teams']),
            'Multi-word DocumentFolder with custom fromAlias "df" must execute isLinkedWithNone cleanly.'
        );
        $this->assertSame(
            [$folderWithAll->getId()],
            $runFolderAliasQuery('df', ['type' => WhereType::IS_LINKED_WITH, 'attribute' => 'teams', 'value' => [$teamA->getId()]])
        );
        $this->assertEqualsCanonicalizing(
            [$folderWithTeamBOnly->getId(), $folderEmpty->getId(), $childFolder->getId()],
            $runFolderAliasQuery('df', [
                'type' => WhereType::NOT,
                'value' => [['type' => WhereType::IS_LINKED_WITH, 'attribute' => 'teams', 'value' => [$teamA->getId()]]],
            ])
        );

        $teamAReaderStub = $this->createUser([
            'userName' => 'orm-mw-team-a-reader',
            'lastName' => 'MwTeamAReader',
            'teamsIds' => [$teamA->getId()],
        ], [
            'data' => [
                DocumentFolder::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_TEAM],
            ],
        ]);
        /** @var ?User $teamAReader */
        $teamAReader = $em->getEntityById(User::ENTITY_TYPE, $teamAReaderStub->getId());
        $this->assertInstanceOf(User::class, $teamAReader);
        $aclFolderQuery = $selectBuilderFactory->create()
            ->from(DocumentFolder::ENTITY_TYPE)
            ->forUser($teamAReader)
            ->withAccessControlFilter()
            ->withSearchParams(
                SearchParams::create()->withWhere(
                    WhereItem::fromRaw(['type' => WhereType::IN, 'attribute' => 'id', 'value' => $folderPool])
                )
            )
            ->build();
        $aclFolderIds = array_map(
            static fn (Entity $e): string => $e->getId(),
            iterator_to_array($em->getRDBRepositoryByClass(DocumentFolder::class)->clone($aclFolderQuery)->find())
        );
        $this->assertSame(
            [$folderWithAll->getId()],
            $aclFolderIds,
            'Multi-word DocumentFolder withAccessControlFilter() (read=team) must return only Team A folders.'
        );
    }

    /**
     * Verifies `Where\Checker` colon-in-literal handling (catching regressions like `0356984c31`),
     * forbidden-field & `withComplexExpressionsForbidden()` negative controls, `ORDER BY LIST:` /
     * `Order::createByPositionInList` deterministic ordering, and `NO_BACKSLASH_ESCAPES` SQL mode
     * compatibility with strict `@@SESSION.sql_mode` restoration in `finally`.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testWhereCheckerColonInLiteralOrderByListAndNoBackslashEscapes(): void
    {
        $em = $this->getEntityManager();
        /** @var SelectBuilderFactory $selectBuilderFactory */
        $selectBuilderFactory = $this->getInjectableFactory()->create(SelectBuilderFactory::class);

        $readerStub = $this->createUser([
            'userName' => 'orm-where-colon-reader',
            'lastName' => 'WhereColonReader',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
            Role::FIELD_FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    'description' => [
                        Table::ACTION_READ => Table::LEVEL_NO,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ],
        ]);
        // Re-fetch created User so isFetched() === true before passing to SelectBuilder::forUser().
        /** @var ?User $reader */
        $reader = $em->getEntityById(User::ENTITY_TYPE, $readerStub->getId());
        $this->assertInstanceOf(User::class, $reader);

        $accAcme = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Acme', 'description' => 'secret-desc']);
        $accOther = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'OtherCorp', 'description' => 'other-desc']);
        $colonPool = [$accAcme->getId(), $accOther->getId()];

        // 1. Colon-in-literal complex expressions via SelectBuilder::withWherePermissionCheck()
        foreach ([
            ['type' => WhereType::EQUALS, 'attribute' => "CONCAT:(name, ':')", 'value' => 'Acme:'],
            ['type' => WhereType::EQUALS, 'attribute' => "CONCAT:(name, 'tag:')", 'value' => 'Acmetag:'],
            ['type' => WhereType::EXPRESSION, 'attribute' => "EQUAL:(CONCAT:(name, ':'), 'Acme:')"],
        ] as $idx => $exprFilter) {
            $query = $selectBuilderFactory->create()
                ->from(Account::ENTITY_TYPE)
                ->forUser($reader)
                ->withWherePermissionCheck()
                ->withSearchParams(
                    SearchParams::create()->withWhere(
                        WhereItem::fromRaw([
                            'type' => WhereType::AND,
                            'value' => [
                                ['type' => WhereType::IN, 'attribute' => 'id', 'value' => $colonPool],
                                $exprFilter,
                            ],
                        ])
                    )
                )
                ->build();

            $found = $em->getRDBRepositoryByClass(Account::class)->clone($query)->find();
            $foundIds = array_map(static fn (Entity $e): string => $e->getId(), iterator_to_array($found));
            $this->assertSame(
                [$accAcme->getId()],
                $foundIds,
                "Colon-in-literal Where\\Checker filter #{$idx} must match Acme only."
            );
        }

        // Negative control 1: forbidden field `Account.description` (`read=no`) inside expression -> Forbidden
        $this->assertForbiddenThrown(
            static function () use ($selectBuilderFactory, $reader): void {
                $selectBuilderFactory->create()
                    ->from(Account::ENTITY_TYPE)
                    ->forUser($reader)
                    ->withWherePermissionCheck()
                    ->withSearchParams(
                        SearchParams::create()->withWhere(
                            WhereItem::fromRaw([
                                'type' => WhereType::EQUALS,
                                'attribute' => "CONCAT:(description, ':')",
                                'value' => 'secret-desc:',
                            ])
                        )
                    )
                    ->build();
            }
        );

        // Negative control 2: `withComplexExpressionsForbidden()` rejects `CONCAT:(name, ':')` -> Forbidden
        $this->assertForbiddenThrown(
            static function () use ($selectBuilderFactory, $reader): void {
                $selectBuilderFactory->create()
                    ->from(Account::ENTITY_TYPE)
                    ->forUser($reader)
                    ->withWherePermissionCheck()
                    ->withComplexExpressionsForbidden()
                    ->withSearchParams(
                        SearchParams::create()->withWhere(
                            WhereItem::fromRaw([
                                'type' => WhereType::EQUALS,
                                'attribute' => "CONCAT:(name, ':')",
                                'value' => 'Acme:',
                            ])
                        )
                    )
                    ->build();
            }
        );

        // 2. ORDER BY LIST: (including `_COMMA_` -> `,` escape decoding) and Order::createByPositionInList deterministic ordering
        $accAlpha = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Alpha,One']);
        $accBravo = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Bravo']);
        $accCharlie = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'Charlie']);
        $accQuote = $em->createEntity(Account::ENTITY_TYPE, ['name' => "O'Reilly"]);
        $accSlash = $em->createEntity(Account::ENTITY_TYPE, ['name' => 'back\\slash']);
        $orderIds = [$accAlpha->getId(), $accBravo->getId(), $accCharlie->getId()];

        $orderedByStr = $em->getRDBRepositoryByClass(Account::class)
            ->where(['id' => $orderIds])
            ->order('LIST:name:Charlie,Alpha_COMMA_One,Bravo')
            ->find();
        $this->assertSame(
            ['Charlie', 'Alpha,One', 'Bravo'],
            array_map(static fn (Entity $e): string => (string) $e->get('name'), iterator_to_array($orderedByStr)),
            'ORDER BY LIST: must preserve exact requested order including _COMMA_ escape decoding.'
        );

        $orderedByPart = $em->getRDBRepositoryByClass(Account::class)
            ->where(['id' => $orderIds])
            ->order(Order::createByPositionInList(Expression::column('name'), ['Bravo', 'Charlie', 'Alpha,One']))
            ->find();
        $this->assertSame(
            ['Bravo', 'Charlie', 'Alpha,One'],
            array_map(static fn (Entity $e): string => (string) $e->get('name'), iterator_to_array($orderedByPart)),
            'Order::createByPositionInList() must preserve exact requested order.'
        );

        // 3. NO_BACKSLASH_ESCAPES session mode (restored unconditionally in finally)
        $origModeRaw = $em->getSqlExecutor()->execute('SELECT @@SESSION.sql_mode')->fetchColumn();
        $this->assertIsString($origModeRaw);

        try {
            $em->getSqlExecutor()->execute(
                "SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',NO_BACKSLASH_ESCAPES')"
            );

            $orderedNoBs = $em->getRDBRepositoryByClass(Account::class)
                ->where(['id' => $orderIds])
                ->order('LIST:name:Charlie,Alpha_COMMA_One,Bravo')
                ->find();
            $this->assertSame(
                ['Charlie', 'Alpha,One', 'Bravo'],
                array_map(static fn (Entity $e): string => (string) $e->get('name'), iterator_to_array($orderedNoBs)),
            );

            $orderedQuoteNoBs = $em->getRDBRepositoryByClass(Account::class)
                ->where(['id' => [$accQuote->getId(), $accAlpha->getId(), $accBravo->getId()]])
                ->order(Order::createByPositionInList(Expression::column('name'), ["O'Reilly", 'Alpha,One', 'Bravo']))
                ->find();
            $this->assertSame(
                ["O'Reilly", 'Alpha,One', 'Bravo'],
                array_map(static fn (Entity $e): string => (string) $e->get('name'), iterator_to_array($orderedQuoteNoBs)),
                'Order::createByPositionInList() must preserve exact order with single-quoted literals under NO_BACKSLASH_ESCAPES.'
            );

            $quoteMatch = $em->getRDBRepositoryByClass(Account::class)
                ->where([
                    'id' => [$accQuote->getId(), $accSlash->getId()],
                ])
                ->where(Expression::equal(Expression::column('name'), "O'Reilly"))
                ->findOne();
            $this->assertNotNull($quoteMatch);
            $this->assertSame($accQuote->getId(), $quoteMatch->getId());

            $slashMatch = $em->getRDBRepositoryByClass(Account::class)
                ->where([
                    'id' => [$accQuote->getId(), $accSlash->getId()],
                    'name' => 'back\\slash',
                ])
                ->findOne();
            $this->assertNotNull($slashMatch);
            $this->assertSame($accSlash->getId(), $slashMatch->getId());
        } finally {
            $quotedOrigMode = $em->getPDO()->quote($origModeRaw);
            $em->getSqlExecutor()->execute("SET SESSION sql_mode = {$quotedOrigMode}");
        }
    }

    /**
     * Verifies MariaDB `WEEK:`, `WEEK_1:` (Monday-start ISO YEARWEEK mode 3) and `WEEK_0:`
     * (Sunday-start YEARWEEK mode 6) ground truth across the 2025/2026 year boundary.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testMariaDbIsoWeekYearBoundaryGroundTruth(): void
    {
        $em = $this->getEntityManager();

        $expectations = [
            '2025-12-28' => ['w' => '2025/52', 'w1' => '2025/52', 'w0' => '2025/53'],
            '2025-12-29' => ['w' => '2026/1',  'w1' => '2026/1',  'w0' => '2025/53'],
            '2025-12-31' => ['w' => '2026/1',  'w1' => '2026/1',  'w0' => '2025/53'],
            '2026-01-01' => ['w' => '2026/1',  'w1' => '2026/1',  'w0' => '2025/53'],
            '2026-01-04' => ['w' => '2026/1',  'w1' => '2026/1',  'w0' => '2026/1'],
        ];

        foreach ($expectations as $dateStr => $expected) {
            $query = OrmSelectBuilder::create()
                ->select(Expression::create("WEEK:('{$dateStr}')"), 'w')
                ->select(Expression::create("WEEK_1:('{$dateStr}')"), 'w1')
                ->select(Expression::create("WEEK_0:('{$dateStr}')"), 'w0')
                ->build();

            $row = $em->getQueryExecutor()->execute($query)->fetch(\PDO::FETCH_ASSOC);
            $this->assertIsArray($row, "MariaDB WEEK query for {$dateStr} must return a row.");
            $this->assertSame($expected['w'], $row['w'], "WEEK:('{$dateStr}') mismatch.");
            $this->assertSame($expected['w1'], $row['w1'], "WEEK_1:('{$dateStr}') mismatch.");
            $this->assertSame($expected['w0'], $row['w0'], "WEEK_0:('{$dateStr}') mismatch.");
        }
    }

    /**
     * Verifies real MariaDB `CURRENCY_RATE:` SQL evaluation, `DatabasePopulator::process()`
     * `currency` table rates, `Core\Field\Currency` immutable arithmetic, and `Opportunity`
     * currency persistence on 10.1.4-compatible exact decimal rates (`EUR=0.8`, `GBP=0.6`).
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testCurrencyRateSqlDatabasePopulatorAndCurrencyValueObjectBaselines(): void
    {
        $config = $this->getConfig();
        $origCurrencyList = $config->get('currencyList');
        $origDefaultCurrency = $config->get('defaultCurrency');
        $origBaseCurrency = $config->get('baseCurrency');
        $origCurrencyRates = $config->get('currencyRates');

        try {
            $this->setConfigParams([
                'currencyList' => ['USD', 'EUR', 'GBP'],
                'baseCurrency' => 'USD',
                'defaultCurrency' => 'EUR',
            ]);
            $this->getConfig()->update();

            /** @var SyncManager $syncManager */
            $syncManager = $this->getInjectableFactory()->create(SyncManager::class);
            $syncManager->sync();

            /** @var RateService $rateService */
            $rateService = $this->getInjectableFactory()->create(RateService::class);
            $rateService->set(Rates::fromAssoc(['EUR' => 0.8, 'GBP' => 0.6], 'USD'));

            // Rebuild in-memory ORM metadata (currencyNoJoinMode CASE) & refresh services for updated currencyList/rates.
            $this->getDataManager()->clearCache();
            $this->getDataManager()->rebuildMetadata();
            $this->authenticate(null);
            $em = $this->getEntityManager();

            /** @var DatabasePopulator $populator */
            $populator = $this->getInjectableFactory()->create(DatabasePopulator::class);
            $populator->process();

            // 1. Real SQL CURRENCY_RATE: evaluation (1 / 0.8 = 1.25, 0.6 * 1.25 = 0.75, EUR = 1, unknown = 0)
            $rateQuery = OrmSelectBuilder::create()
                ->select(Expression::create("CURRENCY_RATE:('USD')"), 'rUsd')
                ->select(Expression::create("CURRENCY_RATE:('EUR')"), 'rEur')
                ->select(Expression::create("CURRENCY_RATE:('GBP')"), 'rGbp')
                ->select(Expression::create("CURRENCY_RATE:('ZZZ')"), 'rUnknown')
                ->build();
            $rateRow = $em->getQueryExecutor()->execute($rateQuery)->fetch(\PDO::FETCH_ASSOC);
            $this->assertIsArray($rateRow);
            $this->assertEqualsWithDelta(1.25, (float) $rateRow['rUsd'], 1e-6);
            $this->assertEqualsWithDelta(1.0, (float) $rateRow['rEur'], 1e-6);
            $this->assertEqualsWithDelta(0.75, (float) $rateRow['rGbp'], 1e-6);
            $this->assertEqualsWithDelta(0.0, (float) $rateRow['rUnknown'], 1e-9);

            // 2. DatabasePopulator persisted `currency` table rows
            $curRepo = $em->getRDBRepositoryByClass(Currency::class);
            $usdRow = $curRepo->getById('USD');
            $eurRow = $curRepo->getById('EUR');
            $gbpRow = $curRepo->getById('GBP');
            $this->assertNotNull($usdRow);
            $this->assertNotNull($eurRow);
            $this->assertNotNull($gbpRow);
            $this->assertEqualsWithDelta(1.25, (float) $usdRow->get(Currency::FIELD_RATE), 1e-6);
            $this->assertEqualsWithDelta(1.0, (float) $eurRow->get(Currency::FIELD_RATE), 1e-6);
            $this->assertEqualsWithDelta(0.75, (float) $gbpRow->get(Currency::FIELD_RATE), 1e-6);

            // 3. Core\Field\Currency value object immutable arithmetic + negative validation boundaries
            $c1 = CurrencyValueObject::create('10.25', 'USD');
            $c2 = CurrencyValueObject::create(12.5, 'USD');
            $sum = $c1->add($c2);
            $diff = $c1->subtract($c2);
            $prod = $c1->multiply(4);
            $quot = CurrencyValueObject::create(100, 'USD')->divide(4);
            $this->assertSame('22.75', $sum->round(2)->getAmountAsString());
            $this->assertTrue($diff->isNegative());
            $this->assertSame('-2.25', $diff->round(2)->getAmountAsString());
            $this->assertSame('41.00', $prod->round(2)->getAmountAsString());
            $this->assertSame('25.00', $quot->round(2)->getAmountAsString());
            $this->assertSame(1, $c2->compare($c1));

            $cEur = CurrencyValueObject::create('5.00', 'EUR');
            $mismatchEx = null;
            try {
                $c1->add($cEur);
            } catch (InvalidArgumentException $e) {
                $mismatchEx = $e;
            }
            $this->assertInstanceOf(InvalidArgumentException::class, $mismatchEx, 'Currency::add() must reject mismatched codes.');

            $badCodeEx = null;
            try {
                CurrencyValueObject::create('10.00', 'US');
            } catch (InvalidArgumentException $e) {
                $badCodeEx = $e;
            }
            $this->assertInstanceOf(InvalidArgumentException::class, $badCodeEx, 'Currency::create() must reject 2-char currency code.');

            // Non-literal CURRENCY_RATE:(column) argument must fail cleanly with RuntimeException
            $nonLitEx = null;
            try {
                $badRateQuery = OrmSelectBuilder::create()
                    ->from(Account::ENTITY_TYPE)
                    ->select(Expression::create('CURRENCY_RATE:(name)'), 'badRate')
                    ->build();
                $em->getQueryExecutor()->execute($badRateQuery);
            } catch (RuntimeException $e) {
                $nonLitEx = $e;
            }
            $this->assertInstanceOf(RuntimeException::class, $nonLitEx, 'CURRENCY_RATE:(non-literal) must throw RuntimeException.');

            // 4. Opportunity persistence round-trip with EUR/GBP + SQL amountConverted evaluation (100 GBP * 0.75 = 75.0 EUR)
            $opp = $em->createEntity(Opportunity::ENTITY_TYPE, [
                'name' => 'QA Currency Baseline Opp',
                'amount' => 100.0,
                'amountCurrency' => 'GBP',
            ]);
            $reloadedOpp = $em->getRDBRepositoryByClass(Opportunity::class)
                ->select(['id', 'amount', 'amountCurrency', 'amountConverted'])
                ->where(['id' => $opp->getId()])
                ->findOne();
            $this->assertNotNull($reloadedOpp);
            $this->assertEqualsWithDelta(100.0, (float) $reloadedOpp->get('amount'), 1e-4);
            $this->assertSame('GBP', $reloadedOpp->get('amountCurrency'));
            $this->assertNotNull($reloadedOpp->get('amountConverted'));
            $this->assertEqualsWithDelta(
                75.0,
                (float) $reloadedOpp->get('amountConverted'),
                1e-4,
                'Persisted Opportunity.amountConverted must reflect EUR defaultCurrency rate (100 GBP * 0.75 = 75.0).'
            );

            // 5. RateService validation & authorization boundaries:
            //    - Negative rate -> BadRequest (as admin)
            //    - Unauthorized user -> Forbidden on BOTH get() and set()
            //    - Currency read=yes, edit=no positive control -> get() succeeds (EUR=0.8), set() -> Forbidden
            $negRateEx = null;
            try {
                /** @var RateService $adminRateService */
                $adminRateService = $this->getInjectableFactory()->create(RateService::class);
                $adminRateService->set(Rates::fromAssoc(['EUR' => -0.5], 'USD'));
            } catch (BadRequest $e) {
                $negRateEx = $e;
            }
            $this->assertInstanceOf(BadRequest::class, $negRateEx, 'RateService::set() must reject negative currency rates.');

            $this->createUser([
                'userName' => 'orm-cur-noedit',
                'lastName' => 'CurNoEdit',
            ], []);
            $this->createUser([
                'userName' => 'orm-cur-readonly',
                'lastName' => 'CurReadOnly',
            ], [
                'data' => [
                    'Currency' => [
                        Table::ACTION_READ => Table::LEVEL_YES,
                        Table::ACTION_EDIT => Table::LEVEL_NO,
                    ],
                ],
            ]);

            $this->authenticate('orm-cur-noedit');
            /** @var RateService $unauthRateService */
            $unauthRateService = $this->getInjectableFactory()->create(RateService::class);
            $this->assertForbiddenThrown(
                static function () use ($unauthRateService): void {
                    $unauthRateService->get();
                }
            );
            $this->assertForbiddenThrown(
                static function () use ($unauthRateService): void {
                    $unauthRateService->set(Rates::fromAssoc(['EUR' => 0.9], 'USD'));
                }
            );

            $this->authenticate('orm-cur-readonly');
            /** @var RateService $readonlyRateService */
            $readonlyRateService = $this->getInjectableFactory()->create(RateService::class);
            $readRates = $readonlyRateService->get();
            $this->assertEqualsWithDelta(0.8, $readRates->getRate('EUR'), 1e-6);
            $this->assertForbiddenThrown(
                static function () use ($readonlyRateService): void {
                    $readonlyRateService->set(Rates::fromAssoc(['EUR' => 0.9], 'USD'));
                }
            );
        } finally {
            $this->setConfigParams([
                'currencyList' => $origCurrencyList,
                'defaultCurrency' => $origDefaultCurrency,
                'baseCurrency' => $origBaseCurrency,
                'currencyRates' => $origCurrencyRates,
            ]);
            $this->getConfig()->update();
            $this->getDataManager()->clearCache();
            $this->getDataManager()->rebuildMetadata();
            $this->authenticate(null);
            $this->getInjectableFactory()->create(DatabasePopulator::class)->process();
        }
    }

    /**
     * Verifies `isUserFromTeams` where-filter on real MariaDB with a re-fetched `User` entity
     * (`isFetched() === true`, avoiding `DefaultTable:110` trap) plus `Team read=no` Forbidden check.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testIsUserFromTeamsFilterWithFetchedUserAndScopeAcl(): void
    {
        $em = $this->getEntityManager();
        /** @var SelectBuilderFactory $selectBuilderFactory */
        $selectBuilderFactory = $this->getInjectableFactory()->create(SelectBuilderFactory::class);

        $team1 = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'IsUserFromTeams Team 1']);
        $team2 = $em->createEntity(Team::ENTITY_TYPE, ['name' => 'IsUserFromTeams Team 2']);

        $userTeam1 = $this->createUser([
            'userName' => 'iuft-member-t1',
            'lastName' => 'MemberT1',
            'teamsIds' => [$team1->getId()],
        ]);
        $userTeam2 = $this->createUser([
            'userName' => 'iuft-member-t2',
            'lastName' => 'MemberT2',
            'teamsIds' => [$team2->getId()],
        ]);

        $readerStub = $this->createUser([
            'userName' => 'iuft-reader-ok',
            'lastName' => 'ReaderOk',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                Team::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                User::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
        ]);
        $noTeamReaderStub = $this->createUser([
            'userName' => 'iuft-reader-no-team',
            'lastName' => 'ReaderNoTeam',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                Team::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_NO,
                    Table::ACTION_READ => Table::LEVEL_NO,
                    Table::ACTION_EDIT => Table::LEVEL_NO,
                    Table::ACTION_DELETE => Table::LEVEL_NO,
                ],
                User::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
        ]);

        /** @var ?User $fetchedReader */
        $fetchedReader = $em->getEntityById(User::ENTITY_TYPE, $readerStub->getId());
        /** @var ?User $fetchedNoTeamReader */
        $fetchedNoTeamReader = $em->getEntityById(User::ENTITY_TYPE, $noTeamReaderStub->getId());
        $this->assertInstanceOf(User::class, $fetchedReader);
        $this->assertInstanceOf(User::class, $fetchedNoTeamReader);

        $accT1 = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'IUFT Account Team 1',
            'assignedUserId' => $userTeam1->getId(),
        ], [SaveOption::CREATED_BY_ID => '1']);
        $accT2 = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'IUFT Account Team 2',
            'assignedUserId' => $userTeam2->getId(),
        ], [SaveOption::CREATED_BY_ID => '1']);
        $accUnassigned = $em->createEntity(Account::ENTITY_TYPE, [
            'name' => 'IUFT Account Unassigned',
        ], [SaveOption::CREATED_BY_ID => '1']);
        $pool = [$accT1->getId(), $accT2->getId(), $accUnassigned->getId()];

        $whereItem = WhereItem::fromRaw([
            'type' => WhereType::AND,
            'value' => [
                ['type' => WhereType::IN, 'attribute' => 'id', 'value' => $pool],
                ['type' => 'isUserFromTeams', 'attribute' => 'assignedUser', 'value' => [$team1->getId()]],
            ],
        ]);

        // Positive control: reader with Account/Team/User read=all matches ONLY Team 1's Account.
        $query = $selectBuilderFactory->create()
            ->from(Account::ENTITY_TYPE)
            ->forUser($fetchedReader)
            ->withWherePermissionCheck()
            ->withSearchParams(SearchParams::create()->withWhere($whereItem))
            ->build();

        $matched = $em->getRDBRepositoryByClass(Account::class)->clone($query)->find();
        $matchedIds = array_map(static fn (Entity $e): string => $e->getId(), iterator_to_array($matched));
        $this->assertSame([$accT1->getId()], $matchedIds);

        // Negative control 1: reader with Team scope=no MUST be rejected with Forbidden.
        $this->assertForbiddenThrown(
            static function () use ($selectBuilderFactory, $fetchedNoTeamReader, $whereItem): void {
                $selectBuilderFactory->create()
                    ->from(Account::ENTITY_TYPE)
                    ->forUser($fetchedNoTeamReader)
                    ->withWherePermissionCheck()
                    ->withSearchParams(SearchParams::create()->withWhere($whereItem))
                    ->build();
            }
        );

        // Negative & positive control 2: reader with Team read=own CAN query own Team ($team1),
        // and CANNOT query foreign Team ($team2) -> Forbidden.
        $ownTeamReaderStub = $this->createUser([
            'userName' => 'iuft-reader-own-team',
            'lastName' => 'ReaderOwnTeam',
            'teamsIds' => [$team1->getId()],
        ], [
            'data' => [
                Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                Team::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_OWN],
                User::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
        ]);
        /** @var ?User $fetchedOwnTeamReader */
        $fetchedOwnTeamReader = $em->getEntityById(User::ENTITY_TYPE, $ownTeamReaderStub->getId());
        $this->assertInstanceOf(User::class, $fetchedOwnTeamReader);

        $ownTeamQuery = $selectBuilderFactory->create()
            ->from(Account::ENTITY_TYPE)
            ->forUser($fetchedOwnTeamReader)
            ->withWherePermissionCheck()
            ->withSearchParams(SearchParams::create()->withWhere($whereItem))
            ->build();
        $ownTeamMatched = array_map(
            static fn (Entity $e): string => $e->getId(),
            iterator_to_array($em->getRDBRepositoryByClass(Account::class)->clone($ownTeamQuery)->find())
        );
        $this->assertSame(
            [$accT1->getId()],
            $ownTeamMatched,
            'Team read=own reader must be allowed to filter isUserFromTeams against their own team.'
        );

        $foreignTeamWhere = WhereItem::fromRaw([
            'type' => WhereType::AND,
            'value' => [
                ['type' => WhereType::IN, 'attribute' => 'id', 'value' => $pool],
                ['type' => 'isUserFromTeams', 'attribute' => 'assignedUser', 'value' => [$team2->getId()]],
            ],
        ]);
        $this->assertForbiddenThrown(
            static function () use ($selectBuilderFactory, $fetchedOwnTeamReader, $foreignTeamWhere): void {
                $selectBuilderFactory->create()
                    ->from(Account::ENTITY_TYPE)
                    ->forUser($fetchedOwnTeamReader)
                    ->withWherePermissionCheck()
                    ->withSearchParams(SearchParams::create()->withWhere($foreignTeamWhere))
                    ->build();
            }
        );

        // Negative control 2b: field-level Account.assignedUser read=no -> Forbidden.
        $noAssignFieldStub = $this->createUser([
            'userName' => 'iuft-reader-no-assign-field',
            'lastName' => 'ReaderNoAssignField',
        ], [
            'data' => [
                Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                Team::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                User::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
            Role::FIELD_FIELD_DATA => [
                Account::ENTITY_TYPE => [
                    'assignedUser' => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ],
        ]);
        /** @var ?User $fetchedNoAssignField */
        $fetchedNoAssignField = $em->getEntityById(User::ENTITY_TYPE, $noAssignFieldStub->getId());
        $this->assertInstanceOf(User::class, $fetchedNoAssignField);
        $this->assertForbiddenThrown(
            static function () use ($selectBuilderFactory, $fetchedNoAssignField, $whereItem): void {
                $selectBuilderFactory->create()
                    ->from(Account::ENTITY_TYPE)
                    ->forUser($fetchedNoAssignField)
                    ->withWherePermissionCheck()
                    ->withSearchParams(SearchParams::create()->withWhere($whereItem))
                    ->build();
            }
        );

        // Negative control 3: nonexistent Team ID -> Forbidden; non-string Team ID or non-User link -> BadRequest.
        $missingTeamWhere = WhereItem::fromRaw([
            'type' => 'isUserFromTeams',
            'attribute' => 'assignedUser',
            'value' => ['nonexistent-team-id-999'],
        ]);
        $this->assertForbiddenThrown(
            static function () use ($selectBuilderFactory, $fetchedReader, $missingTeamWhere): void {
                $selectBuilderFactory->create()
                    ->from(Account::ENTITY_TYPE)
                    ->forUser($fetchedReader)
                    ->withWherePermissionCheck()
                    ->withSearchParams(SearchParams::create()->withWhere($missingTeamWhere))
                    ->build();
            }
        );

        $badTypeWhere = WhereItem::fromRaw([
            'type' => 'isUserFromTeams',
            'attribute' => 'assignedUser',
            'value' => [12345],
        ]);
        $badReqEx = null;
        try {
            $selectBuilderFactory->create()
                ->from(Account::ENTITY_TYPE)
                ->forUser($fetchedReader)
                ->withWherePermissionCheck()
                ->withSearchParams(SearchParams::create()->withWhere($badTypeWhere))
                ->build();
        } catch (BadRequest $e) {
            $badReqEx = $e;
        }
        $this->assertInstanceOf(BadRequest::class, $badReqEx, 'Non-string team ID in isUserFromTeams must throw BadRequest.');

        $nonUserLinkWhere = WhereItem::fromRaw([
            'type' => 'isUserFromTeams',
            'attribute' => 'teams',
            'value' => [$team1->getId()],
        ]);
        $nonUserLinkEx = null;
        try {
            $selectBuilderFactory->create()
                ->from(Account::ENTITY_TYPE)
                ->forUser($fetchedReader)
                ->withWherePermissionCheck()
                ->withSearchParams(SearchParams::create()->withWhere($nonUserLinkWhere))
                ->build();
        } catch (BadRequest|Forbidden $e) {
            $nonUserLinkEx = $e;
        }
        $this->assertTrue(
            $nonUserLinkEx instanceof BadRequest || $nonUserLinkEx instanceof Forbidden,
            'Non-User link attribute in isUserFromTeams must throw BadRequest (10.1.4) or Forbidden (hardened Where\\Checker).'
        );
        if ($nonUserLinkEx instanceof BadRequest) {
            $this->assertSame(
                "Not supported link 'teams' in where item.",
                $nonUserLinkEx->getMessage(),
                '10.1.4 IsUserFromTeams BadRequest must cite unsupported link teams.'
            );
        } else {
            $this->assertSame(
                "Bad relation 'teams' in where.",
                $nonUserLinkEx->getMessage(),
                'Hardened Where\\Checker Forbidden must cite bad relation teams.'
            );
        }
    }

    private function assertForbiddenThrown(callable $callback): void
    {
        $caught = null;
        try {
            $callback();
        } catch (Forbidden $e) {
            $caught = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $caught, 'Expected Forbidden to be thrown.');
    }
}
