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

namespace Espo\Tools\App;

use Espo\Core\Name\Field;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;

use Espo\Repositories\Preferences as Repository;
use Espo\Entities\Preferences;
use Espo\Entities\User;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Json;
use Espo\Core\Utils\Metadata;

use stdClass;

class PreferencesService
{
    private EntityManager $entityManager;
    private User $user;
    private Acl $acl;
    private Config $config;
    private FieldValidationManager $fieldValidationManager;
    private Metadata $metadata;

    public function __construct(
        EntityManager $entityManager,
        User $user,
        Acl $acl,
        Config $config,
        FieldValidationManager $fieldValidationManager,
        Metadata $metadata
    ) {
        $this->entityManager = $entityManager;
        $this->user = $user;
        $this->acl = $acl;
        $this->config = $config;
        $this->fieldValidationManager = $fieldValidationManager;
        $this->metadata = $metadata;
    }

    /**
     * @throws Forbidden
     */
    protected function processAccessCheck(string $userId): void
    {
        if (!$this->acl->checkAdmin()) {
            if ($this->user->getId() !== $userId) {
                throw new Forbidden();
            }
        }
    }

    /**
     * @throws Forbidden
     */
    protected function processTargetUserAccessCheck(User $targetUser): void
    {
        if ($targetUser->isSystem()) {
            throw new Forbidden();
        }

        if ($targetUser->isSuperAdmin() && !$this->user->isSuperAdmin()) {
            throw new Forbidden();
        }
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    public function read(string $userId): Preferences
    {
        $this->processAccessCheck($userId);

        if ($this->acl->getLevel(Preferences::ENTITY_TYPE, Table::ACTION_READ) === Table::LEVEL_NO) {
            throw new Forbidden();
        }

        /** @var ?User $user */
        $user = $this->entityManager->getEntityById(User::ENTITY_TYPE, $userId);

        if (!$user || $user->getId() !== $userId) {
            throw new NotFound();
        }

        $this->processTargetUserAccessCheck($user);

        /** @var ?Preferences $entity */
        $entity = $this->entityManager->getEntityById(Preferences::ENTITY_TYPE, $userId);

        if (!$entity) {
            throw new NotFound();
        }

        $entity->set(Field::NAME, $user->getName());
        $entity->set('isPortalUser', $user->isPortal());

        // @todo Remove.
        $entity->clear('smtpPassword');

        $forbiddenAttributeList = $this->acl
            ->getScopeForbiddenAttributeList(Preferences::ENTITY_TYPE, Table::ACTION_READ);

        foreach ($forbiddenAttributeList as $attribute) {
            $entity->clear($attribute);
        }

        return $entity;
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     * @throws BadRequest
     */
    public function update(string $userId, stdClass $data): Preferences
    {
        $this->processAccessCheck($userId);

        if ($this->acl->getLevel(Preferences::ENTITY_TYPE, Table::ACTION_EDIT) === Table::LEVEL_NO) {
            throw new Forbidden();
        }

        $data = clone $data;

        if (property_exists($data, Attribute::ID)) {
            if (!is_string($data->id) || $data->id !== $userId) {
                throw new Forbidden();
            }

            unset($data->id);
        }

        unset($data->{Field::NAME}, $data->isPortalUser);

        $forbiddenAttributeList = $this->acl
            ->getScopeForbiddenAttributeList(Preferences::ENTITY_TYPE, Table::ACTION_EDIT);

        foreach ($forbiddenAttributeList as $attribute) {
            unset($data->$attribute);
        }

        /** @var ?User $user */
        $user = $this->entityManager->getEntityById(User::ENTITY_TYPE, $userId);

        if (!$user || $user->getId() !== $userId) {
            throw new NotFound();
        }

        $this->processTargetUserAccessCheck($user);

        /** @var Preferences $entity */
        $entity = $this->entityManager->getTransactionManager()->run(
            function () use ($userId, $data): Preferences {
                $repository = $this->getRepository();
                $repository->clearCache($userId);

                $entity = $repository->getByIdForUpdate($userId);

                if (!$entity) {
                    throw new NotFound();
                }

                $entity->set($data);
                $entity->set(Attribute::ID, $userId);

                $this->fieldValidationManager->process($entity, $data);

                $this->entityManager->saveEntity($entity);

                return $entity;
            }
        );

        $entity->set(Field::NAME, $user->getName());
        $entity->set('isPortalUser', $user->isPortal());

        // @todo Remove.
        $entity->clear('smtpPassword');

        $forbiddenReadAttributeList = $this->acl
            ->getScopeForbiddenAttributeList(Preferences::ENTITY_TYPE, Table::ACTION_READ);

        foreach ($forbiddenReadAttributeList as $attribute) {
            $entity->clear($attribute);
        }

        return $entity;
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    public function resetToDefaults(string $userId): void
    {
        $this->processAccessCheck($userId);

        if ($this->acl->getLevel(Preferences::ENTITY_TYPE, Table::ACTION_EDIT) === Table::LEVEL_NO) {
            throw new Forbidden();
        }

        /** @var ?User $user */
        $user = $this->entityManager->getEntityById(User::ENTITY_TYPE, $userId);

        if (!$user || $user->getId() !== $userId) {
            throw new NotFound();
        }

        $this->processTargetUserAccessCheck($user);

        $forbiddenAttributeList = $this->acl
            ->getScopeForbiddenAttributeList(Preferences::ENTITY_TYPE, Table::ACTION_EDIT);

        /** @var array<string, array<string, mixed>> $fields */
        $fields = $this->metadata->get(['entityDefs', Preferences::ENTITY_TYPE, 'fields']) ?? [];

        $this->entityManager->getTransactionManager()->run(
            function () use ($userId, $forbiddenAttributeList, $fields): void {
                $repository = $this->getRepository();
                $preservedValues = [];

                if ($forbiddenAttributeList !== []) {
                    $repository->clearCache($userId);

                    $currentEntity = $repository->getByIdForUpdate($userId);

                    if (!$currentEntity) {
                        throw new NotFound();
                    }

                    foreach ($forbiddenAttributeList as $attribute) {
                        if (
                            $attribute === Attribute::ID ||
                            $attribute === 'data' ||
                            $attribute === Field::NAME ||
                            $attribute === 'isPortalUser' ||
                            $attribute === 'autoFollowEntityTypeList' ||
                            !empty($fields[$attribute]['notStorable'])
                        ) {
                            continue;
                        }

                        if ($currentEntity->has($attribute)) {
                            $preservedValues[$attribute] = $currentEntity->get($attribute);
                        }
                    }
                }

                $result = $repository->resetToDefaults($userId);

                if (!$result) {
                    throw new NotFound();
                }

                if ($preservedValues === []) {
                    return;
                }

                /** @var ?Preferences $resetEntity */
                $resetEntity = $this->entityManager->getEntityById(Preferences::ENTITY_TYPE, $userId);

                if (!$resetEntity) {
                    return;
                }

                $needsRestore = false;

                foreach ($preservedValues as $attribute => $value) {
                    if (
                        !$resetEntity->has($attribute) ||
                        Json::encode($resetEntity->get($attribute)) !== Json::encode($value)
                    ) {
                        $needsRestore = true;

                        break;
                    }
                }

                if ($needsRestore) {
                    $resetEntity->set($preservedValues);
                    $resetEntity->set(Attribute::ID, $userId);
                    $this->entityManager->saveEntity($resetEntity);
                }
            }
        );
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    public function resetDashboard(string $userId): stdClass
    {
        $this->processAccessCheck($userId);

        if ($this->acl->getLevel(Preferences::ENTITY_TYPE, Table::ACTION_EDIT) === Table::LEVEL_NO) {
            throw new Forbidden();
        }

        /** @var ?User $user */
        $user = $this->entityManager->getEntityById(User::ENTITY_TYPE, $userId);

        if (!$user || $user->getId() !== $userId) {
            throw new NotFound();
        }

        $this->processTargetUserAccessCheck($user);

        $preferences = $this->entityManager->getEntityById(Preferences::ENTITY_TYPE, $userId);

        if (!$preferences) {
            throw new NotFound();
        }

        if ($user->isPortal()) {
            throw new Forbidden();
        }

        $forbiddenAttributeList = $this->acl
            ->getScopeForbiddenAttributeList(Preferences::ENTITY_TYPE, Table::ACTION_EDIT);

        if (
            in_array('dashboardLayout', $forbiddenAttributeList) ||
            in_array('dashletsOptions', $forbiddenAttributeList)
        ) {
            throw new Forbidden();
        }

        $dashboardLayout = $this->config->get('dashboardLayout');
        $dashletsOptions = null;

        if (!$dashboardLayout) {
            $dashboardLayout = $this->metadata->get('app.defaultDashboardLayouts.Standard');
            $dashletsOptions = $this->metadata->get('app.defaultDashboardOptions.Standard');
        }

        if ($dashletsOptions === null) {
            $dashletsOptions = $this->config->get('dashletsOptions');
        }

        /** @var Preferences $preferences */
        $preferences = $this->entityManager->getTransactionManager()->run(
            function () use ($userId, $dashboardLayout, $dashletsOptions): Preferences {
                $repository = $this->getRepository();
                $repository->clearCache($userId);

                $preferences = $repository->getByIdForUpdate($userId);

                if (!$preferences) {
                    throw new NotFound();
                }

                $preferences->set([
                    'dashboardLayout' => $dashboardLayout,
                    'dashletsOptions' => $dashletsOptions,
                ]);

                $this->entityManager->saveEntity($preferences);

                return $preferences;
            }
        );

        return (object) [
            'dashboardLayout' => $preferences->get('dashboardLayout'),
            'dashletsOptions' => $preferences->get('dashletsOptions'),
        ];
    }

    private function getRepository(): Repository
    {
        /** @var Repository */
        return $this->entityManager->getRepository(Preferences::ENTITY_TYPE);
    }
}
