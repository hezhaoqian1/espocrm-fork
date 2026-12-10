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

namespace Espo\Tools\Email;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FileStorage\Manager;
use Espo\Core\Mail\Exceptions\ImapError;
use Espo\Core\Mail\Importer;
use Espo\Core\Mail\Importer\Data;
use Espo\Core\Mail\MessageWrapper;
use Espo\Core\Mail\Parsers\MailMimeParser;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use RuntimeException;
use Throwable;

class ImportEmlService
{
    public function __construct(
        private Importer $importer,
        private Importer\DuplicateFinder $duplicateFinder,
        private EntityManager $entityManager,
        private Manager $fileStorageManager,
        private MailMimeParser $parser,
        private Acl $acl,
        private User $user,
        private UserAclManagerProvider $userAclManagerProvider,
    ) {}

    /**
     * Import an EML.
     *
     * @param ?string $userId A user ID to relate an email with.
     * @return Email An Email.
     * @throws Error
     * @throws Conflict
     * @throws NotFound
     */
    public function import(Attachment $attachment, ?string $userId = null): Email
    {
        try {
            $contents = $this->fileStorageManager->getContents($attachment);
        } catch (Throwable $e) {
            try {
                $exists = $this->fileStorageManager->exists($attachment);
            } catch (Throwable) {
                throw $e;
            }

            if (!$exists) {
                throw new NotFound("Attachment file not found.");
            }

            throw $e;
        }

        try {
            $message = new MessageWrapper(1, null, $this->parser, $contents);
        } catch (ImapError $e) {
            throw new RuntimeException(previous: $e);
        }

        $this->checkDuplicate($message, $userId);

        $email = $this->importer->import($message, Data::create());

        if (!$email) {
            throw new Error("Could not import.");
        }

        if ($userId) {
            $this->entityManager->getRDBRepositoryByClass(Email::class)
                ->getRelation($email, 'users')
                ->relateById($userId);
        }

        $this->entityManager->removeEntity($attachment);

        return $email;
    }

    /**
     * @throws Conflict
     */
    private function checkDuplicate(MessageWrapper $message, ?string $userId): void
    {
        $messageId = $this->parser->getMessageId($message);

        if (!$messageId) {
            return;
        }

        $email = $this->entityManager->getRDBRepositoryByClass(Email::class)->getNew();
        $email->setMessageId($messageId);

        $duplicate = $this->duplicateFinder->find($email, $message);

        if (!$duplicate) {
            return;
        }

        if ($this->canReadDuplicate($duplicate, $userId)) {
            throw Conflict::createWithBody(
                'Email is already imported.',
                Error\Body::create()->withMessageTranslation('alreadyImported', Email::ENTITY_TYPE, [
                    'id' => $duplicate->getId(),
                    'link' => '#Email/view/' . $duplicate->getId(),
                ])
            );
        }

        throw new Conflict('Email is already imported.');
    }

    private function canReadDuplicate(Email $duplicate, ?string $userId): bool
    {
        $fullDuplicate = $this->entityManager
            ->getRDBRepositoryByClass(Email::class)
            ->getById($duplicate->getId());

        if (!$fullDuplicate) {
            return false;
        }

        if ($userId === null || ($this->user->hasId() && $userId === $this->user->getId())) {
            return $this->acl->checkEntityRead($fullDuplicate);
        }

        $targetUser = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->getById($userId);

        if (!$targetUser || !$targetUser->isActive() || $targetUser->isPortal()) {
            return false;
        }

        try {
            return $this->userAclManagerProvider
                ->get($targetUser)
                ->checkEntityRead($targetUser, $fullDuplicate);
        } catch (NotAvailable) {
            return false;
        }
    }
}
