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

namespace Espo\Modules\Crm\EntryPoints;

use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Campaign;
use Espo\Modules\Crm\Entities\EmailQueueItem;
use Espo\Modules\Crm\Tools\Campaign\LogService;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\EntryPoint\EntryPoint;
use Espo\Core\EntryPoint\Traits\NoAuth;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\NotFoundSilent;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Config;

/**
 * @noinspection PhpUnused
 */
class CampaignTrackOpened implements EntryPoint
{
    use NoAuth;

    private const string PIXEL_PNG =
        "\x89\x50\x4e\x47\x0d\x0a\x1a\x0a\x00\x00\x00\x0d\x49\x48\x44\x52" .
        "\x00\x00\x00\x01\x00\x00\x00\x01\x08\x04\x00\x00\x00\xb5\x1c\x0c" .
        "\x02\x00\x00\x00\x0b\x49\x44\x41\x54\x78\xda\x63\x64\x60\x00\x00" .
        "\x00\x06\x00\x02\x30\x81\xd0\x2f\x00\x00\x00\x00\x49\x45\x4e\x44" .
        "\xae\x42\x60\x82";

    public function __construct(
        private EntityManager $entityManager,
        private LogService $service,
        private User $user,
        private Config $config,
    ) {}

    /**
     * @throws BadRequest
     * @throws NotFoundSilent
     */
    public function run(Request $request, Response $response): void
    {
        $id = $request->getQueryParam('id');

        if (!$id) {
            throw new BadRequest("No id.");
        }

        $queueItemId = $id;

        /** @var ?EmailQueueItem $queueItem */
        $queueItem = $this->entityManager->getEntityById(EmailQueueItem::ENTITY_TYPE, $queueItemId);

        if (!$queueItem) {
            throw new NotFoundSilent("Item not found.");
        }

        if ($this->user->isSystem() && $this->config->get('massEmailOpenTracking')) {
            $targetType = $queueItem->get('targetType');
            $targetId = $queueItem->get('targetId');

            $target = is_string($targetType) &&
                $targetType !== '' &&
                is_string($targetId) &&
                $targetId !== '' &&
                $this->entityManager->hasRepository($targetType) ?
                $this->entityManager->getEntityById($targetType, $targetId) :
                null;

            if ($target) {
                $massEmail = $queueItem->getMassEmail();
                $campaign = $massEmail?->getCampaign();

                if ($campaign && $campaign->getType() !== Campaign::TYPE_INFORMATIONAL_EMAIL) {
                    $this->service->logOpened($campaign->getId(), $queueItem);
                }
            }
        }

        $this->writePixel($response);
    }

    private function writePixel(Response $response): void
    {
        $response->setHeader('Content-Type', 'image/png');
        $response->setHeader('Content-Length', (string) strlen(self::PIXEL_PNG));
        $response->setHeader('X-Content-Type-Options', 'nosniff');
        $response->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate');
        $response->setHeader('Pragma', 'no-cache');
        $response->writeBody(self::PIXEL_PNG);
    }
}
