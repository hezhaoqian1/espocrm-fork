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

namespace tests\unit\Espo\Tools\Email\Api;

use Espo\Core\Api\Request;
use Espo\Core\Exceptions\BadRequest;
use Espo\Tools\Email\Api\DeleteInboxImportant;
use Espo\Tools\Email\Api\DeleteInboxInTrash;
use Espo\Tools\Email\Api\DeleteInboxRead;
use Espo\Tools\Email\Api\PostFolder;
use Espo\Tools\Email\Api\PostInboxImportant;
use Espo\Tools\Email\Api\PostInboxInTrash;
use Espo\Tools\Email\Api\PostInboxRead;
use Espo\Tools\Email\InboxService;
use PHPUnit\Framework\TestCase;

class InboxActionsTest extends TestCase
{
    public function testPostFolderSingleEmailDoesNotExecuteMoveTwice(): void
    {
        $inboxService = $this->createMock(InboxService::class);
        $inboxService->expects($this->once())
            ->method('moveToFolder')
            ->with('email-1', 'inbox');
        $inboxService->expects($this->never())
            ->method('moveToFolderIdList');

        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->with('folderId')->willReturn('inbox');
        $request->method('getParsedBody')->willReturn((object) ['id' => 'email-1']);

        $action = new PostFolder($inboxService);
        $action->process($request);
    }

    public function testPostAndDeleteInboxInTrashSingleEmailCallsSingleMethodSoForbiddenPropagates(): void
    {
        $inboxService = $this->createMock(InboxService::class);
        $inboxService->expects($this->once())
            ->method('moveToTrash')
            ->with('email-1');
        $inboxService->expects($this->never())
            ->method('moveToTrashIdList');
        $inboxService->expects($this->once())
            ->method('retrieveFromTrash')
            ->with('email-2');
        $inboxService->expects($this->never())
            ->method('retrieveFromTrashIdList');

        $postReq = $this->createMock(Request::class);
        $postReq->method('getParsedBody')->willReturn((object) ['id' => 'email-1']);

        (new PostInboxInTrash($inboxService))->process($postReq);

        $delReq = $this->createMock(Request::class);
        $delReq->method('getParsedBody')->willReturn((object) ['id' => 'email-2']);

        (new DeleteInboxInTrash($inboxService))->process($delReq);
    }

    public function testAllInboxApiActionsRejectNonListOrNonStringIdsWithBadRequest(): void
    {
        $inboxService = $this->createMock(InboxService::class);
        $inboxService->expects($this->never())->method('moveToFolder');
        $inboxService->expects($this->never())->method('moveToFolderIdList');
        $inboxService->expects($this->never())->method('markAsReadIdList');
        $inboxService->expects($this->never())->method('markAsNotReadIdList');
        $inboxService->expects($this->never())->method('markAsImportantIdList');
        $inboxService->expects($this->never())->method('markAsNotImportantIdList');
        $inboxService->expects($this->never())->method('moveToTrashIdList');
        $inboxService->expects($this->never())->method('retrieveFromTrashIdList');

        $actions = [
            'PostFolder' => new PostFolder($inboxService),
            'PostInboxRead' => new PostInboxRead($inboxService),
            'DeleteInboxRead' => new DeleteInboxRead($inboxService),
            'PostInboxImportant' => new PostInboxImportant($inboxService),
            'DeleteInboxImportant' => new DeleteInboxImportant($inboxService),
            'PostInboxInTrash' => new PostInboxInTrash($inboxService),
            'DeleteInboxInTrash' => new DeleteInboxInTrash($inboxService),
        ];

        $badBodies = [
            'int element' => (object) ['ids' => [123]],
            'empty string element' => (object) ['ids' => ['']],
            'associative map' => (object) ['ids' => ['k' => 'email-1']],
            'empty single id' => (object) ['id' => ''],
        ];

        foreach ($actions as $actionName => $action) {
            foreach ($badBodies as $caseName => $body) {
                $request = $this->createMock(Request::class);
                $request->method('getRouteParam')->with('folderId')->willReturn('inbox');
                $request->method('getParsedBody')->willReturn($body);

                try {
                    $action->process($request);
                    $this->fail("Expected BadRequest for $actionName ($caseName).");
                } catch (BadRequest) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }
}
