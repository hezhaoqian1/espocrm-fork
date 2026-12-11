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

use Closure;
use Espo\Core\Acl;
use Espo\Core\Acl\AssignmentChecker\Helper as AssignmentHelper;
use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Job\Job\Data as JobData;
use Espo\Core\Name\Field;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Portal\AclManagerContainer as PortalAclManagerContainer;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\ServiceContainer as RecordServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\FieldUtil;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\SystemUser;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\StreamSubscription;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Mapper\Mapper;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Delete;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\Tools\Notification\Service as NotificationService;
use Espo\Tools\Object\MetadataProvider as ObjectMetadataProvider;
use Espo\Tools\Stream\FollowerRecordService;
use Espo\Tools\Stream\Jobs\AutoFollow;
use Espo\Tools\Stream\Jobs\ControlFollowers;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\Service;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use stdClass;

class StreamFollowersAndNoteAclSecurityTest extends TestCase
{
    // ---------------------------------------------------------------------
    // NoteAccessControl tests
    // ---------------------------------------------------------------------

    public function testNoteAccessControlStatusRedactsValueAndStyleWhenStatusFieldForbidden(): void
    {
        $user = $this->createUserMock('user-1');

        $note = $this->createNoteWithData(
            type: Note::TYPE_STATUS,
            parentType: CaseObj::ENTITY_TYPE,
            data: (object) [
                'value' => 'Closed',
                'style' => 'success',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')
            ->with($user, CaseObj::ENTITY_TYPE, 'status', Table::ACTION_READ)
            ->willReturn(false);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with('scopes.Case.statusField')
            ->willReturn('status');

        $control = new NoteAccessControl(
            $provider,
            $metadata,
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertFalse(property_exists($data, 'value'));
        $this->assertFalse(property_exists($data, 'style'));
    }

    public function testNoteAccessControlStatusPreservesValueAndStyleWhenStatusFieldAllowed(): void
    {
        $user = $this->createUserMock('user-1');

        $note = $this->createNoteWithData(
            type: Note::TYPE_STATUS,
            parentType: CaseObj::ENTITY_TYPE,
            data: (object) [
                'value' => 'Closed',
                'style' => 'success',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')
            ->with($user, CaseObj::ENTITY_TYPE, 'status', Table::ACTION_READ)
            ->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with('scopes.Case.statusField')
            ->willReturn('status');

        $control = new NoteAccessControl(
            $provider,
            $metadata,
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertSame('Closed', $data->value ?? null);
        $this->assertSame('success', $data->style ?? null);
    }

    public function testNoteAccessControlStatusPreservesExplicitAllowedFieldWhenMetadataStatusFieldForbidden(): void
    {
        $user = $this->createUserMock('user-1');

        $note = $this->createNoteWithData(
            type: Note::TYPE_STATUS,
            parentType: CaseObj::ENTITY_TYPE,
            data: (object) [
                'field' => 'stage',
                'value' => 'Qualification',
                'style' => 'primary',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')
            ->willReturnCallback(
                fn (User $u, string $scope, string $field, string $action): bool =>
                    $scope === CaseObj::ENTITY_TYPE &&
                    $field === 'stage' &&
                    $action === Table::ACTION_READ
            );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with('scopes.Case.statusField')
            ->willReturn('status');

        $control = new NoteAccessControl(
            $provider,
            $metadata,
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        // Fail-closed: even if $data->field points to an allowed field ('stage'), forbidden scopes.Case.statusField ('status') must redact status payload.
        $this->assertFalse(property_exists($data, 'field'));
        $this->assertFalse(property_exists($data, 'value'));
        $this->assertFalse(property_exists($data, 'style'));
    }

    public function testNoteAccessControlUpdateHandlesMalformedNonStringFieldsWithoutCrash(): void
    {
        $user = $this->createUserMock('user-1');

        $note = $this->createNoteWithData(
            type: Note::TYPE_UPDATE,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'fields' => ['name', (object) ['nested' => 'bad'], ['arr'], 123, 'secretField'],
                'attributes' => (object) [
                    'was' => (object) ['name' => 'Old', 'secretField' => 'HiddenOld'],
                    'became' => (object) ['name' => 'New', 'secretField' => 'HiddenNew'],
                ],
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenFieldList')->willReturn(['secretField']);
        $aclManager->method('getScopeForbiddenAttributeList')->willReturn(['secretField']);
        $aclManager->method('checkField')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertSame(['name'], $data->fields ?? null);
        $this->assertFalse(property_exists($data->attributes->was, 'secretField'));
        $this->assertFalse(property_exists($data->attributes->became, 'secretField'));
    }

    public function testNoteAccessControlStatusRedactsFieldValueAndStyleWhenExplicitStatusFieldForbidden(): void
    {
        $user = $this->createUserMock('user-1');

        $note = $this->createNoteWithData(
            type: Note::TYPE_STATUS,
            parentType: CaseObj::ENTITY_TYPE,
            data: (object) [
                'field' => 'status',
                'value' => 'Closed',
                'style' => 'success',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')
            ->with($user, CaseObj::ENTITY_TYPE, 'status', Table::ACTION_READ)
            ->willReturn(false);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertFalse(property_exists($data, 'field'));
        $this->assertFalse(property_exists($data, 'value'));
        $this->assertFalse(property_exists($data, 'style'));
    }

    public function testNoteAccessControlAssignRedactsAssignedUserWhenFieldForbidden(): void
    {
        $user = $this->createUserMock('user-1');

        $note = $this->createNoteWithData(
            type: Note::TYPE_ASSIGN,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'secret-user-1',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Secret Executive',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')
            ->willReturnCallback(
                fn (User $u, string $scope, string $field, string $action): bool =>
                    !($scope === Account::ENTITY_TYPE && $field === Field::ASSIGNED_USER && $action === Table::ACTION_READ)
            );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertFalse(property_exists($data, Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_ASSIGNED_USER_NAME));
    }

    public function testNoteAccessControlAssignRedactsMultiAssignedUsersWhenFieldForbidden(): void
    {
        $user = $this->createUserMock('user-1');

        $note = $this->createNoteWithData(
            type: Note::TYPE_ASSIGN,
            parentType: Contact::ENTITY_TYPE,
            data: (object) [
                Note::DATA_ATTR_ADDED_ASSIGNED_USERS => [['id' => 'u2', 'name' => 'Secret Two']],
                Note::DATA_ATTR_REMOVED_ASSIGNED_USERS => [['id' => 'u3', 'name' => 'Secret Three']],
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')
            ->willReturnCallback(
                fn (User $u, string $scope, string $field, string $action): bool =>
                    !($scope === Contact::ENTITY_TYPE && $field === Field::ASSIGNED_USERS && $action === Table::ACTION_READ)
            );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertFalse(property_exists($data, Note::DATA_ATTR_ADDED_ASSIGNED_USERS));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_REMOVED_ASSIGNED_USERS));
    }

    public function testNoteAccessControlAssignPreservesAssignedUserWhenFieldAllowed(): void
    {
        $user = $this->createUserMock('user-1');

        $note = $this->createNoteWithData(
            type: Note::TYPE_ASSIGN,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u2',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Alice',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertSame('u2', $data->{Note::DATA_ATTR_ASSIGNED_USER_ID} ?? null);
        $this->assertSame('Alice', $data->{Note::DATA_ATTR_ASSIGNED_USER_NAME} ?? null);
    }

    public function testNoteAccessControlCreateRedactsForbiddenAssignedUserAssignedUsersAndStatus(): void
    {
        $user = $this->createUserMock('user-1');

        $note = $this->createNoteWithData(
            type: Note::TYPE_CREATE,
            parentType: CaseObj::ENTITY_TYPE,
            data: (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u-secret',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Secret Owner',
                Note::DATA_ATTR_ASSIGNED_USERS => [['id' => 'u-m1', 'name' => 'Multi Secret']],
                'assignedUsersIds' => ['u-m1'],
                'assignedUsersNames' => (object) ['u-m1' => 'Multi Secret'],
                Note::DATA_ATTR_STATUS_FIELD => 'status',
                Note::DATA_ATTR_STATUS_VALUE => 'Escalated',
                'statusStyle' => 'danger',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')
            ->willReturnCallback(
                fn (User $u, string $scope, string $field, string $action): bool =>
                    !in_array($field, [Field::ASSIGNED_USER, Field::ASSIGNED_USERS, 'status'], true)
            );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Case.statusField')->willReturn('status');

        $control = new NoteAccessControl(
            $provider,
            $metadata,
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertFalse(property_exists($data, Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_ASSIGNED_USERS));
        $this->assertFalse(property_exists($data, 'assignedUsersIds'));
        $this->assertFalse(property_exists($data, 'assignedUsersNames'));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_STATUS_VALUE));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_STATUS_FIELD));
        $this->assertFalse(property_exists($data, 'statusStyle'));
    }

    public function testNoteAccessControlCreateRedactsStatusUsingMetadataFallbackWhenStatusFieldOmitted(): void
    {
        $user = $this->createUserMock('user-1');

        $note = $this->createNoteWithData(
            type: Note::TYPE_CREATE,
            parentType: CaseObj::ENTITY_TYPE,
            data: (object) [
                Note::DATA_ATTR_STATUS_VALUE => 'Confidential',
                'statusStyle' => 'warning',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')
            ->willReturnCallback(
                fn (User $u, string $scope, string $field, string $action): bool => $field !== 'status'
            );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Case.statusField')->willReturn('status');

        $control = new NoteAccessControl(
            $provider,
            $metadata,
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertFalse(property_exists($data, Note::DATA_ATTR_STATUS_VALUE));
        $this->assertFalse(property_exists($data, 'statusStyle'));
    }

    public function testNoteAccessControlCreatePreservesAllowedFields(): void
    {
        $user = $this->createUserMock('user-1');

        $note = $this->createNoteWithData(
            type: Note::TYPE_CREATE,
            parentType: CaseObj::ENTITY_TYPE,
            data: (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u1',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Bob',
                Note::DATA_ATTR_STATUS_FIELD => 'status',
                Note::DATA_ATTR_STATUS_VALUE => 'New',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkField')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Case.statusField')->willReturn('status');

        $control = new NoteAccessControl(
            $provider,
            $metadata,
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertSame('u1', $data->{Note::DATA_ATTR_ASSIGNED_USER_ID} ?? null);
        $this->assertSame('Bob', $data->{Note::DATA_ATTR_ASSIGNED_USER_NAME} ?? null);
        $this->assertSame('status', $data->{Note::DATA_ATTR_STATUS_FIELD} ?? null);
        $this->assertSame('New', $data->{Note::DATA_ATTR_STATUS_VALUE} ?? null);
    }

    public function testNoteAccessControlEmailReceivedRedactsPersonWhenScopeForbidden(): void
    {
        $user = $this->createUserMock('user-1');

        $note = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'email-1',
                'emailName' => 'Hello',
                Note::DATA_ATTR_PERSON_TYPE => Lead::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'lead-1',
                Note::DATA_ATTR_PERSON_NAME => 'Hidden Lead',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')
            ->with($user, Lead::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(false);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertSame('email-1', $data->emailId ?? null);
        $this->assertSame('Hello', $data->emailName ?? null);
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_TYPE));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_ID));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_NAME));
    }

    public function testNoteAccessControlEmailReceivedRedactsPersonWhenEntityReadForbidden(): void
    {
        $user = $this->createUserMock('user-1');
        $contact = $this->createMock(Entity::class);
        $contact->method('getEntityType')->willReturn(Contact::ENTITY_TYPE);
        $contact->method('getId')->willReturn('contact-secret');

        $note = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'email-1',
                'emailName' => 'Subject',
                Note::DATA_ATTR_PERSON_TYPE => Contact::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'contact-secret',
                Note::DATA_ATTR_PERSON_NAME => 'Private Contact',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')
            ->willReturnCallback(function (User $u, string|Entity $subject, ?string $action) use ($contact): bool {
                if ($subject === Contact::ENTITY_TYPE && $action === Table::ACTION_READ) {
                    return true;
                }

                if ($subject === $contact && $action === Table::ACTION_READ) {
                    return false;
                }

                return false;
            });

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(Contact::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')
            ->with(Contact::ENTITY_TYPE, 'contact-secret')
            ->willReturn($contact);

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_TYPE));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_ID));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_NAME));
    }

    public function testNoteAccessControlEmailSentRedactsPersonWhenEntityReadForbidden(): void
    {
        $portalUser = $this->createUserMock('portal-1', isPortal: true);
        $internalSender = $this->createUserMock('internal-1', isPortal: false);

        $note = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_SENT,
            parentType: CaseObj::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'email-2',
                'emailName' => 'Reply',
                Note::DATA_ATTR_PERSON_TYPE => User::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'internal-1',
                Note::DATA_ATTR_PERSON_NAME => 'Internal Agent',
            ],
        );

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->method('tryCheck')
            ->willReturnCallback(function (User $u, string|Entity $subject, ?string $action) use ($internalSender): bool {
                if ($subject === User::ENTITY_TYPE && $action === Table::ACTION_READ) {
                    return true; // Portal has User read = own.
                }

                if ($subject === $internalSender && $action === Table::ACTION_READ) {
                    return false;
                }

                return false;
            });

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($portalUser)->willReturn($portalAclManager);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(User::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')
            ->with(User::ENTITY_TYPE, 'internal-1')
            ->willReturn($internalSender);

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        $control->apply($note, $portalUser);

        $data = $note->getData();

        $this->assertSame('email-2', $data->emailId ?? null);
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_TYPE));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_ID));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_NAME));
    }

    public function testNoteAccessControlEmailReceivedRedactsPersonNameWhenNameFieldForbidden(): void
    {
        $user = $this->createUserMock('user-1');
        $contact = $this->createMock(Entity::class);

        $note = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'email-3',
                Note::DATA_ATTR_PERSON_TYPE => Contact::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'contact-1',
                Note::DATA_ATTR_PERSON_NAME => 'Redacted Name',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('checkField')
            ->with($user, Contact::ENTITY_TYPE, Field::NAME, Table::ACTION_READ)
            ->willReturn(false);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $contactSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $contactSelectBuilder->method('findOne')->willReturn($contact);
        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('clone')->willReturn($contactSelectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(Contact::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getRDBRepository')->with(Contact::ENTITY_TYPE)->willReturn($contactRepo);

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertSame(Contact::ENTITY_TYPE, $data->{Note::DATA_ATTR_PERSON_TYPE} ?? null);
        $this->assertSame('contact-1', $data->{Note::DATA_ATTR_PERSON_ID} ?? null);
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_NAME));
    }

    public function testNoteAccessControlEmailSentPreservesPersonWhenAllowed(): void
    {
        $user = $this->createUserMock('user-1');
        $sender = $this->createUserMock('user-2');

        $note = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_SENT,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'email-4',
                Note::DATA_ATTR_PERSON_TYPE => User::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'user-2',
                Note::DATA_ATTR_PERSON_NAME => 'Allowed Agent',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $senderSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $senderSelectBuilder->method('findOne')->willReturn($sender);
        $senderRepo = $this->createMock(RDBRepository::class);
        $senderRepo->method('clone')->willReturn($senderSelectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(User::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($senderRepo);

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertSame(User::ENTITY_TYPE, $data->{Note::DATA_ATTR_PERSON_TYPE} ?? null);
        $this->assertSame('user-2', $data->{Note::DATA_ATTR_PERSON_ID} ?? null);
        $this->assertSame('Allowed Agent', $data->{Note::DATA_ATTR_PERSON_NAME} ?? null);
    }

    public function testNoteAccessControlEmailReceivedRedactsDeletedPersonWhenNotReadAll(): void
    {
        $user = $this->createUserMock('user-1');

        $note = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'email-5',
                Note::DATA_ATTR_PERSON_TYPE => Lead::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'deleted-lead-1',
                Note::DATA_ATTR_PERSON_NAME => 'Deleted Private Lead',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')
            ->with($user, Lead::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);
        $aclManager->method('checkReadAll')
            ->with($user, Lead::ENTITY_TYPE)
            ->willReturn(false);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(Lead::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')
            ->with(Lead::ENTITY_TYPE, 'deleted-lead-1')
            ->willReturn(null);

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_TYPE));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_ID));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_NAME));
    }

    public function testNoteAccessControlUpdateRedactsForbiddenFieldsAndStatusValue(): void
    {
        $user = $this->createUserMock('user-1');

        $note = $this->createNoteWithData(
            type: Note::TYPE_UPDATE,
            parentType: CaseObj::ENTITY_TYPE,
            data: (object) [
                'fields' => ['name', 'secretField'],
                'attributes' => (object) [
                    'was' => (object) ['name' => 'Old', 'secretField' => 'HiddenOld'],
                    'became' => (object) ['name' => 'New', 'secretField' => 'HiddenNew'],
                ],
                'value' => 'Closed',
                'style' => 'success',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('getScopeForbiddenFieldList')
            ->with($user, CaseObj::ENTITY_TYPE)
            ->willReturn(['secretField', 'status']);
        $aclManager->method('getScopeForbiddenAttributeList')
            ->with($user, CaseObj::ENTITY_TYPE)
            ->willReturn(['secretField']);
        $aclManager->method('checkField')
            ->with($user, CaseObj::ENTITY_TYPE, 'status', Table::ACTION_READ)
            ->willReturn(false);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Case.statusField')->willReturn('status');

        $control = new NoteAccessControl(
            $provider,
            $metadata,
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertSame(['name'], $data->fields ?? null);
        $this->assertSame('Old', $data->attributes->was->name ?? null);
        $this->assertFalse(property_exists($data->attributes->was, 'secretField'));
        $this->assertFalse(property_exists($data->attributes->became, 'secretField'));
        $this->assertFalse(property_exists($data, 'value'));
        $this->assertFalse(property_exists($data, 'style'));
    }

    public function testNoteAccessControlUpdateFailsClosedOnNotAvailable(): void
    {
        $user = $this->createUserMock('portal-orphan', isPortal: true);

        $note = $this->createNoteWithData(
            type: Note::TYPE_UPDATE,
            parentType: CaseObj::ENTITY_TYPE,
            data: (object) [
                'fields' => ['name', 'status'],
                'attributes' => (object) [
                    'was' => (object) ['name' => 'Old', 'status' => 'New'],
                    'became' => (object) ['name' => 'New', 'status' => 'Closed'],
                ],
                'value' => 'Closed',
                'style' => 'success',
            ],
        );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willThrowException(new NotAvailable('Portal missing.'));

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertSame([], $data->fields ?? null);
        $this->assertSame([], (array) ($data->attributes->was ?? []));
        $this->assertSame([], (array) ($data->attributes->became ?? []));
        $this->assertFalse(property_exists($data, 'value'));
        $this->assertFalse(property_exists($data, 'style'));
    }

    public function testNoteAccessControlStatusFailsClosedOnNotAvailable(): void
    {
        $user = $this->createUserMock('portal-orphan', isPortal: true);

        $note = $this->createNoteWithData(
            type: Note::TYPE_STATUS,
            parentType: CaseObj::ENTITY_TYPE,
            data: (object) [
                'field' => 'status',
                'value' => 'Closed',
                'style' => 'success',
            ],
        );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willThrowException(new NotAvailable('Portal missing.'));

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertFalse(property_exists($data, 'field'));
        $this->assertFalse(property_exists($data, 'value'));
        $this->assertFalse(property_exists($data, 'style'));
    }

    public function testNoteAccessControlAssignFailsClosedOnNotAvailable(): void
    {
        $user = $this->createUserMock('portal-orphan', isPortal: true);

        $note = $this->createNoteWithData(
            type: Note::TYPE_ASSIGN,
            parentType: CaseObj::ENTITY_TYPE,
            data: (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u1',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Owner',
                Note::DATA_ATTR_ADDED_ASSIGNED_USERS => [['id' => 'u2', 'name' => 'Added']],
                Note::DATA_ATTR_REMOVED_ASSIGNED_USERS => [['id' => 'u3', 'name' => 'Removed']],
            ],
        );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willThrowException(new NotAvailable('Portal missing.'));

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertFalse(property_exists($data, Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_ADDED_ASSIGNED_USERS));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_REMOVED_ASSIGNED_USERS));
    }

    public function testNoteAccessControlCreateFailsClosedOnNotAvailable(): void
    {
        $user = $this->createUserMock('portal-orphan', isPortal: true);

        $note = $this->createNoteWithData(
            type: Note::TYPE_CREATE,
            parentType: CaseObj::ENTITY_TYPE,
            data: (object) [
                Note::DATA_ATTR_ASSIGNED_USER_ID => 'u1',
                Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Owner',
                Note::DATA_ATTR_ASSIGNED_USERS => [['id' => 'u2', 'name' => 'Multi']],
                'assignedUsersIds' => ['u2'],
                'assignedUsersNames' => (object) ['u2' => 'Multi'],
                Note::DATA_ATTR_STATUS_FIELD => 'status',
                Note::DATA_ATTR_STATUS_VALUE => 'Escalated',
                'statusStyle' => 'danger',
            ],
        );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willThrowException(new NotAvailable('Portal missing.'));

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertFalse(property_exists($data, Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_ASSIGNED_USERS));
        $this->assertFalse(property_exists($data, 'assignedUsersIds'));
        $this->assertFalse(property_exists($data, 'assignedUsersNames'));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_STATUS_FIELD));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_STATUS_VALUE));
        $this->assertFalse(property_exists($data, 'statusStyle'));
    }

    public function testNoteAccessControlEmailFailsClosedOnNotAvailable(): void
    {
        $user = $this->createUserMock('portal-orphan', isPortal: true);

        $receivedNote = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: CaseObj::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'email-1',
                'emailName' => 'Inbound',
                Note::DATA_ATTR_PERSON_TYPE => Contact::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'contact-1',
                Note::DATA_ATTR_PERSON_NAME => 'Hidden Contact',
            ],
        );

        $sentNote = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_SENT,
            parentType: CaseObj::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'email-2',
                'emailName' => 'Outbound',
                Note::DATA_ATTR_PERSON_TYPE => User::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'user-2',
                Note::DATA_ATTR_PERSON_NAME => 'Hidden Agent',
            ],
        );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willThrowException(new NotAvailable('Portal missing.'));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        $control->apply($receivedNote, $user);
        $control->apply($sentNote, $user);

        foreach ([$receivedNote, $sentNote] as $note) {
            $data = $note->getData();
            $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_TYPE));
            $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_ID));
            $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_NAME));
        }

        $this->assertSame('email-1', $receivedNote->getData()->emailId ?? null);
        $this->assertSame('email-2', $sentNote->getData()->emailId ?? null);
    }

    public function testNoteAccessControlEmailScrubsPersonWhenPersonEntityIdMissingOrEmptyAndNotReadAll(): void
    {
        $user = $this->createUserMock('user-1');

        $missingIdNote = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'email-missing-id',
                Note::DATA_ATTR_PERSON_TYPE => Lead::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_NAME => 'Hidden Lead',
            ],
        );

        $emptyIdNote = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_SENT,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'email-empty-id',
                Note::DATA_ATTR_PERSON_TYPE => Lead::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => '',
                Note::DATA_ATTR_PERSON_NAME => 'Hidden Lead Two',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')
            ->with($user, Lead::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);
        $aclManager->method('checkReadAll')
            ->with($user, Lead::ENTITY_TYPE)
            ->willReturn(false);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(Lead::ENTITY_TYPE)->willReturn(true);
        $entityManager->expects($this->never())->method('getEntityById');

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        $control->apply($missingIdNote, $user);
        $control->apply($emptyIdNote, $user);

        foreach ([$missingIdNote, $emptyIdNote] as $note) {
            $data = $note->getData();
            $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_TYPE));
            $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_ID));
            $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_NAME));
        }

        $this->assertSame('email-missing-id', $missingIdNote->getData()->emailId ?? null);
        $this->assertSame('email-empty-id', $emptyIdNote->getData()->emailId ?? null);
    }

    public function testNoteAccessControlEmailPreservesPersonWhenPersonEntityIdMissingOrEmptyAndReadAll(): void
    {
        $user = $this->createUserMock('user-1');

        $missingIdNote = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'email-missing-id',
                Note::DATA_ATTR_PERSON_TYPE => Lead::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_NAME => 'Visible Lead',
            ],
        );

        $emptyIdNote = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_SENT,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'email-empty-id',
                Note::DATA_ATTR_PERSON_TYPE => Lead::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => '',
                Note::DATA_ATTR_PERSON_NAME => 'Visible Lead Two',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')
            ->with($user, Lead::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);
        $aclManager->method('checkReadAll')
            ->with($user, Lead::ENTITY_TYPE)
            ->willReturn(true);
        $aclManager->method('checkField')
            ->with($user, Lead::ENTITY_TYPE, Field::NAME, Table::ACTION_READ)
            ->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(Lead::ENTITY_TYPE)->willReturn(true);
        $entityManager->expects($this->never())->method('getEntityById');

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        $control->apply($missingIdNote, $user);
        $control->apply($emptyIdNote, $user);

        $missingData = $missingIdNote->getData();
        $this->assertSame(Lead::ENTITY_TYPE, $missingData->{Note::DATA_ATTR_PERSON_TYPE} ?? null);
        $this->assertSame('Visible Lead', $missingData->{Note::DATA_ATTR_PERSON_NAME} ?? null);

        $emptyData = $emptyIdNote->getData();
        $this->assertSame(Lead::ENTITY_TYPE, $emptyData->{Note::DATA_ATTR_PERSON_TYPE} ?? null);
        $this->assertSame('', $emptyData->{Note::DATA_ATTR_PERSON_ID} ?? null);
        $this->assertSame('Visible Lead Two', $emptyData->{Note::DATA_ATTR_PERSON_NAME} ?? null);
    }

    public function testNoteAccessControlEmailMemoizesPersonEntityReadAccessAcrossNotes(): void
    {
        $user = $this->createUserMock('user-1');
        $contact = $this->createEntityMock(Contact::ENTITY_TYPE, 'contact-1');

        $note1 = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'email-1',
                Note::DATA_ATTR_PERSON_TYPE => Contact::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'contact-1',
                Note::DATA_ATTR_PERSON_NAME => 'Jane Doe',
            ],
        );

        $note2 = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_SENT,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'email-2',
                Note::DATA_ATTR_PERSON_TYPE => Contact::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'contact-1',
                Note::DATA_ATTR_PERSON_NAME => 'Jane Doe',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $batchSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $batchSelectBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$contact], Contact::ENTITY_TYPE));
        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->expects($this->once())
            ->method('clone')
            ->willReturn($batchSelectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(Contact::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getRDBRepository')->with(Contact::ENTITY_TYPE)->willReturn($contactRepo);
        $entityManager->expects($this->never())->method('getEntityById');

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        // 1. applyList() batch-prefetches once and shares a per-batch cache (2 notes referencing contact-1 => 1 batch query).
        $control->applyList([$note1, $note2], $user);

        $this->assertSame('Jane Doe', $note1->getData()->{Note::DATA_ATTR_PERSON_NAME} ?? null);
        $this->assertSame('Jane Doe', $note2->getData()->{Note::DATA_ATTR_PERSON_NAME} ?? null);

        // 2. Separate apply() calls on the same NoteAccessControl singleton MUST NOT retain stale verdicts after ACL revocation.
        $allowedNow = true;
        $dynamicAcl = $this->createMock(AclManager::class);
        $dynamicAcl->method('tryCheck')
            ->willReturnCallback(function (User $u, Entity|string $target) use (&$allowedNow): bool {
                if (is_string($target)) {
                    return true;
                }

                return $allowedNow;
            });
        $dynamicAcl->method('checkField')->willReturn(true);

        $dynamicProvider = $this->createMock(UserAclManagerProvider::class);
        $dynamicProvider->method('get')->with($user)->willReturn($dynamicAcl);

        $dynamicSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $dynamicSelectBuilder->expects($this->exactly(2))
            ->method('findOne')
            ->willReturn($contact);
        $dynamicRepo = $this->createMock(RDBRepository::class);
        $dynamicRepo->expects($this->exactly(2))
            ->method('clone')
            ->willReturn($dynamicSelectBuilder);

        $dynamicEm = $this->createMock(EntityManager::class);
        $dynamicEm->method('hasRepository')->with(Contact::ENTITY_TYPE)->willReturn(true);
        $dynamicEm->method('getRDBRepository')->with(Contact::ENTITY_TYPE)->willReturn($dynamicRepo);

        $dynamicControl = new NoteAccessControl($dynamicProvider, $this->createMock(Metadata::class), $dynamicEm);

        $noteBeforeRevoke = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                Note::DATA_ATTR_PERSON_TYPE => Contact::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'contact-1',
                Note::DATA_ATTR_PERSON_NAME => 'Jane Doe',
            ],
        );
        $noteAfterRevoke = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                Note::DATA_ATTR_PERSON_TYPE => Contact::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'contact-1',
                Note::DATA_ATTR_PERSON_NAME => 'Jane Doe',
            ],
        );

        $dynamicControl->apply($noteBeforeRevoke, $user);
        $this->assertSame('Jane Doe', $noteBeforeRevoke->getData()->{Note::DATA_ATTR_PERSON_NAME} ?? null);

        $allowedNow = false;
        $dynamicControl->apply($noteAfterRevoke, $user);
        $this->assertFalse(property_exists($noteAfterRevoke->getData(), Note::DATA_ATTR_PERSON_NAME));
    }

    public function testNoteAccessControlEmailAdminPreservesPersonNameWhenPersonEntityTypeAbsent(): void
    {
        $admin = $this->createUserMock('admin-1', isEffectiveAdmin: true);

        $note = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'email-legacy',
                Note::DATA_ATTR_PERSON_NAME => 'Legacy External Sender',
            ],
        );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->expects($this->never())->method('get');

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $admin);

        $this->assertSame('Legacy External Sender', $note->getData()->{Note::DATA_ATTR_PERSON_NAME} ?? null);
    }

    public function testNoteAccessControlEmailAdminFastPathSkipsAclAndEntityLookup(): void
    {
        $admin = $this->createUserMock('admin-1', isEffectiveAdmin: true);

        $note = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'email-admin',
                Note::DATA_ATTR_PERSON_TYPE => Contact::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'contact-vip',
                Note::DATA_ATTR_PERSON_NAME => 'VIP Contact',
            ],
        );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->expects($this->never())->method('get');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('hasRepository');
        $entityManager->expects($this->never())->method('getEntityById');

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        $control->apply($note, $admin);

        $data = $note->getData();

        $this->assertSame(Contact::ENTITY_TYPE, $data->{Note::DATA_ATTR_PERSON_TYPE} ?? null);
        $this->assertSame('contact-vip', $data->{Note::DATA_ATTR_PERSON_ID} ?? null);
        $this->assertSame('VIP Contact', $data->{Note::DATA_ATTR_PERSON_NAME} ?? null);
    }

    public function testNoteAccessControlApplyListBatchPrefetchesWithDeletedAndPreservesSoftDeletedOwnSender(): void
    {
        $user = $this->createUserMock('user-own');
        $softDeletedOwnContact = $this->createEntityMock(Contact::ENTITY_TYPE, 'contact-soft-own');
        $softDeletedOtherContact = $this->createEntityMock(Contact::ENTITY_TYPE, 'contact-soft-other');
        $softDeletedOwnLead = $this->createEntityMock(Lead::ENTITY_TYPE, 'lead-soft-own');

        $note1 = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'e-1',
                Note::DATA_ATTR_PERSON_TYPE => Contact::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'contact-soft-own',
                Note::DATA_ATTR_PERSON_NAME => 'Own Deleted Contact',
            ],
        );
        $note2 = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_SENT,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'e-2',
                Note::DATA_ATTR_PERSON_TYPE => Contact::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'contact-soft-other',
                Note::DATA_ATTR_PERSON_NAME => 'Other Deleted Contact',
            ],
        );
        $note3 = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'e-3',
                Note::DATA_ATTR_PERSON_TYPE => Contact::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'contact-hard-deleted',
                Note::DATA_ATTR_PERSON_NAME => 'Hard Deleted Contact',
            ],
        );
        $note4 = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'e-4',
                Note::DATA_ATTR_PERSON_TYPE => Lead::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'lead-soft-own',
                Note::DATA_ATTR_PERSON_NAME => 'Own Deleted Lead',
            ],
        );
        $note5 = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'e-5',
                Note::DATA_ATTR_PERSON_TYPE => Contact::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'contact-soft-own',
                Note::DATA_ATTR_PERSON_NAME => 'Own Deleted Contact',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')
            ->willReturnCallback(function (User $u, string|Entity $subject, ?string $action) use (
                $softDeletedOwnContact,
                $softDeletedOwnLead,
            ): bool {
                if (is_string($subject) && $action === Table::ACTION_READ) {
                    return true;
                }

                return $subject === $softDeletedOwnContact || $subject === $softDeletedOwnLead;
            });
        $aclManager->method('checkReadAll')->willReturn(false);
        $aclManager->method('checkField')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        /** @var array<string, list<Select>> $capturedQueries */
        $capturedQueries = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');
        $this->configureWithDeletedRepositories(
            $entityManager,
            [
                Contact::ENTITY_TYPE => [
                    'contact-soft-own' => $softDeletedOwnContact,
                    'contact-soft-other' => $softDeletedOtherContact,
                ],
                Lead::ENTITY_TYPE => [
                    'lead-soft-own' => $softDeletedOwnLead,
                ],
            ],
            $capturedQueries,
        );

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        $control->applyList([$note1, $note2, $note3, $note4, $note5], $user);

        // 1. Exactly ONE batched withDeleted() query for Contact (3 distinct IDs) and ONE for Lead (1 ID).
        $this->assertCount(1, $capturedQueries[Contact::ENTITY_TYPE] ?? []);
        $contactRaw = $capturedQueries[Contact::ENTITY_TYPE][0]->getRaw();
        $this->assertTrue((bool) ($contactRaw['withDeleted'] ?? false), 'Batch prefetch MUST include soft-deleted rows via withDeleted().');
        $this->assertEqualsCanonicalizing(
            ['contact-soft-own', 'contact-soft-other', 'contact-hard-deleted'],
            $contactRaw['whereClause'][Attribute::ID] ?? [],
        );

        $this->assertCount(1, $capturedQueries[Lead::ENTITY_TYPE] ?? []);
        $leadRaw = $capturedQueries[Lead::ENTITY_TYPE][0]->getRaw();
        $this->assertTrue((bool) ($leadRaw['withDeleted'] ?? false));
        $this->assertSame(['lead-soft-own'], $leadRaw['whereClause'][Attribute::ID] ?? []);

        // 2. Own soft-deleted Contact & Lead are PRESERVED (not scrubbed by checkReadAll fallback!).
        $this->assertSame('Own Deleted Contact', $note1->getData()->{Note::DATA_ATTR_PERSON_NAME} ?? null);
        $this->assertSame('Own Deleted Contact', $note5->getData()->{Note::DATA_ATTR_PERSON_NAME} ?? null);
        $this->assertSame('Own Deleted Lead', $note4->getData()->{Note::DATA_ATTR_PERSON_NAME} ?? null);

        // 3. Other user's soft-deleted Contact AND hard-deleted Contact are REDACTED.
        $this->assertFalse(property_exists($note2->getData(), Note::DATA_ATTR_PERSON_NAME));
        $this->assertFalse(property_exists($note2->getData(), Note::DATA_ATTR_PERSON_ID));
        $this->assertFalse(property_exists($note2->getData(), Note::DATA_ATTR_PERSON_TYPE));

        $this->assertFalse(property_exists($note3->getData(), Note::DATA_ATTR_PERSON_NAME));
        $this->assertFalse(property_exists($note3->getData(), Note::DATA_ATTR_PERSON_ID));
        $this->assertFalse(property_exists($note3->getData(), Note::DATA_ATTR_PERSON_TYPE));
    }

    public function testNoteAccessControlSingleApplyUsesWithDeletedForSoftDeletedOwnSender(): void
    {
        $user = $this->createUserMock('user-own');
        $softDeletedOwnContact = $this->createEntityMock(Contact::ENTITY_TYPE, 'contact-soft-1');

        $note = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'e-single',
                Note::DATA_ATTR_PERSON_TYPE => Contact::ENTITY_TYPE,
                Note::DATA_ATTR_PERSON_ID => 'contact-soft-1',
                Note::DATA_ATTR_PERSON_NAME => 'Soft Deleted Sender',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')
            ->willReturnCallback(
                fn (User $u, string|Entity $subject, ?string $action): bool =>
                    $action === Table::ACTION_READ && ($subject === Contact::ENTITY_TYPE || $subject === $softDeletedOwnContact)
            );
        $aclManager->method('checkReadAll')->willReturn(false);
        $aclManager->method('checkField')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        /** @var array<string, list<Select>> $capturedQueries */
        $capturedQueries = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');
        $this->configureWithDeletedRepositories(
            $entityManager,
            [Contact::ENTITY_TYPE => ['contact-soft-1' => $softDeletedOwnContact]],
            $capturedQueries,
        );

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        $control->apply($note, $user);

        $this->assertCount(1, $capturedQueries[Contact::ENTITY_TYPE] ?? []);
        $raw = $capturedQueries[Contact::ENTITY_TYPE][0]->getRaw();
        $this->assertTrue((bool) ($raw['withDeleted'] ?? false));
        $this->assertSame('Soft Deleted Sender', $note->getData()->{Note::DATA_ATTR_PERSON_NAME} ?? null);
    }

    // ---------------------------------------------------------------------
    // Stream\Service tests
    // ---------------------------------------------------------------------

    public function testServiceFollowEntityFiltersActiveUsersExplicitly(): void
    {
        $entity = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $capturedWhere = null;
        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn(null);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())
            ->method('where')
            ->willReturnCallback(function (array $where) use (&$capturedWhere, $selectBuilder) {
                $capturedWhere = $where;

                return $selectBuilder;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);
        $entityManager->expects($this->never())->method('createEntity');

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Account.stream')->willReturn(true);

        $service = $this->createStreamService(
            entityManager: $entityManager,
            metadata: $metadata,
        );

        $result = $service->followEntity($entity, 'inactive-user-1');

        $this->assertFalse($result);
        $this->assertSame(
            [
                Attribute::ID => 'inactive-user-1',
                User::ATTR_IS_ACTIVE => true,
            ],
            $capturedWhere,
            'followEntity must pass User::ATTR_IS_ACTIVE => true (key => value), not bare User::ATTR_IS_ACTIVE.'
        );
    }

    public function testServiceFollowEntityRejectsUserWithoutReadAccessEvenIfStreamAllowed(): void
    {
        $entity = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $activeUser = $this->createUserMock('user-1', isPortal: false, isActive: true);

        $selectBuilder = $this->createMock(RDBSelectBuilder::class);
        $selectBuilder->method('findOne')->willReturn($activeUser);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')
            ->with([
                Attribute::ID => 'user-1',
                User::ATTR_IS_ACTIVE => true,
            ])
            ->willReturn($selectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);
        $entityManager->expects($this->never())->method('createEntity');

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityStream')->with($activeUser, $entity)->willReturn(true);
        $aclManager->method('checkEntityRead')->with($activeUser, $entity)->willReturn(false);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($activeUser)->willReturn($aclManager);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Account.stream')->willReturn(true);

        $service = $this->createStreamService(
            entityManager: $entityManager,
            metadata: $metadata,
            userAclManagerProvider: $provider,
        );

        $this->assertFalse($service->followEntity($entity, 'user-1'));
    }

    public function testServiceFollowEntityMassLoadsFullUserAndUsesUserAclManagerProviderForPortalUsers(): void
    {
        $entity = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');

        $allowedPortalUser = $this->createUserMock('portal-ok', isPortal: true, isActive: true);
        $deniedPortalUser = $this->createUserMock('portal-denied', isPortal: true, isActive: true);
        $orphanedPortalUser = $this->createUserMock('portal-orphan', isPortal: true, isActive: true);

        $usersById = [
            'portal-ok' => $allowedPortalUser,
            'portal-denied' => $deniedPortalUser,
            'portal-orphan' => $orphanedPortalUser,
        ];

        $userRepo = $this->createMock(RDBRepository::class);
        // Must NOT call select() with partial columns; full User entity must be loaded in batch!
        $userRepo->expects($this->never())->method('select');
        $userRepo->expects($this->once())
            ->method('where')
            ->willReturnCallback(function (array $where) use ($usersById) {
                $this->assertTrue($where[User::ATTR_IS_ACTIVE] ?? false);

                $ids = $where[Attribute::ID] ?? null;
                $this->assertIsArray($ids);

                $matched = [];
                foreach ($ids as $id) {
                    if (is_string($id) && isset($usersById[$id])) {
                        $matched[] = $usersById[$id];
                    }
                }

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->expects($this->once())
                    ->method('find')
                    ->willReturn(new EntityCollection($matched, User::ENTITY_TYPE));

                return $builder;
            });

        $internalAclManager = $this->createMock(AclManager::class);
        // Internal AclManager must NEVER be used directly in followEntityMass!
        $internalAclManager->expects($this->never())->method('checkEntityStream');
        $internalAclManager->expects($this->never())->method('checkEntityRead');

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->method('checkEntityStream')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u === $allowedPortalUser);
        $portalAclManager->method('checkEntityRead')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u === $allowedPortalUser);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')
            ->willReturnCallback(function (User $u) use ($orphanedPortalUser, $portalAclManager): AclManager {
                if ($u === $orphanedPortalUser) {
                    throw new NotAvailable('No portal.');
                }

                return $portalAclManager;
            });

        $capturedSubscriptions = null;
        $mapper = $this->createMock(Mapper::class);
        $mapper->expects($this->once())
            ->method('massInsert')
            ->willReturnCallback(function (EntityCollection $collection) use (&$capturedSubscriptions): void {
                $capturedSubscriptions = iterator_to_array($collection);
            });

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->with($this->isInstanceOf(Delete::class));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getMapper')->willReturn($mapper);
        $entityManager->method('getNewEntity')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturnCallback(function (): Entity {
                $sub = $this->createMock(StreamSubscription::class);
                $stored = [];
                $sub->method('set')
                    ->willReturnCallback(function ($k, $v = null) use (&$stored, $sub) {
                        if (is_array($k)) {
                            $stored = array_merge($stored, $k);
                        } else {
                            $stored[$k] = $v;
                        }

                        return $sub;
                    });
                $sub->method('get')
                    ->willReturnCallback(function (string $k) use (&$stored) {
                        return $stored[$k] ?? null;
                    });

                return $sub;
            });

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Case.stream')->willReturn(true);

        $service = $this->createStreamService(
            entityManager: $entityManager,
            metadata: $metadata,
            aclManager: $internalAclManager,
            userAclManagerProvider: $provider,
        );

        $service->followEntityMass($entity, ['portal-ok', 'portal-denied', 'portal-orphan', 'inactive-missing']);

        $this->assertIsArray($capturedSubscriptions);
        $this->assertCount(1, $capturedSubscriptions);
        $this->assertSame('portal-ok', $capturedSubscriptions[0]->get('userId'));
    }

    public function testServiceFollowEntityMassRejectsUserWithoutReadAccessEvenIfStreamAllowed(): void
    {
        $entity = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');

        $userBoth = $this->createUserMock('user-both', isPortal: false, isActive: true);
        $userStreamOnly = $this->createUserMock('user-stream-only', isPortal: false, isActive: true);
        $userReadOnly = $this->createUserMock('user-read-only', isPortal: false, isActive: true);
        $systemUser = $this->createUserMock('other-system', isPortal: false, isActive: true, isSystem: true);

        $userBuilder = $this->createMock(RDBSelectBuilder::class);
        $userBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection(
                [$userBoth, $userStreamOnly, $userReadOnly, $systemUser],
                User::ENTITY_TYPE
            ));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())
            ->method('where')
            ->with([
                Attribute::ID => ['user-both', 'user-stream-only', 'user-read-only', 'other-system'],
                User::ATTR_IS_ACTIVE => true,
            ])
            ->willReturn($userBuilder);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityStream')
            ->willReturnCallback(
                fn (User $u, Entity $e): bool => $u === $userBoth || $u === $userStreamOnly
            );
        $aclManager->method('checkEntityRead')
            ->willReturnCallback(
                fn (User $u, Entity $e): bool => $u === $userBoth || $u === $userReadOnly
            );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')
            ->willReturnCallback(function (User $u) use ($systemUser, $aclManager): AclManager {
                $this->assertNotSame($systemUser, $u);

                return $aclManager;
            });

        $capturedSubscriptions = null;
        $mapper = $this->createMock(Mapper::class);
        $mapper->expects($this->once())
            ->method('massInsert')
            ->willReturnCallback(function (EntityCollection $collection) use (&$capturedSubscriptions): void {
                $capturedSubscriptions = iterator_to_array($collection);
            });

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->with($this->isInstanceOf(Delete::class));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getMapper')->willReturn($mapper);
        $entityManager->method('getNewEntity')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturnCallback(function (): Entity {
                $sub = $this->createMock(StreamSubscription::class);
                $stored = [];
                $sub->method('set')
                    ->willReturnCallback(function ($k, $v = null) use (&$stored, $sub) {
                        if (is_array($k)) {
                            $stored = array_merge($stored, $k);
                        } else {
                            $stored[$k] = $v;
                        }

                        return $sub;
                    });
                $sub->method('get')
                    ->willReturnCallback(function (string $k) use (&$stored) {
                        return $stored[$k] ?? null;
                    });

                return $sub;
            });

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Case.stream')->willReturn(true);

        $service = $this->createStreamService(
            entityManager: $entityManager,
            metadata: $metadata,
            userAclManagerProvider: $provider,
        );

        $service->followEntityMass(
            $entity,
            ['user-both', 'user-stream-only', 'user-read-only', 'other-system', 'user-both', '']
        );

        $this->assertIsArray($capturedSubscriptions);
        $this->assertCount(1, $capturedSubscriptions);
        $this->assertSame('user-both', $capturedSubscriptions[0]->get('userId'));
    }

    public function testServiceUnfollowEntityStillWorksForInactiveUser(): void
    {
        $entity = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->with($this->isInstanceOf(Delete::class));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Account.stream')->willReturn(true);

        $service = $this->createStreamService(
            entityManager: $entityManager,
            metadata: $metadata,
        );

        $this->assertTrue($service->unfollowEntity($entity, 'inactive-user-1'));
    }

    // ---------------------------------------------------------------------
    // FollowerRecordService tests
    // ---------------------------------------------------------------------

    public function testFollowerRecordServiceFindRejectsWhenScopeStreamForbiddenBeforeEntityLoad(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $acl = $this->createMock(Acl::class);
        $acl->method('check')
            ->willReturnCallback(function (string|Entity $subject, ?string $action): bool {
                if ($subject === Account::ENTITY_TYPE && $action === Table::ACTION_READ) {
                    return true;
                }

                if ($subject === Account::ENTITY_TYPE && $action === Table::ACTION_STREAM) {
                    return false;
                }

                return false;
            });

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->never())->method('findEntityFollowers');

        $service = new FollowerRecordService(
            $entityManager,
            $this->createUserMock('user-1'),
            $acl,
            $metadata,
            $streamService,
        );

        $this->expectException(Forbidden::class);

        $service->find(Account::ENTITY_TYPE, 'acc-1', SearchParams::create());
    }

    public function testFollowerRecordServiceFindRejectsWhenEntityStreamForbidden(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')
            ->with(Account::ENTITY_TYPE, 'acc-1')
            ->willReturn($account);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')
            ->willReturnCallback(function (string|Entity $subject, ?string $action) use ($account): bool {
                if ($subject === Account::ENTITY_TYPE) {
                    return true;
                }

                if ($subject === $account && $action === Table::ACTION_READ) {
                    return true;
                }

                if ($subject === $account && $action === Table::ACTION_STREAM) {
                    return false;
                }

                return false;
            });

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->never())->method('findEntityFollowers');

        $service = new FollowerRecordService(
            $entityManager,
            $this->createUserMock('user-1'),
            $acl,
            $metadata,
            $streamService,
        );

        $this->expectException(Forbidden::class);

        $service->find(Account::ENTITY_TYPE, 'acc-1', SearchParams::create());
    }

    public function testFollowerRecordServiceFindRejectsWhenEntityReadForbidden(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')
            ->with(Account::ENTITY_TYPE, 'acc-1')
            ->willReturn($account);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')
            ->willReturnCallback(function (string|Entity $subject, ?string $action) use ($account): bool {
                if ($subject === Account::ENTITY_TYPE) {
                    return true;
                }

                if ($subject === $account && $action === Table::ACTION_READ) {
                    return false;
                }

                return true;
            });

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->never())->method('findEntityFollowers');

        $service = new FollowerRecordService(
            $entityManager,
            $this->createUserMock('user-1'),
            $acl,
            $metadata,
            $streamService,
        );

        $this->expectException(Forbidden::class);

        $service->find(Account::ENTITY_TYPE, 'acc-1', SearchParams::create());
    }

    public function testFollowerRecordServiceFindAllowsWhenReadAndStreamGranted(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $params = SearchParams::create();
        $expected = new RecordCollection(new EntityCollection([], User::ENTITY_TYPE), 0);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')
            ->with(Account::ENTITY_TYPE, 'acc-1')
            ->willReturn($account);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->once())
            ->method('findEntityFollowers')
            ->with($account, $params)
            ->willReturn($expected);

        $service = new FollowerRecordService(
            $entityManager,
            $this->createUserMock('user-1'),
            $acl,
            $metadata,
            $streamService,
        );

        $this->assertSame($expected, $service->find(Account::ENTITY_TYPE, 'acc-1', $params));
    }

    public function testFollowerRecordServiceLinkRejectsWhenScopeStreamForbiddenBeforeEntityLoad(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $acl = $this->createMock(Acl::class);
        $acl->method('check')
            ->willReturnCallback(function (string|Entity $subject, ?string $action): bool {
                if ($subject === Account::ENTITY_TYPE && in_array($action, [Table::ACTION_READ, Table::ACTION_EDIT], true)) {
                    return true;
                }

                if ($subject === Account::ENTITY_TYPE && $action === Table::ACTION_STREAM) {
                    return false;
                }

                return false;
            });

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        $service = new FollowerRecordService(
            $entityManager,
            $this->createUserMock('user-1'),
            $acl,
            $metadata,
            $this->createMock(Service::class),
        );

        $this->expectException(Forbidden::class);

        $service->link(Account::ENTITY_TYPE, 'acc-1', 'user-2');
    }

    public function testFollowerRecordServiceLinkRejectsWhenEntityStreamForbidden(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')
            ->with(Account::ENTITY_TYPE, 'acc-1')
            ->willReturn($account);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')
            ->willReturnCallback(function (string|Entity $subject, ?string $action) use ($account): bool {
                if ($subject === Account::ENTITY_TYPE) {
                    return true;
                }

                if ($subject === $account && in_array($action, [Table::ACTION_READ, Table::ACTION_EDIT], true)) {
                    return true;
                }

                if ($subject === $account && $action === Table::ACTION_STREAM) {
                    return false;
                }

                return false;
            });

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->never())->method('followEntity');

        $service = new FollowerRecordService(
            $entityManager,
            $this->createUserMock('user-1'),
            $acl,
            $metadata,
            $streamService,
        );

        $this->expectException(Forbidden::class);

        $service->link(Account::ENTITY_TYPE, 'acc-1', 'user-2');
    }

    public function testFollowerRecordServiceUnlinkRejectsWhenScopeStreamForbiddenBeforeEntityLoad(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');

        $acl = $this->createMock(Acl::class);
        $acl->method('check')
            ->willReturnCallback(function (string|Entity $subject, ?string $action): bool {
                if ($subject === Account::ENTITY_TYPE && in_array($action, [Table::ACTION_READ, Table::ACTION_EDIT], true)) {
                    return true;
                }

                if ($subject === Account::ENTITY_TYPE && $action === Table::ACTION_STREAM) {
                    return false;
                }

                return false;
            });

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->never())->method('unfollowEntity');

        $service = new FollowerRecordService(
            $entityManager,
            $this->createUserMock('user-1'),
            $acl,
            $metadata,
            $streamService,
        );

        $this->expectException(Forbidden::class);

        $service->unlink(Account::ENTITY_TYPE, 'acc-1', 'user-2');
    }

    public function testFollowerRecordServiceUnlinkRejectsWhenEntityStreamForbidden(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')
            ->with(Account::ENTITY_TYPE, 'acc-1')
            ->willReturn($account);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')
            ->willReturnCallback(function (string|Entity $subject, ?string $action) use ($account): bool {
                if ($subject === Account::ENTITY_TYPE) {
                    return true;
                }

                if ($subject === $account && in_array($action, [Table::ACTION_READ, Table::ACTION_EDIT], true)) {
                    return true;
                }

                if ($subject === $account && $action === Table::ACTION_STREAM) {
                    return false;
                }

                return false;
            });

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->never())->method('unfollowEntity');

        $service = new FollowerRecordService(
            $entityManager,
            $this->createUserMock('user-1'),
            $acl,
            $metadata,
            $streamService,
        );

        $this->expectException(Forbidden::class);

        $service->unlink(Account::ENTITY_TYPE, 'acc-1', 'user-2');
    }

    public function testFollowerRecordServiceUnlinkAllowsWhenEditStreamAndPermissionsGranted(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $targetUser = $this->createUserMock('user-2', isPortal: false, isActive: true);

        $userSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $userSelectBuilder->method('find')
            ->willReturn(new EntityCollection([$targetUser], User::ENTITY_TYPE));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')
            ->with([Attribute::ID => ['user-2']])
            ->willReturn($userSelectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')
            ->with(Account::ENTITY_TYPE, 'acc-1')
            ->willReturn($account);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('checkUserPermission')
            ->with($targetUser, Permission::FOLLOWER_MANAGEMENT)
            ->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->once())
            ->method('unfollowEntity')
            ->with($account, 'user-2')
            ->willReturn(true);

        $service = new FollowerRecordService(
            $entityManager,
            $this->createUserMock('user-1'),
            $acl,
            $metadata,
            $streamService,
        );

        $service->unlink(Account::ENTITY_TYPE, 'acc-1', 'user-2');
    }

    public function testFollowerRecordServiceLinkAndUnlinkRejectWhenReadForbiddenEvenIfEditAndStreamAllowed(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->never())->method('followEntity');
        $streamService->expects($this->never())->method('unfollowEntity');

        // 1. Scope READ=false, EDIT=true, STREAM=true -> Forbidden before getEntityById.
        $emNoLookup = $this->createMock(EntityManager::class);
        $emNoLookup->expects($this->never())->method('getEntityById');

        $aclScopeNoRead = $this->createMock(Acl::class);
        $aclScopeNoRead->method('check')
            ->willReturnCallback(fn (string|Entity $subject, ?string $action): bool => $action !== Table::ACTION_READ);

        $serviceScopeNoRead = new FollowerRecordService(
            $emNoLookup,
            $this->createUserMock('user-1'),
            $aclScopeNoRead,
            $metadata,
            $streamService,
        );

        foreach (['link', 'unlink'] as $method) {
            try {
                $serviceScopeNoRead->$method(Account::ENTITY_TYPE, 'acc-1', 'user-2');
                $this->fail("Expected Forbidden when scope READ denied in $method().");
            } catch (Forbidden) {
                // Expected.
            }
        }

        // 2. Scope all true, entity READ=false, EDIT=true, STREAM=true -> Forbidden.
        $emWithAccount = $this->createMock(EntityManager::class);
        $emWithAccount->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);

        $aclEntityNoRead = $this->createMock(Acl::class);
        $aclEntityNoRead->method('check')
            ->willReturnCallback(
                fn (string|Entity $subject, ?string $action): bool =>
                    !($subject === $account && $action === Table::ACTION_READ)
            );

        $serviceEntityNoRead = new FollowerRecordService(
            $emWithAccount,
            $this->createUserMock('user-1'),
            $aclEntityNoRead,
            $metadata,
            $streamService,
        );

        foreach (['link', 'unlink'] as $method) {
            try {
                $serviceEntityNoRead->$method(Account::ENTITY_TYPE, 'acc-1', 'user-2');
                $this->fail("Expected Forbidden when entity READ denied in $method().");
            } catch (Forbidden) {
                // Expected.
            }
        }

        $this->addToAssertionCount(4);
    }

    public function testFollowerRecordServiceConvertsNotImplementedToForbiddenAcrossFindLinkAndUnlink(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->never())->method('findEntityFollowers');
        $streamService->expects($this->never())->method('followEntity');
        $streamService->expects($this->never())->method('unfollowEntity');

        // 1. Scope check throws NotImplemented -> Forbidden before getEntityById.
        $emScope = $this->createMock(EntityManager::class);
        $emScope->expects($this->never())->method('getEntityById');

        $aclScopeThrows = $this->createMock(Acl::class);
        $aclScopeThrows->method('check')->willThrowException(new NotImplemented('Unsupported scope.'));

        $serviceScope = new FollowerRecordService(
            $emScope,
            $this->createUserMock('user-1'),
            $aclScopeThrows,
            $metadata,
            $streamService,
        );

        foreach ([
            fn () => $serviceScope->find(Account::ENTITY_TYPE, 'acc-1', SearchParams::create()),
            fn () => $serviceScope->link(Account::ENTITY_TYPE, 'acc-1', 'user-2'),
            fn () => $serviceScope->unlink(Account::ENTITY_TYPE, 'acc-1', 'user-2'),
        ] as $idx => $call) {
            try {
                $call();
                $this->fail("Expected Forbidden on scope NotImplemented case #$idx.");
            } catch (Forbidden) {
                // Expected.
            }
        }

        // 2. Entity check throws NotImplemented -> Forbidden.
        $emEntity = $this->createMock(EntityManager::class);
        $emEntity->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);

        $aclEntityThrows = $this->createMock(Acl::class);
        $aclEntityThrows->method('check')
            ->willReturnCallback(function (string|Entity $subject): bool {
                if ($subject instanceof Entity) {
                    throw new NotImplemented('Unsupported entity check.');
                }

                return true;
            });

        $serviceEntity = new FollowerRecordService(
            $emEntity,
            $this->createUserMock('user-1'),
            $aclEntityThrows,
            $metadata,
            $streamService,
        );

        foreach ([
            fn () => $serviceEntity->find(Account::ENTITY_TYPE, 'acc-1', SearchParams::create()),
            fn () => $serviceEntity->link(Account::ENTITY_TYPE, 'acc-1', 'user-2'),
            fn () => $serviceEntity->unlink(Account::ENTITY_TYPE, 'acc-1', 'user-2'),
        ] as $idx => $call) {
            try {
                $call();
                $this->fail("Expected Forbidden on entity NotImplemented case #$idx.");
            } catch (Forbidden) {
                // Expected.
            }
        }

        $this->addToAssertionCount(6);
    }

    public function testFollowerRecordServiceLinkMultipleAndUnlinkMultipleLoadAndAuthorizeEntityOncePerBatch(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $user2 = $this->createUserMock('user-2', isPortal: false, isActive: true);
        $user3 = $this->createUserMock('user-3', isPortal: false, isActive: true);

        $userSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $userSelectBuilder->expects($this->exactly(2))
            ->method('find')
            ->willReturn(new EntityCollection([$user2, $user3], User::ENTITY_TYPE));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->never())->method('getById');
        $userRepo->expects($this->exactly(2))
            ->method('where')
            ->with([Attribute::ID => ['user-2', 'user-3']])
            ->willReturn($userSelectBuilder);

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $entityManager = $this->createMock(EntityManager::class);
        // Must load Account/acc-1 ONCE for linkMultiple and ONCE for unlinkMultiple (total 2, not 6!).
        $entityManager->expects($this->exactly(2))
            ->method('getEntityById')
            ->with(Account::ENTITY_TYPE, 'acc-1')
            ->willReturn($account);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);
        $entityManager->method('getTransactionManager')
            ->willReturn($transactionManager);

        $entityAclChecks = 0;
        $acl = $this->createMock(Acl::class);
        $acl->method('check')
            ->willReturnCallback(function (string|Entity $subject) use ($account, &$entityAclChecks): bool {
                if ($subject === $account) {
                    $entityAclChecks++;
                }

                return true;
            });
        $acl->method('checkUserPermission')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        $followed = [];
        $unfollowed = [];
        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->exactly(2))
            ->method('followEntity')
            ->willReturnCallback(function (Entity $e, string $userId) use ($account, &$followed): bool {
                $this->assertSame($account, $e);
                $followed[] = $userId;

                return true;
            });
        $streamService->expects($this->exactly(2))
            ->method('unfollowEntity')
            ->willReturnCallback(function (Entity $e, string $userId) use ($account, &$unfollowed): bool {
                $this->assertSame($account, $e);
                $unfollowed[] = $userId;

                return true;
            });

        $service = new FollowerRecordService(
            $entityManager,
            $this->createUserMock('user-1'),
            $acl,
            $metadata,
            $streamService,
        );

        $service->linkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-2', 'user-3', 'user-2']);
        $service->unlinkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-2', 'user-3', 'user-2']);

        $this->assertSame(['user-2', 'user-3'], $followed);
        $this->assertSame(['user-2', 'user-3'], $unfollowed);
        // 3 entity ACL checks (READ, EDIT, STREAM) x 2 batch calls = 6 (NOT 3 x 6 = 18!).
        $this->assertSame(6, $entityAclChecks);
    }

    public function testFollowerRecordServiceBatchLoadsUsersOnceAndMakesZeroMutationsWhenLastUserFailsAclOrNotFound(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $user1 = $this->createUserMock('user-ok-1', isPortal: false, isActive: true);
        $user2 = $this->createUserMock('user-ok-2', isPortal: false, isActive: true);
        $userDenied = $this->createUserMock('user-denied', isPortal: false, isActive: true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        // Case 1: Last user fails ACL (followerManagement) -> 1 batched User query, 0 followEntity/unfollowEntity calls!
        $userSelect1 = $this->createMock(RDBSelectBuilder::class);
        $userSelect1->expects($this->exactly(2))
            ->method('find')
            ->willReturn(new EntityCollection([$user1, $user2, $userDenied], User::ENTITY_TYPE));

        $userRepo1 = $this->createMock(RDBRepository::class);
        $userRepo1->expects($this->never())->method('getById');
        $userRepo1->expects($this->exactly(2))
            ->method('where')
            ->with([Attribute::ID => ['user-ok-1', 'user-ok-2', 'user-denied']])
            ->willReturn($userSelect1);

        $em1 = $this->createMock(EntityManager::class);
        $em1->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);
        $em1->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo1);

        $acl1 = $this->createMock(Acl::class);
        $acl1->method('check')->willReturn(true);
        $acl1->method('checkUserPermission')
            ->willReturnCallback(fn (User $u): bool => $u !== $userDenied);

        $streamService1 = $this->createMock(Service::class);
        $streamService1->expects($this->never())->method('followEntity');
        $streamService1->expects($this->never())->method('unfollowEntity');

        $service1 = new FollowerRecordService(
            $em1,
            $this->createUserMock('caller-1'),
            $acl1,
            $metadata,
            $streamService1,
        );

        try {
            $service1->linkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-ok-1', 'user-ok-2', 'user-ok-1', 'user-denied']);
            $this->fail('Expected Forbidden when last user fails followerManagement ACL.');
        } catch (Forbidden) {
            // Expected.
        }

        try {
            $service1->unlinkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-ok-1', 'user-ok-2', 'user-denied']);
            $this->fail('Expected Forbidden when last user fails followerManagement ACL in unlinkMultiple.');
        } catch (Forbidden) {
            // Expected.
        }

        // Case 2: Last user is missing (404) -> 1 batched User query, NotFound("User user-missing not found."), 0 mutations!
        $userSelect2 = $this->createMock(RDBSelectBuilder::class);
        $userSelect2->expects($this->exactly(2))
            ->method('find')
            ->willReturn(new EntityCollection([$user1, $user2], User::ENTITY_TYPE));

        $userRepo2 = $this->createMock(RDBRepository::class);
        $userRepo2->expects($this->never())->method('getById');
        $userRepo2->expects($this->exactly(2))
            ->method('where')
            ->with([Attribute::ID => ['user-ok-1', 'user-ok-2', 'user-missing']])
            ->willReturn($userSelect2);

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);
        $em2->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo2);

        $acl2 = $this->createMock(Acl::class);
        $acl2->method('check')->willReturn(true);
        $acl2->method('checkUserPermission')->willReturn(true);

        $streamService2 = $this->createMock(Service::class);
        $streamService2->expects($this->never())->method('followEntity');
        $streamService2->expects($this->never())->method('unfollowEntity');

        $service2 = new FollowerRecordService(
            $em2,
            $this->createUserMock('caller-1'),
            $acl2,
            $metadata,
            $streamService2,
        );

        try {
            $service2->linkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-ok-1', 'user-ok-2', 'user-missing']);
            $this->fail('Expected NotFound when last user is missing.');
        } catch (NotFound $e) {
            $this->assertSame('User user-missing not found.', $e->getMessage());
        }

        try {
            $service2->unlinkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-ok-1', 'user-ok-2', 'user-missing']);
            $this->fail('Expected NotFound when last user is missing in unlinkMultiple.');
        } catch (NotFound $e) {
            $this->assertSame('User user-missing not found.', $e->getMessage());
        }

        // Case 3: Empty userIdList returns early without querying User repo or mutating.
        $userRepo3 = $this->createMock(RDBRepository::class);
        $userRepo3->expects($this->never())->method('where');
        $userRepo3->expects($this->never())->method('getById');

        $em3 = $this->createMock(EntityManager::class);
        $em3->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);
        $em3->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo3);

        $service3 = new FollowerRecordService(
            $em3,
            $this->createUserMock('caller-1'),
            $acl2,
            $metadata,
            $streamService2,
        );

        $service3->linkMultiple(Account::ENTITY_TYPE, 'acc-1', []);
        $service3->unlinkMultiple(Account::ENTITY_TYPE, 'acc-1', []);

        $this->addToAssertionCount(2);
    }

    public function testFollowerRecordServiceLinkMultipleRunsInTransactionRollingBackOnMidBatchFailureAndFastFailsInactiveOrSystemUsers(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $userOk = $this->createUserMock('user-ok', isPortal: false, isActive: true);
        $userNoStream = $this->createUserMock('user-no-stream', isPortal: false, isActive: true);
        $userInactive = $this->createUserMock('user-inactive', isPortal: false, isActive: false);
        $userSystem = $this->createUserMock('user-system', isPortal: false, isActive: true, isSystem: true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('checkUserPermission')->willReturn(true);

        // Case 1: Mid-batch followEntity() === false must execute inside TransactionManager::run() and propagate Forbidden so transaction rolls back.
        $txRollbacks = 0;
        $committedFollowers = [];
        $pendingFollowers = [];

        $txManager1 = $this->createMock(TransactionManager::class);
        $txManager1->expects($this->once())
            ->method('run')
            ->willReturnCallback(function (Closure $fn) use (&$txRollbacks, &$committedFollowers, &$pendingFollowers): mixed {
                $pendingFollowers = [];

                try {
                    $res = $fn();
                    $committedFollowers = $pendingFollowers;

                    return $res;
                } catch (\Throwable $e) {
                    $txRollbacks++;
                    $pendingFollowers = [];

                    throw $e;
                }
            });

        $userSelect1 = $this->createMock(RDBSelectBuilder::class);
        $userSelect1->method('find')->willReturn(new EntityCollection([$userOk, $userNoStream], User::ENTITY_TYPE));
        $userRepo1 = $this->createMock(RDBRepository::class);
        $userRepo1->method('where')->with([Attribute::ID => ['user-ok', 'user-no-stream']])->willReturn($userSelect1);

        $em1 = $this->createMock(EntityManager::class);
        $em1->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);
        $em1->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo1);
        $em1->method('getTransactionManager')->willReturn($txManager1);

        $streamService1 = $this->createMock(Service::class);
        $streamService1->expects($this->exactly(2))
            ->method('followEntity')
            ->willReturnCallback(function (Entity $e, string $uid) use (&$pendingFollowers): bool {
                if ($uid === 'user-no-stream') {
                    return false;
                }

                $pendingFollowers[] = $uid;

                return true;
            });

        $service1 = new FollowerRecordService($em1, $this->createUserMock('admin-1'), $acl, $metadata, $streamService1);

        try {
            $service1->linkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-ok', 'user-no-stream']);
            $this->fail('Expected Forbidden when second user fails followEntity.');
        } catch (Forbidden) {
            // Expected.
        }

        $this->assertSame(1, $txRollbacks, 'Transaction must roll back on mid-batch Forbidden.');
        $this->assertSame([], $committedFollowers, 'No followers must be committed after mid-batch rollback.');

        // Case 2: Inactive and system users fast-fail BEFORE TransactionManager::run() / followEntity(),
        // while unlinkMultiple() still permits unlinking inactive followers.
        $userSelect2 = $this->createMock(RDBSelectBuilder::class);
        $userSelect2->method('find')
            ->willReturnOnConsecutiveCalls(
                new EntityCollection([$userOk, $userInactive], User::ENTITY_TYPE),
                new EntityCollection([$userOk, $userSystem], User::ENTITY_TYPE),
                new EntityCollection([$userInactive], User::ENTITY_TYPE),
            );
        $userRepo2 = $this->createMock(RDBRepository::class);
        $userRepo2->method('where')->willReturn($userSelect2);

        $txManager2 = $this->createMock(TransactionManager::class);
        $txManager2->expects($this->never())->method('run');

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);
        $em2->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo2);
        $em2->method('getTransactionManager')->willReturn($txManager2);

        $streamService2 = $this->createMock(Service::class);
        $streamService2->expects($this->never())->method('followEntity');
        $streamService2->expects($this->once())->method('unfollowEntity')->with($account, 'user-inactive');

        $service2 = new FollowerRecordService($em2, $this->createUserMock('admin-1'), $acl, $metadata, $streamService2);

        try {
            $service2->linkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-ok', 'user-inactive']);
            $this->fail('Expected Forbidden for inactive user in linkMultiple.');
        } catch (Forbidden) {
            // Expected.
        }

        try {
            $service2->linkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-ok', 'user-system']);
            $this->fail('Expected Forbidden for system user in linkMultiple.');
        } catch (Forbidden) {
            // Expected.
        }

        $service2->unlinkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-inactive']);
    }

    public function testFollowerRecordServiceChunksUserLookupBy200Ids(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $allIds = [];
        $allUsers = [];
        for ($i = 1; $i <= 205; $i++) {
            $uid = sprintf('u-%03d', $i);
            $allIds[] = $uid;
            $allUsers[$uid] = $this->createUserMock($uid, isPortal: false, isActive: true);
        }

        $chunkSizes = [];
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->exactly(2))
            ->method('where')
            ->willReturnCallback(function (array $where) use (&$chunkSizes, $allUsers): RDBSelectBuilder {
                /** @var string[] $ids */
                $ids = $where[Attribute::ID];
                $chunkSizes[] = count($ids);
                $chunkUsers = array_map(static fn (string $id): User => $allUsers[$id], $ids);
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('find')->willReturn(new EntityCollection($chunkUsers, User::ENTITY_TYPE));

                return $builder;
            });

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('checkUserPermission')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with(['scopes', Account::ENTITY_TYPE, 'stream'])->willReturn(true);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->exactly(205))->method('unfollowEntity');

        $service = new FollowerRecordService($em, $this->createUserMock('caller-1'), $acl, $metadata, $streamService);
        $service->unlinkMultiple(Account::ENTITY_TYPE, 'acc-1', $allIds);

        $this->assertSame([200, 5], $chunkSizes);
    }

    // ---------------------------------------------------------------------
    // ControlFollowers job tests
    // ---------------------------------------------------------------------

    public function testControlFollowersUnfollowsInactiveDeletedAndUnauthorizedPortalAndInternalUsers(): void
    {
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');

        $inactiveInternal = $this->createUserMock('inactive-1', isPortal: false, isActive: false);
        $portalAllowed = $this->createUserMock('portal-ok', isPortal: true, isActive: true);
        $portalDenied = $this->createUserMock('portal-denied', isPortal: true, isActive: true);
        $portalOrphan = $this->createUserMock('portal-orphan', isPortal: true, isActive: true);
        $internalAllowed = $this->createUserMock('internal-ok', isPortal: false, isActive: true);
        $internalNoStream = $this->createUserMock('internal-no-stream', isPortal: false, isActive: true);
        $internalNoRead = $this->createUserMock('internal-no-read', isPortal: false, isActive: true);

        $usersById = [
            'inactive-1' => $inactiveInternal,
            'deleted-1' => null,
            'portal-ok' => $portalAllowed,
            'portal-denied' => $portalDenied,
            'portal-orphan' => $portalOrphan,
            'internal-ok' => $internalAllowed,
            'internal-no-stream' => $internalNoStream,
            'internal-no-read' => $internalNoRead,
        ];

        $subscriptions = [];
        $index = 1;
        $subIdByUserId = [];
        foreach (array_keys($usersById) as $uid) {
            $subId = sprintf('sub-%04d', $index++);
            $subIdByUserId[$uid] = $subId;
            $subscriptions[] = $this->createStreamSubscriptionMock($subId, $uid);
        }
        // Include a corrupt subscription row with empty userId; batch DELETE must clean it too!
        $subscriptions[] = $this->createStreamSubscriptionMock('sub-corrupt-empty', '');

        $subSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $subSelectBuilder->expects($this->once())
            ->method('where')
            ->with([
                'entityType' => CaseObj::ENTITY_TYPE,
                'entityId' => 'case-1',
            ])
            ->willReturnSelf();
        $subSelectBuilder->expects($this->never())->method('order');
        $subSelectBuilder->expects($this->never())->method('limit');
        $subSelectBuilder->expects($this->never())->method('sth');
        $subSelectBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection($subscriptions, StreamSubscription::ENTITY_TYPE));

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->expects($this->once())
            ->method('select')
            ->with([Attribute::ID, 'userId'])
            ->willReturn($subSelectBuilder);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->never())->method('getById');
        $userRepo->expects($this->once())
            ->method('where')
            ->with([
                Attribute::ID => array_keys($usersById),
            ])
            ->willReturnCallback(function () use ($usersById): RDBSelectBuilder {
                $existingUsers = array_values(array_filter(
                    $usersById,
                    static fn (?User $u): bool => $u !== null
                ));

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->expects($this->once())
                    ->method('find')
                    ->willReturn(new EntityCollection($existingUsers, User::ENTITY_TYPE));

                return $builder;
            });

        $portalActive = $this->createPortalMock('portal-1', isActive: true);
        $portalSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $portalSelectBuilder->method('find')
            ->willReturn(new EntityCollection([$portalActive], Portal::ENTITY_TYPE));
        $portalRepo = $this->createMock(RDBRepository::class);
        $portalRepo->method('where')
            ->with([Attribute::ID => ['portal-1'], 'isActive' => true])
            ->willReturn($portalSelectBuilder);

        $deletedSubscriptionIds = [];
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')
            ->willReturnCallback(function (Query $query) use (&$deletedSubscriptionIds): \PDOStatement {
                if ($query instanceof Delete) {
                    $ids = $query->getRaw()['whereClause'][Attribute::ID] ?? [];
                    $this->assertIsArray($ids);
                    foreach ($ids as $id) {
                        $deletedSubscriptionIds[] = $id;
                    }

                    return $this->createMock(\PDOStatement::class);
                }

                $stmt = $this->createMock(\PDOStatement::class);
                $stmt->method('fetchAll')->willReturn([
                    ['userId' => 'portal-ok', 'portalId' => 'portal-1'],
                    ['userId' => 'portal-denied', 'portalId' => 'portal-1'],
                ]);

                return $stmt;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')
            ->with(CaseObj::ENTITY_TYPE, 'case-1')
            ->willReturn($case);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [StreamSubscription::class, $subRepo],
                [User::class, $userRepo],
                [Portal::class, $portalRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $internalAclManager = $this->createMock(AclManager::class);
        $internalAclManager->method('checkEntityStream')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u !== $internalNoStream);
        $internalAclManager->method('checkEntityRead')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u !== $internalNoRead);

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->method('checkEntityStream')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u === $portalAllowed);
        $portalAclManager->method('checkEntityRead')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u === $portalAllowed);

        $portalAclContainer = $this->createMock(PortalAclManagerContainer::class);
        $portalAclContainer->method('get')->with($portalActive)->willReturn($portalAclManager);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')
            ->willReturnCallback(function (User $u) use ($internalAclManager): AclManager {
                return $internalAclManager;
            });

        $streamService = $this->createMock(Service::class);
        $streamService->method('checkIsEnabled')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $streamService->expects($this->never())->method('getEntityFollowerIdList');
        $streamService->expects($this->never())->method('unfollowEntity');

        $job = new ControlFollowers(
            $streamService,
            $provider,
            $portalAclContainer,
            $entityManager,
        );

        $job->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => 'case-1',
        ]));

        sort($deletedSubscriptionIds);
        $expectedSubIds = [
            $subIdByUserId['deleted-1'],
            $subIdByUserId['inactive-1'],
            $subIdByUserId['internal-no-read'],
            $subIdByUserId['internal-no-stream'],
            $subIdByUserId['portal-denied'],
            $subIdByUserId['portal-orphan'],
            'sub-corrupt-empty',
        ];
        sort($expectedSubIds);

        $this->assertSame($expectedSubIds, $deletedSubscriptionIds);
    }

    public function testControlFollowersUnfollowsSystemUser(): void
    {
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');

        $systemUser = $this->createUserMock('system-user', isPortal: false, isActive: true, isSystem: true);
        $internalAllowed = $this->createUserMock('internal-ok', isPortal: false, isActive: true);

        $subscriptions = [
            $this->createStreamSubscriptionMock('sub-0001', 'system-user'),
            $this->createStreamSubscriptionMock('sub-0002', 'internal-ok'),
        ];

        $subSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $subSelectBuilder->method('where')->willReturnSelf();
        $subSelectBuilder->method('find')
            ->willReturn(new EntityCollection($subscriptions, StreamSubscription::ENTITY_TYPE));

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->method('select')->with([Attribute::ID, 'userId'])->willReturn($subSelectBuilder);

        $userBuilder = $this->createMock(RDBSelectBuilder::class);
        $userBuilder->method('find')
            ->willReturn(new EntityCollection([$systemUser, $internalAllowed], User::ENTITY_TYPE));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')
            ->with([Attribute::ID => ['system-user', 'internal-ok']])
            ->willReturn($userBuilder);

        $deletedIds = [];
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Delete $delete) use (&$deletedIds): \PDOStatement {
                $ids = $delete->getRaw()['whereClause'][Attribute::ID] ?? [];
                $this->assertIsArray($ids);
                $deletedIds = $ids;

                return $this->createMock(\PDOStatement::class);
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [StreamSubscription::class, $subRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityStream')->with($internalAllowed, $case)->willReturn(true);
        $aclManager->method('checkEntityRead')->with($internalAllowed, $case)->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->expects($this->once())
            ->method('get')
            ->with($internalAllowed)
            ->willReturn($aclManager);

        $streamService = $this->createMock(Service::class);
        $streamService->method('checkIsEnabled')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $streamService->expects($this->never())->method('unfollowEntity');

        $job = new ControlFollowers(
            $streamService,
            $provider,
            $this->createMock(PortalAclManagerContainer::class),
            $entityManager,
        );

        $job->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => 'case-1',
        ]));

        $this->assertSame(['sub-0001'], $deletedIds);
    }

    public function testControlFollowersPaginatesAcrossChunksUsingIdCursor(): void
    {
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');

        $okUser = $this->createUserMock('ok-user', isPortal: false, isActive: true);
        $revokedUser = $this->createUserMock('revoked-user', isPortal: false, isActive: true);

        $allSubscriptions = [];
        for ($i = 1; $i <= ControlFollowers::CHUNK_SIZE; $i++) {
            $allSubscriptions[] = $this->createStreamSubscriptionMock(sprintf('sub-%04d', $i), 'ok-user');
        }
        $allSubscriptions[] = $this->createStreamSubscriptionMock(sprintf('sub-%04d', ControlFollowers::CHUNK_SIZE + 1), 'revoked-user');

        $subSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $subSelectBuilder->expects($this->once())
            ->method('where')
            ->with([
                'entityType' => CaseObj::ENTITY_TYPE,
                'entityId' => 'case-1',
            ])
            ->willReturnSelf();
        $subSelectBuilder->expects($this->never())->method('order');
        $subSelectBuilder->expects($this->never())->method('limit');
        $subSelectBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection($allSubscriptions, StreamSubscription::ENTITY_TYPE));

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->expects($this->once())
            ->method('select')
            ->with([Attribute::ID, 'userId'])
            ->willReturn($subSelectBuilder);

        $usersById = [
            'ok-user' => $okUser,
            'revoked-user' => $revokedUser,
        ];

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->exactly(2))
            ->method('where')
            ->willReturnCallback(function (array $where) use ($usersById): RDBSelectBuilder {
                $ids = $where[Attribute::ID] ?? [];
                $this->assertIsArray($ids);

                $matched = [];
                foreach ($ids as $id) {
                    if (is_string($id) && isset($usersById[$id])) {
                        $matched[] = $usersById[$id];
                    }
                }

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('find')->willReturn(new EntityCollection($matched, User::ENTITY_TYPE));

                return $builder;
            });

        $deletedChunk2Ids = [];
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Delete $delete) use (&$deletedChunk2Ids): \PDOStatement {
                $ids = $delete->getRaw()['whereClause'][Attribute::ID] ?? [];
                $this->assertIsArray($ids);
                $deletedChunk2Ids = $ids;

                return $this->createMock(\PDOStatement::class);
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [StreamSubscription::class, $subRepo],
                [User::class, $userRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityStream')->willReturnCallback(fn (User $u): bool => $u === $okUser);
        $aclManager->method('checkEntityRead')->willReturnCallback(fn (User $u): bool => $u === $okUser);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->willReturn($aclManager);

        $streamService = $this->createMock(Service::class);
        $streamService->method('checkIsEnabled')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $streamService->expects($this->never())->method('unfollowEntity');

        $job = new ControlFollowers(
            $streamService,
            $provider,
            $this->createMock(PortalAclManagerContainer::class),
            $entityManager,
        );

        $job->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => 'case-1',
        ]));

        $this->assertSame([sprintf('sub-%04d', ControlFollowers::CHUNK_SIZE + 1)], $deletedChunk2Ids);
    }

    public function testControlFollowersRetainsMultiPortalUserWhenSecondActivePortalAllowsAndSkipsInactivePortal(): void
    {
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');

        $portalMultiOk = $this->createUserMock('portal-multi-ok', isPortal: true, isActive: true);
        $portalOnlyInactiveAllows = $this->createUserMock('portal-inactive-only', isPortal: true, isActive: true);
        $portalZeroActive = $this->createUserMock('portal-zero-active', isPortal: true, isActive: true);

        $portalA = $this->createPortalMock('portal-a', isActive: true);
        $portalB = $this->createPortalMock('portal-b', isActive: true);

        $subscriptions = [
            $this->createStreamSubscriptionMock('sub-1', 'portal-multi-ok'),
            $this->createStreamSubscriptionMock('sub-2', 'portal-inactive-only'),
            $this->createStreamSubscriptionMock('sub-3', 'portal-zero-active'),
        ];

        $subSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $subSelectBuilder->expects($this->once())
            ->method('where')
            ->with([
                'entityType' => CaseObj::ENTITY_TYPE,
                'entityId' => 'case-1',
            ])
            ->willReturnSelf();
        $subSelectBuilder->expects($this->never())->method('order');
        $subSelectBuilder->expects($this->never())->method('limit');
        $subSelectBuilder->expects($this->never())->method('sth');
        $subSelectBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection($subscriptions, StreamSubscription::ENTITY_TYPE));

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->expects($this->once())
            ->method('select')
            ->with([Attribute::ID, 'userId'])
            ->willReturn($subSelectBuilder);

        $userBuilder = $this->createMock(RDBSelectBuilder::class);
        $userBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection(
                [$portalMultiOk, $portalOnlyInactiveAllows, $portalZeroActive],
                User::ENTITY_TYPE
            ));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => ['portal-multi-ok', 'portal-inactive-only', 'portal-zero-active']])
            ->willReturn($userBuilder);

        $portalBuilder = $this->createMock(RDBSelectBuilder::class);
        $portalBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$portalA, $portalB], Portal::ENTITY_TYPE));

        $portalRepo = $this->createMock(RDBRepository::class);
        $portalRepo->expects($this->once())
            ->method('where')
            ->with([
                Attribute::ID => ['portal-a', 'portal-b'],
                'isActive' => true,
            ])
            ->willReturn($portalBuilder);

        // Portal link batch query returns ONLY active portal links (Portal C is inactive -> excluded by SQL isActive=true!).
        // portal-multi-ok -> portal-a (denies), portal-b (allows).
        // portal-inactive-only -> portal-a (denies; its allowing portal-c is inactive so omitted).
        // portal-zero-active -> no active portals.
        $linkSth = $this->createMock(PDOStatement::class);
        $linkSth->expects($this->once())
            ->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn([
                ['userId' => 'portal-multi-ok', 'portalId' => 'portal-a'],
                ['userId' => 'portal-multi-ok', 'portalId' => 'portal-b'],
                ['userId' => 'portal-inactive-only', 'portalId' => 'portal-a'],
            ]);

        $deletedIds = [];
        $selectQueriesExecuted = 0;
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')
            ->willReturnCallback(function (object $query) use ($linkSth, &$deletedIds, &$selectQueriesExecuted): PDOStatement {
                if ($query instanceof Select) {
                    $selectQueriesExecuted++;
                    $raw = $query->getRaw();
                    $this->assertSame(Portal::ENTITY_TYPE, $raw['from'] ?? null);
                    $this->assertTrue((bool) ($raw['whereClause']['isActive'] ?? false));

                    return $linkSth;
                }

                $this->assertInstanceOf(Delete::class, $query);
                $ids = $query->getRaw()['whereClause'][Attribute::ID] ?? [];
                $this->assertIsArray($ids);
                $deletedIds = array_merge($deletedIds, $ids);

                return $this->createMock(PDOStatement::class);
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [StreamSubscription::class, $subRepo],
                [User::class, $userRepo],
                [Portal::class, $portalRepo],
            ]);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        // UserAclManagerProvider must NEVER be called for portal users!
        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->expects($this->never())->method('get');

        $aclPortalA = $this->createMock(PortalAclManager::class);
        // Simulate NotImplemented on Portal A for portal-multi-ok to verify per-portal catch continues to Portal B!
        $aclPortalA->method('checkEntityStream')
            ->willReturnCallback(function (User $u) use ($portalMultiOk): bool {
                if ($u === $portalMultiOk) {
                    throw new NotImplemented('Portal A unsupported.');
                }

                return false;
            });
        $aclPortalA->method('checkEntityRead')->willReturn(false);

        $aclPortalB = $this->createMock(PortalAclManager::class);
        $aclPortalB->method('checkEntityStream')->with($portalMultiOk, $case)->willReturn(true);
        $aclPortalB->method('checkEntityRead')->with($portalMultiOk, $case)->willReturn(true);

        $portalAclManagerContainer = $this->createMock(PortalAclManagerContainer::class);
        $portalAclManagerContainer->method('get')
            ->willReturnMap([
                [$portalA, $aclPortalA],
                [$portalB, $aclPortalB],
            ]);

        $streamService = $this->createMock(Service::class);
        $streamService->method('checkIsEnabled')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $streamService->expects($this->never())->method('unfollowEntity');

        $job = new ControlFollowers(
            $streamService,
            $provider,
            $portalAclManagerContainer,
            $entityManager,
        );

        $job->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => 'case-1',
        ]));

        $this->assertSame(1, $selectQueriesExecuted, 'Portal links must be batch-prefetched in 1 query per chunk.');
        sort($deletedIds);
        // portal-multi-ok (sub-1) MUST be retained; sub-2 & sub-3 MUST be revoked!
        $this->assertSame(['sub-2', 'sub-3'], $deletedIds);
    }

    public function testControlFollowersDeletesAllSubscriptionsImmediatelyWhenStreamDisabled(): void
    {
        $capturedDelete = null;
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Delete $delete) use (&$capturedDelete): PDOStatement {
                $capturedDelete = $delete;

                return $this->createMock(PDOStatement::class);
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $streamService = $this->createMock(Service::class);
        $streamService->method('checkIsEnabled')->with(CaseObj::ENTITY_TYPE)->willReturn(false);

        $job = new ControlFollowers(
            $streamService,
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(PortalAclManagerContainer::class),
            $entityManager,
        );

        $job->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => 'case-disabled',
        ]));

        $this->assertInstanceOf(Delete::class, $capturedDelete);
        $this->assertSame(
            [
                'entityType' => CaseObj::ENTITY_TYPE,
                'entityId' => 'case-disabled',
            ],
            $capturedDelete->getRaw()['whereClause'] ?? null,
        );
    }

    // ---------------------------------------------------------------------
    // AutoFollow job tests
    // ---------------------------------------------------------------------

    public function testAutoFollowFiltersActiveUsersAndUsesUserAclManagerProvider(): void
    {
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');
        $note = $this->createNoteWithData(Note::TYPE_CREATE, CaseObj::ENTITY_TYPE, (object) []);

        $activeInternal = $this->createUserMock('internal-ok', isPortal: false, isActive: true);
        $internalDenied = $this->createUserMock('internal-denied', isPortal: false, isActive: true);
        $portalAllowed = $this->createUserMock('portal-ok', isPortal: true, isActive: true);
        $portalDenied = $this->createUserMock('portal-denied', isPortal: true, isActive: true);
        $portalOrphan = $this->createUserMock('portal-orphan', isPortal: true, isActive: true);

        // Inactive user is filtered out by batch DB query isActive => true.
        $activeUsersById = [
            'internal-ok' => $activeInternal,
            'internal-denied' => $internalDenied,
            'portal-ok' => $portalAllowed,
            'portal-denied' => $portalDenied,
            'portal-orphan' => $portalOrphan,
        ];

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->never())->method('getById');
        $userRepo->expects($this->once())
            ->method('where')
            ->willReturnCallback(function (array $where) use ($activeUsersById): RDBSelectBuilder {
                $this->assertTrue(
                    $where[User::ATTR_IS_ACTIVE] ?? false,
                    'AutoFollow must filter User::ATTR_IS_ACTIVE => true.'
                );

                $ids = $where[Attribute::ID] ?? null;
                $this->assertIsArray($ids);

                $matched = [];
                foreach ($ids as $id) {
                    if (is_string($id) && isset($activeUsersById[$id])) {
                        $matched[] = $activeUsersById[$id];
                    }
                }

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->expects($this->once())
                    ->method('find')
                    ->willReturn(new EntityCollection($matched, User::ENTITY_TYPE));

                return $builder;
            });

        $noteSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $noteSelectBuilder->method('order')->with('number')->willReturnSelf();
        $noteSelectBuilder->method('find')->willReturn(new EntityCollection([$note], Note::ENTITY_TYPE));

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('where')
            ->with([
                'parentType' => CaseObj::ENTITY_TYPE,
                'parentId' => 'case-1',
            ])
            ->willReturn($noteSelectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')
            ->with(CaseObj::ENTITY_TYPE, 'case-1')
            ->willReturn($case);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);

        $internalAclManager = $this->createMock(AclManager::class);
        $internalAclManager->method('checkEntityStream')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u === $activeInternal);
        $internalAclManager->method('checkEntityRead')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u === $activeInternal);

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->method('checkEntityStream')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u === $portalAllowed);
        $portalAclManager->method('checkEntityRead')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u === $portalAllowed);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')
            ->willReturnCallback(function (User $u) use ($portalOrphan, $portalAclManager, $internalAclManager): AclManager {
                if ($u === $portalOrphan) {
                    throw new NotAvailable('Portal missing.');
                }

                return $u->isPortal() ? $portalAclManager : $internalAclManager;
            });

        $followedList = null;
        $streamService = $this->createMock(Service::class);
        $streamService->method('checkIsFollowed')->willReturn(false);
        $streamService->expects($this->once())
            ->method('followEntityMass')
            ->willReturnCallback(function (Entity $e, array $userIds) use ($case, &$followedList): void {
                $this->assertSame($case, $e);
                $followedList = $userIds;
            });

        $notifiedList = null;
        $notificationService = $this->createMock(NotificationService::class);
        $notificationService->expects($this->once())
            ->method('notifyAboutNote')
            ->willReturnCallback(function (array $userIds, Note $n) use ($note, &$notifiedList): void {
                $this->assertSame($note, $n);
                $notifiedList = $userIds;
            });

        $job = new AutoFollow(
            $streamService,
            $notificationService,
            $provider,
            $entityManager,
        );

        $job->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => 'case-1',
            'userIdList' => [
                'internal-ok',
                'internal-denied',
                'inactive-user',
                'portal-ok',
                'portal-denied',
                'portal-orphan',
            ],
        ]));

        $this->assertSame(['internal-ok', 'portal-ok'], $followedList);
        $this->assertSame(['internal-ok', 'portal-ok'], $notifiedList);
    }

    public function testAutoFollowRejectsUserWithoutReadAccessEvenIfStreamAllowed(): void
    {
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');
        $note = $this->createNoteWithData(Note::TYPE_CREATE, CaseObj::ENTITY_TYPE, (object) []);

        $userBoth = $this->createUserMock('user-both', isPortal: false, isActive: true);
        $userStreamOnly = $this->createUserMock('user-stream-only', isPortal: false, isActive: true);
        $userReadOnly = $this->createUserMock('user-read-only', isPortal: false, isActive: true);

        $userBuilder = $this->createMock(RDBSelectBuilder::class);
        $userBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection(
                [$userBoth, $userStreamOnly, $userReadOnly],
                User::ENTITY_TYPE
            ));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())
            ->method('where')
            ->with([
                Attribute::ID => ['user-both', 'user-stream-only', 'user-read-only'],
                User::ATTR_IS_ACTIVE => true,
            ])
            ->willReturn($userBuilder);

        $noteSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $noteSelectBuilder->method('order')->with('number')->willReturnSelf();
        $noteSelectBuilder->method('find')->willReturn(new EntityCollection([$note], Note::ENTITY_TYPE));

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('where')
            ->with([
                'parentType' => CaseObj::ENTITY_TYPE,
                'parentId' => 'case-1',
            ])
            ->willReturn($noteSelectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityStream')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u === $userBoth || $u === $userStreamOnly);
        $aclManager->method('checkEntityRead')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u === $userBoth || $u === $userReadOnly);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->willReturn($aclManager);

        $followedList = null;
        $streamService = $this->createMock(Service::class);
        $streamService->method('checkIsFollowed')->willReturn(false);
        $streamService->expects($this->once())
            ->method('followEntityMass')
            ->willReturnCallback(function (Entity $e, array $userIds) use ($case, &$followedList): void {
                $this->assertSame($case, $e);
                $followedList = $userIds;
            });

        $notifiedList = null;
        $notificationService = $this->createMock(NotificationService::class);
        $notificationService->expects($this->once())
            ->method('notifyAboutNote')
            ->willReturnCallback(function (array $userIds, Note $n) use ($note, &$notifiedList): void {
                $this->assertSame($note, $n);
                $notifiedList = $userIds;
            });

        $job = new AutoFollow(
            $streamService,
            $notificationService,
            $provider,
            $entityManager,
        );

        $job->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => 'case-1',
            'userIdList' => ['user-both', 'user-stream-only', 'user-read-only'],
        ]));

        $this->assertSame(['user-both'], $followedList);
        $this->assertSame(['user-both'], $notifiedList);
    }

    public function testAutoFollowSkipsSystemUserNonStringEmptyAndDuplicateIds(): void
    {
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');
        $note = $this->createNoteWithData(Note::TYPE_CREATE, CaseObj::ENTITY_TYPE, (object) []);

        $systemUser = $this->createUserMock('system-user', isPortal: false, isActive: true, isSystem: true);
        $internalOk = $this->createUserMock('internal-ok', isPortal: false, isActive: true);

        $userBuilder = $this->createMock(RDBSelectBuilder::class);
        $userBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$systemUser, $internalOk], User::ENTITY_TYPE));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())
            ->method('where')
            ->with([
                Attribute::ID => ['system-user', 'internal-ok'],
                User::ATTR_IS_ACTIVE => true,
            ])
            ->willReturn($userBuilder);

        $noteSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $noteSelectBuilder->method('order')->with('number')->willReturnSelf();
        $noteSelectBuilder->method('find')->willReturn(new EntityCollection([$note], Note::ENTITY_TYPE));

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('where')
            ->with([
                'parentType' => CaseObj::ENTITY_TYPE,
                'parentId' => 'case-1',
            ])
            ->willReturn($noteSelectBuilder);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityStream')->with($internalOk, $case)->willReturn(true);
        $aclManager->method('checkEntityRead')->with($internalOk, $case)->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->expects($this->once())
            ->method('get')
            ->with($internalOk)
            ->willReturn($aclManager);

        $followedList = null;
        $streamService = $this->createMock(Service::class);
        $streamService->method('checkIsFollowed')->willReturn(false);
        $streamService->expects($this->once())
            ->method('followEntityMass')
            ->willReturnCallback(function (Entity $e, array $userIds) use ($case, &$followedList): void {
                $this->assertSame($case, $e);
                $followedList = $userIds;
            });

        $notifiedList = null;
        $notificationService = $this->createMock(NotificationService::class);
        $notificationService->expects($this->once())
            ->method('notifyAboutNote')
            ->willReturnCallback(function (array $userIds, Note $n) use ($note, &$notifiedList): void {
                $this->assertSame($note, $n);
                $notifiedList = $userIds;
            });

        $job = new AutoFollow(
            $streamService,
            $notificationService,
            $provider,
            $entityManager,
        );

        $job->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => 'case-1',
            'userIdList' => [
                null,
                123,
                '',
                ['nested'],
                'system-user',
                'internal-ok',
                'internal-ok',
                'internal-ok',
            ],
        ]));

        $this->assertSame(['internal-ok'], $followedList);
        $this->assertSame(['internal-ok'], $notifiedList);
    }

    public function testAutoFollowReturnsEarlyWhenUserIdListHasOnlyInvalidOrEmptyEntries(): void
    {
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->never())->method('followEntityMass');

        $notificationService = $this->createMock(NotificationService::class);
        $notificationService->expects($this->never())->method('notifyAboutNote');

        $job = new AutoFollow(
            $streamService,
            $notificationService,
            $this->createMock(UserAclManagerProvider::class),
            $entityManager,
        );

        $job->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => 'case-1',
            'userIdList' => ['', null, 42, false],
        ]));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function createPortalMock(string $id, bool $isActive = true): Portal
    {
        $portal = $this->createMock(Portal::class);
        $portal->method('getId')->willReturn($id);
        $portal->method('hasId')->willReturn(true);
        $portal->method('isActive')->willReturn($isActive);

        return $portal;
    }

    /**
     * Configures `hasRepository()` and `getRDBRepository($type)->clone($query)->find()/findOne()`
     * for `NoteAccessControl` tests using `SelectBuilder::withDeleted()`.
     *
     * @param EntityManager&\PHPUnit\Framework\MockObject\MockObject $entityManager
     * @param array<string, array<string, Entity>> $entitiesByType
     * @param array<string, list<Select>> $capturedQueries
     */
    private function configureWithDeletedRepositories(
        EntityManager $entityManager,
        array $entitiesByType,
        array &$capturedQueries = [],
    ): void {
        $entityManager->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => array_key_exists($type, $entitiesByType));

        $entityManager->method('getRDBRepository')
            ->willReturnCallback(function (string $type) use ($entitiesByType, &$capturedQueries): RDBRepository {
                $entities = $entitiesByType[$type] ?? [];
                $repo = $this->createMock(RDBRepository::class);
                $repo->method('clone')
                    ->willReturnCallback(function (Select $query) use ($type, $entities, &$capturedQueries): RDBSelectBuilder {
                        $capturedQueries[$type][] = $query;

                        $where = $query->getRaw()['whereClause'] ?? [];
                        $rawId = $where[Attribute::ID] ?? [];
                        $ids = is_array($rawId) ? $rawId : [$rawId];

                        $found = [];
                        foreach ($ids as $id) {
                            if (is_string($id) && isset($entities[$id])) {
                                $found[] = $entities[$id];
                            }
                        }

                        $builder = $this->createMock(RDBSelectBuilder::class);
                        $builder->method('find')
                            ->willReturn(new EntityCollection($found, $type));
                        $builder->method('findOne')
                            ->willReturn($found[0] ?? null);

                        return $builder;
                    });

                return $repo;
            });
    }

    private function createUserMock(
        string $id,
        bool $isPortal = false,
        bool $isActive = true,
        bool $isSystem = false,
        bool $isEffectiveAdmin = false,
    ): User {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('hasId')->willReturn(true);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('isActive')->willReturn($isActive);
        $user->method('isSystem')->willReturn($isSystem);
        $user->method('isEffectiveAdmin')->willReturn($isEffectiveAdmin);
        $user->method('getScopes')->willReturn(null);

        return $user;
    }

    private function createStreamSubscriptionMock(string $id, string $userId): StreamSubscription
    {
        $sub = $this->createMock(StreamSubscription::class);
        $sub->method('hasId')->willReturn(true);
        $sub->method('getId')->willReturn($id);
        $sub->method('get')->with('userId')->willReturn($userId);

        return $sub;
    }

    private function createEntityMock(string $entityType, string $id): Entity
    {
        $entity = $this->createMock(Entity::class);
        $entity->method('getEntityType')->willReturn($entityType);
        $entity->method('getId')->willReturn($id);
        $entity->method('hasId')->willReturn(true);

        return $entity;
    }

    public function testAutoFollowChunksActiveUserLoadsAcross200IdBatches(): void
    {
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-chunk');

        $userIds = [];
        for ($i = 1; $i <= 205; $i++) {
            $userIds[] = 'u-' . $i;
        }

        $chunkSizes = [];
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->exactly(2))
            ->method('where')
            ->willReturnCallback(function (array $where) use (&$chunkSizes): RDBSelectBuilder {
                $ids = $where[Attribute::ID] ?? [];
                $this->assertIsArray($ids);
                $chunkSizes[] = count($ids);

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('find')->willReturn(new EntityCollection([], User::ENTITY_TYPE));

                return $builder;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-chunk')->willReturn($case);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
            ]);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->never())->method('followEntityMass');

        $job = new AutoFollow(
            $streamService,
            $this->createMock(NotificationService::class),
            $this->createMock(UserAclManagerProvider::class),
            $entityManager,
        );

        $job->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => 'case-chunk',
            'userIdList' => $userIds,
        ]));

        $this->assertSame([200, 5], $chunkSizes);
    }

    private function createNoteWithData(string $type, ?string $parentType, stdClass $data): Note
    {
        $currentData = $data;

        $note = $this->createMock(Note::class);
        $note->method('getType')->willReturn($type);
        $note->method('getParentType')->willReturn($parentType);
        $note->method('getData')->willReturnCallback(static function () use (&$currentData): stdClass {
            return $currentData;
        });
        $note->method('setData')->willReturnCallback(static function (stdClass|array $newData) use (&$currentData, $note): Note {
            $currentData = is_array($newData) ? (object) $newData : $newData;

            return $note;
        });

        return $note;
    }

    private function createStreamService(
        ?EntityManager $entityManager = null,
        ?Metadata $metadata = null,
        ?AclManager $aclManager = null,
        ?UserAclManagerProvider $userAclManagerProvider = null,
    ): Service {
        $systemUser = $this->createMock(SystemUser::class);
        $systemUser->method('getId')->willReturn('system');

        return new Service(
            entityManager: $entityManager ?? $this->createMock(EntityManager::class),
            config: $this->createMock(Config::class),
            user: $this->createUserMock('current-user'),
            metadata: $metadata ?? $this->createMock(Metadata::class),
            aclManager: $aclManager ?? $this->createMock(AclManager::class),
            fieldUtil: $this->createMock(FieldUtil::class),
            selectBuilderFactory: $this->createMock(SelectBuilderFactory::class),
            userAclManagerProvider: $userAclManagerProvider ?? $this->createMock(UserAclManagerProvider::class),
            recordServiceContainer: $this->createMock(RecordServiceContainer::class),
            systemUser: $systemUser,
            assignmentHelper: $this->createMock(AssignmentHelper::class),
            objectMetadataProvider: $this->createMock(ObjectMetadataProvider::class),
        );
    }
}
