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

use DateTimeImmutable;
use DateTimeZone;
use Espo\Classes\Acl\Attachment\AccessChecker as InternalAttachmentAccessChecker;
use Espo\Classes\AclPortal\Attachment\AccessChecker as PortalAttachmentAccessChecker;
use Espo\Classes\Select\Note\BoolFilters\SkipOwn;
use Espo\Core\Acl;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\ApplicationState;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\Date;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\HookManager;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\EntityFactory;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Portal\Acl\DefaultAccessChecker as PortalDefaultAccessChecker;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\Core\Record\ServiceFactory as RecordServiceFactory;
use Espo\Core\Select\AccessControl\Filter as AccessControlFilter;
use Espo\Core\Select\AccessControl\FilterFactory as AccessControlFilterFactory;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\Attachment;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Opportunity;
use Espo\Modules\Crm\Tools\Opportunity\Report\DateRange;
use Espo\Modules\Crm\Tools\Opportunity\Report\SalesByMonth;
use Espo\Modules\Crm\Tools\Opportunity\Report\Util as ReportUtil;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Mapper\RDBMapper;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Query\Part\Expression;
use Espo\ORM\Query\Part\Order;
use Espo\ORM\Query\Part\Where\OrGroup;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\QueryComposer\QueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Services\Note as NoteService;
use Espo\Tools\Export\AdditionalFieldsLoaderFactory;
use Espo\Tools\Export\Export;
use Espo\Tools\Export\Params as ExportParams;
use Espo\Tools\Export\ProcessorFactory;
use Espo\Tools\Export\ProcessorParamsHandlerFactory;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\Service as StreamService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

/**
 * Wave #225: 6-Class Audit Closure covering 8 verified real bugs across
 * commits 2e705cf573, 6ce1fe4ee6, and f163006b45.
 */
class Wave225SixClassAuditClosureTest extends TestCase
{
    public function testFinding1NoteServiceFailsClosedWhenPortalUserAclManagerProviderUnavailable(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->willThrowException(new RuntimeException('DI failure'));

        $ref = new ReflectionClass(NoteService::class);
        /** @var NoteService $service */
        $service = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('injectableFactory')->setValue($service, $injectableFactory);
        $ref->getProperty('user')->setValue($service, $portalUser);

        $resolve = new ReflectionMethod(NoteService::class, 'resolveUserAclManager');

        $threwForbidden = false;
        try {
            $resolve->invoke($service, $portalUser);
        } catch (Forbidden) {
            $threwForbidden = true;
        }

        $this->assertTrue(
            $threwForbidden,
            'Finding #1: Services\\Note::resolveUserAclManager() must fail closed with Forbidden when Portal UserAclManagerProvider is unavailable.'
        );
    }

    public function testFinding2AttachmentRepositoryPreventsMvccToctouLiveFileDeletionAndPreWriteOverwrite(): void
    {
        $inPdoTx = false;
        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$inPdoTx): bool {
            $inPdoTx = true;
            return true;
        });
        $pdo->method('rollBack')->willReturnCallback(static function () use (&$inPdoTx): bool {
            $inPdoTx = false;
            return true;
        });
        $pdo->method('commit')->willReturnCallback(static function () use (&$inPdoTx): bool {
            $inPdoTx = false;
            return true;
        });
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$inPdoTx): bool {
            return $inPdoTx;
        });
        $pdo->method('exec')->willReturn(0);
        $qc = $this->createMock(QueryComposer::class);
        $qc->method('composeCreateSavepoint')->willReturn('SAVEPOINT sp');
        $qc->method('composeReleaseSavepoint')->willReturn('RELEASE SAVEPOINT sp');
        $qc->method('composeRollbackToSavepoint')->willReturn('ROLLBACK TO SAVEPOINT sp');
        $txManager = new TransactionManager($pdo, $qc);

        // Simulate MariaDB REPEATABLE READ:
        // While Tx A is open ($txManager->isStarted() === true), stale T0 snapshot reports refCount = 0;
        // Once Tx A ends (level 0), fresh read sees $levelZeroRefCount (1 for live row, 0 for orphan)!
        $levelZeroRefCount = 1;
        $dbExistingRow = null;
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('where')->willReturnSelf();
        $selectBuilder->method('limit')->willReturnSelf();
        $selectBuilder->method('forShare')->willReturnSelf();
        $selectBuilder->method('count')->willReturnCallback(
            static function () use ($txManager, &$levelZeroRefCount): int {
                return $txManager->isStarted() ? 0 : $levelZeroRefCount;
            }
        );
        $selectBuilder->method('findOne')->willReturnCallback(
            static function () use (&$dbExistingRow): ?Entity {
                return $dbExistingRow;
            }
        );

        $countRepo = $this->createMock(RDBRepository::class);
        $countRepo->method('where')->willReturn($selectBuilder);
        $countRepo->method('clone')->willReturn($selectBuilder);

        $mapper = $this->createMock(RDBMapper::class);
        $mapper->method('insert')->willThrowException(new RuntimeException('SQLSTATE[23000]: Duplicate entry'));

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getRelationList')->willReturn([]);
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getMapper')->willReturn($mapper);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($countRepo);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());

        $attDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'sourceId' => ['type' => Entity::FOREIGN_ID],
                'storage' => ['type' => Entity::VARCHAR],
                'storageFilePath' => ['type' => Entity::VARCHAR],
                'type' => ['type' => Entity::VARCHAR],
                'size' => ['type' => Entity::INT],
                'contents' => ['type' => Entity::TEXT, 'notStorable' => true],
                'isBeingUploaded' => ['type' => Entity::BOOL],
                'createdAt' => ['type' => Entity::DATETIME],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'modifiedAt' => ['type' => Entity::DATETIME],
                'modifiedById' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [],
        ];

        $entityFactory = $this->createMock(EntityFactory::class);
        $entityFactory->method('create')->willReturnCallback(
            static fn (): Attachment => new Attachment(Attachment::ENTITY_TYPE, $attDefs)
        );
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn ($path): mixed => $path === 'entityDefs.Attachment.hooksDisabled' ? true : false
        );
        $idGenerator = $this->createMock(RecordIdGenerator::class);
        $idGenerator->method('generate')->willReturn('att-mvcc-1');

        $repo = new AttachmentRepository(
            Attachment::ENTITY_TYPE,
            $em,
            $entityFactory,
            $metadata,
            $this->createMock(HookManager::class),
            $this->createMock(ApplicationState::class),
            $idGenerator,
            $this->createMock(SystemUser::class),
            null
        );

        $putCalls = [];
        $unlinked = [];
        $storedExists = false;
        $fs = $this->createMock(FileStorageManager::class);
        $fs->method('putContents')->willReturnCallback(
            static function (Attachment $a) use (&$putCalls, &$storedExists): void {
                $putCalls[] = $a->getId();
                $storedExists = true;
            }
        );
        $fs->method('putContentsExclusive')->willReturnCallback(
            static function (Attachment $a) use (&$putCalls, &$storedExists): void {
                $putCalls[] = $a->getId();
                $storedExists = true;
            }
        );
        $fs->method('exists')->willReturnCallback(static function () use (&$storedExists): bool {
            return $storedExists;
        });
        $fs->method('unlink')->willReturnCallback(
            static function (Attachment $a) use (&$unlinked): void {
                $unlinked[] = $a->getSourceId();
            }
        );

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn('EspoUploadDir');
        $repo->setFileStorageManager($fs);
        $repo->setConfig($config);

        // 2a. MVCC TOCTOU inside active tx: save() fails on INSERT; Tx A's stale T0 snapshot says refCount=0,
        //     but live committed DB at level 0 has refCount=1 -> MUST NOT unlink live committed file!
        $att = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $att->setContents('new-payload');

        $txManager->start();
        try {
            $repo->save($att);
            $this->fail('Expected INSERT failure.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame(
            [],
            $unlinked,
            'Finding #2a: Must NOT unlink stored file against stale REPEATABLE READ snapshot while tx is active.'
        );

        $txManager->commit();
        $this->assertSame(
            [],
            $unlinked,
            'Finding #2a: At tx level 0 fresh committed read sees refCount=1 -> live file must remain intact.'
        );

        // 2b. Caller-supplied explicit ID whose file already exists on storage -> MUST reject BEFORE putContents()!
        $storedExists = true;
        $putCalls = [];
        $attExistingId = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $attExistingId->set('id', 'att-live-committed');
        $attExistingId->setContents('overwrite-attempt');

        $caughtConflict = false;
        try {
            $repo->save($attExistingId);
        } catch (Conflict) {
            $caughtConflict = true;
        }

        $this->assertTrue($caughtConflict, 'Finding #2b: Explicit duplicate ID with existing file must throw Conflict.');
        $this->assertSame(
            [],
            $putCalls,
            'Finding #2b: Must NOT call putContents() to overwrite an existing live file before INSERT.'
        );

        // 2c. QA [22:51] LOW-2: DB-only conflict (exists()===false && findOne()!==null) must throw Conflict before storage write!
        $storedExists = false;
        $dbExistingRow = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $putCalls = [];
        $attDbConflict = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $attDbConflict->set('id', 'att-db-only-row');
        $attDbConflict->setContents('db-conflict-attempt');

        $caughtDbConflict = false;
        try {
            $repo->save($attDbConflict);
        } catch (Conflict) {
            $caughtDbConflict = true;
        }
        $this->assertTrue($caughtDbConflict, 'Finding #2c: DB-only existing row must throw Conflict even when storage exists() is false.');
        $this->assertSame([], $putCalls);

        // 2d. QA [22:51] LOW-2: Nested savepoint rollback re-registers cleanup to outer tx and unlinks at level 0 when refCount=0!
        $dbExistingRow = null;
        $storedExists = false;
        $levelZeroRefCount = 0;
        $unlinked = [];
        $attSavepoint = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $attSavepoint->setContents('savepoint-orphan');

        $txManager->start();
        $txManager->start(); // nested savepoint (level 2)
        try {
            $repo->save($attSavepoint);
        } catch (RuntimeException) {
            // expected INSERT failure
        }
        $txManager->rollback(); // level 2 -> level 1 (must NOT unlink yet!)
        $this->assertSame([], $unlinked, 'Finding #2d: Nested savepoint rollback must defer unlink until outer tx ends.');
        $txManager->rollback(); // level 1 -> level 0 (refCount=0 -> MUST unlink orphan!)
        $this->assertSame(['att-mvcc-1'], $unlinked, 'Finding #2d: Outer rollback at level 0 must unlink orphan file.');
    }

    public function testFinding3ExportPrepareSearchParamsMergesAclOwnershipAttributesAndHandlesCustomCheckers(): void
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (mixed $path): mixed => match ($path) {
                ['aclDefs', 'CustomProject', 'readOwnerUserField'] => 'owner',
                ['aclDefs', 'CustomProject', 'accountLink'] => 'parent',
                ['aclDefs', 'CustomProject', 'contactLink'] => 'clientContact',
                ['selectDefs', 'CustomProject', 'aclAttributeList'] => ['status'],
                ['aclDefs', 'Webhook', 'accessCheckerClassName'] => 'Espo\\Classes\\Acl\\Webhook\\AccessChecker',
                ['aclDefs', 'KnowledgeBaseArticle', 'portalAccessCheckerClassName'] => 'Espo\\Modules\\Crm\\Classes\\AclPortal\\KnowledgeBaseArticle\\AccessChecker',
                default => null,
            }
        );

        $accountDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                'createdById' => ['type' => Entity::FOREIGN_ID],
            ],
        ], 'Account');
        $customProjectDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'ownerId' => ['type' => Entity::FOREIGN_ID],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'clientContactId' => ['type' => Entity::FOREIGN_ID],
                'status' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [
                'parent' => ['type' => Entity::BELONGS_TO_PARENT],
                'clientContact' => ['type' => Entity::BELONGS_TO, 'entity' => 'Contact'],
            ],
        ], 'CustomProject');
        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(
            static fn (string $e): bool => in_array($e, ['Account', 'CustomProject'], true)
        );
        $defs->method('getEntity')->willReturnCallback(
            static fn (string $e): EntityDefs => $e === 'CustomProject' ? $customProjectDefs : $accountDefs
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $makeExport = fn (User $u): Export => new Export(
            $this->createMock(ProcessorFactory::class),
            $this->createMock(ProcessorParamsHandlerFactory::class),
            $this->createMock(AdditionalFieldsLoaderFactory::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(RecordServiceFactory::class),
            $this->createMock(Acl::class),
            $em,
            $metadata,
            $this->createMock(FileStorageManager::class),
            $this->createMock(ListLoadProcessor::class),
            $this->createMock(FieldUtil::class),
            $u,
            $this->createMock(ApplierClassNameListProvider::class)
        );

        $internalUser = $this->createMock(User::class);
        $internalUser->method('isPortal')->willReturn(false);
        $portalUser = $this->createMock(User::class);
        $portalUser->method('isPortal')->willReturn(true);

        $export = $makeExport($internalUser);
        $portalExport = $makeExport($portalUser);
        $prepare = new ReflectionMethod(Export::class, 'prepareSearchParams');

        // 3a. Standard entity merges storable ownership attributes.
        $paramsAcl = ExportParams::create('Account')
            ->withSearchParams(SearchParams::create()->withSelect(['id', 'name']))
            ->withAccessControl(true);

        /** @var SearchParams $preparedAcl */
        $preparedAcl = $prepare->invoke($export, $paramsAcl);

        $this->assertSame(
            ['id', 'name', 'assignedUserId', 'createdById'],
            $preparedAcl->getSelect(),
            'Finding #3a: Export::prepareSearchParams() must merge storable ACL ownership attributes when applyAccessControl=true.'
        );

        // 3b. Custom readOwnerUserField + accountLink (belongsToParent) + contactLink (belongsTo) + aclAttributeList!
        $paramsCustom = ExportParams::create('CustomProject')
            ->withSearchParams(SearchParams::create()->withSelect(['id', 'name']))
            ->withAccessControl(true);

        /** @var SearchParams $preparedCustom */
        $preparedCustom = $prepare->invoke($export, $paramsCustom);
        $this->assertSame(
            ['id', 'name', 'status', 'ownerId', 'parentId', 'parentType', 'clientContactId'],
            $preparedCustom->getSelect(),
            'Finding #3b: Must honor readOwnerUserField, accountLink, contactLink, and selectDefs.aclAttributeList.'
        );

        // 3c. Built-in entities with custom AccessChecker/OwnershipChecker & no mandatoryAttributeList -> select ['*']!
        $paramsWebhook = ExportParams::create('Webhook')
            ->withSearchParams(SearchParams::create()->withSelect(['id', 'url']))
            ->withAccessControl(true);
        /** @var SearchParams $preparedWebhook */
        $preparedWebhook = $prepare->invoke($export, $paramsWebhook);
        $this->assertSame(
            ['*'],
            $preparedWebhook->getSelect(),
            'Finding #3c: Entity with custom accessCheckerClassName and no mandatoryAttributeList must select ["*"].'
        );

        $paramsKbaPortal = ExportParams::create('KnowledgeBaseArticle')
            ->withSearchParams(SearchParams::create()->withSelect(['id', 'name']))
            ->withAccessControl(true);
        /** @var SearchParams $preparedKbaPortal */
        $preparedKbaPortal = $prepare->invoke($portalExport, $paramsKbaPortal);
        $this->assertSame(
            ['*'],
            $preparedKbaPortal->getSelect(),
            'Finding #3d: Portal entity with custom portalAccessCheckerClassName and no mandatoryAttributeList must select ["*"].'
        );

        // Positive BC control: applyAccessControl=false preserves narrow select!
        $paramsNoAcl = ExportParams::create('Account')
            ->withSearchParams(SearchParams::create()->withSelect(['id', 'name']))
            ->withAccessControl(false);

        /** @var SearchParams $preparedNoAcl */
        $preparedNoAcl = $prepare->invoke($export, $paramsNoAcl);
        $this->assertSame(['id', 'name'], $preparedNoAcl->getSelect());
    }

    public function testFinding4SalesByMonthDoesNotSkipShortMonthsFromDay31AndUsesConfiguredTimezone(): void
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkField')->willReturn(true);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $k, mixed $d = null): mixed => match ($k) {
                'fiscalYearShift' => 0,
                'timeZone' => 'America/New_York',
                default => $d,
            }
        );

        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetchAll')->willReturn([
            ['month' => '2026-01', 'amount' => '100'],
            ['month' => '2026-05', 'amount' => '250'],
        ]);

        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturn($sth);

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryExecutor')->willReturn($executor);

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturnSelf();
        $coreSb->method('withStrictAccessControl')->willReturnSelf();
        $coreSb->method('buildQueryBuilder')->willReturn(SelectBuilder::create()->from(Opportunity::ENTITY_TYPE));

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $util = $this->createMock(ReportUtil::class);
        $util->method('getWonStageList')->willReturn(['Closed Won']);

        $report = new SalesByMonth($acl, $config, $em, $sbf, $util);

        // 2026-01-31 -> 2026-06-01 MUST include 2026-02 and 2026-04 (not jump Jan 31 -> Mar 03 -> May 03)!
        $range = new DateRange(
            DateRange::TYPE_BETWEEN,
            Date::fromString('2026-01-31'),
            Date::fromString('2026-06-01')
        );

        $res = $report->run($range);

        $this->assertSame(
            ['2026-01', '2026-02', '2026-03', '2026-04', '2026-05'],
            $res->keyList,
            'Finding #4: SalesByMonth must normalize $from to day 1 so Jan 31 + 1 month does not skip Feb (2026-02) and Apr (2026-04).'
        );
        $this->assertArrayHasKey('2026-02', $res->dataMap);
        $this->assertArrayHasKey('2026-04', $res->dataMap);

        // QA [22:51] LOW-2: Verify trailing empty-month cutoff honors configured timezone
        // (at 2026-06-01 02:00 UTC = 2026-05-31 22:00 America/New_York, empty 2026-06 is in the future in NY and trimmed!).
        $rangeWithEmptyTail = (new DateRange(
            DateRange::TYPE_BETWEEN,
            Date::fromString('2026-01-31'),
            Date::fromString('2026-07-01')
        ))->withReferenceNow(new DateTimeImmutable('2026-06-01 02:00:00', new DateTimeZone('UTC')));

        $resTail = $report->run($rangeWithEmptyTail);
        $this->assertSame(
            ['2026-01', '2026-02', '2026-03', '2026-04', '2026-05'],
            $resTail->keyList,
            'Finding #4b: Trailing empty 2026-06 must be trimmed in America/New_York when local date is still 2026-05-31.'
        );
    }

    public function testFinding5BaseQueryComposerPositionInListHandlesEmptyListForMariaDbParity(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')->willReturnCallback(static fn (string $v): string => "'" . $v . "'");

        $oppDefs = [
            'fields' => [
                'id' => ['type' => Entity::ID],
                'leadSource' => ['type' => Entity::VARCHAR],
                'deleted' => ['type' => Entity::BOOL],
            ],
            'relations' => [],
        ];
        $dataProvider = $this->createMock(MetadataDataProvider::class);
        $dataProvider->method('get')->willReturn([
            Opportunity::ENTITY_TYPE => $oppDefs,
        ]);
        $ormMeta = new OrmMetadata($dataProvider);

        $ef = $this->createMock(EntityFactory::class);
        $ef->method('create')->with(Opportunity::ENTITY_TYPE)->willReturn(
            new \Espo\ORM\BaseEntity(Opportunity::ENTITY_TYPE, $oppDefs)
        );

        $composer = new MysqlQueryComposer($pdo, $ef, $ormMeta);
        $pgComposer = new PostgresqlQueryComposer($pdo, $ef, $ormMeta);

        $queryEmpty = SelectBuilder::create()
            ->from(Opportunity::ENTITY_TYPE)
            ->select(['id'])
            ->order(Order::createByPositionInList(Expression::column('leadSource'), []))
            ->build();

        $sql = $composer->composeSelect($queryEmpty);
        $pgSql = $pgComposer->composeSelect($queryEmpty);

        $this->assertStringNotContainsString(
            'FIELD(',
            $sql,
            'Finding #5: Empty POSITION_IN_LIST must not emit invalid 1-arg FIELD(col) on MariaDB/MySQL (SQLSTATE 1582).'
        );
        $this->assertStringContainsString('CASE WHEN 1 = 0 THEN 1 ELSE 0 END', $sql);
        $this->assertStringContainsString('CASE WHEN 1 = 0 THEN 1 ELSE 0 END', $pgSql);
    }

    public function testFinding6AttachmentHydrationAllowsNewPreIdEntityAndReloadsPartiallyLoadedUnfetchedAttrs(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-owner');
        $user->method('isAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isAdmin')->willReturn(false);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('isSuperAdmin')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);

        $attDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'relatedType' => ['type' => Entity::VARCHAR],
                'relatedId' => ['type' => Entity::FOREIGN_ID],
                'field' => ['type' => Entity::VARCHAR],
                'role' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ];

        $makeAtt = static function (array $vals, bool $isNew, bool $isPartial = false) use ($attDefs): Attachment {
            $att = new class (Attachment::ENTITY_TYPE, $attDefs) extends Attachment {
                public function getParent(): ?\Espo\Core\Field\LinkParent { return null; }
                public function getRelated(): ?\Espo\Core\Field\LinkParent { return null; }
                public function getCreatedBy(): ?\Espo\Core\Field\Link {
                    $id = $this->get('createdById');
                    return is_string($id) && $id !== '' ? \Espo\Core\Field\Link::create($id) : null;
                }
            };
            $att->set($vals);
            if (!$isNew) {
                $att->setAsNotNew();
            }
            if ($isPartial) {
                $att->setAsPartiallyLoaded();
            }
            return $att;
        };

        // 6a. Unsaved new Attachment with pre-assigned id (missing relatedId/field/etc.) -> must NOT falsely deny!
        // 6b. Partially-loaded persisted Attachment where in-memory set('createdById', 'u-owner') was NOT loaded from DB,
        //     while DB row belongs to 'u-victim' -> MUST reload from DB and deny!
        foreach (['internal', 'portal'] as $mode) {
            $actor = $mode === 'portal' ? $portalUser : $user;

            $newPreId = $makeAtt([
                'id' => 'att-new-pre-id',
                'createdById' => $actor->getId(),
            ], isNew: true);

            $partialForged = $makeAtt(['id' => 'att-partial-1'], isNew: false, isPartial: true);
            // Set in-memory attributes WITHOUT marking them as loaded attributes:
            $partialForged->set([
                'createdById' => $actor->getId(),
                'parentType' => null,
                'parentId' => null,
                'relatedType' => null,
                'relatedId' => null,
                'field' => null,
                'role' => Attachment::ROLE_ATTACHMENT,
            ]);

            $dbRow = $makeAtt([
                'id' => 'att-partial-1',
                'createdById' => 'u-victim',
                'parentType' => null,
                'parentId' => null,
                'relatedType' => null,
                'relatedId' => null,
                'field' => null,
                'role' => Attachment::ROLE_ATTACHMENT,
            ], isNew: false);

            $em = $this->createMock(EntityManager::class);
            $em->method('getEntityById')->willReturnCallback(
                static fn (string $t, string $id): ?Entity => $id === 'att-partial-1' ? $dbRow : null
            );

            if ($mode === 'portal') {
                $defChecker = $this->createMock(PortalDefaultAccessChecker::class);
                $defChecker->method('checkEntityRead')->willReturnCallback(
                    static fn (User $u, Entity $e): bool => $e->get('createdById') === $u->getId()
                );
                $checker = new PortalAttachmentAccessChecker(
                    $defChecker,
                    $this->createMock(PortalAclManager::class),
                    $em,
                    $this->createMock(StreamService::class)
                );
            } else {
                $defChecker = $this->createMock(DefaultAccessChecker::class);
                $defChecker->method('checkEntityRead')->willReturnCallback(
                    static fn (User $u, Entity $e): bool => $e->get('createdById') === $u->getId()
                );
                $checker = new InternalAttachmentAccessChecker(
                    $defChecker,
                    $this->createMock(AclManager::class),
                    $em,
                    $this->createMock(StreamService::class)
                );
            }

            $this->assertTrue(
                $checker->checkEntityRead($actor, $newPreId, ScopeData::fromRaw(true)),
                "Finding #6a ($mode): New unsaved Attachment with pre-assigned ID owned by user must NOT be falsely denied."
            );
            $this->assertFalse(
                $checker->checkEntityRead($actor, $partialForged, ScopeData::fromRaw(true)),
                "Finding #6b ($mode): Partially-loaded Attachment with unhydrated in-memory attributes must reload from DB and deny."
            );
        }
    }

    public function testFinding7SkipOwnBoolFilterPreservesNullCreatedByIdUnderSql3vl(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-me');

        $filter = new SkipOwn($user);
        $qb = SelectBuilder::create()->from(Note::ENTITY_TYPE);
        $orBuilder = OrGroup::createBuilder();

        $filter->apply($qb, $orBuilder);

        $serialized = (string) json_encode($orBuilder->build()->getRaw());
        $this->assertStringContainsString(
            'IS_NULL:(createdById)',
            $serialized,
            'Finding #7: SkipOwn boolFilter must include createdById IS NULL so SQL 3VL does not silently drop unauthored/system notes.'
        );
    }

    public function testFinding8NotificationBooleanScopeFailClosedReturnsFreshCleanSubQuery(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (mixed $k): mixed => match ($k) {
                ['selectDefs', 'DirtyScope', 'accessControlFilterClassNameMap', 'mandatory'] => 'Espo\\Custom\\MandatoryMutator',
                ['selectDefs', 'DirtyScope', 'accessControlFilterClassNameMap', 'all'] => 'Espo\\Custom\\MissingAll',
                default => null,
            }
        );

        $mutatingMandatory = new class implements AccessControlFilter {
            public function apply(SelectBuilder $queryBuilder): void
            {
                $queryBuilder->join('brokenRel', 'dirtyAlias')->where(['dirtyCol' => 1]);
            }
        };

        $filterFactory = $this->createMock(AccessControlFilterFactory::class);
        $filterFactory->method('has')->willReturnCallback(
            static fn (string $e, string $name): bool => $name === 'mandatory'
        );
        $filterFactory->method('create')->with('DirtyScope', $user, 'mandatory')->willReturn($mutatingMandatory);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturn($filterFactory);

        $ref = new ReflectionClass(NotificationRecordService::class);
        /** @var NotificationRecordService $svc */
        $svc = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('metadata')->setValue($svc, $metadata);
        $ref->getProperty('injectableFactory')->setValue($svc, $injectableFactory);
        $ref->getProperty('acl')->setValue($svc, $this->createMock(Acl::class));
        $ref->getProperty('aclManager')->setValue($svc, $this->createMock(AclManager::class));

        $method = new ReflectionMethod(NotificationRecordService::class, 'buildBooleanScopeReadableEntityIdSubQuery');
        /** @var Select $subQuery */
        $subQuery = $method->invoke($svc, 'DirtyScope', $user);

        $raw = $subQuery->getRaw();
        $this->assertSame(['id' => null], $raw['whereClause'] ?? null);
        $this->assertEmpty(
            $raw['joins'] ?? [],
            'Finding #8: Fail-closed boolean scope subquery must return a fresh clean query without partially mutated joins/clauses.'
        );
    }
}
