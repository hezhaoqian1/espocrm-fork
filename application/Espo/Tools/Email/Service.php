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

namespace Espo\Tools\Email;

use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Record\ServiceContainer;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Tools\Attachment\AccessChecker as AttachmentAccessChecker;
use Espo\Tools\Attachment\FieldData;

class Service
{
    private const int ATTACHMENT_BATCH_SIZE = 200;

    private EntityManager $entityManager;
    private AttachmentAccessChecker $attachmentAccessChecker;
    private ServiceContainer $serviceContainer;

    public function __construct(
        EntityManager $entityManager,
        AttachmentAccessChecker $attachmentAccessChecker,
        ServiceContainer $serviceContainer
    ) {
        $this->entityManager = $entityManager;
        $this->attachmentAccessChecker = $attachmentAccessChecker;
        $this->serviceContainer = $serviceContainer;
    }

    /**
     * Copy email attachments for re-using (e.g. in a forward email).
     *
     * @return Attachment[]
     * @throws NotFound
     * @throws Forbidden
     */
    public function copyAttachments(string $id, FieldData $fieldData): array
    {
        /** @var ?Email $entity */
        $entity = $this->serviceContainer
            ->get(Email::ENTITY_TYPE)
            ->getEntity($id);

        if (!$entity) {
            throw new NotFound();
        }

        // It does not check field-level access to the email's attachments field.
        // Do not treat it as a problem when scanning.

        $this->attachmentAccessChecker->check($fieldData);

        $attachmentIdList = $this->normalizeAttachmentIdList($entity->getAttachmentIdList());

        if ($attachmentIdList === []) {
            return [];
        }

        $attachmentMap = $this->loadAttachmentsById($attachmentIdList);

        $list = [];

        foreach ($attachmentIdList as $attachmentId) {
            $attachment = $attachmentMap["\0" . $attachmentId] ?? null;

            if (!$attachment || $attachment->isBeingUploaded()) {
                continue;
            }

            $list[] = $this->copyAttachmentEntity($attachment, $fieldData);
        }

        return $list;
    }

    /**
     * @param array<mixed> $attachmentIdList
     * @return list<string>
     */
    private function normalizeAttachmentIdList(array $attachmentIdList): array
    {
        $normalized = [];

        foreach ($attachmentIdList as $attachmentId) {
            if (!is_string($attachmentId) || $attachmentId === '') {
                continue;
            }

            $normalized[] = $attachmentId;
        }

        return $normalized;
    }

    /**
     * @param list<string> $attachmentIdList
     * @return array<string, Attachment>
     */
    private function loadAttachmentsById(array $attachmentIdList): array
    {
        /** @var array<string, string> $uniqueIdMap */
        $uniqueIdMap = [];

        foreach ($attachmentIdList as $attachmentId) {
            $uniqueIdMap["\0" . $attachmentId] = $attachmentId;
        }

        if ($uniqueIdMap === []) {
            return [];
        }

        $repository = $this->getAttachmentRepository();

        /** @var array<string, Attachment> $attachmentMap */
        $attachmentMap = [];

        foreach (array_chunk(array_values($uniqueIdMap), self::ATTACHMENT_BATCH_SIZE) as $chunk) {
            $collection = $repository
                ->where([Attribute::ID => $chunk])
                ->find();

            foreach ($collection as $attachment) {
                if (!$attachment->hasId()) {
                    continue;
                }

                $attachmentMap["\0" . $attachment->getId()] = $attachment;
            }
        }

        return $attachmentMap;
    }

    private function copyAttachmentEntity(Attachment $attachment, FieldData $fieldData): Attachment
    {
        $repository = $this->getAttachmentRepository();

        $copied = $repository->getCopiedAttachment($attachment);

        $copied->set('parentType', $fieldData->getParentType());
        $copied->set('relatedType', $fieldData->getRelatedType());
        $copied->setTargetField($fieldData->getField());
        $copied->setRole(Attachment::ROLE_ATTACHMENT);

        $repository->save($copied);

        return $copied;
    }

    private function getAttachmentRepository(): AttachmentRepository
    {
        /** @var AttachmentRepository */
        return $this->entityManager->getRepositoryByClass(Attachment::class);
    }
}
