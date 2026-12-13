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

namespace Espo\Modules\Crm\Tools\Meeting\Invitation;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Mail\SmtpParams;
use Espo\Core\Name\Field;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\Modules\Crm\Business\Event\Invitations;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRelation;
use Espo\Tools\Email\SendService;
use LogicException;

/**
 * @since 9.0.0
 */
class Sender
{
    public const int MAX_TARGETS_COUNT = 200;

    private const string TYPE_INVITATION = 'invitation';
    private const string TYPE_CANCELLATION = 'cancellation';

    public function __construct(
        private SendService $sendService,
        private User $user,
        private InjectableFactory $injectableFactory,
        private EntityManager $entityManager,
        private Config $config,
        private Metadata $metadata,
        private Log $log,
        private ?Acl $acl = null,
    ) {}

    /**
     * @param Meeting|Call $entity
     * @param ?Invitee[] $targets
     * @return Entity[] Entities an invitation was sent to.
     * @throws SendingError
     * @throws Forbidden
     * @throws BadRequest
     */
    public function sendInvitation(Meeting|Call $entity, ?array $targets = null): array
    {
        return $this->sendInternal($entity, self::TYPE_INVITATION, $targets);
    }

    /**
     * @param Meeting|Call $entity
     * @param ?Invitee[] $targets
     * @return Entity[] Entities an invitation was sent to.
     * @throws SendingError
     * @throws Forbidden
     * @throws BadRequest
     */
    public function sendCancellation(Meeting|Call $entity, ?array $targets = null): array
    {
        return $this->sendInternal($entity, self::TYPE_CANCELLATION, $targets);
    }

    private function shouldCheckAcl(): bool
    {
        return $this->acl !== null && !$this->user->isSystem();
    }

    /**
     * @param ?array<string, Invitee> $targetMap
     * @return (User|Contact|Lead)[]
     */
    private function getRecipients(Meeting|Call $entity, string $type, ?array $targetMap): array
    {
        if ($targetMap !== null && $targetMap === []) {
            return [];
        }

        $linkEntityTypeMap = [
            Meeting::LINK_USERS => User::ENTITY_TYPE,
            Meeting::LINK_CONTACTS => Contact::ENTITY_TYPE,
            Meeting::LINK_LEADS => Lead::ENTITY_TYPE,
        ];

        $acl = $this->shouldCheckAcl() ? $this->acl : null;
        $entityType = $entity->getEntityType();

        $forbiddenFields = $acl !== null ?
            $acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ) :
            [];
        $forbiddenLinks = $acl !== null ?
            $acl->getScopeForbiddenLinkList($entityType, Table::ACTION_READ) :
            [];
        $forbiddenAttributes = $acl !== null ?
            $acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ) :
            [];

        $output = [];

        foreach ($linkEntityTypeMap as $link => $foreignEntityType) {
            if ($acl !== null) {
                try {
                    $canReadForeignScope = $acl->checkScope($foreignEntityType, Table::ACTION_READ);
                } catch (NotImplemented) {
                    $canReadForeignScope = false;
                }

                if (
                    !$acl->checkField($entityType, $link, Table::ACTION_READ) ||
                    in_array($link, $forbiddenFields, true) ||
                    in_array($link, $forbiddenLinks, true) ||
                    in_array($link, $forbiddenAttributes, true) ||
                    in_array($link . 'Ids', $forbiddenAttributes, true) ||
                    in_array($link . 'Names', $forbiddenAttributes, true) ||
                    in_array($link . 'Columns', $forbiddenAttributes, true) ||
                    !$canReadForeignScope
                ) {
                    continue;
                }

                $foreignForbiddenFields = $acl->getScopeForbiddenFieldList($foreignEntityType, Table::ACTION_READ);
                $foreignForbiddenAttributes = $acl->getScopeForbiddenAttributeList(
                    $foreignEntityType,
                    Table::ACTION_READ
                );
                $foreignForbiddenLinks = $acl->getScopeForbiddenLinkList($foreignEntityType, Table::ACTION_READ);

                if (
                    !$acl->checkField($foreignEntityType, Field::EMAIL_ADDRESS, Table::ACTION_READ) ||
                    in_array(Field::EMAIL_ADDRESS, $foreignForbiddenFields, true) ||
                    in_array(Field::EMAIL_ADDRESS, $foreignForbiddenAttributes, true) ||
                    in_array('emailAddressData', $foreignForbiddenAttributes, true) ||
                    in_array('emailAddresses', $foreignForbiddenFields, true) ||
                    in_array('emailAddresses', $foreignForbiddenLinks, true)
                ) {
                    continue;
                }
            }

            /** @var RDBRelation<User>|RDBRelation<Contact>|RDBRelation<Lead> $builder */
            $builder = $this->entityManager->getRelation($entity, $link);

            if ($targetMap === null && $type === self::TYPE_INVITATION) {
                $builder->where(['@relation.status=' => Meeting::ATTENDEE_STATUS_NONE]);
            }

            $collection = $builder->find();

            foreach ($collection as $attendee) {
                if ($acl !== null) {
                    try {
                        $canReadAttendee = $acl->checkEntityRead($attendee);
                    } catch (NotImplemented) {
                        $canReadAttendee = false;
                    }

                    if (!$canReadAttendee) {
                        continue;
                    }
                }

                $emailAddress = $attendee->getEmailAddress();

                if ($targetMap !== null) {
                    $target = $targetMap[self::targetKey($attendee->getEntityType(), $attendee->getId())] ?? null;

                    if (!$target) {
                        continue;
                    }

                    if ($target->getEmailAddress() !== null && trim($target->getEmailAddress()) !== '') {
                        $emailAddress = $target->getEmailAddress();
                    }
                }

                if ($emailAddress === null || trim($emailAddress) === '') {
                    continue;
                }

                $output[] = $attendee;
            }
        }

        return $output;
    }

    /**
     * @param ?Invitee[] $targets
     * @return Entity[]
     * @throws SendingError
     * @throws Forbidden
     * @throws BadRequest
     */
    private function sendInternal(Meeting|Call $entity, string $type, ?array $targets): array
    {
        if ($this->shouldCheckAcl() && !$this->acl?->checkEntityEdit($entity)) {
            throw new Forbidden("No edit access.");
        }

        $this->checkStatus($entity, $type);

        if ($targets !== null) {
            if (count($targets) > self::MAX_TARGETS_COUNT) {
                throw new BadRequest("Too many targets.");
            }

            if ($targets === []) {
                return [];
            }
        }

        $targetMap = $targets !== null ? self::buildTargetMap($targets) : null;

        $recipients = $this->getRecipients($entity, $type, $targetMap);

        if ($recipients === []) {
            return [];
        }

        $sender = $this->getSender();

        $sentAddressList = [];
        $resultEntityList = [];

        foreach ($recipients as $attendee) {
            $emailAddress = $attendee->getEmailAddress();

            $link = $this->getLinkName($attendee);

            if ($targetMap !== null) {
                $target = $targetMap[self::targetKey($attendee->getEntityType(), $attendee->getId())] ?? null;

                if ($target?->getEmailAddress() !== null && trim($target->getEmailAddress()) !== '') {
                    $emailAddress = $target->getEmailAddress();
                }
            }

            if ($emailAddress === null) {
                continue;
            }

            $emailAddress = trim($emailAddress);

            if ($emailAddress === '') {
                continue;
            }

            $normalizedAddress = strtolower($emailAddress);

            if (in_array($normalizedAddress, $sentAddressList, true)) {
                continue;
            }

            try {
                if ($type === self::TYPE_INVITATION) {
                    $sender->sendInvitation($entity, $attendee, $link, $emailAddress);
                }

                if ($type === self::TYPE_CANCELLATION) {
                    $sender->sendCancellation($entity, $attendee, $link, $emailAddress);
                }
            } catch (SendingError $e) {
                $this->log->error("Could not send event invitation to {entityType} {id}.", [
                    'exception' => $e,
                    'entityType' => $attendee->getEntityType(),
                    'id' => $attendee->getId(),
                ]);

                continue;
            }

            $this->entityManager
                ->getRelation($entity, $link)
                ->updateColumns($attendee, ['status' => Meeting::ATTENDEE_STATUS_NONE]);

            $sentAddressList[] = $normalizedAddress;
            $resultEntityList[] = $attendee;
        }

        return $resultEntityList;
    }

    /**
     * @param Invitee[] $targets
     * @return array<string, Invitee>
     */
    private static function buildTargetMap(array $targets): array
    {
        $map = [];

        foreach ($targets as $target) {
            $key = self::targetKey($target->getEntityType(), $target->getId());

            if (!isset($map[$key])) {
                $map[$key] = $target;
            }
        }

        return $map;
    }

    private static function targetKey(string $entityType, string $id): string
    {
        return "\0" . $entityType . "\0" . $id;
    }

    private function getSender(): Invitations
    {
        $smtpParams = !$this->config->get('eventInvitationForceSystemSmtp') ?
            $this->sendService->getUserSmtpParams($this->user->getId()) :
            null;

        $builder = BindingContainerBuilder::create();

        if ($smtpParams) {
            $builder->bindInstance(SmtpParams::class, $smtpParams);
        }

        $builder
            ->bindInstance(User::class, $this->user)
            ->bindInstance(Metadata::class, $this->metadata);

        if ($this->shouldCheckAcl() && $this->acl !== null) {
            $builder->bindInstance(Acl::class, $this->acl);
        }

        return $this->injectableFactory->createWithBinding(Invitations::class, $builder->build());
    }

    /**
     * @throws Forbidden
     */
    private function checkStatus(Meeting|Call $entity, string $type): void
    {
        $entityType = $entity->getEntityType();

        if ($type === self::TYPE_CANCELLATION) {
            if (!in_array($entity->getStatus(), $this->getCanceledStatusList($entityType))) {
                throw new Forbidden("Can't send invitation for not canceled event.");
            }

            return;
        }

        $notActualStatusList = [
            ...($this->metadata->get("scopes.$entityType.completedStatusList") ?? []),
            ...$this->getCanceledStatusList($entityType),
        ];

        if (in_array($entity->getStatus(), $notActualStatusList)) {
            throw new Forbidden("Can't send invitation for not actual event.");
        }
    }

    /**
     * @return string[]
     */
    private function getCanceledStatusList(string $entityType): array
    {
        return $this->metadata->get("scopes.$entityType.canceledStatusList") ?? [];
    }

    private function getLinkName(User|Contact|Lead $recipient): string
    {
        $linkMap = [
            User::ENTITY_TYPE => Meeting::LINK_USERS,
            Contact::ENTITY_TYPE => Meeting::LINK_CONTACTS,
            Lead::ENTITY_TYPE => Meeting::LINK_LEADS,
        ];

        return $linkMap[$recipient::ENTITY_TYPE] ?? throw new LogicException();
    }
}
