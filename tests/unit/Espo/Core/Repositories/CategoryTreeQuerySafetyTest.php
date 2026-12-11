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

namespace tests\unit\Espo\Core\Repositories;

use Espo\Core\ORM\EntityFactory as CoreEntityFactory;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Core\Repositories\CategoryTree;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Metadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Query;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Tools\CategoryTree\RebuildPaths;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class CategoryTreeQuerySafetyTest extends TestCase
{
    private function createComposers(): array
    {
        $mysqlPdo = new class extends PDO {
            public function __construct() {}
            public function quote(string $string, int $type = PDO::PARAM_STR): string|false
            {
                return "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], $string) . "'";
            }
        };

        $pgPdo = new class extends PDO {
            public function __construct() {}
            public function quote(string $string, int $type = PDO::PARAM_STR): string|false
            {
                return "'" . str_replace("'", "''", $string) . "'";
            }
        };

        $metaData = [
            'DocumentFolder' => [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'parentId' => ['type' => 'foreignId'],
                    'deleted' => ['type' => 'bool'],
                ],
                'relations' => [],
            ],
            'DocumentFolderPath' => [
                'attributes' => [
                    'ascendorId' => ['type' => 'varchar'],
                    'descendorId' => ['type' => 'varchar'],
                ],
                'relations' => [],
            ],
        ];

        $provider = new class ($metaData) implements MetadataDataProvider {
            /** @param array<string, mixed> $data */
            public function __construct(private array $data) {}

            /** @return array<string, mixed> */
            public function get(): array
            {
                return $this->data;
            }
        };

        $metadata = new Metadata($provider);

        $factory = new class ($metadata) implements EntityFactory {
            public function __construct(private Metadata $metadata) {}

            public function create(string $entityType): Entity
            {
                return new BaseEntity($entityType, $this->metadata->get($entityType) ?? [], null);
            }

            /** @param array<string, mixed> $data */
            public function createFromData(string $entityType, array $data): Entity
            {
                $entity = $this->create($entityType);
                $entity->set($data);

                return $entity;
            }

            public function setEntityManager(EntityManager $entityManager): void {}

            public function setValueAccessorFactory(ValueAccessorFactory $valueAccessorFactory): void {}
        };

        return [
            'mysql' => new MysqlQueryComposer($mysqlPdo, $factory, $metadata),
            'pgsql' => new PostgresqlQueryComposer($pgPdo, $factory, $metadata),
        ];
    }

    public function testCategoryTreeAfterSaveAndRebuildPathsQuoteAdversarialIdsSafely(): void
    {
        $composers = $this->createComposers();
        $adversarialIds = [
            "cat's",
            "folder\\",
            "CONCAT:(ascendorId,'x')",
            "a`b",
            'a"b',
        ];

        $expectedMysqlLiterals = [
            "cat's" => "'cat\\'s'",
            "folder\\" => "'folder\\\\'",
            "CONCAT:(ascendorId,'x')" => "'CONCAT:(ascendorId,\\'x\\')'",
            "a`b" => "'a`b'",
            'a"b' => "'a\"b'",
        ];

        $expectedPgLiterals = [
            "cat's" => "'cat''s'",
            "folder\\" => "'folder\\'",
            "CONCAT:(ascendorId,'x')" => "'CONCAT:(ascendorId,''x'')'",
            "a`b" => "'a`b'",
            'a"b' => "'a\"b'",
        ];

        foreach ($adversarialIds as $badId) {
            // 1. CategoryTree::afterSave() on new entity with parentId.
            $capturedQueries = [];
            $executor = $this->createMock(QueryExecutor::class);
            $executor->method('execute')->willReturnCallback(
                function (Query $query) use (&$capturedQueries): PDOStatement {
                    $capturedQueries[] = $query;

                    return $this->createMock(PDOStatement::class);
                }
            );

            $em = $this->createMock(CoreEntityManager::class);
            $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
            $em->method('getQueryExecutor')->willReturn($executor);

            $entityFactory = $this->createMock(CoreEntityFactory::class);
            $repo = new class ('DocumentFolder', $em, $entityFactory) extends CategoryTree {
                public function __construct(
                    string $entityType,
                    CoreEntityManager $entityManager,
                    CoreEntityFactory $entityFactory
                ) {
                    RDBRepository::__construct($entityType, $entityManager, $entityFactory);
                    $this->hooksDisabled = true;
                }

                public function runAfterSave(Entity $entity): void
                {
                    $this->afterSave($entity, []);
                }

                protected function processHooks(string $type, Entity $entity, array $options): void {}
            };

            $entity = new BaseEntity('DocumentFolder', [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'parentId' => ['type' => 'foreignId'],
                ],
            ]);
            $entity->set('id', $badId);
            $entity->set('parentId', 'parent-1');

            $repo->runAfterSave($entity);

            $this->assertCount(1, $capturedQueries, "CategoryTree::afterSave must execute 1 INSERT query for ID {$badId}.");

            $mysqlSql = $composers['mysql']->compose($capturedQueries[0]);
            $pgSql = $composers['pgsql']->compose($capturedQueries[0]);

            $this->assertStringContainsString(
                $expectedMysqlLiterals[$badId] . ' AS `descendorId`',
                $mysqlSql,
                "R14-F5A MySQL: CategoryTree::afterSave must emit properly quoted string literal for ID {$badId}. Got: {$mysqlSql}"
            );
            $this->assertStringContainsString(
                $expectedPgLiterals[$badId] . ' AS "descendorId"',
                $pgSql,
                "R14-F5A PostgreSQL: CategoryTree::afterSave must emit properly quoted string literal for ID {$badId}. Got: {$pgSql}"
            );
            $this->assertStringNotContainsString(
                'document_folder_path.cats',
                $mysqlSql,
                "R14-F5A: Apostrophe ID must never be resolved as a column identifier."
            );
            $this->assertStringNotContainsString(
                'CONCAT(',
                $mysqlSql,
                "R14-F5A: Function-like ID must never be compiled as a SQL function expression."
            );

            // 2. Tools\CategoryTree\RebuildPaths::processEntity() sibling path.
            $rebuildQueries = [];
            $rebuildExecutor = $this->createMock(QueryExecutor::class);
            $rebuildExecutor->method('execute')->willReturnCallback(
                function (Query $query) use (&$rebuildQueries): PDOStatement {
                    $rebuildQueries[] = $query;

                    return $this->createMock(PDOStatement::class);
                }
            );

            $selectBuilder = $this->createMock(RDBSelectBuilder::class);
            $selectBuilder->method('sth')->willReturnSelf();
            $selectBuilder->method('where')->willReturnSelf();
            $selectBuilder->method('find')->willReturn(new EntityCollection([], 'DocumentFolder'));

            $rdbRepo = $this->createMock(RDBRepository::class);
            $rdbRepo->method('sth')->willReturn($selectBuilder);

            $rebuildEm = $this->createMock(EntityManager::class);
            $rebuildEm->method('getQueryBuilder')->willReturn(new QueryBuilder());
            $rebuildEm->method('getQueryExecutor')->willReturn($rebuildExecutor);
            $rebuildEm->method('getRDBRepository')->with('DocumentFolder')->willReturn($rdbRepo);

            $rebuilder = new RebuildPaths($rebuildEm);
            $processEntity = new ReflectionMethod(RebuildPaths::class, 'processEntity');
            $processEntity->invoke($rebuilder, $entity);

            $this->assertGreaterThanOrEqual(2, count($rebuildQueries));

            $rebuildMysqlSql = $composers['mysql']->compose($rebuildQueries[0]);
            $rebuildPgSql = $composers['pgsql']->compose($rebuildQueries[0]);

            $this->assertStringContainsString(
                $expectedMysqlLiterals[$badId] . ' AS `descendorId`',
                $rebuildMysqlSql,
                "R14-F5A MySQL: RebuildPaths must emit properly quoted string literal for ID {$badId}. Got: {$rebuildMysqlSql}"
            );
            $this->assertStringContainsString(
                $expectedPgLiterals[$badId] . ' AS "descendorId"',
                $rebuildPgSql,
                "R14-F5A PostgreSQL: RebuildPaths must emit properly quoted string literal for ID {$badId}. Got: {$rebuildPgSql}"
            );
            $this->assertStringNotContainsString(
                'CONCAT(',
                $rebuildMysqlSql,
                "R14-F5A: RebuildPaths must never compile function-like ID as a SQL function expression."
            );
        }
    }
}
