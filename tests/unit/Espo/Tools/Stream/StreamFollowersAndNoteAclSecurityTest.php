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
use Espo\Core\ApplicationState;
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
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityFactory;
use Espo\ORM\EntityManager;
use Espo\ORM\Mapper\Mapper;
use Espo\ORM\Metadata as OrmMetadata;
use Espo\ORM\MetadataDataProvider;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Delete;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\MysqlQueryComposer;
use Espo\ORM\QueryComposer\PostgresqlQueryComposer;
use Espo\ORM\Executor\QueryExecutor;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
use Espo\ORM\TransactionManager;
use Espo\ORM\Value\ValueAccessorFactory;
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
use ReflectionClass;
use RuntimeException;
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
        $entityManager->method('getRepository')->with(Contact::ENTITY_TYPE)->willReturn($contactRepo);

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
        $entityManager->method('getRepository')->with(User::ENTITY_TYPE)->willReturn($senderRepo);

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
        $entityManager->method('getRepository')->with(Contact::ENTITY_TYPE)->willReturn($contactRepo);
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
        $dynamicEm->method('getRepository')->with(Contact::ENTITY_TYPE)->willReturn($dynamicRepo);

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

    public function testNoteAccessControlApplyListChunksPersonPrefetchBy200Ids(): void
    {
        $user = $this->createUserMock('user-1');

        $notes = [];
        $contactsById = [];
        for ($i = 1; $i <= 205; $i++) {
            $cid = sprintf('contact-%03d', $i);
            $contactsById[$cid] = $this->createEntityMock(Contact::ENTITY_TYPE, $cid);
            $notes[] = $this->createNoteWithData(
                type: Note::TYPE_EMAIL_RECEIVED,
                parentType: Account::ENTITY_TYPE,
                data: (object) [
                    'emailId' => 'e-' . $i,
                    Note::DATA_ATTR_PERSON_TYPE => Contact::ENTITY_TYPE,
                    Note::DATA_ATTR_PERSON_ID => $cid,
                    Note::DATA_ATTR_PERSON_NAME => 'Contact ' . $i,
                ],
            );
        }

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')
            ->willReturnCallback(
                fn (User $u, string|Entity $subject, ?string $action): bool =>
                    $action === Table::ACTION_READ && ($subject === Contact::ENTITY_TYPE || $subject !== $contactsById['contact-205'])
            );
        $aclManager->method('checkField')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        /** @var array<string, list<Select>> $capturedQueries */
        $capturedQueries = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->expects($this->never())->method('getEntityById');
        $this->configureWithDeletedRepositories(
            $entityManager,
            [Contact::ENTITY_TYPE => $contactsById],
            $capturedQueries,
        );

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        $control->applyList($notes, $user);

        $queries = $capturedQueries[Contact::ENTITY_TYPE] ?? [];
        $this->assertCount(2, $queries);

        $chunkSizes = array_map(
            static function (Select $q): int {
                $ids = $q->getRaw()['whereClause'][Attribute::ID] ?? [];

                return is_array($ids) ? count($ids) : 0;
            },
            $queries,
        );
        $this->assertSame([200, 5], $chunkSizes);
        $this->assertTrue((bool) ($queries[0]->getRaw()['withDeleted'] ?? false));
        $this->assertTrue((bool) ($queries[1]->getRaw()['withDeleted'] ?? false));

        // contact-001 preserved, contact-205 redacted.
        $this->assertSame('Contact 1', $notes[0]->getData()->{Note::DATA_ATTR_PERSON_NAME} ?? null);
        $this->assertFalse(property_exists($notes[204]->getData(), Note::DATA_ATTR_PERSON_NAME));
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

    public function testServiceFollowEntityMassLoadsFullUserAndUsesActiveMultiPortalCheckForPortalUsers(): void
    {
        $entity = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');

        $allowedPortalUser = $this->createUserMock('portal-ok', isPortal: true, isActive: true);
        $deniedPortalUser = $this->createUserMock('portal-denied', isPortal: true, isActive: true);
        $orphanedPortalUser = $this->createUserMock('portal-orphan', isPortal: true, isActive: true);

        $portalA = $this->createPortalMock('portal-a', isActive: true);
        $portalB = $this->createPortalMock('portal-b', isActive: true);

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

        $portalSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $portalSelectBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection([$portalA, $portalB], Portal::ENTITY_TYPE));

        $portalRepo = $this->createMock(RDBRepository::class);
        $portalRepo->expects($this->once())
            ->method('where')
            ->with([
                Attribute::ID => ['portal-a', 'portal-b'],
                'isActive' => true,
            ])
            ->willReturn($portalSelectBuilder);

        $internalAclManager = $this->createMock(AclManager::class);
        // Internal AclManager must NEVER be used directly in followEntityMass!
        $internalAclManager->expects($this->never())->method('checkEntityStream');
        $internalAclManager->expects($this->never())->method('checkEntityRead');

        // UserAclManagerProvider must NEVER be used for portal users (multi-portal active check via PortalAclManagerContainer).
        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->expects($this->never())->method('get');

        $aclPortalA = $this->createMock(PortalAclManager::class);
        $aclPortalA->method('checkEntityStream')->willReturn(false);
        $aclPortalA->method('checkEntityRead')->willReturn(false);

        $aclPortalB = $this->createMock(PortalAclManager::class);
        $aclPortalB->method('checkEntityStream')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u === $allowedPortalUser);
        $aclPortalB->method('checkEntityRead')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u === $allowedPortalUser);

        $portalAclContainer = $this->createMock(PortalAclManagerContainer::class);
        $portalAclContainer->method('get')
            ->willReturnMap([
                [$portalA, $aclPortalA],
                [$portalB, $aclPortalB],
            ]);

        $capturedSubscriptions = null;
        $mapper = $this->createMock(Mapper::class);
        $mapper->expects($this->once())
            ->method('massInsert')
            ->willReturnCallback(function (EntityCollection $collection) use (&$capturedSubscriptions): void {
                $capturedSubscriptions = iterator_to_array($collection);
            });

        $linkSth = $this->createMock(PDOStatement::class);
        $linkSth->expects($this->once())
            ->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn([
                // portal-ok has portal-a (denies) and portal-b (allows) -> MUST be allowed!
                ['userId' => 'portal-ok', 'portalId' => 'portal-a'],
                ['userId' => 'portal-ok', 'portalId' => 'portal-b'],
                // portal-denied only has portal-a (denies) -> MUST be rejected!
                ['userId' => 'portal-denied', 'portalId' => 'portal-a'],
                // portal-orphan has 0 active portals -> MUST fail closed!
            ]);
        $linkSth->expects($this->once())->method('closeCursor')->willReturn(true);

        $existingSubSth = $this->createMock(PDOStatement::class);
        $existingSubSth->expects($this->once())
            ->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn([]);
        $existingSubSth->expects($this->once())->method('closeCursor')->willReturn(true);

        $portalSelectCount = 0;
        $subSelectCount = 0;
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')
            ->willReturnCallback(function (Query $query) use (
                $linkSth,
                $existingSubSth,
                &$portalSelectCount,
                &$subSelectCount,
            ): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);
                $raw = $query->getRaw();
                $from = $raw['from'] ?? null;

                if ($from === Portal::ENTITY_TYPE) {
                    $portalSelectCount++;
                    $this->assertTrue((bool) ($raw['whereClause']['isActive'] ?? false));

                    return $linkSth;
                }

                $this->assertSame(StreamSubscription::ENTITY_TYPE, $from);
                $subSelectCount++;

                return $existingSubSth;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Portal::class, $portalRepo],
            ]);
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
            portalAclManagerContainer: $portalAclContainer,
        );

        $service->followEntityMass($entity, ['portal-ok', 'portal-denied', 'portal-orphan', 'inactive-missing']);

        $this->assertSame(1, $portalSelectCount);
        $this->assertSame(1, $subSelectCount);
        $this->assertIsArray($capturedSubscriptions);
        $this->assertCount(1, $capturedSubscriptions);
        $this->assertSame('portal-ok', $capturedSubscriptions[0]->get('userId'));
    }

    public function testServiceFollowEntityEnforcesActiveMultiPortalParity(): void
    {
        $entity = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');
        $portalMultiOk = $this->createUserMock('portal-multi-ok', isPortal: true, isActive: true);
        $portalZeroActive = $this->createUserMock('portal-zero-active', isPortal: true, isActive: true);

        $portalA = $this->createPortalMock('portal-a', isActive: true);
        $portalB = $this->createPortalMock('portal-b', isActive: true);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')
            ->willReturnCallback(function (array $where) use ($portalMultiOk, $portalZeroActive): RDBSelectBuilder {
                $uid = $where[Attribute::ID] ?? null;
                $user = match ($uid) {
                    'portal-multi-ok' => $portalMultiOk,
                    'portal-zero-active' => $portalZeroActive,
                    default => null,
                };
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('findOne')->willReturn($user);

                return $builder;
            });

        $portalSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $portalSelectBuilder->method('find')->willReturn(new EntityCollection([$portalA, $portalB], Portal::ENTITY_TYPE));
        $portalRepo = $this->createMock(RDBRepository::class);
        $portalRepo->method('where')->willReturn($portalSelectBuilder);

        $subSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $subSelectBuilder->method('select')->willReturnSelf();
        $subSelectBuilder->method('where')->willReturnSelf();
        $subSelectBuilder->method('findOne')->willReturn(null);
        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->method('select')->willReturn($subSelectBuilder);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')
            ->willReturnCallback(function (Select $query): PDOStatement {
                $userIds = $query->getRaw()['whereClause']['portalUser.userId'] ?? [];
                $rows = in_array('portal-multi-ok', is_array($userIds) ? $userIds : [], true)
                    ? [
                        ['userId' => 'portal-multi-ok', 'portalId' => 'portal-a'],
                        ['userId' => 'portal-multi-ok', 'portalId' => 'portal-b'],
                    ]
                    : [];

                $sth = $this->createMock(PDOStatement::class);
                $sth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn($rows);
                $sth->method('closeCursor')->willReturn(true);

                return $sth;
            });

        $createdUserIds = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Portal::class, $portalRepo],
            ]);
        $entityManager->method('getRDBRepository')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturn($subRepo);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('createEntity')
            ->willReturnCallback(function (string $type, array $data) use (&$createdUserIds): Entity {
                $this->assertSame(StreamSubscription::ENTITY_TYPE, $type);
                $createdUserIds[] = $data['userId'];

                return $this->createEntityMock($type, 'sub-new');
            });

        $aclPortalA = $this->createMock(PortalAclManager::class);
        $aclPortalA->method('checkEntityStream')->willThrowException(new NotImplemented('Portal A unsupported.'));

        $aclPortalB = $this->createMock(PortalAclManager::class);
        $aclPortalB->method('checkEntityStream')->with($portalMultiOk, $entity)->willReturn(true);
        $aclPortalB->method('checkEntityRead')->with($portalMultiOk, $entity)->willReturn(true);

        $portalAclContainer = $this->createMock(PortalAclManagerContainer::class);
        $portalAclContainer->method('get')
            ->willReturnMap([
                [$portalA, $aclPortalA],
                [$portalB, $aclPortalB],
            ]);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->expects($this->never())->method('get');

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Case.stream')->willReturn(true);

        $service = $this->createStreamService(
            entityManager: $entityManager,
            metadata: $metadata,
            userAclManagerProvider: $provider,
            portalAclManagerContainer: $portalAclContainer,
        );

        $this->assertTrue($service->followEntity($entity, 'portal-multi-ok'));
        $this->assertFalse($service->followEntity($entity, 'portal-zero-active'));
        $this->assertSame(['portal-multi-ok'], $createdUserIds);
    }

    public function testServiceCheckUsersCanFollowEntityEnforcesMultiPortalParityAndChunksBy200(): void
    {
        $entity = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');

        $users = [];
        $portalLinkRowsChunk1 = [];
        $portalLinkRowsChunk2 = [];
        $allPortals = [];
        for ($i = 1; $i <= 205; $i++) {
            $uid = sprintf('pu-%03d', $i);
            $pid = sprintf('portal-%03d', $i);
            $users[] = $this->createUserMock($uid, isPortal: true, isActive: true);
            $allPortals[$pid] = $this->createPortalMock($pid, isActive: true);

            if ($i <= 200) {
                $portalLinkRowsChunk1[] = ['userId' => $uid, 'portalId' => $pid];
            } else {
                $portalLinkRowsChunk2[] = ['userId' => $uid, 'portalId' => $pid];
            }
        }
        $inactiveUser = $this->createUserMock('u-inactive', isPortal: false, isActive: false);
        $systemUser = $this->createUserMock('u-system', isPortal: false, isActive: true, isSystem: true);
        $internalOk = $this->createUserMock('u-internal-ok', isPortal: false, isActive: true);
        $internalStreamOnly = $this->createUserMock('u-internal-no-read', isPortal: false, isActive: true);
        $users[] = $inactiveUser;
        $users[] = $systemUser;
        $users[] = $internalOk;
        $users[] = $internalStreamOnly;

        $linkChunkSizes = [];
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Select $query) use (&$linkChunkSizes, $portalLinkRowsChunk1, $portalLinkRowsChunk2): PDOStatement {
                $raw = $query->getRaw();
                $this->assertSame(Portal::ENTITY_TYPE, $raw['from'] ?? null);
                $userIds = $raw['whereClause']['portalUser.userId'] ?? [];
                $this->assertIsArray($userIds);
                $linkChunkSizes[] = count($userIds);
                $this->assertTrue((bool) ($raw['whereClause']['isActive'] ?? false));

                $rows = count($linkChunkSizes) === 1 ? $portalLinkRowsChunk1 : $portalLinkRowsChunk2;
                $sth = $this->createMock(PDOStatement::class);
                $sth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn($rows);
                $sth->expects($this->once())->method('closeCursor')->willReturn(true);

                return $sth;
            });

        $portalChunkSizes = [];
        $portalRepo = $this->createMock(RDBRepository::class);
        $portalRepo->expects($this->exactly(2))
            ->method('where')
            ->willReturnCallback(function (array $where) use (&$portalChunkSizes, $allPortals): RDBSelectBuilder {
                $ids = $where[Attribute::ID] ?? [];
                $this->assertIsArray($ids);
                $portalChunkSizes[] = count($ids);

                $matched = [];
                foreach ($ids as $id) {
                    if (is_string($id) && isset($allPortals[$id])) {
                        $matched[] = $allPortals[$id];
                    }
                }

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('find')->willReturn(new EntityCollection($matched, Portal::ENTITY_TYPE));

                return $builder;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [Portal::class, $portalRepo],
            ]);

        $internalAcl = $this->createMock(AclManager::class);
        $internalAcl->method('checkEntityStream')->willReturn(true);
        $internalAcl->method('checkEntityRead')
            ->willReturnCallback(fn (User $u): bool => $u === $internalOk);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')
            ->willReturnCallback(function (User $u) use ($internalAcl): AclManager {
                $this->assertFalse($u->isPortal(), 'UserAclManagerProvider must never be called for portal users.');

                return $internalAcl;
            });

        $portalAcl = $this->createMock(PortalAclManager::class);
        $portalAcl->method('checkEntityStream')->willReturn(true);
        $portalAcl->method('checkEntityRead')
            ->willReturnCallback(fn (User $u): bool => $u->getId() !== 'pu-205');

        $portalContainer = $this->createMock(PortalAclManagerContainer::class);
        $portalContainer->method('get')->willReturn($portalAcl);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Case.stream')->willReturn(true);

        $service = $this->createStreamService(
            entityManager: $entityManager,
            metadata: $metadata,
            userAclManagerProvider: $provider,
            portalAclManagerContainer: $portalContainer,
        );

        $accessMap = $service->checkUsersCanFollowEntity($entity, $users);

        $this->assertSame([200, 5], $linkChunkSizes);
        $this->assertSame([200, 5], $portalChunkSizes);
        $this->assertTrue($accessMap['pu-001'] ?? false);
        $this->assertFalse($accessMap['pu-205'] ?? true);
        $this->assertFalse($accessMap['u-inactive'] ?? true);
        $this->assertFalse($accessMap['u-system'] ?? true);
        $this->assertTrue($accessMap['u-internal-ok'] ?? false);
        $this->assertFalse($accessMap['u-internal-no-read'] ?? true);
    }

    public function testServiceUnfollowEntityMassChunksDeletesBy200IdsAndAllowsInactiveUsers(): void
    {
        $entity = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $ids = [];
        for ($i = 1; $i <= 205; $i++) {
            $ids[] = sprintf('u-%03d', $i);
        }
        $ids[] = 'u-001'; // duplicate
        $ids[] = ''; // empty

        $chunkSizes = [];
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Delete $delete) use (&$chunkSizes): PDOStatement {
                $raw = $delete->getRaw();
                $this->assertSame(StreamSubscription::ENTITY_TYPE, $raw['from'] ?? null);
                $this->assertSame('acc-1', $raw['whereClause']['entityId'] ?? null);
                $this->assertSame(Account::ENTITY_TYPE, $raw['whereClause']['entityType'] ?? null);
                $userIds = $raw['whereClause']['userId'] ?? [];
                $this->assertIsArray($userIds);
                $chunkSizes[] = count($userIds);

                return $this->createMock(PDOStatement::class);
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Account.stream')->willReturn(true);

        $service = $this->createStreamService(
            entityManager: $entityManager,
            metadata: $metadata,
        );

        $service->unfollowEntityMass($entity, $ids);
        $this->assertSame([200, 5], $chunkSizes);

        // Stream disabled -> zero queries executed.
        $disabledExecutor = $this->createMock(QueryExecutor::class);
        $disabledExecutor->expects($this->never())->method('execute');
        $disabledEm = $this->createMock(EntityManager::class);
        $disabledEm->method('getQueryExecutor')->willReturn($disabledExecutor);
        $disabledMetadata = $this->createMock(Metadata::class);
        $disabledMetadata->method('get')->with('scopes.Account.stream')->willReturn(false);

        $disabledService = $this->createStreamService(
            entityManager: $disabledEm,
            metadata: $disabledMetadata,
        );
        $disabledService->unfollowEntityMass($entity, ['u-001']);
    }

    public function testServiceFollowEntityMassChunksDeletesAndMassInsertsBy200Ids(): void
    {
        $entity = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $ids = [];
        for ($i = 1; $i <= 205; $i++) {
            $ids[] = sprintf('u-%03d', $i);
        }

        $selectChunkSizes = [];
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Select $select) use (&$selectChunkSizes): PDOStatement {
                $raw = $select->getRaw();
                $this->assertSame(StreamSubscription::ENTITY_TYPE, $raw['from'] ?? null);
                $userIds = $raw['whereClause']['userId'] ?? [];
                $this->assertIsArray($userIds);
                $selectChunkSizes[] = count($userIds);

                $sth = $this->createMock(PDOStatement::class);
                $sth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn([]);
                $sth->expects($this->once())->method('closeCursor')->willReturn(true);

                return $sth;
            });

        $insertChunkSizes = [];
        $mapper = $this->createMock(Mapper::class);
        $mapper->expects($this->exactly(2))
            ->method('massInsert')
            ->willReturnCallback(function (EntityCollection $c) use (&$insertChunkSizes): void {
                $insertChunkSizes[] = count($c);
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);
        $entityManager->method('getMapper')->willReturn($mapper);
        $entityManager->method('getNewEntity')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturnCallback(function (): Entity {
                $sub = $this->createMock(StreamSubscription::class);
                $sub->method('set')->willReturnSelf();

                return $sub;
            });

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Account.stream')->willReturn(true);

        $service = $this->createStreamService(
            entityManager: $entityManager,
            metadata: $metadata,
        );

        $service->followEntityMass($entity, $ids, true);

        $this->assertSame([200, 5], $selectChunkSizes);
        $this->assertSame([200, 5], $insertChunkSizes);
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

        $existingSubSth = $this->createMock(PDOStatement::class);
        $existingSubSth->expects($this->once())->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn([]);
        $existingSubSth->expects($this->once())->method('closeCursor')->willReturn(true);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->with($this->isInstanceOf(Select::class))
            ->willReturn($existingSubSth);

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

    public function testServiceEvaluateUsersCanFollowEntityScopesCurrentPortalUserToActivePortalSession(): void
    {
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-portal-scope');
        $portalUser = $this->createUserMock('portal-u1', isPortal: true, isActive: true);
        $portalB = $this->createPortalMock('portal-b', isActive: true);

        // Portal A (the active session's portal, bound as $this->aclManager) DENIES Case.
        $portalAAcl = $this->createMock(PortalAclManager::class);
        $portalAAcl->expects($this->atLeastOnce())
            ->method('checkEntityStream')
            ->with($portalUser, $case)
            ->willReturn(false);
        $portalAAcl->method('checkEntityRead')->willReturn(false);

        // Portal B (another active portal linked to portal-u1) ALLOWS Case — MUST NOT widen Portal A session!
        $portalBAcl = $this->createMock(PortalAclManager::class);
        $portalBAcl->method('checkEntityStream')->willReturn(true);
        $portalBAcl->method('checkEntityRead')->willReturn(true);

        $portalContainer = $this->createMock(PortalAclManagerContainer::class);
        $portalContainer->expects($this->never())->method('get');

        $linkSth = $this->createMock(PDOStatement::class);
        $linkSth->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn([['userId' => 'portal-u1', 'portalId' => 'portal-b']]);
        $linkSth->method('closeCursor')->willReturn(true);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturn($linkSth);

        $portalSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $portalSelectBuilder->method('find')->willReturn(new EntityCollection([$portalB], Portal::ENTITY_TYPE));
        $portalRepo = $this->createMock(RDBRepository::class);
        $portalRepo->method('where')->willReturn($portalSelectBuilder);

        $userSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $userSelectBuilder->method('findOne')->willReturn($portalUser);
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->willReturn($userSelectBuilder);

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Portal::class, $portalRepo],
            ]);
        $em->expects($this->never())->method('createEntity');

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Case.stream')->willReturn(true);

        $appState = $this->createMock(ApplicationState::class);
        $appState->method('isPortal')->willReturn(true);

        $service = $this->createStreamService(
            entityManager: $em,
            metadata: $metadata,
            aclManager: $portalAAcl,
            portalAclManagerContainer: $portalContainer,
            user: $portalUser,
            applicationState: $appState,
        );

        $this->assertSame(['portal-u1' => false], $service->checkUsersCanFollowEntity($case, [$portalUser]));
        $this->assertFalse($service->followEntity($case, 'portal-u1'));

        // Positive case: when the current session's Portal A grants both stream and read, access is granted
        // without querying Portal links or PortalAclManagerContainer.
        $portalAAllowAcl = $this->createMock(PortalAclManager::class);
        $portalAAllowAcl->expects($this->once())
            ->method('checkEntityStream')
            ->with($portalUser, $case)
            ->willReturn(true);
        $portalAAllowAcl->expects($this->once())
            ->method('checkEntityRead')
            ->with($portalUser, $case)
            ->willReturn(true);

        $strictContainer = $this->createMock(PortalAclManagerContainer::class);
        $strictContainer->expects($this->never())->method('get');

        $strictExecutor = $this->createMock(QueryExecutor::class);
        $strictExecutor->expects($this->never())->method('execute');

        $emAllow = $this->createMock(EntityManager::class);
        $emAllow->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $emAllow->method('getQueryExecutor')->willReturn($strictExecutor);

        $serviceAllow = $this->createStreamService(
            entityManager: $emAllow,
            metadata: $metadata,
            aclManager: $portalAAllowAcl,
            portalAclManagerContainer: $strictContainer,
            user: $portalUser,
            applicationState: $appState,
        );

        $this->assertSame(['portal-u1' => true], $serviceAllow->checkUsersCanFollowEntity($case, [$portalUser]));
    }

    public function testServiceFollowEntityMassSkipsAlreadySubscribedUsersWithoutDeleteOrReinsert(): void
    {
        $entity = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-diff');

        $existingSth = $this->createMock(PDOStatement::class);
        $existingSth->expects($this->once())
            ->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn([
                ['userId' => 'u-existing-1'],
                ['userId' => 'u-existing-2'],
            ]);
        $existingSth->expects($this->once())->method('closeCursor')->willReturn(true);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use ($existingSth): PDOStatement {
                $this->assertInstanceOf(
                    Select::class,
                    $query,
                    'followEntityMass must query existing StreamSubscription rows instead of deleting.'
                );
                $raw = $query->getRaw();
                $this->assertSame(StreamSubscription::ENTITY_TYPE, $raw['from'] ?? null);
                $this->assertSame(Account::ENTITY_TYPE, $raw['whereClause']['entityType'] ?? null);
                $this->assertSame('acc-diff', $raw['whereClause']['entityId'] ?? null);
                $this->assertSame(
                    ['u-existing-1', 'u-new-1', 'u-existing-2', 'u-new-2'],
                    $raw['whereClause']['userId'] ?? null
                );

                return $existingSth;
            });

        $insertedUserIds = [];
        $mapper = $this->createMock(Mapper::class);
        $mapper->expects($this->once())
            ->method('massInsert')
            ->willReturnCallback(function (EntityCollection $collection) use (&$insertedUserIds): void {
                foreach ($collection as $sub) {
                    $insertedUserIds[] = $sub->get('userId');
                }
            });

        $em = $this->createMock(EntityManager::class);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getMapper')->willReturn($mapper);
        $em->method('getNewEntity')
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
                    ->willReturnCallback(static function (string $k) use (&$stored): mixed {
                        return $stored[$k] ?? null;
                    });

                return $sub;
            });

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Account.stream')->willReturn(true);

        $service = $this->createStreamService(
            entityManager: $em,
            metadata: $metadata,
        );

        $service->followEntityMass($entity, ['u-existing-1', 'u-new-1', 'u-existing-2', 'u-new-2'], true);

        $this->assertSame(['u-new-1', 'u-new-2'], $insertedUserIds);

        // When all target users are already subscribed, massInsert must NOT be called at all.
        $allExistingSth = $this->createMock(PDOStatement::class);
        $allExistingSth->expects($this->once())
            ->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn([
                ['userId' => 'u-existing-1'],
                ['userId' => 'u-existing-2'],
            ]);
        $allExistingSth->expects($this->once())->method('closeCursor')->willReturn(true);

        $queryExecutor2 = $this->createMock(QueryExecutor::class);
        $queryExecutor2->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use ($allExistingSth): PDOStatement {
                $this->assertInstanceOf(Select::class, $query);

                return $allExistingSth;
            });

        $mapper2 = $this->createMock(Mapper::class);
        $mapper2->expects($this->never())->method('massInsert');

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em2->method('getQueryExecutor')->willReturn($queryExecutor2);
        $em2->method('getMapper')->willReturn($mapper2);
        $em2->expects($this->never())->method('getNewEntity');

        $service2 = $this->createStreamService(
            entityManager: $em2,
            metadata: $metadata,
        );

        $service2->followEntityMass($entity, ['u-existing-1', 'u-existing-2'], true);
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

        $transactionManager = $this->createMock(TransactionManager::class);
        $transactionManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getEntityById')
            ->with(Account::ENTITY_TYPE, 'acc-1')
            ->willReturn($account);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);
        $entityManager->method('getTransactionManager')
            ->willReturn($transactionManager);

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
        $streamService->expects($this->never())->method('unfollowEntity');
        $streamService->expects($this->once())
            ->method('unfollowEntityMass')
            ->with($account, ['user-2']);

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
        $transactionManager->expects($this->exactly(2))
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
        $streamService->expects($this->once())
            ->method('checkUsersCanFollowEntity')
            ->with($account, [$user2, $user3])
            ->willReturn(['user-2' => true, 'user-3' => true]);
        $streamService->expects($this->never())->method('followEntity');
        $streamService->expects($this->once())
            ->method('followEntityMass')
            ->willReturnCallback(function (Entity $e, array $userIds, bool $skipAclCheck) use ($account, &$followed): void {
                $this->assertSame($account, $e);
                $this->assertTrue($skipAclCheck);
                $followed = $userIds;
            });
        $streamService->expects($this->never())->method('unfollowEntity');
        $streamService->expects($this->once())
            ->method('unfollowEntityMass')
            ->willReturnCallback(function (Entity $e, array $userIds) use ($account, &$unfollowed): void {
                $this->assertSame($account, $e);
                $unfollowed = $userIds;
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

        // Case 1: Unauthorized user fails BEFORE TransactionManager::run(), AND a DB write failure inside TransactionManager::run() rolls back atomically.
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
        $userSelect1->method('find')
            ->willReturnOnConsecutiveCalls(
                new EntityCollection([$userOk, $userNoStream], User::ENTITY_TYPE),
                new EntityCollection([$userOk], User::ENTITY_TYPE),
            );
        $userRepo1 = $this->createMock(RDBRepository::class);
        $userRepo1->method('where')->willReturn($userSelect1);

        $em1 = $this->createMock(EntityManager::class);
        $em1->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);
        $em1->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo1);
        $em1->method('getTransactionManager')->willReturn($txManager1);

        $streamService1 = $this->createMock(Service::class);
        $streamService1->expects($this->exactly(2))
            ->method('checkUsersCanFollowEntity')
            ->willReturnOnConsecutiveCalls(
                ['user-ok' => true, 'user-no-stream' => false],
                ['user-ok' => true],
            );
        $streamService1->expects($this->once())
            ->method('followEntityMass')
            ->with($account, ['user-ok'], true)
            ->willReturnCallback(function () use (&$pendingFollowers): void {
                $pendingFollowers[] = 'user-ok';

                throw new RuntimeException('Simulated mid-transaction write failure.');
            });

        $service1 = new FollowerRecordService($em1, $this->createUserMock('admin-1'), $acl, $metadata, $streamService1);

        // 1a: Denied target fails BEFORE TransactionManager::run() is even opened!
        try {
            $service1->linkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-ok', 'user-no-stream']);
            $this->fail('Expected Forbidden when second user fails checkUsersCanFollowEntity.');
        } catch (Forbidden) {
            // Expected.
        }
        $this->assertSame(0, $txRollbacks, 'Transaction must not even be opened when pre-check rejects a user.');

        // 1b: Write error inside TransactionManager::run() rolls back atomically.
        try {
            $service1->linkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-ok']);
            $this->fail('Expected RuntimeException on simulated write failure.');
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertSame(1, $txRollbacks, 'Transaction must roll back on mid-transaction write failure.');
        $this->assertSame([], $committedFollowers, 'No followers must be committed after rollback.');

        // Case 2: Inactive and system users fast-fail BEFORE checkUsersCanFollowEntity() and TransactionManager::run(),
        // while unlinkMultiple() still permits unlinking inactive followers inside TransactionManager::run().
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
        $txManager2->expects($this->once())
            ->method('run')
            ->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);
        $em2->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo2);
        $em2->method('getTransactionManager')->willReturn($txManager2);

        $streamService2 = $this->createMock(Service::class);
        $streamService2->expects($this->never())->method('checkUsersCanFollowEntity');
        $streamService2->expects($this->never())->method('followEntity');
        $streamService2->expects($this->never())->method('followEntityMass');
        $streamService2->expects($this->never())->method('unfollowEntity');
        $streamService2->expects($this->once())
            ->method('unfollowEntityMass')
            ->with($account, ['user-inactive']);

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

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $em->method('getTransactionManager')->willReturn($txManager);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('checkUserPermission')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with(['scopes', Account::ENTITY_TYPE, 'stream'])->willReturn(true);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->never())->method('unfollowEntity');
        $streamService->expects($this->once())
            ->method('unfollowEntityMass')
            ->with($account, $allIds);

        $service = new FollowerRecordService($em, $this->createUserMock('caller-1'), $acl, $metadata, $streamService);
        $service->unlinkMultiple(Account::ENTITY_TYPE, 'acc-1', $allIds);

        $this->assertSame([200, 5], $chunkSizes);
    }

    public function testFollowerRecordServiceWithRealStreamServiceRunsAllAclBeforeTransactionWithMultiPortalParityAndChunksUnlink(): void
    {
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');
        $internalOk = $this->createUserMock('internal-ok', isPortal: false, isActive: true);
        $portalSecondActiveOk = $this->createUserMock('portal-second-ok', isPortal: true, isActive: true);
        $portalInactiveOnly = $this->createUserMock('portal-inactive-only', isPortal: true, isActive: true);

        $portalA = $this->createPortalMock('portal-a', isActive: true);
        $portalB = $this->createPortalMock('portal-b', isActive: true);

        $timeline = [];

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')
            ->willReturnCallback(function (array $where) use ($internalOk, $portalSecondActiveOk, $portalInactiveOnly, &$timeline): RDBSelectBuilder {
                $timeline[] = 'user-load';
                $ids = $where[Attribute::ID] ?? [];
                $map = [
                    'internal-ok' => $internalOk,
                    'portal-second-ok' => $portalSecondActiveOk,
                    'portal-inactive-only' => $portalInactiveOnly,
                ];
                $found = [];
                foreach (is_array($ids) ? $ids : [] as $id) {
                    if (is_string($id) && isset($map[$id])) {
                        $found[] = $map[$id];
                    }
                }
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('find')->willReturn(new EntityCollection($found, User::ENTITY_TYPE));

                return $builder;
            });

        $portalRepo = $this->createMock(RDBRepository::class);
        $portalRepo->method('where')
            ->willReturnCallback(function (array $where) use ($portalA, $portalB, &$timeline): RDBSelectBuilder {
                $timeline[] = 'portal-load';
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('find')->willReturn(new EntityCollection([$portalA, $portalB], Portal::ENTITY_TYPE));

                return $builder;
            });

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')
            ->willReturnCallback(function (Closure $fn) use (&$timeline): mixed {
                $timeline[] = 'tx-start';
                $result = $fn();
                $timeline[] = 'tx-end';

                return $result;
            });

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')
            ->willReturnCallback(function (Query $query) use (&$timeline): PDOStatement {
                if ($query instanceof Select) {
                    $from = $query->getRaw()['from'] ?? null;

                    if ($from === StreamSubscription::ENTITY_TYPE) {
                        $timeline[] = 'sub-select';
                        $sth = $this->createMock(PDOStatement::class);
                        $sth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn([]);
                        $sth->method('closeCursor')->willReturn(true);

                        return $sth;
                    }

                    $timeline[] = 'portal-link-query';
                    $userIds = $query->getRaw()['whereClause']['portalUser.userId'] ?? [];
                    $rows = [];
                    if (in_array('portal-second-ok', is_array($userIds) ? $userIds : [], true)) {
                        $rows[] = ['userId' => 'portal-second-ok', 'portalId' => 'portal-a'];
                        $rows[] = ['userId' => 'portal-second-ok', 'portalId' => 'portal-b'];
                    }
                    if (in_array('portal-inactive-only', is_array($userIds) ? $userIds : [], true)) {
                        $rows[] = ['userId' => 'portal-inactive-only', 'portalId' => 'portal-a'];
                    }

                    $sth = $this->createMock(PDOStatement::class);
                    $sth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn($rows);
                    $sth->method('closeCursor')->willReturn(true);

                    return $sth;
                }

                $this->assertInstanceOf(Delete::class, $query);
                $timeline[] = 'sub-delete';

                return $this->createMock(PDOStatement::class);
            });

        $mapper = $this->createMock(Mapper::class);
        $mapper->method('massInsert')
            ->willReturnCallback(function (EntityCollection $c) use (&$timeline): void {
                $timeline[] = 'sub-mass-insert:' . count($c);
            });

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);
        $em->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Portal::class, $portalRepo],
            ]);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getMapper')->willReturn($mapper);
        $em->method('getNewEntity')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturnCallback(function (): Entity {
                $sub = $this->createMock(StreamSubscription::class);
                $sub->method('set')->willReturnSelf();

                return $sub;
            });

        $internalAcl = $this->createMock(AclManager::class);
        $internalAcl->method('checkEntityStream')
            ->willReturnCallback(function (User $u) use ($internalOk, &$timeline): bool {
                $timeline[] = 'internal-acl-check';

                return $u === $internalOk;
            });
        $internalAcl->method('checkEntityRead')->willReturn(true);

        $userAclProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclProvider->method('get')
            ->willReturnCallback(function (User $u) use ($internalAcl): AclManager {
                $this->assertFalse($u->isPortal(), 'Portal users must be evaluated via PortalAclManagerContainer.');

                return $internalAcl;
            });

        $aclPortalA = $this->createMock(PortalAclManager::class);
        $aclPortalA->method('checkEntityStream')
            ->willReturnCallback(function () use (&$timeline): bool {
                $timeline[] = 'portal-acl-check';

                return false;
            });
        $aclPortalA->method('checkEntityRead')->willReturn(false);

        $aclPortalB = $this->createMock(PortalAclManager::class);
        $aclPortalB->method('checkEntityStream')
            ->willReturnCallback(function (User $u) use ($portalSecondActiveOk, &$timeline): bool {
                $timeline[] = 'portal-acl-check';

                return $u === $portalSecondActiveOk;
            });
        $aclPortalB->method('checkEntityRead')->willReturn(true);

        $portalAclContainer = $this->createMock(PortalAclManagerContainer::class);
        $portalAclContainer->method('get')
            ->willReturnMap([
                [$portalA, $aclPortalA],
                [$portalB, $aclPortalB],
            ]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(true);

        $realStreamService = $this->createStreamService(
            entityManager: $em,
            metadata: $metadata,
            userAclManagerProvider: $userAclProvider,
            portalAclManagerContainer: $portalAclContainer,
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('checkUserPermission')->willReturn(true);
        $acl->method('getPermissionLevel')->with(Permission::PORTAL)->willReturn(Table::LEVEL_YES);

        $followerService = new FollowerRecordService(
            $em,
            $this->createUserMock('admin-1'),
            $acl,
            $metadata,
            $realStreamService,
        );

        // 1. Failure case: portal-inactive-only has no allowing active portal -> Forbidden BEFORE any tx-start!
        try {
            $followerService->linkMultiple(
                CaseObj::ENTITY_TYPE,
                'case-1',
                ['internal-ok', 'portal-second-ok', 'portal-inactive-only'],
            );
            $this->fail('Expected Forbidden for portal-inactive-only.');
        } catch (Forbidden) {
            // Expected.
        }
        $this->assertNotContains('tx-start', $timeline, 'Transaction must NEVER open when any user fails ACL pre-check.');
        $this->assertNotContains('sub-delete', $timeline);
        $this->assertNotContains('sub-mass-insert:2', $timeline);

        // 2. Success case: ALL reads & ACL checks strictly precede tx-start; ONLY subscription writes occur inside tx!
        $timeline = [];
        $followerService->linkMultiple(CaseObj::ENTITY_TYPE, 'case-1', ['internal-ok', 'portal-second-ok']);

        $txStartIdx = array_search('tx-start', $timeline, true);
        $txEndIdx = array_search('tx-end', $timeline, true);
        $this->assertIsInt($txStartIdx);
        $this->assertIsInt($txEndIdx);
        $insideTx = array_slice($timeline, $txStartIdx + 1, $txEndIdx - $txStartIdx - 1);
        $beforeTx = array_slice($timeline, 0, $txStartIdx);

        $this->assertContains('user-load', $beforeTx);
        $this->assertContains('internal-acl-check', $beforeTx);
        $this->assertContains('portal-link-query', $beforeTx);
        $this->assertContains('portal-load', $beforeTx);
        $this->assertContains('portal-acl-check', $beforeTx);
        $this->assertSame(['sub-select', 'sub-mass-insert:2'], $insideTx);

        // 3. Unlink case: user-load happens BEFORE tx-start; ONLY chunked sub-delete happens inside tx!
        $timeline = [];
        $followerService->unlinkMultiple(CaseObj::ENTITY_TYPE, 'case-1', ['internal-ok', 'portal-second-ok']);
        $this->assertSame(['user-load', 'tx-start', 'sub-delete', 'tx-end'], $timeline);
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

        $subscriptionRows = [];
        $index = 1;
        $subIdByUserId = [];
        foreach (array_keys($usersById) as $uid) {
            $subId = sprintf('sub-%04d', $index++);
            $subIdByUserId[$uid] = $subId;
            $subscriptionRows[] = ['id' => $subId, 'userId' => $uid];
        }
        // Include a corrupt subscription row with empty userId; batch DELETE must clean it too!
        $subscriptionRows[] = ['id' => 'sub-corrupt-empty', 'userId' => ''];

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

        $subSth = $this->createScalarFetchStatement($subscriptionRows);
        $linkSth = $this->createMock(PDOStatement::class);
        $linkSth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn([
            ['userId' => 'portal-ok', 'portalId' => 'portal-1'],
            ['userId' => 'portal-denied', 'portalId' => 'portal-1'],
        ]);
        $linkSth->expects($this->once())->method('closeCursor')->willReturn(true);

        $deletedSubscriptionIds = [];
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')
            ->willReturnCallback(function (Query $query) use ($subSth, $linkSth, &$deletedSubscriptionIds): PDOStatement {
                if ($query instanceof Delete) {
                    $ids = $query->getRaw()['whereClause'][Attribute::ID] ?? [];
                    $this->assertIsArray($ids);
                    foreach ($ids as $id) {
                        $deletedSubscriptionIds[] = $id;
                    }

                    return $this->createMock(PDOStatement::class);
                }

                $this->assertInstanceOf(Select::class, $query);
                $raw = $query->getRaw();
                if (($raw['from'] ?? null) === StreamSubscription::ENTITY_TYPE) {
                    $this->assertSame([Attribute::ID, 'userId'], $raw['select'] ?? null);
                    $this->assertSame(
                        [
                            'entityType' => CaseObj::ENTITY_TYPE,
                            'entityId' => 'case-1',
                        ],
                        $raw['whereClause'] ?? null,
                    );

                    return $subSth;
                }

                $this->assertSame(Portal::ENTITY_TYPE, $raw['from'] ?? null);

                return $linkSth;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')
            ->with(CaseObj::ENTITY_TYPE, 'case-1')
            ->willReturn($case);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($userRepo, $portalRepo): RDBRepository {
                $this->assertNotSame(StreamSubscription::class, $className);

                return match ($className) {
                    User::class => $userRepo,
                    Portal::class => $portalRepo,
                    default => $this->createMock(RDBRepository::class),
                };
            });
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

        $subSth = $this->createScalarFetchStatement([
            ['id' => 'sub-0001', 'userId' => 'system-user'],
            ['id' => 'sub-0002', 'userId' => 'internal-ok'],
        ]);

        $userBuilder = $this->createMock(RDBSelectBuilder::class);
        $userBuilder->method('find')
            ->willReturn(new EntityCollection([$systemUser, $internalAllowed], User::ENTITY_TYPE));

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')
            ->with([Attribute::ID => ['system-user', 'internal-ok']])
            ->willReturn($userBuilder);

        $deletedIds = [];
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use ($subSth, &$deletedIds): PDOStatement {
                if ($query instanceof Select) {
                    $this->assertSame(StreamSubscription::ENTITY_TYPE, $query->getRaw()['from'] ?? null);

                    return $subSth;
                }

                $this->assertInstanceOf(Delete::class, $query);
                $ids = $query->getRaw()['whereClause'][Attribute::ID] ?? [];
                $this->assertIsArray($ids);
                $deletedIds = $ids;

                return $this->createMock(PDOStatement::class);
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($userRepo): RDBRepository {
                $this->assertNotSame(StreamSubscription::class, $className);

                return $userRepo;
            });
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

        $allSubscriptionRows = [];
        for ($i = 1; $i <= ControlFollowers::CHUNK_SIZE; $i++) {
            $allSubscriptionRows[] = ['id' => sprintf('sub-%04d', $i), 'userId' => 'ok-user'];
        }
        $allSubscriptionRows[] = ['id' => sprintf('sub-%04d', ControlFollowers::CHUNK_SIZE + 1), 'userId' => 'revoked-user'];

        $subSth = $this->createScalarFetchStatement($allSubscriptionRows);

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
        $queryExecutor->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function (Query $query) use ($subSth, &$deletedChunk2Ids): PDOStatement {
                if ($query instanceof Select) {
                    $raw = $query->getRaw();
                    $this->assertSame(StreamSubscription::ENTITY_TYPE, $raw['from'] ?? null);
                    $this->assertSame([Attribute::ID, 'userId'], $raw['select'] ?? null);
                    $this->assertArrayNotHasKey('order', $raw);
                    $this->assertArrayNotHasKey('limit', $raw);

                    return $subSth;
                }

                $this->assertInstanceOf(Delete::class, $query);
                $ids = $query->getRaw()['whereClause'][Attribute::ID] ?? [];
                $this->assertIsArray($ids);
                $deletedChunk2Ids = $ids;

                return $this->createMock(PDOStatement::class);
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($userRepo): RDBRepository {
                $this->assertNotSame(StreamSubscription::class, $className);

                return $userRepo;
            });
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

        $subSth = $this->createScalarFetchStatement([
            ['id' => 'sub-1', 'userId' => 'portal-multi-ok'],
            ['id' => 'sub-2', 'userId' => 'portal-inactive-only'],
            ['id' => 'sub-3', 'userId' => 'portal-zero-active'],
        ]);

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
        $linkSth->expects($this->once())->method('closeCursor')->willReturn(true);

        $deletedIds = [];
        $capturedSubscriptionSelect = null;
        $capturedPortalLinkSelect = null;
        $portalLinkQueriesExecuted = 0;
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')
            ->willReturnCallback(function (Query $query) use (
                $subSth,
                $linkSth,
                &$deletedIds,
                &$capturedSubscriptionSelect,
                &$capturedPortalLinkSelect,
                &$portalLinkQueriesExecuted,
            ): PDOStatement {
                if ($query instanceof Select) {
                    $raw = $query->getRaw();

                    if (($raw['from'] ?? null) === StreamSubscription::ENTITY_TYPE) {
                        $capturedSubscriptionSelect = $query;

                        return $subSth;
                    }

                    $portalLinkQueriesExecuted++;
                    $capturedPortalLinkSelect = $query;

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
            ->willReturnCallback(function (string $className) use ($userRepo, $portalRepo): RDBRepository {
                $this->assertNotSame(StreamSubscription::class, $className);

                return match ($className) {
                    User::class => $userRepo,
                    Portal::class => $portalRepo,
                    default => $this->createMock(RDBRepository::class),
                };
            });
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

        $this->assertSame(1, $portalLinkQueriesExecuted, 'Portal links must be batch-prefetched in 1 query per chunk.');
        $this->assertInstanceOf(Select::class, $capturedPortalLinkSelect);
        $this->assertInstanceOf(Select::class, $capturedSubscriptionSelect);

        // Verify exact PortalUser JOIN, SELECT aliases, and WHERE clause!
        $portalRaw = $capturedPortalLinkSelect->getRaw();
        $this->assertSame(Portal::ENTITY_TYPE, $portalRaw['from'] ?? null);
        $this->assertSame(
            [
                ['portalUser.userId', 'userId'],
                [Attribute::ID, 'portalId'],
            ],
            $portalRaw['select'] ?? null,
        );
        $this->assertSame(
            [
                [
                    'PortalUser',
                    'portalUser',
                    [
                        'portalUser.portalId:' => Attribute::ID,
                        'portalUser.deleted' => false,
                    ],
                    ['type' => null],
                ],
            ],
            $portalRaw['joins'] ?? null,
        );
        $this->assertSame(
            [
                'portalUser.userId' => ['portal-multi-ok', 'portal-inactive-only', 'portal-zero-active'],
                'isActive' => true,
            ],
            $portalRaw['whereClause'] ?? null,
        );

        // Compile BOTH generated Select queries through real MysqlQueryComposer and PostgresqlQueryComposer!
        ['mysql' => $mysqlComposer, 'pgsql' => $pgsqlComposer] = $this->createRealQueryComposers();

        $portalMysqlSql = $mysqlComposer->compose($capturedPortalLinkSelect);
        $this->assertSame(
            "SELECT portalUser.user_id AS `userId`, portal.id AS `portalId` FROM `portal` " .
            "JOIN `portal_user` AS `portalUser` ON portalUser.portal_id = portal.id AND portalUser.deleted = 0 " .
            "WHERE portalUser.user_id IN ('portal-multi-ok','portal-inactive-only','portal-zero-active') " .
            "AND portal.is_active = 1 AND portal.deleted = 0",
            $portalMysqlSql,
        );

        $portalPgsqlSql = $pgsqlComposer->compose($capturedPortalLinkSelect);
        $this->assertSame(
            'SELECT "portalUser"."user_id" AS "userId", "portal"."id" AS "portalId" FROM "portal" ' .
            'JOIN "portal_user" AS "portalUser" ON "portalUser"."portal_id" = "portal"."id" AND "portalUser"."deleted" = false ' .
            'WHERE "portalUser"."user_id" IN (\'portal-multi-ok\',\'portal-inactive-only\',\'portal-zero-active\') ' .
            'AND "portal"."is_active" = true AND "portal"."deleted" = false',
            $portalPgsqlSql,
        );

        $subMysqlSql = $mysqlComposer->compose($capturedSubscriptionSelect);
        $this->assertSame(
            "SELECT stream_subscription.id AS `id`, stream_subscription.user_id AS `userId` " .
            "FROM `stream_subscription` WHERE stream_subscription.entity_type = 'Case' " .
            "AND stream_subscription.entity_id = 'case-1'",
            $subMysqlSql,
        );

        $subPgsqlSql = $pgsqlComposer->compose($capturedSubscriptionSelect);
        $this->assertSame(
            'SELECT "stream_subscription"."id" AS "id", "stream_subscription"."user_id" AS "userId" ' .
            'FROM "stream_subscription" WHERE "stream_subscription"."entity_type" = \'Case\' ' .
            'AND "stream_subscription"."entity_id" = \'case-1\'',
            $subPgsqlSql,
        );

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

        $followedList = null;
        $skipAclFlag = null;
        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->once())
            ->method('checkUsersCanFollowEntity')
            ->with(
                $case,
                [$activeInternal, $internalDenied, $portalAllowed, $portalDenied, $portalOrphan]
            )
            ->willReturn([
                'internal-ok' => true,
                'internal-denied' => false,
                'portal-ok' => true,
                'portal-denied' => false,
                'portal-orphan' => false,
            ]);
        $streamService->method('checkIsFollowed')->willReturn(false);
        $streamService->expects($this->once())
            ->method('followEntityMass')
            ->willReturnCallback(function (Entity $e, array $userIds, bool $skipAclCheck = false) use ($case, &$followedList, &$skipAclFlag): void {
                $this->assertSame($case, $e);
                $followedList = $userIds;
                $skipAclFlag = $skipAclCheck;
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

        $this->assertTrue($skipAclFlag);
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

        $subSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $subSelectBuilder->method('select')->willReturnSelf();
        $subSelectBuilder->method('where')->willReturnSelf();
        $subSelectBuilder->method('findOne')->willReturn(null);
        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->method('select')->willReturn($subSelectBuilder);

        $existingSubSth = $this->createMock(PDOStatement::class);
        $existingSubSth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn([]);
        $existingSubSth->method('closeCursor')->willReturn(true);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturn($existingSubSth);

        $followedList = [];
        $mapper = $this->createMock(Mapper::class);
        $mapper->expects($this->once())
            ->method('massInsert')
            ->willReturnCallback(function (EntityCollection $collection) use (&$followedList): void {
                foreach ($collection as $sub) {
                    $followedList[] = $sub->get('userId');
                }
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getRDBRepository')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturn($subRepo);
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
                    ->willReturnCallback(static function (string $k) use (&$stored): mixed {
                        return $stored[$k] ?? null;
                    });

                return $sub;
            });

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityStream')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u === $userBoth || $u === $userStreamOnly);
        $aclManager->method('checkEntityRead')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u === $userBoth || $u === $userReadOnly);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->willReturn($aclManager);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Case.stream')->willReturn(true);

        $streamService = $this->createStreamService(
            entityManager: $entityManager,
            metadata: $metadata,
            userAclManagerProvider: $provider,
        );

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

        $subSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $subSelectBuilder->method('select')->willReturnSelf();
        $subSelectBuilder->method('where')->willReturnSelf();
        $subSelectBuilder->method('findOne')->willReturn(null);
        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->method('select')->willReturn($subSelectBuilder);

        $existingSubSth = $this->createMock(PDOStatement::class);
        $existingSubSth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn([]);
        $existingSubSth->method('closeCursor')->willReturn(true);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')->willReturn($existingSubSth);

        $followedList = [];
        $mapper = $this->createMock(Mapper::class);
        $mapper->expects($this->once())
            ->method('massInsert')
            ->willReturnCallback(function (EntityCollection $collection) use (&$followedList): void {
                foreach ($collection as $sub) {
                    $followedList[] = $sub->get('userId');
                }
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getRDBRepository')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturn($subRepo);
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
                    ->willReturnCallback(static function (string $k) use (&$stored): mixed {
                        return $stored[$k] ?? null;
                    });

                return $sub;
            });

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityStream')->with($internalOk, $case)->willReturn(true);
        $aclManager->method('checkEntityRead')->with($internalOk, $case)->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->expects($this->once())
            ->method('get')
            ->with($internalOk)
            ->willReturn($aclManager);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Case.stream')->willReturn(true);

        $streamService = $this->createStreamService(
            entityManager: $entityManager,
            metadata: $metadata,
            userAclManagerProvider: $provider,
        );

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
        $streamService->expects($this->never())->method('checkUsersCanFollowEntity');
        $streamService->expects($this->never())->method('followEntityMass');

        $notificationService = $this->createMock(NotificationService::class);
        $notificationService->expects($this->never())->method('notifyAboutNote');

        $job = new AutoFollow(
            $streamService,
            $notificationService,
            $entityManager,
        );

        $job->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => 'case-1',
            'userIdList' => ['', null, 42, false],
        ]));
    }

    public function testAutoFollowExcludesInactivePortalUsersFromFollowAndNotificationsAndAllowsSecondActivePortal(): void
    {
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-af-portal');
        $note = $this->createNoteWithData(Note::TYPE_CREATE, CaseObj::ENTITY_TYPE, (object) []);

        $internalOk = $this->createUserMock('internal-ok', isPortal: false, isActive: true);
        $portalInactiveOnly = $this->createUserMock('portal-inactive-only', isPortal: true, isActive: true);
        $portalSecondActiveOk = $this->createUserMock('portal-second-active-ok', isPortal: true, isActive: true);
        $portalDeniedActive = $this->createUserMock('portal-denied-active', isPortal: true, isActive: true);

        $portalActiveA = $this->createPortalMock('portal-active-a', isActive: true);
        $portalActiveB = $this->createPortalMock('portal-active-b', isActive: true);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())
            ->method('where')
            ->with([
                Attribute::ID => [
                    'internal-ok',
                    'portal-inactive-only',
                    'portal-second-active-ok',
                    'portal-denied-active',
                ],
                User::ATTR_IS_ACTIVE => true,
            ])
            ->willReturnCallback(function () use (
                $internalOk,
                $portalInactiveOnly,
                $portalSecondActiveOk,
                $portalDeniedActive,
            ): RDBSelectBuilder {
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('find')->willReturn(new EntityCollection(
                    [$internalOk, $portalInactiveOnly, $portalSecondActiveOk, $portalDeniedActive],
                    User::ENTITY_TYPE
                ));

                return $builder;
            });

        $portalSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $portalSelectBuilder->method('find')->willReturn(new EntityCollection(
            [$portalActiveA, $portalActiveB],
            Portal::ENTITY_TYPE
        ));
        $portalRepo = $this->createMock(RDBRepository::class);
        $portalRepo->method('where')->willReturn($portalSelectBuilder);

        $noteSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $noteSelectBuilder->method('order')->with('number')->willReturnSelf();
        $noteSelectBuilder->method('find')->willReturn(new EntityCollection([$note], Note::ENTITY_TYPE));
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('where')
            ->with([
                'parentType' => CaseObj::ENTITY_TYPE,
                'parentId' => 'case-af-portal',
            ])
            ->willReturn($noteSelectBuilder);

        $subSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $subSelectBuilder->method('select')->willReturnSelf();
        $subSelectBuilder->method('where')->willReturnSelf();
        $subSelectBuilder->method('findOne')->willReturn(null);
        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->method('select')->willReturn($subSelectBuilder);

        $linkSth = $this->createMock(PDOStatement::class);
        $linkSth->method('fetchAll')
            ->with(PDO::FETCH_ASSOC)
            ->willReturn([
                // portal-inactive-only has ZERO active portals (its only portal is inactive).
                // portal-second-active-ok has portal-active-a (denies) and portal-active-b (allows).
                ['userId' => 'portal-second-active-ok', 'portalId' => 'portal-active-a'],
                ['userId' => 'portal-second-active-ok', 'portalId' => 'portal-active-b'],
                // portal-denied-active only has portal-active-a (denies).
                ['userId' => 'portal-denied-active', 'portalId' => 'portal-active-a'],
            ]);
        $linkSth->method('closeCursor')->willReturn(true);

        $existingSubSth = $this->createMock(PDOStatement::class);
        $existingSubSth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn([]);
        $existingSubSth->method('closeCursor')->willReturn(true);

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')
            ->willReturnCallback(function (Query $query) use ($linkSth, $existingSubSth): PDOStatement {
                if ($query instanceof Select) {
                    $from = $query->getRaw()['from'] ?? null;
                    if ($from === Portal::ENTITY_TYPE) {
                        return $linkSth;
                    }
                    if ($from === StreamSubscription::ENTITY_TYPE) {
                        return $existingSubSth;
                    }
                }

                return $this->createMock(PDOStatement::class);
            });

        $followedUserIds = [];
        $mapper = $this->createMock(Mapper::class);
        $mapper->expects($this->once())
            ->method('massInsert')
            ->willReturnCallback(function (EntityCollection $collection) use (&$followedUserIds): void {
                foreach ($collection as $sub) {
                    $followedUserIds[] = $sub->get('userId');
                }
            });

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $em->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-af-portal')->willReturn($case);
        $em->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Portal::class, $portalRepo],
                [Note::class, $noteRepo],
            ]);
        $em->method('getRDBRepository')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturn($subRepo);
        $em->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em->method('getQueryExecutor')->willReturn($queryExecutor);
        $em->method('getMapper')->willReturn($mapper);
        $em->method('getNewEntity')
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
                    ->willReturnCallback(static function (string $k) use (&$stored): mixed {
                        return $stored[$k] ?? null;
                    });

                return $sub;
            });

        $internalAcl = $this->createMock(AclManager::class);
        $internalAcl->method('checkEntityStream')->with($internalOk, $case)->willReturn(true);
        $internalAcl->method('checkEntityRead')->with($internalOk, $case)->willReturn(true);

        $inactivePortalAcl = $this->createMock(PortalAclManager::class);
        $inactivePortalAcl->method('checkEntityStream')->willReturn(true);
        $inactivePortalAcl->method('checkEntityRead')->willReturn(true);

        $aclPortalA = $this->createMock(PortalAclManager::class);
        $aclPortalA->method('checkEntityStream')->willReturn(false);
        $aclPortalA->method('checkEntityRead')->willReturn(false);

        $aclPortalB = $this->createMock(PortalAclManager::class);
        $aclPortalB->method('checkEntityStream')->with($portalSecondActiveOk, $case)->willReturn(true);
        $aclPortalB->method('checkEntityRead')->with($portalSecondActiveOk, $case)->willReturn(true);

        // Simulate UserAclManagerProvider returning inactive portal ACL for portal-inactive-only and Portal A for portal-second-active-ok
        // (the exact mismatch that previously leaked notifications to portal-inactive-only and dropped portal-second-active-ok!).
        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')
            ->willReturnCallback(static function (User $u) use (
                $internalAcl,
                $portalInactiveOnly,
                $inactivePortalAcl,
                $aclPortalA,
            ): AclManager {
                if (!$u->isPortal()) {
                    return $internalAcl;
                }

                return $u === $portalInactiveOnly ? $inactivePortalAcl : $aclPortalA;
            });

        $portalContainer = $this->createMock(PortalAclManagerContainer::class);
        $portalContainer->method('get')
            ->willReturnMap([
                [$portalActiveA, $aclPortalA],
                [$portalActiveB, $aclPortalB],
            ]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Case.stream')->willReturn(true);

        $realStreamService = $this->createStreamService(
            entityManager: $em,
            metadata: $metadata,
            userAclManagerProvider: $provider,
            portalAclManagerContainer: $portalContainer,
        );

        $notifiedUserIds = null;
        $notificationService = $this->createMock(NotificationService::class);
        $notificationService->expects($this->once())
            ->method('notifyAboutNote')
            ->willReturnCallback(function (array $userIds, Note $n) use ($note, &$notifiedUserIds): void {
                $this->assertSame($note, $n);
                $notifiedUserIds = $userIds;
            });

        $job = new AutoFollow(
            $realStreamService,
            $notificationService,
            $em,
        );

        $job->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => 'case-af-portal',
            'userIdList' => [
                'internal-ok',
                'portal-inactive-only',
                'portal-second-active-ok',
                'portal-denied-active',
            ],
        ]));

        $this->assertSame(['internal-ok', 'portal-second-active-ok'], $followedUserIds);
        $this->assertSame(['internal-ok', 'portal-second-active-ok'], $notifiedUserIds);
    }

    public function testNoteAccessControlHandlesSkipRebuildEntityLikeSettingsWithoutRdbQueryOrCrash(): void
    {
        $user = $this->createUserMock('user-1');

        $notes = [
            $this->createNoteWithData(
                type: Note::TYPE_EMAIL_RECEIVED,
                parentType: Account::ENTITY_TYPE,
                data: (object) [
                    'emailId' => 'e-set-1',
                    Note::DATA_ATTR_PERSON_TYPE => 'Settings',
                    Note::DATA_ATTR_PERSON_ID => '1',
                    Note::DATA_ATTR_PERSON_NAME => 'System Settings',
                ],
            ),
            $this->createNoteWithData(
                type: Note::TYPE_EMAIL_SENT,
                parentType: Account::ENTITY_TYPE,
                data: (object) [
                    'emailId' => 'e-set-2',
                    Note::DATA_ATTR_PERSON_TYPE => 'Settings',
                    Note::DATA_ATTR_PERSON_ID => '1',
                    Note::DATA_ATTR_PERSON_NAME => 'System Settings',
                ],
            ),
            $this->createNoteWithData(
                type: Note::TYPE_EMAIL_RECEIVED,
                parentType: Account::ENTITY_TYPE,
                data: (object) [
                    'emailId' => 'e-set-3',
                    Note::DATA_ATTR_PERSON_TYPE => 'Settings',
                    Note::DATA_ATTR_PERSON_ID => '2',
                    Note::DATA_ATTR_PERSON_NAME => 'Other Settings',
                ],
            ),
        ];

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')
            ->with($user, 'Settings', Table::ACTION_READ)
            ->willReturn(true);
        $aclManager->method('checkReadAll')
            ->with($user, 'Settings')
            ->willReturn(false);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        // Settings uses Database/RDBRepository subclass, has skipRebuild=true, and getById() throws RuntimeException.
        $settingsRepo = $this->createMock(RDBRepository::class);
        $settingsRepo->expects($this->never())->method('clone');

        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')
            ->with('Settings')
            ->willReturn(EntityDefs::fromRaw(['skipRebuild' => true], 'Settings'));

        $getEntityByIdCalls = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with('Settings')->willReturn(true);
        $entityManager->method('getRepository')->with('Settings')->willReturn($settingsRepo);
        $entityManager->expects($this->never())->method('getRDBRepository');
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('getEntityById')
            ->willReturnCallback(function (string $type, string $id) use (&$getEntityByIdCalls): ?Entity {
                $getEntityByIdCalls[] = [$type, $id];

                throw new RuntimeException('No supported.');
            });

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        // 1. applyList() must NOT query RDB table, must NOT throw, and must cache fallback once per distinct ID.
        $control->applyList($notes, $user);

        foreach ($notes as $note) {
            $data = $note->getData();
            $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_TYPE));
            $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_ID));
            $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_NAME));
        }

        $this->assertSame([['Settings', '1'], ['Settings', '2']], $getEntityByIdCalls);

        // 2. Single apply() must also skip RDB withDeleted() and catch RuntimeException from getEntityById().
        $singleNote = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'e-set-single',
                Note::DATA_ATTR_PERSON_TYPE => 'Settings',
                Note::DATA_ATTR_PERSON_ID => '1',
                Note::DATA_ATTR_PERSON_NAME => 'System Settings',
            ],
        );

        $control->apply($singleNote, $user);
        $this->assertFalse(property_exists($singleNote->getData(), Note::DATA_ATTR_PERSON_NAME));
    }

    public function testNoteAccessControlHandlesNonRdbRepositoryLikePreferencesWithoutRdbQueryOrRepeatedLookups(): void
    {
        $user = $this->createUserMock('user-1');
        $pref1 = $this->createEntityMock('Preferences', 'pref-1');
        $pref2 = $this->createEntityMock('Preferences', 'pref-2');

        $notes = [
            $this->createNoteWithData(
                type: Note::TYPE_EMAIL_RECEIVED,
                parentType: Account::ENTITY_TYPE,
                data: (object) [
                    'emailId' => 'e-pref-1',
                    Note::DATA_ATTR_PERSON_TYPE => 'Preferences',
                    Note::DATA_ATTR_PERSON_ID => 'pref-1',
                    Note::DATA_ATTR_PERSON_NAME => 'Pref One',
                ],
            ),
            $this->createNoteWithData(
                type: Note::TYPE_EMAIL_SENT,
                parentType: Account::ENTITY_TYPE,
                data: (object) [
                    'emailId' => 'e-pref-2',
                    Note::DATA_ATTR_PERSON_TYPE => 'Preferences',
                    Note::DATA_ATTR_PERSON_ID => 'pref-1',
                    Note::DATA_ATTR_PERSON_NAME => 'Pref One',
                ],
            ),
            $this->createNoteWithData(
                type: Note::TYPE_EMAIL_RECEIVED,
                parentType: Account::ENTITY_TYPE,
                data: (object) [
                    'emailId' => 'e-pref-3',
                    Note::DATA_ATTR_PERSON_TYPE => 'Preferences',
                    Note::DATA_ATTR_PERSON_ID => 'pref-2',
                    Note::DATA_ATTR_PERSON_NAME => 'Pref Two',
                ],
            ),
        ];

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')
            ->willReturnCallback(
                fn (User $u, string|Entity $subject, ?string $action): bool =>
                    $action === Table::ACTION_READ && ($subject === 'Preferences' || $subject === $pref1)
            );
        $aclManager->method('checkField')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        // Non-RDB Repository (implements Repository, NOT RDBRepository).
        $nonRdbRepo = $this->createMock(Repository::class);
        $defs = $this->createMock(Defs::class);
        $defs->method('tryGetEntity')->with('Preferences')->willReturn(EntityDefs::fromRaw([], 'Preferences'));

        $getEntityByIdCalls = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with('Preferences')->willReturn(true);
        $entityManager->method('getRepository')->with('Preferences')->willReturn($nonRdbRepo);
        $entityManager->expects($this->never())->method('getRDBRepository');
        $entityManager->method('getDefs')->willReturn($defs);
        $entityManager->method('getEntityById')
            ->willReturnCallback(function (string $type, string $id) use ($pref1, $pref2, &$getEntityByIdCalls): ?Entity {
                $getEntityByIdCalls[] = [$type, $id];

                return match ($id) {
                    'pref-1' => $pref1,
                    'pref-2' => $pref2,
                    default => null,
                };
            });

        $control = new NoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        $control->applyList($notes, $user);

        // Prefetch must cache fallback getEntityById once per distinct ID (2 calls for 3 notes, zero repeated lookups in applyEmail).
        $this->assertSame([['Preferences', 'pref-1'], ['Preferences', 'pref-2']], $getEntityByIdCalls);
        $this->assertSame('Pref One', $notes[0]->getData()->{Note::DATA_ATTR_PERSON_NAME} ?? null);
        $this->assertSame('Pref One', $notes[1]->getData()->{Note::DATA_ATTR_PERSON_NAME} ?? null);
        $this->assertFalse(property_exists($notes[2]->getData(), Note::DATA_ATTR_PERSON_NAME));
    }

    public function testServiceExposesActiveMultiPortalCheckAndMassUnfollowApi(): void
    {
        $ref = new ReflectionClass(Service::class);
        $this->assertTrue($ref->hasMethod('checkUsersCanFollowEntity'), 'Service must expose checkUsersCanFollowEntity().');
        $this->assertTrue($ref->hasMethod('unfollowEntityMass'), 'Service must expose unfollowEntityMass().');

        $ctorParams = $ref->getConstructor()?->getParameters() ?? [];
        $paramTypes = array_map(
            static fn (\ReflectionParameter $p): string => (string) $p->getType(),
            $ctorParams,
        );
        $this->assertContains(
            PortalAclManagerContainer::class,
            $paramTypes,
            'Service constructor must inject PortalAclManagerContainer for multi-portal parity.',
        );
    }

    public function testFollowerRecordServiceLinkMultiplePreChecksAllAclBeforeOpeningTransaction(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $userOk = $this->createUserMock('user-ok', isPortal: false, isActive: true, userName: 'alice.ok');
        $userDenied = $this->createUserMock('user-denied', isPortal: false, isActive: true, userName: 'bob.denied');

        $userSelect = $this->createMock(RDBSelectBuilder::class);
        $userSelect->method('find')->willReturn(new EntityCollection([$userOk, $userDenied], User::ENTITY_TYPE));
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->with([Attribute::ID => ['user-ok', 'user-denied']])->willReturn($userSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->never())->method('run');

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $em->method('getTransactionManager')->willReturn($txManager);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('checkUserPermission')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with(['scopes', Account::ENTITY_TYPE, 'stream'])->willReturn(true);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->once())
            ->method('checkUsersCanFollowEntity')
            ->with($account, [$userOk, $userDenied])
            ->willReturn(['user-ok' => true, 'user-denied' => false]);
        $streamService->expects($this->never())->method('followEntity');
        $streamService->expects($this->never())->method('followEntityMass');

        $service = new FollowerRecordService($em, $this->createUserMock('caller-1'), $acl, $metadata, $streamService);

        try {
            $service->linkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-ok', 'user-denied']);
            $this->fail('Expected Forbidden when user-denied fails checkUsersCanFollowEntity.');
        } catch (Forbidden $e) {
            $body = $e->getBody();
            $this->assertIsString($body);
            $this->assertStringContainsString('bob.denied', $body);
            $this->assertStringNotContainsString('alice.ok', $body);
        }
    }

    public function testFollowerRecordServiceUnlinkMultipleRunsInsideTransaction(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $user1 = $this->createUserMock('user-1', isPortal: false, isActive: true);
        $user2 = $this->createUserMock('user-2', isPortal: false, isActive: false);

        $userSelect = $this->createMock(RDBSelectBuilder::class);
        $userSelect->method('find')->willReturn(new EntityCollection([$user1, $user2], User::ENTITY_TYPE));
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->with([Attribute::ID => ['user-1', 'user-2']])->willReturn($userSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-1')->willReturn($account);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $em->method('getTransactionManager')->willReturn($txManager);

        $acl = $this->createMock(Acl::class);
        $acl->method('check')->willReturn(true);
        $acl->method('checkUserPermission')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with(['scopes', Account::ENTITY_TYPE, 'stream'])->willReturn(true);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->never())->method('unfollowEntity');
        $streamService->expects($this->once())
            ->method('unfollowEntityMass')
            ->with($account, ['user-1', 'user-2']);

        $service = new FollowerRecordService($em, $this->createUserMock('caller-1'), $acl, $metadata, $streamService);
        $service->unlinkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-1', 'user-2']);
    }

    public function testControlFollowersUsesRawScalarQueryWithoutStreamSubscriptionEntitiesAndChunksMissingPortals(): void
    {
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-chunk-portals');
        $portalUser = $this->createUserMock('portal-u1', isPortal: true, isActive: true);
        $revokedUser = $this->createUserMock('revoked-u2', isPortal: false, isActive: false);

        $userBuilder = $this->createMock(RDBSelectBuilder::class);
        $userBuilder->method('find')->willReturn(new EntityCollection([$portalUser, $revokedUser], User::ENTITY_TYPE));
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')->with([Attribute::ID => ['portal-u1', 'revoked-u2']])->willReturn($userBuilder);

        $portalLinkRows = [];
        $allPortals = [];
        for ($i = 1; $i <= 205; $i++) {
            $pid = sprintf('portal-%03d', $i);
            $portalLinkRows[] = ['userId' => 'portal-u1', 'portalId' => $pid];
            $allPortals[$pid] = $this->createPortalMock($pid, isActive: true);
        }

        $portalChunkSizes = [];
        $portalRepo = $this->createMock(RDBRepository::class);
        $portalRepo->expects($this->exactly(2))
            ->method('where')
            ->willReturnCallback(function (array $where) use (&$portalChunkSizes, $allPortals): RDBSelectBuilder {
                $ids = $where[Attribute::ID] ?? [];
                $this->assertIsArray($ids);
                $portalChunkSizes[] = count($ids);

                $matched = [];
                foreach ($ids as $id) {
                    if (is_string($id) && isset($allPortals[$id])) {
                        $matched[] = $allPortals[$id];
                    }
                }

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('find')->willReturn(new EntityCollection($matched, Portal::ENTITY_TYPE));

                return $builder;
            });

        $subRows = [
            ['id' => 1001, 'userId' => 'portal-u1'],
            ['id' => 1002, 'userId' => 'revoked-u2'],
        ];
        $subIdx = 0;
        $subSth = $this->createMock(PDOStatement::class);
        $subSth->method('fetch')
            ->with(PDO::FETCH_ASSOC)
            ->willReturnCallback(static function () use ($subRows, &$subIdx): array|false {
                return $subRows[$subIdx++] ?? false;
            });
        $subSth->expects($this->once())->method('closeCursor')->willReturn(true);

        $linkSth = $this->createMock(PDOStatement::class);
        $linkSth->method('fetchAll')->with(PDO::FETCH_ASSOC)->willReturn($portalLinkRows);

        $deletedIds = [];
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')
            ->willReturnCallback(function (Query $query) use ($subSth, $linkSth, &$deletedIds): PDOStatement {
                if ($query instanceof Select) {
                    $from = $query->getRaw()['from'] ?? null;
                    if ($from === StreamSubscription::ENTITY_TYPE) {
                        return $subSth;
                    }
                    if ($from === Portal::ENTITY_TYPE) {
                        return $linkSth;
                    }
                }

                $this->assertInstanceOf(Delete::class, $query);
                $ids = $query->getRaw()['whereClause'][Attribute::ID] ?? [];
                $this->assertIsArray($ids);
                $deletedIds = array_merge($deletedIds, $ids);

                return $this->createMock(PDOStatement::class);
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-chunk-portals')->willReturn($case);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnCallback(function (string $className) use ($userRepo, $portalRepo): RDBRepository {
                $this->assertNotSame(
                    StreamSubscription::class,
                    $className,
                    'ControlFollowers must NOT hydrate StreamSubscription entities via RDBRepository.',
                );

                return match ($className) {
                    User::class => $userRepo,
                    Portal::class => $portalRepo,
                    default => $this->createMock(RDBRepository::class),
                };
            });
        $entityManager->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $entityManager->method('getQueryExecutor')->willReturn($queryExecutor);

        $portalAcl = $this->createMock(PortalAclManager::class);
        $portalAcl->method('checkEntityStream')->willReturn(true);
        $portalAcl->method('checkEntityRead')->willReturn(true);
        $portalContainer = $this->createMock(PortalAclManagerContainer::class);
        $portalContainer->method('get')->willReturn($portalAcl);

        $streamService = $this->createMock(Service::class);
        $streamService->method('checkIsEnabled')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $streamService->expects($this->never())->method('unfollowEntity');

        $job = new ControlFollowers(
            $streamService,
            $this->createMock(UserAclManagerProvider::class),
            $portalContainer,
            $entityManager,
        );

        $job->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => 'case-chunk-portals',
        ]));

        $this->assertSame([200, 5], $portalChunkSizes);
        $this->assertSame(['1002'], $deletedIds);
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
     * Configures `hasRepository()` and `getRepository($type)->clone($query)->find()/findOne()`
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
        $entityManager->expects($this->never())->method('getRDBRepository');
        $entityManager->method('hasRepository')
            ->willReturnCallback(fn (string $type): bool => array_key_exists($type, $entitiesByType));

        $entityManager->method('getRepository')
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

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function createScalarFetchStatement(array $rows): PDOStatement
    {
        $index = 0;
        $sth = $this->createMock(PDOStatement::class);
        $sth->method('fetch')
            ->with(PDO::FETCH_ASSOC)
            ->willReturnCallback(static function () use ($rows, &$index): array|false {
                return $rows[$index++] ?? false;
            });
        $sth->expects($this->once())->method('closeCursor')->willReturn(true);

        return $sth;
    }

    /**
     * @return array{mysql: MysqlQueryComposer, pgsql: PostgresqlQueryComposer}
     */
    private function createRealQueryComposers(): array
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('quote')
            ->willReturnCallback(
                static fn (string $value): string => "'" . str_replace("'", "''", $value) . "'"
            );

        $ormMetadataArray = [
            Portal::ENTITY_TYPE => [
                'attributes' => [
                    Attribute::ID => ['type' => Entity::ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                    'isActive' => ['type' => Entity::BOOL, 'default' => true],
                ],
                'relations' => [
                    'users' => [
                        'type' => Entity::MANY_MANY,
                        'entity' => User::ENTITY_TYPE,
                        'relationName' => 'portalUser',
                        'midKeys' => ['portalId', 'userId'],
                    ],
                ],
            ],
            'PortalUser' => [
                'attributes' => [
                    Attribute::ID => ['type' => Entity::ID],
                    'portalId' => ['type' => Entity::FOREIGN_ID],
                    'userId' => ['type' => Entity::FOREIGN_ID],
                    'deleted' => ['type' => Entity::BOOL, 'default' => false],
                ],
            ],
            StreamSubscription::ENTITY_TYPE => [
                'attributes' => [
                    Attribute::ID => ['type' => Entity::ID],
                    'entityType' => ['type' => Entity::VARCHAR],
                    'entityId' => ['type' => Entity::FOREIGN_ID],
                    'userId' => ['type' => Entity::FOREIGN_ID],
                ],
            ],
        ];

        $metadataProvider = $this->createMock(MetadataDataProvider::class);
        $metadataProvider->method('get')->willReturn($ormMetadataArray);
        $ormMetadata = new OrmMetadata($metadataProvider);

        $entityFactory = new class ($ormMetadata) implements EntityFactory {
            public function __construct(private OrmMetadata $metadata) {}

            public function create(string $entityType): Entity
            {
                return new BaseEntity($entityType, $this->metadata->get($entityType) ?? [], null);
            }

            public function setEntityManager(EntityManager $entityManager): void {}

            public function setValueAccessorFactory(ValueAccessorFactory $valueAccessorFactory): void {}
        };

        return [
            'mysql' => new MysqlQueryComposer($pdo, $entityFactory, $ormMetadata),
            'pgsql' => new PostgresqlQueryComposer($pdo, $entityFactory, $ormMetadata),
        ];
    }

    private function createUserMock(
        string $id,
        bool $isPortal = false,
        bool $isActive = true,
        bool $isSystem = false,
        bool $isEffectiveAdmin = false,
        ?string $userName = null,
    ): User {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('hasId')->willReturn(true);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('isActive')->willReturn($isActive);
        $user->method('isSystem')->willReturn($isSystem);
        $user->method('isEffectiveAdmin')->willReturn($isEffectiveAdmin);
        $user->method('getScopes')->willReturn(null);
        $user->method('getUserName')->willReturn($userName ?? $id);

        return $user;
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
        $streamService->expects($this->never())->method('checkUsersCanFollowEntity');
        $streamService->expects($this->never())->method('followEntityMass');

        $job = new AutoFollow(
            $streamService,
            $this->createMock(NotificationService::class),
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
        ?PortalAclManagerContainer $portalAclManagerContainer = null,
        ?User $user = null,
        ?ApplicationState $applicationState = null,
    ): Service {
        $systemUser = $this->createMock(SystemUser::class);
        $systemUser->method('getId')->willReturn('system');

        return new Service(
            entityManager: $entityManager ?? $this->createMock(EntityManager::class),
            config: $this->createMock(Config::class),
            user: $user ?? $this->createUserMock('current-user'),
            metadata: $metadata ?? $this->createMock(Metadata::class),
            aclManager: $aclManager ?? $this->createMock(AclManager::class),
            fieldUtil: $this->createMock(FieldUtil::class),
            selectBuilderFactory: $this->createMock(SelectBuilderFactory::class),
            userAclManagerProvider: $userAclManagerProvider ?? $this->createMock(UserAclManagerProvider::class),
            portalAclManagerContainer: $portalAclManagerContainer ?? $this->createMock(PortalAclManagerContainer::class),
            recordServiceContainer: $this->createMock(RecordServiceContainer::class),
            systemUser: $systemUser,
            assignmentHelper: $this->createMock(AssignmentHelper::class),
            objectMetadataProvider: $this->createMock(ObjectMetadataProvider::class),
            applicationState: $applicationState,
        );
    }
}
