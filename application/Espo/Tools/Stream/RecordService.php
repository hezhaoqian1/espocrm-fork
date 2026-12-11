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

namespace Espo\Tools\Stream;

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Permission;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Name\Field;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item;
use Espo\Entities\Attachment;
use Espo\ORM\Collection;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\Entities\User;
use Espo\Entities\Note;
use Espo\Entities\Email;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryComposer\Util as QueryUtil;
use Espo\Tools\Stream\RecordService\Helper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use RuntimeException;

class RecordService
{
    private const int PINNED_MAX_SIZE = 100;

    public function __construct(
        private EntityManager $entityManager,
        private User $user,
        private Acl $acl,
        private NoteAccessControl $noteAccessControl,
        private Helper $helper,
        private QueryHelper $queryHelper,
        private MassNotePreparator $massNotePreparator,
        private SelectBuilderFactory $selectBuilderFactory,
    ) {}

    /**
     * Find a record stream records.
     *
     * @return RecordCollection<Note>
     * @throws Forbidden
     * @throws BadRequest
     * @throws NotFound
     */
    public function find(string $scope, string $id, SearchParams $searchParams): RecordCollection
    {
        $this->checkAccess($scope, $id);

        return $this->findInternal($scope, $id, $searchParams);
    }

    /**
     * Find a record stream records.
     *
     * @return RecordCollection<Note>
     * @throws Forbidden
     * @throws BadRequest
     * @throws NotFound
     */
    public function findUpdates(string $scope, string $id, SearchParams $searchParams): RecordCollection
    {
        if ($this->user->isPortal()) {
            throw new Forbidden();
        }

        if ($this->acl->getPermissionLevel(Acl\Permission::AUDIT) !== Table::LEVEL_YES) {
            throw new Forbidden();
        }

        $entity = $this->entityManager->getEntityById($scope, $id);

        if (!$entity) {
            throw new NotFound();
        }

        if (!$this->acl->checkEntityRead($entity)) {
            throw new Forbidden();
        }

        if ($entity instanceof User && !$this->user->isEffectiveAdmin()) {
            throw new Forbidden();
        }

        $searchParams = $searchParams->withPrimaryFilter('updates');

        return $this->findInternal($scope, $id, $searchParams);
    }

    /**
     * Get pinned notes.
     *
     * @return Collection<Note>
     * @throws Forbidden
     * @throws BadRequest
     * @throws NotFound
     */
    public function getPinned(string $scope, string $id): Collection
    {
        $this->checkAccess($scope, $id);

        $builder = $this->queryHelper->buildBaseQueryBuilder(SearchParams::create());

        $where = [
            'parentType' => $scope,
            'parentId' => $id,
            'isPinned' => true,
        ];

        if ($this->user->isPortal()) {
            $where[] = ['isInternal' => false];
        }

        $this->applyPortalAccess($builder, $where);
        $this->applyAccess($builder, $id, $scope, $where);
        $this->applyIgnore($where);

        $builder->where($where);

        $builder
            ->limit(0, self::PINNED_MAX_SIZE)
            ->order('number', 'DESC');

        $collection = $this->entityManager
            ->getRDBRepositoryByClass(Note::class)
            ->clone($builder->build())
            ->find();

        foreach ($collection as $item) {
            $this->prepareNote($item, $scope, $id);
        }

        $this->noteAccessControl->applyCollection($collection, $this->user);

        $this->massNotePreparator->prepare($collection);

        return $collection;
    }

    /**
     * Find a record stream records.
     *
     * @return RecordCollection<Note>
     * @throws Forbidden
     * @throws BadRequest
     */
    private function findInternal(string $scope, string $id, SearchParams $searchParams): RecordCollection
    {
        $builder = $this->prepareSelectBuilder($scope, $id, $searchParams);

        $offset = $searchParams->getOffset();
        $maxSize = $searchParams->getMaxSize();

        $countBuilder = clone $builder;

        $builder
            ->limit($offset ?? 0, $maxSize)
            ->order('number', 'DESC');

        $collection = $this->entityManager
            ->getRDBRepositoryByClass(Note::class)
            ->clone($builder->build())
            ->find();

        foreach ($collection as $e) {
            $this->prepareNote($e, $scope, $id);
        }

        $this->noteAccessControl->applyCollection($collection, $this->user);

        $this->massNotePreparator->prepare($collection);

        $count = $this->entityManager
            ->getRDBRepositoryByClass(Note::class)
            ->clone($countBuilder->build())
            ->count();

        return RecordCollection::create($collection, $count);
    }

    /**
     * @param array<string|int, mixed> $where
     */
    private function applyAccess(
        SelectBuilder $builder,
        string $id,
        string $scope,
        array &$where
    ): void {

        if ($this->user->isPortal()) {
            return;
        }

        $onlyTeamEntityTypeList = $this->helper->getOnlyTeamEntityTypeList($this->user);
        $onlyOwnEntityTypeList = $this->helper->getOnlyOwnEntityTypeList($this->user);

        if (
            !count($onlyTeamEntityTypeList) &&
            !count($onlyOwnEntityTypeList)
        ) {
            return;
        }

        $builder
            ->distinct()
            ->leftJoin(Field::TEAMS)
            ->leftJoin('users');

        $where[] = [
            'OR' => [
                'OR' => [
                    [
                        'relatedId!=' => null,
                        'relatedType!=' => array_merge(
                            $onlyTeamEntityTypeList,
                            $onlyOwnEntityTypeList,
                        ),
                    ],
                    [
                        'relatedId=' => null,
                        'superParentId' => $id,
                        'superParentType' => $scope,
                        'parentId!=' => null,
                        'parentType!=' => array_merge(
                            $onlyTeamEntityTypeList,
                            $onlyOwnEntityTypeList,
                        ),
                    ],
                    [
                        'relatedId=' => null,
                        'parentType=' => $scope,
                        'parentId=' => $id,
                    ]
                ],
                [
                    'OR' => [
                        [
                            'relatedId!=' => null,
                            'relatedType=' => $onlyTeamEntityTypeList,
                        ],
                        [
                            'relatedId=' => null,
                            'parentType=' => $onlyTeamEntityTypeList,
                        ]
                    ],
                    [
                        'OR' => [
                            'teamsMiddle.teamId' => $this->user->getTeamIdList(),
                            'usersMiddle.userId' => $this->user->getId(),
                        ]
                    ]
                ],
                [
                    'OR' => [
                        [
                            'relatedId!=' => null,
                            'relatedType=' => $onlyOwnEntityTypeList,
                        ],
                        [
                            'relatedId=' => null,
                            'parentType=' => $onlyOwnEntityTypeList,
                        ]
                    ],
                    'usersMiddle.userId' => $this->user->getId(),
                ]
            ]
        ];
    }

    /**
     * @param array<string|int, mixed> $where
     */
    private function applyIgnore(array &$where): void
    {
        $ignoreScopeList = $this->helper->getIgnoreScopeList($this->user, true);
        $ignoreRelatedScopeList = $this->helper->getIgnoreScopeList($this->user);

        if ($ignoreRelatedScopeList === []) {
            return;
        }

        $where[] = [
            'OR' => [
                'relatedType' => null,
                'relatedType!=' => $ignoreRelatedScopeList,
            ]
        ];

        $where[] = [
            'OR' => [
                'parentType' => null,
                'parentType!=' => $ignoreScopeList,
            ]
        ];

        if (!in_array(Email::ENTITY_TYPE, $ignoreRelatedScopeList)) {
            return;
        }

        $where[] = [
            'type!=' => [
                Note::TYPE_EMAIL_RECEIVED,
                Note::TYPE_EMAIL_SENT,
            ]
        ];
    }

    /**
     * @param array<string|int, mixed> $where
     */
    private function applyPortalAccess(SelectBuilder $builder, array &$where): void
    {
        if (!$this->user->isPortal()) {
            return;
        }

        $orGroup = [
            [
                'relatedId' => null,
            ],
            [
                'relatedId!=' => null,
                'relatedType!=' => $this->helper->getNotAllEntityTypeList($this->user),
            ],
        ];

        if ($this->acl->check(Email::ENTITY_TYPE, Table::ACTION_READ)) {
            $builder->leftJoin(
                'noteUser',
                'noteUser',
                [
                    'noteUser.noteId=:' => 'id',
                    'noteUser.deleted' => false,
                    'note.relatedType' => Email::ENTITY_TYPE,
                ]
            );

            $orGroup[] = [
                'relatedId!=' => null,
                'relatedType' => Email::ENTITY_TYPE,
                'noteUser.userId' => $this->user->getId(),
            ];
        }

        $where[] = [
            'OR' => $orGroup,
        ];
    }

    private function prepareNote(Note $note, string $scope, string $id): void
    {
        if (
            $note->getType() === Note::TYPE_POST ||
            $note->getType() === Note::TYPE_EMAIL_RECEIVED ||
            $note->getType() === Note::TYPE_EMAIL_SENT
        ) {
            $note->loadAttachments();
        }

        if (
            $note->getParentId() && $note->getParentType() &&
            ($note->getParentId() !== $id || $note->getParentType() !== $scope)
        ) {
            $note->loadParentNameField(Field::PARENT);
        }

        if ($note->getRelatedId() && $note->getRelatedType()) {
            $note->loadParentNameField('related');
        }
    }

    /**
     * @throws Forbidden
     * @throws NotFound
     */
    private function checkAccess(string $scope, string $id): void
    {
        if ($scope === User::ENTITY_TYPE) {
            throw new Forbidden();
        }

        $entity = $this->entityManager->getEntityById($scope, $id);

        if (!$entity) {
            throw new NotFound("Record not found.");
        }

        if (!$this->acl->checkEntity($entity, Table::ACTION_STREAM)) {
            throw new Forbidden("No stream access.");
        }
    }

    /**
     * @return RecordCollection<Attachment>
     * @throws BadRequest
     * @throws Forbidden
     * @throws NotFound
     * @since 9.1.0
     * @internal
     */
    public function findAttachments(Entity $entity, SearchParams $searchParams): RecordCollection
    {
        $entityType = $entity->getEntityType();
        $id = $entity->getId();

        $this->checkAccess($entityType, $id);

        $searchValidation = $this->validateAttachmentsSearchParams($searchParams);
        $hasCreatedByNameWhere = $searchValidation['hasCreatedByNameWhere'];
        $hasCreatedByOrderBy = $searchValidation['hasCreatedByOrderBy'];
        $createdByOrderDirection = $searchParams->getOrder() === SearchParams::ORDER_DESC ?
            Order::DESC :
            Order::ASC;

        if ($hasCreatedByOrderBy) {
            $searchParams = $searchParams
                ->withOrderBy(null)
                ->withOrder(null);
        }

        if (!$this->canReadNoteAttachments()) {
            /** @var EntityCollection<Attachment> $emptyCollection */
            $emptyCollection = new EntityCollection([], Attachment::ENTITY_TYPE);

            return RecordCollection::create($emptyCollection, 0);
        }

        $noteBuilder = $this->prepareSelectBuilder($entityType, $id, SearchParams::create());

        if (!$this->canReadEmailAttachments()) {
            $noteBuilder
                ->where([
                    'OR' => [
                        Note::FIELD_TYPE => null,
                        Note::FIELD_TYPE . '!=' => [
                            Note::TYPE_EMAIL_RECEIVED,
                            Note::TYPE_EMAIL_SENT,
                        ],
                    ],
                ])
                ->where([
                    'OR' => [
                        'relatedType' => null,
                        'relatedType!=' => Email::ENTITY_TYPE,
                    ],
                ]);
        }

        $noteBuilder->select(['id']);

        $searchParams = $searchParams->withSelect([
            'id',
            'name',
            'type',
            'size',
            'parentType',
            'parentId',
            'createdAt',
            'createdById',
            'createdByName',
        ]);

        $attachmentQueryBuilder = $this->selectBuilderFactory
            ->create()
            ->from(Attachment::ENTITY_TYPE)
            ->withSearchParams($searchParams)
            ->withComplexExpressionsForbidden()
            ->withWherePermissionCheck()
            ->buildQueryBuilder()
            ->where(
                Condition::in(
                    Expression::column('parentId'),
                    $noteBuilder->build()
                )
            )
            ->where(['parentType' => Note::ENTITY_TYPE]);

        $forbiddenNoteFields = $this->acl->getScopeForbiddenFieldList(Note::ENTITY_TYPE);

        if ($forbiddenNoteFields !== []) {
            $attachmentQueryBuilder->where([
                'OR' => [
                    'field' => null,
                    'field!=' => $forbiddenNoteFields,
                ],
            ]);
        }

        if ($hasCreatedByNameWhere) {
            $this->applyCreatedByMandatoryUserFilter($attachmentQueryBuilder);
        }

        if ($hasCreatedByOrderBy) {
            $this->applySanitizedCreatedByOrder($attachmentQueryBuilder, $createdByOrderDirection);
        }

        $query = $attachmentQueryBuilder->build();

        $collection = $this->entityManager
            ->getRDBRepositoryByClass(Attachment::class)
            ->clone($query)
            ->find();

        $this->sanitizeAttachmentCreatedByNames($collection);

        $total = $this->entityManager
            ->getRDBRepositoryByClass(Attachment::class)
            ->clone($query)
            ->count();

        return RecordCollection::create($collection, $total);
    }

    private function canReadNoteAttachments(): bool
    {
        if (!$this->acl->checkField(Note::ENTITY_TYPE, Note::FIELD_ATTACHMENTS)) {
            return false;
        }

        $forbiddenAttributes = $this->acl->getScopeForbiddenAttributeList(Note::ENTITY_TYPE);

        return
            !in_array(Note::FIELD_ATTACHMENTS, $forbiddenAttributes, true) &&
            !in_array('attachmentsIds', $forbiddenAttributes, true);
    }

    private function canReadEmailAttachments(): bool
    {
        if (!$this->acl->tryCheck(Email::ENTITY_TYPE, Table::ACTION_READ)) {
            return false;
        }

        if (!$this->acl->checkField(Email::ENTITY_TYPE, 'attachments')) {
            return false;
        }

        $forbiddenAttributes = $this->acl->getScopeForbiddenAttributeList(Email::ENTITY_TYPE);

        return
            !in_array('attachments', $forbiddenAttributes, true) &&
            !in_array('attachmentsIds', $forbiddenAttributes, true);
    }

    private function canReadUserNameField(): bool
    {
        if (!$this->acl->tryCheck(User::ENTITY_TYPE, Table::ACTION_READ)) {
            return false;
        }

        if (!$this->acl->checkField(User::ENTITY_TYPE, Field::NAME)) {
            return false;
        }

        $forbiddenAttributes = $this->acl->getScopeForbiddenAttributeList(User::ENTITY_TYPE);

        return !in_array(Field::NAME, $forbiddenAttributes, true);
    }

    /**
     * Validates SearchParams on findAttachments() against SQL where/orderBy side-channels
     * targeting redacted User attributes (`createdByName` / `createdBy.*`).
     *
     * @return array{hasCreatedByNameWhere: bool, hasCreatedByOrderBy: bool}
     * @throws Forbidden
     */
    private function validateAttachmentsSearchParams(SearchParams $searchParams): array
    {
        $canReadAllUserNames =
            !$this->user->isPortal() &&
            $this->canReadUserNameField() &&
            (
                $this->user->isEffectiveAdmin() ||
                $this->acl->getLevel(User::ENTITY_TYPE, Table::ACTION_READ) === Table::LEVEL_ALL
            );

        $hasCreatedByNameWhere = false;
        $hasCreatedByOrderBy = false;
        $where = $searchParams->getWhere();

        if ($where !== null) {
            $this->validateAttachmentsWhereItem($where, $canReadAllUserNames, $hasCreatedByNameWhere);
        }

        $orderBy = $searchParams->getOrderBy();

        if ($orderBy !== null && $orderBy !== '') {
            $lowerOrder = strtolower(trim($orderBy));

            if (
                $lowerOrder === 'createdby' ||
                $lowerOrder === 'createdbyname' ||
                str_ends_with($lowerOrder, '.createdby') ||
                str_ends_with($lowerOrder, '.createdbyname') ||
                str_starts_with($lowerOrder, 'createdby.') ||
                str_contains($lowerOrder, '.createdby.')
            ) {
                if (
                    !$canReadAllUserNames ||
                    str_starts_with($lowerOrder, 'createdby.') ||
                    str_contains($lowerOrder, '.createdby.')
                ) {
                    throw new Forbidden("Not allowed orderBy 'createdBy'.");
                }

                $hasCreatedByOrderBy = true;
            }
        }

        return [
            'hasCreatedByNameWhere' => $hasCreatedByNameWhere,
            'hasCreatedByOrderBy' => $hasCreatedByOrderBy,
        ];
    }

    /**
     * @throws Forbidden
     */
    private function validateAttachmentsWhereItem(
        Item $item,
        bool $canReadAllUserNames,
        bool &$hasCreatedByNameWhere,
    ): void {
        $attribute = $item->getAttribute();

        if ($attribute !== null && $attribute !== '') {
            $this->validateAttachmentsWhereAttribute($attribute, $canReadAllUserNames, $hasCreatedByNameWhere);
        }

        $this->validateAttachmentsWhereValue($item->getValue(), $canReadAllUserNames, $hasCreatedByNameWhere);
    }

    /**
     * @param array<mixed> $rawItem
     * @throws Forbidden
     */
    private function validateAttachmentsWhereRaw(
        array $rawItem,
        bool $canReadAllUserNames,
        bool &$hasCreatedByNameWhere,
    ): void {
        foreach (['attribute', 'field'] as $key) {
            $attribute = $rawItem[$key] ?? null;

            if (is_string($attribute) && $attribute !== '') {
                $this->validateAttachmentsWhereAttribute($attribute, $canReadAllUserNames, $hasCreatedByNameWhere);
            }
        }

        if (array_key_exists('value', $rawItem)) {
            $this->validateAttachmentsWhereValue($rawItem['value'], $canReadAllUserNames, $hasCreatedByNameWhere);

            return;
        }

        if (
            !array_key_exists('attribute', $rawItem) &&
            !array_key_exists('field', $rawItem) &&
            !array_key_exists('type', $rawItem)
        ) {
            foreach ($rawItem as $subItem) {
                $this->validateAttachmentsWhereValue($subItem, $canReadAllUserNames, $hasCreatedByNameWhere);
            }
        }
    }

    /**
     * @throws Forbidden
     */
    private function validateAttachmentsWhereValue(
        mixed $value,
        bool $canReadAllUserNames,
        bool &$hasCreatedByNameWhere,
    ): void {
        if ($value instanceof Item) {
            $this->validateAttachmentsWhereItem($value, $canReadAllUserNames, $hasCreatedByNameWhere);

            return;
        }

        if (!is_array($value)) {
            return;
        }

        if (
            array_key_exists('attribute', $value) ||
            array_key_exists('field', $value) ||
            array_key_exists('value', $value) ||
            array_key_exists('type', $value)
        ) {
            $this->validateAttachmentsWhereRaw($value, $canReadAllUserNames, $hasCreatedByNameWhere);

            return;
        }

        foreach ($value as $subItem) {
            $this->validateAttachmentsWhereValue($subItem, $canReadAllUserNames, $hasCreatedByNameWhere);
        }
    }

    /**
     * @throws Forbidden
     */
    private function validateAttachmentsWhereAttribute(
        string $attribute,
        bool $canReadAllUserNames,
        bool &$hasCreatedByNameWhere,
    ): void {
        $trimmed = trim($attribute);
        $candidates = [$trimmed];

        foreach (QueryUtil::getAllAttributesFromComplexExpression($trimmed) as $extracted) {
            $candidates[] = trim($extracted);
        }

        foreach ($candidates as $candidate) {
            $lowerAttr = strtolower($candidate);

            if (
                str_starts_with($lowerAttr, 'createdby.') ||
                str_contains($lowerAttr, '.createdby.')
            ) {
                throw new Forbidden("Not allowed 'createdBy' relation filter in where.");
            }

            if (
                $lowerAttr === 'createdbyname' ||
                str_ends_with($lowerAttr, '.createdbyname')
            ) {
                if (!$canReadAllUserNames) {
                    throw new Forbidden("Not allowed 'createdByName' attribute in where.");
                }

                $hasCreatedByNameWhere = true;
            }
        }
    }

    private function applyCreatedByMandatoryUserFilter(SelectBuilder $builder): void
    {
        try {
            $visibleUsersSubQuery = $this->selectBuilderFactory
                ->create()
                ->from(User::ENTITY_TYPE)
                ->forUser($this->user)
                ->withAccessControlFilter()
                ->buildQueryBuilder()
                ->select([Attribute::ID])
                ->build();
        } catch (Forbidden|BadRequest|NotAvailable|NotImplemented|RuntimeException) {
            $currentUserId = $this->user->hasId() ? $this->user->getId() : null;

            if ($currentUserId !== null && $currentUserId !== '') {
                $builder->where(['createdById' => $currentUserId]);

                return;
            }

            $builder->where([Attribute::ID => null]);

            return;
        }

        $visibleCondition = Condition::in(
            Expression::column('createdById'),
            $visibleUsersSubQuery,
        );

        $currentUserId = $this->user->hasId() ? $this->user->getId() : null;

        if ($currentUserId !== null && $currentUserId !== '') {
            $builder->where(
                Condition::or(
                    Condition::equal(Expression::column('createdById'), $currentUserId),
                    $visibleCondition,
                )
            );

            return;
        }

        $builder->where($visibleCondition);
    }

    /**
     * @param Order::ASC|Order::DESC $direction
     */
    private function applySanitizedCreatedByOrder(SelectBuilder $builder, string $direction): void
    {
        $excludedTypes = [User::TYPE_SYSTEM];

        if (!$this->user->isSuperAdmin()) {
            $excludedTypes[] = User::TYPE_SUPER_ADMIN;
        }

        if (!$this->user->isEffectiveAdmin()) {
            $excludedTypes[] = User::TYPE_API;
        }

        if ($this->acl->getPermissionLevel(Permission::PORTAL) !== Table::LEVEL_YES) {
            $excludedTypes[] = User::TYPE_PORTAL;
        }

        $typeAllowedExpr = Expression::or(
            Expression::isNull(Expression::column('createdBy.type')),
            Expression::notIn(Expression::column('createdBy.type'), $excludedTypes),
        );

        $visibleParts = [
            Expression::equal(Expression::column('createdBy.deleted'), false),
            $typeAllowedExpr,
        ];

        if (!$this->user->isEffectiveAdmin()) {
            $visibleParts[] = Expression::equal(Expression::column('createdBy.isActive'), true);
        }

        $visibleExpr = Expression::and(...$visibleParts);

        $currentUserId = $this->user->hasId() ? $this->user->getId() : null;

        if ($currentUserId !== null && $currentUserId !== '') {
            $visibleExpr = Expression::or(
                Expression::equal(Expression::column('createdById'), $currentUserId),
                $visibleExpr,
            );
        }

        $firstNameOrder = Order::create(
            Expression::if($visibleExpr, Expression::column('createdBy.firstName'), Expression::value(null))
        );
        $lastNameOrder = Order::create(
            Expression::if($visibleExpr, Expression::column('createdBy.lastName'), Expression::value(null))
        );
        $idTieBreaker = Order::create(Expression::column(Attribute::ID));

        if ($direction === Order::DESC) {
            $firstNameOrder = $firstNameOrder->withDesc();
            $lastNameOrder = $lastNameOrder->withDesc();
            $idTieBreaker = $idTieBreaker->withDesc();
        } else {
            $firstNameOrder = $firstNameOrder->withAsc();
            $lastNameOrder = $lastNameOrder->withAsc();
            $idTieBreaker = $idTieBreaker->withAsc();
        }

        $builder
            ->leftJoin(Field::CREATED_BY)
            ->order([$firstNameOrder, $lastNameOrder, $idTieBreaker]);
    }

    /**
     * @param Collection<Attachment> $collection
     */
    private function sanitizeAttachmentCreatedByNames(Collection $collection): void
    {
        $currentUserId = $this->user->hasId() ? $this->user->getId() : null;

        /** @var Attachment[] $toCheck */
        $toCheck = [];
        /** @var array<string, true> $userIdSet */
        $userIdSet = [];

        foreach ($collection as $attachment) {
            if ($attachment->get('createdByName') === null) {
                continue;
            }

            $createdById = $attachment->getCreatedBy()?->getId();

            if (
                $currentUserId !== null &&
                $currentUserId !== '' &&
                $createdById === $currentUserId
            ) {
                continue;
            }

            if ($createdById === null || $createdById === '') {
                $attachment->set('createdByName', null);

                continue;
            }

            $toCheck[] = $attachment;
            $userIdSet[$createdById] = true;
        }

        if ($toCheck === []) {
            return;
        }

        if (!$this->canReadUserNameField()) {
            foreach ($toCheck as $attachment) {
                $attachment->set('createdByName', null);
            }

            return;
        }

        /** @var string[] $userIds */
        $userIds = array_map(strval(...), array_keys($userIdSet));
        $allowedNames = $this->fetchAllowedUserNames($userIds);

        foreach ($toCheck as $attachment) {
            $createdById = $attachment->getCreatedBy()?->getId();

            if ($createdById !== null && array_key_exists($createdById, $allowedNames)) {
                $attachment->set('createdByName', $allowedNames[$createdById]);

                continue;
            }

            $attachment->set('createdByName', null);
        }
    }

    /**
     * @param string[] $userIds
     * @return array<string, ?string>
     */
    private function fetchAllowedUserNames(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        try {
            $query = $this->selectBuilderFactory
                ->create()
                ->from(User::ENTITY_TYPE)
                ->forUser($this->user)
                ->withAccessControlFilter()
                ->buildQueryBuilder()
                ->select([Attribute::ID, Field::NAME])
                ->where([Attribute::ID => $userIds])
                ->build();
        } catch (Forbidden|BadRequest|NotAvailable|NotImplemented|RuntimeException) {
            return [];
        }

        $liveUsers = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->clone($query)
            ->find();

        /** @var array<string, ?string> $allowedNames */
        $allowedNames = [];

        foreach ($liveUsers as $user) {
            $name = $user->get(Field::NAME);
            $allowedNames[$user->getId()] = is_string($name) ? $name : null;
        }

        /** @var string[] $missingIds */
        $missingIds = array_values(array_diff($userIds, array_map(strval(...), array_keys($allowedNames))));

        if ($missingIds === []) {
            return $allowedNames;
        }

        $deletedQuery = SelectBuilder::create()
            ->from(User::ENTITY_TYPE)
            ->where([
                Attribute::ID => $missingIds,
                Attribute::DELETED => true,
            ])
            ->withDeleted()
            ->build();

        $deletedUsers = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->clone($deletedQuery)
            ->find();

        foreach ($deletedUsers as $deletedUser) {
            if (!$this->isAllowedDeletedUser($deletedUser)) {
                continue;
            }

            $name = $deletedUser->get(Field::NAME);
            $allowedNames[$deletedUser->getId()] = is_string($name) ? $name : null;
        }

        return $allowedNames;
    }

    private function isAllowedDeletedUser(User $targetUser): bool
    {
        $targetType = $targetUser->getType();

        if ($targetType === User::TYPE_SYSTEM) {
            return false;
        }

        if ($targetType === User::TYPE_SUPER_ADMIN && !$this->user->isSuperAdmin()) {
            return false;
        }

        if (
            !$this->user->isEffectiveAdmin() &&
            ($targetType === User::TYPE_API || !$targetUser->isActive())
        ) {
            return false;
        }

        if (
            $targetType === User::TYPE_PORTAL &&
            $this->acl->getPermissionLevel(Permission::PORTAL) !== Table::LEVEL_YES
        ) {
            return false;
        }

        return $this->acl->tryCheck($targetUser, Table::ACTION_READ);
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function prepareSelectBuilder(string $scope, string $id, SearchParams $searchParams): SelectBuilder
    {
        $builder = $this->queryHelper->buildBaseQueryBuilder($searchParams);

        $where = $this->user->isPortal() ?
            [
                'parentType' => $scope,
                'parentId' => $id,
                'isInternal' => false,
            ] :
            [
                'OR' => [
                    [
                        'parentType' => $scope,
                        'parentId' => $id,
                    ],
                    [
                        'superParentType' => $scope,
                        'superParentId' => $id,
                    ],
                ]
            ];

        $this->applyPortalAccess($builder, $where);
        $this->applyAccess($builder, $id, $scope, $where);
        $this->applyIgnore($where);

        $builder->where($where);

        return $builder;
    }
}
