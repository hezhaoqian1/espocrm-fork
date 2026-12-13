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

namespace Espo\Tools\OAuthServer\League\Repositories;

use Espo\Core\Field\DateTime;
use Espo\Core\Field\Link;
use Espo\Core\Name\Field;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Tools\OAuthServer\Entities\AuthorizationCode;
use Espo\Tools\OAuthServer\League\Entities\AuthCodeEntity;
use Espo\Tools\OAuthServer\Repository\AuthorizationCodeRepository;
use Espo\Tools\OAuthServer\Repository\ClientRepository as ClientRepository;
use Espo\Tools\OAuthServer\Utils\IdentifierHasher;
use InvalidArgumentException;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use RuntimeException;
use SensitiveParameter;

class AuthCodeRepository implements AuthCodeRepositoryInterface
{
    public function __construct(
        private EntityManager $entityManager,
        private AuthorizationCodeRepository $repository,
        private ClientRepository $clientRepository,
        private IdentifierHasher $hasher,
    ) {}

    public function getNewAuthCode(): AuthCodeEntity
    {
        return new AuthCodeEntity();
    }

    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $entity = $this->entityManager->getRDBRepositoryByClass(AuthorizationCode::class)->getNew();

        $userId = $authCodeEntity->getUserIdentifier();

        if (!is_string($userId)) {
            throw new InvalidArgumentException("User ID must be string.");
        }

        $scopes = array_map(fn ($scope) => $scope->getIdentifier(), $authCodeEntity->getScopes());

        $redirectUri = $authCodeEntity->getRedirectUri() ?? throw new InvalidArgumentException("No redirect URI");

        $clientId = $authCodeEntity->getClient()->getIdentifier();

        $client = $this->clientRepository->getActiveByIdentifier($clientId);

        if (!$client) {
            throw new RuntimeException("Client not found.");
        }

        $hash = $this->hasher->hash($authCodeEntity->getIdentifier());

        $entity
            ->setClient($client)
            ->setHash($hash)
            ->setUser(Link::create($userId))
            ->setScopes($scopes)
            ->setRedirectUri($redirectUri)
            ->setExpiresAt(DateTime::fromDateTime($authCodeEntity->getExpiryDateTime()));

        $this->entityManager->saveEntity($entity);
    }

    /**
     * @throws OAuthServerException
     */
    public function revokeAuthCode(#[SensitiveParameter] string $codeId): void
    {
        $hash = $this->hasher->hash($codeId);

        $query = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(AuthorizationCode::ENTITY_TYPE)
            ->set([
                AuthorizationCode::FIELD_STATUS => AuthorizationCode::STATUS_REVOKED,
                Field::MODIFIED_AT => DateTime::createNow()->toString(),
            ])
            ->where([
                AuthorizationCode::FIELD_HASH => $hash,
                AuthorizationCode::FIELD_STATUS => AuthorizationCode::STATUS_ACTIVE,
                Attribute::DELETED => false,
            ])
            ->build();

        $sth = $this->entityManager->getQueryExecutor()->execute($query);

        if ($sth->rowCount() !== 1) {
            throw OAuthServerException::invalidGrant('Authorization code has already been used or revoked.');
        }
    }

    public function isAuthCodeRevoked(#[SensitiveParameter] string $codeId): bool
    {
        if ($this->entityManager->getTransactionManager()->getLevel() > 0) {
            $hash = $this->hasher->hash($codeId);

            $entity = $this->entityManager
                ->getRDBRepositoryByClass(AuthorizationCode::class)
                ->select([Attribute::ID, AuthorizationCode::FIELD_STATUS])
                ->where([
                    AuthorizationCode::FIELD_HASH => $hash,
                    AuthorizationCode::FIELD_STATUS => AuthorizationCode::STATUS_ACTIVE,
                ])
                ->forUpdate()
                ->findOne();
        } else {
            $entity = $this->repository->getActiveByIdentifier($codeId);
        }

        if (!$entity) {
            return true;
        }

        // Intentionally.
        return !$entity->isActive();
    }
}
