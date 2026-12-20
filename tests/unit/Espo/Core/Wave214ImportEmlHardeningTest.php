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

use Espo\Classes\Acl\ImportEml\AccessChecker as ImportEmlAccessChecker;
use Espo\Core\Acl;
use Espo\Core\Acl\ScopeData;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Api\Request;
use Espo\Core\Exceptions\Conflict;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Field\Link;
use Espo\Core\FieldProcessing\Relation\LinkMultipleSaver;
use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Job\JobSchedulerFactory;
use Espo\Core\Mail\Importer;
use Espo\Core\Mail\Importer\AutoReplyDetector;
use Espo\Core\Mail\Importer\Data as ImporterData;
use Espo\Core\Mail\Importer\DefaultImporter;
use Espo\Core\Mail\Importer\DefaultParentFinder;
use Espo\Core\Mail\Importer\DuplicateFinder;
use Espo\Core\Mail\Importer\EmailSaver;
use Espo\Core\Mail\Importer\ParentFinder;
use Espo\Core\Mail\Message;
use Espo\Core\Mail\MessageWrapper;
use Espo\Core\Mail\Parser;
use Espo\Core\Mail\ParserFactory;
use Espo\Core\Mail\Parsers\MailMimeParser;
use Espo\Core\Name\Field;
use Espo\Core\Notification\AssignmentNotificator;
use Espo\Core\Notification\AssignmentNotificatorFactory;
use Espo\Core\ORM\EntityManager;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Metadata;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Entities\EmailAddress;
use Espo\Entities\Team;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Contact;
use Espo\Modules\Crm\Entities\Lead;
use Espo\ORM\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\Entity;
use Espo\ORM\EntityCollection;
use Espo\ORM\Locker\Locker;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
use Espo\ORM\Value\ValueAccessor;
use Espo\ORM\Value\ValueAccessorFactory;
use Espo\Repositories\Email as EmailRepository;
use Espo\Repositories\EmailAddress as EmailAddressRepository;
use Espo\Tools\Email\Api\PostImportEml;
use Espo\Tools\Email\GroupFolderApplier;
use Espo\Tools\Email\ImportEmlService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Wave #214 (`BUG-46`): ImportEml security & silent duplicate data loss hardening.
 */
class Wave214ImportEmlHardeningTest extends TestCase
{
    public function testImportEmlAccessCheckerRequiresEmailCreateAndDeniesPortal(): void
    {
        $regularUser = $this->createMock(User::class);
        $regularUser->method('isPortal')->willReturn(false);

        $portalUser = $this->createMock(User::class);
        $portalUser->method('isPortal')->willReturn(true);

        $aclManagerNoEmailCreate = $this->createMock(AclManager::class);
        $aclManagerNoEmailCreate->method('checkScope')->willReturnCallback(
            static fn (User $u, string $scope, ?string $action = null): bool => $scope === 'Import'
        );

        $aclManagerNoImport = $this->createMock(AclManager::class);
        $aclManagerNoImport->method('checkScope')->willReturnCallback(
            static fn (User $u, string $scope, ?string $action = null): bool => $scope === Email::ENTITY_TYPE
        );

        $aclManagerCanEmailCreate = $this->createMock(AclManager::class);
        $aclManagerCanEmailCreate->method('checkScope')->willReturn(true);

        $trueScope = ScopeData::fromRaw(true);

        $checkerDeny = new ImportEmlAccessChecker($aclManagerNoEmailCreate);
        $this->assertFalse(
            $checkerDeny->checkCreate($regularUser, $trueScope),
            'BUG-46: ImportEml AccessChecker must deny checkCreate when user lacks Email create permission.'
        );
        $this->assertFalse(
            $checkerDeny->check($regularUser, $trueScope),
            'BUG-46: ImportEml AccessChecker must deny check when user lacks Email create permission.'
        );

        $checkerNoImport = new ImportEmlAccessChecker($aclManagerNoImport);
        $this->assertFalse(
            $checkerNoImport->checkCreate($regularUser, $trueScope),
            'R1 Blocker #3: ImportEml AccessChecker must deny checkCreate when Import scope is false even if Email:create=yes.'
        );

        $checkerAllow = new ImportEmlAccessChecker($aclManagerCanEmailCreate);
        $this->assertTrue($checkerAllow->checkCreate($regularUser, $trueScope));
        $this->assertFalse(
            $checkerAllow->checkCreate($portalUser, $trueScope),
            'BUG-46: ImportEml AccessChecker must deny Portal users.'
        );
    }

    public function testPostImportEmlRejectsUploadingLinkedAttachmentsAndPortalUsers(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');
        $user->method('isPortal')->willReturn(false);

        $acl = $this->createMock(Acl::class);
        $acl->method('checkScope')->willReturn(true);
        $acl->method('checkEntityRead')->willReturn(true);

        $uploadingAtt = $this->createMock(Attachment::class);
        $uploadingAtt->method('getId')->willReturn('att-up');
        $uploadingAtt->method('getCreatedBy')->willReturn(Link::create('u-1'));
        $uploadingAtt->method('getRelatedType')->willReturn('ImportEml');
        $uploadingAtt->method('getRole')->willReturn(Attachment::ROLE_ATTACHMENT);
        $uploadingAtt->method('isBeingUploaded')->willReturn(true);
        $uploadingAtt->method('getParentType')->willReturn(null);
        $uploadingAtt->method('getParentId')->willReturn(null);
        $uploadingAtt->method('getRelatedId')->willReturn(null);

        $linkedAtt = $this->createMock(Attachment::class);
        $linkedAtt->method('getId')->willReturn('att-linked');
        $linkedAtt->method('getCreatedBy')->willReturn(Link::create('u-1'));
        $linkedAtt->method('getRelatedType')->willReturn('ImportEml');
        $linkedAtt->method('getRole')->willReturn(Attachment::ROLE_ATTACHMENT);
        $linkedAtt->method('isBeingUploaded')->willReturn(false);
        $linkedAtt->method('getParentType')->willReturn(null);
        $linkedAtt->method('getParentId')->willReturn('note-1');
        $linkedAtt->method('getRelatedId')->willReturn(null);

        $attRepo = $this->createMock(RDBRepository::class);
        $attRepo->method('getById')->willReturnMap([
            ['att-up', $uploadingAtt],
            ['att-linked', $linkedAtt],
        ]);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Attachment::class)->willReturn($attRepo);

        $service = $this->createMock(ImportEmlService::class);
        $service->expects($this->never())->method('import');

        $action = new PostImportEml($acl, $user, $service, $em);

        $reqUp = $this->createMock(Request::class);
        $reqUp->method('getParsedBody')->willReturn((object) ['fileId' => 'att-up']);

        $deniedUp = false;
        try {
            $action->process($reqUp);
        } catch (Forbidden) {
            $deniedUp = true;
        }
        $this->assertTrue($deniedUp, 'BUG-46: PostImportEml must reject Attachment with isBeingUploaded=true.');

        $reqLinked = $this->createMock(Request::class);
        $reqLinked->method('getParsedBody')->willReturn((object) ['fileId' => 'att-linked']);

        $deniedLinked = false;
        try {
            $action->process($reqLinked);
        } catch (Forbidden) {
            $deniedLinked = true;
        }
        $this->assertTrue($deniedLinked, 'BUG-46: PostImportEml must reject Attachment already linked to another record.');

        $portalUser = $this->createMock(User::class);
        $portalUser->method('getId')->willReturn('u-portal');
        $portalUser->method('isPortal')->willReturn(true);
        $portalAction = new PostImportEml($acl, $portalUser, $service, $em);

        $deniedPortal = false;
        try {
            $portalAction->process($reqUp);
        } catch (Forbidden) {
            $deniedPortal = true;
        }
        $this->assertTrue($deniedPortal, 'BUG-46: PostImportEml must reject Portal users.');
    }

    public function testImportEmlServiceHidesUnreadableDuplicateIdAndRejectsAtomicRaceWithoutTakeover(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-attacker');
        $user->method('isActive')->willReturn(true);

        $secretEmail = $this->createMock(Email::class);
        $secretEmail->method('getId')->willReturn('email-secret-999');

        $readableEmail = $this->createMock(Email::class);
        $readableEmail->method('getId')->willReturn('email-own-111');

        $newEmail = $this->createMock(Email::class);

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($newEmail);

        $em = $this->createMock(EntityManager::class);
        $em->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [User::ENTITY_TYPE, 'u-attacker'] => $user,
                [Email::ENTITY_TYPE, 'email-secret-999'] => $secretEmail,
                [Email::ENTITY_TYPE, 'email-own-111'] => $readableEmail,
                default => null,
            }
        );
        $em->expects($this->never())->method('removeEntity');

        $userAcl = $this->createMock(Acl::class);
        $userAcl->method('checkScope')->willReturn(true);
        $userAcl->method('checkEntityRead')->willReturnCallback(
            static fn (Entity $e): bool => $e instanceof Attachment || $e->getId() === 'email-own-111'
        );
        $userAcl->method('checkEntityDelete')->willReturnCallback(
            static fn (Entity $e): bool => $e instanceof Attachment
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('createUserAcl')->with($user)->willReturn($userAcl);

        $fs = $this->createMock(FileStorageManager::class);
        $fs->method('getContents')->willReturn("Message-ID: <secret@example.com>\r\nSubject: Test\r\n\r\nBody");

        $parser = $this->createMock(MailMimeParser::class);
        $parser->method('getMessageId')->willReturn('<secret@example.com>');

        $dupFinder = $this->createMock(DuplicateFinder::class);
        $dupFinder->method('find')->willReturnOnConsecutiveCalls($secretEmail, $readableEmail);

        $importer = $this->createMock(Importer::class);
        $importer->expects($this->never())->method('import');

        $service = new ImportEmlService($importer, $dupFinder, $em, $fs, $parser);
        if (method_exists($service, 'setAclManager')) {
            $service->setAclManager($aclManager);
        }

        $att = $this->createMock(Attachment::class);
        $att->method('getRole')->willReturn(Attachment::ROLE_ATTACHMENT);
        $att->method('getRelatedType')->willReturn('ImportEml');

        // 1. Unreadable duplicate MUST throw Conflict WITHOUT leaking duplicate ID or #Email/view/<id>!
        $caughtSecret = null;
        try {
            $service->import($att, 'u-attacker');
        } catch (Conflict $e) {
            $caughtSecret = $e;
        }
        $this->assertNotNull($caughtSecret, 'Unreadable duplicate must throw Conflict.');
        $secretBody = (string) ($caughtSecret->getBody() ?? '');
        $this->assertStringNotContainsString(
            'email-secret-999',
            $secretBody,
            'BUG-46: Unreadable duplicate Conflict body must NOT disclose secret Email ID or link.'
        );

        // 2. Readable duplicate MUST still include alreadyImported ID & link (BC preserved).
        $caughtOwn = null;
        try {
            $service->import($att, 'u-attacker');
        } catch (Conflict $e) {
            $caughtOwn = $e;
        }
        $this->assertNotNull($caughtOwn);
        $this->assertStringContainsString('email-own-111', (string) ($caughtOwn->getBody() ?? ''));

        // 3. R1 Blocker #1: Missing/deleted $userId MUST fail closed with Forbidden (never downgrade to system mode!).
        $caughtMissingUser = false;
        try {
            $service->import($att, 'deleted-user-404');
        } catch (Forbidden) {
            $caughtMissingUser = true;
        }
        $this->assertTrue(
            $caughtMissingUser,
            'R1 Blocker #1: Missing/deleted userId in ImportEmlService::import() must fail closed with Forbidden.'
        );
    }

    public function testDefaultParentFinderEnforcesAllowedEntityTypesAndUserReadAcl(): void
    {
        $emailEntityDefs = EntityDefs::fromRaw([
            'fields' => [
                Field::PARENT => [
                    'type' => 'linkParent',
                    'entityList' => [Account::ENTITY_TYPE, Contact::ENTITY_TYPE, Lead::ENTITY_TYPE],
                ],
            ],
        ], Email::ENTITY_TYPE);

        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with(Email::ENTITY_TYPE)->willReturn($emailEntityDefs);

        $etProp = new ReflectionProperty(\Espo\ORM\BaseEntity::class, 'entityType');

        $superAdmin = $this->createMock(User::class);
        $superAdmin->method('getId')->willReturn('admin-1');
        $etProp->setValue($superAdmin, User::ENTITY_TYPE);

        $secretAcc = $this->createMock(Account::class);
        $secretAcc->method('getId')->willReturn('acc-secret');
        $etProp->setValue($secretAcc, Account::ENTITY_TYPE);

        $ownAcc = $this->createMock(Account::class);
        $ownAcc->method('getId')->willReturn('acc-own');
        $etProp->setValue($ownAcc, Account::ENTITY_TYPE);

        $secretContact = $this->createMock(Contact::class);
        $secretContact->method('getId')->willReturn('c-secret');
        $etProp->setValue($secretContact, Contact::ENTITY_TYPE);
        $secretContact->method('getAccount')->willReturn($ownAcc);

        $ownContact = $this->createMock(Contact::class);
        $ownContact->method('getId')->willReturn('c-own');
        $etProp->setValue($ownContact, Contact::ENTITY_TYPE);
        $ownContact->method('getAccount')->willReturn(null);

        $contactSb = $this->createMock(RDBSelectBuilder::class);
        $contactSb->method('where')->willReturnSelf();
        $contactSb->method('order')->willReturnSelf();
        $contactSb->method('limit')->willReturnSelf();
        $contactSb->method('sth')->willReturnSelf();
        $contactSb->method('findOne')->willReturn($secretContact);
        $contactSb->method('find')->willReturn(new EntityCollection([$secretContact, $ownContact], Contact::ENTITY_TYPE));

        $contactRepo = $this->createMock(RDBRepository::class);
        $contactRepo->method('where')->willReturn($contactSb);

        $emptySb = $this->createMock(RDBSelectBuilder::class);
        $emptySb->method('where')->willReturnSelf();
        $emptySb->method('order')->willReturnSelf();
        $emptySb->method('limit')->willReturnSelf();
        $emptySb->method('sth')->willReturnSelf();
        $emptySb->method('findOne')->willReturn(null);
        $emptySb->method('find')->willReturn(new EntityCollection([]));
        $emptyRepo = $this->createMock(RDBRepository::class);
        $emptyRepo->method('where')->willReturn($emptySb);

        $emailAddrRepo = $this->createMock(EmailAddressRepository::class);
        $emailAddrRepo->method('getEntityByAddress')->willReturn(null);
        $emailAddrRepo->method('getByAddress')->willReturn(null);

        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $em->method('hasRepository')->willReturn(true);
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [User::ENTITY_TYPE, 'admin-1'] => $superAdmin,
                [Account::ENTITY_TYPE, 'acc-secret'] => $secretAcc,
                [Account::ENTITY_TYPE, 'acc-own'] => $ownAcc,
                default => null,
            }
        );
        $em->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $cls): RDBRepository => $cls === Contact::class ? $contactRepo : $emptyRepo
        );
        $em->method('getRepository')->with(EmailAddress::ENTITY_TYPE)->willReturn($emailAddrRepo);

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturn(false);

        $metadata = $this->createMock(Metadata::class);
        $metadata->method('get')->willReturn(null);

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-1');

        $userAcl = $this->createMock(Acl::class);
        $userAcl->method('checkScope')->willReturn(true);
        $userAcl->method('checkField')->willReturn(true);
        $userAcl->method('checkEntityRead')->willReturnCallback(
            static fn (Entity $e): bool => in_array($e->getId(), ['acc-own', 'c-own'], true)
        );

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('createUserAcl')->with($user)->willReturn($userAcl);

        $finder = new DefaultParentFinder($em, $config, $metadata);
        if (method_exists($finder, 'setAclManager')) {
            $finder->setAclManager($aclManager);
        }

        // 1. Forged References to non-allowed entity type (User) MUST be rejected even in base find()!
        $emailEmpty = $this->createMock(Email::class);
        $emailEmpty->method('getReplied')->willReturn(null);
        $emailEmpty->method('getFromAddress')->willReturn(null);
        $emailEmpty->method('getReplyToAddressList')->willReturn([]);
        $emailEmpty->method('getToAddressList')->willReturn([]);

        $msgUserRef = $this->createMock(Message::class);
        $msgUserRef->method('getHeader')->with('References')->willReturn('<User/admin-1/1667915635/1@espo>');

        $this->assertNull(
            $finder->find($emailEmpty, $msgUserRef),
            'BUG-46: DefaultParentFinder::getByReferencesItem() must enforce isEntityTypeAllowed() and reject User.'
        );

        // 2. Forged References to unreadable Account MUST return null for user, while readable Account succeeds.
        $this->assertTrue(
            method_exists($finder, 'findForUser'),
            'BUG-46: DefaultParentFinder must expose findForUser() for ACL-filtered EML parent resolution.'
        );

        $msgSecretAcc = $this->createMock(Message::class);
        $msgSecretAcc->method('getHeader')->with('References')->willReturn('<Account/acc-secret/1667915635/1@espo>');
        $this->assertNull(
            $finder->findForUser($emailEmpty, $msgSecretAcc, $user),
            'BUG-46: findForUser() must NOT link forged References to an unreadable Account.'
        );

        $msgOwnAcc = $this->createMock(Message::class);
        $msgOwnAcc->method('getHeader')->with('References')->willReturn('<Account/acc-own/1667915635/1@espo>');
        $this->assertSame($ownAcc, $finder->findForUser($emailEmpty, $msgOwnAcc, $user));

        // 3. Address lookup with unreadable first Contact + readable second Contact MUST skip unreadable Contact
        //    (without peeking at its Account!) and resolve to the readable Contact!
        $emailFrom = $this->createMock(Email::class);
        $emailFrom->method('getReplied')->willReturn(null);
        $emailFrom->method('getFromAddress')->willReturn('shared@example.com');
        $emailFrom->method('getReplyToAddressList')->willReturn([]);
        $emailFrom->method('getToAddressList')->willReturn([]);

        $msgNoRef = $this->createMock(Message::class);
        $msgNoRef->method('getHeader')->willReturn(null);

        $resolved = $finder->findForUser($emailFrom, $msgNoRef, $user);
        $this->assertSame(
            $ownContact,
            $resolved,
            'BUG-46: findForUser() address lookup must skip unreadable Contact (not peek at its Account) and resolve readable Contact.'
        );

        // 4. R1 Secondary: Readable Contact linked to UNREADABLE Account must fall back to readable Contact (never leak Account).
        $contactWithSecretAcc = $this->createMock(Contact::class);
        $contactWithSecretAcc->method('getId')->willReturn('c-own');
        $etProp->setValue($contactWithSecretAcc, Contact::ENTITY_TYPE);
        $contactWithSecretAcc->method('getAccount')->willReturn($secretAcc);

        $contactSb2 = $this->createMock(RDBSelectBuilder::class);
        $contactSb2->method('where')->willReturnSelf();
        $contactSb2->method('order')->willReturnSelf();
        $contactSb2->method('limit')->willReturnSelf();
        $contactSb2->method('sth')->willReturnSelf();
        $contactSb2->method('find')->willReturn(new EntityCollection([$contactWithSecretAcc], Contact::ENTITY_TYPE));
        $contactRepo2 = $this->createMock(RDBRepository::class);
        $contactRepo2->method('where')->willReturn($contactSb2);

        $em2 = $this->createMock(EntityManager::class);
        $em2->method('getDefs')->willReturn($defs);
        $em2->method('hasRepository')->willReturn(true);
        $em2->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => $type === Account::ENTITY_TYPE && $id === 'acc-secret' ? $secretAcc : null
        );
        $em2->method('getRDBRepositoryByClass')->willReturnCallback(
            static fn (string $cls): RDBRepository => $cls === Contact::class ? $contactRepo2 : $emptyRepo
        );
        $em2->method('getRepository')->with(EmailAddress::ENTITY_TYPE)->willReturn($emailAddrRepo);

        $finder2 = new DefaultParentFinder($em2, $config, $metadata);
        $finder2->setAclManager($aclManager);
        $this->assertSame(
            $contactWithSecretAcc,
            $finder2->findForUser($emailFrom, $msgNoRef, $user),
            'R1 Secondary: Readable Contact with unreadable Account must fall back to Contact and not attach unreadable Account.'
        );
    }

    public function testDefaultImporterRejectsAtomicDuplicateAndBlocksUnreadableInReplyToAndParent(): void
    {
        $this->assertTrue(
            method_exists(ImporterData::class, 'withRejectDuplicates') &&
            method_exists(ImporterData::class, 'withUser'),
            'BUG-46: Importer\\Data must expose immutable withRejectDuplicates() and withUser() options.'
        );

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-attacker');
        $user->method('isActive')->willReturn(true);

        $secretReplied = $this->createMock(Email::class);
        $secretReplied->method('getId')->willReturn('email-replied-secret');
        $secretReplied->method('getTeams')->willReturn(\Espo\Core\Field\LinkMultiple::create()->withAddedIdList(['team-secret']));

        $secretParent = $this->createMock(Account::class);
        $secretParent->method('getId')->willReturn('acc-secret');
        (new ReflectionProperty(\Espo\ORM\BaseEntity::class, 'entityType'))->setValue($secretParent, Account::ENTITY_TYPE);

        $dupInLock = $this->createMock(Email::class);
        $dupInLock->method('getId')->willReturn('email-race-dup');
        $dupInLock->method('getStatus')->willReturn(Email::STATUS_BEING_IMPORTED);

        $emailDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'status' => ['type' => Entity::VARCHAR],
                'isHtml' => ['type' => Entity::BOOL],
                'isBeingImported' => ['type' => Entity::BOOL],
                'isImported' => ['type' => Entity::BOOL],
                'isAutoReply' => ['type' => Entity::BOOL],
                'messageId' => ['type' => Entity::VARCHAR],
                'messageIdInternal' => ['type' => Entity::VARCHAR],
                'dateSent' => ['type' => Entity::DATETIME],
                'body' => ['type' => Entity::TEXT],
                'bodyPlain' => ['type' => Entity::TEXT],
                'from' => ['type' => Entity::VARCHAR],
                'fromString' => ['type' => Entity::VARCHAR],
                'replyToString' => ['type' => Entity::VARCHAR],
                'to' => ['type' => Entity::VARCHAR],
                'cc' => ['type' => Entity::VARCHAR],
                'replyTo' => ['type' => Entity::VARCHAR],
                'addressNameMap' => ['type' => Entity::JSON_OBJECT],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::FOREIGN_TYPE],
                'parentName' => ['type' => Entity::VARCHAR],
                'repliedId' => ['type' => Entity::FOREIGN_ID],
                'repliedName' => ['type' => Entity::VARCHAR],
                'groupFolderId' => ['type' => Entity::FOREIGN_ID],
                'teamsIds' => ['type' => Entity::JSON_ARRAY],
                'teamsNames' => ['type' => Entity::JSON_OBJECT],
                'usersIds' => ['type' => Entity::JSON_ARRAY],
                'usersNames' => ['type' => Entity::JSON_OBJECT],
                'usersColumns' => ['type' => Entity::JSON_OBJECT],
                'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                'assignedUsersIds' => ['type' => Entity::JSON_ARRAY],
            ],
            'relations' => [
                'parent' => ['type' => Entity::BELONGS_TO_PARENT],
                'replied' => ['type' => Entity::BELONGS_TO, 'entity' => Email::ENTITY_TYPE],
                'groupFolder' => ['type' => Entity::BELONGS_TO, 'entity' => 'GroupEmailFolder'],
                'teams' => ['type' => Entity::MANY_MANY, 'entity' => Team::ENTITY_TYPE],
                'users' => ['type' => Entity::MANY_MANY, 'entity' => User::ENTITY_TYPE],
                'assignedUsers' => ['type' => Entity::MANY_MANY, 'entity' => User::ENTITY_TYPE],
            ],
        ];

        $emailEntityDefs = EntityDefs::fromRaw([
            'fields' => [
                Field::PARENT => [
                    'type' => 'linkParent',
                    'entityList' => [Account::ENTITY_TYPE, Contact::ENTITY_TYPE, Lead::ENTITY_TYPE],
                ],
            ],
        ], Email::ENTITY_TYPE);
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with(Email::ENTITY_TYPE)->willReturn($emailEntityDefs);

        $repliedSb = $this->createMock(RDBSelectBuilder::class);
        $repliedSb->method('where')->willReturnSelf();
        $repliedSb->method('order')->willReturnSelf();
        $repliedSb->method('sth')->willReturnSelf();
        $repliedSb->method('findOne')->willReturn($secretReplied);
        $repliedSb->method('find')->willReturn(new EntityCollection([$secretReplied], Email::ENTITY_TYPE));

        $lockerRolledBack = false;
        $locker = $this->createMock(Locker::class);
        $locker->method('lockExclusive')->with(Email::ENTITY_TYPE);
        $locker->method('rollback')->willReturnCallback(static function () use (&$lockerRolledBack): void {
            $lockerRolledBack = true;
        });

        $em = $this->createMock(EntityManager::class);
        $email = null;
        $valueAccessor = $this->createMock(ValueAccessor::class);
        $valueAccessor->method('get')->willReturnCallback(
            static function (string $field) use (&$email): ?object {
                if ($field === 'sentBy' && $email instanceof Email && $email->get('sentById')) {
                    return Link::create((string) $email->get('sentById'));
                }

                return null;
            }
        );
        $valueAccessor->method('set')->willReturnCallback(
            static function (string $field, ?object $value) use (&$email): void {
                if ($field === 'sentBy' && $email instanceof Email) {
                    $email->set('sentById', $value instanceof Link ? $value->getId() : null);
                }
            }
        );
        $vaf = $this->createMock(ValueAccessorFactory::class);
        $vaf->method('create')->willReturn($valueAccessor);

        $email = new Email(Email::ENTITY_TYPE, $emailDefs, $em, $vaf);

        $emailRepo = $this->createMock(EmailRepository::class);
        $emailRepo->method('getNew')->willReturn($email);
        $emailRepo->method('where')->willReturn($repliedSb);

        $em->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);
        $em->method('getLocker')->willReturn($locker);
        $em->method('getDefs')->willReturn($defs);

        $parser = $this->createMock(Parser::class);
        $parser->method('hasHeader')->willReturnCallback(
            static fn (Message $m, string $h): bool => in_array(strtolower($h), ['subject', 'message-id', 'in-reply-to'], true)
        );
        $parser->method('getHeader')->willReturnCallback(
            static fn (Message $m, string $h): ?string => match (strtolower($h)) {
                'subject' => 'Forged EML',
                'in-reply-to' => '<secret-replied@example.com>',
                default => null,
            }
        );
        $parser->method('getMessageId')->willReturn('<race-dup@example.com>');
        $parser->method('getAddressList')->willReturn([]);
        $parser->method('getAddressNameMap')->willReturn((object) []);
        $parser->method('getInlineAttachmentList')->willReturn([]);

        $parserFactory = $this->createMock(ParserFactory::class);
        $parserFactory->method('create')->willReturn($parser);

        $dupFinder = $this->createMock(DuplicateFinder::class);
        // Pre-lock finds null (simulating TOCTOU race); inside lockExclusive finds STATUS_BEING_IMPORTED duplicate!
        $dupFinder->method('find')->willReturnOnConsecutiveCalls(null, $dupInLock);

        $parentFinder = $this->createMock(ParentFinder::class);
        $parentFinder->method('find')->willReturn($secretParent);

        $notificatorFactory = $this->createMock(AssignmentNotificatorFactory::class);
        $notificatorFactory->method('createByClass')->willReturn($this->createMock(AssignmentNotificator::class));

        $userAcl = $this->createMock(Acl::class);
        $userAcl->method('checkEntityRead')->willReturn(false);
        $userAcl->method('checkField')->willReturn(true);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('createUserAcl')->with($user)->willReturn($userAcl);

        $importer = new DefaultImporter(
            entityManager: $em,
            config: $this->createMock(Config::class),
            notificatorFactory: $notificatorFactory,
            parserFactory: $parserFactory,
            linkMultipleSaver: $this->createMock(LinkMultipleSaver::class),
            duplicateFinder: $dupFinder,
            jobSchedulerFactory: $this->createMock(JobSchedulerFactory::class),
            parentFinder: $parentFinder,
            autoReplyDetector: $this->createMock(AutoReplyDetector::class),
            emailSaver: $this->createMock(EmailSaver::class),
            groupFolderApplier: $this->createMock(GroupFolderApplier::class),
        );
        if (method_exists($importer, 'setAclManager')) {
            $importer->setAclManager($aclManager);
        }

        $data = ImporterData::create()
            ->withUser($user)
            ->withUserIdList(['u-attacker'])
            ->withRejectDuplicates(true);

        $threwDup = false;
        try {
            $importer->import($this->createMock(Message::class), $data);
        } catch (\Espo\Core\Mail\Importer\Exceptions\DuplicateException $e) {
            $threwDup = true;
            $this->assertSame('email-race-dup', $e->getDuplicate()->getId());
        }

        $this->assertTrue($threwDup, 'BUG-46: DefaultImporter must atomically reject duplicates inside lockExclusive when rejectDuplicates=true.');
        $this->assertTrue($lockerRolledBack, 'BUG-46: Locker must be rolled back before throwing DuplicateException.');
        $this->assertNull($email->get('repliedId'), 'BUG-46: Unreadable In-Reply-To Email must NOT be linked.');
        $this->assertSame([], $email->get('teamsIds') ?? [], 'BUG-46: Teams from unreadable In-Reply-To Email must NOT be inherited.');
        $this->assertNull($email->get('parentId'), 'BUG-46: Unreadable parent returned by ParentFinder must NOT be linked.');
    }

    public function testEmailRepositorySkipsInboxInjectionAndSentBySpoofingWhenImportingUserEml(): void
    {
        $adminUser = $this->createMock(User::class);
        $adminUser->method('getId')->willReturn('admin-1');
        $adminUser->method('isPortal')->willReturn(false);
        $adminUser->method('getType')->willReturn(User::TYPE_SUPER_ADMIN);

        $ceoUser = $this->createMock(User::class);
        $ceoUser->method('getId')->willReturn('ceo-1');
        $ceoUser->method('isPortal')->willReturn(false);
        $ceoUser->method('getType')->willReturn(User::TYPE_REGULAR);

        $emailAddrRepo = $this->createMock(EmailAddressRepository::class);
        $emailAddrRepo->method('getIdListFormAddressList')->willReturnCallback(
            static fn (array $addrs): array => array_map(static fn (string $a): string => 'ea-' . $a, $addrs)
        );
        $emailAddrRepo->method('getEntityListByAddressId')->willReturnCallback(
            static fn (string $eaId): array => match ($eaId) {
                'ea-admin@example.com' => [$adminUser],
                'ea-ceo@example.com' => [$ceoUser],
                default => [],
            }
        );
        $emailAddrRepo->method('getEntityByAddressId')->willReturnCallback(
            static fn (string $eaId): ?Entity => $eaId === 'ea-admin@example.com' ? $adminUser : null
        );

        $em = $this->createMock(EntityManager::class);
        $em->method('getRepository')->with(EmailAddress::ENTITY_TYPE)->willReturn($emailAddrRepo);

        $emailDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'status' => ['type' => Entity::VARCHAR],
                'from' => ['type' => Entity::VARCHAR],
                'to' => ['type' => Entity::VARCHAR],
                'cc' => ['type' => Entity::VARCHAR],
                'fromEmailAddressId' => ['type' => Entity::FOREIGN_ID],
                'fromEmailAddressName' => ['type' => Entity::VARCHAR],
                'toEmailAddressesIds' => ['type' => Entity::JSON_ARRAY],
                'ccEmailAddressesIds' => ['type' => Entity::JSON_ARRAY],
                'usersIds' => ['type' => Entity::JSON_ARRAY],
                'assignedUsersIds' => ['type' => Entity::JSON_ARRAY],
                'sentById' => ['type' => Entity::FOREIGN_ID],
                'sentByName' => ['type' => Entity::VARCHAR],
            ],
            'relations' => [
                'users' => ['type' => Entity::MANY_MANY, 'entity' => User::ENTITY_TYPE],
                'assignedUsers' => ['type' => Entity::MANY_MANY, 'entity' => User::ENTITY_TYPE],
                'sentBy' => ['type' => Entity::BELONGS_TO, 'entity' => User::ENTITY_TYPE],
                'toEmailAddresses' => ['type' => Entity::MANY_MANY, 'entity' => EmailAddress::ENTITY_TYPE],
                'ccEmailAddresses' => ['type' => Entity::MANY_MANY, 'entity' => EmailAddress::ENTITY_TYPE],
            ],
        ];

        $email = null;
        $valueAccessor = $this->createMock(ValueAccessor::class);
        $valueAccessor->method('get')->willReturnCallback(
            static function (string $field) use (&$email): ?object {
                if ($field === 'sentBy' && $email instanceof Email && $email->get('sentById')) {
                    return Link::create((string) $email->get('sentById'));
                }

                return null;
            }
        );
        $valueAccessor->method('set')->willReturnCallback(
            static function (string $field, ?object $value) use (&$email): void {
                if ($field === 'sentBy' && $email instanceof Email) {
                    $email->set('sentById', $value instanceof Link ? $value->getId() : null);
                }
            }
        );
        $vaf = $this->createMock(ValueAccessorFactory::class);
        $vaf->method('create')->willReturn($valueAccessor);

        $email = new Email(Email::ENTITY_TYPE, $emailDefs, $em, $vaf);
        $email->set([
            'status' => Email::STATUS_ARCHIVED,
            'from' => 'admin@example.com',
            'to' => 'ceo@example.com',
            'usersIds' => ['u-attacker'],
            'assignedUsersIds' => [],
        ]);

        $refRepo = new ReflectionClass(EmailRepository::class);
        /** @var EmailRepository $repo */
        $repo = $refRepo->newInstanceWithoutConstructor();
        $refRepo->getProperty('entityManager')->setValue($repo, $em);

        $method = new ReflectionMethod(EmailRepository::class, 'processBeforeSaveAddresses');
        $method->invoke($repo, $email, true, 'u-attacker');

        $this->assertSame(
            ['u-attacker'],
            $email->get('usersIds'),
            'BUG-46: User EML import with forged From/To headers must NOT inject admin or CEO into email.users (inbox injection).'
        );
        $this->assertSame(
            [],
            $email->get('assignedUsersIds'),
            'BUG-46: User EML import with forged From/To headers must NOT add admin or CEO to email.assignedUsers.'
        );
        $this->assertNull(
            $email->get('sentById'),
            'BUG-46: User EML import with forged From: admin@example.com must NOT spoof sentById to admin.'
        );
        // EmailAddress links themselves MUST still be persisted normally.
        $this->assertSame('ea-admin@example.com', $email->get('fromEmailAddressId'));
        $this->assertSame(['ea-ceo@example.com'], $email->get('toEmailAddressesIds'));
    }

    public function testDefaultImporterCleansUpAttachmentsAndFailedStubAndEnforcesAssignmentPermission(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn('u-team-a');
        $user->method('getTeamIdList')->willReturn(['team-a']);

        $teamA = $this->createMock(Team::class);
        $teamA->method('getId')->willReturn('team-a');
        $teamB = $this->createMock(Team::class);
        $teamB->method('getId')->willReturn('team-b');

        $readableParent = $this->createMock(Account::class);
        $readableParent->method('getId')->willReturn('acc-1');
        (new ReflectionProperty(\Espo\ORM\BaseEntity::class, 'entityType'))->setValue($readableParent, Account::ENTITY_TYPE);
        $readableParent->method('getLinkMultipleIdList')->with(Field::TEAMS)->willReturn(['team-a', 'team-b']);

        $inlineAtt = $this->createMock(Attachment::class);
        $inlineAtt->method('hasId')->willReturn(true);
        $inlineAtt->method('getId')->willReturn('att-inline-1');

        $emailDefs = [
            'attributes' => [
                Attribute::ID => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'status' => ['type' => Entity::VARCHAR],
                'isHtml' => ['type' => Entity::BOOL],
                'isBeingImported' => ['type' => Entity::BOOL],
                'isImported' => ['type' => Entity::BOOL],
                'isAutoReply' => ['type' => Entity::BOOL],
                'messageId' => ['type' => Entity::VARCHAR],
                'dateSent' => ['type' => Entity::DATETIME],
                'body' => ['type' => Entity::TEXT],
                'from' => ['type' => Entity::VARCHAR],
                'to' => ['type' => Entity::VARCHAR],
                'cc' => ['type' => Entity::VARCHAR],
                'replyTo' => ['type' => Entity::VARCHAR],
                'addressNameMap' => ['type' => Entity::JSON_OBJECT],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::FOREIGN_TYPE],
                'parentName' => ['type' => Entity::VARCHAR],
                'groupFolderId' => ['type' => Entity::FOREIGN_ID],
                'teamsIds' => ['type' => Entity::JSON_ARRAY],
                'usersIds' => ['type' => Entity::JSON_ARRAY],
                'attachmentsIds' => ['type' => Entity::JSON_ARRAY],
                'createdById' => ['type' => Entity::FOREIGN_ID],
            ],
            'relations' => [
                'parent' => ['type' => Entity::BELONGS_TO_PARENT],
                'groupFolder' => ['type' => Entity::BELONGS_TO, 'entity' => 'GroupEmailFolder'],
                'teams' => ['type' => Entity::MANY_MANY, 'entity' => Team::ENTITY_TYPE],
                'users' => ['type' => Entity::MANY_MANY, 'entity' => User::ENTITY_TYPE],
                'attachments' => ['type' => Entity::HAS_MANY, 'entity' => Attachment::ENTITY_TYPE],
            ],
        ];

        $emailEntityDefs = EntityDefs::fromRaw([
            'attributes' => $emailDefs['attributes'],
            'relations' => $emailDefs['relations'],
            'fields' => [
                Field::PARENT => [
                    'type' => 'linkParent',
                    'entityList' => [Account::ENTITY_TYPE],
                ],
            ],
        ], Email::ENTITY_TYPE);
        $defs = $this->createMock(Defs::class);
        $defs->method('getEntity')->with(Email::ENTITY_TYPE)->willReturn($emailEntityDefs);

        $email = null;
        $valueAccessor = $this->createMock(ValueAccessor::class);
        $valueAccessor->method('set')->willReturnCallback(
            static function (string $field, ?object $value) use (&$email): void {
                if (!$email instanceof Email) {
                    return;
                }
                if ($field === Field::TEAMS && $value instanceof \Espo\Core\Field\LinkMultiple) {
                    $email->set('teamsIds', $value->getIdList());
                } elseif ($field === Field::PARENT && $value instanceof \Espo\Core\Field\LinkParent) {
                    $email->set('parentType', $value->getEntityType());
                    $email->set('parentId', $value->getId());
                }
            }
        );
        $vaf = $this->createMock(ValueAccessorFactory::class);
        $vaf->method('create')->willReturn($valueAccessor);

        $removedIds = [];
        $em = $this->createMock(EntityManager::class);
        $em->method('getDefs')->willReturn($defs);
        $relations = new \Espo\ORM\Relation\RDBRelations($em);
        $email = new Email(Email::ENTITY_TYPE, $emailDefs, $em, $vaf, $relations);
        $relations->setEntity($email);

        $stubRow = $this->createMock(Email::class);
        $stubRow->method('getId')->willReturn('email-stub-1');
        $stubRow->method('getStatus')->willReturn(Email::STATUS_BEING_IMPORTED);

        $emailRepo = $this->createMock(EmailRepository::class);
        $emailRepo->method('getNew')->willReturn($email);

        $locker = $this->createMock(Locker::class);
        $em->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);
        $em->method('getLocker')->willReturn($locker);
        $em->method('getDefs')->willReturn($defs);
        $em->method('hasRepository')->willReturn(true);
        $em->method('saveEntity')->willReturnCallback(static function (Email $e): void {
            $e->set(Attribute::ID, 'email-stub-1');
        });
        $em->method('getEntityById')->willReturnCallback(
            static fn (string $type, string $id): ?Entity => match ([$type, $id]) {
                [Team::ENTITY_TYPE, 'team-a'] => $teamA,
                [Team::ENTITY_TYPE, 'team-b'] => $teamB,
                [Account::ENTITY_TYPE, 'acc-1'] => $readableParent,
                [Email::ENTITY_TYPE, 'email-stub-1'] => $stubRow,
                default => null,
            }
        );
        $em->method('removeEntity')->willReturnCallback(
            static function (Entity $e) use (&$removedIds): void {
                $removedIds[] = $e->getId();
            }
        );

        $parser = $this->createMock(Parser::class);
        $parser->method('hasHeader')->willReturn(false);
        $parser->method('getAddressList')->willReturn([]);
        $parser->method('getAddressNameMap')->willReturn((object) []);
        $parser->method('getInlineAttachmentList')->willReturn([$inlineAtt]);

        $parserFactory = $this->createMock(ParserFactory::class);
        $parserFactory->method('create')->willReturn($parser);

        $dupFinder = $this->createMock(DuplicateFinder::class);
        $dupFinder->method('find')->willReturn(null);

        $parentFinder = $this->createMock(ParentFinder::class);
        $parentFinder->method('find')->willReturn($readableParent);

        $notificatorFactory = $this->createMock(AssignmentNotificatorFactory::class);
        $notificatorFactory->method('createByClass')->willReturn($this->createMock(AssignmentNotificator::class));

        $config = $this->createMock(Config::class);
        $config->method('get')->willReturnCallback(
            static fn (string $k): mixed => $k === 'emailKeepParentTeamsEntityList' ? [Account::ENTITY_TYPE] : []
        );

        // User has Team:read=all but assignmentPermission=team (member of team-a ONLY, NOT team-b).
        $userAcl = $this->createMock(Acl::class);
        $userAcl->method('checkEntityRead')->willReturn(true);
        $userAcl->method('checkField')->willReturn(true);
        $userAcl->method('getPermissionLevel')->with('assignmentPermission')->willReturn(Table::LEVEL_TEAM);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('createUserAcl')->with($user)->willReturn($userAcl);

        $failingSaver = $this->createMock(EmailSaver::class);
        $failingSaver->method('save')->willThrowException(new \RuntimeException('Simulated EmailSaver failure'));

        $importer = new DefaultImporter(
            entityManager: $em,
            config: $config,
            notificatorFactory: $notificatorFactory,
            parserFactory: $parserFactory,
            linkMultipleSaver: $this->createMock(LinkMultipleSaver::class),
            duplicateFinder: $dupFinder,
            jobSchedulerFactory: $this->createMock(JobSchedulerFactory::class),
            parentFinder: $parentFinder,
            autoReplyDetector: $this->createMock(AutoReplyDetector::class),
            emailSaver: $failingSaver,
            groupFolderApplier: $this->createMock(GroupFolderApplier::class),
        );
        $importer->setAclManager($aclManager);

        $caughtMsg = null;
        try {
            $importer->import(
                $this->createMock(Message::class),
                ImporterData::create()->withUser($user)->withUserIdList(['u-team-a'])->withRejectDuplicates(true)
            );
        } catch (\RuntimeException $e) {
            $caughtMsg = $e->getMessage();
        }

        $this->assertSame('Simulated EmailSaver failure', $caughtMsg);
        $this->assertSame(
            ['team-a'],
            $email->get('teamsIds'),
            'R1 Blocker #3: assignmentPermission=team must allow member team-a and block non-member team-b.'
        );
        $this->assertContains(
            'att-inline-1',
            $removedIds,
            'R1 Blocker #2: Parsed inline attachments must be cleaned up when EmailSaver fails.'
        );
        $this->assertContains(
            'email-stub-1',
            $removedIds,
            'R1 Blocker #2: Committed STATUS_BEING_IMPORTED stub must be cleaned up on post-commit failure to prevent permanent 409 lockout.'
        );
    }
}
