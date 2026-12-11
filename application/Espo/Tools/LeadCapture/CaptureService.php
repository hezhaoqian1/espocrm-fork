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

namespace Espo\Tools\LeadCapture;

use Espo\Core\Binding\Attributes\Qualify;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\Link;
use Espo\Core\FieldValidation\Exceptions\ValidationError;
use Espo\Core\FieldValidation\Failure as ValidationFailure;
use Espo\Core\FieldValidation\Type as ValidationType;
use Espo\Core\Name\Field;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FieldValidation\FieldValidationParams as ValidationParams;
use Espo\Core\HookManager;
use Espo\Core\Job\QueueName;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\ORM\Entity;
use Espo\Entities\UniqueId;
use Espo\Entities\LeadCapture;
use Espo\Entities\LeadCaptureLogRecord;
use Espo\Modules\Crm\Entities\Campaign;
use Espo\Modules\Crm\Entities\TargetList;
use Espo\Modules\Crm\Tools\Campaign\LogService as CampaignService;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Tools\LeadCapture\Jobs\OptInConfirmation;
use Espo\Tools\Captcha\Checker as CaptchaChecker;
use Espo\Tools\Pipeline\MetadataProvider as PipelineMetadataProvider;
use stdClass;
use DateTime;
use DateTimeZone;

class CaptureService
{
    public function __construct(
        private EntityManager $entityManager,
        private FieldUtil $fieldUtil,
        #[Qualify(Language::QUALIFIER_DEFAULT)]
        private Language $defaultLanguage,
        private HookManager $hookManager,
        private Log $log,
        private FieldValidationManager $fieldValidationManager,
        private JobSchedulerFactory $jobSchedulerFactory,
        private CampaignService $campaignService,
        private PhoneNumberSanitizer $phoneNumberSanitizer,
        private ServiceContainer $serviceContainer,
        private CaptchaChecker $captchaChecker,
        private PipelineMetadataProvider $pipelineMetadataProvider,
    ) {}

    /**
     * Capture a lead from a web form.
     *
     * @param string $id A form ID.
     * @param stdClass $data A payload.
     * @param ?string $captchaToken A captcha token.
     * @throws BadRequest
     * @throws Error
     * @throws NotFound
     * @throws Forbidden
     */
    public function captureForm(string $id, stdClass $data, ?string $captchaToken = null): FormResult
    {
        $leadCapture = $this->getLeadCaptureByFormId($id);

        $apiKey = $leadCapture->getApiKey();

        if (!$apiKey || trim($apiKey) !== $apiKey) {
            throw new Error("No API key.");
        }

        if ($leadCapture->hasFormCaptcha()) {
            $token = is_string($captchaToken) ? trim($captchaToken) : '';

            $this->captchaChecker->check($token, 'leadCaptureSubmit');
        }

        $this->capture($apiKey, $data);

        return new FormResult(
            redirectUrl: $leadCapture->getFormSuccessRedirectUrl(),
        );
    }

    /**
     * Capture a lead. A main entry method.
     *
     * @param string $apiKey An API key.
     * @param stdClass $data A payload.
     * @throws BadRequest
     * @throws Error
     * @throws NotFound
     */
    public function capture(string $apiKey, stdClass $data): void
    {
        $leadCapture = $this->getLeadCapture($apiKey);

        $this->filterData($leadCapture, $data);

        if (!$leadCapture->optInConfirmation()) {
            $this->proceed($leadCapture, $data);

            return;
        }

        $emailAddress = $data->emailAddress ?? null;

        $trimmedEmailAddress = is_string($emailAddress)
            ? preg_replace('/^[\s\x00]+|[\s\x00]+$/u', '', $emailAddress)
            : null;

        if ($trimmedEmailAddress === null || $trimmedEmailAddress === '') {
            throw new Error('LeadCapture: No emailAddress passed in the payload.');
        }

        if (!$leadCapture->getOptInConfirmationEmailTemplateId()) {
            throw new Error('LeadCapture: No optInConfirmationEmailTemplate specified.');
        }

        $lead = $this->getLeadWithPopulatedData($leadCapture, $data);

        if (!$lead->getEmailAddress()) {
            throw new Error('LeadCapture: No emailAddress passed in the payload.');
        }

        $target = $lead;

        $duplicateData = $this->findLeadDuplicates($leadCapture, $lead);

        if ($duplicateData['lead']) {
            $target = $duplicateData['lead'];
        }

        if ($duplicateData['contact']) {
            $target = $duplicateData['contact'];
        }

        $hasDuplicate = $duplicateData['lead'] || $duplicateData['contact'];

        $isLogged = false;

        if ($hasDuplicate) {
            $this->log($leadCapture, $target, $data, false);

            $isLogged = true;

            $targetListId = $leadCapture->getTargetListId();

            if ($leadCapture->skipOptInConfirmationIfSubscribed() && $targetListId) {
                $isAlreadyOptedIn = $this->isTargetOptedIn($target, $targetListId);

                if ($isAlreadyOptedIn) {
                    $this->log->debug("LeadCapture: Already opted in. Skipped.");

                    return;
                }
            }
        }

        if ($leadCapture->createLeadBeforeOptInConfirmation() && !$hasDuplicate) {
            $this->entityManager->saveEntity($lead);

            /** @noinspection PhpRedundantOptionalArgumentInspection */
            $this->log($leadCapture, $target, $data, true);

            $isLogged = true;
        }

        $lifetime = $leadCapture->getOptInConfirmationLifetime();

        if (!$lifetime) {
            $lifetime = 100;
        }

        $dt = new DateTime('now', new DateTimeZone('UTC'));

        $dt->modify('+' . $lifetime . ' hours');

        $terminateAt = $dt->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT);

        /** @var UniqueId $uniqueId */
        $uniqueId = $this->entityManager->getNewEntity(UniqueId::ENTITY_TYPE);

        $uniqueId->set([
            'targetType' => LeadCapture::ENTITY_TYPE,
            'targetId' => $leadCapture->getId(),
            'terminateAt' => $terminateAt,
            'data' => (object) [
                'leadCaptureId' => $leadCapture->getId(),
                'data' => $data,
                'leadId' => $lead->hasId() ? $lead->getId() : null,
                'isLogged' => $isLogged,
            ],
        ]);

        $this->entityManager->saveEntity($uniqueId);

        $this->jobSchedulerFactory
            ->create()
            ->setClassName(OptInConfirmation::class)
            ->setData([
                'id' => $uniqueId->getIdValue(),
            ])
            ->setQueue(QueueName::E0)
            ->schedule();
    }

    /**
     * @throws BadRequest
     * @throws NotFound
     * @throws Error
     */
    private function proceed(
        LeadCapture $leadCapture,
        stdClass $data,
        ?string $leadId = null,
        bool $isLogged = false
    ): void {

        if ($leadId) {
            /** @var ?Lead $lead */
            $lead = $this->entityManager->getEntityById(Lead::ENTITY_TYPE, $leadId);

            if (!$lead) {
                throw new NotFound("Lead '$leadId' not found.");
            }
        } else {
            $lead = $this->getLeadWithPopulatedData($leadCapture, $data);
        }

        $campaign = null;

        /** @var ?string $campaignId */
        $campaignId = $leadCapture->getCampaignId();

        if ($campaignId) {
            $campaign = $this->entityManager->getEntityById(Campaign::ENTITY_TYPE, $campaignId);
        }

        $toRelateLead = false;

        $target = $lead;

        $duplicateData = $this->findLeadDuplicates($leadCapture, $lead);

        $duplicate = $duplicateData['lead'];
        $contact = $duplicateData['contact'];

        $targetLead = $duplicateData['lead'] ?? $lead;

        if ($contact) {
            assert($contact instanceof Contact);

            $target = $contact;
        }

        if ($duplicate) {
            assert($duplicate instanceof Lead);

            $lead = $duplicate;

            if (!$contact) {
                $target = $lead;
            }
        }

        $isContactOptedIn = false;

        $targetListId = $leadCapture->getTargetListId();

        if ($leadCapture->subscribeToTargetList() && $targetListId) {
            $isAlreadyOptedIn = false;

            if ($contact && $leadCapture->subscribeContactToTargetList()) {
                $isAlreadyOptedIn = $this->isTargetOptedIn($contact, $targetListId);

                $isContactOptedIn = $isAlreadyOptedIn;

                if (!$isAlreadyOptedIn) {
                    $this->entityManager
                        ->getRDBRepository(Contact::ENTITY_TYPE)
                        ->getRelation($contact, 'targetLists')
                        ->relateById($targetListId, ['optedOut' => false]);

                    $isAlreadyOptedIn = true;

                    if ($campaign) {
                        $this->campaignService->logOptedIn($campaign->getId(), null, $contact);
                    }

                    $targetList = $this->entityManager->getEntityById(TargetList::ENTITY_TYPE, $targetListId);

                    if ($targetList) {
                        $this->hookManager->process(TargetList::ENTITY_TYPE, 'afterOptIn', $targetList, [], [
                           'link' => 'contacts',
                           'targetId' => $contact->getId(),
                           'targetType' => Contact::ENTITY_TYPE,
                           'leadCaptureId' => $leadCapture->getId(),
                        ]);
                    }
                }
            }

            if (!$isAlreadyOptedIn) {
                if ($targetLead->isNew()) {
                    $toRelateLead = true;
                } else {
                    $isAlreadyOptedIn = $this->isTargetOptedIn($targetLead, $targetListId);

                    if (!$isAlreadyOptedIn) {
                        $toRelateLead = true;
                    }
                }
            }
        }

        if (
            $contact &&
            (!$isContactOptedIn || !$leadCapture->subscribeToTargetList()) &&
            $leadCapture->subscribeContactToTargetList()
        ) {
            $this->hookManager->process(LeadCapture::ENTITY_TYPE, 'afterLeadCapture', $leadCapture, [], [
               'targetId' => $contact->getId(),
               'targetType' => Contact::ENTITY_TYPE,
            ]);

            $this->hookManager->process(Contact::ENTITY_TYPE, 'afterLeadCapture', $contact, [], [
               'leadCaptureId' => $leadCapture->getId(),
            ]);
        }

        $isNew = !$duplicate && !$contact;

        if (!$contact || !$leadCapture->subscribeContactToTargetList()) {
            $targetTeamId = $leadCapture->getTargetTeamId();

            if ($targetTeamId) {
                $lead->addLinkMultipleId(Field::TEAMS, $targetTeamId);
            }

            $this->entityManager->saveEntity($lead);

            if (!$duplicate && $campaign) {
                $this->campaignService->logLeadCreated($campaign->getId(), $lead);
            }
        }

        if ($toRelateLead && $targetLead->hasId() && $targetListId) {
            $this->entityManager
                ->getRDBRepository(Lead::ENTITY_TYPE)
                ->getRelation($targetLead, 'targetLists')
                ->relateById($targetListId, ['optedOut' => false]);

            if ($campaign) {
                $this->campaignService->logOptedIn($campaign->getId(), null, $targetLead);
            }

            $targetList = $this->entityManager->getEntityById(TargetList::ENTITY_TYPE, $targetListId);

            if ($targetList) {
                $this->hookManager->process(TargetList::ENTITY_TYPE, 'afterOptIn', $targetList, [], [
                   'link' => 'leads',
                   'targetId' => $targetLead->getId(),
                   'targetType' => Lead::ENTITY_TYPE,
                   'leadCaptureId' => $leadCapture->getId(),
                ]);
            }
        }

        if ($toRelateLead  || !$leadCapture->subscribeToTargetList()) {
            $this->hookManager->process(
                LeadCapture::ENTITY_TYPE,
                'afterLeadCapture',
                $leadCapture,
                [],
                [
                   'targetId' => $targetLead->getId(),
                   'targetType' => Lead::ENTITY_TYPE,
                ]
            );

            $this->hookManager->process(
                Lead::ENTITY_TYPE,
                'afterLeadCapture',
                $targetLead,
                [],
                [
                   'leadCaptureId' => $leadCapture->getId(),
                ]
            );
        }

        if (!$isLogged) {
            $this->log($leadCapture, $target, $data, $isNew);
        }
    }

    /**
     * Confirm opt-in.
     *
     * @throws BadRequest
     * @throws Error
     * @throws NotFound
     * @param string $id A unique ID.
     */
    public function confirmOptIn(string $id): ConfirmResult
    {
        if ($id === '' || trim($id) !== $id) {
            throw new NotFound("LeadCapture Confirm: UniqueId not found.");
        }

        /** @var ?UniqueId $uniqueId */
        $uniqueId = $this->entityManager
            ->getRDBRepository(UniqueId::ENTITY_TYPE)
            ->where(['name' => $id])
            ->findOne();

        if (!$uniqueId) {
            throw new NotFound("LeadCapture Confirm: UniqueId not found.");
        }

        $parsed = $this->parseConfirmUniqueIdData($uniqueId);

        $terminateAt = $uniqueId->getTerminateAt();

        if ($terminateAt && time() > $terminateAt->toTimestamp()) {
            return new ConfirmResult(
                ConfirmResult::STATUS_EXPIRED,
                $this->defaultLanguage
                    ->translateLabel('optInConfirmationExpired', 'messages', LeadCapture::ENTITY_TYPE)
            );
        }

        /** @var ?LeadCapture $leadCapture */
        $leadCapture = $this->entityManager->getEntityById(LeadCapture::ENTITY_TYPE, $parsed['leadCaptureId']);

        if (!$leadCapture || !$leadCapture->isActive()) {
            throw new NotFound("LeadCapture Confirm: LeadCapture not found or inactive.");
        }

        if (!$parsed['isProcessed']) {
            /** @var ConfirmResult $result */
            $result = $this->entityManager->getTransactionManager()->run(
                function () use ($id): ConfirmResult {
                    /** @var ?UniqueId $lockedUniqueId */
                    $lockedUniqueId = $this->entityManager
                        ->getRDBRepository(UniqueId::ENTITY_TYPE)
                        ->where(['name' => $id])
                        ->forUpdate()
                        ->findOne();

                    if (!$lockedUniqueId) {
                        throw new NotFound("LeadCapture Confirm: UniqueId not found.");
                    }

                    $lockedParsed = $this->parseConfirmUniqueIdData($lockedUniqueId);

                    $lockedTerminateAt = $lockedUniqueId->getTerminateAt();

                    if ($lockedTerminateAt && time() > $lockedTerminateAt->toTimestamp()) {
                        return new ConfirmResult(
                            ConfirmResult::STATUS_EXPIRED,
                            $this->defaultLanguage
                                ->translateLabel('optInConfirmationExpired', 'messages', LeadCapture::ENTITY_TYPE)
                        );
                    }

                    /** @var ?LeadCapture $lockedLeadCapture */
                    $lockedLeadCapture = $this->entityManager->getEntityById(
                        LeadCapture::ENTITY_TYPE,
                        $lockedParsed['leadCaptureId']
                    );

                    if (!$lockedLeadCapture || !$lockedLeadCapture->isActive()) {
                        throw new NotFound("LeadCapture Confirm: LeadCapture not found or inactive.");
                    }

                    if (!$lockedParsed['isProcessed']) {
                        $this->filterData($lockedLeadCapture, $lockedParsed['data']);

                        $this->proceed(
                            $lockedLeadCapture,
                            $lockedParsed['data'],
                            $lockedParsed['leadId'],
                            $lockedParsed['isLogged']
                        );

                        $lockedUniqueIdData = $lockedParsed['uniqueIdData'];
                        $lockedUniqueIdData->isProcessed = true;

                        $lockedUniqueId->set('data', $lockedUniqueIdData);

                        $this->entityManager->saveEntity($lockedUniqueId);
                    }

                    return new ConfirmResult(
                        ConfirmResult::STATUS_SUCCESS,
                        $lockedLeadCapture->getOptInConfirmationSuccessMessage(),
                        $lockedLeadCapture->getId(),
                        $lockedLeadCapture->getName()
                    );
                }
            );

            return $result;
        }

        return new ConfirmResult(
            ConfirmResult::STATUS_SUCCESS,
            $leadCapture->getOptInConfirmationSuccessMessage(),
            $leadCapture->getId(),
            $leadCapture->getName()
        );
    }

    /**
     * @return array{
     *     uniqueIdData: stdClass,
     *     data: stdClass,
     *     leadCaptureId: string,
     *     leadId: ?string,
     *     isLogged: bool,
     *     isProcessed: bool,
     * }
     * @throws Error
     * @throws NotFound
     */
    private function parseConfirmUniqueIdData(UniqueId $uniqueId): array
    {
        $targetType = $uniqueId->get('targetType');

        if ($targetType !== null && $targetType !== LeadCapture::ENTITY_TYPE) {
            throw new NotFound("LeadCapture Confirm: UniqueId not found.");
        }

        $uniqueIdData = $uniqueId->has('data') ? $uniqueId->get('data') : $uniqueId->getData();

        if ($targetType === null && $uniqueIdData === null) {
            throw new NotFound("LeadCapture Confirm: UniqueId not found.");
        }

        if (!$uniqueIdData instanceof stdClass) {
            throw new Error("LeadCapture Confirm: data not found.");
        }

        if (
            $targetType === null &&
            (
                property_exists($uniqueIdData, 'eventType') ||
                (
                    !property_exists($uniqueIdData, 'leadCaptureId') &&
                    !property_exists($uniqueIdData, 'data')
                )
            )
        ) {
            throw new NotFound("LeadCapture Confirm: UniqueId not found.");
        }

        $data = $uniqueIdData->data ?? null;

        if (!$data instanceof stdClass) {
            throw new Error("LeadCapture Confirm: data not found.");
        }

        $leadCaptureId = $uniqueIdData->leadCaptureId ?? null;

        if (!is_string($leadCaptureId) || $leadCaptureId === '' || trim($leadCaptureId) !== $leadCaptureId) {
            throw new Error("LeadCapture Confirm: leadCaptureId not found.");
        }

        $leadId = $uniqueIdData->leadId ?? null;

        if ($leadId !== null && (!is_string($leadId) || $leadId === '' || trim($leadId) !== $leadId)) {
            throw new Error("LeadCapture Confirm: invalid leadId.");
        }

        $isLogged = $uniqueIdData->isLogged ?? false;

        if (!is_bool($isLogged)) {
            throw new Error("LeadCapture Confirm: invalid isLogged.");
        }

        $isProcessed = $uniqueIdData->isProcessed ?? false;

        if (!is_bool($isProcessed)) {
            throw new Error("LeadCapture Confirm: invalid isProcessed.");
        }

        return [
            'uniqueIdData' => $uniqueIdData,
            'data' => $data,
            'leadCaptureId' => $leadCaptureId,
            'leadId' => $leadId,
            'isLogged' => $isLogged,
            'isProcessed' => $isProcessed,
        ];
    }

    /**
     * @throws BadRequest
     * @throws Error
     */
    private function getLeadWithPopulatedData(LeadCapture $leadCapture, stdClass $data): Lead
    {
        $lead = $this->entityManager->getRDBRepositoryByClass(Lead::class)->getNew();

        $fieldList = $leadCapture->getFieldList();

        if ($fieldList === []) {
            throw new Error('No field list specified.');
        }

        $this->sanitizePhoneNumber($fieldList, $data, $leadCapture);
        $this->validateInputFieldTypes($fieldList, $data);
        $this->serviceContainer->getByClass(Lead::class)->sanitizeInput($data);

        $this->setFields($fieldList, $data, $lead);

        if ($leadCapture->getLeadSource()) {
            $lead->setSource($leadCapture->getLeadSource());
        }

        $this->setPipeline($leadCapture, $lead);

        if ($leadCapture->getCampaignId()) {
            $lead->setCampaign(Link::create($leadCapture->getCampaignId()));
        }

        if ($leadCapture->getTargetTeamId()) {
            $lead->addLinkMultipleId(Field::TEAMS, $leadCapture->getTargetTeamId());
        }

        $validationParams = ValidationParams::create()->withTypeSkipFieldList(ValidationType::REQUIRED, $fieldList);

        $this->fieldValidationManager->process($lead, $data, $validationParams);

        foreach ($fieldList as $field) {
            if (!$leadCapture->isFieldRequired($field)) {
                continue;
            }

            $notValid = $this->fieldValidationManager->check($lead, $field, ValidationType::REQUIRED, $data, true);

            if (!$notValid) {
                $failure = new ValidationFailure(Lead::ENTITY_TYPE, $field, ValidationType::REQUIRED);

                throw ValidationError::create($failure);
            }
        }

        return $lead;
    }

    /**
     * @return array{
     *   contact: ?Contact,
     *   lead: ?Lead,
     * }
     */
    private function findLeadDuplicates(LeadCapture $leadCapture, Lead $lead): array
    {
        $duplicate = null;
        $contact = null;

        $emailAddress = $lead->getEmailAddress();
        $phoneNumber = $lead->getPhoneNumber();

        if ($emailAddress || $phoneNumber) {
            $groupOr = [];

            if ($emailAddress) {
                $groupOr['emailAddress'] = $emailAddress;
            }

            if ($phoneNumber) {
                $groupOr['phoneNumber'] = $phoneNumber;
            }

            if ($lead->isNew() && $leadCapture->duplicateCheck()) {
                $duplicate = $this->entityManager
                    ->getRDBRepository(Lead::ENTITY_TYPE)
                    ->where(['OR' => $groupOr])
                    ->findOne();
            }

            if ($leadCapture->subscribeToTargetList() && $leadCapture->subscribeContactToTargetList()) {
                $contact = $this->entityManager
                    ->getRDBRepository(Contact::ENTITY_TYPE)
                    ->where(['OR' => $groupOr])
                    ->findOne();
            }
        }

        return [
            'contact' => $contact,
            'lead' => $duplicate,
        ];
    }

    private function isTargetOptedIn(Entity $target, string $targetListId): bool
    {
        $targetList = $this->entityManager->getEntityById(TargetList::ENTITY_TYPE, $targetListId);

        if (!$targetList) {
            return false;
        }

        $isAlreadyOptedIn = $this->entityManager
            ->getRDBRepository($target->getEntityType())
            ->getRelation($target, 'targetLists')
            ->isRelated($targetList);

        if (!$isAlreadyOptedIn) {
            return false;
        }

        $link = null;

        if ($target->getEntityType() === Contact::ENTITY_TYPE) {
            $link = 'contacts';
        }

        if ($target->getEntityType() === Lead::ENTITY_TYPE) {
            $link = 'leads';
        }

        if (!$link) {
            return false;
        }

        $targetFound = $this->entityManager
            ->getRDBRepository(TargetList::ENTITY_TYPE)
            ->getRelation($targetList, $link)
            ->where([
                'id' => $target->getId(),
            ])
            ->findOne();

        if ($targetFound && $targetFound->get('targetListIsOptedOut')) {
            return false;
        }

        return true;
    }

    private function log(
        LeadCapture $leadCapture,
        Entity $target,
        stdClass $data,
        bool $isNew = true
    ): void {

        $logRecord = $this->entityManager->getNewEntity(LeadCaptureLogRecord::ENTITY_TYPE);

        $logRecord->set([
            'targetId' => $target->hasId() ? $target->getId() : null,
            'targetType' => $target->getEntityType(),
            'leadCaptureId' => $leadCapture->getId(),
            'isCreated' => $isNew,
            'data' => $data,
        ]);

        if (isset($data->description) && is_string($data->description) && $data->description !== '') {
            $logRecord->set('description', $data->description);
        }

        $this->entityManager->saveEntity($logRecord);
    }

    /**
     * @param string[] $fieldList
     * @throws BadRequest
     */
    private function setFields(array $fieldList, stdClass $data, Lead $lead): void
    {
        $this->unsetAttributes($data);

        $isEmpty = true;

        foreach ($fieldList as $field) {
            if ($field === Field::NAME) {
                $name = $data->{Field::NAME} ?? null;

                if (is_string($name) && !isset($data->firstName) && !isset($data->lastName)) {
                    $name = trim($name);

                    if ($name !== '') {
                        $parts = explode(' ', $name);

                        $lastName = array_pop($parts);
                        $firstName = implode(' ', $parts);

                        $lead->setFirstName($firstName);
                        $lead->setLastName($lastName);

                        $isEmpty = false;
                    }

                    continue;
                }
            }

            $attributeList = $this->fieldUtil->getActualAttributeList(Lead::ENTITY_TYPE, $field);

            foreach ($attributeList as $attribute) {
                if (!property_exists($data, $attribute)) {
                    continue;
                }

                $value = $data->$attribute;

                if ($attribute === 'description' && $value !== null && !is_string($value)) {
                    continue;
                }

                if (
                    is_string($value) &&
                    (
                        trim($value) === '' ||
                        preg_replace('/^[\s\x00]+|[\s\x00]+$/u', '', $value) === ''
                    )
                ) {
                    continue;
                }

                $lead->set($attribute, $value);

                if (!empty($value)) {
                    $isEmpty = false;
                }
            }
        }

        if ($isEmpty) {
            throw new BadRequest('empty');
        }
    }

    /**
     * @param string[] $fieldList
     * @throws BadRequest
     */
    private function sanitizePhoneNumber(
        array $fieldList,
        stdClass $data,
        LeadCapture $leadCapture
    ): void {

        if (
            !in_array('phoneNumber', $fieldList, true) ||
            !property_exists($data, 'phoneNumber') ||
            $data->phoneNumber === null
        ) {
            return;
        }

        if (!is_string($data->phoneNumber)) {
            throw new BadRequest('Invalid phoneNumber.');
        }

        $data->phoneNumber = $this->phoneNumberSanitizer
            ->sanitize($data->phoneNumber, $leadCapture->getPhoneNumberCountry());
    }

    /**
     * @param string[] $fieldList
     * @throws BadRequest
     */
    private function validateInputFieldTypes(array $fieldList, stdClass $data): void
    {
        foreach ($fieldList as $field) {
            $type = $this->fieldUtil->getFieldType(Lead::ENTITY_TYPE, $field);

            if ($type === null) {
                continue;
            }

            if (in_array($type, ['phone', 'date', 'datetime', 'datetimeOptional'], true)) {
                $this->assertStringOrNullAttribute($data, $field);

                if ($type === 'datetimeOptional') {
                    $this->assertStringOrNullAttribute($data, $field . 'Date');
                }

                continue;
            }

            if (in_array($type, ['link', 'linkOne', 'file', 'image'], true)) {
                $this->assertStringOrNullAttribute($data, $field . 'Id');
                $this->assertStringOrNullAttribute($data, $field . 'Name');

                continue;
            }

            if ($type === 'linkParent') {
                $this->assertStringOrNullAttribute($data, $field . 'Id');
                $this->assertStringOrNullAttribute($data, $field . 'Type');
                $this->assertStringOrNullAttribute($data, $field . 'Name');

                continue;
            }

            if (in_array($type, ['int', 'float', 'decimal', 'enumInt', 'enumFloat', 'duration', 'currency'], true)) {
                if (property_exists($data, $field) && $data->$field !== null) {
                    $value = $data->$field;

                    if (
                        !is_int($value) &&
                        !(is_float($value) && is_finite($value)) &&
                        !(is_string($value) && ($value === '' || (is_numeric($value) && is_finite((float) $value))))
                    ) {
                        throw new BadRequest("Invalid {$field}.");
                    }
                }

                if ($type === 'currency') {
                    $this->assertStringOrNullAttribute($data, $field . 'Currency');
                }

                continue;
            }

            if ($type === 'personName') {
                $this->assertScalarOrNullAttribute($data, $field);

                foreach ($this->fieldUtil->getActualAttributeList(Lead::ENTITY_TYPE, $field) as $attribute) {
                    $this->assertScalarOrNullAttribute($data, $attribute);
                }

                continue;
            }

            if ($type === 'address') {
                foreach ($this->fieldUtil->getActualAttributeList(Lead::ENTITY_TYPE, $field) as $attribute) {
                    $this->assertScalarOrNullAttribute($data, $attribute);
                }

                continue;
            }

            if (
                in_array(
                    $type,
                    [
                        'varchar',
                        'text',
                        'wysiwyg',
                        'enum',
                        'email',
                        'url',
                        'barcode',
                        'colorpicker',
                        'number',
                        'password',
                        'autoincrement',
                        'bool',
                        'foreign',
                    ],
                    true
                )
            ) {
                $this->assertScalarOrNullAttribute($data, $field);
            }
        }
    }

    /**
     * @throws BadRequest
     */
    private function assertStringOrNullAttribute(stdClass $data, string $attribute): void
    {
        if (
            property_exists($data, $attribute) &&
            $data->$attribute !== null &&
            !is_string($data->$attribute)
        ) {
            throw new BadRequest("Invalid {$attribute}.");
        }
    }

    /**
     * @throws BadRequest
     */
    private function assertScalarOrNullAttribute(stdClass $data, string $attribute): void
    {
        if (
            property_exists($data, $attribute) &&
            $data->$attribute !== null &&
            !is_scalar($data->$attribute)
        ) {
            throw new BadRequest("Invalid {$attribute}.");
        }
    }

    private function unsetAttributes(stdClass $data): void
    {
        unset($data->{Field::EMAIL_ADDRESS . 'Data'});
        unset($data->{Field::EMAIL_ADDRESS . 'IsInvalid'});
        unset($data->{Field::EMAIL_ADDRESS . 'IsOptedOut'});

        unset($data->{Field::PHONE_NUMBER . 'Data'});
        unset($data->{Field::PHONE_NUMBER . 'IsInvalid'});
        unset($data->{Field::PHONE_NUMBER . 'IsOptedOut'});
    }

    /**
     * @throws NotFound
     */
    private function getLeadCapture(string $apiKey): LeadCapture
    {
        if ($apiKey === '' || trim($apiKey) !== $apiKey) {
            throw new NotFound('API key is not valid.');
        }

        $leadCapture = $this->entityManager
            ->getRDBRepositoryByClass(LeadCapture::class)
            ->where([
                'apiKey' => $apiKey,
                'isActive' => true,
            ])
            ->findOne();

        if (!$leadCapture || !$leadCapture->isActive()) {
            throw new NotFound('API key is not valid.');
        }

        return $leadCapture;
    }

    /**
     * @throws NotFound
     */
    private function getLeadCaptureByFormId(string $id): LeadCapture
    {
        if ($id === '' || trim($id) !== $id) {
            throw new NotFound('Form ID is not valid.');
        }

        $leadCapture = $this->entityManager
            ->getRDBRepositoryByClass(LeadCapture::class)
            ->where([
                'formId' => $id,
                'isActive' => true,
                'formEnabled' => true,
            ])
            ->findOne();

        if (!$leadCapture || !$leadCapture->isActive() || !$leadCapture->hasFormEnabled()) {
            throw new NotFound('Form ID is not valid.');
        }

        return $leadCapture;
    }

    private function setPipeline(LeadCapture $leadCapture, Lead $lead): void
    {
        if (
            !$this->pipelineMetadataProvider->isEnabled(Lead::ENTITY_TYPE) ||
            !$leadCapture->getPipeline()
        ) {
            return;
        }

        $pipeline = $leadCapture->getPipeline();

        $lead->set(Field::PIPELINE . 'Id', $pipeline->getId());
        $lead->set(Field::PIPELINE . 'Name', $pipeline->getName());

        $firstStage = $pipeline->getStages()[0] ?? null;

        if (!$firstStage) {
            return;
        }

        $lead->set(Field::PIPELINE_STAGE . 'Id', $firstStage->getId());
        $lead->set(Field::PIPELINE_STAGE . 'Name', $firstStage->getName());
    }

    private function filterData(LeadCapture $leadCapture, stdClass $data): void
    {
        $this->unsetAttributes($data);

        $fieldList = $leadCapture->getFieldList();

        $attributeList = [];

        foreach ($fieldList as $field) {
            $fieldAttributeList = $this->fieldUtil->getActualAttributeList(Lead::ENTITY_TYPE, $field);

            $attributeList = array_merge($attributeList, $fieldAttributeList);

            if (
                $field === Field::NAME ||
                $this->fieldUtil->getFieldType(Lead::ENTITY_TYPE, $field) === 'personName'
            ) {
                $attributeList[] = $field;
            }
        }

        foreach (array_keys(get_object_vars($data)) as $k) {
            if (!in_array($k, $attributeList, true)) {
                unset($data->$k);
            }
        }
    }
}
