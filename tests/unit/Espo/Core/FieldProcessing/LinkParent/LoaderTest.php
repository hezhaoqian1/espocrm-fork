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

namespace tests\unit\Espo\Core\FieldProcessing\LinkParent;

use Espo\Core\FieldProcessing\LinkParent\Loader;
use Espo\Core\FieldProcessing\Loader\Params;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\Type\FieldType;
use Espo\ORM\Defs as OrmDefs;
use Espo\ORM\Defs\EntityDefs;
use PHPUnit\Framework\TestCase;

class LoaderTest extends TestCase
{
    private Loader $loader;

    protected function setUp(): void
    {
        $entityDefs = EntityDefs::fromRaw([
            'fields' => [
                'name' => [
                    'type' => FieldType::VARCHAR,
                ],
                'parent' => [
                    'type' => FieldType::LINK_PARENT,
                ],
            ],
        ], 'Task');

        $ormDefs = $this->createMock(OrmDefs::class);
        $ormDefs
            ->method('getEntity')
            ->with('Task')
            ->willReturn($entityDefs);

        $this->loader = new Loader($ormDefs);
    }

    /**
     * @return CoreEntity&object{loadedFields: string[]}
     */
    private function createSpyEntity(): CoreEntity
    {
        return new class ('Task', []) extends CoreEntity {
            /** @var string[] */
            public array $loadedFields = [];

            public function loadParentNameField(string $field): void
            {
                $this->loadedFields[] = $field;
            }
        };
    }

    public function testSkipsWhenSelectOmitsParentAttributes(): void
    {
        $entity = $this->createSpyEntity();
        $params = Params::create()->withSelect(['id', 'name']);

        $this->loader->process($entity, $params);

        $this->assertSame([], $entity->loadedFields);
    }

    public function testSkipsWhenSelectIsEmpty(): void
    {
        $entity = $this->createSpyEntity();
        $params = Params::create()->withSelect([]);

        $this->loader->process($entity, $params);

        $this->assertSame([], $entity->loadedFields);
    }

    public function testLoadsWhenSelectIsNull(): void
    {
        $entity = $this->createSpyEntity();
        $params = Params::create();

        $this->loader->process($entity, $params);

        $this->assertSame(['parent'], $entity->loadedFields);
    }

    public function testLoadsWhenSelectHasWildcard(): void
    {
        $entity = $this->createSpyEntity();
        $params = Params::create()->withSelect(['*']);

        $this->loader->process($entity, $params);

        $this->assertSame(['parent'], $entity->loadedFields);
    }

    public function testLoadsWhenSelectHasParentName(): void
    {
        $entity = $this->createSpyEntity();
        $params = Params::create()->withSelect(['id', 'parentName']);

        $this->loader->process($entity, $params);

        $this->assertSame(['parent'], $entity->loadedFields);
    }

    public function testLoadsWhenSelectHasParentId(): void
    {
        $entity = $this->createSpyEntity();
        $params = Params::create()->withSelect(['id', 'parentId']);

        $this->loader->process($entity, $params);

        $this->assertSame(['parent'], $entity->loadedFields);
    }

    public function testLoadsWhenSelectHasParentType(): void
    {
        $entity = $this->createSpyEntity();
        $params = Params::create()->withSelect(['id', 'parentType']);

        $this->loader->process($entity, $params);

        $this->assertSame(['parent'], $entity->loadedFields);
    }
}
