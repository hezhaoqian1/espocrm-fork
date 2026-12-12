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

namespace tests\unit\Espo\Modules\Crm\Business\Distribution\Lead;

use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Business\Distribution\Lead\LeastBusy;
use Espo\Modules\Crm\Entities\Lead;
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

    public function testEmptyAndSingleUserTeamSkipLeadCountQueries(): void
    {
        $executedEmpty = [];
        $hEmpty = $this->createHarness([], [], $executedEmpty);
        $this->assertNull($hEmpty['dist']->getUser($hEmpty['team']));
        $this->assertSame([], $executedEmpty);

        $u1 = $this->createUser('u-solo');
        $executedSolo = [];
        $hSolo = $this->createHarness([$u1], [], $executedSolo);
        $this->assertSame($u1, $hSolo['dist']->getUser($hSolo['team']));
        $this->assertSame([], $executedSolo);
    }

    public function testUsesSingleGroupByQueryPreservesNumericIdsTieOrderAndSqlParity(): void
    {
        $u0 = $this->createUser('0');
        $u0123 = $this->createUser('0123');
        $u123 = $this->createUser('123');
        $uCase = $this->createUser('AgentA');

        $executed = [];
        $harness = $this->createHarness(
            users: [$u0, $u0123, $u123, $uCase],
            groupByRowsByChunk: [
                [
                    ['assignedUserId' => '0', 'count' => '4'],
                    ['assignedUserId' => '0123', 'count' => '3'],
                    ['assignedUserId' => '123', 'count' => '2'],
                    ['assignedUserId' => 'agenta', 'count' => '1'],
                ],
            ],
            executedQueries: $executed,
        );

        $result = $harness['dist']->getUser($harness['team'], 'Sales');

        $this->assertSame($uCase, $result);
        $this->assertCount(1, $executed);
        $this->assertInstanceOf(Select::class, $executed[0]);

        $mysqlSql = $this->createMysqlComposer()->compose($executed[0]);
        $pgsqlSql = $this->createPostgresqlComposer()->compose($executed[0]);

        $this->assertStringContainsString('GROUP BY lead.assigned_user_id', $mysqlSql);
        $this->assertStringContainsString('COUNT(lead.id) AS `count`', $mysqlSql);
        $this->assertStringContainsString("lead.status NOT IN ('Converted','Recycled','Dead')", $mysqlSql);
        $this->assertStringContainsString('lead.deleted = 0', $mysqlSql);

        $this->assertStringContainsString('GROUP BY "lead"."assigned_user_id"', $pgsqlSql);
        $this->assertStringContainsString('COUNT("lead"."id") AS "count"', $pgsqlSql);
        $this->assertStringContainsString('"lead"."deleted" = false', $pgsqlSql);
    }

    public function testChunksOver500UsersAndSelectsMinimum(): void
    {
        $users = [];
        $chunk1 = [];
        $chunk2 = [];

        for ($i = 0; $i < 503; $i++) {
            $id = sprintf('lu-%04d', $i);
            $users[] = $this->createUser($id);
            $cnt = $i === 501 ? '2' : '9';

            if ($i < 500) {
                $chunk1[] = ['assignedUserId' => $id, 'count' => $cnt];
            } else {
                $chunk2[] = ['assignedUserId' => $id, 'count' => $cnt];
            }
        }

        $executed = [];
        $harness = $this->createHarness($users, [$chunk1, $chunk2], $executed);

        $this->assertSame($users[501], $harness['dist']->getUser($harness['team']));
        $this->assertCount(2, $executed);
        $this->assertCount(500, $executed[0]->getRaw()['whereClause']['assignedUserId']);
        $this->assertCount(3, $executed[1]->getRaw()['whereClause']['assignedUserId']);
    }

    public function testHandlesPadSpaceAiUcaAndAmbiguousCollationFallback(): void
    {
        // 1. MariaDB PAD-SPACE ('lu1 ' matching 'lu1') resolved on 1-query fast path without dropping count.
        $u1 = $this->createUser('lu1');
        $u2 = $this->createUser('lu2');
        $execPad = [];
        $hPad = $this->createHarness(
            users: [$u1, $u2],
            groupByRowsByChunk: [
                [
                    ['assignedUserId' => 'lu1 ', 'count' => '12'],
                    ['assignedUserId' => 'lu2', 'count' => '1'],
                ],
            ],
            executedQueries: $execPad,
        );
        $this->assertSame($u2, $hPad['dist']->getUser($hPad['team']));
        $this->assertCount(1, $execPad);

        // 2. MariaDB AI/UCA unmatched representative ('u_ss' for user 'u_ß') triggers per-chunk exact DB fallback!
        $uUca = $this->createUser('u_ß');
        $uFree = $this->createUser('lu-free');
        $execAi = [];
        $hAi = $this->createHarness(
            users: [$uUca, $uFree],
            groupByRowsByChunk: [
                [
                    ['assignedUserId' => 'u_ss', 'count' => '9'],
                    ['assignedUserId' => 'lu-free', 'count' => '2'],
                ],
                [['count' => '9']],
                [['count' => '2']],
            ],
            executedQueries: $execAi,
        );
        $this->assertSame($uFree, $hAi['dist']->getUser($hAi['team']));
        $this->assertCount(3, $execAi);

        // 3. Ambiguous non-exact folded collision ('lu1' & 'LU1' in same chunk, returned 'lu1 ') triggers fallback!
        $uLower = $this->createUser('lu1');
        $uUpper = $this->createUser('LU1');
        $execAmb = [];
        $hAmb = $this->createHarness(
            users: [$uLower, $uUpper],
            groupByRowsByChunk: [
                [
                    ['assignedUserId' => 'lu1 ', 'count' => '7'],
                ],
                [['count' => '7']],
                [['count' => '1']],
            ],
            executedQueries: $execAmb,
        );
        $this->assertSame($uUpper, $hAmb['dist']->getUser($hAmb['team']));
        $this->assertCount(3, $execAmb);
    }

    /**
     * @param list<User> $users
     * @param list<list<array<string, mixed>>> $groupByRowsByChunk
     * @param list<Query> $executedQueries
     * @return array{dist: LeastBusy, team: Team}
     */
    private function createHarness(array $users, array $groupByRowsByChunk, array &$executedQueries): array
    {
        $team = new Team(Team::ENTITY_TYPE, ['attributes' => ['id' => ['type' => AttributeType::ID]]]);
        $team->set('id', 'team-lead-1');

        $relSelectBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $relSelectBuilder->method('where')->willReturnSelf();
        $relSelectBuilder->method('order')->with('id')->willReturnSelf();
        $relSelectBuilder->method('find')->willReturn(new EntityCollection($users, User::ENTITY_TYPE));

        $relation = $this->createMock(RDBRelation::class);
        $relation->method('where')->willReturn($relSelectBuilder);

        $teamRepo = $this->createMock(RDBRepository::class);
        $teamRepo->method('getRelation')->with($team, 'users')->willReturn($relation);

        $leadRepo = $this->createMock(RDBRepository::class);
        $leadRepo->expects($this->never())->method('where');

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
                Lead::ENTITY_TYPE => $leadRepo,
                default => throw new \RuntimeException("Unexpected repo $type"),
            }
        );
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        return [
            'dist' => new LeastBusy($entityManager),
            'team' => $team,
        ];
    }

    private function createUser(string $id): User
    {
        $this->sharedUserEm ??= $this->createMock(EntityManager::class);
        $this->sharedOrmHelper ??= $this->createMock(OrmHelper::class);

        $user = new User(
            User::ENTITY_TYPE,
            ['attributes' => ['id' => ['type' => AttributeType::ID], 'isActive' => ['type' => AttributeType::BOOL]]],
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
            Lead::ENTITY_TYPE => [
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
