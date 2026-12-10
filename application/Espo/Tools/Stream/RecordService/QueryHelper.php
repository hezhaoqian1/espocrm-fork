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

namespace Espo\Tools\Stream\RecordService;

use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Di;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\Item\Type;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Config;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Where\OrGroup;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryComposer\Util as QueryComposerUtil;
use InvalidArgumentException;

class QueryHelper implements Di\AclAware, Di\ConfigAware, Di\UserAware
{
    use Di\AclSetter;

    private ?Config $config = null;
    private ?User $currentUser = null;

    public function __construct(
        private EntityManager $entityManager,
        private SelectBuilderFactory $selectBuilderFactory,
        private AclManager $aclManager,
        private Helper $helper,
        private Scanner $scanner,
    ) {}

    public function setConfig(Config $config): void
    {
        $this->config = $config;
    }

    public function setUser(User $user): void
    {
        $this->currentUser = $user;
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    public function buildBaseQueryBuilder(SearchParams $searchParams): SelectBuilder
    {
        $builder = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from(Note::ENTITY_TYPE);

        $where = $searchParams->getWhere();
        $textFilter = $searchParams->getTextFilter();

        $this->checkWhere($where);

        if (
            $where ||
            ($textFilter !== null && $textFilter !== '') ||
            $searchParams->getPrimaryFilter() ||
            $searchParams->getBoolFilterList() !== []
        ) {
            $builder = $this->selectBuilderFactory
                ->create()
                ->from(Note::ENTITY_TYPE)
                ->withComplexExpressionsForbidden()
                ->withWherePermissionCheck()
                ->withSearchParams(
                    $searchParams
                        ->withOffset(null)
                        ->withMaxSize(null)
                )
                ->buildQueryBuilder()
                ->order([]);
        }

        if (
            !$this->canReadEmailBody() &&
            (
                ($textFilter !== null && $textFilter !== '') ||
                ($where && $this->whereReferencesAnyAttribute($where, [Note::FIELD_POST]))
            )
        ) {
            $builder->where([
                Note::FIELD_TYPE . '!=' => [
                    Note::TYPE_EMAIL_RECEIVED,
                    Note::TYPE_EMAIL_SENT,
                ],
            ]);
        }

        if ($where) {
            $createdByAttrs = $this->collectMatchingAttributes(
                $where,
                ['createdBy', 'createdById', 'createdByName', 'createdByGender'],
                ['createdBy.'],
            );

            if ($createdByAttrs !== []) {
                $this->checkUserLinkWhereFieldAccess($createdByAttrs, 'createdBy');
                $this->checkUserFromTeamsWhereAccess($where, 'createdBy');

                if (!$this->canReadEmailFrom() || !$this->canReadAllUsers()) {
                    $builder->where([
                        Note::FIELD_TYPE . '!=' => Note::TYPE_EMAIL_SENT,
                    ]);
                }

                $this->applyUserColumnAclConstraint($builder, 'createdById');
            }

            $modifiedByAttrs = $this->collectMatchingAttributes(
                $where,
                ['modifiedBy', 'modifiedById', 'modifiedByName'],
                ['modifiedBy.'],
            );

            if ($modifiedByAttrs !== []) {
                $this->checkUserLinkWhereFieldAccess($modifiedByAttrs, 'modifiedBy');
                $this->checkUserFromTeamsWhereAccess($where, 'modifiedBy');
                $this->applyUserColumnAclConstraint($builder, 'modifiedById');
            }

            $usersAttrs = $this->collectMatchingAttributes(
                $where,
                ['users', 'usersIds', 'usersNames'],
                ['users.'],
            );

            if ($usersAttrs !== []) {
                $this->checkUserLinkWhereFieldAccess($usersAttrs, 'users');
                $this->checkUserFromTeamsWhereAccess($where, 'users');
                $this->applyLinkTableAclGuard(
                    $builder,
                    'NoteUser',
                    'nuAcl',
                    'userId',
                    User::ENTITY_TYPE,
                    $this->requiresLinkTableAclGuard(
                        $where,
                        'users',
                        ['users', 'usersIds', 'usersNames'],
                        ['users.'],
                    ),
                );
            }

            $teamsAttrs = $this->collectMatchingAttributes(
                $where,
                ['teams', 'teamsIds', 'teamsNames'],
                ['teams.'],
            );

            if ($teamsAttrs !== []) {
                $this->checkGenericLinkWhereFieldAccess($teamsAttrs, 'teams', Team::ENTITY_TYPE);
                $this->applyLinkTableAclGuard(
                    $builder,
                    'NoteTeam',
                    'ntAcl',
                    'teamId',
                    Team::ENTITY_TYPE,
                    $this->requiresLinkTableAclGuard(
                        $where,
                        'teams',
                        ['teams', 'teamsIds', 'teamsNames'],
                        ['teams.'],
                    ),
                );
            }

            $portalsAttrs = $this->collectMatchingAttributes(
                $where,
                ['portals', 'portalsIds', 'portalsNames'],
                ['portals.'],
            );

            if ($portalsAttrs !== []) {
                $this->checkGenericLinkWhereFieldAccess($portalsAttrs, 'portals', Portal::ENTITY_TYPE);
                $this->applyLinkTableAclGuard(
                    $builder,
                    'NotePortal',
                    'npAcl',
                    'portalId',
                    Portal::ENTITY_TYPE,
                    $this->requiresLinkTableAclGuard(
                        $where,
                        'portals',
                        ['portals', 'portalsIds', 'portalsNames'],
                        ['portals.'],
                    ),
                );
            }
        }

        if (
            $where &&
            $this->whereReferencesAnyAttribute(
                $where,
                ['attachments', 'attachmentsIds', 'attachmentsNames', 'attachmentsTypes'],
                ['attachments.'],
            ) &&
            !$this->canReadEmailAttachments()
        ) {
            $builder->where([
                Note::FIELD_TYPE . '!=' => [
                    Note::TYPE_EMAIL_RECEIVED,
                    Note::TYPE_EMAIL_SENT,
                ],
            ]);
        }

        return $builder;
    }

    /**
     * @return string[]
     */
    public function getUserQuerySelect(): array
    {
        return [
            'id',
            'number',
            'type',
            'post',
            'data',
            'parentType',
            'parentId',
            'relatedType',
            'relatedId',
            'targetType',
            Field::CREATED_AT,
            'createdById',
            'createdByName',
            'isGlobal',
            'isInternal',
            'createdByGender',
        ];
    }

    public function buildPostedToUserQuery(User $user, SelectBuilder $baseBuilder): Select
    {
        return (clone $baseBuilder)
            ->where([
                'type' => Note::TYPE_POST,
                'targetType' => Note::TARGET_USERS,
                'parentId' => null,
                'createdById!=' => $user->getId(),
                'isGlobal' => false,
            ])
            ->where(
                Cond::in(
                    Expr::column('id'),
                    SelectBuilder::create()
                        ->select('noteId')
                        ->from('NoteUser')
                        ->where(['userId' => $user->getId()])
                        ->build()
                )
            )
            ->build();
    }

    public function buildPostedToPortalQuery(User $user, SelectBuilder $baseBuilder): ?Select
    {
        if (!$user->isPortal()) {
            if ($this->aclManager->getPermissionLevel($user, Permission::PORTAL) !== Table::LEVEL_YES) {
                return null;
            }

            return (clone $baseBuilder)
                ->where([
                    'parentId' => null,
                    'type' => Note::TYPE_POST,
                    'targetType' => Note::TARGET_PORTALS,
                    'createdById!=' => $user->getId(),
                    'isGlobal' => false,
                ])
                ->build();
        }

        $portalIdList = $user->getPortals()->getIdList();

        if ($portalIdList === []) {
            return null;
        }

        return (clone $baseBuilder)
            ->where([
                'parentId' => null,
                'type' => Note::TYPE_POST,
                'targetType' => Note::TARGET_PORTALS,
                'createdById!=' => $user->getId(),
                'isGlobal' => false,
            ])
            ->where(
                Cond::in(
                    Expr::column('id'),
                    SelectBuilder::create()
                        ->select('noteId')
                        ->from('NotePortal')
                        ->where(['portalId' => $portalIdList])
                        ->build()
                )
            )
            ->build();
    }

    public function buildPostedToTeamsQuery(User $user, SelectBuilder $baseBuilder): ?Select
    {
        if ($user->getTeamIdList() === []) {
            return null;
        }

        return (clone $baseBuilder)
            ->where([
                'parentId' => null,
                'type' => Note::TYPE_POST,
                'targetType' => Note::TARGET_TEAMS,
                'createdById!=' => $user->getId(),
                'isGlobal' => false,
            ])
            ->where(
                Cond::in(
                    Expr::column('id'),
                    SelectBuilder::create()
                        ->select('noteId')
                        ->from('NoteTeam')
                        ->where(['teamId' => $user->getTeamIdList()])
                        ->build()
                )
            )
            ->build();
    }

    public function buildPostedByUserQuery(User $user, SelectBuilder $baseBuilder): Select
    {
        return (clone $baseBuilder)
            ->where([
                'parentId' => null,
                'type' => Note::TYPE_POST,
                'createdById' => $user->getId(),
            ])
            ->build();
    }

    public function buildPostedToGlobalQuery(User $user, SelectBuilder $baseBuilder): ?Select
    {
        if ($user->isPortal() || $user->isApi()) {
            return null;
        }

        return (clone $baseBuilder)
            ->where([
                'type' => Note::TYPE_POST,
                'targetType' => Note::TARGET_ALL,
                'parentId' => null,
                'createdById!=' => $user->getId(),
                'isGlobal' => true,
            ])
            ->build();
    }

    /**
     * Split into tree queries for all, team and own.
     * Note that only notes with 'related' and 'superParent' are subject
     * to access control. Notes with only 'parent' don't have teams and
     * users set.
     *
     * @param Select[] $queryList
     * @param bool $super True for 'superParent'.
     */
    public function buildAccessQueries(
        User $user,
        SelectBuilder $baseBuilder,
        array &$queryList,
        bool $super = false,
    ): void {

        $onlyTeamEntityTypeList = $this->helper->getOnlyTeamEntityTypeList($user);
        $onlyOwnEntityTypeList = $this->helper->getOnlyOwnEntityTypeList($user);
        $onlyTeamParentEntityTypeList = $super ? $this->helper->getOnlyTeamEntityTypeList($user, true) : [];
        $onlyOwnParentEntityTypeList = $super ? $this->helper->getOnlyOwnEntityTypeList($user, true) : [];

        $restrictedRelatedList = array_values(array_unique(array_merge(
            $onlyTeamEntityTypeList,
            $onlyOwnEntityTypeList,
        )));

        $restrictedParentList = array_values(array_unique(array_merge(
            $onlyTeamParentEntityTypeList,
            $onlyOwnParentEntityTypeList,
        )));

        $allBuilder = clone $baseBuilder;

        $allRelatedBranch = [
            'relatedId!=' => null,
        ];

        if ($restrictedRelatedList !== []) {
            $allRelatedBranch['relatedType!='] = $restrictedRelatedList;
        }

        if ($super && $restrictedParentList !== []) {
            $allRelatedBranch['parentType!='] = $restrictedParentList;
        }

        $allNoRelatedBranch = [
            'relatedId=' => null,
        ];

        if ($super && $restrictedParentList !== []) {
            $allNoRelatedBranch['parentType!='] = $restrictedParentList;
        }

        $allBuilder->where([
            'OR' => [
                $allRelatedBranch,
                $allNoRelatedBranch,
            ],
        ]);

        $queryList[] = $allBuilder->build();

        if ($onlyTeamEntityTypeList !== [] || ($super && $onlyTeamParentEntityTypeList !== [])) {
            $teamBuilder = clone $baseBuilder;

            $orWhere = [];

            if ($onlyTeamEntityTypeList !== []) {
                $teamRelated = [
                    'relatedId!=' => null,
                    'relatedType=' => $onlyTeamEntityTypeList,
                ];

                if ($super && $restrictedParentList !== []) {
                    $teamRelated['parentType!='] = $restrictedParentList;
                }

                $orWhere[] = $teamRelated;
            }

            if ($super && $onlyTeamParentEntityTypeList !== []) {
                $orWhere[] = [
                    'relatedId=' => null,
                    'parentType=' => $onlyTeamParentEntityTypeList,
                ];
            }

            $teamBuilder
                ->where(['OR' => $orWhere])
                ->where(
                    // Separate sub-queries perform faster that a single with two LEFT JOINs inside.
                    OrGroup::create(
                        Cond::in(
                            Expr::column(Attribute::ID),
                            SelectBuilder::create()
                                ->from('NoteTeam')
                                ->select('noteId')
                                ->where(['teamId' => $user->getTeamIdList()])
                                ->build()
                        ),
                        Cond::in(
                            Expr::column(Attribute::ID),
                            SelectBuilder::create()
                                ->from('NoteUser')
                                ->select('noteId')
                                ->where(['userId' => $user->getId()])
                                ->build()
                        ),
                    )
                );

            $queryList[] = $teamBuilder->build();
        }

        if ($onlyOwnEntityTypeList !== [] || ($super && $onlyOwnParentEntityTypeList !== [])) {
            $ownBuilder = clone $baseBuilder;

            $orWhere = [];

            if ($onlyOwnEntityTypeList !== []) {
                $ownRelated = [
                    'relatedId!=' => null,
                    'relatedType=' => $onlyOwnEntityTypeList,
                ];

                if ($super && $restrictedParentList !== []) {
                    $ownRelated['parentType!='] = $restrictedParentList;
                }

                $orWhere[] = $ownRelated;
            }

            if ($super && $onlyOwnParentEntityTypeList !== []) {
                $orWhere[] = [
                    'relatedId=' => null,
                    'parentType=' => $onlyOwnParentEntityTypeList,
                ];
            }

            $ownBuilder
                ->where(['OR' => $orWhere])
                ->where(
                    Cond::in(
                        Expr::column(Attribute::ID),
                        SelectBuilder::create()
                            ->from('NoteUser')
                            ->select('noteId')
                            ->where(['userId' => $user->getId()])
                            ->build()
                    )
                );

            $queryList[] = $ownBuilder->build();
        }
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function checkWhere(?Item $where): void
    {
        if (!$where) {
            return;
        }

        if (
            $this->whereReferencesAnyAttribute($where, [Note::FIELD_DATA]) ||
            $this->scanner->hasAttribute($where, Note::FIELD_DATA)
        ) {
            throw new Forbidden("Not allowed 'data' attribute in where.");
        }
    }

    private function canReadEmailBody(): bool
    {
        if (!$this->acl) {
            return false;
        }

        try {
            if (!$this->acl->checkScope(Email::ENTITY_TYPE, Table::ACTION_READ)) {
                return false;
            }
        } catch (AclNotImplemented) {
            return false;
        }

        if ($this->acl->getLevel(Email::ENTITY_TYPE, Table::ACTION_READ) !== Table::LEVEL_ALL) {
            return false;
        }

        $forbiddenFields = $this->acl->getScopeForbiddenFieldList(Email::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList(Email::ENTITY_TYPE, Table::ACTION_READ);

        foreach (['body', 'bodyPlain'] as $field) {
            if (
                !$this->acl->checkField(Email::ENTITY_TYPE, $field, Table::ACTION_READ) ||
                in_array($field, $forbiddenFields, true) ||
                in_array($field, $forbiddenAttrs, true)
            ) {
                return false;
            }
        }

        return true;
    }

    private function canReadEmailFrom(): bool
    {
        if (!$this->acl) {
            return false;
        }

        try {
            if (!$this->acl->checkScope(Email::ENTITY_TYPE, Table::ACTION_READ)) {
                return false;
            }
        } catch (AclNotImplemented) {
            return false;
        }

        if ($this->acl->getLevel(Email::ENTITY_TYPE, Table::ACTION_READ) !== Table::LEVEL_ALL) {
            return false;
        }

        $forbiddenFields = $this->acl->getScopeForbiddenFieldList(Email::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList(Email::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenLinks = $this->acl->getScopeForbiddenLinkList(Email::ENTITY_TYPE, Table::ACTION_READ);

        if (in_array('fromEmailAddress', $forbiddenLinks, true)) {
            return false;
        }

        foreach ([
            'from',
            'fromString',
            'fromName',
            'fromAddress',
            'fromEmailAddress',
            'fromEmailAddressId',
            'fromEmailAddressName',
        ] as $field) {
            if (
                in_array($field, $forbiddenFields, true) ||
                in_array($field, $forbiddenAttrs, true)
            ) {
                return false;
            }
        }

        return $this->acl->checkField(Email::ENTITY_TYPE, 'from', Table::ACTION_READ);
    }

    private function canReadScope(string $scope): bool
    {
        if (!$this->acl) {
            return false;
        }

        try {
            return $this->acl->checkScope($scope, Table::ACTION_READ);
        } catch (AclNotImplemented) {
            return false;
        }
    }

    private function canReadUserScope(): bool
    {
        return $this->canReadScope(User::ENTITY_TYPE);
    }

    private function isCurrentUserSuperAdmin(): bool
    {
        return $this->currentUser !== null && $this->currentUser->isSuperAdmin();
    }

    private function applyUserColumnAclConstraint(SelectBuilder $builder, string $column): void
    {
        if ($this->isCurrentUserSuperAdmin()) {
            return;
        }

        $systemUsersQuery = SelectBuilder::create()
            ->from(User::ENTITY_TYPE)
            ->select([Attribute::ID])
            ->where(['type' => User::TYPE_SYSTEM])
            ->build();

        $orItems = [
            Expr::isNull(Expr::column($column)),
            Cond::in(Expr::column($column), $systemUsersQuery),
        ];

        $systemUserId = $this->config?->get('systemUserId');

        if (is_string($systemUserId) && $systemUserId !== '') {
            $orItems[] = Cond::equal(Expr::column($column), Expr::value($systemUserId));
        }

        if ($this->canReadUserScope()) {
            $readableUsersQuery = $this->selectBuilderFactory
                ->create()
                ->from(User::ENTITY_TYPE)
                ->withAccessControlFilter()
                ->buildQueryBuilder()
                ->select([Attribute::ID])
                ->build();

            array_unshift($orItems, Cond::in(Expr::column($column), $readableUsersQuery));
        }

        $builder->where(OrGroup::create(...$orItems));
    }

    private function applyLinkTableAclGuard(
        SelectBuilder $builder,
        string $joinEntityType,
        string $joinAlias,
        string $foreignIdColumn,
        string $targetEntityType,
        bool $requireUnreadableRowsGuard = true,
    ): void {
        if ($targetEntityType === User::ENTITY_TYPE && $this->isCurrentUserSuperAdmin()) {
            return;
        }

        if (!$this->canReadScope($targetEntityType)) {
            $builder->where(Cond::equal(Expr::value(1), Expr::value(0)));

            return;
        }

        if (!$requireUnreadableRowsGuard) {
            return;
        }

        if (
            $targetEntityType !== User::ENTITY_TYPE &&
            $this->acl &&
            $this->acl->getLevel($targetEntityType, Table::ACTION_READ) === Table::LEVEL_ALL
        ) {
            return;
        }

        $readableTargetQuery = $this->selectBuilderFactory
            ->create()
            ->from($targetEntityType)
            ->withAccessControlFilter()
            ->buildQueryBuilder()
            ->select([Attribute::ID])
            ->build();

        $unreadableLinkBuilder = SelectBuilder::create()
            ->from($joinEntityType, $joinAlias)
            ->select($joinAlias . '.' . Attribute::ID)
            ->where(
                Cond::equal(
                    Expr::column($joinAlias . '.noteId'),
                    Expr::column('note.' . Attribute::ID)
                )
            )
            ->where(Expr::isNotNull(Expr::column($joinAlias . '.' . $foreignIdColumn)))
            ->where(
                Cond::notIn(
                    Expr::column($joinAlias . '.' . $foreignIdColumn),
                    $readableTargetQuery
                )
            );

        if ($targetEntityType === User::ENTITY_TYPE) {
            $systemUsersQuery = SelectBuilder::create()
                ->from(User::ENTITY_TYPE)
                ->select([Attribute::ID])
                ->where(['type' => User::TYPE_SYSTEM])
                ->build();

            $unreadableLinkBuilder->where(
                Cond::notIn(
                    Expr::column($joinAlias . '.' . $foreignIdColumn),
                    $systemUsersQuery
                )
            );

            $systemUserId = $this->config?->get('systemUserId');

            if (is_string($systemUserId) && $systemUserId !== '') {
                $unreadableLinkBuilder->where(
                    Cond::notEqual(
                        Expr::column($joinAlias . '.' . $foreignIdColumn),
                        Expr::value($systemUserId)
                    )
                );
            }
        }

        $builder->where(Cond::not(Cond::exists($unreadableLinkBuilder->build())));
    }

    /**
     * @param string[] $targets
     * @param string[] $prefixes
     * @throws BadRequest
     */
    private function requiresLinkTableAclGuard(
        Item $item,
        string $linkPrefix,
        array $targets,
        array $prefixes,
        bool $insideNegatedOrSubquery = false,
    ): bool {
        $type = $item->getType();

        if (in_array($type, [Type::AND, Type::OR], true)) {
            $value = $item->getValue();

            if (!is_array($value)) {
                throw new BadRequest("Malformed 'where' clause.");
            }

            foreach ($value as $subRaw) {
                $subItem = $this->normalizeSubWhereItem($subRaw);

                if (
                    $this->requiresLinkTableAclGuard(
                        $subItem,
                        $linkPrefix,
                        $targets,
                        $prefixes,
                        $insideNegatedOrSubquery,
                    )
                ) {
                    return true;
                }
            }

            return false;
        }

        if (in_array($type, [Type::NOT, Type::SUBQUERY_IN, Type::SUBQUERY_NOT_IN], true)) {
            foreach ($this->extractNestedWhereItems($item->getValue()) as $subItem) {
                if (
                    $this->requiresLinkTableAclGuard(
                        $subItem,
                        $linkPrefix,
                        $targets,
                        $prefixes,
                        true,
                    )
                ) {
                    return true;
                }
            }

            return false;
        }

        $matched = [];
        $this->collectMatchingAttributesRecursive($item, $targets, $prefixes, $matched);

        if ($matched === []) {
            return false;
        }

        if ($insideNegatedOrSubquery) {
            return true;
        }

        if (
            !in_array(
                $type,
                [Type::IS_LINKED_WITH, Type::IS_NOT_LINKED_WITH, Type::IS_LINKED_WITH_ALL],
                true
            )
        ) {
            return true;
        }

        $attribute = $item->getAttribute();

        if ($attribute === null) {
            return true;
        }

        $normalized = preg_replace('/^note\./i', '', trim($attribute));

        if ($normalized !== $linkPrefix) {
            return true;
        }

        return !$this->hasExplicitNonEmptyStringIds($item->getValue());
    }

    private function hasExplicitNonEmptyStringIds(mixed $value): bool
    {
        if (is_string($value)) {
            return $value !== '';
        }

        if (!is_array($value) || $value === []) {
            return false;
        }

        foreach ($value as $id) {
            if (!is_string($id) || $id === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function checkUserFromTeamsWhereAccess(Item $item, string $linkPrefix): void
    {
        if (!$this->acl) {
            return;
        }

        $type = $item->getType();

        if (in_array($type, [Type::AND, Type::OR], true)) {
            $value = $item->getValue();

            if (!is_array($value)) {
                throw new BadRequest("Malformed 'where' clause.");
            }

            foreach ($value as $subRaw) {
                $this->checkUserFromTeamsWhereAccess($this->normalizeSubWhereItem($subRaw), $linkPrefix);
            }

            return;
        }

        if (in_array($type, [Type::NOT, Type::SUBQUERY_IN, Type::SUBQUERY_NOT_IN], true)) {
            foreach ($this->extractNestedWhereItems($item->getValue()) as $subItem) {
                $this->checkUserFromTeamsWhereAccess($subItem, $linkPrefix);
            }

            return;
        }

        if ($type !== 'isUserFromTeams') {
            return;
        }

        $attribute = $item->getAttribute();

        if ($attribute === null) {
            return;
        }

        $normalized = preg_replace('/^note\./i', '', trim($attribute));

        if ($normalized !== $linkPrefix) {
            return;
        }

        $userForbiddenFields = $this->acl->getScopeForbiddenFieldList(User::ENTITY_TYPE, Table::ACTION_READ);
        $userForbiddenAttrs = $this->acl->getScopeForbiddenAttributeList(User::ENTITY_TYPE, Table::ACTION_READ);
        $userForbiddenLinks = $this->acl->getScopeForbiddenLinkList(User::ENTITY_TYPE, Table::ACTION_READ);
        $teamForbiddenLinks = $this->acl->getScopeForbiddenLinkList(Team::ENTITY_TYPE, Table::ACTION_READ);

        if (
            !$this->canReadUserScope() ||
            !$this->canReadScope(Team::ENTITY_TYPE) ||
            in_array('teams', $userForbiddenFields, true) ||
            in_array('teams', $userForbiddenAttrs, true) ||
            in_array('teams', $userForbiddenLinks, true) ||
            in_array('users', $teamForbiddenLinks, true) ||
            !$this->acl->checkField(User::ENTITY_TYPE, 'teams', Table::ACTION_READ)
        ) {
            throw new Forbidden("Forbidden link '$linkPrefix' in where.");
        }
    }

    /**
     * @throws BadRequest
     */
    private function normalizeSubWhereItem(mixed $subRaw): Item
    {
        if ($subRaw instanceof Item) {
            return $subRaw;
        }

        if (is_array($subRaw)) {
            try {
                return Item::fromRaw($subRaw);
            } catch (InvalidArgumentException) {
                throw new BadRequest("Malformed 'where' clause.");
            }
        }

        throw new BadRequest("Malformed 'where' clause.");
    }

    /**
     * @return Item[]
     * @throws BadRequest
     */
    private function extractNestedWhereItems(mixed $value): array
    {
        if ($value instanceof Item) {
            return [$value];
        }

        if (!is_array($value)) {
            throw new BadRequest("Malformed 'where' clause.");
        }

        if (isset($value['type']) && is_string($value['type'])) {
            return [$this->normalizeSubWhereItem($value)];
        }

        $items = [];

        foreach ($value as $subRaw) {
            $items[] = $this->normalizeSubWhereItem($subRaw);
        }

        return $items;
    }

    private function canReadUserName(): bool
    {
        if (!$this->acl || !$this->canReadUserScope()) {
            return false;
        }

        $forbiddenFields = $this->acl->getScopeForbiddenFieldList(User::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList(User::ENTITY_TYPE, Table::ACTION_READ);

        $requiredFields = ['name', 'firstName', 'lastName'];
        $personNameFormat = $this->config?->get('personNameFormat');

        if (!in_array($personNameFormat, ['firstLast', 'lastFirst'], true)) {
            $requiredFields[] = 'middleName';
        }

        foreach ($requiredFields as $field) {
            if (
                in_array($field, $forbiddenFields, true) ||
                in_array($field, $forbiddenAttrs, true) ||
                !$this->acl->checkField(User::ENTITY_TYPE, $field, Table::ACTION_READ)
            ) {
                return false;
            }
        }

        return true;
    }

    private function canReadUserGender(): bool
    {
        if (!$this->acl || !$this->canReadUserScope()) {
            return false;
        }

        $forbiddenFields = $this->acl->getScopeForbiddenFieldList(User::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList(User::ENTITY_TYPE, Table::ACTION_READ);

        if (
            in_array('gender', $forbiddenFields, true) ||
            in_array('gender', $forbiddenAttrs, true)
        ) {
            return false;
        }

        return $this->acl->checkField(User::ENTITY_TYPE, 'gender', Table::ACTION_READ);
    }

    /**
     * @param string[] $attributes
     * @throws Forbidden
     */
    private function checkUserLinkWhereFieldAccess(array $attributes, string $linkPrefix): void
    {
        if (!$this->acl) {
            return;
        }

        $forbiddenFields = $this->acl->getScopeForbiddenFieldList(User::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList(User::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenLinks = $this->acl->getScopeForbiddenLinkList(User::ENTITY_TYPE, Table::ACTION_READ);

        $dotPrefix = $linkPrefix . '.';
        $idAttr = $linkPrefix === 'users' ? 'usersIds' : $linkPrefix . 'Id';
        $nameAttr = $linkPrefix === 'users' ? 'usersNames' : $linkPrefix . 'Name';

        foreach ($attributes as $attr) {
            if ($attr === $linkPrefix || $attr === $idAttr) {
                continue;
            }

            if ($attr === 'createdByGender' || $attr === $dotPrefix . 'gender') {
                if (!$this->canReadUserGender()) {
                    throw new Forbidden("Forbidden attribute '$attr' in where.");
                }

                continue;
            }

            if ($attr === $nameAttr) {
                if (!$this->canReadUserName()) {
                    throw new Forbidden("Forbidden attribute '$attr' in where.");
                }

                continue;
            }

            if (!str_starts_with($attr, $dotPrefix)) {
                continue;
            }

            $subAttr = substr($attr, strlen($dotPrefix));

            if ($subAttr === '' || $subAttr === Attribute::ID) {
                continue;
            }

            if (!$this->canReadUserScope()) {
                throw new Forbidden("Forbidden attribute '$attr' in where.");
            }

            $firstSegment = str_contains($subAttr, '.') ? explode('.', $subAttr, 2)[0] : $subAttr;

            if ($firstSegment === Field::NAME) {
                if (!$this->canReadUserName()) {
                    throw new Forbidden("Forbidden attribute '$attr' in where.");
                }

                continue;
            }

            if ($firstSegment === 'gender') {
                if (!$this->canReadUserGender()) {
                    throw new Forbidden("Forbidden attribute '$attr' in where.");
                }

                continue;
            }

            if (in_array($firstSegment, ['emailAddress', 'emailAddressData', 'emailAddresses'], true)) {
                if (
                    in_array('emailAddresses', $forbiddenLinks, true) ||
                    in_array('emailAddress', $forbiddenFields, true) ||
                    in_array('emailAddress', $forbiddenAttrs, true) ||
                    in_array('emailAddressData', $forbiddenFields, true) ||
                    in_array('emailAddressData', $forbiddenAttrs, true) ||
                    in_array('emailAddresses', $forbiddenFields, true) ||
                    in_array('emailAddresses', $forbiddenAttrs, true) ||
                    !$this->acl->checkField(User::ENTITY_TYPE, 'emailAddress', Table::ACTION_READ)
                ) {
                    throw new Forbidden("Forbidden attribute '$attr' in where.");
                }

                continue;
            }

            if (in_array($firstSegment, ['phoneNumber', 'phoneNumberData', 'phoneNumbers'], true)) {
                if (
                    in_array('phoneNumbers', $forbiddenLinks, true) ||
                    in_array('phoneNumber', $forbiddenFields, true) ||
                    in_array('phoneNumber', $forbiddenAttrs, true) ||
                    in_array('phoneNumberData', $forbiddenFields, true) ||
                    in_array('phoneNumberData', $forbiddenAttrs, true) ||
                    in_array('phoneNumbers', $forbiddenFields, true) ||
                    in_array('phoneNumbers', $forbiddenAttrs, true) ||
                    !$this->acl->checkField(User::ENTITY_TYPE, 'phoneNumber', Table::ACTION_READ)
                ) {
                    throw new Forbidden("Forbidden attribute '$attr' in where.");
                }

                continue;
            }

            if (
                in_array($firstSegment, $forbiddenFields, true) ||
                in_array($firstSegment, $forbiddenAttrs, true) ||
                in_array($firstSegment, $forbiddenLinks, true) ||
                !$this->acl->checkField(User::ENTITY_TYPE, $firstSegment, Table::ACTION_READ)
            ) {
                throw new Forbidden("Forbidden attribute '$attr' in where.");
            }
        }
    }

    /**
     * @param string[] $attributes
     * @throws Forbidden
     */
    private function checkGenericLinkWhereFieldAccess(
        array $attributes,
        string $linkPrefix,
        string $targetEntityType,
    ): void {
        if (!$this->acl) {
            return;
        }

        $forbiddenFields = $this->acl->getScopeForbiddenFieldList($targetEntityType, Table::ACTION_READ);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList($targetEntityType, Table::ACTION_READ);
        $forbiddenLinks = $this->acl->getScopeForbiddenLinkList($targetEntityType, Table::ACTION_READ);

        $dotPrefix = $linkPrefix . '.';
        $idsAttr = $linkPrefix . 'Ids';
        $namesAttr = $linkPrefix . 'Names';

        foreach ($attributes as $attr) {
            if ($attr === $linkPrefix || $attr === $idsAttr) {
                continue;
            }

            if ($attr === $namesAttr) {
                if (
                    !$this->canReadScope($targetEntityType) ||
                    in_array(Field::NAME, $forbiddenFields, true) ||
                    in_array(Field::NAME, $forbiddenAttrs, true) ||
                    !$this->acl->checkField($targetEntityType, Field::NAME, Table::ACTION_READ)
                ) {
                    throw new Forbidden("Forbidden attribute '$attr' in where.");
                }

                continue;
            }

            if (!str_starts_with($attr, $dotPrefix)) {
                continue;
            }

            $subAttr = substr($attr, strlen($dotPrefix));

            if ($subAttr === '' || $subAttr === Attribute::ID) {
                continue;
            }

            if (!$this->canReadScope($targetEntityType)) {
                throw new Forbidden("Forbidden attribute '$attr' in where.");
            }

            $firstSegment = str_contains($subAttr, '.') ? explode('.', $subAttr, 2)[0] : $subAttr;

            if (
                in_array($firstSegment, $forbiddenFields, true) ||
                in_array($firstSegment, $forbiddenAttrs, true) ||
                in_array($firstSegment, $forbiddenLinks, true) ||
                !$this->acl->checkField($targetEntityType, $firstSegment, Table::ACTION_READ)
            ) {
                throw new Forbidden("Forbidden attribute '$attr' in where.");
            }
        }
    }

    private function canReadAllUsers(): bool
    {
        if (!$this->acl || !$this->canReadUserScope()) {
            return false;
        }

        if ($this->acl->getLevel(User::ENTITY_TYPE, Table::ACTION_READ) !== Table::LEVEL_ALL) {
            return false;
        }

        $forbiddenFields = $this->acl->getScopeForbiddenFieldList(User::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList(User::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenLinks = $this->acl->getScopeForbiddenLinkList(User::ENTITY_TYPE, Table::ACTION_READ);

        if (in_array('emailAddresses', $forbiddenLinks, true)) {
            return false;
        }

        foreach (['name', 'firstName', 'middleName', 'lastName', 'userName', 'emailAddress', 'emailAddressData', 'emailAddresses'] as $field) {
            if (
                in_array($field, $forbiddenFields, true) ||
                in_array($field, $forbiddenAttrs, true)
            ) {
                return false;
            }
        }

        foreach (['name', 'firstName', 'middleName', 'lastName', 'userName', 'emailAddress'] as $field) {
            if (!$this->acl->checkField(User::ENTITY_TYPE, $field, Table::ACTION_READ)) {
                return false;
            }
        }

        return true;
    }

    private function canReadEmailAttachments(): bool
    {
        if (!$this->acl) {
            return false;
        }

        try {
            if (!$this->acl->checkScope(Email::ENTITY_TYPE, Table::ACTION_READ)) {
                return false;
            }
        } catch (AclNotImplemented) {
            return false;
        }

        if ($this->acl->getLevel(Email::ENTITY_TYPE, Table::ACTION_READ) !== Table::LEVEL_ALL) {
            return false;
        }

        $forbiddenFields = $this->acl->getScopeForbiddenFieldList(Email::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList(Email::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenLinks = $this->acl->getScopeForbiddenLinkList(Email::ENTITY_TYPE, Table::ACTION_READ);

        if (in_array('attachments', $forbiddenLinks, true)) {
            return false;
        }

        foreach (['attachments', 'attachmentsIds', 'attachmentsNames', 'attachmentsTypes'] as $field) {
            if (
                in_array($field, $forbiddenFields, true) ||
                in_array($field, $forbiddenAttrs, true)
            ) {
                return false;
            }
        }

        return $this->acl->checkField(Email::ENTITY_TYPE, 'attachments', Table::ACTION_READ);
    }

    /**
     * @param string[] $targets
     * @param string[] $prefixes
     * @throws BadRequest
     */
    private function whereReferencesAnyAttribute(Item $item, array $targets, array $prefixes = []): bool
    {
        return $this->collectMatchingAttributes($item, $targets, $prefixes) !== [];
    }

    /**
     * @param string[] $targets
     * @param string[] $prefixes
     * @return string[]
     * @throws BadRequest
     */
    private function collectMatchingAttributes(Item $item, array $targets, array $prefixes = []): array
    {
        $matched = [];
        $this->collectMatchingAttributesRecursive($item, $targets, $prefixes, $matched);

        return array_values(array_unique($matched));
    }

    /**
     * @param string[] $targets
     * @param string[] $prefixes
     * @param string[] $matched
     * @throws BadRequest
     */
    private function collectMatchingAttributesRecursive(
        Item $item,
        array $targets,
        array $prefixes,
        array &$matched,
    ): void {
        $type = $item->getType();

        if (in_array($type, [Type::AND, Type::OR], true)) {
            $value = $item->getValue();

            if (!is_array($value)) {
                throw new BadRequest("Malformed 'where' clause.");
            }

            foreach ($value as $subRaw) {
                if ($subRaw instanceof Item) {
                    $subItem = $subRaw;
                } elseif (is_array($subRaw)) {
                    try {
                        $subItem = Item::fromRaw($subRaw);
                    } catch (InvalidArgumentException) {
                        throw new BadRequest("Malformed 'where' clause.");
                    }
                } else {
                    throw new BadRequest("Malformed 'where' clause.");
                }

                $this->collectMatchingAttributesRecursive($subItem, $targets, $prefixes, $matched);
            }

            return;
        }

        if (in_array($type, [Type::NOT, Type::SUBQUERY_IN, Type::SUBQUERY_NOT_IN], true)) {
            $value = $item->getValue();

            if ($value instanceof Item) {
                $this->collectMatchingAttributesRecursive($value, $targets, $prefixes, $matched);

                return;
            }

            if (!is_array($value)) {
                throw new BadRequest("Malformed 'where' clause.");
            }

            if (isset($value['type']) && is_string($value['type'])) {
                try {
                    $subItem = Item::fromRaw($value);
                } catch (InvalidArgumentException) {
                    throw new BadRequest("Malformed 'where' clause.");
                }

                $this->collectMatchingAttributesRecursive($subItem, $targets, $prefixes, $matched);

                return;
            }

            foreach ($value as $subRaw) {
                if ($subRaw instanceof Item) {
                    $subItem = $subRaw;
                } elseif (is_array($subRaw)) {
                    try {
                        $subItem = Item::fromRaw($subRaw);
                    } catch (InvalidArgumentException) {
                        throw new BadRequest("Malformed 'where' clause.");
                    }
                } else {
                    throw new BadRequest("Malformed 'where' clause.");
                }

                $this->collectMatchingAttributesRecursive($subItem, $targets, $prefixes, $matched);
            }

            return;
        }

        $attribute = $item->getAttribute();

        if ($attribute === null || $attribute === '') {
            return;
        }

        if ($type === Type::EXPRESSION && str_ends_with($attribute, ':')) {
            $attribute = substr($attribute, 0, -1);
        }

        $candidates = [$attribute];

        foreach (QueryComposerUtil::getAllAttributesFromComplexExpression($attribute) as $exprAttr) {
            $candidates[] = $exprAttr;
        }

        foreach ($candidates as $candidate) {
            $normalized = preg_replace('/^note\./i', '', trim($candidate));

            if (!is_string($normalized)) {
                continue;
            }

            if (in_array($normalized, $targets, true)) {
                $matched[] = $normalized;

                continue;
            }

            foreach ($prefixes as $prefix) {
                if (str_starts_with($normalized, $prefix)) {
                    $matched[] = $normalized;

                    break;
                }
            }
        }
    }
}
