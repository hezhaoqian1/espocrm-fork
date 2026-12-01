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

namespace tests\unit\Espo\Core\Select\Where;

use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\ItemBuilder;
use Espo\Core\Select\Where\Scanner;
use Espo\Entities\Note;
use Espo\ORM\BaseEntity as Entity;
use Espo\ORM\Entity as OrmEntity;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Select as Query;
use Espo\ORM\Query\SelectBuilder as QueryBuilder;
use Espo\ORM\Type\RelationType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ScannerTest extends TestCase
{
    private $scanner;
    private $queryBuilder;
    private $entity;

    protected function setUp() : void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $this->scanner = new Scanner($entityManager);
        $entityType = 'Test';
        $this->queryBuilder = $this->createMock(QueryBuilder::class);

        $query = $this->createMock(Query::class);

        $query
            ->expects($this->any())
            ->method('getFrom')
            ->willReturn($entityType);

        $this->queryBuilder
            ->expects($this->any())
            ->method('build')
            ->willReturn($query);

        $this->entity = $this->createMock(Entity::class);

        $entityManager
            ->expects($this->any())
            ->method('getNewEntity')
            ->with($entityType)
            ->willReturn($this->entity);
    }

    public function testApplyLeftJoins1(): void
    {
        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [
                [
                    'type' => 'equals',
                    'attribute' => 'test1',
                    'value' => 'value',
                ],
                [
                    'type' => 'equals',
                    'attribute' => 'TEST:(link2.test2)',
                    'value' => 'value',
                ],
                [
                    'type' => 'equals',
                    'attribute' => 'link3.test3',
                    'value' => 'value',
                ],
                [
                    'type' => 'equals',
                    'attribute' => 'test4',
                    'value' => 'value',
                ],
            ],
        ]);

        $this->entity
            ->expects($this->any())
            ->method('hasRelation')
            ->willReturnMap(
                [
                    ['link1', true],
                    ['link2', true],
                    ['link3', true],
                ]
            );

        $c = $this->exactly(3);

        $this->queryBuilder
            ->expects($c)
            ->method('leftJoin')
            ->willReturnCallback(function ($link) use ($c) {
                if ($c->numberOfInvocations() === 1) {
                    $this->assertEquals('link2', $link);
                }

                if ($c->numberOfInvocations() === 2) {
                    $this->assertEquals('link3', $link);
                }

                if ($c->numberOfInvocations() === 3) {
                    $this->assertEquals('link4', $link);
                }

                return $this->queryBuilder;
            });

        /*$this->queryBuilder
            ->expects($this->once())
            ->method('distinct');*/

        $this->entity
            ->expects($this->any())
            ->method('getAttributeType')
            ->willReturnMap(
                [
                    ['test1', OrmEntity::VARCHAR],
                    ['test4', OrmEntity::FOREIGN],
                ]
            );

        $this->entity
            ->expects($this->any())
            ->method('getRelationType')
            ->willReturnMap(
                [
                    ['link2', OrmEntity::HAS_MANY],
                    ['link3', OrmEntity::BELONGS_TO],
                ]
            );

        $this->entity
            ->expects($this->any())
            ->method('getAttributeParam')
            ->willReturnMap(

                    [
                        ['test4', 'relation', 'link4'],
                    ]

            );

        $this->scanner->apply($this->queryBuilder, $item);
    }

    public function testHasRelatedMany(): void
    {
        $em = $this->createMock(EntityManager::class);
        $entity = $this->createMock(Entity::class);

        $em->expects($this->once())
            ->method('getNewEntity')
            ->willReturn($entity);

        $entity
            ->expects($this->any())
            ->method('hasRelation')
            ->willReturnMap(
                [
                    ['link2', true],
                    ['link3', true],
                ]
            );

        $entity
            ->expects($this->any())
            ->method('getRelationType')
            ->willReturnMap(
                [
                    ['link2', RelationType::HAS_MANY],
                    ['link3', RelationType::BELONGS_TO],
                ]
            );

        $scanner = new Scanner($em);

        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [
                [
                    'type' => 'equals',
                    'attribute' => 'test1',
                    'value' => 'value',
                ],
                [
                    'type' => 'equals',
                    'attribute' => 'TEST:(link2.test2)',
                    'value' => 'value',
                ],
                [
                    'type' => 'equals',
                    'attribute' => 'link3.test3',
                    'value' => 'value',
                ],
            ],
        ]);

        $this->assertTrue($scanner->hasRelatedMany('Test', $item));

        $item = Item::fromRaw([
            'type' => 'and',
            'value' => [
                [
                    'type' => 'equals',
                    'attribute' => 'link3.test3',
                    'value' => 'value',
                ],
            ],
        ]);

        $this->assertFalse($scanner->hasRelatedMany('Test', $item));
    }

    #[DataProvider('hasAttributeDataProvider')]
    public function testHasAttribute(Item $item, string $attribute, bool $expected): void
    {
        $scanner = new Scanner(
            entityManager: $this->createMock(EntityManager::class),
        );

        $this->assertEquals($expected, $scanner->hasAttribute($item, $attribute));
    }

    /**
     * @return array{Item, string, bool}[]
     */
    public static function hasAttributeDataProvider(): array
    {
        return [
            [
                ItemBuilder::create()
                    ->setType(Item\Type::AND)
                    ->setItemList([
                        ItemBuilder::create()
                            ->setAttribute(Note::FIELD_DATA)
                            ->setType(Item\Type::IS_NULL)
                            ->build()
                    ])
                    ->build(),
                Note::FIELD_DATA,
                true,
            ],
            [
                ItemBuilder::create()
                    ->setType(Item\Type::AND)
                    ->setItemList([
                        ItemBuilder::create()
                            ->setAttribute(Note::FIELD_TYPE)
                            ->setType(Item\Type::IS_NULL)
                            ->build()
                    ])
                    ->build(),
                Note::FIELD_DATA,
                false,
            ],
        ];
    }

    public function testR15F1ExpressionTrailingColonParityAndNoInfiniteRecursionOnLeadingColon(): void
    {
        // 1. QA 04:05 MEDIUM: Type::EXPRESSION with single trailing ':' must match Checker parity
        //    for both hasRelatedMany() and apply() (LEFT JOIN link2).
        $this->entity
            ->method('hasRelation')
            ->willReturnMap([
                ['link2', true],
            ]);
        $this->entity
            ->method('getRelationType')
            ->willReturnMap([
                ['link2', RelationType::HAS_MANY],
            ]);

        $joined = [];
        $this->queryBuilder
            ->method('leftJoin')
            ->willReturnCallback(function (string $link) use (&$joined) {
                $joined[] = $link;

                return $this->queryBuilder;
            });

        $exprItem1 = Item::fromRaw([
            'type' => 'expression',
            'attribute' => "EQUAL:(link2.test2, 'Demo'):",
        ]);
        $exprItem2 = Item::fromRaw([
            'type' => 'expression',
            'attribute' => 'link2.test2:',
        ]);

        $this->assertTrue(
            $this->scanner->hasRelatedMany('Test', $exprItem1),
            "QA 04:05: hasRelatedMany() must strip single trailing ':' on Type::EXPRESSION function."
        );
        $this->assertTrue(
            $this->scanner->hasRelatedMany('Test', $exprItem2),
            "QA 04:05: hasRelatedMany() must strip single trailing ':' on Type::EXPRESSION relation attribute."
        );

        $this->scanner->apply($this->queryBuilder, $exprItem1);
        $this->scanner->apply($this->queryBuilder, $exprItem2);

        $this->assertSame(
            ['link2', 'link2'],
            $joined,
            "QA 04:05: Scanner::apply() must apply LEFT JOIN for Type::EXPRESSION with single trailing ':'."
        );

        // 2. R15-F1 / QA 04:05: Leading-colon attributes (':name', ' :foo', ':(link2.test2)',
        //    'CONCAT:(link2.test2, :foo)') must NEVER cause infinite recursion OOM in Scanner::apply().
        //    Run in an isolated 64M PHP subprocess so a pre-fix OOM becomes a clean assertion failure.
        $repoRoot = realpath(__DIR__ . '/../../../../../..');
        $this->assertNotFalse($repoRoot);
        $autoload = str_replace('\\', '/', $repoRoot . '/vendor/autoload.php');
        $probeScript = <<<'PHP'
require '__AUTOLOAD__';
$entity = new Espo\ORM\BaseEntity('Test', [
    'attributes' => ['name' => ['type' => 'varchar']],
    'relations' => ['link2' => ['type' => 'hasMany', 'entity' => 'Other']],
]);
$em = new class ($entity) extends Espo\ORM\EntityManager {
    public function __construct(private Espo\ORM\BaseEntity $e) {}
    public function getNewEntity(string $entityType): Espo\ORM\Entity { return $this->e; }
};
$scanner = new Espo\Core\Select\Where\Scanner($em);
foreach ([':name', ' :foo', ':(link2.test2)', 'CONCAT:(link2.test2, :foo)'] as $attr) {
    $qb = Espo\ORM\Query\SelectBuilder::create()->from('Test');
    $scanner->apply($qb, Espo\Core\Select\Where\Item::fromRaw(['type' => 'equals', 'attribute' => $attr, 'value' => 'x']));
}
echo 'OK_NO_RECURSION';
PHP;
        $probeScript = str_replace('__AUTOLOAD__', $autoload, $probeScript);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open([PHP_BINARY, '-d', 'memory_limit=64M', '-r', $probeScript], $descriptors, $pipes);
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        $this->assertSame(
            0,
            $exitCode,
            "R15-F1: Scanner::apply() must not crash/OOM on leading-colon attributes. stderr: {$stderr}"
        );
        $this->assertSame('OK_NO_RECURSION', trim((string) $stdout));
    }
}
