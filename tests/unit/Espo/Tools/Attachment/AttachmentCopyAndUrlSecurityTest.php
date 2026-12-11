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

namespace tests\unit\Espo\Tools\Attachment;

use Espo\Classes\Record\Attachment\UpdateInputFilter;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\ErrorSilent;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\HttpClient\Client;
use Espo\Core\HttpClient\ClientFactory;
use Espo\Core\HttpClient\Exceptions\NotAllowedInternalHost;
use Espo\Core\HttpClient\Options;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Input\Data as InputData;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\File\MimeType;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\Security\HostCheck;
use Espo\Core\Utils\Security\UrlCheck;
use Espo\Entities\Attachment;
use Espo\ORM\EntityManager;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Tools\Attachment\AccessChecker;
use Espo\Tools\Attachment\Checker;
use Espo\Tools\Attachment\DetailsObtainer;
use Espo\Tools\Attachment\FieldData;
use Espo\Tools\Attachment\Service;
use Espo\Tools\Attachment\UploadUrlService;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use stdClass;

class AttachmentCopyAndUrlSecurityTest extends TestCase
{
    private const string VALID_PNG_BASE64 =
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    /** @var string[] */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        $this->tempFiles = [];
    }

    private function writeTempFile(string $contents): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'espo_att_sec_test_' . bin2hex(random_bytes(8));
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return $path;
    }

    private function getValidPngBytes(): string
    {
        $bytes = base64_decode(self::VALID_PNG_BASE64, true);
        $this->assertIsString($bytes);

        return $bytes;
    }

    /**
     * Creates a stateful mock Attachment so getters reflect setters/clears like a real entity.
     *
     * @param array<string, mixed> $initialValues
     * @return Attachment&MockObject
     */
    private function createStatefulAttachment(array $initialValues = []): Attachment
    {
        $state = new stdClass();
        $state->values = $initialValues;

        $attachment = $this->createMock(Attachment::class);

        $attachment->method('set')->willReturnCallback(
            static function (string|stdClass|array $name, mixed $value = null) use ($state, $attachment): Attachment {
                if (is_string($name)) {
                    $state->values[$name] = $value;
                }

                return $attachment;
            }
        );

        $attachment->method('get')->willReturnCallback(
            static fn (string $name): mixed => $state->values[$name] ?? null
        );

        $attachment->method('clear')->willReturnCallback(
            static function (?string $name = null) use ($state, $attachment): Attachment {
                if ($name !== null) {
                    unset($state->values[$name]);
                }

                return $attachment;
            }
        );

        $attachment->method('setName')->willReturnCallback(
            static function (?string $name) use ($state, $attachment): Attachment {
                $state->values['name'] = $name;

                return $attachment;
            }
        );

        $attachment->method('getName')->willReturnCallback(
            static function () use ($state): ?string {
                $val = $state->values['name'] ?? null;

                return is_string($val) ? $val : null;
            }
        );

        $attachment->method('setType')->willReturnCallback(
            static function (?string $type) use ($state, $attachment): Attachment {
                $state->values['type'] = $type;

                return $attachment;
            }
        );

        $attachment->method('getType')->willReturnCallback(
            static function () use ($state): ?string {
                $val = $state->values['type'] ?? null;

                return is_string($val) ? $val : null;
            }
        );

        $attachment->method('setSize')->willReturnCallback(
            static function (?int $size) use ($state, $attachment): Attachment {
                $state->values['size'] = $size;

                return $attachment;
            }
        );

        $attachment->method('getSize')->willReturnCallback(
            static function () use ($state): ?int {
                $val = $state->values['size'] ?? null;

                return is_int($val) ? $val : null;
            }
        );

        $attachment->method('setRole')->willReturnCallback(
            static function (?string $role) use ($state, $attachment): Attachment {
                $state->values['role'] = $role;

                return $attachment;
            }
        );

        $attachment->method('getRole')->willReturnCallback(
            static function () use ($state): ?string {
                $val = $state->values['role'] ?? null;

                return is_string($val) ? $val : null;
            }
        );

        $attachment->method('setTargetField')->willReturnCallback(
            static function (?string $field) use ($state, $attachment): Attachment {
                $state->values['field'] = $field;

                return $attachment;
            }
        );

        $attachment->method('getTargetField')->willReturnCallback(
            static function () use ($state): ?string {
                $val = $state->values['field'] ?? null;

                return is_string($val) ? $val : null;
            }
        );

        $attachment->method('setContents')->willReturnCallback(
            static function (?string $contents) use ($state, $attachment): Attachment {
                $state->values[Attachment::FIELD_CONTENTS] = $contents;

                return $attachment;
            }
        );

        $attachment->method('getParentType')->willReturnCallback(
            static function () use ($state): ?string {
                $val = $state->values['parentType'] ?? null;

                return is_string($val) ? $val : null;
            }
        );

        $attachment->method('getRelatedType')->willReturnCallback(
            static function () use ($state): ?string {
                $val = $state->values['relatedType'] ?? null;

                return is_string($val) ? $val : null;
            }
        );

        $attachment->method('isBeingUploaded')->willReturnCallback(
            static fn (): bool => (bool) ($state->values['isBeingUploaded'] ?? false)
        );

        return $attachment;
    }

    /**
     * @param array<string, mixed> $extraMetadata
     * @return Metadata&MockObject
     */
    private function createImageMetadata(array $extraMetadata = []): Metadata
    {
        $extensionMap = [
            'png' => ['image/png'],
            'jpg' => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'gif' => ['image/gif'],
            'webp' => ['image/webp'],
            'svg' => ['image/svg+xml'],
            'html' => ['text/html'],
            'pdf' => ['application/pdf'],
        ];

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (mixed $key) use ($extensionMap, $extraMetadata): mixed {
                if ($key === 'app.image.allowedFileTypeList') {
                    return ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];
                }

                if ($key === ['app', 'file', 'extensionMimeTypeMap']) {
                    return $extensionMap;
                }

                if (
                    is_array($key) &&
                    count($key) === 4 &&
                    $key[0] === 'app' &&
                    $key[1] === 'file' &&
                    $key[2] === 'extensionMimeTypeMap' &&
                    is_string($key[3])
                ) {
                    return $extensionMap[$key[3]] ?? null;
                }

                $stringKey = is_array($key) ? implode('.', $key) : (string) $key;

                if (array_key_exists($stringKey, $extraMetadata)) {
                    return $extraMetadata[$stringKey];
                }

                return null;
            }
        );

        return $metadata;
    }

    /**
     * @return Acl&MockObject
     */
    private function createAllowingAcl(bool $allowCreate = true, bool $allowRead = true): Acl
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->with(Attachment::ENTITY_TYPE, Table::ACTION_CREATE)
            ->willReturn($allowCreate);
        $acl->method('checkEntityRead')->willReturn($allowRead);

        return $acl;
    }

    /**
     * @return ServiceContainer&MockObject
     */
    private function createRecordServiceContainer(?Attachment $attachment, string $id): ServiceContainer
    {
        $recordService = $this->createMock(RecordService::class);
        $recordService->method('getEntity')->with($id)->willReturn($attachment);

        $container = $this->createMock(ServiceContainer::class);
        $container->method('get')->with(Attachment::ENTITY_TYPE)->willReturn($recordService);

        return $container;
    }

    // -------------------------------------------------------------------------
    // 1. UpdateInputFilter (PUT /Attachment/{id} metadata tampering)
    // -------------------------------------------------------------------------

    public function testUpdateInputFilterClearsAllMutableSecurityMetadata(): void
    {
        $raw = (object) [
            'name' => 'evil.svg',
            'type' => 'image/svg+xml',
            'size' => 999999999,
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'field' => 'body',
            'parentId' => 'p-1',
            'parentType' => 'Email',
            'parentName' => 'Test',
            'relatedId' => 'r-1',
            'relatedType' => 'Settings',
            'relatedName' => 'Settings',
            'sourceId' => 'src-1',
            'sourceName' => 'src',
            'isBeingUploaded' => false,
            'storage' => 'EspoUploadDir',
            'storageFilePath' => '../../config.php',
            'global' => true,
            'contents' => '<script>alert(1)</script>',
            'file' => 'data:text/html;base64,PHNjcmlwdD4=',
        ];

        $data = new InputData($raw);

        (new UpdateInputFilter())->filter($data);

        $this->assertSame([], $data->getAttributeList());
    }

    public function testUpdateInputFilterPreservesUnknownCustomAttributeWhileStrippingCoreFields(): void
    {
        $raw = (object) [
            'role' => Attachment::ROLE_ATTACHMENT,
            'type' => 'text/html',
            'name' => 'spoofed.html',
            'field' => 'attachments',
            'size' => 1,
            'isBeingUploaded' => false,
            'cCustomNote' => 'safe-extension-value',
        ];

        $data = new InputData($raw);

        (new UpdateInputFilter())->filter($data);

        $this->assertSame(['cCustomNote'], $data->getAttributeList());
        $this->assertSame('safe-extension-value', $data->get('cCustomNote'));
    }

    // -------------------------------------------------------------------------
    // 2. Attachment\Service::copy() & getFileData()
    // -------------------------------------------------------------------------

    public function testCopyRejectsWhenAttachmentCreateScopeDenied(): void
    {
        $container = $this->createMock(ServiceContainer::class);
        $container->expects($this->never())->method('get');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRepositoryByClass');

        $service = new Service(
            $container,
            $entityManager,
            $this->createMock(AccessChecker::class),
            $this->createAllowingAcl(allowCreate: false),
            $this->createMock(DetailsObtainer::class),
            $this->createMock(Checker::class),
        );

        $this->expectException(Forbidden::class);

        $service->copy('att-1', new FieldData('attachments', 'Note', null));
    }

    public function testCopyRejectsWhenSourceEntityReadAclDenied(): void
    {
        $source = $this->createStatefulAttachment([
            'name' => 'secret.pdf',
            'type' => 'application/pdf',
            'size' => 100,
            'isBeingUploaded' => false,
        ]);

        $repository = $this->createMock(AttachmentRepository::class);
        $repository->expects($this->never())->method('getCopiedAttachment');
        $repository->expects($this->never())->method('save');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        $service = new Service(
            $this->createRecordServiceContainer($source, 'att-secret'),
            $entityManager,
            $this->createMock(AccessChecker::class),
            $this->createAllowingAcl(allowCreate: true, allowRead: false),
            $this->createMock(DetailsObtainer::class),
            $this->createMock(Checker::class),
        );

        $this->expectException(Forbidden::class);

        $service->copy('att-secret', new FieldData('attachments', 'Note', null));
    }

    public function testCopyRejectsSourceAttachmentBeingUploaded(): void
    {
        $source = $this->createStatefulAttachment([
            'name' => 'chunked.png',
            'type' => 'image/png',
            'size' => 100,
            'isBeingUploaded' => true,
        ]);

        $repository = $this->createMock(AttachmentRepository::class);
        $repository->expects($this->never())->method('getCopiedAttachment');
        $repository->expects($this->never())->method('save');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        $service = new Service(
            $this->createRecordServiceContainer($source, 'att-uploading'),
            $entityManager,
            $this->createMock(AccessChecker::class),
            $this->createAllowingAcl(),
            $this->createMock(DetailsObtainer::class),
            $this->createMock(Checker::class),
        );

        $this->expectException(Forbidden::class);

        $service->copy('att-uploading', new FieldData('attachments', 'Note', null));
    }

    public function testCopyRejectsOversizedAttachmentForTargetField(): void
    {
        $source = $this->createStatefulAttachment([
            'name' => 'big.pdf',
            'type' => 'application/pdf',
            'size' => 50, // Forged small metadata size while storage file is 200 bytes.
            'isBeingUploaded' => false,
        ]);

        $candidate = $this->createStatefulAttachment();

        $repository = $this->createMock(AttachmentRepository::class);
        $repository->method('getNew')->willReturn($candidate);
        $repository->method('getSize')->with($source)->willReturn(200);
        $repository->expects($this->never())->method('getCopiedAttachment');
        $repository->expects($this->never())->method('save');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->with($candidate)->willReturn(100);

        $service = new Service(
            $this->createRecordServiceContainer($source, 'att-big'),
            $entityManager,
            $this->createMock(AccessChecker::class),
            $this->createAllowingAcl(),
            $detailsObtainer,
            $this->createMock(Checker::class),
        );

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Max attachment size exceeded.');

        $service->copy('att-big', new FieldData('file', null, 'Document'));
    }

    public function testCopyRejectsDisallowedExtensionForTargetFieldAccept(): void
    {
        $source = $this->createStatefulAttachment([
            'name' => 'evil.html',
            'type' => 'text/html',
            'size' => 42,
            'isBeingUploaded' => false,
        ]);

        $candidate = $this->createStatefulAttachment();

        $repository = $this->createMock(AttachmentRepository::class);
        $repository->method('getNew')->willReturn($candidate);
        $repository->method('getSize')->with($source)->willReturn(42);
        $repository->expects($this->never())->method('getCopiedAttachment');
        $repository->expects($this->never())->method('save');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        $metadata = $this->createImageMetadata([
            'entityDefs.Document.fields.file.type' => FieldType::FILE,
            'entityDefs.Document.fields.file.accept' => ['.pdf', 'application/pdf'],
        ]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(10);

        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $checker = new Checker($metadata, new MimeType($metadata), $detailsObtainer);

        $service = new Service(
            $this->createRecordServiceContainer($source, 'att-html'),
            $entityManager,
            $this->createMock(AccessChecker::class),
            $this->createAllowingAcl(),
            $detailsObtainer,
            $checker,
        );

        $this->expectException(ForbiddenSilent::class);
        $this->expectExceptionMessage('Not allowed file type.');

        $service->copy('att-html', new FieldData('file', null, 'Document'));
    }

    public function testCopyRejectsHtmlDisguisedAsPngIntoImageFieldRealMagicBytes(): void
    {
        $tempFile = $this->writeTempFile('<html><body><script>alert(1)</script></body></html>');

        $source = $this->createStatefulAttachment([
            'name' => 'evil.png',
            'type' => 'image/png',
            'size' => filesize($tempFile),
            'isBeingUploaded' => false,
        ]);

        $candidate = $this->createStatefulAttachment();

        $repository = $this->createMock(AttachmentRepository::class);
        $repository->method('getNew')->willReturn($candidate);
        $repository->method('getSize')->with($source)->willReturn((int) filesize($tempFile));
        $repository->method('getFilePath')->with($source)->willReturn($tempFile);
        $repository->expects($this->never())->method('getCopiedAttachment');
        $repository->expects($this->never())->method('save');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        $metadata = $this->createImageMetadata([
            'entityDefs.Contact.fields.avatar.type' => FieldType::IMAGE,
        ]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(10);

        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $checker = new Checker($metadata, new MimeType($metadata), $detailsObtainer);

        $service = new Service(
            $this->createRecordServiceContainer($source, 'att-fake-png'),
            $entityManager,
            $this->createMock(AccessChecker::class),
            $this->createAllowingAcl(),
            $detailsObtainer,
            $checker,
        );

        $this->expectException(ForbiddenSilent::class);
        $this->expectExceptionMessage('Detected mime type does not correspond to extension.');

        $service->copy('att-fake-png', new FieldData('avatar', null, 'Contact'));
    }

    public function testCopyRejectsSvgDisguisedAsPngIntoImageFieldRealMagicBytes(): void
    {
        $tempFile = $this->writeTempFile('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        $source = $this->createStatefulAttachment([
            'name' => 'vector.png',
            'type' => 'image/png',
            'size' => filesize($tempFile),
            'isBeingUploaded' => false,
        ]);

        $candidate = $this->createStatefulAttachment();

        $repository = $this->createMock(AttachmentRepository::class);
        $repository->method('getNew')->willReturn($candidate);
        $repository->method('getSize')->with($source)->willReturn((int) filesize($tempFile));
        $repository->method('getFilePath')->with($source)->willReturn($tempFile);
        $repository->expects($this->never())->method('getCopiedAttachment');
        $repository->expects($this->never())->method('save');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        $metadata = $this->createImageMetadata([
            'entityDefs.Contact.fields.avatar.type' => FieldType::IMAGE,
        ]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(10);

        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $checker = new Checker($metadata, new MimeType($metadata), $detailsObtainer);

        $service = new Service(
            $this->createRecordServiceContainer($source, 'att-svg-as-png'),
            $entityManager,
            $this->createMock(AccessChecker::class),
            $this->createAllowingAcl(),
            $detailsObtainer,
            $checker,
        );

        $this->expectException(ForbiddenSilent::class);

        $service->copy('att-svg-as-png', new FieldData('avatar', null, 'Contact'));
    }

    public function testCopyAllowsValidPngIntoImageFieldAndNormalizesDualTypesPositiveControl(): void
    {
        $pngBytes = $this->getValidPngBytes();
        $tempFile = $this->writeTempFile($pngBytes);

        $source = $this->createStatefulAttachment([
            'name' => 'valid.png',
            'type' => 'image/png',
            'size' => strlen($pngBytes),
            'isBeingUploaded' => false,
        ]);

        $candidate = $this->createStatefulAttachment();
        $copied = $this->createStatefulAttachment([
            'name' => 'valid.png',
            'type' => 'image/png',
        ]);

        $repository = $this->createMock(AttachmentRepository::class);
        $repository->method('getNew')->willReturn($candidate);
        $repository->method('getSize')->with($source)->willReturn(strlen($pngBytes));
        $repository->method('getFilePath')->with($source)->willReturn($tempFile);
        $repository->expects($this->once())
            ->method('getCopiedAttachment')
            ->with($source, Attachment::ROLE_ATTACHMENT)
            ->willReturn($copied);
        $repository->expects($this->once())->method('save')->with($copied);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        $metadata = $this->createImageMetadata([
            'entityDefs.Contact.fields.avatar.type' => FieldType::IMAGE,
        ]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(10);

        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $checker = new Checker($metadata, new MimeType($metadata), $detailsObtainer);

        $service = new Service(
            $this->createRecordServiceContainer($source, 'att-valid-png'),
            $entityManager,
            $this->createMock(AccessChecker::class),
            $this->createAllowingAcl(),
            $detailsObtainer,
            $checker,
        );

        // Passing both parentType and relatedType must normalize relatedType to null.
        $result = $service->copy('att-valid-png', new FieldData('avatar', 'Contact', 'Settings'));

        $this->assertSame($copied, $result);
        $this->assertSame('Contact', $copied->getParentType());
        $this->assertNull($copied->getRelatedType());
        $this->assertSame('avatar', $copied->getTargetField());
        $this->assertSame(Attachment::ROLE_ATTACHMENT, $copied->getRole());
        $this->assertSame(strlen($pngBytes), $copied->getSize());
    }

    public function testCopyAllowsAttachmentWhenMaxFileSizeIsZeroPositiveControl(): void
    {
        $source = $this->createStatefulAttachment([
            'name' => 'report.pdf',
            'type' => 'application/pdf',
            'size' => 5000000,
            'isBeingUploaded' => false,
        ]);

        $candidate = $this->createStatefulAttachment();
        $copied = $this->createStatefulAttachment();

        $repository = $this->createMock(AttachmentRepository::class);
        $repository->method('getNew')->willReturn($candidate);
        $repository->method('getSize')->with($source)->willReturn(5000000);
        $repository->expects($this->once())
            ->method('getCopiedAttachment')
            ->with($source, Attachment::ROLE_ATTACHMENT)
            ->willReturn($copied);
        $repository->expects($this->once())->method('save')->with($copied);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        $metadata = $this->createImageMetadata([
            'entityDefs.Document.fields.file.type' => FieldType::FILE,
        ]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(0); // Unlimited max upload size.

        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $checker = new Checker($metadata, new MimeType($metadata), $detailsObtainer);

        $service = new Service(
            $this->createRecordServiceContainer($source, 'att-unlimited'),
            $entityManager,
            $this->createMock(AccessChecker::class),
            $this->createAllowingAcl(),
            $detailsObtainer,
            $checker,
        );

        $result = $service->copy('att-unlimited', new FieldData('file', null, 'Document'));

        $this->assertSame($copied, $result);
        $this->assertSame('Document', $copied->getRelatedType());
        $this->assertNull($copied->getParentType());
    }

    public function testGetFileDataRejectsAttachmentBeingUploaded(): void
    {
        $source = $this->createStatefulAttachment([
            'name' => 'partial.bin',
            'type' => 'application/octet-stream',
            'isBeingUploaded' => true,
        ]);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRepositoryByClass');

        $service = new Service(
            $this->createRecordServiceContainer($source, 'att-partial'),
            $entityManager,
            $this->createMock(AccessChecker::class),
            $this->createAllowingAcl(),
            $this->createMock(DetailsObtainer::class),
            $this->createMock(Checker::class),
        );

        $this->expectException(Forbidden::class);

        $service->getFileData('att-partial');
    }

    // -------------------------------------------------------------------------
    // 3. UploadUrlService::uploadImage()
    // -------------------------------------------------------------------------

    public function testUploadImageRejectsWhenAttachmentCreateScopeDenied(): void
    {
        $urlCheck = $this->createMock(UrlCheck::class);
        $urlCheck->expects($this->never())->method('isUrlAndNotInternal');

        $clientFactory = $this->createMock(ClientFactory::class);
        $clientFactory->expects($this->never())->method('create');

        $service = new UploadUrlService(
            $this->createMock(AccessChecker::class),
            $this->createImageMetadata(),
            $this->createMock(EntityManager::class),
            $this->createMock(MimeType::class),
            $this->createMock(DetailsObtainer::class),
            $urlCheck,
            $clientFactory,
            $this->createAllowingAcl(allowCreate: false),
            $this->createMock(Checker::class),
        );

        $this->expectException(Forbidden::class);

        $service->uploadImage('https://example.com/photo.png', new FieldData('attachments', 'Note', null));
    }

    public function testUploadImageRejectsNonHttpSchemesBeforeUrlCheckOrHttpClient(): void
    {
        $disallowedUrls = [
            'ftp://example.com/photo.png',
            'file:///etc/passwd',
            'gopher://example.com:6379/_INFO',
            'php://filter/convert.base64-encode/resource=config.php',
        ];

        foreach ($disallowedUrls as $url) {
            $urlCheck = $this->createMock(UrlCheck::class);
            $urlCheck->expects($this->never())->method('isUrlAndNotInternal');

            $clientFactory = $this->createMock(ClientFactory::class);
            $clientFactory->expects($this->never())->method('create');

            $service = new UploadUrlService(
                $this->createMock(AccessChecker::class),
                $this->createImageMetadata(),
                $this->createMock(EntityManager::class),
                $this->createMock(MimeType::class),
                $this->createMock(DetailsObtainer::class),
                $urlCheck,
                $clientFactory,
                $this->createAllowingAcl(),
                $this->createMock(Checker::class),
            );

            try {
                $service->uploadImage($url, new FieldData('attachments', 'Note', null));
                $this->fail("Expected ForbiddenSilent for URL: {$url}");
            } catch (ForbiddenSilent) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testUploadImageRejectsInternalSsrfHostBeforeHttpClient(): void
    {
        $internalUrls = [
            'http://127.0.0.1/internal.png',
            'http://169.254.169.254/latest/meta-data/',
            'http://[::1]/internal.png',
        ];

        $realUrlCheck = new UrlCheck(new HostCheck());

        foreach ($internalUrls as $url) {
            $clientFactory = $this->createMock(ClientFactory::class);
            $clientFactory->expects($this->never())->method('create');

            $service = new UploadUrlService(
                $this->createMock(AccessChecker::class),
                $this->createImageMetadata(),
                $this->createMock(EntityManager::class),
                $this->createMock(MimeType::class),
                $this->createMock(DetailsObtainer::class),
                $realUrlCheck,
                $clientFactory,
                $this->createAllowingAcl(),
                $this->createMock(Checker::class),
            );

            try {
                $service->uploadImage($url, new FieldData('attachments', 'Note', null));
                $this->fail("Expected ForbiddenSilent for internal URL: {$url}");
            } catch (ForbiddenSilent) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testUploadImageMapsNotAllowedInternalHostToForbiddenSilent(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('send')->willThrowException(new NotAllowedInternalHost('DNS rebinding blocked'));

        $clientFactory = $this->createMock(ClientFactory::class);
        $clientFactory->expects($this->once())
            ->method('create')
            ->with($this->callback(
                static fn (Options $options): bool =>
                    $options->redirect->allow === false &&
                    $options->internalHostRestriction->restrict === true &&
                    $options->stream === true
            ))
            ->willReturn($client);

        $attachment = $this->createStatefulAttachment();

        $repository = $this->createMock(AttachmentRepository::class);
        $repository->method('getNew')->willReturn($attachment);
        $repository->expects($this->never())->method('save');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        $urlCheck = $this->createMock(UrlCheck::class);
        $urlCheck->method('isUrlAndNotInternal')->willReturn(true);

        $metadata = $this->createImageMetadata();
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(10);
        $detailsObtainer = new DetailsObtainer($metadata, $config);

        $service = new UploadUrlService(
            $this->createMock(AccessChecker::class),
            $metadata,
            $entityManager,
            new MimeType($metadata),
            $detailsObtainer,
            $urlCheck,
            $clientFactory,
            $this->createAllowingAcl(),
            new Checker($metadata, new MimeType($metadata), $detailsObtainer),
        );

        $this->expectException(ForbiddenSilent::class);

        $service->uploadImage('https://rebind.example.com/pic.png', new FieldData('attachments', 'Note', null));
    }

    public function testUploadImageAppliesFieldMaxSizeAndRejectsOversizedContentLengthBeforeReadingBody(): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->expects($this->never())->method('read');
        $stream->expects($this->once())->method('close');

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getHeader')->willReturnMap([
            ['Content-Type', ['image/png']],
            ['Content-Length', [(string) (2 * 1024 * 1024)]], // 2 MB > field maxFileSize (1 MB)
        ]);
        $response->method('getBody')->willReturn($stream);

        $client = $this->createMock(Client::class);
        $client->method('send')->willReturn($response);

        $clientFactory = $this->createMock(ClientFactory::class);
        $clientFactory->method('create')->willReturn($client);

        $attachment = $this->createStatefulAttachment();

        $repository = $this->createMock(AttachmentRepository::class);
        $repository->method('getNew')->willReturn($attachment);
        $repository->expects($this->never())->method('save');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        $urlCheck = $this->createMock(UrlCheck::class);
        $urlCheck->method('isUrlAndNotInternal')->willReturn(true);

        // Global upload max is 50 MB, but target field maxFileSize is 1 MB.
        // parentType must be set before DetailsObtainer::getUploadMaxSize() so 1 MB is enforced!
        $metadata = $this->createImageMetadata([
            'entityDefs.Note.fields.attachments.maxFileSize' => 1,
        ]);
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(50);

        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $mimeType = new MimeType($metadata);

        $service = new UploadUrlService(
            $this->createMock(AccessChecker::class),
            $metadata,
            $entityManager,
            $mimeType,
            $detailsObtainer,
            $urlCheck,
            $clientFactory,
            $this->createAllowingAcl(),
            new Checker($metadata, $mimeType, $detailsObtainer),
        );

        $this->expectException(Error::class);

        $service->uploadImage('https://example.com/huge.png', new FieldData('attachments', 'Note', null));
    }

    public function testUploadImageAbortsStreamingWhenBodyExceedsMaxSize(): void
    {
        $response = new Response(
            200,
            ['Content-Type' => 'image/png'],
            Utils::streamFor(str_repeat('A', 200)),
        );

        $client = $this->createMock(Client::class);
        $client->method('send')->willReturn($response);

        $clientFactory = $this->createMock(ClientFactory::class);
        $clientFactory->method('create')->willReturn($client);

        $attachment = $this->createStatefulAttachment();

        $repository = $this->createMock(AttachmentRepository::class);
        $repository->method('getNew')->willReturn($attachment);
        $repository->expects($this->never())->method('save');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        $urlCheck = $this->createMock(UrlCheck::class);
        $urlCheck->method('isUrlAndNotInternal')->willReturn(true);

        $metadata = $this->createImageMetadata();
        $mimeType = new MimeType($metadata);

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->willReturn(100);

        $service = new UploadUrlService(
            $this->createMock(AccessChecker::class),
            $metadata,
            $entityManager,
            $mimeType,
            $detailsObtainer,
            $urlCheck,
            $clientFactory,
            $this->createAllowingAcl(),
            new Checker($metadata, $mimeType, $detailsObtainer),
        );

        $this->expectException(Error::class);

        $service->uploadImage('https://example.com/stream.png', new FieldData('attachments', 'Note', null));
    }

    public function testUploadImageRejectsNon2xxResponseWithoutReadingBodyOrSaving(): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->expects($this->never())->method('read');
        $stream->expects($this->once())->method('close');

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(302);
        $response->method('getHeader')->willReturnMap([
            ['Content-Type', ['image/png']],
        ]);
        $response->method('getBody')->willReturn($stream);

        $client = $this->createMock(Client::class);
        $client->method('send')->willReturn($response);

        $clientFactory = $this->createMock(ClientFactory::class);
        $clientFactory->method('create')->willReturn($client);

        $attachment = $this->createStatefulAttachment();

        $repository = $this->createMock(AttachmentRepository::class);
        $repository->method('getNew')->willReturn($attachment);
        $repository->expects($this->never())->method('save');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        $urlCheck = $this->createMock(UrlCheck::class);
        $urlCheck->method('isUrlAndNotInternal')->willReturn(true);

        $metadata = $this->createImageMetadata();
        $mimeType = new MimeType($metadata);
        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->willReturn(1024 * 1024);

        $service = new UploadUrlService(
            $this->createMock(AccessChecker::class),
            $metadata,
            $entityManager,
            $mimeType,
            $detailsObtainer,
            $urlCheck,
            $clientFactory,
            $this->createAllowingAcl(),
            new Checker($metadata, $mimeType, $detailsObtainer),
        );

        $this->expectException(ErrorSilent::class);

        $service->uploadImage('https://example.com/redirect.png', new FieldData('attachments', 'Note', null));
    }

    public function testUploadImageRejectsHtmlDisguisedAsPngRealMagicBytesAndClearsContents(): void
    {
        $response = new Response(
            200,
            ['Content-Type' => 'image/png'],
            Utils::streamFor('<html><body><script>alert(1)</script></body></html>'),
        );

        $client = $this->createMock(Client::class);
        $client->method('send')->willReturn($response);

        $clientFactory = $this->createMock(ClientFactory::class);
        $clientFactory->method('create')->willReturn($client);

        $attachment = $this->createStatefulAttachment();

        $repository = $this->createMock(AttachmentRepository::class);
        $repository->method('getNew')->willReturn($attachment);
        $repository->expects($this->never())->method('save');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        $urlCheck = $this->createMock(UrlCheck::class);
        $urlCheck->method('isUrlAndNotInternal')->willReturn(true);

        $metadata = $this->createImageMetadata([
            'entityDefs.Note.fields.attachments.type' => FieldType::ATTACHMENT_MULTIPLE,
        ]);
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(10);

        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $mimeType = new MimeType($metadata);

        $service = new UploadUrlService(
            $this->createMock(AccessChecker::class),
            $metadata,
            $entityManager,
            $mimeType,
            $detailsObtainer,
            $urlCheck,
            $clientFactory,
            $this->createAllowingAcl(),
            new Checker($metadata, $mimeType, $detailsObtainer),
        );

        try {
            $service->uploadImage('https://example.com/evil.png', new FieldData('attachments', 'Note', null));
            $this->fail('Expected ForbiddenSilent for HTML disguised as PNG.');
        } catch (ForbiddenSilent) {
            $this->assertNull($attachment->get(Attachment::FIELD_CONTENTS));
        }
    }

    public function testUploadImageRejectsSvgDisguisedAsPngRealMagicBytesWithoutSaving(): void
    {
        $response = new Response(
            200,
            ['Content-Type' => 'image/png'],
            Utils::streamFor('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
        );

        $client = $this->createMock(Client::class);
        $client->method('send')->willReturn($response);

        $clientFactory = $this->createMock(ClientFactory::class);
        $clientFactory->method('create')->willReturn($client);

        $attachment = $this->createStatefulAttachment();

        $repository = $this->createMock(AttachmentRepository::class);
        $repository->method('getNew')->willReturn($attachment);
        $repository->expects($this->never())->method('save');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        $urlCheck = $this->createMock(UrlCheck::class);
        $urlCheck->method('isUrlAndNotInternal')->willReturn(true);

        $metadata = $this->createImageMetadata([
            'entityDefs.Note.fields.attachments.type' => FieldType::ATTACHMENT_MULTIPLE,
        ]);
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(10);

        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $mimeType = new MimeType($metadata);

        $service = new UploadUrlService(
            $this->createMock(AccessChecker::class),
            $metadata,
            $entityManager,
            $mimeType,
            $detailsObtainer,
            $urlCheck,
            $clientFactory,
            $this->createAllowingAcl(),
            new Checker($metadata, $mimeType, $detailsObtainer),
        );

        $this->expectException(ForbiddenSilent::class);

        $service->uploadImage('https://example.com/vector.png', new FieldData('attachments', 'Note', null));
    }

    public function testUploadImageRejectsHtmlUrlExtensionEvenWithPngBody(): void
    {
        $response = new Response(
            200,
            ['Content-Type' => 'image/png'],
            Utils::streamFor($this->getValidPngBytes()),
        );

        $client = $this->createMock(Client::class);
        $client->method('send')->willReturn($response);

        $clientFactory = $this->createMock(ClientFactory::class);
        $clientFactory->method('create')->willReturn($client);

        $attachment = $this->createStatefulAttachment();

        $repository = $this->createMock(AttachmentRepository::class);
        $repository->method('getNew')->willReturn($attachment);
        $repository->expects($this->never())->method('save');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        $urlCheck = $this->createMock(UrlCheck::class);
        $urlCheck->method('isUrlAndNotInternal')->willReturn(true);

        $metadata = $this->createImageMetadata([
            'entityDefs.Note.fields.attachments.type' => FieldType::ATTACHMENT_MULTIPLE,
        ]);
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(10);

        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $mimeType = new MimeType($metadata);

        $service = new UploadUrlService(
            $this->createMock(AccessChecker::class),
            $metadata,
            $entityManager,
            $mimeType,
            $detailsObtainer,
            $urlCheck,
            $clientFactory,
            $this->createAllowingAcl(),
            new Checker($metadata, $mimeType, $detailsObtainer),
        );

        $this->expectException(ForbiddenSilent::class);

        $service->uploadImage('https://example.com/evil.html', new FieldData('attachments', 'Note', null));
    }

    public function testUploadImageAllowsValidPngWithQueryStringAndMaxSizeZeroPositiveControl(): void
    {
        $pngBytes = $this->getValidPngBytes();

        $response = new Response(
            200,
            ['Content-Type' => 'image/png'],
            Utils::streamFor($pngBytes),
        );

        $client = $this->createMock(Client::class);
        $client->method('send')->willReturn($response);

        $clientFactory = $this->createMock(ClientFactory::class);
        $clientFactory->method('create')->willReturn($client);

        $attachment = $this->createStatefulAttachment();

        $repository = $this->createMock(AttachmentRepository::class);
        $repository->method('getNew')->willReturn($attachment);
        $repository->expects($this->once())->method('save')->with($attachment);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        $urlCheck = $this->createMock(UrlCheck::class);
        $urlCheck->method('isUrlAndNotInternal')->willReturn(true);

        $metadata = $this->createImageMetadata([
            'entityDefs.Note.fields.attachments.type' => FieldType::ATTACHMENT_MULTIPLE,
        ]);
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(0); // maxSize === 0 (unlimited).

        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $mimeType = new MimeType($metadata);

        $service = new UploadUrlService(
            $this->createMock(AccessChecker::class),
            $metadata,
            $entityManager,
            $mimeType,
            $detailsObtainer,
            $urlCheck,
            $clientFactory,
            $this->createAllowingAcl(),
            new Checker($metadata, $mimeType, $detailsObtainer),
        );

        $result = $service->uploadImage(
            'https://example.com/images/photo.png?size=large&v=2.0',
            new FieldData('attachments', 'Note', 'Settings'),
        );

        $this->assertSame($attachment, $result);
        $this->assertSame('photo.png', $attachment->getName());
        $this->assertSame('image/png', $attachment->getType());
        $this->assertSame(strlen($pngBytes), $attachment->getSize());
        $this->assertSame('Note', $attachment->getParentType());
        $this->assertNull($attachment->getRelatedType());
        $this->assertSame(Attachment::ROLE_ATTACHMENT, $attachment->getRole());
        $this->assertNull($attachment->get(Attachment::FIELD_CONTENTS));
    }

    public function testUploadImageAllowsValidExtensionlessPngUrlPositiveControl(): void
    {
        $pngBytes = $this->getValidPngBytes();

        $response = new Response(
            200,
            ['Content-Type' => 'IMAGE/PNG; charset=binary'],
            Utils::streamFor($pngBytes),
        );

        $client = $this->createMock(Client::class);
        $client->method('send')->willReturn($response);

        $clientFactory = $this->createMock(ClientFactory::class);
        $clientFactory->method('create')->willReturn($client);

        $attachment = $this->createStatefulAttachment();

        $repository = $this->createMock(AttachmentRepository::class);
        $repository->method('getNew')->willReturn($attachment);
        $repository->expects($this->once())->method('save')->with($attachment);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        $urlCheck = $this->createMock(UrlCheck::class);
        $urlCheck->method('isUrlAndNotInternal')->willReturn(true);

        $metadata = $this->createImageMetadata([
            'entityDefs.Note.fields.attachments.type' => FieldType::ATTACHMENT_MULTIPLE,
        ]);
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(10);

        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $mimeType = new MimeType($metadata);

        $service = new UploadUrlService(
            $this->createMock(AccessChecker::class),
            $metadata,
            $entityManager,
            $mimeType,
            $detailsObtainer,
            $urlCheck,
            $clientFactory,
            $this->createAllowingAcl(),
            new Checker($metadata, $mimeType, $detailsObtainer),
        );

        $result = $service->uploadImage(
            'https://example.com/avatar?id=42',
            new FieldData('attachments', 'Note', null),
        );

        $this->assertSame($attachment, $result);
        $this->assertSame('avatar.png', $attachment->getName());
        $this->assertSame('image/png', $attachment->getType());
        $this->assertNull($attachment->get(Attachment::FIELD_CONTENTS));
    }

    public function testUploadImageAllowsCdnNegotiatedImageMimeForDifferentImageExtension(): void
    {
        $pngBytes = $this->getValidPngBytes();

        $response = new Response(
            200,
            ['Content-Type' => 'image/png'],
            Utils::streamFor($pngBytes),
        );

        $client = $this->createMock(Client::class);
        $client->method('send')->willReturn($response);

        $clientFactory = $this->createMock(ClientFactory::class);
        $clientFactory->method('create')->willReturn($client);

        $attachment = $this->createStatefulAttachment();

        $repository = $this->createMock(AttachmentRepository::class);
        $repository->method('getNew')->willReturn($attachment);
        $repository->expects($this->once())->method('save')->with($attachment);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        $urlCheck = $this->createMock(UrlCheck::class);
        $urlCheck->method('isUrlAndNotInternal')->willReturn(true);

        $metadata = $this->createImageMetadata([
            'entityDefs.Note.fields.attachments.type' => FieldType::ATTACHMENT_MULTIPLE,
        ]);
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(10);

        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $mimeType = new MimeType($metadata);

        $service = new UploadUrlService(
            $this->createMock(AccessChecker::class),
            $metadata,
            $entityManager,
            $mimeType,
            $detailsObtainer,
            $urlCheck,
            $clientFactory,
            $this->createAllowingAcl(),
            new Checker($metadata, $mimeType, $detailsObtainer),
        );

        $result = $service->uploadImage(
            'https://cdn.example.com/photo.jpg',
            new FieldData('attachments', 'Note', null),
        );

        $this->assertSame($attachment, $result);
        $this->assertSame('photo.png', $attachment->getName());
        $this->assertSame('image/png', $attachment->getType());
    }

    public function testUploadImageAllowsDottedNonExtensionSegmentAndMultibyteUtf8Truncation(): void
    {
        $pngBytes = $this->getValidPngBytes();

        $makeService = function (Attachment $attachment) use ($pngBytes): UploadUrlService {
            $response = new Response(
                200,
                ['Content-Type' => 'image/png'],
                Utils::streamFor($pngBytes),
            );

            $client = $this->createMock(Client::class);
            $client->method('send')->willReturn($response);

            $clientFactory = $this->createMock(ClientFactory::class);
            $clientFactory->method('create')->willReturn($client);

            $repository = $this->createMock(AttachmentRepository::class);
            $repository->method('getNew')->willReturn($attachment);
            $repository->expects($this->once())->method('save')->with($attachment);

            $entityManager = $this->createMock(EntityManager::class);
            $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

            $urlCheck = $this->createMock(UrlCheck::class);
            $urlCheck->method('isUrlAndNotInternal')->willReturn(true);

            $metadata = $this->createImageMetadata([
                'entityDefs.Note.fields.attachments.type' => FieldType::ATTACHMENT_MULTIPLE,
            ]);
            $config = $this->createMock(Config::class);
            $config->method('get')->willReturn(10);

            $detailsObtainer = new DetailsObtainer($metadata, $config);
            $mimeType = new MimeType($metadata);

            return new UploadUrlService(
                $this->createMock(AccessChecker::class),
                $metadata,
                $entityManager,
                $mimeType,
                $detailsObtainer,
                $urlCheck,
                $clientFactory,
                $this->createAllowingAcl(),
                new Checker($metadata, $mimeType, $detailsObtainer),
            );
        };

        // 1. Dotted non-extension path segment (e.g. /avatars/john.doe or /img.png/v1.0).
        $attDotted = $this->createStatefulAttachment();
        $makeService($attDotted)->uploadImage(
            'https://example.com/avatars/john.doe',
            new FieldData('attachments', 'Note', null),
        );
        $this->assertSame('john.doe.png', $attDotted->getName());

        // 2. Long multi-byte UTF-8 filename must stay valid UTF-8 and <= 255 characters.
        $longUtf8Stem = str_repeat('图', 260);
        $attUtf8 = $this->createStatefulAttachment();
        $makeService($attUtf8)->uploadImage(
            'https://example.com/' . $longUtf8Stem . '.png',
            new FieldData('attachments', 'Note', null),
        );

        $savedName = (string) $attUtf8->getName();
        $this->assertTrue(mb_check_encoding($savedName, 'UTF-8'));
        $this->assertLessThanOrEqual(255, mb_strlen($savedName, 'UTF-8'));
        $this->assertStringEndsWith('.png', $savedName);
    }
}
