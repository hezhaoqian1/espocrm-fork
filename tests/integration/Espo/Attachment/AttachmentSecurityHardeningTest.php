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

namespace tests\integration\Espo\Attachment;

use Espo\Core\Acl;
use Espo\Core\AclManager;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\FileStorage\Storages\EspoUploadDir;
use Espo\Core\HttpClient\Client;
use Espo\Core\HttpClient\ClientFactory;
use Espo\Core\Utils\Security\UrlCheck;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Import;
use Espo\Entities\Settings;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Document;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Tools\Attachment\AccessChecker;
use Espo\Tools\Attachment\FieldData;
use Espo\Tools\Attachment\Service as AttachmentService;
use Espo\Tools\Attachment\UploadService;
use Espo\Tools\Attachment\UploadUrlService;
use Espo\Tools\Pdf\Dompdf\ImageSourceProvider;
use GuzzleHttp\Psr7\Utils as Psr7Utils;
use Psr\Http\Message\ResponseInterface;
use Throwable;

class AttachmentSecurityHardeningTest extends \tests\integration\Core\BaseTestCase
{
    /** Valid 1x1 transparent PNG bytes. */
    private const string VALID_PNG_BASE64 =
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    public function testB1n2ChunkedInlineUploadAndCopyAndAccessCheckerAndUrlUploadHardening(): void
    {
        $em = $this->getEntityManager();
        $aclManager = $this->getContainer()->getByClass(AclManager::class);
        /** @var AttachmentRepository $attRepo */
        $attRepo = $em->getRepositoryByClass(Attachment::class);
        /** @var FileStorageManager $fileStorageManager */
        $fileStorageManager = $this->getContainer()->get('fileStorageManager');
        $validPngBytes = (string) base64_decode(self::VALID_PNG_BASE64, true);

        /** @var list<Attachment> $filesToUnlink */
        $filesToUnlink = [];

        try {
            // 1. DEFECT-4a: Chunked upload of ROLE_INLINE_ATTACHMENT must run finfo magic-byte check on last chunk.
            $uploadService = $this->getInjectableFactory()->create(UploadService::class);
            $fakePayload = '<html>not a png!</html>';
            $evilInline = $em->createEntity(Attachment::ENTITY_TYPE, [
                'name' => 'evil.png',
                'type' => 'image/png',
                'role' => Attachment::ROLE_INLINE_ATTACHMENT,
                'parentType' => Email::ENTITY_TYPE,
                'field' => 'body',
                'isBeingUploaded' => true,
                'size' => strlen($fakePayload),
            ]);
            $filesToUnlink[] = $evilInline;

            $chunkBlocked = false;
            try {
                $uploadService->uploadChunk(
                    $evilInline->getId(),
                    'data:image/png;base64,' . base64_encode($fakePayload)
                );
            } catch (Forbidden) {
                $chunkBlocked = true;
            }
            $this->assertTrue(
                $chunkBlocked,
                'B1n-2/DEFECT-4a: Chunked upload of non-PNG bytes with ROLE_INLINE_ATTACHMENT must throw Forbidden.'
            );
            $this->assertNull(
                $em->getEntityById(Attachment::ENTITY_TYPE, $evilInline->getId()),
                'B1n-2/DEFECT-4a: Rejected inline upload attachment must be removed.'
            );

            // Positive control: real PNG bytes via chunked upload with ROLE_INLINE_ATTACHMENT succeeds.
            $goodInline = $em->createEntity(Attachment::ENTITY_TYPE, [
                'name' => 'good.png',
                'type' => 'image/png',
                'role' => Attachment::ROLE_INLINE_ATTACHMENT,
                'parentType' => Email::ENTITY_TYPE,
                'field' => 'body',
                'isBeingUploaded' => true,
                'size' => strlen($validPngBytes),
            ]);
            $filesToUnlink[] = $goodInline;
            $uploadService->uploadChunk(
                $goodInline->getId(),
                'data:image/png;base64,' . base64_encode($validPngBytes)
            );
            $goodInlineReloaded = $em->getEntityById(Attachment::ENTITY_TYPE, $goodInline->getId());
            $this->assertNotNull($goodInlineReloaded);
            $this->assertFalse($goodInlineReloaded->isBeingUploaded());

            // 2. DEFECT-4b(i): AttachmentRepository::getCopiedAttachment() must preserve non-default storage & storageFilePath
            //    and default null legacy storage to EspoUploadDir.
            $customStorageAtt = $attRepo->getNew();
            $customStorageAtt->set([
                'name' => 'archived.txt',
                'type' => 'text/plain',
                'role' => Attachment::ROLE_ATTACHMENT,
                'size' => 11,
                'storage' => 'CustomArchiveStorage',
                'storageFilePath' => 'archive/2026/archived.txt',
            ]);
            $em->saveEntity($customStorageAtt);

            $copiedStorageAtt = $attRepo->getCopiedAttachment($customStorageAtt);
            $this->assertSame('CustomArchiveStorage', $copiedStorageAtt->getStorage());
            $this->assertSame('archive/2026/archived.txt', $copiedStorageAtt->get('storageFilePath'));

            $legacyNullStorageAtt = $attRepo->getNew();
            $legacyNullStorageAtt->set([
                'id' => 'legacy01',
                'name' => 'legacy.txt',
                'type' => 'text/plain',
                'role' => Attachment::ROLE_ATTACHMENT,
                'storage' => null,
            ]);
            $builtLegacyCopy = $attRepo->buildCopiedAttachment($legacyNullStorageAtt);
            $this->assertSame(EspoUploadDir::NAME, $builtLegacyCopy->getStorage());

            // 3. DEFECT-4b(ii): Tools\Attachment\Service::copy() must enforce ACTION_CREATE, isBeingUploaded,
            //    exists(), target field type & magic bytes, dual parentType/relatedType mutual exclusion,
            //    and zero-copy remote storage (0 bytes downloaded for non-image copy & invalid extension).
            $pdfAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
                'name' => 'report.pdf',
                'type' => 'application/pdf',
                'role' => Attachment::ROLE_ATTACHMENT,
                'relatedType' => Document::ENTITY_TYPE,
                'field' => 'file',
                'size' => 15,
            ]);
            $fileStorageManager->putContents($pdfAtt, '%PDF-1.4 fake!!');
            $filesToUnlink[] = $pdfAtt;

            $beforeCount = $em->getRDBRepository(Attachment::ENTITY_TYPE)
                ->where(['sourceId' => $pdfAtt->getId()])
                ->count();

            $attachmentService = $this->getInjectableFactory()->create(AttachmentService::class);
            $copyPdfToImageBlocked = false;
            try {
                $attachmentService->copy(
                    $pdfAtt->getId(),
                    new FieldData('avatar', null, User::ENTITY_TYPE)
                );
            } catch (Forbidden) {
                $copyPdfToImageBlocked = true;
            }
            $this->assertTrue(
                $copyPdfToImageBlocked,
                'B1n-2/DEFECT-4b: Copying application/pdf attachment into IMAGE field User.avatar must throw Forbidden.'
            );
            $afterCount = $em->getRDBRepository(Attachment::ENTITY_TYPE)
                ->where(['sourceId' => $pdfAtt->getId()])
                ->count();
            $this->assertSame($beforeCount, $afterCount);

            // Copy with fake PNG bytes named spoof.png into IMAGE field must fail finfo magic-byte check.
            $spoofAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
                'name' => 'spoof.png',
                'type' => 'image/png',
                'role' => Attachment::ROLE_ATTACHMENT,
                'relatedType' => Document::ENTITY_TYPE,
                'field' => 'file',
                'size' => strlen($fakePayload),
            ]);
            $fileStorageManager->putContents($spoofAtt, $fakePayload);
            $filesToUnlink[] = $spoofAtt;

            $copySpoofBlocked = false;
            try {
                $attachmentService->copy(
                    $spoofAtt->getId(),
                    new FieldData('avatar', null, User::ENTITY_TYPE)
                );
            } catch (Forbidden) {
                $copySpoofBlocked = true;
            }
            $this->assertTrue($copySpoofBlocked);

            // R1 BLOCKER 1: Remote storage (isLocal() === false) must NEVER stream/download non-image files
            // or non-image extensions targeting IMAGE fields, and must stream-validate remote spoofed PNGs.
            $remoteZeroIoStorage = $this->createMock(FileStorageManager::class);
            $remoteZeroIoStorage->method('exists')->willReturn(true);
            $remoteZeroIoStorage->method('getSize')->willReturn(15);
            $remoteZeroIoStorage->method('isLocal')->willReturn(false);
            $remoteZeroIoStorage->expects($this->never())->method('getStream');
            $remoteZeroIoStorage->expects($this->never())->method('getLocalFilePath');
            $remoteZeroIoStorage->expects($this->never())->method('getContents');

            $remoteZeroIoService = $this->getInjectableFactory()->createWithBinding(
                AttachmentService::class,
                BindingContainerBuilder::create()
                    ->bindInstance(FileStorageManager::class, $remoteZeroIoStorage)
                    ->build()
            );
            // Non-image copy (Document.file) succeeds with 0 remote downloads.
            $remoteDocCopy = $remoteZeroIoService->copy(
                $pdfAtt->getId(),
                new FieldData('file', null, Document::ENTITY_TYPE)
            );
            $this->assertSame(Document::ENTITY_TYPE, $remoteDocCopy->getRelatedType());
            // Non-image (.pdf) to User.avatar rejected BEFORE any remote stream/download.
            $remotePdfToAvatarBlocked = false;
            try {
                $remoteZeroIoService->copy(
                    $pdfAtt->getId(),
                    new FieldData('avatar', null, User::ENTITY_TYPE)
                );
            } catch (Forbidden) {
                $remotePdfToAvatarBlocked = true;
            }
            $this->assertTrue(
                $remotePdfToAvatarBlocked,
                'B1n-2/R1-BLOCKER-1: Remote .pdf copy into IMAGE field must fail before any remote I/O.'
            );

            // Remote spoofed PNG into User.avatar uses chunked getStream() (not getLocalFilePath/getContents) and rejects.
            $remoteSpoofStorage = $this->createMock(FileStorageManager::class);
            $remoteSpoofStorage->method('exists')->willReturn(true);
            $remoteSpoofStorage->method('getSize')->willReturn(strlen($fakePayload));
            $remoteSpoofStorage->method('isLocal')->willReturn(false);
            $remoteSpoofStorage->expects($this->once())
                ->method('getStream')
                ->willReturn(Psr7Utils::streamFor($fakePayload));
            $remoteSpoofStorage->expects($this->never())->method('getLocalFilePath');
            $remoteSpoofStorage->expects($this->never())->method('getContents');

            $remoteSpoofService = $this->getInjectableFactory()->createWithBinding(
                AttachmentService::class,
                BindingContainerBuilder::create()
                    ->bindInstance(FileStorageManager::class, $remoteSpoofStorage)
                    ->build()
            );
            $remoteSpoofBlocked = false;
            try {
                $remoteSpoofService->copy(
                    $spoofAtt->getId(),
                    new FieldData('avatar', null, User::ENTITY_TYPE)
                );
            } catch (Forbidden) {
                $remoteSpoofBlocked = true;
            }
            $this->assertTrue(
                $remoteSpoofBlocked,
                'B1n-2/R1-BLOCKER-1: Remote spoofed PNG into IMAGE field must be rejected via streaming finfo check.'
            );

            // Missing backing file -> NotFound; isBeingUploaded -> Forbidden.
            $missingFileStorage = $this->createMock(FileStorageManager::class);
            $missingFileStorage->method('exists')->willReturn(false);
            $missingFileService = $this->getInjectableFactory()->createWithBinding(
                AttachmentService::class,
                BindingContainerBuilder::create()
                    ->bindInstance(FileStorageManager::class, $missingFileStorage)
                    ->build()
            );
            $missingThrewNotFound = false;
            try {
                $missingFileService->copy($pdfAtt->getId(), new FieldData('file', null, Document::ENTITY_TYPE));
            } catch (NotFound) {
                $missingThrewNotFound = true;
            }
            $this->assertTrue($missingThrewNotFound);

            $uploadingAtt = $em->createEntity(Attachment::ENTITY_TYPE, [
                'name' => 'uploading.pdf',
                'type' => 'application/pdf',
                'role' => Attachment::ROLE_ATTACHMENT,
                'relatedType' => Document::ENTITY_TYPE,
                'field' => 'file',
                'isBeingUploaded' => true,
                'size' => 10,
            ]);
            $uploadingCopyBlocked = false;
            try {
                $attachmentService->copy($uploadingAtt->getId(), new FieldData('file', null, Document::ENTITY_TYPE));
            } catch (Forbidden) {
                $uploadingCopyBlocked = true;
            }
            $this->assertTrue($uploadingCopyBlocked);

            // User whose Acl denies Attachment ACTION_CREATE must be denied copy() even for a valid PDF.
            $noAttachmentCreateAcl = $this->createMock(Acl::class);
            $noAttachmentCreateAcl->method('checkScope')->willReturnCallback(
                static fn (string $scope, ?string $action = null): bool =>
                    !($scope === Attachment::ENTITY_TYPE && $action === \Espo\Core\Acl\Table::ACTION_CREATE)
            );
            $noAttachmentCreateAcl->method('tryCheck')->willReturn(true);
            $noAttachmentCreateAcl->method('checkField')->willReturn(true);
            $noAttachmentCreateAcl->method('checkAdmin')->willReturn(false);

            $noCreateService = $this->getInjectableFactory()->createWithBinding(
                AttachmentService::class,
                BindingContainerBuilder::create()
                    ->bindInstance(Acl::class, $noAttachmentCreateAcl)
                    ->build()
            );
            $noCreateBlocked = false;
            try {
                $noCreateService->copy($pdfAtt->getId(), new FieldData('file', null, Document::ENTITY_TYPE));
            } catch (Forbidden) {
                $noCreateBlocked = true;
            }
            $this->assertTrue(
                $noCreateBlocked,
                'B1n-2/DEFECT-4b: copy() must enforce Attachment ACTION_CREATE scope permission.'
            );

            // Positive control: copying valid PNG into User.avatar succeeds (and dual parentType+relatedType clears relatedType).
            $copiedPng = $attachmentService->copy(
                $goodInline->getId(),
                new FieldData('avatar', null, User::ENTITY_TYPE)
            );
            $this->assertSame(User::ENTITY_TYPE, $copiedPng->getRelatedType());
            $this->assertNull($copiedPng->getParentType());
            $this->assertSame('avatar', $copiedPng->getTargetField());
            $this->assertSame(strlen($validPngBytes), $copiedPng->getSize());

            // 4. DEFECT-4c + R1 BLOCKER 2: AccessChecker must use $acl->checkAdmin() and tryCheck()
            //    so scoped admins, non-admins, Import.file, and unimplemented scopes all throw 403 Forbidden (never 500 NotImplemented).
            $adminUser = $this->createUser(['userName' => 'b1n2_scoped_admin', 'type' => User::TYPE_ADMIN]);
            $scopedAdmin = $em->getEntityById(User::ENTITY_TYPE, $adminUser->getId());
            $scopedAdmin->setScopes(['Account']);

            $scopedAccessChecker = $this->getInjectableFactory()->createWithBinding(
                AccessChecker::class,
                BindingContainerBuilder::create()
                    ->bindInstance(User::class, $scopedAdmin)
                    ->bindInstance(Acl::class, $aclManager->createUserAcl($scopedAdmin))
                    ->build()
            );

            foreach ([
                [new FieldData('companyLogo', null, Settings::ENTITY_TYPE), Attachment::ROLE_ATTACHMENT],
                [new FieldData('body', 'TemplateManager', null), Attachment::ROLE_INLINE_ATTACHMENT],
                [new FieldData('body', 'TemplateManager', null), Attachment::ROLE_ATTACHMENT],
                [new FieldData('file', null, Import::ENTITY_TYPE), Attachment::ROLE_ATTACHMENT],
            ] as [$fd, $role]) {
                $blocked = false;
                try {
                    $scopedAccessChecker->check($fd, $role);
                } catch (Forbidden) {
                    $blocked = true;
                }
                $this->assertTrue($blocked);
            }

            // Full admin: passes Settings & TemplateManager inline, but gets clean 403 Forbidden (not 500 NotImplemented)
            // on Import.file and TemplateManager with ROLE_ATTACHMENT.
            $fullAdmin = $em->getEntityById(User::ENTITY_TYPE, $adminUser->getId());
            $fullAccessChecker = $this->getInjectableFactory()->createWithBinding(
                AccessChecker::class,
                BindingContainerBuilder::create()
                    ->bindInstance(User::class, $fullAdmin)
                    ->bindInstance(Acl::class, $aclManager->createUserAcl($fullAdmin))
                    ->build()
            );
            $fullAccessChecker->check(new FieldData('companyLogo', null, Settings::ENTITY_TYPE));
            $fullAccessChecker->check(
                new FieldData('body', 'TemplateManager', null),
                Attachment::ROLE_INLINE_ATTACHMENT
            );

            foreach ([
                [new FieldData('file', null, Import::ENTITY_TYPE), Attachment::ROLE_ATTACHMENT],
                [new FieldData('body', 'TemplateManager', null), Attachment::ROLE_ATTACHMENT],
            ] as [$fd, $role]) {
                $adminDenied = false;
                try {
                    $fullAccessChecker->check($fd, $role);
                } catch (Forbidden) {
                    $adminDenied = true;
                }
                $this->assertTrue(
                    $adminDenied,
                    'B1n-2/R1-BLOCKER-2: Import.file & non-inline TemplateManager must throw Forbidden (not NotImplemented).'
                );
            }

            // 5. DEFECT-4d + R1 BLOCKER 3: UploadUrlService::uploadImage() must enforce Attachment ACTION_CREATE
            //    AND AccessChecker::check() BEFORE UrlCheck::isUrlAndNotInternal() (no pre-ACL DNS/HTTP),
            //    and validate magic bytes + target field accept list while preserving CDN & extensionless URLs.
            $makeUrlService = function (
                string $contentType,
                string $bodyBytes,
                ?User $actingUser = null,
                bool $expectNoNetwork = false,
                ?Acl $customAcl = null,
            ) use ($aclManager): UploadUrlService {
                $urlCheckMock = $this->createMock(UrlCheck::class);
                $clientMock = $this->createMock(Client::class);
                $clientFactoryMock = $this->createMock(ClientFactory::class);

                if ($expectNoNetwork) {
                    $urlCheckMock->expects($this->never())->method('isUrlAndNotInternal');
                    $clientMock->expects($this->never())->method('send');
                    $clientFactoryMock->expects($this->never())->method('create');
                } else {
                    $urlCheckMock->method('isUrlAndNotInternal')->willReturn(true);
                    $responseMock = $this->createMock(ResponseInterface::class);
                    $responseMock->method('getHeader')
                        ->willReturnCallback(static fn (string $h): array => strtolower($h) === 'content-type' ? [$contentType] : []);
                    $responseMock->method('getBody')->willReturn(Psr7Utils::streamFor($bodyBytes));
                    $clientMock->method('send')->willReturn($responseMock);
                    $clientFactoryMock->method('create')->willReturn($clientMock);
                }

                $builder = BindingContainerBuilder::create()
                    ->bindInstance(UrlCheck::class, $urlCheckMock)
                    ->bindInstance(ClientFactory::class, $clientFactoryMock);

                if ($customAcl !== null) {
                    $builder->bindInstance(Acl::class, $customAcl);
                } else if ($actingUser !== null) {
                    $builder
                        ->bindInstance(User::class, $actingUser)
                        ->bindInstance(Acl::class, $aclManager->createUserAcl($actingUser));
                }

                return $this->getInjectableFactory()->createWithBinding(
                    UploadUrlService::class,
                    $builder->build()
                );
            };

            // 5a. Spoofed HTML bytes with Content-Type: image/png must throw Forbidden.
            $spoofUrlBlocked = false;
            try {
                $makeUrlService('image/png', $fakePayload)->uploadImage(
                    'https://example.test/fake.png?w=400',
                    new FieldData('avatar', null, User::ENTITY_TYPE)
                );
            } catch (Forbidden) {
                $spoofUrlBlocked = true;
            }
            $this->assertTrue($spoofUrlBlocked);

            // 5b. Acl denying Attachment ACTION_CREATE must be denied BEFORE UrlCheck & HTTP client.
            $noCreateUrlBlocked = false;
            try {
                $makeUrlService(
                    'image/png',
                    $validPngBytes,
                    expectNoNetwork: true,
                    customAcl: $noAttachmentCreateAcl
                )->uploadImage(
                    'https://example.test/ok.png',
                    new FieldData('file', null, Document::ENTITY_TYPE)
                );
            } catch (Forbidden) {
                $noCreateUrlBlocked = true;
            }
            $this->assertTrue($noCreateUrlBlocked);

            // 5c. R1 BLOCKER 3: User with Attachment ACTION_CREATE but denied by AccessChecker (Settings.companyLogo)
            //     must be denied BEFORE UrlCheck::isUrlAndNotInternal() (zero pre-ACL DNS lookup).
            $preAclDnsBlocked = false;
            try {
                $makeUrlService('image/png', $validPngBytes, $scopedAdmin, expectNoNetwork: true)->uploadImage(
                    'https://internal-probe.example.test/logo.png',
                    new FieldData('companyLogo', null, Settings::ENTITY_TYPE)
                );
            } catch (Forbidden) {
                $preAclDnsBlocked = true;
            }
            $this->assertTrue(
                $preAclDnsBlocked,
                'B1n-2/R1-BLOCKER-3: AccessChecker denial must occur BEFORE UrlCheck DNS resolution.'
            );

            // 5d. Target field accept-list enforcement: PNG into Document.file (accept=[.pdf,...]) must throw Forbidden.
            $acceptBlocked = false;
            try {
                $makeUrlService('image/png', $validPngBytes)->uploadImage(
                    'https://example.test/pic.png?w=400',
                    new FieldData('file', null, Document::ENTITY_TYPE)
                );
            } catch (Forbidden) {
                $acceptBlocked = true;
            }
            $this->assertTrue($acceptBlocked);

            // 5e. Positive controls: query-string URL, extensionless URL, CDN format-converted URL (uppercase Content-Type),
            //     and >255-char presigned CDN URL must persist clean normalized filenames so Service::copy() into
            //     FieldType::IMAGE and Dompdf\ImageSourceProvider::get() both succeed (AUDIT-F4).
            $okQueryUrlAtt = $makeUrlService('image/png', $validPngBytes)->uploadImage(
                'https://example.test/pic.png?w=400',
                new FieldData('avatar', null, User::ENTITY_TYPE)
            );
            $filesToUnlink[] = $okQueryUrlAtt;
            $this->assertSame('pic.png', $okQueryUrlAtt->getName());

            $okExtlessUrlAtt = $makeUrlService('image/png', $validPngBytes)->uploadImage(
                'https://example.test/avatar/42',
                new FieldData('avatar', null, User::ENTITY_TYPE)
            );
            $filesToUnlink[] = $okExtlessUrlAtt;
            $this->assertSame('42.png', $okExtlessUrlAtt->getName());

            $okCdnUrlAtt = $makeUrlService('IMAGE/PNG; charset=binary', $validPngBytes)->uploadImage(
                'https://cdn.example.test/photo.jpg?format=png',
                new FieldData('avatar', null, User::ENTITY_TYPE)
            );
            $filesToUnlink[] = $okCdnUrlAtt;
            $this->assertSame('photo.png', $okCdnUrlAtt->getName());
            $this->assertSame('image/png', $okCdnUrlAtt->getType());

            $longSignedUrl = 'https://cdn.example.test/assets/' . str_repeat('a', 260) . '.png?X-Amz-Signature=' . str_repeat('f', 64);
            $okLongUrlAtt = $makeUrlService('image/png', $validPngBytes)->uploadImage(
                $longSignedUrl,
                new FieldData('avatar', null, User::ENTITY_TYPE)
            );
            $filesToUnlink[] = $okLongUrlAtt;
            $this->assertLessThanOrEqual(255, strlen((string) $okLongUrlAtt->getName()));
            $this->assertStringEndsWith('.png', (string) $okLongUrlAtt->getName());

            // AUDIT-F4: Copying URL-uploaded images into FieldType::IMAGE and rendering them in Dompdf PDFs MUST succeed.
            $copyService = $this->getInjectableFactory()->create(AttachmentService::class);
            $imageSourceProvider = $this->getInjectableFactory()->create(ImageSourceProvider::class);

            foreach ([$okQueryUrlAtt, $okExtlessUrlAtt, $okCdnUrlAtt, $okLongUrlAtt] as $uploadedImg) {
                $copiedImg = $copyService->copy(
                    $uploadedImg->getId(),
                    new FieldData('avatar', null, User::ENTITY_TYPE)
                );
                $filesToUnlink[] = $copiedImg;
                $this->assertSame('image/png', $copiedImg->getType());

                $dataUri = $imageSourceProvider->get($uploadedImg->getId(), false);
                $this->assertNotNull(
                    $dataUri,
                    'AUDIT-F4: Dompdf ImageSourceProvider::get() must not silently drop URL-uploaded image: ' . $uploadedImg->getName()
                );
                $this->assertStringStartsWith('data:image/png;base64,', $dataUri);
            }
        } finally {
            foreach ($filesToUnlink as $att) {
                try {
                    if ($fileStorageManager->exists($att)) {
                        $fileStorageManager->unlink($att);
                    }
                } catch (Throwable) {}
            }
        }
    }
}
