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

namespace tests\unit\Espo\Core\Select\Applier\Appliers;

use Espo\Core\Acl;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Select\Text\Applier as TextFilterApplier;
use Espo\Core\Select\Text\ConfigProvider;
use Espo\Core\Select\Text\DefaultFilter;
use Espo\Core\Select\Text\Filter\Data as FilterData;
use Espo\Core\Select\Text\FilterFactory;
use Espo\Core\Select\Text\FilterParams;
use Espo\Core\Select\Text\FullTextSearch\Data as FullTextSearchData;
use Espo\Core\Select\Text\FullTextSearch\DataComposer\Params as FullTextSearchDataComposerParams;
use Espo\Core\Select\Text\FullTextSearch\DataComposerFactory as FullTextSearchDataComposerFactory;
use Espo\Core\Select\Text\FullTextSearch\DefaultDataComposer as FullTextSearchDataComposer;
use Espo\Core\Select\Text\MetadataProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;

use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\Query\Part\Expression as Expr;
use Espo\ORM\Query\Part\Where\OrGroup;
use Espo\ORM\Query\SelectBuilder as QueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TextFilterApplierTest extends TestCase
{
    private $metadataProvider;
    private $queryBuilder;
    private $filterParams;
    private $config;
    private $fullTextSearchDataComposerFactory;
    private $filterFactory;
    private $applier;
    private $entityType;

    protected function setUp(): void
    {
        $user = $this->createMock(User::class);
        $this->metadataProvider = $this->createMock(MetadataProvider::class);
        $this->queryBuilder = $this->createMock(QueryBuilder::class);
        $this->filterParams = $this->createMock(FilterParams::class);
        $this->config = $this->createMock(Config::class);
        $this->fullTextSearchDataComposerFactory = $this->createMock(FullTextSearchDataComposerFactory::class);
        $this->filterFactory = $this->createMock(FilterFactory::class);

        $configProvider = $this->createMock(ConfigProvider::class);

        $acl = $this->createMock(Acl::class);

        $acl->expects($this->any())
            ->method('checkLink')
            ->willReturn(true);

        $acl->expects($this->any())
            ->method('tryCheck')
            ->willReturn(true);

        $acl->expects($this->any())
            ->method('getScopeForbiddenAttributeList')
            ->willReturn([]);

        $this->entityType = 'Test';

        $this->applier = new TextFilterApplier(
            $this->entityType,
            $user,
            $this->metadataProvider,
            $this->fullTextSearchDataComposerFactory,
            $this->filterFactory,
            $configProvider,
            $acl,
        );
    }

    public function testApply1()
    {
        $this->initTest(false);
    }

    public function testApply2()
    {
        $this->initTest(true);
    }

    public function testApply3()
    {
        $this->initTest(false, '1000');
    }

    protected function initTest(bool $noFullTextSearch = false, ?string $filter = null)
    {
        $filter = $filter ?? 'test';

        $filterParams = $this->createMock(FilterParams::class);

        $filterParams
            ->expects($this->any())
            ->method('noFullTextSearch')
            ->willReturn($noFullTextSearch);

        $this->config
            ->expects($this->any())
            ->method('get')
            ->willReturnMap(

                    [
                        ['textFilterUseContainsForVarchar', false],
                        ['textFilterContainsMinLength', 4],
                    ]

            );

        $configProvider = new ConfigProvider($this->config);

        $defaultFilter = new DefaultFilter(
            $this->entityType,
            $this->metadataProvider,
            $configProvider
        );

        $this->filterFactory
            ->expects($this->once())
            ->method('create')
            ->willReturn(
                $defaultFilter
            );

        $this->metadataProvider
            ->expects($this->any())
            ->method('getFullTextSearchOrderType')
            ->with($this->entityType)
            ->willReturn(null);

        $this->metadataProvider
            ->expects($this->any())
            ->method('getAttributeType')
            ->willReturnMap(

                    [
                        [$this->entityType, 'fieldVarchar', Entity::VARCHAR],
                        [$this->entityType, 'fieldText', Entity::TEXT],
                        [$this->entityType, 'fieldFullText', Entity::TEXT],
                        [$this->entityType, 'fieldInt', Entity::INT],
                        [$this->entityType, 'fieldForeign', Entity::FOREIGN],
                        ['ForeignEntityType', 'field', Entity::VARCHAR],
                    ]
            );

        $this->metadataProvider
            ->expects($this->any())
            ->method('getAttributeRelationParam')
            ->with($this->entityType, 'fieldForeign')
            ->willReturn('link1');

        $this->metadataProvider
            ->expects($this->any())
            ->method('getAttributeForeignParam')
            ->with($this->entityType, 'fieldForeign')
            ->willReturn('field');

        $this->metadataProvider
            ->expects($this->any())
            ->method('getRelationType')
            ->with($this->entityType, 'link2')
            ->willReturn(Entity::HAS_MANY);

        $this->metadataProvider
            ->expects($this->any())
            ->method('getRelationEntityType')
            ->willReturnMap([
                [$this->entityType, 'link1', 'ForeignEntityType'],
                [$this->entityType, 'link2', 'ForeignEntityType'],
            ]);

        $this->metadataProvider
            ->expects($this->any())
            ->method('getTextFilterAttributeList')
            ->with($this->entityType)
            ->willReturn(
                ['fieldVarchar', 'fieldText', 'fieldFullText', 'fieldInt', 'fieldForeign', 'link2.field']
            );

        if (!$noFullTextSearch) {
            $this->initFullTextSearchData($filter, ['fieldFullText'], 'TEST:(test)');
        }

        $expectedWhere = [
            ['fieldVarchar*' => $filter . '%'],
            ['fieldText*' => '%' . $filter . '%']
        ];

        if (is_numeric($filter)) {
            $expectedWhere[] = ['fieldInt=' => intval($filter)];
        }

        if ($noFullTextSearch) {
            $expectedWhere[] = ['fieldFullText*' => '%' . $filter . '%'];
        }

        $expectedWhere[] = ['fieldForeign*' => $filter . '%'];
        $expectedWhere[] = ['link2.field*' => $filter . '%'];

        if (!$noFullTextSearch) {
            $expectedWhere[] = ['NOT_EQUAL:(TEST:(test), 0):' => null];
        }

        $this->queryBuilder
            ->expects($this->once())
            ->method('where')
            ->with(OrGroup::fromRaw($expectedWhere));

        $c = $this->exactly(2);

        $this->queryBuilder
            ->expects($c)
            ->method('leftJoin')
            ->willReturnCallback(function ($link) use ($c) {
                if ($c->numberOfInvocations() === 1) {
                    $this->assertEquals('link1', $link);
                }

                if ($c->numberOfInvocations() === 2) {
                    $this->assertEquals('link2', $link);
                }

                return $this->queryBuilder;
            });

        $this->queryBuilder
            ->expects($this->once())
            ->method('distinct');

        $this->applier->apply($this->queryBuilder, $filter, $this->filterParams);
    }

    protected function initFullTextSearchData(string $filter, array $fieldList, string $expression)
    {
        $fullTextSearchData = $this->createMock(FullTextSearchData::class);

        $fullTextSearchDataComposer = $this->createMock(FullTextSearchDataComposer::class);

        $fullTextSearchDataComposerParams = FullTextSearchDataComposerParams::create();

        $this->fullTextSearchDataComposerFactory
            ->expects($this->once())
            ->method('create')
            ->with($this->entityType)
            ->willReturn($fullTextSearchDataComposer);

        $fullTextSearchData
            ->expects($this->any())
            ->method('getFieldList')
            ->willReturn($fieldList);

        $fullTextSearchData
            ->expects($this->any())
            ->method('getExpression')
            ->willReturn(Expr::create($expression));

        $fullTextSearchDataComposer
            ->expects($this->any())
            ->method('compose')
            ->with($filter, $fullTextSearchDataComposerParams)
            ->willReturn($fullTextSearchData);
    }

    public function testConfigProviderGetPersonNameFormat(): void
    {
        $config = $this->createMock(Config::class);
        $config
            ->expects($this->exactly(2))
            ->method('get')
            ->with('personNameFormat')
            ->willReturnOnConsecutiveCalls('lastFirstMiddle', null);

        $configProvider = new ConfigProvider($config);

        $this->assertSame('lastFirstMiddle', $configProvider->getPersonNameFormat());
        $this->assertNull($configProvider->getPersonNameFormat());
    }

    public function testMetadataProviderHasAttribute(): void
    {
        $metadata = $this->createMock(Metadata::class);
        $entityDefs = EntityDefs::fromRaw([
            'attributes' => [
                'firstName' => ['type' => Entity::VARCHAR],
                'lastName' => ['type' => Entity::VARCHAR],
            ],
        ], 'Contact');

        $ormDefs = $this->createMock(Defs::class);
        $ormDefs
            ->expects($this->any())
            ->method('getEntity')
            ->with('Contact')
            ->willReturn($entityDefs);

        $metadataProvider = new MetadataProvider($metadata, $ormDefs);

        $this->assertTrue($metadataProvider->hasAttribute('Contact', 'firstName'));
        $this->assertTrue($metadataProvider->hasAttribute('Contact', 'lastName'));
        $this->assertFalse($metadataProvider->hasAttribute('Contact', 'middleName'));
    }

    /**
     * @return array<string, array{?string, string[]}>
     */
    public static function personNameFormatProvider(): array
    {
        return [
            'null default' => [null, ['firstName', 'lastName']],
            'firstLast' => ['firstLast', ['firstName', 'lastName']],
            'lastFirst' => ['lastFirst', ['lastName', 'firstName']],
            'firstMiddleLast' => ['firstMiddleLast', ['firstName', 'middleName', 'lastName']],
            'lastFirstMiddle' => ['lastFirstMiddle', ['lastName', 'firstName', 'middleName']],
        ];
    }

    /**
     * @param string[] $expectedColumns
     */
    #[DataProvider('personNameFormatProvider')]
    public function testPersonNameSingleTokenFormats(?string $format, array $expectedColumns): void
    {
        $expectedWhere = array_map(
            static fn (string $column): array => [$column . '*' => 'Smith%'],
            $expectedColumns
        );

        $this->assertPersonNameFilter(
            filter: 'Smith',
            expectedWhere: $expectedWhere,
            personNameFormat: $format,
        );
    }

    public function testPersonNameSingleTokenPreservesEscaping(): void
    {
        $this->assertPersonNameFilter(
            filter: "O'Brien",
            expectedWhere: [
                ['firstName*' => "O\\'Brien%"],
                ['lastName*' => "O\\'Brien%"],
            ],
            personNameFormat: 'firstLast',
        );
    }

    /**
     * @return array<string, array{string, string, bool, bool, string[]}>
     */
    public static function personNameFallbackProvider(): array
    {
        return [
            'three-word with spaces' => ['John Paul Smith', 'John Paul Smith%', false, false, []],
            'multi-word with unicode nbsp' => ["John\u{00A0}Smith", "John\u{00A0}Smith%", false, false, []],
            'multi-word with unicode ideographic space' => ["John\u{3000}Smith", "John\u{3000}Smith%", false, false, []],
            'leading space' => [' Smith', ' Smith%', false, false, []],
            'trailing space' => ['Smith ', 'Smith %', false, false, []],
            'empty string' => ['', '%', false, false, []],
            'wildcard asterisk leading' => ['*Smith', '%Smith', false, false, []],
            'wildcard asterisk middle' => ['J*Smith', 'J%Smith', false, false, []],
            'literal percent' => ['Sm%th', 'Sm%th%', false, false, []],
            'literal underscore middle' => ['John_Smith', 'John_Smith%', false, false, []],
            'literal underscore leading' => ['_Smith', '_Smith%', false, false, []],
            'useContains via varchar config' => ['Smith', '%Smith%', true, false, []],
            'useContains via attribute list' => ['Smith', '%Smith%', false, false, ['name']],
            'explicit skipWildcards' => ['Smith', 'Smith', false, true, []],
        ];
    }

    /**
     * @param string[] $useContainsAttributeList
     */
    #[DataProvider('personNameFallbackProvider')]
    public function testPersonNameFallbacks(
        string $filter,
        string $expectedPattern,
        bool $useContainsForVarchar,
        bool $explicitSkipWildcards,
        array $useContainsAttributeList,
    ): void {
        if ($explicitSkipWildcards) {
            $this->assertPersonNameDirectDefaultFilter(
                filter: $filter,
                expectedWhere: ['name*' => $expectedPattern],
                skipWildcards: true,
            );

            return;
        }

        $this->assertPersonNameFilter(
            filter: $filter,
            expectedWhere: ['name*' => $expectedPattern],
            useContainsForVarchar: $useContainsForVarchar,
            useContainsAttributeList: $useContainsAttributeList,
        );
    }

    public function testPersonNameExpandsWhenShortFilterAndUseContainsForVarcharEnabled(): void
    {
        $this->assertPersonNameFilter(
            filter: 'Smi',
            expectedWhere: [
                ['firstName*' => 'Smi%'],
                ['lastName*' => 'Smi%'],
            ],
            personNameFormat: 'firstLast',
            useContainsForVarchar: true,
        );
    }

    public function testPersonNameCustomField(): void
    {
        $this->assertPersonNameFilter(
            filter: 'Smith',
            expectedWhere: [
                ['firstContactPerson*' => 'Smith%'],
                ['middleContactPerson*' => 'Smith%'],
                ['lastContactPerson*' => 'Smith%'],
            ],
            personNameFormat: 'firstMiddleLast',
            attribute: 'contactPerson',
            existingAttributes: ['firstContactPerson', 'middleContactPerson', 'lastContactPerson'],
        );
    }

    public function testPersonNameForeignLinkNotExpanded(): void
    {
        $this->config
            ->expects($this->any())
            ->method('get')
            ->willReturnMap([
                ['textFilterUseContainsForVarchar', false],
                ['textFilterContainsMinLength', 4],
                ['personNameFormat', 'firstLast'],
            ]);

        $configProvider = new ConfigProvider($this->config);

        $defaultFilter = new DefaultFilter(
            $this->entityType,
            $this->metadataProvider,
            $configProvider
        );

        $this->filterFactory
            ->expects($this->once())
            ->method('create')
            ->willReturn($defaultFilter);

        $this->metadataProvider
            ->expects($this->any())
            ->method('getFullTextSearchOrderType')
            ->with($this->entityType)
            ->willReturn(null);

        $this->metadataProvider
            ->expects($this->any())
            ->method('getRelationEntityType')
            ->with($this->entityType, 'contact')
            ->willReturn('Contact');

        $this->metadataProvider
            ->expects($this->any())
            ->method('getRelationType')
            ->with($this->entityType, 'contact')
            ->willReturn(Entity::BELONGS_TO);

        $this->metadataProvider
            ->expects($this->any())
            ->method('getAttributeType')
            ->with('Contact', 'name')
            ->willReturn(Entity::VARCHAR);

        $this->metadataProvider
            ->expects($this->any())
            ->method('getTextFilterAttributeList')
            ->with($this->entityType)
            ->willReturn(['contact.name']);

        $this->metadataProvider
            ->expects($this->any())
            ->method('getUseContainsAttributeList')
            ->with($this->entityType)
            ->willReturn([]);

        $this->metadataProvider
            ->expects($this->any())
            ->method('getFieldType')
            ->with('Contact', 'name')
            ->willReturn('personName');

        $this->queryBuilder
            ->expects($this->once())
            ->method('leftJoin')
            ->with('contact');

        $this->queryBuilder
            ->expects($this->once())
            ->method('where')
            ->with(OrGroup::fromRaw(['contact.name*' => 'Smith%']));

        $this->applier->apply($this->queryBuilder, 'Smith', $this->filterParams);
    }

    public function testPersonNameMissingMiddleAttributeFiltered(): void
    {
        $this->assertPersonNameFilter(
            filter: 'Smith',
            expectedWhere: [
                ['firstName*' => 'Smith%'],
                ['lastName*' => 'Smith%'],
            ],
            personNameFormat: 'firstMiddleLast',
            existingAttributes: ['firstName', 'lastName'],
        );
    }

    public function testPersonNameAllSubAttributesMissingFallsBackToAttribute(): void
    {
        $this->assertPersonNameFilter(
            filter: 'Smith',
            expectedWhere: ['name*' => 'Smith%'],
            personNameFormat: 'firstLast',
            existingAttributes: [],
        );
    }

    public function testPersonNameTwoTokenFirstLastAndLastFirst(): void
    {
        foreach ([null, 'firstLast', 'lastFirst'] as $format) {
            $this->setUp();
            $this->assertPersonNameFilter(
                filter: 'John Smith',
                expectedWhere: [
                    ['firstName*' => 'John Smith%'],
                    ['lastName*' => 'John Smith%'],
                    [
                        ['firstName*' => 'John'],
                        ['lastName*' => 'Smith%'],
                    ],
                    [
                        ['lastName*' => 'John'],
                        ['firstName*' => 'Smith%'],
                    ],
                ],
                personNameFormat: $format,
            );
        }
    }

    /**
     * @param array<int|string, mixed> $expectedWhere
     * @param string[] $useContainsAttributeList
     * @param ?string[] $existingAttributes
     */
    private function assertPersonNameFilter(
        string $filter,
        array $expectedWhere,
        ?string $personNameFormat = 'firstLast',
        bool $useContainsForVarchar = false,
        array $useContainsAttributeList = [],
        string $attribute = 'name',
        ?array $existingAttributes = null,
    ): void {
        $suffix = ucfirst($attribute);
        $existingAttributes ??= ['first' . $suffix, 'middle' . $suffix, 'last' . $suffix];

        $this->config
            ->expects($this->any())
            ->method('get')
            ->willReturnMap([
                ['textFilterUseContainsForVarchar', $useContainsForVarchar],
                ['textFilterContainsMinLength', 4],
                ['personNameFormat', $personNameFormat],
            ]);

        $configProvider = new ConfigProvider($this->config);

        $defaultFilter = new DefaultFilter(
            $this->entityType,
            $this->metadataProvider,
            $configProvider
        );

        $this->filterFactory
            ->expects($this->once())
            ->method('create')
            ->willReturn($defaultFilter);

        $this->metadataProvider
            ->expects($this->any())
            ->method('getFullTextSearchOrderType')
            ->with($this->entityType)
            ->willReturn(null);

        $this->metadataProvider
            ->expects($this->any())
            ->method('getAttributeType')
            ->with($this->entityType, $attribute)
            ->willReturn(Entity::VARCHAR);

        $this->metadataProvider
            ->expects($this->any())
            ->method('getFieldType')
            ->with($this->entityType, $attribute)
            ->willReturn(FieldType::PERSON_NAME);

        $this->metadataProvider
            ->expects($this->any())
            ->method('hasAttribute')
            ->willReturnCallback(
                fn (string $entityType, string $attr): bool =>
                    $entityType === $this->entityType && in_array($attr, $existingAttributes, true)
            );

        $this->metadataProvider
            ->expects($this->any())
            ->method('getTextFilterAttributeList')
            ->with($this->entityType)
            ->willReturn([$attribute]);

        $this->metadataProvider
            ->expects($this->any())
            ->method('getUseContainsAttributeList')
            ->with($this->entityType)
            ->willReturn($useContainsAttributeList);

        $this->queryBuilder
            ->expects($this->once())
            ->method('where')
            ->with(OrGroup::fromRaw($expectedWhere));

        $this->applier->apply($this->queryBuilder, $filter, $this->filterParams);
    }

    /**
     * @param array<int|string, mixed> $expectedWhere
     */
    private function assertPersonNameDirectDefaultFilter(
        string $filter,
        array $expectedWhere,
        bool $skipWildcards,
    ): void {
        $this->config
            ->expects($this->any())
            ->method('get')
            ->willReturnMap([
                ['textFilterUseContainsForVarchar', false],
                ['textFilterContainsMinLength', 4],
                ['personNameFormat', 'firstLast'],
            ]);

        $configProvider = new ConfigProvider($this->config);

        $defaultFilter = new DefaultFilter(
            $this->entityType,
            $this->metadataProvider,
            $configProvider
        );

        $this->metadataProvider
            ->expects($this->any())
            ->method('getAttributeType')
            ->with($this->entityType, 'name')
            ->willReturn(Entity::VARCHAR);

        $this->metadataProvider
            ->expects($this->any())
            ->method('getFieldType')
            ->with($this->entityType, 'name')
            ->willReturn(FieldType::PERSON_NAME);

        $this->metadataProvider
            ->expects($this->any())
            ->method('hasAttribute')
            ->willReturn(true);

        $this->metadataProvider
            ->expects($this->any())
            ->method('getUseContainsAttributeList')
            ->with($this->entityType)
            ->willReturn([]);

        $this->queryBuilder
            ->expects($this->once())
            ->method('where')
            ->with(OrGroup::fromRaw($expectedWhere));

        $data = FilterData::create($filter, ['name'])
            ->withSkipWildcards($skipWildcards);

        $defaultFilter->apply($this->queryBuilder, $data);
    }

    public function testFullTextSearchBlockedWhenFieldForbiddenFallsBackToAllowedLike(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->with('Case')->willReturn(['description']);
        $acl->method('getScopeForbiddenAttributeList')->with('Case')->willReturn(['description']);

        $metadataProvider = $this->createMock(MetadataProvider::class);
        $metadataProvider->method('getTextFilterAttributeList')->with('Case')->willReturn(['name', 'description']);
        $metadataProvider->method('getAttributeType')->willReturnMap([
            ['Case', 'name', Entity::VARCHAR],
            ['Case', 'description', Entity::TEXT],
        ]);
        $metadataProvider->method('getUseContainsAttributeList')->with('Case')->willReturn([]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnMap([
            ['textFilterUseContainsForVarchar', false],
            ['textFilterContainsMinLength', 4],
        ]);
        $configProvider = new ConfigProvider($config);

        $defaultFilter = new DefaultFilter('Case', $metadataProvider, $configProvider);
        $filterFactory = $this->createMock(FilterFactory::class);
        $filterFactory->expects($this->once())->method('create')->willReturn($defaultFilter);

        $ftsData = $this->createMock(FullTextSearchData::class);
        $ftsData->method('getFieldList')->willReturn(['name', 'description']);
        $ftsData->method('getColumnList')->willReturn(['name', 'description']);
        $ftsData->method('getExpression')->willReturn(Expr::create('MATCH_NATURAL_LANGUAGE:(name, description, \'secretword\')'));

        $ftsComposer = $this->createMock(FullTextSearchDataComposer::class);
        $ftsComposer->method('compose')->willReturn($ftsData);
        $ftsFactory = $this->createMock(FullTextSearchDataComposerFactory::class);
        $ftsFactory->method('create')->with('Case')->willReturn($ftsComposer);

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->expects($this->never())->method('order');
        $queryBuilder
            ->expects($this->once())
            ->method('where')
            ->with(OrGroup::fromRaw([
                'name*' => 'secretword%',
            ]));

        $applier = new TextFilterApplier(
            'Case',
            $this->createMock(User::class),
            $metadataProvider,
            $ftsFactory,
            $filterFactory,
            $configProvider,
            $acl,
        );

        $applier->apply($queryBuilder, 'secretword', $this->createMock(FilterParams::class));
    }

    public function testForceFullTextSearchEmitsImpossiblePredicateWhenColumnForbidden(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->with('Contact')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->with('Contact')->willReturn(['lastName']);

        $metadataProvider = $this->createMock(MetadataProvider::class);
        $configProvider = new ConfigProvider($this->createMock(Config::class));
        $defaultFilter = new DefaultFilter('Contact', $metadataProvider, $configProvider);

        $filterFactory = $this->createMock(FilterFactory::class);
        $filterFactory->expects($this->once())->method('create')->willReturn($defaultFilter);

        $ftsData = $this->createMock(FullTextSearchData::class);
        $ftsData->method('getFieldList')->willReturn(['name']);
        $ftsData->method('getColumnList')->willReturn(['firstName', 'lastName']);
        $ftsData->method('getExpression')->willReturn(Expr::create('MATCH_NATURAL_LANGUAGE:(firstName, lastName, \'secretword\')'));

        $ftsComposer = $this->createMock(FullTextSearchDataComposer::class);
        $ftsComposer->method('compose')->willReturn($ftsData);
        $ftsFactory = $this->createMock(FullTextSearchDataComposerFactory::class);
        $ftsFactory->method('create')->with('Contact')->willReturn($ftsComposer);

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->expects($this->never())->method('order');
        $queryBuilder
            ->expects($this->once())
            ->method('where')
            ->with(['id' => null]);

        $applier = new TextFilterApplier(
            'Contact',
            $this->createMock(User::class),
            $metadataProvider,
            $ftsFactory,
            $filterFactory,
            $configProvider,
            $acl,
        );

        $applier->apply($queryBuilder, 'ft:secretword', $this->createMock(FilterParams::class));
    }

    public function testAccessFilterChecksForbiddenFieldListAndEmitsImpossiblePredicateWhenAllForbidden(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturnMap([
            ['Note', ['post', 'account']],
            ['Account', []],
        ]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $metadataProvider = $this->createMock(MetadataProvider::class);
        $metadataProvider->method('getTextFilterAttributeList')->with('Note')->willReturn(['post', 'account.name']);
        $metadataProvider->method('getRelationEntityType')->with('Note', 'account')->willReturn('Account');

        $configProvider = new ConfigProvider($this->createMock(Config::class));
        $defaultFilter = new DefaultFilter('Note', $metadataProvider, $configProvider);
        $filterFactory = $this->createMock(FilterFactory::class);
        $filterFactory->expects($this->once())->method('create')->willReturn($defaultFilter);

        $ftsComposer = $this->createMock(FullTextSearchDataComposer::class);
        $ftsComposer->method('compose')->willReturn(null);
        $ftsFactory = $this->createMock(FullTextSearchDataComposerFactory::class);
        $ftsFactory->method('create')->with('Note')->willReturn($ftsComposer);

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->expects($this->never())->method('order');
        $queryBuilder
            ->expects($this->once())
            ->method('where')
            ->with(['id' => null]);

        $applier = new TextFilterApplier(
            'Note',
            $this->createMock(User::class),
            $metadataProvider,
            $ftsFactory,
            $filterFactory,
            $configProvider,
            $acl,
        );

        $applier->apply($queryBuilder, 'secretpost', $this->createMock(FilterParams::class));
    }

    public function testPersonNameLikeFallbackChecksFirstLastAndMiddleNameByFormat(): void
    {
        $run = function (array $forbiddenFields, array $forbiddenAttrs, ?string $personNameFormat, mixed $expectedWhere): void {
            $acl = $this->createMock(Acl::class);
            $acl->method('checkLink')->willReturn(true);
            $acl->method('tryCheck')->willReturn(true);
            $acl->method('getScopeForbiddenFieldList')->with('Contact')->willReturn($forbiddenFields);
            $acl->method('getScopeForbiddenAttributeList')->with('Contact')->willReturn($forbiddenAttrs);

            $metadataProvider = $this->createMock(MetadataProvider::class);
            $metadataProvider->method('getTextFilterAttributeList')->with('Contact')->willReturn(['name']);
            $metadataProvider->method('getFieldType')->with('Contact', 'name')->willReturn('personName');
            $metadataProvider->method('getAttributeType')->with('Contact', 'name')->willReturn(Entity::VARCHAR);
            $metadataProvider->method('getUseContainsAttributeList')->with('Contact')->willReturn([]);

            $config = $this->createMock(Config::class);
            $config->method('get')->willReturnMap([
                ['textFilterUseContainsForVarchar', false],
                ['textFilterContainsMinLength', 4],
                ['personNameFormat', $personNameFormat],
            ]);
            $configProvider = new ConfigProvider($config);

            $defaultFilter = new DefaultFilter('Contact', $metadataProvider, $configProvider);
            $filterFactory = $this->createMock(FilterFactory::class);
            $filterFactory->expects($this->once())->method('create')->willReturn($defaultFilter);

            $ftsComposer = $this->createMock(FullTextSearchDataComposer::class);
            $ftsComposer->method('compose')->willReturn(null);
            $ftsFactory = $this->createMock(FullTextSearchDataComposerFactory::class);
            $ftsFactory->method('create')->with('Contact')->willReturn($ftsComposer);

            $queryBuilder = $this->createMock(QueryBuilder::class);
            $queryBuilder->expects($this->once())->method('where')->with($expectedWhere);

            $applier = new TextFilterApplier(
                'Contact',
                $this->createMock(User::class),
                $metadataProvider,
                $ftsFactory,
                $filterFactory,
                $configProvider,
                $acl,
            );

            $applier->apply($queryBuilder, 'alice', $this->createMock(FilterParams::class));
        };

        // 1. Forbidden lastName blocks Contact.name LIKE search.
        $run([], ['lastName'], 'firstLast', ['id' => null]);
        // 2. Forbidden middleName under firstMiddleLast blocks Contact.name LIKE search.
        $run(['middleName'], ['middleName'], 'firstMiddleLast', ['id' => null]);
        // 3. Forbidden middleName under lastFirstMiddle blocks Contact.name LIKE search.
        $run(['middleName'], ['middleName'], 'lastFirstMiddle', ['id' => null]);
        // 4. Forbidden middleName under default firstLast still allows Contact.name LIKE search.
        $run(['middleName'], ['middleName'], 'firstLast', OrGroup::fromRaw(['name*' => 'alice%']));
    }

    public function testForeignAttributeInTextFilterEnforcesLinkForeignScopeAndForeignAttributeAcl(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);
        $acl->method('getScopeForbiddenFieldList')->willReturnMap([
            ['Contact', []],
            ['Account', ['type']],
        ]);
        $acl->method('getScopeForbiddenAttributeList')->willReturnMap([
            ['Contact', []],
            ['Account', ['type']],
        ]);

        $metadataProvider = $this->createMock(MetadataProvider::class);
        $metadataProvider->method('getTextFilterAttributeList')->with('Contact')->willReturn(['accountType', 'lastName']);
        $metadataProvider->method('getAttributeType')->willReturnMap([
            ['Contact', 'accountType', Entity::FOREIGN],
            ['Contact', 'lastName', Entity::VARCHAR],
        ]);
        $metadataProvider->method('getAttributeRelationParam')->with('Contact', 'accountType')->willReturn('account');
        $metadataProvider->method('getRelationEntityType')->with('Contact', 'account')->willReturn('Account');
        $metadataProvider->method('getAttributeForeignParam')->with('Contact', 'accountType')->willReturn('type');
        $metadataProvider->method('getUseContainsAttributeList')->with('Contact')->willReturn([]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnMap([
            ['textFilterUseContainsForVarchar', false],
            ['textFilterContainsMinLength', 4],
        ]);
        $configProvider = new ConfigProvider($config);

        $defaultFilter = new DefaultFilter('Contact', $metadataProvider, $configProvider);
        $filterFactory = $this->createMock(FilterFactory::class);
        $filterFactory->expects($this->once())->method('create')->willReturn($defaultFilter);

        $ftsComposer = $this->createMock(FullTextSearchDataComposer::class);
        $ftsComposer->method('compose')->willReturn(null);
        $ftsFactory = $this->createMock(FullTextSearchDataComposerFactory::class);
        $ftsFactory->method('create')->with('Contact')->willReturn($ftsComposer);

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->expects($this->never())->method('leftJoin');
        $queryBuilder
            ->expects($this->once())
            ->method('where')
            ->with(OrGroup::fromRaw(['lastName*' => 'partner%']));

        $applier = new TextFilterApplier(
            'Contact',
            $this->createMock(User::class),
            $metadataProvider,
            $ftsFactory,
            $filterFactory,
            $configProvider,
            $acl,
        );

        $applier->apply($queryBuilder, 'partner', $this->createMock(FilterParams::class));
    }

    public function testDottedForeignAttributeInTextFilterEnforcesForeignAcl(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('tryCheck')->willReturnCallback(
            static fn (string $scope): bool => $scope !== 'Account'
        );
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $metadataProvider = $this->createMock(MetadataProvider::class);
        $metadataProvider->method('getTextFilterAttributeList')->with('Meeting')->willReturn(['contact.accountName', 'name']);
        $metadataProvider->method('getRelationEntityType')->willReturnMap([
            ['Meeting', 'contact', 'Contact'],
            ['Contact', 'account', 'Account'],
        ]);
        $metadataProvider->method('getAttributeType')->willReturnMap([
            ['Contact', 'accountName', Entity::FOREIGN],
            ['Meeting', 'name', Entity::VARCHAR],
        ]);
        $metadataProvider->method('getAttributeRelationParam')->with('Contact', 'accountName')->willReturn('account');
        $metadataProvider->method('getAttributeForeignParam')->with('Contact', 'accountName')->willReturn('name');
        $metadataProvider->method('getUseContainsAttributeList')->with('Meeting')->willReturn([]);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnMap([
            ['textFilterUseContainsForVarchar', false],
            ['textFilterContainsMinLength', 4],
        ]);
        $configProvider = new ConfigProvider($config);

        $defaultFilter = new DefaultFilter('Meeting', $metadataProvider, $configProvider);
        $filterFactory = $this->createMock(FilterFactory::class);
        $filterFactory->expects($this->once())->method('create')->willReturn($defaultFilter);

        $ftsComposer = $this->createMock(FullTextSearchDataComposer::class);
        $ftsComposer->method('compose')->willReturn(null);
        $ftsFactory = $this->createMock(FullTextSearchDataComposerFactory::class);
        $ftsFactory->method('create')->with('Meeting')->willReturn($ftsComposer);

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->expects($this->never())->method('leftJoin');
        $queryBuilder
            ->expects($this->once())
            ->method('where')
            ->with(OrGroup::fromRaw(['name*' => 'acme%']));

        $applier = new TextFilterApplier(
            'Meeting',
            $this->createMock(User::class),
            $metadataProvider,
            $ftsFactory,
            $filterFactory,
            $configProvider,
            $acl,
        );

        $applier->apply($queryBuilder, 'acme', $this->createMock(FilterParams::class));
    }
}
