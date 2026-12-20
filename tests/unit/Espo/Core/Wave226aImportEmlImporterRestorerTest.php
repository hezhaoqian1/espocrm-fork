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
use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\LinkMultiple;
use Espo\Core\FieldProcessing\Relation\LinkMultipleSaver;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\Importer;
use Espo\Core\Mail\Importer\AutoReplyDetector;
use Espo\Core\Mail\Importer\DefaultImporter;
use Espo\Core\Mail\Importer\DefaultParentFinder;
use Espo\Core\Mail\Importer\DuplicateFinder;
use Espo\Core\Mail\Importer\EmailSaver;
use Espo\Core\Mail\Importer\ParentFinder;
use Espo\Core\Mail\Message;
use Espo\Core\Mail\Parser;
use Espo\Core\Mail\ParserFactory;
use Espo\Core\Mail\Parsers\MailMimeParser;
use Espo\Core\Name\Field;
use Espo\Core\Notification\AssignmentNotificator;
use Espo\Core\Notification\AssignmentNotificatorFactory;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Core\ORM\EntityManager;
use Espo\Core\Record\Deleted\DefaultRestorer;
use Espo\Core\Record\Deleted\Restorer;
use Espo\Core\Record\Deleted\RestorerFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\InlineAttachment\InlineAttachmentUtil;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\ORM\BaseEntity;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Exceptions\DeadlockException;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Query\Select;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\TransactionManager;
use Espo\ORM\Type\AttributeType;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Email\ImportEmlService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

/**
 * Wave #226a: Deep Audit HIGH #1/#3, MEDIUM #4/#5, and R1 review closure across
 * ImportEmlService, DefaultImporter, DefaultParentFinder, and DefaultRestorer.
 */
class Wave226aImportEmlImporterRestorerTest extends TestCase
{
    public function testImportEmlServiceHydratesPartialUserAndAttachmentPreservesScopesAndEnforcesInvariants(): void
    {
        $fsNever = $this->createMock(FileStorageManager::class);
        $fsNever->expects($this->never())->method('getContents');

        // 1a. Partially loaded User (isPartiallyLoaded=true, missing fetched isActive) -> must reload & throw Forbidden.
        $partialInactiveUser = $this->createMock(User::class);
        $partialInactiveUser->method('hasId')->willReturn(true);
        $partialInactiveUser->method('getId')->willReturn('u-inactive');
        $partialInactiveUser->method('isPartiallyLoaded')->willReturn(true);
        $partialInactiveUser->method('hasLoadedAttribute')->willReturn(true);
        $partialInactiveUser->method('hasLoadedFetchedAttribute')->willReturn(false); // stale/in-memory spoof!
        $partialInactiveUser->method('isPortal')->willReturn(false);
        $partialInactiveUser->method('isActive')->willReturn(true);

        $dbInactiveUser = $this->createMock(User::class);
        $dbInactiveUser->method('hasId')->willReturn(true);
        $dbInactiveUser->method('getId')->willReturn('u-inactive');
        $dbInactiveUser->method('isPortal')->willReturn(false);
        $dbInactiveUser->method('has')->willReturn(true);
        $dbInactiveUser->method('isActive')->willReturn(false);

        // 1b. Partially loaded OAuth-scoped + impersonated User -> reload MUST preserve scopes & isImpersonated!
        $partialScopedUser = $this->createMock(User::class);
        $partialScopedUser->method('hasId')->willReturn(true);
        $partialScopedUser->method('getId')->willReturn('u-scoped');
        $partialScopedUser->method('isPartiallyLoaded')->willReturn(true);
        $partialScopedUser->method('hasLoadedAttribute')->willReturn(false);
        $partialScopedUser->method('hasLoadedFetchedAttribute')->willReturn(false);
        $partialScopedUser->method('getScopes')->willReturn(['Account']); // does NOT include Import/Email/Admin
        $partialScopedUser->method('isImpersonated')->willReturn(true);

        $capturedScopes = null;
        $capturedImpersonated = false;
        $dbScopedUser = $this->createMock(User::class);
        $dbScopedUser->method('hasId')->willReturn(true);
        $dbScopedUser->method('getId')->willReturn('u-scoped');
        $dbScopedUser->method('isPortal')->willReturn(false);
        $dbScopedUser->method('isActive')->willReturn(true);
        $dbScopedUser->expects($this->once())
            ->method('setScopes')
            ->with(['Account'])
            ->willReturnCallback(static function (array $s) use (&$capturedScopes, $dbScopedUser): User {
                $capturedScopes = $s;

                return $dbScopedUser;
            });
        $dbScopedUser->expects($this->once())
            ->method('setIsImpersonated')
            ->with(true)
            ->willReturnCallback(static function (bool $v) use (&$capturedImpersonated): void {
                $capturedImpersonated = $v;
            });

        $validUser = $this->createMock(User::class);
        $validUser->method('hasId')->willReturn(true);
        $validUser->method('getId')->willReturn('u-ok');
        $validUser->method('isPortal')->willReturn(false);
        $validUser->method('has')->willReturn(true);
        $validUser->method('isActive')->willReturn(true);

        $noIdUser = $this->createMock(User::class);
        $noIdUser->method('hasId')->willReturn(false);
        $noIdUser->method('getId')->willThrowException(new RuntimeException('Entity ID is not set.'));

        $validAtt = $this->createMock(Attachment::class);
        $validAtt->method('hasId')->willReturn(true);
        $validAtt->method('getId')->willReturn('att-valid');
        $validAtt->method('has')->willReturn(true);
        $validAtt->method('isBeingUploaded')->willReturn(false);
        $validAtt->method('getRole')->willReturn(Attachment::ROLE_ATTACHMENT);
        $validAtt->method('getRelatedType')->willReturn('ImportEml');
        $validAtt->method('getParentType')->willReturn(null);
        $validAtt->method('getParentId')->willReturn(null);
        $validAtt->method('getRelatedId')->willReturn(null);

        $linkedAtt = $this->createMock(Attachment::class);
        $linkedAtt->method('hasId')->willReturn(true);
        $linkedAtt->method('getId')->willReturn('att-linked');
        $linkedAtt->method('has')->willReturn(true);
        $linkedAtt->method('isBeingUploaded')->willReturn(false);
        $linkedAtt->method('getRole')->willReturn(Attachment::ROLE_ATTACHMENT);
        $linkedAtt->method('getRelatedType')->willReturn('ImportEml');
        $linkedAtt->method('getParentType')->willReturn('Case');
        $linkedAtt->method('getParentId')->willReturn('case-secret-1');
        $linkedAtt->method('getRelatedId')->willReturn(null);

        $relatedIdLinkedAtt = $this->createMock(Attachment::class);
        $relatedIdLinkedAtt->method('hasId')->willReturn(true);
        $relatedIdLinkedAtt->method('getId')->willReturn('att-rel-id');
        $relatedIdLinkedAtt->method('has')->willReturn(true);
        $relatedIdLinkedAtt->method('isBeingUploaded')->willReturn(false);
        $relatedIdLinkedAtt->method('getRole')->willReturn(Attachment::ROLE_ATTACHMENT);
        $relatedIdLinkedAtt->method('getRelatedType')->willReturn('ImportEml');
        $relatedIdLinkedAtt->method('getParentType')->willReturn(null);
        $relatedIdLinkedAtt->method('getParentId')->willReturn(null);
        $relatedIdLinkedAtt->method('getRelatedId')->willReturn('other-rec-1');

        $wrongRoleAtt = $this->createMock(Attachment::class);
        $wrongRoleAtt->method('hasId')->willReturn(true);
        $wrongRoleAtt->method('getId')->willReturn('att-inline');
        $wrongRoleAtt->method('has')->willReturn(true);
        $wrongRoleAtt->method('isBeingUploaded')->willReturn(false);
        $wrongRoleAtt->method('getRole')->willReturn(Attachment::ROLE_INLINE_ATTACHMENT);
        $wrongRoleAtt->method('getRelatedType')->willReturn('ImportEml');
        $wrongRoleAtt->method('getParentType')->willReturn(null);
        $wrongRoleAtt->method('getParentId')->willReturn(null);
        $wrongRoleAtt->method('getRelatedId')->willReturn(null);

        $wrongRelatedTypeAtt = $this->createMock(Attachment::class);
        $wrongRelatedTypeAtt->method('hasId')->willReturn(true);
        $wrongRelatedTypeAtt->method('getId')->willReturn('att-doc');
        $wrongRelatedTypeAtt->method('has')->willReturn(true);
        $wrongRelatedTypeAtt->method('isBeingUploaded')->willReturn(false);
        $wrongRelatedTypeAtt->method('getRole')->willReturn(Attachment::ROLE_ATTACHMENT);
        $wrongRelatedTypeAtt->method('getRelatedType')->willReturn('Document');
        $wrongRelatedTypeAtt->method('getParentType')->willReturn(null);
        $wrongRelatedTypeAtt->method('getParentId')->willReturn(null);
        $wrongRelatedTypeAtt->method('getRelatedId')->willReturn(null);

        // Partial Attachment (isPartiallyLoaded=true) missing fetched parentId -> must reload DB row ($linkedAtt) & reject.
        $partialAtt = $this->createMock(Attachment::class);
        $partialAtt->method('hasId')->willReturn(true);
        $partialAtt->method('getId')->willReturn('att-linked');
        $partialAtt->method('isPartiallyLoaded')->willReturn(true);
        $partialAtt->method('hasLoadedAttribute')->willReturn(true);
        $partialAtt->method('hasLoadedFetchedAttribute')->willReturn(false);
        $partialAtt->method('isBeingUploaded')->willReturn(false);
        $partialAtt->method('getRole')->willReturn(Attachment::ROLE_ATTACHMENT);
        $partialAtt->method('getRelatedType')->willReturn('ImportEml');
        $partialAtt->method('getParentType')->willReturn(null);
        $partialAtt->method('getParentId')->willReturn(null);
        $partialAtt->method('getRelatedId')->willReturn(null);

        $em = $this->createMock(EntityManager::class);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [User::ENTITY_TYPE, 'u-inactive'] => $dbInactiveUser,
                [User::ENTITY_TYPE, 'u-scoped'] => $dbScopedUser,
                [User::ENTITY_TYPE, 'u-ok'] => $validUser,
                [Attachment::ENTITY_TYPE, 'att-linked'] => $linkedAtt,
                default => null,
            }
        );

        $aclAll = $this->createMock(Acl::class);
        $aclAll->method('checkScope')->willReturn(true);
        $aclAll->method('checkEntityRead')->willReturn(true);
        $aclAll->method('checkEntityDelete')->willReturn(true);

        $aclDeniedScope = $this->createMock(Acl::class);
        $aclDeniedScope->method('checkScope')->willReturn(false);

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('createUserAcl')->willReturnCallback(
            static fn (User $u): Acl => $u === $dbScopedUser ? $aclDeniedScope : $aclAll
        );

        $service = new ImportEmlService(
            $this->createMock(Importer::class),
            $this->createMock(DuplicateFinder::class),
            $em,
            $fsNever,
            $this->createMock(MailMimeParser::class),
        );
        $service->setAclManager($aclMgr);

        // 1a. Partial inactive user reloads from DB and throws Forbidden.
        $this->assertThrowsForbidden(
            fn () => $service->import($validAtt, 'u-inactive', $partialInactiveUser),
            'HIGH #1a: Partial inactive User must reload from DB and throw Forbidden.'
        );

        // 1b. Partial OAuth-scoped + impersonated user reloads and preserves scopes & isImpersonated.
        $this->assertThrowsForbidden(
            fn () => $service->import($validAtt, 'u-scoped', $partialScopedUser),
            'R1-HIGH #1: Hydrated OAuth-scoped User must preserve scopes and deny missing ImportEml scope.'
        );
        $this->assertSame(['Account'], $capturedScopes);
        $this->assertTrue($capturedImpersonated);

        // 1c. User without ID vs non-empty $userId throws Forbidden (not RuntimeException).
        $this->assertThrowsForbidden(
            fn () => $service->import($validAtt, 'u-ok', $noIdUser),
            'R1-LOW #7: User without ID must throw Forbidden (not RuntimeException) on userId mismatch.'
        );

        // 1d. Linked attachments (parentId, relatedId), wrong role, wrong relatedType, and partial attachment all rejected.
        $this->assertThrowsForbidden(
            fn () => $service->import($linkedAtt, 'u-ok', $validUser),
            'HIGH #1b: ImportEmlService must reject Attachment with non-empty parentId.'
        );
        $this->assertThrowsForbidden(
            fn () => $service->import($relatedIdLinkedAtt, 'u-ok', $validUser),
            'R1-TEST: ImportEmlService must reject Attachment with non-empty relatedId.'
        );
        $this->assertThrowsForbidden(
            fn () => $service->import($wrongRoleAtt, 'u-ok', $validUser),
            'R1-TEST: ImportEmlService must reject Attachment with role != ROLE_ATTACHMENT.'
        );
        $this->assertThrowsForbidden(
            fn () => $service->import($wrongRelatedTypeAtt, 'u-ok', $validUser),
            'HIGH #1c: ImportEmlService must reject Attachment with relatedType != ImportEml.'
        );
        $this->assertThrowsForbidden(
            fn () => $service->import($partialAtt, 'u-ok', $validUser),
            'HIGH #1d: Partially loaded Attachment must reload from DB and reject linked row.'
        );
    }

    public function testImportEmlServiceGatesEmailUsersRelateAndHandlesPostCommitCleanupInAndOutOfTx(): void
    {
        $user = $this->createMock(User::class);
        $user->method('hasId')->willReturn(true);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);
        $user->method('has')->willReturn(true);
        $user->method('isActive')->willReturn(true);

        $att = $this->createMock(Attachment::class);
        $att->method('hasId')->willReturn(true);
        $att->method('getId')->willReturn('att-eml-1');
        $att->method('has')->willReturn(true);
        $att->method('isBeingUploaded')->willReturn(false);
        $att->method('getRole')->willReturn(Attachment::ROLE_ATTACHMENT);
        $att->method('getRelatedType')->willReturn('ImportEml');
        $att->method('getParentType')->willReturn(null);
        $att->method('getParentId')->willReturn(null);
        $att->method('getRelatedId')->willReturn(null);

        // 2a. Email created by another user and NOT editable by u-1 must NEVER be linked via relateById().
        $foreignEmail = $this->createMock(Email::class);
        $foreignEmail->method('getId')->willReturn('email-foreign-1');
        $foreignEmail->method('get')->willReturnCallback(
            static fn (string $a): mixed => $a === 'createdById' ? 'u-admin-1' : null
        );
        $foreignEmail->method('getUsers')->willReturn(LinkMultiple::create());

        $foreignUsersRel = $this->createMock(RDBRelation::class);
        $foreignUsersRel->expects($this->never())->method('relateById');

        // 2b. Legitimately imported Email created by u-1 MUST link u-1 even when Email.users is readOnly in metadata.
        $ownImportedEmail = $this->createMock(Email::class);
        $ownImportedEmail->method('getId')->willReturn('email-own-1');
        $ownImportedEmail->method('get')->willReturnCallback(
            static fn (string $a): mixed => $a === 'createdById' ? 'u-1' : null
        );
        $ownImportedEmail->method('getUsers')->willReturn(LinkMultiple::create());

        $ownUsersRel = $this->createMock(RDBRelation::class);
        $ownUsersRel->expects($this->once())->method('relateById')->with('u-1');

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getRelation')->willReturnCallback(
            static fn (Entity $e, string $link): RDBRelation =>
                $e === $foreignEmail ? $foreignUsersRel : $ownUsersRel
        );

        $inTx = false;
        $savepointCalls = 0;
        $txMgr = $this->createMock(TransactionManager::class);
        $txMgr->method('isStarted')->willReturnCallback(static function () use (&$inTx): bool {
            return $inTx;
        });
        $txMgr->method('run')->willReturnCallback(static function (Closure $fn) use (&$savepointCalls): mixed {
            $savepointCalls++;

            return $fn();
        });

        $removeBehavior = 'runtime';
        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);
        $em->method('getTransactionManager')->willReturn($txMgr);
        $em->method('removeEntity')->with($att)->willReturnCallback(static function () use (&$removeBehavior): void {
            if ($removeBehavior === 'deadlock') {
                throw new DeadlockException('Deadlock detected');
            }

            throw new RuntimeException('Post-commit cleanup transient IO error');
        });

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);
        $acl->method('checkEntityDelete')->willReturn(true);
        $acl->method('checkEntityEdit')->willReturn(false);

        $aclMgr = $this->createMock(AclManager::class);
        $aclMgr->method('createUserAcl')->with($user)->willReturn($acl);

        $fs = $this->createMock(FileStorageManager::class);
        $fs->method('getContents')->willReturn("Subject: Test\r\n\r\nHello");

        $parser = $this->createMock(MailMimeParser::class);
        $parser->method('getMessageId')->willReturn(null);

        $importer = $this->createMock(Importer::class);
        $importer->method('import')->willReturnOnConsecutiveCalls(
            $foreignEmail,
            $ownImportedEmail,
            $foreignEmail,
            $foreignEmail,
            $foreignEmail,
        );

        $service = new ImportEmlService(
            $importer,
            $this->createMock(DuplicateFinder::class),
            $em,
            $fs,
            $parser,
        );
        $service->setAclManager($aclMgr);

        // Outside tx: foreign email not linked, transient RuntimeException swallowed.
        $this->assertSame($foreignEmail, $service->import($att, 'u-1', $user));
        // Outside tx: own email linked, transient RuntimeException swallowed.
        $this->assertSame($ownImportedEmail, $service->import($att, 'u-1', $user));
        $this->assertSame(0, $savepointCalls);

        // Outside tx: even DeadlockException on best-effort post-commit cleanup is swallowed (Email already committed).
        $removeBehavior = 'deadlock';
        $this->assertSame($foreignEmail, $service->import($att, 'u-1', $user));

        // Inside tx: non-deadlock error runs inside nested savepoint (PG 25P02 safe) and is swallowed.
        $inTx = true;
        $removeBehavior = 'runtime';
        $this->assertSame($foreignEmail, $service->import($att, 'u-1', $user));
        $this->assertSame(1, $savepointCalls, 'Inside active transaction, cleanup must wrap in nested savepoint.');

        // Inside tx: DeadlockException MUST be rethrown so outer transaction can roll back / retry!
        $removeBehavior = 'deadlock';
        $caughtDeadlock = false;
        try {
            $service->import($att, 'u-1', $user);
        } catch (DeadlockException) {
            $caughtDeadlock = true;
        }
        $this->assertTrue($caughtDeadlock, 'Inside active transaction, DeadlockException during cleanup must be rethrown.');
        $this->assertSame(2, $savepointCalls);
    }

    public function testDefaultImporterBeingImportedDuplicatePreservesBodyAndNeutralizesAllEphemeralVariants(): void
    {
        $inlineAtt = $this->createMock(Attachment::class);
        $inlineAtt->method('hasId')->willReturn(true);
        $inlineAtt->method('getId')->willReturn('inl-ephemeral-1');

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
                'bodyPlain' => ['type' => Entity::TEXT],
                'from' => ['type' => Entity::VARCHAR],
                'to' => ['type' => Entity::VARCHAR],
                'cc' => ['type' => Entity::VARCHAR],
                'bcc' => ['type' => Entity::VARCHAR],
                'replyTo' => ['type' => Entity::VARCHAR],
                'parentType' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'fromString' => ['type' => Entity::VARCHAR],
                'replyToString' => ['type' => Entity::VARCHAR],
                'teamsIds' => ['type' => Entity::JSON_ARRAY],
                'usersIds' => ['type' => Entity::JSON_ARRAY],
                'assignedUsersIds' => ['type' => Entity::JSON_ARRAY],
                'attachmentsIds' => ['type' => Entity::JSON_ARRAY],
                'addressNameMap' => ['type' => Entity::JSON_OBJECT],
            ],
            'relations' => [
                Field::TEAMS => ['type' => Entity::MANY_MANY],
                'users' => ['type' => Entity::MANY_MANY],
                Field::ASSIGNED_USERS => ['type' => Entity::MANY_MANY],
            ],
        ];

        $emailNew = new Email(Email::ENTITY_TYPE, $emailDefs, null, $this->createMock(ValueAccessorFactory::class));
        $emailNew->set([
            'isHtml' => true,
            'body' =>
                '<p>Hello KeepMe ' .
                '<img src="?entryPoint=attachment&id=inl-ephemeral-1">' .
                '<img src="?entryPoint=attachment&amp;id=INL-EPHEMERAL-1">' .
                '<img src="?entryPoint=attachment&AMP;id=inl-ephemeral-1">' .
                '<img src="&#63;entryPoint=attachment&#38;id=inl-ephemeral-1">' .
                '<img src="?entryPoint=attachment&id=inl-keep-other-77"></p>',
            'bodyPlain' => 'Parsed Plain',
            'teamsIds' => [],
            'usersIds' => [],
        ]);

        // Case A: $duplicate already has populated plain-text body (isHtml=false vs $emailNew isHtml=true) -> must NOT overwrite!
        $dupPopulated = new Email(Email::ENTITY_TYPE, $emailDefs, null, $this->createMock(ValueAccessorFactory::class));
        $dupPopulated->set([
            'id' => 'dup-1',
            'status' => Email::STATUS_BEING_IMPORTED,
            'isHtml' => false,
            'body' => 'Winner body <img src="?entryPoint=attachment&id=inl-winner-99">',
            'bodyPlain' => 'Winner Plain',
        ]);

        // Case B: $duplicate has empty body -> surrounding HTML & non-ephemeral URL preserved, ALL ephemeral variants neutralized!
        $dupEmpty = new Email(Email::ENTITY_TYPE, $emailDefs, null, $this->createMock(ValueAccessorFactory::class));
        $dupEmpty->set([
            'id' => 'dup-2',
            'status' => Email::STATUS_BEING_IMPORTED,
            'isHtml' => false,
            'body' => null,
            'bodyPlain' => null,
        ]);

        $notificatorFactory = $this->createMock(AssignmentNotificatorFactory::class);
        $notificatorFactory->method('createByClass')->willReturn($this->createMock(AssignmentNotificator::class));

        $importer = new DefaultImporter(
            $this->createMock(EntityManager::class),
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

        $copyMethod = new ReflectionMethod(DefaultImporter::class, 'copyAttributesToDuplicate');
        $copyMethod->invoke($importer, $emailNew, $dupPopulated, [$inlineAtt]);
        $copyMethod->invoke($importer, $emailNew, $dupEmpty, [$inlineAtt]);

        $this->assertSame('Winner body <img src="?entryPoint=attachment&id=inl-winner-99">', $dupPopulated->getBody());
        $this->assertSame('Winner Plain', $dupPopulated->getBodyPlain());
        $this->assertFalse($dupPopulated->isHtml(), 'HIGH #3a: Must preserve existing $duplicate->isHtml.');

        $copiedBody = (string) ($dupEmpty->getBody() ?? '');
        $this->assertStringContainsString('<p>Hello KeepMe ', $copiedBody, 'Must preserve surrounding HTML.');
        $this->assertStringContainsString('?entryPoint=attachment&id=inl-keep-other-77', $copiedBody, 'Non-ephemeral inline URL must remain intact.');
        $this->assertStringNotContainsString('?entryPoint=attachment&id=inl-ephemeral-1', $copiedBody);
        $this->assertStringNotContainsString('?entryPoint=attachment&amp;id=INL-EPHEMERAL-1', $copiedBody);
        $this->assertStringNotContainsString('?entryPoint=attachment&AMP;id=inl-ephemeral-1', $copiedBody);
        $this->assertStringNotContainsString('&#63;entryPoint=attachment&#38;id=inl-ephemeral-1', $copiedBody);
        $this->assertStringContainsString('?entryPoint=%61ttachment&id=inl-ephemeral-1', $copiedBody);
        $this->assertStringContainsString('?entryPoint=%61ttachment&id=INL-EPHEMERAL-1', $copiedBody);
        $this->assertStringContainsString('?entryPoint=%61ttachment&AMP;id=inl-ephemeral-1', $copiedBody);
        $this->assertStringContainsString('?entryPoint=%61ttachment&#38;id=inl-ephemeral-1', $copiedBody);
        $this->assertSame(
            ['inl-keep-other-77'],
            InlineAttachmentUtil::extractDecodedIds($copiedBody),
            'Only non-ephemeral inline attachment IDs may remain live after HTML decoding.'
        );
        $this->assertSame('Parsed Plain', $dupEmpty->getBodyPlain());
        $this->assertTrue($dupEmpty->isHtml());
    }

    public function testDefaultImporterAndParentFinderEnforceForbiddenLinksAndAttributesWithPositiveControls(): void
    {
        $repliedEmail = $this->createMock(Email::class);
        $repliedEmail->method('getId')->willReturn('email-orig-1');
        $repliedEmail->method('getTeams')->willReturn(LinkMultiple::create()->withAddedId('team-1'));

        $repliedSb = $this->createMock(RDBSelectBuilder::class);
        $repliedSb->method('where')->willReturnSelf();
        $repliedSb->method('order')->willReturnSelf();
        $repliedSb->method('find')->willReturn(new EntityCollection([$repliedEmail], Email::ENTITY_TYPE));

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('where')->willReturn($repliedSb);

        $team = $this->createMock(Team::class);
        $team->method('getId')->willReturn('team-1');

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getEntityById')->with(Team::ENTITY_TYPE, 'team-1')->willReturn($team);

        $parser = $this->createMock(Parser::class);
        $parser->method('hasHeader')->with($this->anything(), 'in-Reply-To')->willReturn(true);
        $parser->method('getHeader')->with($this->anything(), 'in-Reply-To')->willReturn('<msg-1@example.com>');

        $notificatorFactory = $this->createMock(AssignmentNotificatorFactory::class);
        $notificatorFactory->method('createByClass')->willReturn($this->createMock(AssignmentNotificator::class));

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $k): mixed => $k === 'emailKeepParentTeamsEntityList' ? [Account::ENTITY_TYPE] : false
        );

        $importer = new DefaultImporter(
            $em,
            $config,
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

        $makeAcl = function (array $forbiddenLinks = [], array $forbiddenAttrs = []): Acl {
            $acl = $this->createMock(Acl::class);
            $acl->method('checkScope')->willReturn(true);
            $acl->method('checkField')->willReturn(true);
            $acl->method('checkEntityRead')->willReturn(true);
            $acl->method('getPermissionLevel')->with('assignmentPermission')->willReturn(Table::LEVEL_ALL);
            $acl->method('getScopeForbiddenFieldList')->willReturn([]);
            $acl->method('getScopeForbiddenLinkList')->willReturnCallback(
                static fn (string $s, string $a): array => $forbiddenLinks[$s][$a] ?? []
            );
            $acl->method('getScopeForbiddenAttributeList')->willReturnCallback(
                static fn (string $s, string $a): array => $forbiddenAttrs[$s][$a] ?? []
            );

            return $acl;
        };

        $mInReplyTo = new ReflectionMethod(DefaultImporter::class, 'processInReplyTo');

        // 4a-pos: Positive control — permissive ACL links $repliedEmail AND inherits team-1.
        $emailPos = $this->createMock(Email::class);
        $emailPos->expects($this->once())->method('setReplied')->with($repliedEmail);
        $emailPos->expects($this->once())->method('addTeamId')->with('team-1');
        $mInReplyTo->invoke($importer, $parser, $this->createMock(Message::class), $emailPos, $this->createMock(User::class), $makeAcl());

        // 4a-neg1: Forbidden link 'replied' on EDIT blocks setReplied.
        $emailNegLink = $this->createMock(Email::class);
        $emailNegLink->expects($this->never())->method('setReplied');
        $mInReplyTo->invoke(
            $importer,
            $parser,
            $this->createMock(Message::class),
            $emailNegLink,
            $this->createMock(User::class),
            $makeAcl(forbiddenLinks: [Email::ENTITY_TYPE => [Table::ACTION_EDIT => ['replied']]])
        );

        // 4a-neg2: Forbidden attribute 'repliedId' on EDIT or 'messageId' on READ blocks setReplied.
        $emailNegAttr = $this->createMock(Email::class);
        $emailNegAttr->expects($this->never())->method('setReplied');
        $mInReplyTo->invoke(
            $importer,
            $parser,
            $this->createMock(Message::class),
            $emailNegAttr,
            $this->createMock(User::class),
            $makeAcl(forbiddenAttrs: [Email::ENTITY_TYPE => [Table::ACTION_READ => ['messageId']]])
        );

        // 4a-neg3: processEmailWithParent positive control + Account.teams forbidden link negative control.
        $mWithParent = new ReflectionMethod(DefaultImporter::class, 'processEmailWithParent');
        $parentAcc = $this->createMock(CoreEntity::class);
        $parentAcc->method('getLinkMultipleIdList')->with(Field::TEAMS)->willReturn(['team-1']);

        $emailParentPos = $this->createMock(Email::class);
        $emailParentPos->method('get')->willReturnCallback(
            static fn (string $a): mixed => match ($a) {
                'parentType' => Account::ENTITY_TYPE,
                'parentId' => 'acc-1',
                default => null,
            }
        );
        $emailParentPos->expects($this->once())->method('addTeamId')->with('team-1');
        $mWithParent->invoke($importer, $emailParentPos, $parentAcc, $this->createMock(User::class), $makeAcl());

        $emailParentNeg = $this->createMock(Email::class);
        $emailParentNeg->method('get')->willReturnCallback(
            static fn (string $a): mixed => match ($a) {
                'parentType' => Account::ENTITY_TYPE,
                'parentId' => 'acc-1',
                default => null,
            }
        );
        $emailParentNeg->expects($this->never())->method('addTeamId');
        $mWithParent->invoke(
            $importer,
            $emailParentNeg,
            $parentAcc,
            $this->createMock(User::class),
            $makeAcl(forbiddenLinks: [Account::ENTITY_TYPE => [Table::ACTION_READ => [Field::TEAMS]]])
        );

        // 4b. DefaultParentFinder positive & negative controls across getFromLead, getFromReplied, and getByAddressForAcl.
        $etProp = new ReflectionProperty(BaseEntity::class, 'entityType');
        $acc = $this->createMock(Account::class);
        $acc->method('hasId')->willReturn(true);
        $acc->method('getId')->willReturn('acc-conv-1');
        $etProp->setValue($acc, Account::ENTITY_TYPE);

        $lead = $this->createMock(Lead::class);
        $lead->method('getStatus')->willReturn(Lead::STATUS_CONVERTED);
        $lead->method('getCreatedAccount')->willReturn($acc);
        $lead->method('getCreatedContact')->willReturn(null);

        $contact = $this->createMock(Contact::class);
        $contact->method('hasId')->willReturn(true);
        $contact->method('getId')->willReturn('c-1');
        $contact->method('getAccount')->willReturn(null);
        $etProp->setValue($contact, Contact::ENTITY_TYPE);

        $contactSb = $this->createMock(RDBSelectBuilder::class);
        $contactSb->method('where')->willReturnSelf();
        $contactSb->method('order')->willReturnSelf();
        $contactSb->method('limit')->willReturnSelf();
        $contactSb->method('find')->willReturn(new EntityCollection([$contact], Contact::ENTITY_TYPE));
        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('where')->willReturn($contactSb);

        $emptySb = $this->createMock(RDBSelectBuilder::class);
        $emptySb->method('where')->willReturnSelf();
        $emptySb->method('order')->willReturnSelf();
        $emptySb->method('limit')->willReturnSelf();
        $emptySb->method('find')->willReturn(new EntityCollection([]));
        $emptyRepo = $this->createMock(RDBRepository::class);
        $emptyRepo->method('where')->willReturn($emptySb);

        $emailDefs = EntityDefs::fromRaw([
            'fields' => [Field::PARENT => ['type' => 'linkParent', 'entityList' => [Account::ENTITY_TYPE, Contact::ENTITY_TYPE, Lead::ENTITY_TYPE]]],
        ], Email::ENTITY_TYPE);
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with(Email::ENTITY_TYPE)->willReturn($emailDefs);

        $emFinder = $this->createMock(EntityManager::class);
        $emFinder->method('getDefs')->willReturn($defs);
        $emFinder->method('hasRepository')->willReturn(true);
        $emFinder->method('getEntityById')->with(Account::ENTITY_TYPE, 'acc-conv-1')->willReturn($acc);
        $emFinder->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $cls): RDBRepository => $cls === Contact::class ? $contactRepo : $emptyRepo
        );

        $finder = new DefaultParentFinder($emFinder, $this->createMock(Config::class), $this->createMock(Metadata::class));

        // getFromLead positive control vs forbidden createdAccount link vs forbidden status attr.
        $mFromLead = new ReflectionMethod(DefaultParentFinder::class, 'getFromLead');
        $this->assertSame($acc, $mFromLead->invoke($finder, $lead, $makeAcl()), 'Positive control: getFromLead resolves readable createdAccount.');
        $this->assertNull(
            $mFromLead->invoke($finder, $lead, $makeAcl(forbiddenLinks: [Lead::ENTITY_TYPE => [Table::ACTION_READ => ['createdAccount']]])),
            'MEDIUM #4: getFromLead must block forbidden createdAccount link.'
        );
        $this->assertNull(
            $mFromLead->invoke($finder, $lead, $makeAcl(forbiddenAttrs: [Lead::ENTITY_TYPE => [Table::ACTION_READ => ['status']]])),
            'MEDIUM #4: getFromLead must block forbidden Lead.status attribute.'
        );

        // getFromReplied positive control vs forbidden Email.replied READ link.
        $repliedWithParent = $this->createMock(Email::class);
        $repliedWithParent->method('getParent')->willReturn($acc);
        $childEmail = $this->createMock(Email::class);
        $childEmail->method('getReplied')->willReturn($repliedWithParent);
        $mFromReplied = new ReflectionMethod(DefaultParentFinder::class, 'getFromReplied');
        $this->assertSame($acc, $mFromReplied->invoke($finder, $childEmail, $makeAcl()), 'Positive control: getFromReplied resolves readable parent.');
        $this->assertNull(
            $mFromReplied->invoke($finder, $childEmail, $makeAcl(forbiddenLinks: [Email::ENTITY_TYPE => [Table::ACTION_READ => ['replied']]])),
            'R1-MEDIUM #4: getFromReplied must enforce Email.replied READ link ACL.'
        );

        // getByAddressForAcl positive control vs forbidden Contact.emailAddresses link & emailAddressData attr.
        $mByAddr = new ReflectionMethod(DefaultParentFinder::class, 'getByAddressForAcl');
        $this->assertSame($contact, $mByAddr->invoke($finder, 'a@example.com', $makeAcl()), 'Positive control: getByAddressForAcl resolves Contact.');
        $this->assertNull(
            $mByAddr->invoke($finder, 'a@example.com', $makeAcl(forbiddenLinks: [Contact::ENTITY_TYPE => [Table::ACTION_READ => ['emailAddresses']]])),
            'R1-MEDIUM #4: getByAddressForAcl must enforce Contact.emailAddresses link READ ACL.'
        );
        $this->assertNull(
            $mByAddr->invoke($finder, 'a@example.com', $makeAcl(forbiddenAttrs: [Contact::ENTITY_TYPE => [Table::ACTION_READ => ['emailAddressData']]])),
            'R1-MEDIUM #4: getByAddressForAcl must enforce Contact.emailAddressData attribute READ ACL.'
        );
    }

    public function testDefaultRestorerValidatesCustomOrderRealMetadataOrderDisabledAndModifiedAt(): void
    {
        $parentDefs = EntityDefs::fromRaw([
            'relations' => [
                'badOrderItems' => ['type' => Entity::HAS_MANY, 'entity' => 'BadOrderItem', 'foreign' => 'parent', 'cascadeRemoval' => true, 'orderBy' => 'customOrderAttr', 'order' => 'ASC'],
                'rawSqlItems' => ['type' => Entity::HAS_MANY, 'entity' => 'BadOrderItem', 'foreign' => 'parent', 'cascadeRemoval' => true, 'orderBy' => 'rawSqlOrderAttr', 'order' => 'ASC'],
                'badDescDirItems' => ['type' => Entity::HAS_MANY, 'entity' => 'BadOrderItem', 'foreign' => 'parent', 'cascadeRemoval' => true, 'orderBy' => 'badDescDirAttr', 'order' => 'ASC'],
                'belongsToParentJoinItems' => ['type' => Entity::HAS_MANY, 'entity' => 'BadOrderItem', 'foreign' => 'parent', 'cascadeRemoval' => true, 'orderBy' => 'belongsToParentOrderAttr', 'order' => 'ASC'],
                'missingTargetJoinItems' => ['type' => Entity::HAS_MANY, 'entity' => 'BadOrderItem', 'foreign' => 'parent', 'cascadeRemoval' => true, 'orderBy' => 'missingTargetOrderAttr', 'order' => 'ASC'],
                'onlyMiddleJoinItems' => ['type' => Entity::HAS_MANY, 'entity' => 'BadOrderItem', 'foreign' => 'parent', 'cascadeRemoval' => true, 'orderBy' => 'onlyMiddleOrderAttr', 'order' => 'ASC'],
                'disabledFieldItems' => ['type' => Entity::HAS_MANY, 'entity' => 'DisabledFieldItem', 'foreign' => 'parent', 'cascadeRemoval' => true, 'orderBy' => 'addressCity', 'order' => 'ASC'],
                'disabledTypeItems' => ['type' => Entity::HAS_MANY, 'entity' => 'DisabledFieldItem', 'foreign' => 'parent', 'cascadeRemoval' => true, 'orderBy' => 'notesBody', 'order' => 'ASC'],
                'disabledFieldDefsTypeItems' => ['type' => Entity::HAS_MANY, 'entity' => 'DisabledFieldItem', 'foreign' => 'parent', 'cascadeRemoval' => true, 'orderBy' => 'geoLoc', 'order' => 'ASC'],
                'currencyOrderItems' => ['type' => Entity::HAS_MANY, 'entity' => 'RichOrderItem', 'foreign' => 'parent', 'cascadeRemoval' => true, 'orderBy' => 'amount', 'order' => 'DESC'],
                'durationOrderItems' => ['type' => Entity::HAS_MANY, 'entity' => 'RichOrderItem', 'foreign' => 'parent', 'cascadeRemoval' => true, 'orderBy' => 'duration', 'order' => 'ASC'],
                'emailOrderItems' => ['type' => Entity::HAS_MANY, 'entity' => 'RichOrderItem', 'foreign' => 'parent', 'cascadeRemoval' => true, 'orderBy' => 'emailAddress', 'order' => 'ASC'],
                'inlineCurrItems' => ['type' => Entity::HAS_MANY, 'entity' => 'RichOrderItem', 'foreign' => 'parent', 'cascadeRemoval' => true, 'orderBy' => 'amountConverted', 'order' => 'ASC'],
                'multiCurr10Items' => ['type' => Entity::HAS_MANY, 'entity' => 'RichOrderItem', 'foreign' => 'parent', 'cascadeRemoval' => true, 'orderBy' => 'amountConverted10', 'order' => 'ASC'],
            ],
        ], 'ParentRec');

        // BadOrderItem: foreign/non-storable modifiedAt -> must NOT emit modifiedAt>=, and unsafe custom orders rejected.
        $badOrderItemDefs = EntityDefs::fromRaw([
            'attributes' => [
                Attribute::ID => ['type' => AttributeType::ID],
                Attribute::DELETED => ['type' => AttributeType::BOOL],
                Field::MODIFIED_AT => ['type' => AttributeType::FOREIGN, 'relation' => 'parent', 'foreign' => Field::MODIFIED_AT],
                'rank' => ['type' => AttributeType::INT],
                'customOrderAttr' => ['type' => AttributeType::VARCHAR, 'notStorable' => true, 'order' => ['order' => [['nonExistentSqlExpr()', '{direction}']]]],
                'rawSqlOrderAttr' => ['type' => AttributeType::VARCHAR, 'notStorable' => true, 'order' => ['sql' => 'nonExistentSqlExpr()']],
                'badDescDirAttr' => ['type' => AttributeType::VARCHAR, 'notStorable' => true, 'order' => ['order' => [['rank', 'DESC']]]],
                'belongsToParentOrderAttr' => ['type' => AttributeType::VARCHAR, 'notStorable' => true, 'order' => ['order' => [['polyParent.name', '{direction}']], 'leftJoins' => ['polyParent']]],
                'missingTargetOrderAttr' => ['type' => AttributeType::VARCHAR, 'notStorable' => true, 'order' => ['order' => [['ghostRel.name', '{direction}']], 'leftJoins' => [['ghostRel', 'ghostRel']]]],
                'onlyMiddleOrderAttr' => ['type' => AttributeType::VARCHAR, 'notStorable' => true, 'order' => ['order' => [['emailMid.lower', '{direction}']], 'leftJoins' => [['emailAddresses', 'emailMid', [], ['onlyMiddle' => true]]]]],
            ],
            'relations' => [
                'parent' => ['type' => Entity::BELONGS_TO, 'entity' => 'ParentRec'],
                'polyParent' => ['type' => Entity::BELONGS_TO_PARENT],
                'ghostRel' => ['type' => Entity::BELONGS_TO, 'entity' => 'GhostMissingEntity'],
                'emailAddresses' => ['type' => Entity::MANY_MANY, 'entity' => 'EmailAddress'],
            ],
        ], 'BadOrderItem');

        // DisabledFieldItem: real ORM attributes (NO 'field' param!) owned by compound field 'address' (orderDisabled=true)
        // and field 'notesBody' whose field type 'wysiwygCustom' has orderDisabled=true.
        $disabledFieldItemDefs = EntityDefs::fromRaw([
            'attributes' => [
                Attribute::ID => ['type' => AttributeType::ID],
                Attribute::DELETED => ['type' => AttributeType::BOOL],
                Field::MODIFIED_AT => ['type' => AttributeType::DATETIME],
                'addressCity' => ['type' => AttributeType::VARCHAR],
                'notesBody' => ['type' => AttributeType::TEXT],
                'geoLoc' => ['type' => AttributeType::VARCHAR],
            ],
            'relations' => ['parent' => ['type' => Entity::BELONGS_TO, 'entity' => 'ParentRec']],
        ], 'DisabledFieldItem');

        // Build a realistic 10-currency no-join IF chain (depth 13 > old cap 10).
        $chain = '0';
        foreach (['C10', 'C9', 'C8', 'C7', 'C6', 'C5', 'C4', 'C3', 'C2', 'C1'] as $code) {
            $chain = "IF:(EQUAL:(amountCurrency, '$code'), CURRENCY_RATE:('$code'), $chain)";
        }
        $multiCurr10Expr = "MUL:(amount, IF:(EQUAL:(amountCurrency, 'USD'), 1, $chain))";

        // RichOrderItem: real EspoCRM built-in custom orders (Currency MUL + Currency inline IF/CURRENCY_RATE, Meeting duration, Email leftJoin).
        $richOrderItemDefs = EntityDefs::fromRaw([
            'attributes' => [
                Attribute::ID => ['type' => AttributeType::ID],
                Attribute::DELETED => ['type' => AttributeType::BOOL],
                Field::MODIFIED_AT => ['type' => AttributeType::DATETIME],
                'dateStart' => ['type' => AttributeType::DATETIME],
                'dateEnd' => ['type' => AttributeType::DATETIME],
                'amountCurrency' => ['type' => AttributeType::VARCHAR],
                'amount' => [
                    'type' => AttributeType::FLOAT,
                    'order' => [
                        'order' => [['MUL:(amount, amountCurrencyRecordRate.rate)', '{direction}']],
                        'leftJoins' => [['Currency', 'amountCurrencyRecordRate', ['amountCurrencyRecordRate.id:' => 'amountCurrency']]],
                    ],
                ],
                'amountConverted' => [
                    'type' => AttributeType::FLOAT,
                    'notStorable' => true,
                    'order' => [
                        'order' => [["MUL:(amount, IF:(EQUAL:(amountCurrency, 'USD'), CURRENCY_RATE:('USD'), 0))", '{direction}']],
                    ],
                ],
                'amountConverted10' => [
                    'type' => AttributeType::FLOAT,
                    'notStorable' => true,
                    'order' => [
                        'order' => [[$multiCurr10Expr, '{direction}']],
                    ],
                ],
                'duration' => [
                    'type' => AttributeType::INT,
                    'notStorable' => true,
                    'order' => [
                        'order' => [['TIMESTAMPDIFF_SECOND:(dateStart, dateEnd)', '{direction}']],
                    ],
                ],
                'emailAddress' => [
                    'type' => AttributeType::VARCHAR,
                    'notStorable' => true,
                    'order' => [
                        'order' => [['emailAddresses.lower', '{direction}']],
                        'leftJoins' => [['emailAddresses', 'emailAddresses', ['primary' => true]]],
                    ],
                ],
            ],
            'relations' => [
                'parent' => ['type' => Entity::BELONGS_TO, 'entity' => 'ParentRec'],
                'emailAddresses' => [
                    'type' => Entity::MANY_MANY,
                    'entity' => 'EmailAddress',
                    'relationName' => 'entityEmailAddress',
                    'midKeys' => ['entityId', 'emailAddressId'],
                    'additionalColumns' => ['primary' => ['type' => AttributeType::BOOL]],
                ],
            ],
        ], 'RichOrderItem');

        $currencyDefs = EntityDefs::fromRaw([
            'attributes' => [Attribute::ID => ['type' => AttributeType::ID], 'rate' => ['type' => AttributeType::FLOAT]],
        ], 'Currency');
        $emailAddressDefs = EntityDefs::fromRaw([
            'attributes' => [Attribute::ID => ['type' => AttributeType::ID], 'lower' => ['type' => AttributeType::VARCHAR]],
        ], 'EmailAddress');

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with('ParentRec')->willReturn($parentDefs);
        $defs->method('tryGetEntity')->willReturnCallback(
            static fn (string $t): ?EntityDefs => match ($t) {
                'BadOrderItem' => $badOrderItemDefs,
                'DisabledFieldItem' => $disabledFieldItemDefs,
                'RichOrderItem' => $richOrderItemDefs,
                'Currency' => $currencyDefs,
                'EmailAddress' => $emailAddressDefs,
                default => null,
            }
        );

        $capturedByLink = [];
        $em = $this->createMock(EntityManager::class);
        $tx = $this->createMock(TransactionManager::class);
        $tx->method('run')->willReturnCallback(static fn (Closure $fn) => $fn());
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->with('ParentRec')->willReturn($this->createMock(RDBRepository::class));
        $em->method('getRelation')->willReturnCallback(
            function (Entity $e, string $link) use (&$capturedByLink): RDBRelation {
                $relSb = $this->createMock(RDBRelationSelectBuilder::class);
                $relSb->method('sth')->willReturnSelf();
                $relSb->method('where')->willReturnCallback(
                    static function (array $w) use (&$capturedByLink, $link, $relSb): RDBRelationSelectBuilder {
                        $capturedByLink[$link]['where'] = $w;

                        return $relSb;
                    }
                );
                $relSb->method('find')->willReturn(new EntityCollection([]));

                $rel = $this->createMock(RDBRelation::class);
                $rel->method('clone')->willReturnCallback(
                    static function (Select $q) use (&$capturedByLink, $link, $relSb): RDBRelationSelectBuilder {
                        $capturedByLink[$link]['select'] = $q;

                        return $relSb;
                    }
                );

                return $rel;
            }
        );

        $metadataMap = [
            'entityDefs.DisabledFieldItem.fields' => [
                'address' => ['type' => 'address', 'orderDisabled' => true],
                'notesBody' => ['type' => 'wysiwygCustom'],
                'geoLoc' => ['type' => 'mapCustom'],
            ],
            'entityDefs.DisabledFieldItem.fields.address.orderDisabled' => true,
            'entityDefs.DisabledFieldItem.fields.notesBody.type' => 'wysiwygCustom',
            'entityDefs.DisabledFieldItem.fields.geoLoc.type' => 'mapCustom',
            'fields.address' => ['actualFields' => ['street', 'city', 'state', 'country', 'postalCode'], 'naming' => 'suffix'],
            'fields.wysiwygCustom' => ['orderDisabled' => true],
            'fields.wysiwygCustom.orderDisabled' => true,
            'fields.mapCustom.fieldDefs.orderDisabled' => true,
        ];
        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturnCallback(
            static fn (mixed $path): mixed => is_array($path) ? ($metadataMap[implode('.', $path)] ?? null) : ($metadataMap[(string) $path] ?? null)
        );

        $parent = new CoreEntity('ParentRec', [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                Attribute::DELETED => ['type' => Entity::BOOL],
                Field::MODIFIED_AT => ['type' => Entity::DATETIME],
            ],
        ]);
        $parent->set([Attribute::ID => 'p-1', Attribute::DELETED => true, Field::MODIFIED_AT => '2026-12-20 10:00:00']);

        $restorer = new DefaultRestorer($em, $metadata, $this->createMock(RestorerFactory::class));
        $restorer->restore($parent);

        $orderExprsOf = static function (string $link) use ($capturedByLink): array {
            /** @var Select $s */
            $s = $capturedByLink[$link]['select'];

            return array_map(static fn ($o): string => $o->getExpression()->getValue(), $s->getOrder());
        };

        // Negative controls: bad custom expr, raw SQL, invalid DESC, unjoinable/dangling/onlyMiddle joins, compound & type-level orderDisabled.
        $this->assertSame([Attribute::ID], $orderExprsOf('badOrderItems'), 'Invalid custom order expr must fall back to id ASC.');
        $this->assertSame([Attribute::ID], $orderExprsOf('rawSqlItems'), 'R1-HIGH #2: Legacy raw sql order must fall back to id ASC.');
        $this->assertSame([Attribute::ID], $orderExprsOf('badDescDirItems'), 'R1-HIGH #2: Unsupported DESC direction in custom order must fall back to id ASC.');
        $this->assertSame([Attribute::ID], $orderExprsOf('belongsToParentJoinItems'), 'R2-MEDIUM #2: Unjoinable belongsToParent relation join must fall back to id ASC.');
        $this->assertSame([Attribute::ID], $orderExprsOf('missingTargetJoinItems'), 'R2-MEDIUM #2: Dangling missing-target relation join must fall back to id ASC.');
        $this->assertSame([Attribute::ID], $orderExprsOf('onlyMiddleJoinItems'), 'R2-MEDIUM #2: onlyMiddle join aliasing middle table must fall back to id ASC.');
        $this->assertSame([Attribute::ID], $orderExprsOf('disabledFieldItems'), 'R1-HIGH #3: Real compound field metadata orderDisabled=true must fall back to id ASC.');
        $this->assertSame([Attribute::ID], $orderExprsOf('disabledTypeItems'), 'R1-HIGH #3: Field-type-level orderDisabled=true must fall back to id ASC.');
        $this->assertSame([Attribute::ID], $orderExprsOf('disabledFieldDefsTypeItems'), 'R2-LOW #3: fields.<type>.fieldDefs.orderDisabled=true must fall back to id ASC.');
        $this->assertArrayNotHasKey(Field::MODIFIED_AT . '>=', $capturedByLink['badOrderItems']['where'] ?? [], 'FOREIGN modifiedAt must not emit modifiedAt>=.');

        // Positive controls: real built-in custom orders (incl. 10-currency no-join chain) & storable modifiedAt>= preserved!
        $this->assertSame(['amount', Attribute::ID], $orderExprsOf('currencyOrderItems'), 'R1-HIGH #2: Built-in Currency MUL+leftJoin custom order must be preserved.');
        $this->assertSame(['duration', Attribute::ID], $orderExprsOf('durationOrderItems'), 'R1-HIGH #2: Built-in TIMESTAMPDIFF_SECOND custom order must be preserved.');
        $this->assertSame(['emailAddress', Attribute::ID], $orderExprsOf('emailOrderItems'), 'R1-HIGH #2: Built-in EmailAddress leftJoin custom order must be preserved.');
        $this->assertSame(['amountConverted', Attribute::ID], $orderExprsOf('inlineCurrItems'), 'R1-HIGH #2: Built-in Currency inline IF+CURRENCY_RATE custom order must be preserved.');
        $this->assertSame(['amountConverted10', Attribute::ID], $orderExprsOf('multiCurr10Items'), 'R2-MEDIUM #1: 10-currency no-join amountConverted IF chain must be preserved.');
        $this->assertSame('2026-12-20 10:00:00', $capturedByLink['currencyOrderItems']['where'][Field::MODIFIED_AT . '>='] ?? null);
    }

    public function testDefaultRestorerHandlesDirectCustomSubclassDiamondsAndDeadlockRetries(): void
    {
        $rootDefs = EntityDefs::fromRaw([
            'relations' => [
                'mids' => ['type' => Entity::HAS_MANY, 'entity' => 'MidNode', 'foreign' => 'root', 'cascadeRemoval' => true],
                'directChildren' => ['type' => Entity::HAS_MANY, 'entity' => 'SharedChild', 'foreign' => 'root', 'cascadeRemoval' => true],
                'subNodes' => ['type' => Entity::HAS_MANY, 'entity' => 'SubNode', 'foreign' => 'root', 'cascadeRemoval' => true],
            ],
        ], 'DiamondRoot');

        $midDefs = EntityDefs::fromRaw([
            'attributes' => [Attribute::ID => ['type' => Entity::ID], Attribute::DELETED => ['type' => Entity::BOOL], Field::MODIFIED_AT => ['type' => Entity::DATETIME]],
            'relations' => [
                'root' => ['type' => Entity::BELONGS_TO, 'entity' => 'DiamondRoot'],
                'children' => ['type' => Entity::HAS_MANY, 'entity' => 'SharedChild', 'foreign' => 'mid', 'cascadeRemoval' => true],
            ],
        ], 'MidNode');

        $childDefs = EntityDefs::fromRaw([
            'attributes' => [Attribute::ID => ['type' => Entity::ID], Attribute::DELETED => ['type' => Entity::BOOL], Field::MODIFIED_AT => ['type' => Entity::DATETIME]],
            'relations' => [
                'root' => ['type' => Entity::BELONGS_TO, 'entity' => 'DiamondRoot'],
                'mid' => ['type' => Entity::BELONGS_TO, 'entity' => 'MidNode'],
            ],
        ], 'SharedChild');

        $subDefs = EntityDefs::fromRaw([
            'attributes' => [Attribute::ID => ['type' => Entity::ID], Attribute::DELETED => ['type' => Entity::BOOL], Field::MODIFIED_AT => ['type' => Entity::DATETIME]],
            'relations' => [
                'root' => ['type' => Entity::BELONGS_TO, 'entity' => 'DiamondRoot'],
            ],
        ], 'SubNode');

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->willReturnCallback(
            static fn (string $t): EntityDefs => match ($t) {
                'DiamondRoot' => $rootDefs,
                'MidNode' => $midDefs,
                'SubNode' => $subDefs,
                default => $childDefs,
            }
        );
        $defs->method('tryGetEntity')->willReturnCallback(
            static fn (string $t): ?EntityDefs => match ($t) {
                'DiamondRoot' => $rootDefs,
                'MidNode' => $midDefs,
                'SharedChild' => $childDefs,
                'SubNode' => $subDefs,
                default => null,
            }
        );

        $makeEntity = static function (string $type, string $id): CoreEntity {
            $e = new CoreEntity($type, [
                'attributes' => [
                    Attribute::ID => ['type' => Entity::ID],
                    Attribute::DELETED => ['type' => Entity::BOOL],
                    Field::MODIFIED_AT => ['type' => Entity::DATETIME],
                ],
            ]);
            $e->set([Attribute::ID => $id, Attribute::DELETED => true, Field::MODIFIED_AT => '2026-12-20 10:00:00']);

            return $e;
        };

        $restoredLog = [];
        $subclassCalled = 0;
        $deadlockTriggered = false;

        $tx = $this->createMock(TransactionManager::class);
        $txLevel = 0;
        $tx->method('run')->willReturnCallback(static function (Closure $fn) use (&$txLevel): mixed {
            $txLevel++;
            try {
                while (true) {
                    try {
                        return $fn();
                    } catch (DeadlockException $e) {
                        if ($txLevel > 1) {
                            throw $e;
                        }
                        // Outermost transaction retries on DeadlockException!
                    }
                }
            } finally {
                $txLevel--;
            }
        });

        $em = $this->createMock(EntityManager::class);
        $em->method('getTransactionManager')->willReturn($tx);
        $em->method('getDefs')->willReturn($defs);
        $em->method('getRDBRepository')->willReturnCallback(
            function (string $type) use (&$restoredLog, &$deadlockTriggered): RDBRepository {
                $repo = $this->createMock(RDBRepository::class);
                $repo->method('restoreDeleted')->willReturnCallback(
                    static function (string $id) use ($type, &$restoredLog, &$deadlockTriggered): void {
                        if ($type === 'SharedChild' && !$deadlockTriggered) {
                            $deadlockTriggered = true;
                            // Simulate DB rollback + deadlock on first attempt!
                            $restoredLog = [];
                            throw new DeadlockException('Simulated InnoDB deadlock');
                        }
                        $restoredLog[] = "$type:$id";
                    }
                );

                return $repo;
            }
        );
        $em->method('getRelation')->willReturnCallback(
            function (Entity $parent, string $link) use ($makeEntity): RDBRelation {
                $items = match ([$parent->getEntityType(), $link]) {
                    ['DiamondRoot', 'mids'] => [$makeEntity('MidNode', 'm-1')],
                    ['DiamondRoot', 'directChildren'] => [$makeEntity('SharedChild', 'c-1')],
                    ['DiamondRoot', 'subNodes'] => [$makeEntity('SubNode', 's-1')],
                    ['MidNode', 'children'] => [$makeEntity('SharedChild', 'c-1')],
                    default => [],
                };
                $relSb = $this->createMock(RDBRelationSelectBuilder::class);
                $relSb->method('sth')->willReturnSelf();
                $relSb->method('where')->willReturnSelf();
                $relSb->method('find')->willReturn(new EntityCollection($items));
                $rel = $this->createMock(RDBRelation::class);
                $rel->method('clone')->willReturn($relSb);

                return $rel;
            }
        );

        $metadata = $this->createMock(Metadata::class);
        $restorerFactory = $this->createMock(RestorerFactory::class);

        $rootRestorer = new DefaultRestorer($em, $metadata, $restorerFactory);
        $sharedChildDefaultRestorer = new DefaultRestorer($em, $metadata, $restorerFactory);
        $midDefaultRestorer = new DefaultRestorer($em, $metadata, $restorerFactory);

        // Custom Restorer delegating to DefaultRestorer (like Pipeline/User/Team/Role DeletedRestorer).
        $midCustomRestorer = new class ($midDefaultRestorer) implements Restorer {
            public function __construct(private DefaultRestorer $defaultRestorer) {}

            public function restore(Entity $entity): void
            {
                $this->defaultRestorer->restore($entity);
            }
        };

        // Subclass of DefaultRestorer overriding restore() -> MUST NOT be bypassed!
        $subRestorer = new class ($em, $metadata, $restorerFactory, $subclassCalled) extends DefaultRestorer {
            public function __construct(
                EntityManager $em,
                Metadata $metadata,
                RestorerFactory $factory,
                private int &$called,
            ) {
                parent::__construct($em, $metadata, $factory);
            }

            public function restore(Entity $entity): void
            {
                $this->called++;
                parent::restore($entity);
            }
        };

        $restorerFactory->method('create')->willReturnCallback(
            static fn (string $type): Restorer => match ($type) {
                'MidNode' => $midCustomRestorer,
                'SharedChild' => $sharedChildDefaultRestorer,
                'SubNode' => $subRestorer,
                default => $rootRestorer,
            }
        );

        $rootRestorer->restore($makeEntity('DiamondRoot', 'root-1'));

        $this->assertTrue($deadlockTriggered, 'Deadlock retry path must have executed.');
        $this->assertSame(
            ['DiamondRoot:root-1', 'MidNode:m-1', 'SharedChild:c-1', 'SubNode:s-1'],
            $restoredLog,
            'R1-MEDIUM #6: Custom-Restorer-delegating diamond must restore SharedChild:c-1 once AND deadlock retry must reset visited.'
        );
        $this->assertSame(
            1,
            $subclassCalled,
            'R1-MEDIUM #6: Subclass of DefaultRestorer overriding restore() must not be bypassed.'
        );

        // QA LOW-2: Mutual cycle (CycleA -> CycleB -> CycleA) via custom Restorer intermediary must
        // terminate cleanly via inProgress guard, AND nested exception must roll back visited snapshot!
        $cycleADefs = EntityDefs::fromRaw([
            'attributes' => [Attribute::ID => ['type' => Entity::ID], Attribute::DELETED => ['type' => Entity::BOOL], Field::MODIFIED_AT => ['type' => Entity::DATETIME]],
            'relations' => [
                'bs' => ['type' => Entity::HAS_MANY, 'entity' => 'CycleB', 'foreign' => 'a', 'cascadeRemoval' => true],
                'a' => ['type' => Entity::BELONGS_TO, 'entity' => 'CycleB'],
            ],
        ], 'CycleA');
        $cycleBDefs = EntityDefs::fromRaw([
            'attributes' => [Attribute::ID => ['type' => Entity::ID], Attribute::DELETED => ['type' => Entity::BOOL], Field::MODIFIED_AT => ['type' => Entity::DATETIME]],
            'relations' => [
                'a' => ['type' => Entity::BELONGS_TO, 'entity' => 'CycleA'],
                'as' => ['type' => Entity::HAS_MANY, 'entity' => 'CycleA', 'foreign' => 'a', 'cascadeRemoval' => true],
            ],
        ], 'CycleB');

        $cycleDefs = $this->createMock(Defs::class);
        $cycleDefs->method('getEntity')->willReturnCallback(
            static fn (string $t): EntityDefs => $t === 'CycleA' ? $cycleADefs : $cycleBDefs
        );
        $cycleDefs->method('tryGetEntity')->willReturnCallback(
            static fn (string $t): ?EntityDefs => match ($t) {
                'CycleA' => $cycleADefs,
                'CycleB' => $cycleBDefs,
                default => null,
            }
        );

        $cycleLog = [];
        $failBOnce = true;
        $cycleTx = $this->createMock(TransactionManager::class);
        $cycleTx->method('run')->willReturnCallback(static fn (Closure $fn) => $fn());

        $cycleEm = $this->createMock(EntityManager::class);
        $cycleEm->method('getTransactionManager')->willReturn($cycleTx);
        $cycleEm->method('getDefs')->willReturn($cycleDefs);
        $cycleEm->method('getRDBRepository')->willReturnCallback(
            function (string $t) use (&$cycleLog, &$failBOnce): RDBRepository {
                $r = $this->createMock(RDBRepository::class);
                $r->method('restoreDeleted')->willReturnCallback(
                    static function (string $id) use ($t, &$cycleLog, &$failBOnce): void {
                        $cycleLog[] = "$t:$id";
                        if ($t === 'CycleB' && $failBOnce) {
                            $failBOnce = false;
                            throw new RuntimeException('Simulated nested savepoint rollback');
                        }
                    }
                );

                return $r;
            }
        );
        $cycleEm->method('getRelation')->willReturnCallback(
            function (Entity $p, string $link) use ($makeEntity): RDBRelation {
                $items = match ([$p->getEntityType(), $link]) {
                    ['CycleA', 'bs'] => [$makeEntity('CycleB', 'b-1')],
                    ['CycleB', 'as'] => [$makeEntity('CycleA', 'a-1')], // mutual back-edge!
                    default => [],
                };
                $sb = $this->createMock(RDBRelationSelectBuilder::class);
                $sb->method('sth')->willReturnSelf();
                $sb->method('where')->willReturnSelf();
                $sb->method('find')->willReturn(new EntityCollection($items));
                $rel = $this->createMock(RDBRelation::class);
                $rel->method('clone')->willReturn($sb);

                return $rel;
            }
        );

        $cycleRf = $this->createMock(RestorerFactory::class);
        $cycleRestorerA = new DefaultRestorer($cycleEm, $metadata, $cycleRf);
        $cycleRestorerBInner = new DefaultRestorer($cycleEm, $metadata, $cycleRf);
        $cycleRestorerB = new class ($cycleRestorerBInner) implements Restorer {
            public function __construct(private DefaultRestorer $inner) {}

            public function restore(Entity $entity): void
            {
                try {
                    $this->inner->restore($entity);
                } catch (RuntimeException) {
                    // Caller swallows nested failure and retries CycleB inside same outer restore!
                    $this->inner->restore($entity);
                }
            }
        };
        $cycleRf->method('create')->willReturnCallback(
            static fn (string $t): Restorer => $t === 'CycleB' ? $cycleRestorerB : $cycleRestorerA
        );

        $cycleRestorerA->restore($makeEntity('CycleA', 'a-1'));
        $this->assertSame(
            ['CycleA:a-1', 'CycleB:b-1', 'CycleB:b-1'],
            $cycleLog,
            'QA LOW-2: Nested exception must restore visited snapshot (allowing CycleB retry) AND inProgress guard must break mutual CycleB->CycleA recursion.'
        );
    }

    private function assertThrowsForbidden(Closure $fn, string $message): void
    {
        $caught = false;

        try {
            $fn();
        } catch (Forbidden) {
            $caught = true;
        }

        $this->assertTrue($caught, $message);
    }
}
