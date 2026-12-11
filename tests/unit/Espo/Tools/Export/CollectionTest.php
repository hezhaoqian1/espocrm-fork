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

use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FieldProcessing\Loader\Params as LoaderParams;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Record\Service as RecordService;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\Tools\Export\Collection;
use Espo\Tools\Export\Processor\Params as ProcessorParams;
use PHPUnit\Framework\TestCase;

class CollectionTest extends TestCase
{
    public function testAppliesPrepareEntityForOutputBeforeAttributeClearingWhenAccessControlEnabled(): void
    {
        $em = $this->createMock(EntityManager::class);
        $entity = new CoreEntity('Note', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'type' => ['type' => Entity::VARCHAR],
                'parentType' => ['type' => Entity::VARCHAR],
                'data' => ['type' => Entity::JSON_OBJECT],
            ],
        ], $em);
        $entity->setMultiple([
            'id' => 'note-1',
            'type' => 'Update',
            'parentType' => 'Account',
            'data' => (object) ['secretField' => 'classified', 'publicField' => 'ok'],
        ]);

        $ormCollection = new EntityCollection([$entity], 'Note');
        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $recordService = $this->createMock(RecordService::class);

        $seenTypeInOutputFilter = null;
        $seenParentTypeInOutputFilter = null;

        $recordService->expects($this->once())
            ->method('prepareEntityForOutput')
            ->with($entity)
            ->willReturnCallback(
                function (Entity $e) use (&$seenTypeInOutputFilter, &$seenParentTypeInOutputFilter): void {
                    $seenTypeInOutputFilter = $e->get('type');
                    $seenParentTypeInOutputFilter = $e->get('parentType');

                    $data = $e->get('data');
                    unset($data->secretField);
                    $e->set('data', $data);
                }
            );

        // Export only 'id' and 'data'; 'type' and 'parentType' must still exist during prepareEntityForOutput
        // and be cleared afterward.
        $processorParams = new ProcessorParams('Export_Note.csv', ['id', 'data'], null);

        $exportCollection = new Collection(
            collection: $ormCollection,
            listLoadProcessor: $listLoadProcessor,
            loaderParams: LoaderParams::create(),
            additionalFieldsLoader: null,
            recordService: $recordService,
            processorParams: $processorParams,
        );

        $items = iterator_to_array($exportCollection);

        $this->assertCount(1, $items);
        $this->assertSame('Update', $seenTypeInOutputFilter, 'Output filter must run before attribute clearing.');
        $this->assertSame('Account', $seenParentTypeInOutputFilter);
        $this->assertFalse(property_exists($items[0]->get('data'), 'secretField'));
        $this->assertSame('ok', $items[0]->get('data')->publicField);
        $this->assertFalse($items[0]->has('type'), 'Non-exported dependency attributes must be cleared after filtering.');
        $this->assertFalse($items[0]->has('parentType'));
    }

    public function testSkipsPrepareEntityForOutputWhenAccessControlDisabled(): void
    {
        $em = $this->createMock(EntityManager::class);
        $entity = new CoreEntity('Note', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'data' => ['type' => Entity::JSON_OBJECT],
            ],
        ], $em);
        $entity->setMultiple(['id' => 'note-2', 'data' => (object) ['secretField' => 'raw']]);

        $ormCollection = new EntityCollection([$entity], 'Note');
        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $recordService = $this->createMock(RecordService::class);
        $recordService->expects($this->never())->method('prepareEntityForOutput');

        $processorParams = new ProcessorParams('Export_Note.csv', ['id', 'data'], null);

        $exportCollection = new Collection(
            collection: $ormCollection,
            listLoadProcessor: $listLoadProcessor,
            loaderParams: LoaderParams::create(),
            additionalFieldsLoader: null,
            recordService: $recordService,
            processorParams: $processorParams,
            applyAccessControl: false,
        );

        $items = iterator_to_array($exportCollection);

        $this->assertCount(1, $items);
        $this->assertSame('raw', $items[0]->get('data')->secretField);
    }
}
