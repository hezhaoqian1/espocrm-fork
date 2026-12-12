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

use Closure;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Field\Link;
use Espo\Core\FileStorage\Storages\EspoUploadDir;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Job\JobScheduler;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\File\MimeType;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Tools\Attachment\Checker;
use Espo\Tools\Attachment\DetailsObtainer;
use Espo\Tools\Attachment\Jobs\MoveToStorage;
use Espo\Tools\Attachment\UploadService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class UploadServiceSecurityTest extends TestCase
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

    private function createTempFilePath(): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'espo_upload_test_' . bin2hex(random_bytes(8));
        $this->tempFiles[] = $path;

        return $path;
    }

    private function encodeDataUrl(string $rawBytes, string $mimeType = 'application/octet-stream'): string
    {
        return 'data:' . $mimeType . ';base64,' . base64_encode($rawBytes);
    }

    /**
     * @return TransactionManager&MockObject
     */
    private function createStatefulTransactionManager(): TransactionManager
    {
        $state = new class () {
            public int $level = 0;
            /** @var list<Closure(): void> */
            public array $afterCommit = [];
            /** @var list<Closure(): void> */
            public array $afterRollback = [];
        };

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('getLevel')->willReturnCallback(static fn (): int => $state->level);
        $tm->method('start')->willReturnCallback(static function () use ($state): void {
            $state->level++;
        });
        $tm->method('addAfterCommitCallback')->willReturnCallback(
            static function (Closure $cb) use ($state): void {
                $state->afterCommit[] = $cb;
            }
        );
        $tm->method('addAfterRollbackCallback')->willReturnCallback(
            static function (Closure $cb) use ($state): void {
                $state->afterRollback[] = $cb;
            }
        );
        $tm->method('commit')->willReturnCallback(static function () use ($state): void {
            if ($state->level > 0) {
                $state->level--;
            }

            if ($state->level === 0) {
                $callbacks = $state->afterCommit;
                $state->afterCommit = [];
                $state->afterRollback = [];

                foreach ($callbacks as $cb) {
                    $cb();
                }
            }
        });
        $tm->method('rollback')->willReturnCallback(static function () use ($state): void {
            if ($state->level > 0) {
                $state->level--;
            }

            $callbacks = $state->afterRollback;
            $state->afterCommit = [];
            $state->afterRollback = [];

            foreach ($callbacks as $cb) {
                $cb();
            }
        });

        return $tm;
    }

    /**
     * @return Attachment&MockObject
     */
    private function createAttachment(
        string $id = 'att-1',
        string $createdById = 'user-1',
        ?int $size = 10,
        string $role = Attachment::ROLE_ATTACHMENT,
        string $name = 'file.bin',
        string $type = 'application/octet-stream',
        ?string $parentType = 'Account',
        ?string $parentId = null,
        ?string $relatedId = null,
        ?string $targetField = 'attachments',
        bool $isBeingUploaded = true,
        string $storage = EspoUploadDir::NAME,
        ?string $rawSourceId = null,
    ): Attachment {
        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn($id);
        $attachment->method('getSourceId')->willReturn($rawSourceId ?? $id);
        $attachment->method('hasId')->willReturn(true);
        $attachment->method('getCreatedBy')->willReturn(Link::create($createdById));
        $attachment->method('getSize')->willReturn($size);
        $attachment->method('getRole')->willReturn($role);
        $attachment->method('getName')->willReturn($name);
        $attachment->method('getType')->willReturn($type);
        $attachment->method('getParentType')->willReturn($parentType);
        $attachment->method('getParentId')->willReturn($parentId);
        $attachment->method('getRelatedId')->willReturn($relatedId);
        $attachment->method('getTargetField')->willReturn($targetField);
        $attachment->method('isBeingUploaded')->willReturn($isBeingUploaded);
        $attachment->method('getStorage')->willReturn($storage);
        $attachment->method('get')->willReturnCallback(
            static function (string $attribute) use ($createdById, $rawSourceId): mixed {
                if ($attribute === 'createdById') {
                    return $createdById;
                }

                if ($attribute === 'sourceId') {
                    return $rawSourceId;
                }

                return null;
            }
        );

        return $attachment;
    }

    /**
     * @return EntityManager&MockObject
     */
    private function createEntityManagerForUpload(
        ?Attachment $attachment,
        string $filePath = '/tmp/espo-upload',
        ?Attachment $copiedRef = null,
        ?TransactionManager $transactionManager = null,
    ): EntityManager {
        $forUpdateBuilder = $this->createMock(RDBSelectBuilder::class);
        $forUpdateBuilder->method('forUpdate')->willReturnSelf();
        $forUpdateBuilder->method('where')->willReturnSelf();
        $forUpdateBuilder->method('findOne')->willReturn($attachment);

        $copyRefBuilder = $this->createMock(RDBSelectBuilder::class);
        $copyRefBuilder->method('where')->willReturnSelf();
        $copyRefBuilder->method('findOne')->willReturn($copiedRef);

        /** @var RDBRepository<Attachment>&MockObject $rdbRepo */
        $rdbRepo = $this->createMock(RDBRepository::class);
        $rdbRepo->method('select')->willReturnCallback(
            static function (mixed $select) use ($forUpdateBuilder, $copyRefBuilder): RDBSelectBuilder {
                if (is_array($select) && count($select) === 1) {
                    return $copyRefBuilder;
                }

                return $forUpdateBuilder;
            }
        );

        $attachmentRepo = $this->createMock(AttachmentRepository::class);
        if ($attachment !== null) {
            $attachmentRepo->method('getFilePath')
                ->with($attachment)
                ->willReturn($filePath);
        }

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')
            ->willReturn($transactionManager ?? $this->createStatefulTransactionManager());
        $entityManager->method('getRDBRepositoryByClass')
            ->with(Attachment::class)
            ->willReturn($rdbRepo);
        $entityManager->method('getRepositoryByClass')
            ->with(Attachment::class)
            ->willReturn($attachmentRepo);

        return $entityManager;
    }

    /**
     * @return JobSchedulerFactory&MockObject
     */
    private function createJobSchedulerFactoryExpectingSchedule(string $attachmentId): JobSchedulerFactory
    {
        $jobScheduler = $this->createMock(JobScheduler::class);
        $jobScheduler->expects($this->once())
            ->method('setClassName')
            ->with(MoveToStorage::class)
            ->willReturnSelf();
        $jobScheduler->expects($this->once())
            ->method('setData')
            ->with($this->callback(
                static fn (JobData $data): bool => $data->getTargetId() === $attachmentId
            ))
            ->willReturnSelf();
        $jobScheduler->expects($this->once())
            ->method('schedule');

        $factory = $this->createMock(JobSchedulerFactory::class);
        $factory->expects($this->once())
            ->method('create')
            ->willReturn($jobScheduler);

        return $factory;
    }

    private function createRealImageChecker(DetailsObtainer $detailsObtainer): Checker
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->willReturnCallback(static function (mixed $key): mixed {
                if ($key === ['app', 'file', 'extensionMimeTypeMap', 'png']) {
                    return ['image/png'];
                }

                if ($key === 'app.image.allowedFileTypeList') {
                    return ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];
                }

                return null;
            });

        $mimeType = new MimeType($metadata);

        return new Checker($metadata, $mimeType, $detailsObtainer);
    }

    public function testInlineAttachmentLastChunkCallsCheckTypeImageAndRemovesOnFailure(): void
    {
        $filePath = '/tmp/espo-inline-evil-chunk';
        $chunk = '<script>x</script>';
        $existingSize = 6;
        $totalSize = $existingSize + strlen($chunk);

        $attachment = $this->createAttachment(
            id: 'att-inline-1',
            size: $totalSize,
            role: Attachment::ROLE_INLINE_ATTACHMENT,
            name: 'evil.png',
            type: 'image/png',
            parentType: Email::ENTITY_TYPE,
            targetField: 'body',
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->with(Attachment::ENTITY_TYPE, Table::ACTION_CREATE)
            ->willReturn(true);
        $acl->expects($this->once())
            ->method('checkEntityRead')
            ->with($attachment)
            ->willReturn(true);
        $acl->expects($this->once())
            ->method('checkEntityEdit')
            ->with($attachment)
            ->willReturn(true);

        $entityManager = $this->createEntityManagerForUpload($attachment, $filePath);
        $entityManager->expects($this->once())
            ->method('removeEntity')
            ->with($attachment);
        $entityManager->expects($this->never())
            ->method('saveEntity');

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->method('isFile')
            ->with($filePath)
            ->willReturn(true);
        $fileManager->method('getSize')
            ->with($filePath)
            ->willReturnOnConsecutiveCalls($existingSize, $totalSize);
        $fileManager->expects($this->once())
            ->method('appendContents')
            ->with($filePath, $chunk)
            ->willReturn(true);
        $fileManager->expects($this->never())
            ->method('removeFile');

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')
            ->with($attachment)
            ->willReturn(20 * 1024 * 1024);
        $detailsObtainer->method('getFieldType')
            ->with($attachment)
            ->willReturn(FieldType::WYSIWYG);

        $checker = $this->createMock(Checker::class);
        $checker->expects($this->once())
            ->method('checkTypeImage')
            ->with($attachment, $filePath)
            ->willThrowException(new ForbiddenSilent('Detected mime type does not correspond to extension.'));

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->expects($this->never())->method('create');

        $service = new UploadService(
            $jobSchedulerFactory,
            $this->createMock(ServiceContainer::class),
            $acl,
            $entityManager,
            $fileManager,
            $detailsObtainer,
            $checker,
        );

        $this->expectException(ForbiddenSilent::class);
        $this->expectExceptionMessage('Detected mime type does not correspond to extension.');

        $service->uploadChunk('att-inline-1', $this->encodeDataUrl($chunk, 'image/png'));
    }

    public function testInlineAttachmentRealMagicBytesRejectHtmlDisguisedAsPng(): void
    {
        $tempFile = $this->createTempFilePath();
        $chunk1 = '<html><body>';
        $chunk2 = '<script>alert(1)</script></body></html>';
        $totalSize = strlen($chunk1) + strlen($chunk2);

        $attachment = $this->createAttachment(
            id: 'att-inline-real-1',
            size: $totalSize,
            role: Attachment::ROLE_INLINE_ATTACHMENT,
            name: 'evil.png',
            type: 'image/png',
            parentType: Email::ENTITY_TYPE,
            targetField: 'body',
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->with($attachment)->willReturn(true);
        $acl->method('checkEntityEdit')->with($attachment)->willReturn(true);

        $entityManager = $this->createEntityManagerForUpload($attachment, $tempFile);
        $entityManager->expects($this->once())
            ->method('removeEntity')
            ->with($attachment);
        $entityManager->expects($this->never())
            ->method('saveEntity');

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->with($attachment)->willReturn(1024 * 1024);
        $detailsObtainer->method('getFieldType')->with($attachment)->willReturn(FieldType::WYSIWYG);

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->expects($this->never())->method('create');

        $service = new UploadService(
            $jobSchedulerFactory,
            $this->createMock(ServiceContainer::class),
            $acl,
            $entityManager,
            new FileManager(),
            $detailsObtainer,
            $this->createRealImageChecker($detailsObtainer),
        );

        $service->uploadChunk('att-inline-real-1', $this->encodeDataUrl($chunk1, 'image/png'));
        $this->assertFileExists($tempFile);

        try {
            $service->uploadChunk('att-inline-real-1', $this->encodeDataUrl($chunk2, 'image/png'));
            $this->fail('Expected ForbiddenSilent to be thrown for HTML disguised as PNG.');
        } catch (ForbiddenSilent $e) {
            $this->assertSame('Detected mime type does not correspond to extension.', $e->getMessage());
        }
    }

    public function testChunkExceedingDeclaredSizeIsRejectedBeforeAppendContents(): void
    {
        $filePath = '/tmp/espo-size-mismatch';
        $chunk = '12345';

        $attachment = $this->createAttachment(
            id: 'att-size-1',
            size: 10,
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->with($attachment)->willReturn(true);
        $acl->method('checkEntityEdit')->with($attachment)->willReturn(true);

        $entityManager = $this->createEntityManagerForUpload($attachment, $filePath);
        $entityManager->expects($this->never())->method('removeEntity');
        $entityManager->expects($this->never())->method('saveEntity');

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->method('isFile')->with($filePath)->willReturn(true);
        $fileManager->method('getSize')->with($filePath)->willReturn(6);
        $fileManager->expects($this->never())->method('appendContents');
        $fileManager->expects($this->never())->method('removeFile');

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->with($attachment)->willReturn(1024);

        $checker = $this->createMock(Checker::class);
        $checker->expects($this->never())->method('checkTypeImage');

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->expects($this->never())->method('create');

        $service = new UploadService(
            $jobSchedulerFactory,
            $this->createMock(ServiceContainer::class),
            $acl,
            $entityManager,
            $fileManager,
            $detailsObtainer,
            $checker,
        );

        $this->expectException(Error::class);
        $this->expectExceptionMessage('File size mismatch.');

        $service->uploadChunk('att-size-1', $this->encodeDataUrl($chunk));
    }

    public function testChunkExceedingMaxFileSizeIsRejectedBeforeAppendContents(): void
    {
        $filePath = '/tmp/espo-max-size';
        $chunk = '12345';

        $attachment = $this->createAttachment(
            id: 'att-max-1',
            size: 20,
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->with($attachment)->willReturn(true);
        $acl->method('checkEntityEdit')->with($attachment)->willReturn(true);

        $entityManager = $this->createEntityManagerForUpload($attachment, $filePath);
        $entityManager->expects($this->never())->method('removeEntity');
        $entityManager->expects($this->never())->method('saveEntity');

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->method('isFile')->with($filePath)->willReturn(true);
        $fileManager->method('getSize')->with($filePath)->willReturn(6);
        $fileManager->expects($this->never())->method('appendContents');
        $fileManager->expects($this->never())->method('removeFile');

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->with($attachment)->willReturn(10);

        $checker = $this->createMock(Checker::class);
        $checker->expects($this->never())->method('checkTypeImage');

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->expects($this->never())->method('create');

        $service = new UploadService(
            $jobSchedulerFactory,
            $this->createMock(ServiceContainer::class),
            $acl,
            $entityManager,
            $fileManager,
            $detailsObtainer,
            $checker,
        );

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Max attachment size exceeded.');

        $service->uploadChunk('att-max-1', $this->encodeDataUrl($chunk));
    }

    public function testNormalNonImageUploadWithinLimitSucceedsPositiveControl(): void
    {
        $filePath = '/tmp/espo-normal-upload';
        $payload = '0123456789abcdef';

        $attachment = $this->createAttachment(
            id: 'att-normal-1',
            size: strlen($payload),
            role: Attachment::ROLE_ATTACHMENT,
            name: 'document.pdf',
            type: 'application/pdf',
        );
        $attachment->expects($this->once())
            ->method('set')
            ->with('isBeingUploaded', false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->with($attachment)->willReturn(true);
        $acl->method('checkEntityEdit')->with($attachment)->willReturn(true);

        $entityManager = $this->createEntityManagerForUpload($attachment, $filePath);
        $entityManager->expects($this->never())->method('removeEntity');
        $entityManager->expects($this->once())->method('saveEntity')->with($attachment);

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->method('isFile')->with($filePath)->willReturn(false);
        $fileManager->method('getSize')->with($filePath)->willReturn(strlen($payload));
        $fileManager->expects($this->once())
            ->method('appendContents')
            ->with($filePath, $payload)
            ->willReturn(true);

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->with($attachment)->willReturn(1024);
        $detailsObtainer->method('getFieldType')->with($attachment)->willReturn(FieldType::FILE);

        $checker = $this->createMock(Checker::class);
        $checker->expects($this->never())->method('checkTypeImage');

        $service = new UploadService(
            $this->createJobSchedulerFactoryExpectingSchedule('att-normal-1'),
            $this->createMock(ServiceContainer::class),
            $acl,
            $entityManager,
            $fileManager,
            $detailsObtainer,
            $checker,
        );

        $service->uploadChunk('att-normal-1', $this->encodeDataUrl($payload, 'application/pdf'));
    }

    public function testDeniedWhenCheckEntityReadFailsWithoutTouchingFile(): void
    {
        $attachment = $this->createAttachment(id: 'att-read-denied');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->with(Attachment::ENTITY_TYPE, Table::ACTION_CREATE)
            ->willReturn(true);
        $acl->expects($this->once())
            ->method('checkEntityRead')
            ->with($attachment)
            ->willReturn(false);
        $acl->expects($this->never())->method('checkEntityEdit');

        $entityManager = $this->createEntityManagerForUpload($attachment);
        $entityManager->expects($this->never())->method('removeEntity');
        $entityManager->expects($this->never())->method('saveEntity');

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->expects($this->never())->method('isFile');
        $fileManager->expects($this->never())->method('appendContents');

        $service = new UploadService(
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ServiceContainer::class),
            $acl,
            $entityManager,
            $fileManager,
            $this->createMock(DetailsObtainer::class),
            $this->createMock(Checker::class),
        );

        $this->expectException(Forbidden::class);

        $service->uploadChunk('att-read-denied', $this->encodeDataUrl('evil'));
    }

    public function testDeniedWhenCheckEntityEditFailsWithoutTouchingFile(): void
    {
        $attachment = $this->createAttachment(id: 'att-edit-denied');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->with(Attachment::ENTITY_TYPE, Table::ACTION_CREATE)
            ->willReturn(true);
        $acl->expects($this->once())
            ->method('checkEntityRead')
            ->with($attachment)
            ->willReturn(true);
        $acl->expects($this->once())
            ->method('checkEntityEdit')
            ->with($attachment)
            ->willReturn(false);

        $entityManager = $this->createEntityManagerForUpload($attachment);
        $entityManager->expects($this->never())->method('removeEntity');
        $entityManager->expects($this->never())->method('saveEntity');

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->expects($this->never())->method('isFile');
        $fileManager->expects($this->never())->method('appendContents');
        $fileManager->expects($this->never())->method('removeFile');

        $service = new UploadService(
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ServiceContainer::class),
            $acl,
            $entityManager,
            $fileManager,
            $this->createMock(DetailsObtainer::class),
            $this->createMock(Checker::class),
        );

        $this->expectException(Forbidden::class);

        $service->uploadChunk('att-edit-denied', $this->encodeDataUrl('evil'));
    }

    public function testAlreadyLinkedAttachmentIsRejectedBeforeTouchingFile(): void
    {
        $attachment = $this->createAttachment(
            id: 'att-linked-1',
            parentId: 'account-123',
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->with($attachment)->willReturn(true);
        $acl->method('checkEntityEdit')->with($attachment)->willReturn(true);

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->expects($this->never())->method('appendContents');

        $service = new UploadService(
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ServiceContainer::class),
            $acl,
            $this->createEntityManagerForUpload($attachment),
            $fileManager,
            $this->createMock(DetailsObtainer::class),
            $this->createMock(Checker::class),
        );

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('already linked');

        $service->uploadChunk('att-linked-1', $this->encodeDataUrl('evil'));
    }

    public function testCopiedOrCopyReferencedAttachmentIsRejectedBeforeTouchingFile(): void
    {
        // 1. Attachment has sourceId set (is a copy).
        $copiedAttachment = $this->createAttachment(
            id: 'att-copy-1',
            rawSourceId: 'att-original-1',
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkEntityEdit')->willReturn(true);

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->expects($this->never())->method('appendContents');

        $service1 = new UploadService(
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ServiceContainer::class),
            $acl,
            $this->createEntityManagerForUpload($copiedAttachment),
            $fileManager,
            $this->createMock(DetailsObtainer::class),
            $this->createMock(Checker::class),
        );

        try {
            $service1->uploadChunk('att-copy-1', $this->encodeDataUrl('evil'));
            $this->fail('Expected Forbidden for copied attachment.');
        } catch (Forbidden $e) {
            $this->assertStringContainsString('copied attachment', $e->getMessage());
        }

        // 2. Attachment is referenced by another copy.
        $referencedAttachment = $this->createAttachment(id: 'att-original-2');
        $copyReference = $this->createAttachment(id: 'att-copy-ref-2', rawSourceId: 'att-original-2');

        $service2 = new UploadService(
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ServiceContainer::class),
            $acl,
            $this->createEntityManagerForUpload($referencedAttachment, copiedRef: $copyReference),
            $fileManager,
            $this->createMock(DetailsObtainer::class),
            $this->createMock(Checker::class),
        );

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('referenced by copies');

        $service2->uploadChunk('att-original-2', $this->encodeDataUrl('evil'));
    }

    public function testInlineAttachmentPassesCheckTypeImageAndClearsIsBeingUploadedPositiveControl(): void
    {
        $tempFile = $this->createTempFilePath();
        $pngBytes = base64_decode(self::VALID_PNG_BASE64, true);
        $this->assertIsString($pngBytes);

        $part1 = substr($pngBytes, 0, 20);
        $part2 = substr($pngBytes, 20);

        $attachment = $this->createAttachment(
            id: 'att-inline-ok-1',
            size: strlen($pngBytes),
            role: Attachment::ROLE_INLINE_ATTACHMENT,
            name: 'valid.png',
            type: 'image/png',
            parentType: Email::ENTITY_TYPE,
            targetField: 'body',
        );
        $attachment->expects($this->once())
            ->method('set')
            ->with('isBeingUploaded', false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->with($attachment)->willReturn(true);
        $acl->method('checkEntityEdit')->with($attachment)->willReturn(true);

        $entityManager = $this->createEntityManagerForUpload($attachment, $tempFile);
        $entityManager->expects($this->never())->method('removeEntity');
        $entityManager->expects($this->once())->method('saveEntity')->with($attachment);

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->with($attachment)->willReturn(20 * 1024 * 1024);
        $detailsObtainer->method('getFieldType')->with($attachment)->willReturn(FieldType::WYSIWYG);

        $service = new UploadService(
            $this->createJobSchedulerFactoryExpectingSchedule('att-inline-ok-1'),
            $this->createMock(ServiceContainer::class),
            $acl,
            $entityManager,
            new FileManager(),
            $detailsObtainer,
            $this->createRealImageChecker($detailsObtainer),
        );

        $service->uploadChunk('att-inline-ok-1', $this->encodeDataUrl($part1, 'image/png'));
        $service->uploadChunk('att-inline-ok-1', $this->encodeDataUrl($part2, 'image/png'));

        $this->assertFileExists($tempFile);
        $this->assertSame($pngBytes, file_get_contents($tempFile));
    }

    public function testInlineAttachmentRealMagicBytesRejectSvgDisguisedAsPng(): void
    {
        $tempFile = $this->createTempFilePath();
        $svgPayload = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

        $attachment = $this->createAttachment(
            id: 'att-inline-svg-1',
            size: strlen($svgPayload),
            role: Attachment::ROLE_INLINE_ATTACHMENT,
            name: 'vector.png',
            type: 'image/png',
            parentType: Email::ENTITY_TYPE,
            targetField: 'body',
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->with($attachment)->willReturn(true);
        $acl->method('checkEntityEdit')->with($attachment)->willReturn(true);

        $entityManager = $this->createEntityManagerForUpload($attachment, $tempFile);
        $entityManager->expects($this->once())->method('removeEntity')->with($attachment);
        $entityManager->expects($this->never())->method('saveEntity');

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->with($attachment)->willReturn(1024 * 1024);
        $detailsObtainer->method('getFieldType')->with($attachment)->willReturn(FieldType::WYSIWYG);

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->expects($this->never())->method('create');

        $service = new UploadService(
            $jobSchedulerFactory,
            $this->createMock(ServiceContainer::class),
            $acl,
            $entityManager,
            new FileManager(),
            $detailsObtainer,
            $this->createRealImageChecker($detailsObtainer),
        );

        try {
            $service->uploadChunk('att-inline-svg-1', $this->encodeDataUrl($svgPayload, 'image/png'));
            $this->fail('Expected ForbiddenSilent to be thrown for SVG disguised as PNG.');
        } catch (ForbiddenSilent $e) {
            $this->assertSame('Detected mime type does not correspond to extension.', $e->getMessage());
        }
    }

    public function testRollbackTruncatesAppendedChunkOnFinalizeSaveFailure(): void
    {
        $tempFile = $this->createTempFilePath();
        file_put_contents($tempFile, 'prefix');

        $chunk = '-tail';
        $attachment = $this->createAttachment(
            id: 'att-rollback-1',
            size: strlen('prefix') + strlen($chunk),
            name: 'doc.txt',
            type: 'text/plain',
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->with($attachment)->willReturn(true);
        $acl->method('checkEntityEdit')->with($attachment)->willReturn(true);

        $entityManager = $this->createEntityManagerForUpload($attachment, $tempFile);
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->willThrowException(new RuntimeException('DB write failed'));

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->with($attachment)->willReturn(1024);
        $detailsObtainer->method('getFieldType')->with($attachment)->willReturn(FieldType::FILE);

        $service = new UploadService(
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ServiceContainer::class),
            $acl,
            $entityManager,
            new FileManager(),
            $detailsObtainer,
            $this->createMock(Checker::class),
        );

        try {
            $service->uploadChunk('att-rollback-1', $this->encodeDataUrl($chunk, 'text/plain'));
            $this->fail('Expected RuntimeException on saveEntity failure.');
        } catch (RuntimeException) {
            $this->assertSame('prefix', file_get_contents($tempFile));
        }
    }

    public function testNullDeclaredSizeRejectedBeforeAppendContents(): void
    {
        $filePath = '/tmp/espo-null-size';

        $attachment = $this->createAttachment(
            id: 'att-null-size-1',
            size: null,
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->with($attachment)->willReturn(true);
        $acl->method('checkEntityEdit')->with($attachment)->willReturn(true);

        $entityManager = $this->createEntityManagerForUpload($attachment, $filePath);
        $entityManager->expects($this->never())->method('removeEntity');
        $entityManager->expects($this->never())->method('saveEntity');

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->method('isFile')->with($filePath)->willReturn(false);
        $fileManager->expects($this->never())->method('appendContents');

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->with($attachment)->willReturn(1024);

        $service = new UploadService(
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ServiceContainer::class),
            $acl,
            $entityManager,
            $fileManager,
            $detailsObtainer,
            $this->createMock(Checker::class),
        );

        $this->expectException(Error::class);
        $this->expectExceptionMessage('File size mismatch.');

        $service->uploadChunk('att-null-size-1', $this->encodeDataUrl('hello'));
    }

    public function testChunkWithExtraBase64DelimiterIsRejectedWithBadRequest(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->expects($this->never())->method('appendContents');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getTransactionManager');
        $entityManager->expects($this->never())->method('removeEntity');

        $service = new UploadService(
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ServiceContainer::class),
            $acl,
            $entityManager,
            $fileManager,
            $this->createMock(DetailsObtainer::class),
            $this->createMock(Checker::class),
        );

        $this->expectException(BadRequest::class);

        $service->uploadChunk('att-extra-b64-1', 'data:image/png;base64,SGVsbG8=;base64,GARBAGE');
    }
}
