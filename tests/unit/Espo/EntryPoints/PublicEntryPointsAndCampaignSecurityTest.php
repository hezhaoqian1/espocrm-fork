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

namespace tests\unit\Espo\EntryPoints;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Request;
use Espo\Core\Api\ResponseWrapper;
use Espo\Core\Authentication\ConfigDataProvider;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFoundSilent;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\HookManager;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Utils\Client\ActionRenderer;
use Espo\Core\Utils\ClientManager;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\Hasher;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\EmailAddress;
use Espo\Entities\User;
use Espo\EntryPoints\ConfirmOptIn;
use Espo\EntryPoints\LoginAs;
use Espo\EntryPoints\LogoImage;
use Espo\EntryPoints\OauthCallback;
use Espo\Modules\Crm\Entities\Campaign;
use Espo\Modules\Crm\Entities\CampaignLogRecord;
use Espo\Modules\Crm\Entities\EmailQueueItem;
use Espo\Modules\Crm\Entities\MassEmail;
use Espo\Modules\Crm\EntryPoints\CampaignTrackOpened;
use Espo\Modules\Crm\EntryPoints\Unsubscribe;
use Espo\Modules\Crm\Tools\Campaign\Api\PostGenerateMailMerge;
use Espo\Modules\Crm\Tools\Campaign\LogService;
use Espo\Modules\Crm\Tools\Campaign\MailMergeService;
use Espo\Modules\Crm\Tools\MassEmail\UnsubscribeService;
use Espo\Modules\Crm\Tools\MassEmail\Util as MassEmailUtil;
use Espo\ORM\EntityCollection;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use Espo\Tools\LeadCapture\CaptureService;
use Espo\Tools\LeadCapture\ConfirmResult;
use GuzzleHttp\Psr7\Response as Psr7Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use UnexpectedValueException;

class PublicEntryPointsAndCampaignSecurityTest extends TestCase
{
    // =========================================================================
    // CampaignTrackOpened
    // =========================================================================

    public function testCampaignTrackOpenedMissingQueueItemThrowsNotFoundSilent(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')
            ->with(EmailQueueItem::ENTITY_TYPE, 'missing-queue-item')
            ->willReturn(null);

        $entryPoint = new CampaignTrackOpened(
            $entityManager,
            $this->createMock(LogService::class),
            $this->createUserMock(true),
            $this->createOpenTrackingConfig(true),
        );

        $this->expectException(NotFoundSilent::class);

        $entryPoint->run(
            $this->createQueryRequest(['id' => 'missing-queue-item']),
            $this->createResponse(),
        );
    }

    public function testCampaignTrackOpenedValidRequestLogsOpenedAndWritesPsr7TransparentPng(): void
    {
        $campaign = $this->createCampaignEntity('camp-1', Campaign::TYPE_EMAIL);
        $massEmail = $this->createMassEmailMock('camp-1', $campaign);
        $queueItem = $this->createQueueItemMock('queue-1', 'Contact', 'contact-1', $massEmail);
        $target = $this->createSimpleEntity('Contact', 'contact-1');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with('Contact')->willReturn(true);
        $entityManager->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?CoreEntity => match ([$type, $id]) {
                [EmailQueueItem::ENTITY_TYPE, 'queue-1'] => $queueItem,
                ['Contact', 'contact-1'] => $target,
                default => null,
            }
        );

        $logService = $this->createMock(LogService::class);
        $logService->expects($this->once())
            ->method('logOpened')
            ->with('camp-1', $queueItem);

        $entryPoint = new CampaignTrackOpened(
            $entityManager,
            $logService,
            $this->createUserMock(true),
            $this->createOpenTrackingConfig(true),
        );

        $request = $this->createQueryRequest(['id' => 'queue-1']);
        $response = $this->createResponse();
        $stdout = $this->captureStdout(static function () use ($entryPoint, $request, $response): void {
            $entryPoint->run($request, $response);
        });

        $this->assertSame('', $stdout, 'CampaignTrackOpened must not emit raw PNG bytes to stdout.');
        $this->assertValidTransparentPixelResponse($response);
    }

    public function testCampaignTrackOpenedSkipsLogOpenedWhenConfigDisabledAndStillReturnsPixel(): void
    {
        $campaign = $this->createCampaignEntity('camp-1', Campaign::TYPE_EMAIL);
        $massEmail = $this->createMassEmailMock('camp-1', $campaign);
        $queueItem = $this->createQueueItemMock('queue-1', 'Contact', 'contact-1', $massEmail);
        $target = $this->createSimpleEntity('Contact', 'contact-1');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with('Contact')->willReturn(true);
        $entityManager->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?CoreEntity => match ([$type, $id]) {
                [EmailQueueItem::ENTITY_TYPE, 'queue-1'] => $queueItem,
                ['Contact', 'contact-1'] => $target,
                default => null,
            }
        );

        $logService = $this->createMock(LogService::class);
        $logService->expects($this->never())->method('logOpened');

        $entryPoint = new CampaignTrackOpened(
            $entityManager,
            $logService,
            $this->createUserMock(true),
            $this->createOpenTrackingConfig(false),
        );

        $request = $this->createQueryRequest(['id' => 'queue-1']);
        $response = $this->createResponse();
        $stdout = $this->captureStdout(static function () use ($entryPoint, $request, $response): void {
            $entryPoint->run($request, $response);
        });

        $this->assertSame('', $stdout);
        $this->assertValidTransparentPixelResponse($response);
    }

    public function testCampaignTrackOpenedSkipsLogOpenedForInformationalCampaignAndStillReturnsPixel(): void
    {
        $campaign = $this->createCampaignEntity('camp-info', Campaign::TYPE_INFORMATIONAL_EMAIL);
        $massEmail = $this->createMassEmailMock('camp-info', $campaign);
        $queueItem = $this->createQueueItemMock('queue-1', 'Contact', 'contact-1', $massEmail);
        $target = $this->createSimpleEntity('Contact', 'contact-1');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with('Contact')->willReturn(true);
        $entityManager->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?CoreEntity => match ([$type, $id]) {
                [EmailQueueItem::ENTITY_TYPE, 'queue-1'] => $queueItem,
                ['Contact', 'contact-1'] => $target,
                default => null,
            }
        );

        $logService = $this->createMock(LogService::class);
        $logService->expects($this->never())->method('logOpened');

        $entryPoint = new CampaignTrackOpened(
            $entityManager,
            $logService,
            $this->createUserMock(true),
            $this->createOpenTrackingConfig(true),
        );

        $request = $this->createQueryRequest(['id' => 'queue-1']);
        $response = $this->createResponse();
        $stdout = $this->captureStdout(static function () use ($entryPoint, $request, $response): void {
            $entryPoint->run($request, $response);
        });

        $this->assertSame('', $stdout);
        $this->assertValidTransparentPixelResponse($response);
    }

    public function testCampaignTrackOpenedSkipsLogOpenedForNonSystemUserAndStillReturnsPixel(): void
    {
        $campaign = $this->createCampaignEntity('camp-1', Campaign::TYPE_EMAIL);
        $massEmail = $this->createMassEmailMock('camp-1', $campaign);
        $queueItem = $this->createQueueItemMock('queue-1', 'Contact', 'contact-1', $massEmail);
        $target = $this->createSimpleEntity('Contact', 'contact-1');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with('Contact')->willReturn(true);
        $entityManager->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?CoreEntity => match ([$type, $id]) {
                [EmailQueueItem::ENTITY_TYPE, 'queue-1'] => $queueItem,
                ['Contact', 'contact-1'] => $target,
                default => null,
            }
        );

        $logService = $this->createMock(LogService::class);
        $logService->expects($this->never())->method('logOpened');

        $entryPoint = new CampaignTrackOpened(
            $entityManager,
            $logService,
            $this->createUserMock(false),
            $this->createOpenTrackingConfig(true),
        );

        $request = $this->createQueryRequest(['id' => 'queue-1']);
        $response = $this->createResponse();
        $stdout = $this->captureStdout(static function () use ($entryPoint, $request, $response): void {
            $entryPoint->run($request, $response);
        });

        $this->assertSame('', $stdout);
        $this->assertValidTransparentPixelResponse($response);
    }

    /**
     * @return array<string, array{0: ?string, 1: ?string, 2: bool}>
     */
    public static function malformedQueueItemTargetProvider(): array
    {
        return [
            'null targetType' => [null, 'contact-1', false],
            'empty targetType' => ['', 'contact-1', false],
            'null targetId' => ['Contact', null, true],
            'empty targetId' => ['Contact', '', true],
            'unknown targetType repository' => ['NonExistentEntity', 'contact-1', false],
        ];
    }

    #[DataProvider('malformedQueueItemTargetProvider')]
    public function testCampaignTrackOpenedHandlesMalformedQueueItemTargetWithout500(
        ?string $targetType,
        ?string $targetId,
        bool $hasRepository,
    ): void {
        $campaign = $this->createCampaignEntity('camp-1', Campaign::TYPE_EMAIL);
        $massEmail = $this->createMassEmailMock('camp-1', $campaign);
        $queueItem = $this->createQueueItemMock('queue-1', $targetType, $targetId, $massEmail);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->willReturn($hasRepository);
        $entityManager->method('getEntityById')->willReturnCallback(
            static function (string $type, string $id) use ($queueItem): CoreEntity {
                if ($type === EmailQueueItem::ENTITY_TYPE && $id === 'queue-1') {
                    return $queueItem;
                }

                throw new RuntimeException("ORM: Repository '$type' does not exist.");
            }
        );

        $logService = $this->createMock(LogService::class);
        $logService->expects($this->never())->method('logOpened');

        $entryPoint = new CampaignTrackOpened(
            $entityManager,
            $logService,
            $this->createUserMock(true),
            $this->createOpenTrackingConfig(true),
        );

        $request = $this->createQueryRequest(['id' => 'queue-1']);
        $response = $this->createResponse();
        $stdout = $this->captureStdout(static function () use ($entryPoint, $request, $response): void {
            $entryPoint->run($request, $response);
        });

        $this->assertSame('', $stdout);
        $this->assertValidTransparentPixelResponse($response);
    }

    // =========================================================================
    // OauthCallback
    // =========================================================================

    public function testOauthCallbackSetsSecurityHeadersWithoutCspSandbox(): void
    {
        $entryPoint = new OauthCallback();
        $response = $this->createResponse();

        $entryPoint->run($this->createQueryRequest([]), $response);

        $this->assertSame('text/plain; charset=UTF-8', $response->getHeader('Content-Type'));
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertSame('no-store', $response->getHeader('Cache-Control'));
        $this->assertSame('no-cache', $response->getHeader('Pragma'));
        $this->assertSame('no-referrer', $response->getHeader('Referrer-Policy'));
        $this->assertSame('DENY', $response->getHeader('X-Frame-Options'));

        $csp = $response->getHeader('Content-Security-Policy');
        $this->assertSame("default-src 'none'; frame-ancestors 'none'", $csp);
        $this->assertStringNotContainsString(
            'sandbox',
            (string) $csp,
            'CSP must not include sandbox so same-origin popup.location.href remains readable in OIDC/OAuth2.'
        );
        $this->assertStringContainsString('Site URL', (string) $response->getBody());
    }

    public function testOauthCallbackCallsWriteBodyDirectlyOnNonFluentResponseMock(): void
    {
        $entryPoint = new OauthCallback();

        // Mirrors tests/integration/Espo/Core/EntryPoint/EntryPointTest::testNoAuth() where
        // setHeader() is not stubbed to return $this.
        $response = $this->createMock(ResponseWrapper::class);
        $response
            ->expects($this->once())
            ->method('writeBody')
            ->with($this->stringContains('Site URL'));

        $entryPoint->run($this->createQueryRequest([]), $response);
    }

    // =========================================================================
    // LoginAs
    // =========================================================================

    public function testLoginAsRejectsWhenAnotherUserIsDisabled(): void
    {
        $actionRenderer = $this->createMock(ActionRenderer::class);
        $actionRenderer->expects($this->never())->method('write');

        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('isAnotherUserDisabled')->willReturn(true);

        $entryPoint = new LoginAs($actionRenderer, $configDataProvider);

        $this->expectException(Forbidden::class);

        $entryPoint->run(
            $this->createQueryRequest(['anotherUser' => 'bob', 'username' => 'admin']),
            $this->createResponse(),
        );
    }

    /**
     * @return array<string, array{0: string, 1: ?string}>
     */
    public static function invalidLoginAsParamsProvider(): array
    {
        return [
            'invalid UTF-8 in anotherUser' => ["\xC3\x28", null],
            'invalid UTF-8 bytes in anotherUser' => ["\xFF\xFE", 'admin'],
            'CRLF in anotherUser' => ["bob\r\n", null],
            'null byte in anotherUser' => ["bob\x00", null],
            'DEL char in anotherUser' => ["bob\x7F", null],
            'tab char in anotherUser' => ["bob\tuser", null],
            'overlong anotherUser (256 bytes)' => [str_repeat('a', 256), null],
            'invalid UTF-8 in username' => ['bob', "\xC3\x28"],
            'CRLF in username' => ['bob', "admin\r\n"],
            'null byte in username' => ['bob', "admin\x00"],
            'overlong username (256 bytes)' => ['bob', str_repeat('u', 256)],
        ];
    }

    #[DataProvider('invalidLoginAsParamsProvider')]
    public function testLoginAsRejectsMalformedParamsWithBadRequestInsteadOf500(
        string $anotherUser,
        ?string $username,
    ): void {
        // Use a real ActionRenderer backed by a mocked ClientManager so invalid UTF-8
        // triggers JsonException (500) before the fix and BadRequest (400) after the fix.
        $clientManager = $this->createMock(ClientManager::class);
        $clientManager->expects($this->never())->method('render');
        $clientManager->expects($this->never())->method('writeHeaders');

        $actionRenderer = new ActionRenderer($clientManager);

        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('isAnotherUserDisabled')->willReturn(false);

        $entryPoint = new LoginAs($actionRenderer, $configDataProvider);

        $this->expectException(BadRequest::class);

        $entryPoint->run(
            $this->createQueryRequest(['anotherUser' => $anotherUser, 'username' => $username]),
            $this->createResponse(),
        );
    }

    public function testLoginAsValidRequestRendersAndSetsNoCacheAndReferrerHeaders(): void
    {
        $actionRenderer = $this->createMock(ActionRenderer::class);
        $actionRenderer->expects($this->once())->method('write');

        $configDataProvider = $this->createMock(ConfigDataProvider::class);
        $configDataProvider->method('isAnotherUserDisabled')->willReturn(false);

        $entryPoint = new LoginAs($actionRenderer, $configDataProvider);
        $response = $this->createResponse();

        $entryPoint->run(
            $this->createQueryRequest([
                'anotherUser' => str_repeat('a', 255),
                'username' => 'müller',
            ]),
            $response,
        );

        $this->assertSame('no-store', $response->getHeader('Cache-Control'));
        $this->assertSame('no-cache', $response->getHeader('Pragma'));
        $this->assertSame('no-referrer', $response->getHeader('Referrer-Policy'));
    }

    // =========================================================================
    // ConfirmOptIn
    // =========================================================================

    /**
     * @return array<string, array{0: string}>
     */
    public static function confirmOptInStatusProvider(): array
    {
        return [
            'success status' => [ConfirmResult::STATUS_SUCCESS],
            'expired status' => [ConfirmResult::STATUS_EXPIRED],
        ];
    }

    #[DataProvider('confirmOptInStatusProvider')]
    public function testConfirmOptInSetsNoCacheAndReferrerHeaders(string $status): void
    {
        $service = $this->createMock(CaptureService::class);
        $service->expects($this->once())
            ->method('confirmOptIn')
            ->with('token-123')
            ->willReturn(new ConfirmResult($status, 'Done', 'lc-1', 'Web Form'));

        $actionRenderer = $this->createMock(ActionRenderer::class);
        $actionRenderer->expects($this->once())->method('write');

        $entryPoint = new ConfirmOptIn($service, $actionRenderer);
        $response = $this->createResponse();

        $entryPoint->run($this->createQueryRequest(['id' => 'token-123']), $response);

        $this->assertSame('no-store', $response->getHeader('Cache-Control'));
        $this->assertSame('no-cache', $response->getHeader('Pragma'));
        $this->assertSame('no-referrer', $response->getHeader('Referrer-Policy'));
    }

    // =========================================================================
    // LogoImage
    // =========================================================================

    public function testLogoImageInvalidSizeThrowsBadRequestBeforeRepositoryLookup(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn('logo-att-1');

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (mixed $key): mixed => $key === ['app', 'image', 'sizes'] ?
                ['small' => [128, 128], 'medium' => [256, 256]] :
                null
        );

        $entryPoint = new LogoImage(
            $this->createMock(FileStorageManager::class),
            $this->createMock(FileManager::class),
            $this->createMock(Acl::class),
            $entityManager,
            $config,
            $metadata,
        );

        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage('Bad size.');

        $entryPoint->run(
            $this->createQueryRequest(['id' => 'logo-att-1', 'size' => 'invalid-size']),
            $this->createResponse(),
        );
    }

    public function testLogoImageUnconfiguredCompanyLogoThrowsNotFoundSilent(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(null);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn([]);

        $entryPoint = new LogoImage(
            $this->createMock(FileStorageManager::class),
            $this->createMock(FileManager::class),
            $this->createMock(Acl::class),
            $this->createMock(EntityManager::class),
            $config,
            $metadata,
        );

        $this->expectException(NotFoundSilent::class);

        $entryPoint->run($this->createQueryRequest([]), $this->createResponse());
    }

    public function testLogoImageValidConfiguredSizeProceedsToShow(): void
    {
        $repository = $this->createMock(RDBRepository::class);
        $repository->expects($this->once())
            ->method('getById')
            ->with('logo-att-1')
            ->willReturn(null);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(Attachment::class)
            ->willReturn($repository);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (mixed $key): mixed => $key === ['app', 'image', 'sizes'] ?
                ['small' => [128, 128]] :
                null
        );

        $entryPoint = new LogoImage(
            $this->createMock(FileStorageManager::class),
            $this->createMock(FileManager::class),
            $this->createMock(Acl::class),
            $entityManager,
            $this->createMock(Config::class),
            $metadata,
        );

        $this->expectException(NotFoundSilent::class);

        $entryPoint->run(
            $this->createQueryRequest(['id' => 'logo-att-1', 'size' => 'small']),
            $this->createResponse(),
        );
    }

    // =========================================================================
    // Unsubscribe EntryPoint
    // =========================================================================

    public function testUnsubscribeEntryPointSetsNoCacheAndReferrerHeadersForQueueItem(): void
    {
        $unsubscribeService = $this->createMock(UnsubscribeService::class);
        $unsubscribeService->expects($this->once())
            ->method('isSubscribed')
            ->with('queue-1')
            ->willReturn(true);

        $actionRenderer = $this->createMock(ActionRenderer::class);
        $actionRenderer->expects($this->once())->method('write');

        $entryPoint = new Unsubscribe(
            $this->createMock(Metadata::class),
            $actionRenderer,
            $unsubscribeService,
        );
        $response = $this->createResponse();

        $entryPoint->run($this->createQueryRequest(['id' => 'queue-1']), $response);

        $this->assertSame('no-store', $response->getHeader('Cache-Control'));
        $this->assertSame('no-cache', $response->getHeader('Pragma'));
        $this->assertSame('no-referrer', $response->getHeader('Referrer-Policy'));
    }

    public function testUnsubscribeEntryPointSetsNoCacheAndReferrerHeadersForHashPath(): void
    {
        $unsubscribeService = $this->createMock(UnsubscribeService::class);
        $unsubscribeService->expects($this->once())
            ->method('isSubscribedWithHash')
            ->with('alice@example.com', 'valid-hash')
            ->willReturn(false);

        $actionRenderer = $this->createMock(ActionRenderer::class);
        $actionRenderer->expects($this->once())->method('write');

        $entryPoint = new Unsubscribe(
            $this->createMock(Metadata::class),
            $actionRenderer,
            $unsubscribeService,
        );
        $response = $this->createResponse();

        $entryPoint->run(
            $this->createQueryRequest(['emailAddress' => 'alice@example.com', 'hash' => 'valid-hash']),
            $response,
        );

        $this->assertSame('no-store', $response->getHeader('Cache-Control'));
        $this->assertSame('no-cache', $response->getHeader('Pragma'));
        $this->assertSame('no-referrer', $response->getHeader('Referrer-Policy'));
    }

    // =========================================================================
    // UnsubscribeService
    // =========================================================================

    #[DataProvider('malformedQueueItemTargetProvider')]
    public function testUnsubscribeServiceGuardsMalformedTargetAndThrowsNotFoundSilent(
        ?string $targetType,
        ?string $targetId,
        bool $hasRepository,
    ): void {
        $campaign = $this->createCampaignEntity('camp-1', Campaign::TYPE_EMAIL);
        $massEmail = $this->createMassEmailMock('camp-1', $campaign);
        $queueItem = $this->createQueueItemMock('queue-1', $targetType, $targetId, $massEmail);

        $queueRepo = $this->createMock(RDBRepository::class);
        $queueRepo->method('getById')->with('queue-1')->willReturn($queueItem);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(EmailQueueItem::class)
            ->willReturn($queueRepo);
        $entityManager->method('hasRepository')->willReturn($hasRepository);
        $entityManager->expects($this->never())->method('getEntityById');

        $service = new UnsubscribeService(
            $entityManager,
            $this->createMock(HookManager::class),
            $this->createMock(LogService::class),
            $this->createMock(MassEmailUtil::class),
            $this->createMock(Hasher::class),
        );

        foreach (['unsubscribe', 'subscribeAgain', 'isSubscribed'] as $method) {
            $thrown = null;

            try {
                $service->$method('queue-1');
            } catch (\Throwable $e) {
                $thrown = $e;
            }

            $this->assertInstanceOf(
                NotFoundSilent::class,
                $thrown,
                "UnsubscribeService::{$method}() must throw NotFoundSilent for malformed queue item target."
            );
        }
    }

    public function testUnsubscribeServiceTurnsUnsupportedTargetEntityTypeIntoNotFoundSilentWithoutMutatingEmailAddress(): void
    {
        $campaign = $this->createCampaignEntity('camp-1', Campaign::TYPE_EMAIL);
        $massEmail = $this->createMassEmailMock('camp-1', $campaign, optOutEntirely: true);
        $queueItem = $this->createQueueItemMock('queue-1', 'Case', 'case-1', $massEmail);

        $target = new CoreEntity('Case', [
            'attributes' => [
                'id' => ['type' => 'id'],
                'emailAddress' => ['type' => 'varchar'],
            ],
        ]);
        $target->set('id', 'case-1');
        $target->set('emailAddress', 'victim@example.com');
        $target->setAsNotNew();

        $queueRepo = $this->createMock(RDBRepository::class);
        $queueRepo->method('getById')->with('queue-1')->willReturn($queueItem);

        $emailAddressRepo = $this->createMock(EmailAddressRepository::class);
        $emailAddressRepo->expects($this->never())->method('getByAddress');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(EmailQueueItem::class)
            ->willReturn($queueRepo);
        $entityManager->method('getRepository')
            ->with(EmailAddress::ENTITY_TYPE)
            ->willReturn($emailAddressRepo);
        $entityManager->method('hasRepository')->with('Case')->willReturn(true);
        $entityManager->method('getEntityById')->with('Case', 'case-1')->willReturn($target);
        $entityManager->expects($this->never())->method('saveEntity');

        $util = $this->createMock(MassEmailUtil::class);
        $util->method('getLinkByEntityType')
            ->with('Case')
            ->willThrowException(new RuntimeException('No link for Case.'));

        $service = new UnsubscribeService(
            $entityManager,
            $this->createMock(HookManager::class),
            $this->createMock(LogService::class),
            $util,
            $this->createMock(Hasher::class),
        );

        foreach (['unsubscribe', 'subscribeAgain', 'isSubscribed'] as $method) {
            $thrown = null;

            try {
                $service->$method('queue-1');
            } catch (\Throwable $e) {
                $thrown = $e;
            }

            $this->assertInstanceOf(
                NotFoundSilent::class,
                $thrown,
                "UnsubscribeService::{$method}() must convert RuntimeException from getLinkByEntityType() to NotFoundSilent even when optOutEntirely=true."
            );
        }

        // Also test isSubscribed() when optOutEntirely is false so it reaches getLinkByEntityType().
        $massEmailNonEntire = $this->createMassEmailMock('camp-1', $campaign, optOutEntirely: false);
        $queueItemNonEntire = $this->createQueueItemMock('queue-2', 'Case', 'case-1', $massEmailNonEntire);
        $queueRepo2 = $this->createMock(RDBRepository::class);
        $queueRepo2->method('getById')->with('queue-2')->willReturn($queueItemNonEntire);

        $entityManager2 = $this->createMock(EntityManager::class);
        $entityManager2->method('getRDBRepositoryByClass')
            ->with(EmailQueueItem::class)
            ->willReturn($queueRepo2);
        $entityManager2->method('hasRepository')->with('Case')->willReturn(true);
        $entityManager2->method('getEntityById')->with('Case', 'case-1')->willReturn($target);

        $service2 = new UnsubscribeService(
            $entityManager2,
            $this->createMock(HookManager::class),
            $this->createMock(LogService::class),
            $util,
            $this->createMock(Hasher::class),
        );

        $this->expectException(NotFoundSilent::class);
        $service2->isSubscribed('queue-2');
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function isTestFlagProvider(): array
    {
        return [
            'test queue item' => [true],
            'production queue item' => [false],
        ];
    }

    #[DataProvider('isTestFlagProvider')]
    public function testSubscribeAgainFiltersCampaignLogRecordByIsTest(bool $isTest): void
    {
        $campaign = $this->createCampaignEntity('camp-1', Campaign::TYPE_EMAIL);
        $massEmail = $this->createMassEmailMock('camp-1', $campaign, optOutEntirely: false);
        $queueItem = $this->createQueueItemMock('queue-1', 'Contact', 'contact-1', $massEmail, isTest: $isTest);
        $target = $this->createSimpleEntity('Contact', 'contact-1');

        $queueRepo = $this->createMock(RDBRepository::class);
        $queueRepo->method('getById')->with('queue-1')->willReturn($queueItem);

        $massEmailRelation = $this->createMock(RDBRelation::class);
        $massEmailRelation->method('find')->willReturn(new EntityCollection([], 'TargetList'));

        $massEmailRepo = $this->createMock(RDBRepository::class);
        $massEmailRepo->method('getRelation')
            ->with($massEmail, 'targetLists')
            ->willReturn($massEmailRelation);

        $logRecord = $this->createSimpleEntity(CampaignLogRecord::ENTITY_TYPE, 'log-1');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->once())
            ->method('order')
            ->willReturnSelf();
        $selectBuilder->expects($this->once())
            ->method('findOne')
            ->willReturn($logRecord);

        $capturedWhere = null;
        $logRepo = $this->createMock(RDBRepository::class);
        $logRepo->expects($this->once())
            ->method('where')
            ->willReturnCallback(
                static function (mixed $where) use (&$capturedWhere, $selectBuilder): RDBSelectBuilder {
                    $capturedWhere = $where;

                    return $selectBuilder;
                }
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(EmailQueueItem::class)
            ->willReturn($queueRepo);
        $entityManager->method('hasRepository')->with('Contact')->willReturn(true);
        $entityManager->method('getEntityById')->with('Contact', 'contact-1')->willReturn($target);
        $entityManager->method('getRDBRepository')->willReturnCallback(
            static fn (string $type): RDBRepository => match ($type) {
                MassEmail::ENTITY_TYPE => $massEmailRepo,
                CampaignLogRecord::ENTITY_TYPE => $logRepo,
                default => throw new RuntimeException("Unexpected repo $type"),
            }
        );
        $entityManager->expects($this->once())
            ->method('removeEntity')
            ->with($logRecord);

        $util = $this->createMock(MassEmailUtil::class);
        $util->method('getLinkByEntityType')->with('Contact')->willReturn('contacts');

        $service = new UnsubscribeService(
            $entityManager,
            $this->createMock(HookManager::class),
            $this->createMock(LogService::class),
            $util,
            $this->createMock(Hasher::class),
        );

        $service->subscribeAgain('queue-1');

        $this->assertSame([
            'queueItemId' => 'queue-1',
            'action' => CampaignLogRecord::ACTION_OPTED_OUT,
            'isTest' => $isTest,
        ], $capturedWhere);
    }

    // =========================================================================
    // PostGenerateMailMerge
    // =========================================================================

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidMailMergeLinkProvider(): array
    {
        return [
            'boolean true' => [true],
            'boolean false' => [false],
            'integer' => [123],
            'float' => [1.5],
            'array' => [['contacts']],
            'object' => [(object) ['name' => 'contacts']],
            'null' => [null],
            'empty string' => [''],
        ];
    }

    #[DataProvider('invalidMailMergeLinkProvider')]
    public function testPostGenerateMailMergeRejectsNonStringOrEmptyLinkWithBadRequest(mixed $link): void
    {
        $service = $this->createMock(MailMergeService::class);
        $service->expects($this->never())->method('generate');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')
            ->with(Campaign::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $body = new stdClass();
        $body->link = $link;

        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->with('id')->willReturn('camp-1');
        $request->method('getParsedBody')->willReturn($body);

        $action = new PostGenerateMailMerge($service, $acl);

        $this->expectException(BadRequest::class);

        $action->process($request);
    }

    public function testPostGenerateMailMergeAcceptsValidStringLink(): void
    {
        $service = $this->createMock(MailMergeService::class);
        $service->expects($this->once())
            ->method('generate')
            ->with('camp-1', 'contacts')
            ->willReturn('att-99');

        $acl = $this->createMock(Acl::class);
        $acl->expects($this->once())
            ->method('checkScope')
            ->with(Campaign::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);

        $body = new stdClass();
        $body->link = 'contacts';

        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->with('id')->willReturn('camp-1');
        $request->method('getParsedBody')->willReturn($body);

        $action = new PostGenerateMailMerge($service, $acl);
        $response = $action->process($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('{"id":"att-99"}', (string) $response->getBody());
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function assertValidTransparentPixelResponse(ResponseWrapper $response): void
    {
        $body = (string) $response->getBody();

        $this->assertNotSame('', $body, 'Response body must contain 1x1 PNG bytes.');
        $this->assertTrue(str_starts_with($body, "\x89PNG\r\n\x1a\n"), 'Response body must start with PNG magic bytes.');

        $imageInfo = getimagesizefromstring($body);
        $this->assertIsArray($imageInfo);
        $this->assertSame(1, $imageInfo[0]);
        $this->assertSame(1, $imageInfo[1]);
        $this->assertSame('image/png', $imageInfo['mime']);

        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertSame((string) strlen($body), $response->getHeader('Content-Length'));
        $this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
        $this->assertSame('no-store, no-cache, must-revalidate', $response->getHeader('Cache-Control'));
        $this->assertSame('no-cache', $response->getHeader('Pragma'));
    }

    private function captureStdout(callable $callback): string
    {
        ob_start();

        try {
            $callback();

            return ob_get_contents() ?: '';
        } finally {
            ob_end_clean();
        }
    }

    private function createResponse(): ResponseWrapper
    {
        return new ResponseWrapper(new Psr7Response());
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

    private function createUserMock(bool $isSystem): User
    {
        $user = $this->createMock(User::class);
        $user->method('isSystem')->willReturn($isSystem);

        return $user;
    }

    private function createOpenTrackingConfig(bool $enabled): Config
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => $key === 'massEmailOpenTracking' ? $enabled : null
        );

        return $config;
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

    private function createSimpleEntity(string $entityType, string $id): CoreEntity
    {
        $entity = new CoreEntity($entityType, ['attributes' => ['id' => ['type' => 'id']]]);
        $entity->set('id', $id);
        $entity->setAsNotNew();

        return $entity;
    }

    private function createMassEmailMock(
        ?string $campaignId,
        ?Campaign $campaign,
        bool $optOutEntirely = false,
    ): MassEmail {
        $massEmail = $this->createMock(MassEmail::class);
        $massEmail->method('getCampaignId')->willReturn($campaignId);
        $massEmail->method('getCampaign')->willReturn($campaign);
        $massEmail->method('optOutEntirely')->willReturn($optOutEntirely);

        return $massEmail;
    }

    private function createQueueItemMock(
        string $id,
        ?string $targetType,
        ?string $targetId,
        ?MassEmail $massEmail,
        bool $isTest = false,
    ): EmailQueueItem {
        $queueItem = $this->createMock(EmailQueueItem::class);
        $queueItem->method('getId')->willReturn($id);
        $queueItem->method('getMassEmail')->willReturn($massEmail);
        $queueItem->method('isTest')->willReturn($isTest);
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
                    throw new UnexpectedValueException();
                }

                return $targetType;
            }
        );
        $queueItem->method('getTargetId')->willReturnCallback(
            static function () use ($targetId): string {
                if (!is_string($targetId)) {
                    throw new UnexpectedValueException();
                }

                return $targetId;
            }
        );

        return $queueItem;
    }
}
