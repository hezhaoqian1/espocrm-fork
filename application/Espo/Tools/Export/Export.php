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
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\Core\Record\ServiceFactory as RecordServiceFactory;
use Espo\ORM\Defs\Params\AttributeParam as OrmAttributeParam;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Export\Collection as ExportCollection;
use Espo\Tools\Export\Processor\Params as ProcessorParams;
use Espo\ORM\Entity;
use Espo\ORM\BaseEntity;
use Espo\Entities\User;
use Espo\Entities\Attachment;
use Espo\Core\Acl;
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FieldProcessing\Loader\Params as LoaderParams;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Collection;
use Espo\ORM\EntityManager;
use Espo\ORM\Type\RelationType;

use PDO;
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
        private RecordServiceFactory $recordServiceFactory,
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

        $recordService = $this->recordServiceFactory->createForUser($entityType, $this->user);

        $loader = $this->additionalFieldsLoaderFactory->isCreatable($format) ?
            $this->additionalFieldsLoaderFactory->create($format) : null;

        $exportCollection = new ExportCollection(
            collection: $collection,
            listLoadProcessor: $this->listLoadProcessor,
            loaderParams: $loaderParams,
            additionalFieldsLoader: $loader,
            recordService: $recordService,
            processorParams: $processorParams,
            applyAccessControl: $params->applyAccessControl(),
            acl: $this->acl,
        );

        $stream = $processor->process($processorParams, $exportCollection);

        try {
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
                $this->entityManager->removeEntity($attachment);

                throw $e;
            }
        } finally {
            $stream->close();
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
            explode('_', $attribute) :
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
        bool $exportAllFields = false
    ): bool {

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

    /**
     * @return Collection<Entity>
     */
    private function getCollection(Params $params): Collection
    {
        if ($this->collection) {
            return $this->collection;
        }

        $entityType = $params->getEntityType();

        $searchParams = $this->prepareSearchParams($params);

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

        $rdbBuilder = $this->entityManager
            ->getRDBRepository($entityType)
            ->clone($query);

        if (!$this->isUnbufferedMysqlConnection()) {
            $rdbBuilder->sth();
        }

        /** @var Collection<Entity> */
        return $rdbBuilder->find();
    }

    private function isUnbufferedMysqlConnection(): bool
    {
        try {
            $pdo = $this->entityManager->getPDO();

            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                return false;
            }

            return !$pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
        } catch (Throwable) {
            return false;
        }
    }

    private function prepareSearchParams(Params $params): SearchParams
    {
        $entityType = $params->getEntityType();
        $searchParams = $params->getSearchParams();

        if ($this->metadata->get(['recordDefs', $entityType, 'forceSelectAllAttributes'])) {
            return $searchParams->withSelect(['*']);
        }

        $select = $searchParams->getSelect();

        if (!$select || in_array('*', $select, true)) {
            return $searchParams->withSelect(['*']);
        }

        /** @var string[] $mandatoryAttributeList */
        $mandatoryAttributeList = $this->metadata->get(['recordDefs', $entityType, 'mandatoryAttributeList']) ?? [];

        if ($params->applyAccessControl()) {
            $aclAttrKey = $this->user->isPortal() ? 'aclPortalAttributeList' : 'aclAttributeList';
            $rawAclAttributeList = $this->metadata->get(['selectDefs', $entityType, $aclAttrKey]);
            /** @var string[] $aclAttributeList */
            $aclAttributeList = is_array($rawAclAttributeList) ? $rawAclAttributeList : [];

            if (
                $mandatoryAttributeList === [] &&
                $aclAttributeList === [] &&
                $this->hasCustomAclChecker($entityType)
            ) {
                return $searchParams->withSelect(['*']);
            }

            $mandatoryAttributeList = array_merge(
                $mandatoryAttributeList,
                $aclAttributeList,
                $this->getAclOwnershipSelectAttributes($entityType)
            );
        }

        if ($mandatoryAttributeList === []) {
            return $searchParams;
        }

        $select = array_values(
            array_unique(
                array_merge($select, $mandatoryAttributeList)
            )
        );

        return $searchParams->withSelect($select);
    }

    private function hasCustomAclChecker(string $entityType): bool
    {
        $keys = $this->user->isPortal()
            ? ['portalAccessCheckerClassName', 'portalOwnershipCheckerClassName']
            : ['accessCheckerClassName', 'ownershipCheckerClassName'];

        foreach ($keys as $key) {
            $className = $this->metadata->get(['aclDefs', $entityType, $key]);

            if (is_string($className) && $className !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function getAclOwnershipSelectAttributes(string $entityType): array
    {
        $defs = $this->entityManager->getDefs();

        if (!$defs->hasEntity($entityType)) {
            return [];
        }

        $entityDefs = $defs->getEntity($entityType);
        $candidates = ['assignedUserId', 'createdById', 'accountId', 'contactId'];

        $readOwnerUserField = $this->metadata->get(['aclDefs', $entityType, 'readOwnerUserField']);

        if (is_string($readOwnerUserField) && $readOwnerUserField !== '') {
            $candidates[] = $readOwnerUserField . 'Id';
        }

        foreach (['accountLink', 'contactLink'] as $linkKey) {
            $link = $this->metadata->get(['aclDefs', $entityType, $linkKey]);

            if (!is_string($link) || $link === '') {
                continue;
            }

            $relationDefs = $entityDefs->tryGetRelation($link);
            $relationType = $relationDefs?->getType();

            if ($relationType === RelationType::BELONGS_TO) {
                $candidates[] = $link . 'Id';
            } elseif ($relationType === RelationType::BELONGS_TO_PARENT) {
                $candidates[] = $link . 'Id';
                $candidates[] = $link . 'Type';
            }
        }

        $result = [];

        foreach (array_unique($candidates) as $attr) {
            if (!$entityDefs->hasAttribute($attr)) {
                continue;
            }

            if ($entityDefs->getAttribute($attr)->isNotStorable()) {
                continue;
            }

            $result[] = $attr;
        }

        return $result;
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

            if (!$this->checkAttributeIsAllowedForExport($seed, $attribute, $params->allFields())) {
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
        $entityDefs = $this->entityManager
            ->getDefs()
            ->getEntity($params->getEntityType());

        $fieldList = $params->getFieldList();

        if ($params->allFields()) {
            $fieldList = $entityDefs->getFieldNameList();

            array_unshift($fieldList, 'id');
        }

        if ($fieldList === null) {
            return null;
        }

        foreach ($fieldList as $i => $field) {
            if ($field === 'id') {
                continue;
            }

            if (!$entityDefs->hasField($field)) {
                continue;
            }

            $fieldDefs = $entityDefs->getField($field);

            if ($fieldDefs->getParam('exportDisabled')) {
                unset($fieldList[$i]);

                continue;
            }

            if (
                $params->allFields() &&
                in_array($fieldDefs->getType(), [FieldType::LINK_MULTIPLE, FieldType::ATTACHMENT_MULTIPLE], true)
            ) {
                unset($fieldList[$i]);
            }
        }

        if ($params->applyAccessControl()) {
            $fieldList = array_filter($fieldList, function ($item) use ($params) {
                return $this->acl->checkField($params->getEntityType(), $item);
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
}
