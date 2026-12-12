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

namespace tests\unit\Espo\Tools\EmailFolder;

use Closure;
use Espo\Controllers\EmailFolder as EmailFolderController;
use Espo\Controllers\GroupEmailFolder as GroupEmailFolderController;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\InjectableFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Entities\Email;
use Espo\Entities\EmailFolder;
use Espo\Entities\GroupEmailFolder;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\EmailFolder\GroupFolderService;
use Espo\Tools\EmailFolder\Service;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class EmailFolderSecurityTest extends TestCase
{
    public function testListAllEnforcesEmailAndEmailFolderReadScopeBeforeDbQueries(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-portal');
        $user->method('isEffectiveAdmin')->willReturn(false);

        $cases = [
            'EmailFolder scope denied (portal)' => [false, true],
            'Email scope denied' => [true, false],
        ];

        foreach ($cases as $label => [$allowFolder, $allowEmail]) {
            $em = $this->createMock(EntityManager::class);
            $em->expects($this->never())->method('getEntityById');
            $em->expects($this->never())->method('getRDBRepositoryByClass');

            $acl = $this->createMock(Acl::class);
            $acl->method('checkScope')->willReturnCallback(
                static fn (string $scope, ?string $action = null): bool => match ($scope) {
                    EmailFolder::ENTITY_TYPE => $allowFolder,
                    Email::ENTITY_TYPE => $allowEmail,
                    default => true,
                }
            );

            $service = new Service(
                $em,
                $acl,
                $this->createMock(Config::class),
                $user,
                $this->createMock(Language::class),
            );

            $caught = false;

            try {
                $service->listAll();
            } catch (ForbiddenSilent|Forbidden) {
                $caught = true;
            }

            $this->assertTrue($caught, "listAll() must deny access when {$label}.");
        }
    }

    public function testListAllSkipsGroupEmailFolderQueryWhenScopeDeniedOrEmptyTeamsAndClampsLimit(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('getTeamIdList')->willReturn([]);

        $folderSb = $this->createMock(RDBSelectBuilder::class);
        $folderSb->method('order')->willReturnSelf();
        $folderSb->expects($this->once())->method('limit')->with(0, 100)->willReturnSelf();
        $folderSb->method('find')->willReturn(new EntityCollection([], EmailFolder::ENTITY_TYPE));

        $folderRepo = $this->createMock(RDBRepository::class);
        $folderRepo->expects($this->once())->method('where')->with(['assignedUserId' => 'u-1'])->willReturn($folderSb);

        $groupRepo = $this->createMock(RDBRepository::class);
        $groupRepo->expects($this->never())->method('distinct');
        $groupRepo->expects($this->never())->method('leftJoin');

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $class): RDBRepository => $class === GroupEmailFolder::class ? $groupRepo : $folderRepo
        );
        $em->method('getNewEntity')->willReturnCallback(function (): EmailFolder {
            $e = $this->createMock(EmailFolder::class);
            $e->method('getValueMap')->willReturn((object) ['id' => 'sys', 'name' => 'Sys']);

            return $e;
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);

        $config = $this->createMock(Config::class);
        // Malformed non-positive config limit must fall back to default 100 instead of 0/negative limit.
        $config->method('get')->with('emailFolderMaxCount')->willReturn(-5);

        $lang = $this->createMock(Language::class);
        $lang->method('translate')->willReturn('Folder');

        $service = new Service($em, $acl, $config, $user, $lang);
        $result = $service->listAll();

        $this->assertCount(6, $result);
    }

    public function testEmailFolderMoveUpAndDownCheckScopeBeforeDbAndLockTransactionAndCheckNeighborEditAcl(): void
    {
        // 1. Scope edit=no rejects BEFORE getEntityById (no 404 vs 403 existence oracle).
        $emNoEdit = $this->createMock(EntityManager::class);
        $emNoEdit->expects($this->never())->method('getEntityById');
        $emNoEdit->expects($this->never())->method('getTransactionManager');

        $aclNoEdit = $this->createMock(Acl::class);
        $aclNoEdit->method('checkScope')->with(EmailFolder::ENTITY_TYPE, Table::ACTION_EDIT)->willReturn(false);

        $svcNoEdit = new Service(
            $emNoEdit,
            $aclNoEdit,
            $this->createMock(Config::class),
            $this->createMock(User::class),
            $this->createMock(Language::class),
        );

        foreach (['moveUp', 'moveDown'] as $method) {
            $caught = false;

            try {
                $svcNoEdit->$method('non-existent-id');
            } catch (Forbidden) {
                $caught = true;
            }

            $this->assertTrue($caught, "EmailFolder::{$method}() must check scope EDIT before DB lookup.");
        }

        // 2. Transactional FOR UPDATE locking + neighbor edit ACL check prevents mutating uneditable neighbor.
        $folderA = new EmailFolder(EmailFolder::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'order' => ['type' => Entity::INT],
                'assignedUserId' => ['type' => Entity::FOREIGN_ID],
            ],
        ]);
        $folderA->setMultiple(['id' => 'f-a', 'order' => 2, 'assignedUserId' => 'u-1']);

        $folderB = new EmailFolder(EmailFolder::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'order' => ['type' => Entity::INT],
                'assignedUserId' => ['type' => Entity::FOREIGN_ID],
            ],
        ]);
        $folderB->setMultiple(['id' => 'f-b', 'order' => 1, 'assignedUserId' => 'u-1']);

        $targetReadSb = $this->createMock(RDBSelectBuilder::class);
        $targetReadSb->expects($this->once())->method('findOne')->willReturn($folderA);

        $neighborReadSb = $this->createMock(RDBSelectBuilder::class);
        $neighborReadSb->expects($this->once())->method('order')->with('order', true)->willReturnSelf();
        $neighborReadSb->expects($this->once())->method('findOne')->willReturn($folderB);

        $whereCall = 0;
        $folderRepo = $this->createMock(RDBRepository::class);
        // Neighbor edit ACL denied before acquiring FOR UPDATE lock.
        $folderRepo->expects($this->never())->method('forUpdate');
        $folderRepo->expects($this->exactly(2))
            ->method('where')
            ->willReturnCallback(function (array $clause) use (&$whereCall, $targetReadSb, $neighborReadSb): RDBSelectBuilder {
                $whereCall++;

                return $whereCall === 1 ? $targetReadSb : $neighborReadSb;
            });

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

        $emTx = $this->createMock(EntityManager::class);
        $emTx->method('getTransactionManager')->willReturn($txManager);
        $emTx->method('getRDBRepositoryByClass')->with(EmailFolder::class)->willReturn($folderRepo);
        // Neighbor edit ACL denied -> MUST NOT save either folder!
        $emTx->expects($this->never())->method('saveEntity');

        $aclNeighborDenied = $this->createMock(Acl::class);
        $aclNeighborDenied->method('checkScope')->with(EmailFolder::ENTITY_TYPE, Table::ACTION_EDIT)->willReturn(true);
        $aclNeighborDenied->method('checkEntityEdit')->willReturnCallback(
            static fn (Entity $e): bool => $e === $folderA
        );

        $svcTx = new Service(
            $emTx,
            $aclNeighborDenied,
            $this->createMock(Config::class),
            $this->createMock(User::class),
            $this->createMock(Language::class),
        );

        $caughtNeighbor = false;

        try {
            $svcTx->moveUp('f-a');
        } catch (Forbidden) {
            $caughtNeighbor = true;
        }

        $this->assertTrue($caughtNeighbor, 'EmailFolder::moveUp() must throw Forbidden when neighbor folder is not editable.');
        $this->assertSame(2, $folderA->get('order'));
        $this->assertSame(1, $folderB->get('order'));
    }

    public function testGroupFolderMoveUpAndDownCheckScopeBeforeDbLockTxAndCheckNeighborEditAcl(): void
    {
        // 1. Scope edit=no rejects BEFORE getEntityById (eliminates 404 vs 403 oracle for non-admins).
        $emNoEdit = $this->createMock(EntityManager::class);
        $emNoEdit->expects($this->never())->method('getEntityById');
        $emNoEdit->expects($this->never())->method('getTransactionManager');

        $aclNoEdit = $this->createMock(Acl::class);
        $aclNoEdit->method('checkScope')->with(GroupEmailFolder::ENTITY_TYPE, Table::ACTION_EDIT)->willReturn(false);

        $svcNoEdit = new GroupFolderService($emNoEdit, $aclNoEdit);

        foreach (['moveUp', 'moveDown'] as $method) {
            $caught = false;

            try {
                $svcNoEdit->$method('gf-secret');
            } catch (Forbidden) {
                $caught = true;
            }

            $this->assertTrue($caught, "GroupFolderService::{$method}() must check scope EDIT before DB lookup.");
        }

        // 2. Transactional FOR UPDATE locking + neighbor edit ACL denies mutating another team's GroupEmailFolder.
        $gfMine = new GroupEmailFolder(GroupEmailFolder::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'order' => ['type' => Entity::INT],
            ],
        ]);
        $gfMine->setMultiple(['id' => 'gf-mine', 'order' => 1]);

        $gfOtherTeam = new GroupEmailFolder(GroupEmailFolder::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'order' => ['type' => Entity::INT],
            ],
        ]);
        $gfOtherTeam->setMultiple(['id' => 'gf-other', 'order' => 2]);

        $targetReadSb = $this->createMock(RDBSelectBuilder::class);
        $targetReadSb->expects($this->once())->method('findOne')->willReturn($gfMine);

        $neighborReadSb = $this->createMock(RDBSelectBuilder::class);
        $neighborReadSb->expects($this->once())->method('order')->with('order', false)->willReturnSelf();
        $neighborReadSb->expects($this->once())->method('findOne')->willReturn($gfOtherTeam);

        $call = 0;
        $gfRepo = $this->createMock(RDBRepository::class);
        // Neighbor edit ACL denied before acquiring FOR UPDATE lock.
        $gfRepo->expects($this->never())->method('forUpdate');
        $gfRepo->expects($this->exactly(2))
            ->method('where')
            ->willReturnCallback(function (array $clause) use (&$call, $targetReadSb, $neighborReadSb): RDBSelectBuilder {
                $call++;

                return $call === 1 ? $targetReadSb : $neighborReadSb;
            });

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

        $emTx = $this->createMock(EntityManager::class);
        $emTx->method('getTransactionManager')->willReturn($txManager);
        $emTx->method('getRDBRepositoryByClass')->with(GroupEmailFolder::class)->willReturn($gfRepo);
        $emTx->expects($this->never())->method('saveEntity');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->with(GroupEmailFolder::ENTITY_TYPE, Table::ACTION_EDIT)->willReturn(true);
        $acl->method('checkEntityEdit')->willReturnCallback(
            static fn (Entity $e): bool => $e === $gfMine
        );

        $svc = new GroupFolderService($emTx, $acl);

        $caughtNeighbor = false;

        try {
            $svc->moveDown('gf-mine');
        } catch (Forbidden) {
            $caughtNeighbor = true;
        }

        $this->assertTrue($caughtNeighbor, 'GroupFolderService::moveDown() must refuse to mutate uneditable neighbor folder.');
        $this->assertSame(1, $gfMine->getOrder());
        $this->assertSame(2, $gfOtherTeam->getOrder());
    }

    public function testControllersRejectNonStringAndEmptyIdsWithBadRequestInsteadOfTypeError(): void
    {
        $factory = $this->createMock(InjectableFactory::class);
        $factory->expects($this->never())->method('create');

        $efController = (new \ReflectionClass(EmailFolderController::class))->newInstanceWithoutConstructor();
        $propEf = new ReflectionProperty($efController, 'injectableFactory');
        $propEf->setValue($efController, $factory);

        $gfController = (new \ReflectionClass(GroupEmailFolderController::class))->newInstanceWithoutConstructor();
        $propGf = new ReflectionProperty($gfController, 'injectableFactory');
        $propGf->setValue($gfController, $factory);

        $badBodies = [
            'array id' => (object) ['id' => ['f1']],
            'int id' => (object) ['id' => 123],
            'object id' => (object) ['id' => (object) ['x' => 1]],
            'empty string' => (object) ['id' => ''],
            'whitespace only' => (object) ['id' => '   '],
        ];

        foreach ($badBodies as $label => $body) {
            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn($body);

            foreach ([$efController, $gfController] as $ctrl) {
                foreach (['postActionMoveUp', 'postActionMoveDown'] as $action) {
                    $caught = false;

                    try {
                        $ctrl->$action($request);
                    } catch (BadRequest) {
                        $caught = true;
                    }

                    $this->assertTrue(
                        $caught,
                        get_class($ctrl) . "::{$action}() must reject {$label} with BadRequest."
                    );
                }
            }
        }
    }

    public function testEmailFolderMoveUpSwapsOrdersAtomicallyInCanonicalIdOrderWhenBothEditable(): void
    {
        $folderA = new EmailFolder(EmailFolder::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'order' => ['type' => Entity::INT],
                'assignedUserId' => ['type' => Entity::FOREIGN_ID],
            ],
        ]);
        $folderA->setMultiple(['id' => 'f-a', 'order' => 2, 'assignedUserId' => 'u-1']);

        $folderB = new EmailFolder(EmailFolder::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'order' => ['type' => Entity::INT],
                'assignedUserId' => ['type' => Entity::FOREIGN_ID],
            ],
        ]);
        $folderB->setMultiple(['id' => 'f-b', 'order' => 1, 'assignedUserId' => 'u-1']);

        $targetSb = $this->createMock(RDBSelectBuilder::class);
        $targetSb->expects($this->once())->method('findOne')->willReturn($folderA);

        $neighborSb = $this->createMock(RDBSelectBuilder::class);
        $neighborSb->expects($this->once())->method('order')->with('order', true)->willReturnSelf();
        $neighborSb->expects($this->once())->method('findOne')->willReturn($folderB);

        $lockSb = $this->createMock(RDBSelectBuilder::class);
        $lockSb->expects($this->once())->method('where')->with([Attribute::ID => ['f-a', 'f-b']])->willReturnSelf();
        $lockSb->expects($this->once())->method('order')->with(Attribute::ID)->willReturnSelf();
        $lockSb->expects($this->once())->method('find')->willReturn(new EntityCollection([$folderA, $folderB], EmailFolder::ENTITY_TYPE));

        $call = 0;
        $repo = $this->createMock(RDBRepository::class);
        $repo->expects($this->exactly(2))
            ->method('where')
            ->willReturnCallback(function (array $clause) use (&$call, $targetSb, $neighborSb): RDBSelectBuilder {
                $call++;

                return $call === 1 ? $targetSb : $neighborSb;
            });
        $repo->expects($this->once())->method('forUpdate')->willReturn($lockSb);

        $tx = $this->createMock(TransactionManager::class);
        $tx->expects($this->once())->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

        $saved = [];
        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getRDBRepositoryByClass')->with(EmailFolder::class)->willReturn($repo);
        $em->expects($this->exactly(2))
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $e) use (&$saved): void {
                $saved[$e->getId()] = $e->get('order');
            });

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityEdit')->willReturn(true);

        $svc = new Service($em, $acl, $this->createMock(Config::class), $this->createMock(User::class), $this->createMock(Language::class));
        $svc->moveUp('f-a');

        $this->assertSame(['f-a' => 1, 'f-b' => 2], $saved);
    }

    public function testListAllEnforcesCheckAdminCheckEntityReadNumericStringLimitAndFieldOutputFiltering(): void
    {
        // 1. Scope::ADMIN denied (isEffectiveAdmin=true, acl->checkAdmin()=false) must reject cross-user listAll.
        $restrictedAdmin = $this->createMock(User::class);
        $restrictedAdmin->method('getId')->willReturn('u-admin');
        $restrictedAdmin->method('isEffectiveAdmin')->willReturn(true);

        $emDenied = $this->createMock(EntityManager::class);
        $emDenied->expects($this->never())->method('getEntityById');

        $aclNoAdmin = $this->createMock(Acl::class);
        $aclNoAdmin->method('checkScope')->willReturn(true);
        $aclNoAdmin->method('checkAdmin')->willReturn(false);

        $svcNoAdmin = new Service(
            $emDenied,
            $aclNoAdmin,
            $this->createMock(Config::class),
            $restrictedAdmin,
            $this->createMock(Language::class),
        );

        $caughtNoAdmin = false;

        try {
            $svcNoAdmin->listAll('u-other');
        } catch (ForbiddenSilent) {
            $caughtNoAdmin = true;
        }

        $this->assertTrue($caughtNoAdmin, 'F7: listAll($otherUserId) must use acl->checkAdmin(), not raw isEffectiveAdmin().');

        // 2. Regular admin with checkAdmin()=true but checkEntityRead($superAdmin)=false must be denied.
        $superAdmin = $this->createMock(User::class);
        $superAdmin->method('getId')->willReturn('u-super');

        $emSuper = $this->createMock(EntityManager::class);
        $emSuper->expects($this->once())->method('getEntityById')->with(User::ENTITY_TYPE, 'u-super')->willReturn($superAdmin);
        $emSuper->expects($this->never())->method('getRDBRepositoryByClass');

        $aclRegularAdmin = $this->createMock(Acl::class);
        $aclRegularAdmin->method('checkScope')->willReturn(true);
        $aclRegularAdmin->method('checkAdmin')->willReturn(true);
        $aclRegularAdmin->expects($this->once())->method('checkEntityRead')->with($superAdmin)->willReturn(false);

        $svcSuper = new Service(
            $emSuper,
            $aclRegularAdmin,
            $this->createMock(Config::class),
            $restrictedAdmin,
            $this->createMock(Language::class),
        );

        $caughtSuper = false;

        try {
            $svcSuper->listAll('u-super');
        } catch (ForbiddenSilent) {
            $caughtSuper = true;
        }

        $this->assertTrue($caughtSuper, 'F7: regular admin must not list super-admin/system private EmailFolders.');

        // 3. Numeric-string emailFolderMaxCount='25' is honored AND forbidden READ attributes are stripped.
        $selfUser = $this->createMock(User::class);
        $selfUser->method('getId')->willReturn('u-self');
        $selfUser->method('isEffectiveAdmin')->willReturn(false);
        $selfUser->method('getTeamIdList')->willReturn(['t-1']);

        $emailFolder = new EmailFolder(EmailFolder::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'skipNotifications' => ['type' => Entity::BOOL],
            ],
        ]);
        $emailFolder->setMultiple(['id' => 'ef-1', 'name' => 'Work', 'skipNotifications' => true]);

        $groupFolder = new GroupEmailFolder(GroupEmailFolder::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'order' => ['type' => Entity::INT],
            ],
        ]);
        $groupFolder->setMultiple(['id' => 'gf-1', 'name' => 'Support', 'order' => 1]);

        $efSb = $this->createMock(RDBSelectBuilder::class);
        $efSb->method('order')->willReturnSelf();
        $efSb->expects($this->once())->method('limit')->with(0, 25)->willReturnSelf();
        $efSb->method('find')->willReturn(new EntityCollection([$emailFolder], EmailFolder::ENTITY_TYPE));

        $efRepo = $this->createMock(RDBRepository::class);
        $efRepo->method('where')->with(['assignedUserId' => 'u-self'])->willReturn($efSb);

        $gfSb = $this->createMock(RDBSelectBuilder::class);
        $gfSb->method('leftJoin')->willReturnSelf();
        $gfSb->method('where')->willReturnSelf();
        $gfSb->method('order')->willReturnSelf();
        $gfSb->expects($this->once())->method('limit')->with(0, 25)->willReturnSelf();
        $gfSb->method('find')->willReturn(new EntityCollection([$groupFolder], GroupEmailFolder::ENTITY_TYPE));

        $gfRepo = $this->createMock(RDBRepository::class);
        $gfRepo->method('distinct')->willReturn($gfSb);

        $emList = $this->createMock(EntityManager::class);
        $emList->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $class): RDBRepository => $class === GroupEmailFolder::class ? $gfRepo : $efRepo
        );
        $emList->method('getNewEntity')->willReturnCallback(function (): EmailFolder {
            $e = $this->createMock(EmailFolder::class);
            $e->method('getValueMap')->willReturn((object) ['id' => 'sys', 'name' => 'Sys']);

            return $e;
        });

        $aclFilter = $this->createMock(Acl::class);
        $aclFilter->method('checkScope')->willReturn(true);
        $aclFilter->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope, string $action): array => match ($scope) {
                EmailFolder::ENTITY_TYPE => ['skipNotifications'],
                GroupEmailFolder::ENTITY_TYPE => ['order'],
                default => [],
            }
        );

        $cfgStr = $this->createMock(Config::class);
        $cfgStr->method('get')->with('emailFolderMaxCount')->willReturn('25');

        $lang = $this->createMock(Language::class);
        $lang->method('translate')->willReturn('Sys');

        $svcList = new Service($emList, $aclFilter, $cfgStr, $selfUser, $lang);
        $items = $svcList->listAll();

        $efOut = array_values(array_filter($items, static fn (array $r): bool => ($r['id'] ?? null) === 'ef-1'))[0] ?? [];
        $gfOut = array_values(array_filter($items, static fn (array $r): bool => ($r['id'] ?? null) === 'group:gf-1'))[0] ?? [];

        $this->assertArrayNotHasKey('skipNotifications', $efOut, 'F7: forbidden EmailFolder READ attribute must be stripped.');
        $this->assertArrayNotHasKey('order', $gfOut, 'F7: forbidden GroupEmailFolder READ attribute must be stripped.');
    }

    public function testEmailFolderMoveOwnLevelScopesLookupWithoutPrematureLockAndCanonicalizesLockOrder(): void
    {
        // 1. edit=own user targeting another user's ID must filter by assignedUserId, get NotFound, and NEVER acquire FOR UPDATE.
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $readSb = $this->createMock(RDBSelectBuilder::class);
        $readSb->expects($this->once())->method('findOne')->willReturn(null);

        $repoOwn = $this->createMock(RDBRepository::class);
        $repoOwn->expects($this->never())->method('forUpdate');
        $repoOwn->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => 'other-folder', 'assignedUserId' => 'u-1'])
            ->willReturn($readSb);

        $tx = $this->createMock(TransactionManager::class);
        $tx->expects($this->once())->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

        $emOwn = $this->createMock(EntityManager::class);
        $emOwn->method('getTransactionManager')->willReturn($tx);
        $emOwn->method('getRDBRepositoryByClass')->with(EmailFolder::class)->willReturn($repoOwn);

        $aclOwn = $this->createMock(Acl::class);
        $aclOwn->method('checkScope')->with(EmailFolder::ENTITY_TYPE, Table::ACTION_EDIT)->willReturn(true);
        $aclOwn->method('getLevel')->with(EmailFolder::ENTITY_TYPE, Table::ACTION_EDIT)->willReturn(Table::LEVEL_OWN);

        $svcOwn = new Service($emOwn, $aclOwn, $this->createMock(Config::class), $user, $this->createMock(Language::class));

        $caughtNotFound = false;

        try {
            $svcOwn->moveUp('other-folder');
        } catch (NotFound) {
            $caughtNotFound = true;
        }

        $this->assertTrue($caughtNotFound, 'F7: edit=own must scope lookup by assignedUserId and return NotFound without locking.');

        // 2. Positive moveDown locks BOTH folders in canonical id ASC order (eliminates AB-BA deadlock + unindexed gap lock).
        $folderZ = new EmailFolder(EmailFolder::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'order' => ['type' => Entity::INT],
                'assignedUserId' => ['type' => Entity::FOREIGN_ID],
            ],
        ]);
        $folderZ->setMultiple(['id' => 'f-z', 'order' => 1, 'assignedUserId' => 'u-1']);

        $folderA = new EmailFolder(EmailFolder::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'order' => ['type' => Entity::INT],
                'assignedUserId' => ['type' => Entity::FOREIGN_ID],
            ],
        ]);
        $folderA->setMultiple(['id' => 'f-a', 'order' => 2, 'assignedUserId' => 'u-1']);

        $targetReadSb = $this->createMock(RDBSelectBuilder::class);
        $targetReadSb->expects($this->once())->method('findOne')->willReturn($folderZ);

        $neighborReadSb = $this->createMock(RDBSelectBuilder::class);
        $neighborReadSb->expects($this->once())->method('order')->with('order', false)->willReturnSelf();
        $neighborReadSb->expects($this->once())->method('findOne')->willReturn($folderA);

        $lockSb = $this->createMock(RDBSelectBuilder::class);
        $lockSb->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => ['f-a', 'f-z']])
            ->willReturnSelf();
        $lockSb->expects($this->once())
            ->method('order')
            ->with(Attribute::ID)
            ->willReturnSelf();
        $lockSb->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$folderA, $folderZ], EmailFolder::ENTITY_TYPE));

        $whereCall = 0;
        $repoSwap = $this->createMock(RDBRepository::class);
        $repoSwap->expects($this->exactly(2))
            ->method('where')
            ->willReturnCallback(function (array $clause) use (&$whereCall, $targetReadSb, $neighborReadSb): RDBSelectBuilder {
                $whereCall++;
                if ($whereCall === 1) {
                    $this->assertSame([Attribute::ID => 'f-z', 'assignedUserId' => 'u-1'], $clause);

                    return $targetReadSb;
                }
                $this->assertSame(['order>' => 1, 'assignedUserId' => 'u-1'], $clause);

                return $neighborReadSb;
            });
        $repoSwap->expects($this->once())->method('forUpdate')->willReturn($lockSb);

        $saved = [];
        $txSwap = $this->createMock(TransactionManager::class);
        $txSwap->expects($this->once())->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

        $emSwap = $this->createMock(EntityManager::class);
        $emSwap->method('getTransactionManager')->willReturn($txSwap);
        $emSwap->method('getRDBRepositoryByClass')->with(EmailFolder::class)->willReturn($repoSwap);
        $emSwap->expects($this->exactly(2))
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $e) use (&$saved): void {
                $saved[$e->getId()] = $e->get('order');
            });

        $aclSwap = $this->createMock(Acl::class);
        $aclSwap->method('checkScope')->willReturn(true);
        $aclSwap->method('getLevel')->willReturn(Table::LEVEL_OWN);
        $aclSwap->method('checkEntityEdit')->willReturn(true);

        $svcSwap = new Service($emSwap, $aclSwap, $this->createMock(Config::class), $user, $this->createMock(Language::class));
        $svcSwap->moveDown('f-z');

        $this->assertSame(['f-z' => 2, 'f-a' => 1], $saved);
    }

    public function testGroupFolderMoveClosesTeamOracleAvoidsPrematureLockAndSwapsAtomicallyInCanonicalIdOrder(): void
    {
        // 1. edit=team missing ID throws Forbidden (not NotFound), closing 404/403 oracle without locking.
        $readMissingSb = $this->createMock(RDBSelectBuilder::class);
        $readMissingSb->expects($this->once())->method('findOne')->willReturn(null);

        $repoMissing = $this->createMock(RDBRepository::class);
        $repoMissing->expects($this->never())->method('forUpdate');
        $repoMissing->expects($this->once())->method('where')->with([Attribute::ID => 'gf-missing'])->willReturn($readMissingSb);

        $txMissing = $this->createMock(TransactionManager::class);
        $txMissing->expects($this->once())->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

        $emMissing = $this->createMock(EntityManager::class);
        $emMissing->method('getTransactionManager')->willReturn($txMissing);
        $emMissing->method('getRDBRepositoryByClass')->with(GroupEmailFolder::class)->willReturn($repoMissing);

        $aclTeam = $this->createMock(Acl::class);
        $aclTeam->method('checkScope')->with(GroupEmailFolder::ENTITY_TYPE, Table::ACTION_EDIT)->willReturn(true);
        $aclTeam->method('getLevel')->with(GroupEmailFolder::ENTITY_TYPE, Table::ACTION_EDIT)->willReturn(Table::LEVEL_TEAM);

        $svcTeam = new GroupFolderService($emMissing, $aclTeam);

        $caughtForbidden = false;

        try {
            $svcTeam->moveUp('gf-missing');
        } catch (Forbidden) {
            $caughtForbidden = true;
        }

        $this->assertTrue($caughtForbidden, 'F7: restricted edit=team GroupFolderService must throw Forbidden on missing ID.');

        // 2. Positive GroupFolderService::moveUp swaps orders atomically via canonical id ASC lock and asserts order('order', true).
        $gfB = new GroupEmailFolder(GroupEmailFolder::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'order' => ['type' => Entity::INT],
            ],
        ]);
        $gfB->setMultiple(['id' => 'gf-b', 'order' => 2]);

        $gfA = new GroupEmailFolder(GroupEmailFolder::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'order' => ['type' => Entity::INT],
            ],
        ]);
        $gfA->setMultiple(['id' => 'gf-a', 'order' => 1]);

        $targetReadSb = $this->createMock(RDBSelectBuilder::class);
        $targetReadSb->expects($this->once())->method('findOne')->willReturn($gfB);

        $neighborReadSb = $this->createMock(RDBSelectBuilder::class);
        $neighborReadSb->expects($this->once())->method('order')->with('order', true)->willReturnSelf();
        $neighborReadSb->expects($this->once())->method('findOne')->willReturn($gfA);

        $lockSb = $this->createMock(RDBSelectBuilder::class);
        $lockSb->expects($this->once())->method('where')->with([Attribute::ID => ['gf-a', 'gf-b']])->willReturnSelf();
        $lockSb->expects($this->once())->method('order')->with(Attribute::ID)->willReturnSelf();
        $lockSb->expects($this->once())->method('find')->willReturn(new EntityCollection([$gfA, $gfB], GroupEmailFolder::ENTITY_TYPE));

        $whereCall = 0;
        $repoSwap = $this->createMock(RDBRepository::class);
        $repoSwap->expects($this->exactly(2))
            ->method('where')
            ->willReturnCallback(function (array $clause) use (&$whereCall, $targetReadSb, $neighborReadSb): RDBSelectBuilder {
                $whereCall++;
                if ($whereCall === 1) {
                    $this->assertSame([Attribute::ID => 'gf-b'], $clause);

                    return $targetReadSb;
                }
                $this->assertSame(['order<' => 2], $clause);

                return $neighborReadSb;
            });
        $repoSwap->expects($this->once())->method('forUpdate')->willReturn($lockSb);

        $saved = [];
        $txSwap = $this->createMock(TransactionManager::class);
        $txSwap->expects($this->once())->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

        $emSwap = $this->createMock(EntityManager::class);
        $emSwap->method('getTransactionManager')->willReturn($txSwap);
        $emSwap->method('getRDBRepositoryByClass')->with(GroupEmailFolder::class)->willReturn($repoSwap);
        $emSwap->expects($this->exactly(2))
            ->method('saveEntity')
            ->willReturnCallback(function (Entity $e) use (&$saved): void {
                $saved[$e->getId()] = $e->get('order');
            });

        $aclAll = $this->createMock(Acl::class);
        $aclAll->method('checkScope')->willReturn(true);
        $aclAll->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclAll->method('checkEntityEdit')->willReturn(true);

        $svcSwap = new GroupFolderService($emSwap, $aclAll);
        $svcSwap->moveUp('gf-b');

        $this->assertSame(['gf-b' => 1, 'gf-a' => 2], $saved);
    }

    public function testControllersTrimIdAndUserIdBeforeDelegatingToServices(): void
    {
        $efSvc = $this->createMock(Service::class);
        $efSvc->expects($this->once())->method('moveUp')->with('f-123');
        $efSvc->expects($this->once())->method('moveDown')->with('f-456');
        $efSvc->expects($this->once())->method('listAll')->with('u-789')->willReturn([]);

        $gfSvc = $this->createMock(GroupFolderService::class);
        $gfSvc->expects($this->once())->method('moveUp')->with('gf-123');
        $gfSvc->expects($this->once())->method('moveDown')->with('gf-456');

        $factory = $this->createMock(InjectableFactory::class);
        $factory->method('create')->willReturnCallback(
            static fn (string $class): object => $class === GroupFolderService::class ? $gfSvc : $efSvc
        );

        $efCtrl = (new \ReflectionClass(EmailFolderController::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($efCtrl, 'injectableFactory'))->setValue($efCtrl, $factory);

        $gfCtrl = (new \ReflectionClass(GroupEmailFolderController::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($gfCtrl, 'injectableFactory'))->setValue($gfCtrl, $factory);

        $reqUp = $this->createMock(Request::class);
        $reqUp->method('getParsedBody')->willReturn((object) ['id' => "  f-123 \t"]);
        $efCtrl->postActionMoveUp($reqUp);

        $reqDown = $this->createMock(Request::class);
        $reqDown->method('getParsedBody')->willReturn((object) ['id' => ' f-456 ']);
        $efCtrl->postActionMoveDown($reqDown);

        $reqList = $this->createMock(Request::class);
        $reqList->method('getQueryParam')->with('userId')->willReturn('  u-789  ');
        $efCtrl->getActionListAll($reqList);

        $reqGfUp = $this->createMock(Request::class);
        $reqGfUp->method('getParsedBody')->willReturn((object) ['id' => '  gf-123  ']);
        $gfCtrl->postActionMoveUp($reqGfUp);

        $reqGfDown = $this->createMock(Request::class);
        $reqGfDown->method('getParsedBody')->willReturn((object) ['id' => " gf-456\n"]);
        $gfCtrl->postActionMoveDown($reqGfDown);
    }
}
