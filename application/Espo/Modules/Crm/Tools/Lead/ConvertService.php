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

namespace Espo\Modules\Crm\Tools\Lead;

use Countable;
use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\ConflictSilent;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\EmailAddress as EmailAddressValue;
use Espo\Core\Field\EmailAddressGroup;
use Espo\Core\Field\PhoneNumber as PhoneNumberValue;
use Espo\Core\Field\PhoneNumberGroup;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\CreateParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Json;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Document;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\Tools\Lead\Convert\Params;
use Espo\Modules\Crm\Tools\Lead\Convert\Values;
use Espo\ORM\Collection;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Tools\Stream\Service as StreamService;
use InvalidArgumentException;
use stdClass;

class ConvertService
{
    public function __construct(
        private Acl $acl,
        private ServiceContainer $recordServiceContainer,
        private EntityManager $entityManager,
        private User $user,
        private StreamService $streamService,
        private Metadata $metadata,
        private FieldUtil $fieldUtil,
    ) {}

    /**
     * Convert a lead.
     *
     * @throws Forbidden
     * @throws Conflict
     * @throws NotFound
     * @throws BadRequest
     */
    public function convert(string $id, Values $records, Params $params): Lead
    {
        $lead = $this->getLead($id);

        $this->checkCreateAccess($records);

        if ($lead->getStatus() === Lead::STATUS_CONVERTED) {
            throw new Conflict('Lead is already converted.');
        }

        if (!$params->skipDuplicateCheck()) {
            $this->processDuplicateCheck($records);
        }

        /** @var Lead $convertedLead */
        $convertedLead = $this->entityManager->getTransactionManager()->run(
            function () use ($id, $records): Lead {
                $lockedLead = $this->lockLeadForConvert($id);

                if (!$lockedLead || (bool) $lockedLead->get(Attribute::DELETED)) {
                    throw new NotFound();
                }

                if ($lockedLead->get('status') === Lead::STATUS_CONVERTED) {
                    throw new Conflict('Lead is already converted.');
                }

                $lead = $this->getLead($id);

                if ($lead->getStatus() === Lead::STATUS_CONVERTED) {
                    throw new Conflict('Lead is already converted.');
                }

                $this->checkCreateAccess($records);

                $createdAccount = $this->processAccount(
                    lead: $lead,
                    records: $records,
                );

                $contact = $this->processContact(
                    lead: $lead,
                    records: $records,
                    account: $createdAccount,
                );

                $selectedAccount = $createdAccount === null
                    ? $this->getSelectedAccount($contact)
                    : null;

                $account = $createdAccount ?? $selectedAccount;

                $editableAccount = $createdAccount ?? (
                    $selectedAccount && $this->acl->checkEntityEdit($selectedAccount)
                        ? $selectedAccount
                        : null
                );

                if ($selectedAccount && $editableAccount && !$selectedAccount->get('originalLeadId')) {
                    $lead->setCreatedAccount($selectedAccount);
                }

                $opportunity = $this->processOpportunity(
                    lead: $lead,
                    records: $records,
                    account: $account,
                    contact: $contact,
                );

                $lead->setStatus(Lead::STATUS_CONVERTED);

                $this->entityManager->saveEntity($lead);

                $this->processLinks($lead, $account, $editableAccount, $contact, $opportunity);
                $this->processStream($lead, $account, $contact, $opportunity);

                return $lead;
            }
        );

        return $convertedLead;
    }

    private function lockLeadForConvert(string $id): ?Lead
    {
        return $this->entityManager
            ->getRDBRepositoryByClass(Lead::class)
            ->select([Attribute::ID, Attribute::DELETED, 'status'])
            ->where([Attribute::ID => $id])
            ->forUpdate()
            ->findOne();
    }

    /**
     * Get values for the conversion form.
     *
     * @throws Forbidden
     * @throws NotFound
     */
    public function getValues(string $id): Values
    {
        $lead = $this->getLead($id);

        $values = Values::create();

        /** @var string[] $entityList */
        $entityList = $this->metadata->get('entityDefs.Lead.convertEntityList') ?? [];

        $ignoreAttributeList = [
            Field::CREATED_AT,
            Field::MODIFIED_AT,
            Field::MODIFIED_BY . 'Id',
            Field::MODIFIED_BY . 'Name',
            Field::CREATED_BY . 'Id',
            Field::CREATED_BY . 'Name',
        ];

        /** @var array<string, array<string, string>> $convertFieldsDefs */
        $convertFieldsDefs = $this->metadata->get('entityDefs.Lead.convertFields') ?? [];

        foreach ($entityList as $entityType) {
            if (!$this->acl->checkScope($entityType, Acl\Table::ACTION_CREATE)) {
                continue;
            }

            $attributes = [];
            $fieldMap = [];

            /** @var string[] $fieldList */
            $fieldList = array_keys($this->metadata->get('entityDefs.Lead.fields', []));

            foreach ($fieldList as $field) {
                if (!$this->metadata->get("entityDefs.$entityType.fields.$field")) {
                    continue;
                }

                if (
                    $this->metadata->get(['entityDefs', $entityType, 'fields', $field, 'type'])
                    !==
                    $this->metadata->get(['entityDefs', 'Lead', 'fields', $field, 'type'])
                ) {
                    continue;
                }

                $fieldMap[$field] = $field;
            }

            if (array_key_exists($entityType, $convertFieldsDefs)) {
                foreach ($convertFieldsDefs[$entityType] as $field => $leadField) {
                    $fieldMap[$field] = $leadField;
                }
            }

            foreach ($fieldMap as $field => $leadField) {
                $type = $this->metadata->get(['entityDefs', $entityType, 'fields', $field, 'type']);

                if (in_array($type, [FieldType::FILE, FieldType::IMAGE])) {
                    if (!$this->canCopyLeadRelationField($lead, $leadField, $entityType, $field)) {
                        continue;
                    }

                    $attachment = $this->getRelatedOne($lead, $leadField);

                    if ($attachment instanceof Attachment && !$attachment->isBeingUploaded()) {
                        $attachment = $this->getAttachmentRepository()->getCopiedAttachment($attachment);

                        $idAttribute = $field . 'Id';
                        $nameAttribute = $field . 'Name';

                        $attributes[$idAttribute] = $attachment->getId();
                        $attributes[$nameAttribute] = $attachment->getName();
                    }

                    continue;
                }

                if ($type === FieldType::ATTACHMENT_MULTIPLE) {
                    if (!$this->canCopyLeadRelationField($lead, $leadField, $entityType, $field)) {
                        continue;
                    }

                    /** @var Collection<Attachment> & Countable $attachmentList */
                    $attachmentList = $this->entityManager
                        ->getRelation($lead, $leadField)
                        ->where(['field' => $leadField])
                        ->find();

                    if (count($attachmentList)) {
                        $idList = [];
                        $nameHash = (object) [];
                        $typeHash = (object) [];

                        foreach ($attachmentList as $attachment) {
                            if ($attachment->isBeingUploaded()) {
                                continue;
                            }

                            $attachment = $this->getAttachmentRepository()->getCopiedAttachment($attachment);

                            $idList[] = $attachment->getId();

                            $nameHash->{$attachment->getId()} = $attachment->getName();
                            $typeHash->{$attachment->getId()} = $attachment->getType();
                        }

                        $attributes[$field . 'Ids'] = $idList;
                        $attributes[$field . 'Names'] = $nameHash;
                        $attributes[$field . 'Types'] = $typeHash;
                    }

                    continue;
                }

                if ($type === FieldType::LINK_MULTIPLE) {
                    if (!$this->canCopyLeadRelationField($lead, $leadField, $entityType, $field)) {
                        continue;
                    }

                    $attributes[$field . 'Ids'] = $lead->get($leadField . 'Ids');
                    $attributes[$field . 'Names'] = $lead->get($leadField . 'Names');
                    $attributes[$field . 'Columns'] = $lead->get($leadField . 'Columns');

                    continue;
                }

                $leadAttributeList = $this->fieldUtil->getAttributeList(Lead::ENTITY_TYPE, $leadField);

                $attributeList = $this->fieldUtil->getAttributeList($entityType, $field);

                if (count($attributeList) !== count($leadAttributeList)) {
                    continue;
                }

                foreach ($attributeList as $i => $attribute) {
                    if (in_array($attribute, $ignoreAttributeList)) {
                        continue;
                    }

                    $leadAttribute = $leadAttributeList[$i] ?? null;

                    if (!$leadAttribute || !$lead->has($leadAttribute)) {
                        continue;
                    }

                    $attributes[$attribute] = $lead->get($leadAttribute);
                }
            }

            $values = $values->with($entityType, (object) $attributes);
        }

        return $values;
    }

    private function getAttachmentRepository(): AttachmentRepository
    {
        /** @var AttachmentRepository */
        return $this->entityManager->getRepository(Attachment::ENTITY_TYPE);
    }

    /**
     * @throws Forbidden
     * @throws BadRequest
     * @throws Conflict
     */
    private function processAccount(Lead $lead, Values $records): ?Account
    {
        if (!$records->has(Account::ENTITY_TYPE)) {
            return null;
        }

        if (!$this->acl->checkScope(Account::ENTITY_TYPE, Acl\Table::ACTION_CREATE)) {
            throw new Forbidden("No 'create' access for Account.");
        }

        $values = $records->get(Account::ENTITY_TYPE);

        $service = $this->recordServiceContainer->getByClass(Account::class);

        $account = $service->create($values, CreateParams::create()->withSkipDuplicateCheck())->getEntity();

        $lead->setCreatedAccount($account);

        return $account;
    }

    /**
     * @throws Forbidden
     * @throws BadRequest
     * @throws Conflict
     */
    private function processContact(
        Lead $lead,
        Values $records,
        ?Account $account,
    ): ?Contact {

        if (!$records->has(Contact::ENTITY_TYPE)) {
            return null;
        }

        if (!$this->acl->checkScope(Contact::ENTITY_TYPE, Acl\Table::ACTION_CREATE)) {
            throw new Forbidden("No 'create' access for Contact.");
        }

        $values = $records->get(Contact::ENTITY_TYPE);

        if ($account) {
            $values->accountId = $account->getId();

            if ($lead->getTitle()) {
                $values->accountsColumns = (object) [
                    $account->getId() => (object) [
                        Contact::COLUMN_ACCOUNTS_ROLE => $lead->getTitle(),
                    ],
                ];
            }
        }

        $service = $this->recordServiceContainer->getByClass(Contact::class);

        $contact = $service->create($values, CreateParams::create()->withSkipDuplicateCheck())->getEntity();

        $lead->set('createdContactId', $contact->getId());

        return $contact;
    }

    /**
     * @throws Forbidden
     * @throws BadRequest
     * @throws Conflict
     */
    private function processOpportunity(
        Lead $lead,
        Values $records,
        ?Account $account,
        ?Contact $contact,
    ): ?Opportunity {

        if (!$records->has(Opportunity::ENTITY_TYPE)) {
            return null;
        }

        if (!$this->acl->checkScope(Opportunity::ENTITY_TYPE, Acl\Table::ACTION_CREATE)) {
            throw new Forbidden("No 'create' access for Opportunity.");
        }

        $values = $records->get(Opportunity::ENTITY_TYPE);

        if ($account) {
            $values->accountId = $account->getId();
        }

        if ($contact) {
            $values->contactId = $contact->getId();
        }

        $service = $this->recordServiceContainer->getByClass(Opportunity::class);

        $opportunity = $service->create($values, CreateParams::create()->withSkipDuplicateCheck())->getEntity();

        if ($contact) {
            $this->entityManager
                ->getRelation($contact, 'opportunities')
                ->relate($opportunity);
        }

        $lead->set('createdOpportunityId', $opportunity->getId());

        return $opportunity;
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function getLead(string $id): Lead
    {
        $lead = $this->recordServiceContainer
            ->getByClass(Lead::class)
            ->getEntity($id);

        if (!$lead || (bool) $lead->get(Attribute::DELETED)) {
            throw new NotFound();
        }

        if (!$this->acl->checkEntityEdit($lead)) {
            throw new Forbidden("No edit access.");
        }

        return $lead;
    }

    private function processLinks(
        Lead $lead,
        ?Account $account,
        ?Account $editableAccount,
        ?Contact $contact,
        ?Opportunity $opportunity,
    ): void {

        $leadRepository = $this->entityManager->getRDBRepositoryByClass(Lead::class);

        $hasContact = $contact !== null && $contact->hasId();
        $hasAccount = $account !== null && $account->hasId();
        $hasEditableAccount = $editableAccount !== null && $editableAccount->hasId();
        $hasOpportunity = $opportunity !== null && $opportunity->hasId();
        $hasReparentTarget = $hasOpportunity || $hasAccount;

        $canRelateMeetingContacts = $hasContact && $this->canEditFieldAndLink(Meeting::ENTITY_TYPE, 'contacts');
        $canReparentMeeting = $hasReparentTarget && $this->canEditFieldAndLink(Meeting::ENTITY_TYPE, 'parent');

        if (
            ($canRelateMeetingContacts || $canReparentMeeting) &&
            $this->acl->checkScope(Meeting::ENTITY_TYPE, Acl\Table::ACTION_EDIT)
        ) {
            /** @var Collection<Meeting> $meetings */
            $meetings = $leadRepository
                ->getRelation($lead, 'meetings')
                ->find();

            foreach ($meetings as $meeting) {
                if (!$this->acl->checkEntityEdit($meeting)) {
                    continue;
                }

                if ($canRelateMeetingContacts && $contact !== null) {
                    $this->entityManager
                        ->getRDBRepository(Meeting::ENTITY_TYPE)
                        ->getRelation($meeting, 'contacts')
                        ->relate($contact);
                }

                if (!$canReparentMeeting || !$this->isParentLead($meeting, $lead)) {
                    continue;
                }

                if ($hasOpportunity && $opportunity !== null) {
                    $meeting->set('parentId', $opportunity->getId());
                    $meeting->set('parentType', Opportunity::ENTITY_TYPE);

                    $this->entityManager->saveEntity($meeting);
                } else if ($hasAccount && $account !== null) {
                    $meeting->set('parentId', $account->getId());
                    $meeting->set('parentType', Account::ENTITY_TYPE);

                    $this->entityManager->saveEntity($meeting);
                }
            }
        }

        $canRelateCallContacts = $hasContact && $this->canEditFieldAndLink(Call::ENTITY_TYPE, 'contacts');
        $canReparentCall = $hasReparentTarget && $this->canEditFieldAndLink(Call::ENTITY_TYPE, 'parent');

        if (
            ($canRelateCallContacts || $canReparentCall) &&
            $this->acl->checkScope(Call::ENTITY_TYPE, Acl\Table::ACTION_EDIT)
        ) {
            /** @var Collection<Call> $calls */
            $calls = $leadRepository
                ->getRelation($lead, 'calls')
                ->find();

            foreach ($calls as $call) {
                if (!$this->acl->checkEntityEdit($call)) {
                    continue;
                }

                if ($canRelateCallContacts && $contact !== null) {
                    $this->entityManager
                        ->getRelation($call, 'contacts')
                        ->relate($contact);
                }

                if (!$canReparentCall || !$this->isParentLead($call, $lead)) {
                    continue;
                }

                if ($hasOpportunity && $opportunity !== null) {
                    $call->set('parentId', $opportunity->getId());
                    $call->set('parentType', Opportunity::ENTITY_TYPE);

                    $this->entityManager->saveEntity($call);
                } else if ($hasAccount && $account !== null) {
                    $call->set('parentId', $account->getId());
                    $call->set('parentType', Account::ENTITY_TYPE);

                    $this->entityManager->saveEntity($call);
                }
            }
        }

        $canReparentEmail = $hasReparentTarget && $this->canEditFieldAndLink(Email::ENTITY_TYPE, 'parent');

        if (
            $canReparentEmail &&
            $this->acl->checkScope(Email::ENTITY_TYPE, Acl\Table::ACTION_EDIT)
        ) {
            /** @var Collection<Email> $emails */
            $emails = $leadRepository
                ->getRelation($lead, 'emails')
                ->where([
                    'parentType' => Lead::ENTITY_TYPE,
                    'parentId' => $lead->getId(),
                ])
                ->find();

            foreach ($emails as $email) {
                if (!$this->isParentLead($email, $lead) || !$this->acl->checkEntityEdit($email)) {
                    continue;
                }

                if ($hasOpportunity && $opportunity !== null) {
                    $email->set('parentId', $opportunity->getId());
                    $email->set('parentType', Opportunity::ENTITY_TYPE);

                    $this->entityManager->saveEntity($email, [
                        SaveOption::SKIP_MODIFIED_BY => true,
                    ]);
                } else if ($hasAccount && $account !== null) {
                    $email->set('parentId', $account->getId());
                    $email->set('parentType', Account::ENTITY_TYPE);

                    $this->entityManager->saveEntity($email, [
                        SaveOption::SKIP_MODIFIED_BY => true,
                    ]);
                }
            }
        }

        $canRelateDocumentAccounts = $hasEditableAccount && $this->canEditFieldAndLink(Document::ENTITY_TYPE, 'accounts');
        $canRelateDocumentOpportunities = $hasOpportunity && $this->canEditFieldAndLink(Document::ENTITY_TYPE, 'opportunities');

        if (
            ($canRelateDocumentAccounts || $canRelateDocumentOpportunities) &&
            $this->acl->checkScope(Document::ENTITY_TYPE, Acl\Table::ACTION_EDIT)
        ) {
            /** @var Collection<Document> $documents */
            $documents = $leadRepository
                ->getRelation($lead, 'documents')
                ->find();

            foreach ($documents as $document) {
                if (!$this->acl->checkEntityEdit($document)) {
                    continue;
                }

                if ($canRelateDocumentAccounts && $editableAccount !== null) {
                    $this->entityManager
                        ->getRelation($document, 'accounts')
                        ->relate($editableAccount);
                }

                if ($canRelateDocumentOpportunities && $opportunity !== null) {
                    $this->entityManager
                        ->getRelation($document, 'opportunities')
                        ->relate($opportunity);
                }
            }
        }
    }

    private function canEditFieldAndLink(string $entityType, string $name): bool
    {
        return
            $this->acl->checkField($entityType, $name, Acl\Table::ACTION_EDIT) &&
            $this->acl->checkLink($entityType, $name, Acl\Table::ACTION_EDIT);
    }

    private function canCopyLeadRelationField(
        Lead $lead,
        string $leadField,
        string $targetEntityType,
        string $targetField,
    ): bool {
        return
            $lead->hasRelation($leadField) &&
            $this->acl->checkField(Lead::ENTITY_TYPE, $leadField, Acl\Table::ACTION_READ) &&
            $this->acl->checkLink(Lead::ENTITY_TYPE, $leadField, Acl\Table::ACTION_READ) &&
            $this->canEditFieldAndLink($targetEntityType, $targetField);
    }

    private function isParentLead(Entity $entity, Lead $lead): bool
    {
        return
            $entity->get('parentType') === Lead::ENTITY_TYPE &&
            $entity->get('parentId') === $lead->getId();
    }

    private function processStream(
        Lead $lead,
        ?Account $account,
        ?Contact $contact,
        ?Opportunity $opportunity
    ): void {

        if (!$this->streamService->checkIsFollowed($lead, $this->user->getId())) {
            return;
        }

        if ($opportunity && $opportunity->hasId()) {
            $this->streamService->followEntity($opportunity, $this->user->getId());
        }

        if ($account && $account->hasId()) {
            $this->streamService->followEntity($account, $this->user->getId());
        }

        if ($contact && $contact->hasId()) {
            $this->streamService->followEntity($contact, $this->user->getId());
        }
    }

    private function getSelectedAccount(?Contact $contact): ?Account
    {
        if (!$contact) {
            return null;
        }

        if (!$contact->getAccount()) {
            return null;
        }

        $account = $this->entityManager
            ->getRDBRepositoryByClass(Account::class)
            ->getById($contact->getAccount()->getId());

        if ($account && !$this->acl->checkEntityRead($account)) {
            return null;
        }

        return $account;
    }

    /**
     * @throws Forbidden
     */
    private function checkCreateAccess(Values $records): void
    {
        foreach ([Account::ENTITY_TYPE, Contact::ENTITY_TYPE, Opportunity::ENTITY_TYPE] as $entityType) {
            if (!$records->has($entityType)) {
                continue;
            }

            if (!$this->acl->checkScope($entityType, Acl\Table::ACTION_CREATE)) {
                throw new Forbidden("No 'create' access for $entityType.");
            }
        }
    }

    /**
     * @throws BadRequest
     * @throws Conflict
     * @throws Forbidden
     */
    private function processDuplicateCheck(Values $records): void
    {
        $duplicateList = [];

        $targetMap = [
            Account::ENTITY_TYPE => Account::class,
            Contact::ENTITY_TYPE => Contact::class,
            Opportunity::ENTITY_TYPE => Opportunity::class,
        ];

        foreach ($targetMap as $entityType => $className) {
            if (!$records->has($entityType)) {
                continue;
            }

            if (!$this->acl->checkScope($entityType, Acl\Table::ACTION_CREATE)) {
                throw new Forbidden("No 'create' access for $entityType.");
            }

            $service = $this->recordServiceContainer->getByClass($className);

            $data = $records->get($entityType);

            $service->filterCreateInput($data);
            $this->validateDuplicateCheckDataStructure($entityType, $data);
            $service->sanitizeInput($data);
            $this->stripForeignFields($entityType, $data);
            $this->validateDuplicateCheckDataValues($entityType, $data);

            $entity = $this->entityManager->getRDBRepositoryByClass($className)->getNew();
            $entity->setMultiple($data);

            foreach ($service->findDuplicates($entity) ?? [] as $e) {
                $service->prepareEntityForOutput($e);

                $duplicateList[] = (object) [
                    'id' => $e->getId(),
                    'name' => $e->get(Field::NAME),
                    '_entityType' => $e->getEntityType(),
                ];
            }
        }

        if (!count($duplicateList)) {
            return;
        }

        throw ConflictSilent::createWithBody('duplicate', Json::encode($duplicateList));
    }

    /**
     * @throws BadRequest
     */
    private function validateDuplicateCheckDataStructure(string $entityType, stdClass $data): void
    {
        $fieldsDefs = $this->metadata->get(['entityDefs', $entityType, 'fields']);

        if (!is_array($fieldsDefs)) {
            return;
        }

        foreach ($fieldsDefs as $field => $defs) {
            if (!is_string($field) || !is_array($defs)) {
                continue;
            }

            $type = $defs['type'] ?? null;

            if ($type !== FieldType::EMAIL && $type !== FieldType::PHONE) {
                continue;
            }

            if (property_exists($data, $field) && $data->$field !== null && !is_string($data->$field)) {
                throw new BadRequest("Invalid '$field' value.");
            }

            $dataAttr = $field . 'Data';

            if (!property_exists($data, $dataAttr) || $data->$dataAttr === null) {
                continue;
            }

            if (!is_array($data->$dataAttr)) {
                throw new BadRequest("Invalid '$dataAttr' value.");
            }

            $itemKey = $type === FieldType::EMAIL ? 'emailAddress' : 'phoneNumber';

            foreach ($data->$dataAttr as $item) {
                if (is_array($item)) {
                    $item = (object) $item;
                }

                if (!$item instanceof stdClass) {
                    throw new BadRequest("Invalid '$dataAttr' item.");
                }

                $value = $item->$itemKey ?? null;

                if ($value !== null) {
                    $isValidType = $type === FieldType::PHONE
                        ? (is_string($value) || is_int($value) || (is_float($value) && is_finite($value)))
                        : is_string($value);

                    if (!$isValidType) {
                        throw new BadRequest("Invalid '$itemKey' in '$dataAttr'.");
                    }
                }

                if (
                    $type === FieldType::PHONE &&
                    property_exists($item, 'type') &&
                    $item->type !== null &&
                    !is_string($item->type)
                ) {
                    throw new BadRequest("Invalid 'type' in '$dataAttr'.");
                }
            }
        }
    }

    /**
     * @throws BadRequest
     */
    private function validateDuplicateCheckDataValues(string $entityType, stdClass $data): void
    {
        $fieldsDefs = $this->metadata->get(['entityDefs', $entityType, 'fields']);

        if (!is_array($fieldsDefs)) {
            return;
        }

        foreach ($fieldsDefs as $field => $defs) {
            if (!is_string($field) || !is_array($defs)) {
                continue;
            }

            $type = $defs['type'] ?? null;

            if ($type !== FieldType::EMAIL && $type !== FieldType::PHONE) {
                continue;
            }

            if (property_exists($data, $field) && $data->$field !== null && !is_string($data->$field)) {
                throw new BadRequest("Invalid '$field' value.");
            }

            $dataAttr = $field . 'Data';

            if (!property_exists($data, $dataAttr) || $data->$dataAttr === null) {
                continue;
            }

            if (!is_array($data->$dataAttr)) {
                throw new BadRequest("Invalid '$dataAttr' value.");
            }

            try {
                if ($type === FieldType::EMAIL) {
                    $emailList = [];
                    $normalizedItems = [];

                    foreach ($data->$dataAttr as $item) {
                        $obj = is_array($item) ? (object) $item : $item;

                        if (!$obj instanceof stdClass) {
                            throw new BadRequest("Invalid 'emailAddress' in '$dataAttr'.");
                        }

                        $rawEmail = $obj->emailAddress ?? null;

                        if ($rawEmail === null) {
                            continue;
                        }

                        if (!is_string($rawEmail)) {
                            throw new BadRequest("Invalid 'emailAddress' in '$dataAttr'.");
                        }

                        $trimmedEmail = trim($rawEmail);

                        if ($trimmedEmail === '') {
                            continue;
                        }

                        $obj->emailAddress = $trimmedEmail;
                        $normalizedItems[] = $obj;
                        $emailList[] = EmailAddressValue::create($trimmedEmail);
                    }

                    EmailAddressGroup::create($emailList);
                    $data->$dataAttr = $normalizedItems;
                } else {
                    $phoneList = [];
                    $normalizedItems = [];

                    foreach ($data->$dataAttr as $item) {
                        $obj = is_array($item) ? (object) $item : $item;

                        if (!$obj instanceof stdClass) {
                            throw new BadRequest("Invalid 'phoneNumber' in '$dataAttr'.");
                        }

                        $rawPhone = $obj->phoneNumber ?? null;

                        if ($rawPhone === null) {
                            continue;
                        }

                        if (
                            !is_string($rawPhone) &&
                            !is_int($rawPhone) &&
                            !(is_float($rawPhone) && is_finite($rawPhone))
                        ) {
                            throw new BadRequest("Invalid 'phoneNumber' in '$dataAttr'.");
                        }

                        $trimmedPhone = trim((string) $rawPhone);

                        if ($trimmedPhone === '') {
                            continue;
                        }

                        $obj->phoneNumber = $trimmedPhone;
                        $normalizedItems[] = $obj;

                        $phone = PhoneNumberValue::create($trimmedPhone);

                        if (isset($obj->type) && is_string($obj->type)) {
                            $phone = $phone->withType($obj->type);
                        }

                        $phoneList[] = $phone;
                    }

                    PhoneNumberGroup::create($phoneList);
                    $data->$dataAttr = $normalizedItems;
                }
            } catch (InvalidArgumentException $e) {
                throw new BadRequest($e->getMessage());
            }
        }
    }

    private function stripForeignFields(string $entityType, stdClass $data): void
    {
        $fieldsDefs = $this->metadata->get(['entityDefs', $entityType, 'fields']);

        if (!is_array($fieldsDefs)) {
            return;
        }

        foreach ($fieldsDefs as $field => $defs) {
            if (!is_string($field) || !is_array($defs)) {
                continue;
            }

            if (($defs['type'] ?? null) === FieldType::FOREIGN) {
                unset($data->$field);
            }
        }
    }


    private function getRelatedOne(Entity $entity, string $link): ?Entity
    {
        return $this->entityManager
            ->getRelation($entity, $link)
            ->findOne();
    }
}
