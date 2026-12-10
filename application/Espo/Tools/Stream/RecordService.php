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

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Name\Field;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Entities\Attachment;
use Espo\ORM\Collection;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Entities\User;
use Espo\Entities\Note;
use Espo\Entities\Email;
use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotImplemented as AclNotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\ORM\Query\Part\Condition;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\SelectBuilder;
use Espo\Tools\Stream\RecordService\Helper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;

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
        private NoteHelper $noteHelper,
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

        return $this->findInternal($scope, $id, $searchParams, isAuditUpdates: true);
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
        $this->applyAccess($builder, $id, $scope, $where, withSuperParent: false);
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
    private function findInternal(
        string $scope,
        string $id,
        SearchParams $searchParams,
        bool $isAuditUpdates = false
    ): RecordCollection {
        $builder = $this->prepareSelectBuilder($scope, $id, $searchParams, $isAuditUpdates);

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
        array &$where,
        bool $withSuperParent = true,
    ): void {

        if ($this->user->isPortal()) {
            return;
        }

        if ($this->queryHelper->isEmailReadRestricted($this->user)) {
            $builder->where($this->queryHelper->buildRestrictedEmailNoteGuard());
        }

        $onlyTeamEntityTypeList = $this->helper->getOnlyTeamEntityTypeList($this->user);
        $onlyOwnEntityTypeList = $this->helper->getOnlyOwnEntityTypeList($this->user);
        $onlyTeamParentEntityTypeList = $withSuperParent
            ? $this->helper->getOnlyTeamEntityTypeList($this->user, true)
            : [];
        $onlyOwnParentEntityTypeList = $withSuperParent
            ? $this->helper->getOnlyOwnEntityTypeList($this->user, true)
            : [];

        if (
            $onlyTeamEntityTypeList === [] &&
            $onlyOwnEntityTypeList === [] &&
            $onlyTeamParentEntityTypeList === [] &&
            $onlyOwnParentEntityTypeList === []
        ) {
            return;
        }

        $restrictedRelatedList = array_values(array_unique(array_merge(
            $onlyTeamEntityTypeList,
            $onlyOwnEntityTypeList,
        )));

        $restrictedParentList = array_values(array_unique(array_merge(
            $onlyTeamParentEntityTypeList,
            $onlyOwnParentEntityTypeList,
        )));

        if ($withSuperParent && $restrictedParentList !== []) {
            $superParentGuard = $this->queryHelper->buildSuperParentRelatedGuard($this->user, $scope, $id);

            if ($superParentGuard !== null) {
                $builder->where($superParentGuard);
            }
        }

        $builder
            ->distinct()
            ->leftJoin(Field::TEAMS)
            ->leftJoin('users');

        $allRelatedBranch = [
            'relatedId!=' => null,
        ];

        if ($restrictedRelatedList !== []) {
            $allRelatedBranch['relatedType!='] = $restrictedRelatedList;
        }

        $allSuperParentBranch = [
            'relatedId=' => null,
            'superParentId' => $id,
            'superParentType' => $scope,
            'parentId!=' => null,
        ];

        if ($restrictedParentList !== []) {
            $allSuperParentBranch['parentType!='] = $restrictedParentList;
        }

        $accessOr = [
            [
                'OR' => [
                    $allRelatedBranch,
                    $allSuperParentBranch,
                    [
                        'relatedId=' => null,
                        'parentType=' => $scope,
                        'parentId=' => $id,
                    ],
                ],
            ],
        ];

        if ($onlyTeamEntityTypeList !== [] || $onlyTeamParentEntityTypeList !== []) {
            $teamOr = [];

            if ($onlyTeamEntityTypeList !== []) {
                $teamOr[] = [
                    'relatedId!=' => null,
                    'relatedType=' => $onlyTeamEntityTypeList,
                ];
            }

            if ($onlyTeamParentEntityTypeList !== []) {
                $teamOr[] = [
                    'relatedId=' => null,
                    'parentType=' => $onlyTeamParentEntityTypeList,
                ];
            }

            $accessOr[] = [
                'OR' => $teamOr,
                [
                    'OR' => [
                        'teamsMiddle.teamId' => $this->user->getTeamIdList(),
                        'usersMiddle.userId' => $this->user->getId(),
                    ],
                ],
            ];
        }

        if ($onlyOwnEntityTypeList !== [] || $onlyOwnParentEntityTypeList !== []) {
            $ownOr = [];

            if ($onlyOwnEntityTypeList !== []) {
                $ownOr[] = [
                    'relatedId!=' => null,
                    'relatedType=' => $onlyOwnEntityTypeList,
                ];
            }

            if ($onlyOwnParentEntityTypeList !== []) {
                $ownOr[] = [
                    'relatedId=' => null,
                    'parentType=' => $onlyOwnParentEntityTypeList,
                ];
            }

            $accessOr[] = [
                'OR' => $ownOr,
                'usersMiddle.userId' => $this->user->getId(),
            ];
        }

        $where[] = [
            'OR' => $accessOr,
        ];
    }

    /**
     * @param array<string|int, mixed> $where
     */
    private function applyIgnore(
        array &$where,
        ?string $auditTargetScope = null,
        ?string $auditTargetId = null,
    ): void {
        $ignoreScopeList = $this->helper->getIgnoreScopeList($this->user, true);
        $ignoreRelatedScopeList = $this->helper->getIgnoreScopeList($this->user);

        if ($ignoreRelatedScopeList !== []) {
            $where[] = [
                'OR' => [
                    'relatedType' => null,
                    'relatedType!=' => $ignoreRelatedScopeList,
                ]
            ];
        }

        if ($ignoreScopeList !== []) {
            $parentIgnoreOr = [
                'parentType' => null,
                'parentType!=' => $ignoreScopeList,
            ];

            if (
                $auditTargetScope !== null &&
                $auditTargetId !== null &&
                in_array($auditTargetScope, $ignoreScopeList, true)
            ) {
                $parentIgnoreOr[] = [
                    'parentType' => $auditTargetScope,
                    'parentId' => $auditTargetId,
                ];
            }

            $where[] = [
                'OR' => $parentIgnoreOr,
            ];
        }

        if (!in_array(Email::ENTITY_TYPE, $ignoreRelatedScopeList, true)) {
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

        $notAllEntityTypeList = $this->helper->getNotAllEntityTypeList($this->user);

        $orGroup = [
            [
                'relatedId' => null,
            ],
            [
                'relatedId!=' => null,
                'relatedType!=' => $notAllEntityTypeList,
            ],
        ];

        $canReadEmail = $this->acl->check(Email::ENTITY_TYPE, Table::ACTION_READ);
        $isEmailRestricted = in_array(Email::ENTITY_TYPE, $notAllEntityTypeList, true);

        if ($canReadEmail && $isEmailRestricted) {
            $orGroup[] = [
                'relatedId!=' => null,
                'relatedType' => Email::ENTITY_TYPE,
                'id=s' => SelectBuilder::create()
                    ->from('NoteUser')
                    ->select('noteId')
                    ->where([
                        'userId' => $this->user->getId(),
                        'deleted' => false,
                    ])
                    ->build(),
            ];
        }

        $where[] = [
            'OR' => $orGroup,
        ];

        if ($isEmailRestricted || !$canReadEmail) {
            $builder->where($this->queryHelper->buildRestrictedEmailNoteGuard());
        }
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

        $this->noteAccessControl->apply($note, $this->user);

        if ($note->getType() === Note::TYPE_UPDATE) {
            $this->noteHelper->prepare($note, $this->acl);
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

        if (!$this->acl->checkEntity($entity, Table::ACTION_READ)) {
            throw new Forbidden("No read access.");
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

        if (!$this->canReadNoteAttachmentsField()) {
            /** @var Collection<Attachment> $emptyCollection */
            $emptyCollection = $this->entityManager
                ->getCollectionFactory()
                ->create(Attachment::ENTITY_TYPE, []);

            return RecordCollection::create($emptyCollection, 0);
        }

        $noteBuilder = $this->prepareSelectBuilder($entityType, $id, SearchParams::create());

        if (!$this->canReadEmailAttachmentsField()) {
            $noteBuilder->where([
                Note::FIELD_TYPE . '!=' => [
                    Note::TYPE_EMAIL_RECEIVED,
                    Note::TYPE_EMAIL_SENT,
                ],
            ]);
        }

        $noteBuilder->select(['id']);

        $forbiddenAttachmentAttrs = $this->acl->getScopeForbiddenAttributeList(
            Attachment::ENTITY_TYPE,
            Table::ACTION_READ
        );
        $forbiddenAttachmentFields = $this->acl->getScopeForbiddenFieldList(
            Attachment::ENTITY_TYPE,
            Table::ACTION_READ
        );
        $forbiddenAttachmentLinks = $this->acl->getScopeForbiddenLinkList(
            Attachment::ENTITY_TYPE,
            Table::ACTION_READ
        );

        $orderBy = $searchParams->getOrderBy();

        if ($orderBy !== null && $orderBy !== '') {
            $normalizedOrder = preg_replace('/^attachment\./i', '', trim($orderBy));

            if (
                is_string($normalizedOrder) &&
                (
                    in_array($normalizedOrder, $forbiddenAttachmentAttrs, true) ||
                    in_array($normalizedOrder, $forbiddenAttachmentFields, true) ||
                    in_array($normalizedOrder, $forbiddenAttachmentLinks, true)
                )
            ) {
                throw new Forbidden("Forbidden orderBy attribute '$orderBy'.");
            }
        }

        $defaultSelect = [
            'id',
            'name',
            'type',
            'size',
            'parentType',
            'parentId',
            'createdAt',
            'createdById',
            'createdByName',
        ];

        $selectList = array_values(array_filter(
            $defaultSelect,
            static fn (string $attr): bool => $attr === 'id' ||
                $attr === 'parentId' ||
                !in_array($attr, $forbiddenAttachmentAttrs, true)
        ));

        $searchParams = $searchParams->withSelect($selectList);

        $attachmentBuilder = $this->selectBuilderFactory
            ->create()
            ->from(Attachment::ENTITY_TYPE)
            ->withSearchParams($searchParams)
            ->withComplexExpressionsForbidden()
            ->withWherePermissionCheck()
            ->buildQueryBuilder();

        $this->queryHelper->applyAttachmentSearchAcl($attachmentBuilder, $noteBuilder, $searchParams);

        $query = $attachmentBuilder
            ->where(
                Condition::in(
                    Expression::column('parentId'),
                    $noteBuilder->build()
                )
            )
            ->where(['parentType' => Note::ENTITY_TYPE])
            ->build();

        $collection = $this->entityManager
            ->getRDBRepositoryByClass(Attachment::class)
            ->clone($query)
            ->find();

        $this->scrubAttachmentsCollection($collection, $forbiddenAttachmentAttrs);

        $total = $this->entityManager
            ->getRDBRepositoryByClass(Attachment::class)
            ->clone($query)
            ->count();

        return RecordCollection::create($collection, $total);
    }

    private function canReadNoteAttachmentsField(): bool
    {
        $forbiddenFields = $this->acl->getScopeForbiddenFieldList(Note::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList(Note::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenLinks = $this->acl->getScopeForbiddenLinkList(Note::ENTITY_TYPE, Table::ACTION_READ);

        if (in_array(Note::FIELD_ATTACHMENTS, $forbiddenLinks, true)) {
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

        return $this->acl->checkField(Note::ENTITY_TYPE, Note::FIELD_ATTACHMENTS, Table::ACTION_READ);
    }

    private function canReadEmailAttachmentsField(): bool
    {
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
     * @param Collection<Attachment> $collection
     * @param string[] $forbiddenAttachmentAttrs
     */
    private function scrubAttachmentsCollection(Collection $collection, array $forbiddenAttachmentAttrs): void
    {
        /** @var Attachment[] $items */
        $items = [...$collection];

        if ($items === []) {
            return;
        }

        $noteIds = [];
        $userIds = [];

        foreach ($items as $att) {
            $parentId = $att->get('parentId');

            if (is_string($parentId) && $parentId !== '') {
                $noteIds[$parentId] = true;
            }

            $createdById = $att->get('createdById');

            if (is_string($createdById) && $createdById !== '') {
                $userIds[$createdById] = true;
            }
        }

        $canReadEmailFrom = $this->queryHelper->canReadEmailFromForStream();
        $noteTypeMap = [];

        if (!$canReadEmailFrom && $noteIds !== [] && $this->entityManager->hasRepository(Note::ENTITY_TYPE)) {
            $notes = $this->entityManager
                ->getRDBRepositoryByClass(Note::class)
                ->select(['id', Note::FIELD_TYPE])
                ->where(['id' => array_keys($noteIds)])
                ->find();

            foreach ($notes as $note) {
                $noteTypeMap[$note->getId()] = $note->getType();
            }
        }

        $canReadUserScope = false;

        try {
            $canReadUserScope = $this->acl->checkScope(User::ENTITY_TYPE, Table::ACTION_READ);
        } catch (AclNotImplemented) {
            $canReadUserScope = false;
        }

        $canReadUserName = $this->queryHelper->canReadUserNameForStream();

        $isSuperAdmin =
            $this->user->isSuperAdmin() &&
            $this->user->isEffectiveAdmin() &&
            $this->acl->checkAdmin() &&
            $canReadUserScope &&
            $this->acl->getLevel(User::ENTITY_TYPE, Table::ACTION_READ) === Table::LEVEL_ALL &&
            $canReadUserName;

        /** @var array<string, User> $userMap */
        $userMap = [];

        if (
            !$isSuperAdmin &&
            $userIds !== [] &&
            $this->entityManager->hasRepository(User::ENTITY_TYPE)
        ) {
            $users = $this->entityManager
                ->getRDBRepositoryByClass(User::class)
                ->clone(
                    SelectBuilder::create()
                        ->from(User::ENTITY_TYPE)
                        ->where([Attribute::ID => array_keys($userIds)])
                        ->withDeleted()
                        ->build()
                )
                ->find();

            foreach ($users as $author) {
                $userMap[$author->getId()] = $author;
            }
        }

        foreach ($items as $att) {
            $parentId = $att->get('parentId');
            $noteType = is_string($parentId) ? ($noteTypeMap[$parentId] ?? null) : null;

            if (!$canReadEmailFrom && ($noteType === null || $noteType === Note::TYPE_EMAIL_SENT)) {
                $att->clear('createdById');
                $att->clear('createdByName');
            } elseif (!$isSuperAdmin) {
                $createdById = $att->get('createdById');

                if (is_string($createdById) && $createdById !== '') {
                    $isSystemAuthor = $this->queryHelper->isConfiguredSystemUserId($createdById);
                    $author = $userMap[$createdById] ?? null;

                    if (!$isSystemAuthor && $author instanceof User && $author->isSystem()) {
                        $isSystemAuthor = true;
                    }

                    if (!$isSystemAuthor) {
                        if (
                            !$canReadUserScope ||
                            !$author instanceof User ||
                            !$this->acl->tryCheck($author, Table::ACTION_READ)
                        ) {
                            $att->clear('createdById');
                            $att->clear('createdByName');
                        } elseif (!$canReadUserName) {
                            $att->clear('createdByName');
                        }
                    }
                }
            }

            foreach ($forbiddenAttachmentAttrs as $attr) {
                if ($attr !== 'id') {
                    $att->clear($attr);
                }
            }
        }
    }

    /**
     * @throws BadRequest
     * @throws Forbidden
     */
    private function prepareSelectBuilder(
        string $scope,
        string $id,
        SearchParams $searchParams,
        bool $isAuditUpdates = false
    ): SelectBuilder {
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
        $this->applyIgnore($where, $isAuditUpdates ? $scope : null, $isAuditUpdates ? $id : null);

        $builder->where($where);

        return $builder;
    }
}
