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

use Closure;
use Espo\Core\Acl;
use Espo\Core\Acl\AssignmentChecker\AssignmentCheckerManager;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentCheckerHelper;
use Espo\Core\Acl\SystemRestriction;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Currency\ConfigDataProvider as CurrencyConfig;
use Espo\Core\Di\EntityManagerAware;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldValidation\FieldValidationManager;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Sender as MailSender;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager as CoreEntityManager;
use Espo\Core\PhoneNumber\Sanitizer as PhoneNumberSanitizer;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Converter as WhereConverter;
use Espo\Core\Select\Where\ConverterFactory as WhereConverterFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Core\WebSocket\Submission as WebSocketSubmission;
use Espo\Entities\Email;
use Espo\Entities\GroupEmailFolder;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\User;
use Espo\Entities\UserReaction;
use Espo\Hooks\Notification\WebSocketSubmit as NotificationWebSocketSubmit;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\Crm\Tools\Activities\Upcoming\Params as UpcomingParams;
use Espo\Modules\Crm\Tools\Activities\UpcomingService;
use Espo\ORM\Defs;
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
use Espo\ORM\QueryBuilder as OrmQueryBuilder;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Email\InboxService;
use Espo\Tools\EmailNotification\Processor as EmailNotificationProcessor;
use Espo\Tools\Import\Import;
use Espo\Tools\Stream\MyReactionsService;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\UserReaction\NotificationService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Wave #196: Closure of QA [17:54] remaining 4 findings (HIGH-3 UpcomingService,
 * MEDIUM-2 MyReactionsService + Notification\WebSocketSubmit, LOW-1 InboxService
 * cross-team GroupEmailFolder pre-lock check, LOW-2 NoteAccessControl &
 * EmailNotification\Processor) + QA [18:22] HIGH-1/HIGH-2 Import float PCRE \z /
 * empty decimalMark / French NNBSP.
 */
class Wave196AuditFixesTest extends TestCase
{
    public function testUpcomingServiceDoesNotTruncateAtOffset1000Prevents4000QueryDoSAndReturnsExactTotalAtZeroMaxSize(): void
    {
        $totalRows = 1200;
        $allSqlRows = [];
        $entities = [];

        for ($i = 1; $i <= $totalRows; $i++) {
            $id = sprintf('act-%04d', $i);
            $allSqlRows[] = ['entityType' => Meeting::ENTITY_TYPE, 'id' => $id];

            $m = $this->createMock(CoreEntity::class);
            $m->method('getId')->willReturn($id);
            $m->method('hasLinkParentField')->willReturn(false);
            $entities[$id] = $m;
        }

        $targetUser = $this->createMock(User::class);
        $targetUser->method('getId')->willReturn('u-admin');

        $targetSelect = $this->createMock(SelectBuilder::class);
        $targetSelect->method('from')->willReturnSelf();
        $targetSelect->method('forUser')->willReturnSelf();
        $targetSelect->method('withBoolFilter')->willReturnSelf();
        $targetSelect->method('withPrimaryFilter')->willReturnSelf();
        $targetSelect->method('build')->willReturn(Select::fromRaw(['from' => Meeting::ENTITY_TYPE]));

        $callerSelect = $this->createMock(SelectBuilder::class);
        $callerSelect->method('from')->willReturnSelf();
        $callerSelect->method('clone')->willReturnSelf();
        $callerSelect->method('withStrictAccessControl')->willReturnSelf();
        $callerSelect->method('buildQueryBuilder')->willReturnCallback(static fn (): OrmSelectBuilder => (new OrmSelectBuilder())->from(Meeting::ENTITY_TYPE));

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
            static function () use (&$curOffset, &$curLimit): Union {
                return Union::fromRaw([
                    'queries' => [Select::fromRaw(['from' => Meeting::ENTITY_TYPE])],
                    'offset' => $curOffset,
                    'limit' => $curLimit,
                ]);
            }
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

        $hydrationCalls = 0;
        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->willReturnCallback(static function (string $type, string $id) use ($targetUser, $entities, &$hydrationCalls): mixed {
            if ($type === User::ENTITY_TYPE) {
                return $targetUser;
            }

            if ($type === Meeting::ENTITY_TYPE) {
                $hydrationCalls++;

                return $entities[$id] ?? null;
            }

            return null;
        });
        $em->method('getQueryBuilder')->willReturn($ormQb);
        $em->method('getQueryExecutor')->willReturn($executor);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkUserPermission')->willReturn(true);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkLink')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (mixed $path): mixed => match ($path) {
            ['scopes', Meeting::ENTITY_TYPE, 'activity'] => true,
            ['entityDefs', Meeting::ENTITY_TYPE, 'fields', 'dateStart'] => ['type' => 'datetime'],
            ['entityDefs', Meeting::ENTITY_TYPE, 'fields', 'dateEnd'] => ['type' => 'datetime'],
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

        $svc = new UpcomingService(
            $wcf,
            $sbf,
            $config,
            $metadata,
            $acl,
            $em,
            $serviceContainer,
            $this->createMock(ApplicationConfig::class),
        );

        // 1. offset=990, maxSize=20 -> full 20 items (act-0991..act-1010), NOT truncated to 10!
        $hydrationCalls = 0;
        $page990 = $svc->get('u-admin', new UpcomingParams(offset: 990, maxSize: 20, futureDays: 3, entityTypeList: [Meeting::ENTITY_TYPE]));
        $ids990 = [];
        foreach ($page990->getCollection() as $item) {
            $ids990[] = $item->getId();
        }
        $this->assertCount(20, $ids990, 'QA HIGH-3: offset=990, maxSize=20 must return all 20 items, not truncate at 1000.');
        $this->assertSame('act-0991', $ids990[0]);
        $this->assertSame('act-1010', $ids990[19]);
        $this->assertSame(1200, $page990->getTotal());

        // 2. offset=1000, maxSize=20 -> full 20 items (act-1001..act-1020), NOT empty []!
        $page1000 = $svc->get('u-admin', new UpcomingParams(offset: 1000, maxSize: 20, futureDays: 3, entityTypeList: [Meeting::ENTITY_TYPE]));
        $ids1000 = [];
        foreach ($page1000->getCollection() as $item) {
            $ids1000[] = $item->getId();
        }
        $this->assertCount(20, $ids1000, 'QA HIGH-3: offset=1000 must not hard-truncate to empty list.');
        $this->assertSame('act-1001', $ids1000[0]);
        $this->assertSame(1200, $page1000->getTotal());

        // 3. DoS probe: offset=5000, maxSize=200 (> totalCount 1200) -> 0 getEntityById() calls!
        $hydrationCalls = 0;
        $page5000 = $svc->get('u-admin', new UpcomingParams(offset: 5000, maxSize: 200, futureDays: 3, entityTypeList: [Meeting::ENTITY_TYPE]));
        $this->assertCount(0, $page5000->getCollection());
        $this->assertSame(0, $hydrationCalls, 'QA HIGH-3: offset beyond totalCount must perform 0 N+1 getEntityById() calls.');

        // 4. maxSize=0 with 1200 readable activities (0 denied) -> exact total 1200, NOT -1!
        $zeroPage = $svc->get('u-admin', new UpcomingParams(offset: 0, maxSize: 0, futureDays: 3, entityTypeList: [Meeting::ENTITY_TYPE]));
        $this->assertSame(1200, $zeroPage->getTotal(), 'QA HIGH-3: maxSize=0 with >200 readable rows and 0 denied must return exact total 1200, not -1.');
    }

    public function testMyReactionsServiceRunsNotifyInsideTxLocksUnReactAndNotificationWebSocketSubmitDefersInTx(): void
    {
        // Part A: MyReactionsService::react() calls notifyNote() INSIDE TransactionManager::run()!
        $config = $this->createMock(Config::class);
        $config->method('get')->with('availableReactions')->willReturn(['Like']);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('checkField')->willReturn(true);

        $events = [];
        $inTx = false;

        $userSb = $this->createMock(RDBSelectBuilder::class);
        $userSb->method('where')->willReturnSelf();
        $userSb->method('forUpdate')->willReturnCallback(static function () use (&$events, $userSb): RDBSelectBuilder {
            $events[] = 'lock:User';

            return $userSb;
        });
        $userSb->method('findOne')->willReturn($user);
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('select')->willReturn($userSb);

        $existingReaction = $this->createMock(UserReaction::class);
        $existingReaction->method('getId')->willReturn('ur-existing');
        $existingReaction->method('getType')->willReturn('Like');

        $newReaction = $this->createMock(UserReaction::class);
        $newReaction->method('setParent')->willReturnSelf();
        $newReaction->method('setUser')->willReturnSelf();
        $newReaction->method('setType')->willReturnSelf();

        $reactionSb = $this->createMock(RDBSelectBuilder::class);
        $reactionSb->method('where')->willReturnSelf();
        $reactionSb->method('order')->willReturnSelf();
        $reactionSb->method('forUpdate')->willReturnCallback(static function () use (&$events, $reactionSb): RDBSelectBuilder {
            $events[] = 'lock:UserReaction';

            return $reactionSb;
        });
        $reactionSb->method('find')->willReturn(new EntityCollection([], UserReaction::ENTITY_TYPE));
        $reactionSb->method('findOne')->willReturn($existingReaction);

        $reactionRepo = $this->createMock(RDBRepository::class);
        $reactionRepo->method('select')->willReturn($reactionSb);
        $reactionRepo->method('where')->willReturn($reactionSb);
        $reactionRepo->method('getNew')->willReturn($newReaction);

        $afterCommitCallbacks = [];
        $tm = $this->createMock(TransactionManager::class);
        $tm->method('isStarted')->willReturnCallback(static function () use (&$inTx): bool {
            return $inTx;
        });
        $tm->method('addAfterCommitCallback')->willReturnCallback(static function (Closure $cb) use (&$afterCommitCallbacks): void {
            $afterCommitCallbacks[] = $cb;
        });
        $tm->method('run')->willReturnCallback(static function (Closure $fn) use (&$inTx, &$events, &$afterCommitCallbacks): mixed {
            $inTx = true;
            $events[] = 'tx:start';

            try {
                $res = $fn();
                $events[] = 'tx:commit';
                $inTx = false;
                $cbs = $afterCommitCallbacks;
                $afterCommitCallbacks = [];
                foreach ($cbs as $cb) {
                    $cb();
                }

                return $res;
            } finally {
                $inTx = false;
            }
        });

        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturn(new PDOStatement());

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tm);
        $em->method('getQueryExecutor')->willReturn($executor);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
            [UserReaction::class, $reactionRepo],
        ]);
        $em->method('removeEntity')->willReturnCallback(static function () use (&$events): void {
            $events[] = 'remove:UserReaction';
        });

        $ws = $this->createMock(WebSocketSubmission::class);
        $ws->method('submit')->willReturnCallback(static function (string $topic) use (&$events): void {
            $events[] = 'ws:' . $topic;
        });

        $notifyInsideTx = false;
        $notif = $this->createMock(NotificationService::class);
        $notif->method('notifyNote')->willReturnCallback(static function () use (&$inTx, &$notifyInsideTx, &$events): void {
            $notifyInsideTx = $inTx;
            $events[] = 'notifyNote';
        });

        $note = new Note(Note::ENTITY_TYPE, ['attributes' => [
            'id' => ['type' => 'id'],
            'type' => ['type' => 'varchar'],
            'isInternal' => ['type' => 'bool'],
            'parentType' => ['type' => 'varchar'],
            'parentId' => ['type' => 'id'],
            'relatedType' => ['type' => 'varchar'],
            'relatedId' => ['type' => 'id'],
        ]], $em);
        $note->set(['id' => 'n-1', 'type' => Note::TYPE_POST, 'isInternal' => false]);

        $svc = new MyReactionsService(
            $config,
            $em,
            $user,
            $ws,
            $notif,
            $acl,
            $this->createMock(Metadata::class),
        );

        $svc->react($note, 'Like');
        $this->assertTrue($notifyInsideTx, 'QA MEDIUM-2: MyReactionsService::react() must run notifyNote() INSIDE the User FOR UPDATE transaction.');

        // Part B: unReact() must run inside tx with User FOR UPDATE -> UserReaction FOR UPDATE -> remove -> post-commit WS!
        $events = [];
        $svc->unReact($note, 'Like');
        $this->assertSame(
            ['tx:start', 'lock:User', 'lock:UserReaction', 'remove:UserReaction', 'tx:commit', 'ws:recordUpdate.Note.n-1'],
            $events,
            'QA MEDIUM-2: unReact() must run inside tx with canonical User -> UserReaction FOR UPDATE lock order and post-commit WS.'
        );

        // Part C: Hooks\Notification\WebSocketSubmit must implement EntityManagerAware and defer WS submit until commit!
        $wsNotif = $this->createMock(WebSocketSubmission::class);
        $wsPushCount = 0;
        $wsNotif->method('submit')->willReturnCallback(static function () use (&$wsPushCount): void {
            $wsPushCount++;
        });

        $deferred = [];
        $hookTm = $this->createMock(TransactionManager::class);
        $hookTm->method('isStarted')->willReturn(true);
        $hookTm->method('addAfterCommitCallback')->willReturnCallback(static function (Closure $cb) use (&$deferred): void {
            $deferred[] = $cb;
        });

        $hookEm = $this->createMock(CoreEntityManager::class);
        $hookEm->method('getTransactionManager')->willReturn($hookTm);

        $wsHook = new NotificationWebSocketSubmit($wsNotif);
        $this->assertInstanceOf(EntityManagerAware::class, $wsHook, 'QA MEDIUM-2: Notification\\WebSocketSubmit must implement EntityManagerAware.');
        $wsHook->setEntityManager($hookEm);

        $notification = $this->createMock(Notification::class);
        $notification->method('isNew')->willReturn(true);
        $notification->method('getUserId')->willReturn('u-recipient');

        $wsHook->afterSave($notification, SaveOptions::fromAssoc([]));

        $this->assertSame(0, $wsPushCount, 'QA MEDIUM-2: Notification WS push must be deferred while transaction is active.');
        $this->assertCount(1, $deferred);
        $deferred[0]();
        $this->assertSame(1, $wsPushCount);
    }

    public function testInboxServiceRejectsCrossTeamGroupEmailFolderBeforeAcquiringForShareLock(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-team1');
        $user->method('isPortal')->willReturn(false);

        $victimFolder = $this->createMock(GroupEmailFolder::class);
        $victimFolder->method('getId')->willReturn('gf-team2-victim');

        $forShareCalled = false;
        $gfSb = $this->createMock(RDBSelectBuilder::class);
        $gfSb->method('where')->willReturnSelf();
        $gfSb->method('order')->willReturnSelf();
        $gfSb->method('forShare')->willReturnCallback(static function () use (&$forShareCalled, $gfSb): RDBSelectBuilder {
            $forShareCalled = true;

            return $gfSb;
        });
        $gfSb->method('find')->willReturn(new EntityCollection([$victimFolder], GroupEmailFolder::ENTITY_TYPE));

        $gfRepo = $this->createMock(RDBRepository::class);
        $gfRepo->method('select')->willReturn($gfSb);

        $emailSb = $this->createMock(RDBSelectBuilder::class);
        $emailSb->method('where')->willReturnSelf();
        $emailSb->method('find')->willReturn(new EntityCollection([], Email::ENTITY_TYPE));
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('select')->willReturn($emailSb);

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn(null);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->never())->method('run');

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepositoryByClass')->willReturnMap([
            [GroupEmailFolder::class, $gfRepo],
            [Email::class, $emailRepo],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('checkReadAll')->with($user, GroupEmailFolder::ENTITY_TYPE)->willReturn(false);
        $aclManager->method('getLevel')->with($user, GroupEmailFolder::ENTITY_TYPE, Table::ACTION_READ)->willReturn(Table::LEVEL_TEAM);
        $aclManager->method('checkEntityRead')->willReturn(false);

        $inbox = new InboxService(
            $user,
            $em,
            $aclManager,
            $this->createMock(Log::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(WebSocketSubmission::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $caught = false;

        try {
            $inbox->moveToFolder('em-1', 'group:gf-team2-victim');
        } catch (Forbidden) {
            $caught = true;
        }

        $this->assertTrue($caught, 'QA LOW-1: Cross-team GroupEmailFolder must throw Forbidden.');
        $this->assertFalse($forShareCalled, 'QA LOW-1: Cross-team victim GroupEmailFolder must NOT be locked FOR SHARE before entity READ ACL check.');
    }

    public function testNoteAccessControlChecksNoteParentRelatedAclFailsClosedOnEmptyTargetTypeAndDefaultsNullPersonNameFormat(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (mixed $key): mixed => match ($key) {
            ['entityDefs', Contact::ENTITY_TYPE, 'fields', Field::NAME, 'type'] => 'personName',
            default => null,
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(false);

        // Case 1: Note.parent field READ forbidden -> parentName MUST be cleared even if Account.name is allowed!
        $aclNoteParentDenied = $this->createMock(AclManager::class);
        $aclNoteParentDenied->method('checkScope')->willReturn(true);
        $aclNoteParentDenied->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $scope): array => $scope === Note::ENTITY_TYPE ? ['parent'] : []
        );
        $aclNoteParentDenied->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoteParentDenied->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclNoteParentDenied->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => !($scope === Note::ENTITY_TYPE && $field === 'parent')
        );

        $provider1 = $this->createMock(UserAclManagerProvider::class);
        $provider1->method('get')->willReturn($aclNoteParentDenied);

        $ctrl1 = new NoteAccessControl($provider1, $metadata);
        $ctrl1->setEntityManager($em);

        $note1 = new Note(Note::ENTITY_TYPE, ['attributes' => [
            'id' => ['type' => 'id'],
            'type' => ['type' => 'varchar'],
            'parentType' => ['type' => 'varchar'],
            'parentId' => ['type' => 'id'],
            'parentName' => ['type' => 'varchar'],
            'data' => ['type' => 'jsonObject'],
        ]], $em);
        $note1->set([
            'id' => 'n-1',
            'type' => Note::TYPE_POST,
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => 'acc-1',
            'parentName' => 'Secret Account',
        ]);

        $ctrl1->apply($note1, $user);
        $this->assertFalse($note1->has('parentName'), 'QA LOW-2: Note.parent field READ denied must scrub parentName.');

        // Case 2: Empty parentType with populated parentName -> fail closed and clear parentName!
        $aclAllowAll = $this->createMock(AclManager::class);
        $aclAllowAll->method('checkScope')->willReturn(true);
        $aclAllowAll->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclAllowAll->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclAllowAll->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclAllowAll->method('checkField')->willReturn(true);

        $provider2 = $this->createMock(UserAclManagerProvider::class);
        $provider2->method('get')->willReturn($aclAllowAll);

        $ctrl2 = new NoteAccessControl($provider2, $metadata);
        $ctrl2->setEntityManager($em);

        $noteEmptyType = new Note(Note::ENTITY_TYPE, ['attributes' => [
            'id' => ['type' => 'id'],
            'type' => ['type' => 'varchar'],
            'parentType' => ['type' => 'varchar'],
            'parentId' => ['type' => 'id'],
            'parentName' => ['type' => 'varchar'],
            'data' => ['type' => 'jsonObject'],
        ]], $em);
        $noteEmptyType->set([
            'id' => 'n-2',
            'type' => Note::TYPE_POST,
            'parentType' => '',
            'parentName' => 'Orphan Leak',
        ]);

        $ctrl2->apply($noteEmptyType, $user);
        $this->assertFalse($noteEmptyType->has('parentName'), 'QA LOW-2: Empty parentType must fail closed and scrub parentName.');

        // Case 3: personNameFormat=null (defaults to firstLast) with Contact.middleName forbidden -> parentName MUST NOT be over-scrubbed!
        $aclNoMiddle = $this->createMock(AclManager::class);
        $aclNoMiddle->method('checkScope')->willReturn(true);
        $aclNoMiddle->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $scope): array => $scope === Contact::ENTITY_TYPE ? ['middleName'] : []
        );
        $aclNoMiddle->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoMiddle->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclNoMiddle->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => !($scope === Contact::ENTITY_TYPE && $field === 'middleName')
        );

        $provider3 = $this->createMock(UserAclManagerProvider::class);
        $provider3->method('get')->willReturn($aclNoMiddle);

        $nullConfig = $this->createMock(Config::class);
        $nullConfig->method('get')->with('personNameFormat')->willReturn(null);

        $ctrl3 = new NoteAccessControl($provider3, $metadata);
        $ctrl3->setEntityManager($em);
        $ctrl3->setConfig($nullConfig);

        $noteContact = new Note(Note::ENTITY_TYPE, ['attributes' => [
            'id' => ['type' => 'id'],
            'type' => ['type' => 'varchar'],
            'parentType' => ['type' => 'varchar'],
            'parentId' => ['type' => 'id'],
            'parentName' => ['type' => 'varchar'],
            'data' => ['type' => 'jsonObject'],
        ]], $em);
        $noteContact->set([
            'id' => 'n-3',
            'type' => Note::TYPE_POST,
            'parentType' => Contact::ENTITY_TYPE,
            'parentId' => 'con-1',
            'parentName' => 'Alice Smith',
        ]);

        $ctrl3->apply($noteContact, $user);
        $this->assertSame('Alice Smith', $noteContact->get('parentName'), 'QA LOW-2: personNameFormat=null must default to firstLast and not over-scrub when only middleName is forbidden.');
    }

    public function testEmailNotificationProcessorEnforcesPersonNameAndEmailSubjectSplitFieldAclOnStatusNotes(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-recip');
        $user->method('isActive')->willReturn(true);
        $user->method('isPortal')->willReturn(false);
        $user->method('getEmailAddress')->willReturn('recip@example.com');

        $contactParent = $this->createMock(Entity::class);
        $contactParent->method('getEntityType')->willReturn(Contact::ENTITY_TYPE);
        $contactParent->method('getId')->willReturn('con-1');
        $contactParent->method('get')->willReturnCallback(static fn (string $k): mixed => $k === Field::NAME ? 'Secret Person' : null);

        $emailSuperParent = $this->createMock(Entity::class);
        $emailSuperParent->method('getEntityType')->willReturn(Email::ENTITY_TYPE);
        $emailSuperParent->method('getId')->willReturn('em-1');

        $note = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([Note::ENTITY_TYPE, ['attributes' => [
                'id' => ['type' => 'id'],
                'type' => ['type' => 'varchar'],
                'parentType' => ['type' => 'varchar'],
                'parentId' => ['type' => 'id'],
                'superParentType' => ['type' => 'varchar'],
                'superParentId' => ['type' => 'id'],
                'superParentName' => ['type' => 'varchar'],
                'createdByName' => ['type' => 'varchar'],
                'data' => ['type' => 'jsonObject'],
            ]], $this->createMock(EntityManager::class)])
            ->onlyMethods(['loadParentNameField', 'getSuperParent'])
            ->getMock();
        $note->set([
            'id' => 'n-status',
            'type' => Note::TYPE_STATUS,
            'parentType' => Contact::ENTITY_TYPE,
            'parentId' => 'con-1',
            'superParentType' => Email::ENTITY_TYPE,
            'superParentId' => 'em-1',
            'superParentName' => 'Confidential Subject',
            'createdByName' => 'Bob',
            'data' => (object) ['value' => 'Active'],
        ]);
        $note->method('getSuperParent')->willReturn($emailSuperParent);

        // Contact.name checkField is true, BUT Contact.firstName is forbidden; Email.name checkField is true, BUT Email.subject is forbidden!
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('checkEntityRead')->willReturn(true);
        $aclManager->method('checkEntityStream')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => !(
                ($scope === Contact::ENTITY_TYPE && $field === 'firstName') ||
                ($scope === Email::ENTITY_TYPE && $field === 'subject')
            )
        );

        $aclProvider = $this->createMock(UserAclManagerProvider::class);
        $aclProvider->method('get')->willReturn($aclManager);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getEntityById')->willReturnCallback(static fn (string $type, string $id): ?Entity => match ($type) {
            Contact::ENTITY_TYPE => $contactParent,
            Email::ENTITY_TYPE => $emailSuperParent,
            default => null,
        });
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailEntity = $this->createMock(Email::class);
        $emailEntity->method('set')->willReturnSelf();
        $emailEntity->method('setSubject')->willReturnSelf();
        $emailEntity->method('setBody')->willReturnSelf();
        $emailEntity->method('setIsHtml')->willReturnSelf();
        $emailEntity->method('addToAddress')->willReturnSelf();
        $emailEntity->method('setParent')->willReturnSelf();
        $emailRepo->method('getNew')->willReturn($emailEntity);
        $em->method('getRDBRepository')->with(Email::ENTITY_TYPE)->willReturn($emailRepo);
        $em->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);
        $em->method('getNewEntity')->with(Email::ENTITY_TYPE)->willReturn($emailEntity);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (mixed $key): mixed => match ($key) {
            'scopes.Contact.statusField' => 'status',
            ['entityDefs', Contact::ENTITY_TYPE, 'fields', Field::NAME, 'type'] => 'personName',
            default => null,
        });

        $capturedTemplateData = null;
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(
            function (Entity $e, string $tpl, ?array $data = null) use (&$capturedTemplateData): string {
                if ($capturedTemplateData === null) {
                    $capturedTemplateData = $data;
                }

                return 'rendered';
            }
        );
        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->method('createNoAcl')->willReturn($htmlizer);
        $htmlizerFactory->method('createForUser')->willReturn($htmlizer);
        $htmlizerFactory->method('create')->willReturn($htmlizer);

        $tplManager = $this->createMock(TemplateFileManager::class);
        $tplManager->method('getTemplate')->willReturn('tpl');

        $mailSender = $this->createMock(MailSender::class);
        $mailSender->method('withParams')->willReturnSelf();
        $emailSender = $this->createMock(EmailSender::class);
        $emailSender->method('create')->willReturn($mailSender);

        $language = $this->createMock(Language::class);
        $language->method('translateLabel')->willReturn('Contact');
        $language->method('translateOption')->willReturn('Active');

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWith')->willReturn($language);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(null);

        $appConfig = $this->createMock(ApplicationConfig::class);
        $appConfig->method('getSiteUrl')->willReturn('https://crm.example.test');

        $noteAccessControl = $this->createMock(NoteAccessControl::class);

        $languageFactory = $this->createMock(LanguageFactory::class);
        $languageFactory->method('create')->willReturn($language);

        $processor = new EmailNotificationProcessor(
            $em,
            $htmlizerFactory,
            $emailSender,
            $config,
            $injectableFactory,
            $tplManager,
            $metadata,
            $language,
            $this->createMock(Log::class),
            $noteAccessControl,
            $appConfig,
            $aclProvider,
            $languageFactory,
        );

        $method = new ReflectionMethod(EmailNotificationProcessor::class, 'processNotificationNoteStatus');
        $method->invoke($processor, $note, $user);

        $this->assertIsArray($capturedTemplateData);
        $this->assertSame('', $capturedTemplateData['parentName'] ?? null, 'QA LOW-2: Forbidden Contact.firstName must scrub status notification parentName.');
        $this->assertArrayHasKey('superParentName', $capturedTemplateData);
        $this->assertNull($capturedTemplateData['superParentName'], 'QA LOW-2: Forbidden Email.subject must scrub status notification superParentName.');
    }

    public function testImportTransformFloatStringRejectsEmbeddedNewlineEmptyDecimalMarkAndAcceptsFrenchNnbsp(): void
    {
        $import = new Import(
            $this->createMock(AclManager::class),
            $this->createMock(EntityManager::class),
            $this->createMock(Metadata::class),
            $this->createMock(User::class),
            $this->createMock(FileStorageManager::class),
            $this->createMock(ServiceContainer::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(Log::class),
            $this->createMock(FieldValidationManager::class),
            $this->createMock(PhoneNumberSanitizer::class),
            $this->createMock(CurrencyConfig::class),
            $this->createMock(SystemRestriction::class),
            $this->createMock(AssignmentCheckerManager::class),
            $this->createMock(AssignmentCheckerHelper::class),
            $this->createMock(InjectableFactory::class),
            $this->createMock(SelectBuilderFactory::class),
        );

        $method = new ReflectionMethod(Import::class, 'transformFloatString');

        // QA [18:22] HIGH-1: Embedded \n must NOT slip past PCRE $ and silently truncate to 12.0!
        $this->assertNull($method->invoke($import, ',', "12\n,34"), 'QA HIGH-1: Embedded newline in comma float must return null.');
        $this->assertNull($method->invoke($import, '.', "12\n.34"), 'QA HIGH-1: Embedded newline in dot float must return null.');
        $this->assertNull($method->invoke($import, ',', "1.234\n,56"), 'QA HIGH-1: Embedded newline after grouped digits must return null.');

        // QA [18:22] HIGH-2: Empty decimalMark must return null cleanly, NEVER throw PHP 8 ValueError!
        $this->assertNull($method->invoke($import, '', '12.34'), 'QA HIGH-2: Empty decimalMark must return null instead of ValueError.');

        // QA [18:22] MEDIUM: French narrow no-break space (U+202F) thousand separator must be accepted!
        $this->assertSame('1234.56', $method->invoke($import, ',', "1\u{202F}234,56"), 'French NNBSP thousand separator must normalize cleanly.');
    }
}
