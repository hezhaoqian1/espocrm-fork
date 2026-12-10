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

use Espo\Core\Acl\Exceptions\Restricted;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Name\Field;
use Espo\Entities\User;
use Exception;
use GuzzleHttp\Psr7\Utils as Psr7Utils;

use Espo\Core\Record\ActionHistory\Action;
use Espo\ORM\Entity;
use Espo\ORM\Query\DeleteBuilder;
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
use Espo\Tools\Import\Jobs\RunIdle;

use DateTime;
use SplFileObject;
use RuntimeException;
use Throwable;

class Service
{
    private const REVERT_PERMANENTLY_REMOVE_PERIOD_DAYS = 2;

    public function __construct(
        private ImportFactory $factory,
        private ServiceContainer $recordServiceContainer,
        private EntityManager $entityManager,
        private Acl $acl,
        private FileStorageManager $fileStorageManager,
        private SystemRestriction $systemRestriction,
        private User $user,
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

        $this->assertImportActionAccess($entityType, $params);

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
        if (!$this->acl->checkScope(ImportEntity::ENTITY_TYPE)) {
            throw new Forbidden("No access to Import scope.");
        }

        if (!$contents) {
            throw new Error("Contents is empty.");
        }

        try {
            $source = $this->getImport($importParamsId);
        } catch (NotFound) {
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

        $this->assertImportActionAccess($entityType, $params);

        $attachmentId = $this->uploadFile($contents);

        try {
            return $this->import($entityType, $attributeList, $attachmentId, $params);
        } catch (Throwable $e) {
            try {
                $attachment = $this->entityManager->getRepositoryByClass(Attachment::class)->getById($attachmentId);

                if ($attachment) {
                    $this->entityManager->removeEntity($attachment);
                }
            } catch (Throwable) {}

            throw $e;
        }
    }

    /**
     * @throws Forbidden
     */
    private function assertImportActionAccess(string $entityType, Params $params): void
    {
        if (!$this->acl->checkScope(ImportEntity::ENTITY_TYPE)) {
            throw new Forbidden("No access to Import scope.");
        }

        $action = $params->getAction() ?? Params::ACTION_CREATE;

        if (
            !in_array($action, [
                Params::ACTION_CREATE,
                Params::ACTION_CREATE_AND_UPDATE,
                Params::ACTION_UPDATE,
            ], true)
        ) {
            throw new Forbidden("Invalid import action '$action'.");
        }

        if (
            in_array($action, [Params::ACTION_CREATE, Params::ACTION_CREATE_AND_UPDATE], true) &&
            !$this->acl->check($entityType, Table::ACTION_CREATE)
        ) {
            throw new Forbidden("No create access for '$entityType'.");
        }

        if (
            in_array($action, [Params::ACTION_UPDATE, Params::ACTION_CREATE_AND_UPDATE], true) &&
            (
                !$this->acl->check($entityType, Table::ACTION_EDIT) ||
                !$this->acl->check($entityType, Table::ACTION_READ)
            )
        ) {
            throw new Forbidden("No edit access for '$entityType'.");
        }
    }

    /**
     * @throws Forbidden
     * @throws Error
     * @throws NotFound
     */
    public function importById(string $id, bool $startFromLastIndex = false, bool $forceResume = false): Result
    {
        if (!$this->acl->checkScope(ImportEntity::ENTITY_TYPE)) {
            throw new Forbidden("No access to Import scope.");
        }

        $import = $this->getImport($id);

        $createdById = $import->get('createdById');
        $runUser = $this->user;

        if (!$this->isAdminOrSystem()) {
            if (!is_string($createdById) || $createdById !== $this->user->getId()) {
                throw new Forbidden("No access to run this import record.");
            }
        } else if (is_string($createdById) && $createdById !== '' && $createdById !== $this->user->getId()) {
            if ($this->user->getScopes() !== null) {
                throw new Forbidden("Scope-restricted user cannot run another user's import.");
            }

            $creator = $this->entityManager
                ->getRDBRepositoryByClass(User::class)
                ->getById($createdById);

            if (!$creator) {
                throw new Forbidden("Import creator not found.");
            }

            if ($creator->isSuperAdmin() && !$this->user->isSuperAdmin() && !$this->user->isSystem()) {
                throw new Forbidden("No access to run super-admin import.");
            }

            if (!$creator->isSystem() && !$creator->isActive()) {
                throw new Forbidden("Import creator is not active.");
            }

            if (!$creator->isSystem()) {
                $runUser = $creator;
            }
        }

        $rawParams = $import->get('params');

        if (
            is_object($rawParams) &&
            isset($rawParams->{RunIdle::PARAM_USER_SCOPES}) &&
            is_array($rawParams->{RunIdle::PARAM_USER_SCOPES}) &&
            !$runUser->isSystem()
        ) {
            /** @var string[] $storedScopes */
            $storedScopes = array_values(array_filter(
                $rawParams->{RunIdle::PARAM_USER_SCOPES},
                'is_string'
            ));

            $currentScopes = $runUser->getScopes();
            $effectiveScopes = $currentScopes === null
                ? $storedScopes
                : array_values(array_intersect($currentScopes, $storedScopes));

            // Clone and clear FIELD_SCOPES so we never mutate the DI container User singleton
            // and never trigger User::setScopes()'s "Scopes are already set." LogicException.
            $runUser = clone $runUser;
            $runUser->clear(User::FIELD_SCOPES);
            $runUser->setScopes($effectiveScopes);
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
            ->withManualMode(false)
            ->withIdleMode(false);

        $attachmentId = $import->getFileId();

        if (!$attachmentId) {
            throw new Error("No file-id.");
        }

        return $this->factory
            ->create()
            ->setUser($runUser)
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

        if ($targetEntityType && !$this->acl->checkScope($targetEntityType, Table::ACTION_DELETE)) {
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

        if ($this->isAdminOrSystem()) {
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
        }

        $hasSkipped = false;

        foreach ($importEntityList as $importEntity) {
            $entityType = $importEntity->get('entityType');
            $entityId = $importEntity->get('entityId');

            if (!$entityType || !$entityId) {
                continue;
            }

            if (!$this->entityManager->hasRepository($entityType)) {
                continue;
            }

            $entity = $this->entityManager
                ->getRDBRepository($entityType)
                ->getById($entityId);

            if (!$entity) {
                continue;
            }

            if (!$this->acl->checkEntityDelete($entity)) {
                $hasSkipped = true;

                continue;
            }

            try {
                $this->systemRestriction->assertRemoval($entity);
            } catch (Restricted) {
                $hasSkipped = true;

                continue;
            }

            if ($removeFromDb) {
                $this->deleteRelations($entity);
            }

            $this->entityManager->removeEntity($entity, [
                SaveOption::NO_STREAM => true,
                SaveOption::NO_NOTIFICATIONS => true,
                SaveOption::SILENT => true,
                SaveOption::IMPORT => true,
            ]);

            if ($removeFromDb) {
                $this->entityManager
                    ->getRDBRepository($entityType)
                    ->deleteFromDb($entityId);
            }

            $this->entityManager->removeEntity($importEntity);
        }

        if (!$hasSkipped) {
            $this->entityManager->removeEntity($import);

            $this->recordServiceContainer
                ->get(ImportEntity::ENTITY_TYPE)
                ->processActionHistoryRecord(Action::DELETE, $import);
        }
    }

    private function deleteRelations(Entity $entity): void
    {
        $relationDefsList = $this->entityManager
            ->getDefs()
            ->getEntity($entity->getEntityType())
            ->getRelationList();

        foreach ($relationDefsList as $relationDefs) {
            if ($relationDefs->getType() !== RelationType::MANY_MANY) {
                continue;
            }

            $middleEntityType = ucfirst($relationDefs->getRelationshipName());

            $midKey = $relationDefs->getMidKey();

            $where = [$midKey => $entity->getId()];

            foreach ($relationDefs->getConditions() as $key => $value) {
                $where[$key] = $value;
            }

            $deleteQuery = DeleteBuilder::create()
                ->from($middleEntityType)
                ->where($where)
                ->build();

            $this->entityManager
                ->getQueryExecutor()
                ->execute($deleteQuery);
        }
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

        if ($targetEntityType && !$this->acl->checkScope($targetEntityType, Table::ACTION_DELETE)) {
            throw new Forbidden("No delete access for '$targetEntityType'.");
        }

        $removeFromDb = $this->isAdminOrSystem();

        $importEntityList = $this->entityManager
            ->getRDBRepository(ImportEntityEntity::ENTITY_TYPE)
            ->sth()
            ->where([
                'importId' => $import->getId(),
                'isDuplicate' => true,
            ])
            ->find();

        foreach ($importEntityList as $importEntity) {
            $entityType = $importEntity->get('entityType');
            $entityId = $importEntity->get('entityId');

            if (!$entityType || !$entityId) {
                continue;
            }

            if (!$this->entityManager->hasRepository($entityType)) {
                continue;
            }

            $entity = $this->entityManager
                ->getRDBRepository($entityType)
                ->getById($entityId);

            if (!$entity) {
                continue;
            }

            if (!$this->acl->checkEntityDelete($entity)) {
                continue;
            }

            try {
                $this->systemRestriction->assertRemoval($entity);
            } catch (Restricted) {
                continue;
            }

            if ($removeFromDb) {
                $this->deleteRelations($entity);
            }

            $this->entityManager->removeEntity($entity, [
                SaveOption::NO_STREAM => true,
                SaveOption::NO_NOTIFICATIONS => true,
                SaveOption::SILENT => true,
                SaveOption::IMPORT => true,
            ]);

            if ($removeFromDb) {
                $this->entityManager
                    ->getRDBRepository($entityType)
                    ->deleteFromDb($entityId);
            }

            $this->entityManager->removeEntity($importEntity);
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

        $import = $this->getImport($importId);

        if (!$this->acl->checkEntityDelete($import)) {
            throw new Forbidden("No access to import record.");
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
        if (!$this->acl->checkScope(ImportEntity::ENTITY_TYPE)) {
            throw new Forbidden("No access to Import scope.");
        }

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

        $filePath = $this->fileStorageManager->getLocalFilePath($importAttachment);

        $file = new SplFileObject($filePath);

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

        if ($import->getParams()->headerRow()) {
            $file->seek(0);

            /** @var string|false $line */
            $line = $file->current();

            if ($line === false) {
                throw new RuntimeException();
            }

            $stream->write($line);
        }

        foreach ($errorList as $error) {
            $file->seek($error->getRowIndex());

            /** @var string|false $line */
            $line = $file->current();

            if ($line === false) {
                throw new RuntimeException();
            }

            $stream->write($line);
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

    private function isAdminOrSystem(): bool
    {
        return $this->user->isSystem() || $this->acl->checkAdmin();
    }
}
