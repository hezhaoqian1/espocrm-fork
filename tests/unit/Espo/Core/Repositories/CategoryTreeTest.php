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

use Espo\Core\ApplicationState;
use Espo\Core\HookManager;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityFactory;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Repositories\CategoryTree;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\ORM\Entity;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Mapper\BaseMapper;
use Espo\ORM\Query\Insert;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\QueryComposer;
use Espo\ORM\TransactionManager;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CategoryTreeTest extends TestCase
{
    private const array CATEGORY_DEFS = [
        'attributes' => [
            'id' => ['type' => Entity::ID],
            'name' => ['type' => Entity::VARCHAR],
            'parentId' => ['type' => Entity::FOREIGN_ID],
            'order' => ['type' => Entity::INT],
        ],
        'relations' => [],
    ];

    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var BaseMapper&MockObject */
    private BaseMapper $mapper;
    /** @var QueryExecutor&MockObject */
    private QueryExecutor $queryExecutor;
    /** @var PDO&MockObject */
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->mapper = $this->getMockBuilder(BaseMapper::class)->disableOriginalConstructor()->getMock();
        $this->queryExecutor = $this->createMock(QueryExecutor::class);
        $this->pdo = $this->createMock(PDO::class);

        $this->entityManager->method('getMapper')->willReturn($this->mapper);
        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $this->entityManager->method('getQueryExecutor')->willReturn($this->queryExecutor);
        $this->entityManager->method('getTransactionManager')->willReturn(
            new TransactionManager($this->pdo, $this->createMock(QueryComposer::class))
        );
    }

    /**
     * @param ?array<int, string> $events
     * @return CategoryTree<CoreEntity>
     */
    private function createRepository(?array &$events = null): CategoryTree
    {
        $entityFactory = $this->createMock(EntityFactory::class);
        $metadata = $this->createMock(Metadata::class);
        $hookManager = $this->createMock(HookManager::class);

        if ($events !== null) {
            $hookManager->method('process')->willReturnCallback(
                function (string $target, string $type) use (&$events): void {
                    if ($type === 'lateAfterSave') {
                        $events[] = 'hook.lateAfterSave';
                    }
                }
            );
        }

        return new CategoryTree(
            'TestCategory',
            $this->entityManager,
            $entityFactory,
            $metadata,
            $hookManager,
            $this->createMock(ApplicationState::class),
            $this->createMock(RecordIdGenerator::class),
            $this->createMock(SystemUser::class),
            null,
        );
    }

    public function testSaveNewChildLocksParentAncestorsForUpdate(): void
    {
        $this->pdo->method('beginTransaction')->willReturn(true);
        $this->pdo->method('commit')->willReturn(true);

        /** @var Select[] $forUpdateQueries */
        $forUpdateQueries = [];

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('fetch')->willReturn(false);

        $this->queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use (&$forUpdateQueries, $stmt): PDOStatement {
                if ($query instanceof Select && $query->isForUpdate()) {
                    $forUpdateQueries[] = $query;
                }

                return $stmt;
            }
        );

        $entity = new CoreEntity('TestCategory', self::CATEGORY_DEFS, $this->entityManager);
        $entity->setMultiple(['id' => 'child-1', 'parentId' => 'parent-a', 'order' => 1]);

        $repo = $this->createRepository();
        $repo->save($entity);

        $this->assertNotEmpty($forUpdateQueries, 'Saving a new child category must lock parent ancestor path rows FOR UPDATE.');
        $pathLockQueries = array_values(array_filter(
            $forUpdateQueries,
            static fn (Select $query): bool => $query->getFrom() === 'TestCategoryPath'
        ));
        $this->assertNotEmpty($pathLockQueries, 'Must acquire FOR UPDATE lock on TestCategoryPath.');
        $where = $pathLockQueries[0]->getWhere();
        $this->assertNotNull($where);
        $this->assertStringContainsString('parent-a', json_encode($where->getRaw()) ?: '');
    }

    public function testReparentLocksBothNodeAndNewParentAncestorsForUpdate(): void
    {
        $this->pdo->method('beginTransaction')->willReturn(true);
        $this->pdo->method('commit')->willReturn(true);

        /** @var Select[] $forUpdateQueries */
        $forUpdateQueries = [];

        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('fetch')->willReturn(false);

        $this->queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use (&$forUpdateQueries, $stmt): PDOStatement {
                if ($query instanceof Select && $query->isForUpdate()) {
                    $forUpdateQueries[] = $query;
                }

                return $stmt;
            }
        );

        $entity = new CoreEntity('TestCategory', self::CATEGORY_DEFS, $this->entityManager);
        $entity->setMultiple(['id' => 'node-b', 'parentId' => 'old-parent', 'order' => 1]);
        $entity->setAsFetched();
        $entity->set('parentId', 'parent-a');

        $repo = $this->createRepository();
        $repo->save($entity);

        $this->assertNotEmpty($forUpdateQueries);
        $rawWhere = json_encode($forUpdateQueries[0]->getWhere()?->getRaw()) ?: '';
        $this->assertStringContainsString('node-b', $rawWhere, 'Lock query must cover moved node paths.');
        $this->assertStringContainsString('parent-a', $rawWhere, 'Lock query must also cover destination parent ancestor paths.');
    }

    public function testDeadlockInAfterSaveOnNewCategoryRetriesAsInsertNotUpdate(): void
    {
        $events = [];

        $this->pdo->expects($this->exactly(2))->method('beginTransaction')->willReturnCallback(
            function () use (&$events): bool {
                $events[] = 'tx.begin';

                return true;
            }
        );
        $this->pdo->method('inTransaction')->willReturn(true);
        $this->pdo->expects($this->once())->method('rollBack')->willReturnCallback(
            function () use (&$events): bool {
                $events[] = 'tx.rollback';

                return true;
            }
        );
        $this->pdo->expects($this->once())->method('commit')->willReturnCallback(
            function () use (&$events): bool {
                $events[] = 'tx.commit';

                return true;
            }
        );

        $this->mapper->expects($this->exactly(2))->method('insert');
        $this->mapper->expects($this->never())->method('update');

        $insertAttempts = 0;
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('fetch')->willReturn(false);

        $this->queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use (&$insertAttempts, $stmt): PDOStatement {
                if ($query instanceof Insert) {
                    $insertAttempts++;

                    if ($insertAttempts === 1) {
                        throw new DeadlockException('Simulated path insert deadlock');
                    }
                }

                return $stmt;
            }
        );

        $entity = new CoreEntity('TestCategory', self::CATEGORY_DEFS, $this->entityManager);
        $entity->setMultiple(['id' => 'new-cat-1', 'parentId' => 'parent-a', 'order' => 1]);

        $repo = $this->createRepository($events);
        $repo->save($entity);

        $this->assertSame(2, $insertAttempts);
        $this->assertSame(
            ['tx.begin', 'tx.rollback', 'tx.begin', 'tx.commit', 'hook.lateAfterSave'],
            $events,
            'lateAfterSave must execute once post-commit after deadlock retry.'
        );
        $this->assertFalse($entity->isNew(), 'Entity must be marked not-new after commit.');
        $this->assertFalse($entity->isBeingSaved(), 'Entity must not remain stuck in being-saved state.');
    }
}
