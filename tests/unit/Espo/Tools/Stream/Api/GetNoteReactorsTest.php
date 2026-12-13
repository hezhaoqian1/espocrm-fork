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

namespace tests\unit\Espo\Tools\Stream\Api;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Select as SelectQuery;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Stream\Api\GetNoteReactors;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class GetNoteReactorsTest extends TestCase
{
    /** @var EntityProvider&MockObject */
    private EntityProvider $entityProvider;
    /** @var SearchParamsFetcher&MockObject */
    private SearchParamsFetcher $searchParamsFetcher;
    /** @var SelectBuilderFactory&MockObject */
    private SelectBuilderFactory $selectBuilderFactory;
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var Acl&MockObject */
    private Acl $acl;
    /** @var Metadata&MockObject */
    private Metadata $metadata;
    private GetNoteReactors $action;

    protected function setUp(): void
    {
        $this->entityProvider = $this->createMock(EntityProvider::class);
        $this->searchParamsFetcher = $this->createMock(SearchParamsFetcher::class);
        $this->selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->acl = $this->createMock(Acl::class);
        $this->metadata = $this->createMock(Metadata::class);

        $this->action = new GetNoteReactors(
            $this->entityProvider,
            $this->searchParamsFetcher,
            $this->selectBuilderFactory,
            $this->entityManager,
            $this->acl,
            $this->metadata,
        );
    }

    public function testThrowsBadRequestWhenIdMissing(): void
    {
        $request = $this->createRequest(null, 'Like');

        $this->expectException(BadRequest::class);

        $this->action->process($request);
    }

    public function testThrowsBadRequestWhenIdEmptyString(): void
    {
        $request = $this->createRequest('', 'Like');

        $this->expectException(BadRequest::class);

        $this->action->process($request);
    }

    public function testThrowsBadRequestWhenTypeMissing(): void
    {
        $request = $this->createRequest('note-1', null);

        $this->expectException(BadRequest::class);

        $this->action->process($request);
    }

    public function testThrowsBadRequestWhenTypeEmptyString(): void
    {
        $request = $this->createRequest('note-1', '');

        $this->expectException(BadRequest::class);

        $this->action->process($request);
    }

    public function testThrowsForbiddenWhenUserScopeReadDenied(): void
    {
        $request = $this->createRequest('note-1', 'Like');

        $this->acl->expects($this->once())
            ->method('checkScope')
            ->with(User::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(false);

        $this->entityProvider->expects($this->never())->method('getByClass');
        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $this->expectException(Forbidden::class);

        $this->action->process($request);
    }

    public function testAllFieldsAllowedSelectsAllowedSubsetAndStripsCallerSelect(): void
    {
        $request = $this->createRequest('note-1', 'Like');
        $note = $this->createNote('note-1');

        $this->acl->expects($this->atLeastOnce())
            ->method('checkScope')
            ->willReturnMap([
                [User::ENTITY_TYPE, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, Table::ACTION_READ, true],
            ]);

        $this->acl->method('getScopeForbiddenAttributeList')
            ->willReturnMap([
                [Note::ENTITY_TYPE, []],
                [User::ENTITY_TYPE, ['password']],
            ]);

        $this->acl->expects($this->any())
            ->method('checkField')
            ->willReturnMap([
                [Note::ENTITY_TYPE, Note::FIELD_POST, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, 'reactionCounts', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, Field::NAME, Table::ACTION_READ, true],
                [User::ENTITY_TYPE, 'firstName', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, 'lastName', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, 'middleName', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, User::FIELD_USER_NAME, Table::ACTION_READ, true],
            ]);

        $this->entityProvider->expects($this->once())
            ->method('getByClass')
            ->with(Note::class, 'note-1')
            ->willReturn($note);

        $incomingParams = SearchParams::create()
            ->withSelect(['emailAddress', 'password', 'userName']);

        $this->searchParamsFetcher->expects($this->once())
            ->method('fetch')
            ->with($request)
            ->willReturn($incomingParams);

        $capturedSearchParams = null;
        $capturedQuery = null;

        $userEntity = $this->createUserEntity([
            'id' => 'u-1',
            'name' => 'Alice Smith',
            'userName' => 'alice',
        ]);

        $this->setupQueryExecution(
            $capturedSearchParams,
            $capturedQuery,
            [$userEntity],
            1,
            [['userName', Order::ASC]],
        );

        $response = $this->action->process($request);

        $this->assertInstanceOf(SearchParams::class, $capturedSearchParams);
        $this->assertNull($capturedSearchParams->getSelect());

        $this->assertInstanceOf(SelectQuery::class, $capturedQuery);
        $this->assertSame(
            ['id', 'name', 'userName'],
            $this->extractSelectNames($capturedQuery),
        );
        $this->assertSame(
            [['userName', Order::ASC]],
            $this->extractOrderList($capturedQuery),
        );

        /** @var stdClass $body */
        $body = json_decode((string) $response->getBody());

        $this->assertSame(1, $body->total);
        $this->assertCount(1, $body->list);
        $this->assertSame('u-1', $body->list[0]->id);
        $this->assertSame('Alice Smith', $body->list[0]->name);
        $this->assertSame('alice', $body->list[0]->userName);
    }

    public function testHidesNameWhenNameFieldIsForbidden(): void
    {
        $request = $this->createRequest('note-1', 'Like');
        $note = $this->createNote('note-1');

        $this->acl->expects($this->atLeastOnce())
            ->method('checkScope')
            ->willReturnMap([
                [User::ENTITY_TYPE, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, Table::ACTION_READ, true],
            ]);

        $this->acl->method('getScopeForbiddenAttributeList')
            ->willReturnMap([
                [Note::ENTITY_TYPE, []],
                [User::ENTITY_TYPE, ['name', 'firstName', 'lastName']],
            ]);

        $this->acl->expects($this->any())
            ->method('checkField')
            ->willReturnMap([
                [Note::ENTITY_TYPE, Note::FIELD_POST, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, 'reactionCounts', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, Field::NAME, Table::ACTION_READ, false],
                [User::ENTITY_TYPE, User::FIELD_USER_NAME, Table::ACTION_READ, true],
            ]);

        $this->entityProvider->expects($this->once())
            ->method('getByClass')
            ->with(Note::class, 'note-1')
            ->willReturn($note);

        $this->searchParamsFetcher->expects($this->once())
            ->method('fetch')
            ->with($request)
            ->willReturn(SearchParams::create());

        $capturedSearchParams = null;
        $capturedQuery = null;

        // Even if name were somehow populated on the entity, it must be cleared before output.
        $userEntity = $this->createUserEntity([
            'id' => 'u-1',
            'name' => 'Secret Name',
            'userName' => 'alice',
        ]);

        $this->setupQueryExecution(
            $capturedSearchParams,
            $capturedQuery,
            [$userEntity],
            1,
            [['userName', Order::ASC]],
        );

        $response = $this->action->process($request);

        $this->assertInstanceOf(SelectQuery::class, $capturedQuery);
        $this->assertSame(['id', 'userName'], $this->extractSelectNames($capturedQuery));
        $this->assertSame([['userName', Order::ASC]], $this->extractOrderList($capturedQuery));

        /** @var stdClass $body */
        $body = json_decode((string) $response->getBody());

        $this->assertSame(1, $body->total);
        $this->assertSame('u-1', $body->list[0]->id);
        $this->assertSame('alice', $body->list[0]->userName);
        $this->assertFalse(property_exists($body->list[0], 'name'));
    }

    public function testHidesUserNameAndOverridesOrderWhenUserNameFieldIsForbidden(): void
    {
        $request = $this->createRequest('note-1', 'Like');
        $note = $this->createNote('note-1');

        $this->acl->expects($this->atLeastOnce())
            ->method('checkScope')
            ->willReturnMap([
                [User::ENTITY_TYPE, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, Table::ACTION_READ, true],
            ]);

        $this->acl->method('getScopeForbiddenAttributeList')
            ->willReturnMap([
                [Note::ENTITY_TYPE, []],
                [User::ENTITY_TYPE, ['userName']],
            ]);

        $this->acl->expects($this->any())
            ->method('checkField')
            ->willReturnMap([
                [Note::ENTITY_TYPE, Note::FIELD_POST, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, 'reactionCounts', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, Field::NAME, Table::ACTION_READ, true],
                [User::ENTITY_TYPE, 'firstName', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, 'lastName', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, 'middleName', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, User::FIELD_USER_NAME, Table::ACTION_READ, false],
            ]);

        $this->entityProvider->expects($this->once())
            ->method('getByClass')
            ->with(Note::class, 'note-1')
            ->willReturn($note);

        $this->searchParamsFetcher->expects($this->once())
            ->method('fetch')
            ->with($request)
            ->willReturn(SearchParams::create()->withOrder(SearchParams::ORDER_ASC));

        $capturedSearchParams = null;
        $capturedQuery = null;

        $userEntity = $this->createUserEntity([
            'id' => 'u-1',
            'name' => 'Alice Smith',
            'userName' => 'secret_login',
        ]);

        $this->setupQueryExecution(
            $capturedSearchParams,
            $capturedQuery,
            [$userEntity],
            1,
            [['userName', Order::ASC]],
        );

        $response = $this->action->process($request);

        $this->assertInstanceOf(SelectQuery::class, $capturedQuery);
        $this->assertSame(['id', 'name'], $this->extractSelectNames($capturedQuery));
        $this->assertSame([[Attribute::ID, Order::ASC]], $this->extractOrderList($capturedQuery));

        /** @var stdClass $body */
        $body = json_decode((string) $response->getBody());

        $this->assertSame(1, $body->total);
        $this->assertSame('u-1', $body->list[0]->id);
        $this->assertSame('Alice Smith', $body->list[0]->name);
        $this->assertFalse(property_exists($body->list[0], 'userName'));
    }

    public function testHidesBothFieldsWhenListedInForbiddenAttributeListAndPreservesDescOrder(): void
    {
        $request = $this->createRequest('note-1', 'Like');
        $note = $this->createNote('note-1');

        $this->acl->expects($this->atLeastOnce())
            ->method('checkScope')
            ->willReturnMap([
                [User::ENTITY_TYPE, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, Table::ACTION_READ, true],
            ]);

        // Even if checkField returns true, forbiddenAttributeList must also block them.
        $this->acl->method('getScopeForbiddenAttributeList')
            ->willReturnMap([
                [Note::ENTITY_TYPE, []],
                [User::ENTITY_TYPE, [Field::NAME, User::FIELD_USER_NAME]],
            ]);

        $this->acl->expects($this->any())
            ->method('checkField')
            ->willReturn(true);

        $this->entityProvider->expects($this->once())
            ->method('getByClass')
            ->with(Note::class, 'note-1')
            ->willReturn($note);

        $this->searchParamsFetcher->expects($this->once())
            ->method('fetch')
            ->with($request)
            ->willReturn(SearchParams::create()->withOrder(SearchParams::ORDER_DESC));

        $capturedSearchParams = null;
        $capturedQuery = null;

        $userEntity = $this->createUserEntity([
            'id' => 'u-2',
            'name' => 'Bob',
            'userName' => 'bob',
        ]);

        $this->setupQueryExecution(
            $capturedSearchParams,
            $capturedQuery,
            [$userEntity],
            1,
            [['userName', Order::DESC]],
        );

        $response = $this->action->process($request);

        $this->assertInstanceOf(SelectQuery::class, $capturedQuery);
        $this->assertSame(['id'], $this->extractSelectNames($capturedQuery));
        $this->assertSame([[Attribute::ID, Order::DESC]], $this->extractOrderList($capturedQuery));

        /** @var stdClass $body */
        $body = json_decode((string) $response->getBody());

        $this->assertSame(1, $body->total);
        $this->assertSame('u-2', $body->list[0]->id);
        $this->assertFalse(property_exists($body->list[0], 'name'));
        $this->assertFalse(property_exists($body->list[0], 'userName'));
    }

    public function testOverridesCustomNameDefaultOrderWhenNameFieldIsForbidden(): void
    {
        $request = $this->createRequest('note-1', 'Like');
        $note = $this->createNote('note-1');

        $this->acl->expects($this->atLeastOnce())
            ->method('checkScope')
            ->willReturnMap([
                [User::ENTITY_TYPE, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, Table::ACTION_READ, true],
            ]);

        $this->acl->method('getScopeForbiddenAttributeList')
            ->willReturnMap([
                [Note::ENTITY_TYPE, []],
                [User::ENTITY_TYPE, ['name', 'firstName', 'lastName']],
            ]);

        $this->acl->expects($this->any())
            ->method('checkField')
            ->willReturnMap([
                [Note::ENTITY_TYPE, Note::FIELD_POST, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, 'reactionCounts', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, Field::NAME, Table::ACTION_READ, false],
                [User::ENTITY_TYPE, User::FIELD_USER_NAME, Table::ACTION_READ, true],
            ]);

        $this->entityProvider->expects($this->once())
            ->method('getByClass')
            ->with(Note::class, 'note-1')
            ->willReturn($note);

        $this->searchParamsFetcher->expects($this->once())
            ->method('fetch')
            ->with($request)
            ->willReturn(SearchParams::create()->withOrder(SearchParams::ORDER_ASC));

        $capturedSearchParams = null;
        $capturedQuery = null;

        $userEntity = $this->createUserEntity([
            'id' => 'u-1',
            'name' => 'Secret Name',
            'userName' => 'alice',
        ]);

        $this->setupQueryExecution(
            $capturedSearchParams,
            $capturedQuery,
            [$userEntity],
            1,
            [[Field::NAME, Order::ASC]],
        );

        $response = $this->action->process($request);

        $this->assertInstanceOf(SelectQuery::class, $capturedQuery);
        $this->assertSame(['id', 'userName'], $this->extractSelectNames($capturedQuery));
        $this->assertSame([[Attribute::ID, Order::ASC]], $this->extractOrderList($capturedQuery));

        /** @var stdClass $body */
        $body = json_decode((string) $response->getBody());

        $this->assertSame(1, $body->total);
        $this->assertFalse(property_exists($body->list[0], 'name'));
    }

    public function testOverridesArbitraryCustomDefaultOrderNotInAllowedSubset(): void
    {
        $request = $this->createRequest('note-1', 'Like');
        $note = $this->createNote('note-1');

        $this->acl->expects($this->atLeastOnce())
            ->method('checkScope')
            ->willReturnMap([
                [User::ENTITY_TYPE, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, Table::ACTION_READ, true],
            ]);

        $this->acl->method('getScopeForbiddenAttributeList')
            ->willReturnMap([
                [Note::ENTITY_TYPE, []],
                [User::ENTITY_TYPE, []],
            ]);

        $this->acl->expects($this->any())
            ->method('checkField')
            ->willReturnMap([
                [Note::ENTITY_TYPE, Note::FIELD_POST, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, 'reactionCounts', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, Field::NAME, Table::ACTION_READ, true],
                [User::ENTITY_TYPE, 'firstName', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, 'lastName', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, 'middleName', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, User::FIELD_USER_NAME, Table::ACTION_READ, true],
            ]);

        $this->entityProvider->expects($this->once())
            ->method('getByClass')
            ->with(Note::class, 'note-1')
            ->willReturn($note);

        $this->searchParamsFetcher->expects($this->once())
            ->method('fetch')
            ->with($request)
            ->willReturn(SearchParams::create()->withOrder(SearchParams::ORDER_DESC));

        $capturedSearchParams = null;
        $capturedQuery = null;

        $userEntity = $this->createUserEntity([
            'id' => 'u-1',
            'name' => 'Alice Smith',
            'userName' => 'alice',
        ]);

        $this->setupQueryExecution(
            $capturedSearchParams,
            $capturedQuery,
            [$userEntity],
            1,
            [['emailAddress', Order::DESC]],
        );

        $this->action->process($request);

        $this->assertInstanceOf(SelectQuery::class, $capturedQuery);
        $this->assertSame([[Attribute::ID, Order::DESC]], $this->extractOrderList($capturedQuery));
    }

    public function testThrowsForbiddenWhenTextFilterUsedWithForbiddenNameField(): void
    {
        $request = $this->createRequest('note-1', 'Like');
        $note = $this->createNote('note-1');

        $this->acl->expects($this->atLeastOnce())
            ->method('checkScope')
            ->willReturnMap([
                [User::ENTITY_TYPE, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, Table::ACTION_READ, true],
            ]);

        $this->acl->method('getScopeForbiddenAttributeList')
            ->willReturnMap([
                [Note::ENTITY_TYPE, []],
                [User::ENTITY_TYPE, [Field::NAME, 'firstName', 'lastName']],
            ]);

        $this->acl->expects($this->any())
            ->method('checkField')
            ->willReturnMap([
                [Note::ENTITY_TYPE, Note::FIELD_POST, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, 'reactionCounts', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, Field::NAME, Table::ACTION_READ, false],
                [User::ENTITY_TYPE, User::FIELD_USER_NAME, Table::ACTION_READ, true],
            ]);

        $this->entityProvider->expects($this->once())
            ->method('getByClass')
            ->with(Note::class, 'note-1')
            ->willReturn($note);

        $this->searchParamsFetcher->expects($this->once())
            ->method('fetch')
            ->with($request)
            ->willReturn(SearchParams::create()->withTextFilter('Alpha'));

        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Text filter is not allowed.');

        $this->action->process($request);
    }

    public function testThrowsForbiddenWhenTextFilterUsedWithForbiddenConfiguredTextFilterField(): void
    {
        $request = $this->createRequest('note-1', 'Like');
        $note = $this->createNote('note-1');

        $this->acl->expects($this->atLeastOnce())
            ->method('checkScope')
            ->willReturnMap([
                [User::ENTITY_TYPE, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, Table::ACTION_READ, true],
            ]);

        $this->acl->method('getScopeForbiddenAttributeList')
            ->willReturnMap([
                [Note::ENTITY_TYPE, []],
                [User::ENTITY_TYPE, ['emailAddress']],
            ]);

        $this->acl->expects($this->any())
            ->method('checkField')
            ->willReturnMap([
                [Note::ENTITY_TYPE, Note::FIELD_POST, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, 'reactionCounts', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, Field::NAME, Table::ACTION_READ, true],
                [User::ENTITY_TYPE, 'firstName', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, 'lastName', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, 'middleName', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, User::FIELD_USER_NAME, Table::ACTION_READ, true],
                [User::ENTITY_TYPE, 'emailAddress', Table::ACTION_READ, false],
            ]);

        $this->metadata->method('get')
            ->with(['entityDefs', User::ENTITY_TYPE, 'collection', 'textFilterFields'])
            ->willReturn([Field::NAME, User::FIELD_USER_NAME, 'emailAddress']);

        $this->entityProvider->expects($this->once())
            ->method('getByClass')
            ->with(Note::class, 'note-1')
            ->willReturn($note);

        $this->searchParamsFetcher->expects($this->once())
            ->method('fetch')
            ->with($request)
            ->willReturn(SearchParams::create()->withTextFilter('secret@example.com'));

        $this->selectBuilderFactory->expects($this->never())->method('create');
        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Text filter is not allowed.');

        $this->action->process($request);
    }

    public function testAllowsTextFilterAndCustomNameOrderWhenAllTextFilterFieldsReadable(): void
    {
        $request = $this->createRequest('note-1', 'Like');
        $note = $this->createNote('note-1');

        $this->acl->expects($this->atLeastOnce())
            ->method('checkScope')
            ->willReturnMap([
                [User::ENTITY_TYPE, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, Table::ACTION_READ, true],
            ]);

        $this->acl->method('getScopeForbiddenAttributeList')
            ->willReturnMap([
                [Note::ENTITY_TYPE, []],
                [User::ENTITY_TYPE, ['password']],
            ]);

        $this->acl->expects($this->any())
            ->method('checkField')
            ->willReturnMap([
                [Note::ENTITY_TYPE, Note::FIELD_POST, Table::ACTION_READ, true],
                [Note::ENTITY_TYPE, 'reactionCounts', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, Field::NAME, Table::ACTION_READ, true],
                [User::ENTITY_TYPE, 'firstName', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, 'lastName', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, 'middleName', Table::ACTION_READ, true],
                [User::ENTITY_TYPE, User::FIELD_USER_NAME, Table::ACTION_READ, true],
                [User::ENTITY_TYPE, 'emailAddress', Table::ACTION_READ, true],
            ]);

        $this->metadata->method('get')
            ->with(['entityDefs', User::ENTITY_TYPE, 'collection', 'textFilterFields'])
            ->willReturn([Field::NAME, User::FIELD_USER_NAME, 'emailAddress']);

        $this->entityProvider->expects($this->once())
            ->method('getByClass')
            ->with(Note::class, 'note-1')
            ->willReturn($note);

        $this->searchParamsFetcher->expects($this->once())
            ->method('fetch')
            ->with($request)
            ->willReturn(SearchParams::create()->withTextFilter('Alice'));

        $capturedSearchParams = null;
        $capturedQuery = null;

        $userEntity = $this->createUserEntity([
            'id' => 'u-1',
            'name' => 'Alice Smith',
            'userName' => 'alice',
        ]);

        $this->setupQueryExecution(
            $capturedSearchParams,
            $capturedQuery,
            [$userEntity],
            1,
            [[Field::NAME, Order::ASC]],
        );

        $response = $this->action->process($request);

        $this->assertInstanceOf(SearchParams::class, $capturedSearchParams);
        $this->assertSame('Alice', $capturedSearchParams->getTextFilter());

        $this->assertInstanceOf(SelectQuery::class, $capturedQuery);
        $this->assertSame([[Field::NAME, Order::ASC]], $this->extractOrderList($capturedQuery));

        /** @var stdClass $body */
        $body = json_decode((string) $response->getBody());

        $this->assertSame(1, $body->total);
        $this->assertSame('Alice Smith', $body->list[0]->name);
    }

    private function createRequest(?string $id, ?string $type): Request
    {
        $request = $this->createMock(Request::class);

        $request->method('getRouteParam')
            ->willReturnMap([
                ['id', $id],
                ['type', $type],
            ]);

        return $request;
    }

    private function createNote(string $id): Note
    {
        $note = new Note(
            Note::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'type' => ['type' => 'varchar'],
                ],
            ],
        );

        $note->set('id', $id);
        $note->set('type', Note::TYPE_POST);

        return $note;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createUserEntity(array $values): User
    {
        $user = new User(
            User::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'name' => ['type' => 'varchar'],
                    'userName' => ['type' => 'varchar'],
                ],
            ],
            $this->entityManager,
            $this->createMock(OrmHelper::class),
        );

        $user->setMultiple($values);

        return $user;
    }

    /**
     * @param User[] $users
     * @param array<int, array{string, string}> $initialOrder
     */
    private function setupQueryExecution(
        ?SearchParams &$capturedSearchParams,
        ?SelectQuery &$capturedQuery,
        array $users,
        int $count,
        array $initialOrder,
    ): void {
        $ormBuilder = OrmSelectBuilder::create()
            ->from(User::ENTITY_TYPE)
            ->order($initialOrder);

        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);

        $coreSelectBuilder->expects($this->once())
            ->method('from')
            ->with(User::ENTITY_TYPE)
            ->willReturnSelf();

        $coreSelectBuilder->expects($this->once())
            ->method('withSearchParams')
            ->willReturnCallback(
                function (SearchParams $params) use (&$capturedSearchParams, $coreSelectBuilder): CoreSelectBuilder {
                    $capturedSearchParams = $params;

                    return $coreSelectBuilder;
                }
            );

        $coreSelectBuilder->expects($this->once())
            ->method('withStrictAccessControl')
            ->willReturnSelf();

        $coreSelectBuilder->expects($this->once())
            ->method('withDefaultOrder')
            ->willReturnSelf();

        $coreSelectBuilder->expects($this->once())
            ->method('buildQueryBuilder')
            ->willReturn($ormBuilder);

        $this->selectBuilderFactory->expects($this->once())
            ->method('create')
            ->willReturn($coreSelectBuilder);

        $collection = new EntityCollection($users, User::ENTITY_TYPE);

        /** @var RDBSelectBuilder<User>&MockObject $findBuilder */
        $findBuilder = $this->createMock(RDBSelectBuilder::class);
        $findBuilder->expects($this->once())
            ->method('find')
            ->willReturn($collection);

        /** @var RDBSelectBuilder<User>&MockObject $countBuilder */
        $countBuilder = $this->createMock(RDBSelectBuilder::class);
        $countBuilder->expects($this->once())
            ->method('count')
            ->willReturn($count);

        /** @var RDBRepository<User>&MockObject $repository */
        $repository = $this->createMock(RDBRepository::class);

        $callIndex = 0;

        $repository->expects($this->exactly(2))
            ->method('clone')
            ->willReturnCallback(
                function (SelectQuery $query) use (&$capturedQuery, &$callIndex, $findBuilder, $countBuilder) {
                    $capturedQuery = $query;
                    $callIndex++;

                    return $callIndex === 1 ? $findBuilder : $countBuilder;
                }
            );

        $this->entityManager->expects($this->once())
            ->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($repository);
    }

    /**
     * @return string[]
     */
    private function extractSelectNames(SelectQuery $query): array
    {
        $list = [];

        foreach ($query->getSelect() as $selection) {
            $list[] = $selection->getExpression()->getValue();
        }

        return $list;
    }

    /**
     * @return array<int, array{string, string}>
     */
    private function extractOrderList(SelectQuery $query): array
    {
        $list = [];

        foreach ($query->getOrder() as $order) {
            $list[] = [
                $order->getExpression()->getValue(),
                $order->getDirection(),
            ];
        }

        return $list;
    }
}
