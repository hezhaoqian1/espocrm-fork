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
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\ServiceContainer;
use Espo\Entities\Attachment;
use Espo\ORM\EntityManager;
use Espo\Repositories\Attachment as AttachmentRepository;
use RuntimeException;
use Throwable;

class Service
{
    private const int REMOTE_COPY_CHUNK_SIZE = 8 * 1024;

    private ServiceContainer $recordServiceContainer;
    private EntityManager $entityManager;
    private AccessChecker $accessChecker;
    private ?Acl $acl;
    private ?InjectableFactory $injectableFactory;
    private ?FileStorageManager $fileStorageManager;

    public function __construct(
        ServiceContainer $recordServiceContainer,
        EntityManager $entityManager,
        AccessChecker $accessChecker,
        ?Acl $acl = null,
        ?InjectableFactory $injectableFactory = null,
        ?FileStorageManager $fileStorageManager = null,
    ) {
        $this->recordServiceContainer = $recordServiceContainer;
        $this->entityManager = $entityManager;
        $this->accessChecker = $accessChecker;
        $this->acl = $acl;
        $this->injectableFactory = $injectableFactory;
        $this->fileStorageManager = $fileStorageManager;
    }

    /**
     * Get file data (for downloading).
     *
     * @throws NotFound
     * @throws Forbidden
     */
    public function getFileData(string $id): FileData
    {
        /** @var ?Attachment $attachment */
        $attachment = $this->recordServiceContainer
            ->get(Attachment::ENTITY_TYPE)
            ->getEntity($id);

        if (!$attachment) {
            throw new NotFound();
        }

        if ($attachment->isBeingUploaded()) {
            throw new Forbidden("Attachment is still being uploaded.");
        }

        $repository = $this->getAttachmentRepository();

        try {
            $stream = $repository->getStream($attachment);
        } catch (Throwable $e) {
            $fileStorageManager = $this->fileStorageManager ??
                $this->injectableFactory?->create(FileStorageManager::class);

            if ($fileStorageManager !== null) {
                try {
                    $exists = $fileStorageManager->exists($attachment);
                } catch (Throwable) {
                    throw $e;
                }

                if (!$exists) {
                    throw new NotFound("File not found.");
                }
            }

            throw $e;
        }

        return new FileData(
            $attachment->getName(),
            $attachment->getType(),
            $stream,
            $stream->getSize() ?? $repository->getSize($attachment)
        );
    }

    /**
     * Copy an attachment record (to reuse the same file w/o copying it in the storage).
     *
     * @throws Forbidden
     * @throws NotFound
     */
    public function copy(string $id, FieldData $data): Attachment
    {
        if ($this->acl === null || $this->injectableFactory === null) {
            throw new RuntimeException("Acl and InjectableFactory are required for Attachment\\Service::copy().");
        }

        if (!$this->acl->checkScope(Attachment::ENTITY_TYPE, Table::ACTION_CREATE)) {
            throw new Forbidden("No create access to Attachment.");
        }

        $this->accessChecker->check($data);

        /** @var ?Attachment $attachment */
        $attachment = $this->recordServiceContainer
            ->get(Attachment::ENTITY_TYPE)
            ->getEntity($id);

        if (!$attachment) {
            throw new NotFound();
        }

        if ($attachment->isBeingUploaded()) {
            throw new Forbidden("Cannot copy an attachment that is still being uploaded.");
        }

        $fileStorageManager = $this->fileStorageManager ??
            $this->injectableFactory->create(FileStorageManager::class);

        if (!$fileStorageManager->exists($attachment)) {
            throw new NotFound("Attachment file not found.");
        }

        $copied = $this->getAttachmentRepository()->buildCopiedAttachment($attachment, Attachment::ROLE_ATTACHMENT);

        if ($data->getParentType() !== null) {
            $copied->set('parentType', $data->getParentType());
            $copied->set('relatedType', null);
        } else {
            $copied->set('parentType', null);
            $copied->set('relatedType', $data->getRelatedType());
        }

        $copied->setTargetField($data->getField());

        $detailsObtainer = $this->injectableFactory->create(DetailsObtainer::class);
        $actualSize = $fileStorageManager->getSize($attachment);
        $size = max((int) ($copied->getSize() ?? 0), $actualSize);
        $maxSize = $detailsObtainer->getUploadMaxSize($copied);

        if ($maxSize && $size > $maxSize) {
            throw new Forbidden("Max attachment size exceeded.");
        }

        if ($copied->getSize() !== $actualSize) {
            $copied->setSize($actualSize);
        }

        $checker = $this->injectableFactory->create(Checker::class);

        if ($detailsObtainer->getFieldType($copied) === FieldType::IMAGE) {
            // Validate extension, image allowance, and declared MIME type before any remote storage I/O.
            $checker->checkTypeImage($copied, null);

            if ($fileStorageManager->isLocal($attachment)) {
                $checker->checkTypeImage($copied, $fileStorageManager->getLocalFilePath($attachment));
            } else {
                $this->checkRemoteImageContents($checker, $fileStorageManager, $attachment, $copied);
            }
        } else {
            $checker->checkType($copied);
        }

        $this->getAttachmentRepository()->save($copied);

        return $copied;
    }

    /**
     * Stream a remote attachment in fixed chunks to a scoped temp file for finfo validation,
     * avoiding full-file RAM buffering and process-lifetime temp-file leaks.
     *
     * @throws Forbidden
     */
    private function checkRemoteImageContents(
        Checker $checker,
        FileStorageManager $fileStorageManager,
        Attachment $sourceAttachment,
        Attachment $copiedAttachment,
    ): void {
        $tmpHandle = tmpfile();

        if ($tmpHandle === false) {
            throw new RuntimeException("Could not create temporary file for image validation.");
        }

        $stream = $fileStorageManager->getStream($sourceAttachment);

        try {
            while (!$stream->eof()) {
                $chunk = $stream->read(self::REMOTE_COPY_CHUNK_SIZE);

                if ($chunk === '') {
                    break;
                }

                if (fwrite($tmpHandle, $chunk) === false) {
                    throw new RuntimeException("Could not write temporary file for image validation.");
                }
            }

            fflush($tmpHandle);
            $meta = stream_get_meta_data($tmpHandle);
            $tmpPath = $meta['uri'] ?? '';

            if ($tmpPath === '') {
                throw new RuntimeException("Could not resolve temporary file path for image validation.");
            }

            $checker->checkTypeImage($copiedAttachment, $tmpPath);
        } finally {
            $stream->close();
            fclose($tmpHandle);
        }
    }

    private function getAttachmentRepository(): AttachmentRepository
    {
        /** @var AttachmentRepository */
        return $this->entityManager->getRepositoryByClass(Attachment::class);
    }
}
