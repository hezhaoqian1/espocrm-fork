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
use Espo\Core\Acl\Table;
use Espo\Core\FieldProcessing\LinkMultiple\ListLoader as LinkMultipleListLoader;
use Espo\Core\FieldProcessing\LinkParent\Loader as LinkParentLoader;
use Espo\Core\FieldProcessing\LinkParent\TargetLoader;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\ActionHistory\Action;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\Util;
use Espo\Entities\ActionHistoryRecord;
use Espo\Entities\Email;
use Espo\Entities\User;
use Espo\ORM\Collection;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;

class Service
{
    private const int MIN_BATCH_SIZE = 50;
    private const int MAX_BATCH_SIZE = 1000;
    private const int ITERATION_LIMIT = 20;
    private const int TARGET_CHUNK_SIZE = 500;

    public function __construct(
        private Metadata $metadata,
        private EntityManager $entityManager,
        private User $user,
        private ListLoadProcessor $listLoadProcessor,
        private Acl $acl,
        private ?Config $config = null,
    ) {}

    /**
     * @return RecordCollection<ActionHistoryRecord>
     */
    public function getLastViewed(?int $maxSize, ?int $offset): RecordCollection
    {
        $maxSize = max(0, $maxSize ?? 0);
        $offset = max(0, $offset ?? 0);

        $scopes = $this->metadata->get('scopes');

        if (!is_array($scopes)) {
            $scopes = [];
        }

        /** @var list<string> $targetTypeList */
        $targetTypeList = [];

        foreach ($scopes as $item => $defs) {
            if (!is_string($item) || $item === '' || !is_array($defs)) {
                continue;
            }

            if (empty($defs['object']) && empty($defs['lastViewed'])) {
                continue;
            }

            if (!$this->acl->tryCheck($item, Table::ACTION_READ)) {
                continue;
            }

            if (
                !$this->entityManager->hasRepository($item) ||
                !$this->entityManager->getRepository($item) instanceof RDBRepository
            ) {
                continue;
            }

            $targetTypeList[] = $item;
        }

        if ($targetTypeList === []) {
            /** @var Collection<ActionHistoryRecord> $empty */
            $empty = $this->entityManager->getCollectionFactory()->create(ActionHistoryRecord::ENTITY_TYPE);

            return RecordCollection::createNoCount($empty, $maxSize);
        }

        $dbOffset = 0;
        $skipped = 0;
        $hitIterationLimit = false;
        /** @var list<array{ActionHistoryRecord, Entity}> $visiblePairs */
        $visiblePairs = [];
        /** @var array<string, bool> $canReadNameCache */
        $canReadNameCache = [];

        for ($i = 0; $i < self::ITERATION_LIMIT; $i++) {
            $remainingNeeded = ($offset - $skipped) + ($maxSize + 1 - count($visiblePairs));
            $batchSize = max(self::MIN_BATCH_SIZE, min(self::MAX_BATCH_SIZE, $remainingNeeded));
            $isLastIteration = $i === self::ITERATION_LIMIT - 1;
            $queryLimit = $isLastIteration ? $batchSize + 1 : $batchSize;

            $batch = $this->entityManager
                ->getRDBRepositoryByClass(ActionHistoryRecord::class)
                ->where([
                    'userId' => $this->user->getId(),
                    'action' => [Action::READ, Action::CREATE],
                    'targetType' => $targetTypeList,
                ])
                ->order('MAX:' . Field::CREATED_AT, 'DESC')
                ->order('MAX:number', 'DESC')
                ->select([
                    'targetId',
                    'targetType',
                    'MAX:number',
                    ['MAX:createdAt', Field::CREATED_AT],
                ])
                ->group(['targetId', 'targetType'])
                ->limit($dbOffset, $queryLimit)
                ->find();

            /** @var list<ActionHistoryRecord> $rows */
            $rows = array_values(iterator_to_array($batch));

            if ($rows === []) {
                break;
            }

            $hasMoreAfterLastBatch = $isLastIteration && count($rows) > $batchSize;

            if ($hasMoreAfterLastBatch) {
                $rows = array_slice($rows, 0, $batchSize);
            }

            $dbOffset += count($rows);
            $loadedTargets = $this->loadTargetEntitiesForBatch($rows);

            foreach ($rows as $entity) {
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

                $target = $loadedTargets[$targetType]['k:' . $targetId] ?? null;

                if ($target === null || !$this->acl->tryCheck($target, Table::ACTION_READ)) {
                    continue;
                }

                if ($skipped < $offset) {
                    $skipped++;

                    continue;
                }

                $visiblePairs[] = [$entity, $target];

                if (count($visiblePairs) > $maxSize) {
                    break 2;
                }
            }

            if ($hasMoreAfterLastBatch) {
                $hitIterationLimit = true;

                break;
            }

            if (count($rows) < $batchSize) {
                break;
            }
        }

        $hasCustomLoaders = $this->hasCustomListLoaders();

        /** @var list<ActionHistoryRecord> $visibleList */
        $visibleList = [];

        foreach ($visiblePairs as $idx => [$entity, $target]) {
            $visibleList[] = $entity;

            if ($idx >= $maxSize) {
                continue;
            }

            if ($hasCustomLoaders) {
                $this->listLoadProcessor->process($entity);
            }

            $targetType = $entity->get('targetType');

            if (is_string($targetType) && $targetType !== '') {
                if (!array_key_exists($targetType, $canReadNameCache)) {
                    $canReadNameCache[$targetType] = $this->canReadEntityName($targetType);
                }

                if ($canReadNameCache[$targetType]) {
                    if (!$hasCustomLoaders || !$entity->has('targetName')) {
                        $targetName = $target->get(Field::NAME);

                        if ($targetName !== null && $targetName !== '') {
                            $entity->set('targetName', $targetName);
                        }
                    }
                } else {
                    $entity->clear('targetName');
                }
            }

            $entity->set('id', Util::generateId());
        }

        /** @var EntityCollection<ActionHistoryRecord> $resultCollection */
        $resultCollection = new EntityCollection($visibleList, ActionHistoryRecord::ENTITY_TYPE);

        if ($hitIterationLimit && count($visibleList) > 0 && count($visibleList) <= $maxSize) {
            return RecordCollection::create($resultCollection, RecordCollection::TOTAL_HAS_MORE);
        }

        return RecordCollection::createNoCount($resultCollection, $maxSize);
    }

    private function hasCustomListLoaders(): bool
    {
        $builtinLoaders = [
            TargetLoader::class,
            LinkParentLoader::class,
            LinkMultipleListLoader::class,
        ];

        foreach ([
            $this->metadata->get(['app', 'fieldProcessing', 'listLoaderClassNameList']),
            $this->metadata->get(['recordDefs', ActionHistoryRecord::ENTITY_TYPE, 'listLoaderClassNameList']),
        ] as $loaderList) {
            if (!is_array($loaderList)) {
                continue;
            }

            foreach ($loaderList as $loader) {
                if (is_string($loader) && $loader !== '' && !in_array($loader, $builtinLoaders, true)) {
                    return true;
                }
            }
        }

        $defs = $this->entityManager->getDefs();

        if ($defs->hasEntity(ActionHistoryRecord::ENTITY_TYPE)) {
            foreach ($defs->getEntity(ActionHistoryRecord::ENTITY_TYPE)->getFieldList() as $fieldDefs) {
                $loader = $fieldDefs->getParam('loaderClassName');

                if (is_string($loader) && $loader !== '' && !in_array($loader, $builtinLoaders, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<ActionHistoryRecord> $rows
     * @return array<string, array<string, Entity>>
     */
    private function loadTargetEntitiesForBatch(array $rows): array
    {
        /** @var array<string, array<string, true>> $idSetsByType */
        $idSetsByType = [];
        /** @var array<string, list<string>> $idsByType */
        $idsByType = [];

        foreach ($rows as $row) {
            $targetType = $row->get('targetType');
            $targetId = $row->get('targetId');

            if (
                !is_string($targetType) ||
                $targetType === '' ||
                !is_string($targetId) ||
                $targetId === ''
            ) {
                continue;
            }

            $idKey = 'k:' . $targetId;

            if (!isset($idSetsByType[$targetType][$idKey])) {
                $idSetsByType[$targetType][$idKey] = true;
                $idsByType[$targetType][] = $targetId;
            }
        }

        /** @var array<string, array<string, Entity>> $loaded */
        $loaded = [];

        foreach ($idsByType as $entityType => $ids) {
            if (
                !$this->entityManager->hasRepository($entityType) ||
                !$this->entityManager->getRepository($entityType) instanceof RDBRepository
            ) {
                continue;
            }

            $repository = $this->entityManager->getRDBRepository($entityType);

            foreach (array_chunk($ids, self::TARGET_CHUNK_SIZE) as $chunk) {
                $collection = $repository
                    ->where([Attribute::ID => $chunk])
                    ->find();

                foreach ($collection as $entity) {
                    $loaded[$entityType]['k:' . $entity->getId()] = $entity;
                }
            }
        }

        return $loaded;
    }

    private function canReadEntityName(string $scope): bool
    {
        $forbiddenFields = $this->acl->getScopeForbiddenFieldList($scope, Table::ACTION_READ);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList($scope, Table::ACTION_READ);
        $forbiddenLinks = $this->acl->getScopeForbiddenLinkList($scope, Table::ACTION_READ);

        if (
            !$this->acl->checkField($scope, Field::NAME, Table::ACTION_READ) ||
            in_array(Field::NAME, $forbiddenFields, true) ||
            in_array(Field::NAME, $forbiddenAttrs, true)
        ) {
            return false;
        }

        if ($scope === Email::ENTITY_TYPE) {
            if (
                !$this->acl->checkField(Email::ENTITY_TYPE, 'subject', Table::ACTION_READ) ||
                in_array('subject', $forbiddenFields, true) ||
                in_array('subject', $forbiddenAttrs, true)
            ) {
                return false;
            }
        }

        if (
            $this->metadata->get(['entityDefs', $scope, 'fields', Field::NAME, 'type']) === 'personName' ||
            in_array($scope, [User::ENTITY_TYPE, 'Lead', 'Contact', 'Target'], true)
        ) {
            $requiredParts = ['firstName', 'lastName'];
            $personNameFormat = $this->config?->get('personNameFormat');

            if (!in_array($personNameFormat, ['firstLast', 'lastFirst'], true)) {
                $requiredParts[] = 'middleName';
            }

            foreach ($requiredParts as $part) {
                if (
                    !$this->acl->checkField($scope, $part, Table::ACTION_READ) ||
                    in_array($part, $forbiddenFields, true) ||
                    in_array($part, $forbiddenAttrs, true)
                ) {
                    return false;
                }
            }
        }

        /** @var array<string, true> $dependees */
        $dependees = [];
        $metaDependees = $this->metadata->get(['entityDefs', $scope, 'fields', Field::NAME, 'dependeeAttributeList']);

        if (is_array($metaDependees)) {
            foreach ($metaDependees as $dep) {
                if (is_string($dep) && $dep !== '') {
                    $dependees[$dep] = true;
                }
            }
        }

        $defs = $this->entityManager->getDefs();

        if ($defs->hasEntity($scope)) {
            $entityDefs = $defs->getEntity($scope);

            if ($entityDefs->hasAttribute(Field::NAME)) {
                $depList = $entityDefs->getAttribute(Field::NAME)->getParam(AttributeParam::DEPENDEE_ATTRIBUTE_LIST);

                if (is_array($depList)) {
                    foreach ($depList as $dep) {
                        if (is_string($dep) && $dep !== '') {
                            $dependees[$dep] = true;
                        }
                    }
                }
            }
        }

        if ($scope === 'Lead') {
            $dependees['emailAddress'] = true;
            $dependees['phoneNumber'] = true;
            $dependees['accountName'] = true;
        } elseif ($scope === User::ENTITY_TYPE) {
            $dependees['userName'] = true;
        }

        foreach (array_keys($dependees) as $dep) {
            if (
                !$this->acl->checkField($scope, $dep, Table::ACTION_READ) ||
                in_array($dep, $forbiddenFields, true) ||
                in_array($dep, $forbiddenAttrs, true)
            ) {
                return false;
            }

            if ($dep === 'emailAddress') {
                if (
                    in_array('emailAddressData', $forbiddenFields, true) ||
                    in_array('emailAddressData', $forbiddenAttrs, true) ||
                    in_array('emailAddresses', $forbiddenFields, true) ||
                    in_array('emailAddresses', $forbiddenAttrs, true) ||
                    in_array('emailAddresses', $forbiddenLinks, true)
                ) {
                    return false;
                }
            }

            if ($dep === 'phoneNumber') {
                if (
                    in_array('phoneNumberData', $forbiddenFields, true) ||
                    in_array('phoneNumberData', $forbiddenAttrs, true) ||
                    in_array('phoneNumbers', $forbiddenFields, true) ||
                    in_array('phoneNumbers', $forbiddenAttrs, true) ||
                    in_array('phoneNumbers', $forbiddenLinks, true)
                ) {
                    return false;
                }
            }
        }

        return true;
    }
}
