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

namespace tests\unit\Espo\Core\Select\Text;

use Espo\Core\Container;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Select\Text\ConfigProvider;
use Espo\Core\Select\Text\DefaultFilter;
use Espo\Core\Select\Text\Filter\Data;
use Espo\Core\Select\Text\FilterFactory;
use Espo\Core\Select\Text\MetadataProvider;
use Espo\Core\Utils\Metadata as AppMetadata;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs;
use Espo\ORM\Defs\DefsData;
use Espo\ORM\Entity;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Where\Comparison as Cmp;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class DefaultFilterTest extends TestCase
{
    private const string ENTITY_TYPE = 'Contact';

    /** @var MetadataProvider&MockObject */
    private MetadataProvider $metadataProvider;

    /** @var ConfigProvider&MockObject */
    private ConfigProvider $config;

    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;

    /** @var QueryExecutor&MockObject */
    private QueryExecutor $queryExecutor;

    private MysqlQueryComposer $mysqlComposer;
    private PostgresqlQueryComposer $pgsqlComposer;

    protected function setUp(): void
    {
        $this->metadataProvider = $this->createMock(MetadataProvider::class);
        $this->config = $this->createMock(ConfigProvider::class);
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->queryExecutor = $this->createMock(QueryExecutor::class);

        $this->config->method('getMinLengthForContentSearch')->willReturn(4);
        $this->config->method('useContainsForVarchar')->willReturn(false);
        $this->config->method('getPersonNameFormat')->willReturn('firstLast');

        $this->metadataProvider->method('getUseContainsAttributeList')->willReturn([]);
        $this->metadataProvider->method('getAttributeType')->willReturnMap([
            [self::ENTITY_TYPE, 'firstName', Entity::VARCHAR],
            [self::ENTITY_TYPE, 'lastName', Entity::VARCHAR],
            [self::ENTITY_TYPE, 'emailAddress', Entity::VARCHAR],
            [self::ENTITY_TYPE, 'phoneNumber', Entity::VARCHAR],
            [self::ENTITY_TYPE, 'phoneNumberNumeric', Entity::VARCHAR],
        ]);
        $this->metadataProvider->method('getFieldType')->willReturnMap([
            [self::ENTITY_TYPE, 'firstName', FieldType::VARCHAR],
            [self::ENTITY_TYPE, 'lastName', FieldType::VARCHAR],
            [self::ENTITY_TYPE, 'emailAddress', FieldType::EMAIL],
            [self::ENTITY_TYPE, 'phoneNumber', FieldType::PHONE],
        ]);

        $ormMetadata = $this->createOrmMetadata($this->getStandardOrmMetadataArray());
        $defs = new Defs(new DefsData($ormMetadata));

        $this->entityManager->method('getDefs')->willReturn($defs);
        $this->entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $this->entityManager->method('getQueryExecutor')->willReturn($this->queryExecutor);

        $entityFactory = $this->createEntityFactory($ormMetadata);

        $mysqlPdo = $this->createMysqlMockPdo();
        $pgsqlPdo = $this->createPgsqlMockPdo();

        $this->mysqlComposer = new MysqlQueryComposer($mysqlPdo, $entityFactory, $ormMetadata);
        $this->pgsqlComposer = new PostgresqlQueryComposer($pgsqlPdo, $entityFactory, $ormMetadata);
    }

    public function testEmailPreResolveZeroMatchesOmitsSubqueryBranch(): void
    {
        $capturedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $capturedQueries[] = $query;

                return $this->createStatementMock([]);
            });

        $filter = $this->createFilter();
        $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);

        $filter->apply(
            $outerBuilder,
            Data::create('Smith', ['firstName', 'emailAddress'])
        );

        $outerQuery = $outerBuilder->build();

        $this->assertCount(1, $capturedQueries);

        $mysqlPreSql = $this->mysqlComposer->composeSelect($capturedQueries[0]);
        $pgsqlPreSql = $this->pgsqlComposer->composeSelect($capturedQueries[0]);

        $this->assertStringContainsString('SELECT DISTINCT eea.entity_id AS `entityId`', $mysqlPreSql);
        $this->assertStringContainsString("emailAddress.lower LIKE LOWER('Smith%')", $mysqlPreSql);
        $this->assertStringContainsString("eea.entity_type = 'Contact'", $mysqlPreSql);
        $this->assertStringContainsString('LIMIT 0, 1001', $mysqlPreSql);
        $this->assertSame(1, substr_count($mysqlPreSql, 'eea.deleted = 0'));

        $this->assertStringContainsString('SELECT DISTINCT "eea"."entity_id" AS "entityId"', $pgsqlPreSql);
        $this->assertStringContainsString("\"emailAddress\".\"lower\" ILIKE LOWER('Smith%')", $pgsqlPreSql);
        $this->assertStringContainsString("\"eea\".\"entity_type\" = 'Contact'", $pgsqlPreSql);
        $this->assertStringContainsString('LIMIT 1001 OFFSET 0', $pgsqlPreSql);
        $this->assertSame(1, substr_count($pgsqlPreSql, '"eea"."deleted" = false'));

        $mysqlOuterSql = $this->mysqlComposer->composeSelect($outerQuery);
        $pgsqlOuterSql = $this->pgsqlComposer->composeSelect($outerQuery);

        $this->assertStringContainsString("WHERE (contact.first_name LIKE 'Smith%') AND contact.deleted = 0", $mysqlOuterSql);
        $this->assertStringNotContainsString('entity_email_address', $mysqlOuterSql);
        $this->assertStringNotContainsString('email_address', $mysqlOuterSql);

        $this->assertStringContainsString("WHERE (\"contact\".\"first_name\" ILIKE 'Smith%') AND \"contact\".\"deleted\" = false", $pgsqlOuterSql);
        $this->assertStringNotContainsString('entity_email_address', $pgsqlOuterSql);
        $this->assertStringNotContainsString('email_address', $pgsqlOuterSql);
    }

    public function testEmailAndPhoneBothZeroMatchesEmitsIdIsNull(): void
    {
        $this->config->method('usePhoneNumberNumericSearch')->willReturn(false);

        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(fn (): PDOStatement => $this->createStatementMock([]));

        $filter = $this->createFilter();
        $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);

        $filter->apply(
            $outerBuilder,
            Data::create('555', ['emailAddress', 'phoneNumber'])
        );

        $outerQuery = $outerBuilder->build();

        $this->assertSame([Attribute::ID => null], $this->getWhereClause($outerQuery));

        $mysqlOuterSql = $this->mysqlComposer->composeSelect($outerQuery);
        $pgsqlOuterSql = $this->pgsqlComposer->composeSelect($outerQuery);

        $this->assertStringContainsString('contact.id IS NULL', $mysqlOuterSql);
        $this->assertStringContainsString('"contact"."id" IS NULL', $pgsqlOuterSql);
    }

    public function testEmailPreResolveMatchesEmitsStrictStringIdInList(): void
    {
        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn(
                $this->createStatementMock([
                    ['entityId' => '12345'],
                    ['entityId' => 67890],
                    ['entityId' => 'abc-1'],
                    ['entityId' => '12345'],
                    ['entityId' => ''],
                    ['entityId' => null],
                ])
            );

        $filter = $this->createFilter();
        $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);

        $filter->apply(
            $outerBuilder,
            Data::create('Smith', ['firstName', 'emailAddress'])
        );

        $outerQuery = $outerBuilder->build();
        $whereClause = $this->getWhereClause($outerQuery);

        $this->assertArrayHasKey('OR', $whereClause);
        $orItems = $whereClause['OR'];
        $this->assertIsArray($orItems);
        $this->assertIsArray($orItems[1]['id='] ?? null);

        foreach ($orItems[1]['id='] as $id) {
            $this->assertIsString($id);
        }

        $this->assertSame(
            [
                ['firstName*' => 'Smith%'],
                ['id=' => ['12345', '67890', 'abc-1']],
            ],
            $orItems
        );

        $mysqlOuterSql = $this->mysqlComposer->composeSelect($outerQuery);
        $pgsqlOuterSql = $this->pgsqlComposer->composeSelect($outerQuery);

        $this->assertStringContainsString(
            "((contact.first_name LIKE 'Smith%') OR (contact.id IN ('12345','67890','abc-1')))",
            $mysqlOuterSql
        );
        $this->assertStringContainsString(
            "((\"contact\".\"first_name\" ILIKE 'Smith%') OR (\"contact\".\"id\" IN ('12345','67890','abc-1')))",
            $pgsqlOuterSql
        );
    }

    public function testEmailPreResolveExactLimit1000EmitsIdInList(): void
    {
        $rows = [];
        $expectedIds = [];

        for ($i = 1; $i <= 1000; $i++) {
            $id = (string) $i;
            $rows[] = ['entityId' => $id];
            $expectedIds[] = $id;
        }

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatementMock($rows));

        $filter = $this->createFilter();
        $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);

        $filter->apply(
            $outerBuilder,
            Data::create('Smith', ['firstName', 'emailAddress'])
        );

        $whereClause = $this->getWhereClause($outerBuilder->build());

        $this->assertSame(
            [
                ['firstName*' => 'Smith%'],
                ['id=' => $expectedIds],
            ],
            $whereClause['OR']
        );
    }

    public function testEmailPreResolveOverflow1001FallsBackToLike(): void
    {
        $rows = [];

        for ($i = 1; $i <= 1001; $i++) {
            $rows[] = ['entityId' => 'id-' . $i];
        }

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatementMock($rows, expectCloseCursor: true));

        $filter = $this->createFilter();
        $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);

        $filter->apply(
            $outerBuilder,
            Data::create('Smith', ['firstName', 'emailAddress'])
        );

        $whereClause = $this->getWhereClause($outerBuilder->build());

        $this->assertSame(
            [
                ['firstName*' => 'Smith%'],
                ['emailAddress*' => 'Smith%'],
            ],
            $whereClause['OR']
        );
    }

    public function testEmailPreResolveEscapingParityWithApostrophe(): void
    {
        $capturedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $capturedQueries[] = $query;

                return $this->createStatementMock([['entityId' => 'contact-1']]);
            });

        $filter = $this->createFilter();
        $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);

        $filter->apply(
            $outerBuilder,
            Data::create("O'Brien", ['firstName', 'emailAddress'])
        );

        $this->assertCount(1, $capturedQueries);

        $mysqlPreSql = $this->mysqlComposer->composeSelect($capturedQueries[0]);
        $pgsqlPreSql = $this->pgsqlComposer->composeSelect($capturedQueries[0]);

        $this->assertStringContainsString("emailAddress.lower LIKE LOWER('O\\\\\\'Brien%')", $mysqlPreSql);
        $this->assertStringContainsString("\"emailAddress\".\"lower\" ILIKE LOWER('O\\''Brien%')", $pgsqlPreSql);
    }

    public function testLeadingWildcardsAndContainsSkipPreResolution(): void
    {
        $this->queryExecutor
            ->expects($this->never())
            ->method('execute');

        $filter = $this->createFilter();

        // Leading '%'
        $qbPercent = SelectBuilder::create()->from(self::ENTITY_TYPE);
        $filter->apply($qbPercent, Data::create('%smith', ['firstName', 'emailAddress']));
        $this->assertSame(
            [
                ['firstName*' => '%smith%'],
                ['emailAddress*' => '%smith%'],
            ],
            $this->getWhereClause($qbPercent->build())['OR']
        );

        // Leading '_'
        $qbUnderscore = SelectBuilder::create()->from(self::ENTITY_TYPE);
        $filter->apply($qbUnderscore, Data::create('_smith', ['firstName', 'emailAddress']));
        $this->assertSame(
            [
                ['firstName*' => '_smith%'],
                ['emailAddress*' => '_smith%'],
            ],
            $this->getWhereClause($qbUnderscore->build())['OR']
        );

        // Empty expression with skipWildcards
        $qbEmpty = SelectBuilder::create()->from(self::ENTITY_TYPE);
        $filter->apply(
            $qbEmpty,
            Data::create('', ['firstName', 'emailAddress'])->withSkipWildcards(true)
        );
        $this->assertSame(
            [
                ['firstName*' => ''],
                ['emailAddress*' => ''],
            ],
            $this->getWhereClause($qbEmpty->build())['OR']
        );

        // Contains search enabled for varchar (prepends '%')
        $containsConfig = $this->createMock(ConfigProvider::class);
        $containsConfig->method('getMinLengthForContentSearch')->willReturn(4);
        $containsConfig->method('useContainsForVarchar')->willReturn(true);

        $containsFilter = new DefaultFilter(
            self::ENTITY_TYPE,
            $this->metadataProvider,
            $containsConfig,
            $this->entityManager
        );

        $qbContains = SelectBuilder::create()->from(self::ENTITY_TYPE);
        $containsFilter->apply($qbContains, Data::create('smith', ['firstName', 'emailAddress']));
        $this->assertSame(
            [
                ['firstName*' => '%smith%'],
                ['emailAddress*' => '%smith%'],
            ],
            $this->getWhereClause($qbContains->build())['OR']
        );
    }

    public function testSingleAttributeWithoutFullTextSkipsPreResolution(): void
    {
        $this->queryExecutor
            ->expects($this->never())
            ->method('execute');

        $filter = $this->createFilter();
        $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);

        $filter->apply(
            $outerBuilder,
            Data::create('Smith', ['emailAddress'])
        );

        $this->assertSame(
            ['emailAddress*' => 'Smith%'],
            $this->getWhereClause($outerBuilder->build())['OR']
        );
    }

    public function testSingleAttributeWithFullTextTriggersPreResolution(): void
    {
        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatementMock([['entityId' => 'c-1']]));

        $filter = $this->createFilter();
        $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);

        $ftsWhere = Cmp::equal(Expr::column('firstName'), 'Smith');

        $filter->apply(
            $outerBuilder,
            Data::create('Smith', ['emailAddress'])->withFullTextSearchWhereItem($ftsWhere)
        );

        $this->assertSame(
            [
                ['id=' => ['c-1']],
                ['firstName=' => 'Smith'],
            ],
            $this->getWhereClause($outerBuilder->build())['OR']
        );
    }

    public function testPhoneNonNumericPreResolve(): void
    {
        $this->config->method('usePhoneNumberNumericSearch')->willReturn(false);

        $capturedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $capturedQueries[] = $query;

                return $this->createStatementMock([['entityId' => '55501']]);
            });

        $filter = $this->createFilter();
        $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);

        $filter->apply(
            $outerBuilder,
            Data::create('555-01', ['firstName', 'phoneNumber'])
        );

        $this->assertCount(1, $capturedQueries);

        $mysqlPreSql = $this->mysqlComposer->composeSelect($capturedQueries[0]);
        $pgsqlPreSql = $this->pgsqlComposer->composeSelect($capturedQueries[0]);

        $this->assertStringContainsString('SELECT DISTINCT epn.entity_id AS `entityId`', $mysqlPreSql);
        $this->assertStringContainsString("phoneNumber.name LIKE '555-01%'", $mysqlPreSql);
        $this->assertStringContainsString("epn.entity_type = 'Contact'", $mysqlPreSql);
        $this->assertStringContainsString('LIMIT 0, 1001', $mysqlPreSql);
        $this->assertSame(1, substr_count($mysqlPreSql, 'epn.deleted = 0'));

        $this->assertStringContainsString('SELECT DISTINCT "epn"."entity_id" AS "entityId"', $pgsqlPreSql);
        $this->assertStringContainsString("\"phoneNumber\".\"name\" ILIKE '555-01%'", $pgsqlPreSql);
        $this->assertStringContainsString("\"epn\".\"entity_type\" = 'Contact'", $pgsqlPreSql);
        $this->assertStringContainsString('LIMIT 1001 OFFSET 0', $pgsqlPreSql);
        $this->assertSame(1, substr_count($pgsqlPreSql, '"epn"."deleted" = false'));

        $this->assertSame(
            [
                ['firstName*' => '555-01%'],
                ['id=' => ['55501']],
            ],
            $this->getWhereClause($outerBuilder->build())['OR']
        );
    }

    public function testPhoneNumericInternationalPreferredCodesCombinedOrPreResolve(): void
    {
        $this->config->method('usePhoneNumberNumericSearch')->willReturn(true);
        $this->config->method('isPhoneNumberInternational')->willReturn(true);
        $this->config->method('getPreferredPhoneNumberCountryCodes')->willReturn(['1', '44']);

        $capturedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $capturedQueries[] = $query;

                return $this->createStatementMock([
                    ['entityId' => '10001'],
                    ['entityId' => 'contact-b'],
                ]);
            });

        $filter = $this->createFilter();
        $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);

        $filter->apply(
            $outerBuilder,
            Data::create('555-123', ['firstName', 'phoneNumber'])
        );

        $this->assertCount(1, $capturedQueries);

        $mysqlPreSql = $this->mysqlComposer->composeSelect($capturedQueries[0]);
        $pgsqlPreSql = $this->pgsqlComposer->composeSelect($capturedQueries[0]);

        $this->assertStringContainsString(
            "((phoneNumber.numeric LIKE '555123%') OR (phoneNumber.numeric LIKE '1555123%') OR (phoneNumber.numeric LIKE '44555123%'))",
            $mysqlPreSql
        );
        $this->assertStringContainsString('LIMIT 0, 1001', $mysqlPreSql);

        $this->assertStringContainsString(
            "((\"phoneNumber\".\"numeric\" ILIKE '555123%') OR (\"phoneNumber\".\"numeric\" ILIKE '1555123%') OR (\"phoneNumber\".\"numeric\" ILIKE '44555123%'))",
            $pgsqlPreSql
        );
        $this->assertStringContainsString('LIMIT 1001 OFFSET 0', $pgsqlPreSql);

        $outerQuery = $outerBuilder->build();

        $this->assertSame(
            [
                ['firstName*' => '555-123%'],
                ['id=' => ['10001', 'contact-b']],
            ],
            $this->getWhereClause($outerQuery)['OR']
        );

        $pgsqlOuterSql = $this->pgsqlComposer->composeSelect($outerQuery);
        $this->assertStringContainsString(
            "((\"contact\".\"first_name\" ILIKE '555-123%') OR (\"contact\".\"id\" IN ('10001','contact-b')))",
            $pgsqlOuterSql
        );
    }

    public function testPhoneNumericInternationalOverflowFallsBackToAllLikeBranches(): void
    {
        $this->config->method('usePhoneNumberNumericSearch')->willReturn(true);
        $this->config->method('isPhoneNumberInternational')->willReturn(true);
        $this->config->method('getPreferredPhoneNumberCountryCodes')->willReturn(['1', '44']);

        $rows = [];

        for ($i = 1; $i <= 1001; $i++) {
            $rows[] = ['entityId' => 'id-' . $i];
        }

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatementMock($rows, expectCloseCursor: true));

        $filter = $this->createFilter();
        $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);

        $filter->apply(
            $outerBuilder,
            Data::create('555', ['firstName', 'phoneNumber'])
        );

        $this->assertSame(
            [
                ['firstName*' => '555%'],
                ['phoneNumberNumeric*' => '555%'],
                ['phoneNumberNumeric*' => '1555%'],
                ['phoneNumberNumeric*' => '44555%'],
            ],
            $this->getWhereClause($outerBuilder->build())['OR']
        );
    }

    public function testPhoneNumericInternationalWithLeadingWildcardInPatternOrCodeSkipsPreResolve(): void
    {
        $this->config->method('usePhoneNumberNumericSearch')->willReturn(true);
        $this->config->method('isPhoneNumberInternational')->willReturn(true);
        $this->config->method('getPreferredPhoneNumberCountryCodes')->willReturn(['1', '%44']);

        $this->queryExecutor
            ->expects($this->never())
            ->method('execute');

        $filter = $this->createFilter();

        // Preferred code starts with '%'
        $qb1 = SelectBuilder::create()->from(self::ENTITY_TYPE);
        $filter->apply($qb1, Data::create('555', ['firstName', 'phoneNumber']));

        $this->assertSame(
            [
                ['firstName*' => '555%'],
                ['phoneNumberNumeric*' => '555%'],
                ['phoneNumberNumeric*' => '1555%'],
                ['phoneNumberNumeric*' => '%44555%'],
            ],
            $this->getWhereClause($qb1->build())['OR']
        );

        // Filter starts with '%'
        $qb2 = SelectBuilder::create()->from(self::ENTITY_TYPE);
        $filter->apply($qb2, Data::create('%555', ['firstName', 'phoneNumber']));

        $this->assertSame(
            [
                ['firstName*' => '%555%'],
                ['phoneNumberNumeric*' => '%555%'],
                ['phoneNumberNumeric*' => '1%555%'],
                ['phoneNumberNumeric*' => '%44%555%'],
            ],
            $this->getWhereClause($qb2->build())['OR']
        );
    }

    public function testPhoneNumericInternationalZeroMatchesOmitsPhoneBranch(): void
    {
        $this->config->method('usePhoneNumberNumericSearch')->willReturn(true);
        $this->config->method('isPhoneNumberInternational')->willReturn(true);
        $this->config->method('getPreferredPhoneNumberCountryCodes')->willReturn(['1']);

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatementMock([]));

        $filter = $this->createFilter();
        $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);

        $filter->apply(
            $outerBuilder,
            Data::create('555', ['firstName', 'phoneNumber'])
        );

        $this->assertSame(
            ['firstName*' => '555%'],
            $this->getWhereClause($outerBuilder->build())['OR']
        );
    }

    public function testMissingOrmDefsFallsBackToLikeWithoutExecutingQuery(): void
    {
        $incompleteMeta = $this->createOrmMetadata([
            self::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'firstName' => ['type' => Entity::VARCHAR],
                    'emailAddress' => ['type' => Entity::VARCHAR],
                ],
            ],
        ]);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn(new Defs(new DefsData($incompleteMeta)));
        $entityManager->expects($this->never())->method('getQueryExecutor');

        $filter = new DefaultFilter(
            self::ENTITY_TYPE,
            $this->metadataProvider,
            $this->config,
            $entityManager
        );

        $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);
        $filter->apply($outerBuilder, Data::create('Smith', ['firstName', 'emailAddress']));

        $this->assertSame(
            [
                ['firstName*' => 'Smith%'],
                ['emailAddress*' => 'Smith%'],
            ],
            $this->getWhereClause($outerBuilder->build())['OR']
        );
    }

    public function testFilterFactoryInjectsEntityManagerIntoDefaultFilter(): void
    {
        $container = $this->createMock(Container::class);
        $appMetadata = $this->createMock(AppMetadata::class);
        $user = $this->createMock(User::class);

        $services = [
            'metadataProvider' => [$this->metadataProvider, MetadataProvider::class],
            'config' => [$this->config, ConfigProvider::class],
            'entityManager' => [$this->entityManager, EntityManager::class],
        ];

        $container->method('has')->willReturnCallback(
            fn (string $name): bool => isset($services[$name])
        );
        $container->method('get')->willReturnCallback(
            fn (string $name): object => $services[$name][0]
        );
        $container->method('getClass')->willReturnCallback(
            fn (string $name): ReflectionClass => new ReflectionClass($services[$name][1])
        );

        $appMetadata->method('get')->willReturn(null);

        $injectableFactory = new InjectableFactory($container);
        $factory = new FilterFactory($appMetadata, $injectableFactory);

        $filter = $factory->create(self::ENTITY_TYPE, $user);

        $this->assertInstanceOf(DefaultFilter::class, $filter);

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->createStatementMock([['entityId' => 'injected-1']]));

        $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);
        $filter->apply($outerBuilder, Data::create('Smith', ['firstName', 'emailAddress']));

        $this->assertSame(
            [
                ['firstName*' => 'Smith%'],
                ['id=' => ['injected-1']],
            ],
            $this->getWhereClause($outerBuilder->build())['OR']
        );
    }

    public function testPhoneNumericNonInternationalPreResolve(): void
    {
        $this->config->method('usePhoneNumberNumericSearch')->willReturn(true);
        $this->config->method('isPhoneNumberInternational')->willReturn(false);

        $capturedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $capturedQueries[] = $query;

                return $this->createStatementMock([['entityId' => '99001']]);
            });

        $filter = $this->createFilter();
        $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);

        $filter->apply(
            $outerBuilder,
            Data::create('(555) 222', ['firstName', 'phoneNumber'])
        );

        $this->assertCount(1, $capturedQueries);

        $mysqlPreSql = $this->mysqlComposer->composeSelect($capturedQueries[0]);
        $pgsqlPreSql = $this->pgsqlComposer->composeSelect($capturedQueries[0]);

        $this->assertStringContainsString("phoneNumber.numeric LIKE '555222%'", $mysqlPreSql);
        $this->assertStringContainsString("\"phoneNumber\".\"numeric\" ILIKE '555222%'", $pgsqlPreSql);

        $this->assertSame(
            [
                ['firstName*' => '(555) 222%'],
                ['id=' => ['99001']],
            ],
            $this->getWhereClause($outerBuilder->build())['OR']
        );
    }

    public function testPhoneNumericInternationalLeadingPlusUsesSinglePattern(): void
    {
        $this->config->method('usePhoneNumberNumericSearch')->willReturn(true);
        $this->config->method('isPhoneNumberInternational')->willReturn(true);
        $this->config->method('getPreferredPhoneNumberCountryCodes')->willReturn(['1', '44']);

        $capturedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $capturedQueries[] = $query;

                return $this->createStatementMock([['entityId' => '77777']]);
            });

        $filter = $this->createFilter();
        $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);

        $filter->apply(
            $outerBuilder,
            Data::create('+1-555', ['firstName', 'phoneNumber'])
        );

        $this->assertCount(1, $capturedQueries);

        $mysqlPreSql = $this->mysqlComposer->composeSelect($capturedQueries[0]);

        $this->assertStringContainsString("phoneNumber.numeric LIKE '1555%'", $mysqlPreSql);
        $this->assertStringNotContainsString('441555%', $mysqlPreSql);
    }

    public function testEmailPreResolveEscapingParityWithBackslash(): void
    {
        $capturedQueries = [];

        $this->queryExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedQueries): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $capturedQueries[] = $query;

                return $this->createStatementMock([['entityId' => 'contact-bs-1']]);
            });

        $filter = $this->createFilter();
        $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);

        $filter->apply(
            $outerBuilder,
            Data::create('a\\b', ['firstName', 'emailAddress'])
        );

        $this->assertCount(1, $capturedQueries);

        $mysqlPreSql = $this->mysqlComposer->composeSelect($capturedQueries[0]);
        $pgsqlPreSql = $this->pgsqlComposer->composeSelect($capturedQueries[0]);

        // Compare against standard fallback Email.php where.LIKE composition.
        $fallbackFilter = new DefaultFilter(
            self::ENTITY_TYPE,
            $this->metadataProvider,
            $this->config,
            null
        );
        $fallbackBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);
        $fallbackFilter->apply(
            $fallbackBuilder,
            Data::create('a\\b', ['firstName', 'emailAddress'])
        );

        $mysqlFallbackSql = $this->mysqlComposer->composeSelect($fallbackBuilder->build());
        $pgsqlFallbackSql = $this->pgsqlComposer->composeSelect($fallbackBuilder->build());

        $expectedMysqlPredicate = "emailAddress.lower LIKE LOWER('a\\\\\\\\b%')";
        $expectedPgsqlPredicate = "\"emailAddress\".\"lower\" ILIKE LOWER('a\\\\b%')";

        $this->assertStringContainsString($expectedMysqlPredicate, $mysqlFallbackSql);
        $this->assertStringContainsString($expectedMysqlPredicate, $mysqlPreSql);

        $this->assertStringContainsString($expectedPgsqlPredicate, $pgsqlFallbackSql);
        $this->assertStringContainsString($expectedPgsqlPredicate, $pgsqlPreSql);
    }

    public function testEmailCustomWhereLikeOverridesFailClosed(): void
    {
        $standardLike = $this->getStandardEmailLikeWhere(self::ENTITY_TYPE);

        $extraPrimary = $standardLike;
        $extraPrimary['whereClause']['id=s']['whereClause']['primary'] = true;

        $extraInvalid = $standardLike;
        $extraInvalid['whereClause']['id=s']['whereClause']['emailAddress.invalid'] = false;

        $customSql = $standardLike;
        $customSql['sql'] = 'contact.id IN (SELECT entity_id FROM custom_email)';

        $customJoins = $standardLike;
        $customJoins['joins'] = [['emailAddresses']];

        $customLeftJoins = $standardLike;
        $customLeftJoins['leftJoins'] = [['emailAddresses']];

        $customJoin = $standardLike;
        $customJoin['customJoin'] = 'JOIN custom_tbl ON custom_tbl.id = contact.id';

        $customTable = $standardLike;
        $customTable['whereClause']['id=s']['from'] = 'CustomEntityEmailAddress';

        $wrongEntityType = $standardLike;
        $wrongEntityType['whereClause']['id=s']['whereClause']['entityType'] = 'Account';

        $cases = [
            'extraPrimary' => ['LIKE' => $extraPrimary],
            'extraInvalid' => ['LIKE' => $extraInvalid],
            'customSql' => ['LIKE' => $customSql],
            'customJoins' => ['LIKE' => $customJoins],
            'customLeftJoins' => ['LIKE' => $customLeftJoins],
            'customJoin' => ['LIKE' => $customJoin],
            'customTable' => ['LIKE' => $customTable],
            'wrongEntityType' => ['LIKE' => $wrongEntityType],
            'missingLike' => [],
            'missingWhere' => null,
        ];

        foreach ($cases as $label => $whereOverride) {
            $meta = $this->getStandardOrmMetadataArray();

            if ($whereOverride === null) {
                unset($meta[self::ENTITY_TYPE]['attributes']['emailAddress']['where']);
            } else {
                $meta[self::ENTITY_TYPE]['attributes']['emailAddress']['where'] = $whereOverride;
            }

            $filter = $this->createFilterWithNoQueryExpected($meta);
            $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);

            $filter->apply($outerBuilder, Data::create('Smith', ['firstName', 'emailAddress']));

            $this->assertSame(
                [
                    ['firstName*' => 'Smith%'],
                    ['emailAddress*' => 'Smith%'],
                ],
                $this->getWhereClause($outerBuilder->build())['OR'],
                "Case '$label' must fail closed to Cmp::like."
            );
        }
    }

    public function testPhoneCustomWhereLikeOverridesFailClosed(): void
    {
        // Non-numeric phoneNumber overrides
        $standardNameLike = $this->getStandardPhoneLikeWhere(self::ENTITY_TYPE, 'name');

        $extraPrimary = $standardNameLike;
        $extraPrimary['whereClause']['id=s']['whereClause']['primary'] = true;

        $extraInvalid = $standardNameLike;
        $extraInvalid['whereClause']['id=s']['whereClause']['phoneNumber.invalid'] = false;

        $customSql = $standardNameLike;
        $customSql['sql'] = 'contact.id IN (SELECT entity_id FROM custom_phone)';

        $customLeftJoins = $standardNameLike;
        $customLeftJoins['leftJoins'] = [['phoneNumbers']];

        $customTable = $standardNameLike;
        $customTable['whereClause']['id=s']['from'] = 'CustomEntityPhoneNumber';

        $nonNumericConfig = $this->createMock(ConfigProvider::class);
        $nonNumericConfig->method('getMinLengthForContentSearch')->willReturn(4);
        $nonNumericConfig->method('useContainsForVarchar')->willReturn(false);
        $nonNumericConfig->method('usePhoneNumberNumericSearch')->willReturn(false);

        $cases = [
            'extraPrimary' => ['LIKE' => $extraPrimary],
            'extraInvalid' => ['LIKE' => $extraInvalid],
            'customSql' => ['LIKE' => $customSql],
            'customLeftJoins' => ['LIKE' => $customLeftJoins],
            'customTable' => ['LIKE' => $customTable],
            'missingWhere' => null,
        ];

        foreach ($cases as $label => $whereOverride) {
            $meta = $this->getStandardOrmMetadataArray();

            if ($whereOverride === null) {
                unset($meta[self::ENTITY_TYPE]['attributes']['phoneNumber']['where']);
            } else {
                $meta[self::ENTITY_TYPE]['attributes']['phoneNumber']['where'] = $whereOverride;
            }

            $filter = $this->createFilterWithNoQueryExpected($meta, $nonNumericConfig);
            $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);

            $filter->apply($outerBuilder, Data::create('555-01', ['firstName', 'phoneNumber']));

            $this->assertSame(
                [
                    ['firstName*' => '555-01%'],
                    ['phoneNumber*' => '555-01%'],
                ],
                $this->getWhereClause($outerBuilder->build())['OR'],
                "Phone non-numeric case '$label' must fail closed to Cmp::like."
            );
        }

        // Numeric + international phoneNumberNumeric overrides
        $standardNumericLike = $this->getStandardPhoneLikeWhere(self::ENTITY_TYPE, 'numeric');

        $numericExtraPrimary = $standardNumericLike;
        $numericExtraPrimary['whereClause']['id=s']['whereClause']['primary'] = true;

        $numericWrongColumn = $this->getStandardPhoneLikeWhere(self::ENTITY_TYPE, 'name');

        $numericCustomSql = $standardNumericLike;
        $numericCustomSql['sql'] = 'contact.id IN (SELECT entity_id FROM custom_phone)';

        $intlConfig = $this->createMock(ConfigProvider::class);
        $intlConfig->method('getMinLengthForContentSearch')->willReturn(4);
        $intlConfig->method('useContainsForVarchar')->willReturn(false);
        $intlConfig->method('usePhoneNumberNumericSearch')->willReturn(true);
        $intlConfig->method('isPhoneNumberInternational')->willReturn(true);
        $intlConfig->method('getPreferredPhoneNumberCountryCodes')->willReturn(['1']);

        $numericCases = [
            'extraPrimary' => ['LIKE' => $numericExtraPrimary],
            'wrongColumn' => ['LIKE' => $numericWrongColumn],
            'customSql' => ['LIKE' => $numericCustomSql],
            'missingWhere' => null,
        ];

        foreach ($numericCases as $label => $whereOverride) {
            $meta = $this->getStandardOrmMetadataArray();

            if ($whereOverride === null) {
                unset($meta[self::ENTITY_TYPE]['attributes']['phoneNumberNumeric']['where']);
            } else {
                $meta[self::ENTITY_TYPE]['attributes']['phoneNumberNumeric']['where'] = $whereOverride;
            }

            $filter = $this->createFilterWithNoQueryExpected($meta, $intlConfig);
            $outerBuilder = SelectBuilder::create()->from(self::ENTITY_TYPE);

            $filter->apply($outerBuilder, Data::create('555', ['firstName', 'phoneNumber']));

            $this->assertSame(
                [
                    ['firstName*' => '555%'],
                    ['phoneNumberNumeric*' => '555%'],
                    ['phoneNumberNumeric*' => '1555%'],
                ],
                $this->getWhereClause($outerBuilder->build())['OR'],
                "Phone numeric case '$label' must fail closed to Cmp::like."
            );
        }
    }

    public function testStorableEmailAndPhoneFailClosed(): void
    {
        $meta = $this->getStandardOrmMetadataArray();
        $meta[self::ENTITY_TYPE]['attributes']['emailAddress']['notStorable'] = false;
        $meta[self::ENTITY_TYPE]['attributes']['phoneNumber']['notStorable'] = false;
        $meta[self::ENTITY_TYPE]['attributes']['phoneNumberNumeric']['notStorable'] = false;

        // Email storable
        $emailFilter = $this->createFilterWithNoQueryExpected($meta);
        $qbEmail = SelectBuilder::create()->from(self::ENTITY_TYPE);
        $emailFilter->apply($qbEmail, Data::create('Smith', ['firstName', 'emailAddress']));
        $this->assertSame(
            [
                ['firstName*' => 'Smith%'],
                ['emailAddress*' => 'Smith%'],
            ],
            $this->getWhereClause($qbEmail->build())['OR']
        );

        // Phone non-numeric storable
        $nonNumericConfig = $this->createMock(ConfigProvider::class);
        $nonNumericConfig->method('getMinLengthForContentSearch')->willReturn(4);
        $nonNumericConfig->method('useContainsForVarchar')->willReturn(false);
        $nonNumericConfig->method('usePhoneNumberNumericSearch')->willReturn(false);

        $phoneFilter = $this->createFilterWithNoQueryExpected($meta, $nonNumericConfig);
        $qbPhone = SelectBuilder::create()->from(self::ENTITY_TYPE);
        $phoneFilter->apply($qbPhone, Data::create('555-01', ['firstName', 'phoneNumber']));
        $this->assertSame(
            [
                ['firstName*' => '555-01%'],
                ['phoneNumber*' => '555-01%'],
            ],
            $this->getWhereClause($qbPhone->build())['OR']
        );

        // Phone numeric storable
        $numericConfig = $this->createMock(ConfigProvider::class);
        $numericConfig->method('getMinLengthForContentSearch')->willReturn(4);
        $numericConfig->method('useContainsForVarchar')->willReturn(false);
        $numericConfig->method('usePhoneNumberNumericSearch')->willReturn(true);
        $numericConfig->method('isPhoneNumberInternational')->willReturn(false);

        $phoneNumericFilter = $this->createFilterWithNoQueryExpected($meta, $numericConfig);
        $qbPhoneNum = SelectBuilder::create()->from(self::ENTITY_TYPE);
        $phoneNumericFilter->apply($qbPhoneNum, Data::create('555-01', ['firstName', 'phoneNumber']));
        $this->assertSame(
            [
                ['firstName*' => '555-01%'],
                ['phoneNumberNumeric*' => '55501%'],
            ],
            $this->getWhereClause($qbPhoneNum->build())['OR']
        );
    }

    public function testForeignEmailAndPhoneFailClosed(): void
    {
        $meta = $this->getStandardOrmMetadataArray();
        $meta[self::ENTITY_TYPE]['attributes']['emailAddress']['type'] = Entity::FOREIGN;
        $meta[self::ENTITY_TYPE]['attributes']['phoneNumber']['type'] = Entity::FOREIGN;
        $meta[self::ENTITY_TYPE]['attributes']['phoneNumberNumeric']['type'] = Entity::FOREIGN;

        $foreignMetaProvider = $this->createMock(MetadataProvider::class);
        $foreignMetaProvider->method('getUseContainsAttributeList')->willReturn([]);
        $foreignMetaProvider->method('getAttributeRelationParam')->willReturn(null);
        $foreignMetaProvider->method('getAttributeType')->willReturnMap([
            [self::ENTITY_TYPE, 'firstName', Entity::VARCHAR],
            [self::ENTITY_TYPE, 'emailAddress', Entity::FOREIGN],
            [self::ENTITY_TYPE, 'phoneNumber', Entity::FOREIGN],
            [self::ENTITY_TYPE, 'phoneNumberNumeric', Entity::FOREIGN],
        ]);
        $foreignMetaProvider->method('getFieldType')->willReturnMap([
            [self::ENTITY_TYPE, 'firstName', FieldType::VARCHAR],
            [self::ENTITY_TYPE, 'emailAddress', FieldType::EMAIL],
            [self::ENTITY_TYPE, 'phoneNumber', FieldType::PHONE],
        ]);

        // Email FOREIGN
        $emailFilter = $this->createFilterWithNoQueryExpected($meta, null, $foreignMetaProvider);
        $qbEmail = SelectBuilder::create()->from(self::ENTITY_TYPE);
        $emailFilter->apply($qbEmail, Data::create('Smith', ['firstName', 'emailAddress']));
        $this->assertSame(
            [
                ['firstName*' => 'Smith%'],
                ['emailAddress*' => 'Smith%'],
            ],
            $this->getWhereClause($qbEmail->build())['OR']
        );

        // Phone non-numeric FOREIGN
        $nonNumericConfig = $this->createMock(ConfigProvider::class);
        $nonNumericConfig->method('getMinLengthForContentSearch')->willReturn(4);
        $nonNumericConfig->method('useContainsForVarchar')->willReturn(false);
        $nonNumericConfig->method('usePhoneNumberNumericSearch')->willReturn(false);

        $phoneFilter = $this->createFilterWithNoQueryExpected($meta, $nonNumericConfig, $foreignMetaProvider);
        $qbPhone = SelectBuilder::create()->from(self::ENTITY_TYPE);
        $phoneFilter->apply($qbPhone, Data::create('555-01', ['firstName', 'phoneNumber']));
        $this->assertSame(
            [
                ['firstName*' => '555-01%'],
                ['phoneNumber*' => '555-01%'],
            ],
            $this->getWhereClause($qbPhone->build())['OR']
        );

        // Phone numeric FOREIGN
        $numericConfig = $this->createMock(ConfigProvider::class);
        $numericConfig->method('getMinLengthForContentSearch')->willReturn(4);
        $numericConfig->method('useContainsForVarchar')->willReturn(false);
        $numericConfig->method('usePhoneNumberNumericSearch')->willReturn(true);
        $numericConfig->method('isPhoneNumberInternational')->willReturn(true);
        $numericConfig->method('getPreferredPhoneNumberCountryCodes')->willReturn(['1']);

        $phoneNumFilter = $this->createFilterWithNoQueryExpected($meta, $numericConfig, $foreignMetaProvider);
        $qbPhoneNum = SelectBuilder::create()->from(self::ENTITY_TYPE);
        $phoneNumFilter->apply($qbPhoneNum, Data::create('555', ['firstName', 'phoneNumber']));
        $this->assertSame(
            [
                ['firstName*' => '555%'],
                ['phoneNumberNumeric*' => '555%'],
                ['phoneNumberNumeric*' => '1555%'],
            ],
            $this->getWhereClause($qbPhoneNum->build())['OR']
        );
    }

    public function testMissingEmailOrPhoneRelationFailClosed(): void
    {
        // Missing emailAddresses relation
        $noEmailRelMeta = $this->getStandardOrmMetadataArray();
        unset($noEmailRelMeta[self::ENTITY_TYPE]['relations']['emailAddresses']);

        $emailFilter = $this->createFilterWithNoQueryExpected($noEmailRelMeta);
        $qbEmail = SelectBuilder::create()->from(self::ENTITY_TYPE);
        $emailFilter->apply($qbEmail, Data::create('Smith', ['firstName', 'emailAddress']));
        $this->assertSame(
            [
                ['firstName*' => 'Smith%'],
                ['emailAddress*' => 'Smith%'],
            ],
            $this->getWhereClause($qbEmail->build())['OR']
        );

        // Missing phoneNumbers relation (both non-numeric and numeric)
        $noPhoneRelMeta = $this->getStandardOrmMetadataArray();
        unset($noPhoneRelMeta[self::ENTITY_TYPE]['relations']['phoneNumbers']);

        $nonNumericConfig = $this->createMock(ConfigProvider::class);
        $nonNumericConfig->method('getMinLengthForContentSearch')->willReturn(4);
        $nonNumericConfig->method('useContainsForVarchar')->willReturn(false);
        $nonNumericConfig->method('usePhoneNumberNumericSearch')->willReturn(false);

        $phoneFilter = $this->createFilterWithNoQueryExpected($noPhoneRelMeta, $nonNumericConfig);
        $qbPhone = SelectBuilder::create()->from(self::ENTITY_TYPE);
        $phoneFilter->apply($qbPhone, Data::create('555-01', ['firstName', 'phoneNumber']));
        $this->assertSame(
            [
                ['firstName*' => '555-01%'],
                ['phoneNumber*' => '555-01%'],
            ],
            $this->getWhereClause($qbPhone->build())['OR']
        );

        $numericConfig = $this->createMock(ConfigProvider::class);
        $numericConfig->method('getMinLengthForContentSearch')->willReturn(4);
        $numericConfig->method('useContainsForVarchar')->willReturn(false);
        $numericConfig->method('usePhoneNumberNumericSearch')->willReturn(true);
        $numericConfig->method('isPhoneNumberInternational')->willReturn(false);

        $phoneNumFilter = $this->createFilterWithNoQueryExpected($noPhoneRelMeta, $numericConfig);
        $qbPhoneNum = SelectBuilder::create()->from(self::ENTITY_TYPE);
        $phoneNumFilter->apply($qbPhoneNum, Data::create('555-01', ['firstName', 'phoneNumber']));
        $this->assertSame(
            [
                ['firstName*' => '555-01%'],
                ['phoneNumberNumeric*' => '55501%'],
            ],
            $this->getWhereClause($qbPhoneNum->build())['OR']
        );
    }

    private function createFilter(): DefaultFilter
    {
        return new DefaultFilter(
            self::ENTITY_TYPE,
            $this->metadataProvider,
            $this->config,
            $this->entityManager
        );
    }

    /**
     * @return array<int|string, mixed>
     */
    private function getWhereClause(Select $query): array
    {
        return $query->getRaw()['whereClause'] ?? [];
    }

    /**
     * @param array<string, mixed> $ormMetadataArray
     */
    private function createFilterWithNoQueryExpected(
        array $ormMetadataArray,
        ?ConfigProvider $config = null,
        ?MetadataProvider $metadataProvider = null,
    ): DefaultFilter {
        $ormMetadata = $this->createOrmMetadata($ormMetadataArray);
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getDefs')->willReturn(new Defs(new DefsData($ormMetadata)));
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->expects($this->never())->method('getQueryExecutor');

        return new DefaultFilter(
            self::ENTITY_TYPE,
            $metadataProvider ?? $this->metadataProvider,
            $config ?? $this->config,
            $entityManager
        );
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function createStatementMock(array $rows, bool $expectCloseCursor = false): PDOStatement
    {
        $statement = $this->createMock(PDOStatement::class);
        $index = 0;

        $statement
            ->method('fetch')
            ->with(PDO::FETCH_ASSOC)
            ->willReturnCallback(function () use ($rows, &$index): array|false {
                if (!isset($rows[$index])) {
                    return false;
                }

                return $rows[$index++];
            });

        if ($expectCloseCursor) {
            $statement
                ->expects($this->once())
                ->method('closeCursor')
                ->willReturn(true);
        }

        return $statement;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createOrmMetadata(array $data): OrmMetadata
    {
        $provider = $this->createMock(MetadataDataProvider::class);
        $provider->method('get')->willReturn($data);

        return new OrmMetadata($provider);
    }

    private function createEntityFactory(OrmMetadata $ormMetadata): EntityFactory
    {
        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            fn (string $entityType): Entity => new BaseEntity(
                $entityType,
                $ormMetadata->get($entityType) ?? [],
                $this->entityManager
            )
        );

        return $entityFactory;
    }

    private function createMysqlMockPdo(): PDO
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            static fn (string $value): string => "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'"
        );

        return $pdo;
    }

    private function createPgsqlMockPdo(): PDO
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            static fn (string $value): string => "'" . str_replace("'", "''", $value) . "'"
        );

        return $pdo;
    }

    /**
     * @return array<string, mixed>
     */
    private function getStandardEmailLikeWhere(string $entityType): array
    {
        return [
            'whereClause' => [
                'id=s' => [
                    'from' => 'EntityEmailAddress',
                    'select' => ['entityId'],
                    'joins' => [
                        [
                            'emailAddress',
                            'emailAddress',
                            [
                                'emailAddress.id:' => 'emailAddressId',
                                'emailAddress.deleted' => false,
                            ],
                        ],
                    ],
                    'whereClause' => [
                        Attribute::DELETED => false,
                        'entityType' => $entityType,
                        'LIKE:(emailAddress.lower, LOWER:({value})):' => null,
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getStandardPhoneLikeWhere(string $entityType, string $column): array
    {
        return [
            'whereClause' => [
                'id=s' => [
                    'from' => 'EntityPhoneNumber',
                    'select' => ['entityId'],
                    'joins' => [
                        [
                            'phoneNumber',
                            'phoneNumber',
                            [
                                'phoneNumber.id:' => 'phoneNumberId',
                                'phoneNumber.deleted' => false,
                            ],
                        ],
                    ],
                    'whereClause' => [
                        Attribute::DELETED => false,
                        'entityType' => $entityType,
                        'phoneNumber.' . $column . '*' => '{value}',
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getStandardOrmMetadataArray(): array
    {
        return [
            self::ENTITY_TYPE => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'firstName' => ['type' => Entity::VARCHAR],
                    'lastName' => ['type' => Entity::VARCHAR],
                    'emailAddress' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'where' => [
                            'LIKE' => $this->getStandardEmailLikeWhere(self::ENTITY_TYPE),
                        ],
                    ],
                    'phoneNumber' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'where' => [
                            'LIKE' => $this->getStandardPhoneLikeWhere(self::ENTITY_TYPE, 'name'),
                        ],
                    ],
                    'phoneNumberNumeric' => [
                        'type' => Entity::VARCHAR,
                        'notStorable' => true,
                        'where' => [
                            'LIKE' => $this->getStandardPhoneLikeWhere(self::ENTITY_TYPE, 'numeric'),
                        ],
                    ],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                ],
                'relations' => [
                    'emailAddresses' => [
                        'type' => Entity::MANY_MANY,
                        'entity' => 'EmailAddress',
                        'relationName' => 'entityEmailAddress',
                        'midKeys' => ['entityId', 'emailAddressId'],
                        'conditions' => ['entityType' => self::ENTITY_TYPE],
                    ],
                    'phoneNumbers' => [
                        'type' => Entity::MANY_MANY,
                        'entity' => 'PhoneNumber',
                        'relationName' => 'entityPhoneNumber',
                        'midKeys' => ['entityId', 'phoneNumberId'],
                        'conditions' => ['entityType' => self::ENTITY_TYPE],
                    ],
                ],
            ],
            'EntityEmailAddress' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'entityId' => ['type' => Entity::FOREIGN_ID],
                    'emailAddressId' => ['type' => Entity::FOREIGN_ID],
                    'entityType' => ['type' => Entity::VARCHAR],
                    'primary' => ['type' => Entity::BOOL, 'default' => false],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                ],
                'relations' => [
                    'emailAddress' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'EmailAddress',
                        'key' => 'emailAddressId',
                        'foreignKey' => 'id',
                    ],
                ],
            ],
            'EmailAddress' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'lower' => ['type' => Entity::VARCHAR],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                ],
            ],
            'EntityPhoneNumber' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'entityId' => ['type' => Entity::FOREIGN_ID],
                    'phoneNumberId' => ['type' => Entity::FOREIGN_ID],
                    'entityType' => ['type' => Entity::VARCHAR],
                    'primary' => ['type' => Entity::BOOL, 'default' => false],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                ],
                'relations' => [
                    'phoneNumber' => [
                        'type' => Entity::BELONGS_TO,
                        'entity' => 'PhoneNumber',
                        'key' => 'phoneNumberId',
                        'foreignKey' => 'id',
                    ],
                ],
            ],
            'PhoneNumber' => [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'numeric' => ['type' => Entity::VARCHAR],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                ],
            ],
        ];
    }
}
