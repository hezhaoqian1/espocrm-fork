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
use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\AclManager;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\Acl\UserAclManagerProvider;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\Email;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\EntityManager;
use Espo\Tools\EmailNotification\AssignmentProcessor;
use Espo\Tools\EmailNotification\AssignmentProcessorData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AssignmentProcessorTest extends TestCase
{
    private EntityManager&MockObject $entityManager;
    private HtmlizerFactory&MockObject $htmlizerFactory;
    private EmailSender&MockObject $emailSender;
    private Config&MockObject $config;
    private TemplateFileManager&MockObject $templateFileManager;
    private Metadata&MockObject $metadata;
    private Language&MockObject $language;
    private Log&MockObject $log;
    private UserAclManagerProvider&MockObject $userAclManagerProvider;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManager::class);
        $this->htmlizerFactory = $this->createMock(HtmlizerFactory::class);
        $this->emailSender = $this->createMock(EmailSender::class);
        $this->config = $this->createMock(Config::class);
        $this->templateFileManager = $this->createMock(TemplateFileManager::class);
        $this->metadata = $this->createMock(Metadata::class);
        $this->language = $this->createMock(Language::class);
        $this->log = $this->createMock(Log::class);
        $this->userAclManagerProvider = $this->createMock(UserAclManagerProvider::class);

        $this->config->method('get')->willReturnCallback(fn (string $key) => match ($key) {
            'siteUrl' => 'https://crm.example.com',
            default => null,
        });

        $this->language->method('translateLabel')->willReturn('Task');
        $this->templateFileManager->method('getTemplate')->willReturn('{{name}}');
    }

    private function createProcessor(): AssignmentProcessor
    {
        return new AssignmentProcessor(
            $this->entityManager,
            $this->htmlizerFactory,
            $this->emailSender,
            $this->config,
            $this->templateFileManager,
            $this->metadata,
            $this->language,
            $this->log,
            $this->userAclManagerProvider,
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
        $user->method('get')->willReturnCallback(fn (string $attr) => match ($attr) {
            'emailAddress' => $email,
            Field::NAME => 'User ' . $id,
            default => null,
        });

        return $user;
    }

    private function makePreferences(bool $receive = true): Preferences&MockObject
    {
        $prefs = $this->createMock(Preferences::class);
        $prefs->method('get')->willReturnCallback(fn (string $attr) => match ($attr) {
            'receiveAssignmentEmailNotifications' => $receive,
            'assignmentEmailNotificationsIgnoreEntityTypeList' => [],
            default => null,
        });

        return $prefs;
    }

    private function makeData(string $userId = 'u1', string $entityId = 'e1', string $entityType = 'Task'): AssignmentProcessorData
    {
        return AssignmentProcessorData::create()
            ->withUserId($userId)
            ->withAssignerUserId('assigner-1')
            ->withEntityId($entityId)
            ->withEntityType($entityType);
    }

    /**
     * @return array<string, array{bool, bool, bool, bool}>
     */
    public static function ineligibleUsersProvider(): array
    {
        return [
            'inactive' => [false, false, false, false],
            'portal' => [true, true, false, false],
            'system' => [true, false, true, false],
            'api' => [true, false, false, true],
        ];
    }

    #[DataProvider('ineligibleUsersProvider')]
    public function testBlocksIneligibleUsers(
        bool $isActive,
        bool $isPortal,
        bool $isSystem,
        bool $isApi,
    ): void {
        $user = $this->makeUser('u1', $isActive, $isPortal, $isSystem, $isApi);

        $this->entityManager->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'u1', $user],
        ]);

        $this->emailSender->expects($this->never())->method('send');
        $this->userAclManagerProvider->expects($this->never())->method('get');

        $this->createProcessor()->process($this->makeData());
    }

    public function testBlocksWhenEntityReadDenied(): void
    {
        $user = $this->makeUser('u1');
        $assigner = $this->makeUser('assigner-1');
        $prefs = $this->makePreferences();

        $entity = new Entity('Task', ['attributes' => ['id' => ['type' => Entity::ID]]], $this->entityManager);
        $entity->set('id', 'e1');

        $this->entityManager->method('hasRepository')->with('Task')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'u1', $user],
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
            [User::ENTITY_TYPE, 'assigner-1', $assigner],
            ['Task', 'e1', $entity],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('checkEntityRead')
            ->with($user, $entity)
            ->willReturn(false);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->emailSender->expects($this->never())->method('send');

        $this->createProcessor()->process($this->makeData());
    }

    public function testCatchesNotAvailableCleanly(): void
    {
        $user = $this->makeUser('u1');
        $assigner = $this->makeUser('assigner-1');
        $prefs = $this->makePreferences();
        $entity = new Entity('Task', ['attributes' => ['id' => ['type' => Entity::ID]]], $this->entityManager);
        $entity->set('id', 'e1');

        $this->entityManager->method('hasRepository')->with('Task')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'u1', $user],
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
            [User::ENTITY_TYPE, 'assigner-1', $assigner],
            ['Task', 'e1', $entity],
        ]);

        $this->userAclManagerProvider->method('get')
            ->with($user)
            ->willThrowException(new NotAvailable('No ACL'));

        $this->emailSender->expects($this->never())->method('send');

        $this->createProcessor()->process($this->makeData());
    }

    public function testBlocksStaleAssignedUsersLinkMultiple(): void
    {
        $user = $this->makeUser('u1');
        $assigner = $this->makeUser('assigner-1');
        $prefs = $this->makePreferences();

        $entity = new Entity(
            'Document',
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'assignedUsersIds' => [
                        'type' => Entity::JSON_ARRAY,
                        'isLinkMultipleIdList' => true,
                        'relation' => Field::ASSIGNED_USERS,
                        'notStorable' => true,
                    ],
                ],
                'relations' => [
                    Field::ASSIGNED_USERS => [
                        'type' => Entity::MANY_MANY,
                        'entity' => User::ENTITY_TYPE,
                    ],
                ],
            ],
            $this->entityManager,
        );
        $entity->set('id', 'e1');
        $entity->set('assignedUsersIds', ['u2', 'u3']);

        $this->entityManager->method('hasRepository')->with('Document')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'u1', $user],
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
            [User::ENTITY_TYPE, 'assigner-1', $assigner],
            ['Document', 'e1', $entity],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->with($user, $entity)->willReturn(true);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->emailSender->expects($this->never())->method('send');

        $this->createProcessor()->process($this->makeData('u1', 'e1', 'Document'));
    }

    public function testLoadParentNameFieldsEnforcesParentReadAndNameFieldAclAndUsesCreateForUser(): void
    {
        $user = $this->makeUser('u1');
        $assigner = $this->makeUser('assigner-1');
        $prefs = $this->makePreferences();

        $parentDenied = new Entity('Account', ['attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]]], $this->entityManager);
        $parentDenied->set(['id' => 'acc-1', 'name' => 'Secret Account']);

        $parentNameForbidden = new Entity('Opportunity', ['attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]]], $this->entityManager);
        $parentNameForbidden->set(['id' => 'opp-1', 'name' => 'Hidden Name Opportunity']);

        $parentAllowed = new Entity('Case', ['attributes' => ['id' => ['type' => Entity::ID], 'name' => ['type' => Entity::VARCHAR]]], $this->entityManager);
        $parentAllowed->set(['id' => 'case-1', 'name' => 'Visible Case']);

        $entity = new Entity(
            'Task',
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'assignedUsersIds' => [
                        'type' => Entity::JSON_ARRAY,
                        'isLinkMultipleIdList' => true,
                        'relation' => Field::ASSIGNED_USERS,
                        'notStorable' => true,
                    ],
                    'parentId' => ['type' => Entity::FOREIGN_ID],
                    'parentType' => ['type' => Entity::FOREIGN_TYPE],
                    'parentName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'otherParentId' => ['type' => Entity::FOREIGN_ID],
                    'otherParentType' => ['type' => Entity::FOREIGN_TYPE],
                    'otherParentName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'visibleParentId' => ['type' => Entity::FOREIGN_ID],
                    'visibleParentType' => ['type' => Entity::FOREIGN_TYPE],
                    'visibleParentName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                ],
                'relations' => [
                    Field::ASSIGNED_USERS => [
                        'type' => Entity::MANY_MANY,
                        'entity' => User::ENTITY_TYPE,
                    ],
                ],
            ],
            $this->entityManager,
        );
        $entity->set([
            'id' => 'e1',
            'name' => 'Task 1',
            'assignedUsersIds' => ['u1'],
            'parentId' => 'acc-1',
            'parentType' => 'Account',
            'parentName' => 'Prepopulated Secret',
            'otherParentId' => 'opp-1',
            'otherParentType' => 'Opportunity',
            'otherParentName' => 'Prepopulated Hidden',
            'visibleParentId' => 'case-1',
            'visibleParentType' => 'Case',
        ]);

        $this->metadata->method('get')
            ->with(['entityDefs', 'Task', 'fields'], [])
            ->willReturn([
                'parent' => ['type' => FieldType::LINK_PARENT],
                'otherParent' => ['type' => FieldType::LINK_PARENT],
                'visibleParent' => ['type' => FieldType::LINK_PARENT],
            ]);

        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'u1', $user],
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
            [User::ENTITY_TYPE, 'assigner-1', $assigner],
            ['Task', 'e1', $entity],
            ['Account', 'acc-1', $parentDenied],
            ['Opportunity', 'opp-1', $parentNameForbidden],
            ['Case', 'case-1', $parentAllowed],
        ]);

        $email = $this->createMock(Email::class);
        $this->entityManager->method('getNewEntity')->with(Email::ENTITY_TYPE)->willReturn($email);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->willReturnMap([
            [$user, $entity, true],
            [$user, $parentDenied, false],
            [$user, $parentNameForbidden, true],
            [$user, $parentAllowed, true],
        ]);
        $aclManager->method('checkField')->willReturnMap([
            [$user, 'Task', 'parent', 'read', true],
            [$user, 'Task', 'otherParent', 'read', true],
            [$user, 'Task', 'visibleParent', 'read', true],
            [$user, 'Opportunity', Field::NAME, 'read', false],
            [$user, 'Case', Field::NAME, 'read', true],
        ]);

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturn('rendered');

        $this->htmlizerFactory->expects($this->never())->method('create');
        $this->htmlizerFactory->expects($this->once())
            ->method('createForUser')
            ->with($user)
            ->willReturn($htmlizer);

        $this->emailSender->expects($this->once())->method('send')->with($email);

        $this->createProcessor()->process($this->makeData());

        $this->assertNull($entity->get('parentName'));
        $this->assertNull($entity->get('otherParentName'));
        $this->assertSame('Visible Case', $entity->get('visibleParentName'));
    }

    public function testSkipsUnknownEntityTypeWithoutCrashing(): void
    {
        $user = $this->makeUser('u1');
        $prefs = $this->makePreferences();

        $this->entityManager->method('hasRepository')->with('RemovedCustomEntity')->willReturn(false);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'u1', $user],
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
        ]);
        $this->userAclManagerProvider->expects($this->never())->method('get');
        $this->emailSender->expects($this->never())->method('send');

        $this->createProcessor()->process($this->makeData('u1', 'e1', 'RemovedCustomEntity'));
    }

    public function testBlocksWhenCheckEntityReadThrowsNotImplemented(): void
    {
        $user = $this->makeUser('u1');
        $assigner = $this->makeUser('assigner-1');
        $prefs = $this->makePreferences();
        $entity = new Entity('Task', ['attributes' => ['id' => ['type' => Entity::ID]]], $this->entityManager);
        $entity->set('id', 'e1');

        $this->entityManager->method('hasRepository')->with('Task')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'u1', $user],
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
            [User::ENTITY_TYPE, 'assigner-1', $assigner],
            ['Task', 'e1', $entity],
        ]);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->expects($this->once())
            ->method('checkEntityRead')
            ->with($user, $entity)
            ->willThrowException(new NotImplemented('Not implemented.'));

        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);
        $this->emailSender->expects($this->never())->method('send');

        $this->createProcessor()->process($this->makeData());
    }

    public function testLoadParentNameFieldsClearsWhenChildLinkFieldForbiddenOrParentRepoMissing(): void
    {
        $user = $this->makeUser('u1');
        $assigner = $this->makeUser('assigner-1');
        $prefs = $this->makePreferences();

        $entity = new Entity(
            'Task',
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'name' => ['type' => Entity::VARCHAR],
                    'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                    'parentId' => ['type' => Entity::FOREIGN_ID],
                    'parentType' => ['type' => Entity::FOREIGN_TYPE],
                    'parentName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                    'removedParentId' => ['type' => Entity::FOREIGN_ID],
                    'removedParentType' => ['type' => Entity::FOREIGN_TYPE],
                    'removedParentName' => ['type' => Entity::VARCHAR, 'notStorable' => true],
                ],
            ],
            $this->entityManager,
        );
        $entity->set([
            'id' => 'e1',
            'name' => 'Task 1',
            'assignedUserId' => 'u1',
            'parentId' => 'acc-1',
            'parentType' => 'Account',
            'parentName' => 'Prepopulated Secret',
            'removedParentId' => 'rem-1',
            'removedParentType' => 'RemovedParentEntity',
            'removedParentName' => 'Prepopulated Removed',
        ]);

        $this->metadata->method('get')
            ->with(['entityDefs', 'Task', 'fields'], [])
            ->willReturn([
                'parent' => ['type' => FieldType::LINK_PARENT],
                'removedParent' => ['type' => FieldType::LINK_PARENT],
            ]);

        $this->entityManager->method('hasRepository')->willReturnMap([
            ['Task', true],
            ['Account', true],
            ['RemovedParentEntity', false],
        ]);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'u1', $user],
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
            [User::ENTITY_TYPE, 'assigner-1', $assigner],
            ['Task', 'e1', $entity],
        ]);

        $email = $this->createMock(Email::class);
        $this->entityManager->method('getNewEntity')->with(Email::ENTITY_TYPE)->willReturn($email);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->with($user, $entity)->willReturn(true);
        $aclManager->method('checkField')->willReturnMap([
            [$user, 'Task', 'parent', 'read', false],
            [$user, 'Task', 'removedParent', 'read', true],
        ]);
        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturn('rendered');
        $this->htmlizerFactory->method('createForUser')->with($user)->willReturn($htmlizer);
        $this->emailSender->expects($this->once())->method('send')->with($email);

        $this->createProcessor()->process($this->makeData());

        $this->assertNull($entity->get('parentName'));
        $this->assertNull($entity->get('removedParentName'));
    }

    public function testAllowsDirectAssignedUserIdEvenWhenAssignedUsersHasOtherUsersAndBlocksWhenNeitherMatches(): void
    {
        $user = $this->makeUser('u1');
        $assigner = $this->makeUser('assigner-1');
        $prefs = $this->makePreferences();

        $defs = [
            'attributes' => [
                'id' => ['type' => Entity::ID],
                'name' => ['type' => Entity::VARCHAR],
                'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                'assignedUsersIds' => [
                    'type' => Entity::JSON_ARRAY,
                    'isLinkMultipleIdList' => true,
                    'relation' => Field::ASSIGNED_USERS,
                ],
            ],
            'relations' => [
                Field::ASSIGNED_USERS => ['type' => Entity::MANY_MANY],
            ],
        ];

        $directMatchWithOtherMulti = new Entity(Email::ENTITY_TYPE, $defs, $this->entityManager);
        $directMatchWithOtherMulti->set([
            'id' => 'e-direct-match',
            'name' => 'Direct Assigned Email',
            'assignedUserId' => 'u1',
            'assignedUsersIds' => ['u2'],
        ]);

        $multiMatchEntity = new Entity(Email::ENTITY_TYPE, $defs, $this->entityManager);
        $multiMatchEntity->set([
            'id' => 'e-multi-match',
            'name' => 'Multi Assigned Email',
            'assignedUserId' => 'u2',
            'assignedUsersIds' => ['u1'],
        ]);

        $neitherMatchEntity = new Entity(Email::ENTITY_TYPE, $defs, $this->entityManager);
        $neitherMatchEntity->set([
            'id' => 'e-neither-match',
            'name' => 'Stale Email',
            'assignedUserId' => 'u2',
            'assignedUsersIds' => ['u3'],
        ]);

        $this->metadata->method('get')->with(['entityDefs', Email::ENTITY_TYPE, 'fields'], [])->willReturn([]);
        $this->entityManager->method('hasRepository')->with(Email::ENTITY_TYPE)->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [User::ENTITY_TYPE, 'u1', $user],
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
            [User::ENTITY_TYPE, 'assigner-1', $assigner],
            [Email::ENTITY_TYPE, 'e-direct-match', $directMatchWithOtherMulti],
            [Email::ENTITY_TYPE, 'e-multi-match', $multiMatchEntity],
            [Email::ENTITY_TYPE, 'e-neither-match', $neitherMatchEntity],
        ]);

        $email = $this->createMock(Email::class);
        $this->entityManager->method('getNewEntity')->with(Email::ENTITY_TYPE)->willReturn($email);

        $aclManager = $this->createMock(AclManager::class);
        $aclManager->method('checkEntityRead')->willReturn(true);
        $this->userAclManagerProvider->method('get')->with($user)->willReturn($aclManager);

        /** @var list<string> $renderedEntityIds */
        $renderedEntityIds = [];
        $htmlizer = $this->createMock(Htmlizer::class);
        $htmlizer->method('render')->willReturnCallback(function (Entity $e) use (&$renderedEntityIds): string {
            $renderedEntityIds[] = $e->getId();

            return 'rendered';
        });
        $this->htmlizerFactory->method('createForUser')->with($user)->willReturn($htmlizer);

        $this->emailSender->expects($this->exactly(2))->method('send')->with($email);

        $processor = $this->createProcessor();
        $processor->process($this->makeData('u1', 'e-neither-match', Email::ENTITY_TYPE));
        $processor->process($this->makeData('u1', 'e-direct-match', Email::ENTITY_TYPE));
        $processor->process($this->makeData('u1', 'e-multi-match', Email::ENTITY_TYPE));

        $this->assertSame(
            ['e-direct-match', 'e-direct-match', 'e-multi-match', 'e-multi-match'],
            $renderedEntityIds,
        );
    }
}
