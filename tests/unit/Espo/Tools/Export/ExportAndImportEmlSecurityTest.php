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
use Espo\Core\Record\ServiceFactory as RecordServiceFactory;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\File\Exceptions\FileError;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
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
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Query\Select as SelectQuery;
use Espo\ORM\QueryBuilder as OrmQueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Email\Api\PostImportEml;
use Espo\Tools\Email\ImportEmlService;
use Espo\Tools\Export\AdditionalFieldsLoaderFactory;
use Espo\Tools\Export\Api\PostProcess;
use Espo\Tools\Export\Collection as ExportCollection;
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
use PDOStatement;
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

    public function testExportJobAllowsActiveSystemUserAndPreservesStoredParams(): void
    {
        foreach ([false, true] as $storedAccessControl) {
            $user = $this->createExportJobUser(isActive: true, isSystem: true);

            $statuses = [];
            $exportEntity = $this->createMock(ExportEntity::class);
            $exportEntity->method('getId')->willReturn('exp-sys');
            $exportEntity->method('getStatus')->willReturn(ExportEntity::STATUS_PENDING);
            $exportEntity->method('getCreatedBy')->willReturn(Link::create('user-job-1'));
            $exportEntity->method('getParams')->willReturn(
                Params::create('Account')->withAccessControl($storedAccessControl)
            );
            $exportEntity->method('notifyOnFinish')->willReturn(false);
            $exportEntity->method('setStatus')->willReturnCallback(
                function (string $status) use (&$statuses, $exportEntity): ExportEntity {
                    $statuses[] = $status;
                    return $exportEntity;
                }
            );
            $exportEntity->expects($this->once())->method('setAttachmentId')->with('att-sys-1')->willReturnSelf();

            $exportRepo = $this->createMock(RDBRepository::class);
            $exportRepo->method('getById')->with('exp-sys')->willReturn($exportEntity);

            $userRepo = $this->createMock(RDBRepository::class);
            $userRepo->method('getById')->with('user-job-1')->willReturn($user);

            $claimStmt = $this->createMock(PDOStatement::class);
            $claimStmt->method('rowCount')->willReturn(1);
            $queryExecutor = $this->createMock(QueryExecutor::class);
            $queryExecutor->method('execute')->willReturn($claimStmt);

            $em = $this->createMock(EntityManager::class);
            $em->method('getQueryBuilder')->willReturn(new OrmQueryBuilder());
            $em->method('getQueryExecutor')->willReturn($queryExecutor);
            $em->method('getRDBRepositoryByClass')->willReturnMap([
                [ExportEntity::class, $exportRepo],
                [User::class, $userRepo],
            ]);

            $exportRunner = $this->createMock(Export::class);
            $exportRunner->expects($this->once())
                ->method('setParams')
                ->with($this->callback(
                    static fn (Params $p): bool => $p->applyAccessControl() === $storedAccessControl
                ))
                ->willReturnSelf();
            $exportRunner->expects($this->once())->method('run')->willReturn(new Result('att-sys-1'));

            $factory = $this->createMock(ExportFactory::class);
            $factory->expects($this->once())->method('createForUser')->with($user)->willReturn($exportRunner);

            $language = $this->createMock(Language::class);

            $config = $this->createMock(Config::class);
            $config->method('get')->with('exportDisabled')->willReturn(true);

            $metadata = $this->createMock(Metadata::class);
            $metadata->method('get')->with(['recordDefs', 'Account', 'exportDisabled'])->willReturn(true);

            $aclManager = $this->createMock(AclManager::class);
            $aclManager->expects($this->never())->method('createUserAcl');

            $job = new ExportJobProcess(
                $em,
                $factory,
                $language,
                $aclManager,
                $config,
                $metadata,
                $this->createMock(LanguageFactory::class),
            );
            $job->run(JobData::create()->withTargetId('exp-sys'));

            $this->assertSame([ExportEntity::STATUS_RUNNING, ExportEntity::STATUS_SUCCESS], $statuses);
        }
    }

    public function testExportJobRejectsInactiveSystemUserAndMarksFailed(): void
    {
        $user = $this->createExportJobUser(isActive: false, isSystem: true);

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
        $exportEntity->method('getStatus')->willReturn(ExportEntity::STATUS_PENDING);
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

        $claimStmt = $this->createMock(PDOStatement::class);
        $claimStmt->method('rowCount')->willReturn(1);
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturn($claimStmt);

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturn(new OrmQueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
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

        $userAcl = $this->createMock(Acl::class);
        $userAcl->method('getPermissionLevel')->with(Permission::EXPORT)->willReturn(Table::LEVEL_YES);
        $userAcl->method('check')->with('Account', Table::ACTION_READ)->willReturn(true);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('createUserAcl')->with($user)->willReturn($userAcl);

        $job = new ExportJobProcess(
            $em,
            $factory,
            $language,
            $aclManager,
            $config,
            $metadata,
            $this->createMock(LanguageFactory::class),
        );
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

        $statuses = [];
        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-scoped');
        $exportEntity->method('getStatus')->willReturn(ExportEntity::STATUS_PENDING);
        $exportEntity->method('getCreatedBy')->willReturn(Link::create('user-scoped-admin'));
        $exportEntity->method('getParams')->willReturn(Params::create('Account'));
        $exportEntity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $exportEntity): ExportEntity {
                $statuses[] = $status;

                return $exportEntity;
            }
        );

        $exportRepo = $this->createMock(RDBRepository::class);
        $exportRepo->method('getById')->with('exp-scoped')->willReturn($exportEntity);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-scoped-admin')->willReturn($user);

        $claimStmt = $this->createMock(PDOStatement::class);
        $claimStmt->method('rowCount')->willReturn(1);
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturn($claimStmt);

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturn(new OrmQueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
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
        $aclManager = $this->createMock(AclManager::class);

        $job = new ExportJobProcess(
            $em,
            $factory,
            $language,
            $aclManager,
            $config,
            $metadata,
            $this->createMock(LanguageFactory::class),
        );

        try {
            $job->run(
                JobData::create([ExportJobProcess::PARAM_USER_SCOPES => ['Account']])
                    ->withTargetId('exp-scoped')
            );
            $this->fail('Expected RuntimeException for scoped admin export when exportDisabled.');
        } catch (RuntimeException) {
            $this->assertSame([ExportEntity::STATUS_RUNNING, ExportEntity::STATUS_FAILED], $statuses);
        }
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

    public function testExportBlocksForeignAttributesAndFieldsWhenForeignScopeReadLevelIsNoOrNotImplemented(): void
    {
        $aclNo = $this->createMock(Acl::class);
        $aclNo->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNo->method('checkLink')->willReturn(true);
        $aclNo->method('checkField')->willReturn(true);
        $aclNo->method('tryCheck')->willReturnMap([
            ['Account', Table::ACTION_READ, true],
        ]);
        $aclNo->method('getLevel')->willReturnMap([
            ['Account', Table::ACTION_READ, Table::LEVEL_NO],
        ]);

        $capturedNo = $this->runExportAndCaptureProcessorParams(
            params: Params::create('Contact')
                ->withAttributeList(['name', 'account_name', 'account_secretField', 'accountName'])
                ->withFieldList(['name', 'account_name', 'account_secretField'])
                ->withAccessControl(true),
            acl: $aclNo,
        );

        $this->assertSame(['name'], $capturedNo->getAttributeList());
        $this->assertSame(['name'], $capturedNo->getFieldList());

        // NotImplemented from getLevel must also fail closed.
        $aclNotImpl = $this->createMock(Acl::class);
        $aclNotImpl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNotImpl->method('checkLink')->willReturn(true);
        $aclNotImpl->method('checkField')->willReturn(true);
        $aclNotImpl->method('tryCheck')->willReturn(true);
        $aclNotImpl->method('getLevel')->willThrowException(new NotImplemented('No level'));

        $capturedNotImpl = $this->runExportAndCaptureProcessorParams(
            params: Params::create('Contact')
                ->withAttributeList(['name', 'account_name', 'accountName'])
                ->withFieldList(['name', 'account_name'])
                ->withAccessControl(true),
            acl: $aclNotImpl,
        );

        $this->assertSame(['name'], $capturedNotImpl->getAttributeList());
        $this->assertSame(['name'], $capturedNotImpl->getFieldList());

        // Real boolean-true scope (tryCheck=true, getLevel=LEVEL_NO, mapData->table->Account===true)
        // permits non-forbidden foreign fields.
        $aclBoolTrue = $this->createMock(Acl::class);
        $aclBoolTrue->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclBoolTrue->method('checkLink')->willReturn(true);
        $aclBoolTrue->method('checkField')->willReturn(true);
        $aclBoolTrue->method('tryCheck')->willReturn(true);
        $aclBoolTrue->method('getLevel')->willReturn(Table::LEVEL_NO);
        $aclBoolTrue->expects($this->once())
            ->method('getMapData')
            ->willReturn((object) [
                'table' => (object) [
                    'Account' => true,
                ],
            ]);

        $capturedBoolTrue = $this->runExportAndCaptureProcessorParams(
            params: Params::create('Contact')
                ->withAttributeList(['name', 'account_name', 'accountName'])
                ->withFieldList(['name', 'account_name'])
                ->withAccessControl(true),
            acl: $aclBoolTrue,
        );

        $this->assertSame(['name', 'account_name', 'accountName'], $capturedBoolTrue->getAttributeList());
        $this->assertSame(['name', 'account_name'], $capturedBoolTrue->getFieldList());
    }

    public function testExportAllowsBooleanTrueForeignScopeWithoutPerRowQueriesAndFailsClosedOtherwise(): void
    {
        $defs = $this->createOpportunityPipelineDefs();

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getAttributeList')->willReturnMap([
            ['Opportunity', 'name', ['name']],
            ['Opportunity', 'pipeline', ['pipelineId', 'pipelineName']],
            ['Pipeline', 'name', ['name']],
        ]);

        // 1. Real EspoCRM boolean-true scope (e.g. Pipeline): tryCheck=true, getLevel=LEVEL_NO,
        //    getMapData()->table->Pipeline === true -> allowed without per-row foreign DB lookups
        //    and getMapData() is cached once per run.
        $aclGranted = $this->createMock(Acl::class);
        $aclGranted->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclGranted->method('checkLink')->willReturn(true);
        $aclGranted->method('checkField')->willReturn(true);
        $aclGranted->method('tryCheck')->willReturnMap([
            ['Pipeline', Table::ACTION_READ, true],
        ]);
        $aclGranted->method('getLevel')->willReturnMap([
            ['Pipeline', Table::ACTION_READ, Table::LEVEL_NO],
        ]);
        $aclGranted->expects($this->once())
            ->method('getMapData')
            ->willReturn((object) [
                'table' => (object) [
                    'Pipeline' => true,
                ],
            ]);
        $aclGranted->expects($this->never())->method('checkEntityRead');

        $pipelineRepo = $this->createMock(RDBRepository::class);
        $pipelineRepo->expects($this->never())->method('where');

        $rowGranted = $this->createStubEntity('Opportunity', [
            'id' => 'opp-1',
            'name' => 'Big Deal',
            'pipelineId' => 'pipe-1',
            'pipelineName' => 'Enterprise Sales',
            'pipeline_name' => 'Enterprise Sales',
        ]);

        /** @var OrmCollection<Entity> $grantedCollection */
        $grantedCollection = new EntityCollection([$rowGranted]);

        $capturedGranted = null;
        $grantedRows = [];

        $this->runExportWithCustomSetup(
            params: Params::create('Opportunity')
                ->withAttributeList(['name', 'pipelineName', 'pipeline_name'])
                ->withFieldList(['name', 'pipeline', 'pipeline_name'])
                ->withAccessControl(true),
            acl: $aclGranted,
            collection: $grantedCollection,
            fieldUtil: $fieldUtil,
            rdbRepositories: ['Pipeline' => $pipelineRepo],
            onProcess: static function (ProcessorParams $pp, ExportCollection $ec) use (&$capturedGranted, &$grantedRows): void {
                $capturedGranted = $pp;
                foreach ($ec as $entity) {
                    $grantedRows[] = [
                        'name' => $entity->get('name'),
                        'pipelineName' => $entity->get('pipelineName'),
                        'pipeline_name' => $entity->get('pipeline_name'),
                    ];
                }
            },
            defs: $defs,
        );

        $this->assertNotNull($capturedGranted);
        $this->assertSame(['name', 'pipelineName', 'pipeline_name'], $capturedGranted->getAttributeList());
        $this->assertSame(['name', 'pipeline', 'pipeline_name'], $capturedGranted->getFieldList());
        $this->assertSame([[
            'name' => 'Big Deal',
            'pipelineName' => 'Enterprise Sales',
            'pipeline_name' => 'Enterprise Sales',
        ]], $grantedRows);

        // 2. When getLevel=LEVEL_NO and mapData->table->Pipeline !== true (false, action-level object,
        //    truthy non-bool, missing scope, or missing table property), export must fail closed.
        $deniedMapPayloads = [
            'boolean-false' => (object) ['table' => (object) ['Pipeline' => false]],
            'action-level-no' => (object) ['table' => (object) ['Pipeline' => (object) ['read' => Table::LEVEL_NO]]],
            'non-bool-truthy' => (object) ['table' => (object) ['Pipeline' => 1]],
            'missing-scope' => (object) ['table' => (object) []],
            'missing-table' => (object) [],
        ];

        foreach ($deniedMapPayloads as $case => $mapData) {
            $aclDenied = $this->createMock(Acl::class);
            $aclDenied->method('getScopeForbiddenAttributeList')->willReturn([]);
            $aclDenied->method('checkLink')->willReturn(true);
            $aclDenied->method('checkField')->willReturn(true);
            $aclDenied->method('tryCheck')->willReturnMap([
                ['Pipeline', Table::ACTION_READ, true],
            ]);
            $aclDenied->method('getLevel')->willReturnMap([
                ['Pipeline', Table::ACTION_READ, Table::LEVEL_NO],
            ]);
            $aclDenied->expects($this->once())
                ->method('getMapData')
                ->willReturn($mapData);

            $rowDenied = $this->createStubEntity(
                'Opportunity',
                [
                    'id' => 'opp-' . $case,
                    'name' => 'Secret Deal',
                    'pipelineId' => 'pipe-1',
                    'pipelineName' => 'Classified Pipeline',
                    'pipeline_name' => 'Classified Pipeline',
                ],
                declaredAttributeList: ['id', 'name'],
            );

            /** @var OrmCollection<Entity> $deniedCollection */
            $deniedCollection = new EntityCollection([$rowDenied]);

            $capturedDenied = null;
            $deniedRows = [];

            $this->runExportWithCustomSetup(
                params: Params::create('Opportunity')
                    ->withAttributeList(['name', 'pipelineName', 'pipeline_name'])
                    ->withFieldList(['name', 'pipeline', 'pipeline_name'])
                    ->withAccessControl(true),
                acl: $aclDenied,
                collection: $deniedCollection,
                fieldUtil: $fieldUtil,
                onProcess: static function (ProcessorParams $pp, ExportCollection $ec) use (&$capturedDenied, &$deniedRows): void {
                    $capturedDenied = $pp;
                    foreach ($ec as $entity) {
                        $deniedRows[] = [
                            'name' => $entity->get('name'),
                            'pipelineName' => $entity->get('pipelineName'),
                            'pipeline_name' => $entity->get('pipeline_name'),
                        ];
                    }
                },
                defs: $defs,
            );

            $this->assertNotNull($capturedDenied, "Case '$case': processorParams captured.");
            $this->assertSame(['name'], $capturedDenied->getAttributeList(), "Case '$case': must fail closed on attributes.");
            $this->assertSame(['name'], $capturedDenied->getFieldList(), "Case '$case': must fail closed on fields.");
            $this->assertSame([[
                'name' => 'Secret Deal',
                'pipelineName' => null,
                'pipeline_name' => null,
            ]], $deniedRows, "Case '$case': must scrub denied foreign attributes.");
        }
    }

    public function testExportExpandsCompositeForeignFieldInFieldListAndChecksEachAttribute(): void
    {
        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getAttributeList')->willReturnMap([
            ['Contact', 'name', ['name']],
            ['Account', 'billingAddress', ['billingAddressStreet', 'billingAddressCity']],
            ['Account', 'assignedUser', ['assignedUserId', 'assignedUserName']],
        ]);

        // 1. All expanded attributes allowed.
        $capturedAll = $this->runExportAndCaptureProcessorParams(
            params: Params::create('Contact')
                ->withFieldList(['name', 'account_billingAddress', 'account.billingAddress', 'account_assignedUser'])
                ->withAccessControl(true),
            acl: $this->createPermissiveContactAcl(),
            fieldUtil: $fieldUtil,
        );

        $this->assertSame(
            ['name', 'account_billingAddress', 'account.billingAddress', 'account_assignedUser'],
            $capturedAll->getFieldList()
        );
        $this->assertSame(
            [
                'name',
                'account_billingAddressStreet',
                'account_billingAddressCity',
                'account.billingAddressStreet',
                'account.billingAddressCity',
                'account_assignedUserId',
                'account_assignedUserName',
            ],
            $capturedAll->getAttributeList()
        );

        // 2. One expanded foreign sub-attribute forbidden on Account -> filtered from attributeList
        // and unconditionally scrubbed on yielded entities (even when Entity::getAttributeList()
        // only exposes declared local attributes, matching BaseEntity behavior).
        $aclPartial = $this->createMock(Acl::class);
        $aclPartial->method('getScopeForbiddenAttributeList')->willReturnMap([
            ['Contact', Table::ACTION_READ, Table::LEVEL_NO, []],
            ['Account', Table::ACTION_READ, Table::LEVEL_NO, ['billingAddressCity']],
        ]);
        $aclPartial->method('checkLink')->willReturn(true);
        $aclPartial->method('checkField')->willReturn(true);
        $aclPartial->method('tryCheck')->willReturn(true);
        $aclPartial->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $partialRow = $this->createStubEntity(
            'Contact',
            [
                'id' => 'c-partial-1',
                'name' => 'Alice',
                'accountId' => 'acc-1',
                'account_billingAddressStreet' => '1 Main St',
                'account_billingAddressCity' => 'Secret City',
            ],
            declaredAttributeList: ['id', 'name', 'accountId', 'accountName'],
        );

        /** @var OrmCollection<Entity> $partialContacts */
        $partialContacts = new EntityCollection([$partialRow]);

        $capturedPartial = null;
        $partialExportedRows = [];

        $this->runExportWithCustomSetup(
            params: Params::create('Contact')
                ->withFieldList(['name', 'account_billingAddress'])
                ->withAccessControl(true),
            acl: $aclPartial,
            collection: $partialContacts,
            fieldUtil: $fieldUtil,
            onProcess: static function (ProcessorParams $pp, ExportCollection $ec) use (&$capturedPartial, &$partialExportedRows): void {
                $capturedPartial = $pp;
                foreach ($ec as $entity) {
                    $partialExportedRows[] = [
                        'name' => $entity->get('name'),
                        'account_billingAddressStreet' => $entity->get('account_billingAddressStreet'),
                        'account_billingAddressCity' => $entity->get('account_billingAddressCity'),
                    ];
                }
            },
        );

        $this->assertNotNull($capturedPartial);
        $this->assertSame(['name', 'account_billingAddressStreet'], $capturedPartial->getAttributeList());
        $this->assertSame(['name', 'account_billingAddress'], $capturedPartial->getFieldList());
        $this->assertSame([[
            'name' => 'Alice',
            'account_billingAddressStreet' => '1 Main St',
            'account_billingAddressCity' => null,
        ]], $partialExportedRows);

        // 2b. ALL expanded foreign sub-attributes forbidden on Account -> composite field dropped from fieldList too.
        $aclAllSubForbidden = $this->createMock(Acl::class);
        $aclAllSubForbidden->method('getScopeForbiddenAttributeList')->willReturnMap([
            ['Contact', Table::ACTION_READ, Table::LEVEL_NO, []],
            ['Account', Table::ACTION_READ, Table::LEVEL_NO, ['billingAddressStreet', 'billingAddressCity']],
        ]);
        $aclAllSubForbidden->method('checkLink')->willReturn(true);
        $aclAllSubForbidden->method('checkField')->willReturn(true);
        $aclAllSubForbidden->method('tryCheck')->willReturn(true);
        $aclAllSubForbidden->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $allSubRow = $this->createStubEntity(
            'Contact',
            [
                'id' => 'c-allsub-1',
                'name' => 'Bob',
                'accountId' => 'acc-1',
                'account_billingAddressStreet' => 'Secret St',
                'account_billingAddressCity' => 'Secret City',
            ],
            declaredAttributeList: ['id', 'name', 'accountId', 'accountName'],
        );

        /** @var OrmCollection<Entity> $allSubContacts */
        $allSubContacts = new EntityCollection([$allSubRow]);

        $capturedAllSub = null;
        $allSubExportedRows = [];

        $this->runExportWithCustomSetup(
            params: Params::create('Contact')
                ->withFieldList(['name', 'account_billingAddress'])
                ->withAccessControl(true),
            acl: $aclAllSubForbidden,
            collection: $allSubContacts,
            fieldUtil: $fieldUtil,
            onProcess: static function (ProcessorParams $pp, ExportCollection $ec) use (&$capturedAllSub, &$allSubExportedRows): void {
                $capturedAllSub = $pp;
                foreach ($ec as $entity) {
                    $allSubExportedRows[] = [
                        'name' => $entity->get('name'),
                        'account_billingAddressStreet' => $entity->get('account_billingAddressStreet'),
                        'account_billingAddressCity' => $entity->get('account_billingAddressCity'),
                    ];
                }
            },
        );

        $this->assertNotNull($capturedAllSub);
        $this->assertSame(['name'], $capturedAllSub->getAttributeList());
        $this->assertSame(['name'], $capturedAllSub->getFieldList());
        $this->assertSame([[
            'name' => 'Bob',
            'account_billingAddressStreet' => null,
            'account_billingAddressCity' => null,
        ]], $allSubExportedRows);

        // 3. Whole foreign field forbidden on Account -> excluded from both fieldList and attributeList.
        $aclFieldDenied = $this->createMock(Acl::class);
        $aclFieldDenied->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclFieldDenied->method('checkLink')->willReturn(true);
        $aclFieldDenied->method('tryCheck')->willReturn(true);
        $aclFieldDenied->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclFieldDenied->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => !($scope === 'Account' && $field === 'billingAddress')
        );

        $capturedDenied = $this->runExportAndCaptureProcessorParams(
            params: Params::create('Contact')
                ->withFieldList(['name', 'account_billingAddress'])
                ->withAccessControl(true),
            acl: $aclFieldDenied,
            fieldUtil: $fieldUtil,
        );

        $this->assertSame(['name'], $capturedDenied->getFieldList());
        $this->assertSame(['name'], $capturedDenied->getAttributeList());
    }

    public function testExportEnforcesForeignAclOnDeclaredForeignAttributesAndFields(): void
    {
        // 1. Permitted user with Account.secretField forbidden keeps accountName & accountType, blocks accountSecret & accountPassword.
        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeForbiddenAttributeList')->willReturnMap([
            ['Contact', Table::ACTION_READ, Table::LEVEL_NO, []],
            ['Account', Table::ACTION_READ, Table::LEVEL_NO, ['secretField']],
        ]);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => !($scope === 'Account' && $field === 'secretField')
        );

        $captured = $this->runExportAndCaptureProcessorParams(
            params: Params::create('Contact')
                ->withAttributeList(['name', 'accountName', 'accountType', 'accountSecret', 'accountPassword'])
                ->withFieldList(['name', 'accountType', 'accountSecret'])
                ->withAccessControl(true),
            acl: $acl,
        );

        $this->assertSame(['name', 'accountName', 'accountType'], $captured->getAttributeList());
        $this->assertSame(['name', 'accountType'], $captured->getFieldList());

        // 2. Link forbidden on Contact blocks declared Entity::FOREIGN attributes.
        $aclNoLink = $this->createMock(Acl::class);
        $aclNoLink->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoLink->method('checkLink')->willReturnMap([
            ['Contact', 'account', Table::ACTION_READ, false],
        ]);
        $aclNoLink->method('checkField')->willReturn(true);
        $aclNoLink->method('tryCheck')->willReturn(true);
        $aclNoLink->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $capturedNoLink = $this->runExportAndCaptureProcessorParams(
            params: Params::create('Contact')
                ->withAttributeList(['name', 'accountName', 'accountType'])
                ->withAccessControl(true),
            acl: $aclNoLink,
        );

        $this->assertSame(['name'], $capturedNoLink->getAttributeList());

        // 3. Without access control, declared Entity::FOREIGN still blocks restricted & password attributes.
        $aclNoAc = $this->createMock(Acl::class);
        $aclNoAc->method('getScopeRestrictedAttributeList')->willReturnMap([
            ['Contact', [GlobalRestriction::TYPE_FORBIDDEN, GlobalRestriction::TYPE_INTERNAL], []],
            ['Account', [GlobalRestriction::TYPE_FORBIDDEN, GlobalRestriction::TYPE_INTERNAL], ['secretField']],
        ]);
        $aclNoAc->method('getScopeRestrictedFieldList')->willReturn([]);

        $capturedNoAc = $this->runExportAndCaptureProcessorParams(
            params: Params::create('Contact')
                ->withAttributeList(['name', 'accountName', 'accountSecret', 'accountPassword'])
                ->withAccessControl(false),
            acl: $aclNoAc,
        );

        $this->assertSame(['name', 'accountName'], $capturedNoAc->getAttributeList());
    }

    public function testExportAllowsTeamAndOwnForeignScopesAndScrubsUnauthorizedRowsWithBatchCache(): void
    {
        foreach ([Table::LEVEL_TEAM, Table::LEVEL_OWN] as $restrictedLevel) {
            $accAllowed = $this->createStubEntity('Account', ['id' => 'acc-allowed', 'name' => 'Allowed Co']);
            $accDenied = $this->createStubEntity('Account', ['id' => 'acc-denied', 'name' => 'Secret Co']);

            $checkEntityReadCalls = [];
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
            $acl->method('checkEntityRead')->willReturnCallback(
                static function (Entity $entity) use (&$checkEntityReadCalls): bool {
                    $id = $entity->getId();
                    $checkEntityReadCalls[$id] = ($checkEntityReadCalls[$id] ?? 0) + 1;

                    return $id === 'acc-allowed';
                }
            );

            $rowAllowed1 = $this->createStubEntity('Contact', [
                'id' => 'c1',
                'name' => 'Alice',
                'accountId' => 'acc-allowed',
                'accountName' => 'Allowed Co',
                'account_name' => 'Allowed Co',
                'account_billingAddressStreet' => '1 Main St',
                'account_billingAddressCity' => 'Boston',
            ]);
            $rowDenied = $this->createStubEntity('Contact', [
                'id' => 'c2',
                'name' => 'Bob',
                'accountId' => 'acc-denied',
                'accountName' => 'Secret Co',
                'account_name' => 'Secret Co',
                'account_billingAddressStreet' => '99 Secret Way',
                'account_billingAddressCity' => 'Classified',
            ]);
            $rowMissing = $this->createStubEntity('Contact', [
                'id' => 'c3',
                'name' => 'Carol',
                'accountId' => 'acc-missing',
                'accountName' => 'Ghost Co',
                'account_name' => 'Ghost Co',
                'account_billingAddressStreet' => '404 Nowhere',
                'account_billingAddressCity' => 'Void',
            ]);
            $rowAllowed2 = $this->createStubEntity('Contact', [
                'id' => 'c4',
                'name' => 'Dave',
                'accountId' => 'acc-allowed',
                'accountName' => 'Allowed Co',
                'account_name' => 'Allowed Co',
                'account_billingAddressStreet' => '1 Main St',
                'account_billingAddressCity' => 'Boston',
            ]);
            $rowNoAccount = $this->createStubEntity('Contact', [
                'id' => 'c5',
                'name' => 'Eve',
                'accountId' => null,
                'accountName' => 'Stale Leak',
                'account_name' => 'Stale Leak',
                'account_billingAddressStreet' => 'Stale St',
                'account_billingAddressCity' => 'Stale City',
            ]);

            /** @var OrmCollection<Entity> $contacts */
            $contacts = new EntityCollection([$rowAllowed1, $rowDenied, $rowMissing, $rowAllowed2, $rowNoAccount]);

            /** @var EntityCollection<Entity> $foundAccounts */
            $foundAccounts = new EntityCollection([$accAllowed, $accDenied]);

            $capturedWhereClause = null;
            $selectBuilder = $this->createMock(RDBSelectBuilder::class);
            $selectBuilder->expects($this->once())
                ->method('find')
                ->willReturn($foundAccounts);

            $accountRepo = $this->createMock(RDBRepository::class);
            $accountRepo->expects($this->once())
                ->method('where')
                ->with($this->callback(function (mixed $clause) use (&$capturedWhereClause): bool {
                    $capturedWhereClause = $clause;
                    return true;
                }))
                ->willReturn($selectBuilder);

            $capturedParams = null;
            $exportedRows = [];

            $this->runExportWithCustomSetup(
                params: Params::create('Contact')
                    ->withAttributeList([
                        'name',
                        'accountName',
                        'account_name',
                        'account_billingAddressStreet',
                        'account_billingAddressCity',
                    ])
                    ->withFieldList(['name', 'account', 'account_name', 'account_billingAddress'])
                    ->withAccessControl(true),
                acl: $acl,
                collection: $contacts,
                rdbRepositories: ['Account' => $accountRepo],
                onProcess: static function (ProcessorParams $pp, ExportCollection $ec) use (&$capturedParams, &$exportedRows): void {
                    $capturedParams = $pp;
                    foreach ($ec as $entity) {
                        $exportedRows[] = [
                            'name' => $entity->get('name'),
                            'accountName' => $entity->get('accountName'),
                            'account_name' => $entity->get('account_name'),
                            'account_billingAddressStreet' => $entity->get('account_billingAddressStreet'),
                            'account_billingAddressCity' => $entity->get('account_billingAddressCity'),
                        ];
                    }
                },
            );

            $this->assertNotNull($capturedParams);
            $this->assertSame(
                ['name', 'accountName', 'account_name', 'account_billingAddressStreet', 'account_billingAddressCity'],
                $capturedParams->getAttributeList(),
                "Columns must remain allowed for foreign read level '$restrictedLevel'."
            );
            $this->assertSame(
                ['name', 'account', 'account_name', 'account_billingAddress'],
                $capturedParams->getFieldList(),
                "Field list must remain allowed for foreign read level '$restrictedLevel'."
            );

            // Verify single batched lookup with deduplicated IDs (zero N+1).
            $this->assertIsArray($capturedWhereClause);
            $this->assertArrayHasKey('id', $capturedWhereClause);
            $queriedIds = $capturedWhereClause['id'];
            sort($queriedIds);
            $this->assertSame(['acc-allowed', 'acc-denied', 'acc-missing'], $queriedIds);

            // Verify per-ID ACL decision caching across rows 1 & 4.
            $this->assertSame(['acc-allowed' => 1, 'acc-denied' => 1], $checkEntityReadCalls);

            // Row 1 (allowed): preserved.
            $this->assertSame([
                'name' => 'Alice',
                'accountName' => 'Allowed Co',
                'account_name' => 'Allowed Co',
                'account_billingAddressStreet' => '1 Main St',
                'account_billingAddressCity' => 'Boston',
            ], $exportedRows[0]);

            // Row 2 (denied): all foreign attributes belonging to relation 'account' scrubbed.
            $this->assertSame([
                'name' => 'Bob',
                'accountName' => null,
                'account_name' => null,
                'account_billingAddressStreet' => null,
                'account_billingAddressCity' => null,
            ], $exportedRows[1]);

            // Row 3 (missing foreign entity): all foreign attributes scrubbed.
            $this->assertSame([
                'name' => 'Carol',
                'accountName' => null,
                'account_name' => null,
                'account_billingAddressStreet' => null,
                'account_billingAddressCity' => null,
            ], $exportedRows[2]);

            // Row 4 (cached allowed): preserved.
            $this->assertSame([
                'name' => 'Dave',
                'accountName' => 'Allowed Co',
                'account_name' => 'Allowed Co',
                'account_billingAddressStreet' => '1 Main St',
                'account_billingAddressCity' => 'Boston',
            ], $exportedRows[3]);

            // Row 5 (null accountId): scrubbed fail-closed.
            $this->assertSame([
                'name' => 'Eve',
                'accountName' => null,
                'account_name' => null,
                'account_billingAddressStreet' => null,
                'account_billingAddressCity' => null,
            ], $exportedRows[4]);
        }
    }

    public function testExportSkipsPerRowForeignLookupWhenForeignScopeReadLevelIsAllOrYes(): void
    {
        foreach ([Table::LEVEL_ALL, Table::LEVEL_YES] as $fullLevel) {
            $acl = $this->createMock(Acl::class);
            $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
            $acl->method('checkLink')->willReturn(true);
            $acl->method('checkField')->willReturn(true);
            $acl->method('tryCheck')->willReturn(true);
            $acl->method('getLevel')->willReturn($fullLevel);
            $acl->expects($this->never())->method('checkEntityRead');

            $row = $this->createStubEntity('Contact', [
                'id' => 'c1',
                'name' => 'Alice',
                'accountId' => 'acc-1',
                'accountName' => 'Acme',
                'account_name' => 'Acme',
            ]);

            /** @var OrmCollection<Entity> $contacts */
            $contacts = new EntityCollection([$row]);

            $accountRepo = $this->createMock(RDBRepository::class);
            $accountRepo->expects($this->never())->method('where');

            $exportedRows = [];
            $this->runExportWithCustomSetup(
                params: Params::create('Contact')
                    ->withAttributeList(['name', 'accountName', 'account_name'])
                    ->withAccessControl(true),
                acl: $acl,
                collection: $contacts,
                rdbRepositories: ['Account' => $accountRepo],
                onProcess: static function (ProcessorParams $pp, ExportCollection $ec) use (&$exportedRows): void {
                    foreach ($ec as $entity) {
                        $exportedRows[] = [
                            'name' => $entity->get('name'),
                            'accountName' => $entity->get('accountName'),
                            'account_name' => $entity->get('account_name'),
                        ];
                    }
                },
            );

            $this->assertSame([[
                'name' => 'Alice',
                'accountName' => 'Acme',
                'account_name' => 'Acme',
            ]], $exportedRows);
        }
    }

    public function testExportSelectQueryIncludesForeignKeyAttributeForRestrictedForeignScope(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('tryCheck')->willReturnMap([
            ['Account', Table::ACTION_READ, true],
        ]);
        $acl->method('getLevel')->willReturnMap([
            ['Account', Table::ACTION_READ, Table::LEVEL_TEAM],
        ]);

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('setName')->willReturnSelf();
        $attachment->method('setRole')->willReturnSelf();
        $attachment->method('setType')->willReturnSelf();
        $attachment->method('setSize')->willReturnSelf();
        $attachment->method('getId')->willReturn('att-select-1');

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

        /** @var EntityCollection<Entity> $emptyContacts */
        $emptyContacts = new EntityCollection([]);

        $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder->expects($this->never())->method('sth');
        $rdbSelectBuilder->expects($this->once())
            ->method('limit')
            ->with(0, 1000)
            ->willReturnSelf();
        $rdbSelectBuilder->expects($this->once())
            ->method('find')
            ->willReturn($emptyContacts);

        $capturedClonedQuery = null;
        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->expects($this->once())
            ->method('clone')
            ->with($this->callback(function (SelectQuery $q) use (&$capturedClonedQuery): bool {
                $capturedClonedQuery = $q;

                return true;
            }))
            ->willReturn($rdbSelectBuilder);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getNewEntity')->with('Contact')->willReturn($seed);
        $em->method('getRepositoryByClass')->with(Attachment::class)->willReturn($attachmentRepo);
        $em->method('getRDBRepository')->with('Contact')->willReturn($contactRepo);

        $capturedSearchParams = null;
        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('forUser')->willReturnSelf();
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('withAdditionalApplierClassNameList')->willReturnSelf();
        $selectBuilder->expects($this->once())
            ->method('withSearchParams')
            ->with($this->callback(function (SearchParams $sp) use (&$capturedSearchParams): bool {
                $capturedSearchParams = $sp;
                return true;
            }))
            ->willReturnSelf();
        $selectBuilder->expects($this->once())->method('withStrictAccessControl')->willReturnSelf();
        $selectBuilder->method('build')->willReturn(SelectQuery::fromRaw(['from' => 'Contact']));

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->expects($this->once())->method('create')->willReturn($selectBuilder);

        $processor = $this->createMock(Processor::class);
        $processor->expects($this->once())
            ->method('process')
            ->willReturnCallback(static function (ProcessorParams $pp, ExportCollection $ec) {
                iterator_to_array($ec);

                return Utils::streamFor("name,accountName\n");
            });

        $processorFactory = $this->createMock(ProcessorFactory::class);
        $processorFactory->method('create')->willReturn($processor);

        $paramsHandlerFactory = $this->createMock(ProcessorParamsHandlerFactory::class);
        $paramsHandlerFactory->method('isCreatable')->willReturn(false);

        $additionalLoaderFactory = $this->createMock(AdditionalFieldsLoaderFactory::class);
        $additionalLoaderFactory->method('isCreatable')->willReturn(false);

        $recordService = $this->createMock(RecordService::class);
        $recordServiceFactory = $this->createMock(RecordServiceFactory::class);
        $recordServiceFactory->method('createForUser')->willReturn($recordService);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnMap([
            [['app', 'export', 'formatDefs', 'csv', 'mimeType'], null, 'text/csv'],
            [['app', 'export', 'formatDefs', 'csv', 'fileExtension'], null, 'csv'],
        ]);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $applierProvider = $this->createMock(ApplierClassNameListProvider::class);
        $applierProvider->method('get')->willReturn([]);

        $export = new Export(
            $processorFactory,
            $paramsHandlerFactory,
            $additionalLoaderFactory,
            $selectBuilderFactory,
            $recordServiceFactory,
            $acl,
            $em,
            $metadata,
            $this->createMock(FileStorageManager::class),
            $this->createMock(ListLoadProcessor::class),
            $this->createMock(FieldUtil::class),
            $user,
            $applierProvider,
        );

        $export
            ->setParams(
                Params::create('Contact')
                    ->withAttributeList(['name', 'accountName'])
                    ->withAccessControl(true)
            )
            ->run();

        $this->assertNotNull($capturedSearchParams);
        $this->assertSame(['name', 'accountName', 'accountId'], $capturedSearchParams->getSelect());
        $this->assertNotNull($capturedClonedQuery);
        $orderList = $capturedClonedQuery->getOrder();
        $this->assertCount(1, $orderList);
        $this->assertSame('id', $orderList[0]->getExpression()->getValue());
        $this->assertSame(SelectQuery::ORDER_ASC, $orderList[0]->getDirection());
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

    public function testExportFieldListLinkFieldBlockedAndScrubbedWhenForeignScopeOrNameForbidden(): void
    {
        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getAttributeList')->willReturnMap([
            ['Contact', 'name', ['name']],
            ['Contact', 'account', ['accountId', 'accountName']],
        ]);

        // Case A: Account read = no -> drop 'account' from fieldList, drop 'accountName' from attributeList,
        // and unconditionally scrub 'accountName' on yielded rows.
        $aclNoRead = $this->createMock(Acl::class);
        $aclNoRead->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoRead->method('checkLink')->willReturn(true);
        $aclNoRead->method('checkField')->willReturn(true);
        $aclNoRead->method('tryCheck')->willReturnMap([
            ['Account', Table::ACTION_READ, true],
        ]);
        $aclNoRead->method('getLevel')->willReturnMap([
            ['Account', Table::ACTION_READ, Table::LEVEL_NO],
        ]);

        $rowA = $this->createStubEntity(
            'Contact',
            ['id' => 'c1', 'name' => 'Alice', 'accountId' => 'acc-1', 'accountName' => 'Secret Co'],
            declaredAttributeList: ['id', 'name'],
        );

        /** @var OrmCollection<Entity> $collectionA */
        $collectionA = new EntityCollection([$rowA]);

        $capturedParamsA = null;
        $rowsA = [];

        $this->runExportWithCustomSetup(
            params: Params::create('Contact')
                ->withFieldList(['name', 'account'])
                ->withAccessControl(true),
            acl: $aclNoRead,
            collection: $collectionA,
            fieldUtil: $fieldUtil,
            onProcess: static function (ProcessorParams $pp, ExportCollection $ec) use (&$capturedParamsA, &$rowsA): void {
                $capturedParamsA = $pp;
                foreach ($ec as $entity) {
                    $rowsA[] = [
                        'name' => $entity->get('name'),
                        'accountName' => $entity->get('accountName'),
                    ];
                }
            },
        );

        $this->assertNotNull($capturedParamsA);
        $this->assertSame(['name'], $capturedParamsA->getFieldList());
        $this->assertNotContains('accountName', $capturedParamsA->getAttributeList());
        $this->assertSame([['name' => 'Alice', 'accountName' => null]], $rowsA);

        // Case B: Account read = all, but Account.name forbidden by attribute ACL -> same protection.
        $aclForbiddenName = $this->createMock(Acl::class);
        $aclForbiddenName->method('getScopeForbiddenAttributeList')->willReturnMap([
            ['Contact', Table::ACTION_READ, Table::LEVEL_NO, []],
            ['Account', Table::ACTION_READ, Table::LEVEL_NO, ['name']],
        ]);
        $aclForbiddenName->method('checkLink')->willReturn(true);
        $aclForbiddenName->method('checkField')->willReturn(true);
        $aclForbiddenName->method('tryCheck')->willReturn(true);
        $aclForbiddenName->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $rowB = $this->createStubEntity(
            'Contact',
            ['id' => 'c2', 'name' => 'Bob', 'accountId' => 'acc-1', 'accountName' => 'Secret Name'],
            declaredAttributeList: ['id', 'name'],
        );

        /** @var OrmCollection<Entity> $collectionB */
        $collectionB = new EntityCollection([$rowB]);

        $capturedParamsB = null;
        $rowsB = [];

        $this->runExportWithCustomSetup(
            params: Params::create('Contact')
                ->withFieldList(['name', 'account'])
                ->withAccessControl(true),
            acl: $aclForbiddenName,
            collection: $collectionB,
            fieldUtil: $fieldUtil,
            onProcess: static function (ProcessorParams $pp, ExportCollection $ec) use (&$capturedParamsB, &$rowsB): void {
                $capturedParamsB = $pp;
                foreach ($ec as $entity) {
                    $rowsB[] = [
                        'name' => $entity->get('name'),
                        'accountName' => $entity->get('accountName'),
                    ];
                }
            },
        );

        $this->assertNotNull($capturedParamsB);
        $this->assertSame(['name'], $capturedParamsB->getFieldList());
        $this->assertNotContains('accountName', $capturedParamsB->getAttributeList());
        $this->assertSame([['name' => 'Bob', 'accountName' => null]], $rowsB);
    }

    public function testExportFieldListLinkFieldPerRowScrubsWhenForeignScopeIsRestricted(): void
    {
        $accAllowed = $this->createStubEntity('Account', ['id' => 'acc-ok', 'name' => 'Allowed Co']);
        $accDenied = $this->createStubEntity('Account', ['id' => 'acc-no', 'name' => 'Secret Co']);

        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getLevel')->willReturnMap([
            ['Account', Table::ACTION_READ, Table::LEVEL_TEAM],
        ]);
        $acl->method('checkEntityRead')->willReturnCallback(
            static fn (Entity $entity): bool => $entity->getId() === 'acc-ok'
        );

        // Simulate XLSX fieldList-only export where attributeList doesn't explicitly contain accountName.
        $row1 = $this->createStubEntity(
            'Contact',
            ['id' => 'c1', 'name' => 'Alice', 'accountId' => 'acc-ok', 'accountName' => 'Allowed Co'],
            declaredAttributeList: ['id', 'name'],
        );
        $row2 = $this->createStubEntity(
            'Contact',
            ['id' => 'c2', 'name' => 'Bob', 'accountId' => 'acc-no', 'accountName' => 'Secret Co'],
            declaredAttributeList: ['id', 'name'],
        );

        /** @var OrmCollection<Entity> $contacts */
        $contacts = new EntityCollection([$row1, $row2]);

        /** @var EntityCollection<Entity> $foundAccounts */
        $foundAccounts = new EntityCollection([$accAllowed, $accDenied]);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->once())->method('find')->willReturn($foundAccounts);

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->expects($this->once())->method('where')->willReturn($selectBuilder);

        $capturedParams = null;
        $exportedRows = [];

        $this->runExportWithCustomSetup(
            params: Params::create('Contact')
                ->withFieldList(['name', 'account'])
                ->withAttributeList(['name'])
                ->withAccessControl(true),
            acl: $acl,
            collection: $contacts,
            rdbRepositories: ['Account' => $accountRepo],
            onProcess: static function (ProcessorParams $pp, ExportCollection $ec) use (&$capturedParams, &$exportedRows): void {
                $capturedParams = $pp;
                foreach ($ec as $entity) {
                    $exportedRows[] = [
                        'name' => $entity->get('name'),
                        'accountName' => $entity->get('accountName'),
                    ];
                }
            },
        );

        $this->assertNotNull($capturedParams);
        $this->assertSame(['name', 'account'], $capturedParams->getFieldList());
        $this->assertSame([
            ['name' => 'Alice', 'accountName' => 'Allowed Co'],
            ['name' => 'Bob', 'accountName' => null],
        ], $exportedRows);
    }

    public function testExportDeclaredForeignArrayExpressionWithNonWhitespaceLiterals(): void
    {
        $defs = $this->createContactAccountUserDefs();

        // 1. Permitted user / admin keeps assignedUserName with ['lastName', ', ', 'firstName'].
        $aclPermitted = $this->createPermissiveContactAcl();

        $capturedPermitted = $this->runExportAndCaptureProcessorParamsWithDefs(
            params: Params::create('Contact')
                ->withAttributeList(['name', 'assignedUserName', 'literalOnlyForeign'])
                ->withFieldList(['name', 'assignedUser'])
                ->withAccessControl(true),
            acl: $aclPermitted,
            defs: $defs,
        );

        $this->assertSame(['name', 'assignedUserName'], $capturedPermitted->getAttributeList());
        $this->assertSame(['name', 'assignedUser'], $capturedPermitted->getFieldList());

        // 2. Without access control (admin/system export) also keeps assignedUserName and blocks literal-only expression.
        $aclNoAc = $this->createMock(Acl::class);
        $aclNoAc->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclNoAc->method('getScopeRestrictedFieldList')->willReturn([]);

        $capturedNoAc = $this->runExportAndCaptureProcessorParamsWithDefs(
            params: Params::create('Contact')
                ->withAttributeList(['name', 'assignedUserName', 'literalOnlyForeign'])
                ->withFieldList(['name', 'assignedUser'])
                ->withAccessControl(false),
            acl: $aclNoAc,
            defs: $defs,
        );

        $this->assertSame(['name', 'assignedUserName'], $capturedNoAc->getAttributeList());
        $this->assertSame(['name', 'assignedUser'], $capturedNoAc->getFieldList());

        // 3. Forbidden lastName or firstName on User still blocks assignedUserName and assignedUser field.
        foreach (['lastName', 'firstName'] as $forbiddenPart) {
            $aclForbidden = $this->createMock(Acl::class);
            $aclForbidden->method('getScopeForbiddenAttributeList')->willReturnMap([
                ['Contact', Table::ACTION_READ, Table::LEVEL_NO, []],
                ['User', Table::ACTION_READ, Table::LEVEL_NO, [$forbiddenPart]],
            ]);
            $aclForbidden->method('checkLink')->willReturn(true);
            $aclForbidden->method('checkField')->willReturn(true);
            $aclForbidden->method('tryCheck')->willReturn(true);
            $aclForbidden->method('getLevel')->willReturn(Table::LEVEL_ALL);

            $capturedForbidden = $this->runExportAndCaptureProcessorParamsWithDefs(
                params: Params::create('Contact')
                    ->withAttributeList(['name', 'assignedUserName'])
                    ->withFieldList(['name', 'assignedUser'])
                    ->withAccessControl(true),
                acl: $aclForbidden,
                defs: $defs,
            );

            $this->assertSame(['name'], $capturedForbidden->getAttributeList());
            $this->assertSame(['name'], $capturedForbidden->getFieldList());
        }
    }

    public function testExportDeclaredForeignArrayExpressionRejectsIdentifierLikeUnknownTokens(): void
    {
        $defs = $this->createContactAccountUserDefs();

        // 1. With access control enabled: valid separator ['lastName', ', ', 'firstName'] allowed,
        //    identifier-like unknown tokens & non-string parts fail closed and are scrubbed on rows.
        $acl = $this->createPermissiveContactAcl();

        $row = $this->createStubEntity(
            'Contact',
            [
                'id' => 'c-arr-1',
                'name' => 'Alice',
                'assignedUserId' => 'u-1',
                'assignedUserName' => 'Doe, Jane',
                'sneakySqlColumnForeign' => 'Jane secret_value',
                'unknownAttrForeign' => 'Jane unknown_value',
                'nonStringPartForeign' => 'Jane 123',
            ],
            declaredAttributeList: ['id', 'name'],
        );

        /** @var OrmCollection<Entity> $contacts */
        $contacts = new EntityCollection([$row]);

        $captured = null;
        $exportedRows = [];

        $this->runExportWithCustomSetup(
            params: Params::create('Contact')
                ->withAttributeList([
                    'name',
                    'assignedUserName',
                    'sneakySqlColumnForeign',
                    'unknownAttrForeign',
                    'nonStringPartForeign',
                ])
                ->withAccessControl(true),
            acl: $acl,
            collection: $contacts,
            onProcess: static function (ProcessorParams $pp, ExportCollection $ec) use (&$captured, &$exportedRows): void {
                $captured = $pp;
                foreach ($ec as $entity) {
                    $exportedRows[] = [
                        'name' => $entity->get('name'),
                        'assignedUserName' => $entity->get('assignedUserName'),
                        'sneakySqlColumnForeign' => $entity->get('sneakySqlColumnForeign'),
                        'unknownAttrForeign' => $entity->get('unknownAttrForeign'),
                        'nonStringPartForeign' => $entity->get('nonStringPartForeign'),
                    ];
                }
            },
            defs: $defs,
        );

        $this->assertNotNull($captured);
        $this->assertSame(['name', 'assignedUserName'], $captured->getAttributeList());
        $this->assertSame([[
            'name' => 'Alice',
            'assignedUserName' => 'Doe, Jane',
            'sneakySqlColumnForeign' => null,
            'unknownAttrForeign' => null,
            'nonStringPartForeign' => null,
        ]], $exportedRows);

        // 2. Without access control (admin/system export): still rejects unknown identifier tokens.
        $aclNoAc = $this->createMock(Acl::class);
        $aclNoAc->method('getScopeRestrictedAttributeList')->willReturn([]);
        $aclNoAc->method('getScopeRestrictedFieldList')->willReturn([]);

        $capturedNoAc = $this->runExportAndCaptureProcessorParamsWithDefs(
            params: Params::create('Contact')
                ->withAttributeList([
                    'name',
                    'assignedUserName',
                    'sneakySqlColumnForeign',
                    'unknownAttrForeign',
                    'nonStringPartForeign',
                ])
                ->withAccessControl(false),
            acl: $aclNoAc,
            defs: $defs,
        );

        $this->assertSame(['name', 'assignedUserName'], $capturedNoAc->getAttributeList());
    }

    public function testExportEnforcesSubAttributeAclAndPerRowScrubbingOnHasOneDynamicForeignFields(): void
    {
        $defs = $this->createOpportunityLeadRelationDefs(withOriginalLeadIdAttribute: true);

        $fieldUtil = $this->createMock(FieldUtil::class);
        $fieldUtil->method('getAttributeList')->willReturnCallback(
            static fn (string $entityType, string $field): array => match ([$entityType, $field]) {
                ['Opportunity', 'name'] => ['name'],
                ['Opportunity', 'originalLead'] => ['originalLeadId', 'originalLeadName'],
                ['Lead', 'name'] => ['name'],
                ['Lead', 'billingAddress'] => ['billingAddressStreet', 'billingAddressCity'],
                default => [$field],
            }
        );

        // 1. Partially forbidden composite sub-attribute on HAS_ONE relation:
        //    Lead.billingAddressCity forbidden -> excluded from attributeList and scrubbed on rows.
        $aclPartial = $this->createMock(Acl::class);
        $aclPartial->method('getScopeForbiddenAttributeList')->willReturnMap([
            ['Opportunity', Table::ACTION_READ, Table::LEVEL_NO, []],
            ['Lead', Table::ACTION_READ, Table::LEVEL_NO, ['billingAddressCity']],
        ]);
        $aclPartial->method('checkLink')->willReturn(true);
        $aclPartial->method('checkField')->willReturn(true);
        $aclPartial->method('tryCheck')->willReturn(true);
        $aclPartial->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $rowPartial = $this->createStubEntity(
            'Opportunity',
            [
                'id' => 'opp-1',
                'name' => 'Deal 1',
                'originalLeadId' => 'lead-1',
                'originalLead_billingAddressStreet' => '10 Lead Rd',
                'originalLead_billingAddressCity' => 'Secret City',
            ],
            declaredAttributeList: ['id', 'name', 'originalLeadId', 'originalLeadName'],
        );

        /** @var OrmCollection<Entity> $partialCollection */
        $partialCollection = new EntityCollection([$rowPartial]);

        $capturedPartial = null;
        $partialRows = [];

        $this->runExportWithCustomSetup(
            params: Params::create('Opportunity')
                ->withFieldList(['name', 'originalLead_billingAddress'])
                ->withAccessControl(true),
            acl: $aclPartial,
            collection: $partialCollection,
            fieldUtil: $fieldUtil,
            onProcess: static function (ProcessorParams $pp, ExportCollection $ec) use (&$capturedPartial, &$partialRows): void {
                $capturedPartial = $pp;
                foreach ($ec as $entity) {
                    $partialRows[] = [
                        'name' => $entity->get('name'),
                        'originalLead_billingAddressStreet' => $entity->get('originalLead_billingAddressStreet'),
                        'originalLead_billingAddressCity' => $entity->get('originalLead_billingAddressCity'),
                    ];
                }
            },
            defs: $defs,
        );

        $this->assertNotNull($capturedPartial);
        $this->assertSame(['name', 'originalLead_billingAddressStreet'], $capturedPartial->getAttributeList());
        $this->assertSame(['name', 'originalLead_billingAddress'], $capturedPartial->getFieldList());
        $this->assertSame([[
            'name' => 'Deal 1',
            'originalLead_billingAddressStreet' => '10 Lead Rd',
            'originalLead_billingAddressCity' => null,
        ]], $partialRows);

        // 2. ALL composite sub-attributes forbidden on HAS_ONE relation -> dropped from fieldList too & scrubbed.
        $aclAllForbidden = $this->createMock(Acl::class);
        $aclAllForbidden->method('getScopeForbiddenAttributeList')->willReturnMap([
            ['Opportunity', Table::ACTION_READ, Table::LEVEL_NO, []],
            ['Lead', Table::ACTION_READ, Table::LEVEL_NO, ['billingAddressStreet', 'billingAddressCity']],
        ]);
        $aclAllForbidden->method('checkLink')->willReturn(true);
        $aclAllForbidden->method('checkField')->willReturn(true);
        $aclAllForbidden->method('tryCheck')->willReturn(true);
        $aclAllForbidden->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $rowAllForbidden = $this->createStubEntity(
            'Opportunity',
            [
                'id' => 'opp-2',
                'name' => 'Deal 2',
                'originalLeadId' => 'lead-1',
                'originalLead_billingAddressStreet' => 'Secret St',
                'originalLead_billingAddressCity' => 'Secret City',
            ],
            declaredAttributeList: ['id', 'name', 'originalLeadId', 'originalLeadName'],
        );

        /** @var OrmCollection<Entity> $allForbiddenCollection */
        $allForbiddenCollection = new EntityCollection([$rowAllForbidden]);

        $capturedAllForbidden = null;
        $allForbiddenRows = [];

        $this->runExportWithCustomSetup(
            params: Params::create('Opportunity')
                ->withFieldList(['name', 'originalLead_billingAddress'])
                ->withAccessControl(true),
            acl: $aclAllForbidden,
            collection: $allForbiddenCollection,
            fieldUtil: $fieldUtil,
            onProcess: static function (ProcessorParams $pp, ExportCollection $ec) use (&$capturedAllForbidden, &$allForbiddenRows): void {
                $capturedAllForbidden = $pp;
                foreach ($ec as $entity) {
                    $allForbiddenRows[] = [
                        'name' => $entity->get('name'),
                        'originalLead_billingAddressStreet' => $entity->get('originalLead_billingAddressStreet'),
                        'originalLead_billingAddressCity' => $entity->get('originalLead_billingAddressCity'),
                    ];
                }
            },
            defs: $defs,
        );

        $this->assertNotNull($capturedAllForbidden);
        $this->assertSame(['name'], $capturedAllForbidden->getAttributeList());
        $this->assertSame(['name'], $capturedAllForbidden->getFieldList());
        $this->assertSame([[
            'name' => 'Deal 2',
            'originalLead_billingAddressStreet' => null,
            'originalLead_billingAddressCity' => null,
        ]], $allForbiddenRows);

        // 3. Restricted foreign scope (LEVEL_TEAM & LEVEL_OWN) on HAS_ONE dynamic foreign field:
        //    per-row scrubbing works even when fieldList-only export does not list expanded attributes explicitly.
        foreach ([Table::LEVEL_TEAM, Table::LEVEL_OWN] as $restrictedLevel) {
            $leadAllowed = $this->createStubEntity('Lead', ['id' => 'lead-ok', 'name' => 'Allowed Lead']);
            $leadDenied = $this->createStubEntity('Lead', ['id' => 'lead-no', 'name' => 'Secret Lead']);

            $aclRestricted = $this->createMock(Acl::class);
            $aclRestricted->method('getScopeForbiddenAttributeList')->willReturn([]);
            $aclRestricted->method('checkLink')->willReturn(true);
            $aclRestricted->method('checkField')->willReturn(true);
            $aclRestricted->method('tryCheck')->willReturn(true);
            $aclRestricted->method('getLevel')->willReturnMap([
                ['Lead', Table::ACTION_READ, $restrictedLevel],
            ]);
            $aclRestricted->method('checkEntityRead')->willReturnCallback(
                static fn (Entity $entity): bool => $entity->getId() === 'lead-ok'
            );

            $oppAllowed = $this->createStubEntity(
                'Opportunity',
                [
                    'id' => 'opp-ok',
                    'name' => 'Allowed Deal',
                    'originalLeadId' => 'lead-ok',
                    'originalLead_billingAddressStreet' => '1 Open St',
                    'originalLead_billingAddressCity' => 'Boston',
                ],
                declaredAttributeList: ['id', 'name'],
            );
            $oppDenied = $this->createStubEntity(
                'Opportunity',
                [
                    'id' => 'opp-no',
                    'name' => 'Denied Deal',
                    'originalLeadId' => 'lead-no',
                    'originalLead_billingAddressStreet' => '99 Secret St',
                    'originalLead_billingAddressCity' => 'Classified',
                ],
                declaredAttributeList: ['id', 'name'],
            );

            /** @var OrmCollection<Entity> $opps */
            $opps = new EntityCollection([$oppAllowed, $oppDenied]);
            /** @var EntityCollection<Entity> $foundLeads */
            $foundLeads = new EntityCollection([$leadAllowed, $leadDenied]);

            $leadSelectBuilder = $this->createMock(RDBSelectBuilder::class);
            $leadSelectBuilder->expects($this->once())->method('find')->willReturn($foundLeads);

            $leadRepo = $this->createMock(RDBRepository::class);
            $leadRepo->expects($this->once())
                ->method('where')
                ->with($this->callback(static function (mixed $clause): bool {
                    if (!is_array($clause) || !isset($clause['id']) || !is_array($clause['id'])) {
                        return false;
                    }

                    $ids = $clause['id'];
                    sort($ids);

                    return $ids === ['lead-no', 'lead-ok'];
                }))
                ->willReturn($leadSelectBuilder);

            $exportedRows = [];

            $this->runExportWithCustomSetup(
                params: Params::create('Opportunity')
                    ->withFieldList(['name', 'originalLead_billingAddress'])
                    ->withAttributeList(['name'])
                    ->withAccessControl(true),
                acl: $aclRestricted,
                collection: $opps,
                fieldUtil: $fieldUtil,
                rdbRepositories: ['Lead' => $leadRepo],
                onProcess: static function (ProcessorParams $pp, ExportCollection $ec) use (&$exportedRows): void {
                    foreach ($ec as $entity) {
                        $exportedRows[] = [
                            'name' => $entity->get('name'),
                            'originalLead_billingAddressStreet' => $entity->get('originalLead_billingAddressStreet'),
                            'originalLead_billingAddressCity' => $entity->get('originalLead_billingAddressCity'),
                        ];
                    }
                },
                defs: $defs,
            );

            $this->assertSame([
                [
                    'name' => 'Allowed Deal',
                    'originalLead_billingAddressStreet' => '1 Open St',
                    'originalLead_billingAddressCity' => 'Boston',
                ],
                [
                    'name' => 'Denied Deal',
                    'originalLead_billingAddressStreet' => null,
                    'originalLead_billingAddressCity' => null,
                ],
            ], $exportedRows, "HAS_ONE dynamic foreign field must be scrubbed per-row for '$restrictedLevel'.");
        }

        // 4. HAS_ONE relation missing `$relation . 'Id'` key attribute in entity defs under restricted scope:
        //    must fail closed (unconditionallyDeny=true, scrub rows) without enabling per-row foreign lookup/paging.
        $defsNoKey = $this->createOpportunityLeadRelationDefs(withOriginalLeadIdAttribute: false);

        $aclTeamNoKey = $this->createMock(Acl::class);
        $aclTeamNoKey->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclTeamNoKey->method('checkLink')->willReturn(true);
        $aclTeamNoKey->method('checkField')->willReturn(true);
        $aclTeamNoKey->method('tryCheck')->willReturn(true);
        $aclTeamNoKey->method('getLevel')->willReturnMap([
            ['Lead', Table::ACTION_READ, Table::LEVEL_TEAM],
        ]);
        $aclTeamNoKey->expects($this->never())->method('checkEntityRead');

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('setName')->willReturnSelf();
        $attachment->method('setRole')->willReturnSelf();
        $attachment->method('setType')->willReturnSelf();
        $attachment->method('setSize')->willReturnSelf();
        $attachment->method('getId')->willReturn('att-nokey-1');

        $attachmentRepo = $this->createMock(RDBRepository::class);
        $attachmentRepo->method('getNew')->willReturn($attachment);

        $oppNoKeyRow = $this->createStubEntity(
            'Opportunity',
            [
                'id' => 'opp-nk-1',
                'name' => 'Deal NoKey',
                'originalLead_name' => 'Secret Lead Name',
            ],
            declaredAttributeList: ['id', 'name'],
        );

        /** @var EntityCollection<Entity> $noKeyCollection */
        $noKeyCollection = new EntityCollection([$oppNoKeyRow]);

        $oppSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $oppSelectBuilder->expects($this->once())->method('sth')->willReturnSelf();
        $oppSelectBuilder->expects($this->never())->method('limit');
        $oppSelectBuilder->expects($this->once())->method('find')->willReturn($noKeyCollection);

        $oppRepo = $this->createMock(RDBRepository::class);
        $oppRepo->expects($this->once())->method('clone')->willReturn($oppSelectBuilder);

        $leadRepoUnused = $this->createMock(RDBRepository::class);
        $leadRepoUnused->expects($this->never())->method('where');

        $seedOpp = $this->createMock(Entity::class);
        $seedOpp->method('getEntityType')->willReturn('Opportunity');
        $seedOpp->method('getAttributeType')->willReturnCallback(
            static fn (string $attr): ?string => $defsNoKey->getEntity('Opportunity')->hasAttribute($attr)
                ? $defsNoKey->getEntity('Opportunity')->getAttribute($attr)->getType()
                : null
        );

        $emNoKey = $this->createMock(EntityManager::class);
        $emNoKey->method('getDefs')->willReturn($defsNoKey);
        $emNoKey->method('getNewEntity')->with('Opportunity')->willReturn($seedOpp);
        $emNoKey->method('getRepositoryByClass')->with(Attachment::class)->willReturn($attachmentRepo);
        $emNoKey->method('getRDBRepository')->willReturnMap([
            ['Opportunity', $oppRepo],
            ['Lead', $leadRepoUnused],
        ]);

        $sbNoKey = $this->createMock(SelectBuilder::class);
        $sbNoKey->method('forUser')->willReturnSelf();
        $sbNoKey->method('from')->willReturnSelf();
        $sbNoKey->method('withAdditionalApplierClassNameList')->willReturnSelf();
        $sbNoKey->method('withSearchParams')->willReturnSelf();
        $sbNoKey->method('withStrictAccessControl')->willReturnSelf();
        $sbNoKey->method('build')->willReturn(SelectQuery::fromRaw(['from' => 'Opportunity']));

        $sbFactoryNoKey = $this->createMock(SelectBuilderFactory::class);
        $sbFactoryNoKey->expects($this->once())->method('create')->willReturn($sbNoKey);

        $noKeyRows = [];
        $processorNoKey = $this->createMock(Processor::class);
        $processorNoKey->expects($this->once())
            ->method('process')
            ->willReturnCallback(static function (ProcessorParams $pp, ExportCollection $ec) use (&$noKeyRows) {
                foreach ($ec as $entity) {
                    $noKeyRows[] = [
                        'name' => $entity->get('name'),
                        'originalLead_name' => $entity->get('originalLead_name'),
                    ];
                }

                return Utils::streamFor("name\n");
            });

        $processorFactoryNoKey = $this->createMock(ProcessorFactory::class);
        $processorFactoryNoKey->method('create')->willReturn($processorNoKey);

        $paramsHandlerFactoryNoKey = $this->createMock(ProcessorParamsHandlerFactory::class);
        $paramsHandlerFactoryNoKey->method('isCreatable')->willReturn(false);

        $additionalLoaderFactoryNoKey = $this->createMock(AdditionalFieldsLoaderFactory::class);
        $additionalLoaderFactoryNoKey->method('isCreatable')->willReturn(false);

        $recordServiceFactoryNoKey = $this->createMock(RecordServiceFactory::class);
        $recordServiceFactoryNoKey->method('createForUser')->willReturn($this->createMock(RecordService::class));

        $metadataNoKey = $this->createMock(Metadata::class);
        $metadataNoKey->method('get')->willReturnMap([
            [['app', 'export', 'formatDefs', 'csv', 'mimeType'], null, 'text/csv'],
            [['app', 'export', 'formatDefs', 'csv', 'fileExtension'], null, 'csv'],
        ]);

        $userNoKey = $this->createMock(User::class);
        $userNoKey->method('getId')->willReturn('user-1');

        $applierProviderNoKey = $this->createMock(ApplierClassNameListProvider::class);
        $applierProviderNoKey->method('get')->willReturn([]);

        $exportNoKey = new Export(
            $processorFactoryNoKey,
            $paramsHandlerFactoryNoKey,
            $additionalLoaderFactoryNoKey,
            $sbFactoryNoKey,
            $recordServiceFactoryNoKey,
            $aclTeamNoKey,
            $emNoKey,
            $metadataNoKey,
            $this->createMock(FileStorageManager::class),
            $this->createMock(ListLoadProcessor::class),
            $fieldUtil,
            $userNoKey,
            $applierProviderNoKey,
        );

        $exportNoKey
            ->setParams(
                Params::create('Opportunity')
                    ->withAttributeList(['name', 'originalLead_name'])
                    ->withAccessControl(true)
            )
            ->run();

        $this->assertSame([[
            'name' => 'Deal NoKey',
            'originalLead_name' => null,
        ]], $noKeyRows);
    }

    public function testExportRejectsHasManyAndManyManyDynamicForeignReferences(): void
    {
        $defs = $this->createOpportunityLeadRelationDefs(withOriginalLeadIdAttribute: true);
        $acl = $this->createPermissiveContactAcl();

        $row = $this->createStubEntity(
            'Opportunity',
            [
                'id' => 'opp-hm-1',
                'name' => 'Deal HM',
                'contacts_name' => 'Leak Contact',
                'contacts.name' => 'Leak Contact Dot',
                'teams_name' => 'Leak Team',
                'teams.name' => 'Leak Team Dot',
                'parent_name' => 'Leak Parent',
            ],
            declaredAttributeList: ['id', 'name'],
        );

        /** @var OrmCollection<Entity> $opps */
        $opps = new EntityCollection([$row]);

        $captured = null;
        $exportedRows = [];

        $this->runExportWithCustomSetup(
            params: Params::create('Opportunity')
                ->withAttributeList([
                    'name',
                    'contacts_name',
                    'contacts.name',
                    'teams_name',
                    'teams.name',
                    'parent_name',
                ])
                ->withFieldList([
                    'name',
                    'contacts_name',
                    'contacts.name',
                    'teams_name',
                    'teams.name',
                    'parent_name',
                ])
                ->withAccessControl(true),
            acl: $acl,
            collection: $opps,
            onProcess: static function (ProcessorParams $pp, ExportCollection $ec) use (&$captured, &$exportedRows): void {
                $captured = $pp;
                foreach ($ec as $entity) {
                    $exportedRows[] = [
                        'name' => $entity->get('name'),
                        'contacts_name' => $entity->get('contacts_name'),
                        'contacts.name' => $entity->get('contacts.name'),
                        'teams_name' => $entity->get('teams_name'),
                        'teams.name' => $entity->get('teams.name'),
                        'parent_name' => $entity->get('parent_name'),
                    ];
                }
            },
            defs: $defs,
        );

        $this->assertNotNull($captured);
        $this->assertSame(['name'], $captured->getAttributeList());
        $this->assertSame(['name'], $captured->getFieldList());
        $this->assertSame([[
            'name' => 'Deal HM',
            'contacts_name' => null,
            'contacts.name' => null,
            'teams_name' => null,
            'teams.name' => null,
            'parent_name' => null,
        ]], $exportedRows);
    }

    public function testExportPopulateForeignReadCacheFailsClosedOnNotImplementedException(): void
    {
        $acc = $this->createStubEntity('Account', ['id' => 'acc-1', 'name' => 'Secret Co']);

        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('tryCheck')->willReturnMap([
            ['Account', Table::ACTION_READ, true],
        ]);
        $acl->method('getLevel')->willReturnMap([
            ['Account', Table::ACTION_READ, Table::LEVEL_TEAM],
        ]);
        $acl->expects($this->once())
            ->method('checkEntityRead')
            ->with($acc)
            ->willThrowException(new NotImplemented('No entity read checker.'));

        $row = $this->createStubEntity('Contact', [
            'id' => 'c-ni-1',
            'name' => 'Alice',
            'accountId' => 'acc-1',
            'accountName' => 'Secret Co',
            'account_name' => 'Secret Co',
        ]);

        /** @var OrmCollection<Entity> $contacts */
        $contacts = new EntityCollection([$row]);
        /** @var EntityCollection<Entity> $foundAccounts */
        $foundAccounts = new EntityCollection([$acc]);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->once())->method('find')->willReturn($foundAccounts);

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->expects($this->once())->method('where')->willReturn($selectBuilder);

        $exportedRows = [];

        $this->runExportWithCustomSetup(
            params: Params::create('Contact')
                ->withAttributeList(['name', 'accountName', 'account_name'])
                ->withAccessControl(true),
            acl: $acl,
            collection: $contacts,
            rdbRepositories: ['Account' => $accountRepo],
            onProcess: static function (ProcessorParams $pp, ExportCollection $ec) use (&$exportedRows): void {
                foreach ($ec as $entity) {
                    $exportedRows[] = [
                        'name' => $entity->get('name'),
                        'accountName' => $entity->get('accountName'),
                        'account_name' => $entity->get('account_name'),
                    ];
                }
            },
        );

        $this->assertSame([[
            'name' => 'Alice',
            'accountName' => null,
            'account_name' => null,
        ]], $exportedRows);
    }

    public function testExportWithRestrictedForeignScopeUsesDeterministicKeysetPagingWithoutOpenCursor(): void
    {
        $totalRows = 1005;
        $allContactRows = [];
        $accountsById = [];

        for ($i = 1; $i <= $totalRows; $i++) {
            $padded = sprintf('%04d', $i);
            $accId = 'acc-' . $padded;
            $allowed = ($i % 2 === 1);
            $accountsById[$accId] = $this->createLightEntity('Account', [
                'id' => $accId,
                'name' => 'Account ' . $i,
            ]);
            $allContactRows[] = [
                'id' => 'c-' . $padded,
                'name' => 'Contact ' . $i,
                'accountId' => $accId,
                'accountName' => $allowed ? 'Allowed ' . $i : 'Secret ' . $i,
            ];
        }

        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('tryCheck')->willReturnMap([
            ['Account', Table::ACTION_READ, true],
        ]);
        $acl->method('getLevel')->willReturnMap([
            ['Account', Table::ACTION_READ, Table::LEVEL_TEAM],
        ]);
        $acl->method('checkEntityRead')->willReturnCallback(
            static function (Entity $entity): bool {
                $num = (int) substr($entity->getId(), 4);

                return $num % 2 === 1;
            }
        );

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('setName')->willReturnSelf();
        $attachment->method('setRole')->willReturnSelf();
        $attachment->method('setType')->willReturnSelf();
        $attachment->method('setSize')->willReturnSelf();
        $attachment->method('getId')->willReturn('att-paged-keyset');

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

        $pageCalls = [];
        $clonedOrders = [];
        $events = [];

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('clone')->willReturnCallback(
            function (SelectQuery $clonedQuery) use (&$pageCalls, &$clonedOrders, &$events, $allContactRows): RDBSelectBuilder {
                $orderList = $clonedQuery->getOrder();
                $clonedOrders[] = array_map(
                    static fn ($o): array => [$o->getExpression()->getValue(), $o->getDirection()],
                    $orderList
                );

                $offset = 0;
                $limit = null;
                $whereClause = null;

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->expects($this->never())->method('sth');
                $builder->method('where')
                    ->willReturnCallback(
                        static function (mixed $clause) use (&$whereClause, $builder): RDBSelectBuilder {
                            $whereClause = $clause;

                            return $builder;
                        }
                    );
                $builder->expects($this->once())
                    ->method('limit')
                    ->willReturnCallback(
                        static function (?int $o, ?int $l) use (&$offset, &$limit, $builder): RDBSelectBuilder {
                            $offset = $o ?? 0;
                            $limit = $l;

                            return $builder;
                        }
                    );
                $builder->expects($this->once())
                    ->method('find')
                    ->willReturnCallback(
                        function () use (&$pageCalls, &$events, &$offset, &$limit, &$whereClause, $allContactRows): EntityCollection {
                            $events[] = "page-open:$offset:" . (string) $limit;
                            $pageCalls[] = [
                                'offset' => $offset,
                                'limit' => $limit,
                                'where' => $whereClause,
                            ];

                            $filtered = $allContactRows;

                            if (is_array($whereClause) && isset($whereClause['id>']) && is_string($whereClause['id>'])) {
                                $cursor = $whereClause['id>'];
                                $filtered = array_values(array_filter(
                                    $filtered,
                                    static fn (array $row): bool => $row['id'] > $cursor
                                ));
                            }

                            $sliceRows = array_slice($filtered, $offset, $limit);
                            $slice = array_map(
                                fn (array $row): Entity => $this->createLightEntity('Contact', $row),
                                $sliceRows
                            );
                            // Buffered find() exhausts and closes the DB statement before returning.
                            $events[] = "page-close:$offset:" . (string) $limit;

                            /** @var EntityCollection<Entity> */
                            return new EntityCollection($slice);
                        }
                    );

                return $builder;
            }
        );

        $foreignQueryBatches = [];
        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->method('where')->willReturnCallback(
            function (mixed $clause) use (&$events, &$foreignQueryBatches, $accountsById): RDBSelectBuilder {
                $this->assertIsArray($clause);
                $ids = $clause['id'] ?? [];
                $events[] = 'foreign-query:' . count($ids);
                $foreignQueryBatches[] = $ids;

                $found = [];
                foreach ($ids as $id) {
                    if (isset($accountsById[$id])) {
                        $found[] = $accountsById[$id];
                    }
                }

                /** @var EntityCollection<Entity> $foundCollection */
                $foundCollection = new EntityCollection($found);

                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->expects($this->once())->method('find')->willReturn($foundCollection);

                return $sb;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getNewEntity')->with('Contact')->willReturn($seed);
        $em->method('getRepositoryByClass')->with(Attachment::class)->willReturn($attachmentRepo);
        $em->method('getRDBRepository')->willReturnMap([
            ['Contact', $contactRepo],
            ['Account', $accountRepo],
        ]);

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('forUser')->willReturnSelf();
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('withAdditionalApplierClassNameList')->willReturnSelf();
        $selectBuilder->method('withSearchParams')->willReturnSelf();
        $selectBuilder->method('withStrictAccessControl')->willReturnSelf();
        // Empty orderBy on input query -> createPagedCollection must enforce deterministic ORDER BY id ASC.
        $selectBuilder->method('build')->willReturn(SelectQuery::fromRaw(['from' => 'Contact']));

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->expects($this->once())->method('create')->willReturn($selectBuilder);

        $exportedRows = [];
        $processor = $this->createMock(Processor::class);
        $processor->expects($this->once())
            ->method('process')
            ->willReturnCallback(static function (ProcessorParams $pp, ExportCollection $ec) use (&$exportedRows) {
                foreach ($ec as $entity) {
                    $exportedRows[] = [
                        'name' => $entity->get('name'),
                        'accountName' => $entity->get('accountName'),
                    ];
                }

                return Utils::streamFor("name,accountName\n");
            });

        $processorFactory = $this->createMock(ProcessorFactory::class);
        $processorFactory->method('create')->willReturn($processor);

        $paramsHandlerFactory = $this->createMock(ProcessorParamsHandlerFactory::class);
        $paramsHandlerFactory->method('isCreatable')->willReturn(false);

        $additionalLoaderFactory = $this->createMock(AdditionalFieldsLoaderFactory::class);
        $additionalLoaderFactory->method('isCreatable')->willReturn(false);

        $recordService = $this->createMock(RecordService::class);
        $recordServiceFactory = $this->createMock(RecordServiceFactory::class);
        $recordServiceFactory->method('createForUser')->willReturn($recordService);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnMap([
            [['app', 'export', 'formatDefs', 'csv', 'mimeType'], null, 'text/csv'],
            [['app', 'export', 'formatDefs', 'csv', 'fileExtension'], null, 'csv'],
        ]);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $applierProvider = $this->createMock(ApplierClassNameListProvider::class);
        $applierProvider->method('get')->willReturn([]);

        $export = new Export(
            $processorFactory,
            $paramsHandlerFactory,
            $additionalLoaderFactory,
            $selectBuilderFactory,
            $recordServiceFactory,
            $acl,
            $em,
            $metadata,
            $this->createMock(FileStorageManager::class),
            $this->createMock(ListLoadProcessor::class),
            $this->createMock(FieldUtil::class),
            $user,
            $applierProvider,
        );

        $export
            ->setParams(
                Params::create('Contact')
                    ->withAttributeList(['name', 'accountName'])
                    ->withAccessControl(true)
            )
            ->run();

        // Deterministic ORDER BY id ASC enforced on every page clone.
        $this->assertSame([
            [['id', SelectQuery::ORDER_ASC]],
            [['id', SelectQuery::ORDER_ASC]],
        ], $clonedOrders);

        // Keyset pagination: offset is always 0, second page uses id > 'c-1000'.
        $this->assertSame([
            ['offset' => 0, 'limit' => 1000, 'where' => null],
            ['offset' => 0, 'limit' => 1000, 'where' => ['id>' => 'c-1000']],
        ], $pageCalls);

        // Each buffered DB cursor closes completely BEFORE any foreign-query executes.
        $this->assertSame([
            'page-open:0:1000',
            'page-close:0:1000',
            'foreign-query:200',
            'foreign-query:200',
            'foreign-query:200',
            'foreign-query:200',
            'foreign-query:200',
            'page-open:0:1000',
            'page-close:0:1000',
            'foreign-query:5',
        ], $events);
        $this->assertCount(6, $foreignQueryBatches);
        $this->assertCount(200, $foreignQueryBatches[0]);
        $this->assertCount(5, $foreignQueryBatches[5]);
        $this->assertCount($totalRows, $exportedRows);

        for ($i = 1; $i <= $totalRows; $i++) {
            $expectedAccountName = ($i % 2 === 1) ? 'Allowed ' . $i : null;
            $this->assertSame('Contact ' . $i, $exportedRows[$i - 1]['name']);
            $this->assertSame($expectedAccountName, $exportedRows[$i - 1]['accountName']);
        }
    }

    public function testExportPagedCollectionSupportsDescKeysetNonZeroBaseOffsetAndNonIdOrder(): void
    {
        $totalRows = 1060;
        $accountsById = [];

        for ($i = 1; $i <= $totalRows; $i++) {
            $padded = sprintf('%04d', $i);
            $accId = 'acc-' . $padded;
            $accountsById[$accId] = $this->createLightEntity('Account', [
                'id' => $accId,
                'name' => 'Account ' . $i,
            ]);
        }

        $createContactRows = static function (bool $descending = false) use ($totalRows): array {
            $list = [];
            for ($i = 1; $i <= $totalRows; $i++) {
                $padded = sprintf('%04d', $i);
                $list[] = [
                    'id' => 'c-' . $padded,
                    'name' => 'Contact ' . $padded,
                    'accountId' => 'acc-' . $padded,
                    'accountName' => 'Allowed ' . $i,
                ];
            }

            return $descending ? array_reverse($list) : $list;
        };

        /**
         * @param array<int, array<string, string>> $sourceRows
         * @return array{
         *     pageCalls: array<int, array{offset: int, limit: ?int, where: mixed}>,
         *     clonedOrders: array<int, array<int, array{string, string}>>,
         *     exportedNames: array<int, mixed>,
         * }
         */
        $runPagingScenario = function (SelectQuery $inputQuery, array $sourceRows) use ($accountsById): array {
            $acl = $this->createMock(Acl::class);
            $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
            $acl->method('checkLink')->willReturn(true);
            $acl->method('checkField')->willReturn(true);
            $acl->method('tryCheck')->willReturnMap([
                ['Account', Table::ACTION_READ, true],
            ]);
            $acl->method('getLevel')->willReturnMap([
                ['Account', Table::ACTION_READ, Table::LEVEL_TEAM],
            ]);
            $acl->method('checkEntityRead')->willReturn(true);

            $attachment = $this->createMock(Attachment::class);
            $attachment->method('setName')->willReturnSelf();
            $attachment->method('setRole')->willReturnSelf();
            $attachment->method('setType')->willReturnSelf();
            $attachment->method('setSize')->willReturnSelf();
            $attachment->method('getId')->willReturn('att-scenario');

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

            $pageCalls = [];
            $clonedOrders = [];

            $contactRepo = $this->createMock(RDBRepository::class);
            $contactRepo->method('clone')->willReturnCallback(
                function (SelectQuery $clonedQuery) use (&$pageCalls, &$clonedOrders, $sourceRows): RDBSelectBuilder {
                    $clonedOrders[] = array_map(
                        static fn ($o): array => [$o->getExpression()->getValue(), $o->getDirection()],
                        $clonedQuery->getOrder()
                    );

                    $offset = 0;
                    $limit = null;
                    $whereClause = null;

                    $builder = $this->createMock(RDBSelectBuilder::class);
                    $builder->expects($this->never())->method('sth');
                    $builder->method('where')
                        ->willReturnCallback(
                            static function (mixed $clause) use (&$whereClause, $builder): RDBSelectBuilder {
                                $whereClause = $clause;

                                return $builder;
                            }
                        );
                    $builder->expects($this->once())
                        ->method('limit')
                        ->willReturnCallback(
                            static function (?int $o, ?int $l) use (&$offset, &$limit, $builder): RDBSelectBuilder {
                                $offset = $o ?? 0;
                                $limit = $l;

                                return $builder;
                            }
                        );
                    $builder->expects($this->once())
                        ->method('find')
                        ->willReturnCallback(
                            function () use (&$pageCalls, &$offset, &$limit, &$whereClause, $sourceRows): EntityCollection {
                                $pageCalls[] = [
                                    'offset' => $offset,
                                    'limit' => $limit,
                                    'where' => $whereClause,
                                ];

                                $filtered = $sourceRows;

                                if (is_array($whereClause)) {
                                    if (isset($whereClause['id>']) && is_string($whereClause['id>'])) {
                                        $cursor = $whereClause['id>'];
                                        $filtered = array_values(array_filter(
                                            $filtered,
                                            static fn (array $row): bool => $row['id'] > $cursor
                                        ));
                                    } else if (isset($whereClause['id<']) && is_string($whereClause['id<'])) {
                                        $cursor = $whereClause['id<'];
                                        $filtered = array_values(array_filter(
                                            $filtered,
                                            static fn (array $row): bool => $row['id'] < $cursor
                                        ));
                                    }
                                }

                                $sliceRows = array_slice($filtered, $offset, $limit);
                                $slice = array_map(
                                    fn (array $row): Entity => $this->createLightEntity('Contact', $row),
                                    $sliceRows
                                );

                                /** @var EntityCollection<Entity> */
                                return new EntityCollection($slice);
                            }
                        );

                    return $builder;
                }
            );

            $accountRepo = $this->createMock(RDBRepository::class);
            $accountRepo->method('where')->willReturnCallback(
                function (mixed $clause) use ($accountsById): RDBSelectBuilder {
                    $this->assertIsArray($clause);
                    $ids = $clause['id'] ?? [];
                    $found = [];
                    foreach ($ids as $id) {
                        if (isset($accountsById[$id])) {
                            $found[] = $accountsById[$id];
                        }
                    }

                    /** @var EntityCollection<Entity> $foundCollection */
                    $foundCollection = new EntityCollection($found);

                    $sb = $this->createMock(RDBSelectBuilder::class);
                    $sb->expects($this->once())->method('find')->willReturn($foundCollection);

                    return $sb;
                }
            );

            $em = $this->createMock(EntityManager::class);
            $em->method('getDefs')->willReturn($defs);
            $em->method('getNewEntity')->with('Contact')->willReturn($seed);
            $em->method('getRepositoryByClass')->with(Attachment::class)->willReturn($attachmentRepo);
            $em->method('getRDBRepository')->willReturnMap([
                ['Contact', $contactRepo],
                ['Account', $accountRepo],
            ]);

            $selectBuilder = $this->createMock(SelectBuilder::class);
            $selectBuilder->method('forUser')->willReturnSelf();
            $selectBuilder->method('from')->willReturnSelf();
            $selectBuilder->method('withAdditionalApplierClassNameList')->willReturnSelf();
            $selectBuilder->method('withSearchParams')->willReturnSelf();
            $selectBuilder->method('withStrictAccessControl')->willReturnSelf();
            $selectBuilder->method('build')->willReturn($inputQuery);

            $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
            $selectBuilderFactory->expects($this->once())->method('create')->willReturn($selectBuilder);

            $exportedNames = [];
            $processor = $this->createMock(Processor::class);
            $processor->expects($this->once())
                ->method('process')
                ->willReturnCallback(static function (ProcessorParams $pp, ExportCollection $ec) use (&$exportedNames) {
                    foreach ($ec as $entity) {
                        $exportedNames[] = $entity->get('name');
                    }

                    return Utils::streamFor("name,accountName\n");
                });

            $processorFactory = $this->createMock(ProcessorFactory::class);
            $processorFactory->method('create')->willReturn($processor);

            $paramsHandlerFactory = $this->createMock(ProcessorParamsHandlerFactory::class);
            $paramsHandlerFactory->method('isCreatable')->willReturn(false);

            $additionalLoaderFactory = $this->createMock(AdditionalFieldsLoaderFactory::class);
            $additionalLoaderFactory->method('isCreatable')->willReturn(false);

            $recordServiceFactory = $this->createMock(RecordServiceFactory::class);
            $recordServiceFactory->method('createForUser')->willReturn($this->createMock(RecordService::class));

            $metadata = $this->createMock(Metadata::class);
            $metadata->method('get')->willReturnMap([
                [['app', 'export', 'formatDefs', 'csv', 'mimeType'], null, 'text/csv'],
                [['app', 'export', 'formatDefs', 'csv', 'fileExtension'], null, 'csv'],
            ]);

            $user = $this->createMock(User::class);
            $user->method('getId')->willReturn('user-1');

            $applierProvider = $this->createMock(ApplierClassNameListProvider::class);
            $applierProvider->method('get')->willReturn([]);

            $export = new Export(
                $processorFactory,
                $paramsHandlerFactory,
                $additionalLoaderFactory,
                $selectBuilderFactory,
                $recordServiceFactory,
                $acl,
                $em,
                $metadata,
                $this->createMock(FileStorageManager::class),
                $this->createMock(ListLoadProcessor::class),
                $this->createMock(FieldUtil::class),
                $user,
                $applierProvider,
            );

            $export
                ->setParams(
                    Params::create('Contact')
                        ->withAttributeList(['name', 'accountName'])
                        ->withAccessControl(true)
                )
                ->run();

            return [
                'pageCalls' => $pageCalls,
                'clonedOrders' => $clonedOrders,
                'exportedNames' => $exportedNames,
            ];
        };

        // 1. Single ORDER BY id DESC with baseOffset=0 -> DESC keyset pagination (id < $lastId, offset=0).
        $descResult = $runPagingScenario(
            SelectQuery::fromRaw([
                'from' => 'Contact',
                'orderBy' => [['id', SelectQuery::ORDER_DESC]],
            ]),
            $createContactRows(descending: true),
        );
        $this->assertSame([
            ['offset' => 0, 'limit' => 1000, 'where' => null],
            ['offset' => 0, 'limit' => 1000, 'where' => ['id<' => 'c-0061']],
        ], $descResult['pageCalls']);
        $this->assertCount($totalRows, $descResult['exportedNames']);
        $this->assertSame('Contact 1060', $descResult['exportedNames'][0]);
        $this->assertSame('Contact 0001', $descResult['exportedNames'][$totalRows - 1]);

        // 2. Non-zero baseOffset=10 + maxLimit=1025 with empty order -> deterministic id ASC + OFFSET paging of 1000 & 25.
        $offsetResult = $runPagingScenario(
            SelectQuery::fromRaw([
                'from' => 'Contact',
                'offset' => 10,
                'limit' => 1025,
            ]),
            $createContactRows(descending: false),
        );
        $this->assertSame([
            [['id', SelectQuery::ORDER_ASC]],
            [['id', SelectQuery::ORDER_ASC]],
        ], $offsetResult['clonedOrders']);
        $this->assertSame([
            ['offset' => 10, 'limit' => 1000, 'where' => null],
            ['offset' => 1010, 'limit' => 25, 'where' => null],
        ], $offsetResult['pageCalls']);
        $this->assertCount(1025, $offsetResult['exportedNames']);
        $this->assertSame('Contact 0011', $offsetResult['exportedNames'][0]);
        $this->assertSame('Contact 1035', $offsetResult['exportedNames'][1024]);

        // 3. Non-id ordering (ORDER BY name ASC) with baseOffset=0 -> preserves order, uses OFFSET with pageSize=1000.
        $nonIdResult = $runPagingScenario(
            SelectQuery::fromRaw([
                'from' => 'Contact',
                'orderBy' => [['name', SelectQuery::ORDER_ASC]],
            ]),
            $createContactRows(descending: false),
        );
        $this->assertSame([
            [['name', SelectQuery::ORDER_ASC]],
            [['name', SelectQuery::ORDER_ASC]],
        ], $nonIdResult['clonedOrders']);
        $this->assertSame([
            ['offset' => 0, 'limit' => 1000, 'where' => null],
            ['offset' => 1000, 'limit' => 1000, 'where' => null],
        ], $nonIdResult['pageCalls']);
        $this->assertCount($totalRows, $nonIdResult['exportedNames']);
    }

    public function testExportForeignReadCacheEvictionPreservesCurrentBatchIdsWithoutSingleRowFallback(): void
    {
        // Fill cache to 10,000 entries across 50 batches of 200 unique Account IDs,
        // then send Batch 51 with 199 already-cached IDs (acc-9802..acc-10000) + 1 new ID (acc-10001).
        $contacts = [];
        for ($i = 1; $i <= 10000; $i++) {
            $accId = 'acc-' . $i;
            $contacts[] = $this->createLightEntity('Contact', [
                'id' => 'c-' . $i,
                'name' => 'C' . $i,
                'accountId' => $accId,
                'accountName' => 'Co-' . $i,
            ]);
        }

        for ($i = 9802; $i <= 10000; $i++) {
            $accId = 'acc-' . $i;
            $contacts[] = $this->createLightEntity('Contact', [
                'id' => 'c-repeat-' . $i,
                'name' => 'R' . $i,
                'accountId' => $accId,
                'accountName' => 'Co-' . $i,
            ]);
        }

        $contacts[] = $this->createLightEntity('Contact', [
            'id' => 'c-10001',
            'name' => 'C10001',
            'accountId' => 'acc-10001',
            'accountName' => 'Co-10001',
        ]);

        /** @var OrmCollection<Entity> $contactCollection */
        $contactCollection = new EntityCollection($contacts);

        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('tryCheck')->willReturnMap([
            ['Account', Table::ACTION_READ, true],
        ]);
        $acl->method('getLevel')->willReturnMap([
            ['Account', Table::ACTION_READ, Table::LEVEL_TEAM],
        ]);
        $acl->method('checkEntityRead')->willReturnCallback(
            static fn (Entity $entity): bool => ((int) substr($entity->getId(), 4)) % 2 === 1
        );

        $whereCallCount = 0;
        $lastQueriedIds = [];

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->method('where')->willReturnCallback(
            function (mixed $clause) use (&$whereCallCount, &$lastQueriedIds): RDBSelectBuilder {
                $whereCallCount++;
                $this->assertIsArray($clause);
                $ids = $clause['id'] ?? [];
                $lastQueriedIds = $ids;

                $found = [];
                foreach ($ids as $id) {
                    $found[] = $this->createLightEntity('Account', ['id' => $id, 'name' => 'A-' . $id]);
                }

                /** @var EntityCollection<Entity> $foundCollection */
                $foundCollection = new EntityCollection($found);

                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->expects($this->once())->method('find')->willReturn($foundCollection);

                return $sb;
            }
        );

        $batch51Rows = [];
        $rowIndex = 0;

        $this->runExportWithCustomSetup(
            params: Params::create('Contact')
                ->withAttributeList(['name', 'accountName'])
                ->withAccessControl(true),
            acl: $acl,
            collection: $contactCollection,
            rdbRepositories: ['Account' => $accountRepo],
            onProcess: static function (ProcessorParams $pp, ExportCollection $ec) use (&$batch51Rows, &$rowIndex): void {
                foreach ($ec as $entity) {
                    if ($rowIndex >= 10000) {
                        $batch51Rows[] = [
                            'name' => $entity->get('name'),
                            'accountName' => $entity->get('accountName'),
                        ];
                    }
                    $rowIndex++;
                }
            },
        );

        // Must be exactly 51 batched queries (50 initial + 1 for acc-10001), NOT 250!
        $this->assertSame(51, $whereCallCount);
        $this->assertSame(['acc-10001'], $lastQueriedIds);
        $this->assertCount(200, $batch51Rows);

        // Verify batch 51 scrubbing accuracy (even IDs scrubbed, odd IDs preserved).
        $this->assertSame(['name' => 'R9802', 'accountName' => null], $batch51Rows[0]);
        $this->assertSame(['name' => 'R9803', 'accountName' => 'Co-9803'], $batch51Rows[1]);
        $this->assertSame(['name' => 'R10000', 'accountName' => null], $batch51Rows[198]);
        $this->assertSame(['name' => 'C10001', 'accountName' => 'Co-10001'], $batch51Rows[199]);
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
            $threw = false;

            try {
                Params::fromSerializedRaw($payload);
            } catch (RuntimeException) {
                $threw = true;
            }

            $this->assertTrue($threw, 'Expected RuntimeException for non-Params payload.');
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
            (object) ['entityType' => ' Account'],
            (object) ['entityType' => 'Account '],
            (object) ['entityType' => ' Account '],
            (object) ['entityType' => "\tAccount\n"],
            (object) ['entityType' => 'Account', 'ids' => 'not-an-array'],
            (object) ['entityType' => 'Account', 'ids' => [123]],
            (object) ['entityType' => 'Account', 'attributeList' => 'name'],
            (object) ['entityType' => 'Account', 'attributeList' => [123]],
            (object) ['entityType' => 'Account', 'fieldList' => 'name'],
            (object) ['entityType' => 'Account', 'fieldList' => [(object) ['a' => 1]]],
            (object) ['entityType' => 'Account', 'format' => ['csv']],
            (object) ['entityType' => 'Account', 'searchParams' => (object) ['order' => 'INVALID']],
            (object) ['entityType' => 'Account', 'searchParams' => (object) ['maxSize' => 'not-an-int']],
            (object) ['entityType' => 'Account', 'searchParams' => 'invalid'],
            (object) ['entityType' => 'Account', 'searchParams' => 123],
            (object) ['entityType' => 'Account', 'searchParams' => true],
            (object) ['entityType' => 'Account', 'searchParams' => false],
            (object) ['entityType' => 'Account', 'searchParams' => []],
            (object) ['entityType' => 'Account', 'selectData' => 'invalid'],
            (object) ['entityType' => 'Account', 'selectData' => 123],
            (object) ['entityType' => 'Account', 'selectData' => []],
            (object) ['entityType' => 'Account', 'where' => 'invalid'],
            (object) ['entityType' => 'Account', 'where' => 123],
            (object) ['entityType' => 'Account', 'where' => true],
            (object) ['entityType' => 'Account', 'where' => false],
            (object) ['entityType' => 'Account', 'where' => (object) []],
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

    public function testParamsFromRawRejectsWhitespaceEntityTypeAndNonArrayWhereOrSearchParams(): void
    {
        $badRawPayloads = [
            ['entityType' => ''],
            ['entityType' => '   '],
            ['entityType' => "\t\n"],
            ['entityType' => ' Account'],
            ['entityType' => 'Account '],
            ['entityType' => ' Account '],
            ['entityType' => "\tAccount\n"],
            ['entityType' => 'Account', 'where' => 'invalid'],
            ['entityType' => 'Account', 'where' => 123],
            ['entityType' => 'Account', 'where' => true],
            ['entityType' => 'Account', 'where' => false],
            ['entityType' => 'Account', 'where' => 0],
            ['entityType' => 'Account', 'where' => ''],
            ['entityType' => 'Account', 'searchParams' => 'invalid'],
            ['entityType' => 'Account', 'searchParams' => 123],
            ['entityType' => 'Account', 'searchParams' => true],
            ['entityType' => 'Account', 'searchParams' => false],
            ['entityType' => 'Account', 'searchParams' => 0],
            ['entityType' => 'Account', 'searchParams' => ''],
        ];

        foreach ($badRawPayloads as $raw) {
            $threw = false;

            try {
                Params::fromRaw($raw);
            } catch (RuntimeException) {
                $threw = true;
            }

            $this->assertTrue($threw, 'Expected RuntimeException for Params::fromRaw: ' . json_encode($raw));
        }
    }

    public function testParamsFromSerializedRawRejectsWhitespaceEntityType(): void
    {
        foreach (['', '   ', "\t\n", ' Account', 'Account ', ' Account ', "\tAccount\n"] as $badEntityType) {
            $params = new Params($badEntityType);
            $raw = base64_encode(serialize($params));
            $threw = false;

            try {
                Params::fromSerializedRaw($raw);
            } catch (RuntimeException) {
                $threw = true;
            }

            $this->assertTrue($threw, 'Expected RuntimeException for whitespace entityType: ' . json_encode($badEntityType));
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
        $statuses = [];
        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-1');
        $exportEntity->method('getStatus')->willReturn(ExportEntity::STATUS_PENDING);
        $exportEntity->method('getCreatedBy')->willReturn(Link::create('user-job-1'));
        $exportEntity->method('getParams')->willReturn(Params::create('Account'));
        $exportEntity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $exportEntity): ExportEntity {
                $statuses[] = $status;

                return $exportEntity;
            }
        );
        $exportEntity->expects($this->never())->method('setAttachmentId');

        $exportRepo = $this->createMock(RDBRepository::class);
        $exportRepo->method('getById')->with('exp-1')->willReturn($exportEntity);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-job-1')->willReturn($user);

        $claimStmt = $this->createMock(PDOStatement::class);
        $claimStmt->method('rowCount')->willReturn(1);
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturn($claimStmt);

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturn(new OrmQueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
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

        $userAcl = $this->createMock(Acl::class);
        $userAcl->method('getPermissionLevel')->with(Permission::EXPORT)->willReturn($exportPermissionLevel);
        $userAcl->method('check')->with('Account', Table::ACTION_READ)->willReturn($canReadEntityType);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('createUserAcl')->with($user)->willReturn($userAcl);

        $job = new ExportJobProcess(
            $em,
            $factory,
            $language,
            $aclManager,
            $config,
            $metadata,
            $this->createMock(LanguageFactory::class),
        );

        try {
            $job->run(JobData::create()->withTargetId('exp-1'));
            $this->fail('Expected RuntimeException for export job access denial.');
        } catch (RuntimeException) {
            $this->assertSame([ExportEntity::STATUS_RUNNING, ExportEntity::STATUS_FAILED], $statuses);
        }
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
                'accountType' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'account',
                    'foreign' => 'type',
                ],
                'accountSecret' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'account',
                    'foreign' => 'secretField',
                ],
                'accountPassword' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'account',
                    'foreign' => 'password',
                ],
                'deleted' => ['type' => Entity::BOOL],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
                'account' => ['type' => 'link'],
                'accountType' => [
                    'type' => 'foreign',
                    'link' => 'account',
                    'field' => 'type',
                ],
                'accountSecret' => [
                    'type' => 'foreign',
                    'link' => 'account',
                    'field' => 'secretField',
                ],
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
                'type' => ['type' => Entity::VARCHAR],
                'billingAddressStreet' => ['type' => Entity::VARCHAR],
                'billingAddressCity' => ['type' => Entity::VARCHAR],
                'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                'assignedUserName' => ['type' => Entity::VARCHAR],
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
                'type' => ['type' => 'enum'],
                'billingAddress' => ['type' => 'address'],
                'assignedUser' => ['type' => 'link'],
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

    private function runExportAndCaptureProcessorParams(
        Params $params,
        Acl $acl,
        ?FieldUtil $fieldUtil = null,
    ): ProcessorParams {
        $capturedParams = null;

        /** @var OrmCollection<Entity> $emptyCollection */
        $emptyCollection = new EntityCollection([]);

        $this->runExportWithCustomSetup(
            params: $params,
            acl: $acl,
            collection: $emptyCollection,
            fieldUtil: $fieldUtil,
            onProcess: static function (ProcessorParams $pp) use (&$capturedParams): void {
                $capturedParams = $pp;
            },
        );

        $this->assertNotNull($capturedParams);

        return $capturedParams;
    }

    private function createContactAccountUserDefs(): Defs
    {
        $contactDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                'assignedUserName' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'assignedUser',
                    'foreign' => ['lastName', ', ', 'firstName'],
                ],
                'literalOnlyForeign' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'assignedUser',
                    'foreign' => [', ', ' - ', ' '],
                ],
                'sneakySqlColumnForeign' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'assignedUser',
                    'foreign' => ['firstName', ' ', 'secret_field'],
                ],
                'unknownAttrForeign' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'assignedUser',
                    'foreign' => ['firstName', ' ', 'unknownAttr'],
                ],
                'nonStringPartForeign' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'assignedUser',
                    'foreign' => ['firstName', 123],
                ],
                'deleted' => ['type' => Entity::BOOL],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
                'assignedUser' => ['type' => 'link'],
            ],
            'relations' => [
                'assignedUser' => [
                    'type' => Entity::BELONGS_TO,
                    'entity' => 'User',
                ],
            ],
        ], 'Contact');

        $userDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'firstName' => ['type' => Entity::VARCHAR],
                'lastName' => ['type' => Entity::VARCHAR],
                'name' => ['type' => Entity::VARCHAR],
                'deleted' => ['type' => Entity::BOOL],
            ],
            'fields' => [
                'firstName' => ['type' => 'varchar'],
                'lastName' => ['type' => 'varchar'],
                'name' => ['type' => 'personName'],
            ],
            'relations' => [],
        ], 'User');

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnMap([
            ['Contact', true],
            ['User', true],
        ]);
        $defs->method('getEntity')->willReturnMap([
            ['Contact', $contactDefs],
            ['User', $userDefs],
        ]);

        return $defs;
    }

    private function createOpportunityPipelineDefs(): Defs
    {
        $opportunityDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'pipelineId' => ['type' => Entity::FOREIGN_ID],
                'pipelineName' => [
                    'type' => Entity::FOREIGN,
                    'relation' => 'pipeline',
                    'foreign' => 'name',
                ],
                'deleted' => ['type' => Entity::BOOL],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
                'pipeline' => ['type' => 'link'],
            ],
            'relations' => [
                'pipeline' => [
                    'type' => Entity::BELONGS_TO,
                    'entity' => 'Pipeline',
                ],
            ],
        ], 'Opportunity');

        $pipelineDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'deleted' => ['type' => Entity::BOOL],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
            ],
            'relations' => [],
        ], 'Pipeline');

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnMap([
            ['Opportunity', true],
            ['Pipeline', true],
        ]);
        $defs->method('getEntity')->willReturnMap([
            ['Opportunity', $opportunityDefs],
            ['Pipeline', $pipelineDefs],
        ]);

        return $defs;
    }

    private function createOpportunityLeadRelationDefs(bool $withOriginalLeadIdAttribute = true): Defs
    {
        $opportunityAttributes = [
            'id' => ['type' => Entity::ID],
            'name' => ['type' => Entity::VARCHAR],
            'originalLeadName' => [
                'type' => Entity::FOREIGN,
                'relation' => 'originalLead',
                'foreign' => 'name',
            ],
            'deleted' => ['type' => Entity::BOOL],
        ];

        if ($withOriginalLeadIdAttribute) {
            $opportunityAttributes['originalLeadId'] = [
                'type' => Entity::FOREIGN,
                'relation' => 'originalLead',
                'foreign' => 'id',
            ];
        }

        $opportunityDefs = EntityDefs::fromRaw([
            'attributes' => $opportunityAttributes,
            'fields' => [
                'name' => ['type' => 'varchar'],
                'originalLead' => ['type' => 'linkOne'],
            ],
            'relations' => [
                'originalLead' => [
                    'type' => Entity::HAS_ONE,
                    'entity' => 'Lead',
                ],
                'contacts' => [
                    'type' => Entity::HAS_MANY,
                    'entity' => 'Contact',
                ],
                'teams' => [
                    'type' => Entity::MANY_MANY,
                    'entity' => 'Team',
                ],
                'parent' => [
                    'type' => Entity::BELONGS_TO_PARENT,
                ],
            ],
        ], 'Opportunity');

        $leadDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'billingAddressStreet' => ['type' => Entity::VARCHAR],
                'billingAddressCity' => ['type' => Entity::VARCHAR],
                'secretField' => ['type' => Entity::VARCHAR],
                'deleted' => ['type' => Entity::BOOL],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
                'billingAddress' => ['type' => 'address'],
                'secretField' => ['type' => 'varchar'],
            ],
            'relations' => [],
        ], 'Lead');

        $contactDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'deleted' => ['type' => Entity::BOOL],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
            ],
            'relations' => [],
        ], 'Contact');

        $teamDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'deleted' => ['type' => Entity::BOOL],
            ],
            'fields' => [
                'name' => ['type' => 'varchar'],
            ],
            'relations' => [],
        ], 'Team');

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnMap([
            ['Opportunity', true],
            ['Lead', true],
            ['Contact', true],
            ['Team', true],
        ]);
        $defs->method('getEntity')->willReturnMap([
            ['Opportunity', $opportunityDefs],
            ['Lead', $leadDefs],
            ['Contact', $contactDefs],
            ['Team', $teamDefs],
        ]);

        return $defs;
    }

    private function runExportAndCaptureProcessorParamsWithDefs(
        Params $params,
        Acl $acl,
        Defs $defs,
        ?FieldUtil $fieldUtil = null,
    ): ProcessorParams {
        $capturedParams = null;

        /** @var OrmCollection<Entity> $emptyCollection */
        $emptyCollection = new EntityCollection([]);

        $this->runExportWithCustomSetup(
            params: $params,
            acl: $acl,
            collection: $emptyCollection,
            fieldUtil: $fieldUtil,
            onProcess: static function (ProcessorParams $pp) use (&$capturedParams): void {
                $capturedParams = $pp;
            },
            defs: $defs,
        );

        $this->assertNotNull($capturedParams);

        return $capturedParams;
    }

    /**
     * @param OrmCollection<Entity> $collection
     * @param array<string, RDBRepository<Entity>> $rdbRepositories
     * @param callable(ProcessorParams, ExportCollection): void $onProcess
     */
    private function runExportWithCustomSetup(
        Params $params,
        Acl $acl,
        OrmCollection $collection,
        ?FieldUtil $fieldUtil = null,
        array $rdbRepositories = [],
        ?callable $onProcess = null,
        ?Defs $defs = null,
    ): void {
        $attachment = $this->createMock(Attachment::class);
        $attachment->method('setName')->willReturnSelf();
        $attachment->method('setRole')->willReturnSelf();
        $attachment->method('setType')->willReturnSelf();
        $attachment->method('setSize')->willReturnSelf();
        $attachment->method('getId')->willReturn('att-1');

        $attachmentRepo = $this->createMock(RDBRepository::class);
        $attachmentRepo->method('getNew')->willReturn($attachment);

        $defs ??= $this->createContactAccountDefs();
        $targetEntityType = $params->getEntityType();

        $seed = $this->createMock(Entity::class);
        $seed->method('getEntityType')->willReturn($targetEntityType);
        $seed->method('getAttributeType')->willReturnCallback(
            static fn (string $attr): ?string => $defs->getEntity($targetEntityType)->hasAttribute($attr)
                ? $defs->getEntity($targetEntityType)->getAttribute($attr)->getType()
                : null
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getNewEntity')->with($targetEntityType)->willReturn($seed);
        $em->method('getRepositoryByClass')->with(Attachment::class)->willReturn($attachmentRepo);

        if ($rdbRepositories !== []) {
            $repoMap = [];
            foreach ($rdbRepositories as $entityType => $repo) {
                $repoMap[] = [$entityType, $repo];
            }

            $em->method('getRDBRepository')->willReturnMap($repoMap);
        }

        $fileStorage = $this->createMock(FileStorageManager::class);

        $processor = $this->createMock(Processor::class);
        $processor->expects($this->once())
            ->method('process')
            ->willReturnCallback(static function (ProcessorParams $pp, ExportCollection $ec) use ($onProcess) {
                if ($onProcess !== null) {
                    $onProcess($pp, $ec);
                }

                return Utils::streamFor("name\n");
            });

        $export = $this->createExportInstance(
            em: $em,
            fileStorage: $fileStorage,
            processor: $processor,
            acl: $acl,
            fieldUtil: $fieldUtil,
        );

        $export
            ->setParams($params)
            ->setCollection($collection)
            ->run();
    }

    /**
     * @param array<string, mixed> $values
     * @param ?string[] $declaredAttributeList
     */
    private function createStubEntity(
        string $entityType,
        array $values,
        ?array $declaredAttributeList = null,
    ): Entity {
        $entity = $this->createMock(Entity::class);
        $data = $values;

        $entity->method('getEntityType')->willReturn($entityType);
        $entity->method('hasId')->willReturnCallback(
            static function () use (&$data): bool {
                return isset($data['id']) && is_string($data['id']) && $data['id'] !== '';
            }
        );
        $entity->method('getId')->willReturnCallback(
            static function () use (&$data): string {
                return (string) ($data['id'] ?? '');
            }
        );
        $entity->method('getAttributeList')->willReturnCallback(
            static function () use (&$data, $declaredAttributeList): array {
                return $declaredAttributeList ?? array_keys($data);
            }
        );
        $entity->method('has')->willReturnCallback(
            static function (string $attribute) use (&$data): bool {
                return array_key_exists($attribute, $data);
            }
        );
        $entity->method('get')->willReturnCallback(
            static function (string $attribute) use (&$data): mixed {
                return $data[$attribute] ?? null;
            }
        );
        $entity->method('clear')->willReturnCallback(
            static function (string $attribute) use (&$data): void {
                unset($data[$attribute]);
            }
        );

        return $entity;
    }

    /**
     * Lightweight Entity implementation for high-volume (e.g. 10k+ row) tests without PHPUnit mock overhead.
     *
     * @param array<string, mixed> $values
     */
    private function createLightEntity(string $entityType, array $values): Entity
    {
        return new class($entityType, $values) implements Entity {
            /**
             * @param array<string, mixed> $data
             */
            public function __construct(
                private string $entityType,
                private array $data,
            ) {}

            public function getEntityType(): string
            {
                return $this->entityType;
            }

            public function getId(): string
            {
                $id = $this->data['id'] ?? '';

                if (!is_string($id) || $id === '') {
                    throw new RuntimeException('No ID.');
                }

                return $id;
            }

            public function hasId(): bool
            {
                return isset($this->data['id']) && is_string($this->data['id']) && $this->data['id'] !== '';
            }

            public function has(string $attribute): bool
            {
                return array_key_exists($attribute, $this->data);
            }

            public function get(string $attribute): mixed
            {
                return $this->data[$attribute] ?? null;
            }

            public function set($attribute, $value): static
            {
                if (is_string($attribute)) {
                    $this->data[$attribute] = $value;
                }

                return $this;
            }

            public function setMultiple(array|stdClass $valueMap): static
            {
                foreach ((array) $valueMap as $k => $v) {
                    $this->data[(string) $k] = $v;
                }

                return $this;
            }

            public function clear(string $attribute): void
            {
                unset($this->data[$attribute]);
            }

            public function reset(): void
            {
                $this->data = [];
            }

            public function getAttributeList(): array
            {
                return array_keys($this->data);
            }

            public function hasAttribute(string $attribute): bool
            {
                return array_key_exists($attribute, $this->data);
            }

            public function getAttributeType(string $attribute): ?string
            {
                return null;
            }

            public function isNew(): bool
            {
                return false;
            }

            public function isFetched(): bool
            {
                return true;
            }

            public function isAttributeChanged(string $name): bool
            {
                return false;
            }

            public function getFetched(string $attribute): mixed
            {
                return $this->data[$attribute] ?? null;
            }

            public function hasFetched(string $attribute): bool
            {
                return array_key_exists($attribute, $this->data);
            }

            public function setFetched(string $attribute, $value): static
            {
                $this->data[$attribute] = $value;

                return $this;
            }

            public function getValueMap(): stdClass
            {
                return (object) $this->data;
            }

            public function getRelationList(): array
            {
                return [];
            }

            public function hasRelation(string $relation): bool
            {
                return false;
            }

            public function getRelationType(string $relation): ?string
            {
                return null;
            }

            public function setAsFetched(): void {}

            public function setAsNotNew(): void {}

            public function updateFetchedValues(): void {}
        };
    }

    private function createExportInstance(
        EntityManager $em,
        FileStorageManager $fileStorage,
        Processor $processor,
        Acl $acl,
        ?FieldUtil $fieldUtil = null,
    ): Export {
        $processorFactory = $this->createMock(ProcessorFactory::class);
        $processorFactory->method('create')->willReturn($processor);

        $paramsHandlerFactory = $this->createMock(ProcessorParamsHandlerFactory::class);
        $paramsHandlerFactory->method('isCreatable')->willReturn(false);

        $additionalLoaderFactory = $this->createMock(AdditionalFieldsLoaderFactory::class);
        $additionalLoaderFactory->method('isCreatable')->willReturn(false);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $recordService = $this->createMock(RecordService::class);
        $recordServiceFactory = $this->createMock(RecordServiceFactory::class);
        $recordServiceFactory->method('createForUser')->willReturn($recordService);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnMap([
            [['app', 'export', 'formatDefs', 'csv', 'mimeType'], null, 'text/csv'],
            [['app', 'export', 'formatDefs', 'csv', 'fileExtension'], null, 'csv'],
        ]);

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $fieldUtil ??= $this->createMock(FieldUtil::class);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('user-1');

        $applierProvider = $this->createMock(ApplierClassNameListProvider::class);

        return new Export(
            $processorFactory,
            $paramsHandlerFactory,
            $additionalLoaderFactory,
            $selectBuilderFactory,
            $recordServiceFactory,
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
