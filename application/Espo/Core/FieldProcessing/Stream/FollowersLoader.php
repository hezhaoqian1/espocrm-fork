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

namespace Espo\Core\FieldProcessing\Stream;

use Espo\Core\Acl;
use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\Loader as LoaderInterface;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\StreamSubscription;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\Query\Part\Where\Exists as WhereExists;
use Espo\ORM\Query\Select;
use Espo\Tools\Stream\Service as StreamService;
use PDO;
use stdClass;

/**
 * @implements LoaderInterface<Entity>
 * @implements BatchLoader<Entity>
 */
class FollowersLoader implements LoaderInterface, BatchLoader
{
    private const FOLLOWERS_LIMIT = 6;
    private const int DEFAULT_ZERO_LIMIT = 200;
    private const int BATCH_SIZE = 500;
    private const int FOLLOWERS_UNION_CHUNK_SIZE = 50;
    private const string BRANCH_INDEX_ALIAS = '__branchIndex';

    public function __construct(
        private StreamService $streamService,
        private Metadata $metadata,
        private User $user,
        private Acl $acl,
        private Config $config,
        private ?EntityManager $entityManager = null,
    ) {}

    public function process(Entity $entity, Params $params): void
    {
        $this->processIsFollowed($entity);
        $this->processFollowers($entity);
    }

    /**
     * @param Entity[] $entityList
     */
    public function processBatch(array $entityList, Params $params): void
    {
        if ($entityList === []) {
            return;
        }

        if ($this->entityManager === null) {
            foreach ($entityList as $entity) {
                $this->process($entity, $params);
            }

            return;
        }

        $this->processIsFollowedBatch($entityList);
        $this->processFollowersBatch($entityList);
    }

    public function processIsFollowed(Entity $entity): void
    {
        if (!$entity->hasAttribute(Field::IS_FOLLOWED)) {
            return;
        }

        $isFollowed = $this->streamService->checkIsFollowed($entity);

        $entity->set(Field::IS_FOLLOWED, $isFollowed);
    }

    public function processFollowers(Entity $entity): void
    {
        if ($this->user->isPortal()) {
            return;
        }

        if (!$this->metadata->get(['scopes', $entity->getEntityType(), 'stream'])) {
            return;
        }

        if (!$this->acl->checkEntityStream($entity)) {
            return;
        }

        $limit = $this->config->get('recordFollowersLoadLimit') ?? self::FOLLOWERS_LIMIT;

        $data = $this->streamService->getEntityFollowers($entity, 0, $limit);

        $entity->set(Field::FOLLOWERS . 'Ids', $data['idList']);
        $entity->set(Field::FOLLOWERS . 'Names', $data['nameMap']);
    }

    /**
     * @param Entity[] $entityList
     */
    private function processIsFollowedBatch(array $entityList): void
    {
        if ($this->entityManager === null) {
            return;
        }

        $userId = $this->getCurrentUserId();

        /** @var array<string, list<array{Entity, string}>> $grouped */
        $grouped = [];
        /** @var array<string, array<string, string>> $requestedByType */
        $requestedByType = [];

        foreach ($entityList as $entity) {
            if (!$entity->hasAttribute(Field::IS_FOLLOWED) || !$entity->hasId()) {
                continue;
            }

            $rawId = $entity->get(Attribute::ID);

            if ((!is_string($rawId) && !is_int($rawId)) || (string) $rawId === '') {
                continue;
            }

            if ($userId === null) {
                $entity->set(Field::IS_FOLLOWED, false);

                continue;
            }

            $entityType = $entity->getEntityType();
            $id = (string) $rawId;
            $idKey = "\0" . $id;

            $grouped[$entityType][] = [$entity, $idKey];

            if (!isset($requestedByType[$entityType][$idKey])) {
                $requestedByType[$entityType][$idKey] = $id;
            }
        }

        if ($grouped === [] || $userId === null) {
            return;
        }

        $queryBuilder = $this->entityManager->getQueryBuilder();
        $queryExecutor = $this->entityManager->getQueryExecutor();

        foreach ($grouped as $entityType => $entities) {
            $requestedIdMap = $requestedByType[$entityType];
            /** @var array<string, true> $followedSet */
            $followedSet = [];

            foreach (array_chunk(array_values($requestedIdMap), self::BATCH_SIZE) as $chunk) {
                /** @var array<string, string> $chunkRequestedMap */
                $chunkRequestedMap = [];
                /** @var array<string, list<string>> $chunkFoldedMap */
                $chunkFoldedMap = [];

                foreach ($chunk as $chunkId) {
                    $chunkRequestedMap["\0" . $chunkId] = $chunkId;
                    $chunkFoldedMap["\0" . mb_strtolower(rtrim($chunkId, ' '), 'UTF-8')][] = $chunkId;
                }

                $query = $queryBuilder
                    ->select()
                    ->from(StreamSubscription::ENTITY_TYPE)
                    ->select(['entityId'])
                    ->where([
                        'userId' => $userId,
                        'entityType' => $entityType,
                        'entityId' => $chunk,
                    ])
                    ->build();

                $sth = $queryExecutor->execute($query);

                while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
                    $rawEntityId = $row['entityId'] ?? null;

                    if ((!is_string($rawEntityId) && !is_int($rawEntityId)) || (string) $rawEntityId === '') {
                        continue;
                    }

                    $matchedKey = $this->resolveMatchedEntityKey(
                        (string) $rawEntityId,
                        $chunkRequestedMap,
                        $chunkFoldedMap,
                    );

                    if ($matchedKey !== null) {
                        $followedSet[$matchedKey] = true;
                    }
                }
            }

            foreach ($entities as [$entity, $idKey]) {
                $entity->set(Field::IS_FOLLOWED, isset($followedSet[$idKey]));
            }
        }
    }

    /**
     * @param Entity[] $entityList
     */
    private function processFollowersBatch(array $entityList): void
    {
        if ($this->entityManager === null || $this->user->isPortal()) {
            return;
        }

        /** @var array<string, bool> $streamEnabledByType */
        $streamEnabledByType = [];
        /** @var array<string, list<array{Entity, string}>> $grouped */
        $grouped = [];
        /** @var array<string, array<string, string>> $requestedByType */
        $requestedByType = [];

        foreach ($entityList as $entity) {
            $entityType = $entity->getEntityType();

            if (!array_key_exists($entityType, $streamEnabledByType)) {
                $streamEnabledByType[$entityType] = (bool) $this->metadata->get(['scopes', $entityType, 'stream']);
            }

            if (!$streamEnabledByType[$entityType]) {
                continue;
            }

            if (!$this->acl->checkEntityStream($entity) || !$entity->hasId()) {
                continue;
            }

            $rawId = $entity->get(Attribute::ID);

            if ((!is_string($rawId) && !is_int($rawId)) || (string) $rawId === '') {
                continue;
            }

            $id = (string) $rawId;
            $idKey = "\0" . $id;

            $grouped[$entityType][] = [$entity, $idKey];

            if (!isset($requestedByType[$entityType][$idKey])) {
                $requestedByType[$entityType][$idKey] = $id;
            }
        }

        if ($grouped === []) {
            return;
        }

        $rawLimit = $this->config->get('recordFollowersLoadLimit') ?? self::FOLLOWERS_LIMIT;
        $limit = is_numeric($rawLimit) ? (int) $rawLimit : 0;

        if ($limit <= 0) {
            $limit = self::DEFAULT_ZERO_LIMIT;
        }

        $userId = $this->getCurrentUserId();
        $queryBuilder = $this->entityManager->getQueryBuilder();
        $queryExecutor = $this->entityManager->getQueryExecutor();

        foreach ($grouped as $entityType => $entities) {
            $requestedIdMap = $requestedByType[$entityType];
            /** @var array<string, array{idList: list<string>, nameMap: stdClass}> $followersByKey */
            $followersByKey = [];
            /** @var array<string, array<string, true>> $seenFollowersByKey */
            $seenFollowersByKey = [];

            foreach (array_chunk(array_values($requestedIdMap), self::FOLLOWERS_UNION_CHUNK_SIZE) as $chunk) {
                /** @var list<Select> $branchQueries */
                $branchQueries = [];

                foreach ($chunk as $branchIndex => $targetEntityId) {
                    $subscriptionSubSelect = $queryBuilder
                        ->select()
                        ->from(StreamSubscription::ENTITY_TYPE, 'subscription')
                        ->select(Expr::value(1))
                        ->where([
                            'subscription.userId=:' => 'user.id',
                            'subscription.entityId' => $targetEntityId,
                            'subscription.entityType' => $entityType,
                        ])
                        ->build();

                    $branchBuilder = $queryBuilder
                        ->select()
                        ->from(User::ENTITY_TYPE, 'user')
                        ->select([
                            Selection::create(Expr::value($branchIndex), self::BRANCH_INDEX_ALIAS),
                            Attribute::ID,
                            Field::NAME,
                            'userName',
                        ])
                        ->where([
                            User::ATTR_IS_ACTIVE => true,
                        ])
                        ->where(WhereExists::create($subscriptionSubSelect));

                    if ($userId !== null) {
                        $branchBuilder->order(
                            Order::createByPositionInList(Expr::column(Attribute::ID), [$userId])
                        );
                    }

                    $branchBuilder
                        ->order(Field::NAME)
                        ->limit(0, $limit);

                    $branchQueries[] = $branchBuilder->build();
                }

                if (count($branchQueries) === 1) {
                    $query = $branchQueries[0];
                } else {
                    $unionBuilder = $queryBuilder->union()->all();

                    foreach ($branchQueries as $branchQuery) {
                        $unionBuilder->query($branchQuery);
                    }

                    $query = $unionBuilder->build();
                }

                $sth = $queryExecutor->execute($query);

                while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
                    $rawBranchIndex = $row[self::BRANCH_INDEX_ALIAS] ?? null;
                    $rawFollowerId = $row[Attribute::ID] ?? null;

                    if (is_int($rawBranchIndex)) {
                        $branchIndex = $rawBranchIndex;
                    } elseif (is_string($rawBranchIndex) && ctype_digit($rawBranchIndex)) {
                        $branchIndex = (int) $rawBranchIndex;
                    } else {
                        continue;
                    }

                    if (!isset($chunk[$branchIndex])) {
                        continue;
                    }

                    if (!is_string($rawFollowerId) && !is_int($rawFollowerId)) {
                        continue;
                    }

                    $followerId = (string) $rawFollowerId;

                    if ($followerId === '') {
                        continue;
                    }

                    $matchedKey = "\0" . $chunk[$branchIndex];

                    if (!isset($followersByKey[$matchedKey])) {
                        $followersByKey[$matchedKey] = [
                            'idList' => [],
                            'nameMap' => (object) [],
                        ];
                    }

                    if (count($followersByKey[$matchedKey]['idList']) >= $limit) {
                        continue;
                    }

                    $followerKey = "\0" . $followerId;

                    if (isset($seenFollowersByKey[$matchedKey][$followerKey])) {
                        continue;
                    }

                    $seenFollowersByKey[$matchedKey][$followerKey] = true;

                    $name = $row[Field::NAME] ?? null;

                    if (!is_scalar($name) || (string) $name === '') {
                        $userName = $row['userName'] ?? null;

                        if (is_scalar($userName) && (string) $userName !== '') {
                            $name = (string) $userName;
                        }
                    }

                    $followersByKey[$matchedKey]['idList'][] = $followerId;
                    $followersByKey[$matchedKey]['nameMap']->$followerId = is_scalar($name) ? (string) $name : null;
                }
            }

            foreach ($entities as [$entity, $idKey]) {
                $data = $followersByKey[$idKey] ?? null;

                $entity->set(Field::FOLLOWERS . 'Ids', $data !== null ? $data['idList'] : []);
                $entity->set(Field::FOLLOWERS . 'Names', $data !== null ? clone $data['nameMap'] : (object) []);
            }
        }
    }

    private function getCurrentUserId(): ?string
    {
        if (!$this->user->hasId()) {
            return null;
        }

        $rawUserId = $this->user->get(Attribute::ID);

        if ((!is_string($rawUserId) && !is_int($rawUserId)) || (string) $rawUserId === '') {
            return null;
        }

        return (string) $rawUserId;
    }

    /**
     * @param array<string, string> $requestedIdMap
     * @param array<string, list<string>> $foldedRequestedMap
     */
    private function resolveMatchedEntityKey(
        string $returnedId,
        array $requestedIdMap,
        array $foldedRequestedMap,
    ): ?string {
        $exactKey = "\0" . $returnedId;

        if (isset($requestedIdMap[$exactKey])) {
            return $exactKey;
        }

        $foldedKey = "\0" . mb_strtolower(rtrim($returnedId, ' '), 'UTF-8');
        $candidates = $foldedRequestedMap[$foldedKey] ?? [];

        if (count($candidates) === 1) {
            return "\0" . $candidates[0];
        }

        return null;
    }
}
