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

namespace Espo\Core\FieldProcessing\EmailAddress;

use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\Loader as LoaderInterface;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Entities\EmailAddress;
use Espo\ORM\Defs as OrmDefs;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\Repositories\EmailAddress as Repository;
use stdClass;

/**
 * @implements LoaderInterface<Entity>
 * @implements BatchLoader<Entity>
 */
class Loader implements LoaderInterface, BatchLoader
{
    private const int BATCH_SIZE = 500;

    public function __construct(private OrmDefs $ormDefs, private EntityManager $entityManager)
    {}

    public function process(Entity $entity, Params $params): void
    {
        $entityDefs = $this->ormDefs->getEntity($entity->getEntityType());

        if (!$entityDefs->hasField('emailAddress')) {
            return;
        }

        if ($entityDefs->getField('emailAddress')->getType() !== FieldType::EMAIL) {
            return;
        }

        /** @var Repository $repository */
        $repository = $this->entityManager->getRepository(EmailAddress::ENTITY_TYPE);

        $emailAddressData = $repository->getEmailAddressData($entity);

        $entity->set('emailAddressData', $emailAddressData);
        $entity->setFetched('emailAddressData', $emailAddressData);
    }

    /**
     * @param Entity[] $entityList
     */
    public function processBatch(array $entityList, Params $params): void
    {
        if ($entityList === []) {
            return;
        }

        /** @var array<string, bool> $eligibleByType */
        $eligibleByType = [];
        /** @var array<string, list<Entity>> $grouped */
        $grouped = [];

        foreach ($entityList as $entity) {
            $entityType = $entity->getEntityType();

            if (!array_key_exists($entityType, $eligibleByType)) {
                $eligibleByType[$entityType] = $this->hasEmailAddressField($entityType);
            }

            if (!$eligibleByType[$entityType]) {
                continue;
            }

            $grouped[$entityType][] = $entity;
        }

        if ($grouped === []) {
            return;
        }

        $repository = $this->entityManager->getRepository(EmailAddress::ENTITY_TYPE);

        if (!$repository instanceof Repository) {
            foreach ($grouped as $entities) {
                foreach ($entities as $entity) {
                    $this->process($entity, $params);
                }
            }

            return;
        }

        foreach ($grouped as $entityType => $entities) {
            /** @var list<array{Entity, string}> $validEntities */
            $validEntities = [];
            /** @var array<string, string> $requestedIdMap */
            $requestedIdMap = [];

            foreach ($entities as $entity) {
                if (!$entity->hasId()) {
                    $entity->set('emailAddressData', []);
                    $entity->setFetched('emailAddressData', []);

                    continue;
                }

                $rawId = $entity->get(Attribute::ID);

                if ((!is_string($rawId) && !is_int($rawId)) || (string) $rawId === '') {
                    continue;
                }

                $id = (string) $rawId;
                $idKey = "\0" . $id;

                $validEntities[] = [$entity, $idKey];

                if (!isset($requestedIdMap[$idKey])) {
                    $requestedIdMap[$idKey] = $id;
                }
            }

            if ($requestedIdMap === []) {
                continue;
            }

            /** @var array<string, list<stdClass>> $dataByKey */
            $dataByKey = [];

            foreach (array_chunk(array_values($requestedIdMap), self::BATCH_SIZE) as $chunk) {
                /** @var array<string, string> $chunkRequestedMap */
                $chunkRequestedMap = [];
                /** @var array<string, list<string>> $chunkFoldedMap */
                $chunkFoldedMap = [];

                foreach ($chunk as $chunkId) {
                    $chunkRequestedMap["\0" . $chunkId] = $chunkId;
                    $chunkFoldedMap["\0" . mb_strtolower(rtrim($chunkId, ' '), 'UTF-8')][] = $chunkId;
                }

                $chunkDataMap = $repository->getEmailAddressDataByEntityIdList($entityType, $chunk);

                foreach ($chunkDataMap as $returnedId => $items) {
                    $returnedIdStr = (string) $returnedId;

                    if ($returnedIdStr === '') {
                        continue;
                    }

                    $matchedKey = $this->resolveMatchedEntityKey(
                        $returnedIdStr,
                        $chunkRequestedMap,
                        $chunkFoldedMap,
                    );

                    if ($matchedKey === null) {
                        continue;
                    }

                    foreach ($items as $item) {
                        $dataByKey[$matchedKey][] = $item;
                    }
                }
            }

            foreach ($validEntities as [$entity, $idKey]) {
                $items = $dataByKey[$idKey] ?? [];
                $cloned = [];

                foreach ($items as $item) {
                    $cloned[] = clone $item;
                }

                $entity->set('emailAddressData', $cloned);
                $entity->setFetched('emailAddressData', $cloned);
            }
        }
    }

    private function hasEmailAddressField(string $entityType): bool
    {
        if (!$this->ormDefs->hasEntity($entityType)) {
            return false;
        }

        $entityDefs = $this->ormDefs->getEntity($entityType);

        if (!$entityDefs->hasField('emailAddress')) {
            return false;
        }

        return $entityDefs->getField('emailAddress')->getType() === FieldType::EMAIL;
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
