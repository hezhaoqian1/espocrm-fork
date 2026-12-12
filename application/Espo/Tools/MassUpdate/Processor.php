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

namespace Espo\Tools\MassUpdate;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\FieldProcessing\LinkMultiple\ListLoader as LinkMultipleLoader;
use Espo\Core\FileStorage\Storages\EspoUploadDir;
use Espo\Core\MassAction\QueryBuilder;
use Espo\Core\MassAction\Params;
use Espo\Core\MassAction\Result;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Record\ActionHistory\Action as RecordAction;
use Espo\Core\Record\ServiceFactory;
use Espo\Core\Record\Service;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\ObjectUtil;
use Espo\ORM\EntityManager;
use Espo\ORM\Entity;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Entities\User;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Hooks\Attachment\EmailModifiedBy;
use Espo\Core\ORM\Type\FieldType;

use Exception;
use stdClass;

class Processor
{
    public function __construct(
        private ValueMapPreparator $valueMapPreparator,
        private QueryBuilder $queryBuilder,
        private Acl $acl,
        private ServiceFactory $serviceFactory,
        private EntityManager $entityManager,
        private FieldUtil $fieldUtil,
        private User $user,
        private LinkCheck $linkCheck,
        private LinkMultipleLoader $linkMultipleLoader,
        private Log $log,
    ) {}

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    public function process(Params $params, Data $data): Result
    {
        $entityType = $params->getEntityType();

        if (!$this->acl->check($entityType, Table::ACTION_EDIT)) {
            throw new Forbidden("No edit access for '$entityType'.");
        }

        if ($this->acl->getPermissionLevel(Acl\Permission::MASS_UPDATE) !== Table::LEVEL_YES) {
            throw new Forbidden("No mass-update permission.");
        }

        $service = $this->serviceFactory->createForUser($entityType, $this->user);

        $filteredData = $this->filterData($entityType, $data, $service);

        if ($filteredData->getAttributeList() === []) {
            return new Result(0, []);
        }

        $copyFieldList = $this->detectFieldToCopyList($entityType, $filteredData);

        $query = $this->queryBuilder->build($params);

        $collection = $this->entityManager
            ->getRDBRepository($entityType)
            ->clone($query)
            ->sth()
            ->find();

        $ids = [];
        $count = 0;

        /** @var array<string, string> $boundOriginalAttachmentEntityIdMap */
        $boundOriginalAttachmentEntityIdMap = [];

        foreach ($collection as $entity) {
            $itemResult = $this->processEntity(
                entity: $entity,
                data: $filteredData,
                fieldToCopyList: $copyFieldList,
                service: $service,
                boundOriginalAttachmentEntityIdMap: $boundOriginalAttachmentEntityIdMap,
            );

            if (!$itemResult) {
                continue;
            }

            $ids[] = $entity->getId();
            $count++;
        }

        return new Result($count, $ids);
    }

    /**
     * @param Service<Entity> $service
     */
    private function filterData(string $entityType, Data $data, Service $service): Data
    {
        $filteredData = $data;

        $values = $data->getValues();

        $service->filterUpdateInput($values);
        $service->sanitizeInput($values);
        $this->filterDisabledFields($entityType, $values);

        foreach ($data->getAttributeList() as $attribute) {
            if (!property_exists($values, $attribute)) {
                $filteredData = $filteredData->without($attribute);

                continue;
            }

            $action = $filteredData->getAction($attribute) ?? Action::UPDATE;
            $value = $values->$attribute;

            $filteredData = $filteredData->with($attribute, $value, $action);
        }

        return $filteredData;
    }

    /**
     * @param string[] $fieldToCopyList
     * @param Service<Entity> $service
     * @param array<string, string> $boundOriginalAttachmentEntityIdMap
     */
    private function processEntity(
        Entity $entity,
        Data $data,
        array $fieldToCopyList,
        Service $service,
        array &$boundOriginalAttachmentEntityIdMap,
    ): bool {

        $service->loadAdditionalFields($entity);

        if (!$this->acl->check($entity, Table::ACTION_EDIT)) {
            return false;
        }

        /** @var array<string, list<string>> $usedOriginalAttachmentIdsByAttribute */
        $usedOriginalAttachmentIdsByAttribute = [];
        /** @var array<string, list<Attachment>> $copiedAttachmentsByAttribute */
        $copiedAttachmentsByAttribute = [];
        $saved = false;
        $deadlockRethrown = false;

        $transactionManager = $this->entityManager->getTransactionManager();
        $wasInTransaction = $transactionManager->isStarted();

        try {
            try {
                $values = $this->prepareItemValueMap(
                    $entity,
                    $data,
                    $fieldToCopyList,
                    $boundOriginalAttachmentEntityIdMap,
                    $usedOriginalAttachmentIdsByAttribute,
                    $copiedAttachmentsByAttribute,
                );
            } catch (Forbidden $e) {
                $this->log->notice("Mass update forbidden. Record: {id}.", [
                    'exception' => $e,
                    'id' => $entity->getId(),
                ]);

                return false;
            }

            $service->filterInputReadOnlySaved($entity, $values);

            foreach ($copiedAttachmentsByAttribute as $attribute => $attachmentList) {
                $retainedList = [];
                $unretainedList = [];

                foreach ($attachmentList as $attachment) {
                    if (
                        $attachment->hasId() &&
                        $this->isAttachmentIdRetainedInValues($values, $attribute, $attachment->getId())
                    ) {
                        $retainedList[] = $attachment;
                    } else {
                        $unretainedList[] = $attachment;
                    }
                }

                if ($unretainedList !== []) {
                    $this->removeCopiedAttachments($unretainedList);
                }

                if ($retainedList === []) {
                    unset($copiedAttachmentsByAttribute[$attribute]);
                } else {
                    $copiedAttachmentsByAttribute[$attribute] = $retainedList;
                }
            }

            if (count(get_object_vars($values)) === 0) {
                return false;
            }

            $entity->setMultiple($values);

            try {
                $service->processEarlyBeforeMassUpdate($entity);
                $service->processValidation($entity, $values);
            } catch (Exception $e) {
                if ($e instanceof DeadlockException && $wasInTransaction) {
                    $deadlockRethrown = true;

                    throw $e;
                }

                $this->log->info("Mass update validation or early-before-update exception. Record: {id}.", [
                    'exception' => $e,
                    'id' => $entity->getId(),
                ]);

                return false;
            }

            if (!$service->checkAssignment($entity)) {
                return false;
            }

            $entityType = $entity->getEntityType();

            if (
                $entityType === Email::ENTITY_TYPE ||
                $entityType === Attachment::ENTITY_TYPE
            ) {
                try {
                    $transactionManager->run(
                        function () use ($entity, $values, $service, $entityType): void {
                            $useAttachmentScope = $entityType === Attachment::ENTITY_TYPE;

                            if ($useAttachmentScope) {
                                EmailModifiedBy::beginHookScope();
                            }

                            try {
                                $this->linkCheck->processFields($entity);
                                $service->processBeforeMassUpdate($entity, $values);

                                $this->entityManager->saveEntity($entity, [
                                    SaveOption::MASS_UPDATE => true,
                                    SaveOption::MODIFIED_BY_ID => $this->user->getId(),
                                    SaveOption::KEEP_DIRTY => true,
                                    'skipStreamNotesAcl' => true,
                                ]);
                            } finally {
                                if ($useAttachmentScope) {
                                    EmailModifiedBy::endHookScope();
                                }
                            }
                        }
                    );
                } catch (Exception $e) {
                    if ($e instanceof DeadlockException && $wasInTransaction) {
                        $deadlockRethrown = true;

                        throw $e;
                    }

                    $this->log->info("Mass update save exception. Record: {id}.", [
                        'exception' => $e,
                        'id' => $entity->getId(),
                    ]);

                    return false;
                }
            } else {
                try {
                    $this->linkCheck->processFields($entity);
                    $service->processBeforeMassUpdate($entity, $values);
                } catch (Exception $e) {
                    if ($e instanceof DeadlockException && $wasInTransaction) {
                        $deadlockRethrown = true;

                        throw $e;
                    }

                    $this->log->info("Mass update before-update exception. Record: {id}.", [
                        'exception' => $e,
                        'id' => $entity->getId(),
                    ]);

                    return false;
                }

                try {
                    $this->entityManager->saveEntity($entity, [
                        SaveOption::MASS_UPDATE => true,
                        SaveOption::MODIFIED_BY_ID => $this->user->getId(),
                        SaveOption::KEEP_DIRTY => true,
                        'skipStreamNotesAcl' => true,
                    ]);
                } catch (Exception $e) {
                    if ($e instanceof DeadlockException && $wasInTransaction) {
                        $deadlockRethrown = true;

                        throw $e;
                    }

                    $this->log->info("Mass update save exception. Record: {id}.", [
                        'exception' => $e,
                        'id' => $entity->getId(),
                    ]);

                    return false;
                }
            }

            $saved = true;

            foreach ($usedOriginalAttachmentIdsByAttribute as $attribute => $idList) {
                foreach ($idList as $id) {
                    if (!$this->isAttachmentIdRetainedInValues($values, $attribute, $id)) {
                        continue;
                    }

                    if (!array_key_exists($id, $boundOriginalAttachmentEntityIdMap)) {
                        $boundOriginalAttachmentEntityIdMap[$id] = $entity->getId();
                    }
                }
            }
        } finally {
            if (!$saved && !$deadlockRethrown) {
                foreach ($copiedAttachmentsByAttribute as $attachmentList) {
                    $this->removeCopiedAttachments($attachmentList);
                }
            }
        }

        try {
            $service->processAfterMassUpdate($entity, $values);
        } catch (Exception $e) {
            if ($e instanceof DeadlockException && $wasInTransaction) {
                throw $e;
            }

            $this->log->info("Mass update after-update exception. Record: {id}.", [
                'exception' => $e,
                'id' => $entity->getId(),
            ]);
        }

        $service->processActionHistoryRecord(RecordAction::UPDATE, $entity);

        return true;
    }

    /**
     * @param string[] $copyFieldList
     * @param array<string, string> $boundOriginalAttachmentEntityIdMap
     * @param array<string, list<string>> $usedOriginalAttachmentIdsByAttribute
     * @param array<string, list<Attachment>> $copiedAttachmentsByAttribute
     * @throws Forbidden
     */
    private function prepareItemValueMap(
        Entity $entity,
        Data $data,
        array $copyFieldList,
        array $boundOriginalAttachmentEntityIdMap,
        array &$usedOriginalAttachmentIdsByAttribute,
        array &$copiedAttachmentsByAttribute,
    ): stdClass {

        $dataModified = $this->copy(
            $entity->getEntityType(),
            $data,
            $copyFieldList,
            $boundOriginalAttachmentEntityIdMap,
            $usedOriginalAttachmentIdsByAttribute,
            $copiedAttachmentsByAttribute,
        );

        $values = $this->valueMapPreparator->prepare($entity, $dataModified);

        return ObjectUtil::clone($values);
    }

    /**
     * @param string[] $copyFieldList
     * @param array<string, string> $boundOriginalAttachmentEntityIdMap
     * @param array<string, list<string>> $usedOriginalAttachmentIdsByAttribute
     * @param array<string, list<Attachment>> $copiedAttachmentsByAttribute
     * @throws Forbidden
     */
    private function copy(
        string $entityType,
        Data $data,
        array $copyFieldList,
        array $boundOriginalAttachmentEntityIdMap,
        array &$usedOriginalAttachmentIdsByAttribute,
        array &$copiedAttachmentsByAttribute,
    ): Data {

        if (!count($copyFieldList)) {
            return $data;
        }

        /** @var array<string, true> $claimedOriginalAttachmentIds */
        $claimedOriginalAttachmentIds = [];

        foreach ($copyFieldList as $field) {
            $type = $this->fieldUtil->getEntityTypeFieldParam($entityType, $field, 'type');

            if ($type === FieldType::FILE || $type === FieldType::IMAGE) {
                $data = $this->copyFileField(
                    $field,
                    $data,
                    $entityType,
                    $boundOriginalAttachmentEntityIdMap,
                    $claimedOriginalAttachmentIds,
                    $usedOriginalAttachmentIdsByAttribute,
                    $copiedAttachmentsByAttribute,
                );

                continue;
            }

            if ($type === FieldType::ATTACHMENT_MULTIPLE) {
                $data = $this->copyAttachmentMultipleField(
                    $field,
                    $data,
                    $entityType,
                    $boundOriginalAttachmentEntityIdMap,
                    $claimedOriginalAttachmentIds,
                    $usedOriginalAttachmentIdsByAttribute,
                    $copiedAttachmentsByAttribute,
                );
            }
        }

        return $data;
    }

    /**
     * @param array<string, string> $boundOriginalAttachmentEntityIdMap
     * @param array<string, true> $claimedOriginalAttachmentIds
     * @param array<string, list<string>> $usedOriginalAttachmentIdsByAttribute
     * @param array<string, list<Attachment>> $copiedAttachmentsByAttribute
     * @throws Forbidden
     */
    private function copyFileField(
        string $field,
        Data $data,
        ?string $entityType = null,
        array $boundOriginalAttachmentEntityIdMap = [],
        array &$claimedOriginalAttachmentIds = [],
        array &$usedOriginalAttachmentIdsByAttribute = [],
        array &$copiedAttachmentsByAttribute = [],
    ): Data {

        $attribute = $field . 'Id';

        if ($data->getAction($attribute) !== Action::UPDATE) {
            return $data;
        }

        $id = $data->getValue($attribute);

        if ($id === null) {
            return $data;
        }

        if (!is_string($id) || $id === '') {
            throw new Forbidden("Invalid attachment ID for field '$field'.");
        }

        if (
            $entityType !== null &&
            !array_key_exists($id, $boundOriginalAttachmentEntityIdMap) &&
            !array_key_exists($id, $claimedOriginalAttachmentIds)
        ) {
            $claimedOriginalAttachmentIds[$id] = true;
            $usedOriginalAttachmentIdsByAttribute[$attribute][] = $id;

            return $data;
        }

        $attachment = $this->fetchAndCheckSourceAttachment(
            $entityType,
            $field,
            $id,
            $boundOriginalAttachmentEntityIdMap,
        );

        $copiedAttachment = $this->createCopiedAttachment($attachment, $field);
        $copiedAttachmentsByAttribute[$attribute][] = $copiedAttachment;

        return $data->with($attribute, $copiedAttachment->getId());
    }

    /**
     * @param array<string, string> $boundOriginalAttachmentEntityIdMap
     * @param array<string, true> $claimedOriginalAttachmentIds
     * @param array<string, list<string>> $usedOriginalAttachmentIdsByAttribute
     * @param array<string, list<Attachment>> $copiedAttachmentsByAttribute
     * @throws Forbidden
     */
    private function copyAttachmentMultipleField(
        string $field,
        Data $data,
        ?string $entityType = null,
        array $boundOriginalAttachmentEntityIdMap = [],
        array &$claimedOriginalAttachmentIds = [],
        array &$usedOriginalAttachmentIdsByAttribute = [],
        array &$copiedAttachmentsByAttribute = [],
    ): Data {

        $attribute = $field . 'Ids';

        if (!in_array($data->getAction($attribute), [Action::UPDATE, Action::ADD], true)) {
            return $data;
        }

        $ids = $data->getValue($attribute) ?? [];

        if (!is_array($ids)) {
            throw new Forbidden("Invalid attachment-multiple IDs for field '$field'.");
        }

        if (!count($ids)) {
            return $data;
        }

        /** @var list<string> $uniqueIds */
        $uniqueIds = [];
        /** @var array<string, true> $seenIds */
        $seenIds = [];
        $hasDuplicates = false;

        foreach ($ids as $id) {
            if (!is_string($id) || $id === '') {
                throw new Forbidden("Invalid attachment ID for field '$field'.");
            }

            if (isset($seenIds[$id])) {
                $hasDuplicates = true;

                continue;
            }

            $seenIds[$id] = true;
            $uniqueIds[] = $id;
        }

        $resultIds = [];
        $hasCopied = false;

        foreach ($uniqueIds as $id) {
            if (
                $entityType !== null &&
                !array_key_exists($id, $boundOriginalAttachmentEntityIdMap) &&
                !array_key_exists($id, $claimedOriginalAttachmentIds)
            ) {
                $claimedOriginalAttachmentIds[$id] = true;
                $usedOriginalAttachmentIdsByAttribute[$attribute][] = $id;
                $resultIds[] = $id;

                continue;
            }

            $attachment = $this->fetchAndCheckSourceAttachment(
                $entityType,
                $field,
                $id,
                $boundOriginalAttachmentEntityIdMap,
            );

            $copiedAttachment = $this->createCopiedAttachment($attachment, $field);
            $copiedAttachmentsByAttribute[$attribute][] = $copiedAttachment;

            $resultIds[] = $copiedAttachment->getId();
            $hasCopied = true;
        }

        if (!$hasCopied && !$hasDuplicates) {
            return $data;
        }

        return $data->with($attribute, $resultIds);
    }

    private function createCopiedAttachment(Attachment $source, string $field): Attachment
    {
        /** @var AttachmentRepository $attachmentRepository */
        $attachmentRepository = $this->entityManager->getRepository(Attachment::ENTITY_TYPE);

        $copiedAttachment = $attachmentRepository->getNew();

        $copiedAttachment
            ->setSourceId($source->getSourceId())
            ->setStorage($source->getStorage() ?: EspoUploadDir::NAME)
            ->setName($source->getName())
            ->setType($source->getType())
            ->setSize($source->getSize())
            ->setRole($source->getRole())
            ->setTargetField($field);

        $storageFilePath = $source->get('storageFilePath');

        if (is_string($storageFilePath) && $storageFilePath !== '') {
            $copiedAttachment->set('storageFilePath', $storageFilePath);
        }

        $this->entityManager->saveEntity($copiedAttachment, [
            SaveOption::CREATED_BY_ID => $this->user->getId(),
        ]);

        return $copiedAttachment;
    }

    /**
     * @param array<string, string> $boundOriginalAttachmentEntityIdMap
     * @throws Forbidden
     */
    private function fetchAndCheckSourceAttachment(
        ?string $entityType,
        string $field,
        string $id,
        array $boundOriginalAttachmentEntityIdMap,
    ): Attachment {

        $attachment = $this->entityManager->getRDBRepositoryByClass(Attachment::class)->getById($id);

        if (!$attachment) {
            throw new Forbidden("Attachment '$id' not found.");
        }

        if ($attachment->isBeingUploaded()) {
            throw new Forbidden("Attachment '$id' is being uploaded.");
        }

        if (!$this->acl->checkEntityRead($attachment)) {
            throw new Forbidden("No access to attachment '$id'.");
        }

        $role = $attachment->getRole();

        if ($role !== null && $role !== '' && $role !== Attachment::ROLE_ATTACHMENT) {
            throw new Forbidden("Attachment '$id' has disallowed role.");
        }

        $parentType = $attachment->getParentType();

        if ($entityType !== null && $parentType !== null && $parentType !== '' && $parentType !== $entityType) {
            throw new Forbidden("Attachment '$id' parent type mismatch.");
        }

        $relatedType = $attachment->getRelatedType();

        if ($entityType !== null && $relatedType !== null && $relatedType !== '' && $relatedType !== $entityType) {
            throw new Forbidden("Attachment '$id' related type mismatch.");
        }

        $targetField = $attachment->getTargetField();

        if ($targetField !== null && $targetField !== '' && $targetField !== $field) {
            throw new Forbidden("Attachment '$id' target field mismatch.");
        }

        $boundEntityId = $boundOriginalAttachmentEntityIdMap[$id] ?? null;

        $parentId = $attachment->getParentId();

        if ($parentId !== null && $parentId !== '' && $parentId !== $boundEntityId) {
            throw new Forbidden("Attachment '$id' is already linked to another parent record.");
        }

        $relatedId = $attachment->getRelatedId();

        if ($relatedId !== null && $relatedId !== '' && $relatedId !== $boundEntityId) {
            throw new Forbidden("Attachment '$id' is already linked to another related record.");
        }

        return $attachment;
    }

    /**
     * @param Attachment[] $attachmentList
     */
    private function removeCopiedAttachments(array $attachmentList): void
    {
        foreach ($attachmentList as $attachment) {
            try {
                $this->entityManager->removeEntity($attachment);
            } catch (Exception $e) {
                $this->log->warning("Mass update failed to remove copied attachment '{id}'.", [
                    'exception' => $e,
                    'id' => $attachment->hasId() ? $attachment->getId() : null,
                ]);
            }
        }
    }

    private function isAttachmentIdRetainedInValues(
        stdClass $values,
        string $attribute,
        string $attachmentId,
    ): bool {
        if (!property_exists($values, $attribute)) {
            return false;
        }

        $value = $values->$attribute;

        if (is_string($value)) {
            return $value === $attachmentId;
        }

        if (is_array($value)) {
            return in_array($attachmentId, $value, true);
        }

        return false;
    }

    /**
     * @return string[]
     */
    private function detectFieldToCopyList(string $entityType, Data $data): array
    {
        $resultFieldList = [];

        $singleFieldList = array_merge(
            $this->fieldUtil->getFieldByTypeList($entityType, FieldType::FILE),
            $this->fieldUtil->getFieldByTypeList($entityType, FieldType::IMAGE),
        );

        foreach ($singleFieldList as $field) {
            if ($this->hasFieldActionToCopy($entityType, $field, $data, [Action::UPDATE])) {
                $resultFieldList[] = $field;
            }
        }

        $multipleFieldList = $this->fieldUtil->getFieldByTypeList($entityType, FieldType::ATTACHMENT_MULTIPLE);

        foreach ($multipleFieldList as $field) {
            if ($this->hasFieldActionToCopy($entityType, $field, $data, [Action::UPDATE, Action::ADD])) {
                $resultFieldList[] = $field;
            }
        }

        return $resultFieldList;
    }

    /**
     * @param string[] $allowedActionList
     */
    private function hasFieldActionToCopy(
        string $entityType,
        string $field,
        Data $data,
        array $allowedActionList,
    ): bool {
        $actualAttributeList = $this->fieldUtil->getActualAttributeList($entityType, $field);

        foreach ($actualAttributeList as $attribute) {
            $value = $data->getValue($attribute);

            if (
                in_array($data->getAction($attribute), $allowedActionList, true) &&
                $value !== null &&
                $value !== []
            ) {
                return true;
            }
        }

        return false;
    }

    private function filterDisabledFields(string $entityType, stdClass $values): void
    {
        $fieldDefsList = array_filter(
            $this->entityManager
                ->getDefs()
                ->getEntity($entityType)
                ->getFieldList(),
            fn ($it) => $it->getParam('massUpdateDisabled')
        );

        foreach ($fieldDefsList as $fieldDefs) {
            foreach ($this->fieldUtil->getActualAttributeList($entityType, $fieldDefs->getName()) as $attribute) {
                unset($values->$attribute);
            }
        }
    }
}
