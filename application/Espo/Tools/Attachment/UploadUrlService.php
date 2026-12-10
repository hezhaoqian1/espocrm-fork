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

use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\ErrorSilent;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\HttpClient\ClientFactory;
use Espo\Core\HttpClient\Options;
use Espo\Core\Utils\File\MimeType;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\Security\UrlCheck;
use Espo\Entities\Attachment as Attachment;
use Espo\ORM\EntityManager;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Core\HttpClient;
use InvalidArgumentException;

use const PATHINFO_EXTENSION;
use const PATHINFO_FILENAME;
use const PHP_URL_PATH;

class UploadUrlService
{
    private const int CHUNK_SIZE = 8 * 1024;
    private const int MAX_NAME_LENGTH = 255;

    /** @var array<string, string> */
    private const array MIME_TYPE_EXTENSION_MAP = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/svg+xml' => 'svg',
        'image/avif' => 'avif',
    ];

    public function __construct(
        private AccessChecker $accessChecker,
        private Metadata $metadata,
        private EntityManager $entityManager,
        private MimeType $mimeType,
        private DetailsObtainer $detailsObtainer,
        private UrlCheck $urlCheck,
        private ClientFactory $clientFactory,
        private Checker $checker,
    ) {}

    /**
     * Upload an image from an URL and store as attachment.
     *
     * @param non-empty-string $url
     * @throws Forbidden
     * @throws Error
     */
    public function uploadImage(string $url, FieldData $data): Attachment
    {
        if (!$this->urlCheck->isUrlAndNotInternal($url)) {
            throw new ForbiddenSilent("Not allowed URL.");
        }

        $this->accessChecker->check($data);

        $attachment = $this->getAttachmentRepository()->getNew()
            ->setTargetField($data->getField());

        $attachment->set('parentType', $data->getParentType());
        $attachment->set('relatedType', $data->getRelatedType());

        $maxSize = $this->detailsObtainer->getUploadMaxSize($attachment);

        [$type, $contents] = $this->getImageDataByUrl($url, $maxSize) ?? [null, null];

        if (!$type || !$contents) {
            throw new ErrorSilent("Bad image data.");
        }

        $size = mb_strlen($contents, '8bit');

        if ($maxSize > 0 && $size > $maxSize) {
            throw new Error("File size should not exceed {$this->formatMaxSize($maxSize)}.");
        }

        $attachment
            ->setName($this->normalizeFileName($url, $type))
            ->setType($type)
            ->setContents($contents)
            ->setRole(Attachment::ROLE_ATTACHMENT);

        $this->checker->checkTypeImage($attachment);

        $this->getAttachmentRepository()->save($attachment);

        $attachment->clear(Attachment::FIELD_CONTENTS);

        return $attachment;
    }

    /**
     * @param non-empty-string $url
     * @return ?array{string, string} A type and contents.
     * @throws Error
     */
    private function getImageDataByUrl(string $url, int $maxSize): ?array
    {
        $client = $this->clientFactory->create(
            new Options(
                protocols: [HttpClient\Protocol::https, HttpClient\Protocol::http],
                redirect: new HttpClient\Options\Redirect(
                    allow: false,
                ),
                internalHostRestriction: new HttpClient\Options\InternalHostRestriction(
                    restrict: true,
                ),
                stream: true,
            )
        );

        try {
            $request = HttpClient\RequestCreator::create('GET', $url);
        } catch (InvalidArgumentException $e) {
            throw new Error("Invalid URL.", previous: $e);
        }

        try {
            $response = $client->send($request);
        } catch (HttpClient\Exceptions\SendException $e) {
            throw new Error(previous: $e);
        }

        $status = $response->getStatusCode();

        if ($status < 200 || $status >= 300) {
            return null;
        }

        $type = $response->getHeader('Content-Type')[0] ?? null;

        if ($type) {
            $type = strtolower(trim(explode(';', $type)[0]));
        }

        if (!$type) {
            $path = parse_url($url, PHP_URL_PATH);
            $extension = is_string($path) ? strtolower(pathinfo($path, PATHINFO_EXTENSION)) : '';

            $type = $extension !== '' ? $this->mimeType->getMimeTypeByExtension($extension) : null;
        }

        if (!$type) {
            return null;
        }

        /** @var string[] $imageTypeList */
        $imageTypeList = $this->metadata->get('app.image.allowedFileTypeList') ?? [];

        if (!in_array($type, $imageTypeList, true)) {
            return null;
        }

        $body = $response->getBody();

        $contents = '';

        while (!$body->eof()) {
            $contents .= $body->read(self::CHUNK_SIZE);

            if ($maxSize > 0 && strlen($contents) > $maxSize) {
                $body->close();

                throw new Error("Image size should not exceed {$this->formatMaxSize($maxSize)}.");
            }
        }

        return [$type, $contents];
    }

    private function normalizeFileName(string $url, string $type): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $baseName = is_string($path) ? rawurldecode(basename($path)) : '';

        if ($baseName !== '' && !mb_check_encoding($baseName, 'UTF-8')) {
            $baseName = is_string($path) ? basename($path) : '';
        }

        if ($baseName !== '' && !mb_check_encoding($baseName, 'UTF-8')) {
            $baseName = '';
        }

        $baseName = preg_replace('/[\x00-\x1F\x7F\/\\\\]+/', '', $baseName) ?? '';
        $baseName = trim($baseName, ". \t");

        $lowerType = strtolower($type);
        $currentExt = strtolower(pathinfo($baseName, PATHINFO_EXTENSION));
        $hasMatchingExt = $currentExt !== '' &&
            strtolower($this->mimeType->getMimeTypeByExtension($currentExt) ?? '') === $lowerType;

        if ($hasMatchingExt) {
            $stem = pathinfo($baseName, PATHINFO_FILENAME);
            $finalExt = $currentExt;
        } else {
            $stem = $currentExt !== '' ? pathinfo($baseName, PATHINFO_FILENAME) : $baseName;
            $finalExt = $this->getExtensionByMimeType($lowerType) ?? '';
        }

        $stem = trim($stem, ". \t");

        if ($stem === '') {
            $stem = 'image';
        }

        $suffix = $finalExt !== '' ? '.' . $finalExt : '';
        $maxStemLength = self::MAX_NAME_LENGTH - strlen($suffix);

        if (strlen($stem) > $maxStemLength) {
            $stem = mb_strcut($stem, 0, $maxStemLength, 'UTF-8');
            $stem = trim($stem, ". \t");

            if ($stem === '') {
                $stem = 'image';
            }
        }

        return $stem . $suffix;
    }

    private function getExtensionByMimeType(string $mimeType): ?string
    {
        if (isset(self::MIME_TYPE_EXTENSION_MAP[$mimeType])) {
            return self::MIME_TYPE_EXTENSION_MAP[$mimeType];
        }

        /** @var array<string, string[]> $extensionMap */
        $extensionMap = $this->metadata->get(['app', 'file', 'extensionMimeTypeMap']) ?? [];

        foreach ($extensionMap as $ext => $mimeList) {
            if (in_array($mimeType, $mimeList, true)) {
                return strtolower((string) $ext);
            }
        }

        return null;
    }

    private function formatMaxSize(int $maxSize): string
    {
        $maxSizeMb = round($maxSize / 1024 / 1024, 2);

        if ($maxSizeMb >= 0.01) {
            return $maxSizeMb . 'Mb';
        }

        return $maxSize . ' bytes';
    }

    private function getAttachmentRepository(): AttachmentRepository
    {
        /** @var AttachmentRepository */
        return $this->entityManager->getRepositoryByClass(Attachment::class);
    }
}
