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

namespace Espo\Repositories;

use Espo\Core\Name\Field;
use Espo\Core\Repositories\Database;
use Espo\Entities\User as UserEntity;
use Espo\ORM\Entity;
use Espo\Entities\EmailAddress as EmailAddressEntity;
use Espo\Core\Di;

use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;
use PDO;
use stdClass;

/**
 * Not to be used directly. Use utilities from `Espo\Tools\EmailAddress` instead.
 * @internal
 * @extends Database<EmailAddressEntity>
 */
class EmailAddress extends Database implements
    Di\ApplicationStateAware,
    Di\AclManagerAware,
    Di\ConfigAware
{
    use Di\ApplicationStateSetter;
    use Di\AclManagerSetter;
    use Di\ConfigSetter;

    private const LOOKUP_SMALL_MAX_SIZE = 20;
    private const LOOKUP_MAX_SIZE = 50;
    private const int LOOKUP_BUFFER_LIMIT = self::LOOKUP_MAX_SIZE * 2;
    private const int BATCH_SIZE = 500;
    private const int ENTITY_BATCH_SIZE = 200;

    /**
     * @param string[] $addressList
     * @return string[]
     */
    public function getIdListFormAddressList(array $addressList = []): array
    {
        return $this->getIds($addressList);
    }

    /**
     * @deprecated Use `getIdListFormAddressList`.
     * @param string[] $addressList
     * @return string[]
     */
    public function getIds(array $addressList = []): array
    {
        if (empty($addressList)) {
            return [];
        }

        $ids = [];

        $lowerAddressList = [];

        foreach ($addressList as $address) {
            $lowerAddressList[] = trim(strtolower($address));
        }

        $eaCollection = $this
            ->where(['lower' => $lowerAddressList])
            ->find();

        $exist = [];

        foreach ($eaCollection as $ea) {
            $ids[] = $ea->getId();
            $exist[] = $ea->get('lower');
        }

        foreach ($addressList as $address) {
            $address = trim($address);

            if (empty($address) || !filter_var($address, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            if (!in_array(strtolower($address), $exist)) {
                $ea = $this->getNew();

                $ea->set(Field::NAME, $address);

                $this->save($ea);

                $ids[] = $ea->getId();
            }
        }

        return $ids;
    }

    /**
     * @return stdClass[]
     */
    public function getEmailAddressData(Entity $entity): array
    {
        if (!$entity->hasId()) {
            return [];
        }

        $dataList = [];

        $emailAddressList = $this
            ->select([Field::NAME, 'lower', 'invalid', 'optOut', ['ee.primary', 'primary']])
            ->join(
                EmailAddressEntity::RELATION_ENTITY_EMAIL_ADDRESS,
                'ee',
                [
                    'ee.emailAddressId:' => 'id',
                ]
            )
            ->where([
                'ee.entityId' => $entity->getId(),
                'ee.entityType' => $entity->getEntityType(),
                'ee.deleted' => false,
            ])
            ->order('ee.primary', true)
            ->find();

        foreach ($emailAddressList as $emailAddress) {
            $item = (object) [
                'emailAddress' => $emailAddress->get(Field::NAME),
                'lower' => $emailAddress->get('lower'),
                'primary' => $emailAddress->get('primary'),
                'optOut' => $emailAddress->get('optOut'),
                'invalid' => $emailAddress->get('invalid'),
            ];

            $dataList[] = $item;
        }

        return $dataList;
    }

    /**
     * @param string[] $entityIdList
     * @return array<string|int, list<stdClass>>
     */
    public function getEmailAddressDataByEntityIdList(string $entityType, array $entityIdList): array
    {
        if ($entityType === '') {
            return [];
        }

        $uniqueIdMap = [];

        foreach ($entityIdList as $id) {
            $idStr = (string) $id;

            if ($idStr === '') {
                continue;
            }

            $uniqueIdMap["\0" . $idStr] = $idStr;
        }

        if ($uniqueIdMap === []) {
            return [];
        }

        $uniqueIds = array_values($uniqueIdMap);
        /** @var array<string|int, list<stdClass>> $dataMap */
        $dataMap = [];

        foreach (array_chunk($uniqueIds, self::BATCH_SIZE) as $chunk) {
            $query = $this->entityManager
                ->getQueryBuilder()
                ->select()
                ->from(EmailAddressEntity::ENTITY_TYPE, 'emailAddress')
                ->select([
                    Field::NAME,
                    'lower',
                    'invalid',
                    'optOut',
                    ['ee.primary', 'primary'],
                    ['ee.entityId', 'entityId'],
                ])
                ->join(
                    EmailAddressEntity::RELATION_ENTITY_EMAIL_ADDRESS,
                    'ee',
                    [
                        'ee.emailAddressId:' => 'id',
                    ]
                )
                ->where([
                    'ee.entityId' => $chunk,
                    'ee.entityType' => $entityType,
                    'ee.deleted' => false,
                ])
                ->order('ee.primary', true)
                ->build();

            $sth = $this->entityManager->getQueryExecutor()->execute($query);

            while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
                $rowEntityId = $row['entityId'] ?? null;

                if ($rowEntityId === null || $rowEntityId === '') {
                    continue;
                }

                $entityId = (string) $rowEntityId;

                $dataMap[$entityId][] = (object) [
                    'emailAddress' => isset($row[Field::NAME]) ? (string) $row[Field::NAME] : null,
                    'lower' => isset($row['lower']) ? (string) $row['lower'] : null,
                    'primary' => self::normalizeBool($row['primary'] ?? null),
                    'optOut' => self::normalizeBool($row['optOut'] ?? null),
                    'invalid' => self::normalizeBool($row['invalid'] ?? null),
                ];
            }
        }

        return $dataMap;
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

    public function getByAddress(string $address): ?EmailAddressEntity
    {
        /** @var ?EmailAddressEntity */
        return $this->where(['lower' => strtolower($address)])->findOne();
    }

    /**
     * @return Entity[]
     */
    public function getEntityListByAddressId(
        string $emailAddressId,
        ?Entity $exceptionEntity = null,
        ?string $entityType = null,
        bool $onlyName = false
    ): array {

        $entityList = [];

        $where = [
            'emailAddressId' => $emailAddressId,
        ];

        if ($exceptionEntity) {
            $where[] = [
                'OR' => [
                    'entityType!=' => $exceptionEntity->getEntityType(),
                    'entityId!=' => $exceptionEntity->getId(),
                ]
            ];
        }

        if ($entityType) {
            $where[] = [
                'entityType' => $entityType,
            ];
        }

        $itemList = $this->entityManager
            ->getRDBRepository(EmailAddressEntity::RELATION_ENTITY_EMAIL_ADDRESS)
            ->sth()
            ->select(['entityType', 'entityId'])
            ->where($where)
            ->limit(0, self::LOOKUP_MAX_SIZE)
            ->find();

        foreach ($itemList as $item) {
            $itemEntityType = $item->get('entityType');
            $itemEntityId = $item->get('entityId');

            if (!$itemEntityType || !$itemEntityId) {
                continue;
            }

            if (!$this->entityManager->hasRepository($itemEntityType)) {
                continue;
            }

            if ($onlyName) {
                $select = [Attribute::ID, 'name'];

                if ($itemEntityType === UserEntity::ENTITY_TYPE) {
                    $select[] = 'isActive';
                }

                $entity = $this->entityManager
                    ->getRDBRepository($itemEntityType)
                    ->select($select)
                    ->where([Attribute::ID => $itemEntityId])
                    ->findOne();
            } else {
                $entity = $this->entityManager->getEntityById($itemEntityType, $itemEntityId);
            }

            if (!$entity) {
                continue;
            }

            if ($entity instanceof UserEntity && !$entity->isActive()) {
                continue;
            }

            $entityList[] = $entity;
        }

        return $entityList;
    }

    public function getEntityByAddressId(
        string $emailAddressId,
        ?string $entityType = null,
        bool $onlyName = false
    ): ?Entity {

        $where = [
            'emailAddressId' => $emailAddressId,
        ];

        if ($entityType) {
            $where[] = ['entityType' => $entityType];
        }

        $itemList = $this->entityManager
            ->getRDBRepository(EmailAddressEntity::RELATION_ENTITY_EMAIL_ADDRESS)
            ->sth()
            ->select(['entityType', 'entityId'])
            ->where($where)
            ->limit(0, self::LOOKUP_SMALL_MAX_SIZE)
            ->order([
                ['primary', 'DESC'],
                ['LIST:entityType:User,Contact,Lead,Account'],
            ])
            ->find();

        foreach ($itemList as $item) {
            $itemEntityType = $item->get('entityType');
            $itemEntityId = $item->get('entityId');

            if (!$itemEntityType || !$itemEntityId) {
                continue;
            }

            if (!$this->entityManager->hasRepository($itemEntityType)) {
                continue;
            }

            if ($onlyName) {
                $select = ['id', 'name'];

                if ($itemEntityType === UserEntity::ENTITY_TYPE) {
                    $select[] = 'isActive';
                }

                $entity = $this->entityManager
                    ->getRDBRepository($itemEntityType)
                    ->select($select)
                    ->where([Attribute::ID => $itemEntityId])
                    ->findOne();
            } else {
                $entity = $this->entityManager->getEntityById($itemEntityType, $itemEntityId);
            }

            if ($entity) {
                if ($entity instanceof UserEntity) {
                    if (!$entity->isActive()) {
                        continue;
                    }
                }

                return $entity;
            }
        }

        return null;
    }

    /**
     * @param string[] $order
     */
    public function getEntityByAddress(string $address, ?string $entityType = null, ?array $order = null): ?Entity
    {
        $order ??= $this->config->get('emailAddressEntityLookupDefaultOrder') ?? [];

        $selectBuilder = $this->entityManager
            ->getRDBRepository(EmailAddressEntity::RELATION_ENTITY_EMAIL_ADDRESS)
            ->select();

        $selectBuilder
            ->select(['entityType', 'entityId'])
            ->sth()
            ->join(
                EmailAddressEntity::ENTITY_TYPE,
                'ea',
                ['ea.id:' => 'emailAddressId', 'ea.deleted' => false]
            )
            ->where('ea.lower=', strtolower($address))
            ->order([
                ['LIST:entityType:' . implode(',', $order)],
                ['primary', 'DESC'],
            ])
            ->limit(0, self::LOOKUP_MAX_SIZE);

        if ($entityType) {
            $selectBuilder->where('entityType=', $entityType);
        }

        foreach ($selectBuilder->find() as $item) {
            $itemEntityType = $item->get('entityType');
            $itemEntityId = $item->get('entityId');

            if (!$itemEntityType || !$itemEntityId) {
                continue;
            }

            if (!$this->entityManager->hasRepository($itemEntityType)) {
                continue;
            }

            $entity = $this->entityManager->getEntityById($itemEntityType, $itemEntityId);

            if ($entity) {
                if ($entity instanceof UserEntity) {
                    if (!$entity->isActive()) {
                        continue;
                    }
                }

                return $entity;
            }
        }

        return null;
    }

    /**
     * Batch counterpart to `getEntityByAddress()`.
     *
     * @param string[] $addressList
     * @param string[]|null $order
     * @return array<int|string, Entity> Map keyed by lowercased email address.
     */
    public function getEntityMapByAddressList(
        array $addressList,
        ?string $entityType = null,
        ?array $order = null
    ): array {
        $uniqueLowerMap = [];

        foreach ($addressList as $address) {
            if ($address === '') {
                continue;
            }

            $lower = strtolower($address);
            $uniqueLowerMap["\0" . $lower] = $lower;
        }

        if ($uniqueLowerMap === []) {
            return [];
        }

        if ($order === null) {
            $configOrder = $this->config->get('emailAddressEntityLookupDefaultOrder');
            /** @var string[] $order */
            $order = is_array($configOrder) ? $configOrder : [];
        }

        $orderPriority = [];

        foreach (array_values($order) as $index => $orderEntityType) {
            if ($orderEntityType === '') {
                continue;
            }

            if (!array_key_exists($orderEntityType, $orderPriority)) {
                $orderPriority[$orderEntityType] = $index;
            }
        }

        $defaultPriority = count($order);
        $uniqueLowerList = array_values($uniqueLowerMap);

        /** @var array<string, list<array{entityType: string, entityId: string, rank: int, seq: int}>> $candidatesByKey */
        $candidatesByKey = [];
        /** @var array<string, int> $worstRankByKey */
        $worstRankByKey = [];
        $seq = 0;

        foreach (array_chunk($uniqueLowerList, self::BATCH_SIZE) as $chunk) {
            $where = [
                'ea.lower' => $chunk,
                Attribute::DELETED => false,
            ];

            if ($entityType !== null && $entityType !== '') {
                $where['entityType'] = $entityType;
            }

            $query = $this->entityManager
                ->getQueryBuilder()
                ->select()
                ->from(EmailAddressEntity::RELATION_ENTITY_EMAIL_ADDRESS)
                ->select([
                    ['ea.lower', 'lower'],
                    'entityType',
                    'entityId',
                    'primary',
                ])
                ->join(
                    EmailAddressEntity::ENTITY_TYPE,
                    'ea',
                    [
                        'ea.id:' => 'emailAddressId',
                        'ea.deleted' => false,
                    ]
                )
                ->where($where)
                ->build();

            $sth = $this->entityManager->getQueryExecutor()->execute($query);

            while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
                $rowLower = $row['lower'] ?? null;
                $rowEntityType = $row['entityType'] ?? null;
                $rowEntityId = $row['entityId'] ?? null;

                if (
                    !is_scalar($rowLower) ||
                    !is_scalar($rowEntityType) ||
                    !is_scalar($rowEntityId)
                ) {
                    continue;
                }

                $lower = strtolower((string) $rowLower);
                $itemEntityType = (string) $rowEntityType;
                $itemEntityId = (string) $rowEntityId;

                if ($lower === '' || $itemEntityType === '' || $itemEntityId === '') {
                    continue;
                }

                $key = "\0" . $lower;
                $primary = self::normalizeBool($row['primary'] ?? null) ?? false;
                $rank = ($orderPriority[$itemEntityType] ?? $defaultPriority) * 2 + ($primary ? 0 : 1);

                if (isset($worstRankByKey[$key]) && $rank >= $worstRankByKey[$key]) {
                    continue;
                }

                $candidatesByKey[$key][] = [
                    'entityType' => $itemEntityType,
                    'entityId' => $itemEntityId,
                    'rank' => $rank,
                    'seq' => $seq++,
                ];

                if (count($candidatesByKey[$key]) >= self::LOOKUP_BUFFER_LIMIT) {
                    usort($candidatesByKey[$key], self::compareCandidates(...));
                    $trimmed = array_slice($candidatesByKey[$key], 0, self::LOOKUP_MAX_SIZE);
                    $candidatesByKey[$key] = $trimmed;
                    $worstRankByKey[$key] = $trimmed[self::LOOKUP_MAX_SIZE - 1]['rank'];
                }
            }
        }

        if ($candidatesByKey === []) {
            return [];
        }

        /** @var array<string, bool> $hasRepositoryCache */
        $hasRepositoryCache = [];
        /** @var array<string, list<array{entityType: string, entityId: string, rank: int, seq: int}>> $validCandidatesByKey */
        $validCandidatesByKey = [];
        /** @var array<string, array<string, string>> $pass1IdsByType */
        $pass1IdsByType = [];

        foreach ($candidatesByKey as $key => $candidateList) {
            if (count($candidateList) > 1) {
                usort($candidateList, self::compareCandidates(...));

                if (count($candidateList) > self::LOOKUP_MAX_SIZE) {
                    $candidateList = array_slice($candidateList, 0, self::LOOKUP_MAX_SIZE);
                }
            }

            /** @var list<array{entityType: string, entityId: string, rank: int, seq: int}> $validCandidates */
            $validCandidates = [];

            foreach ($candidateList as $candidate) {
                $itemEntityType = $candidate['entityType'];

                if (!array_key_exists($itemEntityType, $hasRepositoryCache)) {
                    $hasRepositoryCache[$itemEntityType] = $this->entityManager->hasRepository($itemEntityType);
                }

                if (!$hasRepositoryCache[$itemEntityType]) {
                    continue;
                }

                $validCandidates[] = $candidate;
            }

            if ($validCandidates === []) {
                continue;
            }

            $validCandidatesByKey[$key] = $validCandidates;

            // Pass 1: hydrate only the highest-priority valid candidate per address.
            $first = $validCandidates[0];
            $pass1IdsByType[$first['entityType']]["\0" . $first['entityId']] = $first['entityId'];
        }

        if ($validCandidatesByKey === []) {
            return [];
        }

        /** @var array<string, array<string, Entity>> $hydratedByType */
        $hydratedByType = [];
        /** @var array<string, array<string, true>> $attemptedByType */
        $attemptedByType = [];

        $this->hydrateEntityIdsByType($pass1IdsByType, $hydratedByType, $attemptedByType);

        /** @var array<int|string, Entity> $result */
        $result = [];
        /** @var list<string> $unresolvedKeys */
        $unresolvedKeys = [];

        foreach ($validCandidatesByKey as $key => $validCandidates) {
            $first = $validCandidates[0];
            $entity = $hydratedByType[$first['entityType']]["\0" . $first['entityId']] ?? null;

            if ($entity !== null && !($entity instanceof UserEntity && !$entity->isActive())) {
                $result[substr($key, 1)] = $entity;

                continue;
            }

            if (count($validCandidates) > 1) {
                $unresolvedKeys[] = $key;
            }
        }

        // Pass 2: only for addresses whose slot-0 candidate was missing or an inactive User.
        if ($unresolvedKeys !== []) {
            /** @var array<string, array<string, string>> $pass2IdsByType */
            $pass2IdsByType = [];

            foreach ($unresolvedKeys as $key) {
                $validCandidates = $validCandidatesByKey[$key];
                $count = count($validCandidates);

                for ($i = 1; $i < $count; $i++) {
                    $candidate = $validCandidates[$i];
                    $itemEntityType = $candidate['entityType'];
                    $itemEntityId = $candidate['entityId'];
                    $idKey = "\0" . $itemEntityId;

                    if (isset($attemptedByType[$itemEntityType][$idKey])) {
                        continue;
                    }

                    $pass2IdsByType[$itemEntityType][$idKey] = $itemEntityId;
                }
            }

            if ($pass2IdsByType !== []) {
                $this->hydrateEntityIdsByType($pass2IdsByType, $hydratedByType, $attemptedByType);
            }

            foreach ($unresolvedKeys as $key) {
                $lower = substr($key, 1);
                $validCandidates = $validCandidatesByKey[$key];
                $count = count($validCandidates);

                for ($i = 1; $i < $count; $i++) {
                    $candidate = $validCandidates[$i];
                    $entity = $hydratedByType[$candidate['entityType']]["\0" . $candidate['entityId']] ?? null;

                    if ($entity === null) {
                        continue;
                    }

                    if ($entity instanceof UserEntity && !$entity->isActive()) {
                        continue;
                    }

                    $result[$lower] = $entity;

                    break;
                }
            }
        }

        return $result;
    }

    /**
     * @param array{entityType: string, entityId: string, rank: int, seq: int} $a
     * @param array{entityType: string, entityId: string, rank: int, seq: int} $b
     */
    private static function compareCandidates(array $a, array $b): int
    {
        return ($a['rank'] <=> $b['rank']) ?: ($a['seq'] <=> $b['seq']);
    }

    /**
     * @param array<string, array<string, string>> $idsByEntityType
     * @param array<string, array<string, Entity>> $hydratedByType
     * @param array<string, array<string, true>> $attemptedByType
     */
    private function hydrateEntityIdsByType(
        array $idsByEntityType,
        array &$hydratedByType,
        array &$attemptedByType
    ): void {
        foreach ($idsByEntityType as $itemEntityType => $idMap) {
            foreach ($idMap as $idKey => $unused) {
                $attemptedByType[$itemEntityType][$idKey] = true;
            }

            $repository = $this->entityManager->getRepository($itemEntityType);

            if ($repository instanceof RDBRepository) {
                foreach (array_chunk(array_values($idMap), self::ENTITY_BATCH_SIZE) as $idChunk) {
                    $collection = $repository
                        ->where([Attribute::ID => $idChunk])
                        ->sth()
                        ->find();

                    foreach ($collection as $entity) {
                        if (!$entity->hasId()) {
                            continue;
                        }

                        $hydratedByType[$itemEntityType]["\0" . $entity->getId()] = $entity;
                    }
                }

                continue;
            }

            foreach ($idMap as $itemEntityId) {
                $entity = $this->entityManager->getEntityById($itemEntityType, $itemEntityId);

                if ($entity !== null) {
                    $hydratedByType[$itemEntityType]["\0" . $itemEntityId] = $entity;
                }
            }
        }
    }

    public function markAddressOptedOut(string $address, bool $isOptedOut = true): void
    {
        $emailAddress = $this->getByAddress($address);

        if (!$emailAddress) {
            return;
        }

        $emailAddress->set('optOut', $isOptedOut);

        $this->save($emailAddress);
    }

    public function markAddressInvalid(string $address, bool $isInvalid = true): void
    {
        $emailAddress = $this->getByAddress($address);

        if (!$emailAddress) {
            return;
        }

        $emailAddress->set('invalid', $isInvalid);

        $this->save($emailAddress);
    }
}
