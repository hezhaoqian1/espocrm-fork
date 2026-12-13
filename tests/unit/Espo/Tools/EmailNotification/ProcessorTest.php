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

namespace tests\unit\Espo\Tools\EmailNotification;

use Espo\Core\Acl\Exceptions\NotAvailable;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Field\LinkParent;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\InjectableFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Mail\Sender;
use Espo\Core\Name\Field;
use Espo\Core\Name\Link;
use Espo\Core\ORM\Entity;
use Espo\Core\ORM\Helper as OrmHelper;
use Espo\Core\Portal\AclManager as PortalAclManager;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\Entity as OrmEntity;
use Espo\ORM\EntityCollection;
use Espo\ORM\EntityManager;
use Espo\ORM\Query\SelectBuilder;
use Espo\ORM\QueryBuilder;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRelationSelectBuilder;
use Espo\ORM\Repository\RDBRepository;
use Espo\Repositories\Portal as PortalRepository;
use Espo\Tools\EmailNotification\Processor;
use Espo\Tools\Stream\NoteAccessControl;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class ProcessorTest extends TestCase
{
    private EntityManager&MockObject $entityManager;
    private HtmlizerFactory&MockObject $htmlizerFactory;
    private EmailSender&MockObject $emailSender;
    private Sender&MockObject $sender;
    private Config&MockObject $config;
    private InjectableFactory&MockObject $injectableFactory;
    private TemplateFileManager&MockObject $templateFileManager;
    private Metadata&MockObject $metadata;
    private Language&MockObject $language;
    private Log&MockObject $log;
    private NoteAccessControl&MockObject $noteAccessControl;
    private ApplicationConfig&MockObject $applicationConfig;
    private UserAclManagerProvider&MockObject $userAclManagerProvider;
    private LanguageFactory&MockObject $languageFactory;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $this->emailSender = $this->createMock(EmailSender::class);
        $this->sender = $this->createMock(Sender::class);
        $this->config = $this->createMock(Config::class);
        $this->injectableFactory = $this->createMock(InjectableFactory::class);
        $this->templateFileManager = $this->createMock(TemplateFileManager::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->language = $this->createMock(Language::class);
        $this->log = $this->createMock(Log::class);
        $this->noteAccessControl = $this->createMock(NoteAccessControl::class);
        $this->applicationConfig = $this->createMock(ApplicationConfig::class);
        $this->userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);
        $this->languageFactory = $this->createMock(LanguageFactory::class);

        $this->emailSender->method('withParams')->willReturn($this->sender);
        $this->sender->method('withAddedHeader')->willReturn($this->sender);
        $this->applicationConfig->method('getSiteUrl')->willReturn('https://crm.example.com');
        $this->templateFileManager->method('getTemplate')->willReturn('tpl');
        $this->language->method('translateLabel')->willReturn('Label');
        $this->language->method('translateOption')->willReturn('Closed');
    }

    private function createTestableProcessor(): TestableProcessor
    {
        return new TestableProcessor(
            $this->entityManager,
            $this->htmlizerFactory,
            $this->emailSender,
            $this->config,
            $this->injectableFactory,
            $this->templateFileManager,
            $this->metadata,
            $this->language,
            $this->log,
            $this->noteAccessControl,
            $this->applicationConfig,
            $this->userAclManagerProvider,
            $this->languageFactory,
        );
    }

    private function makeUser(
        string $id,
        bool $isActive = true,
        bool $isPortal = false,
        ?string $email = 'user@example.com',
    ): User&MockObject {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('hasId')->willReturn(true);
        $user->method('isActive')->willReturn($isActive);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('getEmailAddress')->willReturn($email);
        $user->method('get')->willReturnCallback(fn (string $attr) => match ($attr) {
            'emailAddress' => $email,
            default => null,
        });

        return $user;
    }

    private function makePreferences(bool $mention = true, bool $stream = true): Preferences&MockObject
    {
        $prefs = $this->createMock(Preferences::class);
        $prefs->method('get')->willReturnCallback(fn (string $attr) => match ($attr) {
            'receiveMentionEmailNotifications' => $mention,
            'receiveStreamEmailNotifications' => $stream,
            default => null,
        });

        return $prefs;
    }

    private function makeNotification(string $userId, string $noteId): Notification&MockObject
    {
        $notification = $this->createMock(Notification::class);
        $notification->method('get')->willReturnCallback(fn (string $attr) => match ($attr) {
            'userId' => $userId,
            default => null,
        });
        $notification->method('getUserId')->willReturn($userId);
        $notification->method('getRelated')->willReturn(LinkParent::create(Note::ENTITY_TYPE, $noteId));

        return $notification;
    }

    private function makeEmailStub(): Email&MockObject
    {
        $email = $this->createMock(Email::class);
        $email->method('setSubject')->willReturnSelf();
        $email->method('setBody')->willReturnSelf();
        $email->method('setIsHtml')->willReturnSelf();
        $email->method('addToAddress')->willReturnSelf();
        $email->method('setParent')->willReturnSelf();

        return $email;
    }

    public function testQueryBuildersApplyExpectedFilters(): void
    {
        $selectBuilderMention = $this->createMock(SelectBuilder::class);
        $selectBuilderMention->method('from')->with(Notification::ENTITY_TYPE)->willReturnSelf();
        $selectBuilderMention->expects($this->once())
            ->method('where')
            ->with([
                'type' => Notification::TYPE_MENTION_IN_POST,
            ])
            ->willReturnSelf();

        $selectBuilderNote = $this->createMock(SelectBuilder::class);
        $selectBuilderNote->method('from')->with(Notification::ENTITY_TYPE)->willReturnSelf();
        $selectBuilderNote->method('join')->willReturnSelf();

        $noteWhereCalls = [];
        $selectBuilderNote->method('where')->willReturnCallback(
            function (array $clause) use (&$noteWhereCalls, $selectBuilderNote) {
                $noteWhereCalls[] = $clause;

                return $selectBuilderNote;
            }
        );

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('select')
            ->willReturnOnConsecutiveCalls($selectBuilderMention, $selectBuilderNote);

        $this->entityManager->method('getQueryBuilder')->willReturn($queryBuilder);

        $this->config->method('get')->willReturnCallback(fn (string $key, mixed $default = null) => match ($key) {
            'streamEmailNotificationsTypeList' => [Note::TYPE_POST],
            'streamEmailNotificationsEntityList' => ['Case'],
            'streamEmailNotifications' => true,
            'portalStreamEmailNotifications' => false,
            default => $default,
        });

        $processor = $this->createTestableProcessor();
        $processor->callGetNotificationQueryBuilderMentionInPost();
        $processor->callGetNotificationQueryBuilderNote();

        $this->assertSame(
            [
                'type' => Notification::TYPE_NOTE,
                'relatedType' => Note::ENTITY_TYPE,
                'note.type' => [Note::TYPE_POST],
            ],
            $noteWhereCalls[0],
        );
        $this->assertSame(
            [
                'OR' => [
                    ['relatedParentType' => ['Case']],
                    ['relatedParentType' => null],
                ],
            ],
            $noteWhereCalls[1],
        );
        $this->assertSame(
            ['user.type!=' => User::TYPE_PORTAL],
            $noteWhereCalls[2],
        );
    }

    public function testMentionBlocksInactiveUserAndPortalUserOnInternalNote(): void
    {
        $inactiveUser = $this->makeUser('u-inactive', isActive: false);
        $portalUser = $this->makeUser('u-portal', isActive: true, isPortal: true);
        $prefs = $this->makePreferences();

        $internalNote = $this->createMock(Note::class);
        $internalNote->method('isInternal')->willReturn(true);

        $this->entityManager->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'u-inactive', $inactiveUser],
            [User::ENTITY_TYPE, 'u-portal', $portalUser],
            [Preferences::ENTITY_TYPE, 'u-portal', $prefs],
            [Note::ENTITY_TYPE, 'n-internal', $internalNote],
        ]);

        $this->userAclManagerProvider->expects($this->never())->method('get');
        $this->sender->expects($this->never())->method('send');

        $processor = $this->createTestableProcessor();
        $processor->callProcessNotificationMentionInPost($this->makeNotification('u-inactive', 'n-internal'));
        $processor->callProcessNotificationMentionInPost($this->makeNotification('u-portal', 'n-internal'));
    }

    public function testMentionBlocksPrivateNoteWhenTryCheckReadFalse(): void
    {
        $user = $this->makeUser('u1');
        $prefs = $this->makePreferences();
        $note = $this->createMock(Note::class);
        $note->method('getRelated')->willReturn(null);
        $note->method('getParentId')->willReturn(null);
        $note->method('getParentType')->willReturn(null);

        $notification = $this->makeNotification('u1', 'n1');

        $this->entityManager->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'u1', $user],
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
            [Note::ENTITY_TYPE, 'n1', $note],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('tryCheck')
            ->with($user, $note, Table::ACTION_READ)
            ->willReturn(false);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->sender->expects($this->never())->method('send');

        $this->createTestableProcessor()->callProcessNotificationMentionInPost($notification);
    }

    public function testMentionRedactsForbiddenParentNameAndUsesCreateForUser(): void
    {
        $user = $this->makeUser('u1');
        $prefs = $this->makePreferences();
        $notification = $this->makeNotification('u1', 'n1');

        $note = $this->createMock(Note::class);
        $note->method('getRelated')->willReturn(null);
        $note->method('getParentId')->willReturn('c1');
        $note->method('getParentType')->willReturn('Case');
        $note->method('getType')->willReturn(Note::TYPE_POST);
        $note->method('getPost')->willReturn('Hello @u1');
        $note->method('get')->willReturn('Author');

        $parent = $this->makeSimpleEntity('Case', 'Top Secret Case');

        $this->entityManager->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'u1', $user],
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
            [Note::ENTITY_TYPE, 'n1', $note],
            ['Case', 'c1', $parent],
        ]);

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($this->makeEmailStub());
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getRDBRepositoryByClass')
            ->with(Email::class)
            ->willReturn($emailRepo);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityStream')->with($user, $parent)->willReturn(true);
        $aclManager->method('checkEntityRead')->with($user, $parent)->willReturn(true);
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => !($scope === 'Case' && $field === Field::NAME)
        );

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        $capturedData = [];
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(
            function ($entity, $tpl, $data) use (&$capturedData) {
                $capturedData = $data;

                return 'rendered';
            }
        );

        $this->htmlizerFactory->expects($this->never())->method('create');
        $this->htmlizerFactory->expects($this->once())
            ->method('createForUser')
            ->with($user)
            ->willReturn($htmlizer);

        $this->sender->expects($this->once())->method('send');

        $this->createTestableProcessor()->callProcessNotificationMentionInPost($notification);

        $this->assertArrayHasKey('parentName', $capturedData);
        $this->assertSame('', $capturedData['parentName']);
    }

    public function testNoteNotificationBlocksPortalUserOnInternalNote(): void
    {
        $user = $this->makeUser('p1', isPortal: true);
        $note = $this->createMock(Note::class);
        $note->method('getType')->willReturn(Note::TYPE_POST);
        $note->method('isInternal')->willReturn(true);

        $notification = $this->makeNotification('p1', 'n1');

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')->with('n1')->willReturn($note);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('p1')->willReturn($user);

        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [Note::class, $noteRepo],
            [User::class, $userRepo],
        ]);

        $this->config->method('get')->willReturnCallback(fn (string $key, mixed $default = null) => match ($key) {
            'streamEmailNotificationsTypeList' => [Note::TYPE_POST],
            default => $default,
        });

        $this->userAclManagerProvider->expects($this->never())->method('get');
        $this->sender->expects($this->never())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNote($notification);
    }

    public function testNoteNotificationCatchesNotAvailable(): void
    {
        $user = $this->makeUser('p1', isPortal: true);
        $prefs = $this->makePreferences();
        $note = $this->createMock(Note::class);
        $note->method('getType')->willReturn(Note::TYPE_POST);
        $note->method('isInternal')->willReturn(false);

        $notification = $this->makeNotification('p1', 'n1');

        $noteRepo = $this->createMock(RDBRepository::class);
        $noteRepo->method('getById')->with('n1')->willReturn($note);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->with('p1')->willReturn($user);

        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [Note::class, $noteRepo],
            [User::class, $userRepo],
        ]);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Preferences::ENTITY_TYPE, 'p1', $prefs],
        ]);

        $this->config->method('get')->willReturnCallback(fn (string $key, mixed $default = null) => match ($key) {
            'streamEmailNotificationsTypeList' => [Note::TYPE_POST],
            default => $default,
        });

        $this->userAclManagerProvider->method('get')
            ->with($user)
            ->willThrowException(new NotAvailable('No portal'));

        $this->sender->expects($this->never())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNote($notification);
    }

    public function testNotePostBlocksWhenParentStreamDenied(): void
    {
        $user = $this->makeUser('u1');
        $note = $this->createMock(Note::class);
        $note->method('getRelated')->willReturn(null);
        $note->method('getParentId')->willReturn('c1');
        $note->method('getParentType')->willReturn('Case');
        $note->method('isInternal')->willReturn(false);

        $parent = $this->makeSimpleEntity('Case');

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            ['Case', 'c1', $parent],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityStream')->with($user, $parent)->willReturn(false);
        $aclManager->method('checkEntityRead')->with($user, $parent)->willReturn(true);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->expects($this->never())->method('render');
        $this->htmlizerFactory->method('createForUser')->with($user)->willReturn($htmlizer);

        $this->sender->expects($this->never())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNotePost($note, $user);
    }

    public function testNoteStatusAppliesNoteAccessControlAndRedactsUnreadableSuperParent(): void
    {
        $user = $this->makeUser('u1');
        $parent = $this->makeSimpleEntity('Case', 'Case 1');
        $superParent = $this->makeSimpleEntity('Account', 'Secret Account');

        $note = $this->makeNoteWithRelations(
            [
                'id' => 'n1',
                'type' => Note::TYPE_UPDATE,
                'parentId' => 'c1',
                'parentType' => 'Case',
                'superParentId' => 'a1',
                'superParentType' => 'Account',
                'data' => (object) [
                    'value' => 'Closed',
                    'fields' => ['status', 'secretField'],
                    'attributes' => (object) [
                        'was' => (object) ['secretField' => 'old'],
                        'became' => (object) ['secretField' => 'new'],
                    ],
                ],
                'isInternal' => false,
                'createdByName' => 'Admin',
            ],
            superParent: $superParent,
        );

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            ['Case', 'c1', $parent],
            ['Account', 'a1', $superParent],
        ]);

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturn($this->makeEmailStub());
        $this->entityManager->method('getRDBRepositoryByClass')
            ->with(Email::class)
            ->willReturn($emailRepo);

        $this->metadata->method('get')->willReturnCallback(fn (mixed $key) => match ($key) {
            'scopes.Case.statusField' => 'status',
            default => null,
        });

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityStream')->with($user, $parent)->willReturn(true);
        $aclManager->method('checkEntityRead')->with($user, $parent)->willReturn(true);
        $aclManager->expects($this->once())
            ->method('tryCheck')
            ->with($user, $superParent, Table::ACTION_READ)
            ->willReturn(false);
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool =>
                ($scope === 'Case' && $field === Field::NAME) ||
                ($scope === Note::ENTITY_TYPE && $field === 'superParent')
        );

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        $this->noteAccessControl->expects($this->once())
            ->method('apply')
            ->with($note, $user)
            ->willReturnCallback(function (Note $passedNote): void {
                $d = $passedNote->getData();
                $d->fields = ['status'];
                unset($d->attributes->was->secretField);
                unset($d->attributes->became->secretField);
                $passedNote->setData($d);
            });

        $capturedData = [];
        $renderedNote = null;
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(
            function ($entity, $tpl, $data) use (&$capturedData, &$renderedNote) {
                $capturedData = $data;
                $renderedNote = $entity;

                return 'rendered';
            }
        );

        $this->htmlizerFactory->expects($this->once())
            ->method('createForUser')
            ->with($user)
            ->willReturn($htmlizer);

        $this->sender->expects($this->once())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNoteStatus($note, $user);

        // Unreadable superParentName/Type/Id must all be redacted in template data,
        // and NoteAccessControl must redact the cloned rendered Note without mutating the caller's Note.
        $this->assertNull($capturedData['superParentName']);
        $this->assertNull($capturedData['superParentType']);
        $this->assertNull($capturedData['superParentId']);
        $this->assertSame('Case 1', $capturedData['parentName']);
        $this->assertInstanceOf(Note::class, $renderedNote);
        $this->assertNotSame($note, $renderedNote);
        $this->assertSame(['status'], $renderedNote->getData()->fields);
        $this->assertFalse(property_exists($renderedNote->getData()->attributes->was, 'secretField'));
    }

    public function testNoteStatusBlockedWhenStatusFieldForbiddenByNoteAccessControl(): void
    {
        $user = $this->makeUser('u1');
        $parent = $this->makeSimpleEntity('Case', 'Case 1');

        $note = $this->makeNoteWithRelations([
            'id' => 'n-status-denied',
            'type' => Note::TYPE_UPDATE,
            'parentId' => 'c1',
            'parentType' => 'Case',
            'isInternal' => false,
            'data' => (object) ['value' => 'Closed'],
        ]);

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            ['Case', 'c1', $parent],
        ]);

        $this->metadata->method('get')->willReturnCallback(fn (mixed $key) => match ($key) {
            'scopes.Case.statusField' => 'status',
            default => null,
        });

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityStream')->with($user, $parent)->willReturn(true);
        $aclManager->method('checkEntityRead')->with($user, $parent)->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        // Simulate NoteAccessControl scrubbing forbidden status field's value.
        $this->noteAccessControl->expects($this->once())
            ->method('apply')
            ->with($note, $user)
            ->willReturnCallback(function (Note $passedNote): void {
                $d = $passedNote->getData();
                unset($d->value);
                $passedNote->setData($d);
            });

        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->expects($this->never())->method('render');
        $this->htmlizerFactory->method('createForUser')->with($user)->willReturn($htmlizer);

        $this->sender->expects($this->never())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNoteStatus($note, $user);
    }

    public function testNoteEmailReceivedBlocksWhenEmailReadDenied(): void
    {
        $user = $this->makeUser('u1');

        $note = $this->createMock(Note::class);
        $note->method('get')->with('parentId')->willReturn('c1');
        $note->method('getParentType')->willReturn('Case');
        $note->method('isInternal')->willReturn(false);
        $note->method('getData')->willReturn((object) ['emailId' => 'em1']);

        $emailSubject = $this->createMock(Email::class);
        $parent = $this->makeSimpleEntity('Case');

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Email::ENTITY_TYPE, 'em1', $emailSubject],
            ['Case', 'c1', $parent],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('tryCheck')
            ->with($user, $emailSubject, Table::ACTION_READ)
            ->willReturn(false);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->sender->expects($this->never())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNoteEmailReceived($note, $user);
    }

    public function testNoteEmailReceivedBlocksWhenParentStreamDenied(): void
    {
        $user = $this->makeUser('u1');

        $note = $this->makeNoteWithRelations([
            'id' => 'n-email-stream-denied',
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentId' => 'c1',
            'parentType' => 'Case',
            'isInternal' => false,
            'data' => (object) ['emailId' => 'em1'],
        ]);

        $emailSubject = $this->createMock(Email::class);
        $parent = $this->makeSimpleEntity('Case');

        $emptyRel = $this->createMock(RDBRelation::class);
        $emptyRel->method('find')->willReturn(new EntityCollection([], 'EmailAddress'));

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getRelation')
            ->with($user, Link::EMAIL_ADDRESSES)
            ->willReturn($emptyRel);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Email::ENTITY_TYPE, 'em1', $emailSubject],
            ['Case', 'c1', $parent],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->with($user, $emailSubject, Table::ACTION_READ)->willReturn(true);
        $aclManager->method('checkEntityStream')->with($user, $parent)->willReturn(false);
        $aclManager->method('checkEntityRead')->with($user, $parent)->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->sender->expects($this->never())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNoteEmailReceived($note, $user);
    }

    public function testNoteEmailReceivedEnforcesEmailFromAndSubjectFieldAclAndSanitizesNoteCopy(): void
    {
        $user = $this->makeUser('u1');

        $note = $this->makeNoteWithRelations([
            'id' => 'n-email-1',
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentId' => 'c1',
            'parentType' => 'Case',
            'parentName' => 'Public Case',
            'relatedId' => 'em1',
            'relatedType' => Email::ENTITY_TYPE,
            'post' => 'Secret Body',
            'isInternal' => false,
            'data' => (object) [
                'emailId' => 'em1',
                'emailName' => 'Secret Subject',
                'personEntityType' => 'Contact',
                'personEntityId' => 'ct1',
                'personEntityName' => 'Readable Contact',
                'fromString' => 'sender@secret.example.org',
            ],
        ]);

        $parent = $this->makeSimpleEntity('Case', 'Public Case');
        $emailSubject = $this->createMock(Email::class);
        $contact = $this->makeSimpleEntity('Contact', 'Readable Contact');

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            ['Case', 'c1', $parent],
            [Email::ENTITY_TYPE, 'em1', $emailSubject],
            ['Contact', 'ct1', $contact],
        ]);
        $this->entityManager->method('getNewEntity')
            ->with(Email::ENTITY_TYPE)
            ->willReturn($this->makeEmailStub());

        $eaRelation = $this->createMock(RDBRelation::class);
        $eaRelation->method('find')->willReturn(new EntityCollection([], 'EmailAddress'));
        $this->entityManager->method('getRelation')
            ->with($user, Link::EMAIL_ADDRESSES)
            ->willReturn($eaRelation);

        // Contact is readable, Email.name is readable, ONLY Email.from, Email.subject & Email.body are forbidden.
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturnMap([
            [$user, $emailSubject, Table::ACTION_READ, true],
            [$user, $contact, Table::ACTION_READ, true],
        ]);
        $aclManager->method('checkEntityStream')->with($user, $parent)->willReturn(true);
        $aclManager->method('checkEntityRead')->with($user, $parent)->willReturn(true);
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => match ([$scope, $field]) {
                [Email::ENTITY_TYPE, 'from'] => false,
                [Email::ENTITY_TYPE, 'subject'] => false,
                [Email::ENTITY_TYPE, 'body'] => false,
                default => true,
            }
        );
        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        // Processor MUST pass a clone of $note to NoteAccessControl::apply() so original $note is not mutated.
        $this->noteAccessControl->expects($this->once())
            ->method('apply')
            ->willReturnCallback(function (Note $passedNote, User $passedUser) use ($note, $user): void {
                $this->assertSame($user, $passedUser);
                $this->assertNotSame($note, $passedNote);
                $d = clone $passedNote->getData();
                unset($d->emailName, $d->personEntityName, $d->fromString);
                $passedNote->setData($d);
                $passedNote->clear('post');
            });

        $renderedEntity = null;
        $capturedData = [];
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(
            function (Note $entity, $tpl, $data) use (&$renderedEntity, &$capturedData) {
                $renderedEntity = $entity;
                $capturedData = $data;

                return 'rendered';
            }
        );
        $this->htmlizerFactory->method('createForUser')->with($user)->willReturn($htmlizer);
        $this->sender->expects($this->once())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNoteEmailReceived($note, $user);

        // 1. fromName, subject, and post must be redacted in template $data.
        $this->assertSame('', $capturedData['fromName']);
        $this->assertSame('', $capturedData['subject']);
        $this->assertSame('', $capturedData['post']);

        // 2. Passed entity must be a sanitized clone without mutating original $note.
        $this->assertInstanceOf(Note::class, $renderedEntity);
        $this->assertNotSame($note, $renderedEntity);
        $this->assertFalse(property_exists($renderedEntity->getData(), 'emailName'));
        $this->assertFalse(property_exists($renderedEntity->getData(), 'personEntityName'));
        $this->assertFalse(property_exists($renderedEntity->getData(), 'fromString'));
        $this->assertNull($renderedEntity->getPost());
        $this->assertSame('Secret Subject', $note->getData()->emailName);
        $this->assertSame('Secret Body', $note->getPost());
    }

    public function testUnknownParentTypeSkipsBeforeGetEntityByIdAndCheckEntityRead(): void
    {
        $user = $this->makeUser('u1');
        $note = $this->createMock(Note::class);
        $note->method('getRelated')->willReturn(null);
        $note->method('getParentType')->willReturn('RemovedEntity');
        $note->method('getParentId')->willReturn('p1');
        $note->method('isInternal')->willReturn(false);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->never())->method('checkEntityRead');
        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->expects($this->never())->method('render');
        $this->htmlizerFactory->method('createForUser')->with($user)->willReturn($htmlizer);

        $this->entityManager->method('hasRepository')->with('RemovedEntity')->willReturn(false);
        $this->entityManager->method('getEntityById')->willReturnCallback(
            function (string $entityType): ?OrmEntity {
                $this->assertNotSame('RemovedEntity', $entityType);

                return null;
            }
        );
        $this->sender->expects($this->never())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNotePost($note, $user);
    }

    public function testPortalSiteUrlUsesResolvedActivePortalAndBlocksUserWithoutActivePortal(): void
    {
        $userWithActive = $this->makeUser('p1', isPortal: true);
        $userWithoutActive = $this->makeUser('p2', isPortal: true);

        $activePortal = $this->createMock(Portal::class);
        $activePortal->method('hasId')->willReturn(true);
        $activePortal->method('getId')->willReturn('portal-active');
        $activePortal->method('get')->willReturnCallback(fn (string $attr) => match ($attr) {
            'url' => 'https://portal.example.com/',
            default => null,
        });

        $portalRepo = $this->createMock(PortalRepository::class);
        $portalRepo->expects($this->once())->method('loadUrlField')->with($activePortal);

        $this->entityManager->method('getRepository')->with(Portal::ENTITY_TYPE)->willReturn($portalRepo);
        $this->entityManager->method('getNewEntity')
            ->with(Email::ENTITY_TYPE)
            ->willReturnCallback(fn () => $this->makeEmailStub());

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $this->userAclManagerProvider->method('get')->willReturnCallback(
            static function (User $u) use ($userWithActive, $portalAclManager): AclManager {
                if ($u === $userWithActive) {
                    return $portalAclManager;
                }

                throw new NotAvailable('No active portal');
            }
        );
        $this->userAclManagerProvider->method('resolveActivePortal')->willReturnMap([
            [$userWithActive, $activePortal],
            [$userWithoutActive, null],
        ]);

        $note = $this->createMock(Note::class);
        $note->method('getRelated')->willReturn(null);
        $note->method('getParentId')->willReturn(null);
        $note->method('getParentType')->willReturn(null);
        $note->method('isInternal')->willReturn(false);
        $note->method('getCreatedById')->willReturn('p1');
        $note->method('getPost')->willReturn('Hi');
        $note->method('get')->willReturn('Author');

        $urls = [];
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(function ($entity, $tpl, $data) use (&$urls) {
            $urls[] = $data['url'];

            return 'rendered';
        });
        $this->htmlizerFactory->expects($this->once())
            ->method('createForUser')
            ->with($userWithActive)
            ->willReturn($htmlizer);

        $processor = $this->createTestableProcessor();
        $processor->callProcessNotificationNotePost($note, $userWithActive);
        $processor->callProcessNotificationNotePost($note, $userWithoutActive);

        // Only userWithActive receives the email (subject + body); userWithoutActive is blocked so internal siteUrl never leaks.
        $this->assertCount(2, $urls);
        $this->assertSame('https://portal.example.com/#Notification', $urls[0]);
        $this->assertSame('https://portal.example.com/#Notification', $urls[1]);
    }

    public function testMultiPortalTargetPortalsNoteUsesMatchedPortalUrl(): void
    {
        $user = $this->makeRealPortalUser('p-multi');

        $portalA = $this->createMock(Portal::class);
        $portalA->method('hasId')->willReturn(true);
        $portalA->method('getId')->willReturn('portal-a');
        $portalA->method('get')->willReturnCallback(fn (string $attr) => match ($attr) {
            'url' => 'https://portal-a.example.com/',
            default => null,
        });

        $portalB = $this->createMock(Portal::class);
        $portalB->method('hasId')->willReturn(true);
        $portalB->method('getId')->willReturn('portal-b');
        $portalB->method('get')->willReturnCallback(fn (string $attr) => match ($attr) {
            'url' => 'https://portal-b.example.com/',
            default => null,
        });

        $builder = $this->createMock(RDBRelationSelectBuilder::class);
        $builder->expects($this->once())->method('order')->with('id')->willReturnSelf();
        $builder->expects($this->once())->method('findOne')->willReturn($portalB);

        $rel = $this->createMock(RDBRelation::class);
        $rel->expects($this->once())
            ->method('where')
            ->with(['id' => ['portal-b'], 'isActive' => true])
            ->willReturn($builder);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getRelation')->with($user, User::LINK_PORTALS)->willReturn($rel);

        $portalRepo = $this->createMock(PortalRepository::class);
        $portalRepo->expects($this->once())->method('loadUrlField')->with($portalB);

        $this->entityManager->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepo);
        $this->entityManager->method('getRepository')->with(Portal::ENTITY_TYPE)->willReturn($portalRepo);
        $this->entityManager->method('getNewEntity')
            ->with(Email::ENTITY_TYPE)
            ->willReturnCallback(fn () => $this->makeEmailStub());

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $this->userAclManagerProvider->method('get')->with($user)->willReturn($portalAclManager);
        $this->userAclManagerProvider->method('resolveActivePortal')->with($user)->willReturn($portalA);

        $note = $this->makeNoteWithRelations([
            'id' => 'n-portal-b',
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => ['portal-b'],
            'post' => 'Portal B Announcement',
            'isInternal' => false,
            'createdByName' => 'Admin',
        ]);

        $capturedData = [];
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(function (Note $entity, $tpl, $data) use (&$capturedData) {
            $capturedData = $data;

            return 'rendered';
        });

        $this->htmlizerFactory->expects($this->once())
            ->method('createForUser')
            ->with($user)
            ->willReturn($htmlizer);

        $this->sender->expects($this->once())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNotePost($note, $user);

        $this->assertSame('https://portal-b.example.com/#Notification', $capturedData['url']);
    }

    public function testMultiPortalHalfParentedTargetPortalsNoteResolvesMatchedPortalUrl(): void
    {
        $user = $this->makeRealPortalUser('p-half-parent');

        $portalA = $this->createMock(Portal::class);
        $portalA->method('hasId')->willReturn(true);
        $portalA->method('getId')->willReturn('portal-a');
        $portalA->method('get')->willReturnCallback(fn (string $attr) => match ($attr) {
            'url' => 'https://portal-a.example.com/',
            default => null,
        });

        $portalB = $this->createMock(Portal::class);
        $portalB->method('hasId')->willReturn(true);
        $portalB->method('getId')->willReturn('portal-b');
        $portalB->method('get')->willReturnCallback(fn (string $attr) => match ($attr) {
            'url' => 'https://portal-b.example.com/',
            default => null,
        });

        $builder = $this->createMock(RDBRelationSelectBuilder::class);
        $builder->expects($this->once())->method('order')->with('id')->willReturnSelf();
        $builder->expects($this->once())->method('findOne')->willReturn($portalB);

        $rel = $this->createMock(RDBRelation::class);
        $rel->expects($this->once())
            ->method('where')
            ->with(['id' => ['portal-b'], 'isActive' => true])
            ->willReturn($builder);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getRelation')->with($user, User::LINK_PORTALS)->willReturn($rel);

        $portalRepo = $this->createMock(PortalRepository::class);
        $portalRepo->expects($this->once())->method('loadUrlField')->with($portalB);

        $this->entityManager->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepo);
        $this->entityManager->method('getRepository')->with(Portal::ENTITY_TYPE)->willReturn($portalRepo);
        $this->entityManager->method('getNewEntity')
            ->with(Email::ENTITY_TYPE)
            ->willReturnCallback(fn () => $this->makeEmailStub());

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $this->userAclManagerProvider->method('get')->with($user)->willReturn($portalAclManager);
        $this->userAclManagerProvider->method('resolveActivePortal')->with($user)->willReturn($portalA);

        // Half-parented note: parentId set, parentType null, targetType=portals targeting ONLY portal-b.
        $note = $this->makeNoteWithRelations([
            'id' => 'n-half-parent',
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_PORTALS,
            'parentId' => 'orphan-parent-id',
            'parentType' => null,
            'portalsIds' => ['portal-b'],
            'post' => 'Half-parented Portal B announcement',
            'isInternal' => false,
            'createdByName' => 'Admin',
        ]);

        $capturedData = [];
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(function (Note $entity, $tpl, $data) use (&$capturedData) {
            $capturedData = $data;

            return 'rendered-half';
        });

        $this->htmlizerFactory->expects($this->once())
            ->method('createForUser')
            ->with($user)
            ->willReturn($htmlizer);

        $this->sender->expects($this->once())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNotePost($note, $user);

        $this->assertSame('https://portal-b.example.com/#Notification', $capturedData['url']);
    }

    public function testPortalParentedCaseNoteEnforcesAclRedactsParentNameAndUsesPortalUrl(): void
    {
        $user = $this->makeRealPortalUser('p-case-1');

        $portalA = $this->createMock(Portal::class);
        $portalA->method('hasId')->willReturn(true);
        $portalA->method('getId')->willReturn('portal-a');
        $portalA->method('get')->willReturnCallback(fn (string $attr) => match ($attr) {
            'url' => 'https://portal-a.example.com/',
            default => null,
        });

        $portalRepo = $this->createMock(PortalRepository::class);
        $portalRepo->expects($this->once())->method('loadUrlField')->with($portalA);

        $allowedCase = $this->makeSimpleEntity('Case', 'Confidential Portal Case');
        $deniedCase = $this->makeSimpleEntity('Case', 'Denied Portal Case');

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            ['Case', 'c-allow', $allowedCase],
            ['Case', 'c-deny', $deniedCase],
        ]);
        $this->entityManager->method('getRepository')->with(Portal::ENTITY_TYPE)->willReturn($portalRepo);
        $this->entityManager->method('getNewEntity')
            ->with(Email::ENTITY_TYPE)
            ->willReturnCallback(fn () => $this->makeEmailStub());

        $deniedNote = $this->makeNoteWithRelations([
            'id' => 'n-case-deny',
            'type' => Note::TYPE_POST,
            'parentId' => 'c-deny',
            'parentType' => 'Case',
            'post' => 'Denied update',
            'isInternal' => false,
            'createdByName' => 'Agent',
        ]);
        $allowedNote = $this->makeNoteWithRelations([
            'id' => 'n-case-allow',
            'type' => Note::TYPE_POST,
            'parentId' => 'c-allow',
            'parentType' => 'Case',
            'post' => 'Case update for Portal A',
            'isInternal' => false,
            'createdByName' => 'Agent',
        ]);

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->method('checkEntityStream')->willReturnMap([
            [$user, $deniedCase, false],
            [$user, $allowedCase, true],
        ]);
        $portalAclManager->method('checkEntityRead')->willReturnMap([
            [$user, $deniedCase, true],
            [$user, $allowedCase, true],
        ]);
        $portalAclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => !($scope === 'Case' && $field === Field::NAME)
        );

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($portalAclManager);
        $this->userAclManagerProvider->method('resolveActivePortal')->with($user)->willReturn($portalA);

        /** @var list<array<string, mixed>> $capturedPayloads */
        $capturedPayloads = [];
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(function ($entity, $tpl, $data) use (&$capturedPayloads) {
            $capturedPayloads[] = $data;

            return 'rendered';
        });
        $this->htmlizerFactory->method('createForUser')->with($user)->willReturn($htmlizer);

        $this->sender->expects($this->once())->method('send');

        $processor = $this->createTestableProcessor();
        $processor->callProcessNotificationNotePost($deniedNote, $user);
        $processor->callProcessNotificationNotePost($allowedNote, $user);

        $this->assertCount(2, $capturedPayloads);
        $this->assertSame('https://portal-a.example.com/#Case/view/c-allow', $capturedPayloads[0]['url']);
        $this->assertSame('', $capturedPayloads[0]['parentName']);
        $this->assertStringContainsString('Case update for Portal A', (string) $capturedPayloads[0]['post']);
    }

    public function testEnforcesRelatedSuperParentAndEmailSubjectAclAcrossNotificationMethods(): void
    {
        $user = $this->makeUser('u1');
        $prefs = $this->makePreferences();

        $case = $this->makeSimpleEntity('Case', 'Visible Case');
        $secretAccount = $this->makeSimpleEntity('Account', 'Secret SuperParent Account');
        $unreadableRelated = $this->makeSimpleEntity('Opportunity', 'Secret Related');
        $emailSubject = $this->makeSimpleEntity(Email::ENTITY_TYPE, 'Secret Email Subject');

        $blockedRelatedNote = $this->makeNoteWithRelations(
            [
                'id' => 'n-blocked-related',
                'type' => Note::TYPE_POST,
                'parentId' => 'c1',
                'parentType' => 'Case',
                'relatedId' => 'opp-secret',
                'relatedType' => 'Opportunity',
                'post' => 'Hello @u1',
                'isInternal' => false,
                'createdByName' => 'Author',
            ],
            related: $unreadableRelated,
        );

        $statusAndEmailNote = $this->makeNoteWithRelations(
            [
                'id' => 'n-status-email',
                'type' => Note::TYPE_UPDATE,
                'parentId' => 'c1',
                'parentType' => 'Case',
                'superParentId' => 'acc-secret',
                'superParentType' => 'Account',
                'post' => 'Email body',
                'data' => (object) [
                    'value' => 'Closed',
                    'emailId' => 'em1',
                    'emailName' => 'Secret Email Subject',
                ],
                'isInternal' => false,
                'createdByName' => 'Author',
            ],
            superParent: $secretAccount,
        );

        $notification = $this->makeNotification('u1', 'n-blocked-related');

        $this->metadata->method('get')->willReturnCallback(fn (mixed $key) => match ($key) {
            'scopes.Case.statusField' => 'status',
            default => null,
        });

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'u1', $user],
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
            [Note::ENTITY_TYPE, 'n-blocked-related', $blockedRelatedNote],
            ['Case', 'c1', $case],
            ['Account', 'acc-secret', $secretAccount],
            [Email::ENTITY_TYPE, 'em1', $emailSubject],
        ]);

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturnCallback(fn () => $this->makeEmailStub());
        $this->entityManager->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);
        $this->entityManager->method('getNewEntity')->with(Email::ENTITY_TYPE)->willReturnCallback(fn () => $this->makeEmailStub());

        $emptyRel = $this->createMock(RDBRelation::class);
        $emptyRel->method('find')->willReturn(new EntityCollection([], 'EmailAddress'));
        $this->entityManager->method('getRelation')->willReturn($emptyRel);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityStream')->with($user, $case)->willReturn(true);
        $aclManager->method('checkEntityRead')->with($user, $case)->willReturn(true);
        $aclManager->method('tryCheck')->willReturnMap([
            [$user, $unreadableRelated, Table::ACTION_READ, false],
            [$user, $secretAccount, Table::ACTION_READ, false],
            [$user, $emailSubject, Table::ACTION_READ, true],
        ]);
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => !($scope === Email::ENTITY_TYPE && $field === 'subject')
        );
        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        /** @var list<array<string, mixed>> $capturedDataList */
        $capturedDataList = [];
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(function (Note $entity, $tpl, $data) use (&$capturedDataList): string {
            $capturedDataList[] = $data;

            return 'rendered';
        });
        $this->htmlizerFactory->method('createForUser')->with($user)->willReturn($htmlizer);

        // Only Status + EmailReceived should send (Mention + Post blocked by unreadable related entity).
        $this->sender->expects($this->exactly(2))->method('send');

        $processor = $this->createTestableProcessor();
        $processor->callProcessNotificationMentionInPost($notification);
        $processor->callProcessNotificationNotePost($blockedRelatedNote, $user);
        $processor->callProcessNotificationNoteStatus($statusAndEmailNote, $user);
        $processor->callProcessNotificationNoteEmailReceived($statusAndEmailNote, $user);

        // 2 sent methods x 2 renders (subject + body) = 4 renders.
        $this->assertCount(4, $capturedDataList);

        // Status notification redacted superParent*.
        $this->assertNull($capturedDataList[0]['superParentName']);
        $this->assertNull($capturedDataList[0]['superParentType']);
        $this->assertNull($capturedDataList[0]['superParentId']);

        // EmailReceived notification redacted subject when Email.subject field is denied.
        $this->assertSame('', $capturedDataList[2]['subject']);
    }

    public function testNoteEmailReceivedFromNameFallbackAndEmailFromFieldAcl(): void
    {
        $user = $this->makeUser('u1');
        $parent = $this->makeSimpleEntity('Case', 'Support Case');
        $emailSubject = $this->makeSimpleEntity(Email::ENTITY_TYPE, 'Customer Inquiry');
        $liveForbiddenPerson = $this->makeSimpleEntity('Contact', 'Secret Contact');

        $noteDeletedPerson = $this->makeNoteWithRelations([
            'id' => 'n-deleted',
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentId' => 'case-1',
            'parentType' => 'Case',
            'post' => 'Hello',
            'data' => (object) [
                'emailId' => 'em-1',
                'emailName' => 'Customer Inquiry',
                'personEntityType' => 'Contact',
                'personEntityId' => 'deleted-contact-1',
                'personEntityName' => 'Former Contact',
                'fromString' => 'former@example.org',
            ],
        ]);

        $noteLiveForbiddenPerson = $this->makeNoteWithRelations([
            'id' => 'n-live-forbidden',
            'type' => Note::TYPE_EMAIL_RECEIVED,
            'parentId' => 'case-1',
            'parentType' => 'Case',
            'post' => 'Hello',
            'data' => (object) [
                'emailId' => 'em-1',
                'emailName' => 'Customer Inquiry',
                'personEntityType' => 'Contact',
                'personEntityId' => 'live-contact-1',
                'personEntityName' => 'Secret Contact',
                'fromString' => 'secret@example.org',
            ],
        ]);

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            ['Case', 'case-1', $parent],
            [Email::ENTITY_TYPE, 'em-1', $emailSubject],
            ['Contact', 'deleted-contact-1', null],
            ['Contact', 'live-contact-1', $liveForbiddenPerson],
        ]);

        $emptyRel = $this->createMock(RDBRelation::class);
        $emptyRel->method('find')->willReturn(new EntityCollection([], 'EmailAddress'));
        $this->entityManager->method('getRelation')->willReturn($emptyRel);
        $this->entityManager->method('getNewEntity')
            ->with(Email::ENTITY_TYPE)
            ->willReturnCallback(fn () => $this->makeEmailStub());

        $aclState = (object) ['allowEmailFrom' => true];
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('tryCheck')->willReturnMap([
            [$user, $emailSubject, Table::ACTION_READ, true],
            [$user, $liveForbiddenPerson, Table::ACTION_READ, false],
        ]);
        $aclManager->method('checkEntityStream')->with($user, $parent)->willReturn(true);
        $aclManager->method('checkEntityRead')->with($user, $parent)->willReturn(true);
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool =>
                !($scope === Email::ENTITY_TYPE && $field === 'from') || $aclState->allowEmailFrom
        );
        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        // Simulate NoteAccessControl scrubbing unreadable personEntity* attributes on cloned Note.
        $this->noteAccessControl->method('apply')->willReturnCallback(
            static function (Note $passedNote) use ($aclState): void {
                $d = clone $passedNote->getData();
                unset($d->personEntityName, $d->personEntityType, $d->personEntityId);

                if (!$aclState->allowEmailFrom) {
                    unset($d->fromString);
                }

                $passedNote->setData($d);
            }
        );

        /** @var list<string> $capturedFromNames */
        $capturedFromNames = [];
        /** @var list<stdClass> $capturedNoteData */
        $capturedNoteData = [];
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(function ($entity, $tpl, $data) use (&$capturedFromNames, &$capturedNoteData): string {
            $capturedFromNames[] = (string) ($data['fromName'] ?? '');
            if ($entity instanceof Note) {
                $capturedNoteData[] = $entity->getData();
            }

            return 'rendered';
        });
        $this->htmlizerFactory->method('createForUser')->with($user)->willReturn($htmlizer);

        $processor = $this->createTestableProcessor();
        // 1. Email.from readable: deleted person & unreadable person both scrub personEntity* and fall back to fromString.
        $aclState->allowEmailFrom = true;
        $processor->callProcessNotificationNoteEmailReceived($noteDeletedPerson, $user);
        $processor->callProcessNotificationNoteEmailReceived($noteLiveForbiddenPerson, $user);

        // 2. Email.from forbidden: fromName stays empty and fromString is scrubbed.
        $aclState->allowEmailFrom = false;
        $processor->callProcessNotificationNoteEmailReceived($noteLiveForbiddenPerson, $user);

        $this->assertSame(
            [
                'former@example.org',
                'former@example.org',
                'secret@example.org',
                'secret@example.org',
                '',
                '',
            ],
            $capturedFromNames,
        );
        $this->assertCount(6, $capturedNoteData);

        foreach ([0, 2, 4] as $idx) {
            $this->assertFalse(property_exists($capturedNoteData[$idx], 'personEntityName'));
            $this->assertFalse(property_exists($capturedNoteData[$idx], 'personEntityType'));
            $this->assertFalse(property_exists($capturedNoteData[$idx], 'personEntityId'));
        }

        $this->assertSame('former@example.org', $capturedNoteData[0]->fromString ?? null);
        $this->assertSame('secret@example.org', $capturedNoteData[2]->fromString ?? null);
        $this->assertFalse(property_exists($capturedNoteData[4], 'fromString'));
    }

    public function testNoteStatusDelegatesPortalUpdateNoteScrubbingToNoteAccessControl(): void
    {
        $user = $this->makeRealPortalUser('p-upd-sanitize');
        $case = $this->makeSimpleEntity('Case', 'Visible Case');

        $portal = $this->createMock(Portal::class);
        $portal->method('hasId')->willReturn(true);
        $portal->method('getId')->willReturn('portal-upd');
        $portal->method('get')->willReturnCallback(fn (string $attr) => match ($attr) {
            'url' => 'https://portal-upd.example.com/',
            default => null,
        });

        $portalRepo = $this->createMock(PortalRepository::class);
        $portalRepo->expects($this->once())->method('loadUrlField')->with($portal);

        $this->metadata->method('get')->willReturnCallback(fn (mixed $key) => match ($key) {
            'scopes.Case.statusField' => 'status',
            default => null,
        });

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            ['Case', 'c-upd', $case],
        ]);
        $this->entityManager->method('getRepository')->with(Portal::ENTITY_TYPE)->willReturn($portalRepo);

        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturnCallback(fn () => $this->makeEmailStub());
        $this->entityManager->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);

        $note = $this->makeNoteWithRelations([
            'id' => 'n-upd-portal',
            'type' => Note::TYPE_UPDATE,
            'parentId' => 'c-upd',
            'parentType' => 'Case',
            'parentName' => 'Visible Case',
            'isInternal' => false,
            'createdById' => 'staff-1',
            'createdByName' => 'Internal Staff Name',
            'createdByGender' => 'Male',
            'data' => (object) [
                'value' => 'Closed',
                'fields' => ['status', 'secretField'],
                'attributes' => (object) [
                    'was' => (object) [
                        'status' => 'New',
                        'secretField' => 'Old Secret',
                    ],
                    'became' => (object) [
                        'status' => 'Closed',
                        'secretField' => 'New Secret',
                    ],
                ],
            ],
        ]);

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->method('checkEntityStream')->with($user, $case)->willReturn(true);
        $portalAclManager->method('checkEntityRead')->with($user, $case)->willReturn(true);
        $portalAclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => $scope === 'Case' && $field === Field::NAME
        );

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($portalAclManager);
        $this->userAclManagerProvider->method('resolveActivePortal')->with($user)->willReturn($portal);

        // Verify NoteAccessControl::apply runs before Processor reads createdByName & data.
        $this->noteAccessControl->expects($this->once())
            ->method('apply')
            ->with($note, $user)
            ->willReturnCallback(static function (Note $passedNote): void {
                $passedNote->clear('createdById');
                $passedNote->clear('createdByName');
                $passedNote->clear('createdByGender');
                $d = $passedNote->getData();
                $d->fields = ['status'];
                unset($d->attributes->was->secretField, $d->attributes->became->secretField);
                $passedNote->setData($d);
            });

        $renderedNote = null;
        $capturedData = [];
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(function (Note $entity, $tpl, $data) use (&$renderedNote, &$capturedData) {
            $renderedNote = $entity;
            $capturedData = $data;

            return 'rendered-status';
        });

        $this->htmlizerFactory->expects($this->once())
            ->method('createForUser')
            ->with($user)
            ->willReturn($htmlizer);

        $this->sender->expects($this->once())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNoteStatus($note, $user);

        $this->assertInstanceOf(Note::class, $renderedNote);
        $this->assertNull($renderedNote->get('createdByName'));
        $this->assertNull($renderedNote->get('createdByGender'));
        $this->assertNull($capturedData['userName']);
        $this->assertSame('https://portal-upd.example.com/#Case/view/c-upd', $capturedData['url']);

        $renderedData = $renderedNote->getData();
        $this->assertNotContains('secretField', $renderedData->fields);
        $this->assertContains('status', $renderedData->fields);
        $this->assertFalse(property_exists($renderedData->attributes->was, 'secretField'));
        $this->assertFalse(property_exists($renderedData->attributes->became, 'secretField'));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function makeNoteWithRelations(
        array $values,
        ?OrmEntity $superParent = null,
        ?OrmEntity $related = null,
    ): Note {
        $note = new class(
            Note::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                    'targetType' => ['type' => Entity::VARCHAR],
                    'parentId' => ['type' => Entity::FOREIGN_ID],
                    'parentType' => ['type' => Entity::FOREIGN_TYPE],
                    'parentName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'superParentId' => ['type' => Entity::FOREIGN_ID],
                    'superParentType' => ['type' => Entity::FOREIGN_TYPE],
                    'superParentName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'relatedId' => ['type' => Entity::FOREIGN_ID],
                    'relatedType' => ['type' => Entity::FOREIGN_TYPE],
                    'relatedName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'portalsIds' => [
                        'type' => Entity::JSON_ARRAY,
                        'isLinkMultipleIdList' => true,
                        'relation' => Note::LINK_PORTALS,
                    ],
                    'post' => ['type' => Entity::TEXT],
                    'data' => ['type' => Entity::JSON_OBJECT],
                    'isInternal' => ['type' => Entity::BOOL],
                    'createdById' => ['type' => Entity::FOREIGN_ID],
                    'createdByName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'createdByGender' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                ],
                'relations' => [
                    Note::LINK_PORTALS => ['type' => Entity::MANY_MANY],
                ],
            ],
            $this->entityManager,
            $superParent,
            $related,
        ) extends Note {
            /**
             * @param array<string, mixed> $defs
             */
            public function __construct(
                string $entityType,
                array $defs,
                EntityManager $entityManager,
                private ?OrmEntity $stubSuperParent,
                private ?OrmEntity $stubRelated,
            ) {
                parent::__construct($entityType, $defs, $entityManager);
            }

            public function getSuperParent(): ?OrmEntity
            {
                return $this->stubSuperParent;
            }

            public function getRelated(): ?OrmEntity
            {
                return $this->stubRelated;
            }

            public function loadParentNameField(string $field): void
            {
                if ($field === 'superParent' && $this->stubSuperParent !== null) {
                    $this->set('superParentName', $this->stubSuperParent->get(Field::NAME));
                }
            }
        };
        $note->set($values);

        return $note;
    }

    private function makeRealPortalUser(string $id, ?string $portalId = null): User
    {
        $user = new User(
            User::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                    'isActive' => ['type' => Entity::BOOL],
                    'emailAddress' => ['type' => Entity::VARCHAR],
                    User::ATTR_PORTAL_ID => ['type' => Entity::FOREIGN_ID, 'notStorable' => true],
                ],
            ],
            $this->entityManager,
            $this->createMock(OrmHelper::class),
        );
        $user->set([
            'id' => $id,
            'type' => User::TYPE_PORTAL,
            'isActive' => true,
            'emailAddress' => $id . '@example.com',
            User::ATTR_PORTAL_ID => $portalId,
        ]);

        return $user;
    }

    private function makeSimpleEntity(string $entityType, ?string $name = null): Entity
    {
        $entity = new Entity(
            $entityType,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    Field::NAME => ['type' => Entity::VARCHAR],
                ],
            ],
            $this->entityManager,
        );

        if ($name !== null) {
            $entity->set(Field::NAME, $name);
        }

        return $entity;
    }
}

class TestableProcessor extends Processor
{
    public function callGetNotificationQueryBuilderMentionInPost(): SelectBuilder
    {
        return $this->getNotificationQueryBuilderMentionInPost();
    }

    public function callGetNotificationQueryBuilderNote(): SelectBuilder
    {
        return $this->getNotificationQueryBuilderNote();
    }

    public function callProcessNotificationMentionInPost(Notification $notification): void
    {
        $this->processNotificationMentionInPost($notification);
    }

    public function callProcessNotificationNote(Notification $notification): void
    {
        $this->processNotificationNote($notification);
    }

    public function callProcessNotificationNotePost(Note $note, User $user): void
    {
        $this->processNotificationNotePost($note, $user);
    }

    public function callProcessNotificationNoteStatus(Note $note, User $user): void
    {
        $this->processNotificationNoteStatus($note, $user);
    }

    public function callProcessNotificationNoteEmailReceived(Note $note, User $user): void
    {
        $this->processNotificationNoteEmailReceived($note, $user);
    }
}
