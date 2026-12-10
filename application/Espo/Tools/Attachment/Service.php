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

use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\FileStorage\Storages\EspoUploadDir;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\ServiceContainer;
use Espo\Entities\Attachment;
use Espo\ORM\EntityManager;
use Espo\Repositories\Attachment as AttachmentRepository;

class Service
{
    public function __construct(
        private ServiceContainer $recordServiceContainer,
        private EntityManager $entityManager,
        private AccessChecker $accessChecker,
        private Checker $checker,
        private DetailsObtainer $detailsObtainer,
        private FileStorageManager $fileStorageManager,
    ) {}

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
            throw new Forbidden("Attachment is being uploaded.");
        }

        if (!$this->fileStorageManager->exists($attachment)) {
            throw new NotFound("File not found.");
        }

        return new FileData(
            $attachment->getName(),
            $attachment->getType(),
            $this->getAttachmentRepository()->getStream($attachment),
            $this->getAttachmentRepository()->getSize($attachment)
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
        $this->accessChecker->check($data);

        /** @var ?Attachment $attachment */
        $attachment = $this->recordServiceContainer
            ->get(Attachment::ENTITY_TYPE)
            ->getEntity($id);

        if (!$attachment) {
            throw new NotFound();
        }

        if ($attachment->isBeingUploaded()) {
            throw new Forbidden("Attachment is being uploaded.");
        }

        $repository = $this->getAttachmentRepository();

        $copied = $repository->getNew();

        $copied
            ->setSourceId($attachment->getSourceId())
            ->setStorage($attachment->getStorage())
            ->setName($attachment->getName())
            ->setType($attachment->getType())
            ->setSize($attachment->getSize())
            ->setRole(Attachment::ROLE_ATTACHMENT)
            ->setTargetField($data->getField());

        $copied->set('parentType', $data->getParentType());
        $copied->set('relatedType', $data->getRelatedType());

        $size = $copied->getSize();

        if ($size === null && $this->fileStorageManager->exists($copied)) {
            $size = $this->fileStorageManager->getSize($copied);
        }

        $maxSize = $this->detailsObtainer->getUploadMaxSize($copied);

        if ($maxSize > 0 && $size !== null && $size > $maxSize) {
            throw new Forbidden("Max attachment size exceeded.");
        }

        if ($this->detailsObtainer->getFieldType($copied) === FieldType::IMAGE) {
            if ($this->fileStorageManager->exists($copied)) {
                $storage = $copied->getStorage();
                $isLocal = $storage === null || $storage === '' || $storage === EspoUploadDir::NAME;
                $localPath = $isLocal ? $repository->getFilePath($copied) : null;

                if ($localPath !== null && is_file($localPath)) {
                    $this->checker->checkTypeImage($copied, $localPath);
                } else {
                    $stream = $this->fileStorageManager->getStream($copied);
                    $probe = clone $copied;
                    $probe->setContents((string) $stream);

                    $this->checker->checkTypeImage($probe);
                }
            } else {
                $this->checker->checkType($copied);
            }
        } else {
            $this->checker->checkType($copied);
        }

        $repository->save($copied);

        return $copied;
    }

    private function getAttachmentRepository(): AttachmentRepository
    {
        /** @var AttachmentRepository */
        return $this->entityManager->getRepositoryByClass(Attachment::class);
    }
}
