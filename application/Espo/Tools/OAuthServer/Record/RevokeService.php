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

namespace Espo\Tools\OAuthServer\Record;

use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\Tools\OAuthServer\Entities\AccessToken;
use Espo\Tools\OAuthServer\Entities\AuthorizationCode;
use Espo\Tools\OAuthServer\Entities\RefreshToken;
use Espo\Tools\OAuthServer\Record\RevokeService\Params;
use RuntimeException;

/**
 * @internal
 */
class RevokeService
{
    private const int BATCH_SIZE = 200;

    public function __construct(
        private EntityManager $entityManager,
    ) {}

    /**
     * @internal
     */
    public function revoke(Params $params): void
    {
        $where = $this->prepareWhere($params);
        $isSingleUser = $params->userId !== null || $params->userName !== null;

        $this->entityManager->getTransactionManager()->run(
            function () use ($where, $params, $isSingleUser): void {
                if ($isSingleUser) {
                    // Canonical User -> AuthToken -> AC -> RT -> AT lock order serializes
                    // single-user revocation ahead of concurrent authorizeComplete() FOR SHARE.
                    $this->lockTargetUsersForUpdate($params, $where);
                } elseif ($params->adminOnly) {
                    // Canonical User -> AC -> RT -> AT lock order prevents AB-BA deadlocks
                    // with concurrent User saves / authorizeComplete() when INNER JOIN user
                    // runs with FOR UPDATE on token tables.
                    $this->lockAdminUsersForUpdate();
                }

                $this->revokeAuthorizationCodes($where, $params->adminOnly);
                $this->revokeRefreshTokens($where, $params->adminOnly);
                // Verification sweep on RefreshToken strictly BEFORE touching AccessToken:
                // preserves canonical AC -> RT -> AT lock DAG (ZERO AT -> RT back-edge with
                // concurrent RefreshTokenGrant) and covers all modes (single-user, adminOnly,
                // and global revocation) to catch concurrently rotated earlier-ID RT2.
                $this->revokeRefreshTokens($where, $params->adminOnly);
                $this->revokeAccessTokens($where, $params->adminOnly);
                // Same-table AccessToken verification sweep (AT -> AT only, strictly after all
                // AC and RT rows are locked/revoked) catches any concurrently committed AT2.
                $this->revokeAccessTokens($where, $params->adminOnly);
            }
        );
    }

    /**
     * @param array<string, mixed> $resolvedWhere
     */
    private function lockTargetUsersForUpdate(Params $params, array $resolvedWhere = []): void
    {
        $userWhere = [];

        if (isset($resolvedWhere['userId']) && is_string($resolvedWhere['userId'])) {
            $userWhere[Attribute::ID] = $resolvedWhere['userId'];
        } elseif ($params->userId !== null) {
            $userWhere[Attribute::ID] = $params->userId;
        } elseif ($params->userName !== null) {
            $userWhere[User::FIELD_USER_NAME] = $params->userName;
        }

        if ($userWhere === []) {
            return;
        }

        $lockQuery = SelectBuilder::create()
            ->from(User::ENTITY_TYPE)
            ->select([Attribute::ID])
            ->where($userWhere)
            ->withDeleted()
            ->order(Attribute::ID)
            ->forUpdate()
            ->build();

        $targetUsers = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->clone($lockQuery)
            ->find();

        foreach ($targetUsers as $_) {
            // Drain SthCollection cursor cleanly to release statement handle before token queries.
        }
    }

    private function lockAdminUsersForUpdate(): void
    {
        $lockQuery = SelectBuilder::create()
            ->from(User::ENTITY_TYPE)
            ->select([Attribute::ID])
            ->where([
                User::FIELD_TYPE => [
                    User::TYPE_ADMIN,
                    User::TYPE_SUPER_ADMIN,
                ],
            ])
            ->withDeleted()
            ->order(Attribute::ID)
            ->forUpdate()
            ->build();

        $adminUsers = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->clone($lockQuery)
            ->find();

        foreach ($adminUsers as $_) {
            // Drain SthCollection cursor cleanly to release statement handle before token queries.
        }
    }

    /**
     * @param array<string, mixed> $where
     */
    private function revokeAuthorizationCodes(array $where, bool $adminOnly): void
    {
        $repository = $this->entityManager->getRDBRepositoryByClass(AuthorizationCode::class);
        $lastId = null;

        while (true) {
            $builder = $repository
                ->select([Attribute::ID, AuthorizationCode::FIELD_STATUS])
                ->where([
                    AuthorizationCode::FIELD_STATUS => AuthorizationCode::STATUS_ACTIVE,
                ])
                ->where($where);

            if ($adminOnly) {
                $builder = $builder->join(AuthorizationCode::FIELD_USER);
            }

            if ($lastId !== null) {
                $builder = $builder->where([Attribute::ID . '>' => $lastId]);
            }

            $batch = [];

            foreach (
                $builder
                    ->order(Attribute::ID)
                    ->limit(0, self::BATCH_SIZE)
                    ->forUpdate()
                    ->find() as $code
            ) {
                $batch[] = $code;
            }

            $count = count($batch);

            foreach ($batch as $code) {
                $lastId = $code->getId();

                $code->setRevoked();

                $this->entityManager->saveEntity($code);
            }

            if ($count < self::BATCH_SIZE) {
                break;
            }
        }
    }

    /**
     * @param array<string, mixed> $where
     */
    private function revokeRefreshTokens(array $where, bool $adminOnly): void
    {
        $repository = $this->entityManager->getRDBRepositoryByClass(RefreshToken::class);
        $lastId = null;

        while (true) {
            $builder = $repository
                ->select([Attribute::ID, RefreshToken::FIELD_STATUS])
                ->where([
                    RefreshToken::FIELD_STATUS => RefreshToken::STATUS_ACTIVE,
                ])
                ->where($where);

            if ($adminOnly) {
                $builder = $builder->join(RefreshToken::FIELD_USER);
            }

            if ($lastId !== null) {
                $builder = $builder->where([Attribute::ID . '>' => $lastId]);
            }

            $batch = [];

            foreach (
                $builder
                    ->order(Attribute::ID)
                    ->limit(0, self::BATCH_SIZE)
                    ->forUpdate()
                    ->find() as $token
            ) {
                $batch[] = $token;
            }

            $count = count($batch);

            foreach ($batch as $token) {
                $lastId = $token->getId();

                $token->setRevoked();

                $this->entityManager->saveEntity($token);
            }

            if ($count < self::BATCH_SIZE) {
                break;
            }
        }
    }

    /**
     * @param array<string, mixed> $where
     */
    private function revokeAccessTokens(array $where, bool $adminOnly): void
    {
        $repository = $this->entityManager->getRDBRepositoryByClass(AccessToken::class);
        $lastId = null;

        while (true) {
            $builder = $repository
                ->select([Attribute::ID, AccessToken::FIELD_STATUS])
                ->where([
                    AccessToken::FIELD_STATUS => AccessToken::STATUS_ACTIVE,
                ])
                ->where($where);

            if ($adminOnly) {
                $builder = $builder->join(AccessToken::FIELD_USER);
            }

            if ($lastId !== null) {
                $builder = $builder->where([Attribute::ID . '>' => $lastId]);
            }

            $batch = [];

            foreach (
                $builder
                    ->order(Attribute::ID)
                    ->limit(0, self::BATCH_SIZE)
                    ->forUpdate()
                    ->find() as $token
            ) {
                $batch[] = $token;
            }

            $count = count($batch);

            foreach ($batch as $token) {
                $lastId = $token->getId();

                $token->setRevoked();

                $this->entityManager->saveEntity($token);
            }

            if ($count < self::BATCH_SIZE) {
                break;
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function prepareWhere(Params $params): array
    {
        $where = [];

        if ($params->userName !== null) {
            if ($params->adminOnly) {
                throw new RuntimeException("Parameter adminOnly cannot be used with username.");
            }

            if ($params->userId) {
                throw new RuntimeException("Parameter userId cannot be used with username.");
            }

            $user = $this->entityManager
                ->getRDBRepositoryByClass(User::class)
                ->where([
                    User::FIELD_USER_NAME => $params->userName
                ])
                ->findOne();

            if (!$user) {
                throw new RuntimeException("User not found.");
            }

            $where[RefreshToken::FIELD_USER . 'Id'] = $user->getId();
        }

        if ($params->userId !== null) {
            if ($params->adminOnly) {
                throw new RuntimeException("Parameter adminOnly cannot be used with userId.");
            }

            $where[RefreshToken::FIELD_USER . 'Id'] = $params->userId;
        }

        if ($params->adminOnly) {
            $where[RefreshToken::FIELD_USER . '.' . User::FIELD_TYPE] = [
                User::TYPE_ADMIN,
                User::TYPE_SUPER_ADMIN,
            ];
        }

        return $where;
    }
}
