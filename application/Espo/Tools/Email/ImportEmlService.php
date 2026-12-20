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
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Exceptions\DeadlockException;
use RuntimeException;
use Throwable;

class ImportEmlService implements AclManagerAware
{
    private const string IMPORT_EML_RELATED_TYPE = 'ImportEml';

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
            $this->tryGetEntityId($user) !== $userId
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

        $userAcl = null;

        if ($effectiveUser !== null) {
            $effectiveUser = $this->hydrateUserForAcl($effectiveUser);

            if (
                $effectiveUser->isPortal() ||
                !$effectiveUser->isActive() ||
                $this->aclManager === null
            ) {
                throw new Forbidden('User is not allowed to import EML.');
            }

            $userAcl = $this->aclManager->createUserAcl($effectiveUser);

            if (
                !$userAcl->checkScope(self::IMPORT_EML_RELATED_TYPE) ||
                !$userAcl->checkScope('Import') ||
                !$userAcl->checkScope(Email::ENTITY_TYPE, Table::ACTION_CREATE)
            ) {
                throw new Forbidden('User is not allowed to import EML.');
            }

            $attachment = $this->hydrateAttachmentForAcl($attachment);

            if (
                $attachment->isBeingUploaded() ||
                !$userAcl->checkEntityRead($attachment) ||
                !$userAcl->checkEntityDelete($attachment)
            ) {
                throw new Forbidden('User is not allowed to import this attachment.');
            }

            $parentType = $attachment->getParentType();
            $parentId = $attachment->getParentId();
            $relatedId = $attachment->getRelatedId();

            if (
                $attachment->getRole() !== Attachment::ROLE_ATTACHMENT ||
                $attachment->getRelatedType() !== self::IMPORT_EML_RELATED_TYPE ||
                ($parentType !== null && $parentType !== '') ||
                ($parentId !== null && $parentId !== '') ||
                ($relatedId !== null && $relatedId !== '')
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
            $canRelateUser = $effectiveUser === null ||
                $email->get('createdById') === $effectiveUser->getId() ||
                ($userAcl !== null && $userAcl->checkEntityEdit($email));

            if ($canRelateUser) {
                $this->entityManager->getRDBRepositoryByClass(Email::class)
                    ->getRelation($email, 'users')
                    ->relateById($userId);
            }
        }

        $this->removeSourceAttachmentBestEffort($attachment);

        return $email;
    }

    /**
     * @throws Forbidden
     */
    private function hydrateUserForAcl(User $user): User
    {
        $id = $this->tryGetEntityId($user);

        if ($id === null) {
            return $user;
        }

        $requiredAttributes = ['isActive', 'type'];
        $isPartial = $user->isPartiallyLoaded();
        $missing = false;

        foreach ($requiredAttributes as $attribute) {
            if ($isPartial) {
                if (!$user->hasLoadedAttribute($attribute) || !$user->hasLoadedFetchedAttribute($attribute)) {
                    $missing = true;

                    break;
                }
            } elseif (!$user->has($attribute)) {
                $missing = true;

                break;
            }
        }

        if (!$missing) {
            return $user;
        }

        $loaded = $this->entityManager->getEntityById(User::ENTITY_TYPE, $id);

        if (!$loaded instanceof User) {
            throw new Forbidden('User not found.');
        }

        $scopes = $user->getScopes();

        if ($scopes !== null) {
            $loaded->setScopes($scopes);
        }

        if ($user->isImpersonated()) {
            $loaded->setIsImpersonated(true);
        }

        return $loaded;
    }

    /**
     * @throws Forbidden
     */
    private function hydrateAttachmentForAcl(Attachment $attachment): Attachment
    {
        $id = $this->tryGetEntityId($attachment);

        if ($id === null) {
            return $attachment;
        }

        $requiredAttributes = [
            'isBeingUploaded',
            'role',
            'parentType',
            'parentId',
            'relatedType',
            'relatedId',
            'field',
            'createdById',
            'storage',
            'storageFilePath',
            'sourceId',
            'type',
        ];
        $isPartial = $attachment->isPartiallyLoaded();
        $missing = false;

        foreach ($requiredAttributes as $attribute) {
            if ($isPartial) {
                if (!$attachment->hasLoadedAttribute($attribute) || !$attachment->hasLoadedFetchedAttribute($attribute)) {
                    $missing = true;

                    break;
                }
            } elseif (!$attachment->has($attribute)) {
                $missing = true;

                break;
            }
        }

        if (!$missing) {
            return $attachment;
        }

        $loaded = $this->entityManager->getEntityById(Attachment::ENTITY_TYPE, $id);

        if (!$loaded instanceof Attachment) {
            throw new Forbidden('Attachment not found.');
        }

        return $loaded;
    }

    private function tryGetEntityId(Entity $entity): ?string
    {
        if (!$entity->hasId()) {
            return null;
        }

        try {
            $id = $entity->getId();
        } catch (RuntimeException) {
            return null;
        }

        return $id !== '' ? $id : null;
    }

    private function removeSourceAttachmentBestEffort(Attachment $attachment): void
    {
        $txManager = $this->entityManager->getTransactionManager();
        $inTx = $txManager->isStarted();

        try {
            if ($inTx) {
                $txManager->run(function () use ($attachment): void {
                    $this->entityManager->removeEntity($attachment);
                });
            } else {
                $this->entityManager->removeEntity($attachment);
            }
        } catch (DeadlockException $e) {
            if ($inTx) {
                throw $e;
            }
        } catch (Throwable) {
            // Best-effort cleanup after the imported Email has already been persisted;
            // avoid surfacing transient storage/cleanup errors that trigger 409 retry lockouts.
        }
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
