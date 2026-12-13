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

namespace tests\unit\Espo\Tools\EmailNotification;

use ArrayIterator;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Field\LinkParent;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Sender;
use Espo\Core\Mail\SenderParams;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs as OrmDefs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\QueryComposer\QueryComposerWrapper;
use Espo\ORM\Relation\Relations;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\ORM\SthCollection;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Value\ValueAccessor;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Repositories\Portal as PortalRepository;
use Espo\Repositories\Preferences as PreferencesRepository;
use Espo\Tools\EmailNotification\Processor;
use Espo\Tools\Stream\NoteAccessControl;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

class ProcessorBatchTest extends TestCase
{
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var HtmlizerFactory&MockObject */
    private HtmlizerFactory $htmlizerFactory;
    /** @var Htmlizer&MockObject */
    private Htmlizer $htmlizer;
    /** @var EmailSender&MockObject */
    private EmailSender $emailSender;
    /** @var Sender&MockObject */
    private Sender $sender;
    /** @var Config&MockObject */
    private Config $config;
    /** @var InjectableFactory&MockObject */
    private InjectableFactory $injectableFactory;
    /** @var TemplateFileManager&MockObject */
    private TemplateFileManager $templateFileManager;
    /** @var Metadata&MockObject */
    private Metadata $metadata;
    /** @var Language&MockObject */
    private Language $language;
    /** @var Log&MockObject */
    private Log $log;
    /** @var NoteAccessControl&MockObject */
    private NoteAccessControl $noteAccessControl;
    /** @var ApplicationConfig&MockObject */
    private ApplicationConfig $applicationConfig;
    /** @var UserAclManagerProvider&MockObject */
    private UserAclManagerProvider $userAclManagerProvider;
    /** @var LanguageFactory&MockObject */
    private LanguageFactory $languageFactory;
    /** @var QueryExecutor&MockObject */
    private QueryExecutor $queryExecutor;
    /** @var AclManager&MockObject */
    private AclManager $defaultAclManager;

    /** @var array<string, mixed> */
    private array $configData = [];
    /** @var list<Email> */
    private array $sentEmails = [];
    /** @var list<SenderParams> */
    private array $capturedSenderParams = [];
    /** @var list<Notification> */
    private array $savedNotifications = [];
    /** @var list<string> */
    private array $loggedErrors = [];
    /** @var array<string, int> */
    private array $templateCallCounts = [];
    /** @var array<string, int> */
    private array $getEntityByIdCounts = [];
    /** @var array<string, int> */
    private array $repoGetByIdCounts = [];
    /** @var array<string, int> */
    private array $repoBatchFindCounts = [];
    /** @var array<string, int> */
    private array $repoSthCallCounts = [];
    /** @var array<string, list<mixed>> */
    private array $repoBatchWhereClauses = [];
    /** @var array<string, list<mixed>> */
    private array $repoBatchSelects = [];
    private int $preferencesGetByIdListCalls = 0;
    /** @var list<list<string>> */
    private array $preferencesGetByIdListArgs = [];
    private int $htmlizerCreateForUserCalls = 0;
    private int $userAclProviderGetCalls = 0;
    private int $resolveActivePortalCalls = 0;
    private int $languageFactoryCreateCalls = 0;
    /** @var list<Select> */
    private array $executedSelectQueries = [];
    /** @var list<array{entityId: ?string, template: string, data: ?array<string, mixed>, skipLinks: bool, skipInline: bool}> */
    private array $renderedPayloads = [];

    protected function setUp(): void
    {
        $this->configData = [
            'mentionEmailNotifications' => true,
            'streamEmailNotifications' => true,
            'portalStreamEmailNotifications' => true,
            'streamEmailNotificationsEntityList' => ['Case', 'Task', 'CustomNonRdb'],
            'streamEmailNotificationsTypeList' => ['Post', 'Status', 'EmailReceived'],
            'streamEmailNotificationsEmailReceivedEntityTypeList' => null,
            'emailNotificationsDelay' => 0,
            'defaultPortalId' => null,
        ];

        $this->sentEmails = [];
        $this->capturedSenderParams = [];
        $this->savedNotifications = [];
        $this->loggedErrors = [];
        $this->templateCallCounts = [];
        $this->getEntityByIdCounts = [];
        $this->repoGetByIdCounts = [];
        $this->repoBatchFindCounts = [];
        $this->repoSthCallCounts = [];
        $this->repoBatchWhereClauses = [];
        $this->repoBatchSelects = [];
        $this->preferencesGetByIdListCalls = 0;
        $this->preferencesGetByIdListArgs = [];
        $this->htmlizerCreateForUserCalls = 0;
        $this->userAclProviderGetCalls = 0;
        $this->resolveActivePortalCalls = 0;
        $this->languageFactoryCreateCalls = 0;
        $this->executedSelectQueries = [];
        $this->renderedPayloads = [];

        $this->entityManager = $this->createMock(EntityManager::class);
        $this->htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $this->htmlizer = $this->createMock(Htmlizer::class);
        $this->emailSender = $this->createMock(EmailSender::class);
        $this->sender = $this->createMock(Sender::class);
        $this->config = $this->createMock(Config::class);
        $this->injectableFactory = $this->createMock(InjectableFactory::class);
        $this->templateFileManager = $this->createMock(TemplateFileManager::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->language = $this->createMock(Language::class);
        $this->log = $this->createMock(Log::class);
        $this->noteAccessControl = $this->createMock(NoteAccessControl::class);
        $this->applicationConfig = $this->createMock(ApplicationConfig::class);
        $this->userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $this->languageFactory = $this->createMock(LanguageFactory::class);
        $this->queryExecutor = $this->createMock(QueryExecutor::class);

        $this->defaultAclManager = $this->createAllowAllAclManager();

        $this->userAclManagerProvider->method('get')->willReturnCallback(
            function (User $user): AclManager {
                $this->userAclProviderGetCalls++;

                return $this->defaultAclManager;
            }
        );

        $this->htmlizerFactory->method('createForUser')->willReturnCallback(
            function (User $user): Htmlizer {
                $this->htmlizerCreateForUserCalls++;

                return $this->htmlizer;
            }
        );
        $this->htmlizer->method('render')->willReturnCallback(
            function (
                ?Entity $entity,
                string $template,
                ?array $additionalData = null,
                bool $skipLinks = false,
                bool $skipInlineAttachmentHandling = false,
            ): string {
                $this->renderedPayloads[] = [
                    'entityId' => $entity?->hasId() ? $entity->getId() : null,
                    'template' => $template,
                    'data' => $additionalData,
                    'skipLinks' => $skipLinks,
                    'skipInline' => $skipInlineAttachmentHandling,
                ];

                $parentName = is_string($additionalData['parentName'] ?? null) ? $additionalData['parentName'] : '';
                $superParentName = is_string($additionalData['superParentName'] ?? null) ? $additionalData['superParentName'] : '';
                $userName = is_string($additionalData['userName'] ?? null) ? $additionalData['userName'] : '';

                return $template . '|' . $parentName . '|' . $superParentName . '|' . $userName;
            }
        );

        $this->emailSender->method('withParams')->willReturnCallback(
            function (SenderParams $params): Sender {
                $this->capturedSenderParams[] = $params;

                return $this->sender;
            }
        );
        $this->sender->method('withAddedHeader')->willReturnSelf();
        $this->sender->method('send')->willReturnCallback(
            function (Email $email): void {
                $this->sentEmails[] = $email;
            }
        );

        $this->config->method('get')->willReturnCallback(
            fn (string $key, mixed $default = null): mixed => array_key_exists($key, $this->configData)
                ? $this->configData[$key]
                : $default
        );

        $this->applicationConfig->method('getSiteUrl')->willReturn('https://crm.example.com');

        $this->language->method('translateLabel')->willReturnCallback(
            fn (string $label): string => $label
        );
        $this->language->method('translateOption')->willReturnCallback(
            fn (string $value): string => $value
        );

        $this->languageFactory->method('create')->willReturnCallback(
            function (string $langName): Language {
                $this->languageFactoryCreateCalls++;
                $lang = $this->createMock(Language::class);
                $lang->method('translateLabel')->willReturnCallback(
                    fn (string $label): string => $langName . ':' . $label
                );
                $lang->method('translateOption')->willReturnCallback(
                    fn (string $value): string => $langName . ':' . $value
                );

                return $lang;
            }
        );

        $this->log->method('error')->willReturnCallback(
            function (string $message): void {
                $this->loggedErrors[] = $message;
            }
        );

        $this->metadata->method('get')->willReturnCallback(
            function (string|array $path): mixed {
                if ($path === 'scopes.Task.statusField' || $path === 'scopes.Case.statusField') {
                    return 'status';
                }

                return null;
            }
        );

        $this->templateFileManager->method('getTemplate')->willReturnCallback(
            function (string $type, string $name, ?string $entityType = null): string {
                $key = $type . ':' . $name . ':' . ($entityType ?? '');
                $this->templateCallCounts[$key] = ($this->templateCallCounts[$key] ?? 0) + 1;

                return "TPL[{$key}]";
            }
        );

        $queryComposer = $this->createMock(QueryComposerWrapper::class);
        $queryComposer->method('compose')->willReturn('SELECT * FROM notification');

        $this->entityManager->method('getQueryBuilder')->willReturnCallback(
            fn (): QueryBuilder => new QueryBuilder()
        );
        $this->entityManager->method('getQueryComposer')->willReturn($queryComposer);
        $this->entityManager->method('getQueryExecutor')->willReturn($this->queryExecutor);
        $this->entityManager->method('getNewEntity')->willReturnCallback(
            fn (string $entityType): Entity => $entityType === Email::ENTITY_TYPE
                ? $this->createNewEmail()
                : $this->createSimpleEntity($entityType, 'new', 'New')
        );
        $this->entityManager->method('saveEntity')->willReturnCallback(
            function (Entity $entity): void {
                if ($entity instanceof Notification) {
                    $this->savedNotifications[] = $entity;
                }
            }
        );
    }

    private function createProcessor(?UserAclManagerProvider $aclProvider = null): Processor
    {
        return new Processor(
            $this->entityManager,
            $this->htmlizerFactory,
            $this->emailSender,
            $this->config,
            $this->injectableFactory,
            $this->templateFileManager,
            $this->metadata,
            $this->language,
            $this->log,
            $this->noteAccessControl,
            $this->applicationConfig,
            $aclProvider ?? $this->userAclManagerProvider,
            $this->languageFactory,
        );
    }

    private function createExposedProcessor(?UserAclManagerProvider $aclProvider = null): ExposedBatchProcessor
    {
        return new ExposedBatchProcessor(
            $this->entityManager,
            $this->htmlizerFactory,
            $this->emailSender,
            $this->config,
            $this->injectableFactory,
            $this->templateFileManager,
            $this->metadata,
            $this->language,
            $this->log,
            $this->noteAccessControl,
            $this->applicationConfig,
            $aclProvider ?? $this->userAclManagerProvider,
            $this->languageFactory,
        );
    }

    /**
     * @return AclManager&MockObject
     */
    private function createAllowAllAclManager(): AclManager
    {
        $acl = $this->createMock(AclManager::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkEntityStream')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkField')->willReturn(true);

        return $acl;
    }

    public function testProcessEmptyResultDoesNotExecutePreloadQueries(): void
    {
        $notificationRepo = $this->createMock(RDBRepository::class);
        $notificationRepo
            ->expects($this->once())
            ->method('findBySql')
            ->willReturn($this->createSthCollection([]));

        $this->entityManager
            ->method('getRDBRepository')
            ->with(Notification::ENTITY_TYPE)
            ->willReturn($notificationRepo);

        $this->entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $this->entityManager->expects($this->never())->method('getRepository');
        $this->entityManager->expects($this->never())->method('getEntityById');
        $this->entityManager->expects($this->never())->method('getRelation');
        $this->queryExecutor->expects($this->never())->method('execute');
        $this->templateFileManager->expects($this->never())->method('getTemplate');
        $this->sender->expects($this->never())->method('send');

        $this->createProcessor()->process();

        $this->assertSame([], $this->savedNotifications);
    }

    public function testProcessBatchesUsersPreferencesNotesParentsAndCachesPerUserServices(): void
    {
        $u1 = $this->createUser('u1', 'u1@example.com');
        $u2 = $this->createUser('u2', 'u2@example.com');
        $uInactive = $this->createUser('uInactive', 'inactive@example.com', User::TYPE_REGULAR, false);
        $uOptOut = $this->createUser('uOptOut', 'optout@example.com');
        $uNoEmail = $this->createUser('uNoEmail', null);

        $prefsMap = [
            'u1' => $this->createPreferences('u1', true, true, 'de_DE'),
            'u2' => $this->createPreferences('u2', true, true, 'de_DE'),
            'uOptOut' => $this->createPreferences('uOptOut', false, false),
        ];

        $notePostCase1 = $this->createNote('n1', Note::TYPE_POST, 'Case', 'case1', 'Hello Case 1');
        $notePostCase2 = $this->createNote('n2', Note::TYPE_POST, 'Case', 'case2', 'Hello Case 2');
        $notePostMissingParent = $this->createNote('n3', Note::TYPE_POST, 'Case', 'caseMissing', 'Orphan');
        $noteMentionTask = $this->createNote('n4', Note::TYPE_POST, 'Task', 'task1', 'Mention on task');
        $noteMentionNoParent = $this->createNote('n5', Note::TYPE_POST, null, null, 'Mention no parent');
        $noteOnlyForInactive = $this->createNote('nInactiveOnly', Note::TYPE_POST, 'Case', 'case1', 'Inactive only');

        $case1 = $this->createSimpleEntity('Case', 'case1', 'Case One');
        $case2 = $this->createSimpleEntity('Case', 'case2', 'Case Two');
        $task1 = $this->createSimpleEntity('Task', 'task1', 'Task One');

        $notifications = [
            $this->createNotification('notif1', Notification::TYPE_NOTE, 'u1', Note::ENTITY_TYPE, 'n1'),
            $this->createNotification('notif2', Notification::TYPE_NOTE, 'u2', Note::ENTITY_TYPE, 'n1'),
            $this->createNotification('notif3', Notification::TYPE_NOTE, 'u1', Note::ENTITY_TYPE, 'n2'),
            $this->createNotification('notif4', Notification::TYPE_MENTION_IN_POST, 'u1', Note::ENTITY_TYPE, 'n4'),
            $this->createNotification('notif5', Notification::TYPE_MENTION_IN_POST, 'u2', Note::ENTITY_TYPE, 'n5'),
            $this->createNotification('notif6', Notification::TYPE_NOTE, 'uMissing', Note::ENTITY_TYPE, 'n1'),
            $this->createNotification('notif7', Notification::TYPE_NOTE, 'u1', Note::ENTITY_TYPE, 'nMissing'),
            $this->createNotification('notif8', Notification::TYPE_NOTE, 'u1', Note::ENTITY_TYPE, 'n3'),
            $this->createNotification('notif9', Notification::TYPE_NOTE, 'uOptOut', Note::ENTITY_TYPE, 'n1'),
            $this->createNotification('notif10', Notification::TYPE_NOTE, 'uNoEmail', Note::ENTITY_TYPE, 'n1'),
            $this->createNotification('notif11', Notification::TYPE_NOTE, 'uInactive', Note::ENTITY_TYPE, 'nInactiveOnly'),
            $this->createNotification('notif12', Notification::TYPE_MENTION_IN_POST, 'uInactive', Note::ENTITY_TYPE, 'n4'),
        ];

        $this->wireRepositories(
            notifications: $notifications,
            users: [
                'u1' => $u1,
                'u2' => $u2,
                'uInactive' => $uInactive,
                'uOptOut' => $uOptOut,
                'uNoEmail' => $uNoEmail,
            ],
            preferences: $prefsMap,
            notes: [
                'n1' => $notePostCase1,
                'n2' => $notePostCase2,
                'n3' => $notePostMissingParent,
                'n4' => $noteMentionTask,
                'n5' => $noteMentionNoParent,
                'nInactiveOnly' => $noteOnlyForInactive,
            ],
            parentsByType: [
                'Case' => ['case1' => $case1, 'case2' => $case2],
                'Task' => ['task1' => $task1],
            ],
        );

        $this->createProcessor()->process();

        // Semantic parity: 5 emails sent (notif1..notif5), all 12 saved with emailIsProcessed=true.
        $this->assertCount(12, $this->savedNotifications);
        foreach ($this->savedNotifications as $saved) {
            $this->assertTrue((bool) $saved->get('emailIsProcessed'));
        }
        $this->assertCount(5, $this->sentEmails);
        $this->assertSame(
            ['u1@example.com', 'u2@example.com', 'u1@example.com', 'u1@example.com', 'u2@example.com'],
            array_map(fn (Email $e): ?string => $e->get('to'), $this->sentEmails),
        );

        // Hardening flags preserved on every render & send!
        foreach ($this->renderedPayloads as $payload) {
            $this->assertTrue($payload['skipLinks']);
            $this->assertTrue($payload['skipInline'], 'skipInlineAttachmentHandling must remain true.');
        }
        foreach ($this->capturedSenderParams as $params) {
            $this->assertTrue($params->skipInlineAttachments(), 'withoutInlineAttachments() must remain enforced.');
        }

        // Batched SQL counts: 1 buffered batch query per entity type, 0 sth(), 0 per-item getById/getEntityById!
        $this->assertSame(1, $this->repoBatchFindCounts[User::ENTITY_TYPE] ?? 0);
        $this->assertSame(0, $this->repoSthCallCounts[User::ENTITY_TYPE] ?? 0);
        $this->assertSame(0, $this->repoGetByIdCounts[User::ENTITY_TYPE] ?? 0);
        $this->assertSame(0, $this->getEntityByIdCounts[User::ENTITY_TYPE] ?? 0);

        $this->assertSame(1, $this->preferencesGetByIdListCalls);
        $this->assertSame(0, $this->getEntityByIdCounts[Preferences::ENTITY_TYPE] ?? 0);
        $this->assertEqualsCanonicalizing(['u1', 'u2', 'uOptOut'], $this->preferencesGetByIdListArgs[0] ?? []);
        $this->assertNotContains('uInactive', $this->preferencesGetByIdListArgs[0] ?? []);
        $this->assertNotContains('uNoEmail', $this->preferencesGetByIdListArgs[0] ?? []);
        $this->assertNotContains('uMissing', $this->preferencesGetByIdListArgs[0] ?? []);

        $this->assertSame(1, $this->repoBatchFindCounts[Note::ENTITY_TYPE] ?? 0);
        $this->assertSame(0, $this->repoGetByIdCounts[Note::ENTITY_TYPE] ?? 0);
        $this->assertSame(0, $this->getEntityByIdCounts[Note::ENTITY_TYPE] ?? 0);
        $noteWhere = $this->repoBatchWhereClauses[Note::ENTITY_TYPE][0] ?? [];
        $this->assertIsArray($noteWhere);
        $this->assertNotContains('nInactiveOnly', $noteWhere['id'] ?? []);

        $this->assertSame(1, $this->repoBatchFindCounts['Case'] ?? 0);
        $this->assertSame(0, $this->getEntityByIdCounts['Case'] ?? 0);
        $this->assertSame(1, $this->repoBatchFindCounts['Task'] ?? 0);
        $this->assertSame(0, $this->getEntityByIdCounts['Task'] ?? 0);

        // Per-run caching: 2 active recipients -> 2 createForUser calls, 2 UserAclManagerProvider::get calls,
        // 1 LanguageFactory::create('de_DE') call, 1 template load per template key!
        $this->assertSame(2, $this->htmlizerCreateForUserCalls);
        $this->assertSame(2, $this->userAclProviderGetCalls);
        $this->assertSame(1, $this->languageFactoryCreateCalls);
        $this->assertSame(1, $this->templateCallCounts['notePost:subject:Case'] ?? 0);
        $this->assertSame(1, $this->templateCallCounts['notePost:body:Case'] ?? 0);
        $this->assertSame(1, $this->templateCallCounts['mention:subject:'] ?? 0);
        $this->assertSame(1, $this->templateCallCounts['mention:body:'] ?? 0);
    }

    public function testProcessChunksPreloadsAt200IdsWithoutSth(): void
    {
        $users = [];
        $prefs = [];
        $notes = [];
        $cases = [];
        $notifications = [];

        for ($i = 1; $i <= 205; $i++) {
            $uid = 'u-' . $i;
            $nid = 'n-' . $i;
            $cid = 'c-' . $i;
            $users[$uid] = $this->createUser($uid, $uid . '@example.com');
            $prefs[$uid] = $this->createPreferences($uid, true, true);
            $notes[$nid] = $this->createNote($nid, Note::TYPE_POST, 'Case', $cid, 'Body ' . $i);
            $cases[$cid] = $this->createSimpleEntity('Case', $cid, 'Case ' . $i);
            $notifications[] = $this->createNotification('notif-' . $i, Notification::TYPE_NOTE, $uid, Note::ENTITY_TYPE, $nid);
        }

        $this->wireRepositories(
            notifications: $notifications,
            users: $users,
            preferences: $prefs,
            notes: $notes,
            parentsByType: ['Case' => $cases],
        );

        $this->createProcessor()->process();

        $this->assertCount(205, $this->sentEmails);
        $this->assertSame(2, $this->repoBatchFindCounts[User::ENTITY_TYPE] ?? 0);
        $this->assertSame(2, $this->repoBatchFindCounts[Note::ENTITY_TYPE] ?? 0);
        $this->assertSame(2, $this->repoBatchFindCounts['Case'] ?? 0);
        $this->assertSame(2, $this->preferencesGetByIdListCalls);

        $this->assertCount(200, $this->repoBatchWhereClauses[User::ENTITY_TYPE][0]['id'] ?? []);
        $this->assertCount(5, $this->repoBatchWhereClauses[User::ENTITY_TYPE][1]['id'] ?? []);
        $this->assertCount(200, $this->repoBatchWhereClauses[Note::ENTITY_TYPE][0]['id'] ?? []);
        $this->assertCount(5, $this->repoBatchWhereClauses[Note::ENTITY_TYPE][1]['id'] ?? []);
        $this->assertCount(200, $this->repoBatchWhereClauses['Case'][0]['id'] ?? []);
        $this->assertCount(5, $this->repoBatchWhereClauses['Case'][1]['id'] ?? []);
        $this->assertCount(200, $this->preferencesGetByIdListArgs[0] ?? []);
        $this->assertCount(5, $this->preferencesGetByIdListArgs[1] ?? []);

        // No ->sth() calls on chunked preloads.
        $this->assertSame(0, $this->repoSthCallCounts[User::ENTITY_TYPE] ?? 0);
        $this->assertSame(0, $this->repoSthCallCounts[Note::ENTITY_TYPE] ?? 0);
        $this->assertSame(0, $this->repoSthCallCounts['Case'] ?? 0);
    }

    public function testProcessEmailReceivedBatchesEmailsPersonsAndRecipientsWhilePreservingAclAndRedaction(): void
    {
        $uTo = $this->createUser('uTo', 'uto@example.com');
        $uCc = $this->createUser('uCc', 'ucc@example.com');
        $uNoEmailRead = $this->createUser('uNoEmailRead', 'noemail@example.com');
        $uMasked = $this->createUser('uMasked', 'masked@example.com');
        $uAllowed = $this->createUser('uAllowed', 'allowed@example.com');

        $prefsMap = [
            'uTo' => $this->createPreferences('uTo', true, true),
            'uCc' => $this->createPreferences('uCc', true, true),
            'uNoEmailRead' => $this->createPreferences('uNoEmailRead', true, true),
            'uMasked' => $this->createPreferences('uMasked', true, true),
            'uAllowed' => $this->createPreferences('uAllowed', true, true),
        ];

        $contact = $this->createSimpleEntity('Contact', 'ct1', 'VIP Contact');
        $email1 = $this->createExistingEmail('e1');
        $case1 = $this->createSimpleEntity('Case', 'case1', 'Confidential Case');

        $noteEmail = $this->createNote('nE1', Note::TYPE_EMAIL_RECEIVED, 'Case', 'case1', 'SECRET_BODY', (object) [
            'emailId' => 'e1',
            'emailName' => 'SECRET_SUBJECT',
            Note::DATA_ATTR_PERSON_TYPE => 'Contact',
            Note::DATA_ATTR_PERSON_ID => 'ct1',
            Note::DATA_ATTR_PERSON_NAME => 'VIP Contact',
            Note::DATA_ATTR_FROM_STRING => 'vip@external.test',
        ]);
        $noteMissingEmail = $this->createNote('nEMiss', Note::TYPE_EMAIL_RECEIVED, 'Case', 'case1', 'Missing', (object) [
            'emailId' => 'eMissing',
            'emailName' => 'Missing Email',
        ]);

        // Simulate NoteAccessControl::apply() mutating $noteForUser for uMasked (must NOT pollute uAllowed!).
        $this->noteAccessControl->method('apply')->willReturnCallback(
            function (Note $note, User $user): void {
                if ($user->getId() === 'uMasked') {
                    $d = $note->getData();
                    unset($d->emailName);
                    $note->setData($d);
                    $note->clear('post');
                }
            }
        );

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkEntityStream')->willReturn(true);
        $aclMgr->method('checkEntityRead')->willReturn(true);
        $aclMgr->method('tryCheck')->willReturnCallback(
            static function (User $user, mixed $subject): bool {
                if ($user->getId() === 'uNoEmailRead' && $subject instanceof Email) {
                    return false;
                }

                if ($user->getId() === 'uMasked' && $subject instanceof Entity && $subject->getEntityType() === 'Contact') {
                    return false;
                }

                return true;
            }
        );
        $aclMgr->method('checkField')->willReturnCallback(
            static function (User $user, string $scope, string $field): bool {
                if ($user->getId() === 'uMasked') {
                    if ($scope === Email::ENTITY_TYPE && in_array($field, ['body', 'bodyPlain', 'subject'], true)) {
                        return false;
                    }

                    if ($scope === 'Case' && $field === Field::NAME) {
                        return false;
                    }
                }

                return true;
            }
        );

        $aclProvider = $this->createMock(UserAclManagerProvider::class);
        $aclProvider->method('get')->willReturn($aclMgr);

        $notifications = [
            $this->createNotification('notif1', Notification::TYPE_NOTE, 'uTo', Note::ENTITY_TYPE, 'nE1'),
            $this->createNotification('notif2', Notification::TYPE_NOTE, 'uCc', Note::ENTITY_TYPE, 'nE1'),
            $this->createNotification('notif3', Notification::TYPE_NOTE, 'uNoEmailRead', Note::ENTITY_TYPE, 'nE1'),
            // uMasked runs FIRST (scrubs clone) -> uAllowed runs SECOND on SAME preloaded Note!
            $this->createNotification('notif4', Notification::TYPE_NOTE, 'uMasked', Note::ENTITY_TYPE, 'nE1'),
            $this->createNotification('notif5', Notification::TYPE_NOTE, 'uAllowed', Note::ENTITY_TYPE, 'nE1'),
            $this->createNotification('notif6', Notification::TYPE_NOTE, 'uAllowed', Note::ENTITY_TYPE, 'nEMiss'),
        ];

        $this->wireRepositories(
            notifications: $notifications,
            users: [
                'uTo' => $uTo,
                'uCc' => $uCc,
                'uNoEmailRead' => $uNoEmailRead,
                'uMasked' => $uMasked,
                'uAllowed' => $uAllowed,
            ],
            preferences: $prefsMap,
            notes: ['nE1' => $noteEmail, 'nEMiss' => $noteMissingEmail],
            parentsByType: [
                'Case' => ['case1' => $case1],
                'Contact' => ['ct1' => $contact],
            ],
            emails: ['e1' => $email1],
        );

        // Zero getRelation() calls during batched EmailReceived processing!
        $this->entityManager->expects($this->never())->method('getRelation');

        $this->queryExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Select $query): PDOStatement {
                $this->executedSelectQueries[] = $query;
                $joins = $query->getJoins();
                $firstJoinTarget = $joins !== [] ? $joins[0]->getTarget() : '';

                if ($firstJoinTarget === EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS) {
                    return $this->createPdoStatement([
                        ['entityId' => 'uTo', 'emailAddressId' => 'ea1'],
                        ['entityId' => 'uCc', 'emailAddressId' => 'ea2'],
                        ['entityId' => 'uNoEmailRead', 'emailAddressId' => 'ea3'],
                        ['entityId' => 'uMasked', 'emailAddressId' => 'ea4'],
                        ['entityId' => 'uAllowed', 'emailAddressId' => 'ea5'],
                    ]);
                }

                return $this->createPdoStatement([
                    ['emailId' => 'e1', 'emailAddressId' => 'ea1'],
                    ['emailId' => 'e1', 'emailAddressId' => 'ea2'],
                ]);
            });

        $this->createProcessor($aclProvider)->process();

        // Only uMasked and uAllowed receive emails (uTo=to, uCc=cc, uNoEmailRead=ACL denied, nEMiss=missing).
        $this->assertCount(2, $this->sentEmails);
        $this->assertSame(['masked@example.com', 'allowed@example.com'], array_map(fn (Email $e): ?string => $e->get('to'), $this->sentEmails));

        // Verify uMasked redactions: Contact read denied -> fell back to fromString, subject/body/parentName blanked!
        $maskedData = $this->renderedPayloads[0]['data'] ?? [];
        $this->assertSame('vip@external.test', $maskedData['fromName'] ?? null);
        $this->assertSame('', $maskedData['subject'] ?? null);
        $this->assertSame('', $maskedData['post'] ?? null);
        $this->assertSame('', $maskedData['parentName'] ?? null);

        // Verify uAllowed (running AFTER uMasked on shared preloaded Note) still sees full data!
        $allowedData = $this->renderedPayloads[2]['data'] ?? [];
        $this->assertSame('VIP Contact', $allowedData['fromName'] ?? null);
        $this->assertSame('SECRET_SUBJECT', $allowedData['subject'] ?? null);
        $this->assertStringContainsString('SECRET_BODY', (string) ($allowedData['post'] ?? ''));
        $this->assertSame('Confidential Case', $allowedData['parentName'] ?? null);

        // Batch query counts: 1 Email batch, 1 Contact batch, 1 Case batch, 0 getEntityById!
        $this->assertSame(1, $this->repoBatchFindCounts[Email::ENTITY_TYPE] ?? 0);
        $this->assertSame(1, $this->repoBatchFindCounts['Contact'] ?? 0);
        $this->assertSame(1, $this->repoBatchFindCounts['Case'] ?? 0);
        $this->assertSame(0, $this->getEntityByIdCounts[Email::ENTITY_TYPE] ?? 0);
        $this->assertSame(0, $this->getEntityByIdCounts['Contact'] ?? 0);
        $this->assertSame(0, $this->getEntityByIdCounts['Case'] ?? 0);

        // Verify both MySQL/MariaDB and PostgreSQL SQL compose cleanly!
        $this->assertCount(2, $this->executedSelectQueries);
        [$mysqlComposer, $pgsqlComposer] = $this->createQueryComposers();

        $mysqlUserSql = $mysqlComposer->compose($this->executedSelectQueries[0]);
        $pgsqlUserSql = $pgsqlComposer->compose($this->executedSelectQueries[0]);
        $this->assertStringContainsString('JOIN `entity_email_address`', $mysqlUserSql);
        $this->assertStringContainsString("ee.entity_type = 'User'", $mysqlUserSql);
        $this->assertStringContainsString('ee.deleted = 0', $mysqlUserSql);
        $this->assertStringContainsString('emailAddress.deleted = 0', $mysqlUserSql);
        $this->assertStringContainsString('JOIN "entity_email_address"', $pgsqlUserSql);
        $this->assertStringContainsString('"ee"."entity_type" = \'User\'', $pgsqlUserSql);
        $this->assertStringContainsString('"ee"."deleted" = false', $pgsqlUserSql);
        $this->assertStringContainsString('"emailAddress"."deleted" = false', $pgsqlUserSql);

        $mysqlEmailSql = $mysqlComposer->compose($this->executedSelectQueries[1]);
        $pgsqlEmailSql = $pgsqlComposer->compose($this->executedSelectQueries[1]);
        $this->assertStringContainsString('JOIN `email_email_address`', $mysqlEmailSql);
        $this->assertStringContainsString("eea.address_type IN ('to','cc')", $mysqlEmailSql);
        $this->assertStringContainsString('eea.deleted = 0', $mysqlEmailSql);
        $this->assertStringContainsString('emailAddress.deleted = 0', $mysqlEmailSql);
        $this->assertStringContainsString('JOIN "email_email_address"', $pgsqlEmailSql);
        $this->assertStringContainsString('"eea"."address_type" IN (\'to\',\'cc\')', $pgsqlEmailSql);
        $this->assertStringContainsString('"eea"."deleted" = false', $pgsqlEmailSql);
        $this->assertStringContainsString('"emailAddress"."deleted" = false', $pgsqlEmailSql);
    }

    public function testProcessNoteStatusBatchesFullSuperParentWithAclAndIsolatesNoteAccessControlMutations(): void
    {
        $uRestricted = $this->createUser('uRestricted', 'restricted@example.com');
        $uNoSuperParent = $this->createUser('uNoSuperParent', 'nosuper@example.com');
        $uAllowed = $this->createUser('uAllowed', 'allowed@example.com');

        $prefsMap = [
            'uRestricted' => $this->createPreferences('uRestricted', true, true),
            'uNoSuperParent' => $this->createPreferences('uNoSuperParent', true, true),
            'uAllowed' => $this->createPreferences('uAllowed', true, true),
        ];

        $statusNote = $this->createNote(
            id: 'nStatus1',
            type: Note::TYPE_UPDATE,
            parentType: 'Task',
            parentId: 'task1',
            post: null,
            data: (object) [
                'value' => 'Completed',
                'fields' => ['status'],
            ],
            superParentType: 'Account',
            superParentId: 'acc1',
        );

        $task1 = $this->createSimpleEntity('Task', 'task1', 'Deploy Release');
        $acc1 = $this->createSimpleEntity('Account', 'acc1', 'Acme Secret Account');

        // Simulate real NoteAccessControl::apply() scrubbing BOTH createdByName AND data->value!
        $this->noteAccessControl->method('apply')->willReturnCallback(
            function (Note $note, User $user): void {
                if ($user->getId() === 'uRestricted') {
                    $note->clear('createdByName');
                    $data = $note->getData();
                    unset($data->value);
                    $note->setData($data);
                }
            }
        );

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkEntityStream')->willReturn(true);
        $aclMgr->method('checkEntityRead')->willReturn(true);
        $aclMgr->method('checkField')->willReturn(true);
        $aclMgr->method('tryCheck')->willReturnCallback(
            static function (User $user, mixed $subject): bool {
                if ($user->getId() === 'uNoSuperParent' && $subject instanceof Entity && $subject->getEntityType() === 'Account') {
                    return false;
                }

                return true;
            }
        );

        $aclProvider = $this->createMock(UserAclManagerProvider::class);
        $aclProvider->method('get')->willReturn($aclMgr);

        $notifications = [
            // uRestricted runs FIRST and scrubs createdByName + data->value on clone.
            $this->createNotification('notif1', Notification::TYPE_NOTE, 'uRestricted', Note::ENTITY_TYPE, 'nStatus1'),
            // uNoSuperParent cannot read Account superParent -> superParentName/Type/Id redacted to null.
            $this->createNotification('notif2', Notification::TYPE_NOTE, 'uNoSuperParent', Note::ENTITY_TYPE, 'nStatus1'),
            // uAllowed runs LAST and MUST still receive status email with Author & Acme Secret Account!
            $this->createNotification('notif3', Notification::TYPE_NOTE, 'uAllowed', Note::ENTITY_TYPE, 'nStatus1'),
        ];

        $this->wireRepositories(
            notifications: $notifications,
            users: [
                'uRestricted' => $uRestricted,
                'uNoSuperParent' => $uNoSuperParent,
                'uAllowed' => $uAllowed,
            ],
            preferences: $prefsMap,
            notes: ['nStatus1' => $statusNote],
            parentsByType: [
                'Task' => ['task1' => $task1],
                'Account' => ['acc1' => $acc1],
            ],
        );

        $this->createProcessor($aclProvider)->process();

        $this->assertCount(2, $this->sentEmails);
        $this->assertSame(['nosuper@example.com', 'allowed@example.com'], array_map(fn (Email $e): ?string => $e->get('to'), $this->sentEmails));

        // uNoSuperParent: superParentName, superParentType, superParentId are null!
        $noSuperData = $this->renderedPayloads[0]['data'] ?? [];
        $this->assertArrayHasKey('superParentName', $noSuperData);
        $this->assertNull($noSuperData['superParentName']);
        $this->assertArrayHasKey('superParentType', $noSuperData);
        $this->assertNull($noSuperData['superParentType']);
        $this->assertArrayHasKey('superParentId', $noSuperData);
        $this->assertNull($noSuperData['superParentId']);
        $this->assertSame('Author', $noSuperData['userName'] ?? null);

        // uAllowed: full superParent + intact createdByName ('Author') despite uRestricted running first!
        $allowedData = $this->renderedPayloads[2]['data'] ?? [];
        $this->assertSame('Acme Secret Account', $allowedData['superParentName'] ?? null);
        $this->assertSame('Account', $allowedData['superParentType'] ?? null);
        $this->assertSame('acc1', $allowedData['superParentId'] ?? null);
        $this->assertSame('Author', $allowedData['userName'] ?? null);

        // Account (superParent) was batch-loaded as FULL entity (no narrow select([id, name])!) with 0 getEntityById/findOne!
        $this->assertSame(1, $this->repoBatchFindCounts['Account'] ?? 0);
        $this->assertSame([], $this->repoBatchSelects['Account'] ?? [], 'SuperParent must load full row for ACL tryCheck(), not narrow select.');
        $this->assertSame(0, $this->repoGetByIdCounts['Account'] ?? 0);
        $this->assertSame(0, $this->getEntityByIdCounts['Account'] ?? 0);
    }

    public function testNumericStringIdsZero0123And123StayDistinctAcrossAllMaps(): void
    {
        $uZero = $this->createUser('0', 'zero@example.com');
        $uLeading = $this->createUser('0123', 'leading@example.com');
        $uNumeric = $this->createUser('123', 'numeric@example.com');

        $prefsMap = [
            '0' => $this->createPreferences('0', true, true),
            '0123' => $this->createPreferences('0123', true, true),
            '123' => $this->createPreferences('123', true, true),
        ];

        $caseLeading = $this->createSimpleEntity('Case', '0123', 'Case Zero-One-Two-Three');
        $caseNumeric = $this->createSimpleEntity('Case', '123', 'Case One-Two-Three');

        $noteLeading = $this->createNote('0123', Note::TYPE_POST, 'Case', '0123', 'Post 0123');
        $noteNumeric = $this->createNote('123', Note::TYPE_POST, 'Case', '123', 'Post 123');
        $noteEmailZero = $this->createNote('999', Note::TYPE_EMAIL_RECEIVED, 'Case', '123', 'Body 0', (object) [
            'emailId' => '0',
            'emailName' => 'Zero Email',
            Note::DATA_ATTR_FROM_STRING => 'zero-sender@example.com',
        ]);
        $emailZero = $this->createExistingEmail('0');

        $notifications = [
            $this->createNotification('n1', Notification::TYPE_NOTE, '0', Note::ENTITY_TYPE, '0123'),
            $this->createNotification('n2', Notification::TYPE_NOTE, '0123', Note::ENTITY_TYPE, '0123'),
            $this->createNotification('n3', Notification::TYPE_NOTE, '123', Note::ENTITY_TYPE, '123'),
            $this->createNotification('n4', Notification::TYPE_NOTE, '0', Note::ENTITY_TYPE, '999'),
        ];

        $this->wireRepositories(
            notifications: $notifications,
            users: ['0' => $uZero, '0123' => $uLeading, '123' => $uNumeric],
            preferences: $prefsMap,
            notes: ['0123' => $noteLeading, '123' => $noteNumeric, '999' => $noteEmailZero],
            parentsByType: ['Case' => ['0123' => $caseLeading, '123' => $caseNumeric]],
            emails: ['0' => $emailZero],
        );

        $this->queryExecutor->method('execute')->willReturnCallback(
            fn (): PDOStatement => $this->createPdoStatement([])
        );

        $this->createProcessor()->process();

        $this->assertCount(4, $this->sentEmails);
        $this->assertSame(
            ['zero@example.com', 'leading@example.com', 'numeric@example.com', 'zero@example.com'],
            array_map(fn (Email $e): ?string => $e->get('to'), $this->sentEmails),
        );
        $this->assertSame('0123', $this->sentEmails[0]->get('parentId'));
        $this->assertSame('0123', $this->sentEmails[1]->get('parentId'));
        $this->assertSame('123', $this->sentEmails[2]->get('parentId'));
        $this->assertSame('Case Zero-One-Two-Three', $this->renderedPayloads[2]['data']['parentName'] ?? null);
        $this->assertSame('Case One-Two-Three', $this->renderedPayloads[4]['data']['parentName'] ?? null);

        $this->assertSame(1, $this->repoBatchFindCounts[User::ENTITY_TYPE] ?? 0);
        $this->assertSame(0, $this->repoGetByIdCounts[User::ENTITY_TYPE] ?? 0);
        $this->assertSame(1, $this->repoBatchFindCounts[Email::ENTITY_TYPE] ?? 0);
        $this->assertSame(0, $this->getEntityByIdCounts[Email::ENTITY_TYPE] ?? 0);
    }

    public function testMariaDbCiAndPadSpaceUseConservativeGetByIdFallbackWithoutPgCsCrossContamination(): void
    {
        // --- Part 1: MariaDB CI + PAD-SPACE ---
        // Notification requests 'UserA', 'u1 ', 'CaseB', 'caseb'.
        // DB stores canonical 'usera', 'u1', 'caseb'; native CI/PAD-SPACE getById() resolves all of them!
        $uCi = $this->createUser('usera', 'ci@example.com');
        $uPad = $this->createUser('u1', 'pad@example.com');
        $uCaseB = $this->createUser('caseb', 'caseb@example.com');

        $prefsMap = [
            'usera' => $this->createPreferences('usera', true, true),
            'u1' => $this->createPreferences('u1', true, true),
            'caseb' => $this->createPreferences('caseb', true, true),
        ];

        $note1 = $this->createNote('n1', Note::TYPE_POST, 'Case', 'case1', 'Hello');
        $case1 = $this->createSimpleEntity('Case', 'case1', 'Case One');

        $notificationsCi = [
            $this->createNotification('notif1', Notification::TYPE_MENTION_IN_POST, 'UserA', Note::ENTITY_TYPE, 'n1'),
            $this->createNotification('notif2', Notification::TYPE_NOTE, 'u1 ', Note::ENTITY_TYPE, 'n1'),
            $this->createNotification('notif3', Notification::TYPE_NOTE, 'CaseB', Note::ENTITY_TYPE, 'n1'),
            $this->createNotification('notif4', Notification::TYPE_NOTE, 'caseb', Note::ENTITY_TYPE, 'n1'),
            $this->createNotification('notif5', Notification::TYPE_NOTE, 'totallyMissing', Note::ENTITY_TYPE, 'n1'),
        ];

        $ciLookup = static function (string $id) use ($uCi, $uPad, $uCaseB): ?User {
            return match (strtolower(rtrim($id, ' '))) {
                'usera' => $uCi,
                'u1' => $uPad,
                'caseb' => $uCaseB,
                default => null,
            };
        };

        $this->wireRepositoriesWithCustomUserRepo(
            notifications: $notificationsCi,
            userRepo: $this->createBatchRdbRepo(
                User::ENTITY_TYPE,
                fn (): array => [$uCi, $uPad, $uCaseB],
                $ciLookup,
            ),
            preferences: $prefsMap,
            notes: ['n1' => $note1],
            parentsByType: ['Case' => ['case1' => $case1]],
        );

        $this->createProcessor()->process();

        // On MariaDB CI/PAD-SPACE, all 4 matching notifications deliver!
        $this->assertCount(4, $this->sentEmails);
        $this->assertSame(
            ['ci@example.com', 'pad@example.com', 'caseb@example.com', 'caseb@example.com'],
            array_map(fn (Email $e): ?string => $e->get('to'), $this->sentEmails),
        );
        // Preferences::getByIdList was called ONCE with deduplicated canonical IDs ['usera', 'u1', 'caseb']!
        $this->assertSame(1, $this->preferencesGetByIdListCalls);
        $this->assertEqualsCanonicalizing(['usera', 'u1', 'caseb'], $this->preferencesGetByIdListArgs[0] ?? []);

        // --- Part 2: PostgreSQL CS (strict binary/case-sensitive DB) ---
        // Both 'caseb' and 'CaseB' requested; DB only has 'caseb'.
        // Conservative getById('CaseB') returns null on PG CS -> NO blind PHP strtolower cross-contamination!
        $this->setUp();

        $uPgLower = $this->createUser('caseb', 'pg-lower@example.com');
        $notePg = $this->createNote('n1', Note::TYPE_POST, 'Case', 'case1', 'Hello PG');
        $casePg = $this->createSimpleEntity('Case', 'case1', 'PG Case');

        $notificationsPg = [
            $this->createNotification('pg1', Notification::TYPE_NOTE, 'caseb', Note::ENTITY_TYPE, 'n1'),
            $this->createNotification('pg2', Notification::TYPE_NOTE, 'CaseB', Note::ENTITY_TYPE, 'n1'),
            $this->createNotification('pg3', Notification::TYPE_NOTE, 'unrelatedMissing', Note::ENTITY_TYPE, 'n1'),
        ];

        $pgGetByIdArgs = [];
        $this->wireRepositoriesWithCustomUserRepo(
            notifications: $notificationsPg,
            userRepo: $this->createBatchRdbRepo(
                User::ENTITY_TYPE,
                fn (): array => [$uPgLower],
                function (string $id) use ($uPgLower, &$pgGetByIdArgs): ?User {
                    $pgGetByIdArgs[] = $id;

                    return $id === 'caseb' ? $uPgLower : null;
                },
            ),
            preferences: ['caseb' => $this->createPreferences('caseb', true, true)],
            notes: ['n1' => $notePg],
            parentsByType: ['Case' => ['case1' => $casePg]],
        );

        $this->createProcessor()->process();

        // Only exact 'caseb' receives email; 'CaseB' is NOT cross-contaminated!
        $this->assertCount(1, $this->sentEmails);
        $this->assertSame('pg-lower@example.com', $this->sentEmails[0]->get('to'));
        // Only the collation-ambiguous 'CaseB' probed getById(), NOT 'unrelatedMissing' and NOT 'caseb'!
        $this->assertSame(['CaseB'], $pgGetByIdArgs);
    }

    public function testEmailReceivedMiddleTableCollationMismatchFallsBackToDbNativeRelationCheck(): void
    {
        $u1 = $this->createUser('UserA', 'usera@example.com');
        $email1 = $this->createExistingEmail('e1');
        $case1 = $this->createSimpleEntity('Case', 'case1', 'Case One');
        $ea1 = $this->createSimpleEntity(EmailAddress::ENTITY_TYPE, 'ea1', 'usera@example.com');

        $noteEmail = $this->createNote('nE1', Note::TYPE_EMAIL_RECEIVED, 'Case', 'case1', 'Body', (object) [
            'emailId' => 'e1',
            'emailName' => 'Subject',
            Note::DATA_ATTR_FROM_STRING => 'sender@example.com',
        ]);

        $this->wireRepositories(
            notifications: [
                $this->createNotification('notif1', Notification::TYPE_NOTE, 'UserA', Note::ENTITY_TYPE, 'nE1'),
            ],
            users: ['UserA' => $u1],
            preferences: ['UserA' => $this->createPreferences('UserA', true, true)],
            notes: ['nE1' => $noteEmail],
            parentsByType: ['Case' => ['case1' => $case1]],
            emails: ['e1' => $email1],
        );

        // Middle table returns lowercase 'usera' while requested user PK is 'UserA' (non-exact collation row).
        $this->queryExecutor->method('execute')->willReturnCallback(function (Select $query): PDOStatement {
            $joins = $query->getJoins();
            $firstJoinTarget = $joins !== [] ? $joins[0]->getTarget() : '';

            if ($firstJoinTarget === EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS) {
                return $this->createPdoStatement([
                    ['entityId' => 'usera', 'emailAddressId' => 'ea1'],
                ]);
            }

            return $this->createPdoStatement([
                ['emailId' => 'e1', 'emailAddressId' => 'ea1'],
            ]);
        });

        // Must fall back to DB-native getRelation() check and suppress the email!
        $userEaRel = $this->createMock(RDBRelation::class);
        $userEaRel->expects($this->once())->method('find')->willReturn(new EntityCollection([$ea1], EmailAddress::ENTITY_TYPE));

        $emailToRel = $this->createMock(RDBRelation::class);
        $emailToRel->expects($this->once())->method('isRelated')->with($ea1)->willReturn(true);

        $this->entityManager->method('getRelation')->willReturnCallback(
            fn (Entity $entity, string $link): RDBRelation => match ($link) {
                'emailAddresses' => $userEaRel,
                'toEmailAddresses' => $emailToRel,
                default => $this->createMock(RDBRelation::class),
            }
        );

        $this->createProcessor()->process();

        $this->assertCount(0, $this->sentEmails);
    }

    public function testEmailReceivedEmailEmailAddressCollationMismatchFallsBackToDbNativeRelationCheck(): void
    {
        $u1 = $this->createUser('u1', 'u1@example.com');
        $email1 = $this->createExistingEmail('EmailA');
        $case1 = $this->createSimpleEntity('Case', 'case1', 'Case One');
        $ea1 = $this->createSimpleEntity(EmailAddress::ENTITY_TYPE, 'ea1', 'u1@example.com');

        $noteEmail = $this->createNote('nE1', Note::TYPE_EMAIL_RECEIVED, 'Case', 'case1', 'Body', (object) [
            'emailId' => 'EmailA',
            'emailName' => 'Subject',
            Note::DATA_ATTR_FROM_STRING => 'sender@example.com',
        ]);

        $this->wireRepositories(
            notifications: [
                $this->createNotification('notif1', Notification::TYPE_NOTE, 'u1', Note::ENTITY_TYPE, 'nE1'),
            ],
            users: ['u1' => $u1],
            preferences: ['u1' => $this->createPreferences('u1', true, true)],
            notes: ['nE1' => $noteEmail],
            parentsByType: ['Case' => ['case1' => $case1]],
            emails: ['EmailA' => $email1],
        );

        // entity_email_address matches exact 'u1', while email_email_address returns lowercase 'emaila' for 'EmailA'.
        $this->queryExecutor->method('execute')->willReturnCallback(function (Select $query): PDOStatement {
            $joins = $query->getJoins();
            $firstJoinTarget = $joins !== [] ? $joins[0]->getTarget() : '';

            if ($firstJoinTarget === EmailAddress::RELATION_ENTITY_EMAIL_ADDRESS) {
                return $this->createPdoStatement([
                    ['entityId' => 'u1', 'emailAddressId' => 'ea1'],
                ]);
            }

            return $this->createPdoStatement([
                ['emailId' => 'emaila', 'emailAddressId' => 'ea1'],
            ]);
        });

        // Must fail closed to DB-native getRelation() check and suppress the email!
        $userEaRel = $this->createMock(RDBRelation::class);
        $userEaRel->expects($this->once())->method('find')->willReturn(new EntityCollection([$ea1], EmailAddress::ENTITY_TYPE));

        $emailToRel = $this->createMock(RDBRelation::class);
        $emailToRel->expects($this->once())->method('isRelated')->with($ea1)->willReturn(true);

        $this->entityManager->method('getRelation')->willReturnCallback(
            fn (Entity $entity, string $link): RDBRelation => match ($link) {
                'emailAddresses' => $userEaRel,
                'toEmailAddresses' => $emailToRel,
                default => $this->createMock(RDBRelation::class),
            }
        );

        $this->createProcessor()->process();

        $this->assertCount(0, $this->sentEmails);
    }

    public function testNonAsciiControlByteAndCrossChunkCollationFallback(): void
    {
        // Part 1: Control-byte (\x01) and accented UTF-8 (é) IDs trigger conservative DB-native getById() fallback.
        $uCtrl = $this->createUser('uCtrl', 'ctrl@example.com');
        $uAccent = $this->createUser('café', 'accent@example.com');
        $note1 = $this->createNote('n1', Note::TYPE_POST, 'Case', 'case1', 'Hello');
        $case1 = $this->createSimpleEntity('Case', 'case1', 'Case One');

        $notificationsSpecial = [
            $this->createNotification('nCtrl', Notification::TYPE_NOTE, "uCtrl\x01", Note::ENTITY_TYPE, 'n1'),
            $this->createNotification('nAccent', Notification::TYPE_NOTE, 'cafe', Note::ENTITY_TYPE, 'n1'),
        ];

        $fallbackProbes = [];
        $this->wireRepositoriesWithCustomUserRepo(
            notifications: $notificationsSpecial,
            userRepo: $this->createBatchRdbRepo(
                User::ENTITY_TYPE,
                fn (): array => [$uCtrl, $uAccent],
                function (string $id) use ($uCtrl, $uAccent, &$fallbackProbes): ?User {
                    $fallbackProbes[] = $id;

                    return match ($id) {
                        "uCtrl\x01" => $uCtrl,
                        'cafe' => $uAccent,
                        default => null,
                    };
                },
            ),
            preferences: [
                'uCtrl' => $this->createPreferences('uCtrl', true, true),
                'café' => $this->createPreferences('café', true, true),
            ],
            notes: ['n1' => $note1],
            parentsByType: ['Case' => ['case1' => $case1]],
        );

        $this->createProcessor()->process();

        $this->assertSame(["uCtrl\x01", 'cafe'], $fallbackProbes);
        $this->assertCount(2, $this->sentEmails);
        $this->assertSame(['ctrl@example.com', 'accent@example.com'], array_map(fn (Email $e): ?string => $e->get('to'), $this->sentEmails));

        // Part 2: Cross-chunk (>200 IDs) MariaDB CI / PG CS isolation.
        // Chunk 1 has 'AbC1' + 199 pads; Chunk 2 has 'abc1'.
        // Under PG CS, DB stores only 'abc1' (not returned in chunk 1, returned in chunk 2).
        // Under MariaDB CI, DB returns 'abc1' for chunk 1's 'AbC1' query; fallback resolves 'AbC1' cleanly.
        $this->setUp();

        $uLower = $this->createUser('abc1', 'abc1@example.com');
        $note2 = $this->createNote('n2', Note::TYPE_POST, 'Case', 'case2', 'Cross-chunk');
        $case2 = $this->createSimpleEntity('Case', 'case2', 'Case Two');

        $notificationsCross = [
            $this->createNotification('cc_first', Notification::TYPE_NOTE, 'AbC1', Note::ENTITY_TYPE, 'n2'),
        ];
        $padUsers = [];
        $padPrefs = ['abc1' => $this->createPreferences('abc1', true, true)];
        for ($i = 1; $i <= 199; $i++) {
            $padId = 'pad_' . $i;
            $notificationsCross[] = $this->createNotification('cc_pad_' . $i, Notification::TYPE_NOTE, $padId, Note::ENTITY_TYPE, 'n2');
            // Inactive pad users so only AbC1 and abc1 send emails.
            $padUsers[$padId] = $this->createUser($padId, null, User::TYPE_REGULAR, false);
        }
        $notificationsCross[] = $this->createNotification('cc_second', Notification::TYPE_NOTE, 'abc1', Note::ENTITY_TYPE, 'n2');

        $chunkIndex = 0;
        $crossFallbacks = [];
        $this->wireRepositoriesWithCustomUserRepo(
            notifications: $notificationsCross,
            userRepo: $this->createBatchRdbRepo(
                User::ENTITY_TYPE,
                function (array $ids) use (&$chunkIndex, $padUsers, $uLower): array {
                    $chunkIndex++;
                    $rows = $this->filterByIds($padUsers, $ids);
                    if ($chunkIndex === 1) {
                        // Simulate MariaDB CI returning 'abc1' when chunk 1 queried 'AbC1'
                        $rows[] = $uLower;
                    } else {
                        // Chunk 2 queries 'abc1' directly
                        $rows[] = $uLower;
                    }

                    return $rows;
                },
                function (string $id) use ($uLower, &$crossFallbacks): ?User {
                    $crossFallbacks[] = $id;

                    return $id === 'AbC1' ? $uLower : null;
                },
            ),
            preferences: $padPrefs,
            notes: ['n2' => $note2],
            parentsByType: ['Case' => ['case2' => $case2]],
        );

        $this->createProcessor()->process();

        $this->assertSame(2, $this->repoBatchFindCounts[User::ENTITY_TYPE] ?? 0);
        $this->assertSame(['AbC1'], $crossFallbacks);
        $this->assertCount(2, $this->sentEmails);
    }

    public function testPreloadPhaseIsolatesMalformedRelatedSkipRebuildAndThrowingChunksWithoutPoisoningCache(): void
    {
        // Case A: Corrupt notification whose getRelated() throws InvalidArgumentException("Empty ID.")
        // MUST NOT abort the batch; valid notification still sends, corrupt row logs error & marks emailIsProcessed=true.
        $u1 = $this->createUser('u1', 'u1@example.com');
        $noteGood = $this->createNote('nGood', Note::TYPE_POST, 'Case', 'cGood', 'Valid post');
        $caseGood = $this->createSimpleEntity('Case', 'cGood', 'Good Case');

        $badRelatedAccessor = $this->createMock(ValueAccessor::class);
        $badRelatedAccessor->method('get')->willReturnCallback(
            function (string $field): ?object {
                if ($field === 'related') {
                    // Exact exception thrown by real LinkParent::create('Note', '')!
                    throw new InvalidArgumentException('Empty ID.');
                }

                return null;
            }
        );
        $badAccessorFactory = $this->createMock(ValueAccessorFactory::class);
        $badAccessorFactory->method('create')->willReturn($badRelatedAccessor);

        $badNotif = new Notification(
            Notification::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'type' => ['type' => AttributeType::VARCHAR],
                    'userId' => ['type' => AttributeType::FOREIGN_ID],
                    'relatedType' => ['type' => AttributeType::FOREIGN_TYPE],
                    'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                    'emailIsProcessed' => ['type' => AttributeType::BOOL],
                ],
                'relations' => [],
            ],
            $this->entityManager,
            $badAccessorFactory,
        );
        $badNotif->set([
            'id' => 'notifBadRelated',
            'type' => Notification::TYPE_NOTE,
            'userId' => 'u1',
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => '',
            'emailIsProcessed' => false,
        ]);
        $badNotif->setAsFetched();

        $goodNotif = $this->createNotification('notifGood', Notification::TYPE_NOTE, 'u1', Note::ENTITY_TYPE, 'nGood');

        $this->wireRepositories(
            notifications: [$badNotif, $goodNotif],
            users: ['u1' => $u1],
            preferences: ['u1' => $this->createPreferences('u1', true, true)],
            notes: ['nGood' => $noteGood],
            parentsByType: ['Case' => ['cGood' => $caseGood]],
        );

        $this->createProcessor()->process();

        $this->assertCount(1, $this->loggedErrors);
        $this->assertStringContainsString('Empty ID.', $this->loggedErrors[0]);
        $this->assertCount(2, $this->savedNotifications);
        $this->assertTrue((bool) $badNotif->get('emailIsProcessed'));
        $this->assertTrue((bool) $goodNotif->get('emailIsProcessed'));
        $this->assertCount(1, $this->sentEmails);
        $this->assertSame('u1@example.com', $this->sentEmails[0]->get('to'));

        // Case B: skipRebuild entity ('Settings') skipped without querying DB, AND throwing chunk in
        // loadEntitiesByRdbBatch() does NOT poison $preloadedIdSet so valid sibling entity in same chunk
        // falls back cleanly via getEntityById() and delivers!
        $this->setUp();

        $uOk = $this->createUser('uOk', 'ok@example.com');
        $noteSettings = $this->createNote('nSettings', Note::TYPE_POST, 'Settings', '1', 'Settings note');
        $noteChunkGood = $this->createNote('nChunkGood', Note::TYPE_POST, 'BrokenBatch', 'goodId', 'Chunk good note');
        $noteChunkBad = $this->createNote('nChunkBad', Note::TYPE_POST, 'BrokenBatch', 'badId', 'Chunk bad note');

        $goodBrokenEntity = $this->createSimpleEntity('BrokenBatch', 'goodId', 'Recovered Entity');

        $notifSettings = $this->createNotification('notifSettings', Notification::TYPE_NOTE, 'uOk', Note::ENTITY_TYPE, 'nSettings');
        $notifChunkBad = $this->createNotification('notifChunkBad', Notification::TYPE_NOTE, 'uOk', Note::ENTITY_TYPE, 'nChunkBad');
        $notifChunkGood = $this->createNotification('notifChunkGood', Notification::TYPE_NOTE, 'uOk', Note::ENTITY_TYPE, 'nChunkGood');

        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('findBySql')->willReturn($this->createSthCollection([$notifSettings, $notifChunkBad, $notifChunkGood]));

        $userRepo = $this->createBatchRdbRepo(User::ENTITY_TYPE, fn (): array => [$uOk], fn (string $id): ?Entity => $id === 'uOk' ? $uOk : null);
        $noteMap = ['nSettings' => $noteSettings, 'nChunkGood' => $noteChunkGood, 'nChunkBad' => $noteChunkBad];
        $noteRepo = $this->createBatchRdbRepo(
            Note::ENTITY_TYPE,
            fn (array $ids): array => $this->filterByIds($noteMap, $ids),
            fn (string $id): ?Entity => $noteMap[$id] ?? null,
        );
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturnCallback(fn (): Email => $this->createNewEmail());

        // Settings repo MUST NEVER be queried during preload because skipRebuild=true!
        $settingsRepo = $this->createMock(RDBRepository::class);
        $settingsRepo->expects($this->never())->method('where');

        // BrokenBatch batch find() throws (e.g. PG SQLSTATE[22P02] on badId in same IN chunk as goodId).
        $brokenSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $brokenSelectBuilder->method('where')->willReturnSelf();
        $brokenSelectBuilder->method('find')->willThrowException(new RuntimeException('Simulated PG 22P02 on batch chunk'));
        $brokenBatchRepo = $this->createMock(RDBRepository::class);
        $brokenBatchRepo->method('where')->willReturn($brokenSelectBuilder);

        // Preferences batch getByIdList() throws -> MUST fall back cleanly to getEntityById(Preferences, 'uOk')!
        $prefsRepo = $this->createMock(PreferencesRepository::class);
        $prefsRepo->method('getByIdList')->willThrowException(new RuntimeException('Simulated prefs batch error'));

        $ormDefs = $this->createMock(OrmDefs::class);
        $ormDefs->method('hasEntity')->willReturnCallback(fn (string $t): bool => $t === 'Settings');
        $ormDefs->method('getEntity')->willReturnCallback(
            fn (string $t): EntityDefs => EntityDefs::fromRaw(['skipRebuild' => true], $t)
        );

        $this->entityManager = $this->createMock(EntityManager::class);
        $composer = $this->createMock(QueryComposerWrapper::class);
        $composer->method('compose')->willReturn('SELECT 1');
        $this->entityManager->method('getQueryBuilder')->willReturnCallback(fn (): QueryBuilder => new QueryBuilder());
        $this->entityManager->method('getQueryComposer')->willReturn($composer);
        $this->entityManager->method('getQueryExecutor')->willReturn($this->queryExecutor);
        $this->entityManager->method('getNewEntity')->willReturnCallback(fn (): Email => $this->createNewEmail());
        $this->entityManager->method('getDefs')->willReturn($ormDefs);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getRDBRepository')->willReturn($notifRepo);
        $this->entityManager->method('getRDBRepositoryByClass')->willReturnCallback(
            fn (string $c): RDBRepository => match ($c) {
                User::class => $userRepo,
                Note::class => $noteRepo,
                Email::class => $emailRepo,
                default => $this->createMock(RDBRepository::class),
            }
        );
        $this->entityManager->method('getRepository')->willReturnCallback(
            fn (string $t): Repository => match ($t) {
                Preferences::ENTITY_TYPE => $prefsRepo,
                'Settings' => $settingsRepo,
                'BrokenBatch' => $brokenBatchRepo,
                default => $this->createMock(RDBRepository::class),
            }
        );
        $this->entityManager->method('getEntityById')->willReturnCallback(
            function (string $t, string $id) use ($uOk, $noteMap, $goodBrokenEntity): ?Entity {
                $this->getEntityByIdCounts[$t] = ($this->getEntityByIdCounts[$t] ?? 0) + 1;

                if ($t === 'BrokenBatch' && $id === 'badId') {
                    throw new RuntimeException('Per-entity BrokenBatch badId failure');
                }

                return match ([$t, $id]) {
                    [User::ENTITY_TYPE, 'uOk'] => $uOk,
                    [Preferences::ENTITY_TYPE, 'uOk'] => $this->createPreferences('uOk', true, true),
                    [Note::ENTITY_TYPE, 'nSettings'] => $noteMap['nSettings'],
                    [Note::ENTITY_TYPE, 'nChunkGood'] => $noteMap['nChunkGood'],
                    [Note::ENTITY_TYPE, 'nChunkBad'] => $noteMap['nChunkBad'],
                    ['BrokenBatch', 'goodId'] => $goodBrokenEntity,
                    default => null,
                };
            }
        );
        $this->entityManager->method('saveEntity')->willReturnCallback(
            function (Entity $entity): void {
                if ($entity instanceof Notification) {
                    $this->savedNotifications[] = $entity;
                }
            }
        );

        $this->createProcessor()->process();

        // badId failed inside per-notification try/catch (logged), goodId was NOT poisoned and delivered!
        $this->assertCount(1, $this->loggedErrors);
        $this->assertStringContainsString('Per-entity BrokenBatch badId failure', $this->loggedErrors[0]);
        $this->assertCount(3, $this->savedNotifications);
        $this->assertTrue((bool) $notifSettings->get('emailIsProcessed'));
        $this->assertTrue((bool) $notifChunkBad->get('emailIsProcessed'));
        $this->assertTrue((bool) $notifChunkGood->get('emailIsProcessed'));
        // goodId delivered with recovered entity name!
        $this->assertCount(1, $this->sentEmails);
        $this->assertSame('ok@example.com', $this->sentEmails[0]->get('to'));
        $this->assertStringContainsString('Recovered Entity', (string) $this->sentEmails[0]->get('body'));
        // Preferences fallback ran cleanly via getEntityById without aborting the batch!
        $this->assertGreaterThanOrEqual(1, $this->getEntityByIdCounts[Preferences::ENTITY_TYPE] ?? 0);

        // Case C: Throwing QueryExecutor during EmailReceived recipient preload falls back cleanly to getRelation()!
        $this->setUp();

        $uEmail = $this->createUser('uEmail', 'uemail@example.com');
        $emailRow = $this->createExistingEmail('em1');
        $caseRow = $this->createSimpleEntity('Case', 'caseEm', 'Email Case');
        $eaRow = $this->createSimpleEntity(EmailAddress::ENTITY_TYPE, 'eaEm', 'uemail@example.com');
        $noteEm = $this->createNote('nEm1', Note::TYPE_EMAIL_RECEIVED, 'Case', 'caseEm', 'Body', (object) [
            'emailId' => 'em1',
            'emailName' => 'Subject',
            Note::DATA_ATTR_FROM_STRING => 'sender@example.com',
        ]);

        $this->wireRepositories(
            notifications: [
                $this->createNotification('notifEm', Notification::TYPE_NOTE, 'uEmail', Note::ENTITY_TYPE, 'nEm1'),
            ],
            users: ['uEmail' => $uEmail],
            preferences: ['uEmail' => $this->createPreferences('uEmail', true, true)],
            notes: ['nEm1' => $noteEm],
            parentsByType: ['Case' => ['caseEm' => $caseRow]],
            emails: ['em1' => $emailRow],
        );

        $this->queryExecutor->method('execute')->willThrowException(new RuntimeException('Simulated recipient batch SQL error'));

        $userEaRel = $this->createMock(RDBRelation::class);
        $userEaRel->expects($this->once())->method('find')->willReturn(new EntityCollection([$eaRow], EmailAddress::ENTITY_TYPE));
        $emailToRel = $this->createMock(RDBRelation::class);
        $emailToRel->expects($this->once())->method('isRelated')->with($eaRow)->willReturn(true);

        $this->entityManager->method('getRelation')->willReturnCallback(
            fn (Entity $entity, string $link): RDBRelation => match ($link) {
                'emailAddresses' => $userEaRel,
                'toEmailAddresses' => $emailToRel,
                default => $this->createMock(RDBRelation::class),
            }
        );

        $this->createProcessor()->process();

        // Suppressed cleanly via fallback getRelation() with 0 errors logged!
        $this->assertCount(0, $this->loggedErrors);
        $this->assertCount(0, $this->sentEmails);
        $this->assertCount(1, $this->savedNotifications);
    }

    public function testLoadSuperParentForNoteStringifiesNonStringScalarName(): void
    {
        $u1 = $this->createUser('u1', 'u1@example.com');
        $caseParent = $this->createSimpleEntity('Case', 'case1', 'Child Case');

        // Super-parent entity whose raw 'name' attribute is an integer scalar (matches BaseEntity::prepareAttributeValue parity)
        $numericNameAccount = new CoreEntity(
            'Account',
            [
                'attributes' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::INT],
                ],
                'relations' => [],
            ],
            $this->entityManager,
        );
        $numericNameAccount->set(['id' => 'accNum', 'name' => 12345]);
        $numericNameAccount->setAsFetched();

        $statusNote = $this->createNote(
            id: 'nStatusScalar',
            type: Note::TYPE_UPDATE,
            parentType: 'Case',
            parentId: 'case1',
            data: (object) ['field' => 'status', 'value' => 'Closed'],
            superParentType: 'Account',
            superParentId: 'accNum',
        );

        $this->wireRepositories(
            notifications: [
                $this->createNotification('notifScalar', Notification::TYPE_NOTE, 'u1', Note::ENTITY_TYPE, 'nStatusScalar'),
            ],
            users: ['u1' => $u1],
            preferences: ['u1' => $this->createPreferences('u1', true, true)],
            notes: ['nStatusScalar' => $statusNote],
            parentsByType: [
                'Case' => ['case1' => $caseParent],
                'Account' => ['accNum' => $numericNameAccount],
            ],
        );

        $this->createProcessor()->process();

        $this->assertCount(1, $this->sentEmails);
        $this->assertSame('12345', $this->renderedPayloads[0]['data']['superParentName'] ?? null);
    }

    public function testPortalUserHardeningChecksInternalNotesDisabledPortalSecondaryPortalAndNoteRelatedAcl(): void
    {
        $portalPrimary = $this->createPortal('pPrimary', 'https://primary.portal.test');
        $portalSecondary = $this->createPortal('pSecondary', 'https://secondary.portal.test');

        $uPortal = $this->createPortalUser('uPortal', 'portal@example.com');
        $uDisabledPortal = $this->createPortalUser('uDisabledPortal', 'disabled-portal@example.com');
        $uRegular = $this->createUser('uRegular', 'regular@example.com');

        $caseAllowed = $this->createSimpleEntity('Case', 'cAllowed', 'Allowed Case');
        $caseDenied = $this->createSimpleEntity('Case', 'cDenied', 'Denied Case');
        $relatedDenied = $this->createSimpleEntity('Account', 'accSecret', 'Secret Related');

        $noteInternal = $this->createNote('nInternal', Note::TYPE_POST, 'Case', 'cAllowed', 'Staff only', isInternal: true);
        $noteDeniedParent = $this->createNote('nDeniedParent', Note::TYPE_POST, 'Case', 'cDenied', 'Other tenant');
        $noteDeniedRelated = $this->createNote(
            id: 'nDeniedRelated',
            type: Note::TYPE_POST,
            parentType: 'Case',
            parentId: 'cAllowed',
            post: 'Linked to secret',
            relatedType: 'Account',
            relatedId: 'accSecret',
        );
        $noteUnknownRepo = $this->createNote('nUnknownRepo', Note::TYPE_POST, 'NonExistentScope', 'x1', 'Unknown');
        $noteSecondaryPortal = $this->createNote(
            id: 'nSecPortal',
            type: Note::TYPE_POST,
            parentType: null,
            parentId: null,
            post: 'Secondary portal announcement',
            targetType: Note::TARGET_PORTALS,
            portalsIds: ['pSecondary'],
        );

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkEntityStream')->willReturnCallback(
            static fn (User $u, Entity $e): bool => $e->getId() !== 'cDenied'
        );
        $aclMgr->method('checkEntityRead')->willReturnCallback(
            static fn (User $u, Entity $e): bool => $e->getId() !== 'cDenied'
        );
        $aclMgr->method('tryCheck')->willReturnCallback(
            static fn (User $u, mixed $subject): bool => !($subject instanceof Entity && $subject->getId() === 'accSecret')
        );
        $aclMgr->method('checkField')->willReturn(true);

        $disabledPortalCalls = 0;
        $aclProvider = $this->createMock(UserAclManagerProvider::class);
        $aclProvider->method('get')->willReturnCallback(
            function (User $u) use ($aclMgr, &$disabledPortalCalls): AclManager {
                if ($u->getId() === 'uDisabledPortal') {
                    $disabledPortalCalls++;

                    throw new NotAvailable('Portal disabled.');
                }

                return $aclMgr;
            }
        );
        $aclProvider->method('resolveActivePortal')->willReturnCallback(
            function (User $u) use ($portalPrimary): ?Portal {
                $this->resolveActivePortalCalls++;

                return $u->getId() === 'uPortal' ? $portalPrimary : null;
            }
        );

        $notifications = [
            // Portal user + internal note -> BLOCKED
            $this->createNotification('n1', Notification::TYPE_NOTE, 'uPortal', Note::ENTITY_TYPE, 'nInternal'),
            // Portal user + denied parent -> BLOCKED
            $this->createNotification('n2', Notification::TYPE_NOTE, 'uPortal', Note::ENTITY_TYPE, 'nDeniedParent'),
            // Disabled portal user on 3 notifications -> BLOCKED, and NotAvailable cached (only 1 provider call!)
            $this->createNotification('n3', Notification::TYPE_NOTE, 'uDisabledPortal', Note::ENTITY_TYPE, 'nDeniedParent'),
            $this->createNotification('n4', Notification::TYPE_MENTION_IN_POST, 'uDisabledPortal', Note::ENTITY_TYPE, 'nDeniedParent'),
            $this->createNotification('n5', Notification::TYPE_NOTE, 'uDisabledPortal', Note::ENTITY_TYPE, 'nSecPortal'),
            // Regular user + note with denied related entity -> BLOCKED (related batch-preloaded!)
            $this->createNotification('n6', Notification::TYPE_NOTE, 'uRegular', Note::ENTITY_TYPE, 'nDeniedRelated'),
            // Unknown parentType without repository -> BLOCKED safely without exception
            $this->createNotification('n7', Notification::TYPE_NOTE, 'uRegular', Note::ENTITY_TYPE, 'nUnknownRepo'),
            // Portal user + no-parent TARGET_PORTALS note targeting secondary active portal -> SENT with secondary URL!
            $this->createNotification('n8', Notification::TYPE_NOTE, 'uPortal', Note::ENTITY_TYPE, 'nSecPortal'),
        ];

        $portalRepo = $this->createMock(PortalRepository::class);
        $portalRepo->method('loadUrlField')->willReturnCallback(
            static function (Portal $portal): void {
                // url already set on fixture
            }
        );

        $userPortalRelBuilder = $this->createMock(RDBRelationSelectBuilder::class);
        $userPortalRelBuilder->method('order')->willReturnSelf();
        $userPortalRelBuilder->method('findOne')->willReturn($portalSecondary);

        $userPortalRel = $this->createMock(RDBRelation::class);
        $userPortalRel->method('where')->willReturn($userPortalRelBuilder);

        $portalUsersMap = [
            'uPortal' => $uPortal,
            'uDisabledPortal' => $uDisabledPortal,
            'uRegular' => $uRegular,
        ];
        $userRepo = $this->createBatchRdbRepo(
            User::ENTITY_TYPE,
            fn (array $ids): array => $this->filterByIds($portalUsersMap, $ids),
            fn (string $id): ?Entity => $portalUsersMap[$id] ?? null,
        );
        $userRepo->method('getRelation')->with($uPortal, 'portals')->willReturn($userPortalRel);

        $this->wireRepositoriesWithCustomUserRepo(
            notifications: $notifications,
            userRepo: $userRepo,
            preferences: [
                'uPortal' => $this->createPreferences('uPortal', true, true),
                'uDisabledPortal' => $this->createPreferences('uDisabledPortal', true, true),
                'uRegular' => $this->createPreferences('uRegular', true, true),
            ],
            notes: [
                'nInternal' => $noteInternal,
                'nDeniedParent' => $noteDeniedParent,
                'nDeniedRelated' => $noteDeniedRelated,
                'nUnknownRepo' => $noteUnknownRepo,
                'nSecPortal' => $noteSecondaryPortal,
            ],
            parentsByType: [
                'Case' => ['cAllowed' => $caseAllowed, 'cDenied' => $caseDenied],
                'Account' => ['accSecret' => $relatedDenied],
            ],
            portalRepo: $portalRepo,
        );

        $this->createProcessor($aclProvider)->process();

        // Only n8 (secondary portal note) should send!
        $this->assertCount(1, $this->sentEmails);
        $this->assertSame('portal@example.com', $this->sentEmails[0]->get('to'));
        $this->assertSame('https://secondary.portal.test/#Notification', $this->renderedPayloads[0]['data']['url'] ?? null);

        // Disabled portal NotAvailable result cached per-run (1 call across 3 notifications, NOT 3)!
        $this->assertSame(1, $disabledPortalCalls);
        // Active portal for uPortal resolved ONCE across getUserLanguage & checkNoteAccessWithoutParent!
        $this->assertSame(1, $this->resolveActivePortalCalls);
        // Related entity (Account accSecret) was batch-preloaded!
        $this->assertSame(1, $this->repoBatchFindCounts['Account'] ?? 0);
        $this->assertSame(0, $this->getEntityByIdCounts['Account'] ?? 0);
        $this->assertSame([], $this->loggedErrors);
    }

    public function testPerNotificationExceptionIsolationAndFinallyCacheCleanup(): void
    {
        $u1 = $this->createUser('u1', 'u1@example.com');
        $u2 = $this->createUser('u2', 'u2@example.com');
        $note1 = $this->createNote('n1', Note::TYPE_POST, 'Case', 'c1', 'Post 1');
        $case1 = $this->createSimpleEntity('Case', 'c1', 'Case v1');
        $case2 = $this->createSimpleEntity('Case', 'c1', 'Case v2');

        $notifications = [
            $this->createNotification('notif1', Notification::TYPE_NOTE, 'u1', Note::ENTITY_TYPE, 'n1'),
            $this->createNotification('notif2', Notification::TYPE_NOTE, 'u2', Note::ENTITY_TYPE, 'n1'),
        ];

        $this->wireRepositories(
            notifications: $notifications,
            users: ['u1' => $u1, 'u2' => $u2],
            preferences: [
                'u1' => $this->createPreferences('u1', true, true),
                'u2' => $this->createPreferences('u2', true, true),
            ],
            notes: ['n1' => $note1],
            parentsByType: ['Case' => ['c1' => $case1]],
        );

        // Throw a RuntimeException on u1 inside HtmlizerFactory::createForUser(); u2 MUST still succeed!
        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->method('createForUser')->willReturnCallback(
            function (User $u): Htmlizer {
                if ($u->getId() === 'u1') {
                    throw new RuntimeException('Simulated per-notification failure');
                }

                return $this->htmlizer;
            }
        );
        $this->htmlizerFactory = $htmlizerFactory;

        $this->createProcessor()->process();

        // u1 error logged, both notifications marked emailIsProcessed & saved, u2 email sent!
        $this->assertCount(1, $this->loggedErrors);
        $this->assertStringContainsString('Simulated per-notification failure', $this->loggedErrors[0]);
        $this->assertCount(2, $this->savedNotifications);
        $this->assertTrue((bool) $this->savedNotifications[0]->get('emailIsProcessed'));
        $this->assertTrue((bool) $this->savedNotifications[1]->get('emailIsProcessed'));
        $this->assertCount(1, $this->sentEmails);
        $this->assertSame('u2@example.com', $this->sentEmails[0]->get('to'));

        // Now verify finally clears caches even when saveEntity() throws mid-run!
        $this->setUp();
        $run = 1;

        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('findBySql')->willReturnCallback(
            function () use (&$run): SthCollection {
                return $this->createSthCollection([
                    $this->createNotification('notif-run-' . $run, Notification::TYPE_NOTE, 'u2', Note::ENTITY_TYPE, 'n1'),
                ]);
            }
        );
        $userRepo = $this->createBatchRdbRepo(User::ENTITY_TYPE, fn (): array => [$u2], fn (string $id): ?Entity => $id === 'u2' ? $u2 : null);
        $noteRepo = $this->createBatchRdbRepo(Note::ENTITY_TYPE, fn (): array => [$note1], fn (string $id): ?Entity => $id === 'n1' ? $note1 : null);
        $caseRepo = $this->createBatchRdbRepo(
            'Case',
            function () use (&$run, $case1, $case2): array {
                return $run === 1 ? [$case1] : [$case2];
            },
            function (string $id) use (&$run, $case1, $case2): ?Entity {
                return $id === 'c1' ? ($run === 1 ? $case1 : $case2) : null;
            },
        );
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturnCallback(fn (): Email => $this->createNewEmail());
        $prefsRepo = $this->createMock(PreferencesRepository::class);
        $prefsRepo->method('getByIdList')->willReturnCallback(
            function (): array {
                $this->preferencesGetByIdListCalls++;

                return ['u2' => $this->createPreferences('u2', true, true)];
            }
        );

        $this->entityManager = $this->createMock(EntityManager::class);
        $composer = $this->createMock(QueryComposerWrapper::class);
        $composer->method('compose')->willReturn('SELECT 1');
        $this->entityManager->method('getQueryBuilder')->willReturnCallback(fn (): QueryBuilder => new QueryBuilder());
        $this->entityManager->method('getQueryComposer')->willReturn($composer);
        $this->entityManager->method('getQueryExecutor')->willReturn($this->queryExecutor);
        $this->entityManager->method('getNewEntity')->willReturnCallback(fn (): Email => $this->createNewEmail());
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getRDBRepository')->willReturnCallback(
            fn (string $t): RDBRepository => $t === Notification::ENTITY_TYPE ? $notifRepo : $caseRepo
        );
        $this->entityManager->method('getRDBRepositoryByClass')->willReturnCallback(
            fn (string $c): RDBRepository => match ($c) {
                User::class => $userRepo,
                Note::class => $noteRepo,
                Email::class => $emailRepo,
                default => $this->createMock(RDBRepository::class),
            }
        );
        $this->entityManager->method('getRepository')->willReturnCallback(
            fn (string $t): Repository => match ($t) {
                Preferences::ENTITY_TYPE => $prefsRepo,
                'Case' => $caseRepo,
                default => $this->createMock(RDBRepository::class),
            }
        );
        $this->entityManager->method('getEntityById')->willReturnCallback(
            function (string $t, string $id) use (&$run, $u2, $note1, $case1, $case2): ?Entity {
                $this->getEntityByIdCounts[$t] = ($this->getEntityByIdCounts[$t] ?? 0) + 1;

                return match ([$t, $id]) {
                    [User::ENTITY_TYPE, 'u2'] => $u2,
                    [Preferences::ENTITY_TYPE, 'u2'] => $this->createPreferences('u2', true, true),
                    [Note::ENTITY_TYPE, 'n1'] => $note1,
                    ['Case', 'c1'] => $run === 1 ? $case1 : $case2,
                    default => null,
                };
            }
        );
        $this->entityManager->method('saveEntity')->willReturnCallback(
            function () use (&$run): void {
                if ($run === 1) {
                    throw new RuntimeException('Save failure run 1');
                }
            }
        );

        $processor = $this->createProcessor();

        try {
            $processor->process();
            $this->fail('Expected RuntimeException on run 1.');
        } catch (RuntimeException $e) {
            $this->assertSame('Save failure run 1', $e->getMessage());
        }

        $run = 2;
        $processor->process();

        // Run 2 loaded fresh Case v2, fresh Preferences, fresh Templates, fresh Htmlizer!
        $this->assertCount(2, $this->sentEmails);
        $this->assertStringContainsString('Case v2', (string) $this->sentEmails[1]->get('body'));
        $this->assertSame(2, $this->repoBatchFindCounts['Case'] ?? 0);
        $this->assertSame(2, $this->preferencesGetByIdListCalls);
        $this->assertSame(2, $this->htmlizerCreateForUserCalls);
        $this->assertSame(2, $this->templateCallCounts['notePost:subject:Case'] ?? 0);
    }

    public function testCustomPreferencesRepoNonRdbParentAndDirectProtectedCallsFallBackCleanly(): void
    {
        $u1 = $this->createUser('u1', 'u1@example.com');
        $prefs1 = $this->createPreferences('u1', true, true);
        $noteNonRdb = $this->createNote('n1', Note::TYPE_POST, 'CustomNonRdb', 'nr1', 'Custom parent post');
        $nonRdbParent = $this->createSimpleEntity('CustomNonRdb', 'nr1', 'Non-RDB Parent');

        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('findBySql')->willReturn($this->createSthCollection([
            $this->createNotification('notif1', Notification::TYPE_NOTE, 'u1', Note::ENTITY_TYPE, 'n1'),
        ]));
        $userRepo = $this->createBatchRdbRepo(User::ENTITY_TYPE, fn (): array => [$u1], fn (string $id): ?Entity => $id === 'u1' ? $u1 : null);
        $noteRepo = $this->createBatchRdbRepo(Note::ENTITY_TYPE, fn (): array => [$noteNonRdb], fn (string $id): ?Entity => $id === 'n1' ? $noteNonRdb : null);
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturnCallback(fn (): Email => $this->createNewEmail());

        $customPrefsRepo = $this->createMock(Repository::class);
        $nonRdbRepo = $this->createMock(Repository::class);

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getRDBRepository')->willReturn($notifRepo);
        $this->entityManager->method('getRDBRepositoryByClass')->willReturnCallback(
            fn (string $c): RDBRepository => match ($c) {
                User::class => $userRepo,
                Note::class => $noteRepo,
                Email::class => $emailRepo,
                default => $this->createMock(RDBRepository::class),
            }
        );
        $this->entityManager->method('getRepository')->willReturnCallback(
            fn (string $t): Repository => match ($t) {
                Preferences::ENTITY_TYPE => $customPrefsRepo,
                'CustomNonRdb' => $nonRdbRepo,
                default => $this->createMock(RDBRepository::class),
            }
        );
        $this->entityManager->method('getEntityById')->willReturnCallback(
            function (string $type, string $id) use ($u1, $prefs1, $noteNonRdb, $nonRdbParent): ?Entity {
                $this->getEntityByIdCounts[$type] = ($this->getEntityByIdCounts[$type] ?? 0) + 1;

                return match ([$type, $id]) {
                    [User::ENTITY_TYPE, 'u1'] => $u1,
                    [Preferences::ENTITY_TYPE, 'u1'] => $prefs1,
                    [Note::ENTITY_TYPE, 'n1'] => $noteNonRdb,
                    ['CustomNonRdb', 'nr1'] => $nonRdbParent,
                    default => null,
                };
            }
        );

        $processor = $this->createExposedProcessor();
        $processor->process();

        $this->assertCount(1, $this->sentEmails);
        $this->assertSame(1, $this->getEntityByIdCounts['CustomNonRdb'] ?? 0);
        // Custom Preferences repo fell back cleanly and cached per-run (1 call, NOT 2 for getUserLanguage!).
        $this->assertSame(1, $this->getEntityByIdCounts[Preferences::ENTITY_TYPE] ?? 0);

        // Direct call outside process() still works with normal getEntityById lookups!
        $processor->callProcessNotificationMentionInPost(
            $this->createNotification('directM', Notification::TYPE_MENTION_IN_POST, 'u1', Note::ENTITY_TYPE, 'n1')
        );
        $this->assertCount(2, $this->sentEmails);
        $this->assertSame(1, $this->getEntityByIdCounts[User::ENTITY_TYPE] ?? 0);
        $this->assertSame(1, $this->getEntityByIdCounts[Note::ENTITY_TYPE] ?? 0);
    }

    /**
     * @param list<Notification> $notifications
     * @param array<string, User> $users
     * @param array<string, Preferences> $preferences
     * @param array<string, Note> $notes
     * @param array<string, array<string, Entity>> $parentsByType
     * @param array<string, Email> $emails
     */
    private function wireRepositories(
        array $notifications,
        array $users,
        array $preferences,
        array $notes,
        array $parentsByType = [],
        array $emails = [],
    ): void {
        $userRepo = $this->createBatchRdbRepo(
            User::ENTITY_TYPE,
            fn (array $ids): array => $this->filterByIds($users, $ids),
            fn (string $id): ?Entity => $users[$id] ?? null,
        );

        $this->wireRepositoriesWithCustomUserRepo(
            notifications: $notifications,
            userRepo: $userRepo,
            preferences: $preferences,
            notes: $notes,
            parentsByType: $parentsByType,
            emails: $emails,
            usersLookup: $users,
        );
    }

    /**
     * @param list<Notification> $notifications
     * @param RDBRepository<Entity> $userRepo
     * @param array<string, Preferences> $preferences
     * @param array<string, Note> $notes
     * @param array<string, array<string, Entity>> $parentsByType
     * @param array<string, Email> $emails
     * @param array<string, User> $usersLookup
     */
    private function wireRepositoriesWithCustomUserRepo(
        array $notifications,
        RDBRepository $userRepo,
        array $preferences,
        array $notes,
        array $parentsByType = [],
        array $emails = [],
        ?PortalRepository $portalRepo = null,
        array $usersLookup = [],
    ): void {
        $notifRepo = $this->createMock(RDBRepository::class);
        $notifRepo->method('findBySql')->willReturn($this->createSthCollection($notifications));

        $noteRepo = $this->createBatchRdbRepo(
            Note::ENTITY_TYPE,
            fn (array $ids): array => $this->filterByIds($notes, $ids),
            fn (string $id): ?Entity => $notes[$id] ?? null,
        );

        $emailRepo = $this->createBatchRdbRepo(
            Email::ENTITY_TYPE,
            fn (array $ids): array => $this->filterByIds($emails, $ids),
            fn (string $id): ?Entity => $emails[$id] ?? null,
            true,
        );

        /** @var array<string, RDBRepository<Entity>> $parentRepos */
        $parentRepos = [];
        foreach ($parentsByType as $type => $entityMap) {
            $parentRepos[$type] = $this->createBatchRdbRepo(
                $type,
                fn (array $ids): array => $this->filterByIds($entityMap, $ids),
                fn (string $id): ?Entity => $entityMap[$id] ?? null,
            );
        }

        $prefsRepo = $this->createMock(PreferencesRepository::class);
        $prefsRepo->method('getByIdList')->willReturnCallback(
            function (array $ids) use ($preferences): array {
                $this->preferencesGetByIdListCalls++;
                $this->preferencesGetByIdListArgs[] = array_values($ids);

                $result = [];
                foreach ($ids as $id) {
                    if (array_key_exists($id, $preferences)) {
                        $result[$id] = $preferences[$id];
                    }
                }

                return $result;
            }
        );

        $resolvedPortalRepo = $portalRepo ?? $this->createMock(PortalRepository::class);

        $this->entityManager->method('hasRepository')->willReturnCallback(
            fn (string $type): bool => isset($parentRepos[$type]) || in_array($type, [
                Notification::ENTITY_TYPE,
                User::ENTITY_TYPE,
                Note::ENTITY_TYPE,
                Email::ENTITY_TYPE,
                Preferences::ENTITY_TYPE,
                Portal::ENTITY_TYPE,
            ], true)
        );

        $this->entityManager->method('getRDBRepository')->willReturnCallback(
            function (string $type) use ($notifRepo, $userRepo, $noteRepo, $emailRepo, $parentRepos): RDBRepository {
                return match ($type) {
                    Notification::ENTITY_TYPE => $notifRepo,
                    User::ENTITY_TYPE => $userRepo,
                    Note::ENTITY_TYPE => $noteRepo,
                    Email::ENTITY_TYPE => $emailRepo,
                    default => $parentRepos[$type] ?? $this->createMock(RDBRepository::class),
                };
            }
        );

        $this->entityManager->method('getRDBRepositoryByClass')->willReturnCallback(
            fn (string $class): RDBRepository => match ($class) {
                User::class => $userRepo,
                Note::class => $noteRepo,
                Email::class => $emailRepo,
                default => $this->createMock(RDBRepository::class),
            }
        );

        $this->entityManager->method('getRepository')->willReturnCallback(
            function (string $type) use ($prefsRepo, $resolvedPortalRepo, $userRepo, $noteRepo, $emailRepo, $parentRepos): Repository {
                return match ($type) {
                    Preferences::ENTITY_TYPE => $prefsRepo,
                    Portal::ENTITY_TYPE => $resolvedPortalRepo,
                    User::ENTITY_TYPE => $userRepo,
                    Note::ENTITY_TYPE => $noteRepo,
                    Email::ENTITY_TYPE => $emailRepo,
                    default => $parentRepos[$type] ?? $this->createMock(RDBRepository::class),
                };
            }
        );

        $this->entityManager->method('getEntityById')->willReturnCallback(
            function (string $type, string $id) use ($usersLookup, $userRepo, $preferences, $notes, $parentsByType, $emails): ?Entity {
                $this->getEntityByIdCounts[$type] = ($this->getEntityByIdCounts[$type] ?? 0) + 1;

                return match ($type) {
                    User::ENTITY_TYPE => $usersLookup[$id] ?? $userRepo->getById($id),
                    Preferences::ENTITY_TYPE => $preferences[$id] ?? null,
                    Note::ENTITY_TYPE => $notes[$id] ?? null,
                    Email::ENTITY_TYPE => $emails[$id] ?? null,
                    default => $parentsByType[$type][$id] ?? null,
                };
            }
        );
    }

    /**
     * @param callable(list<string>): list<Entity> $findByIds
     * @param ?callable(string): ?Entity $getById
     * @return RDBRepository<Entity>&MockObject
     */
    private function createBatchRdbRepo(
        string $entityType,
        callable $findByIds,
        ?callable $getById = null,
        bool $isEmailRepo = false,
    ): RDBRepository {
        /** @var RDBRepository<Entity>&MockObject $repo */
        $repo = $this->createMock(RDBRepository::class);

        $repo->method('getById')->willReturnCallback(
            function (string $id) use ($entityType, $getById): ?Entity {
                $this->repoGetByIdCounts[$entityType] = ($this->repoGetByIdCounts[$entityType] ?? 0) + 1;

                return $getById !== null ? $getById($id) : null;
            }
        );

        if ($isEmailRepo) {
            $repo->method('getNew')->willReturnCallback(fn (): Email => $this->createNewEmail());
        }

        $makeSelectBuilder = function (mixed $initialSelect = null) use ($entityType, $findByIds): RDBSelectBuilder {
            $capturedWhere = [];
            $capturedSelect = $initialSelect;

            $builder = $this->createMock(RDBSelectBuilder::class);
            $builder->method('select')->willReturnCallback(
                function (mixed $select) use (&$capturedSelect, $builder): RDBSelectBuilder {
                    $capturedSelect = $select;

                    return $builder;
                }
            );
            $builder->method('where')->willReturnCallback(
                function (mixed $clause) use (&$capturedWhere, $builder): RDBSelectBuilder {
                    $capturedWhere = is_array($clause) ? $clause : [];

                    return $builder;
                }
            );
            $builder->method('sth')->willReturnCallback(
                function () use ($entityType, $builder): RDBSelectBuilder {
                    $this->repoSthCallCounts[$entityType] = ($this->repoSthCallCounts[$entityType] ?? 0) + 1;

                    return $builder;
                }
            );
            $builder->method('find')->willReturnCallback(
                function () use ($entityType, $findByIds, &$capturedWhere, &$capturedSelect): EntityCollection {
                    $this->repoBatchFindCounts[$entityType] = ($this->repoBatchFindCounts[$entityType] ?? 0) + 1;
                    $this->repoBatchWhereClauses[$entityType][] = $capturedWhere;
                    if ($capturedSelect !== null) {
                        $this->repoBatchSelects[$entityType][] = $capturedSelect;
                    }

                    $rawIds = $capturedWhere['id'] ?? [];
                    $ids = is_array($rawIds) ? array_values($rawIds) : (is_string($rawIds) ? [$rawIds] : []);

                    return new EntityCollection($findByIds($ids), $entityType);
                }
            );
            $builder->method('findOne')->willReturnCallback(
                function () use ($entityType, $findByIds, &$capturedWhere): ?Entity {
                    $this->repoGetByIdCounts[$entityType] = ($this->repoGetByIdCounts[$entityType] ?? 0) + 1;

                    $rawIds = $capturedWhere['id'] ?? [];
                    $ids = is_array($rawIds) ? array_values($rawIds) : (is_string($rawIds) ? [$rawIds] : []);
                    $items = $findByIds($ids);

                    return $items[0] ?? null;
                }
            );

            return $builder;
        };

        $repo->method('select')->willReturnCallback(
            fn (mixed $select): RDBSelectBuilder => $makeSelectBuilder($select)
        );
        $repo->method('where')->willReturnCallback(
            fn (mixed $clause): RDBSelectBuilder => $makeSelectBuilder()->where($clause)
        );

        return $repo;
    }

    /**
     * @template T of Entity
     * @param array<string, T> $map
     * @param list<string> $ids
     * @return list<T>
     */
    private function filterByIds(array $map, array $ids): array
    {
        $result = [];

        foreach ($ids as $id) {
            if (array_key_exists($id, $map)) {
                $result[] = $map[$id];
            }
        }

        return $result;
    }

    private function createValueAccessorFactory(): ValueAccessorFactory
    {
        $factory = $this->createMock(ValueAccessorFactory::class);
        $factory->method('create')->willReturnCallback(
            function (Entity $entity): ValueAccessor {
                $accessor = $this->createMock(ValueAccessor::class);
                $accessor->method('get')->willReturnCallback(
                    function (string $field) use ($entity): ?object {
                        if ($field === 'related') {
                            $type = $entity->get('relatedType');
                            $id = $entity->get('relatedId');

                            if (is_string($type) && $type !== '' && is_string($id) && $id !== '') {
                                return LinkParent::create($type, $id);
                            }

                            return null;
                        }

                        return null;
                    }
                );
                $accessor->method('set')->willReturnCallback(
                    function (string $field, ?object $value) use ($entity): void {
                        if ($value instanceof LinkParent) {
                            $entity->set($field . 'Type', $value->getEntityType());
                            $entity->set($field . 'Id', $value->getId());
                        }
                    }
                );

                return $accessor;
            }
        );

        return $factory;
    }

    private function createNotification(
        string $id,
        string $type,
        ?string $userId,
        ?string $relatedType,
        ?string $relatedId,
    ): Notification {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'type' => ['type' => AttributeType::VARCHAR],
                'userId' => ['type' => AttributeType::FOREIGN_ID],
                'relatedType' => ['type' => AttributeType::FOREIGN_TYPE],
                'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                'emailIsProcessed' => ['type' => AttributeType::BOOL],
            ],
            'relations' => [],
        ];

        $notification = new Notification(
            Notification::ENTITY_TYPE,
            $defs,
            $this->entityManager,
            $this->createValueAccessorFactory(),
        );
        $notification->set([
            'id' => $id,
            'type' => $type,
            'userId' => $userId,
            'relatedType' => $relatedType,
            'relatedId' => $relatedId,
            'emailIsProcessed' => false,
        ]);
        $notification->setAsFetched();

        return $notification;
    }

    private function createUser(
        string $id,
        ?string $emailAddress,
        string $type = User::TYPE_REGULAR,
        bool $isActive = true,
    ): User {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'type' => ['type' => AttributeType::VARCHAR],
                'isActive' => ['type' => AttributeType::BOOL],
                'emailAddress' => ['type' => AttributeType::VARCHAR],
                'portalsIds' => ['type' => AttributeType::JSON_ARRAY, 'isLinkMultipleIdList' => true],
            ],
            'relations' => [
                'portals' => ['type' => Entity::MANY_MANY, 'entity' => Portal::ENTITY_TYPE],
            ],
        ];

        $user = new User(
            User::ENTITY_TYPE,
            $defs,
            $this->entityManager,
            $this->createMock(OrmHelper::class),
        );
        $user->set([
            'id' => $id,
            'type' => $type,
            'isActive' => $isActive,
            'emailAddress' => $emailAddress,
        ]);
        $user->setAsFetched();

        return $user;
    }

    private function createPortalUser(string $id, ?string $emailAddress, bool $isActive = true): User
    {
        return $this->createUser($id, $emailAddress, User::TYPE_PORTAL, $isActive);
    }

    private function createPortal(string $id, string $url, ?string $language = null): Portal
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'url' => ['type' => AttributeType::VARCHAR],
                'customUrl' => ['type' => AttributeType::VARCHAR],
                'language' => ['type' => AttributeType::VARCHAR],
            ],
            'relations' => [],
        ];

        $portal = new Portal(Portal::ENTITY_TYPE, $defs, $this->entityManager);
        $portal->set(['id' => $id, 'url' => $url, 'language' => $language]);
        $portal->setAsFetched();

        return $portal;
    }

    private function createPreferences(
        string $id,
        bool $receiveStream,
        bool $receiveMention,
        ?string $language = null,
    ): Preferences {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'receiveStreamEmailNotifications' => ['type' => AttributeType::BOOL],
                'receiveMentionEmailNotifications' => ['type' => AttributeType::BOOL],
                'language' => ['type' => AttributeType::VARCHAR],
            ],
            'relations' => [],
        ];

        $preferences = new Preferences(Preferences::ENTITY_TYPE, $defs, $this->entityManager);
        $preferences->set([
            'id' => $id,
            'receiveStreamEmailNotifications' => $receiveStream,
            'receiveMentionEmailNotifications' => $receiveMention,
            'language' => $language,
        ]);
        $preferences->setAsFetched();

        return $preferences;
    }

    /**
     * @param list<string> $portalsIds
     */
    private function createNote(
        string $id,
        string $type,
        ?string $parentType,
        ?string $parentId,
        ?string $post = null,
        ?stdClass $data = null,
        ?string $superParentType = null,
        ?string $superParentId = null,
        bool $isInternal = false,
        ?string $relatedType = null,
        ?string $relatedId = null,
        ?string $targetType = null,
        array $portalsIds = [],
    ): Note {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'type' => ['type' => AttributeType::VARCHAR],
                'parentType' => ['type' => AttributeType::FOREIGN_TYPE],
                'parentId' => ['type' => AttributeType::FOREIGN_ID],
                'superParentType' => ['type' => AttributeType::FOREIGN_TYPE],
                'superParentId' => ['type' => AttributeType::FOREIGN_ID],
                'superParentName' => ['type' => AttributeType::VARCHAR],
                'relatedType' => ['type' => AttributeType::FOREIGN_TYPE],
                'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                'post' => ['type' => AttributeType::TEXT],
                'data' => ['type' => AttributeType::JSON_OBJECT],
                'isInternal' => ['type' => AttributeType::BOOL],
                'targetType' => ['type' => AttributeType::VARCHAR],
                'portalsIds' => ['type' => AttributeType::JSON_ARRAY, 'isLinkMultipleIdList' => true],
                'createdById' => ['type' => AttributeType::FOREIGN_ID],
                'createdByName' => ['type' => AttributeType::VARCHAR],
            ],
            'relations' => [
                'superParent' => ['type' => Entity::BELONGS_TO_PARENT],
                'related' => ['type' => Entity::BELONGS_TO_PARENT],
                'portals' => ['type' => Entity::MANY_MANY, 'entity' => Portal::ENTITY_TYPE],
            ],
        ];

        $relations = $this->createMock(Relations::class);
        $relations->method('getOne')->willReturnCallback(
            function (string $relationName) use ($superParentType, $superParentId, $relatedType, $relatedId): ?Entity {
                if ($relationName === 'superParent' && $superParentType !== null && $superParentId !== null) {
                    return $this->entityManager->getEntityById($superParentType, $superParentId);
                }

                if ($relationName === 'related' && $relatedType !== null && $relatedId !== null) {
                    return $this->entityManager->getEntityById($relatedType, $relatedId);
                }

                return null;
            }
        );

        $note = new Note(Note::ENTITY_TYPE, $defs, $this->entityManager, null, $relations);
        $note->set([
            'id' => $id,
            'type' => $type,
            'parentType' => $parentType,
            'parentId' => $parentId,
            'superParentType' => $superParentType,
            'superParentId' => $superParentId,
            'relatedType' => $relatedType,
            'relatedId' => $relatedId,
            'post' => $post,
            'data' => $data,
            'isInternal' => $isInternal,
            'targetType' => $targetType,
            'createdById' => 'uAuthor',
            'createdByName' => 'Author',
        ]);
        if ($portalsIds !== []) {
            $note->set('portalsIds', $portalsIds);
        }
        $note->setAsFetched();

        return $note;
    }

    private function createNewEmail(): Email
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
                'subject' => ['type' => AttributeType::VARCHAR],
                'body' => ['type' => AttributeType::TEXT],
                'isHtml' => ['type' => AttributeType::BOOL],
                'to' => ['type' => AttributeType::VARCHAR],
                'cc' => ['type' => AttributeType::VARCHAR],
                'isSystem' => ['type' => AttributeType::BOOL],
                'parentType' => ['type' => AttributeType::FOREIGN_TYPE],
                'parentId' => ['type' => AttributeType::FOREIGN_ID],
            ],
            'relations' => [],
        ];

        return new Email(Email::ENTITY_TYPE, $defs, $this->entityManager, $this->createValueAccessorFactory());
    }

    private function createExistingEmail(string $id): Email
    {
        $email = $this->createNewEmail();
        $email->set('id', $id);
        $email->setAsFetched();

        return $email;
    }

    private function createSimpleEntity(string $entityType, string $id, string $name): CoreEntity
    {
        $defs = [
            'attributes' => [
                'id' => ['type' => AttributeType::ID],
                'name' => ['type' => AttributeType::VARCHAR],
            ],
            'relations' => [],
        ];

        $entity = new CoreEntity($entityType, $defs, $this->entityManager);
        $entity->set(['id' => $id, 'name' => $name]);
        $entity->setAsFetched();

        return $entity;
    }

    /**
     * @param list<Entity> $entities
     * @return SthCollection<Entity>
     */
    private function createSthCollection(array $entities): SthCollection
    {
        /** @var SthCollection<Entity>&MockObject $collection */
        $collection = $this->createMock(SthCollection::class);
        $collection->method('getIterator')->willReturn(new ArrayIterator($entities));

        return $collection;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function createPdoStatement(array $rows): PDOStatement
    {
        $index = 0;
        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetch')->willReturnCallback(
            function () use ($rows, &$index): array|false {
                if ($index >= count($rows)) {
                    return false;
                }

                return $rows[$index++];
            }
        );

        return $sth;
    }

    /**
     * @return array{MysqlQueryComposer, PostgresqlQueryComposer}
     */
    private function createQueryComposers(): array
    {
        $rawDefsMap = [
            EmailAddress::ENTITY_TYPE => [
                'fields' => [
                    'id' => ['type' => AttributeType::ID],
                    'name' => ['type' => AttributeType::VARCHAR],
                    'lower' => ['type' => AttributeType::VARCHAR],
                    'deleted' => ['type' => AttributeType::BOOL, 'default' => false],
                ],
                'relations' => [],
            ],
        ];

        $provider = $this->createMock(MetadataDataProvider::class);
        $provider->method('get')->willReturn($rawDefsMap);
        $ormMetadata = new OrmMetadata($provider);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(
            fn (string $value): string => "'" . str_replace("'", "''", $value) . "'"
        );

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            function (string $type) use ($rawDefsMap): Entity {
                $defs = [
                    'attributes' => $rawDefsMap[$type]['fields'] ?? [],
                    'relations' => $rawDefsMap[$type]['relations'] ?? [],
                ];

                return new BaseEntity($type, $defs);
            }
        );

        return [
            new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata),
            new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata),
        ];
    }
}

class ExposedBatchProcessor extends Processor
{
    public function callProcessNotificationMentionInPost(Notification $notification): void
    {
        $this->processNotificationMentionInPost($notification);
    }

    public function callProcessNotificationNote(Notification $notification): void
    {
        $this->processNotificationNote($notification);
    }

    public function callProcessNotificationNotePost(Note $note, User $user): void
    {
        $this->processNotificationNotePost($note, $user);
    }

    public function callProcessNotificationNoteStatus(Note $note, User $user): void
    {
        $this->processNotificationNoteStatus($note, $user);
    }

    public function callProcessNotificationNoteEmailReceived(Note $note, User $user): void
    {
        $this->processNotificationNoteEmailReceived($note, $user);
    }
}
