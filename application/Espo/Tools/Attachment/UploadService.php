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
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Tools\Attachment\Jobs\MoveToStorage;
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

    public function __construct(
        JobSchedulerFactory $jobSchedulerFactory,
        ServiceContainer $recordServiceContainer,
        Acl $acl,
        EntityManager $entityManager,
        FileManager $fileManager,
        DetailsObtainer $detailsObtainer,
        Checker $checker
    ) {
        $this->jobSchedulerFactory = $jobSchedulerFactory;
        $this->recordServiceContainer = $recordServiceContainer;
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

        /** @var ?Attachment $attachment */
        $attachment = $this->recordServiceContainer
            ->get(Attachment::ENTITY_TYPE)
            ->getEntity($id);

        if (!$attachment) {
            throw new NotFound();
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

        $fileHandle = @fopen($filePath, 'c+');

        if ($fileHandle === false) {
            throw new Error("Could not open upload file.");
        }

        if (!flock($fileHandle, LOCK_EX)) {
            fclose($fileHandle);

            throw new Error("Could not acquire upload lock.");
        }

        $isLastChunk = false;
        $shouldUnlinkEmptyFile = false;
        $freshAttachment = null;

        try {
            $freshAttachment = $this->getAttachmentRepository()->getById($id);

            $stat = fstat($fileHandle);
            $actualFileSize = is_array($stat) ? max(0, (int) $stat['size']) : 0;

            if (!$freshAttachment || !$freshAttachment->isBeingUploaded()) {
                if ($actualFileSize === 0) {
                    $shouldUnlinkEmptyFile = true;
                }

                throw new Forbidden("Attachment is not being-uploaded.");
            }

            if ($freshAttachment->getStorage() !== EspoUploadDir::NAME) {
                if ($actualFileSize === 0) {
                    $shouldUnlinkEmptyFile = true;
                }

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

            if (fseek($fileHandle, 0, SEEK_END) !== 0) {
                throw new Error("Could not seek upload file.");
            }

            $written = fwrite($fileHandle, $contents);

            if ($written === false || $written !== $chunkSize) {
                ftruncate($fileHandle, $actualFileSize);
                fflush($fileHandle);

                throw new Error("Could not write file chunk.");
            }

            fflush($fileHandle);

            $isLastChunk = $actualFileSize + $chunkSize === $freshExpectedSize;
        } finally {
            flock($fileHandle, LOCK_UN);
            fclose($fileHandle);

            if ($shouldUnlinkEmptyFile) {
                @unlink($filePath);
            }
        }

        if (!$isLastChunk) {
            return;
        }

        if (
            $this->detailsObtainer->getFieldType($freshAttachment) === FieldType::IMAGE ||
            $freshAttachment->getRole() === Attachment::ROLE_INLINE_ATTACHMENT
        ) {
            try {
                $this->checker->checkTypeImage($freshAttachment, $filePath);
            } catch (Forbidden $e) {
                $this->entityManager->removeEntity($freshAttachment);

                throw new ForbiddenSilent($e->getMessage());
            }
        }

        $freshAttachment->set('isBeingUploaded', false);

        $this->entityManager->saveEntity($freshAttachment);

        $this->createJobMoveToStorage($freshAttachment);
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
