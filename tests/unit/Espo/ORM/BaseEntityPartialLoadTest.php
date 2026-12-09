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

namespace tests\unit\Espo\ORM;

use Espo\ORM\BaseEntity;
use Espo\ORM\DataLoader\Loader;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Entity;
use PHPUnit\Framework\TestCase;

class BaseEntityPartialLoadTest extends TestCase
{
    /**
     * @return array{BaseEntity, object{loadCount: int}}
     */
    private function createPartiallyLoadedEntity(): array
    {
        $spy = new class implements Loader {
            public int $loadCount = 0;

            public function load(Entity $entity, array $clearedMap): void
            {
                $this->loadCount++;

                if (!$entity->hasFetched('description')) {
                    $entity->setFetched('description', 'Loaded description');
                }

                if (!$entity->has('description') && !($clearedMap['description'] ?? false)) {
                    $entity->set('description', 'Loaded description');
                }

                if (!$entity->hasFetched('assignedUserName')) {
                    $entity->setFetched('assignedUserName', 'Admin');
                }

                if (!$entity->has('assignedUserName') && !($clearedMap['assignedUserName'] ?? false)) {
                    $entity->set('assignedUserName', 'Admin');
                }

                if (!$entity->hasFetched('name')) {
                    $entity->setFetched('name', 'John Doe');
                }

                if (!$entity->has('name') && !($clearedMap['name'] ?? false)) {
                    $entity->set('name', 'John Doe');
                }

                if (!$entity->hasFetched('dbSourceAttr')) {
                    $entity->setFetched('dbSourceAttr', 'db-val');
                }

                if (!$entity->has('dbSourceAttr') && !($clearedMap['dbSourceAttr'] ?? false)) {
                    $entity->set('dbSourceAttr', 'db-val');
                }
            }
        };

        $defs = [
            'attributes' => [
                'id' => [
                    AttributeParam::TYPE => Entity::ID,
                ],
                'description' => [
                    AttributeParam::TYPE => Entity::TEXT,
                ],
                'teamsIds' => [
                    AttributeParam::TYPE => Entity::JSON_ARRAY,
                    AttributeParam::NOT_STORABLE => true,
                ],
                'parentName' => [
                    AttributeParam::TYPE => Entity::VARCHAR,
                    AttributeParam::NOT_STORABLE => true,
                ],
                'noSelectAttr' => [
                    AttributeParam::TYPE => Entity::VARCHAR,
                    'noSelect' => true,
                ],
                'customSourceAttr' => [
                    AttributeParam::TYPE => Entity::VARCHAR,
                    'source' => 'custom',
                ],
                'noTypeAttr' => [],
                'dbSourceAttr' => [
                    AttributeParam::TYPE => Entity::VARCHAR,
                    'source' => 'db',
                ],
                'assignedUserName' => [
                    AttributeParam::TYPE => Entity::FOREIGN,
                    AttributeParam::NOT_STORABLE => true,
                    AttributeParam::RELATION => 'assignedUser',
                    AttributeParam::FOREIGN => 'name',
                ],
                'name' => [
                    AttributeParam::TYPE => Entity::VARCHAR,
                    AttributeParam::NOT_STORABLE => true,
                    'select' => [
                        'select' => "CONCAT(first_name, ' ', last_name)",
                    ],
                ],
            ],
        ];

        $entity = new BaseEntity('Test', $defs, loader: $spy);
        $entity->set('id', 'test-id-1');
        $entity->setAsFetched();
        $entity->setAsPartiallyLoaded();

        return [$entity, $spy];
    }

    public function testNonSelectableAttributesDoNotTriggerFullLoad(): void
    {
        $nonSelectableAttributes = [
            'teamsIds',
            'parentName',
            'noSelectAttr',
            'customSourceAttr',
            'noTypeAttr',
            'nonExistentAttr',
        ];

        foreach ($nonSelectableAttributes as $attribute) {
            [$entity, $spy] = $this->createPartiallyLoadedEntity();

            $this->assertFalse($entity->has($attribute), "has('$attribute')");
            $this->assertNull($entity->get($attribute), "get('$attribute')");
            $this->assertFalse($entity->hasFetched($attribute), "hasFetched('$attribute')");
            $this->assertNull($entity->getFetched($attribute), "getFetched('$attribute')");

            $this->assertSame(0, $spy->loadCount, "Expected 0 loads for '$attribute'");
            $this->assertTrue($entity->isPartiallyLoaded(), "Expected partial state preserved for '$attribute'");
        }
    }

    public function testHasFetchedOnNonSelectableAttributeDoesNotTriggerFullLoad(): void
    {
        [$entity, $spy] = $this->createPartiallyLoadedEntity();

        $this->assertFalse($entity->hasFetched('teamsIds'));
        $this->assertNull($entity->getFetched('teamsIds'));
        $this->assertSame(0, $spy->loadCount);
        $this->assertTrue($entity->isPartiallyLoaded());
    }

    public function testStorableAttributeTriggersFullLoad(): void
    {
        [$entity, $spy] = $this->createPartiallyLoadedEntity();

        $this->assertSame('Loaded description', $entity->get('description'));
        $this->assertSame(1, $spy->loadCount);
        $this->assertFalse($entity->isPartiallyLoaded());
    }

    public function testStorableAttributeFetchedTriggersFullLoad(): void
    {
        [$entity, $spy] = $this->createPartiallyLoadedEntity();

        $this->assertTrue($entity->hasFetched('description'));
        $this->assertSame('Loaded description', $entity->getFetched('description'));
        $this->assertSame(1, $spy->loadCount);
        $this->assertFalse($entity->isPartiallyLoaded());
    }

    public function testDbSourceAttributeTriggersFullLoad(): void
    {
        [$entity, $spy] = $this->createPartiallyLoadedEntity();

        $this->assertSame('db-val', $entity->get('dbSourceAttr'));
        $this->assertSame(1, $spy->loadCount);
        $this->assertFalse($entity->isPartiallyLoaded());
    }

    public function testForeignAttributeTriggersFullLoad(): void
    {
        [$entity, $spy] = $this->createPartiallyLoadedEntity();

        $this->assertSame('Admin', $entity->get('assignedUserName'));
        $this->assertSame(1, $spy->loadCount);
        $this->assertFalse($entity->isPartiallyLoaded());
    }

    public function testNotStorableAttributeWithSelectParamTriggersFullLoad(): void
    {
        [$entity, $spy] = $this->createPartiallyLoadedEntity();

        $this->assertSame('John Doe', $entity->get('name'));
        $this->assertSame(1, $spy->loadCount);
        $this->assertFalse($entity->isPartiallyLoaded());
    }
}
