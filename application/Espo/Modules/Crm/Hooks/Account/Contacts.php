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

namespace Espo\Modules\Crm\Hooks\Account;

use Espo\Core\Hook\Hook\AfterRelate;
use Espo\Core\Hook\Hook\AfterRemove;
use Espo\Core\Hook\Hook\AfterUnrelate;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\Option\RelateOptions;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\Option\UnrelateOptions;
use Throwable;
use WeakReference;

/**
 * @implements AfterRelate<Account>
 * @implements AfterUnrelate<Account>
 * @implements AfterRemove<Account>
 */
class Contacts implements AfterRelate, AfterUnrelate, AfterRemove
{
    private const int REMOVE_BATCH_SIZE = 200;

    /**
     * @var EntityManager
     */
    protected $entityManager;

    public function __construct(EntityManager $entityManager)
    {
        $this->entityManager = $entityManager;
    }

    public function afterRelate(
        Entity $entity,
        string $relationName,
        Entity $relatedEntity,
        array $columnData,
        RelateOptions $options,
    ): void {

        if ($relationName !== 'contacts') {
            return;
        }

        $contact = $relatedEntity;

        if (!$contact->has(Contact::ATTR_ACCOUNT_ID)) {
            $loaded = $this->entityManager->getEntityById(Contact::ENTITY_TYPE, $contact->getId());

            if (!$loaded instanceof Contact) {
                return;
            }

            $contact = $loaded;
        }

        $rawAccountId = $contact->get(Contact::ATTR_ACCOUNT_ID);
        $hasActivePrimary = is_string($rawAccountId) &&
            $rawAccountId !== '' &&
            $this->entityManager->getEntityById(Account::ENTITY_TYPE, $rawAccountId) !== null;

        if ($hasActivePrimary) {
            return;
        }

        $snapshot = $this->snapshotContactAccountState($contact);
        $txManager = $this->entityManager->getTransactionManager();
        $contactRef = WeakReference::create($contact);
        $restored = false;
        $restore = function () use ($contactRef, $snapshot, &$restored): void {
            if ($restored) {
                return;
            }

            $restored = true;
            $c = $contactRef->get();

            if ($c !== null) {
                $this->restoreContactAccountState($c, $snapshot);
            }
        };

        if ($txManager->getLevel() > 0) {
            $txManager->addAfterRollbackCallback($restore);
        }

        try {
            $contact->set(Contact::ATTR_ACCOUNT_ID, $entity->getId());
            $contact->set('accountName', $entity->has(Field::NAME) ? $entity->get(Field::NAME) : null);

            $this->entityManager->saveEntity($contact);
        } catch (Throwable $e) {
            $restore();

            throw $e;
        }
    }

    public function afterUnrelate(
        Entity $entity,
        string $relationName,
        Entity $relatedEntity,
        UnrelateOptions $options,
    ): void {

        if ($relationName !== 'contacts') {
            return;
        }

        $contact = $relatedEntity;

        if (!$contact->has(Contact::ATTR_ACCOUNT_ID)) {
            $loaded = $this->entityManager->getEntityById(Contact::ENTITY_TYPE, $contact->getId());

            if (!$loaded instanceof Contact) {
                return;
            }

            $contact = $loaded;
        }

        if ($contact->get(Contact::ATTR_ACCOUNT_ID) !== $entity->getId()) {
            return;
        }

        $snapshot = $this->snapshotContactAccountState($contact);
        $txManager = $this->entityManager->getTransactionManager();
        $contactRef = WeakReference::create($contact);
        $restored = false;
        $restore = function () use ($contactRef, $snapshot, &$restored): void {
            if ($restored) {
                return;
            }

            $restored = true;
            $c = $contactRef->get();

            if ($c !== null) {
                $this->restoreContactAccountState($c, $snapshot);
            }
        };

        if ($txManager->getLevel() > 0) {
            $txManager->addAfterRollbackCallback($restore);
        }

        try {
            $this->pruneInMemoryAccountLink($contact, $entity->getId());

            $nextAccount = $this->entityManager
                ->getRelation($contact, Contact::FIELD_ACCOUNTS)
                ->select([Attribute::ID, Field::NAME])
                ->where([Attribute::ID . '!=' => $entity->getId()])
                ->order(Attribute::ID)
                ->findOne();

            if ($nextAccount !== null) {
                $contact->set(Contact::ATTR_ACCOUNT_ID, $nextAccount->getId());
                $contact->set('accountName', $nextAccount->get(Field::NAME));
            } else {
                $contact->set(Contact::ATTR_ACCOUNT_ID, null);
                $contact->set('accountName', null);
            }

            $this->entityManager->saveEntity($contact, [
                SaveOption::SILENT => true,
                'skipAccountUnrelate' => true,
            ]);
        } catch (Throwable $e) {
            $restore();

            throw $e;
        }
    }

    /**
     * @return array<string, array{has: bool, value: mixed, fetched: mixed}>
     */
    private function snapshotContactAccountState(Entity $contact): array
    {
        $attrs = [
            Contact::ATTR_ACCOUNT_ID,
            'accountName',
            Contact::FIELD_ACCOUNTS . 'Ids',
            Contact::FIELD_ACCOUNTS . 'Names',
            Contact::FIELD_ACCOUNTS . 'Columns',
        ];
        $snapshot = [];

        foreach ($attrs as $attr) {
            $has = $contact->has($attr);
            $val = $has ? $contact->get($attr) : null;
            $fetched = $contact->getFetched($attr);

            $snapshot[$attr] = [
                'has' => $has,
                'value' => is_object($val) ? clone $val : $val,
                'fetched' => is_object($fetched) ? clone $fetched : $fetched,
            ];
        }

        return $snapshot;
    }

    /**
     * @param array<string, array{has: bool, value: mixed, fetched: mixed}> $snapshot
     */
    private function restoreContactAccountState(Entity $contact, array $snapshot): void
    {
        foreach ($snapshot as $attr => $state) {
            if ($state['has']) {
                $val = $state['value'];
                $contact->set($attr, is_object($val) ? clone $val : $val);
            } elseif ($contact->has($attr)) {
                $contact->clear($attr);
            }

            $fetched = $state['fetched'];

            if ($state['has'] || $fetched !== null || $contact->getFetched($attr) !== null) {
                $contact->setFetched($attr, is_object($fetched) ? clone $fetched : $fetched);
            }
        }
    }

    private function pruneInMemoryAccountLink(Entity $contact, string $removedAccountId): void
    {
        $idsAttr = Contact::FIELD_ACCOUNTS . 'Ids';

        if ($contact->has($idsAttr)) {
            $ids = $contact->get($idsAttr);

            if (is_array($ids)) {
                $filtered = array_values(array_filter(
                    $ids,
                    static fn (mixed $id): bool => $id !== $removedAccountId
                ));
                $contact->set($idsAttr, $filtered);
            }
        }

        $fetchedIds = $contact->getFetched($idsAttr);

        if (is_array($fetchedIds)) {
            $filteredFetched = array_values(array_filter(
                $fetchedIds,
                static fn (mixed $id): bool => $id !== $removedAccountId
            ));
            $contact->setFetched($idsAttr, $filteredFetched);
        }

        $namesAttr = Contact::FIELD_ACCOUNTS . 'Names';

        if ($contact->has($namesAttr)) {
            $names = $contact->get($namesAttr);

            if ($names instanceof \stdClass) {
                $clonedNames = clone $names;
                unset($clonedNames->$removedAccountId);
                $contact->set($namesAttr, $clonedNames);
            }
        }

        $fetchedNames = $contact->getFetched($namesAttr);

        if ($fetchedNames instanceof \stdClass) {
            $clonedFetchedNames = clone $fetchedNames;
            unset($clonedFetchedNames->$removedAccountId);
            $contact->setFetched($namesAttr, $clonedFetchedNames);
        }

        $columnsAttr = Contact::FIELD_ACCOUNTS . 'Columns';

        if ($contact->has($columnsAttr)) {
            $columns = $contact->get($columnsAttr);

            if ($columns instanceof \stdClass) {
                $clonedColumns = clone $columns;
                unset($clonedColumns->$removedAccountId);
                $contact->set($columnsAttr, $clonedColumns);
            }
        }

        $fetchedColumns = $contact->getFetched($columnsAttr);

        if ($fetchedColumns instanceof \stdClass) {
            $clonedFetchedColumns = clone $fetchedColumns;
            unset($clonedFetchedColumns->$removedAccountId);
            $contact->setFetched($columnsAttr, $clonedFetchedColumns);
        }
    }

    public function afterRemove(Entity $entity, RemoveOptions $options): void
    {
        $deletedAccountId = $entity->getId();
        $contactRepo = $this->entityManager->getRDBRepository(Contact::ENTITY_TYPE);
        $lastId = null;

        while (true) {
            $where = [Contact::ATTR_ACCOUNT_ID => $deletedAccountId];

            if ($lastId !== null) {
                $where[Attribute::ID . '>'] = $lastId;
            }

            $collection = $contactRepo
                ->where($where)
                ->order(Attribute::ID)
                ->limit(0, self::REMOVE_BATCH_SIZE)
                ->find();

            /** @var list<Entity> $batch */
            $batch = [];

            foreach ($collection as $contact) {
                $batch[] = $contact;
            }

            if ($batch === []) {
                break;
            }

            $lastId = $batch[count($batch) - 1]->getId();

            foreach ($batch as $contact) {
                $nextAccount = $this->entityManager
                    ->getRelation($contact, Contact::FIELD_ACCOUNTS)
                    ->select([Attribute::ID, Field::NAME])
                    ->where([Attribute::ID . '!=' => $deletedAccountId])
                    ->order(Attribute::ID)
                    ->findOne();

                if ($nextAccount !== null) {
                    $contact->set(Contact::ATTR_ACCOUNT_ID, $nextAccount->getId());
                    $contact->set('accountName', $nextAccount->get(Field::NAME));
                } else {
                    $contact->set(Contact::ATTR_ACCOUNT_ID, null);
                    $contact->set('accountName', null);
                }

                $this->entityManager->saveEntity($contact, [
                    SaveOption::SILENT => true,
                    'skipAccountUnrelate' => true,
                ]);
            }

            if (count($batch) < self::REMOVE_BATCH_SIZE) {
                break;
            }
        }
    }
}
