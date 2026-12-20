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
use Espo\Classes\Acl\Note\AccessChecker as InternalNoteAccessChecker;
use Espo\Classes\AclPortal\Attachment\AccessChecker as PortalAttachmentAccessChecker;
use Espo\Classes\AclPortal\Note\AccessChecker as PortalNoteAccessChecker;
use Espo\Core\Acl;
use Espo\Core\Acl\AccessEntityCREDChecker;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\ApplicationState;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FileStorage\Attachment as StorageAttachment;
use Espo\Core\FileStorage\Factory as FileStorageFactory;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\FileStorage\Storage as FileStorageInterface;
use Espo\Core\FileStorage\Storages\EspoUploadDir;
use Espo\Core\HookManager;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityFactory;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Portal\Acl\DefaultAccessChecker as PortalDefaultAccessChecker;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\Core\Record\ServiceFactory as RecordServiceFactory;
use Espo\Core\Select\Bool\FilterFactory as BoolFilterFactory;
use Espo\Core\Select\Primary\FilterFactory as PrimaryFilterFactory;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Scanner as WhereScanner;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\Id\RecordIdGenerator;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\Attachment;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Modules\Crm\Tools\Opportunity\Report\ByLeadSource;
use Espo\Modules\Crm\Tools\Opportunity\Report\ByStage;
use Espo\Modules\Crm\Tools\Opportunity\Report\DateRange;
use Espo\Modules\Crm\Tools\Opportunity\Report\SalesByMonth;
use Espo\Modules\Crm\Tools\Opportunity\Report\SalesPipeline;
use Espo\Modules\Crm\Tools\Opportunity\Report\Util as ReportUtil;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Mapper\RDBMapper;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\QueryComposer;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Repositories\Attachment as AttachmentRepository;
use Espo\Tools\Export\AdditionalFieldsLoaderFactory;
use Espo\Tools\Export\Export;
use Espo\Tools\Export\Params as ExportParams;
use Espo\Tools\Export\ProcessorFactory;
use Espo\Tools\Export\ProcessorParamsHandlerFactory;
use Espo\Tools\Stream\RecordService\Helper as StreamRecordHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use Espo\Tools\Stream\Service as StreamService;
use GuzzleHttp\Psr7\Utils;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Wave #226c: Post-commit 6-class audit closure (2 HIGH + 3 MEDIUM) across
 * Bool/Primary FilterFactory, Stream QueryHelper, Note AccessChecker (Internal & Portal),
 * Opportunity Report DateRange & SalesByMonth/Pipeline/ByStage/ByLeadSource,
 * Attachment Repository & EspoUploadDir atomic create-exclusive write, and Export.
 */
class Wave226cSixClassAuditClosureTest extends TestCase
{
    public function testHigh1BoolAndPrimaryFilterFactoryEnforceCanonicalCasingAndQueryHelperGuardsCaseVariants(): void
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (mixed $path): mixed => match ($path) {
                ['selectDefs', Note::ENTITY_TYPE, 'boolFilterClassNameMap', 'customSkipAlias'] =>
                    \Espo\Classes\Select\Note\BoolFilters\SkipOwn::class,
                default => null,
            }
        );

        $boolFactory = new BoolFilterFactory($this->createMock(InjectableFactory::class), $metadata);
        $primaryFactory = new PrimaryFilterFactory($this->createMock(InjectableFactory::class), $metadata);

        // Positive controls: canonical lowercase names resolve cleanly.
        $this->assertTrue($boolFactory->has(Note::ENTITY_TYPE, 'onlyMy'), 'Canonical onlyMy must resolve.');
        $this->assertTrue($primaryFactory->has('Account', 'all'), 'Canonical all primary filter must resolve.');

        // Negative controls: case variants MUST be rejected (even on case-sensitive Linux where ucfirst("OnlyMy") === "OnlyMy").
        $this->assertFalse($boolFactory->has(Note::ENTITY_TYPE, 'OnlyMy'), 'HIGH-1: BoolFilterFactory must reject OnlyMy.');
        $this->assertFalse($boolFactory->has(Note::ENTITY_TYPE, 'ONLYMY'), 'HIGH-1: BoolFilterFactory must reject ONLYMY.');
        $this->assertFalse($boolFactory->has(Note::ENTITY_TYPE, 'onlyMY'), 'HIGH-1: BoolFilterFactory must reject onlyMY.');
        $this->assertFalse($primaryFactory->has('Account', 'All'), 'HIGH-1: PrimaryFilterFactory must reject All.');
        $this->assertFalse($primaryFactory->has('Account', 'aLL'), 'HIGH-1: PrimaryFilterFactory must reject aLL.');

        // Defense in depth in QueryHelper: case variants ('OnlyMy', 'SkipOwn') & mapped aliases ('customSkipAlias')
        // must trigger Note.createdBy READ ACL check and multi-bool filter rejection!
        $acl = $this->createMock(Acl::class);
        $acl->method('checkField')->willReturnCallback(
            static fn (string $s, string $f, string $a = Table::ACTION_READ): bool =>
                !($s === Note::ENTITY_TYPE && $f === 'createdBy')
        );
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $s, string $a = Table::ACTION_READ): array =>
                $s === Note::ENTITY_TYPE ? ['createdBy'] : []
        );
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenLinkList')->willReturn([]);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $s, string $a = Table::ACTION_READ): array =>
                $s === Note::ENTITY_TYPE ? ['createdBy'] : []
        );
        $aclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);

        $qh = new QueryHelper(
            $this->createMock(EntityManager::class),
            $this->createMock(SelectBuilderFactory::class),
            $aclMgr,
            $this->createMock(StreamRecordHelper::class),
            $this->createMock(WhereScanner::class),
        );
        $qh->setAcl($acl);
        $qh->setUser($user);
        $qh->setMetadata($metadata);

        foreach (['OnlyMy', 'SkipOwn', 'onlyMY', 'customSkipAlias'] as $variant) {
            $caught = false;

            try {
                $qh->applyNoteListSecurityGuards(
                    SelectBuilder::create()->from(Note::ENTITY_TYPE),
                    SearchParams::create()->withBoolFilterList([$variant])
                );
            } catch (Forbidden) {
                $caught = true;
            }

            $this->assertTrue(
                $caught,
                "HIGH-1: QueryHelper must guard case-variant/aliased bool filter '$variant' on Note.createdBy."
            );
        }

        // When Note.createdBy IS readable, combining OnlyMy/customSkipAlias with another bool filter must still throw Forbidden,
        // while duplicate case variants of the SAME filter (['skipOwn', 'SkipOwn']) deduplicate cleanly and pass!
        $aclReadable = $this->createMock(Acl::class);
        $aclReadable->method('checkScope')->willReturn(true);
        $aclReadable->method('checkField')->willReturn(true);
        $aclReadable->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclReadable->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclReadable->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclReadable->method('getScopeForbiddenLinkList')->willReturn([]);

        $aclMgrReadable = $this->createMock(AclManager::class);
        $aclMgrReadable->method('checkScope')->willReturn(true);
        $aclMgrReadable->method('checkField')->willReturn(true);
        $aclMgrReadable->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclMgrReadable->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclMgrReadable->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgrReadable->method('getScopeForbiddenLinkList')->willReturn([]);

        $qhReadable = new QueryHelper(
            $this->createMock(EntityManager::class),
            $this->createMock(SelectBuilderFactory::class),
            $aclMgrReadable,
            $this->createMock(StreamRecordHelper::class),
            $this->createMock(WhereScanner::class),
        );
        $qhReadable->setAcl($aclReadable);
        $qhReadable->setUser($user);
        $qhReadable->setMetadata($metadata);

        foreach ([['OnlyMy', 'followed'], ['customSkipAlias', 'followed']] as $combo) {
            $caughtCombo = false;
            try {
                $qhReadable->applyNoteListSecurityGuards(
                    SelectBuilder::create()->from(Note::ENTITY_TYPE),
                    SearchParams::create()->withBoolFilterList($combo)
                );
            } catch (Forbidden) {
                $caughtCombo = true;
            }
            $this->assertTrue(
                $caughtCombo,
                'HIGH-1: Combining bool filters [' . implode(',', $combo) . '] for non-super-admin must throw Forbidden.'
            );
        }

        $dedupBuilder = SelectBuilder::create()->from(Note::ENTITY_TYPE);
        $qhReadable->applyNoteListSecurityGuards(
            $dedupBuilder,
            SearchParams::create()->withBoolFilterList(['skipOwn', 'SkipOwn'])
        );
        $dedupWhere = $dedupBuilder->build()->getWhere();
        $this->assertNotNull(
            $dedupWhere,
            'QA LOW-2: Duplicate skipOwn/SkipOwn must pass dedup AND still inject Note list security WHERE guards.'
        );
        $dedupWhereJson = (string) json_encode($dedupWhere->getRaw());
        $this->assertStringContainsString(
            'createdById=s',
            $dedupWhereJson,
            'QA LOW-2: Note list security guards must inject createdById guard on deduped skipOwn query.'
        );
    }

    public function testHigh2NoteAccessCheckerHydratesPartialNotesMissingFetchedAttributes(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isAdmin')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('isSuperAdmin')->willReturn(false);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('isAdmin')->willReturn(false);

        // Partial Note where caller mutated unfetched isInternal=false & createdAt=now in memory
        // (hasLoadedAttribute=true, hasLoadedFetchedAttribute=false), while DB row is internal & expired!
        $partialSpoofedNote = $this->createMock(Note::class);
        $partialSpoofedNote->method('hasId')->willReturn(true);
        $partialSpoofedNote->method('getId')->willReturn('note-secret-1');
        $partialSpoofedNote->method('isPartiallyLoaded')->willReturn(true);
        $partialSpoofedNote->method('hasLoadedAttribute')->willReturn(true);
        $partialSpoofedNote->method('hasLoadedFetchedAttribute')->willReturn(false);
        $partialSpoofedNote->method('get')->willReturnCallback(
            static fn (string $a): mixed => match ($a) {
                'type' => Note::TYPE_POST,
                'parentType' => 'Case',
                'parentId' => 'case-1',
                'createdById' => 'u-1',
                'isInternal' => false,
                'createdAt' => date('Y-m-d H:i:s'),
                'targetType' => Note::TARGET_ALL,
                'isGlobal' => false,
                default => null,
            }
        );
        $partialSpoofedNote->method('getType')->willReturn(Note::TYPE_POST);
        $partialSpoofedNote->method('getParentType')->willReturn('Case');
        $partialSpoofedNote->method('getParentId')->willReturn('case-1');
        $partialSpoofedNote->method('isInternal')->willReturn(false);

        // Authoritative DB Note: isInternal=true and createdAt expired in 2020.
        $dbAuthoritativeNote = $this->createMock(Note::class);
        $dbAuthoritativeNote->method('hasId')->willReturn(true);
        $dbAuthoritativeNote->method('getId')->willReturn('note-secret-1');
        $dbAuthoritativeNote->method('isPartiallyLoaded')->willReturn(false);
        $dbAuthoritativeNote->method('hasAttribute')->willReturn(true);
        $dbAuthoritativeNote->method('has')->willReturn(true);
        $dbAuthoritativeNote->method('get')->willReturnCallback(
            static fn (string $a): mixed => match ($a) {
                'type' => Note::TYPE_POST,
                'parentType' => 'Case',
                'parentId' => 'case-1',
                'createdById' => 'u-1',
                'isInternal' => true,
                'createdAt' => '2020-01-01 00:00:00',
                'targetType' => Note::TARGET_ALL,
                'isGlobal' => false,
                default => null,
            }
        );
        $dbAuthoritativeNote->method('getType')->willReturn(Note::TYPE_POST);
        $dbAuthoritativeNote->method('getParentType')->willReturn('Case');
        $dbAuthoritativeNote->method('getParentId')->willReturn('case-1');
        $dbAuthoritativeNote->method('isInternal')->willReturn(true);

        $parentCase = $this->createMock(Entity::class);
        $parentCase->method('getId')->willReturn('case-1');

        $caseDefs = EntityDefs::fromRaw(['attributes' => ['id' => ['type' => Entity::ID]]], 'Case');
        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->with('Case')->willReturn(true);
        $defs->method('getEntity')->with('Case')->willReturn($caseDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with('Case')->willReturn(true);
        $em->method('getRepository')->with('Case')->willReturn($this->createMock(RDBRepository::class));
        $em->method('getDefs')->willReturn($defs);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $t, string $id): ?Entity => match ([$t, $id]) {
                [Note::ENTITY_TYPE, 'note-secret-1'] => $dbAuthoritativeNote,
                ['Case', 'case-1'] => $parentCase,
                default => null,
            }
        );

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('checkEntityRead')->willReturn(true);
        $aclMgr->method('checkEntityStream')->willReturn(true);
        $aclMgr->method('tryCheck')->willReturn(true);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $k, mixed $d = null): mixed => match ($k) {
                'noteEditThresholdPeriod' => '7 days',
                'noteDeleteThresholdPeriod' => '1 month',
                default => $d,
            }
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityEdit')->willReturn(true);
        $defaultChecker->method('checkEntityDelete')->willReturn(true);

        $scopeData = ScopeData::fromRaw(true);

        $portalAclMgr = $this->createMock(PortalAclManager::class);
        $portalAclMgr->method('checkEntityRead')->willReturn(true);
        $portalAclMgr->method('checkEntityStream')->willReturn(true);
        $portalAclMgr->method('tryCheck')->willReturn(true);

        $portalDefaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $portalDefaultChecker->method('checkEntityEdit')->willReturn(true);
        $portalDefaultChecker->method('checkEntityDelete')->willReturn(true);

        // Portal checkEntityRead on partial spoofed Note (in-memory isInternal=false, DB isInternal=true) -> MUST reload & return false!
        $portalChecker = new PortalNoteAccessChecker($portalDefaultChecker, $portalAclMgr, $em, $config);
        $this->assertFalse(
            $portalChecker->checkEntityRead($portalUser, $partialSpoofedNote, $scopeData),
            'HIGH-2 (Portal): Partial Note with unfetched in-memory isInternal=false must reload DB row and deny read.'
        );

        // Internal checkEntityEdit on partial spoofed Note (in-memory createdAt=now, DB createdAt=2020) -> MUST reload & return false!
        $internalChecker = new InternalNoteAccessChecker($defaultChecker, $aclMgr, $em, $config);
        $this->assertFalse(
            $internalChecker->checkEntityEdit($user, $partialSpoofedNote, $scopeData),
            'HIGH-2 (Internal): Partial Note with unfetched in-memory createdAt=now must reload DB row and deny expired edit.'
        );
    }

    public function testMedium1OpportunityReportsShareConfigTimezoneWithDateRangeAndHandleMidnightCutoff(): void
    {
        $this->assertTrue(
            method_exists(DateRange::class, 'withTimeZone'),
            'MEDIUM-1: DateRange must support withTimeZone() so SalesByMonth/DateRange share config.timeZone.'
        );

        // 3a. Negative UTC offset (America/Los_Angeles, UTC-7) at 2026-04-01 02:00:00 UTC (= 2026-03-31 19:00 PDT):
        //     TYPE_CURRENT_MONTH must produce 2026-03 (NOT empty []!) and TYPE_CURRENT_QUARTER must produce 2026-01..03!
        $negInstant = new DateTimeImmutable('2026-04-01 02:00:00', new DateTimeZone('UTC'));
        $laTz = new DateTimeZone('America/Los_Angeles');

        $rangeMonthNeg = (new DateRange(DateRange::TYPE_CURRENT_MONTH))
            ->withTimeZone($laTz)
            ->withReferenceNow($negInstant);
        [$fromLa, $toLa] = $rangeMonthNeg->getRange();
        $this->assertSame('2026-03-01', $fromLa?->toString());
        $this->assertSame('2026-04-01', $toLa?->toString());

        $salesLa = $this->createSalesByMonth('America/Los_Angeles');
        $resMonthNeg = $salesLa->run(
            (new DateRange(DateRange::TYPE_CURRENT_MONTH))->withReferenceNow($negInstant)
        );
        $this->assertSame(
            ['2026-03'],
            $resMonthNeg->keyList,
            'MEDIUM-1a: SalesByMonth TYPE_CURRENT_MONTH on negative UTC offset must NOT trim current local month to empty [].'
        );

        $resQuarterNeg = $salesLa->run(
            (new DateRange(DateRange::TYPE_CURRENT_QUARTER))->withReferenceNow($negInstant)
        );
        $this->assertSame(
            ['2026-01', '2026-02', '2026-03'],
            $resQuarterNeg->keyList,
            'MEDIUM-1b: SalesByMonth TYPE_CURRENT_QUARTER on negative UTC offset must retain Q1 months.'
        );

        // 3b. Positive UTC offset (Asia/Tokyo, UTC+9) at 2026-03-31 20:00:00 UTC (= 2026-04-01 05:00 JST):
        //     TYPE_CURRENT_MONTH must produce 2026-04 (NOT previous month 2026-03)!
        $posInstant = new DateTimeImmutable('2026-03-31 20:00:00', new DateTimeZone('UTC'));
        $salesTokyo = $this->createSalesByMonth('Asia/Tokyo');
        $resMonthPos = $salesTokyo->run(
            (new DateRange(DateRange::TYPE_CURRENT_MONTH))->withReferenceNow($posInstant)
        );
        $this->assertSame(
            ['2026-04'],
            $resMonthPos->keyList,
            'MEDIUM-1c: SalesByMonth TYPE_CURRENT_MONTH on positive UTC offset must use local April month.'
        );

        // 3c. Exact local midnight 2026-04-01 00:00:00 PDT (= 2026-04-01 07:00:00 UTC):
        //     Current month must NOT be trimmed due to strict '<' comparison!
        $midnightLa = new DateTimeImmutable('2026-04-01 07:00:00', new DateTimeZone('UTC'));
        $resMidnight = $salesLa->run(
            (new DateRange(DateRange::TYPE_CURRENT_MONTH))->withReferenceNow($midnightLa)
        );
        $this->assertSame(
            ['2026-04'],
            $resMidnight->keyList,
            'MEDIUM-1d: Exact 00:00:00 on 1st of month in local tz must keep current month in keyList.'
        );

        // 3d. SalesPipeline, ByStage, ByLeadSource must also pass config.timeZone into DateRange!
        foreach ([SalesPipeline::class, ByStage::class, ByLeadSource::class] as $reportClass) {
            $capturedCloseDateFrom = $this->captureReportStartDate($reportClass, 'Asia/Tokyo', $posInstant);
            $this->assertSame(
                '2026-04-01',
                $capturedCloseDateFrom,
                "MEDIUM-1e: $reportClass must evaluate TYPE_CURRENT_MONTH in config.timeZone (Asia/Tokyo -> 2026-04-01)."
            );
        }

        // 3e. Fiscal year / fiscal quarter ranges, explicit caller withTimeZone() override, and invalid config timezone UTC fallback.
        $fyRange = (new DateRange(DateRange::TYPE_CURRENT_FISCAL_YEAR))
            ->withFiscalYearShift(3) // FY starts April 1
            ->withTimeZone($laTz)
            ->withReferenceNow($negInstant); // 2026-03-31 19:00 PDT -> FY 2025-04-01..2026-04-01
        [$fyFrom, $fyTo] = $fyRange->getRange();
        $this->assertSame('2025-04-01', $fyFrom?->toString());
        $this->assertSame('2026-04-01', $fyTo?->toString());

        $fqRange = (new DateRange(DateRange::TYPE_CURRENT_FISCAL_QUARTER))
            ->withFiscalYearShift(3)
            ->withTimeZone(new DateTimeZone('Asia/Tokyo'))
            ->withReferenceNow($posInstant); // 2026-04-01 05:00 JST -> FQ1 2026-04-01..2026-07-01
        [$fqFrom, $fqTo] = $fqRange->getRange();
        $this->assertSame('2026-04-01', $fqFrom?->toString());
        $this->assertSame('2026-07-01', $fqTo?->toString());

        // Caller explicit timezone override takes precedence over config.timeZone.
        $resOverride = $salesLa->run(
            (new DateRange(DateRange::TYPE_CURRENT_MONTH))
                ->withTimeZone(new DateTimeZone('Asia/Tokyo'))
                ->withReferenceNow($posInstant)
        );
        $this->assertSame(['2026-04'], $resOverride->keyList);

        // Invalid config timezone safely falls back to UTC.
        $this->assertSame('UTC', DateRange::resolveTimeZone('Not/A_Real_Zone')->getName());
        $salesBadTz = $this->createSalesByMonth('Not/A_Real_Zone');
        $resBadTz = $salesBadTz->run(
            (new DateRange(DateRange::TYPE_CURRENT_MONTH))->withReferenceNow($negInstant) // 2026-04-01 UTC
        );
        $this->assertSame(['2026-04'], $resBadTz->keyList);
    }

    public function testMedium2AttachmentConflictCheckUsesForShareCurrentReadAndEspoUploadDirExclusiveWrite(): void
    {
        // 4a. Inside active tx, stale REPEATABLE READ snapshot count()=0 while current-read forShare()->findOne() sees Tx B's row!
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

        $forShareUsed = false;
        $txBCommittedRow = $this->createMock(Attachment::class);

        $rdbSb = $this->createMock(RDBSelectBuilder::class);
        $rdbSb->method('select')->willReturnSelf();
        $rdbSb->method('where')->willReturnSelf();
        $rdbSb->method('limit')->willReturnSelf();
        $rdbSb->method('forShare')->willReturnCallback(static function () use (&$forShareUsed, $rdbSb): RDBSelectBuilder {
            $forShareUsed = true;

            return $rdbSb;
        });
        // Plain snapshot count() misses Tx B's row (returns 0), whereas forShare()->findOne() sees it!
        $rdbSb->method('count')->willReturn(0);
        $rdbSb->method('findOne')->willReturnCallback(
            static function () use (&$forShareUsed, $txBCommittedRow): ?Entity {
                return $forShareUsed ? $txBCommittedRow : null;
            }
        );

        $attRepoMock = $this->createMock(RDBRepository::class);
        $attRepoMock->method('clone')->willReturn($rdbSb);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getRelationList')->willReturn([]);
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getMapper')->willReturn($this->createMock(RDBMapper::class));
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($attRepoMock);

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

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn ($path): mixed => $path === 'entityDefs.Attachment.hooksDisabled' ? true : false
        );

        $repo = new AttachmentRepository(
            Attachment::ENTITY_TYPE,
            $em,
            $this->createMock(EntityFactory::class),
            $metadata,
            $this->createMock(HookManager::class),
            $this->createMock(ApplicationState::class),
            $this->createMock(RecordIdGenerator::class),
            $this->createMock(SystemUser::class),
            null
        );

        $fs = $this->createMock(FileStorageManager::class);
        $fs->method('exists')->willReturn(false); // pending chunked upload has no file on disk yet!
        $fs->expects($this->never())->method('putContents');
        $fs->expects($this->never())->method('putContentsExclusive');

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn('EspoUploadDir');
        $repo->setFileStorageManager($fs);
        $repo->setConfig($config);

        $att = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $att->set('id', 'att-pending-chunk-1');
        $att->setContents('corrupt-payload');

        $txManager->start();
        $caughtConflict = false;
        try {
            $repo->save($att);
        } catch (Conflict) {
            $caughtConflict = true;
        } finally {
            $txManager->rollback();
        }

        $this->assertTrue(
            $caughtConflict && $forShareUsed,
            'MEDIUM-2a: assertNoExistingStoredFileConflict() must use forShare() current read inside tx to catch concurrently committed rows.'
        );

        // 4b. EspoUploadDir::putStreamExclusive() must atomically create new file and throw Conflict without overwriting existing file!
        $this->assertTrue(
            method_exists(EspoUploadDir::class, 'putStreamExclusive'),
            'MEDIUM-2b: EspoUploadDir must provide atomic create-exclusive putStreamExclusive().'
        );

        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'w226c-excl-' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0777, true);
        $targetFile = $tmpDir . DIRECTORY_SEPARATOR . 'att-race-1';

        try {
            $storage = new class (new FileManager(), $targetFile) extends EspoUploadDir {
                public function __construct(FileManager $fm, private string $path)
                {
                    parent::__construct($fm);
                }

                protected function getFilePath(StorageAttachment $attachment): string
                {
                    return $this->path;
                }
            };

            $storageAtt = $this->createMock(StorageAttachment::class);
            $storageAtt->method('getSourceId')->willReturn('att-race-1');

            $storage->putStreamExclusive($storageAtt, Utils::streamFor('good-committed-content'));
            $this->assertSame('good-committed-content', file_get_contents($targetFile));

            $caughtOverwrite = false;
            try {
                $storage->putStreamExclusive($storageAtt, Utils::streamFor('evil-overwrite'));
            } catch (Conflict) {
                $caughtOverwrite = true;
            }

            $this->assertTrue($caughtOverwrite, 'MEDIUM-2b: putStreamExclusive() must throw Conflict if destination file already exists.');
            $this->assertSame(
                'good-committed-content',
                file_get_contents($targetFile),
                'MEDIUM-2b: Existing file contents must remain untouched when concurrent exclusive write collides.'
            );
        } finally {
            @unlink($targetFile);
            @rmdir($tmpDir);
        }

        // 4c. QA [22:51] MEDIUM-1: Explicit storageFilePath OR beforeSave-hook-assigned ID MUST also trigger conflict check!
        $fsExistsTrue = $this->createMock(FileStorageManager::class);
        $fsExistsTrue->method('exists')->willReturn(true);
        $fsExistsTrue->expects($this->never())->method('putContents');
        $fsExistsTrue->expects($this->never())->method('putContentsExclusive');

        $hookManager = $this->createMock(HookManager::class);
        $hookManager->method('process')->willReturnCallback(
            static function (string $et, string $type, Entity $e): void {
                if ($type === 'beforeSave' && $e->get('type') === 'hook-id') {
                    $e->set('id', 'att-hook-explicit-id');
                }
            }
        );

        $idGen = $this->createMock(RecordIdGenerator::class);
        $idGen->method('generate')->willReturn('att-auto-gen-1');

        $metadataHooksOn = $this->createMock(Metadata::class);
        $metadataHooksOn->method('get')->willReturn(false);

        $repoHooks = new AttachmentRepository(
            Attachment::ENTITY_TYPE,
            $em,
            $this->createMock(EntityFactory::class),
            $metadataHooksOn,
            $hookManager,
            $this->createMock(ApplicationState::class),
            $idGen,
            $this->createMock(SystemUser::class),
            null
        );
        $repoHooks->setFileStorageManager($fsExistsTrue);
        $repoHooks->setConfig($config);

        $attWithCustomPath = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $attWithCustomPath->set('storageFilePath', 'custom/existing-file.bin');
        $attWithCustomPath->setContents('overwrite-custom-path');
        $caughtPathConflict = false;
        try {
            $repoHooks->save($attWithCustomPath);
        } catch (Conflict) {
            $caughtPathConflict = true;
        }
        $this->assertTrue(
            $caughtPathConflict,
            'QA MEDIUM-1: Explicit storageFilePath must trigger conflict check before writing storage.'
        );

        // QA LOW-2: Pure-DB storageFilePath conflict branch (exists() === false, DB OR[storageFilePath] finds row).
        $fsExistsFalse = $this->createMock(FileStorageManager::class);
        $fsExistsFalse->method('exists')->willReturn(false);
        $fsExistsFalse->expects($this->never())->method('putContents');
        $fsExistsFalse->expects($this->never())->method('putContentsExclusive');

        $capturedPathDbQueries = [];
        $sbPathConflict = $this->createMock(RDBSelectBuilder::class);
        $sbPathConflict->method('limit')->willReturnSelf();
        $sbPathConflict->method('forShare')->willReturnSelf();
        $sbPathConflict->method('findOne')->willReturn(new Attachment(Attachment::ENTITY_TYPE, $attDefs));

        $attRepoPathDb = $this->createMock(RDBRepository::class);
        $attRepoPathDb->method('clone')->willReturnCallback(
            static function (Select $q) use (&$capturedPathDbQueries, $sbPathConflict): RDBSelectBuilder {
                $capturedPathDbQueries[] = $q->getRaw();

                return $sbPathConflict;
            }
        );

        $txMgrPathDb = $this->createMock(TransactionManager::class);
        $txMgrPathDb->method('isStarted')->willReturn(true);

        $emPathDb = $this->createMock(EntityManager::class);
        $emPathDb->method('getTransactionManager')->willReturn($txMgrPathDb);
        $emPathDb->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($attRepoPathDb);

        $repoPathDb = new AttachmentRepository(
            Attachment::ENTITY_TYPE,
            $emPathDb,
            $this->createMock(EntityFactory::class),
            $metadataHooksOn,
            $hookManager,
            $this->createMock(ApplicationState::class),
            $idGen,
            $this->createMock(SystemUser::class),
            null
        );
        $repoPathDb->setFileStorageManager($fsExistsFalse);
        $repoPathDb->setConfig($config);

        $attPureDbPath = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $attPureDbPath->set('storageFilePath', 'custom/db-only-conflict.bin');
        $attPureDbPath->setContents('should-not-write');
        $caughtPureDbPathConflict = false;
        try {
            $repoPathDb->save($attPureDbPath);
        } catch (Conflict) {
            $caughtPureDbPathConflict = true;
        }
        $this->assertTrue(
            $caughtPureDbPathConflict,
            'QA LOW-2: Pure-DB storageFilePath conflict (exists()===false) must throw Conflict via OR[storageFilePath].'
        );
        $this->assertNotEmpty($capturedPathDbQueries);
        $this->assertSame(
            'custom/db-only-conflict.bin',
            $capturedPathDbQueries[0]['whereClause']['OR']['storageFilePath'] ?? null,
            'QA LOW-2: Pure-DB conflict check must query OR[storageFilePath].'
        );

        $attHookAssignedId = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $attHookAssignedId->set('type', 'hook-id');
        $attHookAssignedId->setContents('overwrite-hook-id');
        $caughtHookConflict = false;
        try {
            $repoHooks->save($attHookAssignedId);
        } catch (Conflict) {
            $caughtHookConflict = true;
        }
        $this->assertTrue(
            $caughtHookConflict,
            'QA MEDIUM-1: beforeSave hook mutating entity ID must trigger conflict check before writing storage.'
        );

        // 4d. FileStorage\Manager::putContentsExclusive() routes EspoUploadDir to putStreamExclusive()
        //     and guards non-EspoUploadDir storages via exists() -> Conflict without calling putStream().
        $espoDirStorage = $this->createMock(EspoUploadDir::class);
        $espoDirStorage->expects($this->once())->method('putStreamExclusive');
        $espoDirStorage->expects($this->never())->method('putStream');

        $remoteStorage = $this->createMock(FileStorageInterface::class);
        $remoteStorage->method('exists')->willReturn(true);
        $remoteStorage->expects($this->never())->method('putStream');

        $fsFactory = $this->createMock(FileStorageFactory::class);
        $fsFactory->method('create')->willReturnCallback(
            static fn (string $name): FileStorageInterface =>
                $name === 'EspoUploadDir' ? $espoDirStorage : $remoteStorage
        );
        $realFsManager = new FileStorageManager($fsFactory);

        $localAtt = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $localAtt->set(['id' => 'att-local-1', 'storage' => 'EspoUploadDir']);
        $realFsManager->putContentsExclusive($localAtt, 'local-bytes');

        $remoteAtt = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $remoteAtt->set(['id' => 'att-s3-1', 'storage' => 'AwsS3']);
        $caughtRemoteConflict = false;
        try {
            $realFsManager->putContentsExclusive($remoteAtt, 'remote-bytes');
        } catch (Conflict) {
            $caughtRemoteConflict = true;
        }
        $this->assertTrue($caughtRemoteConflict, 'putContentsExclusive() must throw Conflict on non-EspoUploadDir storage when target exists.');

        // 4e. cleanupOrphanStoredFile() must include storageFilePath in OR refCount check (never unlink shared custom path).
        $capturedCleanupWhere = null;
        $cleanupSb = $this->createMock(RDBSelectBuilder::class);
        $cleanupSb->method('count')->willReturn(1);
        $cleanupRepo = $this->createMock(RDBRepository::class);
        $cleanupRepo->method('where')->willReturnCallback(
            static function (array $w) use (&$capturedCleanupWhere, $cleanupSb): RDBSelectBuilder {
                $capturedCleanupWhere = $w;

                return $cleanupSb;
            }
        );

        $txIdle = $this->createMock(TransactionManager::class);
        $txIdle->method('isStarted')->willReturn(false);
        $emCleanup = $this->createMock(EntityManager::class);
        $emCleanup->method('getTransactionManager')->willReturn($txIdle);
        $emCleanup->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($cleanupRepo);

        $fsNeverUnlink = $this->createMock(FileStorageManager::class);
        $fsNeverUnlink->expects($this->never())->method('unlink');

        $repoCleanup = new AttachmentRepository(
            Attachment::ENTITY_TYPE,
            $emCleanup,
            $this->createMock(EntityFactory::class),
            $metadataHooksOn,
            $this->createMock(HookManager::class),
            $this->createMock(ApplicationState::class),
            $idGen,
            $this->createMock(SystemUser::class),
            null
        );
        $repoCleanup->setFileStorageManager($fsNeverUnlink);
        $repoCleanup->setConfig($config);

        $snapshotWithPath = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $snapshotWithPath->set(['id' => 'att-snap-1', 'storageFilePath' => 'shared/custom.bin']);
        $mCleanup = new ReflectionMethod(AttachmentRepository::class, 'cleanupOrphanStoredFile');
        $this->assertTrue($mCleanup->invoke($repoCleanup, $snapshotWithPath));
        $this->assertSame('shared/custom.bin', $capturedCleanupWhere['OR']['storageFilePath'] ?? null);
    }

    public function testQaMedium2AttachmentAccessCheckerBlocksSpoofedNonAttachmentFieldOnGenericHostEdit(): void
    {
        $owner = new CoreEntity('KnowledgeBaseArticle', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'body' => ['type' => Entity::TEXT],
            ],
        ]);
        $owner->set([
            'id' => 'kba-1',
            'name' => 'Article',
            'body' => '<p><img src="?entryPoint=attachment&id=att-kba-1"></p>',
        ]);

        $attDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'relatedId' => ['type' => Entity::FOREIGN_ID],
                'relatedType' => ['type' => Entity::VARCHAR],
                'field' => ['type' => Entity::VARCHAR],
                'role' => ['type' => Entity::VARCHAR],
                'createdById' => ['type' => Entity::FOREIGN_ID],
            ],
        ];

        // Spoofed field='name' (not in $allMatchedFields=['body']) when attachments is edit=no -> MUST deny EDIT!
        $vaFactory = $this->createMock(ValueAccessorFactory::class);
        $spoofedAtt = new Attachment(Attachment::ENTITY_TYPE, $attDefs, null, $vaFactory);
        $spoofedAtt->set([
            'id' => 'att-kba-1',
            'parentType' => 'KnowledgeBaseArticle',
            'parentId' => 'kba-1',
            'relatedType' => null,
            'relatedId' => null,
            'field' => 'name',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'createdById' => 'u-1',
        ]);
        $spoofedAtt->setAsNotNew();
        $spoofedAtt->updateFetchedValues();

        // Positive control: legitimate field='body' matching $allMatchedFields=['body'] -> MUST allow EDIT!
        $legitAtt = new Attachment(Attachment::ENTITY_TYPE, $attDefs, null, $vaFactory);
        $legitAtt->set([
            'id' => 'att-kba-1',
            'parentType' => 'KnowledgeBaseArticle',
            'parentId' => 'kba-1',
            'relatedType' => null,
            'relatedId' => null,
            'field' => 'body',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'createdById' => 'u-1',
        ]);
        $legitAtt->setAsNotNew();
        $legitAtt->updateFetchedValues();

        $kbaDefs = EntityDefs::fromRaw(['attributes' => ['id' => ['type' => Entity::ID]]], 'KnowledgeBaseArticle');
        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->with('KnowledgeBaseArticle')->willReturn(true);
        $defs->method('getEntity')->with('KnowledgeBaseArticle')->willReturn($kbaDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with('KnowledgeBaseArticle')->willReturn(true);
        $em->method('getRepository')->with('KnowledgeBaseArticle')->willReturn($this->createMock(RDBRepository::class));
        $em->method('getDefs')->willReturn($defs);
        $em->method('getEntityById')->with('KnowledgeBaseArticle', 'kba-1')->willReturn($owner);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (mixed $path): mixed => $path === ['entityDefs', 'KnowledgeBaseArticle', 'fields']
                ? [
                    'name' => ['type' => 'varchar'],
                    'body' => ['type' => 'wysiwyg'],
                    'attachments' => ['type' => 'attachmentMultiple'],
                ]
                : null
        );

        $configureAclMgr = static function ($mgr): void {
            $mgr->method('checkEntityRead')->willReturn(true);
            $mgr->method('checkEntityEdit')->willReturn(true);
            $mgr->method('checkEntityDelete')->willReturn(true);
            $mgr->method('tryCheck')->willReturn(true);
            $mgr->method('checkLink')->willReturnCallback(
                static fn (User $u, string $s, string $l, string $a = Table::ACTION_READ): bool =>
                    !($s === 'KnowledgeBaseArticle' && $l === 'attachments' && $a === Table::ACTION_EDIT)
            );
            $mgr->method('checkField')->willReturnCallback(
                static fn (User $u, string $s, string $f, string $a = Table::ACTION_READ): bool =>
                    !($s === 'KnowledgeBaseArticle' && $f === 'attachments' && $a === Table::ACTION_EDIT)
            );
            $mgr->method('getScopeForbiddenFieldList')->willReturnCallback(
                static fn (User $u, string $s, string $a = Table::ACTION_READ): array =>
                    $s === 'KnowledgeBaseArticle' && $a === Table::ACTION_EDIT ? ['attachments'] : []
            );
            $mgr->method('getScopeForbiddenLinkList')->willReturn([]);
            $mgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        };

        $internalAclMgr = $this->createMock(AclManager::class);
        $configureAclMgr($internalAclMgr);
        $internalDef = $this->createMock(DefaultAccessChecker::class);
        $internalDef->method('checkEntityEdit')->willReturn(true);
        $internalChecker = new InternalAttachmentAccessChecker($internalDef, $internalAclMgr, $em, $this->createMock(StreamService::class));
        $internalChecker->setMetadata($metadata);

        $portalAclMgr = $this->createMock(PortalAclManager::class);
        $configureAclMgr($portalAclMgr);
        $portalDef = $this->createMock(PortalDefaultAccessChecker::class);
        $portalDef->method('checkEntityEdit')->willReturn(true);
        $portalChecker = new PortalAttachmentAccessChecker($portalDef, $portalAclMgr, $em, $this->createMock(StreamService::class));
        $portalChecker->setMetadata($metadata);

        $internalUser = $this->createMock(User::class);
        $internalUser->method('getId')->willReturn('u-1');
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);

        $scopeData = ScopeData::fromRaw((object) ['read' => Table::LEVEL_ALL, 'edit' => Table::LEVEL_ALL, 'delete' => Table::LEVEL_ALL]);

        $this->assertTrue($internalChecker->checkEntityEdit($internalUser, $legitAtt, $scopeData), 'Positive control (Internal): field=body editable.');
        $this->assertFalse(
            $internalChecker->checkEntityEdit($internalUser, $spoofedAtt, $scopeData),
            'QA MEDIUM-2 (Internal): Spoofed field=name must NOT bypass edit=no on KnowledgeBaseArticle.attachments.'
        );

        $this->assertTrue($portalChecker->checkEntityEdit($portalUser, $legitAtt, $scopeData), 'Positive control (Portal): field=body editable.');
        $this->assertFalse(
            $portalChecker->checkEntityEdit($portalUser, $spoofedAtt, $scopeData),
            'QA MEDIUM-2 (Portal): Spoofed field=name must NOT bypass edit=no on KnowledgeBaseArticle.attachments.'
        );
    }

    public function testMedium3ExportPromotesCustomCheckerToWildcardEvenWhenMandatoryAttributeListIsNonEmpty(): void
    {
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (mixed $path): mixed => match ($path) {
                // Case (Portal) has custom portalAccessCheckerClassName AND non-empty UI mandatoryAttributeList,
                // but NO selectDefs.Case.aclPortalAttributeList -> MUST still promote to ['*']!
                ['recordDefs', 'Case', 'mandatoryAttributeList'] => ['name', 'status'],
                ['aclDefs', 'Case', 'portalAccessCheckerClassName'] => 'Espo\\Modules\\Crm\\Classes\\AclPortal\\CaseObj\\AccessChecker',
                // Explicit selectDefs.CustomScoped.aclAttributeList -> retains narrow select + merged attrs!
                ['recordDefs', 'CustomScoped', 'mandatoryAttributeList'] => ['name'],
                ['selectDefs', 'CustomScoped', 'aclAttributeList'] => ['secretGate'],
                ['aclDefs', 'CustomScoped', 'accessCheckerClassName'] => 'Espo\\Classes\\Acl\\CustomScoped\\AccessChecker',
                default => null,
            }
        );

        $customScopedDefs = EntityDefs::fromRaw([
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'secretGate' => ['type' => Entity::VARCHAR],
            ],
        ], 'CustomScoped');
        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(
            static fn (string $e): bool => $e === 'CustomScoped'
        );
        $defs->method('getEntity')->with('CustomScoped')->willReturn($customScopedDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);

        $makeExport = fn (bool $isPortal): Export => new Export(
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
            (function () use ($isPortal): User {
                $u = $this->createMock(User::class);
                $u->method('isPortal')->willReturn($isPortal);

                return $u;
            })(),
            $this->createMock(ApplierClassNameListProvider::class)
        );

        $prepare = new ReflectionMethod(Export::class, 'prepareSearchParams');

        /** @var SearchParams $preparedCase */
        $preparedCase = $prepare->invoke(
            $makeExport(true),
            ExportParams::create('Case')
                ->withSearchParams(SearchParams::create()->withSelect(['id', 'name']))
                ->withAccessControl(true)
        );
        $this->assertSame(
            ['*'],
            $preparedCase->getSelect(),
            'MEDIUM-3: Custom-checker entity without selectDefs.acl*AttributeList must promote to ["*"] even when recordDefs.mandatoryAttributeList is non-empty.'
        );

        // Positive control: entity declaring explicit selectDefs.aclAttributeList keeps narrow select!
        /** @var SearchParams $preparedCustom */
        $preparedCustom = $prepare->invoke(
            $makeExport(false),
            ExportParams::create('CustomScoped')
                ->withSearchParams(SearchParams::create()->withSelect(['id']))
                ->withAccessControl(true)
        );
        $this->assertSame(['id', 'name', 'secretGate'], $preparedCustom->getSelect());
    }

    private function createSalesByMonth(string $timeZone): SalesByMonth
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkField')->willReturn(true);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $k, mixed $d = null): mixed => match ($k) {
                'fiscalYearShift' => 0,
                'timeZone' => $timeZone,
                default => $d,
            }
        );

        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetchAll')->willReturn([]);

        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturn($sth);

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryExecutor')->willReturn($executor);

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturnSelf();
        $coreSb->method('withStrictAccessControl')->willReturnSelf();
        $coreSb->method('buildQueryBuilder')->willReturnCallback(
            static fn (): SelectBuilder => SelectBuilder::create()->from('Opportunity')
        );

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $util = $this->createMock(ReportUtil::class);
        $util->method('getWonStageList')->willReturn(['Closed Won']);

        return new SalesByMonth($acl, $config, $em, $sbf, $util);
    }

    /**
     * @param class-string<SalesPipeline|ByStage|ByLeadSource> $reportClass
     */
    private function captureReportStartDate(string $reportClass, string $timeZone, DateTimeImmutable $instant): ?string
    {
        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkField')->willReturn(true);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $k, mixed $d = null): mixed => match ($k) {
                'fiscalYearShift' => 0,
                'timeZone' => $timeZone,
                default => $d,
            }
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn([]);

        $capturedQuery = null;
        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetchAll')->willReturn([]);
        $executor = $this->createMock(QueryExecutor::class);
        $executor->method('execute')->willReturnCallback(
            static function (Select $q) use (&$capturedQuery, $sth): PDOStatement {
                $capturedQuery = $q;

                return $sth;
            }
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryExecutor')->willReturn($executor);

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturnSelf();
        $coreSb->method('withStrictAccessControl')->willReturnSelf();
        $coreSb->method('buildQueryBuilder')->willReturnCallback(
            static fn (): SelectBuilder => SelectBuilder::create()->from('Opportunity')
        );

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $util = $this->createMock(ReportUtil::class);
        $util->method('getLostStageList')->willReturn(['Closed Lost']);
        $util->method('getWonStageList')->willReturn(['Closed Won']);

        $report = new $reportClass($acl, $config, $metadata, $em, $sbf, $util);
        $range = (new DateRange(DateRange::TYPE_CURRENT_MONTH))->withReferenceNow($instant);
        $report->run($range);

        $raw = $capturedQuery?->getRaw() ?? [];
        $where = $raw['whereClause'] ?? [];

        foreach ($where as $item) {
            if (is_array($item) && isset($item['closeDate>=']) && is_string($item['closeDate>='])) {
                return $item['closeDate>='];
            }
        }

        return null;
    }
}
