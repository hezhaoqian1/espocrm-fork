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

namespace Espo\Classes\FieldProcessing\Email;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\Loader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\Name\Field;
use Espo\Core\Name\Link;
use Espo\Core\ORM\EntityManager;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\User;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Part\Selection;
use Espo\ORM\QueryComposer\Util as QueryComposerUtil;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use PDO;
use RuntimeException;
use stdClass;

/**
 * @implements Loader<Email>
 * @implements BatchLoader<Email>
 */
class StringDataLoader implements Loader, BatchLoader
{
    private const LINK_EMAIL_ADDRESSES = Link::EMAIL_ADDRESSES;
    private const LINK_TO_EMAIL_ADDRESSES = 'toEmailAddresses';
    private const int BATCH_SIZE = 1000;
    private const int LOOKUP_SMALL_MAX_SIZE = 20;
    private const string EMAIL_ID_ALIAS = '__emailId';

    public function __construct(
        private EntityManager $entityManager,
        private User $user,
        private ?Acl $acl = null,
    ) {}

    public function process(Entity $entity, Params $params): void
    {
        /** @var Email $entity */

        if (!$this->canReadPersonStringData()) {
            return;
        }

        $canReadFrom = $this->canReadEmailAddressField(Email::ADDRESS_FROM);
        $canReadTo = $this->canReadEmailAddressField(Email::ADDRESS_TO);

        if (!$canReadFrom && !$canReadTo) {
            return;
        }

        $userEmailAddressIdList = $canReadFrom ? $this->getUserEmailAddressIdList() : [];
        $userId = $this->resolveUserId();
        $onlyName = $this->acl === null;

        if ($this->isSentEmail($entity, $userEmailAddressIdList, $userId, $canReadFrom)) {
            if (!$canReadTo) {
                return;
            }

            $entity->loadLinkMultipleField(self::LINK_TO_EMAIL_ADDRESSES);

            $idList = $entity->get('toEmailAddressesIds');
            $names = $entity->get('toEmailAddressesNames');

            if (empty($idList)) {
                return;
            }

            $list = [];

            foreach ($idList as $emailAddressId) {
                $person = $this->getEmailAddressRepository()->getEntityByAddressId($emailAddressId, null, $onlyName);

                if ($person !== null && $this->canReadPersonName($person)) {
                    $list[] = $person->get(Field::NAME);
                } else {
                    $list[] = $names->$emailAddressId;
                }
            }

            $entity->set('personStringData', 'To: ' . implode(', ', $list));

            return;
        }

        if (!$canReadFrom) {
            return;
        }

        /** @var ?string $fromEmailAddressId */
        $fromEmailAddressId = $entity->get('fromEmailAddressId');

        if (!$fromEmailAddressId) {
            return;
        }

        $person = $this->getEmailAddressRepository()->getEntityByAddressId($fromEmailAddressId, null, $onlyName);

        $resolvedFromName = ($person !== null && $this->canReadPersonName($person))
            ? $person->get(Field::NAME)
            : null;

        $fromName =
            (is_string($resolvedFromName) ? $resolvedFromName : null) ??
            $entity->get('fromName') ??
            $entity->get('fromEmailAddressName');

        $entity->set('personStringData', $fromName);
    }

    /**
     * @param Email[] $entityList
     */
    public function processBatch(array $entityList, Params $params): void
    {
        if ($entityList === []) {
            return;
        }

        if (!$this->canReadPersonStringData()) {
            return;
        }

        $canReadFrom = $this->canReadEmailAddressField(Email::ADDRESS_FROM);
        $canReadTo = $this->canReadEmailAddressField(Email::ADDRESS_TO);

        if (!$canReadFrom && !$canReadTo) {
            return;
        }

        $userEmailAddressIdList = $canReadFrom ? $this->getUserEmailAddressIdList() : [];
        $userId = $this->resolveUserId();

        /** @var Email[] $sentEmailList */
        $sentEmailList = [];
        /** @var Email[] $receivedEmailList */
        $receivedEmailList = [];

        foreach ($entityList as $entity) {
            if ($this->isSentEmail($entity, $userEmailAddressIdList, $userId, $canReadFrom)) {
                if ($canReadTo) {
                    $sentEmailList[] = $entity;
                }

                continue;
            }

            if ($canReadFrom) {
                $receivedEmailList[] = $entity;
            }
        }

        if ($sentEmailList === [] && $receivedEmailList === []) {
            return;
        }

        if ($sentEmailList !== []) {
            $this->batchLoadToEmailAddresses($sentEmailList);
        }

        /** @var array<string, string> $emailAddressIdMap */
        $emailAddressIdMap = [];

        foreach ($sentEmailList as $entity) {
            $idList = $entity->get('toEmailAddressesIds');

            if (!is_array($idList)) {
                continue;
            }

            foreach ($idList as $emailAddressId) {
                if ((!is_string($emailAddressId) && !is_int($emailAddressId)) || $emailAddressId === '') {
                    continue;
                }

                $emailAddressIdStr = (string) $emailAddressId;
                $emailAddressIdMap[$emailAddressIdStr] = $emailAddressIdStr;
            }
        }

        foreach ($receivedEmailList as $entity) {
            $fromEmailAddressId = $entity->get('fromEmailAddressId');

            if ((!is_string($fromEmailAddressId) && !is_int($fromEmailAddressId)) || !$fromEmailAddressId) {
                continue;
            }

            $fromEmailAddressIdStr = (string) $fromEmailAddressId;
            $emailAddressIdMap[$fromEmailAddressIdStr] = $fromEmailAddressIdStr;
        }

        $emailAddressNameMap = $emailAddressIdMap !== []
            ? $this->batchResolveEmailAddressNames(array_values($emailAddressIdMap))
            : [];

        foreach ($sentEmailList as $entity) {
            $idList = $entity->get('toEmailAddressesIds');
            $names = $entity->get('toEmailAddressesNames');

            if (!is_array($idList) || $idList === []) {
                continue;
            }

            $list = [];

            foreach ($idList as $emailAddressId) {
                if ((!is_string($emailAddressId) && !is_int($emailAddressId)) || $emailAddressId === '') {
                    continue;
                }

                $emailAddressIdStr = (string) $emailAddressId;
                $resolved = array_key_exists($emailAddressIdStr, $emailAddressNameMap)
                    ? $emailAddressNameMap[$emailAddressIdStr]
                    : false;

                if ($resolved === false) {
                    $name = $names instanceof stdClass
                        ? ($names->$emailAddressIdStr ?? null)
                        : null;
                } else {
                    $name = $resolved;
                }

                $list[] = $name;
            }

            $entity->set('personStringData', 'To: ' . implode(', ', $list));
        }

        foreach ($receivedEmailList as $entity) {
            $fromEmailAddressId = $entity->get('fromEmailAddressId');

            if ((!is_string($fromEmailAddressId) && !is_int($fromEmailAddressId)) || !$fromEmailAddressId) {
                continue;
            }

            $fromEmailAddressIdStr = (string) $fromEmailAddressId;
            $resolved = array_key_exists($fromEmailAddressIdStr, $emailAddressNameMap)
                ? $emailAddressNameMap[$fromEmailAddressIdStr]
                : false;

            $fromName = ($resolved !== false && $resolved !== null)
                ? $resolved
                : ($entity->get('fromName') ?? $entity->get('fromEmailAddressName'));

            $entity->set('personStringData', $fromName);
        }
    }

    private function resolveUserId(): ?string
    {
        if ($this->user->hasId()) {
            return $this->user->getId();
        }

        try {
            $id = $this->user->getId();

            return $id !== '' ? $id : null;
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * @return string[]
     */
    private function getUserEmailAddressIdList(): array
    {
        if ($this->resolveUserId() === null) {
            return [];
        }

        $userEmailAddressIdList = [];

        $emailAddressCollection = $this->entityManager
            ->getRelation($this->user, self::LINK_EMAIL_ADDRESSES)
            ->select([Attribute::ID])
            ->find();

        foreach ($emailAddressCollection as $emailAddress) {
            $userEmailAddressIdList[] = $emailAddress->getId();
        }

        return $userEmailAddressIdList;
    }

    /**
     * @param string[] $userEmailAddressIdList
     */
    private function isSentEmail(
        Email $entity,
        array $userEmailAddressIdList,
        ?string $userId,
        bool $canReadFrom,
    ): bool {
        if ($canReadFrom) {
            $fromEmailAddressId = $entity->get('fromEmailAddressId');

            if (
                (is_string($fromEmailAddressId) || is_int($fromEmailAddressId)) &&
                $fromEmailAddressId !== '' &&
                in_array((string) $fromEmailAddressId, $userEmailAddressIdList, true)
            ) {
                return true;
            }
        }

        return
            $userId !== null &&
            $entity->get('createdById') === $userId &&
            $entity->getStatus() === Email::STATUS_SENT;
    }

    /**
     * @param Email[] $sentEmailList
     */
    private function batchLoadToEmailAddresses(array $sentEmailList): void
    {
        $ormDefs = $this->entityManager->getDefs();
        $emailEntityDefs = $ormDefs->hasEntity(Email::ENTITY_TYPE)
            ? $ormDefs->getEntity(Email::ENTITY_TYPE)
            : null;
        $relationDefs = $emailEntityDefs?->hasRelation(self::LINK_TO_EMAIL_ADDRESSES)
            ? $emailEntityDefs->getRelation(self::LINK_TO_EMAIL_ADDRESSES)
            : null;

        if (!$this->canBatchLoadToEmailAddresses($emailEntityDefs, $relationDefs)) {
            foreach ($sentEmailList as $email) {
                $email->loadLinkMultipleField(self::LINK_TO_EMAIL_ADDRESSES);
            }

            return;
        }

        $emailAddressDefs = $ormDefs->hasEntity(EmailAddress::ENTITY_TYPE)
            ? $ormDefs->getEntity(EmailAddress::ENTITY_TYPE)
            : null;

        /** @var array<string, string> $emailIdMap */
        $emailIdMap = [];

        foreach ($sentEmailList as $email) {
            if (!$email->hasId()) {
                continue;
            }

            $ownerKey = $email->get(Attribute::ID);

            if ((!is_string($ownerKey) && !is_int($ownerKey)) || $ownerKey === '') {
                continue;
            }

            $ownerKeyStr = (string) $ownerKey;
            $emailIdMap[$ownerKeyStr] = $ownerKeyStr;
        }

        if ($emailIdMap === []) {
            foreach ($sentEmailList as $email) {
                $email->setLinkMultipleFieldData(self::LINK_TO_EMAIL_ADDRESSES, [], (object) []);
            }

            return;
        }

        $rawMiddleName = $relationDefs?->getParam(RelationParam::RELATION_NAME);
        $middleName = is_string($rawMiddleName) && $rawMiddleName !== ''
            ? $rawMiddleName
            : 'emailEmailAddress';

        $fromAlias = lcfirst(EmailAddress::ENTITY_TYPE);
        $middleAlias = lcfirst($middleName);

        if ($middleAlias === $fromAlias) {
            $middleAlias .= 'Middle';
        }

        $foreignKey = $relationDefs !== null && $relationDefs->hasForeignKey() && $relationDefs->getForeignKey() !== ''
            ? $relationDefs->getForeignKey()
            : Attribute::ID;
        $nearKey = $relationDefs !== null && $relationDefs->hasMidKey() && $relationDefs->getMidKey() !== ''
            ? $relationDefs->getMidKey()
            : 'emailId';
        $distantKey = $relationDefs !== null &&
            $relationDefs->hasForeignMidKey() &&
            $relationDefs->getForeignMidKey() !== ''
            ? $relationDefs->getForeignMidKey()
            : 'emailAddressId';

        $relationConditions = $relationDefs !== null
            ? $relationDefs->getParam(RelationParam::CONDITIONS)
            : ['addressType' => 'to'];

        $orderParams = $this->getToEmailAddressesOrderParams($emailEntityDefs, $relationDefs, $emailAddressDefs);
        $orderBy = $orderParams['orderBy'] ?? null;
        $order = $orderParams['order'] ?? null;

        if ($orderBy !== null) {
            $orderBy = $this->applyRelationAliasToOrderBy($orderBy, $middleAlias);
        }

        /** @var array<int, Selection|string> $selectItems */
        $selectItems = [Attribute::ID, Field::NAME];

        if (
            is_string($orderBy) &&
            !in_array($orderBy, [Attribute::ID, Field::NAME], true) &&
            !str_contains($orderBy, '.') &&
            ($emailAddressDefs === null || $emailAddressDefs->hasAttribute($orderBy))
        ) {
            $selectItems[] = $orderBy;
        }

        $selectItems[] = Selection::create(
            Expression::column($middleAlias . '.' . $nearKey),
            self::EMAIL_ID_ALIAS,
        );

        /** @var array<string, array{ids: string[], names: stdClass}> $groupedRows */
        $groupedRows = [];

        $queryBuilder = $this->entityManager->getQueryBuilder();
        $queryExecutor = $this->entityManager->getQueryExecutor();

        foreach (array_chunk(array_values($emailIdMap), self::BATCH_SIZE) as $chunk) {
            $joinWhere = [
                $distantKey . ':' => $foreignKey,
                $nearKey => $chunk,
                Attribute::DELETED => false,
            ];

            if (is_array($relationConditions) && $relationConditions !== []) {
                $prefixedConditions = $this->prefixRelationConditions($relationConditions, $middleAlias);

                if ($prefixedConditions !== []) {
                    $joinWhere[] = $prefixedConditions;
                }
            }

            $selectBuilder = $queryBuilder
                ->select()
                ->from(EmailAddress::ENTITY_TYPE, $fromAlias)
                ->select($selectItems)
                ->join(ucfirst($middleName), $middleAlias, $joinWhere);

            if ($orderBy !== null && $orderBy !== []) {
                /** @var string|non-empty-array<int, string[]> $orderByParam */
                $orderByParam = $orderBy;
                $selectBuilder->order($orderByParam, $order);
            }

            $sth = $queryExecutor->execute($selectBuilder->build());

            while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
                $rawEmailId = $row[self::EMAIL_ID_ALIAS] ?? null;
                $rawId = $row[Attribute::ID] ?? null;

                if (
                    (!is_string($rawEmailId) && !is_int($rawEmailId)) ||
                    (!is_string($rawId) && !is_int($rawId)) ||
                    $rawEmailId === '' ||
                    $rawId === ''
                ) {
                    continue;
                }

                $emailId = (string) $rawEmailId;
                $id = (string) $rawId;

                if (!isset($groupedRows[$emailId])) {
                    $groupedRows[$emailId] = [
                        'ids' => [],
                        'names' => (object) [],
                    ];
                }

                $groupedRows[$emailId]['ids'][] = $id;
                $groupedRows[$emailId]['names']->$id = $row[Field::NAME] ?? null;
            }
        }

        foreach ($sentEmailList as $email) {
            $ownerKey = $email->hasId() ? $email->get(Attribute::ID) : null;
            $ownerKeyStr = (is_string($ownerKey) || is_int($ownerKey)) && $ownerKey !== ''
                ? (string) $ownerKey
                : null;
            $data = $ownerKeyStr !== null ? ($groupedRows[$ownerKeyStr] ?? null) : null;

            $ids = $data['ids'] ?? [];
            $names = $data !== null ? clone $data['names'] : (object) [];

            $email->setLinkMultipleFieldData(self::LINK_TO_EMAIL_ADDRESSES, $ids, $names);
        }
    }

    private function canBatchLoadToEmailAddresses(?EntityDefs $emailEntityDefs, ?RelationDefs $relationDefs): bool
    {
        if (
            $relationDefs !== null &&
            (
                !$relationDefs->hasParam(RelationParam::TYPE) ||
                !$relationDefs->isManyToMany() ||
                $relationDefs->tryGetForeignEntityType() !== EmailAddress::ENTITY_TYPE ||
                ($relationDefs->hasKey() && $relationDefs->getKey() !== Attribute::ID)
            )
        ) {
            return false;
        }

        if ($emailEntityDefs !== null) {
            if ($emailEntityDefs->hasAttribute(self::LINK_TO_EMAIL_ADDRESSES . 'Types')) {
                return false;
            }

            $columns = $emailEntityDefs->tryGetField(self::LINK_TO_EMAIL_ADDRESSES)?->getParam('columns');

            if (!empty($columns)) {
                return false;
            }
        }

        return true;
    }

    private function canReadPersonStringData(): bool
    {
        if ($this->acl === null) {
            return true;
        }

        $forbiddenFields = $this->acl->getScopeForbiddenFieldList(Email::ENTITY_TYPE);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList(Email::ENTITY_TYPE);

        return
            $this->acl->checkField(Email::ENTITY_TYPE, 'personStringData', Table::ACTION_READ) &&
            !in_array('personStringData', $forbiddenFields, true) &&
            !in_array('personStringData', $forbiddenAttrs, true);
    }

    private function canReadEmailAddressField(string $field): bool
    {
        if ($this->acl === null) {
            return true;
        }

        $forbiddenFields = $this->acl->getScopeForbiddenFieldList(Email::ENTITY_TYPE);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList(Email::ENTITY_TYPE);
        $forbiddenLinks = $this->acl->getScopeForbiddenLinkList(Email::ENTITY_TYPE);

        if (
            !$this->acl->checkField(Email::ENTITY_TYPE, $field, Table::ACTION_READ) ||
            in_array($field, $forbiddenFields, true) ||
            in_array($field, $forbiddenAttrs, true)
        ) {
            return false;
        }

        if ($field === Email::ADDRESS_FROM) {
            return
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

        $link = $field . 'EmailAddresses';

        return
            !in_array($link, $forbiddenFields, true) &&
            !in_array($link, $forbiddenLinks, true) &&
            !in_array($link . 'Ids', $forbiddenAttrs, true) &&
            !in_array($link . 'Names', $forbiddenAttrs, true);
    }

    private function canReadPersonName(Entity $person): bool
    {
        if ($this->acl === null) {
            return true;
        }

        $entityType = $person->getEntityType();

        if (!$this->acl->checkEntityRead($person)) {
            return false;
        }

        $forbiddenFields = $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenAttrs = $this->acl->getScopeForbiddenAttributeList($entityType, Table::ACTION_READ);
        $forbiddenLinks = $this->acl->getScopeForbiddenLinkList($entityType, Table::ACTION_READ);

        if (
            !$this->acl->checkField($entityType, 'emailAddress', Table::ACTION_READ) ||
            in_array('emailAddress', $forbiddenFields, true) ||
            in_array('emailAddress', $forbiddenAttrs, true) ||
            in_array('emailAddressData', $forbiddenAttrs, true) ||
            in_array('emailAddresses', $forbiddenLinks, true) ||
            in_array('emailAddresses', $forbiddenFields, true)
        ) {
            return false;
        }

        if (
            !$this->acl->checkField($entityType, Field::NAME, Table::ACTION_READ) ||
            in_array(Field::NAME, $forbiddenFields, true) ||
            in_array(Field::NAME, $forbiddenAttrs, true)
        ) {
            return false;
        }

        foreach (['firstName', 'middleName', 'lastName'] as $namePart) {
            if (!$person->hasAttribute($namePart)) {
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
     * @param string[] $emailAddressIdList
     * @return array<string, string|null|false>
     */
    private function batchResolveEmailAddressNames(array $emailAddressIdList): array
    {
        /** @var array<int|string, int> $seenCountByAddress */
        $seenCountByAddress = [];
        /** @var array<int|string, list<array{string, string}>> $candidatesByAddress */
        $candidatesByAddress = [];
        /** @var array<string, array<int|string, string>> $idsByEntityType */
        $idsByEntityType = [];

        foreach (array_chunk($emailAddressIdList, self::BATCH_SIZE) as $chunk) {
            if (count($chunk) === 1) {
                $itemList = $this->entityManager
                    ->getRDBRepository(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
                    ->sth()
                    ->select(['emailAddressId', 'entityType', 'entityId'])
                    ->where([
                        'emailAddressId' => $chunk[0],
                    ])
                    ->order([
                        ['primary', 'DESC'],
                        ['LIST:entityType:User,Contact,Lead,Account'],
                    ])
                    ->limit(0, self::LOOKUP_SMALL_MAX_SIZE)
                    ->find();

                foreach ($itemList as $item) {
                    $this->collectEntityEmailAddressCandidate(
                        $item->get('emailAddressId'),
                        $item->get('entityType'),
                        $item->get('entityId'),
                        $seenCountByAddress,
                        $candidatesByAddress,
                        $idsByEntityType,
                    );
                }

                continue;
            }

            /** @noinspection PhpDeprecationInspection */
            $pdo = $this->entityManager->getPDO();
            $isPgsql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
            $sql = $this->buildRankedEntityEmailAddressSql(count($chunk), $isPgsql);
            $sth = $pdo->prepare($sql);

            if ($sth === false) {
                throw new RuntimeException('Failed to prepare EntityEmailAddress batch query.');
            }

            $sth->execute(array_values($chunk));

            while (is_array($row = $sth->fetch(PDO::FETCH_ASSOC))) {
                $this->collectEntityEmailAddressCandidate(
                    $row['email_address_id'] ?? null,
                    $row['entity_type'] ?? null,
                    $row['entity_id'] ?? null,
                    $seenCountByAddress,
                    $candidatesByAddress,
                    $idsByEntityType,
                );
            }
        }

        $ormDefs = $this->entityManager->getDefs();

        /** @var array<string, array<string, string|null|false>> $resolvedEntityNames */
        $resolvedEntityNames = [];

        foreach ($idsByEntityType as $itemEntityType => $idMap) {
            if (!$ormDefs->hasEntity($itemEntityType)) {
                continue;
            }

            $select = null;

            if ($this->acl === null) {
                $entityDefs = $ormDefs->getEntity($itemEntityType);
                $canSelectNameOnly = false;

                if ($entityDefs->hasAttribute(Field::NAME)) {
                    $nameAttr = $entityDefs->getAttribute(Field::NAME);
                    $canSelectNameOnly =
                        !$nameAttr->isNotStorable() ||
                        $nameAttr->getType() === Entity::FOREIGN ||
                        (bool) $nameAttr->getParam('select');
                }

                if ($canSelectNameOnly) {
                    $select = [Attribute::ID, Field::NAME];

                    if ($itemEntityType === User::ENTITY_TYPE) {
                        $select[] = 'isActive';
                    }
                }
            }

            $repository = $this->entityManager->getRDBRepository($itemEntityType);

            foreach (array_chunk(array_values($idMap), self::BATCH_SIZE) as $chunk) {
                $builder = $select !== null
                    ? $repository->select($select)->where([Attribute::ID => $chunk])
                    : $repository->where([Attribute::ID => $chunk]);

                $collection = $builder
                    ->sth()
                    ->find();

                foreach ($collection as $entity) {
                    if ($entity instanceof User && !$entity->isActive()) {
                        continue;
                    }

                    if (!$this->canReadPersonName($entity)) {
                        $resolvedEntityNames[$itemEntityType][$entity->getId()] = false;

                        continue;
                    }

                    $name = $entity->get(Field::NAME);

                    $resolvedEntityNames[$itemEntityType][$entity->getId()] = is_string($name) ? $name : null;
                }
            }
        }

        /** @var array<string, string|null|false> $emailAddressNameMap */
        $emailAddressNameMap = [];

        foreach ($emailAddressIdList as $emailAddressId) {
            $resolvedName = false;

            foreach ($candidatesByAddress[$emailAddressId] ?? [] as [$itemEntityType, $itemEntityId]) {
                if (
                    isset($resolvedEntityNames[$itemEntityType]) &&
                    array_key_exists($itemEntityId, $resolvedEntityNames[$itemEntityType])
                ) {
                    $resolvedName = $resolvedEntityNames[$itemEntityType][$itemEntityId];

                    break;
                }
            }

            $emailAddressNameMap[$emailAddressId] = $resolvedName;
        }

        return $emailAddressNameMap;
    }

    /**
     * @param positive-int $addressCount
     */
    private function buildRankedEntityEmailAddressSql(int $addressCount, bool $isPgsql): string
    {
        $q = $isPgsql ? '"' : '`';
        $deletedFalse = $isPgsql ? 'FALSE' : '0';
        $placeholders = implode(', ', array_fill(0, $addressCount, '?'));
        $maxPerAddress = self::LOOKUP_SMALL_MAX_SIZE;

        return
            "SELECT {$q}ranked{$q}.{$q}email_address_id{$q}, {$q}ranked{$q}.{$q}entity_type{$q}, {$q}ranked{$q}.{$q}entity_id{$q} " .
            "FROM (" .
                "SELECT " .
                    "{$q}eea{$q}.{$q}email_address_id{$q}, " .
                    "{$q}eea{$q}.{$q}entity_type{$q}, " .
                    "{$q}eea{$q}.{$q}entity_id{$q}, " .
                    "ROW_NUMBER() OVER (" .
                        "PARTITION BY {$q}eea{$q}.{$q}email_address_id{$q} " .
                        "ORDER BY {$q}eea{$q}.{$q}primary{$q} DESC" . ($isPgsql ? ' NULLS LAST' : '') . ", " .
                        "CASE {$q}eea{$q}.{$q}entity_type{$q} " .
                            "WHEN 'User' THEN 1 " .
                            "WHEN 'Contact' THEN 2 " .
                            "WHEN 'Lead' THEN 3 " .
                            "WHEN 'Account' THEN 4 " .
                            "ELSE 5 " .
                        "END" .
                    ") AS {$q}__rn{$q} " .
                "FROM {$q}entity_email_address{$q} AS {$q}eea{$q} " .
                "WHERE {$q}eea{$q}.{$q}email_address_id{$q} IN ({$placeholders}) AND {$q}eea{$q}.{$q}deleted{$q} = {$deletedFalse}" .
            ") AS {$q}ranked{$q} " .
            "WHERE {$q}ranked{$q}.{$q}__rn{$q} <= {$maxPerAddress} " .
            "ORDER BY {$q}ranked{$q}.{$q}email_address_id{$q}, {$q}ranked{$q}.{$q}__rn{$q}";
    }

    /**
     * @param array<int|string, int> $seenCountByAddress
     * @param array<int|string, list<array{string, string}>> $candidatesByAddress
     * @param array<string, array<int|string, string>> $idsByEntityType
     */
    private function collectEntityEmailAddressCandidate(
        mixed $rawEmailAddressId,
        mixed $itemEntityType,
        mixed $itemEntityId,
        array &$seenCountByAddress,
        array &$candidatesByAddress,
        array &$idsByEntityType,
    ): void {
        if ((!is_string($rawEmailAddressId) && !is_int($rawEmailAddressId)) || $rawEmailAddressId === '') {
            return;
        }

        $emailAddressId = (string) $rawEmailAddressId;
        $seenCount = $seenCountByAddress[$emailAddressId] ?? 0;

        if ($seenCount >= self::LOOKUP_SMALL_MAX_SIZE) {
            return;
        }

        $seenCountByAddress[$emailAddressId] = $seenCount + 1;

        if (
            !is_string($itemEntityType) ||
            $itemEntityType === '' ||
            (!is_string($itemEntityId) && !is_int($itemEntityId)) ||
            $itemEntityId === ''
        ) {
            return;
        }

        if (!$this->entityManager->hasRepository($itemEntityType)) {
            return;
        }

        $itemEntityIdStr = (string) $itemEntityId;

        $candidatesByAddress[$emailAddressId][] = [$itemEntityType, $itemEntityIdStr];
        $idsByEntityType[$itemEntityType][$itemEntityIdStr] = $itemEntityIdStr;
    }

    /**
     * @return ?array{
     *     orderBy: string|array<mixed>,
     *     order: (Order::ASC|Order::DESC)|null,
     * }
     */
    private function getToEmailAddressesOrderParams(
        ?EntityDefs $emailEntityDefs,
        ?RelationDefs $relationDefs,
        ?EntityDefs $emailAddressDefs,
    ): ?array {
        $idsAttribute = self::LINK_TO_EMAIL_ADDRESSES . 'Ids';

        if ($emailEntityDefs !== null && $emailEntityDefs->hasAttribute($idsAttribute)) {
            $idsAttrDefs = $emailEntityDefs->getAttribute($idsAttribute);
            $attrOrderBy = $idsAttrDefs->getParam('orderBy');

            if (is_string($attrOrderBy) && $attrOrderBy !== '' || is_array($attrOrderBy) && $attrOrderBy !== []) {
                return [
                    'orderBy' => $attrOrderBy,
                    'order' => $this->normalizeOrderDirection($idsAttrDefs->getParam('orderDirection')) ?? Order::ASC,
                ];
            }
        }

        if ($relationDefs !== null) {
            $relOrderBy = $relationDefs->getParam('orderBy');

            if (is_string($relOrderBy) && $relOrderBy !== '' || is_array($relOrderBy) && $relOrderBy !== []) {
                return [
                    'orderBy' => $relOrderBy,
                    'order' => $this->normalizeOrderDirection($relationDefs->getParam('order')) ?? Order::ASC,
                ];
            }
        }

        if ($emailAddressDefs === null) {
            return [
                'orderBy' => Field::NAME,
                'order' => Order::ASC,
            ];
        }

        $collectionDefs = $emailAddressDefs->getParam('collection');

        if (!is_array($collectionDefs)) {
            return null;
        }

        $colOrderBy = $collectionDefs['orderBy'] ?? null;
        $colOrder = $collectionDefs['order'] ?? Order::ASC;

        if (!is_string($colOrderBy) || $colOrderBy === '' || !$emailAddressDefs->hasAttribute($colOrderBy)) {
            return null;
        }

        return [
            'orderBy' => $colOrderBy,
            'order' => $this->normalizeOrderDirection($colOrder) ?? Order::ASC,
        ];
    }

    /**
     * @return (Order::ASC|Order::DESC)|null
     */
    private function normalizeOrderDirection(mixed $direction): ?string
    {
        if (is_bool($direction)) {
            return $direction ? Order::DESC : Order::ASC;
        }

        if (!is_string($direction) || $direction === '') {
            return null;
        }

        $upper = strtoupper($direction);

        return $upper === Order::DESC ? Order::DESC : Order::ASC;
    }

    /**
     * @param string|array<mixed> $orderBy
     * @return string|array<int, array{0: string|int, 1?: string|array<mixed>}>
     */
    private function applyRelationAliasToOrderBy(string|array $orderBy, string $middleAlias): string|array
    {
        $rewrite = static function (string $expr) use ($middleAlias): string {
            if (str_contains($expr, '@relation.')) {
                return str_replace('@relation.', $middleAlias . '.', $expr);
            }

            return $expr;
        };

        if (is_string($orderBy)) {
            return $rewrite($orderBy);
        }

        $normalized = [];

        foreach ($orderBy as $item) {
            if (is_string($item)) {
                $normalized[] = [$rewrite($item)];

                continue;
            }

            if (is_int($item)) {
                $normalized[] = [$item];

                continue;
            }

            if (!is_array($item) || !array_key_exists(0, $item)) {
                continue;
            }

            $expr = $item[0];

            if ($expr instanceof Expression) {
                $expr = $expr->getValue();
            }

            if (is_string($expr)) {
                $expr = $rewrite($expr);
            } elseif (!is_int($expr)) {
                continue;
            }

            if (!array_key_exists(1, $item) || $item[1] === null) {
                $normalized[] = [$expr];

                continue;
            }

            if (is_array($item[1])) {
                $normalized[] = [$expr, $item[1]];

                continue;
            }

            $dir = $this->normalizeOrderDirection($item[1]);

            if ($dir !== null) {
                $normalized[] = [$expr, $dir];

                continue;
            }

            $normalized[] = [$expr];
        }

        return $normalized;
    }

    /**
     * @param array<int|string, mixed> $conditions
     * @return array<int|string, mixed>
     */
    private function prefixRelationConditions(array $conditions, string $middleAlias): array
    {
        $prefixed = [];

        foreach ($conditions as $key => $value) {
            if (is_int($key)) {
                $prefixed[] = is_array($value)
                    ? $this->prefixRelationConditions($value, $middleAlias)
                    : $this->rewriteRelationAliasValue($value, $middleAlias, true);

                continue;
            }

            $trimmedKey = trim($key);

            if (in_array($trimmedKey, ['AND', 'OR', 'NOT'], true)) {
                $nestedValue = is_array($value)
                    ? $this->prefixRelationConditions($value, $middleAlias)
                    : $this->rewriteRelationAliasValue($value, $middleAlias, false);

                if (array_key_exists($trimmedKey, $prefixed)) {
                    $prefixed[] = [$trimmedKey => $nestedValue];

                    continue;
                }

                $prefixed[$trimmedKey] = $nestedValue;

                continue;
            }

            if ($trimmedKey === 'EXISTS') {
                $rewrittenValue = $this->rewriteRelationAliasSubquery($value, $middleAlias);

                if (array_key_exists($trimmedKey, $prefixed)) {
                    $prefixed[] = [$trimmedKey => $rewrittenValue];

                    continue;
                }

                $prefixed[$trimmedKey] = $rewrittenValue;

                continue;
            }

            $ltrimmedKey = ltrim($key);
            $rtrimmedKey = rtrim($ltrimmedKey);
            $newKey = $key;

            if (str_contains($ltrimmedKey, '@relation.')) {
                $newKey = str_replace('@relation.', $middleAlias . '.', $ltrimmedKey);
            } else {
                $keyWithoutColon = str_ends_with($rtrimmedKey, ':')
                    ? substr($rtrimmedKey, 0, -1)
                    : $rtrimmedKey;

                [$expr] = QueryComposerUtil::splitWhereKey($keyWithoutColon);

                if (
                    $expr !== '' &&
                    !str_contains($expr, '.') &&
                    !QueryComposerUtil::isComplexExpression($expr)
                ) {
                    $newKey = $middleAlias . '.' . $ltrimmedKey;
                }
            }

            $newValue = str_ends_with($rtrimmedKey, '=s')
                ? $this->rewriteRelationAliasSubquery($value, $middleAlias)
                : $this->rewriteRelationAliasValue($value, $middleAlias, str_ends_with($rtrimmedKey, ':'));

            if (array_key_exists($newKey, $prefixed)) {
                $prefixed[] = [$newKey => $newValue];

                continue;
            }

            $prefixed[$newKey] = $newValue;
        }

        return $prefixed;
    }

    private function rewriteRelationAliasValue(mixed $value, string $middleAlias, bool $rewriteStrings): mixed
    {
        if ($value instanceof Expression) {
            $expr = $value->getValue();

            return str_contains($expr, '@relation.')
                ? Expression::create(str_replace('@relation.', $middleAlias . '.', $expr))
                : $value;
        }

        if (is_string($value)) {
            return $rewriteStrings && str_contains($value, '@relation.')
                ? str_replace('@relation.', $middleAlias . '.', $value)
                : $value;
        }

        if (is_array($value)) {
            $rewritten = [];

            foreach ($value as $k => $v) {
                $rewritten[$k] = $this->rewriteRelationAliasValue($v, $middleAlias, $rewriteStrings);
            }

            return $rewritten;
        }

        return $value;
    }

    private function rewriteRelationAliasSubquery(mixed $value, string $middleAlias): mixed
    {
        if (!is_array($value)) {
            return $this->rewriteRelationAliasValue($value, $middleAlias, false);
        }

        $rewritten = [];

        foreach ($value as $k => $v) {
            if (!is_string($k)) {
                $rewritten[$k] = is_array($v)
                    ? $this->rewriteRelationAliasSubquery($v, $middleAlias)
                    : $this->rewriteRelationAliasValue($v, $middleAlias, true);

                continue;
            }

            $trimmedK = trim($k);
            $rtrimmedK = rtrim($k);
            $newK = str_contains($k, '@relation.')
                ? str_replace('@relation.', $middleAlias . '.', $k)
                : $k;

            if ($trimmedK === 'joinConditions' && is_array($v)) {
                $rewrittenConds = [];

                foreach ($v as $joinAlias => $joinCond) {
                    $rewrittenConds[$joinAlias] = $this->rewriteRelationAliasSubquery($joinCond, $middleAlias);
                }

                $rewritten[$newK] = $rewrittenConds;

                continue;
            }

            if (
                $trimmedK === 'EXISTS' ||
                str_ends_with($rtrimmedK, '=s') ||
                in_array(
                    $trimmedK,
                    [
                        'whereClause',
                        'havingClause',
                        'conditions',
                        'selectParams',
                        'fromQuery',
                        'joins',
                        'leftJoins',
                        'AND',
                        'OR',
                        'NOT',
                    ],
                    true,
                )
            ) {
                $rewritten[$newK] = $this->rewriteRelationAliasSubquery($v, $middleAlias);

                continue;
            }

            if (
                str_ends_with($rtrimmedK, ':') ||
                in_array($trimmedK, ['select', 'groupBy', 'orderBy'], true)
            ) {
                $rewritten[$newK] = $this->rewriteRelationAliasValue($v, $middleAlias, true);

                continue;
            }

            $rewritten[$newK] = $this->rewriteRelationAliasValue($v, $middleAlias, false);
        }

        return $rewritten;
    }

    private function getEmailAddressRepository(): EmailAddressRepository
    {
        /** @var EmailAddressRepository */
        return $this->entityManager->getRepository('EmailAddress');
    }
}
