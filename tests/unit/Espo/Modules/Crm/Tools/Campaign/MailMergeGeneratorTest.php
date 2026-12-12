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
 ************************************************************************/

namespace tests\unit\Espo\Modules\Crm\Tools\Campaign;

use Espo\Core\Acl;
use Espo\Core\FieldProcessing\ReadLoadProcessor;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Entities\Attachment;
use Espo\Entities\Template;
use Espo\Entities\User;
use Espo\Modules\Crm\Tools\Campaign\MailMergeGenerator;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Type\AttributeType;
use Espo\Tools\Pdf\Builder;
use Espo\Tools\Pdf\Contents;
use Espo\Tools\Pdf\Data;
use Espo\Tools\Pdf\Data\DataLoaderManager;
use Espo\Tools\Pdf\PrinterController;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;

class MailMergeGeneratorTest extends TestCase
{
    public function testGenerateBatchesLoadAdditionalFieldsInChunksOf200ForBaseRecordService(): void
    {
        $entities = [];

        for ($i = 0; $i < 205; $i++) {
            $e = new BaseEntity('Contact', ['attributes' => ['id' => ['type' => AttributeType::ID]]]);
            $e->set('id', 'c-' . $i);
            $entities[] = $e;
        }

        $batchSizes = [];
        $readLoadProcessor = $this->createMock(ReadLoadProcessor::class);
        $readLoadProcessor->expects($this->never())->method('process');
        $readLoadProcessor->expects($this->exactly(2))
            ->method('processCollection')
            ->willReturnCallback(function (iterable $chunk) use (&$batchSizes): void {
                $batchSizes[] = count(is_array($chunk) ? $chunk : iterator_to_array($chunk));
            });

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturn($readLoadProcessor);

        /** @var RecordService<Entity> $recordService */
        $recordService = new RecordService($this->createMock(SelectBuilderFactory::class), 'Contact');
        $recordService->setInjectableFactory($injectableFactory);
        $recordService->setAcl($this->createMock(Acl::class));
        $recordService->setUser($this->createMock(User::class));

        $generator = $this->buildGenerator($recordService);
        $attachmentId = $generator->generate(new EntityCollection($entities, 'Contact'), $this->createMock(Template::class));

        $this->assertSame('att-mail-merge', $attachmentId);
        $this->assertSame([200, 5], $batchSizes);
    }

    public function testGenerateFallsBackPerEntityWhenServiceOverridesLoadAdditionalFields(): void
    {
        $e1 = new BaseEntity('Contact', ['attributes' => ['id' => ['type' => AttributeType::ID]]]);
        $e1->set('id', 'c1');
        $e2 = new BaseEntity('Contact', ['attributes' => ['id' => ['type' => AttributeType::ID]]]);
        $e2->set('id', 'c2');

        $perEntityIds = [];
        $batchCalled = false;

        $overridingService = new class($this->createMock(SelectBuilderFactory::class), $perEntityIds, $batchCalled) extends RecordService {
            /** @var list<string> */
            private array $ids;
            private bool $batch;

            /** @param list<string> $ids */
            public function __construct(SelectBuilderFactory $sbf, array &$ids, bool &$batch)
            {
                parent::__construct($sbf, 'Contact');
                $this->ids = &$ids;
                $this->batch = &$batch;
            }

            public function loadAdditionalFields(Entity $entity): void
            {
                $this->ids[] = $entity->getId();
            }

            public function loadAdditionalFieldsForCollection(iterable $collection): void
            {
                $this->batch = true;
            }
        };

        $generator = $this->buildGenerator($overridingService);
        $generator->generate(new EntityCollection([$e1, $e2], 'Contact'), $this->createMock(Template::class));

        $this->assertSame(['c1', 'c2'], $perEntityIds);
        $this->assertFalse($batchCalled);
    }

    /**
     * @param RecordService<Entity> $recordService
     */
    private function buildGenerator(RecordService $recordService): MailMergeGenerator
    {
        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn('att-mail-merge');
        $attachment->method('setRelated')->willReturnSelf();
        $attachment->method('setSize')->willReturnSelf();
        $attachment->method('setRole')->willReturnSelf();
        $attachment->method('setName')->willReturnSelf();
        $attachment->method('setType')->willReturnSelf();

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getNewEntity')->with(Attachment::ENTITY_TYPE)->willReturn($attachment);

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Contact')->willReturn($recordService);

        $dataLoaderManager = $this->createMock(DataLoaderManager::class);
        $dataLoaderManager->method('load')->willReturn(Data::create());

        $stream = $this->createMock(StreamInterface::class);
        $stream->method('getSize')->willReturn(64);

        $contents = $this->createMock(Contents::class);
        $contents->method('getStream')->willReturn($stream);

        $printer = $this->createMock(PrinterController::class);
        $printer->method('printCollection')->willReturn($contents);

        $builder = $this->createMock(Builder::class);
        $builder->method('setTemplate')->willReturnSelf();
        $builder->method('setEngine')->willReturnSelf();
        $builder->method('build')->willReturn($printer);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(null);

        return new MailMergeGenerator(
            $entityManager,
            $dataLoaderManager,
            $serviceContainer,
            $builder,
            $config,
            $this->createMock(FileStorageManager::class),
        );
    }
}
