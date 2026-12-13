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

namespace tests\unit\Espo\Classes\MassAction\Email;

use Espo\Classes\MassAction\Email\MoveToFolder;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\MassAction\Data;
use Espo\Core\MassAction\Params;
use Espo\Core\MassAction\QueryBuilder;
use Espo\Entities\Email;
use Espo\Entities\EmailFolder;
use Espo\Entities\GroupEmailFolder;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Collection;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Email\Folder;
use Espo\Tools\Email\InboxService;
use IteratorAggregate;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Traversable;

class MoveToFolderTest extends TestCase
{
    /**
     * Creates a lazy streaming collection that tracks how many Email records
     * have been yielded so far, proving bounded streaming without full buffering.
     *
     * @param list<string> $idList
     * @return Collection<Email>
     */
    private function createStreamingEmailCollection(array $idList, int &$yieldedCount): Collection
    {
        $factory = function (string $id): Email {
            $email = $this->createMock(Email::class);
            $email->method('getId')->willReturn($id);

            return $email;
        };

        /**
         * @implements Collection<Email>
         * @implements IteratorAggregate<int, Email>
         */
        return new class ($idList, $yieldedCount, $factory) implements Collection, IteratorAggregate {
            /**
             * @param list<string> $idList
             * @param callable(string): Email $factory
             */
            public function __construct(
                private array $idList,
                private int &$yieldedCount,
                private $factory,
            ) {}

            /**
             * @return Traversable<int, Email>
             */
            public function getIterator(): Traversable
            {
                foreach ($this->idList as $id) {
                    $this->yieldedCount++;

                    yield ($this->factory)($id);
                }
            }

            /**
             * @return stdClass[]
             */
            public function getValueMapList(): array
            {
                return [];
            }
        };
    }

    /**
     * @param Collection<Email> $emailCollection
     * @return array{
     *   entityManager: EntityManager,
     *   queryBuilder: QueryBuilder,
     *   user: User,
     *   state: array{
     *     emailFolderWhere: array<int, mixed>,
     *     groupFolderWhere: array<int, mixed>,
     *     usedSth: bool,
     *     selectedColumns: mixed,
     *   }
     * }
     */
    private function createDependencies(
        Collection $emailCollection,
        ?EmailFolder $personalFolder = null,
        ?GroupEmailFolder $groupFolder = null,
        ?string $userId = 'user-1',
    ): array {
        $state = [
            'emailFolderWhere' => [],
            'groupFolderWhere' => [],
            'usedSth' => false,
            'selectedColumns' => null,
        ];

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($userId ?? 'user-1');

        $selectQuery = OrmSelectBuilder::create()->from(Email::ENTITY_TYPE)->build();

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('build')->willReturn($selectQuery);

        // EmailFolder repo
        $emailFolderSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $emailFolderSelectBuilder->method('findOne')->willReturn($personalFolder);

        $emailFolderRepo = $this->createMock(RDBRepository::class);
        $emailFolderRepo->method('where')->willReturnCallback(
            static function (mixed $where) use (&$state, $emailFolderSelectBuilder): RDBSelectBuilder {
                $state['emailFolderWhere'][] = $where;

                return $emailFolderSelectBuilder;
            }
        );

        // GroupEmailFolder repo
        $groupFolderSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $groupFolderSelectBuilder->method('findOne')->willReturn($groupFolder);

        $groupFolderRepo = $this->createMock(RDBRepository::class);
        $groupFolderRepo->method('where')->willReturnCallback(
            static function (mixed $where) use (&$state, $groupFolderSelectBuilder): RDBSelectBuilder {
                $state['groupFolderWhere'][] = $where;

                return $groupFolderSelectBuilder;
            }
        );

        // Email repo
        $emailSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $emailSelectBuilder->method('sth')->willReturnCallback(
            static function () use (&$state, $emailSelectBuilder): RDBSelectBuilder {
                $state['usedSth'] = true;

                return $emailSelectBuilder;
            }
        );
        $emailSelectBuilder->method('select')->willReturnCallback(
            static function (mixed $select) use (&$state, $emailSelectBuilder): RDBSelectBuilder {
                $state['selectedColumns'] = $select;

                return $emailSelectBuilder;
            }
        );
        $emailSelectBuilder->method('find')->willReturn($emailCollection);

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('clone')->with($selectQuery)->willReturn($emailSelectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->willReturnCallback(
            static function (string $className) use ($emailFolderRepo, $groupFolderRepo, $emailRepo): RDBRepository {
                return match ($className) {
                    EmailFolder::class => $emailFolderRepo,
                    GroupEmailFolder::class => $groupFolderRepo,
                    Email::class => $emailRepo,
                    default => throw new RuntimeException("Unexpected repo class: $className"),
                };
            }
        );

        return [
            'entityManager' => $entityManager,
            'queryBuilder' => $queryBuilder,
            'user' => $user,
            'state' => &$state,
        ];
    }

    public function testStreamsInBoundedChunksOf500AndSumsReturnedCounts(): void
    {
        $ids = [];
        for ($i = 1; $i <= 1205; $i++) {
            $ids[] = 'e-' . $i;
        }

        $yieldedCount = 0;
        $collection = $this->createStreamingEmailCollection($ids, $yieldedCount);
        $deps = $this->createDependencies($collection);

        $capturedCalls = [];
        $returnCounts = [498, 500, 200];
        $callIndex = 0;

        $service = $this->createMock(InboxService::class);
        $service->expects($this->never())->method('moveToFolder');
        $service->expects($this->exactly(3))
            ->method('moveToFolderIdListWithCount')
            ->willReturnCallback(
                static function (array $idList, ?string $folderId, ?string $userId) use (
                    &$capturedCalls,
                    &$yieldedCount,
                    &$callIndex,
                    $returnCounts,
                ): int {
                    $capturedCalls[] = [
                        'count' => count($idList),
                        'first' => $idList[0] ?? null,
                        'last' => $idList[count($idList) - 1] ?? null,
                        'folderId' => $folderId,
                        'userId' => $userId,
                        'yieldedAtCall' => $yieldedCount,
                    ];

                    return $returnCounts[$callIndex++];
                }
            );

        $action = new MoveToFolder(
            $deps['queryBuilder'],
            $deps['entityManager'],
            $service,
            $deps['user'],
        );

        $result = $action->process(
            Params::createWithIds(Email::ENTITY_TYPE, ['e-1']),
            Data::fromRaw((object) ['folderId' => Folder::INBOX]),
        );

        $this->assertSame(1198, $result->getCount());
        $this->assertTrue($deps['state']['usedSth']);
        $this->assertSame([Attribute::ID], $deps['state']['selectedColumns']);
        $this->assertSame([], $deps['state']['emailFolderWhere']);
        $this->assertSame([], $deps['state']['groupFolderWhere']);

        // Proves true bounded streaming: chunk 1 flushed at yielded=500, chunk 2 at 1000, tail at 1205.
        $this->assertSame([
            [
                'count' => 500,
                'first' => 'e-1',
                'last' => 'e-500',
                'folderId' => Folder::INBOX,
                'userId' => 'user-1',
                'yieldedAtCall' => 500,
            ],
            [
                'count' => 500,
                'first' => 'e-501',
                'last' => 'e-1000',
                'folderId' => Folder::INBOX,
                'userId' => 'user-1',
                'yieldedAtCall' => 1000,
            ],
            [
                'count' => 205,
                'first' => 'e-1001',
                'last' => 'e-1205',
                'folderId' => Folder::INBOX,
                'userId' => 'user-1',
                'yieldedAtCall' => 1205,
            ],
        ], $capturedCalls);
    }

    public function testExactChunkBoundaryFlushesOnceWithNoEmptyTailCall(): void
    {
        $ids = [];
        for ($i = 1; $i <= 500; $i++) {
            $ids[] = 'e-' . $i;
        }

        $yieldedCount = 0;
        $collection = $this->createStreamingEmailCollection($ids, $yieldedCount);
        $deps = $this->createDependencies($collection);

        $service = $this->createMock(InboxService::class);
        $service->expects($this->never())->method('moveToFolder');
        $service->expects($this->once())
            ->method('moveToFolderIdListWithCount')
            ->with($ids, Folder::ARCHIVE, 'user-1')
            ->willReturn(495);

        $action = new MoveToFolder(
            $deps['queryBuilder'],
            $deps['entityManager'],
            $service,
            $deps['user'],
        );

        $result = $action->process(
            Params::createWithIds(Email::ENTITY_TYPE, ['e-1']),
            Data::fromRaw((object) ['folderId' => Folder::ARCHIVE]),
        );

        $this->assertSame(495, $result->getCount());
        $this->assertSame([], $deps['state']['emailFolderWhere']);
        $this->assertSame([], $deps['state']['groupFolderWhere']);
    }

    public function testEmptyCollectionMakesZeroServiceCallsAndReturnsZero(): void
    {
        $yieldedCount = 0;
        $collection = $this->createStreamingEmailCollection([], $yieldedCount);
        $deps = $this->createDependencies($collection);

        $service = $this->createMock(InboxService::class);
        $service->expects($this->never())->method('moveToFolder');
        $service->expects($this->never())->method('moveToFolderIdListWithCount');

        $action = new MoveToFolder(
            $deps['queryBuilder'],
            $deps['entityManager'],
            $service,
            $deps['user'],
        );

        $result = $action->process(
            Params::createWithIds(Email::ENTITY_TYPE, []),
            Data::fromRaw((object) ['folderId' => Folder::INBOX]),
        );

        $this->assertSame(0, $result->getCount());
    }

    public function testPersonalAndGroupFolderValidationPassesAndPreservesLookupCriteria(): void
    {
        // Personal folder
        $yieldedPersonal = 0;
        $personalFolder = $this->createMock(EmailFolder::class);
        $personalDeps = $this->createDependencies(
            $this->createStreamingEmailCollection(['e-1', 'e-2'], $yieldedPersonal),
            personalFolder: $personalFolder,
        );

        $personalService = $this->createMock(InboxService::class);
        $personalService->expects($this->once())
            ->method('moveToFolderIdListWithCount')
            ->with(['e-1', 'e-2'], 'pf-42', 'user-1')
            ->willReturn(2);

        $personalAction = new MoveToFolder(
            $personalDeps['queryBuilder'],
            $personalDeps['entityManager'],
            $personalService,
            $personalDeps['user'],
        );
        $personalAcl = $this->createMock(Acl::class);
        $personalAcl->method('checkScope')->with(EmailFolder::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $personalAcl->method('checkEntityRead')->with($personalFolder)->willReturn(true);
        $personalAction->setAcl($personalAcl);

        $personalResult = $personalAction->process(
            Params::createWithIds(Email::ENTITY_TYPE, ['e-1', 'e-2']),
            Data::fromRaw((object) ['folderId' => 'pf-42']),
        );

        $this->assertSame(2, $personalResult->getCount());
        $this->assertSame(
            [['assignedUserId' => 'user-1', 'id' => 'pf-42']],
            $personalDeps['state']['emailFolderWhere'],
        );
        $this->assertSame([], $personalDeps['state']['groupFolderWhere']);

        // Group folder
        $yieldedGroup = 0;
        $groupFolder = $this->createMock(GroupEmailFolder::class);
        $groupDeps = $this->createDependencies(
            $this->createStreamingEmailCollection(['e-3'], $yieldedGroup),
            groupFolder: $groupFolder,
        );

        $groupService = $this->createMock(InboxService::class);
        $groupService->expects($this->once())
            ->method('moveToFolderIdListWithCount')
            ->with(['e-3'], 'group:gf-9', 'user-1')
            ->willReturn(1);

        $groupAction = new MoveToFolder(
            $groupDeps['queryBuilder'],
            $groupDeps['entityManager'],
            $groupService,
            $groupDeps['user'],
        );
        $groupAcl = $this->createMock(Acl::class);
        $groupAcl->method('checkScope')->with(GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $groupAcl->method('checkEntityRead')->with($groupFolder)->willReturn(true);
        $groupAction->setAcl($groupAcl);

        $groupResult = $groupAction->process(
            Params::createWithIds(Email::ENTITY_TYPE, ['e-3']),
            Data::fromRaw((object) ['folderId' => 'group:gf-9']),
        );

        $this->assertSame(1, $groupResult->getCount());
        $this->assertSame([], $groupDeps['state']['emailFolderWhere']);
        $this->assertSame(
            [[Attribute::ID => 'gf-9']],
            $groupDeps['state']['groupFolderWhere'],
        );
    }

    public function testThrowsBadRequestWhenFolderIdIsMissingOrNotString(): void
    {
        $yielded = 0;
        $deps = $this->createDependencies($this->createStreamingEmailCollection(['e-1'], $yielded));

        $service = $this->createMock(InboxService::class);
        $service->expects($this->never())->method('moveToFolderIdListWithCount');

        $action = new MoveToFolder(
            $deps['queryBuilder'],
            $deps['entityManager'],
            $service,
            $deps['user'],
        );

        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('No folder ID.');

        $action->process(
            Params::createWithIds(Email::ENTITY_TYPE, ['e-1']),
            Data::fromRaw((object) []),
        );
    }

    public function testThrowsForbiddenWhenPersonalFolderNotFound(): void
    {
        $yielded = 0;
        $deps = $this->createDependencies(
            $this->createStreamingEmailCollection(['e-1'], $yielded),
            personalFolder: null,
        );

        $service = $this->createMock(InboxService::class);
        $service->expects($this->never())->method('moveToFolderIdListWithCount');

        $action = new MoveToFolder(
            $deps['queryBuilder'],
            $deps['entityManager'],
            $service,
            $deps['user'],
        );
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(EmailFolder::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $action->setAcl($acl);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Folder not found.');

        $action->process(
            Params::createWithIds(Email::ENTITY_TYPE, ['e-1']),
            Data::fromRaw((object) ['folderId' => 'pf-missing']),
        );
    }

    public function testThrowsForbiddenWhenGroupFolderNotFound(): void
    {
        $yielded = 0;
        $deps = $this->createDependencies(
            $this->createStreamingEmailCollection(['e-1'], $yielded),
            groupFolder: null,
        );

        $service = $this->createMock(InboxService::class);
        $service->expects($this->never())->method('moveToFolderIdListWithCount');

        $action = new MoveToFolder(
            $deps['queryBuilder'],
            $deps['entityManager'],
            $service,
            $deps['user'],
        );
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $action->setAcl($acl);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Group folder not found.');

        $action->process(
            Params::createWithIds(Email::ENTITY_TYPE, ['e-1']),
            Data::fromRaw((object) ['folderId' => 'group:gf-missing']),
        );
    }

    public function testPropagatesQueryBuilderBadRequestOrForbiddenDirectly(): void
    {
        $yielded = 0;
        $deps = $this->createDependencies($this->createStreamingEmailCollection([], $yielded));

        $failingQueryBuilder = $this->createMock(QueryBuilder::class);
        $failingQueryBuilder->method('build')->willThrowException(new Forbidden('No access to query.'));

        $service = $this->createMock(InboxService::class);
        $service->expects($this->never())->method('moveToFolderIdListWithCount');

        $action = new MoveToFolder(
            $failingQueryBuilder,
            $deps['entityManager'],
            $service,
            $deps['user'],
        );

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('No access to query.');

        $action->process(
            Params::createWithIds(Email::ENTITY_TYPE, ['e-1']),
            Data::fromRaw((object) ['folderId' => Folder::INBOX]),
        );
    }

    /**
     * @return array{MysqlQueryComposer, PostgresqlQueryComposer}
     */
    private function createEmailQueryComposers(): array
    {
        $rawDefs = [
            Email::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'dateSent' => ['type' => Entity::DATETIME],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                ],
            ],
        ];

        $dataProvider = $this->createMock(MetadataDataProvider::class);
        $dataProvider->method('get')->willReturn($rawDefs);

        $ormMetadata = new OrmMetadata($dataProvider);

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            static fn (string $type): Entity => new BaseEntity($type, $rawDefs[$type] ?? [])
        );

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            static fn (string $value): string => "'" . str_replace("'", "''", $value) . "'"
        );

        return [
            new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata),
            new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata),
        ];
    }

    /**
     * Executes MoveToFolder::process() against a real cloned OrmSelectBuilder spy so the exact
     * resulting ORM Select query can be asserted and compiled by MySQL & PostgreSQL composers.
     *
     * @return array{
     *   executedQuery: Select,
     *   orderCalls: list<mixed>,
     *   selectCalls: list<mixed>,
     *   usedSth: bool,
     * }
     */
    private function executeProcessCapturingQuery(Select $inputQuery): array
    {
        $realBuilder = OrmSelectBuilder::create()->clone($inputQuery);
        $orderCalls = [];
        $selectCalls = [];
        $usedSth = false;
        $executedQuery = null;

        $yielded = 0;
        $collection = $this->createStreamingEmailCollection([], $yielded);

        $emailSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $emailSelectBuilder->method('order')->willReturnCallback(
            static function (mixed $order) use (&$realBuilder, &$orderCalls, $emailSelectBuilder): RDBSelectBuilder {
                $orderCalls[] = $order;
                /** @var array<int, mixed>|string $order */
                $realBuilder->order($order);

                return $emailSelectBuilder;
            }
        );
        $emailSelectBuilder->method('select')->willReturnCallback(
            static function (mixed $select) use (&$realBuilder, &$selectCalls, $emailSelectBuilder): RDBSelectBuilder {
                $selectCalls[] = $select;
                /** @var array<int, string>|string $select */
                $realBuilder->select($select);

                return $emailSelectBuilder;
            }
        );
        $emailSelectBuilder->method('sth')->willReturnCallback(
            static function () use (&$usedSth, $emailSelectBuilder): RDBSelectBuilder {
                $usedSth = true;

                return $emailSelectBuilder;
            }
        );
        $emailSelectBuilder->method('find')->willReturnCallback(
            static function () use (&$realBuilder, &$executedQuery, $collection): Collection {
                $executedQuery = $realBuilder->build();

                return $collection;
            }
        );

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->expects($this->once())
            ->method('clone')
            ->with($inputQuery)
            ->willReturn($emailSelectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->once())
            ->method('getRDBRepositoryByClass')
            ->with(Email::class)
            ->willReturn($emailRepo);

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->expects($this->once())->method('build')->willReturn($inputQuery);

        $service = $this->createMock(InboxService::class);
        $service->expects($this->never())->method('moveToFolderIdListWithCount');

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $action = new MoveToFolder($queryBuilder, $entityManager, $service, $user);
        $action->process(
            Params::createWithIds(Email::ENTITY_TYPE, []),
            Data::fromRaw((object) ['folderId' => Folder::INBOX]),
        );

        $this->assertInstanceOf(Select::class, $executedQuery);

        return [
            'executedQuery' => $executedQuery,
            'orderCalls' => $orderCalls,
            'selectCalls' => $selectCalls,
            'usedSth' => $usedSth,
        ];
    }

    public function testUnboundedDistinctOrderedQueryClearsOrderAndNarrowsSelectOnMysqlAndPostgresql(): void
    {
        $query = OrmSelectBuilder::create()
            ->from(Email::ENTITY_TYPE)
            ->distinct()
            ->order('dateSent', Order::DESC)
            ->build();

        $captured = $this->executeProcessCapturingQuery($query);

        $this->assertTrue($captured['usedSth']);
        $this->assertSame([[]], $captured['orderCalls']);
        $this->assertSame([[Attribute::ID]], $captured['selectCalls']);

        [$mysql, $pgsql] = $this->createEmailQueryComposers();
        $mysqlSql = $mysql->compose($captured['executedQuery']);
        $pgsqlSql = $pgsql->compose($captured['executedQuery']);

        $this->assertStringContainsString('SELECT DISTINCT email.id AS `id` FROM `email`', $mysqlSql);
        $this->assertStringNotContainsString('ORDER BY', $mysqlSql);
        $this->assertStringNotContainsString('date_sent', $mysqlSql);

        $this->assertStringContainsString('SELECT DISTINCT "email"."id" AS "id" FROM "email"', $pgsqlSql);
        $this->assertStringNotContainsString('ORDER BY', $pgsqlSql);
        $this->assertStringNotContainsString('date_sent', $pgsqlSql);
    }

    public function testBoundedDistinctOrderedQueryPreservesOrderAndSkipsSelectNarrowingOnMysqlAndPostgresql(): void
    {
        $boundedCases = [
            'offset_and_limit' => OrmSelectBuilder::create()
                ->from(Email::ENTITY_TYPE)
                ->distinct()
                ->order('dateSent', Order::DESC)
                ->limit(0, 10)
                ->build(),
            'limit_zero' => OrmSelectBuilder::create()
                ->from(Email::ENTITY_TYPE)
                ->distinct()
                ->order('dateSent', Order::DESC)
                ->limit(null, 0)
                ->build(),
            'offset_only' => OrmSelectBuilder::create()
                ->from(Email::ENTITY_TYPE)
                ->distinct()
                ->order('dateSent', Order::DESC)
                ->limit(5, null)
                ->build(),
        ];

        [$mysql, $pgsql] = $this->createEmailQueryComposers();

        foreach ($boundedCases as $label => $query) {
            $captured = $this->executeProcessCapturingQuery($query);

            $this->assertTrue($captured['usedSth'], "Case {$label}: must use sth().");
            $this->assertSame([], $captured['orderCalls'], "Case {$label}: bounded query must not clear ORDER BY.");
            $this->assertSame([], $captured['selectCalls'], "Case {$label}: bounded DISTINCT+ORDER BY must not narrow select([id]).");

            $mysqlSql = $mysql->compose($captured['executedQuery']);
            $pgsqlSql = $pgsql->compose($captured['executedQuery']);

            $this->assertStringContainsString('SELECT DISTINCT', $mysqlSql, "Case {$label} MySQL");
            $this->assertStringContainsString('email.id AS `id`', $mysqlSql, "Case {$label} MySQL");
            $this->assertStringContainsString('email.date_sent AS `dateSent`', $mysqlSql, "Case {$label} MySQL");
            $this->assertStringContainsString('ORDER BY email.date_sent DESC', $mysqlSql, "Case {$label} MySQL");

            $this->assertStringContainsString('SELECT DISTINCT', $pgsqlSql, "Case {$label} PG");
            $this->assertStringContainsString('"email"."id" AS "id"', $pgsqlSql, "Case {$label} PG");
            $this->assertStringContainsString('"email"."date_sent" AS "dateSent"', $pgsqlSql, "Case {$label} PG");
            $this->assertStringContainsString('ORDER BY "email"."date_sent" DESC', $pgsqlSql, "Case {$label} PG");
        }
    }

    public function testBoundedNonDistinctOrderedQueryKeepsOrderAndStillNarrowsSelectOnMysqlAndPostgresql(): void
    {
        $query = OrmSelectBuilder::create()
            ->from(Email::ENTITY_TYPE)
            ->order('dateSent', Order::DESC)
            ->limit(0, 10)
            ->build();

        $captured = $this->executeProcessCapturingQuery($query);

        $this->assertTrue($captured['usedSth']);
        $this->assertSame([], $captured['orderCalls']);
        $this->assertSame([[Attribute::ID]], $captured['selectCalls']);

        [$mysql, $pgsql] = $this->createEmailQueryComposers();
        $mysqlSql = $mysql->compose($captured['executedQuery']);
        $pgsqlSql = $pgsql->compose($captured['executedQuery']);

        $this->assertStringNotContainsString('SELECT DISTINCT', $mysqlSql);
        $this->assertStringContainsString('SELECT email.id AS `id` FROM `email`', $mysqlSql);
        $this->assertStringContainsString('ORDER BY email.date_sent DESC', $mysqlSql);
        $this->assertStringContainsString('LIMIT 0, 10', $mysqlSql);

        $this->assertStringNotContainsString('SELECT DISTINCT', $pgsqlSql);
        $this->assertStringContainsString('SELECT "email"."id" AS "id" FROM "email"', $pgsqlSql);
        $this->assertStringContainsString('ORDER BY "email"."date_sent" DESC', $pgsqlSql);
        $this->assertStringContainsString('LIMIT 10 OFFSET 0', $pgsqlSql);
    }
}
