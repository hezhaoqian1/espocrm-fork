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

namespace Espo\Modules\Crm\Business\Event;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\Di\LogAware;
use Espo\Core\Di\MetadataAware;
use Espo\Core\Field\DateTime as DateTimeField;
use Espo\Core\Field\LinkParent;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Mail\Sender\AttachmentContainer;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Preferences;
use Espo\Entities\UniqueId;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\ORM\Entity;
use Espo\Entities\User;
use Espo\Core\Utils\Util;
use Espo\Core\Htmlizer\HtmlizerFactory as HtmlizerFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\SmtpParams;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\TemplateFileManager;

use DateTime;

/**
 * Do not use. Use `Espo\Modules\Crm\Tools\Meeting\Invitation\Sender`.
 * @internal
 */
class Invitations implements InjectableFactoryAware, MetadataAware, LogAware
{
    private const TYPE_INVITATION = 'invitation';
    private const TYPE_CANCELLATION = 'cancellation';

    private ?InjectableFactory $injectableFactory = null;
    private ?Metadata $metadata = null;
    private ?Log $log = null;
    private ?UserAclManagerProvider $userAclManagerProvider = null;

    /**
     * Some dependencies are unused to keep backward compatibility.
     * @todo Revise.
     */
    public function __construct(
        private EntityManager $entityManager,
        private ?SmtpParams $smtpParams,
        private EmailSender $emailSender,
        private Language $language,
        private TemplateFileManager $templateFileManager,
        private HtmlizerFactory $htmlizerFactory,
        private ApplicationConfig $applicationConfig,
        private DateTimeUtil $dateTime,
    ) {}

    public function setInjectableFactory(InjectableFactory $injectableFactory): void
    {
        $this->injectableFactory = $injectableFactory;
        $this->userAclManagerProvider = null;
    }

    public function setMetadata(Metadata $metadata): void
    {
        $this->metadata = $metadata;
    }

    public function setLog(Log $log): void
    {
        $this->log = $log;
    }

    /**
     * @throws SendingError
     */
    public function sendInvitation(Entity $entity, Entity $invitee, string $link, ?string $emailAddress = null): void
    {
        $this->sendInternal($entity, $invitee, $link, self::TYPE_INVITATION, $emailAddress);
    }

    /**
     * @throws SendingError
     */
    public function sendCancellation(Entity $entity, Entity $invitee, string $link, ?string $emailAddress = null): void
    {
        $this->sendInternal($entity, $invitee, $link, self::TYPE_CANCELLATION, $emailAddress);
    }

    /**
     * @throws SendingError
     */
    private function sendInternal(
        Entity $entity,
        Entity $invitee,
        string $link,
        string $type,
        ?string $emailAddress,
    ): void {

        /** @var ?string $emailAddress */
        $emailAddress ??= $invitee->get(Field::EMAIL_ADDRESS);

        if (!$emailAddress) {
            return;
        }

        $isUserInvitee = $invitee instanceof User;
        $inviteeAcl = null;
        $canReadEvent = true;

        if ($isUserInvitee) {
            $inviteeAcl = $this->createInviteeAcl($invitee);
            $canReadEvent = $inviteeAcl !== null && $this->canReadEntityRecord($inviteeAcl, $entity);
        }

        if ($isUserInvitee) {
            if ($canReadEvent) {
                try {
                    $htmlizer = $this->htmlizerFactory->createForUser($invitee);
                } catch (NotAvailable) {
                    $canReadEvent = false;
                    $inviteeAcl = null;
                    $htmlizer = $this->htmlizerFactory->createNoAcl();
                }
            } else {
                $htmlizer = $this->htmlizerFactory->createNoAcl();
            }
        } else {
            $htmlizer = $this->htmlizerFactory->createNoAcl();
        }

        $canReadDateStart = $canReadEvent && (
            !$isUserInvitee ||
            ($inviteeAcl !== null && $this->canReadEntityField($inviteeAcl, $entity->getEntityType(), 'dateStart'))
        );

        $uid = $type === self::TYPE_INVITATION && (!$isUserInvitee || $canReadEvent)
            ? $this->createUniqueId($entity, $invitee, $link, $canReadDateStart)
            : null;

        $renderEntity = $canReadEvent ? $entity : null;
        $data = $this->prepareData($entity, $uid, $invitee, $inviteeAcl, $canReadEvent);

        $subjectTpl = $this->templateFileManager->getTemplate($type, 'subject', $entity->getEntityType());
        $subjectTpl = str_replace(["\n", "\r"], '', $subjectTpl);

        $bodyTpl = $this->templateFileManager->getTemplate($type, 'body', $entity->getEntityType());

        $subject = $htmlizer->render(
            $renderEntity,
            $subjectTpl,
            $data,
            true,
            true
        );

        $body = $htmlizer->render(
            $renderEntity,
            $bodyTpl,
            $data,
            false,
            true
        );

        $email = $this->entityManager->getRDBRepositoryByClass(Email::class)->getNew();

        $email
            ->addToAddress($emailAddress)
            ->setSubject($subject)
            ->setBody($body)
            ->setIsHtml();

        if ($canReadEvent) {
            $email->setParent(LinkParent::fromEntity($entity));
        }

        $attachmentName = ucwords($this->language->translateLabel($entity->getEntityType(), 'scopeNames')) . '.ics';

        $attachment = $this->entityManager->getRDBRepositoryByClass(Attachment::class)->getNew();

        $attachment
            ->setName($attachmentName)
            ->setType('text/calendar')
            ->setContents($this->buildIcsContents($entity, $type, $invitee, $inviteeAcl, $canReadEvent));

        $sender = $this->emailSender->create()->withoutInlineAttachments();

        if ($this->smtpParams) {
            $sender->withSmtpParams($this->smtpParams);
        }

        $method = 'REQUEST';

        if ($type === self::TYPE_CANCELLATION) {
            $method = 'CANCEL';
        }

        $container = new AttachmentContainer(
            attachment: $attachment,
            inline: true,
            contentTypeParams: [
                'charset' => 'utf-8',
                'method' => $method,
            ],
        );

        $sender
            ->withAttachments([$container])
            ->send($email);
    }

    private function createUniqueId(
        Entity $entity,
        Entity $invitee,
        string $link,
        bool $includeDateStart = true,
    ): UniqueId {
        $uid = $this->entityManager->getRDBRepositoryByClass(UniqueId::class)->getNew();

        $uid->setData([
            'eventType' => $entity->getEntityType(),
            'eventId' => $entity->getId(),
            'inviteeId' => $invitee->getId(),
            'inviteeType' => $invitee->getEntityType(),
            'link' => $link,
            'dateStart' => $includeDateStart ? $entity->get('dateStart') : null,
        ]);

        if ($entity->get('dateEnd')) {
            $terminateAt = $entity->get('dateEnd');
        } else {
            $dt = new DateTime();
            $dt->modify('+1 month');

            $terminateAt = $dt->format(DateTimeUtil::SYSTEM_DATE_TIME_FORMAT);
        }

        $uid->setTarget(LinkParent::fromEntity($entity));
        $uid->setTerminateAt(DateTimeField::fromString($terminateAt));

        $this->entityManager->saveEntity($uid);

        return $uid;
    }

    protected function getIcsContents(Entity $entity, string $type): string
    {
        return $this->buildIcsContents($entity, $type);
    }

    private function buildIcsContents(
        Entity $entity,
        string $type,
        ?Entity $invitee = null,
        ?Acl $resolvedAcl = null,
        ?bool $resolvedCanReadEvent = null,
    ): string {
        $status = $type === self::TYPE_CANCELLATION ?
            Ics::STATUS_CANCELLED :
            Ics::STATUS_CONFIRMED;

        $method = $type === self::TYPE_CANCELLATION ?
            Ics::METHOD_CANCEL :
            Ics::METHOD_REQUEST;

        $acl = $resolvedAcl;
        $isUserInvitee = $invitee instanceof User;
        $canReadEvent = $resolvedCanReadEvent ?? true;

        if ($isUserInvitee && $resolvedCanReadEvent === null) {
            $acl = $this->createInviteeAcl($invitee);
            $canReadEvent = $acl !== null && $this->canReadEntityRecord($acl, $entity);
        }

        if ($canReadEvent) {
            $uid = $entity->getId();

            if ($entity instanceof Meeting || $entity instanceof Call) {
                $uid = $entity->getUid() ?? $uid;
            }
        } else {
            $uid = Util::generateId();
        }

        $entityType = $entity->getEntityType();
        $addressList = [];
        $organizerName = null;
        $organizerAddress = null;
        $attendees = [];
        $summary = null;
        $description = null;
        $startDate = null;
        $endDate = null;

        if ($canReadEvent) {
            $canReadSummary = !$isUserInvitee ||
                ($acl !== null && $this->canReadEntityField($acl, $entityType, Field::NAME));

            if ($canReadSummary) {
                $summary = $entity->get(Field::NAME);
            }

            if (!$isUserInvitee || ($acl !== null && $this->canReadEntityField($acl, $entityType, 'dateStart'))) {
                $rawStart = $entity->get('dateStart');

                if (is_string($rawStart) && $rawStart !== '') {
                    $parsedStart = strtotime($rawStart);
                    $startDate = $parsedStart !== false ? $parsedStart : null;
                }
            }

            if (!$isUserInvitee || ($acl !== null && $this->canReadEntityField($acl, $entityType, 'dateEnd'))) {
                $rawEnd = $entity->get('dateEnd');

                if (is_string($rawEnd) && $rawEnd !== '') {
                    $parsedEnd = strtotime($rawEnd);
                    $endDate = $parsedEnd !== false ? $parsedEnd : null;
                }
            }

            // Internal description is shown only to internal non-Portal Users (matching body.tpl
            // `{{#if isUser}}`) and must respect User field-level READ ACL.
            if (
                $isUserInvitee &&
                !$invitee->isPortal() &&
                $acl !== null &&
                $this->canReadEntityField($acl, $entityType, 'description')
            ) {
                $description = $entity->get('description');
            }

            $canReadOrganizerLink = !$isUserInvitee || (
                $acl !== null &&
                $this->canReadEntityLink($acl, $entityType, Field::ASSIGNED_USER) &&
                $this->canCheckScopeRead($acl, User::ENTITY_TYPE)
            );

            if ($canReadOrganizerLink) {
                /** @var ?User $user */
                $user = $this->entityManager
                    ->getRelation($entity, Field::ASSIGNED_USER)
                    ->findOne();

                if ($user && (!$isUserInvitee || ($acl !== null && $this->canReadEntityRecord($acl, $user)))) {
                    if (!$isUserInvitee || ($acl !== null && $this->canReadEntityField($acl, User::ENTITY_TYPE, Field::EMAIL_ADDRESS))) {
                        $organizerAddress = $user->getEmailAddress();

                        if ($organizerAddress) {
                            $organizerName = !$isUserInvitee || ($acl !== null && $this->canReadPersonName($acl, User::ENTITY_TYPE, $user))
                                ? $user->getName()
                                : null;
                        }
                    }
                }
            }

            if ($entity instanceof Meeting || $entity instanceof Call) {
                $attendees = $this->getAttendees($entity, $addressList, $acl, $isUserInvitee);
            }
        }

        $ics = new Ics('//EspoCRM//EspoCRM Calendar//EN', [
            'method' => $method,
            'status' => $status,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'uid' => $uid,
            'summary' => $summary,
            'organizer' => $organizerAddress ? [$organizerAddress, $organizerName] : null,
            'attendees' => $attendees,
            'description' => $description,
        ]);

        return $ics->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function prepareData(
        Entity $entity,
        ?UniqueId $uid,
        Entity $invitee,
        ?Acl $acl = null,
        bool $canReadEvent = true,
    ): array {
        $data = [];

        $siteUrl = $this->applicationConfig->getSiteUrl();

        $isInternalReadableUser = $invitee instanceof User && !$invitee->isPortal() && $canReadEvent;

        if ($isInternalReadableUser) {
            $data['recordUrl'] = "$siteUrl/#{$entity->getEntityType()}/view/{$entity->getId()}";
            $data['isUser'] = true;
        }

        if ($uid) {
            $part = "$siteUrl?entryPoint=eventConfirmation&action=";

            $data['acceptLink'] = $part . 'accept&uid=' . $uid->getIdValue();
            $data['declineLink'] = $part . 'decline&uid=' . $uid->getIdValue();
            $data['tentativeLink'] = $part . 'tentative&uid=' . $uid->getIdValue();
        }

        $data['inviteeName'] = $invitee->get(Field::NAME);
        $data['entityType'] = $this->language->translateLabel($entity->getEntityType(), 'scopeNames');
        $data['entityTypeLowerFirst'] = Util::mbLowerCaseFirst($data['entityType']);

        [$timeZone, $language] = $this->getTimeZoneAndLanguage($invitee);

        $data['timeZone'] = $timeZone;

        $canReadDateStart = $canReadEvent && (
            !$invitee instanceof User ||
            ($acl !== null && $this->canReadEntityField($acl, $entity->getEntityType(), 'dateStart'))
        );

        $data['dateStartFull'] = $canReadDateStart
            ? $this->prepareDateStartFull($entity, $timeZone, $language)
            : null;

        return $data;
    }

    /**
     * @param string[] $addressList
     * @return array{string, ?string, ?string}[]
     */
    private function getAttendees(
        Meeting|Call $entity,
        array $addressList,
        ?Acl $acl = null,
        bool $enforceAcl = false,
    ): array {
        $attendees = [];
        $normalizedList = array_map(static fn (string $a): string => strtolower($a), $addressList);
        $entityType = $entity->getEntityType();

        $linkSpecs = [
            Meeting::LINK_USERS => User::ENTITY_TYPE,
            Meeting::LINK_CONTACTS => Contact::ENTITY_TYPE,
            Meeting::LINK_LEADS => Lead::ENTITY_TYPE,
        ];

        foreach ($linkSpecs as $link => $foreignEntityType) {
            if (
                $enforceAcl &&
                (
                    $acl === null ||
                    !$this->canReadEntityLink($acl, $entityType, $link) ||
                    !$this->canCheckScopeRead($acl, $foreignEntityType) ||
                    !$this->canReadEntityField($acl, $foreignEntityType, Field::EMAIL_ADDRESS)
                )
            ) {
                continue;
            }

            /** @var iterable<User|Contact|Lead> $collection */
            $collection = $this->entityManager
                ->getRelation($entity, $link)
                ->find();

            foreach ($collection as $it) {
                if ($enforceAcl && ($acl === null || !$this->canReadEntityRecord($acl, $it))) {
                    continue;
                }

                $address = $it->getEmailAddress();

                if (!$address) {
                    continue;
                }

                $normalized = strtolower($address);

                if (in_array($normalized, $normalizedList, true)) {
                    continue;
                }

                $normalizedList[] = $normalized;

                $name = !$enforceAcl || ($acl !== null && $this->canReadPersonName($acl, $foreignEntityType, $it))
                    ? $it->getName()
                    : null;

                $attendees[] = [$address, $name, $this->getStatus($it)];
            }
        }

        return $attendees;
    }

    private function createInviteeAcl(User $invitee): ?Acl
    {
        if (
            !$invitee->isFetched() ||
            !$invitee->hasId() ||
            !$invitee->has(User::FIELD_TYPE) ||
            !$invitee->isActive()
        ) {
            return null;
        }

        if ($this->userAclManagerProvider === null && $this->injectableFactory !== null) {
            $this->userAclManagerProvider = $this->injectableFactory->create(UserAclManagerProvider::class);
        }

        if ($this->userAclManagerProvider === null) {
            $this->log?->warning(
                'Invitations: InjectableFactory is not set; failing closed on User invitee ACL checks.'
            );

            return null;
        }

        try {
            $aclManager = $this->userAclManagerProvider->get($invitee);
        } catch (NotAvailable) {
            return null;
        }

        if ($invitee->isPortal() && !$aclManager instanceof PortalAclManager) {
            return null;
        }

        $acl = $aclManager->createUserAcl($invitee);

        if ($invitee->isPortal() && !$acl instanceof PortalAcl) {
            return null;
        }

        return $acl;
    }

    private function canCheckScopeRead(Acl $acl, string $scope): bool
    {
        try {
            return $acl->checkScope($scope, Table::ACTION_READ);
        } catch (NotImplemented) {
            return false;
        }
    }

    private function canReadEntityRecord(Acl $acl, Entity $entity): bool
    {
        try {
            return $acl->checkEntityRead($entity);
        } catch (NotImplemented) {
            return false;
        }
    }

    private function canReadEntityField(Acl $acl, string $entityType, string $field): bool
    {
        if (!$acl->checkField($entityType, $field, Table::ACTION_READ)) {
            return false;
        }

        if (in_array($field, $acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ), true)) {
            return false;
        }

        if (in_array($field, $acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ), true)) {
            return false;
        }

        return true;
    }

    private function canReadEntityLink(Acl $acl, string $entityType, string $link): bool
    {
        if (!$this->canReadEntityField($acl, $entityType, $link)) {
            return false;
        }

        if (!$acl->checkLink($entityType, $link)) {
            return false;
        }

        return !in_array($link, $acl->getScopeForbiddenLinkList($entityType), true);
    }

    private function canReadPersonName(Acl $acl, string $entityType, Entity $entity): bool
    {
        if (!$this->canReadEntityField($acl, $entityType, Field::NAME)) {
            return false;
        }

        $forbiddenFields = $acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenAttrs = $acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);

        $isPersonName = in_array($entityType, [User::ENTITY_TYPE, Contact::ENTITY_TYPE, Lead::ENTITY_TYPE], true) ||
            $this->metadata?->get(['entityDefs', $entityType, 'fields', Field::NAME, 'type']) === FieldType::PERSON_NAME;

        if ($isPersonName) {
            foreach (['firstName', 'middleName', 'lastName'] as $part) {
                if (
                    in_array($part, $forbiddenFields, true) ||
                    in_array($part, $forbiddenAttrs, true)
                ) {
                    return false;
                }
            }
        }

        if ($entityType === User::ENTITY_TYPE) {
            if (
                $this->isPersonNameUsingFallback($entity) &&
                !$this->canReadEntityField($acl, User::ENTITY_TYPE, 'userName')
            ) {
                return false;
            }
        }

        if ($entityType === Lead::ENTITY_TYPE) {
            if ($this->isPersonNameUsingFallback($entity)) {
                if ($entity->get('accountName')) {
                    return $this->canReadEntityField($acl, Lead::ENTITY_TYPE, 'accountName');
                }

                if ($entity->get(Field::EMAIL_ADDRESS)) {
                    return $this->canReadEntityField($acl, Lead::ENTITY_TYPE, Field::EMAIL_ADDRESS);
                }

                if ($entity->get(Field::PHONE_NUMBER)) {
                    return $this->canReadEntityField($acl, Lead::ENTITY_TYPE, Field::PHONE_NUMBER);
                }
            }
        }

        return true;
    }

    /**
     * Determines whether `User::getNameInternal()` / `Lead::getNameInternal()` falls back
     * from `firstName`/`middleName`/`lastName` to secondary attributes (accounting for
     * `personNameFormat` omitting `middleName` under `firstLast`/`lastFirst` and PHP falsy `'0'`).
     */
    private function isPersonNameUsingFallback(Entity $entity): bool
    {
        $first = $entity->get('firstName');
        $middle = $entity->get('middleName');
        $last = $entity->get('lastName');

        $firstTrim = is_string($first) ? trim($first) : '';
        $middleTrim = is_string($middle) ? trim($middle) : '';
        $lastTrim = is_string($last) ? trim($last) : '';

        $normalize = static fn (string $v): string => (string) preg_replace('/\s+/', ' ', trim($v));

        $candidates = [
            trim($firstTrim . ' ' . $lastTrim),
            trim($lastTrim . ' ' . $firstTrim),
            implode(' ', array_values(array_filter(
                [$firstTrim, $middleTrim, $lastTrim],
                static fn (string $v): bool => $v !== ''
            ))),
            implode(' ', array_values(array_filter(
                [$lastTrim, $firstTrim, $middleTrim],
                static fn (string $v): bool => $v !== ''
            ))),
        ];

        if ($lastTrim !== '' && $firstTrim !== '') {
            $candidates[] = $lastTrim . ', ' . $firstTrim;
        }

        if ($lastTrim !== '' && ($firstTrim !== '' || $middleTrim !== '')) {
            $candidates[] = $lastTrim . ', ' . trim($firstTrim . ' ' . $middleTrim);
        }

        $allowed = array_values(array_filter(
            array_map($normalize, $candidates),
            static fn (string $v): bool => $v !== '' && $v !== '0'
        ));

        if ($allowed === []) {
            return true;
        }

        $resolvedName = $entity->get(Field::NAME);

        if (!is_string($resolvedName)) {
            return true;
        }

        $normalizedResolved = $normalize($resolvedName);

        if ($normalizedResolved === '' || $normalizedResolved === '0') {
            return true;
        }

        return !in_array($normalizedResolved, $allowed, true);
    }

    /**
     * @return array{string, string}
     */
    private function getTimeZoneAndLanguage(Entity $invitee): array
    {
        $timeZone = $this->applicationConfig->getTimeZone();
        $language = $this->applicationConfig->getLanguage();

        if ($invitee instanceof User) {
            $preferences = $this->entityManager
                ->getRepositoryByClass(Preferences::class)
                ->getById($invitee->getId());

            if ($preferences && $preferences->getTimeZone()) {
                $timeZone = $preferences->getTimeZone();
            }

            if ($preferences && $preferences->getLanguage()) {
                $language = $preferences->getLanguage();
            }
        }

        return [$timeZone, $language];
    }

    /**
     * @todo Take into account the invitees time format if a user.
     */
    private function prepareDateStartFull(Entity $entity, string $timeZone, string $language): ?string
    {
        $format = "dddd, MMMM Do, YYYY";

        if ($entity->get('dateStartDate')) {
            $value = $entity->get('dateStartDate');

            return $this->dateTime->convertSystemDate($value, $format, $language);
        }

        $value = $entity->get('dateStart');

        if (!$value) {
            return null;
        }

        $format = $this->applicationConfig->getTimeFormat() . ", " . $format;

        return $this->dateTime->convertSystemDateTime($value, $timeZone, $format, $language);
    }

    private function getStatus(User|Contact|Lead $invitee): ?string
    {
        $status = $invitee->get('acceptanceStatus');

        return match ($status) {
            Meeting::ATTENDEE_STATUS_ACCEPTED => 'ACCEPTED',
            Meeting::ATTENDEE_STATUS_DECLINED => 'DECLINED',
            Meeting::ATTENDEE_STATUS_TENTATIVE => 'TENTATIVE',
            default => null,
        };
    }
}
