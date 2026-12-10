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

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select as SelectQuery;
use Espo\ORM\Query\SelectBuilder as OrmSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService\NoteHelper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

class NoteAccessControlTest extends TestCase
{
    /** @var UserAclManagerProvider&MockObject */
    private UserAclManagerProvider $userAclManagerProvider;
    /** @var Metadata&MockObject */
    private Metadata $metadata;
    /** @var NoteHelper&MockObject */
    private NoteHelper $noteHelper;
    /** @var EntityManager&MockObject */
    private EntityManager $entityManager;
    /** @var SelectBuilderFactory&MockObject */
    private SelectBuilderFactory $selectBuilderFactory;
    private NoteAccessControl $noteAccessControl;

    protected function setUp(): void
    {
        $this->userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->noteHelper = $this->createMock(NoteHelper::class);
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->selectBuilderFactory = $this->createMock(SelectBuilderFactory::class);

        $this->noteAccessControl = new NoteAccessControl(
            $this->userAclManagerProvider,
            $this->metadata,
            $this->noteHelper,
            $this->entityManager,
            $this->selectBuilderFactory,
        );
    }

    public function testApplyFailsClosedOnNotAvailableForUpdateNote(): void
    {
        $user = $this->createMock(User::class);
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

        $this->noteHelper->expects($this->never())->method('prepare');
        $this->noteHelper->expects($this->never())->method('prepareCollection');

        $this->noteAccessControl->apply($note, $user);

        $this->assertInstanceOf(stdClass::class, $savedData);
        $this->assertSame([], $savedData->fields);
        $this->assertEquals((object) [], $savedData->attributes->was);
        $this->assertEquals((object) [], $savedData->attributes->became);
        $this->assertFalse(property_exists($savedData, 'value'));
    }

    public function testApplyFailsClosedOnNotAvailableForCreateNote(): void
    {
        $user = $this->createMock(User::class);
        $savedData = null;

        $note = $this->createCloningNote(
            Note::TYPE_CREATE,
            'Case',
            (object) [
                'statusField' => 'status',
                'statusValue' => 'New',
                'statusStyle' => 'primary',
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
    }

    public function testApplyHandlesMalformedFieldsAndAttributesWithoutCrashing(): void
    {
        $user = $this->createMock(User::class);
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn(['secretField']);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn(['secretField']);
        $aclManager->method('checkField')->willReturn(true);

        $this->userAclManagerProvider->expects($this->once())
            ->method('get')
            ->with($user)
            ->willReturn($aclManager);

        $this->metadata->method('get')->willReturn(null);

        $saved1 = null;
        $note1 = $this->createCloningNote(
            Note::TYPE_UPDATE,
            'Opportunity',
            (object) [
                'fields' => 'not-an-array',
                'attributes' => 'not-an-object',
            ],
            $saved1,
        );

        $saved2 = null;
        $note2 = $this->createCloningNote(
            Note::TYPE_UPDATE,
            'Opportunity',
            (object) [
                'fields' => ['name', ['nested'], 123, 'secretField'],
                'attributes' => (object) [
                    'was' => 'bad-was',
                    'became' => (object) ['name' => 'Deal', 'secretField' => 'Leaked'],
                ],
            ],
            $saved2,
        );

        $this->noteHelper->expects($this->once())
            ->method('prepareCollection')
            ->with([$note1, $note2], $user);

        $this->noteAccessControl->applyCollection([$note1, $note2], $user);

        $this->assertInstanceOf(stdClass::class, $saved1);
        $this->assertSame([], $saved1->fields);
        $this->assertEquals((object) [], $saved1->attributes->was);
        $this->assertEquals((object) [], $saved1->attributes->became);

        $this->assertInstanceOf(stdClass::class, $saved2);
        $this->assertSame(['name'], $saved2->fields);
        $this->assertEquals((object) [], $saved2->attributes->was);
        $this->assertEquals((object) ['name' => 'Deal'], $saved2->attributes->became);
    }

    public function testRedactsParentRelatedSuperParentAndCreatedByNamesWithMemoization(): void
    {
        $user = $this->createUserStub('u-viewer');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $checkFieldCalls = [];
        $aclManager->method('checkField')->willReturnCallback(
            static function (User $u, string $scope, string $field) use (&$checkFieldCalls): bool {
                $checkFieldCalls[] = $scope . ':' . $field;

                return match ($scope . ':' . $field) {
                    'Account:name' => false,
                    'Opportunity:name' => false,
                    'Case:name' => true,
                    'User:name' => false,
                    'Note:post' => true,
                    default => true,
                };
            }
        );

        $this->userAclManagerProvider->expects($this->once())
            ->method('get')
            ->with($user)
            ->willReturn($aclManager);

        $note1 = $this->createRealNote([
            'type' => Note::TYPE_CREATE_RELATED,
            'parentType' => 'Account',
            'parentId' => 'a1',
            'parentName' => 'Secret Account 1',
            'relatedType' => 'Opportunity',
            'relatedId' => 'o1',
            'relatedName' => 'Secret Deal 1',
            'superParentType' => 'Account',
            'superParentId' => 'a1',
            'superParentName' => 'Secret Super Account',
            'createdById' => 'u-other',
            'createdByName' => 'Hidden Author',
        ]);

        $note2 = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'parentType' => 'Account',
            'parentId' => 'a2',
            'parentName' => 'Secret Account 2',
            'relatedType' => 'Case',
            'relatedId' => 'c1',
            'relatedName' => 'Visible Case',
            'createdById' => 'u-viewer',
            'createdByName' => 'Own Name',
            'post' => 'Hello',
        ]);

        $this->noteAccessControl->applyCollection([$note1, $note2], $user);

        $this->assertNull($note1->get('parentName'));
        $this->assertNull($note1->get('relatedName'));
        $this->assertNull($note1->get('superParentName'));
        $this->assertNull($note1->get('createdByName'));

        $this->assertNull($note2->get('parentName'));
        $this->assertSame('Visible Case', $note2->get('relatedName'));
        // Own createdByName is preserved even when User.name is forbidden for other users.
        $this->assertSame('Own Name', $note2->get('createdByName'));
        $this->assertSame('Hello', $note2->getPost());

        // Account:name was checked only ONCE across note1 (parent + superParent) and note2 (parent).
        $this->assertSame(1, count(array_filter($checkFieldCalls, static fn (string $k): bool => $k === 'Account:name')));
    }

    public function testRedactsPostOnTypePostWhenNotePostFieldForbidden(): void
    {
        $user = $this->createUserStub('u1');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool =>
                !($scope === Note::ENTITY_TYPE && $field === Note::FIELD_POST)
        );

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        $note = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'parentName' => 'Public Case',
            'post' => 'Confidential comment body',
        ]);

        $this->noteAccessControl->apply($note, $user);

        $this->assertNull($note->getPost());
        $this->assertSame('Public Case', $note->get('parentName'));
    }

    public function testRedactsLegacyTypeStatusValueAndStyleWhenForbiddenOrParentMissing(): void
    {
        $user = $this->createUserStub('u1');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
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

        $noteMissingParent = $this->createRealNote([
            'type' => Note::TYPE_STATUS,
            'data' => (object) ['field' => 'status', 'value' => 'Orphan', 'style' => 'warning'],
        ]);

        $noteAllowed = $this->createRealNote([
            'type' => Note::TYPE_STATUS,
            'parentType' => 'Lead',
            'parentId' => 'l1',
            'data' => (object) ['field' => 'status', 'value' => 'Assigned', 'style' => 'primary'],
        ]);

        $this->noteAccessControl->applyCollection([
            $noteForbiddenMetadata,
            $noteForbiddenDataField,
            $noteMissingParent,
            $noteAllowed,
        ], $user);

        $this->assertFalse(property_exists($noteForbiddenMetadata->getData(), 'value'));
        $this->assertFalse(property_exists($noteForbiddenMetadata->getData(), 'style'));

        $this->assertFalse(property_exists($noteForbiddenDataField->getData(), 'value'));
        $this->assertFalse(property_exists($noteForbiddenDataField->getData(), 'style'));

        $this->assertFalse(property_exists($noteMissingParent->getData(), 'value'));
        $this->assertFalse(property_exists($noteMissingParent->getData(), 'style'));

        $this->assertSame('Assigned', $noteAllowed->getData()->value);
        $this->assertSame('primary', $noteAllowed->getData()->style);
    }

    public function testTypeAssignAndCreateScrubsAllAssignFieldsWhenParentFieldForbidden(): void
    {
        $user = $this->createUserStub('u1');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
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
        $this->selectBuilderFactory->expects($this->never())->method('create');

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

        $this->noteAccessControl->applyCollection([$assignSingle, $assignMulti, $createNote], $user);

        $this->assertFalse(property_exists($assignSingle->getData(), Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($assignSingle->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));

        $this->assertFalse(property_exists($assignMulti->getData(), Note::DATA_ATTR_ADDED_ASSIGNED_USERS));
        $this->assertFalse(property_exists($assignMulti->getData(), Note::DATA_ATTR_REMOVED_ASSIGNED_USERS));

        $this->assertNull($createNote->getData()->statusValue);
        $this->assertNull($createNote->getData()->statusStyle);
        $this->assertFalse(property_exists($createNote->getData(), Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($createNote->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertFalse(property_exists($createNote->getData(), Note::DATA_ATTR_ASSIGNED_USERS));
    }

    public function testTypeAssignAndCreateBatchesUserLookupIntoSingleQueryAndEnforcesUserAcl(): void
    {
        $user = $this->createUserStub('u-viewer');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->metadata->method('get')->willReturn(null);

        $queriedIds = null;
        $this->setupEntityNameBatchMock(
            entityType: User::ENTITY_TYPE,
            user: $user,
            returnedMap: ['u-allowed' => 'Fresh Allowed Name'],
            expectedCalls: 1,
            capturedIds: $queriedIds,
        );

        $assignAllowed = $this->createRealNote([
            'type' => Note::TYPE_ASSIGN,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'data' => (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u-allowed',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Stale Allowed Name',
            ],
        ]);

        $assignDenied = $this->createRealNote([
            'type' => Note::TYPE_ASSIGN,
            'parentType' => 'Case',
            'parentId' => 'c2',
            'data' => (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u-denied',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Secret User',
            ],
        ]);

        $assignMulti = $this->createRealNote([
            'type' => Note::TYPE_ASSIGN,
            'parentType' => 'Case',
            'parentId' => 'c3',
            'data' => (object) [
                Note::DATA_ATTR_ADDED_ASSIGNED_USERS => [
                    (object) ['id' => 'u-allowed', 'name' => 'Stale'],
                    (object) ['id' => 'u-denied', 'name' => 'Secret'],
                ],
                Note::DATA_ATTR_REMOVED_ASSIGNED_USERS => [
                    ['id' => 'u-denied', 'name' => 'Secret Removed'],
                ],
            ],
        ]);

        $createMulti = $this->createRealNote([
            'type' => Note::TYPE_CREATE,
            'parentType' => 'Case',
            'parentId' => 'c4',
            'data' => (object) [
                Note::DATA_ATTR_ASSIGNED_USERS => [
                    (object) ['id' => 'u-allowed', 'name' => 'Old'],
                    (object) ['id' => 'u-denied', 'name' => 'Hidden'],
                ],
            ],
        ]);

        $this->noteAccessControl->applyCollection([
            $assignAllowed,
            $assignDenied,
            $assignMulti,
            $createMulti,
        ], $user);

        // Single batched query containing both unique IDs.
        $this->assertNotNull($queriedIds);
        sort($queriedIds);
        $this->assertSame(['u-allowed', 'u-denied'], $queriedIds);

        // Readable user gets refreshed name; unreadable user has assignedUserName scrubbed.
        $this->assertSame('u-allowed', $assignAllowed->getData()->assignedUserId);
        $this->assertSame('Fresh Allowed Name', $assignAllowed->getData()->assignedUserName);

        $this->assertSame('u-denied', $assignDenied->getData()->assignedUserId);
        $this->assertFalse(property_exists($assignDenied->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));

        // Multi-assign arrays preserve IDs and redact unreadable names.
        $added = $assignMulti->getData()->addedAssignedUsers;
        $this->assertSame('Fresh Allowed Name', $added[0]->name);
        $this->assertNull($added[1]->name);

        $removed = $assignMulti->getData()->removedAssignedUsers;
        $this->assertNull($removed[0]->name);

        $createdAssigned = $createMulti->getData()->assignedUsers;
        $this->assertSame('Fresh Allowed Name', $createdAssigned[0]->name);
        $this->assertNull($createdAssigned[1]->name);
    }

    public function testTypeAssignSkipsUserQueryAndRedactsNamesWhenUserScopeOrNameDenied(): void
    {
        $user = $this->createUserStub('u-viewer');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool =>
                !($scope === User::ENTITY_TYPE && $field === Field::NAME)
        );
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->setupDefsAndRepoForEntityTypes([User::ENTITY_TYPE]);
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $note = $this->createRealNote([
            'type' => Note::TYPE_ASSIGN,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'data' => (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u-other',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Hidden Name',
                Note::DATA_ATTR_ADDED_ASSIGNED_USERS => [
                    (object) ['id' => 'u-other', 'name' => 'Hidden Multi'],
                ],
            ],
        ]);

        $this->noteAccessControl->apply($note, $user);

        $this->assertFalse(property_exists($note->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertNull($note->getData()->addedAssignedUsers[0]->name);
    }

    public function testEmailReceivedAndSentRedactsForbiddenFieldsAndBatchesPersonLookup(): void
    {
        $user = $this->createUserStub('u-viewer');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => match ($scope . ':' . $field) {
                'Email:subject' => false,
                'Email:bodyPlain' => false,
                'Email:fromString' => false,
                default => true,
            }
        );

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        $queriedContactIds = null;
        $this->setupEntityNameBatchMock(
            entityType: 'Contact',
            user: $user,
            returnedMap: ['ct-allowed' => 'Alice Allowed'],
            expectedCalls: 1,
            capturedIds: $queriedContactIds,
        );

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
                Note::DATA_ATTR_PERSON_NAME => 'Stale Alice',
                Note::DATA_ATTR_FROM_STRING => 'alice@secret.example.com',
            ],
        ]);

        $emailSentDeniedPerson = $this->createRealNote([
            'type' => Note::TYPE_EMAIL_SENT,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'e2',
            'relatedName' => 'Secret Sent Subject',
            'post' => 'Secret sent body',
            'data' => (object) [
                'emailId' => 'e2',
                'emailName' => 'Secret Sent Subject',
                Note::DATA_ATTR_PERSON_TYPE => 'Contact',
                Note::DATA_ATTR_PERSON_ID => 'ct-denied',
                Note::DATA_ATTR_PERSON_NAME => 'Secret Bob',
                Note::DATA_ATTR_FROM_STRING => 'bob@secret.example.com',
            ],
        ]);

        $this->noteAccessControl->applyCollection([
            $emailReceivedAllowedPerson,
            $emailSentDeniedPerson,
        ], $user);

        // One batched Contact query for both notes.
        $this->assertNotNull($queriedContactIds);
        sort($queriedContactIds);
        $this->assertSame(['ct-allowed', 'ct-denied'], $queriedContactIds);

        // Subject, relatedName, body, fromString redacted on both.
        $this->assertNull($emailReceivedAllowedPerson->get('relatedName'));
        $this->assertNull($emailReceivedAllowedPerson->getPost());
        $this->assertFalse(property_exists($emailReceivedAllowedPerson->getData(), 'emailName'));
        $this->assertFalse(property_exists($emailReceivedAllowedPerson->getData(), Note::DATA_ATTR_FROM_STRING));
        // Allowed person preserved with fresh DB name.
        $this->assertSame('Contact', $emailReceivedAllowedPerson->getData()->personEntityType);
        $this->assertSame('ct-allowed', $emailReceivedAllowedPerson->getData()->personEntityId);
        $this->assertSame('Alice Allowed', $emailReceivedAllowedPerson->getData()->personEntityName);

        // Denied person scrubbed completely.
        $this->assertNull($emailSentDeniedPerson->get('relatedName'));
        $this->assertNull($emailSentDeniedPerson->getPost());
        $this->assertFalse(property_exists($emailSentDeniedPerson->getData(), 'emailName'));
        $this->assertFalse(property_exists($emailSentDeniedPerson->getData(), Note::DATA_ATTR_FROM_STRING));
        $this->assertFalse(property_exists($emailSentDeniedPerson->getData(), Note::DATA_ATTR_PERSON_TYPE));
        $this->assertFalse(property_exists($emailSentDeniedPerson->getData(), Note::DATA_ATTR_PERSON_ID));
        $this->assertFalse(property_exists($emailSentDeniedPerson->getData(), Note::DATA_ATTR_PERSON_NAME));
    }

    public function testEmailReceivedRedactsPersonWhenEmailFromForbidden(): void
    {
        $user = $this->createUserStub('u-viewer');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool =>
                !($scope === Email::ENTITY_TYPE && $field === 'from')
        );

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $note = $this->createRealNote([
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => 'Case',
            'parentId' => 'c1',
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
    }

    public function testFailsClosedOnNotAvailableAcrossAllNoteTypes(): void
    {
        $user = $this->createUserStub('portal-no-active');

        $this->userAclManagerProvider->expects($this->once())
            ->method('get')
            ->with($user)
            ->willThrowException(new NotAvailable('No active portal.'));

        $this->noteHelper->expects($this->never())->method('prepareCollection');
        $this->selectBuilderFactory->expects($this->never())->method('create');

        $postNote = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentName' => 'Secret Case',
            'relatedType' => 'Account',
            'relatedName' => 'Secret Related',
            'superParentType' => 'Account',
            'superParentName' => 'Secret Super',
            'createdById' => 'u-other',
            'createdByName' => 'Secret Author',
            'createdByGender' => 'Female',
            'attachmentsIds' => ['att1'],
            'attachmentsNames' => (object) ['att1' => 'secret.pdf'],
            'attachmentsTypes' => (object) ['att1' => 'application/pdf'],
            'usersNames' => (object) ['u2' => 'Secret Recipient'],
            'teamsNames' => (object) ['t1' => 'Secret Team'],
            'portalsNames' => (object) ['p1' => 'Secret Portal'],
            'post' => 'Secret Post',
            'data' => (object) ['attachmentsIds' => ['att1']],
        ]);

        $statusNote = $this->createRealNote([
            'type' => Note::TYPE_STATUS,
            'parentType' => 'Case',
            'parentName' => 'Secret Case',
            'data' => (object) ['field' => 'status', 'value' => 'Closed', 'style' => 'success'],
        ]);

        $assignNote = $this->createRealNote([
            'type' => Note::TYPE_ASSIGN,
            'parentType' => 'Case',
            'parentName' => 'Secret Case',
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
            'relatedName' => 'Secret Email',
            'post' => 'Secret Email Body',
            'data' => (object) [
                'emailId' => 'e1',
                'emailName' => 'Secret Email',
                'attachmentsIds' => ['att-mail'],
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
            'data' => (object) [
                'emailId' => 'e2',
                'emailName' => 'Secret Sent',
                Note::DATA_ATTR_PERSON_TYPE => 'User',
                Note::DATA_ATTR_PERSON_ID => 'u2',
                Note::DATA_ATTR_PERSON_NAME => 'Secret Agent',
                Note::DATA_ATTR_FROM_STRING => 'agent@example.com',
            ],
        ]);

        $createRelatedNote = $this->createRealNote([
            'type' => Note::TYPE_CREATE_RELATED,
            'parentType' => 'Account',
            'relatedType' => 'Opportunity',
            'relatedName' => 'Secret Opportunity',
            'data' => (object) [
                'entityType' => 'Opportunity',
                'entityId' => 'o1',
                'entityName' => 'Secret Opportunity',
            ],
        ]);

        $unknownNote = $this->createRealNote([
            'type' => 'CustomUnknownType',
            'parentName' => 'Secret Parent',
            'data' => (object) [
                'entityName' => 'Secret Entity',
                'emailName' => 'Secret Email',
                'value' => 'Secret Value',
                'style' => 'danger',
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u2',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Secret User',
                Note::DATA_ATTR_PERSON_NAME => 'Secret Person',
                Note::DATA_ATTR_FROM_STRING => 'secret@example.com',
            ],
        ]);

        $this->noteAccessControl->applyCollection([
            $postNote,
            $statusNote,
            $assignNote,
            $createNote,
            $emailReceivedNote,
            $emailSentNote,
            $createRelatedNote,
            $unknownNote,
        ], $user);

        $this->assertNull($postNote->get('parentName'));
        $this->assertNull($postNote->get('relatedName'));
        $this->assertNull($postNote->get('superParentName'));
        $this->assertNull($postNote->get('createdByName'));
        $this->assertNull($postNote->get('createdByGender'));
        $this->assertSame([], $postNote->get('attachmentsIds'));
        $this->assertEquals((object) [], $postNote->get('attachmentsNames'));
        $this->assertEquals((object) [], $postNote->get('attachmentsTypes'));
        $this->assertEquals((object) [], $postNote->get('usersNames'));
        $this->assertEquals((object) [], $postNote->get('teamsNames'));
        $this->assertEquals((object) [], $postNote->get('portalsNames'));
        $this->assertNull($postNote->getPost());
        $this->assertFalse(property_exists($postNote->getData(), 'attachmentsIds'));

        $this->assertNull($statusNote->get('parentName'));
        $this->assertFalse(property_exists($statusNote->getData(), 'value'));
        $this->assertFalse(property_exists($statusNote->getData(), 'style'));

        $this->assertNull($assignNote->get('parentName'));
        $this->assertFalse(property_exists($assignNote->getData(), Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($assignNote->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertFalse(property_exists($assignNote->getData(), Note::DATA_ATTR_ADDED_ASSIGNED_USERS));
        $this->assertFalse(property_exists($assignNote->getData(), Note::DATA_ATTR_REMOVED_ASSIGNED_USERS));

        $this->assertNull($createNote->getData()->statusValue);
        $this->assertNull($createNote->getData()->statusStyle);
        $this->assertFalse(property_exists($createNote->getData(), Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($createNote->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertFalse(property_exists($createNote->getData(), Note::DATA_ATTR_ASSIGNED_USERS));

        $this->assertNull($emailReceivedNote->get('relatedName'));
        $this->assertNull($emailReceivedNote->getPost());
        $this->assertFalse(property_exists($emailReceivedNote->getData(), 'attachmentsIds'));
        $this->assertFalse(property_exists($emailReceivedNote->getData(), 'emailName'));
        $this->assertFalse(property_exists($emailReceivedNote->getData(), Note::DATA_ATTR_PERSON_NAME));
        $this->assertFalse(property_exists($emailReceivedNote->getData(), Note::DATA_ATTR_PERSON_TYPE));
        $this->assertFalse(property_exists($emailReceivedNote->getData(), Note::DATA_ATTR_PERSON_ID));
        $this->assertFalse(property_exists($emailReceivedNote->getData(), Note::DATA_ATTR_FROM_STRING));

        $this->assertNull($emailSentNote->getPost());
        $this->assertFalse(property_exists($emailSentNote->getData(), 'emailName'));
        $this->assertFalse(property_exists($emailSentNote->getData(), Note::DATA_ATTR_PERSON_NAME));
        $this->assertFalse(property_exists($emailSentNote->getData(), Note::DATA_ATTR_PERSON_TYPE));
        $this->assertFalse(property_exists($emailSentNote->getData(), Note::DATA_ATTR_PERSON_ID));
        $this->assertFalse(property_exists($emailSentNote->getData(), Note::DATA_ATTR_FROM_STRING));

        $this->assertNull($createRelatedNote->get('relatedName'));
        $this->assertFalse(property_exists($createRelatedNote->getData(), 'entityName'));

        $this->assertNull($unknownNote->get('parentName'));
        $this->assertFalse(property_exists($unknownNote->getData(), 'entityName'));
        $this->assertFalse(property_exists($unknownNote->getData(), 'emailName'));
        $this->assertFalse(property_exists($unknownNote->getData(), 'value'));
        $this->assertFalse(property_exists($unknownNote->getData(), 'style'));
        $this->assertFalse(property_exists($unknownNote->getData(), Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($unknownNote->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertFalse(property_exists($unknownNote->getData(), Note::DATA_ATTR_PERSON_NAME));
        $this->assertFalse(property_exists($unknownNote->getData(), Note::DATA_ATTR_FROM_STRING));
    }

    public function testCreatedByNameEnforcesEntityLevelUserAclAndSharesBatchedUserLookup(): void
    {
        $user = $this->createUserStub('u-viewer');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->metadata->method('get')->willReturn(null);

        $queriedIds = null;
        $this->setupEntityNameBatchMock(
            entityType: User::ENTITY_TYPE,
            user: $user,
            returnedMap: ['u-allowed' => 'Allowed Author'],
            expectedCalls: 1,
            capturedIds: $queriedIds,
        );

        $noteAllowedAuthor = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'createdById' => 'u-allowed',
            'createdByName' => 'Stale Allowed Author',
        ]);

        $noteDeniedAuthor = $this->createRealNote([
            'type' => Note::TYPE_ASSIGN,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'createdById' => 'u-denied-author',
            'createdByName' => 'Hidden Outsider',
            'data' => (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u-denied-assignee',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Hidden Assignee',
            ],
        ]);

        $noteMissingAuthorId = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'createdById' => null,
            'createdByName' => 'Orphan Author',
        ]);

        $noteOwnAuthor = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'createdById' => 'u-viewer',
            'createdByName' => 'Own Author',
        ]);

        $this->noteAccessControl->applyCollection([
            $noteAllowedAuthor,
            $noteDeniedAuthor,
            $noteMissingAuthorId,
            $noteOwnAuthor,
        ], $user);

        $this->assertNotNull($queriedIds);
        sort($queriedIds);
        $this->assertSame(['u-allowed', 'u-denied-assignee', 'u-denied-author'], $queriedIds);

        $this->assertSame('Allowed Author', $noteAllowedAuthor->get('createdByName'));
        $this->assertNull($noteDeniedAuthor->get('createdByName'));
        $this->assertFalse(property_exists($noteDeniedAuthor->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertNull($noteMissingAuthorId->get('createdByName'));
        $this->assertSame('Own Author', $noteOwnAuthor->get('createdByName'));
    }

    public function testEmailSubjectScopeReadMissingTypeAndSuperParentEntityAcl(): void
    {
        $user = $this->createUserStub('u-viewer');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturnCallback(
            static fn (User $u, string $scope, ?string $action = null): bool => match ($scope) {
                'SecretScope' => false,
                default => true,
            }
        );
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => match ($scope . ':' . $field) {
                'Email:subject' => false,
                default => true,
            }
        );
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->metadata->method('get')->willReturn('status');

        $queriedAccountIds = null;
        $this->setupEntityNameBatchMock(
            entityType: 'Account',
            user: $user,
            returnedMap: ['acc-allowed' => 'Allowed Account'],
            expectedCalls: 1,
            capturedIds: $queriedAccountIds,
        );

        // Email.subject denied redacts parentName & relatedName even on CreateRelated/Relate.
        $emailRelateNote = $this->createRealNote([
            'type' => Note::TYPE_CREATE_RELATED,
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => 'e1',
            'parentName' => 'Secret Email Parent',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'e2',
            'relatedName' => 'Secret Email Related',
            'data' => (object) [
                'entityType' => Email::ENTITY_TYPE,
                'entityId' => 'e2',
                'entityName' => 'Secret Email Data',
            ],
        ]);

        // Missing *Type fails closed when *Name is non-null.
        $missingTypesNote = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'parentType' => null,
            'parentName' => 'Orphan Parent',
            'relatedType' => '',
            'relatedName' => 'Orphan Related',
            'superParentType' => null,
            'superParentName' => 'Orphan Super',
        ]);

        // superParent entity-level read ACL: allowed vs denied vs missing superParentId.
        $superParentAllowed = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'superParentType' => 'Account',
            'superParentId' => 'acc-allowed',
            'superParentName' => 'Stale Account',
        ]);
        $superParentDenied = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'superParentType' => 'Account',
            'superParentId' => 'acc-denied',
            'superParentName' => 'Secret Account',
        ]);
        $superParentMissingId = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'superParentType' => 'Account',
            'superParentId' => '',
            'superParentName' => 'Missing Id Account',
        ]);

        // Scope read denied fails closed in TYPE_UPDATE, TYPE_STATUS, TYPE_CREATE, TYPE_ASSIGN.
        $updateScopeDenied = $this->createRealNote([
            'type' => Note::TYPE_UPDATE,
            'parentType' => 'SecretScope',
            'parentId' => 's1',
            'parentName' => 'Secret Scope Name',
            'data' => (object) [
                'fields' => ['status'],
                'attributes' => (object) [
                    'was' => (object) ['status' => 'Old'],
                    'became' => (object) ['status' => 'New'],
                ],
                'value' => 'New',
                'style' => 'success',
            ],
        ]);
        $statusScopeDenied = $this->createRealNote([
            'type' => Note::TYPE_STATUS,
            'parentType' => 'SecretScope',
            'parentId' => 's1',
            'data' => (object) ['field' => 'status', 'value' => 'Closed', 'style' => 'danger'],
        ]);
        $createScopeDenied = $this->createRealNote([
            'type' => Note::TYPE_CREATE,
            'parentType' => 'SecretScope',
            'parentId' => 's1',
            'data' => (object) [
                Note::DATA_ATTR_STATUS_FIELD => 'status',
                Note::DATA_ATTR_STATUS_VALUE => 'New',
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u1',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Owner',
            ],
        ]);
        $assignScopeDenied = $this->createRealNote([
            'type' => Note::TYPE_ASSIGN,
            'parentType' => 'SecretScope',
            'parentId' => 's1',
            'data' => (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u1',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Owner',
                Note::DATA_ATTR_ADDED_ASSIGNED_USERS => [(object) ['id' => 'u1', 'name' => 'Owner']],
            ],
        ]);

        $this->noteHelper->expects($this->never())->method('prepareCollection');

        $this->noteAccessControl->applyCollection([
            $emailRelateNote,
            $missingTypesNote,
            $superParentAllowed,
            $superParentDenied,
            $superParentMissingId,
            $updateScopeDenied,
            $statusScopeDenied,
            $createScopeDenied,
            $assignScopeDenied,
        ], $user);

        $this->assertNull($emailRelateNote->get('parentName'));
        $this->assertNull($emailRelateNote->get('relatedName'));
        $this->assertFalse(property_exists($emailRelateNote->getData(), 'entityName'));

        $this->assertNull($missingTypesNote->get('parentName'));
        $this->assertNull($missingTypesNote->get('relatedName'));
        $this->assertNull($missingTypesNote->get('superParentName'));

        $this->assertNotNull($queriedAccountIds);
        sort($queriedAccountIds);
        $this->assertSame(['acc-allowed', 'acc-denied'], $queriedAccountIds);
        $this->assertSame('Allowed Account', $superParentAllowed->get('superParentName'));
        $this->assertNull($superParentDenied->get('superParentName'));
        $this->assertNull($superParentMissingId->get('superParentName'));

        $this->assertNull($updateScopeDenied->get('parentName'));
        $this->assertSame([], $updateScopeDenied->getData()->fields);
        $this->assertEquals((object) [], $updateScopeDenied->getData()->attributes->was);
        $this->assertEquals((object) [], $updateScopeDenied->getData()->attributes->became);
        $this->assertFalse(property_exists($updateScopeDenied->getData(), 'value'));
        $this->assertFalse(property_exists($updateScopeDenied->getData(), 'style'));

        $this->assertFalse(property_exists($statusScopeDenied->getData(), 'value'));
        $this->assertFalse(property_exists($statusScopeDenied->getData(), 'style'));

        $this->assertNull($createScopeDenied->getData()->statusValue);
        $this->assertFalse(property_exists($createScopeDenied->getData(), 'statusStyle'));
        $this->assertFalse(property_exists($createScopeDenied->getData(), Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($createScopeDenied->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));

        $this->assertFalse(property_exists($assignScopeDenied->getData(), Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($assignScopeDenied->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertFalse(property_exists($assignScopeDenied->getData(), Note::DATA_ATTR_ADDED_ASSIGNED_USERS));
    }

    public function testPreservesAuthorizedSoftDeletedEntitiesAndEnforcesUserMandatoryTypeGuard(): void
    {
        $viewer = $this->createUserStub('u-viewer');
        $viewer->method('isSuperAdmin')->willReturn(false);
        $viewer->method('isEffectiveAdmin')->willReturn(false);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkAdmin')->willReturn(false);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('getPermissionLevel')->willReturn(Table::LEVEL_NO);
        $aclManager->method('tryCheck')->willReturnCallback(
            static function (User $u, string|CoreEntity $subject, ?string $action = null): bool {
                if (is_string($subject)) {
                    return true;
                }

                // Soft-deleted entity ACL: allow u-deleted-team, deny u-deleted-outsider.
                return in_array($subject->getId(), ['u-deleted-team', 'u-deleted-api', 'u-deleted-system', 'u-deleted-superadmin'], true);
            }
        );

        $this->userAclManagerProvider->method('get')->with($viewer)->willReturn($aclManager);

        $deletedTeamUser = $this->createUserEntity('u-deleted-team', 'Deleted Colleague', User::TYPE_REGULAR, true);
        $deletedOutsiderUser = $this->createUserEntity('u-deleted-outsider', 'Deleted Outsider', User::TYPE_REGULAR, true);
        $deletedApiUser = $this->createUserEntity('u-deleted-api', 'Deleted Api', User::TYPE_API, true);
        $deletedSystemUser = $this->createUserEntity('u-deleted-system', 'Deleted System', User::TYPE_SYSTEM, true);
        $deletedSuperAdmin = $this->createUserEntity('u-deleted-superadmin', 'Deleted Super', User::TYPE_SUPER_ADMIN, true);

        $this->setupEntityNameResolutionMock(
            entityType: User::ENTITY_TYPE,
            user: $viewer,
            liveMap: [],
            deletedEntities: [
                $deletedTeamUser,
                $deletedOutsiderUser,
                $deletedApiUser,
                $deletedSystemUser,
                $deletedSuperAdmin,
            ],
            existingIds: [],
        );

        $noteAllowedDeleted = $this->createRealNote([
            'type' => Note::TYPE_ASSIGN,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'createdById' => 'u-deleted-team',
            'createdByName' => 'Stale Colleague',
            'data' => (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u-deleted-team',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Stale Colleague',
            ],
        ]);

        $noteDeniedDeleted = $this->createRealNote([
            'type' => Note::TYPE_ASSIGN,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'createdById' => 'u-deleted-outsider',
            'createdByName' => 'Deleted Outsider',
            'data' => (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u-deleted-api',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Deleted Api',
                Note::DATA_ATTR_ADDED_ASSIGNED_USERS => [
                    (object) ['id' => 'u-deleted-system', 'name' => 'Deleted System'],
                    (object) ['id' => 'u-deleted-superadmin', 'name' => 'Deleted Super'],
                    (object) ['id' => 'u-hard-deleted', 'name' => 'Hard Deleted'],
                ],
            ],
        ]);

        $this->noteAccessControl->applyCollection([$noteAllowedDeleted, $noteDeniedDeleted], $viewer);

        $this->assertSame('Deleted Colleague', $noteAllowedDeleted->get('createdByName'));
        $this->assertSame('Deleted Colleague', $noteAllowedDeleted->getData()->assignedUserName);

        $this->assertNull($noteDeniedDeleted->get('createdByName'));
        $this->assertFalse(property_exists($noteDeniedDeleted->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $added = $noteDeniedDeleted->getData()->addedAssignedUsers;
        $this->assertNull($added[0]->name);
        $this->assertNull($added[1]->name);
        // Non-admin does NOT preserve hard-deleted snapshot.
        $this->assertNull($added[2]->name);
    }

    public function testAdminPreservesHardDeletedSnapshotsWhileBlockingLiveSuperAdminAndSystemUsers(): void
    {
        $regularAdmin = $this->createUserStub('u-admin');
        $regularAdmin->method('isSuperAdmin')->willReturn(false);
        $regularAdmin->method('isEffectiveAdmin')->willReturn(true);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkAdmin')->with($regularAdmin)->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $this->userAclManagerProvider->method('get')->with($regularAdmin)->willReturn($aclManager);

        // Live ACL query excludes super-admin & system (via Mandatory) and misses hard-deleted ID.
        // Deleted query returns empty.
        // Existence-only query confirms u-live-superadmin and system exist in DB; u-hard-deleted does not!
        $this->setupEntityNameResolutionMock(
            entityType: User::ENTITY_TYPE,
            user: $regularAdmin,
            liveMap: [],
            deletedEntities: [],
            existingIds: ['u-live-superadmin', 'system'],
        );

        $noteHardDeleted = $this->createRealNote([
            'type' => Note::TYPE_ASSIGN,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'createdById' => 'u-hard-deleted',
            'createdByName' => 'Historical Author',
            'data' => (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u-hard-deleted',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Historical Assignee',
                Note::DATA_ATTR_ADDED_ASSIGNED_USERS => [
                    (object) ['id' => 'u-hard-deleted', 'name' => 'Historical Multi'],
                    (object) ['id' => 'u-live-superadmin', 'name' => 'Secret SuperAdmin'],
                ],
            ],
        ]);

        $noteLiveSuperAdmin = $this->createRealNote([
            'type' => Note::TYPE_EMAIL_SENT,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'createdById' => 'system',
            'createdByName' => 'System',
            'data' => (object) [
                Note::DATA_ATTR_PERSON_TYPE => User::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'u-live-superadmin',
                Note::DATA_ATTR_PERSON_NAME => 'Secret SuperAdmin',
            ],
        ]);

        $this->noteAccessControl->applyCollection([$noteHardDeleted, $noteLiveSuperAdmin], $regularAdmin);

        // Genuinely hard-deleted snapshots preserved for Admin.
        $this->assertSame('Historical Author', $noteHardDeleted->get('createdByName'));
        $this->assertSame('Historical Assignee', $noteHardDeleted->getData()->assignedUserName);
        $this->assertSame('Historical Multi', $noteHardDeleted->getData()->addedAssignedUsers[0]->name);

        // Live super-admin and system users MUST NOT be preserved by hard-deleted fallback!
        $this->assertNull($noteHardDeleted->getData()->addedAssignedUsers[1]->name);
        $this->assertNull($noteLiveSuperAdmin->get('createdByName'));
        $this->assertFalse(property_exists($noteLiveSuperAdmin->getData(), Note::DATA_ATTR_PERSON_NAME));
        $this->assertFalse(property_exists($noteLiveSuperAdmin->getData(), Note::DATA_ATTR_PERSON_TYPE));
        $this->assertFalse(property_exists($noteLiveSuperAdmin->getData(), Note::DATA_ATTR_PERSON_ID));
    }

    public function testEmailOrphanPersonEntityNameAndFromAddressFromNameAcl(): void
    {
        $user = $this->createUserStub('u-viewer');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => match ($scope . ':' . $field) {
                'Email:fromAddress' => false,
                default => true,
            }
        );

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->selectBuilderFactory->expects($this->never())->method('create');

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

    public function testTypeCreateAndUpdateFailClosedOnStatusWhenMetadataStatusFieldAbsent(): void
    {
        $user = $this->createUserStub('u-viewer');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->metadata->method('get')->willReturn(null);

        $createNoStatusField = $this->createRealNote([
            'type' => Note::TYPE_CREATE,
            'parentType' => 'CustomEntity',
            'parentId' => 'ce1',
            'data' => (object) [
                Note::DATA_ATTR_STATUS_VALUE => 'SecretStatus',
            ],
        ]);

        $updateNoStatusField = $this->createRealNote([
            'type' => Note::TYPE_UPDATE,
            'parentType' => 'CustomEntity',
            'parentId' => 'ce1',
            'data' => (object) [
                'fields' => ['name'],
                'attributes' => (object) [
                    'was' => (object) ['name' => 'A'],
                    'became' => (object) ['name' => 'B'],
                ],
                'value' => 'SecretStatus',
                'style' => 'danger',
            ],
        ]);

        $this->noteHelper->expects($this->once())->method('prepareCollection')->with([$updateNoStatusField], $user);

        $this->noteAccessControl->applyCollection([$createNoStatusField, $updateNoStatusField], $user);

        $this->assertNull($createNoStatusField->getData()->statusValue);
        // Must NOT inject spurious statusStyle when it did not exist.
        $this->assertFalse(property_exists($createNoStatusField->getData(), 'statusStyle'));

        $this->assertFalse(property_exists($updateNoStatusField->getData(), 'value'));
        $this->assertFalse(property_exists($updateNoStatusField->getData(), 'style'));
    }

    public function testStandaloneTypePostFiltersTargetNamesAndLegacyRelatedEntityName(): void
    {
        $user = $this->createUserStub('u-viewer');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturnCallback(
            static fn (User $u, string $scope, ?string $action = null): bool => match ($scope) {
                Portal::ENTITY_TYPE => false,
                default => true,
            }
        );
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        $this->setupMultiEntityNameBatchMock(
            user: $user,
            returnedMapByType: [
                User::ENTITY_TYPE => ['u-colleague' => 'Fresh Colleague'],
                Team::ENTITY_TYPE => ['t-mine' => 'My Team'],
                'Opportunity' => ['o-allowed' => 'Allowed Deal'],
            ],
        );

        $postUsersNote = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'post' => 'Hello team',
            'usersIds' => ['u-viewer', 'u-colleague', 'u-outsider'],
            'usersNames' => (object) [
                'u-viewer' => 'Viewer Self',
                'u-colleague' => 'Stale Colleague',
                'u-outsider' => 'Secret Outsider',
            ],
        ]);

        $postTeamsAndPortalsNote = $this->createRealNote([
            'type' => Note::TYPE_POST,
            'post' => 'Broadcast',
            'teamsIds' => ['t-mine', 't-secret'],
            'teamsNames' => (object) [
                't-mine' => 'My Team',
                't-secret' => 'Secret Team',
            ],
            'portalsIds' => ['p1'],
            'portalsNames' => (object) ['p1' => 'Secret Portal'],
        ]);

        // Legacy Relate note without relatedId — verifies entity-level read via data->entityId/entityType.
        $legacyRelateAllowed = $this->createRealNote([
            'type' => Note::TYPE_RELATE,
            'parentType' => 'Account',
            'parentId' => 'a1',
            'data' => (object) [
                'entityType' => 'Opportunity',
                'entityId' => 'o-allowed',
                'entityName' => 'Stale Deal',
            ],
        ]);

        $legacyUnrelateDenied = $this->createRealNote([
            'type' => Note::TYPE_UNRELATE,
            'parentType' => 'Account',
            'parentId' => 'a1',
            'data' => (object) [
                'entityType' => 'Opportunity',
                'entityId' => 'o-denied',
                'entityName' => 'Secret Deal',
            ],
        ]);

        $legacyRelateMissingId = $this->createRealNote([
            'type' => Note::TYPE_RELATE,
            'parentType' => 'Account',
            'parentId' => 'a1',
            'data' => (object) [
                'entityType' => 'Opportunity',
                'entityName' => 'Orphan Deal',
            ],
        ]);

        $this->noteAccessControl->applyCollection([
            $postUsersNote,
            $postTeamsAndPortalsNote,
            $legacyRelateAllowed,
            $legacyUnrelateDenied,
            $legacyRelateMissingId,
        ], $user);

        $this->assertEquals(
            (object) ['u-viewer' => 'Viewer Self', 'u-colleague' => 'Fresh Colleague'],
            $postUsersNote->get('usersNames')
        );
        $this->assertEquals((object) ['t-mine' => 'My Team'], $postTeamsAndPortalsNote->get('teamsNames'));
        $this->assertEquals((object) [], $postTeamsAndPortalsNote->get('portalsNames'));

        $this->assertSame('Allowed Deal', $legacyRelateAllowed->getData()->entityName);
        $this->assertFalse(property_exists($legacyUnrelateDenied->getData(), 'entityName'));
        $this->assertFalse(property_exists($legacyRelateMissingId->getData(), 'entityName'));
    }

    public function testDoesNotCallSetDataWhenUnmodifiedOnQueuedTasksOrCleanCreateNote(): void
    {
        $user = $this->createUserStub('u-viewer');
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->metadata->method('get')->willReturn(null);

        $this->setupMultiEntityNameBatchMock(
            user: $user,
            returnedMapByType: [
                User::ENTITY_TYPE => ['u-allowed' => 'Exact User'],
                'Contact' => ['ct-allowed' => 'Exact Contact'],
            ],
        );

        $assignNote = $this->createMock(Note::class);
        $assignNote->method('getType')->willReturn(Note::TYPE_ASSIGN);
        $assignNote->method('getParentType')->willReturn('Case');
        $assignNote->method('getData')->willReturn((object) [
            Note::DATA_ATTR_ASSIGNED_USER_ID => 'u-allowed',
            Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Exact User',
        ]);
        $assignNote->expects($this->never())->method('setData');

        $emailNote = $this->createMock(Note::class);
        $emailNote->method('getType')->willReturn(Note::TYPE_EMAIL_RECEIVED);
        $emailNote->method('getParentType')->willReturn('Case');
        $emailNote->method('getData')->willReturn((object) [
            'emailName' => 'Subject',
            Note::DATA_ATTR_PERSON_TYPE => 'Contact',
            Note::DATA_ATTR_PERSON_ID => 'ct-allowed',
            Note::DATA_ATTR_PERSON_NAME => 'Exact Contact',
        ]);
        $emailNote->expects($this->never())->method('setData');

        $createNoteAlreadyNull = $this->createMock(Note::class);
        $createNoteAlreadyNull->method('getType')->willReturn(Note::TYPE_CREATE);
        $createNoteAlreadyNull->method('getParentType')->willReturn('CustomEntity');
        $createNoteAlreadyNull->method('getData')->willReturn((object) [
            Note::DATA_ATTR_STATUS_VALUE => null,
        ]);
        $createNoteAlreadyNull->expects($this->never())->method('setData');

        $this->noteAccessControl->applyCollection([$assignNote, $emailNote, $createNoteAlreadyNull], $user);
    }

    public function testUnsavedUserWithoutIdAndSelectBuilderRuntimeExceptionsFailClosed(): void
    {
        $unsavedUser = $this->createMock(User::class);
        $unsavedUser->method('hasId')->willReturn(false);
        $unsavedUser->expects($this->never())->method('getId');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkAdmin')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn([]);

        $this->userAclManagerProvider->method('get')->with($unsavedUser)->willReturn($aclManager);
        $this->setupDefsAndRepoForEntityTypes([User::ENTITY_TYPE, 'Contact']);

        $selectCall = 0;
        $this->selectBuilderFactory->method('create')->willReturnCallback(
            function () use (&$selectCall): CoreSelectBuilder {
                $selectCall++;
                $builder = $this->createMock(CoreSelectBuilder::class);
                $builder->method('from')->willReturnSelf();
                $builder->method('forUser')->willReturnSelf();
                $builder->method('withAccessControlFilter')->willReturnSelf();
                $builder->method('buildQueryBuilder')->willThrowException(
                    $selectCall === 1 ?
                        new NotImplemented('No checker') :
                        new RuntimeException('No access filter')
                );

                return $builder;
            }
        );

        // Null createdById must NOT match unsaved user's null currentUserId!
        $noteNullAuthor = $this->createRealNote([
            'type' => Note::TYPE_ASSIGN,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'createdById' => null,
            'createdByName' => 'Orphan Author',
            'data' => (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u-other',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Should Fail Closed',
            ],
        ]);

        $emailNote = $this->createRealNote([
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => 'Case',
            'parentId' => 'c1',
            'data' => (object) [
                Note::DATA_ATTR_PERSON_TYPE => 'Contact',
                Note::DATA_ATTR_PERSON_ID => 'ct1',
                Note::DATA_ATTR_PERSON_NAME => 'Should Fail Closed',
            ],
        ]);

        $this->noteAccessControl->applyCollection([$noteNullAuthor, $emailNote], $unsavedUser);

        $this->assertNull($noteNullAuthor->get('createdByName'));
        // Even though checkAdmin is true, query failure MUST fail closed (not treat as hard-deleted)!
        $this->assertFalse(property_exists($noteNullAuthor->getData(), Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertFalse(property_exists($emailNote->getData(), Note::DATA_ATTR_PERSON_NAME));
        $this->assertFalse(property_exists($emailNote->getData(), Note::DATA_ATTR_PERSON_TYPE));
        $this->assertFalse(property_exists($emailNote->getData(), Note::DATA_ATTR_PERSON_ID));
    }

    /**
     * @return User&MockObject
     */
    private function createUserStub(string $id): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('hasId')->willReturn(true);

        return $user;
    }

    private function createUserEntity(string $id, string $name, string $type, bool $isActive): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('hasId')->willReturn(true);
        $user->method('getType')->willReturn($type);
        $user->method('isActive')->willReturn($isActive);
        $user->method('get')->willReturnCallback(
            static fn (string $attr): mixed => match ($attr) {
                Attribute::ID => $id,
                Field::NAME => $name,
                User::FIELD_TYPE => $type,
                User::ATTR_IS_ACTIVE => $isActive,
                default => null,
            }
        );

        return $user;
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
                    'attachmentsIds' => ['type' => CoreEntity::JSON_ARRAY, 'notStorable' => true],
                    'attachmentsNames' => ['type' => CoreEntity::JSON_OBJECT, 'notStorable' => true],
                    'attachmentsTypes' => ['type' => CoreEntity::JSON_OBJECT, 'notStorable' => true],
                    'usersIds' => ['type' => CoreEntity::JSON_ARRAY, 'notStorable' => true],
                    'usersNames' => ['type' => CoreEntity::JSON_OBJECT, 'notStorable' => true],
                    'teamsIds' => ['type' => CoreEntity::JSON_ARRAY, 'notStorable' => true],
                    'teamsNames' => ['type' => CoreEntity::JSON_OBJECT, 'notStorable' => true],
                    'portalsIds' => ['type' => CoreEntity::JSON_ARRAY, 'notStorable' => true],
                    'portalsNames' => ['type' => CoreEntity::JSON_OBJECT, 'notStorable' => true],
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
     * @param array<string, ?string> $liveMap
     * @param CoreEntity[] $deletedEntities
     * @param string[] $existingIds
     */
    private function setupEntityNameResolutionMock(
        string $entityType,
        User $user,
        array $liveMap,
        array $deletedEntities,
        array $existingIds,
    ): void {
        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('hasAttribute')->willReturnCallback(
            static fn (string $attr): bool => $attr === Field::NAME || $attr === Attribute::DELETED
        );

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(
            static fn (string $type): bool => $type === $entityType
        );
        $defs->method('getEntity')->with($entityType)->willReturn($entityDefs);

        $liveQuery = $this->createMock(SelectQuery::class);

        $ormBuilder = $this->createMock(OrmSelectBuilder::class);
        $ormBuilder->method('select')->with([Attribute::ID, Field::NAME])->willReturnSelf();
        $ormBuilder->method('where')->willReturnSelf();
        $ormBuilder->method('build')->willReturn($liveQuery);

        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->method('from')->with($entityType)->willReturnSelf();
        $coreSelectBuilder->method('forUser')->with($user)->willReturnSelf();
        $coreSelectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $coreSelectBuilder->method('buildQueryBuilder')->willReturn($ormBuilder);

        $this->selectBuilderFactory->expects($this->once())
            ->method('create')
            ->willReturn($coreSelectBuilder);

        $liveEntities = [];

        foreach ($liveMap as $id => $name) {
            $entity = new CoreEntity(
                $entityType,
                [
                    'attributes' => [
                        'id' => ['type' => CoreEntity::ID],
                        'name' => ['type' => CoreEntity::VARCHAR],
                    ],
                ],
                $this->entityManager,
            );
            $entity->set(['id' => $id, 'name' => $name]);
            $liveEntities[] = $entity;
        }

        $existingEntities = [];

        foreach ($existingIds as $id) {
            $entity = new CoreEntity(
                $entityType,
                [
                    'attributes' => [
                        'id' => ['type' => CoreEntity::ID],
                    ],
                ],
                $this->entityManager,
            );
            $entity->set(['id' => $id]);
            $existingEntities[] = $entity;
        }

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->willReturnCallback(
            function (SelectQuery $query) use ($liveQuery, $liveEntities, $deletedEntities, $existingEntities, $entityType): RDBSelectBuilder {
                $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);

                if ($query === $liveQuery) {
                    $rdbSelectBuilder->method('find')->willReturn(new EntityCollection($liveEntities, $entityType));
                } elseif ($query->getSelect() !== []) {
                    $rdbSelectBuilder->method('find')->willReturn(new EntityCollection($existingEntities, $entityType));
                } else {
                    $rdbSelectBuilder->method('find')->willReturn(new EntityCollection($deletedEntities, $entityType));
                }

                return $rdbSelectBuilder;
            }
        );

        $this->entityManager->method('getDefs')->willReturn($defs);
        $this->entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => $type === $entityType
        );
        $this->entityManager->method('getRepository')->with($entityType)->willReturn($repo);
        $this->entityManager->method('getRDBRepository')->with($entityType)->willReturn($repo);
    }

    /**
     * @param array<string, array<string, ?string>> $returnedMapByType
     */
    private function setupMultiEntityNameBatchMock(User $user, array $returnedMapByType): void
    {
        $entityTypes = array_keys($returnedMapByType);

        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('hasAttribute')->willReturnCallback(
            static fn (string $attr): bool => $attr === Field::NAME
        );

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(
            static fn (string $type): bool => in_array($type, $entityTypes, true)
        );
        $defs->method('getEntity')->willReturn($entityDefs);

        $reposByType = [];

        foreach ($returnedMapByType as $entityType => $returnedMap) {
            $entities = [];

            foreach ($returnedMap as $id => $name) {
                $entity = new CoreEntity(
                    $entityType,
                    [
                        'attributes' => [
                            'id' => ['type' => CoreEntity::ID],
                            'name' => ['type' => CoreEntity::VARCHAR],
                        ],
                    ],
                    $this->entityManager,
                );
                $entity->set(['id' => $id, 'name' => $name]);
                $entities[] = $entity;
            }

            $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
            $rdbSelectBuilder->method('find')->willReturn(new EntityCollection($entities, $entityType));

            $repo = $this->createMock(RDBRepository::class);
            $repo->method('clone')->willReturn($rdbSelectBuilder);

            $reposByType[$entityType] = $repo;
        }

        $this->selectBuilderFactory->method('create')->willReturnCallback(
            function () use ($user): CoreSelectBuilder {
                $selectQuery = $this->createMock(SelectQuery::class);

                $ormBuilder = $this->createMock(OrmSelectBuilder::class);
                $ormBuilder->method('select')->with([Attribute::ID, Field::NAME])->willReturnSelf();
                $ormBuilder->method('where')->willReturnSelf();
                $ormBuilder->method('build')->willReturn($selectQuery);

                $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
                $coreSelectBuilder->method('from')->willReturnSelf();
                $coreSelectBuilder->method('forUser')->with($user)->willReturnSelf();
                $coreSelectBuilder->method('withAccessControlFilter')->willReturnSelf();
                $coreSelectBuilder->method('buildQueryBuilder')->willReturn($ormBuilder);

                return $coreSelectBuilder;
            }
        );

        $this->entityManager->method('getDefs')->willReturn($defs);
        $this->entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => in_array($type, $entityTypes, true)
        );
        $this->entityManager->method('getRepository')->willReturnCallback(
            static fn (string $type): RDBRepository => $reposByType[$type]
        );
        $this->entityManager->method('getRDBRepository')->willReturnCallback(
            static fn (string $type): RDBRepository => $reposByType[$type]
        );
    }

    /**
     * @param string[] $entityTypes
     */
    private function setupDefsAndRepoForEntityTypes(array $entityTypes): void
    {
        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('hasAttribute')->willReturnCallback(
            static fn (string $attr): bool => $attr === Field::NAME
        );

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(
            static fn (string $type): bool => in_array($type, $entityTypes, true)
        );
        $defs->method('getEntity')->willReturn($entityDefs);

        $repo = $this->createMock(RDBRepository::class);

        $this->entityManager->method('getDefs')->willReturn($defs);
        $this->entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => in_array($type, $entityTypes, true)
        );
        $this->entityManager->method('getRepository')->willReturn($repo);
    }

    /**
     * @param array<string, ?string> $returnedMap
     * @param ?string[] $capturedIds
     */
    private function setupEntityNameBatchMock(
        string $entityType,
        User $user,
        array $returnedMap,
        int $expectedCalls,
        ?array &$capturedIds,
    ): void {
        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('hasAttribute')->willReturnCallback(
            static fn (string $attr): bool => $attr === Field::NAME
        );

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(
            static fn (string $type): bool => $type === $entityType
        );
        $defs->method('getEntity')->with($entityType)->willReturn($entityDefs);

        $selectQuery = $this->createMock(SelectQuery::class);

        $ormBuilder = $this->createMock(OrmSelectBuilder::class);
        $ormBuilder->method('select')->with([Attribute::ID, Field::NAME])->willReturnSelf();
        $ormBuilder->method('where')->willReturnCallback(
            static function (array $where) use (&$capturedIds, $ormBuilder): OrmSelectBuilder {
                /** @var string[] $ids */
                $ids = $where[Attribute::ID] ?? [];
                $capturedIds = $ids;

                return $ormBuilder;
            }
        );
        $ormBuilder->method('build')->willReturn($selectQuery);

        $coreSelectBuilder = $this->createMock(CoreSelectBuilder::class);
        $coreSelectBuilder->method('from')->with($entityType)->willReturnSelf();
        $coreSelectBuilder->method('forUser')->with($user)->willReturnSelf();
        $coreSelectBuilder->method('withAccessControlFilter')->willReturnSelf();
        $coreSelectBuilder->method('buildQueryBuilder')->willReturn($ormBuilder);

        $this->selectBuilderFactory->expects($this->exactly($expectedCalls))
            ->method('create')
            ->willReturn($coreSelectBuilder);

        $entities = [];

        foreach ($returnedMap as $id => $name) {
            $entity = new CoreEntity(
                $entityType,
                [
                    'attributes' => [
                        'id' => ['type' => CoreEntity::ID],
                        'name' => ['type' => CoreEntity::VARCHAR],
                    ],
                ],
                $this->entityManager,
            );
            $entity->set(['id' => $id, 'name' => $name]);
            $entities[] = $entity;
        }

        $rdbSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $rdbSelectBuilder->method('find')->willReturn(new EntityCollection($entities, $entityType));

        $repo = $this->createMock(RDBRepository::class);
        $repo->method('clone')->with($selectQuery)->willReturn($rdbSelectBuilder);

        $this->entityManager->method('getDefs')->willReturn($defs);
        $this->entityManager->method('hasRepository')->willReturnCallback(
            static fn (string $type): bool => $type === $entityType
        );
        $this->entityManager->method('getRepository')->with($entityType)->willReturn($repo);
        $this->entityManager->method('getRDBRepository')->with($entityType)->willReturn($repo);
    }

    public function testAuditFollowupsRelatedEntityIdEmailAndPostAttachmentsCreatedByGenderAndAssignForbiddenAttrs(): void
    {
        $user = $this->createMock(User::class);
        $user->method('hasId')->willReturn(true);
        $user->method('getId')->willReturn('viewer-1');

        // 1. TYPE_CREATE_RELATED with relatedId set (soft-deleted unauthorized Opportunity) AND diverged data.entityId.
        $savedCreateRelated1 = null;
        $noteSoftDeletedRelated = $this->createCloningNote(
            Note::TYPE_CREATE_RELATED,
            'Account',
            (object) ['entityType' => 'Opportunity', 'entityId' => 'opp-denied', 'entityName' => 'Secret SoftDeleted Deal'],
            $savedCreateRelated1,
        );
        $noteSoftDeletedRelated->method('getRelatedType')->willReturn('Opportunity');
        $noteSoftDeletedRelated->method('getRelatedId')->willReturn('opp-denied');

        $savedCreateRelated2 = null;
        $noteDivergedEntityId = $this->createCloningNote(
            Note::TYPE_RELATE,
            'Account',
            (object) ['entityType' => 'Opportunity', 'entityId' => 'opp-denied', 'entityName' => 'Spoofed Deal'],
            $savedCreateRelated2,
        );
        $noteDivergedEntityId->method('getRelatedType')->willReturn('Opportunity');
        $noteDivergedEntityId->method('getRelatedId')->willReturn('opp-allowed');

        // 2. TYPE_EMAIL_RECEIVED when Email scope read = false -> attachmentsIds/Names/Types & data.attachmentsIds scrubbed.
        $savedEmail = null;
        $emailNote = $this->createCloningNote(
            Note::TYPE_EMAIL_RECEIVED,
            'Case',
            (object) ['emailName' => 'Secret', 'attachmentsIds' => ['att-1']],
            $savedEmail,
        );
        $emailAttrs = [
            'attachmentsIds' => ['att-1'],
            'attachmentsNames' => (object) ['att-1' => 'secret-contract.pdf'],
            'attachmentsTypes' => (object) ['att-1' => 'application/pdf'],
        ];
        $emailNote->method('get')->willReturnCallback(static function (string $attr) use (&$emailAttrs): mixed {
            return $emailAttrs[$attr] ?? null;
        });
        $emailNote->method('set')->willReturnCallback(static function (string $attr, mixed $val) use (&$emailAttrs, $emailNote): Note {
            $emailAttrs[$attr] = $val;

            return $emailNote;
        });

        // 3. TYPE_POST when Note.attachments field forbidden -> attachments scrubbed; plus createdByGender scrubbed when User.gender denied.
        $savedPost = null;
        $postNote = $this->createCloningNote(
            Note::TYPE_POST,
            'Case',
            (object) ['attachmentsIds' => ['att-2']],
            $savedPost,
        );
        $postNote->method('getCreatedById')->willReturn('other-user-1');
        $postAttrs = [
            'createdByName' => 'Other User',
            'createdByGender' => 'Female',
            'attachmentsIds' => ['att-2'],
            'attachmentsNames' => ['att-2' => 'private.png'],
            'attachmentsTypes' => ['att-2' => 'image/png'],
        ];
        $postNote->method('get')->willReturnCallback(static function (string $attr) use (&$postAttrs): mixed {
            return $postAttrs[$attr] ?? null;
        });
        $postNote->method('set')->willReturnCallback(static function (string $attr, mixed $val) use (&$postAttrs, $postNote): Note {
            $postAttrs[$attr] = $val;

            return $postNote;
        });

        // 4. TYPE_ASSIGN when assignedUserId/assignedUsersIds are in forbiddenAttributeList.
        $savedAssign = null;
        $assignNote = $this->createCloningNote(
            Note::TYPE_ASSIGN,
            'Case',
            (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u-other',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Secret Assignee',
                Note::DATA_ATTR_ASSIGNED_USERS => [['id' => 'u-other', 'name' => 'Secret Assignee']],
            ],
            $savedAssign,
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkAdmin')->willReturn(false);
        $aclManager->method('tryCheck')->willReturnCallback(
            static fn (User $u, mixed $subject, ?string $action = null): bool =>
                $subject !== Email::ENTITY_TYPE
        );
        $aclManager->method('checkField')->willReturnCallback(
            static function (User $u, string $scope, string $field): bool {
                if ($scope === Note::ENTITY_TYPE && $field === Note::FIELD_ATTACHMENTS) {
                    return false;
                }

                if ($scope === User::ENTITY_TYPE && $field === 'gender') {
                    return false;
                }

                return true;
            }
        );
        $aclManager->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static function (User $u, string $scope): array {
                if ($scope === 'Case') {
                    return ['assignedUserId', 'assignedUsersIds'];
                }

                return [];
            }
        );
        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        $this->setupMultiEntityNameBatchMock($user, [
            'Opportunity' => ['opp-allowed' => 'Allowed Deal'],
            User::ENTITY_TYPE => ['other-user-1' => 'Other User'],
        ]);

        $this->noteAccessControl->applyCollection(
            [$noteSoftDeletedRelated, $noteDivergedEntityId, $emailNote, $postNote, $assignNote],
            $user,
        );

        $this->assertInstanceOf(stdClass::class, $savedCreateRelated1);
        $this->assertFalse(property_exists($savedCreateRelated1, 'entityName'));

        $this->assertInstanceOf(stdClass::class, $savedCreateRelated2);
        $this->assertFalse(property_exists($savedCreateRelated2, 'entityName'));

        $this->assertInstanceOf(stdClass::class, $savedEmail);
        $this->assertFalse(property_exists($savedEmail, 'attachmentsIds'));
        $this->assertSame([], $emailAttrs['attachmentsIds']);
        $this->assertEquals((object) [], $emailAttrs['attachmentsNames']);
        $this->assertEquals((object) [], $emailAttrs['attachmentsTypes']);

        $this->assertInstanceOf(stdClass::class, $savedPost);
        $this->assertFalse(property_exists($savedPost, 'attachmentsIds'));
        $this->assertSame([], $postAttrs['attachmentsIds']);
        $this->assertSame([], $postAttrs['attachmentsNames']);
        $this->assertSame([], $postAttrs['attachmentsTypes']);
        $this->assertNull($postAttrs['createdByGender']);
        $this->assertSame('Other User', $postAttrs['createdByName']);

        $this->assertInstanceOf(stdClass::class, $savedAssign);
        $this->assertFalse(property_exists($savedAssign, Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($savedAssign, Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertFalse(property_exists($savedAssign, Note::DATA_ATTR_ASSIGNED_USERS));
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
