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

namespace tests\unit\Espo\Tools\Pdf;

use Espo\Core\Acl;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\DateTime;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Metadata;
use Espo\Entities\ExternalAccount;
use Espo\Entities\Integration;
use Espo\Entities\Template as TemplateEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Pdf\Builder;
use Espo\Tools\Pdf\Data\DataLoaderManager;
use Espo\Tools\Pdf\MassService;
use Espo\Tools\Pdf\Params;
use Espo\Tools\Pdf\Service;
use PHPUnit\Framework\TestCase;

class ServiceAclTest extends TestCase
{
    public function testR17F5MassServiceBlocksSecretEntitiesEvenWhenWithAclFalse(): void
    {
        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->expects($this->never())->method('get');

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(50);

        $massService = new MassService(
            $serviceContainer,
            $config,
            $this->createMock(EntityManager::class),
            $this->createMock(Acl::class),
            $this->createMock(DataLoaderManager::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Builder::class),
            $this->createMock(Language::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(FileStorageManager::class),
            $this->createMock(Metadata::class),
        );

        foreach ([Integration::ENTITY_TYPE, ExternalAccount::ENTITY_TYPE] as $secretEntityType) {
            $blocked = false;
            try {
                $massService->generate($secretEntityType, ['secret-1'], 'tpl-1', withAcl: false);
            } catch (Forbidden) {
                $blocked = true;
            }
            $this->assertTrue(
                $blocked,
                "R17-F5: MassService must unconditionally block secret entity '{$secretEntityType}' even when withAcl=false."
            );
        }
    }

    public function testR17F5MassServiceAndServiceEnforceCanonicalTemplateId(): void
    {
        $template = $this->createMock(TemplateEntity::class);
        $template->method('getId')->willReturn('tpl-lower');
        $template->method('isActive')->willReturn(true);
        $template->method('getTargetEntityType')->willReturn('Account');

        // 1. MassService rejects case-mismatched template ID with NotFound (no collation aliasing).
        $emMass = $this->createMock(EntityManager::class);
        $emMass->method('getEntityById')->with(TemplateEntity::ENTITY_TYPE, 'TPL-LOWER')->willReturn($template);

        $serviceContainerMass = $this->createMock(ServiceContainer::class);
        $serviceContainerMass->method('get')->willReturn($this->createMock(RecordService::class));

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(50);

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->expects($this->never())->method('create');

        $massService = new MassService(
            $serviceContainerMass,
            $config,
            $emMass,
            $this->createMock(Acl::class),
            $this->createMock(DataLoaderManager::class),
            $selectBuilderFactory,
            $this->createMock(Builder::class),
            $this->createMock(Language::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(FileStorageManager::class),
            $this->createMock(Metadata::class),
        );

        $massNotFound = false;
        try {
            $massService->generate('Account', ['acc-1'], 'TPL-LOWER', withAcl: false);
        } catch (NotFound) {
            $massNotFound = true;
        }
        $this->assertTrue($massNotFound, 'R17-F5: MassService must throw NotFound on non-canonical template ID match.');

        // 2. Pdf\Service rejects case-mismatched template ID with NotFound.
        $entity = $this->createMock(Entity::class);
        $entity->method('getId')->willReturn('acc-1');

        $tplRepo = $this->createMock(RDBRepository::class);
        $tplRepo->method('getById')->with('TPL-LOWER')->willReturn($template);

        $emService = $this->createMock(EntityManager::class);
        $emService->method('getEntityById')->with('Account', 'acc-1')->willReturn($entity);
        $emService->method('getRDBRepositoryByClass')->with(TemplateEntity::class)->willReturn($tplRepo);

        $serviceContainerSingle = $this->createMock(ServiceContainer::class);
        $serviceContainerSingle->expects($this->never())->method('get');

        $pdfService = new Service(
            $emService,
            $this->createMock(Acl::class),
            $serviceContainerSingle,
            $this->createMock(DataLoaderManager::class),
            $config,
            $this->createMock(Builder::class),
            $this->createMock(Metadata::class),
            $this->createMock(DateTime::class),
        );

        $serviceNotFound = false;
        try {
            $pdfService->generate('Account', 'acc-1', 'TPL-LOWER', Params::create()->withAcl(false));
        } catch (NotFound) {
            $serviceNotFound = true;
        }
        $this->assertTrue($serviceNotFound, 'R17-F5: Pdf\Service must throw NotFound on non-canonical template ID match.');
    }
}
