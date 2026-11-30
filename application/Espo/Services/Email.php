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

namespace Espo\Services;

use Espo\Classes\RecordHooks\Email\AfterUpdate;
use Espo\Classes\RecordHooks\Email\BeforeLink;
use Espo\Core\Acl;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Record\CreateResult;
use Espo\Core\Record\LinkResult;
use Espo\Core\Record\UnlinkResult;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Record\UpdateResult;
use Espo\Hooks\Email\AttachmentsModifiedBy;
use Espo\Repositories\Email as EmailRepository;
use Espo\Tools\Email\SendService;
use Espo\Entities\Email as EmailEntity;
use Espo\Entities\User;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Record\CreateParams;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * @extends Record<EmailEntity>
 */
class Email extends Record
{
    protected bool $getEntityBeforeUpdate = true;

    private function getSendService(): SendService
    {
        $binding = BindingContainerBuilder::create()
            ->bindInstance(User::class, $this->user)
            ->bindInstance(Acl::class, $this->acl)
            ->build();

        return $this->injectableFactory->createWithBinding(SendService::class, $binding);
    }

    /**
     * @todo Move to hook? Make sure needed data is loaded before sending.
     *
     * @throws BadRequest
     * @throws Error
     * @throws Forbidden
     * @throws Conflict
     * @throws BadRequest
     * @throws SendingError
     */
    public function create(stdClass $data, CreateParams $params = new CreateParams()): CreateResult
    {
        $result = parent::create($data, $params);
        $entity = $result->getEntity();

        if (!$entity->hasId()) {
            return $result;
        }

        $emailId = $entity->getId();
        $fresh = $this->loadUnstrippedEmailForSend($emailId);

        if (!$fresh) {
            return $result;
        }

        $transactionManager = $this->entityManager->getTransactionManager();

        if ($transactionManager->isStarted()) {
            $user = $this->user;

            $transactionManager->addAfterCommitCallback(
                function () use ($emailId, $user): void {
                    $committed = $this->loadUnstrippedEmailForSend($emailId);

                    if ($committed !== null) {
                        $this->getSendService()->send($committed, $user);
                    }
                }
            );

            return $result;
        }

        $this->getSendService()->send($fresh, $this->user);

        $this->safeRefreshAfterSend($entity, true);

        return $result;
    }

    private function loadUnstrippedEmailForSend(string $emailId): ?EmailEntity
    {
        /** @var EmailRepository $repository */
        $repository = $this->entityManager->getRDBRepositoryByClass(EmailEntity::class);
        $fresh = $repository->getById($emailId);

        if (!$fresh || $fresh->getStatus() !== EmailEntity::STATUS_SENDING) {
            return null;
        }

        $repository->loadFromField($fresh);
        $repository->loadToField($fresh);
        $repository->loadCcField($fresh);
        $repository->loadBccField($fresh);
        $repository->loadReplyToField($fresh);

        return $fresh;
    }

    /**
     * Wraps Email update DB persistence in a transaction so `BeforeUpdate` holds
     * a FOR UPDATE lock on the Email row (serializing against `SendScheduledEmails`),
     * while deferring any SMTP sending in `AfterUpdate` until AFTER DB commit.
     *
     * @throws BadRequest
     * @throws Forbidden
     * @throws NotFound
     * @throws Conflict
     * @throws Error
     * @throws SendingError
     */
    public function update(string $id, stdClass $data, UpdateParams $params = new UpdateParams()): UpdateResult
    {
        $transactionManager = $this->entityManager->getTransactionManager();
        $sentState = new stdClass();
        $sentState->sent = false;

        $result = $transactionManager->run(
            function () use ($id, $data, $params, $transactionManager, $sentState): UpdateResult {
                $sentState->sent = false;
                AfterUpdate::beginDeferredSendScope();

                try {
                    $result = parent::update($id, $data, $params);
                    $callbacks = AfterUpdate::popDeferredSendScope();
                } catch (Throwable $e) {
                    AfterUpdate::discardDeferredSendScope();

                    throw $e;
                }

                foreach ($callbacks as $callback) {
                    $transactionManager->addAfterCommitCallback(
                        static function () use ($callback, $sentState): void {
                            $callback();
                            $sentState->sent = true;
                        }
                    );
                }

                return $result;
            }
        );

        if ($this->isSent($sentState)) {
            $this->safeRefreshAfterSend($result->getEntity(), false);
        }

        return $result;
    }

    private function safeRefreshAfterSend(EmailEntity $entity, bool $alwaysLoadAdditionalFields): void
    {
        if (!$entity->hasId()) {
            return;
        }

        if (!$this->entityManager->getEntityById($this->entityType, $entity->getId())) {
            return;
        }

        try {
            $this->entityManager->refreshEntity($entity);
        } catch (RuntimeException) {
            return;
        }

        $entity->updateFetchedValues();

        if (
            $alwaysLoadAdditionalFields ||
            $this->metadata->get(['recordDefs', $this->entityType, 'loadAdditionalFieldsAfterUpdate'])
        ) {
            $this->loadAdditionalFields($entity);
        }

        $this->prepareEntityForOutput($entity);
    }

    private function isSent(stdClass $sentState): bool
    {
        return (bool) ($sentState->sent ?? false);
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     * @throws NotFound
     * @throws Conflict
     */
    public function link(string $id, string $link, string $foreignId): LinkResult
    {
        if (!BeforeLink::isOutgoingContentLink($link)) {
            return parent::link($id, $link, $foreignId);
        }

        return $this->entityManager->getTransactionManager()->run(
            function () use ($id, $link, $foreignId): LinkResult {
                AttachmentsModifiedBy::beginBeforeLinkScope();

                try {
                    return parent::link($id, $link, $foreignId);
                } finally {
                    AttachmentsModifiedBy::endBeforeLinkScope();
                }
            }
        );
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     * @throws NotFound
     * @throws Conflict
     */
    public function unlink(string $id, string $link, string $foreignId): UnlinkResult
    {
        if (!BeforeLink::isOutgoingContentLink($link)) {
            return parent::unlink($id, $link, $foreignId);
        }

        return $this->entityManager->getTransactionManager()->run(
            function () use ($id, $link, $foreignId): UnlinkResult {
                AttachmentsModifiedBy::beginBeforeLinkScope();

                try {
                    return parent::unlink($id, $link, $foreignId);
                } finally {
                    AttachmentsModifiedBy::endBeforeLinkScope();
                }
            }
        );
    }
}
