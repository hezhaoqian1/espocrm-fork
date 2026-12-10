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
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Tools\Attachment\Jobs\MoveToStorage;
use Throwable;
use Espo\Core\ORM\Type\FieldType;

class UploadService
{
    private JobSchedulerFactory $jobSchedulerFactory;
    private ServiceContainer $recordServiceContainer;
    private Acl $acl;
    private EntityManager $entityManager;
    private FileManager $fileManager;
    private DetailsObtainer $detailsObtainer;
    private Checker $checker;
    private User $user;

    public function __construct(
        JobSchedulerFactory $jobSchedulerFactory,
        ServiceContainer $recordServiceContainer,
        Acl $acl,
        EntityManager $entityManager,
        FileManager $fileManager,
        DetailsObtainer $detailsObtainer,
        Checker $checker,
        User $user
    ) {
        $this->jobSchedulerFactory = $jobSchedulerFactory;
        $this->recordServiceContainer = $recordServiceContainer;
        $this->acl = $acl;
        $this->entityManager = $entityManager;
        $this->fileManager = $fileManager;
        $this->detailsObtainer = $detailsObtainer;
        $this->checker = $checker;
        $this->user = $user;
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

        /** @var ?Attachment $attachment */
        $attachment = $this->recordServiceContainer
            ->get(Attachment::ENTITY_TYPE)
            ->getEntity($id);

        if (!$attachment) {
            throw new NotFound();
        }

        if (!$this->isUploaderOrAdmin($attachment)) {
            throw new Forbidden("No edit access to attachment.");
        }

        if (!$this->acl->checkEntity($attachment, Table::ACTION_EDIT)) {
            throw new Forbidden("No edit access to attachment.");
        }

        if (!$attachment->isBeingUploaded()) {
            throw new Forbidden("Attachment is not being-uploaded.");
        }

        if ($attachment->getStorage() !== EspoUploadDir::NAME) {
            throw new Forbidden("Attachment storage is not 'EspoUploadDir'.");
        }

        $expectedSize = $attachment->getSize();

        if ($expectedSize === null || $expectedSize <= 0) {
            throw new BadRequest("Bad attachment size.");
        }

        $arr = explode(';base64,', $fileData, 2);

        if (count($arr) < 2) {
            throw new BadRequest("Bad file data.");
        }

        $contents = base64_decode($arr[1], true);

        if ($contents === false) {
            throw new BadRequest("Could not decode file data.");
        }

        $filePath = $this->getAttachmentRepository()->getFilePath($attachment);

        $chunkSize = strlen($contents);

        if ($chunkSize === 0) {
            throw new BadRequest("Empty file data.");
        }

        $fileDir = dirname($filePath);

        if ($fileDir !== '' && !$this->fileManager->isDir($fileDir)) {
            $this->fileManager->mkdir($fileDir);
        }

        $lockPath = $filePath . '.lock';
        $lockHandle = $this->acquireSidecarLock($lockPath);

        $isLastChunk = false;
        $shouldRemoveLockFile = false;
        $fileExisted = null;
        $actualFileSize = 0;
        $chunkWriteAttempted = false;
        $removedByValidation = false;
        $freshAttachment = null;

        try {
            clearstatcache(true, $filePath);
            $fileExisted = is_file($filePath);
            $actualFileSize = $fileExisted ? max(0, (int) filesize($filePath)) : 0;

            $freshAttachment = $this->getAttachmentRepository()->getById($id);

            if (!$freshAttachment || !$freshAttachment->isBeingUploaded()) {
                $shouldRemoveLockFile = true;

                throw new Forbidden("Attachment is not being-uploaded.");
            }

            if (!$this->isUploaderOrAdmin($freshAttachment)) {
                throw new Forbidden("No edit access to attachment.");
            }

            if ($freshAttachment->getStorage() !== EspoUploadDir::NAME) {
                $shouldRemoveLockFile = true;

                throw new Forbidden("Attachment storage is not 'EspoUploadDir'.");
            }

            $freshExpectedSize = $freshAttachment->getSize();

            if ($freshExpectedSize === null || $freshExpectedSize <= 0) {
                throw new BadRequest("Bad attachment size.");
            }

            $maxFileSize = $this->detailsObtainer->getUploadMaxSize($freshAttachment);

            if ($maxFileSize > 0 && $actualFileSize + $chunkSize > $maxFileSize) {
                throw new Forbidden("Max attachment size exceeded.");
            }

            if ($actualFileSize + $chunkSize > $freshExpectedSize) {
                throw new Error("File size mismatch.");
            }

            $chunkWriteAttempted = true;
            $writtenOk = $this->fileManager->appendContents($filePath, $contents);

            clearstatcache(true, $filePath);
            $newFileSize = is_file($filePath) ? (int) filesize($filePath) : -1;

            if (!$writtenOk || $newFileSize !== $actualFileSize + $chunkSize) {
                $this->rollbackChunkWrite($filePath, $fileExisted, $actualFileSize);
                $chunkWriteAttempted = false;

                throw new Error("Could not write file chunk.");
            }

            $isLastChunk = $newFileSize === $freshExpectedSize;

            if ($isLastChunk) {
                if (
                    $this->detailsObtainer->getFieldType($freshAttachment) === FieldType::IMAGE ||
                    $freshAttachment->getRole() === Attachment::ROLE_INLINE_ATTACHMENT
                ) {
                    try {
                        $this->checker->checkTypeImage($freshAttachment, $filePath);
                    } catch (Forbidden $e) {
                        $this->entityManager->removeEntity($freshAttachment);
                        $removedByValidation = true;
                        $shouldRemoveLockFile = true;

                        throw new ForbiddenSilent($e->getMessage());
                    }
                }

                $freshAttachment->set('isBeingUploaded', false);

                try {
                    $this->entityManager->saveEntity($freshAttachment);
                } catch (Throwable $e) {
                    $freshAttachment->set('isBeingUploaded', true);

                    throw $e;
                }

                $shouldRemoveLockFile = true;
            }
        } catch (Throwable $e) {
            if ($chunkWriteAttempted && !$removedByValidation && $fileExisted !== null) {
                $this->rollbackChunkWrite($filePath, $fileExisted, $actualFileSize);
            }

            // On POSIX, unlink orphan chunk-1 lock safely under LOCK_EX (inode verification prevents split locks).
            // On Windows (where fstat().ino === 0), only unlink lock on terminal DB states to avoid racing active uploads.
            if ($fileExisted === false && DIRECTORY_SEPARATOR !== '\\') {
                $shouldRemoveLockFile = true;
            }

            throw $e;
        } finally {
            $this->releaseSidecarLock($lockHandle, $lockPath, $shouldRemoveLockFile);
        }

        if (!$isLastChunk) {
            return;
        }

        $this->createJobMoveToStorage($freshAttachment);
    }

    private function rollbackChunkWrite(string $filePath, bool $fileExisted, int $actualFileSize): void
    {
        if (!$fileExisted) {
            @unlink($filePath);

            return;
        }

        $fh = @fopen($filePath, 'r+');

        if ($fh !== false) {
            ftruncate($fh, max(0, $actualFileSize));
            fflush($fh);
            fclose($fh);
        }
    }

    /**
     * Acquire an exclusive lock on a sidecar lock file, verifying the locked handle
     * still refers to the live directory entry (prevents POSIX split-inode lock races).
     *
     * @return resource
     * @throws Error
     */
    private function acquireSidecarLock(string $lockPath)
    {
        $maxAttempts = DIRECTORY_SEPARATOR === '\\' ? 25 : 10;

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $lockHandle = @fopen($lockPath, 'c+');

            if ($lockHandle === false) {
                if (DIRECTORY_SEPARATOR === '\\' && $attempt < $maxAttempts - 1) {
                    usleep(20_000);

                    continue;
                }

                throw new Error("Could not open upload lock file.");
            }

            if (!flock($lockHandle, LOCK_EX)) {
                fclose($lockHandle);

                throw new Error("Could not acquire upload lock.");
            }

            clearstatcache(true, $lockPath);
            $handleStat = fstat($lockHandle);
            $pathStat = @stat($lockPath);

            if (
                $handleStat !== false &&
                $pathStat !== false &&
                (
                    $handleStat['ino'] === 0 ||
                    ($handleStat['ino'] === $pathStat['ino'] && $handleStat['dev'] === $pathStat['dev'])
                )
            ) {
                return $lockHandle;
            }

            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }

        throw new Error("Could not acquire upload lock.");
    }

    /**
     * @param resource $lockHandle
     */
    private function releaseSidecarLock($lockHandle, string $lockPath, bool $shouldRemove): void
    {
        if ($shouldRemove && DIRECTORY_SEPARATOR !== '\\') {
            @unlink($lockPath);
        }

        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);

        if ($shouldRemove && DIRECTORY_SEPARATOR === '\\') {
            @unlink($lockPath);
        }
    }

    private function isUploaderOrAdmin(Attachment $attachment): bool
    {
        if ($this->user->isEffectiveAdmin()) {
            return true;
        }

        $createdById = $attachment->get('createdById');

        if (!is_string($createdById) || $createdById === '') {
            return false;
        }

        return $createdById === $this->user->getId();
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
