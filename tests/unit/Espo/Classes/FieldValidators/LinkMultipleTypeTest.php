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

namespace tests\unit\Espo\Classes\FieldValidators;

use Espo\Classes\FieldValidators\Common\LinkMultiple\CascadingSelect;
use Espo\Classes\FieldValidators\LinkMultipleType;
use Espo\Core\Field\LinkMultiple;
use Espo\Core\FieldValidation\Validator\Data;
use Espo\Core\FieldValidation\Validator\Failure;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Value\ValueAccessor;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Tools\DynamicLogic\CascadingFields\Item;
use Espo\Tools\DynamicLogic\CascadingFields\ItemsProvider;
use Espo\Tools\DynamicLogic\CascadingFields\ValidationHelper;
use PHPUnit\Framework\TestCase;

class LinkMultipleTypeTest extends TestCase
{
    public function testCheckPatternValidatesColumnsKeysAndRejectsNonStdClass(): void
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['app', 'regExpPatterns', 'id', 'pattern'])
            ->willReturn('[a-zA-Z0-9]+');

        $defs = $this->createMock(Defs::class);

        // Two-arg constructor BC must still work.
        $validator = new LinkMultipleType($metadata, $defs);

        $entityBadKey = $this->createStubEntity([
            'accountsColumns' => (object) ['../bad-id!' => (object) ['role' => 'CEO']],
        ]);
        $this->assertFalse(
            $validator->checkPattern($entityBadKey, 'accounts'),
            'checkPattern() must reject invalid ID keys supplied via {field}Columns when {field}Ids is omitted.'
        );

        $entityNumericKey = $this->createStubEntity([
            'accountsColumns' => (object) ['123' => (object) ['role' => 'CEO']],
        ]);
        $this->assertTrue(
            $validator->checkPattern($entityNumericKey, 'accounts'),
            'checkPattern() must accept valid numeric string keys in {field}Columns.'
        );

        $entityBadType = $this->createStubEntity([
            'accountsColumns' => 'not-an-object',
        ], rawAttributeTypes: true);
        $this->assertFalse(
            $validator->checkPattern($entityBadType, 'accounts'),
            'checkPattern() must reject non-stdClass {field}Columns.'
        );
    }

    public function testCheckColumnsValidRejectsNonStdClassWithoutTypeError(): void
    {
        $metadata = $this->createMock(Metadata::class);
        $defs = $this->createMock(Defs::class);
        $validator = new LinkMultipleType($metadata, $defs);

        $this->assertFalse(
            $validator->rawCheckColumnsValid((object) ['accountsColumns' => 'not-an-object'], 'accounts'),
            'rawCheckColumnsValid() must reject non-stdClass {field}Columns in raw API payload.'
        );
        $this->assertFalse(
            $validator->rawCheckColumnsValid((object) ['accountsColumns' => ['acc1']], 'accounts'),
            'rawCheckColumnsValid() must reject non-empty list arrays.'
        );
        $this->assertTrue(
            $validator->rawCheckColumnsValid((object) ['accountsColumns' => []], 'accounts'),
            'rawCheckColumnsValid() must preserve 10.1.4 BC for empty JSON arrays [].'
        );
        $this->assertTrue(
            $validator->rawCheckColumnsValid((object) ['accountsColumns' => ['acc1' => ['role' => 'CEO']]], 'accounts'),
            'rawCheckColumnsValid() must preserve 10.1.4 BC for associative PHP arrays.'
        );

        $emptyKeyEntity = $this->createStubEntity([
            'accountsColumns' => (object) ['' => (object) ['role' => 'CEO']],
        ], isNew: true);
        $this->assertFalse(
            $validator->checkRequired($emptyKeyEntity, 'accounts'),
            'checkRequired() must not accept empty-string ID keys in {field}Columns.'
        );

        $entity = $this->createStubEntity([
            'accountsColumns' => 'not-an-object',
        ], rawAttributeTypes: true);

        $defs->method('getEntity')->willReturn($this->createMock(EntityDefs::class));

        $result = null;
        try {
            $result = $validator->checkColumnsValid($entity, 'accounts');
        } catch (\Throwable $e) {
            $result = get_class($e) . ': ' . $e->getMessage();
        }

        $this->assertFalse(
            $result,
            'checkColumnsValid() must return false instead of throwing TypeError on non-stdClass {field}Columns.'
        );
    }

    public function testCheckMaxCountEnforcesLimitOnColumnsOnlyPayload(): void
    {
        $metadata = $this->createMock(Metadata::class);
        $defs = $this->createMock(Defs::class);

        $validator = new LinkMultipleType($metadata, $defs);

        $newEntity = $this->createStubEntity([
            'accountsColumns' => (object) [
                'a1' => (object) ['role' => 'CEO'],
                'a2' => (object) ['role' => 'CTO'],
            ],
        ], isNew: true);

        $this->assertFalse(
            $validator->checkMaxCount($newEntity, 'accounts', 1),
            'checkMaxCount() must enforce maxCount when {field}Ids is omitted and {field}Columns is supplied.'
        );
    }

    public function testCascadingSelectValidatesColumnsKeysWithoutMutatingIds(): void
    {
        $entity = $this->createStubEntity([
            'accountsColumns' => (object) ['forbiddenAcc' => (object) ['role' => 'CEO']],
        ], isNew: true, entityType: 'Contact');

        $relationDefs = $this->createMock(RelationDefs::class);
        $relationDefs->method('tryGetForeignEntityType')->willReturn('Account');

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('tryGetRelation')->with('accounts')->willReturn($relationDefs);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Contact')->willReturn($entityDefs);

        $foreignEntity = $this->createStubEntity(['id' => 'forbiddenAcc'], isNew: false, entityType: 'Account');

        $collection = new EntityCollection([$foreignEntity]);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('find')->willReturn($collection);

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('where')
            ->with(['id' => ['forbiddenAcc']])
            ->willReturn($selectBuilder);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepository')->with('Account')->willReturn($repo);

        $item = $this->createMock(Item::class);
        $itemsProvider = $this->createMock(ItemsProvider::class);
        $itemsProvider->method('get')->with('Contact', 'accounts')->willReturn([$item]);

        $expectedFailure = Failure::create();
        $helper = $this->createMock(ValidationHelper::class);
        $helper->method('validateItem')
            ->with($entity, $foreignEntity, $item)
            ->willReturn($expectedFailure);

        $validator = new CascadingSelect($em, $defs, $helper, $itemsProvider);
        $failure = $validator->validate($entity, 'accounts', new Data((object) []));

        $this->assertSame(
            $expectedFailure,
            $failure,
            'CascadingSelect must validate foreign IDs passed via {field}Columns when {field}Ids is omitted.'
        );
        $this->assertFalse(
            $entity->has('accountsIds'),
            'CascadingSelect must not populate accountsIds on entity when only accountsColumns was supplied.'
        );
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createStubEntity(
        array $values,
        bool $isNew = true,
        string $entityType = 'Contact',
        bool $rawAttributeTypes = false,
    ): CoreEntity {
        $attributes = $rawAttributeTypes ? [
            'id' => ['type' => 'id'],
            'accountsIds' => ['notStorable' => true],
            'accountsColumns' => ['notStorable' => true],
        ] : [
            'id' => ['type' => 'id'],
            'accountsIds' => ['type' => 'jsonArray', 'notStorable' => true],
            'accountsColumns' => ['type' => 'jsonObject', 'notStorable' => true],
        ];

        $valueAccessor = $this->createMock(ValueAccessor::class);
        $valueAccessor->method('get')->willReturn(new LinkMultiple([]));
        $valueAccessorFactory = $this->createMock(ValueAccessorFactory::class);
        $valueAccessorFactory->method('create')->willReturn($valueAccessor);

        $entity = new CoreEntity($entityType, [
            'attributes' => $attributes,
        ], null, $valueAccessorFactory);

        foreach ($values as $key => $val) {
            $entity->set($key, $val);
        }

        if (!$isNew) {
            $entity->setAsNotNew();
        }

        return $entity;
    }
}
