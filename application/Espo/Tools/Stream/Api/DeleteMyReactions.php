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

namespace Espo\Tools\Stream\Api;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Di;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Record\EntityProvider;
use Espo\Entities\Note;
use Espo\Tools\Stream\MyReactionsService;

/**
 * @noinspection PhpUnused
 */
class DeleteMyReactions implements Action, Di\AclAware
{
    private ?Acl $acl = null;

    public function __construct(
        private EntityProvider $entityProvider,
        private MyReactionsService $myReactionsService,
    ) {}

    public function setAcl(Acl $acl): void
    {
        $this->acl = $acl;
    }

    public function process(Request $request): Response
    {
        $id = $request->getRouteParam('id');
        $type = $request->getRouteParam('type');

        if ($id === null || $id === '' || $type === null || $type === '') {
            throw new BadRequest();
        }

        if ($this->acl !== null && !$this->acl->checkScope(Note::ENTITY_TYPE, Table::ACTION_READ)) {
            throw new Forbidden("No access to note reactions.");
        }

        try {
            $note = $this->entityProvider->getByClass(Note::class, $id);

            $this->myReactionsService->unReact($note, $type);
        } catch (NotFound|Forbidden $e) {
            if ($this->acl !== null && !$this->acl->checkAdmin()) {
                throw new Forbidden("No access to note reactions.");
            }

            throw $e;
        }

        return ResponseComposer::json(true);
    }
}
