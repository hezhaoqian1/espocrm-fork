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

namespace Espo\Tools\ActionHistory;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\ActionHistory\Action;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\Util;
use Espo\Entities\ActionHistoryRecord;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;

class Service
{
    private const int MAX_SIZE_LIMIT = 1000;
    private const int MIN_SCAN_BATCH_SIZE = 20;
    private const int MAX_EXACT_OFFSET_SCAN = 200;
    private const int MAX_INITIAL_SCAN_BATCH_SIZE = 250;
    private const int MAX_SCAN_ROUNDS = 10;

    public function __construct(
        private Metadata $metadata,
        private EntityManager $entityManager,
        private User $user,
        private ListLoadProcessor $listLoadProcessor,
        private ?Acl $acl = null,
    ) {}

    /**
     * @return RecordCollection<ActionHistoryRecord>
     * @throws BadRequest
     */
    public function getLastViewed(?int $maxSize, ?int $offset): RecordCollection
    {
        if ($maxSize !== null && ($maxSize < 0 || $maxSize > self::MAX_SIZE_LIMIT)) {
            throw new BadRequest("Invalid maxSize.");
        }

        $maxOffset = PHP_INT_MAX - (self::MAX_SCAN_ROUNDS * max(self::MAX_SIZE_LIMIT + 1, self::MIN_SCAN_BATCH_SIZE));

        if ($offset !== null && ($offset < 0 || $offset > $maxOffset)) {
            throw new BadRequest("Invalid offset.");
        }

        $maxSize ??= 0;
        $offset ??= 0;

        $scopes = $this->metadata->get('scopes');

        if (!is_array($scopes)) {
            $scopes = [];
        }

        $targetTypeList = [];

        foreach ($scopes as $scope => $defs) {
            if (!is_string($scope) || !is_array($defs)) {
                continue;
            }

            if (!empty($defs['disabled'])) {
                continue;
            }

            if (empty($defs['object']) && empty($defs['lastViewed'])) {
                continue;
            }

            if ($this->acl !== null && !$this->canReadScope($scope)) {
                continue;
            }

            $targetTypeList[] = $scope;
        }

        if ($targetTypeList === []) {
            return RecordCollection::createNoCount(
                new EntityCollection([], ActionHistoryRecord::ENTITY_TYPE),
                $maxSize
            );
        }

        if ($this->acl === null) {
            $collection = $this->fetchLastViewedBatch($targetTypeList, $offset, $maxSize + 1);

            foreach ($collection as $entity) {
                $this->listLoadProcessor->process($entity);

                $entity->set('id', Util::generateId());
            }

            return RecordCollection::createNoCount($collection, $maxSize);
        }

        $needed = $maxSize + 1;
        $exactOffsetScan = $offset <= self::MAX_EXACT_OFFSET_SCAN;
        $dbOffset = $exactOffsetScan ? 0 : $offset;
        $skippedAuthorized = $exactOffsetScan ? 0 : $offset;
        $baseBatchSize = max($needed, self::MIN_SCAN_BATCH_SIZE);

        /** @var list<ActionHistoryRecord> $authorized */
        $authorized = [];
        /** @var array<string, bool> $canReadNameCache */
        $canReadNameCache = [];
        /** @var array<string, bool> $queryableTypeCache */
        $queryableTypeCache = [];

        for ($round = 0; $round < self::MAX_SCAN_ROUNDS; $round++) {
            $batchSize = ($round === 0 && $exactOffsetScan && $offset > 0)
                ? min(max($offset + $needed, $baseBatchSize), max($baseBatchSize, self::MAX_INITIAL_SCAN_BATCH_SIZE))
                : $baseBatchSize;

            $batch = $this->fetchLastViewedBatch($targetTypeList, $dbOffset, $batchSize);

            /** @var list<ActionHistoryRecord> $batchItems */
            $batchItems = [];
            /** @var array<string, array<string, true>> $idsByType */
            $idsByType = [];

            foreach ($batch as $entity) {
                $batchItems[] = $entity;

                $targetType = $entity->get('targetType');
                $targetId = $entity->get('targetId');

                if (
                    !is_string($targetType) ||
                    $targetType === '' ||
                    !is_string($targetId) ||
                    $targetId === ''
                ) {
                    continue;
                }

                if (!array_key_exists($targetType, $queryableTypeCache)) {
                    $queryableTypeCache[$targetType] = $this->isQueryableRdbEntityType($targetType);
                }

                if ($queryableTypeCache[$targetType]) {
                    $idsByType[$targetType]["\0" . $targetId] = true;
                }
            }

            $fetchedCount = count($batchItems);
            $targetMapByType = $this->batchFetchTargetsByType($idsByType);

            foreach ($batchItems as $entity) {
                $targetType = $entity->get('targetType');
                $targetId = $entity->get('targetId');

                if (
                    !is_string($targetType) ||
                    $targetType === '' ||
                    !is_string($targetId) ||
                    $targetId === ''
                ) {
                    continue;
                }

                $target = $targetMapByType[$targetType]["\0" . $targetId] ?? null;

                if ($target === null || !$this->canReadEntity($target)) {
                    continue;
                }

                if ($skippedAuthorized < $offset) {
                    $skippedAuthorized++;

                    continue;
                }

                if (count($authorized) < $maxSize) {
                    if (!array_key_exists($targetType, $canReadNameCache)) {
                        $canReadNameCache[$targetType] = $this->canReadEntityName($targetType);
                    }

                    if ($canReadNameCache[$targetType]) {
                        $targetName = $target->get(Field::NAME);

                        if (is_string($targetName) && $targetName !== '') {
                            $entity->set('targetName', $targetName);
                        } else {
                            $entity->clear('targetName');
                        }
                    } else {
                        $entity->clear('targetName');
                    }

                    $entity->set('id', Util::generateId());
                }

                $authorized[] = $entity;

                if (count($authorized) >= $needed) {
                    break 2;
                }
            }

            if ($fetchedCount < $batchSize) {
                break;
            }

            if ($dbOffset > PHP_INT_MAX - $fetchedCount) {
                break;
            }

            $dbOffset += $fetchedCount;
        }

        return RecordCollection::createNoCount(
            new EntityCollection($authorized, ActionHistoryRecord::ENTITY_TYPE),
            $maxSize
        );
    }

    /**
     * @param string[] $targetTypeList
     * @return EntityCollection<ActionHistoryRecord>
     */
    private function fetchLastViewedBatch(array $targetTypeList, int $offset, int $limit): EntityCollection
    {
        return $this->entityManager
            ->getRDBRepositoryByClass(ActionHistoryRecord::class)
            ->where([
                'userId' => $this->user->getId(),
                'action' => [Action::READ, Action::CREATE],
                'targetType' => $targetTypeList,
            ])
            ->order([
                ['MAX:' . Field::CREATED_AT, 'DESC'],
                ['MAX:number', 'DESC'],
            ])
            ->select([
                'targetId',
                'targetType',
                'MAX:number',
                ['MAX:createdAt', Field::CREATED_AT],
            ])
            ->group(['targetId', 'targetType'])
            ->limit($offset, $limit)
            ->find();
    }

    /**
     * Batch-fetch candidate target entities grouped by entityType (1 query per type per round).
     *
     * @param array<string, array<string, true>> $idsByType
     * @return array<string, array<string, Entity>>
     */
    private function batchFetchTargetsByType(array $idsByType): array
    {
        /** @var array<string, array<string, Entity>> $map */
        $map = [];

        foreach ($idsByType as $targetType => $prefixedIdSet) {
            /** @var list<string> $idList */
            $idList = array_map(static fn (string $k): string => substr($k, 1), array_keys($prefixedIdSet));

            if ($idList === []) {
                continue;
            }

            $collection = $this->entityManager
                ->getRDBRepository($targetType)
                ->where([Attribute::ID => $idList])
                ->find();

            $typeMap = [];

            foreach ($collection as $target) {
                if ($target->hasId()) {
                    $typeMap["\0" . $target->getId()] = $target;
                }
            }

            $map[$targetType] = $typeMap;
        }

        return $map;
    }

    private function isQueryableRdbEntityType(string $entityType): bool
    {
        if (!$this->entityManager->hasRepository($entityType)) {
            return false;
        }

        if (!$this->entityManager->getRepository($entityType) instanceof RDBRepository) {
            return false;
        }

        $entityDefs = $this->entityManager->getDefs()->tryGetEntity($entityType);

        if ($entityDefs !== null && $entityDefs->getParam('skipRebuild')) {
            return false;
        }

        return true;
    }

    private function canReadEntity(Entity $entity): bool
    {
        if ($this->acl === null) {
            return true;
        }

        try {
            return $this->acl->checkEntityRead($entity);
        } catch (NotImplemented) {
            return false;
        }
    }

    private function canReadScope(string $scope): bool
    {
        if ($this->acl === null) {
            return true;
        }

        try {
            return $this->acl->checkScope($scope, Table::ACTION_READ);
        } catch (NotImplemented) {
            return false;
        }
    }

    private function canReadEntityName(string $entityType): bool
    {
        if ($this->acl === null) {
            return true;
        }

        $forbiddenFields = $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);

        if (
            !$this->acl->checkField($entityType, Field::NAME, Table::ACTION_READ) ||
            in_array(Field::NAME, $forbiddenFields, true) ||
            in_array(Field::NAME, $forbiddenAttrs, true)
        ) {
            return false;
        }

        if ($this->metadata->get(['entityDefs', $entityType, 'fields', Field::NAME, 'type']) === FieldType::PERSON_NAME) {
            foreach (['firstName', 'middleName', 'lastName'] as $namePart) {
                if (
                    !$this->acl->checkField($entityType, $namePart, Table::ACTION_READ) ||
                    in_array($namePart, $forbiddenFields, true) ||
                    in_array($namePart, $forbiddenAttrs, true)
                ) {
                    return false;
                }
            }
        }

        return true;
    }
}
