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
use Espo\Core\AclManager;
use Espo\Core\Binding\BindingContainer;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\Link;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Utils\Language;
use Espo\Entities\Export as ExportEntity;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Export\Export;
use Espo\Tools\Export\Factory as ExportFactory;
use Espo\Tools\Export\Jobs\Process;
use Espo\Tools\Export\Params;
use Espo\Tools\Export\Result;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ExportProcessJobSecurityTest extends TestCase
{
    /**
     * @return User&MockObject
     */
    private function createUserMock(
        bool $isActive = true,
        bool $isDeleted = false,
        bool $isPortal = false,
    ): User {
        $user = $this->createMock(User::class);
        $user->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === Attribute::DELETED ? $isDeleted : null
        );
        $user->method('isActive')->willReturn($isActive);
        $user->method('isPortal')->willReturn($isPortal);

        return $user;
    }

    public function testJobProcessMarksExportFailedWhenUserNotFound(): void
    {
        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-missing-user');
        $exportEntity->method('getCreatedBy')->willReturn(Link::create('missing-user-id'));
        $exportEntity->expects($this->once())
            ->method('setStatus')
            ->with(ExportEntity::STATUS_FAILED)
            ->willReturnSelf();

        /** @var RDBRepository<ExportEntity>&MockObject $exportRepo */
        $exportRepo = $this->createMock(RDBRepository::class);
        $exportRepo->method('getById')->with('exp-missing-user')->willReturn($exportEntity);

        /** @var RDBRepository<User>&MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('missing-user-id')->willReturn(null);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [ExportEntity::class, $exportRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->expects($this->once())->method('saveEntity')->with($exportEntity);

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $job = new Process($entityManager, $factory, $this->createMock(Language::class));

        $this->expectException(RuntimeException::class);

        $job->run(JobData::create()->withTargetId('exp-missing-user'));
    }

    public function testJobProcessMarksExportFailedWhenUserIsInactive(): void
    {
        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-inactive');
        $exportEntity->method('getCreatedBy')->willReturn(Link::create('inactive-user-id'));
        $exportEntity->expects($this->once())
            ->method('setStatus')
            ->with(ExportEntity::STATUS_FAILED)
            ->willReturnSelf();

        $inactiveUser = $this->createUserMock(isActive: false);

        /** @var RDBRepository<ExportEntity>&MockObject $exportRepo */
        $exportRepo = $this->createMock(RDBRepository::class);
        $exportRepo->method('getById')->with('exp-inactive')->willReturn($exportEntity);

        /** @var RDBRepository<User>&MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('inactive-user-id')->willReturn($inactiveUser);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [ExportEntity::class, $exportRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->expects($this->once())->method('saveEntity')->with($exportEntity);

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $job = new Process($entityManager, $factory, $this->createMock(Language::class));

        $this->expectException(RuntimeException::class);

        $job->run(JobData::create()->withTargetId('exp-inactive'));
    }

    public function testJobProcessMarksExportFailedWhenUserIsSoftDeleted(): void
    {
        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-deleted');
        $exportEntity->method('getCreatedBy')->willReturn(Link::create('deleted-user-id'));
        $exportEntity->expects($this->once())
            ->method('setStatus')
            ->with(ExportEntity::STATUS_FAILED)
            ->willReturnSelf();

        $deletedUser = $this->createUserMock(isActive: true, isDeleted: true);

        /** @var RDBRepository<ExportEntity>&MockObject $exportRepo */
        $exportRepo = $this->createMock(RDBRepository::class);
        $exportRepo->method('getById')->with('exp-deleted')->willReturn($exportEntity);

        /** @var RDBRepository<User>&MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('deleted-user-id')->willReturn($deletedUser);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [ExportEntity::class, $exportRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->expects($this->once())->method('saveEntity')->with($exportEntity);

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $job = new Process($entityManager, $factory, $this->createMock(Language::class));

        $this->expectException(RuntimeException::class);

        $job->run(JobData::create()->withTargetId('exp-deleted'));
    }

    public function testJobProcessMarksExportFailedWhenUserIsPortal(): void
    {
        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-portal');
        $exportEntity->method('getCreatedBy')->willReturn(Link::create('portal-user-id'));
        $exportEntity->expects($this->once())
            ->method('setStatus')
            ->with(ExportEntity::STATUS_FAILED)
            ->willReturnSelf();

        $portalUser = $this->createUserMock(isActive: true, isDeleted: false, isPortal: true);

        /** @var RDBRepository<ExportEntity>&MockObject $exportRepo */
        $exportRepo = $this->createMock(RDBRepository::class);
        $exportRepo->method('getById')->with('exp-portal')->willReturn($exportEntity);

        /** @var RDBRepository<User>&MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('portal-user-id')->willReturn($portalUser);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [ExportEntity::class, $exportRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->expects($this->once())->method('saveEntity')->with($exportEntity);

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $job = new Process($entityManager, $factory, $this->createMock(Language::class));

        $this->expectException(RuntimeException::class);

        $job->run(JobData::create()->withTargetId('exp-portal'));
    }

    public function testJobProcessMarksExportFailedAndPreservesPreviousExceptionWhenExportPermissionRevoked(): void
    {
        $params = Params::create('Account')->withAttributeList(['name']);

        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-revoked');
        $exportEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $exportEntity->method('getParams')->willReturn($params);

        $statuses = [];
        $exportEntity->method('setStatus')->willReturnCallback(
            static function (string $status) use (&$statuses, $exportEntity): ExportEntity {
                $statuses[] = $status;

                return $exportEntity;
            }
        );

        $activeUser = $this->createUserMock();

        /** @var RDBRepository<ExportEntity>&MockObject $exportRepo */
        $exportRepo = $this->createMock(RDBRepository::class);
        $exportRepo->method('getById')->with('exp-revoked')->willReturn($exportEntity);

        /** @var RDBRepository<User>&MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-1')->willReturn($activeUser);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [ExportEntity::class, $exportRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->expects($this->exactly(2))->method('saveEntity')->with($exportEntity);

        $export = $this->createMock(Export::class);
        $export->method('setParams')->with($params)->willReturnSelf();
        $export->method('run')->willThrowException(new Forbidden("No 'export' permission."));

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->once())->method('createForUser')->with($activeUser)->willReturn($export);

        $job = new Process($entityManager, $factory, $this->createMock(Language::class));

        try {
            $job->run(JobData::create()->withTargetId('exp-revoked'));
            $this->fail('Expected RuntimeException when export run throws Forbidden.');
        } catch (RuntimeException $e) {
            $this->assertInstanceOf(Forbidden::class, $e->getPrevious());
            $this->assertSame([ExportEntity::STATUS_RUNNING, ExportEntity::STATUS_FAILED], $statuses);
        }
    }

    public function testJobProcessRunsSuccessfullyForActiveUserAndPropagatesUserScopes(): void
    {
        $params = Params::create('Account')->withAttributeList(['name']);

        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-ok');
        $exportEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $exportEntity->method('getParams')->willReturn($params);
        $exportEntity->method('notifyOnFinish')->willReturn(false);

        $statuses = [];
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

        /** @var RDBRepository<ExportEntity>&MockObject $exportRepo */
        $exportRepo = $this->createMock(RDBRepository::class);
        $exportRepo->method('getById')->with('exp-ok')->willReturn($exportEntity);

        /** @var RDBRepository<User>&MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-1')->willReturn($activeUser);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [ExportEntity::class, $exportRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->expects($this->exactly(2))->method('saveEntity')->with($exportEntity);
        $entityManager->expects($this->once())->method('refreshEntity')->with($exportEntity);

        $export = $this->createMock(Export::class);
        $export->expects($this->once())->method('setParams')->with($params)->willReturnSelf();
        $export->expects($this->once())->method('run')->willReturn(new Result('att-export-1'));

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->once())->method('createForUser')->with($activeUser)->willReturn($export);

        $job = new Process($entityManager, $factory, $this->createMock(Language::class));

        $job->run(
            JobData::create([Process::PARAM_USER_SCOPES => ['Account']])
                ->withTargetId('exp-ok')
        );

        $this->assertSame([ExportEntity::STATUS_RUNNING, ExportEntity::STATUS_SUCCESS], $statuses);
    }

    public function testJobProcessRejectsParamsWithAccessControlDisabled(): void
    {
        $params = Params::create('Account')
            ->withAttributeList(['name'])
            ->withAccessControl(false);

        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-no-acl');
        $exportEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));
        $exportEntity->method('getParams')->willReturn($params);
        $exportEntity->expects($this->once())
            ->method('setStatus')
            ->with(ExportEntity::STATUS_FAILED)
            ->willReturnSelf();

        $activeUser = $this->createUserMock();

        /** @var RDBRepository<ExportEntity>&MockObject $exportRepo */
        $exportRepo = $this->createMock(RDBRepository::class);
        $exportRepo->method('getById')->with('exp-no-acl')->willReturn($exportEntity);

        /** @var RDBRepository<User>&MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-1')->willReturn($activeUser);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [ExportEntity::class, $exportRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->expects($this->once())->method('saveEntity')->with($exportEntity);

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $job = new Process($entityManager, $factory, $this->createMock(Language::class));

        $this->expectException(RuntimeException::class);

        $job->run(JobData::create()->withTargetId('exp-no-acl'));
    }

    public function testJobProcessMarksExportFailedWhenCreatedByMissing(): void
    {
        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-no-creator');
        $exportEntity->method('getCreatedBy')->willThrowException(new RuntimeException("No 'createdBy'."));
        $exportEntity->expects($this->once())
            ->method('setStatus')
            ->with(ExportEntity::STATUS_FAILED)
            ->willReturnSelf();

        /** @var RDBRepository<ExportEntity>&MockObject $exportRepo */
        $exportRepo = $this->createMock(RDBRepository::class);
        $exportRepo->method('getById')->with('exp-no-creator')->willReturn($exportEntity);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [ExportEntity::class, $exportRepo],
            ]);
        $entityManager->expects($this->once())->method('saveEntity')->with($exportEntity);

        $factory = $this->createMock(ExportFactory::class);
        $factory->expects($this->never())->method('createForUser');

        $job = new Process($entityManager, $factory, $this->createMock(Language::class));

        $this->expectException(RuntimeException::class);

        $job->run(JobData::create()->withTargetId('exp-no-creator'));
    }

    public function testExportFactoryCreateForUserBlocksDeletedAndInactiveUsers(): void
    {
        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->never())->method('createWithBinding');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->never())->method('createUserAcl');

        $factory = new ExportFactory($injectableFactory, $aclManager);

        foreach ([
            $this->createUserMock(isActive: false),
            $this->createUserMock(isActive: true, isDeleted: true),
        ] as $invalidUser) {
            try {
                $factory->createForUser($invalidUser);
                $this->fail('Expected Forbidden for invalid user in Export\Factory::createForUser().');
            } catch (Forbidden) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testExportFactoryCreateForUserAllowsActiveUserPositiveControl(): void
    {
        $activeUser = $this->createUserMock();
        $acl = $this->createMock(Acl::class);
        $export = $this->createMock(Export::class);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())->method('createUserAcl')->with($activeUser)->willReturn($acl);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->expects($this->once())
            ->method('createWithBinding')
            ->with(Export::class, $this->isInstanceOf(BindingContainer::class))
            ->willReturn($export);

        $factory = new ExportFactory($injectableFactory, $aclManager);

        $this->assertSame($export, $factory->createForUser($activeUser));
    }
}
