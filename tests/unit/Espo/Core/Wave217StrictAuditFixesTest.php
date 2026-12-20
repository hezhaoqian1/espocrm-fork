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

namespace tests\unit\Espo\Core;

use Closure;
use Espo\Classes\Acl\Attachment\AccessChecker as InternalAttachmentAccessChecker;
use Espo\Classes\AclPortal\Attachment\AccessChecker as PortalAttachmentAccessChecker;
use Espo\Classes\Record\Pipeline\DeletedRestorer as PipelineDeletedRestorer;
use Espo\Classes\Record\PipelineStage\DeletedRestorer as PipelineStageDeletedRestorer;
use Espo\Core\Acl;
use Espo\Core\Acl\DefaultAccessChecker as InternalDefaultAccessChecker;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Field\Link;
use Espo\Core\Field\LinkMultiple;
use Espo\Core\FieldProcessing\Relation\LinkMultipleSaver;
use Espo\Core\InjectableFactory;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\Importer\AutoReplyDetector;
use Espo\Core\Mail\Importer\Data as ImporterData;
use Espo\Core\Mail\Importer\DefaultImporter;
use Espo\Core\Mail\Importer\DefaultParentFinder;
use Espo\Core\Mail\Importer\DuplicateFinder;
use Espo\Core\Mail\Importer\EmailSaver;
use Espo\Core\Mail\Importer\ParentFinder;
use Espo\Core\Mail\Message;
use Espo\Core\Mail\Parser;
use Espo\Core\Mail\ParserFactory;
use Espo\Core\Name\Field;
use Espo\Core\Notification\AssignmentNotificator;
use Espo\Core\Notification\AssignmentNotificatorFactory;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Portal\Acl\DefaultAccessChecker as PortalDefaultAccessChecker;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Select\AccessControl\Filter as AccessControlFilter;
use Espo\Core\Select\AccessControl\FilterFactory as AccessControlFilterFactory;
use Espo\Core\Select\SelectBuilder as CoreSelectBuilder;
use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Pipeline;
use Espo\Entities\PipelineStage;
use Espo\Entities\Settings;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\CaseObj;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Locker\Locker;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Part\Condition;
use Espo\ORM\Query\Select;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Notification\RecordService as NotificationRecordService;
use Espo\Tools\Pipeline\CacheClearer as PipelineCacheClearer;
use Espo\Tools\Pipeline\MoveService as PipelineMoveService;
use Espo\Tools\Stream\Service as StreamService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;

/**
 * Wave #217 TDD regressions closing all 5 confirmed findings from Deep 6-Class Strict Auditor f17dfe9f:
 * 1. Finding #1 (HIGH): Acl{,Portal}\Attachment\AccessChecker must enforce parent/related read + edit/delete
 *    and targetField EDIT ACL for ALL non-super-admin users (regular + portal), not just Regular Admins.
 * 2. Finding #2 (HIGH): DefaultImporter::cleanupAttachments() must catch Throwable around getEntityById() so
 *    DB failures neither abort inline cleanup, mask the original exception, nor skip cleanupFailedImportStub().
 * 3. Finding #3 (MEDIUM): Pipeline\DeletedRestorer must use contiguous order validation (avoiding redundant
 *    reOrder() on valid 1-based [1..N] restores) and both Pipeline & PipelineStage restorers must normalize
 *    mixed-base order=0 restored alongside 1-based [1..N] active siblings.
 * 4. Finding #4 (MEDIUM): DefaultParentFinder::getFromLead() must fall through to readable createdContact in
 *    b2cMode when createdAccount is soft-deleted or unreadable; DefaultImporter::processInReplyTo() must scan
 *    messageId matches deterministically (order by id) so an unreadable duplicate never shadows a readable Email.
 * 5. Finding #5 (MEDIUM): Notification\RecordService must not classify acl:false scopes with resolved
 *    level-based mandatory ACLs as boolean scopes (must enforce stricter ACTION_STREAM subqueries).
 */
class Wave217StrictAuditFixesTest extends TestCase
{
    public function testAttachmentEditDeleteEnforcesParentAndFieldAclForRegularAndPortalUsers(): void
    {
        $etProp = new ReflectionProperty(BaseEntity::class, 'entityType');
        $scopeData = ScopeData::fromRaw((object) [
            'read' => Table::LEVEL_OWN,
            'edit' => Table::LEVEL_OWN,
            'delete' => Table::LEVEL_OWN,
        ]);

        $regularUser = $this->createMock(User::class);
        $regularUser->method('getId')->willReturn('u-reg');
        $regularUser->method('isSuperAdmin')->willReturn(false);
        $regularUser->method('isEffectiveAdmin')->willReturn(false);
        $regularUser->method('isPortal')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isSuperAdmin')->willReturn(false);
        $portalUser->method('isEffectiveAdmin')->willReturn(false);
        $portalUser->method('isPortal')->willReturn(true);

        $revokedCase = $this->createMock(CaseObj::class);
        $revokedCase->method('getId')->willReturn('case-revoked');
        $etProp->setValue($revokedCase, CaseObj::ENTITY_TYPE);

        $readOnlyCase = $this->createMock(CaseObj::class);
        $readOnlyCase->method('getId')->willReturn('case-ro');
        $etProp->setValue($readOnlyCase, CaseObj::ENTITY_TYPE);

        $editableCase = $this->createMock(CaseObj::class);
        $editableCase->method('getId')->willReturn('case-edit');
        $etProp->setValue($editableCase, CaseObj::ENTITY_TYPE);

        $otherRoCase = $this->createMock(CaseObj::class);
        $otherRoCase->method('getId')->willReturn('case-other-ro');
        $etProp->setValue($otherRoCase, CaseObj::ENTITY_TYPE);

        $ownNoteOnRoCase = $this->createMock(Note::class);
        $ownNoteOnRoCase->method('getId')->willReturn('note-stream-1');
        $ownNoteOnRoCase->method('getType')->willReturn(Note::TYPE_POST);
        $ownNoteOnRoCase->method('getParentType')->willReturn(CaseObj::ENTITY_TYPE);
        $ownNoteOnRoCase->method('getParentId')->willReturn('case-ro');
        $ownNoteOnRoCase->method('getRelatedType')->willReturn(null);
        $ownNoteOnRoCase->method('getRelatedId')->willReturn(null);
        $ownNoteOnRoCase->method('getData')->willReturn((object) []);
        $etProp->setValue($ownNoteOnRoCase, Note::ENTITY_TYPE);

        $attOnRevoked = $this->createMock(Attachment::class);
        $attOnRevoked->method('hasId')->willReturn(true);
        $attOnRevoked->method('getId')->willReturn('att-revoked');
        $attOnRevoked->method('getParentType')->willReturn(CaseObj::ENTITY_TYPE);
        $attOnRevoked->method('getParentId')->willReturn('case-revoked');
        $attOnRevoked->method('getRelatedType')->willReturn(null);
        $attOnRevoked->method('getRelatedId')->willReturn(null);
        $attOnRevoked->method('getTargetField')->willReturn('attachments');
        $attOnRevoked->method('getCreatedBy')->willReturn(Link::create('u-reg'));

        $attOnReadOnly = $this->createMock(Attachment::class);
        $attOnReadOnly->method('hasId')->willReturn(true);
        $attOnReadOnly->method('getId')->willReturn('att-ro');
        $attOnReadOnly->method('getParentType')->willReturn(CaseObj::ENTITY_TYPE);
        $attOnReadOnly->method('getParentId')->willReturn('case-ro');
        $attOnReadOnly->method('getRelatedType')->willReturn(null);
        $attOnReadOnly->method('getRelatedId')->willReturn(null);
        $attOnReadOnly->method('getTargetField')->willReturn('attachments');
        $attOnReadOnly->method('getCreatedBy')->willReturn(Link::create('u-reg'));

        $attOnEditableCase = $this->createMock(Attachment::class);
        $attOnEditableCase->method('hasId')->willReturn(true);
        $attOnEditableCase->method('getId')->willReturn('att-edit-ok');
        $attOnEditableCase->method('getParentType')->willReturn(CaseObj::ENTITY_TYPE);
        $attOnEditableCase->method('getParentId')->willReturn('case-edit');
        $attOnEditableCase->method('getRelatedType')->willReturn(null);
        $attOnEditableCase->method('getRelatedId')->willReturn(null);
        $attOnEditableCase->method('getTargetField')->willReturn('attachments');
        $attOnEditableCase->method('getCreatedBy')->willReturn(Link::create('u-reg'));

        $attFieldDenied = $this->createMock(Attachment::class);
        $attFieldDenied->method('hasId')->willReturn(true);
        $attFieldDenied->method('getId')->willReturn('att-field-no');
        $attFieldDenied->method('getParentType')->willReturn(CaseObj::ENTITY_TYPE);
        $attFieldDenied->method('getParentId')->willReturn('case-edit');
        $attFieldDenied->method('getRelatedType')->willReturn(null);
        $attFieldDenied->method('getRelatedId')->willReturn(null);
        $attFieldDenied->method('getTargetField')->willReturn('secretFile');
        $attFieldDenied->method('getCreatedBy')->willReturn(Link::create('u-reg'));

        $attNoteStreamParent = $this->createMock(Attachment::class);
        $attNoteStreamParent->method('hasId')->willReturn(true);
        $attNoteStreamParent->method('getId')->willReturn('att-note-stream');
        $attNoteStreamParent->method('getParentType')->willReturn(Note::ENTITY_TYPE);
        $attNoteStreamParent->method('getParentId')->willReturn('note-stream-1');
        $attNoteStreamParent->method('getRelatedType')->willReturn(CaseObj::ENTITY_TYPE);
        $attNoteStreamParent->method('getRelatedId')->willReturn('case-ro');
        $attNoteStreamParent->method('getTargetField')->willReturn(Note::FIELD_ATTACHMENTS);
        $attNoteStreamParent->method('getCreatedBy')->willReturn(Link::create('u-reg'));

        $attNoteUnrelatedRo = $this->createMock(Attachment::class);
        $attNoteUnrelatedRo->method('hasId')->willReturn(true);
        $attNoteUnrelatedRo->method('getId')->willReturn('att-note-other-ro');
        $attNoteUnrelatedRo->method('getParentType')->willReturn(Note::ENTITY_TYPE);
        $attNoteUnrelatedRo->method('getParentId')->willReturn('note-stream-1');
        $attNoteUnrelatedRo->method('getRelatedType')->willReturn(CaseObj::ENTITY_TYPE);
        $attNoteUnrelatedRo->method('getRelatedId')->willReturn('case-other-ro');
        $attNoteUnrelatedRo->method('getTargetField')->willReturn(Note::FIELD_ATTACHMENTS);
        $attNoteUnrelatedRo->method('getCreatedBy')->willReturn(Link::create('u-reg'));

        $attUnlinkedOwnDraft = $this->createMock(Attachment::class);
        $attUnlinkedOwnDraft->method('hasId')->willReturn(true);
        $attUnlinkedOwnDraft->method('getId')->willReturn('att-unlinked-own');
        $attUnlinkedOwnDraft->method('getParentType')->willReturn(null);
        $attUnlinkedOwnDraft->method('getParentId')->willReturn(null);
        $attUnlinkedOwnDraft->method('getRelatedType')->willReturn(null);
        $attUnlinkedOwnDraft->method('getRelatedId')->willReturn(null);
        $attUnlinkedOwnDraft->method('getCreatedBy')->willReturn(Link::create('u-reg'));
        $attUnlinkedOwnDraft->method('get')->willReturnCallback(
            static fn (string $attr): ?string => $attr === 'createdById' ? 'u-reg' : null
        );

        $attPortalRevoked = $this->createMock(Attachment::class);
        $attPortalRevoked->method('hasId')->willReturn(true);
        $attPortalRevoked->method('getId')->willReturn('att-portal-rev');
        $attPortalRevoked->method('getParentType')->willReturn(CaseObj::ENTITY_TYPE);
        $attPortalRevoked->method('getParentId')->willReturn('case-revoked');
        $attPortalRevoked->method('getRelatedType')->willReturn(null);
        $attPortalRevoked->method('getRelatedId')->willReturn(null);
        $attPortalRevoked->method('getTargetField')->willReturn('attachments');
        $attPortalRevoked->method('getCreatedBy')->willReturn(Link::create('u-portal'));

        $attPortalEditable = $this->createMock(Attachment::class);
        $attPortalEditable->method('hasId')->willReturn(true);
        $attPortalEditable->method('getId')->willReturn('att-portal-edit');
        $attPortalEditable->method('getParentType')->willReturn(CaseObj::ENTITY_TYPE);
        $attPortalEditable->method('getParentId')->willReturn('case-edit');
        $attPortalEditable->method('getRelatedType')->willReturn(null);
        $attPortalEditable->method('getRelatedId')->willReturn(null);
        $attPortalEditable->method('getTargetField')->willReturn('attachments');
        $attPortalEditable->method('getCreatedBy')->willReturn(Link::create('u-portal'));

        $attPortalFieldDenied = $this->createMock(Attachment::class);
        $attPortalFieldDenied->method('hasId')->willReturn(true);
        $attPortalFieldDenied->method('getId')->willReturn('att-portal-field-no');
        $attPortalFieldDenied->method('getParentType')->willReturn(CaseObj::ENTITY_TYPE);
        $attPortalFieldDenied->method('getParentId')->willReturn('case-edit');
        $attPortalFieldDenied->method('getRelatedType')->willReturn(null);
        $attPortalFieldDenied->method('getRelatedId')->willReturn(null);
        $attPortalFieldDenied->method('getTargetField')->willReturn('secretFile');
        $attPortalFieldDenied->method('getCreatedBy')->willReturn(Link::create('u-portal'));

        $attPortalSettings = $this->createMock(Attachment::class);
        $attPortalSettings->method('hasId')->willReturn(true);
        $attPortalSettings->method('getId')->willReturn('att-portal-settings');
        $attPortalSettings->method('getParentType')->willReturn(null);
        $attPortalSettings->method('getParentId')->willReturn(null);
        $attPortalSettings->method('getRelatedType')->willReturn(Settings::ENTITY_TYPE);
        $attPortalSettings->method('getRelatedId')->willReturn(null);
        $attPortalSettings->method('getTargetField')->willReturn(Settings::FIELD_COMPANY_LOGO);
        $attPortalSettings->method('getCreatedBy')->willReturn(Link::create('u-portal'));

        $attDraft = $this->createMock(Attachment::class);
        $attDraft->method('hasId')->willReturn(true);
        $attDraft->method('getId')->willReturn('att-draft');
        $attDraft->method('getParentType')->willReturn(Note::ENTITY_TYPE);
        $attDraft->method('getParentId')->willReturn(null);
        $attDraft->method('getRelatedType')->willReturn(CaseObj::ENTITY_TYPE);
        $attDraft->method('getRelatedId')->willReturn(null);
        $attDraft->method('getCreatedBy')->willReturn(Link::create('u-portal'));

        $attNullCreator = $this->createMock(Attachment::class);
        $attNullCreator->method('hasId')->willReturn(true);
        $attNullCreator->method('getId')->willReturn('att-null-creator');
        $attNullCreator->method('getParentType')->willReturn(null);
        $attNullCreator->method('getParentId')->willReturn(null);
        $attNullCreator->method('getRelatedType')->willReturn(null);
        $attNullCreator->method('getRelatedId')->willReturn(null);
        $attNullCreator->method('getCreatedBy')->willReturn(null);

        $attSettingsLogo = $this->createMock(Attachment::class);
        $attSettingsLogo->method('hasId')->willReturn(true);
        $attSettingsLogo->method('getId')->willReturn('att-settings-logo');
        $attSettingsLogo->method('getParentType')->willReturn(null);
        $attSettingsLogo->method('getParentId')->willReturn(null);
        $attSettingsLogo->method('getRelatedType')->willReturn(Settings::ENTITY_TYPE);
        $attSettingsLogo->method('getRelatedId')->willReturn(null);
        $attSettingsLogo->method('getTargetField')->willReturn(Settings::FIELD_COMPANY_LOGO);
        $attSettingsLogo->method('getCreatedBy')->willReturn(Link::create('u-reg'));

        $editableEmail = $this->createMock(Email::class);
        $editableEmail->method('getId')->willReturn('email-edit');
        $etProp->setValue($editableEmail, Email::ENTITY_TYPE);

        $attEmailAllowed = $this->createMock(Attachment::class);
        $attEmailAllowed->method('hasId')->willReturn(true);
        $attEmailAllowed->method('getId')->willReturn('att-email-ok');
        $attEmailAllowed->method('getParentType')->willReturn(Email::ENTITY_TYPE);
        $attEmailAllowed->method('getParentId')->willReturn('email-edit');
        $attEmailAllowed->method('getRelatedType')->willReturn(null);
        $attEmailAllowed->method('getRelatedId')->willReturn(null);
        $attEmailAllowed->method('getRole')->willReturn(Attachment::ROLE_ATTACHMENT);
        $attEmailAllowed->method('getTargetField')->willReturn('attachments');
        $attEmailAllowed->method('getCreatedBy')->willReturn(Link::create('u-reg'));

        $attEmailCustomField = $this->createMock(Attachment::class);
        $attEmailCustomField->method('hasId')->willReturn(true);
        $attEmailCustomField->method('getId')->willReturn('att-email-custom');
        $attEmailCustomField->method('getParentType')->willReturn(Email::ENTITY_TYPE);
        $attEmailCustomField->method('getParentId')->willReturn('email-edit');
        $attEmailCustomField->method('getRelatedType')->willReturn(null);
        $attEmailCustomField->method('getRelatedId')->willReturn(null);
        $attEmailCustomField->method('getRole')->willReturn(Attachment::ROLE_ATTACHMENT);
        $attEmailCustomField->method('getTargetField')->willReturn('customSecretFile');
        $attEmailCustomField->method('getCreatedBy')->willReturn(Link::create('u-reg'));

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->willReturnCallback(
            static fn (string $t): bool => in_array($t, [CaseObj::ENTITY_TYPE, Email::ENTITY_TYPE, Note::ENTITY_TYPE], true)
        );
        $em->method('getRepository')->willReturn($rdbRepo);
        $em->method('getRDBRepository')->willReturn($rdbRepo);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [Attachment::ENTITY_TYPE, 'att-revoked'] => $attOnRevoked,
                [Attachment::ENTITY_TYPE, 'att-ro'] => $attOnReadOnly,
                [Attachment::ENTITY_TYPE, 'att-edit-ok'] => $attOnEditableCase,
                [Attachment::ENTITY_TYPE, 'att-field-no'] => $attFieldDenied,
                [Attachment::ENTITY_TYPE, 'att-note-stream'] => $attNoteStreamParent,
                [Attachment::ENTITY_TYPE, 'att-note-other-ro'] => $attNoteUnrelatedRo,
                [Attachment::ENTITY_TYPE, 'att-unlinked-own'] => $attUnlinkedOwnDraft,
                [Attachment::ENTITY_TYPE, 'att-portal-rev'] => $attPortalRevoked,
                [Attachment::ENTITY_TYPE, 'att-portal-edit'] => $attPortalEditable,
                [Attachment::ENTITY_TYPE, 'att-portal-field-no'] => $attPortalFieldDenied,
                [Attachment::ENTITY_TYPE, 'att-portal-settings'] => $attPortalSettings,
                [Attachment::ENTITY_TYPE, 'att-draft'] => $attDraft,
                [Attachment::ENTITY_TYPE, 'att-null-creator'] => $attNullCreator,
                [Attachment::ENTITY_TYPE, 'att-settings-logo'] => $attSettingsLogo,
                [Attachment::ENTITY_TYPE, 'att-email-ok'] => $attEmailAllowed,
                [Attachment::ENTITY_TYPE, 'att-email-custom'] => $attEmailCustomField,
                [CaseObj::ENTITY_TYPE, 'case-revoked'] => $revokedCase,
                [CaseObj::ENTITY_TYPE, 'case-ro'] => $readOnlyCase,
                [CaseObj::ENTITY_TYPE, 'case-other-ro'] => $otherRoCase,
                [CaseObj::ENTITY_TYPE, 'case-edit'] => $editableCase,
                [Email::ENTITY_TYPE, 'email-edit'] => $editableEmail,
                [Note::ENTITY_TYPE, 'note-stream-1'] => $ownNoteOnRoCase,
                default => null,
            }
        );

        $intDefault = $this->createMock(InternalDefaultAccessChecker::class);
        $intDefault->method('checkEntityRead')->willReturn(true);
        $intDefault->method('checkEntityEdit')->willReturn(true);
        $intDefault->method('checkEntityDelete')->willReturn(true);

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('tryCheck')->willReturnCallback(
            static function (User $u, string|Entity $target, ?string $action = null) use (
                $revokedCase,
                $readOnlyCase,
                $otherRoCase,
                $editableCase,
                $editableEmail,
                $ownNoteOnRoCase
            ): bool {
                if ($target === $revokedCase) {
                    return false;
                }
                if ($target === $readOnlyCase || $target === $otherRoCase) {
                    return in_array($action, [Table::ACTION_READ, Table::ACTION_STREAM], true);
                }
                if ($target === $editableCase || $target === $editableEmail) {
                    return in_array($action, [Table::ACTION_READ, Table::ACTION_EDIT], true);
                }
                if ($target === $ownNoteOnRoCase) {
                    return in_array($action, [Table::ACTION_READ, Table::ACTION_EDIT, Table::ACTION_DELETE], true);
                }

                return false;
            }
        );
        $aclMgr->method('checkField')->willReturnCallback(
            static function (User $u, string $scope, string $field, string $action): bool {
                if ($scope === CaseObj::ENTITY_TYPE && $field === 'secretFile' && $action === Table::ACTION_EDIT) {
                    return false;
                }
                if ($scope === Email::ENTITY_TYPE && $field === 'customSecretFile' && $action === Table::ACTION_EDIT) {
                    return false;
                }

                return true;
            }
        );

        $intChecker = new InternalAttachmentAccessChecker(
            $intDefault,
            $aclMgr,
            $em,
            $this->createMock(StreamService::class)
        );

        // Positive controls proving the test harness reaches parent/field/creator checks (not vacuous short-circuits):
        $this->assertTrue(
            $intChecker->checkEntityEdit($regularUser, $attOnEditableCase, $scopeData),
            'Positive control: Regular user with Case edit + field edit must be allowed to edit Attachment.'
        );
        $this->assertTrue(
            $intChecker->checkEntityDelete($regularUser, $attOnEditableCase, $scopeData),
            'Positive control: Regular user with Case edit + field edit must be allowed to delete Attachment.'
        );
        $this->assertTrue(
            $intChecker->checkEntityEdit($regularUser, $attEmailAllowed, $scopeData),
            'Positive control: Regular user with Email edit + attachments edit must be allowed to edit Email Attachment.'
        );
        $this->assertTrue(
            $intChecker->checkEntityEdit($regularUser, $attUnlinkedOwnDraft, $scopeData),
            'Positive control: Regular user creator must be allowed to edit own unlinked draft Attachment.'
        );

        // 1a. Regular user MUST NOT edit or delete attachment on a revoked Case!
        $this->assertFalse(
            $intChecker->checkEntityEdit($regularUser, $attOnRevoked, $scopeData),
            'Finding #1: Non-admin creator must NOT edit Attachment after parent Case access was revoked.'
        );
        $this->assertFalse(
            $intChecker->checkEntityDelete($regularUser, $attOnRevoked, $scopeData),
            'Finding #1: Non-admin creator must NOT delete Attachment after parent Case access was revoked.'
        );

        // 1b. Regular user with read-only access on Case MUST NOT edit/delete its Attachment!
        $this->assertFalse(
            $intChecker->checkEntityEdit($regularUser, $attOnReadOnly, $scopeData),
            'Finding #1: Non-admin creator with Case edit=no must NOT edit Attachment.'
        );
        $this->assertFalse(
            $intChecker->checkEntityDelete($regularUser, $attOnReadOnly, $scopeData),
            'Finding #1: Non-admin creator with Case edit=no must NOT delete Attachment.'
        );

        // 1c. Regular user with field-level edit=no on targetField (including custom Email file field) MUST NOT edit/delete!
        $this->assertFalse(
            $intChecker->checkEntityEdit($regularUser, $attFieldDenied, $scopeData),
            'Finding #1: Field-level edit=no on targetField must block Attachment edit.'
        );
        $this->assertFalse(
            $intChecker->checkEntityEdit($regularUser, $attEmailCustomField, $scopeData),
            'R1 Blocker #3: Custom Email file field edit=no must block Attachment edit even when Email.attachments is editable.'
        );

        // 1c-2. R1 Blocker #2: Non-admin regular user MUST NOT edit/delete unlinked attachment with createdById=null or Settings companyLogo!
        $this->assertFalse(
            $intChecker->checkEntityDelete($regularUser, $attNullCreator, $scopeData),
            'R1 Blocker #2: Non-admin user must NOT delete unlinked Attachment with createdById=null.'
        );
        $this->assertFalse(
            $intChecker->checkEntityDelete($regularUser, $attSettingsLogo, $scopeData),
            'R1 Blocker #2: Non-admin user must NOT delete Settings companyLogo Attachment.'
        );

        // 1c-3. Note stream parent: Case read+stream (without Case edit) + Note edit/delete is allowed ONLY for the Note's own stream parent, NEVER an unrelated read-only related record!
        $this->assertTrue(
            $intChecker->checkEntityEdit($regularUser, $attNoteStreamParent, $scopeData),
            'Note stream parent positive: User with Case read+stream (no edit) + Note edit must be allowed to edit Note attachment.'
        );
        $this->assertTrue(
            $intChecker->checkEntityDelete($regularUser, $attNoteStreamParent, $scopeData),
            'Note stream parent positive: User with Case read+stream (no edit) + Note delete must be allowed to delete Note attachment.'
        );
        $this->assertFalse(
            $intChecker->checkEntityEdit($regularUser, $attNoteUnrelatedRo, $scopeData),
            'Note stream parent negative: Unrelated read-only related Case must NOT bypass Case edit requirement.'
        );
        $this->assertFalse(
            $intChecker->checkEntityDelete($regularUser, $attNoteUnrelatedRo, $scopeData),
            'Note stream parent negative: Unrelated read-only related Case must NOT bypass Case edit requirement on delete.'
        );

        // 1d. Portal user: positive controls, revoked Case, field edit=no, Settings denial, Note stream parent positive/negative, and unlinked draft!
        $portalDefault = $this->createMock(PortalDefaultAccessChecker::class);
        $portalDefault->method('checkEntityRead')->willReturn(true);
        $portalDefault->method('checkEntityEdit')->willReturn(true);
        $portalDefault->method('checkEntityDelete')->willReturn(true);

        $portalAclMgr = $this->createMock(PortalAclManager::class);
        $portalAclMgr->method('tryCheck')->willReturnCallback(
            static function (User $u, string|Entity $target, ?string $action = null) use (
                $revokedCase,
                $readOnlyCase,
                $otherRoCase,
                $editableCase,
                $ownNoteOnRoCase
            ): bool {
                if ($target === $revokedCase) {
                    return false;
                }
                if ($target === $readOnlyCase || $target === $otherRoCase) {
                    return in_array($action, [Table::ACTION_READ, Table::ACTION_STREAM], true);
                }
                if ($target === $editableCase) {
                    return in_array($action, [Table::ACTION_READ, Table::ACTION_EDIT], true);
                }
                if ($target === $ownNoteOnRoCase) {
                    return in_array($action, [Table::ACTION_READ, Table::ACTION_EDIT, Table::ACTION_DELETE], true);
                }

                return false;
            }
        );
        $portalAclMgr->method('checkField')->willReturnCallback(
            static function (User $u, string $scope, string $field, string $action): bool {
                if ($scope === CaseObj::ENTITY_TYPE && $field === 'secretFile' && $action === Table::ACTION_EDIT) {
                    return false;
                }

                return true;
            }
        );

        $portalChecker = new PortalAttachmentAccessChecker(
            $portalDefault,
            $portalAclMgr,
            $em,
            $this->createMock(StreamService::class)
        );

        $this->assertTrue(
            $portalChecker->checkEntityEdit($portalUser, $attPortalEditable, $scopeData),
            'Portal positive control: Portal user with Case edit + field edit must be allowed to edit Attachment.'
        );
        $this->assertFalse(
            $portalChecker->checkEntityEdit($portalUser, $attPortalRevoked, $scopeData),
            'Finding #1: Portal user creator must NOT edit Attachment after parent Case was revoked/reassigned.'
        );
        $this->assertFalse(
            $portalChecker->checkEntityDelete($portalUser, $attPortalRevoked, $scopeData),
            'Finding #1: Portal user creator must NOT delete Attachment after parent Case was revoked/reassigned.'
        );
        $this->assertFalse(
            $portalChecker->checkEntityEdit($portalUser, $attPortalFieldDenied, $scopeData),
            'Portal field ACL: Portal user with field edit=no on targetField must NOT edit Attachment.'
        );
        $this->assertFalse(
            $portalChecker->checkEntityDelete($portalUser, $attPortalSettings, $scopeData),
            'Portal Settings guard: Portal user must NEVER modify Settings Attachment.'
        );
        $this->assertTrue(
            $portalChecker->checkEntityEdit($portalUser, $attNoteStreamParent, $scopeData),
            'Portal Note stream parent positive: Portal user with Case read+stream + Note edit must be allowed to edit Note attachment.'
        );
        $this->assertFalse(
            $portalChecker->checkEntityEdit($portalUser, $attNoteUnrelatedRo, $scopeData),
            'Portal Note stream parent negative: Unrelated read-only related Case must NOT bypass Case edit requirement.'
        );
        $this->assertTrue(
            $portalChecker->checkEntityEdit($portalUser, $attDraft, $scopeData),
            'R1 Blocker #1 / BC: Portal creator must still be allowed to modify unlinked upload draft carrying parentType/relatedType.'
        );
    }

    public function testDefaultImporterCleanupAttachmentsCatchesGetEntityByIdFailureAndStillCleansStub(): void
    {
        $inlineAtt = $this->createMock(Attachment::class);
        $inlineAtt->method('hasId')->willReturn(true);
        $inlineAtt->method('getId')->willReturn('inl-1');

        $emailDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Field::NAME => ['type' => Entity::VARCHAR],
                'status' => ['type' => Entity::VARCHAR],
                'isHtml' => ['type' => Entity::BOOL],
                'isBeingImported' => ['type' => Entity::BOOL],
                'isImported' => ['type' => Entity::BOOL],
                'isAutoReply' => ['type' => Entity::BOOL],
                'messageId' => ['type' => Entity::VARCHAR],
                'dateSent' => ['type' => Entity::DATETIME],
                'body' => ['type' => Entity::TEXT],
                'teamsIds' => ['type' => Entity::JSON_ARRAY],
                'usersIds' => ['type' => Entity::JSON_ARRAY],
                'attachmentsIds' => ['type' => Entity::JSON_ARRAY],
                'addressNameMap' => ['type' => Entity::JSON_OBJECT],
            ],
            'relations' => [
                Field::TEAMS => ['type' => Entity::MANY_MANY],
                'users' => ['type' => Entity::MANY_MANY],
            ],
        ];

        $emailNew = new Email(Email::ENTITY_TYPE, $emailDefs, null, $this->createMock(ValueAccessorFactory::class));
        $emailNew->set([
            Attribute::ID => 'email-stub-1',
            'teamsIds' => [],
            'usersIds' => [],
            'attachmentsIds' => ['reg-boom-1'],
        ]);

        $stubRow = new Email(Email::ENTITY_TYPE, $emailDefs);
        $stubRow->set([Attribute::ID => 'email-stub-1', 'status' => Email::STATUS_BEING_IMPORTED]);

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($emailNew);

        $removedIds = [];
        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);
        $em->method('getLocker')->willReturn($this->createMock(Locker::class));
        $em->method('saveEntity'); // stub insert succeeds
        $em->method('getEntityById')->willReturnCallback(
            static function (string $type, string $id) use ($stubRow): ?Entity {
                if ($type === Attachment::ENTITY_TYPE && $id === 'reg-boom-1') {
                    throw new RuntimeException('Simulated Attachment lookup failure inside cleanup');
                }
                if ($type === Email::ENTITY_TYPE && $id === 'email-stub-1') {
                    return $stubRow;
                }

                return null;
            }
        );
        $em->method('removeEntity')->willReturnCallback(
            static function (Entity $e) use (&$removedIds): void {
                $removedIds[] = $e->getId();
            }
        );

        $parser = $this->createMock(Parser::class);
        $parser->method('hasHeader')->willReturn(false);
        $parser->method('getAddressData')->willReturn(null);
        $parser->method('getAddressList')->willReturn([]);
        $parser->method('getAddressNameMap')->willReturn((object) []);
        $parser->method('getInlineAttachmentList')->willReturn([$inlineAtt]);
        $parserFactory = $this->createMock(ParserFactory::class);
        $parserFactory->method('create')->willReturn($parser);

        $notificatorFactory = $this->createMock(AssignmentNotificatorFactory::class);
        $notificatorFactory->method('createByClass')->willReturn($this->createMock(AssignmentNotificator::class));

        $emailSaver = $this->createMock(EmailSaver::class);
        $emailSaver->method('save')->willThrowException(new RuntimeException('ORIGINAL_FINALIZE_ERROR'));

        $importer = new DefaultImporter(
            $em,
            $this->createMock(Config::class),
            $notificatorFactory,
            $parserFactory,
            $this->createMock(LinkMultipleSaver::class),
            $this->createMock(DuplicateFinder::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ParentFinder::class),
            $this->createMock(AutoReplyDetector::class),
            $emailSaver,
            $this->createMock(GroupFolderApplier::class),
        );

        $caughtMessage = null;
        try {
            $importer->import($this->createMock(Message::class), ImporterData::create());
        } catch (RuntimeException $e) {
            $caughtMessage = $e->getMessage();
        }

        $this->assertSame(
            'ORIGINAL_FINALIZE_ERROR',
            $caughtMessage,
            'Finding #2: Attachment lookup failure inside cleanupAttachments() must not mask original import error.'
        );
        $this->assertContains(
            'inl-1',
            $removedIds,
            'Finding #2: Inline attachment must still be removed even if regular attachment lookup throws.'
        );
        $this->assertContains(
            'email-stub-1',
            $removedIds,
            'Finding #2: STATUS_BEING_IMPORTED stub must still be cleaned up so retries do not hit permanent 409.'
        );
    }

    public function testPipelineAndStageRestorersRespectOneBasedOrdersAndNormalizeMixedZero(): void
    {
        $pipeDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Pipeline::FIELD_ORDER => ['type' => Entity::INT],
                Attribute::DELETED => ['type' => Entity::BOOL],
            ],
        ];
        $stageDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                PipelineStage::ATTR_PIPELINE_ID => ['type' => Entity::FOREIGN_ID],
                PipelineStage::FIELD_ORDER => ['type' => Entity::INT],
                Attribute::DELETED => ['type' => Entity::BOOL],
            ],
        ];

        $tx = $this->createMock(TransactionManager::class);
        $tx->method('getLevel')->willReturn(1);
        $tx->method('run')->willReturnCallback(static fn (Closure $fn) => $fn());
        $tx->method('addAfterCommitCallback');
        $tx->method('addAfterRollbackCallback');

        // 3a. Valid 1-based Pipeline restore: active [1, 2], restoring P3 (order=3) -> MUST NOT run reOrder()!
        $p1 = new Pipeline(Pipeline::ENTITY_TYPE, $pipeDefs);
        $p1->set([Attribute::ID => 'p-1', Pipeline::FIELD_ORDER => 1, Attribute::DELETED => false]);
        $p2 = new Pipeline(Pipeline::ENTITY_TYPE, $pipeDefs);
        $p2->set([Attribute::ID => 'p-2', Pipeline::FIELD_ORDER => 2, Attribute::DELETED => false]);
        $p3 = new Pipeline(Pipeline::ENTITY_TYPE, $pipeDefs);
        $p3->set([Attribute::ID => 'p-3', Pipeline::FIELD_ORDER => 3, Attribute::DELETED => true]);
        $p3->setAsFetched();

        $sb1 = $this->createMock(RDBSelectBuilder::class);
        $sb1->method('find')->willReturn(new EntityCollection([$p1, $p2, $p3]));
        $repo1 = $this->createMock(RDBRepository::class);
        $repo1->method('clone')->willReturn($sb1);
        $em1 = $this->createMock(EntityManager::class);
        $em1->method('getTransactionManager')->willReturn($tx);
        $em1->method('getRDBRepositoryByClass')->with(Pipeline::class)->willReturn($repo1);

        $moveNoCall = $this->createMock(PipelineMoveService::class);
        $moveNoCall->expects($this->never())->method('reOrder');

        $restorer1 = new PipelineDeletedRestorer(
            $this->createMock(DefaultRestorer::class),
            $this->createMock(PipelineCacheClearer::class),
            $moveNoCall
        );
        $restorer1->setEntityManager($em1);
        $restorer1->restore($p3);

        // 3b. Mixed-base Pipeline restore: active [1, 2], restoring P0 (order=0) -> MUST invoke reOrder()!
        $p0 = new Pipeline(Pipeline::ENTITY_TYPE, $pipeDefs);
        $p0->set([Attribute::ID => 'p-0', Pipeline::FIELD_ORDER => 0, Attribute::DELETED => true]);
        $p0->setAsFetched();

        $sb2 = $this->createMock(RDBSelectBuilder::class);
        $sb2->method('find')->willReturn(new EntityCollection([$p0, $p1, $p2]));
        $sbRef = $this->createMock(RDBSelectBuilder::class);
        $sbRef->method('where')->willReturnSelf();
        $sbRef->method('findOne')->willReturn($p0);
        $repo2 = $this->createMock(RDBRepository::class);
        $repo2->method('clone')->willReturn($sb2);
        $repo2->method('select')->willReturn($sbRef);
        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getTransactionManager')->willReturn($tx);
        $em2->method('getRDBRepositoryByClass')->with(Pipeline::class)->willReturn($repo2);

        $moveMustCall = $this->createMock(PipelineMoveService::class);
        $moveMustCall->expects($this->once())->method('reOrder')->with(Pipeline::class);

        $restorer2 = new PipelineDeletedRestorer(
            $this->createMock(DefaultRestorer::class),
            $this->createMock(PipelineCacheClearer::class),
            $moveMustCall
        );
        $restorer2->setEntityManager($em2);
        $restorer2->restore($p0);

        // 3c. Mixed-base PipelineStage restore: active [1, 2], restoring S0 (order=0) -> MUST invoke reOrder()!
        $s1 = new PipelineStage(PipelineStage::ENTITY_TYPE, $stageDefs);
        $s1->set([Attribute::ID => 's-1', 'pipelineId' => 'p-1', PipelineStage::FIELD_ORDER => 1, Attribute::DELETED => false]);
        $s2 = new PipelineStage(PipelineStage::ENTITY_TYPE, $stageDefs);
        $s2->set([Attribute::ID => 's-2', 'pipelineId' => 'p-1', PipelineStage::FIELD_ORDER => 2, Attribute::DELETED => false]);
        $s0 = new PipelineStage(PipelineStage::ENTITY_TYPE, $stageDefs);
        $s0->set([Attribute::ID => 's-0', 'pipelineId' => 'p-1', PipelineStage::FIELD_ORDER => 0, Attribute::DELETED => true]);
        $s0->setAsFetched();

        $parentSb = $this->createMock(RDBSelectBuilder::class);
        $parentSb->method('where')->willReturnSelf();
        $parentSb->method('forUpdate')->willReturnSelf();
        $parentSb->method('findOne')->willReturn($p1);
        $parentRepo = $this->createMock(RDBRepository::class);
        $parentRepo->method('select')->willReturn($parentSb);

        $stageSb = $this->createMock(RDBSelectBuilder::class);
        $stageSb->method('find')->willReturn(new EntityCollection([$s0, $s1, $s2]));
        $stageRefSb = $this->createMock(RDBSelectBuilder::class);
        $stageRefSb->method('where')->willReturnSelf();
        $stageRefSb->method('findOne')->willReturn($s0);
        $stageRepo = $this->createMock(RDBRepository::class);
        $stageRepo->method('clone')->willReturn($stageSb);
        $stageRepo->method('select')->willReturn($stageRefSb);

        $emStage = $this->createMock(EntityManager::class);
        $emStage->method('getTransactionManager')->willReturn($tx);
        $emStage->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $cls): RDBRepository => $cls === Pipeline::class ? $parentRepo : $stageRepo
        );

        $moveStageMustCall = $this->createMock(PipelineMoveService::class);
        $moveStageMustCall->expects($this->once())->method('reOrder')->with(PipelineStage::class, 'p-1');

        $stageRestorer = new PipelineStageDeletedRestorer(
            $this->createMock(DefaultRestorer::class),
            $this->createMock(PipelineCacheClearer::class),
            $moveStageMustCall
        );
        $stageRestorer->setEntityManager($emStage);
        $stageRestorer->restore($s0);
    }

    public function testLeadB2cFallbackToCreatedContactAndDeterministicInReplyToLookup(): void
    {
        $etProp = new ReflectionProperty(BaseEntity::class, 'entityType');

        // 4a. DefaultParentFinder::getFromLead() in b2cMode: deleted or unreadable createdAccount must fall through
        //     to readable createdContact (not return null or fall back to Lead!).
        $emailDefs = EntityDefs::fromRaw([
            'fields' => [
                Field::PARENT => [
                    'type' => 'linkParent',
                    'entityList' => [Account::ENTITY_TYPE, Contact::ENTITY_TYPE, Lead::ENTITY_TYPE],
                ],
            ],
        ], Email::ENTITY_TYPE);
        $defsMock = $this->createMock(Defs::class);
        $defsMock->method('getEntity')->with(Email::ENTITY_TYPE)->willReturn($emailDefs);

        $secretAcc = $this->createMock(Account::class);
        $secretAcc->method('hasId')->willReturn(true);
        $secretAcc->method('getId')->willReturn('acc-unreadable');
        $etProp->setValue($secretAcc, Account::ENTITY_TYPE);

        $deletedAccStub = $this->createMock(Account::class);
        $deletedAccStub->method('hasId')->willReturn(true);
        $deletedAccStub->method('getId')->willReturn('acc-deleted');
        $etProp->setValue($deletedAccStub, Account::ENTITY_TYPE);

        $readableContact = $this->createMock(Contact::class);
        $readableContact->method('hasId')->willReturn(true);
        $readableContact->method('getId')->willReturn('contact-readable');
        $etProp->setValue($readableContact, Contact::ENTITY_TYPE);

        $leadWithDeletedAcc = $this->createMock(Lead::class);
        $leadWithDeletedAcc->method('getId')->willReturn('lead-del-acc');
        $leadWithDeletedAcc->method('getStatus')->willReturn(Lead::STATUS_CONVERTED);
        $leadWithDeletedAcc->method('getCreatedAccount')->willReturn($deletedAccStub);
        $leadWithDeletedAcc->method('getCreatedContact')->willReturn($readableContact);
        $etProp->setValue($leadWithDeletedAcc, Lead::ENTITY_TYPE);

        $leadWithUnreadableAcc = $this->createMock(Lead::class);
        $leadWithUnreadableAcc->method('getId')->willReturn('lead-sec-acc');
        $leadWithUnreadableAcc->method('getStatus')->willReturn(Lead::STATUS_CONVERTED);
        $leadWithUnreadableAcc->method('getCreatedAccount')->willReturn($secretAcc);
        $leadWithUnreadableAcc->method('getCreatedContact')->willReturn($readableContact);
        $etProp->setValue($leadWithUnreadableAcc, Lead::ENTITY_TYPE);

        $emFinder = $this->createMock(EntityManager::class);
        $emFinder->method('getDefs')->willReturn($defsMock);
        $emFinder->method('hasRepository')->willReturn(true);
        $emFinder->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [Lead::ENTITY_TYPE, 'lead-del-acc'] => $leadWithDeletedAcc,
                [Lead::ENTITY_TYPE, 'lead-sec-acc'] => $leadWithUnreadableAcc,
                [Account::ENTITY_TYPE, 'acc-unreadable'] => $secretAcc,
                [Account::ENTITY_TYPE, 'acc-deleted'] => null,
                [Contact::ENTITY_TYPE, 'contact-readable'] => $readableContact,
                default => null,
            }
        );

        $configB2c = $this->createMock(Config::class);
        $configB2c->method('get')->willReturnCallback(static fn (string $k): mixed => $k === 'b2cMode');

        $userMock = $this->createMock(User::class);
        $userMock->method('getId')->willReturn('u-b2c');

        $aclB2c = $this->createMock(Acl::class);
        $aclB2c->method('checkField')->willReturn(true);
        $aclB2c->method('checkEntityRead')->willReturnCallback(
            static fn (Entity $e): bool => $e->getId() !== 'acc-unreadable'
        );

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('createUserAcl')->with($userMock)->willReturn($aclB2c);

        $finder = new DefaultParentFinder($emFinder, $configB2c, $this->createMock(Metadata::class));
        $finder->setAclManager($aclMgr);

        $incoming = $this->createMock(Email::class);
        $incoming->method('getReplied')->willReturn(null);
        $incoming->method('getFromAddress')->willReturn(null);
        $incoming->method('getReplyToAddressList')->willReturn([]);
        $incoming->method('getToAddressList')->willReturn([]);

        $msgDel = $this->createMock(Message::class);
        $msgDel->method('getHeader')->willReturnCallback(
            static fn (string $h): ?string => $h === 'References' ? '<Lead/lead-del-acc/1700000000/1@espo>' : null
        );
        $this->assertSame(
            $readableContact,
            $finder->findForUser($incoming, $msgDel, $userMock),
            'Finding #4: Deleted createdAccount in b2cMode must fall through to readable createdContact.'
        );

        $msgSec = $this->createMock(Message::class);
        $msgSec->method('getHeader')->willReturnCallback(
            static fn (string $h): ?string => $h === 'References' ? '<Lead/lead-sec-acc/1700000000/1@espo>' : null
        );
        $this->assertSame(
            $readableContact,
            $finder->findForUser($incoming, $msgSec, $userMock),
            'Finding #4: Unreadable createdAccount in b2cMode must fall through to readable createdContact.'
        );

        // 4b. DefaultImporter::processInReplyTo() must skip an unreadable duplicate messageId row and match
        //     the readable Email copy deterministically!
        $unreadableCopy = $this->createMock(Email::class);
        $unreadableCopy->method('getId')->willReturn('email-dup-1');
        $readableCopy = $this->createMock(Email::class);
        $readableCopy->method('getId')->willReturn('email-dup-2');
        $readableCopy->method('getTeams')->willReturn(LinkMultiple::create());

        $orderedById = false;
        $replySb = $this->createMock(RDBSelectBuilder::class);
        $replySb->method('order')->willReturnCallback(
            static function (string $col) use (&$orderedById, $replySb): RDBSelectBuilder {
                if ($col === Attribute::ID) {
                    $orderedById = true;
                }

                return $replySb;
            }
        );
        $replySb->method('sth')->willReturnSelf();
        $replySb->method('findOne')->willReturn($unreadableCopy);
        $replySb->method('find')->willReturn(new EntityCollection([$unreadableCopy, $readableCopy], Email::ENTITY_TYPE));

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('where')->willReturn($replySb);
        $emReply = $this->createMock(EntityManager::class);
        $emReply->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);

        $parserReply = $this->createMock(Parser::class);
        $parserReply->method('hasHeader')->with($this->anything(), 'in-Reply-To')->willReturn(true);
        $parserReply->method('getHeader')->with($this->anything(), 'in-Reply-To')->willReturn('<thread@example.com>');

        $notificatorFactory = $this->createMock(AssignmentNotificatorFactory::class);
        $notificatorFactory->method('createByClass')->willReturn($this->createMock(AssignmentNotificator::class));

        $importer = new DefaultImporter(
            $emReply,
            $this->createMock(Config::class),
            $notificatorFactory,
            $this->createMock(ParserFactory::class),
            $this->createMock(LinkMultipleSaver::class),
            $this->createMock(DuplicateFinder::class),
            $this->createMock(JobSchedulerFactory::class),
            $this->createMock(ParentFinder::class),
            $this->createMock(AutoReplyDetector::class),
            $this->createMock(EmailSaver::class),
            $this->createMock(GroupFolderApplier::class),
        );

        $linkedReplied = null;
        $targetEmail = $this->createMock(Email::class);
        $targetEmail->method('setReplied')->willReturnCallback(
            static function (?Email $r) use (&$linkedReplied, $targetEmail): Email {
                $linkedReplied = $r;

                return $targetEmail;
            }
        );

        $aclReply = $this->createMock(Acl::class);
        $aclReply->method('checkScope')->willReturn(true);
        $aclReply->method('checkField')->willReturn(true);
        $aclReply->method('checkEntityRead')->willReturnCallback(
            static fn (Entity $e): bool => $e->getId() === 'email-dup-2'
        );

        $mInReplyTo = (new ReflectionClass(DefaultImporter::class))->getMethod('processInReplyTo');
        $mInReplyTo->invoke($importer, $parserReply, $this->createMock(Message::class), $targetEmail, $userMock, $aclReply);

        $this->assertTrue($orderedById, 'Finding #4: processInReplyTo() must order by id deterministically.');
        $this->assertSame(
            $readableCopy,
            $linkedReplied,
            'Finding #4: Unreadable duplicate messageId must not shadow readable Email copy in processInReplyTo().'
        );
    }

    public function testNotificationRecordServiceEnforcesStreamLevelOnAclFalseMandatoryLevelScope(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isSuperAdmin')->willReturn(false);
        $user->method('isEffectiveAdmin')->willReturn(false);
        $user->method('isPortal')->willReturn(false);
        $user->method('isApi')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('getPermissionLevel')->willReturn(Table::LEVEL_NO);
        $acl->method('getLevel')->willReturnCallback(
            static fn (string $scope, string $action): string => match ($action) {
                Table::ACTION_READ => Table::LEVEL_TEAM,
                Table::ACTION_STREAM => Table::LEVEL_OWN,
                default => Table::LEVEL_NO,
            }
        );

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static function (array|string $path, mixed $default = null): mixed {
                if ($path === 'scopes') {
                    return [
                        'CustomStreamEntity' => [
                            'entity' => true,
                            'stream' => true,
                            'acl' => false,
                        ],
                    ];
                }

                return $default;
            }
        );

        $rdbRepo = $this->createMock(RDBRepository::class);
        $em = $this->createMock(EntityManager::class);
        $em->method('hasRepository')->with('CustomStreamEntity')->willReturn(true);
        $em->method('getRepository')->with('CustomStreamEntity')->willReturn($rdbRepo);

        $coreSb = $this->createMock(CoreSelectBuilder::class);
        $coreSb->method('from')->willReturnSelf();
        $coreSb->method('forUser')->willReturnSelf();
        $coreSb->method('withAccessControlFilter')->willReturnSelf();
        $coreSb->method('buildQueryBuilder')->willReturnCallback(
            static fn (): SelectBuilder => SelectBuilder::create()->from('CustomStreamEntity')
        );
        $sbFactory = $this->createMock(SelectBuilderFactory::class);
        $sbFactory->method('create')->willReturn($coreSb);

        $streamFilterApplied = false;
        $streamFilter = $this->createMock(AccessControlFilter::class);
        $streamFilter->method('apply')->willReturnCallback(
            static function (SelectBuilder $qb) use (&$streamFilterApplied): void {
                $streamFilterApplied = true;
                $qb->where(['assignedUserId' => 'u-1']);
            }
        );

        $filterFactory = $this->createMock(AccessControlFilterFactory::class);
        $filterFactory->method('has')->willReturnCallback(
            static fn (string $type, string $name): bool => $type === 'CustomStreamEntity' && $name === 'onlyOwn'
        );
        $filterFactory->method('create')->with('CustomStreamEntity', $user, 'onlyOwn')->willReturn($streamFilter);

        $injectableFactory = $this->createMock(InjectableFactory::class);
        $injectableFactory->method('createWithBinding')
            ->with(AccessControlFilterFactory::class, $this->anything())
            ->willReturn($filterFactory);

        $ref = new ReflectionClass(NotificationRecordService::class);
        /** @var NotificationRecordService $service */
        $service = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('acl')->setValue($service, $acl);
        $ref->getProperty('metadata')->setValue($service, $metadata);
        $ref->getProperty('entityManager')->setValue($service, $em);
        $ref->getProperty('selectBuilderFactory')->setValue($service, $sbFactory);
        $ref->getProperty('injectableFactory')->setValue($service, $injectableFactory);

        $mBuildParentGuard = $ref->getMethod('buildNoteParentAclGuard');
        $mBuildParentGuard->invoke($service, $user);

        $this->assertTrue(
            $streamFilterApplied,
            'Finding #5: acl:false scope with resolved read=team / stream=own must NOT be treated as boolean (must apply onlyOwn stream subquery).'
        );
    }
}
