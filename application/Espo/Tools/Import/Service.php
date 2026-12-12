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

namespace Espo\Tools\Import;

use Espo\Core\Name\Field;
use Exception;
use GuzzleHttp\Psr7\Utils as Psr7Utils;

use Espo\Core\Record\ActionHistory\Action;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\DeleteBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Type\RelationType;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Entities\ImportEntity as ImportEntityEntity;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Entities\ImportError;
use Espo\ORM\Collection;
use Espo\ORM\EntityManager;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\Attachment;

use DateTime;
use ReflectionMethod;
use RuntimeException;

class Service
{
    private const REVERT_PERMANENTLY_REMOVE_PERIOD_DAYS = 2;
    private const int BATCH_SIZE = 200;

    public function __construct(
        private ImportFactory $factory,
        private ServiceContainer $recordServiceContainer,
        private EntityManager $entityManager,
        private Acl $acl,
        private FileStorageManager $fileStorageManager
    ) {}

    /**
     * @param string[] $attributeList
     * @param string $attachmentId
     * @throws Forbidden
     * @throws Error
     */
    public function import(
        string $entityType,
        array $attributeList,
        string $attachmentId,
        Params $params
    ): Result {

        if (!$this->acl->checkScope(ImportEntity::ENTITY_TYPE)) {
            throw new Forbidden("No access to Import scope.");
        }

        if (!$this->acl->check($entityType, Table::ACTION_CREATE)) {
            throw new Forbidden("No create access for '$entityType'.");
        }

        $result = $this->factory
            ->create()
            ->setEntityType($entityType)
            ->setAttributeList($attributeList)
            ->setAttachmentId($attachmentId)
            ->setParams($params)
            ->run();

        $id = $result->getId();

        if ($id) {
            $import = $this->entityManager->getEntityById(ImportEntity::ENTITY_TYPE, $id);

            if ($import) {
                $this->recordServiceContainer
                    ->get(ImportEntity::ENTITY_TYPE)
                    ->processActionHistoryRecord(Action::CREATE, $import);
            }
        }

        return $result;
    }

    /**
     * @throws Forbidden
     * @throws Error
     */
    public function importContentsWithParamsId(string $contents, string $importParamsId): Result
    {
        if (!$contents) {
            throw new Error("Contents is empty.");
        }

        /** @var ?ImportEntity $source */
        $source = $this->entityManager->getEntityById(ImportEntity::ENTITY_TYPE, $importParamsId);

        if (!$source) {
            throw new Error("Import '$importParamsId' not found.");
        }

        $entityType = $source->getTargetEntityType();
        $attributeList = $source->getTargetAttributeList() ?? [];

        if (!$entityType) {
            throw new Error("No entity-type.");
        }

        $params = $source->getParams()
            ->withIdleMode(false)
            ->withManualMode(false);

        $attachmentId = $this->uploadFile($contents);

        return $this->import($entityType, $attributeList, $attachmentId, $params);
    }

    /**
     * @throws Forbidden
     * @throws Error
     * @throws NotFound
     */
    public function importById(string $id, bool $startFromLastIndex = false, bool $forceResume = false): Result
    {
        /** @var ?ImportEntity $import */
        $import = $this->entityManager->getEntityById(ImportEntity::ENTITY_TYPE, $id);

        if (!$import) {
            throw new NotFound("Import '$id' not found.");
        }

        $status = $import->getStatus();

        if ($status !== ImportEntity::STATUS_STANDBY) {
            if (!in_array($status, [ImportEntity::STATUS_IN_PROCESS, ImportEntity::STATUS_FAILED])) {
                throw new Forbidden("Can't run import with '$status' status.");
            }

            if (!$forceResume) {
                throw new Forbidden("Import has '$status' status. Use -r flag to force resume.");
            }
        }

        $entityType = $import->getTargetEntityType();
        $attributeList = $import->getTargetAttributeList() ?? [];

        if (!$entityType) {
            throw new Error("No entity-type.");
        }

        $params = $import->getParams()
            ->withStartFromLastIndex($startFromLastIndex)
            ->withIdleMode(false);

        $attachmentId = $import->getFileId();

        if (!$attachmentId) {
            throw new Error("No file-id.");
        }

        return $this->factory
            ->create()
            ->setEntityType($entityType)
            ->setAttributeList($attributeList)
            ->setAttachmentId($attachmentId)
            ->setParams($params)
            ->setId($id)
            ->run();
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    public function revert(string $id): void
    {
        if (!$this->acl->checkScope(ImportEntity::ENTITY_TYPE)) {
            throw new Forbidden("No access to Import scope.");
        }

        /** @var ?ImportEntity $import */
        $import = $this->entityManager->getEntityById(ImportEntity::ENTITY_TYPE, $id);

        if (!$import) {
            throw new NotFound("Could not find import record.");
        }

        if (!$this->acl->checkEntityDelete($import)) {
            throw new Forbidden("No access to import record.");
        }

        $targetEntityType = $import->getTargetEntityType();

        if ($targetEntityType && !$this->acl->check($targetEntityType, Table::ACTION_DELETE)) {
            throw new Forbidden("No delete access for '$targetEntityType'.");
        }

        $importEntityList = $this->entityManager
            ->getRDBRepository(ImportEntityEntity::ENTITY_TYPE)
            ->sth()
            ->where([
                'importId' => $import->getId(),
                'isImported' => true,
            ])
            ->find();

        $removeFromDb = false;

        $createdAt = $import->get(Field::CREATED_AT);

        if ($createdAt) {
            $dtNow = new DateTime();

            try {
                $createdAtDt = new DateTime($createdAt);
            } catch (Exception $e) {
                throw new RuntimeException($e->getMessage());
            }

            $dayDiff = ($dtNow->getTimestamp() - $createdAtDt->getTimestamp()) / 60 / 60 / 24;

            if ($dayDiff < self::REVERT_PERMANENTLY_REMOVE_PERIOD_DAYS) {
                $removeFromDb = true;
            }
        }

        [$deletedCount, $skippedCount] = $this->removeImportedEntities(
            $import->getId(),
            $importEntityList,
            $removeFromDb,
        );

        if ($deletedCount === 0 && $skippedCount > 0) {
            throw new Forbidden("No delete access to imported records.");
        }

        if ($skippedCount === 0) {
            $this->entityManager->removeEntity($import);

            $this->recordServiceContainer
                ->get(ImportEntity::ENTITY_TYPE)
                ->processActionHistoryRecord(Action::DELETE, $import);
        }
    }

    /**
     * @param Collection<Entity> $importEntityList
     * @return array{int, int}
     */
    private function removeImportedEntities(
        string $importId,
        Collection $importEntityList,
        bool $removeFromDb,
    ): array {
        /** @var array<string, array<string, string>> $chunkByEntityType */
        $chunkByEntityType = [];
        $chunkSize = 0;
        /** @var array<string, bool> $defaultDeleteFromDbMap */
        $defaultDeleteFromDbMap = [];
        $deletedCount = 0;
        $skippedCount = 0;

        foreach ($importEntityList as $importEntity) {
            $entityType = $importEntity->get('entityType');
            $entityId = $importEntity->get('entityId');

            if (
                !is_string($entityType) ||
                $entityType === '' ||
                !is_string($entityId) ||
                $entityId === ''
            ) {
                continue;
            }

            if (!$this->entityManager->hasRepository($entityType)) {
                continue;
            }

            $idKey = "\0" . $entityId;

            if (isset($chunkByEntityType[$entityType][$idKey])) {
                continue;
            }

            $chunkByEntityType[$entityType][$idKey] = $entityId;
            $chunkSize++;

            if ($chunkSize >= self::BATCH_SIZE) {
                $this->removeImportedEntityChunk(
                    $importId,
                    $chunkByEntityType,
                    $removeFromDb,
                    $defaultDeleteFromDbMap,
                    $deletedCount,
                    $skippedCount,
                );

                $chunkByEntityType = [];
                $chunkSize = 0;
            }
        }

        if ($chunkByEntityType !== []) {
            $this->removeImportedEntityChunk(
                $importId,
                $chunkByEntityType,
                $removeFromDb,
                $defaultDeleteFromDbMap,
                $deletedCount,
                $skippedCount,
            );
        }

        return [$deletedCount, $skippedCount];
    }

    /**
     * @param array<string, array<string, string>> $chunkByEntityType
     * @param array<string, bool> $defaultDeleteFromDbMap
     */
    private function removeImportedEntityChunk(
        string $importId,
        array $chunkByEntityType,
        bool $removeFromDb,
        array &$defaultDeleteFromDbMap,
        int &$deletedCount,
        int &$skippedCount,
    ): void {
        foreach ($chunkByEntityType as $entityType => $entityIdMap) {
            $uniqueIds = array_values($entityIdMap);

            if ($uniqueIds === []) {
                continue;
            }

            $repository = $this->entityManager->getRepository($entityType);

            if (!$repository instanceof RDBRepository) {
                continue;
            }

            $entityList = $repository
                ->where([Attribute::ID => $uniqueIds])
                ->find();

            /** @var array<string, Entity> $foundById */
            $foundById = [];
            $returnedCount = 0;
            $unmatchedReturnedCount = 0;
            $hasNonAsciiReturned = false;
            /** @var array<string, true> $returnedFoldedSet */
            $returnedFoldedSet = [];
            /** @var array<string, true> $returnedTrimmedSet */
            $returnedTrimmedSet = [];

            foreach ($entityList as $entity) {
                if (!$entity->hasId()) {
                    continue;
                }

                $canonicalId = $entity->getId();
                $exactKey = "\0" . $canonicalId;
                $foundById[$exactKey] = $entity;
                $returnedCount++;

                if (!array_key_exists($exactKey, $entityIdMap)) {
                    $unmatchedReturnedCount++;
                }

                if (!$hasNonAsciiReturned && preg_match('/[^\x20-\x7E]/', $canonicalId) === 1) {
                    $hasNonAsciiReturned = true;
                }

                $returnedFoldedSet["\0" . mb_strtolower($canonicalId, 'UTF-8')] = true;
                $returnedTrimmedSet["\0" . mb_strtolower(rtrim($canonicalId, ' '), 'UTF-8')] = true;
            }

            /** @var list<Entity> $foundEntities */
            $foundEntities = [];
            /** @var array<string, true> $seenCanonicalKeys */
            $seenCanonicalKeys = [];
            /** @var array<string, list<string>> $requestedIdsByCanonicalKey */
            $requestedIdsByCanonicalKey = [];

            foreach ($uniqueIds as $entityId) {
                $idKey = "\0" . $entityId;
                $entity = $foundById[$idKey] ?? null;

                if (
                    $entity === null &&
                    $returnedCount > 0 &&
                    $this->shouldFallbackCollationLookup(
                        $entityId,
                        $unmatchedReturnedCount,
                        $hasNonAsciiReturned,
                        $returnedFoldedSet,
                        $returnedTrimmedSet,
                    )
                ) {
                    $fallbackEntity = $repository->getById($entityId);

                    if ($fallbackEntity instanceof Entity && $fallbackEntity->hasId()) {
                        $entity = $fallbackEntity;
                    }
                }

                if ($entity === null) {
                    continue;
                }

                $canonicalKey = "\0" . $entity->getId();
                $requestedIdsByCanonicalKey[$canonicalKey][] = $entityId;

                if (isset($seenCanonicalKeys[$canonicalKey])) {
                    continue;
                }

                $seenCanonicalKeys[$canonicalKey] = true;
                $foundEntities[] = $entity;
            }

            if ($foundEntities === []) {
                continue;
            }

            /** @var list<string> $removedIds */
            $removedIds = [];
            /** @var array<string, string> $removedImportEntityIdMap */
            $removedImportEntityIdMap = [];

            try {
                foreach ($foundEntities as $entity) {
                    if (!$this->acl->checkEntityDelete($entity)) {
                        $skippedCount++;

                        continue;
                    }

                    $this->entityManager->removeEntity($entity, [
                        SaveOption::NO_STREAM => true,
                        SaveOption::NO_NOTIFICATIONS => true,
                        SaveOption::SILENT => true,
                        SaveOption::IMPORT => true,
                    ]);

                    $canonicalId = $entity->getId();
                    $canonicalKey = "\0" . $canonicalId;
                    $removedIds[] = $canonicalId;
                    $removedImportEntityIdMap[$canonicalKey] = $canonicalId;

                    foreach ($requestedIdsByCanonicalKey[$canonicalKey] ?? [] as $requestedId) {
                        $removedImportEntityIdMap["\0" . $requestedId] = $requestedId;
                    }

                    $deletedCount++;
                }
            } finally {
                if ($removedIds !== []) {
                    if ($removeFromDb) {
                        $this->deleteRelationsByIds($entityType, $removedIds);
                        $this->deleteEntitiesFromDb(
                            $repository,
                            $entityType,
                            $removedIds,
                            $defaultDeleteFromDbMap,
                        );
                    }

                    $removedImportEntityIds = array_values($removedImportEntityIdMap);

                    if ($removedImportEntityIds !== []) {
                        $this->deleteImportEntityRecords($importId, $entityType, $removedImportEntityIds);
                    }
                }
            }
        }
    }

    /**
     * Conservative guard for triggering DB-native single-ID fallback when a batch IN() query
     * returned rows that did not match a requested ID by exact binary key (e.g. MariaDB
     * CI/AI/PAD-SPACE collations). Never guesses in PHP so PostgreSQL CS isolation is preserved.
     *
     * @param array<string, true> $returnedFoldedSet
     * @param array<string, true> $returnedTrimmedSet
     */
    private function shouldFallbackCollationLookup(
        string $requestedId,
        int $unmatchedReturnedCount,
        bool $hasNonAsciiReturned,
        array $returnedFoldedSet,
        array $returnedTrimmedSet,
    ): bool {
        if ($unmatchedReturnedCount > 0 || $hasNonAsciiReturned) {
            return true;
        }

        if (preg_match('/[^\x20-\x7E]/', $requestedId) === 1) {
            return true;
        }

        if (isset($returnedFoldedSet["\0" . mb_strtolower($requestedId, 'UTF-8')])) {
            return true;
        }

        return isset($returnedTrimmedSet["\0" . mb_strtolower(rtrim($requestedId, ' '), 'UTF-8')]);
    }

    /**
     * @param non-empty-list<string> $ids
     */
    private function deleteImportEntityRecords(string $importId, string $entityType, array $ids): void
    {
        $delete = DeleteBuilder::create()
            ->from(ImportEntityEntity::ENTITY_TYPE)
            ->where([
                'importId' => $importId,
                'entityType' => $entityType,
                'entityId' => $ids,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($delete);
    }

    /**
     * @param non-empty-list<string> $ids
     */
    private function deleteRelationsByIds(string $entityType, array $ids): void
    {
        $relationDefsList = $this->entityManager
            ->getDefs()
            ->getEntity($entityType)
            ->getRelationList();

        foreach ($relationDefsList as $relationDefs) {
            if ($relationDefs->getType() !== RelationType::MANY_MANY) {
                continue;
            }

            if (!$relationDefs->hasRelationshipName() || !$relationDefs->hasMidKey()) {
                continue;
            }

            $relationshipName = $relationDefs->getRelationshipName();
            $midKey = $relationDefs->getMidKey();

            if ($relationshipName === '' || $midKey === '') {
                continue;
            }

            $middleEntityType = ucfirst($relationshipName);

            $deleteBuilder = DeleteBuilder::create()
                ->from($middleEntityType);

            $conditions = $relationDefs->getConditions();

            if ($conditions !== []) {
                $deleteBuilder->where($conditions);
            }

            $deleteQuery = $deleteBuilder
                ->where([$midKey => $ids])
                ->build();

            $this->entityManager
                ->getQueryExecutor()
                ->execute($deleteQuery);
        }
    }

    /**
     * @param RDBRepository<Entity> $repository
     * @param non-empty-list<string> $ids
     * @param array<string, bool> $defaultDeleteFromDbMap
     */
    private function deleteEntitiesFromDb(
        RDBRepository $repository,
        string $entityType,
        array $ids,
        array &$defaultDeleteFromDbMap,
    ): void {
        if (!array_key_exists($entityType, $defaultDeleteFromDbMap)) {
            $defaultDeleteFromDbMap[$entityType] = $this->usesDefaultDeleteFromDb($repository);
        }

        if ($defaultDeleteFromDbMap[$entityType]) {
            $deleteQuery = DeleteBuilder::create()
                ->from($entityType)
                ->where([Attribute::ID => $ids])
                ->build();

            $this->entityManager
                ->getQueryExecutor()
                ->execute($deleteQuery);

            return;
        }

        foreach ($ids as $id) {
            $repository->deleteFromDb($id);
        }
    }

    /**
     * @param RDBRepository<Entity> $repository
     */
    private function usesDefaultDeleteFromDb(RDBRepository $repository): bool
    {
        $deleteFromDbMethod = new ReflectionMethod($repository, 'deleteFromDb');
        $getMapperMethod = new ReflectionMethod($repository, 'getMapper');

        return $deleteFromDbMethod->getDeclaringClass()->getName() === RDBRepository::class &&
            $getMapperMethod->getDeclaringClass()->getName() === RDBRepository::class;
    }

    /**
     * @return string Attachment ID.
     * @throws Forbidden
     */
    public function uploadFile(string $contents): string
    {
        if (!$this->acl->checkScope(ImportEntity::ENTITY_TYPE)) {
            throw new Forbidden("No access to Import scope.");
        }

        $attachment = $this->entityManager->getRDBRepositoryByClass(Attachment::class)->getNew();

        $attachment->setType('text/csv');
        $attachment->setRole(Import::FILE_ROLE);
        $attachment->setName('import-file.csv');
        $attachment->setContents($contents);

        $this->entityManager->saveEntity($attachment);

        return $attachment->getId();
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    public function removeDuplicates(string $id): void
    {
        if (!$this->acl->checkScope(ImportEntity::ENTITY_TYPE)) {
            throw new Forbidden("No access to Import scope.");
        }

        /** @var ?ImportEntity $import */
        $import = $this->entityManager->getEntityById(ImportEntity::ENTITY_TYPE, $id);

        if (!$import) {
            throw new NotFound("Import '$id' not found.");
        }

        if (!$this->acl->checkEntityDelete($import)) {
            throw new Forbidden("No delete access.");
        }

        $targetEntityType = $import->getTargetEntityType();

        if ($targetEntityType && !$this->acl->check($targetEntityType, Table::ACTION_DELETE)) {
            throw new Forbidden("No delete access for '$targetEntityType'.");
        }

        $importEntityList = $this->entityManager
            ->getRDBRepository(ImportEntityEntity::ENTITY_TYPE)
            ->sth()
            ->where([
                'importId' => $import->getId(),
                'isDuplicate' => true,
            ])
            ->find();

        [$deletedCount, $skippedCount] = $this->removeImportedEntities(
            $import->getId(),
            $importEntityList,
            true,
        );

        if ($deletedCount === 0 && $skippedCount > 0) {
            throw new Forbidden("No delete access to duplicate records.");
        }
    }

    /**
     * @throws NotFound
     * @throws Forbidden
     */
    public function unmarkAsDuplicate(string $importId, string $entityType, string $entityId): void
    {
        if (!$this->acl->checkScope(ImportEntity::ENTITY_TYPE)) {
            throw new Forbidden("No access to Import scope.");
        }

        $entity = $this->entityManager
            ->getRDBRepository(ImportEntityEntity::ENTITY_TYPE)
            ->where([
                'importId' => $importId,
                'entityType' => $entityType,
                'entityId' => $entityId,
            ])
            ->findOne();

        if (!$entity) {
            throw new NotFound();
        }

        $this->getImport($importId);

        $entity->set('isDuplicate', false);

        $this->entityManager->saveEntity($entity);
    }

    /**
     * @param string $importId An import ID.
     * @return ?string An attachment ID.
     * @throws NotFound
     * @throws Forbidden
     */
    public function exportErrors(string $importId): ?string
    {
        $import = $this->getImport($importId);

        $count = $this->entityManager
            ->getRDBRepositoryByClass(ImportEntity::class)
            ->getRelation($import, 'errors')
            ->count();

        if ($count === 0) {
            return null;
        }

        $importAttachmentId = $import->getFileId();

        if (!$importAttachmentId) {
            throw new RuntimeException("No import file ID.");
        }

        $importAttachment = $this->entityManager
            ->getRepositoryByClass(Attachment::class)
            ->getById($importAttachmentId);

        if (!$importAttachment) {
            throw new RuntimeException("No import attachment.");
        }

        $rawContents = $this->fileStorageManager->getContents($importAttachment);
        $contentsPrepared = CsvRowReader::prepareContents($rawContents);

        $importParams = $import->getParams();
        $delimiter = CsvRowReader::resolveDelimiter($importParams);
        $enclosure = CsvRowReader::resolveEnclosure($importParams);

        if (strlen($delimiter) !== 1 || $delimiter === "\n" || $delimiter === "\r") {
            $delimiter = CsvRowReader::DEFAULT_DELIMITER;
        }

        if (
            strlen($enclosure) !== 1 ||
            $enclosure === "\n" ||
            $enclosure === "\r" ||
            $enclosure === $delimiter
        ) {
            $enclosure = $delimiter === CsvRowReader::DEFAULT_TEXT_QUALIFIER ?
                "'" :
                CsvRowReader::DEFAULT_TEXT_QUALIFIER;
        }

        $resource = fopen('php://temp', 'w+');

        if ($resource === false) {
            throw new RuntimeException("Could not open temp.");
        }

        $stream = Psr7Utils::streamFor($resource);

        /** @var Collection<ImportError> $errorList */
        $errorList = $this->entityManager
            ->getRDBRepositoryByClass(ImportEntity::class)
            ->getRelation($import, 'errors')
            ->sth()
            ->select(['exportRowIndex', 'rowIndex'])
            ->order('rowIndex')
            ->find();

        $errorRowIndexMap = [];
        $maxErrorRowIndex = -1;

        foreach ($errorList as $error) {
            $idx = $error->getRowIndex();
            $errorRowIndexMap[$idx] = true;

            if ($idx > $maxErrorRowIndex) {
                $maxErrorRowIndex = $idx;
            }
        }

        $hasHeader = $importParams->headerRow();
        $offset = 0;
        $contentsLength = strlen($contentsPrepared);
        $rowIndex = -1;

        while (
            ($rawRecord = CsvRowReader::readRawRecord(
                $contentsPrepared,
                $offset,
                $contentsLength,
                $delimiter,
                $enclosure
            )) !== null
        ) {
            $rowIndex++;

            $shouldWrite =
                ($hasHeader && $rowIndex === 0) ||
                isset($errorRowIndexMap[$rowIndex]);

            if ($shouldWrite) {
                if (!str_ends_with($rawRecord, "\n")) {
                    $rawRecord .= "\n";
                }

                $stream->write($rawRecord);
            }

            if ($rowIndex >= $maxErrorRowIndex) {
                break;
            }
        }

        $name = 'Errors_' . substr($importAttachment->getName() ?? '', 0, -4) . '.csv';

        $attachment = $this->entityManager->getRepositoryByClass(Attachment::class)->getNew();

        $attachment->setRole(Attachment::ROLE_EXPORT_FILE);
        $attachment->setType('text/csv');
        $attachment->setName($name);
        $attachment->setSize($stream->getSize());

        $this->entityManager->saveEntity($attachment);

        $this->fileStorageManager->putStream($attachment, $stream);

        fclose($resource);

        return $attachment->getId();
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function getImport(string $importId): ImportEntity
    {
        $import = $this->entityManager->getRepositoryByClass(ImportEntity::class)->getById($importId);

        if (!$import) {
            throw new NotFound();
        }

        if (!$this->acl->checkEntityRead($import)) {
            throw new Forbidden("No access to the import record.");
        }

        return $import;
    }
}
