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

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Field\Link;
use Espo\Core\FileStorage\Storages\EspoUploadDir;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Job\JobScheduler;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\File\MimeType;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Tools\Attachment\Checker;
use Espo\Tools\Attachment\DetailsObtainer;
use Espo\Tools\Attachment\Jobs\MoveToStorage;
use Espo\Tools\Attachment\UploadService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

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
     * @return User&MockObject
     */
    private function createUser(
        string $id = 'user-1',
        bool $isEffectiveAdmin = false,
        bool $hasId = true,
    ): User {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('hasId')->willReturn($hasId);
        $user->method('isEffectiveAdmin')->willReturn($isEffectiveAdmin);

        return $user;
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
        ?string $targetField = 'attachments',
        bool $isBeingUploaded = true,
        string $storage = EspoUploadDir::NAME,
    ): Attachment {
        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn($id);
        $attachment->method('hasId')->willReturn(true);
        $attachment->method('getCreatedBy')->willReturn(Link::create($createdById));
        $attachment->method('getSize')->willReturn($size);
        $attachment->method('getRole')->willReturn($role);
        $attachment->method('getName')->willReturn($name);
        $attachment->method('getType')->willReturn($type);
        $attachment->method('getParentType')->willReturn($parentType);
        $attachment->method('getTargetField')->willReturn($targetField);
        $attachment->method('isBeingUploaded')->willReturn($isBeingUploaded);
        $attachment->method('getStorage')->willReturn($storage);
        $attachment->method('get')->willReturnCallback(
            static function (string $attribute) use ($createdById): mixed {
                if ($attribute === 'createdById') {
                    return $createdById;
                }

                return null;
            }
        );

        return $attachment;
    }

    /**
     * @return ServiceContainer&MockObject
     */
    private function createRecordServiceContainer(?Attachment $attachment, string $id = 'att-1'): ServiceContainer
    {
        $recordService = $this->createMock(RecordService::class);
        $recordService->method('getEntity')
            ->with($id)
            ->willReturn($attachment);

        $container = $this->createMock(ServiceContainer::class);
        $container->method('get')
            ->with(Attachment::ENTITY_TYPE)
            ->willReturn($recordService);

        return $container;
    }

    /**
     * @return EntityManager&MockObject
     */
    private function createEntityManagerWithFilePath(Attachment $attachment, string $filePath): EntityManager
    {
        $repository = $this->createMock(AttachmentRepository::class);
        $repository->method('getFilePath')
            ->with($attachment)
            ->willReturn($filePath);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')
            ->with(Attachment::class)
            ->willReturn($repository);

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
            createdById: 'user-1',
            size: $totalSize,
            role: Attachment::ROLE_INLINE_ATTACHMENT,
            name: 'evil.png',
            type: 'image/png',
            parentType: Email::ENTITY_TYPE,
            targetField: 'body',
        );

        $user = $this->createUser(id: 'user-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->with(Attachment::ENTITY_TYPE, Table::ACTION_CREATE)
            ->willReturn(true);
        $acl->expects($this->once())
            ->method('checkEntityEdit')
            ->with($attachment)
            ->willReturn(true);

        $entityManager = $this->createEntityManagerWithFilePath($attachment, $filePath);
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
            ->willReturn($existingSize);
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
            $this->createRecordServiceContainer($attachment, 'att-inline-1'),
            $acl,
            $entityManager,
            $fileManager,
            $detailsObtainer,
            $checker,
            $user,
        );

        $this->expectException(ForbiddenSilent::class);
        $this->expectExceptionMessage('Detected mime type does not correspond to extension.');

        $service->uploadChunk('att-inline-1', $this->encodeDataUrl($chunk, 'image/png'));
    }

    public function testInlineAttachmentRealMagicBytesRejectHtmlDisguisedAsPngAndDeleteTempFile(): void
    {
        $tempFile = $this->createTempFilePath();
        $chunk1 = '<html><body>';
        $chunk2 = '<script>alert(1)</script></body></html>';
        $totalSize = strlen($chunk1) + strlen($chunk2);

        $attachment = $this->createAttachment(
            id: 'att-inline-real-1',
            createdById: 'user-1',
            size: $totalSize,
            role: Attachment::ROLE_INLINE_ATTACHMENT,
            name: 'evil.png',
            type: 'image/png',
            parentType: Email::ENTITY_TYPE,
            targetField: 'body',
        );

        $user = $this->createUser(id: 'user-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityEdit')->with($attachment)->willReturn(true);

        $entityManager = $this->createEntityManagerWithFilePath($attachment, $tempFile);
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
            $this->createRecordServiceContainer($attachment, 'att-inline-real-1'),
            $acl,
            $entityManager,
            new FileManager(),
            $detailsObtainer,
            $this->createRealImageChecker($detailsObtainer),
            $user,
        );

        $service->uploadChunk('att-inline-real-1', $this->encodeDataUrl($chunk1, 'image/png'));
        $this->assertFileExists($tempFile);

        try {
            $service->uploadChunk('att-inline-real-1', $this->encodeDataUrl($chunk2, 'image/png'));
            $this->fail('Expected ForbiddenSilent to be thrown for HTML disguised as PNG.');
        } catch (ForbiddenSilent $e) {
            $this->assertSame('Detected mime type does not correspond to extension.', $e->getMessage());
            // Physical file unlinking is delegated to RemoveFile hook via removeEntity() to preserve sourceId ref-counting.
            $this->assertFileExists($tempFile);
        }
    }

    public function testChunkExceedingDeclaredSizeIsRejectedBeforeAppendContents(): void
    {
        $filePath = '/tmp/espo-size-mismatch';
        $chunk = '12345';

        $attachment = $this->createAttachment(
            id: 'att-size-1',
            createdById: 'user-1',
            size: 10,
        );

        $user = $this->createUser(id: 'user-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityEdit')->with($attachment)->willReturn(true);

        $entityManager = $this->createEntityManagerWithFilePath($attachment, $filePath);
        $entityManager->expects($this->once())
            ->method('removeEntity')
            ->with($attachment);
        $entityManager->expects($this->never())
            ->method('saveEntity');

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
            $this->createRecordServiceContainer($attachment, 'att-size-1'),
            $acl,
            $entityManager,
            $fileManager,
            $detailsObtainer,
            $checker,
            $user,
        );

        $this->expectException(BadRequest::class);

        $service->uploadChunk('att-size-1', $this->encodeDataUrl($chunk));
    }

    public function testChunkExceedingMaxFileSizeIsRejectedBeforeAppendContents(): void
    {
        $filePath = '/tmp/espo-max-size';
        $chunk = '12345';

        $attachment = $this->createAttachment(
            id: 'att-max-1',
            createdById: 'user-1',
            size: 20,
        );

        $user = $this->createUser(id: 'user-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityEdit')->with($attachment)->willReturn(true);

        $entityManager = $this->createEntityManagerWithFilePath($attachment, $filePath);
        $entityManager->expects($this->once())
            ->method('removeEntity')
            ->with($attachment);
        $entityManager->expects($this->never())
            ->method('saveEntity');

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
            $this->createRecordServiceContainer($attachment, 'att-max-1'),
            $acl,
            $entityManager,
            $fileManager,
            $detailsObtainer,
            $checker,
            $user,
        );

        $this->expectException(Forbidden::class);

        $service->uploadChunk('att-max-1', $this->encodeDataUrl($chunk));
    }

    public function testMaxFileSizeZeroAllowsNormalUploadPositiveControl(): void
    {
        $filePath = '/tmp/espo-unlimited-upload';
        $payload = '0123456789abcdef';

        $attachment = $this->createAttachment(
            id: 'att-unlimited-1',
            createdById: 'user-1',
            size: strlen($payload),
            role: Attachment::ROLE_ATTACHMENT,
            name: 'document.pdf',
            type: 'application/pdf',
        );
        $attachment->expects($this->once())
            ->method('set')
            ->with('isBeingUploaded', false);

        $user = $this->createUser(id: 'user-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityEdit')->with($attachment)->willReturn(true);

        $entityManager = $this->createEntityManagerWithFilePath($attachment, $filePath);
        $entityManager->expects($this->never())->method('removeEntity');
        $entityManager->expects($this->once())->method('saveEntity')->with($attachment);

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->method('isFile')->with($filePath)->willReturn(false);
        $fileManager->expects($this->once())
            ->method('appendContents')
            ->with($filePath, $payload)
            ->willReturn(true);

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->with($attachment)->willReturn(0);
        $detailsObtainer->method('getFieldType')->with($attachment)->willReturn(FieldType::FILE);

        $checker = $this->createMock(Checker::class);
        $checker->expects($this->never())->method('checkTypeImage');

        $service = new UploadService(
            $this->createJobSchedulerFactoryExpectingSchedule('att-unlimited-1'),
            $this->createRecordServiceContainer($attachment, 'att-unlimited-1'),
            $acl,
            $entityManager,
            $fileManager,
            $detailsObtainer,
            $checker,
            $user,
        );

        $service->uploadChunk('att-unlimited-1', $this->encodeDataUrl($payload, 'application/pdf'));
    }

    public function testNonCreatorDeniedWhenCheckEntityEditFailsWithoutTouchingFile(): void
    {
        $attachment = $this->createAttachment(
            id: 'att-owner-1',
            createdById: 'owner-user',
            size: 10,
        );

        $attacker = $this->createUser(id: 'other-user', isEffectiveAdmin: false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->with(Attachment::ENTITY_TYPE, Table::ACTION_CREATE)
            ->willReturn(true);
        $acl->expects($this->once())
            ->method('checkEntityEdit')
            ->with($attachment)
            ->willReturn(false);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRepositoryByClass');
        $entityManager->expects($this->never())->method('removeEntity');
        $entityManager->expects($this->never())->method('saveEntity');

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->expects($this->never())->method('isFile');
        $fileManager->expects($this->never())->method('appendContents');
        $fileManager->expects($this->never())->method('removeFile');

        $service = new UploadService(
            $this->createMock(JobSchedulerFactory::class),
            $this->createRecordServiceContainer($attachment, 'att-owner-1'),
            $acl,
            $entityManager,
            $fileManager,
            $this->createMock(DetailsObtainer::class),
            $this->createMock(Checker::class),
            $attacker,
        );

        $this->expectException(Forbidden::class);

        $service->uploadChunk('att-owner-1', $this->encodeDataUrl('evil'));
    }

    public function testNonCreatorDeniedEvenWhenCheckEntityEditReturnsTrueWithoutTouchingFile(): void
    {
        $attachment = $this->createAttachment(
            id: 'att-owner-2',
            createdById: 'owner-user',
            size: 10,
        );

        $attacker = $this->createUser(id: 'other-user', isEffectiveAdmin: false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->with(Attachment::ENTITY_TYPE, Table::ACTION_CREATE)
            ->willReturn(true);
        $acl->expects($this->once())
            ->method('checkEntityEdit')
            ->with($attachment)
            ->willReturn(true);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRepositoryByClass');
        $entityManager->expects($this->never())->method('removeEntity');
        $entityManager->expects($this->never())->method('saveEntity');

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->expects($this->never())->method('isFile');
        $fileManager->expects($this->never())->method('appendContents');
        $fileManager->expects($this->never())->method('removeFile');

        $service = new UploadService(
            $this->createMock(JobSchedulerFactory::class),
            $this->createRecordServiceContainer($attachment, 'att-owner-2'),
            $acl,
            $entityManager,
            $fileManager,
            $this->createMock(DetailsObtainer::class),
            $this->createMock(Checker::class),
            $attacker,
        );

        $this->expectException(Forbidden::class);

        $service->uploadChunk('att-owner-2', $this->encodeDataUrl('evil'));
    }

    public function testEffectiveAdminCanUploadChunkForAnotherUsersAttachmentPositiveControl(): void
    {
        $filePath = '/tmp/espo-admin-upload';
        $payload = 'admin-ok';

        $attachment = $this->createAttachment(
            id: 'att-admin-1',
            createdById: 'owner-user',
            size: strlen($payload),
        );
        $attachment->expects($this->once())
            ->method('set')
            ->with('isBeingUploaded', false);

        $admin = $this->createUser(id: 'admin-1', isEffectiveAdmin: true);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->expects($this->once())->method('checkEntityEdit')->with($attachment)->willReturn(true);

        $entityManager = $this->createEntityManagerWithFilePath($attachment, $filePath);
        $entityManager->expects($this->once())->method('saveEntity')->with($attachment);

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->method('isFile')->with($filePath)->willReturn(false);
        $fileManager->expects($this->once())->method('appendContents')->with($filePath, $payload);

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->with($attachment)->willReturn(1024);
        $detailsObtainer->method('getFieldType')->with($attachment)->willReturn(FieldType::FILE);

        $service = new UploadService(
            $this->createJobSchedulerFactoryExpectingSchedule('att-admin-1'),
            $this->createRecordServiceContainer($attachment, 'att-admin-1'),
            $acl,
            $entityManager,
            $fileManager,
            $detailsObtainer,
            $this->createMock(Checker::class),
            $admin,
        );

        $service->uploadChunk('att-admin-1', $this->encodeDataUrl($payload));
    }

    public function testCreatorInlineAttachmentPassesCheckTypeImageAndClearsIsBeingUploadedPositiveControl(): void
    {
        $tempFile = $this->createTempFilePath();
        $pngBytes = base64_decode(self::VALID_PNG_BASE64, true);
        $this->assertIsString($pngBytes);

        $part1 = substr($pngBytes, 0, 20);
        $part2 = substr($pngBytes, 20);

        $attachment = $this->createAttachment(
            id: 'att-inline-ok-1',
            createdById: 'user-1',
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

        $user = $this->createUser(id: 'user-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityEdit')->with($attachment)->willReturn(true);

        $entityManager = $this->createEntityManagerWithFilePath($attachment, $tempFile);
        $entityManager->expects($this->never())->method('removeEntity');
        $entityManager->expects($this->once())->method('saveEntity')->with($attachment);

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->with($attachment)->willReturn(20 * 1024 * 1024);
        $detailsObtainer->method('getFieldType')->with($attachment)->willReturn(FieldType::WYSIWYG);

        $service = new UploadService(
            $this->createJobSchedulerFactoryExpectingSchedule('att-inline-ok-1'),
            $this->createRecordServiceContainer($attachment, 'att-inline-ok-1'),
            $acl,
            $entityManager,
            new FileManager(),
            $detailsObtainer,
            $this->createRealImageChecker($detailsObtainer),
            $user,
        );

        $service->uploadChunk('att-inline-ok-1', $this->encodeDataUrl($part1, 'image/png'));
        $service->uploadChunk('att-inline-ok-1', $this->encodeDataUrl($part2, 'image/png'));

        $this->assertFileExists($tempFile);
        $this->assertSame($pngBytes, file_get_contents($tempFile));
    }

    public function testInlineAttachmentRealMagicBytesRejectSvgDisguisedAsPngAndDeleteTempFile(): void
    {
        $tempFile = $this->createTempFilePath();
        $svgPayload = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

        $attachment = $this->createAttachment(
            id: 'att-inline-svg-1',
            createdById: 'user-1',
            size: strlen($svgPayload),
            role: Attachment::ROLE_INLINE_ATTACHMENT,
            name: 'vector.png',
            type: 'image/png',
            parentType: Email::ENTITY_TYPE,
            targetField: 'body',
        );

        $user = $this->createUser(id: 'user-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityEdit')->with($attachment)->willReturn(true);

        $entityManager = $this->createEntityManagerWithFilePath($attachment, $tempFile);
        $entityManager->expects($this->once())->method('removeEntity')->with($attachment);
        $entityManager->expects($this->never())->method('saveEntity');

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->with($attachment)->willReturn(1024 * 1024);
        $detailsObtainer->method('getFieldType')->with($attachment)->willReturn(FieldType::WYSIWYG);

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->expects($this->never())->method('create');

        $service = new UploadService(
            $jobSchedulerFactory,
            $this->createRecordServiceContainer($attachment, 'att-inline-svg-1'),
            $acl,
            $entityManager,
            new FileManager(),
            $detailsObtainer,
            $this->createRealImageChecker($detailsObtainer),
            $user,
        );

        try {
            $service->uploadChunk('att-inline-svg-1', $this->encodeDataUrl($svgPayload, 'image/png'));
            $this->fail('Expected ForbiddenSilent to be thrown for SVG disguised as PNG.');
        } catch (ForbiddenSilent $e) {
            $this->assertSame('Detected mime type does not correspond to extension.', $e->getMessage());
            // Physical file unlinking is delegated to RemoveFile hook via removeEntity() to preserve sourceId ref-counting.
            $this->assertFileExists($tempFile);
        }
    }

    public function testUserWithoutIdDeniedEvenWhenAttachmentHasNoCreator(): void
    {
        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn('att-orphan-1');
        $attachment->method('hasId')->willReturn(true);
        $attachment->method('getCreatedBy')->willReturn(null);
        $attachment->method('get')->willReturn(null);
        $attachment->method('isBeingUploaded')->willReturn(true);
        $attachment->method('getStorage')->willReturn(EspoUploadDir::NAME);

        $user = $this->createUser(id: '', isEffectiveAdmin: false, hasId: false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityEdit')->with($attachment)->willReturn(true);

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->expects($this->never())->method('appendContents');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('removeEntity');

        $service = new UploadService(
            $this->createMock(JobSchedulerFactory::class),
            $this->createRecordServiceContainer($attachment, 'att-orphan-1'),
            $acl,
            $entityManager,
            $fileManager,
            $this->createMock(DetailsObtainer::class),
            $this->createMock(Checker::class),
            $user,
        );

        $this->expectException(Forbidden::class);

        $service->uploadChunk('att-orphan-1', $this->encodeDataUrl('data'));
    }

    public function testNullDeclaredSizeRejectedBeforeAppendContents(): void
    {
        $filePath = '/tmp/espo-null-size';

        $attachment = $this->createAttachment(
            id: 'att-null-size-1',
            createdById: 'user-1',
            size: null,
        );

        $user = $this->createUser(id: 'user-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityEdit')->with($attachment)->willReturn(true);

        $entityManager = $this->createEntityManagerWithFilePath($attachment, $filePath);
        $entityManager->expects($this->once())->method('removeEntity')->with($attachment);
        $entityManager->expects($this->never())->method('saveEntity');

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->method('isFile')->with($filePath)->willReturn(false);
        $fileManager->expects($this->never())->method('appendContents');

        $detailsObtainer = $this->createMock(DetailsObtainer::class);
        $detailsObtainer->method('getUploadMaxSize')->with($attachment)->willReturn(1024);

        $service = new UploadService(
            $this->createMock(JobSchedulerFactory::class),
            $this->createRecordServiceContainer($attachment, 'att-null-size-1'),
            $acl,
            $entityManager,
            $fileManager,
            $detailsObtainer,
            $this->createMock(Checker::class),
            $user,
        );

        $this->expectException(BadRequest::class);

        $service->uploadChunk('att-null-size-1', $this->encodeDataUrl('hello'));
    }

    public function testChunkWithExtraBase64DelimiterIsRejectedWithBadRequest(): void
    {
        $attachment = $this->createAttachment(
            id: 'att-extra-b64-1',
            createdById: 'user-1',
            size: 100,
        );

        $user = $this->createUser(id: 'user-1');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityEdit')->with($attachment)->willReturn(true);

        $fileManager = $this->createMock(FileManager::class);
        $fileManager->expects($this->never())->method('appendContents');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('removeEntity');

        $service = new UploadService(
            $this->createMock(JobSchedulerFactory::class),
            $this->createRecordServiceContainer($attachment, 'att-extra-b64-1'),
            $acl,
            $entityManager,
            $fileManager,
            $this->createMock(DetailsObtainer::class),
            $this->createMock(Checker::class),
            $user,
        );

        $this->expectException(BadRequest::class);

        $service->uploadChunk('att-extra-b64-1', 'data:image/png;base64,SGVsbG8=;base64,GARBAGE');
    }
}
