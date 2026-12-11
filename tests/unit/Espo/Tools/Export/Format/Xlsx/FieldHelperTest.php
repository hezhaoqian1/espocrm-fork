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

namespace tests\unit\Espo\Tools\Export\Format\Xlsx;

use Espo\Core\ORM\Type\FieldType;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\Tools\Export\Format\Xlsx\FieldHelper;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class FieldHelperTest extends TestCase
{
    public function testGetDataReturnsNullInsteadOfThrowingOnInvalidEntitiesFieldsOrMalformedReferences(): void
    {
        $contactDefs = EntityDefs::fromRaw([
            'fields' => [
                'name' => ['type' => FieldType::VARCHAR],
                'accountFullName' => [
                    'type' => FieldType::FOREIGN,
                    'link' => 'account',
                    'field' => ['firstName', ' ', 'lastName'],
                ],
                'ghostField' => [
                    'type' => FieldType::FOREIGN,
                    'link' => 'ghost',
                    'field' => 'name',
                ],
            ],
            'relations' => [
                'account' => ['type' => Entity::BELONGS_TO, 'entity' => 'Account'],
                'ghost' => ['type' => Entity::BELONGS_TO, 'entity' => 'GhostEntity'],
                'parent' => ['type' => Entity::BELONGS_TO_PARENT],
            ],
        ], 'Contact');

        $accountDefs = EntityDefs::fromRaw([
            'fields' => [
                'name' => ['type' => FieldType::VARCHAR],
            ],
        ], 'Account');

        $ormDefs = $this->createMock(Defs::class);
        $ormDefs->method('hasEntity')->willReturnCallback(
            fn (string $type): bool => in_array($type, ['Contact', 'Account'], true)
        );
        $ormDefs->method('getEntity')->willReturnCallback(
            fn (string $type): EntityDefs => match ($type) {
                'Contact' => $contactDefs,
                'Account' => $accountDefs,
                default => throw new RuntimeException("Entity '$type' does not exist."),
            }
        );

        $helper = new FieldHelper($ormDefs);

        // Unknown root entity type -> null, not 500 RuntimeException.
        $this->assertNull($helper->getData('UnknownEntity', 'name'));

        // Nonexistent foreign field -> null, not 500 RuntimeException.
        $this->assertNull($helper->getData('Contact', 'account_nonExistent'));

        // 3-part foreign reference and leading/trailing underscores -> null.
        $this->assertNull($helper->getData('Contact', 'account_name_extra'));
        $this->assertNull($helper->getData('Contact', '_name'));
        $this->assertNull($helper->getData('Contact', 'account_'));

        // belongsToParent relation (no foreignEntityType) -> null.
        $this->assertNull($helper->getData('Contact', 'parent_name'));

        // Foreign relation pointing to missing entity type -> null.
        $this->assertNull($helper->getData('Contact', 'ghost_name'));
        $this->assertNull($helper->getData('Contact', 'ghostField'));

        // FOREIGN field whose 'field' param is an array -> null, not TypeError.
        $this->assertNull($helper->getData('Contact', 'accountFullName'));

        // Valid foreign reference still resolves accurately.
        $valid = $helper->getData('Contact', 'account_name');
        $this->assertNotNull($valid);
        $this->assertSame('Account', $valid->getEntityType());
        $this->assertSame('name', $valid->getField());
        $this->assertSame(FieldType::VARCHAR, $valid->getType());
        $this->assertSame('account', $valid->getLink());
    }
}
