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

namespace Espo\Classes\RecordHooks\Attachment;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Mail\Account\SendingAccountProvider;
use Espo\Core\Mail\ConfigDataProvider;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\Hook\DeleteHook;
use Espo\Entities\Attachment;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

/**
 * Delegates delete-time linked-Email guards to `BeforeUpdate::processAttachment()`
 * using the directly bound `$user` and `$acl` (supporting `ServiceFactory::createForUser()`
 * and `MassDelete`).
 *
 * @implements DeleteHook<Attachment>
 */
class BeforeDelete implements DeleteHook
{
    public function __construct(
        private User $user,
        private SendingAccountProvider $sendingAccountProvider,
        private Acl $acl,
        private ConfigDataProvider $configDataProvider,
        private EntityManager $entityManager,
    ) {}

    /**
     * @throws BadRequest
     * @throws Conflict
     * @throws Forbidden
     */
    public function process(Entity $entity, DeleteParams $params): void
    {
        (new BeforeUpdate(
            $this->user,
            $this->sendingAccountProvider,
            $this->acl,
            $this->configDataProvider,
            $this->entityManager,
        ))->processAttachment($entity);
    }
}
