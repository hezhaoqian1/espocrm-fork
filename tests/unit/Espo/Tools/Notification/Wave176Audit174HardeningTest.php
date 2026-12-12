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

namespace tests\unit\Espo\Tools\Notification;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\MassNotePreparator;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService\Helper as StreamHelper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use Espo\Tools\Stream\UserRecordService;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Tools\User\PreferencesProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use stdClass;

/**
 * Wave #176: Closure of all 3 verified defects found by post-push strict audit of Wave #174 (8bb9e94a61).
 */
class Wave176Audit174HardeningTest extends TestCase
{
    /**
     * @param array<string, mixed> $attrs
     */
    private function makeNoteMock(string $id, string $type, array $attrs = []): Note
    {
        $note = $this->createMock(Note::class);
        $note->method('getId')->willReturn($id);
        $note->method('getType')->willReturn($type);
        $note->method('getParentType')->willReturn($attrs['parentType'] ?? null);
        $note->method('getParentId')->willReturn($attrs['parentId'] ?? null);
        $note->method('getRelatedType')->willReturn($attrs['relatedType'] ?? null);
        $note->method('getRelatedId')->willReturn($attrs['relatedId'] ?? null);
        $note->method('isInternal')->willReturn((bool) ($attrs['isInternal'] ?? false));
        $note->method('getData')->willReturn($attrs['data'] ?? new stdClass());

        return $note;
    }

    /**
     * Defect 1 [HIGH — Notification\RecordService::getPhpOnlyRestrictedScopes]:
     * 1a. Portal ACL must inspect portalAccessControlFilterResolverClassName (NOT CRM
     *     accessControlFilterResolverClassName) and portalAll (NOT CRM onlyOwn/all).
     * 1b. Boolean CRM scope (level === LEVEL_NO, checkScope === true -> DefaultFilterResolver 'all')
     *     with only non-'all' keys in accessControlFilterClassNameMap (e.g. onlyOwn/onlyTeam) and a
     *     custom accessCheckerClassName MUST be included in phpOnlyRestrictedScopes.
     */
    public function testDefect1GetPhpOnlyRestrictedScopesRespectsPortalResolverAndExactAllFilterKey(): void
    {
        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static function (string|array $path, mixed $default = null): mixed {
            if ($path === 'scopes') {
                return [
                    'PortalWithCrmSql' => ['entity' => true, 'object' => false],
                    'PortalWithPortalResolver' => ['entity' => true, 'object' => false],
                    'PortalWithPortalAllMap' => ['entity' => true, 'object' => false],
                    'CrmBoolOnlyOwnMap' => ['entity' => true, 'object' => false],
                    'CrmBoolAllMap' => ['entity' => true, 'object' => false],
                ];
            }
            if ($path === ['selectDefs', 'PortalWithCrmSql', 'accessControlFilterResolverClassName']) {
                return 'Custom\\CrmOnlyResolver';
            }
            if ($path === ['selectDefs', 'PortalWithCrmSql', 'accessControlFilterClassNameMap']) {
                return ['onlyOwn' => 'Custom\\CrmOnlyOwn', 'all' => 'Custom\\CrmAll'];
            }
            if ($path === ['aclDefs', 'PortalWithCrmSql', 'portalAccessCheckerClassName']) {
                return 'Custom\\PortalPhpChecker';
            }
            if ($path === ['selectDefs', 'PortalWithPortalResolver', 'portalAccessControlFilterResolverClassName']) {
                return 'Custom\\PortalResolver';
            }
            if ($path === ['aclDefs', 'PortalWithPortalResolver', 'portalAccessCheckerClassName']) {
                return 'Custom\\PortalPhpChecker';
            }
            if ($path === ['selectDefs', 'PortalWithPortalAllMap', 'accessControlFilterClassNameMap']) {
                return ['portalAll' => 'Custom\\PortalAllFilter'];
            }
            if ($path === ['aclDefs', 'PortalWithPortalAllMap', 'portalAccessCheckerClassName']) {
                return 'Custom\\PortalPhpChecker';
            }
            if ($path === ['selectDefs', 'CrmBoolOnlyOwnMap', 'accessControlFilterClassNameMap']) {
                return ['onlyOwn' => 'Custom\\OnlyOwnFilter', 'onlyTeam' => 'Custom\\OnlyTeamFilter'];
            }
            if ($path === ['aclDefs', 'CrmBoolOnlyOwnMap', 'accessCheckerClassName']) {
                return 'Custom\\CrmPhpChecker';
            }
            if ($path === ['selectDefs', 'CrmBoolAllMap', 'accessControlFilterClassNameMap']) {
                return ['all' => 'Custom\\CrmAllFilter'];
            }
            if ($path === ['aclDefs', 'CrmBoolAllMap', 'accessCheckerClassName']) {
                return 'Custom\\CrmPhpChecker';
            }

            return $default;
        });

        // 1a. Portal user
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);

        $portalAcl = $this->createMock(PortalAcl::class);
        $portalAcl->method('checkAdmin')->willReturn(false);
        $portalAcl->method('checkScope')->willReturn(true);
        $portalAcl->method('getLevel')->willReturn(Table::LEVEL_NO);

        $portalSvc = new NotificationRecordService(
            $this->createMock(EntityManager::class),
            $portalAcl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $portalSvc->setUser($portalUser);

        $ref = new ReflectionMethod($portalSvc, 'getPhpOnlyRestrictedScopes');
        /** @var string[] $portalPhpOnly */
        $portalPhpOnly = $ref->invoke($portalSvc, $portalUser);

        $this->assertContains(
            'PortalWithCrmSql',
            $portalPhpOnly,
            'Defect 1a: Portal ACL must NOT treat CRM resolver or CRM all/onlyOwn filter as a Portal SQL filter.'
        );
        $this->assertNotContains(
            'PortalWithPortalResolver',
            $portalPhpOnly,
            'Defect 1a positive control: Scope with portalAccessControlFilterResolverClassName stays on SQL path.'
        );
        $this->assertNotContains(
            'PortalWithPortalAllMap',
            $portalPhpOnly,
            'Defect 1a positive control: Scope with explicit portalAll SQL filter stays on SQL path.'
        );

        // 1b. Non-admin CRM user
        $crmUser = $this->createMock(User::class);
        $crmUser->method('getId')->willReturn('u-crm');
        $crmUser->method('isPortal')->willReturn(false);
        $crmUser->method('isEffectiveAdmin')->willReturn(false);

        $crmAcl = $this->createMock(Acl::class);
        $crmAcl->method('checkAdmin')->willReturn(false);
        $crmAcl->method('checkScope')->willReturn(true);
        $crmAcl->method('getLevel')->willReturn(Table::LEVEL_NO);

        $crmSvc = new NotificationRecordService(
            $this->createMock(EntityManager::class),
            $crmAcl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $crmSvc->setUser($crmUser);

        /** @var string[] $crmPhpOnly */
        $crmPhpOnly = $ref->invoke($crmSvc, $crmUser);

        $this->assertContains(
            'CrmBoolOnlyOwnMap',
            $crmPhpOnly,
            'Defect 1b: Boolean CRM scope with only onlyOwn/onlyTeam filters (no "all" filter) and custom accessChecker must route to PHP.'
        );
        $this->assertNotContains(
            'CrmBoolAllMap',
            $crmPhpOnly,
            'Defect 1b positive control: Boolean CRM scope with explicit "all" SQL filter stays on SQL path.'
        );
    }

    /**
     * Defect 2 [MEDIUM — Stream\UserRecordService::isAllowedForSameUserEmailDataFilter]:
     * ID-less explicit Email notes (relatedType='Email', relatedId=null, data=empty) MUST fail closed
     * for non-admin CRM users and Portal users even when Email READ=all (matching NoteAccessControl.php:499).
     */
    public function testDefect2UserRecordServiceDeniesIdlessExplicitEmailNotesForNonAdminAndPortalEvenUnderReadAll(): void
    {
        $idlessEmailNote = $this->makeNoteMock('n-idless-email', Note::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => null,
            'data' => new stdClass(),
        ]);

        // 2a. Non-admin CRM user with Email READ=all
        $crmUser = $this->createMock(User::class);
        $crmUser->method('getId')->willReturn('u-nonadmin');
        $crmUser->method('isPortal')->willReturn(false);
        $crmUser->method('isEffectiveAdmin')->willReturn(false);

        $aclAll = $this->createMock(Acl::class);
        $aclAll->method('checkAdmin')->willReturn(false);
        $aclAll->method('tryCheck')->willReturn(true);

        $crmSvc = new UserRecordService(
            $this->createMock(EntityManager::class),
            $crmUser,
            $aclAll,
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(NoteAccessControl::class),
            $this->createMock(StreamHelper::class),
            $this->createMock(QueryHelper::class),
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $ref = new ReflectionMethod($crmSvc, 'isAllowedForSameUserEmailDataFilter');
        $this->assertFalse(
            $ref->invoke($crmSvc, $idlessEmailNote, false, true, true, true, []),
            'Defect 2a: Non-admin CRM user with Email READ=all must NOT pass ID-less explicit Email note.'
        );

        // 2b. Portal user with Email READ=all
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);

        $portalSvc = new UserRecordService(
            $this->createMock(EntityManager::class),
            $portalUser,
            $aclAll,
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(NoteAccessControl::class),
            $this->createMock(StreamHelper::class),
            $this->createMock(QueryHelper::class),
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $this->assertFalse(
            $ref->invoke($portalSvc, $idlessEmailNote, true, true, true, true, []),
            'Defect 2b: Portal user with Email READ=all must NOT pass ID-less explicit Email note.'
        );

        // 2c. Effective CRM admin positive control
        $adminUser = $this->createMock(User::class);
        $adminUser->method('getId')->willReturn('u-admin');
        $adminUser->method('isPortal')->willReturn(false);
        $adminUser->method('isEffectiveAdmin')->willReturn(true);

        $aclAdmin = $this->createMock(Acl::class);
        $aclAdmin->method('checkAdmin')->willReturn(true);
        $aclAdmin->method('tryCheck')->willReturn(true);

        $adminSvc = new UserRecordService(
            $this->createMock(EntityManager::class),
            $adminUser,
            $aclAdmin,
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(NoteAccessControl::class),
            $this->createMock(StreamHelper::class),
            $this->createMock(QueryHelper::class),
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $this->assertTrue(
            $ref->invoke($adminSvc, $idlessEmailNote, false, true, true, true, []),
            'Defect 2c positive control: Effective CRM admin with Email READ=all still passes ID-less explicit Email note.'
        );
    }

    /**
     * Defect 3 [MEDIUM — Stream\UserRecordService::isAllowedForSameUserEmailDataFilter]:
     * Notes with malformed empty string parentId='' or one-sided parent half-pair (parentId non-empty,
     * parentType null/empty, or vice versa) must NOT bypass relatedType ACL check (must reject half-pairs
     * and run $acl->tryCheck($note, ACTION_READ) whenever parent is absent/empty).
     */
    public function testDefect3UserRecordServiceEnforcesAclOnEmptyStringParentIdAndRejectsHalfPairs(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-self');
        $user->method('isPortal')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);

        $readableEmail = $this->createMock(Email::class);
        $readableEmail->method('getId')->willReturn('em-ok');

        $acl = $this->createMock(Acl::class);
        $acl->method('checkAdmin')->willReturn(false);
        $acl->method('tryCheck')->willReturnCallback(
            static fn ($entity, string $action): bool => $entity === $readableEmail
        );

        $svc = new UserRecordService(
            $this->createMock(EntityManager::class),
            $user,
            $acl,
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(NoteAccessControl::class),
            $this->createMock(StreamHelper::class),
            $this->createMock(QueryHelper::class),
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $ref = new ReflectionMethod($svc, 'isAllowedForSameUserEmailDataFilter');

        // 3a. Empty string parentId='' + forbidden relatedType (no emailIds)
        $emptyParentNoEmail = $this->makeNoteMock('n-empty-parent-1', Note::TYPE_POST, [
            'parentType' => '',
            'parentId' => '',
            'relatedType' => 'Opportunity',
            'relatedId' => 'opp-secret',
            'data' => new stdClass(),
        ]);
        $this->assertFalse(
            $ref->invoke($svc, $emptyParentNoEmail, false, true, false, true, []),
            'Defect 3a: Empty string parentId="" must still enforce Note READ ACL on non-Email relatedType.'
        );

        // 3b. Empty string parentId='' + forbidden relatedType + readable data->emailId
        $emptyParentWithEmail = $this->makeNoteMock('n-empty-parent-2', Note::TYPE_POST, [
            'parentType' => null,
            'parentId' => '',
            'relatedType' => 'Opportunity',
            'relatedId' => 'opp-secret',
            'data' => (object) ['emailId' => 'em-ok'],
        ]);
        $this->assertFalse(
            $ref->invoke($svc, $emptyParentWithEmail, false, true, false, true, ['em-ok' => $readableEmail]),
            'Defect 3b: Empty string parentId="" with readable data->emailId must still enforce Note READ ACL on non-Email relatedType.'
        );

        // 3c. One-sided half-pair (parentId set, parentType null) -> MUST reject!
        $halfPairNote = $this->makeNoteMock('n-half-pair', Note::TYPE_POST, [
            'parentType' => null,
            'parentId' => 'acc-orphan',
            'relatedType' => 'Opportunity',
            'relatedId' => 'opp-secret',
            'data' => new stdClass(),
        ]);
        $this->assertFalse(
            $ref->invoke($svc, $halfPairNote, false, true, false, true, []),
            'Defect 3c: One-sided parent half-pair (parentId set without parentType) must fail closed.'
        );

        // 3d. Reverse half-pair (parentType set, parentId empty) -> MUST reject!
        $reverseHalfPairNote = $this->makeNoteMock('n-half-pair-rev', Note::TYPE_POST, [
            'parentType' => 'Account',
            'parentId' => '',
            'relatedType' => 'Opportunity',
            'relatedId' => 'opp-secret',
            'data' => new stdClass(),
        ]);
        $this->assertFalse(
            $ref->invoke($svc, $reverseHalfPairNote, false, true, false, true, []),
            'Defect 3d: Reverse parent half-pair (parentType set with empty parentId) must fail closed.'
        );

        // 3e. Valid parent positive control (parent already verified by caller query)
        $validParentNote = $this->makeNoteMock('n-valid-parent', Note::TYPE_POST, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => 'Opportunity',
            'relatedId' => 'opp-1',
            'data' => new stdClass(),
        ]);
        $this->assertTrue(
            $ref->invoke($svc, $validParentNote, false, true, false, true, []),
            'Defect 3e positive control: Note with valid parentType+parentId remains allowed in same-user filter.'
        );
    }
}
