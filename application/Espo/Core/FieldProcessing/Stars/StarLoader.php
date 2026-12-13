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

namespace Espo\Core\FieldProcessing\Stars;

use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\Loader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Entities\StarSubscription;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Stars\StarService;
use PDO;

/**
 * @implements Loader<Entity>
 * @implements BatchLoader<Entity>
 */
class StarLoader implements Loader, BatchLoader
{
    private const int BATCH_SIZE = 500;

    public function __construct(
        private StarService $service,
        private User $user,
        private ?EntityManager $entityManager = null,
    ) {}

    public function process(Entity $entity, Params $params): void
    {
        if (
            !$entity->hasAttribute(Field::IS_STARRED) ||
            !$this->service->isEnabled($entity->getEntityType())
        ) {
            return;
        }

        $entity->set(Field::IS_STARRED, $this->service->isStarred($entity, $this->user));
    }

    /**
     * @param Entity[] $entityList
     */
    public function processBatch(array $entityList, Params $params): void
    {
        if ($entityList === []) {
            return;
        }

        if ($this->entityManager === null) {
            foreach ($entityList as $entity) {
                $this->process($entity, $params);
            }

            return;
        }

        $rawUserId = $this->user->hasId() ? $this->user->get(Attribute::ID) : null;
        $userId = (is_string($rawUserId) || is_int($rawUserId)) && (string) $rawUserId !== ''
            ? (string) $rawUserId
            : null;

        /** @var array<string, bool> $enabledByType */
        $enabledByType = [];
        /** @var array<string, list<array{Entity, string}>> $grouped */
        $grouped = [];
        /** @var array<string, array<string, string>> $requestedByType */
        $requestedByType = [];

        foreach ($entityList as $entity) {
            if (!$entity->hasAttribute(Field::IS_STARRED)) {
                continue;
            }

            $entityType = $entity->getEntityType();

            if (!array_key_exists($entityType, $enabledByType)) {
                $enabledByType[$entityType] = $this->service->isEnabled($entityType);
            }

            if (!$enabledByType[$entityType]) {
                continue;
            }

            if (!$entity->hasId()) {
                continue;
            }

            $rawId = $entity->get(Attribute::ID);

            if ((!is_string($rawId) && !is_int($rawId)) || (string) $rawId === '') {
                continue;
            }

            if ($userId === null) {
                $entity->set(Field::IS_STARRED, false);

                continue;
            }

            $id = (string) $rawId;
            $idKey = "\0" . $id;

            $grouped[$entityType][] = [$entity, $idKey];

            if (!isset($requestedByType[$entityType][$idKey])) {
                $requestedByType[$entityType][$idKey] = $id;
            }
        }

        if ($grouped === [] || $userId === null) {
            return;
        }

        $queryBuilder = $this->entityManager->getQueryBuilder();
        $queryExecutor = $this->entityManager->getQueryExecutor();

        foreach ($grouped as $entityType => $entities) {
            $requestedIdMap = $requestedByType[$entityType];
            /** @var array<string, true> $starredSet */
            $starredSet = [];

            foreach (array_chunk(array_values($requestedIdMap), self::BATCH_SIZE) as $chunk) {
                /** @var array<string, string> $chunkRequestedMap */
                $chunkRequestedMap = [];
                /** @var array<string, list<string>> $chunkFoldedMap */
                $chunkFoldedMap = [];

                foreach ($chunk as $chunkId) {
                    $chunkRequestedMap["\0" . $chunkId] = $chunkId;
                    $chunkFoldedMap["\0" . mb_strtolower(rtrim($chunkId, ' '), 'UTF-8')][] = $chunkId;
                }

                $query = $queryBuilder
                    ->select()
                    ->from(StarSubscription::ENTITY_TYPE)
                    ->select(['entityId'])
                    ->where([
                        'userId' => $userId,
                        'entityType' => $entityType,
                        'entityId' => $chunk,
                    ])
                    ->build();

                $sth = $queryExecutor->execute($query);

                while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
                    $rawEntityId = $row['entityId'] ?? null;

                    if ((!is_string($rawEntityId) && !is_int($rawEntityId)) || (string) $rawEntityId === '') {
                        continue;
                    }

                    $matchedKey = $this->resolveMatchedEntityKey(
                        (string) $rawEntityId,
                        $chunkRequestedMap,
                        $chunkFoldedMap,
                    );

                    if ($matchedKey !== null) {
                        $starredSet[$matchedKey] = true;
                    }
                }
            }

            foreach ($entities as [$entity, $idKey]) {
                $entity->set(Field::IS_STARRED, isset($starredSet[$idKey]));
            }
        }
    }

    /**
     * @param array<string, string> $requestedIdMap
     * @param array<string, list<string>> $foldedRequestedMap
     */
    private function resolveMatchedEntityKey(
        string $returnedId,
        array $requestedIdMap,
        array $foldedRequestedMap,
    ): ?string {
        $exactKey = "\0" . $returnedId;

        if (isset($requestedIdMap[$exactKey])) {
            return $exactKey;
        }

        $foldedKey = "\0" . mb_strtolower(rtrim($returnedId, ' '), 'UTF-8');
        $candidates = $foldedRequestedMap[$foldedKey] ?? [];

        if (count($candidates) === 1) {
            return "\0" . $candidates[0];
        }

        return null;
    }
}
