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

namespace tests\unit\Espo\Tools\Stream\RecordService;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Portal\Acl\Table as PortalTable;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\ORM\Defs\AttributeDefs;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\RelationDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Stream\RecordService\NoteHelper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class NoteHelperTest extends TestCase
{
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var FieldUtil&MockObject */
    private FieldUtil $fieldUtil;
    /** @var Config&MockObject */
    private Config $config;
    private NoteHelper $noteHelper;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->fieldUtil = $this->createMock(FieldUtil::class);
        $this->config = $this->createMock(Config::class);

        $this->noteHelper = new NoteHelper(
            $this->entityManager,
            $this->fieldUtil,
        );
        $this->noteHelper->setConfig($this->config);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(null);
        $this->noteHelper->setMetadata($metadata);
    }

    public function testAllowedNamesPopulatedWithLevelAllNarrowsSelectAndDeduplicatesIds(): void
    {
        $was = (object) [
            'contactsIds' => ['c1', 'c2', 'c1', '', null, 123],
            'contactsNames' => (object) ['c1' => 'Stale 1', 'c2' => 'Stale 2', 'c-extra' => 'Stale Leak'],
        ];
        $savedData = null;
        $note = $this->createUpdateNote('Opportunity', 'opp1', $this->createUpdateNoteData(['contacts'], $was), $savedData);

        $this->mockFieldTypes('Opportunity', 'contacts', 'Contact', FieldType::VARCHAR);
        $this->mockMetadata('Opportunity', 'contacts', 'Contact');

        $acl = $this->createAclMock(
            entityType: 'Contact',
            scopeReadAllowed: true,
            readLevel: Table::LEVEL_ALL,
        );
        $this->noteHelper->setAcl($acl);

        $c1 = $this->createRecordEntity('c1', 'Alice Smith');
        $c2 = $this->createRecordEntity('c2', 'Bob Jones');

        $this->mockRepositoryFind(
            foreignEntityType: 'Contact',
            expectedIds: ['c1', 'c2'],
            entities: [$c1, $c2],
            expectNarrowSelect: true,
        );

        $this->noteHelper->prepare($note);

        $this->assertInstanceOf(stdClass::class, $savedData);
        $this->assertEquals(
            (object) ['c1' => 'Alice Smith', 'c2' => 'Bob Jones'],
            $savedData->attributes->was->contactsNames,
        );
        $this->assertFalse(property_exists($savedData->attributes->was->contactsNames, 'c-extra'));
    }

    public function testReadNoClearsStaleNamesWithoutQuery(): void
    {
        $was = (object) [
            'contactsIds' => ['c1'],
            'contactsNames' => (object) ['c1' => 'Secret Contact'],
        ];
        $savedData = null;
        $note = $this->createUpdateNote('Opportunity', 'opp1', $this->createUpdateNoteData(['contacts'], $was), $savedData);

        $this->mockFieldTypes('Opportunity', 'contacts', 'Contact', FieldType::VARCHAR);
        $this->mockMetadata('Opportunity', 'contacts', 'Contact');

        $acl = $this->createAclMock(
            entityType: 'Contact',
            scopeReadAllowed: false,
        );
        $this->noteHelper->setAcl($acl);

        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $this->noteHelper->prepare($note);

        $this->assertInstanceOf(stdClass::class, $savedData);
        $this->assertEquals((object) [], $savedData->attributes->was->contactsNames);
    }

    public function testRowLevelReadOwnReturnsPartialNamesAndClearsStaleWithoutNarrowingSelect(): void
    {
        $was = (object) [
            'contactsIds' => ['c-own', 'c-other'],
            'contactsNames' => (object) [
                'c-own' => 'Old Own Name',
                'c-other' => 'Secret Other Name',
            ],
        ];
        $savedData = null;
        $note = $this->createUpdateNote('Opportunity', 'opp1', $this->createUpdateNoteData(['contacts'], $was), $savedData);

        $this->mockFieldTypes('Opportunity', 'contacts', 'Contact', FieldType::VARCHAR);
        $this->mockMetadata('Opportunity', 'contacts', 'Contact');

        $cOwn = $this->createRecordEntity('c-own', 'Own Contact');
        $cOther = $this->createRecordEntity('c-other', 'Secret Other Contact');

        $acl = $this->createAclMock(
            entityType: 'Contact',
            scopeReadAllowed: true,
            readLevel: Table::LEVEL_OWN,
            deniedEntities: [$cOther],
        );
        $this->noteHelper->setAcl($acl);

        // LEVEL_OWN must NOT narrow SELECT to [id, name] because tryCheck($entity) requires owner/team/account attrs.
        $this->mockRepositoryFind(
            foreignEntityType: 'Contact',
            expectedIds: ['c-own', 'c-other'],
            entities: [$cOwn, $cOther],
            expectNarrowSelect: false,
        );

        $this->noteHelper->prepare($note);

        $this->assertInstanceOf(stdClass::class, $savedData);
        $this->assertEquals((object) ['c-own' => 'Own Contact'], $savedData->attributes->was->contactsNames);
        $this->assertFalse(property_exists($savedData->attributes->was->contactsNames, 'c-other'));
    }

    public function testForbiddenForeignNameAttributeOrFieldClearsStaleNamesWithoutQuery(): void
    {
        $cases = [
            ['forbiddenFields' => [], 'forbiddenAttrs' => [Field::NAME, 'firstName', 'lastName'], 'deniedFields' => []],
            ['forbiddenFields' => [Field::NAME], 'forbiddenAttrs' => [], 'deniedFields' => []],
            ['forbiddenFields' => [], 'forbiddenAttrs' => [], 'deniedFields' => [Field::NAME]],
        ];

        foreach ($cases as $case) {
            $this->setUp();

            $was = (object) [
                'contactsIds' => ['c1'],
                'contactsNames' => (object) ['c1' => 'Hidden Name'],
            ];
            $savedData = null;
            $note = $this->createUpdateNote('Opportunity', 'opp1', $this->createUpdateNoteData(['contacts'], $was), $savedData);

            $this->mockFieldTypes('Opportunity', 'contacts', 'Contact', FieldType::VARCHAR);
            $this->mockMetadata('Opportunity', 'contacts', 'Contact');

            $acl = $this->createAclMock(
                entityType: 'Contact',
                scopeReadAllowed: true,
                forbiddenFields: $case['forbiddenFields'],
                forbiddenAttrs: $case['forbiddenAttrs'],
                deniedFields: $case['deniedFields'],
            );
            $this->noteHelper->setAcl($acl);
            $this->entityManager->expects($this->never())->method('getRDBRepository');

            $this->noteHelper->prepare($note);

            $this->assertInstanceOf(stdClass::class, $savedData);
            $this->assertEquals((object) [], $savedData->attributes->was->contactsNames);
        }
    }

    public function testPersonNamePartsAclHonorsPersonNameFormatConfig(): void
    {
        // 1. Default format (not firstLast/lastFirst): forbidding middleName denies name population.
        $was1 = (object) [
            'contactsIds' => ['c1'],
            'contactsNames' => (object) ['c1' => 'Hidden Person'],
        ];
        $saved1 = null;
        $note1 = $this->createUpdateNote('Opportunity', 'opp1', $this->createUpdateNoteData(['contacts'], $was1), $saved1);

        $this->config->method('get')->with('personNameFormat')->willReturn('firstMiddleLast');
        $this->mockFieldTypes('Opportunity', 'contacts', 'Contact', FieldType::PERSON_NAME);
        $this->mockMetadata('Opportunity', 'contacts', 'Contact');

        $acl1 = $this->createAclMock(
            entityType: 'Contact',
            scopeReadAllowed: true,
            deniedFields: ['middleName'],
        );
        $this->noteHelper->setAcl($acl1);
        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $this->noteHelper->prepare($note1);

        $this->assertInstanceOf(stdClass::class, $saved1);
        $this->assertEquals((object) [], $saved1->attributes->was->contactsNames);

        // 2. firstLast format: forbidding middleName is allowed, while forbidding lastName denies.
        $this->setUp();

        $was2 = (object) [
            'contactsIds' => ['c1'],
            'contactsNames' => (object) ['c1' => 'Stale Name'],
        ];
        $saved2 = null;
        $note2 = $this->createUpdateNote('Opportunity', 'opp1', $this->createUpdateNoteData(['contacts'], $was2), $saved2);

        $this->config->method('get')->with('personNameFormat')->willReturn('firstLast');
        $this->mockFieldTypes('Opportunity', 'contacts', 'Contact', FieldType::PERSON_NAME);
        $this->mockMetadata('Opportunity', 'contacts', 'Contact');

        $acl2 = $this->createAclMock(
            entityType: 'Contact',
            scopeReadAllowed: true,
            readLevel: Table::LEVEL_ALL,
            deniedFields: ['middleName'],
        );
        $this->noteHelper->setAcl($acl2);
        $this->mockRepositoryFind('Contact', ['c1'], [$this->createRecordEntity('c1', 'Alice Smith')], expectNarrowSelect: true);

        $this->noteHelper->prepare($note2);

        $this->assertInstanceOf(stdClass::class, $saved2);
        $this->assertEquals((object) ['c1' => 'Alice Smith'], $saved2->attributes->was->contactsNames);
    }

    public function testEmailForeignEntityRequiresSubjectReadAcl(): void
    {
        $was = (object) [
            'emailsIds' => ['e1'],
            'emailsNames' => (object) ['e1' => 'Confidential Subject'],
        ];
        $savedData = null;
        $note = $this->createUpdateNote('Case', 'case1', $this->createUpdateNoteData(['emails'], $was), $savedData);

        $this->mockFieldTypes('Case', 'emails', Email::ENTITY_TYPE, FieldType::VARCHAR);
        $this->mockMetadata('Case', 'emails', Email::ENTITY_TYPE);

        $acl = $this->createAclMock(
            entityType: Email::ENTITY_TYPE,
            scopeReadAllowed: true,
            deniedFields: ['subject'],
        );
        $this->noteHelper->setAcl($acl);
        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $this->noteHelper->prepare($note);

        $this->assertInstanceOf(stdClass::class, $savedData);
        $this->assertEquals((object) [], $savedData->attributes->was->emailsNames);
    }

    public function testExplicitAclParameterOverridesInjectedAcl(): void
    {
        $was = (object) [
            'contactsIds' => ['c-portal', 'c-other'],
            'contactsNames' => (object) ['c-other' => 'Leaked Secret'],
        ];
        $savedData = null;
        $note = $this->createUpdateNote('Case', 'case1', $this->createUpdateNoteData(['contacts'], $was), $savedData);

        $this->mockFieldTypes('Case', 'contacts', 'Contact', FieldType::VARCHAR);
        $this->mockMetadata('Case', 'contacts', 'Contact');

        $injectedAcl = $this->createMock(Acl::class);
        $injectedAcl->expects($this->never())->method('tryCheck');
        $this->noteHelper->setAcl($injectedAcl);

        $cPortal = $this->createRecordEntity('c-portal', 'Portal Contact');
        $cOther = $this->createRecordEntity('c-other', 'Other Contact');

        $explicitPortalAcl = $this->createAclMock(
            entityType: 'Contact',
            scopeReadAllowed: true,
            readLevel: PortalTable::LEVEL_ACCOUNT,
            deniedEntities: [$cOther],
        );

        $this->mockRepositoryFind(
            foreignEntityType: 'Contact',
            expectedIds: ['c-portal', 'c-other'],
            entities: [$cPortal, $cOther],
            expectNarrowSelect: false,
        );

        $this->noteHelper->prepare($note, $explicitPortalAcl);

        $this->assertInstanceOf(stdClass::class, $savedData);
        $this->assertEquals((object) ['c-portal' => 'Portal Contact'], $savedData->attributes->was->contactsNames);
        $this->assertFalse(property_exists($savedData->attributes->was->contactsNames, 'c-other'));
    }

    public function testMissingAclFailsClosedAndClearsStaleNamesWithoutQuery(): void
    {
        $was = (object) [
            'contactsIds' => ['c1'],
            'contactsNames' => (object) ['c1' => 'Stale Secret'],
        ];
        $savedData = null;
        $note = $this->createUpdateNote('Case', 'case1', $this->createUpdateNoteData(['contacts'], $was), $savedData);

        $this->mockFieldTypes('Case', 'contacts', 'Contact', FieldType::VARCHAR);
        $this->mockMetadata('Case', 'contacts', 'Contact');

        // Neither setAcl() nor explicit $acl passed -> must fail closed and scrub stale names.
        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $this->noteHelper->prepare($note);

        $this->assertInstanceOf(stdClass::class, $savedData);
        $this->assertEquals((object) [], $savedData->attributes->was->contactsNames);
    }

    public function testEmptyAndMalformedArrayIdsClearStaleNamesWithoutQuery(): void
    {
        $cases = [
            [],
            ['', null, 123, []],
        ];

        foreach ($cases as $ids) {
            $this->setUp();

            $was = (object) [
                'contactsIds' => $ids,
                'contactsNames' => (object) ['c1' => 'Stale Secret'],
            ];
            $savedData = null;
            $note = $this->createUpdateNote('Opportunity', 'opp1', $this->createUpdateNoteData(['contacts'], $was), $savedData);

            $this->mockFieldTypes('Opportunity', 'contacts', 'Contact', FieldType::VARCHAR);
            $this->mockMetadata('Opportunity', 'contacts', 'Contact');

            $acl = $this->createAclMock('Contact', scopeReadAllowed: true);
            $this->noteHelper->setAcl($acl);

            $this->entityManager->expects($this->never())->method('getRDBRepository');

            $this->noteHelper->prepare($note);

            $this->assertInstanceOf(stdClass::class, $savedData);
            $this->assertEquals((object) [], $savedData->attributes->was->contactsNames);
        }
    }

    public function testNonArrayIdsAndMissingForeignRelationDoNotQueryOrInjectNamesProperty(): void
    {
        // 1. Non-array IDs without existing contactsNames property.
        $was = (object) [
            'contactsIds' => null,
        ];
        $savedData = null;
        $note = $this->createUpdateNote('Opportunity', 'opp1', $this->createUpdateNoteData(['contacts'], $was), $savedData);

        $this->fieldUtil->method('getFieldType')->with('Opportunity', 'contacts')->willReturn(FieldType::LINK_MULTIPLE);
        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $this->noteHelper->prepare($note);

        $this->assertInstanceOf(stdClass::class, $savedData);
        $this->assertFalse(property_exists($savedData->attributes->was, 'contactsNames'));

        // 2. Missing foreign entity type in relation defs.
        $this->setUp();

        $was2 = (object) [
            'contactsIds' => ['c1'],
        ];
        $savedData2 = null;
        $note2 = $this->createUpdateNote('Opportunity', 'opp1', $this->createUpdateNoteData(['contacts'], $was2), $savedData2);

        $this->fieldUtil->method('getFieldType')->with('Opportunity', 'contacts')->willReturn(FieldType::LINK_MULTIPLE);
        $this->mockMetadata('Opportunity', 'contacts', null);
        $this->entityManager->expects($this->never())->method('getRDBRepository');

        $this->noteHelper->prepare($note2);

        $this->assertInstanceOf(stdClass::class, $savedData2);
        $this->assertFalse(property_exists($savedData2->attributes->was, 'contactsNames'));
    }

    public function testNoLinkMultipleMissingParentNullWasOrNonUpdateDoesNotCallSetData(): void
    {
        // 1. Non-LINK_MULTIPLE field.
        $saved1 = null;
        $note1 = $this->createUpdateNote(
            'Opportunity',
            'opp1',
            $this->createUpdateNoteData(['stage'], (object) ['stage' => 'Prospecting']),
            $saved1,
            expectSetDataCount: 0,
        );
        $this->fieldUtil->method('getFieldType')->with('Opportunity', 'stage')->willReturn(FieldType::ENUM);
        $this->entityManager->expects($this->never())->method('getRDBRepository');
        $this->noteHelper->prepare($note1);
        $this->assertNull($saved1);

        // 2. Missing parentId.
        $this->setUp();
        $saved2 = null;
        $note2 = $this->createUpdateNote(
            'Opportunity',
            null,
            $this->createUpdateNoteData(['contacts'], (object) ['contactsIds' => ['c1']]),
            $saved2,
            expectSetDataCount: 0,
        );
        $this->entityManager->expects($this->never())->method('getRDBRepository');
        $this->noteHelper->prepare($note2);
        $this->assertNull($saved2);

        // 3. was is null.
        $this->setUp();
        $saved3 = null;
        $data3 = (object) [
            'fields' => ['contacts'],
            'attributes' => (object) [
                'was' => null,
                'became' => (object) ['contactsIds' => ['c1']],
            ],
        ];
        $note3 = $this->createUpdateNote('Opportunity', 'opp1', $data3, $saved3, expectSetDataCount: 0);
        $this->entityManager->expects($this->never())->method('getRDBRepository');
        $this->noteHelper->prepare($note3);
        $this->assertNull($saved3);

        // 4. Non-TYPE_UPDATE note.
        $this->setUp();
        $postNote = $this->createMock(Note::class);
        $postNote->method('getType')->willReturn(Note::TYPE_POST);
        $postNote->expects($this->never())->method('getData');
        $postNote->expects($this->never())->method('setData');
        $this->entityManager->expects($this->never())->method('getRDBRepository');
        $this->noteHelper->prepare($postNote);
    }

    /**
     * @param string[] $fields
     */
    private function createUpdateNoteData(array $fields, stdClass $was, ?stdClass $became = null): stdClass
    {
        return (object) [
            'fields' => $fields,
            'attributes' => (object) [
                'was' => $was,
                'became' => $became ?? (object) [],
            ],
        ];
    }

    private function createUpdateNote(
        string $parentType,
        ?string $parentId,
        stdClass $initialData,
        ?stdClass &$savedData,
        int $expectSetDataCount = 1,
    ): Note {
        $currentData = $initialData;

        $note = $this->createMock(Note::class);
        $note->method('getType')->willReturn(Note::TYPE_UPDATE);
        $note->method('getParentType')->willReturn($parentType);
        $note->method('getParentId')->willReturn($parentId);
        // Deep-clone like BaseEntity::getFromContainer() so tests fail if setData() is omitted.
        $note->method('getData')->willReturnCallback(
            static function () use (&$currentData): stdClass {
                /** @var stdClass */
                return unserialize(serialize($currentData));
            }
        );
        $note->expects($this->exactly($expectSetDataCount))
            ->method('setData')
            ->willReturnCallback(
                static function (mixed $data) use (&$currentData, &$savedData, $note): Note {
                    $cloned = unserialize(serialize($data));
                    $currentData = $cloned;
                    $savedData = $cloned;

                    return $note;
                }
            );

        return $note;
    }

    private function mockFieldTypes(
        string $parentType,
        string $field,
        string $foreignEntityType,
        string $foreignNameFieldType,
    ): void {
        $this->fieldUtil->method('getFieldType')->willReturnCallback(
            static function (string $entityType, string $fieldName) use (
                $parentType,
                $field,
                $foreignEntityType,
                $foreignNameFieldType,
            ): ?string {
                if ($entityType === $parentType && $fieldName === $field) {
                    return FieldType::LINK_MULTIPLE;
                }

                if ($entityType === $foreignEntityType && $fieldName === Field::NAME) {
                    return $foreignNameFieldType;
                }

                return null;
            }
        );
    }

    private function mockMetadata(string $entityType, string $field, ?string $foreignEntityType): void
    {
        $relationDefs = null;

        if ($foreignEntityType !== null) {
            $relationDefs = $this->createMock(RelationDefs::class);
            $relationDefs->method('tryGetForeignEntityType')->willReturn($foreignEntityType);
        }

        $parentEntityDefs = $this->createMock(EntityDefs::class);
        $parentEntityDefs->method('tryGetRelation')->with($field)->willReturn($relationDefs);

        $defs = $this->createMock(Defs::class);
        $foreignEntityDefs = null;

        if ($foreignEntityType !== null) {
            $nameAttrDefs = $this->createMock(AttributeDefs::class);
            $nameAttrDefs->method('isNotStorable')->willReturn(false);

            $foreignEntityDefs = $this->createMock(EntityDefs::class);
            $foreignEntityDefs->method('hasAttribute')->with(Field::NAME)->willReturn(true);
            $foreignEntityDefs->method('getAttribute')->with(Field::NAME)->willReturn($nameAttrDefs);
        }

        $defs->method('hasEntity')->willReturnCallback(
            static fn (string $type): bool => $type === $entityType || ($foreignEntityType !== null && $type === $foreignEntityType)
        );
        $defs->method('getEntity')->willReturnCallback(
            static function (string $type) use ($entityType, $parentEntityDefs, $foreignEntityType, $foreignEntityDefs): EntityDefs {
                if ($type === $entityType) {
                    return $parentEntityDefs;
                }

                if ($foreignEntityType !== null && $type === $foreignEntityType && $foreignEntityDefs !== null) {
                    return $foreignEntityDefs;
                }

                return $parentEntityDefs;
            }
        );

        $this->entityManager->method('getDefs')->willReturn($defs);
    }

    /**
     * @param string[] $forbiddenFields
     * @param string[] $forbiddenAttrs
     * @param string[] $deniedFields
     * @param Entity[] $deniedEntities
     * @return Acl&MockObject
     */
    private function createAclMock(
        string $entityType,
        bool $scopeReadAllowed,
        string $readLevel = Table::LEVEL_ALL,
        array $forbiddenFields = [],
        array $forbiddenAttrs = [],
        array $deniedFields = [],
        array $deniedEntities = [],
    ): Acl {
        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturnCallback(
            static function (mixed $subject, ?string $action = null) use (
                $entityType,
                $scopeReadAllowed,
                $deniedEntities,
            ): bool {
                if ($subject === $entityType) {
                    return $scopeReadAllowed;
                }

                if ($subject instanceof Entity) {
                    return !in_array($subject, $deniedEntities, true);
                }

                return true;
            }
        );
        $acl->method('getLevel')->with($entityType, Table::ACTION_READ)->willReturn($readLevel);
        $acl->method('getScopeForbiddenFieldList')->with($entityType, Table::ACTION_READ)->willReturn($forbiddenFields);
        $acl->method('getScopeForbiddenAttributeList')->with($entityType, Table::ACTION_READ)->willReturn($forbiddenAttrs);
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, ?string $action = null): bool =>
                !($scope === $entityType && in_array($field, $deniedFields, true))
        );

        return $acl;
    }

    /**
     * @param string[] $expectedIds
     * @param Entity[] $entities
     */
    private function mockRepositoryFind(
        string $foreignEntityType,
        array $expectedIds,
        array $entities,
        bool $expectNarrowSelect,
    ): void {
        $collection = new EntityCollection($entities, $foreignEntityType);

        $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);

        if ($expectNarrowSelect) {
            $rdbSelectBuilder->expects($this->once())
                ->method('select')
                ->with([Attribute::ID, Field::NAME])
                ->willReturnSelf();
        } else {
            $rdbSelectBuilder->expects($this->never())->method('select');
        }

        $rdbSelectBuilder->expects($this->once())
            ->method('find')
            ->willReturn($collection);

        $repository = $this->createMock(RDBRepository::class);
        $repository->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => $expectedIds])
            ->willReturn($rdbSelectBuilder);

        $this->entityManager->expects($this->once())
            ->method('getRDBRepository')
            ->with($foreignEntityType)
            ->willReturn($repository);
    }

    private function createRecordEntity(string $id, string $name): Entity
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getId')->willReturn($id);
        $entity->method('get')->with(Field::NAME)->willReturn($name);

        return $entity;
    }
}
