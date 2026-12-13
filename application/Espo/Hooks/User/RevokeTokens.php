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

use Espo\Core\Hook\Hook\AfterRemove;
use Espo\Core\Hook\Hook\AfterSave;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Entities\PasswordChangeRequest;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\Tools\UserSecurity\RevokeAuthenticationTokensService;

/**
 * Revokes persisted AuthTokens, OAuth2 tokens/authorization codes, and pending
 * password-change requests whenever an existing user's password or type changes,
 * the user is deactivated, or the user is removed, preventing credential
 * resurrection on reactivation or restoration.
 *
 * @implements AfterSave<User>
 * @implements AfterRemove<User>
 */
class RevokeTokens implements AfterSave, AfterRemove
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
        $typeChanged = $entity->isAttributeChanged(User::ATTR_TYPE);

        if (!$passwordChanged && !$deactivated && !$typeChanged) {
            return;
        }

        $removeRequests = $deactivated || $typeChanged || ($passwordChanged && !$options->get(SaveOption::SILENT));

        $this->entityManager->getTransactionManager()->run(
            function () use ($userId, $removeRequests): void {
                $this->revokeAuthenticationTokensService->revokeAll($userId);

                if ($removeRequests) {
                    $this->removePasswordChangeRequestsForUser($userId);
                }
            }
        );
    }

    public function afterRemove(Entity $entity, RemoveOptions $options): void
    {
        $userId = $entity->getId();

        if ($userId === '') {
            return;
        }

        $this->entityManager->getTransactionManager()->run(
            function () use ($userId): void {
                $this->revokeAuthenticationTokensService->revokeAll($userId);
                $this->removePasswordChangeRequestsForUser($userId);
            }
        );
    }

    private function removePasswordChangeRequestsForUser(string $userId): void
    {
        $repository = $this->entityManager->getRDBRepositoryByClass(PasswordChangeRequest::class);
        $inTransaction = $this->entityManager->getTransactionManager()->getLevel() > 0;
        $lastId = null;

        while (true) {
            $where = [PasswordChangeRequest::ATTR_USER_ID => $userId];

            if ($lastId !== null) {
                $where[Attribute::ID . '>'] = $lastId;
            }

            $builder = $repository
                ->where($where)
                ->order(Attribute::ID)
                ->limit(0, self::BATCH_SIZE);

            if ($inTransaction) {
                $builder = $builder->forUpdate();
            }

            $batch = [];

            foreach ($builder->find() as $request) {
                $batch[] = $request;
            }

            $count = count($batch);

            foreach ($batch as $request) {
                $lastId = $request->getId();

                $this->entityManager->removeEntity($request);
            }

            if ($count < self::BATCH_SIZE) {
                break;
            }
        }
    }
}
