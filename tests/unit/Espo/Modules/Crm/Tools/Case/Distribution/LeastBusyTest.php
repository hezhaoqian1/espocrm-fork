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
 ************************************************************************/

namespace tests\unit\Espo\Modules\Crm\Tools\Case\Distribution;

use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Tools\Case\Distribution\LeastBusy;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Type\AttributeType;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class LeastBusyTest extends TestCase
{
    private ?EntityManager $sharedUserEm = null;
    private ?OrmHelper $sharedOrmHelper = null;

    public function testEmptyTeamReturnsNullWithoutCaseQueries(): void
    {
        $executed = [];
        $harness = $this->createHarness([], [], ['Closed', 'Rejected'], $executed);

        $result = $harness['dist']->getUser($harness['team']);

        $this->assertNull($result);
        $this->assertSame([], $executed);
    }

    public function testSingleUserTeamReturnsUserDirectlyWithZeroCaseQueriesAndZeroGetEntityById(): void
    {
        $u1 = $this->createUser('u-only');
        $executed = [];
        $harness = $this->createHarness([$u1], [], ['Closed', 'Rejected'], $executed);

        $result = $harness['dist']->getUser($harness['team']);

        $this->assertSame($u1, $result);
        $this->assertSame([], $executed);
    }

    public function testUsesSingleGroupByQueryPreservesTieBreakOrderNumericIdsAndCiCollation(): void
    {
        // Ordered by id: '0' (2), '0123' (0 -> missing from GROUP BY), '123' (0 -> tied with '0123'), 'uUpper' (1)
        $u0 = $this->createUser('0');
        $u0123 = $this->createUser('0123');
        $u123 = $this->createUser('123');
        $uCase = $this->createUser('uUpper');

        $executed = [];
        $harness = $this->createHarness(
            users: [$u0, $u0123, $u123, $uCase],
            groupByRowsByChunk: [
                [
                    ['assignedUserId' => '0', 'count' => '2'],
                    ['assignedUserId' => 'uupper', 'count' => '1'], // MariaDB CI case difference
                ],
            ],
            notActualStatuses: ['Closed', 'Rejected', 'Duplicate'],
            executedQueries: $executed,
        );

        $result = $harness['dist']->getUser($harness['team'], 'Support');

        // '0123' has 0 cases (first in order among 0-case users, distinct from '123' and '0').
        $this->assertSame($u0123, $result);
        $this->assertCount(1, $executed);
        $this->assertInstanceOf(Select::class, $executed[0]);

        // Verify MariaDB & PostgreSQL SQL composition.
        $mysqlSql = $this->createMysqlComposer()->compose($executed[0]);
        $pgsqlSql = $this->createPostgresqlComposer()->compose($executed[0]);

        $this->assertStringContainsString('GROUP BY case.assigned_user_id', $mysqlSql);
        $this->assertStringContainsString('COUNT(case.id) AS `count`', $mysqlSql);
        $this->assertStringContainsString("case.assigned_user_id IN ('0','0123','123','uUpper')", $mysqlSql);
        $this->assertStringContainsString("case.status NOT IN ('Closed','Rejected','Duplicate')", $mysqlSql);
        $this->assertStringContainsString('case.deleted = 0', $mysqlSql);

        $this->assertStringContainsString('GROUP BY "case"."assigned_user_id"', $pgsqlSql);
        $this->assertStringContainsString('COUNT("case"."id") AS "count"', $pgsqlSql);
        $this->assertStringContainsString('"case"."deleted" = false', $pgsqlSql);

        // Also test when everyone has >=1 case and 'uUpper' has the minimum (matched via CI case-folding 'uupper' => 1).
        $executed2 = [];
        $harness2 = $this->createHarness(
            users: [$u0, $uCase],
            groupByRowsByChunk: [
                [
                    ['assignedUserId' => '0', 'count' => '5'],
                    ['assignedUserId' => 'uupper', 'count' => '1'],
                ],
            ],
            notActualStatuses: ['Closed'],
            executedQueries: $executed2,
        );

        $this->assertSame($uCase, $harness2['dist']->getUser($harness2['team']));
        $this->assertCount(1, $executed2);
    }

    public function testChunksOver500UsersAndSelectsMinimumAcrossChunks(): void
    {
        $users = [];
        $chunk1Rows = [];
        $chunk2Rows = [];

        for ($i = 0; $i < 505; $i++) {
            $id = sprintf('u-%04d', $i);
            $users[] = $this->createUser($id);

            $count = $i === 502 ? 1 : 10;

            if ($i < 500) {
                $chunk1Rows[] = ['assignedUserId' => $id, 'count' => (string) $count];
            } else {
                $chunk2Rows[] = ['assignedUserId' => $id, 'count' => (string) $count];
            }
        }

        $executed = [];
        $harness = $this->createHarness($users, [$chunk1Rows, $chunk2Rows], ['Closed'], $executed);

        $result = $harness['dist']->getUser($harness['team']);

        $this->assertSame($users[502], $result);
        $this->assertCount(2, $executed);
        $this->assertCount(500, $executed[0]->getRaw()['whereClause']['assignedUserId']);
        $this->assertCount(5, $executed[1]->getRaw()['whereClause']['assignedUserId']);
    }

    public function testHandlesPadSpaceAiUcaAmbiguousCollationFallbackAndEmptyStatuses(): void
    {
        // 1. MariaDB PAD-SPACE ('u1 ' matching 'u1') resolved on 1-query fast path without dropping count.
        $u1 = $this->createUser('u1');
        $u2 = $this->createUser('u2');
        $execPad = [];
        $hPad = $this->createHarness(
            users: [$u1, $u2],
            groupByRowsByChunk: [
                [
                    ['assignedUserId' => 'u1 ', 'count' => '10'],
                    ['assignedUserId' => 'u2', 'count' => '2'],
                ],
            ],
            notActualStatuses: ['Closed'],
            executedQueries: $execPad,
        );
        $this->assertSame($u2, $hPad['dist']->getUser($hPad['team']));
        $this->assertCount(1, $execPad);

        // 2. MariaDB AI/UCA unmatched representative ('jose' for user 'josé') triggers per-chunk exact DB fallback!
        $uJose = $this->createUser('josé');
        $uFree = $this->createUser('free-agent');
        $execAi = [];
        $hAi = $this->createHarness(
            users: [$uJose, $uFree],
            groupByRowsByChunk: [
                // 0: GROUP BY returns 'jose' (unmatched!) and 'free-agent'
                [
                    ['assignedUserId' => 'jose', 'count' => '15'],
                    ['assignedUserId' => 'free-agent', 'count' => '3'],
                ],
                // 1: fallback exact count for 'josé' -> 15
                [['count' => '15']],
                // 2: fallback exact count for 'free-agent' -> 3
                [['count' => '3']],
            ],
            notActualStatuses: ['Closed'],
            executedQueries: $execAi,
        );
        $this->assertSame($uFree, $hAi['dist']->getUser($hAi['team']));
        $this->assertCount(3, $execAi);

        // 3. Ambiguous non-exact folded collision ('u1' & 'U1' in same chunk, returned 'u1 ') triggers fallback!
        $uLower = $this->createUser('u1');
        $uUpper = $this->createUser('U1');
        $execAmb = [];
        $hAmb = $this->createHarness(
            users: [$uLower, $uUpper],
            groupByRowsByChunk: [
                // 0: GROUP BY returns 'u1 ' (non-exact, 2 folded candidates ['u1', 'U1']) -> fallback!
                [
                    ['assignedUserId' => 'u1 ', 'count' => '8'],
                ],
                // 1: fallback exact count for 'u1' -> 8
                [['count' => '8']],
                // 2: fallback exact count for 'U1' -> 1
                [['count' => '1']],
            ],
            notActualStatuses: ['Closed'],
            executedQueries: $execAmb,
        );
        $this->assertSame($uUpper, $hAmb['dist']->getUser($hAmb['team']));
        $this->assertCount(3, $execAmb);

        // 4. Empty $notActualStatusList = [] compiles cleanly on both MySQL (AND 1) and PostgreSQL (AND true).
        $execEmpty = [];
        $hEmpty = $this->createHarness(
            users: [$u1, $u2],
            groupByRowsByChunk: [
                [
                    ['assignedUserId' => 'u1', 'count' => '4'],
                    ['assignedUserId' => 'u2', 'count' => '1'],
                ],
            ],
            notActualStatuses: [],
            executedQueries: $execEmpty,
        );
        $this->assertSame($u2, $hEmpty['dist']->getUser($hEmpty['team']));
        $this->assertCount(1, $execEmpty);
        $this->assertInstanceOf(Select::class, $execEmpty[0]);
        $mysqlEmptySql = $this->createMysqlComposer()->compose($execEmpty[0]);
        $pgsqlEmptySql = $this->createPostgresqlComposer()->compose($execEmpty[0]);
        $this->assertStringContainsString('AND 1', $mysqlEmptySql);
        $this->assertStringContainsString('AND true', $pgsqlEmptySql);
    }

    /**
     * @param list<User> $users
     * @param list<list<array<string, mixed>>> $groupByRowsByChunk
     * @param string[] $notActualStatuses
     * @param list<Query> $executedQueries
     * @return array{dist: LeastBusy, team: Team}
     */
    private function createHarness(
        array $users,
        array $groupByRowsByChunk,
        array $notActualStatuses,
        array &$executedQueries,
    ): array {
        $team = new Team(Team::ENTITY_TYPE, ['attributes' => ['id' => ['type' => AttributeType::ID]]]);
        $team->set('id', 'team-1');

        $relSelectBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $relSelectBuilder->method('where')->willReturnSelf();
        $relSelectBuilder->method('order')->with('id')->willReturnSelf();
        $relSelectBuilder->method('find')->willReturn(new EntityCollection($users, User::ENTITY_TYPE));

        $relation = $this->createMock(RDBRelation::class);
        $relation->method('where')->willReturn($relSelectBuilder);

        $teamRepo = $this->createMock(RDBRepository::class);
        $teamRepo->method('getRelation')->with($team, 'users')->willReturn($relation);

        $caseRepo = $this->createMock(RDBRepository::class);
        $caseRepo->expects($this->never())->method('where');

        $chunkIndex = 0;
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use (&$executedQueries, &$chunkIndex, $groupByRowsByChunk): PDOStatement {
                $executedQueries[] = $query;
                $rows = $groupByRowsByChunk[$chunkIndex++] ?? [];

                $sth = $this->createMock(PDOStatement::class);
                $rowIdx = 0;
                $sth->method('fetch')->willReturnCallback(
                    static function () use ($rows, &$rowIdx): array|false {
                        return $rows[$rowIdx++] ?? false;
                    }
                );

                return $sth;
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->willReturnCallback(
            static fn (string $type): RDBRepository => match ($type) {
                Team::ENTITY_TYPE => $teamRepo,
                CaseObj::ENTITY_TYPE => $caseRepo,
                default => throw new \RuntimeException("Unexpected repo $type"),
            }
        );
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with(['entityDefs', 'Case', 'fields', 'status', 'notActualOptions'])->willReturn($notActualStatuses);

        return [
            'dist' => new LeastBusy($entityManager, $metadata),
            'team' => $team,
        ];
    }

    private function createUser(string $id): User
    {
        $this->sharedUserEm ??= $this->createMock(EntityManager::class);
        $this->sharedOrmHelper ??= $this->createMock(OrmHelper::class);

        $user = new User(
            User::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'isActive' => ['type' => AttributeType::BOOL],
                ],
            ],
            $this->sharedUserEm,
            $this->sharedOrmHelper,
        );
        $user->set('id', $id);
        $user->set('isActive', true);

        return $user;
    }

    private function createOrmMetadata(): OrmMetadata
    {
        $provider = $this->createMock(MetadataDataProvider::class);
        $provider->method('get')->willReturn([
            CaseObj::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
                    'status' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [],
            ],
        ]);

        return new OrmMetadata($provider);
    }

    private function createMysqlComposer(): MysqlQueryComposer
    {
        $meta = $this->createOrmMetadata();

        return new MysqlQueryComposer($this->createMockPdo(), $this->createEntityFactory($meta), $meta);
    }

    private function createPostgresqlComposer(): PostgresqlQueryComposer
    {
        $meta = $this->createOrmMetadata();

        return new PostgresqlQueryComposer($this->createMockPdo(), $this->createEntityFactory($meta), $meta);
    }

    private function createMockPdo(): PDO
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            static fn (string $v): string => "'" . str_replace("'", "''", $v) . "'"
        );

        return $pdo;
    }

    private function createEntityFactory(OrmMetadata $meta): EntityFactory
    {
        $factory = $this->createMock(EntityFactory::class);
        $factory->method('create')->willReturnCallback(
            static fn (string $type): Entity => new BaseEntity($type, $meta->get($type) ?? ['attributes' => []])
        );

        return $factory;
    }
}
