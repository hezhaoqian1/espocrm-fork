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

namespace tests\unit\Espo\Core;

use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentCheckerHelper;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\AclManager;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\FieldValidation\Exceptions\ValidationError;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\ORM\EntityManager;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\Mapper\Util as MapperUtil;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\Tools\Import\Import;
use Espo\Tools\Import\Params as ImportParams;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Wave #209 TDD regressions closing Strict Quality Auditor (eb4b150d) HIGH bug in Wave #207:
 * - Import::parseUpdateByLookupValue() returning raw stdClass / PHP array for JSON_OBJECT / JSON_ARRAY,
 *   which crashed BaseQueryComposer::quote() with PHP 8.4 TypeError on JSON_OBJECT / nested arrays and
 *   miscompiled JSON_ARRAY into SQL IN (...) / FALSE (causing silent lookup misses & duplicate creation).
 */
class Wave209AuditFixesTest extends TestCase
{
    public function testImportUpdateByJsonObjectReturnsDbSerializedJsonStringAndCompilesCleanSql(): void
    {
        $rawDefs = $this->getAccountDefsRaw();
        $import = $this->createImport($rawDefs);
        $parseLookup = new ReflectionMethod(Import::class, 'parseUpdateByLookupValue');

        $rawJsonObj = '{"k":"v","u":"中文","url":"https://a.com"}';
        $expectedJsonObj = MapperUtil::prepareValue(
            Entity::JSON_OBJECT,
            (object) ['k' => 'v', 'u' => '中文', 'url' => 'https://a.com']
        );
        $lookupObj = $parseLookup->invoke($import, 'meta', $rawJsonObj);

        $this->assertIsString(
            $lookupObj,
            'Auditor eb4b150d HIGH: parseUpdateByLookupValue() for JSON_OBJECT must return a JSON string, never raw stdClass.'
        );
        $this->assertSame(
            $expectedJsonObj,
            $lookupObj,
            'JSON_OBJECT updateBy lookup string must match ORM\\Mapper\\Util::prepareValue() byte-for-byte.'
        );

        $composer = $this->createMysqlComposer($rawDefs);
        $select = SelectBuilder::create()
            ->from('Account')
            ->select([Attribute::ID])
            ->where(['meta' => $lookupObj])
            ->build();

        $sql = $composer->composeSelect($select);
        $this->assertStringContainsString("account.meta = '" . $expectedJsonObj . "'", $sql);

        $pgComposer = $this->createPostgresqlComposer($rawDefs);
        $pgSql = $pgComposer->composeSelect($select);
        $this->assertStringContainsString('"account"."meta" = \'' . $expectedJsonObj . "'", $pgSql);
    }

    public function testImportUpdateByJsonArrayReturnsDbSerializedJsonStringsAndAvoidsSqlInMiscompilation(): void
    {
        $rawDefs = $this->getAccountDefsRaw();
        $import = $this->createImport($rawDefs);
        $parseLookup = new ReflectionMethod(Import::class, 'parseUpdateByLookupValue');

        $lookupArrJson = $parseLookup->invoke($import, 'tags', '["a","b"]');
        $lookupArrCsv = $parseLookup->invoke($import, 'tags', 'a, b');
        $lookupArrEmpty = $parseLookup->invoke($import, 'tags', '[]');
        $lookupArrNested = $parseLookup->invoke($import, 'tags', '[{"k":"v"}]');
        $lookupUrls = $parseLookup->invoke($import, 'urls', 'https://a.com/hello world, https://b.com');

        $this->assertSame('["a","b"]', $lookupArrJson);
        $this->assertSame('["a","b"]', $lookupArrCsv);
        $this->assertSame('[]', $lookupArrEmpty);
        $this->assertSame('[{"k":"v"}]', $lookupArrNested);
        $this->assertSame(
            MapperUtil::prepareValue(Entity::JSON_ARRAY, ['https://a.com/hello%20world', 'https://b.com']),
            $lookupUrls
        );

        // Invalid UTF-8 bytes in CSV fallback path trigger JsonException -> ValidationError.
        $utf8ValidationError = false;
        try {
            $parseLookup->invoke($import, 'tags', "ok,\xB1\x31");
        } catch (ValidationError) {
            $utf8ValidationError = true;
        }
        $this->assertTrue($utf8ValidationError, 'Malformed UTF-8 in JSON_ARRAY CSV updateBy cell must throw ValidationError.');

        $composer = $this->createMysqlComposer($rawDefs);
        $select = SelectBuilder::create()
            ->from('Account')
            ->select([Attribute::ID])
            ->where([
                'tags' => $lookupArrJson,
                'urls' => $lookupArrEmpty,
            ])
            ->build();

        $sql = $composer->composeSelect($select);
        $this->assertStringContainsString("account.tags = '[\"a\",\"b\"]'", $sql);
        $this->assertStringContainsString("account.urls = '[]'", $sql);
        $this->assertStringNotContainsString(' IN (', $sql);

        $pgSql = $this->createPostgresqlComposer($rawDefs)->composeSelect($select);
        $this->assertStringContainsString('"account"."tags" = \'["a","b"]\'', $pgSql);
        $this->assertStringContainsString('"account"."urls" = \'[]\'', $pgSql);
        $this->assertStringNotContainsString(' IN (', $pgSql);
    }

    /**
     * @return array<string, mixed>
     */
    private function getAccountDefsRaw(): array
    {
        return [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'meta' => ['type' => Entity::JSON_OBJECT],
                'tags' => ['type' => Entity::JSON_ARRAY],
                'urls' => ['type' => Entity::JSON_ARRAY],
            ],
            'fields' => [
                'meta' => ['type' => 'jsonObject'],
                'tags' => ['type' => 'multiEnum'],
                'urls' => ['type' => 'urlMultiple'],
            ],
            'relations' => [],
        ];
    }

    /**
     * @param array<string, mixed> $rawDefs
     */
    private function createImport(array $rawDefs): Import
    {
        $entityDefs = EntityDefs::fromRaw($rawDefs, 'Account');
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $import = new Import(
            $this->createMock(AclManager::class),
            $em,
            $this->createMock(Metadata::class),
            $this->createMock(User::class),
            $this->createMock(FileStorageManager::class),
            $this->createMock(RecordServiceContainer::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(Log::class),
            $this->createMock(FieldValidationManager::class),
            $this->createMock(PhoneNumberSanitizer::class),
            $this->createMock(CurrencyConfig::class),
            $this->createMock(SystemRestriction::class),
            $this->createMock(AssignmentCheckerManager::class),
            $this->createMock(AssignmentCheckerHelper::class),
            $this->createMock(InjectableFactory::class),
            $this->createMock(SelectBuilderFactory::class),
        );
        $import->setEntityType('Account');
        $import->setParams(
            ImportParams::create()
                ->withAction(ImportParams::ACTION_CREATE_AND_UPDATE)
                ->withUpdateBy([1])
                ->withSkipDuplicateChecking()
        );

        return $import;
    }

    /**
     * @param array<string, mixed> $rawDefs
     */
    private function createMysqlComposer(array $rawDefs): MysqlQueryComposer
    {
        [$pdo, $entityFactory, $ormMetadata] = $this->createComposerDeps($rawDefs);

        return new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata);
    }

    /**
     * @param array<string, mixed> $rawDefs
     */
    private function createPostgresqlComposer(array $rawDefs): PostgresqlQueryComposer
    {
        [$pdo, $entityFactory, $ormMetadata] = $this->createComposerDeps($rawDefs);

        return new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata);
    }

    /**
     * @param array<string, mixed> $rawDefs
     * @return array{PDO, EntityFactory, OrmMetadata}
     */
    private function createComposerDeps(array $rawDefs): array
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            static fn (string $v): string => "'" . str_replace("'", "\\'", $v) . "'"
        );
        $ormMetadata = new OrmMetadata(
            new class ($rawDefs) implements MetadataDataProvider {
                /** @param array<string, mixed> $defs */
                public function __construct(private array $defs) {}

                /** @return array<string, mixed> */
                public function get(): array
                {
                    return ['Account' => $this->defs];
                }
            }
        );

        $em = $this->createMock(EntityManager::class);
        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            static fn (string $type): BaseEntity => new BaseEntity($type, $rawDefs, $em)
        );

        return [$pdo, $entityFactory, $ormMetadata];
    }
}
