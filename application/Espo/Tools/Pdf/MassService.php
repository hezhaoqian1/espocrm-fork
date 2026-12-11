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
use Espo\ORM\Repository\RDBRepository;
use Espo\Tools\Pdf\Data\DataLoaderManager;
use Espo\Tools\Pdf\Jobs\RemoveMassFile;
use Throwable;

class MassService
{
    private const DEFAULT_ENGINE = 'Dompdf';
    private const ATTACHMENT_MASS_PDF_ROLE = 'Mass Pdf';
    private const REMOVE_MASS_PDF_PERIOD = '1 hour';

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

        if (
            $entityType === '' ||
            trim($entityType) !== $entityType ||
            $templateId === '' ||
            trim($templateId) !== $templateId ||
            $idList === [] ||
            !array_is_list($idList)
        ) {
            throw new BadRequest("Invalid mass PDF generation parameters.");
        }

        $params = Params::create();

        if ($withAcl) {
            if (!$this->acl->tryCheck(TemplateEntity::ENTITY_TYPE, Table::ACTION_READ)) {
                throw new Forbidden();
            }

            if (!$this->acl->tryCheck($entityType, Table::ACTION_READ)) {
                throw new Forbidden();
            }

            $params = $params->withAcl();
        }

        foreach ($idList as $itemId) {
            if (!is_string($itemId) || $itemId === '' || trim($itemId) !== $itemId) {
                throw new BadRequest("Invalid record ID in idList.");
            }
        }

        if (!$this->isValidEntityType($entityType)) {
            throw new NotFound("Entity type not found.");
        }

        $maxCount = $this->config->get('massPrintPdfMaxCount');

        if ($maxCount && count($idList) > $maxCount) {
            throw new Error("Mass print to PDF max count exceeded.");
        }

        /** @var ?TemplateEntity $template */
        $template = $this->entityManager->getEntityById(TemplateEntity::ENTITY_TYPE, $templateId);

        if (!$template) {
            throw new NotFound();
        }

        if ($withAcl && !$this->acl->tryCheck($template, Table::ACTION_READ)) {
            throw new Forbidden();
        }

        if (!$template->isActive()) {
            throw new Forbidden("Template is not active.");
        }

        if ($template->getTargetEntityType() !== $entityType) {
            throw new Error("Not matching entity types.");
        }

        $service = $this->serviceContainer->get($entityType);

        $uniqueIdList = array_values(array_unique($idList, SORT_STRING));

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
                Attribute::ID => $uniqueIdList,
            ])
            ->find();

        $idDataMap = IdDataMap::create();

        $pdfA = $this->metadata->get("pdfDefs.$entityType.pdfA") ?? false;

        $params = $params->withPdfA($pdfA);

        /** @var Entity[] $allowedEntities */
        $allowedEntities = [];

        foreach ($collection as $entity) {
            if ($withAcl && !$this->acl->tryCheck($entity, Table::ACTION_READ)) {
                continue;
            }

            $service->loadAdditionalFields($entity);

            $idDataMap->set(
                $entity->getId(),
                $this->dataLoaderManager->load($entity, $params)
            );

            // For bc.
            if (method_exists($service, 'loadAdditionalFieldsForPdf')) {
                $service->loadAdditionalFieldsForPdf($entity);
            }

            $allowedEntities[] = $entity;
        }

        if ($allowedEntities === []) {
            throw new NotFound("No accessible records found.");
        }

        $filteredCollection = new EntityCollection($allowedEntities, $entityType);

        $templateWrapper = new TemplateWrapper($template);

        $engine = $this->config->get('pdfEngine') ?? self::DEFAULT_ENGINE;

        $printer = $this->builder
            ->setTemplate($templateWrapper)
            ->setEngine($engine)
            ->build();

        $contents = $printer->printCollection($filteredCollection, $params, $idDataMap);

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

        $attachmentSaved = false;

        try {
            $attachment
                ->setName($filename)
                ->setType($type)
                ->setRole(self::ATTACHMENT_MASS_PDF_ROLE)
                ->setSize($stream->getSize());

            $this->entityManager->saveEntity($attachment);
            $attachmentSaved = true;

            $this->fileStorageManager->putStream($attachment, $stream);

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
        } catch (Throwable $e) {
            if ($attachmentSaved) {
                try {
                    $this->entityManager->removeEntity($attachment);
                } catch (Throwable) {
                    // Best-effort cleanup of orphan attachment record.
                }
            }

            throw $e;
        } finally {
            $stream->close();
        }

        return $attachment->getId();
    }

    private function isValidEntityType(string $entityType): bool
    {
        if (!(bool) $this->metadata->get(['scopes', $entityType, 'entity'])) {
            return false;
        }

        if (!$this->entityManager->hasRepository($entityType)) {
            return false;
        }

        if ($this->entityManager->getDefs()->tryGetEntity($entityType)?->getParam('skipRebuild')) {
            return false;
        }

        return $this->entityManager->getRepository($entityType) instanceof RDBRepository;
    }
}
