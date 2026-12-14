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
use Espo\Classes\Acl\Attachment\AccessChecker as AttachmentAccessChecker;
use Espo\Classes\Acl\Note\AccessChecker as NoteAccessChecker;
use Espo\Classes\AclPortal\Attachment\AccessChecker as PortalAttachmentAccessChecker;
use Espo\Classes\Record\User\DeletedRestorer as UserDeletedRestorer;
use Espo\Core\Acl;
use Espo\Core\Acl\Cache\Clearer as AclCacheClearer;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\DataManager;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\HookManager;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Portal\Acl\DefaultAccessChecker as PortalDefaultAccessChecker;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\Entities\UserData;
use Espo\Hooks\User\ClearAclCache as UserClearAclCache;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Tools\Meeting\Service as MeetingService;
use Espo\Modules\Crm\Tools\Reminder\Sender\EmailReminder;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\TransactionManager;
use Espo\Tools\EmailNotification\AssignmentProcessor;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\GlobalRecordService;
use Espo\Tools\Stream\Service as StreamService;
use Espo\Tools\User\UserUtil;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Wave #210 TDD regressions closing QA [05:40] #208 Red-Team Audit (4H/4M part 1),
 * QA [05:25] #207 Red-Team Audit (M1, M2, EmailReminder siteUrl), and
 * Deep Strict Quality Auditor (25885419 #2, #3, #7):
 * 1. Acl{,Portal}\Attachment\AccessChecker: super-admin fast-path, regular-admin Note ACL & soft-deleted NoteUser,
 *    full all/portalAll/resolver/accessChecker parity, non-empty TARGET_PORTALS.
 * 2. Notification\RecordService: getPhpOnlyRestrictedScopes() includes LEVEL_ALL custom AccessChecker (excluding Email);
 *    prepareNoteGroupBuilder() enforces buildNoteParentAclGuard() for regular non-super admins;
 *    buildNoteParentAclGuard() requires NotePortal for TARGET_PORTALS.
 * 3. Stream\GlobalRecordService: canReadMissingRelatedScope() enforces super-admin, denies User, checks all/resolver/accessChecker.
 * 4. Acl\Note\AccessChecker: non-admin TARGET_PORTALS requires non-empty portals; missing/unhydrated createdById fails closed.
 * 5. EmailNotification\AssignmentProcessor & EmailReminder: check valid RDB + parent READ ACL before forbiddenAttrs continue;
 *    guard null siteUrl in EmailReminder.
 * 6. Hooks\User\ClearAclCache & Record\User\DeletedRestorer: stub User type=null clears both scopes & immutable post-commit type snapshot.
 * 7. Meeting\Service::getAttendees(): throws BadRequest (HTTP 400) instead of LogicException (HTTP 500) on disallowed entityType.
 */
class Wave210AuditFixesTest extends TestCase
{
    public function testAttachmentAndPortalAttachmentAccessCheckerEnforceSuperAdminAndFullFilterParity(): void
    {
        $regularAdmin = $this->createMock(User::class);
        $regularAdmin->method('getId')->willReturn('admin-reg');
        $regularAdmin->method('isSuperAdmin')->willReturn(false);
        $regularAdmin->method('isEffectiveAdmin')->willReturn(true);
        $regularAdmin->method('isPortal')->willReturn(false);

        $superAdmin = $this->createMock(User::class);
        $superAdmin->method('getId')->willReturn('admin-super');
        $superAdmin->method('isSuperAdmin')->willReturn(true);
        $superAdmin->method('isEffectiveAdmin')->willReturn(true);
        $superAdmin->method('isPortal')->willReturn(false);

        $normalUser = $this->createMock(User::class);
        $normalUser->method('getId')->willReturn('user-1');
        $normalUser->method('isSuperAdmin')->willReturn(false);
        $normalUser->method('isEffectiveAdmin')->willReturn(false);
        $normalUser->method('isPortal')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('portal-u-1');
        $portalUser->method('isSuperAdmin')->willReturn(false);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('getPortalId')->willReturn('portal-1');

        $saPrivateNote = $this->createMock(Note::class);
        $saPrivateNote->method('getId')->willReturn('note-sa-self');
        $saPrivateNote->method('getType')->willReturn(Note::TYPE_POST);
        $saPrivateNote->method('getData')->willReturn((object) []);
        $saPrivateNote->method('getTargetType')->willReturn(Note::TARGET_SELF);
        $saPrivateNote->method('getCreatedById')->willReturn('admin-super');

        $orphanPortalNote = $this->createMock(Note::class);
        $orphanPortalNote->method('getId')->willReturn('note-orphan-portal');
        $orphanPortalNote->method('getType')->willReturn(Note::TYPE_POST);
        $orphanPortalNote->method('getData')->willReturn((object) []);
        $orphanPortalNote->method('getTargetType')->willReturn(Note::TARGET_PORTALS);
        $orphanPortalNote->method('getCreatedById')->willReturn('other-user');
        $orphanPortalNote->method('getLinkMultipleIdList')->with('portals')->willReturn([]);

        $hardDelPortalAllNote = $this->createMock(Note::class);
        $hardDelPortalAllNote->method('getId')->willReturn('note-portal-all-del');
        $hardDelPortalAllNote->method('isInternal')->willReturn(false);
        $hardDelPortalAllNote->method('getType')->willReturn(Note::TYPE_POST);
        $hardDelPortalAllNote->method('getData')->willReturn((object) []);
        $hardDelPortalAllNote->method('getRelatedType')->willReturn('PortalAllScope');
        $hardDelPortalAllNote->method('getRelatedId')->willReturn('hard-deleted-1');
        $hardDelPortalAllNote->method('getCreatedById')->willReturn('portal-u-1');

        $emptySb = $this->createMock(RDBSelectBuilder::class);
        $emptySb->method('findOne')->willReturn(null);
        $rdbRepo = $this->createMock(RDBRepository::class);
        $rdbRepo->method('clone')->willReturn($emptySb);

        $entityDefs = EntityDefs::fromRaw(['attributes' => ['id' => ['type' => Entity::ID]]], Note::ENTITY_TYPE);
        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturn(true);
        $defs->method('getEntity')->willReturn($entityDefs);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [Note::ENTITY_TYPE, 'note-sa-self'] => $saPrivateNote,
                [Note::ENTITY_TYPE, 'note-orphan-portal'] => $orphanPortalNote,
                [Note::ENTITY_TYPE, 'note-portal-all-del'] => $hardDelPortalAllNote,
                [User::ENTITY_TYPE, 'admin-super'] => $superAdmin,
                default => null,
            }
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getPermissionLevel')->willReturn(Table::LEVEL_YES);
        $aclManager->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclManager->method('tryCheck')->willReturnCallback(
            static fn (User $u, Entity|string $target): bool => !($target === $superAdmin && !$u->isSuperAdmin())
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (array $path): mixed => match ($path) {
            ['selectDefs', 'PortalAllScope', 'accessControlFilterClassNameMap', 'portalAll'] => 'App\\PortalAllFilter',
            default => null,
        });

        $attChecker = new AttachmentAccessChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclManager,
            $em,
            $this->createMock(StreamService::class),
        );
        $attChecker->setMetadata($metadata);
        $scopeData = ScopeData::fromRaw(true);

        $saAtt = $this->createMock(Attachment::class);
        $saAtt->method('getParentType')->willReturn(Note::ENTITY_TYPE);
        $saAtt->method('getParentId')->willReturn('note-sa-self');

        // 1. QA [05:40] HIGH-1: Regular non-super admin MUST NOT read attachment on SuperAdmin's private TARGET_SELF note.
        $this->assertFalse(
            $attChecker->checkEntityRead($regularAdmin, $saAtt, $scopeData),
            'QA [05:40] HIGH-1: Regular admin must NOT bypass Note ACL via AttachmentAccessChecker.'
        );
        $this->assertTrue(
            $attChecker->checkEntityRead($superAdmin, $saAtt, $scopeData),
            'SuperAdmin retains full attachment read access.'
        );

        // 1b. Wave #210 R1 Blocker #1: Dual-linked attachment (parentType=Note(SA) + relatedType=Settings)
        //     must NOT bypass Note ACL via Settings fast-path!
        $dualSettingsSaAtt = $this->createMock(Attachment::class);
        $dualSettingsSaAtt->method('getParentType')->willReturn(Note::ENTITY_TYPE);
        $dualSettingsSaAtt->method('getParentId')->willReturn('note-sa-self');
        $dualSettingsSaAtt->method('getRelatedType')->willReturn('Settings');
        $dualSettingsSaAtt->method('getRelatedId')->willReturn('1');

        $this->assertFalse(
            $attChecker->checkEntityRead($regularAdmin, $dualSettingsSaAtt, $scopeData),
            'Wave #210 R1 Blocker #1: Dual-linked Settings + SuperAdmin Note attachment must NOT bypass ACL for regular admin.'
        );

        // 1c. Wave #210 R1: Attachment on TARGET_USERS note with soft-deleted SuperAdmin in NoteUser must deny regular admin.
        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('u-norm');

        $softDelRecipientNote = $this->createMock(Note::class);
        $softDelRecipientNote->method('hasId')->willReturn(true);
        $softDelRecipientNote->method('getId')->willReturn('note-att-soft-del-sa');
        $softDelRecipientNote->method('getType')->willReturn(Note::TYPE_POST);
        $softDelRecipientNote->method('getData')->willReturn((object) []);
        $softDelRecipientNote->method('getTargetType')->willReturn(Note::TARGET_USERS);
        $softDelRecipientNote->method('getCreatedById')->willReturn('u-norm');
        $softDelRecipientNote->method('getLinkMultipleIdList')->with('users')->willReturn(['u-norm']);

        $nuRows = [['u-norm'], ['deleted-sa-id']];
        $nuIdx = 0;
        $nuSth = $this->createMock(PDOStatement::class);
        $nuSth->method('fetch')->willReturnCallback(static function () use (&$nuIdx, $nuRows): array|false {
            return $nuIdx < count($nuRows) ? $nuRows[$nuIdx++] : false;
        });
        $nuExec = $this->createMock(QueryExecutor::class);
        $nuExec->method('execute')->willReturn($nuSth);

        $emSoftDel = $this->createMock(EntityManager::class);
        $emSoftDel->method('hasRepository')->willReturn(true);
        $emSoftDel->method('getRepository')->willReturn($rdbRepo);
        $emSoftDel->method('getDefs')->willReturn($defs);
        $emSoftDel->method('getQueryExecutor')->willReturn($nuExec);
        $emSoftDel->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [Note::ENTITY_TYPE, 'note-att-soft-del-sa'] => $softDelRecipientNote,
                [User::ENTITY_TYPE, 'u-norm'] => $regularUser,
                default => null,
            }
        );

        $attCheckerSoftDel = new AttachmentAccessChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclManager,
            $emSoftDel,
            $this->createMock(StreamService::class),
        );
        $attCheckerSoftDel->setMetadata($metadata);
        $attSoftDel = $this->createMock(Attachment::class);
        $attSoftDel->method('getParentType')->willReturn(Note::ENTITY_TYPE);
        $attSoftDel->method('getParentId')->willReturn('note-att-soft-del-sa');

        $this->assertFalse(
            $attCheckerSoftDel->checkEntityRead($regularAdmin, $attSoftDel, $scopeData),
            'Wave #210 R1: AttachmentAccessChecker must deny regular admin when NoteUser contains a soft-deleted SuperAdmin recipient.'
        );

        // 2. QA [05:40] MEDIUM-1: Non-admin internal user must NOT read attachment on orphaned empty TARGET_PORTALS note.
        $orphanAtt = $this->createMock(Attachment::class);
        $orphanAtt->method('getParentType')->willReturn(Note::ENTITY_TYPE);
        $orphanAtt->method('getParentId')->willReturn('note-orphan-portal');

        $this->assertFalse(
            $attChecker->checkEntityRead($normalUser, $orphanAtt, $scopeData),
            'QA [05:40] MEDIUM-1: AttachmentAccessChecker must deny orphaned empty TARGET_PORTALS note for non-admin.'
        );

        // 3. QA [05:40] HIGH-1: AclPortal\Attachment\AccessChecker must fail closed on hard-deleted related entity with portalAll filter.
        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $portalAclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $portalAclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $portalAclManager->method('checkField')->willReturn(true);
        $portalAclManager->method('tryCheck')->willReturn(true);
        $portalAclManager->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $portalAttChecker = new PortalAttachmentAccessChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $portalAclManager,
            $em,
            $this->createMock(StreamService::class),
        );
        $portalAttChecker->setMetadata($metadata);

        $portalAtt = $this->createMock(Attachment::class);
        $portalAtt->method('getParentType')->willReturn(Note::ENTITY_TYPE);
        $portalAtt->method('getParentId')->willReturn('note-portal-all-del');

        $this->assertFalse(
            $portalAttChecker->checkEntityRead($portalUser, $portalAtt, $scopeData),
            'QA [05:40] HIGH-1: AclPortal\\Attachment\\AccessChecker must fail closed on portalAll-restricted hard-deleted related entity.'
        );
    }

    public function testNotificationRecordServicePhpOnlyLevelAllRegularAdminGuardAndOrphanTargetPortals(): void
    {
        $ref = new ReflectionClass(NotificationRecordService::class);
        /** @var NotificationRecordService $svc */
        $svc = $ref->newInstanceWithoutConstructor();

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (string|array $path, mixed $default = null): mixed => match ($path) {
            'scopes' => [
                'CustomPhpAllScope' => ['entity' => true],
                Email::ENTITY_TYPE => ['entity' => true],
                Account::ENTITY_TYPE => ['entity' => true, 'object' => true, 'stream' => true],
                User::ENTITY_TYPE => ['entity' => true, 'object' => true],
            ],
            ['aclDefs', 'CustomPhpAllScope', 'accessCheckerClassName'] => 'App\\CustomPhpAccessChecker',
            ['aclDefs', Email::ENTITY_TYPE, 'accessCheckerClassName'] => 'Espo\\Classes\\Acl\\Email\\AccessChecker',
            default => $default,
        });

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);

        $selectBuilder = $this->createMock(CoreSelectBuilder::class);
        $selectBuilder->method('from')->willReturnSelf();
        $selectBuilder->method('forUser')->willReturnSelf();
        $selectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $selectBuilder->method('withComplexExpressionsForbidden')->willReturnSelf();
        $selectBuilder->method('withSearchParams')->willReturnSelf();
        $selectBuilder->method('buildQueryBuilder')->willReturnCallback(
            static fn (): SelectBuilder => SelectBuilder::create()->from('Account')
        );
        $sbf = $this->createMock(SelectBuilderFactory::class);
        $sbf->method('create')->willReturn($selectBuilder);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $acl->method('getPermissionLevel')->with(Permission::PORTAL)->willReturn(Table::LEVEL_YES);

        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('u-1');
        $regularUser->method('isSuperAdmin')->willReturn(false);
        $regularUser->method('isEffectiveAdmin')->willReturn(false);
        $regularUser->method('isPortal')->willReturn(false);
        $regularUser->method('isApi')->willReturn(false);
        $regularUser->method('getTeamIdList')->willReturn([]);

        $ref->getProperty('metadata')->setValue($svc, $metadata);
        $ref->getProperty('entityManager')->setValue($svc, $em);
        $ref->getProperty('acl')->setValue($svc, $acl);
        $ref->getProperty('selectBuilderFactory')->setValue($svc, $sbf);

        // 1. QA [05:40] HIGH-2: getPhpOnlyRestrictedScopes() must include LEVEL_ALL scope with custom PHP AccessChecker
        //    and no SQL filter/resolver (while excluding Email).
        $getPhpOnly = new ReflectionMethod(NotificationRecordService::class, 'getPhpOnlyRestrictedScopes');
        /** @var string[] $phpOnly */
        $phpOnly = $getPhpOnly->invoke($svc, $regularUser);

        $this->assertContains(
            'CustomPhpAllScope',
            $phpOnly,
            'QA [05:40] HIGH-2: getPhpOnlyRestrictedScopes() must route LEVEL_ALL PHP-only AccessChecker scopes to Rest.'
        );
        $this->assertNotContains(
            Email::ENTITY_TYPE,
            $phpOnly,
            'Email scope must NOT be routed into phpOnlyRestrictedScopes at LEVEL_ALL.'
        );

        // 2. QA [05:40] MEDIUM-1: buildNoteParentAclGuard() TARGET_PORTALS must require NotePortal subquery (not bare targetType='portals').
        $buildGuard = new ReflectionMethod(NotificationRecordService::class, 'buildNoteParentAclGuard');
        $guardItem = $buildGuard->invoke($svc, $regularUser);
        $rawJson = $this->serializeRaw($guardItem);
        $this->assertStringContainsString(
            'NotePortal',
            $rawJson,
            'QA [05:40] MEDIUM-1: buildNoteParentAclGuard() TARGET_PORTALS must require NotePortal link rows.'
        );

        // 3. QA [05:40] HIGH-3: prepareNoteGroupBuilder() must apply buildNoteParentAclGuard() for regular non-super admins!
        $regularAdmin = $this->createMock(User::class);
        $regularAdmin->method('getId')->willReturn('admin-reg');
        $regularAdmin->method('isSuperAdmin')->willReturn(false);
        $regularAdmin->method('isEffectiveAdmin')->willReturn(true);
        $regularAdmin->method('isPortal')->willReturn(false);
        $regularAdmin->method('isApi')->willReturn(false);
        $regularAdmin->method('getTeamIdList')->willReturn([]);

        $adminAcl = $this->createMock(Acl::class);
        $adminAcl->method('checkAdmin')->willReturn(true);
        $adminAcl->method('checkScope')->willReturn(true);
        $adminAcl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $adminAcl->method('getPermissionLevel')->willReturn(Table::LEVEL_YES);
        $ref->getProperty('acl')->setValue($svc, $adminAcl);

        $prepareNoteGroup = new ReflectionMethod(NotificationRecordService::class, 'prepareNoteGroupBuilder');
        /** @var SelectBuilder $noteGroupBuilder */
        $noteGroupBuilder = $prepareNoteGroup->invoke($svc, SearchParams::create(), $regularAdmin, false, null);
        $noteGroupSqlRaw = $this->serializeRaw($noteGroupBuilder->build());

        $this->assertStringContainsString(
            'NoteUser',
            $noteGroupSqlRaw,
            'QA [05:40] HIGH-3: prepareNoteGroupBuilder() must apply buildNoteParentAclGuard() for regular non-super admins.'
        );
        $this->assertStringContainsString(
            'IS_NOT_NULL:(noteId):',
            $noteGroupSqlRaw,
            'Wave #210 R1 Blocker #2: NoteUser NOT IN / IN subqueries must filter IS_NOT_NULL:noteId for SQL 3VL safety.'
        );
        $this->assertStringContainsString(
            'IS_NOT_NULL:(userId):',
            $noteGroupSqlRaw,
            'Wave #210 R1 Blocker #2: NoteUser subqueries must filter IS_NOT_NULL:userId to prevent NULL 3VL bypass.'
        );

        // 4. Wave #210 R1 Blocker #3: getPhpOnlyRestrictedScopes() must STILL retain User at LEVEL_NO
        //    even when selectDefs.User.accessControlFilterClassNameMap.mandatory is set!
        $metaUserNo = $this->createMock(Metadata::class);
        $metaUserNo->method('get')->willReturnCallback(static fn (string|array $path, mixed $default = null): mixed => match ($path) {
            'scopes' => [User::ENTITY_TYPE => ['entity' => true]],
            ['selectDefs', User::ENTITY_TYPE, 'accessControlFilterClassNameMap'] => ['mandatory' => 'Espo\\Classes\\Select\\User\\AccessControlFilters\\Mandatory'],
            ['aclDefs', User::ENTITY_TYPE, 'accessCheckerClassName'] => 'Espo\\Classes\\Acl\\User\\AccessChecker',
            default => $default,
        });
        $aclUserNo = $this->createMock(Acl::class);
        $aclUserNo->method('checkAdmin')->willReturn(false);
        $aclUserNo->method('checkScope')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $aclUserNo->method('getLevel')->with(User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(Table::LEVEL_NO);

        $ref->getProperty('metadata')->setValue($svc, $metaUserNo);
        $ref->getProperty('acl')->setValue($svc, $aclUserNo);
        /** @var string[] $phpOnlyUserNo */
        $phpOnlyUserNo = $getPhpOnly->invoke($svc, $regularUser);
        $this->assertContains(
            User::ENTITY_TYPE,
            $phpOnlyUserNo,
            'Wave #210 R1 Blocker #3: mandatory filter must NOT suppress LEVEL_NO PHP-only AccessChecker routing for User.'
        );
    }

    public function testGlobalRecordServiceCanReadMissingRelatedScopeEnforcesSuperAdminUserAndFilters(): void
    {
        $ref = new ReflectionClass(GlobalRecordService::class);
        /** @var GlobalRecordService $svc */
        $svc = $ref->newInstanceWithoutConstructor();

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (array $path): mixed => match ($path) {
            ['selectDefs', 'AllFilteredScope', 'accessControlFilterClassNameMap', 'all'] => 'App\\AllFilter',
            ['selectDefs', 'ResolverScope', 'accessControlFilterResolverClassName'] => 'App\\Resolver',
            ['aclDefs', 'CustomCheckerScope', 'accessCheckerClassName'] => 'App\\CustomChecker',
            default => null,
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(true);
        $acl->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $regularAdmin = $this->createMock(User::class);
        $regularAdmin->method('isSuperAdmin')->willReturn(false);
        $regularAdmin->method('isEffectiveAdmin')->willReturn(true);
        $regularAdmin->method('isPortal')->willReturn(false);

        $ref->getProperty('metadata')->setValue($svc, $metadata);
        $ref->getProperty('acl')->setValue($svc, $acl);
        $ref->getProperty('user')->setValue($svc, $regularAdmin);

        $canReadMissing = new ReflectionMethod(GlobalRecordService::class, 'canReadMissingRelatedScope');

        $this->assertFalse(
            $canReadMissing->invoke($svc, User::ENTITY_TYPE),
            'QA [05:40] HIGH-4: Regular non-super admin must fail closed on hard-deleted User in GlobalRecordService.'
        );
        $this->assertFalse(
            $canReadMissing->invoke($svc, 'AllFilteredScope'),
            'QA [05:40] HIGH-4: Regular non-super admin must fail closed on all-filtered scope in GlobalRecordService.'
        );
        $this->assertFalse(
            $canReadMissing->invoke($svc, 'ResolverScope'),
            'QA [05:40] HIGH-4: Regular non-super admin must fail closed on resolver-filtered scope in GlobalRecordService.'
        );
        $this->assertFalse(
            $canReadMissing->invoke($svc, 'CustomCheckerScope'),
            'QA [05:40] HIGH-4: Regular non-super admin must fail closed on custom AccessChecker scope in GlobalRecordService.'
        );

        $superAdmin = $this->createMock(User::class);
        $superAdmin->method('isSuperAdmin')->willReturn(true);
        $superAdmin->method('isEffectiveAdmin')->willReturn(true);
        $superAdmin->method('isPortal')->willReturn(false);
        $ref->getProperty('user')->setValue($svc, $superAdmin);

        $this->assertTrue($canReadMissing->invoke($svc, User::ENTITY_TYPE));
    }

    public function testNoteAccessCheckerOrphanTargetPortalsAndMissingOrUnhydratedCreatorIdFailClosed(): void
    {
        $regularAdmin = $this->createMock(User::class);
        $regularAdmin->method('getId')->willReturn('admin-reg');
        $regularAdmin->method('isSuperAdmin')->willReturn(false);
        $regularAdmin->method('isEffectiveAdmin')->willReturn(true);
        $regularAdmin->method('isPortal')->willReturn(false);

        $superAdmin = $this->createMock(User::class);
        $superAdmin->method('getId')->willReturn('admin-super');
        $superAdmin->method('isSuperAdmin')->willReturn(true);
        $superAdmin->method('isSystem')->willReturn(false);

        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('u-normal');
        $regularUser->method('isSuperAdmin')->willReturn(false);
        $regularUser->method('isEffectiveAdmin')->willReturn(false);
        $regularUser->method('isPortal')->willReturn(false);

        $hydratedNoteFromDb = $this->createMock(Note::class);
        $hydratedNoteFromDb->method('getCreatedById')->willReturn('admin-super');

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [User::ENTITY_TYPE, 'admin-super'] => $superAdmin,
                [User::ENTITY_TYPE, 'u-normal'] => $regularUser,
                [Note::ENTITY_TYPE, 'note-partial-sa'] => $hydratedNoteFromDb,
                default => null,
            }
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getPermissionLevel')->with($regularUser, Permission::PORTAL)->willReturn(Table::LEVEL_YES);
        $aclManager->method('tryCheck')->willReturnCallback(
            static fn (User $u, Entity|string $target): bool => !($target === $superAdmin && !$u->isSuperAdmin())
        );

        $checker = new NoteAccessChecker(
            $this->createMock(DefaultAccessChecker::class),
            $aclManager,
            $em,
            $this->createMock(Config::class),
        );
        $scopeData = ScopeData::fromRaw(true);

        // 1. QA [05:40] MEDIUM-1: Non-admin with portalPermission=yes MUST NOT read orphaned empty TARGET_PORTALS note.
        $orphanPortalsNote = $this->createMock(Note::class);
        $orphanPortalsNote->method('getType')->willReturn(Note::TYPE_POST);
        $orphanPortalsNote->method('getData')->willReturn((object) []);
        $orphanPortalsNote->method('getTargetType')->willReturn(Note::TARGET_PORTALS);
        $orphanPortalsNote->method('getCreatedById')->willReturn('other-user');
        $orphanPortalsNote->method('getLinkMultipleIdList')->with('portals')->willReturn([]);

        $this->assertFalse(
            $checker->checkEntityRead($regularUser, $orphanPortalsNote, $scopeData),
            'QA [05:40] MEDIUM-1: Non-admin TARGET_PORTALS must fail closed when portalsIds is empty.'
        );

        // 2. QA [05:40] MEDIUM-2 / Auditor 25885419 #2: TARGET_USERS with null createdById must fail closed for non-recipient regular admin.
        $nullCreatorUsersNote = $this->createMock(Note::class);
        $nullCreatorUsersNote->method('getType')->willReturn(Note::TYPE_POST);
        $nullCreatorUsersNote->method('getData')->willReturn((object) []);
        $nullCreatorUsersNote->method('getTargetType')->willReturn(Note::TARGET_USERS);
        $nullCreatorUsersNote->method('getCreatedById')->willReturn(null);
        $nullCreatorUsersNote->method('has')->with('createdById')->willReturn(true);
        $nullCreatorUsersNote->method('getLinkMultipleIdList')->with('users')->willReturn(['u-normal']);

        $this->assertFalse(
            $checker->checkEntityRead($regularAdmin, $nullCreatorUsersNote, $scopeData),
            'QA [05:40] MEDIUM-2: TARGET_USERS note with null createdById must fail closed.'
        );

        // 3. Auditor 25885419 #2: Partially hydrated TARGET_ALL note omitting createdById must reload from DB and deny regular admin edit/delete!
        $partialSaGlobalNote = $this->createMock(Note::class);
        $partialSaGlobalNote->method('hasId')->willReturn(true);
        $partialSaGlobalNote->method('getId')->willReturn('note-partial-sa');
        $partialSaGlobalNote->method('getType')->willReturn(Note::TYPE_POST);
        $partialSaGlobalNote->method('getData')->willReturn((object) []);
        $partialSaGlobalNote->method('getTargetType')->willReturn(Note::TARGET_ALL);
        $partialSaGlobalNote->method('isGlobal')->willReturn(true);
        $partialSaGlobalNote->method('has')->willReturnCallback(static fn (string $a): bool => $a !== 'createdById');
        $partialSaGlobalNote->method('getCreatedById')->willReturn(null);

        $this->assertFalse(
            $checker->checkEntityEdit($regularAdmin, $partialSaGlobalNote, $scopeData),
            'Auditor 25885419 #2: Partially hydrated Note omitting createdById must reload creator and deny regular admin edit on SuperAdmin note.'
        );
        $this->assertFalse(
            $checker->checkEntityDelete($regularAdmin, $partialSaGlobalNote, $scopeData),
            'Auditor 25885419 #2: Partially hydrated Note omitting createdById must reload creator and deny regular admin delete on SuperAdmin note.'
        );
    }

    public function testAssignmentProcessorChecksParentAclBeforeForbiddenNameAndEmailReminderGuardsSiteUrl(): void
    {
        // 1. QA [05:25] MEDIUM-1a: parentName in forbiddenAttrs must NOT bypass parent entity READ check and leave unauthorized parentId/parentType!
        $secretAccount = $this->createMock(Account::class);
        $secretAccount->method('getId')->willReturn('acc-secret');

        $accDefs = EntityDefs::fromRaw(['attributes' => ['id' => ['type' => Entity::ID]]], Account::ENTITY_TYPE);
        $settingsDefs = EntityDefs::fromRaw(['skipRebuild' => true, 'attributes' => ['id' => ['type' => Entity::ID]]], 'Settings');

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturn(true);
        $defs->method('getEntity')->willReturnCallback(
            static fn (string $t): EntityDefs => $t === 'Settings' ? $settingsDefs : $accDefs
        );

        $rdbRepo = $this->createMock(RDBRepository::class);
        $nonRdbRepo = $this->createMock(Repository::class);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturnCallback(
            static fn (string $t): Repository => $t === 'Settings' ? $nonRdbRepo : $rdbRepo
        );
        $em->method('getEntityById')->willReturnCallback(
            static function (string $t, string $id) use ($secretAccount): ?Entity {
                if ($t === 'Settings') {
                    throw new \RuntimeException('Must not call getEntityById on skipRebuild/non-RDB Settings!');
                }

                return ($t === Account::ENTITY_TYPE && $id === 'acc-secret') ? $secretAccount : null;
            }
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('checkLink')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        // Only parentName is forbidden (NOT parentId/parentType), while Account entity is unreadable!
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn(['parentName']);
        $aclManager->method('tryCheck')->with($this->anything(), $secretAccount, Table::ACTION_READ)->willReturn(false);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (array $path, mixed $default = null): mixed => match ($path) {
            ['entityDefs', 'Task', 'fields'] => ['parent' => ['type' => 'linkParent']],
            default => $default,
        });

        $refProc = new ReflectionClass(AssignmentProcessor::class);
        /** @var AssignmentProcessor $proc */
        $proc = $refProc->newInstanceWithoutConstructor();
        $refProc->getProperty('entityManager')->setValue($proc, $em);
        $refProc->getProperty('aclManager')->setValue($proc, $aclManager);
        $refProc->getProperty('metadata')->setValue($proc, $metadata);

        $task = new CoreEntity('Task', [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'parentType' => ['type' => Entity::FOREIGN_TYPE],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentName' => ['type' => Entity::FOREIGN],
            ],
        ], $em);
        $task->set([
            Attribute::ID => 'task-1',
            'parentType' => Account::ENTITY_TYPE,
            'parentId' => 'acc-secret',
            'parentName' => 'Secret Corp',
        ]);

        $loadMethod = new ReflectionMethod(AssignmentProcessor::class, 'loadParentNameFields');
        $loadMethod->invoke($proc, $task, $this->createMock(User::class));

        $this->assertNull(
            $task->get('parentId'),
            'QA [05:25] MEDIUM-1: Unreadable parent must clear parentId even when parentName is in forbiddenAttrs.'
        );
        $this->assertNull(
            $task->get('parentType'),
            'QA [05:25] MEDIUM-1: Unreadable parent must clear parentType even when parentName is in forbiddenAttrs.'
        );
        $this->assertNull($task->get('parentName'));

        // 1b. QA [05:25] MEDIUM-1b: skipRebuild/non-RDB parentType ('Settings') must clear cleanly without RuntimeException!
        $aclAllowAll = $this->createMock(AclManager::class);
        $aclAllowAll->method('checkField')->willReturn(true);
        $aclAllowAll->method('checkLink')->willReturn(true);
        $aclAllowAll->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclAllowAll->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclAllowAll->method('getScopeForbiddenAttributeList')->willReturn([]);
        $refProc->getProperty('aclManager')->setValue($proc, $aclAllowAll);

        $taskSettings = new CoreEntity('Task', [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'parentType' => ['type' => Entity::FOREIGN_TYPE],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentName' => ['type' => Entity::FOREIGN],
            ],
        ], $em);
        $taskSettings->set([
            Attribute::ID => 'task-2',
            'parentType' => 'Settings',
            'parentId' => '1',
            'parentName' => 'Settings',
        ]);

        $loadMethod->invoke($proc, $taskSettings, $this->createMock(User::class));
        $this->assertNull($taskSettings->get('parentId'));
        $this->assertNull($taskSettings->get('parentType'));

        // 2. EmailReminder::getSubjectBody() must guard null siteUrl (no PHP 8.4 TypeError).
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(null);

        $tplMgr = $this->createMock(TemplateFileManager::class);
        $tplMgr->method('getTemplate')->willReturn('tpl');

        $lang = $this->createMock(Language::class);
        $lang->method('translateLabel')->willReturn('Meeting');
        $langFactory = $this->createMock(LanguageFactory::class);
        $langFactory->method('create')->willReturn($lang);

        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturn('rendered');
        $htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $htmlizerFactory->method('createForUser')->willReturn($htmlizer);

        $refRem = new ReflectionClass(EmailReminder::class);
        /** @var EmailReminder $reminder */
        $reminder = $refRem->newInstanceWithoutConstructor();
        $refRem->getProperty('config')->setValue($reminder, $config);
        $refRem->getProperty('templateFileManager')->setValue($reminder, $tplMgr);
        $refRem->getProperty('languageFactory')->setValue($reminder, $langFactory);
        $refRem->getProperty('language')->setValue($reminder, $lang);
        $refRem->getProperty('htmlizerFactory')->setValue($reminder, $htmlizerFactory);
        $refRem->getProperty('entityManager')->setValue($reminder, $em);

        $meeting = new CoreEntity('Meeting', ['attributes' => [Attribute::ID => ['type' => Entity::ID]]], $em);
        $meeting->set(Attribute::ID, 'm-1');

        $remUser = $this->createMock(User::class);
        $remUser->method('getId')->willReturn('u-rem');
        $remUser->method('getName')->willReturn('Alice');

        $getSubjectBody = new ReflectionMethod(EmailReminder::class, 'getSubjectBody');
        $res = $getSubjectBody->invoke($reminder, $meeting, $remUser);
        $this->assertSame(['rendered', 'rendered'], $res);
    }

    public function testUserClearAclCacheAndDeletedRestorerHandleStubTypeAndPostCommitMutation(): void
    {
        $userDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                User::FIELD_TYPE => ['type' => Entity::VARCHAR],
                User::FIELD_IS_ACTIVE => ['type' => Entity::BOOL],
                'contactId' => ['type' => Entity::FOREIGN_ID],
            ],
        ];

        $afterCommit = [];
        $tx = $this->createMock(TransactionManager::class);
        $tx->method('getLevel')->willReturn(1);
        $tx->method('addAfterCommitCallback')->willReturnCallback(static function (Closure $cb) use (&$afterCommit): void {
            $afterCommit[] = $cb;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);

        $clearedScopes = [];
        $clearer = $this->createMock(AclCacheClearer::class);
        $clearer->method('clearForUser')->willReturnCallback(static function (User $u) use (&$clearedScopes): void {
            $clearedScopes[] = $u->isPortal() ? 'portal' : 'internal';
        });

        $hook = new UserClearAclCache($clearer, $this->createMock(DataManager::class));
        $hook->setEntityManager($em);

        // 1. QA [05:25] MEDIUM-2a: Stub User (no fetched type) switching to regular MUST clear BOTH internal and portal caches!
        $stubUser = new User(User::ENTITY_TYPE, $userDefs, $em, $this->createMock(OrmHelper::class));
        $stubUser->set(Attribute::ID, 'u-stub-switch');
        $stubUser->setAsNotNew();
        $stubUser->set(User::FIELD_TYPE, User::TYPE_REGULAR);

        $hook->afterSave($stubUser, SaveOptions::fromAssoc([]));
        $this->assertCount(1, $afterCommit);
        array_pop($afterCommit)();

        $this->assertContains('internal', $clearedScopes);
        $this->assertContains(
            'portal',
            $clearedScopes,
            'QA [05:25] MEDIUM-2: Stub User save changing type without fetched type must clear BOTH internal and portal caches.'
        );

        // 2. QA [05:25] MEDIUM-2b: Portal User saved as portal, then mutated in memory to regular BEFORE commit
        //    must still clear captured portal scope on commit!
        $clearedScopes = [];
        $mutableUser = new User(User::ENTITY_TYPE, $userDefs, $em, $this->createMock(OrmHelper::class));
        $mutableUser->set(Attribute::ID, 'u-mut');
        $mutableUser->set(User::FIELD_TYPE, User::TYPE_PORTAL);
        $mutableUser->set(User::FIELD_IS_ACTIVE, true);
        $mutableUser->setAsFetched();
        $mutableUser->set(User::FIELD_IS_ACTIVE, false);

        $hook->afterSave($mutableUser, SaveOptions::fromAssoc([]));
        // Mutate in-memory type BEFORE outer tx commits:
        $mutableUser->set(User::FIELD_TYPE, User::TYPE_REGULAR);
        array_pop($afterCommit)();

        $this->assertContains(
            'portal',
            $clearedScopes,
            'QA [05:25] MEDIUM-2: Hooks\\User\\ClearAclCache must snapshot saved type instead of trusting mutable $user post-commit.'
        );

        // 3. Auditor 25885419 #3: User\DeletedRestorer must snapshot captured type & reload committed user post-commit
        //    so mutating $user->type before outer commit cannot miss portal cache clearing!
        $restorerClearedScopes = [];
        $restorerClearer = $this->createMock(AclCacheClearer::class);
        $restorerClearer->method('clearForUser')->willReturnCallback(static function (User $u) use (&$restorerClearedScopes): void {
            $restorerClearedScopes[] = $u->isPortal() ? 'portal' : 'internal';
        });

        $ifFactory = $this->createMock(InjectableFactory::class);
        $ifFactory->method('create')->willReturnMap([
            [AclCacheClearer::class, $restorerClearer],
            [DataManager::class, $this->createMock(DataManager::class)],
        ]);

        $userDataSb = $this->createMock(RDBSelectBuilder::class);
        $userDataSb->method('where')->willReturnSelf();
        $userDataSb->method('forUpdate')->willReturnSelf();
        $userDataSb->method('findOne')->willReturn($this->createMock(UserData::class));
        $userDataRepo = $this->createMock(RDBRepository::class);
        $userDataRepo->method('where')->willReturn($userDataSb);

        $restorerAfterCommit = [];
        $txRest = $this->createMock(TransactionManager::class);
        $txRest->method('run')->willReturnCallback(static fn (Closure $fn): mixed => $fn());
        $txRest->method('addAfterCommitCallback')->willReturnCallback(static function (Closure $cb) use (&$restorerAfterCommit): void {
            $restorerAfterCommit[] = $cb;
        });

        $committedRegularUser = new User(User::ENTITY_TYPE, $userDefs, $em, $this->createMock(OrmHelper::class));
        $committedRegularUser->set(Attribute::ID, 'u-rest-mut');
        $committedRegularUser->set(User::FIELD_TYPE, User::TYPE_REGULAR);

        $emRest = $this->createMock(EntityManager::class);
        $emRest->method('getTransactionManager')->willReturn($txRest);
        $emRest->method('getRDBRepositoryByClass')->with(UserData::class)->willReturn($userDataRepo);
        $emRest->method('getEntityById')->with(User::ENTITY_TYPE, 'u-rest-mut')->willReturn($committedRegularUser);

        $restoredUser = new User(User::ENTITY_TYPE, $userDefs, $emRest, $this->createMock(OrmHelper::class));
        $restoredUser->set(Attribute::ID, 'u-rest-mut');
        $restoredUser->set(User::FIELD_TYPE, User::TYPE_PORTAL);
        $restoredUser->setAsFetched();

        $restorer = new UserDeletedRestorer($this->createMock(DefaultRestorer::class), $this->createMock(UserUtil::class));
        $restorer->setEntityManager($emRest);
        $restorer->setInjectableFactory($ifFactory);
        $restorer->restore($restoredUser);

        // Mutate $restoredUser in memory before outer commit:
        $restoredUser->set(User::FIELD_TYPE, User::TYPE_REGULAR);
        $this->assertCount(1, $restorerAfterCommit);
        $restorerAfterCommit[0]();

        $this->assertContains(
            'portal',
            $restorerClearedScopes,
            'Auditor 25885419 #3: User\\DeletedRestorer must snapshot captured portal type so post-restore mutation cannot miss portal ACL cache.'
        );
    }

    public function testMeetingServiceGetAttendeesRejectsDisallowedEntityTypeWithBadRequest(): void
    {
        $service = new MeetingService(
            $this->createMock(User::class),
            $this->createMock(EntityManager::class),
            $this->createMock(HookManager::class),
            $this->createMock(Acl::class),
            $this->createMock(Metadata::class),
        );

        $caught = null;
        try {
            $service->getAttendees(Account::ENTITY_TYPE, 'acc-1');
        } catch (\Throwable $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(
            BadRequest::class,
            $caught,
            'Auditor 25885419 #7: Meeting\\Service::getAttendees() must throw BadRequest (400), not LogicException (500), on disallowed entityType.'
        );
    }

    private function serializeRaw(mixed $value): string
    {
        $normalize = static function (mixed $v) use (&$normalize): mixed {
            if (is_object($v) && method_exists($v, 'getRaw')) {
                return $normalize($v->getRaw());
            }
            if (is_array($v)) {
                $out = [];
                foreach ($v as $k => $item) {
                    $out[$k] = $normalize($item);
                }

                return $out;
            }

            return $v;
        };

        return (string) json_encode($normalize($value));
    }
}
