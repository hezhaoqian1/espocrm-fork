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
use Espo\ORM\EntityManager;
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
        $this->aclManager->method('tryCheck')->willReturnMap([
            [$user, 'Account', Table::ACTION_READ, true],
            [$user, 'Opportunity', Table::ACTION_READ, false],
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
        $portalDefaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $portalDefaultChecker->method('checkEntityRead')->willReturn(true);

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->method('checkOwnershipOwn')->willReturn(true);

        $portalToolsChecker = $this->createMock(AccessChecker::class);
        $portalToolsChecker->expects($this->once())->method('check')->with($user, $notification, $portalAclManager)->willReturn(false);
        $portalToolsChecker->expects($this->once())->method('clearCache');

        $portalAclChecker = new AclPortalNotificationAccessChecker(
            $portalDefaultChecker,
            $portalAclManager,
            $portalToolsChecker,
        );

        $this->assertFalse($portalAclChecker->checkEntityRead($user, $notification, $scopeData));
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
        $portalDefaultChecker = $this->createMock(PortalDefaultAccessChecker::class);
        $portalDefaultChecker->method('checkEntityDelete')->willReturn(true);

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->method('checkOwnershipOwn')->willReturnOnConsecutiveCalls(false, true, true);

        $portalToolsChecker = $this->createMock(AccessChecker::class);
        $portalToolsChecker->expects($this->exactly(2))
            ->method('check')
            ->with($user, $notification, $portalAclManager)
            ->willReturnOnConsecutiveCalls(false, true);
        $portalToolsChecker->expects($this->exactly(2))->method('clearCache');

        $portalAclChecker = new AclPortalNotificationAccessChecker(
            $portalDefaultChecker,
            $portalAclManager,
            $portalToolsChecker,
        );

        $this->assertFalse($portalAclChecker->checkEntityDelete($user, $notification, $scopeData));
        $this->assertFalse($portalAclChecker->checkEntityDelete($user, $notification, $scopeData));
        $this->assertTrue($portalAclChecker->checkEntityDelete($user, $notification, $scopeData));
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
                    'relatedParentType' => ['type' => Entity::FOREIGN_TYPE],
                    'relatedParentId' => ['type' => Entity::FOREIGN_ID],
                    'relatedParentName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'relatedType' => ['type' => Entity::FOREIGN_TYPE],
                    'relatedId' => ['type' => Entity::FOREIGN_ID],
                    'relatedName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'createdById' => ['type' => Entity::FOREIGN_ID],
                    'createdByName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'data' => ['type' => Entity::JSON_OBJECT],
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
        $aclManager->method('tryCheck')->with($user, $otherUser, Table::ACTION_READ)->willReturn(false);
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
        $acl->method('tryCheck')->with($user, $contact, Table::ACTION_READ)->willReturn(false);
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

    /**
     * @param array<string, mixed> $values
     */
    private function createRealNotification(array $values): Notification
    {
        $notification = new Notification(
            Notification::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                    'relatedParentType' => ['type' => Entity::FOREIGN_TYPE],
                    'relatedParentId' => ['type' => Entity::FOREIGN_ID],
                    'relatedParentName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'relatedType' => ['type' => Entity::FOREIGN_TYPE],
                    'relatedId' => ['type' => Entity::FOREIGN_ID],
                    'relatedName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'createdById' => ['type' => Entity::FOREIGN_ID],
                    'createdByName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'data' => ['type' => Entity::JSON_OBJECT],
                ],
            ],
            $this->entityManager,
        );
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
