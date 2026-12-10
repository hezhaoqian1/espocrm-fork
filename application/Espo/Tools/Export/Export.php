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

namespace Espo\Tools\Export;

use Espo\Core\ORM\Defs\AttributeParam;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\ORM\Defs\Params\AttributeParam as OrmAttributeParam;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Export\Collection as ExportCollection;
use Espo\Tools\Export\Processor\Params as ProcessorParams;
use Espo\ORM\Entity;
use Espo\ORM\BaseEntity;
use Espo\Entities\User;
use Espo\Entities\Attachment;
use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FieldProcessing\Loader\Params as LoaderParams;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Collection;
use Espo\ORM\EntityManager;

use RuntimeException;
use LogicException;
use Throwable;

class Export
{
    private const DEFAULT_FORMAT = 'csv';

    /** @var ?Params */
    private ?Params $params = null;
    /** @var ?Collection<Entity> */
    private ?Collection $collection = null;

    public function __construct(
        private ProcessorFactory $processorFactory,
        private ProcessorParamsHandlerFactory $processorParamsHandlerFactory,
        private AdditionalFieldsLoaderFactory $additionalFieldsLoaderFactory,
        private SelectBuilderFactory $selectBuilderFactory,
        private ServiceContainer $serviceContainer,
        private Acl $acl,
        private EntityManager $entityManager,
        private Metadata $metadata,
        private FileStorageManager $fileStorageManager,
        private ListLoadProcessor $listLoadProcessor,
        private FieldUtil $fieldUtil,
        private User $user,
        private ApplierClassNameListProvider $applierClassNameListProvider
    ) {}

    public function setParams(Params $params): self
    {
        $this->params = $params;

        return $this;
    }

    /**
     * @param Collection<Entity> $collection
     */
    public function setCollection(Collection $collection): self
    {
        $this->collection = $collection;

        return $this;
    }

    /**
     * Run export.
     */
    public function run(): Result
    {
        if (!$this->params) {
            throw new LogicException("No params set.");
        }

        $params = $this->params;

        $entityType = $params->getEntityType();
        $format = $params->getFormat() ?? self::DEFAULT_FORMAT;
        $collection = $this->getCollection($params);

        $processor = $this->processorFactory->create($format);

        $processorParams = $this->createProcessorParams($params)
            ->withAttributeList($this->getAttributeList($params))
            ->withFieldList($this->getFieldList($params));

        if ($this->processorParamsHandlerFactory->isCreatable($format)) {
            $processorParams = $this->processorParamsHandlerFactory
                ->create($format)
                ->handle($params, $processorParams);
        }

        $loaderParams = LoaderParams::create()
            ->withSelect($processorParams->getAttributeList());

        $recordService = $this->serviceContainer->get($entityType);

        $loader = $this->additionalFieldsLoaderFactory->isCreatable($format) ?
            $this->additionalFieldsLoaderFactory->create($format) : null;

        $exportCollection = new ExportCollection(
            collection: $collection,
            listLoadProcessor: $this->listLoadProcessor,
            loaderParams: $loaderParams,
            additionalFieldsLoader: $loader,
            recordService: $recordService,
            processorParams: $processorParams
        ) ;

        $stream = $processor->process($processorParams, $exportCollection);

        $mimeType = $this->metadata->get(['app', 'export', 'formatDefs', $format, 'mimeType']);

        /** @var Attachment $attachment */
        $attachment = $this->entityManager->getRepositoryByClass(Attachment::class)->getNew();

        $attachment
            ->setName($processorParams->getFileName())
            ->setRole(Attachment::ROLE_EXPORT_FILE)
            ->setType($mimeType)
            ->setSize($stream->getSize());

        $this->entityManager->saveEntity($attachment, [
            SaveOption::CREATED_BY_ID => $this->user->getId(),
        ]);

        try {
            $this->fileStorageManager->putStream($attachment, $stream);
        } catch (Throwable $e) {
            try {
                $this->entityManager->removeEntity($attachment);
            } catch (Throwable) {
                // Preserve the original storage failure exception.
            }

            throw $e;
        }

        return new Result($attachment->getId());
    }

    private function createProcessorParams(Params $params): ProcessorParams
    {
        $fileName = $params->getFileName();
        $format = $params->getFormat() ?? self::DEFAULT_FORMAT;
        $entityType = $params->getEntityType();
        $attributeList = $params->getAttributeList() ?? [];
        $fieldList = $params->getFieldList();

        $fileExtension = $this->metadata->get(['app', 'export', 'formatDefs', $format, 'fileExtension']);

        if ($fileName !== null) {
            $fileName = trim($fileName);
        }

        $fileName = $fileName ?
            $fileName . '.' . $fileExtension :
            "Export_$entityType.$fileExtension";

        $processorParams = (new ProcessorParams($fileName, $attributeList, $fieldList))
            ->withName($params->getName())
            ->withEntityType($params->getEntityType());

        foreach ($params->getParamList() as $n) {
            $processorParams = $processorParams->withParam($n, $params->getParam($n));
        }

        return $processorParams;
    }

    private function getForeignAttributeType(Entity $entity, string $attribute): ?string
    {
        $defs = $this->entityManager->getDefs();
        $entityDefs = $defs->getEntity($entity->getEntityType());

        [$relation, $foreign] = str_contains($attribute, '_') ?
            explode('_', $attribute, 2) :
            [
                $this->getAttributeParam($entity, $attribute, OrmAttributeParam::RELATION),
                $this->getAttributeParam($entity, $attribute, 'foreign')
            ];

        if (!$relation) {
            return null;
        }

        if (!$foreign) {
            return null;
        }

        if (!is_string($foreign)) {
            return Entity::VARCHAR;
        }

        if (!$entityDefs->hasRelation($relation)) {
            return null;
        }

        if (!$entityDefs->getRelation($relation)->hasForeignEntityType()) {
            return null;
        }

        $entityType = $entityDefs->getRelation($relation)->getForeignEntityType();

        if (!$defs->hasEntity($entityType)) {
            return null;
        }

        $foreignEntityDefs = $defs->getEntity($entityType);

        if (!$foreignEntityDefs->hasAttribute($foreign)) {
            return null;
        }

        return $foreignEntityDefs->getAttribute($foreign)->getType();
    }

    private function checkAttributeIsAllowedForExport(
        Entity $entity,
        string $attribute,
        bool $exportAllFields = false,
        bool $applyAccessControl = false
    ): bool {
        $entityType = $entity->getEntityType();
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        if (!$entityDefs->hasAttribute($attribute) && (str_contains($attribute, '_') || str_contains($attribute, '.'))) {
            if (!$this->checkForeignReferenceAttributeIsAllowedForExport($entityType, $attribute, $applyAccessControl)) {
                return false;
            }
        }

        $type = $entity->getAttributeType($attribute);

        if ($type === Entity::FOREIGN || str_contains($attribute, '_')) {
            $type = $this->getForeignAttributeType($entity, $attribute) ?? $type;
        }

        if ($type === Entity::PASSWORD) {
            return false;
        }

        if ($this->getAttributeParam($entity, $attribute, AttributeParam::NOT_EXPORTABLE)) {
            return false;
        }

        if (!$exportAllFields) {
            return true;
        }

        if ($this->getAttributeParam($entity, $attribute, AttributeParam::IS_LINK_MULTIPLE_ID_LIST)) {
            return false;
        }

        if ($this->getAttributeParam($entity, $attribute, AttributeParam::IS_LINK_MULTIPLE_NAME_MAP)) {
            return false;
        }

        // Revise.
        if ($this->getAttributeParam($entity, $attribute, 'isLinkStub')) {
            return false;
        }

        return true;
    }

    private function checkForeignReferenceAttributeIsAllowedForExport(
        string $entityType,
        string $attribute,
        bool $applyAccessControl
    ): bool {
        $isDot = str_contains($attribute, '.');
        $separator = $isDot ? '.' : '_';

        [$relation, $foreign] = explode($separator, $attribute, 2);

        if ($relation === '' || $foreign === '') {
            return !$isDot;
        }

        $defs = $this->entityManager->getDefs();
        $entityDefs = $defs->getEntity($entityType);

        if (!$entityDefs->hasRelation($relation)) {
            return !$isDot;
        }

        if ($applyAccessControl) {
            if (!$this->acl->checkLink($entityType, $relation)) {
                return false;
            }

            if ($entityDefs->hasField($relation) && !$this->acl->checkField($entityType, $relation)) {
                return false;
            }
        }

        $relationDefs = $entityDefs->getRelation($relation);

        if (!$relationDefs->hasForeignEntityType()) {
            return false;
        }

        $foreignEntityType = $relationDefs->getForeignEntityType();

        if (!$defs->hasEntity($foreignEntityType)) {
            return false;
        }

        if ($applyAccessControl && !$this->hasForeignScopeFullReadAccess($foreignEntityType)) {
            return false;
        }

        if ($foreign === Attribute::DELETED) {
            return false;
        }

        $foreignAttributeListToSkip = $applyAccessControl ?
            $this->acl->getScopeForbiddenAttributeList($foreignEntityType) :
            $this->acl->getScopeRestrictedAttributeList($foreignEntityType, [
                GlobalRestriction::TYPE_FORBIDDEN,
                GlobalRestriction::TYPE_INTERNAL,
            ]);

        if (in_array($foreign, $foreignAttributeListToSkip)) {
            return false;
        }

        $foreignEntityDefs = $defs->getEntity($foreignEntityType);

        if (!$foreignEntityDefs->hasAttribute($foreign)) {
            return false;
        }

        $foreignAttributeDefs = $foreignEntityDefs->getAttribute($foreign);

        if ($foreignAttributeDefs->getType() === Entity::PASSWORD) {
            return false;
        }

        if ($foreignAttributeDefs->getParam(AttributeParam::NOT_EXPORTABLE)) {
            return false;
        }

        return true;
    }

    private function checkForeignFieldIsAllowedForExport(
        string $entityType,
        string $field,
        bool $applyAccessControl
    ): bool {
        $isDot = str_contains($field, '.');
        $separator = $isDot ? '.' : '_';

        [$relation, $foreignField] = explode($separator, $field, 2);

        if ($relation === '' || $foreignField === '') {
            return !$isDot;
        }

        $defs = $this->entityManager->getDefs();
        $entityDefs = $defs->getEntity($entityType);

        if (!$entityDefs->hasRelation($relation)) {
            return !$isDot;
        }

        if ($applyAccessControl) {
            if (!$this->acl->checkLink($entityType, $relation)) {
                return false;
            }

            if ($entityDefs->hasField($relation) && !$this->acl->checkField($entityType, $relation)) {
                return false;
            }
        }

        $relationDefs = $entityDefs->getRelation($relation);

        if (!$relationDefs->hasForeignEntityType()) {
            return false;
        }

        $foreignEntityType = $relationDefs->getForeignEntityType();

        if (!$defs->hasEntity($foreignEntityType)) {
            return false;
        }

        if ($applyAccessControl && !$this->hasForeignScopeFullReadAccess($foreignEntityType)) {
            return false;
        }

        if ($foreignField === Attribute::DELETED) {
            return false;
        }

        if ($applyAccessControl) {
            if (!$this->acl->checkField($foreignEntityType, $foreignField)) {
                return false;
            }
        } else {
            $restrictedFieldList = $this->acl->getScopeRestrictedFieldList($foreignEntityType, [
                GlobalRestriction::TYPE_FORBIDDEN,
                GlobalRestriction::TYPE_INTERNAL,
            ]);

            if (in_array($foreignField, $restrictedFieldList)) {
                return false;
            }
        }

        $foreignEntityDefs = $defs->getEntity($foreignEntityType);

        if ($foreignField === Attribute::ID) {
            return true;
        }

        if (!$foreignEntityDefs->hasField($foreignField)) {
            return false;
        }

        $foreignFieldDefs = $foreignEntityDefs->getField($foreignField);

        if ($foreignFieldDefs->getType() === FieldType::PASSWORD) {
            return false;
        }

        if ($foreignFieldDefs->getParam('exportDisabled')) {
            return false;
        }

        return true;
    }

    /**
     * @return Collection<Entity>
     */
    private function getCollection(Params $params): Collection
    {
        if ($this->collection) {
            return $this->collection;
        }

        $entityType = $params->getEntityType();

        $searchParams = $params->getSearchParams();

        $builder = $this->selectBuilderFactory
            ->create()
            ->forUser($this->user)
            ->from($entityType)
            ->withAdditionalApplierClassNameList(
                $this->applierClassNameListProvider->get($entityType)
            )
            ->withSearchParams($searchParams);

        if ($params->applyAccessControl()) {
            $builder->withStrictAccessControl();
        }

        $query = $builder->build();

        /** @var Collection<Entity> */
        return $this->entityManager
            ->getRDBRepository($entityType)
            ->clone($query)
            ->sth()
            ->find();
    }

    /**
     * @return string[]
     */
    private function getAttributeList(Params $params): array
    {
        $list = [];

        $entityType = $params->getEntityType();

        $entityDefs = $this->entityManager
            ->getDefs()
            ->getEntity($entityType);

        $attributeListToSkip = $params->applyAccessControl() ?
            $this->acl->getScopeForbiddenAttributeList($entityType) :
            $this->acl->getScopeRestrictedAttributeList($entityType, [
                GlobalRestriction::TYPE_FORBIDDEN,
                GlobalRestriction::TYPE_INTERNAL,
            ]);

        $attributeListToSkip[] = Attribute::DELETED;

        $initialAttributeList = $params->getAttributeList();

        if (
            $params->getAttributeList() === null &&
            $params->getFieldList() !== null
        ) {
            $initialAttributeList = $this->getAttributeListFromFieldList($params);
        }

        if (
            $params->getAttributeList() === null &&
            $params->getFieldList() === null
        ) {
            $initialAttributeList = $entityDefs->getAttributeNameList();
        }

        assert($initialAttributeList !== null);

        $seed = $this->entityManager->getNewEntity($entityType);

        foreach ($initialAttributeList as $attribute) {
            if (in_array($attribute, $attributeListToSkip)) {
                continue;
            }

            if (
                !$this->checkAttributeIsAllowedForExport(
                    $seed,
                    $attribute,
                    $params->allFields(),
                    $params->applyAccessControl()
                )
            ) {
                continue;
            }

            $list[] = $attribute;
        }

        return $list;
    }

    /**
     * @return string[]
     * @throws RuntimeException
     */
    private function getAttributeListFromFieldList(Params $params): array
    {
        $entityType = $params->getEntityType();

        $fieldList = $params->getFieldList();

        if ($fieldList === null) {
            throw new RuntimeException();
        }

        $attributeList = [];

        foreach ($fieldList as $field) {
            $attributeList = array_merge(
                $attributeList,
                $this->fieldUtil->getAttributeList($entityType, $field)
            );
        }

        return $attributeList;
    }

    /**
     * @return ?string[]
     */
    private function getFieldList(Params $params): ?array
    {
        $entityType = $params->getEntityType();
        $entityDefs = $this->entityManager
            ->getDefs()
            ->getEntity($entityType);

        $fieldList = $params->getFieldList();

        if ($params->allFields()) {
            $fieldList = $entityDefs->getFieldNameList();

            array_unshift($fieldList, 'id');
        }

        if ($fieldList === null) {
            return null;
        }

        $applyAccessControl = $params->applyAccessControl();

        foreach ($fieldList as $i => $field) {
            if ($field === 'id') {
                continue;
            }

            if ($entityDefs->hasField($field)) {
                if ($entityDefs->getField($field)->getParam('exportDisabled')) {
                    unset($fieldList[$i]);
                }

                continue;
            }

            if (
                (str_contains($field, '_') || str_contains($field, '.')) &&
                !$this->checkForeignFieldIsAllowedForExport($entityType, $field, $applyAccessControl)
            ) {
                unset($fieldList[$i]);
            }
        }

        if ($applyAccessControl) {
            $fieldList = array_filter($fieldList, function ($item) use ($entityType) {
                return $this->acl->checkField($entityType, $item);
            });
        } else {
            $restrictedFieldList = $this->acl->getScopeRestrictedFieldList($entityType, [
                GlobalRestriction::TYPE_FORBIDDEN,
                GlobalRestriction::TYPE_INTERNAL,
            ]);

            $fieldList = array_filter($fieldList, static function ($item) use ($restrictedFieldList) {
                return !in_array($item, $restrictedFieldList);
            });
        }

        return array_values($fieldList);
    }

    private function getAttributeParam(Entity $entity, string $attribute, string $param): mixed
    {
        if ($entity instanceof BaseEntity) {
            return $entity->getAttributeParam($attribute, $param);
        }

        $entityDefs = $this->entityManager
            ->getDefs()
            ->getEntity($entity->getEntityType());

        if (!$entityDefs->hasAttribute($attribute)) {
            return null;
        }

        return $entityDefs->getAttribute($attribute)->getParam($param);
    }

    private function hasForeignScopeFullReadAccess(string $foreignEntityType): bool
    {
        if (!$this->acl->tryCheck($foreignEntityType, Table::ACTION_READ)) {
            return false;
        }

        try {
            $level = $this->acl->getLevel($foreignEntityType, Table::ACTION_READ);
        } catch (NotImplemented) {
            return false;
        }

        return in_array($level, [Table::LEVEL_ALL, Table::LEVEL_YES], true);
    }
}
