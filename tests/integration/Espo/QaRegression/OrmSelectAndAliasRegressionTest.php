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
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\Currency as CurrencyValueObject;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Select\Applier\Factory as SelectApplierFactory;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Select\Where\Item\Type as WhereType;
use Espo\Core\Select\Where\Params as WhereParams;
use Espo\Core\Utils\Currency\DatabasePopulator;
use Espo\Entities\ArrayValue;
use Espo\Entities\Currency;
use Espo\Entities\EmailFilter;
use Espo\Entities\Role;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Document;
use Espo\Modules\Crm\Entities\DocumentFolder;
use Espo\Modules\Crm\Entities\KnowledgeBaseArticle;
use Espo\Modules\Crm\Entities\KnowledgeBaseCategory;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\ORM\Entity;
use Espo\ORM\Query\Part\Expression;
use Espo\Repositories\ArrayValue as ArrayValueRepository;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\Services\RecordTree;
use Espo\Tools\CategoryTree\Move\MoveParams;
use Espo\Tools\CategoryTree\MoveService;
use Espo\Tools\CategoryTree\Record\ReadTreeParams;
use Espo\Tools\Currency\RateService;
use Espo\Tools\Currency\SyncManager;
use Espo\Tools\GlobalSearch\Service as GlobalSearchService;
use integration\Core\NoTransaction;
use InvalidArgumentException;
use PDO;
use RuntimeException;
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
    #[NoTransaction] // @phpstan-ignore attribute.notFound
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
            $this->assertStringContainsString('different code', $mismatchEx->getMessage());

            $badCodeEx = null;
            try {
                CurrencyValueObject::create('10.00', 'US');
            } catch (InvalidArgumentException $e) {
                $badCodeEx = $e;
            }
            $this->assertInstanceOf(InvalidArgumentException::class, $badCodeEx, 'Currency::create() must reject 2-char currency code.');
            $this->assertStringContainsString('Bad currency code', $badCodeEx->getMessage());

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
            $this->assertStringContainsString(
                'CURRENCY_RATE function accepts only literal string argument.',
                $nonLitEx->getMessage()
            );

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
            $this->assertSame(400, $negRateEx->getCode());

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
            $this->authenticate(null);
            $this->setConfigParams([
                'currencyList' => $origCurrencyList,
                'defaultCurrency' => $origDefaultCurrency,
                'baseCurrency' => $origBaseCurrency,
                'currencyRates' => $origCurrencyRates,
            ]);
            $this->getConfig()->update();
            $this->getDataManager()->clearCache();
            $this->getDataManager()->rebuildMetadata();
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
        $this->assertSame(400, $badReqEx->getCode());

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
            $this->assertSame(400, $nonUserLinkEx->getCode());
            $this->assertSame(
                "Not supported link 'teams' in where item.",
                $nonUserLinkEx->getMessage(),
                '10.1.4 IsUserFromTeams BadRequest must cite unsupported link teams.'
            );
        } else {
            $this->assertInstanceOf(Forbidden::class, $nonUserLinkEx);
            $this->assertSame(403, $nonUserLinkEx->getCode());
            $this->assertSame(
                "Bad relation 'teams' in where.",
                $nonUserLinkEx->getMessage(),
                'Hardened Where\\Checker Forbidden must cite bad relation teams.'
            );
        }
    }

    /**
     * Real MariaDB RecordTree (`DocumentFolder` + `KnowledgeBaseCategory`) regression baselines:
     * - `getTree()` hierarchy with `maxDepth`, `currentId` path expansion, and `onlyNotEmpty`;
     * - `getTreeItemPath()` and `getCategoryData()` parent metadata;
     * - `MoveService::move()` (`TYPE_INTO` + closure-table update, `TYPE_BEFORE`/`TYPE_AFTER` ordering,
     *   unsupported-order `Error` on `DocumentFolder`, and cycle-prevention `Forbidden`);
     * - Role ACL boundaries (`read=no` -> `Forbidden`; `read=team`/`edit=team` cross-team isolation
     *   and move denial) and `NotFound` negative controls.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testRecordTreeHierarchyDepthCurrentIdOnlyNotEmptyMoveServiceAndAclBaselines(): void
    {
        $em = $this->getEntityManager();
        $sc = $this->getContainer()->getByClass(ServiceContainer::class);

        $folderService = $sc->getByClass(DocumentFolder::class);
        $this->assertInstanceOf(RecordTree::class, $folderService);
        $kbService = $sc->getByClass(KnowledgeBaseCategory::class);
        $this->assertInstanceOf(RecordTree::class, $kbService);

        $teamA = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'QA Tree Team A']);
        $teamB = $em->createEntity(Team::ENTITY_TYPE, [Field::NAME => 'QA Tree Team B']);

        /** @var DocumentFolder $rootA */
        $rootA = $em->createEntity(DocumentFolder::ENTITY_TYPE, [
            Field::NAME => 'QA Tree Root A',
            'teamsIds' => [$teamA->getId()],
        ]);
        /** @var DocumentFolder $midA */
        $midA = $em->createEntity(DocumentFolder::ENTITY_TYPE, [
            Field::NAME => 'QA Tree Mid A',
            'parentId' => $rootA->getId(),
            'teamsIds' => [$teamA->getId()],
        ]);
        /** @var DocumentFolder $leafA */
        $leafA = $em->createEntity(DocumentFolder::ENTITY_TYPE, [
            Field::NAME => 'QA Tree Leaf A',
            'parentId' => $midA->getId(),
            'teamsIds' => [$teamA->getId()],
        ]);
        /** @var DocumentFolder $rootB */
        $rootB = $em->createEntity(DocumentFolder::ENTITY_TYPE, [
            Field::NAME => 'QA Tree Root B',
            'teamsIds' => [$teamB->getId()],
        ]);

        $em->createEntity(Document::ENTITY_TYPE, [
            Field::NAME => 'QA Tree Linked Doc',
            'folderId' => $rootA->getId(),
        ]);

        // 1. maxDepth=1 prunes children; currentId expands ONLY the active branch.
        $depthOne = $folderService->getTree(new ReadTreeParams(maxDepth: 1));
        $this->assertNotNull($depthOne);
        $byIdDepthOne = [];
        foreach ($depthOne as $item) {
            $byIdDepthOne[$item->getId()] = $item;
        }
        $this->assertArrayHasKey($rootA->getId(), $byIdDepthOne);
        $this->assertArrayHasKey($rootB->getId(), $byIdDepthOne);
        $this->assertNull($byIdDepthOne[$rootA->getId()]->get('childList'), 'maxDepth=1 must prune rootA childList.');
        $this->assertNull($byIdDepthOne[$rootB->getId()]->get('childList'), 'maxDepth=1 must prune rootB childList.');

        $expanded = $folderService->getTree(new ReadTreeParams(maxDepth: 1, currentId: $leafA->getId()));
        $this->assertNotNull($expanded);
        $byIdExpanded = [];
        foreach ($expanded as $item) {
            $byIdExpanded[$item->getId()] = $item;
        }
        $rootAChildren = $byIdExpanded[$rootA->getId()]->get('childList');
        $this->assertIsArray($rootAChildren);
        $this->assertCount(1, $rootAChildren);
        $this->assertSame($midA->getId(), $rootAChildren[0]->id ?? null);
        $this->assertNull($byIdExpanded[$rootB->getId()]->get('childList'), 'Off-path rootB must remain pruned.');

        // 2. onlyNotEmpty excludes empty rootB while keeping rootA.
        $nonEmptyFolders = $folderService->getTree(new ReadTreeParams(onlyNotEmpty: true));
        $this->assertNotNull($nonEmptyFolders);
        $nonEmptyIds = [];
        foreach ($nonEmptyFolders as $item) {
            $nonEmptyIds[] = $item->getId();
        }
        $this->assertContains($rootA->getId(), $nonEmptyIds);
        $this->assertNotContains($rootB->getId(), $nonEmptyIds);

        // 3. getTreeItemPath & getCategoryData.
        $this->assertSame(
            [$rootA->getId(), $midA->getId(), $leafA->getId()],
            $folderService->getTreeItemPath($leafA->getId())
        );
        $catData = $folderService->getCategoryData($midA->getId());
        $this->assertNotNull($catData);
        $this->assertSame($rootA->getId(), $catData->upperId);
        $this->assertSame('QA Tree Root A', $catData->upperName);
        $this->assertSame($midA->getId(), $catData->id);
        $this->assertSame('QA Tree Mid A', $catData->name);

        // 4. MoveService on DocumentFolder: TYPE_INTO + closure-table update, TYPE_AFTER Error, cycle Forbidden.
        /** @var MoveService $moveService */
        $moveService = $this->getInjectableFactory()->create(MoveService::class);
        $moveService->move($leafA, new MoveParams(MoveParams::TYPE_INTO, $rootB->getId()));

        $reloadedLeaf = $em->getRDBRepositoryByClass(DocumentFolder::class)->getById($leafA->getId());
        $this->assertNotNull($reloadedLeaf);
        $this->assertSame($rootB->getId(), $reloadedLeaf->get('parentId'));

        $pdo = $em->getPDO();
        $stmtPath = $pdo->prepare(
            'SELECT COUNT(*) FROM `document_folder_path` WHERE ascendor_id = :asc AND descendor_id = :desc'
        );
        $stmtPath->execute([':asc' => $rootB->getId(), ':desc' => $leafA->getId()]);
        $this->assertSame(1, (int) $stmtPath->fetchColumn(), 'Closure table must link rootB -> leafA after TYPE_INTO.');
        $stmtPath->execute([':asc' => $rootA->getId(), ':desc' => $leafA->getId()]);
        $this->assertSame(0, (int) $stmtPath->fetchColumn(), 'Stale rootA -> leafA closure row must be removed after TYPE_INTO.');
        $stmtPath->execute([':asc' => $midA->getId(), ':desc' => $leafA->getId()]);
        $this->assertSame(0, (int) $stmtPath->fetchColumn(), 'Stale midA -> leafA closure row must be removed after TYPE_INTO.');
        $this->assertSame(
            [$rootB->getId(), $leafA->getId()],
            $folderService->getTreeItemPath($leafA->getId()),
            'getTreeItemPath(leafA) must reflect new [rootB, leafA] hierarchy after TYPE_INTO.'
        );

        $unsupportedOrderEx = null;
        try {
            $moveService->move($reloadedLeaf, new MoveParams(MoveParams::TYPE_AFTER, $rootA->getId()));
        } catch (Error $e) {
            $unsupportedOrderEx = $e;
        }
        $this->assertInstanceOf(Error::class, $unsupportedOrderEx, 'DocumentFolder without order field must reject TYPE_AFTER with Error.');
        $this->assertSame(500, $unsupportedOrderEx->getCode());
        $this->assertSame('Order not supported.', $unsupportedOrderEx->getMessage());

        $cycleEx = null;
        try {
            $moveService->move($rootB, new MoveParams(MoveParams::TYPE_INTO, $leafA->getId()));
        } catch (Forbidden $e) {
            $cycleEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $cycleEx, 'Moving parent into its own descendant must throw Forbidden.');
        $this->assertSame(403, $cycleEx->getCode());
        $this->assertSame('Cannot move. Circle reference.', $cycleEx->getMessage());

        // 5. KnowledgeBaseCategory ordering via MoveService TYPE_BEFORE / TYPE_AFTER + onlyNotEmpty.
        /** @var KnowledgeBaseCategory $kb1 */
        $kb1 = $em->createEntity(KnowledgeBaseCategory::ENTITY_TYPE, [Field::NAME => 'QA KB Cat 1', 'order' => 1]);
        /** @var KnowledgeBaseCategory $kb2 */
        $kb2 = $em->createEntity(KnowledgeBaseCategory::ENTITY_TYPE, [Field::NAME => 'QA KB Cat 2', 'order' => 2]);
        /** @var KnowledgeBaseCategory $kb3 */
        $kb3 = $em->createEntity(KnowledgeBaseCategory::ENTITY_TYPE, [Field::NAME => 'QA KB Cat 3', 'order' => 3]);
        $kbArticle = $em->createEntity(KnowledgeBaseArticle::ENTITY_TYPE, [
            Field::NAME => 'QA KB Article 1',
            'categoriesIds' => [$kb1->getId()],
        ]);

        $moveService->move($kb3, new MoveParams(MoveParams::TYPE_BEFORE, $kb1->getId()));
        $this->assertSame(1, (int) $em->getRDBRepositoryByClass(KnowledgeBaseCategory::class)->getById($kb3->getId())?->get('order'));
        $this->assertSame(2, (int) $em->getRDBRepositoryByClass(KnowledgeBaseCategory::class)->getById($kb1->getId())?->get('order'));
        $this->assertSame(3, (int) $em->getRDBRepositoryByClass(KnowledgeBaseCategory::class)->getById($kb2->getId())?->get('order'));

        $kb3Reloaded = $em->getRDBRepositoryByClass(KnowledgeBaseCategory::class)->getById($kb3->getId());
        $this->assertNotNull($kb3Reloaded);
        $moveService->move($kb3Reloaded, new MoveParams(MoveParams::TYPE_AFTER, $kb2->getId()));
        $this->assertSame(1, (int) $em->getRDBRepositoryByClass(KnowledgeBaseCategory::class)->getById($kb1->getId())?->get('order'));
        $this->assertSame(2, (int) $em->getRDBRepositoryByClass(KnowledgeBaseCategory::class)->getById($kb2->getId())?->get('order'));
        $this->assertSame(3, (int) $em->getRDBRepositoryByClass(KnowledgeBaseCategory::class)->getById($kb3->getId())?->get('order'));

        $nonEmptyKb = $kbService->getTree(new ReadTreeParams(onlyNotEmpty: true));
        $this->assertNotNull($nonEmptyKb);
        $nonEmptyKbIds = [];
        foreach ($nonEmptyKb as $kbItem) {
            $nonEmptyKbIds[] = $kbItem->getId();
        }
        $this->assertContains($kb1->getId(), $nonEmptyKbIds);
        $this->assertNotContains($kb2->getId(), $nonEmptyKbIds);
        $this->assertNotContains($kb3->getId(), $nonEmptyKbIds);

        // 6. NotFound negative controls.
        $notFoundCatEx = null;
        try {
            $folderService->getCategoryData('nonexistent-cat-id-999');
        } catch (NotFound $e) {
            $notFoundCatEx = $e;
        }
        $this->assertInstanceOf(NotFound::class, $notFoundCatEx);
        $this->assertSame(404, $notFoundCatEx->getCode());

        $notFoundMoveEx = null;
        try {
            $moveService->move($rootA, new MoveParams(MoveParams::TYPE_INTO, 'nonexistent-ref-id-999'));
        } catch (NotFound $e) {
            $notFoundMoveEx = $e;
        }
        $this->assertInstanceOf(NotFound::class, $notFoundMoveEx);
        $this->assertSame(404, $notFoundMoveEx->getCode());
        $this->assertSame('No reference record found.', $notFoundMoveEx->getMessage());

        // 7. ACL boundaries: read=no user denied all tree endpoints; read=team/edit=team isolated to Team A.
        $this->createUser('qa-tree-no-read', [
            Role::FIELD_DATA => [
                DocumentFolder::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_NO,
                ],
            ],
        ]);
        $this->createUser([
            User::FIELD_USER_NAME => 'qa-tree-team-a',
            'lastName' => 'TreeTeamA',
            'defaultTeamId' => $teamA->getId(),
            'teamsIds' => [$teamA->getId()],
        ], [
            Role::FIELD_DATA => [
                DocumentFolder::ENTITY_TYPE => [
                    Table::ACTION_READ => Table::LEVEL_TEAM,
                    Table::ACTION_EDIT => Table::LEVEL_TEAM,
                    Table::ACTION_DELETE => Table::LEVEL_TEAM,
                ],
                Document::ENTITY_TYPE => [
                    Table::ACTION_CREATE => Table::LEVEL_YES,
                    Table::ACTION_READ => Table::LEVEL_ALL,
                ],
            ],
        ]);

        $this->authenticate('qa-tree-no-read');
        $noReadFolderService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(DocumentFolder::class);
        $this->assertInstanceOf(RecordTree::class, $noReadFolderService);
        $this->assertForbiddenThrown(static fn () => $noReadFolderService->getTree(new ReadTreeParams()));
        $this->assertForbiddenThrown(static fn () => $noReadFolderService->getCategoryData($rootA->getId()));
        $this->assertForbiddenThrown(static fn () => $noReadFolderService->getTreeItemPath($rootA->getId()));

        $this->authenticate('qa-tree-team-a');
        $teamAFolderService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(DocumentFolder::class);
        $this->assertInstanceOf(RecordTree::class, $teamAFolderService);
        $teamATree = $teamAFolderService->getTree(new ReadTreeParams());
        $this->assertNotNull($teamATree);
        $teamAVisibleIds = [];
        foreach ($teamATree as $item) {
            $teamAVisibleIds[] = $item->getId();
        }
        $this->assertContains($rootA->getId(), $teamAVisibleIds);
        $this->assertNotContains($rootB->getId(), $teamAVisibleIds, 'Team A user must not see Team B folder.');
        $this->assertForbiddenThrown(static fn () => $teamAFolderService->getCategoryData($rootB->getId()));

        /** @var MoveService $teamAMoveService */
        $teamAMoveService = $this->getInjectableFactory()->create(MoveService::class);
        $teamAMoveEx = null;
        try {
            $teamAMoveService->move($rootA, new MoveParams(MoveParams::TYPE_INTO, $rootB->getId()));
        } catch (Forbidden $e) {
            $teamAMoveEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $teamAMoveEx, 'Cross-team TYPE_INTO move into Team B folder must throw Forbidden.');
        $this->assertSame(403, $teamAMoveEx->getCode());
        $this->assertContains(
            $teamAMoveEx->getMessage(),
            ['No edit access to target category.', 'No read access to reference category.'],
            'Cross-team MoveService Forbidden message must match 10.1.4 or hardened reference ACL guard.'
        );

        // Verify DB invariance after denied move: rootA remains root with zero closure link under rootB.
        $this->authenticate();
        $reloadedRootA = $em->getRDBRepositoryByClass(DocumentFolder::class)->getById($rootA->getId());
        $this->assertNotNull($reloadedRootA);
        $this->assertNull($reloadedRootA->get('parentId'), 'Denied MoveService call must leave rootA.parentId unchanged.');
        $stmtPath->execute([':asc' => $rootB->getId(), ':desc' => $rootA->getId()]);
        $this->assertSame(0, (int) $stmtPath->fetchColumn(), 'Denied MoveService call must not insert rootB -> rootA closure row.');

        // 8. RecordTree delete guards (has-child / non-empty) and update self-parent Forbidden.
        $adminFolderService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(DocumentFolder::class);
        $this->assertInstanceOf(RecordTree::class, $adminFolderService);
        $adminKbService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(KnowledgeBaseCategory::class);
        $this->assertInstanceOf(RecordTree::class, $adminKbService);

        $delChildEx = null;
        try {
            $adminFolderService->delete($rootA->getId(), DeleteParams::create());
        } catch (Forbidden $e) {
            $delChildEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $delChildEx, 'Deleting folder with child category must throw Forbidden.');
        $this->assertSame(403, $delChildEx->getCode());
        $this->assertSame('cannotRemoveCategoryWithChildCategory', $delChildEx->getMessage());
        $stmtFolderDel = $pdo->prepare('SELECT deleted FROM `document_folder` WHERE id = :id');
        $stmtKbCatDel = $pdo->prepare('SELECT deleted FROM `knowledge_base_category` WHERE id = :id');
        $stmtKbArtDel = $pdo->prepare('SELECT deleted FROM `knowledge_base_article` WHERE id = :id');
        $stmtFolderDel->execute([':id' => $rootA->getId()]);
        $this->assertSame(0, (int) $stmtFolderDel->fetchColumn(), 'Rejected delete(rootA) must leave rootA deleted=0 in MariaDB.');
        $stmtFolderDel->execute([':id' => $midA->getId()]);
        $this->assertSame(0, (int) $stmtFolderDel->fetchColumn(), 'Rejected delete(rootA) must leave midA deleted=0 in MariaDB.');

        $delNonEmptyEx = null;
        try {
            $adminKbService->delete($kb1->getId(), DeleteParams::create());
        } catch (Forbidden $e) {
            $delNonEmptyEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $delNonEmptyEx, 'Deleting non-empty category must throw Forbidden.');
        $this->assertSame(403, $delNonEmptyEx->getCode());
        $this->assertSame('cannotRemoveNotEmptyCategory', $delNonEmptyEx->getMessage());
        $stmtKbCatDel->execute([':id' => $kb1->getId()]);
        $this->assertSame(0, (int) $stmtKbCatDel->fetchColumn(), 'Rejected delete(kb1) must leave kb1 deleted=0 in MariaDB.');
        $stmtKbArtDel->execute([':id' => $kbArticle->getId()]);
        $this->assertSame(0, (int) $stmtKbArtDel->fetchColumn(), 'Rejected delete(kb1) must leave kbArticle deleted=0 in MariaDB.');

        $selfParentEx = null;
        try {
            $adminFolderService->update($rootA->getId(), (object) ['parentId' => $rootA->getId()], UpdateParams::create());
        } catch (Forbidden $e) {
            $selfParentEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $selfParentEx, 'Self-parenting via RecordTree::update() must throw Forbidden.');
        $this->assertSame(403, $selfParentEx->getCode());
        $reloadedAfterSelf = $em->getRDBRepositoryByClass(DocumentFolder::class)->getById($rootA->getId());
        $this->assertNotNull($reloadedAfterSelf);
        $this->assertNull($reloadedAfterSelf->get('parentId'), 'Rejected self-parent update must keep rootA.parentId NULL.');
        $stmtProperAnc = $pdo->prepare(
            'SELECT COUNT(*) FROM `document_folder_path` WHERE descendor_id = :desc AND ascendor_id != :desc'
        );
        $stmtProperAnc->execute([':desc' => $rootA->getId()]);
        $this->assertSame(0, (int) $stmtProperAnc->fetchColumn(), 'Rejected self-parent update must leave rootA with 0 proper ancestors in closure table.');
        $stmtPath->execute([':asc' => $rootA->getId(), ':desc' => $rootA->getId()]);
        $this->assertSame(1, (int) $stmtPath->fetchColumn(), 'Root node reflexive closure row (rootA -> rootA) must remain intact.');

        // Multi-hop ancestor cycle via RecordTree::update() -> beforeUpdateEntity() -> LoopReferenceChecker::check().
        $grandChildA = $em->createEntity(DocumentFolder::ENTITY_TYPE, [
            Field::NAME => 'QA GrandChild A',
            'parentId' => $midA->getId(),
            'teamsIds' => [$teamA->getId()],
        ]);
        $multiHopCycleEx = null;
        try {
            $adminFolderService->update($rootA->getId(), (object) ['parentId' => $grandChildA->getId()], UpdateParams::create());
        } catch (Forbidden $e) {
            $multiHopCycleEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $multiHopCycleEx, 'Multi-hop ancestor cycle via RecordTree::update() must trigger LoopReferenceChecker Forbidden.');
        $this->assertSame(403, $multiHopCycleEx->getCode());
        $this->assertSame('Cannot move. Circle reference.', $multiHopCycleEx->getMessage());
        $reloadedAfterHop = $em->getRDBRepositoryByClass(DocumentFolder::class)->getById($rootA->getId());
        $this->assertNotNull($reloadedAfterHop);
        $this->assertNull($reloadedAfterHop->get('parentId'), 'Rejected multi-hop cycle update must keep rootA.parentId NULL.');
        $stmtPath->execute([':asc' => $grandChildA->getId(), ':desc' => $rootA->getId()]);
        $this->assertSame(0, (int) $stmtPath->fetchColumn(), 'Rejected multi-hop cycle update must not insert grandChildA -> rootA closure row.');
        $stmtPath->execute([':asc' => $rootA->getId(), ':desc' => $grandChildA->getId()]);
        $this->assertSame(1, (int) $stmtPath->fetchColumn(), 'Existing rootA -> grandChildA closure row must remain intact.');

        // Non-admin cross-team delete denial + MariaDB invariance.
        $this->authenticate('qa-tree-team-a');
        $teamAFolderService = $this->getContainer()->getByClass(ServiceContainer::class)->getByClass(DocumentFolder::class);
        $this->assertInstanceOf(RecordTree::class, $teamAFolderService);
        $crossTeamDelEx = null;
        try {
            $teamAFolderService->delete($rootB->getId(), DeleteParams::create());
        } catch (Forbidden $e) {
            $crossTeamDelEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $crossTeamDelEx, 'Cross-team delete(rootB) by Team A user must throw Forbidden.');
        $this->assertSame(403, $crossTeamDelEx->getCode());
        $this->authenticate();
        $stmtFolderDel->execute([':id' => $rootB->getId()]);
        $this->assertSame(0, (int) $stmtFolderDel->fetchColumn(), 'Denied cross-team delete(rootB) must leave rootB deleted=0 in MariaDB.');

        // 9. MoveService edge cases: TYPE_INTO(null) move-to-root, TYPE_BEFORE(null) Error('No reference.'),
        //    and KnowledgeBaseCategory cross-parent TYPE_BEFORE cycle + non-admin Forbidden.
        $leafForRootMove = $em->getRDBRepositoryByClass(DocumentFolder::class)->getById($leafA->getId());
        $this->assertNotNull($leafForRootMove);
        $moveService->move($leafForRootMove, new MoveParams(MoveParams::TYPE_INTO, null));
        $leafAfterRoot = $em->getRDBRepositoryByClass(DocumentFolder::class)->getById($leafA->getId());
        $this->assertNotNull($leafAfterRoot);
        $this->assertNull($leafAfterRoot->get('parentId'), 'TYPE_INTO(null) must promote leafA to root (parentId=null).');
        $stmtProperAnc->execute([':desc' => $leafA->getId()]);
        $this->assertSame(0, (int) $stmtProperAnc->fetchColumn(), 'TYPE_INTO(null) must remove all proper ancestor closure rows for leafA.');

        $noRefBeforeEx = null;
        try {
            $moveService->move($kb3, new MoveParams(MoveParams::TYPE_BEFORE, null));
        } catch (Error $e) {
            $noRefBeforeEx = $e;
        }
        $this->assertInstanceOf(Error::class, $noRefBeforeEx, 'TYPE_BEFORE with null referenceId must throw Error.');
        $this->assertSame(500, $noRefBeforeEx->getCode());
        $this->assertSame('No reference.', $noRefBeforeEx->getMessage());

        /** @var KnowledgeBaseCategory $kbChild */
        $kbChild = $em->createEntity(KnowledgeBaseCategory::ENTITY_TYPE, [
            Field::NAME => 'QA KB Child 1',
            'parentId' => $kb1->getId(),
            'order' => 1,
        ]);
        /** @var KnowledgeBaseCategory $kbGrandChild */
        $kbGrandChild = $em->createEntity(KnowledgeBaseCategory::ENTITY_TYPE, [
            Field::NAME => 'QA KB GrandChild 1',
            'parentId' => $kbChild->getId(),
            'order' => 1,
        ]);
        $kbBeforeCycleEx = null;
        try {
            $kb1Reloaded = $em->getRDBRepositoryByClass(KnowledgeBaseCategory::class)->getById($kb1->getId());
            $this->assertNotNull($kb1Reloaded);
            $moveService->move($kb1Reloaded, new MoveParams(MoveParams::TYPE_BEFORE, $kbGrandChild->getId()));
        } catch (Forbidden $e) {
            $kbBeforeCycleEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $kbBeforeCycleEx, 'Cross-parent TYPE_BEFORE moving kb1 beside its descendant kbGrandChild must throw Forbidden cycle.');
        $this->assertSame(403, $kbBeforeCycleEx->getCode());
        $this->assertSame('Cannot move. Circle reference.', $kbBeforeCycleEx->getMessage());

        $kb1AfterCycle = $em->getRDBRepositoryByClass(KnowledgeBaseCategory::class)->getById($kb1->getId());
        $this->assertNotNull($kb1AfterCycle);
        $this->assertNull($kb1AfterCycle->get('parentId'), 'Rejected KB cross-parent TYPE_BEFORE cycle must keep kb1.parentId NULL.');
        $stmtKbPath = $pdo->prepare('SELECT COUNT(*) FROM knowledge_base_category_path WHERE ascendor_id = :asc AND descendor_id = :desc');
        $stmtKbPath->execute([':asc' => $kbGrandChild->getId(), ':desc' => $kb1->getId()]);
        $this->assertSame(0, (int) $stmtKbPath->fetchColumn(), 'Rejected KB cycle must not insert kbGrandChild -> kb1 closure row.');
        $stmtKbPath->execute([':asc' => $kb1->getId(), ':desc' => $kbGrandChild->getId()]);
        $this->assertSame(1, (int) $stmtKbPath->fetchColumn(), 'Existing kb1 -> kbGrandChild closure row must remain intact after rejected cycle.');

        $kb2BeforeDenied = $em->getRDBRepositoryByClass(KnowledgeBaseCategory::class)->getById($kb2->getId());
        $this->assertNotNull($kb2BeforeDenied);
        $kb2OrderBefore = $kb2BeforeDenied->get('order');
        $this->authenticate('qa-tree-team-a');
        /** @var MoveService $nonAdminKbMoveService */
        $nonAdminKbMoveService = $this->getInjectableFactory()->create(MoveService::class);
        $kbNonAdminBeforeEx = null;
        try {
            $kb2Reloaded = $em->getRDBRepositoryByClass(KnowledgeBaseCategory::class)->getById($kb2->getId());
            $this->assertNotNull($kb2Reloaded);
            $nonAdminKbMoveService->move($kb2Reloaded, new MoveParams(MoveParams::TYPE_BEFORE, $kbChild->getId()));
        } catch (Forbidden $e) {
            $kbNonAdminBeforeEx = $e;
        }
        $this->assertInstanceOf(Forbidden::class, $kbNonAdminBeforeEx, 'Non-admin without KnowledgeBaseCategory edit access must be denied cross-parent TYPE_BEFORE.');
        $this->assertSame(403, $kbNonAdminBeforeEx->getCode());
        $this->assertContains(
            $kbNonAdminBeforeEx->getMessage(),
            ['No edit access to target category.', 'No edit access to category.'],
            'Non-admin KB TYPE_BEFORE denial must report expected category edit ACL Forbidden message.'
        );
        $this->authenticate();
        $kb2AfterDenied = $em->getRDBRepositoryByClass(KnowledgeBaseCategory::class)->getById($kb2->getId());
        $this->assertNotNull($kb2AfterDenied);
        $this->assertNull($kb2AfterDenied->get('parentId'), 'Denied non-admin KB TYPE_BEFORE must keep kb2.parentId NULL.');
        $this->assertSame($kb2OrderBefore, $kb2AfterDenied->get('order'), 'Denied non-admin KB TYPE_BEFORE must preserve kb2.order.');
    }

    /**
     * Real MariaDB `ArrayValue` persistence (`EmailFilter.bodyContains`):
     * - Deduplication and `itemMaxLength = 100` truncation persisted in `array_value`;
     * - Update diff deleting removed elements and inserting newly added elements cleanly;
     * - Real SQL `ARRAY_ANY_OF`, `ARRAY_ALL_OF`, `ARRAY_NONE_OF`, `ARRAY_IS_EMPTY`, and
     *   `ARRAY_IS_NOT_EMPTY` operators via `SelectBuilderFactory`.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    public function testArrayValuePersistenceDiffTruncationAndArrayFilterOperators(): void
    {
        $em = $this->getEntityManager();
        $pdo = $em->getPDO();
        $longVal = str_repeat('z', 110);
        $expectedTruncated = str_repeat('z', 100);

        $f1 = $em->createEntity(EmailFilter::ENTITY_TYPE, [
            Field::NAME => 'QA ArrayValue Filter 1',
            'bodyContains' => ['alpha-tok', 'beta-tok', 'alpha-tok', $longVal],
        ]);
        $f1Id = $f1->getId();

        $fetchArrayValues = static function (PDO $pdo, string $entityId): array {
            $stmt = $pdo->prepare(
                'SELECT `value` FROM `array_value` WHERE entity_type = :et AND entity_id = :id AND attribute = :attr AND deleted = 0 ORDER BY `value` ASC'
            );
            $stmt->execute([
                ':et' => EmailFilter::ENTITY_TYPE,
                ':id' => $entityId,
                ':attr' => 'bodyContains',
            ]);

            /** @var list<string> */
            return $stmt->fetchAll(PDO::FETCH_COLUMN);
        };

        $initialRows = $fetchArrayValues($pdo, $f1Id);
        $this->assertSame(
            ['alpha-tok', 'beta-tok', $expectedTruncated],
            $initialRows,
            'Initial ArrayValue persistence must deduplicate alpha-tok and truncate 110-char item to 100 chars.'
        );
        $this->assertSame(100, strlen($initialRows[2]));

        // Update diff: remove alpha-tok & truncated long value, keep beta-tok, add gamma-tok.
        $f1->set('bodyContains', ['beta-tok', 'gamma-tok']);
        $em->saveEntity($f1);

        $this->assertSame(
            ['beta-tok', 'gamma-tok'],
            $fetchArrayValues($pdo, $f1Id),
            'ArrayValue update diff must delete removed items and persist newly added items.'
        );

        $f2 = $em->createEntity(EmailFilter::ENTITY_TYPE, [
            Field::NAME => 'QA ArrayValue Filter 2',
            'bodyContains' => ['beta-tok', 'delta-tok'],
        ]);
        $f3 = $em->createEntity(EmailFilter::ENTITY_TYPE, [
            Field::NAME => 'QA ArrayValue Filter 3 Empty',
            'bodyContains' => [],
        ]);
        $poolIds = [$f1Id, $f2->getId(), $f3->getId()];

        /** @var SelectBuilderFactory $selectBuilderFactory */
        $selectBuilderFactory = $this->getInjectableFactory()->create(SelectBuilderFactory::class);
        $repo = $em->getRDBRepository(EmailFilter::ENTITY_TYPE);

        /**
         * @param array<string, mixed> $whereRaw
         * @param ?list<string> $candidateIds
         * @return list<string>
         */
        $runFilter = static function (array $whereRaw, ?array $candidateIds = null) use ($selectBuilderFactory, $repo, $poolIds): array {
            $where = WhereItem::fromRaw([
                'type' => WhereType::AND,
                'value' => [
                    [
                        'type' => WhereType::IN,
                        'attribute' => 'id',
                        'value' => $candidateIds ?? $poolIds,
                    ],
                    $whereRaw,
                ],
            ]);
            $query = $selectBuilderFactory->create()
                ->from(EmailFilter::ENTITY_TYPE)
                ->withSearchParams(SearchParams::create()->withWhere($where))
                ->build();
            $ids = [];
            foreach ($repo->clone($query)->find() as $row) {
                $ids[] = $row->getId();
            }
            sort($ids);

            return $ids;
        };

        $expectedAny = [$f1Id, $f2->getId()];
        sort($expectedAny);
        $this->assertSame(
            $expectedAny,
            $runFilter(['type' => WhereType::ARRAY_ANY_OF, 'attribute' => 'bodyContains', 'value' => ['gamma-tok', 'delta-tok']])
        );
        $this->assertSame(
            [$f1Id],
            $runFilter(['type' => WhereType::ARRAY_ALL_OF, 'attribute' => 'bodyContains', 'value' => ['beta-tok', 'gamma-tok']])
        );
        $this->assertSame(
            [$f3->getId()],
            $runFilter(['type' => WhereType::ARRAY_NONE_OF, 'attribute' => 'bodyContains', 'value' => ['beta-tok']])
        );
        $this->assertSame(
            [$f3->getId()],
            $runFilter(['type' => WhereType::ARRAY_IS_EMPTY, 'attribute' => 'bodyContains'])
        );
        $this->assertSame(
            $expectedAny,
            $runFilter(['type' => WhereType::ARRAY_IS_NOT_EMPTY, 'attribute' => 'bodyContains'])
        );

        // Multi-byte UTF-8 truncation boundary (105 CJK chars -> 100 valid UTF-8 chars, never mid-codepoint).
        $utf8Long = str_repeat('中', 105);
        $fUtf8 = $em->createEntity(EmailFilter::ENTITY_TYPE, [
            Field::NAME => 'QA ArrayValue UTF8 Trunc',
            'bodyContains' => [$utf8Long],
        ]);
        $utf8Rows = $fetchArrayValues($pdo, $fUtf8->getId());
        $this->assertCount(1, $utf8Rows);
        $this->assertSame(100, mb_strlen($utf8Rows[0], 'UTF-8'), 'Multi-byte UTF-8 item must truncate to 100 characters.');
        $this->assertTrue(mb_check_encoding($utf8Rows[0], 'UTF-8'), 'Truncated UTF-8 array_value must remain valid UTF-8.');
        $this->assertSame(str_repeat('中', 100), $utf8Rows[0], 'Truncated UTF-8 array_value must preserve exact leading 100 CJK characters.');

        // Soft-deleting owning entity excludes it from ARRAY_ANY_OF while preserving array_value for restore;
        // explicit ArrayValueRepository::deleteEntityAttribute() physically removes all array_value rows.
        $fUtf8Id = $fUtf8->getId();
        $utf8Where = ['type' => WhereType::ARRAY_ANY_OF, 'attribute' => 'bodyContains', 'value' => [str_repeat('中', 100)]];
        $this->assertSame(
            [$fUtf8Id],
            $runFilter($utf8Where, [$f1Id, $fUtf8Id]),
            'Positive control: active EmailFilter with truncated UTF-8 array_value must match ARRAY_ANY_OF when included in candidate IDs.'
        );
        $em->removeEntity($fUtf8);
        $this->assertSame(
            [],
            $runFilter($utf8Where, [$f1Id, $fUtf8Id]),
            'Soft-deleted EmailFilter must be excluded from ARRAY_ANY_OF results when included in candidate IDs.'
        );
        $this->assertCount(1, $fetchArrayValues($pdo, $fUtf8Id), 'Soft-delete preserves array_value row until explicit purge/cleanup.');
        /** @var ArrayValueRepository $arrayValueRepo */
        $arrayValueRepo = $em->getRDBRepository(ArrayValue::ENTITY_TYPE);
        $arrayValueRepo->deleteEntityAttribute($fUtf8, 'bodyContains');
        $this->assertSame([], $fetchArrayValues($pdo, $fUtf8Id), 'deleteEntityAttribute() must physically purge all array_value rows for deleted entity.');

        // Clearing populated array field to [] must remove all active array_value rows.
        $f1->set('bodyContains', []);
        $em->saveEntity($f1);
        $this->assertSame([], $fetchArrayValues($pdo, $f1Id), 'Clearing bodyContains to [] must leave 0 active array_value rows.');

        // Non-admin field-level read=no ACL via withWherePermissionCheck() on an acl:true array field (Team.positionList):
        // positive control succeeds when readable; read=no throws Forbidden (403).
        $aclTeam = $em->createEntity(Team::ENTITY_TYPE, [
            Field::NAME => 'QA ArrayValue ACL Team',
            'positionList' => ['QaArrPosLead'],
        ]);
        $avReadUserCreated = $this->createUser('qa-av-read-pos', [
            Role::FIELD_DATA => [
                Team::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
        ]);
        $avReadUser = $em->getRDBRepositoryByClass(User::class)->getById($avReadUserCreated->getId());
        $this->assertNotNull($avReadUser);
        $allowedTeamQuery = $selectBuilderFactory->create()
            ->from(Team::ENTITY_TYPE)
            ->forUser($avReadUser)
            ->withWherePermissionCheck()
            ->withSearchParams(
                SearchParams::create()->withWhere(
                    WhereItem::fromRaw([
                        'type' => WhereType::ARRAY_ANY_OF,
                        'attribute' => 'positionList',
                        'value' => ['QaArrPosLead'],
                    ])
                )
            )
            ->build();
        $allowedTeamIds = [];
        foreach ($em->getRDBRepositoryByClass(Team::class)->clone($allowedTeamQuery)->find() as $tRow) {
            $allowedTeamIds[] = $tRow->getId();
        }
        $this->assertContains($aclTeam->getId(), $allowedTeamIds, 'Positive control: readable Team.positionList ARRAY_ANY_OF must match.');

        $avNoReadUserCreated = $this->createUser('qa-av-no-read-pos', [
            Role::FIELD_DATA => [
                Team::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
            ],
            Role::FIELD_FIELD_DATA => [
                Team::ENTITY_TYPE => [
                    'positionList' => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ],
        ]);
        $avNoReadUser = $em->getRDBRepositoryByClass(User::class)->getById($avNoReadUserCreated->getId());
        $this->assertNotNull($avNoReadUser);
        $deniedArrayFilters = [
            ['type' => WhereType::ARRAY_ANY_OF, 'attribute' => 'positionList', 'value' => ['QaArrPosLead']],
            ['type' => WhereType::ARRAY_ALL_OF, 'attribute' => 'positionList', 'value' => ['QaArrPosLead']],
            ['type' => WhereType::ARRAY_NONE_OF, 'attribute' => 'positionList', 'value' => ['QaArrPosLead']],
            ['type' => WhereType::ARRAY_IS_EMPTY, 'attribute' => 'positionList'],
            ['type' => WhereType::ARRAY_IS_NOT_EMPTY, 'attribute' => 'positionList'],
        ];
        foreach ($deniedArrayFilters as $deniedFilter) {
            $aclWhereEx = null;
            try {
                $selectBuilderFactory->create()
                    ->from(Team::ENTITY_TYPE)
                    ->forUser($avNoReadUser)
                    ->withWherePermissionCheck()
                    ->withSearchParams(
                        SearchParams::create()->withWhere(WhereItem::fromRaw($deniedFilter))
                    )
                    ->build();
            } catch (Forbidden $e) {
                $aclWhereEx = $e;
            }
            $this->assertInstanceOf(
                Forbidden::class,
                $aclWhereEx,
                sprintf('Array filter %s on read=no Team.positionList withWherePermissionCheck() must throw Forbidden.', $deniedFilter['type'])
            );
            $this->assertSame(403, $aclWhereEx->getCode());
        }
    }

    /**
     * Real InnoDB `FULLTEXT` + `Tools\GlobalSearch\Service::find()` regression baselines (`#[NoTransaction]`):
     * - Multi-entity positive hit across `Account`, `Case`, and `Contact` (named entity at index 0 for 10.1.4 compat);
     * - Scope `read=no` (`Case`) exclusion;
     * - Record-level `read=own` isolation across all 3 scopes;
     * - Field-level `read=no` output redaction (`Case.status`) via `prepareEntityForOutput()`.
     *
     * @noinspection PhpUnhandledExceptionInspection
     */
    /** @phpstan-ignore attribute.notFound */
    #[NoTransaction]
    public function testGlobalSearchRealFulltextMultiEntityScopeOwnAndFieldAclOutputBaselines(): void
    {
        $origEntityList = $this->getConfig()->get('globalSearchEntityList');
        $createdIds = [
            'account' => [],
            'case' => [],
            'contact' => [],
            'user' => [],
        ];

        try {
            $this->setConfigParams([
                'globalSearchEntityList' => [
                    Account::ENTITY_TYPE,
                    CaseObj::ENTITY_TYPE,
                    Contact::ENTITY_TYPE,
                ],
            ]);
            $this->getConfig()->update();

            $em = $this->getEntityManager();
            $token = 'QaGsUniqueTok9917';

            $ownUser = $this->createUser('qa-gs-own-reader', [
                Role::FIELD_DATA => [
                    Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_OWN],
                    CaseObj::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_OWN],
                    Contact::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_OWN],
                ],
            ]);
            $createdIds['user'][] = $ownUser->getId();

            $noCaseUser = $this->createUser('qa-gs-no-case', [
                Role::FIELD_DATA => [
                    Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                    CaseObj::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_NO],
                    Contact::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                ],
            ]);
            $createdIds['user'][] = $noCaseUser->getId();

            $statusHiddenUser = $this->createUser('qa-gs-status-hidden', [
                Role::FIELD_DATA => [
                    Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_NO],
                    CaseObj::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_ALL],
                    Contact::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
                Role::FIELD_FIELD_DATA => [
                    CaseObj::ENTITY_TYPE => [
                        'status' => [
                            Table::ACTION_READ => Table::LEVEL_NO,
                            Table::ACTION_EDIT => Table::LEVEL_NO,
                        ],
                    ],
                ],
            ]);
            $createdIds['user'][] = $statusHiddenUser->getId();

            $noAccessUser = $this->createUser('qa-gs-no-access', [
                Role::FIELD_DATA => [
                    Account::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_NO],
                    CaseObj::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_NO],
                    Contact::ENTITY_TYPE => [Table::ACTION_READ => Table::LEVEL_NO],
                ],
            ]);
            $createdIds['user'][] = $noAccessUser->getId();

            $ownAcc = $em->createEntity(Account::ENTITY_TYPE, [
                Field::NAME => $token . ' OwnAcc',
                'assignedUserId' => $ownUser->getId(),
            ]);
            $foreignAcc = $em->createEntity(Account::ENTITY_TYPE, [
                Field::NAME => $token . ' ForeignAcc',
            ]);
            $createdIds['account'][] = $ownAcc->getId();
            $createdIds['account'][] = $foreignAcc->getId();

            $ownCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
                Field::NAME => $token . ' OwnCase',
                'status' => 'Assigned',
                'assignedUserId' => $ownUser->getId(),
            ]);
            $foreignCase = $em->createEntity(CaseObj::ENTITY_TYPE, [
                Field::NAME => $token . ' ForeignCase',
                'status' => 'New',
            ]);
            $createdIds['case'][] = $ownCase->getId();
            $createdIds['case'][] = $foreignCase->getId();

            $ownContact = $em->createEntity(Contact::ENTITY_TYPE, [
                'firstName' => $token,
                'lastName' => 'OwnContact',
                'assignedUserId' => $ownUser->getId(),
            ]);
            $foreignContact = $em->createEntity(Contact::ENTITY_TYPE, [
                'firstName' => $token,
                'lastName' => 'ForeignContact',
            ]);
            $createdIds['contact'][] = $ownContact->getId();
            $createdIds['contact'][] = $foreignContact->getId();

            // 1. Admin positive control: finds all 6 records across Account, Case, Contact.
            /** @var GlobalSearchService $adminGs */
            $adminGs = $this->getInjectableFactory()->create(GlobalSearchService::class);
            $adminRes = $adminGs->find($token, 0, 20);
            $adminFoundIds = [];
            $adminCaseStatuses = [];
            foreach ($adminRes->getCollection() as $e) {
                $adminFoundIds[] = $e->getId();
                if ($e->getEntityType() === CaseObj::ENTITY_TYPE) {
                    $adminCaseStatuses[$e->getId()] = $e->get('status');
                }
            }
            $this->assertEqualsCanonicalizing(
                [
                    $ownAcc->getId(),
                    $foreignAcc->getId(),
                    $ownCase->getId(),
                    $foreignCase->getId(),
                    $ownContact->getId(),
                    $foreignContact->getId(),
                ],
                $adminFoundIds,
                'Admin GlobalSearch must match committed Account, Case (InnoDB FULLTEXT), and Contact rows.'
            );
            $this->assertSame(
                'Assigned',
                $adminCaseStatuses[$ownCase->getId()] ?? null,
                'Admin positive control: GlobalSearch must return Case.status=Assigned when readable.'
            );
            $this->assertSame(
                'New',
                $adminCaseStatuses[$foreignCase->getId()] ?? null,
                'Admin positive control: GlobalSearch must return Case.status=New when readable.'
            );

            // 2. Scope read=no exclusion (Case excluded; Account & Contact returned).
            $this->authenticate('qa-gs-no-case');
            /** @var GlobalSearchService $noCaseGs */
            $noCaseGs = $this->getInjectableFactory()->create(GlobalSearchService::class);
            $noCaseFoundIds = [];
            foreach ($noCaseGs->find($token, 0, 20)->getCollection() as $e) {
                $noCaseFoundIds[] = $e->getId();
            }
            $this->assertEqualsCanonicalizing(
                [$ownAcc->getId(), $foreignAcc->getId(), $ownContact->getId(), $foreignContact->getId()],
                $noCaseFoundIds,
                'Case read=no scope must exclude all Cases from GlobalSearch.'
            );

            // 3. Record-level read=own isolation.
            $this->authenticate('qa-gs-own-reader');
            /** @var GlobalSearchService $ownGs */
            $ownGs = $this->getInjectableFactory()->create(GlobalSearchService::class);
            $ownFoundIds = [];
            foreach ($ownGs->find($token, 0, 20)->getCollection() as $e) {
                $ownFoundIds[] = $e->getId();
            }
            $this->assertEqualsCanonicalizing(
                [$ownAcc->getId(), $ownCase->getId(), $ownContact->getId()],
                $ownFoundIds,
                'read=own user must see only own Account, Case, and Contact in GlobalSearch.'
            );

            // 4. Field-level read=no output redaction (`Case.status` stripped by prepareEntityForOutput).
            $this->authenticate('qa-gs-status-hidden');
            /** @var GlobalSearchService $hiddenStatusGs */
            $hiddenStatusGs = $this->getInjectableFactory()->create(GlobalSearchService::class);
            $hiddenRes = $hiddenStatusGs->find($token, 0, 20)->getCollection();
            $this->assertCount(2, $hiddenRes);
            $hiddenIds = [];
            foreach ($hiddenRes as $caseEntity) {
                $this->assertSame(CaseObj::ENTITY_TYPE, $caseEntity->getEntityType());
                $hiddenIds[] = $caseEntity->getId();
                $this->assertFalse(
                    $caseEntity->has('status'),
                    'GlobalSearch prepareEntityForOutput() must redact Case.status when status read=no.'
                );
            }
            $this->assertEqualsCanonicalizing(
                [$ownCase->getId(), $foreignCase->getId()],
                $hiddenIds,
                'status-hidden user must receive both matching Case IDs with Case.status redacted.'
            );

            // 5. Boundary cases: all-scopes-denied user, non-matching query, and offset/maxSize pagination + Collection::getTotal() lookahead contract.
            $this->authenticate('qa-gs-no-access');
            /** @var GlobalSearchService $noAccessGs */
            $noAccessGs = $this->getInjectableFactory()->create(GlobalSearchService::class);
            $noAccessRes = $noAccessGs->find($token, 0, 20);
            $this->assertCount(
                0,
                $noAccessRes->getCollection(),
                'User with read=no across all GlobalSearch scopes must receive 0 rows without error.'
            );
            $this->assertSame(0, $noAccessRes->getTotal(), 'All-scopes-denied GlobalSearch must report total=0.');

            $this->authenticate();
            /** @var GlobalSearchService $adminPageGs */
            $adminPageGs = $this->getInjectableFactory()->create(GlobalSearchService::class);
            $this->assertCount(
                0,
                $adminPageGs->find('QaGsNoSuchToken999999', 0, 20)->getCollection(),
                'Non-matching GlobalSearch query must return 0 rows.'
            );
            $res1 = $adminPageGs->find($token, 0, 2);
            $res2 = $adminPageGs->find($token, 2, 2);
            $res3 = $adminPageGs->find($token, 4, 2);
            $res4 = $adminPageGs->find($token, 6, 2);
            $page1 = $res1->getCollection();
            $page2 = $res2->getCollection();
            $page3 = $res3->getCollection();
            $page4 = $res4->getCollection();
            $this->assertCount(2, $page1);
            $this->assertCount(2, $page2);
            $this->assertCount(2, $page3);
            $this->assertCount(0, $page4, 'Out-of-range GlobalSearch offset=6 must return 0 rows.');
            $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $res1->getTotal(), 'Page 1 of 6 rows must report TOTAL_HAS_MORE (-1).');
            $this->assertSame(RecordCollection::TOTAL_HAS_MORE, $res2->getTotal(), 'Page 2 of 6 rows must report TOTAL_HAS_MORE (-1).');
            $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $res3->getTotal(), 'Final page 3 of 6 rows must report TOTAL_HAS_NO_MORE (-2).');
            $this->assertSame(RecordCollection::TOTAL_HAS_NO_MORE, $res4->getTotal(), 'Empty out-of-range page 4 must report TOTAL_HAS_NO_MORE (-2).');
            $p1Ids = [];
            foreach ($page1 as $e) {
                $p1Ids[] = $e->getId();
            }
            $p2Ids = [];
            foreach ($page2 as $e) {
                $p2Ids[] = $e->getId();
            }
            $p3Ids = [];
            foreach ($page3 as $e) {
                $p3Ids[] = $e->getId();
            }
            $this->assertSame([], array_values(array_intersect($p1Ids, $p2Ids)), 'Paginated GlobalSearch slices p1/p2 must be disjoint.');
            $this->assertSame([], array_values(array_intersect($p1Ids, $p3Ids)), 'Paginated GlobalSearch slices p1/p3 must be disjoint.');
            $this->assertSame([], array_values(array_intersect($p2Ids, $p3Ids)), 'Paginated GlobalSearch slices p2/p3 must be disjoint.');
            $this->assertEqualsCanonicalizing(
                [
                    $ownAcc->getId(),
                    $foreignAcc->getId(),
                    $ownCase->getId(),
                    $foreignCase->getId(),
                    $ownContact->getId(),
                    $foreignContact->getId(),
                ],
                array_merge($p1Ids, $p2Ids, $p3Ids),
                'Union of GlobalSearch pages 1..3 must equal the exact 6 seeded record IDs.'
            );
            $emptyAdminIds = [];
            foreach ($adminPageGs->find('', 0, 20)->getCollection() as $e) {
                $emptyAdminIds[] = $e->getId();
            }
            $this->assertEqualsCanonicalizing(
                [
                    $ownAcc->getId(),
                    $foreignAcc->getId(),
                    $ownCase->getId(),
                    $foreignCase->getId(),
                    $ownContact->getId(),
                    $foreignContact->getId(),
                ],
                $emptyAdminIds,
                'Empty GlobalSearch query for admin must return all 6 accessible records without SQL/FULLTEXT error.'
            );
            $this->assertCount(
                0,
                $adminPageGs->find('   ', 0, 20)->getCollection(),
                'Whitespace-only GlobalSearch query must return 0 rows without error.'
            );
            $this->authenticate('qa-gs-own-reader');
            /** @var GlobalSearchService $emptyOwnGs */
            $emptyOwnGs = $this->getInjectableFactory()->create(GlobalSearchService::class);
            $emptyOwnIds = [];
            foreach ($emptyOwnGs->find('', 0, 20)->getCollection() as $e) {
                $emptyOwnIds[] = $e->getId();
            }
            $this->assertEqualsCanonicalizing(
                [$ownAcc->getId(), $ownCase->getId(), $ownContact->getId()],
                $emptyOwnIds,
                'Empty GlobalSearch query must still enforce read=own ACL isolation.'
            );
        } finally {
            $this->authenticate();
            $this->setConfigParams(['globalSearchEntityList' => $origEntityList]);
            $this->getConfig()->update();
            $pdo = $this->getEntityManager()->getPDO();
            $roleIdsToDelete = [];
            foreach ($createdIds['user'] as $uid) {
                $selRole = $pdo->prepare('SELECT DISTINCT role_id FROM `role_user` WHERE user_id = :uid');
                $selRole->execute([':uid' => $uid]);
                foreach ($selRole->fetchAll(\PDO::FETCH_COLUMN) as $rid) {
                    if (is_string($rid) && $rid !== '') {
                        $roleIdsToDelete[$rid] = true;
                    }
                }
                $delRu = $pdo->prepare('DELETE FROM `role_user` WHERE user_id = :uid');
                $delRu->execute([':uid' => $uid]);
            }
            foreach (array_keys($roleIdsToDelete) as $rid) {
                $delRole = $pdo->prepare('DELETE FROM `role` WHERE id = :id');
                $delRole->execute([':id' => $rid]);
            }
            foreach (['account', 'case', 'contact', 'user'] as $tbl) {
                foreach ($createdIds[$tbl] as $id) {
                    $stmt = $pdo->prepare("DELETE FROM `$tbl` WHERE id = :id");
                    $stmt->execute([':id' => $id]);
                }
            }
        }
    }

    private function assertForbiddenThrown(callable $callback, string $context = ''): Forbidden
    {
        $caught = null;
        try {
            $callback();
        } catch (Forbidden $e) {
            $caught = $e;
        }
        $msg = $context !== '' ? "Expected Forbidden (403) for {$context}." : 'Expected Forbidden (403) to be thrown.';
        $this->assertInstanceOf(Forbidden::class, $caught, $msg);
        $this->assertSame(403, $caught->getCode(), $msg);

        return $caught;
    }
}
