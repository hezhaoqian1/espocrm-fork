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

namespace Espo\Classes\RecordHooks\Attachment;

use Espo\Classes\RecordHooks\Email\CheckFromAddress;
use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\Account\SendingAccountProvider;
use Espo\Core\Mail\ConfigDataProvider;
use Espo\Core\Name\Field;
use Espo\Core\Record\Hook\UpdateHook;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\User;
use Espo\Hooks\Attachment\EmailModifiedBy;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Attachment\Checker;

/**
 * Protects Emails linked to an Attachment (via `parent` or `related`) when the
 * Attachment is updated or deleted directly via `/Attachment/:id` or mass-delete:
 * - Acquires a direct-column FOR UPDATE row lock on each linked Email (avoiding
 *   LEFT JOIN lock amplification) in ascending ID order;
 * - Requires edit permission on the linked Email;
 * - Rejects mutations while the Email is in `Sending` status;
 * - Enforces `CheckFromAddress` on scheduled `Draft` emails;
 * - Acquires a FOR UPDATE current read on the Attachment row (preserving global
 *   `email -> attachment` lock order) to reject concurrent Email binding;
 * - Blocks non-admin direct mutation/deletion of bound inline attachments;
 * - Validates file extension/MIME allowance via `Checker::checkType()` on rename/type update;
 * - Stamps `Email.modifiedById` using the bound actor.
 *
 * @implements UpdateHook<Attachment>
 */
class BeforeUpdate implements UpdateHook
{
    public function __construct(
        private User $user,
        private SendingAccountProvider $sendingAccountProvider,
        private Acl $acl,
        private ConfigDataProvider $configDataProvider,
        private EntityManager $entityManager,
        private ?InjectableFactory $injectableFactory = null,
    ) {}

    /**
     * @throws BadRequest
     * @throws Conflict
     * @throws Forbidden
     */
    public function process(Entity $entity, UpdateParams $params): void
    {
        $this->processAttachment($entity, validateType: true);
    }

    /**
     * @throws BadRequest
     * @throws Conflict
     * @throws Forbidden
     */
    public function processAttachment(Attachment $entity, bool $validateType = false): void
    {
        $emailIdList = EmailModifiedBy::extractLinkedEmailIds($entity);

        $boundUserId = $this->user->isSystem() ? null : $this->user->getId();
        $lockedIdsToStamp = [];

        if ($emailIdList !== []) {
            $emailSelectList = [
                Attribute::ID,
                'status',
                'sendAt',
                'fromEmailAddressId',
                'createdById',
                'assignedUserId',
                'parentType',
                'parentId',
                'createdAt',
            ];

            if ($this->entityManager->getDefs()->getEntity(Email::ENTITY_TYPE)->hasAttribute('accountId')) {
                $emailSelectList[] = 'accountId';
            }

            foreach ($emailIdList as $emailId) {
                $lockedEmail = $this->entityManager
                    ->getRDBRepositoryByClass(Email::class)
                    ->select($emailSelectList)
                    ->forUpdate()
                    ->where([
                        Attribute::ID => $emailId,
                        Attribute::DELETED => false,
                    ])
                    ->findOne();

                if (!$lockedEmail) {
                    continue;
                }

                if (!$this->user->isSystem() && !$this->acl->checkEntityEdit($lockedEmail)) {
                    throw new Forbidden("No edit access to linked email.");
                }

                if ($lockedEmail->getStatus() === Email::STATUS_SENDING) {
                    throw new Forbidden("Cannot modify attachment of an email while sending.");
                }

                if (!$this->acl->checkAdmin() && !$this->user->isSystem()) {
                    if ($lockedEmail->getStatus() === Email::STATUS_SENT) {
                        throw new Forbidden("Cannot modify attachment of a sent email.");
                    }

                    if (
                        $lockedEmail->getStatus() === Email::STATUS_ARCHIVED &&
                        !$this->isEmailManuallyArchived($lockedEmail)
                    ) {
                        throw new Forbidden("Cannot modify attachment of an imported email.");
                    }
                }

                $isScheduledDraft = $lockedEmail->getStatus() === Email::STATUS_DRAFT &&
                    $lockedEmail->getSendAt() !== null;

                if ($isScheduledDraft) {
                    $this->hydrateFromAddressCurrentRead($lockedEmail);

                    (new CheckFromAddress(
                        $this->user,
                        $this->sendingAccountProvider,
                        $this->acl,
                        $this->configDataProvider,
                    ))->process($lockedEmail);
                }

                $lockedIdsToStamp[] = $emailId;
            }
        }

        // Acquire a FOR UPDATE current read on the Attachment row itself (after any
        // Email locks, preserving global `email -> attachment` lock order) so stale
        // REPEATABLE READ snapshots cannot miss a concurrent Email::link() binding.
        if ($entity->hasId()) {
            $lockedAttachment = $this->entityManager
                ->getRDBRepositoryByClass(Attachment::class)
                ->select([
                    Attribute::ID,
                    'parentType',
                    'parentId',
                    'relatedType',
                    'relatedId',
                    'role',
                ])
                ->forUpdate()
                ->where([
                    Attribute::ID => $entity->getId(),
                    Attribute::DELETED => false,
                ])
                ->findOne();

            if (!$lockedAttachment) {
                throw new Conflict("Attachment no longer exists.");
            }

            $currentEmailIdList = EmailModifiedBy::extractLinkedEmailIds($lockedAttachment);

            if (array_diff($currentEmailIdList, $emailIdList) !== []) {
                throw new Conflict("Attachment link state changed concurrently.");
            }

            $isBoundInline =
                $lockedAttachment->getRole() === Attachment::ROLE_INLINE_ATTACHMENT &&
                (
                    ($lockedAttachment->getParentId() !== null && $lockedAttachment->getParentId() !== '') ||
                    ($lockedAttachment->getRelatedId() !== null && $lockedAttachment->getRelatedId() !== '')
                );

            if ($isBoundInline && !$this->acl->checkAdmin() && !$this->user->isSystem()) {
                throw new Forbidden("Cannot directly modify or delete a bound inline attachment.");
            }
        }

        if (
            $validateType &&
            $this->injectableFactory !== null &&
            (
                $entity->isAttributeChanged(Field::NAME) ||
                $entity->isAttributeChanged('type')
            )
        ) {
            $this->injectableFactory->create(Checker::class)->checkType($entity);
        }

        if ($boundUserId !== null && $lockedIdsToStamp !== []) {
            $update = $this->entityManager
                ->getQueryBuilder()
                ->update()
                ->in(Email::ENTITY_TYPE)
                ->set([
                    'modifiedById' => $boundUserId,
                    'modifiedAt' => DateTimeUtil::getSystemNowString(),
                ])
                ->where([
                    Attribute::ID => $lockedIdsToStamp,
                    Attribute::DELETED => false,
                    'OR' => [
                        ['status!=' => Email::STATUS_SENDING],
                        ['status' => null],
                    ],
                ])
                ->build();

            $this->entityManager->getQueryExecutor()->execute($update);
        }

        if ($emailIdList !== []) {
            EmailModifiedBy::markAttachmentHandled($entity, $boundUserId);
        }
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
}
