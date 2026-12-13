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
use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\InjectableFactory;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\ORM\Query\Part\Condition;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Where\AndGroup;
use Espo\ORM\Query\Part\Where\OrGroup;
use Espo\ORM\Query\SelectBuilder;
use Espo\Tools\Stream\RecordService\Helper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;

class RecordService implements InjectableFactoryAware
{
    private const int PINNED_MAX_SIZE = 100;
    private const int MAX_EMAIL_NOTE_FILTER_IDS = 1000;
    private const int MAX_EMAIL_NOTE_SCAN_BATCHES = 50;

    private ?InjectableFactory $injectableFactory = null;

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
        private ?NoteBatchLoader $noteBatchLoader = null,
    ) {}

    public function setInjectableFactory(InjectableFactory $injectableFactory): void
    {
        $this->injectableFactory = $injectableFactory;
    }

    private function getNoteBatchLoader(): ?NoteBatchLoader
    {
        if ($this->noteBatchLoader === null && $this->injectableFactory !== null) {
            $this->noteBatchLoader = $this->injectableFactory->create(NoteBatchLoader::class);
        }

        return $this->noteBatchLoader;
    }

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

        if (!$this->queryHelper->isValidRdbEntityType($scope)) {
            throw new NotFound();
        }

        if ($scope === User::ENTITY_TYPE && !$this->user->isEffectiveAdmin()) {
            throw new Forbidden();
        }

        try {
            if (!$this->acl->checkScope($scope, Table::ACTION_READ)) {
                throw new Forbidden();
            }
        } catch (AclNotImplemented) {
            throw new Forbidden();
        }

        $entity = $this->entityManager->getEntityById($scope, $id);

        if (!$entity) {
            throw new NotFound();
        }

        if (!$this->acl->checkEntityRead($entity)) {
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

        $this->filterInaccessibleDataEmailIdNotesForStream($builder);

        $builder
            ->limit(0, self::PINNED_MAX_SIZE)
            ->order('number', 'DESC');

        $collection = $this->entityManager
            ->getRDBRepositoryByClass(Note::class)
            ->clone($builder->build())
            ->find();

        $this->prepareNotes($collection, $scope, $id);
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

        $this->filterInaccessibleDataEmailIdNotesForStream($builder);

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

        $this->prepareNotes($collection, $scope, $id);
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

        if ($restrictedRelatedList !== []) {
            $liveRelatedGuard = $this->queryHelper->buildLiveRelatedRecordGuard($this->user, $restrictedRelatedList);

            if ($liveRelatedGuard !== null) {
                $builder->where($liveRelatedGuard);
            }
        }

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
            'OR' => [
                ['type' => null],
                [
                    'type!=' => [
                        Note::TYPE_EMAIL_RECEIVED,
                        Note::TYPE_EMAIL_SENT,
                    ],
                ],
            ],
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

        $canReadEmail = $this->acl->check(Email::ENTITY_TYPE, Table::ACTION_READ);
        $isEmailRestricted = in_array(Email::ENTITY_TYPE, $notAllEntityTypeList, true);

        if ($notAllEntityTypeList !== []) {
            $orGroup = [
                [
                    'relatedId' => null,
                ],
                [
                    'relatedId!=' => null,
                    'relatedType!=' => $notAllEntityTypeList,
                ],
            ];

            if ($canReadEmail && $isEmailRestricted && $this->queryHelper->isValidRdbEntityType(Email::ENTITY_TYPE)) {
                $readableEmailsQuery = $this->selectBuilderFactory
                    ->create()
                    ->from(Email::ENTITY_TYPE)
                    ->forUser($this->user)
                    ->withAccessControlFilter()
                    ->buildQueryBuilder()
                    ->select([Attribute::ID])
                    ->order([])
                    ->limit(null, null)
                    ->build();

                $orGroup[] = [
                    'relatedId!=' => null,
                    'relatedType' => Email::ENTITY_TYPE,
                    'relatedId=s' => $readableEmailsQuery,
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
        }

        if ($isEmailRestricted || !$canReadEmail) {
            $builder->where($this->queryHelper->buildRestrictedEmailNoteGuard());
        }
    }

    /**
     * @param iterable<Note> $notes
     */
    private function prepareNotes(iterable $notes, string $scope, string $id): void
    {
        $noteBatchLoader = $this->getNoteBatchLoader();

        if ($noteBatchLoader !== null) {
            $noteBatchLoader->loadForRecord($notes, $scope, $id);
        } else {
            foreach ($notes as $note) {
                $this->loadNoteFieldsForRecord($note, $scope, $id);
            }
        }

        foreach ($notes as $note) {
            $this->noteAccessControl->apply($note, $this->user);
        }

        $this->noteHelper->prepareCollection($notes, $this->acl);
    }

    private function loadNoteFieldsForRecord(Note $note, string $scope, string $id): void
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

        if (!$this->queryHelper->isValidRdbEntityType($scope)) {
            throw new NotFound("Record not found.");
        }

        try {
            if (
                !$this->acl->checkScope($scope, Table::ACTION_READ) ||
                !$this->acl->checkScope($scope, Table::ACTION_STREAM)
            ) {
                throw new Forbidden("No stream access.");
            }
        } catch (AclNotImplemented) {
            throw new Forbidden("No stream access.");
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

        $this->queryHelper->checkAttachmentSearchParams(
            $searchParams,
            $forbiddenAttachmentAttrs,
            $forbiddenAttachmentFields,
            $forbiddenAttachmentLinks
        );

        $noteBuilder = $this->prepareSelectBuilder($entityType, $id, SearchParams::create());
        $verifiedReadableEmailNoteIds = [];

        if (
            !$this->canReadEmailAttachmentsField() ||
            !$this->queryHelper->isValidRdbEntityType(Email::ENTITY_TYPE)
        ) {
            $noteBuilder->where($this->queryHelper->buildExcludeEmailNoteTypesWhere());
            $this->excludeDataEmailIdNotesForAttachments($noteBuilder);
        } else {
            $verifiedReadableEmailNoteIds = $this->filterAccessibleEmailNotesForAttachments($noteBuilder);
        }

        $noteBuilder->select(['id']);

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

        $this->scrubAttachmentsCollection($collection, $forbiddenAttachmentAttrs, $verifiedReadableEmailNoteIds);

        $total = $this->entityManager
            ->getRDBRepositoryByClass(Attachment::class)
            ->clone($query)
            ->count();

        return RecordCollection::create($collection, $total);
    }

    /**
     * Enforce live Email survival and real-time entity-level Email READ ACL (including data->emailId)
     * on candidate Email notes with attachments before Attachment find() and count() run.
     *
     * @return array<string, true> Verified readable Email note IDs.
     */
    private function filterAccessibleEmailNotesForAttachments(SelectBuilder $noteBuilder): array
    {
        $readableEmailsQuery = $this->selectBuilderFactory
            ->create()
            ->from(Email::ENTITY_TYPE)
            ->forUser($this->user)
            ->withAccessControlFilter()
            ->buildQueryBuilder()
            ->select([Attribute::ID])
            ->order([])
            ->limit(null, null)
            ->build();

        $noEmailIdDataGuard = $this->buildNoEmailIdDataGuard();

        $attachmentNoteSubquery = SelectBuilder::create()
            ->from(Attachment::ENTITY_TYPE)
            ->select(['parentId'])
            ->where([
                'parentType' => Note::ENTITY_TYPE,
                'parentId!=' => null,
            ])
            ->build();

        $emailOrBranches = [
            AndGroup::create(
                OrGroup::create(
                    Expression::isNull(Expression::column(Note::FIELD_TYPE)),
                    Condition::notIn(
                        Expression::column(Note::FIELD_TYPE),
                        [
                            Note::TYPE_EMAIL_RECEIVED,
                            Note::TYPE_EMAIL_SENT,
                        ]
                    )
                ),
                OrGroup::create(
                    Expression::isNull(Expression::column('relatedType')),
                    Condition::notEqual(
                        Expression::column('relatedType'),
                        Expression::value(Email::ENTITY_TYPE)
                    )
                ),
                OrGroup::create(
                    $noEmailIdDataGuard,
                    Condition::in(Expression::column(Attribute::ID), $attachmentNoteSubquery)
                )
            ),
            AndGroup::create(
                Condition::equal(Expression::column('relatedType'), Expression::value(Email::ENTITY_TYPE)),
                Condition::in(Expression::column('relatedId'), $readableEmailsQuery)
            ),
        ];

        if (!$this->queryHelper->isEmailReadRestricted($this->user)) {
            $emailOrBranches[] = Expression::isNull(Expression::column('relatedType'));
            $emailOrBranches[] = Condition::notEqual(
                Expression::column('relatedType'),
                Expression::value(Email::ENTITY_TYPE)
            );
            $emailOrBranches[] = AndGroup::create(
                Condition::equal(Expression::column('relatedType'), Expression::value(Email::ENTITY_TYPE)),
                Expression::isNull(Expression::column('relatedId'))
            );
        }

        $noteBuilder->where(OrGroup::create(...$emailOrBranches));

        $candidateBase = clone $noteBuilder;
        $candidateBase
            ->where(
                OrGroup::create(
                    Condition::in(
                        Expression::column(Note::FIELD_TYPE),
                        [
                            Note::TYPE_EMAIL_RECEIVED,
                            Note::TYPE_EMAIL_SENT,
                        ]
                    ),
                    Condition::equal(
                        Expression::column('relatedType'),
                        Expression::value(Email::ENTITY_TYPE)
                    ),
                    AndGroup::create(
                        Expression::isNotNull(Expression::column(Note::FIELD_DATA)),
                        Condition::not($noEmailIdDataGuard)
                    )
                )
            )
            ->where(
                Condition::in(
                    Expression::column(Attribute::ID),
                    $attachmentNoteSubquery
                )
            );

        $noteRepo = $this->entityManager->getRDBRepositoryByClass(Note::class);
        $emailRepo = $this->entityManager->getRDBRepository(Email::ENTITY_TYPE);

        $verifiedReadableEmailNoteIds = [];
        $deniedEmailNoteIds = [];
        $batchSize = 200;
        $batchCount = 0;
        $truncatedByBudget = false;
        $lastId = null;

        while (true) {
            $batchCount++;
            $pageBuilder = clone $candidateBase;
            $pageBuilder
                ->distinct()
                ->select([Attribute::ID])
                ->order(Attribute::ID, 'DESC')
                ->limit(0, $batchSize + 1);

            if ($lastId !== null) {
                $pageBuilder->where([Attribute::ID . '<' => $lastId]);
            }

            $idRows = [...$noteRepo->clone($pageBuilder->build())->find()];

            if ($idRows === []) {
                break;
            }

            $hasMore = count($idRows) > $batchSize;

            if ($hasMore) {
                $idRows = array_slice($idRows, 0, $batchSize);
            }

            $batchNoteIds = [];

            foreach ($idRows as $row) {
                $rowId = $row->getId();

                if ($rowId !== '') {
                    $batchNoteIds[$rowId] = true;
                    $lastId = $rowId;
                }
            }

            $batchNoteIdList = array_map('strval', array_keys($batchNoteIds));

            if ($batchNoteIdList === []) {
                break;
            }

            $loadedNotes = [...$noteRepo
                ->select([Attribute::ID, Note::FIELD_TYPE, 'relatedType', 'relatedId', Note::FIELD_DATA])
                ->where([Attribute::ID => $batchNoteIdList])
                ->find()];

            $loadedNotesById = [];
            $batchEmailIds = [];

            foreach ($loadedNotes as $note) {
                $loadedNotesById[$note->getId()] = $note;

                foreach ($this->extractEmailNoteReferencedIds($note) as $emId) {
                    $batchEmailIds[$emId] = true;
                }
            }

            /** @var array<string, Entity> $emailMap */
            $emailMap = [];

            if ($batchEmailIds !== []) {
                foreach ($emailRepo->where([Attribute::ID => array_map('strval', array_keys($batchEmailIds))])->find() as $email) {
                    $emailMap[$email->getId()] = $email;
                }
            }

            foreach ($batchNoteIdList as $candidateId) {
                $note = $loadedNotesById[$candidateId] ?? null;

                if ($note instanceof Note && $this->canReadLiveEmailNote($note, $emailMap)) {
                    $verifiedReadableEmailNoteIds[$candidateId] = true;
                } else {
                    $deniedEmailNoteIds[$candidateId] = true;
                }
            }

            if (!$hasMore) {
                break;
            }

            if ($batchCount >= self::MAX_EMAIL_NOTE_SCAN_BATCHES) {
                $truncatedByBudget = true;

                break;
            }
        }

        if ($deniedEmailNoteIds !== [] || $truncatedByBudget) {
            $nonEmailNoteGuard = AndGroup::create(
                OrGroup::create(
                    Expression::isNull(Expression::column(Note::FIELD_TYPE)),
                    Condition::notIn(
                        Expression::column(Note::FIELD_TYPE),
                        [
                            Note::TYPE_EMAIL_RECEIVED,
                            Note::TYPE_EMAIL_SENT,
                        ]
                    )
                ),
                OrGroup::create(
                    Expression::isNull(Expression::column('relatedType')),
                    Condition::notEqual(
                        Expression::column('relatedType'),
                        Expression::value(Email::ENTITY_TYPE)
                    )
                ),
                $noEmailIdDataGuard
            );

            if ($verifiedReadableEmailNoteIds === []) {
                $noteBuilder->where($nonEmailNoteGuard);
            } elseif (
                $truncatedByBudget ||
                (
                    count($deniedEmailNoteIds) > self::MAX_EMAIL_NOTE_FILTER_IDS &&
                    count($verifiedReadableEmailNoteIds) <= self::MAX_EMAIL_NOTE_FILTER_IDS
                )
            ) {
                $allowedBranches = [$nonEmailNoteGuard];

                foreach (array_chunk(array_map('strval', array_keys($verifiedReadableEmailNoteIds)), 500) as $chunk) {
                    $allowedBranches[] = Condition::in(Expression::column(Attribute::ID), $chunk);
                }

                $noteBuilder->where(OrGroup::create(...$allowedBranches));
            } else {
                foreach (array_chunk(array_map('strval', array_keys($deniedEmailNoteIds)), 500) as $chunk) {
                    $noteBuilder->where([Attribute::ID . '!=' => $chunk]);
                }
            }
        }

        return $verifiedReadableEmailNoteIds;
    }

    private function buildNoEmailIdDataGuard(): OrGroup
    {
        $dataExpr = Expression::column(Note::FIELD_DATA);

        return OrGroup::create(
            Expression::isNull($dataExpr),
            AndGroup::create(
                Condition::equal(
                    Expression::binary(Expression::replace($dataExpr, 'emailId', '')),
                    Expression::binary($dataExpr)
                ),
                Condition::equal(
                    Expression::binary(Expression::replace($dataExpr, '\\u', '')),
                    Expression::binary($dataExpr)
                )
            )
        );
    }

    private function buildSafeEmailDataGuard(): OrGroup
    {
        $dataExpr = Expression::column(Note::FIELD_DATA);
        $idExpr = Expression::column('relatedId');
        $safeId = AndGroup::create(
            Condition::equal(Expression::binary(Expression::replace($idExpr, '"', '')), Expression::binary($idExpr)),
            Condition::equal(Expression::binary(Expression::replace($idExpr, '\\', '')), Expression::binary($idExpr))
        );
        $exactJson = Expression::concat('{"emailId":"', $idExpr, '"}');
        $prefixComma = Expression::concat('{"emailId":"', $idExpr, '",');
        $remainder = Expression::replace($dataExpr, $prefixComma, '');

        return OrGroup::create(
            Expression::isNull($dataExpr),
            AndGroup::create(
                Condition::equal(Expression::binary(Expression::replace($dataExpr, 'emailId', '')), Expression::binary($dataExpr)),
                Condition::equal(Expression::binary(Expression::replace($dataExpr, '\\u', '')), Expression::binary($dataExpr))
            ),
            AndGroup::create(
                $safeId,
                Condition::equal(Expression::binary($dataExpr), Expression::binary($exactJson))
            ),
            AndGroup::create(
                $safeId,
                Condition::equal(Expression::binary($dataExpr), Expression::binary(Expression::concat($prefixComma, $remainder))),
                Condition::equal(Expression::binary(Expression::replace($remainder, 'emailId', '')), Expression::binary($remainder)),
                Condition::equal(Expression::binary(Expression::replace($remainder, '\\u', '')), Expression::binary($remainder))
            )
        );
    }

    /**
     * Exclude non-Email-typed notes carrying data->emailId (including \u-escaped keys) when
     * Email READ=no or Email.attachments is forbidden, while preserving plain Post notes that
     * merely mention 'emailId' in non-emailId JSON fields.
     */
    private function excludeDataEmailIdNotesForAttachments(SelectBuilder $noteBuilder): void
    {
        $noEmailIdDataGuard = $this->buildNoEmailIdDataGuard();

        if (!$this->entityManager->hasRepository(Note::ENTITY_TYPE)) {
            $noteBuilder->where($noEmailIdDataGuard);

            return;
        }

        $attachmentNoteSubquery = SelectBuilder::create()
            ->from(Attachment::ENTITY_TYPE)
            ->select(['parentId'])
            ->where([
                'parentType' => Note::ENTITY_TYPE,
                'parentId!=' => null,
            ])
            ->build();

        $candidateBase = clone $noteBuilder;
        $candidateBase
            ->where(
                AndGroup::create(
                    Expression::isNotNull(Expression::column(Note::FIELD_DATA)),
                    Condition::not($noEmailIdDataGuard)
                )
            )
            ->where(
                Condition::in(
                    Expression::column(Attribute::ID),
                    $attachmentNoteSubquery
                )
            );

        $noteRepo = $this->entityManager->getRDBRepositoryByClass(Note::class);

        $verifiedNonEmailNoteIds = [];
        $deniedEmailNoteIds = [];
        $batchSize = 200;
        $batchCount = 0;
        $truncatedByBudget = false;
        $lastId = null;

        while (true) {
            $batchCount++;
            $pageBuilder = clone $candidateBase;
            $pageBuilder
                ->distinct()
                ->select([Attribute::ID])
                ->order(Attribute::ID, 'DESC')
                ->limit(0, $batchSize + 1);

            if ($lastId !== null) {
                $pageBuilder->where([Attribute::ID . '<' => $lastId]);
            }

            $idRows = [...$noteRepo->clone($pageBuilder->build())->find()];

            if ($idRows === []) {
                break;
            }

            $hasMore = count($idRows) > $batchSize;

            if ($hasMore) {
                $idRows = array_slice($idRows, 0, $batchSize);
            }

            $batchNoteIds = [];

            foreach ($idRows as $row) {
                $rowId = $row->getId();

                if ($rowId !== '') {
                    $batchNoteIds[$rowId] = true;
                    $lastId = $rowId;
                }
            }

            $batchNoteIdList = array_map('strval', array_keys($batchNoteIds));

            if ($batchNoteIdList === []) {
                break;
            }

            $loadedNotes = [...$noteRepo
                ->select([Attribute::ID, Note::FIELD_TYPE, 'relatedType', 'relatedId', Note::FIELD_DATA])
                ->where([Attribute::ID => $batchNoteIdList])
                ->find()];

            $loadedNotesById = [];

            foreach ($loadedNotes as $note) {
                $loadedNotesById[$note->getId()] = $note;
            }

            foreach ($batchNoteIdList as $candidateId) {
                $note = $loadedNotesById[$candidateId] ?? null;

                if ($note instanceof Note && $this->extractEmailNoteReferencedIds($note) === []) {
                    $verifiedNonEmailNoteIds[$candidateId] = true;
                } else {
                    $deniedEmailNoteIds[$candidateId] = true;
                }
            }

            if (!$hasMore) {
                break;
            }

            if ($batchCount >= self::MAX_EMAIL_NOTE_SCAN_BATCHES) {
                $truncatedByBudget = true;

                break;
            }
        }

        if ($deniedEmailNoteIds === [] && !$truncatedByBudget) {
            return;
        }

        if ($verifiedNonEmailNoteIds === []) {
            $noteBuilder->where($noEmailIdDataGuard);
        } elseif (
            $truncatedByBudget ||
            (
                count($deniedEmailNoteIds) > self::MAX_EMAIL_NOTE_FILTER_IDS &&
                count($verifiedNonEmailNoteIds) <= self::MAX_EMAIL_NOTE_FILTER_IDS
            )
        ) {
            $allowedBranches = [$noEmailIdDataGuard];

            foreach (array_chunk(array_map('strval', array_keys($verifiedNonEmailNoteIds)), 500) as $chunk) {
                $allowedBranches[] = Condition::in(Expression::column(Attribute::ID), $chunk);
            }

            $noteBuilder->where(OrGroup::create(...$allowedBranches));
        } else {
            foreach (array_chunk(array_map('strval', array_keys($deniedEmailNoteIds)), 500) as $chunk) {
                $noteBuilder->where([Attribute::ID . '!=' => $chunk]);
            }
        }
    }

    /**
     * Pre-filter notes carrying unchecked data->emailId (such as Post notes with data->emailId,
     * divergent/escaped Email note data, or soft-deleted Email targets) before find() and count()
     * so totals and pagination remain exact while normal Email notes stay O(1) in SQL.
     */
    private function filterInaccessibleDataEmailIdNotesForStream(SelectBuilder $builder): void
    {
        if (
            $this->user->isEffectiveAdmin() &&
            !$this->user->isPortal() &&
            $this->acl->checkAdmin()
        ) {
            return;
        }

        $canReadEmailScope = false;

        try {
            $canReadEmailScope = $this->acl->checkScope(Email::ENTITY_TYPE, Table::ACTION_READ);
        } catch (AclNotImplemented) {
            $canReadEmailScope = false;
        }

        $hasValidEmailRepo = $this->queryHelper->isValidRdbEntityType(Email::ENTITY_TYPE);
        $noEmailIdDataGuard = $this->buildNoEmailIdDataGuard();

        $nonEmailNoteGuard = AndGroup::create(
            OrGroup::create(
                Expression::isNull(Expression::column(Note::FIELD_TYPE)),
                Condition::notIn(
                    Expression::column(Note::FIELD_TYPE),
                    [
                        Note::TYPE_EMAIL_RECEIVED,
                        Note::TYPE_EMAIL_SENT,
                    ]
                )
            ),
            OrGroup::create(
                Expression::isNull(Expression::column('relatedType')),
                Condition::notEqual(
                    Expression::column('relatedType'),
                    Expression::value(Email::ENTITY_TYPE)
                )
            ),
            $noEmailIdDataGuard
        );

        $safeBranches = [$nonEmailNoteGuard];

        $emailAlreadySqlVerified = false;

        if ($canReadEmailScope && $hasValidEmailRepo) {
            $emailAlreadySqlVerified = $this->user->isPortal()
                ? in_array(Email::ENTITY_TYPE, $this->helper->getNotAllEntityTypeList($this->user), true)
                : $this->queryHelper->isEmailReadRestricted($this->user);

            $safeEmailParts = [
                Expression::isNotNull(Expression::column('relatedType')),
                Condition::equal(Expression::column('relatedType'), Expression::value(Email::ENTITY_TYPE)),
                Expression::isNotNull(Expression::column('relatedId')),
                $this->buildSafeEmailDataGuard(),
            ];

            if (!$emailAlreadySqlVerified) {
                $safeEmailParts[] = Condition::in(
                    Expression::column('relatedId'),
                    SelectBuilder::create()
                        ->from(Email::ENTITY_TYPE)
                        ->select([Attribute::ID])
                        ->where(['deleted' => false])
                        ->build()
                );
            }

            $safeBranches[] = AndGroup::create(...$safeEmailParts);
        }

        $safeAlreadyVerifiedGuard = count($safeBranches) === 1
            ? $safeBranches[0]
            : OrGroup::create(...$safeBranches);

        $candidateBase = clone $builder;
        $candidateBase->where(Condition::not($safeAlreadyVerifiedGuard));

        $noteRepo = $this->entityManager->getRDBRepositoryByClass(Note::class);
        $emailRepo = ($canReadEmailScope && $hasValidEmailRepo)
            ? $this->entityManager->getRDBRepository(Email::ENTITY_TYPE)
            : null;

        $verifiedNoteIds = [];
        $deniedNoteIds = [];
        $batchSize = 200;
        $batchCount = 0;
        $truncatedByBudget = false;
        $lastId = null;

        while (true) {
            $batchCount++;
            $pageBuilder = clone $candidateBase;
            $pageBuilder
                ->distinct()
                ->select([Attribute::ID])
                ->order(Attribute::ID, 'DESC')
                ->limit(0, $batchSize + 1);

            if ($lastId !== null) {
                $pageBuilder->where([Attribute::ID . '<' => $lastId]);
            }

            $idRows = [...$noteRepo->clone($pageBuilder->build())->find()];

            if ($idRows === []) {
                break;
            }

            $hasMore = count($idRows) > $batchSize;

            if ($hasMore) {
                $idRows = array_slice($idRows, 0, $batchSize);
            }

            $batchNoteIds = [];

            foreach ($idRows as $row) {
                $rowId = $row->getId();

                if ($rowId !== '') {
                    $batchNoteIds[$rowId] = true;
                    $lastId = $rowId;
                }
            }

            $batchNoteIdList = array_map('strval', array_keys($batchNoteIds));

            if ($batchNoteIdList === []) {
                break;
            }

            $loadedNotes = [...$noteRepo
                ->select([Attribute::ID, Note::FIELD_TYPE, 'relatedType', 'relatedId', Note::FIELD_DATA])
                ->where([Attribute::ID => $batchNoteIdList])
                ->find()];

            $loadedNotesById = [];
            $batchEmailIds = [];

            foreach ($loadedNotes as $note) {
                $loadedNotesById[$note->getId()] = $note;

                foreach ($this->extractEmailNoteReferencedIds($note) as $emId) {
                    $batchEmailIds[$emId] = true;
                }
            }

            /** @var array<string, Entity> $emailMap */
            $emailMap = [];

            if ($batchEmailIds !== [] && $emailRepo !== null) {
                foreach ($emailRepo->where([Attribute::ID => array_map('strval', array_keys($batchEmailIds))])->find() as $email) {
                    $emailMap[$email->getId()] = $email;
                }
            }

            foreach ($batchNoteIdList as $candidateId) {
                $note = $loadedNotesById[$candidateId] ?? null;

                if (!$note instanceof Note) {
                    $deniedNoteIds[$candidateId] = true;

                    continue;
                }

                $referencedEmailIds = $this->extractEmailNoteReferencedIds($note);

                if ($referencedEmailIds === []) {
                    $noteType = $note->getType();
                    $isExplicitEmailNote =
                        $noteType === Note::TYPE_EMAIL_RECEIVED ||
                        $noteType === Note::TYPE_EMAIL_SENT ||
                        $note->getRelatedType() === Email::ENTITY_TYPE;

                    if (!$isExplicitEmailNote) {
                        $verifiedNoteIds[$candidateId] = true;
                    } elseif ($canReadEmailScope && !$emailAlreadySqlVerified) {
                        $verifiedNoteIds[$candidateId] = true;
                    } else {
                        $deniedNoteIds[$candidateId] = true;
                    }

                    continue;
                }

                if ($canReadEmailScope && $hasValidEmailRepo && $this->canReadLiveEmailNote($note, $emailMap)) {
                    $verifiedNoteIds[$candidateId] = true;
                } else {
                    $deniedNoteIds[$candidateId] = true;
                }
            }

            if (!$hasMore) {
                break;
            }

            if ($batchCount >= self::MAX_EMAIL_NOTE_SCAN_BATCHES) {
                $truncatedByBudget = true;

                break;
            }
        }

        if ($deniedNoteIds === [] && !$truncatedByBudget) {
            return;
        }

        if ($verifiedNoteIds === []) {
            $builder->where($safeAlreadyVerifiedGuard);
        } elseif (
            $truncatedByBudget ||
            (
                count($deniedNoteIds) > self::MAX_EMAIL_NOTE_FILTER_IDS &&
                count($verifiedNoteIds) <= self::MAX_EMAIL_NOTE_FILTER_IDS
            )
        ) {
            $allowedBranches = [$safeAlreadyVerifiedGuard];

            foreach (array_chunk(array_map('strval', array_keys($verifiedNoteIds)), 500) as $chunk) {
                $allowedBranches[] = Condition::in(Expression::column(Attribute::ID), $chunk);
            }

            $builder->where(OrGroup::create(...$allowedBranches));
        } else {
            foreach (array_chunk(array_map('strval', array_keys($deniedNoteIds)), 500) as $chunk) {
                $builder->where([Attribute::ID . '!=' => $chunk]);
            }
        }
    }

    /**
     * @return string[]
     */
    private function extractEmailNoteReferencedIds(Note $note): array
    {
        $ids = [];

        if ($note->getRelatedType() === Email::ENTITY_TYPE) {
            $relatedId = $note->getRelatedId();

            if (is_string($relatedId) && $relatedId !== '') {
                $ids[$relatedId] = true;
            }
        }

        $data = $note->getData();
        $dataEmailId = $data->emailId ?? null;

        if (is_string($dataEmailId) && $dataEmailId !== '') {
            $ids[$dataEmailId] = true;
        }

        return array_map('strval', array_keys($ids));
    }

    /**
     * @param array<string, Entity> $emailMap
     */
    private function canReadLiveEmailNote(Note $note, array $emailMap): bool
    {
        $emailIds = $this->extractEmailNoteReferencedIds($note);

        if ($emailIds === []) {
            $noteType = $note->getType();
            $isExplicitEmailNote =
                $noteType === Note::TYPE_EMAIL_RECEIVED ||
                $noteType === Note::TYPE_EMAIL_SENT ||
                $note->getRelatedType() === Email::ENTITY_TYPE;

            return !$isExplicitEmailNote;
        }

        foreach ($emailIds as $emailId) {
            $email = $emailMap[$emailId] ?? null;

            if (!$email instanceof Entity || !$this->acl->tryCheck($email, Table::ACTION_READ)) {
                return false;
            }
        }

        return true;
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
     * @param array<string, true> $verifiedReadableEmailNoteIds
     */
    private function scrubAttachmentsCollection(
        Collection $collection,
        array $forbiddenAttachmentAttrs,
        array $verifiedReadableEmailNoteIds = [],
    ): void {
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

        $canReadEmailFromField = $this->queryHelper->canReadEmailFromFieldForStream();
        $hasAllEmailReadFrom = $this->queryHelper->canReadEmailFromForStream();
        $noteTypeMap = [];

        if (!$hasAllEmailReadFrom && $noteIds !== [] && $this->entityManager->hasRepository(Note::ENTITY_TYPE)) {
            $notes = $this->entityManager
                ->getRDBRepositoryByClass(Note::class)
                ->select(['id', Note::FIELD_TYPE, 'relatedType', Note::FIELD_DATA])
                ->where(['id' => array_keys($noteIds)])
                ->find();

            /** @var array<string, bool> $noteEmailBackedMap */
            $noteEmailBackedMap = [];

            foreach ($notes as $note) {
                $noteTypeMap[$note->getId()] = $note->getType();
                $dataEmailId = $note->getData()->emailId ?? null;
                $noteEmailBackedMap[$note->getId()] =
                    $note->getType() === Note::TYPE_EMAIL_SENT ||
                    $note->getType() === Note::TYPE_EMAIL_RECEIVED ||
                    $note->getRelatedType() === Email::ENTITY_TYPE ||
                    (is_string($dataEmailId) && $dataEmailId !== '');
            }
        } else {
            $noteEmailBackedMap = [];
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
            $isEmailNote = is_string($parentId) && ($noteEmailBackedMap[$parentId] ?? false);

            $mustScrubEmailAuthor = false;

            if (!$hasAllEmailReadFrom) {
                if ($noteType === null) {
                    $mustScrubEmailAuthor = true;
                } elseif ($isEmailNote) {
                    $mustScrubEmailAuthor =
                        !$canReadEmailFromField ||
                        !is_string($parentId) ||
                        !isset($verifiedReadableEmailNoteIds[$parentId]);
                }
            }

            if ($mustScrubEmailAuthor) {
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
