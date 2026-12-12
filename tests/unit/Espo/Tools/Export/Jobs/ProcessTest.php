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

namespace tests\unit\Espo\Tools\Export\Jobs;

use Espo\Core\Acl;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Field\Link;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Export as ExportEntity;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use PDOStatement;
use Espo\Tools\Export\Export as ExportTool;
use Espo\Tools\Export\Factory;
use Espo\Tools\Export\Jobs\Process;
use Espo\Tools\Export\Params;
use Espo\Tools\Export\Result;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ProcessTest extends TestCase
{
    public function testRunMarksExportFailedAndNeverExecutesWhenUserOrPermissionsRevoked(): void
    {
        $cases = [
            'deleted user' => [
                'userExists' => false,
                'isActive' => true,
                'isPortal' => false,
                'isEffectiveAdmin' => false,
                'exportDisabled' => false,
                'exportPerm' => Table::LEVEL_YES,
                'canRead' => true,
                'entityExportDisabled' => false,
            ],
            'deactivated user' => [
                'userExists' => true,
                'isActive' => false,
                'isPortal' => false,
                'isEffectiveAdmin' => false,
                'exportDisabled' => false,
                'exportPerm' => Table::LEVEL_YES,
                'canRead' => true,
                'entityExportDisabled' => false,
            ],
            'portal user' => [
                'userExists' => true,
                'isActive' => true,
                'isPortal' => true,
                'isEffectiveAdmin' => false,
                'exportDisabled' => false,
                'exportPerm' => Table::LEVEL_YES,
                'canRead' => true,
                'entityExportDisabled' => false,
            ],
            'global exportDisabled for non-admin' => [
                'userExists' => true,
                'isActive' => true,
                'isPortal' => false,
                'isEffectiveAdmin' => false,
                'exportDisabled' => true,
                'exportPerm' => Table::LEVEL_YES,
                'canRead' => true,
                'entityExportDisabled' => false,
            ],
            'revoked export permission' => [
                'userExists' => true,
                'isActive' => true,
                'isPortal' => false,
                'isEffectiveAdmin' => false,
                'exportDisabled' => false,
                'exportPerm' => Table::LEVEL_NO,
                'canRead' => true,
                'entityExportDisabled' => false,
            ],
            'revoked entity read permission' => [
                'userExists' => true,
                'isActive' => true,
                'isPortal' => false,
                'isEffectiveAdmin' => false,
                'exportDisabled' => false,
                'exportPerm' => Table::LEVEL_YES,
                'canRead' => false,
                'entityExportDisabled' => false,
            ],
            'entity exportDisabled metadata' => [
                'userExists' => true,
                'isActive' => true,
                'isPortal' => false,
                'isEffectiveAdmin' => false,
                'exportDisabled' => false,
                'exportPerm' => Table::LEVEL_YES,
                'canRead' => true,
                'entityExportDisabled' => true,
            ],
        ];

        foreach ($cases as $label => $cfg) {
            $exportEntity = $this->createMock(ExportEntity::class);
            $exportEntity->method('getId')->willReturn('exp-1');
            $exportEntity->method('getStatus')->willReturn(ExportEntity::STATUS_PENDING);
            $exportEntity->method('getCreatedBy')->willReturn(Link::create('user-1'));
            $exportEntity->method('getParams')->willReturn(Params::create('Account'));

            $statuses = [];
            $exportEntity->method('setStatus')->willReturnCallback(
                function (string $status) use ($exportEntity, &$statuses): ExportEntity {
                    $statuses[] = $status;

                    return $exportEntity;
                }
            );

            $user = null;
            if ($cfg['userExists']) {
                $user = $this->createMock(User::class);
                $user->method('isActive')->willReturn($cfg['isActive']);
                $user->method('isPortal')->willReturn($cfg['isPortal']);
                $user->method('isEffectiveAdmin')->willReturn($cfg['isEffectiveAdmin']);
            }

            $exportRepo = $this->createMock(RDBRepository::class);
            $exportRepo->method('getById')->with('exp-1')->willReturn($exportEntity);

            $userRepo = $this->createMock(RDBRepository::class);
            $userRepo->method('getById')->with('user-1')->willReturn($user);

            $claimStmt = $this->createMock(PDOStatement::class);
            $claimStmt->method('rowCount')->willReturn(1);
            $queryExecutor = $this->createMock(QueryExecutor::class);
            $queryExecutor->expects($this->once())->method('execute')->willReturn($claimStmt);

            $em = $this->createMock(EntityManager::class);
            $em->method('getRDBRepositoryByClass')->willReturnMap([
                [ExportEntity::class, $exportRepo],
                [User::class, $userRepo],
            ]);
            $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
            $em->method('getQueryExecutor')->willReturn($queryExecutor);
            $em->expects($this->once())->method('saveEntity')->with($exportEntity);

            $factory = $this->createMock(Factory::class);
            $factory->expects($this->never())->method('createForUser');

            $acl = $this->createMock(Acl::class);
            $acl->method('getPermissionLevel')->with(Permission::EXPORT)->willReturn($cfg['exportPerm']);
            $acl->method('check')->with('Account', Table::ACTION_READ)->willReturn($cfg['canRead']);
            $acl->method('tryCheck')->with('Account', Table::ACTION_READ)->willReturn($cfg['canRead']);

            $aclManager = $this->createMock(AclManager::class);
            if (!$cfg['userExists'] || !$cfg['isActive'] || $cfg['isPortal']) {
                $aclManager->expects($this->never())->method('createUserAcl');
            } else {
                $aclManager->method('createUserAcl')->willReturn($acl);
            }

            $config = $this->createMock(Config::class);
            $config->method('get')->with('exportDisabled')->willReturn($cfg['exportDisabled']);

            $metadata = $this->createMock(Metadata::class);
            $metadata->method('get')->with(['recordDefs', 'Account', 'exportDisabled'])
                ->willReturn($cfg['entityExportDisabled']);

            $job = new Process(
                $em,
                $factory,
                $this->createMock(Language::class),
                $aclManager,
                $config,
                $metadata,
                $this->createMock(LanguageFactory::class),
            );

            try {
                $job->run(JobData::create()->withTargetId('exp-1'));
                $this->fail("Expected RuntimeException for case '$label'.");
            } catch (RuntimeException) {
                $this->assertSame(
                    [ExportEntity::STATUS_RUNNING, ExportEntity::STATUS_FAILED],
                    $statuses,
                    "Case '$label' must transition Running -> Failed."
                );
            }
        }
    }

    public function testRunSucceedsForActiveEffectiveAdminWhenGlobalExportDisabled(): void
    {
        $exportEntity = $this->createMock(ExportEntity::class);
        $exportEntity->method('getId')->willReturn('exp-admin');
        $exportEntity->method('getStatus')->willReturn(ExportEntity::STATUS_PENDING);
        $exportEntity->method('getCreatedBy')->willReturn(Link::create('admin-1'));
        $exportEntity->method('getParams')->willReturn(Params::create('Account'));
        $exportEntity->method('notifyOnFinish')->willReturn(false);

        $statuses = [];
        $exportEntity->method('setStatus')->willReturnCallback(
            function (string $status) use ($exportEntity, &$statuses): ExportEntity {
                $statuses[] = $status;

                return $exportEntity;
            }
        );
        $exportEntity->method('setAttachmentId')->with('att-1')->willReturnSelf();

        $admin = $this->createMock(User::class);
        $admin->method('isActive')->willReturn(true);
        $admin->method('isPortal')->willReturn(false);
        $admin->method('isEffectiveAdmin')->willReturn(true);

        $events = [];
        $admin->expects($this->once())
            ->method('setScopes')
            ->with(['Account'])
            ->willReturnCallback(function () use (&$events, $admin): User {
                $events[] = 'user.setScopes';

                return $admin;
            });

        $exportRepo = $this->createMock(RDBRepository::class);
        $exportRepo->method('getById')->with('exp-admin')->willReturn($exportEntity);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('admin-1')->willReturn($admin);

        $claimStmt = $this->createMock(PDOStatement::class);
        $claimStmt->method('rowCount')->willReturn(1);
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())->method('execute')->willReturn($claimStmt);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [ExportEntity::class, $exportRepo],
            [User::class, $userRepo],
        ]);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);

        $exportTool = $this->createMock(ExportTool::class);
        $exportTool->method('setParams')->willReturnSelf();
        $exportTool->expects($this->once())->method('run')->willReturn(new Result('att-1'));

        $factory = $this->createMock(Factory::class);
        $factory->expects($this->once())->method('createForUser')->with($admin)->willReturn($exportTool);

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')->with(Permission::EXPORT)->willReturn(Table::LEVEL_YES);
        $acl->method('check')->with('Account', Table::ACTION_READ)->willReturn(true);
        $acl->method('tryCheck')->with('Account', Table::ACTION_READ)->willReturn(true);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('createUserAcl')
            ->with($admin)
            ->willReturnCallback(function () use (&$events, $acl): Acl {
                $events[] = 'acl.createUserAcl';

                return $acl;
            });

        $config = $this->createMock(Config::class);
        $config->method('get')->with('exportDisabled')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with(['recordDefs', 'Account', 'exportDisabled'])->willReturn(false);

        $job = new Process(
            $em,
            $factory,
            $this->createMock(Language::class),
            $aclManager,
            $config,
            $metadata,
            $this->createMock(LanguageFactory::class),
        );

        $job->run(
            JobData::create([Process::PARAM_USER_SCOPES => ['Account']])
                ->withTargetId('exp-admin')
        );

        $this->assertSame(['user.setScopes', 'acl.createUserAcl'], $events);
        $this->assertSame([ExportEntity::STATUS_RUNNING, ExportEntity::STATUS_SUCCESS], $statuses);
    }
}
