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

namespace Espo\Tools\Kanban;

use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\InjectableFactory;
use Espo\Core\Name\Field;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Select\Where\Item\Type;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\Tools\Pipeline\MetadataProvider as PipelineMetadataProvider;

class KanbanService
{
    private const MAX_WHERE_DEPTH = 10;

    public function __construct(
        private User $user,
        private AclManager $aclManager,
        private InjectableFactory $injectableFactory,
        private Config $config,
        private Metadata $metadata,
        private Orderer $orderer,
        private EntityProvider $entityProvider,
        private PipelineMetadataProvider $pipelineMetadata,
    ) {}

    /**
     * @throws Error
     * @throws Forbidden
     * @throws BadRequest
     * @throws NotFound
     */
    public function getData(string $entityType, SearchParams $searchParams): Result
    {
        $this->processAccessCheck($entityType);

        $disableCount = (bool) ($this->metadata
            ->get(['entityDefs', $entityType, 'collection', 'countDisabled']) ?? false);

        $orderDisabled = (bool) ($this->metadata
            ->get(['scopes', $entityType, 'kanbanOrderDisabled']) ?? false);

        $maxOrderNumber = $this->resolveMaxOrderNumber();

        $pipeline = $this->getPipeline($entityType, $searchParams);

        return $this->createKanban()
            ->setEntityType($entityType)
            ->setSearchParams($searchParams)
            ->setPipelineId($pipeline?->getId())
            ->setCountDisabled($disableCount)
            ->setOrderDisabled($orderDisabled)
            ->setUserId($this->user->getId())
            ->setMaxOrderNumber($maxOrderNumber)
            ->getResult();
    }

    /**
     * @param string[] $ids
     * @throws Forbidden
     * @throws Error
     * @throws NotFound
     * @throws BadRequest
     */
    public function order(string $entityType, string $group, array $ids): void
    {
        $this->processAccessCheck($entityType);

        if ($this->user->isPortal()) {
            throw new ForbiddenSilent("Kanban order is not allowed for portal users.");
        }

        if ($this->metadata->get(['scopes', $entityType, 'kanbanOrderDisabled'])) {
            throw new ForbiddenSilent("Kanban order is disabled for '$entityType'.");
        }

        $isPipeline = $this->pipelineMetadata->isEnabled($entityType);

        if ($isPipeline) {
            $this->validatePipelineStageGroup($entityType, $group);
        }

        $maxOrderNumber = $this->resolveMaxOrderNumber();

        $this->orderer
            ->setEntityType($entityType)
            ->setGroup($group)
            ->setIsPipeline($isPipeline)
            ->setUserId($this->user->getId())
            ->setMaxNumber($maxOrderNumber)
            ->order($ids);
    }

    private function createKanban(): Kanban
    {
        return $this->injectableFactory->create(Kanban::class);
    }

    /**
     * @throws ForbiddenSilent
     */
    private function processAccessCheck(string $entityType): void
    {
        if (!$this->metadata->get(['scopes', $entityType, 'object'])) {
            throw new ForbiddenSilent("Non-object entities are not supported.");
        }

        if ($this->metadata->get(['recordDefs', $entityType, 'kanbanDisabled'])) {
            throw new ForbiddenSilent("Kanban is disabled for '$entityType'.");
        }

        if (!$this->aclManager->tryCheck($this->user, $entityType, Table::ACTION_READ)) {
            throw new ForbiddenSilent();
        }

        $this->processGroupFieldAccessCheck($entityType);
    }

    /**
     * @throws ForbiddenSilent
     */
    private function processGroupFieldAccessCheck(string $entityType): void
    {
        $forbiddenFields = $this->aclManager->getScopeForbiddenFieldList(
            $this->user,
            $entityType,
            Table::ACTION_READ
        );
        $forbiddenAttributes = $this->aclManager->getScopeForbiddenAttributeList(
            $this->user,
            $entityType,
            Table::ACTION_READ
        );
        $forbiddenLinks = $this->aclManager->getScopeForbiddenLinkList(
            $this->user,
            $entityType,
            Table::ACTION_READ
        );

        if ($this->pipelineMetadata->isEnabled($entityType)) {
            $this->assertFieldReadable(
                $entityType,
                Field::PIPELINE_STAGE,
                Field::PIPELINE_STAGE . 'Id',
                $forbiddenFields,
                $forbiddenAttributes,
                $forbiddenLinks,
            );
            $this->assertFieldReadable(
                $entityType,
                Field::PIPELINE,
                Field::PIPELINE . 'Id',
                $forbiddenFields,
                $forbiddenAttributes,
                $forbiddenLinks,
            );

            $statusField = $this->pipelineMetadata->getStatusField($entityType);

            if ($statusField === null || $statusField === '') {
                $rawStatusField = $this->metadata->get(['scopes', $entityType, 'statusField']);
                $statusField = is_string($rawStatusField) && $rawStatusField !== '' ? $rawStatusField : null;
            }

            if ($statusField !== null) {
                $this->assertFieldReadable(
                    $entityType,
                    $statusField,
                    $statusField,
                    $forbiddenFields,
                    $forbiddenAttributes,
                    $forbiddenLinks,
                );
            }

            return;
        }

        $statusField = $this->metadata->get(['scopes', $entityType, 'statusField']);

        if (!is_string($statusField) || $statusField === '') {
            throw new ForbiddenSilent("No status field for entity type '$entityType'.");
        }

        $this->assertFieldReadable(
            $entityType,
            $statusField,
            $statusField,
            $forbiddenFields,
            $forbiddenAttributes,
            $forbiddenLinks,
        );
    }

    /**
     * @param string[] $forbiddenFields
     * @param string[] $forbiddenAttributes
     * @param string[] $forbiddenLinks
     * @throws ForbiddenSilent
     */
    private function assertFieldReadable(
        string $entityType,
        string $field,
        string $attribute,
        array $forbiddenFields,
        array $forbiddenAttributes,
        array $forbiddenLinks,
    ): void {
        if (
            !$this->aclManager->checkField($this->user, $entityType, $field, Table::ACTION_READ) ||
            in_array($field, $forbiddenFields, true) ||
            in_array($attribute, $forbiddenAttributes, true) ||
            in_array($field, $forbiddenLinks, true)
        ) {
            throw new ForbiddenSilent("No read access to field '$field'.");
        }
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function validatePipelineStageGroup(string $entityType, string $group): void
    {
        $stage = $this->getPipelineEntityByClass(PipelineStage::class, $group);

        $pipelineId = $stage->get(PipelineStage::ATTR_PIPELINE_ID);

        if (!is_string($pipelineId) || $pipelineId === '') {
            throw new ForbiddenSilent("Pipeline stage has no pipeline.");
        }

        $pipeline = $this->getPipelineEntityByClass(Pipeline::class, $pipelineId);

        if ($pipeline->get(Pipeline::FIELD_ENTITY_TYPE) !== $entityType) {
            throw new ForbiddenSilent("Pipeline stage does not belong to entity type '$entityType'.");
        }

        if ($pipeline->get(Pipeline::FIELD_STATUS) !== Pipeline::STATUS_ACTIVE) {
            throw new ForbiddenSilent("Pipeline is not active.");
        }

        $ignoreStatusList = $this->metadata->get(['scopes', $entityType, 'kanbanStatusIgnoreList']) ?? [];
        $mappedStatus = $stage->get(PipelineStage::FIELD_MAPPED_STATUS);

        if (
            is_array($ignoreStatusList) &&
            is_string($mappedStatus) &&
            in_array($mappedStatus, $ignoreStatusList, true)
        ) {
            throw new ForbiddenSilent("Group is not available in status list.");
        }
    }

    private function getPipelineId(SearchParams $searchParams): ?string
    {
        $where = $searchParams->getWhere();

        if ($where === null) {
            return null;
        }

        return $this->extractPipelineIdFromWhere($where, 0);
    }

    private function extractPipelineIdFromWhere(WhereItem $where, int $depth): ?string
    {
        if (
            $where->getType() === Type::EQUALS &&
            $where->getAttribute() === Field::PIPELINE . 'Id'
        ) {
            $value = $where->getValue();

            return is_string($value) ? $value : null;
        }

        if ($where->getType() !== Type::AND || $depth >= self::MAX_WHERE_DEPTH) {
            return null;
        }

        foreach ($where->getItemList() as $item) {
            $pipelineId = $this->extractPipelineIdFromWhere($item, $depth + 1);

            if ($pipelineId !== null) {
                return $pipelineId;
            }
        }

        return null;
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function getPipeline(string $entityType, SearchParams $searchParams): ?Pipeline
    {
        if (!$this->pipelineMetadata->isEnabled($entityType)) {
            return null;
        }

        $pipeline = null;
        $pipelineId = $this->getPipelineId($searchParams);

        if ($pipelineId !== null && $pipelineId !== '') {
            $pipeline = $this->getPipelineEntityByClass(Pipeline::class, $pipelineId);

            if ($pipeline->get(Pipeline::FIELD_ENTITY_TYPE) !== $entityType) {
                throw new ForbiddenSilent("Pipeline does not belong to entity type '$entityType'.");
            }

            if ($pipeline->get(Pipeline::FIELD_STATUS) !== Pipeline::STATUS_ACTIVE) {
                throw new ForbiddenSilent("Pipeline is not active.");
            }
        }

        return $pipeline;
    }

    /**
     * @template T of Entity
     * @param class-string<T> $className
     * @return T
     * @throws Forbidden
     * @throws NotFound
     */
    private function getPipelineEntityByClass(string $className, string $id): Entity
    {
        try {
            return $this->entityProvider->getByClass($className, $id);
        } catch (NotFound $e) {
            if (!$this->aclManager->checkAdmin($this->user)) {
                throw new ForbiddenSilent();
            }

            throw $e;
        }
    }

    private function resolveMaxOrderNumber(): ?int
    {
        $raw = $this->config->get('kanbanMaxOrderNumber');

        if (is_int($raw)) {
            return $raw;
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);

            if ($trimmed !== '' && ctype_digit($trimmed)) {
                $validated = filter_var($trimmed, FILTER_VALIDATE_INT);

                if (is_int($validated)) {
                    return $validated;
                }
            }
        }

        return null;
    }
}
