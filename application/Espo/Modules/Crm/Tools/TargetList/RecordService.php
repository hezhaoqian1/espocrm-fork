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

namespace Espo\Modules\Crm\Tools\TargetList;

use Closure;
use Espo\Core\Acl;
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\HookManager;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\TargetList;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use RuntimeException;
use stdClass;

class RecordService
{
    private const UNLINK_BATCH_SIZE = 200;

    /** @var string[] */
    private const DEFAULT_READ_FOREIGN_LINK_LIST = [
        'accounts',
        'contacts',
        'leads',
        'users',
    ];

    public function __construct(
        private EntityManager $entityManager,
        private Acl $acl,
        private HookManager $hookManager,
        private MetadataProvider $metadataProvider,
        private ?InjectableFactory $injectableFactory = null,
        private ?Metadata $metadata = null,
        private ?User $user = null,
    ) {}

    /**
     * Unlink all targets.
     *
     * @throws Forbidden
     * @throws NotFound
     * @throws BadRequest
     */
    public function unlinkAll(string $id, string $link): void
    {
        $effectiveUser = $this->resolveAlignedUser();

        if (!$this->acl->checkScope(TargetList::ENTITY_TYPE, Table::ACTION_EDIT)) {
            throw new Forbidden();
        }

        if (!in_array($link, $this->metadataProvider->getTargetLinkList(), true)) {
            throw new BadRequest("Not supported link.");
        }

        $relationDefs = $this->entityManager
            ->getDefs()
            ->getEntity(TargetList::ENTITY_TYPE)
            ->tryGetRelation($link);

        $this->processForbiddenLinkEditCheck($link, $relationDefs);

        $foreignEntityType = $relationDefs?->hasForeignEntityType() ?
            $relationDefs->getForeignEntityType() :
            null;

        $linkForeignAccessCheckDisabled = (bool) (
            $this->metadata?->get([
                'recordDefs',
                TargetList::ENTITY_TYPE,
                'relationships',
                $link,
                'linkForeignAccessCheckDisabled',
            ]) ?? false
        );

        /** @var Table::ACTION_* $requiredForeignAction */
        $requiredForeignAction = $this->metadata !== null ?
            (
                $this->metadata->get([
                    'recordDefs',
                    TargetList::ENTITY_TYPE,
                    'relationships',
                    $link,
                    'linkRequiredForeignAccess',
                ]) ?? Table::ACTION_EDIT
            ) :
            (
                in_array($link, self::DEFAULT_READ_FOREIGN_LINK_LIST, true) ?
                    Table::ACTION_READ :
                    Table::ACTION_EDIT
            );

        if (
            !$linkForeignAccessCheckDisabled &&
            $foreignEntityType !== null &&
            !$this->acl->checkScope($foreignEntityType, $requiredForeignAction)
        ) {
            throw new Forbidden();
        }

        $entity = $this->getEntity($id);

        $linkCheck = $this->createLinkCheck($effectiveUser);
        $linkCheck?->processUnlink($entity, $link);

        $foreignEntityType ??= $entity->getRelationParam($link, RelationParam::ENTITY);

        if (!is_string($foreignEntityType) || $foreignEntityType === '') {
            throw new RuntimeException();
        }

        if (
            !$linkForeignAccessCheckDisabled &&
            !$this->acl->checkScope($foreignEntityType, $requiredForeignAction)
        ) {
            throw new Forbidden();
        }

        $isManyToMany = $relationDefs === null || $relationDefs->isManyToMany();
        $linkEntityType = $isManyToMany ? $this->getLinkEntityType($entity, $link) : null;

        $midKey = ($relationDefs !== null && $relationDefs->hasMidKey()) ?
            $relationDefs->getMidKey() :
            'targetListId';
        $foreignMidKey = ($relationDefs !== null && $relationDefs->hasForeignMidKey()) ?
            $relationDefs->getForeignMidKey() :
            lcfirst($foreignEntityType) . 'Id';
        $relationConditions = ($relationDefs !== null && $isManyToMany) ?
            $relationDefs->getConditions() :
            [];

        $relation = $this->entityManager
            ->getRDBRepositoryByClass(TargetList::class)
            ->getRelation($entity, $link);

        $lastId = null;
        $anyUnlinked = false;

        while (true) {
            $batchSelectBuilder = SelectBuilder::create()
                ->from($foreignEntityType)
                ->order(Attribute::ID)
                ->limit(0, self::UNLINK_BATCH_SIZE);

            if ($isManyToMany) {
                $batchSelectBuilder->withDeleted();
            }

            if ($lastId !== null) {
                $batchSelectBuilder->where([Attribute::ID . '>' => $lastId]);
            }

            /** @var iterable<Entity> $foreignCollection */
            $foreignCollection = $relation
                ->clone($batchSelectBuilder->build())
                ->find();

            $count = 0;
            $authorizedIdList = [];
            /** @var Entity[] $authorizedEntityList */
            $authorizedEntityList = [];

            foreach ($foreignCollection as $foreignEntity) {
                $count++;
                $foreignId = $foreignEntity->getId();
                $lastId = $foreignId;

                if (
                    $this->canUnlinkForeign(
                        $entity,
                        $link,
                        $foreignEntity,
                        $linkCheck,
                        $requiredForeignAction,
                        $linkForeignAccessCheckDisabled
                    )
                ) {
                    $authorizedIdList[] = $foreignId;

                    if (!$isManyToMany) {
                        $authorizedEntityList[] = $foreignEntity;
                    }
                }
            }

            if ($isManyToMany && $authorizedIdList !== [] && $linkEntityType !== null) {
                $where = array_merge($relationConditions, [
                    $midKey => $entity->getId(),
                    $foreignMidKey => $authorizedIdList,
                    Attribute::DELETED => false,
                ]);

                $updateQuery = $this->entityManager->getQueryBuilder()
                    ->update()
                    ->in($linkEntityType)
                    ->set([Attribute::DELETED => true])
                    ->where($where)
                    ->build();

                $this->entityManager->getTransactionManager()->run(
                    function () use ($updateQuery): void {
                        $this->entityManager->getQueryExecutor()->execute($updateQuery);
                    }
                );

                $anyUnlinked = true;
            } elseif (!$isManyToMany && $authorizedEntityList !== []) {
                $this->entityManager->getTransactionManager()->run(
                    static function () use ($relation, $authorizedEntityList): void {
                        foreach ($authorizedEntityList as $authorizedEntity) {
                            $relation->unrelate($authorizedEntity, [SaveOption::API => true]);
                        }
                    }
                );

                $anyUnlinked = true;
            }

            if ($count < self::UNLINK_BATCH_SIZE) {
                break;
            }
        }

        if ($anyUnlinked) {
            $this->hookManager->process(TargetList::ENTITY_TYPE, 'afterUnlinkAll', $entity, [], ['link' => $link]);
        }
    }

    /**
     * Verify explicit User and Acl alignment (including Portal vs Internal separation).
     *
     * @throws Forbidden
     */
    private function resolveAlignedUser(): ?User
    {
        /** @var ?User $aclUser */
        $aclUser = Closure::bind(
            function (): ?User {
                /** @phpstan-ignore property.notFound */
                return $this->user ?? null;
            },
            $this->acl,
            Acl::class
        )();

        if (
            $this->user !== null &&
            $aclUser !== null &&
            $this->user !== $aclUser &&
            (
                !$this->user->hasId() ||
                !$aclUser->hasId() ||
                $this->user->getId() !== $aclUser->getId()
            )
        ) {
            throw new Forbidden();
        }

        $effectiveUser = $this->user ?? $aclUser;

        if ($effectiveUser !== null && $effectiveUser->isPortal() !== ($this->acl instanceof PortalAcl)) {
            throw new Forbidden();
        }

        return $effectiveUser;
    }

    /**
     * @throws Forbidden
     */
    private function createLinkCheck(?User $effectiveUser): ?LinkCheck
    {
        if ($this->injectableFactory === null) {
            return null;
        }

        if ($effectiveUser === null) {
            throw new Forbidden();
        }

        $bindingBuilder = BindingContainerBuilder::create()
            ->bindInstance(Acl::class, $this->acl)
            ->bindInstance(User::class, $effectiveUser);

        if ($this->acl instanceof PortalAcl) {
            $bindingBuilder->bindInstance(PortalAcl::class, $this->acl);
        }

        /** @var ?AclManager $aclManager */
        $aclManager = Closure::bind(
            function (): ?AclManager {
                /** @phpstan-ignore property.notFound */
                return $this->aclManager ?? null;
            },
            $this->acl,
            Acl::class
        )();

        if ($aclManager !== null) {
            $bindingBuilder->bindInstance(AclManager::class, $aclManager);

            if ($aclManager instanceof PortalAclManager) {
                $bindingBuilder->bindInstance(PortalAclManager::class, $aclManager);
            }
        }

        return $this->injectableFactory->createWithBinding(
            LinkCheck::class,
            $bindingBuilder->build()
        );
    }

    /**
     * @param Table::ACTION_* $requiredForeignAction
     */
    private function canUnlinkForeign(
        TargetList $entity,
        string $link,
        Entity $foreignEntity,
        ?LinkCheck $linkCheck,
        string $requiredForeignAction,
        bool $linkForeignAccessCheckDisabled,
    ): bool {
        if ($linkCheck !== null) {
            try {
                $linkCheck->processUnlinkForeign($entity, $link, $foreignEntity);

                return true;
            } catch (Forbidden) {
                return false;
            }
        }

        if ($linkForeignAccessCheckDisabled) {
            return true;
        }

        return $this->acl->check($foreignEntity, $requiredForeignAction);
    }

    /**
     * @throws Forbidden
     */
    private function processForbiddenLinkEditCheck(string $link, ?RelationDefs $relationDefs): void
    {
        $type = $relationDefs?->getType();

        if (
            $type !== null &&
            !in_array($type, [Entity::MANY_MANY, Entity::HAS_MANY, Entity::HAS_CHILDREN], true)
        ) {
            throw new Forbidden("Only manyMany, hasMany & hasChildren relations are allowed.");
        }

        if (!$this->acl->checkLink(TargetList::ENTITY_TYPE, $link, Table::ACTION_EDIT)) {
            throw new Forbidden();
        }

        $mapData = $this->acl->getMapData();

        $this->assertLinkAndFieldEditAllowed(TargetList::ENTITY_TYPE, $link, $mapData);

        if (
            $relationDefs !== null &&
            $relationDefs->hasForeignEntityType() &&
            $relationDefs->hasForeignRelationName()
        ) {
            $foreignEntityType = $relationDefs->getForeignEntityType();
            $foreignRelationName = $relationDefs->getForeignRelationName();

            if (!$this->acl->checkLink($foreignEntityType, $foreignRelationName, Table::ACTION_EDIT)) {
                throw new Forbidden();
            }

            $this->assertLinkAndFieldEditAllowed($foreignEntityType, $foreignRelationName, $mapData);
        }
    }

    /**
     * @throws Forbidden
     */
    private function assertLinkAndFieldEditAllowed(string $scope, string $link, stdClass $mapData): void
    {
        if (
            in_array($link, $this->acl->getScopeForbiddenLinkList($scope, Table::ACTION_EDIT), true) ||
            in_array($link, $this->acl->getScopeForbiddenLinkList($scope, Table::ACTION_READ), true) ||
            in_array($link, $this->acl->getScopeForbiddenFieldList($scope, Table::ACTION_READ), true)
        ) {
            throw new Forbidden();
        }

        $isAdmin = $this->acl->checkAdmin();

        $restrictionTypes = [
            GlobalRestriction::TYPE_FORBIDDEN,
        ];

        $allowAdminNonAdminReadOnlyLink =
            $isAdmin &&
            in_array(
                $link,
                $this->acl->getScopeRestrictedLinkList(
                    $scope,
                    [GlobalRestriction::TYPE_NON_ADMIN_READ_ONLY]
                ),
                true
            ) &&
            !in_array(
                $link,
                $this->acl->getScopeRestrictedLinkList(
                    $scope,
                    [GlobalRestriction::TYPE_READ_ONLY]
                ),
                true
            );

        if (!$allowAdminNonAdminReadOnlyLink) {
            $restrictionTypes[] = GlobalRestriction::TYPE_READ_ONLY;
        }

        if (!$isAdmin) {
            $restrictionTypes[] = GlobalRestriction::TYPE_ONLY_ADMIN;
            $restrictionTypes[] = GlobalRestriction::TYPE_NON_ADMIN_READ_ONLY;
        }

        if (in_array($link, $this->acl->getScopeRestrictedFieldList($scope, $restrictionTypes), true)) {
            throw new Forbidden();
        }

        $fieldTable = $mapData->fieldTable ?? null;
        $scopeTable = is_object($fieldTable) ? ($fieldTable->$scope ?? null) : null;
        $fieldRule = is_object($scopeTable) ? ($scopeTable->$link ?? null) : null;

        if (is_object($fieldRule) && ($fieldRule->edit ?? null) === Table::LEVEL_NO) {
            throw new Forbidden();
        }
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function getEntity(string $id): TargetList
    {
        $entity = $this->entityManager->getRDBRepositoryByClass(TargetList::class)->getById($id);

        if (!$entity) {
            throw new NotFound();
        }

        if (!$this->acl->check($entity, Table::ACTION_EDIT)) {
            throw new Forbidden();
        }

        return $entity;
    }

    /**
     * @throws BadRequest
     */
    private function getLinkEntityType(TargetList $entity, string $link): string
    {
        if (!in_array($link, $this->metadataProvider->getTargetLinkList(), true)) {
            throw new BadRequest("Not supported link.");
        }

        $foreignEntityType = $entity->getRelationParam($link, RelationParam::ENTITY);

        if (!$foreignEntityType) {
            throw new RuntimeException();
        }

        $linkEntityType = ucfirst($entity->getRelationParam($link, RelationParam::RELATION_NAME) ?? '');

        if ($linkEntityType === '') {
            throw new RuntimeException();
        }

        return $linkEntityType;
    }
}
