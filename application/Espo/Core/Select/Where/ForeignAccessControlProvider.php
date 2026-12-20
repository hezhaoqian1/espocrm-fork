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

namespace Espo\Core\Select\Where;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Binding\Binder;
use Espo\Core\Binding\BindingContainer;
use Espo\Core\Binding\BindingData;
use Espo\Core\InjectableFactory;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Select\AccessControl\Applier as AccessControlApplier;
use Espo\Core\Select\AccessControl\FilterFactory as AccessControlFilterFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Type\RelationType;
use stdClass;
use Throwable;

/**
 * Builds record-level READ ACL constraints for foreign entities joined by Where clauses.
 */
class ForeignAccessControlProvider
{
    /** @var array<string, true> */
    private static array $inProgress = [];

    public function __construct(
        private InjectableFactory $injectableFactory,
        private UserAclManagerProvider $userAclManagerProvider,
        private Metadata $metadata,
        private Defs $ormDefs,
    ) {}

    /**
     * Returns:
     * - `null` when the user has unrestricted READ access to `$foreignEntityType`,
     * - `false` when the user has NO READ access (caller must fail closed),
     * - `Select` subquery yielding allowed `$selectAttribute` values otherwise.
     */
    public function getAllowedIdSubQuery(
        string $foreignEntityType,
        User $user,
        string $selectAttribute = Attribute::ID,
    ): Select|false|null {

        if ($user->isSystem()) {
            return null;
        }

        if (!$user->isFetched() || !$user->hasId()) {
            return false;
        }

        $reentrancyKey = $user->getId() . "\0" .
            ($user->isPortal() ? '1' : '0') . "\0" .
            $foreignEntityType;

        if (isset(self::$inProgress[$reentrancyKey])) {
            return false;
        }

        self::$inProgress[$reentrancyKey] = true;

        try {
            return $this->computeAllowedIdSubQuery($foreignEntityType, $user, $selectAttribute);
        } finally {
            unset(self::$inProgress[$reentrancyKey]);
        }
    }

    /**
     * Build join ON conditions constraining `$link` on `$entityType` to records readable by `$user`.
     *
     * Returns `null` if no extra condition is required.
     *
     * @return array<string, mixed>|null
     */
    public function getJoinConditions(string $entityType, string $link, User $user): ?array
    {
        if ($user->isSystem()) {
            return null;
        }

        $entityDefs = $this->ormDefs->tryGetEntity($entityType);
        $relationDefs = $entityDefs?->tryGetRelation($link);

        if ($relationDefs === null) {
            return null;
        }

        $relationType = $relationDefs->getType();

        if ($relationType === RelationType::BELONGS_TO_PARENT) {
            return [Attribute::ID . '=' => []];
        }

        if (!$relationDefs->hasForeignEntityType()) {
            return [Attribute::ID . '=' => []];
        }

        $foreignEntityType = $relationDefs->getForeignEntityType();

        if ($relationType === RelationType::MANY_MANY) {
            if (!$relationDefs->hasForeignMidKey()) {
                return [Attribute::ID . '=' => []];
            }

            $column = $relationDefs->getForeignMidKey();
            $selectAttribute = $relationDefs->hasForeignKey()
                ? $relationDefs->getForeignKey()
                : Attribute::ID;
        } else {
            $column = Attribute::ID;
            $selectAttribute = Attribute::ID;
        }

        $allowed = $this->getAllowedIdSubQuery($foreignEntityType, $user, $selectAttribute);

        if ($allowed === null) {
            return null;
        }

        if ($allowed === false) {
            return [$column . '=' => []];
        }

        return [$column . '=s' => $allowed];
    }

    private function computeAllowedIdSubQuery(
        string $foreignEntityType,
        User $user,
        string $selectAttribute,
    ): Select|false|null {

        try {
            $aclManager = $this->userAclManagerProvider->get($user);
        } catch (NotAvailable) {
            return false;
        }

        if ($user->isPortal() && !$aclManager instanceof PortalAclManager) {
            return false;
        }

        $acl = $aclManager->createUserAcl($user);

        if ($user->isPortal() && !$acl instanceof PortalAcl) {
            return false;
        }

        try {
            if (!$acl->checkScope($foreignEntityType, Table::ACTION_READ)) {
                return false;
            }
        } catch (NotImplemented) {
            return false;
        }

        $scopeAclKey = $user->isPortal() ? 'aclPortal' : 'acl';
        $scopeAcl = $this->metadata->get(['scopes', $foreignEntityType, $scopeAclKey]);

        $resolverKey = $user->isPortal()
            ? 'portalAccessControlFilterResolverClassName'
            : 'accessControlFilterResolverClassName';
        $customResolver = $this->metadata->get(['selectDefs', $foreignEntityType, $resolverKey]);
        $hasCustomResolver = is_string($customResolver) && $customResolver !== '';

        $filterMap = $this->metadata->get(['selectDefs', $foreignEntityType, 'accessControlFilterClassNameMap']);
        $hasCustomFilterMap = is_array($filterMap) && $filterMap !== [];

        $readLevel = $acl->getLevel($foreignEntityType, Table::ACTION_READ);
        $mapData = $acl->getMapData();
        $scopeTableEntry = ($mapData->table ?? null) instanceof stdClass
            ? ($mapData->table->$foreignEntityType ?? null)
            : null;

        if ($scopeTableEntry === false) {
            return false;
        }

        $isBooleanTrue = $scopeTableEntry === true;

        // Attachment access is parent/related-delegated via Attachment\AccessChecker rather than
        // standalone OnlyOwn (createdById); applying OnlyOwn here would break Document.fileName and
        // shared Email/Note attachment filters.
        if (
            $foreignEntityType === Attachment::ENTITY_TYPE &&
            !$hasCustomResolver &&
            !$hasCustomFilterMap
        ) {
            return null;
        }

        if ($isBooleanTrue && !$hasCustomResolver && !$hasCustomFilterMap) {
            return null;
        }

        if ($readLevel === Table::LEVEL_NO && !$hasCustomResolver && !$isBooleanTrue) {
            return false;
        }

        if (
            $scopeTableEntry === null &&
            $scopeAcl !== true &&
            !$hasCustomResolver &&
            !$hasCustomFilterMap &&
            in_array($readLevel, [Table::LEVEL_ALL, Table::LEVEL_YES], true)
        ) {
            return null;
        }

        $subQueryBuilder = SelectBuilder::create()
            ->from($foreignEntityType)
            ->select([$selectAttribute]);

        $bindingData = new BindingData();
        $binder = new Binder($bindingData);
        $binder
            ->bindInstance(User::class, $user)
            ->bindInstance(AclManager::class, $aclManager)
            ->bindInstance(Acl::class, $acl);

        if ($user->isPortal()) {
            $binder->bindInstance(PortalAcl::class, $acl);
            $binder->bindInstance(PortalAclManager::class, $aclManager);
        }

        if (($readLevel === Table::LEVEL_YES || $isBooleanTrue) && !$hasCustomResolver) {
            $bindingContainer = new BindingContainer($bindingData);

            try {
                $filterFactory = $this->injectableFactory->createWithBinding(
                    AccessControlFilterFactory::class,
                    $bindingContainer
                );

                if ($filterFactory->has($foreignEntityType, 'mandatory')) {
                    $filterFactory->create($foreignEntityType, $user, 'mandatory')->apply($subQueryBuilder);
                }

                $allFilterName = $user->isPortal() ? 'portalAll' : 'all';

                if (is_array($filterMap) && !empty($filterMap[$allFilterName])) {
                    $filterFactory->create($foreignEntityType, $user, $allFilterName)->apply($subQueryBuilder);
                }
            } catch (Throwable) {
                return false;
            }
        } else {
            $binder
                ->for(AccessControlApplier::class)
                ->bindValue('$entityType', $foreignEntityType);

            $bindingContainer = new BindingContainer($bindingData);

            try {
                $applier = $this->injectableFactory->createWithBinding(
                    AccessControlApplier::class,
                    $bindingContainer
                );

                $applier->apply($subQueryBuilder);
            } catch (Throwable) {
                return false;
            }
        }

        $built = $subQueryBuilder->build();
        $raw = $built->getRaw();

        $hasRestriction =
            !empty($raw['whereClause']) ||
            !empty($raw['joins']) ||
            !empty($raw['leftJoins']) ||
            !empty($raw['customJoin']) ||
            !empty($raw['customWhere']) ||
            !empty($raw['havingClause']) ||
            !empty($raw['customHaving']);

        if (!$hasRestriction) {
            return null;
        }

        if (
            ($raw['whereClause'] ?? null) === [Attribute::ID => null] &&
            empty($raw['joins']) &&
            empty($raw['leftJoins']) &&
            empty($raw['customJoin']) &&
            empty($raw['customWhere']) &&
            empty($raw['havingClause']) &&
            empty($raw['customHaving'])
        ) {
            return false;
        }

        $allowedSubQuery = $subQueryBuilder
            ->select([$selectAttribute])
            ->order([])
            ->limit(null, null)
            ->build();

        // User\AccessControlFilters\Mandatory excludes built-in `type = system` from the User
        // directory UI, whereas non-secret system-attributed foreign links (e.g. Note.users
        // isLinked in Stream) must remain visible to internal users with User scope READ.
        if ($foreignEntityType === User::ENTITY_TYPE && !$user->isPortal()) {
            return SelectBuilder::create()
                ->from(User::ENTITY_TYPE)
                ->select([$selectAttribute])
                ->where([
                    'OR' => [
                        [$selectAttribute . '=s' => $allowedSubQuery],
                        ['type' => User::TYPE_SYSTEM],
                    ],
                ])
                ->build();
        }

        return $allowedSubQuery;
    }
}
