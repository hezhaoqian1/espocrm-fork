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

namespace tests\unit\Espo\Repositories;

use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityFactory as CoreEntityFactory;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Entities\ArrayValue as ArrayValueEntity;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Defs\Params\FieldParam;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Repositories\ArrayValue as ArrayValueRepository;
use PHPUnit\Framework\TestCase;

class ArrayValueTest extends TestCase
{
    /**
     * @param array<int, array{id: string, value: ?string}> $existingRows
     * @param mixed[] $newValues
     * @return array{deleted: string[], inserted: string[]}
     */
    private function runStore(array $existingRows, array $newValues, bool $isNew = false, int $maxLength = 100): array
    {
        $deleted = [];
        $inserted = [];

        $fieldDefs = $this->createMock(FieldDefs::class);
        $fieldDefs->method('getParam')->with(FieldParam::MAX_LENGTH)->willReturn($maxLength);

        $arrayValueEntityDefs = $this->createMock(EntityDefs::class);
        $arrayValueEntityDefs->method('getField')->with(ArrayValueEntity::FIELD_VALUE)->willReturn($fieldDefs);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with(ArrayValueEntity::ENTITY_TYPE)->willReturn($arrayValueEntityDefs);

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('run')->willReturnCallback(static function (callable $fn): void {
            $fn();
        });

        $em = $this->createMock(CoreEntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getTransactionManager')->willReturn($tm);

        $existingEntities = [];
        foreach ($existingRows as $row) {
            $item = new ArrayValueEntity(ArrayValueEntity::ENTITY_TYPE, [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'entityType' => ['type' => Entity::VARCHAR],
                    'entityId' => ['type' => Entity::FOREIGN_ID],
                    'attribute' => ['type' => Entity::VARCHAR],
                    'value' => ['type' => Entity::VARCHAR],
                ],
                'relations' => [],
            ]);
            $item->set(['id' => $row['id'], 'value' => $row['value']]);
            $item->setAsFetched();
            $existingEntities[] = $item;
        }

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->method('where')->willReturnSelf();
        $selectBuilder->method('forUpdate')->willReturnSelf();
        $selectBuilder->method('find')->willReturn(new EntityCollection($existingEntities));

        $ef = $this->createMock(CoreEntityFactory::class);

        $repo = new class (
            ArrayValueEntity::ENTITY_TYPE,
            $em,
            $ef,
            $selectBuilder,
            $deleted,
            $inserted,
        ) extends ArrayValueRepository {
            /**
             * @param string[] $deleted
             * @param string[] $inserted
             */
            public function __construct(
                string $entityType,
                CoreEntityManager $entityManager,
                CoreEntityFactory $entityFactory,
                private RDBSelectBuilder $sb,
                private array &$deletedRef,
                private array &$insertedRef,
            ) {
                RDBRepository::__construct($entityType, $entityManager, $entityFactory);
                $this->hooksDisabled = true;
            }

            /**
             * @param array<int, mixed>|string $select
             * @return RDBSelectBuilder<ArrayValueEntity>
             */
            public function select($select = [], ?string $alias = null): RDBSelectBuilder
            {
                /** @var RDBSelectBuilder<ArrayValueEntity> */
                return $this->sb;
            }

            public function getNew(): ArrayValueEntity
            {
                return new ArrayValueEntity(ArrayValueEntity::ENTITY_TYPE, [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'entityType' => ['type' => Entity::VARCHAR],
                        'entityId' => ['type' => Entity::FOREIGN_ID],
                        'attribute' => ['type' => Entity::VARCHAR],
                        'value' => ['type' => Entity::VARCHAR],
                    ],
                    'relations' => [],
                ]);
            }

            public function deleteFromDb(string $id, bool $onlyDeleted = false): void
            {
                $this->deletedRef[] = $id;
            }

            public function save(Entity $entity, array $options = []): void
            {
                $val = $entity->get(ArrayValueEntity::FIELD_VALUE);
                if (is_string($val)) {
                    $this->insertedRef[] = $val;
                }
            }
        };

        $entity = new CoreEntity('Account', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'tags' => [
                    'type' => Entity::JSON_ARRAY,
                    'storeArrayValues' => true,
                ],
            ],
            'relations' => [],
        ]);
        $entity->set('id', 'acc-1');
        if (!$isNew) {
            $entity->setAsFetched();
        }
        $entity->set('tags', $newValues);

        $repo->storeEntityAttribute($entity, 'tags');

        return [
            'deleted' => $deleted,
            'inserted' => $inserted,
        ];
    }

    public function testR20F4StrictStringComparisonPreDiffTruncationAndMixedArraySafety(): void
    {
        // 1. Loose in_array() trap: ['007'] -> ['7'] MUST delete '007' and insert '7'.
        $res1 = $this->runStore([['id' => 'row-1', 'value' => '007']], ['7']);
        $this->assertSame(['row-1'], $res1['deleted'], 'R20-F4: Updating "007" -> "7" must delete stale "007".');
        $this->assertSame(['7'], $res1['inserted'], 'R20-F4: Updating "007" -> "7" must insert "7".');

        // 2. Adding numerically-equivalent string: ['007'] -> ['007', '7'] MUST keep '007' and insert '7'.
        $res2 = $this->runStore([['id' => 'row-1', 'value' => '007']], ['007', '7']);
        $this->assertSame([], $res2['deleted']);
        $this->assertSame(['7'], $res2['inserted'], 'R20-F4: Adding "7" alongside "007" must not be skipped.');

        // 3. Scientific-notation numeric-string equivalence: ['1e2'] -> ['100'].
        $res3 = $this->runStore([['id' => 'row-1', 'value' => '1e2']], ['100']);
        $this->assertSame(['row-1'], $res3['deleted']);
        $this->assertSame(['100'], $res3['inserted']);

        // 4. Two values >100 chars sharing the same 100-char prefix must deduplicate AFTER truncation (1 row, not 2).
        $prefix = str_repeat('a', 100);
        $res4 = $this->runStore([], [$prefix . 'X', $prefix . 'Y'], isNew: true);
        $this->assertSame([$prefix], $res4['inserted'], 'R20-F4: Shared-prefix overlong strings must deduplicate after truncation.');

        // 5. Re-saving an unchanged >100-char value must trigger 0 deletes and 0 inserts (stable diff).
        $res5 = $this->runStore([['id' => 'row-long', 'value' => $prefix]], [$prefix . 'Z']);
        $this->assertSame([], $res5['deleted'], 'R20-F4: Pre-diff truncation must match existing truncated DB value.');
        $this->assertSame([], $res5['inserted']);

        // 6. Existing duplicate rows in DB for same value must be cleaned up (keep first, delete duplicates).
        $res6 = $this->runStore(
            [
                ['id' => 'dup-1', 'value' => 'vip'],
                ['id' => 'dup-2', 'value' => 'vip'],
                ['id' => 'null-row', 'value' => null],
            ],
            ['vip']
        );
        $this->assertSame(['dup-2', 'null-row'], $res6['deleted'], 'R20-F4: Duplicate and null DB rows must be pruned.');
        $this->assertSame([], $res6['inserted']);

        // 7. Mixed non-string values [1, '1', ['nested'], null] must NOT drop '1' or trigger PHP Array-to-string warning.
        $res7 = $this->runStore([], [1, '1', ['nested'], null], isNew: true);
        $this->assertSame(['1'], $res7['inserted'], 'R20-F4: Non-string elements must be ignored before deduplication so "1" is not lost.');
    }
}
