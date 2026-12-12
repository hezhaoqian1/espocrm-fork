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

use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment as AttachmentEntity;
use Espo\Core\Acl;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\EntryPoint\EntryPoint;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\ORM\EntityManager;

class Attachment implements EntryPoint
{
    private const string TYPE_SVG = 'image/svg+xml';

    /**
     * @var string[]
     */
    private array $noInlineTypeList = [
        self::TYPE_SVG,
    ];

    public function __construct(
        private FileStorageManager $fileStorageManager,
        private EntityManager $entityManager,
        private Acl $acl,
        private Metadata $metadata
    ) {}

    public function run(Request $request, Response $response): void
    {
        $id = $request->getQueryParam('id');

        if (!$id) {
            throw new BadRequest("No id.");
        }

        $attachment = $this->entityManager
            ->getRDBRepositoryByClass(AttachmentEntity::class)
            ->getById($id);

        if (!$attachment) {
            throw new NotFound("Attachment not found.");
        }

        if (!$this->acl->checkEntity($attachment)) {
            throw new Forbidden("No access to attachment.");
        }

        if ($attachment->isBeingUploaded()) {
            throw new ForbiddenSilent("Attachment is being uploaded.");
        }

        $fileType = $attachment->getType();

        if (!$this->isAllowedAttachmentType($fileType)) {
            if (!is_string($fileType) || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $fileType) === 1) {
                throw new ForbiddenSilent("Not allowed file type.");
            }

            throw new ForbiddenSilent("Not allowed file type '$fileType'.");
        }

        if (!$this->fileStorageManager->exists($attachment)) {
            throw new NotFound("File not found.");
        }

        $normalizedFileType = self::normalizeMimeType($fileType);

        $stream = $this->fileStorageManager->getStream($attachment);

        $size = $stream->getSize() ?? $this->fileStorageManager->getSize($attachment);

        $fileName = self::sanitizeFileName($attachment->getName());

        $csp =
            "default-src 'none'; script-src 'none'; object-src 'none'; form-action 'none'; " .
            "style-src 'unsafe-inline'; sandbox;";

        $isNoInline = $this->isNoInlineMimeType($normalizedFileType);
        $disposition = $this->chooseDisposition($isNoInline, $request);

        $response
            ->setHeader('Content-Type', $normalizedFileType)
            ->setHeader('Content-Disposition', "$disposition;filename=\"$fileName\"")
            ->setHeader('Content-Length', (string) $size)
            ->setHeader('Cache-Control', 'private, max-age=864000, immutable')
            ->setHeader('Content-Security-Policy', $csp)
            ->setHeader('X-Content-Type-Options', 'nosniff');

        if ($isNoInline) {
            $response->setHeader('Vary', 'Sec-Fetch-Dest');
        }

        $response->setBody($stream);
    }

    /**
     * @return string[]
     */
    private function getAllowedFileTypeList(): array
    {
        return $this->metadata->get(['app', 'image', 'allowedFileTypeList']) ?? [];
    }

    private function isAllowedAttachmentType(?string $fileType): bool
    {
        if (!is_string($fileType) || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $fileType) === 1) {
            return false;
        }

        $normalizedFileType = self::normalizeMimeType($fileType);
        $allowedFileTypeList = array_map(
            static fn (string $type): string => self::normalizeMimeType($type),
            $this->getAllowedFileTypeList(),
        );

        return $normalizedFileType !== '' && in_array($normalizedFileType, $allowedFileTypeList, true);
    }

    private function isNoInlineMimeType(string $normalizedFileType): bool
    {
        return in_array($normalizedFileType, $this->noInlineTypeList, true);
    }

    private function chooseDisposition(bool $isNoInline, Request $request): string
    {
        if ($isNoInline) {
            $secFetchDest = strtolower(trim($request->getHeader('Sec-Fetch-Dest') ?? ''));

            return $secFetchDest === 'image' ? 'inline' : 'attachment';
        }

        return 'inline';
    }

    private static function normalizeMimeType(?string $fileType): string
    {
        return strtolower(trim(explode(';', $fileType ?? '')[0]));
    }

    private static function sanitizeFileName(?string $fileName): string
    {
        $sanitized = preg_replace('/[\x00-\x1F\x7F]/', '', $fileName ?? '') ?? '';
        $sanitized = str_replace('\\', '/', $sanitized);
        $sanitized = rtrim($sanitized, '/');

        $lastSlash = strrpos($sanitized, '/');

        if ($lastSlash !== false) {
            $sanitized = substr($sanitized, $lastSlash + 1);
        }

        if ($sanitized === '.' || $sanitized === '..') {
            $sanitized = '';
        }

        $sanitized = str_replace('"', '\\"', $sanitized);

        return $sanitized;
    }
}
