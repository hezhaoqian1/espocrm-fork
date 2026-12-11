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

use Closure;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Mail\Exceptions\NoSmtp;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Record\Hook\UpdateHook;
use Espo\Core\Record\UpdateParams;
use Espo\Entities\Email;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\TransactionManager;
use Espo\Repositories\Email as EmailRepository;
use Espo\Tools\Email\SendService;
use Throwable;

/**
 * @implements UpdateHook<Email>
 */
class AfterUpdate implements UpdateHook
{
    /** @var list<list<Closure(): void>> */
    private static array $deferredSendStack = [];

    public function __construct(
        private User $user,
        private SendService $sendService,
        private ?EntityManager $entityManager = null,
    ) {}

    /**
     * @internal
     */
    public static function beginDeferredSendScope(): void
    {
        self::$deferredSendStack[] = [];
    }

    /**
     * Clears queued send callbacks in the top scope (e.g. before a deadlock retry).
     *
     * @internal
     */
    public static function resetTopDeferredSendScope(): void
    {
        if (self::$deferredSendStack !== []) {
            self::$deferredSendStack[count(self::$deferredSendStack) - 1] = [];
        }
    }

    /**
     * Pops and returns queued send callbacks from the top deferred scope.
     *
     * @internal
     * @return list<Closure(): void>
     */
    public static function popDeferredSendScope(): array
    {
        return array_pop(self::$deferredSendStack) ?? [];
    }

    /**
     * Runs deferred SMTP send callbacks after the DB transaction commits.
     * When an enclosing outer DB transaction is still active, hands off callbacks
     * to `TransactionManager::addAfterCommitCallback()` so SMTP never runs before
     * the outermost commit (and is discarded on outer rollback).
     * Returns true if at least one send callback was executed immediately.
     *
     * @internal
     * @throws BadRequest
     * @throws Error
     * @throws NoSmtp
     * @throws SendingError
     */
    public static function flushDeferredSendScope(?TransactionManager $transactionManager = null): bool
    {
        $callbacks = self::popDeferredSendScope();

        if ($callbacks === []) {
            return false;
        }

        if ($transactionManager !== null && $transactionManager->isStarted()) {
            foreach ($callbacks as $callback) {
                $transactionManager->addAfterCommitCallback($callback);
            }

            return false;
        }

        if (self::$deferredSendStack !== []) {
            $topIndex = count(self::$deferredSendStack) - 1;

            foreach ($callbacks as $callback) {
                self::$deferredSendStack[$topIndex][] = $callback;
            }

            return false;
        }

        $firstException = null;

        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (Throwable $e) {
                $firstException ??= $e;
            }
        }

        if ($firstException !== null) {
            throw $firstException;
        }

        return true;
    }

    /**
     * Discards deferred send callbacks when the DB transaction rolls back.
     *
     * @internal
     */
    public static function discardDeferredSendScope(): void
    {
        array_pop(self::$deferredSendStack);
    }

    /**
     * @throws BadRequest
     * @throws Error
     * @throws NoSmtp
     * @throws SendingError
     */
    public function process(Entity $entity, UpdateParams $params = new UpdateParams()): void
    {
        if ($params->isMassUpdate()) {
            return;
        }

        if ($entity->getStatus() === Email::STATUS_SENDING) {
            if (self::$deferredSendStack !== []) {
                // Capture an unstripped clone and reload the committed Email + address fields
                // post-commit so ACTION_READ-forbidden fields (e.g. bcc/cc/replyTo/parent/replied/messageId)
                // cleared by getEntity() / prepareEntityForOutput() are never silently dropped during SMTP send.
                $sendEntity = clone $entity;
                $topIndex = count(self::$deferredSendStack) - 1;
                self::$deferredSendStack[$topIndex][] = function () use ($sendEntity): void {
                    $resolved = $this->resolveSendEntity($sendEntity);

                    if ($resolved !== null) {
                        $this->sendService->send($resolved, $this->user);
                    }
                };

                return;
            }

            $resolved = $this->resolveSendEntity($entity);

            if ($resolved !== null) {
                $this->sendService->send($resolved, $this->user);
            }
        }
    }

    private function resolveSendEntity(Email $entity): ?Email
    {
        if ($this->entityManager === null || !$entity->hasId()) {
            return $entity;
        }

        /** @var EmailRepository $repository */
        $repository = $this->entityManager->getRDBRepositoryByClass(Email::class);
        $fresh = $repository->getById($entity->getId());

        if (!$fresh || $fresh->getStatus() !== Email::STATUS_SENDING) {
            return null;
        }

        $repository->loadFromField($fresh);
        $repository->loadToField($fresh);
        $repository->loadCcField($fresh);
        $repository->loadBccField($fresh);
        $repository->loadReplyToField($fresh);

        return $fresh;
    }
}
