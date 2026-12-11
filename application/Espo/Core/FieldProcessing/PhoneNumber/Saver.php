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

namespace Espo\Core\FieldProcessing\PhoneNumber;

use Espo\Core\FieldProcessing\Loader\Params as LoaderParams;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\PhoneNumber;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRelation;
use Espo\Repositories\PhoneNumber as PhoneNumberRepository;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\Core\ApplicationState;
use Espo\Core\FieldProcessing\Saver as SaverInterface;
use Espo\Core\FieldProcessing\Saver\Params;
use Espo\Core\Repositories\Database;
use Espo\Core\Utils\Metadata;
use WeakMap;

/**
 * @implements SaverInterface<Entity>
 */
class Saver implements SaverInterface
{
    private const string ATTR_PHONE_NUMBER = 'phoneNumber';
    private const string ATTR_PHONE_NUMBER_DATA = 'phoneNumberData';
    private const string ATTR_PHONE_NUMBER_IS_OPTED_OUT = 'phoneNumberIsOptedOut';
    private const string ATTR_PHONE_NUMBER_IS_INVALID = 'phoneNumberIsInvalid';

    /** @var WeakMap<Entity, true> */
    private WeakMap $processedNewEntities;

    public function __construct(
        private EntityManager $entityManager,
        private ApplicationState $applicationState,
        private AccessChecker $accessChecker,
        private Metadata $metadata,
        private Loader $loader,
    ) {
        $this->processedNewEntities = new WeakMap();
    }

    public function process(Entity $entity, Params $params): void
    {
        $entityType = $entity->getEntityType();

        $defs = $this->entityManager->getDefs()->getEntity($entityType);

        if (!$defs->hasField(self::ATTR_PHONE_NUMBER)) {
            return;
        }

        if ($defs->getField(self::ATTR_PHONE_NUMBER)->getType() !== FieldType::PHONE) {
            return;
        }

        $phoneNumberData = null;

        if ($entity->has(self::ATTR_PHONE_NUMBER_DATA)) {
            $phoneNumberData = $entity->get(self::ATTR_PHONE_NUMBER_DATA);
        }

        if ($phoneNumberData !== null && $entity->isAttributeChanged(self::ATTR_PHONE_NUMBER_DATA)) {
            $this->storeData($entity, $params);

            return;
        }

        if ($entity->has(self::ATTR_PHONE_NUMBER)) {
            $this->storePrimaryAndPrepareData($entity, $params);
        }
    }

    private function storeData(Entity $entity, Params $params): void
    {
        if (!$entity->has(self::ATTR_PHONE_NUMBER_DATA)) {
            return;
        }

        $phoneNumberValue = $entity->get(self::ATTR_PHONE_NUMBER);

        if (is_string($phoneNumberValue)) {
            $phoneNumberValue = trim($phoneNumberValue);
        }

        $phoneNumberData = $entity->get(self::ATTR_PHONE_NUMBER_DATA);

        if (!is_array($phoneNumberData)) {
            return;
        }

        $isFirstNewSave = $this->isFirstNewSaveWithGeneratedId($entity, $params);

        if ($entity->isNew()) {
            $this->processedNewEntities[$entity] = true;
        }

        $noPrimary = array_filter($phoneNumberData, fn ($item) => !empty($item->primary)) === [];

        if ($noPrimary && $phoneNumberData !== []) {
            $phoneNumberData[0]->primary = true;
        }

        $keyList = [];
        $keyPreviousList = [];
        $previousPhoneNumberData = [];

        if (!$entity->isNew()) {
            /** @var PhoneNumberRepository $repository */
            $repository = $this->entityManager->getRepository(PhoneNumber::ENTITY_TYPE);

            $previousPhoneNumberData = $repository->getPhoneNumberData($entity);
        }

        $hash = (object) [];
        $hashPrevious = (object) [];

        foreach ($phoneNumberData as $row) {
            $key = trim($row->phoneNumber);

            if (empty($key)) {
                continue;
            }

            $type = $row->type ??
                $this->metadata
                    ->get(['entityDefs', $entity->getEntityType(), 'fields', 'phoneNumber', 'defaultType']);

            $hash->$key = [
                'primary' => !empty($row->primary),
                'type' => $type,
                'optOut' => !empty($row->optOut),
                'invalid' => !empty($row->invalid),
            ];

            $keyList[] = $key;
        }

        if (
            $entity->has(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT) && (
                $entity->isNew() ||
                (
                    $entity->hasFetched(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT) &&
                    $entity->isAttributeChanged(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT)
                )
            ) &&
            $phoneNumberValue
        ) {
            $key = $phoneNumberValue;

            if (isset($hash->$key)) {
                $hash->{$key}['optOut'] = (bool) $entity->get(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT);
            }
        }

        if (
            $entity->has(self::ATTR_PHONE_NUMBER_IS_INVALID) && (
                $entity->isNew() ||
                (
                    $entity->hasFetched(self::ATTR_PHONE_NUMBER_IS_INVALID) &&
                    $entity->isAttributeChanged(self::ATTR_PHONE_NUMBER_IS_INVALID)
                )
            ) &&
            $phoneNumberValue
        ) {
            $key = $phoneNumberValue;

            if (isset($hash->$key)) {
                $hash->{$key}['invalid'] = (bool) $entity->get(self::ATTR_PHONE_NUMBER_IS_INVALID);
            }
        }

        foreach ($previousPhoneNumberData as $row) {
            $key = $row->phoneNumber;

            if (empty($key)) {
                continue;
            }

            $hashPrevious->$key = [
                'primary' => (bool) $row->primary,
                'type' => $row->type,
                'optOut' => (bool) $row->optOut,
                'invalid' => (bool) $row->invalid,
            ];

            $keyPreviousList[] = $key;
        }

        $primary = null;

        $toCreateList = [];
        $toUpdateList = [];
        $toRemoveList = [];

        $revertData = [];

        foreach ($keyList as $key) {
            $new = true;
            $changed = false;

            if ($hash->{$key}['primary']) {
                $primary = $key;
            }

            if (property_exists($hashPrevious, $key)) {
                $new = false;

                $changed =
                    $hash->{$key}['type'] != $hashPrevious->{$key}['type'] ||
                    $hash->{$key}['optOut'] != $hashPrevious->{$key}['optOut'] ||
                    $hash->{$key}['invalid'] != $hashPrevious->{$key}['invalid'];

                if (
                    $hash->{$key}['primary'] &&
                    $hash->{$key}['primary'] === $hashPrevious->{$key}['primary']
                ) {
                    $primary = null;
                }
            }

            if ($new) {
                $toCreateList[] = $key;
            }

            if ($changed) {
                $toUpdateList[] = $key;
            }
        }

        foreach ($keyPreviousList as $key) {
            if (!property_exists($hash, $key)) {
                $toRemoveList[] = $key;
            }
        }

        foreach ($toRemoveList as $number) {
            $phoneNumber = $this->getByNumber($number);

            if (!$phoneNumber) {
                continue;
            }

            $delete = $this->entityManager->getQueryBuilder()
                ->delete()
                ->from('EntityPhoneNumber')
                ->where([
                    'entityId' => $entity->getId(),
                    'entityType' => $entity->getEntityType(),
                    'phoneNumberId' => $phoneNumber->getId(),
                ])
                ->build();

            $this->entityManager->getQueryExecutor()->execute($delete);
        }

        $createdIdMap = [];
        $updatedIdMap = [];

        foreach ($toUpdateList as $number) {
            $phoneNumber = $this->getByNumber($number);

            if ($phoneNumber) {
                $updatedIdMap[$number] = $phoneNumber->getId();
                $skipSave = $this->checkChangeIsForbidden($phoneNumber, $entity, $params);

                if (!$skipSave) {
                    $phoneNumber->set([
                        'type' => $hash->{$number}['type'],
                        'optOut' => $hash->{$number}['optOut'],
                        'invalid' => $hash->{$number}['invalid'],
                    ]);

                    $this->entityManager->saveEntity($phoneNumber);
                } else {
                    $revertData[$number] = [
                        'type' => $phoneNumber->get('type'),
                        'optOut' => $phoneNumber->get('optOut'),
                        'invalid' => $phoneNumber->get('invalid'),
                    ];
                }
            }
        }

        foreach ($toCreateList as $number) {
            $phoneNumber = $this->getByNumber($number);

            if (!$phoneNumber) {
                $phoneNumber = $this->entityManager->getNewEntity(PhoneNumber::ENTITY_TYPE);

                $phoneNumber->set([
                    'name' => $number,
                    'type' => $hash->{$number}['type'],
                    'optOut' => $hash->{$number}['optOut'],
                    'invalid' => $hash->{$number}['invalid'],
                ]);

                $this->entityManager->saveEntity($phoneNumber);
            } else {
                $isChanged =
                    $phoneNumber->get('type') != $hash->{$number}['type'] ||
                    (bool) $phoneNumber->get('optOut') !== $hash->{$number}['optOut'] ||
                    (bool) $phoneNumber->get('invalid') !== $hash->{$number}['invalid'];

                if ($isChanged) {
                    $skipSave = $this->checkChangeIsForbidden($phoneNumber, $entity, $params);

                    if (!$skipSave) {
                        $phoneNumber->set([
                            'type' => $hash->{$number}['type'],
                            'optOut' => $hash->{$number}['optOut'],
                            'invalid' => $hash->{$number}['invalid'],
                        ]);

                        $this->entityManager->saveEntity($phoneNumber);
                    } else {
                        $revertData[$number] = [
                            'type' => $phoneNumber->getType(),
                            'optOut' => $phoneNumber->isOptedOut(),
                            'invalid' => $phoneNumber->isInvalid(),
                        ];
                    }
                }
            }

            $createdIdMap[$number] = $phoneNumber->getId();

            $entityPhoneNumber = $this->entityManager->getNewEntity('EntityPhoneNumber');

            $entityPhoneNumber->setMultiple([
                'entityId' => $entity->getId(),
                'entityType' => $entity->getEntityType(),
                'phoneNumberId' => $phoneNumber->getId(),
                'primary' => $number === $primary,
                Attribute::DELETED => false,
            ]);

            $mapper = $this->entityManager->getMapper();

            $mapper->insertOnDuplicateUpdate($entityPhoneNumber, [
                'primary',
                Attribute::DELETED,
            ]);
        }

        if ($primary) {
            $entity->set(self::ATTR_PHONE_NUMBER, $primary);

            if (!$isFirstNewSave || !isset($createdIdMap[$primary])) {
                $primaryId = $createdIdMap[$primary]
                    ?? $updatedIdMap[$primary]
                    ?? $this->getByNumber($primary)?->getId();

                if ($primaryId) {
                    $update1 = $this->entityManager
                        ->getQueryBuilder()
                        ->update()
                        ->in('EntityPhoneNumber')
                        ->set(['primary' => false])
                        ->where([
                            'entityId' => $entity->getId(),
                            'entityType' => $entity->getEntityType(),
                            'primary' => true,
                            'phoneNumberId!=' => $primaryId,
                            Attribute::DELETED => false,
                        ])
                        ->build();

                    $this->entityManager->getQueryExecutor()->execute($update1);

                    if (!isset($createdIdMap[$primary])) {
                        $update2 = $this->entityManager
                            ->getQueryBuilder()
                            ->update()
                            ->in('EntityPhoneNumber')
                            ->set(['primary' => true])
                            ->where([
                                'entityId' => $entity->getId(),
                                'entityType' => $entity->getEntityType(),
                                'phoneNumberId' => $primaryId,
                                Attribute::DELETED => false,
                            ])
                            ->build();

                        $this->entityManager->getQueryExecutor()->execute($update2);
                    }
                }
            }
        }

        if (!empty($revertData)) {
            foreach ($phoneNumberData as $row) {
                $key = trim((string) $row->phoneNumber);

                if (empty($revertData[$key])) {
                    continue;
                }

                $row->type = $revertData[$key]['type'];
                $row->optOut = $revertData[$key]['optOut'];
                $row->invalid = $revertData[$key]['invalid'];

                if (!empty($row->primary)) {
                    if ($entity->has(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT)) {
                        $entity->set(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT, $revertData[$key]['optOut']);
                    }

                    if ($entity->has(self::ATTR_PHONE_NUMBER_IS_INVALID)) {
                        $entity->set(self::ATTR_PHONE_NUMBER_IS_INVALID, $revertData[$key]['invalid']);
                    }
                }
            }

            $entity->set(self::ATTR_PHONE_NUMBER_DATA, $phoneNumberData);
        }
    }

    /**
     * @param ?array<int, mixed> $previousData
     */
    private function storePrimary(
        Entity $entity,
        Params $params,
        ?array $previousData = null,
        bool $isFirstNewSave = false
    ): ?PhoneNumber {
        if (!$entity->has(self::ATTR_PHONE_NUMBER)) {
            return null;
        }

        $number = trim($entity->get(self::ATTR_PHONE_NUMBER) ?? '');

        if ($number) {
            if ($number !== $entity->getFetched(self::ATTR_PHONE_NUMBER)) {
                return $this->storePrimaryNotEmpty($number, $entity, $params, $previousData, $isFirstNewSave);
            }

            $this->storePrimaryNotChanged($entity, $number, $params);

            return null;
        }

        $this->storePrimaryEmpty($entity);

        return null;
    }

    private function getByNumber(string $number): ?PhoneNumber
    {
        /** @var PhoneNumberRepository $repository */
        $repository = $this->entityManager->getRepository(PhoneNumber::ENTITY_TYPE);

        return $repository->getByNumber($number);
    }

    private function markNumberOptedOut(string $number, bool $isOptedOut = true): void
    {
        /** @var PhoneNumberRepository $repository */
        $repository = $this->entityManager->getRepository(PhoneNumber::ENTITY_TYPE);

        $repository->markNumberOptedOut($number, $isOptedOut);
    }

    private function markNumberInvalid(string $number, bool $isInvalid = true): void
    {
        /** @var PhoneNumberRepository $repository */
        $repository = $this->entityManager->getRepository(PhoneNumber::ENTITY_TYPE);

        $repository->markNumberInvalid($number, $isInvalid);
    }

    private function isFlagExplicitlySet(Entity $entity, string $attribute): bool
    {
        if (!$entity->has($attribute)) {
            return false;
        }

        if ($entity instanceof BaseEntity) {
            return $entity->isAttributeWritten($attribute);
        }

        return $entity->isNew() || !$entity->hasFetched($attribute) || $entity->isAttributeChanged($attribute);
    }

    private function checkChangeIsForbidden(PhoneNumber $phoneNumber, Entity $entity, Params $params): bool
    {
        $user = $this->resolveActorUser($entity, $params);

        if (!$user) {
            return true;
        }

        if ($user->isSystem()) {
            return false;
        }

        if (!$user->isActive()) {
            return true;
        }

        return !$this->accessChecker->checkEdit($user, $phoneNumber, $entity);
    }

    private function resolveActorUser(Entity $entity, Params $params): ?User
    {
        $actorId = $params->getOption(SaveOption::MODIFIED_BY_ID);

        if ((!is_string($actorId) || $actorId === '') && $entity->isNew()) {
            $actorId = $params->getOption(SaveOption::CREATED_BY_ID);
        }

        if (is_string($actorId) && $actorId !== '') {
            if ($actorId === SystemUser::NAME) {
                return $this->entityManager
                    ->getRDBRepositoryByClass(User::class)
                    ->where(['userName' => SystemUser::NAME])
                    ->findOne();
            }

            return $this->entityManager
                ->getRDBRepositoryByClass(User::class)
                ->getById($actorId);
        }

        if (!$this->applicationState->hasUser()) {
            return null;
        }

        return $this->applicationState->getUser();
    }

    /**
     * @param ?array<int, mixed> $previousData
     */
    private function storePrimaryNotEmpty(
        string $phoneNumberValue,
        Entity $entity,
        Params $params,
        ?array $previousData = null,
        bool $isFirstNewSave = false
    ): PhoneNumber {
        if ($entity->isNew()) {
            $this->processedNewEntities[$entity] = true;
        }

        $phoneNumberNew = $this->entityManager
            ->getRDBRepositoryByClass(PhoneNumber::class)
            ->where([
                'name' => $phoneNumberValue,
            ])
            ->findOne();

        $optOutExplicit = $this->isFlagExplicitlySet($entity, self::ATTR_PHONE_NUMBER_IS_OPTED_OUT);
        $invalidExplicit = $this->isFlagExplicitlySet($entity, self::ATTR_PHONE_NUMBER_IS_INVALID);

        $isNewPhoneNumber = !$phoneNumberNew;

        if (!$phoneNumberNew) {
            $phoneNumberNew = $this->entityManager->getRDBRepositoryByClass(PhoneNumber::class)->getNew();

            $phoneNumberNew->setNumber($phoneNumberValue);

            if ($optOutExplicit) {
                $phoneNumberNew->setOptedOut((bool) $entity->get(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT));
            } elseif ($entity->has(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT)) {
                $entity->set(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT, false);
            }

            if ($invalidExplicit) {
                $phoneNumberNew->setInvalid((bool) $entity->get(self::ATTR_PHONE_NUMBER_IS_INVALID));
            } elseif ($entity->has(self::ATTR_PHONE_NUMBER_IS_INVALID)) {
                $entity->set(self::ATTR_PHONE_NUMBER_IS_INVALID, false);
            }

            $defaultType = $this->metadata
                ->get("entityDefs.{$entity->getEntityType()}.fields.phoneNumber.defaultType");

            $phoneNumberNew->setType($defaultType);

            $this->entityManager->saveEntity($phoneNumberNew);
        }

        $phoneNumberValueOld = $entity->getFetched(self::ATTR_PHONE_NUMBER);
        $unrelatedOldNumber = null;

        if (!empty($phoneNumberValueOld)) {
            $phoneNumberOld = $this->getByNumber($phoneNumberValueOld);

            if ($phoneNumberOld && $phoneNumberOld->getId() !== $phoneNumberNew->getId()) {
                $this->entityManager
                    ->getRDBRepository($entity->getEntityType())
                    ->getRelation($entity, 'phoneNumbers')
                    ->unrelate($phoneNumberOld, [SaveOption::SKIP_HOOKS => true]);

                $unrelatedOldNumber = (string) ($phoneNumberOld->get(Field::NAME) ?? $phoneNumberValueOld);
            }
        }

        $entityPhoneNumber = $this->entityManager->getNewEntity(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER);

        $entityPhoneNumber->setMultiple([
            'entityId' => $entity->getId(),
            'entityType' => $entity->getEntityType(),
            'phoneNumberId' => $phoneNumberNew->getId(),
            'primary' => true,
            Attribute::DELETED => false,
        ]);

        $this->entityManager->getMapper()->insertOnDuplicateUpdate($entityPhoneNumber, [
            'primary',
            Attribute::DELETED,
        ]);

        $needsDemote = $entity->isNew() && !$isFirstNewSave;

        if (!$needsDemote && !$entity->isNew()) {
            if ($previousData === null) {
                $needsDemote = true;
            } else {
                $newNumber = (string) ($phoneNumberNew->get(Field::NAME) ?? $phoneNumberValue);

                foreach ($previousData as $item) {
                    if (!is_object($item) || empty($item->primary)) {
                        continue;
                    }

                    $itemNumber = (string) ($item->phoneNumber ?? '');

                    if ($itemNumber !== $newNumber && $itemNumber !== $unrelatedOldNumber) {
                        $needsDemote = true;

                        break;
                    }
                }
            }
        }

        if ($needsDemote) {
            $demote = $this->entityManager
                ->getQueryBuilder()
                ->update()
                ->in(PhoneNumber::RELATION_ENTITY_PHONE_NUMBER)
                ->set(['primary' => false])
                ->where([
                    'entityId' => $entity->getId(),
                    'entityType' => $entity->getEntityType(),
                    'primary' => true,
                    'phoneNumberId!=' => $phoneNumberNew->getId(),
                    Attribute::DELETED => false,
                ])
                ->build();

            $this->entityManager->getQueryExecutor()->execute($demote);
        }

        if (!$isNewPhoneNumber) {
            $optOutDiffers = $optOutExplicit &&
                (bool) $phoneNumberNew->get('optOut') !== (bool) $entity->get(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT);
            $invalidDiffers = $invalidExplicit &&
                (bool) $phoneNumberNew->get('invalid') !== (bool) $entity->get(self::ATTR_PHONE_NUMBER_IS_INVALID);

            $changeForbidden = ($optOutDiffers || $invalidDiffers) &&
                $this->checkChangeIsForbidden($phoneNumberNew, $entity, $params);

            $toSave = false;

            if ($optOutExplicit && !$changeForbidden) {
                $isOptedOut = (bool) $entity->get(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT);

                if ((bool) $phoneNumberNew->get('optOut') !== $isOptedOut) {
                    $phoneNumberNew->setOptedOut($isOptedOut);
                    $toSave = true;
                }
            } elseif ($entity->has(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT)) {
                $entity->set(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT, $phoneNumberNew->isOptedOut());
            }

            if ($invalidExplicit && !$changeForbidden) {
                $isInvalid = (bool) $entity->get(self::ATTR_PHONE_NUMBER_IS_INVALID);

                if ((bool) $phoneNumberNew->get('invalid') !== $isInvalid) {
                    $phoneNumberNew->setInvalid($isInvalid);
                    $toSave = true;
                }
            } elseif ($entity->has(self::ATTR_PHONE_NUMBER_IS_INVALID)) {
                $entity->set(self::ATTR_PHONE_NUMBER_IS_INVALID, $phoneNumberNew->isInvalid());
            }

            if ($toSave) {
                $this->entityManager->saveEntity($phoneNumberNew);
            }
        }

        return $phoneNumberNew;
    }

    private function storePrimaryNotChanged(Entity $entity, string $phoneNumberValue, Params $params): void
    {
        $optOutChanged =
            $entity->has(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT) &&
            (
                $entity->isNew() ||
                (
                    $entity->hasFetched(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT) &&
                    $entity->isAttributeChanged(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT)
                )
            );

        $invalidChanged =
            $entity->has(self::ATTR_PHONE_NUMBER_IS_INVALID) &&
            (
                $entity->isNew() ||
                (
                    $entity->hasFetched(self::ATTR_PHONE_NUMBER_IS_INVALID) &&
                    $entity->isAttributeChanged(self::ATTR_PHONE_NUMBER_IS_INVALID)
                )
            );

        if (!$optOutChanged && !$invalidChanged) {
            return;
        }

        $existingPhoneNumber = $this->getByNumber($phoneNumberValue);

        if ($existingPhoneNumber && $this->checkChangeIsForbidden($existingPhoneNumber, $entity, $params)) {
            if ($optOutChanged) {
                $entity->set(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT, $existingPhoneNumber->isOptedOut());
            }

            if ($invalidChanged) {
                $entity->set(self::ATTR_PHONE_NUMBER_IS_INVALID, $existingPhoneNumber->isInvalid());
            }

            return;
        }

        if ($optOutChanged) {
            $this->markNumberOptedOut($phoneNumberValue, (bool) $entity->get(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT));
        }

        if ($invalidChanged) {
            $this->markNumberInvalid($phoneNumberValue, (bool) $entity->get(self::ATTR_PHONE_NUMBER_IS_INVALID));
        }
    }

    private function isFirstNewSaveWithGeneratedId(Entity $entity, Params $params): bool
    {
        if (!$entity->isNew() || isset($this->processedNewEntities[$entity])) {
            return false;
        }

        $generatedId = $params->getOption(Database::OPTION_GENERATED_ID);

        return is_string($generatedId) &&
            $generatedId !== '' &&
            $entity->get(Attribute::ID) === $generatedId;
    }

    private function storePrimaryAndPrepareData(Entity $entity, Params $params): void
    {
        if ($entity->isNew()) {
            $isFirstNewSave = $this->isFirstNewSaveWithGeneratedId($entity, $params);
            $this->processedNewEntities[$entity] = true;
            $stored = $this->storePrimary($entity, $params, null, $isFirstNewSave);

            if ($stored !== null) {
                if ($isFirstNewSave) {
                    $data = [
                        (object) [
                            'phoneNumber' => $stored->get(Field::NAME),
                            'type' => $stored->get('type'),
                            'primary' => true,
                            'optOut' => (bool) $stored->get('optOut'),
                            'invalid' => (bool) $stored->get('invalid'),
                        ],
                    ];

                    $entity->set(self::ATTR_PHONE_NUMBER_DATA, $data);
                    $entity->setFetched(self::ATTR_PHONE_NUMBER_DATA, []);

                    return;
                }

                $this->loader->process($entity, LoaderParams::create());
                $entity->setFetched(self::ATTR_PHONE_NUMBER_DATA, []);

                return;
            }

            $rawNumber = $entity->get(self::ATTR_PHONE_NUMBER);
            $trimmedNumber = is_string($rawNumber) ? trim($rawNumber) : $rawNumber;

            if (
                $isFirstNewSave &&
                !$trimmedNumber &&
                !$entity->getFetched(self::ATTR_PHONE_NUMBER)
            ) {
                $entity->set(self::ATTR_PHONE_NUMBER_DATA, []);
                $entity->setFetched(self::ATTR_PHONE_NUMBER_DATA, []);

                return;
            }

            $this->loader->process($entity, LoaderParams::create());
            $entity->setFetched(self::ATTR_PHONE_NUMBER_DATA, []);

            return;
        }

        $rawNumber = $entity->get(self::ATTR_PHONE_NUMBER);
        $trimmedNumber = is_string($rawNumber) ? trim($rawNumber) : $rawNumber;
        $fetchedNumber = $entity->getFetched(self::ATTR_PHONE_NUMBER);

        $isOptedOutChanged =
            $entity->has(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT) &&
            $entity->hasFetched(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT) &&
            $entity->isAttributeChanged(self::ATTR_PHONE_NUMBER_IS_OPTED_OUT);

        $isInvalidChanged =
            $entity->has(self::ATTR_PHONE_NUMBER_IS_INVALID) &&
            $entity->hasFetched(self::ATTR_PHONE_NUMBER_IS_INVALID) &&
            $entity->isAttributeChanged(self::ATTR_PHONE_NUMBER_IS_INVALID);

        $currentData = $entity->get(self::ATTR_PHONE_NUMBER_DATA);

        if (
            $entity->hasFetched(self::ATTR_PHONE_NUMBER) &&
            ($trimmedNumber ?? '') === ($fetchedNumber ?? '') &&
            !$isOptedOutChanged &&
            !$isInvalidChanged &&
            $entity->has(self::ATTR_PHONE_NUMBER_DATA) &&
            $entity->hasFetched(self::ATTR_PHONE_NUMBER_DATA) &&
            is_array($currentData) &&
            (!$trimmedNumber || $currentData !== [])
        ) {
            return;
        }

        $this->loader->process($entity, LoaderParams::create());
        $previous = $entity->get(self::ATTR_PHONE_NUMBER_DATA);

        $this->storePrimary($entity, $params, is_array($previous) ? $previous : null);

        $this->loader->process($entity, LoaderParams::create());
        $entity->setFetched(self::ATTR_PHONE_NUMBER_DATA, $previous);
    }

    private function storePrimaryEmpty(Entity $entity): void
    {
        $fetchedNumber = $entity->getFetched(self::ATTR_PHONE_NUMBER);

        if (!$fetchedNumber) {
            return;
        }

        /** @var RDBRelation<PhoneNumber> $relation */
        $relation = $this->entityManager->getRelation($entity, 'phoneNumbers');

        $phoneNumberOld = $this->getByNumber($fetchedNumber);

        if ($phoneNumberOld) {
            $relation->unrelate($phoneNumberOld, [SaveOption::SKIP_HOOKS => true]);
        }

        $one = $relation->findOne();

        if (!$one) {
            return;
        }

        $relation->updateColumns($one, ['primary' => true]);
    }
}
