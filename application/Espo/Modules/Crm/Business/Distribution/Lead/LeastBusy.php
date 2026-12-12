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

namespace Espo\Modules\Crm\Business\Distribution\Lead;

use Espo\Modules\Crm\Entities\Lead;
use Espo\ORM\EntityManager;

use Espo\Entities\User;
use Espo\Entities\Team;
use PDO;

class LeastBusy
{
    private const int BATCH_SIZE = 500;

    /**
     * @var EntityManager
     */
    protected $entityManager;

    public function __construct(EntityManager $entityManager)
    {
        $this->entityManager = $entityManager;
    }

    /**
     * @param Team $team
     * @param ?string $targetUserPosition
     * @return ?User
     */
    public function getUser($team, $targetUserPosition = null)
    {
        $where = [
            'isActive' => true,
        ];

        if (!empty($targetUserPosition)) {
            $where['@relation.role'] = $targetUserPosition;
        }

        /**
         * @var \Espo\ORM\Collection<User> $userList
         */
        $userList = $this->entityManager
            ->getRDBRepository(Team::ENTITY_TYPE)
            ->getRelation($team, 'users')
            ->where($where)
            ->order('id')
            ->find();

        /** @var array<string, User> $usersByKey */
        $usersByKey = [];
        /** @var list<string> $userIdList */
        $userIdList = [];
        /** @var array<string, int> $countByKey */
        $countByKey = [];

        foreach ($userList as $user) {
            $userId = $user->getId();
            $key = "\0" . $userId;

            if (array_key_exists($key, $usersByKey)) {
                continue;
            }

            $usersByKey[$key] = $user;
            $userIdList[] = $userId;
            $countByKey[$key] = 0;
        }

        if ($usersByKey === []) {
            return null;
        }

        if (count($usersByKey) === 1) {
            return $usersByKey[array_key_first($usersByKey)];
        }

        $queryBuilder = $this->entityManager->getQueryBuilder();
        $queryExecutor = $this->entityManager->getQueryExecutor();
        $excludedStatuses = [
            Lead::STATUS_CONVERTED,
            Lead::STATUS_RECYCLED,
            Lead::STATUS_DEAD,
        ];

        foreach (array_chunk($userIdList, self::BATCH_SIZE) as $chunk) {
            /** @var array<string, true> $chunkKeySet */
            $chunkKeySet = [];
            /** @var array<string, list<string>> $chunkFoldedToKeys */
            $chunkFoldedToKeys = [];

            foreach ($chunk as $uid) {
                $uidKey = "\0" . $uid;
                $chunkKeySet[$uidKey] = true;
                $chunkFoldedToKeys["\0" . mb_strtolower(rtrim($uid, ' '), 'UTF-8')][] = $uidKey;
            }

            $query = $queryBuilder
                ->select()
                ->from(Lead::ENTITY_TYPE)
                ->select(['assignedUserId', ['COUNT:(id)', 'count']])
                ->where([
                    'assignedUserId' => $chunk,
                    'status!=' => $excludedStatuses,
                ])
                ->group('assignedUserId')
                ->build();

            $sth = $queryExecutor->execute($query);

            /** @var array<string, int> $chunkCounts */
            $chunkCounts = [];
            $needsChunkFallback = false;

            while ($row = $sth->fetch(PDO::FETCH_ASSOC)) {
                if (!is_array($row)) {
                    continue;
                }

                $assignedUserId = $row['assignedUserId'] ?? null;

                if (!is_string($assignedUserId) && !is_int($assignedUserId)) {
                    continue;
                }

                $assignedUserIdStr = (string) $assignedUserId;

                if ($assignedUserIdStr === '') {
                    continue;
                }

                $rowCount = (int) ($row['count'] ?? 0);
                $exactKey = "\0" . $assignedUserIdStr;

                if (isset($chunkKeySet[$exactKey])) {
                    $chunkCounts[$exactKey] = ($chunkCounts[$exactKey] ?? 0) + $rowCount;

                    continue;
                }

                $candidates = $chunkFoldedToKeys["\0" . mb_strtolower(rtrim($assignedUserIdStr, ' '), 'UTF-8')] ?? [];

                if (count($candidates) === 1) {
                    $chunkCounts[$candidates[0]] = ($chunkCounts[$candidates[0]] ?? 0) + $rowCount;

                    continue;
                }

                $needsChunkFallback = true;
                $sth->closeCursor();

                break;
            }

            if (!$needsChunkFallback) {
                foreach ($chunkCounts as $k => $cnt) {
                    $countByKey[$k] += $cnt;
                }

                continue;
            }

            // Conservative DB-native per-user fallback for unmatched AI/UCA/control-byte
            // or ambiguous non-exact folded GROUP BY keys.
            foreach ($chunk as $uid) {
                $countQuery = $queryBuilder
                    ->select()
                    ->from(Lead::ENTITY_TYPE)
                    ->select([['COUNT:(id)', 'count']])
                    ->where([
                        'assignedUserId' => $uid,
                        'status!=' => $excludedStatuses,
                    ])
                    ->build();

                $countSth = $queryExecutor->execute($countQuery);
                $countRow = $countSth->fetch(PDO::FETCH_ASSOC);
                $countSth->closeCursor();

                $countByKey["\0" . $uid] = is_array($countRow) ? (int) ($countRow['count'] ?? 0) : 0;
            }
        }

        $foundKey = null;
        $min = null;

        foreach ($countByKey as $key => $count) {
            if ($min === null || $count < $min) {
                $min = $count;
                $foundKey = $key;
            }
        }

        return $foundKey !== null ? $usersByKey[$foundKey] : null;
    }
}

