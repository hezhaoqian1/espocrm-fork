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

use ArrayIterator;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\DateTime as DateTimeUtil;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\Tools\Export\Collection;
use Espo\Tools\Export\Format\CellValuePreparator;
use Espo\Tools\Export\Format\CellValuePreparatorFactory;
use Espo\Tools\Export\Format\Xlsx\FieldHelper;
use Espo\Tools\Export\Format\Xlsx\OpenSpoutProcessor;
use Espo\Tools\Export\Processor\Params;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class OpenSpoutProcessorTest extends TestCase
{
    /**
     * @return string[]
     */
    private function listExportTempFiles(): array
    {
        // Windows tempnam() truncates the prefix to 3 chars ('esp*.tmp'), whereas POSIX keeps 'espo-export*'.
        $pattern = rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'esp*';
        $files = glob($pattern);

        return is_array($files) ? $files : [];
    }

    private function createProcessor(): OpenSpoutProcessor
    {
        $fieldHelper = $this->createMock(FieldHelper::class);
        $fieldHelper->method('getData')->willReturn(null);
        $fieldHelper->method('isForeignReference')->willReturn(false);

        $preparator = $this->createMock(CellValuePreparator::class);
        $preparator->method('prepare')->willReturnCallback(
            fn (Entity $entity, string $name): mixed => $entity->get($name)
        );

        $preparatorFactory = $this->createMock(CellValuePreparatorFactory::class);
        $preparatorFactory->method('create')->willReturn($preparator);

        $language = $this->createMock(Language::class);
        $language->method('translateLabel')->willReturnArgument(0);

        return new OpenSpoutProcessor(
            $fieldHelper,
            $preparatorFactory,
            $language,
            $this->createMock(DateTimeUtil::class),
            $this->createMock(Config::class),
            $this->createMock(Metadata::class),
        );
    }

    public function testProcessCleansUpTempFileAndReturnsPhpTempStreamWithValidXlsx(): void
    {
        $before = $this->listExportTempFiles();

        $entity = new CoreEntity('Account', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
        ], $this->createMock(EntityManager::class));
        $entity->setMultiple(['id' => 'acc-1', 'name' => 'Acme Corp']);

        $collection = $this->createMock(Collection::class);
        $collection->method('getIterator')->willReturn(new ArrayIterator([$entity]));

        $params = (new Params('Export_Account.xlsx', ['name'], ['name']))
            ->withEntityType('Account');

        $stream = $this->createProcessor()->process($params, $collection);

        $after = $this->listExportTempFiles();
        $leaked = array_values(array_diff($after, $before));

        // Ensure test cleanup even if assertion fails pre-fix.
        $uri = $stream->getMetadata('uri');
        $bytes = $stream->getContents();
        $stream->close();
        foreach ($leaked as $f) {
            @unlink($f);
        }

        $this->assertSame([], $leaked, 'Plaintext espo-export temp file must be removed before process() returns.');
        $this->assertSame('php://temp', $uri, 'Returned stream must be backed by php://temp, not a leaked temp file.');
        $this->assertStringStartsWith("PK\x03\x04", $bytes, 'Returned XLSX stream must contain a valid ZIP archive.');
    }

    public function testProcessCleansUpTempFileWhenCollectionIterationThrows(): void
    {
        $before = $this->listExportTempFiles();

        $collection = $this->createMock(Collection::class);
        $collection->method('getIterator')->willReturnCallback(function (): \Generator {
            if (false) {
                yield;
            }

            throw new RuntimeException('Simulated iterator failure');
        });

        $params = (new Params('Export_Account.xlsx', ['name'], ['name']))
            ->withEntityType('Account');

        $caught = false;

        try {
            $this->createProcessor()->process($params, $collection);
        } catch (RuntimeException $e) {
            $caught = $e->getMessage() === 'Simulated iterator failure';
        }

        $after = $this->listExportTempFiles();
        $leaked = array_values(array_diff($after, $before));

        foreach ($leaked as $f) {
            @unlink($f);
        }

        $this->assertTrue($caught);
        $this->assertSame([], $leaked, 'Plaintext espo-export temp file must be cleaned up on iteration exception.');
    }
}
