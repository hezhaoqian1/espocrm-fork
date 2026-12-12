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

namespace Espo\Tools\Pdf;

use DateTime;
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Binding\Attributes\Qualify;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Job\QueueName;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\Util;
use Espo\Entities\Attachment;
use Espo\Entities\Template as TemplateEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\Tools\Pdf\Data\DataLoaderManager;
use Espo\Tools\Pdf\Jobs\RemoveMassFile;
use ReflectionMethod;
use Throwable;

class MassService
{
    private const DEFAULT_ENGINE = 'Dompdf';
    private const ATTACHMENT_MASS_PDF_ROLE = 'Mass Pdf';
    private const REMOVE_MASS_PDF_PERIOD = '1 hour';
    private const int ADDITIONAL_FIELDS_BATCH_SIZE = 200;

    public function __construct(
        private ServiceContainer $serviceContainer,
        private Config $config,
        private EntityManager $entityManager,
        private Acl $acl,
        private DataLoaderManager $dataLoaderManager,
        private SelectBuilderFactory $selectBuilderFactory,
        private Builder $builder,
        #[Qualify(Language::QUALIFIER_DEFAULT)]
        private Language $defaultLanguage,
        private JobSchedulerFactory $jobSchedulerFactory,
        private FileStorageManager $fileStorageManager,
        private Metadata $metadata,
    ) {}

    /**
     * Generate a PDF for multiple records.
     *
     * @param string[] $idList
     * @throws Error
     * @throws NotFound
     * @throws Forbidden
     * @throws BadRequest
     */
    public function generate(
        string $entityType,
        array $idList,
        string $templateId,
        bool $withAcl = true
    ): string {

        $maxCount = $this->config->get('massPrintPdfMaxCount');

        if ($maxCount && count($idList) > $maxCount) {
            throw new Error("Mass print to PDF max count exceeded.");
        }

        $params = Params::create();

        if (
            in_array(
                $entityType,
                [\Espo\Entities\Integration::ENTITY_TYPE, \Espo\Entities\ExternalAccount::ENTITY_TYPE],
                true
            )
        ) {
            throw new Forbidden("No access to record.");
        }

        if ($withAcl) {
            if (!$this->acl->check(TemplateEntity::ENTITY_TYPE, Table::ACTION_READ)) {
                throw new Forbidden();
            }

            if (!$this->acl->check($entityType, Table::ACTION_READ)) {
                throw new Forbidden();
            }

            $params = $params->withAcl();
        }

        $service = $this->serviceContainer->get($entityType);

        /** @var ?TemplateEntity $template */
        $template = $this->entityManager->getEntityById(TemplateEntity::ENTITY_TYPE, $templateId);

        if (!$template || $template->getId() !== $templateId) {
            throw new NotFound();
        }

        if ($withAcl && !$this->acl->checkEntityRead($template)) {
            throw new Forbidden();
        }

        if (!$template->isActive()) {
            throw new Forbidden("Template is not active.");
        }

        if ($template->getTargetEntityType() !== $entityType) {
            throw new Error("Not matching entity types.");
        }

        $selectBuilder = $this->selectBuilderFactory
            ->create()
            ->from($entityType);

        if ($withAcl) {
            $selectBuilder->withAccessControlFilter();
        }

        $collection = $this->entityManager
            ->getRDBRepository($entityType)
            ->clone($selectBuilder->build())
            ->where([
                Attribute::ID => $idList,
            ])
            ->find();

        if ($withAcl) {
            /** @var list<Entity> $allowedList */
            $allowedList = [];

            foreach ($collection as $entity) {
                if ($this->acl->checkEntityRead($entity)) {
                    $allowedList[] = $entity;
                }
            }

            $collection = new EntityCollection($allowedList, $entityType);
        }

        if (count($collection) === 0) {
            throw new NotFound("No records found for printing.");
        }

        $idDataMap = IdDataMap::create();

        $pdfA = $this->metadata->get("pdfDefs.$entityType.pdfA") ?? false;

        $params = $params->withPdfA($pdfA);

        $canBatchLoad = $this->canBatchLoadAdditionalFields($service);
        $entityList = [...$collection];

        if ($canBatchLoad) {
            foreach (array_chunk($entityList, self::ADDITIONAL_FIELDS_BATCH_SIZE) as $chunk) {
                $service->loadAdditionalFieldsForCollection($chunk);
            }
        }

        foreach ($entityList as $entity) {
            if (!$canBatchLoad) {
                $service->loadAdditionalFields($entity);
            }

            $idDataMap->set(
                $entity->getId(),
                $this->dataLoaderManager->load($entity, $params)
            );

            // For bc.
            if (method_exists($service, 'loadAdditionalFieldsForPdf')) {
                $service->loadAdditionalFieldsForPdf($entity);
            }
        }

        $templateWrapper = new TemplateWrapper($template);

        $engine = $this->config->get('pdfEngine') ?? self::DEFAULT_ENGINE;

        $printer = $this->builder
            ->setTemplate($templateWrapper)
            ->setEngine($engine)
            ->build();

        $contents = $printer->printCollection($collection, $params, $idDataMap);

        $entityTypeTranslated = $this->defaultLanguage->translateLabel($entityType, 'scopeNamesPlural');

        $type = $contents instanceof ZipContents ?
            'application/zip' :
            'application/pdf';

        $filename = $contents instanceof ZipContents ?
            Util::sanitizeFileName($entityTypeTranslated) . '.zip' :
            Util::sanitizeFileName($entityTypeTranslated) . '.pdf';

        /** @var Attachment $attachment */
        $attachment = $this->entityManager->getNewEntity(Attachment::ENTITY_TYPE);

        $stream = $contents->getStream();

        try {
            $attachment
                ->setName($filename)
                ->setType($type)
                ->setRole(self::ATTACHMENT_MASS_PDF_ROLE)
                ->setSize($stream->getSize());

            $this->entityManager->saveEntity($attachment);

            try {
                $this->fileStorageManager->putStream($attachment, $stream);
            } catch (Throwable $e) {
                $this->entityManager->removeEntity($attachment);

                throw $e;
            }
        } finally {
            $stream->close();
        }

        $this->jobSchedulerFactory
            ->create()
            ->setClassName(RemoveMassFile::class)
            ->setData(
                JobData
                    ::create()
                    ->withTargetId($attachment->getId())
                    ->withTargetType(Attachment::ENTITY_TYPE)
            )
            ->setTime(
                (new DateTime())->modify('+' . self::REMOVE_MASS_PDF_PERIOD)
            )
            ->setQueue(QueueName::Q1)
            ->schedule();

        return $attachment->getId();
    }

    /**
     * @param RecordService<Entity> $service
     */
    private function canBatchLoadAdditionalFields(RecordService $service): bool
    {
        return (new ReflectionMethod($service, 'loadAdditionalFields'))
            ->getDeclaringClass()
            ->getName() === RecordService::class;
    }
}
