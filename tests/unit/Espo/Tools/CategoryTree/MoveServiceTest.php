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
 * Section 7(b) of the GNU Affero General Public License version 3.
 *
 * In accordance with Section 7(b) of the GNU Affero General Public License version 3,
 * these Appropriate Legal Notices must retain the display of the "EspoCRM" word.
 ************************************************************************/

namespace tests\unit\Espo\Tools\CategoryTree;

use Closure;
use Espo\Core\Acl;
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Controllers\RecordTree as RecordTreeController;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Select\SearchParams;
use Espo\Core\Templates\Entities\CategoryTree;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Repository\Option\SaveOption;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\Services\RecordTree as RecordTreeService;
use Espo\Tools\CategoryTree\Move\LoopReferenceChecker;
use Espo\Tools\CategoryTree\Move\MoveParams;
use Espo\Tools\CategoryTree\MoveService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class MoveServiceTest extends TestCase
{
    /**
     * @param array<string, mixed> $values
     */
    private function createCategory(
        string $entityType,
        string $id,
        array $values = [],
        bool $withOrder = true,
    ): CategoryTree {
        $attributes = [
            'id' => ['type' => AttributeType::ID],
            'name' => ['type' => AttributeType::VARCHAR],
            'parentId' => ['type' => AttributeType::FOREIGN_ID],
        ];

        $defaults = ['id' => $id, 'parentId' => null];

        if ($withOrder) {
            $attributes['order'] = ['type' => AttributeType::INT];
            $defaults['order'] = null;
        }

        $entity = new CategoryTree($entityType, ['attributes' => $attributes]);
        $entity->set(array_merge($defaults, $values));
        $entity->setAsFetched();

        return $entity;
    }

    /**
     * @param array<mixed, mixed> $where
     */
    private static function matchesWhere(CategoryTree $item, array $where): bool
    {
        foreach ($where as $key => $val) {
            if ($key === 'OR' && is_array($val)) {
                $any = false;
                foreach ($val as $subKey => $subVal) {
                    $clause = is_int($subKey) && is_array($subVal) ? $subVal : [$subKey => $subVal];
                    if (self::matchesWhere($item, $clause)) {
                        $any = true;
                        break;
                    }
                }
                if (!$any) {
                    return false;
                }
                continue;
            }

            if ($key === 'id') {
                $ids = is_array($val) ? $val : [$val];
                if (!in_array($item->getId(), $ids, true)) {
                    return false;
                }
                continue;
            }

            if ($key === 'parentId') {
                if ($item->get('parentId') !== $val) {
                    return false;
                }
                continue;
            }
        }

        return true;
    }

    /**
     * @param array<string, CategoryTree> $store
     * @param list<array{id: string, parentId: mixed, order: mixed, options: array<string, mixed>}> $savedLog
     * @param list<array<string, mixed>> $lockLog
     */
    private function createMoveContext(
        string $entityType,
        array &$store,
        ?Acl $acl = null,
        array &$savedLog = [],
        array &$lockLog = [],
        bool $simulateSetOrderToEnd = false,
    ): MoveService {
        $tm = $this->createMock(TransactionManager::class);
        $tm->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')->willReturnCallback(
            function (array $where) use ($entityType, &$store, &$lockLog): RDBSelectBuilder {
                $orderedBy = null;
                $isForUpdate = false;

                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('order')->willReturnCallback(
                    static function (string $col) use ($sb, &$orderedBy): RDBSelectBuilder {
                        $orderedBy = $col;

                        return $sb;
                    }
                );
                $sb->method('forUpdate')->willReturnCallback(
                    static function () use ($sb, &$isForUpdate): RDBSelectBuilder {
                        $isForUpdate = true;

                        return $sb;
                    }
                );
                $sb->method('find')->willReturnCallback(
                    static function () use ($entityType, &$store, $where, &$orderedBy, &$isForUpdate, &$lockLog): EntityCollection {
                        $lockLog[] = [
                            'where' => $where,
                            'order' => $orderedBy,
                            'forUpdate' => $isForUpdate,
                        ];

                        /** @var list<Entity> $result */
                        $result = [];
                        foreach ($store as $item) {
                            if (self::matchesWhere($item, $where)) {
                                $result[] = $item;
                            }
                        }

                        if ($orderedBy === 'id') {
                            usort($result, static fn (Entity $a, Entity $b): int => strcmp($a->getId(), $b->getId()));
                        }

                        return new EntityCollection($result, $entityType);
                    }
                );
                $sb->method('findOne')->willReturnCallback(
                    static function () use (&$store, $where, &$isForUpdate, &$lockLog): ?CategoryTree {
                        $lockLog[] = [
                            'where' => $where,
                            'forUpdate' => $isForUpdate,
                            'single' => true,
                        ];
                        $id = $where['id'] ?? null;

                        return is_string($id) ? ($store[$id] ?? null) : null;
                    }
                );

                return $sb;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getRDBRepository')->with($entityType)->willReturn($repo);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?CategoryTree => $store[$id] ?? null
        );
        $em->method('saveEntity')->willReturnCallback(
            static function (Entity $e, array $options = []) use (&$store, &$savedLog, $simulateSetOrderToEnd): void {
                if (
                    $simulateSetOrderToEnd &&
                    $e->hasAttribute('order') &&
                    $e->get('order') === null &&
                    empty($options[SaveOption::SKIP_ALL])
                ) {
                    $maxOrder = 0;
                    foreach ($store as $existing) {
                        if ($existing->get('parentId') === $e->get('parentId') && is_int($existing->get('order'))) {
                            $maxOrder = max($maxOrder, $existing->get('order'));
                        }
                    }
                    $e->set('order', $maxOrder + 1);
                }

                if ($e instanceof CategoryTree) {
                    $store[$e->getId()] = $e;
                }
                $savedLog[] = [
                    'id' => $e->getId(),
                    'parentId' => $e->get('parentId'),
                    'order' => $e->hasAttribute('order') ? $e->get('order') : null,
                    'options' => $options,
                ];
            }
        );

        if ($acl === null) {
            $acl = $this->createMock(Acl::class);
            $acl->method('checkEntityEdit')->willReturn(true);
            $acl->method('checkEntityRead')->willReturn(true);
            $acl->method('checkAdmin')->willReturn(false);
            $acl->method('getScopeForbiddenFieldList')->willReturn([]);
            $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
            $acl->method('getScopeRestrictedFieldList')->willReturn([]);
            $acl->method('getScopeRestrictedAttributeList')->willReturn([]);
            $acl->method('getMapData')->willReturn((object) ['fieldTable' => (object) []]);
        }

        $checker = new LoopReferenceChecker($em);

        return new MoveService($em, $acl, $checker);
    }

    public function testLoopReferenceCheckerBlocksSelfReferenceAndPreExistingCycles(): void
    {
        $a = $this->createCategory('DocumentFolder', 'a', ['parentId' => null]);
        $b = $this->createCategory('DocumentFolder', 'b', ['parentId' => 'c']);
        $c = $this->createCategory('DocumentFolder', 'c', ['parentId' => 'b']);
        $child = $this->createCategory('DocumentFolder', 'child', ['parentId' => 'a']);

        $store = ['a' => $a, 'b' => $b, 'c' => $c, 'child' => $child];
        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?CategoryTree => $store[$id] ?? null
        );

        $checker = new LoopReferenceChecker($em);

        // 1. Self-reference (a into a) must throw Forbidden.
        $threwSelf = false;
        try {
            $checker->check($a, $a);
        } catch (Forbidden) {
            $threwSelf = true;
        }
        $this->assertTrue($threwSelf, 'LoopReferenceChecker must reject self-reference ($reference->id === $entity->id).');

        // 2. Pre-existing cycle (b <-> c) must throw Forbidden without infinite recursion / stack overflow.
        $threwCycle = false;
        try {
            $checker->check($a, $b);
        } catch (Forbidden) {
            $threwCycle = true;
        }
        $this->assertTrue($threwCycle, 'LoopReferenceChecker must terminate safely with Forbidden on pre-existing DB cycle.');

        // 3. Descendant reference (a into child where child.parentId = a) throws Forbidden.
        $threwDescendant = false;
        try {
            $checker->check($a, $child);
        } catch (Forbidden) {
            $threwDescendant = true;
        }
        $this->assertTrue($threwDescendant);

        // 4. forUpdate mode locks ancestor rows via RDBRepository->forUpdate().
        $grandparent = $this->createCategory('DocumentFolder', 'gp', ['parentId' => null]);
        $parent = $this->createCategory('DocumentFolder', 'p', ['parentId' => 'gp']);
        $leaf = $this->createCategory('DocumentFolder', 'leaf', ['parentId' => null]);
        $storeLock = ['gp' => $grandparent, 'p' => $parent, 'leaf' => $leaf];
        $ancestorLocks = [];
        $svcLock = $this->createMoveContext('DocumentFolder', $storeLock, lockLog: $ancestorLocks);
        $svcLock->move($leaf, new MoveParams(type: MoveParams::TYPE_INTO, referenceId: 'p'));
        $gpLocked = false;
        foreach ($ancestorLocks as $entry) {
            if (($entry['where']['id'] ?? null) === 'gp' && ($entry['forUpdate'] ?? false) === true) {
                $gpLocked = true;
            }
        }
        $this->assertTrue($gpLocked, 'LoopReferenceChecker in MoveService must acquire FOR UPDATE on ancestor rows.');
    }

    public function testMoveServiceEnforcesSelfCycleRefReadSiblingEditFieldAclAndNormalization(): void
    {
        // 1. TYPE_INTO self (A into A) throws Forbidden with 0 saves.
        $a = $this->createCategory('DocumentFolder', 'a', ['parentId' => null, 'order' => 1]);
        $store1 = ['a' => $a];
        $saved1 = [];
        $svc1 = $this->createMoveContext('DocumentFolder', $store1, savedLog: $saved1);

        $threwSelf = false;
        try {
            $svc1->move($a, new MoveParams(type: MoveParams::TYPE_INTO, referenceId: 'a'));
        } catch (Forbidden) {
            $threwSelf = true;
        }
        $this->assertTrue($threwSelf, 'MoveService TYPE_INTO self must throw Forbidden.');
        $this->assertSame([], $saved1);

        // 2. TYPE_INTO with empty-string referenceId normalizes parentId to null (not "").
        $child = $this->createCategory('DocumentFolder', 'child', ['parentId' => 'a', 'order' => 1]);
        $store2 = ['a' => $a, 'child' => $child];
        $saved2 = [];
        $svc2 = $this->createMoveContext('DocumentFolder', $store2, savedLog: $saved2);
        $svc2->move($child, new MoveParams(type: MoveParams::TYPE_INTO, referenceId: ''));
        $this->assertCount(1, $saved2);
        $this->assertNull($saved2[0]['parentId'], 'Empty string referenceId must normalize to null.');

        // 3. TYPE_AFTER with unreadable reference throws Forbidden before any DB write.
        $own = $this->createCategory('DocumentFolder', 'own', ['parentId' => null, 'order' => 1]);
        $victimRef = $this->createCategory('DocumentFolder', 'victim', ['parentId' => null, 'order' => 2]);
        $store3 = ['own' => $own, 'victim' => $victimRef];
        $saved3 = [];

        $aclNoRefRead = $this->createMock(Acl::class);
        $aclNoRefRead->method('checkEntityEdit')->willReturnCallback(static fn (Entity $e): bool => $e->getId() === 'own');
        $aclNoRefRead->method('checkEntityRead')->willReturnCallback(static fn (Entity $e): bool => $e->getId() === 'own');
        $aclNoRefRead->method('checkAdmin')->willReturn(false);
        $aclNoRefRead->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclNoRefRead->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoRefRead->method('getScopeRestrictedFieldList')->willReturn([]);
        $aclNoRefRead->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclNoRefRead->method('getMapData')->willReturn((object) ['fieldTable' => (object) []]);

        $svc3 = $this->createMoveContext('DocumentFolder', $store3, acl: $aclNoRefRead, savedLog: $saved3);
        $threwRefRead = false;
        try {
            $svc3->move($own, new MoveParams(type: MoveParams::TYPE_AFTER, referenceId: 'victim'));
        } catch (Forbidden) {
            $threwRefRead = true;
        }
        $this->assertTrue($threwRefRead, 'Moving relative to unreadable reference must throw Forbidden.');
        $this->assertSame([], $saved3);

        // 4. TYPE_BEFORE where an uneditable sibling would have its order modified throws Forbidden with 0 saves.
        $s1 = $this->createCategory('DocumentFolder', 's1', ['parentId' => null, 'order' => 1]);
        $s2 = $this->createCategory('DocumentFolder', 's2', ['parentId' => null, 'order' => 2]);
        $s3 = $this->createCategory('DocumentFolder', 's3', ['parentId' => null, 'order' => 3]);
        $store4 = ['s1' => $s1, 's2' => $s2, 's3' => $s3];
        $saved4 = [];

        $aclNoSiblingEdit = $this->createMock(Acl::class);
        $aclNoSiblingEdit->method('checkEntityRead')->willReturn(true);
        $aclNoSiblingEdit->method('checkEntityEdit')->willReturnCallback(static fn (Entity $e): bool => $e->getId() === 's3');
        $aclNoSiblingEdit->method('checkAdmin')->willReturn(false);
        $aclNoSiblingEdit->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclNoSiblingEdit->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoSiblingEdit->method('getScopeRestrictedFieldList')->willReturn([]);
        $aclNoSiblingEdit->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclNoSiblingEdit->method('getMapData')->willReturn((object) ['fieldTable' => (object) []]);

        $svc4 = $this->createMoveContext('DocumentFolder', $store4, acl: $aclNoSiblingEdit, savedLog: $saved4);
        $threwSibEdit = false;
        try {
            $svc4->move($s3, new MoveParams(type: MoveParams::TYPE_BEFORE, referenceId: 's1'));
        } catch (Forbidden) {
            $threwSibEdit = true;
        }
        $this->assertTrue($threwSibEdit, 'Reordering that changes order of an uneditable sibling must throw Forbidden.');
        $this->assertSame([], $saved4);

        // 5. Forbidden parent EDIT ACL blocks changing parentId; Role fieldTable order edit=no blocks reorder;
        //    entityDefs-only readOnly order (e.g. KnowledgeBaseCategory) is allowed when Role permits.
        $aclNoParentEdit = $this->createMock(Acl::class);
        $aclNoParentEdit->method('checkEntityEdit')->willReturn(true);
        $aclNoParentEdit->method('checkEntityRead')->willReturn(true);
        $aclNoParentEdit->method('checkAdmin')->willReturn(false);
        $aclNoParentEdit->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $s, string $a = Table::ACTION_READ): array => $a === Table::ACTION_EDIT ? ['parent'] : []
        );
        $aclNoParentEdit->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoParentEdit->method('getScopeRestrictedFieldList')->willReturn([]);
        $aclNoParentEdit->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclNoParentEdit->method('getMapData')->willReturn((object) ['fieldTable' => (object) []]);

        $pTarget = $this->createCategory('DocumentFolder', 'p-target', ['parentId' => null]);
        $node = $this->createCategory('DocumentFolder', 'node', ['parentId' => null]);
        $store5 = ['p-target' => $pTarget, 'node' => $node];
        $saved5 = [];
        $svc5 = $this->createMoveContext('DocumentFolder', $store5, acl: $aclNoParentEdit, savedLog: $saved5);
        $threwParentEdit = false;
        try {
            $svc5->move($node, new MoveParams(type: MoveParams::TYPE_INTO, referenceId: 'p-target'));
        } catch (Forbidden) {
            $threwParentEdit = true;
        }
        $this->assertTrue($threwParentEdit, 'Changing parentId without parent EDIT ACL must throw Forbidden.');
        $this->assertSame([], $saved5);

        $aclRoleOrderNo = $this->createMock(Acl::class);
        $aclRoleOrderNo->method('checkEntityEdit')->willReturn(true);
        $aclRoleOrderNo->method('checkEntityRead')->willReturn(true);
        $aclRoleOrderNo->method('checkAdmin')->willReturn(false);
        $aclRoleOrderNo->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclRoleOrderNo->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclRoleOrderNo->method('getScopeRestrictedFieldList')->willReturn([]);
        $aclRoleOrderNo->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclRoleOrderNo->method('getMapData')->willReturn((object) [
            'fieldTable' => (object) [
                'KnowledgeBaseCategory' => (object) [
                    'order' => (object) ['read' => Table::LEVEL_YES, 'edit' => Table::LEVEL_NO],
                ],
            ],
        ]);
        $k1 = $this->createCategory('KnowledgeBaseCategory', 'k1', ['parentId' => null, 'order' => 1]);
        $k2 = $this->createCategory('KnowledgeBaseCategory', 'k2', ['parentId' => null, 'order' => 2]);
        $kNullOrder = $this->createCategory('KnowledgeBaseCategory', 'kNull', ['parentId' => null, 'order' => null]);
        $store6 = ['k1' => $k1, 'k2' => $k2, 'kNull' => $kNullOrder];
        $svc6 = $this->createMoveContext('KnowledgeBaseCategory', $store6, acl: $aclRoleOrderNo);
        $threwOrderRole = false;
        try {
            $svc6->move($k2, new MoveParams(type: MoveParams::TYPE_BEFORE, referenceId: 'k1'));
        } catch (Forbidden) {
            $threwOrderRole = true;
        }
        $this->assertTrue($threwOrderRole, 'Role fieldTable order edit=no must block reorder.');

        // TYPE_INTO on an entity with order attribute (even when current order is null) must enforce Role order.edit=no.
        $threwIntoOrderRole = false;
        try {
            $svc6->move($kNullOrder, new MoveParams(type: MoveParams::TYPE_INTO, referenceId: 'k1'));
        } catch (Forbidden) {
            $threwIntoOrderRole = true;
        }
        $this->assertTrue($threwIntoOrderRole, 'TYPE_INTO on ordered category must enforce Role fieldTable order edit=no even when order is null.');

        // 6. Valid TYPE_BEFORE produces clean 1..3 orders using a SINGLE combined ORDER BY id FOR UPDATE query,
        //    saves moved entity WITHOUT SKIP_ALL (preserving path hooks) and siblings WITH SKIP_ALL => true.
        $u1 = $this->createCategory('KnowledgeBaseCategory', 'u1', ['parentId' => null, 'order' => 1]);
        $u2 = $this->createCategory('KnowledgeBaseCategory', 'u2', ['parentId' => null, 'order' => 2]);
        $u3 = $this->createCategory('KnowledgeBaseCategory', 'u3', ['parentId' => null, 'order' => 3]);
        $store7 = ['u1' => $u1, 'u2' => $u2, 'u3' => $u3];
        $lockLog7 = [];
        $saved7 = [];
        // Even when getScopeForbiddenFieldList(EDIT) returns ['order'] (simulating entityDefs.order.readOnly=true),
        // valid KnowledgeBaseCategory reorder succeeds when Role fieldTable & non-readOnly global restrictions allow.
        $aclKbAllowed = $this->createMock(Acl::class);
        $aclKbAllowed->method('checkEntityEdit')->willReturn(true);
        $aclKbAllowed->method('checkEntityRead')->willReturn(true);
        $aclKbAllowed->method('checkAdmin')->willReturn(false);
        $aclKbAllowed->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $s, string $a = Table::ACTION_READ): array => $a === Table::ACTION_EDIT ? ['order'] : []
        );
        $aclKbAllowed->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclKbAllowed->method('getScopeRestrictedFieldList')->willReturn([]);
        $aclKbAllowed->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclKbAllowed->method('getMapData')->willReturn((object) ['fieldTable' => (object) []]);

        $svc7 = $this->createMoveContext('KnowledgeBaseCategory', $store7, acl: $aclKbAllowed, savedLog: $saved7, lockLog: $lockLog7);
        $svc7->move($u3, new MoveParams(type: MoveParams::TYPE_BEFORE, referenceId: 'u1'));

        $this->assertSame(1, $store7['u3']->get('order'));
        $this->assertSame(2, $store7['u1']->get('order'));
        $this->assertSame(3, $store7['u2']->get('order'));
        $this->assertCount(1, $lockLog7, 'Same-parent reorder must lock all rows in a single combined ORDER BY id FOR UPDATE query.');
        $this->assertTrue($lockLog7[0]['forUpdate'], 'MoveService must acquire FOR UPDATE row locks.');
        $this->assertSame('id', $lockLog7[0]['order']);
        $this->assertSame('u3', $saved7[0]['id']);
        $this->assertEmpty($saved7[0]['options'][SaveOption::SKIP_ALL] ?? false, 'Moved entity must be saved without SKIP_ALL.');
        $this->assertTrue((bool) ($saved7[1]['options'][SaveOption::SKIP_ALL] ?? false), 'Renumbered siblings must be saved with SKIP_ALL.');

        // 7. Reference whose parentId points to missing/deleted parent throws NotFound (never skips ACL/loop check).
        $orphanRef = $this->createCategory('DocumentFolder', 'orphan-ref', ['parentId' => 'missing-parent', 'order' => 1]);
        $mover = $this->createCategory('DocumentFolder', 'mover', ['parentId' => null, 'order' => 2]);
        $store8 = ['orphan-ref' => $orphanRef, 'mover' => $mover];
        $svc8 = $this->createMoveContext('DocumentFolder', $store8);
        $threwMissingParent = false;
        try {
            $svc8->move($mover, new MoveParams(type: MoveParams::TYPE_AFTER, referenceId: 'orphan-ref'));
        } catch (NotFound) {
            $threwMissingParent = true;
        }
        $this->assertTrue($threwMissingParent, 'Missing target parent of reference must throw NotFound.');

        // 8. processInto() syncs persisted order populated by beforeSave/setOrderToEnd() back onto $originalEntity.
        $existingChild = $this->createCategory('KnowledgeBaseCategory', 'ec1', ['parentId' => 'dest', 'order' => 4]);
        $dest = $this->createCategory('KnowledgeBaseCategory', 'dest', ['parentId' => null, 'order' => 1]);
        $movedOrig = $this->createCategory('KnowledgeBaseCategory', 'moved', ['parentId' => null, 'order' => 2]);
        $movedLocked = $this->createCategory('KnowledgeBaseCategory', 'moved', ['parentId' => null, 'order' => 2]);
        $store9 = ['dest' => $dest, 'ec1' => $existingChild, 'moved' => $movedLocked];
        $svc9 = $this->createMoveContext('KnowledgeBaseCategory', $store9, simulateSetOrderToEnd: true);
        $svc9->move($movedOrig, new MoveParams(type: MoveParams::TYPE_INTO, referenceId: 'dest'));
        $this->assertSame('dest', $movedOrig->get('parentId'));
        $this->assertSame(5, $movedOrig->get('order'), 'Original entity must receive persisted order populated during saveEntity().');

        // 9. Legacy empty-string parentId ("") root siblings match cleanly and normalize updated parentId to null.
        $legacyRef = $this->createCategory('KnowledgeBaseCategory', 'l1', ['parentId' => '', 'order' => 1]);
        $legacyMove = $this->createCategory('KnowledgeBaseCategory', 'l2', ['parentId' => null, 'order' => 2]);
        $store10 = ['l1' => $legacyRef, 'l2' => $legacyMove];
        $svc10 = $this->createMoveContext('KnowledgeBaseCategory', $store10);
        $svc10->move($legacyMove, new MoveParams(type: MoveParams::TYPE_BEFORE, referenceId: 'l1'));
        $this->assertSame(1, $store10['l2']->get('order'));
        $this->assertSame(2, $store10['l1']->get('order'));
        $this->assertNull($store10['l1']->get('parentId'), 'Updated legacy empty-string root sibling must normalize parentId to null.');

        // 10. TYPE_AFTER relative to own child (parentA after childB where childB.parentId = parentA) throws Forbidden.
        $parentA = $this->createCategory('KnowledgeBaseCategory', 'parentA', ['parentId' => null, 'order' => 1]);
        $childB = $this->createCategory('KnowledgeBaseCategory', 'childB', ['parentId' => 'parentA', 'order' => 1]);
        $store11 = ['parentA' => $parentA, 'childB' => $childB];
        $saved11 = [];
        $svc11 = $this->createMoveContext('KnowledgeBaseCategory', $store11, savedLog: $saved11);
        $threwOwnChild = false;
        try {
            $svc11->move($parentA, new MoveParams(type: MoveParams::TYPE_AFTER, referenceId: 'childB'));
        } catch (Forbidden) {
            $threwOwnChild = true;
        }
        $this->assertTrue($threwOwnChild, 'TYPE_AFTER relative to own child must throw Forbidden.');
        $this->assertSame([], $saved11);

        // 11. CategoryTree without 'order' attribute (DocumentFolder): TYPE_INTO succeeds; TYPE_BEFORE throws Error.
        $dfParent = $this->createCategory('DocumentFolder', 'df-p', ['parentId' => null], withOrder: false);
        $dfChild = $this->createCategory('DocumentFolder', 'df-c', ['parentId' => null], withOrder: false);
        $store12 = ['df-p' => $dfParent, 'df-c' => $dfChild];
        $svc12 = $this->createMoveContext('DocumentFolder', $store12);
        $svc12->move($dfChild, new MoveParams(type: MoveParams::TYPE_INTO, referenceId: 'df-p'));
        $this->assertSame('df-p', $dfChild->get('parentId'));

        $threwNoOrder = false;
        try {
            $svc12->move($dfChild, new MoveParams(type: MoveParams::TYPE_BEFORE, referenceId: 'df-p'));
        } catch (Error) {
            $threwNoOrder = true;
        }
        $this->assertTrue($threwNoOrder, 'TYPE_BEFORE on CategoryTree without order attribute must throw Error.');
    }

    public function testRecordTreeLinkUnlinkChildrenBlockedAndKnowledgeBaseCategoryChildrenReadOnly(): void
    {
        // 1. KnowledgeBaseCategory.json links.children must have readOnly: true.
        $raw = file_get_contents('application/Espo/Modules/Crm/Resources/metadata/entityDefs/KnowledgeBaseCategory.json');
        $this->assertIsString($raw);
        $defs = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue(
            !empty($defs['links']['children']['readOnly']),
            'KnowledgeBaseCategory.json links.children must set readOnly: true.'
        );

        // 2. Services\RecordTree::link() and unlink() on 'children' must throw Forbidden immediately.
        $ref = new ReflectionClass(RecordTreeService::class);
        /** @var RecordTreeService<Entity> $service */
        $service = $ref->newInstanceWithoutConstructor();

        $threwLink = false;
        try {
            $service->link('child-1', 'children', 'ancestor-1');
        } catch (Forbidden) {
            $threwLink = true;
        }
        $this->assertTrue($threwLink, 'RecordTree::link() on children must throw Forbidden.');

        $threwUnlink = false;
        try {
            $service->unlink('parent-1', 'children', 'child-1');
        } catch (Forbidden) {
            $threwUnlink = true;
        }
        $this->assertTrue($threwUnlink, 'RecordTree::unlink() on children must throw Forbidden.');

        $threwMassLink = false;
        try {
            $service->massLink('child-1', 'children', SearchParams::create());
        } catch (Forbidden) {
            $threwMassLink = true;
        }
        $this->assertTrue($threwMassLink, 'RecordTree::massLink() on children must throw Forbidden.');

        // 3. RecordTreeController rejects empty id, empty referenceId on before/after, and excessive maxDepth.
        $ctrlRef = new ReflectionClass(RecordTreeController::class);
        /** @var RecordTreeController $controller */
        $controller = $ctrlRef->newInstanceWithoutConstructor();
        $aclAllow = $this->createMock(Acl::class);
        $aclAllow->method('check')->willReturn(true);
        $aclProp = $ctrlRef->getProperty('acl');
        $aclProp->setValue($controller, $aclAllow);
        $nameProp = $ctrlRef->getProperty('name');
        $nameProp->setValue($controller, 'DocumentFolder');

        $reqEmptyRef = $this->createMock(Request::class);
        $reqEmptyRef->method('getParsedBody')->willReturn((object) ['id' => 'a', 'referenceId' => '', 'type' => 'after']);
        $threwEmptyRef = false;
        try {
            $controller->postActionMove($reqEmptyRef);
        } catch (BadRequest) {
            $threwEmptyRef = true;
        }
        $this->assertTrue($threwEmptyRef, 'postActionMove must reject empty referenceId for before/after.');

        $reqHugeDepth = $this->createMock(Request::class);
        $reqHugeDepth->method('getQueryParam')->willReturnCallback(
            static fn (string $k): ?string => $k === 'maxDepth' ? '10000' : null
        );
        $reqHugeDepth->method('getQueryParams')->willReturn(['maxDepth' => '10000']);
        $threwHugeDepth = false;
        try {
            $controller->getActionListTree($reqHugeDepth);
        } catch (BadRequest) {
            $threwHugeDepth = true;
        }
        $this->assertTrue($threwHugeDepth, 'getActionListTree must cap excessive maxDepth.');
    }
}
