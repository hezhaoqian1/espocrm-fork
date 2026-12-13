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

namespace Espo\Tools\UserSecurity;

use Espo\Core\Authentication\AuthToken\Manager;
use Espo\Core\Di\EntityManagerAware;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\Tools\OAuthServer\Record\RevokeService;

/**
 * @internal
 */
class RevokeAuthenticationTokensService implements EntityManagerAware
{
    private ?EntityManager $entityManager = null;

    public function __construct(
        private Manager $authTokenManager,
        private RevokeService $oAuthRevokeService,
    ) {}

    public function setEntityManager(EntityManager $entityManager): void
    {
        $this->entityManager = $entityManager;
    }

    public function revokeAll(string $userId): void
    {
        $doRevoke = function () use ($userId): void {
            if ($this->entityManager !== null) {
                // Canonical User -> AuthToken -> AC -> RT -> AT lock order ensures atomic
                // AuthToken + OAuth2 revocation and blocks concurrent authorizeComplete().
                $lockQuery = SelectBuilder::create()
                    ->from(User::ENTITY_TYPE)
                    ->select([Attribute::ID])
                    ->where([Attribute::ID => $userId])
                    ->withDeleted()
                    ->forUpdate()
                    ->build();

                $this->entityManager
                    ->getRDBRepositoryByClass(User::class)
                    ->clone($lockQuery)
                    ->findOne();
            }

            $this->authTokenManager->inactivateAllForUser($userId);

            $this->oAuthRevokeService->revoke(new RevokeService\Params(userId: $userId));
        };

        if ($this->entityManager !== null) {
            $this->entityManager->getTransactionManager()->run($doRevoke);

            return;
        }

        $doRevoke();
    }
}
