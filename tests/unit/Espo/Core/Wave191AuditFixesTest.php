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

namespace tests\unit\Espo\Core;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\ApplicationState;
use Espo\Core\Authentication\Logins\Espo as EspoLogin;
use Espo\Core\Authentication\Util\MethodProvider as AuthenticationMethodProvider;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Field\Link;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobScheduler;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Sender as MailSender;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Converter as WhereConverter;
use Espo\Core\Select\Where\ConverterFactory as WhereConverterFactory;
use Espo\Core\Utils\Client\ActionRenderer;
use Espo\Core\Utils\Client\ActionRenderer\Params as ActionRendererParams;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Core\WebSocket\Submission;
use Espo\Entities\Email;
use Espo\Entities\GroupEmailFolder;
use Espo\Entities\Notification;
use Espo\Entities\PasswordChangeRequest;
use Espo\Entities\User;
use Espo\EntryPoints\ChangePassword;
use Espo\Modules\Crm\Entities\Lead;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Tools\Activities\Upcoming\Params as UpcomingParams;
use Espo\Modules\Crm\Tools\Activities\UpcomingService;
use Espo\Modules\Crm\Tools\Lead\Convert\Params as ConvertParams;
use Espo\Modules\Crm\Tools\Lead\Convert\Values as ConvertValues;
use Espo\Modules\Crm\Tools\Lead\ConvertService;
use Espo\ORM\Defs;
use Espo\ORM\Defs\AttributeDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\WhereClause;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Query\Union;
use Espo\ORM\Query\UnionBuilder;
use Espo\ORM\Query\UpdateBuilder;
use Espo\ORM\QueryBuilder as OrmQueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Email\Folder;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Email\InboxService;
use Espo\Tools\Stream\Service as StreamService;
use Espo\Tools\UserSecurity\Password\ConfigProvider;
use Espo\Tools\UserSecurity\Password\Recovery\UrlValidator;
use Espo\Tools\UserSecurity\Password\RecoveryService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

/**
 * Wave #191: Closure of ALL 7 findings from QA [16:01] Wave #189 red-team report
 * (HIGH-1/HIGH-2 RecoveryService & ChangePassword EntryPoint, MEDIUM-1 UpcomingService Page 2/maxSize=0/stall,
 * MEDIUM-2/MEDIUM-3/LOW-1 InboxService, ConvertService soft-deleted Lead, and real EntityDefs/moveToTrash/Conflict coverage).
 */
class Wave191AuditFixesTest extends TestCase
{
    public function testRecoveryServiceRequestReplacesExpiredExistingRequestInsteadOf30DayDoSLockout(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isActive')->willReturn(true);
        $user->method('isRegular')->willReturn(true);
        $user->method('isAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(false);
        $user->method('isApi')->willReturn(false);
        $user->method('isSystem')->willReturn(false);
        $user->method('isSuperAdmin')->willReturn(false);

        $expiredRequest = $this->createMock(PasswordChangeRequest::class);
        $expiredRequest->method('getId')->willReturn('pcr-old');
        $expiredRequest->method('getRequestId')->willReturn('r_oldexpiredtoken');
        $expiredRequest->method('getUserId')->willReturn('u-1');
        // 10 days old -> definitely expired!
        $expiredRequest->method('get')->with('createdAt')->willReturn(gmdate('Y-m-d H:i:s', time() - 86400 * 10));

        $capturedNewRequestId = null;
        $newRequest = $this->createMock(PasswordChangeRequest::class);
        $newRequest->method('getId')->willReturn('pcr-new');
        $newRequest->method('setUserId')->willReturnSelf();
        $newRequest->method('setRequestId')->willReturnCallback(static function (string $id) use (&$capturedNewRequestId, $newRequest): PasswordChangeRequest {
            $capturedNewRequestId = $id;

            return $newRequest;
        });
        $newRequest->method('getRequestId')->willReturnCallback(static fn (): string => $capturedNewRequestId ?? 'r_new');
        $newRequest->method('setUrl')->willReturnSelf();

        $userFindSb = $this->createMock(RDBSelectBuilder::class);
        $userFindSb->method('findOne')->willReturn($user);
        $userLockSb = $this->createMock(RDBSelectBuilder::class);
        $userLockSb->method('where')->willReturnSelf();
        $userLockSb->method('forUpdate')->willReturnSelf();
        $userLockSb->method('findOne')->willReturn($user);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->willReturn($userFindSb);
        $userRepo->method('select')->willReturn($userLockSb);

        $pcrSb = $this->createMock(RDBSelectBuilder::class);
        $pcrSb->method('where')->willReturnSelf();
        $pcrSb->method('order')->willReturnSelf();
        $pcrSb->method('forUpdate')->willReturnSelf();
        $pcrSb->method('findOne')->willReturn($expiredRequest);
        $pcrSb->method('find')->willReturn(new EntityCollection([$expiredRequest], PasswordChangeRequest::ENTITY_TYPE));

        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')->willReturn($pcrSb);
        $pcrRepo->method('getNew')->willReturn($newRequest);

        $email = $this->createMock(Email::class);
        $email->method('setSubject')->willReturnSelf();
        $email->method('setBody')->willReturnSelf();
        $email->method('addToAddress')->willReturnSelf();
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($email);

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('run')->willReturnCallback(static fn (callable $fn): mixed => $fn());

        $removedOld = false;
        $savedNew = false;
        $em = $this->createMock(CoreEntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [PasswordChangeRequest::class, $pcrRepo],
            [Email::class, $emailRepo],
        ]);
        $em->method('removeEntity')->willReturnCallback(static function (mixed $entity) use ($expiredRequest, &$removedOld): void {
            if ($entity === $expiredRequest) {
                $removedOld = true;
            }
        });
        $em->method('saveEntity')->willReturnCallback(static function (mixed $entity) use ($newRequest, &$savedNew): void {
            if ($entity === $newRequest) {
                $savedNew = true;
            }
        });

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            'passwordRecoveryDisabled' => false,
            'passwordRecoveryNoExposure' => false,
            'passwordRecoveryRequestLifetime' => '3 hours',
            'passwordChangeRequestNewUserLifetime' => '2 days',
            'passwordChangeRequestExistingUserLifetime' => '2 days',
            'passwordRecoveryRequestDelay' => 0,
            default => null,
        });

        $mailSender = $this->createMock(MailSender::class);
        $mailSender->method('withoutInlineAttachments')->willReturnSelf();
        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('hasSystemSmtp')->willReturn(true);
        $emailSender->method('create')->willReturn($mailSender);

        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturn('rendered');
        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->method('create')->willReturn($htmlizer);

        $tplManager = $this->createMock(TemplateFileManager::class);
        $tplManager->method('getTemplate')->willReturn('tpl');

        $jobScheduler = $this->createMock(JobScheduler::class);
        $jobScheduler->method('setClassName')->willReturnSelf();
        $jobScheduler->method('setData')->willReturnSelf();
        $jobScheduler->method('setTime')->willReturnSelf();
        $jobScheduler->method('setQueue')->willReturnSelf();
        $jobSchedulerFactory = $this->createMock(JobSchedulerFactory::class);
        $jobSchedulerFactory->method('create')->willReturn($jobScheduler);

        $authMethod = $this->createMock(AuthenticationMethodProvider::class);
        $authMethod->method('get')->willReturn(EspoLogin::NAME);

        $appConfig = $this->createMock(ApplicationConfig::class);
        $appConfig->method('getSiteUrl')->willReturn('https://crm.example.test');

        $svc = new RecoveryService(
            $em,
            $config,
            $emailSender,
            $htmlizerFactory,
            $tplManager,
            $this->createMock(Log::class),
            $jobSchedulerFactory,
            $this->createMock(ApplicationState::class),
            $authMethod,
            $this->createMock(UrlValidator::class),
            $appConfig,
        );

        $threwAlreadySent = false;
        $result = false;
        try {
            $result = $svc->request('user@example.test', 'u1', null);
        } catch (\Throwable) {
            $threwAlreadySent = true;
        }

        $this->assertFalse(
            $threwAlreadySent,
            'QA HIGH-1: RecoveryService::request() must replace an expired existing request instead of throwing Already-Sent (30-day DoS).'
        );
        $this->assertTrue($result);
        $this->assertTrue($removedOld, 'QA HIGH-1: Expired existing request must be removed.');
        $this->assertTrue($savedNew, 'QA HIGH-1: Fresh request must be saved.');
        $this->assertIsString($capturedNewRequestId);
        $this->assertStringStartsWith(
            'r_',
            $capturedNewRequestId,
            'QA HIGH-2: Self-service recovery requestId must use r_ prefix for exact recovery lifetime enforcement.'
        );
    }

    public function testRecoveryServiceEnforcesPrefixSpecificLifetimeFailClosedAndEntryPointRejectsExpired(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(static fn (string $k): mixed => match ($k) {
            'passwordRecoveryRequestLifetime' => '15 minutes',
            'passwordChangeRequestNewUserLifetime' => '2 days',
            'passwordChangeRequestExistingUserLifetime' => '2 days',
            default => null,
        });

        $em = $this->createMock(CoreEntityManager::class);
        $svc = new RecoveryService(
            $em,
            $config,
            $this->createMock(EmailSender::class),
            $this->createMock(HtmlizerFactory::class),
            $this->createMock(TemplateFileManager::class),
            $this->createMock(Log::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(AuthenticationMethodProvider::class),
            $this->createMock(UrlValidator::class),
            $this->createMock(ApplicationConfig::class),
        );

        // 1. Self-service request ('r_...') created 4 hours ago MUST expire when recovery lifetime is 15 minutes
        //    (previously amplified 16x/192x to 2 days!).
        $self4h = $this->createMock(PasswordChangeRequest::class);
        $self4h->method('getRequestId')->willReturn('r_abcdef123456');
        $self4h->method('get')->with('createdAt')->willReturn(gmdate('Y-m-d H:i:s', time() - 4 * 3600));
        $this->assertTrue(
            $svc->isRequestExpired($self4h),
            'QA HIGH-2: Self-service r_ request 4h old must expire under 15-minute passwordRecoveryRequestLifetime.'
        );

        // 2. New-user welcome link ('n_...') created 4 hours ago MUST remain valid under 2-day new-user lifetime.
        $new4h = $this->createMock(PasswordChangeRequest::class);
        $new4h->method('getRequestId')->willReturn('n_abcdef123456');
        $new4h->method('get')->with('createdAt')->willReturn(gmdate('Y-m-d H:i:s', time() - 4 * 3600));
        $this->assertFalse(
            $svc->isRequestExpired($new4h),
            'QA HIGH-2: New-user n_ request 4h old must remain valid under 2-day passwordChangeRequestNewUserLifetime.'
        );

        // 3. Null / corrupt createdAt MUST fail closed (expired = true).
        $nullCreated = $this->createMock(PasswordChangeRequest::class);
        $nullCreated->method('getRequestId')->willReturn('r_nullcreated');
        $nullCreated->method('get')->with('createdAt')->willReturn(null);
        $this->assertTrue(
            $svc->isRequestExpired($nullCreated),
            'QA HIGH-2: Null createdAt must fail closed as expired.'
        );

        // 4. Empty/unparseable lifetime config MUST fail closed (expired = true).
        $emptyConfig = $this->createMock(Config::class);
        $emptyConfig->method('get')->willReturn('');
        $svcEmpty = new RecoveryService(
            $em,
            $emptyConfig,
            $this->createMock(EmailSender::class),
            $this->createMock(HtmlizerFactory::class),
            $this->createMock(TemplateFileManager::class),
            $this->createMock(Log::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(AuthenticationMethodProvider::class),
            $this->createMock(UrlValidator::class),
            $this->createMock(ApplicationConfig::class),
        );
        $freshReq = $this->createMock(PasswordChangeRequest::class);
        $freshReq->method('getRequestId')->willReturn('r_fresh');
        $freshReq->method('get')->with('createdAt')->willReturn(gmdate('Y-m-d H:i:s'));
        $this->assertTrue(
            $svcEmpty->isRequestExpired($freshReq),
            'QA HIGH-2: Empty lifetime configuration must fail closed as expired.'
        );

        // 5. EntryPoints\ChangePassword must render notFound=true for an expired request.
        $pcrSb = $this->createMock(RDBSelectBuilder::class);
        $pcrSb->method('where')->willReturnSelf();
        $pcrSb->method('findOne')->willReturn($self4h);
        $pcrRepo = $this->createMock(RDBRepository::class);
        $pcrRepo->method('where')->willReturn($pcrSb);

        $epEm = $this->createMock(CoreEntityManager::class);
        $epEm->method('getRDBRepositoryByClass')->willReturnMap([
            [PasswordChangeRequest::class, $pcrRepo],
        ]);

        $epRecovery = $this->createMock(RecoveryService::class);
        $epRecovery->method('getRequest')->with('r_abcdef123456')->willThrowException(new NotFound('Expired'));

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->with(RecoveryService::class)->willReturn($epRecovery);

        $capturedNotFound = null;
        $renderer = $this->createMock(ActionRenderer::class);
        $renderer->method('write')->willReturnCallback(static function (Response $res, ActionRendererParams $params) use (&$capturedNotFound): void {
            $capturedNotFound = $params->getData()['notFound'] ?? null;
        });

        $req = $this->createMock(Request::class);
        $req->method('getQueryParam')->with('id')->willReturn('r_abcdef123456');

        $ep = new ChangePassword($epEm, $renderer, $this->createMock(ConfigProvider::class));
        if (method_exists($ep, 'setInjectableFactory')) {
            $ep->setInjectableFactory($injectableFactory);
        }
        $ep->run($req, $this->createMock(Response::class));

        $this->assertTrue(
            $capturedNotFound,
            'QA HIGH-2: EntryPoints\\ChangePassword must render notFound=true for expired/disabled recovery requests.'
        );
    }

    public function testUpcomingServicePage2NoDuplicateOrSkipZeroMaxSizeNoCountLeakAndNoEmptyHasMoreStall(): void
    {
        $buildUpcoming = function (array $allSqlRows, array $entities, array $deniedIds): UpcomingService {
            $targetUser = $this->createMock(User::class);
            $targetUser->method('getId')->willReturn('u-target');

            $targetSelect = $this->createMock(SelectBuilder::class);
            $targetSelect->method('from')->willReturnSelf();
            $targetSelect->method('forUser')->willReturnSelf();
            $targetSelect->method('withBoolFilter')->willReturnSelf();
            $targetSelect->method('withPrimaryFilter')->willReturnSelf();
            $targetSelect->method('build')->willReturn(Select::fromRaw(['from' => Meeting::ENTITY_TYPE]));

            $callerOrmBuilder = new OrmSelectBuilder();
            $callerOrmBuilder->from(Meeting::ENTITY_TYPE);

            $callerSelect = $this->createMock(SelectBuilder::class);
            $callerSelect->method('from')->willReturnSelf();
            $callerSelect->method('clone')->willReturnSelf();
            $callerSelect->method('withStrictAccessControl')->willReturnSelf();
            $callerSelect->method('buildQueryBuilder')->willReturn($callerOrmBuilder);

            $sbf = $this->createMock(SelectBuilderFactory::class);
            $sbf->method('create')->willReturnCallback(static function () use ($targetSelect, $callerSelect): SelectBuilder {
                static $i = 0;

                return ($i++ % 2 === 0) ? $targetSelect : $callerSelect;
            });

            $curOffset = 0;
            $curLimit = 10;
            $unionBuilder = $this->createMock(UnionBuilder::class);
            $unionBuilder->method('query')->willReturnSelf();
            $unionBuilder->method('order')->willReturnSelf();
            $unionBuilder->method('limit')->willReturnCallback(
                static function (int $offset, ?int $limit) use (&$curOffset, &$curLimit, $unionBuilder): UnionBuilder {
                    $curOffset = $offset;
                    $curLimit = $limit ?? 100;

                    return $unionBuilder;
                }
            );
            $unionBuilder->method('build')->willReturnCallback(
                static fn (): Union => Union::fromRaw([
                    'queries' => [Select::fromRaw(['from' => Meeting::ENTITY_TYPE])],
                    'offset' => $curOffset,
                    'limit' => $curLimit,
                ])
            );

            $countSb = $this->createMock(OrmSelectBuilder::class);
            $countSb->method('fromQuery')->willReturnSelf();
            $countSb->method('select')->willReturnSelf();
            $countSb->method('build')->willReturn(Select::fromRaw(['from' => Meeting::ENTITY_TYPE]));

            $ormQb = $this->createMock(OrmQueryBuilder::class);
            $ormQb->method('union')->willReturn($unionBuilder);
            $ormQb->method('select')->willReturn($countSb);

            $executor = $this->createMock(QueryExecutor::class);
            $executor->method('execute')->willReturnCallback(
                function (object $query) use ($allSqlRows): PDOStatement {
                    $sth = $this->createMock(PDOStatement::class);
                    if ($query instanceof Select) {
                        $sth->method('fetch')->with(PDO::FETCH_ASSOC)->willReturn(['count' => count($allSqlRows)]);

                        return $sth;
                    }
                    if ($query instanceof Union) {
                        $raw = $query->getRaw();
                        $slice = array_slice($allSqlRows, (int) ($raw['offset'] ?? 0), (int) ($raw['limit'] ?? 10));
                        $sth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn($slice);

                        return $sth;
                    }

                    return $sth;
                }
            );

            $em = $this->createMock(EntityManager::class);
            $em->method('getEntityById')->willReturnCallback(static function (string $type, string $id) use ($targetUser, $entities): mixed {
                if ($type === User::ENTITY_TYPE) {
                    return $targetUser;
                }

                return $entities[$id] ?? null;
            });
            $em->method('getQueryBuilder')->willReturn($ormQb);
            $em->method('getQueryExecutor')->willReturn($executor);

            $acl = $this->createMock(Acl::class);
            $acl->method('checkUserPermission')->willReturn(true);
            $acl->method('checkScope')->willReturn(true);
            $acl->method('checkLink')->willReturn(true);
            $acl->method('checkField')->willReturn(true);
            $acl->method('tryCheck')->willReturnCallback(
                static fn (mixed $s): bool => !($s instanceof Entity && in_array($s->getId(), $deniedIds, true))
            );

            $metadata = $this->createMock(Metadata::class);
            $metadata->method('get')->willReturnCallback(static fn (mixed $path): mixed => match ($path) {
                ['scopes', Meeting::ENTITY_TYPE, 'activity'] => true,
                ['scopes', Meeting::ENTITY_TYPE, 'activityStatusList'] => ['Planned'],
                ['entityDefs', Meeting::ENTITY_TYPE, 'fields', 'dateStart'] => ['type' => 'datetime'],
                ['entityDefs', Meeting::ENTITY_TYPE, 'fields', 'dateEnd'] => ['type' => 'datetime'],
                ['entityDefs', Meeting::ENTITY_TYPE, 'fields', 'dateStart', 'type'] => ['type' => 'datetime'],
                ['entityDefs', Meeting::ENTITY_TYPE, 'fields', 'dateEnd', 'type'] => ['type' => 'datetime'],
                default => null,
            });

            $serviceContainer = $this->createMock(ServiceContainer::class);
            $serviceContainer->method('get')->willReturn($this->createMock(RecordService::class));

            $config = $this->createMock(Config::class);
            $config->method('get')->willReturn([Meeting::ENTITY_TYPE]);

            $converter = $this->createMock(WhereConverter::class);
            $converter->method('convert')->willReturn(WhereClause::fromRaw([]));
            $wcf = $this->createMock(WhereConverterFactory::class);
            $wcf->method('create')->willReturn($converter);

            return new UpcomingService(
                $wcf,
                $sbf,
                $config,
                $metadata,
                $acl,
                $em,
                $serviceContainer,
                $this->createMock(ApplicationConfig::class),
            );
        };

        $makeMeeting = function (string $id): CoreEntity {
            $m = $this->createMock(CoreEntity::class);
            $m->method('getId')->willReturn($id);
            $m->method('hasLinkParentField')->willReturn(false);

            return $m;
        };

        // Scenario A: [denied-1, denied-2, ok-1, ok-2, ok-3] with maxSize=2.
        $idsA = ['d-1', 'd-2', 'ok-1', 'ok-2', 'ok-3'];
        $rowsA = array_map(static fn (string $id): array => ['entityType' => Meeting::ENTITY_TYPE, 'id' => $id], $idsA);
        $entitiesA = [];
        foreach ($idsA as $id) {
            $entitiesA[$id] = $makeMeeting($id);
        }

        $svcA = $buildUpcoming($rowsA, $entitiesA, ['d-1', 'd-2']);
        $page2 = $svcA->get('u-target', new UpcomingParams(offset: 2, maxSize: 2, futureDays: 3, entityTypeList: [Meeting::ENTITY_TYPE]));
        $page2Ids = [];
        foreach ($page2->getCollection() as $item) {
            $page2Ids[] = $item->getId();
        }
        $this->assertSame(
            ['ok-3'],
            $page2Ids,
            'QA MEDIUM-1: Page 2 (offset=2, maxSize=2) after 2 denied rows must return [ok-3] with zero duplicates and zero unreachable rows.'
        );
        $this->assertSame(
            3,
            $page2->getTotal(),
            'QA MEDIUM-1: Page 2 reaching end must return exact readable total (3), never leaking denied rows (5).'
        );

        // Scenario B: maxSize=0 must NOT leak raw SQL total (5) across denied rows.
        $zeroPage = $svcA->get('u-target', new UpcomingParams(offset: 0, maxSize: 0, futureDays: 3, entityTypeList: [Meeting::ENTITY_TYPE]));
        $this->assertSame(0, count($zeroPage->getCollection()));
        $this->assertSame(
            3,
            $zeroPage->getTotal(),
            'QA MEDIUM-1: maxSize=0 must not bypass tryCheck() and leak raw SQL count (5).'
        );

        // Scenario C: 600 denied rows exhausting scan budget must return list=[], total=0 (NEVER total=-1 stall).
        $rowsC = [];
        $entitiesC = [];
        $deniedC = [];
        for ($i = 1; $i <= 600; $i++) {
            $id = 'deny-' . $i;
            $rowsC[] = ['entityType' => Meeting::ENTITY_TYPE, 'id' => $id];
            $entitiesC[$id] = $makeMeeting($id);
            $deniedC[] = $id;
        }
        $svcC = $buildUpcoming($rowsC, $entitiesC, $deniedC);
        $stallPage = $svcC->get('u-target', new UpcomingParams(offset: 0, maxSize: 2, futureDays: 3, entityTypeList: [Meeting::ENTITY_TYPE]));
        $this->assertSame(0, count($stallPage->getCollection()));
        $this->assertSame(
            0,
            $stallPage->getTotal(),
            'QA MEDIUM-1: Exhausting scan budget with 0 readable rows must return total=0, never list=[], total=-1 stall.'
        );
    }

    public function testInboxServiceDoesNotLockVictimGroupEmailFoldersBeforeEmailAclAndCoversRealEntityDefs(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-low');
        $user->method('isPortal')->willReturn(false);

        $victimEmail = $this->createMock(Email::class);
        $victimEmail->method('getId')->willReturn('em-victim');
        $victimEmail->method('getGroupFolder')->willReturn(Link::create('gf-victim'));

        $emailSb = $this->createMock(RDBSelectBuilder::class);
        $emailSb->method('select')->willReturnSelf();
        $emailSb->method('where')->willReturnSelf();
        $emailSb->method('order')->willReturnSelf();
        $emailSb->method('forUpdate')->willReturnSelf();
        $emailSb->method('find')->willReturn(new EntityCollection([$victimEmail], Email::ENTITY_TYPE));

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('select')->willReturn($emailSb);
        $emailRepo->method('where')->willReturn($emailSb);

        // GroupEmailFolder repo MUST NEVER be queried or locked FOR SHARE for an unauthorized caller/email!
        $gfRepo = $this->createMock(RDBRepository::class);
        $gfRepo->expects($this->never())->method('select');
        $gfRepo->expects($this->never())->method('where');
        $gfRepo->expects($this->never())->method('forShare');

        // Exercise REAL EntityDefs metadata path (normal, notStorable, FOREIGN, select-param)!
        $attrId = $this->createMock(AttributeDefs::class);
        $attrId->method('isNotStorable')->willReturn(false);
        $attrId->method('getType')->willReturn(Entity::ID);
        $attrId->method('getParam')->with('select')->willReturn(null);
        $attrId->method('getName')->willReturn(Attribute::ID);

        $attrGroupFolderId = $this->createMock(AttributeDefs::class);
        $attrGroupFolderId->method('isNotStorable')->willReturn(false);
        $attrGroupFolderId->method('getType')->willReturn(Entity::FOREIGN_ID);
        $attrGroupFolderId->method('getParam')->with('select')->willReturn(null);
        $attrGroupFolderId->method('getName')->willReturn('groupFolderId');

        $attrForeign = $this->createMock(AttributeDefs::class);
        $attrForeign->method('isNotStorable')->willReturn(false);
        $attrForeign->method('getType')->willReturn(Entity::FOREIGN);
        $attrForeign->method('getParam')->with('select')->willReturn(null);
        $attrForeign->method('getName')->willReturn('groupFolderName');

        $attrNotStorable = $this->createMock(AttributeDefs::class);
        $attrNotStorable->method('isNotStorable')->willReturn(true);
        $attrNotStorable->method('getType')->willReturn(Entity::VARCHAR);
        $attrNotStorable->method('getParam')->with('select')->willReturn(null);
        $attrNotStorable->method('getName')->willReturn('computedVirtual');

        $attrSelectJoin = $this->createMock(AttributeDefs::class);
        $attrSelectJoin->method('isNotStorable')->willReturn(false);
        $attrSelectJoin->method('getType')->willReturn(Entity::VARCHAR);
        $attrSelectJoin->method('getParam')->with('select')->willReturn('someJoin.col');
        $attrSelectJoin->method('getName')->willReturn('joinedCol');

        $emailEntityDefs = $this->createMock(EntityDefs::class);
        $emailEntityDefs->method('getAttributeList')->willReturn([
            $attrId,
            $attrGroupFolderId,
            $attrForeign,
            $attrNotStorable,
            $attrSelectJoin,
        ]);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturnCallback(
            static fn (string $type): ?EntityDefs => $type === Email::ENTITY_TYPE ? $emailEntityDefs : null
        );

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('isStarted')->willReturn(false);
        $tm->method('run')->willReturnCallback(static fn (callable $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [Email::class, $emailRepo],
            [GroupEmailFolder::class, $gfRepo],
        ]);

        $acl = $this->createMock(AclManager::class);
        $acl->method('checkScope')->willReturnCallback(
            static fn (User $u, string $scope): bool => $scope === Email::ENTITY_TYPE
        );
        $acl->method('checkEntityRead')->willReturn(false);

        $svc = new InboxService(
            $user,
            $em,
            $acl,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $threwForbidden = false;
        try {
            $svc->moveToFolderIdList(['em-victim'], Folder::ARCHIVE);
        } catch (\Espo\Core\Exceptions\Forbidden) {
            $threwForbidden = true;
        }

        $this->assertTrue(
            $threwForbidden,
            'QA MEDIUM-2: Unauthorized caller must throw Forbidden without locking victim GroupEmailFolder FOR SHARE.'
        );
    }

    public function testInboxServiceReusesLockedGroupFolderInTxWithoutUnlockedSnapshotReadAndCoversMoveToTrashAndConflict(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $gfTarget = $this->createMock(GroupEmailFolder::class);
        $gfTarget->method('getId')->willReturn('gf-target');

        $email = $this->createMock(Email::class);
        $email->method('getId')->willReturn('em-1');
        $email->method('getGroupFolder')->willReturn(Link::create('gf-target'));
        $email->method('setGroupFolder')->willReturnSelf();
        $email->method('setGroupStatusFolder')->willReturnSelf();

        $emailSb = $this->createMock(RDBSelectBuilder::class);
        $emailSb->method('select')->willReturnSelf();
        $emailSb->method('where')->willReturnSelf();
        $emailSb->method('order')->willReturnSelf();
        $emailSb->method('forUpdate')->willReturnSelf();
        $emailSb->method('find')->willReturn(new EntityCollection([$email], Email::ENTITY_TYPE));

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('select')->willReturn($emailSb);
        $emailRepo->method('where')->willReturn($emailSb);

        $gfSb = $this->createMock(RDBSelectBuilder::class);
        $gfSb->method('select')->willReturnSelf();
        $gfSb->method('where')->willReturnSelf();
        $gfSb->method('order')->willReturnSelf();
        $gfSb->method('forShare')->willReturnSelf();
        $gfSb->method('find')->willReturn(new EntityCollection([$gfTarget], GroupEmailFolder::ENTITY_TYPE));

        $gfRepo = $this->createMock(RDBRepository::class);
        $gfRepo->method('select')->willReturn($gfSb);
        $gfRepo->method('where')->willReturn($gfSb);

        $updateBuilder = $this->createMock(UpdateBuilder::class);
        $updateBuilder->method('in')->willReturnSelf();
        $updateBuilder->method('set')->willReturnSelf();
        $updateBuilder->method('where')->willReturnSelf();
        $updateBuilder->method('build')->willReturn((new UpdateBuilder())->in(Email::RELATIONSHIP_EMAIL_USER)->set(['inArchive' => false])->build());
        $ormQb = $this->createMock(OrmQueryBuilder::class);
        $ormQb->method('update')->willReturn($updateBuilder);

        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturn(new PDOStatement());

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('isStarted')->willReturn(false);
        $tm->method('run')->willReturnCallback(static fn (callable $fn): mixed => $fn());

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn(null);

        // QA MEDIUM-3: Unlocked getEntityById(GroupEmailFolder) MUST NEVER be called when folder is already locked in tx!
        $em = $this->createMock(EntityManager::class);
        $em->expects($this->never())->method('getEntityById');
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getQueryBuilder')->willReturn($ormQb);
        $em->method('getQueryExecutor')->willReturn($executor);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [Email::class, $emailRepo],
            [GroupEmailFolder::class, $gfRepo],
        ]);

        $acl = $this->createMock(AclManager::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkEntityEdit')->willReturn(true);

        $svc = new InboxService(
            $user,
            $em,
            $acl,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $svc->moveToFolderIdList(['em-1'], 'group:gf-target');
        $svc->moveToFolderIdList(['em-1'], Folder::ARCHIVE);
        $svc->moveToTrash('em-1');

        // Also test nested-tx Conflict fail-fast when email shifts into an unlocked GroupEmailFolder concurrently!
        $emailNoFolder = $this->createMock(Email::class);
        $emailNoFolder->method('getId')->willReturn('em-shift');
        $emailNoFolder->method('getGroupFolder')->willReturn(null);

        $emailShifted = $this->createMock(Email::class);
        $emailShifted->method('getId')->willReturn('em-shift');
        $emailShifted->method('getGroupFolder')->willReturn(Link::create('gf-new-concurrent'));

        $emailShiftSb = $this->createMock(RDBSelectBuilder::class);
        $emailShiftSb->method('select')->willReturnSelf();
        $emailShiftSb->method('where')->willReturnSelf();
        $emailShiftSb->method('order')->willReturnSelf();
        $emailShiftSb->method('forUpdate')->willReturnSelf();
        $emailShiftSb->method('find')->willReturnOnConsecutiveCalls(
            new EntityCollection([$emailNoFolder], Email::ENTITY_TYPE),
            new EntityCollection([$emailShifted], Email::ENTITY_TYPE),
        );
        $emailShiftRepo = $this->createMock(RDBRepository::class);
        $emailShiftRepo->method('select')->willReturn($emailShiftSb);
        $emailShiftRepo->method('where')->willReturn($emailShiftSb);

        $nestedTm = $this->createMock(TransactionManager::class);
        $nestedTm->method('isStarted')->willReturn(true);
        $nestedTm->method('run')->willReturnCallback(static fn (callable $fn): mixed => $fn());

        $nestedEm = $this->createMock(EntityManager::class);
        $nestedEm->method('getTransactionManager')->willReturn($nestedTm);
        $nestedEm->method('getDefs')->willReturn($defs);
        $nestedEm->method('getRDBRepositoryByClass')->willReturnMap([
            [Email::class, $emailShiftRepo],
            [GroupEmailFolder::class, $gfRepo],
        ]);

        $nestedSvc = new InboxService(
            $user,
            $nestedEm,
            $acl,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Submission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $conflictThrown = false;
        try {
            $nestedSvc->moveToTrash('em-shift');
        } catch (Conflict) {
            $conflictThrown = true;
        }
        $this->assertTrue($conflictThrown, 'Nested-tx concurrent group-folder shift must fail fast with Conflict.');
    }

    public function testInboxServiceMarkAsReadRunsAtomicallyInTransactionWithPostCommitWebSocket(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $email = $this->createMock(Email::class);
        $email->method('getId')->willReturn('em-1');
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getById')->with('em-1')->willReturn($email);

        $notification = $this->createMock(Notification::class);
        $notifSb = $this->createMock(RDBSelectBuilder::class);
        $notifSb->method('where')->willReturnSelf();
        $notifSb->method('findOne')->willReturn($notification);
        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('where')->willReturn($notifSb);

        $inTx = false;
        $txRuns = 0;
        $updateInsideTx = false;
        $saveInsideTx = false;
        $wsOutsideTx = false;

        $updateBuilder = $this->createMock(UpdateBuilder::class);
        $updateBuilder->method('in')->willReturnSelf();
        $updateBuilder->method('set')->willReturnSelf();
        $updateBuilder->method('where')->willReturnSelf();
        $updateBuilder->method('build')->willReturn((new UpdateBuilder())->in(Email::RELATIONSHIP_EMAIL_USER)->set(['isRead' => true])->build());
        $ormQb = $this->createMock(OrmQueryBuilder::class);
        $ormQb->method('update')->willReturn($updateBuilder);

        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(static function () use (&$inTx, &$updateInsideTx): PDOStatement {
            if ($inTx) {
                $updateInsideTx = true;
            }

            return new PDOStatement();
        });

        $tm = $this->createMock(TransactionManager::class);
        $tm->method('isStarted')->willReturnCallback(static fn (): bool => $inTx);
        $tm->method('run')->willReturnCallback(static function (callable $fn) use (&$inTx, &$txRuns): mixed {
            $txRuns++;
            $inTx = true;
            try {
                return $fn();
            } finally {
                $inTx = false;
            }
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getQueryBuilder')->willReturn($ormQb);
        $em->method('getQueryExecutor')->willReturn($executor);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [Email::class, $emailRepo],
            [Notification::class, $notifRepo],
        ]);
        $em->method('saveEntity')->willReturnCallback(static function () use (&$inTx, &$saveInsideTx): void {
            if ($inTx) {
                $saveInsideTx = true;
            }
        });

        $ws = $this->createMock(Submission::class);
        $ws->method('submit')->willReturnCallback(static function () use (&$inTx, &$wsOutsideTx): void {
            if (!$inTx) {
                $wsOutsideTx = true;
            }
        });

        $acl = $this->createMock(AclManager::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);

        $svc = new InboxService(
            $user,
            $em,
            $acl,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $ws,
            $this->createMock(GroupFolderApplier::class),
        );

        $svc->markAsRead('em-1');

        $this->assertSame(1, $txRuns, 'QA LOW-1: markAsRead() must run inside TransactionManager::run().');
        $this->assertTrue($updateInsideTx, 'QA LOW-1: email_user UPDATE must run inside tx.');
        $this->assertTrue($saveInsideTx, 'QA LOW-1: Notification saveEntity must run inside tx.');
        $this->assertTrue($wsOutsideTx, 'QA LOW-1: WebSocket notification must be dispatched post-commit.');
    }

    public function testConvertServiceGetLeadRejectsSoftDeletedLeadWithNotFound(): void
    {
        $deletedLead = $this->createMock(Lead::class);
        $deletedLead->method('getId')->willReturn('lead-del');
        $deletedLead->method('get')->willReturnCallback(
            static fn (string $attr): mixed => $attr === Attribute::DELETED ? true : null
        );

        $leadRecordService = $this->createMock(RecordService::class);
        $leadRecordService->method('getEntity')->with('lead-del')->willReturn($deletedLead);

        $rsc = $this->createMock(ServiceContainer::class);
        $rsc->method('getByClass')->with(Lead::class)->willReturn($leadRecordService);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityEdit')->willReturn(true);

        $svc = new ConvertService(
            $acl,
            $rsc,
            $this->createMock(EntityManager::class),
            $this->createMock(User::class),
            $this->createMock(StreamService::class),
            $this->createMock(Metadata::class),
            $this->createMock(FieldUtil::class),
        );

        $valuesBlocked = false;
        try {
            $svc->getValues('lead-del');
        } catch (NotFound) {
            $valuesBlocked = true;
        }
        $this->assertTrue(
            $valuesBlocked,
            'QA Real-MariaDB Finding: ConvertService::getValues() must reject soft-deleted Lead with NotFound.'
        );

        $convertBlocked = false;
        try {
            $svc->convert('lead-del', ConvertValues::create(), new ConvertParams(false));
        } catch (NotFound) {
            $convertBlocked = true;
        }
        $this->assertTrue(
            $convertBlocked,
            'QA Real-MariaDB Finding: ConvertService::convert() must reject soft-deleted Lead with NotFound.'
        );
    }
}
