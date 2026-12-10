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
use Espo\ORM\QueryComposer\Util as QueryComposerUtil;
use InvalidArgumentException;

class QueryHelper implements Di\AclAware
{
    use Di\AclSetter;
    public function __construct(
        private EntityManager $entityManager,
        private SelectBuilderFactory $selectBuilderFactory,
        private AclManager $aclManager,
        private Helper $helper,
        private Scanner $scanner,
    ) {}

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
                $this->checkCreatedByWhereFieldAccess($createdByAttrs);

                if (!$this->canReadEmailFrom() || !$this->canReadAllUsers()) {
                    $builder->where([
                        Note::FIELD_TYPE . '!=' => Note::TYPE_EMAIL_SENT,
                    ]);
                }

                if (!$this->canReadUserScope()) {
                    $systemUsersQuery = SelectBuilder::create()
                        ->from(User::ENTITY_TYPE)
                        ->select([Attribute::ID])
                        ->where(['type' => User::TYPE_SYSTEM])
                        ->build();

                    $builder->where(
                        OrGroup::create(
                            Expr::isNull(Expr::column('createdById')),
                            Cond::in(Expr::column('createdById'), $systemUsersQuery),
                        )
                    );
                } elseif ($this->acl && !$this->acl->checkAdmin()) {
                    $readableUsersQuery = $this->selectBuilderFactory
                        ->create()
                        ->from(User::ENTITY_TYPE)
                        ->withAccessControlFilter()
                        ->buildQueryBuilder()
                        ->select([Attribute::ID])
                        ->build();

                    $systemUsersQuery = SelectBuilder::create()
                        ->from(User::ENTITY_TYPE)
                        ->select([Attribute::ID])
                        ->where(['type' => User::TYPE_SYSTEM])
                        ->build();

                    $builder->where(
                        OrGroup::create(
                            Cond::in(Expr::column('createdById'), $readableUsersQuery),
                            Expr::isNull(Expr::column('createdById')),
                            Cond::in(Expr::column('createdById'), $systemUsersQuery),
                        )
                    );
                }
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

    private function canReadUserScope(): bool
    {
        if (!$this->acl) {
            return false;
        }

        try {
            return $this->acl->checkScope(User::ENTITY_TYPE, Table::ACTION_READ);
        } catch (AclNotImplemented) {
            return false;
        }
    }

    private function canReadUserName(): bool
    {
        if (!$this->acl || !$this->canReadUserScope()) {
            return false;
        }

        $forbiddenFields = $this->acl->getScopeForbiddenFieldList(User::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList(User::ENTITY_TYPE, Table::ACTION_READ);

        foreach (['name', 'firstName', 'middleName', 'lastName', 'userName'] as $field) {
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
    private function checkCreatedByWhereFieldAccess(array $attributes): void
    {
        if (!$this->acl) {
            return;
        }

        $forbiddenFields = $this->acl->getScopeForbiddenFieldList(User::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList(User::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenLinks = $this->acl->getScopeForbiddenLinkList(User::ENTITY_TYPE, Table::ACTION_READ);

        foreach ($attributes as $attr) {
            if ($attr === 'createdById') {
                continue;
            }

            if ($attr === 'createdByGender' || $attr === 'createdBy.gender') {
                if (!$this->canReadUserGender()) {
                    throw new Forbidden("Forbidden attribute '$attr' in where.");
                }

                continue;
            }

            if ($attr === 'createdByName' || $attr === 'createdBy') {
                if (!$this->canReadUserName()) {
                    throw new Forbidden("Forbidden attribute '$attr' in where.");
                }

                continue;
            }

            if (!str_starts_with($attr, 'createdBy.')) {
                continue;
            }

            $subAttr = substr($attr, strlen('createdBy.'));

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
