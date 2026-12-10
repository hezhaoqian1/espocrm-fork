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

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Name\Field;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item;
use Espo\Core\Select\Where\Item\Type as WhereItemType;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Where\OrGroup;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryComposer\Util as QueryUtil;
use InvalidArgumentException;

class QueryHelper
{
    private const string EMAIL_FIELD_BODY = 'body';
    private const string EMAIL_FIELD_BODY_PLAIN = 'bodyPlain';

    /** @var string[] */
    private const array FORBIDDEN_SUPER_PARENT_ATTRIBUTES = [
        'superParent',
        'superParentId',
        'superParentType',
        'superParentName',
    ];

    /** @var string[] */
    private const array NESTING_WHERE_TYPES = [
        WhereItemType::AND,
        WhereItemType::OR,
        WhereItemType::NOT,
        WhereItemType::SUBQUERY_IN,
        WhereItemType::SUBQUERY_NOT_IN,
    ];

    public function __construct(
        private EntityManager $entityManager,
        private SelectBuilderFactory $selectBuilderFactory,
        private AclManager $aclManager,
        private Helper $helper,
        private Scanner $scanner,
        private User $user,
        private UserAclManagerProvider $userAclManagerProvider,
        private Metadata $metadata,
    ) {}

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    public function buildBaseQueryBuilder(SearchParams $searchParams): SelectBuilder
    {
        $where = $searchParams->getWhere();

        $this->checkWhere($where);

        $hasTextFilter = (bool) $searchParams->getTextFilter();
        $hasWherePost = $where !== null && $this->hasWhereAttribute($where, Note::FIELD_POST);
        $textFilterSearchesPost = $hasTextFilter && $this->textFilterIncludesPost();

        $aclManager = null;
        $aclManagerResolved = false;

        $resolveAclManager = function () use (&$aclManager, &$aclManagerResolved): ?AclManager {
            if (!$aclManagerResolved) {
                $aclManagerResolved = true;
                $aclManager = $this->getUserAclManager($this->user);
            }

            return $aclManager;
        };

        if ($hasWherePost && !$this->canReadNotePost($resolveAclManager())) {
            throw new Forbidden("Forbidden attribute 'post' in where.");
        }

        $forceEmptyResult = false;
        $excludeEmailNotes = false;

        if ($textFilterSearchesPost) {
            $resolvedAclManager = $resolveAclManager();

            if (!$this->canReadNotePost($resolvedAclManager)) {
                $searchParams = $searchParams->withTextFilter(null);
                $forceEmptyResult = true;
            } elseif (!$this->canReadEmailPost($resolvedAclManager)) {
                $excludeEmailNotes = true;
            }
        }

        if ($hasWherePost && !$excludeEmailNotes && !$forceEmptyResult) {
            if (!$this->canReadEmailPost($resolveAclManager())) {
                $excludeEmailNotes = true;
            }
        }

        $builder = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from(Note::ENTITY_TYPE);

        if (
            $searchParams->getWhere() ||
            $searchParams->getTextFilter() ||
            $searchParams->getPrimaryFilter() ||
            $searchParams->getBoolFilterList() !== []
        ) {
            if ($resolveAclManager() === null) {
                throw new Forbidden("ACL is not available.");
            }

            $builder = $this->selectBuilderFactory
                ->create()
                ->from(Note::ENTITY_TYPE)
                ->withComplexExpressionsForbidden()
                ->withWherePermissionCheck()
                ->withSearchParams(
                    $searchParams
                        ->withSelect(null)
                        ->withOrderBy(null)
                        ->withOrder(null)
                        ->withOffset(null)
                        ->withMaxSize(null)
                )
                ->buildQueryBuilder()
                ->order([]);
        }

        if ($this->user->isPortal()) {
            $builder->where([Note::FIELD_IS_INTERNAL => false]);
        }

        if ($forceEmptyResult) {
            $builder->where([Attribute::ID => null]);
        } elseif ($excludeEmailNotes) {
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

        $portalIdList = $this->getActivePortalIdList($user);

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
                Note::FIELD_IS_INTERNAL => false,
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

        $allBuilder = clone $baseBuilder;

        $orWhere = [
            [
                'relatedId!=' => null,
                'relatedType!=' => array_merge($onlyTeamEntityTypeList, $onlyOwnEntityTypeList),
            ],
        ];

        $orWhere[] = $super ?
            [
                'relatedId=' => null,
                'parentType!=' => array_merge($onlyTeamEntityTypeList, $onlyOwnEntityTypeList),
            ] :
            ['relatedId=' => null];

        $allBuilder->where(['OR' => $orWhere]);

        $queryList[] = $allBuilder->build();

        if ($onlyTeamEntityTypeList !== []) {
            $teamBuilder = clone $baseBuilder;

            $orWhere = [
                ['relatedType=' => $onlyTeamEntityTypeList],
            ];

            if ($super) {
                $orWhere[] = [
                    'relatedId=' => null,
                    'parentType=' => $onlyTeamEntityTypeList,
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

        if ($onlyOwnEntityTypeList !== []) {
            $ownBuilder = clone $baseBuilder;

            $orWhere = [
                ['relatedType=' => $onlyOwnEntityTypeList],
            ];

            if ($super) {
                $orWhere[] = [
                    'relatedId=' => null,
                    'parentType=' => $onlyOwnEntityTypeList,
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

        if ($this->hasWhereAttribute($where, Note::FIELD_DATA)) {
            throw new Forbidden("Not allowed 'data' attribute in where.");
        }

        foreach (self::FORBIDDEN_SUPER_PARENT_ATTRIBUTES as $attribute) {
            if ($this->hasWhereAttribute($where, $attribute)) {
                throw new Forbidden("Not allowed 'superParent' attribute in where.");
            }
        }
    }

    /**
     * @throws BadRequest
     */
    private function hasWhereAttribute(Item $item, string $attribute): bool
    {
        if ($this->hasWhereAttributeRecursive($item, $attribute)) {
            return true;
        }

        try {
            return $this->scanner->hasAttribute($item, $attribute);
        } catch (InvalidArgumentException $e) {
            throw new BadRequest($e->getMessage());
        }
    }

    /**
     * @throws BadRequest
     */
    private function hasWhereAttributeRecursive(Item $item, string $attribute): bool
    {
        if (in_array($item->getType(), self::NESTING_WHERE_TYPES, true)) {
            $value = $item->getValue();

            if (!is_array($value)) {
                throw new BadRequest("Bad where item.");
            }

            foreach ($value as $subRaw) {
                if (!is_array($subRaw)) {
                    throw new BadRequest("Bad where item.");
                }

                try {
                    $subItem = Item::fromRaw($subRaw);
                } catch (InvalidArgumentException $e) {
                    throw new BadRequest($e->getMessage());
                }

                if ($this->hasWhereAttributeRecursive($subItem, $attribute)) {
                    return true;
                }
            }

            return false;
        }

        $itemAttribute = $item->getAttribute();

        if ($itemAttribute === null || $itemAttribute === '') {
            return false;
        }

        if ($itemAttribute === $attribute) {
            return true;
        }

        foreach (QueryUtil::getAllAttributesFromComplexExpression($itemAttribute) as $arg) {
            $trimmed = trim($arg);

            if ($trimmed === $attribute || str_ends_with($trimmed, '.' . $attribute)) {
                return true;
            }
        }

        return false;
    }

    private function textFilterIncludesPost(): bool
    {
        /** @var mixed $fields */
        $fields = $this->metadata->get(['entityDefs', Note::ENTITY_TYPE, 'collection', 'textFilterFields']);

        if (!is_array($fields)) {
            return true;
        }

        return in_array(Note::FIELD_POST, $fields, true);
    }

    private function getUserAclManager(User $user): ?AclManager
    {
        try {
            return $this->userAclManagerProvider->get($user);
        } catch (NotAvailable) {
            return null;
        }
    }

    private function canReadNotePost(?AclManager $aclManager): bool
    {
        if (!$aclManager) {
            return false;
        }

        if (!$aclManager->checkField($this->user, Note::ENTITY_TYPE, Note::FIELD_POST)) {
            return false;
        }

        return !in_array(
            Note::FIELD_POST,
            $aclManager->getScopeForbiddenAttributeList($this->user, Note::ENTITY_TYPE),
            true
        );
    }

    private function canReadEmailPost(?AclManager $aclManager): bool
    {
        if (!$aclManager) {
            return false;
        }

        if (!$aclManager->tryCheck($this->user, Email::ENTITY_TYPE, Table::ACTION_READ)) {
            return false;
        }

        if (
            !$aclManager->checkField($this->user, Email::ENTITY_TYPE, self::EMAIL_FIELD_BODY) ||
            !$aclManager->checkField($this->user, Email::ENTITY_TYPE, self::EMAIL_FIELD_BODY_PLAIN)
        ) {
            return false;
        }

        $forbiddenAttributes = $aclManager->getScopeForbiddenAttributeList($this->user, Email::ENTITY_TYPE);

        return
            !in_array(self::EMAIL_FIELD_BODY, $forbiddenAttributes, true) &&
            !in_array(self::EMAIL_FIELD_BODY_PLAIN, $forbiddenAttributes, true);
    }

    /**
     * @return string[]
     */
    private function getActivePortalIdList(User $user): array
    {
        if (!$user->hasId()) {
            return [];
        }

        $relationQuery = $this->entityManager
            ->getRDBRepository(User::ENTITY_TYPE)
            ->getRelation($user, User::LINK_PORTALS)
            ->select([Attribute::ID])
            ->where(['isActive' => true]);

        $portalId = $user->getPortalId();

        if ($portalId !== null && $portalId !== '') {
            $relationQuery->where([Attribute::ID => $portalId]);
        }

        $activePortals = $relationQuery->find();

        $portalIdList = [];

        foreach ($activePortals as $portal) {
            $portalIdList[] = $portal->getId();
        }

        return $portalIdList;
    }
}
