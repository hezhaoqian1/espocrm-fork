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

namespace tests\unit\Espo\Hooks\Pipeline;

use Espo\Entities\Pipeline;
use Espo\Hooks\Pipeline\Order as PipelineOrderHook;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\Tools\Pipeline\MoveService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class OrderTest extends TestCase
{
    public function testBeforeSaveUsesSingleMaxAggregateAndIgnoresNullOrMissingEntityType(): void
    {
        $executedQueries = [];

        $sthOpp = $this->createMock(PDOStatement::class);
        $sthOpp->expects($this->once())->method('fetch')->with(PDO::FETCH_ASSOC)->willReturn(['max' => '2']);
        $sthOpp->expects($this->once())->method('closeCursor')->willReturn(true);

        $sthLead = $this->createMock(PDOStatement::class);
        $sthLead->expects($this->once())->method('fetch')->with(PDO::FETCH_ASSOC)->willReturn(['max' => null]);
        $sthLead->expects($this->once())->method('closeCursor')->willReturn(true);

        $call = 0;
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Select $query) use (&$executedQueries, &$call, $sthOpp, $sthLead): PDOStatement {
                $executedQueries[] = $query;
                $call++;

                return $call === 1 ? $sthOpp : $sthLead;
            });

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);

        $moveService = $this->createMock(MoveService::class);
        $moveService->expects($this->never())->method('reOrder');

        $hook = new PipelineOrderHook($em, $moveService);

        $newOpp = $this->makePipeline(['name' => 'New Opp', 'entityType' => 'Opportunity'], $em);
        $hook->beforeSave($newOpp, SaveOptions::fromAssoc([]));
        $this->assertSame(3, $newOpp->getOrder());
        $this->assertSame(Pipeline::ENTITY_TYPE, $executedQueries[0]->getFrom());
        $this->assertSame([], $executedQueries[0]->getGroup());
        $this->assertSame([], $executedQueries[0]->getOrder());
        $this->assertCount(1, $executedQueries[0]->getSelect());
        $this->assertSame('max', $executedQueries[0]->getSelect()[0]->getAlias());
        $this->assertSame(
            Expr::max(Expr::column(Pipeline::FIELD_ORDER))->getValue(),
            $executedQueries[0]->getSelect()[0]->getExpression()->getValue()
        );
        $this->assertSame(
            [Pipeline::FIELD_ENTITY_TYPE => 'Opportunity'],
            $executedQueries[0]->getWhere()?->getRawValue()
        );

        $newLead = $this->makePipeline(['name' => 'First Lead', 'entityType' => 'Lead'], $em);
        $hook->beforeSave($newLead, SaveOptions::fromAssoc([]));
        $this->assertSame(1, $newLead->getOrder());
        $this->assertSame(
            [Pipeline::FIELD_ENTITY_TYPE => 'Lead'],
            $executedQueries[1]->getWhere()?->getRawValue()
        );

        // Null entityType returns cleanly without TypeError or DB query.
        $orphan = $this->makePipeline(['name' => 'Orphan', 'entityType' => null], $em);
        $hook->beforeSave($orphan, SaveOptions::fromAssoc([]));
        $this->assertNull($orphan->get('order'));
    }

    public function testBeforeSaveCompactsAtIntMaxBeforeIncrementAndAfterRemoveCallsReOrder(): void
    {
        $sthMax = $this->createMock(PDOStatement::class);
        $sthMax->expects($this->once())->method('fetch')->with(PDO::FETCH_ASSOC)->willReturn(['max' => '2147483647']);
        $sthMax->expects($this->once())->method('closeCursor')->willReturn(true);

        $sthCompacted = $this->createMock(PDOStatement::class);
        $sthCompacted->expects($this->once())->method('fetch')->with(PDO::FETCH_ASSOC)->willReturn(['max' => '2']);
        $sthCompacted->expects($this->once())->method('closeCursor')->willReturn(true);

        $events = [];
        $call = 0;
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Select $query) use (&$call, &$events, $sthMax, $sthCompacted): PDOStatement {
                $call++;
                $events[] = 'execute#' . $call;
                $this->assertSame([Pipeline::FIELD_ENTITY_TYPE => 'Opportunity'], $query->getWhere()?->getRawValue());

                return $call === 1 ? $sthMax : $sthCompacted;
            });

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);

        $moveService = $this->createMock(MoveService::class);
        $moveService->expects($this->exactly(2))
            ->method('reOrder')
            ->with(Pipeline::class)
            ->willReturnCallback(function () use (&$events): void {
                $events[] = 'reOrder';
            });

        $hook = new PipelineOrderHook($em, $moveService);

        $newPipeline = $this->makePipeline(['name' => 'After Max', 'entityType' => 'Opportunity'], $em);
        $hook->beforeSave($newPipeline, SaveOptions::fromAssoc([]));

        $this->assertSame(3, $newPipeline->getOrder());
        $this->assertSame(['execute#1', 'reOrder', 'execute#2'], $events);

        $existing = $this->makePipeline(['id' => 'p-1', 'entityType' => 'Opportunity'], $em);
        $existing->setAsFetched();
        $hook->afterRemove($existing, RemoveOptions::fromAssoc([]));
        $this->assertSame(['execute#1', 'reOrder', 'execute#2', 'reOrder'], $events);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function makePipeline(array $values, EntityManager $em): Pipeline
    {
        $pipeline = new Pipeline(
            Pipeline::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'entityType' => ['type' => Entity::VARCHAR],
                    'order' => ['type' => Entity::INT],
                ],
                'relations' => [],
            ],
            $em,
        );
        $pipeline->setMultiple($values);

        return $pipeline;
    }
}
