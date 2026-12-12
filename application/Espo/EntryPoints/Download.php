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

namespace Espo\EntryPoints;

use Espo\Entities\Attachment as AttachmentEntity;
use Espo\Core\Acl;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\EntryPoint\EntryPoint;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFoundSilent;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Metadata;

class Download implements EntryPoint
{
    public function __construct(
        protected FileStorageManager $fileStorageManager,
        protected Acl $acl,
        protected EntityManager $entityManager,
        private Metadata $metadata
    ) {}

    public function run(Request $request, Response $response): void
    {
        $id = $request->getQueryParam('id');

        if (!$id) {
            throw new BadRequest("No id.");
        }

        /** @var ?AttachmentEntity $attachment */
        $attachment = $this->entityManager->getEntityById(AttachmentEntity::ENTITY_TYPE, $id);

        if (!$attachment) {
            throw new NotFoundSilent("Attachment not found.");
        }

        if (!$this->acl->checkEntity($attachment)) {
            throw new Forbidden("No access to attachment.");
        }

        if ($attachment->isBeingUploaded()) {
            throw new Forbidden("Attachment is being uploaded.");
        }

        $stream = $this->fileStorageManager->getStream($attachment);

        $outputFileName = self::sanitizeFileName($attachment->getName());

        $type = $attachment->getType();
        $normalizedType = is_string($type) && preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $type) !== 1
            ? trim($type)
            : '';
        $contentType = $normalizedType !== '' ? $normalizedType : 'application/octet-stream';

        $disposition = 'attachment';

        /** @var string[] $inlineMimeTypeList */
        $inlineMimeTypeList = $this->metadata->get(['app', 'file', 'inlineMimeTypeList']) ?? [];

        if ($normalizedType !== '' && in_array($normalizedType, $inlineMimeTypeList, true)) {
            $disposition = 'inline';

            $response->setHeader(
                'Content-Security-Policy',
                "default-src 'none'; script-src 'none'; object-src 'none'; " .
                "media-src 'self'; img-src 'self'; " .
                "base-uri 'none'; form-action 'none'; frame-ancestors 'self';"
            );
        }

        $response
            ->setHeader('Content-Description', 'File Transfer')
            ->setHeader('Content-Type', $contentType)
            ->setHeader('X-Content-Type-Options', 'nosniff');

        $size = $stream->getSize() ?? $this->fileStorageManager->getSize($attachment);

        $response
            ->setHeader('Content-Disposition', $disposition . ";filename=\"" . $outputFileName . "\"")
            ->setHeader('Expires', '0')
            ->setHeader('Cache-Control', 'private, no-store, max-age=0, must-revalidate')
            ->setHeader('Content-Length', (string) $size)
            ->setBody($stream);
    }

    private static function sanitizeFileName(?string $fileName): string
    {
        $sanitized = preg_replace('/[\x00-\x1F\x7F]/', '', $fileName ?? '') ?? '';
        $sanitized = str_replace('\\', '\\\\', $sanitized);
        $sanitized = str_replace('"', '\\"', $sanitized);

        return $sanitized;
    }
}
