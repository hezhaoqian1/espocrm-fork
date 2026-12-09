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
use Espo\Core\Acl\Permission;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Select\SelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Text\MetadataProvider as TextMetadataProvider;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Email;
use Espo\Entities\InboundEmail;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\SelectBuilder as QuerySelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use Espo\Tools\Email\AddressService;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\User\PreferencesProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class NoteAccessControlAndAddressServiceAclTest extends TestCase
{
    private function createNote(string $type, array $data, ?string $parentType = 'Case', ?string $post = null): Note
    {
        $note = new Note(Note::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'type' => ['type' => Entity::VARCHAR],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'relatedType' => ['type' => Entity::VARCHAR],
                'relatedId' => ['type' => Entity::FOREIGN_ID],
                'relatedName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'post' => ['type' => Entity::TEXT],
                'data' => ['type' => Entity::JSON_OBJECT],
                'attachmentsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                'attachmentsNames' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
                'attachmentsTypes' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
            ],
        ]);
        $note->set([
            'id' => 'note-1',
            'type' => $type,
            'parentType' => $parentType,
            'parentId' => 'case-1',
            'data' => (object) $data,
        ]);

        if ($post !== null) {
            $note->set('post', $post);
        }

        return $note;
    }

    public function testNoteAccessControlScrubsEmailAssignCreateAndStatusNotes(): void
    {
        $user = $this->createMock(User::class);
        $contact = new BaseEntity('Contact', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'firstName' => ['type' => Entity::VARCHAR],
                'lastName' => ['type' => Entity::VARCHAR],
                'emailAddress' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $contact->set([
            'id' => 'c-secret',
            'name' => 'Secret CEO',
            'firstName' => 'Secret',
            'lastName' => 'CEO',
            'emailAddress' => 'ceo@corp.test',
        ]);

        $emailAllowed = new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $emailAllowed->set(['id' => 'em-2', 'name' => 'Public Subject']);

        $emailSecret = new Email(Email::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $emailSecret->set(['id' => 'em-secret', 'name' => 'Top Secret Merger']);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                ['Contact', 'c-secret'] => $contact,
                [Email::ENTITY_TYPE, 'em-2'] => $emailAllowed,
                [Email::ENTITY_TYPE, 'em-secret'] => $emailSecret,
                default => null,
            }
        );

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(
            static fn (string|array $p): mixed => $p === 'scopes.Case.statusField' ? 'status' : null
        );

        // 1a. TYPE_EMAIL_RECEIVED: Email.name, Email.body, Email.attachments forbidden + Contact.emailAddress forbidden
        //     -> scrubs emailName, post, attachmentsIds/hasAttachment, and personType/personId/personName.
        $aclMgrRestricted = $this->createMock(AclManager::class);
        $aclMgrRestricted->method('checkScope')->willReturn(true);
        $aclMgrRestricted->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclMgrRestricted->method('tryCheck')->willReturn(true);
        $aclMgrRestricted->method('checkEntityRead')->willReturn(true);
        $aclMgrRestricted->method('checkField')->willReturnCallback(
            static function (User $u, string $scope, string $field): bool {
                if ($scope === Email::ENTITY_TYPE && in_array($field, ['name', 'body', 'attachments'], true)) {
                    return false;
                }
                if ($scope === 'Contact' && $field === 'emailAddress') {
                    return false;
                }

                return true;
            }
        );
        $aclMgrRestricted->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (User $u, string $scope): array => match ($scope) {
                Email::ENTITY_TYPE => ['name', 'body', 'bodyPlain', 'attachments'],
                'Contact' => ['emailAddress'],
                default => [],
            }
        );
        $aclMgrRestricted->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $scope): array => match ($scope) {
                Email::ENTITY_TYPE => ['name', 'subject', 'body', 'bodyPlain', 'attachmentsIds'],
                'Contact' => ['emailAddress', 'emailAddressData'],
                default => [],
            }
        );
        $aclMgrRestricted->method('getScopeForbiddenLinkList')->willReturnCallback(
            static fn (User $u, string $scope): array => $scope === Email::ENTITY_TYPE ? ['attachments'] : []
        );

        $providerRestricted = $this->createMock(UserAclManagerProvider::class);
        $providerRestricted->method('get')->with($user)->willReturn($aclMgrRestricted);

        $ctrl = new NoteAccessControl($providerRestricted, $meta);
        if (method_exists($ctrl, 'setEntityManager')) {
            $ctrl->setEntityManager($em);
        }

        $emailNote = $this->createNote(
            Note::TYPE_EMAIL_RECEIVED,
            [
                'emailId' => 'em-1',
                'emailName' => 'Confidential Deal',
                'hasAttachment' => true,
                'attachmentsIds' => ['att-1'],
                Note::DATA_ATTR_PERSON_TYPE => 'Contact',
                Note::DATA_ATTR_PERSON_ID => 'c-secret',
                Note::DATA_ATTR_PERSON_NAME => 'Secret CEO',
            ],
            'Case',
            'Top secret email body text'
        );
        $emailNote->set([
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-1',
            'relatedName' => 'Confidential Deal',
            'attachmentsIds' => ['att-1'],
        ]);

        $ctrl->apply($emailNote, $user);

        $dataOut = $emailNote->getData();
        $this->assertObjectNotHasProperty('emailName', $dataOut, 'R34-F3: Forbidden Email.name must be scrubbed from EmailReceived note.');
        $this->assertFalse($emailNote->has('relatedName'), 'R34-F3: Forbidden Email.name must clear relatedName on Email note.');
        $this->assertFalse($emailNote->has('post'), 'R34-F3: Forbidden Email.body must clear post on EmailReceived note.');
        $this->assertObjectNotHasProperty('attachmentsIds', $dataOut, 'R34-F3: Forbidden Email.attachments must scrub data->attachmentsIds.');
        $this->assertObjectNotHasProperty('hasAttachment', $dataOut, 'R34-F3: Forbidden Email.attachments must scrub data->hasAttachment.');
        $this->assertFalse($emailNote->has('attachmentsIds'), 'R34-F3: Forbidden Email.attachments must clear note attachmentsIds.');
        $this->assertObjectNotHasProperty(Note::DATA_ATTR_PERSON_TYPE, $dataOut, 'R34-F3: Target with forbidden emailAddress must scrub personType.');
        $this->assertObjectNotHasProperty(Note::DATA_ATTR_PERSON_ID, $dataOut, 'R34-F3: Target with forbidden emailAddress must scrub personId.');
        $this->assertObjectNotHasProperty(Note::DATA_ATTR_PERSON_NAME, $dataOut, 'R34-F3: Target with forbidden emailAddress must scrub personName.');

        // 1b. Positive control: all Email fields + Contact record/name/emailAddress readable -> preserved intact.
        $aclMgrAllow = $this->createMock(AclManager::class);
        $aclMgrAllow->method('checkScope')->willReturn(true);
        $aclMgrAllow->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclMgrAllow->method('tryCheck')->willReturn(true);
        $aclMgrAllow->method('checkEntityRead')->willReturn(true);
        $aclMgrAllow->method('checkField')->willReturn(true);
        $aclMgrAllow->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclMgrAllow->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgrAllow->method('getScopeForbiddenLinkList')->willReturn([]);

        $providerAllow = $this->createMock(UserAclManagerProvider::class);
        $providerAllow->method('get')->with($user)->willReturn($aclMgrAllow);

        $ctrlAllow = new NoteAccessControl($providerAllow, $meta);
        if (method_exists($ctrlAllow, 'setEntityManager')) {
            $ctrlAllow->setEntityManager($em);
        }

        $allowedEmailNote = $this->createNote(
            Note::TYPE_EMAIL_SENT,
            [
                'emailId' => 'em-2',
                'emailName' => 'Public Subject',
                'hasAttachment' => true,
                'attachmentsIds' => ['att-2'],
                Note::DATA_ATTR_PERSON_TYPE => 'Contact',
                Note::DATA_ATTR_PERSON_ID => 'c-secret',
                Note::DATA_ATTR_PERSON_NAME => 'Secret CEO',
            ],
            'Case',
            'Public body'
        );
        $allowedEmailNote->set([
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-2',
            'relatedName' => 'Public Subject',
        ]);
        $ctrlAllow->apply($allowedEmailNote, $user);

        $allowedData = $allowedEmailNote->getData();
        $this->assertSame('Public Subject', $allowedData->emailName ?? null);
        $this->assertSame('Public Subject', $allowedEmailNote->get('relatedName'));
        $this->assertSame('Public body', $allowedEmailNote->get('post'));
        $this->assertSame('Secret CEO', $allowedData->{Note::DATA_ATTR_PERSON_NAME} ?? null);

        // 1c. Fail-closed when EntityManager is NOT injected: personType/personId/personName scrubbed on email notes.
        $ctrlNoEm = new NoteAccessControl($providerAllow, $meta);
        $noEmNote = $this->createNote(
            Note::TYPE_EMAIL_RECEIVED,
            [
                'emailId' => 'em-3',
                'emailName' => 'Public Subject',
                Note::DATA_ATTR_PERSON_TYPE => 'Contact',
                Note::DATA_ATTR_PERSON_ID => 'c-secret',
                Note::DATA_ATTR_PERSON_NAME => 'Secret CEO',
            ],
            'Case'
        );
        $ctrlNoEm->apply($noEmNote, $user);
        $this->assertObjectNotHasProperty(Note::DATA_ATTR_PERSON_NAME, $noEmNote->getData(), 'R34-F3: Must fail closed on personName when EntityManager is unavailable.');

        // 1d. Email scope READ denied (checkField defaults to true) -> scrub ALL email fields + relatedName.
        $aclMgrNoEmailScope = $this->createMock(AclManager::class);
        $aclMgrNoEmailScope->method('checkScope')->willReturnCallback(
            static fn (User $u, string $s): bool => $s !== Email::ENTITY_TYPE
        );
        $aclMgrNoEmailScope->method('getLevel')->willReturn(Table::LEVEL_NO);
        $aclMgrNoEmailScope->method('checkField')->willReturn(true);
        $aclMgrNoEmailScope->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclMgrNoEmailScope->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgrNoEmailScope->method('getScopeForbiddenLinkList')->willReturn([]);

        $providerNoEmailScope = $this->createMock(UserAclManagerProvider::class);
        $providerNoEmailScope->method('get')->with($user)->willReturn($aclMgrNoEmailScope);

        $ctrlNoEmailScope = new NoteAccessControl($providerNoEmailScope, $meta);
        $ctrlNoEmailScope->setEntityManager($em);

        $scopeDeniedNote = $this->createNote(
            Note::TYPE_EMAIL_RECEIVED,
            [
                'emailId' => 'em-2',
                'emailName' => 'Hidden By Email Scope',
                'hasAttachment' => true,
                'attachmentsIds' => ['att-9'],
                Note::DATA_ATTR_FROM_STRING => 'ceo@corp.test',
                Note::DATA_ATTR_PERSON_TYPE => 'Contact',
                Note::DATA_ATTR_PERSON_ID => 'c-secret',
                Note::DATA_ATTR_PERSON_NAME => 'Secret CEO',
            ],
            'Case',
            'Hidden body'
        );
        $scopeDeniedNote->set([
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-2',
            'relatedName' => 'Hidden By Email Scope',
            'attachmentsIds' => ['att-9'],
        ]);
        $ctrlNoEmailScope->apply($scopeDeniedNote, $user);

        $scopeDeniedData = $scopeDeniedNote->getData();
        $this->assertObjectNotHasProperty('emailName', $scopeDeniedData, 'R34-F3: Email scope read=no must scrub emailName.');
        $this->assertFalse($scopeDeniedNote->has('relatedName'), 'R34-F3: Email scope read=no must clear relatedName.');
        $this->assertFalse($scopeDeniedNote->has('post'), 'R34-F3: Email scope read=no must clear post.');
        $this->assertObjectNotHasProperty('attachmentsIds', $scopeDeniedData);
        $this->assertObjectNotHasProperty('hasAttachment', $scopeDeniedData);
        $this->assertFalse($scopeDeniedNote->has('attachmentsIds'));
        $this->assertObjectNotHasProperty(Note::DATA_ATTR_FROM_STRING, $scopeDeniedData);
        $this->assertObjectNotHasProperty(Note::DATA_ATTR_PERSON_NAME, $scopeDeniedData);

        // 1e. Email record READ denied (team/own scope, tryCheck=false) -> scrub ALL email fields + relatedName.
        $aclMgrNoEmailRecord = $this->createMock(AclManager::class);
        $aclMgrNoEmailRecord->method('checkScope')->willReturn(true);
        $aclMgrNoEmailRecord->method('getLevel')->willReturn(Table::LEVEL_TEAM);
        $aclMgrNoEmailRecord->method('tryCheck')->willReturn(false);
        $aclMgrNoEmailRecord->method('checkEntityRead')->willReturn(true);
        $aclMgrNoEmailRecord->method('checkField')->willReturn(true);
        $aclMgrNoEmailRecord->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclMgrNoEmailRecord->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclMgrNoEmailRecord->method('getScopeForbiddenLinkList')->willReturn([]);

        $providerNoEmailRecord = $this->createMock(UserAclManagerProvider::class);
        $providerNoEmailRecord->method('get')->with($user)->willReturn($aclMgrNoEmailRecord);

        $ctrlNoEmailRecord = new NoteAccessControl($providerNoEmailRecord, $meta);
        $ctrlNoEmailRecord->setEntityManager($em);

        $recordDeniedNote = $this->createNote(
            Note::TYPE_EMAIL_RECEIVED,
            [
                'emailId' => 'em-secret',
                'emailName' => 'Top Secret Merger',
                Note::DATA_ATTR_FROM_STRING => 'ceo@corp.test',
                Note::DATA_ATTR_PERSON_TYPE => 'Contact',
                Note::DATA_ATTR_PERSON_ID => 'c-secret',
                Note::DATA_ATTR_PERSON_NAME => 'Secret CEO',
            ],
            'Case',
            'Merger details'
        );
        $recordDeniedNote->set([
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-secret',
            'relatedName' => 'Top Secret Merger',
        ]);
        $ctrlNoEmailRecord->apply($recordDeniedNote, $user);

        $recordDeniedData = $recordDeniedNote->getData();
        $this->assertObjectNotHasProperty('emailName', $recordDeniedData, 'R34-F3: Denied Email record read must scrub emailName.');
        $this->assertFalse($recordDeniedNote->has('relatedName'), 'R34-F3: Denied Email record read must clear relatedName.');
        $this->assertFalse($recordDeniedNote->has('post'), 'R34-F3: Denied Email record read must clear post.');
        $this->assertObjectNotHasProperty(Note::DATA_ATTR_FROM_STRING, $recordDeniedData);
        $this->assertObjectNotHasProperty(Note::DATA_ATTR_PERSON_NAME, $recordDeniedData);

        // 1f. Missing/deleted Email under non-ALL level (LEVEL_TEAM) -> fail closed.
        $deletedEmailNote = $this->createNote(
            Note::TYPE_EMAIL_RECEIVED,
            [
                'emailId' => 'em-deleted',
                'emailName' => 'Deleted Secret Subject',
            ],
            'Case',
            'Deleted secret body'
        );
        $deletedEmailNote->set([
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-deleted',
            'relatedName' => 'Deleted Secret Subject',
        ]);
        $ctrlNoEmailRecord->apply($deletedEmailNote, $user);

        $this->assertObjectNotHasProperty('emailName', $deletedEmailNote->getData(), 'R34-F3: Missing Email under non-ALL scope must fail closed.');
        $this->assertFalse($deletedEmailNote->has('relatedName'));
        $this->assertFalse($deletedEmailNote->has('post'));

        // 2. TYPE_ASSIGN, TYPE_CREATE, and TYPE_STATUS scrubbing for forbidden assignedUser/assignedUsers/status.
        $aclMgrAssignStatus = $this->createMock(AclManager::class);
        $aclMgrAssignStatus->method('checkField')->willReturnCallback(
            static fn (User $u, string $s, string $f): bool => !in_array($f, ['assignedUser', 'assignedUsers', 'status'], true)
        );
        $aclMgrAssignStatus->method('getScopeForbiddenFieldList')->willReturn(['assignedUser', 'assignedUsers', 'status']);
        $aclMgrAssignStatus->method('getScopeForbiddenAttributeList')->willReturn(['assignedUserId', 'assignedUserName', 'assignedUsersIds', 'status']);
        $aclMgrAssignStatus->method('getScopeForbiddenLinkList')->willReturn(['assignedUsers']);

        $providerAS = $this->createMock(UserAclManagerProvider::class);
        $providerAS->method('get')->with($user)->willReturn($aclMgrAssignStatus);
        $ctrlAS = new NoteAccessControl($providerAS, $meta);

        $assignNote = $this->createNote(Note::TYPE_ASSIGN, [
            Note::DATA_ATTR_ASSIGNED_USER_ID => 'u-9',
            Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Secret Owner',
            Note::DATA_ATTR_ADDED_ASSIGNED_USERS => [['id' => 'u-9', 'name' => 'Secret Owner']],
            Note::DATA_ATTR_REMOVED_ASSIGNED_USERS => [['id' => 'u-8', 'name' => 'Old Owner']],
        ]);
        $ctrlAS->apply($assignNote, $user);
        $assignData = $assignNote->getData();
        $this->assertObjectNotHasProperty(Note::DATA_ATTR_ASSIGNED_USER_ID, $assignData, 'R34-F3: Forbidden assignedUser must scrub assignedUserId on Assign note.');
        $this->assertObjectNotHasProperty(Note::DATA_ATTR_ASSIGNED_USER_NAME, $assignData);
        $this->assertObjectNotHasProperty(Note::DATA_ATTR_ADDED_ASSIGNED_USERS, $assignData, 'R34-F3: Forbidden assignedUsers must scrub addedAssignedUsers.');
        $this->assertObjectNotHasProperty(Note::DATA_ATTR_REMOVED_ASSIGNED_USERS, $assignData);

        $createNote = $this->createNote(Note::TYPE_CREATE, [
            Note::DATA_ATTR_ASSIGNED_USER_ID => 'u-9',
            Note::DATA_ATTR_ASSIGNED_USER_NAME => 'Secret Owner',
            Note::DATA_ATTR_ASSIGNED_USERS => [['id' => 'u-9', 'name' => 'Secret Owner']],
            Note::DATA_ATTR_STATUS_FIELD => 'status',
            Note::DATA_ATTR_STATUS_VALUE => 'Escalated',
        ]);
        $ctrlAS->apply($createNote, $user);
        $createData = $createNote->getData();
        $this->assertObjectNotHasProperty(Note::DATA_ATTR_ASSIGNED_USER_ID, $createData, 'R34-F3: Forbidden assignedUser must be scrubbed on Create note.');
        $this->assertObjectNotHasProperty(Note::DATA_ATTR_ASSIGNED_USERS, $createData, 'R34-F3: Forbidden assignedUsers must be scrubbed on Create note.');
        $this->assertNull($createData->statusValue ?? null);

        // Legacy TYPE_CREATE note without explicit statusField -> falls back to scopes.<parentType>.statusField.
        $legacyCreateNote = $this->createNote(Note::TYPE_CREATE, [
            Note::DATA_ATTR_STATUS_VALUE => 'Escalated',
            'statusStyle' => 'danger',
        ]);
        $ctrlAS->apply($legacyCreateNote, $user);
        $legacyCreateData = $legacyCreateNote->getData();
        $this->assertNull($legacyCreateData->statusValue ?? null, 'R34-F3: Legacy Create note without statusField must use metadata statusField fallback.');
        $this->assertNull($legacyCreateData->statusStyle ?? null);

        $statusNote = $this->createNote(Note::TYPE_STATUS, [
            'field' => 'status',
            'value' => 'ConfidentialClosed',
            'style' => 'danger',
        ]);
        $ctrlAS->apply($statusNote, $user);
        $statusData = $statusNote->getData();
        $this->assertObjectNotHasProperty('value', $statusData, 'R34-F3: Forbidden status field must scrub value on Status note.');
        $this->assertObjectNotHasProperty('style', $statusData);
    }

    public function testAddressServiceEnforcesInboundEmailPermissionLimitEscapingAndTargetNameAcl(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $k): mixed => match ($k) {
                'emailAddressLookupEntityTypeList' => ['Contact'],
                'fullTextSearchMinLength' => 4,
                default => null,
            }
        );

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(
            static function (array $p): mixed {
                if ($p === ['scopes']) {
                    return [];
                }
                if ($p === ['entityDefs', 'Contact', 'fields', 'name', 'type']) {
                    return FieldType::PERSON_NAME;
                }

                return null;
            }
        );

        $textMeta = $this->createMock(TextMetadataProvider::class);
        $textMeta->method('hasFullTextSearch')->willReturn(false);

        $userRegular = $this->createMock(User::class);
        $userRegular->method('isPortal')->willReturn(false);
        $userRegular->method('getTeamIdList')->willReturn(['team-1']);

        // 1. groupEmailAccountPermission = 'no' -> InboundEmail must NEVER be queried or returned.
        $inboundRepoCallsNo = 0;
        $inboundRepoNo = $this->createMock(RDBRepository::class);
        $inboundRepoNo->method('select')->willReturnCallback(function () use (&$inboundRepoCallsNo): RDBSelectBuilder {
            $inboundRepoCallsNo++;
            $sb = $this->createMock(RDBSelectBuilder::class);
            $sb->method('where')->willReturnSelf();
            $sb->method('order')->willReturnSelf();
            $sb->method('limit')->willReturnSelf();
            $sb->method('find')->willReturn(new EntityCollection([], InboundEmail::ENTITY_TYPE));

            return $sb;
        });

        $emNo = $this->createMock(EntityManager::class);
        $emNo->method('getRDBRepository')->with(InboundEmail::ENTITY_TYPE)->willReturn($inboundRepoNo);

        $aclNo = $this->createMock(Acl::class);
        $aclNo->method('checkAdmin')->willReturn(false);
        $aclNo->method('checkScope')->willReturn(false);
        $aclNo->method('getPermissionLevel')->with(Permission::GROUP_EMAIL_ACCOUNT)->willReturn(Table::LEVEL_NO);

        $svcNo = new AddressService($config, $aclNo, $meta, $this->createMock(SelectBuilderFactory::class), $emNo, $userRegular, $textMeta);
        $resNo = $svcNo->searchInAddressBook('%', 10);
        $this->assertSame([], $resNo);
        $this->assertSame(0, $inboundRepoCallsNo, 'R34-F5: groupEmailAccountPermission=no must NOT query InboundEmail.');

        // 2. groupEmailAccountPermission = 'team' -> must filter status=Active, join teams, filter teamsMiddle.teamId,
        //    escape LIKE wildcard '%' -> '\%', and enforce limit(0, 15).
        $inboundQueryCapture = ['wheres' => [], 'joins' => [], 'distinct' => false, 'limit' => null];
        $inboundSbTeam = $this->createMock(RDBSelectBuilder::class);
        $inboundSbTeam->method('where')->willReturnCallback(static function (array $w) use ($inboundSbTeam, &$inboundQueryCapture): RDBSelectBuilder {
            $inboundQueryCapture['wheres'][] = $w;

            return $inboundSbTeam;
        });
        $inboundSbTeam->method('join')->willReturnCallback(static function (string $rel) use ($inboundSbTeam, &$inboundQueryCapture): RDBSelectBuilder {
            $inboundQueryCapture['joins'][] = $rel;

            return $inboundSbTeam;
        });
        $inboundSbTeam->method('distinct')->willReturnCallback(static function () use ($inboundSbTeam, &$inboundQueryCapture): RDBSelectBuilder {
            $inboundQueryCapture['distinct'] = true;

            return $inboundSbTeam;
        });
        $inboundSbTeam->method('order')->willReturnSelf();
        $inboundSbTeam->method('limit')->willReturnCallback(static function (?int $o, ?int $l) use ($inboundSbTeam, &$inboundQueryCapture): RDBSelectBuilder {
            $inboundQueryCapture['limit'] = [$o, $l];

            return $inboundSbTeam;
        });
        $inboundItem = new InboundEmail(InboundEmail::ENTITY_TYPE, [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'emailAddress' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $inboundItem->set(['id' => 'ie-1', 'name' => 'Support Inbox', 'emailAddress' => 'support@corp.test']);
        $inboundSbTeam->method('find')->willReturn(new EntityCollection([$inboundItem], InboundEmail::ENTITY_TYPE));

        $inboundRepoTeam = $this->createMock(RDBRepository::class);
        $inboundRepoTeam->method('select')->willReturn($inboundSbTeam);

        $emTeam = $this->createMock(EntityManager::class);
        $emTeam->method('getRDBRepository')->with(InboundEmail::ENTITY_TYPE)->willReturn($inboundRepoTeam);

        $aclTeam = $this->createMock(Acl::class);
        $aclTeam->method('checkAdmin')->willReturn(false);
        $aclTeam->method('checkScope')->willReturn(false);
        $aclTeam->method('getPermissionLevel')->with(Permission::GROUP_EMAIL_ACCOUNT)->willReturn(Table::LEVEL_TEAM);

        $svcTeam = new AddressService($config, $aclTeam, $meta, $this->createMock(SelectBuilderFactory::class), $emTeam, $userRegular, $textMeta);
        $resTeam = $svcTeam->searchInAddressBook('50%_off', 15);
        $this->assertCount(1, $resTeam);
        $this->assertSame(['teams'], $inboundQueryCapture['joins'], 'R34-F5: LEVEL_TEAM must join teams on InboundEmail.');
        $this->assertTrue($inboundQueryCapture['distinct']);
        $this->assertSame([0, 15], $inboundQueryCapture['limit'], 'R34-F5: InboundEmail search must enforce limit.');
        $flatWheres = array_merge(...$inboundQueryCapture['wheres']);
        $this->assertSame(InboundEmail::STATUS_ACTIVE, $flatWheres['status'] ?? null, 'R34-F5: InboundEmail search must filter status=Active.');
        $this->assertSame(['team-1'], $flatWheres['teamsMiddle.teamId'] ?? null, 'R34-F5: LEVEL_TEAM must restrict InboundEmail to user teams.');
        $this->assertSame('50\\%\\_off%', $flatWheres['emailAddress*'] ?? null, 'R34-F5: Must escape LIKE wildcards % and _ in InboundEmail query.');

        // 3. Contact.name read=no -> must NOT call withTextFilter(), must NOT select/order by name,
        //    must escape LIKE wildcards, and must return entityName => null (never leaking Contact name).
        $usedTextFilter = false;
        $builtContactSelect = null;

        $contactSb = $this->createMock(SelectBuilder::class);
        $contactSb->method('from')->willReturnSelf();
        $contactSb->method('withAccessControlFilter')->willReturnSelf();
        $contactSb->method('withTextFilter')->willReturnCallback(static function () use ($contactSb, &$usedTextFilter): SelectBuilder {
            $usedTextFilter = true;

            return $contactSb;
        });
        $contactSb->method('buildQueryBuilder')->willReturnCallback(static fn (): QuerySelectBuilder => QuerySelectBuilder::create()->from('Contact'));

        $sbfContact = $this->createMock(SelectBuilderFactory::class);
        $sbfContact->method('create')->willReturn($contactSb);

        $hiddenNameContact = new BaseEntity('Contact', [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'emailAddress' => ['type' => Entity::VARCHAR],
            ],
        ]);
        $hiddenNameContact->set(['id' => 'c-1', 'name' => 'Secret Full Name', 'emailAddress' => 'alice@corp.test']);

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('clone')->willReturnCallback(
            function (\Espo\ORM\Query\Select $q) use (&$builtContactSelect, $hiddenNameContact): RDBSelectBuilder {
                $builtContactSelect = $q->getRaw();
                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('find')->willReturn(new EntityCollection([$hiddenNameContact], 'Contact'));

                return $sb;
            }
        );

        $eaRepo = $this->createMock(EmailAddressRepository::class);
        $eaRepo->method('getEmailAddressData')->willReturn([
            (object) ['emailAddress' => 'alice@corp.test', 'primary' => true],
            (object) ['emailAddress' => 'alice-alt@corp.test', 'primary' => false],
        ]);

        $emContact = $this->createMock(EntityManager::class);
        $emContact->method('getRDBRepository')->with('Contact')->willReturn($contactRepo);
        $emContact->method('getRepository')->with('EmailAddress')->willReturn($eaRepo);

        $aclNoName = $this->createMock(Acl::class);
        $aclNoName->method('checkScope')->with('Contact', Table::ACTION_READ)->willReturn(true);
        $aclNoName->method('checkField')->willReturnCallback(
            static fn (string $s, string $f): bool => !in_array($f, ['name', 'firstName', 'lastName'], true)
        );
        $aclNoName->method('getScopeForbiddenFieldList')->willReturn(['name']);
        $aclNoName->method('getScopeForbiddenAttributeList')->willReturn(['name', 'firstName', 'lastName']);
        $aclNoName->method('getScopeForbiddenLinkList')->willReturn([]);

        $svcNoName = new AddressService($config, $aclNoName, $meta, $sbfContact, $emContact, $userRegular, $textMeta);
        $rows = $svcNoName->searchInEntityType('Contact', 'alice', 10);

        $this->assertFalse($usedTextFilter, 'R34-F5: Must NOT run withTextFilter() (searches forbidden name) when Contact.name is READ-forbidden.');
        $this->assertIsArray($builtContactSelect);
        $this->assertSame([['emailAddress', 'ASC']], $builtContactSelect['orderBy'] ?? null, 'R34-F5: Must order by emailAddress instead of forbidden name.');
        $this->assertCount(2, $rows);
        $this->assertNull($rows[0]['entityName'], 'R34-F5: Must NOT leak forbidden Contact.name in primary result.');
        $this->assertNull($rows[1]['entityName'], 'R34-F5: Must NOT leak forbidden Contact.name in secondary email result.');

        // 4. Contact.emailAddressData forbidden -> searchInEntityType throws Forbidden.
        $aclNoEmailAttr = $this->createMock(Acl::class);
        $aclNoEmailAttr->method('checkScope')->with('Contact', Table::ACTION_READ)->willReturn(true);
        $aclNoEmailAttr->method('checkField')->willReturn(true);
        $aclNoEmailAttr->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclNoEmailAttr->method('getScopeForbiddenAttributeList')->willReturn(['emailAddressData']);
        $aclNoEmailAttr->method('getScopeForbiddenLinkList')->willReturn([]);

        $svcNoEmailAttr = new AddressService($config, $aclNoEmailAttr, $meta, $sbfContact, $emContact, $userRegular, $textMeta);
        $threwNoEmail = false;
        try {
            $svcNoEmailAttr->searchInEntityType('Contact', 'alice', 10);
        } catch (Forbidden) {
            $threwNoEmail = true;
        }
        $this->assertTrue($threwNoEmail, 'R34-F5: Must block searchInEntityType when emailAddressData attribute is READ-forbidden.');
    }

    public function testNotificationRecordServiceLoadsNoteFieldsBeforeNoteAccessControl(): void
    {
        $user = $this->createMock(User::class);
        $events = [];

        $note = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([
                Note::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'type' => ['type' => Entity::VARCHAR],
                        'parentType' => ['type' => Entity::VARCHAR],
                        'parentId' => ['type' => Entity::FOREIGN_ID],
                        'parentName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                        'relatedType' => ['type' => Entity::VARCHAR],
                        'relatedId' => ['type' => Entity::FOREIGN_ID],
                        'relatedName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                        'post' => ['type' => Entity::TEXT],
                        'data' => ['type' => Entity::JSON_OBJECT],
                        'attachmentsIds' => ['type' => Entity::JSON_ARRAY, 'notStorable' => true],
                        'attachmentsNames' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
                        'attachmentsTypes' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
                    ],
                ],
            ])
            ->onlyMethods(['loadParentNameField', 'loadLinkMultipleField'])
            ->getMock();

        $note->set([
            'id' => 'note-notif-1',
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentType' => 'Case',
            'parentId' => 'case-1',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-1',
            'data' => (object) [
                'emailId' => 'em-1',
                'emailName' => 'Confidential Subject',
                'attachmentsIds' => ['att-1'],
            ],
            'post' => 'Confidential body',
        ]);

        $note->method('loadParentNameField')->willReturnCallback(
            static function (string $field) use ($note, &$events): void {
                $events[] = 'loadParent:' . $field;
                if ($field === Note::FIELD_RELATED) {
                    $note->set('relatedName', 'Confidential Subject');
                }
            }
        );
        $note->method('loadLinkMultipleField')->willReturnCallback(
            static function (string $field) use ($note, &$events): void {
                $events[] = 'loadLinkMultiple:' . $field;
                if ($field === 'attachments') {
                    $note->set('attachmentsIds', ['att-1']);
                }
            }
        );

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')->with('note-notif-1')->willReturn($note);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Note::class)->willReturn($noteRepo);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($this->createMock(RDBRepository::class));
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): Entity => new \Espo\Core\ORM\Entity($t, ['attributes' => ['id' => ['type' => Entity::ID]]]));

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkField')->willReturn(true);
        $acl->method('tryCheck')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('getScopeForbiddenFieldList')->willReturn([]);
        $acl->method('getScopeForbiddenAttributeList')->willReturn([]);

        $noteAcl = $this->createMock(NoteAccessControl::class);
        $noteAcl->expects($this->once())
            ->method('apply')
            ->with($note, $user)
            ->willReturnCallback(static function (Note $n) use (&$events): void {
                $events[] = 'applyAcl';
                $n->clear('relatedName');
                $n->clear('attachmentsIds');
            });

        $svc = new NotificationRecordService(
            $em,
            $acl,
            $this->createMock(Metadata::class),
            $noteAcl,
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );

        $notification = $this->getMockBuilder(Notification::class)
            ->setConstructorArgs([
                Notification::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => Entity::ID],
                        'type' => ['type' => Entity::VARCHAR],
                        'relatedId' => ['type' => Entity::FOREIGN_ID],
                        'relatedType' => ['type' => Entity::VARCHAR],
                        'data' => ['type' => Entity::JSON_OBJECT],
                        'noteData' => ['type' => Entity::JSON_OBJECT, 'notStorable' => true],
                    ],
                ],
            ])
            ->onlyMethods(['getRelated', 'getCreatedBy'])
            ->getMock();
        $notification->method('getRelated')->willReturn(null);
        $notification->method('getCreatedBy')->willReturn(null);
        $notification->set([
            'id' => 'notif-1',
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'note-notif-1',
            'data' => (object) ['noteId' => 'note-notif-1'],
        ]);

        $collection = new EntityCollection([$notification], Notification::ENTITY_TYPE);
        $count = 1;

        $rm = new ReflectionMethod($svc, 'prepareListItem');
        $rm->invokeArgs($svc, [$notification, 0, $collection, &$count, $user]);

        $this->assertSame('applyAcl', end($events), 'Notification\RecordService must run loadNoteFields() BEFORE noteAccessControl->apply().');
        $noteData = $notification->get('noteData');
        $this->assertIsObject($noteData);
        $this->assertObjectNotHasProperty('relatedName', $noteData, 'Notification noteData must not re-populate cleared relatedName.');
        $this->assertObjectNotHasProperty('attachmentsIds', $noteData, 'Notification noteData must not re-populate cleared attachmentsIds.');
    }
}
