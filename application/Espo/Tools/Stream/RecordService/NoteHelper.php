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

namespace Espo\Tools\Stream\RecordService;

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\FieldUtil;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use RuntimeException;
use stdClass;

class NoteHelper
{
    public function __construct(
        private EntityManager $entityManager,
        private FieldUtil $fieldUtil,
        private User $user,
        private UserAclManagerProvider $userAclManagerProvider,
        private SelectBuilderFactory $selectBuilderFactory,
    ) {}

    public function prepare(Note $note, ?User $user = null): void
    {
        $this->prepareCollection([$note], $user);
    }

    /**
     * @param iterable<Note> $notes
     */
    public function prepareCollection(iterable $notes, ?User $user = null): void
    {
        $user ??= $this->user;

        $defs = null;
        $aclManagerResolved = false;
        $aclManager = null;

        /** @var array<string, ?string> $fieldTypeCache */
        $fieldTypeCache = [];
        /** @var array<string, ?string> $allowedForeignTypeCache */
        $allowedForeignTypeCache = [];
        /** @var array<string, bool> $foreignScopeAllowedCache */
        $foreignScopeAllowedCache = [];

        /** @var array<string, array<string, true>> $idsByForeignType */
        $idsByForeignType = [];
        /** @var array<string, array<string, true>> $becameIdsByForeignType */
        $becameIdsByForeignType = [];

        /**
         * @var list<array{
         *   note: Note,
         *   data: stdClass,
         *   was: ?stdClass,
         *   became: ?stdClass,
         *   tasks: list<array{
         *     foreignEntityType: string,
         *     namesAttribute: string,
         *     hasWasIds: bool,
         *     wasIds: string[],
         *     hasBecameIds: bool,
         *     becameIds: string[],
         *     originalBecameNames: ?stdClass,
         *   }>,
         * }> $preparedNotes
         */
        $preparedNotes = [];

        $filterIds = static fn (array $rawIds): array => array_values(
            array_unique(
                array_filter(
                    $rawIds,
                    static fn (mixed $id): bool => is_string($id) && $id !== ''
                )
            )
        );

        foreach ($notes as $note) {
            if ($note->getType() !== Note::TYPE_UPDATE) {
                continue;
            }

            $parentType = $note->getParentType();

            if (!$parentType) {
                continue;
            }

            $data = $note->getData();

            /** @var mixed $fieldList */
            $fieldList = $data->fields ?? null;
            $attributes = $data->attributes ?? null;

            if (!$attributes instanceof stdClass || !is_array($fieldList)) {
                continue;
            }

            $rawWas = $attributes->was ?? null;
            $rawBecame = $attributes->became ?? null;

            $was = $rawWas instanceof stdClass ? $rawWas : null;
            $became = $rawBecame instanceof stdClass ? $rawBecame : null;

            if ($was === null && $became === null) {
                continue;
            }

            $modified = false;
            $tasks = [];
            /** @var array<string, true> $seenFields */
            $seenFields = [];

            foreach ($fieldList as $field) {
                if (!is_string($field) || $field === '' || isset($seenFields[$field])) {
                    continue;
                }

                $seenFields[$field] = true;

                $fieldKey = $parentType . ':' . $field;

                if (!array_key_exists($fieldKey, $fieldTypeCache)) {
                    $fieldTypeCache[$fieldKey] = $this->fieldUtil->getFieldType($parentType, $field);
                }

                if ($fieldTypeCache[$fieldKey] !== FieldType::LINK_MULTIPLE) {
                    continue;
                }

                $idsAttribute = $field . 'Ids';
                $namesAttribute = $field . 'Names';

                /** @var mixed $wasIds */
                $wasIds = $was !== null ? ($was->{$idsAttribute} ?? null) : null;
                /** @var mixed $becameIds */
                $becameIds = $became !== null ? ($became->{$idsAttribute} ?? null) : null;

                $hasWasIds = is_array($wasIds);
                $hasBecameIds = is_array($becameIds);

                $originalBecameNames = (
                    $became !== null &&
                    ($became->{$namesAttribute} ?? null) instanceof stdClass
                ) ? clone $became->{$namesAttribute} : null;

                if ($was !== null && ($hasWasIds || property_exists($was, $namesAttribute))) {
                    $was->{$namesAttribute} = (object) [];
                    $modified = true;
                }

                if ($became !== null && ($hasBecameIds || property_exists($became, $namesAttribute))) {
                    $became->{$namesAttribute} = (object) [];
                    $modified = true;
                }

                if (!$hasWasIds && !$hasBecameIds) {
                    continue;
                }

                if (!array_key_exists($fieldKey, $allowedForeignTypeCache)) {
                    $defs ??= $this->entityManager->getDefs();

                    $allowedForeignTypeCache[$fieldKey] = $this->resolveAllowedForeignEntityType(
                        $defs,
                        $parentType,
                        $field,
                        $user,
                        $aclManagerResolved,
                        $aclManager,
                        $foreignScopeAllowedCache,
                    );
                }

                $foreignEntityType = $allowedForeignTypeCache[$fieldKey];

                if ($foreignEntityType === null) {
                    continue;
                }

                /** @var string[] $filteredWasIds */
                $filteredWasIds = $hasWasIds ? $filterIds($wasIds) : [];
                /** @var string[] $filteredBecameIds */
                $filteredBecameIds = $hasBecameIds ? $filterIds($becameIds) : [];

                if ($filteredWasIds === [] && $filteredBecameIds === []) {
                    continue;
                }

                foreach ($filteredWasIds as $id) {
                    $idsByForeignType[$foreignEntityType][$id] = true;
                }

                foreach ($filteredBecameIds as $id) {
                    $idsByForeignType[$foreignEntityType][$id] = true;
                    $becameIdsByForeignType[$foreignEntityType][$id] = true;
                }

                $tasks[] = [
                    'foreignEntityType' => $foreignEntityType,
                    'namesAttribute' => $namesAttribute,
                    'hasWasIds' => $hasWasIds,
                    'wasIds' => $filteredWasIds,
                    'hasBecameIds' => $hasBecameIds,
                    'becameIds' => $filteredBecameIds,
                    'originalBecameNames' => $originalBecameNames,
                ];
            }

            if ($modified) {
                $preparedNotes[] = [
                    'note' => $note,
                    'data' => $data,
                    'was' => $was,
                    'became' => $became,
                    'tasks' => $tasks,
                ];
            }
        }

        if ($preparedNotes === []) {
            return;
        }

        /** @var array<string, array<string, mixed>> $allowedNamesByType */
        $allowedNamesByType = [];
        /** @var array<string, array<string, mixed>> $allowedDeletedBecameNamesByType */
        $allowedDeletedBecameNamesByType = [];
        /** @var array<string, array<string, true>> $existingIdsByType */
        $existingIdsByType = [];
        /** @var array<string, true> $queryFailedByType */
        $queryFailedByType = [];

        $isAdmin = $aclManager !== null && $aclManager->checkAdmin($user);

        foreach ($idsByForeignType as $foreignEntityType => $idMap) {
            /** @var string[] $allIds */
            $allIds = array_map(strval(...), array_keys($idMap));

            try {
                $query = $this->selectBuilderFactory
                    ->create()
                    ->from($foreignEntityType)
                    ->forUser($user)
                    ->withAccessControlFilter()
                    ->buildQueryBuilder()
                    ->select([Attribute::ID, Field::NAME])
                    ->where([Attribute::ID => $allIds])
                    ->build();
            } catch (Forbidden|BadRequest|NotAvailable|NotImplemented|RuntimeException) {
                $queryFailedByType[$foreignEntityType] = true;

                continue;
            }

            $collection = $this->entityManager
                ->getRDBRepository($foreignEntityType)
                ->clone($query)
                ->find();

            $allowedNamesByType[$foreignEntityType] = [];

            foreach ($collection as $entity) {
                $allowedNamesByType[$foreignEntityType][$entity->getId()] = $entity->get(Field::NAME);
            }

            /** @var string[] $becameIdList */
            $becameIdList = array_map(
                strval(...),
                array_keys($becameIdsByForeignType[$foreignEntityType] ?? [])
            );

            $missingBecameIds = array_values(
                array_diff($becameIdList, array_keys($allowedNamesByType[$foreignEntityType]))
            );

            $hasDeletedAttribute = $defs !== null &&
                $defs->getEntity($foreignEntityType)->hasAttribute(Attribute::DELETED);

            /** @var array<string, true> $deletedExistingIds */
            $deletedExistingIds = [];

            if ($aclManager !== null && $missingBecameIds !== [] && $hasDeletedAttribute) {
                $deletedQuery = OrmSelectBuilder::create()
                    ->from($foreignEntityType)
                    ->where([
                        Attribute::ID => $missingBecameIds,
                        Attribute::DELETED => true,
                    ])
                    ->withDeleted()
                    ->build();

                $deletedCollection = $this->entityManager
                    ->getRDBRepository($foreignEntityType)
                    ->clone($deletedQuery)
                    ->find();

                foreach ($deletedCollection as $deletedEntity) {
                    $deletedId = $deletedEntity->getId();
                    $deletedExistingIds[$deletedId] = true;

                    if (!$this->isSoftDeletedEntityReadable($aclManager, $user, $deletedEntity)) {
                        continue;
                    }

                    $allowedDeletedBecameNamesByType[$foreignEntityType][$deletedId] =
                        $deletedEntity->get(Field::NAME);
                }
            }

            if ($deletedExistingIds !== []) {
                $existingIdsByType[$foreignEntityType] = $deletedExistingIds;
            }

            if ($isAdmin && $missingBecameIds !== []) {
                /** @var string[] $stillMissingBecameIds */
                $stillMissingBecameIds = array_values(
                    array_diff(
                        $missingBecameIds,
                        array_map(strval(...), array_keys($deletedExistingIds))
                    )
                );

                if ($stillMissingBecameIds !== []) {
                    $existsQueryBuilder = OrmSelectBuilder::create()
                        ->from($foreignEntityType)
                        ->select([Attribute::ID])
                        ->where([Attribute::ID => $stillMissingBecameIds]);

                    if ($hasDeletedAttribute) {
                        $existsQueryBuilder->withDeleted();
                    }

                    $existingCollection = $this->entityManager
                        ->getRDBRepository($foreignEntityType)
                        ->clone($existsQueryBuilder->build())
                        ->find();

                    foreach ($existingCollection as $existingEntity) {
                        $existingIdsByType[$foreignEntityType][$existingEntity->getId()] = true;
                    }
                }
            }
        }

        foreach ($preparedNotes as $item) {
            $was = $item['was'];
            $became = $item['became'];

            foreach ($item['tasks'] as $task) {
                $foreignEntityType = $task['foreignEntityType'];
                $namesAttribute = $task['namesAttribute'];
                $allowedNameMap = $allowedNamesByType[$foreignEntityType] ?? [];
                $allowedDeletedMap = $allowedDeletedBecameNamesByType[$foreignEntityType] ?? [];
                $existingMap = $existingIdsByType[$foreignEntityType] ?? [];
                $queryFailed = isset($queryFailedByType[$foreignEntityType]);

                if ($was !== null && $task['hasWasIds']) {
                    $wasNames = (object) [];

                    foreach ($task['wasIds'] as $id) {
                        if (array_key_exists($id, $allowedNameMap)) {
                            $wasNames->{$id} = $allowedNameMap[$id];
                        }
                    }

                    $was->{$namesAttribute} = $wasNames;
                }

                if ($became !== null && $task['hasBecameIds']) {
                    $becameNames = (object) [];
                    $originalBecameNames = $task['originalBecameNames'];

                    foreach ($task['becameIds'] as $id) {
                        if (array_key_exists($id, $allowedNameMap)) {
                            $becameNames->{$id} = $allowedNameMap[$id];
                        } elseif (array_key_exists($id, $allowedDeletedMap)) {
                            $becameNames->{$id} = $allowedDeletedMap[$id];
                        } elseif (
                            $isAdmin &&
                            !$queryFailed &&
                            !isset($existingMap[$id]) &&
                            $originalBecameNames !== null &&
                            property_exists($originalBecameNames, $id) &&
                            is_string($originalBecameNames->{$id})
                        ) {
                            $becameNames->{$id} = $originalBecameNames->{$id};
                        }
                    }

                    $became->{$namesAttribute} = $becameNames;
                }
            }

            $item['note']->setData($item['data']);
        }
    }

    /**
     * @param array<string, bool> $foreignScopeAllowedCache
     */
    private function resolveAllowedForeignEntityType(
        Defs $defs,
        string $parentType,
        string $field,
        User $user,
        bool &$aclManagerResolved,
        ?AclManager &$aclManager,
        array &$foreignScopeAllowedCache,
    ): ?string {
        if (!$defs->hasEntity($parentType)) {
            return null;
        }

        if (!$aclManagerResolved) {
            $aclManagerResolved = true;

            try {
                $aclManager = $this->userAclManagerProvider->get($user);
            } catch (NotAvailable) {
                $aclManager = null;
            }
        }

        if ($aclManager === null) {
            return null;
        }

        if (
            !$aclManager->checkField($user, $parentType, $field) ||
            !$aclManager->checkLink($user, $parentType, $field)
        ) {
            return null;
        }

        $foreignEntityType = $defs
            ->getEntity($parentType)
            ->tryGetRelation($field)
            ?->tryGetForeignEntityType();

        if (!$foreignEntityType) {
            return null;
        }

        if (!array_key_exists($foreignEntityType, $foreignScopeAllowedCache)) {
            $foreignScopeAllowedCache[$foreignEntityType] =
                $defs->hasEntity($foreignEntityType) &&
                $this->entityManager->hasRepository($foreignEntityType) &&
                $this->entityManager->getRepository($foreignEntityType) instanceof RDBRepository &&
                $defs->getEntity($foreignEntityType)->hasAttribute(Field::NAME) &&
                $aclManager->tryCheck($user, $foreignEntityType, Table::ACTION_READ) &&
                !in_array(Field::NAME, $aclManager->getScopeForbiddenAttributeList($user, $foreignEntityType), true);
        }

        return $foreignScopeAllowedCache[$foreignEntityType] ? $foreignEntityType : null;
    }

    private function isSoftDeletedEntityReadable(AclManager $aclManager, User $user, Entity $entity): bool
    {
        if ($entity instanceof User) {
            if ($entity->isSystem()) {
                return false;
            }

            if (!$user->isSuperAdmin() && $entity->isSuperAdmin()) {
                return false;
            }

            if (!$user->isEffectiveAdmin() && (!$entity->isActive() || $entity->isApi())) {
                return false;
            }

            if (
                $entity->isPortal() &&
                (!$user->hasId() || $entity->getId() !== $user->getId()) &&
                $aclManager->getPermissionLevel($user, Permission::PORTAL) !== Table::LEVEL_YES
            ) {
                return false;
            }
        }

        return $aclManager->tryCheck($user, $entity, Table::ACTION_READ);
    }
}
