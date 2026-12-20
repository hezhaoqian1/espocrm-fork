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
use Espo\Classes\Acl\Note\AccessChecker as InternalNoteAccessChecker;
use Espo\Classes\AclPortal\Note\AccessChecker as PortalNoteAccessChecker;
use Espo\Classes\RecordHooks\Note\AssignmentCheck;
use Espo\Core\Acl;
use Espo\Core\Acl\DefaultAccessChecker as InternalDefaultAccessChecker;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FieldProcessing\Loader\Params as LoaderParams;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Portal\Acl\DefaultAccessChecker as PortalDefaultAccessChecker;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\Output\FilterProvider;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Record\ServiceFactory as RecordServiceFactory;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\DataLoader\Loader;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Export\AdditionalFieldsLoaderFactory;
use Espo\Tools\Export\Collection as ExportCollection;
use Espo\Tools\Export\Export;
use Espo\Tools\Export\Params as ExportParams;
use Espo\Tools\Export\Processor;
use Espo\Tools\Export\Processor\Params as ProcessorParams;
use Espo\Tools\Export\ProcessorFactory;
use Espo\Tools\Export\ProcessorParamsHandlerFactory;
use Espo\Tools\Stream\RecordService\QueryHelper;
use GuzzleHttp\Psr7\Utils;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * Wave #219 TDD regression suite for Live Radar BUG-47 (Note list / export / portal ACL):
 *
 * 1. recordDefs/Note.json: exportDisabled=true & mandatoryAttributeList includes parentId,
 *    isInternal, targetType, isGlobal (without forcing post MEDIUMTEXT blob).
 * 2. Services\Note::find(): enforces per-entity checkEntityRead() under REPEATABLE READ snapshot
 *    with $seenIds dedup, required ACL select attributes, and accurate readable totals/pagination.
 * 3. Tools\Export\Collection & Export::run(): filter out entities failing $acl->checkEntityRead()
 *    when applyAccessControl=true (preserving BC when applyAccessControl=false).
 * 4. Classes\Acl{,Portal}\Note\AccessChecker: Portal denies standalone Note creation even when
 *    defaultAccessChecker returns true; both checkers hydrate partially-loaded Notes missing ACL attrs.
 * 5. Classes\RecordHooks\Note\AssignmentCheck: rejects Portal users and treats null messagePermission
 *    as LEVEL_NO (fail-closed against global/team/user stream spam).
 */
class Wave219Bug47NoteAclHardeningTest extends TestCase
{
    public function testRecordDefsNoteDisablesExportAndIncludesRequiredAclAttributes(): void
    {
        $raw = file_get_contents('application/Espo/Resources/metadata/recordDefs/Note.json');
        $this->assertIsString($raw);

        $defs = json_decode($raw, true);
        $this->assertIsArray($defs);

        $this->assertTrue(
            ($defs['exportDisabled'] ?? false) === true,
            'BUG-47: recordDefs/Note.json must set exportDisabled=true to block Note export API.'
        );

        $mandatory = $defs['mandatoryAttributeList'] ?? [];
        $this->assertIsArray($mandatory);
        $this->assertNotContains('post', $mandatory, 'post MEDIUMTEXT blob must stay out of mandatoryAttributeList.');

        foreach (['parentId', 'isInternal', 'targetType', 'isGlobal', 'type', 'parentType', 'relatedType', 'relatedId', 'createdById', 'data'] as $attr) {
            $this->assertContains(
                $attr,
                $mandatory,
                "BUG-47: recordDefs/Note.json mandatoryAttributeList must include '$attr' for ACL checks."
            );
        }

        $aclRaw = file_get_contents('application/Espo/Resources/metadata/entityAcl/Note.json');
        $this->assertIsString($aclRaw);
        $aclDefs = json_decode($aclRaw, true);
        $this->assertIsArray($aclDefs);
        $this->assertTrue(
            ($aclDefs['links']['portals']['readOnly'] ?? false) === true,
            'entityAcl/Note.json must mark portals link readOnly=true symmetrically with teams and users.'
        );
    }

    public function testNoteServiceFindFiltersUnreadableNotesAndForcesAclSelectAttributes(): void
    {
        $serviceClass = 'Espo\\Services\\Note';
        $this->assertTrue(
            class_exists($serviceClass),
            'BUG-47: Espo\\Services\\Note must exist to enforce per-entity checkEntityRead() on Note::find().'
        );

        $etProp = new ReflectionProperty(BaseEntity::class, 'entityType');

        $readableNote = $this->createMock(Note::class);
        $readableNote->method('hasId')->willReturn(true);
        $readableNote->method('getId')->willReturn('note-ok-1');
        $clearedAttrs = [];
        $readableNote->method('clear')->willReturnCallback(
            static function (string $attr) use (&$clearedAttrs): void {
                $clearedAttrs[] = $attr;
            }
        );
        $etProp->setValue($readableNote, Note::ENTITY_TYPE);

        $revokedParentNote = $this->createMock(Note::class);
        $revokedParentNote->method('hasId')->willReturn(true);
        $revokedParentNote->method('getId')->willReturn('note-revoked-2');
        $etProp->setValue($revokedParentNote, Note::ENTITY_TYPE);

        $internalNote = $this->createMock(Note::class);
        $internalNote->method('hasId')->willReturn(true);
        $internalNote->method('getId')->willReturn('note-internal-3');
        $etProp->setValue($internalNote, Note::ENTITY_TYPE);

        $capturedSelect = null;
        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->method('from')->willReturnSelf();
        $coreSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $coreSelectBuilder->method('withSearchParams')->willReturnCallback(
            static function (SearchParams $sp) use (&$capturedSelect, $coreSelectBuilder): CoreSelectBuilder {
                $capturedSelect = $sp->getSelect();

                return $coreSelectBuilder;
            }
        );
        $coreSelectBuilder->method('withAdditionalApplierClassNameList')->willReturnSelf();
        $coreSelectBuilder->method('buildQueryBuilder')->willReturn(
            SelectBuilder::create()->from(Note::ENTITY_TYPE)
        );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($coreSelectBuilder);

        $applierProvider = $this->createMock(ApplierClassNameListProvider::class);
        $applierProvider->method('get')->willReturn([]);

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);
        $listLoadProcessor->expects($this->once())->method('process')->with($readableNote, $this->anything());

        $filterProvider = $this->createMock(FilterProvider::class);
        $queryHelper = $this->createMock(QueryHelper::class);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            static fn (string $class): object => match ($class) {
                SelectBuilderFactory::class => $selectBuilderFactory,
                ListLoadProcessor::class => $listLoadProcessor,
                FilterProvider::class => $filterProvider,
                QueryHelper::class => $queryHelper,
                default => throw new \LogicException("Unexpected class: $class"),
            }
        );
        $aclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $aclManagerProvider->method('get')->willReturn($this->createMock(PortalAclManager::class));

        $injectableFactory->method('create')->willReturnCallback(
            static fn (string $class): object => match ($class) {
                ApplierClassNameListProvider::class => $applierProvider,
                UserAclManagerProvider::class => $aclManagerProvider,
                default => throw new \LogicException("Unexpected class: $class"),
            }
        );

        $rdbSb = $this->createMock(RDBSelectBuilder::class);
        $rdbSb->method('find')->willReturn(
            new EntityCollection([$readableNote, $revokedParentNote, $internalNote], Note::ENTITY_TYPE)
        );

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')->willReturn($rdbSb);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('getLevel')->willReturn(0);
        $txManager->method('run')->willReturnCallback(static fn (Closure $fn) => $fn());

        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturn(true);
        $pdo->method('getAttribute')->willReturn('mysql');

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepository')->with(Note::ENTITY_TYPE)->willReturn($noteRepo);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getPDO')->willReturn($pdo);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->with(Note::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('checkEntityRead')->willReturnCallback(
            static fn (Entity $e): bool => $e->getId() === 'note-ok-1'
        );

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-portal');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(null);

        $ref = new ReflectionClass($serviceClass);
        /** @var \Espo\Services\Record<Note> $service */
        $service = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('entityType')->setValue($service, Note::ENTITY_TYPE);
        $service->setEntityManager($em);
        $service->setUser($user);
        $service->setAcl($acl);
        $service->setMetadata($metadata);
        $service->setInjectableFactory($injectableFactory);
        $service->setConfig($this->createMock(Config::class));

        $result = $service->find(SearchParams::create()->withSelect(['id', 'post'])->withMaxSize(10));

        $items = iterator_to_array($result->getCollection());
        $this->assertCount(1, $items, 'BUG-47: Services\\Note::find() must exclude notes failing checkEntityRead().');
        $this->assertSame('note-ok-1', $items[0]->getId());
        $this->assertSame(1, $result->getTotal(), 'BUG-47: Total count must reflect only readable notes.');
        $this->assertIsArray($capturedSelect);
        foreach (['parentId', 'parentType', 'isInternal', 'targetType', 'isGlobal', 'createdById', 'type', 'data'] as $req) {
            $this->assertContains($req, $capturedSelect, "Narrow Note::find() select must force ACL attribute '$req'.");
            $this->assertContains($req, $clearedAttrs, "Extra ACL attribute '$req' not in caller select must be cleared after output.");
        }
        $this->assertNotContains('id', $clearedAttrs);
        $this->assertNotContains('post', $clearedAttrs);
    }

    public function testExportCollectionAndExportSkipEntitiesFailingCheckEntityRead(): void
    {
        $em = $this->createMock(EntityManager::class);
        $defsArr = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'post' => ['type' => Entity::TEXT],
            ],
        ];
        $allowedNote = new CoreEntity('Note', $defsArr, $em);
        $allowedNote->setMultiple(['id' => 'n-allow', 'post' => 'visible']);

        $deniedNote = new CoreEntity('Note', $defsArr, $em);
        $deniedNote->setMultiple(['id' => 'n-deny', 'post' => 'secret']);

        $entityDefs = EntityDefs::fromRaw($defsArr, 'Note');
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('Note')->willReturn($entityDefs);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getNewEntity')->with('Note')->willReturn(new CoreEntity('Note', $defsArr, $em));

        $att = $this->createMock(Attachment::class);
        $att->method('setName')->willReturnSelf();
        $att->method('setRole')->willReturnSelf();
        $att->method('setType')->willReturnSelf();
        $att->method('setSize')->willReturnSelf();
        $att->method('getId')->willReturn('att-exp-1');

        $attRepo = $this->createMock(RDBRepository::class);
        $attRepo->method('getNew')->willReturn($att);
        $em->method('getRepositoryByClass')->with(Attachment::class)->willReturn($attRepo);

        $acl = $this->createMock(Acl::class);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeRestrictedAttributeList')->willReturn([]);
        $acl->method('checkEntityRead')->willReturnCallback(
            static fn (Entity $e): bool => $e->getId() === 'n-allow'
        );

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (mixed $key): mixed => match ($key) {
                ['app', 'export', 'formatDefs', 'csv', 'fileExtension'] => 'csv',
                ['app', 'export', 'formatDefs', 'csv', 'mimeType'] => 'text/csv',
                default => null,
            }
        );

        // 3a. With applyAccessControl=true: deniedNote MUST be skipped (never prepared or yielded)!
        $preparedIds = [];
        $recordService = $this->createMock(RecordService::class);
        $recordService->method('prepareEntityForOutput')->willReturnCallback(
            static function (Entity $e) use (&$preparedIds): void {
                $preparedIds[] = $e->getId();
            }
        );
        $recordServiceFactory = $this->createMock(RecordServiceFactory::class);
        $recordServiceFactory->method('createForUser')->willReturn($recordService);

        $yieldedIds = [];
        $processor = $this->createMock(Processor::class);
        $processor->method('process')->willReturnCallback(
            static function (ProcessorParams $p, ExportCollection $c) use (&$yieldedIds) {
                foreach ($c as $item) {
                    $yieldedIds[] = $item->getId();
                }

                return Utils::streamFor('id,post');
            }
        );
        $processorFactory = $this->createMock(ProcessorFactory::class);
        $processorFactory->method('create')->willReturn($processor);

        $export = new Export(
            $processorFactory,
            $this->createMock(ProcessorParamsHandlerFactory::class),
            $this->createMock(AdditionalFieldsLoaderFactory::class),
            $this->createMock(SelectBuilderFactory::class),
            $recordServiceFactory,
            $acl,
            $em,
            $metadata,
            $this->createMock(FileStorageManager::class),
            $this->createMock(ListLoadProcessor::class),
            $this->createMock(FieldUtil::class),
            $user,
            $this->createMock(ApplierClassNameListProvider::class),
        );

        $export
            ->setParams(ExportParams::create('Note')->withFormat('csv')->withAttributeList(['id', 'post'])->withAccessControl(true))
            ->setCollection(new EntityCollection([$allowedNote, $deniedNote], 'Note'))
            ->run();

        $this->assertSame(['n-allow'], $yieldedIds, 'BUG-47: Export must skip entities failing checkEntityRead() when applyAccessControl=true.');
        $this->assertSame(['n-allow'], $preparedIds, 'BUG-47: Denied entities must never enter prepareEntityForOutput().');

        // 3b. With applyAccessControl=false: both entities remain yielded (BC preserved).
        $yieldedNoAcl = [];
        $processorNoAcl = $this->createMock(Processor::class);
        $processorNoAcl->method('process')->willReturnCallback(
            static function (ProcessorParams $p, ExportCollection $c) use (&$yieldedNoAcl) {
                foreach ($c as $item) {
                    $yieldedNoAcl[] = $item->getId();
                }

                return Utils::streamFor('id,post');
            }
        );
        $processorFactoryNoAcl = $this->createMock(ProcessorFactory::class);
        $processorFactoryNoAcl->method('create')->willReturn($processorNoAcl);

        $exportNoAcl = new Export(
            $processorFactoryNoAcl,
            $this->createMock(ProcessorParamsHandlerFactory::class),
            $this->createMock(AdditionalFieldsLoaderFactory::class),
            $this->createMock(SelectBuilderFactory::class),
            $recordServiceFactory,
            $acl,
            $em,
            $metadata,
            $this->createMock(FileStorageManager::class),
            $this->createMock(ListLoadProcessor::class),
            $this->createMock(FieldUtil::class),
            $user,
            $this->createMock(ApplierClassNameListProvider::class),
        );

        $exportNoAcl
            ->setParams(ExportParams::create('Note')->withFormat('csv')->withAttributeList(['id', 'post'])->withAccessControl(false))
            ->setCollection(new EntityCollection([clone $allowedNote, clone $deniedNote], 'Note'))
            ->run();

        $this->assertSame(['n-allow', 'n-deny'], $yieldedNoAcl, 'BC: applyAccessControl=false must yield all rows.');
    }

    public function testPortalNoteAccessCheckerDeniesStandaloneCreateAndHydratesPartialRead(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('isSuperAdmin')->willReturn(false);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);

        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('u-reg');
        $regularUser->method('isPortal')->willReturn(false);
        $regularUser->method('isSuperAdmin')->willReturn(false);
        $regularUser->method('isEffectiveAdmin')->willReturn(false);

        // 4a. Portal standalone Note create MUST return false even when defaultAccessChecker returns true!
        $standaloneNote = $this->createMock(Note::class);
        $standaloneNote->method('getParentType')->willReturn(null);
        $standaloneNote->method('getParentId')->willReturn(null);

        $portalDefaultAllow = $this->createMock(PortalDefaultAccessChecker::class);
        $portalDefaultAllow->method('checkEntityCreate')->willReturn(true);

        $noteDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'type' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::VARCHAR],
                'relatedId' => ['type' => Entity::FOREIGN_ID],
                'relatedType' => ['type' => Entity::VARCHAR],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'isInternal' => ['type' => Entity::BOOL],
                'targetType' => ['type' => Entity::VARCHAR],
                'isGlobal' => ['type' => Entity::BOOL],
                'data' => ['type' => Entity::JSON_OBJECT],
            ],
            'relations' => [],
        ];

        $noopLoader = new class () implements Loader {
            public function load(Entity $entity, array $clearedMap): void {}
        };

        // Full persisted DB note IS internal (must be blocked for portal user) and linked to revoked Case!
        $fullInternalNote = new Note(Note::ENTITY_TYPE, $noteDefs, null, null, null, $noopLoader);
        $fullInternalNote->setMultiple([
            'id' => 'note-partial-1',
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentId' => 'case-revoked',
            'relatedType' => null,
            'relatedId' => null,
            'createdById' => 'u-portal',
            'isInternal' => true,
            'targetType' => null,
            'isGlobal' => false,
            'data' => (object) [],
        ]);
        $fullInternalNote->setAsFetched();

        // Partially loaded Note missing isInternal & parentId (only id, type, createdById loaded):
        $partialNote = new Note(Note::ENTITY_TYPE, $noteDefs, null, null, null, $noopLoader);
        $partialNote->setMultiple([
            'id' => 'note-partial-1',
            'type' => Note::TYPE_POST,
            'createdById' => 'u-portal',
        ]);
        $partialNote->setAsFetched();
        $partialNote->setAsPartiallyLoaded();

        $revokedCase = $this->createMock(Entity::class);
        $revokedCase->method('getId')->willReturn('case-revoked');
        $rdbRepo = $this->createMock(RDBRepository::class);
        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(static fn (string $t): bool => $t === 'Case');
        $defs->method('getEntity')->willReturn(EntityDefs::fromRaw([], 'Case'));

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturnCallback(static fn (string $t): bool => $t === 'Case');
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [Note::ENTITY_TYPE, 'note-partial-1'] => $fullInternalNote,
                ['Case', 'case-revoked'] => $revokedCase,
                default => null,
            }
        );

        $portalAclMgr = $this->createMock(PortalAclManager::class);
        $portalAclMgr->method('tryCheck')->willReturn(false);

        $portalChecker = new PortalNoteAccessChecker(
            $portalDefaultAllow,
            $portalAclMgr,
            $em,
            $this->createMock(Config::class)
        );

        $scopeData = ScopeData::fromRaw((object) ['create' => Table::LEVEL_YES, 'read' => Table::LEVEL_OWN]);

        $this->assertFalse(
            $portalChecker->checkEntityCreate($portalUser, $standaloneNote, $scopeData),
            'BUG-47: Portal user must NEVER be allowed to create standalone (parentless) Notes.'
        );
        $this->assertFalse(
            $portalChecker->checkEntityRead($portalUser, $partialNote, $scopeData),
            'BUG-47: Portal Note AccessChecker must hydrate partially-loaded Note missing isInternal/parentId instead of failing open.'
        );

        // 4b. Internal Note AccessChecker must ALSO hydrate partially-loaded Note missing parentId!
        $partialInternalForReg = new Note(Note::ENTITY_TYPE, $noteDefs, null, null, null, $noopLoader);
        $partialInternalForReg->setMultiple([
            'id' => 'note-partial-1',
            'type' => Note::TYPE_POST,
            'createdById' => 'u-reg',
        ]);
        $partialInternalForReg->setAsFetched();
        $partialInternalForReg->setAsPartiallyLoaded();

        $intAclMgr = $this->createMock(AclManager::class);
        $intAclMgr->method('tryCheck')->willReturn(false);

        $intChecker = new InternalNoteAccessChecker(
            $this->createMock(InternalDefaultAccessChecker::class),
            $intAclMgr,
            $em,
            $this->createMock(Config::class)
        );

        $this->assertFalse(
            $intChecker->checkEntityRead($regularUser, $partialInternalForReg, $scopeData),
            'BUG-47: Internal Note AccessChecker must hydrate partially-loaded Note missing parentId instead of treating it as own standalone post.'
        );
    }

    public function testNoteAssignmentCheckBlocksPortalUsersAndUnknownMessagePermission(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('getTeamIdList')->willReturn([]);

        $noPermAcl = $this->createMock(Acl::class);
        $noPermAcl->method('getPermissionLevel')->willReturn(Table::LEVEL_NO);

        $checkPortal = new AssignmentCheck($portalUser, $noPermAcl, $this->createMock(EntityManager::class));

        $selfPost = $this->createMock(Note::class);
        $selfPost->method('getTargetType')->willReturn(Note::TARGET_SELF);
        $selfPost->method('getLinkMultipleIdList')->willReturn([]);

        $caughtPortalSelf = false;
        try {
            $checkPortal->process($selfPost);
        } catch (Forbidden) {
            $caughtPortalSelf = true;
        }
        $this->assertTrue(
            $caughtPortalSelf,
            'BUG-47: AssignmentCheck must block Portal user posting standalone targetType=self note.'
        );

        // Regular user with empty/unknown messagePermission must fail closed on targetType=all!
        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('u-reg');
        $regularUser->method('isPortal')->willReturn(false);
        $regularUser->method('getTeamIdList')->willReturn([]);

        $emptyPermAcl = $this->createMock(Acl::class);
        $emptyPermAcl->method('getPermissionLevel')->willReturn('');

        $globalPost = $this->createMock(Note::class);
        $globalPost->method('getTargetType')->willReturn(Note::TARGET_ALL);
        $globalPost->method('getLinkMultipleIdList')->willReturn([]);

        $checkEmpty = new AssignmentCheck($regularUser, $emptyPermAcl, $this->createMock(EntityManager::class));

        $caughtEmptyAll = false;
        try {
            $checkEmpty->process($globalPost);
        } catch (Forbidden) {
            $caughtEmptyAll = true;
        }
        $this->assertTrue(
            $caughtEmptyAll,
            'BUG-47: AssignmentCheck must fail closed on targetType=all when messagePermission is unrecognized/empty.'
        );
    }
}
