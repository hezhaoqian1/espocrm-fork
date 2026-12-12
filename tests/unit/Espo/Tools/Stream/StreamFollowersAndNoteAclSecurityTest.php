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
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\InjectableFactory;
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
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Portal;
use Espo\Entities\StreamSubscription;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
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
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Repository\Repository;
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
use ReflectionClass;
use ReflectionNamedType;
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

        $control = $this->createNoteAccessControl(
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

        $control = $this->createNoteAccessControl(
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

        $control = $this->createNoteAccessControl(
            $provider,
            $metadata,
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertSame('stage', $data->field ?? null);
        $this->assertSame('Qualification', $data->value ?? null);
        $this->assertSame('primary', $data->style ?? null);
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

        $control = $this->createNoteAccessControl(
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

    public function testNoteAccessControlStatusRedactsValueAndStyleWhenExplicitStatusFieldForbidden(): void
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

        $control = $this->createNoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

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

        $control = $this->createNoteAccessControl(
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

        $control = $this->createNoteAccessControl(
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

        $control = $this->createNoteAccessControl(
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

        $control = $this->createNoteAccessControl(
            $provider,
            $metadata,
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertFalse(property_exists($data, Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_ASSIGNED_USERS));
        $this->assertNull($data->{Note::DATA_ATTR_STATUS_VALUE});
        $this->assertNull($data->statusStyle);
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

        $control = $this->createNoteAccessControl(
            $provider,
            $metadata,
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertNull($data->{Note::DATA_ATTR_STATUS_VALUE});
        $this->assertNull($data->statusStyle);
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

        $control = $this->createNoteAccessControl(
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
        $email = $this->createEntityMock(Email::ENTITY_TYPE, 'email-1');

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
        $aclManager->method('checkScope')
            ->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('tryCheck')
            ->willReturnCallback(
                fn (User $u, string|Entity $subject, ?string $action): bool =>
                    $subject === $email && $action === Table::ACTION_READ
            );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(Email::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getRepository')->with(Email::ENTITY_TYPE)->willReturn($rdbRepo);
        $entityManager->expects($this->once())
            ->method('getEntityById')
            ->with(Email::ENTITY_TYPE, 'email-1')
            ->willReturn($email);

        $control = $this->createNoteAccessControl(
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
        $email = $this->createEntityMock(Email::ENTITY_TYPE, 'email-1');
        $contact = $this->createEntityMock(Contact::ENTITY_TYPE, 'contact-secret');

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
        $aclManager->method('checkScope')
            ->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('tryCheck')
            ->willReturnCallback(function (User $u, string|Entity $subject, ?string $action) use ($email, $contact): bool {
                if ($subject === $email && $action === Table::ACTION_READ) {
                    return true;
                }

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

        $rdbRepo = $this->createMock(RDBRepository::class);
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getRepository')->willReturn($rdbRepo);
        $entityManager->method('getEntityById')
            ->willReturnMap([
                [Email::ENTITY_TYPE, 'email-1', $email],
                [Contact::ENTITY_TYPE, 'contact-secret', $contact],
            ]);

        $control = $this->createNoteAccessControl(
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
        $email = $this->createEntityMock(Email::ENTITY_TYPE, 'email-2');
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
        $portalAclManager->method('checkScope')
            ->with($portalUser, Email::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);
        $portalAclManager->method('checkField')->willReturn(true);
        $portalAclManager->method('tryCheck')
            ->willReturnCallback(function (User $u, string|Entity $subject, ?string $action) use ($email, $internalSender): bool {
                if ($subject === $email && $action === Table::ACTION_READ) {
                    return true;
                }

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

        $rdbRepo = $this->createMock(RDBRepository::class);
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getRepository')->willReturn($rdbRepo);
        $entityManager->method('getEntityById')
            ->willReturnMap([
                [Email::ENTITY_TYPE, 'email-2', $email],
                [User::ENTITY_TYPE, 'internal-1', $internalSender],
            ]);

        $control = $this->createNoteAccessControl(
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

    public function testNoteAccessControlEmailReceivedRedactsPersonWhenNameFieldForbidden(): void
    {
        $user = $this->createUserMock('user-1');
        $email = $this->createEntityMock(Email::ENTITY_TYPE, 'email-3');
        $contact = $this->createEntityMock(Contact::ENTITY_TYPE, 'contact-1');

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
        $aclManager->method('checkScope')
            ->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('checkField')
            ->willReturnCallback(
                fn (User $u, string $scope, string $field, string $action): bool =>
                    !($scope === Contact::ENTITY_TYPE && $field === Field::NAME && $action === Table::ACTION_READ)
            );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getRepository')->willReturn($rdbRepo);
        $entityManager->method('getEntityById')
            ->willReturnMap([
                [Email::ENTITY_TYPE, 'email-3', $email],
                [Contact::ENTITY_TYPE, 'contact-1', $contact],
            ]);

        $control = $this->createNoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertSame('email-3', $data->emailId ?? null);
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_TYPE));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_ID));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_NAME));
    }

    public function testNoteAccessControlEmailSentPreservesPersonWhenAllowed(): void
    {
        $user = $this->createUserMock('user-1');
        $email = $this->createEntityMock(Email::ENTITY_TYPE, 'email-4');
        $sender = $this->createEntityMock(User::ENTITY_TYPE, 'user-2');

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
        $aclManager->method('checkScope')
            ->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getRepository')->willReturn($rdbRepo);
        $entityManager->method('getEntityById')
            ->willReturnMap([
                [Email::ENTITY_TYPE, 'email-4', $email],
                [User::ENTITY_TYPE, 'user-2', $sender],
            ]);

        $control = $this->createNoteAccessControl(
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
        $email = $this->createEntityMock(Email::ENTITY_TYPE, 'email-5');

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
        $aclManager->method('checkScope')
            ->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getRepository')->willReturn($rdbRepo);
        $entityManager->method('getEntityById')
            ->willReturnMap([
                [Email::ENTITY_TYPE, 'email-5', $email],
                [Lead::ENTITY_TYPE, 'deleted-lead-1', null],
            ]);

        $control = $this->createNoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertSame('email-5', $data->emailId ?? null);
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

        $control = $this->createNoteAccessControl(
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
            ],
        );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willThrowException(new NotAvailable('Portal missing.'));

        $control = $this->createNoteAccessControl(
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

        $control = $this->createNoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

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

        $control = $this->createNoteAccessControl(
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
                Note::DATA_ATTR_STATUS_FIELD => 'status',
                Note::DATA_ATTR_STATUS_VALUE => 'Escalated',
                'statusStyle' => 'danger',
            ],
        );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willThrowException(new NotAvailable('Portal missing.'));

        $control = $this->createNoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $this->createMock(EntityManager::class),
        );

        $control->apply($note, $user);

        $data = $note->getData();

        $this->assertFalse(property_exists($data, Note::DATA_ATTR_ASSIGNED_USER_ID));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_ASSIGNED_USER_NAME));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_ASSIGNED_USERS));
        $this->assertNull($data->{Note::DATA_ATTR_STATUS_VALUE});
        $this->assertNull($data->statusStyle);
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

        $control = $this->createNoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        $control->apply($receivedNote, $user);
        $control->apply($sentNote, $user);

        foreach ([$receivedNote, $sentNote] as $note) {
            $data = $note->getData();
            $this->assertFalse(property_exists($data, 'emailId'));
            $this->assertFalse(property_exists($data, 'emailName'));
            $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_TYPE));
            $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_ID));
            $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_NAME));
        }
    }

    public function testNoteAccessControlEmailScrubsPersonWhenPersonEntityIdMissingOrEmpty(): void
    {
        $user = $this->createUserMock('user-1');
        $emailMissing = $this->createEntityMock(Email::ENTITY_TYPE, 'email-missing-id');
        $emailEmpty = $this->createEntityMock(Email::ENTITY_TYPE, 'email-empty-id');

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
        $aclManager->method('checkScope')
            ->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getRepository')->willReturn($rdbRepo);
        $entityManager->expects($this->exactly(2))
            ->method('getEntityById')
            ->willReturnCallback(function (string $type, string $id) use ($emailMissing, $emailEmpty): ?Entity {
                $this->assertSame(Email::ENTITY_TYPE, $type);

                return match ($id) {
                    'email-missing-id' => $emailMissing,
                    'email-empty-id' => $emailEmpty,
                    default => null,
                };
            });

        $control = $this->createNoteAccessControl(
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

    public function testNoteAccessControlSeparateApplyCallsDoNotRetainStaleVerdictsAfterAclRevocation(): void
    {
        $user = $this->createUserMock('user-1');
        $contact = $this->createEntityMock(Contact::ENTITY_TYPE, 'contact-1');

        // Separate apply() calls on the same NoteAccessControl singleton MUST NOT retain stale verdicts after ACL revocation.
        $allowedNow = true;
        $dynamicAcl = $this->createMock(AclManager::class);
        $dynamicAcl->method('checkScope')
            ->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);
        $dynamicAcl->method('getLevel')
            ->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(Table::LEVEL_ALL);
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

        $rdbRepo = $this->createMock(RDBRepository::class);
        $dynamicEm = $this->createMock(EntityManager::class);
        $dynamicEm->method('hasRepository')->with(Contact::ENTITY_TYPE)->willReturn(true);
        $dynamicEm->method('getRepository')->with(Contact::ENTITY_TYPE)->willReturn($rdbRepo);
        $dynamicEm->expects($this->exactly(2))
            ->method('getEntityById')
            ->with(Contact::ENTITY_TYPE, 'contact-1')
            ->willReturn($contact);

        $dynamicControl = $this->createNoteAccessControl($dynamicProvider, $this->createMock(Metadata::class), $dynamicEm);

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

    public function testServiceFollowEntityMassLoadsFullUserAndUsesUserAclManagerProviderWithLockedTx(): void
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

        $aclPortalDenied = $this->createMock(PortalAclManager::class);
        $aclPortalDenied->method('checkEntityStream')->willReturn(false);
        $aclPortalDenied->method('checkEntityRead')->willReturn(false);

        $aclPortalAllowed = $this->createMock(PortalAclManager::class);
        $aclPortalAllowed->method('checkEntityStream')->with($allowedPortalUser, $entity)->willReturn(true);
        $aclPortalAllowed->method('checkEntityRead')->with($allowedPortalUser, $entity)->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->willReturnCallback(
            static function (User $u) use ($allowedPortalUser, $orphanedPortalUser, $aclPortalAllowed, $aclPortalDenied): AclManager {
                if ($u === $orphanedPortalUser) {
                    throw new NotAvailable('No active portal.');
                }

                return $u === $allowedPortalUser ? $aclPortalAllowed : $aclPortalDenied;
            }
        );

        $caseLockSelect = $this->createMock(RDBSelectBuilder::class);
        $caseLockSelect->method('where')->willReturnSelf();
        $caseLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $caseLockSelect->method('findOne')->willReturn($entity);
        $caseRepo = $this->createMock(RDBRepository::class);
        $caseRepo->method('select')->willReturn($caseLockSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

        $capturedSubscriptions = null;
        $mapper = $this->createMock(Mapper::class);
        $mapper->expects($this->once())
            ->method('massInsert')
            ->willReturnCallback(function (EntityCollection $collection) use (&$capturedSubscriptions): void {
                $capturedSubscriptions = iterator_to_array($collection);
            });

        $deleteCount = 0;
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$deleteCount): PDOStatement {
                $this->assertInstanceOf(Delete::class, $query);
                $deleteCount++;

                return $this->createMock(PDOStatement::class);
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $entityManager->method('getRDBRepository')->with(CaseObj::ENTITY_TYPE)->willReturn($caseRepo);
        $entityManager->method('getTransactionManager')->willReturn($txManager);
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

        $this->assertSame(1, $deleteCount);
        $this->assertIsArray($capturedSubscriptions);
        $this->assertCount(1, $capturedSubscriptions);
        $this->assertSame('portal-ok', $capturedSubscriptions[0]->get('userId'));
    }

    public function testServiceFollowEntityUsesUserAclManagerProviderAndLocksEntity(): void
    {
        $entity = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');
        $portalOk = $this->createUserMock('portal-multi-ok', isPortal: true, isActive: true);
        $portalZeroActive = $this->createUserMock('portal-zero-active', isPortal: true, isActive: true);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('where')
            ->willReturnCallback(function (array $where) use ($portalOk, $portalZeroActive): RDBSelectBuilder {
                $uid = $where[Attribute::ID] ?? null;
                $user = match ($uid) {
                    'portal-multi-ok' => $portalOk,
                    'portal-zero-active' => $portalZeroActive,
                    default => null,
                };
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('findOne')->willReturn($user);

                return $builder;
            });

        $subSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $subSelectBuilder->method('select')->willReturnSelf();
        $subSelectBuilder->method('where')->willReturnSelf();
        $subSelectBuilder->method('findOne')->willReturn(null);
        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->method('select')->willReturn($subSelectBuilder);

        $caseLockSelect = $this->createMock(RDBSelectBuilder::class);
        $caseLockSelect->method('where')->willReturnSelf();
        $caseLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $caseLockSelect->method('findOne')->willReturn($entity);
        $caseRepo = $this->createMock(RDBRepository::class);
        $caseRepo->method('select')->willReturn($caseLockSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

        $createdUserIds = [];
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $entityManager->method('getRDBRepository')->willReturnMap([
            [StreamSubscription::ENTITY_TYPE, $subRepo],
            [CaseObj::ENTITY_TYPE, $caseRepo],
        ]);
        $entityManager->method('getTransactionManager')->willReturn($txManager);
        $entityManager->method('createEntity')
            ->willReturnCallback(function (string $type, array $data) use (&$createdUserIds): Entity {
                $this->assertSame(StreamSubscription::ENTITY_TYPE, $type);
                $createdUserIds[] = $data['userId'];

                return $this->createEntityMock($type, 'sub-new');
            });

        $aclPortalB = $this->createMock(PortalAclManager::class);
        $aclPortalB->method('check')
            ->willReturnCallback(static fn (User $u, Entity $e, string $action): bool => $u === $portalOk && $e === $entity);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->willReturnCallback(
            static function (User $u) use ($portalOk, $aclPortalB): AclManager {
                if ($u === $portalOk) {
                    return $aclPortalB;
                }

                throw new NotAvailable('No active portal.');
            }
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with('scopes.Case.stream')->willReturn(true);

        $service = $this->createStreamService(
            entityManager: $entityManager,
            metadata: $metadata,
            userAclManagerProvider: $provider,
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

    public function testServiceFollowEntityMassLocksEntityAndReplacesSubscriptionsInsideTransaction(): void
    {
        $entity = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $ids = [];
        for ($i = 1; $i <= 205; $i++) {
            $ids[] = sprintf('u-%03d', $i);
        }

        $accLockSelect = $this->createMock(RDBSelectBuilder::class);
        $accLockSelect->method('where')->willReturnSelf();
        $accLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $accLockSelect->method('findOne')->willReturn($entity);
        $accRepo = $this->createMock(RDBRepository::class);
        $accRepo->method('select')->willReturn($accLockSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

        $deletedCount = 0;
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Delete $delete) use (&$deletedCount): PDOStatement {
                $raw = $delete->getRaw();
                $this->assertSame(StreamSubscription::ENTITY_TYPE, $raw['from'] ?? null);
                $userIds = $raw['whereClause']['userId'] ?? [];
                $this->assertIsArray($userIds);
                $deletedCount = count($userIds);

                return $this->createMock(PDOStatement::class);
            });

        $insertedCount = 0;
        $mapper = $this->createMock(Mapper::class);
        $mapper->expects($this->once())
            ->method('massInsert')
            ->willReturnCallback(function (EntityCollection $c) use (&$insertedCount): void {
                $insertedCount = count($c);
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepository')->with(Account::ENTITY_TYPE)->willReturn($accRepo);
        $entityManager->method('getTransactionManager')->willReturn($txManager);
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

        $this->assertSame(205, $deletedCount);
        $this->assertSame(205, $insertedCount);
    }

    public function testServiceFollowEntityMassRejectsUserWithoutReadAccessEvenIfStreamAllowed(): void
    {
        $entity = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');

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
        $provider->method('get')->willReturn($aclManager);

        $caseLockSelect = $this->createMock(RDBSelectBuilder::class);
        $caseLockSelect->method('where')->willReturnSelf();
        $caseLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $caseLockSelect->method('findOne')->willReturn($entity);
        $caseRepo = $this->createMock(RDBRepository::class);
        $caseRepo->method('select')->willReturn($caseLockSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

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
            ->with($this->isInstanceOf(Delete::class))
            ->willReturn($this->createMock(PDOStatement::class));

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);
        $entityManager->method('getRDBRepository')
            ->with(CaseObj::ENTITY_TYPE)
            ->willReturn($caseRepo);
        $entityManager->method('getTransactionManager')->willReturn($txManager);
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
            ['user-both', 'user-stream-only', 'user-read-only', 'system', 'user-both', '']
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

    public function testServiceFollowEntityMassDeduplicatesDeletesAndMassInsertsUnderEntityLock(): void
    {
        $entity = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-diff');

        $accLockSelect = $this->createMock(RDBSelectBuilder::class);
        $accLockSelect->method('where')->willReturnSelf();
        $accLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $accLockSelect->method('findOne')->willReturn($entity);
        $accRepo = $this->createMock(RDBRepository::class);
        $accRepo->method('select')->willReturn($accLockSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query): PDOStatement {
                $this->assertInstanceOf(Delete::class, $query);
                $raw = $query->getRaw();
                $this->assertSame(StreamSubscription::ENTITY_TYPE, $raw['from'] ?? null);
                $this->assertSame(Account::ENTITY_TYPE, $raw['whereClause']['entityType'] ?? null);
                $this->assertSame('acc-diff', $raw['whereClause']['entityId'] ?? null);
                $this->assertSame(
                    ['u-existing-1', 'u-new-1', 'u-existing-2', 'u-new-2'],
                    $raw['whereClause']['userId'] ?? null
                );

                return $this->createMock(PDOStatement::class);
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
        $em->method('getRDBRepository')->with(Account::ENTITY_TYPE)->willReturn($accRepo);
        $em->method('getTransactionManager')->willReturn($txManager);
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

        $service->followEntityMass(
            $entity,
            ['u-existing-1', 'u-new-1', 'u-existing-2', 'u-new-2', 'u-new-1', ''],
            true
        );

        $this->assertSame(['u-existing-1', 'u-new-1', 'u-existing-2', 'u-new-2'], $insertedUserIds);

        // When locked entity was deleted concurrently, neither DELETE nor massInsert runs.
        $deletedLockSelect = $this->createMock(RDBSelectBuilder::class);
        $deletedLockSelect->method('where')->willReturnSelf();
        $deletedLockSelect->expects($this->once())->method('forUpdate')->willReturnSelf();
        $deletedLockSelect->method('findOne')->willReturn(null);
        $deletedRepo = $this->createMock(RDBRepository::class);
        $deletedRepo->method('select')->willReturn($deletedLockSelect);

        $txManager2 = $this->createMock(TransactionManager::class);
        $txManager2->expects($this->once())->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

        $queryExecutor2 = $this->createMock(QueryExecutor::class);
        $queryExecutor2->expects($this->never())->method('execute');

        $mapper2 = $this->createMock(Mapper::class);
        $mapper2->expects($this->never())->method('massInsert');

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getRDBRepository')->with(Account::ENTITY_TYPE)->willReturn($deletedRepo);
        $em2->method('getTransactionManager')->willReturn($txManager2);
        $em2->method('getQueryBuilder')->willReturn(new QueryBuilder());
        $em2->method('getQueryExecutor')->willReturn($queryExecutor2);
        $em2->method('getMapper')->willReturn($mapper2);
        $em2->method('getNewEntity')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturnCallback(fn (): Entity => $this->createMock(StreamSubscription::class));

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
        $entityManager->expects($this->never())->method('hasRepository');
        $entityManager->expects($this->never())->method('getRepository');
        $entityManager->expects($this->never())->method('getEntityById');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')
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

        $service = $this->createFollowerRecordService(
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
        $this->mockEntityManagerRdbLookup($entityManager, Account::ENTITY_TYPE, 'acc-1', $account);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')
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

        $service = $this->createFollowerRecordService(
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
        $this->mockEntityManagerRdbLookup($entityManager, Account::ENTITY_TYPE, 'acc-1', $account);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')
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

        $service = $this->createFollowerRecordService(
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
        $this->mockEntityManagerRdbLookup($entityManager, Account::ENTITY_TYPE, 'acc-1', $account);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')
            ->willReturnMap([
                [Account::ENTITY_TYPE, Table::ACTION_READ, true],
                [Account::ENTITY_TYPE, Table::ACTION_STREAM, true],
                [$account, Table::ACTION_READ, true],
                [$account, Table::ACTION_STREAM, true],
            ]);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->once())
            ->method('findEntityFollowers')
            ->with($account, $params)
            ->willReturn($expected);

        $service = $this->createFollowerRecordService(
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
        $entityManager->expects($this->never())->method('hasRepository');
        $entityManager->expects($this->never())->method('getRepository');
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')
            ->willReturnCallback(function (string|Entity $subject, ?string $action): bool {
                if ($subject === Account::ENTITY_TYPE && $action === Table::ACTION_EDIT) {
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
        $streamService->expects($this->never())->method('followEntity');
        $streamService->expects($this->never())->method('followEntityMass');

        $service = $this->createFollowerRecordService(
            $entityManager,
            $this->createUserMock('user-1'),
            $acl,
            $metadata,
            $streamService,
        );

        $this->expectException(Forbidden::class);

        $service->link(Account::ENTITY_TYPE, 'acc-1', 'user-2');
    }

    public function testFollowerRecordServiceLinkRejectsWhenEntityStreamForbidden(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $entityManager = $this->createMock(EntityManager::class);
        $this->mockEntityManagerRdbLookup($entityManager, Account::ENTITY_TYPE, 'acc-1', $account);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')
            ->willReturnCallback(function (string|Entity $subject, ?string $action) use ($account): bool {
                if ($subject === Account::ENTITY_TYPE) {
                    return true;
                }

                if ($subject === $account && $action === Table::ACTION_EDIT) {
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
        $streamService->expects($this->never())->method('followEntityMass');

        $service = $this->createFollowerRecordService(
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
        $entityManager->expects($this->never())->method('hasRepository');
        $entityManager->expects($this->never())->method('getRepository');
        $entityManager->expects($this->never())->method('getRDBRepositoryByClass');

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')
            ->willReturnCallback(function (string|Entity $subject, ?string $action): bool {
                if ($subject === Account::ENTITY_TYPE && $action === Table::ACTION_EDIT) {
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

        $service = $this->createFollowerRecordService(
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
        $this->mockEntityManagerRdbLookup($entityManager, Account::ENTITY_TYPE, 'acc-1', $account);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')
            ->willReturnCallback(function (string|Entity $subject, ?string $action) use ($account): bool {
                if ($subject === Account::ENTITY_TYPE) {
                    return true;
                }

                if ($subject === $account && $action === Table::ACTION_EDIT) {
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

        $service = $this->createFollowerRecordService(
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

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())
            ->method('getById')
            ->with('user-2')
            ->willReturn($targetUser);

        $entityManager = $this->createMock(EntityManager::class);
        $this->mockEntityManagerRdbLookup($entityManager, Account::ENTITY_TYPE, 'acc-1', $account, expectedCalls: 1);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')
            ->willReturnMap([
                [Account::ENTITY_TYPE, Table::ACTION_EDIT, true],
                [Account::ENTITY_TYPE, Table::ACTION_STREAM, true],
                [$account, Table::ACTION_EDIT, true],
                [$account, Table::ACTION_STREAM, true],
                [$targetUser, Table::ACTION_READ, true],
            ]);
        $acl->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_ALL],
                [Permission::PORTAL, Table::LEVEL_NO],
            ]);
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

        $service = $this->createFollowerRecordService(
            $entityManager,
            $this->createUserMock('user-1'),
            $acl,
            $metadata,
            $streamService,
        );

        $service->unlink(Account::ENTITY_TYPE, 'acc-1', 'user-2');
    }

    public function testFollowerRecordServiceLinkAndUnlinkRejectWhenEditOrTargetReadForbidden(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $targetUser = $this->createUserMock('user-2', isPortal: false, isActive: true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->never())->method('followEntity');
        $streamService->expects($this->never())->method('followEntityMass');
        $streamService->expects($this->never())->method('unfollowEntity');

        // 1. Scope EDIT=false, READ=true, STREAM=true -> Forbidden before repository lookup.
        $emNoLookup = $this->createMock(EntityManager::class);
        $emNoLookup->expects($this->never())->method('hasRepository');
        $emNoLookup->expects($this->never())->method('getRepository');

        $aclScopeNoEdit = $this->createMock(Acl::class);
        $aclScopeNoEdit->method('tryCheck')
            ->willReturnCallback(static fn (string|Entity $subject, ?string $action): bool => $action !== Table::ACTION_EDIT);

        $serviceScopeNoEdit = $this->createFollowerRecordService(
            $emNoLookup,
            $this->createUserMock('user-1'),
            $aclScopeNoEdit,
            $metadata,
            $streamService,
        );

        foreach (['link', 'unlink'] as $method) {
            try {
                $serviceScopeNoEdit->$method(Account::ENTITY_TYPE, 'acc-1', 'user-2');
                $this->fail("Expected Forbidden when scope EDIT denied in $method().");
            } catch (Forbidden) {
                // Expected.
            }
        }

        // 2. Scope all true, entity EDIT=false, READ=true, STREAM=true -> Forbidden.
        $emWithAccount = $this->createMock(EntityManager::class);
        $this->mockEntityManagerRdbLookup($emWithAccount, Account::ENTITY_TYPE, 'acc-1', $account);

        $aclEntityNoEdit = $this->createMock(Acl::class);
        $aclEntityNoEdit->method('tryCheck')
            ->willReturnCallback(
                static fn (string|Entity $subject, ?string $action): bool =>
                    !($subject === $account && $action === Table::ACTION_EDIT)
            );

        $serviceEntityNoEdit = $this->createFollowerRecordService(
            $emWithAccount,
            $this->createUserMock('user-1'),
            $aclEntityNoEdit,
            $metadata,
            $streamService,
        );

        foreach (['link', 'unlink'] as $method) {
            try {
                $serviceEntityNoEdit->$method(Account::ENTITY_TYPE, 'acc-1', 'user-2');
                $this->fail("Expected Forbidden when entity EDIT denied in $method().");
            } catch (Forbidden) {
                // Expected.
            }
        }

        // 3. Target User READ=false even if caller has EDIT+STREAM on Account -> Forbidden("No access to user.").
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('user-2')->willReturn($targetUser);

        $emWithUser = $this->createMock(EntityManager::class);
        $this->mockEntityManagerRdbLookup($emWithUser, Account::ENTITY_TYPE, 'acc-1', $account);
        $emWithUser->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);

        $aclNoTargetUserRead = $this->createMock(Acl::class);
        $aclNoTargetUserRead->method('tryCheck')
            ->willReturnCallback(
                static fn (string|Entity $subject, ?string $action): bool =>
                    !($subject === $targetUser && $action === Table::ACTION_READ)
            );
        $aclNoTargetUserRead->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_ALL],
                [Permission::PORTAL, Table::LEVEL_YES],
            ]);

        $serviceNoTargetUserRead = $this->createFollowerRecordService(
            $emWithUser,
            $this->createUserMock('user-1'),
            $aclNoTargetUserRead,
            $metadata,
            $streamService,
        );

        foreach (['link', 'unlink'] as $method) {
            try {
                $serviceNoTargetUserRead->$method(Account::ENTITY_TYPE, 'acc-1', 'user-2');
                $this->fail("Expected Forbidden when target User READ denied in $method().");
            } catch (Forbidden $e) {
                $this->assertSame('No access to user.', $e->getMessage());
            }
        }

        // 4. Target user has STREAM=true on Account, but READ=false on Account -> link rejects with Forbidden.
        $aclAllowAllCaller = $this->createMock(Acl::class);
        $aclAllowAllCaller->method('tryCheck')->willReturn(true);
        $aclAllowAllCaller->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_ALL],
                [Permission::PORTAL, Table::LEVEL_YES],
            ]);
        $aclAllowAllCaller->method('checkUserPermission')->willReturn(true);
        $aclAllowAllCaller->method('checkField')->willReturn(true);
        $aclAllowAllCaller->method('getScopeForbiddenAttributeList')->willReturn([]);

        $targetAclStreamOnly = $this->createMock(AclManager::class);
        $targetAclStreamOnly->method('tryCheck')
            ->willReturnCallback(
                static fn (User $u, string|Entity $s, ?string $action): bool =>
                    $s === $account && $action === Table::ACTION_STREAM
            );

        $providerStreamOnly = $this->createMock(UserAclManagerProvider::class);
        $providerStreamOnly->method('get')->with($targetUser)->willReturn($targetAclStreamOnly);

        $serviceTargetNoRead = $this->createFollowerRecordService(
            $emWithUser,
            $this->createUserMock('user-1'),
            $aclAllowAllCaller,
            $metadata,
            $streamService,
            $providerStreamOnly,
        );

        try {
            $serviceTargetNoRead->link(Account::ENTITY_TYPE, 'acc-1', 'user-2');
            $this->fail('Expected Forbidden when target user lacks entity READ access.');
        } catch (Forbidden) {
            // Expected.
        }

        $this->addToAssertionCount(5);
    }

    public function testFollowerRecordServiceUsesTryCheckAcrossFindLinkAndUnlink(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->never())->method('findEntityFollowers');
        $streamService->expects($this->never())->method('followEntity');
        $streamService->expects($this->never())->method('followEntityMass');
        $streamService->expects($this->never())->method('unfollowEntity');

        // 1. Scope tryCheck returns false (e.g. NotImplemented caught by tryCheck) -> Forbidden before DB lookup.
        $emScope = $this->createMock(EntityManager::class);
        $emScope->expects($this->never())->method('hasRepository');
        $emScope->expects($this->never())->method('getRepository');

        $aclScopeFalse = $this->createMock(Acl::class);
        $aclScopeFalse->expects($this->never())->method('check');
        $aclScopeFalse->method('tryCheck')->willReturn(false);

        $serviceScope = $this->createFollowerRecordService(
            $emScope,
            $this->createUserMock('user-1'),
            $aclScopeFalse,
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
                $this->fail("Expected Forbidden on scope tryCheck=false case #$idx.");
            } catch (Forbidden) {
                // Expected.
            }
        }

        // 2. Entity tryCheck returns false -> Forbidden, never calling throwing check().
        $emEntity = $this->createMock(EntityManager::class);
        $this->mockEntityManagerRdbLookup($emEntity, Account::ENTITY_TYPE, 'acc-1', $account);

        $aclEntityFalse = $this->createMock(Acl::class);
        $aclEntityFalse->expects($this->never())->method('check');
        $aclEntityFalse->method('tryCheck')
            ->willReturnCallback(static fn (string|Entity $subject): bool => !$subject instanceof Entity);

        $serviceEntity = $this->createFollowerRecordService(
            $emEntity,
            $this->createUserMock('user-1'),
            $aclEntityFalse,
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
                $this->fail("Expected Forbidden on entity tryCheck=false case #$idx.");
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

        $capturedDelete = null;
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedDelete): PDOStatement {
                $capturedDelete = $query;

                return $this->createMock(PDOStatement::class);
            });

        $entityManager = $this->createMock(EntityManager::class);
        // Must load Account/acc-1 ONCE for linkMultiple and ONCE for unlinkMultiple (total 2, not 6!).
        $this->mockEntityManagerRdbLookup($entityManager, Account::ENTITY_TYPE, 'acc-1', $account, expectedCalls: 2);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);
        $entityManager->method('getTransactionManager')
            ->willReturn($transactionManager);
        $entityManager->expects($this->once())
            ->method('getQueryExecutor')
            ->willReturn($queryExecutor);

        $entityAclChecks = 0;
        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')
            ->willReturnCallback(function (string|Entity $subject) use ($account, &$entityAclChecks): bool {
                if ($subject === $account) {
                    $entityAclChecks++;
                }

                return true;
            });
        $acl->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_ALL],
                [Permission::PORTAL, Table::LEVEL_NO],
            ]);
        $acl->method('checkUserPermission')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        $followed = [];
        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->never())->method('followEntity');
        $streamService->expects($this->once())
            ->method('followEntityMass')
            ->willReturnCallback(function (Entity $e, array $userIds, bool $skipAclCheck) use ($account, &$followed): void {
                $this->assertSame($account, $e);
                $this->assertTrue($skipAclCheck);
                $followed = $userIds;
            });
        $streamService->expects($this->never())->method('unfollowEntity');

        $service = $this->createFollowerRecordService(
            $entityManager,
            $this->createUserMock('user-1'),
            $acl,
            $metadata,
            $streamService,
        );

        $service->linkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-2', 'user-3', 'user-2']);
        $service->unlinkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-2', 'user-3', 'user-2']);

        $this->assertSame(['user-2', 'user-3'], $followed);
        $this->assertInstanceOf(Delete::class, $capturedDelete);
        $this->assertSame(StreamSubscription::ENTITY_TYPE, $capturedDelete->getFrom());
        $where = $capturedDelete->getWhere()?->getRaw();
        $this->assertIsArray($where);
        $this->assertSame(['user-2', 'user-3'], $where['userId'] ?? null);
        $this->assertSame('acc-1', $where['entityId'] ?? null);
        $this->assertSame(Account::ENTITY_TYPE, $where['entityType'] ?? null);
        // 2 entity ACL checks (EDIT, STREAM) x 2 batch calls = 4 (NOT 3 x 4 = 12!).
        $this->assertSame(4, $entityAclChecks);
    }

    public function testFollowerRecordServiceBatchLoadsUsersOnceAndMakesZeroMutationsWhenLastUserFailsAclOrMissing(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $user1 = $this->createUserMock('user-ok-1', isPortal: false, isActive: true);
        $user2 = $this->createUserMock('user-ok-2', isPortal: false, isActive: true);
        $userDenied = $this->createUserMock('user-denied', isPortal: false, isActive: true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        // Case 1: Last user fails ACL (followerManagement) -> 1 batched User query, 0 mutations!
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
        $this->mockEntityManagerRdbLookup($em1, Account::ENTITY_TYPE, 'acc-1', $account);
        $em1->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo1);
        $em1->expects($this->never())->method('getTransactionManager');
        $em1->expects($this->never())->method('getQueryExecutor');

        $acl1 = $this->createMock(Acl::class);
        $acl1->method('tryCheck')->willReturn(true);
        $acl1->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_TEAM],
                [Permission::PORTAL, Table::LEVEL_NO],
            ]);
        $acl1->method('checkUserPermission')
            ->willReturnCallback(fn (User $u): bool => $u !== $userDenied);

        $streamService1 = $this->createMock(Service::class);
        $streamService1->expects($this->never())->method('followEntity');
        $streamService1->expects($this->never())->method('followEntityMass');
        $streamService1->expects($this->never())->method('unfollowEntity');

        $service1 = $this->createFollowerRecordService(
            $em1,
            $this->createUserMock('caller-1'),
            $acl1,
            $metadata,
            $streamService1,
        );

        try {
            $service1->linkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-ok-1', 'user-ok-2', 'user-ok-1', 'user-denied']);
            $this->fail('Expected Forbidden when last user fails followerManagement ACL.');
        } catch (Forbidden $e) {
            $this->assertSame('No access to user.', $e->getMessage());
        }

        try {
            $service1->unlinkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-ok-1', 'user-ok-2', 'user-denied']);
            $this->fail('Expected Forbidden when last user fails followerManagement ACL in unlinkMultiple.');
        } catch (Forbidden $e) {
            $this->assertSame('No access to user.', $e->getMessage());
        }

        // Case 2: Last user is missing -> 1 batched User query, uniform Forbidden("No access to user.") (no existence oracle), 0 mutations!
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
        $this->mockEntityManagerRdbLookup($em2, Account::ENTITY_TYPE, 'acc-1', $account);
        $em2->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo2);
        $em2->expects($this->never())->method('getTransactionManager');
        $em2->expects($this->never())->method('getQueryExecutor');

        $acl2 = $this->createMock(Acl::class);
        $acl2->method('tryCheck')->willReturn(true);
        $acl2->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_ALL],
                [Permission::PORTAL, Table::LEVEL_NO],
            ]);
        $acl2->method('checkUserPermission')->willReturn(true);

        $streamService2 = $this->createMock(Service::class);
        $streamService2->expects($this->never())->method('followEntity');
        $streamService2->expects($this->never())->method('followEntityMass');
        $streamService2->expects($this->never())->method('unfollowEntity');

        $service2 = $this->createFollowerRecordService(
            $em2,
            $this->createUserMock('caller-1'),
            $acl2,
            $metadata,
            $streamService2,
        );

        try {
            $service2->linkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-ok-1', 'user-ok-2', 'user-missing']);
            $this->fail('Expected Forbidden when last user is missing.');
        } catch (Forbidden $e) {
            $this->assertSame('No access to user.', $e->getMessage());
        }

        try {
            $service2->unlinkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-ok-1', 'user-ok-2', 'user-missing']);
            $this->fail('Expected Forbidden when last user is missing in unlinkMultiple.');
        } catch (Forbidden $e) {
            $this->assertSame('No access to user.', $e->getMessage());
        }

        // Case 3: Empty userIdList returns early without querying User repo or mutating.
        $userRepo3 = $this->createMock(RDBRepository::class);
        $userRepo3->expects($this->never())->method('where');
        $userRepo3->expects($this->never())->method('getById');

        $em3 = $this->createMock(EntityManager::class);
        $this->mockEntityManagerRdbLookup($em3, Account::ENTITY_TYPE, 'acc-1', $account);
        $em3->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo3);
        $em3->expects($this->never())->method('getTransactionManager');
        $em3->expects($this->never())->method('getQueryExecutor');

        $service3 = $this->createFollowerRecordService(
            $em3,
            $this->createUserMock('caller-1'),
            $acl2,
            $metadata,
            $streamService2,
        );

        $service3->linkMultiple(Account::ENTITY_TYPE, 'acc-1', []);
        $service3->unlinkMultiple(Account::ENTITY_TYPE, 'acc-1', []);
    }

    public function testFollowerRecordServiceLinkMultipleRunsInTransactionRollingBackOnMidBatchFailureAndFastFailsInactiveOrSystemUsers(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $userOk = $this->createUserMock('user-ok', isPortal: false, isActive: true);
        $userOk2 = $this->createUserMock('user-ok-2', isPortal: false, isActive: true);
        $userNoStream = $this->createUserMock('user-no-stream', isPortal: false, isActive: true);
        $userInactive = $this->createUserMock('user-inactive', isPortal: false, isActive: false);
        $userSystem = $this->createUserMock('user-system', isPortal: false, isActive: true, isSystem: true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')
            ->with(['scopes', Account::ENTITY_TYPE, 'stream'])
            ->willReturn(true);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_ALL],
                [Permission::PORTAL, Table::LEVEL_YES],
            ]);
        $acl->method('checkUserPermission')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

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
                new EntityCollection([$userOk, $userOk2], User::ENTITY_TYPE),
            );
        $userRepo1 = $this->createMock(RDBRepository::class);
        $userRepo1->method('where')->willReturn($userSelect1);

        $em1 = $this->createMock(EntityManager::class);
        $this->mockEntityManagerRdbLookup($em1, Account::ENTITY_TYPE, 'acc-1', $account);
        $em1->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo1);
        $em1->method('getTransactionManager')->willReturn($txManager1);

        $targetAcl1 = $this->createMock(AclManager::class);
        $targetAcl1->method('tryCheck')
            ->willReturnCallback(
                static fn (User $u, string|Entity $s, ?string $action): bool =>
                    $u !== $userNoStream || $action === Table::ACTION_READ
            );

        $provider1 = $this->createMock(UserAclManagerProvider::class);
        $provider1->method('get')->willReturn($targetAcl1);

        $streamService1 = $this->createMock(Service::class);
        $streamService1->expects($this->never())->method('followEntity');
        $streamService1->expects($this->once())
            ->method('followEntityMass')
            ->with($account, ['user-ok', 'user-ok-2'], true)
            ->willReturnCallback(function () use (&$pendingFollowers): void {
                $pendingFollowers[] = 'user-ok';

                throw new RuntimeException('Simulated mid-transaction write failure.');
            });

        $service1 = $this->createFollowerRecordService(
            $em1,
            $this->createUserMock('admin-1', isEffectiveAdmin: true),
            $acl,
            $metadata,
            $streamService1,
            $provider1,
        );

        // 1a: Denied target fails BEFORE TransactionManager::run() is even opened!
        try {
            $service1->linkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-ok', 'user-no-stream']);
            $this->fail('Expected Forbidden when second user lacks stream access.');
        } catch (Forbidden) {
            // Expected.
        }
        $this->assertSame(0, $txRollbacks, 'Transaction must not even be opened when pre-check rejects a user.');

        // 1b: Write error inside TransactionManager::run() rolls back atomically.
        try {
            $service1->linkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-ok', 'user-ok-2']);
            $this->fail('Expected RuntimeException on simulated write failure.');
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertSame(1, $txRollbacks, 'Transaction must roll back on mid-transaction write failure.');
        $this->assertSame([], $committedFollowers, 'No followers must be committed after rollback.');

        // Case 2: Inactive and system users fast-fail BEFORE UserAclManagerProvider::get() and TransactionManager::run(),
        // while unlinkMultiple() still permits unlinking inactive followers inside TransactionManager::run().
        $userSelect2 = $this->createMock(RDBSelectBuilder::class);
        $userSelect2->method('find')
            ->willReturnOnConsecutiveCalls(
                new EntityCollection([$userOk, $userInactive], User::ENTITY_TYPE),
                new EntityCollection([$userOk, $userSystem], User::ENTITY_TYPE),
                new EntityCollection([$userInactive, $userOk], User::ENTITY_TYPE),
            );
        $userRepo2 = $this->createMock(RDBRepository::class);
        $userRepo2->method('where')->willReturn($userSelect2);

        $txManager2 = $this->createMock(TransactionManager::class);
        $txManager2->expects($this->once())
            ->method('run')
            ->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $capturedDelete = null;
        $queryExecutor2 = $this->createMock(QueryExecutor::class);
        $queryExecutor2->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedDelete): PDOStatement {
                $capturedDelete = $query;

                return $this->createMock(PDOStatement::class);
            });

        $em2 = $this->createMock(EntityManager::class);
        $this->mockEntityManagerRdbLookup($em2, Account::ENTITY_TYPE, 'acc-1', $account);
        $em2->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo2);
        $em2->method('getTransactionManager')->willReturn($txManager2);
        $em2->expects($this->once())->method('getQueryExecutor')->willReturn($queryExecutor2);

        $targetAcl2 = $this->createMock(AclManager::class);
        $targetAcl2->method('tryCheck')->willReturn(true);

        $provider2 = $this->createMock(UserAclManagerProvider::class);
        $provider2->method('get')
            ->willReturnCallback(function (User $u) use ($userInactive, $userSystem, $targetAcl2): AclManager {
                $this->assertNotSame($userInactive, $u, 'Inactive user must fast-fail before ACL manager lookup.');
                $this->assertNotSame($userSystem, $u, 'System user must fast-fail before ACL manager lookup.');

                return $targetAcl2;
            });

        $streamService2 = $this->createMock(Service::class);
        $streamService2->expects($this->never())->method('followEntity');
        $streamService2->expects($this->never())->method('followEntityMass');
        $streamService2->expects($this->never())->method('unfollowEntity');

        $service2 = $this->createFollowerRecordService(
            $em2,
            $this->createUserMock('admin-1', isEffectiveAdmin: true),
            $acl,
            $metadata,
            $streamService2,
            $provider2,
        );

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

        $service2->unlinkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-inactive', 'user-ok']);

        $this->assertInstanceOf(Delete::class, $capturedDelete);
        $where = $capturedDelete->getWhere()?->getRaw();
        $this->assertIsArray($where);
        $this->assertSame(['user-inactive', 'user-ok'], $where['userId'] ?? null);
    }

    public function testFollowerRecordServiceEnforcesMaxBatchSizeAndBatches200UserLookup(): void
    {
        $account = $this->createEntityMock(Account::ENTITY_TYPE, 'acc-1');
        $maxIds = [];
        $maxUsers = [];
        for ($i = 1; $i <= FollowerRecordService::MAX_BATCH_SIZE; $i++) {
            $uid = sprintf('u-%03d', $i);
            $maxIds[] = $uid;
            $maxUsers[$uid] = $this->createUserMock($uid, isPortal: false, isActive: true);
        }
        $oversizedIds = array_merge($maxIds, ['u-201', 'u-202', 'u-203', 'u-204', 'u-205']);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_ALL],
                [Permission::PORTAL, Table::LEVEL_NO],
            ]);
        $acl->method('checkUserPermission')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with(['scopes', Account::ENTITY_TYPE, 'stream'])->willReturn(true);

        // 1. Oversized batch (205 > MAX_BATCH_SIZE) is rejected with BadRequest BEFORE any DB lookup or transaction.
        $emReject = $this->createMock(EntityManager::class);
        $emReject->expects($this->never())->method('hasRepository');
        $emReject->expects($this->never())->method('getRepository');
        $emReject->expects($this->never())->method('getRDBRepositoryByClass');
        $emReject->expects($this->never())->method('getTransactionManager');

        $streamServiceReject = $this->createMock(Service::class);
        $streamServiceReject->expects($this->never())->method('followEntity');
        $streamServiceReject->expects($this->never())->method('followEntityMass');
        $streamServiceReject->expects($this->never())->method('unfollowEntity');

        $rejectService = $this->createFollowerRecordService(
            $emReject,
            $this->createUserMock('caller-1'),
            $acl,
            $metadata,
            $streamServiceReject,
        );

        foreach (['linkMultiple', 'unlinkMultiple'] as $method) {
            try {
                $rejectService->$method(Account::ENTITY_TYPE, 'acc-1', $oversizedIds);
                $this->fail("Expected BadRequest for oversized batch in $method().");
            } catch (BadRequest $e) {
                $this->assertSame('Too many ids.', $e->getMessage());
            }
        }

        // 2. Boundary batch (exactly 200 IDs) executes a single batched User lookup and single transactional Delete.
        $lookupSizes = [];
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())
            ->method('where')
            ->willReturnCallback(function (array $where) use (&$lookupSizes, $maxUsers): RDBSelectBuilder {
                /** @var string[] $ids */
                $ids = $where[Attribute::ID];
                $lookupSizes[] = count($ids);
                $batchUsers = array_map(static fn (string $id): User => $maxUsers[$id], $ids);
                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('find')->willReturn(new EntityCollection($batchUsers, User::ENTITY_TYPE));

                return $builder;
            });

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->expects($this->once())
            ->method('run')
            ->willReturnCallback(static fn (Closure $fn): mixed => $fn());

        $capturedDelete = null;
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedDelete): PDOStatement {
                $capturedDelete = $query;

                return $this->createMock(PDOStatement::class);
            });

        $em = $this->createMock(EntityManager::class);
        $this->mockEntityManagerRdbLookup($em, Account::ENTITY_TYPE, 'acc-1', $account, expectedCalls: 1);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->expects($this->once())->method('getQueryExecutor')->willReturn($queryExecutor);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->never())->method('unfollowEntity');

        $service = $this->createFollowerRecordService($em, $this->createUserMock('caller-1'), $acl, $metadata, $streamService);
        $service->unlinkMultiple(Account::ENTITY_TYPE, 'acc-1', $maxIds);

        $this->assertSame([FollowerRecordService::MAX_BATCH_SIZE], $lookupSizes);
        $this->assertInstanceOf(Delete::class, $capturedDelete);
        $where = $capturedDelete->getWhere()?->getRaw();
        $this->assertIsArray($where);
        $this->assertSame($maxIds, $where['userId'] ?? null);
    }

    public function testFollowerRecordServiceWithRealStreamServiceRunsAllAclBeforeTransactionAndBatchesUnlink(): void
    {
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');
        $internalOk = $this->createUserMock('internal-ok', isPortal: false, isActive: true);
        $portalSecondActiveOk = $this->createUserMock('portal-second-ok', isPortal: true, isActive: true);
        $portalInactiveOnly = $this->createUserMock('portal-inactive-only', isPortal: true, isActive: true);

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

        $caseLockSelect = $this->createMock(RDBSelectBuilder::class);
        $caseLockSelect->method('where')->willReturnSelf();
        $caseLockSelect->method('forUpdate')->willReturnCallback(function () use ($caseLockSelect, &$timeline): RDBSelectBuilder {
            $timeline[] = 'entity-lock';

            return $caseLockSelect;
        });
        $caseLockSelect->method('findOne')->willReturn($case);
        $caseRepo = $this->createMock(RDBRepository::class);
        $caseRepo->method('getById')->with('case-1')->willReturn($case);
        $caseRepo->method('select')->willReturn($caseLockSelect);

        $txDepth = 0;
        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')
            ->willReturnCallback(function (Closure $fn) use (&$timeline, &$txDepth): mixed {
                if ($txDepth === 0) {
                    $timeline[] = 'tx-start';
                }
                $txDepth++;
                try {
                    return $fn();
                } finally {
                    $txDepth--;
                    if ($txDepth === 0) {
                        $timeline[] = 'tx-end';
                    }
                }
            });

        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->method('execute')
            ->willReturnCallback(function (Query $query) use (&$timeline): PDOStatement {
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
        $em->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $em->method('getRepository')->with(CaseObj::ENTITY_TYPE)->willReturn($caseRepo);
        $em->method('getRDBRepository')->with(CaseObj::ENTITY_TYPE)->willReturn($caseRepo);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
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
        $internalAcl->method('tryCheck')
            ->willReturnCallback(function (User $u, string|Entity $s, ?string $action) use ($internalOk, $case, &$timeline): bool {
                $timeline[] = 'internal-acl-check';

                return $u === $internalOk && $s === $case && in_array($action, [Table::ACTION_READ, Table::ACTION_STREAM], true);
            });

        $aclPortalB = $this->createMock(PortalAclManager::class);
        $aclPortalB->method('tryCheck')
            ->willReturnCallback(function (User $u, string|Entity $s, ?string $action) use ($portalSecondActiveOk, $case, &$timeline): bool {
                $timeline[] = 'portal-acl-check';

                return $u === $portalSecondActiveOk && $s === $case && in_array($action, [Table::ACTION_READ, Table::ACTION_STREAM], true);
            });

        $userAclProvider = $this->createMock(UserAclManagerProvider::class);
        $userAclProvider->method('get')
            ->willReturnCallback(function (User $u) use ($internalAcl, $aclPortalB, $portalInactiveOnly): AclManager {
                if ($u === $portalInactiveOnly) {
                    throw new NotAvailable('No active portal.');
                }

                return $u->isPortal() ? $aclPortalB : $internalAcl;
            });

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(true);

        $realStreamService = $this->createStreamService(
            entityManager: $em,
            metadata: $metadata,
            userAclManagerProvider: $userAclProvider,
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkUserPermission')->willReturn(true);
        $acl->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_ALL],
                [Permission::PORTAL, Table::LEVEL_YES],
            ]);
        $acl->method('checkField')->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $followerService = $this->createFollowerRecordService(
            $em,
            $this->createUserMock('admin-1', isEffectiveAdmin: true),
            $acl,
            $metadata,
            $realStreamService,
            $userAclProvider,
        );

        // 1. Failure case: portal-inactive-only has no active portal (NotAvailable) -> Forbidden BEFORE any tx-start!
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
        $this->assertContains('portal-acl-check', $beforeTx);
        $this->assertSame(['entity-lock', 'sub-delete', 'sub-mass-insert:2'], $insideTx);

        // 3. Unlink case: user-load happens BEFORE tx-start; ONLY batched sub-delete happens inside tx!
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

        $subscriptions = [];
        foreach (array_keys($usersById) as $uid) {
            $sub = $this->createMock(StreamSubscription::class);
            $sub->method('get')->with('userId')->willReturn($uid);
            $subscriptions[] = $sub;
        }

        $subSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $subSelectBuilder->method('where')
            ->with([
                'entityType' => CaseObj::ENTITY_TYPE,
                'entityId' => 'case-1',
            ])
            ->willReturnSelf();
        $subSelectBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection($subscriptions, StreamSubscription::ENTITY_TYPE));

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->expects($this->once())
            ->method('select')
            ->with(['userId'])
            ->willReturn($subSelectBuilder);

        $portalActive = $this->createPortalMock('portal-1', isActive: true);
        $portalsByUserId = [
            'portal-ok' => [$portalActive],
            'portal-denied' => [$portalActive],
            'portal-orphan' => [],
        ];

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
        $userRepo->method('getRelation')
            ->willReturnCallback(function (Entity $user, string $relation) use ($portalsByUserId): RDBRelation {
                $this->assertSame('portals', $relation);
                $portals = $portalsByUserId[$user->getId()] ?? [];

                $relBuilder = $this->createMock(RDBRelationSelectBuilder::class);
                $relBuilder->method('find')
                    ->willReturn(new EntityCollection($portals, Portal::ENTITY_TYPE));

                $rel = $this->createMock(RDBRelation::class);
                $rel->expects($this->once())
                    ->method('where')
                    ->with(['isActive' => true])
                    ->willReturn($relBuilder);

                return $rel;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')
            ->with(CaseObj::ENTITY_TYPE, 'case-1')
            ->willReturn($case);
        $entityManager->method('getRDBRepository')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturn($subRepo);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);

        $internalAclManager = $this->createMock(AclManager::class);
        $internalAclManager->method('checkEntityStream')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u !== $internalNoStream);
        $internalAclManager->method('checkEntityRead')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u !== $internalNoRead);

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->method('checkEntityStream')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u->getId() === 'portal-ok');
        $portalAclManager->method('checkEntityRead')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u->getId() === 'portal-ok');

        $portalAclContainer = $this->createMock(PortalAclManagerContainer::class);
        $portalAclContainer->method('get')->with($portalActive)->willReturn($portalAclManager);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')
            ->with(PortalAclManagerContainer::class)
            ->willReturn($portalAclContainer);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')
            ->willReturnCallback(function (User $u) use ($internalAclManager): AclManager {
                $this->assertFalse($u->isPortal(), 'Portal users must be evaluated via PortalAclManagerContainer.');

                return $internalAclManager;
            });

        $unfollowedUserIds = [];
        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->never())->method('getEntityFollowerIdList');
        $streamService->method('unfollowEntity')
            ->willReturnCallback(function (Entity $e, string $userId) use ($case, &$unfollowedUserIds): bool {
                $this->assertSame($case, $e);
                $unfollowedUserIds[] = $userId;

                return true;
            });

        $job = new ControlFollowers(
            $streamService,
            $this->createMock(AclManager::class),
            $entityManager,
            $provider,
        );
        $job->setInjectableFactory($injectableFactory);

        $job->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => 'case-1',
        ]));

        sort($unfollowedUserIds);
        $expectedUnfollowed = [
            'deleted-1',
            'inactive-1',
            'internal-no-read',
            'internal-no-stream',
            'portal-denied',
            'portal-orphan',
        ];
        sort($expectedUnfollowed);

        $this->assertSame($expectedUnfollowed, $unfollowedUserIds);
    }

    public function testControlFollowersRetainsMultiPortalUserWhenSecondActivePortalAllowsAndSkipsInactivePortal(): void
    {
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-1');

        $portalMultiOk = $this->createUserMock('portal-multi-ok', isPortal: true, isActive: true);
        $portalOnlyInactiveAllows = $this->createUserMock('portal-inactive-only', isPortal: true, isActive: true);
        $portalZeroActive = $this->createUserMock('portal-zero-active', isPortal: true, isActive: true);

        $portalA = $this->createPortalMock('portal-a', isActive: true);
        $portalB = $this->createPortalMock('portal-b', isActive: true);

        $subscriptions = [];
        foreach (['portal-multi-ok', 'portal-inactive-only', 'portal-zero-active'] as $uid) {
            $sub = $this->createMock(StreamSubscription::class);
            $sub->method('get')->with('userId')->willReturn($uid);
            $subscriptions[] = $sub;
        }

        $subSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $subSelectBuilder->method('where')
            ->with([
                'entityType' => CaseObj::ENTITY_TYPE,
                'entityId' => 'case-1',
            ])
            ->willReturnSelf();
        $subSelectBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection($subscriptions, StreamSubscription::ENTITY_TYPE));

        $subRepo = $this->createMock(RDBRepository::class);
        $subRepo->expects($this->once())
            ->method('select')
            ->with(['userId'])
            ->willReturn($subSelectBuilder);

        $userBuilder = $this->createMock(RDBSelectBuilder::class);
        $userBuilder->expects($this->once())
            ->method('find')
            ->willReturn(new EntityCollection(
                [$portalMultiOk, $portalOnlyInactiveAllows, $portalZeroActive],
                User::ENTITY_TYPE
            ));

        // Active portals per user (Portal C is inactive -> excluded by where(['isActive' => true])!).
        // portal-multi-ok -> portal-a (throws NotImplemented), portal-b (allows).
        // portal-inactive-only -> portal-a (denies; its allowing portal-c is inactive so omitted).
        // portal-zero-active -> no active portals.
        $activePortalsByUserId = [
            'portal-multi-ok' => [$portalA, $portalB],
            'portal-inactive-only' => [$portalA],
            'portal-zero-active' => [],
        ];

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->expects($this->once())
            ->method('where')
            ->with([Attribute::ID => ['portal-multi-ok', 'portal-inactive-only', 'portal-zero-active']])
            ->willReturn($userBuilder);
        $userRepo->method('getRelation')
            ->willReturnCallback(function (Entity $user, string $relation) use ($activePortalsByUserId): RDBRelation {
                $this->assertSame('portals', $relation);
                $portals = $activePortalsByUserId[$user->getId()] ?? [];

                $relBuilder = $this->createMock(RDBRelationSelectBuilder::class);
                $relBuilder->method('find')
                    ->willReturn(new EntityCollection($portals, Portal::ENTITY_TYPE));

                $rel = $this->createMock(RDBRelation::class);
                $rel->expects($this->once())
                    ->method('where')
                    ->with(['isActive' => true])
                    ->willReturn($relBuilder);

                return $rel;
            });

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);
        $entityManager->method('getRDBRepository')
            ->with(StreamSubscription::ENTITY_TYPE)
            ->willReturn($subRepo);
        $entityManager->method('getRDBRepositoryByClass')
            ->with(User::class)
            ->willReturn($userRepo);

        // UserAclManagerProvider must NEVER be called for portal users when PortalAclManagerContainer is available!
        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->expects($this->never())->method('get');

        $aclPortalA = $this->createMock(PortalAclManager::class);
        // Simulate NotImplemented on Portal A for portal-multi-ok to verify per-portal catch continues to Portal B!
        $aclPortalA->method('checkEntityStream')
            ->willReturnCallback(function (User $u): bool {
                if ($u->getId() === 'portal-multi-ok') {
                    throw new NotImplemented('Portal A unsupported.');
                }

                return false;
            });
        $aclPortalA->method('checkEntityRead')->willReturn(false);

        $aclPortalB = $this->createMock(PortalAclManager::class);
        $aclPortalB->method('checkEntityStream')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u->getId() === 'portal-multi-ok' && $e === $case);
        $aclPortalB->method('checkEntityRead')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u->getId() === 'portal-multi-ok' && $e === $case);

        $portalAclManagerContainer = $this->createMock(PortalAclManagerContainer::class);
        $portalAclManagerContainer->method('get')
            ->willReturnMap([
                [$portalA, $aclPortalA],
                [$portalB, $aclPortalB],
            ]);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('create')
            ->with(PortalAclManagerContainer::class)
            ->willReturn($portalAclManagerContainer);

        $unfollowedUserIds = [];
        $streamService = $this->createMock(Service::class);
        $streamService->method('unfollowEntity')
            ->willReturnCallback(function (Entity $e, string $userId) use ($case, &$unfollowedUserIds): bool {
                $this->assertSame($case, $e);
                $unfollowedUserIds[] = $userId;

                return true;
            });

        $job = new ControlFollowers(
            $streamService,
            $this->createMock(AclManager::class),
            $entityManager,
            $provider,
        );
        $job->setInjectableFactory($injectableFactory);

        $job->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => 'case-1',
        ]));

        sort($unfollowedUserIds);
        // portal-multi-ok MUST be retained; portal-inactive-only & portal-zero-active MUST be revoked!
        $this->assertSame(['portal-inactive-only', 'portal-zero-active'], $unfollowedUserIds);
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
        $inactiveUser = $this->createUserMock('inactive-user', isPortal: false, isActive: false);
        $portalAllowed = $this->createUserMock('portal-ok', isPortal: true, isActive: true);
        $portalDenied = $this->createUserMock('portal-denied', isPortal: true, isActive: true);
        $portalOrphan = $this->createUserMock('portal-orphan', isPortal: true, isActive: true);

        $usersById = [
            'internal-ok' => $activeInternal,
            'internal-denied' => $internalDenied,
            'inactive-user' => $inactiveUser,
            'portal-ok' => $portalAllowed,
            'portal-denied' => $portalDenied,
            'portal-orphan' => $portalOrphan,
        ];

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')
            ->willReturnCallback(static fn (string $id): ?User => $usersById[$id] ?? null);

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

        $fallbackAclManager = $this->createMock(AclManager::class);
        $fallbackAclManager->expects($this->never())->method('checkEntityStream');
        $fallbackAclManager->expects($this->never())->method('checkEntityRead');

        $internalAcl = $this->createMock(AclManager::class);
        $internalAcl->method('checkEntityStream')
            ->willReturnCallback(fn (User $u): bool => $u === $activeInternal);
        $internalAcl->method('checkEntityRead')
            ->willReturnCallback(fn (User $u): bool => $u === $activeInternal);

        $portalAcl = $this->createMock(PortalAclManager::class);
        $portalAcl->method('checkEntityStream')
            ->willReturnCallback(fn (User $u): bool => $u === $portalAllowed);
        $portalAcl->method('checkEntityRead')
            ->willReturnCallback(fn (User $u): bool => $u === $portalAllowed);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')
            ->willReturnCallback(function (User $u) use ($internalAcl, $portalAcl, $portalOrphan): AclManager {
                if ($u === $portalOrphan) {
                    throw new NotAvailable('No active portal.');
                }

                return $u->isPortal() ? $portalAcl : $internalAcl;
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
            $fallbackAclManager,
            $entityManager,
            $provider,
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

        $usersById = [
            'user-both' => $userBoth,
            'user-stream-only' => $userStreamOnly,
            'user-read-only' => $userReadOnly,
        ];

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')
            ->willReturnCallback(static fn (string $id): ?User => $usersById[$id] ?? null);
        $userRepo->method('where')
            ->willReturnCallback(function (array $where) use ($usersById): RDBSelectBuilder {
                $ids = $where[Attribute::ID] ?? [];
                $matched = [];
                foreach (is_array($ids) ? $ids : [$ids] as $id) {
                    if (is_string($id) && isset($usersById[$id])) {
                        $matched[] = $usersById[$id];
                    }
                }

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('find')->willReturn(new EntityCollection($matched, User::ENTITY_TYPE));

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

        $caseLockSelect = $this->createMock(RDBSelectBuilder::class);
        $caseLockSelect->method('where')->willReturnSelf();
        $caseLockSelect->method('forUpdate')->willReturnSelf();
        $caseLockSelect->method('findOne')->willReturn($case);
        $caseRepo = $this->createMock(RDBRepository::class);
        $caseRepo->method('select')->willReturn($caseLockSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->with(CaseObj::ENTITY_TYPE)->willReturn(true);
        $entityManager->method('getEntityById')->with(CaseObj::ENTITY_TYPE, 'case-1')->willReturn($case);
        $entityManager->method('getRDBRepositoryByClass')
            ->willReturnMap([
                [User::class, $userRepo],
                [Note::class, $noteRepo],
            ]);
        $entityManager->method('getRDBRepository')
            ->willReturnMap([
                [StreamSubscription::ENTITY_TYPE, $subRepo],
                [CaseObj::ENTITY_TYPE, $caseRepo],
            ]);
        $entityManager->method('getTransactionManager')->willReturn($txManager);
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
            $this->createMock(AclManager::class),
            $entityManager,
            $provider,
        );

        $job->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => 'case-1',
            'userIdList' => ['user-both', 'user-stream-only', 'user-read-only'],
        ]));

        $this->assertSame(['user-both'], $followedList);
        $this->assertSame(['user-both'], $notifiedList);
    }

    public function testAutoFollowExcludesInactivePortalUsersFromFollowAndNotifications(): void
    {
        $case = $this->createEntityMock(CaseObj::ENTITY_TYPE, 'case-af-portal');
        $note = $this->createNoteWithData(Note::TYPE_CREATE, CaseObj::ENTITY_TYPE, (object) []);

        $internalOk = $this->createUserMock('internal-ok', isPortal: false, isActive: true);
        $portalInactiveOnly = $this->createUserMock('portal-inactive-only', isPortal: true, isActive: true);
        $portalActiveOk = $this->createUserMock('portal-active-ok', isPortal: true, isActive: true);
        $portalDeniedActive = $this->createUserMock('portal-denied-active', isPortal: true, isActive: true);

        $portalActiveA = $this->createPortalMock('portal-active-a', isActive: true);
        $portalActiveB = $this->createPortalMock('portal-active-b', isActive: true);

        $usersById = [
            'internal-ok' => $internalOk,
            'portal-inactive-only' => $portalInactiveOnly,
            'portal-active-ok' => $portalActiveOk,
            'portal-denied-active' => $portalDeniedActive,
        ];

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')
            ->willReturnCallback(static fn (string $id): ?User => $usersById[$id] ?? null);
        $userRepo->method('where')
            ->willReturnCallback(function (array $where) use ($usersById): RDBSelectBuilder {
                $ids = $where[Attribute::ID] ?? [];
                $matched = [];
                foreach (is_array($ids) ? $ids : [$ids] as $id) {
                    if (is_string($id) && isset($usersById[$id])) {
                        $matched[] = $usersById[$id];
                    }
                }

                $builder = $this->createMock(RDBSelectBuilder::class);
                $builder->method('find')->willReturn(new EntityCollection($matched, User::ENTITY_TYPE));

                return $builder;
            });

        $portalSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $portalSelectBuilder->method('find')->willReturn(new EntityCollection(
            [$portalActiveB],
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
                ['userId' => 'portal-active-ok', 'portalId' => 'portal-active-b'],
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

        $caseLockSelect = $this->createMock(RDBSelectBuilder::class);
        $caseLockSelect->method('where')->willReturnSelf();
        $caseLockSelect->method('forUpdate')->willReturnSelf();
        $caseLockSelect->method('findOne')->willReturn($case);
        $caseRepo = $this->createMock(RDBRepository::class);
        $caseRepo->method('select')->willReturn($caseLockSelect);

        $txManager = $this->createMock(TransactionManager::class);
        $txManager->method('run')->willReturnCallback(fn (Closure $fn): mixed => $fn());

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
            ->willReturnMap([
                [StreamSubscription::ENTITY_TYPE, $subRepo],
                [CaseObj::ENTITY_TYPE, $caseRepo],
            ]);
        $em->method('getTransactionManager')->willReturn($txManager);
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

        $aclPortalA = $this->createMock(PortalAclManager::class);
        $aclPortalA->method('checkEntityStream')->willReturn(false);
        $aclPortalA->method('checkEntityRead')->willReturn(false);

        $aclPortalB = $this->createMock(PortalAclManager::class);
        $aclPortalB->method('checkEntityStream')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u->getId() === 'portal-active-ok' && $e === $case);
        $aclPortalB->method('checkEntityRead')
            ->willReturnCallback(fn (User $u, Entity $e): bool => $u->getId() === 'portal-active-ok' && $e === $case);

        // UserAclManagerProvider throws NotAvailable for portal users with no active portals.
        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')
            ->willReturnCallback(static function (User $u) use (
                $internalAcl,
                $portalInactiveOnly,
                $portalActiveOk,
                $aclPortalA,
                $aclPortalB,
            ): AclManager {
                if (!$u->isPortal()) {
                    return $internalAcl;
                }

                if ($u === $portalInactiveOnly) {
                    throw new NotAvailable("No active portal for portal user 'portal-inactive-only'.");
                }

                return $u === $portalActiveOk ? $aclPortalB : $aclPortalA;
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
            $this->createMock(AclManager::class),
            $em,
            $provider,
        );

        $job->run(JobData::create([
            'entityType' => CaseObj::ENTITY_TYPE,
            'entityId' => 'case-af-portal',
            'userIdList' => [
                'internal-ok',
                'portal-inactive-only',
                'portal-active-ok',
                'portal-denied-active',
            ],
        ]));

        $this->assertSame(['internal-ok', 'portal-active-ok'], $followedUserIds);
        $this->assertSame(['internal-ok', 'portal-active-ok'], $notifiedUserIds);
    }

    public function testNoteAccessControlFailsClosedForNonRdbPersonRepositoryWithoutGetEntityById(): void
    {
        $user = $this->createUserMock('user-1');
        $email = $this->createEntityMock(Email::ENTITY_TYPE, 'e-pref-1');

        $note = $this->createNoteWithData(
            type: Note::TYPE_EMAIL_RECEIVED,
            parentType: Account::ENTITY_TYPE,
            data: (object) [
                'emailId' => 'e-pref-1',
                Note::DATA_ATTR_PERSON_TYPE => 'Preferences',
                Note::DATA_ATTR_PERSON_ID => 'pref-1',
                Note::DATA_ATTR_PERSON_NAME => 'Pref One',
            ],
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkScope')
            ->with($user, Email::ENTITY_TYPE, Table::ACTION_READ)
            ->willReturn(true);
        $aclManager->method('tryCheck')->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->with($user)->willReturn($aclManager);

        // Non-RDB Repository (implements Repository, NOT RDBRepository).
        $nonRdbRepo = $this->createMock(Repository::class);
        $emailRdbRepo = $this->createMock(RDBRepository::class);

        $entityManager = $this->createMock(EntityManager::class);
        $entityManager->method('hasRepository')->willReturn(true);
        $entityManager->method('getRepository')
            ->willReturnMap([
                [Email::ENTITY_TYPE, $emailRdbRepo],
                ['Preferences', $nonRdbRepo],
            ]);
        $entityManager->expects($this->never())->method('getRDBRepository');
        $entityManager->expects($this->once())
            ->method('getEntityById')
            ->with(Email::ENTITY_TYPE, 'e-pref-1')
            ->willReturn($email);

        $control = $this->createNoteAccessControl(
            $provider,
            $this->createMock(Metadata::class),
            $entityManager,
        );

        $control->apply($note, $user);

        $data = $note->getData();
        $this->assertSame('e-pref-1', $data->emailId ?? null);
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_TYPE));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_ID));
        $this->assertFalse(property_exists($data, Note::DATA_ATTR_PERSON_NAME));
    }

    public function testServiceExposesActiveMultiPortalCheckAndMassUnfollowApi(): void
    {
        $ref = new ReflectionClass(Service::class);
        $this->assertTrue($ref->hasMethod('checkUsersCanFollowEntity'), 'Service must expose checkUsersCanFollowEntity().');
        $this->assertTrue($ref->hasMethod('unfollowEntityMass'), 'Service must expose unfollowEntityMass().');

        $ctorParams = $ref->getConstructor()?->getParameters() ?? [];
        $paramTypes = array_map(
            static function (\ReflectionParameter $p): string {
                $type = $p->getType();

                return $type instanceof ReflectionNamedType ? $type->getName() : (string) $type;
            },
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
        $this->mockEntityManagerRdbLookup($em, Account::ENTITY_TYPE, 'acc-1', $account);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $em->method('getTransactionManager')->willReturn($txManager);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_ALL],
                [Permission::PORTAL, Table::LEVEL_NO],
            ]);
        $acl->method('checkUserPermission')->willReturn(true);
        $acl->method('checkField')->with(User::ENTITY_TYPE, User::FIELD_USER_NAME)->willReturn(true);
        $acl->method('getScopeForbiddenAttributeList')->with(User::ENTITY_TYPE)->willReturn([]);

        $targetAcl = $this->createMock(AclManager::class);
        $targetAcl->method('tryCheck')
            ->willReturnCallback(
                static fn (User $u, string|Entity $s, ?string $action): bool =>
                    $u === $userOk || $action === Table::ACTION_READ
            );

        $provider = $this->createMock(UserAclManagerProvider::class);
        $provider->method('get')->willReturn($targetAcl);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with(['scopes', Account::ENTITY_TYPE, 'stream'])->willReturn(true);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->never())->method('followEntity');
        $streamService->expects($this->never())->method('followEntityMass');

        $service = $this->createFollowerRecordService(
            $em,
            $this->createUserMock('caller-1'),
            $acl,
            $metadata,
            $streamService,
            $provider,
        );

        try {
            $service->linkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-ok', 'user-denied']);
            $this->fail('Expected Forbidden when user-denied fails target stream ACL pre-check.');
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

        $capturedDelete = null;
        $queryExecutor = $this->createMock(QueryExecutor::class);
        $queryExecutor->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function (Query $query) use (&$capturedDelete): PDOStatement {
                $capturedDelete = $query;

                return $this->createMock(PDOStatement::class);
            });

        $em = $this->createMock(EntityManager::class);
        $this->mockEntityManagerRdbLookup($em, Account::ENTITY_TYPE, 'acc-1', $account);
        $em->method('getRDBRepositoryByClass')->with(User::class)->willReturn($userRepo);
        $em->method('getTransactionManager')->willReturn($txManager);
        $em->expects($this->once())->method('getQueryExecutor')->willReturn($queryExecutor);

        $acl = $this->createMock(Acl::class);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('getPermissionLevel')
            ->willReturnMap([
                [Permission::FOLLOWER_MANAGEMENT, Table::LEVEL_ALL],
                [Permission::PORTAL, Table::LEVEL_NO],
            ]);
        $acl->method('checkUserPermission')->willReturn(true);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->with(['scopes', Account::ENTITY_TYPE, 'stream'])->willReturn(true);

        $streamService = $this->createMock(Service::class);
        $streamService->expects($this->never())->method('unfollowEntity');

        $service = $this->createFollowerRecordService(
            $em,
            $this->createUserMock('caller-1'),
            $acl,
            $metadata,
            $streamService,
        );
        $service->unlinkMultiple(Account::ENTITY_TYPE, 'acc-1', ['user-1', 'user-2']);

        $this->assertInstanceOf(Delete::class, $capturedDelete);
        $this->assertSame(StreamSubscription::ENTITY_TYPE, $capturedDelete->getFrom());
        $where = $capturedDelete->getWhere()?->getRaw();
        $this->assertIsArray($where);
        $this->assertSame(['user-1', 'user-2'], $where['userId'] ?? null);
        $this->assertSame('acc-1', $where['entityId'] ?? null);
        $this->assertSame(Account::ENTITY_TYPE, $where['entityType'] ?? null);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function createFollowerRecordService(
        EntityManager $entityManager,
        User $user,
        Acl $acl,
        Metadata $metadata,
        Service $streamService,
        ?UserAclManagerProvider $userAclManagerProvider = null,
        ?SystemUser $systemUser = null,
    ): FollowerRecordService {
        if ($userAclManagerProvider === null) {
            $defaultTargetAcl = $this->createMock(AclManager::class);
            $defaultTargetAcl->method('tryCheck')->willReturn(true);

            $userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
            $userAclManagerProvider->method('get')->willReturn($defaultTargetAcl);
        }

        if ($systemUser === null) {
            $systemUser = $this->createMock(SystemUser::class);
            $systemUser->method('getId')->willReturn('system');
        }

        return new FollowerRecordService(
            $entityManager,
            $user,
            $acl,
            $metadata,
            $streamService,
            $userAclManagerProvider,
            $systemUser,
        );
    }

    /**
     * @param EntityManager&\PHPUnit\Framework\MockObject\MockObject $entityManager
     */
    private function mockEntityManagerRdbLookup(
        EntityManager $entityManager,
        string $entityType,
        string $id,
        ?Entity $entity,
        ?int $expectedCalls = null,
    ): void {
        $repo = $this->createMock(RDBRepository::class);

        if ($expectedCalls !== null) {
            $repo->expects($this->exactly($expectedCalls))
                ->method('getById')
                ->with($id)
                ->willReturn($entity);
        } else {
            $repo->method('getById')
                ->with($id)
                ->willReturn($entity);
        }

        $entityManager->method('hasRepository')->with($entityType)->willReturn(true);
        $entityManager->method('getRepository')->with($entityType)->willReturn($repo);
    }

    private function createNoteAccessControl(
        UserAclManagerProvider $provider,
        Metadata $metadata,
        EntityManager $entityManager,
    ): NoteAccessControl {
        $control = new NoteAccessControl($provider, $metadata);
        $control->setEntityManager($entityManager);

        return $control;
    }

    private function createPortalMock(string $id, bool $isActive = true): Portal
    {
        $portal = $this->createMock(Portal::class);
        $portal->method('getId')->willReturn($id);
        $portal->method('hasId')->willReturn(true);
        $portal->method('isActive')->willReturn($isActive);

        return $portal;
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
