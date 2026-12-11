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

use Espo\Core\Binding\Attributes\Qualify;
use Espo\Modules\Crm\Tools\MassEmail\MessagePreparator\Headers;
use Espo\Core\Field\DateTime;
use Espo\Core\Mail\ConfigDataProvider;
use Espo\ORM\EntityCollection;
use Espo\Core\Name\Field;
use Espo\Tools\EmailTemplate\Result;
use Espo\Core\Mail\Account\GroupAccount\AccountFactory;
use Espo\Core\Mail\Exceptions\NoSmtp;
use Espo\Core\Mail\SenderParams;
use Espo\Core\Mail\SmtpParams;
use Espo\Entities\Attachment;
use Espo\Modules\Crm\Tools\MassEmail\MessagePreparator\Data;
use Espo\ORM\Collection;
use Espo\Entities\EmailTemplate;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use Espo\Entities\EmailAddress;
use Espo\Core\Exceptions\Error;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Sender;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\Entities\Email;
use Espo\Modules\Crm\Entities\Campaign;
use Espo\Modules\Crm\Entities\CampaignTrackingUrl;
use Espo\Modules\Crm\Entities\EmailQueueItem;
use Espo\Modules\Crm\Entities\MassEmail;
use Espo\Modules\Crm\Tools\Campaign\LogService as CampaignService;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\EmailTemplate\Data as TemplateData;
use Espo\Tools\EmailTemplate\Params as TemplateParams;
use Espo\Tools\EmailTemplate\Processor as TemplateProcessor;

use Exception;
use PDO;

class SendingProcessor
{
    private const int MAX_ATTEMPT_COUNT = 3;
    private const int MAX_PER_HOUR_COUNT = 10000;
    private const int BATCH_SIZE = 200;

    public function __construct(
        private Config $config,
        private EntityManager $entityManager,
        #[Qualify(Language::QUALIFIER_DEFAULT)]
        private Language $defaultLanguage,
        private EmailSender $emailSender,
        private Log $log,
        private AccountFactory $accountFactory,
        private CampaignService $campaignService,
        private MessageHeadersPreparator $headersPreparator,
        private TemplateProcessor $templateProcessor,
        private ConfigDataProvider $configDataProvider,
        private Config\ApplicationConfig $applicationConfig,
    ) {}

    /**
     * @throws Error
     * @throws NoSmtp
     */
    public function process(MassEmail $massEmail, bool $isTest = false): void
    {
        $campaign = !$isTest ? $massEmail->getCampaign() : null;

        if ($this->toSkipAsInactive($campaign, $isTest)) {
            $this->log->notice("Skipping mass email {id} queue for inactive campaign.", [
                'id' => $massEmail->getId(),
            ]);

            return;
        }

        $maxSize = 0;

        if ($this->handleMaxSize($isTest, $maxSize)) {
            return;
        }

        $emailTemplate = $massEmail->getEmailTemplate();

        if (!$emailTemplate) {
            $this->setFailed($massEmail);

            return;
        }

        if ($isTest) {
            $campaign = $massEmail->getCampaign();
        }

        $attachmentList = $emailTemplate->getAttachments();
        [$smtpParams, $senderParams] = $this->getSenderParams($massEmail);
        $queueItemList = $this->getQueueItems($massEmail, $isTest, $maxSize);

        /** @var ?list<CampaignTrackingUrl> $trackingUrlList */
        $trackingUrlList = null;
        /** @var ?string[] $campaignTeamIdList */
        $campaignTeamIdList = null;

        /** @var list<EmailQueueItem> $chunk */
        $chunk = [];

        foreach ($queueItemList as $queueItem) {
            $chunk[] = $queueItem;

            if (count($chunk) >= self::BATCH_SIZE) {
                if ($trackingUrlList === null) {
                    $trackingUrlList = $this->getTrackingUrls($campaign);
                    $campaignTeamIdList = $campaign?->getLinkMultipleIdList(Field::TEAMS);
                }

                $this->processChunk(
                    chunk: $chunk,
                    massEmail: $massEmail,
                    campaign: $campaign,
                    emailTemplate: $emailTemplate,
                    attachmentList: $attachmentList,
                    trackingUrlList: $trackingUrlList,
                    campaignTeamIdList: $campaignTeamIdList,
                    isTest: $isTest,
                    smtpParams: $smtpParams,
                    senderParams: $senderParams,
                );

                $chunk = [];
            }
        }

        if ($chunk !== []) {
            if ($trackingUrlList === null) {
                $trackingUrlList = $this->getTrackingUrls($campaign);
                $campaignTeamIdList = $campaign?->getLinkMultipleIdList(Field::TEAMS);
            }

            $this->processChunk(
                chunk: $chunk,
                massEmail: $massEmail,
                campaign: $campaign,
                emailTemplate: $emailTemplate,
                attachmentList: $attachmentList,
                trackingUrlList: $trackingUrlList,
                campaignTeamIdList: $campaignTeamIdList,
                isTest: $isTest,
                smtpParams: $smtpParams,
                senderParams: $senderParams,
            );
        }

        if ($isTest) {
            return;
        }

        if ($this->getCountLeft($massEmail) !== 0) {
            return;
        }

        $this->setComplete($massEmail);
    }

    /**
     * @param list<EmailQueueItem> $chunk
     * @param EntityCollection<Attachment> $attachmentList
     * @param list<CampaignTrackingUrl> $trackingUrlList
     * @param ?string[] $campaignTeamIdList
     */
    private function processChunk(
        array $chunk,
        MassEmail $massEmail,
        ?Campaign $campaign,
        EmailTemplate $emailTemplate,
        EntityCollection $attachmentList,
        array $trackingUrlList,
        ?array $campaignTeamIdList,
        bool $isTest,
        ?SmtpParams $smtpParams,
        SenderParams $senderParams,
    ): void {
        $pendingChunk = $this->filterPendingChunk($chunk);

        if ($pendingChunk === []) {
            return;
        }

        [$targetMap, $preloadedTargetTypes] = $this->preloadTargets($pendingChunk);
        $emailAddressStatusMap = $this->preloadEmailAddressStatusMap($targetMap);

        foreach ($pendingChunk as $queueItem) {
            $this->sendQueueItem(
                queueItem: $queueItem,
                massEmail: $massEmail,
                campaign: $campaign,
                emailTemplate: $emailTemplate,
                attachmentList: $attachmentList,
                trackingUrlList: $trackingUrlList,
                campaignTeamIdList: $campaignTeamIdList,
                targetMap: $targetMap,
                preloadedTargetTypes: $preloadedTargetTypes,
                emailAddressStatusMap: $emailAddressStatusMap,
                isTest: $isTest,
                smtpParams: $smtpParams,
                senderParams: $senderParams,
            );
        }
    }

    /**
     * @param list<EmailQueueItem> $chunk
     * @return list<EmailQueueItem>
     */
    private function filterPendingChunk(array $chunk): array
    {
        /** @var array<string, string> $chunkIdMap */
        $chunkIdMap = [];

        foreach ($chunk as $queueItem) {
            if (!$queueItem->hasId()) {
                continue;
            }

            $id = $queueItem->getId();
            $chunkIdMap["\0" . $id] = $id;
        }

        if ($chunkIdMap === []) {
            return [];
        }

        $query = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from(EmailQueueItem::ENTITY_TYPE)
            ->select([Attribute::ID])
            ->where([
                Attribute::ID => array_values($chunkIdMap),
                'status' => EmailQueueItem::STATUS_PENDING,
                Attribute::DELETED => false,
            ])
            ->build();

        $sth = $this->entityManager->getQueryExecutor()->execute($query);

        /** @var array<string, true> $pendingIdSet */
        $pendingIdSet = [];

        while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
            $rowId = $row[Attribute::ID] ?? null;

            if (!is_scalar($rowId)) {
                continue;
            }

            $id = (string) $rowId;

            if ($id === '') {
                continue;
            }

            $pendingIdSet["\0" . $id] = true;
        }

        if ($pendingIdSet === []) {
            return [];
        }

        $pendingChunk = [];

        foreach ($chunk as $queueItem) {
            if (!$queueItem->hasId()) {
                continue;
            }

            if (isset($pendingIdSet["\0" . $queueItem->getId()])) {
                $pendingChunk[] = $queueItem;
            }
        }

        return $pendingChunk;
    }

    /**
     * @param list<EmailQueueItem> $chunk
     * @return array{array<string, array<string, Entity>>, array<string, true>}
     */
    private function preloadTargets(array $chunk): array
    {
        /** @var array<string, array<string, string>> $idsByType */
        $idsByType = [];

        foreach ($chunk as $queueItem) {
            $targetType = $queueItem->get('targetType');
            $targetId = $queueItem->get('targetId');

            if (!is_string($targetType) || $targetType === '' || !is_string($targetId) || $targetId === '') {
                continue;
            }

            $idsByType[$targetType]["\0" . $targetId] = $targetId;
        }

        /** @var array<string, array<string, Entity>> $targetMap */
        $targetMap = [];
        /** @var array<string, true> $preloadedTargetTypes */
        $preloadedTargetTypes = [];

        foreach ($idsByType as $targetType => $idMap) {
            if (!$this->entityManager->hasRepository($targetType)) {
                continue;
            }

            $repository = $this->entityManager->getRepository($targetType);

            if (!$repository instanceof RDBRepository) {
                continue;
            }

            $preloadedTargetTypes[$targetType] = true;

            $collection = $repository
                ->where([Attribute::ID => array_values($idMap)])
                ->find();

            foreach ($collection as $entity) {
                if (!$entity->hasId()) {
                    continue;
                }

                $targetMap[$targetType]["\0" . $entity->getId()] = $entity;
            }
        }

        return [$targetMap, $preloadedTargetTypes];
    }

    /**
     * @param array<string, array<string, Entity>> $targetMap
     * @return array<string, array{invalid: bool, optOut: bool}>
     */
    private function preloadEmailAddressStatusMap(array $targetMap): array
    {
        /** @var array<string, string> $uniqueLowerMap */
        $uniqueLowerMap = [];

        foreach ($targetMap as $entitiesById) {
            foreach ($entitiesById as $target) {
                $emailAddress = $target->get(Field::EMAIL_ADDRESS);

                if (!is_string($emailAddress) || !$emailAddress) {
                    continue;
                }

                $lower = mb_strtolower($emailAddress, 'UTF-8');
                $uniqueLowerMap["\0" . $lower] = $lower;

                $asciiLower = strtolower($emailAddress);

                if ($asciiLower !== $lower) {
                    $uniqueLowerMap["\0" . $asciiLower] = $asciiLower;
                }
            }
        }

        if ($uniqueLowerMap === []) {
            return [];
        }

        $query = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from(EmailAddress::ENTITY_TYPE)
            ->select(['lower', 'invalid', 'optOut'])
            ->where([
                'lower' => array_values($uniqueLowerMap),
                Attribute::DELETED => false,
            ])
            ->build();

        $sth = $this->entityManager->getQueryExecutor()->execute($query);

        /** @var array<string, array{invalid: bool, optOut: bool}> $statusMap */
        $statusMap = [];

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
            $rowInvalid = self::normalizeBool($row['invalid'] ?? false);
            $rowOptOut = self::normalizeBool($row['optOut'] ?? false);

            if (isset($statusMap[$key])) {
                $statusMap[$key]['invalid'] = $statusMap[$key]['invalid'] || $rowInvalid;
                $statusMap[$key]['optOut'] = $statusMap[$key]['optOut'] || $rowOptOut;

                continue;
            }

            $statusMap[$key] = [
                'invalid' => $rowInvalid,
                'optOut' => $rowOptOut,
            ];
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
            return in_array(strtolower(trim($value)), ['1', 'true', 't'], true);
        }

        return (bool) $value;
    }

    /**
     * @param iterable<CampaignTrackingUrl> $trackingUrlList
     */
    private function getPreparedEmail(
        EmailQueueItem $queueItem,
        MassEmail $massEmail,
        ?Campaign $campaign,
        EmailTemplate $emailTemplate,
        Entity $target,
        iterable $trackingUrlList = []
    ): ?Email {

        $emailAddress = $target->get(Field::EMAIL_ADDRESS);

        if (!$emailAddress) {
            return null;
        }

        $emailData = $this->templateProcessor->process(
            $emailTemplate,
            TemplateParams::create()
                ->withApplyAcl(false) // Has access to all fields.
                ->withCopyAttachments(false), // @todo Revise.
            TemplateData::create()
                ->withParent($target)
        );

        $body = $this->prepareBody($campaign, $queueItem, $emailData, $trackingUrlList);

        $email = $this->entityManager->getRDBRepositoryByClass(Email::class)->getNew();

        $email
            ->addToAddress($emailAddress)
            ->setSubject($emailData->getSubject())
            ->setBody($body)
            ->setIsHtml($emailData->isHtml())
            ->setAttachmentIdList($emailData->getAttachmentIdList());

        if ($massEmail->getFromAddress()) {
            $email->setFromAddress($massEmail->getFromAddress());
        }

        $replyToAddress = $massEmail->getReplyToAddress();

        if ($replyToAddress) {
            $email->addReplyToAddress($replyToAddress);
        }

        return $email;
    }

    private function prepareQueueItemMessage(
        EmailQueueItem $queueItem,
        Sender $sender,
        SenderParams $senderParams,
    ): void {

        $id = $queueItem->getId();

        $headers = new Headers($sender);

        $this->headersPreparator->prepare($headers, new Data($id, $senderParams, $queueItem));

        $fromAddress = $senderParams->getFromAddress();

        if (
            $this->config->get('massEmailVerp') &&
            $fromAddress &&
            strpos($fromAddress, '@')
        ) {
            $bounceAddress = explode('@', $fromAddress)[0] . '+bounce-qid-' . $id .
                '@' . explode('@', $fromAddress)[1];

            $sender->withEnvelopeFromAddress($bounceAddress);
        }
    }

    private function setFailed(MassEmail $massEmail): void
    {
        $massEmail->setStatus(MassEmail::STATUS_FAILED);

        $this->entityManager->saveEntity($massEmail);

        $update = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(EmailQueueItem::ENTITY_TYPE)
            ->set([
                'status' => EmailQueueItem::STATUS_FAILED,
            ])
            ->where([
                'status' => EmailQueueItem::STATUS_PENDING,
                'massEmailId' => $massEmail->getId(),
                Attribute::DELETED => false,
            ])
            ->build();

        $this->entityManager->getQueryExecutor()->execute($update);
    }

    /**
     * @param EntityCollection<Attachment> $attachmentList
     * @param list<CampaignTrackingUrl> $trackingUrlList
     * @param ?string[] $campaignTeamIdList
     * @param array<string, array<string, Entity>> $targetMap
     * @param array<string, true> $preloadedTargetTypes
     * @param array<string, array{invalid: bool, optOut: bool}> $emailAddressStatusMap
     */
    private function sendQueueItem(
        EmailQueueItem $queueItem,
        MassEmail $massEmail,
        ?Campaign $campaign,
        EmailTemplate $emailTemplate,
        EntityCollection $attachmentList,
        array $trackingUrlList,
        ?array $campaignTeamIdList,
        array $targetMap,
        array $preloadedTargetTypes,
        array $emailAddressStatusMap,
        bool $isTest,
        ?SmtpParams $smtpParams,
        SenderParams $senderParams,
    ): void {

        if ($this->isNotPending($queueItem)) {
            return;
        }

        $this->setItemSending($queueItem);

        $targetType = $queueItem->get('targetType');
        $targetId = $queueItem->get('targetId');

        if (!is_string($targetType) || $targetType === '' || !is_string($targetId) || $targetId === '') {
            $this->setItemFailed($queueItem);

            return;
        }

        $targetPreloaded = isset($preloadedTargetTypes[$targetType]);

        $target = $targetPreloaded
            ? ($targetMap[$targetType]["\0" . $targetId] ?? null)
            : $this->entityManager->getEntityById($targetType, $targetId);

        $emailAddress = $target?->get(Field::EMAIL_ADDRESS);

        if (
            !$target ||
            !$target->hasId() ||
            !is_string($emailAddress) ||
            !$emailAddress
        ) {
            $this->setItemFailed($queueItem);

            return;
        }

        if ($targetPreloaded) {
            $emailAddressStatus = $emailAddressStatusMap["\0" . mb_strtolower($emailAddress, 'UTF-8')] ?? null;

            if ($emailAddressStatus !== null) {
                if ($emailAddressStatus['invalid']) {
                    $this->setItemFailed($queueItem);

                    return;
                }

                if (
                    $emailAddressStatus['optOut'] &&
                    $campaign?->getType() !== Campaign::TYPE_INFORMATIONAL_EMAIL
                ) {
                    $this->setItemFailed($queueItem);

                    return;
                }
            }
        } else {
            $emailAddressRecord = $this->getEmailAddressRepository()->getByAddress($emailAddress);

            if ($emailAddressRecord) {
                if ($emailAddressRecord->isInvalid()) {
                    $this->setItemFailed($queueItem);

                    return;
                }

                if (
                    $emailAddressRecord->isOptedOut() &&
                    $campaign?->getType() !== Campaign::TYPE_INFORMATIONAL_EMAIL
                ) {
                    $this->setItemFailed($queueItem);

                    return;
                }
            }
        }

        $email = $this->getPreparedEmail(
            queueItem: $queueItem,
            massEmail: $massEmail,
            campaign: $campaign,
            emailTemplate: $emailTemplate,
            target: $target,
            trackingUrlList: $trackingUrlList,
        );

        if (!$email) {
            return;
        }

        $senderParams = $this->prepareItemSenderParams($email, $senderParams, $massEmail, $campaignTeamIdList);

        $queueItem->incrementAttemptCount();

        $sender = $this->emailSender->create();

        if ($smtpParams) {
            $sender->withSmtpParams($smtpParams);
        }

        try {
            $this->prepareQueueItemMessage($queueItem, $sender, $senderParams);

            $sender
                ->withParams($senderParams)
                ->withAttachments($attachmentList)
                ->send($email);
        } catch (Exception $e) {
            $this->processException($queueItem, $e);

            return;
        }

        $emailObject = $emailTemplate;

        if ($massEmail->storeSentEmails() && !$isTest) {
            $this->entityManager->saveEntity($email);

            $emailObject = $email;
        }

        $this->setItemSent($queueItem, $emailAddress);

        if ($campaign) {
            $this->campaignService->logSent($campaign->getId(), $queueItem, $emailObject);
        }
    }

    private function getSiteUrl(): string
    {
        return $this->config->get('massEmailSiteUrl') ??
            $this->applicationConfig->getSiteUrl();
    }

    /**
     * @throws Error
     * @throws NoSmtp
     * @return array{?SmtpParams, SenderParams}
     */
    private function getSenderParams(MassEmail $massEmail): array
    {
        $smtpParams = null;
        $senderParams = SenderParams::create();

        $inboundEmailId = $massEmail->getInboundEmailId();

        if (!$inboundEmailId) {
            return [$smtpParams, $senderParams];
        }

        $account = $this->accountFactory->create($inboundEmailId);

        $smtpParams = $account->getSmtpParams();

        if (
            !$account->isAvailableForSending() ||
            !$account->getEntity()->smtpIsForMassEmail() ||
            !$smtpParams
        ) {
            throw new Error("Mass Email: Group email account $inboundEmailId can't be used for mass email.");
        }

        if ($account->getEntity()->getReplyToAddress()) {
            $senderParams = $senderParams
                ->withReplyToAddress($account->getEntity()->getReplyToAddress());
        }

        return [$smtpParams, $senderParams];
    }

    private function getCountLeft(MassEmail $massEmail): int
    {
        return $this->entityManager
            ->getRDBRepositoryByClass(EmailQueueItem::class)
            ->where([
                'status' => EmailQueueItem::STATUS_PENDING,
                'massEmailId' => $massEmail->getId(),
                'isTest' => false,
            ])
            ->count();
    }

    private function processException(EmailQueueItem $queueItem, Exception $e): void
    {
        $maxAttemptCount = $this->config->get('massEmailMaxAttemptCount', self::MAX_ATTEMPT_COUNT);

        $queueItem->getAttemptCount() >= $maxAttemptCount ?
            $queueItem->setStatus(EmailQueueItem::STATUS_FAILED) :
            $queueItem->setStatus(EmailQueueItem::STATUS_PENDING);

        $this->entityManager->saveEntity($queueItem);

        $this->log->error("Mass Email, send item: {$e->getCode()}, {$e->getMessage()}");
    }

    private function getEmailAddressRepository(): EmailAddressRepository
    {
        /** @var EmailAddressRepository */
        return $this->entityManager->getRepository(EmailAddress::ENTITY_TYPE);
    }

    private function isNotPending(EmailQueueItem $queueItem): bool
    {
        /** @var ?EmailQueueItem $queueItemFetched */
        $queueItemFetched = $this->entityManager->getEntityById(EmailQueueItem::ENTITY_TYPE, $queueItem->getId());

        if (!$queueItemFetched) {
            return true;
        }

        return $queueItemFetched->getStatus() !== EmailQueueItem::STATUS_PENDING;
    }

    /**
     * @return Collection<EmailQueueItem>
     */
    private function getQueueItems(MassEmail $massEmail, bool $isTest, int $maxSize): Collection
    {
        return $this->entityManager
            ->getRDBRepositoryByClass(EmailQueueItem::class)
            ->sth()
            ->where([
                'status' => EmailQueueItem::STATUS_PENDING,
                'massEmailId' => $massEmail->getId(),
                'isTest' => $isTest,
            ])
            ->limit(0, $maxSize)
            ->find();
    }

    /**
     * @return bool Whether to skip.
     */
    private function handleMaxSize(bool $isTest, int &$maxSize): bool
    {
        $hourMaxSize = $this->config->get('massEmailMaxPerHourCount', self::MAX_PER_HOUR_COUNT);
        $batchMaxSize = $this->config->get('massEmailMaxPerBatchCount');

        if (!$isTest) {
            $threshold = DateTime::createNow()->addHours(-1);

            $sentLastHourCount = $this->entityManager
                ->getRDBRepositoryByClass(EmailQueueItem::class)
                ->where([
                    'status' => EmailQueueItem::STATUS_SENT,
                    'sentAt>' => $threshold->toString(),
                ])
                ->count();

            if ($sentLastHourCount >= $hourMaxSize) {
                return true;
            }

            $hourMaxSize = $hourMaxSize - $sentLastHourCount;
        }

        $maxSize = $hourMaxSize;

        if ($batchMaxSize) {
            $maxSize = min($batchMaxSize, $maxSize);
        }

        return false;
    }

    private function setComplete(MassEmail $massEmail): void
    {
        $massEmail->setStatus(MassEmail::STATUS_COMPLETE);

        $this->entityManager->saveEntity($massEmail);
    }

    private function setItemSending(EmailQueueItem $queueItem): void
    {
        $queueItem->setStatus(EmailQueueItem::STATUS_SENDING);

        $this->entityManager->saveEntity($queueItem);
    }

    private function setItemFailed(EmailQueueItem $queueItem): void
    {
        $queueItem->setStatus(EmailQueueItem::STATUS_FAILED);

        $this->entityManager->saveEntity($queueItem);
    }

    private function setItemSent(EmailQueueItem $queueItem, string $emailAddress): void
    {
        $queueItem->setEmailAddress($emailAddress);
        $queueItem->setStatus(EmailQueueItem::STATUS_SENT);
        $queueItem->setSentAtNow();

        $this->entityManager->saveEntity($queueItem);
    }

    /**
     * @return list<CampaignTrackingUrl>
     */
    private function getTrackingUrls(?Campaign $campaign): array
    {
        if (!$campaign || $campaign->getType() === Campaign::TYPE_INFORMATIONAL_EMAIL) {
            return [];
        }

        /** @var Collection<CampaignTrackingUrl> $collection */
        $collection = $this->entityManager
            ->getRelation($campaign, 'trackingUrls')
            ->find();

        $list = [];

        foreach ($collection as $item) {
            $list[] = $item;
        }

        return $list;
    }

    /**
     * @param ?string[] $campaignTeamIdList
     */
    private function prepareItemSenderParams(
        Email $email,
        SenderParams $senderParams,
        MassEmail $massEmail,
        ?array $campaignTeamIdList,
    ): SenderParams {

        if ($email->get('replyToAddress')) { // @todo Revise.
            $senderParams = $senderParams->withReplyToAddress(null);
        }

        if ($campaignTeamIdList !== null) {
            $email->setLinkMultipleIdList(Field::TEAMS, $campaignTeamIdList);
        }

        $senderParams = $senderParams->withFromAddress(
            $massEmail->getFromAddress() ??
            $this->configDataProvider->getSystemOutboundAddress()
        );

        if ($massEmail->getFromName()) {
            $senderParams = $senderParams->withFromName($massEmail->getFromName());
        }

        if ($massEmail->getReplyToName()) {
            $senderParams = $senderParams->withReplyToName($massEmail->getReplyToName());
        }

        return $senderParams;
    }

    private function getOptOutUrl(EmailQueueItem $queueItem): string
    {
        return "{$this->getSiteUrl()}?entryPoint=unsubscribe&id={$queueItem->getId()}";
    }

    private function getOptOutLink(string $optOutUrl): string
    {
        $label = $this->defaultLanguage->translateLabel('Unsubscribe', 'labels', Campaign::ENTITY_TYPE);

        return "<a href=\"$optOutUrl\">$label</a>";
    }

    private function getTrackUrl(CampaignTrackingUrl $trackingUrl, EmailQueueItem $queueItem): string
    {
        $siteUrl = $this->getSiteUrl();

        $id1 = $trackingUrl->getId();
        $id2 = $queueItem->getId();

        return "$siteUrl?entryPoint=campaignUrl&id=$id1&queueItemId=$id2";
    }

    /**
     * @param iterable<CampaignTrackingUrl> $trackingUrlList
     */
    private function prepareBody(
        ?Campaign $campaign,
        EmailQueueItem $queueItem,
        Result $emailData,
        iterable $trackingUrlList,
    ): string {

        $body = $this->addBodyLinks(
            campaign: $campaign,
            queueItem: $queueItem,
            emailData: $emailData,
            body: $emailData->getBody(),
            trackingUrlList: $trackingUrlList,
        );

        return $this->addBodyTracking(
            campaign: $campaign,
            queueItem: $queueItem,
            emailData: $emailData,
            body: $body,
        );
    }

    private function toSkipAsInactive(?Campaign $campaign, bool $isTest): bool
    {
        return !$isTest &&
            $campaign &&
            $campaign->getStatus() === Campaign::STATUS_INACTIVE;
    }

    /**
     * @param iterable<CampaignTrackingUrl> $trackingUrlList
     */
    private function addBodyLinks(
        ?Campaign $campaign,
        EmailQueueItem $queueItem,
        Result $emailData,
        string $body,
        iterable $trackingUrlList,
    ): string {

        $optOutUrl = $this->getOptOutUrl($queueItem);
        $optOutLink = $this->getOptOutLink($optOutUrl);

        if (!$this->isInformational($campaign)) {
            $body = str_replace('{optOutUrl}', $optOutUrl, $body);
            $body = str_replace('{optOutLink}', $optOutLink, $body);
        }

        $body = str_replace('{queueItemId}', $queueItem->getId(), $body);

        foreach ($trackingUrlList as $trackingUrl) {
            $url = $this->getTrackUrl($trackingUrl, $queueItem);

            $body = str_replace($trackingUrl->getUrlToUse(), $url, $body);
        }

        return $this->addMandatoryBodyOptOutLink($campaign, $queueItem, $emailData, $body);
    }

    private function addMandatoryBodyOptOutLink(
        ?Campaign $campaign,
        EmailQueueItem $queueItem,
        Result $emailData,
        string $body,
    ): string {

        if ($this->config->get('massEmailDisableMandatoryOptOutLink')) {
            return $body;
        }

        if ($this->isInformational($campaign)) {
            return $body;
        }

        if (stripos($body, '?entryPoint=unsubscribe&id') !== false) {
            return $body;
        }

        $optOutUrl = $this->getOptOutUrl($queueItem);
        $optOutLink = $this->getOptOutLink($optOutUrl);

        if ($emailData->isHtml()) {
            $body .= "<br><br>" . $optOutLink;
        } else {
            $body .= "\n\n" . $optOutUrl;
        }

        return $body;
    }

    private function addBodyTracking(
        ?Campaign $campaign,
        EmailQueueItem $queueItem,
        Result $emailData,
        string $body
    ): string {

        if (!$campaign) {
            return $body;
        }

        if ($campaign->getType() === Campaign::TYPE_INFORMATIONAL_EMAIL) {
            return $body;
        }

        if (!$this->config->get('massEmailOpenTracking')) {
            return $body;
        }

        if (!$emailData->isHtml()) {
            return $body;
        }

        $alt = $this->defaultLanguage->translateLabel('Campaign', 'scopeNames');

        $url = "{$this->getSiteUrl()}?entryPoint=campaignTrackOpened&id={$queueItem->getId()}";

        /** @noinspection HtmlDeprecatedAttribute */
        $trackOpenedHtml = "<img alt=\"$alt\" width=\"1\" height=\"1\" border=\"0\" src=\"$url\">";

        $body .= '<br>' . $trackOpenedHtml;

        return $body;
    }

    private function isInformational(?Campaign $campaign): bool
    {
        return $campaign?->getType() === Campaign::TYPE_INFORMATIONAL_EMAIL;
    }
}
