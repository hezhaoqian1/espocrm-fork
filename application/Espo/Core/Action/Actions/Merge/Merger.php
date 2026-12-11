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

namespace Espo\Core\Action\Actions\Merge;

use Espo\Core\Acl;
use Espo\Core\Acl\GlobalRestriction;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\Action\Params;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Name\Field;
use Espo\Core\Name\Link;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\ObjectUtil;
use Espo\Entities\Attachment;
use Espo\Entities\EmailAddress;
use Espo\Entities\Note;
use Espo\Entities\PhoneNumber;
use Espo\Entities\Portal;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Type\RelationType;
use PDO;
use stdClass;

class Merger
{
    private const int PREFETCH_CHUNK_SIZE = 200;

    public function __construct(
        private Acl $acl,
        private Metadata $metadata,
        private EntityManager $entityManager,
        private ServiceContainer $serviceContainer
    ) {}

    /**
     * @param string[] $sourceIdList
     * @throws NotFound
     * @throws Forbidden
     * @throws Conflict
     * @throws BadRequest
     * @noinspection PhpDocRedundantThrowsInspection
     */
    public function process(Params $params, array $sourceIdList, stdClass $data): void
    {
        $this->entityManager->getTransactionManager()->run(function () use ($params, $sourceIdList, $data) {
            $this->processInternal($params, $sourceIdList, $data);
        });
    }

    /**
     * @param string[] $sourceIdList
     * @throws NotFound
     * @throws Forbidden
     * @throws Conflict
     * @throws BadRequest
     */
    private function processInternal(Params $params, array $sourceIdList, stdClass $data): void
    {
        $clonedData = ObjectUtil::clone($data);

        $entityType = $params->getEntityType();
        $id = $params->getId();

        if (
            $entityType === '' ||
            trim($entityType) !== $entityType ||
            $id === '' ||
            trim($id) !== $id
        ) {
            throw new BadRequest("Invalid target entity type or ID.");
        }

        $uniqueSourceIdList = $this->validateAndDeduplicateSourceIds($sourceIdList, $id);

        if (
            !$this->acl->tryCheck($entityType, Table::ACTION_READ) ||
            !$this->acl->tryCheck($entityType, Table::ACTION_EDIT) ||
            !$this->acl->tryCheck($entityType, Table::ACTION_DELETE)
        ) {
            throw new Forbidden("No read, edit or delete access.");
        }

        if (
            !$this->entityManager->hasRepository($entityType) ||
            !$this->entityManager->getRepository($entityType) instanceof RDBRepository ||
            $this->metadata->get(['entityDefs', $entityType, 'skipRebuild'])
        ) {
            throw new Forbidden("Entity type '{$entityType}' is not supported.");
        }

        $entity = $this->entityManager->getEntityById($entityType, $id);

        if (!$entity) {
            throw new NotFound("Record not found.");
        }

        if (
            !$this->acl->tryCheck($entity, Table::ACTION_READ) ||
            !$this->acl->tryCheck($entity, Table::ACTION_EDIT)
        ) {
            throw new Forbidden("No read or edit access.");
        }

        $service = $this->serviceContainer->get($entityType);

        $service->filterUpdateInput($clonedData);

        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        $forbiddenReadFieldList = $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_READ);
        $forbiddenEditFieldList = $this->acl->getScopeForbiddenFieldList($entityType, Table::ACTION_EDIT);

        $hasPhoneNumber =
            $entityDefs->hasField(Field::PHONE_NUMBER) &&
            $entityDefs->getField(Field::PHONE_NUMBER)->getType() === FieldType::PHONE &&
            !in_array(Field::PHONE_NUMBER, $forbiddenReadFieldList, true) &&
            !in_array(Field::PHONE_NUMBER, $forbiddenEditFieldList, true);

        $hasEmailAddress =
            $entityDefs->hasField(Field::EMAIL_ADDRESS) &&
            $entityDefs->getField(Field::EMAIL_ADDRESS)->getType() === FieldType::EMAIL &&
            !in_array(Field::EMAIL_ADDRESS, $forbiddenReadFieldList, true) &&
            !in_array(Field::EMAIL_ADDRESS, $forbiddenEditFieldList, true);

        if (
            $hasPhoneNumber &&
            property_exists($clonedData, Field::PHONE_NUMBER) &&
            $clonedData->{Field::PHONE_NUMBER} !== null &&
            !is_string($clonedData->{Field::PHONE_NUMBER})
        ) {
            throw new BadRequest("Invalid 'phoneNumber'.");
        }

        if (
            $hasEmailAddress &&
            property_exists($clonedData, Field::EMAIL_ADDRESS) &&
            $clonedData->{Field::EMAIL_ADDRESS} !== null &&
            !is_string($clonedData->{Field::EMAIL_ADDRESS})
        ) {
            throw new BadRequest("Invalid 'emailAddress'.");
        }

        $entity->setMultiple($clonedData);

        $this->unsetNotActualAttributes($entity);

        if (!$service->checkAssignment($entity)) {
            throw new Forbidden("Assignment permission failure.");
        }

        $sourceEntityList = $this->fetchSourceEntityList($entityType, $uniqueSourceIdList);

        if ($hasPhoneNumber) {
            $phoneNumberToRelateList = $this->fetchEntityPhoneNumberList($entity);
        }

        if ($hasEmailAddress) {
            $emailAddressToRelateList = $this->fetchEntityEmailAddressList($entity);
        }

        foreach ($sourceEntityList as $sourceEntity) {
            if ($hasPhoneNumber) {
                $phoneNumberToRelateList = array_merge(
                    $phoneNumberToRelateList,
                    $this->fetchEntityPhoneNumberList($sourceEntity)
                );
            }

            if ($hasEmailAddress) {
                $emailAddressToRelateList = array_merge(
                    $emailAddressToRelateList,
                    $this->fetchEntityEmailAddressList($sourceEntity)
                );
            }

            $this->updateNotes($sourceEntity, $entity);
        }

        $this->mergeLinks($entity, $sourceEntityList, $forbiddenReadFieldList, $forbiddenEditFieldList);

        foreach ($sourceEntityList as $sourceEntity) {
            $service->delete($sourceEntity->getId(), DeleteParams::create());
        }

        if ($hasPhoneNumber) {
            $this->preparePhoneNumberData($phoneNumberToRelateList, $clonedData);
        }

        if ($hasEmailAddress) {
            $this->prepareEmailAddressData($emailAddressToRelateList, $clonedData);
        }

        $service->update($id, $clonedData, UpdateParams::create()->withSkipDuplicateCheck());
    }

    /**
     * @param string[] $sourceIdList
     * @return string[]
     * @throws BadRequest
     */
    private function validateAndDeduplicateSourceIds(array $sourceIdList, string $targetId): array
    {
        if ($sourceIdList === [] || !array_is_list($sourceIdList)) {
            throw new BadRequest("No 'sourceIdList'.");
        }

        /** @var string[] $validated */
        $validated = [];

        foreach ($sourceIdList as $sourceId) {
            if (!is_string($sourceId) || $sourceId === '' || trim($sourceId) !== $sourceId) {
                throw new BadRequest("Invalid 'sourceIdList'.");
            }

            if ($sourceId === $targetId) {
                throw new BadRequest("Target record cannot be included in 'sourceIdList'.");
            }

            $validated[] = $sourceId;
        }

        return array_values(array_unique($validated, SORT_STRING));
    }

    /**
     * @param string[] $sourceIdList
     * @return Entity[]
     * @throws Forbidden
     * @throws NotFound
     */
    private function fetchSourceEntityList(string $entityType, array $sourceIdList): array
    {
        $list = [];

        foreach ($sourceIdList as $sourceId) {
            $sourceEntity = $this->entityManager->getEntityById($entityType, $sourceId);

            if (!$sourceEntity) {
                throw new NotFound("Source record not found.");
            }

            $list[] = $sourceEntity;

            if (
                !$this->acl->tryCheck($sourceEntity, Table::ACTION_READ) ||
                !$this->acl->tryCheck($sourceEntity, Table::ACTION_EDIT) ||
                !$this->acl->tryCheck($sourceEntity, Table::ACTION_DELETE)
            ) {
                throw new Forbidden("No read, edit or delete access for one of source entities.");
            }
        }

        return $list;
    }

    /**
     * @return PhoneNumber[]
     */
    private function fetchEntityPhoneNumberList(Entity $entity): array
    {
        $list = [];

        /** @var iterable<PhoneNumber> $collection */
        $collection = $this->entityManager
            ->getRelation($entity, Link::PHONE_NUMBERS)
            ->order('@relation.primary', Order::DESC)
            ->find();

        foreach ($collection as $entity) {
            $list[] = $entity;
        }

        return $list;
    }

    /**
     * @return EmailAddress[]
     */
    private function fetchEntityEmailAddressList(Entity $entity): array
    {
        $list = [];

        /** @var iterable<EmailAddress> $collection */
        $collection = $this->entityManager
            ->getRelation($entity, Link::EMAIL_ADDRESSES)
            ->order('@relation.primary', Order::DESC)
            ->find();

        foreach ($collection as $entity) {
            $list[] = $entity;
        }

        return $list;
    }

    private function updateNotes(Entity $sourceEntity, Entity $targetEntity): void
    {
        if (
            $this->acl->tryCheck($targetEntity, Table::ACTION_STREAM) &&
            !$this->acl->tryCheck($sourceEntity, Table::ACTION_STREAM)
        ) {
            return;
        }

        $where = [
            'type' => [
                Note::TYPE_POST,
                Note::TYPE_EMAIL_SENT,
                Note::TYPE_EMAIL_RECEIVED,
            ],
            'parentId' => $sourceEntity->getId(),
            'parentType' => $sourceEntity->getEntityType(),
            'deleted' => false,
        ];

        if (!$this->acl->checkField(Note::ENTITY_TYPE, 'isInternal', Table::ACTION_READ)) {
            $where['isInternal'] = false;
        }

        $updateQuery = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Note::ENTITY_TYPE)
            ->set([
                'parentId' => $targetEntity->getId(),
                'parentType' => $targetEntity->getEntityType(),
            ])
            ->where($where)
            ->build();

        $this->entityManager
            ->getQueryExecutor()
            ->execute($updateQuery);
    }

    private function updateRelations(Entity $sourceEntity, Entity $targetEntity, string $link): void
    {
        $entityType = $sourceEntity->getEntityType();

        $relationDefs = $this->entityManager
            ->getDefs()
            ->tryGetEntity($entityType)
            ?->tryGetRelation($link);

        $relationType = $relationDefs?->getType();
        $foreignEntityType = $relationDefs?->tryGetForeignEntityType();
        $foreignCheckDisabled = (bool) $this->metadata->get([
            'recordDefs',
            $entityType,
            'relationships',
            $link,
            'linkForeignAccessCheckDisabled',
        ]);
        $explicitForeignAction = $this->getExplicitLinkRequiredForeignAction($entityType, $link);
        $requiredForeignAction = $explicitForeignAction ?? Table::ACTION_EDIT;
        $hasForeignScopeRead = $foreignEntityType !== null &&
            $this->acl->tryCheck($foreignEntityType, Table::ACTION_READ);

        $columnAttributeMap = $this->getLinkColumnAttributeMap($entityType, $link);

        $collection = $this->entityManager
            ->getRelation($sourceEntity, $link)
            ->find();

        /** @var Entity[] $relatedEntityList */
        $relatedEntityList = [];

        foreach ($collection as $relatedEntity) {
            $relatedEntityList[] = $relatedEntity;
        }

        $willCheckForeignRecords =
            $relatedEntityList !== [] &&
            $foreignEntityType !== null &&
            !$foreignCheckDisabled &&
            !in_array($link, [Field::TEAMS, Field::ASSIGNED_USERS, Field::COLLABORATORS], true) &&
            (
                $relationType === Entity::HAS_MANY ||
                $relationType === Entity::HAS_CHILDREN ||
                ($relationType === Entity::MANY_MANY && ($explicitForeignAction !== null || $hasForeignScopeRead))
            );

        if ($willCheckForeignRecords) {
            $checkedActions = [Table::ACTION_READ];

            if ($relationType === Entity::MANY_MANY) {
                if ($explicitForeignAction !== null && $explicitForeignAction !== Table::ACTION_READ) {
                    $checkedActions[] = $explicitForeignAction;
                }
            } elseif ($requiredForeignAction !== Table::ACTION_READ) {
                $checkedActions[] = $requiredForeignAction;
            }

            $this->preloadRelatedAclLinks($relatedEntityList, $foreignEntityType, $checkedActions);
        }

        foreach ($relatedEntityList as $relatedEntity) {
            if (
                !$this->canRelateEntity(
                    $relatedEntity,
                    $link,
                    $relationType,
                    $foreignCheckDisabled,
                    $requiredForeignAction,
                    $explicitForeignAction,
                    $hasForeignScopeRead
                )
            ) {
                continue;
            }

            $map = null;

            if ($columnAttributeMap) {
                $map = array_map(fn ($attribute) => $relatedEntity->get($attribute), $columnAttributeMap);
            }

            $this->entityManager
                ->getRelation($targetEntity, $link)
                ->relate($relatedEntity, $map);
        }
    }

    /**
     * @param Entity[] $entityList
     * @param Table::ACTION_*[] $checkedActions
     */
    private function preloadRelatedAclLinks(
        array $entityList,
        string $foreignEntityType,
        array $checkedActions
    ): void {
        if ($this->acl->checkAdmin()) {
            return;
        }

        $needsTeamPrefetch = false;
        $needsCollaboratorPrefetch = false;

        foreach ($checkedActions as $action) {
            if ($this->acl->getLevel($foreignEntityType, $action) !== Table::LEVEL_ALL) {
                $needsTeamPrefetch = true;

                if ($action === Table::ACTION_READ || $action === Table::ACTION_STREAM) {
                    $needsCollaboratorPrefetch = true;
                }
            }
        }

        if (!$needsTeamPrefetch && !$needsCollaboratorPrefetch) {
            return;
        }

        /** @var CoreEntity[] $coreEntityList */
        $coreEntityList = [];

        foreach ($entityList as $entity) {
            if ($entity instanceof CoreEntity && $entity->hasId() && !$entity->isNew()) {
                $coreEntityList[] = $entity;
            }
        }

        if ($coreEntityList === []) {
            return;
        }

        if ($needsTeamPrefetch && $foreignEntityType !== User::ENTITY_TYPE) {
            $this->preloadEntityLinkIds(
                $coreEntityList,
                $foreignEntityType,
                Field::TEAMS,
                Team::RELATIONSHIP_ENTITY_TEAM,
                'teamId'
            );
        }

        if (
            $needsCollaboratorPrefetch &&
            (bool) $this->metadata->get(['scopes', $foreignEntityType, 'collaborators'])
        ) {
            $this->preloadEntityLinkIds(
                $coreEntityList,
                $foreignEntityType,
                Field::COLLABORATORS,
                User::RELATIONSHIP_ENTITY_COLLABORATOR,
                'userId'
            );
        }
    }

    /**
     * @param CoreEntity[] $entityList
     */
    private function preloadEntityLinkIds(
        array $entityList,
        string $foreignEntityType,
        string $linkField,
        string $relationshipEntityType,
        string $targetColumn
    ): void {
        $idsAttribute = $linkField . 'Ids';
        $expectedRelationName = strtolower($relationshipEntityType);

        /** @var array<string, CoreEntity[]> $entitiesById */
        $entitiesById = [];
        /** @var string[] $idList */
        $idList = [];

        foreach ($entityList as $entity) {
            if (
                !$entity->hasRelation($linkField) ||
                !$entity->hasAttribute($idsAttribute) ||
                $entity->has($idsAttribute)
            ) {
                continue;
            }

            $relationName = $entity->getRelationParam($linkField, 'relationName');

            if (!is_string($relationName) || strtolower($relationName) !== $expectedRelationName) {
                continue;
            }

            $id = $entity->getId();

            if (!isset($entitiesById[$id])) {
                $idList[] = $id;
            }

            $entitiesById[$id][] = $entity;
        }

        if ($idList === []) {
            return;
        }

        foreach (array_chunk($idList, self::PREFETCH_CHUNK_SIZE) as $idChunk) {
            /** @var array<string, string[]> $idMap */
            $idMap = [];

            foreach ($idChunk as $entityId) {
                $idMap[$entityId] = [];
            }

            $query = SelectBuilder::create()
                ->from($relationshipEntityType)
                ->select(['entityId', $targetColumn])
                ->where([
                    'entityType' => $foreignEntityType,
                    'entityId' => $idChunk,
                    'deleted' => false,
                ])
                ->build();

            $sth = $this->entityManager->getQueryExecutor()->execute($query);

            /** @var array<int, array<string, mixed>> $rows */
            $rows = $sth->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rows as $row) {
                $entityId = $row['entityId'] ?? null;
                $relatedId = $row[$targetColumn] ?? null;

                if (
                    is_string($entityId) &&
                    is_string($relatedId) &&
                    isset($idMap[$entityId]) &&
                    !in_array($relatedId, $idMap[$entityId], true)
                ) {
                    $idMap[$entityId][] = $relatedId;
                }
            }

            foreach ($idChunk as $entityId) {
                $ids = $idMap[$entityId];

                foreach ($entitiesById[$entityId] as $entity) {
                    $entity->set($idsAttribute, $ids);
                    $entity->setFetched($idsAttribute, $ids);
                }
            }
        }
    }

    /**
     * @param Table::ACTION_* $requiredForeignAction
     * @param Table::ACTION_*|null $explicitForeignAction
     */
    private function canRelateEntity(
        Entity $relatedEntity,
        string $link,
        ?string $relationType,
        bool $foreignCheckDisabled,
        string $requiredForeignAction,
        ?string $explicitForeignAction,
        bool $hasForeignScopeRead
    ): bool {
        if ($link === Field::TEAMS) {
            $assignmentPermission = $this->acl->getPermissionLevel(Permission::ASSIGNMENT);

            if ($assignmentPermission === Table::LEVEL_ALL) {
                return true;
            }

            if (in_array($assignmentPermission, [Table::LEVEL_TEAM, Table::LEVEL_NO], true)) {
                return $this->acl->checkOwnershipOwn($relatedEntity);
            }

            return false;
        }

        if ($link === Field::ASSIGNED_USERS || $link === Field::COLLABORATORS) {
            if (
                !$relatedEntity instanceof User ||
                !in_array($relatedEntity->getType(), [User::TYPE_REGULAR, User::TYPE_ADMIN], true)
            ) {
                return false;
            }

            return $this->acl->checkAssignmentPermission($relatedEntity);
        }

        if ($foreignCheckDisabled) {
            return true;
        }

        if ($relationType === Entity::HAS_MANY || $relationType === Entity::HAS_CHILDREN) {
            if (!$this->acl->tryCheck($relatedEntity, Table::ACTION_READ)) {
                return false;
            }

            if ($requiredForeignAction !== Table::ACTION_READ) {
                return $this->acl->tryCheck($relatedEntity, $requiredForeignAction);
            }

            return true;
        }

        if ($relationType === Entity::MANY_MANY) {
            if ($explicitForeignAction !== null) {
                if (!$this->acl->tryCheck($relatedEntity, Table::ACTION_READ)) {
                    return false;
                }

                if ($explicitForeignAction !== Table::ACTION_READ) {
                    return $this->acl->tryCheck($relatedEntity, $explicitForeignAction);
                }

                return true;
            }

            if ($hasForeignScopeRead) {
                return $this->acl->tryCheck($relatedEntity, Table::ACTION_READ);
            }
        }

        return true;
    }

    /**
     * @return Table::ACTION_*|null
     */
    private function getExplicitLinkRequiredForeignAction(string $entityType, string $link): ?string
    {
        $action = $this->metadata->get([
            'recordDefs',
            $entityType,
            'relationships',
            $link,
            'linkRequiredForeignAccess',
        ]);

        if (
            in_array($action, [
                Table::ACTION_READ,
                Table::ACTION_EDIT,
                Table::ACTION_DELETE,
                Table::ACTION_CREATE,
                Table::ACTION_STREAM,
            ], true)
        ) {
            return $action;
        }

        return null;
    }

    /**
     * @param string[] $forbiddenReadFieldList
     * @param string[] $forbiddenEditFieldList
     * @return string[]
     */
    private function getMergeLinkList(
        string $entityType,
        array $forbiddenReadFieldList,
        array $forbiddenEditFieldList
    ): array {
        $list = [];

        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        $ignoreList = [
            Link::EMAIL_ADDRESSES,
            'phoneNumbers',
        ];

        $isAdmin = $this->acl->checkAdmin();
        $nonAdminReadOnlyLinkList = $isAdmin
            ? []
            : $this->acl->getScopeRestrictedLinkList($entityType, GlobalRestriction::TYPE_NON_ADMIN_READ_ONLY);

        foreach ($entityDefs->getRelationList() as $relationDefs) {
            $name = $relationDefs->getName();
            $type = $relationDefs->getType();

            if (in_array($name, $ignoreList, true)) {
                continue;
            }

            if (
                !$this->acl->checkLink($entityType, $name) ||
                (!$isAdmin && in_array($name, $nonAdminReadOnlyLinkList, true)) ||
                (bool) $this->metadata->get(['entityAcl', $entityType, 'links', $name, 'readOnly'])
            ) {
                continue;
            }

            if (
                $entityDefs->hasField($name) &&
                (
                    in_array($name, $forbiddenReadFieldList, true) ||
                    in_array($name, $forbiddenEditFieldList, true)
                )
            ) {
                continue;
            }

            $foreignEntityType = $relationDefs->tryGetForeignEntityType();

            if (
                ($name === 'portalUsers' || $foreignEntityType === Portal::ENTITY_TYPE) &&
                $this->acl->getPermissionLevel(Permission::PORTAL) !== Table::LEVEL_YES
            ) {
                continue;
            }

            if (in_array($name, ['roles', 'portalRoles'], true) && !$isAdmin) {
                continue;
            }

            $notMergeable = $this->metadata
                ->get(['entityDefs', $entityType, 'links', $name, 'notMergeable']);

            if ($notMergeable) {
                continue;
            }

            if (
                $foreignEntityType === Attachment::ENTITY_TYPE &&
                $type === RelationType::HAS_CHILDREN
            ) {
                continue;
            }

            if (
                $type !== Entity::HAS_MANY &&
                $type !== Entity::HAS_CHILDREN &&
                $type !== Entity::MANY_MANY
            ) {
                continue;
            }

            $foreignCheckDisabled = (bool) $this->metadata->get([
                'recordDefs',
                $entityType,
                'relationships',
                $name,
                'linkForeignAccessCheckDisabled',
            ]);

            if (
                ($type === Entity::HAS_MANY || $type === Entity::HAS_CHILDREN) &&
                !$foreignCheckDisabled &&
                $foreignEntityType !== null
            ) {
                $requiredAction = $this->getExplicitLinkRequiredForeignAction($entityType, $name) ?? Table::ACTION_EDIT;

                if (
                    !$this->acl->tryCheck($foreignEntityType, Table::ACTION_READ) ||
                    ($requiredAction !== Table::ACTION_READ && !$this->acl->tryCheck($foreignEntityType, $requiredAction))
                ) {
                    continue;
                }
            }

            if (
                $type === Entity::MANY_MANY &&
                !$foreignCheckDisabled &&
                $foreignEntityType !== null
            ) {
                $explicitForeignAction = $this->getExplicitLinkRequiredForeignAction($entityType, $name);

                if (
                    $explicitForeignAction !== null &&
                    (
                        !$this->acl->tryCheck($foreignEntityType, Table::ACTION_READ) ||
                        ($explicitForeignAction !== Table::ACTION_READ && !$this->acl->tryCheck($foreignEntityType, $explicitForeignAction))
                    )
                ) {
                    continue;
                }
            }

            $list[] = $name;
        }

        return $list;
    }

    /**
     * @param PhoneNumber[] $phoneNumberList
     */
    private function preparePhoneNumberData(array $phoneNumberList, stdClass $data): void
    {
        $phoneNumberData = [];
        /** @var array<string, true> $seenNumbers */
        $seenNumbers = [];

        $targetPhone = is_string($data->phoneNumber ?? null) && trim($data->phoneNumber) !== ''
            ? trim($data->phoneNumber)
            : null;

        foreach ($phoneNumberList as $phoneNumber) {
            $number = $phoneNumber->getNumber();

            if (isset($seenNumbers[$number])) {
                continue;
            }

            $seenNumbers[$number] = true;

            $o = (object) [];

            $o->phoneNumber = $number;
            $o->primary = false;

            if ($targetPhone === null && $phoneNumberData === []) {
                $o->primary = true;
            }

            if ($targetPhone !== null) {
                $o->primary = $o->phoneNumber === $targetPhone;
            }

            $o->optOut = $phoneNumber->isOptedOut();
            $o->invalid = $phoneNumber->isInvalid();
            $o->type = $phoneNumber->getType();

            $phoneNumberData[] = $o;
        }

        $data->phoneNumberData = $phoneNumberData;
    }

    /**
     * @param EmailAddress[] $emailAddressList
     */
    private function prepareEmailAddressData(array $emailAddressList, stdClass $data): void
    {
        $emailAddressData = [];
        /** @var array<string, true> $seenAddresses */
        $seenAddresses = [];

        $targetEmail = is_string($data->emailAddress ?? null) && trim($data->emailAddress) !== ''
            ? strtolower(trim($data->emailAddress))
            : null;

        foreach ($emailAddressList as $emailAddress) {
            $address = $emailAddress->getAddress();
            $normalized = strtolower($address);

            if (isset($seenAddresses[$normalized])) {
                continue;
            }

            $seenAddresses[$normalized] = true;

            $o = (object) [];

            $o->emailAddress = $address;
            $o->primary = false;

            if ($targetEmail === null && $emailAddressData === []) {
                $o->primary = true;
            }

            if ($targetEmail !== null) {
                $o->primary = $normalized === $targetEmail;
            }

            $o->optOut = $emailAddress->isOptedOut();
            $o->invalid = $emailAddress->isInvalid();

            $emailAddressData[] = $o;
        }

        $data->emailAddressData = $emailAddressData;
    }

    private function unsetNotActualAttributes(Entity $entity): void
    {
        $fieldDefsList = $this->entityManager
            ->getDefs()
            ->getEntity($entity->getEntityType())
            ->getFieldList();

        foreach ($fieldDefsList as $fieldDefs) {
            $field = $fieldDefs->getName();

            if ($fieldDefs->getType() === FieldType::LINK && $entity->isAttributeChanged($field . 'Id')) {
                $entity->clear($field . 'Name');
            }
        }
    }

    /**
     * @return ?array<string, string>
     */
    private function getLinkColumnAttributeMap(string $entityType, string $link): ?array
    {
        $entityDefs = $this->entityManager
            ->getDefs()
            ->getEntity($entityType);

        $columnAttributeMap = null;

        $relationDefs = $entityDefs->tryGetRelation($link);

        if (
            $relationDefs &&
            $relationDefs->getType() === RelationType::MANY_MANY &&
            $relationDefs->hasForeignEntityType() &&
            $relationDefs->hasForeignRelationName()
        ) {
            $foreignRelationDefs = $this->entityManager
                ->getDefs()
                ->tryGetEntity($relationDefs->getForeignEntityType())
                ?->tryGetRelation($relationDefs->getForeignRelationName());

            if ($foreignRelationDefs) {
                /** @var ?array<string, string> $columnAttributeMap */
                $columnAttributeMap = $foreignRelationDefs->getParam('columnAttributeMap');
            }
        }

        return $columnAttributeMap;
    }

    /**
     * @param Entity[] $sourceEntityList
     * @param string[] $forbiddenReadFieldList
     * @param string[] $forbiddenEditFieldList
     */
    private function mergeLinks(
        Entity $entity,
        array $sourceEntityList,
        array $forbiddenReadFieldList,
        array $forbiddenEditFieldList
    ): void {
        $mergeLinkList = $this->getMergeLinkList(
            $entity->getEntityType(),
            $forbiddenReadFieldList,
            $forbiddenEditFieldList
        );

        foreach ($sourceEntityList as $sourceEntity) {
            foreach ($mergeLinkList as $link) {
                $this->updateRelations($sourceEntity, $entity, $link);
            }
        }
    }
}
