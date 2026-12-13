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

use Espo\Core\Hook\Hook\AfterRemove;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\Option\RemoveOptions;

/**
 * @implements AfterRemove<Account>
 */
class Contacts implements AfterRemove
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

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $data
     */
    public function afterRelate(Entity $entity, array $options = [], array $data = []): void
    {
        $relationName = $data['relationName'] ?? null;
        $foreignEntity = $data['foreignEntity'] ?? null;

        if ($relationName === 'contacts' && $foreignEntity) {
            if (!$foreignEntity->get('accountId') && $foreignEntity->has('accountId')) {
                $foreignEntity->set('accountId', $entity->getId());

                $this->entityManager->saveEntity($foreignEntity);
            }
        }
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $data
     */
    public function afterUnrelate(Entity $entity, array $options = [], array $data = []): void
    {
        $relationName = $data['relationName'] ?? null;
        $foreignEntity = $data['foreignEntity'] ?? null;

        if ($relationName === 'contacts' && $foreignEntity) {
            if ($foreignEntity->get('accountId') && $foreignEntity->get('accountId') === $entity->getId()) {
                $foreignEntity->set('accountId', null);

                $this->entityManager->saveEntity($foreignEntity);
            }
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
                    SaveOption::SKIP_HOOKS => true,
                ]);
            }

            if (count($batch) < self::REMOVE_BATCH_SIZE) {
                break;
            }
        }
    }
}
