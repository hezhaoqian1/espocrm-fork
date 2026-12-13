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

namespace tests\unit\Espo\Tools\UserReaction;

use Espo\Controllers\Stream as StreamController;
use Espo\Core\Acl;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\DateTime;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Core\WebSocket\Submission as WebSocketSubmission;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\Entities\UserReaction;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\ORM\TransactionManager;
use Espo\ORM\Value\ValueAccessor;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Tools\Notification\AccessChecker as NotificationAccessChecker;
use Espo\Tools\Stream\Api\DeleteMyReactions;
use Espo\Tools\Stream\Api\PostMyReactions;
use Espo\Tools\Stream\MyReactionsService;
use Espo\Tools\Stream\RecordService;
use Espo\Tools\Stream\Service as StreamService;
use Espo\Tools\Stream\UserRecordService;
use Espo\Tools\UserReaction\NotificationService;
use Espo\Tools\UserReaction\ReactionStreamService;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class UserReactionSecurityTest extends TestCase
{
    // =========================================================================
    // 1. Controllers\Stream: input validation & early truncation
    // =========================================================================

    public function testStreamControllerThrowsBadRequestOnMalformedReactionsAfter(): void
    {
        $recordService = $this->createMock(RecordService::class);
        $userRecordService = $this->createMock(UserRecordService::class);
        $searchParamsFetcher = $this->createMock(SearchParamsFetcher::class);
        $reactionStreamService = $this->createMock(ReactionStreamService::class);

        $searchParamsFetcher->method('fetch')->willReturn(SearchParams::create());
        $userRecordService->method('find')->willReturn(
            RecordCollection::createNoCount(new EntityCollection([], Note::ENTITY_TYPE), null)
        );
        $reactionStreamService->expects($this->never())->method('getReactionUpdates');

        $request = $this->createStreamListRequest('not-a-valid-date', 'note-1');

        $controller = new StreamController(
            $recordService,
            $userRecordService,
            $searchParamsFetcher,
            $reactionStreamService,
        );

        $this->expectException(BadRequest::class);

        $controller->getActionList($request);
    }

    public function testStreamControllerIgnoresMissingEmptyAndCommaOnlyNoteIds(): void
    {
        foreach ([null, '', ',,,'] as $rawNoteIds) {
            $recordService = $this->createMock(RecordService::class);
            $userRecordService = $this->createMock(UserRecordService::class);
            $searchParamsFetcher = $this->createMock(SearchParamsFetcher::class);
            $entityManager = $this->createMock(EntityManager::class);
            $user = $this->createUserMock('user-1');
            $config = $this->createMock(Config::class);
            $acl = $this->createMock(Acl::class);
            $metadata = $this->createMock(Metadata::class);
            $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

            $config->method('get')->willReturnCallback(
                static fn (string $key): mixed => match ($key) {
                    'streamReactionsCheckMaxSize' => 50,
                    'availableReactions' => ['Like'],
                    default => null,
                }
            );

            $entityManager->expects($this->never())->method('getQueryExecutor');

            $reactionStreamService = new ReactionStreamService(
                $entityManager,
                $userRecordService,
                $user,
                $config,
                $acl,
                $metadata,
                $selectBuilderFactory,
            );

            $searchParamsFetcher->method('fetch')->willReturn(SearchParams::create());
            $userRecordService->expects($this->once())->method('find')->willReturn(
                RecordCollection::createNoCount(new EntityCollection([], Note::ENTITY_TYPE), null)
            );

            $request = $this->createStreamListRequest('2026-12-11 10:00:00', $rawNoteIds);

            $controller = new StreamController(
                $recordService,
                $userRecordService,
                $searchParamsFetcher,
                $reactionStreamService,
            );

            $output = $controller->getActionList($request);

            $this->assertSame([], $output->updatedReactions);
        }
    }

    public function testStreamControllerFiltersEmptySegmentsBeforeDelegating(): void
    {
        $recordService = $this->createMock(RecordService::class);
        $userRecordService = $this->createMock(UserRecordService::class);
        $searchParamsFetcher = $this->createMock(SearchParamsFetcher::class);
        $entityManager = $this->createMock(EntityManager::class);
        $user = $this->createUserMock('user-1');
        $config = $this->createMock(Config::class);
        $acl = $this->createMock(Acl::class);
        $metadata = $this->createMock(Metadata::class);
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'streamReactionsCheckMaxSize' => 50,
                'availableReactions' => ['Like'],
                default => null,
            }
        );

        $this->configureAllowAllReactionFields($acl);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(false);

        $capturedQuery = null;
        $this->stubQueryExecutor($entityManager, $capturedQuery, []);

        $reactionStreamService = new ReactionStreamService(
            $entityManager,
            $userRecordService,
            $user,
            $config,
            $acl,
            $metadata,
            $selectBuilderFactory,
        );

        $searchParamsFetcher->method('fetch')->willReturn(SearchParams::create());
        $userRecordService->expects($this->once())->method('find')->willReturn(
            RecordCollection::createNoCount(new EntityCollection([], Note::ENTITY_TYPE), null)
        );

        $request = $this->createStreamListRequest('2026-12-11 10:00:00', ',note-1,,note-2,');

        $controller = new StreamController(
            $recordService,
            $userRecordService,
            $searchParamsFetcher,
            $reactionStreamService,
        );

        $output = $controller->getActionList($request);

        $this->assertSame([], $output->updatedReactions);
        $this->assertInstanceOf(Select::class, $capturedQuery);
        $where = $this->extractWhereRaw($capturedQuery);
        $this->assertSame(['note-1', 'note-2'], $where['parentId'] ?? null);
    }

    public function testStreamControllerRejectsExcessiveCommasEarly(): void
    {
        $recordService = $this->createMock(RecordService::class);
        $userRecordService = $this->createMock(UserRecordService::class);
        $searchParamsFetcher = $this->createMock(SearchParamsFetcher::class);
        $entityManager = $this->createMock(EntityManager::class);
        $user = $this->createUserMock('user-1');
        $config = $this->createMock(Config::class);
        $acl = $this->createMock(Acl::class);
        $metadata = $this->createMock(Metadata::class);
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'streamReactionsCheckMaxSize' => 5,
                'availableReactions' => ['Like'],
                default => null,
            }
        );

        $entityManager->expects($this->never())->method('getQueryExecutor');

        $reactionStreamService = new ReactionStreamService(
            $entityManager,
            $userRecordService,
            $user,
            $config,
            $acl,
            $metadata,
            $selectBuilderFactory,
        );

        $searchParamsFetcher->method('fetch')->willReturn(SearchParams::create());
        $userRecordService->expects($this->once())->method('find')->willReturn(
            RecordCollection::createNoCount(new EntityCollection([], Note::ENTITY_TYPE), null)
        );

        $request = $this->createStreamListRequest('2026-12-11 10:00:00', str_repeat(',', 10000));

        $controller = new StreamController(
            $recordService,
            $userRecordService,
            $searchParamsFetcher,
            $reactionStreamService,
        );

        $this->expectException(Forbidden::class);

        $controller->getActionList($request);
    }

    public function testStreamControllerEnforcesMaxCountBoundary(): void
    {
        // Exactly maxCount (3) IDs must succeed; maxCount + 1 (4) IDs must throw Forbidden.
        $makeController = function (?Query &$capturedQuery): StreamController {
            $recordService = $this->createMock(RecordService::class);
            $userRecordService = $this->createMock(UserRecordService::class);
            $searchParamsFetcher = $this->createMock(SearchParamsFetcher::class);
            $entityManager = $this->createMock(EntityManager::class);
            $user = $this->createUserMock('user-1');
            $config = $this->createMock(Config::class);
            $acl = $this->createMock(Acl::class);
            $metadata = $this->createMock(Metadata::class);
            $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

            $config->method('get')->willReturnCallback(
                static fn (string $key): mixed => match ($key) {
                    'streamReactionsCheckMaxSize' => 3,
                    'availableReactions' => ['Like'],
                    default => null,
                }
            );

            $this->configureAllowAllReactionFields($acl);
            $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(false);
            $this->stubQueryExecutor($entityManager, $capturedQuery, []);

            $reactionStreamService = new ReactionStreamService(
                $entityManager,
                $userRecordService,
                $user,
                $config,
                $acl,
                $metadata,
                $selectBuilderFactory,
            );

            $searchParamsFetcher->method('fetch')->willReturn(SearchParams::create());
            $userRecordService->expects($this->once())->method('find')->willReturn(
                RecordCollection::createNoCount(new EntityCollection([], Note::ENTITY_TYPE), null)
            );

            return new StreamController(
                $recordService,
                $userRecordService,
                $searchParamsFetcher,
                $reactionStreamService,
            );
        };

        $capturedOk = null;
        $controllerOk = $makeController($capturedOk);
        $output = $controllerOk->getActionList(
            $this->createStreamListRequest('2026-12-11 10:00:00', 'n1,n2,n3')
        );
        $this->assertSame([], $output->updatedReactions);
        $this->assertInstanceOf(Select::class, $capturedOk);
        $this->assertSame(['n1', 'n2', 'n3'], $this->extractWhereRaw($capturedOk)['parentId'] ?? null);

        $capturedOver = null;
        $controllerOver = $makeController($capturedOver);

        $this->expectException(Forbidden::class);
        $controllerOver->getActionList(
            $this->createStreamListRequest('2026-12-11 10:00:00', 'n1,n2,n3,n4')
        );
    }

    // =========================================================================
    // 2. ReactionStreamService: empty IDs, oracles, own-stream ACL, positive controls
    // =========================================================================

    public function testReactionStreamFiltersEmptyNoteIdsAndSkipsDbQuery(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $userRecordService = $this->createMock(UserRecordService::class);
        $user = $this->createUserMock('user-1');
        $config = $this->createMock(Config::class);
        $acl = $this->createMock(Acl::class);
        $metadata = $this->createMock(Metadata::class);
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $config->method('get')->willReturnMap([
            ['streamReactionsCheckMaxSize', null, 50],
            ['availableReactions', null, ['Like']],
        ]);

        $entityManager->expects($this->never())->method('getQueryExecutor');
        $userRecordService->expects($this->never())->method('find');

        $service = new ReactionStreamService(
            $entityManager,
            $userRecordService,
            $user,
            $config,
            $acl,
            $metadata,
            $selectBuilderFactory,
        );

        $result = $service->getReactionUpdates(DateTime::createNow(), ['', ''], 'user-1');

        $this->assertSame([], $result);
    }

    public function testReactionStreamPreventsOracleWhenNotePostFieldForbidden(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $userRecordService = $this->createMock(UserRecordService::class);
        $user = $this->createUserMock('user-1');
        $config = $this->createMock(Config::class);
        $acl = $this->createMock(Acl::class);
        $metadata = $this->createMock(Metadata::class);
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'streamReactionsCheckMaxSize' => 50,
                'availableReactions' => ['Like'],
                default => null,
            }
        );

        $acl->method('getScopeForbiddenAttributeList')->with(Note::ENTITY_TYPE)->willReturn([]);
        $acl->method('checkField')->willReturnMap([
            [Note::ENTITY_TYPE, Note::FIELD_POST, Table::ACTION_READ, false],
            [Note::ENTITY_TYPE, 'myReactions', Table::ACTION_READ, true],
            [Note::ENTITY_TYPE, 'reactionCounts', Table::ACTION_READ, true],
        ]);

        $entityManager->expects($this->never())->method('getQueryExecutor');
        $userRecordService->expects($this->never())->method('find');

        $service = new ReactionStreamService(
            $entityManager,
            $userRecordService,
            $user,
            $config,
            $acl,
            $metadata,
            $selectBuilderFactory,
        );

        $result = $service->getReactionUpdates(DateTime::createNow(), ['note-1'], 'user-1');

        $this->assertSame([], $result);
    }

    public function testReactionStreamPreventsOracleWhenReactionFieldsForbidden(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $userRecordService = $this->createMock(UserRecordService::class);
        $user = $this->createUserMock('user-1');
        $config = $this->createMock(Config::class);
        $acl = $this->createMock(Acl::class);
        $metadata = $this->createMock(Metadata::class);
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'streamReactionsCheckMaxSize' => 50,
                'availableReactions' => ['Like'],
                default => null,
            }
        );

        $acl->method('getScopeForbiddenAttributeList')
            ->with(Note::ENTITY_TYPE)
            ->willReturn(['myReactions', 'reactionCounts']);
        $acl->method('checkField')->willReturn(true);

        $entityManager->expects($this->never())->method('getQueryExecutor');
        $userRecordService->expects($this->never())->method('find');

        $service = new ReactionStreamService(
            $entityManager,
            $userRecordService,
            $user,
            $config,
            $acl,
            $metadata,
            $selectBuilderFactory,
        );

        $result = $service->getReactionUpdates(DateTime::createNow(), ['note-1'], 'user-1');

        $this->assertSame([], $result);
    }

    public function testReactionStreamFiltersByAvailableReactionsInQuery(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $userRecordService = $this->createMock(UserRecordService::class);
        $user = $this->createUserMock('user-1');
        $config = $this->createMock(Config::class);
        $acl = $this->createMock(Acl::class);
        $metadata = $this->createMock(Metadata::class);
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'streamReactionsCheckMaxSize' => 50,
                'availableReactions' => ['Like'],
                default => null,
            }
        );

        $this->configureAllowAllReactionFields($acl);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(false);

        $capturedQuery = null;
        $this->stubQueryExecutor($entityManager, $capturedQuery, []);
        $userRecordService->expects($this->never())->method('find');

        $service = new ReactionStreamService(
            $entityManager,
            $userRecordService,
            $user,
            $config,
            $acl,
            $metadata,
            $selectBuilderFactory,
        );

        $result = $service->getReactionUpdates(DateTime::createNow(), ['note-1'], 'user-1');

        $this->assertSame([], $result);
        $this->assertInstanceOf(Select::class, $capturedQuery);
        $where = $this->extractWhereRaw($capturedQuery);
        $this->assertSame(['Like'], $where['type'] ?? null);
    }

    public function testReactionStreamPortalUserRestrictsQueryToOwnUserId(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $userRecordService = $this->createMock(UserRecordService::class);
        $portalUser = $this->createUserMock('portal-user-1', isPortal: true);
        $config = $this->createMock(Config::class);
        $acl = $this->createMock(Acl::class);
        $metadata = $this->createMock(Metadata::class);
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'streamReactionsCheckMaxSize' => 50,
                'availableReactions' => ['Like'],
                default => null,
            }
        );

        $this->configureAllowAllReactionFields($acl);

        $capturedQuery = null;
        $this->stubQueryExecutor($entityManager, $capturedQuery, []);
        $userRecordService->expects($this->never())->method('find');

        $service = new ReactionStreamService(
            $entityManager,
            $userRecordService,
            $portalUser,
            $config,
            $acl,
            $metadata,
            $selectBuilderFactory,
        );

        $result = $service->getReactionUpdates(DateTime::createNow(), ['note-1'], 'portal-user-1');

        $this->assertSame([], $result);
        $this->assertInstanceOf(Select::class, $capturedQuery);
        $where = $this->extractWhereRaw($capturedQuery);
        $this->assertSame('portal-user-1', $where['userId'] ?? null);
    }

    public function testReactionStreamUserReadOwnRestrictsQueryToOwnUserId(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $userRecordService = $this->createMock(UserRecordService::class);
        $user = $this->createUserMock('user-1');
        $config = $this->createMock(Config::class);
        $acl = $this->createMock(Acl::class);
        $metadata = $this->createMock(Metadata::class);
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'streamReactionsCheckMaxSize' => 50,
                'availableReactions' => ['Like'],
                default => null,
            }
        );

        $this->configureAllowAllReactionFields($acl);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getLevel')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(Table::LEVEL_OWN);
        $acl->method('getPermissionLevel')->with(Permission::PORTAL)->willReturn(Table::LEVEL_NO);

        $capturedQuery = null;
        $this->stubQueryExecutor($entityManager, $capturedQuery, []);
        $userRecordService->expects($this->never())->method('find');

        $service = new ReactionStreamService(
            $entityManager,
            $userRecordService,
            $user,
            $config,
            $acl,
            $metadata,
            $selectBuilderFactory,
        );

        $result = $service->getReactionUpdates(DateTime::createNow(), ['note-1'], 'user-1');

        $this->assertSame([], $result);
        $this->assertInstanceOf(Select::class, $capturedQuery);
        $where = $this->extractWhereRaw($capturedQuery);
        $this->assertSame('user-1', $where['userId'] ?? null);
    }

    public function testReactionStreamPreventsOracleWhenOnlyInvisibleReactorReacted(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $userRecordService = $this->createMock(UserRecordService::class);
        $user = $this->createUserMock('user-1');
        $config = $this->createMock(Config::class);
        $acl = $this->createMock(Acl::class);
        $metadata = $this->createMock(Metadata::class);
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'streamReactionsCheckMaxSize' => 50,
                'availableReactions' => ['Like'],
                default => null,
            }
        );

        $this->configureAllowAllReactionFields($acl);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getLevel')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(Table::LEVEL_TEAM);

        $this->stubVisibleUserSelectBuilder($selectBuilderFactory, $user);

        // First query returns reaction by invisible user-outsider; visibility query returns no visible users.
        $this->stubQueryExecutorSequence($entityManager, [
            [['parentId' => 'note-1', 'userId' => 'user-outsider']],
            [],
        ]);

        $userRecordService->expects($this->never())->method('find');

        $service = new ReactionStreamService(
            $entityManager,
            $userRecordService,
            $user,
            $config,
            $acl,
            $metadata,
            $selectBuilderFactory,
        );

        $result = $service->getReactionUpdates(DateTime::createNow(), ['note-1'], 'user-1');

        $this->assertSame([], $result);
    }

    public function testStreamControllerAllowsEmptyCommaSegmentsWhenEffectiveNoteIdsWithinMaxCount(): void
    {
        $recordService = $this->createMock(RecordService::class);
        $userRecordService = $this->createMock(UserRecordService::class);
        $searchParamsFetcher = $this->createMock(SearchParamsFetcher::class);
        $entityManager = $this->createMock(EntityManager::class);
        $user = $this->createUserMock('user-1');
        $config = $this->createMock(Config::class);
        $acl = $this->createMock(Acl::class);
        $metadata = $this->createMock(Metadata::class);
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'streamReactionsCheckMaxSize' => 2,
                'availableReactions' => ['Like'],
                default => null,
            }
        );

        $this->configureAllowAllReactionFields($acl);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(false);

        $capturedQuery = null;
        $this->stubQueryExecutor($entityManager, $capturedQuery, []);

        $reactionStreamService = new ReactionStreamService(
            $entityManager,
            $userRecordService,
            $user,
            $config,
            $acl,
            $metadata,
            $selectBuilderFactory,
        );

        $searchParamsFetcher->method('fetch')->willReturn(SearchParams::create());
        $userRecordService->expects($this->once())->method('find')->willReturn(
            RecordCollection::createNoCount(new EntityCollection([], Note::ENTITY_TYPE), null)
        );

        // 2 effective unique IDs with empty comma segments must NOT trigger a false 403 Forbidden.
        $request = $this->createStreamListRequest('2026-12-11 10:00:00', 'id1,,id2,');

        $controller = new StreamController(
            $recordService,
            $userRecordService,
            $searchParamsFetcher,
            $reactionStreamService,
        );

        $output = $controller->getActionList($request);

        $this->assertSame([], $output->updatedReactions);
        $this->assertInstanceOf(Select::class, $capturedQuery);
        $where = $this->extractWhereRaw($capturedQuery);
        $this->assertSame(['id1', 'id2'], $where['parentId'] ?? null);
    }

    public function testReactionStreamBatchPreloadsParentAndRelatedEntitiesWithoutPerNoteGetEntityByIdNPlusOne(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $userRecordService = $this->createMock(UserRecordService::class);
        $user = $this->createUserMock('user-1');
        $config = $this->createMock(Config::class);
        $acl = $this->createMock(Acl::class);
        $metadata = $this->createMock(Metadata::class);
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'streamReactionsCheckMaxSize' => 50,
                'availableReactions' => ['Like'],
                default => null,
            }
        );

        $this->configureAllowAllReactionFields($acl);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getLevel')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(Table::LEVEL_ALL);

        $this->stubVisibleUserSelectBuilder($selectBuilderFactory, $user);
        $this->stubQueryExecutorSequence($entityManager, [
            [
                ['parentId' => 'n-1', 'userId' => 'user-2'],
                ['parentId' => 'n-2', 'userId' => 'user-2'],
                ['parentId' => 'n-3', 'userId' => 'user-2'],
            ],
            [['id' => 'user-2']],
        ]);

        $note1 = $this->createNoteEntity([
            'id' => 'n-1',
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => 'Case',
            'relatedId' => 'case-1',
            'isInternal' => false,
            'myReactions' => ['Like'],
            'reactionCounts' => ['Like' => 1],
        ]);
        $note2 = $this->createNoteEntity([
            'id' => 'n-2',
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'acc-2',
            'relatedType' => 'Case',
            'relatedId' => 'case-2',
            'isInternal' => false,
            'myReactions' => [],
            'reactionCounts' => ['Like' => 2],
        ]);
        $note3 = $this->createNoteEntity([
            'id' => 'n-3',
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'acc-missing',
            'isInternal' => false,
            'myReactions' => [],
            'reactionCounts' => ['Like' => 1],
        ]);

        $userRecordService->expects($this->once())
            ->method('find')
            ->willReturn(RecordCollection::createNoCount(new EntityCollection([$note1, $note2, $note3], Note::ENTITY_TYPE), null));

        $acc1 = $this->createGenericEntity('Account', 'acc-1', 'Account 1');
        $acc2 = $this->createGenericEntity('Account', 'acc-2', 'Account 2');
        $case1 = $this->createGenericEntity('Case', 'case-1', 'Case 1');
        $case2 = $this->createGenericEntity('Case', 'case-2', 'Case 2');

        $batchFindCalls = ['Account' => 0, 'Case' => 0];

        $makeRdbRepo = function (string $scope, array $entities) use (&$batchFindCalls): RDBRepository {
            /** @var RDBRepository<Entity>&MockObject $repo */
            $repo = $this->createMock(RDBRepository::class);
            $repo->method('where')->willReturnCallback(
                function (array $where) use ($scope, $entities, &$batchFindCalls): RDBSelectBuilder {
                    $ids = is_array($where[Attribute::ID] ?? null) ? array_map('strval', $where[Attribute::ID]) : [];
                    /** @var RDBSelectBuilder<Entity>&MockObject $builder */
                    $builder = $this->createMock(RDBSelectBuilder::class);
                    $builder->method('find')->willReturnCallback(
                        static function () use ($scope, $entities, $ids, &$batchFindCalls): EntityCollection {
                            $batchFindCalls[$scope]++;
                            $matched = [];

                            foreach ($entities as $e) {
                                if (in_array($e->getId(), $ids, true)) {
                                    $matched[] = $e;
                                }
                            }

                            return new EntityCollection($matched, $scope);
                        }
                    );

                    return $builder;
                }
            );

            return $repo;
        };

        $accountRepo = $makeRdbRepo('Account', [$acc1, $acc2]);
        $caseRepo = $makeRdbRepo('Case', [$case1, $case2]);

        $metadata->method('get')->willReturnCallback(
            static fn (mixed $key): mixed => $key === ['scopes', 'Account', 'stream'] ? true : null
        );
        $entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $scope): bool => in_array($scope, ['Account', 'Case'], true)
        );
        $entityManager->method('getRepository')->willReturnCallback(
            static fn (string $scope): RDBRepository => match ($scope) {
                'Account' => $accountRepo,
                'Case' => $caseRepo,
                default => throw new \RuntimeException("Unexpected scope: $scope"),
            }
        );
        // Must NEVER perform per-note single-row getEntityById() lookups for RDB entities!
        $entityManager->expects($this->never())->method('getEntityById');

        $acl->method('tryCheck')->willReturnCallback(
            static function (mixed $subject, ?string $action = null) use ($case2): bool {
                if ($subject === $case2) {
                    return false;
                }

                return $action === Table::ACTION_READ || $action === Table::ACTION_STREAM;
            }
        );

        $service = new ReactionStreamService(
            $entityManager,
            $userRecordService,
            $user,
            $config,
            $acl,
            $metadata,
            $selectBuilderFactory,
        );

        $result = $service->getReactionUpdates(DateTime::createNow(), ['n-1', 'n-2', 'n-3'], 'user-1');

        // 1 batched query per entity type (not 5 single-row getEntityById queries).
        $this->assertSame(1, $batchFindCalls['Account']);
        $this->assertSame(1, $batchFindCalls['Case']);
        // Only n-1 survives (n-2 has denied related Case case-2; n-3 has missing parent acc-missing).
        $this->assertCount(1, $result);
        $this->assertSame('n-1', $result[0]->id);
    }

    public function testReactionStreamServiceFiltersEmptyAndDuplicateNoteIdsBeforeEnforcingMaxCountAndCapsRawArray(): void
    {
        // 1. Direct service call with maxCount=2 and ['id1', '', 'id1', 'id2', ''] (5 raw, 2 unique non-empty) must succeed.
        $entityManager = $this->createMock(EntityManager::class);
        $userRecordService = $this->createMock(UserRecordService::class);
        $user = $this->createUserMock('user-1');
        $config = $this->createMock(Config::class);
        $acl = $this->createMock(Acl::class);
        $metadata = $this->createMock(Metadata::class);
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'streamReactionsCheckMaxSize' => 2,
                'availableReactions' => ['Like'],
                default => null,
            }
        );

        $this->configureAllowAllReactionFields($acl);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(false);

        $capturedQuery = null;
        $this->stubQueryExecutor($entityManager, $capturedQuery, []);
        $userRecordService->expects($this->never())->method('find');

        $service = new ReactionStreamService(
            $entityManager,
            $userRecordService,
            $user,
            $config,
            $acl,
            $metadata,
            $selectBuilderFactory,
        );

        $result = $service->getReactionUpdates(
            DateTime::createNow(),
            ['id1', '', 'id1', 'id2', ''],
            'user-1',
        );

        $this->assertSame([], $result);
        $this->assertInstanceOf(Select::class, $capturedQuery);
        $where = $this->extractWhereRaw($capturedQuery);
        $this->assertSame(['id1', 'id2'], $where['parentId'] ?? null);

        // 2. maxCount=0 with only empty strings must return [] without throwing Forbidden.
        $configZero = $this->createMock(Config::class);
        $configZero->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'streamReactionsCheckMaxSize' => 0,
                'availableReactions' => ['Like'],
                default => null,
            }
        );

        $entityManagerZero = $this->createMock(EntityManager::class);
        $entityManagerZero->expects($this->never())->method('getQueryExecutor');

        $serviceZero = new ReactionStreamService(
            $entityManagerZero,
            $this->createMock(UserRecordService::class),
            $user,
            $configZero,
            $this->createMock(Acl::class),
            $metadata,
            $selectBuilderFactory,
        );

        $this->assertSame([], $serviceZero->getReactionUpdates(DateTime::createNow(), ['', ''], 'user-1'));

        // 3. Unique non-empty count exceeding maxCount must still throw Forbidden.
        try {
            $service->getReactionUpdates(DateTime::createNow(), ['id1', 'id2', 'id3'], 'user-1');
            $this->fail('Expected Forbidden when deduplicated note IDs exceed maxCount.');
        } catch (Forbidden) {
            $this->addToAssertionCount(1);
        }

        // 4. Excessive raw array length (> max(1000, $maxCount * 10)) must throw Forbidden even if all empty.
        $this->expectException(Forbidden::class);
        $service->getReactionUpdates(DateTime::createNow(), array_fill(0, 1001, ''), 'user-1');
    }

    public function testReactionStreamReusesPreloadedScopeAclCacheAndNegativeCachesNonRdbRepositories(): void
    {
        // Part A: Multiple distinct parents/related entities of the same scope must reuse preloaded scope ACL cache.
        $entityManager = $this->createMock(EntityManager::class);
        $userRecordService = $this->createMock(UserRecordService::class);
        $user = $this->createUserMock('user-1');
        $config = $this->createMock(Config::class);
        $acl = $this->createMock(Acl::class);
        $metadata = $this->createMock(Metadata::class);
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'streamReactionsCheckMaxSize' => 50,
                'availableReactions' => ['Like'],
                default => null,
            }
        );

        $this->configureAllowAllReactionFields($acl);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getLevel')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(Table::LEVEL_ALL);

        $this->stubVisibleUserSelectBuilder($selectBuilderFactory, $user);
        $this->stubQueryExecutorSequence($entityManager, [
            [
                ['parentId' => 'n-1', 'userId' => 'user-2'],
                ['parentId' => 'n-2', 'userId' => 'user-2'],
                ['parentId' => 'n-3', 'userId' => 'user-2'],
            ],
            [['id' => 'user-2']],
        ]);

        $note1 = $this->createNoteEntity([
            'id' => 'n-1',
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => 'Case',
            'relatedId' => 'case-1',
            'isInternal' => false,
            'myReactions' => ['Like'],
            'reactionCounts' => ['Like' => 1],
        ]);
        $note2 = $this->createNoteEntity([
            'id' => 'n-2',
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'acc-2',
            'relatedType' => 'Case',
            'relatedId' => 'case-2',
            'isInternal' => false,
            'myReactions' => [],
            'reactionCounts' => ['Like' => 1],
        ]);
        $note3 = $this->createNoteEntity([
            'id' => 'n-3',
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'acc-3',
            'relatedType' => 'Case',
            'relatedId' => 'case-3',
            'isInternal' => false,
            'myReactions' => [],
            'reactionCounts' => ['Like' => 1],
        ]);

        $userRecordService->expects($this->once())
            ->method('find')
            ->willReturn(RecordCollection::createNoCount(new EntityCollection([$note1, $note2, $note3], Note::ENTITY_TYPE), null));

        $acc1 = $this->createGenericEntity('Account', 'acc-1', 'Account 1');
        $acc2 = $this->createGenericEntity('Account', 'acc-2', 'Account 2');
        $acc3 = $this->createGenericEntity('Account', 'acc-3', 'Account 3');
        $case1 = $this->createGenericEntity('Case', 'case-1', 'Case 1');
        $case2 = $this->createGenericEntity('Case', 'case-2', 'Case 2');
        $case3 = $this->createGenericEntity('Case', 'case-3', 'Case 3');

        $accountRepo = $this->createSimpleRdbRepositoryMock('Account', [$acc1, $acc2, $acc3]);
        $caseRepo = $this->createSimpleRdbRepositoryMock('Case', [$case1, $case2, $case3]);

        $metaCalls = 0;
        $metadata->method('get')->willReturnCallback(
            static function (mixed $key) use (&$metaCalls): mixed {
                if ($key === ['scopes', 'Account', 'stream']) {
                    $metaCalls++;

                    return true;
                }

                return null;
            }
        );

        $hasRepoCalls = ['Account' => 0, 'Case' => 0];
        $entityManager->method('hasRepository')->willReturnCallback(
            static function (string $scope) use (&$hasRepoCalls): bool {
                if (isset($hasRepoCalls[$scope])) {
                    $hasRepoCalls[$scope]++;

                    return true;
                }

                return false;
            }
        );
        $entityManager->method('getRepository')->willReturnCallback(
            static fn (string $scope): RDBRepository => match ($scope) {
                'Account' => $accountRepo,
                'Case' => $caseRepo,
                default => throw new \RuntimeException("Unexpected scope: $scope"),
            }
        );
        $entityManager->expects($this->never())->method('getEntityById');

        $scopeTryCheckCalls = [
            'Account:read' => 0,
            'Account:stream' => 0,
            'Case:read' => 0,
        ];
        $acl->method('tryCheck')->willReturnCallback(
            static function (mixed $subject, ?string $action = null) use (&$scopeTryCheckCalls): bool {
                if (is_string($subject) && is_string($action)) {
                    $key = $subject . ':' . $action;

                    if (isset($scopeTryCheckCalls[$key])) {
                        $scopeTryCheckCalls[$key]++;
                    }
                }

                return true;
            }
        );

        $service = new ReactionStreamService(
            $entityManager,
            $userRecordService,
            $user,
            $config,
            $acl,
            $metadata,
            $selectBuilderFactory,
        );

        $result = $service->getReactionUpdates(DateTime::createNow(), ['n-1', 'n-2', 'n-3'], 'user-1');

        $this->assertCount(3, $result);
        $this->assertSame(1, $metaCalls, 'Parent stream metadata check must be reused from preload cache.');
        $this->assertSame(1, $hasRepoCalls['Account'], 'Account hasRepository check must be reused from preload cache.');
        $this->assertSame(1, $hasRepoCalls['Case'], 'Case hasRepository check must be reused from preload cache.');
        $this->assertSame(1, $scopeTryCheckCalls['Account:read'], 'Account scope read ACL must be reused from preload cache.');
        $this->assertSame(1, $scopeTryCheckCalls['Account:stream'], 'Account scope stream ACL must be reused from preload cache.');
        $this->assertSame(1, $scopeTryCheckCalls['Case:read'], 'Case scope read ACL must be reused from preload cache.');
    }

    public function testReactionStreamNegativeCachesNonRdbRepositoriesWithoutGetEntityByIdFallback(): void
    {
        $user = $this->createUserMock('user-1');
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'streamReactionsCheckMaxSize' => 50,
                'availableReactions' => ['Like'],
                default => null,
            }
        );

        $entityManagerNonRdb = $this->createMock(EntityManager::class);
        $userRecordServiceNonRdb = $this->createMock(UserRecordService::class);
        $aclNonRdb = $this->createMock(Acl::class);
        $metadataNonRdb = $this->createMock(Metadata::class);
        $selectBuilderFactoryNonRdb = $this->createMock(SelectBuilderFactory::class);

        $this->configureAllowAllReactionFields($aclNonRdb);
        $aclNonRdb->method('checkAdmin')->willReturn(false);
        $aclNonRdb->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $aclNonRdb->method('getLevel')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(Table::LEVEL_ALL);
        $aclNonRdb->method('tryCheck')->willReturn(true);

        $this->stubVisibleUserSelectBuilder($selectBuilderFactoryNonRdb, $user);
        $this->stubQueryExecutorSequence($entityManagerNonRdb, [
            [
                ['parentId' => 'nr-1', 'userId' => 'user-2'],
                ['parentId' => 'nr-2', 'userId' => 'user-2'],
            ],
            [['id' => 'user-2']],
        ]);

        $nonRdbNote1 = $this->createNoteEntity([
            'id' => 'nr-1',
            'type' => Note::TYPE_POST,
            'parentType' => 'CustomNonRdb',
            'parentId' => 'x-1',
            'isInternal' => false,
            'myReactions' => ['Like'],
            'reactionCounts' => ['Like' => 1],
        ]);
        $nonRdbNote2 = $this->createNoteEntity([
            'id' => 'nr-2',
            'type' => Note::TYPE_POST,
            'parentType' => 'CustomNonRdb',
            'parentId' => 'x-2',
            'isInternal' => false,
            'myReactions' => ['Like'],
            'reactionCounts' => ['Like' => 1],
        ]);

        $userRecordServiceNonRdb->expects($this->once())
            ->method('find')
            ->willReturn(RecordCollection::createNoCount(
                new EntityCollection([$nonRdbNote1, $nonRdbNote2], Note::ENTITY_TYPE),
                null,
            ));

        $metadataNonRdb->method('get')->willReturnCallback(
            static fn (mixed $key): mixed => $key === ['scopes', 'CustomNonRdb', 'stream'] ? true : null
        );
        $entityManagerNonRdb->method('hasRepository')->with('CustomNonRdb')->willReturn(true);
        $entityManagerNonRdb->method('getRepository')
            ->with('CustomNonRdb')
            ->willReturn($this->createMock(Repository::class));
        $entityManagerNonRdb->expects($this->never())->method('getEntityById');

        $serviceNonRdb = new ReactionStreamService(
            $entityManagerNonRdb,
            $userRecordServiceNonRdb,
            $user,
            $config,
            $aclNonRdb,
            $metadataNonRdb,
            $selectBuilderFactoryNonRdb,
        );

        $nonRdbResult = $serviceNonRdb->getReactionUpdates(DateTime::createNow(), ['nr-1', 'nr-2'], 'user-1');

        $this->assertSame([], $nonRdbResult);
    }

    public function testReactionStreamFiltersOwnStreamNoteWhenParentPermissionRevokedOrInternalForPortal(): void
    {
        // Case A: Own stream regular user with stale subscription where parent read is now denied.
        $entityManager = $this->createMock(EntityManager::class);
        $userRecordService = $this->createMock(UserRecordService::class);
        $user = $this->createUserMock('user-1');
        $config = $this->createMock(Config::class);
        $acl = $this->createMock(Acl::class);
        $metadata = $this->createMock(Metadata::class);
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'streamReactionsCheckMaxSize' => 50,
                'availableReactions' => ['Like'],
                default => null,
            }
        );

        $this->configureAllowAllReactionFields($acl);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getLevel')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(Table::LEVEL_ALL);

        $this->stubVisibleUserSelectBuilder($selectBuilderFactory, $user);
        $this->stubQueryExecutorSequence($entityManager, [
            [['parentId' => 'note-revoked', 'userId' => 'user-2']],
            [['id' => 'user-2']],
        ]);

        $note = $this->createNoteEntity([
            'id' => 'note-revoked',
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'isInternal' => false,
            'myReactions' => [],
            'reactionCounts' => ['Like' => 1],
        ]);

        $userRecordService->expects($this->once())
            ->method('find')
            ->willReturn(RecordCollection::createNoCount(new EntityCollection([$note], Note::ENTITY_TYPE), null));

        $parent = $this->createGenericEntity('Account', 'acc-1', 'Secret Account');

        $metadata->method('get')->with(['scopes', 'Account', 'stream'])->willReturn(true);
        $entityManager->method('hasRepository')->with('Account')->willReturn(true);
        $entityManager->method('getRepository')
            ->with('Account')
            ->willReturn($this->createSimpleRdbRepositoryMock('Account', [$parent]));
        $entityManager->expects($this->never())->method('getEntityById');

        $acl->method('tryCheck')->willReturnCallback(
            static function (mixed $subject, ?string $action = null) use ($parent): bool {
                if ($subject === Note::ENTITY_TYPE && $action === Table::ACTION_READ) {
                    return true;
                }

                if ($subject === 'Account' && ($action === Table::ACTION_READ || $action === Table::ACTION_STREAM)) {
                    return true;
                }

                // Parent entity read is revoked even if stream was previously held!
                if ($subject === $parent && $action === Table::ACTION_READ) {
                    return false;
                }

                if ($subject === $parent && $action === Table::ACTION_STREAM) {
                    return true;
                }

                return false;
            }
        );

        $service = new ReactionStreamService(
            $entityManager,
            $userRecordService,
            $user,
            $config,
            $acl,
            $metadata,
            $selectBuilderFactory,
        );

        $result = $service->getReactionUpdates(DateTime::createNow(), ['note-revoked'], 'user-1');

        $this->assertSame([], $result);

        // Case B: Portal user own stream with isInternal=true note must be excluded.
        $entityManagerB = $this->createMock(EntityManager::class);
        $userRecordServiceB = $this->createMock(UserRecordService::class);
        $portalUser = $this->createUserMock('portal-1', isPortal: true);
        $aclB = $this->createMock(Acl::class);
        $metadataB = $this->createMock(Metadata::class);
        $selectBuilderFactoryB = $this->createMock(SelectBuilderFactory::class);

        $this->configureAllowAllReactionFields($aclB);
        $aclB->method('checkAdmin')->willReturn(false);

        $capturedQueryB = null;
        $this->stubQueryExecutor($entityManagerB, $capturedQueryB, [['parentId' => 'note-internal']]);

        $internalNote = $this->createNoteEntity([
            'id' => 'note-internal',
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentId' => 'case-1',
            'isInternal' => true,
            'myReactions' => ['Like'],
            'reactionCounts' => ['Like' => 1],
        ]);

        $userRecordServiceB->expects($this->once())
            ->method('find')
            ->willReturn(RecordCollection::createNoCount(new EntityCollection([$internalNote], Note::ENTITY_TYPE), null));

        $serviceB = new ReactionStreamService(
            $entityManagerB,
            $userRecordServiceB,
            $portalUser,
            $config,
            $aclB,
            $metadataB,
            $selectBuilderFactoryB,
        );

        $resultB = $serviceB->getReactionUpdates(DateTime::createNow(), ['note-internal'], 'portal-1');

        $this->assertSame([], $resultB);
    }

    public function testReactionStreamLegitimateUpdateAndConcurrentUnReactSyncAndNumericStringIds(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $userRecordService = $this->createMock(UserRecordService::class);
        $user = $this->createUserMock('00100');
        $config = $this->createMock(Config::class);
        $acl = $this->createMock(Acl::class);
        $metadata = $this->createMock(Metadata::class);
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'streamReactionsCheckMaxSize' => 50,
                'availableReactions' => ['Like'],
                default => null,
            }
        );

        $this->configureAllowAllReactionFields($acl);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getLevel')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(Table::LEVEL_TEAM);

        $this->stubVisibleUserSelectBuilder($selectBuilderFactory, $user);

        // Numeric string note IDs and reactor IDs to verify no int coercion via array_keys.
        $this->stubQueryExecutorSequence($entityManager, [
            [
                ['parentId' => '00123', 'userId' => '00456'],
                ['parentId' => '00124', 'userId' => '00456'],
            ],
            [['id' => '00456']],
        ]);

        $noteWithCount = $this->createNoteEntity([
            'id' => '00123',
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'isInternal' => false,
            'myReactions' => [],
            'reactionCounts' => ['Like' => 1],
        ]);

        // Note where visible user concurrently un-reacted so counts returned to [] (must still sync!).
        $noteUnReactedToZero = $this->createNoteEntity([
            'id' => '00124',
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'isInternal' => false,
            'myReactions' => [],
            'reactionCounts' => [],
        ]);

        $userRecordService->expects($this->once())
            ->method('find')
            ->willReturn(RecordCollection::createNoCount(
                new EntityCollection([$noteWithCount, $noteUnReactedToZero], Note::ENTITY_TYPE),
                null
            ));

        $parent = $this->createGenericEntity('Account', 'acc-1', 'Public Account');
        $metadata->method('get')->with(['scopes', 'Account', 'stream'])->willReturn(true);
        $entityManager->method('hasRepository')->with('Account')->willReturn(true);
        $entityManager->method('getRepository')
            ->with('Account')
            ->willReturn($this->createSimpleRdbRepositoryMock('Account', [$parent]));
        $entityManager->expects($this->never())->method('getEntityById');
        $acl->method('tryCheck')->willReturn(true);

        $service = new ReactionStreamService(
            $entityManager,
            $userRecordService,
            $user,
            $config,
            $acl,
            $metadata,
            $selectBuilderFactory,
        );

        $result = $service->getReactionUpdates(DateTime::createNow(), ['00123', '00124'], '00100');

        $this->assertCount(2, $result);
        $this->assertSame('00123', $result[0]->id);
        $this->assertSame([], $result[0]->myReactions);
        $this->assertEquals((object) ['Like' => 1], $result[0]->reactionCounts);

        $this->assertSame('00124', $result[1]->id);
        $this->assertSame([], $result[1]->myReactions);
        $this->assertEquals((object) [], $result[1]->reactionCounts);
    }

    public function testReactionStreamOmitsReactionCountsWhenOnlyMyReactionsReadable(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $userRecordService = $this->createMock(UserRecordService::class);
        $user = $this->createUserMock('user-1');
        $config = $this->createMock(Config::class);
        $acl = $this->createMock(Acl::class);
        $metadata = $this->createMock(Metadata::class);
        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'streamReactionsCheckMaxSize' => 50,
                'availableReactions' => ['Like'],
                default => null,
            }
        );

        $acl->method('getScopeForbiddenAttributeList')->with(Note::ENTITY_TYPE)->willReturn(['reactionCounts']);
        $acl->method('checkField')->willReturnMap([
            [Note::ENTITY_TYPE, Note::FIELD_POST, Table::ACTION_READ, true],
            [Note::ENTITY_TYPE, 'myReactions', Table::ACTION_READ, true],
            [Note::ENTITY_TYPE, 'reactionCounts', Table::ACTION_READ, false],
        ]);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);

        $capturedQuery = null;
        $this->stubQueryExecutor($entityManager, $capturedQuery, [['parentId' => 'note-1']]);

        $note = $this->createNoteEntity([
            'id' => 'note-1',
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_ALL,
            'myReactions' => ['Like'],
        ]);

        $userRecordService->expects($this->once())
            ->method('find')
            ->willReturn(RecordCollection::createNoCount(new EntityCollection([$note], Note::ENTITY_TYPE), null));

        $service = new ReactionStreamService(
            $entityManager,
            $userRecordService,
            $user,
            $config,
            $acl,
            $metadata,
            $selectBuilderFactory,
        );

        $result = $service->getReactionUpdates(DateTime::createNow(), ['note-1'], 'user-1');

        $this->assertInstanceOf(Select::class, $capturedQuery);
        $where = $this->extractWhereRaw($capturedQuery);
        $this->assertSame('user-1', $where['userId'] ?? null);

        $this->assertCount(1, $result);
        $this->assertSame('note-1', $result[0]->id);
        $this->assertSame(['Like'], $result[0]->myReactions);
        $this->assertFalse(property_exists($result[0], 'reactionCounts'));
    }

    // =========================================================================
    // 3. PostMyReactions / DeleteMyReactions / MyReactionsService
    // =========================================================================

    public function testPostAndDeleteMyReactionsThrowBadRequestOnEmptyIdOrType(): void
    {
        foreach ([['', 'Like'], ['note-1', ''], [null, 'Like'], ['note-1', null]] as [$id, $type]) {
            $entityProvider = $this->createMock(EntityProvider::class);
            $myReactionsService = $this->createMock(MyReactionsService::class);
            $entityProvider->expects($this->never())->method('getByClass');
            $myReactionsService->expects($this->never())->method('react');
            $myReactionsService->expects($this->never())->method('unReact');

            $request = $this->createRouteRequest($id, $type);

            $postAction = new PostMyReactions($entityProvider, $myReactionsService);

            try {
                $postAction->process($request);
                $this->fail('PostMyReactions should throw BadRequest for empty/null route params.');
            } catch (BadRequest) {
                // Expected.
            }

            $deleteAction = new DeleteMyReactions($entityProvider, $myReactionsService);

            try {
                $deleteAction->process($request);
                $this->fail('DeleteMyReactions should throw BadRequest for empty/null route params.');
            } catch (BadRequest) {
                // Expected.
            }
        }

        $this->addToAssertionCount(1);
    }

    public function testMyReactionsServiceDeniesReactAndUnReactWhenNoteReadDenied(): void
    {
        [$service, $entityManager, $acl, $metadata, $webSocket, $notificationService] =
            $this->createMyReactionsServiceFixture();

        $acl->method('checkEntityRead')->willReturn(false);
        $entityManager->expects($this->never())->method('getTransactionManager');
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $webSocket->expects($this->never())->method('submit');
        $notificationService->expects($this->never())->method('notifyNote');

        $note = $this->createNoteEntity(['id' => 'note-1', 'type' => Note::TYPE_POST]);

        try {
            $service->react($note, 'Like');
            $this->fail('react() must throw Forbidden when Note read is denied.');
        } catch (Forbidden) {
            // Expected.
        }

        try {
            $service->unReact($note, 'Like');
            $this->fail('unReact() must throw Forbidden when Note read is denied.');
        } catch (Forbidden) {
            // Expected.
        }

        $this->addToAssertionCount(1);
    }

    public function testMyReactionsServiceDeniesPortalUserOnInternalNote(): void
    {
        [$service, $entityManager, $acl, $metadata, $webSocket, $notificationService] =
            $this->createMyReactionsServiceFixture(isPortal: true);

        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $entityManager->expects($this->never())->method('getTransactionManager');
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $webSocket->expects($this->never())->method('submit');
        $notificationService->expects($this->never())->method('notifyNote');

        $note = $this->createNoteEntity([
            'id' => 'note-internal',
            'type' => Note::TYPE_POST,
            'isInternal' => true,
        ]);

        try {
            $service->react($note, 'Like');
            $this->fail('Portal user react() on internal note must throw Forbidden.');
        } catch (Forbidden) {
            // Expected.
        }

        try {
            $service->unReact($note, 'Like');
            $this->fail('Portal user unReact() on internal note must throw Forbidden.');
        } catch (Forbidden) {
            // Expected.
        }

        $this->addToAssertionCount(1);
    }

    public function testMyReactionsServiceDeniesWhenParentReadOrStreamOrMetadataStreamDenied(): void
    {
        $scenarios = [
            'metadata stream disabled' => ['streamMeta' => false, 'parentRead' => true, 'parentStream' => true],
            'parent read denied' => ['streamMeta' => true, 'parentRead' => false, 'parentStream' => true],
            'parent stream denied' => ['streamMeta' => true, 'parentRead' => true, 'parentStream' => false],
        ];

        foreach ($scenarios as $label => $cfg) {
            [$service, $entityManager, $acl, $metadata, $webSocket, $notificationService] =
                $this->createMyReactionsServiceFixture();

            $parent = $this->createGenericEntity('Account', 'acc-1', 'Secret Account');

            $acl->method('checkEntityRead')->willReturn(true);
            $acl->method('getScopeForbiddenAttributeList')->with(Note::ENTITY_TYPE)->willReturn([]);
            $acl->method('checkField')->with(Note::ENTITY_TYPE, Note::FIELD_POST)->willReturn(true);

            $metadata->method('get')->with(['scopes', 'Account', 'stream'])->willReturn($cfg['streamMeta']);
            $entityManager->method('hasRepository')->with('Account')->willReturn(true);
            $entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($parent);

            $acl->method('tryCheck')->willReturnCallback(
                static function (mixed $subject, ?string $action = null) use ($parent, $cfg): bool {
                    if ($subject === $parent && $action === Table::ACTION_READ) {
                        return $cfg['parentRead'];
                    }

                    if ($subject === $parent && $action === Table::ACTION_STREAM) {
                        return $cfg['parentStream'];
                    }

                    return false;
                }
            );

            $entityManager->expects($this->never())->method('getTransactionManager');
            $entityManager->expects($this->never())->method('getRDBRepositoryByClass');
            $webSocket->expects($this->never())->method('submit');
            $notificationService->expects($this->never())->method('notifyNote');

            $note = $this->createNoteEntity([
                'id' => 'note-1',
                'type' => Note::TYPE_POST,
                'parentType' => 'Account',
                'parentId' => 'acc-1',
            ]);

            try {
                $service->react($note, 'Like');
                $this->fail("react() must throw Forbidden when {$label}.");
            } catch (Forbidden) {
                // Expected.
            }

            try {
                $service->unReact($note, 'Like');
                $this->fail("unReact() must throw Forbidden when {$label}.");
            } catch (Forbidden) {
                // Expected.
            }
        }

        $this->addToAssertionCount(1);
    }

    public function testMyReactionsServiceDeniesWhenNotePostFieldForbidden(): void
    {
        [$service, $entityManager, $acl, $metadata, $webSocket, $notificationService] =
            $this->createMyReactionsServiceFixture();

        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->with(Note::ENTITY_TYPE)->willReturn([Note::FIELD_POST]);
        $acl->method('checkField')->willReturn(true);

        $entityManager->expects($this->never())->method('getTransactionManager');
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $webSocket->expects($this->never())->method('submit');
        $notificationService->expects($this->never())->method('notifyNote');

        $note = $this->createNoteEntity([
            'id' => 'note-1',
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_ALL,
        ]);

        try {
            $service->react($note, 'Like');
            $this->fail('react() must throw Forbidden when Note.post field is forbidden.');
        } catch (Forbidden) {
            // Expected.
        }

        try {
            $service->unReact($note, 'Like');
            $this->fail('unReact() must throw Forbidden when Note.post field is forbidden.');
        } catch (Forbidden) {
            // Expected.
        }

        $this->addToAssertionCount(1);
    }

    public function testMyReactionsServiceAllowsLegitimateStandaloneGlobalPostAndParentPost(): void
    {
        // Standalone global post (no parent) must NOT be falsely rejected.
        [$service, $entityManager, $acl, $metadata, $webSocket, $notificationService] =
            $this->createMyReactionsServiceFixture();

        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->with(Note::ENTITY_TYPE)->willReturn([]);
        $acl->method('checkField')->with(Note::ENTITY_TYPE, Note::FIELD_POST)->willReturn(true);

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->method('isStarted')->willReturn(false);
        $transactionManager->expects($this->once())->method('run')->willReturnCallback(
            static fn (callable $callback): mixed => $callback()
        );
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);

        /** @var RDBSelectBuilder<User>&MockObject $userSelectBuilder */
        $userSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $userSelectBuilder->method('select')->willReturnSelf();
        $userSelectBuilder->method('where')->willReturnSelf();
        $userSelectBuilder->method('forUpdate')->willReturnSelf();
        $userSelectBuilder->method('findOne')->willReturn(null);
        /** @var RDBRepository<User>&MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('select')->willReturn($userSelectBuilder);
        $userRepo->method('where')->willReturn($userSelectBuilder);

        $existingReaction = $this->createMock(UserReaction::class);
        $newReaction = $this->createMock(UserReaction::class);
        $newReaction->method('setParent')->willReturnSelf();
        $newReaction->method('setUser')->willReturnSelf();
        $newReaction->method('setType')->willReturnSelf();

        /** @var RDBSelectBuilder<UserReaction>&MockObject $selectBuilder */
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->method('forUpdate')->willReturnSelf();
        $selectBuilder->method('where')->willReturnSelf();
        $selectBuilder->method('order')->willReturnSelf();
        $selectBuilder->method('find')->willReturn(new EntityCollection([], UserReaction::ENTITY_TYPE));

        /** @var RDBRepository<UserReaction>&MockObject $reactionRepo */
        $reactionRepo = $this->createMock(RDBRepository::class);
        $reactionRepo->method('select')->willReturn($selectBuilder);
        $reactionRepo->method('forUpdate')->willReturn($selectBuilder);
        $reactionRepo->method('where')->willReturn($selectBuilder);
        $reactionRepo->method('getNew')->willReturn($newReaction);

        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturn(new PDOStatement());
        $entityManager->method('getQueryExecutor')->willReturn($executor);
        $entityManager->expects($this->once())->method('saveEntity')->with($newReaction);

        $entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [UserReaction::class, $reactionRepo],
        ]);

        $webSocket->expects($this->atLeastOnce())->method('submit');
        $notificationService->expects($this->once())->method('notifyNote');

        $standaloneNote = $this->createNoteEntity([
            'id' => 'note-global',
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_ALL,
            'isGlobal' => true,
        ]);

        $service->react($standaloneNote, 'Like');

        // Also test unReact on parent-attached post when all permissions hold.
        [$service2, $entityManager2, $acl2, $metadata2, $webSocket2, $notificationService2] =
            $this->createMyReactionsServiceFixture();

        $parent = $this->createGenericEntity('Account', 'acc-1', 'Allowed Account');
        $acl2->method('checkEntityRead')->willReturn(true);
        $acl2->method('getScopeForbiddenAttributeList')->with(Note::ENTITY_TYPE)->willReturn([]);
        $acl2->method('checkField')->with(Note::ENTITY_TYPE, Note::FIELD_POST)->willReturn(true);
        $metadata2->method('get')->with(['scopes', 'Account', 'stream'])->willReturn(true);
        $entityManager2->method('hasRepository')->with('Account')->willReturn(true);
        $entityManager2->method('getEntityById')->with('Account', 'acc-1')->willReturn($parent);
        $acl2->method('tryCheck')->willReturn(true);

        $transactionManager2 = $this->createMock(TransactionManager::class);
        $transactionManager2->method('isStarted')->willReturn(false);
        $transactionManager2->expects($this->once())->method('run')->willReturnCallback(
            static fn (callable $callback): mixed => $callback()
        );
        $entityManager2->method('getTransactionManager')->willReturn($transactionManager2);

        /** @var RDBSelectBuilder<User>&MockObject $userSelectBuilder2 */
        $userSelectBuilder2 = $this->createMock(RDBSelectBuilder::class);
        $userSelectBuilder2->method('select')->willReturnSelf();
        $userSelectBuilder2->method('where')->willReturnSelf();
        $userSelectBuilder2->method('forUpdate')->willReturnSelf();
        $userSelectBuilder2->method('findOne')->willReturn(null);
        /** @var RDBRepository<User>&MockObject $userRepo2 */
        $userRepo2 = $this->createMock(RDBRepository::class);
        $userRepo2->method('select')->willReturn($userSelectBuilder2);

        /** @var RDBSelectBuilder<UserReaction>&MockObject $unReactSelectBuilder */
        $unReactSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $unReactSelectBuilder->method('where')->willReturnSelf();
        $unReactSelectBuilder->method('order')->willReturnSelf();
        $unReactSelectBuilder->method('forUpdate')->willReturnSelf();
        $unReactSelectBuilder->method('findOne')->willReturn($existingReaction);

        /** @var RDBRepository<UserReaction>&MockObject $unReactRepo */
        $unReactRepo = $this->createMock(RDBRepository::class);
        $unReactRepo->method('select')->willReturn($unReactSelectBuilder);
        $unReactRepo->method('where')->willReturn($unReactSelectBuilder);
        $entityManager2->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo2],
            [UserReaction::class, $unReactRepo],
        ]);

        $notificationService2->expects($this->once())->method('removeNoteUnread');
        $entityManager2->expects($this->once())->method('removeEntity')->with($existingReaction);
        $webSocket2->expects($this->atLeastOnce())->method('submit');

        $parentNote = $this->createNoteEntity([
            'id' => 'note-parent',
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
        ]);

        $service2->unReact($parentNote, 'Like');
    }

    // =========================================================================
    // 4. UserReaction\NotificationService: recipient, ACL, field readability
    // =========================================================================

    public function testNotificationServiceSkipsInvalidInactiveDeletedSystemAndApiRecipients(): void
    {
        $cases = [
            'missing' => null,
            'inactive' => $this->createRecipientUser('rec-1', isActive: false, deleted: false, type: User::TYPE_REGULAR),
            'deleted' => $this->createRecipientUser('rec-1', isActive: true, deleted: true, type: User::TYPE_REGULAR),
            'system' => $this->createRecipientUser('rec-1', isActive: true, deleted: false, type: User::TYPE_SYSTEM),
            'api' => $this->createRecipientUser('rec-1', isActive: true, deleted: false, type: User::TYPE_API),
        ];

        foreach ($cases as $label => $recipient) {
            $entityManager = $this->createMock(EntityManager::class);
            $actor = $this->createUserMock('actor-1', name: 'Actor One');
            $streamService = $this->createMock(StreamService::class);
            $accessChecker = $this->createMock(NotificationAccessChecker::class);

            $this->stubNotificationRepositories($entityManager, $recipient, true, true);

            $entityManager->expects($this->never())
                ->method('saveEntity');

            $note = $this->createNoteEntity([
                'id' => 'note-1',
                'type' => Note::TYPE_POST,
                'createdById' => 'rec-1',
            ]);

            $service = new NotificationService(
                $entityManager,
                $actor,
                $streamService,
                $accessChecker,
            );

            $service->notifyNote($note, 'Like');
        }
    }

    public function testNotificationServiceSkipsWhenRecipientLacksNoteAccessAndClearsCache(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $actor = $this->createUserMock('actor-1', name: 'Actor One');
        $streamService = $this->createMock(StreamService::class);
        $metadata = $this->createMock(Metadata::class);
        $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);

        // Use a real Notification\AccessChecker to verify Portal isInternal isolation + clearCache end-to-end.
        $portalRecipient = $this->createRecipientUser('rec-portal', isActive: true, deleted: false, type: User::TYPE_PORTAL);
        $aclManager = $this->createMock(AclManager::class);
        $userAclManagerProvider->method('get')->with($portalRecipient)->willReturn($aclManager);

        $this->stubNotificationRepositories($entityManager, $portalRecipient, true, true);
        $entityManager->expects($this->never())->method('saveEntity');

        $realAccessChecker = new NotificationAccessChecker(
            $entityManager,
            $metadata,
            $userAclManagerProvider,
        );

        $internalNote = $this->createNoteEntity([
            'id' => 'note-internal',
            'type' => Note::TYPE_POST,
            'createdById' => 'rec-portal',
            'parentType' => 'Case',
            'parentId' => 'case-1',
            'isInternal' => true,
        ]);

        $service = new NotificationService(
            $entityManager,
            $actor,
            $streamService,
            $realAccessChecker,
        );

        $service->notifyNote($internalNote, 'Like');

        // Also test with mocked AccessChecker to assert checkNote() and clearCache() are both called.
        $entityManager2 = $this->createMock(EntityManager::class);
        $accessCheckerMock = $this->createMock(NotificationAccessChecker::class);
        $regularRecipient = $this->createRecipientUser('rec-2', isActive: true, deleted: false, type: User::TYPE_REGULAR);

        $this->stubNotificationRepositories($entityManager2, $regularRecipient, true, true);
        $entityManager2->expects($this->never())->method('saveEntity');

        $accessCheckerMock->expects($this->once())
            ->method('checkNote')
            ->with($regularRecipient, $this->isInstanceOf(Note::class))
            ->willReturn(false);
        $accessCheckerMock->expects($this->once())
            ->method('clearCache');

        $note2 = $this->createNoteEntity([
            'id' => 'note-2',
            'type' => Note::TYPE_POST,
            'createdById' => 'rec-2',
            'parentType' => 'Account',
            'parentId' => 'acc-1',
        ]);

        $service2 = new NotificationService(
            $entityManager2,
            $actor,
            $streamService,
            $accessCheckerMock,
        );

        $service2->notifyNote($note2, 'Like');
    }

    public function testNotificationServiceSkipsWhenRecipientCannotReadNotePostField(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $actor = $this->createUserMock('actor-1', name: 'Actor One');
        $streamService = $this->createMock(StreamService::class);
        $accessChecker = $this->createMock(NotificationAccessChecker::class);

        $recipient = $this->createRecipientUser('rec-1', isActive: true, deleted: false, type: User::TYPE_REGULAR);
        $this->stubNotificationRepositories($entityManager, $recipient, true, true);

        $accessChecker->expects($this->once())->method('checkNote')->willReturn(true);
        $accessChecker->method('getScopeForbiddenAttributeList')->with($recipient, Note::ENTITY_TYPE)->willReturn([]);
        $accessChecker->method('checkFieldRead')
            ->with($recipient, Note::ENTITY_TYPE, Note::FIELD_POST)
            ->willReturn(false);
        $accessChecker->expects($this->once())->method('clearCache');

        $entityManager->expects($this->never())->method('saveEntity');

        $note = $this->createNoteEntity([
            'id' => 'note-1',
            'type' => Note::TYPE_POST,
            'createdById' => 'rec-1',
        ]);

        $service = new NotificationService(
            $entityManager,
            $actor,
            $streamService,
            $accessChecker,
        );

        $service->notifyNote($note, 'Like');
    }

    public function testNotificationServiceOmitsEntityNameWhenParentNameFieldForbidden(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $actor = $this->createUserMock('actor-1', name: 'Actor One');
        $streamService = $this->createMock(StreamService::class);
        $accessChecker = $this->createMock(NotificationAccessChecker::class);

        $recipient = $this->createRecipientUser('rec-1', isActive: true, deleted: false, type: User::TYPE_REGULAR);
        $parent = $this->createGenericEntity('Account', 'acc-1', 'Top Secret Account');

        $savedNotification = null;
        $this->stubNotificationRepositories($entityManager, $recipient, true, false, $savedNotification);
        $entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($parent);

        $streamService->method('checkIsFollowed')->with($parent, 'rec-1')->willReturn(true);

        $accessChecker->expects($this->once())->method('checkNote')->willReturn(true);
        $accessChecker->method('getLoadedEntity')->with('Account', 'acc-1')->willReturn($parent);
        $accessChecker->method('getScopeForbiddenAttributeList')->willReturn([]);
        $accessChecker->method('checkFieldRead')
            ->with($recipient, Note::ENTITY_TYPE, Note::FIELD_POST)
            ->willReturn(true);
        $accessChecker->method('checkEntityNameRead')
            ->with($recipient, 'Account')
            ->willReturn(false);
        $accessChecker->method('checkActorUserNameRead')
            ->with($recipient, 'actor-1')
            ->willReturn(true);
        $accessChecker->expects($this->once())->method('clearCache');

        $note = $this->createNoteEntity([
            'id' => 'note-1',
            'type' => Note::TYPE_POST,
            'createdById' => 'rec-1',
            'parentType' => 'Account',
            'parentId' => 'acc-1',
        ], $entityManager);

        $service = new NotificationService(
            $entityManager,
            $actor,
            $streamService,
            $accessChecker,
        );

        $service->notifyNote($note, 'Like');

        $this->assertInstanceOf(Notification::class, $savedNotification);
        $data = $savedNotification->getData();
        $this->assertInstanceOf(stdClass::class, $data);
        $this->assertSame('Like', $data->type ?? null);
        $this->assertSame('actor-1', $data->userId ?? null);
        $this->assertFalse(property_exists($data, 'entityName'));
    }

    public function testNotificationServiceWritesEntityNameWhenReadable(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $actor = $this->createUserMock('actor-1', name: 'Actor One');
        $streamService = $this->createMock(StreamService::class);
        $accessChecker = $this->createMock(NotificationAccessChecker::class);

        $recipient = $this->createRecipientUser('rec-1', isActive: true, deleted: false, type: User::TYPE_REGULAR);
        $parent = $this->createGenericEntity('Account', 'acc-1', 'Public Account');

        $savedNotification = null;
        $this->stubNotificationRepositories($entityManager, $recipient, true, false, $savedNotification);
        $entityManager->method('getEntityById')->with('Account', 'acc-1')->willReturn($parent);

        $streamService->method('checkIsFollowed')->with($parent, 'rec-1')->willReturn(true);

        $accessChecker->expects($this->once())->method('checkNote')->willReturn(true);
        $accessChecker->method('getLoadedEntity')->with('Account', 'acc-1')->willReturn($parent);
        $accessChecker->method('getScopeForbiddenAttributeList')->willReturn([]);
        $accessChecker->method('checkFieldRead')
            ->with($recipient, Note::ENTITY_TYPE, Note::FIELD_POST)
            ->willReturn(true);
        $accessChecker->method('checkEntityNameRead')
            ->with($recipient, 'Account')
            ->willReturn(true);
        $accessChecker->method('checkActorUserNameRead')
            ->with($recipient, 'actor-1')
            ->willReturn(true);
        $accessChecker->expects($this->once())->method('clearCache');

        $note = $this->createNoteEntity([
            'id' => 'note-1',
            'type' => Note::TYPE_POST,
            'createdById' => 'rec-1',
            'parentType' => 'Account',
            'parentId' => 'acc-1',
        ], $entityManager);

        $service = new NotificationService(
            $entityManager,
            $actor,
            $streamService,
            $accessChecker,
        );

        $service->notifyNote($note, 'Like');

        $this->assertInstanceOf(Notification::class, $savedNotification);
        $data = $savedNotification->getData();
        $this->assertInstanceOf(stdClass::class, $data);
        $this->assertSame('Public Account', $data->entityName ?? null);
        $this->assertSame('Actor One', $data->userName ?? null);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function createStreamListRequest(?string $reactionsAfter, ?string $reactionsCheckNoteIds): Request
    {
        $request = $this->createMock(Request::class);

        $request->method('getRouteParam')->willReturnMap([
            ['id', null],
            ['scope', User::ENTITY_TYPE],
        ]);

        $request->method('getQueryParam')->willReturnMap([
            ['after', null],
            ['filter', null],
            ['skipOwn', null],
            ['beforeNumber', null],
            ['reactionsAfter', $reactionsAfter],
            ['reactionsCheckNoteIds', $reactionsCheckNoteIds],
        ]);

        return $request;
    }

    private function createRouteRequest(?string $id, ?string $type): Request
    {
        $request = $this->createMock(Request::class);

        $request->method('getRouteParam')->willReturnMap([
            ['id', $id],
            ['type', $type],
        ]);

        return $request;
    }

    /**
     * @return User&MockObject
     */
    private function createUserMock(string $id, bool $isPortal = false, string $name = 'Test User'): User
    {
        $user = $this->createMock(User::class);
        $user->method('hasId')->willReturn(true);
        $user->method('getId')->willReturn($id);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('getName')->willReturn($name);

        return $user;
    }

    private function createRecipientUser(
        string $id,
        bool $isActive,
        bool $deleted,
        string $type,
    ): User {
        $user = new User(
            User::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'type' => ['type' => 'varchar'],
                    'isActive' => ['type' => 'bool'],
                    'deleted' => ['type' => 'bool'],
                    'name' => ['type' => 'varchar'],
                ],
            ],
            $this->createMock(EntityManager::class),
            $this->createMock(OrmHelper::class),
        );

        $user->setMultiple([
            'id' => $id,
            'type' => $type,
            'isActive' => $isActive,
            'deleted' => $deleted,
            'name' => 'Recipient ' . $id,
        ]);

        return $user;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createNoteEntity(array $values, ?EntityManager $entityManager = null): Note
    {
        $note = new Note(
            Note::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'type' => ['type' => 'varchar'],
                    'post' => ['type' => 'text'],
                    'parentType' => ['type' => 'varchar'],
                    'parentId' => ['type' => 'foreignId'],
                    'relatedType' => ['type' => 'varchar'],
                    'relatedId' => ['type' => 'foreignId'],
                    'targetType' => ['type' => 'varchar'],
                    'isGlobal' => ['type' => 'bool'],
                    'isInternal' => ['type' => 'bool'],
                    'createdById' => ['type' => 'foreignId'],
                    'myReactions' => ['type' => 'jsonArray'],
                    'reactionCounts' => ['type' => 'jsonObject'],
                ],
                'relations' => [
                    'parent' => ['type' => 'belongsToParent'],
                ],
            ],
            $entityManager,
        );

        $note->setMultiple($values);

        return $note;
    }

    /**
     * @param list<Entity> $entities
     * @return RDBRepository<Entity>&MockObject
     */
    private function createSimpleRdbRepositoryMock(string $scope, array $entities): RDBRepository
    {
        /** @var RDBRepository<Entity>&MockObject $repo */
        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')->willReturnCallback(
            function (array $where) use ($scope, $entities): RDBSelectBuilder {
                $ids = is_array($where[Attribute::ID] ?? null) ? array_map('strval', $where[Attribute::ID]) : [];
                /** @var RDBSelectBuilder<Entity>&MockObject $builder */
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('find')->willReturnCallback(
                    static function () use ($scope, $entities, $ids): EntityCollection {
                        $matched = [];

                        foreach ($entities as $entity) {
                            if (in_array($entity->getId(), $ids, true)) {
                                $matched[] = $entity;
                            }
                        }

                        return new EntityCollection($matched, $scope);
                    }
                );

                return $builder;
            }
        );

        return $repo;
    }

    private function createGenericEntity(string $entityType, string $id, string $name): CoreEntity
    {
        $entity = new CoreEntity(
            $entityType,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'name' => ['type' => 'varchar'],
                ],
            ],
        );

        $entity->setMultiple([
            'id' => $id,
            'name' => $name,
        ]);

        return $entity;
    }

    /**
     * @param Acl&MockObject $acl
     */
    private function configureAllowAllReactionFields(Acl $acl): void
    {
        $acl->method('getScopeForbiddenAttributeList')->with(Note::ENTITY_TYPE)->willReturn([]);
        $acl->method('checkField')->willReturnMap([
            [Note::ENTITY_TYPE, Note::FIELD_POST, Table::ACTION_READ, true],
            [Note::ENTITY_TYPE, 'myReactions', Table::ACTION_READ, true],
            [Note::ENTITY_TYPE, 'reactionCounts', Table::ACTION_READ, true],
        ]);
    }

    /**
     * @param EntityManager&MockObject $entityManager
     * @param array<int, array<string, mixed>> $rows
     */
    private function stubQueryExecutor(
        EntityManager $entityManager,
        ?Query &$capturedQuery,
        array $rows,
    ): void {
        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetchAll')->willReturn($rows);

        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(
            function (Query $query) use (&$capturedQuery, $sth): PDOStatement {
                $capturedQuery = $query;

                return $sth;
            }
        );

        $entityManager->method('getQueryExecutor')->willReturn($executor);
    }

    /**
     * @param EntityManager&MockObject $entityManager
     * @param list<array<int, array<string, mixed>>> $rowSets
     */
    private function stubQueryExecutorSequence(EntityManager $entityManager, array $rowSets): void
    {
        $index = 0;

        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(
            function () use (&$index, $rowSets): PDOStatement {
                $rows = $rowSets[$index] ?? [];
                $index++;

                $sth = $this->createMock(PDOStatement::class);
                $sth->method('fetchAll')->willReturn($rows);

                return $sth;
            }
        );

        $entityManager->method('getQueryExecutor')->willReturn($executor);
    }

    /**
     * @param SelectBuilderFactory&MockObject $selectBuilderFactory
     */
    private function stubVisibleUserSelectBuilder(SelectBuilderFactory $selectBuilderFactory, User $user): void
    {
        $ormBuilder = OrmSelectBuilder::create()->from(User::ENTITY_TYPE);

        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->method('from')->with(User::ENTITY_TYPE)->willReturnSelf();
        $coreSelectBuilder->method('forUser')->with($user)->willReturnSelf();
        $coreSelectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $coreSelectBuilder->method('buildQueryBuilder')->willReturn($ormBuilder);

        $selectBuilderFactory->method('create')->willReturn($coreSelectBuilder);
    }

    /**
     * @return array<string|int, mixed>
     */
    private function extractWhereRaw(Select $query): array
    {
        $where = $query->getWhere();

        if ($where === null) {
            return [];
        }

        return $where->getRaw();
    }

    /**
     * @return array{
     *   MyReactionsService,
     *   EntityManager&MockObject,
     *   Acl&MockObject,
     *   Metadata&MockObject,
     *   WebSocketSubmission&MockObject,
     *   NotificationService&MockObject,
     * }
     */
    private function createMyReactionsServiceFixture(bool $isPortal = false): array
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->with('availableReactions')->willReturn(['Like']);

        $entityManager = $this->createMock(EntityManager::class);
        $user = $this->createUserMock('user-1', isPortal: $isPortal);
        $webSocket = $this->createMock(WebSocketSubmission::class);
        $notificationService = $this->createMock(NotificationService::class);
        $acl = $this->createMock(Acl::class);
        $metadata = $this->createMock(Metadata::class);

        $service = new MyReactionsService(
            $config,
            $entityManager,
            $user,
            $webSocket,
            $notificationService,
            $acl,
            $metadata,
        );

        return [$service, $entityManager, $acl, $metadata, $webSocket, $notificationService];
    }

    /**
     * @param EntityManager&MockObject $entityManager
     */
    private function stubNotificationRepositories(
        EntityManager $entityManager,
        ?User $recipient,
        bool $reactionNotifications,
        bool $reactionNotificationsNotFollowed,
        ?Notification &$savedNotification = null,
    ): void {
        /** @var RDBRepository<User>&MockObject $userRepo */
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->willReturn($recipient);

        $preferences = new Preferences(
            Preferences::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'reactionNotifications' => ['type' => 'bool'],
                    'reactionNotificationsNotFollowed' => ['type' => 'bool'],
                ],
            ],
        );
        $preferences->setMultiple([
            'id' => $recipient?->getId() ?? 'rec-1',
            'reactionNotifications' => $reactionNotifications,
            'reactionNotificationsNotFollowed' => $reactionNotificationsNotFollowed,
        ]);

        /** @var RDBRepository<Preferences>&MockObject $prefRepo */
        $prefRepo = $this->createMock(RDBRepository::class);
        $prefRepo->method('getById')->willReturn($preferences);

        $valueAccessor = $this->createMock(ValueAccessor::class);
        $valueAccessorFactory = $this->createMock(ValueAccessorFactory::class);
        $valueAccessorFactory->method('create')->willReturn($valueAccessor);

        $newNotification = new Notification(
            Notification::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'type' => ['type' => 'varchar'],
                    'userId' => ['type' => 'foreignId'],
                    'relatedType' => ['type' => 'varchar'],
                    'relatedId' => ['type' => 'foreignId'],
                    'relatedParentType' => ['type' => 'varchar'],
                    'relatedParentId' => ['type' => 'foreignId'],
                    'data' => ['type' => 'jsonObject'],
                ],
                'relations' => [
                    'related' => ['type' => 'belongsToParent'],
                    'relatedParent' => ['type' => 'belongsToParent'],
                ],
            ],
            $entityManager,
            $valueAccessorFactory,
        );

        /** @var RDBRepository<Notification>&MockObject $notifRepo */
        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('getNew')->willReturn($newNotification);

        $entityManager->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $class): mixed => match ($class) {
                User::class => $userRepo,
                Notification::class => $notifRepo,
                default => null,
            }
        );

        $entityManager->method('getRepositoryByClass')->willReturnCallback(
            static fn (string $class): mixed => match ($class) {
                Preferences::class => $prefRepo,
                default => null,
            }
        );

        if (func_num_args() >= 5) {
            $entityManager->method('saveEntity')->willReturnCallback(
                function (mixed $entity) use (&$savedNotification): void {
                    if ($entity instanceof Notification) {
                        $savedNotification = $entity;
                    }
                }
            );
        }
    }
}
