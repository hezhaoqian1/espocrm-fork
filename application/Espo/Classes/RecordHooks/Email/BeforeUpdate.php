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

namespace Espo\Classes\RecordHooks\Email;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\Account\SendingAccountProvider;
use Espo\Core\Mail\ConfigDataProvider;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\Hook\UpdateHook;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;

/**
 * @implements UpdateHook<Email>
 */
class BeforeUpdate implements UpdateHook
{
    /** @var string[] */
    private $allowedForUpdateFieldList = [
        Field::PARENT,
        Field::TEAMS,
        Field::ASSIGNED_USER,
    ];

    public function __construct(
        private User $user,
        private EntityManager $entityManager,
        private FieldUtil $fieldUtil,
        private Metadata $metadata,
        private ?Acl $acl = null,
        private ?InjectableFactory $injectableFactory = null,
        private ?SendingAccountProvider $sendingAccountProvider = null,
        private ?ConfigDataProvider $configDataProvider = null,
    ) {}

    /**
     * @throws BadRequest
     * @throws Conflict
     * @throws Forbidden
     */
    public function process(Entity $entity, UpdateParams $params = new UpdateParams()): void
    {
        $isMassUpdate = $params->isMassUpdate();

        // Perform a direct-column FOR UPDATE current read so we evaluate the latest
        // committed status/sendAt/fromEmailAddressId and serialize against SendScheduledEmails.
        $locked = $entity->hasId() ?
            $this->entityManager
                ->getRDBRepositoryByClass(Email::class)
                ->select([
                    Attribute::ID,
                    'status',
                    'sendAt',
                    'fromEmailAddressId',
                    'createdById',
                ])
                ->forUpdate()
                ->where([
                    Attribute::ID => $entity->getId(),
                    Attribute::DELETED => false,
                ])
                ->findOne() :
            null;

        if ($entity->hasId() && $locked === null) {
            throw new Conflict("Email has been deleted.");
        }

        $persistedStatus = $locked ? $locked->getStatus() : $entity->getFetched('status');

        if (
            $persistedStatus === Email::STATUS_SENDING ||
            $entity->getFetched('status') === Email::STATUS_SENDING
        ) {
            throw new Forbidden("Cannot update an email while sending.");
        }

        if (
            $persistedStatus === Email::STATUS_SENT &&
            $entity->getStatus() === Email::STATUS_SENDING
        ) {
            throw new Forbidden("Cannot re-send an already sent email.");
        }

        if (
            $isMassUpdate &&
            $entity->isAttributeChanged('status') &&
            $entity->getStatus() === Email::STATUS_SENDING
        ) {
            $entity->setStatus($persistedStatus);
        }

        $isAdmin = $this->acl !== null ?
            $this->acl->checkAdmin() :
            $this->user->isEffectiveAdmin();

        $isManuallyArchived = $this->isEmailManuallyArchived($locked ?? $entity, $persistedStatus);

        if (!$isAdmin) {
            if (
                $persistedStatus === Email::STATUS_SENT ||
                $persistedStatus === Email::STATUS_ARCHIVED
            ) {
                if ($entity->isAttributeChanged('status') || $entity->getStatus() !== $persistedStatus) {
                    $entity->setStatus($persistedStatus);
                }
            } elseif (
                $persistedStatus === Email::STATUS_DRAFT &&
                $entity->getStatus() === Email::STATUS_SENT
            ) {
                $entity->setStatus(Email::STATUS_DRAFT);
            }
        }

        $skipFilter = false;

        if ($isAdmin) {
            $skipFilter = true;
        }

        if ($isManuallyArchived) {
            $skipFilter = true;
        } else if ($entity->isAttributeChanged('dateSent')) {
            $entity->set('dateSent', $entity->getFetched('dateSent'));
        }

        if ($persistedStatus === Email::STATUS_DRAFT) {
            $skipFilter = true;
        }

        if (
            $entity->isAttributeChanged('status') &&
            $persistedStatus === Email::STATUS_ARCHIVED
        ) {
            $entity->setStatus(Email::STATUS_ARCHIVED);
        }

        if (!$skipFilter) {
            $this->clearEntityForUpdate($entity);

            if (
                $persistedStatus !== null &&
                $entity->getStatus() !== $persistedStatus
            ) {
                $entity->setStatus($persistedStatus);
            }
        }

        // Guard against concurrent scheduling behind a stale MVCC snapshot:
        // if the persisted row is now a scheduled Draft and this update does not clear sendAt,
        // enforce CheckFromAddress against the current committed from address.
        // Note: InjectableFactory is bound in Binding.php and resolved non-null in production DI
        // (unlike unbound nullable classes which InjectableFactory::resolve() short-circuits to null).
        $acl = $this->acl;
        $sendingAccountProvider = $this->sendingAccountProvider;
        $configDataProvider = $this->configDataProvider;

        if ($sendingAccountProvider === null && $this->injectableFactory !== null) {
            $sendingAccountProvider = $this->sendingAccountProvider =
                $this->injectableFactory->create(SendingAccountProvider::class);
        }

        if ($configDataProvider === null && $this->injectableFactory !== null) {
            $configDataProvider = $this->configDataProvider =
                $this->injectableFactory->create(ConfigDataProvider::class);
        }

        $effectiveSendAt = $locked ?
            ($entity->isAttributeChanged('sendAt') ? $entity->getSendAt() : $locked->getSendAt()) :
            null;
        $effectiveStatus = $entity->getStatus() ?? $persistedStatus;

        if (
            !$isAdmin &&
            $locked &&
            $persistedStatus === Email::STATUS_DRAFT &&
            ($effectiveSendAt !== null || $effectiveStatus === Email::STATUS_SENDING) &&
            $acl !== null &&
            $sendingAccountProvider !== null &&
            $configDataProvider !== null
        ) {
            $locked->setSendAt($effectiveSendAt);
            $locked->setStatus($effectiveStatus);

            if ($entity->isAttributeChanged('from')) {
                $locked->set('from', $entity->getFromAddress());
            } else {
                $this->hydrateFromAddressCurrentRead($locked);
            }

            (new CheckFromAddress(
                $this->user,
                $sendingAccountProvider,
                $acl,
                $configDataProvider,
            ))->process($locked);
        }

        if (!$isMassUpdate && $entity->getStatus() == Email::STATUS_SENDING) {
            $messageId = EmailSender::generateMessageId($entity);

            $entity->setMessageId('<' . $messageId . '>');
        }
    }

    private function isEmailManuallyArchived(Email $email, ?string $status): bool
    {
        if ($status !== Email::STATUS_ARCHIVED) {
            return false;
        }

        $userId = $email->getCreatedBy()?->getId();

        if (!$userId) {
            return false;
        }

        $user = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->getById($userId);

        if (!$user) {
            return true;
        }

        return $user->getUserName() !== SystemUser::NAME;
    }

    private function hydrateFromAddressCurrentRead(Email $email): void
    {
        $fromEmailAddressId = $email->get('fromEmailAddressId');
        $address = null;

        if (is_string($fromEmailAddressId) && $fromEmailAddressId !== '') {
            $emailAddress = $this->entityManager
                ->getRDBRepositoryByClass(EmailAddress::class)
                ->select([Attribute::ID, 'name'])
                ->forShare()
                ->where([
                    Attribute::ID => $fromEmailAddressId,
                    Attribute::DELETED => false,
                ])
                ->findOne();

            $address = $emailAddress?->getAddress();
        }

        $email->set('from', $address);
        $email->setFetched('from', $address);
    }

    private function clearEntityForUpdate(Email $email): void
    {
        $entityDefs = $this->entityManager
            ->getDefs()
            ->getEntity(Email::ENTITY_TYPE);

        foreach ($entityDefs->getFieldList() as $fieldDefs) {
            $field = $fieldDefs->getName();

            if ($fieldDefs->getParam('isCustom')) {
                continue;
            }

            if (
                $fieldDefs->getType() === FieldType::LINK_MULTIPLE &&
                $this->metadata->get("entityDefs.Email.links.$field.isCustom")
            ) {
                continue;
            }

            if (in_array($field, $this->allowedForUpdateFieldList)) {
                continue;
            }

            $attributeList = $this->fieldUtil->getAttributeList(Email::ENTITY_TYPE, $field);

            foreach ($attributeList as $attribute) {
                if ($email->isAttributeChanged($attribute) && $email->isAttributeWritten($attribute)) {
                    $email->set($attribute, $email->getFetched($attribute));
                }
            }
        }
    }
}
