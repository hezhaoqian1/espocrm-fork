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

namespace Espo\Hooks\Email;

use Espo\Core\Hook\Hook\AfterRemove;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Repository\Option\RemoveOptions;

/**
 * @implements AfterRemove<Email>
 */
class NoteRemove implements AfterRemove
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private EntityManager $entityManager,
    ) {}

    public function afterRemove(Entity $entity, RemoveOptions $options): void
    {
        $repository = $this->entityManager->getRDBRepositoryByClass(Note::class);

        /** @var ?string $lastId */
        $lastId = null;

        do {
            $where = [
                'relatedId' => $entity->getId(),
                'relatedType' => $entity->getEntityType(),
                'type' => [
                    Note::TYPE_EMAIL_RECEIVED,
                    Note::TYPE_EMAIL_SENT,
                ],
            ];

            if ($lastId !== null) {
                $where[Attribute::ID . '>'] = $lastId;
            }

            $notes = $repository
                ->where($where)
                ->order(Attribute::ID, Order::ASC)
                ->limit(0, self::BATCH_SIZE)
                ->find();

            $count = 0;
            $batchLastId = $lastId;

            foreach ($notes as $note) {
                $count++;
                $batchLastId = $note->getId();
                $this->entityManager->removeEntity($note);
            }

            if ($batchLastId === $lastId) {
                break;
            }

            $lastId = $batchLastId;
        } while ($count >= self::BATCH_SIZE);
    }
}
