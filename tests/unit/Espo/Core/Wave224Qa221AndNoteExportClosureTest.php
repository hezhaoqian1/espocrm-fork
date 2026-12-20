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

use Espo\Classes\Acl\Attachment\AccessChecker as InternalAttachmentAccessChecker;
use Espo\Classes\Acl\Note\AccessChecker as InternalNoteAccessChecker;
use Espo\Classes\AclPortal\Attachment\AccessChecker as PortalAttachmentAccessChecker;
use Espo\Classes\AclPortal\Note\AccessChecker as PortalNoteAccessChecker;
use Espo\Core\Acl;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Binding\BindingContainer;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\FieldProcessing\Loader\Params as FieldLoaderParams;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Portal\Acl\DefaultAccessChecker as PortalDefaultAccessChecker;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\Output\FilterProvider as OutputFilterProvider;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\Core\Record\Service as RecordService;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\TransactionManager;
use Espo\Services\Note as NoteService;
use Espo\Tools\Export\AdditionalFieldsLoaderFactory;
use Espo\Tools\Export\Collection as ExportCollection;
use Espo\Tools\Export\Export;
use Espo\Tools\Export\Params as ExportParams;
use Espo\Tools\Export\Processor\Params as ExportProcessorParams;
use Espo\Tools\Export\ProcessorFactory;
use Espo\Tools\Export\ProcessorParamsHandlerFactory;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Record\ServiceFactory as RecordServiceFactory;
use Espo\Core\Utils\FieldUtil;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\RecordService\Helper as StreamHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use Espo\Tools\Stream\Service as StreamService;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

class Wave224Qa221AndNoteExportClosureTest extends TestCase
{
    public function testQa221High1NoteWhereEnforcesAttachmentsWhitelistAndForbiddenFields(): void
    {
        $helper = $this->createQueryHelper(
            isSuperAdmin: false,
            canReadAllUsers: true,
            canReadEmailFrom: true,
            canReadEmailAttachments: true,
            forbiddenAttachmentFields: ['size']
        );

        // Forbidden internal Attachment attributes must throw Forbidden on both Note list and Stream!
        foreach ([
            'attachments.storageFilePath',
            'attachments.storage',
            'attachments.sourceId',
            'attachments.relatedId',
            'attachments.relatedType',
            'attachments.role',
            'attachments.global',
            'attachments.size', // forbidden by Attachment field ACL
        ] as $attr) {
            $searchParams = SearchParams::create()->withWhere(
                WhereItem::fromRaw([
                    'type' => 'equals',
                    'attribute' => $attr,
                    'value' => 'probe',
                ])
            );

            $builder = SelectBuilder::create()->from(Note::ENTITY_TYPE);
            $threw = false;
            try {
                $helper->applyNoteListSecurityGuards($builder, $searchParams);
            } catch (Forbidden) {
                $threw = true;
            }
            $this->assertTrue($threw, "HIGH-1: Note where '$attr' must throw Forbidden.");

            $threwStream = false;
            try {
                $helper->buildBaseQueryBuilder($searchParams);
            } catch (Forbidden) {
                $threwStream = true;
            }
            $this->assertTrue($threwStream, "HIGH-1: Stream where '$attr' must throw Forbidden.");
        }

        // Positive control: allowed Attachment attribute 'attachments.name' must pass!
        $okParams = SearchParams::create()->withWhere(
            WhereItem::fromRaw([
                'type' => 'equals',
                'attribute' => 'attachments.name',
                'value' => 'invoice.pdf',
            ])
        );
        $okBuilder = SelectBuilder::create()->from(Note::ENTITY_TYPE);
        $helper->applyNoteListSecurityGuards($okBuilder, $okParams);
        $this->addToAssertionCount(1);
    }

    public function testQa221High2StreamBuildBaseQueryBuilderBlocksSuperParentWhere(): void
    {
        $helper = $this->createQueryHelper(
            isSuperAdmin: false,
            canReadAllUsers: true,
            canReadEmailFrom: true,
            canReadEmailAttachments: true
        );

        foreach (['superParentId', 'superParentType', 'superParent.name'] as $attr) {
            $searchParams = SearchParams::create()->withWhere(
                WhereItem::fromRaw([
                    'type' => 'equals',
                    'attribute' => $attr,
                    'value' => 'acc-secret',
                ])
            );

            $threw = false;
            try {
                $helper->buildBaseQueryBuilder($searchParams);
            } catch (Forbidden) {
                $threw = true;
            }
            $this->assertTrue($threw, "HIGH-2: Stream buildBaseQueryBuilder must block '$attr' blind oracle.");
        }
    }

    public function testQa221Medium1SkipOwnBoolFilterEnforcesCreatedByReadAndExcludesEmailNotes(): void
    {
        // 1a. Note.createdBy forbidden -> skipOwn must throw Forbidden!
        $helperNoCreatedBy = $this->createQueryHelper(
            isSuperAdmin: false,
            canReadAllUsers: true,
            canReadEmailFrom: true,
            canReadEmailAttachments: true,
            forbiddenNoteFields: ['createdBy']
        );

        $skipOwnParams = SearchParams::create()->withBoolFilterList(['skipOwn']);
        $onlyMyParams = SearchParams::create()->withBoolFilterList(['onlyMy']);

        foreach (['skipOwn' => $skipOwnParams, 'onlyMy' => $onlyMyParams] as $label => $params) {
            $threw = false;
            try {
                $helperNoCreatedBy->applyNoteListSecurityGuards(
                    SelectBuilder::create()->from(Note::ENTITY_TYPE),
                    $params
                );
            } catch (Forbidden) {
                $threw = true;
            }
            $this->assertTrue($threw, "MEDIUM-1a/R1-HIGH-1: $label boolFilter must throw Forbidden when Note.createdBy is forbidden.");
        }

        // 1b. Non-super-admin with Email.from read=no -> skipOwn AND onlyMy must exclude email notes in SQL!
        $helperNoEmailFrom = $this->createQueryHelper(
            isSuperAdmin: false,
            canReadAllUsers: true,
            canReadEmailFrom: false,
            canReadEmailAttachments: true
        );

        foreach (['skipOwn' => $skipOwnParams, 'onlyMy' => $onlyMyParams] as $label => $params) {
            $builder = SelectBuilder::create()->from(Note::ENTITY_TYPE);
            $helperNoEmailFrom->applyNoteListSecurityGuards($builder, $params);

            $serialized = (string) json_encode($builder->build()->getRaw()['whereClause'] ?? []);
            $this->assertStringContainsString(
                Note::TYPE_EMAIL_RECEIVED,
                $serialized,
                "MEDIUM-1b/R1-HIGH-1: $label boolFilter must exclude email-backed notes when Email.from is unreadable."
            );
        }

        // 1c. Combining ['skipOwn', 'onlyMy'] boolFilters must throw Forbidden for non-super-admins!
        $combinedThrew = false;
        try {
            $helperNoEmailFrom->applyNoteListSecurityGuards(
                SelectBuilder::create()->from(Note::ENTITY_TYPE),
                SearchParams::create()->withBoolFilterList(['skipOwn', 'onlyMy'])
            );
        } catch (Forbidden) {
            $combinedThrew = true;
        }
        $this->assertTrue($combinedThrew, 'R1-HIGH-1: Combining skipOwn + onlyMy must throw Forbidden for non-super-admins.');
    }

    public function testQa221Medium2CreatedByWhereExcludesEmailNotesWhenContactOrLeadOrTargetRestricted(): void
    {
        // User has User:read=all, Contact/Lead/Account:read=all, Email.from:read=yes, BUT Target:read=own!
        foreach (['Contact', 'Target'] as $restrictedScope) {
            $helper = $this->createQueryHelper(
                isSuperAdmin: false,
                canReadAllUsers: true,
                canReadEmailFrom: true,
                canReadEmailAttachments: true,
                restrictedActorScope: $restrictedScope
            );

            $createdByParams = SearchParams::create()->withWhere(
                WhereItem::fromRaw([
                    'type' => 'equals',
                    'attribute' => 'createdById',
                    'value' => 'user-2',
                ])
            );

            $builder = SelectBuilder::create()->from(Note::ENTITY_TYPE);
            $helper->applyNoteListSecurityGuards($builder, $createdByParams);

            $serialized = (string) json_encode($builder->build()->getRaw()['whereClause'] ?? []);
            $this->assertStringContainsString(
                Note::TYPE_EMAIL_RECEIVED,
                $serialized,
                "MEDIUM-2/R1-MEDIUM-4: createdById where must exclude email notes when $restrictedScope read != all even if User read=all."
            );
            $this->assertStringContainsString(
                'relatedType',
                $serialized,
                'MEDIUM-2b: buildExcludeEmailNoteTypesWhere() must preserve lossless relatedType=Email exclusion without REPLACE().'
            );
        }
    }

    public function testQa221Medium3NoteAccessCheckerHydratesNonPartialMissingCreatedAtAndFailsClosed(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('isSuperAdmin')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('getPortalId')->willReturn('p-1');

        $noteDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'type' => ['type' => Entity::VARCHAR],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'relatedType' => ['type' => Entity::VARCHAR],
                'relatedId' => ['type' => Entity::FOREIGN_ID],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'isInternal' => ['type' => Entity::BOOL],
                'targetType' => ['type' => Entity::VARCHAR],
                'isGlobal' => ['type' => Entity::BOOL],
                'data' => ['type' => Entity::JSON_OBJECT],
                'createdAt' => ['type' => Entity::DATETIME],
            ],
            'relations' => [],
        ];

        // Non-partially-loaded persisted Note whose createdAt was cleared (e.g. Note.createdAt read=no)
        $makeClearedNote = static function (string $id, string $createdById) use ($noteDefs): Note {
            $note = new Note(Note::ENTITY_TYPE, $noteDefs);
            $note->set([
                'id' => $id,
                'type' => Note::TYPE_POST,
                'parentType' => null,
                'parentId' => null,
                'relatedType' => null,
                'relatedId' => null,
                'createdById' => $createdById,
                'isInternal' => false,
                'targetType' => Note::TARGET_SELF,
                'isGlobal' => false,
                'data' => (object) [],
            ]);
            $note->setAsNotNew();
            $note->clear('createdAt');
            return $note;
        };

        $makeDbOldNote = static function (string $id, string $createdById, ?string $createdAt) use ($noteDefs): Note {
            $note = new Note(Note::ENTITY_TYPE, $noteDefs);
            $note->set([
                'id' => $id,
                'type' => Note::TYPE_POST,
                'parentType' => null,
                'parentId' => null,
                'relatedType' => null,
                'relatedId' => null,
                'createdById' => $createdById,
                'isInternal' => false,
                'targetType' => Note::TARGET_SELF,
                'isGlobal' => false,
                'data' => (object) [],
                'createdAt' => $createdAt,
            ]);
            $note->setAsNotNew();
            return $note;
        };

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $k, mixed $d = null): mixed => match ($k) {
                'noteEditThresholdPeriod' => '5 minutes',
                'noteDeleteThresholdPeriod' => '1 month',
                default => $d,
            }
        );

        foreach (['internal', 'portal'] as $mode) {
            $actor = $mode === 'portal' ? $portalUser : $user;
            $em = $this->createMock(EntityManager::class);
            $em->method('getEntityById')->willReturnCallback(
                static fn (string $type, string $id): ?Entity => match ($id) {
                    'note-expired' => $makeDbOldNote('note-expired', $actor->getId(), '2020-01-01 00:00:00'),
                    'note-null-ts' => $makeDbOldNote('note-null-ts', $actor->getId(), null),
                    default => null,
                }
            );

            if ($mode === 'portal') {
                $defChecker = $this->createMock(PortalDefaultAccessChecker::class);
                $defChecker->method('checkEntityEdit')->willReturn(true);
                $defChecker->method('checkEntityDelete')->willReturn(true);
                $aclMgr = $this->createMock(PortalAclManager::class);
                $aclMgr->method('checkOwnershipOwn')->willReturn(true);
                $checker = new PortalNoteAccessChecker($defChecker, $aclMgr, $em, $config);
            } else {
                $defChecker = $this->createMock(DefaultAccessChecker::class);
                $defChecker->method('checkEntityEdit')->willReturn(true);
                $defChecker->method('checkEntityDelete')->willReturn(true);
                $aclMgr = $this->createMock(AclManager::class);
                $aclMgr->method('checkOwnershipOwn')->willReturn(true);
                $checker = new InternalNoteAccessChecker($defChecker, $aclMgr, $em, $config);
            }

            $clearedExpired = $makeClearedNote('note-expired', $actor->getId());
            $this->assertFalse($clearedExpired->isPartiallyLoaded(), 'Precondition: entity is NOT partially loaded.');
            $this->assertFalse(
                $checker->checkEntityEdit($actor, $clearedExpired, ScopeData::fromRaw(true)),
                "MEDIUM-3a ($mode): Non-partial persisted Note missing createdAt must reload from DB and deny expired edit."
            );
            $this->assertFalse(
                $checker->checkEntityDelete($actor, $clearedExpired, ScopeData::fromRaw(true)),
                "MEDIUM-3b ($mode): Non-partial persisted Note missing createdAt must reload from DB and deny expired delete."
            );

            $clearedNullTs = $makeClearedNote('note-null-ts', $actor->getId());
            $this->assertFalse(
                $checker->checkEntityEdit($actor, $clearedNullTs, ScopeData::fromRaw(true)),
                "MEDIUM-3c ($mode): Persisted Note whose reloaded createdAt is still empty must fail closed on edit."
            );
            $this->assertFalse(
                $checker->checkEntityDelete($actor, $clearedNullTs, ScopeData::fromRaw(true)),
                "MEDIUM-3d ($mode): Persisted Note whose reloaded createdAt is still empty must fail closed on delete."
            );
        }

        // R1-MEDIUM-5: Non-partial persisted Note with cleared isInternal must reload from DB and deny Portal read!
        $dbInternalNote = new Note(Note::ENTITY_TYPE, $noteDefs);
        $dbInternalNote->set([
            'id' => 'note-internal-db',
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentId' => 'case-1',
            'relatedType' => null,
            'relatedId' => null,
            'createdById' => $portalUser->getId(),
            'isInternal' => true,
            'targetType' => null,
            'isGlobal' => false,
            'data' => (object) [],
            'createdAt' => '2026-01-01 00:00:00',
        ]);
        $dbInternalNote->setAsNotNew();

        $clearedInternalNote = clone $dbInternalNote;
        $clearedInternalNote->clear('isInternal');
        $this->assertFalse($clearedInternalNote->isPartiallyLoaded());

        $emPortalInternal = $this->createMock(EntityManager::class);
        $emPortalInternal->method('getEntityById')->with(Note::ENTITY_TYPE, 'note-internal-db')->willReturn($dbInternalNote);
        $portalDef = $this->createMock(PortalDefaultAccessChecker::class);
        $portalDef->method('checkEntityRead')->willReturn(true);
        $portalAclMgr = $this->createMock(PortalAclManager::class);
        $portalAclMgr->method('checkEntityRead')->willReturn(true);
        $portalChecker = new PortalNoteAccessChecker($portalDef, $portalAclMgr, $emPortalInternal, $config);

        $this->assertFalse(
            $portalChecker->checkEntityRead($portalUser, $clearedInternalNote, ScopeData::fromRaw(true)),
            'R1-MEDIUM-5: Non-partial persisted Note with cleared isInternal must reload from DB and deny Portal read.'
        );
    }

    public function testAuditMedium9AndMedium10NoteServiceBindsAclManagerAndExportCollectionUsesTryCheck(): void
    {
        // MEDIUM #10a: Export\Collection falls back safely on NotImplemented (action-level & boolean scopes, fail-closed)!
        $entityActionAllow = $this->createMock(Entity::class);
        $entityActionAllow->method('getEntityType')->willReturn('ActionAllowScope');
        $entityActionAllow->method('getAttributeList')->willReturn([]);

        $entityActionDeny = $this->createMock(Entity::class);
        $entityActionDeny->method('getEntityType')->willReturn('ActionDenyScope');
        $entityActionDeny->method('getAttributeList')->willReturn([]);

        $entityBoolAllow = $this->createMock(Entity::class);
        $entityBoolAllow->method('getEntityType')->willReturn('BooleanAllowScope');
        $entityBoolAllow->method('getAttributeList')->willReturn([]);

        $entityBoolDeny = $this->createMock(Entity::class);
        $entityBoolDeny->method('getEntityType')->willReturn('BooleanDenyScope');
        $entityBoolDeny->method('getAttributeList')->willReturn([]);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->willThrowException(new NotImplemented('No AccessEntityReadChecker'));
        $acl->method('checkScope')->willReturnCallback(
            static fn (string $scope, ?string $action = null): bool => match ($scope) {
                'ActionAllowScope' => true,
                'ActionDenyScope' => false,
                default => throw new NotImplemented('No AccessReadChecker'),
            }
        );
        $acl->method('tryCheck')->willReturnCallback(
            static fn ($subject, ?string $action = null): bool => match ($subject) {
                'BooleanAllowScope' => true,
                'BooleanDenyScope' => false,
                'ActionDenyScope' => true, // must NOT be consulted when checkScope(ACTION_READ) returned false!
                default => false,
            }
        );

        $exportCol = new ExportCollection(
            collection: new EntityCollection([$entityActionAllow, $entityActionDeny, $entityBoolAllow, $entityBoolDeny]),
            listLoadProcessor: $this->createMock(ListLoadProcessor::class),
            loaderParams: new FieldLoaderParams(),
            additionalFieldsLoader: null,
            recordService: $this->createMock(RecordService::class),
            processorParams: new ExportProcessorParams('export.csv', [], null),
            applyAccessControl: true,
            acl: $acl
        );

        try {
            $yielded = iterator_to_array($exportCol, false);
        } catch (NotImplemented $e) {
            $this->fail('MEDIUM #10: Export\\Collection must handle NotImplemented gracefully: ' . $e->getMessage());
        }
        $this->assertSame(
            [$entityActionAllow, $entityBoolAllow],
            $yielded,
            'MEDIUM #10: Export\\Collection must yield allowed action/boolean scopes and skip denied ones without NotImplemented.'
        );

        // MEDIUM #10b: Export::getCollection() must omit ->sth() on unbuffered MySQL PDO to prevent Error 2014,
        //              while preserving ->sth() on buffered MySQL connections!
        foreach ([false => 0, true => 1] as $isBuffered => $expectedSthCalls) {
            $sthCalls = 0;
            $rdbSb = $this->createMock(RDBSelectBuilder::class);
            $rdbSb->method('sth')->willReturnCallback(
                static function () use (&$sthCalls, $rdbSb): RDBSelectBuilder {
                    $sthCalls++;
                    return $rdbSb;
                }
            );
            $rdbSb->method('find')->willReturn(new EntityCollection([]));

            $repo = $this->createMock(RDBRepository::class);
            $repo->method('clone')->willReturn($rdbSb);

            $pdo = $this->createMock(PDO::class);
            $pdo->method('getAttribute')->willReturnCallback(
                static fn (int $attr): mixed => match ($attr) {
                    PDO::ATTR_DRIVER_NAME => 'mysql',
                    PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => $isBuffered,
                    default => null,
                }
            );

            $exportEm = $this->createMock(EntityManager::class);
            $exportEm->method('getRDBRepository')->willReturn($repo);
            $exportEm->method('getPDO')->willReturn($pdo);

            $expCoreSb = $this->createMock(CoreSelectBuilder::class);
            $expCoreSb->method('forUser')->willReturnSelf();
            $expCoreSb->method('from')->willReturnSelf();
            $expCoreSb->method('withAdditionalApplierClassNameList')->willReturnSelf();
            $expCoreSb->method('withSearchParams')->willReturnSelf();
            $expCoreSb->method('withStrictAccessControl')->willReturnSelf();
            $expCoreSb->method('build')->willReturn(SelectBuilder::create()->from(Note::ENTITY_TYPE)->build());

            $expSbf = $this->createMock(SelectBuilderFactory::class);
            $expSbf->method('create')->willReturn($expCoreSb);

            $expApplier = $this->createMock(ApplierClassNameListProvider::class);
            $expApplier->method('get')->willReturn([]);

            $export = new Export(
                $this->createMock(ProcessorFactory::class),
                $this->createMock(ProcessorParamsHandlerFactory::class),
                $this->createMock(AdditionalFieldsLoaderFactory::class),
                $expSbf,
                $this->createMock(RecordServiceFactory::class),
                $this->createMock(Acl::class),
                $exportEm,
                $this->createMock(Metadata::class),
                $this->createMock(FileStorageManager::class),
                $this->createMock(ListLoadProcessor::class),
                $this->createMock(FieldUtil::class),
                $this->createMock(User::class),
                $expApplier
            );

            $getCollection = new ReflectionMethod(Export::class, 'getCollection');
            $getCollection->invoke($export, ExportParams::create(Note::ENTITY_TYPE));

            $this->assertSame(
                $expectedSthCalls,
                $sthCalls,
                'MEDIUM #10b: Export::getCollection() must omit sth() when MYSQL_ATTR_USE_BUFFERED_QUERY is false and keep sth() when true.'
            );
        }

        // MEDIUM #9: Services\Note::findWithPerEntityAcl() for Portal user must bind PortalAclManager into BindingContainer!
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('isSuperAdmin')->willReturn(false);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);

        $portalAcl = $this->createMock(PortalAcl::class);
        $portalAclManager = $this->createMock(PortalAclManager::class);

        $aclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $aclManagerProvider->method('get')->with($portalUser)->willReturn($portalAclManager);

        $capturedBindings = [];

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturnSelf();
        $coreSb->method('withStrictAccessControl')->willReturnSelf();
        $coreSb->method('withSearchParams')->willReturnSelf();
        $coreSb->method('withAdditionalApplierClassNameList')->willReturnSelf();
        $coreSb->method('buildQueryBuilder')->willReturn(SelectBuilder::create()->from(Note::ENTITY_TYPE));

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $qh = $this->createMock(QueryHelper::class);
        $applierProvider = $this->createMock(ApplierClassNameListProvider::class);
        $applierProvider->method('get')->willReturn([]);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')->willReturnCallback(
            static fn (string $class): object => match ($class) {
                UserAclManagerProvider::class => $aclManagerProvider,
                ApplierClassNameListProvider::class => $applierProvider,
                default => throw new \RuntimeException("Unexpected create($class)"),
            }
        );
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            function (string $class, BindingContainer $binding) use (&$capturedBindings, $sbf, $qh): object {
                $capturedBindings[$class] = $binding;
                return match ($class) {
                    SelectBuilderFactory::class => $sbf,
                    QueryHelper::class => $qh,
                    ListLoadProcessor::class => $this->createMock(ListLoadProcessor::class),
                    OutputFilterProvider::class => $this->createMock(OutputFilterProvider::class),
                    default => throw new \RuntimeException("Unexpected createWithBinding($class)"),
                };
            }
        );

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('getLevel')->willReturn(1);

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($txManager);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(null);

        $ref = new ReflectionClass(NoteService::class);
        /** @var NoteService $noteService */
        $noteService = $ref->newInstanceWithoutConstructor();
        foreach ([
            'entityType' => Note::ENTITY_TYPE,
            'injectableFactory' => $injectableFactory,
            'entityManager' => $em,
            'metadata' => $metadata,
        ] as $prop => $val) {
            $p = $ref->getProperty($prop);
            $p->setValue($noteService, $val);
        }

        $method = new ReflectionMethod(NoteService::class, 'findWithPerEntityAcl');
        $method->invoke(
            $noteService,
            SearchParams::create(),
            true,
            $portalUser,
            $portalAcl,
            static fn (): EntityCollection => new EntityCollection([]),
            false
        );

        $this->assertArrayHasKey(SelectBuilderFactory::class, $capturedBindings);
        /** @var BindingContainer $sbBinding */
        $sbBinding = $capturedBindings[SelectBuilderFactory::class];
        $this->assertTrue(
            $sbBinding->hasByInterface(AclManager::class),
            'MEDIUM #9: Services\\Note must bind AclManager into SelectBuilderFactory/QueryHelper binding.'
        );
        $this->assertSame(
            $portalAclManager,
            $sbBinding->getByInterface(AclManager::class)->getValue(),
            'MEDIUM #9: Bound AclManager for Portal user must be PortalAclManager.'
        );
    }

    public function testAuditFinding1AttachmentAccessCheckerClosesCrossRoleMixedHostAndEmailNoteSpoofedFields(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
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

        $metadataMap = [
            'MixedHost' => [
                'publicBody' => ['type' => 'wysiwyg'],
                'secretFile' => ['type' => 'file'],
            ],
            'KnowledgeBaseArticle' => [
                'body' => ['type' => 'wysiwyg'],
                'attachments' => ['type' => 'attachmentMultiple'],
            ],
            'Case' => [
                'name' => ['type' => 'varchar'],
                'publicFile' => ['type' => 'file'],
                'attachments' => ['type' => 'attachmentMultiple'],
            ],
            'KbaEditCase' => [
                'body' => ['type' => 'wysiwyg'],
                'attachments' => ['type' => 'attachmentMultiple'],
            ],
            Email::ENTITY_TYPE => [
                'body' => ['type' => 'wysiwyg'],
                'attachments' => ['type' => 'attachmentMultiple'],
                'publicCustomFile' => ['type' => 'file'],
            ],
            Note::ENTITY_TYPE => [
                'attachments' => ['type' => 'attachmentMultiple'],
                'secretAttachments' => ['type' => 'attachmentMultiple'],
            ],
            'Account' => [
                'name' => ['type' => 'varchar'],
            ],
        ];

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function ($path) use ($metadataMap): mixed {
                if (is_array($path) && ($path[0] ?? null) === 'entityDefs' && ($path[2] ?? null) === 'fields') {
                    return $metadataMap[$path[1] ?? ''] ?? null;
                }
                return null;
            }
        );

        // Path A: MixedHost has publicBody (wysiwyg, allowed) + secretFile (file, forbidden) pointing to att-cross-1,
        //         while att-cross-1 has role=Inline Attachment and field=publicBody -> MUST DENY read & edit!
        $mixedHost = new \Espo\Core\ORM\Entity('MixedHost', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'publicBody' => ['type' => Entity::TEXT],
                'secretFileId' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [],
        ]);
        $mixedHost->set(['id' => 'mh-1', 'publicBody' => '<p>clean</p>', 'secretFileId' => 'att-cross-1']);
        $mixedHost->setAsNotNew();

        // Path B: KnowledgeBaseArticle has body (wysiwyg, forbidden) referencing ATT-CROSS-2 (mixed-case MariaDB utf8mb4_unicode_ci!)
        //         + attachments (allowed), while att-cross-2 has role=Attachment -> MUST DENY read & edit!
        $kba = new \Espo\Core\ORM\Entity('KnowledgeBaseArticle', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'body' => ['type' => Entity::TEXT],
            ],
            'relations' => [],
        ]);
        $kba->set(['id' => 'kba-1', 'body' => '<img src="?entryPoint=attachment&amp;id=ATT-CROSS-2">']);
        $kba->setAsNotNew();

        // Path D (QA #223 HIGH-2): Pure attachmentMultiple host (Case) with role=Inline Attachment and field=null/spoofed 'name'
        //         when Case.attachments is forbidden -> MUST NOT fail open on read or edit!
        $caseHost = new \Espo\Core\ORM\Entity('Case', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'publicFileId' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [],
        ]);
        $caseHost->set(['id' => 'case-1', 'name' => 'Secret Case', 'publicFileId' => 'other-file-att']);
        $caseHost->setAsNotNew();

        // Path E (R1-HIGH-3): KbaEditCase has body (wysiwyg, ALLOWED) referencing att-kba-shared +
        //         attachments (attachmentMultiple, FORBIDDEN for edit); att-kba-shared has field=null -> EDIT MUST DENY!
        $kbaEdit = new \Espo\Core\ORM\Entity('KbaEditCase', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'body' => ['type' => Entity::TEXT],
            ],
            'relations' => [],
        ]);
        $kbaEdit->set(['id' => 'kba-e-1', 'body' => '<img src="?entryPoint=attachment&id=att-kba-shared">']);
        $kbaEdit->setAsNotNew();

        // Path C: Email has custom file field publicCustomFile (allowed, NOT pointing to att-email-1) + attachments (forbidden),
        //         while att-email-1 spoofs field='publicCustomFile' -> MUST DENY read & edit!
        //         Also tests R2-HIGH-1a (Email inline role with clean body) and R2-HIGH-1b (Email inline shared in body + field=null).
        $email = new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'body' => ['type' => Entity::TEXT],
                'publicCustomFileId' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [],
        ]);
        $email->set([
            'id' => 'em-1',
            'body' => '<p><img src="?entryPoint=attachment&id=att-email-inline-shared"><img src="?entryPoint=attachment&id=att-email-inline-ok"></p>',
            'publicCustomFileId' => 'other-att',
        ]);
        $email->setAsNotNew();

        // Path F (R2-MEDIUM-2): Note has a readable parent Account:acc-1, stock attachments (allowed) +
        //         custom secretAttachments (attachmentMultiple, forbidden); att-note-null (field=null) MUST DENY
        //         read & edit while positive control att-note-public-stock (field='attachments') MUST ALLOW read & edit!
        $readableAccount = new \Espo\Core\ORM\Entity('Account', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [],
        ]);
        $readableAccount->set(['id' => 'acc-1', 'name' => 'Readable Account']);
        $readableAccount->setAsNotNew();

        $noteCustomAtt = new Note(Note::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'type' => ['type' => Entity::VARCHAR],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'relatedType' => ['type' => Entity::VARCHAR],
                'relatedId' => ['type' => Entity::FOREIGN_ID],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'isInternal' => ['type' => Entity::BOOL],
                'targetType' => ['type' => Entity::VARCHAR],
                'isGlobal' => ['type' => Entity::BOOL],
                'data' => ['type' => Entity::JSON_OBJECT],
            ],
            'relations' => [],
        ]);
        $noteCustomAtt->set([
            'id' => 'note-custom-att',
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => null,
            'relatedId' => null,
            'createdById' => 'u-other',
            'isInternal' => false,
            'targetType' => null,
            'isGlobal' => false,
            'data' => (object) [],
        ]);
        $noteCustomAtt->setAsNotNew();

        $makeAtt = static function (string $id, array $vals): Attachment {
            $defs = [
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
            $att = new class (Attachment::ENTITY_TYPE, $defs) extends Attachment {
                public function getParent(): ?\Espo\Core\Field\LinkParent { return null; }
                public function getRelated(): ?\Espo\Core\Field\LinkParent { return null; }
            };
            $att->set([
                'id' => $id,
                'createdById' => 'u-other',
                'parentType' => null,
                'parentId' => null,
                'relatedType' => null,
                'relatedId' => null,
                'field' => null,
                'role' => null,
            ]);
            $att->set($vals);
            $att->setAsNotNew();
            return $att;
        };

        $attCrossA = $makeAtt('att-cross-1', [
            'relatedType' => 'MixedHost',
            'relatedId' => 'mh-1',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'field' => 'publicBody',
        ]);
        $attCrossB = $makeAtt('att-cross-2', [
            'relatedType' => 'KnowledgeBaseArticle',
            'relatedId' => 'kba-1',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => 'attachments',
        ]);
        $attEmailSpoof = $makeAtt('att-email-1', [
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => 'em-1',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => 'publicCustomFile',
        ]);
        $attEmailInlineDisproven = $makeAtt('att-email-inline-fake', [
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => 'em-1',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'field' => null,
        ]);
        $attEmailInlineSharedNull = $makeAtt('att-email-inline-shared', [
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => 'em-1',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'field' => null,
        ]);
        $attEmailInlineLegit = $makeAtt('att-email-inline-ok', [
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => 'em-1',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'field' => 'body',
        ]);
        $attNoteNullCustomAtt = $makeAtt('att-note-null', [
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => 'note-custom-att',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => null,
        ]);
        $attNotePublicStockAtt = $makeAtt('att-note-public-stock', [
            'parentType' => Note::ENTITY_TYPE,
            'parentId' => 'note-custom-att',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => Note::FIELD_ATTACHMENTS,
        ]);
        $attCaseInlineNull = $makeAtt('att-case-inline', [
            'parentType' => 'Case',
            'parentId' => 'case-1',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'field' => null,
        ]);
        $attCaseInlineSpoof = $makeAtt('att-case-spoof', [
            'parentType' => 'Case',
            'parentId' => 'case-1',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'field' => 'name',
        ]);
        $attCaseSpoofFile = $makeAtt('att-case-spoof-file', [
            'parentType' => 'Case',
            'parentId' => 'case-1',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => 'publicFile',
        ]);
        $attKbaEditNullField = $makeAtt('att-kba-shared', [
            'parentType' => 'KbaEditCase',
            'parentId' => 'kba-e-1',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => null,
        ]);
        $attPublicOk = $makeAtt('att-public-ok', [
            'relatedType' => 'MixedHost',
            'relatedId' => 'mh-1',
            'role' => Attachment::ROLE_INLINE_ATTACHMENT,
            'field' => 'publicBody',
        ]);

        $owners = [
            'MixedHost:mh-1' => $mixedHost,
            'KnowledgeBaseArticle:kba-1' => $kba,
            'Case:case-1' => $caseHost,
            'KbaEditCase:kba-e-1' => $kbaEdit,
            'Account:acc-1' => $readableAccount,
            Email::ENTITY_TYPE . ':em-1' => $email,
            Note::ENTITY_TYPE . ':note-custom-att' => $noteCustomAtt,
        ];
        $forbiddenByScope = [
            'MixedHost' => ['secretFile'],
            'KnowledgeBaseArticle' => ['body'],
            'Case' => ['attachments'],
            'KbaEditCase' => ['attachments'],
            Email::ENTITY_TYPE => ['attachments'],
            Note::ENTITY_TYPE => ['secretAttachments'],
        ];

        foreach (['internal', 'portal'] as $mode) {
            $actor = $mode === 'portal' ? $portalUser : $user;
            $aclMgrClass = $mode === 'portal' ? PortalAclManager::class : AclManager::class;
            $aclMgr = $this->createMock($aclMgrClass);
            $aclMgr->method('tryCheck')->willReturn(true);
            $aclMgr->method('check')->willReturn(true);
            $aclMgr->method('getScopeForbiddenFieldList')->willReturnCallback(
                static fn (User $u, string $s): array => $forbiddenByScope[$s] ?? []
            );
            $aclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
            $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
            $aclMgr->method('checkField')->willReturnCallback(
                static fn (User $u, string $s, string $f): bool => !in_array($f, $forbiddenByScope[$s] ?? [], true)
            );

            $entityDefs = $this->createMock(EntityDefs::class);
            $entityDefs->method('getParam')->willReturn(null);
            $entityDefs->method('getFieldList')->willReturn([]);
            $defs = $this->createMock(Defs::class);
            $defs->method('hasEntity')->willReturn(true);
            $defs->method('getEntity')->willReturn($entityDefs);

            $em = $this->createMock(EntityManager::class);
            $em->method('getDefs')->willReturn($defs);
            $em->method('hasRepository')->willReturn(true);
            $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
            $em->method('getEntityById')->willReturnCallback(
                static fn (string $t, string $id): ?Entity => $owners["$t:$id"] ?? null
            );

            if ($mode === 'portal') {
                /** @var PortalAclManager $aclMgr */
                $defChecker = $this->createMock(PortalDefaultAccessChecker::class);
                $defChecker->method('checkEntityEdit')->willReturn(true);
                $defChecker->method('checkEntityDelete')->willReturn(true);
                $checker = new PortalAttachmentAccessChecker(
                    $defChecker,
                    $aclMgr,
                    $em,
                    $this->createMock(StreamService::class)
                );
            } else {
                $defChecker = $this->createMock(DefaultAccessChecker::class);
                $defChecker->method('checkEntityEdit')->willReturn(true);
                $defChecker->method('checkEntityDelete')->willReturn(true);
                $checker = new InternalAttachmentAccessChecker(
                    $defChecker,
                    $aclMgr,
                    $em,
                    $this->createMock(StreamService::class)
                );
            }
            $checker->setMetadata($metadata);

            $this->assertFalse(
                $checker->checkEntityRead($actor, $attCrossA, ScopeData::fromRaw(true)),
                "FINDING-1A ($mode): Cross-role Inline Attachment matching forbidden secretFile must be denied."
            );
            $this->assertFalse(
                $checker->checkEntityEdit($actor, $attCrossA, ScopeData::fromRaw(true)),
                "FINDING-1A ($mode): Cross-role Inline Attachment edit matching forbidden secretFile must be denied."
            );
            $this->assertFalse(
                $checker->checkEntityRead($actor, $attCrossB, ScopeData::fromRaw(true)),
                "FINDING-1B ($mode): Cross-role Attachment embedded in forbidden KBA.body (mixed-case ID) must be denied."
            );
            $this->assertFalse(
                $checker->checkEntityEdit($actor, $attCrossB, ScopeData::fromRaw(true)),
                "FINDING-1B ($mode): Cross-role Attachment edit embedded in forbidden KBA.body must be denied."
            );
            $this->assertFalse(
                $checker->checkEntityRead($actor, $attEmailSpoof, ScopeData::fromRaw(true)),
                "FINDING-1C ($mode): Unverified Email custom file targetField must not bypass Email.attachments=no."
            );
            $this->assertFalse(
                $checker->checkEntityRead($actor, $attEmailInlineDisproven, ScopeData::fromRaw(true)),
                "R2-HIGH-1a ($mode): Stock Email inline attachment not in Email.body must not bypass Email.attachments=no on read."
            );
            $this->assertFalse(
                $checker->checkEntityEdit($actor, $attEmailInlineDisproven, ScopeData::fromRaw(true)),
                "R2-HIGH-1a ($mode): Stock Email inline attachment not in Email.body must not bypass Email.attachments=no on edit."
            );
            $this->assertTrue(
                $checker->checkEntityRead($actor, $attEmailInlineSharedNull, ScopeData::fromRaw(true)),
                "R2-HIGH-1b ($mode): Email inline attachment present in allowed Email.body remains readable."
            );
            $this->assertFalse(
                $checker->checkEntityEdit($actor, $attEmailInlineSharedNull, ScopeData::fromRaw(true)),
                "R2-HIGH-1b ($mode): Email inline attachment with field=null must deny edit when Email.attachments=no."
            );
            $this->assertTrue(
                $checker->checkEntityEdit($actor, $attEmailInlineLegit, ScopeData::fromRaw(true)),
                "R2-HIGH-1c ($mode): Legitimate Email inline attachment in allowed body with field='body' remains editable."
            );
            $this->assertTrue(
                $checker->checkEntityRead($actor, $attNotePublicStockAtt, ScopeData::fromRaw(true)),
                "R2-MEDIUM-2 positive ($mode): Note attachment with explicit allowed field='attachments' must remain readable."
            );
            $this->assertTrue(
                $checker->checkEntityEdit($actor, $attNotePublicStockAtt, ScopeData::fromRaw(true)),
                "R2-MEDIUM-2 positive ($mode): Note attachment with explicit allowed field='attachments' must remain editable."
            );
            $this->assertFalse(
                $checker->checkEntityRead($actor, $attNoteNullCustomAtt, ScopeData::fromRaw(true)),
                "R2-MEDIUM-2 ($mode): Note field=null attachment must check custom attachmentMultiple secretAttachments on read."
            );
            $this->assertFalse(
                $checker->checkEntityEdit($actor, $attNoteNullCustomAtt, ScopeData::fromRaw(true)),
                "R2-MEDIUM-2 ($mode): Note field=null attachment must check custom attachmentMultiple secretAttachments on edit."
            );
            $this->assertFalse(
                $checker->checkEntityRead($actor, $attCaseInlineNull, ScopeData::fromRaw(true)),
                "QA #223 HIGH-2 ($mode): Pure attachmentMultiple Case with Inline Attachment (field=null) must not fail open."
            );
            $this->assertFalse(
                $checker->checkEntityEdit($actor, $attCaseInlineNull, ScopeData::fromRaw(true)),
                "QA #223 HIGH-2 ($mode): Pure attachmentMultiple Case with Inline Attachment edit must not fail open."
            );
            $this->assertFalse(
                $checker->checkEntityRead($actor, $attCaseInlineSpoof, ScopeData::fromRaw(true)),
                "QA #223 HIGH-2 ($mode): Pure attachmentMultiple Case with Inline Attachment spoofed field='name' must not fail open."
            );
            $this->assertFalse(
                $checker->checkEntityRead($actor, $attCaseSpoofFile, ScopeData::fromRaw(true)),
                "R1-HIGH-2 ($mode): Disproven non-Note/Email file targetField='publicFile' must not bypass Case.attachments=no."
            );
            $this->assertFalse(
                $checker->checkEntityEdit($actor, $attKbaEditNullField, ScopeData::fromRaw(true)),
                "R1-HIGH-3 ($mode): field=null Attachment matched in allowed wysiwyg body must still deny edit when KbaEditCase.attachments is forbidden."
            );
            $this->assertTrue(
                $checker->checkEntityEdit($actor, $attPublicOk, ScopeData::fromRaw(true)),
                "QA #223 MEDIUM-1 ($mode): Positive edit control on MixedHost allowed publicBody must return true."
            );
        }

        // Path G (R2-MEDIUM-2 Email half): Email has stock attachments (allowed) + custom secretEmailAttachments (forbidden);
        //         att-em-null-custom (field=null) MUST DENY read & edit while att-em-stock-ok (field='attachments') MUST ALLOW read & edit!
        $emailCustomMeta = $this->createMock(Metadata::class);
        $emailCustomMeta->method('get')->willReturnCallback(
            static fn ($path): mixed => (is_array($path) && ($path[0] ?? null) === 'entityDefs' && ($path[1] ?? null) === Email::ENTITY_TYPE && ($path[2] ?? null) === 'fields')
                ? [
                    'body' => ['type' => 'wysiwyg'],
                    'attachments' => ['type' => 'attachmentMultiple'],
                    'secretEmailAttachments' => ['type' => 'attachmentMultiple'],
                ]
                : null
        );
        $attEmailNullCustom = $makeAtt('att-em-null-custom', [
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => 'em-1',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => null,
        ]);
        $attEmailStockOk = $makeAtt('att-em-stock-ok', [
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => 'em-1',
            'role' => Attachment::ROLE_ATTACHMENT,
            'field' => 'attachments',
        ]);

        foreach (['internal', 'portal'] as $mode) {
            $actor = $mode === 'portal' ? $portalUser : $user;
            $aclMgrClass = $mode === 'portal' ? PortalAclManager::class : AclManager::class;
            $aclMgr = $this->createMock($aclMgrClass);
            $aclMgr->method('tryCheck')->willReturn(true);
            $aclMgr->method('check')->willReturn(true);
            $aclMgr->method('getScopeForbiddenFieldList')->willReturnCallback(
                static fn (User $u, string $s): array => $s === Email::ENTITY_TYPE ? ['secretEmailAttachments'] : []
            );
            $aclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
            $aclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
            $aclMgr->method('checkField')->willReturnCallback(
                static fn (User $u, string $s, string $f): bool => !($s === Email::ENTITY_TYPE && $f === 'secretEmailAttachments')
            );

            $entityDefs = $this->createMock(EntityDefs::class);
            $entityDefs->method('getParam')->willReturn(null);
            $entityDefs->method('getFieldList')->willReturn([]);
            $defs = $this->createMock(Defs::class);
            $defs->method('hasEntity')->willReturn(true);
            $defs->method('getEntity')->willReturn($entityDefs);

            $em = $this->createMock(EntityManager::class);
            $em->method('getDefs')->willReturn($defs);
            $em->method('hasRepository')->willReturn(true);
            $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
            $em->method('getEntityById')->willReturnCallback(
                static fn (string $t, string $id): ?Entity => $t === Email::ENTITY_TYPE && $id === 'em-1' ? $email : null
            );

            if ($mode === 'portal') {
                /** @var PortalAclManager $aclMgr */
                $defChecker = $this->createMock(PortalDefaultAccessChecker::class);
                $defChecker->method('checkEntityEdit')->willReturn(true);
                $defChecker->method('checkEntityDelete')->willReturn(true);
                $checker = new PortalAttachmentAccessChecker($defChecker, $aclMgr, $em, $this->createMock(StreamService::class));
            } else {
                $defChecker = $this->createMock(DefaultAccessChecker::class);
                $defChecker->method('checkEntityEdit')->willReturn(true);
                $defChecker->method('checkEntityDelete')->willReturn(true);
                $checker = new InternalAttachmentAccessChecker($defChecker, $aclMgr, $em, $this->createMock(StreamService::class));
            }
            $checker->setMetadata($emailCustomMeta);

            $this->assertTrue(
                $checker->checkEntityRead($actor, $attEmailStockOk, ScopeData::fromRaw(true)),
                "R2-MEDIUM-2 Email positive ($mode): Email attachment with explicit allowed field='attachments' must remain readable."
            );
            $this->assertTrue(
                $checker->checkEntityEdit($actor, $attEmailStockOk, ScopeData::fromRaw(true)),
                "R2-MEDIUM-2 Email positive ($mode): Email attachment with explicit allowed field='attachments' must remain editable."
            );
            $this->assertFalse(
                $checker->checkEntityRead($actor, $attEmailNullCustom, ScopeData::fromRaw(true)),
                "R2-MEDIUM-2 Email ($mode): Email field=null attachment must check custom secretEmailAttachments on read."
            );
            $this->assertFalse(
                $checker->checkEntityEdit($actor, $attEmailNullCustom, ScopeData::fromRaw(true)),
                "R2-MEDIUM-2 Email ($mode): Email field=null attachment must check custom secretEmailAttachments on edit."
            );
        }
    }

    public function testAuditFinding2NotificationBooleanScopeSubQueryDoesNotForceDeletedOnNoDeletedAttributeEntity(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(null);

        $ref = new ReflectionClass(NotificationRecordService::class);
        /** @var NotificationRecordService $svc */
        $svc = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('metadata')->setValue($svc, $metadata);

        $method = new ReflectionMethod(NotificationRecordService::class, 'buildBooleanScopeReadableEntityIdSubQuery');
        /** @var \Espo\ORM\Query\Select $subQuery */
        $subQuery = $method->invoke($svc, 'AddressCountry', $user);

        $whereRaw = $subQuery->getRaw()['whereClause'] ?? [];
        $this->assertArrayNotHasKey(
            'deleted',
            $whereRaw,
            'FINDING-2: Boolean scope subquery must not hardcode deleted=false (crashes noDeletedAttribute scopes; BaseQueryComposer handles deleted automatically).'
        );

        // QA #223 MEDIUM-2a: Portal user with null aclManager must fail closed (id => null) when custom filter exists!
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);

        $customFilterMeta = $this->createMock(Metadata::class);
        $customFilterMeta->method('get')->willReturnCallback(
            static fn (mixed $k): mixed => $k === ['selectDefs', 'CustomBool', 'accessControlFilterClassNameMap', 'mandatory']
                ? 'Espo\\Custom\\MissingFilterClass'
                : null
        );

        $portalAcl = $this->createMock(PortalAcl::class);
        /** @var NotificationRecordService $svcPortalNull */
        $svcPortalNull = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('metadata')->setValue($svcPortalNull, $customFilterMeta);
        $ref->getProperty('injectableFactory')->setValue($svcPortalNull, $this->createMock(InjectableFactory::class));
        $ref->getProperty('acl')->setValue($svcPortalNull, $portalAcl);
        $ref->getProperty('aclManager')->setValue($svcPortalNull, null);

        /** @var \Espo\ORM\Query\Select $portalNullSubQuery */
        $portalNullSubQuery = $method->invoke($svcPortalNull, 'CustomBool', $portalUser);
        $this->assertSame(
            ['id' => null],
            $portalNullSubQuery->getRaw()['whereClause'] ?? [],
            'QA #223 MEDIUM-2a: Portal user with null aclManager must fail closed with id => null.'
        );

        // QA #223 MEDIUM-2b: Missing/broken custom filter class throwing RuntimeException must fail closed (id => null)!
        $brokenFactory = $this->createMock(InjectableFactory::class);
        $brokenFactory->method('createWithBinding')->willThrowException(new \RuntimeException('Missing filter class'));

        /** @var NotificationRecordService $svcBroken */
        $svcBroken = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('metadata')->setValue($svcBroken, $customFilterMeta);
        $ref->getProperty('injectableFactory')->setValue($svcBroken, $brokenFactory);
        $ref->getProperty('acl')->setValue($svcBroken, $this->createMock(Acl::class));
        $ref->getProperty('aclManager')->setValue($svcBroken, $this->createMock(AclManager::class));

        /** @var \Espo\ORM\Query\Select $brokenSubQuery */
        $brokenSubQuery = $method->invoke($svcBroken, 'CustomBool', $user);
        $this->assertSame(
            ['id' => null],
            $brokenSubQuery->getRaw()['whereClause'] ?? [],
            'QA #223 MEDIUM-2b: Broken custom filter class must fail closed with id => null instead of crashing notification stream.'
        );
    }

    public function testAuditFinding3NoteServiceKeysetCursorPreservesNullNumberRowsOnMariaDbAndPostgres(): void
    {
        $ref = new ReflectionClass(NoteService::class);
        $applyCursor = new ReflectionMethod(NoteService::class, 'applyKeysetCursorWhere');

        // 3a. MariaDB (mysql) DESC: NULLs sort LAST -> cursor with non-null number MUST include OR number IS NULL!
        $pdoMysql = $this->createMock(PDO::class);
        $pdoMysql->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn('mysql');
        $emMysql = $this->createMock(EntityManager::class);
        $emMysql->method('getPdo')->willReturn($pdoMysql);

        /** @var NoteService $svcMysql */
        $svcMysql = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('entityManager')->setValue($svcMysql, $emMysql);

        $qbMysql = SelectBuilder::create()->from(Note::ENTITY_TYPE);
        $applyCursor->invoke(
            $svcMysql,
            $qbMysql,
            ['mode' => 'number_id', 'numberDir' => 'DESC', 'idDir' => 'DESC'],
            100,
            'note-100'
        );

        $mysqlWhereJson = (string) json_encode($qbMysql->build()->getRaw()['whereClause'] ?? []);
        $this->assertStringContainsString(
            '"number":null',
            $mysqlWhereJson,
            'FINDING-3a: MariaDB DESC (number, id) keyset cursor must include number IS NULL so trailing NULL-number notes are not dropped by 3VL.'
        );

        // 3b. PostgreSQL (pgsql) ASC: NULLs sort LAST -> cursor with non-null number MUST include OR number IS NULL!
        $pdoPgsql = $this->createMock(PDO::class);
        $pdoPgsql->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn('pgsql');
        $emPgsql = $this->createMock(EntityManager::class);
        $emPgsql->method('getPdo')->willReturn($pdoPgsql);

        /** @var NoteService $svcPgsql */
        $svcPgsql = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('entityManager')->setValue($svcPgsql, $emPgsql);

        $qbPgsql = SelectBuilder::create()->from(Note::ENTITY_TYPE);
        $applyCursor->invoke(
            $svcPgsql,
            $qbPgsql,
            ['mode' => 'number_id', 'numberDir' => 'ASC', 'idDir' => 'ASC'],
            100,
            'note-100'
        );

        $pgsqlWhereJson = (string) json_encode($qbPgsql->build()->getRaw()['whereClause'] ?? []);
        $this->assertStringContainsString(
            '"number":null',
            $pgsqlWhereJson,
            'FINDING-3b: PostgreSQL ASC (number, id) keyset cursor must include number IS NULL so trailing NULL-number notes are not dropped by 3VL.'
        );

        // 3c. Cursor positioned ON a NULL-number row:
        // MariaDB DESC (NULLS LAST): only remaining NULL rows with id < cursorId.
        $qbMysqlNull = SelectBuilder::create()->from(Note::ENTITY_TYPE);
        $applyCursor->invoke(
            $svcMysql,
            $qbMysqlNull,
            ['mode' => 'number_id', 'numberDir' => 'DESC', 'idDir' => 'DESC'],
            null,
            'note-null-5'
        );
        $mysqlNullWhere = $qbMysqlNull->build()->getRaw()['whereClause'] ?? [];
        $this->assertSame(['number' => null, 'id<' => 'note-null-5'], $mysqlNullWhere);

        // MariaDB ASC (NULLS FIRST): remaining NULL rows with id > cursorId OR number IS NOT NULL.
        $qbMysqlAscNull = SelectBuilder::create()->from(Note::ENTITY_TYPE);
        $applyCursor->invoke(
            $svcMysql,
            $qbMysqlAscNull,
            ['mode' => 'number_id', 'numberDir' => 'ASC', 'idDir' => 'ASC'],
            null,
            'note-null-5'
        );
        $mysqlAscNullJson = (string) json_encode($qbMysqlAscNull->build()->getRaw()['whereClause'] ?? []);
        $this->assertStringContainsString('"number!=":null', $mysqlAscNullJson);
        $this->assertStringContainsString('"id>":"note-null-5"', $mysqlAscNullJson);
    }

    public function testQa221Low1OrderByPostPositiveControlAndMemoizationCacheKeys(): void
    {
        // Positive control: orderBy=post when Email.body IS readable must NOT exclude EmailSent/EmailReceived notes!
        $helper = $this->createQueryHelper(
            isSuperAdmin: false,
            canReadAllUsers: true,
            canReadEmailFrom: true,
            canReadEmailAttachments: true
        );

        $orderPostParams = SearchParams::create()->withOrderBy('post')->withOrder(SearchParams::ORDER_ASC);
        $builder = SelectBuilder::create()->from(Note::ENTITY_TYPE);
        $helper->applyNoteListSecurityGuards($builder, $orderPostParams);
        $serialized = (string) json_encode($builder->build()->getRaw()['whereClause'] ?? []);
        $this->assertStringNotContainsString(
            Note::TYPE_EMAIL_RECEIVED,
            $serialized,
            'LOW-1: Positive control orderBy=post when Email.body is readable must not exclude email notes.'
        );

        // Memoization cache key differentiation: isInternal, data.emailId, relatedId must NOT collide!
        $noteDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'type' => ['type' => Entity::VARCHAR],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'relatedType' => ['type' => Entity::VARCHAR],
                'relatedId' => ['type' => Entity::FOREIGN_ID],
                'createdById' => ['type' => Entity::FOREIGN_ID],
                'isInternal' => ['type' => Entity::BOOL],
                'data' => ['type' => Entity::JSON_OBJECT],
            ],
            'relations' => [],
        ];
        $makeNote = static function (string $id, bool $isInternal, ?string $emailId, ?string $relatedId) use ($noteDefs): Note {
            $n = new Note(Note::ENTITY_TYPE, $noteDefs);
            $n->set([
                'id' => $id,
                'type' => Note::TYPE_POST,
                'parentType' => 'Account',
                'parentId' => 'acc-1',
                'relatedType' => $relatedId !== null ? 'Case' : null,
                'relatedId' => $relatedId,
                'createdById' => 'u-1',
                'isInternal' => $isInternal,
                'data' => $emailId !== null ? (object) ['emailId' => $emailId] : (object) [],
            ]);
            return $n;
        };

        $nBase = $makeNote('n-1', false, null, null);
        $nBaseDup = $makeNote('n-2', false, null, null); // identical tuple -> cache HIT!
        $nInternal = $makeNote('n-3', true, null, null); // distinct isInternal
        $nEmail = $makeNote('n-4', false, 'email-1', null); // distinct data.emailId
        $nRelated = $makeNote('n-5', false, null, 'case-9'); // distinct relatedId

        $aclCalls = [];
        $acl = $this->createMock(Acl::class);
        $acl->method('checkEntityRead')->willReturnCallback(
            static function (Entity $e) use (&$aclCalls): bool {
                $aclCalls[] = $e->getId();
                return $e->getId() === 'n-1';
            }
        );

        $ref = new ReflectionClass(NoteService::class);
        /** @var NoteService $svc */
        $svc = $ref->newInstanceWithoutConstructor();
        $isReadable = new ReflectionMethod(NoteService::class, 'isNoteReadable');

        $cache = [];
        $this->assertTrue($isReadable->invokeArgs($svc, [$acl, $nBase, true, &$cache]));
        $this->assertTrue($isReadable->invokeArgs($svc, [$acl, $nBaseDup, true, &$cache])); // cached!
        $this->assertFalse($isReadable->invokeArgs($svc, [$acl, $nInternal, true, &$cache]));
        $this->assertFalse($isReadable->invokeArgs($svc, [$acl, $nEmail, true, &$cache]));
        $this->assertFalse($isReadable->invokeArgs($svc, [$acl, $nRelated, true, &$cache]));

        $this->assertSame(
            ['n-1', 'n-3', 'n-4', 'n-5'],
            $aclCalls,
            'LOW-1: Parented read memoization must share key for identical tuples and separate by isInternal/data.emailId/relatedId.'
        );

        // Custom AccessChecker disables memoization!
        $customMeta = $this->createMock(Metadata::class);
        $customMeta->method('get')->willReturn('Espo\\Custom\\Classes\\Acl\\Note\\CustomChecker');
        $ref->getProperty('metadata')->setValue($svc, $customMeta);
        $canMemoize = new ReflectionMethod(NoteService::class, 'canMemoizeParentedReadCheck');
        $regularUser = $this->createMock(User::class);
        $regularUser->method('isPortal')->willReturn(false);
        $this->assertFalse(
            $canMemoize->invoke($svc, $regularUser),
            'LOW-1: Custom Note AccessChecker must disable parented read memoization.'
        );
    }

    /**
     * @param string[] $forbiddenNoteFields
     * @param string[] $forbiddenAttachmentFields
     */
    private function createQueryHelper(
        bool $isSuperAdmin,
        bool $canReadAllUsers,
        bool $canReadEmailFrom,
        bool $canReadEmailAttachments,
        array $forbiddenNoteFields = [],
        array $forbiddenAttachmentFields = [],
        ?string $restrictedActorScope = null,
    ): QueryHelper {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isSuperAdmin')->willReturn($isSuperAdmin);
        $user->method('isEffectiveAdmin')->willReturn($isSuperAdmin);
        $user->method('isPortal')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn($isSuperAdmin);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturnCallback(
            static fn (string $scope, string $action): string => match (true) {
                $scope === User::ENTITY_TYPE => $canReadAllUsers ? Table::LEVEL_ALL : Table::LEVEL_OWN,
                $restrictedActorScope !== null && $scope === $restrictedActorScope => Table::LEVEL_OWN,
                $scope === Email::ENTITY_TYPE => Table::LEVEL_ALL,
                default => Table::LEVEL_ALL,
            }
        );
        $acl->method('checkField')->willReturnCallback(
            static fn (string $scope, string $field): bool => match ([$scope, $field]) {
                [Email::ENTITY_TYPE, 'from'] => $canReadEmailFrom,
                [Email::ENTITY_TYPE, 'attachments'] => $canReadEmailAttachments,
                default => !in_array($field, $scope === Note::ENTITY_TYPE ? $forbiddenNoteFields : $forbiddenAttachmentFields, true),
            }
        );
        $acl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $scope): array => match ($scope) {
                Note::ENTITY_TYPE => $forbiddenNoteFields,
                Attachment::ENTITY_TYPE => $forbiddenAttachmentFields,
                Email::ENTITY_TYPE => array_values(array_filter([
                    $canReadEmailFrom ? null : 'from',
                    $canReadEmailAttachments ? null : 'attachments',
                ])),
                default => [],
            }
        );
        $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (string $scope): array => match ($scope) {
                Note::ENTITY_TYPE => $forbiddenNoteFields,
                Attachment::ENTITY_TYPE => $forbiddenAttachmentFields,
                Email::ENTITY_TYPE => array_values(array_filter([
                    $canReadEmailFrom ? null : 'from',
                    $canReadEmailAttachments ? null : 'attachments',
                ])),
                default => [],
            }
        );
        $acl->method('getScopeForbiddenLinkList')->willReturnCallback(
            static fn (string $scope): array => match ($scope) {
                Note::ENTITY_TYPE => $forbiddenNoteFields,
                Attachment::ENTITY_TYPE => $forbiddenAttachmentFields,
                Email::ENTITY_TYPE => $canReadEmailAttachments ? [] : ['attachments'],
                default => [],
            }
        );

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturnSelf();
        $coreSb->method('withComplexExpressionsForbidden')->willReturnSelf();
        $coreSb->method('withWherePermissionCheck')->willReturnSelf();
        $coreSb->method('withSearchParams')->willReturnSelf();
        $coreSb->method('buildQueryBuilder')->willReturnCallback(
            static fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE)
        );

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($coreSb);

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $scope): array => match ($scope) {
                Note::ENTITY_TYPE => $forbiddenNoteFields,
                Attachment::ENTITY_TYPE => $forbiddenAttachmentFields,
                Email::ENTITY_TYPE => array_values(array_filter([
                    $canReadEmailFrom ? null : 'from',
                    $canReadEmailAttachments ? null : 'attachments',
                ])),
                default => [],
            }
        );
        $aclManager->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $scope): array => match ($scope) {
                Note::ENTITY_TYPE => $forbiddenNoteFields,
                Attachment::ENTITY_TYPE => $forbiddenAttachmentFields,
                Email::ENTITY_TYPE => array_values(array_filter([
                    $canReadEmailFrom ? null : 'from',
                    $canReadEmailAttachments ? null : 'attachments',
                ])),
                default => [],
            }
        );
        $aclManager->method('getScopeForbiddenLinkList')->willReturnCallback(
            static fn (User $u, string $scope): array => match ($scope) {
                Note::ENTITY_TYPE => $forbiddenNoteFields,
                Attachment::ENTITY_TYPE => $forbiddenAttachmentFields,
                Email::ENTITY_TYPE => $canReadEmailAttachments ? [] : ['attachments'],
                default => [],
            }
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(null);

        $helper = new QueryHelper(
            $em,
            $sbf,
            $aclManager,
            $this->createMock(StreamHelper::class),
            new Scanner($em)
        );
        $helper->setUser($user);
        $helper->setAcl($acl);
        $helper->setMetadata($metadata);

        return $helper;
    }
}
