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
use Espo\Core\Action\Actions\Merge;
use Espo\Core\Action\Actions\Merge\Merger;
use Espo\Core\Action\Data;
use Espo\Core\Action\Params;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\Metadata;
use Espo\Entities\EmailAddress;
use Espo\Entities\Note;
use Espo\Entities\PhoneNumber;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use Espo\Repositories\PhoneNumber as PhoneNumberRepository;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use stdClass;

class MergerTest extends TestCase
{
    private function createEntity(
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
     * @param array<string, Entity> $entitiesByLookup
     * @param array<string, array<string, list<Entity>>> $relationsByEntityId  [entityId => [link => Entity[]]]
     * @param array<string, array<string, list<string>>> $alreadyRelatedIds    [targetId => [link => foreignId[]]]
     * @param array<string, list<Entity>> $notesBySourceId
     * @param array<string, array<string, mixed>> $relationDefsSpec            [link => ['type'=>..., 'foreignEntityType'=>..., 'foreignRelationName'=>..., 'fieldType'=>...]]
     * @param array<string, mixed> $metadataMap
     * @param list<string> $relatedLog
     * @param list<string> $deletedLog
     * @param list<stdClass> $updatedDataLog
     * @param list<Query> $executedQueries
     */
    private function createMergerContext(
        string $entityType,
        array $entitiesByLookup,
        array $relationsByEntityId = [],
        array $alreadyRelatedIds = [],
        array $notesBySourceId = [],
        array $relationDefsSpec = [],
        array $metadataMap = [],
        ?Acl $acl = null,
        ?Closure $checkAssignmentCallback = null,
        bool $hasEmailField = false,
        bool $hasPhoneField = false,
        array &$relatedLog = [],
        array &$deletedLog = [],
        array &$updatedDataLog = [],
        array &$executedQueries = [],
        array &$lockQueryLog = [],
        array $existingEmailsByLower = [],
        array $existingPhonesByNumber = [],
        array &$relateEntitySnapshots = [],
        array $foreignRdbRepos = [],
    ): Merger {
        $tm = $this->createMock(TransactionManager::class);
        $tm->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (Query $q) use (&$executedQueries): PDOStatement {
                $executedQueries[] = $q;

                return $this->createMock(PDOStatement::class);
            }
        );

        $relationDefsList = [];
        $relationDefsMap = [];
        $fieldDefsMap = [];

        foreach ($relationDefsSpec as $linkName => $spec) {
            $relDefs = $this->createMock(RelationDefs::class);
            $relDefs->method('getName')->willReturn($linkName);
            $relDefs->method('getType')->willReturn($spec['type']);
            $foreignType = $spec['foreignEntityType'] ?? null;
            $foreignRel = $spec['foreignRelationName'] ?? null;
            $foreignKey = $spec['foreignKey'] ?? null;
            $localKey = $spec['key'] ?? null;
            $relDefs->method('hasForeignEntityType')->willReturn($foreignType !== null);
            $relDefs->method('tryGetForeignEntityType')->willReturn($foreignType);
            if ($foreignType !== null) {
                $relDefs->method('getForeignEntityType')->willReturn($foreignType);
            }
            $relDefs->method('hasForeignRelationName')->willReturn($foreignRel !== null);
            $relDefs->method('tryGetForeignRelationName')->willReturn($foreignRel);
            if ($foreignRel !== null) {
                $relDefs->method('getForeignRelationName')->willReturn($foreignRel);
            }
            $relDefs->method('hasForeignKey')->willReturn($foreignKey !== null);
            if ($foreignKey !== null) {
                $relDefs->method('getForeignKey')->willReturn($foreignKey);
            }
            $relDefs->method('hasKey')->willReturn($localKey !== null);
            if ($localKey !== null) {
                $relDefs->method('getKey')->willReturn($localKey);
            }
            $relParams = $spec['params'] ?? [];
            $relDefs->method('getParam')->willReturnCallback(
                static fn (string $param): mixed => $relParams[$param] ?? null
            );

            $relationDefsList[] = $relDefs;
            $relationDefsMap[$linkName] = $relDefs;

            if (isset($spec['fieldType'])) {
                $fd = $this->createMock(FieldDefs::class);
                $fd->method('getName')->willReturn($linkName);
                $fd->method('getType')->willReturn($spec['fieldType']);
                $fieldDefsMap[$linkName] = $fd;
            }
        }

        if ($hasEmailField) {
            $fd = $this->createMock(FieldDefs::class);
            $fd->method('getName')->willReturn('emailAddress');
            $fd->method('getType')->willReturn(FieldType::EMAIL);
            $fieldDefsMap['emailAddress'] = $fd;
        }
        if ($hasPhoneField) {
            $fd = $this->createMock(FieldDefs::class);
            $fd->method('getName')->willReturn('phoneNumber');
            $fd->method('getType')->willReturn(FieldType::PHONE);
            $fieldDefsMap['phoneNumber'] = $fd;
        }

        $mainEntityDefs = $this->createMock(EntityDefs::class);
        $mainEntityDefs->method('getRelationList')->willReturn($relationDefsList);
        $mainEntityDefs->method('tryGetRelation')->willReturnCallback(
            static fn (string $name): ?RelationDefs => $relationDefsMap[$name] ?? null
        );
        $mainEntityDefs->method('getFieldList')->willReturn(array_values($fieldDefsMap));
        $mainEntityDefs->method('hasField')->willReturnCallback(
            static fn (string $name): bool => isset($fieldDefsMap[$name])
        );
        $mainEntityDefs->method('getField')->willReturnCallback(
            static fn (string $name): FieldDefs => $fieldDefsMap[$name]
        );
        $mainEntityDefs->method('tryGetField')->willReturnCallback(
            static fn (string $name): ?FieldDefs => $fieldDefsMap[$name] ?? null
        );

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturnCallback(
            function (string $type) use ($entityType, $mainEntityDefs, $relationDefsSpec): EntityDefs {
                if ($type === $entityType) {
                    return $mainEntityDefs;
                }

                $foreignFields = [];
                foreach ($relationDefsSpec as $spec) {
                    if (($spec['foreignEntityType'] ?? null) === $type && isset($spec['foreignFieldType']) && isset($spec['foreignRelationName'])) {
                        $fd = $this->createMock(FieldDefs::class);
                        $fd->method('getName')->willReturn($spec['foreignRelationName']);
                        $fd->method('getType')->willReturn($spec['foreignFieldType']);
                        $foreignFields[$spec['foreignRelationName']] = $fd;
                    }
                }

                $fDefs = $this->createMock(EntityDefs::class);
                $fDefs->method('hasField')->willReturnCallback(
                    static fn (string $f): bool => isset($foreignFields[$f])
                );
                $fDefs->method('tryGetField')->willReturnCallback(
                    static fn (string $f): ?FieldDefs => $foreignFields[$f] ?? null
                );
                $fDefs->method('getRelation')->willReturnCallback(function (string $relName) use ($type, $relationDefsSpec): RelationDefs {
                    $colMap = null;
                    foreach ($relationDefsSpec as $spec) {
                        if (
                            ($spec['foreignEntityType'] ?? null) === $type &&
                            ($spec['foreignRelationName'] ?? null) === $relName &&
                            isset($spec['foreignColumnAttributeMap'])
                        ) {
                            $colMap = $spec['foreignColumnAttributeMap'];
                        }
                    }

                    $r = $this->createMock(RelationDefs::class);
                    $r->method('getParam')->willReturnCallback(
                        static fn (string $param): mixed => $param === 'columnAttributeMap' ? $colMap : null
                    );

                    return $r;
                });

                return $fDefs;
            }
        );

        $entityRepo = $this->createMock(RDBRepository::class);
        $entityRepo->method('where')->willReturnCallback(
            function (array $where) use ($entityType, $entitiesByLookup, &$lockQueryLog): RDBSelectBuilder {
                $idClause = $where['id'] ?? null;
                $orderedBy = null;
                $isForUpdate = false;

                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('select')->willReturn($sb);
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
                    static function () use ($entityType, $entitiesByLookup, $where, $idClause, &$orderedBy, &$isForUpdate, &$lockQueryLog): EntityCollection {
                        $lockQueryLog[] = [
                            'method' => 'find',
                            'where' => $where,
                            'ids' => $idClause,
                            'order' => $orderedBy,
                            'forUpdate' => $isForUpdate,
                        ];

                        $found = [];
                        $seen = [];
                        foreach (is_array($idClause) ? $idClause : [$idClause] as $lookupId) {
                            if (is_string($lookupId) && isset($entitiesByLookup[$lookupId])) {
                                $e = $entitiesByLookup[$lookupId];
                                $k = "\0" . $e->getId();
                                if (!isset($seen[$k])) {
                                    $seen[$k] = true;
                                    $found[] = $e;
                                }
                            }
                        }

                        return new EntityCollection($found, $entityType);
                    }
                );
                $sb->method('findOne')->willReturnCallback(
                    static function () use ($entitiesByLookup, $idClause, &$isForUpdate, &$lockQueryLog): ?Entity {
                        $lockQueryLog[] = [
                            'method' => 'findOne',
                            'ids' => $idClause,
                            'forUpdate' => $isForUpdate,
                        ];

                        return is_string($idClause) ? ($entitiesByLookup[$idClause] ?? null) : null;
                    }
                );

                return $sb;
            }
        );

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('where')->willReturnCallback(
            function (array $where) use ($notesBySourceId): RDBSelectBuilder {
                $parentId = is_string($where['parentId'] ?? null) ? $where['parentId'] : '';
                $notes = $notesBySourceId[$parentId] ?? [];

                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('find')->willReturn(new EntityCollection($notes, Note::ENTITY_TYPE));

                return $sb;
            }
        );

        $emailRepo = $this->createMock(EmailAddressRepository::class);
        $emailRepo->method('getByAddress')->willReturnCallback(
            static fn (string $addr): ?EmailAddress => $existingEmailsByLower[strtolower($addr)] ?? null
        );
        $phoneRepo = $this->createMock(PhoneNumberRepository::class);
        $phoneRepo->method('getByNumber')->willReturnCallback(
            static fn (string $num): ?PhoneNumber => $existingPhonesByNumber[$num] ?? null
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getDefs')->willReturn($defs);
        $em->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => isset($foreignRdbRepos[$type])
        );
        $em->method('getRepository')->willReturnCallback(
            static fn (string $type) => $foreignRdbRepos[$type] ?? match ($type) {
                EmailAddress::ENTITY_TYPE => $emailRepo,
                PhoneNumber::ENTITY_TYPE => $phoneRepo,
                default => null,
            }
        );
        $em->method('getRDBRepository')->willReturnCallback(
            static fn (string $type): RDBRepository => $foreignRdbRepos[$type] ?? match ($type) {
                Note::ENTITY_TYPE => $noteRepo,
                $entityType => $entityRepo,
                default => throw new \LogicException("Unexpected repo $type"),
            }
        );
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => $entitiesByLookup[$id] ?? null
        );
        $em->method('getRelation')->willReturnCallback(
            function (Entity $entity, string $link) use ($relationsByEntityId, $alreadyRelatedIds, &$relatedLog, &$relateEntitySnapshots): RDBRelation {
                $entityId = $entity->getId();
                $items = $relationsByEntityId[$entityId][$link] ?? [];
                $already = $alreadyRelatedIds[$entityId][$link] ?? [];

                $rel = $this->createMock(RDBRelation::class);
                $rel->method('find')->willReturn(new EntityCollection($items));
                $rel->method('where')->willReturnCallback(function (array $where) use ($items): RDBRelationSelectBuilder {
                    $targetId = is_string($where['id'] ?? null) ? $where['id'] : null;
                    $matched = null;
                    foreach ($items as $item) {
                        if ($targetId === null || $item->getId() === $targetId) {
                            $matched = $item;
                            break;
                        }
                    }

                    $sb = $this->createMock(RDBRelationSelectBuilder::class);
                    $sb->method('findOne')->willReturn($matched);
                    $sb->method('find')->willReturn(new EntityCollection($matched !== null ? [$matched] : []));

                    return $sb;
                });
                $rel->method('order')->willReturnCallback(function () use ($items): RDBRelationSelectBuilder {
                    $sb = $this->createMock(RDBRelationSelectBuilder::class);
                    $sb->method('find')->willReturn(new EntityCollection($items));

                    return $sb;
                });
                $rel->method('isRelated')->willReturnCallback(
                    static fn (Entity $related): bool => in_array($related->getId(), $already, true)
                );
                $rel->method('relate')->willReturnCallback(
                    static function (Entity $related) use ($entity, $entityId, $link, &$relatedLog, &$relateEntitySnapshots): void {
                        $relatedLog[] = "{$entityId}:{$link}:{$related->getId()}";
                        $relateEntitySnapshots[] = clone $entity;
                    }
                );

                return $rel;
            }
        );

        if ($acl === null) {
            $acl = $this->createMock(Acl::class);
            $acl->method('check')->willReturn(true);
            $acl->method('tryCheck')->willReturn(true);
            $acl->method('checkLink')->willReturn(true);
            $acl->method('checkField')->willReturn(true);
            $acl->method('checkEntityRead')->willReturn(true);
            $acl->method('checkAdmin')->willReturn(false);
        }

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (array|string $path) use ($metadataMap): mixed {
                $key = is_array($path) ? implode('.', $path) : $path;

                return $metadataMap[$key] ?? null;
            }
        );

        $recordService = $this->createMock(RecordService::class);
        $recordService->method('checkAssignment')->willReturnCallback(
            $checkAssignmentCallback ?? static fn (Entity $e): bool => true
        );
        $recordService->method('delete')->willReturnCallback(
            function (string $id) use (&$deletedLog): \Espo\Core\Record\DeleteResult {
                $deletedLog[] = $id;

                return $this->createMock(\Espo\Core\Record\DeleteResult::class);
            }
        );
        $recordService->method('update')->willReturnCallback(
            function (string $id, stdClass $data) use (&$updatedDataLog, $entitiesByLookup): \Espo\Core\Record\UpdateResult {
                $updatedDataLog[] = clone $data;

                return $this->createMock(\Espo\Core\Record\UpdateResult::class);
            }
        );

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with($entityType)->willReturn($recordService);

        return new Merger($acl, $metadata, $em, $serviceContainer);
    }

    public function testMergeActionChecksScopeReadEditDeleteAndValidatesSourceIdList(): void
    {
        // 1. Missing ACTION_DELETE scope access throws Forbidden before calling Merger.
        $aclNoDelete = $this->createMock(Acl::class);
        $aclNoDelete->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action): bool => $action !== Table::ACTION_DELETE
        );
        $mergerNever = $this->createMock(Merger::class);
        $mergerNever->expects($this->never())->method('process');

        $action = new Merge($aclNoDelete, $mergerNever);

        $threwForbidden = false;
        try {
            $action->process(
                new Params('Contact', 'c1'),
                Data::fromRaw((object) ['sourceIdList' => ['c2'], 'attributes' => (object) []])
            );
        } catch (Forbidden) {
            $threwForbidden = true;
        }
        $this->assertTrue($threwForbidden, 'Merge action must require ACTION_DELETE scope access.');

        // 2. Empty sourceIdList or non-string/empty elements throw BadRequest (never TypeError).
        $aclAllow = $this->createMock(Acl::class);
        $aclAllow->method('checkScope')->willReturn(true);
        $actionAllow = new Merge($aclAllow, $mergerNever);

        foreach ([[], [123], [''], [null], ['c2', 456]] as $badList) {
            $threwBadRequest = false;
            try {
                $actionAllow->process(
                    new Params('Contact', 'c1'),
                    Data::fromRaw((object) ['sourceIdList' => $badList, 'attributes' => (object) []])
                );
            } catch (BadRequest) {
                $threwBadRequest = true;
            }
            $this->assertTrue($threwBadRequest, 'Merge action must reject invalid sourceIdList with BadRequest.');
        }
    }

    public function testSelfMergeAndDuplicateSourceIdsThrowBadRequestBeforeAnyDelete(): void
    {
        $c1 = $this->createEntity('Contact', 'c1');
        $c2 = $this->createEntity('Contact', 'c2');
        $deletedLog = [];

        $merger = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'C1' => $c1, 'c2' => $c2, 'C2' => $c2],
            deletedLog: $deletedLog,
        );

        foreach ([['c1'], ['C1'], ['c2', 'c2'], ['c2', 'C2'], []] as $badSources) {
            $threw = false;
            try {
                $merger->process(new Params('Contact', 'c1'), $badSources, (object) []);
            } catch (BadRequest) {
                $threw = true;
            }
            $this->assertTrue($threw, 'Expected BadRequest for sourceIdList: ' . json_encode($badSources));
        }

        $this->assertSame([], $deletedLog, 'Self-merge or duplicate sources must NEVER delete any record.');
    }

    public function testTargetReadAclAndLockedRecordsFailBeforeMutation(): void
    {
        $c1 = $this->createEntity('Contact', 'c1');
        $c2 = $this->createEntity('Contact', 'c2');
        $deletedLog = [];

        // 1. Target unreadable (edit=true, read=false) -> Forbidden.
        $aclNoTargetRead = $this->createMock(Acl::class);
        $aclNoTargetRead->method('check')->willReturnCallback(
            static fn (Entity|string $subj, ?string $action): bool => !($subj === $c1 && $action === Table::ACTION_READ)
        );
        $merger1 = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2],
            acl: $aclNoTargetRead,
            deletedLog: $deletedLog,
        );

        $threwForbidden = false;
        try {
            $merger1->process(new Params('Contact', 'c1'), ['c2'], (object) []);
        } catch (Forbidden) {
            $threwForbidden = true;
        }
        $this->assertTrue($threwForbidden);
        $this->assertSame([], $deletedLog);

        // 2. Locked target and locked source -> Conflict before any delete.
        $lockedTarget = $this->createEntity('Contact', 'c1', ['isLocked' => true]);
        $mergerLockedTarget = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $lockedTarget, 'c2' => $c2],
            deletedLog: $deletedLog,
        );

        $threwLockedTarget = false;
        try {
            $mergerLockedTarget->process(new Params('Contact', 'c1'), ['c2'], (object) []);
        } catch (Conflict) {
            $threwLockedTarget = true;
        }
        $this->assertTrue($threwLockedTarget);

        $lockedSource = $this->createEntity('Contact', 'c2', ['isLocked' => true]);
        $mergerLockedSource = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $lockedSource],
            deletedLog: $deletedLog,
        );

        $threwLockedSource = false;
        try {
            $mergerLockedSource->process(new Params('Contact', 'c1'), ['c2'], (object) []);
        } catch (Conflict) {
            $threwLockedSource = true;
        }
        $this->assertTrue($threwLockedSource);
        $this->assertSame([], $deletedLog);
    }

    public function testNoteReparentingRequiresStreamAclAndNoteReadAclAndFiltersDeleted(): void
    {
        $c1 = $this->createEntity('Contact', 'c1');
        $c2 = $this->createEntity('Contact', 'c2');
        $note = $this->createEntity(Note::ENTITY_TYPE, 'n1');

        // 1. Source has a note, user lacks ACTION_STREAM on source -> Forbidden, 0 queries, 0 deletes.
        $queries1 = [];
        $deleted1 = [];
        $aclNoStream = $this->createMock(Acl::class);
        $aclNoStream->method('check')->willReturn(true);
        $aclNoStream->method('tryCheck')->willReturnCallback(
            static fn (Entity|string $subj, ?string $action): bool => $action !== Table::ACTION_STREAM
        );
        $aclNoStream->method('checkEntityRead')->willReturn(true);
        $aclNoStream->method('checkLink')->willReturn(true);
        $aclNoStream->method('checkField')->willReturn(true);

        $merger1 = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2],
            notesBySourceId: ['c2' => [$note]],
            acl: $aclNoStream,
            deletedLog: $deleted1,
            executedQueries: $queries1,
        );

        $threwStream = false;
        try {
            $merger1->process(new Params('Contact', 'c1'), ['c2'], (object) []);
        } catch (Forbidden) {
            $threwStream = true;
        }
        $this->assertTrue($threwStream, 'Merging a source with notes without ACTION_STREAM must throw Forbidden.');
        $this->assertSame([], $queries1);
        $this->assertSame([], $deleted1);

        // 2. User has ACTION_STREAM, but Note::checkEntityRead() denies (e.g. internal/unreadable email note) -> Forbidden.
        $queries2 = [];
        $aclNoNoteRead = $this->createMock(Acl::class);
        $aclNoNoteRead->method('check')->willReturn(true);
        $aclNoNoteRead->method('tryCheck')->willReturn(true);
        $aclNoNoteRead->method('checkEntityRead')->willReturn(false);
        $aclNoNoteRead->method('checkLink')->willReturn(true);
        $aclNoNoteRead->method('checkField')->willReturn(true);

        $merger2 = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2],
            notesBySourceId: ['c2' => [$note]],
            acl: $aclNoNoteRead,
            executedQueries: $queries2,
        );

        $threwNoteRead = false;
        try {
            $merger2->process(new Params('Contact', 'c1'), ['c2'], (object) []);
        } catch (Forbidden) {
            $threwNoteRead = true;
        }
        $this->assertTrue($threwNoteRead, 'Merging an unreadable Note must throw Forbidden.');
        $this->assertSame([], $queries2);

        // 3. Source has 0 notes & ACTION_STREAM=false -> succeeds cleanly without running UPDATE note.
        $queries3 = [];
        $merger3 = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2],
            notesBySourceId: ['c2' => []],
            acl: $aclNoStream,
            executedQueries: $queries3,
        );
        $merger3->process(new Params('Contact', 'c1'), ['c2'], (object) []);
        $this->assertSame([], $queries3);

        // 4. Authorized note -> UPDATE targets verified IDs with deleted => false.
        $queries4 = [];
        $merger4 = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2],
            notesBySourceId: ['c2' => [$note]],
            executedQueries: $queries4,
        );
        $merger4->process(new Params('Contact', 'c1'), ['c2'], (object) []);
        $this->assertCount(1, $queries4);
        $this->assertInstanceOf(Update::class, $queries4[0]);
        $where = $queries4[0]->getRaw()['whereClause'] ?? [];
        $this->assertSame(['n1'], $where['id'] ?? null);
        $this->assertSame(false, $where['deleted'] ?? null);
    }

    public function testLinkAndForeignEntityAclAndLockedRelatedRecordFailClosed(): void
    {
        $c1 = $this->createEntity('Contact', 'c1');
        $c2 = $this->createEntity('Contact', 'c2');
        $opp = $this->createEntity('Opportunity', 'opp1');
        $team = $this->createEntity('Team', 'team1');
        $meeting = $this->createEntity('Meeting', 'm1');
        $lockedMeeting = $this->createEntity('Meeting', 'm-locked', ['isLocked' => true]);

        // 1. MANY_MANY non-linkMultiple (opportunities) requires ACTION_EDIT on Opportunity; read-only denies.
        $related1 = [];
        $deleted1 = [];
        $aclReadOnlyOpp = $this->createMock(Acl::class);
        $aclReadOnlyOpp->method('check')->willReturn(true);
        $aclReadOnlyOpp->method('tryCheck')->willReturnCallback(
            static fn (Entity|string $subj, ?string $action): bool => !($subj === $opp && $action === Table::ACTION_EDIT)
        );
        $aclReadOnlyOpp->method('checkLink')->willReturn(true);
        $aclReadOnlyOpp->method('checkField')->willReturn(true);
        $aclReadOnlyOpp->method('checkEntityRead')->willReturn(true);

        $mergerOpp = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2],
            relationsByEntityId: ['c2' => ['opportunities' => [$opp]]],
            relationDefsSpec: [
                'opportunities' => ['type' => RelationType::MANY_MANY, 'foreignEntityType' => 'Opportunity'],
            ],
            acl: $aclReadOnlyOpp,
            relatedLog: $related1,
            deletedLog: $deleted1,
        );
        $threwOpp = false;
        try {
            $mergerOpp->process(new Params('Contact', 'c1'), ['c2'], (object) []);
        } catch (Forbidden) {
            $threwOpp = true;
        }
        $this->assertTrue($threwOpp, 'Non-linkMultiple MANY_MANY merge must require foreign ACTION_EDIT.');
        $this->assertSame([], $related1);
        $this->assertSame([], $deleted1);

        // 2. MANY_MANY linkMultiple (teams) requires ACTION_READ on Team (succeeds even when Team ACTION_EDIT=false).
        $related2 = [];
        $aclTeamReadOnly = $this->createMock(Acl::class);
        $aclTeamReadOnly->method('check')->willReturn(true);
        $aclTeamReadOnly->method('tryCheck')->willReturnCallback(
            static fn (Entity|string $subj, ?string $action): bool => !($subj === $team && $action === Table::ACTION_EDIT)
        );
        $aclTeamReadOnly->method('checkLink')->willReturn(true);
        $aclTeamReadOnly->method('checkField')->willReturn(true);
        $aclTeamReadOnly->method('checkEntityRead')->willReturn(true);

        $mergerTeam = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2],
            relationsByEntityId: ['c2' => ['teams' => [$team]]],
            relationDefsSpec: [
                'teams' => ['type' => RelationType::MANY_MANY, 'foreignEntityType' => 'Team', 'fieldType' => FieldType::LINK_MULTIPLE],
            ],
            acl: $aclTeamReadOnly,
            relatedLog: $related2,
        );
        $mergerTeam->process(new Params('Contact', 'c1'), ['c2'], (object) []);
        $this->assertSame(['c1:teams:team1'], $related2);

        // 3. HAS_MANY with entityAcl.links.<link>.readOnly=true (e.g. Email.tasks) is blocked via checkLink ACTION_EDIT.
        $e1 = $this->createEntity('Email', 'e1');
        $e2 = $this->createEntity('Email', 'e2');
        $task = $this->createEntity('Task', 't1');
        $aclEmailTasksRo = $this->createMock(Acl::class);
        $aclEmailTasksRo->method('check')->willReturn(true);
        $aclEmailTasksRo->method('tryCheck')->willReturn(true);
        $aclEmailTasksRo->method('checkField')->willReturn(true);
        $aclEmailTasksRo->method('checkEntityRead')->willReturn(true);
        $aclEmailTasksRo->method('checkLink')->willReturnCallback(
            static fn (string $scope, string $link, string $action = Table::ACTION_READ): bool =>
                !($scope === 'Email' && $link === 'tasks' && $action === Table::ACTION_EDIT)
        );
        $mergerReadOnlyAclLink = $this->createMergerContext(
            entityType: 'Email',
            entitiesByLookup: ['e1' => $e1, 'e2' => $e2],
            relationsByEntityId: ['e2' => ['tasks' => [$task]]],
            relationDefsSpec: [
                'tasks' => ['type' => RelationType::HAS_MANY, 'foreignEntityType' => 'Task', 'foreignRelationName' => 'email'],
            ],
            metadataMap: [
                'entityAcl.Email.links.tasks' => ['readOnly' => true],
            ],
            acl: $aclEmailTasksRo,
        );
        $threwReadOnlyLink = false;
        try {
            $mergerReadOnlyAclLink->process(new Params('Email', 'e1'), ['e2'], (object) []);
        } catch (Forbidden) {
            $threwReadOnlyLink = true;
        }
        $this->assertTrue($threwReadOnlyLink, 'entityAcl readOnly HAS_MANY link must be rejected.');

        // 3b. HAS_CHILDREN parent-mirror link with entityAcl.links.<link>.readOnly=true is also blocked.
        $mergerReadOnlyChildren = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2],
            relationsByEntityId: ['c2' => ['meetingsChildren' => [$meeting]]],
            relationDefsSpec: [
                'meetingsChildren' => ['type' => RelationType::HAS_CHILDREN, 'foreignEntityType' => 'Meeting', 'foreignRelationName' => 'parent'],
            ],
            metadataMap: [
                'entityAcl.Contact.links.meetingsChildren' => ['readOnly' => true],
            ],
        );
        $threwReadOnlyChildren = false;
        try {
            $mergerReadOnlyChildren->process(new Params('Contact', 'c1'), ['c2'], (object) []);
        } catch (Forbidden) {
            $threwReadOnlyChildren = true;
        }
        $this->assertTrue($threwReadOnlyChildren, 'entityAcl readOnly HAS_CHILDREN link must be rejected.');

        // 4. Locked HAS_CHILDREN related record throws Conflict before mutating.
        $mergerLockedChild = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2],
            relationsByEntityId: ['c2' => ['meetingsChildren' => [$lockedMeeting]]],
            relationDefsSpec: [
                'meetingsChildren' => ['type' => RelationType::HAS_CHILDREN, 'foreignEntityType' => 'Meeting', 'foreignRelationName' => 'parent'],
            ],
        );
        $threwLockedChild = false;
        try {
            $mergerLockedChild->process(new Params('Contact', 'c1'), ['c2'], (object) []);
        } catch (Conflict) {
            $threwLockedChild = true;
        }
        $this->assertTrue($threwLockedChild, 'Locked HAS_CHILDREN related record must fail with Conflict.');

        // 5. Unlocked HAS_CHILDREN (Lead.meetingsChildren pattern: entityDefs readOnly only, NOT entityAcl) succeeds.
        $related5 = [];
        $mergerMeeting = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2],
            relationsByEntityId: ['c2' => ['meetingsChildren' => [$meeting]]],
            relationDefsSpec: [
                'meetingsChildren' => ['type' => RelationType::HAS_CHILDREN, 'foreignEntityType' => 'Meeting', 'foreignRelationName' => 'parent'],
            ],
            relatedLog: $related5,
        );
        $mergerMeeting->process(new Params('Contact', 'c1'), ['c2'], (object) []);
        $this->assertSame(['c1:meetingsChildren:m1'], $related5);
    }

    public function testAssignmentPermissionCheckedOnMergedTeamsBeforeMutation(): void
    {
        $c1 = $this->createEntity('Contact', 'c1', ['teamsIds' => ['t-own']]);
        $c2 = $this->createEntity('Contact', 'c2', ['teamsIds' => ['t-exec']]);
        $teamOwn = $this->createEntity('Team', 't-own');
        $teamExec = $this->createEntity('Team', 't-exec');
        $relatedLog = [];
        $deletedLog = [];

        $merger = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2],
            relationsByEntityId: [
                'c1' => ['teams' => [$teamOwn]],
                'c2' => ['teams' => [$teamExec]],
            ],
            relationDefsSpec: [
                'teams' => ['type' => RelationType::MANY_MANY, 'foreignEntityType' => 'Team', 'fieldType' => FieldType::LINK_MULTIPLE],
            ],
            checkAssignmentCallback: static function (Entity $e): bool {
                $ids = $e->get('teamsIds') ?? [];

                return !in_array('t-exec', $ids, true);
            },
            relatedLog: $relatedLog,
            deletedLog: $deletedLog,
        );

        $threw = false;
        try {
            $merger->process(new Params('Contact', 'c1'), ['c2'], (object) []);
        } catch (Forbidden) {
            $threw = true;
        }

        $this->assertTrue($threw, 'Merged teams must be checked via checkAssignment() before relating/deleting.');
        $this->assertSame([], $relatedLog);
        $this->assertSame([], $deletedLog);
    }

    public function testDeduplicatesEmailsAndPhonesAndSkipsSelfAndAlreadyRelatedManyMany(): void
    {
        $c1 = $this->createEntity('Contact', 'c1');
        $c2 = $this->createEntity('Contact', 'c2');
        $accShared = $this->createEntity('Account', 'acc-shared');
        $accNew = $this->createEntity('Account', 'acc-new');

        $emailShared1 = $this->createMock(EmailAddress::class);
        $emailShared1->method('getAddress')->willReturn('Shared@Example.com');
        $emailShared1->method('isOptedOut')->willReturn(false);
        $emailShared1->method('isInvalid')->willReturn(false);

        $emailShared2 = $this->createMock(EmailAddress::class);
        $emailShared2->method('getAddress')->willReturn('shared@example.com');
        $emailShared2->method('isOptedOut')->willReturn(true);
        $emailShared2->method('isInvalid')->willReturn(false);

        $emailExtra = $this->createMock(EmailAddress::class);
        $emailExtra->method('getAddress')->willReturn('extra@example.com');
        $emailExtra->method('isOptedOut')->willReturn(false);
        $emailExtra->method('isInvalid')->willReturn(true);

        $phoneShared1 = $this->createMock(PhoneNumber::class);
        $phoneShared1->method('getNumber')->willReturn('+15550001111');
        $phoneShared1->method('isOptedOut')->willReturn(false);
        $phoneShared1->method('isInvalid')->willReturn(false);
        $phoneShared1->method('getType')->willReturn('Mobile');

        $phoneShared2 = $this->createMock(PhoneNumber::class);
        $phoneShared2->method('getNumber')->willReturn('+15550001111');
        $phoneShared2->method('isOptedOut')->willReturn(true);
        $phoneShared2->method('isInvalid')->willReturn(false);
        $phoneShared2->method('getType')->willReturn('Office');

        $phoneExtra = $this->createMock(PhoneNumber::class);
        $phoneExtra->method('getNumber')->willReturn('+15550002222');
        $phoneExtra->method('isOptedOut')->willReturn(false);
        $phoneExtra->method('isInvalid')->willReturn(false);
        $phoneExtra->method('getType')->willReturn('Office');

        $relatedLog = [];
        $updatedDataLog = [];

        $merger = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2],
            relationsByEntityId: [
                'c1' => [
                    'emailAddresses' => [$emailShared1],
                    'phoneNumbers' => [$phoneShared1],
                ],
                'c2' => [
                    'emailAddresses' => [$emailShared2, $emailExtra],
                    'phoneNumbers' => [$phoneShared2, $phoneExtra],
                    'accounts' => [$accShared, $accNew],
                    'peers' => [$c1],
                ],
            ],
            alreadyRelatedIds: [
                'c1' => ['accounts' => ['acc-shared']],
            ],
            relationDefsSpec: [
                'accounts' => ['type' => RelationType::MANY_MANY, 'foreignEntityType' => 'Account', 'fieldType' => FieldType::LINK_MULTIPLE],
                'peers' => ['type' => RelationType::MANY_MANY, 'foreignEntityType' => 'Contact'],
            ],
            hasEmailField: true,
            hasPhoneField: true,
            relatedLog: $relatedLog,
            updatedDataLog: $updatedDataLog,
        );

        $merger->process(new Params('Contact', 'c1'), ['c2'], (object) []);

        // 1. Self-link ('c1') and already-related M:M ('acc-shared') must both be skipped.
        $this->assertSame(['c1:accounts:acc-new'], $relatedLog);

        // 2. Deduplicated emails & phones preserve target's primary=true (never overwritten by duplicate primary=false).
        $this->assertCount(1, $updatedDataLog);
        $updatePayload = $updatedDataLog[0];

        $this->assertCount(2, $updatePayload->emailAddressData);
        $this->assertSame('Shared@Example.com', $updatePayload->emailAddressData[0]->emailAddress);
        $this->assertTrue($updatePayload->emailAddressData[0]->primary);
        $this->assertFalse($updatePayload->emailAddressData[0]->optOut);
        $this->assertSame('extra@example.com', $updatePayload->emailAddressData[1]->emailAddress);
        $this->assertFalse($updatePayload->emailAddressData[1]->primary);

        $this->assertCount(2, $updatePayload->phoneNumberData);
        $this->assertSame('+15550001111', $updatePayload->phoneNumberData[0]->phoneNumber);
        $this->assertTrue($updatePayload->phoneNumberData[0]->primary);
        $this->assertFalse($updatePayload->phoneNumberData[0]->optOut);
        $this->assertSame('+15550002222', $updatePayload->phoneNumberData[1]->phoneNumber);
        $this->assertFalse($updatePayload->phoneNumberData[1]->primary);
    }

    public function testAcquiresDeterministicSortedForUpdateLocks(): void
    {
        $c1 = $this->createEntity('Contact', 'c1');
        $c2 = $this->createEntity('Contact', 'c2');
        $c3 = $this->createEntity('Contact', 'c3');
        $lockQueryLog = [];

        $merger = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2, 'c3' => $c3],
            lockQueryLog: $lockQueryLog,
        );

        // Pass unsorted target ('c3') + sources (['c2', 'c1']) -> lock IDs MUST be sorted ascending with FOR UPDATE.
        $merger->process(new Params('Contact', 'c3'), ['c2', 'c1'], (object) []);

        $this->assertCount(1, $lockQueryLog);
        $this->assertSame('find', $lockQueryLog[0]['method']);
        $this->assertSame(['c1', 'c2', 'c3'], $lockQueryLog[0]['ids']);
        $this->assertSame('id', $lockQueryLog[0]['order']);
        $this->assertTrue($lockQueryLog[0]['forUpdate']);
    }

    public function testManyManyCollaboratorsAllowedWhileForeignLinkAclBlocksPortalUsers(): void
    {
        // 1. Case.collaborators: MANY_MANY + linkMultiple field, entityAcl marks links.collaborators readOnly=true
        //    (checkLink EDIT=false, READ=true), fields.collaborators READ & EDIT=true -> MUST succeed (matches LinkCheck).
        $case1 = $this->createEntity('Case', 'case1');
        $case2 = $this->createEntity('Case', 'case2');
        $user1 = $this->createEntity('User', 'u1');
        $relatedCase = [];

        $aclCase = $this->createMock(Acl::class);
        $aclCase->method('check')->willReturn(true);
        $aclCase->method('tryCheck')->willReturn(true);
        $aclCase->method('checkField')->willReturn(true);
        $aclCase->method('checkEntityRead')->willReturn(true);
        $aclCase->method('checkLink')->willReturnCallback(
            static fn (string $scope, string $link, string $action = Table::ACTION_READ): bool =>
                !($scope === 'Case' && $link === 'collaborators' && $action === Table::ACTION_EDIT)
        );

        $mergerCase = $this->createMergerContext(
            entityType: 'Case',
            entitiesByLookup: ['case1' => $case1, 'case2' => $case2],
            relationsByEntityId: ['case2' => ['collaborators' => [$user1]]],
            relationDefsSpec: [
                'collaborators' => [
                    'type' => RelationType::MANY_MANY,
                    'foreignEntityType' => 'User',
                    'fieldType' => FieldType::LINK_MULTIPLE,
                ],
            ],
            acl: $aclCase,
            relatedLog: $relatedCase,
        );

        $mergerCase->process(new Params('Case', 'case1'), ['case2'], (object) []);
        $this->assertSame(['case1:collaborators:u1'], $relatedCase);

        // 2. Account.portalUsers -> foreign User.accounts (entityAcl/User.json: links.accounts onlyAdmin,
        //    fields.accounts nonAdminReadOnly). Non-admin with Account merge & User edit MUST be blocked!
        $acc1 = $this->createEntity('Account', 'acc1');
        $acc2 = $this->createEntity('Account', 'acc2');
        $portalUser = $this->createEntity('User', 'pu1');
        $relatedAcc = [];
        $deletedAcc = [];

        $aclNonAdmin = $this->createMock(Acl::class);
        $aclNonAdmin->method('check')->willReturn(true);
        $aclNonAdmin->method('tryCheck')->willReturn(true);
        $aclNonAdmin->method('checkEntityRead')->willReturn(true);
        $aclNonAdmin->method('checkLink')->willReturnCallback(
            static fn (string $scope, string $link, string $action = Table::ACTION_READ): bool =>
                !($scope === 'User' && $link === 'accounts')
        );
        $aclNonAdmin->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, string $action = Table::ACTION_READ): bool =>
                !($scope === 'User' && $field === 'accounts' && $action === Table::ACTION_EDIT)
        );

        $mergerPortal = $this->createMergerContext(
            entityType: 'Account',
            entitiesByLookup: ['acc1' => $acc1, 'acc2' => $acc2],
            relationsByEntityId: ['acc2' => ['portalUsers' => [$portalUser]]],
            relationDefsSpec: [
                'portalUsers' => [
                    'type' => RelationType::MANY_MANY,
                    'foreignEntityType' => 'User',
                    'foreignRelationName' => 'accounts',
                    'foreignFieldType' => FieldType::LINK_MULTIPLE,
                ],
            ],
            acl: $aclNonAdmin,
            relatedLog: $relatedAcc,
            deletedLog: $deletedAcc,
        );

        $threwPortal = false;
        try {
            $mergerPortal->process(new Params('Account', 'acc1'), ['acc2'], (object) []);
        } catch (Forbidden) {
            $threwPortal = true;
        }

        $this->assertTrue($threwPortal, 'Account.portalUsers merge must enforce foreign User.accounts link/field ACL.');
        $this->assertSame([], $relatedAcc);
        $this->assertSame([], $deletedAcc);
    }

    public function testSkipsMultiSourceCrossLinksAndFailsClosedOnMissingLinkCheckerContext(): void
    {
        $c1 = $this->createEntity('Contact', 'c1');
        $c2 = $this->createEntity('Contact', 'c2');
        $c3 = $this->createEntity('Contact', 'c3');
        $c4 = $this->createEntity('Contact', 'c4');
        $relatedLog = [];

        $merger = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2, 'c3' => $c3, 'c4' => $c4],
            relationsByEntityId: [
                'c2' => ['peers' => [$c1, $c3, $c4]],
                'c3' => ['peers' => [$c2]],
            ],
            relationDefsSpec: [
                'peers' => ['type' => RelationType::MANY_MANY, 'foreignEntityType' => 'Contact'],
            ],
            relatedLog: $relatedLog,
        );

        $merger->process(new Params('Contact', 'c1'), ['c2', 'c3'], (object) []);

        // Self-link c1 AND in-batch cross-links c2<->c3 must all be skipped; only external c4 is related.
        $this->assertSame(['c1:peers:c4'], $relatedLog);

        // LinkChecker configured in metadata without InjectableFactory/User must fail closed with Forbidden.
        $relatedLc = [];
        $mergerLc = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2, 'c4' => $c4],
            relationsByEntityId: ['c2' => ['peers' => [$c4]]],
            relationDefsSpec: [
                'peers' => ['type' => RelationType::MANY_MANY, 'foreignEntityType' => 'Contact'],
            ],
            metadataMap: [
                'aclDefs.Contact.linkCheckerClassNameMap.peers' => 'Espo\\Classes\\Acl\\DummyLinkChecker',
            ],
            relatedLog: $relatedLc,
        );

        $threwLc = false;
        try {
            $mergerLc->process(new Params('Contact', 'c1'), ['c2'], (object) []);
        } catch (Forbidden) {
            $threwLc = true;
        }

        $this->assertTrue($threwLc, 'Configured linkChecker must fail closed if DI context is unavailable.');
        $this->assertSame([], $relatedLc);
    }

    public function testEmailAndPhoneAclFailClosedAndPreserveExplicitNewPrimary(): void
    {
        $c1 = $this->createEntity('Contact', 'c1');
        $c2 = $this->createEntity('Contact', 'c2');

        $emailTarget = $this->createMock(EmailAddress::class);
        $emailTarget->method('getAddress')->willReturn('target@example.com');
        $emailTarget->method('isOptedOut')->willReturn(false);
        $emailTarget->method('isInvalid')->willReturn(false);

        $emailDistinct = $this->createMock(EmailAddress::class);
        $emailDistinct->method('getAddress')->willReturn('source-only@example.com');
        $emailDistinct->method('isOptedOut')->willReturn(false);
        $emailDistinct->method('isInvalid')->willReturn(false);

        $phoneTarget = $this->createMock(PhoneNumber::class);
        $phoneTarget->method('getNumber')->willReturn('+15551110000');
        $phoneTarget->method('isOptedOut')->willReturn(false);
        $phoneTarget->method('isInvalid')->willReturn(false);
        $phoneTarget->method('getType')->willReturn('Mobile');

        $phoneDistinct = $this->createMock(PhoneNumber::class);
        $phoneDistinct->method('getNumber')->willReturn('+15552220000');
        $phoneDistinct->method('isOptedOut')->willReturn(false);
        $phoneDistinct->method('isInvalid')->willReturn(false);
        $phoneDistinct->method('getType')->willReturn('Office');

        // 1. Denied emailAddress EDIT with distinct source email -> Forbidden before any delete (no silent drop).
        $aclNoEmailEdit = $this->createMock(Acl::class);
        $aclNoEmailEdit->method('check')->willReturn(true);
        $aclNoEmailEdit->method('tryCheck')->willReturn(true);
        $aclNoEmailEdit->method('checkLink')->willReturn(true);
        $aclNoEmailEdit->method('checkEntityRead')->willReturn(true);
        $aclNoEmailEdit->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, string $action = Table::ACTION_READ): bool =>
                !($field === 'emailAddress' && $action === Table::ACTION_EDIT)
        );

        $deletedBlocked = [];
        $mergerBlocked = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2],
            relationsByEntityId: [
                'c1' => ['emailAddresses' => [$emailTarget]],
                'c2' => ['emailAddresses' => [$emailDistinct]],
            ],
            acl: $aclNoEmailEdit,
            hasEmailField: true,
            deletedLog: $deletedBlocked,
        );

        $threwEmailAcl = false;
        try {
            $mergerBlocked->process(new Params('Contact', 'c1'), ['c2'], (object) []);
        } catch (Forbidden) {
            $threwEmailAcl = true;
        }
        $this->assertTrue($threwEmailAcl, 'Merging distinct source email without emailAddress EDIT must throw Forbidden.');
        $this->assertSame([], $deletedBlocked);

        // 2. Denied emailAddress EDIT when source ONLY has email already on target -> allowed cleanly.
        $deletedSame = [];
        $mergerSame = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2],
            relationsByEntityId: [
                'c1' => ['emailAddresses' => [$emailTarget]],
                'c2' => ['emailAddresses' => [$emailTarget]],
            ],
            acl: $aclNoEmailEdit,
            hasEmailField: true,
            deletedLog: $deletedSame,
        );
        $mergerSame->process(new Params('Contact', 'c1'), ['c2'], (object) []);
        $this->assertSame(['c2'], $deletedSame);

        // 3. Explicit brand-new trimmed primary email & phone must be prepended as primary=true without losing merged ones.
        $updatedDataLog = [];
        $mergerNewPrimary = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2],
            relationsByEntityId: [
                'c1' => [
                    'emailAddresses' => [$emailTarget],
                    'phoneNumbers' => [$phoneTarget],
                ],
                'c2' => [
                    'emailAddresses' => [$emailDistinct],
                    'phoneNumbers' => [$phoneDistinct],
                ],
            ],
            hasEmailField: true,
            hasPhoneField: true,
            updatedDataLog: $updatedDataLog,
        );

        $mergerNewPrimary->process(
            new Params('Contact', 'c1'),
            ['c2'],
            (object) [
                'emailAddress' => '  brand-new@example.com  ',
                'phoneNumber' => '  +15559998888  ',
            ]
        );

        $this->assertCount(1, $updatedDataLog);
        $payload = $updatedDataLog[0];

        $this->assertCount(3, $payload->emailAddressData);
        $this->assertSame('brand-new@example.com', $payload->emailAddressData[0]->emailAddress);
        $this->assertTrue($payload->emailAddressData[0]->primary);
        $this->assertSame('target@example.com', $payload->emailAddressData[1]->emailAddress);
        $this->assertFalse($payload->emailAddressData[1]->primary);
        $this->assertSame('source-only@example.com', $payload->emailAddressData[2]->emailAddress);
        $this->assertFalse($payload->emailAddressData[2]->primary);

        $this->assertCount(3, $payload->phoneNumberData);
        $this->assertSame('+15559998888', $payload->phoneNumberData[0]->phoneNumber);
        $this->assertTrue($payload->phoneNumberData[0]->primary);
        $this->assertSame('+15551110000', $payload->phoneNumberData[1]->phoneNumber);
        $this->assertFalse($payload->phoneNumberData[1]->primary);
        $this->assertSame('+15552220000', $payload->phoneNumberData[2]->phoneNumber);
        $this->assertFalse($payload->phoneNumberData[2]->primary);
    }

    public function testEntityDefsOnlyReadOnlyForeignBelongsToAllowedWhileEntityAclAndRoleFieldTableBlock(): void
    {
        $acc1 = $this->createEntity('Account', 'acc1');
        $acc2 = $this->createEntity('Account', 'acc2');
        $meeting = $this->createEntity('Meeting', 'm1');

        // Simulates real GlobalRestriction where entityDefs.Meeting.fields.account.readOnly=true causes
        // acl->checkField('Meeting', 'account', ACTION_EDIT) to return false even for Admin.
        $aclDerivedReadOnly = $this->createMock(Acl::class);
        $aclDerivedReadOnly->method('check')->willReturn(true);
        $aclDerivedReadOnly->method('tryCheck')->willReturn(true);
        $aclDerivedReadOnly->method('checkLink')->willReturn(true);
        $aclDerivedReadOnly->method('checkEntityRead')->willReturn(true);
        $aclDerivedReadOnly->method('checkAdmin')->willReturn(false);
        $aclDerivedReadOnly->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, string $action = Table::ACTION_READ): bool =>
                !($scope === 'Meeting' && $field === 'account' && $action === Table::ACTION_EDIT)
        );
        $aclDerivedReadOnly->method('getMapData')->willReturn((object) ['fieldTable' => (object) []]);

        // 1. entityDefs-only readOnly (no entityAcl, no Role fieldTable denial) -> MUST succeed!
        $relatedAllowed = [];
        $mergerAllowed = $this->createMergerContext(
            entityType: 'Account',
            entitiesByLookup: ['acc1' => $acc1, 'acc2' => $acc2],
            relationsByEntityId: ['acc2' => ['meetingsPrimary' => [$meeting]]],
            relationDefsSpec: [
                'meetingsPrimary' => [
                    'type' => RelationType::HAS_MANY,
                    'foreignEntityType' => 'Meeting',
                    'foreignRelationName' => 'account',
                    'foreignFieldType' => FieldType::LINK,
                ],
            ],
            metadataMap: [
                'entityDefs.Meeting.fields.account.readOnly' => true,
            ],
            acl: $aclDerivedReadOnly,
            relatedLog: $relatedAllowed,
        );
        $mergerAllowed->process(new Params('Account', 'acc1'), ['acc2'], (object) []);
        $this->assertSame(['acc1:meetingsPrimary:m1'], $relatedAllowed);

        // 2. Same field with entityAcl.Meeting.fields.account.readOnly=true -> MUST throw Forbidden!
        $relatedAclBlocked = [];
        $mergerAclBlocked = $this->createMergerContext(
            entityType: 'Account',
            entitiesByLookup: ['acc1' => $acc1, 'acc2' => $acc2],
            relationsByEntityId: ['acc2' => ['meetingsPrimary' => [$meeting]]],
            relationDefsSpec: [
                'meetingsPrimary' => [
                    'type' => RelationType::HAS_MANY,
                    'foreignEntityType' => 'Meeting',
                    'foreignRelationName' => 'account',
                    'foreignFieldType' => FieldType::LINK,
                ],
            ],
            metadataMap: [
                'entityDefs.Meeting.fields.account.readOnly' => true,
                'entityAcl.Meeting.fields.account' => ['readOnly' => true],
            ],
            acl: $aclDerivedReadOnly,
            relatedLog: $relatedAclBlocked,
        );
        $threwEntityAcl = false;
        try {
            $mergerAclBlocked->process(new Params('Account', 'acc1'), ['acc2'], (object) []);
        } catch (Forbidden) {
            $threwEntityAcl = true;
        }
        $this->assertTrue($threwEntityAcl, 'entityAcl readOnly on foreign HAS_MANY field must still block.');
        $this->assertSame([], $relatedAclBlocked);

        // 3. Same field with Role fieldTable.Meeting.account.edit='no' -> MUST throw Forbidden!
        $aclRoleDenied = $this->createMock(Acl::class);
        $aclRoleDenied->method('check')->willReturn(true);
        $aclRoleDenied->method('tryCheck')->willReturn(true);
        $aclRoleDenied->method('checkLink')->willReturn(true);
        $aclRoleDenied->method('checkEntityRead')->willReturn(true);
        $aclRoleDenied->method('checkAdmin')->willReturn(false);
        $aclRoleDenied->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, string $action = Table::ACTION_READ): bool =>
                !($scope === 'Meeting' && $field === 'account' && $action === Table::ACTION_EDIT)
        );
        $aclRoleDenied->method('getMapData')->willReturn((object) [
            'fieldTable' => (object) [
                'Meeting' => (object) [
                    'account' => (object) ['read' => Table::LEVEL_YES, 'edit' => Table::LEVEL_NO],
                ],
            ],
        ]);

        $relatedRoleBlocked = [];
        $mergerRoleBlocked = $this->createMergerContext(
            entityType: 'Account',
            entitiesByLookup: ['acc1' => $acc1, 'acc2' => $acc2],
            relationsByEntityId: ['acc2' => ['meetingsPrimary' => [$meeting]]],
            relationDefsSpec: [
                'meetingsPrimary' => [
                    'type' => RelationType::HAS_MANY,
                    'foreignEntityType' => 'Meeting',
                    'foreignRelationName' => 'account',
                    'foreignFieldType' => FieldType::LINK,
                ],
            ],
            metadataMap: [
                'entityDefs.Meeting.fields.account.readOnly' => true,
            ],
            acl: $aclRoleDenied,
            relatedLog: $relatedRoleBlocked,
        );
        $threwRole = false;
        try {
            $mergerRoleBlocked->process(new Params('Account', 'acc1'), ['acc2'], (object) []);
        } catch (Forbidden) {
            $threwRole = true;
        }
        $this->assertTrue($threwRole, 'Role fieldTable edit=no on foreign derived field must block merge.');
        $this->assertSame([], $relatedRoleBlocked);
    }

    public function testMeetingUsersAssignmentCheckStagedCloneAndExistingEmailPhoneFlags(): void
    {
        // 1. Meeting.users merged attendee MUST trigger checkAssignment() before any relate/delete.
        $m1 = $this->createEntity('Meeting', 'm1', ['usersIds' => ['u-self']], [
            'usersIds' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
        ]);
        $m2 = $this->createEntity('Meeting', 'm2', ['usersIds' => ['u-forbidden']], [
            'usersIds' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
        ]);
        $uSelf = $this->createEntity('User', 'u-self');
        $uForbidden = $this->createEntity('User', 'u-forbidden');
        $relatedM = [];
        $deletedM = [];

        $mergerMeeting = $this->createMergerContext(
            entityType: 'Meeting',
            entitiesByLookup: ['m1' => $m1, 'm2' => $m2],
            relationsByEntityId: [
                'm1' => ['users' => [$uSelf]],
                'm2' => ['users' => [$uForbidden]],
            ],
            relationDefsSpec: [
                'users' => ['type' => RelationType::MANY_MANY, 'foreignEntityType' => 'User', 'fieldType' => FieldType::LINK_MULTIPLE],
            ],
            checkAssignmentCallback: static fn (Entity $e): bool => !in_array('u-forbidden', $e->get('usersIds') ?? [], true),
            relatedLog: $relatedM,
            deletedLog: $deletedM,
        );
        $threwUsers = false;
        try {
            $mergerMeeting->process(new Params('Meeting', 'm1'), ['m2'], (object) []);
        } catch (Forbidden) {
            $threwUsers = true;
        }
        $this->assertTrue($threwUsers, 'Meeting.users merge must enforce assignmentPermission via checkAssignment().');
        $this->assertSame([], $relatedM);
        $this->assertSame([], $deletedM);

        // 2. Reassigning assignedUserId in $data under edit=own/stream=own MUST check ACL on locked DB entity,
        //    and relate() must receive clean target entity without uncommitted $clonedData attributes.
        $c1 = $this->createEntity('Contact', 'c1', ['assignedUserId' => 'u-own', 'name' => 'Original'], [
            'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
        ]);
        $c2 = $this->createEntity('Contact', 'c2', ['assignedUserId' => 'u-own'], [
            'assignedUserId' => ['type' => AttributeType::FOREIGN_ID],
        ]);
        $acc = $this->createEntity('Account', 'acc1');
        $note = $this->createEntity(Note::ENTITY_TYPE, 'n1');
        $relateSnapshots = [];

        $aclOwnOnly = $this->createMock(Acl::class);
        $aclOwnOnly->method('check')->willReturn(true);
        $aclOwnOnly->method('checkLink')->willReturn(true);
        $aclOwnOnly->method('checkField')->willReturn(true);
        $aclOwnOnly->method('checkEntityRead')->willReturn(true);
        $aclOwnOnly->method('tryCheck')->willReturnCallback(
            static function (Entity|string $subj, ?string $action): bool {
                if ($subj instanceof Entity && $subj->getEntityType() === 'Contact') {
                    return $subj->get('assignedUserId') === 'u-own';
                }

                return true;
            }
        );

        $mergerReassign = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2],
            relationsByEntityId: ['c2' => ['accounts' => [$acc]]],
            notesBySourceId: ['c2' => [$note]],
            relationDefsSpec: [
                'accounts' => ['type' => RelationType::MANY_MANY, 'foreignEntityType' => 'Account', 'fieldType' => FieldType::LINK_MULTIPLE],
            ],
            acl: $aclOwnOnly,
            relateEntitySnapshots: $relateSnapshots,
        );

        $mergerReassign->process(
            new Params('Contact', 'c1'),
            ['c2'],
            (object) ['assignedUserId' => 'u-other', 'name' => 'UpdatedName']
        );

        $this->assertCount(1, $relateSnapshots);
        $this->assertSame('u-own', $relateSnapshots[0]->get('assignedUserId'));
        $this->assertSame('Original', $relateSnapshots[0]->get('name'));

        // 3. Explicit brand-new primary email/phone already existing in DB must preserve optOut/invalid/type flags.
        $existingTargetEmail = $this->createMock(EmailAddress::class);
        $existingTargetEmail->method('getAddress')->willReturn('old@example.com');
        $existingTargetEmail->method('isOptedOut')->willReturn(false);
        $existingTargetEmail->method('isInvalid')->willReturn(false);

        $existingSharedEmail = $this->createMock(EmailAddress::class);
        $existingSharedEmail->method('getAddress')->willReturn('shared-flagged@example.com');
        $existingSharedEmail->method('isOptedOut')->willReturn(true);
        $existingSharedEmail->method('isInvalid')->willReturn(true);

        $existingTargetPhone = $this->createMock(PhoneNumber::class);
        $existingTargetPhone->method('getNumber')->willReturn('+15550001000');
        $existingTargetPhone->method('isOptedOut')->willReturn(false);
        $existingTargetPhone->method('isInvalid')->willReturn(false);
        $existingTargetPhone->method('getType')->willReturn('Mobile');

        $existingSharedPhone = $this->createMock(PhoneNumber::class);
        $existingSharedPhone->method('getNumber')->willReturn('+15559990000');
        $existingSharedPhone->method('isOptedOut')->willReturn(true);
        $existingSharedPhone->method('isInvalid')->willReturn(true);
        $existingSharedPhone->method('getType')->willReturn('Office');

        $updatedLog = [];
        $mergerFlags = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $c1, 'c2' => $c2],
            relationsByEntityId: [
                'c1' => [
                    'emailAddresses' => [$existingTargetEmail],
                    'phoneNumbers' => [$existingTargetPhone],
                ],
            ],
            hasEmailField: true,
            hasPhoneField: true,
            updatedDataLog: $updatedLog,
            existingEmailsByLower: ['shared-flagged@example.com' => $existingSharedEmail],
            existingPhonesByNumber: ['+15559990000' => $existingSharedPhone],
        );

        $mergerFlags->process(
            new Params('Contact', 'c1'),
            ['c2'],
            (object) [
                'emailAddress' => 'shared-flagged@example.com',
                'phoneNumber' => '+15559990000',
            ]
        );

        $this->assertCount(1, $updatedLog);
        $this->assertTrue($updatedLog[0]->emailAddressData[0]->optOut);
        $this->assertTrue($updatedLog[0]->emailAddressData[0]->invalid);
        $this->assertTrue($updatedLog[0]->phoneNumberData[0]->optOut);
        $this->assertTrue($updatedLog[0]->phoneNumberData[0]->invalid);
        $this->assertSame('Office', $updatedLog[0]->phoneNumberData[0]->type);
    }

    public function testR24BlocksNonDerivedReadOnlyForeignFieldsAllowsSharedReadOnlyManyManyAndScopesNoteUpdate(): void
    {
        $acc1 = $this->createEntity('Account', 'acc1');
        $acc2 = $this->createEntity('Account', 'acc2');
        $opp = $this->createEntity('Opportunity', 'opp1');
        $err = $this->createEntity('ImportError', 'err1');
        $imp1 = $this->createEntity('Import', 'imp1');
        $imp2 = $this->createEntity('Import', 'imp2');

        // 1. Admin-configured entityDefs.Opportunity.fields.account.readOnly=true (non-derived!) MUST throw Forbidden.
        $aclRoOpp = $this->createMock(Acl::class);
        $aclRoOpp->method('check')->willReturn(true);
        $aclRoOpp->method('tryCheck')->willReturn(true);
        $aclRoOpp->method('checkLink')->willReturn(true);
        $aclRoOpp->method('checkEntityRead')->willReturn(true);
        $aclRoOpp->method('checkAdmin')->willReturn(true);
        $aclRoOpp->method('checkField')->willReturnCallback(
            static fn (string $s, string $f, string $a = Table::ACTION_READ): bool =>
                !($s === 'Opportunity' && $f === 'account' && $a === Table::ACTION_EDIT)
        );
        $aclRoOpp->method('getMapData')->willReturn((object) ['fieldTable' => (object) []]);

        $relatedOpp = [];
        $mergerRoOpp = $this->createMergerContext(
            entityType: 'Account',
            entitiesByLookup: ['acc1' => $acc1, 'acc2' => $acc2],
            relationsByEntityId: ['acc2' => ['opportunities' => [$opp]]],
            relationDefsSpec: [
                'opportunities' => [
                    'type' => RelationType::HAS_MANY,
                    'foreignEntityType' => 'Opportunity',
                    'foreignRelationName' => 'account',
                    'foreignFieldType' => FieldType::LINK,
                ],
            ],
            metadataMap: [
                'entityDefs.Opportunity.fields.account.readOnly' => true,
            ],
            acl: $aclRoOpp,
            relatedLog: $relatedOpp,
        );
        $threwRoOpp = false;
        try {
            $mergerRoOpp->process(new Params('Account', 'acc1'), ['acc2'], (object) []);
        } catch (Forbidden) {
            $threwRoOpp = true;
        }
        $this->assertTrue($threwRoOpp, 'Non-derived entityDefs.Opportunity.fields.account.readOnly must be blocked.');
        $this->assertSame([], $relatedOpp);

        // 2. Read-only HAS_MANY link (Import.errors, NOT HAS_CHILDREN parent mirror) MUST throw Forbidden.
        $aclRoImportLink = $this->createMock(Acl::class);
        $aclRoImportLink->method('check')->willReturn(true);
        $aclRoImportLink->method('tryCheck')->willReturn(true);
        $aclRoImportLink->method('checkField')->willReturn(true);
        $aclRoImportLink->method('checkEntityRead')->willReturn(true);
        $aclRoImportLink->method('checkLink')->willReturnCallback(
            static fn (string $s, string $l, string $a = Table::ACTION_READ): bool =>
                !($s === 'Import' && $l === 'errors' && $a === Table::ACTION_EDIT)
        );

        $relatedImp = [];
        $mergerImp = $this->createMergerContext(
            entityType: 'Import',
            entitiesByLookup: ['imp1' => $imp1, 'imp2' => $imp2],
            relationsByEntityId: ['imp2' => ['errors' => [$err]]],
            relationDefsSpec: [
                'errors' => [
                    'type' => RelationType::HAS_MANY,
                    'foreignEntityType' => 'ImportError',
                    'foreignRelationName' => 'import',
                ],
            ],
            acl: $aclRoImportLink,
            relatedLog: $relatedImp,
        );
        $threwRoImport = false;
        try {
            $mergerImp->process(new Params('Import', 'imp1'), ['imp2'], (object) []);
        } catch (Forbidden) {
            $threwRoImport = true;
        }
        $this->assertTrue($threwRoImport, 'Non-parent-mirror readOnly HAS_MANY link (Import.errors) must be blocked.');
        $this->assertSame([], $relatedImp);

        // 3. Shared MANY_MANY team when Account.teams edit=no MUST succeed (0 net-new rows), while a distinct team throws Forbidden.
        $teamShared = $this->createEntity('Team', 't-shared');
        $teamDistinct = $this->createEntity('Team', 't-distinct');
        $aclTeamsRo = $this->createMock(Acl::class);
        $aclTeamsRo->method('check')->willReturn(true);
        $aclTeamsRo->method('tryCheck')->willReturn(true);
        $aclTeamsRo->method('checkLink')->willReturn(true);
        $aclTeamsRo->method('checkEntityRead')->willReturn(true);
        $aclTeamsRo->method('checkField')->willReturnCallback(
            static fn (string $s, string $f, string $a = Table::ACTION_READ): bool =>
                !($s === 'Account' && $f === 'teams' && $a === Table::ACTION_EDIT)
        );

        $deletedShared = [];
        $relatedShared = [];
        $mergerSharedTeam = $this->createMergerContext(
            entityType: 'Account',
            entitiesByLookup: ['acc1' => $acc1, 'acc2' => $acc2],
            relationsByEntityId: ['acc2' => ['teams' => [$teamShared]]],
            alreadyRelatedIds: ['acc1' => ['teams' => ['t-shared']]],
            relationDefsSpec: [
                'teams' => ['type' => RelationType::MANY_MANY, 'foreignEntityType' => 'Team', 'fieldType' => FieldType::LINK_MULTIPLE],
            ],
            acl: $aclTeamsRo,
            relatedLog: $relatedShared,
            deletedLog: $deletedShared,
        );
        $mergerSharedTeam->process(new Params('Account', 'acc1'), ['acc2'], (object) []);
        $this->assertSame([], $relatedShared);
        $this->assertSame(['acc2'], $deletedShared);

        $deletedDistinct = [];
        $mergerDistinctTeam = $this->createMergerContext(
            entityType: 'Account',
            entitiesByLookup: ['acc1' => $acc1, 'acc2' => $acc2],
            relationsByEntityId: ['acc2' => ['teams' => [$teamShared, $teamDistinct]]],
            alreadyRelatedIds: ['acc1' => ['teams' => ['t-shared']]],
            relationDefsSpec: [
                'teams' => ['type' => RelationType::MANY_MANY, 'foreignEntityType' => 'Team', 'fieldType' => FieldType::LINK_MULTIPLE],
            ],
            acl: $aclTeamsRo,
            deletedLog: $deletedDistinct,
        );
        $threwDistinctTeam = false;
        try {
            $mergerDistinctTeam->process(new Params('Account', 'acc1'), ['acc2'], (object) []);
        } catch (Forbidden) {
            $threwDistinctTeam = true;
        }
        $this->assertTrue($threwDistinctTeam, 'Distinct MANY_MANY team with read-only teams field must still throw Forbidden.');
        $this->assertSame([], $deletedDistinct);

        // 4. updateNotes() must scope UPDATE note WHERE clause to locked sourceIdList and parentType.
        $note = $this->createEntity(Note::ENTITY_TYPE, 'n-scoped');
        $queries = [];
        $mergerNotes = $this->createMergerContext(
            entityType: 'Account',
            entitiesByLookup: ['acc1' => $acc1, 'acc2' => $acc2],
            notesBySourceId: ['acc2' => [$note]],
            executedQueries: $queries,
        );
        $mergerNotes->process(new Params('Account', 'acc1'), ['acc2'], (object) []);
        $this->assertCount(1, $queries);
        $where = $queries[0]->getRaw()['whereClause'] ?? [];
        $this->assertSame(['acc2'], $where['parentId'] ?? null);
        $this->assertSame('Account', $where['parentType'] ?? null);
    }

    public function testR26MergerPreservesLinkMultipleIdsCallerEmailPhoneDataLocksHasManyAndClosesReadOracle(): void
    {
        $acc1 = $this->createEntity('Account', 'acc1');
        $acc2 = $this->createEntity('Account', 'acc2');
        $teamA = $this->createEntity('Team', 'team-a');
        $teamB = $this->createEntity('Team', 'team-b');
        $ct1 = $this->createEntity('Contact', 'ct-1', ['accountRole' => 'Primary'], ['accountRole' => ['type' => Entity::VARCHAR]]);
        $ct2 = $this->createEntity('Contact', 'ct-2', ['accountRole' => 'Billing'], ['accountRole' => ['type' => Entity::VARCHAR]]);

        // 1. Audit #1: When $data carries linkMultiple *Ids (e.g. teamsIds=['team-a'], contactsIds=['ct-1']),
        //    Merger must union merged source IDs (and missing *Columns) into $clonedData before Service::update()
        //    so Service::update() does NOT silently unrelate source's merged links after source is deleted.
        $updatedDataLog = [];
        $mergerUnion = $this->createMergerContext(
            entityType: 'Account',
            entitiesByLookup: ['acc1' => $acc1, 'acc2' => $acc2],
            relationsByEntityId: [
                'acc1' => ['teams' => [$teamA], 'contacts' => [$ct1]],
                'acc2' => ['teams' => [$teamB], 'contacts' => [$ct2]],
            ],
            alreadyRelatedIds: [
                'acc1' => ['teams' => ['team-a'], 'contacts' => ['ct-1']],
            ],
            relationDefsSpec: [
                'teams' => [
                    'type' => RelationType::MANY_MANY,
                    'foreignEntityType' => 'Team',
                    'fieldType' => FieldType::LINK_MULTIPLE,
                ],
                'contacts' => [
                    'type' => RelationType::MANY_MANY,
                    'foreignEntityType' => 'Contact',
                    'foreignRelationName' => 'accounts',
                    'foreignColumnAttributeMap' => ['role' => 'accountRole'],
                    'fieldType' => FieldType::LINK_MULTIPLE,
                ],
            ],
            metadataMap: [
                'entityDefs.Account.fields.contacts.columns' => ['role' => 'accountRole'],
            ],
            updatedDataLog: $updatedDataLog,
        );

        $inputData = (object) [
            'teamsIds' => ['team-a'],
            'contactsIds' => ['ct-1'],
            'contactsColumns' => (object) [
                'ct-1' => (object) ['role' => 'CallerPrimary'],
            ],
        ];
        $mergerUnion->process(new Params('Account', 'acc1'), ['acc2'], $inputData);

        $this->assertCount(1, $updatedDataLog);
        $this->assertSame(
            ['team-a', 'team-b'],
            $updatedDataLog[0]->teamsIds ?? null,
            'Audit #1: Merger must union source teamsIds into cloned update payload so Service::update() does not unrelate them.'
        );
        $this->assertSame(
            ['ct-1', 'ct-2'],
            $updatedDataLog[0]->contactsIds ?? null,
            'Audit #1: Merger must union source contactsIds into cloned update payload.'
        );
        $this->assertSame('CallerPrimary', $updatedDataLog[0]->contactsColumns->{'ct-1'}->role ?? null);
        $this->assertSame('Billing', $updatedDataLog[0]->contactsColumns->{'ct-2'}->role ?? null);

        // 2. Audit #6: Caller-supplied emailAddressData and phoneNumberData must be preserved (flags + new entries)
        //    while still merging distinct target/source addresses and numbers as primary=false.
        $emailTarget = $this->createMock(EmailAddress::class);
        $emailTarget->method('getAddress')->willReturn('target@example.com');
        $emailTarget->method('isOptedOut')->willReturn(false);
        $emailTarget->method('isInvalid')->willReturn(false);

        $emailSource = $this->createMock(EmailAddress::class);
        $emailSource->method('getAddress')->willReturn('source@example.com');
        $emailSource->method('isOptedOut')->willReturn(false);
        $emailSource->method('isInvalid')->willReturn(false);

        $phoneTarget = $this->createMock(PhoneNumber::class);
        $phoneTarget->method('getNumber')->willReturn('+15551110000');
        $phoneTarget->method('isOptedOut')->willReturn(false);
        $phoneTarget->method('isInvalid')->willReturn(false);
        $phoneTarget->method('getType')->willReturn('Mobile');

        $phoneSource = $this->createMock(PhoneNumber::class);
        $phoneSource->method('getNumber')->willReturn('+15552220000');
        $phoneSource->method('isOptedOut')->willReturn(false);
        $phoneSource->method('isInvalid')->willReturn(false);
        $phoneSource->method('getType')->willReturn('Office');

        $updatedContactLog = [];
        $mergerContact = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $this->createEntity('Contact', 'c1'), 'c2' => $this->createEntity('Contact', 'c2')],
            relationsByEntityId: [
                'c1' => ['emailAddresses' => [$emailTarget], 'phoneNumbers' => [$phoneTarget]],
                'c2' => ['emailAddresses' => [$emailSource], 'phoneNumbers' => [$phoneSource]],
            ],
            hasEmailField: true,
            hasPhoneField: true,
            updatedDataLog: $updatedContactLog,
        );

        $mergerContact->process(
            new Params('Contact', 'c1'),
            ['c2'],
            (object) [
                'emailAddressData' => [
                    (object) ['emailAddress' => 'target@example.com', 'primary' => true, 'optOut' => true, 'invalid' => false],
                    (object) ['emailAddress' => 'caller-new@example.com', 'primary' => false, 'optOut' => false, 'invalid' => true],
                ],
                'phoneNumberData' => [
                    (object) ['phoneNumber' => '+15551110000', 'primary' => true, 'optOut' => true, 'invalid' => false, 'type' => 'Home'],
                    (object) ['phoneNumber' => '+15557770000', 'primary' => false, 'optOut' => false, 'invalid' => false, 'type' => 'Fax'],
                ],
            ]
        );

        $emailsOut = $updatedContactLog[0]->emailAddressData ?? [];
        $this->assertCount(3, $emailsOut, 'Audit #6: Must preserve caller emailAddressData entries and append source email.');
        $this->assertSame('target@example.com', $emailsOut[0]->emailAddress);
        $this->assertTrue($emailsOut[0]->optOut, 'Caller optOut=true on target email must be preserved.');
        $this->assertSame('caller-new@example.com', $emailsOut[1]->emailAddress);
        $this->assertTrue($emailsOut[1]->invalid);
        $this->assertSame('source@example.com', $emailsOut[2]->emailAddress);
        $this->assertFalse($emailsOut[2]->primary);

        $phonesOut = $updatedContactLog[0]->phoneNumberData ?? [];
        $this->assertCount(3, $phonesOut, 'Audit #6: Must preserve caller phoneNumberData entries and append source phone.');
        $this->assertSame('+15551110000', $phonesOut[0]->phoneNumber);
        $this->assertTrue($phonesOut[0]->optOut);
        $this->assertSame('Home', $phonesOut[0]->type);
        $this->assertSame('+15557770000', $phonesOut[1]->phoneNumber);
        $this->assertSame('+15552220000', $phonesOut[2]->phoneNumber);
        $this->assertFalse($phonesOut[2]->primary);

        // 3. Round-27 B6: Denied emailAddress READ (even when target and source have IDENTICAL email) must fail closed
        //    unconditionally so Merge cannot be used as a hidden-field equality/existence oracle.
        $aclNoEmailRead = $this->createMock(Acl::class);
        $aclNoEmailRead->method('check')->willReturn(true);
        $aclNoEmailRead->method('tryCheck')->willReturn(true);
        $aclNoEmailRead->method('checkLink')->willReturn(true);
        $aclNoEmailRead->method('checkEntityRead')->willReturn(true);
        $aclNoEmailRead->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, string $action = Table::ACTION_READ): bool =>
                $field !== 'emailAddress'
        );

        $deletedOracle = [];
        $mergerOracle = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['c1' => $this->createEntity('Contact', 'c1'), 'c2' => $this->createEntity('Contact', 'c2')],
            relationsByEntityId: [
                'c1' => ['emailAddresses' => [$emailTarget]],
                'c2' => ['emailAddresses' => [$emailTarget]],
            ],
            acl: $aclNoEmailRead,
            hasEmailField: true,
            deletedLog: $deletedOracle,
        );

        $threwReadOracle = false;
        try {
            $mergerOracle->process(new Params('Contact', 'c1'), ['c2'], (object) []);
        } catch (Forbidden) {
            $threwReadOracle = true;
        }
        $this->assertTrue($threwReadOracle, 'Round-27 B6: Denied emailAddress READ must fail closed unconditionally (no equality oracle).');
        $this->assertSame([], $deletedOracle);

        // 4. Round-27 B5: HAS_MANY (foreign-derived key without explicit foreignKey + conditions) and HAS_CHILDREN
        //    (default parentId/parentType and custom foreignKey/foreignType + conditions) must query foreign RDBRepository
        //    with chained where($where)->where($conditions)->order('id')->forUpdate()->find().
        $foreignLockLog = [];
        $opp1 = $this->createEntity('Opportunity', 'opp-1');
        $meet1 = $this->createEntity('Meeting', 'meet-1');
        $task1 = $this->createEntity('Task', 'task-1');

        $makeForeignRepo = function (string $fType, array $items) use (&$foreignLockLog): RDBRepository {
            $repo = $this->createMock(RDBRepository::class);
            $repo->method('where')->willReturnCallback(
                function (array $firstWhere) use ($fType, $items, &$foreignLockLog): RDBSelectBuilder {
                    $wheres = [$firstWhere];
                    $orderCol = null;
                    $isForUpdate = false;

                    $sb = $this->createMock(RDBSelectBuilder::class);
                    $sb->method('select')->willReturn($sb);
                    $sb->method('where')->willReturnCallback(
                        static function (array $extraWhere) use ($sb, &$wheres): RDBSelectBuilder {
                            $wheres[] = $extraWhere;

                            return $sb;
                        }
                    );
                    $sb->method('order')->willReturnCallback(
                        static function (string $col) use ($sb, &$orderCol): RDBSelectBuilder {
                            $orderCol = $col;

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
                        static function () use ($fType, $items, &$wheres, &$orderCol, &$isForUpdate, &$foreignLockLog): EntityCollection {
                            if ($isForUpdate) {
                                $foreignLockLog[$fType] = [
                                    'wheres' => $wheres,
                                    'order' => $orderCol,
                                    'forUpdate' => $isForUpdate,
                                ];
                            }

                            return new EntityCollection($items, $fType);
                        }
                    );

                    return $sb;
                }
            );

            return $repo;
        };

        $relatedLockedLog = [];
        $mergerHasManyLock = $this->createMergerContext(
            entityType: 'Account',
            entitiesByLookup: ['acc1' => $acc1, 'acc2' => $acc2],
            relationDefsSpec: [
                'opportunities' => [
                    'type' => RelationType::HAS_MANY,
                    'foreignEntityType' => 'Opportunity',
                    'foreignRelationName' => 'account',
                    // No explicit foreignKey -> must derive 'accountId' per Helper::getRelationKeys().
                    'params' => ['conditions' => ['accountId!=' => 'blocked', 'stage!=' => 'Closed']],
                ],
                'meetings' => [
                    'type' => RelationType::HAS_CHILDREN,
                    'foreignEntityType' => 'Meeting',
                    // No explicit foreignRelationName / foreignKey / foreignType -> defaults to parentId / parentType.
                    'params' => ['conditions' => ['status!=' => 'Held']],
                ],
                'customTasks' => [
                    'type' => RelationType::HAS_CHILDREN,
                    'foreignEntityType' => 'Task',
                    'foreignKey' => 'ownerId',
                    'params' => ['foreignType' => 'ownerType', 'conditions' => ['priority' => 'High']],
                ],
            ],
            relatedLog: $relatedLockedLog,
            foreignRdbRepos: [
                'Opportunity' => $makeForeignRepo('Opportunity', [$opp1]),
                'Meeting' => $makeForeignRepo('Meeting', [$meet1]),
                'Task' => $makeForeignRepo('Task', [$task1]),
            ],
        );

        $mergerHasManyLock->process(new Params('Account', 'acc1'), ['acc2'], (object) []);

        $this->assertArrayHasKey('Opportunity', $foreignLockLog);
        $this->assertTrue($foreignLockLog['Opportunity']['forUpdate']);
        $this->assertSame('id', $foreignLockLog['Opportunity']['order']);
        $this->assertSame(
            [['accountId' => 'acc2'], ['accountId!=' => 'blocked', 'stage!=' => 'Closed']],
            $foreignLockLog['Opportunity']['wheres'],
            'HAS_MANY must derive foreignKey=accountId and chain relation conditions without overwriting colliding keys.'
        );

        $this->assertArrayHasKey('Meeting', $foreignLockLog);
        $this->assertTrue($foreignLockLog['Meeting']['forUpdate']);
        $this->assertSame('id', $foreignLockLog['Meeting']['order']);
        $this->assertSame(
            [['parentId' => 'acc2', 'parentType' => 'Account'], ['status!=' => 'Held']],
            $foreignLockLog['Meeting']['wheres'],
            'HAS_CHILDREN without foreignRelationName must default to parentId/parentType and lock FOR UPDATE.'
        );

        $this->assertArrayHasKey('Task', $foreignLockLog);
        $this->assertTrue($foreignLockLog['Task']['forUpdate']);
        $this->assertSame(
            [['ownerId' => 'acc2', 'ownerType' => 'Account'], ['priority' => 'High']],
            $foreignLockLog['Task']['wheres'],
            'HAS_CHILDREN with custom foreignKey/foreignType must query those exact columns under FOR UPDATE.'
        );
    }

    public function testPreservesSharedLinkMultipleDeepClonesColumnsKeepsScalarPrimaryOnEmptyDataAndBatchLocksForeignTables(): void
    {
        // 1. Round-29 MEDIUM-2: Shared MANY_MANY linkMultiple (c2 already linked to BOTH acc1 and acc2) must NOT be
        //    silently dropped when caller passes contactsIds: ['c1'], must NOT call relate() again for c2, and
        //    must NOT mutate caller's $data->contactsColumns stdClass in place.
        $acc1 = $this->createEntity('Account', 'acc1');
        $acc2 = $this->createEntity('Account', 'acc2');
        $c2Shared = $this->createEntity('Contact', 'c2', ['contactRole' => 'Shared'], ['contactRole' => ['type' => AttributeType::VARCHAR]]);
        $c3New = $this->createEntity('Contact', 'c3', ['contactRole' => 'CEO'], ['contactRole' => ['type' => AttributeType::VARCHAR]]);
        $relatedLog = [];
        $updatedDataLog = [];

        $mergerShared = $this->createMergerContext(
            entityType: 'Account',
            entitiesByLookup: ['acc1' => $acc1, 'acc2' => $acc2],
            relationsByEntityId: [
                'acc1' => ['contacts' => [$c2Shared]],
                'acc2' => ['contacts' => [$c2Shared, $c3New]],
            ],
            alreadyRelatedIds: [
                'acc1' => ['contacts' => ['c2']],
            ],
            relationDefsSpec: [
                'contacts' => [
                    'type' => RelationType::MANY_MANY,
                    'foreignEntityType' => 'Contact',
                    'foreignRelationName' => 'accounts',
                    'foreignColumnAttributeMap' => ['role' => 'contactRole'],
                    'fieldType' => FieldType::LINK_MULTIPLE,
                ],
            ],
            metadataMap: [
                'entityDefs.Account.fields.contacts.columns' => ['role' => 'contactRole'],
            ],
            relatedLog: $relatedLog,
            updatedDataLog: $updatedDataLog,
        );

        $callerColumns = (object) ['c1' => (object) ['role' => 'Owner']];
        $callerPayload = (object) [
            'contactsIds' => ['c1'],
            'contactsColumns' => $callerColumns,
        ];

        $mergerShared->process(new Params('Account', 'acc1'), ['acc2'], $callerPayload);

        $this->assertSame(['acc1:contacts:c3'], $relatedLog, 'Shared c2 must NOT be re-related; only c3 is related.');
        $this->assertCount(1, $updatedDataLog);
        $this->assertSame(
            ['c1', 'c3', 'c2'],
            $updatedDataLog[0]->contactsIds ?? [],
            'Round-29 MEDIUM-2: Shared c2 must be preserved in contactsIds so Service::update() does not silently unlink it.'
        );
        $this->assertSame('CEO', $updatedDataLog[0]->contactsColumns->c3->role ?? null);
        $this->assertFalse(
            property_exists($callerColumns, 'c3'),
            'Round-29 MEDIUM-2: Merger must deep-clone contactsColumns and NEVER mutate caller $data in place.'
        );

        // 2. Round-29 MEDIUM-3 & QA 03:27 M3a: Target & source have NO emails/phones, caller supplies scalar primary
        //    plus empty/blank *Data array -> must NOT early-return and drop scalar primary.
        $contactEmpty1 = $this->createEntity('Contact', 'ce1');
        $contactEmpty2 = $this->createEntity('Contact', 'ce2');
        $updatedEmptyLog = [];

        $mergerEmpty = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['ce1' => $contactEmpty1, 'ce2' => $contactEmpty2],
            relationsByEntityId: [
                'ce1' => ['emailAddresses' => [], 'phoneNumbers' => []],
                'ce2' => ['emailAddresses' => [], 'phoneNumbers' => []],
            ],
            hasEmailField: true,
            hasPhoneField: true,
            updatedDataLog: $updatedEmptyLog,
        );

        $mergerEmpty->process(new Params('Contact', 'ce1'), ['ce2'], (object) [
            'emailAddress' => 'new@example.com',
            'emailAddressData' => [],
            'phoneNumber' => '+15559990000',
            'phoneNumberData' => [(object) ['phoneNumber' => '   ']],
        ]);

        $this->assertCount(1, $updatedEmptyLog);
        $this->assertCount(
            1,
            $updatedEmptyLog[0]->emailAddressData ?? [],
            'Round-29 MEDIUM-3: Scalar emailAddress must NOT be silently dropped when caller passes empty emailAddressData: [].'
        );
        $this->assertSame('new@example.com', $updatedEmptyLog[0]->emailAddressData[0]->emailAddress ?? null);
        $this->assertTrue($updatedEmptyLog[0]->emailAddressData[0]->primary ?? false);

        $this->assertCount(
            1,
            $updatedEmptyLog[0]->phoneNumberData ?? [],
            'Round-29 MEDIUM-3: Scalar phoneNumber must NOT be silently dropped when caller passes blank phoneNumberData.'
        );
        $this->assertSame('+15559990000', $updatedEmptyLog[0]->phoneNumberData[0]->phoneNumber ?? null);
        $this->assertTrue($updatedEmptyLog[0]->phoneNumberData[0]->primary ?? false);

        // 3. QA 03:27 M3b: Caller passes null/empty scalar emailAddress/phoneNumber while target has primary ->
        //    must sync scalar fields back to primary so afterSave audit does not log bogus change to null.
        $emailExisting = $this->createMock(EmailAddress::class);
        $emailExisting->method('getAddress')->willReturn('target@example.com');
        $emailExisting->method('isOptedOut')->willReturn(false);
        $emailExisting->method('isInvalid')->willReturn(false);

        $phoneExisting = $this->createMock(PhoneNumber::class);
        $phoneExisting->method('getNumber')->willReturn('+15551110000');
        $phoneExisting->method('isOptedOut')->willReturn(false);
        $phoneExisting->method('isInvalid')->willReturn(false);
        $phoneExisting->method('getType')->willReturn('Mobile');

        $updatedSyncLog = [];
        $mergerSync = $this->createMergerContext(
            entityType: 'Contact',
            entitiesByLookup: ['cs1' => $this->createEntity('Contact', 'cs1'), 'cs2' => $this->createEntity('Contact', 'cs2')],
            relationsByEntityId: [
                'cs1' => ['emailAddresses' => [$emailExisting], 'phoneNumbers' => [$phoneExisting]],
                'cs2' => ['emailAddresses' => [], 'phoneNumbers' => []],
            ],
            hasEmailField: true,
            hasPhoneField: true,
            updatedDataLog: $updatedSyncLog,
        );

        $mergerSync->process(new Params('Contact', 'cs1'), ['cs2'], (object) [
            'emailAddress' => null,
            'phoneNumber' => '',
        ]);

        $this->assertCount(1, $updatedSyncLog);
        $this->assertSame('target@example.com', $updatedSyncLog[0]->emailAddress ?? null, 'QA 03:27 M3b: Null scalar emailAddress must be synced to merged primary.');
        $this->assertSame('+15551110000', $updatedSyncLog[0]->phoneNumber ?? null, 'QA 03:27 M3b: Empty scalar phoneNumber must be synced to merged primary.');

        // 4. Round-29 MEDIUM-5 + QA 03:27 M1/M2: Multi-source & multi-link targeting the same foreign table (Meeting)
        //    plus another foreign table (Opportunity) must acquire ONE select(['id']) ORDER BY id FOR UPDATE lock
        //    per foreign table in alphabetical table order BEFORE fetching full entities (zero foreign LEFT JOIN lock amplification).
        $accT = $this->createEntity('Account', 'acc1');
        $accS2 = $this->createEntity('Account', 'acc2');
        $accS3 = $this->createEntity('Account', 'acc3');
        $m1 = $this->createEntity('Meeting', 'm-1');
        $m2 = $this->createEntity('Meeting', 'm-2');
        $o1 = $this->createEntity('Opportunity', 'o-1');

        $lockOps = [];
        $makeBatchRepo = function (string $fType, array $items) use (&$lockOps): RDBRepository {
            $repo = $this->createMock(RDBRepository::class);
            $makeSb = function (array $initialWheres = [], ?array $initialSelect = null) use ($fType, $items, &$lockOps): RDBSelectBuilder {
                $wheres = $initialWheres;
                $selectCols = $initialSelect;
                $orderCol = null;
                $isForUpdate = false;

                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('where')->willReturnCallback(
                    static function (array $w) use ($sb, &$wheres): RDBSelectBuilder {
                        $wheres[] = $w;

                        return $sb;
                    }
                );
                $sb->method('select')->willReturnCallback(
                    static function (array|string $cols) use ($sb, &$selectCols): RDBSelectBuilder {
                        $selectCols = is_array($cols) ? $cols : [$cols];

                        return $sb;
                    }
                );
                $sb->method('order')->willReturnCallback(
                    static function (string $col) use ($sb, &$orderCol): RDBSelectBuilder {
                        $orderCol = $col;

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
                    static function () use ($fType, $items, &$wheres, &$selectCols, &$orderCol, &$isForUpdate, &$lockOps): EntityCollection {
                        if ($isForUpdate) {
                            $lockOps[] = [
                                'entity' => $fType,
                                'select' => $selectCols,
                                'wheres' => $wheres,
                                'order' => $orderCol,
                            ];
                        }

                        return new EntityCollection($items, $fType);
                    }
                );

                return $sb;
            };

            $repo->method('where')->willReturnCallback(
                static fn (array $w): RDBSelectBuilder => $makeSb([$w], null)
            );
            $repo->method('select')->willReturnCallback(
                static fn (array|string $cols): RDBSelectBuilder => $makeSb([], is_array($cols) ? $cols : [$cols])
            );

            return $repo;
        };

        $batchRelatedLog = [];
        $mergerBatch = $this->createMergerContext(
            entityType: 'Account',
            entitiesByLookup: ['acc1' => $accT, 'acc2' => $accS2, 'acc3' => $accS3],
            relationDefsSpec: [
                'opportunities' => [
                    'type' => RelationType::HAS_MANY,
                    'foreignEntityType' => 'Opportunity',
                    'foreignRelationName' => 'account',
                ],
                'meetings' => [
                    'type' => RelationType::HAS_MANY,
                    'foreignEntityType' => 'Meeting',
                    'foreignRelationName' => 'account',
                ],
                'meetingsParent' => [
                    'type' => RelationType::HAS_CHILDREN,
                    'foreignEntityType' => 'Meeting',
                ],
            ],
            relatedLog: $batchRelatedLog,
            foreignRdbRepos: [
                'Opportunity' => $makeBatchRepo('Opportunity', [$o1]),
                'Meeting' => $makeBatchRepo('Meeting', [$m1, $m2]),
            ],
        );

        $mergerBatch->process(new Params('Account', 'acc1'), ['acc3', 'acc2'], (object) []);

        $batchPreLocks = array_values(array_filter(
            $lockOps,
            static fn (array $op): bool => $op['select'] === ['id']
        ));
        $hydrateLocks = array_values(array_filter(
            $lockOps,
            static fn (array $op): bool => $op['select'] !== ['id']
        ));

        $this->assertCount(
            2,
            $batchPreLocks,
            'Round-29 MEDIUM-5 / QA 03:27 M1: Must issue ONE batch select([id]) FOR UPDATE pre-lock per foreign table across all sources and links.'
        );
        $this->assertSame('Meeting', $batchPreLocks[0]['entity'], 'Foreign tables must be pre-locked in alphabetical order (Meeting before Opportunity).');
        $this->assertSame(['id'], $batchPreLocks[0]['select'], 'QA 03:27 M2: Pre-lock query must select ONLY [id] to avoid MariaDB foreign LEFT JOIN lock amplification.');
        $this->assertSame('id', $batchPreLocks[0]['order']);
        $this->assertSame('Opportunity', $batchPreLocks[1]['entity']);
        $this->assertSame(['id'], $batchPreLocks[1]['select']);
        $this->assertSame('id', $batchPreLocks[1]['order']);

        // R1-1: Per-(source,link) hydrates must ALSO use FOR UPDATE (re-entrant current reads on InnoDB REPEATABLE READ).
        $this->assertSame('Meeting', $lockOps[0]['entity'], 'Batch pre-locks must run BEFORE any per-link hydrate.');
        $this->assertSame('Opportunity', $lockOps[1]['entity'], 'All batch pre-locks must run BEFORE any per-link hydrate.');
        $this->assertCount(6, $hydrateLocks, 'Each (source x link) fetch must perform a re-entrant FOR UPDATE current read.');
        foreach ($hydrateLocks as $hOp) {
            $this->assertSame('id', $hOp['order']);
        }

        // 5. R1-2: getOwnStorableAttributeList() includes own storable columns (id, name, isLocked, accountId)
        //    and excludes FOREIGN, notStorable, and custom-select attributes (preventing MariaDB LEFT JOIN lock amplification).
        $defsMeta = new \Espo\ORM\Metadata(new class () implements \Espo\ORM\MetadataDataProvider {
            public function get(): array
            {
                return [
                    'Contact' => [
                        'attributes' => [
                            'id' => ['type' => AttributeType::ID],
                            'name' => ['type' => AttributeType::VARCHAR],
                            'isLocked' => ['type' => AttributeType::BOOL],
                            'accountId' => ['type' => AttributeType::FOREIGN_ID],
                            'accountName' => ['type' => AttributeType::FOREIGN, 'relation' => 'account', 'foreign' => 'name'],
                            'teamsIds' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
                            'title' => ['type' => AttributeType::VARCHAR, 'select' => ['select' => 'accountContactPrimary.role']],
                        ],
                    ],
                ];
            }
        });
        $realDefs = new \Espo\ORM\Defs\Defs(new \Espo\ORM\Defs\DefsData($defsMeta));
        $emDefsOnly = $this->createMock(EntityManager::class);
        $emDefsOnly->method('getDefs')->willReturn($realDefs);

        $mergerRef = new \ReflectionClass(Merger::class);
        /** @var Merger $mergerForAttrs */
        $mergerForAttrs = $mergerRef->newInstanceWithoutConstructor();
        $mergerRef->getProperty('entityManager')->setValue($mergerForAttrs, $emDefsOnly);
        $ownAttrsMethod = new \ReflectionMethod(Merger::class, 'getOwnStorableAttributeList');
        $ownAttrs = $ownAttrsMethod->invoke($mergerForAttrs, 'Contact');

        $this->assertSame(
            ['id', 'name', 'isLocked', 'accountId'],
            $ownAttrs,
            'R1-2: Own storable attribute list must exclude FOREIGN, notStorable, and custom-select attributes.'
        );
    }

    public function testPreservesSharedLinkMultipleTargetColumnsAndLocksSelfRefNonIdKeyInOneQuery(): void
    {
        // 1. Round-30 #1 (HIGH silent data loss): Shared MANY_MANY linkMultiple (c2 linked to target acc1 with role='CEO'
        //    and to source acc2 with role='SourceRole'). Caller submits contactsIds=['c1'] + contactsColumns={c1:{role:'CTO'}}
        //    omitting c2 -> Merger MUST preserve target's existing c2 column map ('CEO') in contactsColumns so Service::update()
        //    does NOT overwrite (acc1, c2).role to NULL!
        $acc1 = $this->createEntity('Account', 'acc1');
        $acc2 = $this->createEntity('Account', 'acc2');
        $c2OnTarget = $this->createEntity('Contact', 'c2', ['contactRole' => 'CEO'], ['contactRole' => ['type' => AttributeType::VARCHAR]]);
        $c2OnSource = $this->createEntity('Contact', 'c2', ['contactRole' => 'SourceRole'], ['contactRole' => ['type' => AttributeType::VARCHAR]]);
        $updatedDataLog = [];

        $mergerCols = $this->createMergerContext(
            entityType: 'Account',
            entitiesByLookup: ['acc1' => $acc1, 'acc2' => $acc2],
            relationsByEntityId: [
                'acc1' => ['contacts' => [$c2OnTarget]],
                'acc2' => ['contacts' => [$c2OnSource]],
            ],
            alreadyRelatedIds: [
                'acc1' => ['contacts' => ['c2']],
            ],
            relationDefsSpec: [
                'contacts' => [
                    'type' => RelationType::MANY_MANY,
                    'foreignEntityType' => 'Contact',
                    'foreignRelationName' => 'accounts',
                    'foreignColumnAttributeMap' => ['role' => 'contactRole'],
                    'fieldType' => FieldType::LINK_MULTIPLE,
                ],
            ],
            metadataMap: [
                'entityDefs.Account.fields.contacts.columns' => ['role' => 'contactRole'],
            ],
            updatedDataLog: $updatedDataLog,
        );

        $mergerCols->process(new Params('Account', 'acc1'), ['acc2'], (object) [
            'contactsIds' => ['c1'],
            'contactsColumns' => (object) ['c1' => (object) ['role' => 'CTO']],
        ]);

        $this->assertCount(1, $updatedDataLog);
        $this->assertSame(['c1', 'c2'], $updatedDataLog[0]->contactsIds ?? []);
        $this->assertSame(
            'CEO',
            $updatedDataLog[0]->contactsColumns->c2->role ?? null,
            'Round-30 #1: Shared MANY_MANY linkMultiple must preserve target existing middle-table columns instead of wiping to NULL.'
        );

        // 2. Round-30 #3 + Round-31 M5 (AB-BA deadlock & PG MVCC TOCTOU): Self-referencing HAS_MANY with non-id
        //    localKey ('code' -> 'parentCode') must resolve provisional localKey values via non-locking pre-read and
        //    include PLAIN SCALAR ['parentCode' => ['CODE_M']] (NO '=s' subquery!) in lockRecords()'s SINGLE unified
        //    ORDER BY id FOR UPDATE query, with zero second lock in preLockHasManyForeignRows().
        $nodeZ = $this->createEntity('Node', 'z', ['code' => 'CODE_Z'], ['code' => ['type' => AttributeType::VARCHAR]]);
        $nodeM = $this->createEntity('Node', 'm', ['code' => 'CODE_M'], ['code' => ['type' => AttributeType::VARCHAR]]);
        $lockQueryLog = [];

        $mergerSelfNonId = $this->createMergerContext(
            entityType: 'Node',
            entitiesByLookup: ['z' => $nodeZ, 'm' => $nodeM],
            relationDefsSpec: [
                'children' => [
                    'type' => RelationType::HAS_MANY,
                    'foreignEntityType' => 'Node',
                    'key' => 'code',
                    'foreignKey' => 'parentCode',
                ],
            ],
            lockQueryLog: $lockQueryLog,
        );

        $mergerSelfNonId->process(new Params('Node', 'z'), ['m'], (object) []);

        $unifiedForUpdate = array_values(array_filter(
            $lockQueryLog,
            static fn (array $entry): bool => isset($entry['where']['OR']) && ($entry['forUpdate'] ?? false)
        ));
        $this->assertCount(1, $unifiedForUpdate, 'Round-31 M5: Must emit ONE unified self-ref FOR UPDATE query (no second preLockHasManyForeignRows lock).');
        $orClauses = $unifiedForUpdate[0]['where']['OR'] ?? [];
        $this->assertArrayNotHasKey(
            'parentCode=s',
            $orClauses[1] ?? [],
            'Round-31 M5: Unified self-ref FOR UPDATE query must NOT use =s subquery (causes InnoDB AB-BA deadlock & PG MVCC TOCTOU).'
        );
        $this->assertSame(
            ['CODE_M'],
            $orClauses[1]['parentCode'] ?? null,
            'Round-31 M5: Unified self-ref FOR UPDATE query must use plain scalar parentCode IN (CODE_M).'
        );

        // 3. Round-31 M5 (concurrent localKey mutation / nested-tx stale ReadView retry):
        //    Non-locking pre-read returns stale code='CODE_STALE', while FOR UPDATE returns live code='CODE_LIVE'.
        //    Merger must carry forward observed 'CODE_LIVE' into attempt 2's unified FOR UPDATE query and succeed in 2 attempts.
        $nodeTarget = $this->createEntity('Node', 't1', ['code' => 'CODE_T'], ['code' => ['type' => AttributeType::VARCHAR]]);
        $nodeStale = $this->createEntity('Node', 's1', ['code' => 'CODE_STALE'], ['code' => ['type' => AttributeType::VARCHAR]]);
        $nodeLive = $this->createEntity('Node', 's1', ['code' => 'CODE_LIVE'], ['code' => ['type' => AttributeType::VARCHAR]]);

        $retryAttemptCount = 0;
        $tmRetry = $this->createMock(TransactionManager::class);
        $tmRetry->method('run')->willReturnCallback(static function (Closure $fn) use (&$retryAttemptCount): mixed {
            $retryAttemptCount++;

            return $fn();
        });

        $retryLockLog = [];
        $retryRepo = $this->createMock(RDBRepository::class);
        $retryRepo->method('where')->willReturnCallback(
            function (array $where) use ($nodeTarget, $nodeStale, $nodeLive, &$retryLockLog): RDBSelectBuilder {
                $isForUpdate = false;
                $orderedBy = null;
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('select')->willReturn($sb);
                $sb->method('order')->willReturnCallback(static function (string $c) use ($sb, &$orderedBy): RDBSelectBuilder {
                    $orderedBy = $c;

                    return $sb;
                });
                $sb->method('forUpdate')->willReturnCallback(static function () use ($sb, &$isForUpdate): RDBSelectBuilder {
                    $isForUpdate = true;

                    return $sb;
                });
                $sb->method('find')->willReturnCallback(
                    static function () use ($where, $nodeTarget, $nodeStale, $nodeLive, &$isForUpdate, &$orderedBy, &$retryLockLog): EntityCollection {
                        $retryLockLog[] = ['where' => $where, 'forUpdate' => $isForUpdate, 'order' => $orderedBy];
                        if (!$isForUpdate) {
                            return new EntityCollection([$nodeStale], 'Node');
                        }
                        if (isset($where['parentCode'])) {
                            return new EntityCollection([], 'Node');
                        }

                        return new EntityCollection([$nodeLive, $nodeTarget], 'Node');
                    }
                );

                return $sb;
            }
        );

        $relChildMock = $this->createMock(RelationDefs::class);
        $relChildMock->method('getName')->willReturn('children');
        $relChildMock->method('getType')->willReturn(RelationType::HAS_MANY);
        $relChildMock->method('hasForeignEntityType')->willReturn(true);
        $relChildMock->method('tryGetForeignEntityType')->willReturn('Node');
        $relChildMock->method('getForeignEntityType')->willReturn('Node');
        $relChildMock->method('hasForeignRelationName')->willReturn(false);
        $relChildMock->method('tryGetForeignRelationName')->willReturn(null);
        $relChildMock->method('hasForeignKey')->willReturn(true);
        $relChildMock->method('getForeignKey')->willReturn('parentCode');
        $relChildMock->method('hasKey')->willReturn(true);
        $relChildMock->method('getKey')->willReturn('code');
        $relChildMock->method('getParam')->willReturn(null);

        $nodeDefsRetry = $this->createMock(EntityDefs::class);
        $nodeDefsRetry->method('getRelationList')->willReturn([$relChildMock]);
        $nodeDefsRetry->method('tryGetRelation')->willReturnCallback(static fn (string $n): ?RelationDefs => $n === 'children' ? $relChildMock : null);
        $nodeDefsRetry->method('getFieldList')->willReturn([]);
        $nodeDefsRetry->method('hasField')->willReturn(false);
        $nodeDefsRetry->method('tryGetField')->willReturn(null);
        $nodeDefsRetry->method('getAttributeNameList')->willReturn(['id', 'code']);
        $nodeDefsRetry->method('tryGetAttribute')->willReturn(null);

        $defsRetry = $this->createMock(Defs::class);
        $defsRetry->method('getEntity')->willReturn($nodeDefsRetry);
        $defsRetry->method('tryGetEntity')->willReturn($nodeDefsRetry);

        $noteRepoRetry = $this->createMock(RDBRepository::class);
        $noteSbRetry = $this->createMock(RDBSelectBuilder::class);
        $noteSbRetry->method('where')->willReturn($noteSbRetry);
        $noteSbRetry->method('find')->willReturn(new EntityCollection([], Note::ENTITY_TYPE));
        $noteRepoRetry->method('where')->willReturn($noteSbRetry);

        $emRetry = $this->createMock(EntityManager::class);
        $emRetry->method('getTransactionManager')->willReturn($tmRetry);
        $emRetry->method('getDefs')->willReturn($defsRetry);
        $emRetry->method('hasRepository')->willReturn(true);
        $emRetry->method('getRepository')->willReturnCallback(
            static fn (string $t): RDBRepository => $t === Note::ENTITY_TYPE ? $noteRepoRetry : $retryRepo
        );
        $emRetry->method('getRDBRepository')->willReturnCallback(
            static fn (string $t): RDBRepository => $t === Note::ENTITY_TYPE ? $noteRepoRetry : $retryRepo
        );
        $emRetry->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $emRetry->method('getQueryExecutor')->willReturn($this->createMock(QueryExecutor::class));

        $aclRetry = $this->createMock(Acl::class);
        $aclRetry->method('check')->willReturn(true);
        $aclRetry->method('tryCheck')->willReturn(true);
        $aclRetry->method('checkLink')->willReturn(true);
        $aclRetry->method('checkField')->willReturn(true);
        $aclRetry->method('checkEntityRead')->willReturn(true);

        $svcRetry = $this->createMock(RecordService::class);
        $svcRetry->method('checkAssignment')->willReturn(true);
        $scRetry = $this->createMock(ServiceContainer::class);
        $scRetry->method('get')->willReturn($svcRetry);

        $metaRetry = $this->createMock(Metadata::class);
        $metaRetry->method('get')->willReturn(null);

        $mergerRetry = new Merger($aclRetry, $metaRetry, $emRetry, $scRetry);
        $mergerRetry->process(new Params('Node', 't1'), ['s1'], (object) []);

        $this->assertSame(2, $retryAttemptCount, 'Round-31 M5: Concurrent localKey change must retry once with carried-forward CODE_LIVE.');
        $orLocksRetry = array_values(array_filter(
            $retryLockLog,
            static fn (array $e): bool => isset($e['where']['OR']) && $e['forUpdate']
        ));
        $this->assertCount(2, $orLocksRetry);
        $this->assertSame(['CODE_STALE'], $orLocksRetry[0]['where']['OR'][1]['parentCode'] ?? null);
        $this->assertSame(['CODE_LIVE'], $orLocksRetry[1]['where']['OR'][1]['parentCode'] ?? null);

        // 3b. Round-31 M5 (retry exhaustion): continuously mutating localKey throws 409 Conflict after MAX_SELF_REF_KEY_RETRIES
        //     with zero delete()/update() mutations.
        $spinSeq = 0;
        $spinTxCount = 0;
        $tmSpin = $this->createMock(TransactionManager::class);
        $tmSpin->method('run')->willReturnCallback(static function (Closure $fn) use (&$spinTxCount): mixed {
            $spinTxCount++;

            return $fn();
        });
        $spinRepo = $this->createMock(RDBRepository::class);
        $spinRepo->method('where')->willReturnCallback(
            function (array $where) use ($nodeTarget, $nodeStale, &$spinSeq): RDBSelectBuilder {
                $isForUpdate = false;
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('select')->willReturn($sb);
                $sb->method('order')->willReturn($sb);
                $sb->method('forUpdate')->willReturnCallback(static function () use ($sb, &$isForUpdate): RDBSelectBuilder {
                    $isForUpdate = true;

                    return $sb;
                });
                $sb->method('find')->willReturnCallback(
                    function () use ($where, $nodeTarget, $nodeStale, &$isForUpdate, &$spinSeq): EntityCollection {
                        if (!$isForUpdate) {
                            return new EntityCollection([$nodeStale], 'Node');
                        }
                        if (!isset($where['OR'])) {
                            $spinSeq++;
                            $changing = $this->createEntity('Node', 's1', ['code' => 'CODE_SPIN_' . $spinSeq], ['code' => ['type' => AttributeType::VARCHAR]]);

                            return new EntityCollection([$changing, $nodeTarget], 'Node');
                        }

                        return new EntityCollection([$nodeTarget], 'Node');
                    }
                );

                return $sb;
            }
        );
        $emSpin = $this->createMock(EntityManager::class);
        $emSpin->method('getTransactionManager')->willReturn($tmSpin);
        $emSpin->method('getDefs')->willReturn($defsRetry);
        $emSpin->method('getRDBRepository')->willReturnCallback(
            static fn (string $t): RDBRepository => $t === Note::ENTITY_TYPE ? $noteRepoRetry : $spinRepo
        );
        $emSpin->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $emSpin->method('getQueryExecutor')->willReturn($this->createMock(QueryExecutor::class));
        $svcSpin = $this->createMock(RecordService::class);
        $svcSpin->method('checkAssignment')->willReturn(true);
        $svcSpin->expects($this->never())->method('delete');
        $svcSpin->expects($this->never())->method('update');
        $scSpin = $this->createMock(ServiceContainer::class);
        $scSpin->method('get')->willReturn($svcSpin);
        $mergerSpin = new Merger($aclRetry, $metaRetry, $emSpin, $scSpin);
        $threwSpinConflict = false;
        try {
            $mergerSpin->process(new Params('Node', 't1'), ['s1'], (object) []);
        } catch (Conflict) {
            $threwSpinConflict = true;
        }
        $this->assertTrue($threwSpinConflict, 'Round-31 M5: Continuously mutating non-id localKey must exhaust retries and throw 409 Conflict.');
        $this->assertSame(5, $spinSeq, 'Round-31 M5: Must attempt exactly MAX_SELF_REF_KEY_RETRIES (5) iterations.');
        $this->assertSame(5, $spinTxCount);

        // 3c. R1 Blocker #1: Parity between extractSourceLocalKeys() and buildHasManyWhereParts() for '', 0, and null.
        $nodeEmpty = $this->createEntity('Node', 's-empty', ['code' => ''], ['code' => ['type' => AttributeType::VARCHAR]]);
        $nodeZero = $this->createEntity('Node', 's-zero', ['code' => 0], ['code' => ['type' => AttributeType::INT]]);
        $nodeNull = $this->createEntity('Node', 's-null', ['code' => null], ['code' => ['type' => AttributeType::VARCHAR]]);
        $parityLog = [];
        $mergerParity = $this->createMergerContext(
            entityType: 'Node',
            entitiesByLookup: ['z' => $nodeZ, 's-empty' => $nodeEmpty, 's-zero' => $nodeZero, 's-null' => $nodeNull],
            relationDefsSpec: [
                'children' => [
                    'type' => RelationType::HAS_MANY,
                    'foreignEntityType' => 'Node',
                    'key' => 'code',
                    'foreignKey' => 'parentCode',
                ],
            ],
            lockQueryLog: $parityLog,
        );
        $mergerParity->process(new Params('Node', 'z'), ['s-empty', 's-zero', 's-null'], (object) []);
        $parityOrLocks = array_values(array_filter(
            $parityLog,
            static fn (array $e): bool => isset($e['where']['OR']) && ($e['forUpdate'] ?? false)
        ));
        $this->assertCount(1, $parityOrLocks);
        $this->assertSame(
            ['', 0],
            $parityOrLocks[0]['where']['OR'][1]['parentCode'] ?? null,
            'R1 Blocker #1: Empty string "" and int 0 must be pre-locked in unified FOR UPDATE query matching buildHasManyWhereParts(), while null is omitted.'
        );

        // 4. QA 06:06 adjacent hint: getOwnStorableAttributeList() must exclude legacy non-'db' source attributes.
        $nonDbMeta = new \Espo\ORM\Metadata(new class () implements \Espo\ORM\MetadataDataProvider {
            public function get(): array
            {
                return [
                    'CustomDoc' => [
                        'attributes' => [
                            'id' => ['type' => AttributeType::ID],
                            'name' => ['type' => AttributeType::VARCHAR, 'source' => 'db'],
                            'virtualAttr' => ['type' => AttributeType::VARCHAR, 'source' => 'custom'],
                        ],
                    ],
                ];
            }
        });
        $emNonDb = $this->createMock(EntityManager::class);
        $emNonDb->method('getDefs')->willReturn(new \Espo\ORM\Defs\Defs(new \Espo\ORM\Defs\DefsData($nonDbMeta)));
        $mRef = new \ReflectionClass(Merger::class);
        /** @var Merger $mInst */
        $mInst = $mRef->newInstanceWithoutConstructor();
        $mRef->getProperty('entityManager')->setValue($mInst, $emNonDb);
        $ownAttrsNonDb = (new \ReflectionMethod(Merger::class, 'getOwnStorableAttributeList'))->invoke($mInst, 'CustomDoc');
        $this->assertSame(['id', 'name'], $ownAttrsNonDb, 'QA 06:06: Non-db source attribute must be excluded from own-table FOR UPDATE select.');
    }

    public function testRound33NestedTxSelfRefNonIdLocalKeyDivergenceFailsFastWithConflict(): void
    {
        $nodeTarget = $this->createEntity('Node', 't1', ['code' => 'CODE_T'], ['code' => ['type' => AttributeType::VARCHAR]]);
        $nodeStale = $this->createEntity('Node', 's1', ['code' => 'CODE_STALE'], ['code' => ['type' => AttributeType::VARCHAR]]);
        $nodeLive = $this->createEntity('Node', 's1', ['code' => 'CODE_LIVE'], ['code' => ['type' => AttributeType::VARCHAR]]);

        $nestedTxAttempts = 0;
        $tmNested = $this->createMock(TransactionManager::class);
        $tmNested->method('isStarted')->willReturn(true);
        $tmNested->method('run')->willReturnCallback(static function (Closure $fn) use (&$nestedTxAttempts): mixed {
            $nestedTxAttempts++;

            return $fn();
        });

        $repoNested = $this->createMock(RDBRepository::class);
        $repoNested->method('where')->willReturnCallback(
            function (array $where) use ($nodeTarget, $nodeStale, $nodeLive): RDBSelectBuilder {
                $isForUpdate = false;
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('select')->willReturn($sb);
                $sb->method('order')->willReturn($sb);
                $sb->method('forUpdate')->willReturnCallback(static function () use ($sb, &$isForUpdate): RDBSelectBuilder {
                    $isForUpdate = true;

                    return $sb;
                });
                $sb->method('find')->willReturnCallback(
                    static function () use ($where, $nodeTarget, $nodeStale, $nodeLive, &$isForUpdate): EntityCollection {
                        if (!$isForUpdate) {
                            return new EntityCollection([$nodeStale], 'Node');
                        }
                        if (isset($where['parentCode'])) {
                            return new EntityCollection([], 'Node');
                        }

                        return new EntityCollection([$nodeLive, $nodeTarget], 'Node');
                    }
                );

                return $sb;
            }
        );

        $relChild = $this->createMock(RelationDefs::class);
        $relChild->method('getName')->willReturn('children');
        $relChild->method('getType')->willReturn(RelationType::HAS_MANY);
        $relChild->method('hasForeignEntityType')->willReturn(true);
        $relChild->method('tryGetForeignEntityType')->willReturn('Node');
        $relChild->method('getForeignEntityType')->willReturn('Node');
        $relChild->method('hasForeignRelationName')->willReturn(false);
        $relChild->method('tryGetForeignRelationName')->willReturn(null);
        $relChild->method('hasForeignKey')->willReturn(true);
        $relChild->method('getForeignKey')->willReturn('parentCode');
        $relChild->method('hasKey')->willReturn(true);
        $relChild->method('getKey')->willReturn('code');
        $relChild->method('getParam')->willReturn(null);

        $nodeDefs = $this->createMock(EntityDefs::class);
        $nodeDefs->method('getRelationList')->willReturn([$relChild]);
        $nodeDefs->method('tryGetRelation')->willReturnCallback(static fn (string $n): ?RelationDefs => $n === 'children' ? $relChild : null);
        $nodeDefs->method('getFieldList')->willReturn([]);
        $nodeDefs->method('hasField')->willReturn(false);
        $nodeDefs->method('tryGetField')->willReturn(null);
        $nodeDefs->method('getAttributeNameList')->willReturn(['id', 'code']);
        $nodeDefs->method('tryGetAttribute')->willReturn(null);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturn($nodeDefs);
        $defs->method('tryGetEntity')->willReturn($nodeDefs);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteSb = $this->createMock(RDBSelectBuilder::class);
        $noteSb->method('where')->willReturn($noteSb);
        $noteSb->method('find')->willReturn(new EntityCollection([], Note::ENTITY_TYPE));
        $noteRepo->method('where')->willReturn($noteSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tmNested);
        $em->method('getDefs')->willReturn($defs);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturnCallback(
            static fn (string $t): RDBRepository => $t === Note::ENTITY_TYPE ? $noteRepo : $repoNested
        );
        $em->method('getRDBRepository')->willReturnCallback(
            static fn (string $t): RDBRepository => $t === Note::ENTITY_TYPE ? $noteRepo : $repoNested
        );
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($this->createMock(QueryExecutor::class));

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);

        $updateCalls = 0;
        $deleteCalls = 0;
        $svc = $this->createMock(RecordService::class);
        $svc->method('checkAssignment')->willReturn(true);
        $svc->method('update')->willReturnCallback(function () use (&$updateCalls): \Espo\Core\Record\UpdateResult {
            $updateCalls++;

            return $this->createMock(\Espo\Core\Record\UpdateResult::class);
        });
        $svc->method('delete')->willReturnCallback(function () use (&$deleteCalls): \Espo\Core\Record\DeleteResult {
            $deleteCalls++;

            return $this->createMock(\Espo\Core\Record\DeleteResult::class);
        });
        $sc = $this->createMock(ServiceContainer::class);
        $sc->method('get')->willReturn($svc);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturn(null);

        $merger = new Merger($acl, $meta, $em, $sc);
        $threwConflict = false;

        try {
            $merger->process(new Params('Node', 't1'), ['s1'], (object) []);
        } catch (Conflict) {
            $threwConflict = true;
        }

        $this->assertTrue(
            $threwConflict,
            'Round-33 M2: Nested-tx self-ref non-id localKey divergence must fail fast with 409 Conflict instead of retrying while holding Attempt-0 locks.'
        );
        $this->assertSame(1, $nestedTxAttempts, 'Round-33 M2: Must NOT start a second savepoint retry inside an already-active outer transaction.');
        $this->assertSame(0, $updateCalls);
        $this->assertSame(0, $deleteCalls);
    }

    public function testRound36F1PreLockForUpdateCollectionsAreIteratedToExecuteSql(): void
    {
        $makeTrackingCollection = static function (array $items, string $entityType, int &$drainedCount): EntityCollection {
            return new class ($items, $entityType, $drainedCount) extends EntityCollection {
                private int $countRef;

                /**
                 * @param Entity[] $data
                 */
                public function __construct(array $data, string $entityType, int &$drainedCount)
                {
                    parent::__construct($data, $entityType);
                    $this->countRef = &$drainedCount;
                }

                public function next(): void
                {
                    $this->countRef++;
                    parent::next();
                }
            };
        };

        // Part A: lockRecords() self-ref pre-lock FOR UPDATE collection must be drained to EOF (SthCollection is lazy).
        $nodeT = $this->createEntity('Node', 't1', ['code' => 'C_T'], ['code' => ['type' => AttributeType::VARCHAR]]);
        $nodeS = $this->createEntity('Node', 's1', ['code' => 'C_S'], ['code' => ['type' => AttributeType::VARCHAR]]);
        $opp1 = $this->createEntity('Opportunity', 'o1');
        $opp2 = $this->createEntity('Opportunity', 'o2');
        $selfPreLockDrained = 0;
        $foreignPreLockDrained = 0;

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('isStarted')->willReturn(false);
        $tm->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $nodeRepo = $this->createMock(RDBRepository::class);
        $nodeRepo->method('where')->willReturnCallback(
            function (array $where) use ($nodeT, $nodeS, $makeTrackingCollection, &$selfPreLockDrained): RDBSelectBuilder {
                $isForUpdate = false;
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('select')->willReturn($sb);
                $sb->method('order')->willReturn($sb);
                $sb->method('forUpdate')->willReturnCallback(static function () use ($sb, &$isForUpdate): RDBSelectBuilder {
                    $isForUpdate = true;

                    return $sb;
                });
                $sb->method('find')->willReturnCallback(
                    static function () use ($where, $nodeT, $nodeS, $makeTrackingCollection, &$isForUpdate, &$selfPreLockDrained): EntityCollection {
                        if ($isForUpdate && isset($where['OR'])) {
                            return $makeTrackingCollection([$nodeS, $nodeT], 'Node', $selfPreLockDrained);
                        }
                        if (!$isForUpdate) {
                            return new EntityCollection([$nodeS], 'Node');
                        }
                        if (isset($where['parentCode'])) {
                            return new EntityCollection([], 'Node');
                        }

                        return new EntityCollection([$nodeS, $nodeT], 'Node');
                    }
                );

                return $sb;
            }
        );

        $oppRepo = $this->createMock(RDBRepository::class);
        $oppRepo->method('where')->willReturnCallback(
            function () use ($opp1, $opp2, $makeTrackingCollection, &$foreignPreLockDrained): RDBSelectBuilder {
                $isForUpdate = false;
                $selected = null;
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('select')->willReturnCallback(static function (array $cols) use ($sb, &$selected): RDBSelectBuilder {
                    $selected = $cols;

                    return $sb;
                });
                $sb->method('order')->willReturn($sb);
                $sb->method('forUpdate')->willReturnCallback(static function () use ($sb, &$isForUpdate): RDBSelectBuilder {
                    $isForUpdate = true;

                    return $sb;
                });
                $sb->method('find')->willReturnCallback(
                    static function () use ($opp1, $opp2, $makeTrackingCollection, &$isForUpdate, &$selected, &$foreignPreLockDrained): EntityCollection {
                        if ($isForUpdate && $selected === [\Espo\ORM\Name\Attribute::ID]) {
                            return $makeTrackingCollection([$opp1, $opp2], 'Opportunity', $foreignPreLockDrained);
                        }

                        return new EntityCollection([], 'Opportunity');
                    }
                );

                return $sb;
            }
        );

        $relSelf = $this->createMock(RelationDefs::class);
        $relSelf->method('getName')->willReturn('children');
        $relSelf->method('getType')->willReturn(RelationType::HAS_MANY);
        $relSelf->method('hasForeignEntityType')->willReturn(true);
        $relSelf->method('tryGetForeignEntityType')->willReturn('Node');
        $relSelf->method('getForeignEntityType')->willReturn('Node');
        $relSelf->method('hasForeignRelationName')->willReturn(false);
        $relSelf->method('tryGetForeignRelationName')->willReturn(null);
        $relSelf->method('hasForeignKey')->willReturn(true);
        $relSelf->method('getForeignKey')->willReturn('parentCode');
        $relSelf->method('hasKey')->willReturn(true);
        $relSelf->method('getKey')->willReturn('code');
        $relSelf->method('getParam')->willReturn(null);

        $relForeign = $this->createMock(RelationDefs::class);
        $relForeign->method('getName')->willReturn('opportunities');
        $relForeign->method('getType')->willReturn(RelationType::HAS_MANY);
        $relForeign->method('hasForeignEntityType')->willReturn(true);
        $relForeign->method('tryGetForeignEntityType')->willReturn('Opportunity');
        $relForeign->method('getForeignEntityType')->willReturn('Opportunity');
        $relForeign->method('hasForeignRelationName')->willReturn(false);
        $relForeign->method('tryGetForeignRelationName')->willReturn(null);
        $relForeign->method('hasForeignKey')->willReturn(true);
        $relForeign->method('getForeignKey')->willReturn('nodeId');
        $relForeign->method('hasKey')->willReturn(true);
        $relForeign->method('getKey')->willReturn(\Espo\ORM\Name\Attribute::ID);
        $relForeign->method('getParam')->willReturn(null);

        $nodeDefs = $this->createMock(EntityDefs::class);
        $nodeDefs->method('getRelationList')->willReturn([$relSelf, $relForeign]);
        $nodeDefs->method('tryGetRelation')->willReturnCallback(
            static fn (string $n): ?RelationDefs => match ($n) {
                'children' => $relSelf,
                'opportunities' => $relForeign,
                default => null,
            }
        );
        $nodeDefs->method('getFieldList')->willReturn([]);
        $nodeDefs->method('hasField')->willReturn(false);
        $nodeDefs->method('tryGetField')->willReturn(null);
        $nodeDefs->method('getAttributeNameList')->willReturn(['id', 'code']);
        $nodeDefs->method('tryGetAttribute')->willReturn(null);

        $oppDefs = $this->createMock(EntityDefs::class);
        $oppDefs->method('getAttributeNameList')->willReturn(['id', 'nodeId']);
        $oppDefs->method('tryGetAttribute')->willReturn(null);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturnCallback(static fn (string $t): EntityDefs => $t === 'Opportunity' ? $oppDefs : $nodeDefs);
        $defs->method('tryGetEntity')->willReturnCallback(static fn (string $t): EntityDefs => $t === 'Opportunity' ? $oppDefs : $nodeDefs);

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteSb = $this->createMock(RDBSelectBuilder::class);
        $noteSb->method('where')->willReturn($noteSb);
        $noteSb->method('find')->willReturn(new EntityCollection([], Note::ENTITY_TYPE));
        $noteRepo->method('where')->willReturn($noteSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getDefs')->willReturn($defs);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturnCallback(static fn (string $t): RDBRepository => match ($t) {
            Note::ENTITY_TYPE => $noteRepo,
            'Opportunity' => $oppRepo,
            default => $nodeRepo,
        });
        $em->method('getRDBRepository')->willReturnCallback(static fn (string $t): RDBRepository => match ($t) {
            Note::ENTITY_TYPE => $noteRepo,
            'Opportunity' => $oppRepo,
            default => $nodeRepo,
        });
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($this->createMock(QueryExecutor::class));

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);

        $svc = $this->createMock(RecordService::class);
        $svc->method('checkAssignment')->willReturn(true);
        $sc = $this->createMock(ServiceContainer::class);
        $sc->method('get')->willReturn($svc);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturn(null);

        $merger = new Merger($acl, $meta, $em, $sc);
        $merger->process(new Params('Node', 't1'), ['s1'], (object) []);

        $this->assertSame(
            2,
            $selfPreLockDrained,
            'R36-F1: Merger::lockRecords() must drain the full multi-row lazy SthCollection to EOF.'
        );
        $this->assertSame(
            2,
            $foreignPreLockDrained,
            'R36-F1: Merger::preLockHasManyForeignRows() must drain the full multi-row lazy SthCollection to EOF.'
        );
    }
}
