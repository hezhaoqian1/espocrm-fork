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
 ************************************************************************/

namespace tests\unit\Espo\Tools\Notification;

use Espo\Classes\Acl\Attachment\AccessChecker as CrmAttachmentAccessChecker;
use Espo\Classes\Acl\Note\AccessChecker as CrmNoteAccessChecker;
use Espo\Classes\AclPortal\Attachment\AccessChecker as PortalAttachmentAccessChecker;
use Espo\Classes\AclPortal\Note\AccessChecker as PortalNoteAccessChecker;
use Espo\Core\Acl;
use Espo\Core\Acl\DefaultAccessChecker as CrmDefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Portal\Acl as PortalAcl;
use Espo\Core\Portal\Acl\DefaultAccessChecker as PortalDefaultAccessChecker;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Select\Where\Scanner;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\User;
use Espo\ORM\BaseEntity;
use Espo\ORM\CollectionFactory;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Query\Query;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\QueryComposer\QueryComposerWrapper;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\SthCollection;
use Espo\ORM\Type\AttributeType;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Stream\MassNotePreparator;
use Espo\Tools\Stream\NoteAccessControl;
use Espo\Tools\Stream\RecordService as StreamRecordService;
use Espo\Tools\Stream\RecordService\Helper as StreamHelper;
use Espo\Tools\Stream\RecordService\NoteHelper;
use Espo\Tools\Stream\RecordService\QueryHelper;
use Espo\Tools\Stream\Service as StreamService;
use Espo\Tools\Stream\UserRecordService;
use Espo\Tools\User\PreferencesProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use stdClass;

/**
 * Wave #174: Closure of all 5 verified defects from #170-#172 strict quality audit + QA #170/#172 audit findings.
 */
class Wave174Audit170To172HardeningTest extends TestCase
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
        $note->method('getTargetType')->willReturn($attrs['targetType'] ?? null);
        $note->method('getCreatedById')->willReturn($attrs['createdById'] ?? null);
        $note->method('isInternal')->willReturn((bool) ($attrs['isInternal'] ?? false));
        $note->method('isGlobal')->willReturn((bool) ($attrs['isGlobal'] ?? false));
        $note->method('getNumber')->willReturn((int) ($attrs['number'] ?? 1));
        $note->method('getData')->willReturn($attrs['data'] ?? new stdClass());
        $note->method('get')->willReturnCallback(
            static fn (string $k): mixed => $attrs[$k] ?? ($k === 'id' ? $id : ($k === 'type' ? $type : null))
        );

        return $note;
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function makeRealNote(string $id, string $type, array $attrs = []): Note
    {
        $note = $this->getMockBuilder(Note::class)
            ->setConstructorArgs([
                Note::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'type' => ['type' => AttributeType::VARCHAR],
                        'post' => ['type' => AttributeType::TEXT],
                        'data' => ['type' => AttributeType::JSON_OBJECT],
                        'parentType' => ['type' => AttributeType::VARCHAR],
                        'parentId' => ['type' => AttributeType::FOREIGN_ID],
                        'parentName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                        'relatedType' => ['type' => AttributeType::VARCHAR],
                        'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                        'relatedName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                        'createdById' => ['type' => AttributeType::FOREIGN_ID],
                        'createdByName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                        'createdByGender' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                        'modifiedById' => ['type' => AttributeType::FOREIGN_ID],
                        'modifiedByName' => ['type' => AttributeType::VARCHAR, 'notStorable' => true],
                        'attachmentsIds' => ['type' => AttributeType::JSON_ARRAY, 'notStorable' => true],
                        'attachmentsNames' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                        'attachmentsTypes' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                    ],
                ],
            ])
            ->onlyMethods(['loadParentNameField', 'loadLinkMultipleField'])
            ->getMock();
        $note->set(array_merge(['id' => $id, 'type' => $type], $attrs));
        $note->setAsFetched();

        return $note;
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function makeAttachmentMock(string $id, array $attrs = []): Attachment
    {
        $att = $this->createMock(Attachment::class);
        $att->method('getId')->willReturn($id);
        $att->method('getParentType')->willReturn($attrs['parentType'] ?? null);
        $att->method('getParentId')->willReturn($attrs['parentId'] ?? null);
        $att->method('getParent')->willReturn(null);
        $att->method('getRelatedType')->willReturn($attrs['relatedType'] ?? null);
        $att->method('getRelatedId')->willReturn($attrs['relatedId'] ?? null);
        $att->method('getRelated')->willReturn(null);
        $att->method('getTargetField')->willReturn($attrs['targetField'] ?? null);
        $att->method('getRole')->willReturn($attrs['role'] ?? Attachment::ROLE_ATTACHMENT);
        $att->method('getCreatedBy')->willReturn(null);
        $att->method('get')->willReturnCallback(
            static fn (string $k): mixed => $attrs[$k] ?? ($k === 'id' ? $id : null)
        );

        return $att;
    }

    private function makeDefs(): Defs
    {
        $entityDefs = $this->createMock(EntityDefs::class);
        $entityDefs->method('getParam')->willReturn(null);

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturn(true);
        $defs->method('getEntity')->willReturn($entityDefs);

        return $defs;
    }

    /**
     * Defect 1 [CRITICAL]: Notification\RecordService::resolveUserAcl() must reject Portal/CRM ACL
     * context mismatches across 7-arg BC, same-user, and AclManager paths.
     */
    public function testDefect1ResolveUserAclRejectsCrossContextPortalAndCrmAcl(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);

        $crmUser = $this->createMock(User::class);
        $crmUser->method('getId')->willReturn('u-crm');
        $crmUser->method('isPortal')->willReturn(false);

        $crmAcl = $this->createMock(Acl::class);
        $portalAcl = $this->createMock(PortalAcl::class);
        $portalAclMgr = $this->createMock(PortalAclManager::class);

        $makeSvc = fn (Acl $acl): NotificationRecordService => new NotificationRecordService(
            $this->createMock(EntityManager::class),
            $acl,
            $this->createMock(Metadata::class),
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );

        // 1a. 7-arg BC (no setUser, no setAclManager) with CRM Acl for Portal user -> MUST throw Forbidden!
        $svc7ArgCrm = $makeSvc($crmAcl);
        $ref = new ReflectionMethod($svc7ArgCrm, 'resolveUserAcl');
        $threw7ArgPortalInCrm = false;
        try {
            $ref->invoke($svc7ArgCrm, $portalUser);
        } catch (Forbidden) {
            $threw7ArgPortalInCrm = true;
        }
        $this->assertTrue($threw7ArgPortalInCrm, 'Defect 1: 7-arg BC RecordService with CRM Acl MUST reject Portal user with Forbidden.');

        // 1a positive control: 7-arg BC with PortalAcl for Portal user -> allowed!
        $svc7ArgPortal = $makeSvc($portalAcl);
        $this->assertSame($portalAcl, $ref->invoke($svc7ArgPortal, $portalUser));

        // 1b. Same-user mismatch: Portal user with CRM Acl -> Forbidden; CRM user with PortalAcl -> Forbidden!
        $svcSamePortalMismatch = $makeSvc($crmAcl);
        $svcSamePortalMismatch->setUser($portalUser);
        $threwSamePortal = false;
        try {
            $ref->invoke($svcSamePortalMismatch, $portalUser);
        } catch (Forbidden) {
            $threwSamePortal = true;
        }
        $this->assertTrue($threwSamePortal, 'Defect 1: Same-user Portal target with non-Portal Acl MUST throw Forbidden.');

        $svcSameCrmMismatch = $makeSvc($portalAcl);
        $svcSameCrmMismatch->setUser($crmUser);
        $threwSameCrm = false;
        try {
            $ref->invoke($svcSameCrmMismatch, $crmUser);
        } catch (Forbidden) {
            $threwSameCrm = true;
        }
        $this->assertTrue($threwSameCrm, 'Defect 1: Same-user CRM target with PortalAcl MUST throw Forbidden.');

        // 1c. CRM user with PortalAclManager -> MUST throw Forbidden!
        $svcCrmInPortalMgr = $makeSvc($portalAcl);
        $svcCrmInPortalMgr->setAclManager($portalAclMgr);
        $threwCrmInPortalMgr = false;
        try {
            $ref->invoke($svcCrmInPortalMgr, $crmUser);
        } catch (Forbidden) {
            $threwCrmInPortalMgr = true;
        }
        $this->assertTrue($threwCrmInPortalMgr, 'Defect 1: CRM user evaluated via PortalAclManager MUST throw Forbidden.');
    }

    /**
     * Defect 2 [HIGH]: Attachment AccessCheckers (CRM & Portal) dual-linked $related targetField,
     * Email role check with non-empty targetField, half-pair rejection, 4-arg BC null metadata fail-closed,
     * and CRM effective admin shortcut.
     */
    public function testDefect2AttachmentAccessCheckersEnforceDualRelatedFieldEmailRoleHalfPairAndNullMetadataFailClosed(): void
    {
        $crmUser = $this->createMock(User::class);
        $crmUser->method('getId')->willReturn('u-crm');
        $crmUser->method('isEffectiveAdmin')->willReturn(false);
        $crmUser->method('isPortal')->willReturn(false);

        $adminUser = $this->createMock(User::class);
        $adminUser->method('getId')->willReturn('u-admin');
        $adminUser->method('isEffectiveAdmin')->willReturn(true);
        $adminUser->method('isPortal')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        $contact = $this->createMock(Entity::class);
        $contact->method('getId')->willReturn('con-1');
        $contact->method('getEntityType')->willReturn('Contact');

        $email = new Email(Email::ENTITY_TYPE, ['attributes' => ['id' => ['type' => AttributeType::ID]]]);
        $email->set('id', 'em-1');
        $email->setAsFetched();

        $hardDeletedCaseNote = $this->makeNoteMock('n-hd-case', Note::TYPE_CREATE_RELATED, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => 'Case',
            'relatedId' => 'case-hd',
        ]);
        $otherUser = $this->createMock(User::class);
        $otherUser->method('getId')->willReturn('u-other');

        $targetUsersNote = $this->makeNoteMock('n-tu', Note::TYPE_POST, [
            'targetType' => Note::TARGET_USERS,
            'createdById' => 'u-other',
        ]);
        $targetUsersNote->method('getLinkMultipleIdList')->with('users')->willReturn(['u-other']);

        $emptySb = $this->createMock(RDBSelectBuilder::class);
        $emptySb->method('findOne')->willReturn(null);
        $rdbRepo = $this->createMock(RDBRepository::class);
        $rdbRepo->method('clone')->willReturn($emptySb);

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getDefs')->willReturn($this->makeDefs());
        $em->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'Account:acc-1' => $account,
            'Contact:con-1' => $contact,
            'Email:em-1' => $email,
            'Note:n-hd-case' => $hardDeletedCaseNote,
            'Note:n-tu' => $targetUsersNote,
            'User:u-other' => $otherUser,
            default => null,
        });

        $checkFieldCb = static function (User $u, string $scope, string $field, string $action): bool {
            // Contact.secretFile is forbidden; Email.attachments is forbidden; Account.secretFile & Email.body are allowed.
            if ($scope === 'Contact' && $field === 'secretFile') {
                return false;
            }
            if ($scope === Email::ENTITY_TYPE && $field === 'attachments') {
                return false;
            }

            return true;
        };

        $crmAclMgr = $this->createMock(AclManager::class);
        $crmAclMgr->method('tryCheck')->willReturn(true);
        $crmAclMgr->method('checkScope')->willReturn(true);
        $crmAclMgr->method('checkField')->willReturnCallback($checkFieldCb);
        $crmAclMgr->method('getScopeForbiddenFieldList')->willReturn([]);
        $crmAclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        $crmAclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $crmAclMgr->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $portalAclMgr = $this->createMock(PortalAclManager::class);
        $portalAclMgr->method('tryCheck')->willReturn(true);
        $portalAclMgr->method('checkScope')->willReturn(true);
        $portalAclMgr->method('checkField')->willReturnCallback($checkFieldCb);
        $portalAclMgr->method('getScopeForbiddenFieldList')->willReturn([]);
        $portalAclMgr->method('getScopeForbiddenAttributeList')->willReturn([]);
        $portalAclMgr->method('getScopeForbiddenLinkList')->willReturn([]);
        $portalAclMgr->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $scopeData = ScopeData::fromRaw((object) ['read' => Table::LEVEL_ALL]);

        // Deliberately do NOT call setMetadata() to verify 4-arg BC fail-closed!
        $crmAttChecker = new CrmAttachmentAccessChecker(
            $this->createMock(CrmDefaultAccessChecker::class),
            $crmAclMgr,
            $em,
            $this->createMock(StreamService::class),
        );
        $portalAttChecker = new PortalAttachmentAccessChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $portalAclMgr,
            $em,
            $this->createMock(StreamService::class),
        );
        $crmNoteChecker = new CrmNoteAccessChecker(
            $this->createMock(CrmDefaultAccessChecker::class),
            $crmAclMgr,
            $em,
            $this->createMock(Config::class),
        );
        $portalNoteChecker = new PortalNoteAccessChecker(
            $this->createMock(PortalDefaultAccessChecker::class),
            $portalAclMgr,
            $em,
            $this->createMock(Config::class),
        );

        // 2a. Dual-linked parent=Account, related=Contact, targetField=secretFile (forbidden on Contact!) -> MUST deny!
        $attDualRelatedField = $this->makeAttachmentMock('att-dual', [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => 'Contact',
            'relatedId' => 'con-1',
            'targetField' => 'secretFile',
        ]);
        $this->assertFalse($crmAttChecker->checkEntityRead($crmUser, $attDualRelatedField, $scopeData), 'Defect 2a: CRM Attachment AccessChecker must check targetField on dual-linked $related.');
        $this->assertFalse($portalAttChecker->checkEntityRead($portalUser, $attDualRelatedField, $scopeData), 'Defect 2a: Portal Attachment AccessChecker must check targetField on dual-linked $related.');

        // 2b. Email parent with role=Attachment and targetField='body' (Email.attachments=no, Email.body=yes) -> MUST deny!
        $attEmailMismatchField = $this->makeAttachmentMock('att-em-role', [
            'parentType' => Email::ENTITY_TYPE,
            'parentId' => 'em-1',
            'targetField' => 'body',
            'role' => Attachment::ROLE_ATTACHMENT,
        ]);
        $this->assertFalse($crmAttChecker->checkEntityRead($crmUser, $attEmailMismatchField, $scopeData), 'Defect 2b: CRM Attachment AccessChecker must still enforce Email role ACL even when targetField is non-empty.');
        $this->assertFalse($portalAttChecker->checkEntityRead($portalUser, $attEmailMismatchField, $scopeData), 'Defect 2b: Portal Attachment AccessChecker must still enforce Email role ACL even when targetField is non-empty.');

        // 2c. Malformed one-sided half-pair -> MUST deny!
        $attHalfPair = $this->makeAttachmentMock('att-half', [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'relatedType' => 'Contact',
            'relatedId' => null,
        ]);
        $this->assertFalse($crmAttChecker->checkEntityRead($crmUser, $attHalfPair, $scopeData), 'Defect 2c: CRM Attachment AccessChecker must reject one-sided half-pair relatedType without relatedId.');
        $this->assertFalse($portalAttChecker->checkEntityRead($portalUser, $attHalfPair, $scopeData), 'Defect 2c: Portal Attachment AccessChecker must reject one-sided half-pair relatedType without relatedId.');

        // 2d. 4-arg BC ($metadata === null) -> hard-deleted related record MUST fail closed on all 4 checkers!
        $attHdCase = $this->makeAttachmentMock('att-hd', ['parentType' => Note::ENTITY_TYPE, 'parentId' => 'n-hd-case']);
        $this->assertFalse($crmNoteChecker->checkEntityRead($crmUser, $hardDeletedCaseNote, $scopeData), 'Defect 2d: 4-arg BC CRM Note AccessChecker without metadata must fail closed on hard-deleted related.');
        $this->assertFalse($portalNoteChecker->checkEntityRead($portalUser, $hardDeletedCaseNote, $scopeData), 'Defect 2d: 4-arg BC Portal Note AccessChecker without metadata must fail closed on hard-deleted related.');
        $this->assertFalse($crmAttChecker->checkEntityRead($crmUser, $attHdCase, $scopeData), 'Defect 2d: 4-arg BC CRM Attachment AccessChecker without metadata must fail closed on hard-deleted related.');
        $this->assertFalse($portalAttChecker->checkEntityRead($portalUser, $attHdCase, $scopeData), 'Defect 2d: 4-arg BC Portal Attachment AccessChecker without metadata must fail closed on hard-deleted related.');

        // 2e. QA #170 M4: Effective CRM Admin must be allowed to read attachments on other users' TARGET_USERS notes!
        $attAdminTu = $this->makeAttachmentMock('att-tu', ['parentType' => Note::ENTITY_TYPE, 'parentId' => 'n-tu']);
        $this->assertTrue($crmAttChecker->checkEntityRead($adminUser, $attAdminTu, $scopeData), 'QA #170 M4: CRM Attachment AccessChecker must allow effective CRM admin.');
    }

    /**
     * Defect 3 [HIGH]: Stream\NoteAccessControl must run applyEmailNote() on Update/Create/Assign/Status notes,
     * scrub createdBy* on non-Email-typed email-backed notes when sender is scrubbed, honor attachmentsNames/Types,
     * and fail closed on soft-deleted Email under Email READ=all.
     */
    public function testDefect3NoteAccessControlScrubsEmailOnUpdateCreateAssignStatusNonEmailCreatedByAndSoftDeletedEmail(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(false);

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getEntityById')->willReturn(null); // soft-deleted Email!

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturn(null);

        // 3a. TYPE_UPDATE with data->emailId when Email READ=no MUST still scrub email metadata!
        $aclNoEmail = $this->createMock(AclManager::class);
        $aclNoEmail->method('checkScope')->willReturnCallback(static fn (User $u, string $s): bool => $s !== Email::ENTITY_TYPE);
        $aclNoEmail->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclNoEmail->method('getScopeForbiddenAttributeList')->willReturn([]);
        $aclNoEmail->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclNoEmail->method('checkField')->willReturn(true);
        $aclNoEmail->method('getLevel')->willReturnCallback(static fn (User $u, string $s): string => $s === Email::ENTITY_TYPE ? Table::LEVEL_NO : Table::LEVEL_ALL);

        $uampNoEmail = $this->createMock(UserAclManagerProvider::class);
        $uampNoEmail->method('get')->willReturn($aclNoEmail);

        $nacNoEmail = new NoteAccessControl($uampNoEmail, $meta);
        $nacNoEmail->setEntityManager($em);

        $updateWithEmail = $this->makeRealNote('n-upd-em', Note::TYPE_UPDATE, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'post' => 'secret email body',
            'data' => (object) ['fields' => [], 'emailId' => 'em-sec', 'emailName' => 'Secret Subject', 'fromString' => 'ceo@corp.test'],
        ]);
        $nacNoEmail->apply($updateWithEmail, $user);
        $this->assertFalse(property_exists($updateWithEmail->getData(), 'emailId'), 'Defect 3a: TYPE_UPDATE must not skip applyEmailNote() when data->emailId is present.');
        $this->assertFalse(property_exists($updateWithEmail->getData(), 'emailName'));
        $this->assertFalse(property_exists($updateWithEmail->getData(), 'fromString'));

        // 3b & 3c & 3d. Email READ=all:
        // - Post with relatedType=Email + fromString when Email.from forbidden -> clears createdBy*
        // - Email.attachmentsNames forbidden -> clears attachmentsIds/Names/Types
        // - EmailReceived pointing to soft-deleted Email ($em->getEntityById returns null) -> fails closed (scrubs!)
        $liveEmail = $this->createMock(Email::class);
        $liveEmail->method('getId')->willReturn('em-live');

        $emLive = $this->createMock(EntityManager::class);
        $emLive->method('hasRepository')->willReturn(true);
        $emLive->method('getRepository')->willReturn($rdbRepo);
        $emLive->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => $id === 'em-live' ? $liveEmail : null);

        $aclAllEmail = $this->createMock(AclManager::class);
        $aclAllEmail->method('checkScope')->willReturn(true);
        $aclAllEmail->method('tryCheck')->willReturn(true);
        $aclAllEmail->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclAllEmail->method('getScopeForbiddenFieldList')->willReturn([]);
        $aclAllEmail->method('getScopeForbiddenAttributeList')->willReturnCallback(
            static fn (User $u, string $s): array => $s === Email::ENTITY_TYPE ? ['attachmentsNames'] : []
        );
        $aclAllEmail->method('getScopeForbiddenLinkList')->willReturn([]);
        $aclAllEmail->method('checkField')->willReturnCallback(
            static fn (User $u, string $s, string $f): bool => !($s === Email::ENTITY_TYPE && $f === 'from')
        );

        $uampAllEmail = $this->createMock(UserAclManagerProvider::class);
        $uampAllEmail->method('get')->willReturn($aclAllEmail);

        $nacAll = new NoteAccessControl($uampAllEmail, $meta);
        $nacAll->setEntityManager($emLive);

        $postEmailBacked = $this->makeRealNote('n-post-em', Note::TYPE_POST, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-live',
            'createdById' => 'u-sender',
            'createdByName' => 'Alice Sender',
            'attachmentsIds' => ['att-1'],
            'data' => (object) ['emailId' => 'em-live', 'fromString' => 'alice@corp.test', 'attachmentsIds' => ['att-1']],
        ]);
        $nacAll->apply($postEmailBacked, $user);
        $this->assertFalse($postEmailBacked->has('createdById'), 'Defect 3b: Non-Email-typed email-backed note with fromString must clear createdById when Email.from is forbidden.');
        $this->assertFalse($postEmailBacked->has('attachmentsIds'), 'Defect 3c: Forbidden Email.attachmentsNames attribute must scrub note attachments.');

        $softDeletedEmailNote = $this->makeRealNote('n-softdel-em', Note::TYPE_EMAIL_RECEIVED, [
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => 'em-deleted',
            'post' => 'Deleted email secret body',
            'data' => (object) ['emailId' => 'em-deleted', 'emailName' => 'Deleted Secret'],
        ]);
        $nacAll->apply($softDeletedEmailNote, $user);
        $this->assertFalse($softDeletedEmailNote->has('post'), 'Defect 3d: Non-admin with Email READ=all must fail closed (scrub) when referenced Email is soft-deleted.');
        $this->assertFalse(property_exists($softDeletedEmailNote->getData(), 'emailName'));
    }

    /**
     * Defect 4 [HIGH]: Notification\RecordService must detect Portal phpOnly scopes, route Note.parentType
     * phpOnly scopes symmetrically between NoteGroup/Rest/GroupAllService, and scrub outer Email.from &
     * attachments for relatedType='Email'/data->emailId notes.
     */
    public function testDefect4NotificationRecordServiceRoutesNoteParentTypePhpOnlyPortalScopesAndScrubsOuterEmailBackedNotes(): void
    {
        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);

        $portalAcl = $this->createMock(PortalAcl::class);
        $portalAcl->method('checkAdmin')->willReturn(false);
        $portalAcl->method('checkScope')->willReturn(true);
        $portalAcl->method('getLevel')->willReturnCallback(
            static fn (string $scope, string $action): string => $scope === 'PortalCustom' ? Table::LEVEL_NO : Table::LEVEL_ALL
        );

        $meta = $this->createMock(Metadata::class);
        $meta->method('get')->willReturnCallback(static function (mixed $key, mixed $default = null): mixed {
            if ($key === 'scopes') {
                return [
                    'PortalCustom' => ['entity' => true, 'object' => true, 'stream' => true],
                    Note::ENTITY_TYPE => ['entity' => true],
                ];
            }
            if ($key === ['aclDefs', 'PortalCustom', 'portalAccessCheckerClassName']) {
                return 'Espo\\Classes\\AclPortal\\Custom\\AccessChecker';
            }

            return $default;
        });

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($rdbRepo);

        $svc = new NotificationRecordService(
            $em,
            $portalAcl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $svc->setUser($portalUser);

        $refPhpOnly = new ReflectionMethod($svc, 'getPhpOnlyRestrictedScopes');
        $phpOnly = $refPhpOnly->invoke($svc);
        $this->assertContains('PortalCustom', $phpOnly, 'Defect 4a: getPhpOnlyRestrictedScopes() must recognize portalAccessCheckerClassName for PortalAcl.');

        $dumpRaw = static function (mixed $v) use (&$dumpRaw): mixed {
            if ($v instanceof Select) {
                return $dumpRaw($v->getRaw());
            }
            if ($v instanceof \Espo\ORM\Query\Part\WhereItem) {
                return $dumpRaw($v->getRaw());
            }
            if (is_array($v)) {
                return array_map($dumpRaw, $v);
            }

            return $v;
        };
        $partWhere = $svc->getNoteGroupPartitionWhere($portalUser);
        $partJson = (string) json_encode($dumpRaw($partWhere));
        $this->assertStringContainsString('"parentType=":["PortalCustom"]', $partJson, 'Defect 4a: getNoteGroupPartitionWhere() must route Note.parentType IN phpOnlyRestrictedScopes out of NoteGroup.');

        // 4b. Outer Notification wrapping Post note with data->emailId when Email.from=no & Email.attachments=no
        $crmUser = $this->createMock(User::class);
        $crmUser->method('getId')->willReturn('u-crm');
        $crmUser->method('isPortal')->willReturn(false);
        $crmUser->method('isEffectiveAdmin')->willReturn(false);

        $crmAcl = $this->createMock(Acl::class);
        $crmAcl->method('checkAdmin')->willReturn(false);
        $crmAcl->method('checkScope')->willReturn(true);
        $crmAcl->method('tryCheck')->willReturn(true);
        $crmAcl->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $crmAcl->method('getScopeForbiddenFieldList')->willReturnCallback(
            static fn (string $s): array => $s === Email::ENTITY_TYPE ? ['from', 'attachments'] : []
        );
        $crmAcl->method('getScopeForbiddenAttributeList')->willReturn([]);
        $crmAcl->method('getScopeForbiddenLinkList')->willReturn([]);
        $crmAcl->method('checkField')->willReturnCallback(
            static fn (string $s, string $f): bool => !($s === Email::ENTITY_TYPE && in_array($f, ['from', 'attachments'], true))
        );

        $postNote = $this->makeRealNote('n-post-em-notif', Note::TYPE_POST, [
            'parentType' => 'Account',
            'parentId' => 'acc-1',
            'data' => (object) ['emailId' => 'em-1', 'fromString' => 'ceo@corp.test'],
            'attachmentsIds' => ['att-1'],
        ]);

        $notif = $this->getMockBuilder(Notification::class)
            ->setConstructorArgs([
                Notification::ENTITY_TYPE,
                [
                    'attributes' => [
                        'id' => ['type' => AttributeType::ID],
                        'type' => ['type' => AttributeType::VARCHAR],
                        'relatedType' => ['type' => AttributeType::VARCHAR],
                        'relatedId' => ['type' => AttributeType::FOREIGN_ID],
                        'relatedParentType' => ['type' => AttributeType::VARCHAR],
                        'relatedParentId' => ['type' => AttributeType::FOREIGN_ID],
                        'userId' => ['type' => AttributeType::FOREIGN_ID],
                        'data' => ['type' => AttributeType::JSON_OBJECT],
                        'noteData' => ['type' => AttributeType::JSON_OBJECT, 'notStorable' => true],
                    ],
                ],
            ])
            ->onlyMethods(['getRelated', 'getRelatedParent', 'getCreatedBy'])
            ->getMock();
        $notif->method('getRelated')->willReturn(\Espo\Core\Field\LinkParent::create(Note::ENTITY_TYPE, 'n-post-em-notif'));
        $notif->method('getRelatedParent')->willReturn(\Espo\Core\Field\LinkParent::create('Account', 'acc-1'));
        $notif->method('getCreatedBy')->willReturn(null);
        $notif->set([
            'id' => 'notif-1',
            'type' => Notification::TYPE_NOTE,
            'relatedType' => Note::ENTITY_TYPE,
            'relatedId' => 'n-post-em-notif',
            'relatedParentType' => 'Account',
            'relatedParentId' => 'acc-1',
            'userId' => 'u-crm',
            'data' => (object) ['fromString' => 'ceo@corp.test', 'personName' => 'CEO', 'createdByName' => 'CEO'],
        ]);
        $notif->setAsFetched();

        $liveEmail = $this->createMock(Email::class);
        $liveEmail->method('getId')->willReturn('em-1');
        $liveAcc = $this->createMock(Entity::class);
        $liveAcc->method('getId')->willReturn('acc-1');

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')->willReturnCallback(
            static fn (string $id): ?Note => $id === 'n-post-em-notif' ? $postNote : null
        );

        $emNotif = $this->createMock(EntityManager::class);
        $emNotif->method('hasRepository')->willReturn(true);
        $emNotif->method('getRepository')->willReturn($rdbRepo);
        $emNotif->method('getRDBRepositoryByClass')->willReturn($noteRepo);
        $emNotif->method('getEntityById')->willReturnCallback(static fn (string $t, string $id): ?Entity => match ("$t:$id") {
            'Note:n-post-em-notif' => $postNote,
            'Email:em-1' => $liveEmail,
            'Account:acc-1' => $liveAcc,
            default => null,
        });

        $svcNotif = new NotificationRecordService(
            $emNotif,
            $crmAcl,
            $meta,
            $this->createMock(NoteAccessControl::class),
            $this->createMock(SelectBuilderFactory::class),
            $this->createMock(Config::class),
            $this->createMock(PreferencesProvider::class),
        );
        $svcNotif->setUser($crmUser);

        $notifCollection = new EntityCollection([$notif], Notification::ENTITY_TYPE);
        $svcNotif->prepareCollection($notifCollection, $crmUser);
        $this->assertCount(1, $notifCollection, 'Defect 4b: Readable Post notification wrapping readable Email must remain in collection.');
        $outerData = $notif->getData();
        $this->assertFalse(property_exists($outerData, 'fromString'), 'Defect 4b: Outer Notification wrapping data->emailId Post note must scrub outer fromString when Email.from is forbidden.');
        $noteData = $notif->get('noteData');
        $this->assertFalse(is_object($noteData) && property_exists($noteData, 'attachmentsIds'), 'Defect 4b: Notification loadNoteFields() must clear attachments on data->emailId Post note when Email.attachments is forbidden.');
    }

    /**
     * Defect 5 [HIGH] (QA #172 HIGH-1 & M1):
     * 5a. Stream\RecordService::find() under Email READ=all (non-admin) must NOT treat data=NULL
     *     relatedType='Email' notes as safe — soft-deleted Email notes with data=NULL must be excluded!
     * 5b. Same-user UserRecordService::find() must deny parentless Email-typed notes with empty emailId
     *     under Email READ=own and parentless non-Email relatedType notes denied by ACL.
     */
    public function testDefect5StreamRecordServiceReadAllDeletedRelatedEmailAndUserRecordServiceSameUserRelatedAcl(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-self');
        $user->method('isPortal')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('getTeamIdList')->willReturn([]);

        $account = $this->createMock(Entity::class);
        $account->method('getId')->willReturn('acc-1');
        $account->method('getEntityType')->willReturn('Account');

        // 5a. Stream\RecordService::find() with Email READ=all (non-admin): candidate scan query MUST NOT
        //     let relatedType='Email' + data=NULL satisfy $safeAlreadyVerifiedGuard!
        $aclAllEmail = $this->createMock(Acl::class);
        $aclAllEmail->method('checkAdmin')->willReturn(false);
        $aclAllEmail->method('checkScope')->willReturn(true);
        $aclAllEmail->method('checkEntity')->willReturn(true);
        $aclAllEmail->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $aclMgrAll = $this->createMock(AclManager::class);
        $aclMgrAll->method('checkScope')->willReturn(true);
        $aclMgrAll->method('getLevel')->willReturn(Table::LEVEL_ALL);

        $helper = $this->createMock(StreamHelper::class);
        $helper->method('getOnlyTeamEntityTypeList')->willReturn([]);
        $helper->method('getOnlyOwnEntityTypeList')->willReturn([]);
        $helper->method('getIgnoreScopeList')->willReturn([]);

        $capturedScanQuery = null;
        $noteSb = $this->createMock(RDBSelectBuilder::class);
        $noteSb->method('find')->willReturn(new EntityCollection([], Note::ENTITY_TYPE));
        $noteSb->method('count')->willReturn(0);
        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('clone')->willReturnCallback(static function (Select $q) use (&$capturedScanQuery, $noteSb): RDBSelectBuilder {
            if (($q->getRaw()['select'] ?? []) === ['id'] && $capturedScanQuery === null) {
                $capturedScanQuery = $q;
            }

            return $noteSb;
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getRepository')->willReturn($noteRepo);
        $em->method('getRDBRepository')->willReturn($noteRepo);
        $em->method('getRDBRepositoryByClass')->willReturn($noteRepo);
        $em->method('getEntityById')->with('Account', 'acc-1')->willReturn($account);
        $em->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());

        $sbf = $this->createMock(SelectBuilderFactory::class);
        $qh = new QueryHelper($em, $sbf, $aclMgrAll, $helper, new Scanner($em));
        $qh->setAcl($aclAllEmail);
        $qh->setUser($user);

        $recSvc = new StreamRecordService(
            $em,
            $user,
            $aclAllEmail,
            $this->createMock(NoteAccessControl::class),
            $helper,
            $qh,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
            $sbf,
        );

        $recSvc->find('Account', 'acc-1', SearchParams::create()->withMaxSize(10));
        $this->assertInstanceOf(Select::class, $capturedScanQuery);
        $scanWhereJson = (string) json_encode($capturedScanQuery->getRaw()['whereClause'] ?? []);
        $this->assertStringContainsString(
            'EmailReceived',
            $scanWhereJson,
            'Defect 5a (QA #172 HIGH-1): safeAlreadyVerifiedGuard non-email branch must exclude EmailReceived/EmailSent & relatedType=Email so data=NULL soft-deleted Email notes are scanned.'
        );

        // 5b. Same-user UserRecordService::find() drops parentless Email note with empty emailId (under Email READ=own)
        //     and parentless Post note with forbidden Opportunity relatedType!
        $noteParentlessEmptyEmail = $this->makeNoteMock('n-empty-em', Note::TYPE_POST, [
            'number' => 103,
            'relatedType' => Email::ENTITY_TYPE,
            'relatedId' => null,
            'data' => new stdClass(),
        ]);
        $noteParentlessForbiddenOpp = $this->makeNoteMock('n-forbid-opp', Note::TYPE_POST, [
            'number' => 102,
            'relatedType' => 'Opportunity',
            'relatedId' => 'opp-secret',
            'data' => new stdClass(),
        ]);
        $noteCleanPost = $this->makeNoteMock('n-clean', Note::TYPE_POST, [
            'number' => 101,
            'data' => new stdClass(),
        ]);

        $aclOwn = $this->createMock(Acl::class);
        $aclOwn->method('checkAdmin')->willReturn(false);
        $aclOwn->method('checkScope')->willReturn(true);
        $aclOwn->method('checkUserPermission')->willReturn(true);
        $aclOwn->method('getLevel')->willReturnCallback(
            static fn (string $s): string => $s === Email::ENTITY_TYPE ? Table::LEVEL_OWN : Table::LEVEL_ALL
        );
        $aclOwn->method('tryCheck')->willReturnCallback(
            static fn (Entity $e, string $a): bool => $e->getId() !== 'n-forbid-opp'
        );

        $sthMock = $this->createMock(SthCollection::class);
        $uNoteRepo = $this->createMock(RDBRepository::class);
        $uNoteRepo->method('findBySql')->willReturn($sthMock);

        $batchNum = 0;
        $collFactory = $this->createMock(CollectionFactory::class);
        $collFactory->method('createFromSthCollection')->willReturnCallback(
            static function () use (&$batchNum, $noteParentlessEmptyEmail, $noteParentlessForbiddenOpp, $noteCleanPost): EntityCollection {
                $batchNum++;

                return $batchNum === 1
                    ? new EntityCollection([$noteParentlessEmptyEmail, $noteParentlessForbiddenOpp, $noteCleanPost], Note::ENTITY_TYPE)
                    : new EntityCollection([], Note::ENTITY_TYPE);
            }
        );

        $composer = $this->createMock(QueryComposerWrapper::class);
        $composer->method('compose')->willReturn('SELECT 1');

        $uEm = $this->createMock(EntityManager::class);
        $uEm->method('hasRepository')->willReturn(true);
        $uEm->method('getRepository')->willReturn($uNoteRepo);
        $uEm->method('getRDBRepository')->willReturn($uNoteRepo);
        $uEm->method('getRDBRepositoryByClass')->willReturn($uNoteRepo);
        $uEm->method('getQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder());
        $uEm->method('getQueryComposer')->willReturn($composer);
        $uEm->method('getCollectionFactory')->willReturn($collFactory);

        $uQh = $this->createMock(QueryHelper::class);
        $uQh->method('isValidRdbEntityType')->willReturn(true);
        $uQh->method('buildBaseQueryBuilder')->willReturnCallback(static fn (): SelectBuilder => SelectBuilder::create()->from(Note::ENTITY_TYPE));
        $uQh->method('getUserQuerySelect')->willReturn(['id', 'number', 'type', 'parentType', 'parentId', 'relatedType', 'relatedId', 'data']);
        $uQh->method('buildPostedToUserQuery')->willReturnCallback(static fn (User $u, SelectBuilder $b): Select => (clone $b)->build());
        $uQh->method('buildPostedByUserQuery')->willReturnCallback(static fn (User $u, SelectBuilder $b): Select => (clone $b)->build());

        $userStreamSvc = new UserRecordService(
            $uEm,
            $user,
            $aclOwn,
            $this->createMock(UserAclManagerProvider::class),
            $this->createMock(NoteAccessControl::class),
            $helper,
            $uQh,
            $this->createMock(NoteHelper::class),
            $this->createMock(MassNotePreparator::class),
        );

        $res = $userStreamSvc->find('u-self', SearchParams::create()->withMaxSize(10));
        $keptIds = array_map(static fn (Note $n): string => $n->getId(), [...$res->getCollection()]);
        $this->assertSame(
            ['n-clean'],
            $keptIds,
            'Defect 5b (QA #172 M1): Same-user UserRecordService::find() must drop parentless Email notes with empty emailId under Email READ=own and parentless notes with forbidden non-Email relatedType.'
        );
    }

    /**
     * Wave #174 R1 Blocker #1:
     * 1. Under Email READ=all, filterInaccessibleDataEmailIdNotesForStream() must add an explicit
     *    deleted=false Email ID subquery to $safeAlreadyVerifiedGuard so live Email notes stay O(1) in SQL.
     * 2. When the candidate scan hits the 50-batch budget with >1,000 verified readable notes (e.g. 10,000),
     *    it must preserve all verified IDs via chunked OrGroup IN clauses (never wiping them out).
     * 3. Exact 10,000 rows (batch 50 returns 200 <= batchSize, no 201st lookahead row) must NOT falsely truncate.
     */
    public function testWave174R1BlockerStreamEmailReadAllSqlDeletedGuardAndTruncationPreservesVerifiedNotes(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-all');
        $user->method('isPortal')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('getTeamIdList')->willReturn([]);

        $aclAll = $this->createMock(Acl::class);
        $aclAll->method('checkAdmin')->willReturn(false);
        $aclAll->method('checkScope')->willReturn(true);
        $aclAll->method('getLevel')->willReturn(Table::LEVEL_ALL);
        $aclAll->method('tryCheck')->willReturn(true);

        $qh = $this->createMock(QueryHelper::class);
        $qh->method('isValidRdbEntityType')->willReturn(true);
        $qh->method('isEmailReadRestricted')->willReturn(false);

        $helper = $this->createMock(StreamHelper::class);
        $helper->method('getNotAllEntityTypeList')->willReturn([]);

        $runBudgetScenario = function (bool $extra201stRowOnBatch50) use ($user, $aclAll, $qh, $helper): array {
            $batchNum = 0;
            $capturedFirstCandidateQuery = null;

            $noteRepo = $this->createMock(RDBRepository::class);
            $noteRepo->method('clone')->willReturnCallback(function (Select $q) use (&$batchNum, &$capturedFirstCandidateQuery, $extra201stRowOnBatch50): RDBSelectBuilder {
                $batchNum++;
                if ($batchNum === 1) {
                    $capturedFirstCandidateQuery = $q->getRaw();
                }

                $count = ($batchNum < 50 || $extra201stRowOnBatch50) ? 201 : 200;
                $rows = [];
                $base = (51 - $batchNum) * 1000;
                for ($i = 0; $i < $count; $i++) {
                    $id = sprintf('n%07d', $base - $i);
                    $rows[] = $this->makeNoteMock($id, Note::TYPE_POST, ['data' => (object) ['plain' => 'ok']]);
                }

                $sb = $this->createMock(RDBSelectBuilder::class);
                $sb->method('find')->willReturn(new EntityCollection($rows, Note::ENTITY_TYPE));

                return $sb;
            });

            $noteRepo->method('select')->willReturnCallback(function (): RDBSelectBuilder {
                $sb = $this->createMock(RDBSelectBuilder::class);
                $ids = [];
                $sb->method('where')->willReturnCallback(static function (array $w) use ($sb, &$ids): RDBSelectBuilder {
                    $ids = $w['id'] ?? [];

                    return $sb;
                });
                $sb->method('find')->willReturnCallback(function () use (&$ids): EntityCollection {
                    $loaded = [];
                    foreach ($ids as $id) {
                        $loaded[] = $this->makeNoteMock((string) $id, Note::TYPE_POST, ['data' => (object) ['plain' => 'ok']]);
                    }

                    return new EntityCollection($loaded, Note::ENTITY_TYPE);
                });

                return $sb;
            });

            $emailRepo = $this->createMock(RDBRepository::class);
            $em = $this->createMock(EntityManager::class);
            $em->method('getRDBRepositoryByClass')->willReturn($noteRepo);
            $em->method('getRDBRepository')->willReturn($emailRepo);

            $svc = new StreamRecordService(
                $em,
                $user,
                $aclAll,
                $this->createMock(NoteAccessControl::class),
                $helper,
                $qh,
                $this->createMock(NoteHelper::class),
                $this->createMock(MassNotePreparator::class),
                $this->createMock(SelectBuilderFactory::class),
            );

            $builder = SelectBuilder::create()->from(Note::ENTITY_TYPE);
            $ref = new ReflectionMethod($svc, 'filterInaccessibleDataEmailIdNotesForStream');
            $ref->invoke($svc, $builder);

            return [
                'batches' => $batchNum,
                'candidateRaw' => $capturedFirstCandidateQuery,
                'finalWhere' => $builder->build()->getRaw()['whereClause'] ?? [],
            ];
        };

        $dumpRaw = static function (mixed $v) use (&$dumpRaw): mixed {
            if ($v instanceof Select) {
                return $dumpRaw($v->getRaw());
            }
            if ($v instanceof \Espo\ORM\Query\Part\WhereItem) {
                return $dumpRaw($v->getRaw());
            }
            if (is_array($v)) {
                return array_map($dumpRaw, $v);
            }

            return $v;
        };

        // Case 1: Exact 10,000 verified rows (batch 50 returns 200 rows, no 201st lookahead) -> zero truncation, zero extra WHERE!
        $exact10k = $runBudgetScenario(false);
        $this->assertSame(50, $exact10k['batches']);
        $this->assertSame([], $exact10k['finalWhere'], 'R1 Blocker #1: Exact 10,000 verified rows must NOT falsely truncate.');
        $candidateJson = (string) json_encode($dumpRaw($exact10k['candidateRaw']));
        $this->assertStringContainsString('"deleted":false', $candidateJson, 'R1 Blocker #1: Email READ=all SQL-verified branch must explicitly constrain Email deleted=false.');

        // Case 2: 10,001+ rows (batch 50 returns 201 lookahead rows) -> truncates at 50 batches, preserves ALL 10,000 verified IDs via chunked IN!
        $over10k = $runBudgetScenario(true);
        $this->assertSame(50, $over10k['batches']);
        $finalJson = (string) json_encode($over10k['finalWhere']);
        $this->assertStringContainsString('"n0050000"', $finalJson, 'R1 Blocker #1: Truncated scan must preserve newest verified note IDs instead of wiping them out.');
        $this->assertStringContainsString('"n0000801"', $finalJson, 'R1 Blocker #1: Truncated scan must preserve all 10,000 verified IDs via chunked OrGroup IN clauses.');
    }
}
