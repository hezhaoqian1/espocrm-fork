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
use Espo\Core\Acl;
use Espo\Core\Acl\Cache\Clearer as AclCacheClearer;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\DataManager;
use Espo\Core\FieldProcessing\ListLoadProcessor;
use Espo\Core\InjectableFactory;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Portal\Acl\DefaultAccessChecker as PortalDefaultAccessChecker;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\Output\FilterProvider;
use Espo\Core\Record\Select\ApplierClassNameListProvider;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Settings;
use Espo\Entities\User;
use Espo\Hooks\User\ClearAclCache as UserClearAclCache;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\WhereItem;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\Option\SaveOptions;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Services\Attachment as AttachmentRecordService;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\GlobalRecordService;
use Espo\Tools\Stream\Service as StreamService;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Wave #212 TDD regressions closing QA [07:45] Wave #210 Red-Team Audit (HIGH-1a/b/c/d, MEDIUM-1/2/3)
 * and Wave #210 Strict Quality Auditor ffc197df (#2/#4/#5/#6 & GlobalRecordService follow-up):
 * 1. Classes/Acl{,Portal}/Attachment/AccessChecker: override checkEntityEdit/checkEntityDelete for
 *    regular non-super admins; guard unbound pending uploads by creator readability; require Settings-only
 *    dual-link check on companyLogo shortcut in both Acl and AclPortal.
 * 2. Services/Attachment::find() & recordDefs/Attachment.json: per-entity checkEntityRead() filtering
 *    and accurate readable total count for non-super-admins (blocking SuperAdmin attachment list leak)
 *    plus mandatoryAttributeList hydration.
 * 3. Classes/Acl/Note/AccessChecker::canRegularAdminModifyNote(): reload unhydrated type/targetType/parent
 *    from DB and fail closed on missing/unhydrated targetType for parentless POSTs.
 * 4. Tools/Notification/RecordService::getPhpOnlyRestrictedScopes(): preserve SQL grouping for
 *    Meeting/Call/MassEmail at LEVEL_ALL while routing truly PHP-only custom AccessChecker scopes
 *    (including non-ALL/non-NO levels without matching SQL filters) to Rest.
 * 5. Tools/Notification/RecordService::shouldPartitionUnsafeEmailNoteData() &
 *    Tools/Stream/GlobalRecordService::checkRelatedAccess(): narrow admin fast-path to super-admin.
 * 6. Tools/Notification/RecordService::buildNoteParentAclGuard(): preserve boolean-ACL scopes
 *    (Import/Webhook with canReadScope=true, getLevel=LEVEL_NO) for regular admins and exclude
 *    phpOnlyRestrictedScopes from Branch 2.
 * 7. Hooks/User/ClearAclCache::afterSave(): use bool $clearBothScopes so both internal and portal
 *    ACL caches are cleared even when pre-save type is null and post-commit reload is portal.
 */
class Wave212AuditFixesTest extends TestCase
{
    public function testAttachmentAccessCheckerEnforcesEditDeletePendingUploadAndDualLinkCompanyLogo(): void
    {
        $regularAdmin = $this->createMock(User::class);
        (new ReflectionProperty(BaseEntity::class, 'entityType'))->setValue($regularAdmin, User::ENTITY_TYPE);
        $regularAdmin->method('getId')->willReturn('admin-reg');
        $regularAdmin->method('isSuperAdmin')->willReturn(false);
        $regularAdmin->method('isEffectiveAdmin')->willReturn(true);
        $regularAdmin->method('isPortal')->willReturn(false);

        $superAdmin = $this->createMock(User::class);
        $superAdmin->method('getId')->willReturn('admin-super');
        $superAdmin->method('isSuperAdmin')->willReturn(true);
        $superAdmin->method('isEffectiveAdmin')->willReturn(true);
        $superAdmin->method('isPortal')->willReturn(false);
        $superAdmin->method('isSystem')->willReturn(false);

        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('user-reg');
        $regularUser->method('isSuperAdmin')->willReturn(false);
        $regularUser->method('isEffectiveAdmin')->willReturn(false);
        $regularUser->method('isPortal')->willReturn(false);
        $regularUser->method('isSystem')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('portal-u-1');
        $portalUser->method('isSuperAdmin')->willReturn(false);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);

        $saPrivateNote = $this->createMock(Note::class);
        $saPrivateNote->method('getId')->willReturn('note-sa-self');
        $saPrivateNote->method('getType')->willReturn(Note::TYPE_POST);
        $saPrivateNote->method('getTargetType')->willReturn(Note::TARGET_SELF);
        $saPrivateNote->method('getCreatedById')->willReturn('admin-super');
        $saPrivateNote->method('getData')->willReturn((object) []);
        $saPrivateNote->method('isInternal')->willReturn(false);

        $regNote = $this->createMock(Note::class);
        $regNote->method('getId')->willReturn('note-reg');
        $regNote->method('getType')->willReturn(Note::TYPE_POST);
        $regNote->method('getTargetType')->willReturn(Note::TARGET_SELF);
        $regNote->method('getCreatedById')->willReturn('user-reg');
        $regNote->method('getData')->willReturn((object) []);
        $regNote->method('isInternal')->willReturn(false);

        // Pending unbound attachment uploaded by SuperAdmin (partial entity with createdById missing in memory).
        $dbSaPending = $this->createMock(Attachment::class);
        $dbSaPending->method('getId')->willReturn('att-sa-pending');
        $dbSaPending->method('hasId')->willReturn(true);
        $dbSaPending->method('get')->willReturnCallback(static fn (string $a): mixed => $a === 'createdById' ? 'admin-super' : null);
        $dbSaPending->method('has')->willReturn(true);

        // Full DB row for a SuperAdmin Note attachment (used to verify partial-hydration DB reload in R1 Blocker #4).
        $dbSaNoteAtt = $this->createMock(Attachment::class);
        $dbSaNoteAtt->method('getId')->willReturn('att-partial-sa-note');
        $dbSaNoteAtt->method('hasId')->willReturn(true);
        $dbSaNoteAtt->method('getParentType')->willReturn(Note::ENTITY_TYPE);
        $dbSaNoteAtt->method('getParentId')->willReturn('note-sa-self');
        $dbSaNoteAtt->method('getRelatedType')->willReturn(null);
        $dbSaNoteAtt->method('getRelatedId')->willReturn(null);
        $dbSaNoteAtt->method('has')->willReturn(true);

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturn(true);
        $defs->method('getEntity')->willReturnCallback(
            static fn (string $t): EntityDefs => EntityDefs::fromRaw(['skipRebuild' => $t === Settings::ENTITY_TYPE], $t)
        );

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('hasRepository')->willReturnCallback(static fn (string $t): bool => in_array($t, [Note::ENTITY_TYPE, User::ENTITY_TYPE, Attachment::ENTITY_TYPE], true));
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [Note::ENTITY_TYPE, 'note-sa-self'] => $saPrivateNote,
                [Note::ENTITY_TYPE, 'note-reg'] => $regNote,
                [User::ENTITY_TYPE, 'admin-super'] => $superAdmin,
                [User::ENTITY_TYPE, 'admin-reg'] => $regularAdmin,
                [User::ENTITY_TYPE, 'user-reg'] => $regularUser,
                [Attachment::ENTITY_TYPE, 'att-sa-pending'] => $dbSaPending,
                [Attachment::ENTITY_TYPE, 'att-partial-sa-note'] => $dbSaNoteAtt,
                default => null,
            }
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityRead')->willReturn(true);
        $defaultChecker->method('checkEntityEdit')->willReturn(true);
        $defaultChecker->method('checkEntityDelete')->willReturn(true);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('tryCheck')->willReturnCallback(
            static function (User $u, Entity|string $target, ?string $action = null): bool {
                if ($u->isSuperAdmin()) {
                    return true;
                }
                if ($target instanceof User) {
                    if ($target->isSuperAdmin()) {
                        return false;
                    }
                    // Mirror Acl\User\AccessChecker: regular admin CANNOT delete self, CAN read/edit self!
                    if ($target->getId() === $u->getId() && $action === Table::ACTION_DELETE) {
                        return false;
                    }

                    return true;
                }
                if ($target instanceof Note) {
                    return $target->getId() === 'note-reg';
                }

                return true;
            }
        );

        $checker = new AttachmentAccessChecker($defaultChecker, $aclManager, $em, $this->createMock(StreamService::class));
        $checker->setMetadata($this->createMock(Metadata::class));

        $allScopeData = ScopeData::fromRaw((object) [
            'read' => Table::LEVEL_ALL,
            'edit' => Table::LEVEL_ALL,
            'delete' => Table::LEVEL_ALL,
        ]);

        // 1a. QA HIGH-1a + Auditor #2: Regular admin MUST be denied checkEntityEdit & checkEntityDelete on SuperAdmin Note attachment.
        $saNoteAtt = $this->createMock(Attachment::class);
        $saNoteAtt->method('getParentType')->willReturn(Note::ENTITY_TYPE);
        $saNoteAtt->method('getParentId')->willReturn('note-sa-self');
        $saNoteAtt->method('getRelatedType')->willReturn(null);
        $saNoteAtt->method('getRelatedId')->willReturn(null);

        $this->assertFalse(
            $checker->checkEntityEdit($regularAdmin, $saNoteAtt, $allScopeData),
            'QA [07:45] HIGH-1a: Regular admin must NOT edit Attachment belonging to SuperAdmin private Note.'
        );
        $this->assertFalse(
            $checker->checkEntityDelete($regularAdmin, $saNoteAtt, $allScopeData),
            'QA [07:45] HIGH-1a: Regular admin must NOT delete Attachment belonging to SuperAdmin private Note.'
        );
        // Positive controls: SuperAdmin can edit/delete SA Note attachment; regular admin can edit/delete regular user Note attachment.
        $this->assertTrue($checker->checkEntityEdit($superAdmin, $saNoteAtt, $allScopeData));
        $this->assertTrue($checker->checkEntityDelete($superAdmin, $saNoteAtt, $allScopeData));

        $regNoteAtt = $this->createMock(Attachment::class);
        $regNoteAtt->method('getParentType')->willReturn(Note::ENTITY_TYPE);
        $regNoteAtt->method('getParentId')->willReturn('note-reg');
        $this->assertTrue($checker->checkEntityEdit($regularAdmin, $regNoteAtt, $allScopeData));
        $this->assertTrue($checker->checkEntityDelete($regularAdmin, $regNoteAtt, $allScopeData));

        // R1 Blocker #1: Regular admin MUST still be allowed to delete their own avatar Attachment
        // (checks ACTION_EDIT on User, NOT ACTION_DELETE which User\AccessChecker forbids on self!).
        $ownAvatarAtt = $this->createMock(Attachment::class);
        $ownAvatarAtt->method('getRelatedType')->willReturn(User::ENTITY_TYPE);
        $ownAvatarAtt->method('getRelatedId')->willReturn('admin-reg');
        $ownAvatarAtt->method('getTargetField')->willReturn('avatar');
        $this->assertTrue(
            $checker->checkEntityDelete($regularAdmin, $ownAvatarAtt, $allScopeData),
            'R1 Blocker #1: Regular admin must still be allowed to delete their own avatar Attachment (User ACTION_EDIT, not self ACTION_DELETE).'
        );

        // R1 Blocker #4: Partially hydrated Attachment claiming createdById=admin-reg while DB row belongs to SA Note
        // MUST reload from DB and return false; missing DB row on unhydrated Attachment MUST also fail closed!
        $partialSaNoteAtt = $this->createMock(Attachment::class);
        $partialSaNoteAtt->method('getId')->willReturn('att-partial-sa-note');
        $partialSaNoteAtt->method('hasId')->willReturn(true);
        $partialSaNoteAtt->method('has')->willReturnCallback(static fn (string $a): bool => $a === 'createdById');
        $partialSaNoteAtt->method('get')->willReturnCallback(static fn (string $a): mixed => $a === 'createdById' ? 'admin-reg' : null);
        $this->assertFalse(
            $checker->checkEntityRead($regularAdmin, $partialSaNoteAtt, $allScopeData),
            'R1 Blocker #4: Partially hydrated Attachment omitting parentId/parentType must reload from DB and deny access to SA Note attachment.'
        );
        $this->assertFalse($checker->checkEntityDelete($regularAdmin, $partialSaNoteAtt, $allScopeData));

        $missingDbPartialAtt = $this->createMock(Attachment::class);
        $missingDbPartialAtt->method('getId')->willReturn('att-missing-db');
        $missingDbPartialAtt->method('hasId')->willReturn(true);
        $missingDbPartialAtt->method('has')->willReturn(false);
        $this->assertFalse(
            $checker->checkEntityRead($regularAdmin, $missingDbPartialAtt, $allScopeData),
            'R1 Blocker #4: Partially hydrated Attachment missing from DB must fail closed.'
        );

        // R2 Blocker #2: Attachment with unhydrated 'role' MUST trigger DB reload in hydrateAttachmentForAcl().
        $unhydratedRoleAtt = $this->createMock(Attachment::class);
        $unhydratedRoleAtt->method('getId')->willReturn('att-partial-sa-note');
        $unhydratedRoleAtt->method('hasId')->willReturn(true);
        $unhydratedRoleAtt->method('has')->willReturnCallback(static fn (string $a): bool => $a !== 'role');
        $unhydratedRoleAtt->method('getParentType')->willReturn(null);
        $unhydratedRoleAtt->method('getParentId')->willReturn(null);
        $unhydratedRoleAtt->method('getRelatedType')->willReturn(Settings::ENTITY_TYPE);
        $unhydratedRoleAtt->method('getRelatedId')->willReturn('1');
        $unhydratedRoleAtt->method('getTargetField')->willReturn(Settings::FIELD_COMPANY_LOGO);
        $this->assertFalse(
            $checker->checkEntityRead($regularUser, $unhydratedRoleAtt, $allScopeData),
            'R2 Blocker #2: Unhydrated role must trigger DB reload in Acl\\Attachment\\AccessChecker::hydrateAttachmentForAcl().'
        );

        // 1c. QA HIGH-1c: Unbound pending two-step upload by SuperAdmin (even partially hydrated!) must be denied to regular admin.
        $pendingSaAtt = $this->createMock(Attachment::class);
        $pendingSaAtt->method('getId')->willReturn('att-sa-pending');
        $pendingSaAtt->method('hasId')->willReturn(true);
        $pendingSaAtt->method('getParentType')->willReturn(Note::ENTITY_TYPE);
        $pendingSaAtt->method('getParentId')->willReturn(null);
        $pendingSaAtt->method('getRelatedType')->willReturn(null);
        $pendingSaAtt->method('getRelatedId')->willReturn(null);
        $pendingSaAtt->method('has')->willReturn(false);

        $this->assertFalse(
            $checker->checkEntityRead($regularAdmin, $pendingSaAtt, $allScopeData),
            'QA [07:45] HIGH-1c: Regular admin must NOT read SuperAdmin unbound pending Attachment upload.'
        );
        $this->assertFalse(
            $checker->checkEntityDelete($regularAdmin, $pendingSaAtt, $allScopeData),
            'QA [07:45] HIGH-1c: Regular admin must NOT delete SuperAdmin unbound pending Attachment upload.'
        );

        // Positive control: Regular admin CAN read/delete own unbound pending upload (fully hydrated).
        $pendingOwnAtt = $this->createMock(Attachment::class);
        $pendingOwnAtt->method('getId')->willReturn('att-own-pending');
        $pendingOwnAtt->method('hasId')->willReturn(true);
        $pendingOwnAtt->method('getParentType')->willReturn(Note::ENTITY_TYPE);
        $pendingOwnAtt->method('getParentId')->willReturn(null);
        $pendingOwnAtt->method('has')->willReturn(true);
        $pendingOwnAtt->method('get')->willReturnCallback(static fn (string $a): mixed => $a === 'createdById' ? 'admin-reg' : null);
        $this->assertTrue($checker->checkEntityRead($regularAdmin, $pendingOwnAtt, $allScopeData));
        $this->assertTrue($checker->checkEntityDelete($regularAdmin, $pendingOwnAtt, $allScopeData));

        // 1d. QA HIGH-1d: Dual-linked companyLogo bypass (parentType=Note(SA) + relatedType=Settings/companyLogo) must be DENIED in BOTH Acl and AclPortal!
        $dualLogoAtt = $this->createMock(Attachment::class);
        $dualLogoAtt->method('getParentType')->willReturn(Note::ENTITY_TYPE);
        $dualLogoAtt->method('getParentId')->willReturn('note-sa-self');
        $dualLogoAtt->method('getRelatedType')->willReturn(Settings::ENTITY_TYPE);
        $dualLogoAtt->method('getRelatedId')->willReturn('1');
        $dualLogoAtt->method('getTargetField')->willReturn(Settings::FIELD_COMPANY_LOGO);

        $this->assertFalse(
            $checker->checkEntityRead($regularUser, $dualLogoAtt, $allScopeData),
            'QA [07:45] HIGH-1d: Dual-linked companyLogo Attachment with Note parent must NOT bypass Acl\\Attachment\\AccessChecker.'
        );

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->method('tryCheck')->willReturn(false);
        $portalChecker = new PortalAttachmentAccessChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $portalAclManager,
            $em,
            $this->createMock(StreamService::class)
        );
        $portalChecker->setMetadata($this->createMock(Metadata::class));

        $this->assertFalse(
            $portalChecker->checkEntityRead($portalUser, $dualLogoAtt, $allScopeData),
            'QA [07:45] HIGH-1d: Dual-linked companyLogo Attachment with Note parent must NOT bypass AclPortal\\Attachment\\AccessChecker.'
        );

        // Positive control: legitimate Settings-only companyLogo still returns true for both internal and portal users.
        $pureLogoAtt = $this->createMock(Attachment::class);
        $pureLogoAtt->method('getParentType')->willReturn(null);
        $pureLogoAtt->method('getParentId')->willReturn(null);
        $pureLogoAtt->method('getRelatedType')->willReturn(Settings::ENTITY_TYPE);
        $pureLogoAtt->method('getRelatedId')->willReturn('1');
        $pureLogoAtt->method('getTargetField')->willReturn(Settings::FIELD_COMPANY_LOGO);
        $this->assertTrue($checker->checkEntityRead($regularUser, $pureLogoAtt, $allScopeData));
        $this->assertTrue($portalChecker->checkEntityRead($portalUser, $pureLogoAtt, $allScopeData));
    }

    public function testAttachmentServiceFindFiltersOutSuperAdminPrivateAttachmentsForRegularAdmin(): void
    {
        $recordDefsJson = (string) file_get_contents('application/Espo/Resources/metadata/recordDefs/Attachment.json');
        $recordDefs = json_decode($recordDefsJson, true, 512, JSON_THROW_ON_ERROR);
        $mandatory = $recordDefs['mandatoryAttributeList'] ?? [];

        foreach (['parentId', 'parentType', 'relatedId', 'relatedType', 'field', 'role', 'createdById'] as $attr) {
            $this->assertContains(
                $attr,
                $mandatory,
                "QA [07:45] HIGH-1b: recordDefs/Attachment.json mandatoryAttributeList must contain '$attr'."
            );
        }

        $regularAdmin = $this->createMock(User::class);
        (new ReflectionProperty(BaseEntity::class, 'entityType'))->setValue($regularAdmin, User::ENTITY_TYPE);
        $regularAdmin->method('getId')->willReturn('admin-reg');
        $regularAdmin->method('isSuperAdmin')->willReturn(false);
        $regularAdmin->method('isEffectiveAdmin')->willReturn(true);
        $regularAdmin->method('isPortal')->willReturn(false);

        $attDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::FOREIGN_TYPE],
                'relatedId' => ['type' => Entity::FOREIGN_ID],
                'relatedType' => ['type' => Entity::FOREIGN_TYPE],
                'field' => ['type' => Entity::VARCHAR],
                'role' => ['type' => Entity::VARCHAR],
                'createdById' => ['type' => Entity::FOREIGN_ID],
            ],
        ];

        $saAtt = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $saAtt->set([Attribute::ID => 'att-sa-1', 'name' => 'secret.pdf', 'parentType' => Note::ENTITY_TYPE, 'parentId' => 'note-sa']);
        $regAtt1 = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $regAtt1->set([Attribute::ID => 'att-reg-1', 'name' => 'public1.pdf', 'parentType' => Note::ENTITY_TYPE, 'parentId' => 'note-reg-1']);
        $regAtt2 = new Attachment(Attachment::ENTITY_TYPE, $attDefs);
        $regAtt2->set([Attribute::ID => 'att-reg-2', 'name' => 'public2.pdf', 'parentType' => Note::ENTITY_TYPE, 'parentId' => 'note-reg-2']);

        $allRows = [$saAtt, $regAtt1, $regAtt2];

        $repoSb = $this->createMock(RDBSelectBuilder::class);
        $repoSb->method('find')->willReturn(new EntityCollection($allRows, Attachment::ENTITY_TYPE));
        $repoSb->method('count')->willReturn(count($allRows));

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturn($repoSb);

        $tx = $this->createMock(\Espo\ORM\TransactionManager::class);
        $tx->method('getLevel')->willReturn(0);
        $tx->method('run')->willReturnCallback(static fn (\Closure $fn) => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepository')->with(Attachment::ENTITY_TYPE)->willReturn($repo);
        $em->method('getTransactionManager')->willReturn($tx);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('checkEntityRead')->willReturnCallback(
            static fn (Entity $e): bool => $e->getId() !== 'att-sa-1'
        );

        $capturedSelects = [];
        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->method('from')->willReturnSelf();
        $coreSelectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $coreSelectBuilder->method('withSearchParams')->willReturnCallback(
            static function (SearchParams $sp) use (&$capturedSelects, $coreSelectBuilder): CoreSelectBuilder {
                $capturedSelects[] = $sp->getSelect();

                return $coreSelectBuilder;
            }
        );
        $coreSelectBuilder->method('withAdditionalApplierClassNameList')->willReturnSelf();
        $coreSelectBuilder->method('build')->willReturn(Select::fromRaw(['from' => Attachment::ENTITY_TYPE]));
        $coreSelectBuilder->method('buildQueryBuilder')->willReturn(SelectBuilder::create()->from(Attachment::ENTITY_TYPE));

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($coreSelectBuilder);

        $applierProvider = $this->createMock(ApplierClassNameListProvider::class);
        $applierProvider->method('get')->willReturn([]);

        $listLoadProcessor = $this->createMock(ListLoadProcessor::class);

        $filterProvider = $this->createMock(FilterProvider::class);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturnCallback(
            static fn (string $cls): object => match ($cls) {
                SelectBuilderFactory::class => $selectBuilderFactory,
                ListLoadProcessor::class => $listLoadProcessor,
                FilterProvider::class => $filterProvider,
                default => throw new \RuntimeException("Unexpected createWithBinding($cls)"),
            }
        );
        $injectableFactory->method('create')->willReturnCallback(
            static fn (string $cls): object => match ($cls) {
                ApplierClassNameListProvider::class => $applierProvider,
                default => throw new \RuntimeException("Unexpected create($cls)"),
            }
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static fn (array|string $path, mixed $d = null): mixed => $d);

        $refAttSvc = new ReflectionClass(AttachmentRecordService::class);
        /** @var AttachmentRecordService $service */
        $service = $refAttSvc->newInstanceWithoutConstructor();
        $refAttSvc->getProperty('entityType')->setValue($service, Attachment::ENTITY_TYPE);
        $service->setEntityManager($em);
        $service->setUser($regularAdmin);
        $service->setAcl($acl);
        $service->setMetadata($metadata);
        $service->setInjectableFactory($injectableFactory);
        $service->setConfig($this->createMock(Config::class));

        $result = $service->find(SearchParams::create()->withMaxSize(10)->withSelect(['id', 'name']));
        $returnedIds = [];

        foreach ($result->getCollection() as $item) {
            $returnedIds[] = $item->getId();
        }

        $this->assertSame(
            ['att-reg-1', 'att-reg-2'],
            $returnedIds,
            'QA [07:45] HIGH-1b: Attachment::find() for regular admin must filter out SuperAdmin private attachments via checkEntityRead().'
        );
        $this->assertSame(
            2,
            $result->getTotal(),
            'QA [07:45] HIGH-1b: Attachment::find() total must count only readable attachments without leaking hidden SuperAdmin count.'
        );

        // R2 Blocker #1: withSelect(['*']) must remain ['*'] (never rewritten to ['*', 'id', ...] which breaks Select\Applier!).
        $capturedSelects = [];
        $wildcardResult = $service->find(SearchParams::create()->withMaxSize(10)->withSelect(['*']));
        $this->assertSame(2, $wildcardResult->getTotal());
        $this->assertSame(
            [['*']],
            $capturedSelects,
            'R2 Blocker #1: Attachment::find() with withSelect(["*"]) must preserve ["*"] verbatim so Select\\Applier does not drop non-ACL columns.'
        );
    }

    public function testNoteAccessCheckerCanRegularAdminModifyNoteReloadsUnhydratedTypeAndTargetType(): void
    {
        $regularAdmin = $this->createMock(User::class);
        (new ReflectionProperty(BaseEntity::class, 'entityType'))->setValue($regularAdmin, User::ENTITY_TYPE);
        $regularAdmin->method('getId')->willReturn('admin-reg');
        $regularAdmin->method('isSuperAdmin')->willReturn(false);
        $regularAdmin->method('isEffectiveAdmin')->willReturn(true);
        $regularAdmin->method('isPortal')->willReturn(false);

        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('user-reg');
        $regularUser->method('isSuperAdmin')->willReturn(false);
        $regularUser->method('isSystem')->willReturn(false);

        $superAdmin = $this->createMock(User::class);
        $superAdmin->method('getId')->willReturn('admin-super');
        $superAdmin->method('isSuperAdmin')->willReturn(true);
        $superAdmin->method('isSystem')->willReturn(false);

        // Full DB Note is parentless POST with TARGET_USERS targeting [admin-reg, admin-super].
        $dbNote = $this->createMock(Note::class);
        $dbNote->method('getId')->willReturn('note-partial-target');
        $dbNote->method('hasId')->willReturn(true);
        $dbNote->method('getType')->willReturn(Note::TYPE_POST);
        $dbNote->method('getTargetType')->willReturn(Note::TARGET_USERS);
        $dbNote->method('getParentId')->willReturn(null);
        $dbNote->method('getParentType')->willReturn(null);
        $dbNote->method('getCreatedById')->willReturn('user-reg');
        $dbNote->method('getLinkMultipleIdList')->with('users')->willReturn(['admin-reg', 'admin-super']);
        $dbNote->method('getData')->willReturn((object) []);
        $dbNote->method('has')->willReturn(true);

        // Partial in-memory Note passed to checkEntityEdit/Delete: createdById='user-reg', targetType='users',
        // but type is UNHYDRATED (null, has('type') === false)!
        $partialNote = $this->createMock(Note::class);
        $partialNote->method('getId')->willReturn('note-partial-target');
        $partialNote->method('hasId')->willReturn(true);
        $partialNote->method('getType')->willReturn(null);
        $partialNote->method('getTargetType')->willReturn(Note::TARGET_USERS);
        $partialNote->method('getParentId')->willReturn(null);
        $partialNote->method('getParentType')->willReturn(null);
        $partialNote->method('getCreatedById')->willReturn('user-reg');
        $partialNote->method('getLinkMultipleIdList')->with('users')->willReturn(['admin-reg', 'admin-super']);
        $partialNote->method('getData')->willReturn((object) []);
        $partialNote->method('has')->willReturnCallback(static fn (string $a): bool => $a !== Note::FIELD_TYPE);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturnCallback(function (): PDOStatement {
            $sth = $this->createMock(PDOStatement::class);
            $sth->method('fetch')->willReturnOnConsecutiveCalls(['admin-reg'], ['admin-super'], false);

            return $sth;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [Note::ENTITY_TYPE, 'note-partial-target'] => $dbNote,
                [User::ENTITY_TYPE, 'user-reg'] => $regularUser,
                [User::ENTITY_TYPE, 'admin-super'] => $superAdmin,
                default => null,
            }
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturnCallback(
            static fn (User $u, Entity|string $target): bool => !($target instanceof User && $target->isSuperAdmin())
        );

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityEdit')->willReturn(true);
        $defaultChecker->method('checkEntityDelete')->willReturn(true);

        $checker = new NoteAccessChecker($defaultChecker, $aclManager, $em, $this->createMock(Config::class));
        $checker->setMetadata($this->createMock(Metadata::class));

        $canModify = new ReflectionMethod(NoteAccessChecker::class, 'canRegularAdminModifyNote');
        // Directly test canRegularAdminModifyNote on partialNote where type is unhydrated (and checkEntityRead would see dbNote).
        $allData = ScopeData::fromRaw((object) ['read' => Table::LEVEL_ALL, 'edit' => Table::LEVEL_ALL, 'delete' => Table::LEVEL_ALL]);

        // Also test partial Note where type=POST and targetType is UNHYDRATED (null) with DB row missing -> must fail closed!
        $unhydratedTargetNote = $this->createMock(Note::class);
        $unhydratedTargetNote->method('getId')->willReturn('note-missing-db');
        $unhydratedTargetNote->method('hasId')->willReturn(true);
        $unhydratedTargetNote->method('getType')->willReturn(Note::TYPE_POST);
        $unhydratedTargetNote->method('getTargetType')->willReturn(null);
        $unhydratedTargetNote->method('getParentId')->willReturn(null);
        $unhydratedTargetNote->method('getParentType')->willReturn(null);
        $unhydratedTargetNote->method('getCreatedById')->willReturn('user-reg');
        $unhydratedTargetNote->method('getData')->willReturn((object) []);
        $unhydratedTargetNote->method('has')->willReturnCallback(static fn (string $a): bool => $a !== 'targetType');

        // Note with type=POST, createdById='admin-reg' (passes checkEntityRead via creatorId===user->getId()!),
        // targetType=null (unhydrated) pointing to DB note with TARGET_USERS targeting SuperAdmin:
        $ownCreatorPartialNote = $this->createMock(Note::class);
        $ownCreatorPartialNote->method('getId')->willReturn('note-partial-target');
        $ownCreatorPartialNote->method('hasId')->willReturn(true);
        $ownCreatorPartialNote->method('getType')->willReturn(Note::TYPE_POST);
        $ownCreatorPartialNote->method('getTargetType')->willReturn(null);
        $ownCreatorPartialNote->method('getParentId')->willReturn(null);
        $ownCreatorPartialNote->method('getParentType')->willReturn(null);
        $ownCreatorPartialNote->method('getCreatedById')->willReturn('admin-reg');
        $ownCreatorPartialNote->method('getData')->willReturn((object) []);
        $ownCreatorPartialNote->method('has')->willReturnCallback(static fn (string $a): bool => $a !== 'targetType');

        $this->assertFalse(
            $canModify->invoke($checker, $regularAdmin, $ownCreatorPartialNote, $allData),
            'Auditor ffc197df #4: canRegularAdminModifyNote() must reload unhydrated targetType from DB and reject TARGET_USERS with SuperAdmin.'
        );
        $this->assertFalse(
            $checker->checkEntityEdit($regularAdmin, $ownCreatorPartialNote, $allData),
            'Auditor ffc197df #4: checkEntityEdit() must reject partially hydrated parentless Note targeting SuperAdmin.'
        );
        $this->assertFalse(
            $canModify->invoke($checker, $regularAdmin, $unhydratedTargetNote, $allData),
            'Auditor ffc197df #4: canRegularAdminModifyNote() must fail closed when targetType remains unhydrated/null on parentless POST.'
        );
    }

    public function testNotificationRecordServiceKeepsMeetingCallMassEmailGroupedAndRoutesNonAllPhpOnlyScopes(): void
    {
        $regularAdmin = $this->createMock(User::class);
        (new ReflectionProperty(BaseEntity::class, 'entityType'))->setValue($regularAdmin, User::ENTITY_TYPE);
        $regularAdmin->method('getId')->willReturn('admin-reg');
        $regularAdmin->method('isSuperAdmin')->willReturn(false);
        $regularAdmin->method('isEffectiveAdmin')->willReturn(true);
        $regularAdmin->method('isPortal')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('check')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(true);
        $acl->method('getLevel')->willReturnCallback(static fn (string $scope, string $action): string => match ($scope) {
            'Meeting', 'Call', 'MassEmail', 'CustomPhpAllScope' => Table::LEVEL_ALL,
            'CustomPhpTeamScope' => Table::LEVEL_TEAM,
            default => Table::LEVEL_NO,
        });

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (array|string $path, mixed $default = null): mixed {
            if ($path === 'scopes') {
                return [
                    'Meeting' => ['entity' => true],
                    'Call' => ['entity' => true],
                    'MassEmail' => ['entity' => true],
                    'CustomPhpAllScope' => ['entity' => true],
                    'CustomPhpTeamScope' => ['entity' => true],
                ];
            }
            if ($path === ['aclDefs', 'Meeting', 'accessCheckerClassName']) {
                return 'Espo\\Modules\\Crm\\Classes\\Acl\\Meeting\\AccessChecker';
            }
            if ($path === ['aclDefs', 'Call', 'accessCheckerClassName']) {
                return 'Espo\\Modules\\Crm\\Classes\\Acl\\Call\\AccessChecker';
            }
            if ($path === ['aclDefs', 'MassEmail', 'accessCheckerClassName']) {
                return 'Espo\\Modules\\Crm\\Classes\\Acl\\MassEmail\\AccessChecker';
            }
            if ($path === ['aclDefs', 'CustomPhpAllScope', 'accessCheckerClassName']) {
                return 'Espo\\Custom\\Acl\\CustomPhpAllScope\\AccessChecker';
            }
            if ($path === ['aclDefs', 'CustomPhpTeamScope', 'accessCheckerClassName']) {
                return 'Espo\\Custom\\Acl\\CustomPhpTeamScope\\AccessChecker';
            }
            if (
                $path === ['selectDefs', 'Meeting', 'accessControlFilterClassNameMap'] ||
                $path === ['selectDefs', 'Call', 'accessControlFilterClassNameMap'] ||
                $path === ['selectDefs', 'MassEmail', 'accessControlFilterClassNameMap']
            ) {
                return ['onlyOwn' => 'OnlyOwn', 'onlyTeam' => 'OnlyTeam'];
            }

            return $default;
        });

        $svc = $this->createNotificationService($acl, $metadata, $regularAdmin);
        $getPhpOnly = new ReflectionMethod(NotificationRecordService::class, 'getPhpOnlyRestrictedScopes');
        $phpOnly = $getPhpOnly->invoke($svc, $regularAdmin);

        $this->assertNotContains(
            'Meeting',
            $phpOnly,
            'QA [07:45] MEDIUM-1: Meeting at LEVEL_ALL must remain in SQL notification grouping (not kicked to Rest).'
        );
        $this->assertNotContains(
            'Call',
            $phpOnly,
            'QA [07:45] MEDIUM-1: Call at LEVEL_ALL must remain in SQL notification grouping (not kicked to Rest).'
        );
        $this->assertNotContains(
            'MassEmail',
            $phpOnly,
            'QA [07:45] MEDIUM-1: MassEmail at LEVEL_ALL must remain in SQL notification grouping (not kicked to Rest).'
        );
        $this->assertContains('CustomPhpAllScope', $phpOnly);
        $this->assertContains(
            'CustomPhpTeamScope',
            $phpOnly,
            'Auditor ffc197df #5: Custom PHP AccessChecker scope at LEVEL_TEAM without onlyTeam SQL filter must route to Rest.'
        );

        // R1 Blocker #3: Custom AccessChecker override on Meeting MUST route Meeting to Rest (never skip by scope name alone!).
        $overrideMetadata = $this->createMock(Metadata::class);
        $overrideMetadata->method('get')->willReturnCallback(static function (array|string $path, mixed $default = null): mixed {
            if ($path === 'scopes') {
                return ['Meeting' => ['entity' => true]];
            }
            if ($path === ['aclDefs', 'Meeting', 'accessCheckerClassName']) {
                return 'Espo\\Custom\\Classes\\Acl\\Meeting\\StrictAccessChecker';
            }
            if ($path === ['selectDefs', 'Meeting', 'accessControlFilterClassNameMap']) {
                return ['onlyOwn' => 'OnlyOwn', 'onlyTeam' => 'OnlyTeam'];
            }

            return $default;
        });
        $svcOverride = $this->createNotificationService($acl, $overrideMetadata, $regularAdmin);
        $this->assertContains(
            'Meeting',
            $getPhpOnly->invoke($svcOverride, $regularAdmin),
            'R1 Blocker #3: Extension overriding Meeting accessCheckerClassName without all/mandatory SQL filter must route Meeting to Rest.'
        );
    }

    public function testNotificationShouldPartitionUnsafeEmailNoteDataAndGlobalRecordServiceNarrowToSuperAdmin(): void
    {
        $regularAdmin = $this->createMock(User::class);
        (new ReflectionProperty(BaseEntity::class, 'entityType'))->setValue($regularAdmin, User::ENTITY_TYPE);
        $regularAdmin->method('getId')->willReturn('admin-reg');
        $regularAdmin->method('isSuperAdmin')->willReturn(false);
        $regularAdmin->method('isEffectiveAdmin')->willReturn(true);
        $regularAdmin->method('isPortal')->willReturn(false);

        $superAdmin = $this->createMock(User::class);
        $superAdmin->method('getId')->willReturn('admin-super');
        $superAdmin->method('isSuperAdmin')->willReturn(true);
        $superAdmin->method('isEffectiveAdmin')->willReturn(true);
        $superAdmin->method('isPortal')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('check')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(true);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getEntityById')->willReturn(null);
        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturn(true);
        $defs->method('getEntity')->willReturn(EntityDefs::fromRaw(['skipRebuild' => false], Email::ENTITY_TYPE));
        $em->method('getDefs')->willReturn($defs);

        $svc = $this->createNotificationService($acl, $this->createMock(Metadata::class), $regularAdmin, $em);
        $shouldPartition = new ReflectionMethod(NotificationRecordService::class, 'shouldPartitionUnsafeEmailNoteData');

        $this->assertTrue(
            $shouldPartition->invoke($svc, $regularAdmin),
            'QA [07:45] MEDIUM-2: Regular non-super admin must partition unsafe email Note data (not bypass to false).'
        );
        $this->assertFalse(
            $shouldPartition->invoke($svc, $superAdmin),
            'SuperAdmin fast-path in shouldPartitionUnsafeEmailNoteData() remains false.'
        );

        // GlobalRecordService::checkRelatedAccess() must also deny regular admin on Note with deleted/missing data->emailId!
        $emailBackedNote = $this->createMock(Note::class);
        $emailBackedNote->method('getType')->willReturn(Note::TYPE_POST);
        $emailBackedNote->method('getRelatedType')->willReturn(null);
        $emailBackedNote->method('getRelatedId')->willReturn(null);
        $emailBackedNote->method('getData')->willReturn((object) ['emailId' => 'deleted-email-1']);

        $refGlobal = new ReflectionClass(GlobalRecordService::class);
        $globalSvc = $refGlobal->newInstanceWithoutConstructor();
        $setProp = static function (object $obj, string $prop, mixed $val) use ($refGlobal): void {
            $p = $refGlobal->getProperty($prop);
            $p->setValue($obj, $val);
        };
        $setProp($globalSvc, 'user', $regularAdmin);
        $setProp($globalSvc, 'acl', $acl);
        $setProp($globalSvc, 'entityManager', $em);
        $setProp($globalSvc, 'metadata', $this->createMock(Metadata::class));

        $checkRelated = new ReflectionMethod(GlobalRecordService::class, 'checkRelatedAccess');
        $this->assertFalse(
            $checkRelated->invoke($globalSvc, $emailBackedNote),
            'Auditor ffc197df follow-up: GlobalRecordService::checkRelatedAccess() must deny regular admin when data->emailId points to deleted/missing Email.'
        );

        $setProp($globalSvc, 'user', $superAdmin);
        $this->assertTrue($checkRelated->invoke($globalSvc, $emailBackedNote));
    }

    public function testNotificationBuildNoteParentAclGuardPreservesBooleanAclScopesAndExcludesPhpOnlyScopes(): void
    {
        $regularAdmin = $this->createMock(User::class);
        (new ReflectionProperty(BaseEntity::class, 'entityType'))->setValue($regularAdmin, User::ENTITY_TYPE);
        $regularAdmin->method('getId')->willReturn('admin-reg');
        $regularAdmin->method('isSuperAdmin')->willReturn(false);
        $regularAdmin->method('isEffectiveAdmin')->willReturn(true);
        $regularAdmin->method('isPortal')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('check')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(true);
        $acl->method('checkAdmin')->willReturn(true);
        // Simulate DefaultTable::applyHighest(): boolean ACL scopes ('Import', 'Webhook') return LEVEL_NO for getLevel(READ)
        // even though checkScope(READ) === true!
        $acl->method('getLevel')->willReturnCallback(static fn (string $scope, string $action): string => match ($scope) {
            'Import', 'Webhook' => Table::LEVEL_NO,
            'CustomPhpAllScope', 'Account' => Table::LEVEL_ALL,
            default => Table::LEVEL_NO,
        });

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(static function (array|string $path, mixed $default = null): mixed {
            if ($path === 'scopes') {
                return [
                    'Import' => ['entity' => true, 'acl' => 'boolean'],
                    'Webhook' => ['entity' => true, 'acl' => 'boolean'],
                    'CustomPhpAllScope' => ['entity' => true, 'acl' => true],
                    'Account' => ['entity' => true, 'acl' => true, 'stream' => true],
                ];
            }
            if ($path === ['selectDefs', 'Import', 'accessControlFilterResolverClassName']) {
                return 'Espo\\Core\\Select\\AccessControl\\FilterResolvers\\Bypass';
            }
            if ($path === ['selectDefs', 'Webhook', 'accessControlFilterResolverClassName']) {
                return 'Espo\\Core\\Select\\AccessControl\\FilterResolvers\\Bypass';
            }
            if ($path === ['aclDefs', 'CustomPhpAllScope', 'accessCheckerClassName']) {
                return 'Espo\\Custom\\Acl\\CustomPhpAllScope\\AccessChecker';
            }

            return $default;
        });

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);

        $builtSubQueriesFor = [];
        $selectBuilder = $this->createMock(CoreSelectBuilder::class);
        $selectBuilder->method('from')->willReturnCallback(static function (string $s) use (&$builtSubQueriesFor, $selectBuilder): CoreSelectBuilder {
            $builtSubQueriesFor[] = $s;

            return $selectBuilder;
        });
        $selectBuilder->method('forUser')->willReturnSelf();
        $selectBuilder->method('withStrictAccessControl')->willReturnSelf();
        $selectBuilder->method('buildQueryBuilder')->willReturnCallback(
            static function () use (&$builtSubQueriesFor): SelectBuilder {
                $last = $builtSubQueriesFor[count($builtSubQueriesFor) - 1] ?? 'Account';

                return SelectBuilder::create()->from($last);
            }
        );

        $selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);
        $selectBuilderFactory->method('create')->willReturn($selectBuilder);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')->willReturn($selectBuilderFactory);

        $svc = $this->createNotificationService($acl, $metadata, $regularAdmin, $em, $injectableFactory, $selectBuilderFactory);
        $buildGuard = new ReflectionMethod(NotificationRecordService::class, 'buildNoteParentAclGuard');
        $guard = $buildGuard->invoke($svc, $regularAdmin);

        $this->assertInstanceOf(WhereItem::class, $guard);
        $this->assertContains(
            'Import',
            $builtSubQueriesFor,
            'QA [07:45] MEDIUM-3: Boolean-ACL scope Import (canReadScope=true, getLevel=LEVEL_NO) must NOT be silently dropped in buildNoteParentAclGuard() Branch 2.'
        );
        $this->assertContains(
            'Webhook',
            $builtSubQueriesFor,
            'QA [07:45] MEDIUM-3: Boolean-ACL scope Webhook must NOT be silently dropped in buildNoteParentAclGuard() Branch 2.'
        );
        $this->assertNotContains(
            'CustomPhpAllScope',
            $builtSubQueriesFor,
            'Auditor ffc197df #1: PHP-only AccessChecker scopes routed to Rest must NOT also be matched by Branch 2 SQL parent guard.'
        );
    }

    public function testUserClearAclCacheAfterSaveClearsBothScopesWhenPreSaveTypeIsNullAndReloadedIsPortal(): void
    {
        $userDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                User::FIELD_TYPE => ['type' => Entity::VARCHAR],
                User::FIELD_IS_ACTIVE => ['type' => Entity::BOOL],
                'contactId' => ['type' => Entity::FOREIGN_ID],
            ],
        ];

        $clearedTypes = [];
        $clearer = $this->createMock(AclCacheClearer::class);
        $clearer->method('clearForUser')->willReturnCallback(static function (User $u) use (&$clearedTypes): void {
            $clearedTypes[] = $u->isPortal() ? 'portal' : 'internal';
        });

        $afterCommitCbs = [];
        $tx = $this->createMock(TransactionManager::class);
        $tx->method('getLevel')->willReturn(1);
        $tx->method('addAfterCommitCallback')->willReturnCallback(static function (Closure $cb) use (&$afterCommitCbs): void {
            $afterCommitCbs[] = $cb;
        });

        $ormHelper = $this->createMock(OrmHelper::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);

        // Post-commit DB row is a 'portal' user.
        $reloadedPortal = new User(User::ENTITY_TYPE, $userDefs, $em, $ormHelper);
        $reloadedPortal->set([Attribute::ID => 'u-null-to-portal', User::FIELD_TYPE => User::TYPE_PORTAL]);
        $reloadedPortal->setAsFetched();

        $em->method('getEntityById')->with(User::ENTITY_TYPE, 'u-null-to-portal')->willReturn($reloadedPortal);

        // Pre-save stub entity has type changed to null (so $entity->isPortal() === false & $capturedSnapshot === null).
        $stubUser = new User(User::ENTITY_TYPE, $userDefs, $em, $ormHelper);
        $stubUser->set(Attribute::ID, 'u-null-to-portal');
        $stubUser->setAsNotNew();
        $stubUser->set(User::FIELD_TYPE, null);

        $hook = new UserClearAclCache($clearer, $this->createMock(DataManager::class));
        $hook->setEntityManager($em);
        $hook->afterSave($stubUser, SaveOptions::fromAssoc([]));

        foreach ($afterCommitCbs as $cb) {
            $cb();
        }

        $this->assertContains(
            'portal',
            $clearedTypes,
            'Auditor ffc197df #6: Portal ACL cache must be cleared.'
        );
        $this->assertContains(
            'internal',
            $clearedTypes,
            'Auditor ffc197df #6: Internal ACL cache must ALSO be cleared when pre-save type is null and post-commit reload is portal (not portal twice!).'
        );
    }

    private function createNotificationService(
        Acl $acl,
        Metadata $metadata,
        User $user,
        ?EntityManager $em = null,
        ?InjectableFactory $injectableFactory = null,
        ?SelectBuilderFactory $selectBuilderFactory = null
    ): NotificationRecordService {
        $ref = new ReflectionClass(NotificationRecordService::class);
        $svc = $ref->newInstanceWithoutConstructor();

        $set = static function (string $prop, mixed $val) use ($ref, $svc): void {
            $c = $ref;

            while ($c !== false && !$c->hasProperty($prop)) {
                $c = $c->getParentClass();
            }

            if ($c !== false) {
                $p = $c->getProperty($prop);
                $p->setValue($svc, $val);
            }
        };

        $set('acl', $acl);
        $set('metadata', $metadata);
        $set('user', $user);
        $set('entityManager', $em ?? $this->createMock(EntityManager::class));
        $set('injectableFactory', $injectableFactory ?? $this->createMock(InjectableFactory::class));
        $set('selectBuilderFactory', $selectBuilderFactory ?? $this->createMock(SelectBuilderFactory::class));

        return $svc;
    }
}
