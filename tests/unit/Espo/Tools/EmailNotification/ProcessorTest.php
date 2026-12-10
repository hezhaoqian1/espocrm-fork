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
use Espo\Core\Portal\AclManagerContainer as PortalAclManagerContainer;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ApplicationConfig;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\Email;
use Espo\Entities\Note;
use Espo\Entities\Notification;
use Espo\Entities\Portal;
use Espo\Entities\Preferences;
use Espo\Entities\User;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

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
    private PortalAclManagerContainer&MockObject $portalAclManagerContainer;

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
        $this->portalAclManagerContainer = $this->createMock(PortalAclManagerContainer::class);

        $this->emailSender->method('withParams')->willReturn($this->sender);
        $this->sender->method('withAddedHeader')->willReturn($this->sender);
        $this->applicationConfig->method('getSiteUrl')->willReturn('https://crm.example.com');
        $this->templateFileManager->method('getTemplate')->willReturn('tpl');
        $this->language->method('translateLabel')->willReturn('Label');
        $this->language->method('translateOption')->willReturn('Closed');
    }

    private function createTestableProcessor(bool $withPortalContainer = true): TestableProcessor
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
            $withPortalContainer ? $this->portalAclManagerContainer : null,
        );
    }

    private function makeUser(
        string $id,
        bool $isActive = true,
        bool $isPortal = false,
        bool $isSystem = false,
        bool $isApi = false,
        ?string $email = 'user@example.com',
    ): User&MockObject {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('hasId')->willReturn(true);
        $user->method('isActive')->willReturn($isActive);
        $user->method('isPortal')->willReturn($isPortal);
        $user->method('isSystem')->willReturn($isSystem);
        $user->method('isApi')->willReturn($isApi);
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

    public function testQueryBuildersFilterActiveAndExcludedUserTypes(): void
    {
        $selectBuilderMention = $this->createMock(SelectBuilder::class);
        $selectBuilderMention->method('from')->with(Notification::ENTITY_TYPE)->willReturnSelf();
        $selectBuilderMention->expects($this->once())->method('join')->with('user')->willReturnSelf();
        $selectBuilderMention->expects($this->once())
            ->method('where')
            ->with([
                'type' => Notification::TYPE_MENTION_IN_POST,
                'user.isActive' => true,
                'user.type!=' => [
                    User::TYPE_SYSTEM,
                    User::TYPE_API,
                    User::TYPE_PORTAL,
                ],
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
            'portalStreamEmailNotifications' => true,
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
                'user.isActive' => true,
                'user.type!=' => [
                    User::TYPE_SYSTEM,
                    User::TYPE_API,
                ],
            ],
            $noteWhereCalls[0],
        );
    }

    /**
     * @return array<string, array{bool, bool, bool, bool}>
     */
    public static function ineligibleMentionUsersProvider(): array
    {
        return [
            'inactive' => [false, false, false, false],
            'portal' => [true, true, false, false],
            'system' => [true, false, true, false],
            'api' => [true, false, false, true],
        ];
    }

    #[DataProvider('ineligibleMentionUsersProvider')]
    public function testMentionBlocksIneligibleUsers(
        bool $isActive,
        bool $isPortal,
        bool $isSystem,
        bool $isApi,
    ): void {
        $user = $this->makeUser('u1', $isActive, $isPortal, $isSystem, $isApi);
        $notification = $this->makeNotification('u1', 'n1');

        $this->entityManager->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'u1', $user],
        ]);

        $this->sender->expects($this->never())->method('send');

        $this->createTestableProcessor()->callProcessNotificationMentionInPost($notification);
    }

    public function testMentionBlocksPrivateNoteWhenCheckEntityReadFalse(): void
    {
        $user = $this->makeUser('u1');
        $prefs = $this->makePreferences();
        $note = $this->createMock(Note::class);
        $notification = $this->makeNotification('u1', 'n1');

        $this->entityManager->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'u1', $user],
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
            [Note::ENTITY_TYPE, 'n1', $note],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('checkEntityRead')
            ->with($user, $note)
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
        $note->method('getParentId')->willReturn('c1');
        $note->method('getParentType')->willReturn('Case');
        $note->method('getType')->willReturn(Note::TYPE_POST);
        $note->method('getPost')->willReturn('Hello @u1');
        $note->method('get')->willReturn('Author');

        $parent = $this->makeSimpleEntity('Case', 'Top Secret Case');

        $this->metadata->method('get')->willReturnCallback(fn (mixed $key) => match ($key) {
            ['scopes', 'Case', 'stream'] => true,
            default => null,
        });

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
        $aclManager->method('checkEntityRead')->willReturnMap([
            [$user, $note, true],
            [$user, $parent, true],
        ]);
        $aclManager->method('checkEntityStream')->with($user, $parent)->willReturn(true);
        $aclManager->method('checkField')->willReturnMap([
            [$user, 'Case', Field::NAME, 'read', false],
            [$user, Note::ENTITY_TYPE, Note::FIELD_POST, 'read', true],
        ]);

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
        $this->assertNull($capturedData['parentName']);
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

        $this->createTestableProcessor(withPortalContainer: false)->callProcessNotificationNote($notification);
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

        $this->createTestableProcessor(withPortalContainer: false)->callProcessNotificationNote($notification);
    }

    public function testNotePostBlocksWhenParentStreamDenied(): void
    {
        $user = $this->makeUser('u1');
        $note = $this->createMock(Note::class);
        $note->method('getParentId')->willReturn('c1');
        $note->method('getParentType')->willReturn('Case');
        $note->method('isInternal')->willReturn(false);

        $parent = $this->makeSimpleEntity('Case');

        $this->metadata->method('get')->willReturnCallback(fn (mixed $key) => match ($key) {
            ['scopes', 'Case', 'stream'] => true,
            default => null,
        });

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            ['Case', 'c1', $parent],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->willReturnMap([
            [$user, $note, true],
            [$user, $parent, true],
        ]);
        $aclManager->method('checkEntityStream')->with($user, $parent)->willReturn(false);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->htmlizerFactory->expects($this->never())->method('createForUser');
        $this->sender->expects($this->never())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNotePost($note, $user);
    }

    public function testNoteStatusDoesNotMutateNoteAndChecksSuperParentAndStatusFieldAcl(): void
    {
        $user = $this->makeUser('u1');

        $note = new Note(
            Note::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                    'parentId' => ['type' => Entity::FOREIGN_ID],
                    'parentType' => ['type' => Entity::FOREIGN_TYPE],
                    'superParentId' => ['type' => Entity::FOREIGN_ID],
                    'superParentType' => ['type' => Entity::FOREIGN_TYPE],
                    'superParentName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'data' => ['type' => Entity::JSON_OBJECT],
                    'isInternal' => ['type' => Entity::BOOL],
                    'createdByName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                ],
            ],
            $this->entityManager,
        );

        $originalData = (object) [
            'value' => 'Closed',
            'fields' => ['status', 'secretField'],
            'attributes' => (object) [
                'was' => (object) ['secretField' => 'old'],
                'became' => (object) ['secretField' => 'new'],
            ],
        ];
        $note->set([
            'id' => 'n1',
            'type' => Note::TYPE_UPDATE,
            'parentId' => 'c1',
            'parentType' => 'Case',
            'superParentId' => 'a1',
            'superParentType' => 'Account',
            'data' => $originalData,
            'isInternal' => false,
            'createdByName' => 'Admin',
        ]);

        $parent = $this->makeSimpleEntity('Case', 'Case 1');
        $superParent = $this->makeSimpleEntity('Account', 'Secret Account');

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
            ['scopes', 'Case', 'stream'] => true,
            default => null,
        });

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->willReturnMap([
            [$user, $note, true],
            [$user, $parent, true],
            [$user, $superParent, false],
        ]);
        $aclManager->method('checkEntityStream')->with($user, $parent)->willReturn(true);
        $aclManager->method('checkField')->willReturnMap([
            [$user, 'Case', 'status', 'read', true],
            [$user, 'Case', Field::NAME, 'read', true],
        ]);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        // Simulate NoteAccessControl mutating the passed Note copy.
        $this->noteAccessControl->expects($this->once())
            ->method('apply')
            ->willReturnCallback(function (Note $passedNote): void {
                $d = $passedNote->getData();
                $d->fields = ['status'];
                unset($d->attributes->was->secretField);
                unset($d->attributes->became->secretField);
                $passedNote->setData($d);
            });

        $capturedData = [];
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(
            function ($entity, $tpl, $data) use (&$capturedData) {
                $capturedData = $data;

                return 'rendered';
            }
        );

        $this->htmlizerFactory->expects($this->once())
            ->method('createForUser')
            ->with($user)
            ->willReturn($htmlizer);

        $this->sender->expects($this->once())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNoteStatus($note, $user);

        // Original $note must NOT be mutated!
        $this->assertSame(['status', 'secretField'], $note->getData()->fields);
        $this->assertSame('old', $note->getData()->attributes->was->secretField);
        $this->assertNull($note->get('superParentName'));

        // Unreadable superParentName/Type/Id must all be redacted.
        $this->assertNull($capturedData['superParentName']);
        $this->assertNull($capturedData['superParentType']);
        $this->assertNull($capturedData['superParentId']);
        $this->assertSame('Case 1', $capturedData['parentName']);
    }

    public function testNoteStatusBlockedWhenStatusFieldForbidden(): void
    {
        $user = $this->makeUser('u1');

        $note = $this->createMock(Note::class);
        $note->method('getParentId')->willReturn('c1');
        $note->method('getParentType')->willReturn('Case');
        $note->method('isInternal')->willReturn(false);

        $parent = $this->makeSimpleEntity('Case');

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            ['Case', 'c1', $parent],
        ]);

        $this->metadata->method('get')->willReturnCallback(fn (mixed $key) => match ($key) {
            'scopes.Case.statusField' => 'status',
            ['scopes', 'Case', 'stream'] => true,
            default => null,
        });

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->willReturnMap([
            [$user, $note, true],
            [$user, $parent, true],
        ]);
        $aclManager->method('checkEntityStream')->with($user, $parent)->willReturn(true);
        $aclManager->method('checkField')->with($user, 'Case', 'status')->willReturn(false);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->noteAccessControl->expects($this->never())->method('apply');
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

        $this->metadata->method('get')->willReturnCallback(fn (mixed $key) => match ($key) {
            ['scopes', 'Case', 'stream'] => true,
            default => null,
        });

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Email::ENTITY_TYPE, 'em1', $emailSubject],
            ['Case', 'c1', $parent],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->willReturnMap([
            [$user, $note, true],
            [$user, $parent, true],
            [$user, $emailSubject, false],
        ]);
        $aclManager->method('checkEntityStream')->with($user, $parent)->willReturn(true);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->sender->expects($this->never())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNoteEmailReceived($note, $user);
    }

    public function testNoteEmailReceivedBlocksWhenParentStreamDenied(): void
    {
        $user = $this->makeUser('u1');

        $note = $this->createMock(Note::class);
        $note->method('get')->with('parentId')->willReturn('c1');
        $note->method('getParentType')->willReturn('Case');
        $note->method('isInternal')->willReturn(false);
        $note->method('getData')->willReturn((object) ['emailId' => 'em1']);

        $emailSubject = $this->createMock(Email::class);
        $parent = $this->makeSimpleEntity('Case');

        $this->metadata->method('get')->willReturnCallback(fn (mixed $key) => match ($key) {
            ['scopes', 'Case', 'stream'] => true,
            default => null,
        });

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Email::ENTITY_TYPE, 'em1', $emailSubject],
            ['Case', 'c1', $parent],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->willReturnMap([
            [$user, $note, true],
            [$user, $emailSubject, true],
            [$user, $parent, true],
        ]);
        $aclManager->method('checkEntityStream')->with($user, $parent)->willReturn(false);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->sender->expects($this->never())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNoteEmailReceived($note, $user);
    }

    public function testNoteEmailReceivedEnforcesEmailFromAndSubjectFieldAclAndSanitizesNoteCopy(): void
    {
        $user = $this->makeUser('u1');

        $note = new Note(
            Note::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                    'parentId' => ['type' => Entity::FOREIGN_ID],
                    'parentType' => ['type' => Entity::FOREIGN_TYPE],
                    'parentName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'relatedId' => ['type' => Entity::FOREIGN_ID],
                    'relatedType' => ['type' => Entity::FOREIGN_TYPE],
                    'post' => ['type' => Entity::TEXT],
                    'data' => ['type' => Entity::JSON_OBJECT],
                    'isInternal' => ['type' => Entity::BOOL],
                ],
            ],
            $this->entityManager,
        );
        $note->set([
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

        $this->metadata->method('get')->willReturnCallback(fn (mixed $key) => match ($key) {
            ['scopes', 'Case', 'stream'] => true,
            default => null,
        });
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

        // Contact is fully readable, Email.name is readable, ONLY Email.from & Email.subject are forbidden!
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->willReturnMap([
            [$user, $note, true],
            [$user, $parent, true],
            [$user, $emailSubject, true],
            [$user, $contact, true],
        ]);
        $aclManager->method('checkEntityStream')->with($user, $parent)->willReturn(true);
        $aclManager->method('checkField')->willReturnMap([
            [$user, Email::ENTITY_TYPE, 'from', 'read', false],
            [$user, Email::ENTITY_TYPE, 'fromName', 'read', true],
            [$user, Email::ENTITY_TYPE, 'fromString', 'read', true],
            [$user, Email::ENTITY_TYPE, Field::NAME, 'read', true],
            [$user, Email::ENTITY_TYPE, 'subject', 'read', false],
            [$user, Email::ENTITY_TYPE, 'body', 'read', false],
            [$user, Email::ENTITY_TYPE, 'bodyPlain', 'read', true],
            [$user, Note::ENTITY_TYPE, Note::FIELD_POST, 'read', true],
            [$user, 'Case', Field::NAME, 'read', true],
            [$user, 'Contact', Field::NAME, 'read', true],
        ]);
        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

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

        // 2. Passed entity must be a sanitized clone (never leaks {{data.*}} or {{post}}) without mutating $note.
        $this->assertInstanceOf(Note::class, $renderedEntity);
        $this->assertNotSame($note, $renderedEntity);
        $this->assertFalse(property_exists($renderedEntity->getData(), 'emailName'));
        $this->assertFalse(property_exists($renderedEntity->getData(), 'personEntityName'));
        $this->assertFalse(property_exists($renderedEntity->getData(), 'fromString'));
        $this->assertSame('', $renderedEntity->getPost());
        $this->assertSame('Secret Subject', $note->getData()->emailName);
    }

    public function testUnknownParentOrRelatedTypeSkipsBeforeCheckEntityRead(): void
    {
        $user = $this->makeUser('u1');
        $note = $this->createMock(Note::class);
        $note->method('getParentType')->willReturn('RemovedEntity');
        $note->method('getParentId')->willReturn('p1');
        $note->method('getRelatedType')->willReturn(null);
        $note->method('isInternal')->willReturn(false);

        $this->entityManager->method('hasRepository')->with('RemovedEntity')->willReturn(false);
        $this->userAclManagerProvider->expects($this->never())->method('get');
        $this->sender->expects($this->never())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNotePost($note, $user);
    }

    public function testPortalSiteUrlFiltersActivePortalsAndHandlesNoActivePortal(): void
    {
        $userWithActive = $this->makeUser('p1', isPortal: true);
        $userWithoutActive = $this->makeUser('p2', isPortal: true);

        $activePortal = $this->createMock(Portal::class);
        $activePortal->method('hasId')->willReturn(true);
        $activePortal->method('getId')->willReturn('portal-active');
        $activePortal->method('get')->with('url')->willReturn('https://portal.example.com/');

        $builderActive = $this->createMock(RDBRelationSelectBuilder::class);
        $builderActive->method('order')->willReturnSelf();
        $builderActive->method('find')
            ->willReturn(new EntityCollection([$activePortal], Portal::ENTITY_TYPE));

        $builderEmpty = $this->createMock(RDBRelationSelectBuilder::class);
        $builderEmpty->method('order')->willReturnSelf();
        $builderEmpty->method('find')
            ->willReturn(new EntityCollection([], Portal::ENTITY_TYPE));

        $rel1 = $this->createMock(RDBRelation::class);
        $rel1->expects($this->once())->method('where')->with(['isActive' => true])->willReturn($builderActive);

        $rel2 = $this->createMock(RDBRelation::class);
        $rel2->expects($this->once())->method('where')->with(['isActive' => true])->willReturn($builderEmpty);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getRelation')->willReturnMap([
            [$userWithActive, User::LINK_PORTALS, $rel1],
            [$userWithoutActive, User::LINK_PORTALS, $rel2],
        ]);

        $portalRepo = $this->createMock(PortalRepository::class);
        $portalRepo->expects($this->once())->method('loadUrlField')->with($activePortal);

        $this->entityManager->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepo);
        $this->entityManager->method('getRepository')->with(Portal::ENTITY_TYPE)->willReturn($portalRepo);

        $note = $this->createMock(Note::class);
        $note->method('getParentId')->willReturn(null);
        $note->method('getParentType')->willReturn(null);
        $note->method('isInternal')->willReturn(false);
        $note->method('getPost')->willReturn('Hi');
        $note->method('get')->willReturn('Author');

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->method('checkEntityRead')->willReturn(true);
        $portalAclManager->method('checkField')->willReturn(true);
        $this->portalAclManagerContainer->method('get')->with($activePortal)->willReturn($portalAclManager);

        $this->entityManager->method('getNewEntity')
            ->with(Email::ENTITY_TYPE)
            ->willReturnCallback(fn () => $this->makeEmailStub());

        $urls = [];
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(function ($entity, $tpl, $data) use (&$urls) {
            $urls[] = $data['url'];

            return 'rendered';
        });
        $this->htmlizerFactory->expects($this->once())
            ->method('createForUser')
            ->with($userWithActive, null, $portalAclManager)
            ->willReturn($htmlizer);

        $processor = $this->createTestableProcessor();
        $processor->callProcessNotificationNotePost($note, $userWithActive);
        $processor->callProcessNotificationNotePost($note, $userWithoutActive);

        // Only userWithActive receives the email (subject + body); userWithoutActive is blocked so internal siteUrl never leaks.
        $this->assertCount(2, $urls);
        $this->assertSame('https://portal.example.com/#Notification', $urls[0]);
        $this->assertSame('https://portal.example.com/#Notification', $urls[1]);
    }

    public function testMultiPortalTargetPortalsNoteUsesMatchedPortalAclHtmlizerAndUrl(): void
    {
        $user = $this->makeRealPortalUser('p-multi');

        $portalA = $this->createMock(Portal::class);
        $portalA->method('hasId')->willReturn(true);
        $portalA->method('getId')->willReturn('portal-a');
        $portalA->method('get')->with('url')->willReturn('https://portal-a.example.com/');

        $portalB = $this->createMock(Portal::class);
        $portalB->method('hasId')->willReturn(true);
        $portalB->method('getId')->willReturn('portal-b');
        $portalB->method('get')->with('url')->willReturn('https://portal-b.example.com/');

        $this->config->method('get')->willReturnCallback(fn (string $key, mixed $default = null) => match ($key) {
            'defaultPortalId' => 'portal-a',
            default => $default,
        });

        $builder = $this->createMock(RDBRelationSelectBuilder::class);
        $builder->method('order')->willReturnSelf();
        $builder->method('find')
            ->willReturn(new EntityCollection([$portalA, $portalB], Portal::ENTITY_TYPE));

        $rel = $this->createMock(RDBRelation::class);
        $rel->method('where')->with(['isActive' => true])->willReturn($builder);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getRelation')->with($user, User::LINK_PORTALS)->willReturn($rel);

        $portalRepo = $this->createMock(PortalRepository::class);
        $portalRepo->expects($this->once())->method('loadUrlField')->with($portalB);

        $this->entityManager->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepo);
        $this->entityManager->method('getRepository')->with(Portal::ENTITY_TYPE)->willReturn($portalRepo);
        $this->entityManager->method('getNewEntity')
            ->with(Email::ENTITY_TYPE)
            ->willReturnCallback(fn () => $this->makeEmailStub());

        $note = new Note(
            Note::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                    'targetType' => ['type' => Entity::VARCHAR],
                    'parentId' => ['type' => Entity::FOREIGN_ID],
                    'parentType' => ['type' => Entity::FOREIGN_TYPE],
                    'portalsIds' => [
                        'type' => Entity::JSON_ARRAY,
                        'isLinkMultipleIdList' => true,
                        'relation' => Note::LINK_PORTALS,
                    ],
                    'post' => ['type' => Entity::TEXT],
                    'isInternal' => ['type' => Entity::BOOL],
                    'createdByName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                ],
                'relations' => [
                    Note::LINK_PORTALS => ['type' => Entity::MANY_MANY],
                ],
            ],
            $this->entityManager,
        );
        $note->set([
            'id' => 'n-portal-b',
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => ['portal-b'],
            'post' => 'Secret Portal B Announcement',
            'isInternal' => false,
            'createdByName' => 'Admin',
        ]);

        // Portal A allows Note.post, Portal B FORBIDS Note.post.
        $portalAAclManager = $this->createMock(PortalAclManager::class);
        $portalAAclManager->expects($this->never())->method('checkEntityRead');
        $portalAAclManager->expects($this->never())->method('checkField');

        $seenPortalIdOnCheck = null;
        $portalBAclManager = $this->createMock(PortalAclManager::class);
        $portalBAclManager->expects($this->once())->method('checkEntityRead')
            ->willReturnCallback(function (User $u, Entity $e) use ($user, $note, &$seenPortalIdOnCheck): bool {
                $this->assertSame($user->getId(), $u->getId());
                $this->assertSame($note, $e);
                $seenPortalIdOnCheck = $u->getPortalId();

                return true;
            });
        $portalBAclManager->method('checkField')->willReturnMap([
            [$user, Note::ENTITY_TYPE, Note::FIELD_POST, 'read', false],
        ]);

        $this->portalAclManagerContainer->method('get')->willReturnMap([
            [$portalA, $portalAAclManager],
            [$portalB, $portalBAclManager],
        ]);

        $capturedData = [];
        $renderedEntity = null;
        $htmlizerB = $this->createMock(Htmlizer::class);
        $htmlizerB->method('render')->willReturnCallback(function (Note $entity, $tpl, $data) use (&$capturedData, &$renderedEntity) {
            $renderedEntity = $entity;
            $capturedData = $data;

            return 'rendered';
        });

        $this->htmlizerFactory->expects($this->once())
            ->method('createForUser')
            ->with($user, null, $portalBAclManager)
            ->willReturn($htmlizerB);

        $this->sender->expects($this->once())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNotePost($note, $user);

        $this->assertSame('portal-b', $seenPortalIdOnCheck);
        $this->assertNull($user->getPortalId());
        $this->assertSame('https://portal-b.example.com/#Notification', $capturedData['url']);
        $this->assertSame('', $capturedData['post']);
        $this->assertInstanceOf(Note::class, $renderedEntity);
        $this->assertSame('', $renderedEntity->getPost());
        $this->assertSame('Secret Portal B Announcement', $note->getPost());
    }

    public function testMultiPortalHalfParentedTargetPortalsNoteFiltersToTargetPortalAndBindsPortalId(): void
    {
        $user = $this->makeRealPortalUser('p-half-parent');

        $portalA = $this->createMock(Portal::class);
        $portalA->method('hasId')->willReturn(true);
        $portalA->method('getId')->willReturn('portal-a');
        $portalA->method('get')->with('url')->willReturn('https://portal-a.example.com/');

        $portalB = $this->createMock(Portal::class);
        $portalB->method('hasId')->willReturn(true);
        $portalB->method('getId')->willReturn('portal-b');
        $portalB->method('get')->with('url')->willReturn('https://portal-b.example.com/');

        $this->config->method('get')->willReturnCallback(fn (string $key, mixed $default = null) => match ($key) {
            'defaultPortalId' => 'portal-a',
            default => $default,
        });

        $builder = $this->createMock(RDBRelationSelectBuilder::class);
        $builder->method('order')->willReturnSelf();
        $builder->method('find')
            ->willReturn(new EntityCollection([$portalA, $portalB], Portal::ENTITY_TYPE));

        $rel = $this->createMock(RDBRelation::class);
        $rel->method('where')->with(['isActive' => true])->willReturn($builder);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getRelation')->with($user, User::LINK_PORTALS)->willReturn($rel);

        $portalRepo = $this->createMock(PortalRepository::class);
        $portalRepo->expects($this->once())->method('loadUrlField')->with($portalB);

        $this->entityManager->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepo);
        $this->entityManager->method('getRepository')->with(Portal::ENTITY_TYPE)->willReturn($portalRepo);
        $this->entityManager->method('getNewEntity')
            ->with(Email::ENTITY_TYPE)
            ->willReturnCallback(fn () => $this->makeEmailStub());

        // Half-parented note: parentId set, parentType null, targetType=portals targeting ONLY portal-b.
        $note = new Note(
            Note::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                    'targetType' => ['type' => Entity::VARCHAR],
                    'parentId' => ['type' => Entity::FOREIGN_ID],
                    'parentType' => ['type' => Entity::FOREIGN_TYPE],
                    'portalsIds' => [
                        'type' => Entity::JSON_ARRAY,
                        'isLinkMultipleIdList' => true,
                        'relation' => Note::LINK_PORTALS,
                    ],
                    'post' => ['type' => Entity::TEXT],
                    'isInternal' => ['type' => Entity::BOOL],
                    'createdByName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                ],
                'relations' => [
                    Note::LINK_PORTALS => ['type' => Entity::MANY_MANY],
                ],
            ],
            $this->entityManager,
        );
        $note->set([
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

        // Portal A must NEVER be consulted.
        $portalAAclManager = $this->createMock(PortalAclManager::class);
        $portalAAclManager->expects($this->never())->method('checkEntityRead');

        $seenPortalId = null;
        $portalBAclManager = $this->createMock(PortalAclManager::class);
        $portalBAclManager->expects($this->once())->method('checkEntityRead')
            ->willReturnCallback(function (User $u, Entity $e) use ($user, $note, &$seenPortalId): bool {
                $this->assertSame($user->getId(), $u->getId());
                $this->assertSame($note, $e);
                $seenPortalId = $u->getPortalId();

                return true;
            });
        $portalBAclManager->method('checkField')->willReturn(true);

        $this->portalAclManagerContainer->method('get')->willReturnMap([
            [$portalA, $portalAAclManager],
            [$portalB, $portalBAclManager],
        ]);

        $capturedData = [];
        $htmlizerB = $this->createMock(Htmlizer::class);
        $htmlizerB->method('render')->willReturnCallback(function (Note $entity, $tpl, $data) use (&$capturedData) {
            $capturedData = $data;

            return 'rendered-half';
        });

        $this->htmlizerFactory->expects($this->once())
            ->method('createForUser')
            ->with($user, null, $portalBAclManager)
            ->willReturn($htmlizerB);

        $this->sender->expects($this->once())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNotePost($note, $user);

        $this->assertSame('portal-b', $seenPortalId);
        $this->assertNull($user->getPortalId());
        $this->assertSame('https://portal-b.example.com/#Notification', $capturedData['url']);
    }

    public function testMultiPortalParentedCaseNoteFallsThroughToSecondaryPortalAndCachesHtmlizerPerPortal(): void
    {
        $user = $this->makeRealPortalUser('p-multi-2');

        $portalA = $this->createMock(Portal::class);
        $portalA->method('hasId')->willReturn(true);
        $portalA->method('getId')->willReturn('portal-a');
        $portalA->method('get')->with('url')->willReturn('https://portal-a.example.com/');

        $portalB = $this->createMock(Portal::class);
        $portalB->method('hasId')->willReturn(true);
        $portalB->method('getId')->willReturn('portal-b');
        $portalB->method('get')->with('url')->willReturn('https://portal-b.example.com/');

        $this->config->method('get')->willReturnCallback(fn (string $key, mixed $default = null) => match ($key) {
            'defaultPortalId' => 'portal-a',
            default => $default,
        });

        $builder = $this->createMock(RDBRelationSelectBuilder::class);
        $builder->method('order')->willReturnSelf();
        $builder->method('find')
            ->willReturn(new EntityCollection([$portalA, $portalB], Portal::ENTITY_TYPE));

        $rel = $this->createMock(RDBRelation::class);
        $rel->expects($this->once())->method('where')->with(['isActive' => true])->willReturn($builder);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getRelation')->with($user, User::LINK_PORTALS)->willReturn($rel);

        $portalRepo = $this->createMock(PortalRepository::class);

        $case = $this->makeSimpleEntity('Case', 'Confidential Portal B Case');

        $this->metadata->method('get')->willReturnCallback(fn (mixed $key) => match ($key) {
            ['scopes', 'Case', 'stream'] => true,
            default => null,
        });
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            ['Case', 'c1', $case],
        ]);
        $this->entityManager->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepo);
        $this->entityManager->method('getRepository')->with(Portal::ENTITY_TYPE)->willReturn($portalRepo);
        $this->entityManager->method('getNewEntity')
            ->with(Email::ENTITY_TYPE)
            ->willReturnCallback(fn () => $this->makeEmailStub());

        $caseNote = new Note(
            Note::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                    'parentId' => ['type' => Entity::FOREIGN_ID],
                    'parentType' => ['type' => Entity::FOREIGN_TYPE],
                    'parentName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'post' => ['type' => Entity::TEXT],
                    'isInternal' => ['type' => Entity::BOOL],
                    'createdByName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                ],
            ],
            $this->entityManager,
        );
        $caseNote->set([
            'id' => 'n-case',
            'type' => Note::TYPE_POST,
            'parentId' => 'c1',
            'parentType' => 'Case',
            'parentName' => 'Confidential Portal B Case',
            'post' => 'Case update for Portal B',
            'isInternal' => false,
            'createdByName' => 'Agent',
        ]);

        $portalANote = new Note(
            Note::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                    'targetType' => ['type' => Entity::VARCHAR],
                    'portalsIds' => [
                        'type' => Entity::JSON_ARRAY,
                        'isLinkMultipleIdList' => true,
                        'relation' => Note::LINK_PORTALS,
                    ],
                    'post' => ['type' => Entity::TEXT],
                    'isInternal' => ['type' => Entity::BOOL],
                    'createdByName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                ],
                'relations' => [
                    Note::LINK_PORTALS => ['type' => Entity::MANY_MANY],
                ],
            ],
            $this->entityManager,
        );
        $portalANote->set([
            'id' => 'n-portal-a',
            'type' => Note::TYPE_POST,
            'targetType' => Note::TARGET_PORTALS,
            'portalsIds' => ['portal-a'],
            'post' => 'Portal A Announcement',
            'isInternal' => false,
            'createdByName' => 'Admin',
        ]);

        // Portal A denies Case note, allows Portal A standalone note; receives bound portalId = 'portal-a'.
        $portalAAclManager = $this->createMock(PortalAclManager::class);
        $portalAAclManager->method('checkEntityRead')
            ->willReturnCallback(function (User $u, Entity $e) use ($user, $caseNote, $portalANote): bool {
                $this->assertSame($user->getId(), $u->getId());
                $this->assertSame('portal-a', $u->getPortalId());

                if ($e === $caseNote) {
                    return false;
                }

                if ($e === $portalANote) {
                    return true;
                }

                return false;
            });
        $portalAAclManager->method('checkField')->willReturn(true);

        // Portal B grants Case note (read+stream), forbids Case.name, allows Note.post; receives bound portalId = 'portal-b'.
        $portalBAclManager = $this->createMock(PortalAclManager::class);
        $portalBAclManager->method('checkEntityRead')
            ->willReturnCallback(function (User $u, Entity $e) use ($user, $caseNote, $case): bool {
                $this->assertSame($user->getId(), $u->getId());
                $this->assertSame('portal-b', $u->getPortalId());

                return $e === $caseNote || $e === $case;
            });
        $portalBAclManager->method('checkEntityStream')
            ->willReturnCallback(function (User $u, Entity $e) use ($user, $case): bool {
                $this->assertSame($user->getId(), $u->getId());
                $this->assertSame('portal-b', $u->getPortalId());
                $this->assertSame($case, $e);

                return true;
            });
        $portalBAclManager->method('checkField')->willReturnMap([
            [$user, Note::ENTITY_TYPE, Note::FIELD_POST, 'read', true],
            [$user, 'Case', Field::NAME, 'read', false],
        ]);

        $this->portalAclManagerContainer->method('get')->willReturnMap([
            [$portalA, $portalAAclManager],
            [$portalB, $portalBAclManager],
        ]);

        /** @var list<array<string, mixed>> $capturedPayloads */
        $capturedPayloads = [];
        $htmlizerA = $this->createMock(Htmlizer::class);
        $htmlizerA->method('render')->willReturnCallback(function ($entity, $tpl, $data) use (&$capturedPayloads) {
            $capturedPayloads[] = ['portal' => 'A', 'data' => $data];

            return 'rendered-a';
        });
        $htmlizerB = $this->createMock(Htmlizer::class);
        $htmlizerB->method('render')->willReturnCallback(function ($entity, $tpl, $data) use (&$capturedPayloads) {
            $capturedPayloads[] = ['portal' => 'B', 'data' => $data];

            return 'rendered-b';
        });

        // Distinct Htmlizer created per (user, portal) pair.
        $this->htmlizerFactory->expects($this->exactly(2))
            ->method('createForUser')
            ->willReturnCallback(function (User $u, $params, ?AclManager $am) use ($user, $portalAAclManager, $portalBAclManager, $htmlizerA, $htmlizerB): Htmlizer {
                $this->assertSame($user, $u);
                $this->assertNull($params);

                if ($am === $portalAAclManager) {
                    return $htmlizerA;
                }

                $this->assertSame($portalBAclManager, $am);

                return $htmlizerB;
            });

        $this->sender->expects($this->exactly(2))->method('send');

        $processor = $this->createTestableProcessor();
        $processor->callProcessNotificationNotePost($portalANote, $user);
        $processor->callProcessNotificationNotePost($caseNote, $user);

        // First 2 renders (subject+body) used Portal A; next 2 renders used Portal B with Portal B URL & Case.name redacted.
        $this->assertCount(4, $capturedPayloads);
        $this->assertSame('A', $capturedPayloads[0]['portal']);
        $this->assertSame('https://portal-a.example.com/#Notification', $capturedPayloads[0]['data']['url']);
        $this->assertSame('B', $capturedPayloads[2]['portal']);
        $this->assertSame('https://portal-b.example.com/#Case/view/c1', $capturedPayloads[2]['data']['url']);
        $this->assertNull($capturedPayloads[2]['data']['parentName']);
        $this->assertStringContainsString('Case update for Portal B', (string) $capturedPayloads[2]['data']['post']);
    }

    public function testSanitizesSuperParentAndRelatedNameAcrossAllFourNotificationMethods(): void
    {
        $user = $this->makeUser('u1');
        $prefs = $this->makePreferences();

        $case = $this->makeSimpleEntity('Case', 'Visible Case');
        $secretAccount = $this->makeSimpleEntity('Account', 'Secret SuperParent Account');
        $emailSubject = $this->makeSimpleEntity(Email::ENTITY_TYPE, 'Secret Email Subject');

        $noteDefs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'type' => ['type' => Entity::VARCHAR],
                'parentId' => ['type' => Entity::FOREIGN_ID],
                'parentType' => ['type' => Entity::FOREIGN_TYPE],
                'parentName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'superParentId' => ['type' => Entity::FOREIGN_ID],
                'superParentType' => ['type' => Entity::FOREIGN_TYPE],
                'superParentName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'relatedId' => ['type' => Entity::FOREIGN_ID],
                'relatedType' => ['type' => Entity::FOREIGN_TYPE],
                'relatedName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                'post' => ['type' => Entity::TEXT],
                'data' => ['type' => Entity::JSON_OBJECT],
                'isInternal' => ['type' => Entity::BOOL],
                'createdByName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
            ],
        ];

        $baseNoteData = [
            'id' => 'n-sanitize',
            'type' => Note::TYPE_POST,
            'parentId' => 'c1',
            'parentType' => 'Case',
            'parentName' => 'Visible Case',
            'superParentId' => 'acc-secret',
            'superParentType' => 'Account',
            'superParentName' => 'Secret SuperParent Account',
            'relatedId' => 'em1',
            'relatedType' => Email::ENTITY_TYPE,
            'relatedName' => 'Secret Email Subject',
            'post' => 'Hello @u1',
            'data' => (object) [
                'value' => 'Closed',
                'emailId' => 'em1',
                'emailName' => 'Secret Email Subject',
            ],
            'isInternal' => false,
            'createdByName' => 'Author',
        ];

        $note = new Note(Note::ENTITY_TYPE, $noteDefs, $this->entityManager);
        $note->set($baseNoteData);

        $notification = $this->makeNotification('u1', 'n-sanitize');

        $this->metadata->method('get')->willReturnCallback(fn (mixed $key) => match ($key) {
            ['scopes', 'Case', 'stream'] => true,
            'scopes.Case.statusField' => 'status',
            default => null,
        });

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'u1', $user],
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
            [Note::ENTITY_TYPE, 'n-sanitize', $note],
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

        // Account (superParent) read is DENIED; Email.name is allowed, Email.subject is DENIED (so relatedName must be cleared).
        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->willReturnMap([
            [$user, $note, true],
            [$user, $case, true],
            [$user, $emailSubject, true],
            [$user, $secretAccount, false],
        ]);
        $aclManager->method('checkEntityStream')->with($user, $case)->willReturn(true);
        $aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => !($scope === Email::ENTITY_TYPE && $field === 'subject')
        );
        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        /** @var list<Note> $renderedCopies */
        $renderedCopies = [];
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(function (Note $entity) use (&$renderedCopies): string {
            $renderedCopies[] = $entity;

            return 'rendered';
        });
        $this->htmlizerFactory->method('createForUser')->with($user)->willReturn($htmlizer);

        $processor = $this->createTestableProcessor();
        $processor->callProcessNotificationMentionInPost($notification);
        $processor->callProcessNotificationNotePost($note, $user);
        $processor->callProcessNotificationNoteStatus($note, $user);
        $processor->callProcessNotificationNoteEmailReceived($note, $user);

        // 4 methods x 2 renders (subject + body) = 8 rendered Note clones.
        $this->assertCount(8, $renderedCopies);

        foreach ($renderedCopies as $copy) {
            $this->assertNotSame($note, $copy);
            $this->assertNull($copy->getSuperParentType());
            $this->assertNull($copy->getSuperParentId());
            $this->assertNull($copy->get('superParentName'));
            $this->assertNull($copy->get('relatedName'));
        }

        // Original $note must remain untouched.
        $this->assertSame('Account', $note->getSuperParentType());
        $this->assertSame('acc-secret', $note->getSuperParentId());
        $this->assertSame('Secret SuperParent Account', $note->get('superParentName'));
        $this->assertSame('Secret Email Subject', $note->get('relatedName'));
    }

    public function testNoteEmailReceivedFallsBackToFromStringOnlyWhenPersonDeleted(): void
    {
        $user = $this->makeUser('u1');
        $parent = $this->makeSimpleEntity('Case', 'Support Case');
        $emailSubject = $this->makeSimpleEntity(Email::ENTITY_TYPE, 'Customer Inquiry');
        $liveForbiddenPerson = $this->makeSimpleEntity('Contact', 'Secret Contact');

        $noteDeletedPerson = new Note(
            Note::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                    'parentId' => ['type' => Entity::FOREIGN_ID],
                    'parentType' => ['type' => Entity::FOREIGN_TYPE],
                    'data' => ['type' => Entity::JSON_OBJECT],
                    'post' => ['type' => Entity::TEXT],
                ],
            ],
            $this->entityManager,
        );
        $noteDeletedPerson->set([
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

        $noteLiveForbiddenPerson = clone $noteDeletedPerson;
        $noteLiveForbiddenPerson->set([
            'id' => 'n-live-forbidden',
            'data' => (object) [
                'emailId' => 'em-1',
                'emailName' => 'Customer Inquiry',
                'personEntityType' => 'Contact',
                'personEntityId' => 'live-contact-1',
                'personEntityName' => 'Secret Contact',
                'fromString' => 'secret@example.org',
            ],
        ]);

        $this->metadata->method('get')->willReturnCallback(fn (mixed $key) => match ($key) {
            ['scopes', 'Case', 'stream'] => true,
            default => null,
        });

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

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->willReturnMap([
            [$user, $noteDeletedPerson, true],
            [$user, $noteLiveForbiddenPerson, true],
            [$user, $parent, true],
            [$user, $emailSubject, true],
            [$user, $liveForbiddenPerson, false],
        ]);
        $aclManager->method('checkEntityStream')->with($user, $parent)->willReturn(true);
        $aclManager->method('checkField')->willReturn(true);
        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        /** @var list<string> $capturedFromNames */
        $capturedFromNames = [];
        /** @var list<\stdClass> $capturedNoteData */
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
        $processor->callProcessNotificationNoteEmailReceived($noteDeletedPerson, $user);
        $processor->callProcessNotificationNoteEmailReceived($noteLiveForbiddenPerson, $user);

        // Deleted person falls back to fromString (subject + body); live unreadable person stays empty (fail closed).
        $this->assertSame(['former@example.org', 'former@example.org', '', ''], $capturedFromNames);
        $this->assertCount(4, $capturedNoteData);

        // Even when falling back to fromString on a deleted person, unverified personEntity* fields MUST be scrubbed on $noteCopy.
        $this->assertFalse(property_exists($capturedNoteData[0], 'personEntityName'));
        $this->assertFalse(property_exists($capturedNoteData[0], 'personEntityType'));
        $this->assertFalse(property_exists($capturedNoteData[0], 'personEntityId'));
        $this->assertSame('former@example.org', $capturedNoteData[0]->fromString ?? null);

        // Live unreadable person: personEntity* AND fromString scrubbed.
        $this->assertFalse(property_exists($capturedNoteData[2], 'personEntityName'));
        $this->assertFalse(property_exists($capturedNoteData[2], 'personEntityType'));
        $this->assertFalse(property_exists($capturedNoteData[2], 'personEntityId'));
        $this->assertFalse(property_exists($capturedNoteData[2], 'fromString'));
    }

    public function testSanitizePortalUpdateNoteRedactsForbiddenAttributesLinkNamesAndCreatedByFields(): void
    {
        $user = $this->makeRealPortalUser('p-upd-sanitize');
        $staffAuthor = $this->makeSimpleEntity(User::ENTITY_TYPE, 'Internal Staff Name');
        $allowedContact = $this->makeSimpleEntity('Contact', 'Visible Contact');
        $hiddenContact = $this->makeSimpleEntity('Contact', 'Hidden Contact');
        $case = $this->makeSimpleEntity('Case', 'Visible Case');

        $portal = $this->createMock(Portal::class);
        $portal->method('hasId')->willReturn(true);
        $portal->method('getId')->willReturn('portal-upd');
        $portal->method('get')->with('url')->willReturn('https://portal-upd.example.com/');

        $builder = $this->createMock(RDBRelationSelectBuilder::class);
        $builder->method('order')->willReturnSelf();
        $builder->method('find')
            ->willReturn(new EntityCollection([$portal], Portal::ENTITY_TYPE));

        $rel = $this->createMock(RDBRelation::class);
        $rel->method('where')->with(['isActive' => true])->willReturn($builder);

        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getRelation')->with($user, User::LINK_PORTALS)->willReturn($rel);

        $portalRepo = $this->createMock(PortalRepository::class);

        $this->metadata->method('get')->willReturnCallback(fn (mixed $key) => match ($key) {
            'scopes.Case.statusField' => 'status',
            ['scopes', 'Case', 'stream'] => true,
            ['entityDefs', 'Case', 'links'] => [
                'contacts' => ['type' => 'hasMany', 'entity' => 'Contact'],
                'account' => ['type' => 'belongsTo', 'entity' => 'Account'],
            ],
            default => null,
        });

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            ['Case', 'c-upd', $case],
            [User::ENTITY_TYPE, 'staff-1', $staffAuthor],
            ['Contact', 'ct-ok', $allowedContact],
            ['Contact', 'ct-no', $hiddenContact],
        ]);
        $this->entityManager->method('getRDBRepository')->with(User::ENTITY_TYPE)->willReturn($userRepo);
        $this->entityManager->method('getRepository')->with(Portal::ENTITY_TYPE)->willReturn($portalRepo);
        $emailRepo = $this->createMock(RDBRepository::class);
        $emailRepo->method('getNew')->willReturnCallback(fn () => $this->makeEmailStub());
        $this->entityManager->method('getRDBRepositoryByClass')->with(Email::class)->willReturn($emailRepo);

        $note = new Note(
            Note::ENTITY_TYPE,
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'type' => ['type' => Entity::VARCHAR],
                    'parentId' => ['type' => Entity::FOREIGN_ID],
                    'parentType' => ['type' => Entity::FOREIGN_TYPE],
                    'parentName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'data' => ['type' => Entity::JSON_OBJECT],
                    'isInternal' => ['type' => Entity::BOOL],
                    'createdById' => ['type' => Entity::FOREIGN_ID],
                    'createdByName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'createdByGender' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                ],
            ],
            $this->entityManager,
        );
        $note->set([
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
                'fields' => ['status', 'secretField', 'contacts', 'account'],
                'attributes' => (object) [
                    'was' => (object) [
                        'status' => 'New',
                        'secretField' => 'Old Secret',
                        'accountId' => 'acc-1',
                        'accountName' => 'Hidden Account',
                        'contactsNames' => (object) [
                            'ct-ok' => 'Visible Contact',
                            'ct-no' => 'Hidden Contact',
                        ],
                    ],
                    'became' => (object) [
                        'status' => 'Closed',
                        'secretField' => 'New Secret',
                        'accountId' => 'acc-2',
                        'accountName' => 'Hidden Account 2',
                        'contactsNames' => (object) [
                            'ct-ok' => 'Visible Contact',
                            'ct-no' => 'Hidden Contact',
                        ],
                    ],
                ],
            ],
        ]);

        $portalAclManager = $this->createMock(PortalAclManager::class);
        $portalAclManager->method('checkEntityRead')->willReturnCallback(
            function (User $u, Entity $e) use ($note, $case, $allowedContact): bool {
                return $e === $note || $e === $case || $e === $allowedContact;
            }
        );
        $portalAclManager->method('checkEntityStream')->willReturn(true);
        $portalAclManager->method('tryCheck')->willReturnCallback(
            fn (User $u, string|Entity $subject, ?string $action = null): bool => $subject === 'Contact'
        );
        $portalAclManager->method('checkField')->willReturnCallback(
            fn (User $u, string $scope, string $field): bool => match ([$scope, $field]) {
                ['Case', 'status'] => true,
                ['Case', Field::NAME] => true,
                ['Contact', Field::NAME] => true,
                [User::ENTITY_TYPE, 'gender'] => false,
                default => false,
            }
        );
        $portalAclManager->method('getScopeForbiddenFieldList')->with($user, 'Case')->willReturn(['secretField']);
        $portalAclManager->method('getScopeForbiddenAttributeList')->with($user, 'Case')->willReturn(['secretField']);

        $this->portalAclManagerContainer->method('get')->with($portal)->willReturn($portalAclManager);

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
            ->with($user, null, $portalAclManager)
            ->willReturn($htmlizer);

        $this->sender->expects($this->once())->method('send');

        $this->createTestableProcessor()->callProcessNotificationNoteStatus($note, $user);

        $this->assertInstanceOf(Note::class, $renderedNote);
        $this->assertNull($renderedNote->get('createdByName'));
        $this->assertNull($renderedNote->get('createdByGender'));
        $this->assertNull($capturedData['userName']);

        $renderedData = $renderedNote->getData();
        $this->assertNotContains('secretField', $renderedData->fields);
        $this->assertContains('status', $renderedData->fields);
        $this->assertFalse(property_exists($renderedData->attributes->was, 'secretField'));
        $this->assertFalse(property_exists($renderedData->attributes->became, 'secretField'));
        $this->assertFalse(property_exists($renderedData->attributes->was, 'accountName'));
        $this->assertFalse(property_exists($renderedData->attributes->became, 'accountName'));
        $this->assertSame('Visible Contact', $renderedData->attributes->was->contactsNames->{'ct-ok'} ?? null);
        $this->assertFalse(property_exists($renderedData->attributes->was->contactsNames, 'ct-no'));
        $this->assertSame('Visible Contact', $renderedData->attributes->became->contactsNames->{'ct-ok'} ?? null);
        $this->assertFalse(property_exists($renderedData->attributes->became->contactsNames, 'ct-no'));

        // Original Note entity must remain unmutated.
        $this->assertSame('Internal Staff Name', $note->get('createdByName'));
        $this->assertSame('Male', $note->get('createdByGender'));
        $this->assertSame('New Secret', $note->getData()->attributes->became->secretField);
        $this->assertSame('Hidden Contact', $note->getData()->attributes->became->contactsNames->{'ct-no'});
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
