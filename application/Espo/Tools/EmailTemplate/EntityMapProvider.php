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

namespace Espo\Tools\EmailTemplate;

use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\ServiceFactory;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;

/**
 * @since 9.2.0
 * @internal
 */
class EntityMapProvider
{
    public function __construct(
        private EntityManager $entityManager,
        private AclManager $aclManager,
        private ServiceContainer $serviceContainer,
        private Metadata $metadata,
        private ServiceFactory $recordServiceFactory,
        private ?User $user = null,
    ) {}

    /**
     * @return array<string, Entity>
     */
    public function get(Entity $entity, User $user, bool $applyAcl): array
    {
        /** @var array<string, string> $map */
        $map = $this->metadata->get("app.emailTemplate.entityLinkMapping.{$entity->getEntityType()}") ?? [];

        $output = [];

        foreach ($map as $entityType => $link) {
            $related = $this->getRelated(
                entity: $entity,
                link: $link,
                user: $user,
                applyAcl: $applyAcl,
            );

            if ($related) {
                $output[$entityType] = $related;
            }
        }

        return $output;
    }

    private function getRelated(
        Entity $entity,
        string $link,
        User $user,
        bool $applyAcl,
    ): ?Entity {

        if (!$entity->hasId()) {
            return null;
        }

        $entityType = $entity->getEntityType();

        if (!$this->isValidEntityType($entityType)) {
            return null;
        }

        $entityDefs = $this->entityManager->getDefs()->tryGetEntity($entityType);

        if (!$entityDefs || !$entityDefs->hasRelation($link)) {
            return null;
        }

        $forbiddenLinkList = $this->aclManager->getScopeRestrictedLinkList(
            $entityType,
            [
                GlobalRestriction::TYPE_FORBIDDEN,
                GlobalRestriction::TYPE_INTERNAL,
                GlobalRestriction::TYPE_ONLY_ADMIN,
            ]
        );

        if (in_array($link, $forbiddenLinkList, true)) {
            return null;
        }

        if ($applyAcl) {
            if (
                $entityDefs->hasField($link) &&
                !$this->aclManager->checkField($user, $entityType, $link)
            ) {
                return null;
            }

            if (!$this->aclManager->checkLink($user, $entityType, $link)) {
                return null;
            }
        }

        if (
            $entityDefs->getRelation($link)->getType() === Entity::BELONGS_TO_PARENT ||
            $entity->getRelationType($link) === Entity::BELONGS_TO_PARENT
        ) {
            $foreignType = $entity->get($link . 'Type');

            if (
                !is_string($foreignType) ||
                $foreignType === '' ||
                trim($foreignType) !== $foreignType ||
                !$this->isValidEntityType($foreignType)
            ) {
                return null;
            }

            if (
                $applyAcl &&
                !$this->aclManager->tryCheck($user, $foreignType, Table::ACTION_READ)
            ) {
                return null;
            }
        }

        $related = $this->entityManager
            ->getRelation($entity, $link)
            ->findOne();

        if (!$related) {
            return null;
        }

        if (
            $applyAcl &&
            !$this->aclManager->tryCheck($user, $related, Table::ACTION_READ)
        ) {
            return null;
        }

        if ((bool) $this->metadata->get(['scopes', $related->getEntityType(), 'entity'])) {
            $this->getRecordService($related->getEntityType(), $user)
                ->loadAdditionalFields($related);
        }

        return $related;
    }

    /**
     * @return RecordService<Entity>
     */
    private function getRecordService(string $entityType, User $user): RecordService
    {
        if ($this->user !== null && $user === $this->user) {
            return $this->serviceContainer->get($entityType);
        }

        return $this->recordServiceFactory->createForUser($entityType, $user);
    }

    private function isValidEntityType(string $entityType): bool
    {
        if (!$this->entityManager->hasRepository($entityType)) {
            return false;
        }

        if ($this->entityManager->getDefs()->tryGetEntity($entityType)?->getParam('skipRebuild')) {
            return false;
        }

        if (!$this->metadata->get(['scopes', $entityType, 'entity'])) {
            return false;
        }

        return $this->entityManager->getRepository($entityType) instanceof RDBRepository;
    }
}
