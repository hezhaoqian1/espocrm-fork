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
 ************************************************************************/

namespace tests\unit\Espo\Tools\Stream;

use Espo\Core\Acl;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Stream\MassNotePreparator;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService;
use Espo\Tools\Stream\RecordService\Helper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use PHPUnit\Framework\TestCase;

class RecordServiceTest extends TestCase
{
    public function testApplyIgnoreStillExcludesNoStreamParentScopeWhenAllScopesAreReadable(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(false);

        $account = $this->createMock(Entity::class);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntity')->with($account, \Espo\Core\Acl\Table::ACTION_STREAM)->willReturn(true);

        /** @var Select[] $capturedQueries */
        $capturedQueries = [];

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')->willReturnCallback(
            function (Select $query) use (&$capturedQueries): RDBSelectBuilder {
                $capturedQueries[] = $query;

                $rdbSelect = $this->createMock(RDBSelectBuilder::class);
                $rdbSelect->method('find')->willReturn(new EntityCollection([], Note::ENTITY_TYPE));
                $rdbSelect->method('count')->willReturn(0);

                return $rdbSelect;
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($account);
        $entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);

        $helper = $this->createMock(Helper::class);
        $helper->method('getOnlyTeamEntityTypeList')->willReturn([]);
        $helper->method('getOnlyOwnEntityTypeList')->willReturn([]);
        $helper->method('getIgnoreScopeList')->willReturnCallback(
            fn (User $u, bool $forParent = false): array => $forParent ? ['Account', 'Contact'] : []
        );

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')->willReturn(SelectBuilder::create()->from(Note::ENTITY_TYPE));

        $service = new RecordService(
            $entityManager,
            $user,
            $acl,
            $this->createMock(NoteAccessControl::class),
            $helper,
            $queryHelper,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $this->createMock(SelectBuilderFactory::class),
        );

        $service->find('Account', 'acc-1', SearchParams::create()->withMaxSize(10));

        $this->assertNotEmpty($capturedQueries);
        $rawWhere = json_encode($capturedQueries[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($rawWhere);
        // Normal find() must NOT exempt target scope (unlike findUpdates()).
        $this->assertStringContainsString('"parentType!=":["Account","Contact"]', $rawWhere);
        $this->assertStringNotContainsString('"relatedType!=":[]', $rawWhere);
    }

    public function testFindUpdatesOnUserForAdminDoesNotExcludeUserParentScope(): void
    {
        $admin = $this->createMock(User::class);
        $admin->method('isPortal')->willReturn(false);
        $admin->method('isEffectiveAdmin')->willReturn(true);

        $targetUser = $this->createMock(User::class);

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')
            ->with(Acl\Permission::AUDIT)
            ->willReturn(Acl\Table::LEVEL_YES);
        $acl->method('checkEntityRead')->with($targetUser)->willReturn(true);

        /** @var Select[] $capturedQueries */
        $capturedQueries = [];

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')->willReturnCallback(
            function (Select $query) use (&$capturedQueries): RDBSelectBuilder {
                $capturedQueries[] = $query;

                $rdbSelect = $this->createMock(RDBSelectBuilder::class);
                $rdbSelect->method('find')->willReturn(new EntityCollection([], Note::ENTITY_TYPE));
                $rdbSelect->method('count')->willReturn(0);

                return $rdbSelect;
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')->with(User::ENTITY_TYPE, 'u-1')->willReturn($targetUser);
        $entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);

        // User scope has no 'stream' action, so getIgnoreScopeList($admin, true) returns ['User'].
        $helper = $this->createMock(Helper::class);
        $helper->method('getOnlyTeamEntityTypeList')->willReturn([]);
        $helper->method('getOnlyOwnEntityTypeList')->willReturn([]);
        $helper->method('getIgnoreScopeList')->willReturnCallback(
            fn (User $u, bool $forParent = false): array => $forParent ? [User::ENTITY_TYPE] : []
        );

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')->willReturn(SelectBuilder::create()->from(Note::ENTITY_TYPE));

        $service = new RecordService(
            $entityManager,
            $admin,
            $acl,
            $this->createMock(NoteAccessControl::class),
            $helper,
            $queryHelper,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $this->createMock(SelectBuilderFactory::class),
        );

        $service->findUpdates(User::ENTITY_TYPE, 'u-1', SearchParams::create()->withMaxSize(10));

        $this->assertNotEmpty($capturedQueries);
        $rawWhere = json_encode($capturedQueries[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($rawWhere);
        $this->assertStringNotContainsString('"parentType!="', $rawWhere);
    }

    public function testFindUpdatesOnNoStreamScopePreservesTargetParentWhileExcludingOtherNoStreamScopes(): void
    {
        $user = $this->createMock(User::class);
        $user->method('isPortal')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $contact = $this->createMock(Entity::class);

        $acl = $this->createMock(Acl::class);
        $acl->method('getPermissionLevel')
            ->with(Acl\Permission::AUDIT)
            ->willReturn(Acl\Table::LEVEL_YES);
        $acl->method('checkEntityRead')->with($contact)->willReturn(true);

        /** @var Select[] $capturedQueries */
        $capturedQueries = [];

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')->willReturnCallback(
            function (Select $query) use (&$capturedQueries): RDBSelectBuilder {
                $capturedQueries[] = $query;

                $rdbSelect = $this->createMock(RDBSelectBuilder::class);
                $rdbSelect->method('find')->willReturn(new EntityCollection([], Note::ENTITY_TYPE));
                $rdbSelect->method('count')->willReturn(0);

                return $rdbSelect;
            }
        );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')->with('Contact', 'c-1')->willReturn($contact);
        $entityManager->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);

        $helper = $this->createMock(Helper::class);
        $helper->method('getOnlyTeamEntityTypeList')->willReturn([]);
        $helper->method('getOnlyOwnEntityTypeList')->willReturn([]);
        $helper->method('getIgnoreScopeList')->willReturnCallback(
            fn (User $u, bool $forParent = false): array => $forParent ? ['Contact', 'Lead'] : []
        );

        $queryHelper = $this->createMock(QueryHelper::class);
        $queryHelper->method('buildBaseQueryBuilder')->willReturn(SelectBuilder::create()->from(Note::ENTITY_TYPE));

        $service = new RecordService(
            $entityManager,
            $user,
            $acl,
            $this->createMock(NoteAccessControl::class),
            $helper,
            $queryHelper,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $this->createMock(SelectBuilderFactory::class),
        );

        $service->findUpdates('Contact', 'c-1', SearchParams::create()->withMaxSize(10));

        $this->assertNotEmpty($capturedQueries);
        $rawWhere = json_encode($capturedQueries[0]->getRaw()['whereClause'] ?? []);
        $this->assertIsString($rawWhere);
        $this->assertStringContainsString('"parentType!=":["Lead"]', $rawWhere);
        $this->assertStringNotContainsString('"parentType!=":["Contact"', $rawWhere);
    }
}
