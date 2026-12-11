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

namespace tests\unit\Espo\EntryPoints;

use Espo\Core\Acl;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseWrapper;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Exceptions\NotFoundSilent;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Settings;
use Espo\EntryPoints\Download;
use Espo\EntryPoints\Image;
use Espo\EntryPoints\LogoImage;
use Espo\ORM\Repository\RDBRepository;
use Espo\Repositories\Attachment as AttachmentRepository;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ImageAndDownloadSecurityTest extends TestCase
{
    /**
     * @param array<string, ?string> $queryParams
     * @param array<string, ?string> $headers
     * @return Request&MockObject
     */
    private function createRequest(array $queryParams = [], array $headers = []): Request
    {
        $request = $this->createMock(Request::class);

        $request->method('getQueryParam')
            ->willReturnCallback(static fn (string $name): ?string => $queryParams[$name] ?? null);

        $request->method('getHeader')
            ->willReturnCallback(static fn (string $name): ?string => $headers[$name] ?? null);

        return $request;
    }

    private function createResponse(): ResponseWrapper
    {
        return new ResponseWrapper(new Psr7Response());
    }

    /**
     * @return Attachment&MockObject
     */
    private function createAttachment(
        string $id = 'att-1',
        ?string $name = 'file.png',
        ?string $type = 'image/png',
        bool $isBeingUploaded = false,
    ): Attachment {
        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn($id);
        $attachment->method('getSourceId')->willReturn($id);
        $attachment->method('getName')->willReturn($name);
        $attachment->method('getType')->willReturn($type);
        $attachment->method('isBeingUploaded')->willReturn($isBeingUploaded);

        return $attachment;
    }

    /**
     * @param list<string> $allowedFileTypeList
     * @param list<string> $resizableFileTypeList
     * @return Metadata&MockObject
     */
    private function createImageMetadata(
        array $allowedFileTypeList = [
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
            'image/svg+xml',
            'image/avif',
        ],
        array $resizableFileTypeList = [
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
        ],
    ): Metadata {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (array|string $key) use ($allowedFileTypeList, $resizableFileTypeList): mixed {
                return match ($key) {
                    ['app', 'image', 'allowedFileTypeList'] => $allowedFileTypeList,
                    ['app', 'image', 'resizableFileTypeList'] => $resizableFileTypeList,
                    ['app', 'image', 'sizes'] => ['small' => [128, 128]],
                    default => null,
                };
            }
        );

        return $metadata;
    }

    public function testImageShowThrowsForbiddenSilentWhenBeingUploadedWithoutTouchingFilesystemOrThumbs(): void
    {
        $attachment = $this->createAttachment(
            id: 'att-uploading',
            name: 'partial.png',
            type: 'image/png',
            isBeingUploaded: true,
        );

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('getById')->with('att-uploading')->willReturn($attachment);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(Attachment::class)
            ->willReturn($repository);
        $entityManager->expects($this->never())->method('getRepository');

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->once())->method('checkEntity')->with($attachment)->willReturn(true);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->never())->method('getStream');
        $fileStorageManager->expects($this->never())->method('getSize');

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->expects($this->never())->method('isFile');
        $fileManager->expects($this->never())->method('getContents');
        $fileManager->expects($this->never())->method('putContents');

        $config = $this->createMock(Config::class);
        $metadata = $this->createImageMetadata();

        $entryPoint = new Image(
            $fileStorageManager,
            $fileManager,
            $acl,
            $entityManager,
            $config,
            $metadata,
        );

        $request = $this->createRequest([
            'id' => 'att-uploading',
            'size' => 'small',
        ]);
        $response = $this->createResponse();

        $this->expectException(ForbiddenSilent::class);
        $this->expectExceptionMessage('Attachment is being uploaded.');

        $entryPoint->run($request, $response);
    }

    public function testImageShowSubclassCompatibilityAndUploadBlockWithAccessCheckDisabled(): void
    {
        $attachment = $this->createAttachment(
            id: 'att-avatar',
            name: 'avatar.png',
            type: 'image/png',
            isBeingUploaded: true,
        );

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('getById')->with('att-avatar')->willReturn($attachment);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(Attachment::class)
            ->willReturn($repository);

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('checkEntity');

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->never())->method('getStream');

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->expects($this->never())->method('isFile');
        $fileManager->expects($this->never())->method('putContents');

        $config = $this->createMock(Config::class);
        $metadata = $this->createImageMetadata();

        $entryPoint = new class (
            $fileStorageManager,
            $fileManager,
            $acl,
            $entityManager,
            $config,
            $metadata,
        ) extends Image {
            public function showAsAvatar(Request $request, Response $response, string $id, ?string $size): void
            {
                $this->show(
                    request: $request,
                    response: $response,
                    id: $id,
                    size: $size,
                    disableAccessCheck: true,
                    noCacheHeaders: true,
                );
            }
        };

        $this->expectException(ForbiddenSilent::class);
        $this->expectExceptionMessage('Attachment is being uploaded.');

        $entryPoint->showAsAvatar(
            $this->createRequest(),
            $this->createResponse(),
            'att-avatar',
            'small',
        );
    }

    public function testImageSetsNoSniffAndInlineDispositionForRasterImage(): void
    {
        $attachment = $this->createAttachment(
            id: 'att-png',
            name: 'photo.png',
            type: 'image/png',
            isBeingUploaded: false,
        );

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('getById')->with('att-png')->willReturn($attachment);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(Attachment::class)
            ->willReturn($repository);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->with($attachment)->willReturn(true);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->method('getStream')
            ->with($attachment)
            ->willReturn(Utils::streamFor('png-bytes'));

        $entryPoint = new Image(
            $fileStorageManager,
            $this->createMock(FileManager::class),
            $acl,
            $entityManager,
            $this->createMock(Config::class),
            $this->createImageMetadata(),
        );

        $request = $this->createRequest(['id' => 'att-png']);
        $response = $this->createResponse();

        $entryPoint->run($request, $response);

        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertNull($response->getHeader('Vary'));
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertSame('inline;filename="photo.png"', $response->getHeader('Content-Disposition'));
        $this->assertSame('private, max-age=864000, immutable', $response->getHeader('Cache-Control'));
    }

    /**
     * @return array<string, array{?string, string}>
     */
    public static function svgSecFetchDestProvider(): array
    {
        return [
            'embed forces attachment' => ['embed', 'attachment'],
            'object forces attachment' => ['object', 'attachment'],
            'document forces attachment' => ['document', 'attachment'],
            'iframe forces attachment' => ['iframe', 'attachment'],
            'frame forces attachment' => ['frame', 'attachment'],
            'empty token forces attachment' => ['empty', 'attachment'],
            'empty header forces attachment' => ['', 'attachment'],
            'missing header forces attachment' => [null, 'attachment'],
            'multi-value header forces attachment' => ['image, document', 'attachment'],
            'image allows inline' => ['image', 'inline'],
            'uppercase whitespace image allows inline' => ['  IMAGE  ', 'inline'],
        ];
    }

    #[DataProvider('svgSecFetchDestProvider')]
    public function testImageSvgDispositionUsesSecFetchDestWhitelist(
        ?string $secFetchDest,
        string $expectedDisposition,
    ): void {
        $attachment = $this->createAttachment(
            id: 'att-svg',
            name: 'vector.svg',
            type: 'image/svg+xml',
            isBeingUploaded: false,
        );

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('getById')->with('att-svg')->willReturn($attachment);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(Attachment::class)
            ->willReturn($repository);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->with($attachment)->willReturn(true);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->method('getStream')
            ->with($attachment)
            ->willReturn(Utils::streamFor('<svg xmlns="http://www.w3.org/2000/svg"/>'));

        $entryPoint = new Image(
            $fileStorageManager,
            $this->createMock(FileManager::class),
            $acl,
            $entityManager,
            $this->createMock(Config::class),
            $this->createImageMetadata(),
        );

        $headers = $secFetchDest !== null ? ['Sec-Fetch-Dest' => $secFetchDest] : [];
        $request = $this->createRequest(['id' => 'att-svg'], $headers);
        $response = $this->createResponse();

        $entryPoint->run($request, $response);

        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertSame('Sec-Fetch-Dest', $response->getHeader('Vary'));
        $this->assertSame(
            $expectedDisposition . ';filename="vector.svg"',
            $response->getHeader('Content-Disposition')
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function dangerousFileNameProvider(): array
    {
        return [
            'backslash quote and CRLF' => [
                "foo\\\"bar\r\n.png",
                'foo\\\\\\"bar.png',
            ],
            'control chars NUL BEL US DEL and trailing backslash' => [
                "evil\x00\x07\x1F\x7Ffile\\",
                'evilfile\\\\',
            ],
            'parameter escape attempt' => [
                "a\\\"; filename*=UTF-8''evil.html",
                "a\\\\\\\"; filename*=UTF-8''evil.html",
            ],
        ];
    }

    #[DataProvider('dangerousFileNameProvider')]
    public function testImageSanitizeFileNameStripsControlsAndEscapesBackslashBeforeQuote(
        string $rawName,
        string $expectedSanitizedName,
    ): void {
        $attachment = $this->createAttachment(
            id: 'att-name',
            name: $rawName,
            type: 'image/png',
            isBeingUploaded: false,
        );

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('getById')->with('att-name')->willReturn($attachment);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(Attachment::class)
            ->willReturn($repository);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->with($attachment)->willReturn(true);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->method('getStream')
            ->with($attachment)
            ->willReturn(Utils::streamFor('img'));

        $entryPoint = new Image(
            $fileStorageManager,
            $this->createMock(FileManager::class),
            $acl,
            $entityManager,
            $this->createMock(Config::class),
            $this->createImageMetadata(),
        );

        $request = $this->createRequest(['id' => 'att-name']);
        $response = $this->createResponse();

        $entryPoint->run($request, $response);

        $disposition = $response->getHeader('Content-Disposition');

        $this->assertSame('inline;filename="' . $expectedSanitizedName . '"', $disposition);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', (string) $disposition);
    }

    /**
     * @param list<string> $inlineMimeTypeList
     */
    private function createDownloadEntryPoint(
        Attachment $attachment,
        string $body = 'file-body',
        array $inlineMimeTypeList = ['application/pdf', 'text/plain'],
        bool $expectStorageAccess = true,
    ): Download {
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')
            ->with(Attachment::ENTITY_TYPE, $attachment->getId())
            ->willReturn($attachment);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->with($attachment)->willReturn(true);

        $fileStorageManager = $this->createMock(FileStorageManager::class);

        if ($expectStorageAccess) {
            $fileStorageManager->method('getStream')
                ->with($attachment)
                ->willReturn(Utils::streamFor($body));
        } else {
            $fileStorageManager->expects($this->never())->method('getStream');
            $fileStorageManager->expects($this->never())->method('getSize');
        }

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['app', 'file', 'inlineMimeTypeList'])
            ->willReturn($inlineMimeTypeList);

        return new Download(
            $fileStorageManager,
            $acl,
            $entityManager,
            $metadata,
        );
    }

    public function testDownloadSetsNoSniffHardenedCacheControlAndAttachmentDisposition(): void
    {
        $attachment = $this->createAttachment(
            id: 'att-zip',
            name: 'secret-report.zip',
            type: 'application/zip',
            isBeingUploaded: false,
        );

        $entryPoint = $this->createDownloadEntryPoint($attachment, 'zip-bytes');

        $request = $this->createRequest(['id' => 'att-zip']);
        $response = $this->createResponse();

        $entryPoint->run($request, $response);

        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertSame(
            'private, no-store, max-age=0, must-revalidate',
            $response->getHeader('Cache-Control')
        );
        $this->assertSame('application/zip', $response->getHeader('Content-Type'));
        $this->assertSame('attachment;filename="secret-report.zip"', $response->getHeader('Content-Disposition'));
        $this->assertNull($response->getHeader('Content-Security-Policy'));
    }

    /**
     * @return array<string, array{?string}>
     */
    public static function emptyMimeTypeProvider(): array
    {
        return [
            'null mime type' => [null],
            'empty string mime type' => [''],
            'whitespace mime type' => ['   '],
        ];
    }

    #[DataProvider('emptyMimeTypeProvider')]
    public function testDownloadFallsBackToOctetStreamWhenMimeTypeEmpty(?string $mimeType): void
    {
        $attachment = $this->createAttachment(
            id: 'att-empty-mime',
            name: 'payload.bin',
            type: $mimeType,
            isBeingUploaded: false,
        );

        $entryPoint = $this->createDownloadEntryPoint($attachment, 'raw-bytes');

        $request = $this->createRequest(['id' => 'att-empty-mime']);
        $response = $this->createResponse();

        $entryPoint->run($request, $response);

        $this->assertSame('application/octet-stream', $response->getHeader('Content-Type'));
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertSame(
            'private, no-store, max-age=0, must-revalidate',
            $response->getHeader('Cache-Control')
        );
        $this->assertSame('attachment;filename="payload.bin"', $response->getHeader('Content-Disposition'));
    }

    #[DataProvider('dangerousFileNameProvider')]
    public function testDownloadSanitizesDangerousFileName(
        string $rawName,
        string $expectedSanitizedName,
    ): void {
        $attachment = $this->createAttachment(
            id: 'att-bad-name',
            name: $rawName,
            type: 'application/octet-stream',
            isBeingUploaded: false,
        );

        $entryPoint = $this->createDownloadEntryPoint($attachment, 'bytes');

        $request = $this->createRequest(['id' => 'att-bad-name']);
        $response = $this->createResponse();

        $entryPoint->run($request, $response);

        $disposition = $response->getHeader('Content-Disposition');

        $this->assertSame('attachment;filename="' . $expectedSanitizedName . '"', $disposition);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', (string) $disposition);
    }

    public function testDownloadInlineResponseSetsHardenedCspNoSniffAndCacheControl(): void
    {
        $attachment = $this->createAttachment(
            id: 'att-pdf',
            name: 'statement.pdf',
            type: 'application/pdf',
            isBeingUploaded: false,
        );

        $entryPoint = $this->createDownloadEntryPoint($attachment, '%PDF-1.7');

        $request = $this->createRequest(['id' => 'att-pdf']);
        $response = $this->createResponse();

        $entryPoint->run($request, $response);

        $csp = (string) $response->getHeader('Content-Security-Policy');

        $this->assertSame('inline;filename="statement.pdf"', $response->getHeader('Content-Disposition'));
        $this->assertSame('application/pdf', $response->getHeader('Content-Type'));
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertSame(
            'private, no-store, max-age=0, must-revalidate',
            $response->getHeader('Cache-Control')
        );
        $this->assertStringContainsString("default-src 'none'", $csp);
        $this->assertStringContainsString("script-src 'none'", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);
        $this->assertStringContainsString("media-src 'self'", $csp);
        $this->assertStringContainsString("img-src 'self'", $csp);
        $this->assertStringContainsString("base-uri 'none'", $csp);
        $this->assertStringContainsString("form-action 'none'", $csp);
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);
        $this->assertStringNotContainsString("default-src 'self'", $csp);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function inlineMediaMimeProvider(): array
    {
        return [
            'mp4 video' => ['video/mp4', 'demo.mp4'],
            'mp3 audio' => ['audio/mpeg', 'voice.mp3'],
        ];
    }

    #[DataProvider('inlineMediaMimeProvider')]
    public function testDownloadInlineMediaAllowsSelfMediaSourceUnderHardenedCsp(
        string $mimeType,
        string $fileName,
    ): void {
        $attachment = $this->createAttachment(
            id: 'att-media-' . md5($mimeType),
            name: $fileName,
            type: $mimeType,
            isBeingUploaded: false,
        );

        $entryPoint = $this->createDownloadEntryPoint(
            attachment: $attachment,
            body: 'media-bytes',
            inlineMimeTypeList: ['application/pdf', 'text/plain', 'video/mp4', 'audio/mpeg'],
        );

        $request = $this->createRequest(['id' => $attachment->getId()]);
        $response = $this->createResponse();

        $entryPoint->run($request, $response);

        $csp = (string) $response->getHeader('Content-Security-Policy');

        $this->assertSame('inline;filename="' . $fileName . '"', $response->getHeader('Content-Disposition'));
        $this->assertSame($mimeType, $response->getHeader('Content-Type'));
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertStringContainsString("default-src 'none'", $csp);
        $this->assertStringContainsString("media-src 'self'", $csp);
        $this->assertStringContainsString("img-src 'self'", $csp);
        $this->assertStringContainsString("script-src 'none'", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);
    }

    public function testDownloadThrowsForbiddenWhenBeingUploadedWithoutTouchingStorage(): void
    {
        $attachment = $this->createAttachment(
            id: 'att-dl-uploading',
            name: 'chunked.pdf',
            type: 'application/pdf',
            isBeingUploaded: true,
        );

        $entryPoint = $this->createDownloadEntryPoint(
            attachment: $attachment,
            expectStorageAccess: false,
        );

        $request = $this->createRequest(['id' => 'att-dl-uploading']);
        $response = $this->createResponse();

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Attachment is being uploaded.');

        $entryPoint->run($request, $response);
    }

    public function testImageNormalizesParameterizedSvgMimeTypeAndSetsVary(): void
    {
        $attachment = $this->createAttachment(
            id: 'att-svg-param',
            name: 'vector.svg',
            type: 'IMAGE/SVG+XML; charset=utf-8',
            isBeingUploaded: false,
        );

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('getById')->with('att-svg-param')->willReturn($attachment);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(Attachment::class)
            ->willReturn($repository);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->with($attachment)->willReturn(true);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->method('getStream')
            ->with($attachment)
            ->willReturn(Utils::streamFor('<svg xmlns="http://www.w3.org/2000/svg"/>'));

        $entryPoint = new Image(
            $fileStorageManager,
            $this->createMock(FileManager::class),
            $acl,
            $entityManager,
            $this->createMock(Config::class),
            $this->createImageMetadata(),
        );

        $request = $this->createRequest(
            ['id' => 'att-svg-param'],
            ['Sec-Fetch-Dest' => 'document'],
        );
        $response = $this->createResponse();

        $entryPoint->run($request, $response);

        $this->assertSame('image/svg+xml', $response->getHeader('Content-Type'));
        $this->assertSame('Sec-Fetch-Dest', $response->getHeader('Vary'));
        $this->assertSame('attachment;filename="vector.svg"', $response->getHeader('Content-Disposition'));
    }

    public function testDownloadStripsControlCharsFromMalformedMimeTypeWithoutPsr7Crash(): void
    {
        $attachment = $this->createAttachment(
            id: 'att-crlf-mime',
            name: 'report.pdf',
            type: "application/pdf\r\nX-Injected: evil\x00",
            isBeingUploaded: false,
        );

        $entryPoint = $this->createDownloadEntryPoint($attachment, '%PDF-1.7');

        $request = $this->createRequest(['id' => 'att-crlf-mime']);
        $response = $this->createResponse();

        $entryPoint->run($request, $response);

        $contentType = (string) $response->getHeader('Content-Type');

        $this->assertSame('application/octet-stream', $contentType);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $contentType);
        $this->assertSame('attachment;filename="report.pdf"', $response->getHeader('Content-Disposition'));
        $this->assertNull($response->getHeader('Content-Security-Policy'));
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
    }

    public function testImageRejectsMimeTypeWithControlChars(): void
    {
        $attachment = $this->createAttachment(
            id: 'att-ctrl-mime',
            name: 'photo.png',
            type: "image/p\x00ng",
            isBeingUploaded: false,
        );

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('getById')->with('att-ctrl-mime')->willReturn($attachment);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(Attachment::class)
            ->willReturn($repository);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->with($attachment)->willReturn(true);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->never())->method('getStream');

        $entryPoint = new Image(
            $fileStorageManager,
            $this->createMock(FileManager::class),
            $acl,
            $entityManager,
            $this->createMock(Config::class),
            $this->createImageMetadata(),
        );

        $this->expectException(ForbiddenSilent::class);

        $entryPoint->run($this->createRequest(['id' => 'att-ctrl-mime']), $this->createResponse());
    }

    public function testImageAllowsLegalRfc9110HtabInParameterizedMimeType(): void
    {
        $attachment = $this->createAttachment(
            id: 'att-htab-png',
            name: 'photo.png',
            type: "image/png;\tcharset=utf-8",
            isBeingUploaded: false,
        );

        $repository = $this->createMock(RDBRepository::class);
        $repository->method('getById')->with('att-htab-png')->willReturn($attachment);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(Attachment::class)
            ->willReturn($repository);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->with($attachment)->willReturn(true);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->method('getStream')
            ->with($attachment)
            ->willReturn(Utils::streamFor('png-bytes'));

        $entryPoint = new Image(
            $fileStorageManager,
            $this->createMock(FileManager::class),
            $acl,
            $entityManager,
            $this->createMock(Config::class),
            $this->createImageMetadata(),
        );

        $response = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => 'att-htab-png']), $response);

        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertNull($response->getHeader('Vary'));
        $this->assertSame('inline;filename="photo.png"', $response->getHeader('Content-Disposition'));
    }

    public function testDownloadAllowsLegalRfc9110HtabInParameterizedMimeType(): void
    {
        $attachment = $this->createAttachment(
            id: 'att-htab-pdf',
            name: 'report.pdf',
            type: "application/pdf;\tname=\"report.pdf\"",
            isBeingUploaded: false,
        );

        $entryPoint = $this->createDownloadEntryPoint($attachment, '%PDF-1.7');

        $response = $this->createResponse();
        $entryPoint->run($this->createRequest(['id' => 'att-htab-pdf']), $response);

        $this->assertSame("application/pdf;\tname=\"report.pdf\"", $response->getHeader('Content-Type'));
        $this->assertSame('attachment;filename="report.pdf"', $response->getHeader('Content-Disposition'));
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
    }

    /**
     * Repro for P2-1:
     * LogoImage (NoAuth, executes under system user where ACL checkEntity returns true) MUST enforce
     * allowedRelatedTypeList / allowedFieldList BEFORE isBeingUploaded() and isAllowedAttachmentType()
     * so unauthenticated probes receive 404 NotFoundSilent (identical to non-existent IDs) rather than
     * a 403-vs-404 attachment existence/type oracle.
     */
    public function testLogoImageReturnsNotFoundSilentInsteadOfForbiddenForDisallowedNonImageOrUploadingAttachment(): void
    {
        $cases = [
            'non-logo PDF attachment' => [
                'id' => 'att-email-pdf',
                'type' => 'application/pdf',
                'isBeingUploaded' => false,
                'relatedType' => 'Email',
                'targetField' => 'attachments',
            ],
            'non-logo uploading image attachment' => [
                'id' => 'att-email-uploading',
                'type' => 'image/png',
                'isBeingUploaded' => true,
                'relatedType' => 'Email',
                'targetField' => 'attachments',
            ],
            'wrong field on Settings with non-image MIME' => [
                'id' => 'att-settings-other',
                'type' => 'application/pdf',
                'isBeingUploaded' => false,
                'relatedType' => Settings::ENTITY_TYPE,
                'targetField' => 'otherField',
            ],
        ];

        foreach ($cases as $label => $case) {
            $attachment = $this->createAttachment(
                id: $case['id'],
                name: 'secret.dat',
                type: $case['type'],
                isBeingUploaded: $case['isBeingUploaded'],
            );
            $attachment->method('getRelatedType')->willReturn($case['relatedType']);
            $attachment->method('getTargetField')->willReturn($case['targetField']);

            $repository = $this->createMock(RDBRepository::class);
            $repository->method('getById')->with($case['id'])->willReturn($attachment);

            $entityManager = $this->createMock(EntityManager::class);
            $entityManager->method('getRDBRepositoryByClass')
                ->with(Attachment::class)
                ->willReturn($repository);

            // Simulates NoAuth system user context where ACL permits all attachments.
            $acl = $this->createMock(Acl::class);
            $acl->method('checkEntity')->with($attachment)->willReturn(true);

            $fileStorageManager = $this->createMock(FileStorageManager::class);
            $fileStorageManager->expects($this->never())->method('getStream');

            $entryPoint = new LogoImage(
                $fileStorageManager,
                $this->createMock(FileManager::class),
                $acl,
                $entityManager,
                $this->createMock(Config::class),
                $this->createImageMetadata(),
            );

            $thrown = null;

            try {
                $entryPoint->run($this->createRequest(['id' => $case['id']]), $this->createResponse());
            } catch (\Throwable $e) {
                $thrown = $e;
            }

            $this->assertInstanceOf(
                NotFoundSilent::class,
                $thrown,
                "LogoImage must return NotFoundSilent (404) for {$label}, not ForbiddenSilent (403)."
            );
        }
    }

    /**
     * Repro for P2-1:
     * Corrupt image file in thumbnail path must not leak output buffer or crash with uncaught TypeError/warning,
     * and valid thumbnail generation must succeed cleanly.
     */
    public function testImageThumbnailPathHandlesCorruptAndValidImagesWithoutLeakingOutputBuffer(): void
    {
        $corruptPath = tempnam(sys_get_temp_dir(), 'espo_img_corrupt_');
        $validPath = tempnam(sys_get_temp_dir(), 'espo_img_valid_');
        $this->assertNotFalse($corruptPath);
        $this->assertNotFalse($validPath);

        try {
            // Craft a minimal PNG header with invalid/corrupt image payload so getimagesize fails or GD rejects it.
            file_put_contents($corruptPath, "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x00\x00\x00\x00\x00\x08\x02\x00\x00\x00");

            $gd = imagecreatetruecolor(20, 20);
            $this->assertNotFalse($gd);
            imagepng($gd, $validPath);

            $obLevelBefore = ob_get_level();

            // 1. Corrupt 0x0 PNG must throw Error cleanly without DivisionByZeroError or OB leak.
            $corruptAtt = $this->createAttachment(id: 'att-corrupt', name: 'bad.png', type: 'image/png');
            $repo = $this->createMock(AttachmentRepository::class);
            $repo->method('getById')->willReturnMap([
                ['att-corrupt', $corruptAtt],
                ['att-valid', $validAtt = $this->createAttachment(id: 'att-valid', name: 'ok.png', type: 'image/png')],
            ]);
            $repo->method('getFilePath')->willReturnMap([
                [$corruptAtt, $corruptPath],
                [$validAtt, $validPath],
            ]);

            $entityManager = $this->createMock(EntityManager::class);
            $entityManager->method('getRDBRepositoryByClass')
                ->with(Attachment::class)
                ->willReturn($repo);
            $entityManager->method('getRepository')
                ->with(Attachment::ENTITY_TYPE)
                ->willReturn($repo);

            $acl = $this->createMock(Acl::class);
            $acl->method('checkEntity')->willReturn(true);

            $config = $this->createMock(Config::class);
            $config->method('get')->willReturnCallback(
                static fn (string $key, mixed $default = null): mixed => $key === 'thumbImageCacheDisabled' ? true : $default
            );

            $fileManager = $this->createMock(FileManager::class);
            $fileManager->method('isFile')->willReturn(true);

            $entryPoint = new Image(
                $this->createMock(FileStorageManager::class),
                $fileManager,
                $acl,
                $entityManager,
                $config,
                $this->createImageMetadata(),
            );

            $corruptThrown = null;

            try {
                $entryPoint->run(
                    $this->createRequest(['id' => 'att-corrupt', 'size' => 'small']),
                    $this->createResponse()
                );
            } catch (\Throwable $e) {
                $corruptThrown = $e;
            }

            $this->assertInstanceOf(Error::class, $corruptThrown);
            $this->assertSame($obLevelBefore, ob_get_level());

            // 2. Valid 20x20 PNG thumbnail succeeds and preserves OB level.
            $validResponse = $this->createResponse();
            $entryPoint->run(
                $this->createRequest(['id' => 'att-valid', 'size' => 'small']),
                $validResponse
            );

            $this->assertSame($obLevelBefore, ob_get_level());
            $this->assertSame('image/png', $validResponse->getHeader('Content-Type'));
            $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", (string) $validResponse->getBody());
        } finally {
            @unlink($corruptPath);
            @unlink($validPath);
        }
    }
}
