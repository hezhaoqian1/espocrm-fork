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

namespace tests\unit\Espo\Modules\Crm\EntryPoints;

use Espo\Core\Api\Request;
use Espo\Core\Api\ResponseWrapper;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\HookManager;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Client\ActionRenderer;
use Espo\Core\Utils\Hasher;
use Espo\Core\Utils\Metadata;
use Espo\Modules\Crm\Entities\Campaign;
use Espo\Modules\Crm\Entities\CampaignTrackingUrl;
use Espo\Modules\Crm\Entities\EmailQueueItem;
use Espo\Modules\Crm\EntryPoints\CampaignUrl;
use Espo\Modules\Crm\Tools\Campaign\LogService;
use GuzzleHttp\Psr7\Response as Psr7Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CampaignUrlSecurityTest extends TestCase
{
    public function testCampaignTrackingUrlMetadataRequiresProtocol(): void
    {
        $path = dirname(__DIR__, 6) . '/application/Espo/Modules/Crm/Resources/metadata/entityDefs/CampaignTrackingUrl.json';
        $raw = file_get_contents($path);

        $this->assertIsString($raw);

        $decoded = json_decode($raw, true);

        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['fields']['url']['protocolRequired'] ?? false);
    }

    public function testValidHttpsTrackingUrlReturnsPsr7RedirectWithoutObStartOrDie(): void
    {
        $targetUrl = 'https://example.com/landing?utm_source=crm&id=1#promo';

        $entryPoint = $this->createEntryPoint($targetUrl);
        $request = $this->createRequest('track-1', 'uid-1', 'valid-hash');
        $response = new ResponseWrapper(new Psr7Response());

        $entryPoint->run($request, $response);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame($targetUrl, $response->getHeader('Location'));
        $this->assertSame('', (string) $response->getBody());
    }

    public function testValidHttpTrackingUrlReturnsPsr7Redirect(): void
    {
        $targetUrl = 'http://example.com:8080/promo';

        $entryPoint = $this->createEntryPoint($targetUrl);
        $request = $this->createRequest('track-1', 'uid-1', 'valid-hash');
        $response = new ResponseWrapper(new Psr7Response());

        $entryPoint->run($request, $response);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame($targetUrl, $response->getHeader('Location'));
        $this->assertSame('', (string) $response->getBody());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function legacySchemelessRedirectUrlProvider(): array
    {
        return [
            'domain with path' => ['example.com/promo', 'https://example.com/promo'],
            'domain with port and path' => ['example.com:8080/promo?a=1#b', 'https://example.com:8080/promo?a=1#b'],
            'bare domain' => ['example.com', 'https://example.com'],
            'domain with url in query' => [
                'www.example.com/path?next=https://other.com',
                'https://www.example.com/path?next=https://other.com',
            ],
        ];
    }

    #[DataProvider('legacySchemelessRedirectUrlProvider')]
    public function testLegacySchemelessTrackingUrlNormalizesToHttpsRedirect(string $storedUrl, string $expectedUrl): void
    {
        $hookManager = $this->createMock(HookManager::class);
        $hookManager->expects($this->once())
            ->method('process')
            ->with(
                CampaignTrackingUrl::ENTITY_TYPE,
                'afterClick',
                $this->isInstanceOf(CampaignTrackingUrl::class),
                [],
                ['uid' => 'uid-1']
            );

        $entryPoint = $this->createEntryPoint($storedUrl, hookManager: $hookManager);
        $request = $this->createRequest('track-1', 'uid-1', 'valid-hash');
        $response = new ResponseWrapper(new Psr7Response());

        $entryPoint->run($request, $response);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame($expectedUrl, $response->getHeader('Location'));
        $this->assertSame('', (string) $response->getBody());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidRedirectUrlProvider(): array
    {
        return [
            'javascript double slash' => ['javascript://alert(1)'],
            'javascript opaque' => ['javascript:alert(1)'],
            'data double slash' => ['data://text/html;base64,PHNjcmlwdD4='],
            'data opaque' => ['data:text/html,<script>alert(1)</script>'],
            'vbscript double slash' => ['vbscript://foo'],
            'vbscript opaque' => ['vbscript:msgbox(1.0)'],
            'file protocol' => ['file:///etc/passwd'],
            'ftp protocol' => ['ftp://example.com/a'],
            'http opaque' => ['http:alert(1.2)'],
            'mailto opaque' => ['mailto:a@b.com'],
            'crlf header injection' => ["https://example.com/\r\nSet-Cookie: pwn=1"],
            'lf header injection' => ["https://example.com/\nLocation: https://evil.com"],
            'null byte' => ["https://example.com/\0"],
            'leading whitespace' => [' example.com/promo'],
            'trailing whitespace' => ['example.com/promo '],
            'protocol relative' => ['//evil.com/path'],
            'https without host' => ['https:///path'],
            'schemeless single label' => ['localhost/path'],
            'backslash confusion' => ['https://example.com\\evil.com'],
        ];
    }

    #[DataProvider('invalidRedirectUrlProvider')]
    public function testInvalidOrDangerousTrackingUrlIsRejectedWithoutSettingLocation(string $badUrl): void
    {
        $hookManager = $this->createMock(HookManager::class);
        $hookManager->expects($this->never())->method('process');

        $logService = $this->createMock(LogService::class);
        $logService->expects($this->never())->method('logClicked');

        $entryPoint = $this->createEntryPoint($badUrl, hookManager: $hookManager, logService: $logService);
        $request = $this->createRequest('track-1', 'uid-1', 'valid-hash');
        $response = new ResponseWrapper(new Psr7Response());

        try {
            $entryPoint->run($request, $response);

            $this->fail("Expected BadRequest exception for unsafe redirect URL: {$badUrl}");
        } catch (BadRequest) {
            $this->assertFalse(
                $response->hasHeader('Location'),
                'Location header must not be set when redirect URL is rejected.'
            );
            $this->assertNotSame(302, $response->getStatusCode());
        }
    }

    #[DataProvider('invalidRedirectUrlProvider')]
    public function testInvalidRedirectUrlWithQueueItemDoesNotTriggerAfterClickOrLogClicked(string $badUrl): void
    {
        $trackingUrl = $this->createTrackingUrl($badUrl, 'Redirect', 'camp-1');

        $queueItem = new EmailQueueItem(
            EmailQueueItem::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'targetType' => ['type' => 'varchar'],
                    'targetId' => ['type' => 'id'],
                ],
            ]
        );
        $queueItem->set('id', 'queue-1');
        $queueItem->set('targetType', 'Contact');
        $queueItem->set('targetId', 'contact-1');
        $queueItem->setAsNotNew();

        $campaign = new Campaign(
            Campaign::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                ],
            ]
        );
        $campaign->set('id', 'camp-1');
        $campaign->setAsNotNew();

        $target = new CoreEntity(
            'Contact',
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                ],
            ]
        );
        $target->set('id', 'contact-1');
        $target->setAsNotNew();

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')->willReturnCallback(
            static fn (string $entityType, string $id): ?CoreEntity => match ([$entityType, $id]) {
                [CampaignTrackingUrl::ENTITY_TYPE, 'track-1'] => $trackingUrl,
                [EmailQueueItem::ENTITY_TYPE, 'queue-1'] => $queueItem,
                [Campaign::ENTITY_TYPE, 'camp-1'] => $campaign,
                ['Contact', 'contact-1'] => $target,
                default => null,
            }
        );

        $hookManager = $this->createMock(HookManager::class);
        $hookManager->expects($this->never())->method('process');

        $logService = $this->createMock(LogService::class);
        $logService->expects($this->never())->method('logClicked');

        $entryPoint = new CampaignUrl(
            $entityManager,
            $logService,
            $this->createMock(Hasher::class),
            $hookManager,
            $this->createMock(Metadata::class),
            $this->createMock(ActionRenderer::class),
        );

        $request = $this->createQueryRequest([
            'id' => 'track-1',
            'queueItemId' => 'queue-1',
        ]);
        $response = new ResponseWrapper(new Psr7Response());

        try {
            $entryPoint->run($request, $response);

            $this->fail("Expected BadRequest exception for unsafe redirect URL: {$badUrl}");
        } catch (BadRequest) {
            $this->assertFalse($response->hasHeader('Location'));
            $this->assertNotSame(302, $response->getStatusCode());
        }
    }

    public function testShowMessageActionSkipsRedirectUrlValidationAndRendersMessage(): void
    {
        $hookManager = $this->createMock(HookManager::class);
        $hookManager->expects($this->once())->method('process');

        $actionRenderer = $this->createMock(ActionRenderer::class);
        $actionRenderer->expects($this->once())->method('write');

        $entryPoint = $this->createEntryPoint(
            'javascript:alert(1)',
            action: CampaignTrackingUrl::ACTION_SHOW_MESSAGE,
            hookManager: $hookManager,
            actionRenderer: $actionRenderer,
        );
        $request = $this->createRequest('track-1', 'uid-1', 'valid-hash');
        $response = new ResponseWrapper(new Psr7Response());

        $entryPoint->run($request, $response);

        $this->assertFalse($response->hasHeader('Location'));
    }

    public function testEmptyTrackingUrlDoesNotSetLocationHeader(): void
    {
        $entryPoint = $this->createEntryPoint(null);
        $request = $this->createRequest('track-1', 'uid-1', 'valid-hash');
        $response = new ResponseWrapper(new Psr7Response());

        $entryPoint->run($request, $response);

        $this->assertFalse($response->hasHeader('Location'));
        $this->assertSame(200, $response->getStatusCode());
    }

    private function createTrackingUrl(?string $url, string $action = 'Redirect', ?string $campaignId = null): CampaignTrackingUrl
    {
        $trackingUrl = new CampaignTrackingUrl(
            CampaignTrackingUrl::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'action' => ['type' => 'varchar'],
                    'url' => ['type' => 'varchar'],
                    'message' => ['type' => 'text'],
                    'campaignId' => ['type' => 'id'],
                ],
            ]
        );
        $trackingUrl->set('id', 'track-1');
        $trackingUrl->set('action', $action);
        $trackingUrl->set('url', $url);
        $trackingUrl->set('message', 'Thank you');
        $trackingUrl->set('campaignId', $campaignId);
        $trackingUrl->setAsNotNew();

        return $trackingUrl;
    }

    private function createEntryPoint(
        ?string $url,
        string $action = 'Redirect',
        ?HookManager $hookManager = null,
        ?LogService $logService = null,
        ?ActionRenderer $actionRenderer = null,
    ): CampaignUrl {
        $trackingUrl = $this->createTrackingUrl($url, $action);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')
            ->with(CampaignTrackingUrl::ENTITY_TYPE, 'track-1')
            ->willReturn($trackingUrl);

        $hasher = $this->createMock(Hasher::class);
        $hasher->method('hash')
            ->with('uid-1')
            ->willReturn('valid-hash');

        return new CampaignUrl(
            $entityManager,
            $logService ?? $this->createMock(LogService::class),
            $hasher,
            $hookManager ?? $this->createMock(HookManager::class),
            $this->createMock(Metadata::class),
            $actionRenderer ?? $this->createMock(ActionRenderer::class),
        );
    }

    private function createRequest(string $id, string $uid, string $hash): Request
    {
        return $this->createQueryRequest([
            'id' => $id,
            'uid' => $uid,
            'hash' => $hash,
        ]);
    }

    /**
     * @param array<string, ?string> $params
     */
    private function createQueryRequest(array $params): Request
    {
        $request = $this->createMock(Request::class);
        $request->method('getQueryParam')->willReturnCallback(
            static fn (string $name): ?string => $params[$name] ?? null
        );

        return $request;
    }
}
