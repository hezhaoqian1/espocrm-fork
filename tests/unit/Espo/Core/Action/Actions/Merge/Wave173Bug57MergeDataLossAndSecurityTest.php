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
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\ORM\Entity as CoreEntity;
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
use stdClass;

class Wave173Bug57MergeDataLossAndSecurityTest extends TestCase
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
        $params = $spec['params'] ?? [];
        $r->method('getParam')->willReturnCallback(static fn (string $p): mixed => $params[$p] ?? null);

        return $r;
    }

    /**
     * @param array<string, array<string, mixed>> $relationSpecs
     * @param array<string, string> $fieldTypes
     * @param array<string, Entity> $mainEntitiesById
     * @param array<string, array<string, list<Entity>>> $relatedByOwnerAndLink
     * @param array<string, list<string>> $targetAlreadyRelatedIds
     * @param array<string, Entity> $attachmentsById
     * @param array<string, list<Entity>> $notesBySourceId
     * @param array<string, mixed> $metadataMap
     * @param list<string> $eventLog
     * @param list<array{link: string, id: string, data: array<string, mixed>}> $updatedColumnsLog
     * @param list<stdClass> $updatedDataLog
     * @param list<Entity> $savedEntitiesLog
     * @param list<Query> $executedQueriesLog
     * @param list<array<string, mixed>> $foreignWhereLog
     */
    private function buildMerger(
        string $entityType,
        array $relationSpecs,
        array $fieldTypes,
        array $mainEntitiesById,
        array $relatedByOwnerAndLink,
        array $targetAlreadyRelatedIds,
        array $attachmentsById,
        array $notesBySourceId,
        array $metadataMap,
        ?Acl $acl,
        array &$eventLog,
        array &$updatedColumnsLog,
        array &$updatedDataLog,
        array &$savedEntitiesLog,
        array &$executedQueriesLog,
        array &$foreignWhereLog,
        ?Entity $refetchedTarget = null,
    ): Merger {
        $tm = $this->createMock(TransactionManager::class);
        $tm->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(function (Query $q) use (&$executedQueriesLog): PDOStatement {
            $executedQueriesLog[] = $q;

            return $this->createMock(PDOStatement::class);
        });

        $relDefsList = [];
        $relDefsMap = [];
        foreach ($relationSpecs as $name => $spec) {
            $rd = $this->makeRelationDefs($name, $spec);
            $relDefsList[] = $rd;
            $relDefsMap[$name] = $rd;
        }

        $fieldDefsMap = [];
        foreach ($fieldTypes as $fName => $fType) {
            $fd = $this->createMock(FieldDefs::class);
            $fd->method('getName')->willReturn($fName);
            $fd->method('getType')->willReturn($fType);
            $fieldDefsMap[$fName] = $fd;
        }

        $mainEntityDefs = $this->createMock(EntityDefs::class);
        $mainEntityDefs->method('getRelationList')->willReturn($relDefsList);
        $mainEntityDefs->method('tryGetRelation')->willReturnCallback(static fn (string $n): ?RelationDefs => $relDefsMap[$n] ?? null);
        $mainEntityDefs->method('getFieldList')->willReturn(array_values($fieldDefsMap));
        $mainEntityDefs->method('hasField')->willReturnCallback(static fn (string $n): bool => isset($fieldDefsMap[$n]));
        $mainEntityDefs->method('getField')->willReturnCallback(static fn (string $n): FieldDefs => $fieldDefsMap[$n]);
        $mainEntityDefs->method('tryGetField')->willReturnCallback(static fn (string $n): ?FieldDefs => $fieldDefsMap[$n] ?? null);
        $mainEntityDefs->method('getAttributeNameList')->willReturn([]);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturnCallback(function (string $t) use ($entityType, $mainEntityDefs, $relationSpecs): EntityDefs {
            if ($t === $entityType) {
                return $mainEntityDefs;
            }

            $fFields = [];
            $fRels = [];
            foreach ($relationSpecs as $spec) {
                if (($spec['foreignEntityType'] ?? null) === $t && isset($spec['foreignRelationName'])) {
                    $fRelName = $spec['foreignRelationName'];
                    if (isset($spec['foreignFieldType'])) {
                        $fd = $this->createMock(FieldDefs::class);
                        $fd->method('getName')->willReturn($fRelName);
                        $fd->method('getType')->willReturn($spec['foreignFieldType']);
                        $fFields[$fRelName] = $fd;
                    }
                    $fr = $this->createMock(RelationDefs::class);
                    $colMap = $spec['foreignColumnAttributeMap'] ?? null;
                    $fr->method('getParam')->willReturnCallback(static fn (string $p): mixed => $p === 'columnAttributeMap' ? $colMap : null);
                    $fRels[$fRelName] = $fr;
                }
            }

            $ed = $this->createMock(EntityDefs::class);
            $ed->method('hasField')->willReturnCallback(static fn (string $f): bool => isset($fFields[$f]));
            $ed->method('tryGetField')->willReturnCallback(static fn (string $f): ?FieldDefs => $fFields[$f] ?? null);
            $ed->method('getRelation')->willReturnCallback(fn (string $r): RelationDefs => $fRels[$r] ?? $this->createMock(RelationDefs::class));
            $ed->method('getAttributeNameList')->willReturn([]);

            return $ed;
        });
        $defs->method('tryGetEntity')->willReturnCallback(static fn (string $t): ?EntityDefs => $defs->getEntity($t));

        $mainRepo = $this->createMock(RDBRepository::class);
        $mainRepo->method('where')->willReturnCallback(function (array $where) use ($entityType, $mainEntitiesById): RDBSelectBuilder {
            $ids = $where['id'] ?? [];
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('select')->willReturnSelf();
            $sb->method('order')->willReturnSelf();
            $sb->method('forUpdate')->willReturnSelf();
            $sb->method('find')->willReturnCallback(static function () use ($entityType, $mainEntitiesById, $ids): EntityCollection {
                $out = [];
                foreach (is_array($ids) ? $ids : [$ids] as $id) {
                    if (is_string($id) && isset($mainEntitiesById[$id])) {
                        $out[] = $mainEntitiesById[$id];
                    }
                }

                return new EntityCollection($out, $entityType);
            });

            return $sb;
        });

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('where')->willReturnCallback(function (array $where) use ($notesBySourceId): RDBSelectBuilder {
            $parentId = $where['parentId'] ?? null;
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('select')->willReturnSelf();
            $sb->method('order')->willReturnSelf();
            $sb->method('forUpdate')->willReturnSelf();
            $sb->method('find')->willReturnCallback(static function () use ($notesBySourceId, $parentId): EntityCollection {
                $items = is_string($parentId) ? ($notesBySourceId[$parentId] ?? []) : [];

                return new EntityCollection($items, Note::ENTITY_TYPE);
            });

            return $sb;
        });

        $attRepo = $this->createMock(RDBRepository::class);
        $attRepo->method('where')->willReturnCallback(function (array $where) use ($attachmentsById, $relatedByOwnerAndLink, &$foreignWhereLog): RDBSelectBuilder {
            $foreignWhereLog[] = ['entity' => Attachment::ENTITY_TYPE, 'where' => $where];
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('where')->willReturnCallback(function (array $w2) use (&$foreignWhereLog, $sb): RDBSelectBuilder {
                $foreignWhereLog[] = ['entity' => Attachment::ENTITY_TYPE, 'where2' => $w2];

                return $sb;
            });
            $sb->method('select')->willReturnSelf();
            $sb->method('order')->willReturnSelf();
            $sb->method('forUpdate')->willReturnSelf();
            $sb->method('findOne')->willReturnCallback(static function () use ($where, $attachmentsById): ?Entity {
                $id = $where['id'] ?? null;

                return is_string($id) ? ($attachmentsById[$id] ?? null) : null;
            });
            $sb->method('find')->willReturnCallback(static function () use ($where, $relatedByOwnerAndLink, $attachmentsById): EntityCollection {
                if (isset($where['id'])) {
                    $ids = is_array($where['id']) ? $where['id'] : [$where['id']];
                    $out = [];
                    foreach ($ids as $id) {
                        if (is_string($id) && isset($attachmentsById[$id])) {
                            $out[] = $attachmentsById[$id];
                        }
                    }

                    return new EntityCollection($out, Attachment::ENTITY_TYPE);
                }

                $pId = $where['parentId'] ?? null;
                $field = $where['field'] ?? 'attachments';
                $roleFilter = $where['role'] ?? null;
                $candidates = is_string($pId) && is_string($field) ? ($relatedByOwnerAndLink[$pId][$field] ?? []) : [];
                $out = [];
                foreach ($candidates as $cand) {
                    if (is_array($roleFilter) && !in_array($cand->get('role'), $roleFilter, true)) {
                        continue;
                    }
                    $out[] = $cand;
                }

                return new EntityCollection($out, Attachment::ENTITY_TYPE);
            });

            return $sb;
        });

        $genericForeignRepoFactory = function (string $fType) use ($relatedByOwnerAndLink, $relationSpecs, &$foreignWhereLog): RDBRepository {
            $repo = $this->createMock(RDBRepository::class);
            $repo->method('where')->willReturnCallback(function (array $where) use ($fType, $relatedByOwnerAndLink, $relationSpecs, &$foreignWhereLog): RDBSelectBuilder {
                $foreignWhereLog[] = ['entity' => $fType, 'where' => $where];
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('where')->willReturnSelf();
                $sb->method('select')->willReturnSelf();
                $sb->method('order')->willReturnSelf();
                $sb->method('forUpdate')->willReturnSelf();
                $sb->method('find')->willReturnCallback(static function () use ($fType, $where, $relatedByOwnerAndLink, $relationSpecs): EntityCollection {
                    $out = [];
                    foreach ($relationSpecs as $linkName => $spec) {
                        if (($spec['foreignEntityType'] ?? null) !== $fType) {
                            continue;
                        }
                        $fk = $spec['foreignKey'] ?? (($spec['foreignRelationName'] ?? '') . 'Id');
                        if (!array_key_exists($fk, $where)) {
                            continue;
                        }
                        $vals = is_array($where[$fk]) ? $where[$fk] : [$where[$fk]];
                        foreach ($vals as $ownerId) {
                            if (is_string($ownerId)) {
                                foreach ($relatedByOwnerAndLink[$ownerId][$linkName] ?? [] as $item) {
                                    $out[] = $item;
                                }
                            }
                        }
                    }

                    return new EntityCollection($out, $fType);
                });

                return $sb;
            });

            return $repo;
        };

        $foreignRepos = [];
        foreach ($relationSpecs as $spec) {
            $ft = $spec['foreignEntityType'] ?? null;
            if (is_string($ft) && $ft !== $entityType && $ft !== Attachment::ENTITY_TYPE && $ft !== Note::ENTITY_TYPE) {
                $foreignRepos[$ft] ??= $genericForeignRepoFactory($ft);
            }
        }

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturnCallback(static function (string $t) use ($entityType, $mainRepo, $noteRepo, $attRepo, $foreignRepos): RDBRepository {
            if ($t === $entityType) {
                return $mainRepo;
            }
            if ($t === Note::ENTITY_TYPE) {
                return $noteRepo;
            }
            if ($t === Attachment::ENTITY_TYPE) {
                return $attRepo;
            }

            return $foreignRepos[$t] ?? $mainRepo;
        });
        $em->method('getRDBRepository')->willReturnCallback(static fn (string $t): RDBRepository => $em->getRepository($t));
        $em->method('getEntityById')->willReturnCallback(static function (string $t, string $id) use ($entityType, $mainEntitiesById, $attachmentsById, $refetchedTarget): ?Entity {
            if ($t === $entityType && $refetchedTarget !== null && $refetchedTarget->getId() === $id) {
                return $refetchedTarget;
            }
            if ($t === $entityType) {
                return $mainEntitiesById[$id] ?? null;
            }
            if ($t === Attachment::ENTITY_TYPE) {
                return $attachmentsById[$id] ?? null;
            }

            return null;
        });
        $em->method('saveEntity')->willReturnCallback(function (Entity $e) use (&$savedEntitiesLog, &$eventLog): Entity {
            $savedEntitiesLog[] = $e;
            $eventLog[] = 'save:' . $e->getEntityType() . ':' . $e->getId();

            return $e;
        });
        $em->method('getRelation')->willReturnCallback(
            function (Entity $owner, string $link) use ($relatedByOwnerAndLink, $targetAlreadyRelatedIds, &$eventLog, &$updatedColumnsLog): RDBRelation {
                $ownerId = $owner->getId();
                $rel = $this->createMock(RDBRelation::class);
                $rel->method('isRelated')->willReturnCallback(
                    static fn (Entity $other): bool => in_array($other->getId(), $targetAlreadyRelatedIds[$link] ?? [], true)
                );
                $rel->method('where')->willReturnCallback(function (array $w) use ($ownerId, $link, $relatedByOwnerAndLink): RDBRelationSelectBuilder {
                    $rsb = $this->createMock(RDBRelationSelectBuilder::class);
                    $rsb->method('findOne')->willReturnCallback(static function () use ($w, $ownerId, $link, $relatedByOwnerAndLink): ?Entity {
                        $wantId = $w['id'] ?? null;
                        foreach ($relatedByOwnerAndLink[$ownerId][$link] ?? [] as $item) {
                            if ($item->getId() === $wantId) {
                                return $item;
                            }
                        }

                        return null;
                    });

                    return $rsb;
                });
                $rel->method('find')->willReturnCallback(static function () use ($ownerId, $link, $relatedByOwnerAndLink): EntityCollection {
                    return new EntityCollection($relatedByOwnerAndLink[$ownerId][$link] ?? [], 'Related');
                });
                $rel->method('relate')->willReturnCallback(function (Entity $other, ?array $cols = null) use ($link, &$eventLog): void {
                    $eventLog[] = 'relate:' . $link . ':' . $other->getId() . ':' . json_encode($cols);
                });
                $rel->method('updateColumns')->willReturnCallback(function (Entity $other, array $cols) use ($link, &$eventLog, &$updatedColumnsLog): void {
                    $updatedColumnsLog[] = ['link' => $link, 'id' => $other->getId(), 'data' => $cols];
                    $eventLog[] = 'updateColumns:' . $link . ':' . $other->getId() . ':' . json_encode($cols);
                });

                return $rel;
            }
        );

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static function (mixed $key) use ($metadataMap): mixed {
            $k = is_array($key) ? implode('.', $key) : (string) $key;

            return $metadataMap[$k] ?? null;
        });

        if ($acl === null) {
            $acl = $this->createMock(Acl::class);
            $acl->method('check')->willReturn(true);
            $acl->method('tryCheck')->willReturn(true);
            $acl->method('checkLink')->willReturn(true);
            $acl->method('checkField')->willReturn(true);
            $acl->method('checkEntityRead')->willReturn(true);
            $acl->method('checkAdmin')->willReturn(true);
            $acl->method('getMapData')->willReturn((object) []);
        }

        $recordService = $this->createMock(RecordService::class);
        $recordService->method('checkAssignment')->willReturn(true);
        $recordService->method('delete')->willReturnCallback(function (string $id) use (&$eventLog): DeleteResult {
            $eventLog[] = 'delete:' . $id;

            return $this->createMock(DeleteResult::class);
        });
        $recordService->method('update')->willReturnCallback(function (string $id, stdClass $data) use (&$eventLog, &$updatedDataLog): UpdateResult {
            $eventLog[] = 'update:' . $id;
            $updatedDataLog[] = clone $data;

            return $this->createMock(UpdateResult::class);
        });

        $sc = $this->createMock(ServiceContainer::class);
        $sc->method('get')->willReturn($recordService);

        return new Merger($acl, $meta, $em, $sc);
    }

    public function testV1HasOnePortalUserTransfersToTargetConflictsWhenBothExistAndSkipsDuplicateIgnoreOriginalLead(): void
    {
        $c1 = $this->makeEntity('Contact', 'c1');
        $c2 = $this->makeEntity('Contact', 'c2');
        $portalUser = $this->makeEntity('User', 'u-portal-src', ['contactId' => 'c2']);
        $origLead = $this->makeEntity('Lead', 'lead-src', ['createdContactId' => 'c2']);

        $relSpecs = [
            'portalUser' => [
                'type' => RelationType::HAS_ONE,
                'foreignEntityType' => 'User',
                'foreignRelationName' => 'contact',
                'foreignKey' => 'contactId',
                'foreignFieldType' => FieldType::LINK,
            ],
            'originalLead' => [
                'type' => RelationType::HAS_ONE,
                'foreignEntityType' => 'Lead',
                'foreignRelationName' => 'createdContact',
                'foreignKey' => 'createdContactId',
                'foreignFieldType' => FieldType::LINK,
            ],
        ];
        $fieldTypes = [
            'portalUser' => FieldType::LINK_ONE,
            'originalLead' => FieldType::LINK_ONE,
        ];
        $metaMap = [
            'entityDefs.Contact.fields.portalUser.readOnly' => true,
            'entityDefs.Contact.fields.originalLead.readOnly' => true,
            'entityDefs.Lead.fields.createdContact.duplicateIgnore' => true,
        ];

        $events = [];
        $updCols = [];
        $updData = [];
        $saved = [];
        $queries = [];
        $fWhere = [];

        // 1a. Target has NO portalUser, source has portalUser -> MUST transfer portalUser and skip duplicateIgnore originalLead!
        $merger = $this->buildMerger(
            'Contact',
            $relSpecs,
            $fieldTypes,
            ['c1' => $c1, 'c2' => $c2],
            ['c2' => ['portalUser' => [$portalUser], 'originalLead' => [$origLead]]],
            [],
            [],
            [],
            $metaMap,
            null,
            $events,
            $updCols,
            $updData,
            $saved,
            $queries,
            $fWhere,
        );

        $merger->process(new Params('Contact', 'c1'), ['c2'], (object) []);

        $this->assertContains(
            'relate:portalUser:u-portal-src:null',
            $events,
            'BUG-57 V1: Source Contact.portalUser (HAS_ONE) must be transferred to target Contact.'
        );
        $this->assertNotContains(
            'relate:originalLead:lead-src:null',
            $events,
            'BUG-57 V1: Immutable Lead.createdContact (duplicateIgnore) HAS_ONE link must NOT be re-linked.'
        );

        // 1b. Both target AND source have distinct active portalUsers -> MUST throw 409 Conflict!
        $targetPortalUser = $this->makeEntity('User', 'u-portal-tgt', ['contactId' => 'c1']);
        $events2 = [];
        $mergerConflict = $this->buildMerger(
            'Contact',
            $relSpecs,
            $fieldTypes,
            ['c1' => $c1, 'c2' => $c2],
            [
                'c1' => ['portalUser' => [$targetPortalUser]],
                'c2' => ['portalUser' => [$portalUser]],
            ],
            [],
            [],
            [],
            $metaMap,
            null,
            $events2,
            $updCols,
            $updData,
            $saved,
            $queries,
            $fWhere,
        );

        $threwConflict = false;
        try {
            $mergerConflict->process(new Params('Contact', 'c1'), ['c2'], (object) []);
        } catch (Conflict) {
            $threwConflict = true;
        }
        $this->assertTrue($threwConflict, 'BUG-57 V1: Merging two Contacts that BOTH have active portalUsers must throw 409 Conflict.');
        $this->assertSame([], $events2, 'BUG-57 V1: Conflict must abort before any DB mutation.');

        // 1c. Non-admin lacking edit access on User.contact (nonAdminReadOnly) -> MUST throw 403 Forbidden
        //     EVEN WHEN BOTH target AND source have distinct portalUsers (R1 Blocker #2: no 409 existence oracle)!
        $nonAdminAcl = $this->createMock(Acl::class);
        $nonAdminAcl->method('check')->willReturn(true);
        $nonAdminAcl->method('tryCheck')->willReturn(true);
        $nonAdminAcl->method('checkLink')->willReturn(true);
        $nonAdminAcl->method('checkAdmin')->willReturn(false);
        $nonAdminAcl->method('getMapData')->willReturn((object) []);
        $nonAdminAcl->method('checkField')->willReturnCallback(
            static fn (string $s, string $f, string $a): bool => !($s === 'User' && $f === 'contact' && $a === Table::ACTION_EDIT)
        );
        $events3 = [];
        $mergerAcl = $this->buildMerger(
            'Contact',
            $relSpecs,
            $fieldTypes,
            ['c1' => $c1, 'c2' => $c2],
            [
                'c1' => ['portalUser' => [$targetPortalUser]],
                'c2' => ['portalUser' => [$portalUser]],
            ],
            [],
            [],
            [],
            $metaMap,
            $nonAdminAcl,
            $events3,
            $updCols,
            $updData,
            $saved,
            $queries,
            $fWhere,
        );
        $threwForbidden = false;
        try {
            $mergerAcl->process(new Params('Contact', 'c1'), ['c2'], (object) []);
        } catch (Forbidden) {
            $threwForbidden = true;
        }
        $this->assertTrue($threwForbidden, 'BUG-57 V1 / R1 Blocker #2: Non-admin lacking User.contact EDIT access must receive 403 Forbidden (not 409 Conflict existence oracle) even when target also has a portalUser.');
    }

    public function testV2aDocumentFileTransfersAttachmentOwnershipBeforeDeleteAndUpdateWhileRejectingForeignFiles(): void
    {
        $doc1 = $this->makeEntity('Document', 'doc1', ['fileId' => 'att-tgt'], ['fileId' => ['type' => AttributeType::FOREIGN_ID]]);
        $doc2 = $this->makeEntity('Document', 'doc2', ['fileId' => 'att-src'], ['fileId' => ['type' => AttributeType::FOREIGN_ID]]);

        $attSrc = $this->makeAttachment('att-src', [
            'relatedType' => 'Document',
            'relatedId' => 'doc2',
            'role' => Attachment::ROLE_ATTACHMENT,
        ]);
        $attForeign = $this->makeAttachment('att-third', [
            'relatedType' => 'Document',
            'relatedId' => 'doc-other',
            'role' => Attachment::ROLE_ATTACHMENT,
        ]);

        $events = [];
        $updCols = [];
        $updData = [];
        $saved = [];
        $queries = [];
        $fWhere = [];

        $merger = $this->buildMerger(
            'Document',
            [],
            ['file' => FieldType::FILE],
            ['doc1' => $doc1, 'doc2' => $doc2],
            [],
            [],
            ['att-src' => $attSrc, 'att-third' => $attForeign],
            [],
            [],
            null,
            $events,
            $updCols,
            $updData,
            $saved,
            $queries,
            $fWhere,
        );

        $merger->process(new Params('Document', 'doc1'), ['doc2'], (object) ['fileId' => 'att-src']);

        $this->assertSame('doc1', $attSrc->get('relatedId'), 'BUG-57 V2a: Source Document.file attachment must be transferred to target Document.');
        $this->assertSame('Document', $attSrc->get('relatedType'));
        $savePos = array_search('save:Attachment:att-src', $events, true);
        $deletePos = array_search('delete:doc2', $events, true);
        $updatePos = array_search('update:doc1', $events, true);
        $this->assertIsInt($savePos, 'BUG-57 V2a: Transferred Attachment must be persisted via saveEntity.');
        $this->assertIsInt($deletePos);
        $this->assertIsInt($updatePos);
        $this->assertLessThan($deletePos, $savePos, 'BUG-57 V2a: File transfer must occur BEFORE deleting source Document.');
        $this->assertLessThan($updatePos, $savePos, 'BUG-57 V2a: File transfer must occur BEFORE updating target Document.');

        // Negative control: attachment belonging to unrelated 3rd-party Document (even if source somehow references its ID) MUST throw Forbidden!
        $doc2Hijack = $this->makeEntity('Document', 'doc2', ['fileId' => 'att-third'], ['fileId' => ['type' => AttributeType::FOREIGN_ID]]);
        $events2 = [];
        $mergerHijack = $this->buildMerger(
            'Document',
            [],
            ['file' => FieldType::FILE],
            ['doc1' => $doc1, 'doc2' => $doc2Hijack],
            [],
            [],
            ['att-third' => $attForeign],
            [],
            [],
            null,
            $events2,
            $updCols,
            $updData,
            $saved,
            $queries,
            $fWhere,
        );
        $threwHijack = false;
        try {
            $mergerHijack->process(new Params('Document', 'doc1'), ['doc2'], (object) ['fileId' => 'att-third']);
        } catch (Forbidden) {
            $threwHijack = true;
        }
        $this->assertTrue($threwHijack, 'BUG-57 V2a: Must NOT transfer an Attachment whose relatedId belongs to an unrelated 3rd-party record.');
        $this->assertSame('doc-other', $attForeign->get('relatedId'));
    }

    public function testV2bCaseAttachmentsHasChildrenMergesRegularAttachmentsSkipsInlineEnforcesReadAclAndSyncsRelatedId(): void
    {
        $case1 = $this->makeEntity('Case', 'case1');
        $case2 = $this->makeEntity('Case', 'case2');

        $regularAtt = $this->makeAttachment('att-reg', [
            'parentType' => 'Case',
            'parentId' => 'case2',
            'relatedType' => 'Case',
            'relatedId' => 'case2',
            'field' => 'attachments',
            'role' => Attachment::ROLE_ATTACHMENT,
        ]);
        $inlineAtt = $this->makeAttachment('att-inline', [
            'parentType' => 'Case',
            'parentId' => 'case2',
            'field' => 'attachments',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
        ]);

        // Non-admin who can READ (NOT EDIT) colleague's Attachment, and can EDIT both Cases!
        $nonAdminAcl = $this->createMock(Acl::class);
        $nonAdminAcl->method('check')->willReturn(true);
        $nonAdminAcl->method('checkLink')->willReturn(true);
        $nonAdminAcl->method('checkField')->willReturn(true);
        $nonAdminAcl->method('checkAdmin')->willReturn(false);
        $nonAdminAcl->method('getMapData')->willReturn((object) []);
        $nonAdminAcl->method('tryCheck')->willReturnCallback(static function (Entity $e, string $action): bool {
            if ($e->getEntityType() === Attachment::ENTITY_TYPE) {
                return $action === Table::ACTION_READ;
            }

            return true;
        });

        $relSpecs = [
            'attachments' => [
                'type' => RelationType::HAS_CHILDREN,
                'foreignEntityType' => Attachment::ENTITY_TYPE,
                'foreignRelationName' => 'parent',
                'foreignKey' => 'parentId',
                'params' => ['foreignType' => 'parentType'],
            ],
        ];

        $events = [];
        $updCols = [];
        $updData = [];
        $saved = [];
        $queries = [];
        $fWhere = [];

        $merger = $this->buildMerger(
            'Case',
            $relSpecs,
            ['attachments' => FieldType::ATTACHMENT_MULTIPLE],
            ['case1' => $case1, 'case2' => $case2],
            ['case2' => ['attachments' => [$regularAtt, $inlineAtt]]],
            [],
            ['att-reg' => $regularAtt, 'att-inline' => $inlineAtt],
            [],
            [],
            $nonAdminAcl,
            $events,
            $updCols,
            $updData,
            $saved,
            $queries,
            $fWhere,
        );

        $merger->process(new Params('Case', 'case1'), ['case2'], (object) ['attachmentsIds' => ['att-existing']]);

        $this->assertContains(
            'relate:attachments:att-reg:null',
            $events,
            'BUG-57 V2b: Case.attachments (HAS_CHILDREN attachmentMultiple) must merge regular ROLE_ATTACHMENT items for non-admin with READ access.'
        );
        $this->assertNotContains(
            'relate:attachments:att-inline:null',
            $events,
            'BUG-57 V2b: ROLE_INLINE_ATTACHMENT must be excluded from Case.attachments merge.'
        );
        $this->assertSame('case1', $regularAtt->get('relatedId'), 'BUG-57 V2b: Attachment relatedId pointing to source Case must be synced to target Case.');
        $this->assertCount(1, $updData);
        $this->assertContains('att-reg', $updData[0]->attachmentsIds ?? [], 'BUG-57 V2b: Merged attachment ID must be unioned into attachmentsIds.');
    }

    public function testV3SharedTargetListOptedOutMonotonicMergeAndColumnsRevertGuard(): void
    {
        $c1 = $this->makeEntity('Contact', 'c1');
        $c2 = $this->makeEntity('Contact', 'c2');
        $c3 = $this->makeEntity('Contact', 'c3');

        // Shared TargetList: target has optedOut=false, source c2 has optedOut=true!
        $tlSharedTarget = $this->makeEntity('TargetList', 'tl-shared', ['isOptedOut' => false], ['isOptedOut' => ['type' => AttributeType::BOOL]]);
        $tlSharedSource = $this->makeEntity('TargetList', 'tl-shared', ['isOptedOut' => true], ['isOptedOut' => ['type' => AttributeType::BOOL]]);

        // New TargetList (not on target): source c2 has optedOut=false, source c3 has optedOut=true!
        $tlNewSrc2 = $this->makeEntity('TargetList', 'tl-new', ['isOptedOut' => false], ['isOptedOut' => ['type' => AttributeType::BOOL]]);
        $tlNewSrc3 = $this->makeEntity('TargetList', 'tl-new', ['isOptedOut' => true], ['isOptedOut' => ['type' => AttributeType::BOOL]]);

        $relSpecs = [
            'targetLists' => [
                'type' => RelationType::MANY_MANY,
                'foreignEntityType' => 'TargetList',
                'foreignRelationName' => 'contacts',
                'foreignColumnAttributeMap' => ['optedOut' => 'isOptedOut'],
            ],
        ];

        $events = [];
        $updCols = [];
        $updData = [];
        $saved = [];
        $queries = [];
        $fWhere = [];

        $merger = $this->buildMerger(
            'Contact',
            $relSpecs,
            ['targetLists' => FieldType::LINK_MULTIPLE],
            ['c1' => $c1, 'c2' => $c2, 'c3' => $c3],
            [
                'c1' => ['targetLists' => [$tlSharedTarget]],
                'c2' => ['targetLists' => [$tlSharedSource, $tlNewSrc2]],
                'c3' => ['targetLists' => [$tlNewSrc3]],
            ],
            ['targetLists' => ['tl-shared']],
            [],
            [],
            [],
            null,
            $events,
            $updCols,
            $updData,
            $saved,
            $queries,
            $fWhere,
        );

        $callerData = (object) [
            'targetListsIds' => ['tl-shared'],
            'targetListsColumns' => (object) [
                'tl-shared' => (object) ['optedOut' => false],
            ],
        ];

        $merger->process(new Params('Contact', 'c1'), ['c2', 'c3'], $callerData);

        // 1. Shared TargetList MUST be upgraded via updateColumns(['optedOut' => true])!
        $this->assertNotEmpty($updCols, 'BUG-57 V3: Shared TargetList with source optedOut=true must call updateColumns(optedOut=true).');
        $this->assertSame('tl-shared', $updCols[0]['id']);
        $this->assertTrue((bool) ($updCols[0]['data']['optedOut'] ?? false));

        // 2. Multi-source new TargetList must monotonically fold optedOut=false || optedOut=true => true!
        $this->assertContains(
            'relate:targetLists:tl-new:{"optedOut":true}',
            $events,
            'BUG-57 V3: Multi-source TargetList merge must fold optedOut monotonically (false || true => true).'
        );

        // 3. targetListsColumns passed into Service::update() MUST NOT revert optedOut back to false (and callerData must stay unmutated)!
        $this->assertCount(1, $updData);
        $this->assertTrue(
            (bool) ($updData[0]->targetListsColumns->{'tl-shared'}->optedOut ?? false),
            'BUG-57 V3: targetListsColumns revert guard must preserve optedOut=true against caller payload optedOut=false.'
        );
        $this->assertFalse(
            $callerData->targetListsColumns->{'tl-shared'}->optedOut,
            'BUG-57 V3: Caller $data object must not be mutated in place.'
        );
    }

    public function testV4CaseCrossAccountMergeRecomputesSuperParentIdAndSyncsNoteAcl(): void
    {
        $case1 = $this->makeEntity('Case', 'case1', [
            'accountId' => 'acc-target',
            'assignedUserId' => 'u-target',
            'teamsIds' => ['team-target'],
        ], [
            'accountId' => ['type' => AttributeType::FOREIGN_ID],
            'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
        ]);
        $case2 = $this->makeEntity('Case', 'case2', [
            'accountId' => 'acc-source',
            'assignedUserId' => 'u-source',
            'teamsIds' => ['team-source'],
        ], [
            'accountId' => ['type' => AttributeType::FOREIGN_ID],
            'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
        ]);

        $note = new Note(Note::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'type' => ['type' => AttributeType::VARCHAR],
                'parentType' => ['type' => AttributeType::VARCHAR],
                'parentId' => ['type' => AttributeType::FOREIGN_ID],
                'superParentType' => ['type' => AttributeType::VARCHAR],
                'superParentId' => ['type' => AttributeType::FOREIGN_ID],
                'relatedType' => ['type' => AttributeType::VARCHAR],
                'relatedId' => ['type' => AttributeType::FOREIGN_ID],
            ],
        ]);
        $note->set([
            'id' => 'note-src-1',
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentId' => 'case2',
            'superParentType' => 'Account',
            'superParentId' => 'acc-source',
            'relatedType' => null,
            'relatedId' => null,
        ]);
        $note->setAsFetched();

        $relSpecs = [
            'account' => [
                'type' => RelationType::BELONGS_TO,
                'foreignEntityType' => 'Account',
                'foreignRelationName' => 'cases',
            ],
        ];

        $events = [];
        $updCols = [];
        $updData = [];
        $saved = [];
        $queries = [];
        $fWhere = [];

        $merger = $this->buildMerger(
            'Case',
            $relSpecs,
            ['account' => FieldType::LINK, 'assignedUser' => FieldType::LINK, 'teams' => FieldType::LINK_MULTIPLE],
            ['case1' => $case1, 'case2' => $case2],
            ['case1' => ['teams' => [$this->makeEntity('Team', 'team-target')]]],
            [],
            [],
            ['case2' => [$note]],
            [],
            null,
            $events,
            $updCols,
            $updData,
            $saved,
            $queries,
            $fWhere,
            refetchedTarget: $case1,
        );

        $merger->process(new Params('Case', 'case1'), ['case2'], (object) []);

        $queriesJson = (string) json_encode(array_map(static fn (Query $q): mixed => $q->getRaw(), $queries));
        $this->assertStringContainsString(
            'acc-target',
            $queriesJson,
            'BUG-57 V4: Migrated Case notes must recompute superParentId to target Case accountId (acc-target).'
        );
        $this->assertStringContainsString(
            'superParentType',
            $queriesJson,
            'BUG-57 V4: Migrated Case notes must update superParentType to Account.'
        );
    }
}
