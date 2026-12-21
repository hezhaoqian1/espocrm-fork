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
use Espo\Entities\Email;
use Espo\Entities\Note;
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
        bool $includeSystemUser = false,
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
            return $this->computeAllowedIdSubQuery($foreignEntityType, $user, $selectAttribute, $includeSystemUser);
        } finally {
            unset(self::$inProgress[$reentrancyKey]);
        }
    }

    /**
     * Checks whether `$user` has READ access to relation `$link` on `$entityType` and its foreign scope.
     */
    public function isLinkReadable(string $entityType, string $link, User $user): bool
    {
        if ($user->isSystem()) {
            return true;
        }

        if (!$user->isFetched() || !$user->hasId()) {
            return false;
        }

        $relationDefs = $this->ormDefs->tryGetEntity($entityType)?->tryGetRelation($link);

        if ($relationDefs === null || !$relationDefs->hasForeignEntityType()) {
            return false;
        }

        $acl = $this->createVerifiedUserAcl($user);

        if ($acl === null) {
            return false;
        }

        if (
            in_array($link, $acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ), true) ||
            in_array($link, $acl->getScopeForbiddenLinkList($entityType), true)
        ) {
            return false;
        }

        try {
            return $acl->checkScope($relationDefs->getForeignEntityType(), Table::ACTION_READ);
        } catch (NotImplemented) {
            return false;
        }
    }

    /**
     * Build join ON conditions constraining `$link` on `$entityType` to records readable by `$user`.
     *
     * Returns `null` if no extra condition is required.
     *
     * @return array<string|int, mixed>|null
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

        if ($allowed === false) {
            return [$column . '=' => []];
        }

        $attachmentConditions = $foreignEntityType === Attachment::ENTITY_TYPE
            ? $this->buildAttachmentJoinConditions($entityType, $relationType, $user)
            : null;

        if ($allowed === null && $attachmentConditions === null) {
            return null;
        }

        // For MANY_MANY joins, BaseQueryComposer evaluates join $conditions against the middle
        // table rather than the foreign Attachment table — wrap Attachment column guards in a
        // foreign Attachment subquery on `$column`.
        if ($relationType === RelationType::MANY_MANY && $attachmentConditions !== null) {
            $subQueryWhere = $attachmentConditions;

            if ($allowed instanceof Select) {
                $subQueryWhere[] = [$selectAttribute . '=s' => $allowed];
            }

            $attachmentSubQuery = SelectBuilder::create()
                ->from(Attachment::ENTITY_TYPE)
                ->select([$selectAttribute])
                ->where($subQueryWhere)
                ->build();

            return [$column . '=s' => $attachmentSubQuery];
        }

        if ($allowed === null) {
            return $attachmentConditions;
        }

        if ($attachmentConditions === null) {
            return [$column . '=s' => $allowed];
        }

        // Return integer-indexed entries so BaseQueryComposer's `array_merge($conditions, $relationConditions)`
        // never overwrites an ACL `'OR'`/`'AND'` key with a relation's own `'OR'` condition (e.g. LinkConverters\Attachments).
        return array_merge(
            [[$column . '=s' => $allowed]],
            $attachmentConditions,
        );
    }

    /**
     * Restricts parent-delegated Attachment joins according to forbidden fields, inline wysiwyg
     * fields, and cross-entity/cross-record `related` bindings on `$entityType`.
     *
     * Always returns an integer-indexed list so `array_merge($conditions, $relationConditions)` in
     * `BaseQueryComposer::getJoinItemPart()` can never clobber top-level `'OR'`/`'AND'` keys.
     *
     * @return list<array<string|int, mixed>>|null
     */
    private function buildAttachmentJoinConditions(string $entityType, string $relationType, User $user): ?array
    {
        if (
            $user->isSystem() ||
            ($user->isSuperAdmin() && $user->isEffectiveAdmin() && !$user->isPortal())
        ) {
            return null;
        }

        if (!$user->isFetched() || !$user->hasId()) {
            return [[Attribute::ID . '=' => []]];
        }

        $acl = $this->createVerifiedUserAcl($user);

        if ($acl === null) {
            return [[Attribute::ID . '=' => []]];
        }

        $forbiddenFields = [];

        foreach (
            array_merge(
                $acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ),
                $acl->getScopeForbiddenLinkList($entityType),
                $acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ),
            ) as $fieldName
        ) {
            if (is_string($fieldName) && $fieldName !== '') {
                $forbiddenFields[$fieldName] = true;
            }
        }

        $forbiddenFieldList = array_keys($forbiddenFields);

        $fieldDefs = $this->metadata->get(['entityDefs', $entityType, 'fields']);
        $hasForbiddenAttachmentMultiple = false;
        /** @var list<string> $wysiwygFields */
        $wysiwygFields = [];

        if (is_array($fieldDefs)) {
            foreach ($fieldDefs as $fieldName => $def) {
                if (!is_string($fieldName) || !is_array($def)) {
                    continue;
                }

                $fieldType = $def['type'] ?? null;

                if ($fieldType === 'attachmentMultiple' && isset($forbiddenFields[$fieldName])) {
                    $hasForbiddenAttachmentMultiple = true;
                } elseif ($fieldType === 'wysiwyg') {
                    $wysiwygFields[] = $fieldName;
                }
            }
        }

        if ($entityType === Email::ENTITY_TYPE && !in_array('body', $wysiwygFields, true)) {
            $wysiwygFields[] = 'body';
        }

        $forbiddenWysiwyg = [];
        $allowedWysiwyg = [];

        foreach ($wysiwygFields as $wysiwygField) {
            if (isset($forbiddenFields[$wysiwygField])) {
                $forbiddenWysiwyg[] = $wysiwygField;
            } else {
                $allowedWysiwyg[] = $wysiwygField;
            }
        }

        $isParentCollection = in_array($relationType, [RelationType::HAS_CHILDREN, RelationType::HAS_MANY], true);
        /** @var list<array<string|int, mixed>> $andParts */
        $andParts = [];

        if ($forbiddenFieldList !== []) {
            if ($hasForbiddenAttachmentMultiple && $isParentCollection) {
                $andParts[] = ['field!=' => null];
                $andParts[] = ['field!=' => ''];
                $andParts[] = ['field!=' => $forbiddenFieldList];
            } else {
                $andParts[] = [
                    'OR' => [
                        ['field=' => null],
                        ['field!=' => $forbiddenFieldList],
                    ],
                ];
            }
        }

        if ($forbiddenWysiwyg !== []) {
            if ($allowedWysiwyg === [] || ($entityType === Email::ENTITY_TYPE && in_array('body', $forbiddenWysiwyg, true))) {
                $andParts[] = [
                    'OR' => [
                        ['role=' => null],
                        ['role!=' => Attachment::ROLE_INLINE_ATTACHMENT],
                    ],
                ];
            } else {
                $andParts[] = [
                    'OR' => [
                        ['role=' => null],
                        ['role!=' => Attachment::ROLE_INLINE_ATTACHMENT],
                        ['field=' => $allowedWysiwyg],
                    ],
                ];
            }
        }

        if ($isParentCollection) {
            $relatedOrBranches = [
                [
                    'AND' => [
                        ['OR' => [['relatedId=' => null], ['relatedId=' => '']]],
                        ['OR' => [['relatedType=' => null], ['relatedType=' => '']]],
                    ],
                ],
                [
                    'AND' => [
                        ['relatedType=' => $entityType],
                        ['relatedId:' => Attribute::ID],
                    ],
                ],
            ];

            // Note stream attachments may legitimately carry relatedType/relatedId equal to the
            // Note's own parentType/parentId (matching Attachment\AccessChecker::$isNoteStreamParent).
            if ($entityType === Note::ENTITY_TYPE) {
                $relatedOrBranches[] = [
                    'AND' => [
                        ['relatedType!=' => null],
                        ['relatedType!=' => ''],
                        ['relatedId!=' => null],
                        ['relatedId!=' => ''],
                        ['relatedType:' => 'parentType'],
                        ['relatedId:' => 'parentId'],
                    ],
                ];
            }

            $andParts[] = [
                'OR' => $relatedOrBranches,
            ];
        } elseif ($relationType === RelationType::BELONGS_TO || $relationType === RelationType::HAS_ONE) {
            // Single-file / image BELONGS_TO / HAS_ONE links (e.g. Document.file, User.avatar):
            // enforce parent + related + orphan-creator ownership matching Attachment\AccessChecker
            // so a readable record cannot act as an oracle for attachments bound to forbidden records.
            $unboundParent = [
                'AND' => [
                    ['OR' => [['parentId=' => null], ['parentId=' => '']]],
                    ['OR' => [['parentType=' => null], ['parentType=' => '']]],
                ],
            ];
            $boundParent = [
                'AND' => [
                    ['parentType=' => $entityType],
                    ['parentId:' => Attribute::ID],
                ],
            ];
            $unboundRelated = [
                'AND' => [
                    ['OR' => [['relatedId=' => null], ['relatedId=' => '']]],
                    ['OR' => [['relatedType=' => null], ['relatedType=' => '']]],
                ],
            ];
            $boundRelated = [
                'AND' => [
                    ['relatedType=' => $entityType],
                    ['relatedId:' => Attribute::ID],
                ],
            ];

            $andParts[] = ['OR' => [$unboundParent, $boundParent]];
            $andParts[] = ['OR' => [$unboundRelated, $boundRelated]];

            if (!$user->isEffectiveAdmin() || $user->isPortal()) {
                $andParts[] = [
                    'OR' => [
                        $boundParent,
                        $boundRelated,
                        ['createdById=' => $user->getId()],
                    ],
                ];
            } else {
                $andParts[] = [
                    'OR' => array_merge(
                        [$boundParent, $boundRelated],
                        $this->buildEffectiveAdminOrphanCreatorBranches($user),
                    ),
                ];
            }
        } elseif ($relationType === RelationType::MANY_MANY) {
            // MANY_MANY Attachment joins are evaluated inside an uncorrelated Attachment subquery:
            // reject cross-entity, soft-deleted, unreadable same-entity, and half-bound
            // parent/related links, and enforce creator ownership on unbound orphans.
            $allowedOwner = $this->getAllowedIdSubQuery($entityType, $user, Attribute::ID);
            $ownerIdConstraint = match (true) {
                $allowedOwner instanceof Select => $allowedOwner,
                $allowedOwner === null => SelectBuilder::create()
                    ->from($entityType)
                    ->select([Attribute::ID])
                    ->build(),
                default => false,
            };

            $unboundParent = [
                'AND' => [
                    ['OR' => [['parentId=' => null], ['parentId=' => '']]],
                    ['OR' => [['parentType=' => null], ['parentType=' => '']]],
                ],
            ];
            $unboundRelated = [
                'AND' => [
                    ['OR' => [['relatedId=' => null], ['relatedId=' => '']]],
                    ['OR' => [['relatedType=' => null], ['relatedType=' => '']]],
                ],
            ];

            if ($ownerIdConstraint === false) {
                // User has no read access to `$entityType`: bound attachments cannot match;
                // only unbound orphans that pass creator ownership below may match.
                $andParts[] = $unboundParent;
                $andParts[] = $unboundRelated;

                if (!$user->isEffectiveAdmin() || $user->isPortal()) {
                    $andParts[] = ['createdById=' => $user->getId()];
                } else {
                    $andParts[] = [
                        'OR' => $this->buildEffectiveAdminOrphanCreatorBranches($user),
                    ];
                }
            } else {
                $boundParentParts = [
                    ['parentType=' => $entityType],
                    ['parentId=s' => $ownerIdConstraint],
                ];
                $boundRelatedParts = [
                    ['relatedType=' => $entityType],
                    ['relatedId=s' => $ownerIdConstraint],
                ];

                if ($hasForbiddenAttachmentMultiple) {
                    $boundParentParts[] = ['field!=' => null];
                    $boundParentParts[] = ['field!=' => ''];
                    $boundRelatedParts[] = ['field!=' => null];
                    $boundRelatedParts[] = ['field!=' => ''];
                }

                $boundParent = ['AND' => $boundParentParts];
                $boundRelated = ['AND' => $boundRelatedParts];

                $andParts[] = ['OR' => [$unboundParent, $boundParent]];
                $andParts[] = ['OR' => [$unboundRelated, $boundRelated]];

                if (!$user->isEffectiveAdmin() || $user->isPortal()) {
                    $andParts[] = [
                        'OR' => [
                            $boundParent,
                            $boundRelated,
                            ['createdById=' => $user->getId()],
                        ],
                    ];
                } else {
                    $andParts[] = [
                        'OR' => array_merge(
                            [$boundParent, $boundRelated],
                            $this->buildEffectiveAdminOrphanCreatorBranches($user),
                        ),
                    ];
                }
            }
        }

        if ($andParts === []) {
            return null;
        }

        return $andParts;
    }

    /**
     * Builds orphan-attachment creator branches for effective admins (non-portal),
     * matching `Attachment\AccessChecker::checkEntityRead()`: allows unset creator,
     * self-created, `system` creator, or an existing readable creator.
     *
     * @return list<array<string|int, mixed>>
     */
    private function buildEffectiveAdminOrphanCreatorBranches(User $user): array
    {
        $branches = [
            ['createdById=' => null],
            ['createdById=' => ''],
            ['createdById=' => $user->getId()],
        ];

        if ($user->isSuperAdmin()) {
            $branches[] = [
                'createdById=s' => SelectBuilder::create()
                    ->from(User::ENTITY_TYPE)
                    ->select([Attribute::ID])
                    ->build(),
            ];

            return $branches;
        }

        $allowedCreator = $this->getAllowedIdSubQuery(User::ENTITY_TYPE, $user, Attribute::ID, true);

        if ($allowedCreator instanceof Select) {
            $branches[] = ['createdById=s' => $allowedCreator];
        } elseif ($allowedCreator === null) {
            $branches[] = [
                'createdById=s' => SelectBuilder::create()
                    ->from(User::ENTITY_TYPE)
                    ->select([Attribute::ID])
                    ->build(),
            ];
        } else {
            $branches[] = [
                'createdById=s' => SelectBuilder::create()
                    ->from(User::ENTITY_TYPE)
                    ->select([Attribute::ID])
                    ->where(['type' => User::TYPE_SYSTEM])
                    ->build(),
            ];
        }

        return $branches;
    }

    private function createVerifiedUserAcl(User $user): ?Acl
    {
        try {
            $aclManager = $this->userAclManagerProvider->get($user);
        } catch (NotAvailable) {
            return null;
        }

        if ($user->isPortal() && !$aclManager instanceof PortalAclManager) {
            return null;
        }

        $acl = $aclManager->createUserAcl($user);

        if ($user->isPortal() && !$acl instanceof PortalAcl) {
            return null;
        }

        return $acl;
    }

    private function computeAllowedIdSubQuery(
        string $foreignEntityType,
        User $user,
        string $selectAttribute,
        bool $includeSystemUser,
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

        // Narrowly preserve `type = system` only when internal users have User READ=all or when
        // explicitly requested (Note.users isLinked/isNotLinked in Stream), so low-privilege
        // `User read=own`/`team` users cannot probe `createdBy.*` / `modifiedBy.*` on `system`.
        if (
            $foreignEntityType === User::ENTITY_TYPE &&
            !$user->isPortal() &&
            ($includeSystemUser || $readLevel === Table::LEVEL_ALL)
        ) {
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
