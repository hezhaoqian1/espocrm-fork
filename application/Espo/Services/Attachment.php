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

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\DeleteResult;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Record\UpdateResult;
use Espo\Entities\Attachment as AttachmentEntity;
use Espo\Hooks\Attachment\EmailModifiedBy;
use Espo\Hooks\Attachment\RemoveFile;
use stdClass;

/**
 * Wraps Attachment update and delete operations in a transaction with scoped WeakMap
 * cleanup and deferred post-commit file unlinking so `BeforeUpdate`/`BeforeDelete`
 * hold the linked `Email` and `Attachment` FOR UPDATE row locks across the entire
 * mutation until commit without prematurely unlinking files on rollback.
 *
 * @extends Record<AttachmentEntity>
 */
class Attachment extends Record
{
    /**
     * @throws BadRequest
     * @throws Forbidden
     * @throws NotFound
     * @throws Conflict
     */
    public function update(string $id, stdClass $data, UpdateParams $params = new UpdateParams()): UpdateResult
    {
        return $this->entityManager->getTransactionManager()->run(
            function () use ($id, $data, $params): UpdateResult {
                EmailModifiedBy::beginHookScope();

                try {
                    return parent::update($id, $data, $params);
                } finally {
                    EmailModifiedBy::endHookScope();
                }
            }
        );
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     * @throws NotFound
     * @throws Conflict
     */
    public function delete(string $id, DeleteParams $params = new DeleteParams()): DeleteResult
    {
        RemoveFile::beginDeferredScope();

        $committed = false;

        try {
            $result = $this->entityManager->getTransactionManager()->run(
                function () use ($id, $params): DeleteResult {
                    RemoveFile::resetTopDeferredScope();
                    EmailModifiedBy::beginHookScope();

                    try {
                        return parent::delete($id, $params);
                    } finally {
                        EmailModifiedBy::endHookScope();
                    }
                }
            );

            $committed = true;

            return $result;
        } finally {
            if ($committed) {
                RemoveFile::flushDeferredScope();
            } else {
                RemoveFile::discardDeferredScope();
            }
        }
    }
}
