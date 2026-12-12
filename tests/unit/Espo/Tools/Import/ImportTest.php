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

namespace tests\unit\Espo\Tools\Import;

use Closure;
use Espo\Core\Acl;
use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentCheckerHelper;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\AclManager;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\Access\LinkCheck;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\EmailAddress;
use Espo\Entities\Import as ImportEntity;
use Espo\Entities\ImportEntity as ImportEntityEntity;
use Espo\Entities\ImportError;
use Espo\Entities\PhoneNumber;
use Espo\Entities\User;
use Espo\ORM\Collection;
use Espo\ORM\Defs\AttributeDefs;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Defs\FieldDefs;
use Espo\ORM\Defs\Params\AttributeParam;
use Espo\ORM\Defs\Params\RelationParam;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Mapper\Mapper;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Delete;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\Update;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Import\CsvRowReader;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Params;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Throwable;

class ImportTest extends TestCase
{
    /**
     * @param array<string, mixed> $overrides
     */
    private function createImport(array $overrides = []): Import
    {
        return new Import(
            $overrides['aclManager'] ?? $this->createMock(AclManager::class),
            $overrides['entityManager'] ?? $this->createMock(EntityManager::class),
            $overrides['metadata'] ?? $this->createMock(Metadata::class),
            $overrides['user'] ?? $this->createMock(User::class),
            $overrides['fileStorageManager'] ?? $this->createMock(FileStorageManager::class),
            $overrides['recordServiceContainer'] ?? $this->createMock(RecordServiceContainer::class),
            $overrides['jobSchedulerFactory'] ?? $this->createMock(JobSchedulerFactory::class),
            $overrides['log'] ?? $this->createMock(Log::class),
            $overrides['fieldValidationManager'] ?? $this->createMock(FieldValidationManager::class),
            $overrides['phoneNumberSanitizer'] ?? $this->createMock(PhoneNumberSanitizer::class),
            $overrides['currencyConfig'] ?? $this->createMock(CurrencyConfig::class),
            $overrides['systemRestriction'] ?? $this->createMock(SystemRestriction::class),
            $overrides['assignmentCheckerManager'] ?? $this->createMock(AssignmentCheckerManager::class),
            $overrides['assignmentCheckerHelper'] ?? $this->createMock(AssignmentCheckerHelper::class),
            $overrides['injectableFactory'] ?? $this->createMock(InjectableFactory::class),
            $overrides['selectBuilderFactory'] ?? $this->createSelectBuilderFactoryMock(),
        );
    }

    private function createSelectBuilderFactoryMock(): SelectBuilderFactory
    {
        $selectQuery = $this->createMock(Select::class);

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('forUser')->willReturnSelf();
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->method('build')->willReturn($selectQuery);

        $factory = $this->createMock(SelectBuilderFactory::class);
        $factory->method('create')->willReturn($selectBuilder);

        return $factory;
    }

    /**
     * @return list<string[]>
     */
    private function parseAllCsvRows(
        Import $import,
        string $csv,
        string $separator = ',',
        string $enclosure = '"',
        ?int &$finalOffset = null,
    ): array {
        $prepared = CsvRowReader::prepareContents($csv);
        $length = strlen($prepared);
        $offset = 0;

        $rows = [];

        while (
            ($row = CsvRowReader::readRow($prepared, $offset, $length, $separator, $enclosure)) !== null
        ) {
            $rows[] = $row;
        }

        $finalOffset = $offset;

        return $rows;
    }

    public function testReadCsvRowLineEndingsCrlfAndCr(): void
    {
        $import = $this->createImport();

        $rowsCrlf = $this->parseAllCsvRows($import, "a,b\r\nc,d\r\ne,f\r\n");
        $this->assertSame([['a', 'b'], ['c', 'd'], ['e', 'f']], $rowsCrlf);

        $rowsCr = $this->parseAllCsvRows($import, "a,b\rc,d\re,f");
        $this->assertSame([['a', 'b'], ['c', 'd'], ['e', 'f']], $rowsCr);
    }

    public function testReadCsvRowQuotedCommasNewlinesEscapedQuotes(): void
    {
        $import = $this->createImport();

        $csv = implode("\n", [
            '"hello, world","line1',
            'line2","say ""hi"""',
            '"""","a"b,"plain"',
            '"""",a"b,"plain"',
        ]);

        $rows = $this->parseAllCsvRows($import, $csv);

        $this->assertSame([
            ['hello, world', "line1\nline2", 'say "hi"'],
            ['"', 'ab', 'plain'],
            ['"', 'a"b', 'plain'],
        ], $rows);
    }

    public function testReadCsvRowEmptyColumnsAndTrailingColumns(): void
    {
        $import = $this->createImport();

        $csv = implode("\n", [
            'a,,c',
            ',b',
            '"",b',
            'a,"",c',
            'a,b,',
            'a,b,""',
        ]);

        $rows = $this->parseAllCsvRows($import, $csv);

        $this->assertSame([
            ['a', '', 'c'],
            ['', 'b'],
            ['', 'b'],
            ['a', '', 'c'],
            ['a', 'b', ''],
            ['a', 'b', ''],
        ], $rows);
    }

    public function testReadCsvRowNoTrailingNewline(): void
    {
        $import = $this->createImport();

        $offset = null;
        $csv = "first,last\nJane,Doe";
        $rows = $this->parseAllCsvRows($import, $csv, ',', '"', $offset);

        $this->assertSame([['first', 'last'], ['Jane', 'Doe']], $rows);
        $this->assertSame(strlen($csv), $offset);
    }

    public function testReadCsvRowStopsOnEmptyRow(): void
    {
        $import = $this->createImport();

        $csv = "a,b\n\nc,d\n";
        $rows = $this->parseAllCsvRows($import, $csv);

        $this->assertSame([['a', 'b'], [''], ['c', 'd']], $rows);

        $isEmptyRow = new ReflectionMethod(Import::class, 'isEmptyRow');
        $this->assertFalse($isEmptyRow->invoke($import, $rows[0]));
        $this->assertTrue($isEmptyRow->invoke($import, $rows[1]));
        $this->assertFalse($isEmptyRow->invoke($import, $rows[2]));
    }

    public function testReadCsvRowMultibyteUtf8(): void
    {
        $import = $this->createImport();

        $csv = "name,city,note\n\"Müller, Straße\",Москва,\"Αθήνα, 東京\"\n";
        $rows = $this->parseAllCsvRows($import, $csv);

        $this->assertSame([
            ['name', 'city', 'note'],
            ['Müller, Straße', 'Москва', 'Αθήνα, 東京'],
        ], $rows);
    }

    public function testReadCsvRowCustomDelimiterEnclosureAndFallback(): void
    {
        $import = $this->createImport();

        $rowsSemicolon = $this->parseAllCsvRows($import, "'a;b';c\n'x''y';z", ';', "'");
        $this->assertSame([['a;b', 'c'], ["x'y", 'z']], $rowsSemicolon);

        $rowsTab = $this->parseAllCsvRows($import, "a\tb\nc\td", "\t", '"');
        $this->assertSame([['a', 'b'], ['c', 'd']], $rowsTab);

        // Empty enclosure exercises the non-single-byte fallback branch.
        $rowsNoEnclosure = $this->parseAllCsvRows($import, "a,b\nc,d", ',', '');
        $this->assertSame([['a', 'b'], ['c', 'd']], $rowsNoEnclosure);
    }

    public function testReadCsvRowOver250RowsAdvancesOffsetWithoutMutatingInput(): void
    {
        $import = $this->createImport();

        $lines = ['firstName,lastName,emailAddress'];

        for ($i = 1; $i <= 300; $i++) {
            $lines[] = "First{$i},\"Last, {$i}\",user{$i}@example.com";
        }

        $csv = implode("\n", $lines);
        $copy = $csv;
        $offset = null;

        $rows = $this->parseAllCsvRows($import, $csv, ',', '"', $offset);

        $this->assertSame($copy, $csv);
        $this->assertCount(301, $rows);
        $this->assertSame(['firstName', 'lastName', 'emailAddress'], $rows[0]);
        $this->assertSame(['First300', 'Last, 300', 'user300@example.com'], $rows[300]);
        $this->assertSame(strlen($csv), $offset);
    }

    public function testProcessForeignAttributeCachesHitMissAndNumericStringKeys(): void
    {
        $lookupCalls = [];

        $dbMap = [
            'Acme' => 'acc-acme',
            '0123' => 'acc-0123',
            '123' => 'acc-123',
        ];

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $currentWhere = [];

        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->method('where')->willReturnCallback(
            function (array $where) use (&$currentWhere, $selectBuilder) {
                $currentWhere = $where;

                return $selectBuilder;
            }
        );
        $selectBuilder->method('findOne')->willReturnCallback(
            function () use (&$currentWhere, &$lookupCalls, $dbMap): ?Entity {
                $val = $currentWhere['name'] ?? null;
                $lookupCalls[] = $val;

                if (!is_string($val) || !isset($dbMap[$val])) {
                    return null;
                }

                $found = $this->createMock(CoreEntity::class);
                $found->method('getId')->willReturn($dbMap[$val]);

                return $found;
            }
        );

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->method('clone')->willReturn($selectBuilder);
        $accountRepo->method('select')->willReturn($selectBuilder);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('tryGetField')->willReturn(null);
        $entityDefs->method('getFieldList')->willReturn([]);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturn($entityDefs);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->with('Account')->willReturn($accountRepo);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('getEntityById')->willReturnCallback(
            function (string $entityType, string $id): ?Entity {
                $entity = $this->createMock(CoreEntity::class);
                $entity->method('getId')->willReturn($id);

                return $entity;
            }
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('tryCheck')->willReturn(true);

        $import = $this->createImport([
            'aclManager' => $aclManager,
            'entityManager' => $entityManager,
        ]);
        $import->setEntityType('Contact');
        $import->setParams(Params::create()->withSilentMode());

        $method = new ReflectionMethod(Import::class, 'processForeignAttribute');

        $contactDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'accountId' => ['type' => Entity::FOREIGN_ID],
                'accountName' => [
                    'type' => Entity::FOREIGN,
                    AttributeParam::FOREIGN => 'name',
                    AttributeParam::RELATION => 'account',
                ],
                'accountSicCode' => [
                    'type' => Entity::FOREIGN,
                    AttributeParam::FOREIGN => 'sicCode',
                    AttributeParam::RELATION => 'account',
                ],
            ],
            'relations' => [
                'account' => [
                    'type' => Entity::BELONGS_TO,
                    RelationParam::ENTITY => 'Account',
                ],
            ],
        ];

        $makeContact = static function (string $accountName) use ($contactDefs): CoreEntity {
            $entity = new CoreEntity('Contact', $contactDefs);
            $entity->set('accountName', $accountName);

            return $entity;
        };

        // 5 lookups for "Acme" -> only 1 DB call.
        for ($i = 0; $i < 5; $i++) {
            $contact = $makeContact('Acme');
            $method->invoke($import, $contact, 'accountName');
            $this->assertSame('acc-acme', $contact->get('accountId'));
        }

        // 3 lookups for missing "Ghost" -> MUST NOT negative-cache null (hooks still run under silentMode).
        for ($i = 0; $i < 3; $i++) {
            $contact = $makeContact('Ghost');
            $method->invoke($import, $contact, 'accountName');
            $this->assertNull($contact->get('accountId'));
        }

        // Distinct numeric-string keys '0123' vs '123' must NOT collide.
        $contact0123 = $makeContact('0123');
        $method->invoke($import, $contact0123, 'accountName');
        $this->assertSame('acc-0123', $contact0123->get('accountId'));

        $contact123 = $makeContact('123');
        $method->invoke($import, $contact123, 'accountName');
        $this->assertSame('acc-123', $contact123->get('accountId'));

        // Repeat both to verify both hit cache.
        $contact0123Again = $makeContact('0123');
        $method->invoke($import, $contact0123Again, 'accountName');
        $this->assertSame('acc-0123', $contact0123Again->get('accountId'));

        $contact123Again = $makeContact('123');
        $method->invoke($import, $contact123Again, 'accountName');
        $this->assertSame('acc-123', $contact123Again->get('accountId'));

        $this->assertSame(['Acme', 'Ghost', 'Ghost', 'Ghost', '0123', '123'], $lookupCalls);
    }

    public function testProcessForeignAttributeSkipsCacheForSelfReferentialEntity(): void
    {
        $lookupCount = 0;
        $parentExistsInDb = false;

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('select')->willReturnSelf();
        $selectBuilder->method('where')->willReturnSelf();
        $selectBuilder->method('findOne')->willReturnCallback(
            function () use (&$lookupCount, &$parentExistsInDb): ?Entity {
                $lookupCount++;

                if (!$parentExistsInDb) {
                    return null;
                }

                $found = $this->createMock(CoreEntity::class);
                $found->method('getId')->willReturn('parent-1');

                return $found;
            }
        );

        $accountRepo = $this->createMock(RDBRepository::class);
        $accountRepo->method('clone')->willReturn($selectBuilder);
        $accountRepo->method('select')->willReturn($selectBuilder);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('tryGetField')->willReturn(null);
        $entityDefs->method('getFieldList')->willReturn([]);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturn($entityDefs);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->with('Account')->willReturn($accountRepo);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('getEntityById')->willReturnCallback(
            function (string $entityType, string $id): ?Entity {
                $entity = $this->createMock(CoreEntity::class);
                $entity->method('getId')->willReturn($id);

                return $entity;
            }
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('tryCheck')->willReturn(true);

        $import = $this->createImport([
            'aclManager' => $aclManager,
            'entityManager' => $entityManager,
        ]);
        $import->setEntityType('Account');
        $import->setParams(Params::create()->withSilentMode());

        $method = new ReflectionMethod(Import::class, 'processForeignAttribute');

        $accountDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentName' => [
                    'type' => Entity::FOREIGN,
                    AttributeParam::FOREIGN => 'name',
                    AttributeParam::RELATION => 'parent',
                ],
            ],
            'relations' => [
                'parent' => [
                    'type' => Entity::BELONGS_TO,
                    RelationParam::ENTITY => 'Account',
                ],
            ],
        ];

        $makeAccount = static function () use ($accountDefs): CoreEntity {
            $entity = new CoreEntity('Account', $accountDefs);
            $entity->set('parentName', 'Parent Corp');

            return $entity;
        };

        // Row 1: parent does not exist yet -> miss, must NOT be negatively cached.
        $acc1 = $makeAccount();
        $method->invoke($import, $acc1, 'parentName');
        $this->assertNull($acc1->get('parentId'));

        // Parent is now created in DB by an earlier row.
        $parentExistsInDb = true;

        // Row 2 & Row 3: self-ref MUST query DB every time and see the newly created parent.
        $acc2 = $makeAccount();
        $method->invoke($import, $acc2, 'parentName');
        $this->assertSame('parent-1', $acc2->get('parentId'));

        $acc3 = $makeAccount();
        $method->invoke($import, $acc3, 'parentName');
        $this->assertSame('parent-1', $acc3->get('parentId'));

        $this->assertSame(3, $lookupCount);

        $cacheProp = new ReflectionProperty(Import::class, 'foreignIdCache');
        $this->assertSame([], $cacheProp->getValue($import));
        $chunkCacheProp = new ReflectionProperty(Import::class, 'chunkForeignIdCache');
        $this->assertSame([], $chunkCacheProp->getValue($import));
    }

    public function testRunChunksMassInsertBatchesLastIndexAndClearsForeignCache(): void
    {
        $lines = ['lastName'];

        for ($i = 1; $i <= 205; $i++) {
            $lines[] = "Contact{$i}";
        }

        $csv = implode("\n", $lines);

        $harness = $this->buildRunHarness(
            entityType: 'Contact',
            csv: $csv,
            attributeList: ['lastName'],
        );

        $result = $harness['import']
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertSame(205, $result->getCountCreated());
        $this->assertSame(0, $result->getCountError());

        // 3 outer chunks (100, 100, 5) + 205 inner savepoints.
        $this->assertSame(3, $harness['state']->outerTxCount);
        $this->assertSame(205, $harness['state']->innerTxCount);

        // 3 massInsert batches of ImportEntity: 100, 100, 5.
        $this->assertSame([100, 100, 5], $harness['state']->massInsertSizes);

        // 3 batched Update queries setting Import.lastIndex = 100, 200, 205.
        $this->assertSame([100, 200, 205], $harness['state']->lastIndexUpdates);

        // Cache must be empty after run().
        $cacheProp = new ReflectionProperty(Import::class, 'foreignIdCache');
        $this->assertSame([], $cacheProp->getValue($harness['import']));

        $refClass = new ReflectionClass(Import::class);
        $this->assertTrue($refClass->hasConstant('FOREIGN_CACHE_MAX_SIZE'));
        $this->assertSame(10000, $refClass->getConstant('FOREIGN_CACHE_MAX_SIZE'));
    }

    public function testRunIsolatesRowErrorInNestedSavepointAndContinuesChunk(): void
    {
        $csv = "lastName\nGood1\nBadRow\nGood2\n";

        $harness = $this->buildRunHarness(
            entityType: 'Contact',
            csv: $csv,
            attributeList: ['lastName'],
            onSaveContact: function (CoreEntity $entity): void {
                if ($entity->get('lastName') === 'BadRow') {
                    throw new PDOException('Duplicate entry', 23000);
                }
            },
        );

        $result = $harness['import']
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertSame(2, $result->getCountCreated());
        $this->assertSame(1, $result->getCountError());
        $this->assertSame(1, $harness['state']->outerTxCount);
        $this->assertSame(1, $harness['state']->innerRollbacks);
        $this->assertSame([2], $harness['state']->massInsertSizes);
        $this->assertSame([3], $harness['state']->lastIndexUpdates);

        $this->assertCount(1, $harness['state']->errors);
        $this->assertSame(ImportError::TYPE_INTEGRITY_CONSTRAINT_VIOLATION, $harness['state']->errors[0]['type']);
        $this->assertSame(2, $harness['state']->errors[0]['rowIndex']);
        $this->assertSame(1, $harness['state']->errors[0]['exportRowIndex']);
    }

    public function testRunRethrowsDeadlockExceptionAndRetriesChunkIdempotently(): void
    {
        $csv = "lastName\nRow1\nRow2\nRow3\n";
        $row2Attempts = 0;

        $harness = $this->buildRunHarness(
            entityType: 'Contact',
            csv: $csv,
            attributeList: ['lastName'],
            onSaveContact: function (CoreEntity $entity) use (&$row2Attempts): void {
                if ($entity->get('lastName') === 'Row2') {
                    $row2Attempts++;

                    if ($row2Attempts === 1) {
                        throw new DeadlockException('Deadlock found when trying to get lock');
                    }
                }
            },
        );

        $result = $harness['import']
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertSame(2, $row2Attempts);
        $this->assertSame(1, $harness['state']->outerDeadlockRetries);
        $this->assertSame(3, $result->getCountCreated());
        $this->assertSame(0, $result->getCountError());
        $this->assertSame([3], $harness['state']->massInsertSizes);
        $this->assertSame([3], $harness['state']->lastIndexUpdates);
        $this->assertCount(0, $harness['state']->errors);
    }

    public function testRunUpdateActionDoesNotDeleteFromDb(): void
    {
        $csv = "id,lastName\nexisting-1,UpdatedName\n";

        $existing = $this->createFakeEntity('Contact', 'existing-1', false);

        $harness = $this->buildRunHarness(
            entityType: 'Contact',
            csv: $csv,
            attributeList: ['id', 'lastName'],
            existingByWhere: ['id' => 'existing-1', 'entity' => $existing],
        );

        $result = $harness['import']
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withAction(Params::ACTION_UPDATE)
                    ->withUpdateBy([0])
                    ->withSkipDuplicateChecking()
            )
            ->run();

        $this->assertSame(1, $result->getCountUpdated());
        $this->assertSame(0, $result->getCountError());
        $this->assertSame([], $harness['state']->deleteQueries);
        $this->assertSame(0, $harness['state']->deleteFromDbCalls);
    }

    public function testRunRecycledSoftDeletedIdCleansEmailAndPhoneOnlyWhenRowDeleted(): void
    {
        $csv = "id,lastName\nrecycled-1,Recycled\nfresh-2,Fresh\n";

        $harness = $this->buildRunHarness(
            entityType: 'Contact',
            csv: $csv,
            attributeList: ['id', 'lastName'],
            hasEmailAddressField: true,
            hasPhoneNumberField: true,
            softDeletedIds: ['recycled-1' => true],
        );

        $result = $harness['import']
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertSame(2, $result->getCountCreated());
        $this->assertSame(0, $result->getCountError());

        // Expect:
        // 1. DELETE FROM Contact WHERE id = 'recycled-1' AND deleted = true -> rowCount 1
        // 2. DELETE FROM EntityEmailAddress WHERE entityId = 'recycled-1' AND entityType = 'Contact'
        // 3. DELETE FROM EntityPhoneNumber WHERE entityId = 'recycled-1' AND entityType = 'Contact'
        // 4. DELETE FROM Contact WHERE id = 'fresh-2' AND deleted = true -> rowCount 0 (NO email/phone deletes!)
        $fromList = array_map(fn (Delete $q) => $q->getFrom(), $harness['state']->deleteQueries);

        $this->assertSame([
            'Contact',
            EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS,
            PhoneNumber::RELATION_ENTITY_PHONE_NUMBER,
            'Contact',
        ], $fromList);
    }

    public function testRunResolvesForeignAttributeProvidedOnlyInDefaultValues(): void
    {
        $csv = "lastName\nDoe\n";

        $savedContacts = [];
        $harness = $this->buildRunHarness(
            entityType: 'Contact',
            csv: $csv,
            attributeList: ['lastName'],
            onSaveContact: function (CoreEntity $entity) use (&$savedContacts): void {
                $savedContacts[] = clone $entity;
            },
            foreignEntityMap: [
                'Account' => ['Acme' => 'acc-acme-1'],
            ],
        );

        $result = $harness['import']
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withSkipDuplicateChecking()
                    ->withDefaultValues((object) ['accountName' => 'Acme'])
            )
            ->run();

        $this->assertSame(1, $result->getCountCreated());
        $this->assertCount(1, $savedContacts);
        $this->assertSame('acc-acme-1', $savedContacts[0]->get('accountId'));
    }

    public function testRunRunsFieldValidationInsideInnerSavepointToAvoidPg25P02(): void
    {
        $csv = "lastName\nGood1\nBadValDb\nGood2\n";

        $harness = $this->buildRunHarness(
            entityType: 'Contact',
            csv: $csv,
            attributeList: ['lastName'],
            onValidate: function (CoreEntity $entity): array {
                if ($entity->get('lastName') === 'BadValDb') {
                    throw new PDOException('Simulated DB error during field validation', 23505);
                }

                return [];
            },
        );

        $result = $harness['import']
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertSame(2, $result->getCountCreated());
        $this->assertSame(1, $result->getCountError());
        // Critical for PostgreSQL 17: processAll() must execute INSIDE the inner savepoint so
        // a PDOException rolls back only the savepoint instead of aborting the chunk with 25P02.
        $this->assertSame(1, $harness['state']->innerRollbacks);
        $this->assertCount(1, $harness['state']->errors);
    }

    public function testRunRethrowsTransactionFatalPdoExceptionsWithoutSwallowingAsRowError(): void
    {
        $cases = [
            ['40001', 1213, 'Deadlock found when trying to get lock'],
            ['40P01', 7, 'deadlock detected'],
            ['25P02', 7, 'current transaction is aborted'],
            ['42000', 1305, 'SAVEPOINT POINT_1 does not exist'],
            ['HY000', 2006, 'MySQL server has gone away'],
            ['08006', 7, 'connection failure'],
        ];

        foreach ($cases as [$sqlState, $driverCode, $message]) {
            $csv = "lastName\nRow1\nRow2\n";

            $harness = $this->buildRunHarness(
                entityType: 'Contact',
                csv: $csv,
                attributeList: ['lastName'],
                onSaveContact: function (CoreEntity $entity) use ($sqlState, $driverCode, $message): void {
                    if ($entity->get('lastName') === 'Row2') {
                        $ex = new PDOException($message);
                        $ex->errorInfo = [$sqlState, $driverCode, $message];
                        throw $ex;
                    }
                },
            );

            $result = $harness['import']
                ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
                ->run();

            $this->assertSame(0, $result->getCountCreated(), "Failed case $sqlState/$driverCode");
            $this->assertSame(0, $result->getCountError(), "Fatal tx error $sqlState/$driverCode must not become ImportError");
            $this->assertSame([], $harness['state']->errors, "Fatal tx error $sqlState/$driverCode must not create ImportError");
            $this->assertSame(ImportEntity::STATUS_FAILED, $harness['state']->importRecord->get('status'), "Case $sqlState/$driverCode");
        }
    }

    public function testRunSkipsSoftDeletedRecordCleanupWhenEntityHasNoDeletedAttribute(): void
    {
        $csv = "id,lastName\ncustom-1,Alpha\n";

        $harness = $this->buildRunHarness(
            entityType: 'Contact',
            csv: $csv,
            attributeList: ['id', 'lastName'],
            hasDeletedAttribute: false,
            softDeletedIds: ['custom-1' => true],
        );

        $result = $harness['import']
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertSame(1, $result->getCountCreated());
        $this->assertSame(0, $result->getCountError());
        $this->assertSame([], $harness['state']->deleteQueries);
    }

    public function testRunMassInsertUsesTypedImportEntityCollectionAndExplicitDeletedFalse(): void
    {
        $csv = "lastName\nAlpha\nBeta\n";

        $harness = $this->buildRunHarness(
            entityType: 'Contact',
            csv: $csv,
            attributeList: ['lastName'],
        );

        $result = $harness['import']
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertSame(2, $result->getCountCreated());
        $this->assertCount(1, $harness['state']->massInsertCollections);

        $collection = $harness['state']->massInsertCollections[0];
        $this->assertInstanceOf(EntityCollection::class, $collection);
        $this->assertSame(ImportEntityEntity::ENTITY_TYPE, $collection->getEntityType());
        $this->assertCount(2, $collection);

        foreach ($collection as $item) {
            $this->assertSame('Contact', $item->get('entityType'));
            $this->assertSame('import-1', $item->get('importId'));
            $this->assertTrue($item->get('isImported'));
            $this->assertFalse($item->get('isUpdated'));
            $this->assertFalse($item->get('isDuplicate'));
            $this->assertFalse($item->get(Attribute::DELETED));
        }
    }

    public function testRunIsolatesPg23505IntegrityViolationAndDeadlockRetryResetsErrorIndex(): void
    {
        $csv = "lastName\nBadPg\nDeadlockRow\nGoodEnd\n";
        $deadlockAttempts = 0;

        $harness = $this->buildRunHarness(
            entityType: 'Contact',
            csv: $csv,
            attributeList: ['lastName'],
            onSaveContact: function (CoreEntity $entity) use (&$deadlockAttempts): void {
                if ($entity->get('lastName') === 'BadPg') {
                    $ex = new PDOException('duplicate key value violates unique constraint');
                    $ex->errorInfo = ['23505', 7, 'duplicate key'];
                    $ref = new ReflectionProperty(\Exception::class, 'code');
                    $ref->setValue($ex, '23505');
                    throw $ex;
                }

                if ($entity->get('lastName') === 'DeadlockRow') {
                    $deadlockAttempts++;

                    if ($deadlockAttempts === 1) {
                        throw new DeadlockException('deadlock detected');
                    }
                }
            },
        );

        $result = $harness['import']
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertSame(2, $deadlockAttempts);
        $this->assertSame(1, $harness['state']->outerDeadlockRetries);
        $this->assertSame(2, $result->getCountCreated());
        $this->assertSame(1, $result->getCountError());

        // The second (committed) attempt's error must still start at exportRowIndex = 1 (not 2!).
        $lastError = $harness['state']->errors[array_key_last($harness['state']->errors)];
        $this->assertSame(ImportError::TYPE_INTEGRITY_CONSTRAINT_VIOLATION, $lastError['type']);
        $this->assertSame(1, $lastError['rowIndex']);
        $this->assertSame(1, $lastError['exportRowIndex']);
    }

    public function testGetFieldTypeResolvesPersonNameFromAttributeFieldTypeWhenOrmFieldDefsOmitted(): void
    {
        $nameAttrDefs = $this->createMock(AttributeDefs::class);
        $nameAttrDefs->method('getParam')->willReturnCallback(
            fn (string $param) => $param === 'fieldType' ? FieldType::PERSON_NAME : null
        );

        $userEntityDefs = $this->createMock(EntityDefs::class);
        $userEntityDefs->method('tryGetField')->with('name')->willReturn(null);
        $userEntityDefs->method('tryGetAttribute')->with('name')->willReturn($nameAttrDefs);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('User')->willReturn($userEntityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $import = $this->createImport(['entityManager' => $em]);

        $method = new ReflectionMethod(Import::class, 'getFieldType');

        $this->assertSame(FieldType::PERSON_NAME, $method->invoke($import, 'User', 'name'));
    }

    public function testRunResolvesRelateOnImportForeignAttributeFromMetadataWhenOrmFieldDefsOmitted(): void
    {
        $csv = "lastName,accountSicCode\nDoe,SIC-123\n";

        $savedContacts = [];
        $harness = $this->buildRunHarness(
            entityType: 'Contact',
            csv: $csv,
            attributeList: ['lastName', 'accountSicCode'],
            onSaveContact: function (CoreEntity $entity) use (&$savedContacts): void {
                $savedContacts[] = clone $entity;
            },
            foreignEntityMap: [
                'Account' => ['SIC-123' => 'acc-sic-1'],
            ],
            metadataFields: [
                'accountSicCode' => [
                    'type' => 'foreign',
                    'link' => 'account',
                    'field' => 'sicCode',
                    'relateOnImport' => true,
                ],
            ],
        );

        $result = $harness['import']
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertSame(1, $result->getCountCreated());
        $this->assertCount(1, $savedContacts);
        $this->assertSame('acc-sic-1', $savedContacts[0]->get('accountId'));
    }

    public function testForeignCacheDisabledInNonSilentModeAndIsolatedAcrossChunkDeadlockRetries(): void
    {
        // Case A: Non-silent mode (default silentMode=false) — hook creates Account after Row 1 misses.
        // Row 2 MUST re-query and resolve the newly created Account instead of hitting a stale null cache!
        $dynamicAccounts = [];
        $csv = "lastName,accountName\nRow1,NewCorp\nRow2,NewCorp\n";
        $savedNonSilent = [];

        $harnessNonSilent = $this->buildRunHarness(
            entityType: 'Contact',
            csv: $csv,
            attributeList: ['lastName', 'accountName'],
            onSaveContact: function (CoreEntity $entity) use (&$dynamicAccounts, &$savedNonSilent): void {
                $savedNonSilent[] = clone $entity;

                if ($entity->get('lastName') === 'Row1') {
                    $dynamicAccounts['NewCorp'] = 'acc-created-by-hook';
                }
            },
            foreignEntityLookup: static function (string $repoType, array $where) use (&$dynamicAccounts): ?string {
                if ($repoType === 'Account' && isset($where['name']) && is_string($where['name'])) {
                    return $dynamicAccounts[$where['name']] ?? null;
                }

                return null;
            },
        );

        $resultA = $harnessNonSilent['import']
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertSame(2, $resultA->getCountCreated());
        $this->assertNull($savedNonSilent[0]->get('accountId'));
        $this->assertSame('acc-created-by-hook', $savedNonSilent[1]->get('accountId'));

        // Case B: Silent mode chunk deadlock retry — Attempt 1 caches acc-try-1, deadlocks and rolls back;
        // Attempt 2 must NOT read uncommitted acc-try-1 from previous failed attempt!
        $attempt = 1;
        $savedSilent = [];

        $harnessRetry = $this->buildRunHarness(
            entityType: 'Contact',
            csv: "lastName,accountName\nRow1,CorpX\nRow2,CorpX\n",
            attributeList: ['lastName', 'accountName'],
            onSaveContact: function (CoreEntity $entity) use (&$attempt, &$savedSilent): void {
                if ($entity->get('lastName') === 'Row2' && $attempt === 1) {
                    $attempt = 2;
                    throw new DeadlockException('Deadlock on Row2');
                }

                $savedSilent[] = clone $entity;
            },
            foreignEntityLookup: static function (string $repoType, array $where) use (&$attempt): ?string {
                if ($repoType === 'Account' && ($where['name'] ?? null) === 'CorpX') {
                    return $attempt === 1 ? 'acc-try-1' : 'acc-try-2';
                }

                return null;
            },
        );

        $resultB = $harnessRetry['import']
            ->setParams(Params::create()->withHeaderRow()->withSilentMode()->withSkipDuplicateChecking())
            ->run();

        $this->assertSame(2, $resultB->getCountCreated());
        // Last 2 saved contacts are from committed Attempt 2 -> both must have acc-try-2, NOT acc-try-1!
        $committed = array_slice($savedSilent, -2);
        $this->assertSame('acc-try-2', $committed[0]->get('accountId'));
        $this->assertSame('acc-try-2', $committed[1]->get('accountId'));
    }

    public function testRunIsolatesPreSavepointUpdateLookupAndForeignLookupPdoErrorsInsideRowSavepoint(): void
    {
        // PostgreSQL 17 22P02 during ACTION_CREATE_AND_UPDATE findOne() must run inside the inner row
        // savepoint so sibling rows commit cleanly instead of aborting the outer chunk with 25P02!
        $csv = "id,lastName\ngood-1,Alpha\nbad-pg-syntax,BadRow\ngood-2,Beta\n";

        $harness = $this->buildRunHarness(
            entityType: 'Contact',
            csv: $csv,
            attributeList: ['id', 'lastName'],
            onUpdateFindOne: static function (array $where): ?CoreEntity {
                if (($where['id'] ?? null) === 'bad-pg-syntax') {
                    $ex = new PDOException('invalid input syntax for type integer');
                    $ex->errorInfo = ['22P02', 7, 'invalid input syntax'];
                    throw $ex;
                }

                return null;
            },
        );

        $result = $harness['import']
            ->setParams(
                Params::create()
                    ->withHeaderRow()
                    ->withAction(Params::ACTION_CREATE_AND_UPDATE)
                    ->withUpdateBy([0])
                    ->withSkipDuplicateChecking()
            )
            ->run();

        $this->assertSame(2, $result->getCountCreated());
        $this->assertSame(1, $result->getCountError());
        $this->assertSame(1, $harness['state']->innerRollbacks);
        $this->assertSame(ImportEntity::STATUS_COMPLETE, $harness['state']->importRecord->get('status'));
    }

    public function testRunRethrowsLockWaitTimeout1205AndPg57FatalPdoExceptions(): void
    {
        foreach ([['HY000', 1205, 'Lock wait timeout exceeded'], ['57014', 7, 'query_canceled'], ['57P01', 7, 'admin_shutdown']] as [$state, $code, $msg]) {
            $harness = $this->buildRunHarness(
                entityType: 'Contact',
                csv: "lastName\nRow1\n",
                attributeList: ['lastName'],
                onSaveContact: static function () use ($state, $code, $msg): void {
                    $ex = new PDOException($msg);
                    $ex->errorInfo = [$state, $code, $msg];
                    throw $ex;
                },
            );

            $result = $harness['import']
                ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
                ->run();

            $this->assertSame(0, $result->getCountError(), "Case $state/$code must not be swallowed");
            $this->assertSame(ImportEntity::STATUS_FAILED, $harness['state']->importRecord->get('status'), "Case $state/$code");
        }
    }

    public function testRunDoesNotSwallowNonCoreEntityErrorPerRow(): void
    {
        $harness = $this->buildRunHarness(
            entityType: 'Contact',
            csv: "lastName\nRow1\nRow2\n",
            attributeList: ['lastName'],
            returnNonCoreEntity: true,
        );

        $result = $harness['import']
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertSame(0, $result->getCountCreated());
        $this->assertSame(0, $result->getCountError(), 'Fatal non-CoreEntity Error must NOT be swallowed per row');
        $this->assertSame([], $harness['state']->errors);
        $this->assertSame(ImportEntity::STATUS_FAILED, $harness['state']->importRecord->get('status'));
    }

    public function testRunDoesNotDoubleCallCreateErrorWhenCreateErrorThrows(): void
    {
        $createErrorCalls = 0;

        $harness = $this->buildRunHarness(
            entityType: 'Contact',
            csv: "lastName\nRow1\n",
            attributeList: ['lastName'],
            onValidate: static fn (): array => [new \Espo\Core\FieldValidation\Failure('Contact', 'lastName', 'required')],
            onCreateError: static function () use (&$createErrorCalls): void {
                $createErrorCalls++;
                $ex = new PDOException('Data too long for column row');
                $ex->errorInfo = ['22001', 1406, 'Data too long'];
                throw $ex;
            },
        );

        $result = $harness['import']
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertSame(1, $createErrorCalls, 'createError() must run outside row try/catch and never be called twice');
        $this->assertSame(0, $result->getCountError());
        $this->assertSame(ImportEntity::STATUS_FAILED, $harness['state']->importRecord->get('status'));
    }

    public function testSilentModeDoesNotNegativeCacheForeignLookupWhenAfterSaveHookCreatesRecord(): void
    {
        $dynamicAccounts = [];
        $savedContacts = [];
        $lookupCount = 0;

        $harness = $this->buildRunHarness(
            entityType: 'Contact',
            csv: "lastName,accountName\nRow1,AutoCorp\nRow2,AutoCorp\nRow3,AutoCorp\n",
            attributeList: ['lastName', 'accountName'],
            onSaveContact: function (CoreEntity $entity) use (&$dynamicAccounts, &$savedContacts): void {
                $savedContacts[] = clone $entity;

                // Simulate an afterSave hook creating Account 'AutoCorp' on Row 1 even when SaveOption::SILENT is true
                // (Database::afterSave only skips hooks on SaveOption::SKIP_HOOKS, NOT SaveOption::SILENT!).
                if ($entity->get('lastName') === 'Row1') {
                    $dynamicAccounts['AutoCorp'] = 'acc-autocorp-1';
                }
            },
            foreignEntityLookup: static function (string $repoType, array $where) use (&$dynamicAccounts, &$lookupCount): ?string {
                if ($repoType === 'Account' && isset($where['name']) && is_string($where['name'])) {
                    $lookupCount++;

                    return $dynamicAccounts[$where['name']] ?? null;
                }

                return null;
            },
        );

        $result = $harness['import']
            ->setParams(Params::create()->withHeaderRow()->withSilentMode()->withSkipDuplicateChecking())
            ->run();

        $this->assertSame(3, $result->getCountCreated());
        $this->assertSame(0, $result->getCountError());
        $this->assertCount(3, $savedContacts);
        // Row 1 missed 'AutoCorp' (must NOT negative-cache null).
        $this->assertNull($savedContacts[0]->get('accountId'));
        // Row 2 MUST re-query and resolve 'acc-autocorp-1' created by Row 1's hook!
        $this->assertSame('acc-autocorp-1', $savedContacts[1]->get('accountId'));
        // Row 3 gets a positive cache hit from Row 2's committed resolution!
        $this->assertSame('acc-autocorp-1', $savedContacts[2]->get('accountId'));
        $this->assertSame(2, $lookupCount);
    }

    public function testSingleRowRollbackAndValidationFailureDoNotLeakForeignIdCache(): void
    {
        // Case A: Row 1 resolves 'RollbackCorp' -> 'acc-stale-1', then saveEntity throws PDOException (savepoint rollback).
        // Row 2 MUST NOT read stale 'acc-stale-1' leaked by rolled-back Row 1; Row 3 hits cache committed by Row 2!
        $savepointRolledBack = false;
        $savedAfterSaveFail = [];
        $saveFailLookups = 0;

        $harnessSaveFail = $this->buildRunHarness(
            entityType: 'Contact',
            csv: "lastName,accountName\nBadSave,RollbackCorp\nGood1,RollbackCorp\nGood2,RollbackCorp\n",
            attributeList: ['lastName', 'accountName'],
            onSaveContact: function (CoreEntity $entity) use (&$savepointRolledBack, &$savedAfterSaveFail): void {
                if ($entity->get('lastName') === 'BadSave') {
                    $savepointRolledBack = true;

                    throw new PDOException('Duplicate entry', 23000);
                }

                $savedAfterSaveFail[] = clone $entity;
            },
            foreignEntityLookup: static function (string $repoType, array $where) use (&$savepointRolledBack, &$saveFailLookups): ?string {
                if ($repoType === 'Account' && ($where['name'] ?? null) === 'RollbackCorp') {
                    $saveFailLookups++;

                    return $savepointRolledBack ? 'acc-fresh-2' : 'acc-stale-1';
                }

                return null;
            },
        );

        $resA = $harnessSaveFail['import']
            ->setParams(Params::create()->withHeaderRow()->withSilentMode()->withSkipDuplicateChecking())
            ->run();

        $this->assertSame(2, $resA->getCountCreated());
        $this->assertSame(1, $resA->getCountError());
        $this->assertCount(2, $savedAfterSaveFail);
        $this->assertSame('acc-fresh-2', $savedAfterSaveFail[0]->get('accountId'));
        $this->assertSame('acc-fresh-2', $savedAfterSaveFail[1]->get('accountId'));
        // 1 lookup on rolled-back Row 1 + 1 fresh lookup on Row 2; Row 3 hits committed cache!
        $this->assertSame(2, $saveFailLookups);

        // Case B: Row 1 resolves 'ValFailCorp' -> 'acc-val-1', then fails validation.
        // Staged cache MUST be discarded so Row 2 re-queries fresh!
        $valLookups = 0;
        $savedAfterValFail = [];

        $harnessValFail = $this->buildRunHarness(
            entityType: 'Contact',
            csv: "lastName,accountName\nBadVal,ValFailCorp\nGoodVal,ValFailCorp\n",
            attributeList: ['lastName', 'accountName'],
            onSaveContact: function (CoreEntity $entity) use (&$savedAfterValFail): void {
                $savedAfterValFail[] = clone $entity;
            },
            onValidate: static function (CoreEntity $entity): array {
                if ($entity->get('lastName') === 'BadVal') {
                    return [new \Espo\Core\FieldValidation\Failure('Contact', 'lastName', 'valid')];
                }

                return [];
            },
            foreignEntityLookup: static function (string $repoType, array $where) use (&$valLookups): ?string {
                if ($repoType === 'Account' && ($where['name'] ?? null) === 'ValFailCorp') {
                    $valLookups++;

                    return $valLookups === 1 ? 'acc-val-1' : 'acc-val-2';
                }

                return null;
            },
        );

        $resB = $harnessValFail['import']
            ->setParams(Params::create()->withHeaderRow()->withSilentMode()->withSkipDuplicateChecking())
            ->run();

        $this->assertSame(1, $resB->getCountCreated());
        $this->assertSame(1, $resB->getCountError());
        $this->assertCount(1, $savedAfterValFail);
        $this->assertSame('acc-val-2', $savedAfterValFail[0]->get('accountId'));
        $this->assertSame(2, $valLookups);
    }

    public function testDeleteSoftDeletedRecordCallsCustomRepositoryDeleteFromDbOverride(): void
    {
        $csv = "id,lastName\nrecycled-1,Recycled\nfresh-2,Fresh\n";

        $harness = $this->buildRunHarness(
            entityType: 'Contact',
            csv: $csv,
            attributeList: ['id', 'lastName'],
            hasEmailAddressField: true,
            hasPhoneNumberField: true,
            softDeletedIds: ['recycled-1' => true],
            customDeleteFromDb: true,
        );

        $result = $harness['import']
            ->setParams(Params::create()->withHeaderRow()->withSkipDuplicateChecking())
            ->run();

        $this->assertSame(2, $result->getCountCreated());
        $this->assertSame(0, $result->getCountError());
        // Must NOT bypass custom deleteFromDb() with raw Delete on Contact,
        // AND must still clean up stale EntityEmailAddress / EntityPhoneNumber rows ONLY for recycled-1!
        $deleteFroms = array_map(static fn (Delete $q): string => $q->getFrom(), $harness['state']->deleteQueries);
        $this->assertSame(
            [
                EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS,
                PhoneNumber::RELATION_ENTITY_PHONE_NUMBER,
            ],
            $deleteFroms,
        );
        $this->assertSame(
            ['entityId' => 'recycled-1', 'entityType' => 'Contact'],
            $harness['state']->deleteQueries[0]->getWhere()?->getRaw(),
        );
        $this->assertSame(
            ['entityId' => 'recycled-1', 'entityType' => 'Contact'],
            $harness['state']->deleteQueries[1]->getWhere()?->getRaw(),
        );
        $this->assertSame(
            [
                ['id' => 'recycled-1', 'onlyDeleted' => true],
                ['id' => 'fresh-2', 'onlyDeleted' => true],
            ],
            $harness['state']->deleteFromDbCallsDetail,
        );
    }

    /**
     * @param string[] $attributeList
     * @param ?array{id: string, entity: CoreEntity} $existingByWhere
     * @param array<string, bool> $softDeletedIds
     * @param array<string, array<string, string>> $foreignEntityMap
     * @param array<string, array<string, mixed>> $metadataFields
     * @param ?Closure(string, array<string, mixed>): ?string $foreignEntityLookup
     * @param ?Closure(array<string, mixed>): ?CoreEntity $onUpdateFindOne
     * @return array{import: Import, state: object}
     */
    private function buildRunHarness(
        string $entityType,
        string $csv,
        array $attributeList,
        ?Closure $onSaveContact = null,
        ?array $existingByWhere = null,
        bool $hasEmailAddressField = false,
        bool $hasPhoneNumberField = false,
        array $softDeletedIds = [],
        bool $hasDeletedAttribute = true,
        ?Closure $onValidate = null,
        array $foreignEntityMap = [],
        array $metadataFields = [],
        ?Closure $foreignEntityLookup = null,
        ?Closure $onUpdateFindOne = null,
        ?Closure $onCreateError = null,
        bool $returnNonCoreEntity = false,
        bool $customDeleteFromDb = false,
    ): array {
        $state = (object) [
            'outerTxCount' => 0,
            'innerTxCount' => 0,
            'innerRollbacks' => 0,
            'outerDeadlockRetries' => 0,
            'massInsertSizes' => [],
            'massInsertCollections' => [],
            'lastIndexUpdates' => [],
            'deleteQueries' => [],
            'deleteFromDbCalls' => 0,
            'deleteFromDbCallsDetail' => [],
            'errors' => [],
            'nextId' => 1,
            'importRecord' => null,
        ];

        $txLevel = 0;

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(
            function (Closure $fn) use (&$txLevel, $state): mixed {
                $isOuter = $txLevel === 0;

                if ($isOuter) {
                    $state->outerTxCount++;
                } else {
                    $state->innerTxCount++;
                }

                $attempts = $isOuter ? 4 : 1;

                while (true) {
                    $txLevel++;

                    try {
                        $res = $fn();
                        $txLevel--;

                        return $res;
                    } catch (DeadlockException $e) {
                        $txLevel--;

                        if (!$isOuter || --$attempts <= 0) {
                            throw $e;
                        }

                        $state->outerDeadlockRetries++;
                    } catch (Throwable $e) {
                        $txLevel--;

                        if (!$isOuter) {
                            $state->innerRollbacks++;
                        }

                        throw $e;
                    }
                }
            }
        );

        $mapper = $this->createMock(Mapper::class);
        $mapper->method('massInsert')->willReturnCallback(
            function (Collection $collection) use ($state): void {
                $count = is_countable($collection) ? count($collection) : iterator_count($collection);
                $state->massInsertSizes[] = $count;
                $state->massInsertCollections[] = $collection;
            }
        );

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(
            function (Query $query) use ($state, $softDeletedIds): PDOStatement {
                $sth = $this->createMock(PDOStatement::class);

                if ($query instanceof Update) {
                    $set = $query->getSet();

                    if (array_key_exists('lastIndex', $set)) {
                        $state->lastIndexUpdates[] = $set['lastIndex'];
                    }

                    $sth->method('rowCount')->willReturn(1);

                    return $sth;
                }

                if ($query instanceof Delete) {
                    $state->deleteQueries[] = $query;

                    $where = $query->getWhere();
                    $rawWhere = $where ? $where->getRaw() : [];
                    $id = is_array($rawWhere) ? ($rawWhere[Attribute::ID] ?? null) : null;

                    $deletedCount = (is_string($id) && ($softDeletedIds[$id] ?? false)) ? 1 : 0;
                    $sth->method('rowCount')->willReturn($deletedCount);

                    return $sth;
                }

                $sth->method('rowCount')->willReturn(0);

                return $sth;
            }
        );

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn('att-1');
        $attachment->method('getRole')->willReturn(Import::FILE_ROLE);

        $attachmentRepo = $this->createMock(RDBRepository::class);
        $attachmentRepo->method('getById')->with('att-1')->willReturn($attachment);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($txManager);

        $entityFactory = $this->createMock(EntityFactory::class);

        $updateSelectBuilder = null;

        if ($existingByWhere !== null || $onUpdateFindOne !== null) {
            $capturedUpdateWhere = [];
            $selectBuilder = $this->createMock(RDBSelectBuilder::class);
            $selectBuilder->method('where')->willReturnCallback(
                function (array $where) use (&$capturedUpdateWhere, $selectBuilder): RDBSelectBuilder {
                    $capturedUpdateWhere = $where;

                    return $selectBuilder;
                }
            );
            $selectBuilder->method('findOne')->willReturnCallback(
                function () use (&$capturedUpdateWhere, $existingByWhere, $onUpdateFindOne): ?CoreEntity {
                    if ($onUpdateFindOne !== null) {
                        return $onUpdateFindOne($capturedUpdateWhere);
                    }

                    return $existingByWhere['entity'] ?? null;
                }
            );
            $updateSelectBuilder = $selectBuilder;
        }

        if ($customDeleteFromDb) {
            $createFakeEntityFn = fn (string $t, string $id): CoreEntity => $this->createFakeEntity($t, $id, false);
            $createSelectBuilderMockFn = fn (?CoreEntity $found): RDBSelectBuilder => (function () use ($found): RDBSelectBuilder {
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('findOne')->willReturn($found);

                return $sb;
            })();

            $targetRepo = new class (
                $entityType,
                $entityManager,
                $entityFactory,
                $state,
                $updateSelectBuilder,
                $softDeletedIds,
                $createFakeEntityFn,
                $createSelectBuilderMockFn,
            ) extends RDBRepository {
                /**
                 * @param array<string, bool> $softDeletedIds
                 * @param Closure(string, string): CoreEntity $createFakeEntityFn
                 * @param Closure(?CoreEntity): RDBSelectBuilder $createSelectBuilderMockFn
                 */
                public function __construct(
                    string $entityType,
                    EntityManager $entityManager,
                    EntityFactory $entityFactory,
                    private object $state,
                    private ?RDBSelectBuilder $updateSelectBuilder,
                    private array $softDeletedIds,
                    private Closure $createFakeEntityFn,
                    private Closure $createSelectBuilderMockFn,
                ) {
                    parent::__construct($entityType, $entityManager, $entityFactory);
                }

                public function deleteFromDb(string $id, bool $onlyDeleted = false): void
                {
                    $this->state->deleteFromDbCalls++;
                    $this->state->deleteFromDbCallsDetail[] = [
                        'id' => $id,
                        'onlyDeleted' => $onlyDeleted,
                    ];
                }

                public function clone(\Espo\ORM\Query\Select $query): RDBSelectBuilder
                {
                    $raw = $query->getRaw();
                    $where = is_array($raw['whereClause'] ?? null) ? $raw['whereClause'] : [];
                    $id = $where[Attribute::ID] ?? null;
                    $deletedOnly = ($where[Attribute::DELETED] ?? false) === true && !empty($raw['withDeleted']);

                    $found = ($deletedOnly && is_string($id) && ($this->softDeletedIds[$id] ?? false))
                        ? ($this->createFakeEntityFn)($this->entityType, $id)
                        : null;

                    return ($this->createSelectBuilderMockFn)($found);
                }

                public function where($clause = [], $value = null): RDBSelectBuilder
                {
                    if ($this->updateSelectBuilder !== null) {
                        return $this->updateSelectBuilder->where($clause, $value);
                    }

                    return parent::where($clause, $value);
                }
            };
        } else {
            // Subclass inheriting RDBRepository::deleteFromDb() & getMapper() without overriding them
            // (mirrors Espo\Core\Repositories\Database and standard entity repositories).
            $targetRepo = new class ($entityType, $entityManager, $entityFactory, $updateSelectBuilder) extends RDBRepository {
                public function __construct(
                    string $entityType,
                    EntityManager $entityManager,
                    EntityFactory $entityFactory,
                    private ?RDBSelectBuilder $updateSelectBuilder,
                ) {
                    parent::__construct($entityType, $entityManager, $entityFactory);
                }

                public function where($clause = [], $value = null): RDBSelectBuilder
                {
                    if ($this->updateSelectBuilder !== null) {
                        return $this->updateSelectBuilder->where($clause, $value);
                    }

                    return parent::where($clause, $value);
                }
            };
        }

        $emailFieldDefs = $this->createMock(FieldDefs::class);
        $emailFieldDefs->method('getType')->willReturn(FieldType::EMAIL);

        $phoneFieldDefs = $this->createMock(FieldDefs::class);
        $phoneFieldDefs->method('getType')->willReturn(FieldType::PHONE);

        $lastNameAttrDefs = $this->createMock(AttributeDefs::class);
        $lastNameAttrDefs->method('getType')->willReturn(Entity::VARCHAR);

        $idAttrDefs = $this->createMock(AttributeDefs::class);
        $idAttrDefs->method('getType')->willReturn(Entity::ID);

        $accountNameAttrDefs = $this->createMock(AttributeDefs::class);
        $accountNameAttrDefs->method('getType')->willReturn(Entity::FOREIGN);
        $accountNameAttrDefs->method('getParam')->willReturnCallback(
            fn (string $param) => match ($param) {
                AttributeParam::FOREIGN => 'name',
                AttributeParam::RELATION => 'account',
                default => null,
            }
        );

        $accountSicAttrDefs = $this->createMock(AttributeDefs::class);
        $accountSicAttrDefs->method('getType')->willReturn(Entity::FOREIGN);
        $accountSicAttrDefs->method('getParam')->willReturnCallback(
            fn (string $param) => match ($param) {
                AttributeParam::FOREIGN => 'sicCode',
                AttributeParam::RELATION => 'account',
                default => null,
            }
        );

        $accountRelDefs = $this->createMock(\Espo\ORM\Defs\RelationDefs::class);
        $accountRelDefs->method('getForeignEntityType')->willReturn('Account');
        $accountRelDefs->method('getType')->willReturn(Entity::BELONGS_TO);
        $accountRelDefs->method('getKey')->willReturn('accountId');

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('hasAttribute')->willReturnCallback(
            fn (string $attr) => match ($attr) {
                Attribute::DELETED => $hasDeletedAttribute,
                'lastName', 'id', 'accountName', 'accountSicCode', 'accountId' => true,
                default => false,
            }
        );
        $entityDefs->method('tryGetAttribute')->willReturnCallback(
            fn (string $attr) => match ($attr) {
                'lastName' => $lastNameAttrDefs,
                'id' => $idAttrDefs,
                'accountName' => $accountNameAttrDefs,
                'accountSicCode' => $accountSicAttrDefs,
                default => null,
            }
        );
        $entityDefs->method('getAttribute')->willReturnCallback(
            fn (string $attr) => match ($attr) {
                'lastName' => $lastNameAttrDefs,
                'id' => $idAttrDefs,
                'accountName' => $accountNameAttrDefs,
                'accountSicCode' => $accountSicAttrDefs,
                default => throw new \RuntimeException("Unexpected attribute: $attr"),
            }
        );
        $entityDefs->method('hasRelation')->willReturnCallback(
            fn (string $rel) => $rel === 'account'
        );
        $entityDefs->method('getRelation')->willReturnCallback(
            fn (string $rel) => $rel === 'account'
                ? $accountRelDefs
                : throw new \RuntimeException("Unexpected relation: $rel")
        );
        $entityDefs->method('tryGetField')->willReturnCallback(
            fn (string $field) => match ($field) {
                'emailAddress' => $hasEmailAddressField ? $emailFieldDefs : null,
                'phoneNumber' => $hasPhoneNumberField ? $phoneFieldDefs : null,
                default => null,
            }
        );
        $entityDefs->method('hasField')->willReturnCallback(
            fn (string $field) => match ($field) {
                'emailAddress' => $hasEmailAddressField,
                'phoneNumber' => $hasPhoneNumberField,
                default => false,
            }
        );
        $entityDefs->method('getField')->willReturnCallback(
            fn (string $field) => match ($field) {
                'emailAddress' => $emailFieldDefs,
                'phoneNumber' => $phoneFieldDefs,
                default => throw new \RuntimeException("Unexpected field: $field"),
            }
        );
        $entityDefs->method('getFieldList')->willReturn([]);

        $foreignDefs = $this->createMock(EntityDefs::class);
        $foreignDefs->method('tryGetField')->willReturn(null);
        $foreignDefs->method('getFieldList')->willReturn([]);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturnCallback(
            fn (string $type) => $type === $entityType ? $entityDefs : $foreignDefs
        );

        $importRecord = $this->createFakeEntity(ImportEntity::ENTITY_TYPE, 'import-1', false);
        $state->importRecord = $importRecord;

        $entityManager->method('getMapper')->willReturn($mapper);
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('getRepositoryByClass')->with(Attachment::class)->willReturn($attachmentRepo);
        $entityManager->method('getRDBRepository')->willReturnCallback(
            function (string $repoEntityType) use ($entityType, $targetRepo, $foreignEntityMap, $foreignEntityLookup): RDBRepository {
                if ($repoEntityType === $entityType) {
                    return $targetRepo;
                }

                $makeForeignSelectBuilder = function () use ($repoEntityType, $foreignEntityMap, $foreignEntityLookup): RDBSelectBuilder {
                    $capturedWhere = [];
                    $sb = $this->createMock(RDBSelectBuilder::class);
                    $sb->method('select')->willReturnSelf();
                    $sb->method('where')->willReturnCallback(
                        function (array $where) use (&$capturedWhere, $sb): RDBSelectBuilder {
                            $capturedWhere = $where;

                            return $sb;
                        }
                    );
                    $sb->method('findOne')->willReturnCallback(
                        function () use (&$capturedWhere, $repoEntityType, $foreignEntityMap, $foreignEntityLookup): ?CoreEntity {
                            if ($foreignEntityLookup !== null) {
                                $id = $foreignEntityLookup($repoEntityType, $capturedWhere);

                                return $id !== null ? $this->createFakeEntity($repoEntityType, $id, false) : null;
                            }

                            $lookupValue = $capturedWhere['name'] ?? $capturedWhere['sicCode'] ?? null;

                            if (is_string($lookupValue) && isset($foreignEntityMap[$repoEntityType][$lookupValue])) {
                                return $this->createFakeEntity($repoEntityType, $foreignEntityMap[$repoEntityType][$lookupValue], false);
                            }

                            return null;
                        }
                    );

                    return $sb;
                };

                $foreignRepo = $this->createMock(RDBRepository::class);
                $foreignRepo->method('clone')->willReturnCallback($makeForeignSelectBuilder);
                $foreignRepo->method('select')->willReturnCallback($makeForeignSelectBuilder);

                return $foreignRepo;
            }
        );

        $entityManager->method('getEntityById')->willReturnCallback(
            fn (string $type, string $id): CoreEntity => $this->createFakeEntity($type, $id, false)
        );

        $entityManager->method('getNewEntity')->willReturnCallback(
            function (string $type) use ($importRecord, $entityType, $returnNonCoreEntity): Entity {
                if ($type === ImportEntity::ENTITY_TYPE) {
                    return $importRecord;
                }

                if ($returnNonCoreEntity && $type === $entityType) {
                    return new \Espo\ORM\BaseEntity($type, [
                        'attributes' => [
                            'id' => ['type' => Entity::ID],
                            'lastName' => ['type' => Entity::VARCHAR],
                        ],
                    ]);
                }

                return $this->createFakeEntity($type, null, true);
            }
        );

        $entityManager->method('saveEntity')->willReturnCallback(
            function (Entity $entity) use ($entityType, $onSaveContact, $state): void {
                if ($entity->getEntityType() === $entityType) {
                    if ($onSaveContact !== null) {
                        $onSaveContact($entity);
                    }

                    if (!$entity->hasId()) {
                        $entity->set(Attribute::ID, 'gen-' . ($state->nextId++));
                    }
                }
            }
        );

        $entityManager->method('createEntity')->willReturnCallback(
            function (string $type, array $data) use ($state, $onCreateError): CoreEntity {
                if ($type === ImportError::ENTITY_TYPE) {
                    if ($onCreateError !== null) {
                        $onCreateError($data);
                    }

                    $state->errors[] = $data;
                }

                $entity = $this->createFakeEntity($type, 'created-' . ($state->nextId++), false);
                $entity->setMultiple($data);

                return $entity;
            }
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('checkEntityEdit')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('createUserAcl')->willReturn($this->createMock(Acl::class));

        $systemRestriction = $this->createMock(SystemRestriction::class);
        $systemRestriction->method('checkEntityTypeWrite')->willReturn(true);

        $user = $this->createMock(User::class);
        $user->method('isEffectiveAdmin')->willReturn(true);
        $user->method('getId')->willReturn('user-1');
        $user->method('hasId')->willReturn(true);

        $fileStorageManager = $this->createMock(FileStorageManager::class);
        $fileStorageManager->method('getContents')->with($attachment)->willReturn($csv);

        $recordService = $this->createMock(RecordService::class);
        $recordServiceContainer = $this->createMock(RecordServiceContainer::class);
        $recordServiceContainer->method('get')->with($entityType)->willReturn($recordService);

        $fieldValidationManager = $this->createMock(FieldValidationManager::class);
        $fieldValidationManager->method('processAll')->willReturnCallback(
            fn (Entity $entity): array => $onValidate !== null ? $onValidate($entity) : []
        );

        $linkCheck = $this->createMock(LinkCheck::class);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            static fn (string $className): object => match ($className) {
                FieldValidationManager::class => $fieldValidationManager,
                LinkCheck::class => $linkCheck,
                default => throw new \RuntimeException("Unexpected createWithBinding: $className"),
            }
        );

        $assignmentCheckerManager = $this->createMock(AssignmentCheckerManager::class);
        $assignmentCheckerManager->method('check')->willReturn(true);

        $assignmentCheckerHelper = $this->createMock(AssignmentCheckerHelper::class);
        $assignmentCheckerHelper->method('hasAssignedUsersField')->willReturn(false);
        $assignmentCheckerHelper->method('hasAssignedUserField')->willReturn(false);

        $currencyConfig = $this->createMock(CurrencyConfig::class);
        $currencyConfig->method('getDefaultCurrency')->willReturn('USD');

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            fn (mixed $key) => $key === ['entityDefs', $entityType, 'fields'] ? $metadataFields : []
        );

        $import = $this->createImport([
            'aclManager' => $aclManager,
            'entityManager' => $entityManager,
            'metadata' => $metadata,
            'user' => $user,
            'fileStorageManager' => $fileStorageManager,
            'recordServiceContainer' => $recordServiceContainer,
            'fieldValidationManager' => $fieldValidationManager,
            'currencyConfig' => $currencyConfig,
            'systemRestriction' => $systemRestriction,
            'assignmentCheckerManager' => $assignmentCheckerManager,
            'assignmentCheckerHelper' => $assignmentCheckerHelper,
            'injectableFactory' => $injectableFactory,
            'selectBuilderFactory' => $this->createSelectBuilderFactoryMock(),
        ]);

        $import
            ->setEntityType($entityType)
            ->setAttachmentId('att-1')
            ->setAttributeList($attributeList);

        return [
            'import' => $import,
            'state' => $state,
        ];
    }

    private function createFakeEntity(string $entityType, ?string $id, bool $isNew): CoreEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'deleted' => ['type' => Entity::BOOL],
                'lastName' => ['type' => Entity::VARCHAR],
                'accountId' => ['type' => Entity::ID],
                'accountName' => [
                    'type' => Entity::FOREIGN,
                    AttributeParam::FOREIGN => 'name',
                    AttributeParam::RELATION => 'account',
                ],
                'accountSicCode' => [
                    'type' => Entity::FOREIGN,
                    AttributeParam::FOREIGN => 'sicCode',
                    AttributeParam::RELATION => 'account',
                ],
                'status' => ['type' => Entity::VARCHAR],
                'lastIndex' => ['type' => Entity::INT],
                'entityType' => ['type' => Entity::VARCHAR],
                'entityId' => ['type' => Entity::VARCHAR],
                'fileId' => ['type' => Entity::VARCHAR],
                'params' => ['type' => Entity::JSON_OBJECT],
                'attributeList' => ['type' => Entity::JSON_ARRAY],
                'importId' => ['type' => Entity::VARCHAR],
                'isImported' => ['type' => Entity::BOOL],
                'isUpdated' => ['type' => Entity::BOOL],
                'isDuplicate' => ['type' => Entity::BOOL],
                'type' => ['type' => Entity::VARCHAR],
                'rowIndex' => ['type' => Entity::INT],
                'exportRowIndex' => ['type' => Entity::INT],
                'row' => ['type' => Entity::JSON_ARRAY],
                'validationFailures' => ['type' => Entity::JSON_ARRAY],
            ],
            'relations' => [
                'account' => [
                    'type' => Entity::BELONGS_TO,
                    RelationParam::ENTITY => 'Account',
                    'key' => 'accountId',
                ],
            ],
        ];

        $entity = $entityType === ImportEntity::ENTITY_TYPE
            ? new ImportEntity($entityType, $defs)
            : new CoreEntity($entityType, $defs);

        if ($id !== null) {
            $entity->set(Attribute::ID, $id);
        }

        if (!$isNew) {
            $entity->setAsNotNew();
            $entity->setAsFetched();
        }

        return $entity;
    }
}
