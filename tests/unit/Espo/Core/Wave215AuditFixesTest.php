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
use Espo\Core\Acl\Cache\Clearer as AclCacheClearer;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\DataManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\LinkMultiple;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FieldProcessing\Relation\LinkMultipleSaver;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\Importer;
use Espo\Core\Mail\Importer\AutoReplyDetector;
use Espo\Core\Mail\Importer\Data as ImporterData;
use Espo\Core\Mail\Importer\DefaultImporter;
use Espo\Core\Mail\Importer\DefaultParentFinder;
use Espo\Core\Mail\Importer\DuplicateFinder;
use Espo\Core\Mail\Importer\EmailSaver;
use Espo\Core\Mail\Importer\ParentFinder;
use Espo\Core\Mail\Message;
use Espo\Core\Mail\Parser;
use Espo\Core\Mail\ParserFactory;
use Espo\Core\Mail\Parsers\MailMimeParser;
use Espo\Core\Name\Field;
use Espo\Core\Notification\AssignmentNotificator;
use Espo\Core\Notification\AssignmentNotificatorFactory;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Record\Output\FilterProvider;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Hooks\Team\ClearAclCache as TeamClearAclCache;
use Espo\Hooks\User\ClearAclCache as UserClearAclCache;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\ORM\BaseEntity;
use Espo\ORM\DataLoader\Loader;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Locker\Locker;
use Espo\ORM\Mapper\RDBMapper;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Query\Update;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Relation\RDBRelations;
use Espo\ORM\Repository\Option\UnrelateOptions;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Repositories\Email as EmailRepository;
use Espo\Services\Attachment as AttachmentRecordService;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Email\ImportEmlService;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;

/**
 * Wave #215 TDD regressions closing:
 * 1. QA [10:05] Wave #213 Red-Team HIGH-1, MEDIUM-2, MEDIUM-3 (Hooks/{Team,User}/ClearAclCache):
 *    - Independent $needsUnfetchedDefaultTeamName rollback when User selected defaultTeamId without defaultTeamName.
 *    - Scalar SELECT name FROM team lookup when $team lacks name (without mutating $team).
 *    - LIFO multi-team unrelate rollback restoration & instanceof BaseEntity guard on Team\ClearAclCache.
 * 2. QA [10:05] Wave #213 Red-Team MEDIUM-1 (ORM/BaseEntity & RDBRelations):
 *    - Real User.userData HAS_ONE (foreignName: "id"): exclude userDataName from foreign ID attribute list so
 *      set/clear(userDataName) neither clears the relation nor resets staged setData['userData'].
 * 3. QA [10:05] Wave #213 Red-Team MEDIUM-4 (Services/Attachment):
 *    - PostgreSQL SET TRANSACTION ISOLATION LEVEL REPEATABLE READ failure aborts tx (25P02); roll back and retry
 *      cleanly with $seenIds instead of querying inside an aborted PG transaction.
 * 4. Wave #214 Strict 6-Class Audit (ImportEml):
 *    - Repositories\Email::fillAccount(): enforce parent.account READ field ACL.
 *    - DefaultParentFinder: enforce Email.parent READ in getFromReplied() and Lead.createdAccount READ + full reload.
 *    - DefaultImporter: enforce parent/replied teams READ field ACL and move lockExclusive() inside try.
 *    - ImportEmlService: fail closed on Portal / inactive users directly passed to service.
 */
class Wave215AuditFixesTest extends TestCase
{
    public function testClearAclCachePartialUserDefaultTeamNameScalarLookupAndMultiTeamLifo(): void
    {
        $userDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'userName' => ['type' => Entity::VARCHAR],
                'defaultTeamId' => ['type' => Entity::FOREIGN_ID],
                'defaultTeamName' => ['type' => Entity::FOREIGN],
            ],
        ];

        $teamNamesById = [
            'team-1' => 'Team One',
            'team-2' => 'Team Two',
        ];
        $dbDefaultTeamId = 'team-1';

        $loader = $this->createMock(Loader::class);
        $loader->method('load')->willReturnCallback(
            static function (Entity $entity) use (&$dbDefaultTeamId, $teamNamesById): void {
                if (!$entity->hasFetched('defaultTeamId')) {
                    $entity->setFetched('defaultTeamId', $dbDefaultTeamId);
                }
                if (!$entity->has('defaultTeamId')) {
                    $entity->set('defaultTeamId', $dbDefaultTeamId);
                }
                $name = $dbDefaultTeamId !== null ? ($teamNamesById[$dbDefaultTeamId] ?? null) : null;
                if (!$entity->hasFetched('defaultTeamName')) {
                    $entity->setFetched('defaultTeamName', $name);
                }
                if (!$entity->has('defaultTeamName')) {
                    $entity->set('defaultTeamName', $name);
                }
                if (!$entity->has('userName')) {
                    $entity->set('userName', 'alice');
                    $entity->setFetched('userName', 'alice');
                }
            }
        );

        $sthOne = $this->createMock(PDOStatement::class);
        $sthOne->method('rowCount')->willReturn(1);

        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(
            function (mixed $query) use (&$dbDefaultTeamId, $sthOne, $teamNamesById): PDOStatement {
                if ($query instanceof Update) {
                    $dbDefaultTeamId = null;

                    return $sthOne;
                }

                if ($query instanceof Select) {
                    $raw = $query->getRaw();
                    $where = $raw['whereClause'] ?? [];
                    $id = is_array($where) ? ($where[Attribute::ID] ?? null) : null;
                    $name = is_string($id) ? ($teamNamesById[$id] ?? false) : false;

                    $sthSelect = $this->createMock(PDOStatement::class);
                    $sthSelect->method('fetchColumn')->willReturn($name);

                    return $sthSelect;
                }

                return $sthOne;
            }
        );

        $rollbackCbs = [];
        $tx = $this->createMock(TransactionManager::class);
        $tx->method('getLevel')->willReturn(1);
        $tx->method('addAfterCommitCallback');
        $tx->method('addAfterRollbackCallback')->willReturnCallback(
            static function (Closure $cb) use (&$rollbackCbs): void {
                $rollbackCbs[] = $cb;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($executor);
        $em->method('getTransactionManager')->willReturn($tx);

        $team1 = $this->createMock(Team::class);
        $team1->method('getId')->willReturn('team-1');
        $team1->method('has')->willReturnCallback(static fn (string $a): bool => $a === Field::NAME);
        $team1->method('get')->willReturnCallback(static fn (string $a): mixed => $a === Field::NAME ? 'Team One' : null);

        $team2 = $this->createMock(Team::class);
        $team2->method('getId')->willReturn('team-2');
        $team2->method('has')->willReturnCallback(static fn (string $a): bool => $a === Field::NAME);
        $team2->method('get')->willReturnCallback(static fn (string $a): mixed => $a === Field::NAME ? 'Team Two' : null);

        $teamHook = new TeamClearAclCache($this->createMock(AclCacheClearer::class), $this->createMock(DataManager::class));
        $teamHook->setEntityManager($em);

        $userHook = new UserClearAclCache($this->createMock(AclCacheClearer::class), $this->createMock(DataManager::class));
        $userHook->setEntityManager($em);

        $makePartialUser = static function () use ($userDefs, $em, $loader): User {
            return new class (User::ENTITY_TYPE, $userDefs, $em, $loader) extends User {
                /**
                 * @param array{
                 *   attributes?: array<string, array<string, mixed>>,
                 *   relations?: array<string, array<string, mixed>>,
                 *   fields?: array<string, array<string, mixed>>
                 * } $defs
                 */
                public function __construct(
                    string $entityType,
                    array $defs,
                    EntityManager $em,
                    Loader $loader
                ) {
                    BaseEntity::__construct($entityType, $defs, $em, null, null, $loader);
                }
            };
        };

        // 1. QA [10:05] HIGH-1: Partially-loaded User with select(['id', 'defaultTeamId']) — defaultTeamId IS fetched,
        //    defaultTeamName is NOT fetched. Mid-tx lazy load populates defaultTeamName=null & flips isPartiallyLoaded=false.
        //    Rollback MUST restore defaultTeamName='Team One' (for both Team and User hooks).
        foreach (['team', 'user'] as $mode) {
            $dbDefaultTeamId = 'team-1';
            $rollbackCbs = [];

            $partialUser = $makePartialUser();
            $partialUser->set(Attribute::ID, 'u-partial-' . $mode);
            $partialUser->set('defaultTeamId', 'team-1');
            $partialUser->setAsFetched();
            $partialUser->setAsPartiallyLoaded();

            if ($mode === 'team') {
                $teamHook->afterUnrelate($team1, 'users', $partialUser, UnrelateOptions::fromAssoc([]));
            } else {
                $userHook->afterUnrelate($partialUser, 'teams', $team1, UnrelateOptions::fromAssoc([]));
            }

            // Trigger lazy-load inside tx (reads uncommitted NULL defaultTeamName and flips isPartiallyLoaded=false):
            $this->assertSame('alice', $partialUser->get('userName'));
            $this->assertFalse($partialUser->isPartiallyLoaded());
            $this->assertNull($partialUser->get('defaultTeamName'));

            // Outer tx rolls back:
            $dbDefaultTeamId = 'team-1';
            foreach (array_reverse($rollbackCbs) as $cb) {
                $cb();
            }

            $this->assertSame('team-1', $partialUser->get('defaultTeamId'));
            $this->assertSame(
                'Team One',
                $partialUser->get('defaultTeamName'),
                "QA [10:05] HIGH-1 ($mode hook): Partial User with fetched defaultTeamId & unfetched defaultTeamName must restore defaultTeamName after rollback."
            );
            $this->assertSame('Team One', $partialUser->getFetched('defaultTeamName'));
            $this->assertFalse($partialUser->isAttributeWritten('defaultTeamName'));
        }

        // 2. QA [10:05] MEDIUM-2: Team lacks 'name' attribute; scalar SELECT name FROM team fetches 'Team One'
        //    so a User that became fully loaded mid-tx restores 'Team One' instead of clearing defaultTeamName to null.
        $dbDefaultTeamId = 'team-1';
        $rollbackCbs = [];

        $stubTeam = $this->createMock(Team::class);
        $stubTeam->method('getId')->willReturn('team-1');
        $stubTeam->method('has')->willReturn(false);

        $userForScalar = new CoreEntity(User::ENTITY_TYPE, $userDefs, $em, null, null, $loader);
        $userForScalar->set(Attribute::ID, 'u-scalar-1');
        $userForScalar->setAsFetched();
        $userForScalar->setAsPartiallyLoaded();

        $teamHook->afterUnrelate($stubTeam, 'users', $userForScalar, UnrelateOptions::fromAssoc([]));
        $this->assertSame('alice', $userForScalar->get('userName'));
        $this->assertFalse($userForScalar->isPartiallyLoaded());

        $dbDefaultTeamId = 'team-1';
        foreach (array_reverse($rollbackCbs) as $cb) {
            $cb();
        }

        $this->assertSame(
            'Team One',
            $userForScalar->get('defaultTeamName'),
            'QA [10:05] MEDIUM-2: When Team lacks loaded name, ClearAclCache must resolve team name via read-only scalar SELECT so rollback restores real defaultTeamName.'
        );
        $this->assertSame('Team One', $userForScalar->getFetched('defaultTeamName'));

        // 3. QA [10:05] MEDIUM-3: Sequential unrelate of team-1 then team-2 inside the same tx on a partially-loaded
        //    User, followed by LIFO rollback (cb2 runs first restoring team-2, then cb1 runs second): cb1 MUST restore
        //    original team-1 / 'Team One' instead of leaving team-2 in memory!
        $dbDefaultTeamId = 'team-1';
        $rollbackCbs = [];

        $multiTeamUser = new CoreEntity(User::ENTITY_TYPE, $userDefs, $em, null, null, $loader);
        $multiTeamUser->set(Attribute::ID, 'u-multi-1');
        $multiTeamUser->setAsFetched();
        $multiTeamUser->setAsPartiallyLoaded();

        $teamHook->afterUnrelate($team1, 'users', $multiTeamUser, UnrelateOptions::fromAssoc([]));
        // Mid-tx DB changes defaultTeamId to team-2 and unrelates team-2:
        $dbDefaultTeamId = 'team-2';
        $teamHook->afterUnrelate($team2, 'users', $multiTeamUser, UnrelateOptions::fromAssoc([]));
        // Lazy-load mid-tx sees null:
        $this->assertNull($multiTeamUser->get('defaultTeamId'));
        $this->assertNull($multiTeamUser->get('defaultTeamName'));

        // Outer tx rolls back in LIFO order (cb2 then cb1):
        $dbDefaultTeamId = 'team-1';
        foreach (array_reverse($rollbackCbs) as $cb) {
            $cb();
        }

        $this->assertSame(
            'team-1',
            $multiTeamUser->get('defaultTeamId'),
            'QA [10:05] MEDIUM-3: LIFO rollback of sequential multi-team unrelate must restore original team-1.'
        );
        $this->assertSame('team-1', $multiTeamUser->getFetched('defaultTeamId'));
        $this->assertSame('Team One', $multiTeamUser->get('defaultTeamName'));
        $this->assertSame('Team One', $multiTeamUser->getFetched('defaultTeamName'));
    }

    public function testBaseEntityAndRdbRelationsExcludeUserDataNameFromHasOneForeignId(): void
    {
        // Real User.json:655-660 metadata shape: userData HAS_ONE with foreignName: "id".
        $userDefsArray = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'userDataId' => ['type' => Entity::FOREIGN, 'relation' => 'userData', 'foreign' => Attribute::ID],
                'userDataName' => ['type' => Entity::FOREIGN, 'relation' => 'userData', 'foreign' => Attribute::ID],
            ],
            'relations' => [
                'userData' => ['type' => Entity::HAS_ONE, 'entity' => 'UserData', 'foreign' => 'user'],
            ],
        ];

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with(User::ENTITY_TYPE)->willReturn(EntityDefs::fromRaw($userDefsArray, User::ENTITY_TYPE));

        $em = $this->createMock(EntityManager::class);
        $ormHelper = $this->createMock(OrmHelper::class);

        $userDataEntity = new CoreEntity('UserData', ['attributes' => [Attribute::ID => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]]], $em);
        $userDataEntity->set([Attribute::ID => 'ud-1', 'name' => 'ud-1']);

        $mapper = $this->createMock(RDBMapper::class);
        $mapper->method('selectRelated')->willReturn($userDataEntity);

        $em->method('getDefs')->willReturn($defs);
        $em->method('getMapper')->willReturn($mapper);

        $relations = new RDBRelations($em);
        $user = new User(User::ENTITY_TYPE, $userDefsArray, $em, $ormHelper, null, $relations);
        $relations->setEntity($user);
        $user->set([
            Attribute::ID => 'u-1',
            'userDataId' => 'ud-1',
            'userDataName' => 'ud-1',
        ]);
        $user->setAsFetched();

        // 1. userDataName MUST be excluded from getHasOneForeignIdAttributeList('userData').
        $this->assertSame(
            ['userDataId'],
            $user->getHasOneForeignIdAttributeList('userData'),
            'QA [10:05] MEDIUM-1: User.userData foreignName:id must not classify userDataName as a HAS_ONE foreign ID.'
        );

        // 2. set(['userDataId' => 'ud-1', 'userDataName' => null]) must NOT clear relation.
        $user->set(['userDataId' => 'ud-1', 'userDataName' => null]);
        $this->assertFalse($user->hasClearedHasOneRelation('userData'));
        $this->assertSame($userDataEntity, $relations->getOne('userData'));

        // 3. clear('userDataName') + set('userDataId', 'ud-2') must NOT clear relation.
        $user->clear('userDataName');
        $user->set('userDataId', 'ud-2');
        $this->assertFalse($user->hasClearedHasOneRelation('userData'));
        $this->assertSame($userDataEntity, $relations->getOne('userData'));

        // 4. relations->set('userData', $ud) followed by set/clear('userDataName') must NOT reset setData['userData'].
        $relations->set('userData', $userDataEntity);
        $this->assertTrue($relations->isSet('userData'));
        $user->set('userDataName', null);
        $this->assertTrue(
            $relations->isSet('userData'),
            'QA [10:05] MEDIUM-1: Updating userDataName must not wipe staged RDBRelations::$setData[userData].'
        );
        $user->clear('userDataName');
        $this->assertTrue($relations->isSet('userData'));
        $this->assertSame($userDataEntity, $relations->getOne('userData'));

        // 5. Explicit set('userDataId', null) STILL clears relation properly.
        $user->set('userDataId', null);
        $this->assertTrue($user->hasClearedHasOneRelation('userData'));
        $this->assertNull($relations->getOne('userData'));
    }

    public function testAttachmentServiceFindRecoversFromPostgresSetTransactionAbort25P02(): void
    {
        $aborted = false;
        $inTx = false;
        $setTxCalls = 0;

        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            return $inTx;
        });
        $pdo->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn('pgsql');
        $pdo->method('exec')->willReturnCallback(
            static function (string $sql) use (&$aborted, &$setTxCalls): int|false {
                if (str_contains($sql, 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')) {
                    $setTxCalls++;
                    $aborted = true;

                    throw new PDOException('SQLSTATE[25001]: Active SQL transaction');
                }

                return 0;
            }
        );

        $txRuns = 0;
        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('getLevel')->willReturn(0);
        $txManager->method('run')->willReturnCallback(
            static function (Closure $fn, ?Closure $beforeStart = null) use (&$inTx, &$aborted, &$txRuns): mixed {
                $txRuns++;
                if ($beforeStart !== null) {
                    $beforeStart();
                }

                $inTx = true;
                try {
                    return $fn();
                } finally {
                    $inTx = false;
                    $aborted = false; // Simulated ROLLBACK/COMMIT clears aborted state.
                }
            }
        );

        $att1 = new Attachment(Attachment::ENTITY_TYPE, [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $att1->set([Attribute::ID => 'att-pg-1', 'name' => 'pg.pdf']);

        $rdbSb = $this->createMock(RDBSelectBuilder::class);
        $rdbSb->method('find')->willReturnCallback(
            static function () use (&$aborted, $att1): EntityCollection {
                if ($aborted) {
                    throw new PDOException('SQLSTATE[25P02]: In failed sql transaction: current transaction is aborted');
                }

                return new EntityCollection([$att1], Attachment::ENTITY_TYPE);
            }
        );

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturn($rdbSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getPDO')->willReturn($pdo);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getRDBRepository')->with(Attachment::ENTITY_TYPE)->willReturn($repo);

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturnSelf();
        $coreSb->method('withStrictAccessControl')->willReturnSelf();
        $coreSb->method('withSearchParams')->willReturnSelf();
        $coreSb->method('withAdditionalApplierClassNameList')->willReturnSelf();
        $coreSb->method('buildQueryBuilder')->willReturnCallback(
            static fn (): SelectBuilder => SelectBuilder::create()->from(Attachment::ENTITY_TYPE)
        );

        $sbFactory = $this->createMock(SelectBuilderFactory::class);
        $sbFactory->method('create')->willReturn($coreSb);

        $applierProvider = $this->createMock(ApplierClassNameListProvider::class);
        $applierProvider->method('get')->willReturn([]);

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);

        $filterProvider = $this->createMock(FilterProvider::class);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            static fn (string $class): object => match ($class) {
                SelectBuilderFactory::class => $sbFactory,
                ListLoadProcessor::class => $listLoadProcessor,
                FilterProvider::class => $filterProvider,
                default => throw new RuntimeException("Unexpected $class"),
            }
        );
        $injectableFactory->method('create')->willReturn($applierProvider);

        $user = $this->createMock(User::class);
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->with(Attachment::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('checkEntityRead')->with($att1)->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(null);

        $ref = new ReflectionClass(AttachmentRecordService::class);
        /** @var AttachmentRecordService $service */
        $service = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('entityType')->setValue($service, Attachment::ENTITY_TYPE);
        $service->setEntityManager($em);
        $service->setUser($user);
        $service->setAcl($acl);
        $service->setMetadata($metadata);
        $service->setInjectableFactory($injectableFactory);
        $service->setConfig($this->createMock(Config::class));

        $caughtAborted = null;
        $result = null;
        try {
            $result = $service->find(SearchParams::create()->withMaxSize(10));
        } catch (PDOException $e) {
            $caughtAborted = $e;
        }

        $this->assertNull(
            $caughtAborted,
            'QA [10:05] MEDIUM-4: PG SET TRANSACTION failure must not leave transaction aborted (25P02): ' . ($caughtAborted?->getMessage() ?? '')
        );
        $this->assertNotNull($result);

        $this->assertSame(1, $result->getTotal());
        $this->assertCount(1, $result->getCollection());
        $this->assertSame(1, $setTxCalls, 'SET TRANSACTION should be attempted once and not repeated on fallback.');
        $this->assertGreaterThanOrEqual(2, $txRuns, 'QA [10:05] MEDIUM-4: Aborted PG snapshot tx must roll back before retrying with $seenIds.');
    }

    public function testWave214ImportEmlStrictAuditFieldAclLockerCleanupAndPortalGuard(): void
    {
        $etProp = new ReflectionProperty(BaseEntity::class, 'entityType');

        // 1. HIGH-A: Repositories\Email::fillAccount() must enforce parent.account READ field ACL!
        $account = $this->createMock(Account::class);
        $account->method('hasId')->willReturn(true);
        $account->method('getId')->willReturn('acc-1');
        $etProp->setValue($account, Account::ENTITY_TYPE);

        $contact = $this->createMock(Contact::class);
        $contact->method('getId')->willReturn('c-1');
        $contact->method('get')->willReturnCallback(static fn (string $a): mixed => $a === 'accountId' ? 'acc-1' : null);
        $contact->method('getRelationParam')->willReturn(Account::ENTITY_TYPE);
        $etProp->setValue($contact, Contact::ENTITY_TYPE);

        $accRepo = $this->createMock(RDBRepository::class);
        $accRepo->method('getById')->with('acc-1')->willReturn($account);

        $emRepo = $this->createMock(EntityManager::class);
        $emRepo->method('getRDBRepositoryByClass')->with(Account::class)->willReturn($accRepo);

        $emailEntity = $this->createMock(Email::class);
        $emailEntity->method('isNew')->willReturn(true);
        $emailEntity->method('getParent')->willReturn($contact);
        $emailEntity->expects($this->never())->method('setAccount');

        $aclHideContactAccount = $this->createMock(Acl::class);
        $aclHideContactAccount->method('checkEntityRead')->with($account)->willReturn(true);
        $aclHideContactAccount->method('checkScope')->with(Account::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $aclHideContactAccount->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field, string $action): bool =>
                !($scope === Contact::ENTITY_TYPE && $field === 'account' && $action === Table::ACTION_READ)
        );

        $refEmailRepo = new ReflectionClass(EmailRepository::class);
        /** @var EmailRepository $emailRepoInstance */
        $emailRepoInstance = $refEmailRepo->newInstanceWithoutConstructor();
        $refEmailRepo->getProperty('entityManager')->setValue($emailRepoInstance, $emRepo);

        $emailRepoInstance->fillAccount($emailEntity, true, $aclHideContactAccount);

        // 2. HIGH-B: DefaultParentFinder must check Email.parent READ in getFromReplied() AND
        //    Lead.createdAccount READ in getByReferencesItem()!
        $emailDefs = EntityDefs::fromRaw([
            'fields' => [
                Field::PARENT => [
                    'type' => 'linkParent',
                    'entityList' => [Account::ENTITY_TYPE, Contact::ENTITY_TYPE, Lead::ENTITY_TYPE],
                ],
            ],
        ], Email::ENTITY_TYPE);
        $defsMock = $this->createMock(Defs::class);
        $defsMock->method('getEntity')->with(Email::ENTITY_TYPE)->willReturn($emailDefs);

        $lead = $this->createMock(Lead::class);
        $lead->method('getId')->willReturn('lead-1');
        $lead->method('getStatus')->willReturn(Lead::STATUS_CONVERTED);
        $lead->method('getCreatedAccount')->willReturn($account);
        $etProp->setValue($lead, Lead::ENTITY_TYPE);

        $repliedEmail = $this->createMock(Email::class);
        $repliedEmail->method('getId')->willReturn('email-replied-1');
        $repliedEmail->method('getParent')->willReturn($account);
        $etProp->setValue($repliedEmail, Email::ENTITY_TYPE);

        $emFinder = $this->createMock(EntityManager::class);
        $emFinder->method('getDefs')->willReturn($defsMock);
        $emFinder->method('hasRepository')->willReturn(true);
        $emFinder->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [Lead::ENTITY_TYPE, 'lead-1'] => $lead,
                [Account::ENTITY_TYPE, 'acc-1'] => $account,
                default => null,
            }
        );

        $userMock = $this->createMock(User::class);
        $userMock->method('getId')->willReturn('u-1');

        $aclHideFields = $this->createMock(Acl::class);
        $aclHideFields->method('checkEntityRead')->willReturn(true);
        $aclHideFields->method('checkScope')->willReturn(true);
        $aclHideFields->method('checkField')->willReturnCallback(
            static function (string $scope, string $field, string $action): bool {
                if ($scope === Email::ENTITY_TYPE && $field === Field::PARENT && $action === Table::ACTION_READ) {
                    return false;
                }
                if ($scope === Lead::ENTITY_TYPE && $field === 'createdAccount' && $action === Table::ACTION_READ) {
                    return false;
                }

                return true;
            }
        );

        $aclMgrFinder = $this->createMock(AclManager::class);
        $aclMgrFinder->method('createUserAcl')->with($userMock)->willReturn($aclHideFields);

        $finder = new DefaultParentFinder($emFinder, $this->createMock(Config::class), $this->createMock(Metadata::class));
        $finder->setAclManager($aclMgrFinder);

        // 2a. getFromReplied() with Email.parent READ = false must return null!
        $msgNoRef = $this->createMock(Message::class);
        $msgNoRef->method('getHeader')->willReturn(null);

        $incomingWithReplied = $this->createMock(Email::class);
        $incomingWithReplied->method('getReplied')->willReturn($repliedEmail);
        $incomingWithReplied->method('getFromAddress')->willReturn(null);
        $incomingWithReplied->method('getReplyToAddressList')->willReturn([]);
        $incomingWithReplied->method('getToAddressList')->willReturn([]);

        $this->assertNull(
            $finder->findForUser($incomingWithReplied, $msgNoRef, $userMock),
            'Wave #214 Audit HIGH-B: getFromReplied() must enforce Email.parent READ field ACL.'
        );

        // 2b. getByReferencesItem() with Lead.createdAccount READ = false must return $lead (not $account)!
        $msgLeadRef = $this->createMock(Message::class);
        $msgLeadRef->method('getHeader')->willReturnCallback(
            static fn (string $h): ?string => $h === 'References' ? '<Lead/lead-1/1700000000/1@espo>' : null
        );
        $incomingNoReplied = $this->createMock(Email::class);
        $incomingNoReplied->method('getReplied')->willReturn(null);
        $incomingNoReplied->method('getFromAddress')->willReturn(null);
        $incomingNoReplied->method('getReplyToAddressList')->willReturn([]);
        $incomingNoReplied->method('getToAddressList')->willReturn([]);

        $this->assertSame(
            $lead,
            $finder->findForUser($incomingNoReplied, $msgLeadRef, $userMock),
            'Wave #214 Audit HIGH-B: getByReferencesItem() must enforce Lead.createdAccount READ field ACL before switching to converted Account.'
        );

        // 3. MEDIUM-A + MEDIUM-B:
        //    - DefaultImporter: when Locker::lockExclusive() throws, parsed attachments MUST be cleaned up!
        //    - DefaultImporter: parent.teams READ = false must block inheriting parent teams!
        $inlineAtt = $this->createMock(Attachment::class);
        $inlineAtt->method('hasId')->willReturn(true);
        $inlineAtt->method('getId')->willReturn('inline-lock-fail-1');

        $removedAttachments = [];
        $lockerThrows = $this->createMock(Locker::class);
        $lockerThrows->method('lockExclusive')->willThrowException(new RuntimeException('Simulated lock failure'));

        $emailNew = new Email(
            Email::ENTITY_TYPE,
            [
                'attributes' => [
                    Attribute::ID => ['type' => Entity::ID],
                    Field::NAME => ['type' => Entity::VARCHAR],
                    'status' => ['type' => Entity::VARCHAR],
                    'isHtml' => ['type' => Entity::BOOL],
                    'isBeingImported' => ['type' => Entity::BOOL],
                    'isImported' => ['type' => Entity::BOOL],
                    'isAutoReply' => ['type' => Entity::BOOL],
                    'messageId' => ['type' => Entity::VARCHAR],
                    'dateSent' => ['type' => Entity::DATETIME],
                    'body' => ['type' => Entity::TEXT],
                    'teamsIds' => ['type' => Entity::JSON_ARRAY],
                    'usersIds' => ['type' => Entity::JSON_ARRAY],
                    'attachmentsIds' => ['type' => Entity::JSON_ARRAY],
                    'parentId' => ['type' => Entity::FOREIGN_ID],
                    'parentType' => ['type' => Entity::FOREIGN_TYPE],
                    'addressNameMap' => ['type' => Entity::JSON_OBJECT],
                ],
                'relations' => [
                    Field::PARENT => ['type' => Entity::BELONGS_TO_PARENT],
                    Field::TEAMS => ['type' => Entity::MANY_MANY],
                    'users' => ['type' => Entity::MANY_MANY],
                ],
            ],
            $emFinder,
            $this->createMock(ValueAccessorFactory::class)
        );
        $emailNew->set('teamsIds', []);
        $emailNew->set('usersIds', []);

        $emailRepoNew = $this->createMock(RDBRepository::class);
        $emailRepoNew->method('getNew')->willReturn($emailNew);

        $emLockFail = $this->createMock(EntityManager::class);
        $emLockFail->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepoNew);
        $emLockFail->method('getLocker')->willReturn($lockerThrows);
        $emLockFail->method('getDefs')->willReturn($defsMock);
        $emLockFail->method('removeEntity')->willReturnCallback(
            static function (Entity $e) use (&$removedAttachments): void {
                $removedAttachments[] = $e->getId();
            }
        );

        $parserMock = $this->createMock(Parser::class);
        $parserMock->method('hasHeader')->willReturn(false);
        $parserMock->method('getAddressData')->willReturn(null);
        $parserMock->method('getAddressList')->willReturn([]);
        $parserMock->method('getAddressNameMap')->willReturn((object) []);
        $parserMock->method('getInlineAttachmentList')->willReturn([$inlineAtt]);

        $parserFactory = $this->createMock(ParserFactory::class);
        $parserFactory->method('create')->willReturn($parserMock);

        $notificatorFactory = $this->createMock(AssignmentNotificatorFactory::class);
        $notificatorFactory->method('createByClass')->willReturn($this->createMock(AssignmentNotificator::class));

        $importer = new DefaultImporter(
            $emLockFail,
            $this->createMock(Config::class),
            $notificatorFactory,
            $parserFactory,
            $this->createMock(LinkMultipleSaver::class),
            $this->createMock(DuplicateFinder::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ParentFinder::class),
            $this->createMock(AutoReplyDetector::class),
            $this->createMock(EmailSaver::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $lockThrew = false;
        try {
            $importer->import($this->createMock(Message::class), ImporterData::create());
        } catch (RuntimeException) {
            $lockThrew = true;
        }

        $this->assertTrue($lockThrew);
        $this->assertSame(
            ['inline-lock-fail-1'],
            $removedAttachments,
            'Wave #214 Audit MEDIUM-B: lockExclusive() failure must still clean up parsed inline attachments.'
        );

        // 3b. MEDIUM-A: processEmailWithParent() must check parent.teams READ field ACL!
        $teamEntity = $this->createMock(Team::class);
        $teamEntity->method('getId')->willReturn('team-secret');

        $parentWithTeams = $this->createMock(Account::class);
        $parentWithTeams->method('getId')->willReturn('acc-parent-1');
        $parentWithTeams->method('getLinkMultipleIdList')->with(Field::TEAMS)->willReturn(['team-secret']);
        $etProp->setValue($parentWithTeams, Account::ENTITY_TYPE);

        $emTeams = $this->createMock(EntityManager::class);
        $emTeams->method('hasRepository')->with(Account::ENTITY_TYPE)->willReturn(true);
        $emTeams->method('getEntityById')->with(Team::ENTITY_TYPE, 'team-secret')->willReturn($teamEntity);

        $configTeams = $this->createMock(Config::class);
        $configTeams->method('get')->with('emailKeepParentTeamsEntityList')->willReturn([Account::ENTITY_TYPE]);

        $aclHideParentTeams = $this->createMock(Acl::class);
        $aclHideParentTeams->method('checkEntityRead')->with($teamEntity)->willReturn(true);
        $aclHideParentTeams->method('getPermissionLevel')->with('assignmentPermission')->willReturn(Table::LEVEL_ALL);
        $aclHideParentTeams->method('checkField')->willReturnCallback(
            static function (string $scope, string $field, string $action): bool {
                if ($scope === Email::ENTITY_TYPE && $field === Field::TEAMS && $action === Table::ACTION_EDIT) {
                    return true;
                }
                if ($scope === Account::ENTITY_TYPE && $field === Field::TEAMS && $action === Table::ACTION_READ) {
                    return false;
                }

                return true;
            }
        );

        $importerTeams = new DefaultImporter(
            $emTeams,
            $configTeams,
            $notificatorFactory,
            $parserFactory,
            $this->createMock(LinkMultipleSaver::class),
            $this->createMock(DuplicateFinder::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ParentFinder::class),
            $this->createMock(AutoReplyDetector::class),
            $this->createMock(EmailSaver::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $targetEmail = $this->createMock(Email::class);
        $targetEmail->method('get')->willReturnCallback(static fn (string $a): mixed => match ($a) {
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => 'acc-parent-1',
            default => null,
        });
        $targetEmail->expects($this->never())->method('addTeamId');

        $mProcessParent = (new ReflectionClass(DefaultImporter::class))->getMethod('processEmailWithParent');
        $mProcessParent->invoke($importerTeams, $targetEmail, $parentWithTeams, $userMock, $aclHideParentTeams);

        // 4. ImportEmlService::import() must fail closed when called directly with a Portal user!
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);

        $fsSvc = $this->createMock(FileStorageManager::class);
        $fsSvc->method('getContents')->willReturn("Subject: Test\r\n\r\nBody");

        $svc = new ImportEmlService(
            $this->createMock(Importer::class),
            $this->createMock(DuplicateFinder::class),
            $this->createMock(EntityManager::class),
            $fsSvc,
            $this->createMock(MailMimeParser::class),
        );

        $portalDenied = false;
        try {
            $svc->import($this->createMock(Attachment::class), 'u-portal', $portalUser);
        } catch (Forbidden) {
            $portalDenied = true;
        }

        $this->assertTrue(
            $portalDenied,
            'Wave #214 Audit MEDIUM-B: ImportEmlService::import() must reject Portal users directly with Forbidden.'
        );
    }
}
