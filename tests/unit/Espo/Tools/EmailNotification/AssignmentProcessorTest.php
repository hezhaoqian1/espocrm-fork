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

use Espo\Core\Acl\Exceptions\NotImplemented;
use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\Htmlizer\Htmlizer;
use Espo\Core\Htmlizer\HtmlizerFactory;
use Espo\Core\Mail\EmailSender;
use Espo\Core\Name\Field;
use Espo\Core\ORM\Entity;
use Espo\Core\ORM\Type\FieldType;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Language;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\TemplateFileManager;
use Espo\Entities\Email;
use Espo\Entities\Preferences;
use Espo\Entities\User;
use Espo\ORM\Defs\Defs;
use Espo\ORM\Defs\EntityDefs;
use Espo\ORM\EntityManager;
use Espo\ORM\Name\Attribute;
use Espo\ORM\Repository\RDBRelation;
use Espo\ORM\Repository\RDBRepository;
use Espo\ORM\Repository\RDBSelectBuilder;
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
    private AclManager&MockObject $aclManager;
    private LanguageFactory&MockObject $languageFactory;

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
        $this->aclManager = $this->createMock(AclManager::class);
        $this->languageFactory = $this->createMock(LanguageFactory::class);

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
            $this->aclManager,
            $this->languageFactory,
        );
    }

    /**
     * @param array<string, User> $usersById
     */
    private function mockUserRepository(array $usersById): void
    {
        $userRepo = $this->createMock(RDBRepository::class);
        $userRepo->method('getById')->willReturnCallback(
            static fn (string $id): ?User => $usersById[$id] ?? null
        );
        $this->entityManager->method('getRDBRepositoryByClass')->willReturnMap([
            [User::class, $userRepo],
        ]);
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
     * @return array<string, array{bool, bool}>
     */
    public static function ineligibleUsersProvider(): array
    {
        return [
            'inactive' => [false, false],
            'portal' => [true, true],
        ];
    }

    #[DataProvider('ineligibleUsersProvider')]
    public function testBlocksIneligibleUsers(
        bool $isActive,
        bool $isPortal,
    ): void {
        $user = $this->makeUser('u1', $isActive, $isPortal);
        $this->mockUserRepository(['u1' => $user]);

        $this->emailSender->expects($this->never())->method('send');
        $this->aclManager->expects($this->never())->method('checkEntityRead');

        $this->createProcessor()->process($this->makeData());
    }

    public function testBlocksWhenEntityReadDenied(): void
    {
        $user = $this->makeUser('u1');
        $assigner = $this->makeUser('assigner-1');
        $prefs = $this->makePreferences();

        $entity = new Entity(
            'Task',
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                ],
            ],
            $this->entityManager,
        );
        $entity->set(['id' => 'e1', 'assignedUserId' => 'u1']);

        $this->mockUserRepository(['u1' => $user]);
        $this->entityManager->method('hasRepository')->with('Task')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
            [User::ENTITY_TYPE, 'assigner-1', $assigner],
            ['Task', 'e1', $entity],
        ]);

        $this->aclManager->expects($this->once())
            ->method('checkEntityRead')
            ->with($user, $entity)
            ->willReturn(false);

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

        $relation = $this->createMock(RDBRelation::class);
        $relation->expects($this->once())->method('isRelated')->with($user)->willReturn(false);

        $this->mockUserRepository(['u1' => $user]);
        $this->entityManager->method('hasRepository')->with('Document')->willReturn(true);
        $this->entityManager->method('getRelation')
            ->with($entity, Field::ASSIGNED_USERS)
            ->willReturn($relation);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
            [User::ENTITY_TYPE, 'assigner-1', $assigner],
            ['Document', 'e1', $entity],
        ]);

        $this->aclManager->expects($this->never())->method('checkEntityRead');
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

        $assignedUsersRel = $this->createMock(RDBRelation::class);
        $assignedUsersRel->method('isRelated')->with($user)->willReturn(true);

        $this->metadata->method('get')
            ->willReturnCallback(static fn (array $path, mixed $default = null): mixed => match ($path) {
                ['entityDefs', 'Task', 'fields'] => [
                    'parent' => ['type' => FieldType::LINK_PARENT],
                    'otherParent' => ['type' => FieldType::LINK_PARENT],
                    'visibleParent' => ['type' => FieldType::LINK_PARENT],
                ],
                default => $default,
            });

        $caseSelectBuilder = $this->createMock(RDBSelectBuilder::class);
        $caseSelectBuilder->method('where')->with([Attribute::ID => 'case-1'])->willReturnSelf();
        $caseSelectBuilder->method('findOne')->willReturn($parentAllowed);

        $caseRepo = $this->createMock(RDBRepository::class);
        $caseRepo->method('select')->with([Attribute::ID, Field::NAME])->willReturn($caseSelectBuilder);

        $defs = $this->createMock(Defs::class);
        $defs->method('hasEntity')->willReturnCallback(static fn (string $type): bool => $type === 'Case');
        $defs->method('getEntity')->with('Case')->willReturn(EntityDefs::fromRaw(['skipRebuild' => false], 'Case'));

        $this->mockUserRepository(['u1' => $user]);
        $this->entityManager->method('hasRepository')->willReturn(true);
        $this->entityManager->method('getRepository')->with('Case')->willReturn($caseRepo);
        $this->entityManager->method('getRDBRepository')->with('Case')->willReturn($caseRepo);
        $this->entityManager->method('getDefs')->willReturn($defs);
        $this->entityManager->method('getRelation')
            ->with($entity, Field::ASSIGNED_USERS)
            ->willReturn($assignedUsersRel);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
            [User::ENTITY_TYPE, 'assigner-1', $assigner],
            ['Task', 'e1', $entity],
            ['Account', 'acc-1', $parentDenied],
            ['Opportunity', 'opp-1', $parentNameForbidden],
            ['Case', 'case-1', $parentAllowed],
        ]);

        $email = $this->createMock(Email::class);
        $this->entityManager->method('getNewEntity')->with(Email::ENTITY_TYPE)->willReturn($email);

        $this->aclManager->method('checkEntityRead')->with($user, $entity)->willReturn(true);
        $this->aclManager->method('tryCheck')->willReturnMap([
            [$user, $assigner, Table::ACTION_READ, true],
            [$user, $parentDenied, Table::ACTION_READ, false],
            [$user, $parentNameForbidden, Table::ACTION_READ, true],
            [$user, $parentAllowed, Table::ACTION_READ, true],
        ]);
        $this->aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => match ([$scope, $field]) {
                ['Task', 'parent'] => true,
                ['Task', 'otherParent'] => true,
                ['Task', 'visibleParent'] => true,
                ['Opportunity', Field::NAME] => false,
                ['Case', Field::NAME] => true,
                default => false,
            }
        );
        $this->aclManager->method('checkLink')->willReturn(true);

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
        $this->assertNull($entity->get('parentId'));
        $this->assertNull($entity->get('parentType'));
        $this->assertNull($entity->get('otherParentName'));
        $this->assertSame('Visible Case', $entity->get('visibleParentName'));
    }

    public function testSkipsUnknownEntityTypeWithoutCrashing(): void
    {
        $user = $this->makeUser('u1');
        $prefs = $this->makePreferences();

        $this->mockUserRepository(['u1' => $user]);
        $this->entityManager->method('hasRepository')->with('RemovedCustomEntity')->willReturn(false);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
        ]);
        $this->aclManager->expects($this->never())->method('checkEntityRead');
        $this->emailSender->expects($this->never())->method('send');

        $this->createProcessor()->process($this->makeData('u1', 'e1', 'RemovedCustomEntity'));
    }

    public function testBlocksWhenCheckEntityReadThrowsNotImplemented(): void
    {
        $user = $this->makeUser('u1');
        $assigner = $this->makeUser('assigner-1');
        $prefs = $this->makePreferences();
        $entity = new Entity(
            'Task',
            [
                'attributes' => [
                    'id' => ['type' => Entity::ID],
                    'assignedUserId' => ['type' => Entity::FOREIGN_ID],
                ],
            ],
            $this->entityManager,
        );
        $entity->set(['id' => 'e1', 'assignedUserId' => 'u1']);

        $this->mockUserRepository(['u1' => $user]);
        $this->entityManager->method('hasRepository')->with('Task')->willReturn(true);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
            [User::ENTITY_TYPE, 'assigner-1', $assigner],
            ['Task', 'e1', $entity],
        ]);

        $this->aclManager->expects($this->once())
            ->method('checkEntityRead')
            ->with($user, $entity)
            ->willThrowException(new NotImplemented('Not implemented.'));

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

        $this->mockUserRepository(['u1' => $user]);
        $this->entityManager->method('hasRepository')->willReturnMap([
            ['Task', true],
            ['Account', true],
            ['RemovedParentEntity', false],
        ]);
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
            [User::ENTITY_TYPE, 'assigner-1', $assigner],
            ['Task', 'e1', $entity],
        ]);

        $email = $this->createMock(Email::class);
        $this->entityManager->method('getNewEntity')->with(Email::ENTITY_TYPE)->willReturn($email);

        $this->aclManager->method('checkEntityRead')->with($user, $entity)->willReturn(true);
        $this->aclManager->method('checkField')->willReturnCallback(
            static fn (User $u, string $scope, string $field): bool => match ([$scope, $field]) {
                ['Task', 'parent'] => false,
                ['Task', 'removedParent'] => true,
                default => false,
            }
        );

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

        $relFalse = $this->createMock(RDBRelation::class);
        $relFalse->method('isRelated')->with($user)->willReturn(false);

        $relTrue = $this->createMock(RDBRelation::class);
        $relTrue->method('isRelated')->with($user)->willReturn(true);

        $this->metadata->method('get')->with(['entityDefs', Email::ENTITY_TYPE, 'fields'], [])->willReturn([]);
        $this->mockUserRepository(['u1' => $user]);
        $this->entityManager->method('hasRepository')->with(Email::ENTITY_TYPE)->willReturn(true);
        $this->entityManager->method('getRelation')->willReturnCallback(
            static fn (Entity $e, string $link): RDBRelation =>
                $e === $multiMatchEntity ? $relTrue : $relFalse
        );
        $this->entityManager->method('getEntityById')->willReturnMap([
            [Preferences::ENTITY_TYPE, 'u1', $prefs],
            [User::ENTITY_TYPE, 'assigner-1', $assigner],
            [Email::ENTITY_TYPE, 'e-direct-match', $directMatchWithOtherMulti],
            [Email::ENTITY_TYPE, 'e-multi-match', $multiMatchEntity],
            [Email::ENTITY_TYPE, 'e-neither-match', $neitherMatchEntity],
        ]);

        $email = $this->createMock(Email::class);
        $this->entityManager->method('getNewEntity')->with(Email::ENTITY_TYPE)->willReturn($email);

        $this->aclManager->method('checkEntityRead')->willReturn(true);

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
