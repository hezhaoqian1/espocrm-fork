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

namespace Espo\Core\Formula\Functions\RecordGroup;

use Espo\Core\Acl\Exceptions\Restricted;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Formula\ArgumentList;
use Espo\Core\Formula\Exceptions\BadArgumentType;
use Espo\Core\Formula\Exceptions\NotAllowedUsage;
use Espo\Core\Formula\Functions\BaseFunction;

use Espo\Core\Di;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Name\Attribute;

class UpdateRelationColumnType extends BaseFunction implements
    Di\EntityManagerAware,
    Di\InjectableFactoryAware
{
    use Di\EntityManagerSetter;
    use Di\InjectableFactorySetter;

    public function process(ArgumentList $args)
    {
        $args = $this->evaluate($args);

        if (count($args) < 6) {
            $this->throwTooFewArguments(6);
        }

        $entityType = $args[0];
        $id = $args[1];
        $link = $args[2];
        $foreignId = $args[3];
        $column = $args[4];
        $value = $args[5];

        if (!is_string($entityType)) {
            throw BadArgumentType::create(1, 'string');
        }

        if (!is_string($id)) {
            throw BadArgumentType::create(2, 'string');
        }

        if (!is_string($link)) {
            throw BadArgumentType::create(3, 'string');
        }

        if (!is_string($foreignId)) {
            throw BadArgumentType::create(4, 'string');
        }

        if (!is_string($column)) {
            throw BadArgumentType::create(5, 'string');
        }

        $this->assertLinkWrite($entityType, $link);

        if (!$column) {
            $this->throwError("Empty column.");
        }

        $em = $this->entityManager;

        if (!$em->hasRepository($entityType)) {
            $this->throwError("Repository does not exist.");
        }

        $entity = $em->getEntityById($entityType, $id);

        if (!$entity) {
            return null;
        }

        $restriction = $this->injectableFactory->create(SystemRestriction::class);

        try {
            $restriction->assertUpdate($entity);
        } catch (Restricted $e) {
            throw new NotAllowedUsage($e->getMessage(), previous: $e);
        }

        $relationDefs = $em->getDefs()
            ->tryGetEntity($entityType)
            ?->tryGetRelation($link);

        try {
            $restriction->assertRelationOperation($entity, $link, [$foreignId], isRelate: false);
        } catch (Restricted $e) {
            throw new NotAllowedUsage($e->getMessage(), previous: $e);
        }

        $this->assertAllowedRelationColumn($entityType, $link, $relationDefs, $column);

        $em->getRDBRepository($entityType)
            ->getRelation($entity, $link)
            ->updateColumnsById($foreignId, [$column => $value]);

        return true;
    }

    /**
     * @throws NotAllowedUsage
     */
    private function assertAllowedRelationColumn(
        string $entityType,
        string $link,
        ?RelationDefs $relationDefs,
        string $column
    ): void {
        if ($relationDefs === null) {
            throw new NotAllowedUsage("Cannot write relation column '$column' on unknown relation '$entityType.$link'.");
        }

        $additionalColumns = $relationDefs->getParam(RelationParam::ADDITIONAL_COLUMNS);

        if (!is_array($additionalColumns)) {
            $additionalColumns = [];
        }

        $forbiddenColumns = [
            Attribute::ID,
            Attribute::DELETED,
        ];

        if ($relationDefs->isManyToMany()) {
            foreach (array_keys($relationDefs->getConditions()) as $condCol) {
                $forbiddenColumns[] = (string) $condCol;
            }

            if ($relationDefs->hasMidKey()) {
                $forbiddenColumns[] = $relationDefs->getMidKey();
            }

            if ($relationDefs->hasForeignMidKey()) {
                $forbiddenColumns[] = $relationDefs->getForeignMidKey();
            }
        }

        if (
            !array_key_exists($column, $additionalColumns) ||
            in_array($column, $forbiddenColumns, true)
        ) {
            throw new NotAllowedUsage("Cannot write relation column '$column' on '$entityType.$link'.");
        }
    }

    /**
     * @throws NotAllowedUsage
     */
    private function assertLinkWrite(string $entityType, string $link): void
    {
        $restriction = $this->injectableFactory->create(SystemRestriction::class);

        if (!$restriction->checkEntityTypeWrite($entityType)) {
            throw new NotAllowedUsage("Cannot write '$entityType'.");
        }

        if (!$restriction->checkLinkWrite($entityType, $link) ) {
            throw new NotAllowedUsage("Cannot write restricted link $entityType.$link.");
        }
    }
}
