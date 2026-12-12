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

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\InjectableFactory;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Id\DefaultRecordIdGenerator;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Log;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Campaign;
use Espo\Modules\Crm\Entities\TargetList;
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
use RuntimeException;
use stdClass;
use Throwable;

class QueueCreator implements InjectableFactoryAware
{
    private const ERASED_PREFIX = 'ERASED:';
    private const int BATCH_SIZE = 500;

    private ?InjectableFactory $injectableFactory = null;

    /** @var string[] */
    protected array $targetLinkList;

    public function __construct(
        protected EntityManager $entityManager,
        private Metadata $metadata,
        private Log $log,
        private ?UserAclManagerProvider $userAclManagerProvider = null,
        private ?SelectBuilderFactory $selectBuilderFactory = null,
        private ?RecordIdGenerator $idGenerator = null,
    ) {
        $this->targetLinkList = $this->metadata->get(['scopes', 'TargetList', 'targetLinkList']) ?? [];
    }

    public function setInjectableFactory(InjectableFactory $injectableFactory): void
    {
        $this->injectableFactory = $injectableFactory;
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
    public function create(
        MassEmail $massEmail,
        bool $isTest = false,
        iterable $additionalTargetList = [],
        ?User $user = null,
    ): void {
        if ($isTest) {
            $this->createTestItems($massEmail, $additionalTargetList, $user);

            return;
        }

        if ($massEmail->getStatus() !== MassEmail::STATUS_PENDING) {
            throw new Error("Mass Email {$massEmail->getId()} should has status 'Pending'.");
        }

        $campaign = $massEmail->getCampaign();

        if ($this->toSkipAsInactive($campaign, false)) {
            $this->log->notice("Skipping mass email {id} queue creation for inactive campaign.", [
                'id' => $massEmail->getId(),
            ]);

            return;
        }

        $claimState = new stdClass();
        $claimState->claimed = false;

        try {
            $this->entityManager->getTransactionManager()->run(
                function () use ($massEmail, $additionalTargetList, $user, $claimState): void {
                    $locked = $this->entityManager
                        ->getRDBRepositoryByClass(MassEmail::class)
                        ->forUpdate()
                        ->where([
                            Attribute::ID => $massEmail->getId(),
                            'status' => MassEmail::STATUS_PENDING,
                            Attribute::DELETED => false,
                        ])
                        ->findOne();

                    if (!$locked) {
                        return;
                    }

                    $claimState->claimed = true;

                    $actorContext = $this->resolveAuthorizedActor($locked, $user);

                    if ($actorContext === null) {
                        $this->markMassEmailFailed($locked);
                        $massEmail->setStatus(MassEmail::STATUS_FAILED);

                        $this->log->warning(
                            "Mass Email {id} queue creation blocked: acting user is missing, inactive, or lacks required ACL.",
                            ['id' => $locked->getId()]
                        );

                        return;
                    }

                    [$actingUser, $aclManager] = $actorContext;

                    $withOptedOut = $locked->getCampaign()?->getType() === Campaign::TYPE_INFORMATIONAL_EMAIL;

                    $this->cleanupQueueItems($locked);

                    $itemList = $this->getItemList($locked, $withOptedOut, $actingUser, $aclManager);

                    foreach ($additionalTargetList as $record) {
                        if (!$this->canAccessTarget($record, $actingUser, $aclManager)) {
                            continue;
                        }

                        $item = $record->getValueMap();
                        $item->entityType = $record->getEntityType();
                        $itemList[] = $item;
                    }

                    $queuedIds = $this->insertQueueItems($locked, $itemList, $withOptedOut, false);

                    $nextStatus = $queuedIds === [] ?
                        MassEmail::STATUS_COMPLETE :
                        MassEmail::STATUS_IN_PROCESS;

                    $locked->setStatus($nextStatus);
                    $this->entityManager->saveEntity($locked, [SaveOption::SKIP_MODIFIED_BY => true]);

                    $massEmail->setFetched('status', $nextStatus);
                    $massEmail->setStatus($nextStatus);
                }
            );
        } catch (Throwable $e) {
            if ($this->isClaimed($claimState)) {
                $this->markMassEmailFailedIfPending($massEmail);
            }

            throw $e;
        }
    }

    private function isClaimed(stdClass $claimState): bool
    {
        return (bool) ($claimState->claimed ?? false);
    }

    /**
     * Create test queue items for a specific user and return their IDs.
     *
     * @param iterable<Entity> $additionalTargetList
     * @return string[]
     */
    public function createForTest(
        MassEmail $massEmail,
        iterable $additionalTargetList,
        ?User $user = null,
    ): array {
        return $this->createTestItems($massEmail, $additionalTargetList, $user);
    }

    /**
     * @param iterable<Entity> $additionalTargetList
     * @return string[]
     */
    private function createTestItems(
        MassEmail $massEmail,
        iterable $additionalTargetList,
        ?User $user,
    ): array {
        $actorContext = $this->resolveAuthorizedActor($massEmail, $user);

        if ($actorContext === null) {
            $this->log->warning(
                "Mass Email {id} test queue creation blocked: acting user is missing, inactive, or lacks required ACL.",
                ['id' => $massEmail->getId()]
            );

            return [];
        }

        [$actingUser, $aclManager] = $actorContext;
        $withOptedOut = $massEmail->getCampaign()?->getType() === Campaign::TYPE_INFORMATIONAL_EMAIL;

        $itemList = [];

        foreach ($additionalTargetList as $record) {
            if (!$this->canAccessTarget($record, $actingUser, $aclManager)) {
                continue;
            }

            $item = $record->getValueMap();
            $item->entityType = $record->getEntityType();
            $itemList[] = $item;
        }

        return $this->insertQueueItems($massEmail, $itemList, $withOptedOut, true);
    }

    /**
     * @param stdClass[] $itemList
     * @return string[]
     */
    private function insertQueueItems(
        MassEmail $massEmail,
        array $itemList,
        bool $withOptedOut,
        bool $isTest,
    ): array {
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

        if ($candidateList === []) {
            return [];
        }

        $emailAddressStatusMap = $this->loadEmailAddressStatusMap(array_values($uniqueLowerMap));

        $massEmailId = $massEmail->getId();
        $now = DateTimeUtil::getSystemNowString();
        $idGenerator = null;
        $mapper = null;
        /** @var list<string> $createdIdList */
        $createdIdList = [];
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

            $createdIdList[] = $queueItem->getId();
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

        return $createdIdList;
    }

    private function markMassEmailFailed(MassEmail $massEmail): void
    {
        $massEmail->setStatus(MassEmail::STATUS_FAILED);

        $this->entityManager->saveEntity($massEmail, [SaveOption::SKIP_MODIFIED_BY => true]);
    }

    private function markMassEmailFailedIfPending(MassEmail $massEmail): void
    {
        $query = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(MassEmail::ENTITY_TYPE)
            ->set(['status' => MassEmail::STATUS_FAILED])
            ->where([
                Attribute::ID => $massEmail->getId(),
                'status' => MassEmail::STATUS_PENDING,
                Attribute::DELETED => false,
            ])
            ->build();

        $updated = $this->entityManager
            ->getQueryExecutor()
            ->execute($query)
            ->rowCount();

        if ($updated === 1) {
            $massEmail->setFetched('status', MassEmail::STATUS_FAILED);
            $massEmail->setStatus(MassEmail::STATUS_FAILED);
        }
    }

    /**
     * @return ?array{User, AclManager}
     */
    private function resolveAuthorizedActor(MassEmail $massEmail, ?User $explicitUser): ?array
    {
        $user = $explicitUser;

        if (!$user) {
            $userRepository = $this->entityManager->getRDBRepositoryByClass(User::class);
            $modifiedById = $massEmail->get('modifiedById');

            if (is_string($modifiedById) && $modifiedById !== '') {
                $modifierQuery = $this->entityManager
                    ->getQueryBuilder()
                    ->select()
                    ->from(User::ENTITY_TYPE)
                    ->withDeleted()
                    ->where([Attribute::ID => $modifiedById])
                    ->build();

                $modifier = $userRepository->clone($modifierQuery)->findOne();

                if ($modifier && $modifier->isSystem()) {
                    $modifiedById = null;
                } elseif ($modifier && !$modifier->get(Attribute::DELETED)) {
                    $user = $modifier;
                } else {
                    return null;
                }
            }

            if (!$user && (!is_string($modifiedById) || $modifiedById === '')) {
                $createdById = $massEmail->get('createdById');

                if (!is_string($createdById) || $createdById === '') {
                    return null;
                }

                $user = $userRepository->getById($createdById);
            }
        }

        if (!$user || !$user->isActive() || $user->isPortal()) {
            return null;
        }

        try {
            $aclManager = $this->getUserAclManagerProvider()->get($user);

            if (!$aclManager->checkEntityRead($user, $massEmail)) {
                return null;
            }

            $campaign = $massEmail->getCampaign();

            if ($campaign && !$aclManager->checkEntityRead($user, $campaign)) {
                return null;
            }

            $emailTemplate = $massEmail->getEmailTemplate();

            if (!$emailTemplate || !$aclManager->checkEntityRead($user, $emailTemplate)) {
                return null;
            }
        } catch (NotAvailable|NotImplemented) {
            return null;
        }

        return [$user, $aclManager];
    }

    private function canAccessTarget(Entity $record, User $user, AclManager $aclManager): bool
    {
        $entityType = $record->getEntityType();

        try {
            return $aclManager->checkEntityRead($user, $record) &&
                $aclManager->checkField($user, $entityType, Field::EMAIL_ADDRESS, Table::ACTION_READ);
        } catch (NotImplemented) {
            return false;
        }
    }

    private function getUserAclManagerProvider(): UserAclManagerProvider
    {
        if ($this->userAclManagerProvider === null) {
            if ($this->injectableFactory === null) {
                throw new RuntimeException('UserAclManagerProvider is not initialized.');
            }

            $this->userAclManagerProvider = $this->injectableFactory->create(UserAclManagerProvider::class);
        }

        return $this->userAclManagerProvider;
    }

    private function getSelectBuilderFactory(): SelectBuilderFactory
    {
        if ($this->selectBuilderFactory === null) {
            if ($this->injectableFactory === null) {
                throw new RuntimeException('SelectBuilderFactory is not initialized.');
            }

            $this->selectBuilderFactory = $this->injectableFactory->create(SelectBuilderFactory::class);
        }

        return $this->selectBuilderFactory;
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
        $queryBuilder = $this->entityManager->getQueryBuilder();
        $queryExecutor = $this->entityManager->getQueryExecutor();

        foreach (array_chunk($lowerAddressList, self::BATCH_SIZE) as $chunk) {
            /** @var array<string, true> $requestedKeySet */
            $requestedKeySet = [];

            foreach ($chunk as $requestedLower) {
                $requestedKeySet["\0" . mb_strtolower($requestedLower, 'UTF-8')] = true;
            }

            $query = $queryBuilder
                ->select()
                ->from(EmailAddress::ENTITY_TYPE)
                ->select(['lower', 'optOut', 'invalid'])
                ->where([
                    'lower' => $chunk,
                    Attribute::DELETED => false,
                ])
                ->build();

            $sth = $queryExecutor->execute($query);

            $returnedCount = 0;
            $unmatchedReturnedCount = 0;
            $hasNonAsciiReturned = false;
            /** @var array<string, true> $returnedTrimmedSet */
            $returnedTrimmedSet = [];
            /** @var array<string, array<string, true>> $returnedKeysByTrimmed */
            $returnedKeysByTrimmed = [];

            while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
                $rowLower = $row['lower'] ?? null;

                if (!is_scalar($rowLower)) {
                    continue;
                }

                $rawRowLower = (string) $rowLower;
                $lower = mb_strtolower($rawRowLower, 'UTF-8');

                if ($lower === '') {
                    continue;
                }

                $key = "\0" . $lower;
                $trimmedKey = "\0" . rtrim($lower, ' ');
                $optOut = self::normalizeBool($row['optOut'] ?? false);
                $invalid = self::normalizeBool($row['invalid'] ?? false);

                $returnedCount++;

                if (!isset($requestedKeySet[$key])) {
                    $unmatchedReturnedCount++;
                }

                if (!$hasNonAsciiReturned && preg_match('/[^\x20-\x7E]/', $rawRowLower) === 1) {
                    $hasNonAsciiReturned = true;
                }

                $returnedTrimmedSet[$trimmedKey] = true;
                $returnedKeysByTrimmed[$trimmedKey][$key] = true;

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

            if ($returnedCount === 0) {
                continue;
            }

            /** @var array<string, true> $checkedFallbackKeys */
            $checkedFallbackKeys = [];

            foreach ($chunk as $requestedLower) {
                $requestedExactKey = "\0" . $requestedLower;
                $foldedLower = mb_strtolower($requestedLower, 'UTF-8');
                $requestedKey = "\0" . $foldedLower;
                $trimmedRequestedKey = "\0" . rtrim($foldedLower, ' ');

                if (isset($checkedFallbackKeys[$requestedExactKey])) {
                    continue;
                }

                if (array_key_exists($requestedKey, $statusMap)) {
                    if (
                        ($statusMap[$requestedKey]['optOut'] && $statusMap[$requestedKey]['invalid']) ||
                        ($unmatchedReturnedCount === 0 && count($returnedKeysByTrimmed[$trimmedRequestedKey] ?? []) <= 1)
                    ) {
                        continue;
                    }
                }

                if (
                    $unmatchedReturnedCount === 0 &&
                    !$hasNonAsciiReturned &&
                    preg_match('/[^\x20-\x7E]/', $requestedLower) !== 1 &&
                    !isset($returnedTrimmedSet[$trimmedRequestedKey])
                ) {
                    continue;
                }

                $checkedFallbackKeys[$requestedExactKey] = true;

                // Conservative DB-native fallback for MariaDB AI/PAD-SPACE/CS-PAD-SPACE equivalence
                // without risking PostgreSQL CS cross-address false positives.
                $fallbackQuery = $queryBuilder
                    ->select()
                    ->from(EmailAddress::ENTITY_TYPE)
                    ->select(['lower', 'optOut', 'invalid'])
                    ->where([
                        'lower' => $requestedLower,
                        Attribute::DELETED => false,
                    ])
                    ->build();

                $fallbackSth = $queryExecutor->execute($fallbackQuery);

                while (is_array($fallbackRow = $fallbackSth->fetch(PDO::FETCH_ASSOC))) {
                    $optOut = self::normalizeBool($fallbackRow['optOut'] ?? false);
                    $invalid = self::normalizeBool($fallbackRow['invalid'] ?? false);

                    if (array_key_exists($requestedKey, $statusMap)) {
                        $statusMap[$requestedKey]['optOut'] = $statusMap[$requestedKey]['optOut'] || $optOut;
                        $statusMap[$requestedKey]['invalid'] = $statusMap[$requestedKey]['invalid'] || $invalid;

                        continue;
                    }

                    $statusMap[$requestedKey] = [
                        'optOut' => $optOut,
                        'invalid' => $invalid,
                    ];
                }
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
    private function getItemList(
        MassEmail $massEmail,
        bool $withOptedOut,
        User $user,
        AclManager $aclManager,
    ): array {
        $metTargetHash = [];
        $metEmailAddressHash = [];

        $itemList = [];

        // Keep excludingTargetLists unfiltered so legal/GDPR exclusions always apply.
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

        $targetListDefs = $this->entityManager->getDefs()->getEntity(TargetList::ENTITY_TYPE);

        foreach ($massEmail->getTargetLists() as $targetList) {
            try {
                if (!$aclManager->checkEntityRead($user, $targetList)) {
                    continue;
                }
            } catch (NotImplemented) {
                continue;
            }

            foreach ($this->targetLinkList as $link) {
                if (!$targetListDefs->hasRelation($link)) {
                    continue;
                }

                $targetEntityType = $targetListDefs->getRelation($link)->getForeignEntityType();

                if (
                    !$aclManager->checkScope($user, $targetEntityType, Table::ACTION_READ) ||
                    !$aclManager->checkField($user, $targetEntityType, Field::EMAIL_ADDRESS, Table::ACTION_READ)
                ) {
                    continue;
                }

                $where = [];

                if (!$withOptedOut) {
                    $where = ['@relation.optedOut' => false];
                }

                $targetSelectQuery = $this->getSelectBuilderFactory()
                    ->create()
                    ->from($targetEntityType)
                    ->forUser($user)
                    ->withAccessControlFilter()
                    ->build();

                $records = $this->entityManager
                    ->getRDBRepository(TargetList::ENTITY_TYPE)
                    ->getRelation($targetList, $link)
                    ->clone($targetSelectQuery)
                    ->sth()
                    ->where($where)
                    ->find();

                foreach ($records as $record) {
                    if (!$this->canAccessTarget($record, $user, $aclManager)) {
                        continue;
                    }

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
