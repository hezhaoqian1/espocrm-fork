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

namespace Espo\Modules\Crm\Tools\MassEmail;

use Espo\Core\Name\Field;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Id\DefaultRecordIdGenerator;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Log;
use Espo\Modules\Crm\Entities\Campaign;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\Entities\EmailAddress;
use Espo\Modules\Crm\Entities\MassEmail;
use Espo\Modules\Crm\Entities\EmailQueueItem;
use Espo\Core\Exceptions\Error;
use Espo\ORM\EntityManager;
use Espo\Core\Utils\Metadata;
use PDO;
use stdClass;

class QueueCreator
{
    private const ERASED_PREFIX = 'ERASED:';
    private const int BATCH_SIZE = 500;

    /** @var string[] */
    protected array $targetLinkList;

    public function __construct(
        protected EntityManager $entityManager,
        private Metadata $metadata,
        private Log $log,
        private ?RecordIdGenerator $idGenerator = null,
    ) {
        $this->targetLinkList = $this->metadata->get(['scopes', 'TargetList', 'targetLinkList']) ?? [];
    }

    private function cleanupQueueItems(MassEmail $massEmail): void
    {
        $delete = $this->entityManager
            ->getQueryBuilder()
            ->delete()
            ->from(EmailQueueItem::ENTITY_TYPE)
            ->where([
                 'massEmailId' => $massEmail->getId(),
                 'status' => [
                     EmailQueueItem::STATUS_PENDING,
                     EmailQueueItem::STATUS_FAILED,
                ],
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($delete);
    }

    /**
     * @param iterable<Entity> $additionalTargetList
     * @throws Error
     */
    public function create(MassEmail $massEmail, bool $isTest = false, iterable $additionalTargetList = []): void
    {
        if (!$isTest && $massEmail->getStatus() !== MassEmail::STATUS_PENDING) {
            throw new Error("Mass Email {$massEmail->getId()} should has status 'Pending'.");
        }

        $campaign = $massEmail->getCampaign();

        if ($this->toSkipAsInactive($campaign, $isTest)) {
            $this->log->notice("Skipping mass email {id} queue creation for inactive campaign.", [
                'id' => $massEmail->getId(),
            ]);

            return;
        }

        $withOptedOut = $campaign?->getType() === Campaign::TYPE_INFORMATIONAL_EMAIL;

        if (!$isTest) {
            $this->cleanupQueueItems($massEmail);
        }

        $itemList = [];

        if (!$isTest) {
            $itemList = $this->getItemList($massEmail, $withOptedOut);
        }

        foreach ($additionalTargetList as $record) {
            $item = $record->getValueMap();

            $item->entityType = $record->getEntityType();

            $itemList[] = $item;
        }

        /** @var list<array{item: stdClass, emailLower: string}> $candidateList */
        $candidateList = [];
        /** @var array<string, string> $uniqueLowerMap */
        $uniqueLowerMap = [];

        foreach ($itemList as $item) {
            $emailAddress = $item->emailAddress ?? null;

            if (!is_string($emailAddress) || !$emailAddress) {
                continue;
            }

            if (str_starts_with($emailAddress, self::ERASED_PREFIX)) {
                continue;
            }

            $emailLower = mb_strtolower($emailAddress, 'UTF-8');
            $emailAsciiLower = strtolower($emailAddress);

            $candidateList[] = [
                'item' => $item,
                'emailLower' => $emailLower,
            ];

            $uniqueLowerMap["\0" . $emailLower] = $emailLower;

            if ($emailAsciiLower !== $emailLower) {
                $uniqueLowerMap["\0" . $emailAsciiLower] = $emailAsciiLower;
            }
        }

        if ($candidateList !== []) {
            $emailAddressStatusMap = $this->loadEmailAddressStatusMap(array_values($uniqueLowerMap));

            $massEmailId = $massEmail->getId();
            $now = DateTimeUtil::getSystemNowString();
            $idGenerator = null;
            $mapper = null;
            /** @var EntityCollection<EmailQueueItem> $batch */
            $batch = new EntityCollection([], EmailQueueItem::ENTITY_TYPE);

            foreach ($candidateList as $candidate) {
                $status = $emailAddressStatusMap["\0" . $candidate['emailLower']] ?? null;

                if ($status !== null && !$withOptedOut && $status['optOut']) {
                    continue;
                }

                if ($status !== null && $status['invalid']) {
                    continue;
                }

                $item = $candidate['item'];

                /** @var EmailQueueItem $queueItem */
                $queueItem = $this->entityManager->getNewEntity(EmailQueueItem::ENTITY_TYPE);

                $data = [
                    'massEmailId' => $massEmailId,
                    'status' => EmailQueueItem::STATUS_PENDING,
                    'targetId' => $item->id,
                    'targetType' => $item->entityType,
                    'isTest' => $isTest,
                ];

                if (!$queueItem->has(Attribute::ID)) {
                    $idGenerator ??= $this->getIdGenerator();
                    $data[Attribute::ID] = $idGenerator->generate();
                }

                if ($queueItem->hasAttribute(Field::CREATED_AT)) {
                    $data[Field::CREATED_AT] = $now;
                }

                if ($queueItem->hasAttribute(Attribute::DELETED)) {
                    $data[Attribute::DELETED] = false;
                }

                if ($queueItem->hasAttribute('attemptCount') && !$queueItem->has('attemptCount')) {
                    $data['attemptCount'] = 0;
                }

                $queueItem->setMultiple($data);

                $batch->append($queueItem);

                if (count($batch) >= self::BATCH_SIZE) {
                    $mapper ??= $this->entityManager->getMapper();
                    $mapper->massInsert($batch);

                    /** @var EntityCollection<EmailQueueItem> $batch */
                    $batch = new EntityCollection([], EmailQueueItem::ENTITY_TYPE);
                }
            }

            if (count($batch) > 0) {
                $mapper ??= $this->entityManager->getMapper();
                $mapper->massInsert($batch);
            }
        }

        if ($isTest) {
            return;
        }

        $massEmail->setStatus(MassEmail::STATUS_IN_PROCESS);

        if ($itemList === []) {
            $massEmail->setStatus(MassEmail::STATUS_COMPLETE);
        }

        $this->entityManager->saveEntity($massEmail);
    }

    private function getIdGenerator(): RecordIdGenerator
    {
        return $this->idGenerator ??= new DefaultRecordIdGenerator($this->metadata);
    }

    /**
     * @param list<string> $lowerAddressList
     * @return array<string, array{optOut: bool, invalid: bool}>
     */
    private function loadEmailAddressStatusMap(array $lowerAddressList): array
    {
        if ($lowerAddressList === []) {
            return [];
        }

        /** @var array<string, array{optOut: bool, invalid: bool}> $statusMap */
        $statusMap = [];

        foreach (array_chunk($lowerAddressList, self::BATCH_SIZE) as $chunk) {
            $query = $this->entityManager
                ->getQueryBuilder()
                ->select()
                ->from(EmailAddress::ENTITY_TYPE)
                ->select(['lower', 'optOut', 'invalid'])
                ->where([
                    'lower' => $chunk,
                    Attribute::DELETED => false,
                ])
                ->build();

            $sth = $this->entityManager->getQueryExecutor()->execute($query);

            while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
                $rowLower = $row['lower'] ?? null;

                if (!is_scalar($rowLower)) {
                    continue;
                }

                $lower = mb_strtolower((string) $rowLower, 'UTF-8');

                if ($lower === '') {
                    continue;
                }

                $key = "\0" . $lower;
                $optOut = self::normalizeBool($row['optOut'] ?? false);
                $invalid = self::normalizeBool($row['invalid'] ?? false);

                if (array_key_exists($key, $statusMap)) {
                    $statusMap[$key]['optOut'] = $statusMap[$key]['optOut'] || $optOut;
                    $statusMap[$key]['invalid'] = $statusMap[$key]['invalid'] || $invalid;

                    continue;
                }

                $statusMap[$key] = [
                    'optOut' => $optOut,
                    'invalid' => $invalid,
                ];
            }
        }

        return $statusMap;
    }

    private static function normalizeBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value !== 0;
        }

        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 't'], true);
        }

        return (bool) $value;
    }

    private function toSkipAsInactive(?Campaign $campaign, bool $isTest): bool
    {
        return !$isTest &&
            $campaign &&
            $campaign->getStatus() === Campaign::STATUS_INACTIVE;
    }

    /**
     * @return stdClass[]
     */
    private function getItemList(MassEmail $massEmail, bool $withOptedOut): array
    {
        $metTargetHash = [];
        $metEmailAddressHash = [];

        $itemList = [];

        foreach ($massEmail->getExcludingTargetLists() as $excludingTargetList) {
            foreach ($this->targetLinkList as $link) {
                $targets = $this->entityManager
                    ->getRelation($excludingTargetList, $link)
                    ->sth()
                    ->select([Attribute::ID, Field::EMAIL_ADDRESS])
                    ->find();

                foreach ($targets as $target) {
                    $hashId = "\0" . $target->getEntityType() . "\0" . $target->getId();

                    $metTargetHash[$hashId] = true;

                    $emailAddress = $target->get(Field::EMAIL_ADDRESS);

                    if (is_string($emailAddress) && $emailAddress) {
                        $metEmailAddressHash["\0" . mb_strtolower($emailAddress, 'UTF-8')] = true;
                    }
                }
            }
        }

        foreach ($massEmail->getTargetLists() as $targetList) {
            foreach ($this->targetLinkList as $link) {
                $where = [];

                if (!$withOptedOut) {
                    $where = ['@relation.optedOut' => false];
                }

                $records = $this->entityManager
                    ->getRelation($targetList, $link)
                    ->select([Attribute::ID, Field::EMAIL_ADDRESS])
                    ->sth()
                    ->where($where)
                    ->find();

                foreach ($records as $record) {
                    $hashId = "\0" . $record->getEntityType() . "\0" . $record->getId();

                    $emailAddress = $record->get(Field::EMAIL_ADDRESS);

                    if (!is_string($emailAddress) || !$emailAddress) {
                        continue;
                    }

                    $emailKey = "\0" . mb_strtolower($emailAddress, 'UTF-8');

                    if (isset($metEmailAddressHash[$emailKey])) {
                        continue;
                    }

                    if (isset($metTargetHash[$hashId])) {
                        continue;
                    }

                    $item = $record->getValueMap();

                    $item->entityType = $record->getEntityType();

                    $itemList[] = $item;

                    $metTargetHash[$hashId] = true;
                    $metEmailAddressHash[$emailKey] = true;
                }
            }
        }

        return $itemList;
    }
}
