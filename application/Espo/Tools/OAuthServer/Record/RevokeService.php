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
        $this->validateParams($params);

        $this->entityManager->getTransactionManager()->run(
            function () use ($params): void {
                /** @var list<array<string, mixed>> $whereChunks */
                $whereChunks = [];

                if ($params->userName !== null) {
                    $userIds = $this->lockTargetUsersForUpdate($params);

                    if ($userIds === []) {
                        throw new RuntimeException("User not found.");
                    }

                    foreach (array_chunk($userIds, self::BATCH_SIZE) as $chunk) {
                        $whereChunks[] = [
                            RefreshToken::FIELD_USER . 'Id' => count($chunk) === 1 ? $chunk[0] : $chunk,
                        ];
                    }
                } elseif ($params->userId !== null) {
                    $where = [RefreshToken::FIELD_USER . 'Id' => $params->userId];
                    // Canonical User -> AuthToken -> AC -> RT -> AT lock order serializes
                    // single-user revocation ahead of concurrent authorizeComplete() FOR SHARE.
                    $this->lockTargetUsersForUpdate($params, $where);
                    $whereChunks[] = $where;
                } elseif ($params->adminOnly) {
                    // Canonical User -> AC -> RT -> AT lock order with locked admin userIds
                    // avoids FOR UPDATE on INNER JOIN user (zero PG join lock inversion).
                    $adminUserIds = $this->lockAdminUsersForUpdate();

                    if ($adminUserIds === []) {
                        return;
                    }

                    foreach (array_chunk($adminUserIds, self::BATCH_SIZE) as $chunk) {
                        $whereChunks[] = [
                            RefreshToken::FIELD_USER . 'Id' => $chunk,
                        ];
                    }
                } else {
                    // Global revoke locks all User rows in ascending-ID order FIRST so concurrent
                    // authorizeComplete() and concurrent RevokeService calls serialize at User
                    // (zero new AC escape and zero same-table Pass 1 -> Pass 2 deadlock).
                    $this->lockAllUsersForUpdate();
                    $whereChunks[] = [];
                }

                foreach ($whereChunks as $where) {
                    $this->revokeAuthorizationCodes($where);
                }

                foreach ($whereChunks as $where) {
                    $this->revokeRefreshTokens($where);
                }

                // Verification sweep on RefreshToken strictly BEFORE touching AccessToken:
                // preserves canonical AC -> RT -> AT lock DAG (ZERO AT -> RT back-edge with
                // concurrent RefreshTokenGrant) and covers all modes (single-user, adminOnly,
                // and global revocation) to catch concurrently rotated earlier-ID RT2.
                foreach ($whereChunks as $where) {
                    $this->revokeRefreshTokens($where);
                }

                foreach ($whereChunks as $where) {
                    $this->revokeAccessTokens($where);
                }

                // Same-table AccessToken verification sweep (AT -> AT only, strictly after all
                // AC and RT rows are locked/revoked) catches any concurrently committed AT2.
                foreach ($whereChunks as $where) {
                    $this->revokeAccessTokens($where);
                }
            }
        );
    }

    /**
     * @param array<string, mixed> $resolvedWhere
     * @return list<string>
     */
    private function lockTargetUsersForUpdate(Params $params, array $resolvedWhere = []): array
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
            return [];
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

        $userIds = [];

        foreach ($targetUsers as $user) {
            $userIds[] = $user->getId();
        }

        return $userIds;
    }

    /**
     * @return list<string>
     */
    private function lockAdminUsersForUpdate(): array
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

        $adminUserIds = [];

        foreach ($adminUsers as $user) {
            $adminUserIds[] = $user->getId();
        }

        return $adminUserIds;
    }

    private function lockAllUsersForUpdate(): void
    {
        $lockQuery = SelectBuilder::create()
            ->from(User::ENTITY_TYPE)
            ->select([Attribute::ID])
            ->withDeleted()
            ->order(Attribute::ID)
            ->forUpdate()
            ->build();

        $allUsers = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->clone($lockQuery)
            ->find();

        foreach ($allUsers as $_) {
            // Drain SthCollection cursor cleanly to release statement handle before token queries.
        }
    }

    /**
     * @param array<string, mixed> $where
     */
    private function revokeAuthorizationCodes(array $where): void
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
    private function revokeRefreshTokens(array $where): void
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
    private function revokeAccessTokens(array $where): void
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

    private function validateParams(Params $params): void
    {
        if ($params->userName !== null) {
            if ($params->adminOnly) {
                throw new RuntimeException("Parameter adminOnly cannot be used with username.");
            }

            if ($params->userId) {
                throw new RuntimeException("Parameter userId cannot be used with username.");
            }
        }

        if ($params->userId !== null && $params->adminOnly) {
            throw new RuntimeException("Parameter adminOnly cannot be used with userId.");
        }
    }
}
