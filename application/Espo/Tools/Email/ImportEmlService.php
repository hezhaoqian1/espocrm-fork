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

use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Di\AclManagerAware;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FileStorage\Manager;
use Espo\Core\Mail\Exceptions\ImapError;
use Espo\Core\Mail\Importer;
use Espo\Core\Mail\Importer\Data;
use Espo\Core\Mail\Importer\Exceptions\DuplicateException;
use Espo\Core\Mail\MessageWrapper;
use Espo\Core\Mail\Parsers\MailMimeParser;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use RuntimeException;

class ImportEmlService implements AclManagerAware
{
    private ?AclManager $aclManager = null;

    public function __construct(
        private Importer $importer,
        private Importer\DuplicateFinder $duplicateFinder,
        private EntityManager $entityManager,
        private Manager $fileStorageManager,
        private MailMimeParser $parser,
    ) {}

    public function setAclManager(AclManager $aclManager): void
    {
        $this->aclManager = $aclManager;
    }

    /**
     * Import an EML.
     *
     * @param ?string $userId A user ID to relate an email with.
     * @param ?User $user The importing user for ACL enforcement.
     * @return Email An Email.
     * @throws Error
     * @throws Conflict
     * @throws Forbidden
     */
    public function import(Attachment $attachment, ?string $userId = null, ?User $user = null): Email
    {
        if (
            $user !== null &&
            is_string($userId) &&
            $userId !== '' &&
            $user->getId() !== $userId
        ) {
            throw new Forbidden('User mismatch.');
        }

        $effectiveUser = $user;

        if ($effectiveUser === null && is_string($userId) && $userId !== '') {
            $loadedUser = $this->entityManager->getEntityById(User::ENTITY_TYPE, $userId);

            if (!$loadedUser instanceof User) {
                throw new Forbidden('User not found.');
            }

            $effectiveUser = $loadedUser;
        }

        if ($effectiveUser !== null) {
            if (
                $effectiveUser->isPortal() ||
                ($effectiveUser->has('isActive') && !$effectiveUser->isActive()) ||
                $this->aclManager === null
            ) {
                throw new Forbidden('User is not allowed to import EML.');
            }

            $userAcl = $this->aclManager->createUserAcl($effectiveUser);

            if (
                !$userAcl->checkScope('ImportEml') ||
                !$userAcl->checkScope('Import') ||
                !$userAcl->checkScope(Email::ENTITY_TYPE, Table::ACTION_CREATE)
            ) {
                throw new Forbidden('User is not allowed to import EML.');
            }

            if (
                $attachment->isBeingUploaded() ||
                !$userAcl->checkEntityRead($attachment) ||
                !$userAcl->checkEntityDelete($attachment)
            ) {
                throw new Forbidden('User is not allowed to import this attachment.');
            }
        }

        $contents = $this->fileStorageManager->getContents($attachment);

        try {
            $message = new MessageWrapper(1, null, $this->parser, $contents);
        } catch (ImapError $e) {
            throw new RuntimeException(previous: $e);
        }

        $this->checkDuplicate($message, $effectiveUser);

        $data = Data::create()->withRejectDuplicates(true);

        if ($effectiveUser !== null) {
            $data = $data->withUser($effectiveUser);
        }

        if (is_string($userId) && $userId !== '') {
            $data = $data->withUserIdList([$userId]);
        }

        try {
            $email = $this->importer->import($message, $data);
        } catch (DuplicateException $e) {
            $this->throwDuplicateConflict($e->getDuplicate(), $effectiveUser);
        }

        if (!$email) {
            throw new Error("Could not import.");
        }

        if ($userId && !in_array($userId, $email->getUsers()->getIdList(), true)) {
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
    private function checkDuplicate(MessageWrapper $message, ?User $user): void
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

        $this->throwDuplicateConflict($duplicate, $user);
    }

    /**
     * @return never
     * @throws Conflict
     */
    private function throwDuplicateConflict(Email $duplicate, ?User $user): never
    {
        $canReadDuplicate = false;

        if ($user === null) {
            $canReadDuplicate = true;
        } elseif ($this->aclManager !== null) {
            $fullDuplicate = $this->entityManager->getEntityById(Email::ENTITY_TYPE, $duplicate->getId());

            if ($fullDuplicate !== null) {
                $canReadDuplicate = $this->aclManager->createUserAcl($user)->checkEntityRead($fullDuplicate);
            }
        }

        if (!$canReadDuplicate) {
            throw new Conflict('Email is already imported.');
        }

        throw Conflict::createWithBody(
            'Email is already imported.',
            Error\Body::create()->withMessageTranslation('alreadyImported', Email::ENTITY_TYPE, [
                'id' => $duplicate->getId(),
                'link' => '#Email/view/' . $duplicate->getId(),
            ])
        );
    }
}
