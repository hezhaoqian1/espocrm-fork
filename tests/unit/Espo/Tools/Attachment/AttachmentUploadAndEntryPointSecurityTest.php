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

use Espo\Classes\Acl\Attachment\AccessChecker as AttachmentAclAccessChecker;
use Espo\Classes\RecordHooks\Attachment\BeforeCreate;
use Espo\Core\Acl;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Api\ResponseWrapper;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\ErrorSilent;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Exceptions\NotFoundSilent;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\FileStorage\Storages\EspoUploadDir;
use Espo\Core\HttpClient\Client as HttpClient;
use Espo\Core\HttpClient\ClientFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobScheduler;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\File\Exceptions\FileError;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\File\MimeType;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\Security\UrlCheck;
use Espo\Entities\Attachment;
use Espo\Entities\User;
use Espo\EntryPoints\Attachment as AttachmentEntryPoint;
use Espo\EntryPoints\Download as DownloadEntryPoint;
use Espo\EntryPoints\Image as ImageEntryPoint;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Value\ValueAccessor;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Tools\Attachment\AccessChecker;
use Espo\Tools\Attachment\Api\GetFile;
use Espo\Tools\Attachment\Api\PostCopy;
use Espo\Tools\Attachment\Api\PostFromImageUrl;
use Espo\Tools\Attachment\Checker;
use Espo\Tools\Attachment\DetailsObtainer;
use Espo\Tools\Attachment\FieldData;
use Espo\Tools\Attachment\FileData;
use Espo\Tools\Attachment\Service as AttachmentService;
use Espo\Tools\Attachment\UploadService;
use Espo\Tools\Attachment\UploadUrlService;
use Espo\Tools\Email\Api\PostAttachmentsCopy;
use Espo\Tools\Email\Service as EmailService;
use Espo\Tools\Stream\Service as StreamService;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\Utils as Psr7Utils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use stdClass;

class AttachmentUploadAndEntryPointSecurityTest extends TestCase
{
    /** @var string[] */
    private array $tempPaths = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->tempPaths) as $path) {
            if (is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                @rmdir($path);
            }
        }

        $this->tempPaths = [];
    }

    // -------------------------------------------------------------------------
    // 1. BeforeCreate & UploadService
    // -------------------------------------------------------------------------

    public function testBeforeCreateAllowsUploadWhenMaxSizeIsZero(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnMap([
            ['attachmentAvailableStorageList', null, []],
            ['attachmentUploadMaxSize', 0, 0],
        ]);

        $metadata = $this->createMetadataMock([]);
        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $checker = new Checker($metadata, new MimeType($metadata), $detailsObtainer);

        $hook = new BeforeCreate($config, $metadata, $detailsObtainer, $checker);

        $attachment = $this->createAttachment([
            'id' => 'att-unlimited',
            'name' => 'large.bin',
            'type' => 'application/octet-stream',
            'size' => 50 * 1024 * 1024,
        ]);

        $hook->process($attachment);

        $this->assertSame(Attachment::ROLE_ATTACHMENT, $attachment->getRole());
    }

    public function testBeforeCreateRejectsUploadExceedingPositiveMaxSize(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnMap([
            ['attachmentAvailableStorageList', null, []],
            ['attachmentUploadMaxSize', 0, 1],
        ]);

        $metadata = $this->createMetadataMock([]);
        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $checker = new Checker($metadata, new MimeType($metadata), $detailsObtainer);

        $hook = new BeforeCreate($config, $metadata, $detailsObtainer, $checker);

        $attachment = $this->createAttachment([
            'id' => 'att-too-big',
            'name' => 'large.bin',
            'type' => 'application/octet-stream',
            'size' => 2 * 1024 * 1024,
        ]);

        $this->expectException(Forbidden::class);

        $hook->process($attachment);
    }

    public function testUploadChunkRequiresEditAccess(): void
    {
        $filePath = $this->createTempFilePath('chunk-acl');
        $attachment = $this->createAttachment([
            'id' => 'att-1',
            'name' => 'doc.txt',
            'type' => 'text/plain',
            'size' => 5,
            'storage' => EspoUploadDir::NAME,
            'isBeingUploaded' => true,
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(Attachment::ENTITY_TYPE, Table::ACTION_CREATE)->willReturn(true);
        $acl->method('checkEntityRead')->with($attachment)->willReturn(true);
        $acl->expects($this->once())
            ->method('checkEntityEdit')
            ->with($attachment)
            ->willReturn(false);

        [$entityManager, $txState, $queryState] = $this->createUploadEntityManager($attachment, $filePath);

        $service = $this->buildUploadService(
            attachment: $attachment,
            filePath: $filePath,
            acl: $acl,
            fileManager: new FileManager(),
            entityManager: $entityManager,
        );

        $thrown = false;

        try {
            $service->uploadChunk('att-1', 'data:text/plain;base64,' . base64_encode('hello'));
        } catch (Forbidden) {
            $thrown = true;
        }

        $this->assertTrue($thrown, 'Expected Forbidden without edit access.');
        $this->assertTrue($queryState->forUpdateCalled);
        $this->assertSame(1, $txState->rolledBack);
        $this->assertSame(0, $txState->committed);
        $this->assertFileDoesNotExist($filePath);
    }

    public function testUploadChunkRejectsInvalidBase64(): void
    {
        $filePath = $this->createTempFilePath('chunk-b64');
        $attachment = $this->createAttachment([
            'id' => 'att-b64',
            'name' => 'doc.txt',
            'type' => 'text/plain',
            'size' => 5,
            'storage' => EspoUploadDir::NAME,
            'isBeingUploaded' => true,
        ]);

        $service = $this->buildUploadService(
            attachment: $attachment,
            filePath: $filePath,
            fileManager: new FileManager(),
        );

        $thrown = false;

        try {
            $service->uploadChunk('att-b64', 'data:text/plain;base64,!!!not-valid-base64!!!');
        } catch (BadRequest) {
            $thrown = true;
        }

        $this->assertTrue($thrown, 'Expected BadRequest on invalid base64.');
        $this->assertFileDoesNotExist($filePath);
    }

    #[DataProvider('invalidExpectedSizeProvider')]
    public function testUploadChunkRejectsMissingOrNonPositiveExpectedSize(?int $size): void
    {
        $filePath = $this->createTempFilePath('chunk-size');
        $attachment = $this->createAttachment([
            'id' => 'att-size',
            'name' => 'doc.txt',
            'type' => 'text/plain',
            'size' => $size,
            'storage' => EspoUploadDir::NAME,
            'isBeingUploaded' => true,
        ]);

        $service = $this->buildUploadService(
            attachment: $attachment,
            filePath: $filePath,
            fileManager: new FileManager(),
        );

        $thrown = false;

        try {
            $service->uploadChunk('att-size', 'data:text/plain;base64,' . base64_encode('hello'));
        } catch (BadRequest) {
            $thrown = true;
        }

        $this->assertTrue($thrown, 'Expected BadRequest on missing/non-positive expected size.');
        $this->assertFileDoesNotExist($filePath);
    }

    /**
     * @return array<string, array{?int}>
     */
    public static function invalidExpectedSizeProvider(): array
    {
        return [
            'null' => [null],
            'zero' => [0],
            'negative' => [-10],
        ];
    }

    public function testUploadChunkAllowsUploadWhenMaxFileSizeIsZero(): void
    {
        $filePath = $this->createTempFilePath('chunk-unlimited');
        $payload = 'hello world';

        $attachment = $this->createAttachment([
            'id' => 'att-unlimited',
            'name' => 'doc.txt',
            'type' => 'text/plain',
            'size' => strlen($payload),
            'storage' => EspoUploadDir::NAME,
            'isBeingUploaded' => true,
        ]);

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->willReturn(0);
        $detailsObtainer->method('getFieldType')->willReturn(FieldType::FILE);

        [$entityManager, $txState] = $this->createUploadEntityManager($attachment, $filePath);

        $service = $this->buildUploadService(
            attachment: $attachment,
            filePath: $filePath,
            fileManager: new FileManager(),
            detailsObtainer: $detailsObtainer,
            entityManager: $entityManager,
        );

        $service->uploadChunk('att-unlimited', 'data:text/plain;base64,' . base64_encode($payload));

        $this->assertFalse($attachment->isBeingUploaded());
        $this->assertSame($payload, file_get_contents($filePath));
        $this->assertSame(1, $txState->committed);
        $this->assertSame(0, $txState->rolledBack);
    }

    public function testUploadChunkChecksExpectedSizeBeforeAppending(): void
    {
        $filePath = $this->createTempFilePath('chunk-overflow');
        file_put_contents($filePath, '1234');

        $attachment = $this->createAttachment([
            'id' => 'att-overflow',
            'name' => 'doc.txt',
            'type' => 'text/plain',
            'size' => 5,
            'storage' => EspoUploadDir::NAME,
            'isBeingUploaded' => true,
        ]);

        [$entityManager, $txState] = $this->createUploadEntityManager($attachment, $filePath);

        $service = $this->buildUploadService(
            attachment: $attachment,
            filePath: $filePath,
            fileManager: new FileManager(),
            entityManager: $entityManager,
        );

        try {
            $service->uploadChunk('att-overflow', 'data:text/plain;base64,' . base64_encode('56789'));
            $this->fail('Expected Error on file size mismatch.');
        } catch (Error $e) {
            $this->assertStringContainsString('File size mismatch', $e->getMessage());
        }

        // Must NOT have bloated the file before throwing, and must roll back the transaction cleanly.
        $this->assertSame('1234', file_get_contents($filePath));
        $this->assertSame(1, $txState->rolledBack);
        $this->assertSame(0, $txState->committed);
    }

    public function testUploadChunkChecksImageMagicBytesForInlineAttachment(): void
    {
        $filePath = $this->createTempFilePath('chunk-inline');
        $fakePngPayload = '<html><script>alert(1)</script></html>';

        $attachment = $this->createAttachment([
            'id' => 'att-inline',
            'name' => 'evil.png',
            'type' => 'image/png',
            'size' => strlen($fakePngPayload),
            'storage' => EspoUploadDir::NAME,
            'isBeingUploaded' => true,
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'parentType' => 'Email',
            'field' => 'body',
        ]);

        $metadata = $this->createMetadataMock([
            'app.file.extensionMimeTypeMap.png' => ['image/png'],
            'app.image.allowedFileTypeList' => ['image/png', 'image/jpeg'],
            'entityDefs.Email.fields.body.type' => FieldType::WYSIWYG,
        ]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnMap([
            ['inlineAttachmentUploadMaxSize', null, 10],
            ['attachmentUploadMaxSize', 0, 10],
        ]);

        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $checker = new Checker($metadata, new MimeType($metadata), $detailsObtainer);

        [$entityManager, $txState] = $this->createUploadEntityManager($attachment, $filePath);
        $entityManager->expects($this->once())->method('removeEntity')->with($attachment);
        $entityManager->expects($this->never())->method('saveEntity');

        $service = $this->buildUploadService(
            attachment: $attachment,
            filePath: $filePath,
            fileManager: new FileManager(),
            detailsObtainer: $detailsObtainer,
            checker: $checker,
            entityManager: $entityManager,
        );

        try {
            $service->uploadChunk('att-inline', 'data:image/png;base64,' . base64_encode($fakePngPayload));
            $this->fail('Expected ForbiddenSilent for disguised inline attachment.');
        } catch (ForbiddenSilent $e) {
            $this->assertStringContainsString('Detected mime type', $e->getMessage());
        }

        $this->assertSame(1, $txState->committed, 'Entity removal for rejected inline attachment must be committed.');
        $this->assertSame(0, $txState->rolledBack);
    }

    public function testUploadChunkSerializesConcurrentWriteWithDbForUpdateTransaction(): void
    {
        $filePath = $this->createTempFilePath('chunk-for-update');

        $attachment = $this->createAttachment([
            'id' => 'att-race',
            'name' => 'race.txt',
            'type' => 'text/plain',
            'size' => 10,
            'storage' => EspoUploadDir::NAME,
            'isBeingUploaded' => true,
        ]);

        // 1. Simulate a concurrent uploader that writes and commits 6 bytes before our FOR UPDATE lock resolves.
        //    UploadService must acquire start() -> forUpdate() -> findOne() (never TransactionManager::run()),
        //    re-read actual file size (6) under the row lock, reject 6 + 6 = 12 > 10, roll back, and leave '123456' intact.
        [$entityManager, $txState, $queryState] = $this->createUploadEntityManager(
            lockedAttachment: static function () use ($attachment, $filePath): Attachment {
                file_put_contents($filePath, '123456');

                return $attachment;
            },
            filePath: $filePath,
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturnCallback(static function () use ($txState): bool {
            $txState->events[] = 'acl:read';

            return true;
        });
        $acl->method('checkEntityEdit')->willReturnCallback(static function () use ($txState): bool {
            $txState->events[] = 'acl:edit';

            return true;
        });

        $service = $this->buildUploadService(
            attachment: $attachment,
            filePath: $filePath,
            acl: $acl,
            fileManager: new FileManager(),
            entityManager: $entityManager,
        );

        try {
            $service->uploadChunk('att-race', 'data:text/plain;base64,' . base64_encode('abcdef'));
            $this->fail('Expected Error due to serialized size check inside FOR UPDATE transaction.');
        } catch (Error $e) {
            $this->assertStringContainsString('File size mismatch', $e->getMessage());
        }

        $this->assertTrue($queryState->forUpdateCalled, 'UploadService must lock Attachment row with FOR UPDATE.');
        $this->assertSame(
            [Attribute::ID => 'att-race', Attribute::DELETED => false],
            $queryState->lockWhere
        );
        $this->assertSame(
            ['tx:start', 'db:forUpdate', 'db:findOne', 'acl:read', 'acl:edit', 'tx:rollback'],
            $txState->events
        );
        $this->assertSame('123456', file_get_contents($filePath));

        // 2. Nested transaction rollback compensation: if an outer enclosing transaction rolls back AFTER
        //    an intermediate chunk releases its savepoint, addAfterRollbackCallback() must revert disk bytes.
        $nestedPath = $this->createTempFilePath('chunk-nested-rollback');
        file_put_contents($nestedPath, '1234');

        $nestedAttachment = $this->createAttachment([
            'id' => 'att-nested',
            'name' => 'nested.txt',
            'type' => 'text/plain',
            'size' => 10,
            'storage' => EspoUploadDir::NAME,
            'isBeingUploaded' => true,
        ]);

        [$outerTm, $outerTxState] = $this->createMockTransactionManager(initialLevel: 1);
        [$nestedEm] = $this->createUploadEntityManager(
            lockedAttachment: $nestedAttachment,
            filePath: $nestedPath,
            transactionManager: $outerTm,
            txState: $outerTxState,
        );

        $nestedService = $this->buildUploadService(
            attachment: $nestedAttachment,
            filePath: $nestedPath,
            fileManager: new FileManager(),
            entityManager: $nestedEm,
        );

        // Append intermediate chunk '56' (4 + 2 = 6 < 10) inside nested savepoint (level 1 -> 2 -> 1).
        $nestedService->uploadChunk('att-nested', 'data:text/plain;base64,' . base64_encode('56'));
        $this->assertSame('123456', file_get_contents($nestedPath));
        $this->assertSame(1, $outerTxState->level);

        // Now the enclosing outer transaction rolls back -> registered afterRollbackCallback must revert to '1234'.
        $outerTm->rollback();
        $this->assertSame('1234', file_get_contents($nestedPath), 'Outer transaction rollback must revert appended chunk bytes.');

        // 3. Hardening invariants under FOR UPDATE: reject already-linked, copied, and copy-referenced attachments.
        $linkedAtt = $this->createAttachment([
            'id' => 'att-linked',
            'name' => 'doc.txt',
            'type' => 'text/plain',
            'size' => 5,
            'storage' => EspoUploadDir::NAME,
            'isBeingUploaded' => true,
            'parentId' => 'acc-1',
        ]);
        $linkedPath = $this->createTempFilePath('chunk-linked');
        $linkedService = $this->buildUploadService($linkedAtt, $linkedPath, fileManager: new FileManager());
        $linkedBlocked = false;
        try {
            $linkedService->uploadChunk('att-linked', 'data:text/plain;base64,' . base64_encode('hello'));
        } catch (Forbidden) {
            $linkedBlocked = true;
        }
        $this->assertTrue($linkedBlocked, 'Already-linked attachment must be rejected.');
        $this->assertFileDoesNotExist($linkedPath);

        $copiedAtt = $this->createAttachment([
            'id' => 'att-copied',
            'name' => 'doc.txt',
            'type' => 'text/plain',
            'size' => 5,
            'storage' => EspoUploadDir::NAME,
            'isBeingUploaded' => true,
            'sourceId' => 'att-origin',
        ]);
        $copiedPath = $this->createTempFilePath('chunk-copied');
        $copiedService = $this->buildUploadService($copiedAtt, $copiedPath, fileManager: new FileManager());
        $copiedBlocked = false;
        try {
            $copiedService->uploadChunk('att-copied', 'data:text/plain;base64,' . base64_encode('hello'));
        } catch (Forbidden) {
            $copiedBlocked = true;
        }
        $this->assertTrue($copiedBlocked, 'Copied attachment with non-empty sourceId must be rejected.');
        $this->assertFileDoesNotExist($copiedPath);

        $referencedAtt = $this->createAttachment([
            'id' => 'att-referenced',
            'name' => 'doc.txt',
            'type' => 'text/plain',
            'size' => 5,
            'storage' => EspoUploadDir::NAME,
            'isBeingUploaded' => true,
        ]);
        $referencedPath = $this->createTempFilePath('chunk-referenced');
        [$referencedEm] = $this->createUploadEntityManager(
            lockedAttachment: $referencedAtt,
            filePath: $referencedPath,
            copiedRefAttachment: $this->createAttachment(['id' => 'att-copy-child']),
        );
        $referencedService = $this->buildUploadService(
            attachment: $referencedAtt,
            filePath: $referencedPath,
            fileManager: new FileManager(),
            entityManager: $referencedEm,
        );
        $referencedBlocked = false;
        try {
            $referencedService->uploadChunk('att-referenced', 'data:text/plain;base64,' . base64_encode('hello'));
        } catch (Forbidden) {
            $referencedBlocked = true;
        }
        $this->assertTrue($referencedBlocked, 'Attachment referenced by copies must be rejected.');
        $this->assertFileDoesNotExist($referencedPath);
    }

    public function testUploadChunkRejectsEmptyChunkAndStalePostLockAttachment(): void
    {
        $filePath = $this->createTempFilePath('chunk-empty-stale');
        $attachment = $this->createAttachment([
            'id' => 'att-empty',
            'name' => 'doc.txt',
            'type' => 'text/plain',
            'size' => 5,
            'storage' => EspoUploadDir::NAME,
            'isBeingUploaded' => true,
        ]);

        [$emptyEm, $emptyTxState] = $this->createUploadEntityManager($attachment, $filePath);

        $service = $this->buildUploadService(
            attachment: $attachment,
            filePath: $filePath,
            fileManager: new FileManager(),
            entityManager: $emptyEm,
        );

        // 1. Zero-byte chunk must be rejected BEFORE starting a transaction or opening a file
        $emptyThrown = false;

        try {
            $service->uploadChunk('att-empty', 'data:text/plain;base64,');
        } catch (BadRequest) {
            $emptyThrown = true;
        }

        $this->assertTrue($emptyThrown, 'Zero-byte chunk must throw BadRequest.');
        $this->assertSame(0, $emptyTxState->started, 'Zero-byte chunk must be rejected before starting a transaction.');
        $this->assertFileDoesNotExist($filePath);

        // 2. Attachment deleted concurrently before FOR UPDATE lock resolves must fail NotFound and not leave 0-byte orphan
        [$entityManager, $staleTxState] = $this->createUploadEntityManager(null, $filePath);
        $entityManager->expects($this->never())->method('saveEntity');

        $staleService = $this->buildUploadService(
            attachment: $attachment,
            filePath: $filePath,
            fileManager: new FileManager(),
            entityManager: $entityManager,
        );

        $staleThrown = false;

        try {
            $staleService->uploadChunk('att-empty', 'data:text/plain;base64,' . base64_encode('hello'));
        } catch (NotFound) {
            $staleThrown = true;
        }

        $this->assertTrue($staleThrown, 'Deleted attachment discovered under FOR UPDATE lock must throw NotFound.');
        $this->assertSame(1, $staleTxState->rolledBack);
        $this->assertFileDoesNotExist($filePath, 'Must not leave 0-byte orphan file after deleted attachment detected.');
    }

    // -------------------------------------------------------------------------
    // 2. Repositories\Attachment & Tools\Attachment\Service
    // -------------------------------------------------------------------------

    public function testRepositoryGetCopiedAttachmentPropagatesStorage(): void
    {
        $original = $this->createAttachment([
            'id' => 'att-s3',
            'sourceId' => 'src-s3',
            'storage' => 'AwsS3',
            'name' => 'report.pdf',
            'type' => 'application/pdf',
            'size' => 4096,
            'role' => Attachment::ROLE_ATTACHMENT,
        ]);

        $newEntity = $this->createAttachment([]);

        $repo = $this->getMockBuilder(AttachmentRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getNew', 'save'])
            ->getMock();

        $repo->method('getNew')->willReturn($newEntity);
        $repo->expects($this->once())->method('save')->with($newEntity);

        $copied = $repo->getCopiedAttachment($original);

        $this->assertSame('AwsS3', $copied->getStorage());
        $this->assertSame('src-s3', $copied->getSourceId());
        $this->assertSame('report.pdf', $copied->getName());
        $this->assertSame('application/pdf', $copied->getType());
        $this->assertSame(4096, $copied->getSize());
    }

    public function testServiceGetFileDataRejectsBeingUploaded(): void
    {
        $attachment = $this->createAttachment([
            'id' => 'att-uploading',
            'name' => 'part.bin',
            'type' => 'application/octet-stream',
            'isBeingUploaded' => true,
        ]);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->never())->method('exists');

        $service = $this->buildAttachmentService(
            attachment: $attachment,
            fileStorageManager: $fileStorageManager,
        );

        $this->expectException(Forbidden::class);

        $service->getFileData('att-uploading');
    }

    public function testServiceGetFileDataThrowsNotFoundWhenFileMissingInStorage(): void
    {
        $attachment = $this->createAttachment([
            'id' => 'att-missing-file',
            'name' => 'gone.txt',
            'type' => 'text/plain',
            'isBeingUploaded' => false,
        ]);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->once())
            ->method('exists')
            ->with($attachment)
            ->willReturn(false);

        $repo = $this->createMock(AttachmentRepository::class);
        $repo->expects($this->once())
            ->method('getStream')
            ->with($attachment)
            ->willThrowException(new FileError('File missing.'));

        $service = $this->buildAttachmentService(
            attachment: $attachment,
            repository: $repo,
            fileStorageManager: $fileStorageManager,
        );

        $this->expectException(NotFound::class);

        $service->getFileData('att-missing-file');
    }

    public function testServiceCopyRejectsBeingUploadedWithoutSaving(): void
    {
        $attachment = $this->createAttachment([
            'id' => 'att-copy-uploading',
            'name' => 'photo.png',
            'type' => 'image/png',
            'size' => 100,
            'isBeingUploaded' => true,
        ]);

        $repo = $this->createMock(AttachmentRepository::class);
        $repo->expects($this->never())->method('save');
        $repo->expects($this->never())->method('getCopiedAttachment');

        $service = $this->buildAttachmentService(
            attachment: $attachment,
            repository: $repo,
        );

        $this->expectException(Forbidden::class);

        $service->copy('att-copy-uploading', new FieldData('avatar', null, 'User'));
    }

    public function testServiceCopyRejectsOversizedAttachmentWithoutSaving(): void
    {
        $attachment = $this->createAttachment([
            'id' => 'att-copy-big',
            'sourceId' => 'src-big',
            'storage' => 'AwsS3',
            'name' => 'photo.png',
            'type' => 'image/png',
            'size' => 5 * 1024 * 1024,
            'isBeingUploaded' => false,
        ]);

        $metadata = $this->createMetadataMock([
            'entityDefs.User.fields.avatar.type' => FieldType::IMAGE,
            'entityDefs.User.fields.avatar.maxFileSize' => 1,
            'app.file.extensionMimeTypeMap.png' => ['image/png'],
            'app.image.allowedFileTypeList' => ['image/png'],
        ]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(10);

        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $checker = new Checker($metadata, new MimeType($metadata), $detailsObtainer);

        $repo = $this->createAttachmentRepositoryMock($this->createAttachment([]));
        $repo->expects($this->never())->method('save');
        $repo->expects($this->never())->method('getCopiedAttachment');

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->method('exists')->with($attachment)->willReturn(true);
        $fileStorageManager->method('getSize')->with($attachment)->willReturn(5 * 1024 * 1024);

        $service = $this->buildAttachmentService(
            attachment: $attachment,
            repository: $repo,
            checker: $checker,
            detailsObtainer: $detailsObtainer,
            fileStorageManager: $fileStorageManager,
        );

        $this->expectException(Forbidden::class);

        $service->copy('att-copy-big', new FieldData('avatar', null, 'User'));
    }

    public function testServiceCopyRejectsDisallowedTypeWithoutSaving(): void
    {
        $attachment = $this->createAttachment([
            'id' => 'att-copy-pdf',
            'sourceId' => 'src-pdf',
            'storage' => EspoUploadDir::NAME,
            'name' => 'malicious.html',
            'type' => 'text/html',
            'size' => 500,
            'isBeingUploaded' => false,
        ]);

        $metadata = $this->createMetadataMock([
            'entityDefs.User.fields.avatar.type' => FieldType::IMAGE,
            'app.file.extensionMimeTypeMap.html' => ['text/html'],
            'app.image.allowedFileTypeList' => ['image/png', 'image/jpeg'],
        ]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(10);

        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $checker = new Checker($metadata, new MimeType($metadata), $detailsObtainer);

        $repo = $this->createAttachmentRepositoryMock($this->createAttachment([]));
        $repo->expects($this->never())->method('save');
        $repo->expects($this->never())->method('getCopiedAttachment');

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->method('exists')->with($attachment)->willReturn(true);
        $fileStorageManager->method('getSize')->with($attachment)->willReturn(500);

        $service = $this->buildAttachmentService(
            attachment: $attachment,
            repository: $repo,
            checker: $checker,
            detailsObtainer: $detailsObtainer,
            fileStorageManager: $fileStorageManager,
        );

        $this->expectException(Forbidden::class);

        $service->copy('att-copy-pdf', new FieldData('avatar', null, 'User'));
    }

    public function testServiceCopyRejectsForgedPngMagicBytesOnImageFieldWithoutSaving(): void
    {
        $filePath = $this->createTempFilePath('forged-copy.png');
        file_put_contents($filePath, '<html><script>alert(1)</script></html>');

        $attachment = $this->createAttachment([
            'id' => 'att-copy-forged',
            'sourceId' => 'src-forged',
            'storage' => EspoUploadDir::NAME,
            'name' => 'fake.png',
            'type' => 'image/png',
            'size' => filesize($filePath),
            'isBeingUploaded' => false,
        ]);

        $metadata = $this->createMetadataMock([
            'entityDefs.User.fields.avatar.type' => FieldType::IMAGE,
            'entityDefs.User.fields.avatar.maxFileSize' => 2,
            'app.file.extensionMimeTypeMap.png' => ['image/png'],
            'app.image.allowedFileTypeList' => ['image/png'],
        ]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(10);

        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $checker = new Checker($metadata, new MimeType($metadata), $detailsObtainer);

        $newEntity = $this->createAttachment([]);

        $repo = $this->createAttachmentRepositoryMock($newEntity);
        $repo->expects($this->never())->method('save');

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->method('exists')->with($attachment)->willReturn(true);
        $fileStorageManager->method('getSize')->with($attachment)->willReturn((int) filesize($filePath));
        $fileStorageManager->method('isLocal')->with($attachment)->willReturn(true);
        $fileStorageManager->method('getLocalFilePath')->with($attachment)->willReturn($filePath);

        $service = $this->buildAttachmentService(
            attachment: $attachment,
            repository: $repo,
            checker: $checker,
            detailsObtainer: $detailsObtainer,
            fileStorageManager: $fileStorageManager,
        );

        $this->expectException(ForbiddenSilent::class);

        $service->copy('att-copy-forged', new FieldData('avatar', null, 'User'));
    }

    public function testServiceCopyValidatesAndPropagatesStorage(): void
    {
        $pngBytes = $this->createValidPngBytes();

        $attachment = $this->createAttachment([
            'id' => 'att-copy-ok',
            'sourceId' => 'src-ok',
            'storage' => 'CustomS3',
            'name' => 'avatar.png',
            'type' => 'image/png',
            'size' => strlen($pngBytes),
            'isBeingUploaded' => false,
        ]);

        $metadata = $this->createMetadataMock([
            'entityDefs.User.fields.avatar.type' => FieldType::IMAGE,
            'entityDefs.User.fields.avatar.maxFileSize' => 2,
            'app.file.extensionMimeTypeMap.png' => ['image/png'],
            'app.image.allowedFileTypeList' => ['image/png'],
        ]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(10);

        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $checker = new Checker($metadata, new MimeType($metadata), $detailsObtainer);

        $newEntity = $this->createAttachment([]);

        $repo = $this->createAttachmentRepositoryMock($newEntity);
        $repo->expects($this->once())->method('save')->with($newEntity);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->method('exists')->with($attachment)->willReturn(true);
        $fileStorageManager->method('getSize')->with($attachment)->willReturn(strlen($pngBytes));
        $fileStorageManager->method('isLocal')->with($attachment)->willReturn(false);
        $fileStorageManager->method('getStream')->with($attachment)->willReturn(Psr7Utils::streamFor($pngBytes));

        $service = $this->buildAttachmentService(
            attachment: $attachment,
            repository: $repo,
            checker: $checker,
            detailsObtainer: $detailsObtainer,
            fileStorageManager: $fileStorageManager,
        );

        $copied = $service->copy('att-copy-ok', new FieldData('avatar', null, 'User'));

        $this->assertSame('CustomS3', $copied->getStorage());
        $this->assertSame('src-ok', $copied->getSourceId());
        $this->assertSame('User', $copied->getRelatedType());
        $this->assertSame('avatar', $copied->getTargetField());
        $this->assertSame(Attachment::ROLE_ATTACHMENT, $copied->getRole());

        // Missing backing file in storage must throw NotFound without saving.
        $missingRepo = $this->createAttachmentRepositoryMock($this->createAttachment([]));
        $missingRepo->expects($this->never())->method('save');

        $missingStorage = $this->createMock(FileStorageManager::class);
        $missingStorage->method('exists')->with($attachment)->willReturn(false);

        $missingService = $this->buildAttachmentService(
            attachment: $attachment,
            repository: $missingRepo,
            checker: $checker,
            detailsObtainer: $detailsObtainer,
            fileStorageManager: $missingStorage,
        );

        $this->expectException(NotFound::class);

        $missingService->copy('att-copy-ok', new FieldData('avatar', null, 'User'));
    }

    public function testServiceCopyValidatesNonLocalS3StorageMagicBytesViaStream(): void
    {
        $metadata = $this->createMetadataMock([
            'entityDefs.User.fields.avatar.type' => FieldType::IMAGE,
            'entityDefs.User.fields.avatar.maxFileSize' => 2,
            'app.file.extensionMimeTypeMap.png' => ['image/png'],
            'app.image.allowedFileTypeList' => ['image/png'],
        ]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(10);

        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $checker = new Checker($metadata, new MimeType($metadata), $detailsObtainer);

        $pngBytes = $this->createValidPngBytes();

        // Case 1: Valid PNG in non-local S3 storage (isLocal=false, exists=true) -> must pass via chunked stream & keep contents unset on saved copy!
        $validS3 = $this->createAttachment([
            'id' => 'att-s3-valid',
            'sourceId' => 'src-s3-valid',
            'storage' => 'CustomS3',
            'name' => 'avatar.png',
            'type' => 'image/png',
            'size' => strlen($pngBytes),
            'isBeingUploaded' => false,
        ]);

        $savedCopy = $this->createAttachment([]);
        $repoValid = $this->createAttachmentRepositoryMock($savedCopy);
        $repoValid->expects($this->once())->method('save')->with($savedCopy);

        $s3ValidStorage = $this->createMock(FileStorageManager::class);
        $s3ValidStorage->method('exists')->with($validS3)->willReturn(true);
        $s3ValidStorage->method('getSize')->with($validS3)->willReturn(strlen($pngBytes));
        $s3ValidStorage->method('isLocal')->with($validS3)->willReturn(false);
        $s3ValidStorage->method('getStream')->with($validS3)->willReturn(Psr7Utils::streamFor($pngBytes));
        $s3ValidStorage->expects($this->never())->method('getLocalFilePath');
        $s3ValidStorage->expects($this->never())->method('getContents');

        $serviceValid = $this->buildAttachmentService(
            attachment: $validS3,
            repository: $repoValid,
            checker: $checker,
            detailsObtainer: $detailsObtainer,
            fileStorageManager: $s3ValidStorage,
        );

        $copied = $serviceValid->copy('att-s3-valid', new FieldData('avatar', null, 'User'));
        $this->assertSame('CustomS3', $copied->getStorage());
        $this->assertNull($copied->get(Attachment::FIELD_CONTENTS), 'Copied entity must not keep probe contents before save.');

        // Case 2: Disguised HTML in non-local S3 storage -> must fail magic-byte check without saving!
        $forgedHtml = '<html><script>alert(1)</script></html>';
        $forgedS3 = $this->createAttachment([
            'id' => 'att-s3-forged',
            'sourceId' => 'src-s3-forged',
            'storage' => 'CustomS3',
            'name' => 'forged.png',
            'type' => 'image/png',
            'size' => strlen($forgedHtml),
            'isBeingUploaded' => false,
        ]);

        $unsavedCopy = $this->createAttachment([]);
        $repoForged = $this->createAttachmentRepositoryMock($unsavedCopy);
        $repoForged->expects($this->never())->method('save');

        $s3ForgedStorage = $this->createMock(FileStorageManager::class);
        $s3ForgedStorage->method('exists')->with($forgedS3)->willReturn(true);
        $s3ForgedStorage->method('getSize')->with($forgedS3)->willReturn(strlen($forgedHtml));
        $s3ForgedStorage->method('isLocal')->with($forgedS3)->willReturn(false);
        $s3ForgedStorage->method('getStream')->with($forgedS3)->willReturn(Psr7Utils::streamFor($forgedHtml));

        $serviceForged = $this->buildAttachmentService(
            attachment: $forgedS3,
            repository: $repoForged,
            checker: $checker,
            detailsObtainer: $detailsObtainer,
            fileStorageManager: $s3ForgedStorage,
        );

        $this->expectException(ForbiddenSilent::class);
        $serviceForged->copy('att-s3-forged', new FieldData('avatar', null, 'User'));
    }

    // -------------------------------------------------------------------------
    // 3. UploadUrlService
    // -------------------------------------------------------------------------

    public function testUploadUrlSetsParentAndRelatedTypeBeforeGettingMaxSize(): void
    {
        $pngBytes = $this->createValidPngBytes();

        // Case 1: Dual parentType + relatedType enforces mutual exclusion (parentType wins, relatedType cleared) before getUploadMaxSize().
        $observedParentType = null;
        $observedRelatedType = 'sentinel';

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->expects($this->once())
            ->method('getUploadMaxSize')
            ->willReturnCallback(function (Attachment $a) use (&$observedParentType, &$observedRelatedType): int {
                $observedParentType = $a->getParentType();
                $observedRelatedType = $a->getRelatedType();

                return 5 * 1024 * 1024;
            });

        $service = $this->buildUploadUrlService(
            response: new Psr7Response(200, ['Content-Type' => 'image/png'], $pngBytes),
            detailsObtainer: $detailsObtainer,
        );

        $service->uploadImage('https://example.com/pic.png', new FieldData('avatar', 'Account', 'User'));

        $this->assertSame('Account', $observedParentType);
        $this->assertNull($observedRelatedType);

        // Case 2: relatedType-only FieldData sets relatedType and clears parentType before getUploadMaxSize().
        $observedParentType2 = 'sentinel';
        $observedRelatedType2 = null;

        $detailsObtainer2 = $this->createMock(DetailsObtainer::class);
        $detailsObtainer2->expects($this->once())
            ->method('getUploadMaxSize')
            ->willReturnCallback(function (Attachment $a) use (&$observedParentType2, &$observedRelatedType2): int {
                $observedParentType2 = $a->getParentType();
                $observedRelatedType2 = $a->getRelatedType();

                return 5 * 1024 * 1024;
            });

        $service2 = $this->buildUploadUrlService(
            response: new Psr7Response(200, ['Content-Type' => 'image/png'], $pngBytes),
            detailsObtainer: $detailsObtainer2,
        );

        $service2->uploadImage('https://example.com/pic.png', new FieldData('avatar', null, 'User'));

        $this->assertNull($observedParentType2);
        $this->assertSame('User', $observedRelatedType2);
    }

    #[DataProvider('non2xxStatusProvider')]
    public function testUploadUrlRejectsNon2xxStatusCode(int $statusCode): void
    {
        $pngBytes = $this->createValidPngBytes();

        $repo = $this->createMock(AttachmentRepository::class);
        $repo->method('getNew')->willReturn($this->createAttachment([]));
        $repo->expects($this->never())->method('save');

        $service = $this->buildUploadUrlService(
            response: new Psr7Response($statusCode, ['Content-Type' => 'image/png'], $pngBytes),
            repository: $repo,
        );

        $this->expectException(ErrorSilent::class);

        $service->uploadImage('https://example.com/pic.png', new FieldData('avatar', null, 'User'));
    }

    /**
     * @return array<string, array{int}>
     */
    public static function non2xxStatusProvider(): array
    {
        return [
            '302 redirect' => [302],
            '404 not found' => [404],
            '500 server error' => [500],
        ];
    }

    public function testUploadUrlNormalizesAndSanitizesAttachmentName(): void
    {
        $pngBytes = $this->createValidPngBytes();

        $cases = [
            [
                'url' => 'https://example.com/assets/logo.png?token=secret#frag',
                'expected' => 'logo.png',
            ],
            [
                'url' => 'https://example.com/render.php?id=42',
                'expected' => 'render.png',
            ],
            [
                'url' => 'https://example.com/',
                'expected' => 'image.png',
            ],
            [
                'url' => 'https://example.com/evil%0d%0aX-Injected:1.png',
                'expected' => 'evil%0d%0aX-Injected:1.png',
            ],
        ];

        foreach ($cases as $case) {
            $service = $this->buildUploadUrlService(
                response: new Psr7Response(200, ['Content-Type' => 'image/png'], $pngBytes),
            );

            $attachment = $service->uploadImage($case['url'], new FieldData('avatar', null, 'User'));

            $name = $attachment->getName() ?? '';
            $this->assertSame($case['expected'], $name, $case['url']);
            $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $name, $case['url']);
        }

        // Literal control characters (CR/LF/NUL/DEL) must never survive resolveNormalizedFileName().
        $ctrlService = $this->buildUploadUrlService(
            response: new Psr7Response(200, ['Content-Type' => 'image/png'], $pngBytes),
        );
        $resolve = new \ReflectionMethod($ctrlService, 'resolveNormalizedFileName');
        /** @var string $sanitizedCtrl */
        $sanitizedCtrl = $resolve->invoke($ctrlService, "https://example.com/evil\r\n\0\x7FX-Injected:1.png", 'image/png');
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F\/\\\\]/', $sanitizedCtrl);
        $this->assertStringEndsWith('.png', $sanitizedCtrl);

        // Long filename (> 255 chars) must be truncated to <= 255 while retaining .png extension.
        $longUrl = 'https://example.com/' . str_repeat('a', 300) . '.png';
        $service = $this->buildUploadUrlService(
            response: new Psr7Response(200, ['Content-Type' => 'image/png'], $pngBytes),
        );

        $attachment = $service->uploadImage($longUrl, new FieldData('avatar', null, 'User'));
        $name = $attachment->getName() ?? '';

        $this->assertLessThanOrEqual(255, strlen($name));
        $this->assertStringEndsWith('.png', $name);
    }

    public function testUploadUrlRejectsDisguisedHtmlAsPngViaMagicBytes(): void
    {
        $htmlPayload = '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>';

        $repo = $this->createMock(AttachmentRepository::class);
        $repo->method('getNew')->willReturn($this->createAttachment([]));
        $repo->expects($this->never())->method('save');

        $service = $this->buildUploadUrlService(
            response: new Psr7Response(200, ['Content-Type' => 'image/png'], $htmlPayload),
            repository: $repo,
        );

        $this->expectException(ForbiddenSilent::class);

        $service->uploadImage('https://example.com/fake.png', new FieldData('avatar', null, 'User'));
    }

    public function testUploadUrlErrorMessageFormatsMaxSizeProperly(): void
    {
        $twoMb = 2 * 1024 * 1024;
        $oversizedBody = str_repeat('A', $twoMb + 64);

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->willReturn($twoMb);

        $service = $this->buildUploadUrlService(
            response: new Psr7Response(200, ['Content-Type' => 'image/png'], $oversizedBody),
            detailsObtainer: $detailsObtainer,
        );

        try {
            $service->uploadImage('https://example.com/huge.png', new FieldData('avatar', null, 'User'));
            $this->fail('Expected Error when downloaded image exceeds maxSize.');
        } catch (Error $e) {
            $this->assertStringContainsString((string) $twoMb . ' bytes', $e->getMessage());
            $this->assertStringNotContainsString((string) $twoMb . 'Mb', $e->getMessage());
        }
    }

    // -------------------------------------------------------------------------
    // 4. EntryPoints (Attachment, Download, Image)
    // -------------------------------------------------------------------------

    public function testEntryPointAttachmentChecksBeingUploadedBeforeExists(): void
    {
        $attachment = $this->createAttachment([
            'id' => 'ep-att-1',
            'name' => 'pic.png',
            'type' => 'image/png',
            'isBeingUploaded' => true,
        ]);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->method('exists')->with($attachment)->willReturn(false);

        $entryPoint = $this->buildAttachmentEntryPoint($attachment, $fileStorageManager);
        $request = $this->createRequestMock(queryParams: ['id' => 'ep-att-1']);
        $response = new ResponseWrapper(new Psr7Response());

        // Must throw Forbidden (403), NOT NotFound (404).
        $this->expectException(Forbidden::class);

        $entryPoint->run($request, $response);
    }

    public function testEntryPointAttachmentSetsHardenedCspNosniffAndSvgDisposition(): void
    {
        $attachment = $this->createAttachment([
            'id' => 'ep-att-svg',
            'name' => "evil\"\r\n\\test.svg",
            'type' => 'image/svg+xml',
            'isBeingUploaded' => false,
        ]);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->never())->method('exists');
        $fileStorageManager->method('getStream')
            ->with($attachment)
            ->willReturnCallback(fn () => Psr7Utils::streamFor('<svg></svg>'));

        $entryPoint = $this->buildAttachmentEntryPoint($attachment, $fileStorageManager);

        // Sec-Fetch-Dest: document -> must force attachment disposition with sanitized filename.
        $requestDoc = $this->createRequestMock(
            queryParams: ['id' => 'ep-att-svg'],
            headers: ['Sec-Fetch-Dest' => 'document'],
        );
        $responseDoc = new ResponseWrapper(new Psr7Response());

        $entryPoint->run($requestDoc, $responseDoc);

        $this->assertSame(
            "default-src 'none'; script-src 'none'; object-src 'none'; form-action 'none'; style-src 'unsafe-inline'; sandbox;",
            $responseDoc->getHeader('Content-Security-Policy')
        );
        $this->assertSame('nosniff', $responseDoc->getHeader('X-Content-Type-Options'));
        $this->assertSame(
            'attachment;filename="evil\\"\\\\test.svg"',
            $responseDoc->getHeader('Content-Disposition')
        );
        $this->assertSame('Sec-Fetch-Dest', $responseDoc->getHeader('Vary'));

        // Sec-Fetch-Dest: iframe, object, or missing header -> all force attachment disposition & Vary.
        foreach (['iframe', 'object', null] as $dest) {
            $headers = $dest !== null ? ['Sec-Fetch-Dest' => $dest] : [];
            $req = $this->createRequestMock(queryParams: ['id' => 'ep-att-svg'], headers: $headers);
            $res = new ResponseWrapper(new Psr7Response());

            $entryPoint->run($req, $res);

            $this->assertSame('Sec-Fetch-Dest', $res->getHeader('Vary'));
            $this->assertSame(
                'attachment;filename="evil\\"\\\\test.svg"',
                $res->getHeader('Content-Disposition')
            );
        }

        // Sec-Fetch-Dest: image -> does NOT force attachment disposition, still sends Vary.
        $requestImg = $this->createRequestMock(
            queryParams: ['id' => 'ep-att-svg'],
            headers: ['Sec-Fetch-Dest' => 'image'],
        );
        $responseImg = new ResponseWrapper(new Psr7Response());

        $entryPoint->run($requestImg, $responseImg);

        $this->assertSame('Sec-Fetch-Dest', $responseImg->getHeader('Vary'));
        $this->assertFalse($responseImg->hasHeader('Content-Disposition'));
    }

    public function testEntryPointDownloadThrowsNotFoundWhenFileMissing(): void
    {
        $attachment = $this->createAttachment([
            'id' => 'ep-dl-missing',
            'name' => 'missing.txt',
            'type' => 'text/plain',
            'isBeingUploaded' => false,
        ]);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->once())
            ->method('getStream')
            ->with($attachment)
            ->willThrowException(new FileError('Missing file.'));
        $fileStorageManager->expects($this->once())->method('exists')->with($attachment)->willReturn(false);

        $entryPoint = $this->buildDownloadEntryPoint($attachment, $fileStorageManager);
        $request = $this->createRequestMock(queryParams: ['id' => 'ep-dl-missing']);
        $response = new ResponseWrapper(new Psr7Response());

        $this->expectException(NotFoundSilent::class);

        $entryPoint->run($request, $response);
    }

    public function testEntryPointDownloadSanitizesFileNameSetsNosniffAndHardensCsp(): void
    {
        // Case 1: inline text/plain -> hardened sandbox CSP + nosniff + sanitized filename.
        $txtAttachment = $this->createAttachment([
            'id' => 'ep-dl-txt',
            'name' => "note\r\n\0\"\\1.txt",
            'type' => 'text/plain',
            'isBeingUploaded' => false,
        ]);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->never())->method('exists');
        $fileStorageManager->method('getStream')
            ->willReturnCallback(fn () => Psr7Utils::streamFor('hello'));

        $entryPoint = $this->buildDownloadEntryPoint($txtAttachment, $fileStorageManager);
        $response = new ResponseWrapper(new Psr7Response());

        $entryPoint->run($this->createRequestMock(queryParams: ['id' => 'ep-dl-txt']), $response);

        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertSame('inline;filename="note\\"\\\\1.txt"', $response->getHeader('Content-Disposition'));
        $this->assertSame(
            "default-src 'none'; script-src 'none'; object-src 'none'; form-action 'none'; sandbox;",
            $response->getHeader('Content-Security-Policy')
        );

        // Case 2: inline application/pdf -> hardened CSP WITHOUT sandbox so browser PDF viewer keeps working.
        $pdfAttachment = $this->createAttachment([
            'id' => 'ep-dl-pdf',
            'name' => 'invoice.pdf',
            'type' => 'application/pdf',
            'isBeingUploaded' => false,
        ]);

        $pdfEntryPoint = $this->buildDownloadEntryPoint($pdfAttachment, $fileStorageManager);
        $pdfResponse = new ResponseWrapper(new Psr7Response());

        $pdfEntryPoint->run($this->createRequestMock(queryParams: ['id' => 'ep-dl-pdf']), $pdfResponse);

        $this->assertSame('nosniff', $pdfResponse->getHeader('X-Content-Type-Options'));
        $this->assertSame('inline;filename="invoice.pdf"', $pdfResponse->getHeader('Content-Disposition'));
        $pdfCsp = $pdfResponse->getHeader('Content-Security-Policy') ?? '';
        $this->assertStringContainsString("default-src 'none'", $pdfCsp);
        $this->assertStringContainsString("script-src 'none'", $pdfCsp);
        $this->assertStringNotContainsString('sandbox', $pdfCsp);
    }

    public function testEntryPointImageRejectsBeingUploaded(): void
    {
        $attachment = $this->createAttachment([
            'id' => 'ep-img-uploading',
            'name' => 'pic.png',
            'type' => 'image/png',
            'isBeingUploaded' => true,
        ]);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->never())->method('getStream');

        $entryPoint = $this->buildImageEntryPoint($attachment, $fileStorageManager);
        $response = new ResponseWrapper(new Psr7Response());

        $this->expectException(ForbiddenSilent::class);

        $entryPoint->run($this->createRequestMock(queryParams: ['id' => 'ep-img-uploading']), $response);
    }

    public function testEntryPointImageThrowsNotFoundWhenFileMissing(): void
    {
        $attachment = $this->createAttachment([
            'id' => 'ep-img-missing',
            'name' => 'pic.png',
            'type' => 'image/png',
            'isBeingUploaded' => false,
        ]);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->once())
            ->method('getStream')
            ->with($attachment)
            ->willThrowException(new FileError('Missing image.'));
        $fileStorageManager->expects($this->once())->method('exists')->with($attachment)->willReturn(false);

        $entryPoint = $this->buildImageEntryPoint($attachment, $fileStorageManager);
        $response = new ResponseWrapper(new Psr7Response());

        $this->expectException(NotFoundSilent::class);

        $entryPoint->run($this->createRequestMock(queryParams: ['id' => 'ep-img-missing']), $response);
    }

    public function testEntryPointImageSanitizesFileNameAndSetsNosniff(): void
    {
        $pngBytes = $this->createValidPngBytes();

        $attachment = $this->createAttachment([
            'id' => 'ep-img-ok',
            'name' => "pic\r\n\0\x0B\x1F\x7F\\name\"1.png",
            'type' => 'image/png',
            'isBeingUploaded' => false,
        ]);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->never())->method('exists');
        $fileStorageManager->method('getStream')
            ->with($attachment)
            ->willReturn(Psr7Utils::streamFor($pngBytes));

        $entryPoint = $this->buildImageEntryPoint($attachment, $fileStorageManager);
        $response = new ResponseWrapper(new Psr7Response());

        $entryPoint->run($this->createRequestMock(queryParams: ['id' => 'ep-img-ok']), $response);

        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertSame(
            'inline;filename="pic\\\\name\\"1.png"',
            $response->getHeader('Content-Disposition')
        );
    }

    public function testEntryPointImageCreateThumbGuardsZeroDimensionsWithoutDivisionByZero(): void
    {
        // Create a real 2x1 PNG file on disk.
        $filePath = $this->createTempFilePath('thumb-zero.png');
        $pngBytes = $this->createValidPngBytes(2, 1);
        file_put_contents($filePath, $pngBytes);

        $attachment = $this->createAttachment([
            'id' => 'ep-img-zero',
            'sourceId' => 'src-img-zero',
            'name' => 'pic.png',
            'type' => 'image/png',
            'isBeingUploaded' => false,
        ]);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->method('exists')->with($attachment)->willReturn(true);
        $fileStorageManager->method('getStream')
            ->with($attachment)
            ->willReturn(Psr7Utils::streamFor($pngBytes));

        $entryPoint = $this->buildImageEntryPoint(
            attachment: $attachment,
            fileStorageManager: $fileStorageManager,
            localFilePath: $filePath,
            sizes: ['broken' => [0, 100]],
        );

        $response = new ResponseWrapper(new Psr7Response());

        // Previously threw DivisionByZeroError because width === 0.
        // Now returns null from createThumbImage() and falls back to streaming the original image.
        $entryPoint->run(
            $this->createRequestMock(queryParams: ['id' => 'ep-img-zero', 'size' => 'broken']),
            $response
        );

        $this->assertSame($pngBytes, (string) $response->getBody());
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
    }

    public function testEntryPointImageCreateThumbGuardsCorruptZeroOriginalDimensions(): void
    {
        // Minimal GIF89a header with width=0, height=200 (getimagesize returns [0, 200]).
        $zeroWidthGif = "GIF89a\x00\x00\xC8\x00\x80\x00\x00\x00\x00\x00\xFF\xFF\xFF\x2C\x00\x00\x00\x00\x00\x00\x00\x00\x00\x3B";
        $filePath = $this->createTempFilePath('thumb-zero-orig.gif');
        file_put_contents($filePath, $zeroWidthGif);

        $attachment = $this->createAttachment([
            'id' => 'ep-img-zero-orig',
            'sourceId' => 'src-img-zero-orig',
            'name' => 'corrupt.gif',
            'type' => 'image/gif',
            'isBeingUploaded' => false,
        ]);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->method('exists')->with($attachment)->willReturn(true);
        $fileStorageManager->method('getStream')
            ->with($attachment)
            ->willReturn(Psr7Utils::streamFor($zeroWidthGif));

        $entryPoint = $this->buildImageEntryPoint(
            attachment: $attachment,
            fileStorageManager: $fileStorageManager,
            localFilePath: $filePath,
            sizes: ['small' => [128, 128]],
        );

        $response = new ResponseWrapper(new Psr7Response());

        $entryPoint->run(
            $this->createRequestMock(queryParams: ['id' => 'ep-img-zero-orig', 'size' => 'small']),
            $response
        );

        $this->assertSame($zeroWidthGif, (string) $response->getBody());
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
    }

    // -------------------------------------------------------------------------
    // 5. API Input Type Guards (400 BadRequest instead of 500 TypeError)
    // -------------------------------------------------------------------------

    public function testGetFileMissingIdThrowsBadRequest(): void
    {
        $service = $this->createMock(AttachmentService::class);
        $service->expects($this->never())->method('getFileData');

        $action = new GetFile($service);

        $this->expectException(BadRequest::class);

        $action->process($this->createRequestMock(routeParams: []));
    }

    public function testGetFileSanitizesFileNameAndSetsNosniff(): void
    {
        $service = $this->createMock(AttachmentService::class);
        $service->expects($this->once())
            ->method('getFileData')
            ->with('att-file-1')
            ->willReturn(new FileData(
                "file\r\n\0\\name\".txt",
                'text/plain',
                Psr7Utils::streamFor('abc'),
                3
            ));

        $action = new GetFile($service);
        $response = $action->process($this->createRequestMock(routeParams: ['id' => 'att-file-1']));

        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertSame(
            'attachment; filename="file\\\\name\\".txt"',
            $response->getHeader('Content-Disposition')
        );
    }

    #[DataProvider('nonStringCopyBodyProvider')]
    public function testPostCopyRejectsNonStringPayloadWithBadRequest(stdClass $body): void
    {
        $service = $this->createMock(AttachmentService::class);
        $service->expects($this->never())->method('copy');

        $action = new PostCopy($service);

        $this->expectException(BadRequest::class);

        $action->process($this->createRequestMock(
            routeParams: ['id' => 'att-1'],
            parsedBody: $body,
        ));
    }

    #[DataProvider('nonStringCopyBodyProvider')]
    public function testPostAttachmentsCopyRejectsNonStringPayloadWithBadRequest(stdClass $body): void
    {
        $service = $this->createMock(EmailService::class);
        $service->expects($this->never())->method('copyAttachments');

        $action = new PostAttachmentsCopy($service);

        $this->expectException(BadRequest::class);

        $action->process($this->createRequestMock(
            routeParams: ['id' => 'email-1'],
            parsedBody: $body,
        ));
    }

    /**
     * @return array<string, array{stdClass}>
     */
    public static function nonStringCopyBodyProvider(): array
    {
        return [
            'field array' => [(object) ['field' => ['attachments'], 'parentType' => 'Email']],
            'field int' => [(object) ['field' => 123, 'parentType' => 'Email']],
            'field bool' => [(object) ['field' => true, 'parentType' => 'Email']],
            'field object' => [(object) ['field' => (object) ['a' => 1], 'parentType' => 'Email']],
            'parentType array' => [(object) ['field' => 'attachments', 'parentType' => ['Email']]],
            'parentType int' => [(object) ['field' => 'attachments', 'parentType' => 42]],
            'parentType bool' => [(object) ['field' => 'attachments', 'parentType' => true]],
            'relatedType array' => [(object) ['field' => 'attachments', 'relatedType' => ['Document']]],
            'relatedType object' => [(object) ['field' => 'attachments', 'relatedType' => (object) []]],
        ];
    }

    #[DataProvider('nonStringImageUrlBodyProvider')]
    public function testPostFromImageUrlRejectsNonStringPayloadWithBadRequest(stdClass $body): void
    {
        $service = $this->createMock(UploadUrlService::class);
        $service->expects($this->never())->method('uploadImage');

        $action = new PostFromImageUrl($service);

        $this->expectException(BadRequest::class);

        $action->process($this->createRequestMock(parsedBody: $body));
    }

    /**
     * @return array<string, array{stdClass}>
     */
    public static function nonStringImageUrlBodyProvider(): array
    {
        return [
            'url array' => [(object) ['url' => ['https://example.com/a.png'], 'field' => 'avatar', 'relatedType' => 'User']],
            'url int' => [(object) ['url' => 12345, 'field' => 'avatar', 'relatedType' => 'User']],
            'url bool' => [(object) ['url' => true, 'field' => 'avatar', 'relatedType' => 'User']],
            'url object' => [(object) ['url' => (object) [], 'field' => 'avatar', 'relatedType' => 'User']],
            'field array' => [(object) ['url' => 'https://example.com/a.png', 'field' => ['avatar'], 'relatedType' => 'User']],
            'field int' => [(object) ['url' => 'https://example.com/a.png', 'field' => 99, 'relatedType' => 'User']],
            'parentType array' => [(object) ['url' => 'https://example.com/a.png', 'field' => 'avatar', 'parentType' => ['User']]],
            'relatedType array' => [(object) ['url' => 'https://example.com/a.png', 'field' => 'avatar', 'relatedType' => ['User']]],
        ];
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $values
     */
    private function createAttachment(array $values): Attachment
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => 'id'],
                'name' => ['type' => 'varchar'],
                'type' => ['type' => 'varchar'],
                'size' => ['type' => 'int'],
                'sourceId' => ['type' => 'varchar'],
                'storage' => ['type' => 'varchar'],
                'storageFilePath' => ['type' => 'varchar'],
                'field' => ['type' => 'varchar'],
                'role' => ['type' => 'varchar'],
                'contents' => ['type' => 'text', 'notStorable' => true],
                'parentType' => ['type' => 'varchar'],
                'parentId' => ['type' => 'foreignId'],
                'relatedType' => ['type' => 'varchar'],
                'relatedId' => ['type' => 'foreignId'],
                'isBeingUploaded' => ['type' => 'bool', 'default' => false],
                'createdById' => ['type' => 'foreignId'],
                'global' => ['type' => 'bool', 'default' => false],
            ],
            'relations' => [],
        ];

        $valueAccessor = $this->createMock(ValueAccessor::class);
        $valueAccessor->method('get')->willReturn(null);

        $valueAccessorFactory = $this->createMock(ValueAccessorFactory::class);
        $valueAccessorFactory->method('create')->willReturn($valueAccessor);

        $entity = new Attachment(Attachment::ENTITY_TYPE, $defs, null, $valueAccessorFactory);
        if (!array_key_exists('createdById', $values)) {
            $values['createdById'] = 'uploader-default';
        }
        $entity->set($values);

        return $entity;
    }

    private function createTempFilePath(string $prefix): string
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'espo_track3b_' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $filePath = $dir . DIRECTORY_SEPARATOR . $prefix;

        $this->tempPaths[] = $dir;
        $this->tempPaths[] = $filePath;

        return $filePath;
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function createValidPngBytes(int $width = 1, int $height = 1): string
    {
        $img = imagecreatetruecolor($width, $height);
        $this->assertNotFalse($img);

        ob_start();
        imagepng($img);
        $bytes = ob_get_clean();
        imagedestroy($img);

        $this->assertIsString($bytes);

        return $bytes;
    }

    /**
     * @param array<string, mixed> $dotMap
     */
    private function createMetadataMock(array $dotMap): Metadata
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            function (string|array $key, mixed $default = null) use ($dotMap): mixed {
                $dotKey = is_array($key) ? implode('.', $key) : $key;

                if (array_key_exists($dotKey, $dotMap)) {
                    return $dotMap[$dotKey];
                }

                // Prefix match for subtrees (e.g. ['app', 'file', 'extensionMimeTypeMap']).
                $prefix = $dotKey . '.';
                $subtree = [];

                foreach ($dotMap as $k => $v) {
                    if (str_starts_with($k, $prefix)) {
                        $subKey = substr($k, strlen($prefix));
                        $subtree[$subKey] = $v;
                    }
                }

                if ($subtree !== []) {
                    return $subtree;
                }

                return $default;
            }
        );

        return $metadata;
    }

    /**
     * @return array{TransactionManager&MockObject, stdClass}
     */
    private function createMockTransactionManager(int $initialLevel = 0): array
    {
        $state = (object) [
            'level' => $initialLevel,
            'started' => 0,
            'committed' => 0,
            'rolledBack' => 0,
            'afterCommitCallbacks' => [],
            'afterRollbackCallbacks' => [],
            'events' => [],
        ];

        $tm = $this->createMock(TransactionManager::class);
        $tm->expects($this->never())->method('run');
        $tm->method('getLevel')->willReturnCallback(static fn (): int => $state->level);
        $tm->method('isStarted')->willReturnCallback(static fn (): bool => $state->level > 0);
        $tm->method('start')->willReturnCallback(static function () use ($state): void {
            $state->level++;
            $state->started++;
            $state->events[] = 'tx:start';
        });
        $tm->method('addAfterCommitCallback')->willReturnCallback(
            static function (\Closure $callback) use ($state): void {
                if ($state->level === 0) {
                    $callback();

                    return;
                }

                $state->afterCommitCallbacks[$state->level][] = $callback;
            }
        );
        $tm->method('addAfterRollbackCallback')->willReturnCallback(
            static function (\Closure $callback) use ($state): void {
                if ($state->level === 0) {
                    return;
                }

                $state->afterRollbackCallbacks[$state->level][] = $callback;
            }
        );
        $tm->method('commit')->willReturnCallback(static function () use ($state): void {
            $completedLevel = $state->level;
            $state->committed++;
            $state->events[] = 'tx:commit';

            if ($completedLevel > 1) {
                $targetLevel = $completedLevel - 1;
                $commitCbs = $state->afterCommitCallbacks[$completedLevel] ?? [];
                $rollbackCbs = $state->afterRollbackCallbacks[$completedLevel] ?? [];
                unset($state->afterCommitCallbacks[$completedLevel], $state->afterRollbackCallbacks[$completedLevel]);
                $state->level = $targetLevel;

                foreach ($commitCbs as $cb) {
                    $state->afterCommitCallbacks[$targetLevel][] = $cb;
                }

                foreach ($rollbackCbs as $cb) {
                    $state->afterRollbackCallbacks[$targetLevel][] = $cb;
                }

                return;
            }

            $commitCbs = $state->afterCommitCallbacks[$completedLevel] ?? [];
            $state->level = max(0, $state->level - 1);
            $state->afterCommitCallbacks = [];
            $state->afterRollbackCallbacks = [];

            foreach ($commitCbs as $cb) {
                $cb();
            }
        });
        $tm->method('rollback')->willReturnCallback(static function () use ($state): void {
            $abortedLevel = $state->level;
            $state->rolledBack++;
            $state->events[] = 'tx:rollback';
            $rollbackCbs = $state->afterRollbackCallbacks[$abortedLevel] ?? [];
            unset($state->afterCommitCallbacks[$abortedLevel], $state->afterRollbackCallbacks[$abortedLevel]);
            $state->level = max(0, $state->level - 1);

            foreach (array_reverse($rollbackCbs) as $cb) {
                $cb();
            }
        });

        return [$tm, $state];
    }

    /**
     * @param Attachment|(callable(): ?Attachment)|null $lockedAttachment
     * @return array{EntityManager&MockObject, stdClass, stdClass}
     */
    private function createUploadEntityManager(
        Attachment|callable|null $lockedAttachment,
        string $filePath,
        ?Attachment $copiedRefAttachment = null,
        ?TransactionManager $transactionManager = null,
        ?stdClass $txState = null,
        int $initialTxLevel = 0,
    ): array {
        if ($transactionManager === null || $txState === null) {
            [$transactionManager, $txState] = $this->createMockTransactionManager($initialTxLevel);
        }

        $queryState = (object) [
            'forUpdateCalled' => false,
            'selectedColumns' => null,
            'lockWhere' => null,
            'copyRefChecked' => false,
        ];

        $lockSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $lockSelectBuilder->method('forUpdate')->willReturnCallback(
            static function () use ($lockSelectBuilder, $queryState, $txState): RDBSelectBuilder {
                $queryState->forUpdateCalled = true;
                $txState->events[] = 'db:forUpdate';

                return $lockSelectBuilder;
            }
        );
        $lockSelectBuilder->method('where')->willReturnCallback(
            static function (mixed $where) use ($lockSelectBuilder, $queryState): RDBSelectBuilder {
                $queryState->lockWhere = $where;

                return $lockSelectBuilder;
            }
        );
        $lockSelectBuilder->method('findOne')->willReturnCallback(
            static function () use ($lockedAttachment, $txState): ?Attachment {
                $txState->events[] = 'db:findOne';

                return is_callable($lockedAttachment) ? $lockedAttachment() : $lockedAttachment;
            }
        );

        $copyRefSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $copyRefSelectBuilder->method('where')->willReturnSelf();
        $copyRefSelectBuilder->method('findOne')->willReturnCallback(
            static function () use ($copiedRefAttachment, $queryState): ?Attachment {
                $queryState->copyRefChecked = true;

                return $copiedRefAttachment;
            }
        );

        $rdbRepo = $this->createMock(RDBRepository::class);
        $rdbRepo->method('select')->willReturnCallback(
            static function (mixed $columns) use ($lockSelectBuilder, $copyRefSelectBuilder, $queryState): RDBSelectBuilder {
                if (is_array($columns) && in_array('isBeingUploaded', $columns, true)) {
                    $queryState->selectedColumns = $columns;

                    return $lockSelectBuilder;
                }

                return $copyRefSelectBuilder;
            }
        );

        $attachmentRepo = $this->createMock(AttachmentRepository::class);
        $attachmentRepo->method('getFilePath')->willReturn($filePath);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);
        $entityManager->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($rdbRepo);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($attachmentRepo);

        return [$entityManager, $txState, $queryState];
    }

    private function buildAclWithRealAttachmentAccessChecker(
        User $user,
        bool $isAdmin = false,
        bool $defaultEditAllowed = true,
    ): Acl {
        $defaultAccessChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultAccessChecker->method('checkEntityRead')->willReturn(true);
        $defaultAccessChecker->method('checkEntityEdit')->willReturn($defaultEditAllowed);
        $defaultAccessChecker->method('checkEntityDelete')->willReturn($defaultEditAllowed);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkAdmin')->with($user)->willReturn($isAdmin);

        $coreEm = $this->createMock(CoreEntityManager::class);
        $streamService = $this->createMock(StreamService::class);

        $accessChecker = new AttachmentAclAccessChecker(
            $defaultAccessChecker,
            $aclManager,
            $coreEm,
            $streamService,
        );

        $scopeData = ScopeData::fromRaw((object) [
            Table::ACTION_CREATE => Table::LEVEL_YES,
            Table::ACTION_READ => Table::LEVEL_ALL,
            Table::ACTION_EDIT => Table::LEVEL_ALL,
            Table::ACTION_DELETE => Table::LEVEL_ALL,
        ]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturnCallback(
            static fn (Attachment $entity): bool => $accessChecker->checkEntityRead($user, $entity, $scopeData)
        );
        $acl->method('checkEntityEdit')->willReturnCallback(
            static fn (Attachment $entity): bool => $accessChecker->checkEntityEdit($user, $entity, $scopeData)
        );

        return $acl;
    }

    /**
     * Partial mock of AttachmentRepository that keeps real buildCopiedAttachment() logic.
     *
     * @return AttachmentRepository&MockObject
     */
    private function createAttachmentRepositoryMock(?Attachment $newEntity = null): AttachmentRepository
    {
        $repo = $this->getMockBuilder(AttachmentRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getNew', 'save', 'getStream', 'getSize', 'getFilePath', 'getCopiedAttachment'])
            ->getMock();

        if ($newEntity !== null) {
            $repo->method('getNew')->willReturn($newEntity);
        }

        return $repo;
    }

    private function buildUploadService(
        Attachment $attachment,
        string $filePath,
        ?Acl $acl = null,
        ?FileManager $fileManager = null,
        ?DetailsObtainer $detailsObtainer = null,
        ?Checker $checker = null,
        ?EntityManager $entityManager = null,
    ): UploadService {
        $scheduler = $this->createMock(JobScheduler::class);
        $scheduler->method('setClassName')->willReturnSelf();
        $scheduler->method('setData')->willReturnSelf();

        $schedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $schedulerFactory->method('create')->willReturn($scheduler);

        $serviceContainer = $this->createMock(ServiceContainer::class);

        if ($acl === null) {
            $acl = $this->createMock(Acl::class);
            $acl->method('checkScope')->willReturn(true);
            $acl->method('checkEntity')->willReturn(true);
            $acl->method('checkEntityRead')->willReturn(true);
            $acl->method('checkEntityEdit')->willReturn(true);
        }

        if ($entityManager === null) {
            [$entityManager] = $this->createUploadEntityManager($attachment, $filePath);
        }

        $fileManager ??= $this->createMock(FileManager::class);

        if ($detailsObtainer === null) {
            $detailsObtainer = $this->createMock(DetailsObtainer::class);
            $detailsObtainer->method('getUploadMaxSize')->willReturn(10 * 1024 * 1024);
            $detailsObtainer->method('getFieldType')->willReturn(FieldType::FILE);
        }

        $checker ??= $this->createMock(Checker::class);

        return new UploadService(
            $schedulerFactory,
            $serviceContainer,
            $acl,
            $entityManager,
            $fileManager,
            $detailsObtainer,
            $checker,
        );
    }

    private function buildAttachmentService(
        Attachment $attachment,
        ?AttachmentRepository $repository = null,
        ?Checker $checker = null,
        ?DetailsObtainer $detailsObtainer = null,
        ?FileStorageManager $fileStorageManager = null,
        ?Acl $acl = null,
    ): AttachmentService {
        $recordService = $this->createMock(RecordService::class);
        $recordService->method('getEntity')->willReturn($attachment);

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with(Attachment::ENTITY_TYPE)->willReturn($recordService);

        $repository ??= $this->createMock(AttachmentRepository::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        $accessChecker = $this->createMock(AccessChecker::class);

        if ($acl === null) {
            $acl = $this->createMock(Acl::class);
            $acl->method('checkScope')->willReturn(true);
        }

        $checker ??= $this->createMock(Checker::class);
        $detailsObtainer ??= $this->createMock(DetailsObtainer::class);
        $fileStorageManager ??= $this->createMock(FileStorageManager::class);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->willReturnMap([
            [DetailsObtainer::class, $detailsObtainer],
            [Checker::class, $checker],
            [FileStorageManager::class, $fileStorageManager],
        ]);

        return new AttachmentService(
            $serviceContainer,
            $entityManager,
            $accessChecker,
            $acl,
            $injectableFactory,
            $fileStorageManager,
        );
    }

    private function buildUploadUrlService(
        Psr7Response $response,
        ?AttachmentRepository $repository = null,
        ?DetailsObtainer $detailsObtainer = null,
        ?Checker $checker = null,
        ?Acl $acl = null,
    ): UploadUrlService {
        $accessChecker = $this->createMock(AccessChecker::class);

        $metadata = $this->createMetadataMock([
            'app.image.allowedFileTypeList' => [
                'image/jpeg',
                'image/png',
                'image/gif',
                'image/webp',
                'image/svg+xml',
                'image/avif',
            ],
            'app.file.extensionMimeTypeMap.png' => ['image/png'],
            'app.file.extensionMimeTypeMap.jpg' => ['image/jpeg'],
            'app.file.extensionMimeTypeMap.jpeg' => ['image/jpeg'],
            'app.file.extensionMimeTypeMap.gif' => ['image/gif'],
            'app.file.extensionMimeTypeMap.webp' => ['image/webp'],
            'app.file.extensionMimeTypeMap.php' => ['application/x-httpd-php'],
        ]);

        $mimeType = new MimeType($metadata);

        if ($repository === null) {
            $repository = $this->createMock(AttachmentRepository::class);
            $repository->method('getNew')->willReturnCallback(fn () => $this->createAttachment([]));
        }

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($repository);

        if ($detailsObtainer === null) {
            $detailsObtainer = $this->createMock(DetailsObtainer::class);
            $detailsObtainer->method('getUploadMaxSize')->willReturn(5 * 1024 * 1024);
        }

        $urlCheck = $this->createMock(UrlCheck::class);
        $urlCheck->method('isUrlAndNotInternal')->willReturn(true);

        $httpClient = $this->createMock(HttpClient::class);
        $httpClient->method('send')->willReturn($response);

        $clientFactory = $this->createMock(ClientFactory::class);
        $clientFactory->method('create')->willReturn($httpClient);

        $checker ??= new Checker($metadata, $mimeType, $detailsObtainer);

        if ($acl === null) {
            $acl = $this->createMock(Acl::class);
            $acl->method('checkScope')->willReturn(true);
        }

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->willReturnMap([
            [Checker::class, $checker],
        ]);

        return new UploadUrlService(
            $accessChecker,
            $metadata,
            $entityManager,
            $mimeType,
            $detailsObtainer,
            $urlCheck,
            $clientFactory,
            $acl,
            $injectableFactory,
        );
    }

    private function buildAttachmentEntryPoint(
        Attachment $attachment,
        FileStorageManager $fileStorageManager,
    ): AttachmentEntryPoint {
        $rdbRepo = $this->createMock(RDBRepository::class);
        $rdbRepo->method('getById')->willReturn($attachment);

        $entityManager = $this->createMock(CoreEntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($rdbRepo);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->willReturn(true);

        $metadata = $this->createMetadataMock([
            'app.image.allowedFileTypeList' => ['image/png', 'image/jpeg', 'image/svg+xml'],
        ]);

        return new AttachmentEntryPoint($fileStorageManager, $entityManager, $acl, $metadata);
    }

    private function buildDownloadEntryPoint(
        Attachment $attachment,
        FileStorageManager $fileStorageManager,
    ): DownloadEntryPoint {
        $entityManager = $this->createMock(CoreEntityManager::class);
        $entityManager->method('getEntityById')->with(Attachment::ENTITY_TYPE, $attachment->getId())->willReturn($attachment);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->willReturn(true);

        $metadata = $this->createMetadataMock([
            'app.file.inlineMimeTypeList' => ['application/pdf', 'text/plain', 'image/png'],
        ]);

        return new DownloadEntryPoint($fileStorageManager, $acl, $entityManager, $metadata);
    }

    /**
     * @param array<string, array{int, int}> $sizes
     */
    private function buildImageEntryPoint(
        Attachment $attachment,
        FileStorageManager $fileStorageManager,
        ?string $localFilePath = null,
        array $sizes = ['small' => [128, 128]],
    ): ImageEntryPoint {
        $rdbRepo = $this->createMock(RDBRepository::class);
        $rdbRepo->method('getById')->willReturn($attachment);

        $attachmentRepo = $this->createMock(AttachmentRepository::class);
        if ($localFilePath !== null) {
            $attachmentRepo->method('getFilePath')->with($attachment)->willReturn($localFilePath);
        }

        $entityManager = $this->createMock(CoreEntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($rdbRepo);
        $entityManager->method('getRepository')->with(Attachment::ENTITY_TYPE)->willReturn($attachmentRepo);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->willReturn(true);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnMap([
            ['thumbImageCacheDisabled', false, true],
        ]);

        $metadata = $this->createMetadataMock([
            'app.image.allowedFileTypeList' => ['image/png', 'image/jpeg', 'image/gif', 'image/svg+xml'],
            'app.image.resizableFileTypeList' => ['image/png', 'image/jpeg', 'image/gif'],
            'app.image.fixOrientationFileTypeList' => ['image/jpeg'],
            'app.image.sizes' => $sizes,
        ]);

        return new ImageEntryPoint(
            $fileStorageManager,
            new FileManager(),
            $acl,
            $entityManager,
            $config,
            $metadata,
        );
    }

    /**
     * @param array<string, string> $queryParams
     * @param array<string, string> $routeParams
     * @param array<string, string> $headers
     */
    private function createRequestMock(
        array $queryParams = [],
        array $routeParams = [],
        array $headers = [],
        ?stdClass $parsedBody = null,
    ): Request {
        $request = $this->createMock(Request::class);

        $request->method('getQueryParam')->willReturnCallback(
            fn (string $name): ?string => $queryParams[$name] ?? null
        );
        $request->method('getRouteParam')->willReturnCallback(
            fn (string $name): ?string => $routeParams[$name] ?? null
        );
        $request->method('getHeader')->willReturnCallback(
            fn (string $name): ?string => $headers[$name] ?? null
        );
        $request->method('getParsedBody')->willReturn($parsedBody ?? new stdClass());

        return $request;
    }

    public function testServiceCopyValidatesMetadataBeforeRemoteStreamAndReadsBoundedPrefixAndMemoizesExists(): void
    {
        $metadata = $this->createMetadataMock([
            'entityDefs.User.fields.avatar.type' => FieldType::IMAGE,
            'entityDefs.User.fields.avatar.maxFileSize' => 0,
            'app.file.extensionMimeTypeMap.png' => ['image/png'],
            'app.image.allowedFileTypeList' => ['image/png'],
        ]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(0);

        $detailsObtainer = new DetailsObtainer($metadata, $config);
        $checker = new Checker($metadata, new MimeType($metadata), $detailsObtainer);

        // 1. Disallowed .mp4 in S3 targeting IMAGE field must reject via metadata BEFORE calling getStream()
        $mp4S3 = $this->createAttachment([
            'id' => 'att-s3-mp4',
            'sourceId' => 'src-s3-mp4',
            'storage' => 'CustomS3',
            'name' => 'video.mp4',
            'type' => 'video/mp4',
            'size' => 80 * 1024 * 1024,
            'isBeingUploaded' => false,
        ]);
        $unsaved = $this->createAttachment([]);
        $repoMp4 = $this->createAttachmentRepositoryMock($unsaved);
        $repoMp4->expects($this->never())->method('save');

        $s3Mp4Storage = $this->createMock(FileStorageManager::class);
        $s3Mp4Storage->expects($this->once())->method('exists')->with($mp4S3)->willReturn(true);
        $s3Mp4Storage->expects($this->once())->method('getSize')->with($mp4S3)->willReturn(80 * 1024 * 1024);
        $s3Mp4Storage->expects($this->never())->method('getStream');
        $s3Mp4Storage->expects($this->never())->method('getLocalFilePath');
        $s3Mp4Storage->expects($this->never())->method('getContents');

        $serviceMp4 = $this->buildAttachmentService(
            attachment: $mp4S3,
            repository: $repoMp4,
            checker: $checker,
            detailsObtainer: $detailsObtainer,
            fileStorageManager: $s3Mp4Storage,
        );

        $mp4Rejected = false;
        try {
            $serviceMp4->copy('att-s3-mp4', new FieldData('avatar', null, 'User'));
        } catch (ForbiddenSilent) {
            $mp4Rejected = true;
        }
        $this->assertTrue($mp4Rejected, 'Non-image S3 object must be rejected before calling getStream().');

        // 2. Valid PNG in S3 with size=null must call exists() ONCE, stream fixed 8 KiB chunks across short reads, and close() (never __toString)
        $pngS3 = $this->createAttachment([
            'id' => 'att-s3-bounded',
            'sourceId' => 'src-s3-bounded',
            'storage' => 'CustomS3',
            'name' => 'large.png',
            'type' => 'image/png',
            'size' => null,
            'isBeingUploaded' => false,
        ]);
        $saved = $this->createAttachment([]);
        $repoPng = $this->createAttachmentRepositoryMock($saved);
        $repoPng->expects($this->once())->method('save')->with($saved);

        $pngBytes = $this->createValidPngBytes();
        $firstChunk = substr($pngBytes, 0, 12);
        $secondChunk = substr($pngBytes, 12);
        $readState = (object) ['index' => 0];

        $stream = $this->createMock(StreamInterface::class);
        $stream->method('eof')->willReturnCallback(static fn (): bool => $readState->index >= 2);
        $stream->expects($this->exactly(2))
            ->method('read')
            ->willReturnCallback(function (int $length) use ($readState, $firstChunk, $secondChunk): string {
                $this->assertSame(8192, $length);
                $readState->index++;

                return $readState->index === 1 ? $firstChunk : $secondChunk;
            });
        $stream->expects($this->once())->method('close');
        $stream->expects($this->never())->method('__toString');

        $s3PngStorage = $this->createMock(FileStorageManager::class);
        $s3PngStorage->expects($this->once())->method('exists')->with($pngS3)->willReturn(true);
        $s3PngStorage->expects($this->once())->method('getSize')->with($pngS3)->willReturn(1024);
        $s3PngStorage->expects($this->once())->method('isLocal')->with($pngS3)->willReturn(false);
        $s3PngStorage->expects($this->once())->method('getStream')->with($pngS3)->willReturn($stream);

        $servicePng = $this->buildAttachmentService(
            attachment: $pngS3,
            repository: $repoPng,
            checker: $checker,
            detailsObtainer: $detailsObtainer,
            fileStorageManager: $s3PngStorage,
        );

        $copied = $servicePng->copy('att-s3-bounded', new FieldData('avatar', null, 'User'));
        $this->assertSame(1024, $copied->getSize());
        $this->assertNull($copied->get(Attachment::FIELD_CONTENTS));

        // 3. 0-byte remote S3 .png must NOT bypass finfo check (empty file is detected as application/x-empty -> ForbiddenSilent)
        $emptyPngS3 = $this->createAttachment([
            'id' => 'att-s3-empty-png',
            'sourceId' => 'src-s3-empty-png',
            'storage' => 'CustomS3',
            'name' => 'empty.png',
            'type' => 'image/png',
            'size' => 0,
            'isBeingUploaded' => false,
        ]);
        $emptyUnsaved = $this->createAttachment([]);
        $repoEmpty = $this->createAttachmentRepositoryMock($emptyUnsaved);
        $repoEmpty->expects($this->never())->method('save');

        $emptyStream = $this->createMock(StreamInterface::class);
        $emptyStream->method('eof')->willReturn(true);
        $emptyStream->expects($this->once())->method('close');

        $s3EmptyStorage = $this->createMock(FileStorageManager::class);
        $s3EmptyStorage->expects($this->once())->method('exists')->with($emptyPngS3)->willReturn(true);
        $s3EmptyStorage->expects($this->once())->method('getSize')->with($emptyPngS3)->willReturn(0);
        $s3EmptyStorage->expects($this->once())->method('isLocal')->with($emptyPngS3)->willReturn(false);
        $s3EmptyStorage->expects($this->once())->method('getStream')->with($emptyPngS3)->willReturn($emptyStream);

        $serviceEmpty = $this->buildAttachmentService(
            attachment: $emptyPngS3,
            repository: $repoEmpty,
            checker: $checker,
            detailsObtainer: $detailsObtainer,
            fileStorageManager: $s3EmptyStorage,
        );

        $emptyRejected = false;
        try {
            $serviceEmpty->copy('att-s3-empty-png', new FieldData('avatar', null, 'User'));
        } catch (ForbiddenSilent) {
            $emptyRejected = true;
        }
        $this->assertTrue($emptyRejected, '0-byte remote S3 .png must be rejected by magic-byte check.');
    }

    public function testUploadUrlServiceHandlesInvalidUtf8PercentEncodedFilenameSafely(): void
    {
        $pngBytes = $this->createValidPngBytes();
        $response = new Psr7Response(200, ['Content-Type' => 'image/png'], $pngBytes);

        $service = $this->buildUploadUrlService($response);
        $attachment = $service->uploadImage(
            'https://example.com/caf%E9.png',
            new FieldData('avatar', null, 'User')
        );

        $name = $attachment->getName() ?? '';
        $this->assertTrue(
            mb_check_encoding($name, 'UTF-8'),
            'Normalized attachment name from non-UTF-8 percent-encoded URL must be valid UTF-8.'
        );
        $this->assertStringEndsWith('.png', $name);

        // Raw non-UTF-8 bytes in URL path: RequestCreator rejects malformed URI cleanly as Error (not uncaught MalformedUriException),
        // AND resolveNormalizedFileName() itself guarantees valid UTF-8 fallback ("image.png") if raw non-UTF-8 bytes ever reach it.
        $rawResponse = new Psr7Response(200, ['Content-Type' => 'image/png'], $pngBytes);
        $rawService = $this->buildUploadUrlService($rawResponse);
        $malformedCaught = false;
        try {
            $rawService->uploadImage(
                "https://example.com/caf\xE9.png",
                new FieldData('avatar', null, 'User')
            );
        } catch (Error $e) {
            $malformedCaught = str_contains($e->getMessage(), 'Invalid URL');
        }
        $this->assertTrue($malformedCaught, 'Malformed raw non-UTF-8 URL must throw Error instead of uncaught MalformedUriException.');

        $normalize = new \ReflectionMethod($rawService, 'resolveNormalizedFileName');
        /** @var string $rawName */
        $rawName = $normalize->invoke($rawService, "https://example.com/caf\xE9.png", 'image/png');
        $this->assertTrue(
            mb_check_encoding($rawName, 'UTF-8'),
            'Normalized attachment name from raw non-UTF-8 URL bytes must be valid UTF-8.'
        );
        $this->assertSame('image.png', $rawName);
    }

    public function testEntryPointImageServesCachedThumbWithoutRemoteExistsAndHardensSvgHeaders(): void
    {
        $attachment = $this->createAttachment([
            'id' => 'ep-img-cached',
            'sourceId' => 'src-img-cached',
            'name' => 'avatar.png',
            'type' => 'image/png',
            'isBeingUploaded' => false,
        ]);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $rdbRepo->method('getById')->willReturn($attachment);

        $entityManager = $this->createMock(CoreEntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($rdbRepo);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->willReturn(true);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnMap([
            ['thumbImageCacheDisabled', false, false],
        ]);

        $metadata = $this->createMetadataMock([
            'app.image.allowedFileTypeList' => ['image/png', 'image/svg+xml'],
            'app.image.resizableFileTypeList' => ['image/png'],
            'app.image.sizes' => ['small' => [128, 128]],
        ]);

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->method('isFile')->with('data/upload/thumbs/src-img-cached_small')->willReturn(true);
        $fileManager->method('getContents')->with('data/upload/thumbs/src-img-cached_small')->willReturn('CACHED_THUMB_BYTES');

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->expects($this->never())->method('exists');
        $fileStorageManager->expects($this->never())->method('getStream');

        $entryPoint = new ImageEntryPoint($fileStorageManager, $fileManager, $acl, $entityManager, $config, $metadata);
        $response = new ResponseWrapper(new Psr7Response());
        $entryPoint->run($this->createRequestMock(queryParams: ['id' => 'ep-img-cached', 'size' => 'small']), $response);

        $this->assertSame('CACHED_THUMB_BYTES', (string) $response->getBody());

        // SVG Vary: Sec-Fetch-Dest + allowlist image in EntryPoints/Image
        $svgAttachment = $this->createAttachment([
            'id' => 'ep-img-svg',
            'name' => "logo\x0B.svg",
            'type' => 'image/svg+xml',
            'isBeingUploaded' => false,
        ]);
        $svgStorage = $this->createMock(FileStorageManager::class);
        $svgStorage->method('exists')->with($svgAttachment)->willReturn(true);
        $svgStorage->method('getStream')->with($svgAttachment)->willReturnCallback(fn () => Psr7Utils::streamFor('<svg/>'));

        $svgEntryPoint = $this->buildImageEntryPoint($svgAttachment, $svgStorage);

        $resObject = new ResponseWrapper(new Psr7Response());
        $svgEntryPoint->run($this->createRequestMock(queryParams: ['id' => 'ep-img-svg'], headers: ['Sec-Fetch-Dest' => 'object']), $resObject);
        $this->assertSame('Sec-Fetch-Dest', $resObject->getHeader('Vary'));
        $this->assertSame('attachment;filename="logo.svg"', $resObject->getHeader('Content-Disposition'));

        $resImage = new ResponseWrapper(new Psr7Response());
        $svgEntryPoint->run($this->createRequestMock(queryParams: ['id' => 'ep-img-svg'], headers: ['Sec-Fetch-Dest' => 'image']), $resImage);
        $this->assertSame('Sec-Fetch-Dest', $resImage->getHeader('Vary'));
        $this->assertSame('inline;filename="logo.svg"', $resImage->getHeader('Content-Disposition'));
    }

    public function testUploadChunkCleansUpZeroByteFileWhenAttachmentCompletedOrMovedDuringRace(): void
    {
        $filePath = $this->createTempFilePath('chunk-moved-race');
        $postLockCompleted = $this->createAttachment([
            'id' => 'att-moved',
            'name' => 'doc.txt',
            'type' => 'text/plain',
            'size' => 5,
            'storage' => 'AwsS3',
            'isBeingUploaded' => false,
        ]);

        [$entityManager, $txState] = $this->createUploadEntityManager($postLockCompleted, $filePath);

        $service = $this->buildUploadService(
            attachment: $postLockCompleted,
            filePath: $filePath,
            fileManager: new FileManager(),
            entityManager: $entityManager,
        );

        $thrown = false;
        try {
            $service->uploadChunk('att-moved', 'data:text/plain;base64,' . base64_encode('hello'));
        } catch (Forbidden) {
            $thrown = true;
        }

        $this->assertTrue($thrown, 'Completed/moved attachment must fail Forbidden inside FOR UPDATE lock.');
        $this->assertSame(1, $txState->rolledBack);
        $this->assertFileDoesNotExist($filePath, 'Must not leave permanent 0-byte local orphan when attachment was already completed/moved to S3.');

        // 2. Independently exercise storage !== EspoUploadDir branch (isBeingUploaded=true, storage=AwsS3).
        $movedStoragePath = $this->createTempFilePath('chunk-storage-moved');
        $postLockStorageMoved = $this->createAttachment([
            'id' => 'att-storage-moved',
            'name' => 'doc.txt',
            'type' => 'text/plain',
            'size' => 5,
            'storage' => 'AwsS3',
            'isBeingUploaded' => true,
        ]);

        [$entityManager2, $txState2] = $this->createUploadEntityManager($postLockStorageMoved, $movedStoragePath);

        $service2 = $this->buildUploadService(
            attachment: $postLockStorageMoved,
            filePath: $movedStoragePath,
            fileManager: new FileManager(),
            entityManager: $entityManager2,
        );

        $storageThrown = false;
        try {
            $service2->uploadChunk('att-storage-moved', 'data:text/plain;base64,' . base64_encode('hello'));
        } catch (Forbidden $e) {
            $storageThrown = str_contains($e->getMessage(), 'EspoUploadDir');
        }

        $this->assertTrue($storageThrown, 'Post-lock non-EspoUploadDir storage must fail Forbidden.');
        $this->assertSame(1, $txState2->rolledBack);
        $this->assertFileDoesNotExist($movedStoragePath);

        // 3. Chunk-1 size overflow must NEVER create a 0-byte orphan data file.
        $overflowPath = $this->createTempFilePath('chunk-first-overflow');
        $smallAttachment = $this->createAttachment([
            'id' => 'att-small',
            'name' => 'small.txt',
            'type' => 'text/plain',
            'size' => 3,
            'storage' => EspoUploadDir::NAME,
            'isBeingUploaded' => true,
        ]);

        [$entityManager3, $txState3] = $this->createUploadEntityManager($smallAttachment, $overflowPath);

        $service3 = $this->buildUploadService(
            attachment: $smallAttachment,
            filePath: $overflowPath,
            fileManager: new FileManager(),
            entityManager: $entityManager3,
        );

        $overflowThrown = false;
        try {
            $service3->uploadChunk('att-small', 'data:text/plain;base64,' . base64_encode('12345'));
        } catch (Error $e) {
            $overflowThrown = str_contains($e->getMessage(), 'File size mismatch');
        }

        $this->assertTrue($overflowThrown);
        $this->assertSame(1, $txState3->rolledBack);
        $this->assertFileDoesNotExist($overflowPath, 'Chunk-1 size mismatch must not create 0-byte orphan.');
    }

    public function testUploadChunkRollsBackFinalChunkOnSaveFailureAndPreservesPartialFileOnPreLookupDbError(): void
    {
        // 1. Final chunk append succeeds, then saveEntity() throws transient DB error -> MUST roll back transaction and truncate file back to prior size so retry succeeds.
        $filePath = $this->createTempFilePath('chunk-save-rollback');
        file_put_contents($filePath, '1234');

        $attachment = $this->createAttachment([
            'id' => 'att-rollback',
            'name' => 'doc.txt',
            'type' => 'text/plain',
            'size' => 9,
            'storage' => EspoUploadDir::NAME,
            'isBeingUploaded' => true,
        ]);

        [$entityManager, $txState] = $this->createUploadEntityManager($attachment, $filePath);
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->willThrowException(new \RuntimeException('DB deadlock'));

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->willReturn(0);
        $detailsObtainer->method('getFieldType')->willReturn(FieldType::FILE);

        $service = $this->buildUploadService(
            attachment: $attachment,
            filePath: $filePath,
            fileManager: new FileManager(),
            entityManager: $entityManager,
            detailsObtainer: $detailsObtainer,
        );

        $caught = false;
        try {
            $service->uploadChunk('att-rollback', 'data:text/plain;base64,' . base64_encode('56789'));
        } catch (\RuntimeException $e) {
            $caught = $e->getMessage() === 'DB deadlock';
        }

        $this->assertTrue($caught);
        $this->assertSame(1, $txState->rolledBack, 'DB transaction must roll back when saveEntity() fails.');
        $this->assertSame(0, $txState->committed);
        $this->assertSame('1234', file_get_contents($filePath), 'Final chunk must roll back on saveEntity() failure so retry does not hit permanent File size mismatch.');

        // 2. Transient DB error during FOR UPDATE lookup when partial file ALREADY exists must roll back cleanly and preserve existing partial file.
        $dbErrPath = $this->createTempFilePath('chunk-db-err');
        file_put_contents($dbErrPath, '1234');

        [$emDbErr, $txDbErr] = $this->createUploadEntityManager(
            lockedAttachment: static function (): ?Attachment {
                throw new \RuntimeException('Connection lost');
            },
            filePath: $dbErrPath,
        );

        $serviceDbErr = $this->buildUploadService(
            attachment: $attachment,
            filePath: $dbErrPath,
            fileManager: new FileManager(),
            entityManager: $emDbErr,
        );

        $dbErrCaught = false;
        try {
            $serviceDbErr->uploadChunk('att-rollback', 'data:text/plain;base64,' . base64_encode('5'));
        } catch (\RuntimeException $e) {
            $dbErrCaught = $e->getMessage() === 'Connection lost';
        }

        $this->assertTrue($dbErrCaught);
        $this->assertSame(1, $txDbErr->rolledBack);
        $this->assertSame('1234', file_get_contents($dbErrPath), 'Pre-lookup DB failure on existing partial upload must leave prior partial bytes intact.');
    }

    public function testServiceGetFileDataAndEntryPointsSkipRemoteExistsOnHappyPathAndRethrowTransientIoErrors(): void
    {
        $attachment = $this->createAttachment([
            'id' => 'att-happy-io',
            'name' => 'doc.txt',
            'type' => 'text/plain',
            'isBeingUploaded' => false,
        ]);

        // 1. Happy path in Service::getFileData skips exists() and uses stream->getSize() without extra getSize() RPC.
        $happyStorage = $this->createMock(FileStorageManager::class);
        $happyStorage->expects($this->never())->method('exists');

        $happyRepo = $this->createMock(AttachmentRepository::class);
        $happyRepo->expects($this->once())
            ->method('getStream')
            ->with($attachment)
            ->willReturn(Psr7Utils::streamFor('hello'));
        $happyRepo->expects($this->never())->method('getSize');

        $happyService = $this->buildAttachmentService(
            attachment: $attachment,
            repository: $happyRepo,
            fileStorageManager: $happyStorage,
        );

        $fileData = $happyService->getFileData('att-happy-io');
        $this->assertSame(5, $fileData->getSize());

        // 2. Transient storage error when file DOES exist must rethrow original error (not falsely return 404).
        $transientStorage = $this->createMock(FileStorageManager::class);
        $transientStorage->expects($this->once())
            ->method('getStream')
            ->with($attachment)
            ->willThrowException(new FileError('Transient S3 503.'));
        $transientStorage->expects($this->once())
            ->method('exists')
            ->with($attachment)
            ->willReturn(true);

        $downloadEntryPoint = $this->buildDownloadEntryPoint($attachment, $transientStorage);

        $transientCaught = false;
        try {
            $downloadEntryPoint->run(
                $this->createRequestMock(queryParams: ['id' => 'att-happy-io']),
                new ResponseWrapper(new Psr7Response()),
            );
        } catch (FileError $e) {
            $transientCaught = $e->getMessage() === 'Transient S3 503.';
        }
        $this->assertTrue($transientCaught);

        // 3. Double failure (both getStream() AND fallback exists() throw during storage outage) MUST preserve original getStream() error!
        $outageStorage = $this->createMock(FileStorageManager::class);
        $outageStorage->expects($this->once())
            ->method('getStream')
            ->with($attachment)
            ->willThrowException(new FileError('Original getStream timeout'));
        $outageStorage->expects($this->once())
            ->method('exists')
            ->with($attachment)
            ->willThrowException(new \RuntimeException('Secondary exists failure'));

        $outageDownload = $this->buildDownloadEntryPoint($attachment, $outageStorage);

        $this->expectException(FileError::class);
        $this->expectExceptionMessage('Original getStream timeout');

        $outageDownload->run(
            $this->createRequestMock(queryParams: ['id' => 'att-happy-io']),
            new ResponseWrapper(new Psr7Response()),
        );
    }

    public function testUploadChunkBlocksCrossUserHijackEvenWhenAclEditIsTrueAndAllowsCreatorOrAdmin(): void
    {
        $filePath = $this->createTempFilePath('chunk-hijack');
        $payload = 'secret-bytes';

        $attachment = $this->createAttachment([
            'id' => 'att-hijack',
            'name' => 'doc.txt',
            'type' => 'text/plain',
            'size' => strlen($payload),
            'storage' => EspoUploadDir::NAME,
            'isBeingUploaded' => true,
            'createdById' => 'user-a',
        ]);

        // User B is NOT the uploader (even though DefaultAccessChecker edit returns true via team/all edit!).
        $attacker = $this->createMock(User::class);
        $attacker->method('getId')->willReturn('user-b');
        $attacker->method('isEffectiveAdmin')->willReturn(false);

        $attackerAcl = $this->buildAclWithRealAttachmentAccessChecker($attacker, isAdmin: false, defaultEditAllowed: true);
        [$attackerEm, $attackerTxState, $attackerQueryState] = $this->createUploadEntityManager($attachment, $filePath);

        $attackerService = $this->buildUploadService(
            attachment: $attachment,
            filePath: $filePath,
            acl: $attackerAcl,
            fileManager: new FileManager(),
            entityManager: $attackerEm,
        );

        $blocked = false;
        try {
            $attackerService->uploadChunk('att-hijack', 'data:text/plain;base64,' . base64_encode($payload));
        } catch (Forbidden) {
            $blocked = true;
        }

        $this->assertTrue($blocked, 'Non-creator colleague must be blocked from injecting chunks into another user upload.');
        $this->assertTrue($attackerQueryState->forUpdateCalled);
        $this->assertContains('createdById', $attackerQueryState->selectedColumns);
        $this->assertSame(1, $attackerTxState->rolledBack);
        $this->assertFileDoesNotExist($filePath);

        // Creator (user-a) CAN upload chunks to their own in-progress upload.
        $creatorPath = $this->createTempFilePath('chunk-creator-ok');
        $creatorAttachment = $this->createAttachment([
            'id' => 'att-creator-ok',
            'name' => 'doc.txt',
            'type' => 'text/plain',
            'size' => strlen($payload),
            'storage' => EspoUploadDir::NAME,
            'isBeingUploaded' => true,
            'createdById' => 'user-a',
        ]);
        $creator = $this->createMock(User::class);
        $creator->method('getId')->willReturn('user-a');
        $creator->method('isEffectiveAdmin')->willReturn(false);

        $creatorAcl = $this->buildAclWithRealAttachmentAccessChecker($creator, isAdmin: false, defaultEditAllowed: true);
        $creatorService = $this->buildUploadService(
            attachment: $creatorAttachment,
            filePath: $creatorPath,
            acl: $creatorAcl,
            fileManager: new FileManager(),
        );
        $creatorService->uploadChunk('att-creator-ok', 'data:text/plain;base64,' . base64_encode($payload));
        $this->assertSame($payload, file_get_contents($creatorPath));

        // Effective admin CAN upload chunks even when createdById differs.
        $admin = $this->createMock(User::class);
        $admin->method('getId')->willReturn('admin-1');
        $admin->method('isEffectiveAdmin')->willReturn(true);

        $adminAcl = $this->buildAclWithRealAttachmentAccessChecker($admin, isAdmin: true, defaultEditAllowed: true);

        $adminService = $this->buildUploadService(
            attachment: $attachment,
            filePath: $filePath,
            acl: $adminAcl,
            fileManager: new FileManager(),
        );

        $adminService->uploadChunk('att-hijack', 'data:text/plain;base64,' . base64_encode($payload));
        $this->assertSame($payload, file_get_contents($filePath));
    }

    public function testUploadChunkRejectsNullOrEmptyCreatedByIdForNonAdminAndToctouOwnershipChangeInsideLock(): void
    {
        $payload = 'chunk-data';
        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('user-a');
        $regularUser->method('isEffectiveAdmin')->willReturn(false);

        $userAcl = $this->buildAclWithRealAttachmentAccessChecker($regularUser, isAdmin: false, defaultEditAllowed: true);

        // Case 1: Attachment with null/empty createdById must be rejected for non-admin user.
        foreach ([null, ''] as $idx => $createdById) {
            $filePath = $this->createTempFilePath('null-creator-' . $idx);
            $attachment = $this->createAttachment([
                'id' => 'att-null-' . $idx,
                'name' => 'doc.txt',
                'type' => 'text/plain',
                'size' => strlen($payload),
                'storage' => EspoUploadDir::NAME,
                'isBeingUploaded' => true,
                'createdById' => $createdById,
            ]);

            [$emNull, $txNull] = $this->createUploadEntityManager($attachment, $filePath);

            $service = $this->buildUploadService(
                attachment: $attachment,
                filePath: $filePath,
                acl: $userAcl,
                fileManager: new FileManager(),
                entityManager: $emNull,
            );

            $blocked = false;
            try {
                $service->uploadChunk('att-null-' . $idx, 'data:text/plain;base64,' . base64_encode($payload));
            } catch (Forbidden) {
                $blocked = true;
            }

            $this->assertTrue($blocked, "Attachment with empty/null createdById (#{$idx}) must be rejected for non-admin.");
            $this->assertSame(1, $txNull->rolledBack);
            $this->assertFileDoesNotExist($filePath);
        }

        // Case 2: TOCTOU ownership change discovered inside FOR UPDATE lock must be rejected without writing or saving.
        $toctouPath = $this->createTempFilePath('toctou-creator');
        $freshChangedAttachment = $this->createAttachment([
            'id' => 'att-toctou',
            'name' => 'doc.txt',
            'type' => 'text/plain',
            'size' => strlen($payload),
            'storage' => EspoUploadDir::NAME,
            'isBeingUploaded' => true,
            'createdById' => 'user-other',
        ]);

        [$em, $txToctou, $queryToctou] = $this->createUploadEntityManager($freshChangedAttachment, $toctouPath);
        $em->expects($this->never())->method('saveEntity');

        $toctouService = $this->buildUploadService(
            attachment: $freshChangedAttachment,
            filePath: $toctouPath,
            acl: $userAcl,
            fileManager: new FileManager(),
            entityManager: $em,
        );

        $toctouBlocked = false;
        try {
            $toctouService->uploadChunk('att-toctou', 'data:text/plain;base64,' . base64_encode($payload));
        } catch (Forbidden) {
            $toctouBlocked = true;
        }

        $this->assertTrue($toctouBlocked, 'TOCTOU createdById change inside FOR UPDATE lock must be rejected with Forbidden.');
        $this->assertTrue($queryToctou->forUpdateCalled);
        $this->assertSame(1, $txToctou->rolledBack);
        $this->assertFileDoesNotExist($toctouPath);
    }
}
