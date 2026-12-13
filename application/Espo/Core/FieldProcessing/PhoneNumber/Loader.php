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

namespace Espo\Core\FieldProcessing\PhoneNumber;

use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\Loader as LoaderInterface;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Entities\PhoneNumber;
use Espo\ORM\Defs as OrmDefs;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\Repositories\PhoneNumber as Repository;
use PDO;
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

        if (!$entityDefs->hasField('phoneNumber')) {
            return;
        }

        if ($entityDefs->getField('phoneNumber')->getType() !== FieldType::PHONE) {
            return;
        }

        /** @var Repository $repository */
        $repository = $this->entityManager->getRepository(PhoneNumber::ENTITY_TYPE);

        $phoneNumberData = $repository->getPhoneNumberData($entity);

        $entity->set('phoneNumberData', $phoneNumberData);
        $entity->setFetched('phoneNumberData', $phoneNumberData);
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
                $eligibleByType[$entityType] = $this->hasPhoneNumberField($entityType);
            }

            if (!$eligibleByType[$entityType]) {
                continue;
            }

            $grouped[$entityType][] = $entity;
        }

        if ($grouped === []) {
            return;
        }

        $repository = $this->entityManager->getRepository(PhoneNumber::ENTITY_TYPE);

        if (!$repository instanceof Repository) {
            foreach ($grouped as $entities) {
                foreach ($entities as $entity) {
                    $this->process($entity, $params);
                }
            }

            return;
        }

        $queryBuilder = $this->entityManager->getQueryBuilder();
        $queryExecutor = $this->entityManager->getQueryExecutor();

        foreach ($grouped as $entityType => $entities) {
            /** @var list<array{Entity, string}> $validEntities */
            $validEntities = [];
            /** @var array<string, string> $requestedIdMap */
            $requestedIdMap = [];

            foreach ($entities as $entity) {
                if (!$entity->hasId()) {
                    $entity->set('phoneNumberData', []);
                    $entity->setFetched('phoneNumberData', []);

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

                $query = $queryBuilder
                    ->select()
                    ->from(PhoneNumber::ENTITY_TYPE, 'phoneNumber')
                    ->select([
                        Field::NAME,
                        'type',
                        'invalid',
                        'optOut',
                        ['en.primary', 'primary'],
                        ['en.entityId', 'entityId'],
                    ])
                    ->join(
                        PhoneNumber::RELATION_ENTITY_PHONE_NUMBER,
                        'en',
                        [
                            'en.phoneNumberId:' => 'id',
                        ]
                    )
                    ->where([
                        'en.entityId' => $chunk,
                        'en.entityType' => $entityType,
                        'en.deleted' => false,
                    ])
                    ->order('en.primary', true)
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

                    if ($matchedKey === null) {
                        continue;
                    }

                    $rawName = $row[Field::NAME] ?? null;
                    $rawType = $row['type'] ?? null;

                    $dataByKey[$matchedKey][] = (object) [
                        'phoneNumber' => is_scalar($rawName) ? (string) $rawName : null,
                        'type' => is_scalar($rawType) ? (string) $rawType : null,
                        'primary' => self::normalizeBool($row['primary'] ?? null),
                        'optOut' => self::normalizeBool($row['optOut'] ?? null),
                        'invalid' => self::normalizeBool($row['invalid'] ?? null),
                    ];
                }
            }

            foreach ($validEntities as [$entity, $idKey]) {
                $items = $dataByKey[$idKey] ?? [];
                $cloned = [];

                foreach ($items as $item) {
                    $cloned[] = clone $item;
                }

                $entity->set('phoneNumberData', $cloned);
                $entity->setFetched('phoneNumberData', $cloned);
            }
        }
    }

    private function hasPhoneNumberField(string $entityType): bool
    {
        if (!$this->ormDefs->hasEntity($entityType)) {
            return false;
        }

        $entityDefs = $this->ormDefs->getEntity($entityType);

        if (!$entityDefs->hasField('phoneNumber')) {
            return false;
        }

        return $entityDefs->getField('phoneNumber')->getType() === FieldType::PHONE;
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

    private static function normalizeBool(mixed $value): ?bool
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value !== 0;
        }

        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 't'], true);
        }

        return (bool) $value;
    }
}
