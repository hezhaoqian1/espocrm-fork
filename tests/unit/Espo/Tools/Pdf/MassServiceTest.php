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

namespace tests\unit\Espo\Tools\Pdf;

use Espo\Core\Acl;
use Espo\Core\FieldProcessing\ReadLoadProcessor;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobScheduler;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Template;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Type\AttributeType;
use Espo\Tools\Pdf\Builder;
use Espo\Tools\Pdf\Contents;
use Espo\Tools\Pdf\Data;
use Espo\Tools\Pdf\Data\DataLoaderManager;
use Espo\Tools\Pdf\MassService;
use Espo\Tools\Pdf\PrinterController;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;

class MassServiceTest extends TestCase
{
    public function testGenerateBatchesLoadAdditionalFieldsInChunksOf200ForBaseRecordService(): void
    {
        $entities = [];
        $ids = [];

        for ($i = 0; $i < 205; $i++) {
            $id = 'acc-' . $i;
            $ids[] = $id;
            $e = new BaseEntity('Account', ['attributes' => ['id' => ['type' => AttributeType::ID]]]);
            $e->set('id', $id);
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

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);

        /** @var RecordService<Entity> $recordService */
        $recordService = new RecordService($this->createMock(SelectBuilderFactory::class), 'Account');
        $recordService->setInjectableFactory($injectableFactory);
        $recordService->setAcl($acl);
        $recordService->setUser($this->createMock(User::class));

        $massService = $this->buildMassService($entities, $recordService, $acl);
        $attachmentId = $massService->generate('Account', $ids, 'tpl-1');

        $this->assertSame('att-mass-pdf', $attachmentId);
        $this->assertSame([200, 5], $batchSizes);
    }

    public function testGenerateFallsBackPerEntityWhenServiceOverridesLoadAdditionalFields(): void
    {
        $e1 = new BaseEntity('Account', ['attributes' => ['id' => ['type' => AttributeType::ID]]]);
        $e1->set('id', 'a1');
        $e2 = new BaseEntity('Account', ['attributes' => ['id' => ['type' => AttributeType::ID]]]);
        $e2->set('id', 'a2');

        $perEntityIds = [];
        $batchCalled = false;

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);

        $overridingService = new class($this->createMock(SelectBuilderFactory::class), $perEntityIds, $batchCalled) extends RecordService {
            /** @var list<string> */
            private array $ids;
            private bool $batch;

            /** @param list<string> $ids */
            public function __construct(SelectBuilderFactory $sbf, array &$ids, bool &$batch)
            {
                parent::__construct($sbf, 'Account');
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

        $massService = $this->buildMassService([$e1, $e2], $overridingService, $acl);
        $massService->generate('Account', ['a1', 'a2'], 'tpl-1');

        $this->assertSame(['a1', 'a2'], $perEntityIds);
        $this->assertFalse($batchCalled);
    }

    /**
     * @param list<Entity> $entities
     * @param RecordService<Entity> $recordService
     */
    private function buildMassService(array $entities, RecordService $recordService, Acl $acl): MassService
    {
        $template = $this->createMock(Template::class);
        $template->method('getId')->willReturn('tpl-1');
        $template->method('isActive')->willReturn(true);
        $template->method('getTargetEntityType')->willReturn('Account');

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn('att-mass-pdf');
        $attachment->method('setName')->willReturnSelf();
        $attachment->method('setType')->willReturnSelf();
        $attachment->method('setRole')->willReturnSelf();
        $attachment->method('setSize')->willReturnSelf();

        $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder->method('where')->willReturnSelf();
        $rdbSelectBuilder->method('find')->willReturn(new EntityCollection($entities, 'Account'));

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturn($rdbSelectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')->with(Template::ENTITY_TYPE, 'tpl-1')->willReturn($template);
        $entityManager->method('getRDBRepository')->with('Account')->willReturn($repo);
        $entityManager->method('getNewEntity')->with(Attachment::ENTITY_TYPE)->willReturn($attachment);

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('get')->with('Account')->willReturn($recordService);

        $selectBuilder = $this->createMock(SelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->method('build')->willReturn(Select::fromRaw(['from' => 'Account']));

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $dataLoaderManager = $this->createMock(DataLoaderManager::class);
        $dataLoaderManager->method('load')->willReturn(Data::create());

        $stream = $this->createMock(StreamInterface::class);
        $stream->method('getSize')->willReturn(128);

        $contents = $this->createMock(Contents::class);
        $contents->method('getStream')->willReturn($stream);

        $printer = $this->createMock(PrinterController::class);
        $printer->method('printCollection')->willReturn($contents);

        $builder = $this->createMock(Builder::class);
        $builder->method('setTemplate')->willReturnSelf();
        $builder->method('setEngine')->willReturnSelf();
        $builder->method('build')->willReturn($printer);

        $language = $this->createMock(Language::class);
        $language->method('translateLabel')->willReturn('Accounts');

        $scheduler = $this->createMock(JobScheduler::class);
        $scheduler->method('setClassName')->willReturnSelf();
        $scheduler->method('setData')->willReturnSelf();
        $scheduler->method('setTime')->willReturnSelf();
        $scheduler->method('setQueue')->willReturnSelf();

        $schedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $schedulerFactory->method('create')->willReturn($scheduler);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(null);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(false);

        return new MassService(
            $serviceContainer,
            $config,
            $entityManager,
            $acl,
            $dataLoaderManager,
            $selectBuilderFactory,
            $builder,
            $language,
            $schedulerFactory,
            $this->createMock(FileStorageManager::class),
            $metadata,
        );
    }
}
