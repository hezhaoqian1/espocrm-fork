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

namespace Espo\Classes\Jobs;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Field\DateTime;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobDataLess;
use Espo\Core\Mail\Exceptions\NoSmtp;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Name\Field;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\Entities\Email;
use Espo\Entities\Notification;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Email\SendService;
use RuntimeException;
use Throwable;

/**
 * @noinspection PhpUnused
 */
class SendScheduledEmails implements JobDataLess
{
    private const BATCH_COUNT = 10;

    public function __construct(
        private EntityManager $entityManager,
        private Config $config,
        private Log $log,
        private InjectableFactory $injectableFactory,
        private Language $language,
        private AclManager $aclManager,
        private Config\ApplicationConfig $applicationConfig,
    ) {}

    public function run(): void
    {
        $emails = $this->entityManager
            ->getRDBRepositoryByClass(Email::class)
            ->where([
                'status' => Email::STATUS_DRAFT,
                'sendAt!=' => null,
                'sendAt<' => DateTime::createNow()->toString(),
            ])
            ->order('sendAt')
            ->order(Field::CREATED_AT)
            ->limit(0, $this->getPortion())
            ->find();

        foreach ($emails as $email) {
            if (!$this->claimEmail($email)) {
                continue;
            }

            try {
                $this->processEmail($email);
            } catch (Throwable $e) {
                $this->log->error("Scheduled email send, {$email->getId()}." . $e->getMessage(), ['exception' => $e]);

                $this->processFail($email);
            }
        }
    }

    private function getPortion(): int
    {
        return $this->config->get('emailScheduledBatchCount') ?? self::BATCH_COUNT;
    }

    private function claimEmail(Email $email): bool
    {
        $claimQuery = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Email::ENTITY_TYPE)
            ->set(['status' => Email::STATUS_SENDING])
            ->where([
                Attribute::ID => $email->getId(),
                'status' => Email::STATUS_DRAFT,
                'sendAt!=' => null,
                'sendAt<' => DateTime::createNow()->toString(),
                Attribute::DELETED => false,
            ])
            ->build();

        $claimed = $this->entityManager
            ->getQueryExecutor()
            ->execute($claimQuery)
            ->rowCount();

        if ($claimed !== 1) {
            return false;
        }

        $this->entityManager->refreshEntity($email);

        return true;
    }

    /**
     * @throws BadRequest
     * @throws Error
     * @throws NoSmtp
     * @throws SendingError
     */
    private function processEmail(Email $email): void
    {
        $draftView = clone $email;
        $draftView->setStatus(Email::STATUS_DRAFT);

        $user = $this->getUser($draftView);

        $email->setStatus(Email::STATUS_SENDING);
        $email->setFetched('status', Email::STATUS_SENDING);

        $binding = BindingContainerBuilder::create()
            ->bindInstance(User::class, $user)
            ->bindInstance(Acl::class, $this->aclManager->createUserAcl($user))
            ->build();

        $sendService = $this->injectableFactory->createWithBinding(SendService::class, $binding);

        $sendService->withRevertOnError(false)->send($email, $user);
    }

    private function processFail(Email $email): void
    {
        /** @var ?Email $persisted */
        $persisted = $this->entityManager
            ->getRDBRepositoryByClass(Email::class)
            ->select(['status'])
            ->where([Attribute::ID => $email->getId()])
            ->findOne();

        $persistedStatus = $persisted?->getStatus();

        if ($persistedStatus === Email::STATUS_SENT) {
            return;
        }

        if ($email->getStatus() === Email::STATUS_SENT && $persistedStatus === Email::STATUS_SENDING) {
            // SMTP delivery succeeded before post-send saveEntity() failed; finalize DB status
            // and delivery metadata so the email is neither stuck in Sending nor missing dateSent.
            $now = DateTime::createNow()->toString();
            $dateSent = $email->get('dateSent');
            $set = [
                'status' => Email::STATUS_SENT,
                'sendAt' => null,
                'dateSent' => is_string($dateSent) && $dateSent !== '' ? $dateSent : $now,
                'modifiedAt' => $now,
            ];

            if ($email->getFromString() !== null) {
                $set['fromString'] = $email->getFromString();
            }

            if ($email->getMessageId() !== null) {
                $set['messageId'] = $email->getMessageId();
            }

            $markSentQuery = $this->entityManager
                ->getQueryBuilder()
                ->update()
                ->in(Email::ENTITY_TYPE)
                ->set($set)
                ->where([
                    Attribute::ID => $email->getId(),
                    'status' => Email::STATUS_SENDING,
                    Attribute::DELETED => false,
                ])
                ->build();

            $this->entityManager->getQueryExecutor()->execute($markSentQuery);

            return;
        }

        if ($persistedStatus !== Email::STATUS_SENDING) {
            return;
        }

        $notificationUserId = $this->resolveNotificationUserId($email);

        $revertQuery = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Email::ENTITY_TYPE)
            ->set([
                'status' => Email::STATUS_DRAFT,
                'sendAt' => null,
                'modifiedAt' => DateTime::createNow()->toString(),
            ])
            ->where([
                Attribute::ID => $email->getId(),
                'status' => Email::STATUS_SENDING,
                Attribute::DELETED => false,
            ])
            ->build();

        $reverted = $this->entityManager
            ->getQueryExecutor()
            ->execute($revertQuery)
            ->rowCount();

        if ($reverted !== 1) {
            return;
        }

        $email->setFetched('status', Email::STATUS_DRAFT);
        $email->setStatus(Email::STATUS_DRAFT);
        $email->setFetched('sendAt', null);
        $email->setSendAt(null);

        if (!$notificationUserId) {
            return;
        }

        $message = $this->language->translateLabel('couldNotSentScheduledEmail', 'messages', 'Email');
        $message = str_replace('{link}', $this->getEmailLink($email), $message);

        $notification = $this->entityManager->getRDBRepositoryByClass(Notification::class)->getNew();

        $notification
            ->setType(Notification::TYPE_MESSAGE)
            ->setUserId($notificationUserId)
            ->setMessage($message);

        $this->entityManager->saveEntity($notification);
    }

    private function getEmailLink(Email $email): string
    {
        return rtrim($this->applicationConfig->getSiteUrl(), '/') . '/#Email/view/' . $email->getId();
    }

    private function findUserWithDeleted(string $userId): ?User
    {
        $query = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from(User::ENTITY_TYPE)
            ->withDeleted()
            ->where([Attribute::ID => $userId])
            ->build();

        return $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->clone($query)
            ->findOne();
    }

    private function resolveNotificationUserId(Email $email): ?string
    {
        $modifiedById = $email->get('modifiedById');

        if (is_string($modifiedById) && $modifiedById !== '') {
            $modifiedUser = $this->findUserWithDeleted($modifiedById);

            if (!$modifiedUser || $modifiedUser->get(Attribute::DELETED)) {
                return null;
            }

            if (!$modifiedUser->isSystem()) {
                return $modifiedById;
            }
        }

        $createdById = $email->getCreatedBy()?->getId();

        if ($createdById === null || $createdById === '') {
            return null;
        }

        $createdUser = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->getById($createdById);

        if (!$createdUser || $createdUser->isSystem()) {
            return null;
        }

        return $createdById;
    }

    private function getUser(Email $email): User
    {
        $user = null;
        $userId = null;

        $modifiedById = $email->get('modifiedById');

        if (is_string($modifiedById) && $modifiedById !== '') {
            $modifiedUser = $this->findUserWithDeleted($modifiedById);

            if (!$modifiedUser) {
                throw new RuntimeException("User $modifiedById not found.");
            }

            $isDeleted = (bool) $modifiedUser->get(Attribute::DELETED);

            if (!$modifiedUser->isSystem() || $isDeleted) {
                if ($isDeleted) {
                    throw new RuntimeException("User $modifiedById not found.");
                }

                $user = $modifiedUser;
                $userId = $modifiedById;
            }
        }

        if (!$user) {
            if (!$email->getCreatedBy()) {
                throw new RuntimeException("No createdBy in email.");
            }

            $userId = $email->getCreatedBy()->getId();

            $user = $this->entityManager
                ->getRDBRepositoryByClass(User::class)
                ->getById($userId);

            if (!$user) {
                throw new RuntimeException("User $userId not found.");
            }
        }

        if (!$user->isActive()) {
            throw new RuntimeException("User $userId is not active.");
        }

        if ($user->isPortal()) {
            throw new RuntimeException("Scheduled emails are not allowed for portal user $userId.");
        }

        if (!$this->aclManager->checkScope($user, Email::ENTITY_TYPE, Table::ACTION_CREATE)) {
            throw new RuntimeException("User $userId don't have access to create emails.");
        }

        if (!$this->aclManager->checkEntityRead($user, $email)) {
            throw new RuntimeException("User $userId don't have access to read email.");
        }

        if (!$this->aclManager->checkEntityEdit($user, $email)) {
            throw new RuntimeException("User $userId don't have access to edit email.");
        }

        return $user;
    }
}
