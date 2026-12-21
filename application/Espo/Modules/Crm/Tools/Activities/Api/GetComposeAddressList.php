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

namespace Espo\Modules\Crm\Tools\Activities\Api;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Entities\Email;
use Espo\Modules\Crm\Tools\Activities\ComposeEmailService;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

/**
 * @noinspection PhpUnused
 */
class GetComposeAddressList implements Action
{
    public function __construct(
        private Acl $acl,
        private EntityManager $entityManager,
        private ComposeEmailService $service
    ) {}

    public function process(Request $request): Response
    {
        if (!$this->acl->checkScope(Email::ENTITY_TYPE, Table::ACTION_CREATE)) {
            throw new Forbidden();
        }

        $parentType = $request->getRouteParam('parentType');
        $id = $request->getRouteParam('id');

        if (!$parentType || !$id) {
            throw new BadRequest();
        }

        $entity = $this->fetchEntity($parentType, $id);

        $list = $this->service->getEmailAddressList($entity);

        return ResponseComposer::json(
            array_map(fn ($item) => $item->getValueMap(), $list)
        );
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function fetchEntity(string $parentType, string $id): Entity
    {
        if (!$this->entityManager->hasRepository($parentType)) {
            throw new NotFound();
        }

        try {
            $canReadScope = $this->acl->checkScope($parentType, Table::ACTION_READ);
        } catch (NotImplemented) {
            throw new Forbidden();
        }

        if (!$canReadScope) {
            throw new Forbidden();
        }

        $entity = $this->entityManager->getEntityById($parentType, $id);

        if (!$entity) {
            throw new NotFound();
        }

        try {
            $canReadEntity = $this->acl->checkEntityRead($entity);
        } catch (NotImplemented) {
            throw new Forbidden();
        }

        if (!$canReadEntity) {
            throw new Forbidden();
        }

        return $entity;
    }
}
