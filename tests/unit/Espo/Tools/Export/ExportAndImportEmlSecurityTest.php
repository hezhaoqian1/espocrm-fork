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

namespace tests\unit\Espo\Tools\Export;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\Link;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Mail\Importer;
use Espo\Core\Mail\Importer\DuplicateFinder;
use Espo\Core\Mail\Parsers\MailMimeParser;
use Espo\Core\ORM\Defs\AttributeParam;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\File\Exceptions\FileError;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Export as ExportEntity;
use Espo\Entities\User;
use Espo\ORM\Collection as OrmCollection;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Email\Api\PostImportEml;
use Espo\Tools\Email\ImportEmlService;
use Espo\Tools\Export\AdditionalFieldsLoaderFactory;
use Espo\Tools\Export\Api\PostProcess;
use Espo\Tools\Export\Export;
use Espo\Tools\Export\Factory as ExportFactory;
use Espo\Tools\Export\Jobs\Process as ExportJobProcess;
use Espo\Tools\Export\Params;
use Espo\Tools\Export\Processor;
use Espo\Tools\Export\Processor\Params as ProcessorParams;
use Espo\Tools\Export\ProcessorFactory;
use Espo\Tools\Export\ProcessorParamsHandlerFactory;
use Espo\Tools\Export\Result;
use Espo\Tools\Export\Service as ExportService;
use Espo\Tools\Export\ServiceParams;
use Espo\Tools\Export\ServiceResult;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

class ExportAndImportEmlSecurityTest extends TestCase
{
    // -------------------------------------------------------------------------
    // 1. PostImportEml security & input validation tests
    // -------------------------------------------------------------------------

    public function testPostImportEmlRejectsPortalUser(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(true);
        $user->method('getId')->willReturn('portal-user-1');

        $service = $this->createMock(ImportEmlService::class);
        $service->expects($this->never())->method('import');

        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('getRDBRepositoryByClass');

        $fileStorage = $this->createMock(FileStorageManager::class);

        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn((object) ['fileId' => 'att-1']);

        $action = new PostImportEml($acl, $user, $service, $em, $fileStorage);

        $this->expectException(Forbidden::class);

        $action->process($request);
    }

    public function testPostImportEmlRejectsEmptyAndWhitespaceFileId(): void
    {
        foreach (['', '   ', "\t\n"] as $badFileId) {
            $acl = $this->createMock(Acl::class);
            $acl->method('checkScope')->willReturn(true);

            $user = $this->createMock(User::class);
            $user->method('isPortal')->willReturn(false);

            $service = $this->createMock(ImportEmlService::class);
            $service->expects($this->never())->method('import');

            $em = $this->createMock(EntityManager::class);
            $em->expects($this->never())->method('getRDBRepositoryByClass');

            $fileStorage = $this->createMock(FileStorageManager::class);

            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn((object) ['fileId' => $badFileId]);

            $action = new PostImportEml($acl, $user, $service, $em, $fileStorage);

            try {
                $action->process($request);
                $this->fail("Expected BadRequest for fileId: " . json_encode($badFileId));
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testPostImportEmlRejectsAttachmentBeingUploaded(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(false);
        $user->method('getId')->willReturn('user-1');

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $attachment->method('getRelatedType')->willReturn('ImportEml');
        $attachment->method('isBeingUploaded')->willReturn(true);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getById')->with('att-uploading')->willReturn($attachment);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($repo);

        $service = $this->createMock(ImportEmlService::class);
        $service->expects($this->never())->method('import');

        $fileStorage = $this->createMock(FileStorageManager::class);
        $fileStorage->expects($this->never())->method('exists');

        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn((object) ['fileId' => 'att-uploading']);

        $action = new PostImportEml($acl, $user, $service, $em, $fileStorage);

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Attachment is being uploaded.');

        $action->process($request);
    }

    public function testPostImportEmlRejectsMissingFileInStorageWithNotFound(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(false);
        $user->method('getId')->willReturn('user-1');

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $attachment->method('getRelatedType')->willReturn('ImportEml');
        $attachment->method('isBeingUploaded')->willReturn(false);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getById')->with('att-missing')->willReturn($attachment);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($repo);

        $fileStorage = $this->createMock(FileStorageManager::class);
        $fileStorage->expects($this->once())->method('exists')->with($attachment)->willReturn(false);

        $service = $this->createMock(ImportEmlService::class);
        $service->expects($this->never())->method('import');

        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn((object) ['fileId' => 'att-missing']);

        $action = new PostImportEml($acl, $user, $service, $em, $fileStorage);

        $this->expectException(NotFound::class);

        $action->process($request);
    }

    public function testPostImportEmlAllowsValidNonPortalImport(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);

        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(false);
        $user->method('getId')->willReturn('user-1');

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $attachment->method('getRelatedType')->willReturn('ImportEml');
        $attachment->method('isBeingUploaded')->willReturn(false);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('getById')->with('att-ok')->willReturn($attachment);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($repo);

        $fileStorage = $this->createMock(FileStorageManager::class);
        $fileStorage->expects($this->once())->method('exists')->with($attachment)->willReturn(true);

        $email = $this->createMock(Email::class);
        $email->method('getId')->willReturn('email-123');

        $service = $this->createMock(ImportEmlService::class);
        $service->expects($this->once())
            ->method('import')
            ->with($attachment, 'user-1')
            ->willReturn($email);

        $request = $this->createMock(Request::class);
        $request->method('getParsedBody')->willReturn((object) ['fileId' => 'att-ok']);

        $action = new PostImportEml($acl, $user, $service, $em, $fileStorage);
        $response = $action->process($request);

        $this->assertSame('{"id":"email-123"}', (string) $response->getBody());
    }

    // -------------------------------------------------------------------------
    // 2. ImportEmlService duplicate ID/link ACL disclosure & missing-file tests
    // -------------------------------------------------------------------------

    public function testImportEmlDuplicateWithoutReadAccessDoesNotLeakIdOrLink(): void
    {
        $service = $this->createImportEmlServiceWithDuplicate(
            duplicateId: 'secret-email-999',
            currentUserId: 'user-1',
            currentUserCanRead: false,
        );

        $attachment = $this->createMock(Attachment::class);

        try {
            $service->import($attachment, 'user-1');
            $this->fail('Expected Conflict exception.');
        } catch (Conflict $e) {
            $this->assertSame('Email is already imported.', $e->getMessage());
            $this->assertNull($e->getBody(), 'Conflict body must not leak duplicate ID or link when unreadable.');
        }
    }

    public function testImportEmlDuplicateWithReadAccessPreservesIdAndLinkBody(): void
    {
        $service = $this->createImportEmlServiceWithDuplicate(
            duplicateId: 'readable-email-42',
            currentUserId: 'user-1',
            currentUserCanRead: true,
        );

        $attachment = $this->createMock(Attachment::class);

        try {
            $service->import($attachment, 'user-1');
            $this->fail('Expected Conflict exception.');
        } catch (Conflict $e) {
            $this->assertSame('Email is already imported.', $e->getMessage());
            $body = $e->getBody();
            $this->assertNotNull($body);
            $decoded = json_decode($body, true);
            $this->assertSame('alreadyImported', $decoded['messageTranslation']['label'] ?? null);
            $this->assertSame('readable-email-42', $decoded['messageTranslation']['data']['id'] ?? null);
            $this->assertSame('#Email/view/readable-email-42', $decoded['messageTranslation']['data']['link'] ?? null);
        }
    }

    public function testImportEmlDuplicateChecksExplicitDifferentTargetUserIdAcl(): void
    {
        $targetUser = $this->createMock(User::class);
        $targetUser->method('getId')->willReturn('target-user-2');
        $targetUser->method('isActive')->willReturn(true);
        $targetUser->method('isPortal')->willReturn(false);

        $targetAclManager = $this->createMock(AclManager::class);
        $targetAclManager->expects($this->once())
            ->method('checkEntityRead')
            ->with($targetUser, $this->isInstanceOf(Email::class))
            ->willReturn(false);

        $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclManagerProvider->expects($this->once())
            ->method('get')
            ->with($targetUser)
            ->willReturn($targetAclManager);

        $service = $this->createImportEmlServiceWithDuplicate(
            duplicateId: 'secret-email-777',
            currentUserId: 'admin-user-1',
            currentUserCanRead: true,
            targetUser: $targetUser,
            userAclManagerProvider: $userAclManagerProvider,
        );

        $attachment = $this->createMock(Attachment::class);

        try {
            $service->import($attachment, 'target-user-2');
            $this->fail('Expected Conflict exception.');
        } catch (Conflict $e) {
            $this->assertSame('Email is already imported.', $e->getMessage());
            $this->assertNull($e->getBody(), 'Conflict body must respect explicit target userId ACL.');
        }
    }

    public function testImportEmlDuplicateDoesNotLeakBodyForInactiveOrPortalTargetUser(): void
    {
        foreach ([
            'inactive' => ['isActive' => false, 'isPortal' => false],
            'portal' => ['isActive' => true, 'isPortal' => true],
        ] as $case => $flags) {
            $targetUser = $this->createMock(User::class);
            $targetUser->method('getId')->willReturn('target-' . $case);
            $targetUser->method('isActive')->willReturn($flags['isActive']);
            $targetUser->method('isPortal')->willReturn($flags['isPortal']);

            $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
            $userAclManagerProvider->expects($this->never())->method('get');

            $service = $this->createImportEmlServiceWithDuplicate(
                duplicateId: 'secret-email-' . $case,
                currentUserId: 'admin-user-1',
                currentUserCanRead: true,
                targetUser: $targetUser,
                userAclManagerProvider: $userAclManagerProvider,
            );

            $attachment = $this->createMock(Attachment::class);

            try {
                $service->import($attachment, 'target-' . $case);
                $this->fail("Expected Conflict exception for $case target user.");
            } catch (Conflict $e) {
                $this->assertSame('Email is already imported.', $e->getMessage());
                $this->assertNull($e->getBody(), "Conflict body must not leak for $case target user.");
            }
        }
    }

    public function testImportEmlDuplicateHandlesAclNotAvailableWithoutLeaking(): void
    {
        $targetUser = $this->createMock(User::class);
        $targetUser->method('getId')->willReturn('portal-no-portal');
        $targetUser->method('isActive')->willReturn(true);
        $targetUser->method('isPortal')->willReturn(false);

        $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclManagerProvider->expects($this->once())
            ->method('get')
            ->with($targetUser)
            ->willThrowException(new NotAvailable('No portal'));

        $service = $this->createImportEmlServiceWithDuplicate(
            duplicateId: 'secret-email-888',
            currentUserId: 'admin-user-1',
            currentUserCanRead: true,
            targetUser: $targetUser,
            userAclManagerProvider: $userAclManagerProvider,
        );

        $attachment = $this->createMock(Attachment::class);

        try {
            $service->import($attachment, 'portal-no-portal');
            $this->fail('Expected Conflict exception.');
        } catch (Conflict $e) {
            $this->assertNull($e->getBody());
        }
    }

    public function testImportEmlDuplicateWithNullUserIdUsesCurrentUserAcl(): void
    {
        $service = $this->createImportEmlServiceWithDuplicate(
            duplicateId: 'secret-email-null-user',
            currentUserId: 'user-1',
            currentUserCanRead: false,
        );

        $attachment = $this->createMock(Attachment::class);

        try {
            $service->import($attachment, null);
            $this->fail('Expected Conflict exception.');
        } catch (Conflict $e) {
            $this->assertSame('Email is already imported.', $e->getMessage());
            $this->assertNull($e->getBody());
        }
    }

    public function testImportEmlMissingFileInStorageThrowsNotFound(): void
    {
        $importer = $this->createMock(Importer::class);
        $duplicateFinder = $this->createMock(DuplicateFinder::class);
        $em = $this->createMock(EntityManager::class);
        $parser = $this->createMock(MailMimeParser::class);
        $acl = $this->createMock(Acl::class);
        $user = $this->createMock(User::class);
        $userAclProvider = $this->createMock(UserAclManagerProvider::class);

        $attachment = $this->createMock(Attachment::class);

        $fileStorage = $this->createMock(FileStorageManager::class);
        $fileStorage->expects($this->once())
            ->method('getContents')
            ->with($attachment)
            ->willThrowException(new FileError('Could not get stream for non-existing file.'));
        $fileStorage->expects($this->once())
            ->method('exists')
            ->with($attachment)
            ->willReturn(false);

        $service = new ImportEmlService(
            $importer,
            $duplicateFinder,
            $em,
            $fileStorage,
            $parser,
            $acl,
            $user,
            $userAclProvider,
        );

        $this->expectException(NotFound::class);

        $service->import($attachment, 'user-1');
    }

    // -------------------------------------------------------------------------
    // 3. Export\Jobs\Process runtime ACL re-validation tests
    // -------------------------------------------------------------------------

    public function testExportJobRejectsInactiveUserAndMarksFailed(): void
    {
        $user = $this->createExportJobUser(isActive: false);

        $this->assertExportJobFailsWithoutExporting($user);
    }

    public function testExportJobRejectsPortalUserAndMarksFailed(): void
    {
        $user = $this->createExportJobUser(isActive: true, isPortal: true);

        $this->assertExportJobFailsWithoutExporting($user);
    }

    public function testExportJobRejectsSystemUserAndMarksFailed(): void
    {
        $user = $this->createExportJobUser(isActive: true, isSystem: true);

        $this->assertExportJobFailsWithoutExporting($user);
    }

    public function testExportJobRejectsNonAdminWhenExportDisabledInConfig(): void
    {
        $user = $this->createExportJobUser(isActive: true, isEffectiveAdmin: false);

        $this->assertExportJobFailsWithoutExporting($user, exportDisabledConfig: true);
    }

    public function testExportJobRejectsWhenExportPermissionRevoked(): void
    {
        $user = $this->createExportJobUser(isActive: true);

        $this->assertExportJobFailsWithoutExporting($user, exportPermissionLevel: Table::LEVEL_NO);
    }

    public function testExportJobRejectsWhenEntityReadAccessRevoked(): void
    {
        $user = $this->createExportJobUser(isActive: true);

        $this->assertExportJobFailsWithoutExporting($user, canReadEntityType: false);
    }

    public function testExportJobRejectsWhenEntityTypeExportDisabledInMetadata(): void
    {
        $user = $this->createExportJobUser(isActive: true);

        $this->assertExportJobFailsWithoutExporting($user, exportDisabledMetadata: true);
    }

    public function testExportJobAllowsEffectiveAdminWhenExportDisabledInConfig(): void
    {
        $user = $this->createExportJobUser(isActive: true, isEffectiveAdmin: true);

        $statuses = [];
        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-ok');
        $exportEntity->method('getCreatedBy')->willReturn(Link::create('user-admin'));
        $exportEntity->method('getParams')->willReturn(
            Params::create('Account')->withAccessControl(false)
        );
        $exportEntity->method('notifyOnFinish')->willReturn(false);
        $exportEntity->method('setStatus')->willReturnCallback(
            function (string $status) use (&$statuses, $exportEntity): ExportEntity {
                $statuses[] = $status;
                return $exportEntity;
            }
        );
        $exportEntity->expects($this->once())->method('setAttachmentId')->with('att-result-1')->willReturnSelf();

        $exportRepo = $this->createMock(RDBRepository::class);
        $exportRepo->method('getById')->with('exp-ok')->willReturn($exportEntity);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-admin')->willReturn($user);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [ExportEntity::class, $exportRepo],
            [User::class, $userRepo],
        ]);

        $exportRunner = $this->createMock(Export::class);
        $exportRunner->expects($this->once())
            ->method('setParams')
            ->with($this->callback(static fn (Params $p): bool => $p->applyAccessControl() === true))
            ->willReturnSelf();
        $exportRunner->expects($this->once())->method('run')->willReturn(new Result('att-result-1'));

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->once())->method('createForUser')->with($user)->willReturn($exportRunner);

        $language = $this->createMock(Language::class);

        $config = $this->createMock(Config::class);
        $config->method('get')->with('exportDisabled')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with(['recordDefs', 'Account', 'exportDisabled'])->willReturn(false);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getPermissionLevel')->with($user, Permission::EXPORT)->willReturn(Table::LEVEL_YES);
        $aclManager->method('check')->with($user, 'Account', Table::ACTION_READ)->willReturn(true);

        $aclProvider = $this->createMock(UserAclManagerProvider::class);
        $aclProvider->method('get')->with($user)->willReturn($aclManager);

        $job = new ExportJobProcess($em, $factory, $language, $config, $metadata, $aclProvider);
        $job->run(JobData::create()->withTargetId('exp-ok'));

        $this->assertSame([ExportEntity::STATUS_RUNNING, ExportEntity::STATUS_SUCCESS], $statuses);
    }

    public function testExportJobAppliesUserScopesBeforeCheckingEffectiveAdmin(): void
    {
        $scopesApplied = false;

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-scoped-admin');
        $user->method('isActive')->willReturn(true);
        $user->method('isPortal')->willReturn(false);
        $user->method('isSystem')->willReturn(false);
        $user->expects($this->once())
            ->method('setScopes')
            ->with(['Account'])
            ->willReturnCallback(function () use (&$scopesApplied, $user): User {
                $scopesApplied = true;
                return $user;
            });
        $user->method('isEffectiveAdmin')->willReturnCallback(
            static function () use (&$scopesApplied): bool {
                // Without admin scope, admin user is no longer an effective admin.
                return !$scopesApplied;
            }
        );

        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-scoped');
        $exportEntity->method('getCreatedBy')->willReturn(Link::create('user-scoped-admin'));
        $exportEntity->method('getParams')->willReturn(Params::create('Account'));
        $exportEntity->expects($this->once())->method('setStatus')->with(ExportEntity::STATUS_FAILED)->willReturnSelf();

        $exportRepo = $this->createMock(RDBRepository::class);
        $exportRepo->method('getById')->with('exp-scoped')->willReturn($exportEntity);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-scoped-admin')->willReturn($user);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [ExportEntity::class, $exportRepo],
            [User::class, $userRepo],
        ]);
        $em->expects($this->once())->method('saveEntity')->with($exportEntity);

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $language = $this->createMock(Language::class);

        $config = $this->createMock(Config::class);
        $config->method('get')->with('exportDisabled')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $aclProvider = $this->createMock(UserAclManagerProvider::class);

        $job = new ExportJobProcess($em, $factory, $language, $config, $metadata, $aclProvider);

        $this->expectException(RuntimeException::class);

        $job->run(
            JobData::create([ExportJobProcess::PARAM_USER_SCOPES => ['Account']])
                ->withTargetId('exp-scoped')
        );
    }

    // -------------------------------------------------------------------------
    // 4. Export::run() orphan attachment cleanup & foreign attribute/field ACL
    // -------------------------------------------------------------------------

    public function testExportRunRemovesOrphanAttachmentWhenPutStreamFails(): void
    {
        $capturedAttachment = null;

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('setName')->willReturnSelf();
        $attachment->method('setRole')->willReturnSelf();
        $attachment->method('setType')->willReturnSelf();
        $attachment->method('setSize')->willReturnSelf();
        $attachment->method('getId')->willReturn('att-orphan-1');

        $attachmentRepo = $this->createMock(RDBRepository::class);
        $attachmentRepo->method('getNew')->willReturn($attachment);

        $defs = $this->createContactAccountDefs();

        $seed = $this->createMock(Entity::class);
        $seed->method('getEntityType')->willReturn('Contact');
        $seed->method('getAttributeType')->willReturn(Entity::VARCHAR);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getNewEntity')->with('Contact')->willReturn($seed);
        $em->method('getRepositoryByClass')->with(Attachment::class)->willReturn($attachmentRepo);
        $em->expects($this->once())
            ->method('saveEntity')
            ->with($attachment, [SaveOption::CREATED_BY_ID => 'user-1']);
        $em->expects($this->once())
            ->method('removeEntity')
            ->with($this->callback(function (Entity $entity) use (&$capturedAttachment, $attachment): bool {
                $capturedAttachment = $entity;
                return $entity === $attachment;
            }));

        $fileStorage = $this->createMock(FileStorageManager::class);
        $fileStorage->expects($this->once())
            ->method('putStream')
            ->with($attachment, $this->anything())
            ->willThrowException(new RuntimeException('Disk full'));

        $processor = $this->createMock(Processor::class);
        $processor->method('process')->willReturn(Utils::streamFor("name\nAlice\n"));

        $export = $this->createExportInstance(
            em: $em,
            fileStorage: $fileStorage,
            processor: $processor,
            acl: $this->createPermissiveContactAcl(),
        );

        /** @var OrmCollection<Entity> $emptyCollection */
        $emptyCollection = new EntityCollection([]);

        try {
            $export
                ->setParams(Params::create('Contact')->withAttributeList(['name']))
                ->setCollection($emptyCollection)
                ->run();
            $this->fail('Expected RuntimeException from putStream.');
        } catch (RuntimeException $e) {
            $this->assertSame('Disk full', $e->getMessage());
            $this->assertSame($attachment, $capturedAttachment);
        }
    }

    public function testExportBlocksForeignAttributeWhenUserLacksForeignScopeReadAccess(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('tryCheck')->willReturnMap([
            ['Account', Table::ACTION_READ, false],
        ]);

        $capturedParams = $this->runExportAndCaptureProcessorParams(
            params: Params::create('Contact')
                ->withAttributeList(['name', 'account_name', 'account_secretField'])
                ->withAccessControl(true),
            acl: $acl,
        );

        $this->assertSame(['name'], $capturedParams->getAttributeList());
    }

    public function testExportBlocksForeignAttributeWhenForeignAttributeIsForbiddenByAcl(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeForbiddenAttributeList')->willReturnMap([
            ['Contact', Table::ACTION_READ, Table::LEVEL_NO, []],
            ['Account', Table::ACTION_READ, Table::LEVEL_NO, ['secretField']],
        ]);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('tryCheck')->willReturnMap([
            ['Account', Table::ACTION_READ, true],
        ]);
        $acl->method('getLevel')->willReturnMap([
            ['Account', Table::ACTION_READ, Table::LEVEL_ALL],
        ]);

        $capturedParams = $this->runExportAndCaptureProcessorParams(
            params: Params::create('Contact')
                ->withAttributeList([
                    'name',
                    'account_name',
                    'account_secretField',
                    'account.secretField',
                    'account_password',
                    'account_notExportableAttr',
                ])
                ->withAccessControl(true),
            acl: $acl,
        );

        $this->assertSame(['name', 'account_name'], $capturedParams->getAttributeList());
    }

    public function testExportBlocksForeignAttributeWhenLinkIsForbidden(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('checkLink')->willReturnMap([
            ['Contact', 'account', Table::ACTION_READ, false],
        ]);
        $acl->method('checkField')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);

        $capturedParams = $this->runExportAndCaptureProcessorParams(
            params: Params::create('Contact')
                ->withAttributeList(['name', 'account_name'])
                ->withAccessControl(true),
            acl: $acl,
        );

        $this->assertSame(['name'], $capturedParams->getAttributeList());
    }

    public function testExportBlocksForeignFieldInFieldListWhenForbiddenByAcl(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeForbiddenAttributeList')->willReturnMap([
            ['Contact', Table::ACTION_READ, Table::LEVEL_NO, []],
            ['Account', Table::ACTION_READ, Table::LEVEL_NO, ['secretField']],
        ]);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('tryCheck')->willReturnMap([
            ['Account', Table::ACTION_READ, true],
        ]);
        $acl->method('getLevel')->willReturnMap([
            ['Account', Table::ACTION_READ, Table::LEVEL_ALL],
        ]);
        $acl->method('checkField')->willReturnCallback(
            static function (string $scope, string $field): bool {
                if ($scope === 'Account' && $field === 'secretField') {
                    return false;
                }

                return true;
            }
        );

        $capturedParams = $this->runExportAndCaptureProcessorParams(
            params: Params::create('Contact')
                ->withAttributeList(['name', 'account_name', 'account_secretField'])
                ->withFieldList(['name', 'account_name', 'account_secretField', 'account_notExportableAttr'])
                ->withAccessControl(true),
            acl: $acl,
        );

        $this->assertSame(['name', 'account_name'], $capturedParams->getAttributeList());
        $this->assertSame(['name', 'account_name'], $capturedParams->getFieldList());
    }

    public function testExportBlocksForeignAttributesAndFieldsWhenForeignScopeReadLevelIsOwnOrTeam(): void
    {
        foreach ([Table::LEVEL_OWN, Table::LEVEL_TEAM, Table::LEVEL_NO] as $restrictedLevel) {
            $acl = $this->createMock(Acl::class);
            $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
            $acl->method('checkLink')->willReturn(true);
            $acl->method('checkField')->willReturn(true);
            $acl->method('tryCheck')->willReturnMap([
                ['Account', Table::ACTION_READ, true],
            ]);
            $acl->method('getLevel')->willReturnMap([
                ['Account', Table::ACTION_READ, $restrictedLevel],
            ]);

            $capturedParams = $this->runExportAndCaptureProcessorParams(
                params: Params::create('Contact')
                    ->withAttributeList(['name', 'account_name', 'account_secretField'])
                    ->withFieldList(['name', 'account_name', 'account_secretField'])
                    ->withAccessControl(true),
                acl: $acl,
            );

            $this->assertSame(
                ['name'],
                $capturedParams->getAttributeList(),
                "Foreign attributes must be blocked when Account read level is '$restrictedLevel'."
            );
            $this->assertSame(
                ['name'],
                $capturedParams->getFieldList(),
                "Foreign fields must be blocked when Account read level is '$restrictedLevel'."
            );
        }

        // NotImplemented from getLevel must also fail closed.
        $aclNotImpl = $this->createMock(Acl::class);
        $aclNotImpl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNotImpl->method('checkLink')->willReturn(true);
        $aclNotImpl->method('checkField')->willReturn(true);
        $aclNotImpl->method('tryCheck')->willReturn(true);
        $aclNotImpl->method('getLevel')->willThrowException(new NotImplemented('No level'));

        $capturedNotImpl = $this->runExportAndCaptureProcessorParams(
            params: Params::create('Contact')
                ->withAttributeList(['name', 'account_name'])
                ->withFieldList(['name', 'account_name'])
                ->withAccessControl(true),
            acl: $aclNotImpl,
        );

        $this->assertSame(['name'], $capturedNotImpl->getAttributeList());
        $this->assertSame(['name'], $capturedNotImpl->getFieldList());

        // Boolean-level scope (LEVEL_YES) permits non-forbidden foreign fields.
        $aclYes = $this->createMock(Acl::class);
        $aclYes->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclYes->method('checkLink')->willReturn(true);
        $aclYes->method('checkField')->willReturn(true);
        $aclYes->method('tryCheck')->willReturn(true);
        $aclYes->method('getLevel')->willReturn(Table::LEVEL_YES);

        $capturedYes = $this->runExportAndCaptureProcessorParams(
            params: Params::create('Contact')
                ->withAttributeList(['name', 'account_name'])
                ->withFieldList(['name', 'account_name'])
                ->withAccessControl(true),
            acl: $aclYes,
        );

        $this->assertSame(['name', 'account_name'], $capturedYes->getAttributeList());
        $this->assertSame(['name', 'account_name'], $capturedYes->getFieldList());
    }

    public function testExportBlocksPolymorphicDeletedAndUnknownForeignAttributes(): void
    {
        $acl = $this->createPermissiveContactAcl();

        $capturedParams = $this->runExportAndCaptureProcessorParams(
            params: Params::create('Contact')
                ->withAttributeList([
                    'name',
                    'account_name',
                    'account_deleted',
                    'account_nonExistent',
                    'parent_secretField',
                    'unknownRel.secretField',
                ])
                ->withAccessControl(true),
            acl: $acl,
        );

        $this->assertSame(['name', 'account_name'], $capturedParams->getAttributeList());
    }

    public function testExportWithoutAccessControlStillBlocksRestrictedAndPasswordForeignAttributes(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeRestrictedAttributeList')->willReturnMap([
            [
                'Contact',
                [GlobalRestriction::TYPE_FORBIDDEN, GlobalRestriction::TYPE_INTERNAL],
                [],
            ],
            [
                'Account',
                [GlobalRestriction::TYPE_FORBIDDEN, GlobalRestriction::TYPE_INTERNAL],
                ['secretField'],
            ],
        ]);
        $acl->method('getScopeRestrictedFieldList')->willReturn([]);

        $capturedParams = $this->runExportAndCaptureProcessorParams(
            params: Params::create('Contact')
                ->withAttributeList([
                    'name',
                    'account_name',
                    'account_secretField',
                    'account_password',
                    'account_notExportableAttr',
                    'account_deleted',
                ])
                ->withAccessControl(false),
            acl: $acl,
        );

        $this->assertSame(['name', 'account_name'], $capturedParams->getAttributeList());
    }

    // -------------------------------------------------------------------------
    // 5. Export\Params::fromSerializedRaw & PostProcess input validation tests
    // -------------------------------------------------------------------------

    public function testParamsFromSerializedRawRejectsInvalidBase64(): void
    {
        $this->expectException(RuntimeException::class);

        Params::fromSerializedRaw('!!!not-valid-base64!!!');
    }

    public function testParamsFromSerializedRawRejectsCorruptSerializedData(): void
    {
        $this->expectException(RuntimeException::class);

        Params::fromSerializedRaw(base64_encode('O:99:"Corrupt'));
    }

    public function testParamsFromSerializedRawRejectsNonParamsPayloads(): void
    {
        $payloads = [
            base64_encode(serialize(['not' => 'params'])),
            base64_encode(serialize('string-payload')),
            base64_encode(serialize(SearchParams::create())),
            base64_encode(serialize(new stdClass())),
            base64_encode('O:24:"Espo\\Tools\\Export\\Params":0:{}'),
        ];

        foreach ($payloads as $payload) {
            try {
                Params::fromSerializedRaw($payload);
                $this->fail('Expected RuntimeException for non-Params payload.');
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testParamsFromSerializedRawPreservesSearchParamsWithWhereItem(): void
    {
        $searchParams = SearchParams::create()
            ->withWhere(WhereItem::fromRaw([
                'type' => 'equals',
                'attribute' => 'status',
                'value' => 'Active',
            ]))
            ->withOrderBy('createdAt')
            ->withOrder(SearchParams::ORDER_DESC);

        $params = Params::create('Account')
            ->withFormat('csv')
            ->withFieldList(['name', 'status'])
            ->withSearchParams($searchParams);

        $restored = Params::fromSerializedRaw(base64_encode(serialize($params)));

        $this->assertSame('Account', $restored->getEntityType());
        $this->assertSame('csv', $restored->getFormat());
        $this->assertSame(['name', 'status'], $restored->getFieldList());
        $where = $restored->getSearchParams()->getWhere();
        $this->assertNotNull($where);
        $this->assertSame('and', $where->getType());
        $this->assertSame('Active', $where->getValue()[0]['value'] ?? null);
    }

    public function testPostProcessRejectsMalformedJsonBodiesWithBadRequest(): void
    {
        $badBodies = [
            (object) ['entityType' => ['Account']],
            (object) ['entityType' => 123],
            (object) ['entityType' => ''],
            (object) ['entityType' => '   '],
            (object) ['entityType' => "\t\n"],
            (object) ['entityType' => 'Account', 'ids' => 'not-an-array'],
            (object) ['entityType' => 'Account', 'ids' => [123]],
            (object) ['entityType' => 'Account', 'attributeList' => 'name'],
            (object) ['entityType' => 'Account', 'attributeList' => [123]],
            (object) ['entityType' => 'Account', 'fieldList' => 'name'],
            (object) ['entityType' => 'Account', 'fieldList' => [(object) ['a' => 1]]],
            (object) ['entityType' => 'Account', 'format' => ['csv']],
            (object) ['entityType' => 'Account', 'searchParams' => (object) ['order' => 'INVALID']],
            (object) ['entityType' => 'Account', 'searchParams' => (object) ['maxSize' => 'not-an-int']],
            (object) ['entityType' => 'Account', 'idle' => ['truthy']],
            (object) ['entityType' => 'Account', 'idle' => 'true'],
            (object) ['entityType' => 'Account', 'idle' => 1],
            (object) ['entityType' => 'Account', 'idle' => '0'],
            (object) ['entityType' => 'Account', 'idle' => (object) []],
        ];

        foreach ($badBodies as $body) {
            $service = $this->createMock(ExportService::class);
            $service->expects($this->never())->method('process');

            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn($body);

            $action = new PostProcess($service);

            try {
                $action->process($request);
                $this->fail('Expected BadRequest for body: ' . json_encode($body));
            } catch (BadRequest) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testPostProcessAcceptsBooleanIdleFlag(): void
    {
        foreach ([true, false] as $idleFlag) {
            $capturedServiceParams = null;

            $service = $this->createMock(ExportService::class);
            $service->expects($this->once())
                ->method('process')
                ->with(
                    $this->isInstanceOf(Params::class),
                    $this->callback(function (ServiceParams $sp) use (&$capturedServiceParams): bool {
                        $capturedServiceParams = $sp;
                        return true;
                    })
                )
                ->willReturn(ServiceResult::createWithId('exp-1'));

            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn((object) [
                'entityType' => 'Account',
                'idle' => $idleFlag,
                'ids' => ['id-1', 'id-2'],
            ]);

            $action = new PostProcess($service);
            $response = $action->process($request);

            $this->assertNotNull($capturedServiceParams);
            $this->assertSame($idleFlag, $capturedServiceParams->isIdle());
            $this->assertSame('{"exportId":"exp-1"}', (string) $response->getBody());
        }
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function createImportEmlServiceWithDuplicate(
        string $duplicateId,
        string $currentUserId,
        bool $currentUserCanRead,
        ?User $targetUser = null,
        ?UserAclManagerProvider $userAclManagerProvider = null,
    ): ImportEmlService {
        $importer = $this->createMock(Importer::class);
        $importer->expects($this->never())->method('import');

        $partialDuplicate = $this->createMock(Email::class);
        $partialDuplicate->method('getId')->willReturn($duplicateId);

        $fullDuplicate = $this->createMock(Email::class);
        $fullDuplicate->method('getId')->willReturn($duplicateId);

        $seedEmail = $this->createMock(Email::class);
        $seedEmail->method('setMessageId')->willReturnSelf();

        $duplicateFinder = $this->createMock(DuplicateFinder::class);
        $duplicateFinder->method('find')->willReturn($partialDuplicate);

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($seedEmail);
        $emailRepo->method('getById')->with($duplicateId)->willReturn($fullDuplicate);

        $userRepo = $this->createMock(RDBRepository::class);
        if ($targetUser !== null) {
            $userRepo->method('getById')->with($targetUser->getId())->willReturn($targetUser);
        }

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [Email::class, $emailRepo],
            [User::class, $userRepo],
        ]);

        $fileStorage = $this->createMock(FileStorageManager::class);
        $fileStorage->method('getContents')->willReturn("Message-ID: <dup@example.com>\r\n\r\nBody");

        $parser = $this->createMock(MailMimeParser::class);
        $parser->method('getMessageId')->willReturn('<dup@example.com>');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->willReturn($currentUserCanRead);

        $currentUser = $this->createMock(User::class);
        $currentUser->method('hasId')->willReturn(true);
        $currentUser->method('getId')->willReturn($currentUserId);

        $userAclManagerProvider ??= $this->createMock(UserAclManagerProvider::class);

        return new ImportEmlService(
            $importer,
            $duplicateFinder,
            $em,
            $fileStorage,
            $parser,
            $acl,
            $currentUser,
            $userAclManagerProvider,
        );
    }

    private function createExportJobUser(
        bool $isActive = true,
        bool $isPortal = false,
        bool $isSystem = false,
        bool $isEffectiveAdmin = false,
    ): User {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-job-1');
        $user->method('isActive')->willReturn($isActive);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('isSystem')->willReturn($isSystem);
        $user->method('isEffectiveAdmin')->willReturn($isEffectiveAdmin);

        return $user;
    }

    private function assertExportJobFailsWithoutExporting(
        User $user,
        bool $exportDisabledConfig = false,
        string $exportPermissionLevel = Table::LEVEL_YES,
        bool $canReadEntityType = true,
        bool $exportDisabledMetadata = false,
    ): void {
        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-1');
        $exportEntity->method('getCreatedBy')->willReturn(Link::create('user-job-1'));
        $exportEntity->method('getParams')->willReturn(Params::create('Account'));
        $exportEntity->expects($this->once())->method('setStatus')->with(ExportEntity::STATUS_FAILED)->willReturnSelf();
        $exportEntity->expects($this->never())->method('setAttachmentId');

        $exportRepo = $this->createMock(RDBRepository::class);
        $exportRepo->method('getById')->with('exp-1')->willReturn($exportEntity);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-job-1')->willReturn($user);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [ExportEntity::class, $exportRepo],
            [User::class, $userRepo],
        ]);
        $em->expects($this->once())->method('saveEntity')->with($exportEntity);

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $language = $this->createMock(Language::class);

        $config = $this->createMock(Config::class);
        $config->method('get')->with('exportDisabled')->willReturn($exportDisabledConfig);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with(['recordDefs', 'Account', 'exportDisabled'])->willReturn($exportDisabledMetadata);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getPermissionLevel')->with($user, Permission::EXPORT)->willReturn($exportPermissionLevel);
        $aclManager->method('check')->with($user, 'Account', Table::ACTION_READ)->willReturn($canReadEntityType);

        $aclProvider = $this->createMock(UserAclManagerProvider::class);
        $aclProvider->method('get')->with($user)->willReturn($aclManager);

        $job = new ExportJobProcess($em, $factory, $language, $config, $metadata, $aclProvider);

        $this->expectException(RuntimeException::class);

        $job->run(JobData::create()->withTargetId('exp-1'));
    }

    private function createContactAccountDefs(): Defs
    {
        $contactDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'accountId' => ['type' => Entity::FOREIGN_ID],
                'accountName' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'account',
                    'foreign' => 'name',
                ],
                'deleted' => ['type' => Entity::BOOL],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
                'account' => ['type' => 'link'],
            ],
            'relations' => [
                'account' => [
                    'type' => Entity::BELONGS_TO,
                    'entity' => 'Account',
                ],
                'parent' => [
                    'type' => Entity::BELONGS_TO_PARENT,
                ],
            ],
        ], 'Contact');

        $accountDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'secretField' => ['type' => Entity::VARCHAR],
                'password' => ['type' => Entity::PASSWORD],
                'notExportableAttr' => [
                    'type' => Entity::VARCHAR,
                    AttributeParam::NOT_EXPORTABLE => true,
                ],
                'deleted' => ['type' => Entity::BOOL],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
                'secretField' => ['type' => 'varchar'],
                'password' => ['type' => 'password'],
                'notExportableAttr' => [
                    'type' => 'varchar',
                    'exportDisabled' => true,
                ],
            ],
            'relations' => [],
        ], 'Account');

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnMap([
            ['Contact', true],
            ['Account', true],
        ]);
        $defs->method('getEntity')->willReturnMap([
            ['Contact', $contactDefs],
            ['Account', $accountDefs],
        ]);

        return $defs;
    }

    private function createPermissiveContactAcl(): Acl
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeRestrictedAttributeList')->willReturn([]);
        $acl->method('getScopeRestrictedFieldList')->willReturn([]);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);

        return $acl;
    }

    private function runExportAndCaptureProcessorParams(Params $params, Acl $acl): ProcessorParams
    {
        $capturedParams = null;

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('setName')->willReturnSelf();
        $attachment->method('setRole')->willReturnSelf();
        $attachment->method('setType')->willReturnSelf();
        $attachment->method('setSize')->willReturnSelf();
        $attachment->method('getId')->willReturn('att-1');

        $attachmentRepo = $this->createMock(RDBRepository::class);
        $attachmentRepo->method('getNew')->willReturn($attachment);

        $defs = $this->createContactAccountDefs();

        $seed = $this->createMock(Entity::class);
        $seed->method('getEntityType')->willReturn('Contact');
        $seed->method('getAttributeType')->willReturnCallback(
            static fn (string $attr): ?string => $defs->getEntity('Contact')->hasAttribute($attr)
                ? $defs->getEntity('Contact')->getAttribute($attr)->getType()
                : null
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getNewEntity')->with('Contact')->willReturn($seed);
        $em->method('getRepositoryByClass')->with(Attachment::class)->willReturn($attachmentRepo);

        $fileStorage = $this->createMock(FileStorageManager::class);

        $processor = $this->createMock(Processor::class);
        $processor->expects($this->once())
            ->method('process')
            ->with(
                $this->callback(function (ProcessorParams $pp) use (&$capturedParams): bool {
                    $capturedParams = $pp;
                    return true;
                }),
                $this->anything()
            )
            ->willReturn(Utils::streamFor("name\n"));

        $export = $this->createExportInstance(
            em: $em,
            fileStorage: $fileStorage,
            processor: $processor,
            acl: $acl,
        );

        /** @var OrmCollection<Entity> $emptyCollection */
        $emptyCollection = new EntityCollection([]);

        $export
            ->setParams($params)
            ->setCollection($emptyCollection)
            ->run();

        $this->assertNotNull($capturedParams);

        return $capturedParams;
    }

    private function createExportInstance(
        EntityManager $em,
        FileStorageManager $fileStorage,
        Processor $processor,
        Acl $acl,
    ): Export {
        $processorFactory = $this->createMock(ProcessorFactory::class);
        $processorFactory->method('create')->willReturn($processor);

        $paramsHandlerFactory = $this->createMock(ProcessorParamsHandlerFactory::class);
        $paramsHandlerFactory->method('isCreatable')->willReturn(false);

        $additionalLoaderFactory = $this->createMock(AdditionalFieldsLoaderFactory::class);
        $additionalLoaderFactory->method('isCreatable')->willReturn(false);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $recordService = $this->createMock(RecordService::class);
        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->willReturn($recordService);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnMap([
            [['app', 'export', 'formatDefs', 'csv', 'mimeType'], null, 'text/csv'],
            [['app', 'export', 'formatDefs', 'csv', 'fileExtension'], null, 'csv'],
        ]);

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $fieldUtil = $this->createMock(FieldUtil::class);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $applierProvider = $this->createMock(ApplierClassNameListProvider::class);

        return new Export(
            $processorFactory,
            $paramsHandlerFactory,
            $additionalLoaderFactory,
            $selectBuilderFactory,
            $serviceContainer,
            $acl,
            $em,
            $metadata,
            $fileStorage,
            $listLoadProcessor,
            $fieldUtil,
            $user,
            $applierProvider,
        );
    }
}
