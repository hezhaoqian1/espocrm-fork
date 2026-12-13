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

namespace Espo\Classes\Record\User;

use Espo\Core\Acl\Cache\Clearer;
use Espo\Core\DataManager;
use Espo\Core\Di\EntityManagerAware;
use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\InjectableFactory;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\Deleted\Restorer;
use Espo\Entities\User;
use Espo\Entities\UserData;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\Tools\User\UserUtil;
use RuntimeException;

/**
 * @implements Restorer<User>
 */
class DeletedRestorer implements Restorer, EntityManagerAware, InjectableFactoryAware
{
    private ?EntityManager $entityManager = null;
    private ?InjectableFactory $injectableFactory = null;

    public function __construct(
        private DefaultRestorer $defaultRestorer,
        private UserUtil $userUtil,
    ) {}

    public function setEntityManager(EntityManager $entityManager): void
    {
        $this->entityManager = $entityManager;
    }

    public function setInjectableFactory(InjectableFactory $injectableFactory): void
    {
        $this->injectableFactory = $injectableFactory;
    }

    /**
     * @inheritDoc
     */
    public function restore(Entity $entity): void
    {
        $entityManager = $this->entityManager;

        if ($entityManager === null) {
            throw new RuntimeException('EntityManager is required to restore User atomically with UserData.');
        }

        $txManager = $entityManager->getTransactionManager();

        $txManager->run(
            function () use ($entity, $entityManager, $txManager): void {
                $this->processUserExistsChecking($entity);
                $this->defaultRestorer->restore($entity);
                $this->restoreUserData($entity->getId());

                if ($this->injectableFactory !== null) {
                    $injectableFactory = $this->injectableFactory;
                    $userId = $entity->getId();
                    $capturedType = $entity->has(User::FIELD_TYPE) ? $entity->getType() : null;
                    $capturedSnapshot = $capturedType !== null ? clone $entity : null;
                    $fallbackInternalUser = clone $entity;
                    $fallbackInternalUser->set(User::FIELD_TYPE, User::TYPE_REGULAR);

                    $txManager->addAfterCommitCallback(
                        static function () use ($injectableFactory, $entityManager, $fallbackInternalUser, $userId, $capturedSnapshot): void {
                            $clearer = $injectableFactory->create(Clearer::class);
                            $committedUser = null;

                            if ($userId !== '') {
                                $loaded = $entityManager->getEntityById(User::ENTITY_TYPE, $userId);

                                if ($loaded instanceof User && $loaded->getType() !== null) {
                                    $committedUser = $loaded;
                                }
                            }

                            if ($committedUser !== null) {
                                $clearer->clearForUser($committedUser);

                                if (
                                    $capturedSnapshot !== null &&
                                    $capturedSnapshot->isPortal() !== $committedUser->isPortal()
                                ) {
                                    $clearer->clearForUser($capturedSnapshot);
                                }
                            } elseif ($capturedSnapshot !== null) {
                                $clearer->clearForUser($capturedSnapshot);
                            } else {
                                $clearer->clearForUser($fallbackInternalUser);
                                $clearer->clearForAllPortalUsers();
                            }

                            $injectableFactory->create(DataManager::class)->updateCacheTimestamp();
                        }
                    );
                }
            }
        );
    }

    private function restoreUserData(string $userId): void
    {
        if ($this->entityManager === null) {
            return;
        }

        $userDataRepo = $this->entityManager->getRDBRepositoryByClass(UserData::class);

        $active = $userDataRepo
            ->where(['userId' => $userId])
            ->forUpdate()
            ->findOne();

        if ($active !== null) {
            return;
        }

        // Two-step lookup prioritizes 2FA-enabled UserData without relying on ORDER BY bool DESC,
        // which sorts NULL first on PostgreSQL (NULLS FIRST) vs last on MariaDB/MySQL.
        $deletedUserData = $userDataRepo
            ->clone(
                SelectBuilder::create()
                    ->from(UserData::ENTITY_TYPE)
                    ->where([
                        'userId' => $userId,
                        Attribute::DELETED => true,
                        'auth2FA' => true,
                    ])
                    ->withDeleted()
                    ->forUpdate()
                    ->order(Attribute::ID, 'DESC')
                    ->build()
            )
            ->findOne();

        if ($deletedUserData === null) {
            $deletedUserData = $userDataRepo
                ->clone(
                    SelectBuilder::create()
                        ->from(UserData::ENTITY_TYPE)
                        ->where([
                            'userId' => $userId,
                            Attribute::DELETED => true,
                        ])
                        ->withDeleted()
                        ->forUpdate()
                        ->order(Attribute::ID, 'DESC')
                        ->build()
                )
                ->findOne();
        }

        if ($deletedUserData !== null) {
            $userDataRepo->restoreDeleted($deletedUserData->getId());
        }
    }

    /**
     * @throws Conflict
     */
    private function processUserExistsChecking(User $user): void
    {
        if ($this->userUtil->checkExists($user)) {
            throw new Conflict('userNameExists');
        }
    }
}
