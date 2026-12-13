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

namespace Espo\Modules\Crm\Hooks\Contact;

use Espo\Core\Field\Link;
use Espo\Core\Field\LinkMultipleItem;
use Espo\Core\Hook\Hook\AfterRelate;
use Espo\Core\Hook\Hook\AfterSave;
use Espo\Core\Hook\Hook\AfterUnrelate;
use Espo\Core\Hook\Hook\BeforeSave;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\Option\RelateOptions;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\Repository\Option\UnrelateOptions;
use Throwable;
use WeakReference;

/**
 * @implements BeforeSave<Contact>
 * @implements AfterSave<Contact>
 * @implements AfterRelate<Contact>
 * @implements AfterUnrelate<Contact>
 */
class Accounts implements BeforeSave, AfterSave, AfterRelate, AfterUnrelate
{
    private const string COLUMN_ROLE = Contact::COLUMN_ACCOUNTS_ROLE;
    private const string ATTR_TITLE = 'title';

    public function __construct(private EntityManager $entityManager) {}

    public function beforeSave(Entity $entity, SaveOptions $options): void
    {
        $this->setPrimary($entity, $options);
        $this->restoreAccounts($entity);
    }

    public function afterSave(Entity $entity, SaveOptions $options): void
    {
        $accountIdChanged = $entity->isAttributeChanged(Contact::ATTR_ACCOUNT_ID);
        $titleChanged = $entity->isAttributeChanged(self::ATTR_TITLE);

        /** @var ?string $fetchedAccountId */
        $fetchedAccountId = $entity->getFetched(Contact::ATTR_ACCOUNT_ID);
        $rawAccountId = $entity->get(Contact::ATTR_ACCOUNT_ID);
        $accountId = is_string($rawAccountId) && $rawAccountId !== '' ? $rawAccountId : null;
        $title = $entity->getTitle();

        $relation = $this->entityManager
            ->getRDBRepositoryByClass(Contact::class)
            ->getRelation($entity, Contact::FIELD_ACCOUNTS);

        if (!$accountId && $fetchedAccountId) {
            if (
                !$options->get('skipAccountUnrelate') &&
                $this->entityManager->getEntityById(Account::ENTITY_TYPE, $fetchedAccountId) !== null
            ) {
                $relation->unrelateById($fetchedAccountId);
            }

            return;
        }

        if (!$accountIdChanged && !$titleChanged) {
            return;
        }

        if (!$accountId) {
            return;
        }

        $accountContact = $this->entityManager
            ->getRDBRepository(Contact::RELATIONSHIP_ACCOUNT_CONTACT)
            ->select([self::COLUMN_ROLE])
            ->where([
                'accountId' => $accountId,
                'contactId' => $entity->getId(),
                Attribute::DELETED => false,
            ])
            ->findOne();

        if (!$accountContact && $accountIdChanged) {
            $relation->relateById($accountId, [self::COLUMN_ROLE => $title]);

            return;
        }

        if ($titleChanged && $accountContact && $title !== $accountContact->get(self::COLUMN_ROLE)) {
            $relation->updateColumnsById($accountId, [self::COLUMN_ROLE => $title]);
        }
    }

    private function setPrimary(Contact $entity, SaveOptions $options): void
    {
        // Read raw accountId directly rather than $entity->getAccount(), because
        // RDBRelations::getPartiallyLoadedForeignEntity() returns null via deleted=0 lookup
        // when accountName is null and account_id points to a soft-deleted Account.
        $rawAccountId = $entity->get(Contact::ATTR_ACCOUNT_ID);
        $currentAccountId = is_string($rawAccountId) && $rawAccountId !== '' ? $rawAccountId : null;
        $hasUnresolvedAccountName = $currentAccountId !== null && $entity->get('accountName') === null;

        if (
            !$entity->isAttributeChanged(Contact::ATTR_ACCOUNT_ID) &&
            !$entity->isAttributeChanged(Contact::FIELD_ACCOUNTS . 'Ids') &&
            !$hasUnresolvedAccountName
        ) {
            return;
        }

        $clearedSoftDeletedPrimary = false;

        if ($currentAccountId !== null) {
            $activeCurrent = $this->entityManager->getEntityById(Account::ENTITY_TYPE, $currentAccountId);

            if ($activeCurrent === null) {
                $entity->setAccount(null);
                $currentAccountId = null;
                $clearedSoftDeletedPrimary = true;
            }
        }

        $accountsIdsChanged = $entity->isAttributeChanged(Contact::FIELD_ACCOUNTS . 'Ids');

        if (
            $accountsIdsChanged &&
            $currentAccountId !== null &&
            !$entity->isAttributeChanged(Contact::ATTR_ACCOUNT_ID) &&
            !$entity->getAccountsLinkMultiple()->hasId($currentAccountId)
        ) {
            $entity->setAccount(null);
            $currentAccountId = null;
        }

        // When rejecting a soft-deleted primary accountId without changing accountsIds, preserve
        // the original active fetched primary FIRST (never let unchanged hydrated accountsIds[0] overwrite it).
        if ($clearedSoftDeletedPrimary && $entity->hasId() && !$accountsIdsChanged) {
            /** @var ?string $fetchedAccountId */
            $fetchedAccountId = $entity->getFetched(Contact::ATTR_ACCOUNT_ID);

            if (is_string($fetchedAccountId) && $fetchedAccountId !== '') {
                $activeFetched = $this->entityManager->getEntityById(Account::ENTITY_TYPE, $fetchedAccountId);

                if ($activeFetched !== null) {
                    $name = $activeFetched->get(Field::NAME);
                    $entity->setAccount(Link::create(
                        $activeFetched->getId(),
                        is_string($name) ? $name : null
                    ));

                    return;
                }
            }
        }

        if (
            !$options->get('skipAccountUnrelate') &&
            $currentAccountId === null &&
            $entity->getAccountsLinkMultiple()->getList()
        ) {
            foreach ($entity->getAccountsLinkMultiple()->getList() as $item) {
                $activeAccount = $this->entityManager->getEntityById(Account::ENTITY_TYPE, $item->getId());

                if ($activeAccount !== null) {
                    $name = $activeAccount->get(Field::NAME);
                    $entity->setAccount(Link::create(
                        $activeAccount->getId(),
                        is_string($name) ? $name : $item->getName()
                    ));

                    return;
                }
            }
        }

        if ($clearedSoftDeletedPrimary && $entity->hasId() && !$accountsIdsChanged) {
            $existingActiveAccount = $this->entityManager
                ->getRelation($entity, Contact::FIELD_ACCOUNTS)
                ->select([Attribute::ID, Field::NAME])
                ->order(Attribute::ID)
                ->findOne();

            if ($existingActiveAccount !== null) {
                $name = $existingActiveAccount->get(Field::NAME);
                $entity->setAccount(Link::create(
                    $existingActiveAccount->getId(),
                    is_string($name) ? $name : null
                ));
            }
        }
    }

    /**
     * When the form is saved but there is no the accounts, the columns is still sent. Restore the accounts then.
     */
    private function restoreAccounts(Contact $entity): void
    {
        $account = $entity->getAccount();

        if (!$account || !$entity->isAttributeChanged(Contact::FIELD_ACCOUNTS . 'Columns')) {
            return;
        }

        $accounts = $entity->getAccountsLinkMultiple();

        if ($accounts->hasId($account->getId())) {
            return;
        }

        $accounts = $accounts->withAdded(
            LinkMultipleItem::fromEntity($account)->withName($account->getName())
                ->withColumnValue(self::COLUMN_ROLE, null)
        );

        $entity->setAccounts($accounts);
    }

    public function afterRelate(
        Entity $entity,
        string $relationName,
        Entity $relatedEntity,
        array $columnData,
        RelateOptions $options,
    ): void {

        if ($relationName !== Contact::FIELD_ACCOUNTS) {
            return;
        }

        $contact = $entity;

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

        $relation = $this->entityManager->getRelation($contact, Contact::FIELD_ACCOUNT);

        if ($relation->findOne()) {
            return;
        }

        $relation->relate($relatedEntity);
    }

    public function afterUnrelate(
        Entity $entity,
        string $relationName,
        Entity $relatedEntity,
        UnrelateOptions $options,
    ): void {

        if ($relationName !== Contact::FIELD_ACCOUNTS) {
            return;
        }

        $contact = $entity;

        if (!$contact->has(Contact::ATTR_ACCOUNT_ID)) {
            $loaded = $this->entityManager->getEntityById(Contact::ENTITY_TYPE, $contact->getId());

            if (!$loaded instanceof Contact) {
                return;
            }

            $contact = $loaded;
        }

        $rawAccountId = $contact->get(Contact::ATTR_ACCOUNT_ID);

        if (!is_string($rawAccountId) || $rawAccountId !== $relatedEntity->getId()) {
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
            $this->pruneInMemoryAccountLink($contact, $relatedEntity->getId());

            $nextAccount = $this->entityManager
                ->getRelation($contact, Contact::FIELD_ACCOUNTS)
                ->select([Attribute::ID, Field::NAME])
                ->where([Attribute::ID . '!=' => $relatedEntity->getId()])
                ->order(Attribute::ID)
                ->findOne();

            if ($nextAccount !== null) {
                $name = $nextAccount->get(Field::NAME);
                $contact->setAccount(Link::create(
                    $nextAccount->getId(),
                    is_string($name) ? $name : null
                ));
            } else {
                $contact->setAccount(null);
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
    private function snapshotContactAccountState(Contact $contact): array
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
    private function restoreContactAccountState(Contact $contact, array $snapshot): void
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

    private function pruneInMemoryAccountLink(Contact $contact, string $removedAccountId): void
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
}
