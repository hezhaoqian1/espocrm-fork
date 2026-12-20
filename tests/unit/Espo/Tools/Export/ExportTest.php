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

namespace tests\unit\Espo\Tools\Export;

use Espo\Core\Acl;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceFactory as RecordServiceFactory;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Export\AdditionalFieldsLoaderFactory;
use Espo\Tools\Export\Collection as ExportCollection;
use Espo\Tools\Export\Export;
use Espo\Tools\Export\Params;
use Espo\Tools\Export\Processor;
use Espo\Tools\Export\ProcessorFactory;
use Espo\Tools\Export\ProcessorParamsHandlerFactory;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;

class ExportTest extends TestCase
{
    public function testGetCollectionMergesMandatoryAttributesForPartialSelectAndHonorsForceSelectAll(): void
    {
        $this->assertSearchParamsSelectTransformation(
            entityType: 'User',
            initialSelect: ['apiKey'],
            forceSelectAll: false,
            mandatoryAttributeList: ['isActive', 'userName', 'type'],
            expectedSelect: ['apiKey', 'isActive', 'userName', 'type'],
        );

        $this->assertSearchParamsSelectTransformation(
            entityType: 'Note',
            initialSelect: ['data'],
            forceSelectAll: true,
            mandatoryAttributeList: [],
            expectedSelect: ['*'],
        );

        // Empty, null, wildcard, or mixed wildcard select must all normalize to ['*']
        // so AdditionalAppliers (e.g. IsStarred) never strip entity columns.
        $this->assertSearchParamsSelectTransformation(
            entityType: 'User',
            initialSelect: ['*'],
            forceSelectAll: false,
            mandatoryAttributeList: ['isActive', 'userName', 'type'],
            expectedSelect: ['*'],
        );

        $this->assertSearchParamsSelectTransformation(
            entityType: 'User',
            initialSelect: ['apiKey', '*'],
            forceSelectAll: false,
            mandatoryAttributeList: ['isActive', 'userName', 'type'],
            expectedSelect: ['*'],
        );

        $this->assertSearchParamsSelectTransformation(
            entityType: 'User',
            initialSelect: [],
            forceSelectAll: false,
            mandatoryAttributeList: ['isActive', 'userName', 'type'],
            expectedSelect: ['*'],
        );

        // Null select with explicit attributeList inherits ['id'] from Params::getSearchParams()
        // and merges mandatoryAttributeList; null select with no attributeList normalizes to ['*'].
        $this->assertSearchParamsSelectTransformation(
            entityType: 'User',
            initialSelect: null,
            forceSelectAll: false,
            mandatoryAttributeList: ['isActive', 'userName', 'type'],
            expectedSelect: ['id', 'isActive', 'userName', 'type'],
            attributeList: ['id'],
        );

        $this->assertSearchParamsSelectTransformation(
            entityType: 'User',
            initialSelect: null,
            forceSelectAll: false,
            mandatoryAttributeList: ['isActive', 'userName', 'type'],
            expectedSelect: ['*'],
            attributeList: null,
        );
    }

    public function testRunPassesApplyAccessControlToExportCollection(): void
    {
        foreach ([true, false] as $applyAccessControl) {
            $em = $this->createMock(EntityManager::class);
            $entity = new CoreEntity('Note', [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'data' => ['type' => Entity::JSON_OBJECT],
                ],
            ], $em);
            $entity->setMultiple(['id' => 'n-1', 'data' => (object) ['k' => 'v']]);

            $entityDefs = EntityDefs::fromRaw([
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'data' => ['type' => Entity::JSON_OBJECT],
                ],
            ], 'Note');
            $defs = $this->createMock(Defs::class);
            $defs->method('getEntity')->with('Note')->willReturn($entityDefs);
            $em->method('getDefs')->willReturn($defs);
            $em->method('getNewEntity')->with('Note')->willReturn(clone $entity);

            $attachment = $this->createMock(Attachment::class);
            $attachment->method('setName')->willReturnSelf();
            $attachment->method('setRole')->willReturnSelf();
            $attachment->method('setType')->willReturnSelf();
            $attachment->method('setSize')->willReturnSelf();
            $attachment->method('getId')->willReturn('att-1');

            $attRepo = $this->createMock(RDBRepository::class);
            $attRepo->method('getNew')->willReturn($attachment);
            $em->method('getRepositoryByClass')->with(Attachment::class)->willReturn($attRepo);

            $recordService = $this->createMock(RecordService::class);
            $recordService->expects($applyAccessControl ? $this->once() : $this->never())
                ->method('prepareEntityForOutput')
                ->with($entity);

            $recordServiceFactory = $this->createMock(RecordServiceFactory::class);
            $recordServiceFactory->method('createForUser')->with('Note', $this->isInstanceOf(User::class))->willReturn($recordService);

            $processor = $this->createMock(Processor::class);
            $processor->method('process')->willReturnCallback(
                function (Processor\Params $p, ExportCollection $c) {
                    iterator_to_array($c);

                    return Utils::streamFor('id,data');
                }
            );

            $processorFactory = $this->createMock(ProcessorFactory::class);
            $processorFactory->method('create')->with('csv')->willReturn($processor);

            $acl = $this->createMock(Acl::class);
            $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
            $acl->method('getScopeRestrictedAttributeList')->willReturn([]);
            $acl->method('checkEntityRead')->willReturn(true);

            $user = $this->createMock(User::class);
            $user->method('getId')->willReturn('u-1');

            $metadata = $this->createMock(Metadata::class);
            $metadata->method('get')->willReturnCallback(
                fn (mixed $key): mixed => match ($key) {
                    ['app', 'export', 'formatDefs', 'csv', 'fileExtension'] => 'csv',
                    ['app', 'export', 'formatDefs', 'csv', 'mimeType'] => 'text/csv',
                    default => null,
                }
            );

            $export = new Export(
                $processorFactory,
                $this->createMock(ProcessorParamsHandlerFactory::class),
                $this->createMock(AdditionalFieldsLoaderFactory::class),
                $this->createMock(SelectBuilderFactory::class),
                $recordServiceFactory,
                $acl,
                $em,
                $metadata,
                $this->createMock(FileStorageManager::class),
                $this->createMock(ListLoadProcessor::class),
                $this->createMock(FieldUtil::class),
                $user,
                $this->createMock(ApplierClassNameListProvider::class),
            );

            $params = Params::create('Note')
                ->withFormat('csv')
                ->withAttributeList(['id', 'data'])
                ->withAccessControl($applyAccessControl);

            $export
                ->setParams($params)
                ->setCollection(new EntityCollection([$entity], 'Note'))
                ->run();
        }
    }

    public function testNoteSelectDefsIncludesDataDependenciesForOutputFilter(): void
    {
        $raw = file_get_contents('application/Espo/Resources/metadata/selectDefs/Note.json');
        $this->assertIsString($raw);

        $decoded = json_decode($raw, true);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('selectAttributesDependencyMap', $decoded);
        $this->assertArrayHasKey('data', $decoded['selectAttributesDependencyMap']);
        $this->assertContains('type', $decoded['selectAttributesDependencyMap']['data']);
        $this->assertContains('parentType', $decoded['selectAttributesDependencyMap']['data']);
    }

    /**
     * @param ?string[] $initialSelect
     * @param string[] $mandatoryAttributeList
     * @param ?string[] $expectedSelect
     * @param ?string[] $attributeList
     */
    private function assertSearchParamsSelectTransformation(
        string $entityType,
        ?array $initialSelect,
        bool $forceSelectAll,
        array $mandatoryAttributeList,
        ?array $expectedSelect,
        ?array $attributeList = ['id'],
    ): void {
        $capturedSearchParams = null;

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('forUser')->willReturnSelf();
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('withAdditionalApplierClassNameList')->willReturnSelf();
        $selectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $selectBuilder->method('withSearchParams')->willReturnCallback(
            function (SearchParams $sp) use ($selectBuilder, &$capturedSearchParams): SelectBuilder {
                $capturedSearchParams = $sp;

                return $selectBuilder;
            }
        );
        $selectBuilder->method('build')->willReturn(Select::fromRaw(['from' => $entityType]));

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder->method('sth')->willReturnSelf();
        $rdbSelectBuilder->method('find')->willReturn(new EntityCollection([], $entityType));

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturn($rdbSelectBuilder);

        $entityDefs = EntityDefs::fromRaw([
            'attributes' => ['id' => ['type' => Entity::ID]],
        ], $entityType);
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with($entityType)->willReturn($entityDefs);

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('setName')->willReturnSelf();
        $attachment->method('setRole')->willReturnSelf();
        $attachment->method('setType')->willReturnSelf();
        $attachment->method('setSize')->willReturnSelf();
        $attachment->method('getId')->willReturn('att-1');

        $attRepo = $this->createMock(RDBRepository::class);
        $attRepo->method('getNew')->willReturn($attachment);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepository')->with($entityType)->willReturn($repo);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getNewEntity')->with($entityType)->willReturn(
            new CoreEntity($entityType, ['attributes' => ['id' => ['type' => Entity::ID]]], $em)
        );
        $em->method('getRepositoryByClass')->with(Attachment::class)->willReturn($attRepo);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            function (mixed $key) use ($entityType, $forceSelectAll, $mandatoryAttributeList): mixed {
                if ($key === ['recordDefs', $entityType, 'forceSelectAllAttributes']) {
                    return $forceSelectAll;
                }
                if ($key === ['recordDefs', $entityType, 'mandatoryAttributeList']) {
                    return $mandatoryAttributeList;
                }
                if ($key === ['app', 'export', 'formatDefs', 'csv', 'fileExtension']) {
                    return 'csv';
                }
                if ($key === ['app', 'export', 'formatDefs', 'csv', 'mimeType']) {
                    return 'text/csv';
                }

                return null;
            }
        );

        $processor = $this->createMock(Processor::class);
        $processor->method('process')->willReturn(Utils::streamFor('id'));

        $processorFactory = $this->createMock(ProcessorFactory::class);
        $processorFactory->method('create')->willReturn($processor);

        $recordServiceFactory = $this->createMock(RecordServiceFactory::class);
        $recordServiceFactory->method('createForUser')->willReturn($this->createMock(RecordService::class));

        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $applierProvider = $this->createMock(ApplierClassNameListProvider::class);
        $applierProvider->method('get')->willReturn([]);

        $export = new Export(
            $processorFactory,
            $this->createMock(ProcessorParamsHandlerFactory::class),
            $this->createMock(AdditionalFieldsLoaderFactory::class),
            $selectBuilderFactory,
            $recordServiceFactory,
            $acl,
            $em,
            $metadata,
            $this->createMock(FileStorageManager::class),
            $this->createMock(ListLoadProcessor::class),
            $this->createMock(FieldUtil::class),
            $user,
            $applierProvider,
        );

        $searchParams = SearchParams::create()->withSelect($initialSelect);
        $params = Params::create($entityType)
            ->withFormat('csv')
            ->withSearchParams($searchParams);

        if ($attributeList !== null) {
            $params = $params->withAttributeList($attributeList);
        }

        $export->setParams($params)->run();

        $this->assertInstanceOf(SearchParams::class, $capturedSearchParams);
        $this->assertSame($expectedSelect, $capturedSearchParams->getSelect());
    }

    public function testGetFieldListHonorsApplyAccessControlFalse(): void
    {
        $fieldDefs = $this->createMock(\Espo\ORM\Defs\FieldDefs::class);
        $fieldDefs->method('getParam')->willReturn(null);

        $entityDefs = $this->createMock(\Espo\ORM\Defs\EntityDefs::class);
        $entityDefs->method('hasField')->willReturn(true);
        $entityDefs->method('getField')->willReturn($fieldDefs);

        $defs = $this->createMock(\Espo\ORM\Defs::class);
        $defs->method('getEntity')->with('Account')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->never())->method('checkField');

        $export = new Export(
            $this->createMock(ProcessorFactory::class),
            $this->createMock(ProcessorParamsHandlerFactory::class),
            $this->createMock(AdditionalFieldsLoaderFactory::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(RecordServiceFactory::class),
            $acl,
            $em,
            $this->createMock(Metadata::class),
            $this->createMock(FileStorageManager::class),
            $this->createMock(ListLoadProcessor::class),
            $this->createMock(FieldUtil::class),
            $this->createMock(User::class),
            $this->createMock(ApplierClassNameListProvider::class),
        );

        $params = Params::create('Account')
            ->withFieldList(['name', 'secretField'])
            ->withAccessControl(false);

        $method = new \ReflectionMethod(Export::class, 'getFieldList');
        $fields = $method->invoke($export, $params);

        $this->assertSame(['name', 'secretField'], $fields);
    }
}
