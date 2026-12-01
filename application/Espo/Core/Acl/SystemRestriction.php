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

namespace Espo\Core\Acl;

use Espo\Core\Acl\Exceptions\Restricted;
use Espo\Core\ORM\Defs\AttributeParam;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\Metadata;
use Espo\Entities\AppLogRecord;
use Espo\Entities\ArrayValue;
use Espo\Entities\EmailAddress;
use Espo\Entities\Extension;
use Espo\Entities\ExternalAccount;
use Espo\Entities\Integration;
use Espo\Entities\MassAction;
use Espo\Entities\PasswordChangeRequest;
use Espo\Entities\PhoneNumber;
use Espo\Entities\SystemData;
use Espo\Entities\TwoFactorCode;
use Espo\Entities\User;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use stdClass;

/**
 * @since 10.0.0
 */
class SystemRestriction
{
    /** @var string[] */
    private array $writeForbiddenEntityTypeList = [
        Extension::ENTITY_TYPE,
        AppLogRecord::ENTITY_TYPE,
        PasswordChangeRequest::ENTITY_TYPE,
        TwoFactorCode::ENTITY_TYPE,
        SystemData::ENTITY_TYPE,
        MassAction::ENTITY_TYPE,
        ArrayValue::ENTITY_TYPE,
    ];

    public function __construct(
        private Metadata $metadata,
        private GlobalRestriction $globalRestriction,
        private ?EntityManager $entityManager = null,
    ) {}

    /**
     * @throws Restricted
     */
    public function assertUpdate(Entity $entity): void
    {
        $entityType = $entity->getEntityType();

        if (!$this->checkEntityTypeWrite($entity->getEntityType())) {
            throw new Restricted("Cannot write '$entityType' entity.");
        }

        if ($entity instanceof User) {
            $this->assertUserUpdate($entity);
        }

        if (
            $entityType === EmailAddress::ENTITY_TYPE ||
            $entityType === PhoneNumber::ENTITY_TYPE
        ) {
            $this->assertEmailOrPhoneWrite($entity);
        }

        $this->assertRelationMutations($entity);
    }

    /**
     * @throws Restricted
     */
    public function assertRemoval(Entity $entity): void
    {
        $entityType = $entity->getEntityType();

        if (!$this->checkEntityTypeWrite($entity->getEntityType())) {
            throw new Restricted("Cannot remove '$entityType' entity.");
        }

        if ($entity instanceof User) {
            $this->assertRemovalUser($entity);
        }

        if (
            $entityType === EmailAddress::ENTITY_TYPE ||
            $entityType === PhoneNumber::ENTITY_TYPE
        ) {
            $this->assertEmailOrPhoneWrite($entity);
        }
    }

    /**
     * @param string[] $foreignIdList
     * @throws Restricted
     */
    public function assertRelationOperation(
        Entity $entity,
        string $link,
        array $foreignIdList,
        bool $isRelate = true
    ): void {
        $entityType = $entity->getEntityType();
        $em = $this->entityManager;

        if ($em === null) {
            throw new Restricted("Cannot verify relation operation '$entityType.$link' without entity manager.");
        }

        $ormDefs = $em->getDefs();
        $relationDefs = $ormDefs
            ->tryGetEntity($entityType)
            ?->tryGetRelation($link);

        if ($relationDefs === null) {
            return;
        }

        $foreignEntityType = $relationDefs->tryGetForeignEntityType();

        if ($foreignEntityType !== null && !$this->checkEntityTypeWrite($foreignEntityType)) {
            throw new Restricted("Cannot write '$foreignEntityType'.");
        }

        $cleanForeignIdList = array_values(array_unique(array_filter(
            $foreignIdList,
            static fn (string $id): bool => $id !== ''
        )));

        if ($foreignEntityType !== null && self::requiresForeignEntityInstanceCheck($foreignEntityType)) {
            $this->assertForeignEntitiesWritable($foreignEntityType, $cleanForeignIdList);
        }

        // HAS_ONE relate/unrelate clears any previously linked foreign row matching $foreignKey = $entity->getId()
        // (and unrelate ignores $foreignId altogether in BaseMapper).
        if (
            $relationDefs->isHasOne() &&
            $foreignEntityType !== null &&
            $entity->hasId() &&
            self::requiresForeignEntityInstanceCheck($foreignEntityType)
        ) {
            $foreignKey = $relationDefs->hasForeignKey() ?
                $relationDefs->getForeignKey() :
                (
                    $relationDefs->hasForeignRelationName() ?
                        $relationDefs->getForeignRelationName() . 'Id' :
                        lcfirst($entityType) . 'Id'
                );

            $existingQuery = $em
                ->getQueryBuilder()
                ->select([Attribute::ID])
                ->from($foreignEntityType)
                ->where([$foreignKey => $entity->getId()])
                ->withDeleted()
                ->build();

            $existingRows = $em
                ->getRDBRepository($foreignEntityType)
                ->clone($existingQuery)
                ->find();

            $existingIds = [];

            foreach ($existingRows as $row) {
                $existingIds[] = $row->getId();
            }

            $this->assertForeignEntitiesWritable($foreignEntityType, $existingIds);
        }

        // BELONGS_TO whose inverse relation is HAS_ONE clears sibling rows in $entityType with the same key.
        if (
            $isRelate &&
            $relationDefs->isBelongsTo() &&
            $foreignEntityType !== null &&
            $relationDefs->hasForeignRelationName() &&
            $cleanForeignIdList !== [] &&
            self::requiresForeignEntityInstanceCheck($entityType)
        ) {
            $foreignType = $ormDefs
                ->tryGetEntity($foreignEntityType)
                ?->tryGetRelation($relationDefs->getForeignRelationName())
                ?->getType();

            if ($foreignType === Entity::HAS_ONE) {
                $key = $relationDefs->hasKey() ? $relationDefs->getKey() : $link . 'Id';
                $where = [$key => $cleanForeignIdList];

                if ($entity->hasId()) {
                    $where[Attribute::ID . '!='] = $entity->getId();
                }

                $siblingQuery = $em
                    ->getQueryBuilder()
                    ->select([Attribute::ID])
                    ->from($entityType)
                    ->where($where)
                    ->withDeleted()
                    ->build();

                $siblingRows = $em
                    ->getRDBRepository($entityType)
                    ->clone($siblingQuery)
                    ->find();

                $siblingIds = [];

                foreach ($siblingRows as $row) {
                    $siblingIds[] = $row->getId();
                }

                $this->assertForeignEntitiesWritable($entityType, $siblingIds);
            }
        }
    }

    /**
     * @throws Restricted
     */
    private function assertEmailOrPhoneWrite(Entity $entity): void
    {
        $entityType = $entity->getEntityType();
        $em = $this->entityManager;

        if ($em === null) {
            throw new Restricted("Cannot write '$entityType' entity without entity manager verification.");
        }

        $candidateIds = [];

        if ($entity->hasId()) {
            $id = $entity->getId();

            if ($id !== '') {
                $candidateIds[] = $id;
            }
        }

        if ($entityType === EmailAddress::ENTITY_TYPE) {
            $rawStrings = [];

            foreach ([$entity->get('lower'), $entity->get('name')] as $rawVal) {
                $strVal = is_scalar($rawVal) ? (string) $rawVal : null;

                if ($strVal !== null && $strVal !== '') {
                    $rawStrings[] = $strVal;
                }
            }

            $candidateIds = array_merge(
                $candidateIds,
                $this->findEmailAddressIdsByStrings($em, $rawStrings)
            );
        } else {
            $rawNames = [];
            $rawName = $entity->get('name');
            $strName = is_scalar($rawName) ? (string) $rawName : null;

            if ($strName !== null && $strName !== '') {
                $rawNames[] = $strName;
            }

            $extraNumerics = [];
            $rawNumeric = $entity->get('numeric');
            $strNumeric = is_scalar($rawNumeric) ? (string) $rawNumeric : null;

            if ($strNumeric !== null && $strNumeric !== '') {
                $extraNumerics[] = $strNumeric;
            }

            $candidateIds = array_merge(
                $candidateIds,
                $this->findPhoneNumberIdsByStrings($em, $rawNames, $extraNumerics)
            );
        }

        $this->assertEmailOrPhoneIdsWritable($entityType, $candidateIds);
    }

    /**
     * @param string[] $rawStrings
     * @return string[]
     */
    private function findEmailAddressIdsByStrings(EntityManager $em, array $rawStrings): array
    {
        $lowerCandidates = [];

        foreach ($rawStrings as $rawVal) {
            if ($rawVal === '') {
                continue;
            }

            $lowerRaw = strtolower($rawVal);
            $lowerTrimmed = strtolower(trim($rawVal));

            if ($lowerRaw !== '') {
                $lowerCandidates[] = $lowerRaw;
            }

            if ($lowerTrimmed !== '') {
                $lowerCandidates[] = $lowerTrimmed;
            }
        }

        $lowerCandidates = array_values(array_unique($lowerCandidates));

        if ($lowerCandidates === []) {
            return [];
        }

        $query = $em
            ->getQueryBuilder()
            ->select([Attribute::ID])
            ->from(EmailAddress::ENTITY_TYPE)
            ->where(['lower' => $lowerCandidates])
            ->withDeleted()
            ->build();

        $rows = $em
            ->getRDBRepository(EmailAddress::ENTITY_TYPE)
            ->clone($query)
            ->find();

        $ids = [];

        foreach ($rows as $row) {
            $ids[] = $row->getId();
        }

        return $ids;
    }

    /**
     * @param string[] $rawNames
     * @param string[] $extraNumerics
     * @return string[]
     */
    private function findPhoneNumberIdsByStrings(
        EntityManager $em,
        array $rawNames,
        array $extraNumerics = []
    ): array {
        $nameCandidates = [];
        $numericCandidates = [];

        foreach ($rawNames as $rawName) {
            if ($rawName === '') {
                continue;
            }

            $nameCandidates[] = $rawName;
            $trimmedName = trim($rawName);

            if ($trimmedName !== '') {
                $nameCandidates[] = $trimmedName;
            }

            // Match Repositories\PhoneNumber::beforeSave() which tests str_starts_with() on the UNTRIMMED name.
            if (!str_starts_with($rawName, 'ERASED:')) {
                $digits = preg_replace('/[^0-9]/', '', $rawName);

                if (is_string($digits) && $digits !== '') {
                    $numericCandidates[] = $digits;
                }
            }
        }

        foreach ($extraNumerics as $rawNumeric) {
            if ($rawNumeric === '') {
                continue;
            }

            if (!str_starts_with($rawNumeric, 'ERASED:')) {
                $numericCandidates[] = $rawNumeric;
                $digits = preg_replace('/[^0-9]/', '', $rawNumeric);

                if (is_string($digits) && $digits !== '') {
                    $numericCandidates[] = $digits;
                }
            }
        }

        $nameCandidates = array_values(array_unique($nameCandidates));
        $numericCandidates = array_values(array_unique($numericCandidates));

        $orClause = [];

        if ($nameCandidates !== []) {
            $orClause[] = ['name' => $nameCandidates];
        }

        if ($numericCandidates !== []) {
            $orClause[] = ['numeric' => $numericCandidates];
        }

        if ($orClause === []) {
            return [];
        }

        $query = $em
            ->getQueryBuilder()
            ->select([Attribute::ID])
            ->from(PhoneNumber::ENTITY_TYPE)
            ->where(['OR' => $orClause])
            ->withDeleted()
            ->build();

        $rows = $em
            ->getRDBRepository(PhoneNumber::ENTITY_TYPE)
            ->clone($query)
            ->find();

        $ids = [];

        foreach ($rows as $row) {
            $ids[] = $row->getId();
        }

        return $ids;
    }

    /**
     * @param string[] $candidateIds
     * @throws Restricted
     */
    private function assertEmailOrPhoneIdsWritable(string $entityType, array $candidateIds): void
    {
        $candidateIds = array_values(array_unique(array_filter(
            $candidateIds,
            static fn (string $id): bool => $id !== ''
        )));

        if ($candidateIds === []) {
            return;
        }

        if ($this->entityManager === null) {
            throw new Restricted("Cannot write '$entityType' entity without entity manager verification.");
        }

        $relationEntityType = $entityType === EmailAddress::ENTITY_TYPE ?
            'EntityEmailAddress' :
            'EntityPhoneNumber';
        $foreignKey = $entityType === EmailAddress::ENTITY_TYPE ?
            'emailAddressId' :
            'phoneNumberId';

        $links = $this->entityManager
            ->getRDBRepository($relationEntityType)
            ->select(['entityId'])
            ->where([
                $foreignKey => $candidateIds,
                'entityType' => User::ENTITY_TYPE,
                Attribute::DELETED => false,
            ])
            ->find();

        $userIdList = [];

        foreach ($links as $linkRow) {
            $uid = $linkRow->get('entityId');

            if (is_string($uid) && $uid !== '') {
                $userIdList[] = $uid;
            }
        }

        if ($userIdList === []) {
            return;
        }

        $userQuery = $this->entityManager
            ->getQueryBuilder()
            ->select([Attribute::ID, User::ATTR_TYPE])
            ->from(User::ENTITY_TYPE)
            ->where([
                Attribute::ID => array_values(array_unique($userIdList)),
            ])
            ->withDeleted()
            ->build();

        $linkedUsers = $this->entityManager
            ->getRDBRepositoryByClass(User::class)
            ->clone($userQuery)
            ->find();

        foreach ($linkedUsers as $linkedUser) {
            if (self::isRestrictedUserType($linkedUser->getType())) {
                throw new Restricted(
                    "Cannot modify '$entityType' linked to a super-admin or system user."
                );
            }
        }
    }

    /**
     * @throws Restricted
     */
    private function assertRelationMutations(Entity $entity): void
    {
        $entityType = $entity->getEntityType();

        if ($this->entityManager === null) {
            foreach ($entity->getRelationList() as $name) {
                $type = $entity->getRelationType($name);

                if (
                    in_array($type, [Entity::HAS_MANY, Entity::MANY_MANY, Entity::HAS_CHILDREN], true) &&
                    ($entity->isAttributeChanged($name . 'Ids') || $entity->isAttributeChanged($name . 'Columns'))
                ) {
                    throw new Restricted(
                        "Cannot verify relation mutation '$entityType.$name' without entity manager."
                    );
                }

                if (
                    $type === Entity::HAS_ONE &&
                    $entity->isAttributeChanged($name . 'Id')
                ) {
                    throw new Restricted(
                        "Cannot verify HAS_ONE relation mutation '$entityType.$name' without entity manager."
                    );
                }
            }

            foreach ([
                'emailAddress',
                'emailAddressData',
                'emailAddressIsOptedOut',
                'emailAddressIsInvalid',
                'phoneNumber',
                'phoneNumberData',
                'phoneNumberIsOptedOut',
                'phoneNumberIsInvalid',
            ] as $contactAttr) {
                if ($entity->hasAttribute($contactAttr) && $entity->isAttributeChanged($contactAttr)) {
                    throw new Restricted(
                        "Cannot verify '$entityType.$contactAttr' mutation without entity manager."
                    );
                }
            }

            return;
        }

        $ormDefs = $this->entityManager->getDefs();

        if (!$ormDefs->hasEntity($entityType)) {
            return;
        }

        $entityDefs = $ormDefs->getEntity($entityType);

        foreach ($entityDefs->getRelationNameList() as $name) {
            $relationDefs = $entityDefs->getRelation($name);
            $relationType = $relationDefs->getType();

            if (in_array($relationType, [Entity::HAS_MANY, Entity::MANY_MANY, Entity::HAS_CHILDREN], true)) {
                $this->assertManyRelationMutation($entity, $entityDefs, $relationDefs, $name);

                continue;
            }

            if ($relationType === Entity::HAS_ONE) {
                $this->assertHasOneRelationMutation($entity, $entityDefs, $relationDefs, $name);

                continue;
            }

            if ($relationType === Entity::BELONGS_TO) {
                $this->assertBelongsToHasOneRelationMutation($entity, $entityDefs, $relationDefs, $name);
            }
        }

        $this->assertEmailAndPhoneFieldMutations($entity, $entityDefs);
    }

    /**
     * @throws Restricted
     */
    private function assertEmailAndPhoneFieldMutations(Entity $entity, EntityDefs $entityDefs): void
    {
        $em = $this->entityManager;

        if ($em === null) {
            return;
        }

        $entityType = $entity->getEntityType();

        if (
            $entityDefs->hasField('emailAddress') &&
            $entityDefs->getField('emailAddress')->getType() === FieldType::EMAIL
        ) {
            $rawEmailData = $entity->has('emailAddressData') ? $entity->get('emailAddressData') : null;
            $dataChanged = is_array($rawEmailData) && $entity->isAttributeChanged('emailAddressData');
            $primaryChanged = $entity->isAttributeChanged('emailAddress');
            $optOutChanged = $entity->isAttributeChanged('emailAddressIsOptedOut');
            $invalidChanged = $entity->isAttributeChanged('emailAddressIsInvalid');
            $flagsChanged = $optOutChanged || $invalidChanged;

            if ($dataChanged || $primaryChanged || $flagsChanged) {
                $mutatedStrings = [];
                $mutatedIds = [];

                if ($dataChanged) {
                    /** @var array<int|string, array{raw: string, optOut: bool, invalid: bool, primary: bool}> $newMap */
                    $newMap = [];
                    /** @var string[] $keyList */
                    $keyList = [];

                    foreach ($rawEmailData as $row) {
                        $rawVal = null;
                        $optOut = false;
                        $invalid = false;
                        $primary = false;

                        if ($row instanceof stdClass) {
                            $rawVal = $row->emailAddress ?? null;
                            $optOut = !empty($row->optOut);
                            $invalid = !empty($row->invalid);
                            $primary = !empty($row->primary);
                        } else if (is_array($row)) {
                            $rawVal = $row['emailAddress'] ?? null;
                            $optOut = !empty($row['optOut']);
                            $invalid = !empty($row['invalid']);
                            $primary = !empty($row['primary']);
                        }

                        $rawAddr = is_scalar($rawVal) ? (string) $rawVal : null;

                        if ($rawAddr === null) {
                            continue;
                        }

                        $trimmedAddr = trim($rawAddr);

                        if ($trimmedAddr === '' || $trimmedAddr === '0') {
                            continue;
                        }

                        $key = strtolower($trimmedAddr);
                        $newMap[$key] = [
                            'raw' => $rawAddr,
                            'optOut' => $optOut,
                            'invalid' => $invalid,
                            'primary' => $primary,
                        ];
                        $keyList[] = $key;
                    }

                    // Mirror EmailAddress\Saver::storeData() $noPrimary auto-promotion & $keyList last-primary-wins.
                    if ($newMap !== []) {
                        $lastPrimaryKey = null;

                        foreach ($keyList as $k) {
                            if ($newMap[$k]['primary']) {
                                $lastPrimaryKey = $k;
                            }
                        }

                        if ($lastPrimaryKey === null) {
                            $lastPrimaryKey = $keyList[0];
                        }

                        foreach ($newMap as $k => $_item) {
                            $newMap[$k]['primary'] = ((string) $k === $lastPrimaryKey);
                        }
                    }

                    // Mirror EmailAddress\Saver::storeData() *IsOptedOut/*IsInvalid overrides without masking *Data mutations.
                    $namedEmailVal = $entity->get('emailAddress');
                    $namedEmailKey = is_scalar($namedEmailVal) ? strtolower(trim((string) $namedEmailVal)) : '';
                    $optOutOverrideVal = $optOutChanged ? (bool) $entity->get('emailAddressIsOptedOut') : null;
                    $invalidOverrideVal = $invalidChanged ? (bool) $entity->get('emailAddressIsInvalid') : null;

                    /** @var array<int|string, array{id: string, name: string, optOut: bool, invalid: bool, primary: bool}> $existingMap */
                    $existingMap = [];

                    if (!$entity->isNew() && $entity->hasId()) {
                        $existingRows = $em
                            ->getRDBRepository(EmailAddress::ENTITY_TYPE)
                            ->select([Attribute::ID, 'name', 'lower', 'optOut', 'invalid', ['ee.primary', 'primary']])
                            ->join(
                                'EntityEmailAddress',
                                'ee',
                                ['ee.emailAddressId:' => Attribute::ID]
                            )
                            ->where([
                                'ee.entityId' => $entity->getId(),
                                'ee.entityType' => $entityType,
                                'ee.deleted' => false,
                            ])
                            ->find();

                        foreach ($existingRows as $existingRow) {
                            $lower = (string) $existingRow->get('lower');
                            $existingMap[$lower] = [
                                'id' => $existingRow->getId(),
                                'name' => (string) $existingRow->get('name'),
                                'optOut' => (bool) $existingRow->get('optOut'),
                                'invalid' => (bool) $existingRow->get('invalid'),
                                'primary' => (bool) $existingRow->get('primary'),
                            ];
                        }
                    }

                    foreach ($newMap as $key => $item) {
                        if (!array_key_exists($key, $existingMap)) {
                            $mutatedStrings[] = $item['raw'];

                            continue;
                        }

                        $prev = $existingMap[$key];
                        $overrideApplies = $flagsChanged && (
                            $item['primary'] ||
                            ($namedEmailKey !== '' && (string) $key === $namedEmailKey)
                        );
                        $optOutDiffers = $prev['optOut'] !== $item['optOut'] ||
                            ($overrideApplies && $optOutOverrideVal !== null && $prev['optOut'] !== $optOutOverrideVal);
                        $invalidDiffers = $prev['invalid'] !== $item['invalid'] ||
                            ($overrideApplies && $invalidOverrideVal !== null && $prev['invalid'] !== $invalidOverrideVal);

                        if (
                            $optOutDiffers ||
                            $invalidDiffers ||
                            $prev['primary'] !== $item['primary'] ||
                            $prev['name'] !== trim($item['raw'])
                        ) {
                            $mutatedIds[] = $prev['id'];
                            $mutatedStrings[] = $item['raw'];
                        }
                    }

                    foreach ($existingMap as $key => $prev) {
                        if (!array_key_exists($key, $newMap)) {
                            $mutatedIds[] = $prev['id'];
                        }
                    }
                } else {
                    $newAddrVal = $entity->get('emailAddress');
                    $newAddr = is_scalar($newAddrVal) ? (string) $newAddrVal : null;

                    if ($newAddr !== null && $newAddr !== '') {
                        $mutatedStrings[] = $newAddr;
                    }

                    if ($entity->hasFetched('emailAddress')) {
                        $fetchedAddrVal = $entity->getFetched('emailAddress');
                        $fetchedAddr = is_scalar($fetchedAddrVal) ? (string) $fetchedAddrVal : null;

                        if ($fetchedAddr !== null && $fetchedAddr !== '') {
                            $mutatedStrings[] = $fetchedAddr;
                        }
                    }

                    if (!$entity->isNew() && $entity->hasId()) {
                        $isClearingPrimary = $primaryChanged && (
                            $newAddr === null ||
                            trim($newAddr) === '' ||
                            trim($newAddr) === '0'
                        );
                        $linkWhere = [
                            'entityType' => $entityType,
                            'entityId' => $entity->getId(),
                            Attribute::DELETED => false,
                        ];

                        if (!$isClearingPrimary) {
                            $linkWhere['primary'] = true;
                        }

                        $primaryLinks = $em
                            ->getRDBRepository('EntityEmailAddress')
                            ->select(['emailAddressId'])
                            ->where($linkWhere)
                            ->find();

                        foreach ($primaryLinks as $pLink) {
                            $eaId = $pLink->get('emailAddressId');

                            if (is_string($eaId) && $eaId !== '') {
                                $mutatedIds[] = $eaId;
                            }
                        }
                    }
                }

                $allEmailIds = array_merge(
                    $mutatedIds,
                    $this->findEmailAddressIdsByStrings($em, $mutatedStrings)
                );

                $this->assertEmailOrPhoneIdsWritable(EmailAddress::ENTITY_TYPE, $allEmailIds);
            }
        }

        if (
            $entityDefs->hasField('phoneNumber') &&
            $entityDefs->getField('phoneNumber')->getType() === FieldType::PHONE
        ) {
            $rawPhoneData = $entity->has('phoneNumberData') ? $entity->get('phoneNumberData') : null;
            $dataChanged = is_array($rawPhoneData) && $entity->isAttributeChanged('phoneNumberData');
            $primaryChanged = $entity->isAttributeChanged('phoneNumber');
            $optOutChanged = $entity->isAttributeChanged('phoneNumberIsOptedOut');
            $invalidChanged = $entity->isAttributeChanged('phoneNumberIsInvalid');
            $flagsChanged = $optOutChanged || $invalidChanged;

            if ($dataChanged || $primaryChanged || $flagsChanged) {
                $mutatedStrings = [];
                $mutatedIds = [];

                if ($dataChanged) {
                    $rawDefaultType = $this->metadata->get(['entityDefs', $entityType, 'fields', 'phoneNumber', 'defaultType']);
                    $defaultType = $rawDefaultType === null ?
                        null :
                        (is_scalar($rawDefaultType) ? (string) $rawDefaultType : null);

                    /** @var array<int|string, array{raw: string, type: ?string, typeInvalid: bool, optOut: bool, invalid: bool, primary: bool}> $newMap */
                    $newMap = [];
                    /** @var string[] $keyList */
                    $keyList = [];

                    foreach ($rawPhoneData as $row) {
                        $rawVal = null;
                        $rawType = null;
                        $optOut = false;
                        $invalid = false;
                        $primary = false;

                        if ($row instanceof stdClass) {
                            $rawVal = $row->phoneNumber ?? null;
                            $rawType = $row->type ?? null;
                            $optOut = !empty($row->optOut);
                            $invalid = !empty($row->invalid);
                            $primary = !empty($row->primary);
                        } else if (is_array($row)) {
                            $rawVal = $row['phoneNumber'] ?? null;
                            $rawType = $row['type'] ?? null;
                            $optOut = !empty($row['optOut']);
                            $invalid = !empty($row['invalid']);
                            $primary = !empty($row['primary']);
                        }

                        $rawNum = is_scalar($rawVal) ? (string) $rawVal : null;

                        if ($rawNum === null) {
                            continue;
                        }

                        $trimmedNum = trim($rawNum);

                        if ($trimmedNum === '' || $trimmedNum === '0') {
                            continue;
                        }

                        $typeInvalid = false;

                        if ($rawType === null) {
                            $effectiveType = $defaultType;
                        } else if (is_scalar($rawType)) {
                            $effectiveType = (string) $rawType;
                        } else {
                            $effectiveType = null;
                            $typeInvalid = true;
                        }

                        $key = $trimmedNum;
                        $newMap[$key] = [
                            'raw' => $rawNum,
                            'type' => $effectiveType,
                            'typeInvalid' => $typeInvalid,
                            'optOut' => $optOut,
                            'invalid' => $invalid,
                            'primary' => $primary,
                        ];
                        $keyList[] = $key;
                    }

                    // Mirror PhoneNumber\Saver::storeData() $noPrimary auto-promotion & $keyList last-primary-wins.
                    if ($newMap !== []) {
                        $lastPrimaryKey = null;

                        foreach ($keyList as $k) {
                            if ($newMap[$k]['primary']) {
                                $lastPrimaryKey = $k;
                            }
                        }

                        if ($lastPrimaryKey === null) {
                            $lastPrimaryKey = $keyList[0];
                        }

                        foreach ($newMap as $k => $_item) {
                            $newMap[$k]['primary'] = ((string) $k === $lastPrimaryKey);
                        }
                    }

                    // Mirror PhoneNumber\Saver::storeData() *IsOptedOut/*IsInvalid overrides without masking *Data mutations.
                    $namedPhoneVal = $entity->get('phoneNumber');
                    $namedPhoneKey = is_scalar($namedPhoneVal) ? trim((string) $namedPhoneVal) : '';
                    $optOutOverrideVal = $optOutChanged ? (bool) $entity->get('phoneNumberIsOptedOut') : null;
                    $invalidOverrideVal = $invalidChanged ? (bool) $entity->get('phoneNumberIsInvalid') : null;

                    /** @var array<int|string, array{id: string, type: ?string, optOut: bool, invalid: bool, primary: bool}> $existingMap */
                    $existingMap = [];

                    if (!$entity->isNew() && $entity->hasId()) {
                        $existingRows = $em
                            ->getRDBRepository(PhoneNumber::ENTITY_TYPE)
                            ->select([Attribute::ID, 'name', 'type', 'optOut', 'invalid', ['en.primary', 'primary']])
                            ->join(
                                'EntityPhoneNumber',
                                'en',
                                ['en.phoneNumberId:' => Attribute::ID]
                            )
                            ->where([
                                'en.entityId' => $entity->getId(),
                                'en.entityType' => $entityType,
                                'en.deleted' => false,
                            ])
                            ->find();

                        foreach ($existingRows as $existingRow) {
                            $name = (string) $existingRow->get('name');
                            $existingType = $existingRow->get('type');
                            $existingMap[$name] = [
                                'id' => $existingRow->getId(),
                                'type' => is_string($existingType) ? $existingType : null,
                                'optOut' => (bool) $existingRow->get('optOut'),
                                'invalid' => (bool) $existingRow->get('invalid'),
                                'primary' => (bool) $existingRow->get('primary'),
                            ];
                        }
                    }

                    foreach ($newMap as $key => $item) {
                        if (!array_key_exists($key, $existingMap)) {
                            $mutatedStrings[] = $item['raw'];

                            continue;
                        }

                        $prev = $existingMap[$key];
                        $overrideApplies = $flagsChanged && (
                            $item['primary'] ||
                            ($namedPhoneKey !== '' && (string) $key === $namedPhoneKey)
                        );
                        $optOutDiffers = $prev['optOut'] !== $item['optOut'] ||
                            ($overrideApplies && $optOutOverrideVal !== null && $prev['optOut'] !== $optOutOverrideVal);
                        $invalidDiffers = $prev['invalid'] !== $item['invalid'] ||
                            ($overrideApplies && $invalidOverrideVal !== null && $prev['invalid'] !== $invalidOverrideVal);

                        if (
                            $optOutDiffers ||
                            $invalidDiffers ||
                            $prev['primary'] !== $item['primary'] ||
                            $item['typeInvalid'] ||
                            $prev['type'] !== $item['type']
                        ) {
                            $mutatedIds[] = $prev['id'];
                            $mutatedStrings[] = $item['raw'];
                        }
                    }

                    foreach ($existingMap as $key => $prev) {
                        if (!array_key_exists($key, $newMap)) {
                            $mutatedIds[] = $prev['id'];
                        }
                    }
                } else {
                    $newNumVal = $entity->get('phoneNumber');
                    $newNum = is_scalar($newNumVal) ? (string) $newNumVal : null;

                    if ($newNum !== null && $newNum !== '') {
                        $mutatedStrings[] = $newNum;
                    }

                    if ($entity->hasFetched('phoneNumber')) {
                        $fetchedNumVal = $entity->getFetched('phoneNumber');
                        $fetchedNum = is_scalar($fetchedNumVal) ? (string) $fetchedNumVal : null;

                        if ($fetchedNum !== null && $fetchedNum !== '') {
                            $mutatedStrings[] = $fetchedNum;
                        }
                    }

                    if (!$entity->isNew() && $entity->hasId()) {
                        $isClearingPrimary = $primaryChanged && (
                            $newNum === null ||
                            trim($newNum) === '' ||
                            trim($newNum) === '0'
                        );
                        $linkWhere = [
                            'entityType' => $entityType,
                            'entityId' => $entity->getId(),
                            Attribute::DELETED => false,
                        ];

                        if (!$isClearingPrimary) {
                            $linkWhere['primary'] = true;
                        }

                        $primaryLinks = $em
                            ->getRDBRepository('EntityPhoneNumber')
                            ->select(['phoneNumberId'])
                            ->where($linkWhere)
                            ->find();

                        foreach ($primaryLinks as $pLink) {
                            $pnId = $pLink->get('phoneNumberId');

                            if (is_string($pnId) && $pnId !== '') {
                                $mutatedIds[] = $pnId;
                            }
                        }
                    }
                }

                $allPhoneIds = array_merge(
                    $mutatedIds,
                    $this->findPhoneNumberIdsByStrings($em, $mutatedStrings)
                );

                $this->assertEmailOrPhoneIdsWritable(PhoneNumber::ENTITY_TYPE, $allPhoneIds);
            }
        }
    }

    /**
     * @throws Restricted
     */
    private function assertManyRelationMutation(
        Entity $entity,
        EntityDefs $entityDefs,
        RelationDefs $relationDefs,
        string $name
    ): void {
        $idsAttribute = $name . 'Ids';
        $columnsAttribute = $name . 'Columns';

        if (!$entityDefs->hasAttribute($idsAttribute)) {
            return;
        }

        $attributeDefs = $entityDefs->getAttribute($idsAttribute);

        if (
            !$attributeDefs->getParam(AttributeParam::IS_LINK_MULTIPLE_ID_LIST) &&
            !$attributeDefs->getParam(AttributeParam::IS_LINK_STUB)
        ) {
            return;
        }

        if ($entityDefs->hasField($name) && $entityDefs->getField($name)->getParam('noSave')) {
            return;
        }

        if (!$entity->has($idsAttribute) && !$entity->has($columnsAttribute)) {
            return;
        }

        if (!$entity->isAttributeChanged($idsAttribute) && !$entity->isAttributeChanged($columnsAttribute)) {
            return;
        }

        $entityType = $entity->getEntityType();

        if (!$this->checkLinkWrite($entityType, $name)) {
            throw new Restricted("Cannot write restricted link '$entityType.$name'.");
        }

        $foreignEntityType = $relationDefs->tryGetForeignEntityType();

        if ($foreignEntityType !== null && !$this->checkEntityTypeWrite($foreignEntityType)) {
            throw new Restricted(
                "Cannot mutate relation '$entityType.$name' targeting restricted entity '$foreignEntityType'."
            );
        }

        if ($foreignEntityType === null || !self::requiresForeignEntityInstanceCheck($foreignEntityType)) {
            return;
        }

        $em = $this->entityManager;

        if ($em === null) {
            throw new Restricted("Cannot verify relation '$entityType.$name' without entity manager.");
        }

        $skipRemove = $entity->isNew();
        $specifiedIdList = null;

        if ($entity->has($idsAttribute)) {
            $rawIds = $entity->get($idsAttribute);

            if (!is_array($rawIds)) {
                return;
            }

            $specifiedIdList = [];

            foreach ($rawIds as $rawId) {
                if (is_string($rawId) && $rawId !== '') {
                    $specifiedIdList[] = $rawId;
                }
            }
        } else if ($entity->has($columnsAttribute)) {
            $skipRemove = true;
            $rawColumns = $entity->get($columnsAttribute);

            if ($rawColumns === null) {
                $specifiedIdList = [];
            } else if ($rawColumns instanceof stdClass) {
                $specifiedIdList = array_map(
                    static fn ($id): string => (string) $id,
                    array_keys(get_object_vars($rawColumns))
                );
            } else {
                return;
            }
        } else {
            return;
        }

        $existingIdList = [];
        /** @var array<string, array<string, mixed>> $existingColumnsMap */
        $existingColumnsMap = [];

        $columns = null;

        if ($entityDefs->hasField($name)) {
            $rawColsDef = $entityDefs->getField($name)->getParam('columns');

            if (is_array($rawColsDef)) {
                $additionalColumns = $relationDefs->getParam(RelationParam::ADDITIONAL_COLUMNS) ?? [];

                if (is_array($additionalColumns)) {
                    $columns = [];

                    foreach ($rawColsDef as $colName => $colField) {
                        if (array_key_exists($colName, $additionalColumns) && is_string($colField)) {
                            $columns[(string) $colName] = $colField;
                        }
                    }
                }
            }
        }

        if (!$entity->isNew() && $entity->hasId()) {
            $foreignList = $em
                ->getRDBRepository($entityType)
                ->getRelation($entity, $name)
                ->find();

            foreach ($foreignList as $foreignEntity) {
                $fid = $foreignEntity->getId();
                $existingIdList[] = $fid;

                if ($columns !== null && $columns !== []) {
                    $colValues = [];

                    foreach ($columns as $colName => $colField) {
                        $colValues[$colName] = $foreignEntity->get($colField);
                    }

                    $existingColumnsMap[$fid] = $colValues;
                }
            }
        }

        $toCreate = array_values(array_diff($specifiedIdList, $existingIdList));
        $toRemove = $skipRemove ? [] : array_values(array_diff($existingIdList, $specifiedIdList));
        $toUpdate = [];

        if ($entity->has($columnsAttribute) && $entity->isAttributeChanged($columnsAttribute)) {
            $rawColumnData = $entity->get($columnsAttribute);

            if ($rawColumnData instanceof stdClass) {
                foreach (get_object_vars($rawColumnData) as $colId => $colObj) {
                    $colIdStr = (string) $colId;

                    if (!$colObj instanceof stdClass) {
                        continue;
                    }

                    if (!in_array($colIdStr, $existingIdList, true)) {
                        $toUpdate[] = $colIdStr;

                        continue;
                    }

                    if ($columns === null || $columns === []) {
                        $toUpdate[] = $colIdStr;

                        continue;
                    }

                    foreach ($columns as $colName => $colField) {
                        if (
                            property_exists($colObj, $colName) &&
                            (
                                !array_key_exists($colIdStr, $existingColumnsMap) ||
                                !array_key_exists($colName, $existingColumnsMap[$colIdStr]) ||
                                $colObj->$colName !== $existingColumnsMap[$colIdStr][$colName]
                            )
                        ) {
                            $toUpdate[] = $colIdStr;

                            break;
                        }
                    }
                }
            }
        }

        $mutatedIdList = array_values(array_unique(array_merge($toCreate, $toRemove, $toUpdate)));

        $this->assertForeignEntitiesWritable($foreignEntityType, $mutatedIdList);
    }

    /**
     * @throws Restricted
     */
    private function assertHasOneRelationMutation(
        Entity $entity,
        EntityDefs $entityDefs,
        RelationDefs $relationDefs,
        string $name
    ): void {
        if (!$relationDefs->hasForeignEntityType() || !$relationDefs->hasForeignKey()) {
            return;
        }

        $idAttribute = $name . 'Id';

        if (!$entityDefs->hasAttribute($idAttribute)) {
            return;
        }

        if ($entityDefs->hasField($name) && $entityDefs->getField($name)->getParam('noSave')) {
            return;
        }

        if (!$entity->has($idAttribute) || !$entity->isAttributeChanged($idAttribute)) {
            return;
        }

        $entityType = $entity->getEntityType();

        if (!$this->checkLinkWrite($entityType, $name)) {
            throw new Restricted("Cannot write restricted link '$entityType.$name'.");
        }

        $foreignEntityType = $relationDefs->getForeignEntityType();

        if (!$this->checkEntityTypeWrite($foreignEntityType)) {
            throw new Restricted(
                "Cannot mutate HAS_ONE relation '$entityType.$name' targeting restricted entity '$foreignEntityType'."
            );
        }

        if (!self::requiresForeignEntityInstanceCheck($foreignEntityType)) {
            return;
        }

        $candidateIds = [];

        $newId = $entity->get($idAttribute);

        if (is_string($newId) && $newId !== '') {
            $candidateIds[] = $newId;
        }

        if ($entity->hasFetched($idAttribute)) {
            $fetchedId = $entity->getFetched($idAttribute);

            if (is_string($fetchedId) && $fetchedId !== '') {
                $candidateIds[] = $fetchedId;
            }
        }

        if (!$entity->isNew() && $entity->hasId() && $this->entityManager !== null) {
            $prevQuery = $this->entityManager
                ->getQueryBuilder()
                ->select([Attribute::ID])
                ->from($foreignEntityType)
                ->where([$relationDefs->getForeignKey() => $entity->getId()])
                ->withDeleted()
                ->build();

            $prevRows = $this->entityManager
                ->getRDBRepository($foreignEntityType)
                ->clone($prevQuery)
                ->find();

            foreach ($prevRows as $prevRow) {
                $candidateIds[] = $prevRow->getId();
            }
        }

        $this->assertForeignEntitiesWritable($foreignEntityType, $candidateIds);
    }

    /**
     * @throws Restricted
     */
    private function assertBelongsToHasOneRelationMutation(
        Entity $entity,
        EntityDefs $entityDefs,
        RelationDefs $relationDefs,
        string $name
    ): void {
        if (!$relationDefs->hasForeignRelationName() || !$relationDefs->hasForeignEntityType()) {
            return;
        }

        $idAttribute = $name . 'Id';

        if (!$entityDefs->hasAttribute($idAttribute)) {
            return;
        }

        $newId = $entity->get($idAttribute);

        if (!is_string($newId) || $newId === '' || !$entity->isAttributeChanged($idAttribute)) {
            return;
        }

        $em = $this->entityManager;

        if ($em === null) {
            return;
        }

        $foreignEntityType = $relationDefs->getForeignEntityType();
        $foreignRelationName = $relationDefs->getForeignRelationName();

        $foreignType = $em
            ->getDefs()
            ->tryGetEntity($foreignEntityType)
            ?->tryGetRelation($foreignRelationName)
            ?->getType();

        if ($foreignType !== Entity::HAS_ONE) {
            return;
        }

        if (self::requiresForeignEntityInstanceCheck($foreignEntityType)) {
            $this->assertForeignEntitiesWritable($foreignEntityType, [$newId]);
        }

        $entityType = $entity->getEntityType();

        if (self::requiresForeignEntityInstanceCheck($entityType)) {
            $where = [$idAttribute => $newId];

            if ($entity->hasId()) {
                $where[Attribute::ID . '!='] = $entity->getId();
            }

            $anotherQuery = $em
                ->getQueryBuilder()
                ->select([Attribute::ID])
                ->from($entityType)
                ->where($where)
                ->withDeleted()
                ->build();

            $anotherRows = $em
                ->getRDBRepository($entityType)
                ->clone($anotherQuery)
                ->find();

            $anotherIds = [];

            foreach ($anotherRows as $row) {
                $anotherIds[] = $row->getId();
            }

            $this->assertForeignEntitiesWritable($entityType, $anotherIds);
        }
    }

    private static function requiresForeignEntityInstanceCheck(string $entityType): bool
    {
        return in_array($entityType, [
            User::ENTITY_TYPE,
            EmailAddress::ENTITY_TYPE,
            PhoneNumber::ENTITY_TYPE,
        ], true);
    }

    /**
     * @param string[] $idList
     * @throws Restricted
     */
    private function assertForeignEntitiesWritable(string $entityType, array $idList): void
    {
        $idList = array_values(array_unique(array_filter(
            $idList,
            static fn (string $id): bool => $id !== ''
        )));

        if ($idList === []) {
            return;
        }

        if ($this->entityManager === null) {
            throw new Restricted("Cannot verify '$entityType' targets without entity manager.");
        }

        if ($entityType === User::ENTITY_TYPE) {
            $userQuery = $this->entityManager
                ->getQueryBuilder()
                ->select([Attribute::ID, User::ATTR_TYPE])
                ->from(User::ENTITY_TYPE)
                ->where([Attribute::ID => $idList])
                ->withDeleted()
                ->build();

            $users = $this->entityManager
                ->getRDBRepositoryByClass(User::class)
                ->clone($userQuery)
                ->find();

            foreach ($users as $user) {
                if (self::isRestrictedUserType($user->getType())) {
                    throw new Restricted("Cannot mutate relation targeting a super-admin or system user.");
                }
            }

            return;
        }

        if (
            $entityType === EmailAddress::ENTITY_TYPE ||
            $entityType === PhoneNumber::ENTITY_TYPE
        ) {
            $this->assertEmailOrPhoneIdsWritable($entityType, $idList);
        }
    }

    public function checkEntityTypeWrite(string $entityType): bool
    {
        if (in_array($entityType, $this->writeForbiddenEntityTypeList)) {
            return false;
        }

        if ($this->metadata->get("entityAcl.$entityType.systemWriteForbidden")) {
            return false;
        }

        if ($this->metadata->get(['entityDefs', $entityType]) === null) {
            return false;
        }

        return true;
    }

    /**
     * @return string[]
     */
    private static function getUserRestrictedTypeList(): array
    {
        return [
            User::TYPE_SUPER_ADMIN,
            User::TYPE_SYSTEM,
        ];
    }

    private static function isRestrictedUserType(mixed $type): bool
    {
        return is_string($type) &&
            in_array(strtolower(trim($type)), self::getUserRestrictedTypeList(), true);
    }

    /**
     * @throws Restricted
     */
    private function assertUserUpdate(User $entity): void
    {
        if (
            self::isRestrictedUserType($entity->getFetched(User::ATTR_TYPE)) ||
            self::isRestrictedUserType($entity->getType())
        ) {
            throw new Restricted("Cannot update a super-admin or system user.");
        }
    }

    /**
     * @throws Restricted
     */
    private function assertRemovalUser(User $entity): void
    {
        if (
            self::isRestrictedUserType($entity->getFetched(User::ATTR_TYPE)) ||
            self::isRestrictedUserType($entity->getType())
        ) {
            throw new Restricted("Cannot remove {$entity->getId()} user.");
        }
    }

    /**
     * @return string[]
     */
    public function getReadRestrictedAttributeList(string $entityType): array
    {
        $list1 = $this->globalRestriction
            ->getScopeRestrictedAttributeList($entityType, GlobalRestriction::TYPE_FORBIDDEN);

        $list2 = $this->globalRestriction
            ->getScopeRestrictedAttributeList($entityType, GlobalRestriction::TYPE_INTERNAL);

        $list = array_merge($list1, $list2);
        $list = array_unique($list);

        return array_values($list);
    }

    /**
     * @return string[]
     */
    public function getWriteRestrictedAttributeList(string $entityType): array
    {
        return $this->globalRestriction
            ->getScopeRestrictedAttributeList($entityType, GlobalRestriction::TYPE_FORBIDDEN);
    }

    public function checkLinkWrite(string $entityType, string $link): bool
    {
        $forbiddenList = $this->globalRestriction
            ->getScopeRestrictedLinkList($entityType, GlobalRestriction::TYPE_FORBIDDEN);

        return !in_array($link, $forbiddenList);
    }

    public function checkLinkRead(string $entityType, string $link): bool
    {
        $internalList = $this->globalRestriction
            ->getScopeRestrictedLinkList($entityType, GlobalRestriction::TYPE_INTERNAL);

        $forbiddenList = $this->globalRestriction
            ->getScopeRestrictedLinkList($entityType, GlobalRestriction::TYPE_FORBIDDEN);

        return !in_array($link, $internalList) && !in_array($link, $forbiddenList);
    }

    public function checkAttributeRead(string $entityType, string $attribute): bool
    {
        if (
            ($entityType === Integration::ENTITY_TYPE || $entityType === ExternalAccount::ENTITY_TYPE) &&
            $attribute !== Attribute::ID &&
            $attribute !== Attribute::DELETED &&
            !array_key_exists($attribute, $this->metadata->get(['entityDefs', $entityType, 'fields']) ?? [])
        ) {
            return false;
        }

        $internalList = $this->globalRestriction
            ->getScopeRestrictedAttributeList($entityType, GlobalRestriction::TYPE_INTERNAL);

        $forbiddenList = $this->globalRestriction
            ->getScopeRestrictedAttributeList($entityType, GlobalRestriction::TYPE_FORBIDDEN);

        return !self::isAttributeInList($attribute, $internalList) &&
            !self::isAttributeInList($attribute, $forbiddenList);
    }

    /**
     * @param string[] $list
     */
    private static function isAttributeInList(string $attribute, array $list): bool
    {
        if (in_array($attribute, $list, true)) {
            return true;
        }

        $normalized = self::normalizeAttributeName($attribute);

        foreach ($list as $item) {
            if (self::normalizeAttributeName($item) === $normalized) {
                return true;
            }
        }

        return false;
    }

    private static function normalizeAttributeName(string $attribute): string
    {
        return str_replace('_', '', strtolower($attribute));
    }

    public function checkFieldRead(string $entityType, string $field): bool
    {
        $internalList = $this->globalRestriction
            ->getScopeRestrictedFieldList($entityType, GlobalRestriction::TYPE_INTERNAL);

        $forbiddenList = $this->globalRestriction
            ->getScopeRestrictedFieldList($entityType, GlobalRestriction::TYPE_FORBIDDEN);

        return !in_array($field, $internalList) && !in_array($field, $forbiddenList);
    }

    public function checkFieldWrite(string $entityType, string $field): bool
    {
        $forbiddenList = $this->globalRestriction
            ->getScopeRestrictedFieldList($entityType, GlobalRestriction::TYPE_FORBIDDEN);

        return !in_array($field, $forbiddenList);
    }

    public function checkAttributeWrite(string $entityType, string $attribute): bool
    {
        $forbiddenList = $this->globalRestriction
            ->getScopeRestrictedAttributeList($entityType, GlobalRestriction::TYPE_FORBIDDEN);

        return !self::isAttributeInList($attribute, $forbiddenList);
    }
}
