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

namespace tests\unit\Espo\Tools\CategoryTree;

use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Error;
use Espo\Core\Repositories\CategoryTree as CategoryTreeRepository;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Delete;
use Espo\ORM\Query\Insert;
use Espo\ORM\Query\LockTable;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\QueryComposer\QueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\CategoryTree\RebuildPaths;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

class RebuildPathsSecurityTest extends TestCase
{
    /**
     * @param list<array{id: string, parentId: ?string}> $categories
     * @param list<array{ascendorId: string, descendorId: string}> $initialPathRows
     * @param ?callable(Query, int): void $onExecute
     * @return array{
     *     rebuilder: RebuildPaths,
     *     txManager: TransactionManager,
     *     getPathTable: callable(): list<array{ascendorId: string, descendorId: string}>,
     *     getExecutedQueries: callable(): list<Query>,
     *     getTxLog: callable(): list<string>,
     *     getPathLockCloseCursorCount: callable(): int,
     *     addCategory: callable(string, ?string): void,
     * }
     */
    private function createHarness(
        array $categories,
        array $initialPathRows = [],
        ?callable $onExecute = null,
        bool $hasPathEntityInDefs = true,
        string $driverName = 'mysql',
        bool $useCategoryTreeRepo = true,
        ?string $mysqlIsolation = null,
    ): array {
        $txLog = [];
        $executedQueries = [];
        $inTx = false;
        $committedPathTable = $initialPathRows;
        $workingPathTable = $initialPathRows;
        $liveCategories = $categories;
        $pathLockCloseCursorCount = 0;

        $pdo = $this->createMock(PDO::class);
        $pdo->method('getAttribute')->willReturnCallback(
            static fn (int $attr): mixed => $attr === PDO::ATTR_DRIVER_NAME ? $driverName : null
        );
        $pdo->method('query')->willReturnCallback(
            function (string $sql) use ($mysqlIsolation): PDOStatement|false {
                if ($mysqlIsolation === null) {
                    return false;
                }

                $stmt = $this->createMock(PDOStatement::class);
                $stmt->method('fetchColumn')->willReturn($mysqlIsolation);

                return $stmt;
            }
        );
        $pdo->method('beginTransaction')->willReturnCallback(
            static function () use (&$txLog, &$inTx, &$committedPathTable, &$workingPathTable): bool {
                $txLog[] = 'begin';
                $inTx = true;
                $workingPathTable = $committedPathTable;

                return true;
            }
        );
        $pdo->method('commit')->willReturnCallback(
            static function () use (&$txLog, &$inTx, &$committedPathTable, &$workingPathTable): bool {
                $txLog[] = 'commit';
                $inTx = false;
                $committedPathTable = $workingPathTable;

                return true;
            }
        );
        $pdo->method('rollBack')->willReturnCallback(
            static function () use (&$txLog, &$inTx, &$committedPathTable, &$workingPathTable): bool {
                $txLog[] = 'rollback';
                $inTx = false;
                $workingPathTable = $committedPathTable;

                return true;
            }
        );
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            return $inTx;
        });
        $pdo->method('exec')->willReturnCallback(static function (string $sql) use (&$txLog): int {
            $txLog[] = $sql;

            return 0;
        });

        $composer = $this->createMock(QueryComposer::class);
        $composer->method('composeCreateSavepoint')->willReturnCallback(
            static fn (string $name): string => 'SAVEPOINT ' . $name
        );
        $composer->method('composeReleaseSavepoint')->willReturnCallback(
            static fn (string $name): string => 'RELEASE SAVEPOINT ' . $name
        );
        $composer->method('composeRollbackToSavepoint')->willReturnCallback(
            static fn (string $name): string => 'ROLLBACK TO SAVEPOINT ' . $name
        );

        $txManager = new TransactionManager($pdo, $composer);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use (
                &$liveCategories,
                $onExecute,
                &$executedQueries,
                &$inTx,
                &$committedPathTable,
                &$workingPathTable,
                &$pathLockCloseCursorCount,
            ): PDOStatement {
                $executedQueries[] = $query;

                if ($onExecute !== null) {
                    $onExecute($query, count($executedQueries));
                }

                $stmt = $this->createMock(PDOStatement::class);

                if ($query instanceof Select) {
                    $raw = $query->getRaw();
                    $from = $raw['from'] ?? null;

                    if ($from === 'DocumentFolder') {
                        $rows = $liveCategories;
                        usort($rows, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
                        $stmt->method('fetchAll')->willReturn($rows);

                        return $stmt;
                    }

                    if ($from === 'DocumentFolderPath') {
                        $rows = array_map(
                            static fn (int $idx): array => ['id' => (string) ($idx + 1)],
                            array_keys($workingPathTable)
                        );
                        $stmt->method('fetchAll')->willReturn($rows);
                        $stmt->method('closeCursor')->willReturnCallback(
                            static function () use (&$pathLockCloseCursorCount): bool {
                                $pathLockCloseCursorCount++;

                                return true;
                            }
                        );

                        return $stmt;
                    }
                }

                if ($query instanceof Delete) {
                    $workingPathTable = [];

                    if (!$inTx) {
                        $committedPathTable = [];
                    }

                    return $stmt;
                }

                if ($query instanceof Insert) {
                    $raw = $query->getRaw();
                    $values = $raw['values'] ?? null;
                    $valuesQuery = $raw['valuesQuery'] ?? null;

                    if ($valuesQuery instanceof Select) {
                        $subRaw = $valuesQuery->getRaw();
                        $descendor = null;

                        foreach ($subRaw['select'] ?? [] as $sel) {
                            if (is_array($sel) && ($sel[1] ?? null) === 'descendorId') {
                                $expr = (string) ($sel[0] ?? '');
                                $descendor = trim($expr, "'");
                            }
                        }

                        $parentId = $subRaw['whereClause']['descendorId'] ?? null;

                        if (is_string($parentId) && is_string($descendor)) {
                            $toAdd = [];

                            foreach ($workingPathTable as $row) {
                                if ($row['descendorId'] === $parentId) {
                                    $toAdd[] = [
                                        'ascendorId' => $row['ascendorId'],
                                        'descendorId' => $descendor,
                                    ];
                                }
                            }

                            foreach ($toAdd as $row) {
                                $workingPathTable[] = $row;
                            }
                        }
                    } elseif (is_array($values)) {
                        if (isset($values['ascendorId'], $values['descendorId'])) {
                            $workingPathTable[] = [
                                'ascendorId' => (string) $values['ascendorId'],
                                'descendorId' => (string) $values['descendorId'],
                            ];
                        } else {
                            foreach ($values as $row) {
                                if (is_array($row) && isset($row['ascendorId'], $row['descendorId'])) {
                                    $workingPathTable[] = [
                                        'ascendorId' => (string) $row['ascendorId'],
                                        'descendorId' => (string) $row['descendorId'],
                                    ];
                                }
                            }
                        }
                    }

                    if (!$inTx) {
                        $committedPathTable = $workingPathTable;
                    }
                }

                return $stmt;
            }
        );

        // Legacy processBranch() support so reflective/subclass calls execute cleanly.
        $rdbRepo = $this->createMock(RDBRepository::class);
        $rdbRepo->method('sth')->willReturnCallback(function () use (&$liveCategories): RDBSelectBuilder {
            $capturedParentId = '__unset__';
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('sth')->willReturnSelf();
            $sb->method('where')->willReturnCallback(
                static function (array $where) use (&$capturedParentId, $sb): RDBSelectBuilder {
                    if (array_key_exists('parentId', $where)) {
                        $capturedParentId = $where['parentId'];
                    }

                    return $sb;
                }
            );
            $sb->method('find')->willReturnCallback(
                function () use (&$liveCategories, &$capturedParentId): EntityCollection {
                    $entities = [];

                    foreach ($liveCategories as $row) {
                        if ($row['parentId'] === $capturedParentId) {
                            $entities[] = $this->makeCategoryEntity($row['id'], $row['parentId']);
                        }
                    }

                    return new EntityCollection($entities, 'DocumentFolder');
                }
            );

            return $sb;
        });

        $repo = $useCategoryTreeRepo
            ? $this->createMock(CategoryTreeRepository::class)
            : $this->createMock(RDBRepository::class);

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(
            static function (string $name) use ($hasPathEntityInDefs): bool {
                if ($name === 'DocumentFolder') {
                    return true;
                }

                if ($name === 'DocumentFolderPath') {
                    return $hasPathEntityInDefs;
                }

                return false;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => $type === 'DocumentFolder'
        );
        $em->method('getRepository')->willReturn($repo);
        $em->method('getRDBRepository')->willReturn($rdbRepo);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getPDO')->willReturn($pdo);

        return [
            'rebuilder' => new RebuildPaths($em),
            'txManager' => $txManager,
            'getPathTable' => static function () use (&$committedPathTable): array {
                return $committedPathTable;
            },
            'getExecutedQueries' => static function () use (&$executedQueries): array {
                return $executedQueries;
            },
            'getTxLog' => static function () use (&$txLog): array {
                return $txLog;
            },
            'getPathLockCloseCursorCount' => static function () use (&$pathLockCloseCursorCount): int {
                return $pathLockCloseCursorCount;
            },
            'addCategory' => static function (string $id, ?string $parentId) use (&$liveCategories): void {
                $liveCategories[] = ['id' => $id, 'parentId' => $parentId];
            },
        ];
    }

    private function makeCategoryEntity(string $id, ?string $parentId): BaseEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'parentId' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [],
        ];

        $entity = new BaseEntity('DocumentFolder', $defs);
        $entity->set('id', $id);
        $entity->set('parentId', $parentId);

        return $entity;
    }

    /**
     * @param list<array{ascendorId: string, descendorId: string}> $rows
     * @return list<string>
     */
    private function normalizePairs(array $rows): array
    {
        $pairs = array_map(
            static fn (array $r): string => $r['ascendorId'] . '->' . $r['descendorId'],
            $rows
        );
        sort($pairs, SORT_STRING);

        return $pairs;
    }

    public function testRunWrapsRebuildInTransactionAndRollsBackOnMidInsertFailure(): void
    {
        $initialPaths = [
            ['ascendorId' => 'root-1', 'descendorId' => 'root-1'],
            ['ascendorId' => 'root-1', 'descendorId' => 'child-1'],
            ['ascendorId' => 'child-1', 'descendorId' => 'child-1'],
        ];

        $harness = $this->createHarness(
            categories: [
                ['id' => 'root-1', 'parentId' => null],
                ['id' => 'child-1', 'parentId' => 'root-1'],
            ],
            initialPathRows: $initialPaths,
            onExecute: static function (Query $query): void {
                if ($query instanceof Insert) {
                    throw new RuntimeException('Simulated DB write failure mid-rebuild');
                }
            },
        );

        try {
            $harness['rebuilder']->run('DocumentFolder');
            $this->fail('Expected simulated DB failure to propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated DB write failure mid-rebuild', $e->getMessage());
        }

        $this->assertSame(
            ['begin', 'rollback'],
            $harness['getTxLog'](),
            'RebuildPaths::run() must execute inside TransactionManager::run() and roll back on failure.'
        );
        $this->assertSame(
            $initialPaths,
            $harness['getPathTable'](),
            'Mid-rebuild failure must NOT leave the *Path closure table wiped or partially populated.'
        );
    }

    public function testRunAcquiresGlobalLockOrderCategoryAscThenPathAscBeforeDelete(): void
    {
        $harness = $this->createHarness(
            categories: [
                ['id' => 'b', 'parentId' => 'a'],
                ['id' => 'a', 'parentId' => null],
            ],
            initialPathRows: [
                ['ascendorId' => 'stale', 'descendorId' => 'stale'],
            ],
        );

        $harness['rebuilder']->run('DocumentFolder');

        $this->assertSame(['begin', 'commit'], $harness['getTxLog']());

        $queries = $harness['getExecutedQueries']();
        $this->assertGreaterThanOrEqual(5, count($queries));

        // Query 0: SELECT id, parentId FROM DocumentFolder ORDER BY id ASC FOR UPDATE
        $this->assertInstanceOf(Select::class, $queries[0]);
        $raw0 = $queries[0]->getRaw();
        $this->assertSame('DocumentFolder', $raw0['from'] ?? null);
        $this->assertTrue($queries[0]->isForUpdate(), 'Category fetch must acquire FOR UPDATE lock first.');
        $this->assertSame([['id', 'ASC']], $raw0['orderBy'] ?? null);

        // Query 1: SELECT id FROM DocumentFolderPath ORDER BY id ASC FOR UPDATE
        $this->assertInstanceOf(Select::class, $queries[1]);
        $raw1 = $queries[1]->getRaw();
        $this->assertSame('DocumentFolderPath', $raw1['from'] ?? null);
        $this->assertTrue($queries[1]->isForUpdate(), 'Path table must be locked ORDER BY id ASC FOR UPDATE second.');
        $this->assertSame([['id', 'ASC']], $raw1['orderBy'] ?? null);
        $this->assertSame(1, $harness['getPathLockCloseCursorCount'](), 'Path lock statement cursor must be closed.');

        // Query 2: DELETE FROM DocumentFolderPath
        $this->assertInstanceOf(Delete::class, $queries[2]);
        $this->assertSame('DocumentFolderPath', $queries[2]->getRaw()['from'] ?? null);

        // Query 3: Non-locking concurrent-insert verification SELECT id FROM DocumentFolder
        $this->assertInstanceOf(Select::class, $queries[3]);
        $this->assertSame('DocumentFolder', $queries[3]->getRaw()['from'] ?? null);
        $this->assertFalse($queries[3]->isForUpdate(), 'Post-clear verification SELECT must remain non-locking.');

        // Query 4: Batched INSERT
        $this->assertInstanceOf(Insert::class, $queries[4]);
        $this->assertSame('DocumentFolderPath', $queries[4]->getRaw()['into'] ?? null);

        $this->assertSame(
            ['a->a', 'a->b', 'b->b'],
            $this->normalizePairs($harness['getPathTable']())
        );
    }

    /**
     * @return array<string, array{list<array{id: string, parentId: ?string}>}>
     */
    public static function cyclicGraphProvider(): array
    {
        return [
            'self-cycle' => [
                [
                    ['id' => 'self-1', 'parentId' => 'self-1'],
                ],
            ],
            'two-node-cycle' => [
                [
                    ['id' => 'a', 'parentId' => 'b'],
                    ['id' => 'b', 'parentId' => 'a'],
                ],
            ],
            'tail-leading-into-cycle' => [
                [
                    ['id' => 'root', 'parentId' => null],
                    ['id' => 'tail', 'parentId' => 'cyc-1'],
                    ['id' => 'cyc-1', 'parentId' => 'cyc-2'],
                    ['id' => 'cyc-2', 'parentId' => 'cyc-1'],
                ],
            ],
        ];
    }

    /**
     * @param list<array{id: string, parentId: ?string}> $categories
     */
    #[DataProvider('cyclicGraphProvider')]
    public function testRunDetectsCyclesBeforeDeletingPathTable(array $categories): void
    {
        $initialPaths = [
            ['ascendorId' => 'existing', 'descendorId' => 'existing'],
        ];

        $harness = $this->createHarness(
            categories: $categories,
            initialPathRows: $initialPaths,
        );

        try {
            $harness['rebuilder']->run('DocumentFolder');
            $this->fail('Expected Error to be thrown on cyclic category graph.');
        } catch (Error $e) {
            $this->assertStringContainsString('Circular reference', $e->getMessage());
        }

        $deletes = array_filter(
            $harness['getExecutedQueries'](),
            static fn (Query $q): bool => $q instanceof Delete
        );
        $this->assertCount(0, $deletes, 'Cycle detection must abort BEFORE deleting *Path rows.');
        $this->assertSame($initialPaths, $harness['getPathTable']());
    }

    public function testRunRejectsExcessiveDepthIterativelyBeforeDeletingPathTable(): void
    {
        // Build a 1002-node chain (depth = 1001 > MAX_DEPTH = 1000).
        $categories = [
            ['id' => 'n0', 'parentId' => null],
        ];

        for ($i = 1; $i <= 1001; $i++) {
            $categories[] = [
                'id' => 'n' . $i,
                'parentId' => 'n' . ($i - 1),
            ];
        }

        $initialPaths = [
            ['ascendorId' => 'safe', 'descendorId' => 'safe'],
        ];

        $harness = $this->createHarness(
            categories: $categories,
            initialPathRows: $initialPaths,
        );

        try {
            $harness['rebuilder']->run('DocumentFolder');
            $this->fail('Expected Error when category tree exceeds maximum depth.');
        } catch (Error $e) {
            $this->assertStringContainsString('maximum depth', $e->getMessage());
        }

        $deletes = array_filter(
            $harness['getExecutedQueries'](),
            static fn (Query $q): bool => $q instanceof Delete
        );
        $this->assertCount(0, $deletes, 'Depth bound violation must abort BEFORE deleting *Path rows.');
        $this->assertSame($initialPaths, $harness['getPathTable']());
    }

    public function testRunRebuildsEmptyStringRootsOrphansNumericStringIdsAndAdversarialIdsSafely(): void
    {
        $categories = [
            ['id' => 'r1', 'parentId' => null],
            ['id' => 'c1', 'parentId' => 'r1'],
            ['id' => 'g1', 'parentId' => 'c1'],
            ['id' => 'r_empty', 'parentId' => ''],
            ['id' => 'c_empty', 'parentId' => 'r_empty'],
            ['id' => 'orphan1', 'parentId' => 'deleted-parent-id'],
            ['id' => 'orphan_child', 'parentId' => 'orphan1'],
            ['id' => '001', 'parentId' => null],
            ['id' => '01', 'parentId' => '001'],
            ['id' => '1', 'parentId' => '01'],
            ['id' => "cat's", 'parentId' => null],
            ['id' => "CONCAT(id, 'x')", 'parentId' => "cat's"],
        ];

        $harness = $this->createHarness(categories: $categories);
        $harness['rebuilder']->run('DocumentFolder');

        $expected = [
            'r1->r1',
            'r1->c1',
            'c1->c1',
            'r1->g1',
            'c1->g1',
            'g1->g1',
            'r_empty->r_empty',
            'r_empty->c_empty',
            'c_empty->c_empty',
            'orphan1->orphan1',
            'orphan1->orphan_child',
            'orphan_child->orphan_child',
            '001->001',
            '001->01',
            '01->01',
            '001->1',
            '01->1',
            '1->1',
            "cat's->cat's",
            "cat's->CONCAT(id, 'x')",
            "CONCAT(id, 'x')->CONCAT(id, 'x')",
        ];
        sort($expected, SORT_STRING);

        $actual = $this->normalizePairs($harness['getPathTable']());
        $this->assertSame($expected, $actual);

        // Verify emitted INSERT SQL quotes adversarial IDs safely on BOTH MySQL & PostgreSQL.
        $inserts = array_values(array_filter(
            $harness['getExecutedQueries'](),
            static fn (Query $q): bool => $q instanceof Insert
        ));
        $this->assertCount(1, $inserts, 'All 21 closure rows should fit in a single batched INSERT.');

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            static fn (string $v): string => "'" . str_replace("'", "''", $v) . "'"
        );

        $metadataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataProvider->method('get')->willReturn([
            'DocumentFolder' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'parentId' => ['type' => Entity::FOREIGN_ID],
                    'deleted' => ['type' => Entity::BOOL],
                ],
                'relations' => [],
            ],
            'DocumentFolderPath' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'ascendorId' => ['type' => Entity::FOREIGN_ID],
                    'descendorId' => ['type' => Entity::FOREIGN_ID],
                ],
                'relations' => [],
            ],
        ]);
        $ormMetadata = new OrmMetadata($metadataProvider);
        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            static fn (string $type): Entity => new BaseEntity($type, $ormMetadata->get($type) ?? [])
        );

        $mysqlComposer = new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata);
        $pgComposer = new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata);

        $mysqlSql = $mysqlComposer->compose($inserts[0]);
        $pgSql = $pgComposer->compose($inserts[0]);

        $this->assertStringContainsString("('cat''s', 'CONCAT(id, ''x'')')", $mysqlSql);
        $this->assertStringContainsString("('cat''s', 'CONCAT(id, ''x'')')", $pgSql);

        // Also verify category fetch, path lock, and clearTable compose cleanly on BOTH MySQL & PostgreSQL.
        $queries = $harness['getExecutedQueries']();
        $this->assertInstanceOf(Select::class, $queries[0]);
        $this->assertInstanceOf(Select::class, $queries[1]);
        $this->assertInstanceOf(Delete::class, $queries[2]);

        $catMysqlSql = $mysqlComposer->compose($queries[0]);
        $catPgSql = $pgComposer->compose($queries[0]);
        $this->assertStringContainsString('document_folder.deleted = 0', $catMysqlSql);
        $this->assertStringContainsString('ORDER BY document_folder.id ASC FOR UPDATE', $catMysqlSql);
        $this->assertStringContainsString('"document_folder"."deleted" = false', $catPgSql);
        $this->assertStringContainsString('ORDER BY "document_folder"."id" ASC FOR UPDATE', $catPgSql);

        $pathLockMysqlSql = $mysqlComposer->compose($queries[1]);
        $pathLockPgSql = $pgComposer->compose($queries[1]);
        $this->assertStringContainsString('ORDER BY document_folder_path.id ASC FOR UPDATE', $pathLockMysqlSql);
        $this->assertStringContainsString('ORDER BY "document_folder_path"."id" ASC FOR UPDATE', $pathLockPgSql);

        $deleteMysqlSql = $mysqlComposer->compose($queries[2]);
        $deletePgSql = $pgComposer->compose($queries[2]);
        $this->assertStringContainsString('DELETE FROM `document_folder_path`', $deleteMysqlSql);
        $this->assertStringContainsString('DELETE FROM "document_folder_path"', $deletePgSql);
    }

    public function testRunBatchesLargeTreeIntoChunkedMultiRowInserts(): void
    {
        $categories = [
            ['id' => 'root', 'parentId' => null],
        ];

        for ($i = 1; $i <= 599; $i++) {
            $categories[] = [
                'id' => sprintf('child-%04d', $i),
                'parentId' => 'root',
            ];
        }

        $harness = $this->createHarness(categories: $categories);
        $harness['rebuilder']->run('DocumentFolder');

        $inserts = array_values(array_filter(
            $harness['getExecutedQueries'](),
            static fn (Query $q): bool => $q instanceof Insert
        ));

        // 1 + (2 * 599) = 1199 closure rows => ceil(1199 / 500) = 3 batched INSERTs.
        $this->assertCount(3, $inserts);
        $this->assertCount(1199, $harness['getPathTable']());
    }

    public function testRunOnEmptyCategoryTableClearsStalePathsWithoutEmptyInsert(): void
    {
        $harness = $this->createHarness(
            categories: [],
            initialPathRows: [
                ['ascendorId' => 'stale', 'descendorId' => 'stale'],
            ],
        );

        $harness['rebuilder']->run('DocumentFolder');

        $inserts = array_values(array_filter(
            $harness['getExecutedQueries'](),
            static fn (Query $q): bool => $q instanceof Insert
        ));

        $this->assertCount(0, $inserts, 'Empty category table must not execute an empty INSERT.');
        $this->assertSame([], $harness['getPathTable']());
        $this->assertSame(['begin', 'commit'], $harness['getTxLog']());
    }

    public function testRunRejectsMissingPathEntityTypeAndEmptyEntityType(): void
    {
        $harness = $this->createHarness(
            categories: [],
            hasPathEntityInDefs: false,
        );

        try {
            $harness['rebuilder']->run('');
            $this->fail('Expected Error on empty entityType.');
        } catch (Error $e) {
            $this->assertSame('Bad entity type.', $e->getMessage());
        }

        try {
            $harness['rebuilder']->run('DocumentFolder');
            $this->fail('Expected Error when DocumentFolderPath does not exist in Defs.');
        } catch (Error $e) {
            $this->assertStringContainsString('DocumentFolderPath', $e->getMessage());
        }

        $this->assertSame([], $harness['getTxLog']());
        $this->assertSame([], $harness['getExecutedQueries']());
    }

    public function testRunAcceptsExactMaximumDepthBoundaryWithoutStackOverflow(): void
    {
        // Build a 1001-node chain (depth = 1000 === MAX_DEPTH -> must succeed).
        // Total closure rows = 1001 * 1002 / 2 = 501,501 rows -> 1004 batched INSERTs.
        $categories = [
            ['id' => 'd0', 'parentId' => null],
        ];

        for ($i = 1; $i <= 1000; $i++) {
            $categories[] = [
                'id' => 'd' . $i,
                'parentId' => 'd' . ($i - 1),
            ];
        }

        // Count rows without holding 500k copies in the test mock array.
        $insertedRowCount = 0;
        $insertBatchCount = 0;
        $txLog = [];

        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$txLog): bool {
            $txLog[] = 'begin';

            return true;
        });
        $pdo->method('commit')->willReturnCallback(static function () use (&$txLog): bool {
            $txLog[] = 'commit';

            return true;
        });
        $pdo->method('inTransaction')->willReturn(true);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use ($categories, &$insertedRowCount, &$insertBatchCount): PDOStatement {
                $stmt = $this->createMock(PDOStatement::class);

                if ($query instanceof Select && ($query->getRaw()['from'] ?? null) === 'DocumentFolder') {
                    $stmt->method('fetchAll')->willReturn($categories);
                } elseif ($query instanceof Insert) {
                    $insertBatchCount++;
                    $values = $query->getRaw()['values'] ?? [];

                    if (is_array($values)) {
                        $insertedRowCount += count($values);
                    }
                }

                return $stmt;
            }
        );

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturn(true);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with('DocumentFolder')->willReturn(true);
        $em->method('getRepository')->with('DocumentFolder')->willReturn(
            $this->createMock(CategoryTreeRepository::class)
        );
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getTransactionManager')->willReturn(
            new TransactionManager($pdo, $this->createMock(QueryComposer::class))
        );
        $em->method('getDefs')->willReturn($defs);

        (new RebuildPaths($em))->run('DocumentFolder');

        $this->assertSame(['begin', 'commit'], $txLog);
        $this->assertSame(501501, $insertedRowCount);
        $this->assertSame(1004, $insertBatchCount);
    }

    public function testLegacyProcessEntityGuardRejectsCycle(): void
    {
        $harness = $this->createHarness(
            categories: [
                ['id' => 'a', 'parentId' => 'b'],
                ['id' => 'b', 'parentId' => 'a'],
            ],
        );

        $processEntity = new ReflectionMethod(RebuildPaths::class, 'processEntity');

        $this->expectException(Error::class);
        $this->expectExceptionMessage('Circular reference');

        $processEntity->invoke($harness['rebuilder'], $this->makeCategoryEntity('a', 'b'));
    }

    public function testRunAcquiresPostgresqlExclusiveTableLockBeforeCategoryFetch(): void
    {
        $harness = $this->createHarness(
            categories: [
                ['id' => 'root-1', 'parentId' => null],
            ],
            driverName: 'pgsql',
        );

        $harness['rebuilder']->run('DocumentFolder');

        $queries = $harness['getExecutedQueries']();
        $this->assertInstanceOf(LockTable::class, $queries[0], 'PostgreSQL must acquire EXCLUSIVE table lock first.');
        $this->assertInstanceOf(Select::class, $queries[1]);
        $this->assertTrue($queries[1]->isForUpdate());

        $pdo = $this->createMock(PDO::class);
        $metadataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataProvider->method('get')->willReturn([
            'DocumentFolder' => [
                'attributes' => ['id' => ['type' => Entity::ID]],
                'relations' => [],
            ],
        ]);
        $ormMetadata = new OrmMetadata($metadataProvider);
        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            static fn (string $type): Entity => new BaseEntity($type, $ormMetadata->get($type) ?? [])
        );

        $pgSql = (new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata))->compose($queries[0]);
        $this->assertSame('LOCK TABLE "document_folder" IN EXCLUSIVE MODE', $pgSql);

        // PostgreSQL already holds EXCLUSIVE table lock: must NOT run redundant post-clear SELECT.
        $nonLockingCategorySelects = array_filter(
            $queries,
            static fn (Query $q): bool =>
                $q instanceof Select &&
                ($q->getRaw()['from'] ?? null) === 'DocumentFolder' &&
                !$q->isForUpdate()
        );
        $this->assertCount(0, $nonLockingCategorySelects, 'PostgreSQL must skip redundant post-clear SELECT.');
    }

    public function testRunSkipsPostClearSelectOnMysqlRepeatableReadAvoidingNestedTxStaleSnapshotConflict(): void
    {
        $harness = $this->createHarness(
            categories: [
                ['id' => 'a', 'parentId' => null],
            ],
            driverName: 'mysql',
            mysqlIsolation: 'REPEATABLE-READ',
        );

        $harness['txManager']->run(static function () use ($harness): void {
            $harness['rebuilder']->run('DocumentFolder');
        });

        $nonLockingCategorySelects = array_filter(
            $harness['getExecutedQueries'](),
            static fn (Query $q): bool =>
                $q instanceof Select &&
                ($q->getRaw()['from'] ?? null) === 'DocumentFolder' &&
                !$q->isForUpdate()
        );
        $this->assertCount(
            0,
            $nonLockingCategorySelects,
            'MySQL REPEATABLE-READ must skip non-locking post-clear SELECT to avoid stale RV_0 nested-tx Conflict.'
        );
        $this->assertSame(['a->a'], $this->normalizePairs($harness['getPathTable']()));
    }

    public function testRunThrowsConflictAfterExhaustingMaxRetriesOnPersistentConcurrentInserts(): void
    {
        $seq = 0;
        /** @var ?callable(string, ?string): void $addCategory */
        $addCategory = null;

        $harness = $this->createHarness(
            categories: [
                ['id' => 'a', 'parentId' => null],
            ],
            driverName: 'mysql',
            mysqlIsolation: 'READ-COMMITTED',
            onExecute: static function (Query $query) use (&$seq, &$addCategory): void {
                if ($query instanceof Delete && $addCategory !== null) {
                    $seq++;
                    $addCategory('concurrent-root-' . $seq, null);
                }
            },
        );
        $addCategory = $harness['addCategory'];

        try {
            $harness['rebuilder']->run('DocumentFolder');
            $this->fail('Expected Conflict after exhausting 5 retry attempts.');
        } catch (Conflict) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(
            ['begin', 'rollback', 'begin', 'rollback', 'begin', 'rollback', 'begin', 'rollback', 'begin', 'rollback'],
            $harness['getTxLog'](),
            'Must attempt exactly 5 transactional retries and roll back each failed attempt cleanly.'
        );
    }

    public function testRunDetectsConcurrentRootInsertAfterClearRollsBackAndRetries(): void
    {
        $injected = false;
        /** @var ?callable(string, ?string): void $addCategory */
        $addCategory = null;

        $harness = $this->createHarness(
            categories: [
                ['id' => 'a', 'parentId' => null],
            ],
            initialPathRows: [
                ['ascendorId' => 'a', 'descendorId' => 'a'],
            ],
            onExecute: static function (Query $query) use (&$injected, &$addCategory): void {
                // Simulate concurrent root commit arriving right before clearTable() under READ COMMITTED.
                if (!$injected && $query instanceof Delete && $addCategory !== null) {
                    $injected = true;
                    $addCategory('new-root', null);
                }
            },
        );
        $addCategory = $harness['addCategory'];

        $harness['rebuilder']->run('DocumentFolder');

        $this->assertSame(
            ['begin', 'rollback', 'begin', 'commit'],
            $harness['getTxLog'](),
            'Attempt 1 must roll back on concurrent root insert drift and retry cleanly in Attempt 2.'
        );
        $this->assertSame(
            ['a->a', 'new-root->new-root'],
            $this->normalizePairs($harness['getPathTable']()),
            'Concurrently inserted root category must NOT lose its closure path row.'
        );
    }

    public function testRunInsideNestedTransactionThrowsConflictOnConcurrentRootInsert(): void
    {
        $injected = false;
        /** @var ?callable(string, ?string): void $addCategory */
        $addCategory = null;

        $harness = $this->createHarness(
            categories: [
                ['id' => 'a', 'parentId' => null],
            ],
            onExecute: static function (Query $query) use (&$injected, &$addCategory): void {
                if (!$injected && $query instanceof Delete && $addCategory !== null) {
                    $injected = true;
                    $addCategory('nested-new-root', null);
                }
            },
        );
        $addCategory = $harness['addCategory'];

        $this->expectException(Conflict::class);

        $harness['txManager']->run(static function () use ($harness): void {
            $harness['rebuilder']->run('DocumentFolder');
        });
    }

    public function testRunRejectsNonCategoryTreeRepository(): void
    {
        $harness = $this->createHarness(
            categories: [],
            useCategoryTreeRepo: false,
        );

        $this->expectException(Error::class);
        $this->expectExceptionMessage('Bad entity type.');

        $harness['rebuilder']->run('DocumentFolder');
    }

    public function testLegacyProtectedMethodsPreserveExactLspSignaturesAndDepth1000LeafBoundary(): void
    {
        $harness = $this->createHarness(
            categories: [
                ['id' => 'leaf-1000', 'parentId' => 'parent-999'],
            ],
        );

        // Verify exact 1-arg processEntity and 2-arg processBranch LSP compatibility in a subclass.
        $emProp = new ReflectionProperty(RebuildPaths::class, 'entityManager');
        /** @var EntityManager $em */
        $em = $emProp->getValue($harness['rebuilder']);

        $subclass = new class ($em) extends RebuildPaths {
            public int $branchCalls = 0;

            protected function processBranch(string $entityType, ?string $parentId): void
            {
                $this->branchCalls++;
                parent::processBranch($entityType, $parentId);
            }

            protected function processEntity(Entity $entity): void
            {
                parent::processEntity($entity);
            }

            public function callLegacyProcessEntity(Entity $entity): void
            {
                $this->processEntity($entity);
            }
        };

        // Simulate depth === 1000 leaf node (0 children): MUST succeed.
        $depthProp = new ReflectionProperty(RebuildPaths::class, 'legacyDepth');
        $depthProp->setValue($subclass, 1000);

        $subclass->callLegacyProcessEntity($this->makeCategoryEntity('leaf-1000', 'parent-999'));
        $this->assertSame(1, $subclass->branchCalls);
        $this->assertSame(1000, $depthProp->getValue($subclass), 'finally must unwind legacyDepth cleanly.');

        // Simulate depth === 1001 child node: MUST throw Error and leave legacyDepth clean.
        $depthProp->setValue($subclass, 1001);

        try {
            $subclass->callLegacyProcessEntity($this->makeCategoryEntity('too-deep-1001', 'leaf-1000'));
            $this->fail('Expected Error at depth 1001.');
        } catch (Error $e) {
            $this->assertStringContainsString('maximum depth', $e->getMessage());
        }

        $this->assertSame(1001, $depthProp->getValue($subclass));
    }
}
