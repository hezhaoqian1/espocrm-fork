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
use Espo\Core\Utils\File\MimeType;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\Security\UrlCheck;
use Espo\Entities\Attachment as Attachment;
use Espo\ORM\EntityManager;
use Espo\Repositories\Attachment as AttachmentRepository;
use RuntimeException;

use const PATHINFO_EXTENSION;
use const PATHINFO_FILENAME;
use const PHP_URL_PATH;

class UploadUrlService
{
    private const int CHUNK_SIZE = 8 * 1024;
    private const int TIMEOUT = 15;
    private const int CONNECT_TIMEOUT = 10;
    private const int MAX_NAME_LENGTH = 255;
    private const int DEFAULT_MAX_SIZE = 50 * 1024 * 1024;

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

        $attachment
            ->setName($this->resolveNormalizedFileName($url, $type))
            ->setType($type)
            ->setContents($contents);

        $checker = $this->injectableFactory->create(Checker::class);
        $checker->checkTypeImage($attachment);
        $checker->checkType($attachment);

        $this->getAttachmentRepository()->save($attachment);

        $attachment->clear(Attachment::FIELD_CONTENTS);

        return $attachment;
    }

    private function resolveNormalizedFileName(string $url, string $type): string
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $rawBase = basename($path);
        $pathExt = strtolower(pathinfo($rawBase, PATHINFO_EXTENSION));

        if ($pathExt !== '' && $this->mimeType->getMimeTypeByExtension($pathExt) === $type) {
            $ext = $pathExt;
            $stem = pathinfo($rawBase, PATHINFO_FILENAME);
        } else {
            $resolvedExt = $this->findPrimaryExtensionForMimeType($type);

            if ($resolvedExt !== null) {
                $ext = strtolower($resolvedExt);
                $stem = $pathExt !== '' ?
                    pathinfo($rawBase, PATHINFO_FILENAME) :
                    $rawBase;
            } else {
                $ext = '';
                $stem = $rawBase;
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
            /** @var string $extension */
            $extension = preg_replace('#\?.*#', '', pathinfo($url, PATHINFO_EXTENSION));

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
