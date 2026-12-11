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

namespace Espo\EntryPoints;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\EntryPoint\EntryPoint;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Util;
use Espo\ORM\Entity;
use Espo\Tools\Pdf\Service;

class Pdf implements EntryPoint
{
    public function __construct(
        private EntityManager $entityManager,
        private Service $service,
        private Acl $acl,
    ) {}

    public function run(Request $request, Response $response): void
    {
        $entityId = $request->getQueryParam('entityId');
        $entityType = $request->getQueryParam('entityType');
        $templateId = $request->getQueryParam('templateId');

        if (
            !is_string($entityId) ||
            $entityId === '' ||
            trim($entityId) !== $entityId ||
            !is_string($entityType) ||
            $entityType === '' ||
            trim($entityType) !== $entityType ||
            !is_string($templateId) ||
            $templateId === '' ||
            trim($templateId) !== $templateId
        ) {
            throw new BadRequest("No entityId or entityType or templateId.");
        }

        $result = $this->service->generate($entityType, $entityId, $templateId);

        $fileName = $result->getFilename();

        if ($fileName === null) {
            $entity = $this->entityManager->getEntityById($entityType, $entityId);
            $fileName = $entity !== null ? $this->composeFileName($entity) : ($entityId . '.pdf');
        }

        $fileName = Util::sanitizeFileName($fileName);

        $response
            ->setHeader('Content-Type', 'application/pdf')
            ->setHeader('Cache-Control', 'private, must-revalidate, post-check=0, pre-check=0, max-age=1')
            ->setHeader('Expires', 'Sat, 26 Jul 1997 05:00:00 GMT')
            ->setHeader('Last-Modified', gmdate('D, d M Y H:i:s') . ' GMT')
            ->setHeader('Content-Disposition', 'inline; filename="' . $fileName . '"');

        if (!$request->getServerParam('HTTP_ACCEPT_ENCODING')) {
            $response->setHeader('Content-Length', (string) $result->getStream()->getSize());
        }

        $response->writeBody($result->getStream());
    }

    private function composeFileName(Entity $entity): string
    {
        $entityType = $entity->getEntityType();

        $canReadName =
            $this->acl->checkField($entityType, Field::NAME, Table::ACTION_READ) &&
            !in_array(Field::NAME, $this->acl->getScopeForbiddenAttributeList($entityType), true);

        $name = $canReadName ? $entity->get(Field::NAME) : null;

        if (!is_string($name) || trim($name) === '') {
            $name = $entity->getId();
        }

        return $name . '.pdf';
    }
}
