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
use Espo\Core\Acl\LinkChecker\LinkCheckerFactory;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Action\Params;
use Espo\Core\Di;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\InjectableFactory;
use Espo\Core\Name\Field;
use Espo\Core\Name\Link;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Record\DeleteParams;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Record\UpdateParams;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\ObjectUtil;
use Espo\Entities\Attachment;
use Espo\Entities\EmailAddress;
use Espo\Entities\Note;
use Espo\Entities\PhoneNumber;
use Espo\Entities\User;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Type\RelationType;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use Espo\Repositories\PhoneNumber as PhoneNumberRepository;
use stdClass;

class Merger implements Di\AclManagerAware, Di\InjectableFactoryAware, Di\UserAware
{
    use Di\InjectableFactorySetter;
    use Di\UserSetter;

    private ?AclManager $aclManager = null;

    public function setAclManager(AclManager $aclManager): void
    {
        $this->aclManager = $aclManager;
    }

    /** @var string[] */
    private const array ASSIGNMENT_LINK_LIST = [
        'teams',
        'assignedUsers',
        'collaborators',
        'users',
    ];

    private const int MAX_SELF_REF_KEY_RETRIES = 5;

    /**
     * Built-in entityDefs-only readOnly belongsTo fields auto-maintained by ParentLink hooks
     * (paired with mergeable *Primary HAS_MANY links on Account/Contact).
     *
     * @var array<string, list<string>>
     */
    private const array DERIVED_PARENT_FOREIGN_FIELD_MAP = [
        'Meeting' => ['account'],
        'Call' => ['account'],
        'Task' => ['account', 'contact'],
        'Email' => ['account'],
    ];

    /**
     * Immutable conversion-provenance / internal HAS_ONE foreign links that must never be
     * re-pointed during record merges.
     *
     * @var array<string, list<string>>
     */
    private const array NON_MERGEABLE_HAS_ONE_FOREIGN_FIELD_MAP = [
        'Lead' => ['createdContact', 'createdAccount', 'createdOpportunity'],
        'UserData' => ['user'],
    ];

    /**
     * Explicit allowlist of built-in local entityDefs/entityAcl readOnly linkOne HAS_ONE mirror fields
     * whose actual foreign key lives on the foreign table (strictly gated by foreign link/field ACL).
     *
     * @var array<string, list<string>>
     */
    private const array READONLY_LINK_ONE_HAS_ONE_ALLOWLIST = [
        'Contact' => ['portalUser'],
    ];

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
        $entityType = $params->getEntityType();
        $id = $params->getId();

        $this->validateRawSourceIdList($sourceIdList, $id);

        $nonIdSelfRefKeys = $this->getSelfRefNonIdLocalKeys($entityType);

        if ($nonIdSelfRefKeys === []) {
            $this->entityManager->getTransactionManager()->run(
                function () use ($params, $sourceIdList, $data): void {
                    $this->processInternal($params, $sourceIdList, $data, [], []);
                }
            );

            return;
        }

        $transactionManager = $this->entityManager->getTransactionManager();
        $isNestedTx = $transactionManager->isStarted();

        $hasCarryForwardKeys = false;
        /** @var array<string, list<string|int>> $carryForwardKeys */
        $carryForwardKeys = [];

        $hasSelfRefNonIdHasOne = $this->hasSelfRefNonIdHasOne($entityType);
        $provisionalOwnerIds = $hasSelfRefNonIdHasOne ? array_merge([$id], $sourceIdList) : $sourceIdList;

        for ($attempt = 0; $attempt < self::MAX_SELF_REF_KEY_RETRIES; $attempt++) {
            $provisionalNonIdKeys = $hasCarryForwardKeys
                ? $carryForwardKeys
                : $this->collectProvisionalSourceLocalKeys($entityType, $provisionalOwnerIds, $nonIdSelfRefKeys);

            $needsRetry = false;

            $transactionManager->run(
                function () use (
                    $params,
                    $sourceIdList,
                    $data,
                    $nonIdSelfRefKeys,
                    $provisionalNonIdKeys,
                    $isNestedTx,
                    &$hasCarryForwardKeys,
                    &$carryForwardKeys,
                    &$needsRetry,
                ): void {
                    $needsRetry = false;

                    $observedReplacement = $this->processInternal(
                        $params,
                        $sourceIdList,
                        $data,
                        $nonIdSelfRefKeys,
                        $provisionalNonIdKeys,
                    );

                    if ($observedReplacement !== null) {
                        if ($isNestedTx) {
                            throw new Conflict("Concurrent merge key modification conflict.");
                        }

                        $hasCarryForwardKeys = true;
                        $carryForwardKeys = $observedReplacement;
                        $needsRetry = true;
                    }
                }
            );

            if (!$needsRetry) {
                return;
            }
        }

        throw new Conflict("Concurrent merge key modification conflict.");
    }

    /**
     * Returns updated live source localKey map if a source's non-id self-ref key changed concurrently
     * before lock acquisition (signaling caller to retry), or null on completion.
     *
     * @param string[] $sourceIdList
     * @param list<string> $nonIdSelfRefKeys
     * @param array<string, list<string|int>> $provisionalNonIdKeys
     * @return ?array<string, list<string|int>>
     * @throws NotFound
     * @throws Forbidden
     * @throws Conflict
     * @throws BadRequest
     */
    private function processInternal(
        Params $params,
        array $sourceIdList,
        stdClass $data,
        array $nonIdSelfRefKeys,
        array $provisionalNonIdKeys,
    ): ?array {
        $clonedData = ObjectUtil::clone($data);

        $entityType = $params->getEntityType();
        $id = $params->getId();

        $this->validateRawSourceIdList($sourceIdList, $id);

        $lockedById = $this->lockRecords($entityType, $id, $sourceIdList, $provisionalNonIdKeys);

        $entity = $this->resolveLockedEntity($entityType, $id, $lockedById);

        if (!$entity) {
            throw new NotFound("Record not found.");
        }

        if (
            !$this->acl->check($entity, Table::ACTION_READ) ||
            !$this->acl->check($entity, Table::ACTION_EDIT)
        ) {
            throw new Forbidden("No read or edit access.");
        }

        if ($entity->hasAttribute(Field::IS_LOCKED) && $entity->get(Field::IS_LOCKED)) {
            throw new Conflict("Target record is locked.");
        }

        $service = $this->serviceContainer->get($entityType);

        $service->filterUpdateInput($clonedData);
        $service->filterInputReadOnlySaved($entity, $clonedData);

        $stagedEntity = clone $entity;
        $stagedEntity->setMultiple($clonedData);

        $this->unsetNotActualAttributes($stagedEntity);

        if (!$service->checkAssignment($stagedEntity)) {
            throw new Forbidden("Assignment permission failure.");
        }

        $sourceEntityList = $this->resolveAndValidateSourceEntities(
            $entityType,
            $sourceIdList,
            $entity->getId(),
            $lockedById,
        );

        if ($nonIdSelfRefKeys !== []) {
            $keyOwners = $this->hasSelfRefNonIdHasOne($entityType)
                ? array_merge([$entity], $sourceEntityList)
                : $sourceEntityList;
            $observedLiveKeys = $this->extractSourceLocalKeys($keyOwners, $nonIdSelfRefKeys);

            if (!$this->areLocalKeysCoveredByProvisional($observedLiveKeys, $provisionalNonIdKeys)) {
                return $observedLiveKeys;
            }
        }

        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        $entityHasPhoneNumber =
            $entityDefs->hasField(Field::PHONE_NUMBER) &&
            $entityDefs->getField(Field::PHONE_NUMBER)->getType() === FieldType::PHONE;

        $canReadPhoneNumber =
            $entityHasPhoneNumber &&
            $this->acl->checkField($entityType, Field::PHONE_NUMBER, Table::ACTION_READ);
        $hasPhoneNumber =
            $canReadPhoneNumber &&
            $this->acl->checkField($entityType, Field::PHONE_NUMBER, Table::ACTION_EDIT);

        $entityHasEmailAddress =
            $entityDefs->hasField(Field::EMAIL_ADDRESS) &&
            $entityDefs->getField(Field::EMAIL_ADDRESS)->getType() === FieldType::EMAIL;

        $canReadEmailAddress =
            $entityHasEmailAddress &&
            $this->acl->checkField($entityType, Field::EMAIL_ADDRESS, Table::ACTION_READ);
        $hasEmailAddress =
            $canReadEmailAddress &&
            $this->acl->checkField($entityType, Field::EMAIL_ADDRESS, Table::ACTION_EDIT);

        // Fail closed unconditionally when READ is denied on emailAddress/phoneNumber to avoid a hidden-field
        // equality/existence oracle across target and source records.
        if ($entityHasPhoneNumber && !$canReadPhoneNumber) {
            throw new Forbidden("No field access to merge 'phoneNumber'.");
        }

        if ($entityHasEmailAddress && !$canReadEmailAddress) {
            throw new Forbidden("No field access to merge 'emailAddress'.");
        }

        // Pre-flight all note, file, link, foreign-entity, lock, merged-assignment, and email/phone ACL checks before any DB mutation.
        $authorizedNoteIdList = $this->collectAuthorizedNoteIds($sourceEntityList, $entity);

        $singleFileRequests = $this->collectSingleFileTransferRequests($entity, $sourceEntityList, $clonedData);
        $singleFileAttachmentIds = array_values(array_unique(array_map(
            static fn (array $req): string => $req['attachmentId'],
            $singleFileRequests
        )));
        sort($singleFileAttachmentIds, SORT_STRING);

        [
            $plannedRelations,
            $mergedAssignmentLinkIds,
            $preservedSharedLinks,
            $plannedColumnUpdates,
        ] = $this->prepareLinkMergePlan($entity, $sourceEntityList, $singleFileAttachmentIds);

        $plannedFileTransfers = $this->finalizeSingleFileTransfers($entity, $singleFileRequests);

        $accountLink = $this->resolveAccountLink($entityType);
        $targetAccountIdBefore = $accountLink !== null
            ? $this->resolveEntityAccountId($entity, $accountLink)
            : null;
        $targetTeamsBefore = $accountLink !== null
            ? $this->extractTargetTeamIdsForNoteAcl($entity)
            : [];
        $targetUsersBefore = $accountLink !== null
            ? $this->extractTargetUserIdsForNoteAcl($entity)
            : [];

        $this->assertMergedAssignmentAllowed($service, $entity, $stagedEntity, $mergedAssignmentLinkIds);

        $phoneNumberToRelateList = [];
        $emailAddressToRelateList = [];

        if ($entityHasPhoneNumber) {
            $targetPhoneNumbers = $this->fetchEntityPhoneNumberList($entity);

            if ($hasPhoneNumber) {
                $phoneNumberToRelateList = $targetPhoneNumbers;
            } else {
                $this->assertNoDistinctSourcePhoneNumbers($targetPhoneNumbers, $sourceEntityList);
            }
        }

        if ($entityHasEmailAddress) {
            $targetEmailAddresses = $this->fetchEntityEmailAddressList($entity);

            if ($hasEmailAddress) {
                $emailAddressToRelateList = $targetEmailAddresses;
            } else {
                $this->assertNoDistinctSourceEmailAddresses($targetEmailAddresses, $sourceEntityList);
            }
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
        }

        $canonicalSourceIds = array_map(
            static fn (Entity $source): string => $source->getId(),
            $sourceEntityList
        );
        $sourceIdSet = [];
        foreach ($canonicalSourceIds as $srcId) {
            $sourceIdSet["\0" . $srcId] = true;
        }

        if ($authorizedNoteIdList !== []) {
            $this->updateNotes($authorizedNoteIdList, $entity, $canonicalSourceIds);
        }

        foreach ($plannedFileTransfers as [$attachment, $ownerSourceId]) {
            $this->transferSingleFileAttachment($attachment, $entity, $ownerSourceId);
        }

        foreach ($plannedRelations as [$link, $relatedEntity, $map]) {
            $this->entityManager
                ->getRelation($entity, $link)
                ->relate($relatedEntity, $map);

            if (
                $relatedEntity instanceof Attachment &&
                $relatedEntity->get('relatedType') === $entityType &&
                is_string($relatedEntity->get('relatedId')) &&
                isset($sourceIdSet["\0" . $relatedEntity->get('relatedId')])
            ) {
                if (
                    $relatedEntity->get('parentType') === $entityType &&
                    is_string($relatedEntity->get('parentId')) &&
                    isset($sourceIdSet["\0" . $relatedEntity->get('parentId')])
                ) {
                    $relatedEntity->setFetched('parentType', $entityType);
                    $relatedEntity->set('parentType', $entityType);
                    $relatedEntity->setFetched('parentId', $entity->getId());
                    $relatedEntity->set('parentId', $entity->getId());
                }

                $relatedEntity->set('relatedId', $entity->getId());
                $this->entityManager->saveEntity($relatedEntity);
            }
        }

        foreach ($plannedColumnUpdates as [$link, $relatedEntity, $cols]) {
            $this->entityManager
                ->getRelation($entity, $link)
                ->updateColumns($relatedEntity, $cols);
        }

        foreach ($sourceEntityList as $sourceEntity) {
            $service->delete($sourceEntity->getId(), DeleteParams::create());
        }

        $this->mergePlannedLinkMultipleIntoUpdateData(
            $entityType,
            array_merge($plannedRelations, $preservedSharedLinks),
            $clonedData
        );

        if ($hasPhoneNumber) {
            $this->preparePhoneNumberData($phoneNumberToRelateList, $clonedData);
        }

        if ($hasEmailAddress) {
            $this->prepareEmailAddressData($emailAddressToRelateList, $clonedData);
        }

        $service->update($entity->getId(), $clonedData, UpdateParams::create()->withSkipDuplicateCheck());

        if ($accountLink !== null) {
            $finalTarget = $this->entityManager->getEntityById($entityType, $entity->getId()) ?? $entity;
            $targetAccountIdAfter = $this->resolveEntityAccountId($finalTarget, $accountLink);
            $targetTeamsAfter = $this->extractTargetTeamIdsForNoteAcl($finalTarget);
            $targetUsersAfter = $this->extractTargetUserIdsForNoteAcl($finalTarget);

            sort($targetTeamsBefore, SORT_STRING);
            sort($targetTeamsAfter, SORT_STRING);
            sort($targetUsersBefore, SORT_STRING);
            sort($targetUsersAfter, SORT_STRING);

            $targetNoteAclChanged =
                $targetAccountIdAfter !== $targetAccountIdBefore ||
                $targetTeamsAfter !== $targetTeamsBefore ||
                $targetUsersAfter !== $targetUsersBefore;

            if ($targetNoteAclChanged) {
                $this->resyncMigratedNotesSuperParentAndAcl(null, $finalTarget);
            } elseif ($authorizedNoteIdList !== []) {
                $this->resyncMigratedNotesSuperParentAndAcl($authorizedNoteIdList, $finalTarget);
            }
        }

        return null;
    }

    /**
     * Union merged linkMultiple / attachmentMultiple IDs (and missing column maps) into the
     * cloned update payload when the caller supplied *Ids, preventing Service::update() from
     * unrelating source links that were just merged prior to deleting the source record.
     *
     * @param list<array{0: string, 1: Entity, 2: ?array<string, mixed>}> $plannedRelations
     */
    private function mergePlannedLinkMultipleIntoUpdateData(
        string $entityType,
        array $plannedRelations,
        stdClass $clonedData,
    ): void {
        if ($plannedRelations === []) {
            return;
        }

        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);
        /** @var array<string, array<string, true>> $seenByLink */
        $seenByLink = [];
        /** @var array<string, true> $clonedColsAttrs */
        $clonedColsAttrs = [];

        foreach ($plannedRelations as [$link, $relatedEntity, $map]) {
            $fieldDefs = $entityDefs->tryGetField($link);

            if ($fieldDefs === null) {
                continue;
            }

            $fieldType = $fieldDefs->getType();

            if ($fieldType === FieldType::LINK_ONE) {
                $idAttr = $link . 'Id';

                if (
                    property_exists($clonedData, $idAttr) &&
                    ($clonedData->$idAttr === null || $clonedData->$idAttr === '')
                ) {
                    $clonedData->$idAttr = $relatedEntity->getId();
                }

                continue;
            }

            if (!in_array($fieldType, [FieldType::LINK_MULTIPLE, FieldType::ATTACHMENT_MULTIPLE], true)) {
                continue;
            }

            $idsAttr = $link . 'Ids';
            $relId = $relatedEntity->getId();

            if (property_exists($clonedData, $idsAttr) && is_array($clonedData->$idsAttr)) {
                if (!isset($seenByLink[$link])) {
                    $seen = [];

                    foreach ($clonedData->$idsAttr as $existingId) {
                        if (is_string($existingId)) {
                            $seen["\0" . $existingId] = true;
                        }
                    }

                    $seenByLink[$link] = $seen;
                }

                if (!isset($seenByLink[$link]["\0" . $relId])) {
                    $seenByLink[$link]["\0" . $relId] = true;
                    $clonedData->$idsAttr[] = $relId;
                }
            }

            if ($map !== null && $fieldType === FieldType::LINK_MULTIPLE) {
                $colsAttr = $link . 'Columns';

                if (property_exists($clonedData, $colsAttr)) {
                    $colsVal = $clonedData->$colsAttr;

                    if (is_object($colsVal)) {
                        if (!property_exists($colsVal, $relId)) {
                            if (!isset($clonedColsAttrs[$colsAttr])) {
                                $clonedData->$colsAttr = clone $colsVal;
                                $colsVal = $clonedData->$colsAttr;
                                $clonedColsAttrs[$colsAttr] = true;
                            }

                            $colsVal->$relId = (object) $map;
                        } elseif (!empty($map['optedOut'])) {
                            $existingEntry = $colsVal->$relId;

                            if ($existingEntry instanceof stdClass && empty($existingEntry->optedOut)) {
                                if (!isset($clonedColsAttrs[$colsAttr])) {
                                    $clonedData->$colsAttr = clone $colsVal;
                                    $colsVal = $clonedData->$colsAttr;
                                    $clonedColsAttrs[$colsAttr] = true;
                                }

                                $clonedEntry = clone $existingEntry;
                                $clonedEntry->optedOut = true;
                                $colsVal->$relId = $clonedEntry;
                            } elseif (is_array($existingEntry) && empty($existingEntry['optedOut'])) {
                                if (!isset($clonedColsAttrs[$colsAttr])) {
                                    $clonedData->$colsAttr = clone $colsVal;
                                    $colsVal = $clonedData->$colsAttr;
                                    $clonedColsAttrs[$colsAttr] = true;
                                }

                                $existingEntry['optedOut'] = true;
                                $colsVal->$relId = $existingEntry;
                            }
                        }
                    } elseif (is_array($colsVal)) {
                        if (!array_key_exists($relId, $colsVal)) {
                            $colsVal[$relId] = (object) $map;
                            $clonedData->$colsAttr = $colsVal;
                        } elseif (!empty($map['optedOut'])) {
                            $existingEntry = $colsVal[$relId];

                            if ($existingEntry instanceof stdClass && empty($existingEntry->optedOut)) {
                                $clonedEntry = clone $existingEntry;
                                $clonedEntry->optedOut = true;
                                $colsVal[$relId] = $clonedEntry;
                                $clonedData->$colsAttr = $colsVal;
                            } elseif (is_array($existingEntry) && empty($existingEntry['optedOut'])) {
                                $existingEntry['optedOut'] = true;
                                $colsVal[$relId] = $existingEntry;
                                $clonedData->$colsAttr = $colsVal;
                            }
                        }
                    }
                }
            }
        }
    }

    /**
     * @param mixed[] $sourceIdList
     * @throws BadRequest
     */
    private function validateRawSourceIdList(array $sourceIdList, string $targetId): void
    {
        if ($targetId === '') {
            throw new BadRequest("Empty target ID.");
        }

        if ($sourceIdList === []) {
            throw new BadRequest("Empty 'sourceIdList'.");
        }

        $seen = [];

        foreach ($sourceIdList as $sourceId) {
            if (!is_string($sourceId) || $sourceId === '') {
                throw new BadRequest("Bad 'sourceIdList'.");
            }

            if ($sourceId === $targetId) {
                throw new BadRequest("Cannot merge a record into itself.");
            }

            $key = "\0" . $sourceId;

            if (isset($seen[$key])) {
                throw new BadRequest("Duplicate source record ID.");
            }

            $seen[$key] = true;
        }
    }

    /**
     * Lock target and source records in deterministic sorted ID order via FOR UPDATE
     * to prevent opposing-merge double deletion and stale isLocked/deleted reads.
     *
     * @param string[] $sourceIdList
     * @param array<string, list<string|int>> $provisionalNonIdKeys
     * @return array<string, Entity> Keyed by "\0" . canonicalId
     */
    private function lockRecords(
        string $entityType,
        string $targetId,
        array $sourceIdList,
        array $provisionalNonIdKeys = [],
    ): array {
        $lockIds = array_values(array_unique(array_merge([$targetId], $sourceIdList)));
        sort($lockIds, SORT_STRING);

        $ownAttrs = $this->getOwnStorableAttributeList($entityType);
        $selfChildClauses = $this->collectSelfRefHasManyLockClauses($entityType, $targetId, $sourceIdList, $provisionalNonIdKeys);

        if ($selfChildClauses !== []) {
            $orClauses = array_merge([[Attribute::ID => $lockIds]], $selfChildClauses);
            $preLockCollection = $this->entityManager
                ->getRDBRepository($entityType)
                ->where(['OR' => $orClauses])
                ->select([Attribute::ID])
                ->order(Attribute::ID)
                ->forUpdate()
                ->find();

            // RDBSelectBuilder::forUpdate() returns a lazy SthCollection; drain it so the SQL executes.
            foreach ($preLockCollection as $_) {
            }
        }

        $hydrateBuilder = $this->entityManager
            ->getRDBRepository($entityType)
            ->where([Attribute::ID => $lockIds]);

        if ($ownAttrs !== []) {
            $hydrateBuilder->select($ownAttrs);
        }

        $lockedCollection = $hydrateBuilder
            ->order(Attribute::ID)
            ->forUpdate()
            ->find();

        $lockedById = [];

        foreach ($lockedCollection as $lockedEntity) {
            $lockedById["\0" . $lockedEntity->getId()] = $lockedEntity;
        }

        return $lockedById;
    }

    /**
     * @param array<string, Entity> $lockedById
     */
    private function resolveLockedEntity(string $entityType, string $lookupId, array $lockedById): ?Entity
    {
        $key = "\0" . $lookupId;

        if (isset($lockedById[$key])) {
            return $lockedById[$key];
        }

        if ($lockedById === []) {
            return null;
        }

        // Case-insensitive DB collation fallback (row is already locked by lockRecords()).
        $builder = $this->entityManager
            ->getRDBRepository($entityType)
            ->where([Attribute::ID => $lookupId]);

        $ownAttrs = $this->getOwnStorableAttributeList($entityType);

        if ($ownAttrs !== []) {
            $builder->select($ownAttrs);
        }

        return $builder
            ->forUpdate()
            ->findOne();
    }

    /**
     * Return own-table storable non-FOREIGN attributes so FOR UPDATE queries perform InnoDB current reads
     * without emitting foreign-table LEFT JOINs (preventing MariaDB FOR UPDATE lock amplification).
     *
     * @return string[]
     */
    private function getOwnStorableAttributeList(string $entityType): array
    {
        $entityDefs = $this->entityManager->getDefs()->tryGetEntity($entityType);

        if ($entityDefs === null) {
            return [];
        }

        $attrs = [];

        foreach ($entityDefs->getAttributeNameList() as $attrName) {
            $attrDefs = $entityDefs->tryGetAttribute($attrName);

            if (
                $attrDefs === null ||
                $attrDefs->isNotStorable() ||
                $attrDefs->getType() === AttributeType::FOREIGN ||
                $attrDefs->getParam('select') !== null
            ) {
                continue;
            }

            $source = $attrDefs->getParam('source');

            if (is_string($source) && $source !== '' && $source !== 'db') {
                continue;
            }

            $attrs[] = $attrName;
        }

        if ($attrs !== [] && !in_array(Attribute::ID, $attrs, true)) {
            array_unshift($attrs, Attribute::ID);
        }

        return $attrs;
    }

    /**
     * @param string[] $sourceIdList
     * @param array<string, Entity> $lockedById
     * @return list<Entity>
     * @throws BadRequest
     * @throws Conflict
     * @throws Forbidden
     * @throws NotFound
     */
    private function resolveAndValidateSourceEntities(
        string $entityType,
        array $sourceIdList,
        string $canonicalTargetId,
        array $lockedById,
    ): array {
        $sourceEntityList = [];
        $seenCanonicalIds = [];

        foreach ($sourceIdList as $sourceId) {
            $sourceEntity = $this->resolveLockedEntity($entityType, $sourceId, $lockedById);

            if (!$sourceEntity) {
                throw new NotFound("Source record not found.");
            }

            $canonicalSourceId = $sourceEntity->getId();

            if ($canonicalSourceId === $canonicalTargetId) {
                throw new BadRequest("Cannot merge a record into itself.");
            }

            $canonicalKey = "\0" . $canonicalSourceId;

            if (isset($seenCanonicalIds[$canonicalKey])) {
                throw new BadRequest("Duplicate source record ID.");
            }

            $seenCanonicalIds[$canonicalKey] = true;

            if (
                !$this->acl->check($sourceEntity, Table::ACTION_READ) ||
                !$this->acl->check($sourceEntity, Table::ACTION_EDIT) ||
                !$this->acl->check($sourceEntity, Table::ACTION_DELETE)
            ) {
                throw new Forbidden("No read, edit or delete access for one of source entities.");
            }

            if ($sourceEntity->hasAttribute(Field::IS_LOCKED) && $sourceEntity->get(Field::IS_LOCKED)) {
                throw new Conflict("Source record is locked.");
            }

            $sourceEntityList[] = $sourceEntity;
        }

        return $sourceEntityList;
    }

    /**
     * @param PhoneNumber[] $targetPhoneNumbers
     * @param Entity[] $sourceEntityList
     * @throws Forbidden
     */
    private function assertNoDistinctSourcePhoneNumbers(array $targetPhoneNumbers, array $sourceEntityList): void
    {
        $targetKeys = [];

        foreach ($targetPhoneNumbers as $phoneNumber) {
            $number = trim($phoneNumber->getNumber());

            if ($number !== '') {
                $targetKeys["\0" . $number] = true;
            }
        }

        foreach ($sourceEntityList as $sourceEntity) {
            foreach ($this->fetchEntityPhoneNumberList($sourceEntity) as $phoneNumber) {
                $number = trim($phoneNumber->getNumber());

                if ($number !== '' && !isset($targetKeys["\0" . $number])) {
                    throw new Forbidden("No field access to merge 'phoneNumber'.");
                }
            }
        }
    }

    /**
     * @param EmailAddress[] $targetEmailAddresses
     * @param Entity[] $sourceEntityList
     * @throws Forbidden
     */
    private function assertNoDistinctSourceEmailAddresses(array $targetEmailAddresses, array $sourceEntityList): void
    {
        $targetKeys = [];

        foreach ($targetEmailAddresses as $emailAddress) {
            $address = trim($emailAddress->getAddress());

            if ($address !== '') {
                $targetKeys["\0" . strtolower($address)] = true;
            }
        }

        foreach ($sourceEntityList as $sourceEntity) {
            foreach ($this->fetchEntityEmailAddressList($sourceEntity) as $emailAddress) {
                $address = trim($emailAddress->getAddress());

                if ($address !== '' && !isset($targetKeys["\0" . strtolower($address)])) {
                    throw new Forbidden("No field access to merge 'emailAddress'.");
                }
            }
        }
    }

    /**
     * @param Entity[] $sourceEntityList
     * @return string[]
     * @throws Forbidden
     */
    private function collectAuthorizedNoteIds(array $sourceEntityList, Entity $targetEntity): array
    {
        $noteIdList = [];
        $seen = [];
        $targetStreamChecked = false;

        foreach ($sourceEntityList as $sourceEntity) {
            $notes = $this->entityManager
                ->getRDBRepository(Note::ENTITY_TYPE)
                ->where([
                    'type' => [
                        Note::TYPE_POST,
                        Note::TYPE_EMAIL_SENT,
                        Note::TYPE_EMAIL_RECEIVED,
                    ],
                    'parentId' => $sourceEntity->getId(),
                    'parentType' => $sourceEntity->getEntityType(),
                    'deleted' => false,
                ])
                ->find();

            $sourceStreamChecked = false;

            foreach ($notes as $note) {
                if (!$sourceStreamChecked) {
                    if (!$this->acl->tryCheck($sourceEntity, Table::ACTION_STREAM)) {
                        throw new Forbidden("No stream access for source record.");
                    }

                    $sourceStreamChecked = true;
                }

                if (!$targetStreamChecked) {
                    if (!$this->acl->tryCheck($targetEntity, Table::ACTION_STREAM)) {
                        throw new Forbidden("No stream access for target record.");
                    }

                    $targetStreamChecked = true;
                }

                if (!$this->acl->checkEntityRead($note)) {
                    throw new Forbidden("No read access to source note.");
                }

                $noteId = $note->getId();
                $key = "\0" . $noteId;

                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $noteIdList[] = $noteId;
                }
            }
        }

        return $noteIdList;
    }

    /**
     * @param string[] $noteIdList
     * @param string[] $sourceIdList
     */
    private function updateNotes(array $noteIdList, Entity $targetEntity, array $sourceIdList): void
    {
        $updateQuery = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Note::ENTITY_TYPE)
            ->set([
                'parentId' => $targetEntity->getId(),
                'parentType' => $targetEntity->getEntityType(),
            ])
            ->where([
                'id' => $noteIdList,
                'parentId' => $sourceIdList,
                'parentType' => $targetEntity->getEntityType(),
                'deleted' => false,
            ])
            ->build();

        $this->entityManager
            ->getQueryExecutor()
            ->execute($updateQuery);
    }

    /**
     * Recompute superParentType/superParentId and resync note_team/note_user ACL for migrated notes
     * (or all non-deleted notes of $targetEntity when $noteIdList is null) after target update
     * (e.g. Case merged across Accounts, without NoteAcl\Processor's 3-day/50-note cap).
     *
     * @param ?string[] $noteIdList Null means resync all non-deleted notes parented to $targetEntity.
     */
    private function resyncMigratedNotesSuperParentAndAcl(?array $noteIdList, Entity $targetEntity): void
    {
        if ($noteIdList === []) {
            return;
        }

        $entityType = $targetEntity->getEntityType();
        $accountLink = $this->resolveAccountLink($entityType);

        if ($accountLink === null) {
            return;
        }

        $finalTarget = $this->entityManager->getEntityById($entityType, $targetEntity->getId()) ?? $targetEntity;
        $rawAccountId = $this->resolveEntityAccountId($finalTarget, $accountLink);
        $hasAccount = is_string($rawAccountId) && $rawAccountId !== '';

        $superParentType = $hasAccount ? 'Account' : null;
        $superParentId = $hasAccount ? $rawAccountId : null;

        $updateWhere = [
            'parentId' => $targetEntity->getId(),
            'parentType' => $entityType,
            'deleted' => false,
        ];

        if ($noteIdList !== null) {
            $updateWhere['id'] = $noteIdList;
        }

        $updateQuery = $this->entityManager
            ->getQueryBuilder()
            ->update()
            ->in(Note::ENTITY_TYPE)
            ->set([
                'superParentType' => $superParentType,
                'superParentId' => $superParentId,
            ])
            ->where($updateWhere)
            ->build();

        $this->entityManager
            ->getQueryExecutor()
            ->execute($updateQuery);

        $targetTeamIds = [];
        $targetUserIds = [];

        if ($hasAccount) {
            $targetTeamIds = $this->extractTargetTeamIdsForNoteAcl($finalTarget);
            $targetUserIds = $this->extractTargetUserIdsForNoteAcl($finalTarget);
        }

        $aclWhere = [
            'parentId' => $targetEntity->getId(),
            'parentType' => $entityType,
            'relatedId' => null,
            'deleted' => false,
        ];

        if ($noteIdList !== null) {
            $aclWhere['id'] = $noteIdList;
        }

        $migratedNotes = $this->entityManager
            ->getRDBRepository(Note::ENTITY_TYPE)
            ->where($aclWhere)
            ->find();

        foreach ($migratedNotes as $note) {
            if (!$note instanceof Note) {
                continue;
            }

            $note->setAclIsProcessed();
            $note->setTeamsIds($targetTeamIds);
            $note->setUsersIds($targetUserIds);

            $this->entityManager->saveEntity($note, [
                SaveOption::SILENT => true,
                'forceProcessNotifications' => false,
            ]);
        }
    }

    private function resolveAccountLink(string $entityType): ?string
    {
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);
        $configured = $this->metadata->get(['scopes', $entityType, 'accountLink']);

        $candidate = is_string($configured) && $configured !== '' ? $configured : Field::ACCOUNT;
        $relationDefs = $entityDefs->tryGetRelation($candidate);

        if (!$relationDefs) {
            return null;
        }

        if (!in_array($relationDefs->getType(), [RelationType::BELONGS_TO, RelationType::HAS_ONE], true)) {
            return null;
        }

        if ($relationDefs->tryGetForeignEntityType() !== 'Account') {
            return null;
        }

        return $candidate;
    }

    private function resolveEntityAccountId(Entity $entity, string $accountLink): ?string
    {
        $relationDefs = $this->entityManager
            ->getDefs()
            ->getEntity($entity->getEntityType())
            ->tryGetRelation($accountLink);

        if (!$relationDefs) {
            return null;
        }

        if ($relationDefs->getType() === RelationType::BELONGS_TO) {
            $rawId = $entity->get($accountLink . 'Id');

            return is_string($rawId) && $rawId !== '' ? $rawId : null;
        }

        if ($relationDefs->getType() === RelationType::HAS_ONE) {
            $rawId = $entity->get($accountLink . 'Id');

            if (is_string($rawId) && $rawId !== '') {
                return $rawId;
            }

            $relatedAccount = $this->entityManager
                ->getRelation($entity, $accountLink)
                ->findOne();

            return $relatedAccount !== null ? $relatedAccount->getId() : null;
        }

        return null;
    }

    /**
     * @return string[]
     */
    private function extractLinkMultipleIdsFromTarget(Entity $entity, string $field): array
    {
        $entityDefs = $this->entityManager->getDefs()->getEntity($entity->getEntityType());

        if (!$entityDefs->hasField($field)) {
            return [];
        }

        $idsAttr = $field . 'Ids';

        if ($entity->has($idsAttr)) {
            $rawIds = $entity->get($idsAttr);

            if (is_array($rawIds)) {
                return array_values(array_unique(array_filter($rawIds, 'is_string')));
            }
        }

        if ($entityDefs->tryGetRelation($field) !== null) {
            $ids = [];

            foreach ($this->entityManager->getRelation($entity, $field)->find() as $item) {
                $ids[] = $item->getId();
            }

            return array_values(array_unique($ids));
        }

        return [];
    }

    /**
     * @return string[]
     */
    private function extractTargetTeamIdsForNoteAcl(Entity $entity): array
    {
        return $this->extractLinkMultipleIdsFromTarget($entity, Field::TEAMS);
    }

    /**
     * @return string[]
     */
    private function extractTargetUserIdsForNoteAcl(Entity $entity): array
    {
        $entityType = $entity->getEntityType();
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);
        $userIds = [];

        $ownerUserField = $this->aclManager !== null
            ? $this->aclManager->getReadOwnerUserField($entityType)
            : $this->resolveReadOwnerUserFieldFallback($entityType);

        if (is_string($ownerUserField) && $ownerUserField !== '' && $entityDefs->hasField($ownerUserField)) {
            $fieldType = $entityDefs->getField($ownerUserField)->getType();

            if ($fieldType === FieldType::LINK_MULTIPLE) {
                $userIds = array_merge($userIds, $this->extractLinkMultipleIdsFromTarget($entity, $ownerUserField));
            } elseif ($fieldType === FieldType::LINK) {
                $uid = $entity->get($ownerUserField . 'Id');

                if (is_string($uid) && $uid !== '') {
                    $userIds[] = $uid;
                }
            }
        }

        if ($this->metadata->get(['scopes', $entityType, 'collaborators']) && $entityDefs->hasField(Field::COLLABORATORS)) {
            $userIds = array_merge($userIds, $this->extractLinkMultipleIdsFromTarget($entity, Field::COLLABORATORS));
        }

        return array_values(array_unique($userIds));
    }

    /**
     * Fallback matching OwnerUserFieldProvider::get() when 4-arg BC Merger is instantiated without setAclManager().
     */
    private function resolveReadOwnerUserFieldFallback(string $entityType): ?string
    {
        $configured = $this->metadata->get(['aclDefs', $entityType, 'readOwnerUserField']);

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $defs = $this->entityManager->getDefs()->getEntity($entityType);

        if (
            $defs->hasField(Field::ASSIGNED_USERS) &&
            $defs->getField(Field::ASSIGNED_USERS)->getType() === FieldType::LINK_MULTIPLE &&
            $defs->tryGetRelation(Field::ASSIGNED_USERS)?->tryGetForeignEntityType() === 'User'
        ) {
            return Field::ASSIGNED_USERS;
        }

        if (
            $defs->hasField(Field::ASSIGNED_USER) &&
            $defs->getField(Field::ASSIGNED_USER)->getType() === FieldType::LINK &&
            $defs->tryGetRelation(Field::ASSIGNED_USER)?->tryGetForeignEntityType() === 'User'
        ) {
            return Field::ASSIGNED_USER;
        }

        if (
            $defs->hasField(Field::CREATED_BY) &&
            $defs->getField(Field::CREATED_BY)->getType() === FieldType::LINK &&
            $defs->tryGetRelation(Field::CREATED_BY)?->tryGetForeignEntityType() === 'User'
        ) {
            return Field::CREATED_BY;
        }

        return null;
    }

    /**
     * Collect single-file/image transfer requests from $clonedData WITHOUT querying the DB,
     * checking field READ ACL before comparing against target/sources (no hidden-field equality oracle).
     *
     * @param Entity[] $sourceEntityList
     * @return list<array{field: string, attachmentId: string, matchingSourceIds: list<string>}>
     * @throws Forbidden
     */
    private function collectSingleFileTransferRequests(
        Entity $targetEntity,
        array $sourceEntityList,
        stdClass $clonedData,
    ): array {
        $entityType = $targetEntity->getEntityType();
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        /** @var list<array{field: string, attachmentId: string, matchingSourceIds: list<string>}> $requests */
        $requests = [];

        foreach ($entityDefs->getFieldList() as $fieldDefs) {
            $fieldType = $fieldDefs->getType();

            if (!in_array($fieldType, [FieldType::FILE, FieldType::IMAGE], true)) {
                continue;
            }

            $fieldName = $fieldDefs->getName();
            $idAttr = $fieldName . 'Id';

            if (!property_exists($clonedData, $idAttr) || !is_string($clonedData->$idAttr) || $clonedData->$idAttr === '') {
                continue;
            }

            // Fail closed on hidden File/Image fields BEFORE comparing $chosenAttId against target/sources
            // to eliminate a hidden-field equality/existence oracle.
            if (!$this->acl->checkField($entityType, $fieldName, Table::ACTION_READ)) {
                throw new Forbidden("No field access to merge '$fieldName'.");
            }

            $chosenAttId = $clonedData->$idAttr;

            if ($chosenAttId === $targetEntity->get($idAttr)) {
                continue;
            }

            /** @var list<string> $matchingSourceIds */
            $matchingSourceIds = [];

            foreach ($sourceEntityList as $sourceEntity) {
                if ($sourceEntity->get($idAttr) === $chosenAttId) {
                    $matchingSourceIds[] = $sourceEntity->getId();
                }
            }

            if ($matchingSourceIds === []) {
                continue;
            }

            if (!$this->acl->checkField($entityType, $fieldName, Table::ACTION_EDIT)) {
                throw new Forbidden("No field access to merge '$fieldName'.");
            }

            $requests[] = [
                'field' => $fieldName,
                'attachmentId' => $chosenAttId,
                'matchingSourceIds' => $matchingSourceIds,
            ];
        }

        return $requests;
    }

    /**
     * Hydrate and validate pre-locked single-file/image attachments chosen from source records.
     *
     * @param list<array{field: string, attachmentId: string, matchingSourceIds: list<string>}> $requests
     * @return list<array{0: Attachment, 1: string}>
     * @throws Forbidden
     */
    private function finalizeSingleFileTransfers(
        Entity $targetEntity,
        array $requests,
    ): array {
        if ($requests === []) {
            return [];
        }

        $entityType = $targetEntity->getEntityType();
        /** @var array<string, true> $attIdSet */
        $attIdSet = [];

        foreach ($requests as $req) {
            $attIdSet[$req['attachmentId']] = true;
        }

        $sortedAttIds = array_map('strval', array_keys($attIdSet));
        sort($sortedAttIds, SORT_STRING);

        /** @var array<string, Attachment> $lockedAttachments */
        $lockedAttachments = [];

        if (
            $this->entityManager->hasRepository(Attachment::ENTITY_TYPE) &&
            $this->entityManager->getRepository(Attachment::ENTITY_TYPE) instanceof RDBRepository
        ) {
            $attBuilder = $this->entityManager
                ->getRDBRepository(Attachment::ENTITY_TYPE)
                ->where([Attribute::ID => $sortedAttIds]);

            $ownAttAttrs = $this->getOwnStorableAttributeList(Attachment::ENTITY_TYPE);

            if ($ownAttAttrs !== []) {
                $attBuilder->select($ownAttAttrs);
            }

            $lockedCollection = $attBuilder
                ->order(Attribute::ID)
                ->forUpdate()
                ->find();

            foreach ($lockedCollection as $att) {
                if ($att instanceof Attachment) {
                    $lockedAttachments["\0" . $att->getId()] = $att;
                }
            }
        }

        $planned = [];
        $seenAttIds = [];

        foreach ($requests as $req) {
            $attId = $req['attachmentId'];
            $fieldName = $req['field'];
            $matchingSourceIdSet = [];

            foreach ($req['matchingSourceIds'] as $srcId) {
                $matchingSourceIdSet["\0" . $srcId] = true;
            }

            $attachment = $lockedAttachments["\0" . $attId] ?? null;

            if (!$attachment instanceof Attachment) {
                throw new Forbidden("Source attachment '$attId' not found.");
            }

            if ($attachment->get('isBeingUploaded')) {
                throw new Forbidden("Cannot merge an attachment that is still being uploaded.");
            }

            $role = $attachment->get('role');

            if (!in_array($role, [null, '', Attachment::ROLE_ATTACHMENT], true)) {
                throw new Forbidden("Invalid attachment role for '$fieldName'.");
            }

            $attField = $attachment->get('field');

            if (is_string($attField) && $attField !== '' && $attField !== $fieldName) {
                throw new Forbidden("Attachment '$attId' belongs to a different field.");
            }

            $attRelType = $attachment->get('relatedType');
            $attRelId = $attachment->get('relatedId');
            $attParentType = $attachment->get('parentType');
            $attParentId = $attachment->get('parentId');

            $hasRel = is_string($attRelId) && $attRelId !== '';
            $hasParent = is_string($attParentId) && $attParentId !== '';

            if (!$hasRel && !$hasParent) {
                throw new Forbidden("Attachment '$attId' is not owned by the source record.");
            }

            if ($hasRel && ($attRelType !== $entityType || !isset($matchingSourceIdSet["\0" . $attRelId]))) {
                throw new Forbidden("Attachment '$attId' belongs to another record.");
            }

            if ($hasParent && ($attParentType !== $entityType || !isset($matchingSourceIdSet["\0" . $attParentId]))) {
                throw new Forbidden("Attachment '$attId' belongs to another parent record.");
            }

            if ($hasRel && $hasParent && $attRelId !== $attParentId) {
                throw new Forbidden("Attachment '$attId' has inconsistent source ownership.");
            }

            $verifiedOwnerSourceId = $hasRel ? $attRelId : (string) $attParentId;

            if (!$this->acl->tryCheck($attachment, Table::ACTION_READ)) {
                throw new Forbidden("No read access to source attachment '$attId'.");
            }

            if (!isset($seenAttIds["\0" . $attId])) {
                $seenAttIds["\0" . $attId] = true;
                $planned[] = [$attachment, $verifiedOwnerSourceId];
            }
        }

        return $planned;
    }

    private function transferSingleFileAttachment(
        Attachment $attachment,
        Entity $targetEntity,
        string $ownerSourceId,
    ): void {
        $entityType = $targetEntity->getEntityType();
        $targetId = $targetEntity->getId();

        if ($attachment->get('relatedType') === $entityType && $attachment->get('relatedId') === $ownerSourceId) {
            $attachment->set([
                'relatedType' => $entityType,
                'relatedId' => $targetId,
            ]);
        }

        if ($attachment->get('parentType') === $entityType && $attachment->get('parentId') === $ownerSourceId) {
            $attachment->set([
                'parentType' => $entityType,
                'parentId' => $targetId,
            ]);
        }

        $this->entityManager->saveEntity($attachment);
    }

    /**
     * Return sorted distinct non-id localKey attribute names used by self-referencing HAS_MANY/HAS_CHILDREN relations.
     *
     * @return list<string>
     */
    private function getSelfRefNonIdLocalKeys(string $entityType): array
    {
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);
        $keys = [];

        foreach ($this->getMergeLinkList($entityType) as $link) {
            $relationDefs = $entityDefs->tryGetRelation($link);

            if (!$relationDefs || !$relationDefs->hasForeignEntityType()) {
                continue;
            }

            $type = $relationDefs->getType();

            if (
                ($type !== RelationType::HAS_MANY && $type !== RelationType::HAS_CHILDREN && $type !== RelationType::HAS_ONE) ||
                $relationDefs->getForeignEntityType() !== $entityType
            ) {
                continue;
            }

            $localKey = $relationDefs->hasKey() ? $relationDefs->getKey() : Attribute::ID;

            if ($localKey !== Attribute::ID) {
                $keys[] = $localKey;
            }
        }

        $keys = array_values(array_unique($keys));
        sort($keys, SORT_STRING);

        return $keys;
    }

    private function hasSelfRefNonIdHasOne(string $entityType): bool
    {
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        foreach ($this->getMergeLinkList($entityType) as $link) {
            $relationDefs = $entityDefs->tryGetRelation($link);

            if (
                !$relationDefs ||
                !$relationDefs->hasForeignEntityType() ||
                $relationDefs->getType() !== RelationType::HAS_ONE ||
                $relationDefs->getForeignEntityType() !== $entityType
            ) {
                continue;
            }

            $localKey = $relationDefs->hasKey() ? $relationDefs->getKey() : Attribute::ID;

            if ($localKey !== Attribute::ID) {
                return true;
            }
        }

        return false;
    }

    /**
     * Read provisional non-id localKey values of source records without acquiring any DB locks,
     * so lockRecords() can lock target, sources, and self-referencing children using plain scalar
     * predicates in one deterministic ORDER BY id FOR UPDATE query (zero subqueries in FOR UPDATE).
     *
     * @param string[] $sourceIdList
     * @param list<string> $localKeys
     * @return array<string, list<string|int>>
     */
    private function collectProvisionalSourceLocalKeys(
        string $entityType,
        array $sourceIdList,
        array $localKeys,
    ): array {
        $sortedSources = array_values(array_unique($sourceIdList));
        sort($sortedSources, SORT_STRING);

        if ($sortedSources === [] || $localKeys === []) {
            return [];
        }

        $selectAttrs = array_values(array_unique(array_merge([Attribute::ID], $localKeys)));

        $sources = $this->entityManager
            ->getRDBRepository($entityType)
            ->where([Attribute::ID => $sortedSources])
            ->select($selectAttrs)
            ->find();

        $sourceList = [];

        foreach ($sources as $sourceEntity) {
            $sourceList[] = $sourceEntity;
        }

        return $this->extractSourceLocalKeys($sourceList, $localKeys);
    }

    /**
     * @param list<Entity> $sourceEntityList
     * @param list<string> $localKeys
     * @return array<string, list<string|int>>
     */
    private function extractSourceLocalKeys(array $sourceEntityList, array $localKeys): array
    {
        $result = [];

        foreach ($localKeys as $localKey) {
            $seen = [];
            $values = [];

            foreach ($sourceEntityList as $sourceEntity) {
                $val = $sourceEntity->get($localKey);

                if (!is_string($val) && !is_int($val)) {
                    continue;
                }

                $mapKey = "\0" . (string) $val;

                if (!isset($seen[$mapKey])) {
                    $seen[$mapKey] = true;
                    $values[] = $val;
                }
            }

            usort($values, static fn (string|int $a, string|int $b): int => strcmp((string) $a, (string) $b));
            $result[$localKey] = $values;
        }

        return $result;
    }

    /**
     * @param array<string, list<string|int>> $observedLiveKeys
     * @param array<string, list<string|int>> $provisionalKeys
     */
    private function areLocalKeysCoveredByProvisional(array $observedLiveKeys, array $provisionalKeys): bool
    {
        foreach ($observedLiveKeys as $localKey => $liveValues) {
            if ($liveValues === []) {
                continue;
            }

            $provSet = [];

            foreach ($provisionalKeys[$localKey] ?? [] as $provVal) {
                $provSet["\0" . (string) $provVal] = true;
            }

            foreach ($liveValues as $liveVal) {
                if (!isset($provSet["\0" . (string) $liveVal])) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Collect WHERE clauses for self-referencing HAS_MANY/HAS_CHILDREN relations so lockRecords()
     * acquires locks on target, sources, and self-referencing children in ONE ascending ORDER BY id
     * FOR UPDATE query using plain scalar predicates (avoiding MariaDB subquery AB-BA deadlocks
     * and PostgreSQL unlocked-subquery MVCC TOCTOU).
     *
     * @param string[] $sourceIdList
     * @param array<string, list<string|int>> $provisionalNonIdKeys
     * @return list<array<string, mixed>>
     */
    private function collectSelfRefHasManyLockClauses(
        string $entityType,
        string $targetId,
        array $sourceIdList,
        array $provisionalNonIdKeys = [],
    ): array {
        $sortedSources = array_values(array_unique($sourceIdList));
        sort($sortedSources, SORT_STRING);

        if ($sortedSources === []) {
            return [];
        }

        $sortedWithTarget = array_values(array_unique(array_merge([$targetId], $sortedSources)));
        sort($sortedWithTarget, SORT_STRING);

        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);
        $clauses = [];

        foreach ($this->getMergeLinkList($entityType) as $link) {
            $relationDefs = $entityDefs->tryGetRelation($link);

            if (!$relationDefs || !$relationDefs->hasForeignEntityType()) {
                continue;
            }

            $type = $relationDefs->getType();

            if (
                ($type !== RelationType::HAS_MANY && $type !== RelationType::HAS_CHILDREN && $type !== RelationType::HAS_ONE) ||
                $relationDefs->getForeignEntityType() !== $entityType
            ) {
                continue;
            }

            $localKey = $relationDefs->hasKey() ? $relationDefs->getKey() : Attribute::ID;

            if ($localKey === Attribute::ID) {
                $idsToLock = $type === RelationType::HAS_ONE ? $sortedWithTarget : $sortedSources;
                $where = $this->buildHasManyBaseWhere($entityType, $relationDefs, $idsToLock);
            } else {
                $provisionalValues = $provisionalNonIdKeys[$localKey] ?? [];

                if ($provisionalValues === []) {
                    continue;
                }

                $where = $this->buildHasManyBaseWhere($entityType, $relationDefs, $provisionalValues);
            }

            $conditions = $relationDefs->getParam('conditions');

            if (is_array($conditions) && $conditions !== []) {
                $clauses[] = ['AND' => [$where, $conditions]];
            } else {
                $clauses[] = $where;
            }
        }

        return $clauses;
    }

    /**
     * @param Entity[] $sourceEntityList
     * @param list<string> $extraAttachmentIds Single-file Attachment IDs to pre-lock in canonical table/ID order.
     * @return array{
     *     0: list<array{0: string, 1: Entity, 2: ?array<string, mixed>}>,
     *     1: array<string, list<string>>,
     *     2: list<array{0: string, 1: Entity, 2: ?array<string, mixed>}>,
     *     3: list<array{0: string, 1: Entity, 2: array<string, mixed>}>,
     * }
     * @throws Conflict
     * @throws Forbidden
     */
    private function prepareLinkMergePlan(
        Entity $targetEntity,
        array $sourceEntityList,
        array $extraAttachmentIds = [],
    ): array {
        $entityType = $targetEntity->getEntityType();
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);
        $mergeLinkList = $this->getMergeLinkList($entityType);

        // Batch-lock all candidate HAS_MANY / HAS_CHILDREN / HAS_ONE rows (plus single-file Attachment IDs)
        // once per foreign table in deterministic alphabetical table + ORDER BY id order.
        $this->preLockHasManyForeignRows(
            $entityType,
            $targetEntity,
            $sourceEntityList,
            $mergeLinkList,
            $extraAttachmentIds
        );

        /** @var list<array{0: string, 1: Entity, 2: ?array<string, mixed>}> $planned */
        $planned = [];
        /** @var list<array{0: string, 1: Entity, 2: ?array<string, mixed>}> $preservedSharedLinks */
        $preservedSharedLinks = [];
        /** @var array<string, array{0: string, 1: Entity, 2: array<string, mixed>}> $plannedColumnUpdatesByKey */
        $plannedColumnUpdatesByKey = [];
        /** @var array<string, int> $plannedManyManyIndex */
        $plannedManyManyIndex = [];
        /** @var array<string, int> $preservedSharedIndex */
        $preservedSharedIndex = [];
        /** @var array<string, list<Entity>> $targetHasOneCache */
        $targetHasOneCache = [];
        /** @var array<string, string> $plannedHasOneByLink */
        $plannedHasOneByLink = [];
        $mergedAssignmentLinkIds = [];
        $mergedEntityIdSet = ["\0" . $targetEntity->getId() => true];

        foreach ($sourceEntityList as $sourceEntity) {
            $mergedEntityIdSet["\0" . $sourceEntity->getId()] = true;
        }

        // Preserve target's existing non-inline ATTACHMENT_MULTIPLE HAS_CHILDREN attachments so that
        // Service::update() cannot silently unrelate & orphan-delete them when $data->{$link.'Ids'}
        // carries only source attachments or [].
        foreach ($mergeLinkList as $link) {
            $relationDefs = $entityDefs->tryGetRelation($link);

            if (
                !$relationDefs ||
                $relationDefs->getType() !== RelationType::HAS_CHILDREN ||
                $entityDefs->tryGetField($link)?->getType() !== FieldType::ATTACHMENT_MULTIPLE
            ) {
                continue;
            }

            foreach ($this->fetchSourceRelatedForMerge($targetEntity, $entityType, $link, $relationDefs) as $targetAtt) {
                if (!$targetAtt instanceof Attachment) {
                    continue;
                }

                $attRole = $targetAtt->get('role');

                if (!in_array($attRole, [null, '', Attachment::ROLE_ATTACHMENT], true)) {
                    continue;
                }

                $attField = $targetAtt->get('field');

                if (is_string($attField) && $attField !== '' && $attField !== $link) {
                    continue;
                }

                $preservedSharedLinks[] = [$link, $targetAtt, null];
            }
        }

        foreach ($sourceEntityList as $sourceEntity) {
            foreach ($mergeLinkList as $link) {
                $relationDefs = $entityDefs->tryGetRelation($link);

                if (!$relationDefs) {
                    continue;
                }

                $type = $relationDefs->getType();
                $columnAttributeMap = $this->getLinkColumnAttributeMap($entityType, $link);
                $optedOutAttribute = is_array($columnAttributeMap) ? ($columnAttributeMap['optedOut'] ?? null) : null;

                $collection = $this->fetchSourceRelatedForMerge($sourceEntity, $entityType, $link, $relationDefs);

                $relatedEntities = [];

                foreach ($collection as $relatedEntity) {
                    if (
                        $relatedEntity->getEntityType() === $entityType &&
                        isset($mergedEntityIdSet["\0" . $relatedEntity->getId()])
                    ) {
                        continue;
                    }

                    if ($type === RelationType::HAS_CHILDREN && $relatedEntity instanceof Attachment) {
                        $attRole = $relatedEntity->get('role');

                        if (!in_array($attRole, [null, '', Attachment::ROLE_ATTACHMENT], true)) {
                            continue;
                        }

                        $attField = $relatedEntity->get('field');

                        if (is_string($attField) && $attField !== '' && $attField !== $link) {
                            continue;
                        }

                        $attRelType = $relatedEntity->get('relatedType');
                        $attRelId = $relatedEntity->get('relatedId');

                        if (
                            is_string($attRelId) &&
                            $attRelId !== '' &&
                            ($attRelType !== $entityType || $attRelId !== $sourceEntity->getId())
                        ) {
                            throw new Forbidden("Attachment '{$relatedEntity->getId()}' belongs to another related record.");
                        }
                    }

                    if ($type === RelationType::HAS_ONE) {
                        // Enforce link and foreign-record ACL BEFORE checking target/multi-source HAS_ONE
                        // conflicts so unauthorized callers receive 403 Forbidden (never a 409 existence oracle).
                        $this->assertLinkMergeAllowed($targetEntity, $sourceEntity, $link);
                        $this->assertForeignEntityMergeAllowed($targetEntity, $link, $type, $relatedEntity);

                        if (!array_key_exists($link, $targetHasOneCache)) {
                            $targetRows = [];

                            foreach ($this->fetchSourceRelatedForMerge($targetEntity, $entityType, $link, $relationDefs) as $tRel) {
                                if (
                                    $tRel->getEntityType() === $entityType &&
                                    isset($mergedEntityIdSet["\0" . $tRel->getId()])
                                ) {
                                    continue;
                                }

                                $targetRows[] = $tRel;
                            }

                            $targetHasOneCache[$link] = $targetRows;
                        }

                        if ($targetHasOneCache[$link] !== []) {
                            $targetHasOneEntity = $targetHasOneCache[$link][0];

                            if (!$this->acl->tryCheck($targetHasOneEntity, Table::ACTION_READ)) {
                                throw new Forbidden("No read access to target '$link' relation.");
                            }

                            if ($targetHasOneEntity->getId() !== $relatedEntity->getId()) {
                                throw new Conflict("Conflicting '$link' relation between target and source records.");
                            }

                            continue;
                        }

                        if (isset($plannedHasOneByLink[$link])) {
                            if ($plannedHasOneByLink[$link] !== $relatedEntity->getId()) {
                                throw new Conflict("Conflicting '$link' relations across source records.");
                            }

                            continue;
                        }

                        $plannedHasOneByLink[$link] = $relatedEntity->getId();
                    }

                    if ($type === RelationType::MANY_MANY) {
                        $mmKey = $link . "\0" . $relatedEntity->getId();
                        $sourceOptedOut = $optedOutAttribute !== null && (bool) $relatedEntity->get($optedOutAttribute);

                        if (isset($plannedManyManyIndex[$mmKey])) {
                            $plannedIdx = $plannedManyManyIndex[$mmKey];
                            $plannedItem = $planned[$plannedIdx];

                            if ($sourceOptedOut && empty($plannedItem[2]['optedOut'])) {
                                $this->assertLinkMergeAllowed($targetEntity, $sourceEntity, $link);
                                $this->assertForeignEntityMergeAllowed($targetEntity, $link, $type, $relatedEntity);

                                $existingMap = $plannedItem[2] ?? [];
                                $existingMap['optedOut'] = true;
                                $planned[$plannedIdx] = [$plannedItem[0], $plannedItem[1], $existingMap];
                            }

                            continue;
                        }

                        if (isset($preservedSharedIndex[$mmKey])) {
                            $sharedIdx = $preservedSharedIndex[$mmKey];
                            $sharedItem = $preservedSharedLinks[$sharedIdx];

                            if ($sourceOptedOut && empty($sharedItem[2]['optedOut'])) {
                                $this->assertLinkMergeAllowed($targetEntity, $sourceEntity, $link);
                                $this->assertForeignEntityMergeAllowed($targetEntity, $link, $type, $relatedEntity);

                                $existingMap = $sharedItem[2] ?? [];
                                $existingMap['optedOut'] = true;
                                $preservedSharedLinks[$sharedIdx] = [$sharedItem[0], $sharedItem[1], $existingMap];
                                $plannedColumnUpdatesByKey[$mmKey] = [$link, $relatedEntity, ['optedOut' => true]];
                            }

                            continue;
                        }

                        if ($this->entityManager->getRelation($targetEntity, $link)->isRelated($relatedEntity)) {
                            $targetMap = null;

                            if ($columnAttributeMap) {
                                $existingTargetRel = $this->entityManager
                                    ->getRelation($targetEntity, $link)
                                    ->where([Attribute::ID => $relatedEntity->getId()])
                                    ->findOne();

                                if ($existingTargetRel !== null) {
                                    $targetMap = array_map(
                                        static fn ($attribute) => $existingTargetRel->get($attribute),
                                        $columnAttributeMap
                                    );
                                }
                            }

                            if ($sourceOptedOut && empty($targetMap['optedOut'])) {
                                $this->assertLinkMergeAllowed($targetEntity, $sourceEntity, $link);
                                $this->assertForeignEntityMergeAllowed($targetEntity, $link, $type, $relatedEntity);

                                $targetMap ??= [];
                                $targetMap['optedOut'] = true;
                                $plannedColumnUpdatesByKey[$mmKey] = [$link, $relatedEntity, ['optedOut' => true]];
                            }

                            $preservedSharedLinks[] = [$link, $relatedEntity, $targetMap];
                            $preservedSharedIndex[$mmKey] = count($preservedSharedLinks) - 1;

                            continue;
                        }
                    }

                    $relatedEntities[] = $relatedEntity;
                }

                if ($relatedEntities === []) {
                    continue;
                }

                $this->assertLinkMergeAllowed($targetEntity, $sourceEntity, $link);

                foreach ($relatedEntities as $relatedEntity) {
                    if ($type === RelationType::MANY_MANY) {
                        $mmKey = $link . "\0" . $relatedEntity->getId();
                        $sourceOptedOut = $optedOutAttribute !== null && (bool) $relatedEntity->get($optedOutAttribute);

                        if (isset($plannedManyManyIndex[$mmKey])) {
                            $plannedIdx = $plannedManyManyIndex[$mmKey];
                            $plannedItem = $planned[$plannedIdx];

                            if ($sourceOptedOut && empty($plannedItem[2]['optedOut'])) {
                                $this->assertForeignEntityMergeAllowed($targetEntity, $link, $type, $relatedEntity);

                                $existingMap = $plannedItem[2] ?? [];
                                $existingMap['optedOut'] = true;
                                $planned[$plannedIdx] = [$plannedItem[0], $plannedItem[1], $existingMap];
                            }

                            continue;
                        }
                    }

                    $this->assertForeignEntityMergeAllowed($targetEntity, $link, $type, $relatedEntity);

                    $map = null;

                    if ($columnAttributeMap) {
                        $map = array_map(
                            static fn ($attribute) => $relatedEntity->get($attribute),
                            $columnAttributeMap
                        );
                    }

                    $planned[] = [$link, $relatedEntity, $map];

                    if ($type === RelationType::MANY_MANY) {
                        $plannedManyManyIndex[$link . "\0" . $relatedEntity->getId()] = count($planned) - 1;
                    }

                    if (in_array($link, self::ASSIGNMENT_LINK_LIST, true)) {
                        $mergedAssignmentLinkIds[$link][] = $relatedEntity->getId();
                    }
                }
            }
        }

        return [
            $planned,
            $mergedAssignmentLinkIds,
            $preservedSharedLinks,
            array_values($plannedColumnUpdatesByKey),
        ];
    }

    /**
     * @param mixed $localValue
     * @return array<string, mixed>
     */
    private function buildHasManyBaseWhere(
        string $entityType,
        RelationDefs $relationDefs,
        mixed $localValue,
    ): array {
        $type = $relationDefs->getType();

        if ($type === RelationType::HAS_MANY || $type === RelationType::HAS_ONE) {
            $foreignKey = $relationDefs->hasForeignKey() ? $relationDefs->getForeignKey() : null;

            if (!$foreignKey && $relationDefs->hasForeignRelationName()) {
                $foreignKey = $relationDefs->getForeignRelationName() . 'Id';
            }

            if (!$foreignKey) {
                $foreignKey = lcfirst($entityType) . 'Id';
            }

            return [$foreignKey => $localValue];
        }

        $foreignKey = $relationDefs->hasForeignKey()
            ? $relationDefs->getForeignKey()
            : 'parentId';
        $rawForeignType = $relationDefs->getParam('foreignType');
        $foreignType = is_string($rawForeignType) && $rawForeignType !== ''
            ? $rawForeignType
            : 'parentType';

        $where = [
            $foreignKey => $localValue,
            $foreignType => $entityType,
        ];

        return $where;
    }

    /**
     * @return ?array{where: array<string, mixed>, conditions: ?array<string|int, mixed>}
     */
    private function buildHasManyWhereParts(
        Entity $sourceEntity,
        string $entityType,
        RelationDefs $relationDefs,
    ): ?array {
        $localKey = $relationDefs->hasKey() ? $relationDefs->getKey() : Attribute::ID;
        $localValue = $sourceEntity->get($localKey);

        if (!is_string($localValue) && !is_int($localValue)) {
            return null;
        }

        $where = $this->buildHasManyBaseWhere($entityType, $relationDefs, $localValue);
        $rawConditions = $relationDefs->getParam('conditions');
        $conditions = is_array($rawConditions) && $rawConditions !== [] ? $rawConditions : null;

        if (
            $relationDefs->getType() === RelationType::HAS_CHILDREN &&
            $relationDefs->tryGetForeignEntityType() === Attachment::ENTITY_TYPE
        ) {
            $attachmentGuard = [
                'AND' => [
                    [
                        'OR' => [
                            ['role' => [Attachment::ROLE_ATTACHMENT, '']],
                            ['role' => null],
                        ],
                    ],
                    [
                        'OR' => [
                            ['field' => [$relationDefs->getName(), '']],
                            ['field' => null],
                        ],
                    ],
                ],
            ];
            $conditions = $conditions !== null
                ? ['AND' => [$conditions, $attachmentGuard]]
                : $attachmentGuard;
        }

        return [
            'where' => $where,
            'conditions' => $conditions,
        ];
    }

    /**
     * Acquire ONE SELECT id ... ORDER BY id FOR UPDATE lock per foreign entity type (sorted alphabetically)
     * across all sources (and target for HAS_ONE / ATTACHMENT_MULTIPLE HAS_CHILDREN) plus any single-file
     * Attachment IDs, preventing cross-table and intra-table AB-BA deadlocks and MariaDB LEFT JOIN lock amplification.
     *
     * @param Entity[] $sourceEntityList
     * @param string[] $mergeLinkList
     * @param list<string> $extraAttachmentIds
     */
    private function preLockHasManyForeignRows(
        string $entityType,
        Entity $targetEntity,
        array $sourceEntityList,
        array $mergeLinkList,
        array $extraAttachmentIds = [],
    ): void {
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);
        /** @var array<string, list<array{where: array<string, mixed>, conditions: ?array<string|int, mixed>}>> $clausesByForeignEntity */
        $clausesByForeignEntity = [];

        if (
            $extraAttachmentIds !== [] &&
            $entityType !== Attachment::ENTITY_TYPE &&
            $this->entityManager->hasRepository(Attachment::ENTITY_TYPE) &&
            $this->entityManager->getRepository(Attachment::ENTITY_TYPE) instanceof RDBRepository
        ) {
            $clausesByForeignEntity[Attachment::ENTITY_TYPE][] = [
                'where' => [Attribute::ID => $extraAttachmentIds],
                'conditions' => null,
            ];
        }

        foreach ($mergeLinkList as $link) {
            $relationDefs = $entityDefs->tryGetRelation($link);

            if (!$relationDefs || !$relationDefs->hasForeignEntityType()) {
                continue;
            }

            $type = $relationDefs->getType();

            if (
                $type !== RelationType::HAS_MANY &&
                $type !== RelationType::HAS_CHILDREN &&
                $type !== RelationType::HAS_ONE
            ) {
                continue;
            }

            $foreignEntityType = $relationDefs->getForeignEntityType();

            // All self-referencing HAS_MANY / HAS_CHILDREN / HAS_ONE rows (both id and non-id localKey) are
            // already locked together with target/sources in lockRecords()'s unified ORDER BY id query.
            if ($foreignEntityType === $entityType) {
                continue;
            }

            if (
                !$this->entityManager->hasRepository($foreignEntityType) ||
                !$this->entityManager->getRepository($foreignEntityType) instanceof RDBRepository
            ) {
                continue;
            }

            $includeTarget =
                $type === RelationType::HAS_ONE ||
                (
                    $type === RelationType::HAS_CHILDREN &&
                    $entityDefs->tryGetField($link)?->getType() === FieldType::ATTACHMENT_MULTIPLE
                );

            $owners = $includeTarget
                ? array_merge([$targetEntity], $sourceEntityList)
                : $sourceEntityList;

            foreach ($owners as $ownerEntity) {
                $parts = $this->buildHasManyWhereParts($ownerEntity, $entityType, $relationDefs);

                if ($parts !== null) {
                    $clausesByForeignEntity[$foreignEntityType][] = $parts;
                }
            }
        }

        ksort($clausesByForeignEntity, SORT_STRING);

        foreach ($clausesByForeignEntity as $foreignEntityType => $clauseList) {
            $repo = $this->entityManager->getRDBRepository($foreignEntityType);

            if (count($clauseList) === 1) {
                $builder = $repo->where($clauseList[0]['where']);

                if ($clauseList[0]['conditions'] !== null) {
                    $builder->where($clauseList[0]['conditions']);
                }
            } else {
                $orItems = [];

                foreach ($clauseList as $parts) {
                    if ($parts['conditions'] !== null) {
                        $orItems[] = ['AND' => [$parts['where'], $parts['conditions']]];
                    } else {
                        $orItems[] = $parts['where'];
                    }
                }

                $builder = $repo->where(['OR' => $orItems]);
            }

            $preLockCollection = $builder
                ->select([Attribute::ID])
                ->order(Attribute::ID)
                ->forUpdate()
                ->find();

            // RDBSelectBuilder::forUpdate() returns a lazy SthCollection; drain it so the SQL executes.
            foreach ($preLockCollection as $_) {
            }
        }
    }

    /**
     * Fetch HAS_MANY / HAS_CHILDREN candidate foreign rows (already locked in deterministic ORDER BY id
     * order by preLockHasManyForeignRows() / lockRecords()) matching ORM\Mapper\Helper::getRelationKeys()
     * and BaseMapper::selectRelated().
     *
     * @return iterable<Entity>
     */
    private function fetchSourceRelatedForMerge(
        Entity $sourceEntity,
        string $entityType,
        string $link,
        RelationDefs $relationDefs,
    ): iterable {
        $type = $relationDefs->getType();

        if (
            ($type === RelationType::HAS_MANY || $type === RelationType::HAS_CHILDREN || $type === RelationType::HAS_ONE) &&
            $relationDefs->hasForeignEntityType()
        ) {
            $foreignEntityType = $relationDefs->getForeignEntityType();

            if (
                $this->entityManager->hasRepository($foreignEntityType) &&
                $this->entityManager->getRepository($foreignEntityType) instanceof RDBRepository
            ) {
                $parts = $this->buildHasManyWhereParts($sourceEntity, $entityType, $relationDefs);

                if ($parts === null) {
                    return [];
                }

                $builder = $this->entityManager
                    ->getRDBRepository($foreignEntityType)
                    ->where($parts['where']);

                if ($parts['conditions'] !== null) {
                    $builder->where($parts['conditions']);
                }

                $ownAttrs = $this->getOwnStorableAttributeList($foreignEntityType);

                if ($ownAttrs !== []) {
                    $builder->select($ownAttrs);
                }

                return $builder
                    ->order(Attribute::ID)
                    ->forUpdate()
                    ->find();
            }
        }

        return $this->entityManager
            ->getRelation($sourceEntity, $link)
            ->find();
    }

    /**
     * @throws Forbidden
     */
    private function assertLinkMergeAllowed(Entity $targetEntity, Entity $sourceEntity, string $link): void
    {
        $entityType = $targetEntity->getEntityType();
        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);
        $relationDefs = $entityDefs->tryGetRelation($link);

        if (!$relationDefs) {
            throw new Forbidden("Invalid relation '$link'.");
        }

        if (!$this->acl->checkLink($entityType, $link, Table::ACTION_READ)) {
            throw new Forbidden("No read access to link '$link'.");
        }

        $type = $relationDefs->getType();
        $fieldType = $entityDefs->tryGetField($link)?->getType();
        $isReadOnlyHasOneLinkOne =
            $type === RelationType::HAS_ONE &&
            $fieldType === FieldType::LINK_ONE &&
            in_array($link, self::READONLY_LINK_ONE_HAS_ONE_ALLOWLIST[$entityType] ?? [], true) &&
            (bool) $this->metadata->get(['entityDefs', $entityType, 'fields', $link, 'readOnly']);

        if ($entityDefs->hasField($link)) {
            if (!$this->acl->checkField($entityType, $link, Table::ACTION_READ)) {
                throw new Forbidden("No field access to link '$link'.");
            }

            if ($isReadOnlyHasOneLinkOne) {
                $this->assertNotRestrictedByEntityAclOrRole($entityType, $link);
            } elseif (!$this->acl->checkField($entityType, $link, Table::ACTION_EDIT)) {
                throw new Forbidden("No field access to link '$link'.");
            }
        }

        /** @var Table::ACTION_* $requiredAccess */
        $requiredAccess = $this->metadata->get(['recordDefs', $entityType, 'relationships', $link, 'linkRequiredAccess'])
            ?? Table::ACTION_EDIT;

        if (
            !$this->acl->tryCheck($targetEntity, $requiredAccess) ||
            !$this->acl->tryCheck($sourceEntity, $requiredAccess)
        ) {
            throw new Forbidden("No required access for link '$link'.");
        }

        $isManyField =
            $fieldType === FieldType::LINK_MULTIPLE ||
            $fieldType === FieldType::ATTACHMENT_MULTIPLE;

        $foreignEntityType = $relationDefs->tryGetForeignEntityType();
        $foreignRel = $relationDefs->tryGetForeignRelationName();

        if ($type === RelationType::MANY_MANY) {
            // Link-multiple / attachment-multiple fields (e.g. Case.collaborators, Task.collaborators)
            // are already gated by checkLink(..., ACTION_READ) and checkField(..., ACTION_READ & ACTION_EDIT),
            // matching LinkCheck::processCheckLinkWithoutField() so readOnly link-endpoint markers do not
            // break legitimate merges while User.teams / Email.users remain blocked via field ACL.
            if (!$isManyField && !$this->acl->checkLink($entityType, $link, Table::ACTION_EDIT)) {
                throw new Forbidden("No edit access to link '$link'.");
            }

            if ($foreignEntityType !== null && $foreignRel !== null) {
                if (!$this->acl->checkLink($foreignEntityType, $foreignRel, Table::ACTION_READ)) {
                    throw new Forbidden("No read access to foreign link '$foreignEntityType.$foreignRel'.");
                }

                $foreignDefs = $this->entityManager->getDefs()->getEntity($foreignEntityType);
                $foreignFieldType = $foreignDefs->tryGetField($foreignRel)?->getType();
                $isForeignManyField =
                    $foreignFieldType === FieldType::LINK_MULTIPLE ||
                    $foreignFieldType === FieldType::ATTACHMENT_MULTIPLE;

                if ($foreignDefs->hasField($foreignRel)) {
                    if (
                        !$this->acl->checkField($foreignEntityType, $foreignRel, Table::ACTION_READ) ||
                        !$this->acl->checkField($foreignEntityType, $foreignRel, Table::ACTION_EDIT)
                    ) {
                        throw new Forbidden("No field access to foreign link '$foreignEntityType.$foreignRel'.");
                    }
                }

                if (!$isForeignManyField && !$this->acl->checkLink($foreignEntityType, $foreignRel, Table::ACTION_EDIT)) {
                    throw new Forbidden("No edit access to foreign link '$foreignEntityType.$foreignRel'.");
                }
            }

            return;
        }

        // HAS_MANY / HAS_CHILDREN / HAS_ONE: allow entityDefs-only readOnly parent-mirror HAS_CHILDREN links
        // (e.g. Contact/Lead.meetingsChildren, callsChildren) and readOnly linkOne HAS_ONE views (e.g. Contact.portalUser)
        // whose foreign belongsTo/parent link/field is editable, while enforcing standard ACTION_EDIT link ACL elsewhere.
        $isParentMirrorHasChildren =
            $type === RelationType::HAS_CHILDREN &&
            $foreignRel === Field::PARENT;

        if (!$isParentMirrorHasChildren && !$isReadOnlyHasOneLinkOne) {
            if (!$this->acl->checkLink($entityType, $link, Table::ACTION_EDIT)) {
                throw new Forbidden("No edit access to link '$link'.");
            }
        } else {
            $entityAclLink = $this->metadata->get(['entityAcl', $entityType, 'links', $link]);

            if (is_array($entityAclLink)) {
                if (
                    !empty($entityAclLink['forbidden']) ||
                    !empty($entityAclLink['internal']) ||
                    (!$isReadOnlyHasOneLinkOne && !empty($entityAclLink['readOnly']))
                ) {
                    throw new Forbidden("Link '$link' is read-only or forbidden.");
                }

                if (
                    !$this->acl->checkAdmin() &&
                    (!empty($entityAclLink['onlyAdmin']) || !empty($entityAclLink['nonAdminReadOnly']))
                ) {
                    throw new Forbidden("No edit access to link '$link'.");
                }
            }
        }

        if ($foreignEntityType !== null && $foreignRel !== null) {
            if (
                !$this->acl->checkLink($foreignEntityType, $foreignRel, Table::ACTION_READ) ||
                !$this->acl->checkLink($foreignEntityType, $foreignRel, Table::ACTION_EDIT)
            ) {
                throw new Forbidden("No edit access to foreign link '$foreignEntityType.$foreignRel'.");
            }

            $foreignDefs = $this->entityManager->getDefs()->getEntity($foreignEntityType);

            if ($foreignDefs->hasField($foreignRel)) {
                if (!$this->acl->checkField($foreignEntityType, $foreignRel, Table::ACTION_READ)) {
                    throw new Forbidden("No read access to foreign field '$foreignEntityType.$foreignRel'.");
                }

                $this->assertForeignHasManyFieldEditAllowed($foreignEntityType, $foreignRel);
            }
        }
    }

    /**
     * Enforce edit ACL on the foreign belongs-to/parent field of a HAS_MANY / HAS_CHILDREN relation.
     *
     * Permits only the built-in ParentLink-derived entityDefs readOnly fields (Meeting.account,
     * Call.account, Task.account, Email.account, Task.contact) while still blocking disabled fields,
     * entityAcl restrictions, Role fieldTable edit='no', and all other entityDefs readOnly fields
     * (including admin-configured Entity Manager read-only fields and immutable system links).
     *
     * @throws Forbidden
     */
    private function assertForeignHasManyFieldEditAllowed(string $foreignEntityType, string $foreignRel): void
    {
        $isDerivedParentField = in_array(
            $foreignRel,
            self::DERIVED_PARENT_FOREIGN_FIELD_MAP[$foreignEntityType] ?? [],
            true
        );

        $isEntityDefsReadOnly = $isDerivedParentField && (bool) $this->metadata->get(
            ['entityDefs', $foreignEntityType, 'fields', $foreignRel, 'readOnly']
        );

        if (!$isEntityDefsReadOnly) {
            if (!$this->acl->checkField($foreignEntityType, $foreignRel, Table::ACTION_EDIT)) {
                throw new Forbidden("No edit access to foreign field '$foreignEntityType.$foreignRel'.");
            }

            return;
        }

        if ($this->metadata->get(['entityDefs', $foreignEntityType, 'fields', $foreignRel, 'disabled'])) {
            throw new Forbidden("Foreign field '$foreignEntityType.$foreignRel' is disabled.");
        }

        $entityAclField = $this->metadata->get(['entityAcl', $foreignEntityType, 'fields', $foreignRel]);

        if (is_array($entityAclField)) {
            if (!empty($entityAclField['forbidden']) || !empty($entityAclField['readOnly'])) {
                throw new Forbidden("Foreign field '$foreignEntityType.$foreignRel' is read-only or forbidden.");
            }

            if (
                !$this->acl->checkAdmin() &&
                (!empty($entityAclField['onlyAdmin']) || !empty($entityAclField['nonAdminReadOnly']))
            ) {
                throw new Forbidden("No edit access to foreign field '$foreignEntityType.$foreignRel'.");
            }
        }

        $mapData = $this->acl->getMapData();
        $fieldTable = $mapData->fieldTable ?? null;
        $scopeTable = is_object($fieldTable) ? ($fieldTable->$foreignEntityType ?? null) : null;
        $fieldRule = is_object($scopeTable) ? ($scopeTable->$foreignRel ?? null) : null;

        if (is_object($fieldRule) && ($fieldRule->edit ?? null) === Table::LEVEL_NO) {
            throw new Forbidden("No edit access to foreign field '$foreignEntityType.$foreignRel'.");
        }
    }

    /**
     * Enforce disabled, entityAcl, and Role fieldTable edit restrictions for local entityDefs-readOnly
     * linkOne HAS_ONE fields (e.g. Contact.portalUser) whose actual FK lives on the foreign table.
     *
     * @throws Forbidden
     */
    private function assertNotRestrictedByEntityAclOrRole(string $entityType, string $field): void
    {
        if ($this->metadata->get(['entityDefs', $entityType, 'fields', $field, 'disabled'])) {
            throw new Forbidden("Field '$entityType.$field' is disabled.");
        }

        $entityAclField = $this->metadata->get(['entityAcl', $entityType, 'fields', $field]);

        if (is_array($entityAclField)) {
            if (!empty($entityAclField['forbidden']) || !empty($entityAclField['internal'])) {
                throw new Forbidden("Field '$entityType.$field' is forbidden.");
            }

            if (
                !$this->acl->checkAdmin() &&
                (!empty($entityAclField['onlyAdmin']) || !empty($entityAclField['nonAdminReadOnly']))
            ) {
                throw new Forbidden("No edit access to field '$entityType.$field'.");
            }
        }

        $entityAclLink = $this->metadata->get(['entityAcl', $entityType, 'links', $field]);

        if (is_array($entityAclLink)) {
            if (!empty($entityAclLink['forbidden']) || !empty($entityAclLink['internal'])) {
                throw new Forbidden("Link '$entityType.$field' is forbidden.");
            }

            if (
                !$this->acl->checkAdmin() &&
                (!empty($entityAclLink['onlyAdmin']) || !empty($entityAclLink['nonAdminReadOnly']))
            ) {
                throw new Forbidden("No edit access to link '$entityType.$field'.");
            }
        }

        $mapData = $this->acl->getMapData();
        $fieldTable = $mapData->fieldTable ?? null;
        $scopeTable = is_object($fieldTable) ? ($fieldTable->$entityType ?? null) : null;
        $fieldRule = is_object($scopeTable) ? ($scopeTable->$field ?? null) : null;

        if (is_object($fieldRule) && ($fieldRule->edit ?? null) === Table::LEVEL_NO) {
            throw new Forbidden("No edit access to field '$entityType.$field'.");
        }
    }

    /**
     * @throws Conflict
     * @throws Forbidden
     */
    private function assertForeignEntityMergeAllowed(
        Entity $targetEntity,
        string $link,
        string $relationType,
        Entity $relatedEntity,
    ): void {
        $entityType = $targetEntity->getEntityType();

        if ($relatedEntity instanceof Attachment && $relatedEntity->get('isBeingUploaded')) {
            throw new Forbidden("Cannot merge an attachment that is still being uploaded.");
        }

        $foreignCheckDisabled = (bool) $this->metadata->get(
            ['recordDefs', $entityType, 'relationships', $link, 'linkForeignAccessCheckDisabled']
        );

        $hasLinkChecker = (bool) $this->metadata->get(['aclDefs', $entityType, 'linkCheckerClassNameMap', $link]);

        if (!$foreignCheckDisabled) {
            $fieldType = $this->entityManager
                ->getDefs()
                ->getEntity($entityType)
                ->tryGetField($link)
                ?->getType();

            if ($fieldType === FieldType::ATTACHMENT_MULTIPLE) {
                $requiredForeignAction = Table::ACTION_READ;
            } elseif (
                $relationType === RelationType::HAS_MANY ||
                $relationType === RelationType::HAS_CHILDREN ||
                $relationType === RelationType::HAS_ONE
            ) {
                $requiredForeignAction = Table::ACTION_EDIT;
            } elseif ($fieldType === FieldType::LINK_MULTIPLE) {
                $requiredForeignAction = Table::ACTION_READ;
            } else {
                /** @var Table::ACTION_* $requiredForeignAction */
                $requiredForeignAction = $this->metadata->get(
                    ['recordDefs', $entityType, 'relationships', $link, 'linkRequiredForeignAccess']
                ) ?? Table::ACTION_EDIT;
            }

            if (!$this->acl->tryCheck($relatedEntity, $requiredForeignAction) && !$hasLinkChecker) {
                throw new Forbidden("No foreign record access for link '$link'.");
            }
        }

        if ($hasLinkChecker) {
            if (
                !$this->injectableFactory instanceof InjectableFactory ||
                !$this->user instanceof User
            ) {
                throw new Forbidden("Cannot verify link checker for '$entityType.$link'.");
            }

            $checker = $this->injectableFactory
                ->create(LinkCheckerFactory::class)
                ->create($entityType, $link, $this->user, $this->acl);

            if (!$checker->check($this->user, $targetEntity, $relatedEntity)) {
                throw new Forbidden("Link checker denied '$entityType.$link'.");
            }
        }

        if (
            ($relationType === RelationType::HAS_MANY || $relationType === RelationType::HAS_CHILDREN || $relationType === RelationType::HAS_ONE) &&
            $relatedEntity->hasAttribute(Field::IS_LOCKED) &&
            $relatedEntity->get(Field::IS_LOCKED)
        ) {
            throw new Conflict("Related record is locked.");
        }
    }

    /**
     * @param RecordService<Entity> $service
     * @param array<string, list<string>> $mergedAssignmentLinkIds
     * @throws Forbidden
     */
    private function assertMergedAssignmentAllowed(
        RecordService $service,
        Entity $targetEntity,
        Entity $stagedEntity,
        array $mergedAssignmentLinkIds,
    ): void {
        if ($mergedAssignmentLinkIds === []) {
            return;
        }

        $entityDefs = $this->entityManager->getDefs()->getEntity($targetEntity->getEntityType());
        $validationEntity = clone $stagedEntity;
        $hasCheckableLink = false;

        foreach ($mergedAssignmentLinkIds as $link => $addedIds) {
            if (
                !$entityDefs->hasField($link) ||
                $entityDefs->getField($link)->getType() !== FieldType::LINK_MULTIPLE
            ) {
                continue;
            }

            $idsAttr = $link . 'Ids';

            $existingIds = [];
            foreach ($this->entityManager->getRelation($targetEntity, $link)->find() as $existingRelated) {
                $existingIds[] = $existingRelated->getId();
            }

            $stagedIds = $stagedEntity->get($idsAttr);
            $stagedList = is_array($stagedIds) ? array_values(array_filter($stagedIds, 'is_string')) : [];

            $combinedIds = array_values(array_unique(array_merge($existingIds, $stagedList, $addedIds)));

            $validationEntity->setFetched($idsAttr, $existingIds);
            $validationEntity->set($idsAttr, $combinedIds);
            $hasCheckableLink = true;
        }

        if ($hasCheckableLink && !$service->checkAssignment($validationEntity)) {
            throw new Forbidden("Assignment permission failure.");
        }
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

        foreach ($collection as $item) {
            $list[] = $item;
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

        foreach ($collection as $item) {
            $list[] = $item;
        }

        return $list;
    }

    /**
     * @return string[]
     */
    private function getMergeLinkList(string $entityType): array
    {
        $list = [];

        $entityDefs = $this->entityManager->getDefs()->getEntity($entityType);

        $ignoreList = [
            Link::EMAIL_ADDRESSES,
            'phoneNumbers',
        ];

        foreach ($entityDefs->getRelationList() as $relationDefs) {
            $name = $relationDefs->getName();
            $type = $relationDefs->getType();

            if (in_array($name, $ignoreList, true)) {
                continue;
            }

            $notMergeable = $this->metadata
                ->get(['entityDefs', $entityType, 'links', $name, 'notMergeable']);

            if ($notMergeable) {
                continue;
            }

            if (
                $relationDefs->tryGetForeignEntityType() === Attachment::ENTITY_TYPE &&
                $type === RelationType::HAS_CHILDREN &&
                $entityDefs->tryGetField($name)?->getType() !== FieldType::ATTACHMENT_MULTIPLE
            ) {
                continue;
            }

            if ($type === Entity::HAS_ONE) {
                if (!$relationDefs->hasForeignEntityType() || !$relationDefs->hasForeignRelationName()) {
                    continue;
                }

                $foreignEntityType = $relationDefs->getForeignEntityType();
                $foreignRel = $relationDefs->getForeignRelationName();

                if (in_array($foreignRel, self::NON_MERGEABLE_HAS_ONE_FOREIGN_FIELD_MAP[$foreignEntityType] ?? [], true)) {
                    continue;
                }

                $isDerivedParentField = in_array(
                    $foreignRel,
                    self::DERIVED_PARENT_FOREIGN_FIELD_MAP[$foreignEntityType] ?? [],
                    true
                );

                if (
                    !$isDerivedParentField &&
                    $this->metadata->get(['entityDefs', $foreignEntityType, 'fields', $foreignRel, 'readOnly'])
                ) {
                    continue;
                }
            } elseif (
                $type !== Entity::HAS_MANY &&
                $type !== Entity::HAS_CHILDREN &&
                $type !== Entity::MANY_MANY
            ) {
                continue;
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
        $explicitPrimary = isset($data->phoneNumber) && is_string($data->phoneNumber)
            ? trim($data->phoneNumber)
            : '';

        $phoneNumberData = [];
        $seen = [];
        $hasPrimary = false;

        if (isset($data->phoneNumberData) && is_array($data->phoneNumberData)) {
            foreach ($data->phoneNumberData as $rawItem) {
                if (!$rawItem instanceof stdClass || !isset($rawItem->phoneNumber) || !is_string($rawItem->phoneNumber)) {
                    continue;
                }

                $number = trim($rawItem->phoneNumber);
                $key = "\0" . $number;

                if ($number === '' || isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $item = clone $rawItem;
                $item->phoneNumber = $number;

                if ($explicitPrimary !== '') {
                    $isPrimary = $number === $explicitPrimary;
                } else {
                    $isPrimary = !empty($item->primary) && !$hasPrimary;
                }

                $item->primary = $isPrimary;

                if ($isPrimary) {
                    $hasPrimary = true;
                }

                $phoneNumberData[] = $item;
            }
        }

        $deduped = [];

        foreach ($phoneNumberList as $phoneNumber) {
            $number = trim($phoneNumber->getNumber());
            $key = "\0" . $number;

            if ($number === '' || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $deduped[] = $phoneNumber;
        }

        if (
            $phoneNumberData === [] &&
            $deduped === [] &&
            ($explicitPrimary === '' || !property_exists($data, 'phoneNumberData'))
        ) {
            return;
        }

        if ($explicitPrimary !== '' && !$hasPrimary && !isset($seen["\0" . $explicitPrimary])) {
            $existing = $this->findExistingPhoneNumber($explicitPrimary);

            array_unshift($phoneNumberData, (object) [
                'phoneNumber' => $explicitPrimary,
                'primary' => true,
                'optOut' => $existing ? $existing->isOptedOut() : false,
                'invalid' => $existing ? $existing->isInvalid() : false,
                'type' => $existing?->getType(),
            ]);
            $hasPrimary = true;
        }

        foreach ($deduped as $phoneNumber) {
            $o = (object) [];
            $number = trim($phoneNumber->getNumber());

            $o->phoneNumber = $number;
            $isPrimary = !$hasPrimary && ($explicitPrimary === '' || $number === $explicitPrimary);
            $o->primary = $isPrimary;

            if ($isPrimary) {
                $hasPrimary = true;
            }

            $o->optOut = $phoneNumber->isOptedOut();
            $o->invalid = $phoneNumber->isInvalid();
            $o->type = $phoneNumber->getType();

            $phoneNumberData[] = $o;
        }

        if (!$hasPrimary && $phoneNumberData !== []) {
            $phoneNumberData[0]->primary = true;
        }

        $data->phoneNumberData = $phoneNumberData;

        if (
            $phoneNumberData !== [] &&
            property_exists($data, 'phoneNumber') &&
            (!is_string($data->phoneNumber) || trim($data->phoneNumber) === '')
        ) {
            $primaryNumber = $phoneNumberData[0]->phoneNumber;

            foreach ($phoneNumberData as $item) {
                if (!empty($item->primary)) {
                    $primaryNumber = $item->phoneNumber;
                    break;
                }
            }

            $data->phoneNumber = $primaryNumber;
        }
    }

    /**
     * @param EmailAddress[] $emailAddressList
     */
    private function prepareEmailAddressData(array $emailAddressList, stdClass $data): void
    {
        $explicitPrimary = isset($data->emailAddress) && is_string($data->emailAddress)
            ? trim($data->emailAddress)
            : '';
        $explicitPrimaryLower = strtolower($explicitPrimary);

        $emailAddressData = [];
        $seen = [];
        $hasPrimary = false;

        if (isset($data->emailAddressData) && is_array($data->emailAddressData)) {
            foreach ($data->emailAddressData as $rawItem) {
                if (!$rawItem instanceof stdClass || !isset($rawItem->emailAddress) || !is_string($rawItem->emailAddress)) {
                    continue;
                }

                $address = trim($rawItem->emailAddress);
                $key = "\0" . strtolower($address);

                if ($address === '' || isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $item = clone $rawItem;
                $item->emailAddress = $address;

                if ($explicitPrimary !== '') {
                    $isPrimary = strtolower($address) === $explicitPrimaryLower;
                } else {
                    $isPrimary = !empty($item->primary) && !$hasPrimary;
                }

                $item->primary = $isPrimary;

                if ($isPrimary) {
                    $hasPrimary = true;
                }

                $emailAddressData[] = $item;
            }
        }

        $deduped = [];

        foreach ($emailAddressList as $emailAddress) {
            $address = trim($emailAddress->getAddress());
            $key = "\0" . strtolower($address);

            if ($address === '' || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $deduped[] = $emailAddress;
        }

        if (
            $emailAddressData === [] &&
            $deduped === [] &&
            ($explicitPrimary === '' || !property_exists($data, 'emailAddressData'))
        ) {
            return;
        }

        if ($explicitPrimary !== '' && !$hasPrimary && !isset($seen["\0" . $explicitPrimaryLower])) {
            $existing = $this->findExistingEmailAddress($explicitPrimary);

            array_unshift($emailAddressData, (object) [
                'emailAddress' => $explicitPrimary,
                'primary' => true,
                'optOut' => $existing ? $existing->isOptedOut() : false,
                'invalid' => $existing ? $existing->isInvalid() : false,
            ]);
            $hasPrimary = true;
        }

        foreach ($deduped as $emailAddress) {
            $o = (object) [];
            $address = trim($emailAddress->getAddress());

            $o->emailAddress = $address;
            $isPrimary = !$hasPrimary && ($explicitPrimary === '' || strtolower($address) === $explicitPrimaryLower);
            $o->primary = $isPrimary;

            if ($isPrimary) {
                $hasPrimary = true;
            }

            $o->optOut = $emailAddress->isOptedOut();
            $o->invalid = $emailAddress->isInvalid();

            $emailAddressData[] = $o;
        }

        if (!$hasPrimary && $emailAddressData !== []) {
            $emailAddressData[0]->primary = true;
        }

        $data->emailAddressData = $emailAddressData;

        if (
            $emailAddressData !== [] &&
            property_exists($data, 'emailAddress') &&
            (!is_string($data->emailAddress) || trim($data->emailAddress) === '')
        ) {
            $primaryAddress = $emailAddressData[0]->emailAddress;

            foreach ($emailAddressData as $item) {
                if (!empty($item->primary)) {
                    $primaryAddress = $item->emailAddress;
                    break;
                }
            }

            $data->emailAddress = $primaryAddress;
        }
    }

    private function findExistingPhoneNumber(string $number): ?PhoneNumber
    {
        $repository = $this->entityManager->getRepository(PhoneNumber::ENTITY_TYPE);

        if ($repository instanceof PhoneNumberRepository) {
            return $repository->getByNumber($number);
        }

        return null;
    }

    private function findExistingEmailAddress(string $address): ?EmailAddress
    {
        $repository = $this->entityManager->getRepository(EmailAddress::ENTITY_TYPE);

        if ($repository instanceof EmailAddressRepository) {
            return $repository->getByAddress($address);
        }

        return null;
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
                ->getEntity($relationDefs->getForeignEntityType())
                ->getRelation($relationDefs->getForeignRelationName());

            /** ?@var array<string, string> $columnAttributeMap */
            $columnAttributeMap = $foreignRelationDefs->getParam('columnAttributeMap');
        }

        return $columnAttributeMap;
    }
}
