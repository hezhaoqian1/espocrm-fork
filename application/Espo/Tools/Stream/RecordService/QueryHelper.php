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

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Binding\BindingContainerBuilder;
use Espo\Core\Di;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\InjectableFactory;
use Espo\Core\Name\Field;
use Espo\Core\Select\AccessControl\FilterFactory as AccessControlFilterFactory;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\Item\Type;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Where\AndGroup;
use Espo\ORM\Query\Part\Where\OrGroup;
use Espo\ORM\Query\Part\WhereItem;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryComposer\Util as QueryComposerUtil;
use Espo\ORM\Repository\RDBRepository;
use InvalidArgumentException;

class QueryHelper implements
    Di\AclAware,
    Di\ConfigAware,
    Di\InjectableFactoryAware,
    Di\MetadataAware,
    Di\UserAware
{
    use Di\AclSetter;

    private ?Config $config = null;
    private ?User $currentUser = null;
    private ?InjectableFactory $injectableFactory = null;
    private ?Metadata $metadata = null;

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

    public function setInjectableFactory(InjectableFactory $injectableFactory): void
    {
        $this->injectableFactory = $injectableFactory;
    }

    public function setMetadata(Metadata $metadata): void
    {
        $this->metadata = $metadata;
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
                        ->withOrderBy(null)
                        ->withSelect(null)
                )
                ->buildQueryBuilder()
                ->order([]);
        }

        $this->applyWhereAndTextSecurityGuards($builder, $searchParams, false, true);

        return $builder;
    }

    /**
     * Apply Note-specific blind-oracle security guards (data/superParent/Email-body/
     * Email-from/createdBy/modifiedBy/users/teams/portals/attachments) to an already-built
     * Note list SelectBuilder (used by Services\Note::find() and findRelated()).
     *
     * @throws BadRequest
     * @throws Forbidden
     */
    public function applyNoteListSecurityGuards(SelectBuilder $builder, SearchParams $searchParams): void
    {
        $orderBy = $searchParams->getOrderBy();

        if (is_string($orderBy) && $orderBy !== '') {
            $normalizedOrderBy = (string) preg_replace('/^note\./i', '', trim($orderBy));

            if (
                in_array(
                    $normalizedOrderBy,
                    [Note::FIELD_DATA, 'superParent', 'superParentId', 'superParentType', 'superParentName'],
                    true
                ) ||
                str_starts_with($normalizedOrderBy, Note::FIELD_DATA . '.') ||
                str_starts_with($normalizedOrderBy, 'superParent.')
            ) {
                throw new Forbidden("Not allowed '$orderBy' attribute in orderBy.");
            }

            if (
                in_array($normalizedOrderBy, ['createdBy', 'createdById', 'createdByName', 'createdByGender'], true) ||
                str_starts_with($normalizedOrderBy, 'createdBy.')
            ) {
                $orderCreatedByAttrs = [$normalizedOrderBy];

                if ($normalizedOrderBy === 'createdBy') {
                    $orderCreatedByAttrs[] = 'createdByName';
                }

                $this->checkUserLinkWhereFieldAccess($orderCreatedByAttrs, 'createdBy');

                if (!$this->isCurrentUserSuperAdmin() || !$this->canReadEmailFromField()) {
                    throw new Forbidden("Forbidden orderBy '$orderBy' under restricted User or Email.from access.");
                }
            }

            if (
                in_array($normalizedOrderBy, ['modifiedBy', 'modifiedById', 'modifiedByName'], true) ||
                str_starts_with($normalizedOrderBy, 'modifiedBy.')
            ) {
                $orderModifiedByAttrs = [$normalizedOrderBy];

                if ($normalizedOrderBy === 'modifiedBy') {
                    $orderModifiedByAttrs[] = 'modifiedByName';
                }

                $this->checkUserLinkWhereFieldAccess($orderModifiedByAttrs, 'modifiedBy');

                if (!$this->isCurrentUserSuperAdmin()) {
                    throw new Forbidden("Forbidden orderBy '$orderBy' under restricted User access.");
                }
            }
        }

        $this->checkWhere($searchParams->getWhere());
        $this->applyWhereAndTextSecurityGuards($builder, $searchParams, true, true);
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function applyWhereAndTextSecurityGuards(
        SelectBuilder $builder,
        SearchParams $searchParams,
        bool $allowOwnLevelEmail,
        bool $blockSuperParent,
    ): void {
        $where = $searchParams->getWhere();
        $textFilter = $searchParams->getTextFilter();
        $orderBy = $searchParams->getOrderBy();
        $normalizedOrderBy = is_string($orderBy)
            ? (string) preg_replace('/^note\./i', '', trim($orderBy))
            : null;

        if (
            $blockSuperParent &&
            $where &&
            $this->whereReferencesAnyAttribute(
                $where,
                ['superParent', 'superParentId', 'superParentType', 'superParentName'],
                ['superParent.'],
            )
        ) {
            throw new Forbidden("Not allowed 'superParent' attribute in where.");
        }

        $canReadEmailBody = $allowOwnLevelEmail
            ? $this->canReadEmailBodyField()
            : $this->canReadEmailBody();

        if (
            !$canReadEmailBody &&
            (
                ($textFilter !== null && $textFilter !== '') ||
                ($where && $this->whereReferencesAnyAttribute($where, [Note::FIELD_POST])) ||
                $normalizedOrderBy === Note::FIELD_POST
            )
        ) {
            $builder->where($this->buildExcludeEmailNoteTypesWhere());
        }

        $canReadEmailFrom = $allowOwnLevelEmail
            ? $this->canReadEmailFromField()
            : $this->canReadEmailFrom();

        $boolFilters = $searchParams->getBoolFilterList();
        $hasCreatedByBoolFilter = $this->hasCreatedByBoolFilter($boolFilters);

        if ($hasCreatedByBoolFilter) {
            if (!$this->canReadNoteCreatedBy()) {
                throw new Forbidden("Forbidden bool filter on 'createdBy'.");
            }

            $normalizedBoolFilters = array_unique(
                array_map(
                    static fn (string $f): string => strtolower(trim($f)),
                    $boolFilters
                )
            );

            if (count($normalizedBoolFilters) > 1 && !$this->isCurrentUserSuperAdmin()) {
                throw new Forbidden("Combining bool filters with 'createdBy' is forbidden.");
            }

            if (!$canReadEmailFrom || !$this->canReadAllEmailActors()) {
                $builder->where($this->buildExcludeEmailNoteTypesWhere());
            }

            $this->applyUserColumnAclConstraint($builder, 'createdById');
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
                $this->checkRestrictedUserColumnOracle(
                    $where,
                    ['createdBy', 'createdById', 'createdByName', 'createdByGender'],
                    ['createdBy.'],
                    'createdBy',
                    'note',
                    allowTopLevelNullAndNotEquals: true,
                );

                if (!$canReadEmailFrom || !$this->canReadAllEmailActors()) {
                    $builder->where($this->buildExcludeEmailNoteTypesWhere());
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
                $this->checkRestrictedUserColumnOracle(
                    $where,
                    ['modifiedBy', 'modifiedById', 'modifiedByName'],
                    ['modifiedBy.'],
                    'modifiedBy',
                    'note',
                    allowTopLevelNullAndNotEquals: false,
                );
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
                $this->assertExplicitLinkIdsReadable($where, 'users', User::ENTITY_TYPE);
                $requireUsersGuard = $this->requiresLinkTableAclGuard(
                    $where,
                    'users',
                    ['users', 'usersIds', 'usersNames'],
                    ['users.'],
                );

                if ($requireUsersGuard) {
                    $this->checkRestrictedLinkExistenceOracle(
                        $where,
                        'users',
                        User::ENTITY_TYPE,
                        ['users', 'usersIds', 'usersNames'],
                        ['users.'],
                    );
                }

                $usePositiveUsersExists = $requireUsersGuard && $this->isPureIsLinkedOnly(
                    $where,
                    'users',
                    ['users', 'usersIds', 'usersNames'],
                    ['users.'],
                );

                $this->applyLinkTableAclGuard(
                    $builder,
                    'NoteUser',
                    'nuAcl',
                    'userId',
                    User::ENTITY_TYPE,
                    $requireUsersGuard,
                    $usePositiveUsersExists,
                );
            }

            $teamsAttrs = $this->collectMatchingAttributes(
                $where,
                ['teams', 'teamsIds', 'teamsNames'],
                ['teams.'],
            );

            if ($teamsAttrs !== []) {
                $this->checkGenericLinkWhereFieldAccess($teamsAttrs, 'teams', Team::ENTITY_TYPE);
                $this->assertExplicitLinkIdsReadable($where, 'teams', Team::ENTITY_TYPE);
                $requireTeamsGuard = $this->requiresLinkTableAclGuard(
                    $where,
                    'teams',
                    ['teams', 'teamsIds', 'teamsNames'],
                    ['teams.'],
                );

                if ($requireTeamsGuard) {
                    $this->checkRestrictedLinkExistenceOracle(
                        $where,
                        'teams',
                        Team::ENTITY_TYPE,
                        ['teams', 'teamsIds', 'teamsNames'],
                        ['teams.'],
                    );
                }

                $usePositiveTeamsExists = $requireTeamsGuard && $this->isPureIsLinkedOnly(
                    $where,
                    'teams',
                    ['teams', 'teamsIds', 'teamsNames'],
                    ['teams.'],
                );

                $this->applyLinkTableAclGuard(
                    $builder,
                    'NoteTeam',
                    'ntAcl',
                    'teamId',
                    Team::ENTITY_TYPE,
                    $requireTeamsGuard,
                    $usePositiveTeamsExists,
                );
            }

            $portalsAttrs = $this->collectMatchingAttributes(
                $where,
                ['portals', 'portalsIds', 'portalsNames'],
                ['portals.'],
            );

            if ($portalsAttrs !== []) {
                $this->checkGenericLinkWhereFieldAccess($portalsAttrs, 'portals', Portal::ENTITY_TYPE);
                $this->assertExplicitLinkIdsReadable($where, 'portals', Portal::ENTITY_TYPE);
                $requirePortalsGuard = $this->requiresLinkTableAclGuard(
                    $where,
                    'portals',
                    ['portals', 'portalsIds', 'portalsNames'],
                    ['portals.'],
                );

                if ($requirePortalsGuard) {
                    $this->checkRestrictedLinkExistenceOracle(
                        $where,
                        'portals',
                        Portal::ENTITY_TYPE,
                        ['portals', 'portalsIds', 'portalsNames'],
                        ['portals.'],
                    );
                }

                $usePositivePortalsExists = $requirePortalsGuard && $this->isPureIsLinkedOnly(
                    $where,
                    'portals',
                    ['portals', 'portalsIds', 'portalsNames'],
                    ['portals.'],
                );

                $this->applyLinkTableAclGuard(
                    $builder,
                    'NotePortal',
                    'npAcl',
                    'portalId',
                    Portal::ENTITY_TYPE,
                    $requirePortalsGuard,
                    $usePositivePortalsExists,
                );
            }

            $attDottedAttrs = $this->collectMatchingAttributes($where, [], ['attachments.']);

            if ($attDottedAttrs !== []) {
                $this->assertAllowedNoteAttachmentWhereAttributes($attDottedAttrs);
            }

            $attCreatedByAttrs = $this->collectMatchingAttributes(
                $where,
                [
                    'attachments.createdBy',
                    'attachments.createdById',
                    'attachments.createdByName',
                    'attachments.createdByGender',
                ],
                ['attachments.createdBy.'],
            );

            if ($attCreatedByAttrs !== []) {
                $normalizedAttUserAttrs = array_map(
                    static fn (string $a): string => (string) preg_replace('/^attachments\./i', '', $a),
                    $attCreatedByAttrs,
                );

                $this->checkUserLinkWhereFieldAccess($normalizedAttUserAttrs, 'createdBy');
                $this->checkUserFromTeamsWhereAccess($where, 'attachments.createdBy');
                $this->checkRestrictedAttachmentAuthorOracle(
                    $where,
                    [
                        'attachments.createdBy',
                        'attachments.createdById',
                        'attachments.createdByName',
                        'attachments.createdByGender',
                    ],
                    ['attachments.createdBy.'],
                );

                if (!$canReadEmailFrom || !$this->canReadAllEmailActors()) {
                    $builder->where($this->buildExcludeEmailNoteTypesWhere());
                }

                $this->applyAttachmentAuthorAclGuard($builder);
            }
        }

        $canReadEmailAttachments = $allowOwnLevelEmail
            ? $this->canReadEmailAttachmentsField()
            : $this->canReadEmailAttachments();

        if (
            $where &&
            $this->whereReferencesAnyAttribute(
                $where,
                ['attachments', 'attachmentsIds', 'attachmentsNames', 'attachmentsTypes'],
                ['attachments.'],
            ) &&
            !$canReadEmailAttachments
        ) {
            $builder->where($this->buildExcludeEmailNoteTypesWhere());
        }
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

        $portalId = $user->getPortalId();

        if (!is_string($portalId) || $portalId === '') {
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
                        ->where([
                            'portalId' => $portalId,
                            Attribute::DELETED => false,
                        ])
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

    public function buildRestrictedEmailNoteGuard(): OrGroup
    {
        return OrGroup::create(
            AndGroup::create(
                OrGroup::create(
                    Expr::isNull(Expr::column(Note::FIELD_TYPE)),
                    Cond::notIn(
                        Expr::column(Note::FIELD_TYPE),
                        [
                            Note::TYPE_EMAIL_RECEIVED,
                            Note::TYPE_EMAIL_SENT,
                        ]
                    )
                ),
                OrGroup::create(
                    Expr::isNull(Expr::column('relatedType')),
                    Cond::notEqual(Expr::column('relatedType'), Expr::value(Email::ENTITY_TYPE))
                )
            ),
            AndGroup::create(
                Cond::equal(Expr::column('relatedType'), Expr::value(Email::ENTITY_TYPE)),
                Expr::isNotNull(Expr::column('relatedId')),
            ),
        );
    }

    public function isEmailReadRestricted(User $user): bool
    {
        try {
            if (!$this->aclManager->checkScope($user, Email::ENTITY_TYPE, Table::ACTION_READ)) {
                return true;
            }

            return $this->aclManager->getLevel($user, Email::ENTITY_TYPE, Table::ACTION_READ) !== Table::LEVEL_ALL;
        } catch (AclNotImplemented) {
            return true;
        }
    }

    public function buildSuperParentRelatedGuard(
        User $user,
        ?string $targetScope = null,
        ?string $targetId = null,
    ): ?WhereItem {
        $restrictedParentList = array_values(array_unique(array_merge(
            $this->helper->getOnlyTeamEntityTypeList($user, true),
            $this->helper->getOnlyOwnEntityTypeList($user, true),
        )));

        if ($restrictedParentList === []) {
            return null;
        }

        $orItems = [
            Expr::isNull(Expr::column('parentType')),
            Cond::notIn(Expr::column('parentType'), $restrictedParentList),
        ];

        if ($targetScope !== null && $targetId !== null) {
            $orItems[] = AndGroup::create(
                Cond::equal(Expr::column('parentType'), Expr::value($targetScope)),
                Cond::equal(Expr::column('parentId'), Expr::value($targetId)),
            );
        }

        $filterFactory = null;

        foreach ($restrictedParentList as $parentType) {
            if (!$this->isValidRdbEntityType($parentType)) {
                continue;
            }

            try {
                $readLevel = $this->aclManager->getLevel($user, $parentType, Table::ACTION_READ);
                $streamLevel = $this->aclManager->getLevel($user, $parentType, Table::ACTION_STREAM);
            } catch (AclNotImplemented) {
                continue;
            }

            if ($readLevel === Table::LEVEL_NO || $streamLevel === Table::LEVEL_NO) {
                continue;
            }

            $branchItems = [
                Cond::equal(Expr::column('parentType'), Expr::value($parentType)),
                Expr::isNotNull(Expr::column('parentId')),
            ];

            if ($readLevel !== Table::LEVEL_ALL) {
                $readSubquery = $this->selectBuilderFactory
                    ->create()
                    ->from($parentType)
                    ->forUser($user)
                    ->withAccessControlFilter()
                    ->buildQueryBuilder()
                    ->select([Attribute::ID])
                    ->order([])
                    ->limit(null, null)
                    ->build();

                $branchItems[] = Cond::in(Expr::column('parentId'), $readSubquery);
            }

            $streamRank = $this->getAclLevelRank($streamLevel);
            $readRank = $this->getAclLevelRank($readLevel);

            if (
                $streamLevel !== Table::LEVEL_ALL &&
                $streamLevel !== $readLevel &&
                ($streamRank === null || $readRank === null || $streamRank < $readRank)
            ) {
                $streamFilterName = match ($streamLevel) {
                    Table::LEVEL_OWN => 'onlyOwn',
                    Table::LEVEL_TEAM => 'onlyTeam',
                    default => null,
                };

                if ($streamFilterName === null || $this->injectableFactory === null) {
                    continue;
                }

                if ($filterFactory === null) {
                    $userAcl = $this->aclManager->createUserAcl($user);
                    $filterFactory = $this->injectableFactory->createWithBinding(
                        AccessControlFilterFactory::class,
                        BindingContainerBuilder::create()
                            ->bindInstance(AclManager::class, $this->aclManager)
                            ->bindInstance(Acl::class, $userAcl)
                            ->build()
                    );
                }

                if (!$filterFactory->has($parentType, $streamFilterName)) {
                    continue;
                }

                $streamBuilder = SelectBuilder::create()
                    ->from($parentType)
                    ->select([Attribute::ID]);

                if ($filterFactory->has($parentType, 'mandatory')) {
                    $filterFactory->create($parentType, $user, 'mandatory')->apply($streamBuilder);
                }

                $filterFactory->create($parentType, $user, $streamFilterName)->apply($streamBuilder);

                $streamSubquery = $streamBuilder
                    ->select([Attribute::ID])
                    ->order([])
                    ->limit(null, null)
                    ->build();

                $branchItems[] = Cond::in(Expr::column('parentId'), $streamSubquery);
            }

            $orItems[] = AndGroup::create(...$branchItems);
        }

        return OrGroup::create(...$orItems);
    }

    /**
     * Enforce live existence (deleted = 0) and real-time entity-level ACTION_READ ACL
     * on notes referencing restricted relatedType scopes (preventing stale NoteTeam/NoteUser leaks).
     *
     * @param string[] $restrictedRelatedList
     */
    public function buildLiveRelatedRecordGuard(User $user, array $restrictedRelatedList): ?WhereItem
    {
        $restrictedRelatedList = array_values(array_unique(array_filter(
            $restrictedRelatedList,
            static fn (string $v): bool => $v !== ''
        )));

        if ($restrictedRelatedList === []) {
            return null;
        }

        $orItems = [
            Expr::isNull(Expr::column('relatedId')),
            Expr::isNull(Expr::column('relatedType')),
            Cond::notIn(Expr::column('relatedType'), $restrictedRelatedList),
        ];

        foreach ($restrictedRelatedList as $relatedType) {
            if (!$this->isValidRdbEntityType($relatedType)) {
                continue;
            }

            try {
                if (!$this->aclManager->checkScope($user, $relatedType, Table::ACTION_READ)) {
                    continue;
                }
            } catch (AclNotImplemented) {
                continue;
            }

            $readableSubquery = $this->selectBuilderFactory
                ->create()
                ->from($relatedType)
                ->forUser($user)
                ->withAccessControlFilter()
                ->buildQueryBuilder()
                ->select([Attribute::ID])
                ->order([])
                ->limit(null, null)
                ->build();

            $orItems[] = AndGroup::create(
                Cond::equal(Expr::column('relatedType'), Expr::value($relatedType)),
                Cond::in(Expr::column('relatedId'), $readableSubquery),
            );
        }

        return OrGroup::create(...$orItems);
    }

    private function getAclLevelRank(string $level): ?int
    {
        return match ($level) {
            Table::LEVEL_NO => 0,
            Table::LEVEL_OWN => 1,
            Table::LEVEL_TEAM => 2,
            Table::LEVEL_ALL => 3,
            default => null,
        };
    }

    public function buildExcludeEmailNoteTypesWhere(): OrGroup
    {
        return OrGroup::create(
            AndGroup::create(
                OrGroup::create(
                    Expr::isNull(Expr::column(Note::FIELD_TYPE)),
                    Cond::notIn(
                        Expr::column(Note::FIELD_TYPE),
                        [
                            Note::TYPE_EMAIL_SENT,
                            Note::TYPE_EMAIL_RECEIVED,
                        ]
                    )
                ),
                OrGroup::create(
                    Expr::isNull(Expr::column('relatedType')),
                    Cond::notEqual(
                        Expr::column('relatedType'),
                        Expr::value(Email::ENTITY_TYPE)
                    )
                )
            )
        );
    }

    /**
     * @param string[] $boolFilters
     */
    private function hasCreatedByBoolFilter(array $boolFilters): bool
    {
        $guardedClasses = [
            strtolower(\Espo\Classes\Select\Note\BoolFilters\SkipOwn::class),
            strtolower(\Espo\Core\Select\Bool\Filters\OnlyMy::class),
        ];

        foreach ($boolFilters as $filterName) {
            $normalized = strtolower(trim($filterName));

            if ($normalized === 'skipown' || $normalized === 'onlymy') {
                return true;
            }

            $mappedClass =
                ($this->metadata?->get(['selectDefs', Note::ENTITY_TYPE, 'boolFilterClassNameMap', $filterName]) ?: null) ??
                ($this->metadata?->get(['app', 'select', 'boolFilterClassNameMap', $filterName]) ?: null);

            if (is_string($mappedClass)) {
                $normalizedClass = ltrim($mappedClass, '\\');

                if (
                    in_array(strtolower($normalizedClass), $guardedClasses, true) ||
                    (
                        class_exists($normalizedClass) &&
                        (
                            is_a($normalizedClass, \Espo\Classes\Select\Note\BoolFilters\SkipOwn::class, true) ||
                            is_a($normalizedClass, \Espo\Core\Select\Bool\Filters\OnlyMy::class, true)
                        )
                    )
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function canReadNoteCreatedBy(): bool
    {
        $acl = $this->acl;

        if ($acl === null) {
            return false;
        }

        if (!$acl->checkField(Note::ENTITY_TYPE, 'createdBy')) {
            return false;
        }

        $forbiddenFields = $acl->getScopeForbiddenFieldList(Note::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenLinks = $acl->getScopeForbiddenLinkList(Note::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenAttrs = $acl->getScopeForbiddenAttributeList(Note::ENTITY_TYPE, Table::ACTION_READ);

        if ($this->currentUser !== null) {
            $forbiddenFields = array_merge(
                $forbiddenFields,
                $this->aclManager->getScopeForbiddenFieldList($this->currentUser, Note::ENTITY_TYPE, Table::ACTION_READ)
            );
            $forbiddenLinks = array_merge(
                $forbiddenLinks,
                $this->aclManager->getScopeForbiddenLinkList($this->currentUser, Note::ENTITY_TYPE, Table::ACTION_READ)
            );
            $forbiddenAttrs = array_merge(
                $forbiddenAttrs,
                $this->aclManager->getScopeForbiddenAttributeList($this->currentUser, Note::ENTITY_TYPE, Table::ACTION_READ)
            );
        }

        if (
            in_array('createdBy', $forbiddenFields, true) ||
            in_array('createdBy', $forbiddenLinks, true) ||
            in_array('createdBy', $forbiddenAttrs, true) ||
            in_array('createdById', $forbiddenAttrs, true)
        ) {
            return false;
        }

        return true;
    }

    /**
     * @param string[] $dottedAttributes
     * @throws Forbidden
     */
    private function assertAllowedNoteAttachmentWhereAttributes(array $dottedAttributes): void
    {
        $allowedWhereAttrs = [
            'id',
            'name',
            'type',
            'size',
            'parentType',
            'parentId',
            'createdAt',
            'createdBy',
            'createdById',
            'createdByName',
            'createdByGender',
            'createdBy.id',
            'createdBy.name',
            'createdBy.firstName',
            'createdBy.lastName',
            'createdBy.userName',
        ];

        $user = $this->currentUser;
        /** @var ?Acl $acl */
        $acl = $this->acl;

        $forbiddenAttrs = $acl !== null ? $acl->getScopeForbiddenAttributeList(Attachment::ENTITY_TYPE) : [];
        $forbiddenFields = $acl !== null ? $acl->getScopeForbiddenFieldList(Attachment::ENTITY_TYPE) : [];
        $forbiddenLinks = $acl !== null ? $acl->getScopeForbiddenLinkList(Attachment::ENTITY_TYPE) : [];

        if ($user !== null) {
            $forbiddenAttrs = array_values(array_unique(array_merge(
                $forbiddenAttrs,
                $this->aclManager->getScopeForbiddenAttributeList($user, Attachment::ENTITY_TYPE)
            )));
            $forbiddenFields = array_values(array_unique(array_merge(
                $forbiddenFields,
                $this->aclManager->getScopeForbiddenFieldList($user, Attachment::ENTITY_TYPE)
            )));
            $forbiddenLinks = array_values(array_unique(array_merge(
                $forbiddenLinks,
                $this->aclManager->getScopeForbiddenLinkList($user, Attachment::ENTITY_TYPE)
            )));
        }

        foreach ($dottedAttributes as $rawAttr) {
            $normalized = preg_replace('/^attachments\./i', '', trim($rawAttr));

            if (!is_string($normalized) || $normalized === '') {
                throw new Forbidden("Forbidden attribute '$rawAttr' in where.");
            }

            $this->assertAllowedAttachmentAttribute(
                $rawAttr,
                $normalized,
                $allowedWhereAttrs,
                $forbiddenAttrs,
                $forbiddenFields,
                $forbiddenLinks,
                isOrderBy: false,
            );
        }
    }

    /**
     * Enforce a strict attribute whitelist on Attachment where/orderBy/textFilter parameters in findAttachments()
     * (Attachment has acl=false, so internal columns such as storageFilePath/storage/sourceId/relatedId/role
     * must not be filterable or sortable).
     *
     * @param string[] $forbiddenAttachmentAttrs
     * @param string[] $forbiddenAttachmentFields
     * @param string[] $forbiddenAttachmentLinks
     * @throws BadRequest
     * @throws Forbidden
     */
    public function checkAttachmentSearchParams(
        SearchParams $searchParams,
        array $forbiddenAttachmentAttrs,
        array $forbiddenAttachmentFields,
        array $forbiddenAttachmentLinks,
    ): void {
        $allowedOrderAttrs = [
            'id',
            'name',
            'type',
            'size',
            'parentType',
            'parentId',
            'createdAt',
            'createdBy',
            'createdById',
            'createdByName',
            'createdByGender',
        ];
        $allowedWhereAttrs = array_merge($allowedOrderAttrs, [
            'createdBy.id',
            'createdBy.name',
            'createdBy.firstName',
            'createdBy.lastName',
            'createdBy.userName',
        ]);

        $orderBy = $searchParams->getOrderBy();

        if ($orderBy !== null && $orderBy !== '') {
            $normalizedOrder = preg_replace('/^attachment\./i', '', trim($orderBy));

            if (!is_string($normalizedOrder) || $normalizedOrder === '') {
                throw new Forbidden("Forbidden orderBy attribute '$orderBy'.");
            }

            $this->assertAllowedAttachmentAttribute(
                $orderBy,
                $normalizedOrder,
                $allowedOrderAttrs,
                $forbiddenAttachmentAttrs,
                $forbiddenAttachmentFields,
                $forbiddenAttachmentLinks,
                isOrderBy: true,
            );
        }

        $textFilter = $searchParams->getTextFilter();

        if (
            $textFilter !== null &&
            $textFilter !== '' &&
            (
                in_array('name', $forbiddenAttachmentAttrs, true) ||
                in_array('name', $forbiddenAttachmentFields, true)
            )
        ) {
            throw new Forbidden("Forbidden textFilter on 'name'.");
        }

        if ($searchParams->getBoolFilterList() !== []) {
            throw new Forbidden("Bool filters are forbidden in attachment search.");
        }

        $primaryFilter = $searchParams->getPrimaryFilter();

        if ($primaryFilter !== null && $primaryFilter !== '' && $primaryFilter !== 'all') {
            throw new Forbidden("Primary filter '$primaryFilter' is forbidden in attachment search.");
        }

        $where = $searchParams->getWhere();

        if ($where !== null) {
            $this->checkAttachmentWhereItemRecursive(
                $where,
                $allowedWhereAttrs,
                $forbiddenAttachmentAttrs,
                $forbiddenAttachmentFields,
                $forbiddenAttachmentLinks,
            );
        }
    }

    /**
     * @param string[] $allowedAttrs
     * @param string[] $forbiddenAttachmentAttrs
     * @param string[] $forbiddenAttachmentFields
     * @param string[] $forbiddenAttachmentLinks
     * @throws Forbidden
     */
    private function assertAllowedAttachmentAttribute(
        string $rawAttr,
        string $normalized,
        array $allowedAttrs,
        array $forbiddenAttachmentAttrs,
        array $forbiddenAttachmentFields,
        array $forbiddenAttachmentLinks,
        bool $isOrderBy,
    ): void {
        $label = $isOrderBy ? "Forbidden orderBy attribute '$rawAttr'." : "Forbidden attribute '$rawAttr' in where.";

        if (!in_array($normalized, $allowedAttrs, true)) {
            throw new Forbidden($label);
        }

        if (
            in_array($normalized, $forbiddenAttachmentAttrs, true) ||
            in_array($normalized, $forbiddenAttachmentFields, true) ||
            in_array($normalized, $forbiddenAttachmentLinks, true)
        ) {
            throw new Forbidden($label);
        }

        $isCreatedByFamily =
            in_array($normalized, ['createdBy', 'createdById', 'createdByName', 'createdByGender'], true) ||
            str_starts_with($normalized, 'createdBy.');

        if (!$isCreatedByFamily) {
            return;
        }

        if (
            in_array('createdBy', $forbiddenAttachmentFields, true) ||
            in_array('createdBy', $forbiddenAttachmentLinks, true) ||
            in_array('createdById', $forbiddenAttachmentAttrs, true)
        ) {
            throw new Forbidden($label);
        }

        $referencesCreatedByName =
            in_array(
                $normalized,
                ['createdByName', 'createdBy.name', 'createdBy.firstName', 'createdBy.lastName', 'createdBy.userName'],
                true
            ) ||
            ($isOrderBy && $normalized === 'createdBy');

        if ($referencesCreatedByName && in_array('createdByName', $forbiddenAttachmentAttrs, true)) {
            throw new Forbidden($label);
        }
    }

    /**
     * @param string[] $allowedAttrs
     * @param string[] $forbiddenAttachmentAttrs
     * @param string[] $forbiddenAttachmentFields
     * @param string[] $forbiddenAttachmentLinks
     * @throws BadRequest
     * @throws Forbidden
     */
    private function checkAttachmentWhereItemRecursive(
        Item $item,
        array $allowedAttrs,
        array $forbiddenAttachmentAttrs,
        array $forbiddenAttachmentFields,
        array $forbiddenAttachmentLinks,
    ): void {
        $type = $item->getType();

        if (in_array($type, [Type::AND, Type::OR], true)) {
            $value = $item->getValue();

            if (!is_array($value)) {
                throw new BadRequest("Malformed 'where' clause.");
            }

            foreach ($value as $subRaw) {
                $this->checkAttachmentWhereItemRecursive(
                    $this->normalizeSubWhereItem($subRaw),
                    $allowedAttrs,
                    $forbiddenAttachmentAttrs,
                    $forbiddenAttachmentFields,
                    $forbiddenAttachmentLinks,
                );
            }

            return;
        }

        if (in_array($type, [Type::NOT, Type::SUBQUERY_IN, Type::SUBQUERY_NOT_IN], true)) {
            foreach ($this->extractNestedWhereItems($item->getValue()) as $subItem) {
                $this->checkAttachmentWhereItemRecursive(
                    $subItem,
                    $allowedAttrs,
                    $forbiddenAttachmentAttrs,
                    $forbiddenAttachmentFields,
                    $forbiddenAttachmentLinks,
                );
            }

            return;
        }

        if ($type === Type::EXPRESSION) {
            throw new Forbidden("Complex expressions are forbidden in attachment where.");
        }

        $attribute = $item->getAttribute();

        if ($type === 'textFilter') {
            if (
                ($attribute !== null && $attribute !== '') ||
                in_array('name', $forbiddenAttachmentAttrs, true) ||
                in_array('name', $forbiddenAttachmentFields, true)
            ) {
                throw new Forbidden("Forbidden textFilter on 'name'.");
            }

            return;
        }

        if ($attribute === null || $attribute === '') {
            throw new Forbidden("Forbidden attachment filter type '$type'.");
        }

        $candidates = [$attribute];

        foreach (QueryComposerUtil::getAllAttributesFromComplexExpression($attribute) as $exprAttr) {
            $candidates[] = $exprAttr;
        }

        foreach ($candidates as $candidate) {
            $normalized = preg_replace('/^attachment\./i', '', trim($candidate));

            if (!is_string($normalized) || $normalized === '') {
                throw new Forbidden("Forbidden attribute '$attribute' in where.");
            }

            $this->assertAllowedAttachmentAttribute(
                $attribute,
                $normalized,
                $allowedAttrs,
                $forbiddenAttachmentAttrs,
                $forbiddenAttachmentFields,
                $forbiddenAttachmentLinks,
                isOrderBy: false,
            );
        }
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    public function applyAttachmentSearchAcl(
        SelectBuilder $attachmentBuilder,
        SelectBuilder $noteBuilder,
        SearchParams $searchParams,
    ): void {
        $where = $searchParams->getWhere();
        $orderBy = $searchParams->getOrderBy();

        $whereCreatedByAttrs = [];

        if ($where) {
            $whereCreatedByAttrs = $this->collectMatchingAttributes(
                $where,
                ['createdBy', 'createdById', 'createdByName', 'createdByGender'],
                ['createdBy.'],
                'attachment',
            );
        }

        $orderCreatedByAttrs = [];

        if ($orderBy !== null && $orderBy !== '') {
            $normalizedOrder = preg_replace('/^attachment\./i', '', trim($orderBy));

            if (
                is_string($normalizedOrder) &&
                (
                    in_array($normalizedOrder, ['createdBy', 'createdById', 'createdByName', 'createdByGender'], true) ||
                    str_starts_with($normalizedOrder, 'createdBy.')
                )
            ) {
                $orderCreatedByAttrs[] = $normalizedOrder;

                if ($normalizedOrder === 'createdBy') {
                    // Order\Applier sorts a link field by the linked User's name (firstName/lastName).
                    $orderCreatedByAttrs[] = 'createdByName';
                }

                $orderCreatedByAttrs = array_values(array_unique($orderCreatedByAttrs));
            }
        }

        $allCreatedByAttrs = array_values(array_unique(array_merge($whereCreatedByAttrs, $orderCreatedByAttrs)));

        if ($allCreatedByAttrs === []) {
            return;
        }

        $this->checkUserLinkWhereFieldAccess($allCreatedByAttrs, 'createdBy');

        if (
            $orderCreatedByAttrs !== [] &&
            (
                !$this->isCurrentUserSuperAdmin() ||
                !$this->canReadEmailFromField()
            )
        ) {
            throw new Forbidden("Forbidden orderBy '$orderBy' under restricted User or Email.from access.");
        }

        if ($whereCreatedByAttrs === []) {
            return;
        }

        if ($where) {
            $this->checkUserFromTeamsWhereAccess($where, 'createdBy', 'attachment');
            $this->checkRestrictedUserColumnOracle(
                $where,
                ['createdBy', 'createdById', 'createdByName', 'createdByGender'],
                ['createdBy.'],
                'createdBy',
                'attachment',
                allowTopLevelNullAndNotEquals: false,
            );
        }

        if (!$this->canReadEmailFromField()) {
            $noteBuilder->where($this->buildExcludeEmailNoteTypesWhere());
        }

        $this->applyUserColumnAclConstraint($attachmentBuilder, 'createdById');
    }

    public function canReadEmailFromForStream(): bool
    {
        return $this->canReadEmailFrom();
    }

    public function canReadEmailFromFieldForStream(): bool
    {
        return $this->canReadEmailFromField();
    }

    public function canReadUserNameForStream(): bool
    {
        return $this->canReadUserName();
    }

    public function isConfiguredSystemUserId(?string $userId): bool
    {
        if ($userId === null || $userId === '') {
            return false;
        }

        $systemUserId = $this->config?->get('systemUserId');

        return is_string($systemUserId) && $systemUserId !== '' && $userId === $systemUserId;
    }

    public function buildPortalReadableEmailSubquery(User $user): ?Select
    {
        if (!$this->isValidRdbEntityType(Email::ENTITY_TYPE)) {
            return null;
        }

        return $this->selectBuilderFactory
            ->create()
            ->from(Email::ENTITY_TYPE)
            ->forUser($user)
            ->withAccessControlFilter()
            ->buildQueryBuilder()
            ->select([Attribute::ID])
            ->order([])
            ->limit(null, null)
            ->build();
    }

    public function isValidRdbEntityType(string $entityType): bool
    {
        if ($this->metadata?->get(['scopes', $entityType, 'skipRebuild'])) {
            return false;
        }

        if (!$this->entityManager->hasRepository($entityType)) {
            return false;
        }

        return $this->entityManager->getRepository($entityType) instanceof RDBRepository;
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

        $workingBase = clone $baseBuilder;

        if ($this->isEmailReadRestricted($user)) {
            $workingBase->where($this->buildRestrictedEmailNoteGuard());
        }

        if ($restrictedRelatedList !== []) {
            $liveRelatedGuard = $this->buildLiveRelatedRecordGuard($user, $restrictedRelatedList);

            if ($liveRelatedGuard !== null) {
                $workingBase->where($liveRelatedGuard);
            }
        }

        if ($super) {
            $superParentGuard = $this->buildSuperParentRelatedGuard($user);

            if ($superParentGuard !== null) {
                $workingBase->where($superParentGuard);
            }
        }

        $allBuilder = clone $workingBase;

        $allRelatedBranch = [
            'relatedId!=' => null,
        ];

        if ($restrictedRelatedList !== []) {
            $allRelatedBranch['relatedType!='] = $restrictedRelatedList;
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
            $teamBuilder = clone $workingBase;

            $orWhere = [];

            if ($onlyTeamEntityTypeList !== []) {
                $orWhere[] = [
                    'relatedId!=' => null,
                    'relatedType=' => $onlyTeamEntityTypeList,
                ];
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
            $ownBuilder = clone $workingBase;

            $orWhere = [];

            if ($onlyOwnEntityTypeList !== []) {
                $orWhere[] = [
                    'relatedId!=' => null,
                    'relatedType=' => $onlyOwnEntityTypeList,
                ];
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
        return $this->canReadEmailBodyField() &&
            $this->acl !== null &&
            $this->acl->getLevel(Email::ENTITY_TYPE, Table::ACTION_READ) === Table::LEVEL_ALL;
    }

    private function canReadEmailBodyField(): bool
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
        if (!$this->canReadEmailFromField()) {
            return false;
        }

        return $this->acl !== null &&
            $this->acl->getLevel(Email::ENTITY_TYPE, Table::ACTION_READ) === Table::LEVEL_ALL;
    }

    private function canReadEmailFromField(): bool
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
        return $this->currentUser !== null &&
            $this->currentUser->isSuperAdmin() &&
            $this->currentUser->isEffectiveAdmin() &&
            $this->acl !== null &&
            $this->acl->checkAdmin() &&
            $this->canReadUserScope() &&
            $this->acl->getLevel(User::ENTITY_TYPE, Table::ACTION_READ) === Table::LEVEL_ALL;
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
            ->withDeleted()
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
            $userSelectBuilder = $this->selectBuilderFactory
                ->create()
                ->from(User::ENTITY_TYPE);

            if ($this->currentUser !== null) {
                $userSelectBuilder->forUser($this->currentUser);
            }

            $readableUsersQuery = $userSelectBuilder
                ->withAccessControlFilter()
                ->buildQueryBuilder()
                ->select([Attribute::ID])
                ->order([])
                ->limit(null, null)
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
        bool $usePositiveExistsGuard = false,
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

        $targetSelectBuilder = $this->selectBuilderFactory
            ->create()
            ->from($targetEntityType);

        if ($this->currentUser !== null) {
            $targetSelectBuilder->forUser($this->currentUser);
        }

        $readableTargetQuery = $targetSelectBuilder
            ->withAccessControlFilter()
            ->buildQueryBuilder()
            ->select([Attribute::ID])
            ->order([])
            ->limit(null, null)
            ->build();

        if ($usePositiveExistsGuard) {
            $allowedConditions = [
                Cond::in(
                    Expr::column($joinAlias . '.' . $foreignIdColumn),
                    $readableTargetQuery
                ),
            ];

            if ($targetEntityType === User::ENTITY_TYPE) {
                $systemUsersQuery = SelectBuilder::create()
                    ->from(User::ENTITY_TYPE)
                    ->select([Attribute::ID])
                    ->where(['type' => User::TYPE_SYSTEM])
                    ->withDeleted()
                    ->build();

                $allowedConditions[] = Cond::in(
                    Expr::column($joinAlias . '.' . $foreignIdColumn),
                    $systemUsersQuery
                );

                $systemUserId = $this->config?->get('systemUserId');

                if (is_string($systemUserId) && $systemUserId !== '') {
                    $allowedConditions[] = Cond::equal(
                        Expr::column($joinAlias . '.' . $foreignIdColumn),
                        Expr::value($systemUserId)
                    );
                }
            }

            $readableLinkBuilder = SelectBuilder::create()
                ->from($joinEntityType, $joinAlias)
                ->select($joinAlias . '.' . Attribute::ID)
                ->where(
                    Cond::equal(
                        Expr::column($joinAlias . '.noteId'),
                        Expr::column('note.' . Attribute::ID)
                    )
                )
                ->where(
                    count($allowedConditions) === 1
                        ? $allowedConditions[0]
                        : OrGroup::create(...$allowedConditions)
                );

            $builder->where(Cond::exists($readableLinkBuilder->build()));

            return;
        }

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
                ->withDeleted()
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

    private function applyAttachmentAuthorAclGuard(SelectBuilder $builder): void
    {
        if ($this->isCurrentUserSuperAdmin()) {
            return;
        }

        $unreadableAttBuilder = SelectBuilder::create()
            ->from(Attachment::ENTITY_TYPE, 'attAuthorAcl')
            ->select('attAuthorAcl.' . Attribute::ID)
            ->where(Cond::equal(Expr::column('attAuthorAcl.parentType'), Expr::value(Note::ENTITY_TYPE)))
            ->where(
                Cond::equal(
                    Expr::column('attAuthorAcl.parentId'),
                    Expr::column('note.' . Attribute::ID)
                )
            )
            ->where(Expr::isNotNull(Expr::column('attAuthorAcl.createdById')));

        if ($this->canReadUserScope()) {
            $attUserSelectBuilder = $this->selectBuilderFactory
                ->create()
                ->from(User::ENTITY_TYPE);

            if ($this->currentUser !== null) {
                $attUserSelectBuilder->forUser($this->currentUser);
            }

            $readableUsersQuery = $attUserSelectBuilder
                ->withAccessControlFilter()
                ->buildQueryBuilder()
                ->select([Attribute::ID])
                ->order([])
                ->limit(null, null)
                ->build();

            $unreadableAttBuilder->where(
                Cond::notIn(
                    Expr::column('attAuthorAcl.createdById'),
                    $readableUsersQuery
                )
            );
        }

        $systemUsersQuery = SelectBuilder::create()
            ->from(User::ENTITY_TYPE)
            ->select([Attribute::ID])
            ->where(['type' => User::TYPE_SYSTEM])
            ->withDeleted()
            ->build();

        $unreadableAttBuilder->where(
            Cond::notIn(
                Expr::column('attAuthorAcl.createdById'),
                $systemUsersQuery
            )
        );

        $systemUserId = $this->config?->get('systemUserId');

        if (is_string($systemUserId) && $systemUserId !== '') {
            $unreadableAttBuilder->where(
                Cond::notEqual(
                    Expr::column('attAuthorAcl.createdById'),
                    Expr::value($systemUserId)
                )
            );
        }

        $builder->where(Cond::not(Cond::exists($unreadableAttBuilder->build())));
    }

    /**
     * Validate that every explicit non-empty string ID passed in linkedWith / notLinkedWith /
     * linkedWithAll for restricted users/teams/portals links is readable by the caller.
     *
     * @throws BadRequest
     * @throws Forbidden
     */
    private function assertExplicitLinkIdsReadable(Item $where, string $linkPrefix, string $targetEntityType): void
    {
        if ($targetEntityType === User::ENTITY_TYPE) {
            if ($this->isCurrentUserSuperAdmin()) {
                return;
            }
        } elseif (
            $this->canReadScope($targetEntityType) &&
            $this->acl &&
            $this->acl->getLevel($targetEntityType, Table::ACTION_READ) === Table::LEVEL_ALL
        ) {
            return;
        }

        $explicitIds = [];
        $this->collectExplicitLinkIdsRecursive($where, $linkPrefix, $explicitIds);

        if ($explicitIds === []) {
            return;
        }

        if (!$this->canReadScope($targetEntityType) || !$this->isValidRdbEntityType($targetEntityType)) {
            throw new Forbidden("No read access to linked '$linkPrefix' record.");
        }

        $uniqueIds = array_map('strval', array_keys($explicitIds));
        $remainingIds = $uniqueIds;

        if ($targetEntityType === User::ENTITY_TYPE) {
            $remainingIds = [];

            foreach ($uniqueIds as $id) {
                if (!$this->isConfiguredSystemUserId($id)) {
                    $remainingIds[] = $id;
                }
            }

            if ($remainingIds !== []) {
                $systemQuery = SelectBuilder::create()
                    ->from(User::ENTITY_TYPE)
                    ->select([Attribute::ID])
                    ->where([
                        'type' => User::TYPE_SYSTEM,
                        Attribute::ID => $remainingIds,
                    ])
                    ->withDeleted()
                    ->build();

                $systemIdSet = [];

                foreach ($this->entityManager->getRDBRepository(User::ENTITY_TYPE)->clone($systemQuery)->find() as $sysRow) {
                    $systemIdSet[$sysRow->getId()] = true;
                }

                $remainingIds = array_values(array_filter(
                    $remainingIds,
                    static fn (string $id): bool => !isset($systemIdSet[$id])
                ));
            }
        }

        if ($remainingIds === []) {
            return;
        }

        $explicitSelectBuilder = $this->selectBuilderFactory
            ->create()
            ->from($targetEntityType);

        if ($this->currentUser !== null) {
            $explicitSelectBuilder->forUser($this->currentUser);
        }

        $readableQuery = $explicitSelectBuilder
            ->withAccessControlFilter()
            ->buildQueryBuilder()
            ->select([Attribute::ID])
            ->where([Attribute::ID => $remainingIds])
            ->order([])
            ->limit(null, null)
            ->build();

        $readableIdSet = [];

        foreach ($this->entityManager->getRDBRepository($targetEntityType)->clone($readableQuery)->find() as $row) {
            $readableIdSet[$row->getId()] = true;
        }

        foreach ($remainingIds as $id) {
            if (!isset($readableIdSet[$id])) {
                throw new Forbidden("No read access to linked '$linkPrefix' record.");
            }
        }
    }

    /**
     * @param array<string, true> $collected
     * @throws BadRequest
     * @throws Forbidden
     */
    private function collectExplicitLinkIdsRecursive(Item $item, string $linkPrefix, array &$collected): void
    {
        $type = $item->getType();

        if (in_array($type, [Type::AND, Type::OR], true)) {
            $value = $item->getValue();

            if (!is_array($value)) {
                throw new BadRequest("Malformed 'where' clause.");
            }

            foreach ($value as $subRaw) {
                $this->collectExplicitLinkIdsRecursive($this->normalizeSubWhereItem($subRaw), $linkPrefix, $collected);
            }

            return;
        }

        if (in_array($type, [Type::NOT, Type::SUBQUERY_IN, Type::SUBQUERY_NOT_IN], true)) {
            foreach ($this->extractNestedWhereItems($item->getValue()) as $subItem) {
                $this->collectExplicitLinkIdsRecursive($subItem, $linkPrefix, $collected);
            }

            return;
        }

        if (
            !in_array(
                $type,
                [Type::IS_LINKED_WITH, Type::IS_NOT_LINKED_WITH, Type::IS_LINKED_WITH_ALL],
                true
            )
        ) {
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

        $val = $item->getValue();

        if (is_string($val)) {
            if ($val === '') {
                throw new Forbidden("Invalid linked '$linkPrefix' ID value.");
            }

            $collected[$val] = true;

            return;
        }

        if (!is_array($val) || $val === []) {
            throw new Forbidden("Invalid linked '$linkPrefix' ID value.");
        }

        foreach ($val as $entry) {
            if (!is_string($entry) || $entry === '') {
                throw new Forbidden("Invalid linked '$linkPrefix' ID value.");
            }

            $collected[$entry] = true;
        }
    }

    /**
     * Return true when every leaf in $where referencing $linkPrefix is a top-level
     * IS_LINKED_WITH_ANY (isLinked) predicate on the bare link (no link.<attr> property filters
     * and not inside OR / NOT / SUBQUERY_NOT_IN).
     *
     * @param string[] $targets
     * @param string[] $prefixes
     * @throws BadRequest
     */
    private function isPureIsLinkedOnly(
        Item $where,
        string $linkPrefix,
        array $targets,
        array $prefixes,
    ): bool {
        $hasMatch = false;

        return $this->checkPureIsLinkedRecursive($where, $linkPrefix, $targets, $prefixes, false, $hasMatch) && $hasMatch;
    }

    /**
     * @param string[] $targets
     * @param string[] $prefixes
     * @throws BadRequest
     */
    private function checkPureIsLinkedRecursive(
        Item $item,
        string $linkPrefix,
        array $targets,
        array $prefixes,
        bool $insideDisjunctiveOrNegated,
        bool &$hasMatch,
    ): bool {
        $type = $item->getType();

        if ($type === Type::AND) {
            $value = $item->getValue();

            if (!is_array($value)) {
                throw new BadRequest("Malformed 'where' clause.");
            }

            foreach ($value as $subRaw) {
                if (
                    !$this->checkPureIsLinkedRecursive(
                        $this->normalizeSubWhereItem($subRaw),
                        $linkPrefix,
                        $targets,
                        $prefixes,
                        $insideDisjunctiveOrNegated,
                        $hasMatch,
                    )
                ) {
                    return false;
                }
            }

            return true;
        }

        if ($type === Type::OR) {
            $value = $item->getValue();

            if (!is_array($value)) {
                throw new BadRequest("Malformed 'where' clause.");
            }

            foreach ($value as $subRaw) {
                if (
                    !$this->checkPureIsLinkedRecursive(
                        $this->normalizeSubWhereItem($subRaw),
                        $linkPrefix,
                        $targets,
                        $prefixes,
                        true,
                        $hasMatch,
                    )
                ) {
                    return false;
                }
            }

            return true;
        }

        if (in_array($type, [Type::NOT, Type::SUBQUERY_IN, Type::SUBQUERY_NOT_IN], true)) {
            foreach ($this->extractNestedWhereItems($item->getValue()) as $subItem) {
                if (
                    !$this->checkPureIsLinkedRecursive(
                        $subItem,
                        $linkPrefix,
                        $targets,
                        $prefixes,
                        true,
                        $hasMatch,
                    )
                ) {
                    return false;
                }
            }

            return true;
        }

        $matched = [];
        $this->collectMatchingAttributesRecursive($item, $targets, $prefixes, $matched);

        if ($matched === []) {
            return true;
        }

        if ($insideDisjunctiveOrNegated || $type !== Type::IS_LINKED_WITH_ANY) {
            return false;
        }

        $attribute = $item->getAttribute();

        if ($attribute === null) {
            return false;
        }

        $normalized = preg_replace('/^note\./i', '', trim($attribute));

        if ($normalized !== $linkPrefix) {
            return false;
        }

        $hasMatch = true;

        return true;
    }

    /**
     * Guard Note.createdBy*, Note.modifiedBy*, and Attachment.createdBy* against
     * disjunctive/negated/match-all existence oracles when the caller is not an unrestricted SuperAdmin.
     *
     * @param string[] $targets
     * @param string[] $prefixes
     * @throws BadRequest
     * @throws Forbidden
     */
    private function checkRestrictedUserColumnOracle(
        Item $where,
        array $targets,
        array $prefixes,
        string $label,
        string $entityPrefix = 'note',
        bool $allowTopLevelNullAndNotEquals = false,
    ): void {
        if ($this->isCurrentUserSuperAdmin()) {
            return;
        }

        if (
            $this->whereContainsAuthorOraclePattern(
                $where,
                $targets,
                $prefixes,
                $entityPrefix,
                false,
                $allowTopLevelNullAndNotEquals,
            )
        ) {
            throw new Forbidden("Forbidden existence-oracle filter on '$label'.");
        }
    }

    /**
     * @param string[] $targets
     * @param string[] $prefixes
     * @throws BadRequest
     * @throws Forbidden
     */
    private function checkRestrictedLinkExistenceOracle(
        Item $where,
        string $linkPrefix,
        string $targetEntityType,
        array $targets,
        array $prefixes,
    ): void {
        if ($targetEntityType === User::ENTITY_TYPE) {
            if ($this->isCurrentUserSuperAdmin()) {
                return;
            }
        } elseif (
            $this->canReadScope($targetEntityType) &&
            $this->acl &&
            $this->acl->getLevel($targetEntityType, Table::ACTION_READ) === Table::LEVEL_ALL
        ) {
            return;
        }

        if ($this->whereContainsLinkOraclePattern($where, $targets, $prefixes, 'note', false)) {
            throw new Forbidden("Forbidden existence-oracle filter on '$linkPrefix'.");
        }
    }

    /**
     * @param string[] $targets
     * @param string[] $prefixes
     * @throws BadRequest
     * @throws Forbidden
     */
    private function checkRestrictedAttachmentAuthorOracle(
        Item $where,
        array $targets,
        array $prefixes,
    ): void {
        if ($this->isCurrentUserSuperAdmin()) {
            return;
        }

        if ($this->whereContainsAuthorOraclePattern($where, $targets, $prefixes, 'note', false)) {
            throw new Forbidden("Forbidden existence-oracle filter on 'attachments.createdBy'.");
        }
    }

    /**
     * Detect filter patterns that combine with an outer NOT EXISTS link guard to create a
     * 1-bit existence oracle on restricted links: any matching link leaf inside OR / NOT /
     * SUBQUERY_NOT_IN, or using isNotLinked / isNull.
     *
     * @param string[] $targets
     * @param string[] $prefixes
     * @throws BadRequest
     */
    private function whereContainsLinkOraclePattern(
        Item $item,
        array $targets,
        array $prefixes,
        string $entityPrefix = 'note',
        bool $insideDisjunctiveOrNegated = false,
    ): bool {
        $type = $item->getType();

        if ($type === Type::AND) {
            $value = $item->getValue();

            if (!is_array($value)) {
                throw new BadRequest("Malformed 'where' clause.");
            }

            foreach ($value as $subRaw) {
                if (
                    $this->whereContainsLinkOraclePattern(
                        $this->normalizeSubWhereItem($subRaw),
                        $targets,
                        $prefixes,
                        $entityPrefix,
                        $insideDisjunctiveOrNegated,
                    )
                ) {
                    return true;
                }
            }

            return false;
        }

        if ($type === Type::OR) {
            $value = $item->getValue();

            if (!is_array($value)) {
                throw new BadRequest("Malformed 'where' clause.");
            }

            foreach ($value as $subRaw) {
                if (
                    $this->whereContainsLinkOraclePattern(
                        $this->normalizeSubWhereItem($subRaw),
                        $targets,
                        $prefixes,
                        $entityPrefix,
                        true,
                    )
                ) {
                    return true;
                }
            }

            return false;
        }

        if (in_array($type, [Type::NOT, Type::SUBQUERY_NOT_IN, Type::SUBQUERY_IN], true)) {
            foreach ($this->extractNestedWhereItems($item->getValue()) as $subItem) {
                if ($this->whereContainsLinkOraclePattern($subItem, $targets, $prefixes, $entityPrefix, true)) {
                    return true;
                }
            }

            return false;
        }

        $matched = [];
        $this->collectMatchingAttributesRecursive($item, $targets, $prefixes, $matched, $entityPrefix);

        if ($matched === []) {
            return false;
        }

        if ($insideDisjunctiveOrNegated) {
            return true;
        }

        $blockWildcards = false;

        foreach ($matched as $attr) {
            if (
                str_ends_with($attr, '.id') ||
                in_array($attr, ['users', 'usersIds', 'teams', 'teamsIds', 'portals', 'portalsIds'], true)
            ) {
                $blockWildcards = true;

                break;
            }
        }

        return $this->isNegativeOrNullableWhereItem($item, blockIsNotNull: false, blockWildcards: $blockWildcards);
    }

    /**
     * @param string[] $targets
     * @param string[] $prefixes
     * @throws BadRequest
     */
    private function whereContainsAuthorOraclePattern(
        Item $item,
        array $targets,
        array $prefixes,
        string $entityPrefix = 'note',
        bool $insideDisjunctiveOrNegated = false,
        bool $allowTopLevelNullAndNotEquals = false,
    ): bool {
        $type = $item->getType();

        if ($type === Type::AND) {
            $value = $item->getValue();

            if (!is_array($value)) {
                throw new BadRequest("Malformed 'where' clause.");
            }

            foreach ($value as $subRaw) {
                if (
                    $this->whereContainsAuthorOraclePattern(
                        $this->normalizeSubWhereItem($subRaw),
                        $targets,
                        $prefixes,
                        $entityPrefix,
                        $insideDisjunctiveOrNegated,
                        $allowTopLevelNullAndNotEquals,
                    )
                ) {
                    return true;
                }
            }

            return false;
        }

        if ($type === Type::OR) {
            $value = $item->getValue();

            if (!is_array($value)) {
                throw new BadRequest("Malformed 'where' clause.");
            }

            foreach ($value as $subRaw) {
                if (
                    $this->whereContainsAuthorOraclePattern(
                        $this->normalizeSubWhereItem($subRaw),
                        $targets,
                        $prefixes,
                        $entityPrefix,
                        true,
                        $allowTopLevelNullAndNotEquals,
                    )
                ) {
                    return true;
                }
            }

            return false;
        }

        if (in_array($type, [Type::NOT, Type::SUBQUERY_NOT_IN, Type::SUBQUERY_IN], true)) {
            foreach ($this->extractNestedWhereItems($item->getValue()) as $subItem) {
                if (
                    $this->whereContainsAuthorOraclePattern(
                        $subItem,
                        $targets,
                        $prefixes,
                        $entityPrefix,
                        true,
                        $allowTopLevelNullAndNotEquals,
                    )
                ) {
                    return true;
                }
            }

            return false;
        }

        $matched = [];
        $this->collectMatchingAttributesRecursive($item, $targets, $prefixes, $matched, $entityPrefix);

        if ($matched === []) {
            return false;
        }

        if ($insideDisjunctiveOrNegated) {
            return true;
        }

        if (
            $allowTopLevelNullAndNotEquals &&
            array_diff($matched, ['createdBy', 'createdById']) === [] &&
            (
                $type === Type::IS_NULL ||
                ($type === Type::NOT_EQUALS && is_string($item->getValue()))
            )
        ) {
            return false;
        }

        $blockWildcards = false;

        foreach ($matched as $attr) {
            if (
                str_ends_with($attr, '.id') ||
                in_array(
                    $attr,
                    [
                        'createdBy',
                        'createdById',
                        'modifiedBy',
                        'modifiedById',
                        'attachments.createdBy',
                        'attachments.createdById',
                    ],
                    true
                )
            ) {
                $blockWildcards = true;

                break;
            }
        }

        return $this->isNegativeOrNullableWhereItem($item, blockIsNotNull: true, blockWildcards: $blockWildcards);
    }

    private function isNegativeOrNullableWhereItem(
        Item $item,
        bool $blockIsNotNull,
        bool $blockWildcards = false,
    ): bool {
        $type = $item->getType();

        if (in_array($type, [Type::EQUALS, Type::IN, Type::ON], true)) {
            $value = $item->getValue();

            if (is_string($value)) {
                return false;
            }

            if (is_array($value) && $value !== []) {
                foreach ($value as $entry) {
                    if (!is_string($entry)) {
                        return true;
                    }
                }

                return false;
            }

            return true;
        }

        if (in_array($type, [Type::LIKE, Type::CONTAINS, Type::STARTS_WITH, Type::ENDS_WITH], true)) {
            if ($blockWildcards) {
                return true;
            }

            $val = $item->getValue();

            return !is_string($val) || $val === '' || trim($val, '%_') === '';
        }

        if (in_array($type, [Type::ARRAY_ANY_OF, Type::ARRAY_ALL_OF], true)) {
            return !$this->hasExplicitNonEmptyStringIds($item->getValue());
        }

        if ($type === 'isUserFromTeams') {
            return !$this->hasExplicitNonEmptyStringIds($item->getValue());
        }

        if (!$blockIsNotNull) {
            if ($type === Type::IS_LINKED_WITH_ANY) {
                return false;
            }

            if (in_array($type, [Type::IS_LINKED_WITH, Type::IS_LINKED_WITH_ALL], true)) {
                return !$this->hasExplicitNonEmptyStringIds($item->getValue());
            }
        }

        // Fail-closed: reject all negative, nullable, range, date-range, array-existence,
        // boolean match-all, ANY/EVER/NONE, EXPRESSION, and unknown operators.
        return true;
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
    private function checkUserFromTeamsWhereAccess(
        Item $item,
        string $linkPrefix,
        string $entityPrefix = 'note',
    ): void {
        $type = $item->getType();

        if (in_array($type, [Type::AND, Type::OR], true)) {
            $value = $item->getValue();

            if (!is_array($value)) {
                throw new BadRequest("Malformed 'where' clause.");
            }

            foreach ($value as $subRaw) {
                $this->checkUserFromTeamsWhereAccess($this->normalizeSubWhereItem($subRaw), $linkPrefix, $entityPrefix);
            }

            return;
        }

        if (in_array($type, [Type::NOT, Type::SUBQUERY_IN, Type::SUBQUERY_NOT_IN], true)) {
            foreach ($this->extractNestedWhereItems($item->getValue()) as $subItem) {
                $this->checkUserFromTeamsWhereAccess($subItem, $linkPrefix, $entityPrefix);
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

        $normalized = preg_replace('/^' . preg_quote($entityPrefix, '/') . '\./i', '', trim($attribute));

        if ($normalized !== $linkPrefix) {
            return;
        }

        if (!$this->acl) {
            throw new Forbidden("Forbidden link '$linkPrefix' in where.");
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
            in_array('teamsIds', $userForbiddenAttrs, true) ||
            in_array('teams', $userForbiddenLinks, true) ||
            in_array('users', $teamForbiddenLinks, true) ||
            !$this->acl->checkField(User::ENTITY_TYPE, 'teams', Table::ACTION_READ)
        ) {
            throw new Forbidden("Forbidden link '$linkPrefix' in where.");
        }

        $val = $item->getValue();
        /** @var array<string, true> $teamIdSet */
        $teamIdSet = [];

        if (is_string($val)) {
            if ($val === '') {
                throw new Forbidden("Invalid 'isUserFromTeams' team ID value.");
            }

            $teamIdSet[$val] = true;
        } elseif (is_array($val) && $val !== []) {
            foreach ($val as $entry) {
                if (!is_string($entry) || $entry === '') {
                    throw new Forbidden("Invalid 'isUserFromTeams' team ID value.");
                }

                $teamIdSet[$entry] = true;
            }
        } else {
            throw new Forbidden("Invalid 'isUserFromTeams' team ID value.");
        }

        try {
            $teamReadLevel = $this->acl->getLevel(Team::ENTITY_TYPE, Table::ACTION_READ);
        } catch (AclNotImplemented) {
            throw new Forbidden("No read access to team in 'isUserFromTeams'.");
        }

        if ($teamReadLevel === Table::LEVEL_NO) {
            throw new Forbidden("No read access to team in 'isUserFromTeams'.");
        }

        if ($teamReadLevel !== Table::LEVEL_ALL) {
            if (!$this->isValidRdbEntityType(Team::ENTITY_TYPE)) {
                throw new Forbidden("No read access to team in 'isUserFromTeams'.");
            }

            $uniqueTeamIds = array_map('strval', array_keys($teamIdSet));
            $teamSelectBuilder = $this->selectBuilderFactory
                ->create()
                ->from(Team::ENTITY_TYPE);

            if ($this->currentUser !== null) {
                $teamSelectBuilder->forUser($this->currentUser);
            }

            $readableQuery = $teamSelectBuilder
                ->withAccessControlFilter()
                ->buildQueryBuilder()
                ->select([Attribute::ID])
                ->where([Attribute::ID => $uniqueTeamIds])
                ->order([])
                ->limit(null, null)
                ->build();

            $readableSet = [];

            foreach ($this->entityManager->getRDBRepository(Team::ENTITY_TYPE)->clone($readableQuery)->find() as $row) {
                $readableSet[$row->getId()] = true;
            }

            foreach ($uniqueTeamIds as $tid) {
                if (!isset($readableSet[$tid])) {
                    throw new Forbidden("No read access to team in 'isUserFromTeams'.");
                }
            }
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
            throw new Forbidden("Forbidden link '$linkPrefix' in where.");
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
            throw new Forbidden("Forbidden link '$linkPrefix' in where.");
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

    private function canReadAllEmailActors(): bool
    {
        if (!$this->canReadAllUsers() || $this->acl === null) {
            return false;
        }

        /** @var array<string, true> $scopeMap */
        $scopeMap = [
            'Contact' => true,
            'Lead' => true,
            'Account' => true,
            'Target' => true,
        ];

        $defaultOrder = $this->config?->get('emailAddressEntityLookupDefaultOrder');

        if (is_array($defaultOrder)) {
            foreach ($defaultOrder as $scope) {
                if (is_string($scope) && $scope !== '' && $scope !== User::ENTITY_TYPE) {
                    $scopeMap[$scope] = true;
                }
            }
        }

        $allEntityDefs = $this->metadata?->get(['entityDefs']);

        if (is_array($allEntityDefs)) {
            foreach ($allEntityDefs as $scope => $defs) {
                if (!is_string($scope) || $scope === '' || $scope === User::ENTITY_TYPE || !is_array($defs)) {
                    continue;
                }

                $fields = $defs['fields'] ?? null;

                if (!is_array($fields)) {
                    continue;
                }

                foreach ($fields as $fieldDef) {
                    if (is_array($fieldDef) && ($fieldDef['type'] ?? null) === 'email') {
                        $scopeMap[$scope] = true;

                        break;
                    }
                }
            }
        }

        foreach (array_keys($scopeMap) as $scope) {
            try {
                if (!$this->acl->checkScope($scope, Table::ACTION_READ)) {
                    return false;
                }
            } catch (AclNotImplemented) {
                return false;
            }

            if ($this->acl->getLevel($scope, Table::ACTION_READ) !== Table::LEVEL_ALL) {
                return false;
            }

            $forbiddenFields = $this->acl->getScopeForbiddenFieldList($scope, Table::ACTION_READ);
            $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList($scope, Table::ACTION_READ);
            $forbiddenLinks = $this->acl->getScopeForbiddenLinkList($scope, Table::ACTION_READ);

            if (in_array('emailAddresses', $forbiddenLinks, true)) {
                return false;
            }

            foreach (['name', 'emailAddress', 'emailAddressData', 'emailAddresses'] as $field) {
                if (
                    in_array($field, $forbiddenFields, true) ||
                    in_array($field, $forbiddenAttrs, true)
                ) {
                    return false;
                }
            }

            if (
                !$this->acl->checkField($scope, 'name', Table::ACTION_READ) ||
                !$this->acl->checkField($scope, 'emailAddress', Table::ACTION_READ)
            ) {
                return false;
            }

            $scopeFields = is_array($allEntityDefs) && isset($allEntityDefs[$scope]['fields']) && is_array($allEntityDefs[$scope]['fields'])
                ? $allEntityDefs[$scope]['fields']
                : [];

            $isPersonName = isset($scopeFields['name']) &&
                is_array($scopeFields['name']) &&
                ($scopeFields['name']['type'] ?? null) === 'personName';

            foreach (['firstName', 'middleName', 'lastName'] as $part) {
                if (!$isPersonName && !isset($scopeFields[$part])) {
                    continue;
                }

                if (
                    in_array($part, $forbiddenFields, true) ||
                    in_array($part, $forbiddenAttrs, true) ||
                    !$this->acl->checkField($scope, $part, Table::ACTION_READ)
                ) {
                    return false;
                }
            }
        }

        return true;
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

        if (!$this->canReadUserName()) {
            return false;
        }

        foreach (['userName', 'emailAddress', 'emailAddressData', 'emailAddresses'] as $field) {
            if (
                in_array($field, $forbiddenFields, true) ||
                in_array($field, $forbiddenAttrs, true)
            ) {
                return false;
            }
        }

        return $this->acl->checkField(User::ENTITY_TYPE, 'userName', Table::ACTION_READ) &&
            $this->acl->checkField(User::ENTITY_TYPE, 'emailAddress', Table::ACTION_READ);
    }

    private function canReadEmailAttachments(): bool
    {
        return $this->canReadEmailAttachmentsField() &&
            $this->acl !== null &&
            $this->acl->getLevel(Email::ENTITY_TYPE, Table::ACTION_READ) === Table::LEVEL_ALL;
    }

    private function canReadEmailAttachmentsField(): bool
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
    private function collectMatchingAttributes(
        Item $item,
        array $targets,
        array $prefixes = [],
        string $entityPrefix = 'note',
    ): array {
        $matched = [];
        $this->collectMatchingAttributesRecursive($item, $targets, $prefixes, $matched, $entityPrefix);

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
        string $entityPrefix = 'note',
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

                $this->collectMatchingAttributesRecursive($subItem, $targets, $prefixes, $matched, $entityPrefix);
            }

            return;
        }

        if (in_array($type, [Type::NOT, Type::SUBQUERY_IN, Type::SUBQUERY_NOT_IN], true)) {
            $value = $item->getValue();

            if ($value instanceof Item) {
                $this->collectMatchingAttributesRecursive($value, $targets, $prefixes, $matched, $entityPrefix);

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

                $this->collectMatchingAttributesRecursive($subItem, $targets, $prefixes, $matched, $entityPrefix);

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

                $this->collectMatchingAttributesRecursive($subItem, $targets, $prefixes, $matched, $entityPrefix);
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

        $prefixPattern = '/^' . preg_quote($entityPrefix, '/') . '\./i';

        foreach ($candidates as $candidate) {
            $normalized = preg_replace($prefixPattern, '', trim($candidate));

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
