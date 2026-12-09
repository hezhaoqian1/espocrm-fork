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

namespace Espo\Tools\OAuth\Api;

use Espo\Core\Acl;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Record\EntityProvider;
use Espo\Entities\OAuthAccount;
use Espo\Tools\OAuth\ConnectionService;

/**
 * @noinspection PhpUnused
 */
class PostConnection implements Action
{
    public function __construct(
        private ConnectionService $service,
        private EntityProvider $entityProvider,
        private Acl $acl,
    ) {}

    public function process(Request $request): Response
    {
        if (!$this->acl->checkAdmin()) {
            throw new Forbidden();
        }

        $id = $request->getRouteParam('id') ?? throw new BadRequest();
        $body = $request->getParsedBody();
        $code = $body->code ?? null;
        $state = $body->state ?? null;

        if (!is_string($code) || trim($code) === '') {
            throw new BadRequest("No code.");
        }

        if (!is_string($state) || trim($state) === '') {
            throw new BadRequest("No state.");
        }

        $account = $this->entityProvider->getByClass(OAuthAccount::class, $id);

        if (!$this->acl->checkEntityEdit($account)) {
            throw new Forbidden("No edit access.");
        }

        $this->service->connect($account, $code, $state);

        return ResponseComposer::json(true);
    }
}
