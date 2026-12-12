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
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Binding\BindingContainer;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\Link;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Portal\Utils\Language as PortalLanguage;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Config\SystemConfig;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Export as ExportEntity;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Export\Export;
use Espo\Tools\Export\Factory as ExportFactory;
use Espo\Tools\Export\Format\CellValuePreparatorFactory;
use Espo\Tools\Export\Jobs\Process;
use Espo\Tools\Export\Params;
use Espo\Tools\Export\ProcessorFactory;
use Espo\Tools\Export\Result;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ExportProcessJobSecurityTest extends TestCase
{
    /**
     * @return User&MockObject
     */
    private function createUserMock(
        string $id = 'user-1',
        bool $isActive = true,
        bool $isPortal = false,
        bool $isEffectiveAdmin = false,
    ): User {
        $user = $this->createMock(User::class);
        $user->method('hasId')->willReturn(true);
        $user->method('getId')->willReturn($id);
        $user->method('isActive')->willReturn($isActive);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('isEffectiveAdmin')->willReturn($isEffectiveAdmin);

        return $user;
    }

    /**
     * @return EntityManager&MockObject
     */
    private function createEntityManagerWithClaim(
        ?ExportEntity $exportEntity,
        string $exportId,
        ?User $user = null,
        ?string $userId = null,
        int $claimRowCount = 1,
        bool $expectClaim = true,
    ): EntityManager {
        /** @var RDBRepository<ExportEntity>&MockObject $exportRepo */
        $exportRepo = $this->createMock(RDBRepository::class);
        $exportRepo->method('getById')->with($exportId)->willReturn($exportEntity);

        /** @var RDBRepository<User>&MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);

        if ($userId !== null) {
            $userRepo->method('getById')->with($userId)->willReturn($user);
        }

        $statement = $this->createMock(PDOStatement::class);
        $statement->method('rowCount')->willReturn($claimRowCount);

        $queryExecutor = $this->createMock(QueryExecutor::class);

        if ($expectClaim) {
            $queryExecutor->expects($this->once())->method('execute')->willReturn($statement);
        } else {
            $queryExecutor->expects($this->never())->method('execute');
        }

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [ExportEntity::class, $exportRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        return $entityManager;
    }

    /**
     * @return AclManager&MockObject
     */
    private function createAclManager(
        User $user,
        string $exportLevel = Table::LEVEL_YES,
        bool $allowRead = true,
        string $entityType = 'Account',
    ): AclManager {
        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')->with(Permission::EXPORT)->willReturn($exportLevel);
        $acl->method('check')->with($entityType, Table::ACTION_READ)->willReturn($allowRead);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('createUserAcl')->with($user)->willReturn($acl);

        return $aclManager;
    }

    private function createJob(
        EntityManager $entityManager,
        ExportFactory $factory,
        ?AclManager $aclManager = null,
        ?Config $config = null,
        ?Metadata $metadata = null,
    ): Process {
        return new Process(
            $entityManager,
            $factory,
            $this->createMock(Language::class),
            $aclManager ?? $this->createMock(AclManager::class),
            $config ?? $this->createMock(Config::class),
            $metadata ?? $this->createMock(Metadata::class),
            $this->createMock(LanguageFactory::class),
        );
    }

    public function testJobProcessRejectsNonPendingStatusWithoutClaimOrExecution(): void
    {
        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-already-running');
        $exportEntity->method('getStatus')->willReturn(ExportEntity::STATUS_RUNNING);
        $exportEntity->expects($this->never())->method('setStatus');

        $entityManager = $this->createEntityManagerWithClaim(
            exportEntity: $exportEntity,
            exportId: 'exp-already-running',
            expectClaim: false,
        );
        $entityManager->expects($this->never())->method('saveEntity');

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $job = $this->createJob($entityManager, $factory);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("expected 'Pending'");

        $job->run(JobData::create()->withTargetId('exp-already-running'));
    }

    public function testJobProcessRejectsWhenAtomicClaimLosesRace(): void
    {
        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-raced');
        $exportEntity->method('getStatus')->willReturn(ExportEntity::STATUS_PENDING);
        $exportEntity->expects($this->never())->method('setStatus');

        $entityManager = $this->createEntityManagerWithClaim(
            exportEntity: $exportEntity,
            exportId: 'exp-raced',
            claimRowCount: 0,
            expectClaim: true,
        );
        $entityManager->expects($this->never())->method('saveEntity');

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $job = $this->createJob($entityManager, $factory);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('could not be claimed');

        $job->run(JobData::create()->withTargetId('exp-raced'));
    }

    public function testJobProcessMarksExportFailedWhenUserNotFound(): void
    {
        $statuses = [];
        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-missing-user');
        $exportEntity->method('getStatus')->willReturn(ExportEntity::STATUS_PENDING);
        $exportEntity->method('getCreatedBy')->willReturn(Link::create('missing-user-id'));
        $exportEntity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $exportEntity): ExportEntity {
                $statuses[] = $status;

                return $exportEntity;
            }
        );

        $entityManager = $this->createEntityManagerWithClaim(
            exportEntity: $exportEntity,
            exportId: 'exp-missing-user',
            user: null,
            userId: 'missing-user-id',
        );
        $entityManager->expects($this->once())->method('saveEntity')->with($exportEntity);

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $job = $this->createJob($entityManager, $factory);

        try {
            $job->run(JobData::create()->withTargetId('exp-missing-user'));
            $this->fail('Expected RuntimeException when export user is not found.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('user not found', $e->getMessage());
            $this->assertSame([ExportEntity::STATUS_RUNNING, ExportEntity::STATUS_FAILED], $statuses);
        }
    }

    public function testJobProcessMarksExportFailedWhenUserIsInactive(): void
    {
        $statuses = [];
        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-inactive');
        $exportEntity->method('getStatus')->willReturn(ExportEntity::STATUS_PENDING);
        $exportEntity->method('getCreatedBy')->willReturn(Link::create('inactive-user-id'));
        $exportEntity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $exportEntity): ExportEntity {
                $statuses[] = $status;

                return $exportEntity;
            }
        );

        $inactiveUser = $this->createUserMock(id: 'inactive-user-id', isActive: false);

        $entityManager = $this->createEntityManagerWithClaim(
            exportEntity: $exportEntity,
            exportId: 'exp-inactive',
            user: $inactiveUser,
            userId: 'inactive-user-id',
        );
        $entityManager->expects($this->once())->method('saveEntity')->with($exportEntity);

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $job = $this->createJob($entityManager, $factory);

        try {
            $job->run(JobData::create()->withTargetId('exp-inactive'));
            $this->fail('Expected RuntimeException when export user is inactive.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('user is not active', $e->getMessage());
            $this->assertSame([ExportEntity::STATUS_RUNNING, ExportEntity::STATUS_FAILED], $statuses);
        }
    }

    public function testJobProcessMarksExportFailedWhenUserIsPortal(): void
    {
        $statuses = [];
        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-portal');
        $exportEntity->method('getStatus')->willReturn(ExportEntity::STATUS_PENDING);
        $exportEntity->method('getCreatedBy')->willReturn(Link::create('portal-user-id'));
        $exportEntity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $exportEntity): ExportEntity {
                $statuses[] = $status;

                return $exportEntity;
            }
        );

        $portalUser = $this->createUserMock(id: 'portal-user-id', isActive: true, isPortal: true);

        $entityManager = $this->createEntityManagerWithClaim(
            exportEntity: $exportEntity,
            exportId: 'exp-portal',
            user: $portalUser,
            userId: 'portal-user-id',
        );
        $entityManager->expects($this->once())->method('saveEntity')->with($exportEntity);

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $job = $this->createJob($entityManager, $factory);

        try {
            $job->run(JobData::create()->withTargetId('exp-portal'));
            $this->fail('Expected RuntimeException when export user is portal.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('portal users', $e->getMessage());
            $this->assertSame([ExportEntity::STATUS_RUNNING, ExportEntity::STATUS_FAILED], $statuses);
        }
    }

    public function testJobProcessBlocksWhenExportPermissionRevokedAtRunTime(): void
    {
        $params = Params::create('Account')->withAttributeList(['name']);

        $statuses = [];
        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-revoked-perm');
        $exportEntity->method('getStatus')->willReturn(ExportEntity::STATUS_PENDING);
        $exportEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $exportEntity->method('getParams')->willReturn($params);
        $exportEntity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $exportEntity): ExportEntity {
                $statuses[] = $status;

                return $exportEntity;
            }
        );

        $activeUser = $this->createUserMock();

        $entityManager = $this->createEntityManagerWithClaim(
            exportEntity: $exportEntity,
            exportId: 'exp-revoked-perm',
            user: $activeUser,
            userId: 'user-1',
        );
        $entityManager->expects($this->once())->method('saveEntity')->with($exportEntity);

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $aclManager = $this->createAclManager($activeUser, exportLevel: Table::LEVEL_NO, allowRead: true);

        $job = $this->createJob($entityManager, $factory, $aclManager);

        try {
            $job->run(JobData::create()->withTargetId('exp-revoked-perm'));
            $this->fail('Expected RuntimeException when export permission is revoked.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("No 'export' permission.", $e->getMessage());
            $this->assertSame([ExportEntity::STATUS_RUNNING, ExportEntity::STATUS_FAILED], $statuses);
        }
    }

    public function testJobProcessBlocksWhenExportDisabledForNonAdminOrEntity(): void
    {
        $params = Params::create('Account')->withAttributeList(['name']);

        // 1. Global exportDisabled blocks non-admin user.
        $statuses1 = [];
        $exportEntity1 = $this->createMock(ExportEntity::class);
        $exportEntity1->method('getId')->willReturn('exp-disabled-global');
        $exportEntity1->method('getStatus')->willReturn(ExportEntity::STATUS_PENDING);
        $exportEntity1->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $exportEntity1->method('getParams')->willReturn($params);
        $exportEntity1->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses1, $exportEntity1): ExportEntity {
                $statuses1[] = $status;

                return $exportEntity1;
            }
        );

        $regularUser = $this->createUserMock(isEffectiveAdmin: false);
        $em1 = $this->createEntityManagerWithClaim($exportEntity1, 'exp-disabled-global', $regularUser, 'user-1');
        $em1->expects($this->once())->method('saveEntity')->with($exportEntity1);

        $configDisabled = $this->createMock(Config::class);
        $configDisabled->method('get')->with('exportDisabled')->willReturn(true);

        $factory1 = $this->createMock(ExportFactory::class);
        $factory1->expects($this->never())->method('createForUser');

        $job1 = $this->createJob($em1, $factory1, config: $configDisabled);

        try {
            $job1->run(JobData::create()->withTargetId('exp-disabled-global'));
            $this->fail('Expected RuntimeException when global exportDisabled is enabled.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Export disabled for non-admin users.', $e->getMessage());
            $this->assertSame([ExportEntity::STATUS_RUNNING, ExportEntity::STATUS_FAILED], $statuses1);
        }

        // 2. recordDefs.Account.exportDisabled blocks entity export.
        $statuses2 = [];
        $exportEntity2 = $this->createMock(ExportEntity::class);
        $exportEntity2->method('getId')->willReturn('exp-disabled-entity');
        $exportEntity2->method('getStatus')->willReturn(ExportEntity::STATUS_PENDING);
        $exportEntity2->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $exportEntity2->method('getParams')->willReturn($params);
        $exportEntity2->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses2, $exportEntity2): ExportEntity {
                $statuses2[] = $status;

                return $exportEntity2;
            }
        );

        $em2 = $this->createEntityManagerWithClaim($exportEntity2, 'exp-disabled-entity', $regularUser, 'user-1');
        $em2->expects($this->once())->method('saveEntity')->with($exportEntity2);

        $metadataDisabled = $this->createMock(Metadata::class);
        $metadataDisabled->method('get')
            ->with(['recordDefs', 'Account', 'exportDisabled'])
            ->willReturn(true);

        $factory2 = $this->createMock(ExportFactory::class);
        $factory2->expects($this->never())->method('createForUser');

        $job2 = $this->createJob(
            $em2,
            $factory2,
            aclManager: $this->createAclManager($regularUser),
            metadata: $metadataDisabled,
        );

        try {
            $job2->run(JobData::create()->withTargetId('exp-disabled-entity'));
            $this->fail('Expected RuntimeException when entity exportDisabled is true.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("Export disabled for 'Account'.", $e->getMessage());
            $this->assertSame([ExportEntity::STATUS_RUNNING, ExportEntity::STATUS_FAILED], $statuses2);
        }
    }

    public function testJobProcessMarksExportFailedAndPreservesPreviousExceptionWhenExportRunThrows(): void
    {
        $params = Params::create('Account')->withAttributeList(['name']);

        $statuses = [];
        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-run-fail');
        $exportEntity->method('getStatus')->willReturn(ExportEntity::STATUS_PENDING);
        $exportEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $exportEntity->method('getParams')->willReturn($params);
        $exportEntity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $exportEntity): ExportEntity {
                $statuses[] = $status;

                return $exportEntity;
            }
        );

        $activeUser = $this->createUserMock();

        $entityManager = $this->createEntityManagerWithClaim(
            exportEntity: $exportEntity,
            exportId: 'exp-run-fail',
            user: $activeUser,
            userId: 'user-1',
        );
        $entityManager->expects($this->once())->method('saveEntity')->with($exportEntity);

        $export = $this->createMock(Export::class);
        $export->method('setParams')->with($params)->willReturnSelf();
        $export->method('run')->willThrowException(new Forbidden("No 'export' permission."));

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->once())->method('createForUser')->with($activeUser)->willReturn($export);

        $job = $this->createJob(
            $entityManager,
            $factory,
            aclManager: $this->createAclManager($activeUser),
        );

        try {
            $job->run(JobData::create()->withTargetId('exp-run-fail'));
            $this->fail('Expected RuntimeException when export run throws Forbidden.');
        } catch (RuntimeException $e) {
            $this->assertInstanceOf(Forbidden::class, $e->getPrevious());
            $this->assertSame([ExportEntity::STATUS_RUNNING, ExportEntity::STATUS_FAILED], $statuses);
        }
    }

    public function testJobProcessRunsSuccessfullyForActiveUserAndPropagatesUserScopes(): void
    {
        $params = Params::create('Account')->withAttributeList(['name']);

        $statuses = [];
        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-ok');
        $exportEntity->method('getStatus')->willReturn(ExportEntity::STATUS_PENDING);
        $exportEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $exportEntity->method('getParams')->willReturn($params);
        $exportEntity->method('notifyOnFinish')->willReturn(false);
        $exportEntity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $exportEntity): ExportEntity {
                $statuses[] = $status;

                return $exportEntity;
            }
        );
        $exportEntity->expects($this->once())
            ->method('setAttachmentId')
            ->with('att-export-1')
            ->willReturnSelf();

        $activeUser = $this->createUserMock();
        $activeUser->expects($this->once())
            ->method('setScopes')
            ->with(['Account'])
            ->willReturnSelf();

        $entityManager = $this->createEntityManagerWithClaim(
            exportEntity: $exportEntity,
            exportId: 'exp-ok',
            user: $activeUser,
            userId: 'user-1',
        );
        $entityManager->expects($this->once())->method('saveEntity')->with($exportEntity);
        $entityManager->expects($this->once())->method('refreshEntity')->with($exportEntity);

        $export = $this->createMock(Export::class);
        $export->expects($this->once())->method('setParams')->with($params)->willReturnSelf();
        $export->expects($this->once())->method('run')->willReturn(new Result('att-export-1'));

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->once())->method('createForUser')->with($activeUser)->willReturn($export);

        $job = $this->createJob(
            $entityManager,
            $factory,
            aclManager: $this->createAclManager($activeUser),
        );

        $job->run(
            JobData::create([Process::PARAM_USER_SCOPES => ['Account']])
                ->withTargetId('exp-ok')
        );

        $this->assertSame([ExportEntity::STATUS_RUNNING, ExportEntity::STATUS_SUCCESS], $statuses);
    }

    public function testJobProcessMarksExportFailedWhenCreatedByMissing(): void
    {
        $statuses = [];
        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-no-creator');
        $exportEntity->method('getStatus')->willReturn(ExportEntity::STATUS_PENDING);
        $exportEntity->method('getCreatedBy')->willThrowException(new RuntimeException("No 'createdBy'."));
        $exportEntity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $exportEntity): ExportEntity {
                $statuses[] = $status;

                return $exportEntity;
            }
        );

        $entityManager = $this->createEntityManagerWithClaim(
            exportEntity: $exportEntity,
            exportId: 'exp-no-creator',
        );
        $entityManager->expects($this->once())->method('saveEntity')->with($exportEntity);

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $job = $this->createJob($entityManager, $factory);

        try {
            $job->run(JobData::create()->withTargetId('exp-no-creator'));
            $this->fail('Expected RuntimeException when createdBy is missing.');
        } catch (RuntimeException) {
            $this->assertSame([ExportEntity::STATUS_RUNNING, ExportEntity::STATUS_FAILED], $statuses);
        }
    }

    public function testExportFactoryCreateForUserBindsUserAclAndLocaleForInternalUser(): void
    {
        $activeUser = $this->createUserMock(id: 'user-1', isPortal: false);
        $acl = $this->createMock(Acl::class);
        $export = $this->createMock(Export::class);
        $preferences = $this->createMock(Preferences::class);
        $language = $this->createMock(Language::class);
        $dateTime = $this->createMock(DateTimeUtil::class);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())->method('createUserAcl')->with($activeUser)->willReturn($acl);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')
            ->with(Preferences::ENTITY_TYPE, 'user-1')
            ->willReturn($preferences);

        $systemConfig = $this->createMock(SystemConfig::class);

        $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclManagerProvider->expects($this->never())->method('get');

        $applicationConfig = $this->createMock(ApplicationConfig::class);
        $applicationConfig->method('getTimeZone')->willReturn('UTC');
        $applicationConfig->method('getDateFormat')->willReturn('MM/DD/YYYY');
        $applicationConfig->method('getTimeFormat')->willReturn('hh:mm a');
        $applicationConfig->method('getLanguage')->willReturn('en_US');

        $languageFactory = $this->createMock(LanguageFactory::class);
        $languageFactory->expects($this->once())->method('create')->with('en_US')->willReturn($language);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->willReturnMap([
            [UserAclManagerProvider::class, $userAclManagerProvider],
            [ApplicationConfig::class, $applicationConfig],
            [LanguageFactory::class, $languageFactory],
        ]);
        $injectableFactory->method('createWith')->willReturnCallback(
            function (string $className) use ($dateTime): object {
                return match ($className) {
                    DateTimeUtil::class => $dateTime,
                    CellValuePreparatorFactory::class => $this->createMock(CellValuePreparatorFactory::class),
                    ProcessorFactory::class => $this->createMock(ProcessorFactory::class),
                    default => $this->fail("Unexpected class: {$className}"),
                };
            }
        );
        $injectableFactory->expects($this->once())
            ->method('createWithBinding')
            ->with(Export::class, $this->isInstanceOf(BindingContainer::class))
            ->willReturn($export);

        $factory = new ExportFactory($injectableFactory, $aclManager, $entityManager, $systemConfig);

        $this->assertSame($export, $factory->createForUser($activeUser));
    }

    public function testExportFactoryCreateForUserUsesPortalAclManagerForPortalUser(): void
    {
        $portalUser = $this->createUserMock(id: 'portal-user-1', isPortal: true);
        $portal = $this->createMock(Portal::class);
        $portalAcl = $this->createMock(PortalAcl::class);
        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->expects($this->once())->method('createUserAcl')->with($portalUser)->willReturn($portalAcl);

        $internalAclManager = $this->createMock(AclManager::class);
        $internalAclManager->expects($this->never())->method('createUserAcl');

        $export = $this->createMock(Export::class);
        $preferences = $this->createMock(Preferences::class);
        $portalLanguage = $this->createMock(PortalLanguage::class);
        $dateTime = $this->createMock(DateTimeUtil::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')->with(Preferences::ENTITY_TYPE, 'portal-user-1')->willReturn(null);
        $entityManager->method('getNewEntity')->with(Preferences::ENTITY_TYPE)->willReturn($preferences);

        $systemConfig = $this->createMock(SystemConfig::class);
        $systemConfig->method('useCache')->willReturn(true);

        $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclManagerProvider->expects($this->once())->method('resolveActivePortal')->with($portalUser)->willReturn($portal);
        $userAclManagerProvider->expects($this->once())->method('get')->with($portalUser)->willReturn($portalAclManager);

        $applicationConfig = $this->createMock(ApplicationConfig::class);
        $applicationConfig->method('getTimeZone')->willReturn('UTC');
        $applicationConfig->method('getDateFormat')->willReturn('MM/DD/YYYY');
        $applicationConfig->method('getTimeFormat')->willReturn('hh:mm a');
        $applicationConfig->method('getLanguage')->willReturn('en_US');

        $languageFactory = $this->createMock(LanguageFactory::class);
        $languageFactory->expects($this->never())->method('create');

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->willReturnMap([
            [UserAclManagerProvider::class, $userAclManagerProvider],
            [ApplicationConfig::class, $applicationConfig],
            [LanguageFactory::class, $languageFactory],
        ]);
        $injectableFactory->method('createWith')->willReturnCallback(
            function (string $className) use ($portalLanguage, $dateTime): object {
                return match ($className) {
                    PortalLanguage::class => $portalLanguage,
                    DateTimeUtil::class => $dateTime,
                    CellValuePreparatorFactory::class => $this->createMock(CellValuePreparatorFactory::class),
                    ProcessorFactory::class => $this->createMock(ProcessorFactory::class),
                    default => $this->fail("Unexpected class: {$className}"),
                };
            }
        );
        $injectableFactory->expects($this->once())
            ->method('createWithBinding')
            ->with(Export::class, $this->isInstanceOf(BindingContainer::class))
            ->willReturn($export);

        $factory = new ExportFactory($injectableFactory, $internalAclManager, $entityManager, $systemConfig);

        $this->assertSame($export, $factory->createForUser($portalUser));
    }
}
