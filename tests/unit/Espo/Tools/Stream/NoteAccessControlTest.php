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

namespace tests\unit\Espo\Tools\Stream;

use Espo\Core\Acl;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\Select as SelectQuery;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Stream\NoteAccessControl;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class NoteAccessControlTest extends TestCase
{
    /** @var UserAclManagerProvider&MockObject */
    private UserAclManagerProvider $userAclManagerProvider;
    /** @var Metadata&MockObject */
    private Metadata $metadata;
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var Config&MockObject */
    private Config $config;
    private NoteAccessControl $noteAccessControl;

    protected function setUp(): void
    {
        $this->userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->config = $this->createMock(Config::class);

        $this->noteAccessControl = new NoteAccessControl(
            $this->userAclManagerProvider,
            $this->metadata,
        );
        $this->noteAccessControl->setEntityManager($this->entityManager);
        $this->noteAccessControl->setConfig($this->config);
    }

    public function testApplyFailsClosedOnNotAvailableForUpdateNote(): void
    {
        $user = $this->createUserStub('u1');
        $savedData = null;

        $note = $this->createCloningNote(
            Note::TYPE_UPDATE,
            'Opportunity',
            (object) [
                'fields' => ['stage', 'contacts'],
                'attributes' => (object) [
                    'was' => (object) ['stage' => 'Prospecting', 'contactsNames' => (object) ['c1' => 'Secret']],
                    'became' => (object) ['stage' => 'Closed Won', 'contactsNames' => (object) ['c1' => 'Secret']],
                ],
                'value' => 'Closed Won',
            ],
            $savedData,
        );

        $this->userAclManagerProvider->expects($this->once())
            ->method('get')
            ->with($user)
            ->willThrowException(new NotAvailable('No active portal.'));

        $this->noteAccessControl->apply($note, $user);

        $this->assertInstanceOf(stdClass::class, $savedData);
        $this->assertSame([], $savedData->fields);
        $this->assertEquals((object) [], $savedData->attributes->was);
        $this->assertEquals((object) [], $savedData->attributes->became);
        $this->assertFalse(property_exists($savedData, 'value'));
    }

    public function testApplyFailsClosedOnNotAvailableForCreateNote(): void
    {
        $user = $this->createUserStub('u1');
        $savedData = null;

        $note = $this->createCloningNote(
            Note::TYPE_CREATE,
            'Case',
            (object) [
                'statusField' => 'status',
                'statusValue' => 'New',
                'statusStyle' => 'primary',
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u2',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Secret Owner',
                Note::DATA_ATTR_ASSIGNED_USERS => [(object) ['id' => 'u2', 'name' => 'Secret Multi']],
            ],
            $savedData,
        );

        $this->userAclManagerProvider->expects($this->once())
            ->method('get')
            ->with($user)
            ->willThrowException(new NotAvailable('No active portal.'));

        $this->noteAccessControl->apply($note, $user);

        $this->assertInstanceOf(stdClass::class, $savedData);
        $this->assertNull($savedData->statusValue);
        $this->assertNull($savedData->statusStyle);
        $this->assertFalse(property_exists($savedData, Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($savedData, Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertFalse(property_exists($savedData, Note::DATA_ATTR_ASSIGNED_USERS));
    }

    public function testApplyFiltersUpdateFieldsAttributesAndStatusValue(): void
    {
        $user = $this->createUserStub('u1');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenFieldList')->with($user, 'Opportunity')->willReturn(['secretField']);
        $aclManager->method('getScopeForbiddenAttributeList')->with($user, 'Opportunity')->willReturn(['secretField']);
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool =>
                !($scope === 'Opportunity' && $field === 'stage')
        );

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->metadata->method('get')->with('scopes.Opportunity.statusField')->willReturn('stage');

        // 1. Missing fields / attributes defaults safely without crashing.
        $saved1 = null;
        $note1 = $this->createCloningNote(Note::TYPE_UPDATE, 'Opportunity', (object) [], $saved1);
        $this->noteAccessControl->apply($note1, $user);

        $this->assertInstanceOf(stdClass::class, $saved1);
        $this->assertSame([], $saved1->fields);
        $this->assertEquals((object) [], $saved1->attributes->was);
        $this->assertEquals((object) [], $saved1->attributes->became);

        // 2. Strips forbidden fields, forbidden attributes in was/became, and status value.
        $saved2 = null;
        $note2 = $this->createCloningNote(
            Note::TYPE_UPDATE,
            'Opportunity',
            (object) [
                'fields' => ['name', 'secretField'],
                'attributes' => (object) [
                    'was' => (object) ['name' => 'Old', 'secretField' => 'Old Secret'],
                    'became' => (object) ['name' => 'Deal', 'secretField' => 'Leaked'],
                ],
                'value' => 'Closed Won',
            ],
            $saved2,
        );

        $this->noteAccessControl->apply($note2, $user);

        $this->assertInstanceOf(stdClass::class, $saved2);
        $this->assertSame(['name'], $saved2->fields);
        $this->assertEquals((object) ['name' => 'Old'], $saved2->attributes->was);
        $this->assertEquals((object) ['name' => 'Deal'], $saved2->attributes->became);
        $this->assertFalse(property_exists($saved2, 'value'));
    }

    public function testScrubsCreatedByAndModifiedByActorsWithEntityFieldAndSystemAcl(): void
    {
        $viewer = $this->createUserStub('u-viewer');
        $allowedUser = $this->createUserEntity('u-allowed', 'Allowed Author', isSystem: false);
        $deniedUser = $this->createUserEntity('u-denied', 'Hidden Author', isSystem: false);
        $systemUser = $this->createUserEntity('u-sys-flag', 'System Bot', isSystem: true);

        $this->config->method('get')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'systemUserId' => 'system',
                'personNameFormat' => 'firstLast',
                default => null,
            }
        );

        $this->mockEntityManagerEntities(
            entitiesByType: [
                User::ENTITY_TYPE => [
                    'u-allowed' => $allowedUser,
                    'u-denied' => $deniedUser,
                    'u-sys-flag' => $systemUser,
                ],
            ],
        );

        // 1. User.name & User.gender forbidden -> allowed user keeps ID, loses name & gender; denied user loses all.
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->with($viewer, User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('tryCheck')->willReturnCallback(
            static fn (User $u, mixed $subject, ?string $action = null): bool =>
                $subject === $allowedUser
        );
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => match ($scope . ':' . $field) {
                'User:name' => false,
                'User:gender' => false,
                default => true,
            }
        );

        $this->userAclManagerProvider->method('get')->with($viewer)->willReturn($aclManager);

        $noteAllowed = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'createdById' => 'u-allowed',
            'createdByName' => 'Allowed Author',
            'createdByGender' => 'Female',
            'modifiedById' => 'u-allowed',
            'modifiedByName' => 'Allowed Author',
            'post' => 'Hello',
        ]);

        $noteDenied = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'createdById' => 'u-denied',
            'createdByName' => 'Hidden Author',
            'createdByGender' => 'Male',
            'modifiedById' => 'u-denied',
            'modifiedByName' => 'Hidden Author',
        ]);

        $noteConfigSystem = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'createdById' => 'system',
            'createdByName' => 'System',
            'createdByGender' => 'Neutral',
        ]);

        $noteFlagSystem = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'createdById' => 'u-sys-flag',
            'createdByName' => 'System Bot',
        ]);

        $this->noteAccessControl->apply($noteAllowed, $viewer);
        $this->noteAccessControl->apply($noteDenied, $viewer);
        $this->noteAccessControl->apply($noteConfigSystem, $viewer);
        $this->noteAccessControl->apply($noteFlagSystem, $viewer);

        $this->assertSame('u-allowed', $noteAllowed->get('createdById'));
        $this->assertNull($noteAllowed->get('createdByName'));
        $this->assertNull($noteAllowed->get('createdByGender'));
        $this->assertSame('u-allowed', $noteAllowed->get('modifiedById'));
        $this->assertNull($noteAllowed->get('modifiedByName'));
        $this->assertSame('Hello', $noteAllowed->getPost());

        $this->assertNull($noteDenied->get('createdById'));
        $this->assertNull($noteDenied->get('createdByName'));
        $this->assertNull($noteDenied->get('createdByGender'));
        $this->assertNull($noteDenied->get('modifiedById'));
        $this->assertNull($noteDenied->get('modifiedByName'));

        // Both configured systemUserId and isSystem() user are preserved.
        $this->assertSame('system', $noteConfigSystem->get('createdById'));
        $this->assertSame('System', $noteConfigSystem->get('createdByName'));
        $this->assertSame('u-sys-flag', $noteFlagSystem->get('createdById'));
        $this->assertSame('System Bot', $noteFlagSystem->get('createdByName'));
    }

    public function testPreservesAuthorizedSoftDeletedUserActorAndClearsDeniedSoftDeletedUser(): void
    {
        $viewer = $this->createUserStub('u-viewer');
        $deletedAllowed = $this->createUserEntity('u-del-ok', 'Deleted Colleague', isSystem: false);
        $deletedDenied = $this->createUserEntity('u-del-no', 'Deleted Outsider', isSystem: false);
        $deletedSystem = $this->createUserEntity('u-del-sys', 'Deleted System', isSystem: true);

        $this->config->method('get')->willReturnCallback(
            static fn (string $key): mixed => $key === 'personNameFormat' ? 'firstLast' : null
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->with($viewer, User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('tryCheck')->willReturnCallback(
            static fn (User $u, mixed $subject, ?string $action = null): bool =>
                $subject === $deletedAllowed
        );
        $this->userAclManagerProvider->method('get')->with($viewer)->willReturn($aclManager);

        $this->mockEntityManagerEntities(
            entitiesByType: [User::ENTITY_TYPE => []],
            deletedUsersById: [
                'u-del-ok' => $deletedAllowed,
                'u-del-no' => $deletedDenied,
                'u-del-sys' => $deletedSystem,
            ],
        );

        $noteAllowed = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'createdById' => 'u-del-ok',
            'createdByName' => 'Deleted Colleague',
            'createdByGender' => 'Female',
        ]);
        $noteDenied = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'createdById' => 'u-del-no',
            'createdByName' => 'Deleted Outsider',
            'createdByGender' => 'Male',
        ]);
        $noteHardDeleted = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'createdById' => 'u-hard-deleted',
            'createdByName' => 'Hard Deleted',
        ]);
        $noteDeletedSystem = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'createdById' => 'u-del-sys',
            'createdByName' => 'Deleted System',
        ]);

        $this->noteAccessControl->apply($noteAllowed, $viewer);
        $this->noteAccessControl->apply($noteDenied, $viewer);
        $this->noteAccessControl->apply($noteHardDeleted, $viewer);
        $this->noteAccessControl->apply($noteDeletedSystem, $viewer);

        $this->assertSame('u-del-ok', $noteAllowed->get('createdById'));
        $this->assertSame('Deleted Colleague', $noteAllowed->get('createdByName'));
        $this->assertSame('Female', $noteAllowed->get('createdByGender'));

        $this->assertNull($noteDenied->get('createdById'));
        $this->assertNull($noteDenied->get('createdByName'));
        $this->assertNull($noteDenied->get('createdByGender'));

        $this->assertNull($noteHardDeleted->get('createdById'));
        $this->assertNull($noteHardDeleted->get('createdByName'));

        $this->assertSame('u-del-sys', $noteDeletedSystem->get('createdById'));
        $this->assertSame('Deleted System', $noteDeletedSystem->get('createdByName'));
    }

    public function testSuperAdminBypassesActorScrubOnlyWhenEffectiveAdminWithFullUserAcl(): void
    {
        // 1. Unrestricted SuperAdmin preserves actor without DB lookup.
        $superAdmin = $this->createUserStub('u-super', isSuperAdmin: true, isEffectiveAdmin: true);

        $userAcl = $this->createMock(Acl::class);
        $userAcl->method('checkAdmin')->willReturn(true);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->with($superAdmin, User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $aclManager->method('createUserAcl')->with($superAdmin)->willReturn($userAcl);
        $aclManager->method('getLevel')->with($superAdmin, User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(Table::LEVEL_ALL);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('checkField')->willReturn(true);

        $this->userAclManagerProvider->method('get')->with($superAdmin)->willReturn($aclManager);
        $this->entityManager->expects($this->never())->method('getEntityById');

        $note1 = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'createdById' => 'u-other',
            'createdByName' => 'Other User',
            'createdByGender' => 'Female',
        ]);

        $this->noteAccessControl->apply($note1, $superAdmin);

        $this->assertSame('u-other', $note1->get('createdById'));
        $this->assertSame('Other User', $note1->get('createdByName'));
        $this->assertSame('Female', $note1->get('createdByGender'));

        // 2. Scoped OAuth SuperAdmin (User read level != ALL) MUST NOT bypass actor scrubbing.
        $this->setUp();
        $scopedSuper = $this->createUserStub('u-super-scoped', isSuperAdmin: true, isEffectiveAdmin: true);

        $scopedUserAcl = $this->createMock(Acl::class);
        $scopedUserAcl->method('checkAdmin')->willReturn(true);

        $scopedAclManager = $this->createMock(AclManager::class);
        $scopedAclManager->method('checkScope')->with($scopedSuper, User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(true);
        $scopedAclManager->method('createUserAcl')->with($scopedSuper)->willReturn($scopedUserAcl);
        $scopedAclManager->method('getLevel')->with($scopedSuper, User::ENTITY_TYPE, Table::ACTION_READ)->willReturn(Table::LEVEL_OWN);
        $scopedAclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $scopedAclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $scopedAclManager->method('checkField')->willReturn(true);
        $scopedAclManager->method('tryCheck')->willReturn(false);

        $this->userAclManagerProvider->method('get')->with($scopedSuper)->willReturn($scopedAclManager);
        $otherUser = $this->createUserEntity('u-other', 'Other User', isSystem: false);
        $this->mockEntityManagerEntities([User::ENTITY_TYPE => ['u-other' => $otherUser]]);

        $note2 = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'createdById' => 'u-other',
            'createdByName' => 'Other User',
            'createdByGender' => 'Female',
        ]);

        $this->noteAccessControl->apply($note2, $scopedSuper);

        $this->assertNull($note2->get('createdById'));
        $this->assertNull($note2->get('createdByName'));
        $this->assertNull($note2->get('createdByGender'));
    }

    public function testUserActorScrubbingFailsClosedOnNotImplemented(): void
    {
        $viewer = $this->createUserStub('u-viewer');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->willThrowException(new NotImplemented());
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('checkField')->willReturn(true);

        $this->userAclManagerProvider->method('get')->with($viewer)->willReturn($aclManager);
        $this->mockEntityManagerEntities([
            User::ENTITY_TYPE => ['u-other' => $this->createUserEntity('u-other', 'Other', isSystem: false)],
        ]);

        $note = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'createdById' => 'u-other',
            'createdByName' => 'Other',
            'createdByGender' => 'Male',
        ]);

        $this->noteAccessControl->apply($note, $viewer);

        $this->assertNull($note->get('createdById'));
        $this->assertNull($note->get('createdByName'));
        $this->assertNull($note->get('createdByGender'));
    }

    public function testRedactsLegacyTypeStatusValueAndStyleWhenForbidden(): void
    {
        $user = $this->createUserStub('u1');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $scope): array => $scope === 'Task' ? ['status'] : []
        );
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => match ($scope . ':' . $field) {
                'Opportunity:stage' => false,
                'Case:customStatus' => false,
                'Case:status' => true,
                'Lead:status' => true,
                default => true,
            }
        );

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->metadata->method('get')->willReturnCallback(
            static fn (string $key): ?string => match ($key) {
                'scopes.Opportunity.statusField' => 'stage',
                'scopes.Case.statusField' => 'status',
                'scopes.Lead.statusField' => 'status',
                'scopes.Task.statusField' => 'status',
                default => null,
            }
        );

        $noteForbiddenMetadata = $this->createRealNote([
            'type' => Note::TYPE_STATUS,
            'parentType' => 'Opportunity',
            'parentId' => 'o1',
            'data' => (object) ['value' => 'Closed Won', 'style' => 'success'],
        ]);

        $noteForbiddenDataField = $this->createRealNote([
            'type' => Note::TYPE_STATUS,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'data' => (object) ['field' => 'customStatus', 'value' => 'Escalated', 'style' => 'danger'],
        ]);

        $noteForbiddenList = $this->createRealNote([
            'type' => Note::TYPE_STATUS,
            'parentType' => 'Task',
            'parentId' => 't1',
            'data' => (object) ['value' => 'Completed', 'style' => 'success'],
        ]);

        $noteAllowed = $this->createRealNote([
            'type' => Note::TYPE_STATUS,
            'parentType' => 'Lead',
            'parentId' => 'l1',
            'data' => (object) ['field' => 'status', 'value' => 'Assigned', 'style' => 'primary'],
        ]);

        foreach ([$noteForbiddenMetadata, $noteForbiddenDataField, $noteForbiddenList, $noteAllowed] as $note) {
            $this->noteAccessControl->apply($note, $user);
        }

        $this->assertFalse(property_exists($noteForbiddenMetadata->getData(), 'value'));
        $this->assertFalse(property_exists($noteForbiddenMetadata->getData(), 'style'));

        $this->assertFalse(property_exists($noteForbiddenDataField->getData(), 'value'));
        $this->assertFalse(property_exists($noteForbiddenDataField->getData(), 'style'));

        $this->assertFalse(property_exists($noteForbiddenList->getData(), 'value'));
        $this->assertFalse(property_exists($noteForbiddenList->getData(), 'style'));

        $this->assertSame('Assigned', $noteAllowed->getData()->value);
        $this->assertSame('primary', $noteAllowed->getData()->style);
    }

    public function testTypeAssignAndCreateScrubsAllAssignFieldsWhenParentFieldAttrOrLinkForbidden(): void
    {
        $user = $this->createUserStub('u1');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $scope): array =>
                $scope === 'Case' ? ['assignedUserId', 'assignedUsersIds'] : []
        );
        $aclManager->method('getScopeForbiddenLinkList')->willReturnCallback(
            static fn (User $u, string $scope): array =>
                $scope === 'Task' ? [Field::ASSIGNED_USER, 'assignedUsers'] : []
        );
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => match ($scope . ':' . $field) {
                'Opportunity:assignedUser' => false,
                'Opportunity:assignedUsers' => false,
                'Opportunity:stage' => false,
                default => true,
            }
        );

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->metadata->method('get')->willReturn(null);

        $assignSingle = $this->createRealNote([
            'type' => Note::TYPE_ASSIGN,
            'parentType' => 'Opportunity',
            'parentId' => 'o1',
            'data' => (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u-secret',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Secret Owner',
            ],
        ]);

        $assignMulti = $this->createRealNote([
            'type' => Note::TYPE_ASSIGN,
            'parentType' => 'Opportunity',
            'parentId' => 'o1',
            'data' => (object) [
                Note::DATA_ATTR_ADDED_ASSIGNED_USERS => [(object) ['id' => 'u2', 'name' => 'Secret Added']],
                Note::DATA_ATTR_REMOVED_ASSIGNED_USERS => [(object) ['id' => 'u3', 'name' => 'Secret Removed']],
            ],
        ]);

        $assignByForbiddenAttr = $this->createRealNote([
            'type' => Note::TYPE_ASSIGN,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'data' => (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u-other',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Secret Assignee',
                Note::DATA_ATTR_ASSIGNED_USERS => [['id' => 'u-other', 'name' => 'Secret Assignee']],
            ],
        ]);

        $assignByForbiddenLink = $this->createRealNote([
            'type' => Note::TYPE_ASSIGN,
            'parentType' => 'Task',
            'parentId' => 't1',
            'data' => (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u-other',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Secret Assignee',
                Note::DATA_ATTR_ADDED_ASSIGNED_USERS => [(object) ['id' => 'u2', 'name' => 'Secret Added']],
            ],
        ]);

        $createNote = $this->createRealNote([
            'type' => Note::TYPE_CREATE,
            'parentType' => 'Opportunity',
            'parentId' => 'o1',
            'data' => (object) [
                Note::DATA_ATTR_STATUS_FIELD => 'stage',
                Note::DATA_ATTR_STATUS_VALUE => 'Closed Won',
                'statusStyle' => 'success',
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u-secret',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Secret Owner',
                Note::DATA_ATTR_ASSIGNED_USERS => [(object) ['id' => 'u2', 'name' => 'Secret Multi']],
            ],
        ]);

        foreach ([$assignSingle, $assignMulti, $assignByForbiddenAttr, $assignByForbiddenLink, $createNote] as $note) {
            $this->noteAccessControl->apply($note, $user);
        }

        $this->assertFalse(property_exists($assignSingle->getData(), Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($assignSingle->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));

        $this->assertFalse(property_exists($assignMulti->getData(), Note::DATA_ATTR_ADDED_ASSIGNED_USERS));
        $this->assertFalse(property_exists($assignMulti->getData(), Note::DATA_ATTR_REMOVED_ASSIGNED_USERS));

        $this->assertFalse(property_exists($assignByForbiddenAttr->getData(), Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($assignByForbiddenAttr->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertFalse(property_exists($assignByForbiddenAttr->getData(), Note::DATA_ATTR_ASSIGNED_USERS));

        $this->assertFalse(property_exists($assignByForbiddenLink->getData(), Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($assignByForbiddenLink->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertFalse(property_exists($assignByForbiddenLink->getData(), Note::DATA_ATTR_ADDED_ASSIGNED_USERS));

        $this->assertNull($createNote->getData()->statusValue);
        $this->assertNull($createNote->getData()->statusStyle);
        $this->assertFalse(property_exists($createNote->getData(), Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($createNote->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertFalse(property_exists($createNote->getData(), Note::DATA_ATTR_ASSIGNED_USERS));
    }

    public function testEmailReceivedAndSentRedactsForbiddenFieldsAndEnforcesEmailAndPersonEntityAcl(): void
    {
        $user = $this->createUserStub('u-viewer');
        $email1 = $this->createTargetEntity(Email::ENTITY_TYPE, 'e1');
        $email2 = $this->createTargetEntity(Email::ENTITY_TYPE, 'e2');
        $contactAllowed = $this->createTargetEntity('Contact', 'ct-allowed', ['firstName', 'lastName', 'emailAddress']);
        $contactDenied = $this->createTargetEntity('Contact', 'ct-denied', ['firstName', 'lastName', 'emailAddress']);
        $senderUser = $this->createUserEntity('u-sender', 'Sender Agent', isSystem: false);

        $this->config->method('get')->willReturnCallback(
            static fn (string $key): mixed => $key === 'personNameFormat' ? 'firstLast' : null
        );

        $this->mockEntityManagerEntities([
            Email::ENTITY_TYPE => ['e1' => $email1, 'e2' => $email2],
            'Contact' => ['ct-allowed' => $contactAllowed, 'ct-denied' => $contactDenied],
            User::ENTITY_TYPE => ['u-sender' => $senderUser],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('tryCheck')->willReturnCallback(
            static fn (User $u, mixed $subject, ?string $action = null): bool =>
                $subject !== $contactDenied
        );
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => match ($scope . ':' . $field) {
                'Email:subject' => false,
                'Email:bodyPlain' => false,
                default => true,
            }
        );

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        $emailReceivedAllowedPerson = $this->createRealNote([
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'e1',
            'relatedName' => 'Secret Subject',
            'post' => 'Secret email body',
            'data' => (object) [
                'emailId' => 'e1',
                'emailName' => 'Secret Subject',
                Note::DATA_ATTR_PERSON_TYPE => 'Contact',
                Note::DATA_ATTR_PERSON_ID => 'ct-allowed',
                Note::DATA_ATTR_PERSON_NAME => 'Alice Allowed',
                Note::DATA_ATTR_FROM_STRING => 'alice@example.com',
            ],
        ]);

        $emailSentDeniedPerson = $this->createRealNote([
            'type' => Note::TYPE_EMAIL_SENT,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'e2',
            'relatedName' => 'Secret Sent Subject',
            'createdById' => 'u-sender',
            'createdByName' => 'Sender Agent',
            'post' => 'Secret sent body',
            'data' => (object) [
                'emailId' => 'e2',
                'emailName' => 'Secret Sent Subject',
                Note::DATA_ATTR_PERSON_TYPE => 'Contact',
                Note::DATA_ATTR_PERSON_ID => 'ct-denied',
                Note::DATA_ATTR_PERSON_NAME => 'Secret Bob',
                Note::DATA_ATTR_FROM_STRING => 'bob@example.com',
            ],
        ]);

        $this->noteAccessControl->apply($emailReceivedAllowedPerson, $user);
        $this->noteAccessControl->apply($emailSentDeniedPerson, $user);

        // Subject, relatedName, body redacted on both.
        $this->assertNull($emailReceivedAllowedPerson->get('relatedName'));
        $this->assertNull($emailReceivedAllowedPerson->getPost());
        $this->assertFalse(property_exists($emailReceivedAllowedPerson->getData(), 'emailName'));
        // Allowed person preserved.
        $this->assertSame('Contact', $emailReceivedAllowedPerson->getData()->personEntityType);
        $this->assertSame('ct-allowed', $emailReceivedAllowedPerson->getData()->personEntityId);
        $this->assertSame('Alice Allowed', $emailReceivedAllowedPerson->getData()->personEntityName);
        $this->assertSame('alice@example.com', $emailReceivedAllowedPerson->getData()->fromString);

        // Denied person scrubbed completely AND createdBy cleared on EmailSent.
        $this->assertNull($emailSentDeniedPerson->get('relatedName'));
        $this->assertNull($emailSentDeniedPerson->getPost());
        $this->assertFalse(property_exists($emailSentDeniedPerson->getData(), 'emailName'));
        $this->assertFalse(property_exists($emailSentDeniedPerson->getData(), Note::DATA_ATTR_PERSON_TYPE));
        $this->assertFalse(property_exists($emailSentDeniedPerson->getData(), Note::DATA_ATTR_PERSON_ID));
        $this->assertFalse(property_exists($emailSentDeniedPerson->getData(), Note::DATA_ATTR_PERSON_NAME));
        $this->assertNull($emailSentDeniedPerson->get('createdById'));
        $this->assertNull($emailSentDeniedPerson->get('createdByName'));
    }

    public function testEmailReceivedRedactsPersonAndNonSystemCreatedByWhenEmailFromForbidden(): void
    {
        $user = $this->createUserStub('u-viewer');
        $email = $this->createTargetEntity(Email::ENTITY_TYPE, 'e1');
        $author = $this->createUserEntity('u-author', 'Human Author', isSystem: false);

        $this->config->method('get')->willReturnCallback(
            static fn (string $key): mixed => $key === 'personNameFormat' ? 'firstLast' : null
        );
        $this->mockEntityManagerEntities([
            Email::ENTITY_TYPE => ['e1' => $email],
            User::ENTITY_TYPE => ['u-author' => $author],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool =>
                !($scope === Email::ENTITY_TYPE && $field === 'from')
        );

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        $note = $this->createRealNote([
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'createdById' => 'u-author',
            'createdByName' => 'Human Author',
            'createdByGender' => 'Female',
            'post' => 'Allowed body',
            'data' => (object) [
                'emailId' => 'e1',
                'emailName' => 'Allowed Subject',
                Note::DATA_ATTR_PERSON_TYPE => 'Contact',
                Note::DATA_ATTR_PERSON_ID => 'ct1',
                Note::DATA_ATTR_PERSON_NAME => 'Hidden Sender',
                Note::DATA_ATTR_FROM_STRING => 'hidden@example.com',
            ],
        ]);

        $this->noteAccessControl->apply($note, $user);

        $this->assertSame('Allowed Subject', $note->getData()->emailName);
        $this->assertSame('Allowed body', $note->getPost());
        $this->assertFalse(property_exists($note->getData(), Note::DATA_ATTR_PERSON_NAME));
        $this->assertFalse(property_exists($note->getData(), Note::DATA_ATTR_PERSON_TYPE));
        $this->assertFalse(property_exists($note->getData(), Note::DATA_ATTR_PERSON_ID));
        $this->assertFalse(property_exists($note->getData(), Note::DATA_ATTR_FROM_STRING));
        $this->assertNull($note->get('createdById'));
        $this->assertNull($note->get('createdByName'));
        $this->assertNull($note->get('createdByGender'));
    }

    public function testEmailOrphanPersonEntityNameAndFromAddressForbiddenAttrAcl(): void
    {
        $user = $this->createUserStub('u-viewer');
        $email = $this->createTargetEntity(Email::ENTITY_TYPE, 'e1');
        $this->mockEntityManagerEntities([Email::ENTITY_TYPE => ['e1' => $email]]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $scope): array =>
                $scope === Email::ENTITY_TYPE ? ['fromAddress'] : []
        );

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        $note = $this->createRealNote([
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'data' => (object) [
                'emailId' => 'e1',
                'emailName' => 'Public Subject',
                // Orphan personEntityName without personEntityType / personEntityId.
                Note::DATA_ATTR_PERSON_NAME => 'Orphan Secret Sender',
                // fromString must be redacted when Email.fromAddress is forbidden.
                Note::DATA_ATTR_FROM_STRING => 'secret@example.com',
            ],
        ]);

        $this->noteAccessControl->apply($note, $user);

        $this->assertSame('Public Subject', $note->getData()->emailName);
        $this->assertFalse(property_exists($note->getData(), Note::DATA_ATTR_PERSON_NAME));
        $this->assertFalse(property_exists($note->getData(), Note::DATA_ATTR_FROM_STRING));
    }

    public function testEmailAttachmentsAndMetadataScrubbedWhenEmailScopeOrAttachmentsDenied(): void
    {
        $user = $this->createUserStub('u-viewer');

        // 1. Email scope denied -> strips emailId, relatedId, emailName, post, attachmentsIds/Names/Types & data.attachmentsIds.
        $aclScopeDenied = $this->createMock(AclManager::class);
        $aclScopeDenied->method('checkScope')->willReturnCallback(
            static fn (User $u, string $scope): bool => $scope !== Email::ENTITY_TYPE
        );
        $aclScopeDenied->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclScopeDenied->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclScopeDenied->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclScopeDenied->method('checkField')->willReturn(true);
        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclScopeDenied);

        $emailNote = $this->createRealNote([
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'e1',
            'relatedName' => 'Secret Email',
            'post' => 'Secret Body',
            'attachmentsIds' => ['att-1'],
            'attachmentsNames' => (object) ['att-1' => 'secret-contract.pdf'],
            'attachmentsTypes' => (object) ['att-1' => 'application/pdf'],
            'data' => (object) [
                'emailId' => 'e1',
                'emailName' => 'Secret Email',
                'attachmentsIds' => ['att-1'],
                'hasAttachment' => true,
            ],
        ]);

        $this->noteAccessControl->apply($emailNote, $user);

        $this->assertNull($emailNote->get('relatedId'));
        $this->assertNull($emailNote->get('relatedName'));
        $this->assertNull($emailNote->getPost());
        $this->assertNull($emailNote->get('attachmentsIds'));
        $this->assertNull($emailNote->get('attachmentsNames'));
        $this->assertNull($emailNote->get('attachmentsTypes'));
        $this->assertFalse(property_exists($emailNote->getData(), 'emailId'));
        $this->assertFalse(property_exists($emailNote->getData(), 'emailName'));
        $this->assertFalse(property_exists($emailNote->getData(), 'attachmentsIds'));
        $this->assertFalse(property_exists($emailNote->getData(), 'hasAttachment'));

        // 2. Non-email note with data->emailId also triggers email ACL scrubbing.
        $legacyWrappedEmailNote = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'post' => 'Wrapped email body',
            'data' => (object) [
                'emailId' => 'e2',
                'emailName' => 'Wrapped Subject',
            ],
        ]);

        $this->noteAccessControl->apply($legacyWrappedEmailNote, $user);

        $this->assertNull($legacyWrappedEmailNote->getPost());
        $this->assertFalse(property_exists($legacyWrappedEmailNote->getData(), 'emailId'));
        $this->assertFalse(property_exists($legacyWrappedEmailNote->getData(), 'emailName'));
    }

    public function testFailsClosedOnNotAvailableAcrossNoteTypes(): void
    {
        $user = $this->createUserStub('portal-no-active');

        $this->userAclManagerProvider->method('get')
            ->with($user)
            ->willThrowException(new NotAvailable('No active portal.'));

        $postNote = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'createdById' => 'u-other',
            'createdByName' => 'Secret Author',
            'createdByGender' => 'Female',
            'modifiedById' => 'u-mod',
            'modifiedByName' => 'Secret Modifier',
        ]);

        $statusNote = $this->createRealNote([
            'type' => Note::TYPE_STATUS,
            'parentType' => 'Case',
            'data' => (object) ['field' => 'status', 'value' => 'Closed', 'style' => 'success'],
        ]);

        $assignNote = $this->createRealNote([
            'type' => Note::TYPE_ASSIGN,
            'parentType' => 'Case',
            'data' => (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u2',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Secret Assignee',
                Note::DATA_ATTR_ADDED_ASSIGNED_USERS => [(object) ['id' => 'u2', 'name' => 'Secret']],
                Note::DATA_ATTR_REMOVED_ASSIGNED_USERS => [(object) ['id' => 'u3', 'name' => 'Secret']],
            ],
        ]);

        $createNote = $this->createRealNote([
            'type' => Note::TYPE_CREATE,
            'parentType' => 'Case',
            'data' => (object) [
                Note::DATA_ATTR_STATUS_FIELD => 'status',
                Note::DATA_ATTR_STATUS_VALUE => 'New',
                'statusStyle' => 'primary',
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u2',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Secret Assignee',
                Note::DATA_ATTR_ASSIGNED_USERS => [(object) ['id' => 'u2', 'name' => 'Secret']],
            ],
        ]);

        $emailReceivedNote = $this->createRealNote([
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => 'Case',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'e1',
            'relatedName' => 'Secret Email',
            'post' => 'Secret Email Body',
            'attachmentsIds' => ['att-mail'],
            'attachmentsNames' => (object) ['att-mail' => 'secret.pdf'],
            'attachmentsTypes' => (object) ['att-mail' => 'application/pdf'],
            'data' => (object) [
                'emailId' => 'e1',
                'emailName' => 'Secret Email',
                'attachmentsIds' => ['att-mail'],
                'hasAttachment' => true,
                Note::DATA_ATTR_PERSON_TYPE => 'Contact',
                Note::DATA_ATTR_PERSON_ID => 'ct1',
                Note::DATA_ATTR_PERSON_NAME => 'Secret Person',
                Note::DATA_ATTR_FROM_STRING => 'secret@example.com',
            ],
        ]);

        $emailSentNote = $this->createRealNote([
            'type' => Note::TYPE_EMAIL_SENT,
            'parentType' => 'Case',
            'post' => 'Secret Sent Body',
            'createdById' => 'u2',
            'createdByName' => 'Secret Agent',
            'data' => (object) [
                'emailId' => 'e2',
                'emailName' => 'Secret Sent',
                Note::DATA_ATTR_PERSON_TYPE => 'User',
                Note::DATA_ATTR_PERSON_ID => 'u2',
                Note::DATA_ATTR_PERSON_NAME => 'Secret Agent',
                Note::DATA_ATTR_FROM_STRING => 'agent@example.com',
            ],
        ]);

        foreach ([$postNote, $statusNote, $assignNote, $createNote, $emailReceivedNote, $emailSentNote] as $note) {
            $this->noteAccessControl->apply($note, $user);
        }

        $this->assertNull($postNote->get('createdById'));
        $this->assertNull($postNote->get('createdByName'));
        $this->assertNull($postNote->get('createdByGender'));
        $this->assertNull($postNote->get('modifiedById'));
        $this->assertNull($postNote->get('modifiedByName'));

        $this->assertFalse(property_exists($statusNote->getData(), 'value'));
        $this->assertFalse(property_exists($statusNote->getData(), 'style'));

        $this->assertFalse(property_exists($assignNote->getData(), Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($assignNote->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertFalse(property_exists($assignNote->getData(), Note::DATA_ATTR_ADDED_ASSIGNED_USERS));
        $this->assertFalse(property_exists($assignNote->getData(), Note::DATA_ATTR_REMOVED_ASSIGNED_USERS));

        $this->assertNull($createNote->getData()->statusValue);
        $this->assertNull($createNote->getData()->statusStyle);
        $this->assertFalse(property_exists($createNote->getData(), Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($createNote->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertFalse(property_exists($createNote->getData(), Note::DATA_ATTR_ASSIGNED_USERS));

        $this->assertNull($emailReceivedNote->get('relatedId'));
        $this->assertNull($emailReceivedNote->get('relatedName'));
        $this->assertNull($emailReceivedNote->getPost());
        $this->assertNull($emailReceivedNote->get('attachmentsIds'));
        $this->assertNull($emailReceivedNote->get('attachmentsNames'));
        $this->assertNull($emailReceivedNote->get('attachmentsTypes'));
        $this->assertFalse(property_exists($emailReceivedNote->getData(), 'emailId'));
        $this->assertFalse(property_exists($emailReceivedNote->getData(), 'emailName'));
        $this->assertFalse(property_exists($emailReceivedNote->getData(), 'attachmentsIds'));
        $this->assertFalse(property_exists($emailReceivedNote->getData(), 'hasAttachment'));
        $this->assertFalse(property_exists($emailReceivedNote->getData(), Note::DATA_ATTR_PERSON_NAME));
        $this->assertFalse(property_exists($emailReceivedNote->getData(), Note::DATA_ATTR_PERSON_TYPE));
        $this->assertFalse(property_exists($emailReceivedNote->getData(), Note::DATA_ATTR_PERSON_ID));
        $this->assertFalse(property_exists($emailReceivedNote->getData(), Note::DATA_ATTR_FROM_STRING));

        $this->assertNull($emailSentNote->getPost());
        $this->assertNull($emailSentNote->get('createdById'));
        $this->assertNull($emailSentNote->get('createdByName'));
        $this->assertFalse(property_exists($emailSentNote->getData(), 'emailId'));
        $this->assertFalse(property_exists($emailSentNote->getData(), 'emailName'));
        $this->assertFalse(property_exists($emailSentNote->getData(), Note::DATA_ATTR_PERSON_NAME));
        $this->assertFalse(property_exists($emailSentNote->getData(), Note::DATA_ATTR_PERSON_TYPE));
        $this->assertFalse(property_exists($emailSentNote->getData(), Note::DATA_ATTR_PERSON_ID));
        $this->assertFalse(property_exists($emailSentNote->getData(), Note::DATA_ATTR_FROM_STRING));
    }

    public function testEmailNoteDoesNotCallSetDataWhenUnmodified(): void
    {
        $user = $this->createUserStub('u-viewer');
        $email = $this->createTargetEntity(Email::ENTITY_TYPE, 'e1');
        $contact = $this->createTargetEntity('Contact', 'ct-allowed');

        $this->mockEntityManagerEntities([
            Email::ENTITY_TYPE => ['e1' => $email],
            'Contact' => ['ct-allowed' => $contact],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')->willReturn(true);
        $aclManager->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getScopeForbiddenLinkList')->willReturn([]);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        $emailNote = $this->createMock(Note::class);
        $emailNote->method('getType')->willReturn(Note::TYPE_EMAIL_RECEIVED);
        $emailNote->method('getParentType')->willReturn('Case');
        $emailNote->method('getData')->willReturn((object) [
            'emailId' => 'e1',
            'emailName' => 'Subject',
            Note::DATA_ATTR_PERSON_TYPE => 'Contact',
            Note::DATA_ATTR_PERSON_ID => 'ct-allowed',
            Note::DATA_ATTR_PERSON_NAME => 'Exact Contact',
        ]);
        $emailNote->expects($this->never())->method('setData');

        $this->noteAccessControl->apply($emailNote, $user);
    }

    /**
     * @return User&MockObject
     */
    private function createUserStub(
        string $id,
        bool $isSuperAdmin = false,
        bool $isEffectiveAdmin = false,
    ): User {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('hasId')->willReturn(true);
        $user->method('isSuperAdmin')->willReturn($isSuperAdmin);
        $user->method('isEffectiveAdmin')->willReturn($isEffectiveAdmin);

        return $user;
    }

    private function createUserEntity(string $id, string $name, bool $isSystem): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('hasId')->willReturn(true);
        $user->method('isSystem')->willReturn($isSystem);
        $user->method('hasAttribute')->willReturn(false);
        $user->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                'id' => $id,
                Field::NAME => $name,
                default => null,
            }
        );

        return $user;
    }

    /**
     * @param string[] $extraAttributes
     */
    private function createTargetEntity(string $entityType, string $id, array $extraAttributes = []): Entity
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn($entityType);
        $entity->method('getId')->willReturn($id);
        $entity->method('hasAttribute')->willReturnCallback(
            static fn (string $attr): bool => in_array($attr, $extraAttributes, true)
        );

        return $entity;
    }

    /**
     * @param array<string, array<string, Entity>> $entitiesByType
     * @param array<string, User> $deletedUsersById
     */
    private function mockEntityManagerEntities(array $entitiesByType, array $deletedUsersById = []): void
    {
        $repos = [];

        foreach (array_keys($entitiesByType) as $entityType) {
            $repo = $this->createMock(RDBRepository::class);

            if ($entityType === User::ENTITY_TYPE) {
                $repo->method('clone')->willReturnCallback(
                    function (SelectQuery $query) use ($deletedUsersById): RDBSelectBuilder {
                        $raw = $query->getRaw();
                        $id = $raw['whereClause']['id'] ?? null;
                        $found = is_string($id) ? ($deletedUsersById[$id] ?? null) : null;

                        $rdbSelect = $this->createMock(RDBSelectBuilder::class);
                        $rdbSelect->method('findOne')->willReturn($found);

                        return $rdbSelect;
                    }
                );
            }

            $repos[$entityType] = $repo;
        }

        $this->entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => isset($repos[$type])
        );
        $this->entityManager->method('getRepository')->willReturnCallback(
            static fn (string $type): RDBRepository => $repos[$type]
        );
        $this->entityManager->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => $entitiesByType[$type][$id] ?? null
        );
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createRealNote(array $attributes): Note
    {
        $note = new Note(
            Note::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => CoreEntity::ID],
                    'type' => ['type' => CoreEntity::VARCHAR],
                    'parentType' => ['type' => CoreEntity::FOREIGN_TYPE],
                    'parentId' => ['type' => CoreEntity::FOREIGN_ID],
                    'parentName' => ['type' => CoreEntity::VARCHAR, 'notStorable' => true],
                    'relatedType' => ['type' => CoreEntity::FOREIGN_TYPE],
                    'relatedId' => ['type' => CoreEntity::FOREIGN_ID],
                    'relatedName' => ['type' => CoreEntity::VARCHAR, 'notStorable' => true],
                    'superParentType' => ['type' => CoreEntity::FOREIGN_TYPE],
                    'superParentId' => ['type' => CoreEntity::FOREIGN_ID],
                    'superParentName' => ['type' => CoreEntity::VARCHAR, 'notStorable' => true],
                    'createdById' => ['type' => CoreEntity::FOREIGN_ID],
                    'createdByName' => ['type' => CoreEntity::VARCHAR, 'notStorable' => true],
                    'createdByGender' => ['type' => CoreEntity::VARCHAR, 'notStorable' => true],
                    'modifiedById' => ['type' => CoreEntity::FOREIGN_ID],
                    'modifiedByName' => ['type' => CoreEntity::VARCHAR, 'notStorable' => true],
                    'attachmentsIds' => ['type' => CoreEntity::JSON_ARRAY, 'notStorable' => true],
                    'attachmentsNames' => ['type' => CoreEntity::JSON_OBJECT, 'notStorable' => true],
                    'attachmentsTypes' => ['type' => CoreEntity::JSON_OBJECT, 'notStorable' => true],
                    'post' => ['type' => CoreEntity::TEXT],
                    'data' => ['type' => CoreEntity::JSON_OBJECT],
                ],
            ],
            $this->entityManager,
        );

        $note->set($attributes);

        return $note;
    }

    /**
     * @return Note&MockObject
     */
    private function createCloningNote(
        string $type,
        ?string $parentType,
        stdClass $initialData,
        ?stdClass &$savedData,
    ): Note {
        $currentData = $initialData;

        $note = $this->createMock(Note::class);
        $note->method('getType')->willReturn($type);
        $note->method('getParentType')->willReturn($parentType);
        $note->method('getData')->willReturnCallback(
            static function () use (&$currentData): stdClass {
                /** @var stdClass */
                return unserialize(serialize($currentData));
            }
        );
        $note->method('setData')->willReturnCallback(
            static function (mixed $data) use (&$currentData, &$savedData, $note): Note {
                $cloned = unserialize(serialize($data));
                $currentData = $cloned;
                $savedData = $cloned;

                return $note;
            }
        );

        return $note;
    }
}
