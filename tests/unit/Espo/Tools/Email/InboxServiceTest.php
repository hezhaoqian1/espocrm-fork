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

namespace tests\unit\Espo\Tools\Email;

use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\Link;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Log;
use Espo\Core\WebSocket\Submission;
use Espo\Entities\Email;
use Espo\Entities\EmailFolder;
use Espo\Entities\GroupEmailFolder;
use Espo\Entities\User;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Email\InboxService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class InboxServiceTest extends TestCase
{
    private User&MockObject $user;
    private EntityManager&MockObject $entityManager;
    private AclManager&MockObject $aclManager;
    private SelectBuilderFactory&MockObject $selectBuilderFactory;
    private InboxService $service;

    protected function setUp(): void
    {
        $this->user = $this->createMock(User::class);
        $this->user->method('getId')->willReturn('user-1');

        $this->entityManager = $this->createMock(EntityManager::class);
        $this->aclManager = $this->createMock(AclManager::class);
        $this->selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $this->service = new InboxService(
            $this->user,
            $this->entityManager,
            $this->aclManager,
            $this->createMock(Log::class),
            $this->selectBuilderFactory,
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );
    }

    public function testGetFoldersNotReadCountsThrowsForbiddenWithoutEmailReadScope(): void
    {
        $this->aclManager->method('checkScope')
            ->with($this->user, Email::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(false);

        $this->selectBuilderFactory->expects($this->never())->method('create');

        $this->expectException(Forbidden::class);

        $this->service->getFoldersNotReadCounts();
    }

    public function testGetFoldersNotReadCountsPropagatesForbiddenInsteadOfRuntimeException500(): void
    {
        $this->aclManager->method('checkScope')->willReturnMap([
            [$this->user, Email::ENTITY_TYPE, Table::ACTION_READ, true],
            [$this->user, EmailFolder::ENTITY_TYPE, Table::ACTION_READ, false],
            [$this->user, GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ, false],
        ]);

        $this->user->method('isEffectiveAdmin')->willReturn(false);
        $this->user->method('getTeamIdList')->willReturn([]);

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->method('withWhere')->willReturnSelf();
        $selectBuilder->method('build')->willThrowException(new Forbidden('No access'));

        $this->selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $emptySelect = $this->createMock(RDBSelectBuilder::class);
        $emptySelect->method('distinct')->willReturnSelf();
        $emptySelect->method('leftJoin')->willReturnSelf();
        $emptySelect->method('where')->willReturnSelf();
        $emptySelect->method('find')->willReturn(new EntityCollection([]));

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')->willReturn($emptySelect);
        $repo->method('distinct')->willReturn($emptySelect);

        $this->entityManager->method('getRDBRepository')->willReturn($repo);
        $this->entityManager->method('getRDBRepositoryByClass')->with(GroupEmailFolder::class)->willReturn($repo);

        $this->expectException(Forbidden::class);

        $this->service->getFoldersNotReadCounts();
    }

    public function testMoveAndTrashEnforceEmailReadScopeBeforeLookupAndEntityReadWithoutOracle(): void
    {
        // Case 1: User has Email read = no -> must throw Forbidden BEFORE touching Email repository.
        $this->aclManager->method('checkScope')
            ->with($this->user, Email::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(false);

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        foreach (['moveToFolder', 'moveToTrash', 'retrieveFromTrash', 'moveToFolderIdList', 'moveToTrashIdList', 'retrieveFromTrashIdList'] as $method) {
            try {
                if ($method === 'moveToFolder') {
                    $this->service->moveToFolder('email-secret', 'inbox');
                } else if ($method === 'moveToFolderIdList') {
                    $this->service->moveToFolderIdList(['email-secret'], 'inbox');
                } else if ($method === 'moveToTrashIdList') {
                    $this->service->moveToTrashIdList(['email-secret']);
                } else if ($method === 'retrieveFromTrashIdList') {
                    $this->service->retrieveFromTrashIdList(['email-secret']);
                } else {
                    $this->service->$method('email-secret');
                }
                $this->fail("Expected Forbidden for $method without Email read scope.");
            } catch (Forbidden) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testMoveAndTrashDenyUnreadableEmailAndMissingEmailUniformlyForRestrictedUser(): void
    {
        $this->aclManager->method('checkScope')->willReturnMap([
            [$this->user, Email::ENTITY_TYPE, Table::ACTION_READ, true],
            [$this->user, EmailFolder::ENTITY_TYPE, Table::ACTION_READ, false],
            [$this->user, GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ, false],
        ]);
        $this->aclManager->method('checkReadAll')
            ->with($this->user, Email::ENTITY_TYPE)
            ->willReturn(false);
        $this->aclManager->method('checkEntityRead')->willReturn(false);

        $secretEmail = $this->createMock(Email::class);
        $secretEmail->method('getId')->willReturn('email-secret');
        $secretEmail->method('getGroupFolder')->willReturn(Link::create('gf-1'));

        $currentIds = [];
        $emailSb = $this->createMock(RDBSelectBuilder::class);
        $emailSb->method('select')->willReturnSelf();
        $emailSb->method('where')->willReturnCallback(static function (array $w) use (&$currentIds, $emailSb): RDBSelectBuilder {
            $currentIds = is_array($w['id'] ?? null) ? $w['id'] : [];

            return $emailSb;
        });
        $emailSb->method('order')->willReturnSelf();
        $emailSb->method('forUpdate')->willReturnSelf();
        $emailSb->method('find')->willReturnCallback(static function () use (&$currentIds, $secretEmail): EntityCollection {
            return in_array('email-secret', $currentIds, true)
                ? new EntityCollection([$secretEmail])
                : new EntityCollection([]);
        });

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('select')->willReturn($emailSb);
        $emailRepo->method('where')->willReturn($emailSb);
        $emailRepo->method('getById')->willReturnCallback(
            fn (string $id): ?Email => $id === 'email-secret' ? $secretEmail : null
        );

        $gfSb = $this->createMock(RDBSelectBuilder::class);
        $gfSb->method('select')->willReturnSelf();
        $gfSb->method('where')->willReturnSelf();
        $gfSb->method('order')->willReturnSelf();
        $gfSb->method('forShare')->willReturnSelf();
        $gfSb->method('find')->willReturn(new EntityCollection([]));
        $gfRepo = $this->createMock(RDBRepository::class);
        $gfRepo->method('select')->willReturn($gfSb);
        $gfRepo->method('where')->willReturn($gfSb);

        $tm = $this->createMock(\Espo\ORM\TransactionManager::class);
        $tm->method('run')->willReturnCallback(static fn (callable $fn): mixed => $fn());
        $defs = $this->createMock(\Espo\ORM\Defs::class);
        $defs->method('tryGetEntity')->willReturn(null);

        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [Email::class, $emailRepo],
            [GroupEmailFolder::class, $gfRepo],
        ]);
        $this->entityManager->method('getTransactionManager')->willReturn($tm);
        $this->entityManager->method('getDefs')->willReturn($defs);
        // Must NEVER probe GroupEmailFolder or mutate DB when user lacks read access to email!
        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->entityManager->expects($this->never())->method('getQueryExecutor');

        foreach (['email-secret', 'email-nonexistent'] as $candidateId) {
            foreach (['moveToFolder', 'moveToTrash', 'retrieveFromTrash'] as $method) {
                try {
                    if ($method === 'moveToFolder') {
                        $this->service->moveToFolder($candidateId, 'inbox');
                    } else {
                        $this->service->$method($candidateId);
                    }
                    $this->fail("Expected Forbidden for $method on $candidateId.");
                } catch (Forbidden) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function testMoveToGroupFolderHidesMissingFolderBehindForbiddenWhenNotReadAll(): void
    {
        $this->aclManager->method('checkScope')->willReturnCallback(
            static fn (User $u, string $scope, string $action): bool => $scope === Email::ENTITY_TYPE || $scope === GroupEmailFolder::ENTITY_TYPE
        );
        $this->aclManager->method('checkReadAll')->willReturnCallback(
            static fn (User $u, string $scope): bool => $scope === Email::ENTITY_TYPE
        );

        $email = $this->createMock(Email::class);
        $email->method('getId')->willReturn('email-own');
        $email->method('getGroupFolder')->willReturn(null);
        $this->aclManager->method('checkEntityRead')->willReturnCallback(
            static fn (User $u, $e): bool => $e === $email
        );

        $emailSb = $this->createMock(RDBSelectBuilder::class);
        $emailSb->method('select')->willReturnSelf();
        $emailSb->method('where')->willReturnSelf();
        $emailSb->method('order')->willReturnSelf();
        $emailSb->method('forUpdate')->willReturnSelf();
        $emailSb->method('find')->willReturn(new EntityCollection([$email]));

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('select')->willReturn($emailSb);
        $emailRepo->method('where')->willReturn($emailSb);
        $emailRepo->method('getById')->with('email-own')->willReturn($email);

        $folderSb = $this->createMock(RDBSelectBuilder::class);
        $folderSb->method('select')->willReturnSelf();
        $folderSb->method('where')->willReturnSelf();
        $folderSb->method('order')->willReturnSelf();
        $folderSb->method('forShare')->willReturnSelf();
        $folderSb->method('find')->willReturn(new EntityCollection([]));

        $folderRepo = $this->createMock(RDBRepository::class);
        $folderRepo->method('select')->willReturn($folderSb);
        $folderRepo->method('where')->willReturn($folderSb);
        $folderRepo->method('getById')->with('gf-nonexistent')->willReturn(null);

        $tm = $this->createMock(\Espo\ORM\TransactionManager::class);
        $tm->method('run')->willReturnCallback(static fn (callable $fn): mixed => $fn());
        $defs = $this->createMock(\Espo\ORM\Defs::class);
        $defs->method('tryGetEntity')->willReturn(null);

        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [Email::class, $emailRepo],
            [GroupEmailFolder::class, $folderRepo],
        ]);
        $this->entityManager->method('getTransactionManager')->willReturn($tm);
        $this->entityManager->method('getDefs')->willReturn($defs);

        $this->expectException(Forbidden::class);
        $this->service->moveToFolder('email-own', 'group:gf-nonexistent');
    }
}
