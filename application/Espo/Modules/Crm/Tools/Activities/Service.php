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

namespace Espo\Modules\Crm\Tools\Activities;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Exceptions\Forbidden;

use Espo\Core\Name\Field;
use Espo\Core\Select\Helpers\RelationQueryHelper;
use Espo\Core\ServiceFactory;
use Espo\Core\Templates\Entities\Company;
use Espo\Core\Templates\Entities\Person;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Entities\Reminder;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Part\Condition as Cond;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Where\OrGroup;
use Espo\ORM\Query\UnionBuilder;
use Espo\ORM\Query\SelectBuilder;

use Espo\ORM\Entity;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\Part\Order;
use Espo\Core\Acl\Table;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FieldProcessing\Loader\Params as FieldLoaderParams;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;

use Espo\Repositories\Email as EmailRepository;
use LogicException;
use PDO;
use RuntimeException;

class Service
{
    /** @var array<string, array<string, string>> */
    private array $attributeMap = [
        Email::ENTITY_TYPE => [
            'dateSent' => 'dateStart',
        ],
    ];
    public function __construct(
        private ListLoadProcessor $listLoadProcessor,
        private RecordServiceContainer $recordServiceContainer,
        private SelectBuilderFactory $selectBuilderFactory,
        private Config $config,
        private Metadata $metadata,
        private Acl $acl,
        private ServiceFactory $serviceFactory,
        private EntityManager $entityManager,
        private User $user,
        private RelationQueryHelper $relationQueryHelper,
    ) {}

    protected function isPerson(string $scope): bool
    {
        return
            in_array(
                $scope,
                [Contact::ENTITY_TYPE, Lead::ENTITY_TYPE, User::ENTITY_TYPE]
            ) ||
            $this->metadata->get(['scopes', $scope, 'type']) === Person::TEMPLATE_TYPE;
    }

    protected function isCompany(string $scope): bool
    {
        return
            $scope == Account::ENTITY_TYPE ||
            $this->metadata->get(['scopes', $scope, 'type']) === Company::TEMPLATE_TYPE;
    }

    /**
     * @param string[] $statusList
     */
    protected function getActivitiesUserMeetingQuery(User $entity, array $statusList = []): Select
    {
        try {
            $builder = $this->selectBuilderFactory
                ->create()
                ->from(Meeting::ENTITY_TYPE)
                ->withStrictAccessControl()
                ->buildQueryBuilder()
                ->select([
                    'id',
                    'name',
                    ['dateStart', 'dateStart'],
                    ['dateEnd', 'dateEnd'],
                    ['dateStartDate', 'dateStartDate'],
                    ['dateEndDate', 'dateEndDate'],
                    ['"Meeting"', '_scope'],
                    'assignedUserId',
                    'assignedUserName',
                    'parentType',
                    'parentId',
                    'status',
                    Field::CREATED_AT,
                    ['false', 'hasAttachment'],
                    ['null', 'fromEmailAddressName'],
                    ['null', 'fromString'],
                ])
                ->leftJoin(
                    'MeetingUser',
                    'usersLeftMiddle',
                    [
                        'usersLeftMiddle.meetingId:' => 'meeting.id',
                    ]
                );
        } catch (BadRequest|Forbidden $e) {
            throw new RuntimeException($e->getMessage());
        }

        $orBuilder = OrGroup::createBuilder();

        $orBuilder->add(
            Cond::equal(Expr::column('usersLeftMiddle.userId'), $entity->getId())
        );

        if ($entity->isPortal() && $entity->getContactId()) {
            $orBuilder->add(
                $this->relationQueryHelper->prepareLinkWhereMany(
                    Meeting::ENTITY_TYPE,
                    'contacts',
                    $entity->getContactId()
                )
            );
        }

        $builder->where($orBuilder->build());

        if (!empty($statusList)) {
            $builder->where([
                'status' => $statusList,
            ]);
        }

        return $builder->build();
    }

    /**
     * @param string[] $statusList
     */
    protected function getActivitiesUserCallQuery(User $entity, array $statusList = []): Select
    {
        $seed = $this->entityManager->getNewEntity(Call::ENTITY_TYPE);

        try {
            $builder = $this->selectBuilderFactory
                ->create()
                ->from(Call::ENTITY_TYPE)
                ->withStrictAccessControl()
                ->buildQueryBuilder()
                ->select([
                    'id',
                    'name',
                    ['dateStart', 'dateStart'],
                    ['dateEnd', 'dateEnd'],
                    (
                    $seed->hasAttribute('dateStartDate') ?
                        ['dateStartDate', 'dateStartDate'] : ['null', 'dateStartDate']
                    ),
                    (
                    $seed->hasAttribute('dateEndDate') ?
                        ['dateEndDate', 'dateEndDate'] : ['null', 'dateEndDate']
                    ),
                    ['"Call"', '_scope'],
                    'assignedUserId',
                    'assignedUserName',
                    'parentType',
                    'parentId',
                    'status',
                    Field::CREATED_AT,
                    ['false', 'hasAttachment'],
                    ['null', 'fromEmailAddressName'],
                    ['null', 'fromString'],
                ])
                ->leftJoin(
                    'CallUser',
                    'usersLeftMiddle',
                    [
                        'usersLeftMiddle.callId:' => 'call.id',
                    ]
                );
        } catch (BadRequest|Forbidden $e) {
            throw new RuntimeException($e->getMessage());
        }

        $orBuilder = OrGroup::createBuilder();

        $orBuilder->add(
            Cond::equal(Expr::column('usersLeftMiddle.userId'), $entity->getId())
        );

        if ($entity->isPortal() && $entity->getContactId()) {
            $orBuilder->add(
                $this->relationQueryHelper->prepareLinkWhereMany(
                    Call::ENTITY_TYPE,
                    'contacts',
                    $entity->getContactId()
                )
            );
        }

        $builder->where($orBuilder->build());

        if (!empty($statusList)) {
            $builder->where([
                'status' => $statusList,
            ]);
        }

        return $builder->build();
    }

    /**
     * @param string[] $statusList
     * @return Select|Select[]
     */
    protected function getActivitiesUserEmailQuery(User $entity, array $statusList = [])
    {
        if ($entity->isPortal() && $entity->get('contactId')) {
            $contact = $this->entityManager->getEntityById(Contact::ENTITY_TYPE, $entity->get('contactId'));

            if ($contact) {
                return $this->getActivitiesEmailQuery($contact, $statusList);
            }
        }

        try {
            $builder = $this->selectBuilderFactory
                ->create()
                ->from(Email::ENTITY_TYPE)
                ->withStrictAccessControl()
                ->buildQueryBuilder()
                ->select([
                    'id',
                    'name',
                    ['dateSent', 'dateStart'],
                    ['null', 'dateEnd'],
                    ['null', 'dateStartDate'],
                    ['null', 'dateEndDate'],
                    ['"Email"', '_scope'],
                    'assignedUserId',
                    'assignedUserName',
                    'parentType',
                    'parentId',
                    'status',
                    Field::CREATED_AT,
                    'hasAttachment',
                    'fromEmailAddressName',
                    'fromString',
                ])
                ->leftJoin(
                    'EmailUser',
                    'usersLeftMiddle',
                    [
                        'usersLeftMiddle.emailId:' => 'email.id',
                    ]
                )
                ->where([
                    'usersLeftMiddle.userId' => $entity->getId(),
                ]);
        } catch (BadRequest|Forbidden $e) {
            throw new RuntimeException($e->getMessage());
        }

        if (!empty($statusList)) {
            $builder->where([
                'status' => $statusList,
            ]);
        }

        return $builder->build();
    }

    /**
     * @param string[] $statusList
     * @return Select|Select[]
     */
    protected function getActivitiesMeetingOrCallQuery(
        Entity $entity,
        array $statusList,
        string $targetEntityType
    ) {
        if ($entity instanceof User && $targetEntityType === Meeting::ENTITY_TYPE) {
            return $this->getActivitiesUserMeetingQuery($entity, $statusList);
        }

        if ($entity instanceof User && $targetEntityType === Call::ENTITY_TYPE) {
            return $this->getActivitiesUserCallQuery($entity, $statusList);
        }

        $entityType = $entity->getEntityType();
        $id = $entity->getId();

        $seed = $this->entityManager->getNewEntity($targetEntityType);

        try {
            $baseBuilder = $this->selectBuilderFactory
                ->create()
                ->from($targetEntityType)
                ->withStrictAccessControl()
                ->buildQueryBuilder()
                ->select([
                    'id',
                    'name',
                    ['dateStart', 'dateStart'],
                    ['dateEnd', 'dateEnd'],
                    (
                    $seed->hasAttribute('dateStartDate') ?
                        ['dateStartDate', 'dateStartDate'] : ['null', 'dateStartDate']
                    ),
                    (
                    $seed->hasAttribute('dateEndDate') ?
                        ['dateEndDate', 'dateEndDate'] : ['null', 'dateEndDate']
                    ),
                    ['"' . $targetEntityType . '"', '_scope'],
                    'assignedUserId',
                    'assignedUserName',
                    'parentType',
                    'parentId',
                    'status',
                    Field::CREATED_AT,
                    ['false', 'hasAttachment'],
                    ['null', 'fromEmailAddressName'],
                    ['null', 'fromString'],
                ]);
        } catch (BadRequest|Forbidden $e) {
            throw new RuntimeException($e->getMessage());
        }

        if (!empty($statusList)) {
            $baseBuilder->where([
                'status' => $statusList,
            ]);
        }

        $builder = clone $baseBuilder;

        if ($entityType === Account::ENTITY_TYPE) {
            $builder->where([
                'OR' => [
                    [
                        'parentId' => $id,
                        'parentType' => Account::ENTITY_TYPE,
                    ],
                    [
                        'accountId' => $id,
                    ],
                ],
            ]);
        } else if ($entityType === Lead::ENTITY_TYPE && $entity->get('createdAccountId')) {
            $builder->where([
                'OR' => [
                    [
                        'parentId' => $id,
                        'parentType' => Lead::ENTITY_TYPE,
                    ],
                    [
                        'accountId' => $entity->get('createdAccountId'),
                    ],
                ],
            ]);
        } else {
            $builder->where([
                'parentId' => $id,
                'parentType' => $entityType,
            ]);
        }

        if (!$this->isPerson($entityType)) {
            return $builder->build();
        }

        $queryList = [$builder->build()];

        /** @var ?string $link */
        $link = $this->metadata->get("scopes.$targetEntityType.attendeeLinkMap.$entityType");

        if (!$link) {
            return $queryList;
        }

        $personBuilder = clone $baseBuilder;

        $personBuilder
            ->join($link)
            ->where([
                $link . '.id' => $id,
                'OR' => [
                    'parentType!=' => $entityType,
                    'parentId!=' => $id,
                    'parentType' => null,
                    'parentId' => null,
                ],
            ]);

        $queryList[] = $personBuilder->build();

        return $queryList;
    }

    /**
     * @param string[] $statusList
     * @return Select|Select[]
     */
    protected function getActivitiesMeetingQuery(Entity $entity, array $statusList = [])
    {
        return $this->getActivitiesMeetingOrCallQuery($entity, $statusList, Meeting::ENTITY_TYPE);
    }

    /**
     * @param string[] $statusList
     * @return Select|Select[]
     */
    protected function getActivitiesCallQuery(Entity $entity, array $statusList = [])
    {
        return $this->getActivitiesMeetingOrCallQuery($entity, $statusList, Call::ENTITY_TYPE);
    }

    /**
     * @param string[] $statusList
     * @return Select|Select[]
     */
    protected function getActivitiesEmailQuery(Entity $entity, array $statusList = [])
    {
        if ($entity instanceof User) {
            return $this->getActivitiesUserEmailQuery($entity, $statusList);
        }

        $entityType = $entity->getEntityType();
        $id = $entity->getId();

        try {
            $baseBuilder = $this->selectBuilderFactory
                ->create()
                ->from('Email')
                ->withStrictAccessControl()
                ->buildQueryBuilder()
                ->select([
                    'id',
                    'name',
                    ['dateSent', 'dateStart'],
                    ['null', 'dateEnd'],
                    ['null', 'dateStartDate'],
                    ['null', 'dateEndDate'],
                    ['"Email"', '_scope'],
                    'assignedUserId',
                    'assignedUserName',
                    'parentType',
                    'parentId',
                    'status',
                    Field::CREATED_AT,
                    'hasAttachment',
                    'fromEmailAddressName',
                    'fromString',
                ]);
        } catch (BadRequest|Forbidden $e) {
            throw new RuntimeException($e->getMessage());
        }

        if (!empty($statusList)) {
            $baseBuilder->where([
                'status' => $statusList,
            ]);
        }

        $builder = clone $baseBuilder;

        if ($entityType === Account::ENTITY_TYPE) {
            $builder->where([
                'OR' => [
                    [
                        'parentId' => $id,
                        'parentType' => Account::ENTITY_TYPE,
                    ],
                    [
                        'accountId' => $id,
                    ],
                ],
            ]);
        } else if ($entityType == Lead::ENTITY_TYPE && $entity->get('createdAccountId')) {
            $builder->where([
                'OR' => [
                    [
                        'parentId' => $id,
                        'parentType' => Lead::ENTITY_TYPE,
                    ],
                    [
                        'accountId' => $entity->get('createdAccountId'),
                    ],
                ],
            ]);
        } else {
            $builder->where([
               'parentId' => $id,
               'parentType' => $entityType,
            ]);
        }

        if (!$this->isPerson($entityType) && !$this->isCompany($entityType)) {
            return $builder->build();
        }

        $queryList = [$builder->build()];

        if (!$this->canReadEntityEmailAddress($entityType)) {
            return $queryList;
        }

        if ($this->canReadEmailFromField()) {
            $personBuilder = clone $baseBuilder;

            $personBuilder
                ->leftJoin(
                    'EntityEmailAddress',
                    'eea',
                    [
                        'eea.emailAddressId:' => 'fromEmailAddressId',
                        'eea.entityType' => $entityType,
                        'eea.deleted' => false,
                    ]
                )
                ->where([
                    'OR' => [
                        'parentType!=' => $entityType,
                        'parentId!=' => $id,
                        'parentType' => null,
                        'parentId' => null,
                    ],
                    'eea.entityId' => $id,
                ]);

            $queryList[] = $personBuilder->build();
        }

        $allowedAddressTypes = $this->getAllowedEmailRecipientAddressTypes();

        if ($allowedAddressTypes !== []) {
            $addressBuilder = clone $baseBuilder;

            $emJoinConditions = [
                'em.emailId:' => 'id',
                'em.deleted' => false,
            ];

            if (count($allowedAddressTypes) < 4) {
                $emJoinConditions['em.addressType'] = $allowedAddressTypes;
            }

            $addressBuilder
                ->leftJoin(
                    'EmailEmailAddress',
                    'em',
                    $emJoinConditions
                )
                ->leftJoin(
                    'EntityEmailAddress',
                    'eea',
                    [
                        'eea.emailAddressId:' => 'em.emailAddressId',
                        'eea.entityType' => $entityType,
                        'eea.deleted' => false,
                    ]
                )
                ->where([
                    'OR' => [
                        'parentType!=' => $entityType,
                        'parentId!=' => $id,
                        'parentType' => null,
                        'parentId' => null,
                    ],
                    'eea.entityId' => $id,
                ]);

            $queryList[] = $addressBuilder->build();
        }

        return $queryList;
    }

    /**
     * @param array<string,Select|array<string, mixed>> $parts
     * @return RecordCollection<Entity>
     */
    protected function getResultFromQueryParts(array $parts, string $scope, FetchParams $params): RecordCollection
    {
        if ($parts === []) {
            /** @var RecordCollection<Entity> */
            return new RecordCollection(new EntityCollection(), 0);
        }

        $onlyScope = false;

        if ($params->getEntityType()) {
            $onlyScope = $params->getEntityType();
        }

        $maxSize = $params->getMaxSize();

        $queryList = [];

        if (!$onlyScope) {
            foreach ($parts as $part) {
                if (is_array($part)) {
                    $queryList = array_merge($queryList, $part);
                } else {
                    $queryList[] = $part;
                }
            }
        } else {
            $part = $parts[$onlyScope];

            if (is_array($part)) {
                $queryList = array_merge($queryList, $part);
            } else {
                $queryList[] = $part;
            }
        }

        $maxSizeQ = $maxSize;

        $offset = $params->getOffset() ?? 0;

        if (!$onlyScope && $scope === User::ENTITY_TYPE) {
            // optimizing sub-queries

            $newQueryList = [];

            foreach ($queryList as $query) {
                $subBuilder = $this->entityManager
                    ->getQueryBuilder()
                    ->select()
                    ->clone($query);

                if ($maxSize !== null) {
                    $subBuilder->limit(0, $offset + $maxSize + 1);
                }

                // Order by `dateStart`.
                $subBuilder->order(
                    Order
                        ::create(
                            $query->getSelect()[2]->getExpression()
                        )
                        ->withDesc()
                );

                $newQueryList[] = $subBuilder->build();
            }

            $queryList = $newQueryList;
        }

        $builder = $this->entityManager
            ->getQueryBuilder()
            ->union();

        foreach ($queryList as $query) {
            $builder->query($query);
        }

        $totalCount = -2;

        if ($scope !== User::ENTITY_TYPE) {
            $countQuery = $this->entityManager
                ->getQueryBuilder()
                ->select()
                ->fromQuery($builder->build(), 'c')
                ->select('COUNT:(c.id)', 'count')
                ->build();

            $sth = $this->entityManager->getQueryExecutor()->execute($countQuery);

            $row = $sth->fetch(PDO::FETCH_ASSOC);

            $totalCount = $row['count'];

            if ($maxSize === 0) {
                return RecordCollection::create(new EntityCollection(), $totalCount);
            }
        }

        $builder->order('dateStart', 'DESC');

        if ($scope === User::ENTITY_TYPE) {
            if ($maxSizeQ !== null) {
                $maxSizeQ++;
            }
        } else {
            $builder->order(Field::CREATED_AT, 'DESC');
        }

        if ($maxSizeQ !== null) {
            $builder->limit($offset, $maxSizeQ);
        }

        $unionQuery = $builder->build();

        $sth = $this->entityManager->getQueryExecutor()->execute($unionQuery);

        $rowList = $sth->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $hasMore = false;

        if ($scope === User::ENTITY_TYPE && $maxSize !== null && count($rowList) > $maxSize) {
            $hasMore = true;
            $rowList = array_slice($rowList, 0, $maxSize);
        }

        $collection = new EntityCollection();
        /** @var list<Entity> $hydratedEntities */
        $hydratedEntities = [];
        /** @var list<Email> $hydratedEmails */
        $hydratedEmails = [];

        foreach ($rowList as $row) {
            $itemEntityType = $row['_scope'] ?? null;

            if (!is_string($itemEntityType)) {
                throw new LogicException();
            }

            foreach (($this->attributeMap[$itemEntityType] ?? []) as $attributeActual => $attribute) {
                $row[$attributeActual] = $row[$attribute];

                unset($row[$attribute]);
            }

            $itemEntity = $this->entityManager->getNewEntity($itemEntityType);

            $itemEntity->setMultiple($row);
            $itemEntity->setAsFetched();

            $hydratedEntities[] = $itemEntity;

            if ($itemEntity instanceof Email) {
                $hydratedEmails[] = $itemEntity;
            }
        }

        /** @var list<Email> $hydratedAddressNameMapEmails */
        $hydratedAddressNameMapEmails = $hydratedEmails !== []
            ? $this->hydrateEmailAddressNameMaps($hydratedEmails)
            : [];

        foreach ($hydratedEntities as $itemEntity) {
            $this->prepareEntity($itemEntity);

            $collection->append($itemEntity);
        }

        // Clear temporarily hydrated addressNameMap after prepareEntity() completes so Activities/History
        // preserves 10.1.4 output shape and never exposes recipient (to/cc/bcc/replyTo) display names.
        foreach ($hydratedAddressNameMapEmails as $hydratedEmail) {
            $hydratedEmail->clear('addressNameMap');
        }

        if ($scope === User::ENTITY_TYPE) {
            return RecordCollection::create(
                $collection,
                $hasMore ? RecordCollection::TOTAL_HAS_MORE : RecordCollection::TOTAL_HAS_NO_MORE
            );
        }

        return RecordCollection::create($collection, $totalCount);
    }

    private function prepareEntity(Entity $entity): void
    {
        if ($entity instanceof Email) {
            $canReadFrom = $this->canReadEmailFromField();

            if ($canReadFrom) {
                $repo = $this->entityManager->getRepository(Email::ENTITY_TYPE);

                if (!$repo instanceof EmailRepository) {
                    throw new RuntimeException();
                }

                $repo->loadFromField($entity);
                $repo->loadNameHash($entity, [Email::ADDRESS_FROM]);
                $this->filterEmailNameHashesByAcl($entity);

                if (!$this->canReadEmailAddressNameMap()) {
                    $entity->clear('addressNameMap');
                }
            } else {
                foreach ([
                    'from',
                    'fromName',
                    'fromString',
                    'fromAddress',
                    'fromEmailAddressId',
                    'fromEmailAddressName',
                    'addressNameMap',
                    'nameHash',
                    'typeHash',
                    'idHash',
                    'sentById',
                    'sentByName',
                    'personStringData',
                ] as $attr) {
                    $entity->clear($attr);
                }
            }
        }

        foreach ($this->acl->getScopeForbiddenAttributeList($entity->getEntityType(), Table::ACTION_READ) as $attr) {
            $entity->clear($attr);
        }
    }

    private function canReadEmailFromField(): bool
    {
        $forbiddenFields = $this->acl->getScopeForbiddenFieldList(Email::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList(Email::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenLinks = $this->acl->getScopeForbiddenLinkList(Email::ENTITY_TYPE, Table::ACTION_READ);

        return
            $this->acl->checkField(Email::ENTITY_TYPE, Email::ADDRESS_FROM, Table::ACTION_READ) &&
            !in_array(Email::ADDRESS_FROM, $forbiddenFields, true) &&
            !in_array(Email::ADDRESS_FROM, $forbiddenAttrs, true) &&
            !in_array('fromString', $forbiddenFields, true) &&
            !in_array('fromString', $forbiddenAttrs, true) &&
            !in_array('fromName', $forbiddenFields, true) &&
            !in_array('fromName', $forbiddenAttrs, true) &&
            !in_array('fromAddress', $forbiddenFields, true) &&
            !in_array('fromAddress', $forbiddenAttrs, true) &&
            !in_array('fromEmailAddress', $forbiddenFields, true) &&
            !in_array('fromEmailAddress', $forbiddenLinks, true) &&
            !in_array('fromEmailAddressId', $forbiddenAttrs, true) &&
            !in_array('fromEmailAddressName', $forbiddenAttrs, true);
    }

    /**
     * @return list<string>
     */
    private function getAllowedEmailRecipientAddressTypes(): array
    {
        $forbiddenFields = $this->acl->getScopeForbiddenFieldList(Email::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList(Email::ENTITY_TYPE, Table::ACTION_READ);
        $forbiddenLinks = $this->acl->getScopeForbiddenLinkList(Email::ENTITY_TYPE, Table::ACTION_READ);

        $recipientMap = [
            'to' => [Email::ADDRESS_TO, 'toEmailAddresses'],
            'cc' => [Email::ADDRESS_CC, 'ccEmailAddresses'],
            'bcc' => [Email::ADDRESS_BCC, 'bccEmailAddresses'],
            'rto' => [Email::ADDRESS_REPLY_TO, 'replyToEmailAddresses'],
        ];

        $allowed = [];

        foreach ($recipientMap as $dbType => [$field, $link]) {
            if (
                $dbType === 'rto' &&
                (
                    in_array('replyToString', $forbiddenFields, true) ||
                    in_array('replyToString', $forbiddenAttrs, true) ||
                    in_array('replyToName', $forbiddenFields, true) ||
                    in_array('replyToName', $forbiddenAttrs, true) ||
                    in_array('replyToAddress', $forbiddenFields, true) ||
                    in_array('replyToAddress', $forbiddenAttrs, true)
                )
            ) {
                continue;
            }

            if (
                $this->acl->checkField(Email::ENTITY_TYPE, $field, Table::ACTION_READ) &&
                !in_array($field, $forbiddenFields, true) &&
                !in_array($field, $forbiddenAttrs, true) &&
                !in_array($link, $forbiddenFields, true) &&
                !in_array($link, $forbiddenLinks, true) &&
                !in_array($link . 'Ids', $forbiddenAttrs, true)
            ) {
                $allowed[] = $dbType;
            }
        }

        return $allowed;
    }

    /**
     * Batch-load addressNameMap for hydrated Email rows without altering the 16-column UNION schema
     * (preserving BC with custom Activities<Entity> services and cross-dialect UNION compatibility).
     *
     * @param list<Email> $emailEntities
     * @return list<Email> Entities whose addressNameMap was populated by this helper (to clear after prepareEntity).
     */
    private function hydrateEmailAddressNameMaps(array $emailEntities): array
    {
        if (!$this->canReadEmailFromField() || !$this->canReadEmailAddressNameMap()) {
            return [];
        }

        /** @var array<string, list<Email>> $emailsByKey */
        $emailsByKey = [];
        /** @var list<string> $idList */
        $idList = [];

        foreach ($emailEntities as $emailEntity) {
            if ($emailEntity->has('addressNameMap') || !$emailEntity->hasId()) {
                continue;
            }

            $id = $emailEntity->getId();
            $key = "\0" . $id;

            if (!isset($emailsByKey[$key])) {
                $idList[] = $id;
            }

            $emailsByKey[$key][] = $emailEntity;
        }

        if ($idList === []) {
            return [];
        }

        $rows = $this->entityManager
            ->getRDBRepository(Email::ENTITY_TYPE)
            ->select(['id', 'addressNameMap'])
            ->where(['id' => $idList])
            ->find();

        /** @var list<Email> $hydrated */
        $hydrated = [];

        foreach ($rows as $row) {
            $key = "\0" . $row->getId();

            if (!isset($emailsByKey[$key])) {
                continue;
            }

            $map = $row->get('addressNameMap');

            foreach ($emailsByKey[$key] as $target) {
                $target->set('addressNameMap', $map);
                $target->setFetched('addressNameMap', $map);
                $hydrated[] = $target;
            }
        }

        return $hydrated;
    }

    private function canReadEmailAddressNameMap(): bool
    {
        $emailForbiddenFields = $this->acl->getScopeForbiddenFieldList(Email::ENTITY_TYPE, Table::ACTION_READ);
        $emailForbiddenAttrs = $this->acl->getScopeForbiddenAttributeList(Email::ENTITY_TYPE, Table::ACTION_READ);

        return
            $this->acl->checkField(Email::ENTITY_TYPE, 'addressNameMap', Table::ACTION_READ) &&
            !in_array('addressNameMap', $emailForbiddenFields, true) &&
            !in_array('addressNameMap', $emailForbiddenAttrs, true);
    }

    private function filterEmailNameHashesByAcl(Email $entity): void
    {
        $rawTypeHash = $entity->get('typeHash');
        $rawIdHash = $entity->get('idHash');
        $rawNameHash = $entity->get('nameHash');

        $typeHash = $rawTypeHash instanceof \stdClass ? clone $rawTypeHash : (object) [];
        $idHash = $rawIdHash instanceof \stdClass ? clone $rawIdHash : null;
        $nameHash = $rawNameHash instanceof \stdClass ? clone $rawNameHash : null;

        $canReadAddressNameMap = $this->canReadEmailAddressNameMap();
        $addressNameMap = $canReadAddressNameMap ? $entity->get('addressNameMap') : null;
        /** @var array<string, string> $lowerAddressNameMap */
        $lowerAddressNameMap = [];

        if ($addressNameMap instanceof \stdClass) {
            foreach (get_object_vars($addressNameMap) as $mapKey => $mapValue) {
                if (is_string($mapValue)) {
                    $lowerKey = "\0" . strtolower((string) $mapKey);

                    if (!isset($lowerAddressNameMap[$lowerKey])) {
                        $lowerAddressNameMap[$lowerKey] = $mapValue;
                    }
                }
            }
        }

        $modified = false;
        /** @var array<string, true> $allowedEntityAddresses */
        $allowedEntityAddresses = [];

        foreach (get_object_vars($typeHash) as $address => $targetType) {
            $addressStr = (string) $address;
            $lowerAddress = "\0" . strtolower($addressStr);
            $targetId = ($idHash instanceof \stdClass && isset($idHash->$addressStr) && is_string($idHash->$addressStr))
                ? $idHash->$addressStr
                : null;

            $allowed = false;

            if (is_string($targetType) && $targetType !== '' && $targetId !== null && $targetId !== '') {
                if ($this->acl->checkScope($targetType, Table::ACTION_READ)) {
                    $targetEntity = $this->entityManager->getEntityById($targetType, $targetId);

                    if (
                        $targetEntity !== null &&
                        $this->acl->checkEntityRead($targetEntity) &&
                        $this->canReadEntityName($targetEntity)
                    ) {
                        $allowed = true;
                    }
                }
            }

            if ($allowed) {
                $allowedEntityAddresses[$lowerAddress] = true;

                continue;
            }

            $modified = true;
            unset($typeHash->$addressStr);

            if ($idHash instanceof \stdClass) {
                unset($idHash->$addressStr);
            }

            if ($nameHash instanceof \stdClass) {
                if (isset($lowerAddressNameMap[$lowerAddress])) {
                    $nameHash->$addressStr = $lowerAddressNameMap[$lowerAddress];
                } else {
                    unset($nameHash->$addressStr);
                }
            }
        }

        if (!$canReadAddressNameMap && $nameHash instanceof \stdClass) {
            foreach (array_keys(get_object_vars($nameHash)) as $address) {
                $addressStr = (string) $address;

                if (!isset($allowedEntityAddresses["\0" . strtolower($addressStr)])) {
                    unset($nameHash->$addressStr);
                    $modified = true;
                }
            }
        }

        if (!$modified) {
            return;
        }

        if ($rawTypeHash instanceof \stdClass) {
            $entity->set('typeHash', $typeHash);
        }

        if ($idHash instanceof \stdClass) {
            $entity->set('idHash', $idHash);
        }

        if ($nameHash instanceof \stdClass) {
            $entity->set('nameHash', $nameHash);
        }
    }

    private function canReadEntityEmailAddress(string $entityType): bool
    {
        $forbiddenFields = $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);
        $forbiddenLinks = $this->acl->getScopeForbiddenLinkList($entityType, Table::ACTION_READ);

        return
            $this->acl->checkField($entityType, 'emailAddress', Table::ACTION_READ) &&
            !in_array('emailAddress', $forbiddenFields, true) &&
            !in_array('emailAddress', $forbiddenAttrs, true) &&
            !in_array('emailAddressData', $forbiddenAttrs, true) &&
            !in_array('emailAddresses', $forbiddenLinks, true) &&
            !in_array('emailAddresses', $forbiddenFields, true);
    }

    private function canReadEntityName(Entity $targetEntity): bool
    {
        $entityType = $targetEntity->getEntityType();

        if (!$this->canReadEntityEmailAddress($entityType)) {
            return false;
        }

        $forbiddenFields = $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);

        if (
            !$this->acl->checkField($entityType, Field::NAME, Table::ACTION_READ) ||
            in_array(Field::NAME, $forbiddenFields, true) ||
            in_array(Field::NAME, $forbiddenAttrs, true)
        ) {
            return false;
        }

        foreach (['firstName', 'middleName', 'lastName'] as $namePart) {
            if (!$targetEntity->hasAttribute($namePart)) {
                continue;
            }

            if (
                !$this->acl->checkField($entityType, $namePart, Table::ACTION_READ) ||
                in_array($namePart, $forbiddenFields, true) ||
                in_array($namePart, $forbiddenAttrs, true)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @throws Forbidden
     */
    protected function accessCheck(Entity $entity): void
    {
        if ($entity instanceof User) {
            if (!$this->acl->checkUserPermission($entity, Acl\Permission::USER_CALENDAR)) {
                throw new Forbidden();
            }

            return;
        }

        if (!$this->acl->check($entity, Table::ACTION_READ)) {
            throw new Forbidden();
        }
    }

    /**
     * @return RecordCollection<Entity>
     * @throws Forbidden
     * @throws NotFound
     * @throws Error
     * @throws BadRequest
     */
    public function findActivitiesEntityType(
        string $scope,
        string $id,
        string $entityType,
        bool $isHistory,
        SearchParams $searchParams
    ): RecordCollection {

        if (!$this->acl->checkScope($entityType)) {
            throw new Forbidden();
        }

        $entity = $this->entityManager->getEntityById($scope, $id);

        if (!$entity) {
            throw new NotFound();
        }

        $this->accessCheck($entity);

        if (!$this->metadata->get(['scopes', $entityType, 'activity'])) {
            throw new Error("Entity '$entityType' is not an activity.");
        }

        if (!$isHistory) {
            $statusList = $this->metadata->get(['scopes', $entityType, 'activityStatusList']) ??
                [Meeting::STATUS_PLANNED];
        } else {
            $statusList = $this->metadata->get(['scopes', $entityType, 'historyStatusList']) ??
                [Meeting::STATUS_HELD, Meeting::STATUS_NOT_HELD];
        }

        if ($entityType === Email::ENTITY_TYPE && $searchParams->getOrderBy() === 'dateStart') {
            $searchParams = $searchParams->withOrderBy('dateSent');
        }

        $service = $this->recordServiceContainer->get($entityType);

        $preparedSearchParams = $service->prepareSearchParams($searchParams);

        $offset = $searchParams->getOffset();
        $limit = $searchParams->getMaxSize();

        $baseQueryList = $this->getActivitiesQuery($entity, $entityType, $statusList);

        if (!is_array($baseQueryList)) {
            $baseQueryList = [$baseQueryList];
        }

        $queryList = [];

        $order = null;

        foreach ($baseQueryList as $i => $itemQuery) {
            $itemBuilder = $this->selectBuilderFactory
                ->create()
                ->clone($itemQuery)
                ->withSearchParams($preparedSearchParams)
                ->withComplexExpressionsForbidden()
                ->withWherePermissionCheck()
                ->buildQueryBuilder();

            if ($i === 0) {
                $order = $itemBuilder->build()->getOrder();
            }

            /** @noinspection PhpRedundantOptionalArgumentInspection */
            $itemBuilder
                ->limit(null, null)
                ->order([]);

            $queryList[] = $itemBuilder->build();
        }

        $query = $queryList[0];

        if (count($queryList) > 1) {
            $unionBuilder = $this->entityManager
                ->getQueryBuilder()
                ->union();

            foreach ($queryList as $subQuery) {
                $unionBuilder->query($subQuery);
            }

            if ($order !== null && count($order)) {
                $unionBuilder->order(
                    $order[0]->getExpression()->getValue(),
                    $order[0]->getDirection()
                );
            }

            $query = $unionBuilder->build();
        }

        /** @var UnionBuilder|SelectBuilder $builder */
        $builder = $this->entityManager
            ->getQueryBuilder()
            ->clone($query);

        if ($order && count($queryList) === 1) {
            $builder->order($order);
        }

        $builder->limit($offset, $limit);

        $sql = $this->entityManager->getQueryComposer()->compose($builder->build());

        $collection = $this->entityManager
            ->getCollectionFactory()
            ->createFromSthCollection(
                $this->entityManager
                    ->getRDBRepository($entityType)
                    ->findBySql($sql)
            );

        $loadProcessorParams = FieldLoaderParams::create();

        if ($preparedSearchParams->getSelect()) {
            $loadProcessorParams = $loadProcessorParams->withSelect($preparedSearchParams->getSelect());
        }

        $this->listLoadProcessor->processCollection($collection, $loadProcessorParams);

        foreach ($collection as $e) {
            $service->prepareEntityForOutput($e);
        }

        $countQuery = $this->entityManager->getQueryBuilder()
            ->select()
            ->fromQuery($query, 'c')
            ->select('COUNT:(c.id)', 'count')
            ->build();

        $sth = $this->entityManager->getQueryExecutor()->execute($countQuery);

        $row = $sth->fetch(PDO::FETCH_ASSOC);

        $total = $row['count'];

        return new RecordCollection($collection, $total);
    }

    /**
     * @return RecordCollection<Entity>
     * @throws NotFound
     * @throws Error
     * @throws Forbidden
     */
    public function getActivities(string $scope, string $id, FetchParams $params): RecordCollection
    {
        $entity = $this->entityManager->getEntityById($scope, $id);

        if (!$entity) {
            throw new NotFound();
        }

        $this->accessCheck($entity);

        $targetScope = $params->getEntityType();

        $fetchAll = empty($targetScope);

        if ($targetScope) {
            if (!$this->metadata->get(['scopes', $targetScope, 'activity'])) {
                throw new Error('Entity \'' . $targetScope . '\' is not an activity');
            }
        }

        $parts = [];

        /** @var string[] $entityTypeList */
        $entityTypeList = $this->config->get('activitiesEntityList') ??
            [Meeting::ENTITY_TYPE, Call::ENTITY_TYPE];

        foreach ($entityTypeList as $entityType) {
            if (!$fetchAll && $targetScope !== $entityType) {
                continue;
            }

            if (!$this->acl->checkScope($entityType)) {
                continue;
            }

            if (!$this->metadata->get('scopes.' . $entityType . '.activity')) {
                continue;
            }

            $statusList = $this->metadata->get(['scopes', $entityType, 'activityStatusList']) ??
                [Meeting::STATUS_PLANNED];

            $parts[$entityType] = $this->getActivitiesQuery($entity, $entityType, $statusList);
        }

        return $this->getResultFromQueryParts($parts, $scope, $params);
    }

    /**
     * @return RecordCollection<Entity>
     * @throws NotFound
     * @throws Error
     * @throws Forbidden
     */
    public function getHistory(string $scope, string $id, FetchParams $params): RecordCollection
    {
        $entity = $this->entityManager->getEntityById($scope, $id);

        if (!$entity) {
            throw new NotFound();
        }

        $this->accessCheck($entity);

        $targetScope = $params->getEntityType();

        $fetchAll = empty($targetScope);

        if ($targetScope) {
            if (!$this->metadata->get(['scopes', $targetScope, 'activity'])) {
                throw new Error('Entity \'' . $targetScope . '\' is not an activity');
            }
        }

        $parts = [];

        /** @var string[] $entityTypeList */
        $entityTypeList = $this->config->get('historyEntityList') ??
            [
                Meeting::ENTITY_TYPE,
                Call::ENTITY_TYPE,
                Email::ENTITY_TYPE
            ];

        foreach ($entityTypeList as $entityType) {
            if (!$fetchAll && $targetScope !== $entityType) {
                continue;
            }

            if (!$this->acl->checkScope($entityType)) {
                continue;
            }

            if (!$this->metadata->get('scopes.' . $entityType . '.activity')) {
                continue;
            }

            $statusList = $this->metadata->get(['scopes', $entityType, 'historyStatusList']) ??
                [Meeting::STATUS_HELD, Meeting::STATUS_NOT_HELD];

            $parts[$entityType] = $this->getActivitiesQuery($entity, $entityType, $statusList);
        }

        return $this->getResultFromQueryParts($parts, $scope, $params);
    }

    /**
     * @param string[] $statusList
     * @return Select|Select[]
     */
    protected function getActivitiesQuery(Entity $entity, string $scope, array $statusList = [])
    {
        $serviceName = 'Activities' . $entity->getEntityType();

        if ($this->serviceFactory->checkExists($serviceName)) {
            // For bc.
            $service = $this->serviceFactory->create($serviceName);

            $methodName = 'getActivities' . $scope . 'Query';

            if (method_exists($service, $methodName)) {
                return $service->$methodName($entity, $statusList);
            }
        }

        if ($scope === Meeting::ENTITY_TYPE) {
            return $this->getActivitiesMeetingQuery($entity, $statusList);
        }

        if ($scope === Call::ENTITY_TYPE) {
            return $this->getActivitiesCallQuery($entity, $statusList);
        }

        if ($scope === Email::ENTITY_TYPE) {
            return $this->getActivitiesEmailQuery($entity, $statusList);
        }

        return $this->getActivitiesBaseQuery($entity, $scope, $statusList);
    }

    /**
     * @param string[] $statusList
     */
    protected function getActivitiesBaseQuery(Entity $entity, string $scope, array $statusList = []): Select
    {
        $seed = $this->entityManager->getNewEntity($scope);

        try {
            $builder = $this->selectBuilderFactory
                ->create()
                ->from($scope)
                ->withStrictAccessControl()
                ->buildQueryBuilder()
                ->select([
                    'id',
                    'name',
                    ($seed->hasAttribute('dateStart') ? ['dateStart', 'dateStart'] : ['null', 'dateStart']),
                    ($seed->hasAttribute('dateEnd') ? ['dateEnd', 'dateEnd'] : ['null', 'dateEnd']),
                    ($seed->hasAttribute('dateStartDate') ?
                        ['dateStartDate', 'dateStartDate'] : ['null', 'dateStartDate']),
                    ($seed->hasAttribute('dateEndDate') ?
                        ['dateEndDate', 'dateEndDate'] : ['null', 'dateEndDate']),
                    ['"' . $scope . '"', '_scope'],
                    ($seed->hasAttribute('assignedUserId') ?
                        ['assignedUserId', 'assignedUserId'] : ['null', 'assignedUserId']),
                    ($seed->hasAttribute('assignedUserName') ? ['assignedUserName', 'assignedUserName'] :
                        ['null', 'assignedUserName']),
                    ($seed->hasAttribute('parentType') ? ['parentType', 'parentType'] : ['null', 'parentType']),
                    ($seed->hasAttribute('parentId') ? ['parentId', 'parentId'] : ['null', 'parentId']),
                    'status',
                    Field::CREATED_AT,
                    ['false', 'hasAttachment'],
                    ['null', 'fromEmailAddressName'],
                    ['null', 'fromString'],
                ]);
        } catch (BadRequest|Forbidden $e) {
            throw new RuntimeException($e->getMessage());
        }

        if ($entity->getEntityType() === User::ENTITY_TYPE) {
            $builder->where([
                'assignedUserId' => $entity->getId(),
            ]);
        } else {
            $builder->where([
                'parentId' => $entity->getId(),
                'parentType' => $entity->getEntityType(),
            ]);
        }

        $builder->where([
            'status' => $statusList,
        ]);

        return $builder->build();
    }

    public function removeReminder(string $id): void
    {
        $builder = $this->entityManager
            ->getQueryBuilder()
            ->delete()
            ->from(Reminder::ENTITY_TYPE)
            ->where([
                'id' => $id,
            ]);

        if (!$this->user->isEffectiveAdmin()) {
            $builder->where([
                'userId' => $this->user->getId(),
            ]);
        }

        $deleteQuery = $builder->build();

        $this->entityManager->getQueryExecutor()->execute($deleteQuery);
    }
}
