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
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\Field\DateTime as DateTimeField;
use Espo\Core\Field\LinkParent;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Mail\Sender\AttachmentContainer;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\Config\ApplicationConfig;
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
class Invitations
{
    private const TYPE_INVITATION = 'invitation';
    private const TYPE_CANCELLATION = 'cancellation';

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
        private ?Acl $acl = null,
        private ?User $user = null,
        private ?Metadata $metadata = null,
    ) {}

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

        $uid = $type === self::TYPE_INVITATION ? $this->createUniqueId($entity, $invitee, $link) : null;

        /** @var ?string $emailAddress */
        $emailAddress ??= $invitee->get(Field::EMAIL_ADDRESS);

        if (!$emailAddress) {
            return;
        }

        $htmlizer = $invitee instanceof User ?
            $this->htmlizerFactory->createForUser($invitee) :
            $this->htmlizerFactory->createNoAcl();

        $data = $this->prepareData($entity, $uid, $invitee);

        $subjectTpl = $this->templateFileManager->getTemplate($type, 'subject', $entity->getEntityType());
        $subjectTpl = str_replace(["\n", "\r"], '', $subjectTpl);

        $bodyTpl = $this->templateFileManager->getTemplate($type, 'body', $entity->getEntityType());

        $subject = $htmlizer->render(
            $entity,
            $subjectTpl,
            $data,
            true,
            true
        );

        $body = $htmlizer->render(
            $entity,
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
            ->setIsHtml()
            ->setParent(LinkParent::fromEntity($entity));

        $attachmentName = ucwords($this->language->translateLabel($entity->getEntityType(), 'scopeNames')) . '.ics';

        $attachment = $this->entityManager->getRDBRepositoryByClass(Attachment::class)->getNew();

        $attachment
            ->setName($attachmentName)
            ->setType('text/calendar')
            ->setContents($this->getIcsContents($entity, $type));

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

    private function createUniqueId(Entity $entity, Entity $invitee, string $link): UniqueId
    {
        $uid = $this->entityManager->getRDBRepositoryByClass(UniqueId::class)->getNew();

        $uid->setData([
            'eventType' => $entity->getEntityType(),
            'eventId' => $entity->getId(),
            'inviteeId' => $invitee->getId(),
            'inviteeType' => $invitee->getEntityType(),
            'link' => $link,
            'dateStart' => $entity->get('dateStart'),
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
        $acl = $this->getEffectiveAcl();
        $entityType = $entity->getEntityType();

        $user = null;

        if ($acl === null || $this->canReadRelationLink($acl, $entityType, Field::ASSIGNED_USER, User::ENTITY_TYPE)) {
            /** @var ?User $fetchedUser */
            $fetchedUser = $this->entityManager
                ->getRelation($entity, Field::ASSIGNED_USER)
                ->findOne();

            if ($fetchedUser !== null && ($acl === null || $this->canReadEntity($acl, $fetchedUser))) {
                $user = $fetchedUser;
            }
        }

        $addressList = [];

        $organizerName = null;
        $organizerAddress = null;

        if ($user) {
            if ($acl === null || $this->canReadEmailAddress($acl, User::ENTITY_TYPE)) {
                $organizerAddress = $user->getEmailAddress();
            }

            if ($acl === null) {
                $organizerName = $user->getName();
            } elseif ($this->canReadAttendeeName($acl, User::ENTITY_TYPE)) {
                $organizerName = $this->resolveAuthorizedName($acl, $user);
            }

            /*if ($organizerAddress) {
                $addressList[] = $organizerAddress;
            }*/
        }

        $status = $type === self::TYPE_CANCELLATION ?
            Ics::STATUS_CANCELLED :
            Ics::STATUS_CONFIRMED;

        $method = $type === self::TYPE_CANCELLATION ?
            Ics::METHOD_CANCEL :
            Ics::METHOD_REQUEST;

        $attendees = [];

        $uid = $entity->getId();

        if ($entity instanceof Meeting || $entity instanceof Call) {
            $attendees = $this->getAttendees($entity, $addressList);

            $uid = $entity->getUid() ?? $uid;
        }

        $summary = ($acl === null || $this->canReadSimpleField($acl, $entityType, Field::NAME))
            ? $entity->get(Field::NAME)
            : null;
        $description = ($acl === null || $this->canReadSimpleField($acl, $entityType, 'description'))
            ? $entity->get('description')
            : null;

        $ics = new Ics('//EspoCRM//EspoCRM Calendar//EN', [
            'method' => $method,
            'status' => $status,
            'startDate' => strtotime($entity->get('dateStart')),
            'endDate' => strtotime($entity->get('dateEnd')),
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
    private function prepareData(Entity $entity, ?UniqueId $uid, Entity $invitee): array
    {
        $data = [];

        $siteUrl = $this->applicationConfig->getSiteUrl();

        $data['recordUrl'] = "$siteUrl/#{$entity->getEntityType()}/view/{$entity->getId()}";

        if ($uid) {
            $part = "$siteUrl?entryPoint=eventConfirmation&action=";

            $data['acceptLink'] = $part . 'accept&uid=' . $uid->getIdValue();
            $data['declineLink'] = $part . 'decline&uid=' . $uid->getIdValue();
            $data['tentativeLink'] = $part . 'tentative&uid=' . $uid->getIdValue();
        }

        if ($invitee instanceof User) {
            $data['isUser'] = true;
        }

        $acl = $this->getEffectiveAcl();

        if ($acl === null) {
            $data['inviteeName'] = $invitee->get(Field::NAME);
        } elseif ($this->canReadAttendeeName($acl, $invitee->getEntityType())) {
            $data['inviteeName'] = $this->resolveAuthorizedName($acl, $invitee);
        } else {
            $data['inviteeName'] = null;
        }
        $data['entityType'] = $this->language->translateLabel($entity->getEntityType(), 'scopeNames');
        $data['entityTypeLowerFirst'] = Util::mbLowerCaseFirst($data['entityType']);

        [$timeZone, $language] = $this->getTimeZoneAndLanguage($invitee);

        $data['timeZone'] = $timeZone;
        $data['dateStartFull'] = $this->prepareDateStartFull($entity, $timeZone, $language);

        return $data;
    }

    /**
     * @param string[] $addressList
     * @return array{string, ?string, ?string}[]
     */
    private function getAttendees(Meeting|Call $entity, array $addressList): array
    {
        $acl = $this->getEffectiveAcl();
        $entityType = $entity->getEntityType();
        $attendees = [];

        $linkEntityTypeMap = [
            Meeting::LINK_USERS => User::ENTITY_TYPE,
            Meeting::LINK_CONTACTS => Contact::ENTITY_TYPE,
            Meeting::LINK_LEADS => Lead::ENTITY_TYPE,
        ];

        foreach ($linkEntityTypeMap as $link => $foreignEntityType) {
            if ($acl !== null) {
                if (
                    !$this->canReadRelationLink($acl, $entityType, $link, $foreignEntityType) ||
                    !$this->canReadEmailAddress($acl, $foreignEntityType)
                ) {
                    continue;
                }
            }

            $canReadName = $acl === null || $this->canReadAttendeeName($acl, $foreignEntityType);

            /** @var iterable<User|Contact|Lead> $items */
            $items = $this->entityManager
                ->getRelation($entity, $link)
                ->find();

            foreach ($items as $it) {
                if ($acl !== null && !$this->canReadEntity($acl, $it)) {
                    continue;
                }

                $address = $it->getEmailAddress();

                if (!$address || in_array($address, $addressList, true)) {
                    continue;
                }

                $addressList[] = $address;
                $name = null;

                if ($canReadName) {
                    $name = $acl === null
                        ? $it->getName()
                        : $this->resolveAuthorizedName($acl, $it);
                }

                $attendees[] = [$address, $name, $this->getStatus($it)];
            }
        }

        return $attendees;
    }

    private function getEffectiveAcl(): ?Acl
    {
        if ($this->acl === null) {
            return null;
        }

        if ($this->user !== null && $this->user->isSystem()) {
            return null;
        }

        return $this->acl;
    }

    private function canReadRelationLink(Acl $acl, string $entityType, string $link, string $foreignEntityType): bool
    {
        $forbiddenFields = $acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenLinks = $acl->getScopeForbiddenLinkList($entityType, Table::ACTION_READ);
        $forbiddenAttributes = $acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);

        try {
            $canReadForeignScope = $acl->checkScope($foreignEntityType, Table::ACTION_READ);
        } catch (NotImplemented) {
            $canReadForeignScope = false;
        }

        return
            $acl->checkField($entityType, $link, Table::ACTION_READ) &&
            !in_array($link, $forbiddenFields, true) &&
            !in_array($link, $forbiddenLinks, true) &&
            !in_array($link, $forbiddenAttributes, true) &&
            !in_array($link . 'Id', $forbiddenAttributes, true) &&
            !in_array($link . 'Name', $forbiddenAttributes, true) &&
            !in_array($link . 'Ids', $forbiddenAttributes, true) &&
            !in_array($link . 'Names', $forbiddenAttributes, true) &&
            !in_array($link . 'Columns', $forbiddenAttributes, true) &&
            $canReadForeignScope;
    }

    private function canReadEntity(Acl $acl, Entity $entity): bool
    {
        try {
            return $acl->checkEntityRead($entity);
        } catch (NotImplemented) {
            return false;
        }
    }

    private function canReadEmailAddress(Acl $acl, string $entityType): bool
    {
        $forbiddenFields = $acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenAttributes = $acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);
        $forbiddenLinks = $acl->getScopeForbiddenLinkList($entityType, Table::ACTION_READ);

        return
            $acl->checkField($entityType, Field::EMAIL_ADDRESS, Table::ACTION_READ) &&
            !in_array(Field::EMAIL_ADDRESS, $forbiddenFields, true) &&
            !in_array(Field::EMAIL_ADDRESS, $forbiddenAttributes, true) &&
            !in_array('emailAddressData', $forbiddenAttributes, true) &&
            !in_array('emailAddresses', $forbiddenFields, true) &&
            !in_array('emailAddresses', $forbiddenLinks, true);
    }

    private function canReadAttendeeName(Acl $acl, string $entityType): bool
    {
        $forbiddenFields = $acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenAttributes = $acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);

        if (
            !$acl->checkField($entityType, Field::NAME, Table::ACTION_READ) ||
            in_array(Field::NAME, $forbiddenFields, true) ||
            in_array(Field::NAME, $forbiddenAttributes, true)
        ) {
            return false;
        }

        $isPersonName =
            $this->metadata?->get(['entityDefs', $entityType, 'fields', Field::NAME, 'type']) === FieldType::PERSON_NAME ||
            in_array($entityType, [User::ENTITY_TYPE, Contact::ENTITY_TYPE, Lead::ENTITY_TYPE], true);

        if ($isPersonName) {
            foreach (['firstName', 'middleName', 'lastName'] as $part) {
                if (
                    !$acl->checkField($entityType, $part, Table::ACTION_READ) ||
                    in_array($part, $forbiddenFields, true) ||
                    in_array($part, $forbiddenAttributes, true)
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    private function resolveAuthorizedName(Acl $acl, Entity $entity): ?string
    {
        $entityType = $entity->getEntityType();

        if ($entity instanceof Lead || $entityType === Lead::ENTITY_TYPE) {
            $clone = clone $entity;
            $clone->clear('accountName');
            $clone->clear('emailAddress');
            $clone->clear('phoneNumber');
            $rawName = $clone->get(Field::NAME);

            if (is_string($rawName) && trim($rawName) !== '') {
                return $rawName;
            }

            foreach (['accountName', 'emailAddress', 'phoneNumber'] as $fallbackField) {
                if (!$this->canReadLeadFallbackField($acl, $entityType, $fallbackField)) {
                    continue;
                }

                $val = $entity->get($fallbackField);

                if (is_string($val) && $val !== '') {
                    return $val;
                }
            }

            return null;
        }

        if ($entity instanceof User || $entityType === User::ENTITY_TYPE) {
            $clone = clone $entity;
            $clone->clear('userName');
            $rawName = $clone->get(Field::NAME);

            if (is_string($rawName) && trim($rawName) !== '') {
                return $rawName;
            }

            if ($this->canReadSimpleField($acl, $entityType, 'userName')) {
                $val = $entity->get('userName');

                return is_string($val) && $val !== '' ? $val : null;
            }

            return null;
        }

        $name = $entity->get(Field::NAME);

        return is_string($name) && $name !== '' ? $name : null;
    }

    private function canReadLeadFallbackField(Acl $acl, string $entityType, string $field): bool
    {
        if ($field === Field::EMAIL_ADDRESS) {
            return $this->canReadEmailAddress($acl, $entityType);
        }

        if (!$this->canReadSimpleField($acl, $entityType, $field)) {
            return false;
        }

        if ($field === 'phoneNumber') {
            $forbiddenFields = $acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
            $forbiddenAttributes = $acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);
            $forbiddenLinks = $acl->getScopeForbiddenLinkList($entityType, Table::ACTION_READ);

            return
                !in_array('phoneNumberData', $forbiddenAttributes, true) &&
                !in_array('phoneNumbers', $forbiddenFields, true) &&
                !in_array('phoneNumbers', $forbiddenLinks, true);
        }

        return true;
    }

    private function canReadSimpleField(Acl $acl, string $entityType, string $field): bool
    {
        $forbiddenFields = $acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenAttributes = $acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);

        return
            $acl->checkField($entityType, $field, Table::ACTION_READ) &&
            !in_array($field, $forbiddenFields, true) &&
            !in_array($field, $forbiddenAttributes, true);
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
