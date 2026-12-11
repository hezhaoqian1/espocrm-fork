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

namespace Espo\Core\FieldProcessing\EmailAddress;

use Espo\Core\FieldProcessing\Loader\Params as LoaderParams;
use Espo\Core\Name\Field;
use Espo\Core\Name\Link;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\EmailAddress;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRelation;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use Espo\ORM\Entity;
use Espo\Core\ApplicationState;
use Espo\Core\FieldProcessing\Saver as SaverInterface;
use Espo\Core\FieldProcessing\Saver\Params;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Repositories\Database;
use WeakMap;

/**
 * @implements SaverInterface<Entity>
 */
class Saver implements SaverInterface
{
    private const string ATTR_EMAIL_ADDRESS = 'emailAddress';
    private const string ATTR_EMAIL_ADDRESS_DATA = 'emailAddressData';
    private const string ATTR_EMAIL_ADDRESS_IS_OPTED_OUT = 'emailAddressIsOptedOut';
    private const string ATTR_EMAIL_ADDRESS_IS_INVALID = 'emailAddressIsInvalid';

    private const string LINK_EMAIL_ADDRESSES = Link::EMAIL_ADDRESSES;

    /** @var WeakMap<Entity, true> */
    private WeakMap $processedNewEntities;

    public function __construct(
        private EntityManager $entityManager,
        private ApplicationState $applicationState,
        private AccessChecker $accessChecker,
        private Loader $loader,
    ) {
        $this->processedNewEntities = new WeakMap();
    }

    public function process(Entity $entity, Params $params): void
    {
        $entityType = $entity->getEntityType();

        $defs = $this->entityManager->getDefs()->getEntity($entityType);

        if (!$defs->hasField(self::ATTR_EMAIL_ADDRESS)) {
            return;
        }

        if ($defs->getField(self::ATTR_EMAIL_ADDRESS)->getType() !== FieldType::EMAIL) {
            return;
        }

        $emailAddressData = null;

        if ($entity->has(self::ATTR_EMAIL_ADDRESS_DATA)) {
            $emailAddressData = $entity->get(self::ATTR_EMAIL_ADDRESS_DATA);
        }

        if ($emailAddressData !== null && $entity->isAttributeChanged(self::ATTR_EMAIL_ADDRESS_DATA)) {
            $this->storeData($entity, $params);

            return;
        }

        if ($entity->has(self::ATTR_EMAIL_ADDRESS)) {
            $this->storePrimaryAndPrepareData($entity, $params);
        }
    }

    private function storeData(Entity $entity, Params $params): void
    {
        if (!$entity->has(self::ATTR_EMAIL_ADDRESS_DATA)) {
            return;
        }

        $emailAddressValue = $entity->get(self::ATTR_EMAIL_ADDRESS);

        if (is_string($emailAddressValue)) {
            $emailAddressValue = trim($emailAddressValue);
        }

        $emailAddressData = $entity->get(self::ATTR_EMAIL_ADDRESS_DATA);

        if (!is_array($emailAddressData)) {
            return;
        }

        $isFirstNewSave = $this->isFirstNewSaveWithGeneratedId($entity, $params);

        if ($entity->isNew()) {
            $this->processedNewEntities[$entity] = true;
        }

        $noPrimary = array_filter($emailAddressData, fn ($item) => !empty($item->primary)) === [];

        if ($noPrimary && $emailAddressData !== []) {
            $emailAddressData[0]->primary = true;
        }

        $keyList = [];
        $keyPreviousList = [];
        $previousEmailAddressData = [];

        if (!$entity->isNew()) {
            /** @var EmailAddressRepository $repository */
            $repository = $this->entityManager->getRepository(EmailAddress::ENTITY_TYPE);

            $previousEmailAddressData = $repository->getEmailAddressData($entity);
        }

        $hash = (object) [];
        $hashPrevious = (object) [];

        foreach ($emailAddressData as $row) {
            $key = trim($row->emailAddress);

            if (empty($key)) {
                continue;
            }

            $key = strtolower($key);

            $hash->$key = [
                'primary' => !empty($row->primary),
                'optOut' => !empty($row->optOut),
                'invalid' => !empty($row->invalid),
                'emailAddress' => trim($row->emailAddress),
            ];

            $keyList[] = $key;
        }

        if (
            $entity->has(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT) &&
            (
                $entity->isNew() ||
                (
                    $entity->hasFetched(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT) &&
                    $entity->isAttributeChanged(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT)
                )
            ) &&
            $emailAddressValue
        ) {
            $key = strtolower($emailAddressValue);

            if ($key && isset($hash->$key)) {
                $hash->{$key}['optOut'] = (bool) $entity->get(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT);
            }
        }

        if (
            $entity->has(self::ATTR_EMAIL_ADDRESS_IS_INVALID) &&
            (
                $entity->isNew() ||
                (
                    $entity->hasFetched(self::ATTR_EMAIL_ADDRESS_IS_INVALID) &&
                    $entity->isAttributeChanged(self::ATTR_EMAIL_ADDRESS_IS_INVALID)
                )
            ) &&
            $emailAddressValue
        ) {
            $key = strtolower($emailAddressValue);

            if ($key && isset($hash->$key)) {
                $hash->{$key}['invalid'] = (bool) $entity->get(self::ATTR_EMAIL_ADDRESS_IS_INVALID);
            }
        }

        foreach ($previousEmailAddressData as $row) {
            $key = $row->lower;

            if (empty($key)) {
                continue;
            }

            $hashPrevious->$key = [
                'primary' => (bool) $row->primary,
                'optOut' => (bool) $row->optOut,
                'invalid' => (bool) $row->invalid,
                'emailAddress' => $row->emailAddress,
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
                    $hash->{$key}['optOut'] != $hashPrevious->{$key}['optOut'] ||
                    $hash->{$key}['invalid'] != $hashPrevious->{$key}['invalid'] ||
                    $hash->{$key}['emailAddress'] !== $hashPrevious->{$key}['emailAddress'];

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

        foreach ($toRemoveList as $address) {
            $emailAddress = $this->getByAddress($address);

            if (!$emailAddress) {
                continue;
            }

            $delete = $this->entityManager
                ->getQueryBuilder()
                ->delete()
                ->from('EntityEmailAddress')
                ->where([
                    'entityId' => $entity->getId(),
                    'entityType' => $entity->getEntityType(),
                    'emailAddressId' => $emailAddress->getId(),
                ])
                ->build();

            $this->entityManager->getQueryExecutor()->execute($delete);
        }

        $createdIdMap = [];
        $updatedIdMap = [];

        foreach ($toUpdateList as $address) {
            $emailAddress = $this->getByAddress($address);

            if ($emailAddress) {
                $updatedIdMap[$address] = $emailAddress->getId();
                $skipSave = $this->checkChangeIsForbidden($emailAddress, $entity, $params);

                if (!$skipSave) {
                    $emailAddress->set([
                        'optOut' => $hash->{$address}['optOut'],
                        'invalid' => $hash->{$address}['invalid'],
                        'name' => $hash->{$address}['emailAddress']
                    ]);

                    $this->entityManager->saveEntity($emailAddress);
                } else {
                    $revertData[$address] = [
                        'optOut' => $emailAddress->isOptedOut(),
                        'invalid' => $emailAddress->isInvalid(),
                    ];
                }
            }
        }

        foreach ($toCreateList as $address) {
            $emailAddress = $this->getByAddress($address);

            if (!$emailAddress) {
                $emailAddress = $this->entityManager->getNewEntity(EmailAddress::ENTITY_TYPE);

                $emailAddress->set([
                    'name' => $hash->{$address}['emailAddress'],
                    'optOut' => $hash->{$address}['optOut'],
                    'invalid' => $hash->{$address}['invalid'],
                ]);

                $this->entityManager->saveEntity($emailAddress);
            } else {
                $isChanged =
                    (bool) $emailAddress->get('optOut') !== $hash->{$address}['optOut'] ||
                    (bool) $emailAddress->get('invalid') !== $hash->{$address}['invalid'] ||
                    $emailAddress->get(Field::NAME) !== $hash->{$address}['emailAddress'];

                if ($isChanged) {
                    $skipSave = $this->checkChangeIsForbidden($emailAddress, $entity, $params);

                    if (!$skipSave) {
                        $emailAddress->set([
                            'optOut' => $hash->{$address}['optOut'],
                            'invalid' => $hash->{$address}['invalid'],
                            'name' => $hash->{$address}['emailAddress'],
                        ]);

                        $this->entityManager->saveEntity($emailAddress);
                    } else {
                        $revertData[$address] = [
                            'optOut' => $emailAddress->isOptedOut(),
                            'invalid' => $emailAddress->isInvalid(),
                        ];
                    }
                }
            }

            $createdIdMap[$address] = $emailAddress->getId();

            $entityEmailAddress = $this->entityManager->getNewEntity('EntityEmailAddress');

            $entityEmailAddress->setMultiple([
                'entityId' => $entity->getId(),
                'entityType' => $entity->getEntityType(),
                'emailAddressId' => $emailAddress->getId(),
                'primary' => $address === $primary,
                Attribute::DELETED => false,
            ]);

            $mapper = $this->entityManager->getMapper();

            $mapper->insertOnDuplicateUpdate($entityEmailAddress, [
                'primary',
                Attribute::DELETED,
            ]);
        }

        if ($primary) {
            $entity->set(self::ATTR_EMAIL_ADDRESS, $primary);

            if (!$isFirstNewSave || !isset($createdIdMap[$primary])) {
                $primaryId = $createdIdMap[$primary]
                    ?? $updatedIdMap[$primary]
                    ?? $this->getByAddress($primary)?->getId();

                if ($primaryId) {
                    $update1 = $this->entityManager
                        ->getQueryBuilder()
                        ->update()
                        ->in('EntityEmailAddress')
                        ->set(['primary' => false])
                        ->where([
                            'entityId' => $entity->getId(),
                            'entityType' => $entity->getEntityType(),
                            'primary' => true,
                            'emailAddressId!=' => $primaryId,
                            Attribute::DELETED => false,
                        ])
                        ->build();

                    $this->entityManager->getQueryExecutor()->execute($update1);

                    if (!isset($createdIdMap[$primary])) {
                        $update2 = $this->entityManager
                            ->getQueryBuilder()
                            ->update()
                            ->in('EntityEmailAddress')
                            ->set(['primary' => true])
                            ->where([
                                'entityId' => $entity->getId(),
                                'entityType' => $entity->getEntityType(),
                                'emailAddressId' => $primaryId,
                                Attribute::DELETED => false,
                            ])
                            ->build();

                        $this->entityManager->getQueryExecutor()->execute($update2);
                    }
                }
            }
        }

        if (!empty($revertData)) {
            foreach ($emailAddressData as $row) {
                $key = strtolower(trim((string) $row->emailAddress));

                if (empty($revertData[$key])) {
                    continue;
                }

                $row->optOut = $revertData[$key]['optOut'];
                $row->invalid = $revertData[$key]['invalid'];

                if (!empty($row->primary)) {
                    if ($entity->has(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT)) {
                        $entity->set(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT, $revertData[$key]['optOut']);
                    }

                    if ($entity->has(self::ATTR_EMAIL_ADDRESS_IS_INVALID)) {
                        $entity->set(self::ATTR_EMAIL_ADDRESS_IS_INVALID, $revertData[$key]['invalid']);
                    }
                }
            }

            $entity->set(self::ATTR_EMAIL_ADDRESS_DATA, $emailAddressData);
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
    ): ?EmailAddress {
        if (!$entity->has(self::ATTR_EMAIL_ADDRESS)) {
            return null;
        }

        $address = $entity->get(self::ATTR_EMAIL_ADDRESS);

        if (is_string($address)) {
            $address = trim($address);
        }

        if ($address) {
            return $this->storePrimaryNotEmpty($entity, $address, $params, $previousData, $isFirstNewSave);
        }

        $this->storePrimaryEmpty($entity);

        return null;
    }

    /**
     * @param ?array<int, mixed> $previousData
     */
    private function storePrimaryNotEmpty(
        Entity $entity,
        string $emailAddressValue,
        Params $params,
        ?array $previousData = null,
        bool $isFirstNewSave = false
    ): ?EmailAddress {
        if ($emailAddressValue === $entity->getFetched(self::ATTR_EMAIL_ADDRESS)) {
            $optOutChanged =
                $entity->has(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT) &&
                (
                    $entity->isNew() ||
                    (
                        $entity->hasFetched(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT) &&
                        $entity->isAttributeChanged(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT)
                    )
                );

            $invalidChanged =
                $entity->has(self::ATTR_EMAIL_ADDRESS_IS_INVALID) &&
                (
                    $entity->isNew() ||
                    (
                        $entity->hasFetched(self::ATTR_EMAIL_ADDRESS_IS_INVALID) &&
                        $entity->isAttributeChanged(self::ATTR_EMAIL_ADDRESS_IS_INVALID)
                    )
                );

            if ($optOutChanged || $invalidChanged) {
                $existingEmailAddress = $this->getByAddress($emailAddressValue);

                if ($existingEmailAddress && $this->checkChangeIsForbidden($existingEmailAddress, $entity, $params)) {
                    if ($optOutChanged) {
                        $entity->set(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT, $existingEmailAddress->isOptedOut());
                    }

                    if ($invalidChanged) {
                        $entity->set(self::ATTR_EMAIL_ADDRESS_IS_INVALID, $existingEmailAddress->isInvalid());
                    }
                } else {
                    if ($optOutChanged) {
                        $this->markAddressOptedOut(
                            $emailAddressValue,
                            (bool) $entity->get(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT)
                        );
                    }

                    if ($invalidChanged) {
                        $this->markAddressInvalid(
                            $emailAddressValue,
                            (bool) $entity->get(self::ATTR_EMAIL_ADDRESS_IS_INVALID)
                        );
                    }
                }
            }

            return null;
        }

        if ($entity->isNew()) {
            $this->processedNewEntities[$entity] = true;
        }

        $emailAddressNew = $this->entityManager
            ->getRDBRepositoryByClass(EmailAddress::class)
            ->where([
                'lower' => strtolower($emailAddressValue),
            ])
            ->findOne();

        $optOutExplicit = $this->isFlagExplicitlySet($entity, self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT);
        $invalidExplicit = $this->isFlagExplicitlySet($entity, self::ATTR_EMAIL_ADDRESS_IS_INVALID);

        $isNewEmailAddress = !$emailAddressNew;

        if (!$emailAddressNew) {
            $emailAddressNew = $this->entityManager->getRDBRepositoryByClass(EmailAddress::class)->getNew();

            $emailAddressNew->setAddress($emailAddressValue);

            if ($optOutExplicit) {
                $emailAddressNew->setOptedOut((bool) $entity->get(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT));
            } elseif ($entity->has(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT)) {
                $entity->set(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT, false);
            }

            if ($invalidExplicit) {
                $emailAddressNew->setInvalid((bool) $entity->get(self::ATTR_EMAIL_ADDRESS_IS_INVALID));
            } elseif ($entity->has(self::ATTR_EMAIL_ADDRESS_IS_INVALID)) {
                $entity->set(self::ATTR_EMAIL_ADDRESS_IS_INVALID, false);
            }

            $this->entityManager->saveEntity($emailAddressNew);
        }

        $emailAddressValueOld = $entity->getFetched(self::ATTR_EMAIL_ADDRESS);
        $unrelatedOldLower = null;

        if ($emailAddressValueOld) {
            $emailAddressOld = $this->getByAddress($emailAddressValueOld);

            if ($emailAddressOld && $emailAddressOld->getId() !== $emailAddressNew->getId()) {
                $this->entityManager
                    ->getRDBRepository($entity->getEntityType())
                    ->getRelation($entity, self::LINK_EMAIL_ADDRESSES)
                    ->unrelate($emailAddressOld, [SaveOption::SKIP_HOOKS => true]);

                $unrelatedOldLower = strtolower(
                    (string) ($emailAddressOld->get('lower') ?? $emailAddressOld->get(Field::NAME) ?? $emailAddressValueOld)
                );
            }
        }

        $entityEmailAddress = $this->entityManager->getNewEntity(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS);

        $entityEmailAddress->setMultiple([
            'entityId' => $entity->getId(),
            'entityType' => $entity->getEntityType(),
            'emailAddressId' => $emailAddressNew->getId(),
            'primary' => true,
            Attribute::DELETED => false,
        ]);

        $this->entityManager->getMapper()->insertOnDuplicateUpdate($entityEmailAddress, [
            'primary',
            Attribute::DELETED,
        ]);

        $needsDemote = $entity->isNew() && !$isFirstNewSave;

        if (!$needsDemote && !$entity->isNew()) {
            if ($previousData === null) {
                $needsDemote = true;
            } else {
                $newLower = strtolower((string) ($emailAddressNew->get('lower') ?? $emailAddressValue));

                foreach ($previousData as $item) {
                    if (!is_object($item) || empty($item->primary)) {
                        continue;
                    }

                    $itemLower = strtolower((string) ($item->lower ?? $item->emailAddress ?? ''));

                    if ($itemLower !== $newLower && $itemLower !== $unrelatedOldLower) {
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
                ->in(EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS)
                ->set(['primary' => false])
                ->where([
                    'entityId' => $entity->getId(),
                    'entityType' => $entity->getEntityType(),
                    'primary' => true,
                    'emailAddressId!=' => $emailAddressNew->getId(),
                    Attribute::DELETED => false,
                ])
                ->build();

            $this->entityManager->getQueryExecutor()->execute($demote);
        }

        if (!$isNewEmailAddress) {
            $optOutDiffers = $optOutExplicit &&
                (bool) $emailAddressNew->get('optOut') !== (bool) $entity->get(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT);
            $invalidDiffers = $invalidExplicit &&
                (bool) $emailAddressNew->get('invalid') !== (bool) $entity->get(self::ATTR_EMAIL_ADDRESS_IS_INVALID);

            $changeForbidden = ($optOutDiffers || $invalidDiffers) &&
                $this->checkChangeIsForbidden($emailAddressNew, $entity, $params);

            $toSave = false;

            if ($optOutExplicit && !$changeForbidden) {
                $isOptedOut = (bool) $entity->get(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT);

                if ((bool) $emailAddressNew->get('optOut') !== $isOptedOut) {
                    $emailAddressNew->setOptedOut($isOptedOut);
                    $toSave = true;
                }
            } elseif ($entity->has(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT)) {
                $entity->set(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT, $emailAddressNew->isOptedOut());
            }

            if ($invalidExplicit && !$changeForbidden) {
                $isInvalid = (bool) $entity->get(self::ATTR_EMAIL_ADDRESS_IS_INVALID);

                if ((bool) $emailAddressNew->get('invalid') !== $isInvalid) {
                    $emailAddressNew->setInvalid($isInvalid);
                    $toSave = true;
                }
            } elseif ($entity->has(self::ATTR_EMAIL_ADDRESS_IS_INVALID)) {
                $entity->set(self::ATTR_EMAIL_ADDRESS_IS_INVALID, $emailAddressNew->isInvalid());
            }

            if ($toSave) {
                $this->entityManager->saveEntity($emailAddressNew);
            }
        }

        return $emailAddressNew;
    }

    private function getByAddress(string $address): ?EmailAddress
    {
        /** @var EmailAddressRepository $repository */
        $repository = $this->entityManager->getRepository(EmailAddress::ENTITY_TYPE);

        return $repository->getByAddress($address);
    }

    private function markAddressOptedOut(string $address, bool $isOptedOut = true): void
    {
        /** @var EmailAddressRepository $repository */
        $repository = $this->entityManager->getRepository(EmailAddress::ENTITY_TYPE);

        $repository->markAddressOptedOut($address, $isOptedOut);
    }

    private function markAddressInvalid(string $address, bool $isInvalid = true): void
    {
        /** @var EmailAddressRepository $repository */
        $repository = $this->entityManager->getRepository(EmailAddress::ENTITY_TYPE);

        $repository->markAddressInvalid($address, $isInvalid);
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

    private function checkChangeIsForbidden(EmailAddress $emailAddress, Entity $entity, Params $params): bool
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

        return !$this->accessChecker->checkEdit($user, $emailAddress, $entity);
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
                            'emailAddress' => $stored->get(Field::NAME),
                            'lower' => $stored->get('lower'),
                            'primary' => true,
                            'optOut' => (bool) $stored->get('optOut'),
                            'invalid' => (bool) $stored->get('invalid'),
                        ],
                    ];

                    $entity->set(self::ATTR_EMAIL_ADDRESS_DATA, $data);
                    $entity->setFetched(self::ATTR_EMAIL_ADDRESS_DATA, []);

                    return;
                }

                $this->loader->process($entity, LoaderParams::create());
                $entity->setFetched(self::ATTR_EMAIL_ADDRESS_DATA, []);

                return;
            }

            $rawAddress = $entity->get(self::ATTR_EMAIL_ADDRESS);
            $trimmedAddress = is_string($rawAddress) ? trim($rawAddress) : $rawAddress;

            if (
                $isFirstNewSave &&
                !$trimmedAddress &&
                !$entity->getFetched(self::ATTR_EMAIL_ADDRESS)
            ) {
                $entity->set(self::ATTR_EMAIL_ADDRESS_DATA, []);
                $entity->setFetched(self::ATTR_EMAIL_ADDRESS_DATA, []);

                return;
            }

            $this->loader->process($entity, LoaderParams::create());
            $entity->setFetched(self::ATTR_EMAIL_ADDRESS_DATA, []);

            return;
        }

        $rawAddress = $entity->get(self::ATTR_EMAIL_ADDRESS);
        $trimmedAddress = is_string($rawAddress) ? trim($rawAddress) : $rawAddress;
        $fetchedAddress = $entity->getFetched(self::ATTR_EMAIL_ADDRESS);

        $isOptedOutChanged =
            $entity->has(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT) &&
            $entity->hasFetched(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT) &&
            $entity->isAttributeChanged(self::ATTR_EMAIL_ADDRESS_IS_OPTED_OUT);

        $isInvalidChanged =
            $entity->has(self::ATTR_EMAIL_ADDRESS_IS_INVALID) &&
            $entity->hasFetched(self::ATTR_EMAIL_ADDRESS_IS_INVALID) &&
            $entity->isAttributeChanged(self::ATTR_EMAIL_ADDRESS_IS_INVALID);

        $currentData = $entity->get(self::ATTR_EMAIL_ADDRESS_DATA);

        if (
            $entity->hasFetched(self::ATTR_EMAIL_ADDRESS) &&
            ($trimmedAddress ?? '') === ($fetchedAddress ?? '') &&
            !$isOptedOutChanged &&
            !$isInvalidChanged &&
            $entity->has(self::ATTR_EMAIL_ADDRESS_DATA) &&
            $entity->hasFetched(self::ATTR_EMAIL_ADDRESS_DATA) &&
            is_array($currentData) &&
            (!$trimmedAddress || $currentData !== [])
        ) {
            return;
        }

        $this->loader->process($entity, LoaderParams::create());
        $previous = $entity->get(self::ATTR_EMAIL_ADDRESS_DATA);

        $this->storePrimary($entity, $params, is_array($previous) ? $previous : null);

        $this->loader->process($entity, LoaderParams::create());
        $entity->setFetched(self::ATTR_EMAIL_ADDRESS_DATA, $previous);
    }

    private function storePrimaryEmpty(Entity $entity): void
    {
        $fetchedAddress = $entity->getFetched(self::ATTR_EMAIL_ADDRESS);

        if (!$fetchedAddress) {
            return;
        }

        /** @var RDBRelation<EmailAddress> $relation */
        $relation = $this->entityManager->getRelation($entity, self::LINK_EMAIL_ADDRESSES);

        $emailAddressOld = $this->getByAddress($fetchedAddress);

        if ($emailAddressOld) {
            $relation->unrelate($emailAddressOld, [SaveOption::SKIP_HOOKS => true]);
        }

        $one = $relation->findOne();

        if (!$one) {
            return;
        }

        $relation->updateColumns($one, ['primary' => true]);
    }
}
