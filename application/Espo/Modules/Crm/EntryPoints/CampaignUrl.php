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

use Espo\Core\Utils\Client\ActionRenderer;
use Espo\Entities\EmailAddress;
use Espo\Modules\Crm\Entities\Campaign;
use Espo\Modules\Crm\Tools\Campaign\LogService;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use Espo\Modules\Crm\Entities\CampaignTrackingUrl;
use Espo\Modules\Crm\Entities\EmailQueueItem;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\EntryPoint\EntryPoint;
use Espo\Core\EntryPoint\Traits\NoAuth;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\NotFoundSilent;
use Espo\Core\HookManager;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Hasher;
use Espo\Core\Utils\Metadata;

class CampaignUrl implements EntryPoint
{
    use NoAuth;

    public function __construct(
        private EntityManager $entityManager,
        private LogService $service,
        private Hasher $hasher,
        private HookManager $hookManager,
        private Metadata $metadata,
        private ActionRenderer $actionRenderer
    ) {}

    /**
     * @throws BadRequest
     * @throws NotFoundSilent
     */
    public function run(Request $request, Response $response): void
    {
        $queueItemId = $request->getQueryParam('queueItemId') ?? null;
        $trackingUrlId = $request->getQueryParam('id') ?? null;
        $emailAddress = $request->getQueryParam('emailAddress') ?? null;
        $hash = $request->getQueryParam('hash') ?? null;
        $uid = $request->getQueryParam('uid') ?? null;

        if (!$trackingUrlId) {
            throw new BadRequest("No tracking URL ID.");
        }

        /** @var ?CampaignTrackingUrl $trackingUrl */
        $trackingUrl = $this->entityManager->getEntityById(CampaignTrackingUrl::ENTITY_TYPE, $trackingUrlId);

        if (!$trackingUrl) {
            throw new NotFoundSilent("Tracking URL not found.");
        }

        $redirectUrl = null;

        if ($trackingUrl->getAction() !== CampaignTrackingUrl::ACTION_SHOW_MESSAGE) {
            $url = $trackingUrl->getUrl();

            if ($url !== null && $url !== '') {
                $redirectUrl = $this->normalizeAndValidateRedirectUrl($url);

                if ($redirectUrl === null) {
                    throw new BadRequest("Invalid redirect URL.");
                }
            }
        }

        if ($emailAddress && $hash) {
            $this->processWithHash($trackingUrl, $emailAddress, $hash);
        } else if ($uid && $hash) {
            $this->processWithUniqueId($trackingUrl, $uid, $hash);
        } else {
            if (!$queueItemId) {
                throw new BadRequest("No item ID.");
            }

            /** @var ?EmailQueueItem $queueItem */
            $queueItem = $this->entityManager->getEntityById(EmailQueueItem::ENTITY_TYPE, $queueItemId);

            if (!$queueItem) {
                throw new NotFoundSilent("Item not found.");
            }

            $this->processWithQueueItem($trackingUrl, $queueItem);
        }

        if ($trackingUrl->getAction() === CampaignTrackingUrl::ACTION_SHOW_MESSAGE) {
            $this->displayMessage($response, $trackingUrl->getMessage());

            return;
        }

        $this->applySecurityHeaders($response);

        if ($redirectUrl !== null) {
            $response->setStatus(302);
            $response->setHeader('Location', $redirectUrl);
        }
    }

    private function normalizeAndValidateRedirectUrl(string $url): ?string
    {
        if ($url === '' || $url !== trim($url)) {
            return null;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return null;
        }

        if (str_starts_with($url, '//')) {
            return null;
        }

        if (preg_match('/^[a-zA-Z][a-zA-Z0-9+\-.]*:\/\//', $url) === 1) {
            return $this->isValidRedirectUrl($url) ? $url : null;
        }

        if (preg_match('/^[a-zA-Z0-9-]+(?:\.[a-zA-Z0-9-]+)+(?::\d+)?(?:[\/?#].*)?$/D', $url) !== 1) {
            return null;
        }

        $normalizedUrl = 'https://' . $url;

        return $this->isValidRedirectUrl($normalizedUrl) ? $normalizedUrl : null;
    }

    private function isValidRedirectUrl(string $url): bool
    {
        if ($url === '' || $url !== trim($url)) {
            return false;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return false;
        }

        if (preg_match('/^https?:\/\//i', $url) !== 1) {
            return false;
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        if (parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null) {
            return false;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);

        if (!is_string($scheme) || !is_string($host) || $host === '') {
            return false;
        }

        return in_array(strtolower($scheme), ['http', 'https'], true);
    }

    /**
     * @throws NotFoundSilent
     */
    private function processWithQueueItem(CampaignTrackingUrl $trackingUrl, EmailQueueItem $queueItem): void
    {
        $massEmail = $queueItem->getMassEmail();

        if (!$massEmail) {
            throw new NotFoundSilent("Item not found.");
        }

        $trackingCampaignId = $trackingUrl->getCampaignId();
        $massEmailCampaignId = $massEmail->getCampaignId();

        if (
            $trackingCampaignId !== null &&
            $trackingCampaignId !== '' &&
            $massEmailCampaignId !== $trackingCampaignId
        ) {
            throw new NotFoundSilent("Item not found.");
        }

        $associatedCampaignId = ($trackingCampaignId !== null && $trackingCampaignId !== '') ?
            $trackingCampaignId :
            $massEmailCampaignId;

        /** @var ?Campaign $associatedCampaign */
        $associatedCampaign = null;

        if ($associatedCampaignId !== null && $associatedCampaignId !== '') {
            /** @var ?Campaign $associatedCampaign */
            $associatedCampaign = $this->entityManager->getEntityById(Campaign::ENTITY_TYPE, $associatedCampaignId);
        }

        if ($associatedCampaign === null) {
            $associatedCampaign = $massEmail->getCampaign();
        }

        if ($associatedCampaign && $associatedCampaign->getType() === Campaign::TYPE_INFORMATIONAL_EMAIL) {
            throw new NotFoundSilent("Item not found.");
        }

        $targetType = $queueItem->get('targetType');
        $targetId = $queueItem->get('targetId');

        if (
            !is_string($targetType) ||
            $targetType === '' ||
            !is_string($targetId) ||
            $targetId === '' ||
            !$this->entityManager->hasRepository($targetType)
        ) {
            throw new NotFoundSilent("Item not found.");
        }

        $target = $this->entityManager->getEntityById($targetType, $targetId);
        $campaign = ($trackingCampaignId !== null && $trackingCampaignId !== '') ? $associatedCampaign : null;

        if ($target) {
            $this->hookManager->process(CampaignTrackingUrl::ENTITY_TYPE, 'afterClick', $trackingUrl, [], [
                'targetId' => $targetId,
                'targetType' => $targetType,
            ]);
        }

        if ($campaign && $target) {
            $this->service->logClicked($campaign->getId(), $queueItem, $trackingUrl);
        }
    }

    /**
     * @throws NotFoundSilent
     */
    private function processWithHash(CampaignTrackingUrl $trackingUrl, string $emailAddress, string $hash): void
    {
        $hashActual = $this->hasher->hash($emailAddress);

        if (!hash_equals($hashActual, $hash)) {
            throw new NotFoundSilent();
        }

        $eaRepository = $this->getEmailAddressRepository();

        $ea = $eaRepository->getByAddress($emailAddress);

        if (!$ea) {
            throw new NotFoundSilent();
        }

        $entityList = $eaRepository->getEntityListByAddressId($ea->getId());

        foreach ($entityList as $target) {
            $this->hookManager->process(CampaignTrackingUrl::ENTITY_TYPE, 'afterClick', $trackingUrl, [], [
                'targetId' => $target->getId(),
                'targetType' => $target->getEntityType(),
            ]);
        }
    }

    /**
     * @throws NotFoundSilent
     */
    private function processWithUniqueId(CampaignTrackingUrl $trackingUrl, string $uid, string $hash): void
    {
        $hashActual = $this->hasher->hash($uid);

        if (!hash_equals($hashActual, $hash)) {
            throw new NotFoundSilent();
        }

        $this->hookManager->process(CampaignTrackingUrl::ENTITY_TYPE, 'afterClick', $trackingUrl, [], [
            'uid' => $uid,
        ]);
    }

    private function displayMessage(Response $response, ?string $message): void
    {
        $data = [
            'message' => $message ?? '',
            'view' => $this->metadata->get(['clientDefs', 'Campaign', 'trackingUrlMessageView']),
            'template' => $this->metadata->get(['clientDefs', 'Campaign', 'trackingUrlMessageTemplate']),
        ];

        $params = ActionRenderer\Params::create('crm:controllers/tracking-url', 'displayMessage', $data);

        $this->actionRenderer->write($response, $params);
        $this->applySecurityHeaders($response);
    }

    private function applySecurityHeaders(Response $response): void
    {
        $response
            ->setHeader('Cache-Control', 'no-store')
            ->setHeader('Pragma', 'no-cache')
            ->setHeader('Referrer-Policy', 'no-referrer');
    }

    private function getEmailAddressRepository(): EmailAddressRepository
    {
        /** @var EmailAddressRepository */
        return $this->entityManager->getRepository(EmailAddress::ENTITY_TYPE);
    }
}
