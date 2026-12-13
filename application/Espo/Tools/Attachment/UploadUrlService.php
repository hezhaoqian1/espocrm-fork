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
use Espo\Core\HttpClient\Client;
use Espo\Core\HttpClient\ClientFactory;
use Espo\Core\HttpClient\Options;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\File\MimeType;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\Security\UrlCheck;
use Espo\Entities\Attachment as Attachment;
use Espo\ORM\EntityManager;
use Espo\Repositories\Attachment as AttachmentRepository;
use RuntimeException;

use const PHP_URL_PATH;
use const PHP_URL_SCHEME;

class UploadUrlService
{
    private const int CHUNK_SIZE = 8 * 1024;
    private const int TIMEOUT = 15;
    private const int CONNECT_TIMEOUT = 10;
    private const int MAX_NAME_LENGTH = 255;
    private const int DEFAULT_MAX_SIZE = 50 * 1024 * 1024;

    /**
     * Common image and dynamic endpoint extensions that may not be registered
     * in metadata extensionMimeTypeMap but should still be replaced by the
     * resolved image MIME extension when normalizing URL filenames.
     *
     * @var string[]
     */
    private const array REPLACEABLE_URL_EXTENSIONS = [
        'heic',
        'heif',
        'jfif',
        'jpe',
        'jxl',
        'jp2',
        'ashx',
        'aspx',
        'asp',
        'cgi',
        'do',
        'jsp',
        'jspx',
        'cfm',
    ];

    public function __construct(
        private AccessChecker $accessChecker,
        private Metadata $metadata,
        private EntityManager $entityManager,
        private MimeType $mimeType,
        private DetailsObtainer $detailsObtainer,
        private UrlCheck $urlCheck,
        private ClientFactory $clientFactory,
        private ?Acl $acl = null,
        private ?InjectableFactory $injectableFactory = null,
    ) {}

    /**
     * Upload an image from and URL and store as attachment.
     *
     * @param non-empty-string $url
     * @throws Forbidden
     * @throws Error
     */
    public function uploadImage(string $url, FieldData $data): Attachment
    {
        if ($this->acl === null || $this->injectableFactory === null) {
            throw new RuntimeException("Acl and InjectableFactory are required for UploadUrlService::uploadImage().");
        }

        if (!$this->acl->checkScope(Attachment::ENTITY_TYPE, Table::ACTION_CREATE)) {
            throw new Forbidden("No create access to Attachment.");
        }

        $this->accessChecker->check($data);

        $scheme = parse_url($url, PHP_URL_SCHEME);

        if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)) {
            throw new ForbiddenSilent("Not allowed URL.");
        }

        if (!$this->urlCheck->isUrlAndNotInternal($url)) {
            throw new ForbiddenSilent("Not allowed URL.");
        }

        $attachment = $this->getAttachmentRepository()->getNew()
            ->setName($url)
            ->setTargetField($data->getField())
            ->setRole(Attachment::ROLE_ATTACHMENT);

        if ($data->getParentType() !== null) {
            $attachment->set('parentType', $data->getParentType());
            $attachment->set('relatedType', null);
        } else {
            $attachment->set('parentType', null);
            $attachment->set('relatedType', $data->getRelatedType());
        }

        $maxSize = $this->detailsObtainer->getUploadMaxSize($attachment);
        $effectiveMaxSize = $maxSize > 0 ? $maxSize : self::DEFAULT_MAX_SIZE;

        [$type, $contents] = $this->getImageDataByUrl($url, $effectiveMaxSize) ?? [null, null];

        if (!$type || !$contents) {
            throw new ErrorSilent("Bad image data.");
        }

        $type = strtolower($type);

        $size = mb_strlen($contents, '8bit');

        if ($size > $effectiveMaxSize) {
            throw new Error("File size should not exceed {$effectiveMaxSize} bytes.");
        }

        $normalizedName = $this->resolveNormalizedFileName($url, $type);
        [, $resolvedExt] = $this->splitFileNameAndExtension($normalizedName);
        $primaryType = $resolvedExt !== '' ?
            $this->mimeType->getMimeTypeByExtension($resolvedExt) :
            null;

        if (
            $primaryType !== null &&
            $primaryType !== $type &&
            in_array($type, $this->mimeType->getMimeTypeListByExtension($resolvedExt), true)
        ) {
            $type = strtolower($primaryType);
        }

        $attachment
            ->setName($normalizedName)
            ->setType($type)
            ->setContents($contents);

        try {
            $checker = $this->injectableFactory->create(Checker::class);
            $checker->checkTypeImage($attachment);

            if ($this->detailsObtainer->getFieldType($attachment) !== FieldType::IMAGE) {
                $checker->checkType($attachment);
            }

            $this->getAttachmentRepository()->save($attachment);
        } finally {
            $attachment->clear(Attachment::FIELD_CONTENTS);
        }

        return $attachment;
    }

    private function extractUrlBaseName(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);

        if (!is_string($path) || $path === '') {
            return '';
        }

        $trimmedPath = rtrim($path, '/');

        if ($trimmedPath === '') {
            return '';
        }

        $segments = explode('/', $trimmedPath);
        $rawSegment = end($segments);

        if (!is_string($rawSegment) || $rawSegment === '') {
            return '';
        }

        $decoded = rtrim(rawurldecode($rawSegment), "/\\");

        if (str_contains($decoded, '/') || str_contains($decoded, '\\')) {
            $decodedParts = preg_split('#[/\\\\]+#', $decoded);
            $decoded = is_array($decodedParts) ? (string) end($decodedParts) : '';
        }

        if ($decoded === '' || $decoded === '.' || $decoded === '..') {
            return '';
        }

        return $decoded;
    }

    /**
     * @return array{string, string}
     */
    private function splitFileNameAndExtension(string $baseName): array
    {
        $lastDotPos = strrpos($baseName, '.');

        if ($lastDotPos === false) {
            return [$baseName, ''];
        }

        $stem = substr($baseName, 0, $lastDotPos);
        $ext = strtolower(substr($baseName, $lastDotPos + 1));

        return [$stem, $ext];
    }

    private function isReplaceableExtension(string $extension): bool
    {
        if ($extension === '') {
            return false;
        }

        if ($this->mimeType->getMimeTypeByExtension($extension) !== null) {
            return true;
        }

        return in_array($extension, self::REPLACEABLE_URL_EXTENSIONS, true);
    }

    private function resolveNormalizedFileName(string $url, string $type): string
    {
        $rawBase = $this->extractUrlBaseName($url);
        [$rawStem, $pathExt] = $this->splitFileNameAndExtension($rawBase);

        if ($pathExt !== '' && $this->mimeType->getMimeTypeByExtension($pathExt) === $type) {
            $ext = $pathExt;
            $stem = $rawStem;
        } else {
            $resolvedExt = $this->findPrimaryExtensionForMimeType($type);

            if ($resolvedExt !== null) {
                $ext = strtolower($resolvedExt);
                $stem = $this->isReplaceableExtension($pathExt) ?
                    $rawStem :
                    $rawBase;
            } else {
                $ext = '';
                $stem = $rawBase;
            }
        }

        if (!mb_check_encoding($stem, 'UTF-8')) {
            $prevSub = mb_substitute_character();
            mb_substitute_character('none');

            try {
                $stem = mb_scrub($stem, 'UTF-8');
            } finally {
                mb_substitute_character($prevSub);
            }
        }

        $sanitized = preg_replace('/[\x00-\x1F\x7F\/\\\\]+/', '', $stem);
        $stem = trim($sanitized ?? '', " \t\n\r\0\x0B.");

        if ($stem === '') {
            $stem = 'image';
        }

        $suffix = $ext !== '' ? '.' . $ext : '';
        $maxStemBytes = max(1, self::MAX_NAME_LENGTH - strlen($suffix));

        if (strlen($stem) > $maxStemBytes) {
            $stem = rtrim(mb_strcut($stem, 0, $maxStemBytes, 'UTF-8'), " .");

            if ($stem === '') {
                $stem = 'image';
            }
        }

        return $stem . $suffix;
    }

    private function findPrimaryExtensionForMimeType(string $mimeType): ?string
    {
        $map = $this->metadata->get(['app', 'file', 'extensionMimeTypeMap']);

        if (!is_array($map)) {
            return null;
        }

        foreach ($map as $extension => $typeList) {
            if (is_array($typeList) && isset($typeList[0]) && $typeList[0] === $mimeType) {
                return (string) $extension;
            }
        }

        foreach ($map as $extension => $typeList) {
            if (is_array($typeList) && in_array($mimeType, $typeList, true)) {
                return (string) $extension;
            }
        }

        return null;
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

            if ($e->getCode() === Client::ERROR_CODE_RESPONSE_TOO_LARGE) {
                throw new Error("Image size should not exceed {$effectiveMaxSize} bytes.", previous: $e);
            }

            throw new Error(previous: $e);
        } catch (RuntimeException $e) {
            throw new Error(previous: $e);
        }

        $statusCode = $response->getStatusCode();

        if ($statusCode !== 0 && ($statusCode < 200 || $statusCode >= 300)) {
            $response->getBody()->close();

            return null;
        }

        $type = $response->getHeader('Content-Type')[0] ?? null;

        if ($type) {
            $type = strtolower(trim(explode(';', $type)[0]));
        }

        if (!$type) {
            $rawBase = $this->extractUrlBaseName($url);
            [, $extension] = $this->splitFileNameAndExtension($rawBase);

            if ($extension !== '') {
                $type = $this->mimeType->getMimeTypeByExtension($extension);
            }
        }

        if (!$type) {
            $response->getBody()->close();

            return null;
        }

        /** @var string[] $imageTypeList */
        $imageTypeList = $this->metadata->get('app.image.allowedFileTypeList') ?? [];

        if (!in_array($type, $imageTypeList, true)) {
            $aliasExtension = $this->findPrimaryExtensionForMimeType($type);
            $canonicalType = $aliasExtension !== null ?
                $this->mimeType->getMimeTypeByExtension($aliasExtension) :
                null;

            if ($canonicalType === null || !in_array($canonicalType, $imageTypeList, true)) {
                $response->getBody()->close();

                return null;
            }

            $type = strtolower($canonicalType);
        }

        $body = $response->getBody();

        $contents = '';

        while (!$body->eof()) {
            $chunk = $body->read(self::CHUNK_SIZE);

            if ($chunk === '') {
                break;
            }

            $contents .= $chunk;

            if (strlen($contents) > $effectiveMaxSize) {
                $body->close();

                throw new Error("Image size should not exceed {$effectiveMaxSize} bytes.");
            }
        }

        $body->close();

        return [$type, $contents];
    }

    private function getAttachmentRepository(): AttachmentRepository
    {
        /** @var AttachmentRepository */
        return $this->entityManager->getRepositoryByClass(Attachment::class);
    }
}
