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
use Espo\Entities\Autofollow;
use Espo\ORM\Defs\Params\FieldParam;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\EntityFactory;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\Repository;
use Espo\Core\Utils\Json;
use Espo\Core\Utils\ObjectUtil;

use Espo\Entities\Preferences as PreferencesEntity;
use Espo\Entities\User;

use JsonException;
use PDO;
use RuntimeException;
use stdClass;

use Espo\Core\Di;

/**
 * @implements Repository<PreferencesEntity>
 */
class Preferences implements Repository,

    Di\MetadataAware,
    Di\ConfigAware,
    Di\EntityManagerAware
{
    use Di\MetadataSetter;
    use Di\ConfigSetter;
    use Di\EntityManagerSetter;

    private const int BATCH_SIZE = 500;

    /**
     * @var EntityFactory
     */
    protected $entityFactory;

    public function __construct(
        EntityManager $entityManager,
        EntityFactory $entityFactory
    ) {
        $this->entityFactory = $entityFactory;
        $this->entityManager = $entityManager;
    }

    /**
     * @var string[]
     */
    protected $defaultAttributeListFromSettings = [
        'decimalMark',
        'thousandSeparator',
        'exportDelimiter',
        'followCreatedEntities',
    ];

    /**
     * @var array<string, array<string, mixed>>
     */
    private $data = [];

    public function getNew(): Entity
    {
        /** @var PreferencesEntity */
        return $this->entityFactory->create(PreferencesEntity::ENTITY_TYPE);
    }

    public function getById(string $id): ?Entity
    {
        /** @var PreferencesEntity $entity */
        $entity = $this->entityFactory->create(PreferencesEntity::ENTITY_TYPE);

        $entity->set('id', $id);

        if (!isset($this->data[$id])) {
            $this->loadData($id);
        }

        $entity->set($this->cloneDataArray($this->data[$id]));
        $entity->set(Attribute::ID, $id);

        $this->fetchAutoFollowEntityTypeList($entity);

        $entity->setAsFetched();

        return $entity;
    }

    /**
     * Loads the Preferences entity directly via a locking SELECT ... FOR UPDATE,
     * bypassing any cached snapshot so nested transactions see the latest committed row.
     *
     * @internal
     */
    public function getByIdForUpdate(string $id): ?PreferencesEntity
    {
        /** @var PreferencesEntity $entity */
        $entity = $this->entityFactory->create(PreferencesEntity::ENTITY_TYPE);

        $entity->set('id', $id);

        $this->loadDataInternal($id, true);

        $entity->set($this->cloneDataArray($this->data[$id]));
        $entity->set(Attribute::ID, $id);

        $this->fetchAutoFollowEntityTypeList($entity);

        $entity->setAsFetched();

        return $entity;
    }

    /**
     * Batch-load preferences entities by a list of user IDs.
     *
     * @param string[] $idList
     * @return array<string, PreferencesEntity>
     */
    public function getByIdList(array $idList): array
    {
        $uniqueIdList = $this->normalizeIdList($idList);

        if ($uniqueIdList === []) {
            return [];
        }

        $uncachedIdList = [];

        foreach ($uniqueIdList as $id) {
            if (!isset($this->data[$id])) {
                $uncachedIdList[] = $id;
            }
        }

        if ($uncachedIdList !== []) {
            $this->loadDataByIdList($uncachedIdList);
        }

        $autoFollowMap = $this->fetchAutoFollowEntityTypeListMap($uniqueIdList);

        $entityMap = [];

        foreach ($uniqueIdList as $id) {
            /** @var PreferencesEntity $entity */
            $entity = $this->entityFactory->create(PreferencesEntity::ENTITY_TYPE);

            $entity->set($this->cloneDataArray($this->data[$id]));
            $entity->set(Attribute::ID, $id);

            $autoFollowEntityTypeList = $autoFollowMap[$id] ?? [];

            $this->data[$id]['autoFollowEntityTypeList'] = $autoFollowEntityTypeList;
            $entity->set('autoFollowEntityTypeList', $autoFollowEntityTypeList);

            $entity->setAsFetched();

            $entityMap[$id] = $entity;
        }

        return $entityMap;
    }

    /**
     * @param array<mixed> $idList
     * @return string[]
     */
    private function normalizeIdList(array $idList): array
    {
        $uniqueIdList = [];
        $seenMap = [];

        foreach ($idList as $id) {
            if (!is_string($id) || $id === '') {
                continue;
            }

            $key = "\0" . $id;

            if (isset($seenMap[$key])) {
                continue;
            }

            $seenMap[$key] = true;
            $uniqueIdList[] = $id;
        }

        return $uniqueIdList;
    }

    /**
     * @deprecated Use `getById`.
     * @todo Remove in v11.0.
     */
    public function get(?string $id = null): ?Entity
    {
        if ($id === null) {
            return $this->getNew();
        }

        return $this->getById($id);
    }

    protected function loadData(string $id): void
    {
        $this->loadDataInternal($id, false);
    }

    private function loadDataInternal(string $id, bool $forUpdate): void
    {
        $data = null;

        $selectBuilder = $this->entityManager->getQueryBuilder()
            ->select()
            ->from(PreferencesEntity::ENTITY_TYPE)
            ->select([Attribute::ID, 'data'])
            ->where([
                Attribute::ID => $id,
            ])
            ->limit(0, 1);

        if ($forUpdate) {
            $selectBuilder->forUpdate();
        }

        $select = $selectBuilder->build();

        $sth = $this->entityManager->getQueryExecutor()->execute($select);

        while ($row = $sth->fetch()) {
            $rawData = $row['data'] ?? null;

            if (is_string($rawData) && $rawData !== '') {
                try {
                    $decoded = Json::decode($rawData);

                    if ($decoded instanceof stdClass) {
                        $data = $decoded;
                    }
                } catch (JsonException) {
                    $data = null;
                }
            }

            break;
        }

        if ($data) {
            $loaded = get_object_vars($data);
            unset($loaded[Attribute::ID]);

            $this->data[$id] = $loaded;

            return;
        }

        $this->data[$id] = $this->cloneDataArray($this->buildDefaultData());
    }

    /**
     * @param string[] $idList
     */
    private function loadDataByIdList(array $idList): void
    {
        foreach (array_chunk($idList, self::BATCH_SIZE) as $chunk) {
            [$requestedIdSet, $lowerToRequestedIds] = $this->buildRequestedIdLookup($chunk);

            $select = $this->entityManager->getQueryBuilder()
                ->select()
                ->from(PreferencesEntity::ENTITY_TYPE)
                ->select([Attribute::ID, 'data'])
                ->where([
                    Attribute::ID => $chunk,
                ])
                ->build();

            $sth = $this->entityManager->getQueryExecutor()->execute($select);

            while ($row = $sth->fetch(PDO::FETCH_ASSOC)) {
                if (!is_array($row)) {
                    continue;
                }

                $rowId = (string) ($row[Attribute::ID] ?? '');

                if ($rowId === '') {
                    continue;
                }

                $rawData = $row['data'] ?? null;

                if (!is_string($rawData) || $rawData === '') {
                    continue;
                }

                try {
                    $data = Json::decode($rawData);
                } catch (JsonException) {
                    continue;
                }

                if ($data instanceof stdClass) {
                    $targetIds = $this->resolveRequestedIds(
                        $rowId,
                        $requestedIdSet,
                        $lowerToRequestedIds,
                    );
                    $parsedData = get_object_vars($data);
                    unset($parsedData[Attribute::ID]);

                    foreach ($targetIds as $index => $targetId) {
                        $this->data[$targetId] = $index === 0
                            ? $parsedData
                            : $this->cloneDataArray($parsedData);
                    }
                }
            }
        }

        $defaults = null;

        foreach ($idList as $id) {
            if (isset($this->data[$id])) {
                continue;
            }

            if ($defaults === null) {
                $defaults = $this->buildDefaultData();
            }

            $this->data[$id] = $this->cloneDataArray($defaults);
        }
    }

    /**
     * @param string[] $idList
     * @return array{array<string, true>, array<string, list<string>>}
     */
    private function buildRequestedIdLookup(array $idList): array
    {
        $requestedIdSet = [];
        $lowerToRequestedIds = [];

        foreach ($idList as $id) {
            $requestedIdSet["\0" . $id] = true;
            $lowerToRequestedIds["\0" . mb_strtolower($id, 'UTF-8')][] = $id;
        }

        return [$requestedIdSet, $lowerToRequestedIds];
    }

    /**
     * @param array<string, true> $requestedIdSet
     * @param array<string, list<string>> $lowerToRequestedIds
     * @return list<string>
     */
    private function resolveRequestedIds(
        string $rowId,
        array $requestedIdSet,
        array $lowerToRequestedIds,
    ): array {
        if (isset($requestedIdSet["\0" . $rowId])) {
            return [$rowId];
        }

        return $lowerToRequestedIds["\0" . mb_strtolower($rowId, 'UTF-8')] ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDefaultData(): array
    {
        /** @var array<string, array<string, mixed>> $fields */
        $fields = $this->metadata->get('entityDefs.Preferences.fields') ?? [];

        $defaults = [];

        $dashboardLayout = $this->config->get('dashboardLayout');
        $dashletsOptions = null;

        if (!$dashboardLayout) {
            $dashboardLayout = $this->metadata->get('app.defaultDashboardLayouts.Standard');
            $dashletsOptions = $this->metadata->get('app.defaultDashboardOptions.Standard');
        }

        if ($dashletsOptions === null) {
            $dashletsOptions = $this->config->get('dashletsOptions', (object) []);
        }

        $defaults['dashboardLayout'] = $dashboardLayout;
        $defaults['dashletsOptions'] = $dashletsOptions;

        foreach ($fields as $field => $d) {
            if (array_key_exists('default', $d)) {
                $defaults[$field] = $d['default'];
            }
        }

        foreach ($this->defaultAttributeListFromSettings as $attr) {
            $defaults[$attr] = $this->config->get($attr);
        }

        return $defaults;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function cloneDataArray(array $data): array
    {
        $cloned = [];

        foreach ($data as $key => $value) {
            $cloned[$key] = $this->cloneDataValue($value);
        }

        return $cloned;
    }

    private function cloneDataValue(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            return ObjectUtil::clone($value);
        }

        if (is_array($value)) {
            $cloned = [];

            foreach ($value as $k => $v) {
                $cloned[$k] = $this->cloneDataValue($v);
            }

            return $cloned;
        }

        if (is_object($value)) {
            return clone $value;
        }

        return $value;
    }

    /**
     * @param string[] $idList
     * @return array<string, list<string>>
     */
    private function fetchAutoFollowEntityTypeListMap(array $idList): array
    {
        $map = [];

        foreach (array_chunk($idList, self::BATCH_SIZE) as $chunk) {
            [$requestedIdSet, $lowerToRequestedIds] = $this->buildRequestedIdLookup($chunk);

            $select = $this->entityManager->getQueryBuilder()
                ->select()
                ->from(Autofollow::ENTITY_TYPE)
                ->select(['userId', 'entityType'])
                ->where([
                    'userId' => $chunk,
                    Attribute::DELETED => false,
                ])
                ->build();

            $sth = $this->entityManager->getQueryExecutor()->execute($select);

            while ($row = $sth->fetch(PDO::FETCH_ASSOC)) {
                if (!is_array($row)) {
                    continue;
                }

                $userId = (string) ($row['userId'] ?? '');
                $entityType = $row['entityType'] ?? null;

                if ($userId === '' || !is_string($entityType)) {
                    continue;
                }

                foreach ($this->resolveRequestedIds($userId, $requestedIdSet, $lowerToRequestedIds) as $targetId) {
                    $map[$targetId][] = $entityType;
                }
            }
        }

        return $map;
    }

    protected function fetchAutoFollowEntityTypeList(PreferencesEntity $entity): void
    {
        $id = $entity->getId();

        $autoFollowEntityTypeList = [];

        $autofollowList = $this->entityManager
            ->getRDBRepository(Autofollow::ENTITY_TYPE)
            ->select(['entityType'])
            ->where([
                'userId' => $id,
            ])
            ->find();

        foreach ($autofollowList as $autofollow) {
            $autoFollowEntityTypeList[] = $autofollow->get('entityType');
        }

        $this->data[$id]['autoFollowEntityTypeList'] = $autoFollowEntityTypeList;

        $entity->set('autoFollowEntityTypeList', $autoFollowEntityTypeList);
    }

    protected function storeAutoFollowEntityTypeList(Entity $entity): void
    {
        $id = $entity->getId();

        if (!$entity->isAttributeChanged('autoFollowEntityTypeList')) {
            return;
        }

        $entityTypeList = $entity->get('autoFollowEntityTypeList') ?? [];

        if (!is_array($entityTypeList)) {
            $entityTypeList = [];
        }

        $delete = $this->entityManager
            ->getQueryBuilder()
            ->delete()
            ->from(Autofollow::ENTITY_TYPE)
            ->where([
                'userId' => $id,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($delete);

        $entityTypeList = array_values(array_unique(array_filter(
            $entityTypeList,
            fn ($item): bool => is_string($item) && (bool) $this->metadata->get(['scopes', $item, 'stream'])
        )));

        foreach ($entityTypeList as $entityType) {
            $this->entityManager->createEntity(Autofollow::ENTITY_TYPE, [
                'userId' => $id,
                'entityType' => $entityType,
            ]);
        }

        $this->data[$id]['autoFollowEntityTypeList'] = $entityTypeList;
        $entity->set('autoFollowEntityTypeList', $entityTypeList);
    }

    /**
     * @internal
     */
    public function clearCache(string $id): void
    {
        unset($this->data[$id]);
    }

    public function save(Entity $entity, array $options = []): void
    {
        if (!$entity->hasId()) {
            throw new RuntimeException("ID is not set.");
        }

        $id = $entity->getId();
        $transactionManager = $this->entityManager->getTransactionManager();

        $valueMap = get_object_vars($entity->getValueMap());

        $fields = $this->metadata->get('entityDefs.Preferences.fields');

        $data = [];

        foreach ($valueMap as $field => $value) {
            if (
                $field === Attribute::ID ||
                $field === 'data' ||
                $field === Field::NAME ||
                !empty($fields[$field][FieldParam::NOT_STORABLE])
            ) {
                continue;
            }

            $data[$field] = $value;
        }

        $dataString = Json::encode($data, \JSON_PRETTY_PRINT);

        $insert = $this->entityManager->getQueryBuilder()
            ->insert()
            ->into(PreferencesEntity::ENTITY_TYPE)
            ->columns([Attribute::ID, 'data'])
            ->values([
                Attribute::ID => $id,
                'data' => $dataString,
            ])
            ->updateSet([
                'data' => $dataString,
            ])
            ->build();

        $transactionManager->run(function () use ($entity, $id, $valueMap, $insert, $transactionManager): void {
            $transactionManager->addAfterRollbackCallback(
                function () use ($id): void {
                    $this->clearCache($id);
                }
            );

            $this->entityManager->getQueryExecutor()->execute($insert);

            $this->data[$id] = $this->cloneDataArray($valueMap);

            if ($entity->isAttributeChanged('autoFollowEntityTypeList')) {
                /** @var User|null $user */
                $user = $this->entityManager->getEntityById(User::ENTITY_TYPE, $id);

                if ($user && !$user->isPortal()) {
                    $this->storeAutoFollowEntityTypeList($entity);
                }
            }
        });
    }

    public function deleteFromDb(string $id): void
    {
        $delete = $this->entityManager->getQueryBuilder()
            ->delete()
            ->from(PreferencesEntity::ENTITY_TYPE)
            ->where([
                'id' => $id,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($delete);
    }

    public function remove(Entity $entity, array $options = []): void
    {
        if (!$entity->hasId()) {
            throw new RuntimeException("ID is not set.");
        }

        $id = $entity->getId();
        $transactionManager = $this->entityManager->getTransactionManager();

        if ($transactionManager->isStarted()) {
            $transactionManager->addAfterRollbackCallback(
                function () use ($id): void {
                    $this->clearCache($id);
                }
            );
        }

        $this->deleteFromDb($id);

        if (isset($this->data[$id])) {
            unset($this->data[$id]);
        }
    }

    public function resetToDefaults(string $userId): ?stdClass
    {
        $transactionManager = $this->entityManager->getTransactionManager();

        if ($transactionManager->isStarted()) {
            $transactionManager->addAfterRollbackCallback(
                function () use ($userId): void {
                    $this->clearCache($userId);
                }
            );
        }

        $this->deleteFromDb($userId);

        if (isset($this->data[$userId])) {
            unset($this->data[$userId]);
        }

        $entity = $this->getById($userId);

        if ($entity) {
            return $entity->getValueMap();
        }

        return null;
    }
}
