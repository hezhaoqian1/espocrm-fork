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

namespace Espo\Services;

use Espo\Classes\RecordHooks\Email\BeforeLink;
use Espo\Core\Acl;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Record\CreateResult;
use Espo\Core\Record\LinkResult;
use Espo\Core\Record\UnlinkResult;
use Espo\Hooks\Email\AttachmentsModifiedBy;
use Espo\Tools\Email\SendService;
use Espo\Entities\Email as EmailEntity;
use Espo\Entities\User;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Record\CreateParams;
use stdClass;

/**
 * @extends Record<EmailEntity>
 */
class Email extends Record
{
    protected bool $getEntityBeforeUpdate = true;

    private function getSendService(): SendService
    {
        $binding = BindingContainerBuilder::create()
            ->bindInstance(User::class, $this->user)
            ->bindInstance(Acl::class, $this->acl)
            ->build();

        return $this->injectableFactory->createWithBinding(SendService::class, $binding);
    }

    /**
     * @todo Move to hook? Make sure needed data is loaded before sending.
     *
     * @throws BadRequest
     * @throws Error
     * @throws Forbidden
     * @throws Conflict
     * @throws BadRequest
     * @throws SendingError
     */
    public function create(stdClass $data, CreateParams $params = new CreateParams()): CreateResult
    {
        $result = parent::create($data, $params);

        if ($result->getEntity()->getStatus() === EmailEntity::STATUS_SENDING) {
            $this->getSendService()->send($result->getEntity(), $this->user);
        }

        return $result;
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     * @throws NotFound
     */
    public function link(string $id, string $link, string $foreignId): LinkResult
    {
        if (!BeforeLink::isOutgoingContentLink($link)) {
            return parent::link($id, $link, $foreignId);
        }

        AttachmentsModifiedBy::beginBeforeLinkScope();

        try {
            return $this->entityManager->getTransactionManager()->run(
                fn (): LinkResult => parent::link($id, $link, $foreignId)
            );
        } finally {
            AttachmentsModifiedBy::endBeforeLinkScope();
        }
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     * @throws NotFound
     */
    public function unlink(string $id, string $link, string $foreignId): UnlinkResult
    {
        if (!BeforeLink::isOutgoingContentLink($link)) {
            return parent::unlink($id, $link, $foreignId);
        }

        AttachmentsModifiedBy::beginBeforeLinkScope();

        try {
            return $this->entityManager->getTransactionManager()->run(
                fn (): UnlinkResult => parent::unlink($id, $link, $foreignId)
            );
        } finally {
            AttachmentsModifiedBy::endBeforeLinkScope();
        }
    }
}
