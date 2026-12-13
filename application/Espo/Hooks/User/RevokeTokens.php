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

namespace Espo\Hooks\User;

use Espo\Core\Hook\Hook\AfterSave;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Entities\PasswordChangeRequest;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\Tools\UserSecurity\RevokeAuthenticationTokensService;

/**
 * Revokes persisted AuthTokens, OAuth2 tokens/authorization codes, and pending
 * password-change requests whenever an existing user's password changes or the
 * user is deactivated, preventing credential resurrection on reactivation.
 *
 * @implements AfterSave<User>
 */
class RevokeTokens implements AfterSave
{
    private const int BATCH_SIZE = 200;

    public function __construct(
        private RevokeAuthenticationTokensService $revokeAuthenticationTokensService,
        private EntityManager $entityManager,
    ) {}

    public function afterSave(Entity $entity, SaveOptions $options): void
    {
        if ($entity->isNew()) {
            return;
        }

        $userId = $entity->getId();

        if ($userId === '') {
            return;
        }

        $passwordChanged = $entity->isAttributeChanged(User::FIELD_PASSWORD);
        $deactivated = $entity->isAttributeChanged(User::FIELD_IS_ACTIVE) && !$entity->isActive();

        if (!$passwordChanged && !$deactivated) {
            return;
        }

        $this->revokeAuthenticationTokensService->revokeAll($userId);

        if ($deactivated || ($passwordChanged && !$options->get(SaveOption::SILENT))) {
            $this->removePasswordChangeRequestsForUser($userId);
        }
    }

    private function removePasswordChangeRequestsForUser(string $userId): void
    {
        $repository = $this->entityManager->getRDBRepositoryByClass(PasswordChangeRequest::class);
        $lastId = null;

        while (true) {
            $where = [PasswordChangeRequest::ATTR_USER_ID => $userId];

            if ($lastId !== null) {
                $where[Attribute::ID . '>'] = $lastId;
            }

            $requests = $repository
                ->where($where)
                ->order(Attribute::ID)
                ->limit(0, self::BATCH_SIZE)
                ->find();

            $count = 0;

            foreach ($requests as $request) {
                $count++;
                $lastId = $request->getId();

                $this->entityManager->removeEntity($request);
            }

            if ($count < self::BATCH_SIZE) {
                break;
            }
        }
    }
}
