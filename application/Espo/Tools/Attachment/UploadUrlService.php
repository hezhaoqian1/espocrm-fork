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
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\ErrorSilent;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\HttpClient;
use Espo\Core\HttpClient\ClientFactory;
use Espo\Core\HttpClient\Options;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\File\MimeType;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\Security\UrlCheck;
use Espo\Entities\Attachment as Attachment;
use Espo\ORM\EntityManager;
use Espo\Repositories\Attachment as AttachmentRepository;

use const PHP_URL_PATH;
use const PHP_URL_SCHEME;

class UploadUrlService
{
    private const int CHUNK_SIZE = 8 * 1024;
    private const int TIMEOUT = 15;
    private const int CONNECT_TIMEOUT = 10;
    private const int MAX_FILE_NAME_LENGTH = 255;
    private const int DEFAULT_MAX_SIZE = 50 * 1024 * 1024;

    /** @var string[] */
    private const array DANGEROUS_EXTENSIONS = [
        'html',
        'htm',
        'xhtml',
        'svg',
        'svgz',
        'xml',
        'js',
        'mjs',
        'cjs',
        'css',
    ];

    /** @var string[] */
    private const array DYNAMIC_ENDPOINT_EXTENSIONS = [
        'php',
        'ashx',
        'aspx',
        'cgi',
        'do',
    ];

    /** @var string[] */
    private const array REWRITABLE_IMAGE_EXTENSIONS = [
        'bmp',
        'ico',
        'tif',
        'tiff',
        'avif',
        'heic',
        'heif',
    ];

    public function __construct(
        private AccessChecker $accessChecker,
        private Metadata $metadata,
        private EntityManager $entityManager,
        private MimeType $mimeType,
        private DetailsObtainer $detailsObtainer,
        private UrlCheck $urlCheck,
        private ClientFactory $clientFactory,
        private Acl $acl,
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
        if (!$this->acl->checkScope(Attachment::ENTITY_TYPE, Table::ACTION_CREATE)) {
            throw new Forbidden();
        }

        $this->accessChecker->check($data);

        if (!$this->isAllowedUrl($url)) {
            throw new ForbiddenSilent("Not allowed URL.");
        }

        $parentType = $data->getParentType();
        $relatedType = $parentType !== null ? null : $data->getRelatedType();

        $attachment = $this->getAttachmentRepository()->getNew()
            ->setName($url)
            ->setTargetField($data->getField())
            ->setRole(Attachment::ROLE_ATTACHMENT);

        $attachment->set('parentType', $parentType);
        $attachment->set('relatedType', $relatedType);

        $maxSize = $this->detailsObtainer->getUploadMaxSize($attachment);

        [$type, $contents] = $this->getImageDataByUrl($url, $maxSize) ?? [null, null];

        if (!$type || $contents === null || $contents === '') {
            throw new ErrorSilent("Bad image data.");
        }

        $size = mb_strlen($contents, '8bit');

        if ($maxSize > 0 && $size > $maxSize) {
            throw new Error("File size should not exceed {$maxSize} bytes.");
        }

        $attachment
            ->setName($this->resolveFileName($url, $type))
            ->setType($type)
            ->setSize($size)
            ->setContents($contents);

        try {
            $this->checker->checkTypeImage($attachment);

            if ($this->detailsObtainer->getFieldType($attachment) !== FieldType::IMAGE) {
                $this->checker->checkType($attachment);
            }

            $this->getAttachmentRepository()->save($attachment);
        } finally {
            $attachment->clear(Attachment::FIELD_CONTENTS);
        }

        return $attachment;
    }

    private function isAllowedUrl(string $url): bool
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);

        if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)) {
            return false;
        }

        return $this->urlCheck->isUrlAndNotInternal($url);
    }

    /**
     * @param non-empty-string $url
     * @return ?array{string, string} A type and contents.
     * @throws Error
     * @throws Forbidden
     */
    private function getImageDataByUrl(string $url, int $maxSize): ?array
    {
        $effectiveMaxSize = $maxSize > 0 ? $maxSize : self::DEFAULT_MAX_SIZE;

        $client = $this->clientFactory->create(
            new Options(
                protocols: [HttpClient\Protocol::https, HttpClient\Protocol::http],
                redirect: new HttpClient\Options\Redirect(
                    allow: false,
                ),
                timeout: self::TIMEOUT,
                connectTimeout: self::CONNECT_TIMEOUT,
                internalHostRestriction: new HttpClient\Options\InternalHostRestriction(
                    restrict: true,
                ),
                stream: true,
                maxResponseSize: $effectiveMaxSize,
            )
        );

        $request = HttpClient\RequestCreator::create('GET', $url);

        try {
            $response = $client->send($request);
        } catch (HttpClient\Exceptions\SendException $e) {
            if ($e instanceof HttpClient\Exceptions\NotAllowedInternalHost) {
                throw new ForbiddenSilent("Not allowed URL.", previous: $e);
            }

            if ($e->getCode() === HttpClient\Client::ERROR_CODE_RESPONSE_TOO_LARGE) {
                throw new Error("Image size should not exceed {$effectiveMaxSize} bytes.", previous: $e);
            }

            throw new Error(previous: $e);
        }

        $statusCode = $response->getStatusCode();

        if ($statusCode < 200 || $statusCode >= 300) {
            $response->getBody()->close();

            return null;
        }

        $type = $response->getHeader('Content-Type')[0] ?? null;

        if ($type) {
            $type = strtolower(trim(explode(';', $type)[0]));
        }

        if (!$type) {
            $path = parse_url($url, PHP_URL_PATH);
            $extension = is_string($path) ? pathinfo($path, PATHINFO_EXTENSION) : '';

            $type = $this->mimeType->getMimeTypeByExtension($extension);
        }

        if (!$type) {
            $response->getBody()->close();

            return null;
        }

        /** @var string[] $imageTypeList */
        $imageTypeList = $this->metadata->get('app.image.allowedFileTypeList') ?? [];

        if (!in_array($type, $imageTypeList, true)) {
            $response->getBody()->close();

            return null;
        }

        $body = $response->getBody();

        $contentLengthHeader = $response->getHeader('Content-Length')[0] ?? null;

        if (
            is_string($contentLengthHeader) &&
            ctype_digit(trim($contentLengthHeader))
        ) {
            $normalizedLength = ltrim(trim($contentLengthHeader), '0');
            $contentLength = $normalizedLength === '' ? 0 : (int) $normalizedLength;
            $overflowed = $normalizedLength !== '' && (string) $contentLength !== $normalizedLength;

            if ($overflowed || $contentLength > $effectiveMaxSize) {
                $body->close();

                throw new Error("Image size should not exceed {$effectiveMaxSize} bytes.");
            }
        }

        $contents = '';
        $totalSize = 0;

        while (!$body->eof()) {
            $chunk = $body->read(self::CHUNK_SIZE);

            if ($chunk === '') {
                break;
            }

            $totalSize += strlen($chunk);

            if ($totalSize > $effectiveMaxSize) {
                $body->close();

                throw new Error("Image size should not exceed {$effectiveMaxSize} bytes.");
            }

            $contents .= $chunk;
        }

        $body->close();

        return [$type, $contents];
    }

    private function resolveFileName(string $url, string $type): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $baseName = '';

        if (is_string($path) && $path !== '') {
            $segments = explode('/', str_replace('\\', '/', rtrim($path, '/')));
            $baseName = (string) end($segments);
        }

        $baseName = preg_replace('/[\x00-\x1F\x7F]/', '', $baseName) ?? '';
        $baseName = rtrim($baseName, '.');

        if ($baseName === '' || trim($baseName, '.') === '') {
            $baseName = '';
        }

        $lastDotPos = $baseName !== '' ? mb_strrpos($baseName, '.', 0, 'UTF-8') : false;
        $extension = $lastDotPos !== false
            ? mb_substr($baseName, $lastDotPos + 1, null, 'UTF-8')
            : '';
        $stem = $lastDotPos !== false
            ? mb_substr($baseName, 0, $lastDotPos, 'UTF-8')
            : $baseName;

        $cleanStem = trim($stem, '.');
        $extLower = strtolower($extension);
        $extMimeType = $extension !== '' ? $this->mimeType->getMimeTypeByExtension($extension) : null;
        $derivedExtension = $this->getExtensionByMimeType($type);

        $isDangerousExtension = $extLower !== '' && in_array($extLower, self::DANGEROUS_EXTENSIONS, true);
        $isDynamicEndpointExtension = $extLower !== '' && in_array($extLower, self::DYNAMIC_ENDPOINT_EXTENSIONS, true);
        $isRewritableImageExtension = $extLower !== '' && !$isDangerousExtension && (
            in_array($extLower, self::REWRITABLE_IMAGE_EXTENSIONS, true) ||
            ($extMimeType !== null && str_starts_with($extMimeType, 'image/'))
        );

        if ($isDangerousExtension) {
            if ($cleanStem === '') {
                $baseName = 'image.' . $extension;
            }
        } elseif ($isDynamicEndpointExtension || ($isRewritableImageExtension && $extMimeType !== $type)) {
            if ($derivedExtension !== null) {
                $baseName = ($cleanStem !== '' ? $cleanStem : 'image') . '.' . $derivedExtension;
            } elseif ($cleanStem === '') {
                $baseName = 'image' . ($extension !== '' ? '.' . $extension : '');
            }
        } elseif ($extension === '' || $extMimeType === null) {
            $cleanBase = trim($baseName, '.');

            if ($derivedExtension !== null) {
                $baseName = ($cleanBase !== '' ? $cleanBase : 'image') . '.' . $derivedExtension;
            } elseif ($cleanBase === '') {
                $baseName = 'image';
            } else {
                $baseName = $cleanBase;
            }
        } else {
            $baseName = ($cleanStem !== '' ? $cleanStem : 'image') . '.' . $extension;
        }

        if (mb_strlen($baseName, 'UTF-8') > self::MAX_FILE_NAME_LENGTH) {
            $dotPos = mb_strrpos($baseName, '.', 0, 'UTF-8');
            $ext = $dotPos !== false && $dotPos > 0
                ? mb_substr($baseName, $dotPos + 1, null, 'UTF-8')
                : '';
            $extPart = $ext !== '' ? '.' . $ext : '';
            $rawStem = $dotPos !== false && $dotPos > 0
                ? mb_substr($baseName, 0, $dotPos, 'UTF-8')
                : $baseName;
            $extLen = mb_strlen($extPart, 'UTF-8');

            if ($extLen >= self::MAX_FILE_NAME_LENGTH) {
                $baseName = mb_substr($baseName, 0, self::MAX_FILE_NAME_LENGTH, 'UTF-8');
            } else {
                $maxStemLen = self::MAX_FILE_NAME_LENGTH - $extLen;
                $truncatedStem = rtrim(mb_substr($rawStem, 0, $maxStemLen, 'UTF-8'), '.');

                if ($truncatedStem === '' && $extPart !== '') {
                    $truncatedStem = mb_substr('image', 0, $maxStemLen, 'UTF-8');
                }

                $baseName = $truncatedStem . $extPart;
            }
        }

        return $baseName;
    }

    private function getExtensionByMimeType(string $mimeType): ?string
    {
        /** @var array<string, string[]> $map */
        $map = $this->metadata->get(['app', 'file', 'extensionMimeTypeMap']) ?? [];

        $secondaryMatch = null;

        foreach ($map as $extension => $typeList) {
            if (($typeList[0] ?? null) === $mimeType) {
                return $extension;
            }

            if ($secondaryMatch === null && in_array($mimeType, $typeList, true)) {
                $secondaryMatch = $extension;
            }
        }

        return $secondaryMatch;
    }

    private function getAttachmentRepository(): AttachmentRepository
    {
        /** @var AttachmentRepository */
        return $this->entityManager->getRepositoryByClass(Attachment::class);
    }
}
