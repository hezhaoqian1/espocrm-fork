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

namespace tests\unit\Espo\Tools\UserSecurity;

use Closure;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\ApplicationState;
use Espo\Core\Authentication\Logins\Espo as EspoLogin;
use Espo\Core\Authentication\Util\MethodProvider as AuthenticationMethodProvider;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\ForbiddenSilent;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\DateTime;
use Espo\Core\Field\EmailAddress;
use Espo\Core\Field\EmailAddressGroup;
use Espo\Core\Field\LinkMultiple;
use Espo\Core\Field\LinkMultipleItem;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\Job\JobScheduler;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Exceptions\SendingError;
use Espo\Core\Mail\Sender as MailSender;
use Espo\Core\Name\Field;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\EntityProvider;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\Client\ActionRenderer;
use Espo\Core\Utils\Client\ActionRenderer\Params as ActionRendererParams;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\PasswordHash;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\Email;
use Espo\Entities\PasswordChangeRequest;
use Espo\Entities\Portal;
use Espo\Entities\User;
use Espo\EntryPoints\ChangePassword;
use Espo\ORM\EntityCollection;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Repositories\Portal as PortalRepository;
use Espo\Tools\UserSecurity\Api\PostApiKeyGenerate;
use Espo\Tools\UserSecurity\Api\PostChangePasswordByRequest;
use Espo\Tools\UserSecurity\Api\PostPasswordChangeRequest;
use Espo\Tools\UserSecurity\Api\PostPasswordGenerate;
use Espo\Tools\UserSecurity\Api\PostPasswordRecovery;
use Espo\Tools\UserSecurity\Api\PostRevokeAllAuthenticationTokens;
use Espo\Tools\UserSecurity\ApiService;
use Espo\Tools\UserSecurity\Password\Checker;
use Espo\Tools\UserSecurity\Password\ConfigProvider;
use Espo\Tools\UserSecurity\Password\Generator;
use Espo\Tools\UserSecurity\Password\Recovery\UrlValidator;
use Espo\Tools\UserSecurity\Password\Recovery\UrlValidatorUtil;
use Espo\Tools\UserSecurity\Password\RecoveryService;
use Espo\Tools\UserSecurity\Password\Sender as PasswordSender;
use Espo\Tools\UserSecurity\Password\Service as PasswordService;
use Espo\Tools\UserSecurity\RevokeAuthenticationTokensService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;
use Throwable;

class UserSecuritySecurityTest extends TestCase
{
    public function testUrlValidatorUtilRejectsEmptyUrlOrSiteUrl(): void
    {
        $this->assertFalse(UrlValidatorUtil::validate('file:///etc/passwd', ''));
        $this->assertFalse(UrlValidatorUtil::validate('https://evil.com', ''));
        $this->assertFalse(UrlValidatorUtil::validate('', 'https://my-site.com'));
        $this->assertFalse(UrlValidatorUtil::validate('', ''));
    }

    public function testUrlValidatorUtilRejectsSubpathPrefixConfusionAndTraversal(): void
    {
        $this->assertFalse(
            UrlValidatorUtil::validate('https://crm.example.com/crm-evil/phish', 'https://crm.example.com/crm')
        );
        $this->assertFalse(
            UrlValidatorUtil::validate('https://crm.example.com/crm/../evil', 'https://crm.example.com/crm')
        );
        $this->assertFalse(
            UrlValidatorUtil::validate('https://crm.example.com/crm/%2e%2e/evil', 'https://crm.example.com/crm')
        );
        $this->assertFalse(
            UrlValidatorUtil::validate('https://crm.example.com/other', 'https://crm.example.com/crm')
        );
    }

    public function testUrlValidatorUtilRejectsPercentEncodedBackslashAndTraversal(): void
    {
        $this->assertFalse(
            UrlValidatorUtil::validate('https://crm.example.com/crm/%2e%2e%5cevil', 'https://crm.example.com/crm')
        );
        $this->assertFalse(
            UrlValidatorUtil::validate('https://crm.example.com/crm/..%5cevil', 'https://crm.example.com/crm')
        );
        $this->assertFalse(
            UrlValidatorUtil::validate('https://crm.example.com/crm/%2e%2e%5Cevil', 'https://crm.example.com/crm')
        );
        $this->assertFalse(
            UrlValidatorUtil::validate('https://crm.example.com/crm/foo%5cbar', 'https://crm.example.com/crm')
        );
    }

    public function testUrlValidatorUtilRejectsPortMismatch(): void
    {
        $this->assertFalse(UrlValidatorUtil::validate('https://my-site.com:9999', 'https://my-site.com'));
        $this->assertFalse(UrlValidatorUtil::validate('https://my-site.com:9999/test', 'https://my-site.com'));
        $this->assertFalse(UrlValidatorUtil::validate('https://my-site.com:80', 'https://my-site.com'));
        $this->assertFalse(UrlValidatorUtil::validate('http://my-site.com:443', 'http://my-site.com'));
        $this->assertFalse(UrlValidatorUtil::validate('http://my-site.com:8080', 'http://my-site.com'));
        $this->assertFalse(UrlValidatorUtil::validate('http://my-site.com', 'http://my-site.com:8080'));
    }

    public function testUrlValidatorUtilRejectsNonHttpSchemesUserinfoBackslashAndControlChars(): void
    {
        $this->assertFalse(
            UrlValidatorUtil::validate('javascript://my-site.com/%0aalert(1)', 'javascript://my-site.com')
        );
        $this->assertFalse(UrlValidatorUtil::validate('ftp://my-site.com/test', 'ftp://my-site.com'));
        $this->assertFalse(UrlValidatorUtil::validate('http://my-site.com', 'https://my-site.com'));
        $this->assertFalse(
            UrlValidatorUtil::validate('https://user:pass@my-site.com/a', 'https://user:pass@my-site.com')
        );
        $this->assertFalse(UrlValidatorUtil::validate('https://user@my-site.com', 'https://my-site.com'));
        $this->assertFalse(UrlValidatorUtil::validate('https://@my-site.com', 'https://my-site.com'));
        $this->assertFalse(UrlValidatorUtil::validate('https://my-site.com/a\\b', 'https://my-site.com'));
        $this->assertFalse(UrlValidatorUtil::validate('https://my-site.com\\@evil.com', 'https://my-site.com'));
        $this->assertFalse(UrlValidatorUtil::validate("https://my-site.com/\r\nSet-Cookie: a=1", 'https://my-site.com'));
        $this->assertFalse(UrlValidatorUtil::validate("https://my-site.com/\x00", 'https://my-site.com'));
        $this->assertFalse(UrlValidatorUtil::validate(' https://my-site.com', 'https://my-site.com'));
    }

    public function testUrlValidatorUtilAcceptsLegitimateUrls(): void
    {
        $this->assertTrue(UrlValidatorUtil::validate('https://my-site.com', 'https://my-site.com'));
        $this->assertTrue(UrlValidatorUtil::validate('https://my-site.com/', 'https://my-site.com'));
        $this->assertTrue(UrlValidatorUtil::validate('https://my-site.com#Test', 'https://my-site.com'));
        $this->assertTrue(UrlValidatorUtil::validate('https://my-site.com/#Test', 'https://my-site.com'));
        $this->assertTrue(UrlValidatorUtil::validate('https://my-site.com/portal', 'https://my-site.com'));
        $this->assertTrue(UrlValidatorUtil::validate('https://my-site.com:443/portal', 'https://my-site.com'));
        $this->assertTrue(UrlValidatorUtil::validate('http://my-site.com:80/portal', 'http://my-site.com'));
        $this->assertTrue(UrlValidatorUtil::validate('HTTPS://MY-SITE.COM/portal', 'https://my-site.com'));
        $this->assertTrue(UrlValidatorUtil::validate('https://crm.example.com/crm', 'https://crm.example.com/crm'));
        $this->assertTrue(UrlValidatorUtil::validate('https://crm.example.com/crm/', 'https://crm.example.com/crm'));
        $this->assertTrue(
            UrlValidatorUtil::validate('https://crm.example.com/crm/portal/1', 'https://crm.example.com/crm')
        );
    }

    public function testUrlValidatorFiltersInactivePortalsAndSkipsEmptySiteUrl(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->with('siteUrl')->willReturn('');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection());

        $portalRepo = $this->createMock(RDBRepository::class);
        $portalRepo->expects($this->once())
            ->method('where')
            ->with(['isActive' => true])
            ->willReturn($selectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(Portal::class)
            ->willReturn($portalRepo);

        $validator = new UrlValidator($config, $entityManager);

        $this->expectException(Forbidden::class);
        $validator->validate('file:///etc/passwd');
    }

    public function testUrlValidatorAcceptsMatchingActivePortalAndSkipsPortalWithNullUrl(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->with('siteUrl')->willReturn('https://crm.example.com');

        $nullUrlPortal = $this->createMock(Portal::class);
        $nullUrlPortal->method('getUrl')->willReturn(null);

        $matchingPortal = $this->createMock(Portal::class);
        $matchingPortal->method('getUrl')->willReturn('https://portal.example.com/');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$nullUrlPortal, $matchingPortal]));

        $portalRepo = $this->createMock(RDBRepository::class);
        $portalRepo->expects($this->once())
            ->method('where')
            ->with(['isActive' => true])
            ->willReturn($selectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(Portal::class)
            ->willReturn($portalRepo);

        $validator = new UrlValidator($config, $entityManager);
        $validator->validate('https://portal.example.com/home');

        // Also ensure an active portal with null URL does not match arbitrary URLs.
        $selectBuilderNullOnly = $this->createMock(RDBSelectBuilder::class);
        $selectBuilderNullOnly->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$nullUrlPortal]));

        $portalRepoNullOnly = $this->createMock(RDBRepository::class);
        $portalRepoNullOnly->expects($this->once())
            ->method('where')
            ->with(['isActive' => true])
            ->willReturn($selectBuilderNullOnly);

        $emNullOnly = $this->createMock(EntityManager::class);
        $emNullOnly->method('getRDBRepositoryByClass')
            ->with(Portal::class)
            ->willReturn($portalRepoNullOnly);

        $validatorNullOnly = new UrlValidator($config, $emNullOnly);

        $this->expectException(Forbidden::class);
        $validatorNullOnly->validate('https://evil.example.com');
    }

    public function testRecoveryServiceNoExposureTimingSubtractsElapsedMilliseconds(): void
    {
        $user = $this->createUserMock('u1', User::TYPE_REGULAR, true);
        $requestEntity = $this->createPasswordChangeRequestMock('req-id-1', 'u1', 'token-123');

        $userSelect = $this->createMock(RDBSelectBuilder::class);
        $userSelect->method('findOne')->willReturn($user);
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->willReturn($userSelect);

        $pcrSelect = $this->createMock(RDBSelectBuilder::class);
        $pcrSelect->method('find')->willReturn(new EntityCollection());
        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')->willReturn($pcrSelect);
        $pcrRepo->method('getNew')->willReturn($requestEntity);

        $emailEntity = $this->createEmailMock();
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($emailEntity);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(fn (string $class) => match ($class) {
                User::class => $userRepo,
                PasswordChangeRequest::class => $pcrRepo,
                Email::class => $emailRepo,
                default => $this->createMock(RDBRepository::class),
            });
        $entityManager->method('getEntityById')->willReturn(null);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(fn (string $key) => match ($key) {
            'passwordRecoveryNoExposure' => true,
            'passwordRecoveryRequestDelay' => 150,
            default => null,
        });

        $mailSender = $this->createMock(MailSender::class);
        $mailSender->method('withoutInlineAttachments')->willReturnSelf();
        $mailSender->expects($this->once())
            ->method('send')
            ->willReturnCallback(function (): void {
                usleep(160_000);
            });

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('hasSystemSmtp')->willReturn(true);
        $emailSender->method('create')->willReturn($mailSender);

        $service = $this->createRecoveryService(
            entityManager: $entityManager,
            config: $config,
            emailSender: $emailSender,
        );

        $start = microtime(true);
        $result = $service->request('user@example.com', 'alice', null);
        $elapsedMs = (microtime(true) - $start) * 1000;

        $this->assertTrue($result);
        // Before fix, floor(0.16 / 1000) == 0, adding another full 150ms sleep (>310ms).
        // After fix, floor(0.16 * 1000) >= 150, so timeDiff <= 0 and no extra delay occurs.
        $this->assertLessThan(280.0, $elapsedMs, "Timing oracle bug: slept extra {$elapsedMs}ms instead of subtracting ms.");
    }

    public function testRecoveryServiceGetRequestRejectsEmptyAndWhitespaceTokens(): void
    {
        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->expects($this->never())->method('where');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(PasswordChangeRequest::class)
            ->willReturn($pcrRepo);

        $service = $this->createRecoveryService(entityManager: $entityManager);

        foreach (['', '   ', 'valid-token ', ' valid-token', "\tvalid-token"] as $badToken) {
            $thrown = false;

            try {
                $service->getRequest($badToken);
            } catch (NotFound) {
                $thrown = true;
            }

            $this->assertTrue($thrown, "Expected NotFound for token: " . json_encode($badToken));
        }
    }

    public function testHashEqualsRejectsCaseMismatchedTokensAcrossRecoveryAndEntryPoint(): void
    {
        // Simulates case-insensitive DB collation returning 'AbCdEf1234' when queried with 'abcdef1234'.
        $storedEntity = $this->createPasswordChangeRequestMock('id-ci', 'u1', 'AbCdEf1234');

        // 1. RecoveryService::getRequest() -> NotFound, never removes entity.
        $getSelect = $this->createMock(RDBSelectBuilder::class);
        $getSelect->method('findOne')->willReturn($storedEntity);
        $getRepo = $this->createMock(RDBRepository::class);
        $getRepo->method('where')->willReturn($getSelect);

        $getEm = $this->createMock(EntityManager::class);
        $getEm->method('getRDBRepositoryByClass')->with(PasswordChangeRequest::class)->willReturn($getRepo);
        $getEm->expects($this->never())->method('removeEntity');

        $getService = $this->createRecoveryService(entityManager: $getEm);

        $thrownGet = false;

        try {
            $getService->getRequest('abcdef1234');
        } catch (NotFound) {
            $thrownGet = true;
        }

        $this->assertTrue($thrownGet, 'getRequest must reject case-mismatched token via hash_equals.');

        // 2. RecoveryService::removeRequest() -> must not remove mismatched row.
        $remSelect = $this->createMock(RDBSelectBuilder::class);
        $remSelect->method('findOne')->willReturn($storedEntity);
        $remRepo = $this->createMock(RDBRepository::class);
        $remRepo->method('where')->willReturn($remSelect);

        $remEm = $this->createMock(EntityManager::class);
        $remEm->method('getRDBRepositoryByClass')->with(PasswordChangeRequest::class)->willReturn($remRepo);
        $remEm->expects($this->never())->method('removeEntity');

        $remService = $this->createRecoveryService(entityManager: $remEm);
        $remService->removeRequest('abcdef1234');

        // 3. EntryPoints\ChangePassword::run() -> notFound=true and never removes even if expired.
        $expiredMismatch = $this->createPasswordChangeRequestMock(
            'id-ci-exp',
            'u1',
            'AbCdEf1234',
            DateTime::createNow()->modify('-5 days')->toString()
        );

        $epSelect = $this->createMock(RDBSelectBuilder::class);
        $epSelect->method('findOne')->willReturn($expiredMismatch);
        $epRepo = $this->createMock(RDBRepository::class);
        $epRepo->method('where')->willReturn($epSelect);

        $epEm = $this->createMock(EntityManager::class);
        $epEm->method('getRDBRepositoryByClass')->with(PasswordChangeRequest::class)->willReturn($epRepo);
        $epEm->expects($this->never())->method('removeEntity');

        $capturedNotFound = null;
        $renderer = $this->createMock(ActionRenderer::class);
        $renderer->expects($this->once())
            ->method('write')
            ->willReturnCallback(function (Response $res, ActionRendererParams $params) use (&$capturedNotFound): void {
                $capturedNotFound = $params->getData()['notFound'] ?? null;
            });

        $config = $this->createMock(Config::class);
        $entryPoint = new ChangePassword(
            $epEm,
            $renderer,
            new ConfigProvider($config),
            $this->createRecoveryService(config: $config)
        );

        $request = $this->createMock(Request::class);
        $request->method('getQueryParam')->with('id')->willReturn('abcdef1234');
        $response = $this->createMock(Response::class);

        $entryPoint->run($request, $response);

        $this->assertTrue($capturedNotFound, 'EntryPoint must report notFound=true on hash_equals mismatch.');
    }

    public function testRecoveryServiceRemoveRequestRejectsEmptyAndWhitespaceTokens(): void
    {
        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->expects($this->never())->method('where');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(PasswordChangeRequest::class)
            ->willReturn($pcrRepo);

        $service = $this->createRecoveryService(entityManager: $entityManager);

        foreach (['', '   ', 'valid-token ', ' valid-token'] as $badToken) {
            $thrown = false;

            try {
                $service->removeRequest($badToken);
            } catch (NotFound) {
                $thrown = true;
            }

            $this->assertTrue($thrown, "Expected NotFound for removeRequest token: " . json_encode($badToken));
        }
    }

    public function testRecoveryServiceGetRequestEnforcesHardExpiryAndRemovesStaleRequest(): void
    {
        $expiredAt = DateTime::createNow()->modify('-5 days')->toString();
        $staleRequest = $this->createPasswordChangeRequestMock('id1', 'u1', 'stale-token', $expiredAt);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($staleRequest);

        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')->willReturn($selectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(PasswordChangeRequest::class)
            ->willReturn($pcrRepo);
        $entityManager->expects($this->once())
            ->method('removeEntity')
            ->with($staleRequest);

        $service = $this->createRecoveryService(entityManager: $entityManager);

        $this->expectException(NotFound::class);
        $service->getRequest('stale-token');
    }

    public function testRecoveryServiceRemoveRequestsForUserDeletesAllUserRequests(): void
    {
        $req1 = $this->createPasswordChangeRequestMock('req-1', 'u1', 'tok-1');
        $req2 = $this->createPasswordChangeRequestMock('req-2', 'u1', 'tok-2');

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$req1, $req2]));

        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->expects($this->once())
            ->method('where')
            ->with([PasswordChangeRequest::ATTR_USER_ID => 'u1'])
            ->willReturn($selectBuilder);

        $removed = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(PasswordChangeRequest::class)
            ->willReturn($pcrRepo);
        $entityManager->expects($this->exactly(2))
            ->method('removeEntity')
            ->willReturnCallback(function (PasswordChangeRequest $entity) use (&$removed): void {
                $removed[] = $entity->getId();
            });

        $service = $this->createRecoveryService(entityManager: $entityManager);
        $service->removeRequestsForUser('u1');

        $this->assertSame(['req-1', 'req-2'], $removed);
    }

    public function testRecoveryServiceRequestCleansExpiredRowsButStillEnforcesAlreadySentWhenActiveRowExists(): void
    {
        $expiredAt = DateTime::createNow()->modify('-5 days')->toString();
        $activeAt = DateTime::createNow()->toString();

        // Both orderings: expired-first (reproduces findOne() bypass) and active-first.
        foreach (['expired-first', 'active-first'] as $order) {
            $user = $this->createUserMock('u1', User::TYPE_REGULAR, true);
            $expiredReq = $this->createPasswordChangeRequestMock('req-exp', 'u1', 'tok-exp', $expiredAt);
            $activeReq = $this->createPasswordChangeRequestMock('req-act', 'u1', 'tok-act', $activeAt);

            $rows = $order === 'expired-first'
                ? [$expiredReq, $activeReq]
                : [$activeReq, $expiredReq];

            $userSelect = $this->createMock(RDBSelectBuilder::class);
            $userSelect->method('findOne')->willReturn($user);
            $userRepo = $this->createMock(RDBRepository::class);
            $userRepo->method('where')->willReturn($userSelect);

            $pcrSelect = $this->createMock(RDBSelectBuilder::class);
            $pcrSelect->expects($this->never())->method('findOne');
            $pcrSelect->expects($this->once())
                ->method('find')
                ->willReturn(new EntityCollection($rows));
            $pcrRepo = $this->createMock(RDBRepository::class);
            $pcrRepo->method('where')
                ->with([PasswordChangeRequest::ATTR_USER_ID => 'u1'])
                ->willReturn($pcrSelect);
            $pcrRepo->expects($this->never())->method('getNew');

            $removed = [];
            $entityManager = $this->createMock(EntityManager::class);
            $entityManager->method('getRDBRepositoryByClass')
                ->willReturnCallback(fn (string $class) => match ($class) {
                    User::class => $userRepo,
                    PasswordChangeRequest::class => $pcrRepo,
                    default => $this->createMock(RDBRepository::class),
                });
            $entityManager->expects($this->once())
                ->method('removeEntity')
                ->with($expiredReq)
                ->willReturnCallback(function (PasswordChangeRequest $e) use (&$removed): void {
                    $removed[] = $e->getId();
                });
            $entityManager->expects($this->never())->method('saveEntity');

            $emailSender = $this->createMock(EmailSender::class);
            $emailSender->expects($this->never())->method('create');

            $service = $this->createRecoveryService(
                entityManager: $entityManager,
                emailSender: $emailSender,
            );

            $thrown = false;
            $message = '';

            try {
                $service->request('user@example.com', 'alice', null);
            } catch (ForbiddenSilent $e) {
                $thrown = true;
                $message = $e->getMessage();
            }

            $this->assertTrue($thrown, "Expected ForbiddenSilent('Already-Sent') in {$order} ordering.");
            $this->assertSame('Already-Sent', $message);
            $this->assertSame(['req-exp'], $removed, "Only expired row must be removed in {$order} ordering.");
        }

        // All rows expired -> removes every expired row and allows new request.
        $user = $this->createUserMock('u1', User::TYPE_REGULAR, true);
        $expiredReq1 = $this->createPasswordChangeRequestMock('req-exp-1', 'u1', 'tok-exp-1', $expiredAt);
        $expiredReq2 = $this->createPasswordChangeRequestMock('req-exp-2', 'u1', 'tok-exp-2', $expiredAt);
        $newReq = $this->createPasswordChangeRequestMock('req-new', 'u1', 'tok-new', $activeAt);

        $userSelect = $this->createMock(RDBSelectBuilder::class);
        $userSelect->method('findOne')->willReturn($user);
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->willReturn($userSelect);

        $pcrSelect = $this->createMock(RDBSelectBuilder::class);
        $pcrSelect->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$expiredReq1, $expiredReq2]));
        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')->willReturn($pcrSelect);
        $pcrRepo->method('getNew')->willReturn($newReq);

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($this->createEmailMock());

        $removedAll = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(fn (string $class) => match ($class) {
                User::class => $userRepo,
                PasswordChangeRequest::class => $pcrRepo,
                Email::class => $emailRepo,
                default => $this->createMock(RDBRepository::class),
            });
        $entityManager->method('getEntityById')->willReturn(null);
        $entityManager->expects($this->exactly(2))
            ->method('removeEntity')
            ->willReturnCallback(function (PasswordChangeRequest $e) use (&$removedAll): void {
                $removedAll[] = $e->getId();
            });
        $entityManager->expects($this->once())->method('saveEntity')->with($newReq);

        $mailSender = $this->createMock(MailSender::class);
        $mailSender->method('withoutInlineAttachments')->willReturnSelf();
        $mailSender->expects($this->once())->method('send');
        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('hasSystemSmtp')->willReturn(true);
        $emailSender->method('create')->willReturn($mailSender);

        $service = $this->createRecoveryService(
            entityManager: $entityManager,
            emailSender: $emailSender,
        );

        $this->assertTrue($service->request('user@example.com', 'alice', null));
        $this->assertSame(['req-exp-1', 'req-exp-2'], $removedAll);
    }

    public function testRecoveryServiceCreateAndSendRemovesOrphanOnSendingError(): void
    {
        $user = $this->createUserMock('u1', User::TYPE_REGULAR, true);
        $user->method('getEmailAddressGroup')
            ->willReturn(EmailAddressGroup::create([EmailAddress::create('user@example.com')]));

        $requestEntity = $this->createPasswordChangeRequestMock('req-id-1', 'u1', 'tok-1');

        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('getNew')->willReturn($requestEntity);

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($this->createEmailMock());

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(fn (string $class) => match ($class) {
                PasswordChangeRequest::class => $pcrRepo,
                Email::class => $emailRepo,
                default => $this->createMock(RDBRepository::class),
            });
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($requestEntity);
        $entityManager->expects($this->once())
            ->method('removeEntity')
            ->with($requestEntity);

        $mailSender = $this->createMock(MailSender::class);
        $mailSender->method('withoutInlineAttachments')->willReturnSelf();
        $mailSender->method('send')->willThrowException(new SendingError('SMTP failed'));

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('hasSystemSmtp')->willReturn(true);
        $emailSender->method('create')->willReturn($mailSender);

        $service = $this->createRecoveryService(
            entityManager: $entityManager,
            emailSender: $emailSender,
        );

        $this->expectException(Error::class);
        $service->createAndSendRequestForExistingUser($user);
    }

    public function testRecoveryServiceSendScopesPortalLookupToCurrentPortal(): void
    {
        $user = $this->createUserMock('u-portal', User::TYPE_PORTAL, true);
        $user->method('getPortals')->willReturn(
            LinkMultiple::create([
                LinkMultipleItem::create('portal-a'),
                LinkMultipleItem::create('portal-b'),
            ])
        );

        $portalB = $this->createMock(Portal::class);
        $portalB->method('getId')->willReturn('portal-b');
        $portalB->method('getUrl')->willReturn('https://portal-b.example.com/');

        $requestEntity = $this->createPasswordChangeRequestMock('req-1', 'u-portal', 'tok-portal');

        $userSelect = $this->createMock(RDBSelectBuilder::class);
        $userSelect->method('findOne')->willReturn($user);
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->willReturn($userSelect);

        $pcrSelect = $this->createMock(RDBSelectBuilder::class);
        $pcrSelect->method('find')->willReturn(new EntityCollection());
        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')->willReturn($pcrSelect);
        $pcrRepo->method('getNew')->willReturn($requestEntity);

        $capturedWhere = [];

        $portalSendSelect = $this->createMock(RDBSelectBuilder::class);
        $portalSendSelect->method('join')->willReturnSelf();
        $portalSendSelect->method('where')->willReturnCallback(
            function (array $where) use (&$capturedWhere, $portalSendSelect): RDBSelectBuilder {
                $capturedWhere[] = $where;

                return $portalSendSelect;
            }
        );
        $portalSendSelect->method('findOne')->willReturn($portalB);

        $portalActiveSelect = $this->createMock(RDBSelectBuilder::class);
        $portalActiveSelect->method('findOne')->willReturn($portalB);

        $portalRepo = $this->createMock(PortalRepository::class);
        $portalRepo->method('distinct')->willReturn($portalSendSelect);
        $portalRepo->method('where')->willReturn($portalActiveSelect);

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($this->createEmailMock());

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(fn (string $class) => match ($class) {
                User::class => $userRepo,
                PasswordChangeRequest::class => $pcrRepo,
                Portal::class => $portalRepo,
                Email::class => $emailRepo,
                default => $this->createMock(RDBRepository::class),
            });
        $entityManager->method('getRDBRepository')
            ->with(Portal::ENTITY_TYPE)
            ->willReturn($portalRepo);
        $entityManager->method('getEntityById')->willReturn(null);

        $applicationState = $this->createMock(ApplicationState::class);
        $applicationState->method('isPortal')->willReturn(true);
        $applicationState->method('getPortalId')->willReturn('portal-b');

        $mailSender = $this->createMock(MailSender::class);
        $mailSender->method('withoutInlineAttachments')->willReturnSelf();
        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('hasSystemSmtp')->willReturn(true);
        $emailSender->method('create')->willReturn($mailSender);

        $service = $this->createRecoveryService(
            entityManager: $entityManager,
            emailSender: $emailSender,
            applicationState: $applicationState,
        );

        $result = $service->request('portal@example.com', 'portaluser', null);

        $this->assertTrue($result);
        $this->assertNotEmpty($capturedWhere);
        $this->assertSame('portal-b', $capturedWhere[0]['id'] ?? null);
        $this->assertTrue($capturedWhere[0]['isActive'] ?? false);
        $this->assertSame('u-portal', $capturedWhere[0]['users.id'] ?? null);
    }

    public function testRecoveryServiceRequestRejectsInactivePortalInPortalContext(): void
    {
        $user = $this->createUserMock('u-portal', User::TYPE_PORTAL, true);
        $user->method('getPortals')->willReturn(
            LinkMultiple::create([
                LinkMultipleItem::create('inactive-portal'),
            ])
        );

        $userSelect = $this->createMock(RDBSelectBuilder::class);
        $userSelect->method('findOne')->willReturn($user);
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->willReturn($userSelect);

        $portalSelect = $this->createMock(RDBSelectBuilder::class);
        $portalSelect->method('findOne')->willReturn(null);
        $portalRepo = $this->createMock(RDBRepository::class);
        $portalRepo->method('where')
            ->with(['id' => 'inactive-portal', 'isActive' => true])
            ->willReturn($portalSelect);

        $pcrSelect = $this->createMock(RDBSelectBuilder::class);
        $pcrSelect->method('find')->willReturn(new EntityCollection());
        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')->willReturn($pcrSelect);
        $pcrRepo->method('getNew')
            ->willReturn($this->createPasswordChangeRequestMock('req-1', 'u-portal', 'tok-1'));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(fn (string $class) => match ($class) {
                User::class => $userRepo,
                Portal::class => $portalRepo,
                PasswordChangeRequest::class => $pcrRepo,
                default => $this->createMock(RDBRepository::class),
            });

        $applicationState = $this->createMock(ApplicationState::class);
        $applicationState->method('isPortal')->willReturn(true);
        $applicationState->method('getPortalId')->willReturn('inactive-portal');

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->expects($this->never())->method('create');

        $service = $this->createRecoveryService(
            entityManager: $entityManager,
            emailSender: $emailSender,
            applicationState: $applicationState,
        );

        $this->expectException(Forbidden::class);
        $service->request('portal@example.com', 'portaluser', null);
    }

    public function testRecoveryServiceRequestValidatesFalsyZeroUrl(): void
    {
        $urlValidator = $this->createMock(UrlValidator::class);
        $urlValidator->expects($this->once())
            ->method('validate')
            ->with('0')
            ->willThrowException(new Forbidden("URL does not match Site URL."));

        $service = $this->createRecoveryService(urlValidator: $urlValidator);

        $this->expectException(Forbidden::class);
        $service->request('user@example.com', 'alice', '0');
    }

    public function testChangePasswordByRecoveryRunsInTransactionWithForUpdateLock(): void
    {
        $events = [];

        $requestEntity = $this->createPasswordChangeRequestMock(
            'req-1',
            'u1',
            'valid-token',
            DateTime::createNow()->toString(),
            'https://my-site.com/'
        );

        $user = $this->createUserMock('u1', User::TYPE_REGULAR, true);

        $pcrSelect = $this->createMock(RDBSelectBuilder::class);
        $pcrSelect->expects($this->once())
            ->method('forUpdate')
            ->willReturnCallback(function () use (&$events, $pcrSelect): RDBSelectBuilder {
                $events[] = 'forUpdate';

                return $pcrSelect;
            });
        $pcrSelect->method('findOne')->willReturn($requestEntity);
        $pcrSelect->method('find')->willReturn(new EntityCollection());

        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')->willReturn($pcrSelect);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('u1')->willReturn($user);

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(function (Closure $fn) use (&$events): mixed {
                $events[] = 'tx:start';
                $res = $fn();
                $events[] = 'tx:end';

                return $res;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(fn (string $class) => match ($class) {
                PasswordChangeRequest::class => $pcrRepo,
                User::class => $userRepo,
                default => $this->createMock(RDBRepository::class),
            });
        $entityManager->method('getRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($user)
            ->willReturnCallback(function () use (&$events): void {
                $events[] = 'saveUser';
            });
        $entityManager->expects($this->once())
            ->method('removeEntity')
            ->with($requestEntity)
            ->willReturnCallback(function () use (&$events): void {
                $events[] = 'removeRequest';
            });

        $revokeService = $this->createMock(RevokeAuthenticationTokensService::class);
        $revokeService->expects($this->once())
            ->method('revokeAll')
            ->with('u1')
            ->willReturnCallback(function () use (&$events): void {
                $events[] = 'revokeAll';
            });

        $recoveryService = $this->createRecoveryService(entityManager: $entityManager);
        $passwordService = $this->createPasswordService(
            currentUser: $this->createUserMock('system', User::TYPE_SYSTEM, true),
            entityManager: $entityManager,
            recoveryService: $recoveryService,
            revokeService: $revokeService,
        );

        $url = $passwordService->changePasswordByRecovery('valid-token', 'StrongPass123!');

        $this->assertSame('https://my-site.com/', $url);
        $this->assertSame(['tx:start', 'forUpdate', 'saveUser', 'removeRequest', 'tx:end', 'revokeAll'], $events);
    }

    public function testChangePasswordByRecoveryCommitsExpiredRequestDeletionBeforeThrowingNotFound(): void
    {
        $expiredAt = DateTime::createNow()->modify('-5 days')->toString();
        $expiredRequest = $this->createPasswordChangeRequestMock('req-exp', 'u1', 'expired-token', $expiredAt);

        $pcrSelect = $this->createMock(RDBSelectBuilder::class);
        $pcrSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $pcrSelect->method('findOne')->willReturn($expiredRequest);

        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')->willReturn($pcrSelect);

        $pendingRemovals = [];
        $committedRemovals = [];
        $txOutcome = null;

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(
                function (Closure $fn) use (&$pendingRemovals, &$committedRemovals, &$txOutcome): mixed {
                    $pendingRemovals = [];

                    try {
                        $res = $fn();
                        $committedRemovals = array_merge($committedRemovals, $pendingRemovals);
                        $pendingRemovals = [];
                        $txOutcome = 'committed';

                        return $res;
                    } catch (Throwable $e) {
                        $pendingRemovals = [];
                        $txOutcome = 'rolled_back';

                        throw $e;
                    }
                }
            );

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(fn (string $class) => match ($class) {
                PasswordChangeRequest::class => $pcrRepo,
                default => $this->createMock(RDBRepository::class),
            });
        $entityManager->expects($this->never())->method('saveEntity');
        $entityManager->expects($this->once())
            ->method('removeEntity')
            ->with($expiredRequest)
            ->willReturnCallback(function (PasswordChangeRequest $entity) use (&$pendingRemovals): void {
                $pendingRemovals[] = $entity;
            });

        $revokeService = $this->createMock(RevokeAuthenticationTokensService::class);
        $revokeService->expects($this->never())->method('revokeAll');

        $recoveryService = $this->createRecoveryService(entityManager: $entityManager);
        $passwordService = $this->createPasswordService(
            currentUser: $this->createUserMock('system', User::TYPE_SYSTEM, true),
            entityManager: $entityManager,
            recoveryService: $recoveryService,
            revokeService: $revokeService,
        );

        $thrown = false;

        try {
            $passwordService->changePasswordByRecovery('expired-token', 'StrongPass123!');
        } catch (NotFound) {
            $thrown = true;
        }

        $this->assertTrue($thrown, 'Expired token must throw NotFound.');
        $this->assertSame(
            'committed',
            $txOutcome,
            'Transaction must commit the expired-request deletion instead of rolling back.'
        );
        $this->assertSame([$expiredRequest], $committedRemovals, 'Expired request removal must survive transaction commit.');
    }

    public function testChangePasswordByRecoveryInvalidatesSiblingRequestsInTransaction(): void
    {
        $events = [];

        $requestEntity = $this->createPasswordChangeRequestMock(
            'req-1',
            'u1',
            'valid-token',
            DateTime::createNow()->toString(),
            'https://my-site.com/'
        );
        $sibling1 = $this->createPasswordChangeRequestMock('req-sib-1', 'u1', 'sibling-token-1');
        $sibling2 = $this->createPasswordChangeRequestMock('req-sib-2', 'u1', 'sibling-token-2');

        $user = $this->createUserMock('u1', User::TYPE_REGULAR, true);

        $byRequestIdSelect = $this->createMock(RDBSelectBuilder::class);
        $byRequestIdSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $byRequestIdSelect->method('findOne')->willReturn($requestEntity);

        $byUserIdSelect = $this->createMock(RDBSelectBuilder::class);
        $byUserIdSelect->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$sibling1, $sibling2]));

        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')
            ->willReturnCallback(function (array $where) use ($byRequestIdSelect, $byUserIdSelect): RDBSelectBuilder {
                if (array_key_exists(PasswordChangeRequest::FIELD_REQUEST_ID, $where)) {
                    return $byRequestIdSelect;
                }

                return $byUserIdSelect;
            });

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('u1')->willReturn($user);

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(function (Closure $fn) use (&$events): mixed {
                $events[] = 'tx:start';
                $res = $fn();
                $events[] = 'tx:end';

                return $res;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(fn (string $class) => match ($class) {
                PasswordChangeRequest::class => $pcrRepo,
                User::class => $userRepo,
                default => $this->createMock(RDBRepository::class),
            });
        $entityManager->method('getRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $entityManager->expects($this->once())
            ->method('saveEntity')
            ->with($user)
            ->willReturnCallback(function () use (&$events): void {
                $events[] = 'saveUser';
            });
        $entityManager->expects($this->exactly(3))
            ->method('removeEntity')
            ->willReturnCallback(function (PasswordChangeRequest $entity) use (&$events): void {
                $events[] = 'remove:' . $entity->getId();
            });

        $revokeService = $this->createMock(RevokeAuthenticationTokensService::class);
        $revokeService->expects($this->once())
            ->method('revokeAll')
            ->with('u1')
            ->willReturnCallback(function () use (&$events): void {
                $events[] = 'revokeAll';
            });

        $recoveryService = $this->createRecoveryService(entityManager: $entityManager);
        $passwordService = $this->createPasswordService(
            currentUser: $this->createUserMock('system', User::TYPE_SYSTEM, true),
            entityManager: $entityManager,
            recoveryService: $recoveryService,
            revokeService: $revokeService,
        );

        $passwordService->changePasswordByRecovery('valid-token', 'StrongPass123!');

        $this->assertSame(
            ['tx:start', 'saveUser', 'remove:req-1', 'remove:req-sib-1', 'remove:req-sib-2', 'tx:end', 'revokeAll'],
            $events
        );
    }

    public function testChangePasswordByRecoveryRejectsInactiveUser(): void
    {
        $inactiveUser = $this->createUserMock('u-inactive', User::TYPE_REGULAR, false);

        $this->assertChangePasswordByRecoveryForbiddenForUser($inactiveUser);
    }

    public function testChangePasswordByRecoveryRejectsApiSystemAndSuperAdminUsers(): void
    {
        foreach ([User::TYPE_API, User::TYPE_SYSTEM, User::TYPE_SUPER_ADMIN] as $type) {
            $targetUser = $this->createUserMock('u-' . $type, $type, true);
            $this->assertChangePasswordByRecoveryForbiddenForUser($targetUser);
        }
    }

    public function testCreateAndSendPasswordRecoveryRejectsSuperAdminAndSystemUsers(): void
    {
        $adminUser = $this->createUserMock('admin-1', User::TYPE_ADMIN, true);

        foreach ([User::TYPE_SUPER_ADMIN, User::TYPE_SYSTEM, User::TYPE_API] as $type) {
            $targetUser = $this->createUserMock('target-' . $type, $type, true);

            $userRepo = $this->createMock(RDBRepository::class);
            $userRepo->method('getById')->with($targetUser->getId())->willReturn($targetUser);

            $entityManager = $this->createMock(EntityManager::class);
            $entityManager->method('getRepositoryByClass')
                ->with(User::class)
                ->willReturn($userRepo);

            $recoveryService = $this->createMock(RecoveryService::class);
            $recoveryService->expects($this->never())->method('createAndSendRequestForExistingUser');

            $service = $this->createPasswordService(
                currentUser: $adminUser,
                entityManager: $entityManager,
                recoveryService: $recoveryService,
            );

            $thrown = false;

            try {
                $service->createAndSendPasswordRecovery($targetUser->getId());
            } catch (Forbidden) {
                $thrown = true;
            }

            $this->assertTrue($thrown, "Expected Forbidden for createAndSendPasswordRecovery on user type {$type}");
        }
    }

    public function testGenerateAndSendNewPasswordRejectsInactiveUser(): void
    {
        $adminUser = $this->createUserMock('admin-1', User::TYPE_ADMIN, true);
        $inactiveUser = $this->createUserMock('u-inactive', User::TYPE_REGULAR, false);
        $inactiveUser->method('getEmailAddress')->willReturn('inactive@example.com');

        $recordService = $this->createMock(RecordService::class);
        $recordService->method('getEntity')->with('u-inactive')->willReturn($inactiveUser);

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('getByClass')->with(User::class)->willReturn($recordService);

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('hasSystemSmtp')->willReturn(true);

        $passwordSender = $this->createMock(PasswordSender::class);
        $passwordSender->expects($this->never())->method('sendPassword');

        $service = $this->createPasswordService(
            currentUser: $adminUser,
            serviceContainer: $serviceContainer,
            emailSender: $emailSender,
            passwordSender: $passwordSender,
        );

        $this->expectException(Forbidden::class);
        $service->generateAndSendNewPasswordForUser('u-inactive');
    }

    public function testGenerateAndSendNewPasswordRevokesAuthenticationTokens(): void
    {
        $adminUser = $this->createUserMock('admin-1', User::TYPE_ADMIN, true);
        $targetUser = $this->createUserMock('u-target', User::TYPE_REGULAR, true);
        $targetUser->method('getEmailAddress')->willReturn('target@example.com');

        $recordService = $this->createMock(RecordService::class);
        $recordService->method('getEntity')->with('u-target')->willReturn($targetUser);

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('getByClass')->with(User::class)->willReturn($recordService);

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('hasSystemSmtp')->willReturn(true);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->once())->method('saveEntity')->with($targetUser);

        $revokeService = $this->createMock(RevokeAuthenticationTokensService::class);
        $revokeService->expects($this->once())->method('revokeAll')->with('u-target');

        $service = $this->createPasswordService(
            currentUser: $adminUser,
            serviceContainer: $serviceContainer,
            emailSender: $emailSender,
            entityManager: $entityManager,
            revokeService: $revokeService,
        );

        $service->generateAndSendNewPasswordForUser('u-target');
    }

    public function testGenerateAndSendNewPasswordInvalidatesExistingRecoveryRequests(): void
    {
        $adminUser = $this->createUserMock('admin-1', User::TYPE_ADMIN, true);
        $targetUser = $this->createUserMock('u-target', User::TYPE_REGULAR, true);
        $targetUser->method('getEmailAddress')->willReturn('target@example.com');

        $pending1 = $this->createPasswordChangeRequestMock('req-1', 'u-target', 'tok-1');
        $pending2 = $this->createPasswordChangeRequestMock('req-2', 'u-target', 'tok-2');

        $recordService = $this->createMock(RecordService::class);
        $recordService->method('getEntity')->with('u-target')->willReturn($targetUser);

        $serviceContainer = $this->createMock(ServiceContainer::class);
        $serviceContainer->method('getByClass')->with(User::class)->willReturn($recordService);

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('hasSystemSmtp')->willReturn(true);

        $pcrSelect = $this->createMock(RDBSelectBuilder::class);
        $pcrSelect->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$pending1, $pending2]));

        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->expects($this->once())
            ->method('where')
            ->with([PasswordChangeRequest::ATTR_USER_ID => 'u-target'])
            ->willReturn($pcrSelect);

        $removed = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(PasswordChangeRequest::class)
            ->willReturn($pcrRepo);
        $entityManager->expects($this->once())->method('saveEntity')->with($targetUser);
        $entityManager->expects($this->exactly(2))
            ->method('removeEntity')
            ->willReturnCallback(function (PasswordChangeRequest $entity) use (&$removed): void {
                $removed[] = $entity->getId();
            });

        $revokeService = $this->createMock(RevokeAuthenticationTokensService::class);
        $revokeService->expects($this->once())->method('revokeAll')->with('u-target');

        $recoveryService = $this->createRecoveryService(entityManager: $entityManager);
        $service = $this->createPasswordService(
            currentUser: $adminUser,
            serviceContainer: $serviceContainer,
            emailSender: $emailSender,
            entityManager: $entityManager,
            recoveryService: $recoveryService,
            revokeService: $revokeService,
        );

        $service->generateAndSendNewPasswordForUser('u-target');

        $this->assertSame(['req-1', 'req-2'], $removed);
    }

    public function testChangePasswordWithCheckInvalidatesExistingRecoveryRequests(): void
    {
        $user = $this->createUserMock('u1', User::TYPE_REGULAR, true);
        $pending1 = $this->createPasswordChangeRequestMock('req-1', 'u1', 'tok-1');
        $pending2 = $this->createPasswordChangeRequestMock('req-2', 'u1', 'tok-2');

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('u1')->willReturn($user);

        $pcrSelect = $this->createMock(RDBSelectBuilder::class);
        $pcrSelect->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$pending1, $pending2]));

        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->expects($this->once())
            ->method('where')
            ->with([PasswordChangeRequest::ATTR_USER_ID => 'u1'])
            ->willReturn($pcrSelect);

        $removed = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(fn (string $class) => match ($class) {
                User::class => $userRepo,
                PasswordChangeRequest::class => $pcrRepo,
                default => $this->createMock(RDBRepository::class),
            });
        $entityManager->expects($this->once())->method('saveEntity')->with($user);
        $entityManager->expects($this->exactly(2))
            ->method('removeEntity')
            ->willReturnCallback(function (PasswordChangeRequest $entity) use (&$removed): void {
                $removed[] = $entity->getId();
            });

        $passwordHash = $this->createMock(PasswordHash::class);
        $passwordHash->method('verify')->with('OldPass123!', 'hashed-password')->willReturn(true);
        $passwordHash->method('hash')->willReturn('hashed-new-pass');

        $recoveryService = $this->createRecoveryService(entityManager: $entityManager);
        $service = $this->createPasswordService(
            currentUser: $user,
            passwordHash: $passwordHash,
            entityManager: $entityManager,
            recoveryService: $recoveryService,
        );

        $service->changePasswordWithCheck('u1', 'NewStrongPass123!', 'OldPass123!');

        $this->assertSame(['req-1', 'req-2'], $removed);
    }

    public function testSendAccessInfoForNewUserRemovesOrphanedRequestOnSendFailure(): void
    {
        foreach ([new SendingError('SMTP failed'), new Error('Template failure')] as $exception) {
            $user = $this->createUserMock('u-new', User::TYPE_REGULAR, true);
            $user->method('getEmailAddress')->willReturn('new@example.com');

            $requestEntity = $this->createPasswordChangeRequestMock('req-new', 'u-new', 'tok-new');

            $emailSender = $this->createMock(EmailSender::class);
            $emailSender->method('hasSystemSmtp')->willReturn(true);

            $recoveryService = $this->createMock(RecoveryService::class);
            $recoveryService->expects($this->once())
                ->method('createRequestForNewUser')
                ->with($user)
                ->willReturn($requestEntity);

            $passwordSender = $this->createMock(PasswordSender::class);
            $passwordSender->expects($this->once())
                ->method('sendAccessInfo')
                ->with($user, $requestEntity)
                ->willThrowException($exception);

            $entityManager = $this->createMock(EntityManager::class);
            $entityManager->expects($this->once())->method('saveEntity');
            $entityManager->expects($this->once())
                ->method('removeEntity')
                ->with($requestEntity);

            $service = $this->createPasswordService(
                currentUser: $this->createUserMock('admin-1', User::TYPE_ADMIN, true),
                emailSender: $emailSender,
                passwordSender: $passwordSender,
                entityManager: $entityManager,
                recoveryService: $recoveryService,
            );

            $caught = null;

            try {
                $service->sendAccessInfoForNewUser($user);
            } catch (Throwable $e) {
                $caught = $e;
            }

            $this->assertSame($exception, $caught);
        }
    }

    public function testChangePasswordWithCheckRejectsInactiveApiAndSystemUsers(): void
    {
        $cases = [
            ['id' => 'u-inactive', 'type' => User::TYPE_REGULAR, 'active' => false],
            ['id' => 'u-api', 'type' => User::TYPE_API, 'active' => true],
            ['id' => 'u-system', 'type' => User::TYPE_SYSTEM, 'active' => true],
        ];

        foreach ($cases as $case) {
            $targetUser = $this->createUserMock($case['id'], $case['type'], $case['active']);

            $userRepo = $this->createMock(RDBRepository::class);
            $userRepo->method('getById')->with($case['id'])->willReturn($targetUser);

            $entityManager = $this->createMock(EntityManager::class);
            $entityManager->method('getRepositoryByClass')->with(User::class)->willReturn($userRepo);
            $entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
            $entityManager->expects($this->never())->method('saveEntity');

            $passwordHash = $this->createMock(PasswordHash::class);
            $passwordHash->method('verify')->willReturn(true);

            $service = $this->createPasswordService(
                currentUser: $targetUser,
                entityManager: $entityManager,
                passwordHash: $passwordHash,
            );

            $thrown = false;

            try {
                $service->changePasswordWithCheck($case['id'], 'NewStrongPass123!', 'OldPass123!');
            } catch (Forbidden) {
                $thrown = true;
            }

            $this->assertTrue(
                $thrown,
                "Expected Forbidden for changePasswordWithCheck on {$case['id']} ({$case['type']})"
            );
        }
    }

    public function testPostChangePasswordByRequestRejectsInvalidTypesAndUntrimmedInputs(): void
    {
        $service = $this->createMock(PasswordService::class);
        $service->expects($this->never())->method('changePasswordByRecovery');
        $action = new PostChangePasswordByRequest($service);

        $badBodies = [
            (object) ['requestId' => ['arr'], 'password' => 'StrongPass1!'],
            (object) ['requestId' => 12345, 'password' => 'StrongPass1!'],
            (object) ['requestId' => 'valid-token', 'password' => ['arr']],
            (object) ['requestId' => 'valid-token', 'password' => 12345],
            (object) ['requestId' => 'valid-token', 'password' => ''],
            (object) ['requestId' => 'valid-token ', 'password' => 'StrongPass1!'],
            (object) ['requestId' => ' valid-token', 'password' => 'StrongPass1!'],
            (object) ['requestId' => '   ', 'password' => 'StrongPass1!'],
        ];

        foreach ($badBodies as $i => $body) {
            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn($body);

            $thrown = false;

            try {
                $action->process($request);
            } catch (BadRequest) {
                $thrown = true;
            }

            $this->assertTrue($thrown, "Expected BadRequest for PostChangePasswordByRequest payload #{$i}");
        }
    }

    public function testPostPasswordChangeRequestRejectsInvalidTypesEmptyAndControlChars(): void
    {
        $service = $this->createMock(RecoveryService::class);
        $service->expects($this->never())->method('request');
        $action = new PostPasswordChangeRequest($service);

        $badBodies = [
            (object) ['userName' => 'alice', 'emailAddress' => 'alice@example.com', 'url' => ['evil']],
            (object) ['userName' => 'alice', 'emailAddress' => 'alice@example.com', 'url' => 123],
            (object) ['userName' => 'alice', 'emailAddress' => 'alice@example.com', 'url' => true],
            (object) ['userName' => null, 'emailAddress' => 'alice@example.com'],
            (object) ['userName' => 123, 'emailAddress' => 'alice@example.com'],
            (object) ['userName' => ['alice'], 'emailAddress' => 'alice@example.com'],
            (object) ['userName' => '', 'emailAddress' => 'alice@example.com'],
            (object) ['userName' => '   ', 'emailAddress' => 'alice@example.com'],
            (object) ['userName' => 'alice', 'emailAddress' => null],
            (object) ['userName' => 'alice', 'emailAddress' => 456],
            (object) ['userName' => 'alice', 'emailAddress' => ['alice@example.com']],
            (object) ['userName' => 'alice', 'emailAddress' => ''],
            (object) ['userName' => 'alice', 'emailAddress' => '   '],
            (object) ['userName' => "ali\nce", 'emailAddress' => 'alice@example.com'],
            (object) ['userName' => "alice\r\n", 'emailAddress' => 'alice@example.com'],
            (object) ['userName' => "alice\0", 'emailAddress' => 'alice@example.com'],
            (object) ['userName' => 'alice', 'emailAddress' => "alice@example.com\r\nBcc: evil@example.com"],
            (object) ['userName' => 'alice', 'emailAddress' => "alice@exa\0mple.com"],
        ];

        foreach ($badBodies as $i => $body) {
            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn($body);

            $thrown = false;

            try {
                $action->process($request);
            } catch (BadRequest) {
                $thrown = true;
            }

            $this->assertTrue($thrown, "Expected BadRequest for PostPasswordChangeRequest payload #{$i}");
        }
    }

    public function testPostPasswordChangeRequestTrimsCredentialsAndPreservesStrictUrl(): void
    {
        $capturedCalls = [];

        $service = $this->createMock(RecoveryService::class);
        $service->expects($this->exactly(2))
            ->method('request')
            ->willReturnCallback(function (string $emailAddress, string $userName, ?string $url) use (&$capturedCalls): bool {
                $capturedCalls[] = [
                    'emailAddress' => $emailAddress,
                    'userName' => $userName,
                    'url' => $url,
                ];

                return true;
            });

        $action = new PostPasswordChangeRequest($service);

        $request1 = $this->createMock(Request::class);
        $request1->method('getParsedBody')->willReturn((object) [
            'userName' => '  alice  ',
            'emailAddress' => ' alice@example.com ',
            'url' => 'https://my-site.com/',
        ]);
        $response1 = $action->process($request1);
        $this->assertSame(200, $response1->getStatusCode());

        // Url must NOT be trimmed so UrlValidator strictly rejects padded URLs.
        $request2 = $this->createMock(Request::class);
        $request2->method('getParsedBody')->willReturn((object) [
            'userName' => "\talice ",
            'emailAddress' => " alice@example.com\t",
            'url' => ' https://my-site.com/',
        ]);
        $response2 = $action->process($request2);
        $this->assertSame(200, $response2->getStatusCode());

        $this->assertSame(
            [
                [
                    'emailAddress' => 'alice@example.com',
                    'userName' => 'alice',
                    'url' => 'https://my-site.com/',
                ],
                [
                    'emailAddress' => 'alice@example.com',
                    'userName' => 'alice',
                    'url' => ' https://my-site.com/',
                ],
            ],
            $capturedCalls
        );
    }

    public function testChangePasswordByRecoverySucceedsForAdminCreatedRequestWhenPasswordRecoveryDisabled(): void
    {
        $requestEntity = $this->createPasswordChangeRequestMock(
            'req-admin-1',
            'u1',
            'admin-created-token',
            DateTime::createNow()->toString(),
            'https://my-site.com/'
        );
        $user = $this->createUserMock('u1', User::TYPE_REGULAR, true);

        $pcrSelect = $this->createMock(RDBSelectBuilder::class);
        $pcrSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $pcrSelect->method('findOne')->willReturn($requestEntity);
        $pcrSelect->method('find')->willReturn(new EntityCollection());

        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')->willReturn($pcrSelect);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('u1')->willReturn($user);

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(fn (Closure $fn): mixed => $fn());

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(fn (string $class) => match ($class) {
                PasswordChangeRequest::class => $pcrRepo,
                User::class => $userRepo,
                default => $this->createMock(RDBRepository::class),
            });
        $entityManager->method('getRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $entityManager->expects($this->once())->method('saveEntity')->with($user);
        $entityManager->expects($this->once())->method('removeEntity')->with($requestEntity);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(fn (string $key): mixed => match ($key) {
            'passwordRecoveryDisabled' => true,
            default => null,
        });

        $revokeService = $this->createMock(RevokeAuthenticationTokensService::class);
        $revokeService->expects($this->once())->method('revokeAll')->with('u1');

        $recoveryService = $this->createRecoveryService(
            entityManager: $entityManager,
            config: $config,
        );
        $passwordService = $this->createPasswordService(
            currentUser: $this->createUserMock('system', User::TYPE_SYSTEM, true),
            config: $config,
            entityManager: $entityManager,
            recoveryService: $recoveryService,
            revokeService: $revokeService,
        );

        $url = $passwordService->changePasswordByRecovery('admin-created-token', 'StrongPass123!');

        $this->assertSame('https://my-site.com/', $url);
    }

    public function testRecoveryServiceRequestStillThrowsForbiddenWhenPasswordRecoveryDisabled(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(fn (string $key): mixed => match ($key) {
            'passwordRecoveryDisabled' => true,
            default => null,
        });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->expects($this->never())->method('create');

        $service = $this->createRecoveryService(
            entityManager: $entityManager,
            config: $config,
            emailSender: $emailSender,
        );

        $this->expectException(Forbidden::class);
        $this->expectExceptionMessage('Disabled');

        $service->request('alice@example.com', 'alice', null);
    }

    public function testPostPasswordRecoveryRejectsInvalidIdInputs(): void
    {
        $admin = $this->createUserMock('admin-1', User::TYPE_ADMIN, true);
        $service = $this->createMock(PasswordService::class);
        $service->expects($this->never())->method('createAndSendPasswordRecovery');
        $action = new PostPasswordRecovery($service, $admin);

        foreach ($this->getInvalidIdBodies() as $i => $body) {
            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn($body);

            $thrown = false;

            try {
                $action->process($request);
            } catch (BadRequest) {
                $thrown = true;
            }

            $this->assertTrue($thrown, "Expected BadRequest for PostPasswordRecovery payload #{$i}");
        }
    }

    public function testPostPasswordGenerateRejectsInvalidIdInputs(): void
    {
        $admin = $this->createUserMock('admin-1', User::TYPE_ADMIN, true);
        $service = $this->createMock(PasswordService::class);
        $service->expects($this->never())->method('generateAndSendNewPasswordForUser');
        $action = new PostPasswordGenerate($service, $admin);

        foreach ($this->getInvalidIdBodies() as $i => $body) {
            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn($body);

            $thrown = false;

            try {
                $action->process($request);
            } catch (BadRequest) {
                $thrown = true;
            }

            $this->assertTrue($thrown, "Expected BadRequest for PostPasswordGenerate payload #{$i}");
        }
    }

    public function testPostApiKeyGenerateRejectsMissingAndInvalidIdInputs(): void
    {
        $admin = $this->createUserMock('admin-1', User::TYPE_ADMIN, true);
        $apiService = $this->createMock(ApiService::class);
        $apiService->expects($this->never())->method('generateNewApiKey');
        $action = new PostApiKeyGenerate($apiService, $admin);

        foreach ($this->getInvalidIdBodies() as $i => $body) {
            $request = $this->createMock(Request::class);
            $request->method('getParsedBody')->willReturn($body);

            $thrown = false;

            try {
                $action->process($request);
            } catch (BadRequest) {
                $thrown = true;
            }

            $this->assertTrue($thrown, "Expected BadRequest for PostApiKeyGenerate payload #{$i}");
        }
    }

    public function testPostRevokeAllAuthenticationTokensValidatesIdAndEnforcesSuperAdminAndSystemIsolation(): void
    {
        $admin = $this->createUserMock('admin-1', User::TYPE_ADMIN, true);
        $superAdmin = $this->createUserMock('super-1', User::TYPE_SUPER_ADMIN, true);
        $systemUser = $this->createUserMock('system', User::TYPE_SYSTEM, true);

        // 1. Empty and untrimmed route param IDs -> BadRequest.
        foreach ([null, '', '   ', 'user-1 ', ' user-1'] as $badId) {
            $entityProvider = $this->createMock(EntityProvider::class);
            $entityProvider->expects($this->never())->method('getByClass');
            $revokeService = $this->createMock(RevokeAuthenticationTokensService::class);
            $revokeService->expects($this->never())->method('revokeAll');

            $action = new PostRevokeAllAuthenticationTokens($entityProvider, $admin, $revokeService);
            $request = $this->createMock(Request::class);
            $request->method('getRouteParam')->with('id')->willReturn($badId);

            $thrown = false;

            try {
                $action->process($request);
            } catch (BadRequest) {
                $thrown = true;
            }

            $this->assertTrue($thrown, "Expected BadRequest for route id: " . json_encode($badId));
        }

        // 2. Regular admin targeting super-admin -> Forbidden.
        $entityProvider = $this->createMock(EntityProvider::class);
        $entityProvider->method('getByClass')->with(User::class, 'super-1')->willReturn($superAdmin);
        $revokeService = $this->createMock(RevokeAuthenticationTokensService::class);
        $revokeService->expects($this->never())->method('revokeAll');

        $action = new PostRevokeAllAuthenticationTokens($entityProvider, $admin, $revokeService);
        $request = $this->createMock(Request::class);
        $request->method('getRouteParam')->with('id')->willReturn('super-1');

        $thrownSuper = false;

        try {
            $action->process($request);
        } catch (Forbidden) {
            $thrownSuper = true;
        }

        $this->assertTrue($thrownSuper, 'Regular admin must not revoke super-admin tokens.');

        // 3. Super-admin targeting system user -> Forbidden.
        $entityProviderSys = $this->createMock(EntityProvider::class);
        $entityProviderSys->method('getByClass')->with(User::class, 'system')->willReturn($systemUser);
        $revokeServiceSys = $this->createMock(RevokeAuthenticationTokensService::class);
        $revokeServiceSys->expects($this->never())->method('revokeAll');

        $actionSys = new PostRevokeAllAuthenticationTokens($entityProviderSys, $superAdmin, $revokeServiceSys);
        $requestSys = $this->createMock(Request::class);
        $requestSys->method('getRouteParam')->with('id')->willReturn('system');

        $thrownSys = false;

        try {
            $actionSys->process($requestSys);
        } catch (Forbidden) {
            $thrownSys = true;
        }

        $this->assertTrue($thrownSys, 'System user tokens must never be revocable via API.');

        // 4. Super-admin targeting super-admin -> Allowed.
        $entityProviderOk = $this->createMock(EntityProvider::class);
        $entityProviderOk->method('getByClass')->with(User::class, 'super-1')->willReturn($superAdmin);
        $revokeServiceOk = $this->createMock(RevokeAuthenticationTokensService::class);
        $revokeServiceOk->expects($this->once())->method('revokeAll')->with('super-1');

        $actionOk = new PostRevokeAllAuthenticationTokens($entityProviderOk, $superAdmin, $revokeServiceOk);
        $requestOk = $this->createMock(Request::class);
        $requestOk->method('getRouteParam')->with('id')->willReturn('super-1');

        $response = $actionOk->process($requestOk);
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testEntryPointChangePasswordRejectsUntrimmedTokenAndExpiredRequest(): void
    {
        $config = $this->createMock(Config::class);
        $configProvider = new ConfigProvider($config);
        $recoveryService = $this->createRecoveryService(config: $config);

        // 1. Untrimmed / whitespace-padded token -> BadRequest.
        foreach ([null, '', '   ', 'token-1 ', ' token-1'] as $badId) {
            $em = $this->createMock(EntityManager::class);
            $em->expects($this->never())->method('getRDBRepositoryByClass');
            $renderer = $this->createMock(ActionRenderer::class);
            $renderer->expects($this->never())->method('write');

            $entryPoint = new ChangePassword($em, $renderer, $configProvider, $recoveryService);
            $request = $this->createMock(Request::class);
            $request->method('getQueryParam')->with('id')->willReturn($badId);
            $response = $this->createMock(Response::class);

            $thrown = false;

            try {
                $entryPoint->run($request, $response);
            } catch (BadRequest) {
                $thrown = true;
            }

            $this->assertTrue($thrown, "Expected BadRequest in ChangePassword entry point for id: " . json_encode($badId));
        }

        // 2. Expired request -> removed and rendered with notFound=true.
        $expiredAt = DateTime::createNow()->modify('-5 days')->toString();
        $expiredEntity = $this->createPasswordChangeRequestMock('id-exp', 'u1', 'expired-token', $expiredAt);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($expiredEntity);

        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')->willReturn($selectBuilder);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(PasswordChangeRequest::class)->willReturn($pcrRepo);
        $em->expects($this->once())->method('removeEntity')->with($expiredEntity);

        $capturedNotFound = null;
        $renderer = $this->createMock(ActionRenderer::class);
        $renderer->expects($this->once())
            ->method('write')
            ->willReturnCallback(function (Response $res, ActionRendererParams $params) use (&$capturedNotFound): void {
                $data = $params->getData();
                $capturedNotFound = $data['notFound'] ?? null;
            });

        $entryPoint = new ChangePassword($em, $renderer, $configProvider, $recoveryService);
        $request = $this->createMock(Request::class);
        $request->method('getQueryParam')->with('id')->willReturn('expired-token');
        $response = $this->createMock(Response::class);

        $entryPoint->run($request, $response);

        $this->assertTrue($capturedNotFound, 'Expired request must be reported as notFound=true.');
    }

    public function testEntryPointChangePasswordAcceptsValidUnexpiredToken(): void
    {
        $config = $this->createMock(Config::class);
        $configProvider = new ConfigProvider($config);
        $recoveryService = $this->createRecoveryService(config: $config);

        $validEntity = $this->createPasswordChangeRequestMock(
            'id-valid',
            'u1',
            'valid-active-token',
            DateTime::createNow()->toString()
        );

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($validEntity);

        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')
            ->with([PasswordChangeRequest::FIELD_REQUEST_ID => 'valid-active-token'])
            ->willReturn($selectBuilder);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(PasswordChangeRequest::class)->willReturn($pcrRepo);
        $em->expects($this->never())->method('removeEntity');

        $capturedData = null;
        $renderer = $this->createMock(ActionRenderer::class);
        $renderer->expects($this->once())
            ->method('write')
            ->willReturnCallback(function (Response $res, ActionRendererParams $params) use (&$capturedData): void {
                $capturedData = $params->getData();
            });

        $entryPoint = new ChangePassword($em, $renderer, $configProvider, $recoveryService);
        $request = $this->createMock(Request::class);
        $request->method('getQueryParam')->with('id')->willReturn('valid-active-token');
        $response = $this->createMock(Response::class);

        $entryPoint->run($request, $response);

        $this->assertIsArray($capturedData);
        $this->assertFalse($capturedData['notFound'] ?? null, 'Valid unexpired token must report notFound=false.');
        $this->assertSame('valid-active-token', $capturedData['id'] ?? null);
    }

    /**
     * @return stdClass[]
     */
    private function getInvalidIdBodies(): array
    {
        return [
            new stdClass(),
            (object) ['id' => null],
            (object) ['id' => ''],
            (object) ['id' => '   '],
            (object) ['id' => 'user-1 '],
            (object) ['id' => ' user-1'],
            (object) ['id' => ['user-1']],
            (object) ['id' => 12345],
            (object) ['id' => true],
        ];
    }

    private function assertChangePasswordByRecoveryForbiddenForUser(User $targetUser): void
    {
        $requestEntity = $this->createPasswordChangeRequestMock(
            'req-1',
            $targetUser->getId(),
            'valid-token',
            DateTime::createNow()->toString()
        );

        $pcrSelect = $this->createMock(RDBSelectBuilder::class);
        $pcrSelect->method('forUpdate')->willReturnSelf();
        $pcrSelect->method('findOne')->willReturn($requestEntity);

        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')->willReturn($pcrSelect);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with($targetUser->getId())->willReturn($targetUser);

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getTransactionManager')->willReturn($transactionManager);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(fn (string $class) => match ($class) {
                PasswordChangeRequest::class => $pcrRepo,
                User::class => $userRepo,
                default => $this->createMock(RDBRepository::class),
            });
        $entityManager->method('getRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $entityManager->expects($this->never())->method('saveEntity');

        $revokeService = $this->createMock(RevokeAuthenticationTokensService::class);
        $revokeService->expects($this->never())->method('revokeAll');

        $recoveryService = $this->createRecoveryService(entityManager: $entityManager);
        $currentUser = $targetUser->isSuperAdmin()
            ? $this->createUserMock('super-actor', User::TYPE_SUPER_ADMIN, true)
            : $this->createUserMock('system', User::TYPE_SYSTEM, true);

        $passwordService = $this->createPasswordService(
            currentUser: $currentUser,
            entityManager: $entityManager,
            recoveryService: $recoveryService,
            revokeService: $revokeService,
        );

        $thrown = false;

        try {
            $passwordService->changePasswordByRecovery('valid-token', 'StrongPass123!');
        } catch (Forbidden) {
            $thrown = true;
        }

        $this->assertTrue(
            $thrown,
            "Expected Forbidden for changePasswordByRecovery on user {$targetUser->getId()} ({$targetUser->getType()})"
        );
    }

    /**
     * @return User&MockObject
     */
    private function createUserMock(string $id, string $type, bool $isActive): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('getType')->willReturn($type);
        $user->method('isActive')->willReturn($isActive);
        $user->method('isRegular')->willReturn($type === User::TYPE_REGULAR);
        $user->method('isPortal')->willReturn($type === User::TYPE_PORTAL);
        $user->method('isApi')->willReturn($type === User::TYPE_API);
        $user->method('isSystem')->willReturn($type === User::TYPE_SYSTEM);
        $user->method('isSuperAdmin')->willReturn($type === User::TYPE_SUPER_ADMIN);
        $user->method('isAdmin')->willReturn(
            in_array($type, [User::TYPE_ADMIN, User::TYPE_SYSTEM, User::TYPE_SUPER_ADMIN], true)
        );
        $user->method('isEffectiveAdmin')->willReturn(
            in_array($type, [User::TYPE_ADMIN, User::TYPE_SYSTEM, User::TYPE_SUPER_ADMIN], true)
        );
        $user->method('getPassword')->willReturn('hashed-password');

        return $user;
    }

    /**
     * @return PasswordChangeRequest&MockObject
     */
    private function createPasswordChangeRequestMock(
        string $id,
        string $userId,
        string $requestId,
        ?string $createdAt = null,
        ?string $url = null,
    ): PasswordChangeRequest {
        $createdAt ??= DateTime::createNow()->toString();

        $entity = $this->createMock(PasswordChangeRequest::class);
        $entity->method('getId')->willReturn($id);
        $entity->method('getUserId')->willReturn($userId);
        $entity->method('getRequestId')->willReturn($requestId);
        $entity->method('getUrl')->willReturn($url);
        $entity->method('setUserId')->willReturnSelf();
        $entity->method('setRequestId')->willReturnSelf();
        $entity->method('setUrl')->willReturnSelf();
        $entity->method('get')->willReturnCallback(fn (string $attr) => match ($attr) {
            Field::CREATED_AT => $createdAt,
            PasswordChangeRequest::FIELD_REQUEST_ID => $requestId,
            PasswordChangeRequest::ATTR_USER_ID => $userId,
            default => null,
        });

        return $entity;
    }

    /**
     * @return Email&MockObject
     */
    private function createEmailMock(): Email
    {
        $email = $this->createMock(Email::class);
        $email->method('setSubject')->willReturnSelf();
        $email->method('setBody')->willReturnSelf();
        $email->method('addToAddress')->willReturnSelf();

        return $email;
    }

    private function createRecoveryService(
        ?EntityManager $entityManager = null,
        ?Config $config = null,
        ?EmailSender $emailSender = null,
        ?ApplicationState $applicationState = null,
        ?UrlValidator $urlValidator = null,
    ): RecoveryService {
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturn('rendered');

        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->method('create')->willReturn($htmlizer);

        $templateFileManager = $this->createMock(TemplateFileManager::class);
        $templateFileManager->method('getTemplate')->willReturn('tpl');

        $jobScheduler = $this->createMock(JobScheduler::class);
        $jobScheduler->method('setClassName')->willReturnSelf();
        $jobScheduler->method('setData')->willReturnSelf();
        $jobScheduler->method('setTime')->willReturnSelf();
        $jobScheduler->method('setQueue')->willReturnSelf();

        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->method('create')->willReturn($jobScheduler);

        $authMethodProvider = $this->createMock(AuthenticationMethodProvider::class);
        $authMethodProvider->method('get')->willReturn(EspoLogin::NAME);

        $appConfig = $this->createMock(ApplicationConfig::class);
        $appConfig->method('getSiteUrl')->willReturn('https://my-site.com/');

        return new RecoveryService(
            $entityManager ?? $this->createMock(EntityManager::class),
            $config ?? $this->createMock(Config::class),
            $emailSender ?? $this->createMock(EmailSender::class),
            $htmlizerFactory,
            $templateFileManager,
            $this->createMock(Log::class),
            $jobSchedulerFactory,
            $applicationState ?? $this->createMock(ApplicationState::class),
            $authMethodProvider,
            $urlValidator ?? $this->createMock(UrlValidator::class),
            $appConfig,
        );
    }

    private function createPasswordService(
        User $currentUser,
        ?ServiceContainer $serviceContainer = null,
        ?EmailSender $emailSender = null,
        ?Config $config = null,
        ?PasswordSender $passwordSender = null,
        ?PasswordHash $passwordHash = null,
        ?EntityManager $entityManager = null,
        ?RecoveryService $recoveryService = null,
        ?RevokeAuthenticationTokensService $revokeService = null,
    ): PasswordService {
        $generator = $this->createMock(Generator::class);
        $generator->method('generate')->willReturn('GeneratedPass123!');

        if ($passwordHash === null) {
            $defaultHash = $this->createMock(PasswordHash::class);
            $defaultHash->method('hash')->willReturn('hashed-new-pass');
            $hash = $defaultHash;
        } else {
            $hash = $passwordHash;
        }

        $fieldValidationManager = $this->createMock(FieldValidationManager::class);
        $fieldValidationManager->method('check')->willReturn(true);

        $checker = $this->createMock(Checker::class);
        $checker->method('checkStrength')->willReturn(true);

        $authMethodProvider = $this->createMock(AuthenticationMethodProvider::class);
        $authMethodProvider->method('get')->willReturn(EspoLogin::NAME);

        return new PasswordService(
            $currentUser,
            $serviceContainer ?? $this->createMock(ServiceContainer::class),
            $emailSender ?? $this->createMock(EmailSender::class),
            $config ?? $this->createMock(Config::class),
            $generator,
            $passwordSender ?? $this->createMock(PasswordSender::class),
            $hash,
            $entityManager ?? $this->createMock(EntityManager::class),
            $recoveryService ?? $this->createMock(RecoveryService::class),
            $fieldValidationManager,
            $checker,
            $authMethodProvider,
            $this->createMock(ApplicationState::class),
            $revokeService ?? $this->createMock(RevokeAuthenticationTokensService::class),
        );
    }
}
