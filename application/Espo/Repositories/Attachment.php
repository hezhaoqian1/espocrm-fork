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

use Closure;
use Espo\Core\Exceptions\Conflict;
use Espo\ORM\Entity;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\Entities\Attachment as AttachmentEntity;
use Espo\Core\Repositories\Database;
use Espo\Core\FileStorage\Storages\EspoUploadDir;
use Espo\Core\Di;

use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

/**
 * @extends Database<AttachmentEntity>
 */
class Attachment extends Database implements
    Di\FileStorageManagerAware,
    Di\ConfigAware
{
    use Di\FileStorageManagerSetter;
    use Di\ConfigSetter;

    /** @var array<int, ?Closure(): void> */
    private array $pendingStoredCleanupStack = [];

    /** @var array<int, bool> */
    private array $explicitNewIdStack = [];

    /**
     * @param AttachmentEntity $entity
     * @param array<string, mixed> $options
     */
    public function save(Entity $entity, array $options = []): void
    {
        $rawSourceId = $entity->get('sourceId');
        $hasExplicitStorageTarget = $entity->isNew() && (
            ($entity->hasId() && $entity->getId() !== '') ||
            (is_string($rawSourceId) && $rawSourceId !== '')
        );
        $this->explicitNewIdStack[] = $hasExplicitStorageTarget;
        $this->pendingStoredCleanupStack[] = null;

        try {
            parent::save($entity, $options);
        } catch (Throwable $e) {
            array_pop($this->explicitNewIdStack);
            $cleanup = array_pop($this->pendingStoredCleanupStack);

            if ($cleanup !== null) {
                $txManager = $this->entityManager->getTransactionManager();

                if ($txManager->isStarted()) {
                    if (!$e instanceof DeadlockException) {
                        $txManager->addAfterCommitCallback($cleanup);
                    }
                } else {
                    $cleanup();
                }
            }

            throw $e;
        }

        array_pop($this->explicitNewIdStack);
        array_pop($this->pendingStoredCleanupStack);
    }

    /**
     * @param AttachmentEntity $entity
     */
    protected function beforeSave(Entity $entity, array $options = [])
    {
        parent::beforeSave($entity, $options);

        if ($entity->isNew()) {
            $this->processBeforeSaveNew($entity);
        }
    }

    protected function processBeforeSaveNew(AttachmentEntity $entity): void
    {
        if ($entity->isBeingUploaded()) {
            $entity->setStorage(EspoUploadDir::NAME);
        }

        if (!$entity->getStorage()) {
            $defaultStorage = $this->config->get('defaultFileStorage');

            $entity->setStorage($defaultStorage);
        }

        $contents = $entity->get(AttachmentEntity::FIELD_CONTENTS);

        if (is_null($contents)) {
            return;
        }

        if (!$entity->isBeingUploaded()) {
            $entity->setSize(strlen($contents));
        }

        $hasExplicitStorageTarget = $this->explicitNewIdStack !== [] &&
            (bool) $this->explicitNewIdStack[count($this->explicitNewIdStack) - 1];

        if ($hasExplicitStorageTarget) {
            $this->assertNoExistingStoredFileConflict($entity);
        }

        $this->fileStorageManager->putContents($entity, $contents);

        $snapshot = $this->createStoredFileSnapshot($entity);

        if ($snapshot === null) {
            return;
        }

        $cleaned = false;

        $cleanup = function () use ($snapshot, &$cleaned): void {
            if ($cleaned) {
                return;
            }

            if ($this->cleanupOrphanStoredFile($snapshot)) {
                $cleaned = true;
            }
        };

        $txManager = $this->entityManager->getTransactionManager();

        if ($txManager->isStarted()) {
            $rollbackCleanup = null;
            $rollbackCleanup = function () use ($snapshot, $txManager, $cleanup, &$cleaned, &$rollbackCleanup): void {
                if ($cleaned) {
                    return;
                }

                if ($this->cleanupOrphanStoredFile($snapshot)) {
                    $cleaned = true;

                    return;
                }

                if ($txManager->isStarted()) {
                    $txManager->addAfterRollbackCallback($rollbackCleanup);
                    $txManager->addAfterCommitCallback($cleanup);
                }
            };

            $txManager->addAfterRollbackCallback($rollbackCleanup);
        }

        if ($this->pendingStoredCleanupStack !== []) {
            $this->pendingStoredCleanupStack[count($this->pendingStoredCleanupStack) - 1] = $cleanup;
        }
    }

    /**
     * Prevent a caller-supplied explicit Attachment ID from overwriting a live file on storage
     * before the database primary-key uniqueness check executes.
     *
     * @throws Conflict
     */
    private function assertNoExistingStoredFileConflict(AttachmentEntity $entity): void
    {
        $sourceId = $entity->getSourceId();

        if (!is_string($sourceId) || $sourceId === '') {
            return;
        }

        if ($this->fileStorageManager->exists($entity)) {
            throw new Conflict("Attachment with this ID already exists.");
        }

        $existingCount = $this->entityManager
            ->getRDBRepositoryByClass(AttachmentEntity::class)
            ->clone(
                SelectBuilder::create()
                    ->from(AttachmentEntity::ENTITY_TYPE)
                    ->where([
                        'OR' => [
                            Attribute::ID => $sourceId,
                            'sourceId' => $sourceId,
                        ],
                    ])
                    ->withDeleted()
                    ->build()
            )
            ->count();

        if ($existingCount > 0) {
            throw new Conflict("Attachment with this ID already exists.");
        }
    }

    private function createStoredFileSnapshot(AttachmentEntity $entity): ?AttachmentEntity
    {
        $sourceId = $entity->getSourceId();

        if (!is_string($sourceId) || $sourceId === '') {
            return null;
        }

        $snapshot = $this->getNew();
        $snapshot->set('id', $entity->hasId() ? $entity->getId() : $sourceId);
        $snapshot->setSourceId($sourceId);
        $snapshot->setStorage($entity->getStorage() ?: EspoUploadDir::NAME);

        $storageFilePath = $entity->get('storageFilePath');

        if (is_string($storageFilePath) && $storageFilePath !== '') {
            $snapshot->set('storageFilePath', $storageFilePath);
        }

        $type = $entity->getType();

        if (is_string($type) && $type !== '') {
            $snapshot->setType($type);
        }

        return $snapshot;
    }

    private function cleanupOrphanStoredFile(AttachmentEntity $snapshot): bool
    {
        $sourceId = $snapshot->getSourceId();

        if (!is_string($sourceId) || $sourceId === '') {
            return true;
        }

        // Never unlink while inside an active transaction: under REPEATABLE READ, a plain
        // snapshot read can miss a concurrently committed row (T1 > T0) and delete a live file.
        if ($this->entityManager->getTransactionManager()->isStarted()) {
            return false;
        }

        try {
            $refCount = $this->entityManager
                ->getRDBRepositoryByClass(AttachmentEntity::class)
                ->where([
                    'OR' => [
                        'sourceId' => $sourceId,
                        'id' => $sourceId,
                    ],
                ])
                ->count();

            if ($refCount > 0) {
                return true;
            }

            if ($this->fileStorageManager->exists($snapshot)) {
                $this->fileStorageManager->unlink($snapshot);
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Build an unsaved copy of an attachment record (preserving storage backend and custom storageFilePath).
     */
    public function buildCopiedAttachment(AttachmentEntity $entity, ?string $role = null): AttachmentEntity
    {
        if ($entity->isBeingUploaded()) {
            throw new RuntimeException("Cannot copy an attachment that is still being uploaded.");
        }

        $new = $this->getNew();

        $new
            ->setSourceId($entity->getSourceId())
            ->setName($entity->getName())
            ->setType($entity->getType())
            ->setSize($entity->getSize())
            ->setRole($entity->getRole())
            ->setStorage($entity->getStorage() ?: EspoUploadDir::NAME);

        $storageFilePath = $entity->get('storageFilePath');

        if (is_string($storageFilePath) && $storageFilePath !== '') {
            $new->set('storageFilePath', $storageFilePath);
        }

        if ($role) {
            $new->setRole($role);
        }

        return $new;
    }

    /**
     * Copy an attachment record (to reuse the same file w/o copying it in the storage).
     */
    public function getCopiedAttachment(AttachmentEntity $entity, ?string $role = null): AttachmentEntity
    {
        $new = $this->buildCopiedAttachment($entity, $role);

        $this->save($new);

        return $new;
    }

    public function getContents(AttachmentEntity $entity): string
    {
        return $this->fileStorageManager->getContents($entity);
    }

    public function getStream(AttachmentEntity $entity): StreamInterface
    {
        return $this->fileStorageManager->getStream($entity);
    }

    /**
     * A size in bytes.
     */
    public function getSize(AttachmentEntity $entity): int
    {
        return $this->fileStorageManager->getSize($entity);
    }

    public function getFilePath(AttachmentEntity $entity): string
    {
        return $this->fileStorageManager->getLocalFilePath($entity);
    }
}
