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
use Espo\Core\Exceptions\NotFoundSilent;
use Espo\Core\HookManager;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Client\ActionRenderer;
use Espo\Core\Utils\Hasher;
use Espo\Core\Utils\Metadata;
use Espo\Modules\Crm\Entities\Campaign;
use Espo\Modules\Crm\Entities\CampaignTrackingUrl;
use Espo\Modules\Crm\Entities\EmailQueueItem;
use Espo\Modules\Crm\Entities\MassEmail;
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
        $this->assertSame('no-store', $response->getHeader('Cache-Control'));
        $this->assertSame('no-cache', $response->getHeader('Pragma'));
        $this->assertSame('no-referrer', $response->getHeader('Referrer-Policy'));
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
        $this->assertSame('no-store', $response->getHeader('Cache-Control'));
        $this->assertSame('no-cache', $response->getHeader('Pragma'));
        $this->assertSame('no-referrer', $response->getHeader('Referrer-Policy'));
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
            'userinfo user and pass' => ['https://user:pass@example.com/promo'],
            'userinfo user only' => ['https://user@example.com/promo'],
            'userinfo pass only' => ['https://:pass@example.com/promo'],
            'userinfo empty at' => ['https://@example.com/promo'],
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
        $this->assertSame('no-store', $response->getHeader('Cache-Control'));
        $this->assertSame('no-cache', $response->getHeader('Pragma'));
        $this->assertSame('no-referrer', $response->getHeader('Referrer-Policy'));
    }

    public function testValidHttpsUrlWithAtSignInQueryStringIsAllowed(): void
    {
        $targetUrl = 'https://example.com/promo?email=alice@example.com';

        $entryPoint = $this->createEntryPoint($targetUrl);
        $request = $this->createRequest('track-1', 'uid-1', 'valid-hash');
        $response = new ResponseWrapper(new Psr7Response());

        $entryPoint->run($request, $response);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame($targetUrl, $response->getHeader('Location'));
        $this->assertSame('no-store', $response->getHeader('Cache-Control'));
        $this->assertSame('no-cache', $response->getHeader('Pragma'));
        $this->assertSame('no-referrer', $response->getHeader('Referrer-Policy'));
    }

    public function testMissingTrackingUrlThrowsStaticNotFoundSilentWithoutReflectingId(): void
    {
        $attackerId = '<script>alert(1)</script>';

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')
            ->with(CampaignTrackingUrl::ENTITY_TYPE, $attackerId)
            ->willReturn(null);

        $entryPoint = new CampaignUrl(
            $entityManager,
            $this->createMock(LogService::class),
            $this->createMock(Hasher::class),
            $this->createMock(HookManager::class),
            $this->createMock(Metadata::class),
            $this->createMock(ActionRenderer::class),
        );

        try {
            $entryPoint->run(
                $this->createQueryRequest(['id' => $attackerId, 'queueItemId' => 'queue-1']),
                new ResponseWrapper(new Psr7Response()),
            );

            $this->fail('Expected NotFoundSilent for missing tracking URL.');
        } catch (NotFoundSilent $e) {
            $this->assertSame('Tracking URL not found.', $e->getMessage());
            $this->assertStringNotContainsString($attackerId, $e->getMessage());
        }
    }

    public function testQueueItemWithoutMassEmailThrowsNotFoundSilent(): void
    {
        $trackingUrl = $this->createTrackingUrl('https://example.com/promo', 'Redirect', 'camp-1');

        $queueItem = $this->createQueueItemMock('queue-1', 'Contact', 'contact-1', null);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')->willReturnCallback(
            static fn (string $entityType, string $id): ?CoreEntity => match ([$entityType, $id]) {
                [CampaignTrackingUrl::ENTITY_TYPE, 'track-1'] => $trackingUrl,
                [EmailQueueItem::ENTITY_TYPE, 'queue-1'] => $queueItem,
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

        $response = new ResponseWrapper(new Psr7Response());

        try {
            $entryPoint->run(
                $this->createQueryRequest(['id' => 'track-1', 'queueItemId' => 'queue-1']),
                $response,
            );

            $this->fail('Expected NotFoundSilent when EmailQueueItem has no MassEmail.');
        } catch (NotFoundSilent) {
            $this->assertFalse($response->hasHeader('Location'));
        }
    }

    /**
     * @return array<string, array{0: ?string}>
     */
    public static function mismatchedMassEmailCampaignIdProvider(): array
    {
        return [
            'different campaign id' => ['camp-other'],
            'mass email without campaign' => [null],
        ];
    }

    #[DataProvider('mismatchedMassEmailCampaignIdProvider')]
    public function testQueueItemCampaignMismatchThrowsNotFoundSilent(?string $massEmailCampaignId): void
    {
        $trackingUrl = $this->createTrackingUrl('https://example.com/promo', 'Redirect', 'camp-1');
        $massEmail = $this->createMassEmailMock($massEmailCampaignId, null);
        $queueItem = $this->createQueueItemMock('queue-1', 'Contact', 'contact-1', $massEmail);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with('Contact')->willReturn(true);
        $entityManager->method('getEntityById')->willReturnCallback(
            static fn (string $entityType, string $id): ?CoreEntity => match ([$entityType, $id]) {
                [CampaignTrackingUrl::ENTITY_TYPE, 'track-1'] => $trackingUrl,
                [EmailQueueItem::ENTITY_TYPE, 'queue-1'] => $queueItem,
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

        $response = new ResponseWrapper(new Psr7Response());

        try {
            $entryPoint->run(
                $this->createQueryRequest(['id' => 'track-1', 'queueItemId' => 'queue-1']),
                $response,
            );

            $this->fail('Expected NotFoundSilent on campaign mismatch.');
        } catch (NotFoundSilent $e) {
            $this->assertSame('Item not found.', $e->getMessage());
            $this->assertFalse($response->hasHeader('Location'));
        }
    }

    /**
     * @return array<string, array{0: ?string}>
     */
    public static function informationalCampaignTrackingIdProvider(): array
    {
        return [
            'tracking url bound to informational campaign' => ['camp-info'],
            'unattached tracking url with informational mass email' => [null],
        ];
    }

    #[DataProvider('informationalCampaignTrackingIdProvider')]
    public function testQueueItemInformationalCampaignThrowsNotFoundSilent(?string $trackingCampaignId): void
    {
        $trackingUrl = $this->createTrackingUrl('https://example.com/promo', 'Redirect', $trackingCampaignId);
        $campaign = $this->createCampaignEntity('camp-info', Campaign::TYPE_INFORMATIONAL_EMAIL);
        $massEmail = $this->createMassEmailMock('camp-info', $campaign);
        $queueItem = $this->createQueueItemMock('queue-1', 'Contact', 'contact-1', $massEmail);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with('Contact')->willReturn(true);
        $entityManager->method('getEntityById')->willReturnCallback(
            static fn (string $entityType, string $id): ?CoreEntity => match ([$entityType, $id]) {
                [CampaignTrackingUrl::ENTITY_TYPE, 'track-1'] => $trackingUrl,
                [EmailQueueItem::ENTITY_TYPE, 'queue-1'] => $queueItem,
                [Campaign::ENTITY_TYPE, 'camp-info'] => $campaign,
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

        $response = new ResponseWrapper(new Psr7Response());

        try {
            $entryPoint->run(
                $this->createQueryRequest(['id' => 'track-1', 'queueItemId' => 'queue-1']),
                $response,
            );

            $this->fail('Expected NotFoundSilent for informational email campaign.');
        } catch (NotFoundSilent $e) {
            $this->assertSame('Item not found.', $e->getMessage());
            $this->assertFalse($response->hasHeader('Location'));
        }
    }

    /**
     * @return array<string, array{0: ?string, 1: ?string, 2: bool}>
     */
    public static function invalidQueueItemTargetProvider(): array
    {
        return [
            'null targetType' => [null, 'contact-1', false],
            'empty targetType' => ['', 'contact-1', false],
            'null targetId' => ['Contact', null, true],
            'empty targetId' => ['Contact', '', true],
            'unknown targetType repository' => ['NonExistentEntity', 'contact-1', false],
        ];
    }

    #[DataProvider('invalidQueueItemTargetProvider')]
    public function testQueueItemWithMalformedTargetThrowsNotFoundSilentWithout500(
        ?string $targetType,
        ?string $targetId,
        bool $hasRepository,
    ): void {
        $trackingUrl = $this->createTrackingUrl('https://example.com/promo', 'Redirect', 'camp-1');
        $campaign = $this->createCampaignEntity('camp-1', Campaign::TYPE_EMAIL);
        $massEmail = $this->createMassEmailMock('camp-1', $campaign);
        $queueItem = $this->createQueueItemMock('queue-1', $targetType, $targetId, $massEmail);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->willReturn($hasRepository);
        $entityManager->method('getEntityById')->willReturnCallback(
            static function (string $entityType, string $id) use ($trackingUrl, $queueItem, $campaign): CoreEntity {
                if ($entityType === CampaignTrackingUrl::ENTITY_TYPE && $id === 'track-1') {
                    return $trackingUrl;
                }

                if ($entityType === EmailQueueItem::ENTITY_TYPE && $id === 'queue-1') {
                    return $queueItem;
                }

                if ($entityType === Campaign::ENTITY_TYPE && $id === 'camp-1') {
                    return $campaign;
                }

                throw new \RuntimeException("ORM: Repository '$entityType' does not exist.");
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

        $response = new ResponseWrapper(new Psr7Response());

        $this->expectException(NotFoundSilent::class);

        $entryPoint->run(
            $this->createQueryRequest(['id' => 'track-1', 'queueItemId' => 'queue-1']),
            $response,
        );
    }

    public function testValidQueueItemWithMatchingCampaignLogsClickAndSetsSecurityHeaders(): void
    {
        $trackingUrl = $this->createTrackingUrl('https://example.com/promo', 'Redirect', 'camp-1');
        $campaign = $this->createCampaignEntity('camp-1', Campaign::TYPE_EMAIL);
        $massEmail = $this->createMassEmailMock('camp-1', $campaign);
        $queueItem = $this->createQueueItemMock('queue-1', 'Contact', 'contact-1', $massEmail);

        $target = new CoreEntity('Contact', ['attributes' => ['id' => ['type' => 'id']]]);
        $target->set('id', 'contact-1');
        $target->setAsNotNew();

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with('Contact')->willReturn(true);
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
        $hookManager->expects($this->once())
            ->method('process')
            ->with(
                CampaignTrackingUrl::ENTITY_TYPE,
                'afterClick',
                $trackingUrl,
                [],
                ['targetId' => 'contact-1', 'targetType' => 'Contact']
            );

        $logService = $this->createMock(LogService::class);
        $logService->expects($this->once())
            ->method('logClicked')
            ->with('camp-1', $queueItem, $trackingUrl);

        $entryPoint = new CampaignUrl(
            $entityManager,
            $logService,
            $this->createMock(Hasher::class),
            $hookManager,
            $this->createMock(Metadata::class),
            $this->createMock(ActionRenderer::class),
        );

        $response = new ResponseWrapper(new Psr7Response());

        $entryPoint->run(
            $this->createQueryRequest(['id' => 'track-1', 'queueItemId' => 'queue-1']),
            $response,
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('https://example.com/promo', $response->getHeader('Location'));
        $this->assertSame('no-store', $response->getHeader('Cache-Control'));
        $this->assertSame('no-cache', $response->getHeader('Pragma'));
        $this->assertSame('no-referrer', $response->getHeader('Referrer-Policy'));
    }

    private function createCampaignEntity(string $id, string $type): Campaign
    {
        $campaign = new Campaign(
            Campaign::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => 'id'],
                    'type' => ['type' => 'varchar'],
                ],
            ]
        );
        $campaign->set('id', $id);
        $campaign->set('type', $type);
        $campaign->setAsNotNew();

        return $campaign;
    }

    private function createMassEmailMock(?string $campaignId, ?Campaign $campaign): MassEmail
    {
        $massEmail = $this->createMock(MassEmail::class);
        $massEmail->method('getCampaignId')->willReturn($campaignId);
        $massEmail->method('getCampaign')->willReturn($campaign);

        return $massEmail;
    }

    private function createQueueItemMock(
        string $id,
        ?string $targetType,
        ?string $targetId,
        ?MassEmail $massEmail,
    ): EmailQueueItem {
        $queueItem = $this->createMock(EmailQueueItem::class);
        $queueItem->method('getId')->willReturn($id);
        $queueItem->method('getMassEmail')->willReturn($massEmail);
        $queueItem->method('get')->willReturnCallback(
            static fn (string $attribute): mixed => match ($attribute) {
                'targetType' => $targetType,
                'targetId' => $targetId,
                default => null,
            }
        );
        $queueItem->method('getTargetType')->willReturnCallback(
            static function () use ($targetType): string {
                if (!is_string($targetType)) {
                    throw new \UnexpectedValueException();
                }

                return $targetType;
            }
        );
        $queueItem->method('getTargetId')->willReturnCallback(
            static function () use ($targetId): string {
                if (!is_string($targetId)) {
                    throw new \UnexpectedValueException();
                }

                return $targetId;
            }
        );

        return $queueItem;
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

        $entryPoint = new CampaignUrl(
            $entityManager,
            $logService ?? $this->createMock(LogService::class),
            $hasher,
            $hookManager ?? $this->createMock(HookManager::class),
            $this->createMock(Metadata::class),
            $actionRenderer ?? $this->createMock(ActionRenderer::class),
        );

        return $entryPoint;
    }

    public function testEmptyUrlRedirectActionStillSetsSecurityHeaders(): void
    {
        $entryPoint = $this->createEntryPoint(null, 'Redirect');
        $response = new ResponseWrapper(new Psr7Response());

        $entryPoint->run($this->createRequest('track-1', 'uid-1', 'valid-hash'), $response);

        $this->assertFalse($response->hasHeader('Location'));
        $this->assertSame('no-store', $response->getHeader('Cache-Control'));
        $this->assertSame('no-cache', $response->getHeader('Pragma'));
        $this->assertSame('no-referrer', $response->getHeader('Referrer-Policy'));
    }

    public function testStandaloneTrackingUrlWithoutCampaignIdRedirectsAndRunsAfterClickWithoutLogClicked(): void
    {
        $trackingUrl = $this->createTrackingUrl('https://example.com/standalone', 'Redirect', null);
        $campaign = $this->createCampaignEntity('camp-1', Campaign::TYPE_EMAIL);
        $massEmail = $this->createMassEmailMock('camp-1', $campaign);
        $queueItem = $this->createQueueItemMock('queue-1', 'Contact', 'contact-1', $massEmail);
        $contact = $this->createMock(CoreEntity::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with('Contact')->willReturn(true);
        $entityManager->method('getEntityById')->willReturnCallback(
            static fn (string $entityType, string $id): ?CoreEntity => match ([$entityType, $id]) {
                [CampaignTrackingUrl::ENTITY_TYPE, 'track-1'] => $trackingUrl,
                [EmailQueueItem::ENTITY_TYPE, 'queue-1'] => $queueItem,
                [Campaign::ENTITY_TYPE, 'camp-1'] => $campaign,
                ['Contact', 'contact-1'] => $contact,
                default => null,
            }
        );

        $hookManager = $this->createMock(HookManager::class);
        $hookManager->expects($this->once())
            ->method('process')
            ->with(CampaignTrackingUrl::ENTITY_TYPE, 'afterClick', $trackingUrl, [], [
                'targetId' => 'contact-1',
                'targetType' => 'Contact',
            ]);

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

        $response = new ResponseWrapper(new Psr7Response());
        $entryPoint->run(
            $this->createQueryRequest(['id' => 'track-1', 'queueItemId' => 'queue-1']),
            $response,
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('https://example.com/standalone', $response->getHeader('Location'));
        $this->assertSame('no-store', $response->getHeader('Cache-Control'));
        $this->assertSame('no-cache', $response->getHeader('Pragma'));
        $this->assertSame('no-referrer', $response->getHeader('Referrer-Policy'));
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
