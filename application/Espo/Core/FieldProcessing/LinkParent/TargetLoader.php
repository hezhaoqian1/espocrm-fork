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

namespace Espo\Core\FieldProcessing\LinkParent;

use Espo\Core\Name\Field;
use Espo\ORM\Entity;

use Espo\Core\FieldProcessing\BatchLoader;
use Espo\Core\FieldProcessing\Loader as LoaderInterface;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;

/**
 * @implements LoaderInterface<Entity>
 * @implements BatchLoader<Entity>
 */
class TargetLoader implements LoaderInterface, BatchLoader
{
    private const int BATCH_SIZE = 1000;

    public function __construct(private EntityManager $entityManager)
    {}

    public function process(Entity $entity, Params $params): void
    {
        $targetType = $entity->get('targetType');
        $targetId = $entity->get('targetId');

        if (!$targetType || !$targetId) {
            return;
        }

        if (!$this->entityManager->hasRepository($targetType)) {
            return;
        }

        $query = $this->entityManager
            ->getQueryBuilder()
            ->select()
            ->from($targetType)
            ->withDeleted()
            ->where([
                Attribute::ID => $targetId,
            ])
            ->build();

        $target = $this->entityManager
            ->getRDBRepository($targetType)
            ->clone($query)
            ->findOne();

        if (!$target) {
            return;
        }

        if (!$target->get(Field::NAME)) {
            return;
        }

        $entity->set('targetName', $target->get(Field::NAME));
    }

    /**
     * @param Entity[] $entityList
     */
    public function processBatch(array $entityList, Params $params): void
    {
        if ($entityList === []) {
            return;
        }

        $defs = $this->entityManager->getDefs();

        /** @var array<string, bool> $validTypes */
        $validTypes = [];

        /** @var array<int, array{Entity, string, string}> $pending */
        $pending = [];

        /** @var array<string, array<string, string>> $idsByType */
        $idsByType = [];

        foreach ($entityList as $entity) {
            $targetType = $entity->get('targetType');
            $targetId = $entity->get('targetId');

            if (
                !$targetType ||
                !$targetId ||
                !is_string($targetType) ||
                (!is_string($targetId) && !is_int($targetId))
            ) {
                continue;
            }

            if (!array_key_exists($targetType, $validTypes)) {
                $validTypes[$targetType] = $this->entityManager->hasRepository($targetType);
            }

            if (!$validTypes[$targetType]) {
                continue;
            }

            $targetIdStr = (string) $targetId;

            $pending[] = [$entity, $targetType, $targetIdStr];
            $idsByType[$targetType][$targetIdStr] = $targetIdStr;
        }

        if ($pending === []) {
            return;
        }

        /** @var array<string, array<string, mixed>> $nameMap */
        $nameMap = [];

        foreach ($idsByType as $targetType => $idMap) {
            $repository = $this->entityManager->getRDBRepository($targetType);
            $canSelectNameOnly = false;

            if ($defs->hasEntity($targetType)) {
                $entityDefs = $defs->getEntity($targetType);

                if ($entityDefs->hasAttribute(Field::NAME)) {
                    $nameAttr = $entityDefs->getAttribute(Field::NAME);
                    $canSelectNameOnly =
                        !$nameAttr->isNotStorable() ||
                        $nameAttr->getParam('select') !== null ||
                        $nameAttr->getParam('relation') !== null;
                }
            }

            foreach (array_chunk(array_values($idMap), self::BATCH_SIZE) as $chunk) {
                $selectBuilder = SelectBuilder::create()
                    ->from($targetType)
                    ->withDeleted()
                    ->where([
                        Attribute::ID => $chunk,
                    ]);

                if ($canSelectNameOnly) {
                    $selectBuilder->select([Attribute::ID, Field::NAME]);
                }

                $query = $selectBuilder->build();

                $collection = $repository
                    ->clone($query)
                    ->sth()
                    ->find();

                foreach ($collection as $target) {
                    $nameMap[$targetType][$target->getId()] = $target->get(Field::NAME);
                }
            }
        }

        foreach ($pending as [$entity, $targetType, $targetId]) {
            $name = $nameMap[$targetType][$targetId] ?? null;

            if (!$name) {
                continue;
            }

            $entity->set('targetName', $name);
        }
    }
}
