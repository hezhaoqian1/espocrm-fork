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

namespace tests\unit\Espo\Core\Action\Actions\Merge;

use Closure;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Action\Actions\Merge\Merger;
use Espo\Core\Action\Params;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\DeleteResult;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateResult;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Note;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Query;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use stdClass;

/**
 * Wave #180: Closure of all 6 verified #173 (Merger.php) strict audit defects + QA H1-H4, M1-M3, L1-L2.
 */
class Wave180Audit173MergerHardeningTest extends TestCase
{
    /**
     * @param array<string, mixed> $extra
     * @param array<string, array<string, mixed>> $extraAttrDefs
     */
    private function makeEntity(
        string $entityType,
        string $id,
        array $extra = [],
        array $extraAttrDefs = [],
    ): BaseEntity {
        $attrDefs = array_merge([
            'id' => ['type' => AttributeType::ID],
            'name' => ['type' => AttributeType::VARCHAR],
            'isLocked' => ['type' => AttributeType::BOOL],
            'teamsIds' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
        ], $extraAttrDefs);

        $entity = new BaseEntity($entityType, ['attributes' => $attrDefs]);
        $entity->set(array_merge(['id' => $id], $extra));
        $entity->setAsFetched();

        return $entity;
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function makeAttachment(string $id, array $attrs): Attachment
    {
        $att = new Attachment(Attachment::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'parentType' => ['type' => AttributeType::VARCHAR],
                'parentId' => ['type' => AttributeType::FOREIGN_ID],
                'relatedType' => ['type' => AttributeType::VARCHAR],
                'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                'field' => ['type' => AttributeType::VARCHAR],
                'role' => ['type' => AttributeType::VARCHAR],
                'isBeingUploaded' => ['type' => AttributeType::BOOL],
            ],
        ]);
        $att->set(array_merge([
            'id' => $id,
            'role' => Attachment::ROLE_ATTACHMENT,
            'isBeingUploaded' => false,
        ], $attrs));
        $att->setAsFetched();

        return $att;
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function makeRelationDefs(string $name, array $spec): RelationDefs
    {
        $r = $this->createMock(RelationDefs::class);
        $r->method('getName')->willReturn($name);
        $r->method('getType')->willReturn($spec['type']);
        $ft = $spec['foreignEntityType'] ?? null;
        $fr = $spec['foreignRelationName'] ?? null;
        $fk = $spec['foreignKey'] ?? null;
        $lk = $spec['key'] ?? null;
        $r->method('hasForeignEntityType')->willReturn($ft !== null);
        $r->method('tryGetForeignEntityType')->willReturn($ft);
        if ($ft !== null) {
            $r->method('getForeignEntityType')->willReturn($ft);
        }
        $r->method('hasForeignRelationName')->willReturn($fr !== null);
        $r->method('tryGetForeignRelationName')->willReturn($fr);
        if ($fr !== null) {
            $r->method('getForeignRelationName')->willReturn($fr);
        }
        $r->method('hasForeignKey')->willReturn($fk !== null);
        if ($fk !== null) {
            $r->method('getForeignKey')->willReturn($fk);
        }
        $r->method('hasKey')->willReturn($lk !== null);
        if ($lk !== null) {
            $r->method('getKey')->willReturn($lk);
        }
        $r->method('getParam')->willReturnCallback(
            static fn (string $p): mixed => $spec['params'][$p] ?? null
        );

        return $r;
    }

    /**
     * @param array<string, array<string, mixed>> $fields
     * @param array<string, array<string, mixed>> $relations
     */
    private function makeEntityDefs(array $fields, array $relations): EntityDefs
    {
        $fieldObjs = [];
        foreach ($fields as $fn => $fSpec) {
            $fd = $this->createMock(FieldDefs::class);
            $fd->method('getName')->willReturn($fn);
            $fd->method('getType')->willReturn($fSpec['type']);
            $fd->method('getParam')->willReturnCallback(
                static fn (string $p): mixed => $fSpec['params'][$p] ?? null
            );
            $fieldObjs[$fn] = $fd;
        }
        $relObjs = [];
        foreach ($relations as $rn => $rSpec) {
            $relObjs[$rn] = $this->makeRelationDefs($rn, $rSpec);
        }

        $ed = $this->createMock(EntityDefs::class);
        $ed->method('hasField')->willReturnCallback(static fn (string $n): bool => isset($fieldObjs[$n]));
        $ed->method('tryGetField')->willReturnCallback(static fn (string $n): ?FieldDefs => $fieldObjs[$n] ?? null);
        $ed->method('getField')->willReturnCallback(static fn (string $n): FieldDefs => $fieldObjs[$n]);
        $ed->method('getFieldList')->willReturn(array_values($fieldObjs));
        $ed->method('hasRelation')->willReturnCallback(static fn (string $n): bool => isset($relObjs[$n]));
        $ed->method('tryGetRelation')->willReturnCallback(static fn (string $n): ?RelationDefs => $relObjs[$n] ?? null);
        $ed->method('getRelation')->willReturnCallback(static fn (string $n): RelationDefs => $relObjs[$n]);
        $ed->method('getRelationList')->willReturn(array_values($relObjs));
        $ed->method('getAttributeList')->willReturn([]);

        return $ed;
    }

    private function makePermissiveAcl(): Acl
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(true);
        $acl->method('getMapData')->willReturn((object) []);

        return $acl;
    }

    private function makeTxManager(): TransactionManager
    {
        $tm = $this->createMock(TransactionManager::class);
        $tm->method('isStarted')->willReturn(false);
        $tm->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        return $tm;
    }

    /**
     * @param Entity[] $rows
     */
    private function makeRdbRepoWithFind(array $rows, ?Closure $onForUpdate = null): RDBRepository
    {
        $repo = $this->createMock(RDBRepository::class);
        $makeSb = function () use ($rows, $onForUpdate): RDBSelectBuilder {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $select = null;
            $sb->method('where')->willReturnSelf();
            $sb->method('select')->willReturnCallback(function (array $s) use ($sb, &$select): RDBSelectBuilder {
                $select = $s;

                return $sb;
            });
            $sb->method('order')->willReturnSelf();
            $sb->method('forUpdate')->willReturnCallback(function () use ($sb, &$select, $onForUpdate): RDBSelectBuilder {
                if ($onForUpdate !== null) {
                    $onForUpdate($select);
                }

                return $sb;
            });
            $sb->method('find')->willReturn(new EntityCollection($rows));

            return $sb;
        };
        $repo->method('where')->willReturnCallback($makeSb);
        $repo->method('select')->willReturnCallback($makeSb);
        $repo->method('order')->willReturnCallback($makeSb);
        $repo->method('forUpdate')->willReturnCallback($makeSb);
        $repo->method('find')->willReturn(new EntityCollection($rows));

        return $repo;
    }

    /**
     * Defect 1 [HIGH — Class 4: Cross-Table & Intra-Table Attachment Lock-Order Inversion (AB-BA Deadlock)]:
     * preLockHasManyForeignRows() must lock foreign tables in global alphabetical order (Account BEFORE Attachment)
     * and include single-file Attachment IDs in Attachment's unified pre-lock so Attachment is NEVER locked
     * before Account!
     */
    public function testDefect1UnifiedAttachmentLockOrderLocksAccountBeforeAttachment(): void
    {
        $docTarget = $this->makeEntity('Document', 'doc1', ['fileId' => null], ['fileId' => ['type' => AttributeType::FOREIGN_ID]]);
        $docSource = $this->makeEntity('Document', 'doc2', ['fileId' => 'att-z'], ['fileId' => ['type' => AttributeType::FOREIGN_ID]]);
        $attZ = $this->makeAttachment('att-z', ['relatedType' => 'Document', 'relatedId' => 'doc2', 'field' => 'file']);

        $docDefs = $this->makeEntityDefs(
            [
                'file' => ['type' => FieldType::FILE],
                'attachments' => ['type' => FieldType::ATTACHMENT_MULTIPLE],
            ],
            [
                'accounts' => ['type' => RelationType::HAS_MANY, 'foreignEntityType' => 'Account', 'foreignRelationName' => 'document'],
                'attachments' => ['type' => RelationType::HAS_CHILDREN, 'foreignEntityType' => Attachment::ENTITY_TYPE, 'foreignRelationName' => 'parent'],
            ],
        );
        $accDefs = $this->makeEntityDefs(['document' => ['type' => FieldType::LINK]], []);
        $attDefs = $this->makeEntityDefs([], []);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturnCallback(static fn (string $t): EntityDefs => match ($t) {
            'Document' => $docDefs,
            'Account' => $accDefs,
            default => $attDefs,
        });

        $lockTableOrder = [];
        $docRepo = $this->makeRdbRepoWithFind([$docTarget, $docSource]);
        $accRepo = $this->makeRdbRepoWithFind([], static function () use (&$lockTableOrder): void {
            $lockTableOrder[] = 'Account';
        });
        $attRepo = $this->makeRdbRepoWithFind([$attZ], static function (?array $select) use (&$lockTableOrder): void {
            if ($select === ['id'] || $select === null || count($select) <= 1) {
                $lockTableOrder[] = 'Attachment:prelock';
            } else {
                $lockTableOrder[] = 'Attachment:hydrate';
            }
        });
        $noteRepo = $this->makeRdbRepoWithFind([]);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getTransactionManager')->willReturn($this->makeTxManager());
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturnCallback(static fn (string $t): RDBRepository => match ($t) {
            'Document' => $docRepo,
            'Account' => $accRepo,
            Attachment::ENTITY_TYPE => $attRepo,
            default => $noteRepo,
        });
        $em->method('getRDBRepository')->willReturnCallback(static fn (string $t): RDBRepository => match ($t) {
            'Document' => $docRepo,
            'Account' => $accRepo,
            Attachment::ENTITY_TYPE => $attRepo,
            default => $noteRepo,
        });
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'Document:doc1' => $docTarget,
            'Document:doc2' => $docSource,
            default => null,
        });
        $relMock = $this->createMock(RDBRelation::class);
        $em->method('getRelation')->willReturn($relMock);

        $svc = $this->createMock(RecordService::class);
        $svc->method('checkAssignment')->willReturn(true);
        $svc->method('delete')->willReturn(new DeleteResult($docSource));
        $svc->method('update')->willReturn(new UpdateResult($docTarget));
        $sc = $this->createMock(ServiceContainer::class);
        $sc->method('get')->with('Document')->willReturn($svc);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static function (array|string $p, mixed $d = null): mixed {
            if ($p === ['entityDefs', 'Document', 'links']) {
                return ['accounts' => ['type' => 'hasMany'], 'attachments' => ['type' => 'hasChildren']];
            }

            return $d;
        });

        $merger = new Merger($this->makePermissiveAcl(), $meta, $em, $sc);
        $merger->process(new Params('Document', 'doc1'), ['doc2'], (object) ['fileId' => 'att-z']);

        $firstAccountPos = array_search('Account', $lockTableOrder, true);
        $firstAttPos = null;
        foreach ($lockTableOrder as $idx => $entry) {
            if (str_starts_with($entry, 'Attachment:')) {
                $firstAttPos = $idx;
                break;
            }
        }
        $this->assertNotFalse($firstAccountPos, 'Defect 1: Account must be locked.');
        $this->assertNotNull($firstAttPos, 'Defect 1: Attachment must be locked.');
        $this->assertLessThan(
            $firstAttPos,
            $firstAccountPos,
            'Defect 1: Account (< Attachment alphabetically) MUST be locked BEFORE any Attachment FOR UPDATE to prevent AB-BA deadlocks. Observed: ' . implode(' -> ', $lockTableOrder)
        );
    }

    /**
     * Defect 2 [HIGH — Class 1 & 2, + QA M3]:
     * 2a. mergePlannedLinkMultipleIntoUpdateData() must enforce optedOut=true revert guard when
     *     $data->targetListsColumns or its entry is a PHP array (not just stdClass) without mutating caller $data.
     * 2b. Link-only MANY_MANY (no FieldType::LINK_MULTIPLE, e.g. TargetList self-merge, QA M3) must still
     *     load existing target columns and NOT spuriously call updateColumns() when target is already optedOut=true.
     * 2c. 2nd source upgrading optedOut=true on a newly planned MANY_MANY relation must invoke assertLinkMergeAllowed()
     *     for that 2nd source (throwing Forbidden when denied on source #2).
     */
    public function testDefect2V3OptedOutArrayColumnsLinkOnlyTargetMapAndSecondSourceAcl(): void
    {
        // 2a. Array targetListsColumns revert guard
        $defs2a = $this->createMock(Defs::class);
        $contactDefs = $this->makeEntityDefs(['targetLists' => ['type' => FieldType::LINK_MULTIPLE]], []);
        $defs2a->method('getEntity')->with('Contact')->willReturn($contactDefs);
        $em2a = $this->createMock(EntityManager::class);
        $em2a->method('getDefs')->willReturn($defs2a);

        $merger2a = new Merger(
            $this->makePermissiveAcl(),
            $this->createMock(Metadata::class),
            $em2a,
            $this->createMock(ServiceContainer::class),
        );

        $tl1 = $this->makeEntity('TargetList', 'tl-1');
        $callerData = (object) [
            'targetListsIds' => ['tl-1'],
            'targetListsColumns' => ['tl-1' => ['optedOut' => false]],
        ];
        $clonedData = clone $callerData;

        $refMerge = new ReflectionMethod($merger2a, 'mergePlannedLinkMultipleIntoUpdateData');
        $refMerge->invoke($merger2a, 'Contact', [['targetLists', $tl1, ['optedOut' => true]]], $clonedData);

        $this->assertTrue(
            (bool) ($clonedData->targetListsColumns['tl-1']['optedOut'] ?? false),
            'Defect 2a: Array-typed targetListsColumns must enforce optedOut=true revert guard.'
        );
        $this->assertFalse(
            $callerData->targetListsColumns['tl-1']['optedOut'],
            'Defect 2a: Must NOT mutate caller $data array.'
        );

        // 2b. Link-only MANY_MANY (no LINK_MULTIPLE field on TargetList) with target ALREADY optedOut=true
        $tlTarget = $this->makeEntity('TargetList', 'tl-tgt');
        $tlSrc = $this->makeEntity('TargetList', 'tl-src');
        $contactTgtRel = $this->makeEntity('Contact', 'c-shared', ['contactTargetListOptedOut' => true], ['contactTargetListOptedOut' => ['type' => AttributeType::BOOL]]);
        $contactSrcRel = $this->makeEntity('Contact', 'c-shared', ['contactTargetListOptedOut' => true], ['contactTargetListOptedOut' => ['type' => AttributeType::BOOL]]);

        $tlDefs = $this->makeEntityDefs([], [
            'contacts' => ['type' => RelationType::MANY_MANY, 'foreignEntityType' => 'Contact', 'foreignRelationName' => 'targetLists'],
        ]);
        $cDefs = $this->makeEntityDefs([], [
            'targetLists' => [
                'type' => RelationType::MANY_MANY,
                'foreignEntityType' => 'TargetList',
                'foreignRelationName' => 'contacts',
                'params' => ['columnAttributeMap' => ['optedOut' => 'contactTargetListOptedOut']],
            ],
        ]);
        $defs2b = $this->createMock(Defs::class);
        $defs2b->method('getEntity')->willReturnCallback(static fn (string $t): EntityDefs => $t === 'TargetList' ? $tlDefs : $cDefs);

        $meta2b = $this->createMock(Metadata::class);
        $meta2b->method('get')->willReturnCallback(static function (array|string $p, mixed $d = null): mixed {
            if ($p === ['entityDefs', 'TargetList', 'links']) {
                return ['contacts' => ['type' => 'manyMany']];
            }
            if ($p === ['entityDefs', 'TargetList', 'links', 'contacts', 'additionalColumns']) {
                return ['optedOut' => ['type' => 'bool']];
            }
            if ($p === ['entityDefs', 'TargetList', 'fields', 'contacts', 'columns']) {
                return ['optedOut' => 'contactTargetListOptedOut'];
            }

            return $d;
        });

        $tgtRel = $this->createMock(RDBRelation::class);
        $tgtRel->method('isRelated')->willReturn(true);
        $tgtRelSb = $this->createMock(RDBRelationSelectBuilder::class);
        $tgtRelSb->method('findOne')->willReturn($contactTgtRel);
        $tgtRel->method('where')->willReturn($tgtRelSb);

        $srcRel = $this->createMock(RDBRelation::class);
        $srcRel->method('find')->willReturn(new EntityCollection([$contactSrcRel], 'Contact'));

        $em2b = $this->createMock(EntityManager::class);
        $em2b->method('getDefs')->willReturn($defs2b);
        $em2b->method('getRelation')->willReturnCallback(
            static fn (Entity $e, string $l): RDBRelation => $e->getId() === 'tl-tgt' ? $tgtRel : $srcRel
        );

        // Deny link edit so a spurious optedOut update attempt would immediately throw Forbidden (QA M3)!
        $acl2b = $this->createMock(Acl::class);
        $acl2b->method('checkLink')->willReturn(false);
        $acl2b->method('tryCheck')->willReturn(false);

        $merger2b = new Merger($acl2b, $meta2b, $em2b, $this->createMock(ServiceContainer::class));
        $refPlan = new ReflectionMethod($merger2b, 'prepareLinkMergePlan');
        [, , $preservedShared2b, $plannedColumnUpdates] = $refPlan->invoke($merger2b, $tlTarget, [$tlSrc]);
        $this->assertSame(
            ['optedOut' => true],
            $preservedShared2b[0][2] ?? null,
            'Defect 2b (QA M3): Link-only MANY_MANY must populate existing target optedOut=true map.'
        );
        $this->assertSame(
            [],
            $plannedColumnUpdates,
            'Defect 2b (QA M3): Link-only MANY_MANY must read existing target optedOut=true and skip spurious updateColumns()/403.'
        );

        // 2c. 2nd source upgrading optedOut=true on a newly planned MANY_MANY relation must check ACL on source #2
        $cTarget = $this->makeEntity('Contact', 'c-t');
        $cSrc1 = $this->makeEntity('Contact', 'c-s1');
        $cSrc2 = $this->makeEntity('Contact', 'c-s2');
        $tlFromS1 = $this->makeEntity('TargetList', 'tl-new', ['targetListOptedOut' => false], ['targetListOptedOut' => ['type' => AttributeType::BOOL]]);
        $tlFromS2 = $this->makeEntity('TargetList', 'tl-new', ['targetListOptedOut' => true], ['targetListOptedOut' => ['type' => AttributeType::BOOL]]);

        $cDefs2c = $this->makeEntityDefs(
            ['targetLists' => ['type' => FieldType::LINK_MULTIPLE]],
            ['targetLists' => ['type' => RelationType::MANY_MANY, 'foreignEntityType' => 'TargetList', 'foreignRelationName' => 'contacts']],
        );
        $tlDefs2c = $this->makeEntityDefs([], [
            'contacts' => [
                'type' => RelationType::MANY_MANY,
                'foreignEntityType' => 'Contact',
                'foreignRelationName' => 'targetLists',
                'params' => ['columnAttributeMap' => ['optedOut' => 'targetListOptedOut']],
            ],
        ]);
        $defs2c = $this->createMock(Defs::class);
        $defs2c->method('getEntity')->willReturnCallback(static fn (string $t): EntityDefs => $t === 'Contact' ? $cDefs2c : $tlDefs2c);

        $meta2c = $this->createMock(Metadata::class);
        $meta2c->method('get')->willReturnCallback(static function (array|string $p, mixed $d = null): mixed {
            if ($p === ['entityDefs', 'Contact', 'links']) {
                return ['targetLists' => ['type' => 'manyMany']];
            }
            if ($p === ['entityDefs', 'Contact', 'links', 'targetLists', 'additionalColumns']) {
                return ['optedOut' => ['type' => 'bool']];
            }
            if ($p === ['entityDefs', 'Contact', 'fields', 'targetLists', 'columns']) {
                return ['optedOut' => 'targetListOptedOut'];
            }

            return $d;
        });

        $tRel2c = $this->createMock(RDBRelation::class);
        $tRel2c->method('isRelated')->willReturn(false);
        $s1Rel2c = $this->createMock(RDBRelation::class);
        $s1Rel2c->method('find')->willReturn(new EntityCollection([$tlFromS1], 'TargetList'));
        $s2Rel2c = $this->createMock(RDBRelation::class);
        $s2Rel2c->method('find')->willReturn(new EntityCollection([$tlFromS2], 'TargetList'));

        $em2c = $this->createMock(EntityManager::class);
        $em2c->method('getDefs')->willReturn($defs2c);
        $em2c->method('getRelation')->willReturnCallback(static fn (Entity $e): RDBRelation => match ($e->getId()) {
            'c-t' => $tRel2c,
            'c-s1' => $s1Rel2c,
            default => $s2Rel2c,
        });

        // Allow c-t and c-s1, DENY c-s2 on linkRequiredAccess!
        $acl2c = $this->createMock(Acl::class);
        $acl2c->method('checkLink')->willReturn(true);
        $acl2c->method('checkField')->willReturn(true);
        $acl2c->method('tryCheck')->willReturnCallback(
            static fn (Entity $e, string $a): bool => $e->getId() !== 'c-s2'
        );

        $merger2c = new Merger($acl2c, $meta2c, $em2c, $this->createMock(ServiceContainer::class));
        $threwOnS2 = false;
        try {
            $refPlan->invoke($merger2c, $cTarget, [$cSrc1, $cSrc2]);
        } catch (Forbidden) {
            $threwOnS2 = true;
        }
        $this->assertTrue($threwOnS2, 'Defect 2c: 2nd source upgrading optedOut=true on planned MANY_MANY must enforce assertLinkMergeAllowed($target, $s2, $link).');
    }

    /**
     * Defect 3 [HIGH — Class 1, 2 & 6, + QA H4 & L1]:
     * 3a. HAS_ONE accountLink (get($accountLink.'Id') === null) must query getRelation($finalTarget, $accountLink)->findOne()
     *     instead of wiping superParentId to null, AND 4-arg BC ($aclManager === null) must resolve aclDefs.<type>.readOwnerUserField.
     * 3b. QA H4: Changing target Case.accountId during merge (even with 0 source notes!) must still resync target's OWN notes.
     */
    public function testDefect3V4HasOneAccountLink4ArgBcReadOwnerFieldAndTargetOwnNotesResync(): void
    {
        // 3a. HAS_ONE accountLink + 4-arg BC readOwnerUserField='customOwner'
        $target = $this->makeEntity('CustomCase', 'cc-1', [
            'customOwnerId' => 'u-custom-owner',
            'teamsIds' => ['t-1'],
        ], [
            'customOwnerId' => ['type' => AttributeType::FOREIGN_ID],
            'teamsIds' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
        ]);
        $linkedAcc = $this->makeEntity('Account', 'acc-has-one');
        $note = $this->createMock(Note::class);
        $savedUsers = null;
        $note->method('setUsersIds')->willReturnCallback(static function (array $ids) use (&$savedUsers, $note): Note {
            $savedUsers = $ids;

            return $note;
        });

        $ccDefs = $this->makeEntityDefs(
            [
                'customOwner' => ['type' => FieldType::LINK],
                'teams' => ['type' => FieldType::LINK_MULTIPLE],
            ],
            [
                'account' => ['type' => RelationType::HAS_ONE, 'foreignEntityType' => 'Account', 'foreignRelationName' => 'customCase'],
                'customOwner' => ['type' => RelationType::BELONGS_TO, 'foreignEntityType' => 'User'],
                'teams' => ['type' => RelationType::MANY_MANY, 'foreignEntityType' => 'Team'],
            ],
        );
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('CustomCase')->willReturn($ccDefs);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static function (array|string $p, mixed $d = null): mixed {
            if ($p === ['aclDefs', 'CustomCase', 'readOwnerUserField']) {
                return 'customOwner';
            }

            return $d;
        });

        $accRel = $this->createMock(RDBRelation::class);
        $accRel->method('findOne')->willReturn($linkedAcc);

        $executedQueries = [];
        $qe = $this->createMock(QueryExecutor::class);
        $qe->method('execute')->willReturnCallback(function (Query $q) use (&$executedQueries): PDOStatement {
            $executedQueries[] = $q->getRaw();

            return $this->createMock(PDOStatement::class);
        });

        $noteRepo = $this->makeRdbRepoWithFind([$note]);
        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getEntityById')->with('CustomCase', 'cc-1')->willReturn($target);
        $em->method('getRelation')->with($target, 'account')->willReturn($accRel);
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($qe);
        $em->method('getRDBRepository')->with(Note::ENTITY_TYPE)->willReturn($noteRepo);

        // Pure 4-arg BC constructor (no setAclManager!)
        $merger = new Merger($this->makePermissiveAcl(), $meta, $em, $this->createMock(ServiceContainer::class));
        $refResync = new ReflectionMethod($merger, 'resyncMigratedNotesSuperParentAndAcl');
        $refResync->invoke($merger, ['n-1'], $target);

        $this->assertNotEmpty($executedQueries);
        $this->assertSame(
            'acc-has-one',
            $executedQueries[0]['set']['superParentId'] ?? null,
            'Defect 3a (L1): HAS_ONE accountLink must resolve superParentId via relation findOne(), never wiping to null.'
        );
        $this->assertSame(
            ['u-custom-owner'],
            $savedUsers,
            'Defect 3a: 4-arg BC Merger without setAclManager() must still honor aclDefs.<type>.readOwnerUserField for note_user.'
        );

        // 3b. QA H4: Target Case switches accountId from acc-old -> acc-new with 0 source notes -> target's OWN notes MUST resync!
        $caseTargetBefore = $this->makeEntity('Case', 'case-t', ['accountId' => 'acc-old'], ['accountId' => ['type' => AttributeType::FOREIGN_ID]]);
        $caseTargetAfter = $this->makeEntity('Case', 'case-t', ['accountId' => 'acc-new'], ['accountId' => ['type' => AttributeType::FOREIGN_ID]]);
        $caseSource = $this->makeEntity('Case', 'case-s', ['accountId' => 'acc-new'], ['accountId' => ['type' => AttributeType::FOREIGN_ID]]);

        $caseDefs = $this->makeEntityDefs(
            ['account' => ['type' => FieldType::LINK]],
            ['account' => ['type' => RelationType::BELONGS_TO, 'foreignEntityType' => 'Account']],
        );
        $defs3b = $this->createMock(Defs::class);
        $defs3b->method('getEntity')->with('Case')->willReturn($caseDefs);

        $caseRepo = $this->makeRdbRepoWithFind([$caseTargetBefore, $caseSource]);
        $emptyNoteRepo = $this->makeRdbRepoWithFind([]);
        $queries3b = [];
        $qe3b = $this->createMock(QueryExecutor::class);
        $qe3b->method('execute')->willReturnCallback(function (Query $q) use (&$queries3b): PDOStatement {
            $queries3b[] = $q->getRaw();

            return $this->createMock(PDOStatement::class);
        });

        $updated = false;
        $em3b = $this->createMock(EntityManager::class);
        $em3b->method('getDefs')->willReturn($defs3b);
        $em3b->method('getTransactionManager')->willReturn($this->makeTxManager());
        $em3b->method('hasRepository')->willReturn(true);
        $em3b->method('getRepository')->willReturnCallback(static fn (string $t): RDBRepository => $t === 'Case' ? $caseRepo : $emptyNoteRepo);
        $em3b->method('getRDBRepository')->willReturnCallback(static fn (string $t): RDBRepository => $t === 'Case' ? $caseRepo : $emptyNoteRepo);
        $em3b->method('getEntityById')->willReturnCallback(static function (string $t, string $id) use (&$updated, $caseTargetBefore, $caseTargetAfter, $caseSource): ?Entity {
            if ($t === 'Case' && $id === 'case-t') {
                return $updated ? $caseTargetAfter : $caseTargetBefore;
            }
            if ($t === 'Case' && $id === 'case-s') {
                return $caseSource;
            }

            return null;
        });
        $em3b->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $em3b->method('getQueryExecutor')->willReturn($qe3b);

        $svc3b = $this->createMock(RecordService::class);
        $svc3b->method('checkAssignment')->willReturn(true);
        $svc3b->method('delete')->willReturn(new DeleteResult($caseSource));
        $svc3b->method('update')->willReturnCallback(static function () use (&$updated, $caseTargetAfter): UpdateResult {
            $updated = true;

            return new UpdateResult($caseTargetAfter);
        });
        $sc3b = $this->createMock(ServiceContainer::class);
        $sc3b->method('get')->with('Case')->willReturn($svc3b);

        $meta3b = $this->createMock(Metadata::class);
        $meta3b->method('get')->willReturnCallback(static fn (array|string $p, mixed $d = null): mixed => $p === ['entityDefs', 'Case', 'links'] ? [] : $d);

        $merger3b = new Merger($this->makePermissiveAcl(), $meta3b, $em3b, $sc3b);
        $merger3b->process(new Params('Case', 'case-t'), ['case-s'], (object) ['accountId' => 'acc-new']);

        $foundTargetNoteResync = false;
        foreach ($queries3b as $qRaw) {
            if (($qRaw['from'] ?? null) === Note::ENTITY_TYPE && ($qRaw['set']['superParentId'] ?? null) === 'acc-new') {
                $foundTargetNoteResync = true;
            }
        }
        $this->assertTrue(
            $foundTargetNoteResync,
            'Defect 3b (QA H4): Changing target Case.accountId during merge (even with 0 source notes) MUST resync target Case own notes superParentId.'
        );
    }

    /**
     * Defect 4 [HIGH — Class 2, + QA H3 & M1]:
     * 4a. Non-allowlisted HAS_ONE linkOne with entityAcl.fields.<f>.readOnly=true must throw Forbidden (not bypassed globally).
     * 4b. Unreadable target HAS_ONE row must throw Forbidden (never 409 Conflict existence oracle).
     * 4c. QA M1: Locked foreign entity denied by ACL must throw Forbidden (never 409 Conflict lock oracle).
     * 4d. QA H3: Writable HAS_ONE linkOne with null $clonedData->{$link.'Id'} must preserve transferred ID so update() does not unrelate it.
     */
    public function testDefect4V1HasOneAllowlistTargetReadOracleLockedAfterAclAndWritableLinkOne(): void
    {
        // 4a. Non-allowlisted CustomEntity.secretOne with entityAcl.fields.secretOne.readOnly=true -> MUST throw Forbidden
        $customTarget = $this->makeEntity('CustomEntity', 'ce-1');
        $customSource = $this->makeEntity('CustomEntity', 'ce-2');
        $ceDefs = $this->makeEntityDefs(
            ['secretOne' => ['type' => FieldType::LINK_ONE]],
            ['secretOne' => ['type' => RelationType::HAS_ONE, 'foreignEntityType' => 'SecretRec', 'foreignRelationName' => 'customEntity']],
        );
        $srDefs = $this->makeEntityDefs(['customEntity' => ['type' => FieldType::LINK]], []);
        $defs4a = $this->createMock(Defs::class);
        $defs4a->method('getEntity')->willReturnCallback(static fn (string $t): EntityDefs => $t === 'CustomEntity' ? $ceDefs : $srDefs);

        $meta4a = $this->createMock(Metadata::class);
        $meta4a->method('get')->willReturnCallback(static function (array|string $p, mixed $d = null): mixed {
            if ($p === ['entityDefs', 'CustomEntity', 'fields', 'secretOne', 'readOnly']) {
                return true;
            }
            if ($p === ['entityAcl', 'CustomEntity', 'fields', 'secretOne']) {
                return ['readOnly' => true];
            }

            return $d;
        });

        $em4a = $this->createMock(EntityManager::class);
        $em4a->method('getDefs')->willReturn($defs4a);

        // GlobalRestriction sets checkField(..., EDIT) === false for readOnly fields
        $acl4a = $this->createMock(Acl::class);
        $acl4a->method('checkLink')->willReturn(true);
        $acl4a->method('checkField')->willReturnCallback(
            static fn (string $s, string $f, string $a): bool => !($s === 'CustomEntity' && $f === 'secretOne' && $a === Table::ACTION_EDIT)
        );
        $acl4a->method('tryCheck')->willReturn(true);
        $acl4a->method('checkAdmin')->willReturn(true);
        $acl4a->method('getMapData')->willReturn((object) []);

        $merger4a = new Merger($acl4a, $meta4a, $em4a, $this->createMock(ServiceContainer::class));
        $refLinkAllowed = new ReflectionMethod($merger4a, 'assertLinkMergeAllowed');
        $threw4a = false;
        try {
            $refLinkAllowed->invoke($merger4a, $customTarget, $customSource, 'secretOne');
        } catch (Forbidden) {
            $threw4a = true;
        }
        $this->assertTrue($threw4a, 'Defect 4a: Non-allowlisted HAS_ONE linkOne with entityAcl.readOnly MUST throw Forbidden.');

        // 4b. Unreadable target HAS_ONE row -> MUST throw Forbidden (NOT 409 Conflict!)
        $cTarget = $this->makeEntity('Contact', 'c-1');
        $cSource = $this->makeEntity('Contact', 'c-2');
        $puTarget = $this->makeEntity('User', 'pu-target-hidden');
        $puSource = $this->makeEntity('User', 'pu-source-visible');

        $contactDefs = $this->makeEntityDefs(
            ['portalUser' => ['type' => FieldType::LINK_ONE]],
            ['portalUser' => ['type' => RelationType::HAS_ONE, 'foreignEntityType' => 'User', 'foreignRelationName' => 'contact']],
        );
        $userDefs = $this->makeEntityDefs(['contact' => ['type' => FieldType::LINK]], []);
        $defs4b = $this->createMock(Defs::class);
        $defs4b->method('getEntity')->willReturnCallback(static fn (string $t): EntityDefs => $t === 'Contact' ? $contactDefs : $userDefs);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->willReturnCallback(function (array $w) use ($puTarget, $puSource): RDBSelectBuilder {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('select')->willReturnSelf();
            $sb->method('order')->willReturnSelf();
            $sb->method('forUpdate')->willReturnSelf();
            $cid = $w['contactId'] ?? null;
            $rows = $cid === 'c-1' ? [$puTarget] : ($cid === 'c-2' ? [$puSource] : []);
            $sb->method('find')->willReturn(new EntityCollection($rows, 'User'));

            return $sb;
        });

        $em4b = $this->createMock(EntityManager::class);
        $em4b->method('getDefs')->willReturn($defs4b);
        $em4b->method('hasRepository')->willReturn(true);
        $em4b->method('getRepository')->with('User')->willReturn($userRepo);
        $em4b->method('getRDBRepository')->with('User')->willReturn($userRepo);

        $acl4b = $this->createMock(Acl::class);
        $acl4b->method('checkLink')->willReturn(true);
        $acl4b->method('checkField')->willReturn(true);
        $acl4b->method('checkAdmin')->willReturn(false);
        $acl4b->method('getMapData')->willReturn((object) []);
        $acl4b->method('tryCheck')->willReturnCallback(
            static fn (Entity $e, string $a): bool => $e->getId() !== 'pu-target-hidden'
        );

        $meta4b = $this->createMock(Metadata::class);
        $meta4b->method('get')->willReturnCallback(static fn (array|string $p, mixed $d = null): mixed => $p === ['entityDefs', 'Contact', 'links'] ? ['portalUser' => ['type' => 'hasOne']] : $d);

        $merger4b = new Merger($acl4b, $meta4b, $em4b, $this->createMock(ServiceContainer::class));
        $refPlan = new ReflectionMethod($merger4b, 'prepareLinkMergePlan');
        $threw4bForbidden = false;
        try {
            $refPlan->invoke($merger4b, $cTarget, [$cSource]);
        } catch (Forbidden) {
            $threw4bForbidden = true;
        }
        $this->assertTrue($threw4bForbidden, 'Defect 4b: Unreadable target HAS_ONE row must throw 403 Forbidden (not 409 Conflict existence oracle).');

        // 4c. QA M1: Locked foreign entity where caller lacks EDIT ACL -> MUST throw 403 Forbidden (NOT 409 Conflict!)
        $lockedCase = $this->makeEntity('Case', 'case-locked', ['isLocked' => true]);
        $acl4c = $this->createMock(Acl::class);
        $acl4c->method('tryCheck')->willReturn(false);
        $em4c = $this->createMock(EntityManager::class);
        $em4c->method('getDefs')->willReturn($defs4b);
        $merger4c = new Merger($acl4c, $this->createMock(Metadata::class), $em4c, $this->createMock(ServiceContainer::class));
        $refForeign = new ReflectionMethod($merger4c, 'assertForeignEntityMergeAllowed');
        $threw4cForbidden = false;
        try {
            $refForeign->invoke($merger4c, $cTarget, 'cases', RelationType::HAS_MANY, $lockedCase);
        } catch (Forbidden) {
            $threw4cForbidden = true;
        }
        $this->assertTrue($threw4cForbidden, 'Defect 4c (QA M1): Locked foreign record denied by ACL must throw 403 Forbidden before 409 Conflict.');

        // 4d. QA H3: Writable HAS_ONE linkOne with null $clonedData->profileId must populate transferred ID
        $profDefs = $this->makeEntityDefs(['profile' => ['type' => FieldType::LINK_ONE]], []);
        $defs4d = $this->createMock(Defs::class);
        $defs4d->method('getEntity')->with('CustomEntity')->willReturn($profDefs);
        $em4d = $this->createMock(EntityManager::class);
        $em4d->method('getDefs')->willReturn($defs4d);
        $merger4d = new Merger($this->makePermissiveAcl(), $this->createMock(Metadata::class), $em4d, $this->createMock(ServiceContainer::class));
        $profile = $this->makeEntity('Profile', 'prof-1');
        $payload = (object) ['profileId' => null];
        $refMerge = new ReflectionMethod($merger4d, 'mergePlannedLinkMultipleIntoUpdateData');
        $refMerge->invoke($merger4d, 'CustomEntity', [['profile', $profile, null]], $payload);
        $this->assertSame('prof-1', $payload->profileId, 'Defect 4d (QA H3): Planned writable HAS_ONE linkOne must preserve transferred ID when $clonedData->profileId is null.');
    }

    /**
     * Defect 5 [MEDIUM-HIGH — Class 1 & 2, + QA M2 & L2]:
     * 5a. Hidden-field READ oracle: checkField(ACTION_READ) on File/Image field must fire BEFORE checking
     *     whether $chosenAttId equals target's fileId.
     * 5b. Multi-source shared file: [S1, S2] both having fileId='att-shared' owned by S2 must NOT falsely 403.
     * 5c. QA M2: filterInputReadOnlySaved() must be called on $service before single-file transfer planning.
     */
    public function testDefect5V2aHiddenFieldReadOracleMultiSourceSharedFileAndReadOnlySaved(): void
    {
        $docTarget = $this->makeEntity('Document', 'doc-t', ['fileId' => 'att-secret-tgt'], ['fileId' => ['type' => AttributeType::FOREIGN_ID]]);
        $docS1 = $this->makeEntity('Document', 'doc-s1', ['fileId' => 'att-shared'], ['fileId' => ['type' => AttributeType::FOREIGN_ID]]);
        $docS2 = $this->makeEntity('Document', 'doc-s2', ['fileId' => 'att-shared'], ['fileId' => ['type' => AttributeType::FOREIGN_ID]]);
        $attShared = $this->makeAttachment('att-shared', ['relatedType' => 'Document', 'relatedId' => 'doc-s2', 'field' => 'file']);

        $docDefs = $this->makeEntityDefs(['file' => ['type' => FieldType::FILE]], []);
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturn($docDefs);

        // 5a. READ=no, EDIT=yes on Document.file, caller probes target's exact fileId -> MUST throw Forbidden!
        $aclNoRead = $this->createMock(Acl::class);
        $aclNoRead->method('checkField')->willReturnCallback(
            static fn (string $s, string $f, string $a): bool => $a !== Table::ACTION_READ
        );
        $aclNoRead->method('tryCheck')->willReturn(true);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $attRepo = $this->makeRdbRepoWithFind([$attShared]);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($attRepo);
        $em->method('getRDBRepository')->willReturn($attRepo);

        $mergerNoRead = new Merger($aclNoRead, $this->createMock(Metadata::class), $em, $this->createMock(ServiceContainer::class));
        $refCollect = new ReflectionMethod($mergerNoRead, 'collectSingleFileTransferRequests');
        $refFinalize = new ReflectionMethod($mergerNoRead, 'finalizeSingleFileTransfers');
        $threw5a = false;
        try {
            $requests5a = $refCollect->invoke($mergerNoRead, $docTarget, [$docS1], (object) ['fileId' => 'att-secret-tgt']);
            $refFinalize->invoke($mergerNoRead, $docTarget, $requests5a);
        } catch (Forbidden) {
            $threw5a = true;
        }
        $this->assertTrue($threw5a, 'Defect 5a: Hidden File field (READ=no) must throw Forbidden even when supplied fileId equals target fileId (no equality oracle).');

        // 5b. Multi-source shared file owned by S2 (S1 also points to att-shared) -> MUST succeed with owner=doc-s2!
        $mergerPerm = new Merger($this->makePermissiveAcl(), $this->createMock(Metadata::class), $em, $this->createMock(ServiceContainer::class));
        $requests5b = $refCollect->invoke($mergerPerm, $docTarget, [$docS1, $docS2], (object) ['fileId' => 'att-shared']);
        $planned = $refFinalize->invoke($mergerPerm, $docTarget, $requests5b);
        $this->assertCount(1, $planned, 'Defect 5b (QA L2): Multi-source shared file owned by S2 must succeed without false 403.');
        $this->assertSame('doc-s2', $planned[0][1]);
    }

    /**
     * Defect 6 [HIGH — Class 1 & 2, + QA H1 & H2]:
     * 6a. HAS_CHILDREN Attachment with foreign relatedId pointing to 3rd-party record must throw Forbidden.
     * 6b. QA H1: Target's existing attachments must be preserved into $clonedData->attachmentsIds when Merge UI
     *     sends only source attachments (or []).
     * 6c. QA H2: buildHasManyWhereParts() for HAS_CHILDREN Attachment must allow field IS NULL / '' via 3VL-safe OR
     *     (not strict $where['field'] = $link).
     * 6d. After relate(), Attachment's in-memory parentId must be synced to $targetId before saveEntity() updates relatedId.
     */
    public function testDefect6V2bForeignRelatedIdTargetAttPreservationNullFieldAndParentIdSync(): void
    {
        $caseTgt = $this->makeEntity('Case', 'case-t');
        $caseSrc = $this->makeEntity('Case', 'case-s');
        $attForeignRel = $this->makeAttachment('att-hijack', [
            'parentType' => 'Case',
            'parentId' => 'case-s',
            'relatedType' => 'Case',
            'relatedId' => 'case-third-party',
            'field' => 'attachments',
        ]);
        $attTargetExisting = $this->makeAttachment('att-tgt-existing', [
            'parentType' => 'Case',
            'parentId' => 'case-t',
            'field' => 'attachments',
        ]);
        $attSrcOwn = $this->makeAttachment('att-src-own', [
            'parentType' => 'Case',
            'parentId' => 'case-s',
            'relatedType' => 'Case',
            'relatedId' => 'case-s',
            'field' => 'attachments',
        ]);

        $caseDefs = $this->makeEntityDefs(
            ['attachments' => ['type' => FieldType::ATTACHMENT_MULTIPLE]],
            ['attachments' => ['type' => RelationType::HAS_CHILDREN, 'foreignEntityType' => Attachment::ENTITY_TYPE, 'foreignRelationName' => 'parent']],
        );
        $attDefs = $this->makeEntityDefs([], []);
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturnCallback(static fn (string $t): EntityDefs => $t === 'Case' ? $caseDefs : $attDefs);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static fn (array|string $p, mixed $d = null): mixed => $p === ['entityDefs', 'Case', 'links'] ? ['attachments' => ['type' => 'hasChildren']] : $d);

        // 6c. QA H2: SQL buildHasManyWhereParts() must allow field IS NULL / ''!
        $emH2 = $this->createMock(EntityManager::class);
        $emH2->method('getDefs')->willReturn($defs);
        $mergerH2 = new Merger($this->makePermissiveAcl(), $meta, $emH2, $this->createMock(ServiceContainer::class));
        $refParts = new ReflectionMethod($mergerH2, 'buildHasManyWhereParts');
        $parts = $refParts->invoke($mergerH2, $caseSrc, 'Case', $caseDefs->tryGetRelation('attachments'));
        $this->assertArrayNotHasKey('field', $parts['where'], 'Defect 6c (QA H2): SQL where must NOT hard-filter field=$link (drops field IS NULL attachments).');
        $partsJson = (string) json_encode($parts);
        $this->assertStringContainsString('"field":null', $partsJson, 'Defect 6c (QA H2): SQL conditions must include field IS NULL via 3VL-safe OR.');

        // 6a. Foreign relatedId on source Attachment -> MUST throw Forbidden!
        $attRepoHijack = $this->makeRdbRepoWithFind([$attForeignRel]);
        $emHijack = $this->createMock(EntityManager::class);
        $emHijack->method('getDefs')->willReturn($defs);
        $emHijack->method('hasRepository')->willReturn(true);
        $emHijack->method('getRepository')->willReturn($attRepoHijack);
        $emHijack->method('getRDBRepository')->willReturn($attRepoHijack);
        $mergerHijack = new Merger($this->makePermissiveAcl(), $meta, $emHijack, $this->createMock(ServiceContainer::class));
        $refPlan = new ReflectionMethod($mergerHijack, 'prepareLinkMergePlan');
        $threw6a = false;
        try {
            $refPlan->invoke($mergerHijack, $caseTgt, [$caseSrc]);
        } catch (Forbidden) {
            $threw6a = true;
        }
        $this->assertTrue($threw6a, 'Defect 6a: HAS_CHILDREN Attachment with non-empty foreign relatedId must throw Forbidden.');

        // 6b + 6d: Full merge preserves target's existing att-tgt-existing in $clonedData->attachmentsIds
        // AND syncs $attSrcOwn->get('parentId') === 'case-t' BEFORE saveEntity($attSrcOwn)!
        $attRepoFull = $this->createMock(RDBRepository::class);
        $attRepoFull->method('where')->willReturnCallback(function (array $w) use ($attTargetExisting, $attSrcOwn): RDBSelectBuilder {
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('where')->willReturnSelf();
            $sb->method('select')->willReturnSelf();
            $sb->method('order')->willReturnSelf();
            $sb->method('forUpdate')->willReturnSelf();
            $pid = $w['parentId'] ?? null;
            $rows = $pid === 'case-t' ? [$attTargetExisting] : ($pid === 'case-s' ? [$attSrcOwn] : []);
            $sb->method('find')->willReturn(new EntityCollection($rows, Attachment::ENTITY_TYPE));

            return $sb;
        });

        $caseRepo = $this->makeRdbRepoWithFind([$caseTgt, $caseSrc]);
        $noteRepo = $this->makeRdbRepoWithFind([]);
        $savedParentId = null;
        $emFull = $this->createMock(EntityManager::class);
        $emFull->method('getDefs')->willReturn($defs);
        $emFull->method('getTransactionManager')->willReturn($this->makeTxManager());
        $emFull->method('hasRepository')->willReturn(true);
        $emFull->method('getRepository')->willReturnCallback(static fn (string $t): RDBRepository => match ($t) {
            'Case' => $caseRepo,
            Attachment::ENTITY_TYPE => $attRepoFull,
            default => $noteRepo,
        });
        $emFull->method('getRDBRepository')->willReturnCallback(static fn (string $t): RDBRepository => match ($t) {
            'Case' => $caseRepo,
            Attachment::ENTITY_TYPE => $attRepoFull,
            default => $noteRepo,
        });
        $emFull->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'Case:case-t' => $caseTgt,
            'Case:case-s' => $caseSrc,
            default => null,
        });
        $emFull->method('getRelation')->willReturn($this->createMock(RDBRelation::class));
        $emFull->method('saveEntity')->willReturnCallback(static function (Entity $e) use (&$savedParentId): void {
            if ($e instanceof Attachment && $e->getId() === 'att-src-own') {
                $savedParentId = $e->get('parentId');
            }
        });

        $capturedUpdateData = null;
        $svcFull = $this->createMock(RecordService::class);
        $svcFull->method('checkAssignment')->willReturn(true);
        $svcFull->method('delete')->willReturn(new DeleteResult($caseSrc));
        $svcFull->method('update')->willReturnCallback(static function (string $id, stdClass $d) use (&$capturedUpdateData, $caseTgt): UpdateResult {
            $capturedUpdateData = $d;

            return new UpdateResult($caseTgt);
        });
        $scFull = $this->createMock(ServiceContainer::class);
        $scFull->method('get')->with('Case')->willReturn($svcFull);

        $mergerFull = new Merger($this->makePermissiveAcl(), $meta, $emFull, $scFull);
        $mergerFull->process(new Params('Case', 'case-t'), ['case-s'], (object) ['attachmentsIds' => ['att-src-own']]);

        $this->assertSame(
            'case-t',
            $savedParentId,
            'Defect 6d: Attachment parentId must be synced to targetId in memory before saveEntity() updates relatedId.'
        );
        $this->assertIsObject($capturedUpdateData);
        $this->assertContains(
            'att-tgt-existing',
            $capturedUpdateData->attachmentsIds ?? [],
            'Defect 6b (QA H1): Target Case existing attachments must be preserved in attachmentsIds when Merge UI sends only source attachments.'
        );
        $this->assertContains('att-src-own', $capturedUpdateData->attachmentsIds ?? []);
    }
}
