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
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Mail\Account\SendingAccountProvider;
use Espo\Core\Mail\ConfigDataProvider;
use Espo\Core\Record\Hook\LinkHook;
use Espo\Core\Record\Hook\UnlinkHook;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Entities\Email;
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

    public function __construct(
        private User $user,
        private SendingAccountProvider $sendingAccountProvider,
        private Acl $acl,
        private ConfigDataProvider $configDataProvider,
        private EntityManager $entityManager,
    ) {}

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    public function process(Entity $entity, string $link, Entity $foreignEntity): void
    {
        if (!in_array($link, self::OUTGOING_CONTENT_LINK_LIST, true)) {
            return;
        }

        $status = $entity->getStatus();

        if ($status === Email::STATUS_SENDING) {
            throw new Forbidden("Cannot modify email links while sending.");
        }

        $isScheduledDraft = $status === Email::STATUS_DRAFT && $entity->getSendAt() !== null;

        if ($isScheduledDraft) {
            (new CheckFromAddress(
                $this->user,
                $this->sendingAccountProvider,
                $this->acl,
                $this->configDataProvider,
            ))->process($entity);
        }

        if (!$entity->hasId()) {
            return;
        }

        $emailId = $entity->getId();

        if (!$this->user->isSystem()) {
            $update = $this->entityManager
                ->getQueryBuilder()
                ->update()
                ->in(Email::ENTITY_TYPE)
                ->set([
                    'modifiedById' => $this->user->getId(),
                    'modifiedAt' => DateTimeUtil::getSystemNowString(),
                ])
                ->where([
                    Attribute::ID => $emailId,
                    Attribute::DELETED => false,
                    'status!=' => Email::STATUS_SENDING,
                ])
                ->build();

            $updatedRows = $this->entityManager->getQueryExecutor()->execute($update)->rowCount();

            if ($updatedRows === 0) {
                $this->assertNotSendingInDb($emailId);
            }
        } else {
            $this->assertNotSendingInDb($emailId);
        }

        AttachmentsModifiedBy::markLinkHandledByBeforeLink($entity, $link);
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
