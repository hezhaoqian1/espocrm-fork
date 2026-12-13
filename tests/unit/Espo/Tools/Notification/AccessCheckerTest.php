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

use Espo\Classes\Acl\Notification\AccessChecker as AclNotificationAccessChecker;
use Espo\Classes\AclPortal\Notification\AccessChecker as AclPortalNotificationAccessChecker;
use Espo\Classes\Record\Notification\OutputFilter as NotificationOutputFilter;
use Espo\Core\Acl\DefaultAccessChecker;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Field\Link;
use Espo\Core\Field\LinkParent;
use Espo\Core\Name\Field;
use Espo\Core\Portal\Acl\DefaultAccessChecker as PortalDefaultAccessChecker;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Notification\AccessChecker;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AccessCheckerTest extends TestCase
{
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var Metadata&MockObject */
    private Metadata $metadata;
    /** @var UserAclManagerProvider&MockObject */
    private UserAclManagerProvider $userAclManagerProvider;
    /** @var AclManager&MockObject */
    private AclManager $aclManager;

    private AccessChecker $checker;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $this->aclManager = $this->createMock(AclManager::class);

        $this->checker = new AccessChecker(
            $this->entityManager,
            $this->metadata,
            $this->userAclManagerProvider,
        );
    }

    public function testFailClosedWhenAclManagerNotAvailable(): void
    {
        $user = $this->createUserStub('u1');
        $notification = $this->createNotificationStub([
            'type' => Notification::TYPE_MESSAGE,
        ]);

        $this->userAclManagerProvider
            ->method('get')
            ->with($user)
            ->willThrowException(new NotAvailable());

        $this->assertFalse($this->checker->check($user, $notification));
        $this->assertFalse($this->checker->checkEntityRead($user, 'Account', 'a1'));
        $this->assertFalse($this->checker->checkScopeRead($user, 'Account'));
    }

    public function testNoteNotificationAllowedWhenParentAndNoteReadable(): void
    {
        $user = $this->createUserStub('u1');
        $parent = $this->createMock(Entity::class);
        $note = $this->createNoteStub('n1', parentType: 'Account', parentId: 'a1');
        $notification = $this->createNotificationStub([
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'n1',
            'relatedParentType' => 'Account',
            'relatedParentId' => 'a1',
        ]);

        $this->userAclManagerProvider->method('get')->willReturn($this->aclManager);
        $this->metadata->method('get')->with(['scopes', 'Account', 'stream'])->willReturn(true);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Note::ENTITY_TYPE, 'n1', $note],
            ['Account', 'a1', $parent],
        ]);
        $this->aclManager->method('tryCheck')->willReturnMap([
            [$user, $parent, Table::ACTION_READ, true],
            [$user, $parent, Table::ACTION_STREAM, true],
            [$user, Note::ENTITY_TYPE, Table::ACTION_READ, true],
        ]);

        $this->assertTrue($this->checker->check($user, $notification));
        $this->assertFalse($this->checker->isNoteMissing($notification));
    }

    public function testNoteNotificationDeniedWhenParentReadRevokedAndNotMarkedMissing(): void
    {
        $user = $this->createUserStub('u1');
        $parent = $this->createMock(Entity::class);
        $note = $this->createNoteStub('n1', parentType: 'Account', parentId: 'a1');
        $notification = $this->createNotificationStub([
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'n1',
        ]);

        $this->userAclManagerProvider->method('get')->willReturn($this->aclManager);
        $this->metadata->method('get')->with(['scopes', 'Account', 'stream'])->willReturn(true);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Note::ENTITY_TYPE, 'n1', $note],
            ['Account', 'a1', $parent],
        ]);
        $this->aclManager->method('tryCheck')->willReturnMap([
            [$user, $parent, Table::ACTION_READ, false],
            [$user, $parent, Table::ACTION_STREAM, true],
            [$user, $note, Table::ACTION_READ, true],
        ]);

        $this->assertFalse($this->checker->check($user, $notification));
        $this->assertFalse($this->checker->isNoteMissing($notification));
    }

    public function testNoteNotificationDeniedWhenParentStreamDisabledInMetadata(): void
    {
        $user = $this->createUserStub('u1');
        $note = $this->createNoteStub('n1', parentType: 'Role', parentId: 'r1');
        $notification = $this->createNotificationStub([
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'n1',
        ]);

        $this->userAclManagerProvider->method('get')->willReturn($this->aclManager);
        $this->metadata->method('get')->with(['scopes', 'Role', 'stream'])->willReturn(false);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Note::ENTITY_TYPE, 'n1', $note],
        ]);

        $this->assertFalse($this->checker->check($user, $notification));
    }

    public function testNoteNotificationMissingInDbReportsMissing(): void
    {
        $user = $this->createUserStub('u1');
        $notification = $this->createNotificationStub([
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'missing-note',
        ]);

        $this->userAclManagerProvider->method('get')->willReturn($this->aclManager);
        $this->entityManager->method('hasRepository')->with(Note::ENTITY_TYPE)->willReturn(true);
        $this->entityManager->method('getEntityById')->with(Note::ENTITY_TYPE, 'missing-note')->willReturn(null);

        $this->assertFalse($this->checker->check($user, $notification));
        $this->assertTrue($this->checker->isNoteMissing($notification));
    }

    public function testPortalUserDeniedInternalNote(): void
    {
        $portalUser = $this->createUserStub('pu1', isPortal: true);
        $note = $this->createNoteStub('n1', parentType: 'Case', parentId: 'c1', isInternal: true);
        $notification = $this->createNotificationStub([
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'n1',
        ]);

        $this->userAclManagerProvider->method('get')->willReturn($this->aclManager);
        $this->entityManager->method('hasRepository')->with(Note::ENTITY_TYPE)->willReturn(true);
        $this->entityManager->method('getEntityById')->with(Note::ENTITY_TYPE, 'n1')->willReturn($note);

        $this->assertFalse($this->checker->check($portalUser, $notification));
        $this->assertFalse($this->checker->isNoteMissing($notification));
    }

    public function testRemovedCustomEntityTypeFailsClosedWithoutException(): void
    {
        $user = $this->createUserStub('u1');
        $note = $this->createNoteStub(
            'n1',
            parentType: 'Account',
            parentId: 'a1',
            relatedType: 'RemovedCustomEntity',
            relatedId: 'x1',
        );
        $noteNotification = $this->createNotificationStub([
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'n1',
        ]);
        $assignNotification = $this->createNotificationStub([
            'type' => Notification::TYPE_ASSIGN,
            'relatedType' => 'RemovedCustomEntity',
            'relatedId' => 'x1',
        ]);

        $this->userAclManagerProvider->method('get')->willReturn($this->aclManager);
        $this->entityManager->method('hasRepository')->willReturnMap([
            [Note::ENTITY_TYPE, true],
            ['RemovedCustomEntity', false],
        ]);
        $this->entityManager->expects($this->once())
            ->method('getEntityById')
            ->with(Note::ENTITY_TYPE, 'n1')
            ->willReturn($note);

        $this->assertFalse($this->checker->check($user, $noteNotification));
        $this->assertFalse($this->checker->check($user, $assignNotification));
    }

    public function testEntityRemovedChecksScopeReadAcl(): void
    {
        $user = $this->createUserStub('u1');
        $allowedNotification = $this->createNotificationStub([
            'type' => Notification::TYPE_ENTITY_REMOVED,
            'data' => (object) ['entityType' => 'Account', 'entityId' => 'deleted-a1'],
        ]);
        $deniedNotification = $this->createNotificationStub([
            'type' => Notification::TYPE_ENTITY_REMOVED,
            'data' => (object) ['entityType' => 'Opportunity', 'entityId' => 'deleted-o1'],
        ]);

        $this->userAclManagerProvider->method('get')->willReturn($this->aclManager);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->aclManager->method('tryCheck')->willReturnMap([
            [$user, 'Account', Table::ACTION_READ, true],
            [$user, 'Opportunity', Table::ACTION_READ, false],
        ]);
        $this->aclManager->method('checkReadAll')->willReturnMap([
            [$user, 'Account', true],
            [$user, 'Opportunity', false],
        ]);

        $this->entityManager->expects($this->never())->method('getEntityById');

        $this->assertTrue($this->checker->check($user, $allowedNotification));
        $this->assertFalse($this->checker->check($user, $deniedNotification));
    }

    public function testEmailReceivedAndAssignEnforceEntityReadAcl(): void
    {
        $user = $this->createUserStub('u1');
        $email = $this->createMock(Email::class);
        $account = $this->createMock(Entity::class);

        $emailNotification = $this->createNotificationStub([
            'type' => Notification::TYPE_EMAIL_RECEIVED,
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'e1',
        ]);
        $assignNotification = $this->createNotificationStub([
            'type' => Notification::TYPE_ASSIGN,
            'relatedType' => 'Account',
            'relatedId' => 'a1',
        ]);
        $messageNotification = $this->createNotificationStub([
            'type' => Notification::TYPE_MESSAGE,
        ]);

        $this->userAclManagerProvider->method('get')->willReturn($this->aclManager);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Email::ENTITY_TYPE, 'e1', $email],
            ['Account', 'a1', $account],
        ]);
        $this->aclManager->method('tryCheck')->willReturnMap([
            [$user, Email::ENTITY_TYPE, Table::ACTION_READ, true],
            [$user, $email, Table::ACTION_READ, false],
            [$user, $account, Table::ACTION_READ, true],
        ]);

        $this->assertFalse($this->checker->check($user, $emailNotification));
        $this->assertTrue($this->checker->check($user, $assignNotification));
        $this->assertTrue($this->checker->check($user, $messageNotification));
    }

    public function testMemoizationAvoidsDuplicateFetchesAndClearCacheResets(): void
    {
        $user = $this->createUserStub('u1');
        $account = $this->createMock(Entity::class);

        $n1 = $this->createNotificationStub([
            'type' => Notification::TYPE_ASSIGN,
            'relatedType' => 'Account',
            'relatedId' => 'a1',
        ]);
        $n2 = $this->createNotificationStub([
            'type' => Notification::TYPE_COLLABORATING,
            'relatedType' => 'Account',
            'relatedId' => 'a1',
            'relatedParentType' => 'Account',
            'relatedParentId' => 'a1',
        ]);

        $this->userAclManagerProvider->method('get')->willReturn($this->aclManager);
        $this->entityManager->method('hasRepository')->with('Account')->willReturn(true);
        $this->entityManager->expects($this->exactly(2))
            ->method('getEntityById')
            ->with('Account', 'a1')
            ->willReturn($account);
        $this->aclManager->method('tryCheck')->with($user, $account, Table::ACTION_READ)->willReturn(true);

        // First two checks share the cached Account entity and ACL result (1st fetch).
        $this->assertTrue($this->checker->check($user, $n1));
        $this->assertTrue($this->checker->check($user, $n2));

        // After clearCache(), next check fetches fresh from DB (2nd fetch).
        $this->checker->clearCache();
        $this->assertTrue($this->checker->check($user, $n1));
    }

    public function testDirectAclNotificationAccessCheckersEnforceOwnershipAndDelegate(): void
    {
        $user = $this->createUserStub('u1');
        $notification = $this->createNotificationStub(['type' => Notification::TYPE_MESSAGE]);
        $scopeData = ScopeData::fromRaw((object) [Table::ACTION_READ => Table::LEVEL_ALL]);

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityRead')->willReturn(true);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkOwnershipOwn')->willReturnOnConsecutiveCalls(false, true);

        $toolsChecker = $this->createMock(AccessChecker::class);
        $toolsChecker->expects($this->once())->method('check')->with($user, $notification, $aclManager)->willReturn(true);
        $toolsChecker->expects($this->once())->method('clearCache');

        $aclChecker = new AclNotificationAccessChecker($defaultChecker, $aclManager, $toolsChecker);

        // Not owned -> denied even when ScopeData is LEVEL_ALL.
        $this->assertFalse($aclChecker->checkEntityRead($user, $notification, $scopeData));
        // Owned -> delegates to Tools\Notification\AccessChecker with explicit AclManager.
        $this->assertTrue($aclChecker->checkEntityRead($user, $notification, $scopeData));

        // Portal ACL AccessChecker passes its portal-specific PortalAclManager!
        $portalUser = $this->createUserStub('pu-1', isPortal: true, portalId: 'p-1');
        $portalDefaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $portalDefaultChecker->method('checkEntityRead')->willReturn(true);

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->method('checkOwnershipOwn')->willReturn(true);

        $portalToolsChecker = $this->createMock(AccessChecker::class);
        $portalToolsChecker->expects($this->once())->method('check')->with($portalUser, $notification, $portalAclManager)->willReturn(false);
        $portalToolsChecker->expects($this->once())->method('clearCache');

        $portalAclChecker = new AclPortalNotificationAccessChecker(
            $portalDefaultChecker,
            $portalAclManager,
            $portalToolsChecker,
        );

        $this->assertFalse($portalAclChecker->checkEntityRead($portalUser, $notification, $scopeData));
    }

    public function testDirectAclNotificationAccessCheckersEnforceDeleteOwnershipAndDelegate(): void
    {
        $user = $this->createUserStub('u1');
        $notification = $this->createNotificationStub(['type' => Notification::TYPE_ASSIGN]);
        $scopeData = ScopeData::fromRaw((object) [Table::ACTION_DELETE => Table::LEVEL_ALL]);

        $defaultChecker = $this->createMock(DefaultAccessChecker::class);
        $defaultChecker->method('checkEntityDelete')->willReturnOnConsecutiveCalls(false, true, true, true);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkOwnershipOwn')->willReturnOnConsecutiveCalls(false, true, true);

        $toolsChecker = $this->createMock(AccessChecker::class);
        $toolsChecker->expects($this->exactly(2))
            ->method('check')
            ->with($user, $notification, $aclManager)
            ->willReturnOnConsecutiveCalls(false, true);
        $toolsChecker->expects($this->exactly(2))->method('clearCache');

        $aclChecker = new AclNotificationAccessChecker($defaultChecker, $aclManager, $toolsChecker);

        // 1. Default checker denies -> denied.
        $this->assertFalse($aclChecker->checkEntityDelete($user, $notification, $scopeData));
        // 2. Not owned -> denied even with LEVEL_ALL.
        $this->assertFalse($aclChecker->checkEntityDelete($user, $notification, $scopeData));
        // 3. Owned, underlying entity hidden -> denied and cache cleared.
        $this->assertFalse($aclChecker->checkEntityDelete($user, $notification, $scopeData));
        // 4. Owned, underlying entity readable -> allowed and cache cleared.
        $this->assertTrue($aclChecker->checkEntityDelete($user, $notification, $scopeData));

        // Portal ACL AccessChecker enforces delete with PortalAclManager and clears cache in finally.
        $portalUser = $this->createUserStub('pu-1', isPortal: true, portalId: 'p-1');
        $portalDefaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $portalDefaultChecker->method('checkEntityDelete')->willReturn(true);

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->method('checkOwnershipOwn')->willReturnOnConsecutiveCalls(false, true, true);

        $portalToolsChecker = $this->createMock(AccessChecker::class);
        $portalToolsChecker->expects($this->exactly(2))
            ->method('check')
            ->with($portalUser, $notification, $portalAclManager)
            ->willReturnOnConsecutiveCalls(false, true);
        $portalToolsChecker->expects($this->exactly(2))->method('clearCache');

        $portalAclChecker = new AclPortalNotificationAccessChecker(
            $portalDefaultChecker,
            $portalAclManager,
            $portalToolsChecker,
        );

        $this->assertFalse($portalAclChecker->checkEntityDelete($portalUser, $notification, $scopeData));
        $this->assertFalse($portalAclChecker->checkEntityDelete($portalUser, $notification, $scopeData));
        $this->assertTrue($portalAclChecker->checkEntityDelete($portalUser, $notification, $scopeData));
    }

    public function testEmailReceivedMissingRelatedTypeChecksDataEmailIdAndEntityBoundTypesFailClosed(): void
    {
        $user = $this->createUserStub('u1');
        $email = $this->createMock(Email::class);
        $account = $this->createMock(Entity::class);

        $this->userAclManagerProvider->method('get')->willReturn($this->aclManager);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Email::ENTITY_TYPE, 'em-secret', $email],
            ['Account', 'acc-1', $account],
        ]);
        $this->aclManager->method('tryCheck')->willReturnMap([
            [$user, Email::ENTITY_TYPE, Table::ACTION_READ, true],
            [$user, $email, Table::ACTION_READ, false],
            [$user, $account, Table::ACTION_READ, true],
        ]);

        // EmailReceived with empty relatedType but data->emailId pointing to denied Email MUST fail closed!
        $emailDataOnly = $this->createNotificationStub([
            'type' => Notification::TYPE_EMAIL_RECEIVED,
            'data' => (object) ['emailId' => 'em-secret', 'emailName' => 'Secret Subject'],
        ]);
        $this->assertFalse($this->checker->check($user, $emailDataOnly));

        // EmailInbox with empty relatedType and empty data MUST fail closed!
        $emptyEmailInbox = $this->createNotificationStub([
            'type' => 'EmailInbox',
            'data' => (object) [],
        ]);
        $this->assertFalse($this->checker->check($user, $emptyEmailInbox));

        // Assign with empty relatedType and empty data MUST fail closed!
        $emptyAssign = $this->createNotificationStub([
            'type' => Notification::TYPE_ASSIGN,
        ]);
        $this->assertFalse($this->checker->check($user, $emptyAssign));

        // Mismatched relatedType (allowed Account) + data->entityType (denied Email) MUST check BOTH!
        $mismatched = $this->createNotificationStub([
            'type' => Notification::TYPE_ASSIGN,
            'relatedType' => 'Account',
            'relatedId' => 'acc-1',
            'data' => (object) ['entityType' => Email::ENTITY_TYPE, 'entityId' => 'em-secret'],
        ]);
        $this->assertFalse($this->checker->check($user, $mismatched));
    }

    public function testMultiPortalAclManagersIsolateCachePerPortalContext(): void
    {
        $portalUser = $this->createUserStub('pu-multi', isPortal: true);
        $case = $this->createMock(Entity::class);

        $notification = $this->createNotificationStub([
            'type' => Notification::TYPE_ASSIGN,
            'relatedType' => 'Case',
            'relatedId' => 'case-1',
        ]);

        $this->entityManager->method('hasRepository')->with('Case')->willReturn(true);
        $this->entityManager->method('getEntityById')->with('Case', 'case-1')->willReturn($case);

        $portalAAcl = $this->createMock(PortalAclManager::class);
        $portalAAcl->method('tryCheck')->with($portalUser, $case, Table::ACTION_READ)->willReturn(true);

        $portalBAcl = $this->createMock(PortalAclManager::class);
        $portalBAcl->method('tryCheck')->with($portalUser, $case, Table::ACTION_READ)->willReturn(false);

        $this->assertTrue($this->checker->check($portalUser, $notification, $portalAAcl));
        $this->assertFalse($this->checker->check($portalUser, $notification, $portalBAcl));
    }

    public function testSuperParentRelatedParentEnforcesStreamAcl(): void
    {
        $user = $this->createUserStub('u1');
        $case = $this->createMock(Entity::class);
        $account = $this->createMock(Entity::class);
        $note = $this->createNoteStub('n-super', parentType: 'Case', parentId: 'c1');

        $notification = $this->createNotificationStub([
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'n-super',
            'relatedParentType' => 'Account',
            'relatedParentId' => 'a-super',
        ]);

        $this->userAclManagerProvider->method('get')->willReturn($this->aclManager);
        $this->metadata->method('get')->willReturnMap([
            [['scopes', 'Case', 'stream'], null, true],
            [['scopes', 'Account', 'stream'], null, true],
        ]);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Note::ENTITY_TYPE, 'n-super', $note],
            ['Case', 'c1', $case],
            ['Account', 'a-super', $account],
        ]);
        // User can read & stream Case, can READ Account, but Account.stream is NO -> must deny!
        $this->aclManager->method('tryCheck')->willReturnMap([
            [$user, $case, Table::ACTION_READ, true],
            [$user, $case, Table::ACTION_STREAM, true],
            [$user, Note::ENTITY_TYPE, Table::ACTION_READ, true],
            [$user, $account, Table::ACTION_READ, true],
            [$user, $account, Table::ACTION_STREAM, false],
        ]);

        $this->assertFalse($this->checker->check($user, $notification));
    }

    public function testOutputFilterSanitizesForbiddenNamesAndRawDataSnapshots(): void
    {
        $user = $this->createUserStub('u1');
        $otherUser = $this->createMock(Entity::class);

        $notification = new Notification(
            Notification::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                    'number' => ['type' => Entity::INT],
                    'createdAt' => ['type' => Entity::DATETIME],
                    'userId' => ['type' => Entity::FOREIGN_ID],
                    'read' => ['type' => Entity::BOOL],
                    'isFeatured' => ['type' => Entity::BOOL],
                    'groupType' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'groupedUnreadCount' => ['type' => Entity::INT, 'notStorable' => true],
                    'groupedCount' => ['type' => Entity::INT, 'notStorable' => true],
                    'relatedParentType' => ['type' => Entity::FOREIGN_TYPE],
                    'relatedParentId' => ['type' => Entity::FOREIGN_ID],
                    'relatedParentName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'relatedType' => ['type' => Entity::FOREIGN_TYPE],
                    'relatedId' => ['type' => Entity::FOREIGN_ID],
                    'relatedName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'createdById' => ['type' => Entity::FOREIGN_ID],
                    'createdByName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'data' => ['type' => Entity::JSON_OBJECT],
                    'noteData' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
                ],
            ],
            $this->entityManager,
        );
        $notification->set([
            'id' => 'notif-1',
            'type' => Notification::TYPE_EMAIL_RECEIVED,
            'relatedParentType' => 'Account',
            'relatedParentId' => 'acc-1',
            'relatedParentName' => 'Secret Account',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-1',
            'relatedName' => 'Secret Email Name',
            'createdById' => 'u-other',
            'createdByName' => 'Hidden Author',
            'data' => (object) [
                'entityType' => 'Account',
                'entityName' => 'Secret Account',
                'relatedName' => 'Secret Email Name',
                'emailName' => 'Secret Subject',
                'personEntityName' => 'Secret Sender',
                'fromString' => 'secret@example.org',
                'createdByName' => 'Hidden Author',
            ],
        ]);

        $this->entityManager->method('hasRepository')->with(User::ENTITY_TYPE)->willReturn(true);
        $this->entityManager->method('getEntityById')->with(User::ENTITY_TYPE, 'u-other')->willReturn($otherUser);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturnCallback(
            static fn (User $u, mixed $subj, ?string $a = null): bool => $subj !== $otherUser
        );
        $aclManager->method('checkField')->willReturn(false);

        $filter = new NotificationOutputFilter($this->checker, $user, $aclManager);
        $filter->filter($notification);

        $this->assertNull($notification->get('relatedParentName'));
        $this->assertNull($notification->get('relatedName'));
        $this->assertNull($notification->get('createdByName'));

        $data = $notification->getData();
        $this->assertNotNull($data);
        $this->assertFalse(property_exists($data, 'entityName'));
        $this->assertFalse(property_exists($data, 'relatedName'));
        $this->assertFalse(property_exists($data, 'emailName'));
        $this->assertFalse(property_exists($data, 'personEntityName'));
        $this->assertFalse(property_exists($data, 'fromString'));
        $this->assertFalse(property_exists($data, 'createdByName'));
    }

    public function testSanitizeDataUserNameAndNullCreatedByName(): void
    {
        $viewer = $this->createUserStub('u-viewer');
        $hiddenUser = $this->createMock(Entity::class);
        $visibleUser = $this->createMock(Entity::class);

        $this->entityManager->method('hasRepository')->with(User::ENTITY_TYPE)->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'u-hidden', $hiddenUser],
            [User::ENTITY_TYPE, 'u-visible', $visibleUser],
        ]);

        // Restricted user: User.read = team (not ALL), can read u-visible, cannot read u-hidden, User.name = yes.
        $aclTeam = $this->createMock(AclManager::class);
        $aclTeam->method('getLevel')->with($viewer, User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(Table::LEVEL_TEAM);
        $aclTeam->method('tryCheck')->willReturnMap([
            [$viewer, User::ENTITY_TYPE, Table::ACTION_READ, true],
            [$viewer, $hiddenUser, Table::ACTION_READ, false],
            [$viewer, $visibleUser, Table::ACTION_READ, true],
        ]);
        $aclTeam->method('checkField')->willReturn(true);

        // 1. Unreadable data->userId + null createdById -> both data->userName and createdByName scrubbed.
        $notifHidden = $this->createRealNotification([
            'id' => 'n-hidden-user',
            'type' => Notification::TYPE_ASSIGN,
            'createdById' => null,
            'createdByName' => 'Hidden Creator',
            'data' => (object) [
                'userId' => 'u-hidden',
                'userName' => 'Hidden Actor',
                'createdByName' => 'Hidden Creator',
            ],
        ]);
        $this->checker->sanitizeNotificationOutput($notifHidden, $viewer, $aclTeam);
        $this->assertNull($notifHidden->get('createdByName'));
        $this->assertFalse(property_exists($notifHidden->getData() ?? (object) [], 'userName'));
        $this->assertFalse(property_exists($notifHidden->getData() ?? (object) [], 'createdByName'));

        // 2. Missing/empty data->userId fails closed on data->userName.
        $notifMissingUserId = $this->createRealNotification([
            'id' => 'n-missing-uid',
            'type' => Notification::TYPE_MESSAGE,
            'data' => (object) ['userName' => 'Orphan Actor'],
        ]);
        $this->checker->sanitizeNotificationOutput($notifMissingUserId, $viewer, $aclTeam);
        $this->assertFalse(property_exists($notifMissingUserId->getData() ?? (object) [], 'userName'));

        // 3. Self data->userId === viewer->getId() -> data->userName preserved.
        $notifSelf = $this->createRealNotification([
            'id' => 'n-self-uid',
            'type' => Notification::TYPE_ASSIGN,
            'data' => (object) ['userId' => 'u-viewer', 'userName' => 'Self Name'],
        ]);
        $this->checker->sanitizeNotificationOutput($notifSelf, $viewer, $aclTeam);
        $this->assertSame('Self Name', $notifSelf->getData()?->userName);

        // 4. Readable data->userId with readable User.name -> preserved.
        $notifVisible = $this->createRealNotification([
            'id' => 'n-vis-uid',
            'type' => Notification::TYPE_ASSIGN,
            'data' => (object) ['userId' => 'u-visible', 'userName' => 'Teammate Name'],
        ]);
        $this->checker->sanitizeNotificationOutput($notifVisible, $viewer, $aclTeam);
        $this->assertSame('Teammate Name', $notifVisible->getData()?->userName);

        // 5. Readable data->userId BUT User.name field forbidden -> scrubbed!
        $aclNoUserName = $this->createMock(AclManager::class);
        $aclNoUserName->method('getLevel')->with($viewer, User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(Table::LEVEL_ALL);
        $aclNoUserName->method('tryCheck')->willReturn(true);
        $aclNoUserName->method('checkField')->willReturnMap([
            [$viewer, User::ENTITY_TYPE, Field::NAME, Table::ACTION_READ, false],
        ]);
        $notifNoName = $this->createRealNotification([
            'id' => 'n-no-uname',
            'type' => Notification::TYPE_ASSIGN,
            'createdById' => null,
            'createdByName' => 'Creator',
            'data' => (object) ['userId' => 'u-visible', 'userName' => 'Teammate Name', 'createdByName' => 'Creator'],
        ]);
        $this->checker->sanitizeNotificationOutput($notifNoName, $viewer, $aclNoUserName);
        $this->assertNull($notifNoName->get('createdByName'));
        $this->assertFalse(property_exists($notifNoName->getData() ?? (object) [], 'userName'));
        $this->assertFalse(property_exists($notifNoName->getData() ?? (object) [], 'createdByName'));

        // 6. Null createdById allowed when User.read === LEVEL_ALL AND User.name readable.
        $aclAll = $this->createMock(AclManager::class);
        $aclAll->method('getLevel')->with($viewer, User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(Table::LEVEL_ALL);
        $aclAll->method('tryCheck')->willReturn(true);
        $aclAll->method('checkField')->willReturn(true);
        $notifAll = $this->createRealNotification([
            'id' => 'n-all-createdby',
            'type' => Notification::TYPE_MESSAGE,
            'createdById' => null,
            'createdByName' => 'System Creator',
            'data' => (object) ['createdByName' => 'System Creator'],
        ]);
        $this->checker->sanitizeNotificationOutput($notifAll, $viewer, $aclAll);
        $this->assertSame('System Creator', $notifAll->get('createdByName'));
        $this->assertSame('System Creator', $notifAll->getData()?->createdByName);

        // 7. Null createdById allowed for effective admin.
        $admin = $this->createUserStub('u-admin', isEffectiveAdmin: true);
        $aclAdmin = $this->createMock(AclManager::class);
        $aclAdmin->method('getLevel')->willReturn(Table::LEVEL_NO);
        $notifAdmin = $this->createRealNotification([
            'id' => 'n-admin-createdby',
            'type' => Notification::TYPE_MESSAGE,
            'createdById' => '',
            'createdByName' => 'Admin Visible',
            'data' => (object) ['createdByName' => 'Admin Visible'],
        ]);
        $this->checker->sanitizeNotificationOutput($notifAdmin, $admin, $aclAdmin);
        $this->assertSame('Admin Visible', $notifAdmin->get('createdByName'));
        $this->assertSame('Admin Visible', $notifAdmin->getData()?->createdByName);
    }

    public function testCheckEntityNameReadAndSanitizeEnforcesEmailSubjectFieldAcl(): void
    {
        $user = $this->createUserStub('u1');

        // Email.name is readable, ONLY Email.subject is forbidden!
        $aclNoSubject = $this->createMock(AclManager::class);
        $aclNoSubject->method('tryCheck')->willReturn(true);
        $aclNoSubject->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => !($scope === Email::ENTITY_TYPE && $field === 'subject')
        );

        $this->assertFalse($this->checker->checkEntityNameRead($user, Email::ENTITY_TYPE, $aclNoSubject));
        $this->assertTrue($this->checker->checkEntityNameRead($user, 'Account', $aclNoSubject));

        $notif = $this->createRealNotification([
            'id' => 'n-email-subj',
            'type' => Notification::TYPE_ASSIGN,
            'relatedParentType' => Email::ENTITY_TYPE,
            'relatedParentId' => 'em-1',
            'relatedParentName' => 'Secret Subject',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-1',
            'relatedName' => 'Secret Subject',
            'data' => (object) [
                'entityType' => Email::ENTITY_TYPE,
                'entityName' => 'Secret Subject',
                'relatedName' => 'Secret Subject',
                'emailName' => 'Secret Subject',
            ],
        ]);

        $this->checker->sanitizeNotificationOutput($notif, $user, $aclNoSubject);

        $this->assertNull($notif->get('relatedParentName'));
        $this->assertNull($notif->get('relatedName'));
        $data = $notif->getData();
        $this->assertNotNull($data);
        $this->assertFalse(property_exists($data, 'entityName'));
        $this->assertFalse(property_exists($data, 'relatedName'));
        $this->assertFalse(property_exists($data, 'emailName'));

        // When BOTH Email.name and Email.subject are allowed, checkEntityNameRead returns true.
        $aclAll = $this->createMock(AclManager::class);
        $aclAll->method('tryCheck')->willReturn(true);
        $aclAll->method('checkField')->willReturn(true);
        $this->assertTrue($this->checker->checkEntityNameRead($user, Email::ENTITY_TYPE, $aclAll));
    }

    public function testSanitizePartialPersonFieldsAndFallbackDataRelatedNameFailClosed(): void
    {
        $user = $this->createUserStub('u1');
        $contact = $this->createMock(Entity::class);

        $this->entityManager->method('hasRepository')->with('Contact')->willReturn(true);
        $this->entityManager->method('getEntityById')->with('Contact', 'c-hidden')->willReturn($contact);

        $acl = $this->createMock(AclManager::class);
        $acl->method('tryCheck')->willReturnCallback(
            static fn (User $u, mixed $subj, ?string $a = null): bool => $subj !== $contact
        );
        $acl->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => !($scope === Email::ENTITY_TYPE && $field === 'subject')
        );

        // 1. Only personEntityType + personEntityId (no personEntityName) on unreadable Contact -> all unset!
        $notifPartialPerson = $this->createRealNotification([
            'id' => 'n-partial-person',
            'type' => Notification::TYPE_EMAIL_RECEIVED,
            'data' => (object) [
                'personEntityType' => 'Contact',
                'personEntityId' => 'c-hidden',
            ],
        ]);
        $this->checker->sanitizeNotificationOutput($notifPartialPerson, $user, $acl);
        $data1 = $notifPartialPerson->getData() ?? (object) [];
        $this->assertFalse(property_exists($data1, 'personEntityType'));
        $this->assertFalse(property_exists($data1, 'personEntityId'));
        $this->assertFalse(property_exists($data1, 'personEntityName'));

        // 2. personEntityName present without personEntityType/Id -> fails closed!
        $notifMissingPersonRef = $this->createRealNotification([
            'id' => 'n-missing-person-ref',
            'type' => Notification::TYPE_EMAIL_RECEIVED,
            'data' => (object) [
                'personEntityName' => 'Leaked Sender',
            ],
        ]);
        $this->checker->sanitizeNotificationOutput($notifMissingPersonRef, $user, $acl);
        $this->assertFalse(property_exists($notifMissingPersonRef->getData() ?? (object) [], 'personEntityName'));

        // 3. data->relatedName with empty relatedType falls back to data->entityType (Email with denied subject).
        $notifFallbackEmail = $this->createRealNotification([
            'id' => 'n-rel-fallback-email',
            'type' => Notification::TYPE_ASSIGN,
            'relatedType' => null,
            'relatedName' => 'Secret Subject',
            'data' => (object) [
                'entityType' => Email::ENTITY_TYPE,
                'relatedName' => 'Secret Subject',
            ],
        ]);
        $this->checker->sanitizeNotificationOutput($notifFallbackEmail, $user, $acl);
        $this->assertNull($notifFallbackEmail->get('relatedName'));
        $this->assertFalse(property_exists($notifFallbackEmail->getData() ?? (object) [], 'relatedName'));

        // 4. data->relatedName with BOTH relatedType and data->entityType empty -> fails closed!
        $notifNoScope = $this->createRealNotification([
            'id' => 'n-rel-no-scope',
            'type' => Notification::TYPE_ASSIGN,
            'relatedType' => '',
            'relatedName' => 'Mystery Name',
            'data' => (object) [
                'relatedName' => 'Mystery Name',
            ],
        ]);
        $this->checker->sanitizeNotificationOutput($notifNoScope, $user, $acl);
        $this->assertNull($notifNoScope->get('relatedName'));
        $this->assertFalse(property_exists($notifNoScope->getData() ?? (object) [], 'relatedName'));
    }

    public function testOutputFilterPortalSafety(): void
    {
        $portalUser = $this->createUserStub('pu1', isPortal: true, portalId: 'portal-a');
        $internalAcl = $this->createMock(AclManager::class);
        $portalAcl = $this->createMock(PortalAclManager::class);
        $notification = $this->createNotificationStub(['type' => Notification::TYPE_MESSAGE]);

        // 1. Portal user + internal (non-portal) AclManager -> OutputFilter passes null so AccessChecker resolves portal ACL.
        $mockChecker1 = $this->createMock(AccessChecker::class);
        $mockChecker1->expects($this->once())
            ->method('sanitizeNotificationOutput')
            ->with($notification, $portalUser, null);
        $mockChecker1->expects($this->once())->method('clearCache');

        $filterWithInternal = new NotificationOutputFilter($mockChecker1, $portalUser, $internalAcl);
        $filterWithInternal->filter($notification);

        // 2. Portal user + PortalAclManager -> OutputFilter passes PortalAclManager directly.
        $mockChecker2 = $this->createMock(AccessChecker::class);
        $mockChecker2->expects($this->once())
            ->method('sanitizeNotificationOutput')
            ->with($notification, $portalUser, $portalAcl);
        $mockChecker2->expects($this->once())->method('clearCache');

        $filterWithPortal = new NotificationOutputFilter($mockChecker2, $portalUser, $portalAcl);
        $filterWithPortal->filter($notification);
    }

    public function testPrefetchForNotificationsBatchLoadsNotesParentsRelatedAndNegativeCachesMissing(): void
    {
        $user = $this->createUserStub('u1');

        $caseEntity = $this->createEntityStub('c-1');
        $leadEntity = $this->createEntityStub('lead-1');
        $accSuper = $this->createEntityStub('acc-super');
        $accNoStream = $this->createEntityStub('acc-no-stream');
        $accDirect = $this->createEntityStub('acc-direct');
        $emailEntity = $this->createEntityStub('em-1');

        $note1 = $this->createNoteStub('note-1', parentType: 'Case', parentId: 'c-1', relatedType: 'Lead', relatedId: 'lead-1');
        $note2 = $this->createNoteStub('note-2', parentType: 'Case', parentId: 'c-1');

        $nAllowedNote = $this->createNotificationStub([
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-1',
            'relatedParentType' => 'Account',
            'relatedParentId' => 'acc-super',
        ]);
        $nDeniedSuperParentNote = $this->createNotificationStub([
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-2',
            'relatedParentType' => 'Account',
            'relatedParentId' => 'acc-no-stream',
        ]);
        $nMissingNote = $this->createNotificationStub([
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-deleted',
        ]);
        $nAssignAllowed = $this->createNotificationStub([
            'type' => Notification::TYPE_ASSIGN,
            'relatedType' => 'Account',
            'relatedId' => 'acc-direct',
        ]);
        $nAssignScopeDenied = $this->createNotificationStub([
            'type' => Notification::TYPE_ASSIGN,
            'relatedType' => 'Opportunity',
            'relatedId' => 'opp-1',
        ]);
        $nEmailDataOnly = $this->createNotificationStub([
            'type' => Notification::TYPE_EMAIL_RECEIVED,
            'data' => (object) ['emailId' => 'em-1'],
        ]);
        $nRemoved = $this->createNotificationStub([
            'type' => Notification::TYPE_ENTITY_REMOVED,
            'data' => (object) ['entityType' => 'Account', 'entityId' => 'gone-1'],
        ]);

        $batch = [
            $nAllowedNote,
            $nDeniedSuperParentNote,
            $nMissingNote,
            $nAssignAllowed,
            $nAssignScopeDenied,
            $nEmailDataOnly,
            $nRemoved,
        ];

        $this->userAclManagerProvider->method('get')->willReturn($this->aclManager);
        $this->metadata->method('get')->willReturnMap([
            [['scopes', 'Account', 'stream'], null, true],
            [['scopes', 'Case', 'stream'], null, true],
        ]);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->expects($this->never())->method('getEntityById');

        $noteRepo = $this->createBatchRdbRepositoryMock(
            Note::ENTITY_TYPE,
            ['note-1', 'note-2', 'note-deleted'],
            [$note1, $note2],
        );
        $accountRepo = $this->createBatchRdbRepositoryMock(
            'Account',
            ['acc-super', 'acc-no-stream', 'acc-direct'],
            [$accSuper, $accNoStream, $accDirect],
        );
        $caseRepo = $this->createBatchRdbRepositoryMock(
            'Case',
            ['c-1'],
            [$caseEntity],
        );
        $leadRepo = $this->createBatchRdbRepositoryMock(
            'Lead',
            ['lead-1'],
            [$leadEntity],
        );
        $emailRepo = $this->createBatchRdbRepositoryMock(
            Email::ENTITY_TYPE,
            ['em-1'],
            [$emailEntity],
        );
        $opportunityRepo = $this->createMock(RDBRepository::class);
        $opportunityRepo->expects($this->never())->method('where');

        $this->entityManager->method('getRepository')->willReturnMap([
            [Note::ENTITY_TYPE, $noteRepo],
            ['Account', $accountRepo],
            ['Case', $caseRepo],
            ['Lead', $leadRepo],
            [Email::ENTITY_TYPE, $emailRepo],
            ['Opportunity', $opportunityRepo],
        ]);

        $this->aclManager->method('tryCheck')->willReturnMap([
            [$user, Note::ENTITY_TYPE, Table::ACTION_READ, true],
            [$user, 'Account', Table::ACTION_READ, true],
            [$user, 'Case', Table::ACTION_READ, true],
            [$user, 'Lead', Table::ACTION_READ, true],
            [$user, Email::ENTITY_TYPE, Table::ACTION_READ, true],
            [$user, 'Opportunity', Table::ACTION_READ, false],
            [$user, $caseEntity, Table::ACTION_READ, true],
            [$user, $caseEntity, Table::ACTION_STREAM, true],
            [$user, $leadEntity, Table::ACTION_READ, true],
            [$user, $accSuper, Table::ACTION_READ, true],
            [$user, $accSuper, Table::ACTION_STREAM, true],
            [$user, $accNoStream, Table::ACTION_READ, true],
            [$user, $accNoStream, Table::ACTION_STREAM, false],
            [$user, $accDirect, Table::ACTION_READ, true],
            [$user, $emailEntity, Table::ACTION_READ, false],
        ]);
        $this->aclManager->method('checkReadAll')->willReturn(true);

        // 1st prefetch executes exactly one WHERE id IN (...) per readable entity type.
        $this->checker->prefetchForNotifications($user, $batch);

        // All subsequent checks and isNoteMissing() hit positive/negative/scope caches with zero getEntityById calls.
        $this->assertTrue($this->checker->check($user, $nAllowedNote));
        $this->assertFalse($this->checker->check($user, $nDeniedSuperParentNote));
        $this->assertFalse($this->checker->check($user, $nMissingNote));
        $this->assertTrue($this->checker->isNoteMissing($nMissingNote));
        $this->assertTrue($this->checker->check($user, $nAssignAllowed));
        $this->assertFalse($this->checker->check($user, $nAssignScopeDenied));
        $this->assertFalse($this->checker->check($user, $nEmailDataOnly));
        $this->assertTrue($this->checker->check($user, $nRemoved));

        // 2nd prefetch on same batch must execute ZERO additional DB queries (positive + negative cache hits).
        $this->checker->prefetchForNotifications($user, $batch);
    }

    public function testPrefetchForNotificationsPortalSkipsInternalNoteReferencesAndEnforcesBoundaries(): void
    {
        $portalUser = $this->createUserStub('pu-1', isPortal: true, portalId: 'p-1');

        $publicCase = $this->createEntityStub('c-pub');
        $internalNote = $this->createNoteStub(
            'n-int',
            parentType: 'Case',
            parentId: 'c-int',
            relatedType: 'Contact',
            relatedId: 'ct-int',
            isInternal: true,
        );
        $publicNote = $this->createNoteStub(
            'n-pub',
            parentType: 'Case',
            parentId: 'c-pub',
            isInternal: false,
        );

        $nInternal = $this->createNotificationStub([
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'n-int',
        ]);
        $nPublic = $this->createNotificationStub([
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'n-pub',
        ]);

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $this->userAclManagerProvider->method('get')->willReturn($portalAclManager);
        $this->metadata->method('get')->with(['scopes', 'Case', 'stream'])->willReturn(true);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->expects($this->never())->method('getEntityById');

        $noteRepo = $this->createBatchRdbRepositoryMock(
            Note::ENTITY_TYPE,
            ['n-int', 'n-pub'],
            [$internalNote, $publicNote],
        );
        $caseRepo = $this->createBatchRdbRepositoryMock(
            'Case',
            ['c-pub'],
            [$publicCase],
        );
        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->expects($this->never())->method('where');

        $this->entityManager->method('getRepository')->willReturnMap([
            [Note::ENTITY_TYPE, $noteRepo],
            ['Case', $caseRepo],
            ['Contact', $contactRepo],
        ]);

        $portalAclManager->method('tryCheck')->willReturnMap([
            [$portalUser, Note::ENTITY_TYPE, Table::ACTION_READ, true],
            [$portalUser, 'Case', Table::ACTION_READ, true],
            [$portalUser, 'Contact', Table::ACTION_READ, true],
            [$portalUser, $publicCase, Table::ACTION_READ, true],
            [$portalUser, $publicCase, Table::ACTION_STREAM, true],
        ]);

        $this->checker->prefetchForNotifications($portalUser, [$nInternal, $nPublic]);

        $this->assertFalse($this->checker->check($portalUser, $nInternal));
        $this->assertFalse($this->checker->isNoteMissing($nInternal));
        $this->assertTrue($this->checker->check($portalUser, $nPublic));
    }

    public function testPrefetchForOutputBatchLoadsUsersAndPersonsAndEnforcesSanitization(): void
    {
        $viewer = $this->createUserStub('u-viewer');
        $hiddenUser = $this->createEntityStub('u-hidden');
        $visibleUser = $this->createEntityStub('u-visible');
        $hiddenContact = $this->createEntityStub('ct-hidden');

        $notif1 = $this->createRealNotification([
            'id' => 'o-1',
            'type' => Notification::TYPE_ASSIGN,
            'createdById' => 'u-hidden',
            'createdByName' => 'Hidden Creator',
            'data' => (object) [
                'userId' => 'u-visible',
                'userName' => 'Visible Actor',
            ],
        ]);
        $notif2 = $this->createRealNotification([
            'id' => 'o-2',
            'type' => Notification::TYPE_EMAIL_RECEIVED,
            'createdById' => 'u-missing',
            'createdByName' => 'Deleted Creator',
            'data' => (object) [
                'personEntityType' => 'Contact',
                'personEntityId' => 'ct-hidden',
                'personEntityName' => 'Secret Contact',
            ],
        ]);
        $notif3 = $this->createRealNotification([
            'id' => 'o-3',
            'type' => Notification::TYPE_MESSAGE,
            'createdById' => 'u-viewer',
            'createdByName' => 'Self Name',
        ]);

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->expects($this->never())->method('getEntityById');

        $userRepo = $this->createBatchRdbRepositoryMock(
            User::ENTITY_TYPE,
            ['u-hidden', 'u-visible', 'u-missing'],
            [$hiddenUser, $visibleUser],
        );
        $contactRepo = $this->createBatchRdbRepositoryMock(
            'Contact',
            ['ct-hidden'],
            [$hiddenContact],
        );

        $this->entityManager->method('getRepository')->willReturnMap([
            [User::ENTITY_TYPE, $userRepo],
            ['Contact', $contactRepo],
        ]);

        $acl = $this->createMock(AclManager::class);
        $acl->method('tryCheck')->willReturnMap([
            [$viewer, User::ENTITY_TYPE, Table::ACTION_READ, true],
            [$viewer, Email::ENTITY_TYPE, Table::ACTION_READ, true],
            [$viewer, 'Contact', Table::ACTION_READ, true],
            [$viewer, $hiddenUser, Table::ACTION_READ, false],
            [$viewer, $visibleUser, Table::ACTION_READ, true],
            [$viewer, $hiddenContact, Table::ACTION_READ, false],
        ]);
        $acl->method('checkField')->willReturn(true);

        $this->checker->prefetchForOutput($viewer, [$notif1, $notif2, $notif3], $acl);

        $this->checker->sanitizeNotificationOutput($notif1, $viewer, $acl);
        $this->checker->sanitizeNotificationOutput($notif2, $viewer, $acl);
        $this->checker->sanitizeNotificationOutput($notif3, $viewer, $acl);

        $this->assertNull($notif1->get('createdByName'));
        $this->assertSame('Visible Actor', $notif1->getData()?->userName);

        $this->assertNull($notif2->get('createdByName'));
        $this->assertFalse(property_exists($notif2->getData() ?? (object) [], 'personEntityName'));
        $this->assertFalse(property_exists($notif2->getData() ?? (object) [], 'personEntityType'));
        $this->assertFalse(property_exists($notif2->getData() ?? (object) [], 'personEntityId'));

        $this->assertSame('Self Name', $notif3->get('createdByName'));
    }

    public function testCheckActorUserNameReadPortalAllowlistAndAclBoundaries(): void
    {
        $portalUser = $this->createUserStub('pu-viewer', isPortal: true, portalId: 'p-1');

        $activeRegular = $this->createActorUserStub('u-regular', type: User::TYPE_REGULAR, isActive: true);
        $activeAdmin = $this->createActorUserStub('u-admin', type: User::TYPE_ADMIN, isActive: true);
        $activePortal = $this->createActorUserStub('u-portal', type: User::TYPE_PORTAL, isActive: true);
        $inactiveRegular = $this->createActorUserStub('u-inactive', type: User::TYPE_REGULAR, isActive: false);
        $systemActor = $this->createActorUserStub('u-system', type: User::TYPE_SYSTEM, isActive: true);
        $apiActor = $this->createActorUserStub('u-api', type: User::TYPE_API, isActive: true);
        $superAdminActor = $this->createActorUserStub('u-super-admin', type: User::TYPE_SUPER_ADMIN, isActive: true);
        $nullTypeActor = $this->createActorUserStub('u-null-type', type: null, isActive: true);
        $emptyTypeActor = $this->createActorUserStub('u-empty-type', type: '', isActive: true);

        $this->entityManager->method('hasRepository')->with(User::ENTITY_TYPE)->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'u-regular', $activeRegular],
            [User::ENTITY_TYPE, 'u-admin', $activeAdmin],
            [User::ENTITY_TYPE, 'u-portal', $activePortal],
            [User::ENTITY_TYPE, 'u-inactive', $inactiveRegular],
            [User::ENTITY_TYPE, 'u-system', $systemActor],
            [User::ENTITY_TYPE, 'u-api', $apiActor],
            [User::ENTITY_TYPE, 'u-super-admin', $superAdminActor],
            [User::ENTITY_TYPE, 'u-null-type', $nullTypeActor],
            [User::ENTITY_TYPE, 'u-empty-type', $emptyTypeActor],
            [User::ENTITY_TYPE, 'u-deleted', null],
        ]);

        // 1. Default Portal ACL (User scope read = true, User.name readable, no forbidden attributes):
        $portalAclDefault = $this->createMock(PortalAclManager::class);
        $portalAclDefault->method('tryCheck')->willReturnMap([
            [$portalUser, User::ENTITY_TYPE, Table::ACTION_READ, true],
            [$portalUser, $activePortal, Table::ACTION_READ, true],
        ]);
        $portalAclDefault->method('checkField')->willReturn(true);
        $portalAclDefault->method('getScopeForbiddenAttributeList')->willReturn([]);

        // Positive cases: self + active regular/admin/portal actors.
        $this->assertTrue($this->checker->checkActorUserNameRead($portalUser, 'pu-viewer', $portalAclDefault));
        $this->assertTrue($this->checker->checkActorUserNameRead($portalUser, 'u-regular', $portalAclDefault));
        $this->assertTrue($this->checker->checkActorUserNameRead($portalUser, 'u-admin', $portalAclDefault));
        $this->assertTrue($this->checker->checkActorUserNameRead($portalUser, 'u-portal', $portalAclDefault));

        // Negative cases: inactive, system/api/super-admin, null/empty type, missing/deleted.
        $this->assertFalse($this->checker->checkActorUserNameRead($portalUser, 'u-inactive', $portalAclDefault));
        $this->assertFalse($this->checker->checkActorUserNameRead($portalUser, 'u-system', $portalAclDefault));
        $this->assertFalse($this->checker->checkActorUserNameRead($portalUser, 'u-api', $portalAclDefault));
        $this->assertFalse($this->checker->checkActorUserNameRead($portalUser, 'u-super-admin', $portalAclDefault));
        $this->assertFalse($this->checker->checkActorUserNameRead($portalUser, 'u-null-type', $portalAclDefault));
        $this->assertFalse($this->checker->checkActorUserNameRead($portalUser, 'u-empty-type', $portalAclDefault));
        $this->assertFalse($this->checker->checkActorUserNameRead($portalUser, 'u-deleted', $portalAclDefault));

        // 2. User.name field read forbidden -> denied for staff, self still allowed.
        $portalAclNoNameField = $this->createMock(PortalAclManager::class);
        $portalAclNoNameField->method('tryCheck')->willReturnMap([
            [$portalUser, User::ENTITY_TYPE, Table::ACTION_READ, true],
        ]);
        $portalAclNoNameField->method('checkField')->willReturnMap([
            [$portalUser, User::ENTITY_TYPE, Field::NAME, false],
        ]);
        $portalAclNoNameField->method('getScopeForbiddenAttributeList')->willReturn([]);

        $this->assertFalse($this->checker->checkActorUserNameRead($portalUser, 'u-regular', $portalAclNoNameField));
        $this->assertTrue($this->checker->checkActorUserNameRead($portalUser, 'pu-viewer', $portalAclNoNameField));

        // 3. Field::NAME in User forbiddenAttributeList -> denied for staff, self still allowed.
        $portalAclForbiddenAttr = $this->createMock(PortalAclManager::class);
        $portalAclForbiddenAttr->method('tryCheck')->willReturnMap([
            [$portalUser, User::ENTITY_TYPE, Table::ACTION_READ, true],
        ]);
        $portalAclForbiddenAttr->method('checkField')->willReturn(true);
        $portalAclForbiddenAttr->method('getScopeForbiddenAttributeList')->willReturnMap([
            [$portalUser, User::ENTITY_TYPE, [Field::NAME]],
        ]);

        $this->assertFalse($this->checker->checkActorUserNameRead($portalUser, 'u-regular', $portalAclForbiddenAttr));
        $this->assertTrue($this->checker->checkActorUserNameRead($portalUser, 'pu-viewer', $portalAclForbiddenAttr));

        // 4. User scope read = false (e.g., restricted OAuth scopes missing 'User') -> denied for staff, self allowed.
        $portalAclNoUserScope = $this->createMock(PortalAclManager::class);
        $portalAclNoUserScope->method('tryCheck')->willReturnMap([
            [$portalUser, User::ENTITY_TYPE, Table::ACTION_READ, false],
        ]);
        $portalAclNoUserScope->method('checkField')->willReturn(true);
        $portalAclNoUserScope->method('getScopeForbiddenAttributeList')->willReturn([]);

        $this->assertFalse($this->checker->checkActorUserNameRead($portalUser, 'u-regular', $portalAclNoUserScope));
        $this->assertTrue($this->checker->checkActorUserNameRead($portalUser, 'pu-viewer', $portalAclNoUserScope));
    }

    public function testPrefetchForOutputPortalBatchLoadsUsersWithZeroFallbackAndSkipsWhenForbidden(): void
    {
        $portalUser = $this->createUserStub('pu-batch', isPortal: true, portalId: 'p-batch');

        $activeRegular = $this->createActorUserStub('u-reg', type: User::TYPE_REGULAR, isActive: true);
        $activeAdmin = $this->createActorUserStub('u-adm', type: User::TYPE_ADMIN, isActive: true);
        $inactiveStaff = $this->createActorUserStub('u-inact', type: User::TYPE_REGULAR, isActive: false);
        $systemActor = $this->createActorUserStub('u-sys', type: User::TYPE_SYSTEM, isActive: true);
        $nullTypeActor = $this->createActorUserStub('u-null', type: null, isActive: true);

        $notifActive = $this->createRealNotification([
            'id' => 'p-n1',
            'type' => Notification::TYPE_ASSIGN,
            'createdById' => 'u-reg',
            'createdByName' => 'Jane Support',
            'data' => (object) [
                'userId' => 'u-adm',
                'userName' => 'Alex Admin',
                'createdByName' => 'Jane Support',
            ],
        ]);
        $notifBlocked = $this->createRealNotification([
            'id' => 'p-n2',
            'type' => Notification::TYPE_ASSIGN,
            'createdById' => 'u-inact',
            'createdByName' => 'Former Employee',
            'data' => (object) [
                'userId' => 'u-sys',
                'userName' => 'System',
                'createdByName' => 'Former Employee',
            ],
        ]);
        $notifNullAndMissing = $this->createRealNotification([
            'id' => 'p-n3',
            'type' => Notification::TYPE_ASSIGN,
            'createdById' => 'u-null',
            'createdByName' => 'Unknown Type',
            'data' => (object) [
                'userId' => 'u-deleted',
                'userName' => 'Deleted Staff',
                'createdByName' => 'Unknown Type',
            ],
        ]);
        $notifSelf = $this->createRealNotification([
            'id' => 'p-n4',
            'type' => Notification::TYPE_ASSIGN,
            'createdById' => 'pu-batch',
            'createdByName' => 'Portal Self',
            'data' => (object) [
                'userId' => 'pu-batch',
                'userName' => 'Portal Self',
            ],
        ]);

        $batch = [$notifActive, $notifBlocked, $notifNullAndMissing, $notifSelf];

        $this->entityManager->method('hasRepository')->with(User::ENTITY_TYPE)->willReturn(true);
        $this->entityManager->expects($this->never())->method('getEntityById');

        $userRepo = $this->createBatchRdbRepositoryMock(
            User::ENTITY_TYPE,
            ['u-reg', 'u-adm', 'u-inact', 'u-sys', 'u-null', 'u-deleted'],
            [$activeRegular, $activeAdmin, $inactiveStaff, $systemActor, $nullTypeActor],
        );
        $this->entityManager->method('getRepository')->willReturnMap([
            [User::ENTITY_TYPE, $userRepo],
        ]);

        $portalAcl = $this->createMock(PortalAclManager::class);
        $portalAcl->method('tryCheck')->willReturnMap([
            [$portalUser, User::ENTITY_TYPE, Table::ACTION_READ, true],
        ]);
        $portalAcl->method('checkField')->willReturn(true);
        $portalAcl->method('getScopeForbiddenAttributeList')->willReturn([]);

        // 1. Batch prefetch loads all non-self Users once; checkActorUserNameRead + sanitize hit cache with zero getEntityById.
        $this->checker->prefetchForOutput($portalUser, $batch, $portalAcl);

        $this->assertTrue($this->checker->checkActorUserNameRead($portalUser, 'u-reg', $portalAcl));
        $this->assertTrue($this->checker->checkActorUserNameRead($portalUser, 'u-adm', $portalAcl));
        $this->assertFalse($this->checker->checkActorUserNameRead($portalUser, 'u-inact', $portalAcl));
        $this->assertFalse($this->checker->checkActorUserNameRead($portalUser, 'u-sys', $portalAcl));
        $this->assertFalse($this->checker->checkActorUserNameRead($portalUser, 'u-null', $portalAcl));
        $this->assertFalse($this->checker->checkActorUserNameRead($portalUser, 'u-deleted', $portalAcl));
        $this->assertTrue($this->checker->checkActorUserNameRead($portalUser, 'pu-batch', $portalAcl));

        foreach ($batch as $notif) {
            $this->checker->sanitizeNotificationOutput($notif, $portalUser, $portalAcl);
        }

        $this->assertSame('Jane Support', $notifActive->get('createdByName'));
        $this->assertSame('Alex Admin', $notifActive->getData()?->userName);
        $this->assertSame('Jane Support', $notifActive->getData()->createdByName);

        $this->assertNull($notifBlocked->get('createdByName'));
        $this->assertFalse(property_exists($notifBlocked->getData() ?? (object) [], 'userName'));
        $this->assertFalse(property_exists($notifBlocked->getData() ?? (object) [], 'createdByName'));

        $this->assertNull($notifNullAndMissing->get('createdByName'));
        $this->assertFalse(property_exists($notifNullAndMissing->getData() ?? (object) [], 'userName'));
        $this->assertFalse(property_exists($notifNullAndMissing->getData() ?? (object) [], 'createdByName'));

        $this->assertSame('Portal Self', $notifSelf->get('createdByName'));
        $this->assertSame('Portal Self', $notifSelf->getData()?->userName);

        // 2. When User.name is forbidden (checkField = false) OR in forbiddenAttributes, prefetchForOutput skips User query!
        $emNoPrefetch = $this->createMock(EntityManager::class);
        $emNoPrefetch->method('hasRepository')->with(User::ENTITY_TYPE)->willReturn(true);
        $emNoPrefetch->expects($this->never())->method('getEntityById');
        $emNoPrefetch->expects($this->never())->method('getRepository');

        $checkerNoPrefetch = new AccessChecker($emNoPrefetch, $this->metadata, $this->userAclManagerProvider);

        $aclFieldDenied = $this->createMock(PortalAclManager::class);
        $aclFieldDenied->method('tryCheck')->willReturnMap([
            [$portalUser, User::ENTITY_TYPE, Table::ACTION_READ, true],
        ]);
        $aclFieldDenied->method('checkField')->willReturnMap([
            [$portalUser, User::ENTITY_TYPE, Field::NAME, false],
        ]);
        $aclFieldDenied->method('getScopeForbiddenAttributeList')->willReturn([]);

        $notifSkipField = $this->createRealNotification([
            'id' => 'p-skip-1',
            'type' => Notification::TYPE_ASSIGN,
            'createdById' => 'u-reg',
            'createdByName' => 'Jane Support',
            'data' => (object) ['userId' => 'u-adm', 'userName' => 'Alex Admin'],
        ]);
        $checkerNoPrefetch->prefetchForOutput($portalUser, [$notifSkipField], $aclFieldDenied);
        $checkerNoPrefetch->sanitizeNotificationOutput($notifSkipField, $portalUser, $aclFieldDenied);
        $this->assertNull($notifSkipField->get('createdByName'));
        $this->assertFalse(property_exists($notifSkipField->getData() ?? (object) [], 'userName'));

        $aclAttrDenied = $this->createMock(PortalAclManager::class);
        $aclAttrDenied->method('tryCheck')->willReturnMap([
            [$portalUser, User::ENTITY_TYPE, Table::ACTION_READ, true],
        ]);
        $aclAttrDenied->method('checkField')->willReturn(true);
        $aclAttrDenied->method('getScopeForbiddenAttributeList')->willReturnMap([
            [$portalUser, User::ENTITY_TYPE, [Field::NAME]],
        ]);

        $notifSkipAttr = $this->createRealNotification([
            'id' => 'p-skip-2',
            'type' => Notification::TYPE_ASSIGN,
            'createdById' => 'u-reg',
            'createdByName' => 'Jane Support',
            'data' => (object) ['userId' => 'u-adm', 'userName' => 'Alex Admin'],
        ]);
        $checkerNoPrefetch->prefetchForOutput($portalUser, [$notifSkipAttr], $aclAttrDenied);
        $checkerNoPrefetch->sanitizeNotificationOutput($notifSkipAttr, $portalUser, $aclAttrDenied);
        $this->assertNull($notifSkipAttr->get('createdByName'));
        $this->assertFalse(property_exists($notifSkipAttr->getData() ?? (object) [], 'userName'));
    }

    public function testDevSec1IntakeAuditFixesEmailBackedNotesCrossTenantPortalActorsAndBidirectionalContextGuard(): void
    {
        // 1. Email-backed note on readable parent (data->emailId denied, ID-less EmailReceived, half-pair parent, EmailReceived with Account relatedType)
        $crmUser = $this->createUserStub('u-crm-1', isPortal: false);
        $account = $this->createEntityStub('acc-1');
        $secretEmail = $this->createEntityStub('em-secret');

        $postWithSecretEmail = $this->createMock(Note::class);
        $postWithSecretEmail->method('hasId')->willReturn(true);
        $postWithSecretEmail->method('getId')->willReturn('n-post-em');
        $postWithSecretEmail->method('getType')->willReturn(Note::TYPE_POST);
        $postWithSecretEmail->method('getParentType')->willReturn('Account');
        $postWithSecretEmail->method('getParentId')->willReturn('acc-1');
        $postWithSecretEmail->method('getRelatedType')->willReturn(null);
        $postWithSecretEmail->method('getRelatedId')->willReturn(null);
        $postWithSecretEmail->method('isInternal')->willReturn(false);
        $postWithSecretEmail->method('getData')->willReturn((object) ['emailId' => 'em-secret']);

        $idlessEmailNote = $this->createMock(Note::class);
        $idlessEmailNote->method('hasId')->willReturn(true);
        $idlessEmailNote->method('getId')->willReturn('n-idless-em');
        $idlessEmailNote->method('getType')->willReturn(Note::TYPE_EMAIL_RECEIVED);
        $idlessEmailNote->method('getParentType')->willReturn('Account');
        $idlessEmailNote->method('getParentId')->willReturn('acc-1');
        $idlessEmailNote->method('getRelatedType')->willReturn(null);
        $idlessEmailNote->method('getRelatedId')->willReturn(null);
        $idlessEmailNote->method('isInternal')->willReturn(false);
        $idlessEmailNote->method('getData')->willReturn((object) []);

        $halfPairParentNote = $this->createNoteStub('n-half', parentType: null, parentId: 'acc-1');

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getEntityById')->willReturnMap([
            ['Account', 'acc-1', $account],
            [Email::ENTITY_TYPE, 'em-secret', $secretEmail],
            [User::ENTITY_TYPE, 'pu-other-tenant', $this->createActorUserStub('pu-other-tenant', User::TYPE_PORTAL, true)],
        ]);

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(
            static fn (string|array $path): mixed => $path === ['scopes', 'Account', 'stream'] ? true : null
        );

        $crmAcl = $this->createMock(AclManager::class);
        $crmAcl->method('tryCheck')->willReturnMap([
            [$crmUser, 'Account', Table::ACTION_READ, true],
            [$crmUser, $account, Table::ACTION_READ, true],
            [$crmUser, $account, Table::ACTION_STREAM, true],
            [$crmUser, Note::ENTITY_TYPE, Table::ACTION_READ, true],
            [$crmUser, Email::ENTITY_TYPE, Table::ACTION_READ, true],
            [$crmUser, $secretEmail, Table::ACTION_READ, false],
        ]);

        $checker = new AccessChecker($em, $meta, $this->userAclManagerProvider);

        $this->assertFalse(
            $checker->checkNote($crmUser, $postWithSecretEmail, $crmAcl),
            'Audit Fix 1: Post note on readable parent carrying unreadable data->emailId must be denied.'
        );
        $this->assertFalse(
            $checker->checkNote($crmUser, $idlessEmailNote, $crmAcl),
            'Audit Fix 1: ID-less EmailReceived note on readable parent must fail closed for non-admin.'
        );
        $this->assertFalse(
            $checker->checkNote($crmUser, $halfPairParentNote, $crmAcl),
            'Audit Fix 1: One-sided parent half-pair (parentId without parentType) must fail closed.'
        );

        $spoofedEmailNotif = $this->createNotificationStub([
            'type' => Notification::TYPE_EMAIL_RECEIVED,
            'relatedType' => 'Account',
            'relatedId' => 'acc-1',
            'data' => (object) [],
        ]);
        $this->assertFalse(
            $checker->check($crmUser, $spoofedEmailNotif, $crmAcl),
            'Audit Fix 1: EmailReceived notification pointing only to non-Email relatedType without data->emailId must fail closed.'
        );

        // 2. Portal actor check must enforce entity-level ACL on OTHER Portal users (no cross-tenant leak!)
        $portalUser = $this->createUserStub('pu-self', isPortal: true, portalId: 'p-1');
        $otherPortalActor = $em->getEntityById(User::ENTITY_TYPE, 'pu-other-tenant');
        $portalAcl = $this->createMock(PortalAclManager::class);
        $portalAcl->method('tryCheck')->willReturnMap([
            [$portalUser, User::ENTITY_TYPE, Table::ACTION_READ, true],
            [$portalUser, $otherPortalActor, Table::ACTION_READ, false],
        ]);
        $portalAcl->method('checkField')->willReturn(true);
        $portalAcl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $this->assertFalse(
            $checker->checkActorUserNameRead($portalUser, 'pu-other-tenant', $portalAcl),
            'Audit Fix 2: Portal user must NOT read another tenant Portal user name when PortalAclManager denies entity read.'
        );

        // 3. Bidirectional Portal/CRM context mismatch fails closed across AccessChecker, Acl*, and OutputFilter
        $this->assertFalse(
            $checker->checkScopeRead($portalUser, 'Account', $crmAcl),
            'Audit Fix 3: Portal user with CRM AclManager must fail closed.'
        );
        $this->assertFalse(
            $checker->checkScopeRead($crmUser, 'Account', $portalAcl),
            'Audit Fix 3: CRM user with PortalAclManager must fail closed.'
        );

        $crmAclNotifChecker = new AclNotificationAccessChecker(
            $this->createMock(DefaultAccessChecker::class),
            $crmAcl,
            $checker,
        );
        $portalAclNotifChecker = new AclPortalNotificationAccessChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $portalAcl,
            $checker,
        );
        $dummyNotif = $this->createNotificationStub(['type' => Notification::TYPE_MESSAGE]);
        $dummyScopeData = $this->createMock(ScopeData::class);
        $this->assertFalse($crmAclNotifChecker->checkEntityRead($portalUser, $dummyNotif, $dummyScopeData));
        $this->assertFalse($crmAclNotifChecker->checkEntityDelete($portalUser, $dummyNotif, $dummyScopeData));
        $this->assertFalse($portalAclNotifChecker->checkEntityRead($crmUser, $dummyNotif, $dummyScopeData));
        $this->assertFalse($portalAclNotifChecker->checkEntityDelete($crmUser, $dummyNotif, $dummyScopeData));

        $mockChecker = $this->createMock(AccessChecker::class);
        $mockChecker->expects($this->once())
            ->method('sanitizeNotificationOutput')
            ->with($dummyNotif, $crmUser, null);
        $mockChecker->expects($this->once())->method('clearCache');
        (new NotificationOutputFilter($mockChecker, $crmUser, $portalAcl))->filter($dummyNotif);
    }

    /**
     * @param string[] $expectedIds
     * @param Entity[] $returnedEntities
     * @return RDBRepository<Entity>&MockObject
     */
    private function createBatchRdbRepositoryMock(
        string $entityType,
        array $expectedIds,
        array $returnedEntities,
    ): RDBRepository {
        /** @var RDBSelectBuilder<Entity, EntityCollection<Entity>>&MockObject $builder */
        $builder = $this->createMock(RDBSelectBuilder::class);
        $builder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection($returnedEntities, $entityType));

        /** @var RDBRepository<Entity>&MockObject $repo */
        $repo = $this->createMock(RDBRepository::class);
        $repo->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => $expectedIds])
            ->willReturn($builder);

        return $repo;
    }

    /**
     * @return Entity&MockObject
     */
    private function createEntityStub(string $id): Entity
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('hasId')->willReturn(true);
        $entity->method('getId')->willReturn($id);

        return $entity;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createRealNotification(array $values): Notification
    {
        $notification = new class(
            Notification::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                    'number' => ['type' => Entity::INT],
                    'createdAt' => ['type' => Entity::DATETIME],
                    'userId' => ['type' => Entity::FOREIGN_ID],
                    'read' => ['type' => Entity::BOOL],
                    'isFeatured' => ['type' => Entity::BOOL],
                    'groupType' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'groupedUnreadCount' => ['type' => Entity::INT, 'notStorable' => true],
                    'groupedCount' => ['type' => Entity::INT, 'notStorable' => true],
                    'relatedParentType' => ['type' => Entity::FOREIGN_TYPE],
                    'relatedParentId' => ['type' => Entity::FOREIGN_ID],
                    'relatedParentName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'relatedType' => ['type' => Entity::FOREIGN_TYPE],
                    'relatedId' => ['type' => Entity::FOREIGN_ID],
                    'relatedName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'createdById' => ['type' => Entity::FOREIGN_ID],
                    'createdByName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'data' => ['type' => Entity::JSON_OBJECT],
                    'noteData' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
                ],
            ],
            $this->entityManager,
        ) extends Notification {
            public function getCreatedBy(): ?Link
            {
                $id = $this->get('createdById');
                $name = $this->get('createdByName');

                return is_string($id) && $id !== ''
                    ? Link::create($id, is_string($name) ? $name : null)
                    : null;
            }

            public function getRelated(): ?LinkParent
            {
                $type = $this->get('relatedType');
                $id = $this->get('relatedId');

                return is_string($type) && $type !== '' && is_string($id) && $id !== ''
                    ? LinkParent::create($type, $id)
                    : null;
            }
        };
        $notification->set($values);

        return $notification;
    }

    /**
     * @param string[]|null $scopes
     */
    private function createUserStub(
        string $id,
        bool $isPortal = false,
        bool $isEffectiveAdmin = false,
        ?string $portalId = null,
        ?array $scopes = null,
    ): User {
        $user = $this->createMock(User::class);
        $user->method('hasId')->willReturn(true);
        $user->method('getId')->willReturn($id);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('isEffectiveAdmin')->willReturn($isEffectiveAdmin);
        $user->method('getPortalId')->willReturn($portalId);
        $user->method('getScopes')->willReturn($scopes);

        return $user;
    }

    private function createActorUserStub(
        string $id,
        ?string $type,
        bool $isActive,
    ): User {
        $actor = $this->createMock(User::class);
        $actor->method('hasId')->willReturn(true);
        $actor->method('getId')->willReturn($id);
        $actor->method('getType')->willReturn($type);
        $actor->method('isActive')->willReturn($isActive);

        return $actor;
    }

    private function createNoteStub(
        string $id,
        ?string $parentType = null,
        ?string $parentId = null,
        ?string $relatedType = null,
        ?string $relatedId = null,
        bool $isInternal = false,
    ): Note {
        $note = $this->createMock(Note::class);
        $note->method('hasId')->willReturn(true);
        $note->method('getId')->willReturn($id);
        $note->method('getParentType')->willReturn($parentType);
        $note->method('getParentId')->willReturn($parentId);
        $note->method('getRelatedType')->willReturn($relatedType);
        $note->method('getRelatedId')->willReturn($relatedId);
        $note->method('isInternal')->willReturn($isInternal);

        return $note;
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function createNotificationStub(array $attrs): Notification
    {
        $notification = $this->createMock(Notification::class);
        $notification->method('getType')->willReturn($attrs['type'] ?? null);
        $notification->method('getData')->willReturn($attrs['data'] ?? null);
        $notification->method('get')->willReturnCallback(
            fn (string $name): mixed => $attrs[$name] ?? null
        );

        return $notification;
    }
}
