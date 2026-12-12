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

namespace Espo\Tools\Attachment;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FileStorage\Storages\EspoUploadDir;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Entities\Attachment;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Tools\Attachment\Jobs\MoveToStorage;
use Espo\Core\ORM\Type\FieldType;
use PDOException;
use stdClass;
use Throwable;

class UploadService
{
    private JobSchedulerFactory $jobSchedulerFactory;
    private Acl $acl;
    private EntityManager $entityManager;
    private FileManager $fileManager;
    private DetailsObtainer $detailsObtainer;
    private Checker $checker;

    public function __construct(
        JobSchedulerFactory $jobSchedulerFactory,
        ServiceContainer $recordServiceContainer,
        Acl $acl,
        EntityManager $entityManager,
        FileManager $fileManager,
        DetailsObtainer $detailsObtainer,
        Checker $checker
    ) {
        unset($recordServiceContainer);

        $this->jobSchedulerFactory = $jobSchedulerFactory;
        $this->acl = $acl;
        $this->entityManager = $entityManager;
        $this->fileManager = $fileManager;
        $this->detailsObtainer = $detailsObtainer;
        $this->checker = $checker;
    }

    /**
     * Upload a chunk.
     *
     * @throws BadRequest
     * @throws Forbidden
     * @throws Error
     * @throws NotFound
     */
    public function uploadChunk(string $id, string $fileData): void
    {
        if (!$this->acl->checkScope(Attachment::ENTITY_TYPE, Table::ACTION_CREATE)) {
            throw new Forbidden();
        }

        $arr = explode(';base64,', $fileData, 2);

        if (count($arr) < 2) {
            throw new BadRequest("Bad file data.");
        }

        $contents = base64_decode($arr[1], true);

        if ($contents === false) {
            throw new BadRequest("Bad file data.");
        }

        $chunkSize = strlen($contents);

        if ($chunkSize === 0) {
            throw new BadRequest("Empty file data.");
        }

        // Serialize chunk appends and finalization on the Attachment row with an
        // explicit transaction (not TransactionManager::run(), so non-idempotent
        // appendContents() is never retried on deadlock).
        $transactionManager = $this->entityManager->getTransactionManager();
        $startLevel = $transactionManager->getLevel();
        $transactionManager->start();

        $commitState = new stdClass();
        $commitState->committed = false;

        $transactionManager->addAfterCommitCallback(
            static function () use ($commitState): void {
                $commitState->committed = true;
            }
        );

        $committed = false;
        $finalizedAttachment = null;
        $appendedFilePath = null;
        $fileExistedBefore = false;
        $previousFileSize = 0;
        $revertState = new stdClass();
        $revertState->reverted = false;

        try {
            /** @var ?Attachment $attachment */
            $attachment = $this->entityManager
                ->getRDBRepositoryByClass(Attachment::class)
                ->select([
                    Attribute::ID,
                    'name',
                    'type',
                    'size',
                    'role',
                    'storage',
                    'storageFilePath',
                    'parentType',
                    'parentId',
                    'relatedType',
                    'relatedId',
                    'field',
                    'isBeingUploaded',
                    'sourceId',
                    'createdById',
                    'global',
                ])
                ->forUpdate()
                ->where([
                    Attribute::ID => $id,
                    Attribute::DELETED => false,
                ])
                ->findOne();

            if (!$attachment) {
                throw new NotFound();
            }

            if (!$this->acl->checkEntityRead($attachment)) {
                throw new Forbidden();
            }

            if (!$attachment->isBeingUploaded()) {
                throw new Forbidden("Attachment is not being-uploaded.");
            }

            if (!$this->acl->checkEntityEdit($attachment)) {
                throw new Forbidden("No edit access to attachment.");
            }

            $parentId = $attachment->getParentId();
            $relatedId = $attachment->getRelatedId();

            if (
                ($parentId !== null && $parentId !== '') ||
                ($relatedId !== null && $relatedId !== '')
            ) {
                throw new Forbidden("Cannot upload chunks to an already linked attachment.");
            }

            $rawSourceId = $attachment->get('sourceId');

            if (is_string($rawSourceId) && $rawSourceId !== '') {
                throw new Forbidden("Cannot upload chunks to a copied attachment.");
            }

            $hasCopiedReference = (bool) $this->entityManager
                ->getRDBRepositoryByClass(Attachment::class)
                ->select([Attribute::ID])
                ->where([
                    'sourceId' => $attachment->getSourceId(),
                    Attribute::ID . '!=' => $attachment->getId(),
                ])
                ->findOne();

            if ($hasCopiedReference) {
                throw new Forbidden("Cannot upload chunks to an attachment referenced by copies.");
            }

            if ($attachment->getStorage() !== EspoUploadDir::NAME) {
                throw new Forbidden("Attachment storage is not 'EspoUploadDir'.");
            }

            $expectedSize = $attachment->getSize();

            if ($expectedSize === null || $expectedSize <= 0) {
                throw new BadRequest("Bad attachment size.");
            }

            $filePath = $this->getAttachmentRepository()->getFilePath($attachment);

            clearstatcache(true, $filePath);
            $fileExistedBefore = $this->fileManager->isFile($filePath);
            $actualFileSize = $fileExistedBefore ?
                $this->fileManager->getSize($filePath) :
                0;

            $maxFileSize = $this->detailsObtainer->getUploadMaxSize($attachment);

            if ($maxFileSize > 0 && $actualFileSize + $chunkSize > $maxFileSize) {
                throw new Forbidden("Max attachment size exceeded.");
            }

            if ($actualFileSize + $chunkSize > $expectedSize) {
                throw new Error("File size mismatch.");
            }

            $previousFileSize = $actualFileSize;
            $appendedFilePath = $filePath;

            // Register rollback compensation so even if an enclosing outer transaction
            // rolls back after our nested savepoint released, uncommitted disk bytes are reverted.
            $transactionManager->addAfterRollbackCallback(
                function () use ($filePath, $previousFileSize, $fileExistedBefore, $revertState): void {
                    $this->revertAppendedChunkOnce($filePath, $previousFileSize, $fileExistedBefore, $revertState);
                }
            );

            $appended = $this->fileManager->appendContents($filePath, $contents);

            if ($appended === false) {
                throw new Error("Could not write attachment chunk.");
            }

            clearstatcache(true, $filePath);

            if ($this->fileManager->getSize($filePath) !== $actualFileSize + $chunkSize) {
                throw new Error("Attachment chunk write size mismatch.");
            }

            $isLastChunk = $actualFileSize + $chunkSize === $expectedSize;

            if (!$isLastChunk) {
                $transactionManager->commit();
                $committed = true;

                return;
            }

            if (
                $this->detailsObtainer->getFieldType($attachment) === FieldType::IMAGE ||
                $attachment->getRole() === Attachment::ROLE_INLINE_ATTACHMENT
            ) {
                try {
                    $this->checker->checkTypeImage($attachment, $filePath);
                } catch (Forbidden $e) {
                    $this->entityManager->removeEntity($attachment);
                    $transactionManager->commit();
                    $committed = true;

                    throw new ForbiddenSilent($e->getMessage());
                }
            }

            $attachment->set('isBeingUploaded', false);

            $this->entityManager->saveEntity($attachment);

            $transactionManager->commit();
            $committed = true;
            $finalizedAttachment = $attachment;
        } catch (Throwable $e) {
            try {
                while (!$committed && $transactionManager->getLevel() > $startLevel) {
                    try {
                        $transactionManager->rollback();
                    } catch (PDOException) {}
                }
            } finally {
                if (!$committed && !$this->isCommitted($commitState) && $appendedFilePath !== null) {
                    $this->revertAppendedChunkOnce($appendedFilePath, $previousFileSize, $fileExistedBefore, $revertState);
                }
            }

            throw $e;
        }

        $this->createJobMoveToStorage($finalizedAttachment);
    }

    private function isCommitted(stdClass $commitState): bool
    {
        return (bool) ($commitState->committed ?? false);
    }

    private function revertAppendedChunkOnce(
        string $filePath,
        int $previousSize,
        bool $existedBefore,
        stdClass $revertState
    ): void {
        if ($revertState->reverted ?? false) {
            return;
        }

        $revertState->reverted = true;

        $this->revertAppendedChunk($filePath, $previousSize, $existedBefore);
    }

    private function revertAppendedChunk(string $filePath, int $previousSize, bool $existedBefore): void
    {
        try {
            if (!$existedBefore && $previousSize === 0) {
                if ($this->fileManager->isFile($filePath)) {
                    $this->fileManager->removeFile($filePath);
                }

                return;
            }

            if (!is_file($filePath)) {
                return;
            }

            $handle = @fopen($filePath, 'r+b');

            if ($handle === false) {
                return;
            }

            try {
                ftruncate($handle, max(0, $previousSize));
            } finally {
                fclose($handle);
            }

            clearstatcache(true, $filePath);
        } catch (Throwable) {}
    }

    private function getAttachmentRepository(): AttachmentRepository
    {
        /** @var AttachmentRepository */
        return $this->entityManager->getRepositoryByClass(Attachment::class);
    }

    private function createJobMoveToStorage(Attachment $attachment): void
    {
         $this->jobSchedulerFactory
            ->create()
            ->setClassName(MoveToStorage::class)
            ->setData(
                JobData::create()
                    ->withTargetId($attachment->getId())
            )
            ->schedule();
    }
}
