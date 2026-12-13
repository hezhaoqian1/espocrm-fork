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
use Espo\Core\Api\ResponseWrapper;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment as AttachmentEntity;
use Espo\EntryPoints\Attachment as AttachmentEntryPoint;
use Espo\ORM\Repository\RDBRepository;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Throwable;

class AttachmentEntryPointSecurityTest extends TestCase
{
    private const string EXPECTED_SANDBOX_CSP =
        "default-src 'none'; script-src 'none'; object-src 'none'; form-action 'none'; " .
        "style-src 'unsafe-inline'; sandbox;";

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
     * @return AttachmentEntity&MockObject
     */
    private function createAttachment(
        string $id = 'att-1',
        ?string $name = 'file.png',
        ?string $type = 'image/png',
        bool $isBeingUploaded = false,
    ): AttachmentEntity {
        $attachment = $this->createMock(AttachmentEntity::class);
        $attachment->method('getId')->willReturn($id);
        $attachment->method('getName')->willReturn($name);
        $attachment->method('getType')->willReturn($type);
        $attachment->method('isBeingUploaded')->willReturn($isBeingUploaded);

        return $attachment;
    }

    /**
     * @param list<string> $allowedFileTypeList
     */
    private function createEntryPoint(
        AttachmentEntity $attachment,
        string $body = 'file-bytes',
        bool $expectStorageAccess = true,
        array $allowedFileTypeList = [
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
            'image/svg+xml',
            'image/avif',
        ],
    ): AttachmentEntryPoint {
        $repository = $this->createMock(RDBRepository::class);
        $repository->method('getById')->with($attachment->getId())->willReturn($attachment);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(AttachmentEntity::class)
            ->willReturn($repository);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->with($attachment)->willReturn(true);

        $fileStorageManager = $this->createMock(FileStorageManager::class);

        if ($expectStorageAccess) {
            $fileStorageManager->method('exists')->with($attachment)->willReturn(true);
            $fileStorageManager->method('getStream')
                ->with($attachment)
                ->willReturn(Utils::streamFor($body));
        } else {
            $fileStorageManager->expects($this->never())->method('exists');
            $fileStorageManager->expects($this->never())->method('getStream');
            $fileStorageManager->expects($this->never())->method('getSize');
        }

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['app', 'image', 'allowedFileTypeList'])
            ->willReturn($allowedFileTypeList);

        return new AttachmentEntryPoint(
            $fileStorageManager,
            $entityManager,
            $acl,
            $metadata,
        );
    }

    /**
     * @return array<string, array{?string, string}>
     */
    public static function svgNavigationSecFetchDestProvider(): array
    {
        return [
            'missing Sec-Fetch-Dest' => [null, 'image/svg+xml'],
            'document navigation' => ['document', 'image/svg+xml'],
            'iframe navigation' => ['iframe', 'image/svg+xml'],
            'object embed' => ['object', 'image/svg+xml'],
            'embed tag' => ['embed', 'image/svg+xml'],
            'empty header' => ['', 'image/svg+xml'],
            'multi-value header' => ['image, document', 'image/svg+xml'],
            'parameterized uppercase svg' => ['document', 'IMAGE/SVG+XML; charset=utf-8'],
        ];
    }

    #[DataProvider('svgNavigationSecFetchDestProvider')]
    public function testSvgTopLevelNavigationForcesAttachmentWithHardenedHeaders(
        ?string $secFetchDest,
        string $rawMimeType,
    ): void {
        $attachment = $this->createAttachment(
            id: 'att-svg',
            name: 'vector.svg',
            type: $rawMimeType,
        );

        $entryPoint = $this->createEntryPoint(
            $attachment,
            '<svg xmlns="http://www.w3.org/2000/svg"><foreignObject><form/></foreignObject></svg>',
        );

        $headers = $secFetchDest !== null ? ['Sec-Fetch-Dest' => $secFetchDest] : [];
        $response = $this->createResponse();

        $entryPoint->run($this->createRequest(['id' => 'att-svg'], $headers), $response);

        $csp = (string) $response->getHeader('Content-Security-Policy');

        $this->assertSame('image/svg+xml', $response->getHeader('Content-Type'));
        $this->assertSame('attachment;filename="vector.svg"', $response->getHeader('Content-Disposition'));
        $this->assertSame('Sec-Fetch-Dest', $response->getHeader('Vary'));
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertSame('private, max-age=864000, immutable', $response->getHeader('Cache-Control'));
        $this->assertSame(self::EXPECTED_SANDBOX_CSP, $csp);
        $this->assertStringContainsString("default-src 'none'", $csp);
        $this->assertStringContainsString("form-action 'none'", $csp);
        $this->assertStringContainsString('sandbox', $csp);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function svgImageSecFetchDestProvider(): array
    {
        return [
            'exact image token' => ['image'],
            'uppercase with whitespace' => ['  IMAGE  '],
        ];
    }

    #[DataProvider('svgImageSecFetchDestProvider')]
    public function testSvgWithSecFetchDestImageReturnsInlineWithVaryNoSniffAndSandboxCsp(
        string $secFetchDest,
    ): void {
        $attachment = $this->createAttachment(
            id: 'att-svg-img',
            name: 'icon.svg',
            type: 'image/svg+xml',
        );

        $entryPoint = $this->createEntryPoint(
            $attachment,
            '<svg xmlns="http://www.w3.org/2000/svg"/>',
        );

        $response = $this->createResponse();

        $entryPoint->run(
            $this->createRequest(['id' => 'att-svg-img'], ['Sec-Fetch-Dest' => $secFetchDest]),
            $response,
        );

        $this->assertSame('image/svg+xml', $response->getHeader('Content-Type'));
        $this->assertSame('inline;filename="icon.svg"', $response->getHeader('Content-Disposition'));
        $this->assertSame('Sec-Fetch-Dest', $response->getHeader('Vary'));
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertSame(self::EXPECTED_SANDBOX_CSP, $response->getHeader('Content-Security-Policy'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validPngMimeProvider(): array
    {
        return [
            'plain png' => ['image/png'],
            'parameterized png' => ['image/png; charset=utf-8'],
            'parameterized png with legal RFC 9110 HTAB' => ["image/png;\tcharset=utf-8"],
            'uppercase png' => ['IMAGE/PNG'],
        ];
    }

    #[DataProvider('validPngMimeProvider')]
    public function testRegularPngReturnsInlineNormalizedWithoutVary(string $rawMimeType): void
    {
        $attachment = $this->createAttachment(
            id: 'att-png',
            name: 'photo.png',
            type: $rawMimeType,
        );

        $entryPoint = $this->createEntryPoint($attachment, 'png-bytes');
        $response = $this->createResponse();

        $entryPoint->run($this->createRequest(['id' => 'att-png']), $response);

        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertSame('inline;filename="photo.png"', $response->getHeader('Content-Disposition'));
        $this->assertNull($response->getHeader('Vary'));
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertSame('private, max-age=864000, immutable', $response->getHeader('Cache-Control'));
        $this->assertSame(self::EXPECTED_SANDBOX_CSP, $response->getHeader('Content-Security-Policy'));
    }

    public function testBeingUploadedThrowsForbiddenSilentWithoutTouchingStorage(): void
    {
        $attachment = $this->createAttachment(
            id: 'att-uploading',
            name: 'partial.png',
            type: 'image/png',
            isBeingUploaded: true,
        );

        $entryPoint = $this->createEntryPoint($attachment, expectStorageAccess: false);

        $this->expectException(ForbiddenSilent::class);
        $this->expectExceptionMessage('Attachment is being uploaded.');

        $entryPoint->run($this->createRequest(['id' => 'att-uploading']), $this->createResponse());
    }

    /**
     * @return array<string, array{?string, bool}>
     */
    public static function forbiddenMimeTypeProvider(): array
    {
        return [
            'NUL byte in MIME' => ["image/p\x00ng", true],
            'CRLF header injection in MIME' => ["image/png\r\nX-Injected: 1", true],
            'CRLF injection in MIME parameter' => ["image/png; charset=utf-8\r\nX-Injected: 1", true],
            'disallowed HTML type' => ['text/html', false],
            'empty MIME type' => ['', false],
            'null MIME type' => [null, false],
        ];
    }

    #[DataProvider('forbiddenMimeTypeProvider')]
    public function testControlCharAndDisallowedMimeTypesThrowForbiddenSilentWithoutTouchingStorage(
        ?string $rawMimeType,
        bool $hasControlChars,
    ): void {
        $attachment = $this->createAttachment(
            id: 'att-bad-mime',
            name: 'bad.png',
            type: $rawMimeType,
        );

        $entryPoint = $this->createEntryPoint($attachment, expectStorageAccess: false);

        $thrown = null;

        try {
            $entryPoint->run($this->createRequest(['id' => 'att-bad-mime']), $this->createResponse());
        } catch (Throwable $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf(ForbiddenSilent::class, $thrown);

        if ($hasControlChars) {
            $this->assertSame('Not allowed file type.', $thrown->getMessage());
            $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0A-\x1F\x7F]/', $thrown->getMessage());
        }
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function dangerousFileNameProvider(): array
    {
        return [
            'unix path traversal' => [
                '../../etc/passwd.png',
                'image/png',
                'inline',
                'passwd.png',
            ],
            'windows path traversal' => [
                '..\\..\\evil.svg',
                'image/svg+xml',
                'attachment',
                'evil.svg',
            ],
            'quotes and CRLF injection' => [
                "quote\"and\r\nX-Injected: 1.png",
                'image/png',
                'inline',
                'quote\"andX-Injected: 1.png',
            ],
            'path prefix and parameter escape attempt' => [
                "dir/sub/a\"; filename*=UTF-8''evil.html",
                'image/png',
                'inline',
                "a\\\"; filename*=UTF-8''evil.html",
            ],
            'control chars and trailing backslash' => [
                "evil\x00\x07\x1F\x7Ffile\\",
                'image/png',
                'inline',
                'evilfile',
            ],
            'traversal only name' => [
                '../../',
                'image/png',
                'inline',
                '',
            ],
        ];
    }

    #[DataProvider('dangerousFileNameProvider')]
    public function testDangerousFileNamesAreSanitized(
        string $rawName,
        string $mimeType,
        string $expectedDisposition,
        string $expectedSanitizedName,
    ): void {
        $attachment = $this->createAttachment(
            id: 'att-name',
            name: $rawName,
            type: $mimeType,
        );

        $entryPoint = $this->createEntryPoint($attachment, 'bytes');
        $response = $this->createResponse();

        $entryPoint->run($this->createRequest(['id' => 'att-name']), $response);

        $disposition = (string) $response->getHeader('Content-Disposition');

        $this->assertSame($expectedDisposition . ';filename="' . $expectedSanitizedName . '"', $disposition);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $disposition);
        $this->assertStringNotContainsString('..', $disposition);
        $this->assertStringNotContainsString('/', $disposition);
    }
}
