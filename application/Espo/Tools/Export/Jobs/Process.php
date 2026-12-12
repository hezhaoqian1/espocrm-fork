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

namespace Espo\Tools\Export\Jobs;

use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Job\Job;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Export;
use Espo\Entities\Notification;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Export\Factory;
use Espo\Tools\Export\Result;

use RuntimeException;
use Throwable;

class Process implements Job
{
    public const string PARAM_USER_SCOPES = 'userScopes';

    public function __construct(
        private EntityManager $entityManager,
        private Factory $factory,
        private Language $language,
        private AclManager $aclManager,
        private Config $config,
        private Metadata $metadata,
        private LanguageFactory $languageFactory,
    ) {}

    public function run(JobData $data): void
    {
        $id = $data->getTargetId();

        if (!$id) {
            throw new RuntimeException("ID not passed to the export job.");
        }

        $entity = $this->entityManager->getRDBRepositoryByClass(Export::class)->getById($id);

        if (!$entity) {
            throw new RuntimeException("Export '$id' not found.");
        }

        if ($entity->getStatus() !== Export::STATUS_PENDING) {
            throw new RuntimeException(
                "Export '$id' has status '{$entity->getStatus()}', expected '" .
                Export::STATUS_PENDING . "'."
            );
        }

        $claimQuery = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Export::ENTITY_TYPE)
            ->set(['status' => Export::STATUS_RUNNING])
            ->where([
                Attribute::ID => $id,
                'status' => Export::STATUS_PENDING,
                Attribute::DELETED => false,
            ])
            ->build();

        $claimed = $this->entityManager->getQueryExecutor()->execute($claimQuery)->rowCount();

        if ($claimed !== 1) {
            throw new RuntimeException(
                "Export '$id' could not be claimed from '" . Export::STATUS_PENDING . "' status."
            );
        }

        $entity->setStatus(Export::STATUS_RUNNING);
        $entity->setFetched('status', Export::STATUS_RUNNING);

        try {
            $user = $this->getUser($entity, $data);

            $params = $entity->getParams();

            $this->checkAccess($user, $params->getEntityType());

            $export = $this->factory->createForUser($user);

            $result = $export
                ->setParams($user->isSystem() ? $params : $params->withAccessControl(true))
                ->run();
        } catch (Throwable $e) {
            $this->setFailed($entity);

            throw new RuntimeException("Export job error: " . $e->getMessage(), previous: $e);
        }

        $this->setSuccess($entity, $result);

        $this->entityManager->refreshEntity($entity);

        if ($entity->notifyOnFinish()) {
            $this->notifyFinish($entity, $user);
        }
    }

    private function checkAccess(User $user, string $entityType): void
    {
        if ($user->isSystem()) {
            return;
        }

        if ($this->config->get('exportDisabled') && !$user->isEffectiveAdmin()) {
            throw new RuntimeException("Export disabled for non-admin users.");
        }

        $acl = $this->aclManager->createUserAcl($user);

        if ($acl->getPermissionLevel(Permission::EXPORT) !== Table::LEVEL_YES) {
            throw new RuntimeException("No 'export' permission.");
        }

        if (!$acl->check($entityType, Table::ACTION_READ)) {
            throw new RuntimeException("No 'read' access to '$entityType'.");
        }

        if ($this->metadata->get(['recordDefs', $entityType, 'exportDisabled'])) {
            throw new RuntimeException("Export disabled for '$entityType'.");
        }
    }

    private function notifyFinish(Export $entity, User $user): void
    {
        $notification = $this->entityManager->getRDBRepositoryByClass(Notification::class)->getNew();

        $url = '?entryPoint=download&id=' . $entity->getAttachmentId();

        $language = $this->getUserLanguage($user);

        $message = str_replace(
            '{url}',
            $url,
            $language->translateLabel('exportProcessed', 'messages', 'Export')
        );

        $notification
            ->setType(Notification::TYPE_MESSAGE)
            ->setMessage($message)
            ->setUserId($entity->getCreatedBy()->getId());

        $this->entityManager->saveEntity($notification);
    }

    private function getUserLanguage(User $user): Language
    {
        if (!$user->hasId()) {
            return $this->language;
        }

        /** @var ?Preferences $preferences */
        $preferences = $this->entityManager->getEntityById(Preferences::ENTITY_TYPE, $user->getId());

        $langName = $preferences?->get('language');

        if (!is_string($langName) || $langName === '') {
            return $this->language;
        }

        return $this->languageFactory->create($langName);
    }

    private function setFailed(Export $entity): void
    {
        $entity->setStatus(Export::STATUS_FAILED);

        $this->entityManager->saveEntity($entity);
    }

    private function setSuccess(Export $entity, Result $result): void
    {
        $entity
            ->setStatus(Export::STATUS_SUCCESS)
            ->setAttachmentId($result->getAttachmentId());

        $this->entityManager->saveEntity($entity);
    }

    private function getUser(Export $entity, JobData $data): User
    {
        $user = $this->entityManager->getRDBRepositoryByClass(User::class)->getById($entity->getCreatedBy()->getId());

        if (!$user) {
            throw new RuntimeException("Export entity '{$entity->getId()}', user not found.");
        }

        if (!$user->isActive()) {
            throw new RuntimeException("Export entity '{$entity->getId()}', user is not active.");
        }

        if ($user->isPortal()) {
            throw new RuntimeException("Export entity '{$entity->getId()}', idle exports are not allowed for portal users.");
        }

        $userScopes = $data->get(self::PARAM_USER_SCOPES);

        if (is_array($userScopes)) {
            $user->setScopes($userScopes);
        }

        return $user;
    }
}
