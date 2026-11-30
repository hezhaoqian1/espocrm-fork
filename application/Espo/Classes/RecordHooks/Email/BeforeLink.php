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
use Espo\Core\Mail\Account\SendingAccountProvider;
use Espo\Core\Mail\ConfigDataProvider;
use Espo\Core\Record\Hook\LinkHook;
use Espo\Core\Record\Hook\UnlinkHook;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\User;
use Espo\Hooks\Email\AttachmentsModifiedBy;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;

/**
 * Guards outgoing content relation mutations (attachments, recipients) on Email:
 * - Rejects mutations while persisted status is `Sending` (serialized against
 *   `SendScheduledEmails::claimEmail()` on the `email.id` PK row lock);
 * - Enforces `CheckFromAddress` on scheduled `Draft` emails;
 * - Stamps `Email.modifiedById` using the bound `$user` BEFORE `relate()`/`unrelate()`
 *   commits (eliminating TOCTOU windows and supporting `ServiceFactory::createForUser()`).
 *
 * @implements LinkHook<Email>
 * @implements UnlinkHook<Email>
 */
class BeforeLink implements LinkHook, UnlinkHook
{
    /** @var string[] */
    private const array OUTGOING_CONTENT_LINK_LIST = [
        'attachments',
        'toEmailAddresses',
        'ccEmailAddresses',
        'bccEmailAddresses',
        'replyToEmailAddresses',
    ];

    public static function isOutgoingContentLink(string $link): bool
    {
        return in_array($link, self::OUTGOING_CONTENT_LINK_LIST, true);
    }

    public function __construct(
        private User $user,
        private SendingAccountProvider $sendingAccountProvider,
        private Acl $acl,
        private ConfigDataProvider $configDataProvider,
        private EntityManager $entityManager,
    ) {}

    /**
     * @throws BadRequest
     * @throws Conflict
     * @throws Forbidden
     */
    public function process(Entity $entity, string $link, Entity $foreignEntity): void
    {
        if (!self::isOutgoingContentLink($link)) {
            return;
        }

        if (!$entity->hasId()) {
            $status = $entity->getStatus();

            if ($status === Email::STATUS_SENDING) {
                throw new Forbidden("Cannot modify email links while sending.");
            }

            if ($status === Email::STATUS_DRAFT && $entity->getSendAt() !== null) {
                (new CheckFromAddress(
                    $this->user,
                    $this->sendingAccountProvider,
                    $this->acl,
                    $this->configDataProvider,
                ))->process($entity);
            }

            return;
        }

        $emailId = $entity->getId();

        // Perform a FOR UPDATE current read on direct email columns only (avoiding
        // MariaDB LEFT JOIN X-lock amplification on joined user/email_address/account rows)
        // so we evaluate the latest committed status, sendAt, and fromEmailAddressId,
        // and hold the email.id PK row lock through relate()/unrelate().
        $locked = $this->entityManager
            ->getRDBRepositoryByClass(Email::class)
            ->select([
                Attribute::ID,
                'status',
                'sendAt',
                'fromEmailAddressId',
                'createdById',
                'assignedUserId',
            ])
            ->forUpdate()
            ->where([
                Attribute::ID => $emailId,
                Attribute::DELETED => false,
            ])
            ->findOne();

        if (
            !$locked ||
            $locked->getStatus() === Email::STATUS_SENDING ||
            $entity->getStatus() === Email::STATUS_SENDING
        ) {
            throw new Forbidden("Cannot modify email links while sending.");
        }

        if (!$this->acl->checkAdmin() && !$this->user->isSystem()) {
            if ($locked->getStatus() === Email::STATUS_SENT) {
                throw new Forbidden("Cannot modify email links of a sent email.");
            }

            if (
                $locked->getStatus() === Email::STATUS_ARCHIVED &&
                !$this->isEmailManuallyArchived($locked)
            ) {
                throw new Forbidden("Cannot modify email links of an imported email.");
            }
        }

        $isScheduledDraft = $locked->getStatus() === Email::STATUS_DRAFT && $locked->getSendAt() !== null;

        if ($isScheduledDraft) {
            $this->hydrateFromAddressCurrentRead($locked);

            (new CheckFromAddress(
                $this->user,
                $this->sendingAccountProvider,
                $this->acl,
                $this->configDataProvider,
            ))->process($locked);
        }

        // Preserve global `email -> attachment` lock order: acquire FOR UPDATE on
        // the foreign Attachment row to prevent cross-Email stealing and phantom
        // modifiedById stamps on concurrently deleted or incomplete uploads.
        if (
            $link === 'attachments' &&
            $foreignEntity instanceof Attachment &&
            $foreignEntity->hasId()
        ) {
            $lockedAttachment = $this->entityManager
                ->getRDBRepositoryByClass(Attachment::class)
                ->select([
                    Attribute::ID,
                    'parentType',
                    'parentId',
                    'relatedType',
                    'relatedId',
                    'isBeingUploaded',
                    'role',
                    'field',
                ])
                ->forUpdate()
                ->where([
                    Attribute::ID => $foreignEntity->getId(),
                    Attribute::DELETED => false,
                ])
                ->findOne();

            if (!$lockedAttachment) {
                throw new Conflict("Attachment no longer exists.");
            }

            if ($lockedAttachment->isBeingUploaded()) {
                throw new Forbidden("Attachment is still being uploaded.");
            }

            $attParentType = $lockedAttachment->getParentType();
            $attParentId = $lockedAttachment->getParentId();
            $attRelatedType = $lockedAttachment->getRelatedType();
            $attRelatedId = $lockedAttachment->getRelatedId();

            $boundElsewhere =
                (
                    $attParentId !== null &&
                    $attParentId !== '' &&
                    ($attParentType !== Email::ENTITY_TYPE || $attParentId !== $emailId)
                ) ||
                (
                    $attRelatedId !== null &&
                    $attRelatedId !== '' &&
                    ($attRelatedType !== Email::ENTITY_TYPE || $attRelatedId !== $emailId)
                );

            if ($boundElsewhere) {
                throw new Conflict("Attachment is already linked to another record.");
            }

            $attField = $lockedAttachment->get('field');
            $isAlreadyBoundHere =
                $attParentType === Email::ENTITY_TYPE &&
                $attParentId === $emailId &&
                ($attField === null || $attField === 'attachments');

            $attRole = $lockedAttachment->getRole();
            $isAdminOrSystem = $this->acl->checkAdmin() || $this->user->isSystem();

            if (!$isAlreadyBoundHere) {
                if (
                    $attRole !== null &&
                    $attRole !== '' &&
                    $attRole !== Attachment::ROLE_ATTACHMENT
                ) {
                    throw new Forbidden("Attachment role is not allowed for Email.attachments.");
                }
            } else {
                if ($attRole === Attachment::ROLE_INLINE_ATTACHMENT && !$isAdminOrSystem) {
                    throw new Forbidden("Cannot unlink an inline attachment via Email.attachments.");
                }

                if (
                    $attRole !== null &&
                    $attRole !== '' &&
                    $attRole !== Attachment::ROLE_ATTACHMENT &&
                    (!$isAdminOrSystem || $attRole !== Attachment::ROLE_INLINE_ATTACHMENT)
                ) {
                    throw new Forbidden("Attachment role is not allowed for Email.attachments.");
                }
            }
        }

        $boundUserId = $this->user->isSystem() ? null : $this->user->getId();

        if ($boundUserId !== null) {
            $update = $this->entityManager
                ->getQueryBuilder()
                ->update()
                ->in(Email::ENTITY_TYPE)
                ->set([
                    'modifiedById' => $boundUserId,
                    'modifiedAt' => DateTimeUtil::getSystemNowString(),
                ])
                ->where([
                    Attribute::ID => $emailId,
                    Attribute::DELETED => false,
                    'OR' => [
                        ['status!=' => Email::STATUS_SENDING],
                        ['status' => null],
                    ],
                ])
                ->build();

            $updatedRows = $this->entityManager->getQueryExecutor()->execute($update)->rowCount();

            if ($updatedRows === 0) {
                $this->assertNotSendingInDb($emailId);
            }
        }

        AttachmentsModifiedBy::markLinkHandledByBeforeLink($entity, $link, $boundUserId);
    }

    private function isEmailManuallyArchived(Email $email): bool
    {
        $userId = $email->getCreatedBy()?->getId();

        if (!$userId) {
            return false;
        }

        $user = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->select([Attribute::ID, 'userName'])
            ->where([
                Attribute::ID => $userId,
                Attribute::DELETED => false,
            ])
            ->findOne();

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

    /**
     * @throws Forbidden
     */
    private function assertNotSendingInDb(string $emailId): void
    {
        $persisted = $this->entityManager
            ->getRDBRepositoryByClass(Email::class)
            ->select([Attribute::ID, 'status'])
            ->where([
                Attribute::ID => $emailId,
                Attribute::DELETED => false,
            ])
            ->findOne();

        if (!$persisted || $persisted->getStatus() === Email::STATUS_SENDING) {
            throw new Forbidden("Cannot modify email links while sending.");
        }
    }
}
