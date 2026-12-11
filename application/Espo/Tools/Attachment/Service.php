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
        private Acl $acl,
        private DetailsObtainer $detailsObtainer,
        private Checker $checker,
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

        if (!$this->acl->checkEntityRead($attachment)) {
            throw new Forbidden("No 'read' access.");
        }

        if ($attachment->isBeingUploaded()) {
            throw new Forbidden("Attachment is being uploaded.");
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
        if (!$this->acl->checkScope(Attachment::ENTITY_TYPE, Table::ACTION_CREATE)) {
            throw new Forbidden();
        }

        $this->accessChecker->check($data);

        /** @var ?Attachment $attachment */
        $attachment = $this->recordServiceContainer
            ->get(Attachment::ENTITY_TYPE)
            ->getEntity($id);

        if (!$attachment) {
            throw new NotFound();
        }

        if (!$this->acl->checkEntityRead($attachment)) {
            throw new Forbidden("No 'read' access.");
        }

        if ($attachment->isBeingUploaded()) {
            throw new Forbidden("Attachment is being uploaded.");
        }

        $parentType = $data->getParentType();
        $relatedType = $parentType !== null ? null : $data->getRelatedType();

        $repository = $this->getAttachmentRepository();

        $candidate = $repository->getNew()
            ->setName($attachment->getName())
            ->setType($attachment->getType())
            ->setTargetField($data->getField())
            ->setRole(Attachment::ROLE_ATTACHMENT);

        $candidate->set('parentType', $parentType);
        $candidate->set('relatedType', $relatedType);

        $actualSize = $repository->getSize($attachment);
        $declaredSize = $attachment->getSize() ?? 0;
        $effectiveSize = max($actualSize, $declaredSize);

        $maxSize = $this->detailsObtainer->getUploadMaxSize($candidate);

        if ($maxSize > 0 && $effectiveSize > $maxSize) {
            throw new Forbidden("Max attachment size exceeded.");
        }

        if ($this->detailsObtainer->getFieldType($candidate) === FieldType::IMAGE) {
            $filePath = $repository->getFilePath($attachment);

            $this->checker->checkTypeImage($candidate, $filePath);
        } else {
            $this->checker->checkType($candidate);
        }

        $copied = $repository->getCopiedAttachment($attachment, Attachment::ROLE_ATTACHMENT);

        $copied->set('parentType', $parentType);
        $copied->set('relatedType', $relatedType);
        $copied->setTargetField($data->getField());
        $copied->setRole(Attachment::ROLE_ATTACHMENT);
        $copied->setSize($actualSize);

        $repository->save($copied);

        return $copied;
    }

    private function getAttachmentRepository(): AttachmentRepository
    {
        /** @var AttachmentRepository */
        return $this->entityManager->getRepositoryByClass(Attachment::class);
    }
}
